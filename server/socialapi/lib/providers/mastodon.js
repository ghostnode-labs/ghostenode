// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Mastodon (und API-gleiche Server) über die REST-API der jeweiligen Instanz – offiziell, für alle.
 * Endpunkte nach docs.joinmastodon.org/methods (accounts/lookup, accounts/:id/statuses, statuses/:id, timelines/tag/:hashtag,
 * api/v2/search). Eigene Umsetzung. Weitergegeben wird nur, was öffentlich ist (visibility public/unlisted) – auch mit Token.
 * Fremde Instanz = fremder Rechnername: der Abruf läuft immer über lib/upstream.js (nur https, nur öffentliche Adressen).
 */
const M = require('../model');
const { HOST, deniedHost } = require('../config');

const NAME = /^[A-Za-z0-9_]{1,30}$/, TAG = /^[\p{L}\p{N}_]{1,60}$/u, SID = /^[0-9A-Za-z]{1,40}$/;

/**
 * Eine Umsetzung für drei Anbieter (nur ein fester Rechner bei den eigenen Diensten):
 *   mastodon      beliebige Instanz (name@instanz), optional eigene Vorgabe-Instanz
 *   ghostsocials  EIGENES Mastodon (fester Rechner, nie ein anderer)
 *   ghostpictures EIGENES Pixelfed (fester Rechner, jugendfrei) – nutzt die Mastodon-kompatible Client-API v1/v2.
 * Pixelfed v0.15.2 (routes/api.php + app/Http/Controllers/Api/ApiV1Controller.php, ApiV2Controller.php, Tag v0.15.2; Pixelfed AGPL-3.0, nur gelesen):
 * accounts/lookup ist offen; accounts/{id}/statuses, statuses/{id}, timelines/public, timelines/tag/{tag} und v2/search verlangen einen Token
 * (Middleware auth:sanctum,api + tokenCan('read')) – ohne Token gibt es dort nur 403. Antworten: Mastodon-Entitäten (Status, Account).
 * 18+: GhostStrip (die 18+-Pixelfed-Instanz) ist nie eine Quelle – deniedHost() in config.js, geprüft für jeden Rechner.
 */
function build({ cfg, http, kv }, o) {
    const c = o.c, fixed = !!o.fixed, ID = o.id;
    function host(h) {
        h = String(h || c.defaultHost || '').toLowerCase();
        if (!h) throw M.err(400, 'bad_request', fixed ? 'Der Dienst ist nicht eingerichtet.' : 'Instanz fehlt (name@instanz) – es ist keine eigene Instanz eingestellt.');
        if (!HOST.test(h)) throw M.err(400, 'bad_request', 'Ungültige Instanz.');
        if (deniedHost(h, c.deny || [])) throw M.err(403, 'forbidden', 'Diese Instanz ist keine erlaubte Quelle.');
        if (fixed && h !== c.defaultHost) throw M.err(403, 'forbidden', 'Nur die eigene Instanz ' + c.defaultHost + ' ist freigegeben.');
        if (c.hosts.length && !c.hosts.includes(h) && h !== c.defaultHost) throw M.err(403, 'forbidden', 'Diese Instanz ist nicht freigegeben.');
        return h;
    }
    async function get(h, path) {
        if (o.needsToken && !c.token && !path.startsWith('/api/v1/accounts/lookup')) throw M.err(501, 'not_supported', 'Pixelfed liefert Beiträge nur mit Zugang (Token) – nur Profile gehen ohne.');
        const headers = c.token && h === c.defaultHost ? { Authorization: 'Bearer ' + c.token } : {};
        // Weiterleitungen nur zum selben Rechner (eigene Dienste) bzw. nie zu einer gesperrten 18+-Instanz – sonst könnte eine Instanz auf den Darkroom umlenken
        const allowHost = n => (fixed ? n === h : true) && !deniedHost(n, c.deny || []);
        return (await http('mastodon', 'https://' + h + path, { headers, allowHost })).data;
    }
    const pub = s => s && (s.visibility === 'public' || s.visibility === 'unlisted');
    function userOf(a, h) {
        const acct = String(a.acct || a.username || ''), full = acct.includes('@') ? acct : acct + '@' + h;
        if (fromDenied(full.split('@').pop(), urlHost(a.url))) return null;
        return M.user({ provider: ID, id: full.toLowerCase(), handle: '@' + full, name: a.display_name || a.username, url: a.url, description: M.htmlToText(a.note, 2000), avatar: a.avatar_static || a.avatar, banner: a.header_static || a.header,
            followers: a.followers_count, following: a.following_count, posts: a.statuses_count, nsfw: false, created_at: a.created_at, platform: { bot: a.bot === true, locked: a.locked === true, instance: h } });
    }
    /** Rechner einer Adresse ('' = keine/ungültige) */
    const urlHost = u => { try { return new URL(String(u || '')).hostname.toLowerCase(); } catch (e) { return ''; } };
    /** 18+: Konten/Beiträge/Medien, die von einer gesperrten Instanz stammen (Föderation), verlassen den Dienst nie */
    const fromDenied = (...hs) => hs.some(x => x && deniedHost(x, c.deny || []));
    function postOf(s, h) {
        if (!pub(s)) return null;
        const a = s.account || {}, acct = String(a.acct || ''), full = acct.includes('@') ? acct : acct + '@' + h;
        if (fromDenied(full.split('@').pop(), urlHost(s.url), urlHost(s.uri), urlHost(a.url), ...(s.media_attachments || []).flatMap(m => [urlHost(m && m.url), urlHost(m && m.remote_url), urlHost(m && m.preview_url)]))) return null;
        const types = { image: 'image', gifv: 'gif', video: 'video', audio: 'audio' };
        return M.post({
            provider: ID, id: String(s.id) + '@' + h, url: s.url || s.uri,
            author: { id: full.toLowerCase(), handle: '@' + full, name: a.display_name || a.username, url: a.url, avatar: a.avatar_static || a.avatar },
            title: s.spoiler_text, description: M.htmlToText(s.content),
            media: (s.media_attachments || []).map(m => M.media(types[m.type] || 'link', m.url || m.remote_url, { preview: m.preview_url, alt: m.description, width: m.meta && m.meta.original && m.meta.original.width, height: m.meta && m.meta.original && m.meta.original.height })),
            likes: s.favourites_count, comments: s.replies_count, shares: s.reblogs_count, nsfw: s.sensitive === true, created_at: s.created_at, source: '@' + full, lang: s.language,
            platform: { visibility: s.visibility, instance: h, nsfw_known: true },
        });
    }
    async function accountId(name, h) {
        const k = ID + '-id|' + h + '|' + name.toLowerCase(), hit = await kv.get(k);
        if (hit) return hit;
        const a = await get(h, '/api/v1/accounts/lookup?acct=' + encodeURIComponent(name));
        if (!a || !SID.test(String(a.id))) throw M.err(404, 'not_found', 'Konto nicht gefunden.');
        await kv.set(k, String(a.id), 3600);
        return String(a.id);
    }
    function parse(src) {   // „name@instanz“, „@name@instanz“, „name“ (eigene Instanz), „tag:wort@instanz“, „timeline:lokal“ (öffentliche Zeitleiste der eigenen Instanz)
        src = String(src || '').trim();
        if (/^timeline:(lokal|local)(@.+)?$/i.test(src)) return { local: true, name: 'lokal', host: host(src.split('@')[1]) };
        const tag = /^(tag:|#)/i.test(src); if (tag) src = src.replace(/^(tag:|#)/i, '');
        const parts = src.replace(/^@/, '').split('@');
        if (parts.length > 2 || !(tag ? TAG : NAME).test(parts[0])) throw M.err(400, 'bad_request', tag ? 'Ungültiger Hashtag.' : 'Ungültiges Mastodon-Konto (name@instanz).');
        return { tag, name: tag ? parts[0].toLowerCase() : parts[0], host: host(parts[1]) };
    }
    return {
        id: ID, label: o.label, verdict: 'offiziell',
        status() {
            const on = !!c.on;
            if (fixed) return { enabled: on, mode: on ? 'rest' : '', grey: false, caps: { feed: on, post: on, user: on, search: on, autocomplete: on },
                hint: on ? 'eigene Instanz ' + c.defaultHost + (c.token ? '' : ' (ohne Token: nur Profile' + (o.needsToken ? ' – Beiträge brauchen den Zugang' : '') + ')') : 'nicht eingerichtet oder abgeschaltet' };
            return { enabled: on, mode: on ? 'rest' : '', grey: false, caps: { feed: on, post: on, user: on, search: on, autocomplete: on },
                hint: on ? 'REST-API je Instanz' + (c.defaultHost ? ', eigene Instanz ' + c.defaultHost : '') + (c.hosts.length ? ', nur freigegebene Instanzen' : '') : 'abgeschaltet (SOCIALAPI_MASTODON=0)' };
        },
        key(type, id) {
            if (type === 'feed' || type === 'user') { const p = parse(id); if (type === 'user' && (p.tag || p.local)) throw M.err(400, 'bad_request', 'Das ist kein Profil.'); return (p.local ? 'timeline:' : p.tag ? 'tag:' : '') + p.name.toLowerCase() + '@' + p.host; }
            if (type === 'post') { const m = /^([0-9A-Za-z]{1,40})(?:@(.+))?$/.exec(String(id || '')); if (!m) throw M.err(400, 'bad_request', 'Ungültige Beitrags-ID (erwartet <id>@<instanz>).'); return m[1] + '@' + host(m[2]); }
            if (type === 'search') return host(id);
            return String(id || '');
        },
        sorts: ['new'],
        async feed(src, { limit, cursor }) {
            const p = parse(src), max = SID.test(cursor || '') ? '&max_id=' + cursor : '';
            const l = p.local ? await get(p.host, '/api/v1/timelines/public?local=true&limit=' + Math.min(40, limit) + max)
                : p.tag ? await get(p.host, '/api/v1/timelines/tag/' + encodeURIComponent(p.name) + '?limit=' + Math.min(40, limit) + max)
                : await get(p.host, '/api/v1/accounts/' + await accountId(p.name, p.host) + '/statuses?exclude_replies=true&exclude_reblogs=true&limit=' + Math.min(40, limit) + max);
            if (!Array.isArray(l)) throw M.err(502, 'upstream_error', 'Mastodon: unerwartete Antwort.');
            return { items: l.map(s => postOf(s, p.host)).filter(Boolean), cursor: l.length ? M.text(String(l[l.length - 1].id), 40) : '' };
        },
        async post(id) {
            const [sid, h] = id.split('@'), s = await get(h, '/api/v1/statuses/' + sid), p = s && postOf(s, h);
            if (!p) throw M.err(404, 'not_found', 'Beitrag nicht gefunden oder nicht öffentlich.');
            return { item: p };
        },
        async user(id) {
            const p = parse(id), a = await get(p.host, '/api/v1/accounts/lookup?acct=' + encodeURIComponent(p.name));
            if (!a || !a.id) throw M.err(404, 'not_found', 'Konto nicht gefunden.');
            if (a.suspended) throw M.err(410, 'gone', 'Konto ist gesperrt.');
            const u = userOf(a, p.host);
            if (!u) throw M.err(404, 'not_found', 'Konto nicht gefunden.');
            return { item: u };
        },
        async search(q, { type, limit, source }) {
            const h = host(source);
            if (o.needsToken && !c.token) throw M.err(501, 'not_supported', 'Die Suche braucht bei Pixelfed den Zugang (Token) auf der eigenen Instanz.');
            if (type !== 'users' && !(c.token && h === c.defaultHost)) throw M.err(501, 'not_supported', 'Beiträge durchsuchen geht bei Mastodon nur mit Zugang auf der eigenen Instanz – Konten suchen: type=users.');
            const j = await get(h, '/api/v2/search?limit=' + Math.min(40, limit) + '&type=' + (type === 'users' ? 'accounts' : 'statuses') + '&q=' + encodeURIComponent(q)) || {};
            return { items: type === 'users' ? (j.accounts || []).map(a => userOf(a, h)).filter(Boolean) : (j.statuses || []).map(s => postOf(s, h)).filter(Boolean) };
        },
        async autocomplete(q, { source } = {}) {
            const h = host(source), j = await get(h, '/api/v2/search?limit=8&type=accounts&q=' + encodeURIComponent(q)) || {};
            return { items: (j.accounts || []).filter(a => a && a.acct && !fromDenied(String(a.acct).includes('@') ? String(a.acct).split('@').pop() : '', urlHost(a.url))).map(a => { const full = String(a.acct).includes('@') ? a.acct : a.acct + '@' + h; return M.suggestion({ provider: ID, kind: 'user', value: full, label: (a.display_name ? a.display_name + ' · ' : '') + '@' + full, followers: a.followers_count, avatar: a.avatar_static || a.avatar }); }) };
        },
    };
}
module.exports = function create(ctx) { return build(ctx, { id: 'mastodon', label: 'Mastodon', c: ctx.cfg.mastodon }); };
module.exports.ghostsocials = ctx => build(ctx, { id: 'ghostsocials', label: 'GhostSocials', c: Object.assign({ defaultHost: ctx.cfg.ghostsocials.host, hosts: [] }, ctx.cfg.ghostsocials), fixed: true });
module.exports.ghostpictures = ctx => build(ctx, { id: 'ghostpictures', label: 'GhostPictures', c: Object.assign({ defaultHost: ctx.cfg.ghostpictures.host, hosts: [] }, ctx.cfg.ghostpictures), fixed: true, needsToken: true });
