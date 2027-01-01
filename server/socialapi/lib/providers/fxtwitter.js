// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * FxTwitter (api.fxtwitter.com) als Quelle „X“ – öffentliche JSON-API des MIT-Projekts FxEmbed (github.com/FxEmbed/FxEmbed) eines Dritten.
 * Eigene Umsetzung; gelesen wurde nur die öffentliche API-Beschreibung (docs.fxembed.com) und am 2026-12-05 einmal die Antwortform
 * für ein öffentliches, jugendfreies Konto (NASA) vom Container aus:
 *   GET /2/profile/<name>                         → { code, user: { screen_name, name, description, avatar_url, banner_url, followers, … } }
 *   GET /2/profile/<name>/statuses?count=&cursor= → { code, results: [Status], cursor: { top, bottom } }   (bottom = nächste Seite)
 *   GET /2/profile/<name>/media?count=&cursor=    → gleiche Form (lieferte beim Test 404 – dann Rückfall auf statuses, nur mit Medien)
 *   GET /2/status/<id>                            → { status: Status }
 *   GET /2/search                                 → 503 (abgeschaltet) – darum keine Suche.
 *   Status: id, url, text, author{screen_name,name,avatar_url}, created_timestamp, likes, replies, reposts, views, lang,
 *           possibly_sensitive, media.all[{ type photo|video|gif, url, thumbnail_url, width, height, altText, duration, formats[{url,container,bitrate}] }]
 *   Fotos: pbs.twimg.com, Videos/GIFs: video.twimg.com (mp4 + HLS .m3u8).
 * Einstufung: GRAUZONE (Dritter, der X ohne offizielle API ausliest) – SOCIALAPI_FXTWITTER=aus|besitzerin|alle, Vorgabe besitzerin.
 * Ob X/FxTwitter 18+-Medien (possibly_sensitive) überhaupt ausliefert, ließ sich nicht prüfen; fehlt das Kennzeichen, gilt der Beitrag als 18+.
 */
const M = require('../model');

const API = 'https://api.fxtwitter.com/2/';
const NAME = /^[A-Za-z0-9_]{1,15}$/, TID = /^[0-9]{5,25}$/, CURSOR = /^[A-Za-z0-9_=-]{1,200}$/;

module.exports = function create({ cfg, http }) {
    const c = cfg.fxtwitter, on = () => c.mode !== 'aus';
    let lastError = '';
    async function get(path) {
        try {
            const r = await http('fxtwitter', API + path, { headers: { 'User-Agent': c.userAgent }, timeout: 15000 });
            const j = r.data;
            if (!j || typeof j !== 'object') { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'FxTwitter: unerwartete Antwort.'); }
            if (j.code === 404) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            if (j.code === 401 || j.code === 403) throw M.err(410, 'gone', 'Bei X nicht (mehr) öffentlich.');
            lastError = '';
            return j;
        } catch (e) { if (e && e.status !== 404 && e.status !== 410) lastError = e && e.code ? String(e.code) : 'error'; throw e; }
    }
    const best = (formats, max) => (Array.isArray(formats) ? formats : []).filter(f => f && f.container === 'mp4' && /^https:\/\/video\.twimg\.com\//.test(String(f.url || '')) && (!max || (Number(f.bitrate) || 0) <= max))
        .sort((a, b) => (Number(b.bitrate) || 0) - (Number(a.bitrate) || 0))[0];
    function mediaOf(m) {
        if (!m || typeof m !== 'object') return null;
        if (m.type === 'photo') return M.media('image', m.url, { preview: /\?name=orig$/.test(String(m.url || '')) ? String(m.url).replace(/name=orig$/, 'name=small') : m.url, width: m.width, height: m.height, alt: m.altText, altMax: 4000 });
        if (m.type === 'video' || m.type === 'gif') {
            const hls = (Array.isArray(m.formats) ? m.formats : []).find(f => f && f.container === 'm3u8');
            const hi = best(m.formats, 2500000), lo = best(m.formats, 1000000);
            return M.media(m.type === 'gif' ? 'gif' : 'video', hi ? hi.url : m.url, { preview: m.thumbnail_url, sd: lo && hi && lo.url !== hi.url ? lo.url : '', hls: m.type === 'gif' ? '' : hls && hls.url,
                width: m.width, height: m.height, duration: m.duration, audio: m.type === 'gif' ? false : undefined });
        }
        return null;
    }
    function postOf(s) {
        if (!s || !TID.test(String(s.id || ''))) return null;
        const a = s.author || {}, name = NAME.test(String(a.screen_name || '')) ? a.screen_name : '';
        const media = ((s.media && Array.isArray(s.media.all)) ? s.media.all : []).map(mediaOf).filter(Boolean);
        const known = typeof s.possibly_sensitive === 'boolean';
        return M.post({
            provider: 'x', id: String(s.id), url: name ? 'https://x.com/' + name + '/status/' + s.id : 'https://x.com/i/status/' + s.id,
            author: { id: a.id, handle: name ? '@' + name : '', name: a.name, url: name ? 'https://x.com/' + name : '', avatar: a.avatar_url },
            description: s.text, media, likes: s.likes, comments: s.replies, shares: (Number(s.reposts) || 0) + (Number(s.quotes) || 0), views: s.views,
            nsfw: known ? s.possibly_sensitive === true : true, created_at: s.created_timestamp || s.created_at, source: name ? '@' + name : '', lang: s.lang,
            platform: { nsfw_known: known, via: 'fxtwitter', repost: !!(s.reposted_by && s.reposted_by.screen_name) },
        });
    }
    const listOf = j => ({ items: (Array.isArray(j.results) ? j.results : []).map(postOf).filter(Boolean),
        cursor: j.cursor && CURSOR.test(String(j.cursor.bottom || '')) ? String(j.cursor.bottom) : '' });

    return {
        id: 'fxtwitter', label: 'X (FxTwitter)', verdict: 'grauzone',
        status() {
            const e = on();
            return { enabled: e, mode: e ? 'fxtwitter' : '', grey: true, access: c.mode,
                caps: { feed: e, post: e, user: e, search: false, autocomplete: false },
                hint: !e ? 'aus (ghostnode socialapi fxtwitter an)' : 'FxTwitter (Dritter, ohne offizielle X-API) – Grauzone, ' + (c.mode === 'alle' ? 'für alle freigegeben' : 'nur Besitzerin') + (lastError ? ' – letzter Fehler: ' + lastError : '') };
        },
        key(type, id) {
            id = String(id || '').trim();
            if (type === 'post') {
                const m = /^(?:https:\/\/(?:www\.)?(?:x|twitter|fxtwitter|fixupx)\.com\/[A-Za-z0-9_]{1,15}\/status\/)?([0-9]{5,25})(?:[/?#].*)?$/.exec(id);
                if (!m) throw M.err(400, 'bad_request', 'Ungültige Beitrags-ID.');
                return m[1];
            }
            id = id.replace(/^@/, '');
            if (!NAME.test(id)) throw M.err(400, 'bad_request', 'Ungültiger X-Name (1–15 Zeichen: Buchstaben, Ziffern, _).');
            return id.toLowerCase();
        },
        sorts: ['new'], maxLimit: 50, feedTypes: ['statuses', 'media'],
        async feed(name, { limit, cursor, kind }) {
            const cur = CURSOR.test(cursor || '') ? '&cursor=' + encodeURIComponent(cursor) : '';
            if (kind === 'media') {
                try { const r = listOf(await get('profile/' + name + '/media?count=' + limit + cur)); if (r.items.length) return r; }
                catch (e) { if (!e || e.status !== 404) throw e; }
                const r = listOf(await get('profile/' + name + '/statuses?count=' + limit + cur));   // Rückfall: nur Beiträge mit Bild/Video
                return { items: r.items.filter(i => i.media.length), cursor: r.cursor };
            }
            return listOf(await get('profile/' + name + '/statuses?count=' + limit + cur));
        },
        async post(id) {
            const j = await get('status/' + id);
            const p = postOf(j.status || j.tweet);
            if (!p) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            return { item: p };
        },
        async user(name) {
            const u = (await get('profile/' + name)).user;
            if (!u || !NAME.test(String(u.screen_name || ''))) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            if (u.protected) throw M.err(410, 'gone', 'Dieses X-Konto ist geschützt.');
            return { item: M.user({ provider: 'x', id: u.id, handle: '@' + u.screen_name, name: u.name, url: 'https://x.com/' + u.screen_name, description: u.description,
                avatar: u.avatar_url, banner: u.banner_url, followers: u.followers, following: u.following, posts: u.statuses, created_at: u.joined, platform: { via: 'fxtwitter', media_count: u.media_count } }) };
        },
        async search() { throw M.err(501, 'not_supported', 'FxTwitter hat keine Suche.'); },
        async autocomplete() { throw M.err(501, 'not_supported', 'FxTwitter hat keine Vorschläge.'); },
    };
};
