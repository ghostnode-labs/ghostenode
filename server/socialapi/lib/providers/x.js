// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * X (früher Twitter) über die offizielle API v2 mit App-Bearer-Token – offiziell, für alle, aber kostenpflichtig
 * (Bezahlen nach Verbrauch: je gelesenem Beitrag, docs.x.com/x-api/getting-started/pricing, Stand 2026-12-04).
 * Deshalb: aus ohne X_BEARER_TOKEN, hartes Tagesbudget (SOCIALAPI_X_DAILY_READS), kleine Seiten, lange Laufzeiten im Zwischenspeicher.
 * Endpunkte nach docs.x.com (users/by/username, users/:id/tweets, tweets/:id, tweets/search/recent). Eigene Umsetzung.
 * KEIN inoffizieller Zugang (interne Schnittstellen, Gast-Token, Konto-Cookies, Nitter): gegen die Nutzungsbedingungen, meist nur
 * mit Umgehung der Anmeldung – wird hier bewusst nicht gebaut (docs/social-api.md 3.2).
 */
const M = require('../model');

const NAME = /^[A-Za-z0-9_]{1,15}$/, TID = /^[0-9]{5,25}$/, PAGE = /^[A-Za-z0-9_-]{1,200}$/;
const FIELDS = 'tweet.fields=created_at,public_metrics,possibly_sensitive,lang,attachments,author_id&expansions=attachments.media_keys,author_id'
    + '&media.fields=type,url,preview_image_url,width,height,alt_text&user.fields=username,name,profile_image_url';
const API = 'https://api.x.com/2/';

module.exports = function create({ cfg, http, kv, now }) {
    const c = cfg.x, on = () => !!c.bearer && c.dailyReads > 0;
    const day = () => 'x-reads|' + new Date(now()).toISOString().slice(0, 10);
    async function reserve(n) {   // vor dem Abruf: höchstens n Lesezugriffe einplanen
        const used = Number(await kv.get(day())) || 0;
        if (used + n > c.dailyReads) throw M.err(429, 'budget_exhausted', 'Tagesbudget für X ist aufgebraucht.', { retry_after: 3600 });
        return used;
    }
    const spend = async (used, n) => kv.set(day(), used + n, 2 * 86400);
    async function api(path) { return (await http('x', API + path, { headers: { Authorization: 'Bearer ' + c.bearer } })).data || {}; }
    const userUrl = u => (NAME.test(String(u && u.username || '')) ? 'https://x.com/' + u.username : '');
    function postsOf(j) {
        const data = Array.isArray(j.data) ? j.data : (j.data ? [j.data] : []), inc = j.includes || {};
        const users = new Map((inc.users || []).map(u => [u.id, u])), media = new Map((inc.media || []).map(m => [m.media_key, m]));
        return data.filter(t => t && TID.test(String(t.id))).map(t => {
            const u = users.get(t.author_id) || {}, pm = t.public_metrics || {};
            const ms = ((t.attachments && t.attachments.media_keys) || []).map(k => media.get(k)).filter(Boolean)
                .map(m => M.media(m.type === 'photo' ? 'image' : m.type === 'animated_gif' ? 'gif' : 'video', m.url || m.preview_image_url, { preview: m.preview_image_url || m.url, width: m.width, height: m.height, alt: m.alt_text }));
            return M.post({ provider: 'x', id: t.id, url: userUrl(u) ? userUrl(u) + '/status/' + t.id : 'https://x.com/i/status/' + t.id,
                author: { id: t.author_id, handle: u.username ? '@' + u.username : '', name: u.name, url: userUrl(u), avatar: u.profile_image_url },
                description: t.text, media: ms, likes: pm.like_count, comments: pm.reply_count, shares: (Number(pm.retweet_count) || 0) + (Number(pm.quote_count) || 0), views: pm.impression_count || null,
                nsfw: t.possibly_sensitive === true, created_at: t.created_at, source: u.username ? '@' + u.username : '', lang: t.lang, platform: { nsfw_known: true } });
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
    async function lookup(name) {
        const k = 'x-user|' + name.toLowerCase(), hit = await kv.get(k);
        if (hit) return hit;
        const used = await reserve(1);
        const j = check(await api('users/by/username/' + name + '?user.fields=created_at,description,profile_image_url,public_metrics,protected,verified'));
        await spend(used, 1);
        const d = j.data; if (!d || !d.id) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
        const pm = d.public_metrics || {};
        const out = { id: String(d.id), protected: d.protected === true, user: M.user({ provider: 'x', id: d.id, handle: '@' + d.username, name: d.name, url: userUrl(d), description: d.description, avatar: d.profile_image_url,
            followers: pm.followers_count, following: pm.following_count, posts: pm.tweet_count, created_at: d.created_at, platform: { protected: d.protected === true, verified: d.verified === true } }) };
        await kv.set(k, out, cfg.ttl.x.user);
        return out;
    }
    return {
        id: 'x', label: 'X', verdict: 'offiziell',
        status() { const e = on(); return { enabled: e, mode: e ? 'api' : '', grey: false, caps: { feed: e, post: e, user: e, search: e, autocomplete: false },
            hint: e ? 'offizielle API v2 (kostenpflichtig, Tagesbudget ' + c.dailyReads + ' Lesezugriffe)' : 'aus – kein X_BEARER_TOKEN (offizielle API kostet je Abruf; inoffizieller Zugang wird nicht gebaut)' }; },
        async budget() { return { used: Number(await kv.get(day())) || 0, limit: c.dailyReads }; },
        key(type, id) {
            id = String(id || '').replace(/^@/, '');
            if (type === 'feed' || type === 'user') { if (!NAME.test(id)) throw M.err(400, 'bad_request', 'Ungültiger X-Name.'); return id.toLowerCase(); }
            if (type === 'post') { if (!TID.test(id)) throw M.err(400, 'bad_request', 'Ungültige Beitrags-ID.'); return id; }
            return id;
        },
        sorts: ['new'], maxLimit: 20,
        async feed(name, { limit, cursor }) {
            const u = await lookup(name);
            if (u.protected) throw M.err(410, 'gone', 'Dieses X-Konto ist nicht öffentlich.');
            const n = Math.min(20, Math.max(5, limit)), used = await reserve(n);
            const j = check(await api('users/' + u.id + '/tweets?max_results=' + n + '&exclude=retweets,replies&' + FIELDS + (PAGE.test(cursor || '') ? '&pagination_token=' + cursor : '')));
            const items = postsOf(j); await spend(used, items.length);
            return { items, cursor: M.text((j.meta && j.meta.next_token) || '', 200) };
        },
        async post(id) {
            const used = await reserve(1), j = check(await api('tweets/' + id + '?' + FIELDS)), items = postsOf(j);
            await spend(used, 1);
            if (!items.length) throw M.err(404, 'not_found', 'Bei X nicht gefunden.');
            return { item: items[0] };
        },
        async user(name) { return { item: (await lookup(name)).user }; },
        async search(q, { type, limit }) {
            if (type === 'users') throw M.err(501, 'not_supported', 'Konten suchen ist bei X nicht eingebaut.');
            const n = Math.min(20, Math.max(10, limit)), used = await reserve(n);
            const j = check(await api('tweets/search/recent?max_results=' + n + '&query=' + encodeURIComponent(q + ' -is:retweet') + '&' + FIELDS));
            const items = postsOf(j); await spend(used, items.length);
            return { items };
        },
        async autocomplete() { throw M.err(501, 'not_supported', 'X bietet über die offizielle API keine Vorschläge.'); },
    };
};
