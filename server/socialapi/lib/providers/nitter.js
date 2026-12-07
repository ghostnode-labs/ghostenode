// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * X über Nitter-RSS – GRAUZONE, NUR FÜR DIE BESITZERIN (Auftrag der Besitzerin 2026-12-07, für sich selbst; docs/social-api.md 3.2b).
 * Inoffiziell über FREMDE Nitter-Instanzen (Dritte lesen X ohne offizielle API aus) – X-Nutzungsbedingungen berührt (Crawlen/Scrapen
 * ohne Zustimmung), unzuverlässig (Instanzen kommen und gehen, RSS ist oft abgeschaltet). Keine Umgehung von Anmeldung oder Sperren:
 * nur öffentliche RSS-Wege, die die Instanz selbst anbietet; 401/403/Weiterleitung/Bot-Schutzseite ⇒ diese Instanz zurückstellen.
 *   - Zugriff nur mit dem Webseiten-Besitzerin-Schlüssel (Recht „grauzone“ UND Aufrufer „owner“) – nie Bot, nie andere Aufrufer;
 *   - Freigabe SOCIALAPI_NITTER = aus | besitzerin (kein „alle“), an nur mit Instanzliste SOCIALAPI_NITTER_INSTANCES;
 *   - höflich: je Instanz höchstens 1 Abruf je SOCIALAPI_NITTER_INTERVAL_MS (≥ 2 s), fehlgeschlagene Instanz SOCIALAPI_NITTER_BACKOFF_MIN
 *     zurückgestellt (Vorgabe 10 min), Zwischenspeicher 15 min; keine Vorab-Abrufe;
 *   - Protokoll: nur Rechnername der Instanz + Fehlercode, nie Konto- oder Suchnamen.
 *
 * EIGENE INSTANZ (Auftrag der Besitzerin 2026-12-07, weil alle fremden Instanzen Server-RSS blockieren): „ghostnode nitter install“
 * (server/module/57-nitter.sh) betreibt Nitter nur auf 127.0.0.1:<port> mit ihrem X-Zweitkonto. SOCIALAPI_NITTER_LOCAL='127.0.0.1:<port>'
 * ⇒ diese Instanz wird ZUERST gefragt (http, einzige Ausnahme in upstream.js „loopback“, nur für diese Bremse/Adresse/Port), die fremden
 * danach. Ohne Konto antwortet Nitter mit 429 „Instance has no auth tokens“ ⇒ Grund local_no_sessions (Webseite: „ghostnode nitter konto“).
 *
 * Eigene Umsetzung. Gelesen (nur lesen, nichts übernommen) wurde der Quelltext von Nitter (github.com/zedeus/nitter, AGPL-3.0,
 * Stand 2026-12-07): src/routes/rss.nim, src/views/rss.nimf, src/routes/media.nim, src/utils.nim, src/query.nim, src/routes/router_utils.nim.
 * Daraus BELEGT:
 *   GET /<name>/rss                       Beiträge eines Kontos (je Instanz abschaltbar ⇒ 403 „RSS feed is disabled“)
 *   GET /<name>/media/rss                 Medien-Reiter (Tabs with_replies|media|search|articles; einzeln abschaltbar ⇒ 403)
 *   GET /search/rss?f=tweets&q=<text>     Suche (q ≤ 200 Zeichen, sonst 400; nur f=tweets|top|media); Filter „f-media=on“ (nur mit Medien),
 *                                         „e-nativeretweets=on“ (ohne Reposts) wie in genQueryUrl
 *   ?cursor=<wert>                        nächste Seite; der Wert steht im Antwortkopf „Min-Id“
 *   404 = Konto/Liste nicht gefunden oder gesperrt; 200 = RSS 2.0 mit item/title/dc:creator/description(CDATA)/pubDate/guid/link
 *   guid: ab Snowflake-ID 2000000000000000000 die reine Beitrags-ID (isPermaLink="false"), davor die Adresse; link: <instanz>/<name>/status/<id>#m
 *   Medien in description: Foto <img src="<präfix>/pic/<encodeUrl(pfad)>">, Video nur Vorschaubild (<a…>Video<img …>), GIF als
 *   <video poster=…><source src="<präfix>/pic/<…video.twimg.com/tweet_video/….mp4>">; mit base64Media: /pic/enc/<base64url>;
 *   /pic/orig/… hängt „?name=orig“ an; ohne Rechner im Pfad ergänzt Nitter „pbs.twimg.com/“; /video/[enc/]<hmac>/<adresse>.
 *   Zitate, Karten, Artikel, Umfragen folgen nach „<hr/>“ – davon wird hier nichts übernommen (fremde Inhalte).
 * UNSICHER (nicht live geprüft, Tests nur mit nachgebildeten Antworten): wie viele Instanzen RSS überhaupt noch ausliefern, ob Instanzen
 * Bot-Schutzseiten (200 mit HTML) davorschalten, ob Cursor zwischen Instanzen austauschbar sind (sie stammen von X, daher vermutlich ja),
 * und wie sich Instanzen mit anderem „hostname“ in der Konfiguration verhalten (Präfix der Medienadressen wird deshalb nicht geprüft,
 * nur der dekodierte Pfad). Videos liefert RSS nicht als Datei – nur das Vorschaubild (+ Link zu X).
 * 18+: RSS hat KEIN Sensibel-Kennzeichen ⇒ jeder Beitrag gilt als 18+ (nsfw: true, platform.nsfw_known: false). Ohne adult=1 liefert der
 * Dienst deshalb nichts; die Webseite bietet die Quelle im SFW-Modus gar nicht an (Regel „fehlende Angabe → verwerfen“).
 * Kein HTML wird weitergegeben: nur Text (htmlToText) und geprüfte Medienadressen auf pbs.twimg.com / video.twimg.com.
 */
const M = require('../model');
const { hashtags } = require('./x');

const NAME = /^[A-Za-z0-9_]{1,15}$/, TID = /^[0-9]{5,25}$/, CURSOR = /^[A-Za-z0-9_-]{1,190}$/, LANG = /^[a-z]{2}$/;
const MAX_BYTES = 2 * 1024 * 1024, MAX_ITEMS = 100, MAX_Q = 200, MAX_WAIT = 10000;
const IMG_HOST = 'pbs.twimg.com', VID_HOST = 'video.twimg.com';

// ------------------------------------------------------------------ strenger RSS-Leser (nur die nötigen Felder)

const XML_ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };
/** XML-Text: nur die fünf festen Entitäten + Zahlen; alles andere bleibt wörtlich stehen (keine Expansion, keine DTD) */
function xmlText(s) {
    return String(s).replace(/&(#x[0-9a-f]{1,6}|#[0-9]{1,7}|[a-z]{2,6});/gi, (m, e) => {
        if (e[0] === '#') { const n = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10); return n > 0 && n <= 0x10ffff && !(n >= 0xd800 && n <= 0xdfff) ? String.fromCodePoint(n) : ''; }
        return Object.prototype.hasOwnProperty.call(XML_ENT, e) ? XML_ENT[e] : m;
    });
}
/** Inhalt von <tag>…</tag> in einem item: genau einmal CDATA ODER Text ohne weitere Tags; sonst '' */
function field(item, tag, attrs = false) {
    const t = tag.replace(':', '\\:');
    const m = new RegExp('<' + t + (attrs ? '(?:\\s+[a-zA-Z:]{1,20}\\s*=\\s*"[^"<>]{0,40}")*' : '') + '\\s*>([\\s\\S]*?)</' + t + '\\s*>').exec(item);
    if (!m) return '';
    const body = m[1];
    const cd = /^\s*<!\[CDATA\[([\s\S]*?)\]\]>\s*$/.exec(body);
    if (cd) return cd[1].includes(']]>') ? '' : cd[1];   // mehrere CDATA-Teile: nicht unser Format
    if (/[<>]/.test(body)) return '';   // verschachtelte Tags oder mehrere CDATA-Teile: nicht unser Format
    return xmlText(body);
}
/**
 * RSS 2.0 einer Nitter-Instanz → [{ guid, link, title, creator, pubDate, html }]. Wirft ApiError 502 bei allem, was nicht genau passt:
 * zu groß, DTD/Entitäten/Verarbeitungsanweisungen (außer der XML-Deklaration ganz vorn), kein <rss>/<channel>.
 */
function parseRss(xml) {
    if (typeof xml !== 'string') xml = Buffer.isBuffer(xml) ? xml.toString('utf8') : '';
    if (xml.length > MAX_BYTES) throw M.err(502, 'upstream_error', 'Nitter: Antwort zu groß.');
    const body = xml.replace(/^\uFEFF?\s*<\?xml\s[^?<>]{0,200}\?>/, '');
    if (/<!DOCTYPE|<!ENTITY|<!ELEMENT|<!ATTLIST|<\?/i.test(body)) throw M.err(502, 'upstream_error', 'Nitter: RSS mit DTD/Entitäten wird nicht gelesen.');
    if (!/^\s*<rss[\s>]/.test(body) || !/<channel[\s>]/.test(body) || !/<\/rss\s*>\s*$/.test(body)) throw M.err(502, 'upstream_error', 'Nitter: Antwort ist kein RSS.');
    const out = [];
    const re = /<item>([\s\S]*?)<\/item\s*>/g;
    let m;
    while ((m = re.exec(body)) && out.length < MAX_ITEMS) {
        const x = m[1];
        if (x.length > 200000) continue;
        out.push({ guid: field(x, 'guid', true).trim(), link: field(x, 'link').trim(), title: field(x, 'title').trim(), creator: field(x, 'dc:creator').trim(),
            pubDate: field(x, 'pubDate').trim(), html: field(x, 'description') });
    }
    return out;
}

// ------------------------------------------------------------------ Medienadressen der Instanz → Original bei X

const B64URL = /^[A-Za-z0-9_-]+={0,2}$/;
/** Nitter-Proxy-Adresse (/pic/…, /pic/orig/…, /pic/enc/…, /video/[enc/]<sig>/…) → https://pbs.twimg.com/… bzw. https://video.twimg.com/… oder '' */
function originalOf(src) {
    let s = String(src || '').trim();
    if (!s || s.length > 2000) return '';
    let path;
    if (s[0] === '/') path = s;
    else { let u; try { u = new URL(s); } catch (e) { return ''; } if (u.protocol !== 'https:' && u.protocol !== 'http:') return ''; path = u.pathname + u.search; }
    let m, enc, payload, orig = false, video = false;
    if ((m = /^\/pic\/orig\/(enc\/)?(.+)$/.exec(path))) { enc = !!m[1]; payload = m[2]; orig = true; }
    else if ((m = /^\/pic\/(enc\/)?(.+)$/.exec(path))) { enc = !!m[1]; payload = m[2]; }
    else if ((m = /^\/video\/(enc\/)?[^/]{1,64}\/(.+)$/.exec(path))) { enc = !!m[1]; payload = m[2]; video = true; }
    else return '';
    let url;
    try {
        if (enc) { if (!B64URL.test(payload)) return ''; url = Buffer.from(payload.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8'); }
        else url = decodeURIComponent(payload);
    } catch (e) { return ''; }
    if (/[\u0000-\u0020"'<>\\`]/.test(url)) return '';
    if (/^http:\/\//i.test(url) || /(^|\/)\.\.?(\/|$|\?)/.test(url)) return '';   // nur https, keine Punkt-Abschnitte (würde URL still auflösen)
    if (!/^https:\/\//i.test(url)) url = 'https://' + (url.includes('twimg.com') ? '' : IMG_HOST + '/') + url.replace(/^\/+/, '');
    let u; try { u = new URL(url); } catch (e) { return ''; }
    if (u.protocol !== 'https:' || u.username || u.password || u.port) return '';
    const host = u.hostname.toLowerCase();
    if (video ? host !== VID_HOST : (host !== IMG_HOST && host !== VID_HOST)) return '';
    if (!/^\/[A-Za-z0-9/_.-]{1,400}$/.test(u.pathname) || u.pathname.includes('..') || (!video && u.pathname.startsWith('/amplify_video/'))) return '';   // wie Nitter: amplify_video nie über /pic/
    let q = '';
    if (host === IMG_HOST) {   // nur bekannte Bild-Parameter, Rest fällt weg
        const fmt = u.searchParams.get('format'), name = orig ? 'orig' : u.searchParams.get('name');
        const parts = [];
        if (fmt && /^(jpg|jpeg|png|webp|gif)$/.test(fmt)) parts.push('format=' + fmt);
        if (name && /^(orig|large|medium|small|thumb|[0-9]{2,4}x[0-9]{2,4})$/.test(name)) parts.push('name=' + name);
        q = parts.length ? '?' + parts.join('&') : '';
    } else if (u.search) {
        const tag = u.searchParams.get('tag');
        q = tag && /^[0-9]{1,3}$/.test(tag) && [...u.searchParams.keys()].length === 1 ? '?tag=' + tag : '';
    }
    return 'https://' + host + u.pathname + q;
}
const attrOf = (tag, name) => { const m = new RegExp('\\s' + name + '\\s*=\\s*"([^"]{1,2000})"', 'i').exec(tag); return m ? M.decodeEntities(m[1]) : ''; };
/** Medien aus dem HTML eines Beitrags (nur vor dem ersten <hr>: der Beitrag selbst, ohne Zitat/Karte/Artikel) → SocialMedia[] */
function mediaOfHtml(html) {
    const own = String(html || '').split(/<hr\s*\/?>/i)[0].slice(0, 100000);
    const out = [];
    const re = /<video\b[^>]{0,2000}>[\s\S]{0,4000}?<\/video\s*>|<a\b[^>]{0,2000}>\s*<br\s*\/?>\s*Video\s*<br\s*\/?>\s*<img\b[^>]{0,2000}>\s*<\/a\s*>|<img\b[^>]{0,2000}>/gi;
    let m;
    while ((m = re.exec(own)) && out.length < 4) {
        const t = m[0];
        if (/^<video/i.test(t)) {   // GIF: mp4 auf video.twimg.com, Vorschaubild auf pbs.twimg.com
            const src = /<source\b[^>]{0,2000}>/i.exec(t), url = src ? originalOf(attrOf(src[0], 'src')) : '', poster = originalOf(attrOf(t, 'poster'));
            if (url && new URL(url).hostname === VID_HOST && /\.mp4$/.test(new URL(url).pathname)) { const x = M.media('gif', url, { preview: poster.startsWith('https://' + IMG_HOST + '/') ? poster : '', audio: false }); if (x) out.push(x); }
            continue;
        }
        const img = /<img\b[^>]{0,2000}>/i.exec(t), url = img ? originalOf(attrOf(img[0], 'src')) : '';
        if (!url || new URL(url).hostname !== IMG_HOST) continue;   // Bilder nur von pbs.twimg.com
        const isVideo = /^<a/i.test(t);
        const x = M.media('image', url, { preview: url, alt: isVideo ? 'Video – nur Vorschaubild, abspielen auf X' : '' });
        if (x) out.push(x);
    }
    return out;
}

// ------------------------------------------------------------------ Beiträge

const PLACEHOLDER = /^(Image|Video|Gif|Media)$/;
/** item → SocialPost oder null (Reposts, fremde/kaputte Einträge fallen weg) */
function postOf(it, host) {
    const title = M.text(it.title, 4000);
    if (/^RT by @[A-Za-z0-9_]{1,15}: /.test(title)) return null;   // Reposts: wie bei der offiziellen API ausgeschlossen
    const name = String(it.creator || '').replace(/^@/, '');
    if (!NAME.test(name)) return null;
    let id = TID.test(it.guid) ? it.guid : '';
    if (!id) { const lm = /\/status\/([0-9]{5,25})(?:[#?/].*)?$/.exec(it.link || '') || /\/status\/([0-9]{5,25})(?:[#?/].*)?$/.exec(it.guid || ''); id = lm ? lm[1] : ''; }
    if (!id) return null;
    const own = String(it.html || '').split(/<hr\s*\/?>/i)[0];
    const p = /^\s*<p>([\s\S]*?)<\/p>/i.exec(own);
    let text = p ? M.htmlToText(p[1], 4000) : '';
    if (!text) { const t = title.replace(/^(Pinned: |R to @[A-Za-z0-9_]{1,15}: )/, ''); text = PLACEHOLDER.test(t) ? '' : t; }
    const tags = [];
    for (const h of text.matchAll(/(?:^|[^\p{L}\p{N}_&])#([\p{L}\p{N}_]{1,60})/gu)) { const t = h[1].toLowerCase(); if (!tags.includes(t)) tags.push(t); if (tags.length >= 30) break; }
    return M.post({ provider: 'x', id, url: 'https://x.com/' + name + '/status/' + id,
        author: { handle: '@' + name, url: 'https://x.com/' + name }, description: text, media: mediaOfHtml(it.html),
        nsfw: true, created_at: it.pubDate, source: '@' + name,
        platform: { nsfw_known: false, via: 'nitter', instance: host, reply: /^R to @/.test(title), pinned: /^Pinned: /.test(title) }, tags });
}

// ------------------------------------------------------------------ Anbieter

/** Gründe für die Webseite (nur Besitzerin sieht sie): feste Wörter, nie Adressen, Konten oder Suchtexte */
const LOCAL_REASON = { no_sessions: 'local_no_sessions', rate_limited: 'local_rate_limited', offline: 'local_offline', timeout: 'local_offline' };
const REASON_TEXT = {
    local_no_sessions: 'Eigene Nitter-Instanz: kein X-Konto hinterlegt (auf dem Server: ghostnode nitter konto).',
    local_rate_limited: 'Eigene Nitter-Instanz: X bremst das hinterlegte Konto gerade (später erneut; zweites Konto: ghostnode nitter konto).',
    local_offline: 'Eigene Nitter-Instanz antwortet nicht (ghostnode nitter status).',
    local_error: 'Eigene Nitter-Instanz liefert kein RSS (ghostnode nitter status).',
    public_blocked: 'Fremde Nitter-Instanzen blockieren das Abrufen (RSS gesperrt, Bot-Schutz) oder sind zurückgestellt.',
    all_paused: 'Alle Nitter-Instanzen sind gerade zurückgestellt.',
};

module.exports = function create({ cfg, http, now, sleep = ms => new Promise(r => setTimeout(r, ms)) }) {
    const c = cfg.nitter;
    const gap = Math.max(2000, c.intervalMs || 2000), backoff = Math.max(60000, c.backoffMs || 600000), localBackoff = Math.max(10000, c.localBackoffMs || 60000);
    // Reihenfolge: eigene Instanz (nur 127.0.0.1, http) zuerst, dann die fremden (immer https) als Rückfall
    const hosts = (c.local ? [{ id: c.local.id, base: 'http://' + c.local.id, local: true }] : []).concat(c.instances.map(h => ({ id: h, base: 'https://' + h, local: false })));
    const st = new Map();   // Rechner → { nextAt, until, okAt, failAt, error, ok, fail }
    const S = h => { let s = st.get(h); if (!s) { s = { nextAt: 0, until: 0, okAt: 0, failAt: 0, error: '', ok: 0, fail: 0 }; st.set(h, s); } return s; };
    const on = () => c.mode !== 'aus' && hosts.length > 0;
    const iso = t => (t ? new Date(t).toISOString() : '');
    function failed(h, code) { const s = S(h.id); s.fail++; s.failAt = now(); s.until = now() + (h.local ? localBackoff : backoff); s.error = String(code || 'error').replace(/[^a-z0-9_]/g, '').slice(0, 40) || 'error'; }
    function succeeded(h) { const s = S(h.id); s.ok++; s.okAt = now(); s.until = 0; s.error = ''; }
    /** Grund für „nichts bekommen“: eigene Instanz zuerst (die fremden sind ohnehin oft gesperrt), sonst die fremden */
    function reasonOf(skippedAll) {
        const loc = hosts.find(h => h.local);
        let reason = '', pub = '';
        if (loc) { const e = S(loc.id).error; reason = LOCAL_REASON[e] || (e ? 'local_error' : ''); }
        if (hosts.some(h => !h.local)) pub = skippedAll ? 'all_paused' : 'public_blocked';
        if (!reason) reason = pub || 'all_paused';
        const text = [REASON_TEXT[reason], reason !== pub && pub ? REASON_TEXT[pub] : ''].filter(Boolean).join(' ');
        return { reason, public: pub, text };
    }

    /**
     * Ein RSS-Weg reihum über die Instanzen. Zurückgestellte und gerade ausgelastete Instanzen werden übersprungen; jede Instanz höchstens
     * 1 Abruf je gap. Fehler/Zeitüberschreitung/HTTP≠200/kein RSS ⇒ Instanz zurückstellen, nächste. Alle 404 ⇒ 404. Wirft nie mit Adresse.
     * Die eigene Instanz meldet „kein Konto“ als 429 („Instance has no auth tokens“, src/nitter.nim) – das wird hier als no_sessions erkannt.
     */
    async function rss(path, alt) {
        let tried = 0, notFound = 0, busy = 0;
        for (const h of hosts) {
            const s = S(h.id), t = now();
            if (s.until > t) continue;
            const at = Math.max(t, s.nextAt);
            if (at - t > MAX_WAIT) { busy++; continue; }
            s.nextAt = at + gap;
            if (at > t) await sleep(at - t);
            tried++;
            const tryPath = p => http('nitter', h.base + p, { as: 'text', okStatus: h.local ? [401, 403, 404, 410, 429, 451, 500, 502, 503] : [401, 403, 404, 410, 451], redirects: 0, timeout: c.timeoutMs || 10000, maxBytes: MAX_BYTES,
                    headers: { 'User-Agent': c.userAgent, Accept: 'application/rss+xml, application/xml;q=0.9, text/xml;q=0.8' } });
            try {
                let r = await tryPath(path);
                if (r.status === 403 && alt) { s.nextAt = now() + 2 * gap; await sleep(gap); r = await tryPath(alt); }   // Reiter abgeschaltet: einmal die normale Liste
                if (r.status === 404) { notFound++; succeeded(h); continue; }   // Instanz antwortet – das Konto gibt es dort nicht (Nitter selbst antwortet nie mit 410)
                if (r.status === 429 && h.local) { failed(h, /no auth tokens/i.test(String(r.data || '')) ? 'no_sessions' : 'rate_limited'); continue; }
                if (r.status !== 200) { failed(h, 'http_' + r.status); continue; }
                const items = parseRss(r.data);
                succeeded(h);
                const cur = String((r.headers && (r.headers['min-id'] || r.headers['Min-Id'])) || '');
                return { items, cursor: CURSOR.test(cur) ? cur : '', host: h.id, local: h.local };
            } catch (e) {
                failed(h, e && e.offline ? 'offline' : e && e.code === 'upstream_timeout' ? 'timeout' : e && e.code === 'upstream_error' && /RSS|DTD|groß/.test(e.message) ? 'no_rss' : e && e.code);
            }
        }
        if (tried && notFound === tried) throw M.err(404, 'not_found', 'Bei X (über Nitter) nicht gefunden.');
        if (!tried) {
            const next = Math.min(...hosts.map(h => S(h.id).until).filter(u => u > now()), Infinity), why = reasonOf(true);
            throw M.err(busy ? 429 : 503, busy ? 'upstream_budget' : 'provider_paused', busy ? 'Nitter-Instanzen ausgelastet – kurz warten.' : 'Alle Nitter-Instanzen sind gerade zurückgestellt. ' + why.text,
                { retry_after: Number.isFinite(next) ? Math.max(1, Math.ceil((next - now()) / 1000)) : 60, reason: busy ? '' : why.reason, public: busy ? '' : why.public });
        }
        const why = reasonOf(false);
        throw M.err(502, 'upstream_error', 'Keine Nitter-Instanz lieferte RSS. ' + why.text, { reason: why.reason, public: why.public });
    }
    const list = (r, onlyMedia) => {
        const items = r.items.map(i => postOf(i, r.host)).filter(Boolean).filter(p => !onlyMedia || p.media.length);
        return { items, cursor: r.items.length ? r.cursor : '' };
    };

    return {
        id: 'nitter', label: 'X (Nitter)', verdict: 'grauzone',
        onlyClients: ['owner'],   // nur der Besitzerin-Schlüssel der Webseite – nie der Bot (auch nicht BOTOWNER), nie andere Aufrufer
        status() {
            const e = on(), t = now();
            return { enabled: e, mode: e ? 'nitter' : '', grey: true, access: c.mode, local: !!c.local,
                caps: { feed: e, post: false, user: false, search: e, autocomplete: false },
                hint: !hosts.length ? 'aus – keine Instanz (eigene: ghostnode nitter install · fremde: ghostnode socialapi nitter instanzen a.b,c.d)'
                    : c.mode === 'aus' ? 'aus (ghostnode socialapi nitter besitzerin)'
                    : 'Nitter-RSS über ' + (c.local ? 'die eigene Instanz' + (c.instances.length ? ' zuerst, dann ' : '') : '') + (c.instances.length ? c.instances.length + ' fremde Instanz(en)' : '') + ' – Grauzone, nur Besitzerin',
                instances: hosts.map(h => { const s = S(h.id); return { host: h.id, local: h.local, state: s.until > t ? 'zurueckgestellt' : s.okAt && s.okAt >= s.failAt ? 'ok' : s.failAt ? 'fehler' : 'unbekannt',
                    last_ok: iso(s.okAt), last_fail: iso(s.failAt), error: s.error, retry_after: s.until > t ? Math.ceil((s.until - t) / 1000) : 0, ok: s.ok, fail: s.fail }; }) };
        },
        key(type, id) {
            id = String(id || '').trim().replace(/^@/, '');
            if (!NAME.test(id)) throw M.err(400, 'bad_request', 'Ungültiger X-Name (1–15 Zeichen: Buchstaben, Ziffern, _).');
            return id.toLowerCase();
        },
        searchKey(q, { source }) { return hashtags(q).join(' ') + '|' + (LANG.test(String(source || '').toLowerCase()) ? String(source).toLowerCase() : ''); },
        sorts: ['new'], maxLimit: 50, feedTypes: ['statuses', 'media'], searchTypes: ['hashtags'], qMax: 700,
        async feed(name, { cursor, kind }) {
            const cur = CURSOR.test(cursor || '') ? '?cursor=' + encodeURIComponent(cursor) : '';
            if (kind === 'media') {   // Medien-Reiter; ist er auf der Instanz abgeschaltet (403), dort die normale Liste, nur Beiträge mit Medien
                const r = await rss('/' + name + '/media/rss' + cur, '/' + name + '/rss' + cur);
                return list(r, true);
            }
            return list(await rss('/' + name + '/rss' + cur), false);
        },
        async search(q, { type, source, cursor }) {
            if (type !== 'hashtags') throw M.err(501, 'not_supported', 'Über Nitter gibt es hier nur Hashtags.');
            const tags = hashtags(q), lang = String(source || '').toLowerCase();
            if (lang && !LANG.test(lang)) throw M.err(400, 'bad_request', 'Ungültige Sprache (zwei Buchstaben, z. B. de).');
            const or = tags.map(t => '#' + t).join(' OR '), text = (tags.length > 1 ? '(' + or + ')' : or) + (lang ? ' lang:' + lang : '');
            if (text.length > MAX_Q) throw M.err(400, 'query_too_long', 'Zu viele oder zu lange Hashtags für eine Nitter-Suche (höchstens 200 Zeichen).');
            if (cursor && !CURSOR.test(cursor)) throw M.err(400, 'bad_request', 'Ungültiger Cursor.');
            const r = await rss('/search/rss?f=tweets&q=' + encodeURIComponent(text) + '&f-media=on&e-nativeretweets=on' + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
            return list(r, true);
        },
        async post() { throw M.err(501, 'not_supported', 'Nitter-RSS hat keine Einzelbeiträge.'); },
        async user() { throw M.err(501, 'not_supported', 'Nitter-RSS hat keine Profile.'); },
        async autocomplete() { throw M.err(501, 'not_supported', 'Nitter hat keine Vorschläge.'); },
    };
};
module.exports.parseRss = parseRss;
module.exports.originalOf = originalOf;
module.exports.mediaOfHtml = mediaOfHtml;
module.exports.postOf = postOf;
