// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostSocial API – Einstellungen aus der Umgebung (/etc/ghostnode/socialapi.env, vom Root-Script geschrieben).
 * Schlüssel der Aufrufer stehen dort nur als SHA-256:  SOCIALAPI_CLIENT_<NAME>='<rechte,…>:<sha256-hex>'
 */
const SCOPES = ['read', 'adult', 'grauzone', 'panic', 'admin'];
const TYPES = ['feed', 'post', 'user', 'search', 'autocomplete', 'tags'];   // „tags“: Schlagwort-Liste eines Anbieters (z. B. RedGIFs)
const WEBCACHE_TYPES = ['single', 'bulk'];   // nur unter /v1/reddit/… (docs/social-api.md, „Webcache für Reddit“)
const TTL = {   // Sekunden; Begründung in docs/social-api.md 4.7
    reddit:   { feed: 600, post: 600, user: 3600, search: 900, autocomplete: 86400 },
    redditapis: { feed: 600, post: 600, user: 3600, search: 900, autocomplete: 3600 },   // bezahlt je Abruf → lange Laufzeiten
    arcticshift: { feed: 600, post: 600, user: 3600, search: 900, autocomplete: 3600 },   // kostenlos, aber fremder Dienst: Listen 10 min, Vorschläge 1 h
    'reddit-app': { feed: 600, post: 600, user: 3600, search: 900, autocomplete: 3600 },   // Grauzone (anonymer App-Client): Listen 10 min, Vorschläge 1 h
    'reddit-direkt': { feed: 600, post: 600, user: 3600, search: 900, autocomplete: 3600 },   // Webcache: Beitragslisten 10 min, Subreddit-Vorschläge 1 h
    bluesky:  { feed: 120, post: 300, user: 1800, search: 300, autocomplete: 3600 },
    mastodon: { feed: 120, post: 300, user: 1800, search: 300, autocomplete: 3600 },
    ghostsocials: { feed: 120, post: 300, user: 1800, search: 300, autocomplete: 3600 },    // eigene Mastodon-Instanz: gleiche Laufzeiten wie Mastodon
    ghostpictures: { feed: 120, post: 300, user: 1800, search: 300, autocomplete: 3600 },  // eigene Pixelfed-Instanz (jugendfrei)
    youtube:  { feed: 900, post: 3600, user: 21600, search: 21600, autocomplete: 86400 },
    x:        { feed: 1800, post: 3600, user: 21600, search: 1800, autocomplete: 86400 },   // kostet je Beitrag: Suchen (Hashtags) 30 min, je Abfrage geteilt
    pixiv:    { feed: 1800, post: 3600, user: 3600, search: 1800, autocomplete: 3600 },     // Grauzone (Login der Besitzerin): 15–60 min, schont Pixiv
    redgifs:  { feed: 600, post: 1800, user: 3600, search: 600, autocomplete: 3600, tags: 86400 },   // offizielle API (vorläufiger Schlüssel): Listen 10 min, Schlagwörter 1 Tag
    fxtwitter: { feed: 900, post: 1800, user: 3600, search: 900, autocomplete: 3600 },               // Grauzone (Dritter, FxEmbed): Listen 15 min
    nitter:   { feed: 900, post: 1800, user: 3600, search: 900, autocomplete: 3600 },               // Grauzone (fremde Nitter-Instanzen): Listen 15 min, schont die Instanzen
};
const TTL_TAGS = 86400;   // Vorgabe für „tags“, wo die Zeile oben nichts sagt
const UPSTREAM_PER_MIN = { reddit: 60, 'reddit-direkt': 30, 'reddit-app': 20, redditapis: 120, arcticshift: 60, openrss: 6, bluesky: 60, mastodon: 60, ghostsocials: 60, ghostpictures: 60, youtube: 60, 'youtube-feed': 120, x: 15, pixiv: 20, redgifs: 60, fxtwitter: 30, nitter: 30 };
const TTL_MAX = 86400, STALE_MAX = 6 * 3600, NEG_TTL = 300;

const int = (v, def, min, max) => { const n = parseInt(v, 10); return Number.isFinite(n) ? Math.min(max, Math.max(min, n)) : def; };
const list = v => String(v || '').split(/[\s,]+/).map(s => s.trim().toLowerCase()).filter(Boolean);
/** Pixiv-Sitzung (Cookie PHPSESSID): <Konto-Nummer>_<Zeichen> */
const PIXIV_SESSION = /^[0-9]{1,12}_[A-Za-z0-9]{16,80}$/;
const HOST = /^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/;
const NITTER_MAX = 10;
/**
 * 18+-Sperre für Hosts (GhostStrip = die 18+-Pixelfed-Instanz „Darkroom“ hinter ihrem Tor): 18+-Inhalte dürfen die Instanz nie verlassen – die GhostSocial API
 * wird vom Bot, den Apps und vom Claude-Anschluss genutzt. Darum ist so ein Rechner NIE eine Quelle – weder für Mastodon noch für GhostSocials/GhostPictures.
 * Gesperrt sind (1) Rechnernamen, in denen ein Namensteil (getrennt durch „.“ oder „-“) darkroom/ghoststrip/strip/nsfw/adult/porn/18plus ist, und
 * (2) alles in SOCIALAPI_DENY_HOSTS (vom Root-Script aus der Darkroom-Einrichtung gesetzt).
 */
const DENY_PART = /(^|[.-])(darkroom|ghoststrip|strip|nsfw|adult|porn|18plus)([.-]|$)/;
function deniedHost(h, extra = []) {
    h = String(h || '').trim().toLowerCase().replace(/\.+$/, '');   // Punkt am Ende („host.“) ist derselbe Rechner
    if (!h) return false;
    if (DENY_PART.test(h)) return true;
    if (!HOST.test(h)) return true;   // IP-Literale, Unicode (statt Punycode), Port/Pfad: nie eine Quelle – fail closed
    return extra.some(d => { d = String(d || '').trim().toLowerCase().replace(/\.+$/, ''); return d !== '' && (h === d || h.endsWith('.' + d)); });   // auch Unter-Rechner der 18+-Instanz
}
/** Eigener Dienst: genau ein fester, gültiger, nicht gesperrter Rechner; sonst '' + Warnung */
function ownHost(raw, name, deny, warnings) {
    const h = String(raw || '').trim().toLowerCase().replace(/^https:\/\//, '').replace(/\/$/, '');
    if (!h) return '';
    if (!HOST.test(h)) { warnings.push(name + ': kein gültiger Rechnername – ignoriert.'); return ''; }
    if (deniedHost(h, deny)) { warnings.push(name + ': 18+-Instanz (Darkroom/GhostStrip) ist nie eine Quelle – ignoriert.'); return ''; }
    return h;
}
/**
 * SOCIALAPI_NITTER_INSTANCES: kommagetrennte Rechnernamen (https wird immer verwendet; „https://“ davor und „/“ dahinter werden geduldet).
 * Nur gültige öffentliche Namen (HOST), keine IP, kein Port, kein Pfad, kein http://; höchstens 10, doppelte raus. Ungültiges ⇒ Warnung, ignoriert.
 */
function nitterInstances(raw, warnings = []) {
    const out = [];
    for (const part of String(raw || '').split(/[\s,]+/).filter(Boolean)) {
        const h = part.toLowerCase().replace(/^https:\/\//, '').replace(/\/$/, '');
        if (!HOST.test(h) || /\.(local|localhost|internal|lan|home|arpa|onion)$/.test(h)) { warnings.push('SOCIALAPI_NITTER_INSTANCES: „' + part.replace(/[^\x21-\x7e]/g, '').slice(0, 60) + '“ ist kein gültiger Rechnername – ignoriert.'); continue; }
        if (out.includes(h)) continue;
        if (out.length >= NITTER_MAX) { warnings.push('SOCIALAPI_NITTER_INSTANCES: höchstens ' + NITTER_MAX + ' Instanzen – Rest ignoriert.'); break; }
        out.push(h);
    }
    return out;
}
/**
 * SOCIALAPI_NITTER_LOCAL: die EIGENE Nitter-Instanz der Besitzerin (ghostnode nitter install, server/module/57-nitter.sh) – genau
 * „127.0.0.1:<port>“ mit Port 1024–65535, sonst nichts (kein localhost, kein ::1, keine andere Adresse, kein Pfad). Wird nur vom Root-Script
 * gesetzt; Ungültiges ⇒ Warnung, ignoriert. Einzige Ausnahme von „nur öffentliche https-Rechner“ – siehe upstream.js (loopback).
 */
function nitterLocal(raw, warnings = []) {
    const s = String(raw == null ? '' : raw).trim();
    if (!s) return null;
    const m = /^127\.0\.0\.1:([1-9][0-9]{3,4})$/.exec(s), port = m ? Number(m[1]) : 0;
    if (!m || port < 1024 || port > 65535) { warnings.push('SOCIALAPI_NITTER_LOCAL: nur „127.0.0.1:<Port>“ erlaubt – ignoriert.'); return null; }
    return { host: '127.0.0.1', port, id: '127.0.0.1:' + port };
}

/**
 * Einheitliche Freigabe je Anbieter (ghostnode socialapi <anbieter> an|aus|besitzerin|alle):
 *   aus        – Anbieter abgeschaltet
 *   besitzerin – nur Schlüssel mit Recht „grauzone“ (Besitzerin)
 *   alle       – jeder Schlüssel mit „read“ (18+ wie überall nur mit Recht „adult“, nsfw=1 und ohne Not-Aus)
 * „an“ = Vorgabe des Anbieters. „alle“ nur, wo der Anbieter es zulässt (max); sonst wird daraus „besitzerin“. Unbekannt ⇒ Vorgabe.
 */
const ACCESS = ['aus', 'besitzerin', 'alle'];
function accessMode(raw, def, max = 'alle') {
    let v = String(raw == null ? '' : raw).trim().toLowerCase();
    if (v === 'an' || v === '' || !ACCESS.includes(v)) v = def;
    if (v === 'alle' && max !== 'alle') v = 'besitzerin';
    return v;
}

/** REDDIT_APP_HEADERS: JSON-Objekt {"Kopf":"Wert"}; Anmelde-/Verbindungsköpfe sind tabu (kommen vom Dienst); Werte nie in Meldungen */
const APP_HEADER_DENY = /^(authorization|cookie|host|content-length|content-type|accept-encoding|connection|proxy-.*|user-agent|accept)$/i;
function appHeaders(raw, warnings) {
    if (!raw) return {};
    let j; try { j = JSON.parse(raw); } catch (e) { warnings.push('REDDIT_APP_HEADERS ist kein gültiges JSON – ignoriert.'); return {}; }
    if (!j || typeof j !== 'object' || Array.isArray(j)) { warnings.push('REDDIT_APP_HEADERS muss ein JSON-Objekt sein – ignoriert.'); return {}; }
    const out = {};
    for (const [k, v] of Object.entries(j)) {
        if (Object.keys(out).length >= 12 || !/^[A-Za-z0-9-]{1,40}$/.test(k) || APP_HEADER_DENY.test(k) || typeof v !== 'string' || !/^[\x20-\x7e]{1,300}$/.test(v)) { warnings.push('REDDIT_APP_HEADERS: ein Eintrag (Kopf „' + String(k).replace(/[^A-Za-z0-9-]/g, '').slice(0, 40) + '“) ist nicht erlaubt – ignoriert.'); continue; }
        out[k] = v;
    }
    return out;
}

function load(env = process.env) {
    const warnings = [];
    const clients = [];
    for (const [k, v] of Object.entries(env)) {
        const m = /^SOCIALAPI_CLIENT_([A-Z0-9_]{1,24})$/.exec(k);
        if (!m || !v) continue;
        const p = /^([a-z,]+):([0-9a-f]{64})$/.exec(String(v).trim());
        if (!p) { warnings.push('Aufrufer ' + m[1] + ': Eintrag ungültig (erwartet „rechte:sha256“) – ignoriert.'); continue; }
        const scopes = p[1].split(',').filter(s => SCOPES.includes(s));
        if (!scopes.includes('read') && !scopes.includes('panic') && !scopes.includes('admin')) { warnings.push('Aufrufer ' + m[1] + ': keine gültigen Rechte – ignoriert.'); continue; }
        clients.push({ name: m[1].toLowerCase(), scopes: new Set(scopes), hash: Buffer.from(p[2], 'hex') });
    }
    const ttl = {};
    for (const [p, row] of Object.entries(TTL)) {
        ttl[p] = {};
        for (const t of TYPES) ttl[p][t] = int(env['SOCIALAPI_TTL_' + p.toUpperCase().replace(/-/g, '_') + '_' + t.toUpperCase()], row[t] || TTL_TAGS, 30, TTL_MAX);
    }
    const openrss = String(env.SOCIALAPI_REDDIT_OPENRSS || 'besitzerin').toLowerCase();
    const direkt = String(env.SOCIALAPI_REDDIT_DIREKT || 'aus').toLowerCase();   // Grauzone: Vorgabe aus; es gibt bewusst keinen Modus „alle“
    const app = String(env.SOCIALAPI_REDDIT_APP || 'aus').toLowerCase();   // Grauzone (anonymer App-Client): Vorgabe aus, nur Besitzerin, es gibt keinen Modus „alle“
    const ra = String(env.SOCIALAPI_REDDITAPIS || (env.REDDITAPIS_KEY ? 'besitzerin' : 'aus')).toLowerCase();   // Grauzone (Dritter): nur Besitzerin; ohne Schlüssel aus
    const as = accessMode(env.SOCIALAPI_ARCTICSHIFT, 'besitzerin');   // Grauzone (Dritter, kostenlos): Vorgabe besitzerin; „alle“ nur auf ausdrücklichen Wunsch der Besitzerin
    const deny = list(env.SOCIALAPI_DENY_HOSTS);
    let mastoDefault = String(env.SOCIALAPI_MASTODON_DEFAULT || '').toLowerCase();
    if (mastoDefault && HOST.test(mastoDefault) && deniedHost(mastoDefault, deny)) { warnings.push('SOCIALAPI_MASTODON_DEFAULT: 18+-Instanz (Darkroom/GhostStrip) ist nie eine Quelle – ignoriert.'); mastoDefault = ''; }
    // GhostSocials = eigenes Mastodon (Vorgabe: die eingestellte eigene Instanz), GhostPictures = eigenes Pixelfed (jugendfrei). Nur lesen, nur Öffentliches.
    const gsHost = ownHost(env.SOCIALAPI_GHOSTSOCIALS_HOST || mastoDefault, 'SOCIALAPI_GHOSTSOCIALS_HOST', deny, warnings);
    const gpHost = ownHost(env.SOCIALAPI_GHOSTPICTURES_HOST, 'SOCIALAPI_GHOSTPICTURES_HOST', deny, warnings);
    const cfg = {
        version: '0.1.0',
        host: env.HOST || '127.0.0.1', port: int(env.PORT, 18094, 1, 65535), workers: int(env.SOCIALAPI_WORKERS, 1, 1, 8),
        dataDir: env.SOCIALAPI_DATA || '', cacheBackend: ['auto', 'sqlite', 'files', 'memory'].includes(env.SOCIALAPI_CACHE) ? env.SOCIALAPI_CACHE : 'auto',
        redisUrl: /^rediss?:\/\//.test(env.SOCIALAPI_REDIS_URL || '') ? env.SOCIALAPI_REDIS_URL : '',
        clients, clientPerMin: int(env.SOCIALAPI_CLIENT_PER_MIN, 300, 10, 6000),
        adult: String(env.SOCIALAPI_ADULT == null || env.SOCIALAPI_ADULT === '' ? '1' : env.SOCIALAPI_ADULT) === '1',
        ttl, ttlMax: TTL_MAX, staleMax: int(env.SOCIALAPI_STALE, STALE_MAX, 0, STALE_MAX), negTtl: NEG_TTL,
        upstreamPerMin: Object.fromEntries(Object.entries(UPSTREAM_PER_MIN).map(([p, n]) => [p, int(env['SOCIALAPI_UPSTREAM_' + p.toUpperCase().replace(/-/g, '_') + '_PER_MIN'], n, 1, 600)])),
        userAgent: String(env.SOCIALAPI_USER_AGENT || 'GhostNodeSocialAPI/0.1 (+https://ghostnode-labs.dev)').replace(/[^\x20-\x7e]/g, '').slice(0, 200),
        reddit: {
            id: env.REDDIT_CLIENT_ID || '', secret: env.REDDIT_CLIENT_SECRET || '',
            userAgent: String(env.REDDIT_USER_AGENT || 'web:dev.ghostnode-labs.socialapi:0.1 (by GhostNode)').replace(/[^\x20-\x7e]/g, '').slice(0, 200),
            openrss: openrss === 'aus' ? 'aus' : 'besitzerin',   // Grauzone: nur Besitzerin, es gibt keinen Modus „alle“ (Entscheidung der Besitzerin)
            direkt: direkt === 'besitzerin' ? 'besitzerin' : 'aus',
            direktIntervalMs: int(env.SOCIALAPI_REDDIT_DIREKT_INTERVAL_MS, 2000, 2000, 60000),   // höchstens 1 Abruf je 2 s, nie schneller
            direktUserAgent: String(env.REDDIT_DIREKT_USER_AGENT || 'GhostNodeWebcache/0.1 (+https://ghostnode-labs.dev; read-only listing cache)').replace(/[^\x20-\x7e]/g, '').slice(0, 200),
            openrssToken: env.OPENRSS_TOKEN || '', sfw: new Set(list(env.SOCIALAPI_REDDIT_SFW == null ? 'vrchat' : env.SOCIALAPI_REDDIT_SFW)),
        },
        redditApp: { mode: app === 'besitzerin' ? 'besitzerin' : 'aus', intervalMs: int(env.SOCIALAPI_REDDIT_APP_INTERVAL_MS, 2000, 2000, 60000),   // höchstens 1 Abruf je 2 s, nie schneller
            clientId: String(env.REDDIT_APP_CLIENT_ID || '').replace(/[^\x21-\x7e]/g, '').slice(0, 100),
            userAgent: String(env.REDDIT_APP_USER_AGENT || '').replace(/[^\x20-\x7e]/g, '').slice(0, 300), headers: appHeaders(env.REDDIT_APP_HEADERS, warnings) },
        redditapis: { mode: ra === 'besitzerin' && env.REDDITAPIS_KEY ? 'besitzerin' : 'aus', key: env.REDDITAPIS_KEY || '', budget: int(env.SOCIALAPI_REDDITAPIS_BUDGET, 500, 0, 1000000) },   // Aufrufe je Tag
        arcticshift: { mode: as, intervalMs: int(env.SOCIALAPI_ARCTICSHIFT_INTERVAL_MS, 1000, 1000, 60000), userAgent: String(env.ARCTICSHIFT_USER_AGENT || 'GhostNodeWebcache/0.1 (+https://ghostnode-labs.dev; read-only listing cache)').replace(/[^\x20-\x7e]/g, '').slice(0, 200) },
        bluesky: { host: HOST.test(String(env.SOCIALAPI_BLUESKY_HOST || '')) ? env.SOCIALAPI_BLUESKY_HOST : 'public.api.bsky.app',
            searchHost: HOST.test(String(env.SOCIALAPI_BLUESKY_SEARCH_HOST || '')) ? env.SOCIALAPI_BLUESKY_SEARCH_HOST : 'api.bsky.app',   // searchPosts: auf public.api.bsky.app ohne Anmeldung 403
            on: env.SOCIALAPI_BLUESKY !== '0' },
        mastodon: { on: env.SOCIALAPI_MASTODON !== '0', defaultHost: HOST.test(mastoDefault) ? mastoDefault : '', token: env.SOCIALAPI_MASTODON_TOKEN || '', hosts: list(env.SOCIALAPI_MASTODON_HOSTS).filter(h => HOST.test(h) && !deniedHost(h, deny)), deny },
        // Token nur an den eigenen Rechner (nie an fremde). GhostSocials nimmt den Mastodon-Token mit, wenn es dieselbe Instanz ist.
        ghostsocials: { on: env.SOCIALAPI_GHOSTSOCIALS !== '0' && !!gsHost, host: gsHost, deny, token: env.SOCIALAPI_GHOSTSOCIALS_TOKEN || (gsHost && gsHost === mastoDefault ? env.SOCIALAPI_MASTODON_TOKEN || '' : '') },
        // Pixelfed v0.15.2 beantwortet fast alle Abrufe (Konto-Beiträge, Beitrag, Zeitleisten, Suche) nur mit einem OAuth-Token (Recht read) – ohne Token geht nur die Profilsuche.
        ghostpictures: { on: env.SOCIALAPI_GHOSTPICTURES !== '0' && !!gpHost, host: gpHost, deny, token: env.SOCIALAPI_GHOSTPICTURES_TOKEN || '' },
        youtube: { on: env.SOCIALAPI_YOUTUBE !== '0', key: env.YOUTUBE_API_KEY || '', searchPerDay: int(env.SOCIALAPI_YOUTUBE_SEARCH_PER_DAY, 90, 0, 100) },
        // X: offizielle API v2 (kostenpflichtig) – Freigabe wie die anderen Quellen, Vorgabe besitzerin (kostet Geld), „alle“ erlaubt.
        // Mehrere Worker: jeder bekommt einen festen Anteil des Tagesbudgets (Platz SOCIALAPI_WORKER_SLOT, von app.js gesetzt) – so wird es nie überschritten.
        x: { bearer: env.X_BEARER_TOKEN || '', dailyReads: int(env.SOCIALAPI_X_DAILY_READS, 200, 0, 100000), mode: accessMode(env.SOCIALAPI_X, 'besitzerin') },
        workerSlot: int(env.SOCIALAPI_WORKER_SLOT, 0, 0, 7),
        // Pixiv (Grauzone, Login der Besitzerin): Alter Schalter SOCIALAPI_GREY_PIXIV=1 gilt weiter als „besitzerin“; „alle“ gibt es hier nicht.
        // PIXIV_PHPSESSID kommt aus /etc/ghostnode/socialapi-pixiv.env (0600 root, zweite EnvironmentFile der Unit) – nie in Meldungen.
        pixiv: { mode: accessMode(env.SOCIALAPI_PIXIV || (env.SOCIALAPI_GREY_PIXIV === '1' ? 'besitzerin' : 'aus'), 'besitzerin', 'besitzerin'),
            session: PIXIV_SESSION.test(String(env.PIXIV_PHPSESSID || '')) ? String(env.PIXIV_PHPSESSID) : '',
            intervalMs: int(env.SOCIALAPI_PIXIV_INTERVAL_MS, 2000, 1500, 60000),   // höchstens 1 Abruf je 1,5 s (Vorgabe 2 s), nie schneller
            userAgent: String(env.PIXIV_USER_AGENT || 'Mozilla/5.0 (X11; Linux x86_64) GhostNodeSocialAPI/0.1 (+https://ghostnode-labs.dev; private use)').replace(/[^\x20-\x7e]/g, '').slice(0, 300) },
        // RedGIFs: offizielle API mit vorläufigem Schlüssel (/v2/auth/temporary) – Vorgabe „alle“ (für jeden mit 18+-Freigabe)
        redgifs: { mode: accessMode(env.SOCIALAPI_REDGIFS, 'alle'), userAgent: String(env.REDGIFS_USER_AGENT || 'GhostNodeSocialAPI/0.1 (+https://ghostnode-labs.dev)').replace(/[^\x20-\x7e]/g, '').slice(0, 200) },
        // FxTwitter (api.fxtwitter.com, Projekt FxEmbed eines Dritten) als Quelle „X“ – Grauzone, Vorgabe besitzerin
        fxtwitter: { mode: accessMode(env.SOCIALAPI_FXTWITTER, 'besitzerin'), userAgent: String(env.FXTWITTER_USER_AGENT || 'GhostNodeSocialAPI/0.1 (+https://ghostnode-labs.dev)').replace(/[^\x20-\x7e]/g, '').slice(0, 200) },
        // X über Nitter-RSS (fremde Instanzen, Grauzone, nur Besitzerin – Auftrag 2026-12-07): „alle“ gibt es nicht; an nur mit Instanzliste.
        // Eigene Instanz (SOCIALAPI_NITTER_LOCAL, nur 127.0.0.1) wird ZUERST gefragt, fremde Instanzen danach als Rückfall.
        nitter: { mode: accessMode(env.SOCIALAPI_NITTER || 'aus', 'besitzerin', 'besitzerin'), instances: nitterInstances(env.SOCIALAPI_NITTER_INSTANCES, warnings),
            local: nitterLocal(env.SOCIALAPI_NITTER_LOCAL, warnings),
            localBackoffMs: int(env.SOCIALAPI_NITTER_LOCAL_BACKOFF_S, 60, 10, 3600) * 1000,   // eigene Instanz nach Fehler nur kurz zurückstellen
            intervalMs: int(env.SOCIALAPI_NITTER_INTERVAL_MS, 2000, 2000, 60000),             // je Instanz höchstens 1 Abruf je 2 s, nie schneller
            backoffMs: int(env.SOCIALAPI_NITTER_BACKOFF_MIN, 10, 1, 1440) * 60000,              // fehlgeschlagene Instanz so lange zurückstellen
            timeoutMs: int(env.SOCIALAPI_NITTER_TIMEOUT_MS, 10000, 2000, 30000),
            userAgent: String(env.NITTER_USER_AGENT || 'GhostNodeSocialAPI/0.1 (+https://ghostnode-labs.dev; private RSS reader)').replace(/[^\x20-\x7e]/g, '').slice(0, 200) },
        warnings,
    };
    if (cfg.nitter.local && cfg.nitter.local.port === cfg.port) { warnings.push('SOCIALAPI_NITTER_LOCAL zeigt auf die GhostSocial API selbst – ignoriert.'); cfg.nitter.local = null; }
    if (ra === 'besitzerin' && !env.REDDITAPIS_KEY) warnings.push('SOCIALAPI_REDDITAPIS ist an, aber REDDITAPIS_KEY fehlt.');
    if (env.PIXIV_PHPSESSID && !cfg.pixiv.session) warnings.push('PIXIV_PHPSESSID hat nicht die erwartete Form – ignoriert (ghostnode socialapi pixiv zugang).');
    if (mastoDefault && !cfg.mastodon.defaultHost) warnings.push('SOCIALAPI_MASTODON_DEFAULT ist kein gültiger Rechnername – ignoriert.');
    if (cfg.ghostpictures.on && !cfg.ghostpictures.token) warnings.push('GhostPictures: SOCIALAPI_GHOSTPICTURES_TOKEN fehlt – Pixelfed liefert Beiträge nur mit Zugang (nur Profile gehen ohne).');
    if (!clients.length) warnings.push('Kein Aufrufer eingetragen (SOCIALAPI_CLIENT_…) – jede Anfrage wird abgelehnt.');
    return cfg;
}
module.exports = { load, deniedHost, DENY_PART, SCOPES, TYPES, WEBCACHE_TYPES, HOST, ACCESS, accessMode, PIXIV_SESSION, nitterInstances, nitterLocal };
