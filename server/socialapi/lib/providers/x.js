// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * X (früher Twitter) über die offizielle API v2 mit App-Bearer-Token – offiziell, für alle, aber kostenpflichtig
 * (Bezahlen nach Verbrauch: je gelesenem Beitrag, docs.x.com/x-api/getting-started/pricing, Stand 2026-12-04).
 * Deshalb: aus ohne X_BEARER_TOKEN, hartes Tagesbudget (SOCIALAPI_X_DAILY_READS), kleine Seiten, lange Laufzeiten im Zwischenspeicher.
 * Endpunkte nach docs.x.com (users/by/username, users/:id/tweets, tweets/:id, tweets/search/recent; Such-Operatoren wie has:media,
 * -is:retweet, lang:, Länge einer Abfrage höchstens 512 Zeichen, max_results 10–100, Seiten über next_token). Eigene Umsetzung.
 * Hashtags (Suche type=hashtags): q = Hashtags mit Leerzeichen (ohne/mit #, höchstens 10, je ^[\p{L}\p{N}_]{1,60}$), source = Sprache
 * (zwei Buchstaben, optional) → „(#a OR #b) has:media -is:retweet lang:de“. Sortiert und klein geschrieben, damit gleiche Listen sich
 * einen Eintrag im Zwischenspeicher teilen (der zahlt nur einmal).
 * Tagesbudget: vor jedem Abruf wird die volle Seitengröße reserviert (unter einer Sperre – gleichzeitige Anfragen können es nicht
 * überziehen), danach wird nicht Geliefertes zurückgebucht; Fehler ⇒ alles zurück. Mehrere Worker: fester Anteil je Worker.
 * KEIN inoffizieller Zugang hier (interne Schnittstellen, Gast-Token, Konto-Cookies): gegen die Nutzungsbedingungen, meist nur
 * mit Umgehung der Anmeldung – wird bewusst nicht gebaut (docs/social-api.md 3.2). Nitter-RSS ist ein eigener Anbieter (nitter.js,
 * Grauzone, nur Besitzerin – ausdrücklicher Wunsch 2026-12-07, docs/social-api.md 3.2b).
 */
const M = require('../model');

const NAME = /^[A-Za-z0-9_]{1,15}$/, TID = /^[0-9]{5,25}$/, PAGE = /^[A-Za-z0-9_-]{1,200}$/;
const TAG = /^[\p{L}\p{N}_]{1,60}$/u, LANG = /^[a-z]{2}$/, MAX_TAGS = 10, MAX_QUERY = 512;
const FIELDS = 'tweet.fields=created_at,public_metrics,possibly_sensitive,lang,attachments,author_id,entities&expansions=attachments.media_keys,author_id'
    + '&media.fields=type,url,preview_image_url,width,height,alt_text,duration_ms,variants&user.fields=username,name,profile_image_url';
const API = 'https://api.x.com/2/';
const VIDEO_HOST = /^https:\/\/video\.twimg\.com\//;

/** Hashtags prüfen: „#Fox  wolf“ → ['fox', 'wolf'] (ohne #, klein, sortiert, doppelte raus); ungültig ⇒ Fehler 400 */
function hashtags(q) {
    const out = [];
    for (const raw of String(q || '').split(/[\s,]+/).filter(Boolean)) {
        const t = raw.replace(/^#/, '').toLowerCase();
        if (!TAG.test(t)) throw M.err(400, 'bad_request', 'Ungültiger Hashtag (1–60 Zeichen: Buchstaben, Ziffern, _).');
        if (!out.includes(t)) out.push(t);
    }
    if (!out.length) throw M.err(400, 'bad_request', 'Kein Hashtag angegeben.');
    if (out.length > MAX_TAGS) throw M.err(400, 'bad_request', 'Höchstens ' + MAX_TAGS + ' Hashtags je Abfrage.');
    return out.sort();
}
/** Suchabfrage für Hashtags: ODER-verknüpft, nur Beiträge mit Medien, keine Reposts, optional eine Sprache; > 512 Zeichen ⇒ Fehler 400 */
function hashtagQuery(tags, lang = '') {
    if (lang && !LANG.test(lang)) throw M.err(400, 'bad_request', 'Ungültige Sprache (zwei Buchstaben, z. B. de).');
    const or = tags.map(t => '#' + t).join(' OR ');
    const q = (tags.length > 1 ? '(' + or + ')' : or) + ' has:media -is:retweet' + (lang ? ' lang:' + lang : '');
    if (q.length > MAX_QUERY) throw M.err(400, 'query_too_long', 'Zu viele oder zu lange Hashtags für eine Abfrage bei X.');
    return q;
}
/** Medium der API v2 → SocialMedia: Fotos direkt, Videos/GIFs aus „variants“ (mp4 nach Bitrate, HLS-Liste) */
function mediaOf(m) {
    if (!m || typeof m !== 'object') return null;
    const opt = { preview: m.preview_image_url || m.url, width: m.width, height: m.height, alt: m.alt_text, altMax: 4000 };
    if (m.type === 'photo') return M.media('image', m.url, opt);
    if (m.type !== 'video' && m.type !== 'animated_gif') return null;
    const vs = (Array.isArray(m.variants) ? m.variants : []).filter(v => v && VIDEO_HOST.test(String(v.url || '')));
    const mp4 = (max) => vs.filter(v => v.content_type === 'video/mp4' && (!max || (Number(v.bit_rate) || 0) <= max)).sort((a, b) => (Number(b.bit_rate) || 0) - (Number(a.bit_rate) || 0))[0];
    const hi = mp4(2500000) || mp4(0), lo = mp4(1000000), hls = vs.find(v => v.content_type === 'application/x-mpegURL');
    if (!hi) return null;   // ohne abspielbare Fassung nichts (nie das Standbild als „Video“)
    const gif = m.type === 'animated_gif';
    return M.media(gif ? 'gif' : 'video', hi.url, Object.assign(opt, { sd: lo && lo.url !== hi.url ? lo.url : '', hls: gif || !hls ? '' : hls.url,
        duration: m.duration_ms != null ? Number(m.duration_ms) / 1000 : undefined, audio: gif ? false : undefined }));
}

function create({ cfg, http, kv, now }) {
    const c = cfg.x, workers = Math.max(1, cfg.workers || 1);
    const limit = () => (workers > 1 ? Math.floor(c.dailyReads / workers) : c.dailyReads);   // Anteil dieses Workers
    const on = () => c.mode !== 'aus' && !!c.bearer && limit() > 0;
    const day = () => 'x-reads|' + new Date(now()).toISOString().slice(0, 10) + (workers > 1 ? '|w' + (cfg.workerSlot || 0) : '');
    let chain = Promise.resolve();
    const locked = fn => { const p = chain.then(fn, fn); chain = p.then(() => {}, () => {}); return p; };   // eins nach dem anderen (atomar in diesem Worker)
    /** vor dem Abruf n Lesezugriffe fest einplanen → Beleg { k, n }; reicht das Budget nicht ⇒ 429, nichts abgerufen */
    const reserve = n => locked(async () => {
        const k = day(), used = Number(await kv.get(k)) || 0;
        if (used + n > limit()) throw M.err(429, 'budget_exhausted', 'Tagesbudget für X ist aufgebraucht.', { retry_after: 3600 });
        await kv.set(k, used + n, 2 * 86400);
        return { k, n };
    });
    /** nach dem Abruf: nur Gelieferte bleiben verbucht (Fehler ⇒ got = 0) */
    const settle = (r, got) => (got >= r.n ? Promise.resolve() : locked(async () => {
        const used = Number(await kv.get(r.k)) || 0;
        await kv.set(r.k, Math.max(0, used - (r.n - Math.max(0, got))), 2 * 86400);
    }));
    async function paid(n, fn) {   // fn() → { items, … } oder Wert mit count
        const r = await reserve(n);
        let out;
        try { out = await fn(); } catch (e) { await settle(r, 0); throw e; }
        await settle(r, out.count);
        return out;
    }
    async function api(path) { return (await http('x', API + path, { headers: { Authorization: 'Bearer ' + c.bearer } })).data || {}; }
    const userUrl = u => (NAME.test(String(u && u.username || '')) ? 'https://x.com/' + u.username : '');
    function postsOf(j) {
        const data = Array.isArray(j.data) ? j.data : (j.data ? [j.data] : []), inc = j.includes || {};
        const users = new Map((inc.users || []).map(u => [u.id, u])), media = new Map((inc.media || []).map(m => [m.media_key, m]));
        return data.filter(t => t && TID.test(String(t.id))).map(t => {
            const u = users.get(t.author_id) || {}, pm = t.public_metrics || {};
            const ms = ((t.attachments && t.attachments.media_keys) || []).map(k => mediaOf(media.get(k))).filter(Boolean);
            const tags = ((t.entities && Array.isArray(t.entities.hashtags)) ? t.entities.hashtags : []).map(h => String(h && h.tag || '').toLowerCase()).filter(h => TAG.test(h));
            return M.post({ provider: 'x', id: t.id, url: userUrl(u) ? userUrl(u) + '/status/' + t.id : 'https://x.com/i/status/' + t.id,
                author: { id: t.author_id, handle: u.username ? '@' + u.username : '', name: u.name, url: userUrl(u), avatar: u.profile_image_url },
                description: t.text, media: ms, likes: pm.like_count, comments: pm.reply_count, shares: (Number(pm.retweet_count) || 0) + (Number(pm.quote_count) || 0), views: pm.impression_count || null,
                nsfw: t.possibly_sensitive === true, created_at: t.created_at, source: u.username ? '@' + u.username : '', lang: t.lang, platform: { nsfw_known: typeof t.possibly_sensitive === 'boolean' }, tags });
        });
    }
    function check(j) {   // API v2 meldet „nicht gefunden“ als 200 mit errors[]
        if (!j.data && Array.isArray(j.errors) && j.errors.length) {
            const t = String(j.errors[0].type || ''), d = String(j.errors[0].detail || '');
            if (/resource-not-found/.test(t)) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            if (/not-authorized|forbidden/i.test(t) || /suspended|protected/i.test(d)) throw M.err(410, 'gone', 'Bei X nicht (mehr) öffentlich.');
            throw M.err(502, 'upstream_error', 'X: unerwartete Antwort.');
        }
        return j;
    }
    const list = j => { const items = postsOf(j); return { items, cursor: M.text((j.meta && PAGE.test(String(j.meta.next_token || '')) && j.meta.next_token) || '', 200), count: items.length }; };
    const strip = r => ({ items: r.items, cursor: r.cursor });
    async function lookup(name) {
        const k = 'x-user|' + name.toLowerCase(), hit = await kv.get(k);
        if (hit) return hit;
        const out = await paid(1, async () => {
            const j = check(await api('users/by/username/' + name + '?user.fields=created_at,description,profile_image_url,public_metrics,protected,verified'));
            const d = j.data; if (!d || !d.id) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            const pm = d.public_metrics || {};
            return { count: 1, id: String(d.id), protected: d.protected === true, user: M.user({ provider: 'x', id: d.id, handle: '@' + d.username, name: d.name, url: userUrl(d), description: d.description, avatar: d.profile_image_url,
                followers: pm.followers_count, following: pm.following_count, posts: pm.tweet_count, created_at: d.created_at, platform: { protected: d.protected === true, verified: d.verified === true } }) };
        });
        const keep = { id: out.id, protected: out.protected, user: out.user };
        await kv.set(k, keep, cfg.ttl.x.user);
        return keep;
    }
    return {
        id: 'x', label: 'X', verdict: 'offiziell',
        status() {
            const e = on();
            return { enabled: e, mode: e ? 'api' : '', grey: false, access: c.mode, caps: { feed: e, post: e, user: e, search: e, autocomplete: false },
                hint: e ? 'offizielle API v2 (kostenpflichtig, Tagesbudget ' + c.dailyReads + ' Lesezugriffe' + (workers > 1 ? ', ' + limit() + ' je Worker' : '') + ') – ' + (c.mode === 'alle' ? 'für alle freigegeben' : 'nur Besitzerin')
                    : c.mode === 'aus' ? 'aus (ghostnode socialapi x besitzerin|alle)'
                    : !c.bearer ? 'aus – kein X_BEARER_TOKEN (ghostnode socialapi zugang; offizielle API kostet je Abruf; inoffizieller Zugang wird nicht gebaut)'
                    : 'aus – Tagesbudget 0 (SOCIALAPI_X_DAILY_READS über ghostnode socialapi zugang)' };
        },
        async budget() { return Object.assign({ used: Number(await kv.get(day())) || 0, limit: limit() }, workers > 1 ? { workers, total: c.dailyReads } : {}); },
        key(type, id) {
            id = String(id || '').replace(/^@/, '');
            if (type === 'feed' || type === 'user') { if (!NAME.test(id)) throw M.err(400, 'bad_request', 'Ungültiger X-Name.'); return id.toLowerCase(); }
            if (type === 'post') { if (!TID.test(id)) throw M.err(400, 'bad_request', 'Ungültige Beitrags-ID.'); return id; }
            return id;
        },
        /** feste Schreibweise für den Zwischenspeicher (prüft dabei schon – Ungültiges kostet nichts) */
        searchKey(q, { type, source }) { return type === 'hashtags' ? hashtags(q).join(' ') + '|' + (LANG.test(String(source || '').toLowerCase()) ? String(source).toLowerCase() : '') : q; },
        sorts: ['new'], maxLimit: 25, searchTypes: ['posts', 'hashtags'], qMax: 700,
        async feed(name, { limit: lim, cursor }) {
            const u = await lookup(name);
            if (u.protected) throw M.err(410, 'gone', 'Dieses X-Konto ist nicht öffentlich.');
            const n = Math.min(20, Math.max(5, lim));
            return strip(await paid(n, async () => list(check(await api('users/' + u.id + '/tweets?max_results=' + n + '&exclude=retweets,replies&' + FIELDS + (PAGE.test(cursor || '') ? '&pagination_token=' + cursor : ''))))));
        },
        async post(id) {
            const r = await paid(1, async () => list(check(await api('tweets/' + id + '?' + FIELDS))));
            if (!r.items.length) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            return { item: r.items[0] };
        },
        async user(name) { return { item: (await lookup(name)).user }; },
        async search(q, { type, limit: lim, source, cursor }) {
            if (type === 'users') throw M.err(501, 'not_supported', 'Konten suchen ist bei X nicht eingebaut.');
            let query;
            if (type === 'hashtags') query = hashtagQuery(hashtags(q), String(source || '').toLowerCase());   // alles geprüft, bevor etwas kostet
            else { if (source) throw M.err(400, 'bad_request', '„source“ gibt es hier nicht.'); query = q + ' -is:retweet'; if (query.length > MAX_QUERY) throw M.err(400, 'query_too_long', 'Suchanfrage zu lang für X.'); }
            if (cursor && !PAGE.test(cursor)) throw M.err(400, 'bad_request', 'Ungültiger Cursor.');   // nie still Seite 1 (kostet)
            const n = Math.min(25, Math.max(10, lim));
            return strip(await paid(n, async () => list(check(await api('tweets/search/recent?max_results=' + n + '&query=' + encodeURIComponent(query) + '&' + FIELDS
                + (PAGE.test(cursor || '') ? '&next_token=' + cursor : ''))))));
        },
        async autocomplete() { throw M.err(501, 'not_supported', 'X bietet über die offizielle API keine Vorschläge.'); },
    };
}
module.exports = create;
module.exports.hashtags = hashtags;
module.exports.hashtagQuery = hashtagQuery;
module.exports.mediaOf = mediaOf;
