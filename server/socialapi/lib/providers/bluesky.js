// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Bluesky (AT Protocol) über die öffentliche AppView (public.api.bsky.app, XRPC, ohne Anmeldung) – offiziell, für alle.
 * Endpunkte und Felder nach den Lexikon-Beschreibungen der offiziellen Doku (docs.bsky.app → app.bsky.feed.*, app.bsky.actor.*).
 * Eigene Umsetzung, kein SDK.
 */
const M = require('../model');

const HANDLE = /^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/, DID = /^did:(plc:[a-z2-7]{24}|web:[a-z0-9.-]{4,200})$/, RKEY = /^[A-Za-z0-9._~-]{1,64}$/;
const ADULT_LABELS = new Set(['porn', 'sexual', 'nudity', 'graphic-media', 'gore']);
const labelled = l => Array.isArray(l) && l.some(x => x && ADULT_LABELS.has(x.val) && !x.neg);

module.exports = function create({ cfg, http }) {
    const base = 'https://' + cfg.bluesky.host + '/xrpc/';
    const actor = v => { v = String(v || '').replace(/^@/, '').toLowerCase(); if (!HANDLE.test(v) && !DID.test(v)) throw M.err(400, 'bad_request', 'Ungültiges Bluesky-Konto (Handle oder did:…).'); return v; };
    async function xrpc(method, params) {
        const qs = Object.entries(params).filter(([, v]) => v !== '' && v != null).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('&');
        const r = await http('bluesky', base + method + '?' + qs, { okStatus: [400] });
        if (r.status === 400) {   // XRPC meldet „nicht gefunden“ als 400 mit Fehlernamen
            const name = r.data && r.data.error, msg = String((r.data && r.data.message) || '');
            if (name === 'NotFound' || /not found|could not (find|locate|resolve)|unable to resolve/i.test(msg)) throw M.err(404, 'not_found', 'Bei Bluesky nicht gefunden.');
            if (name === 'AccountTakedown' || name === 'AccountDeactivated' || name === 'AccountSuspended') throw M.err(410, 'gone', 'Konto ist nicht mehr verfügbar.');
            throw M.err(400, 'bad_request', 'Bluesky lehnt die Anfrage ab.');
        }
        return r.data || {};
    }
    function embedMedia(e, out = []) {
        if (!e || typeof e !== 'object') return out;
        const t = String(e.$type || '');
        if (t.startsWith('app.bsky.embed.images')) for (const i of e.images || []) out.push(M.media('image', i.fullsize, { preview: i.thumb, alt: i.alt, width: i.aspectRatio && i.aspectRatio.width, height: i.aspectRatio && i.aspectRatio.height }));
        else if (t.startsWith('app.bsky.embed.video')) out.push(M.media('video', e.playlist, { preview: e.thumbnail, alt: e.alt, width: e.aspectRatio && e.aspectRatio.width, height: e.aspectRatio && e.aspectRatio.height }));
        else if (t.startsWith('app.bsky.embed.external') && e.external) out.push(M.media('link', e.external.uri, { preview: e.external.thumb, alt: e.external.title }));
        else if (t.startsWith('app.bsky.embed.recordWithMedia')) embedMedia(e.media, out);
        return out;
    }
    const profileUrl = a => 'https://bsky.app/profile/' + (HANDLE.test(String(a.handle || '')) ? a.handle : a.did);
    function postOf(p) {
        const m = /^at:\/\/(did:[a-z0-9:.-]+)\/app\.bsky\.feed\.post\/([A-Za-z0-9._~-]{1,64})$/.exec(String(p.uri || '')), a = p.author || {}, rec = p.record || {};
        if (!m) return null;
        return M.post({
            provider: 'bluesky', id: m[1] + '/' + m[2], url: profileUrl(a) + '/post/' + m[2],
            author: { id: a.did, handle: a.handle, name: a.displayName || a.handle, url: profileUrl(a), avatar: a.avatar },
            description: rec.text, media: embedMedia(p.embed).filter(Boolean), likes: p.likeCount, comments: p.replyCount, shares: (Number(p.repostCount) || 0) + (Number(p.quoteCount) || 0),
            nsfw: labelled(p.labels) || labelled(a.labels), created_at: rec.createdAt || p.indexedAt, source: a.handle, lang: Array.isArray(rec.langs) ? rec.langs[0] : '',
            platform: { reply: !!rec.reply, nsfw_known: true },
        });
    }
    const userOf = a => M.user({ provider: 'bluesky', id: a.did, handle: a.handle, name: a.displayName || a.handle, url: profileUrl(a), description: a.description, avatar: a.avatar, banner: a.banner,
        followers: a.followersCount, following: a.followsCount, posts: a.postsCount, nsfw: labelled(a.labels), created_at: a.createdAt });

    return {
        id: 'bluesky', label: 'Bluesky', verdict: 'offiziell',
        status() { const on = cfg.bluesky.on; return { enabled: on, mode: on ? 'appview' : '', grey: false, caps: { feed: on, post: on, user: on, search: on, autocomplete: on }, hint: on ? 'öffentliche AppView (' + cfg.bluesky.host + ')' : 'abgeschaltet (SOCIALAPI_BLUESKY=0)' }; },
        key(type, id) {
            if (type === 'feed' || type === 'user') return actor(id);
            if (type === 'post') {
                const s = String(id || '').replace(/^at:\/\//, '').replace(/^https:\/\/bsky\.app\/profile\//, '').replace(/\/(app\.bsky\.feed\.post|post)\//, '/');
                const i = s.lastIndexOf('/'); if (i < 1 || !RKEY.test(s.slice(i + 1))) throw M.err(400, 'bad_request', 'Ungültige Beitrags-ID (erwartet <konto>/<rkey>).');
                return actor(s.slice(0, i)) + '/' + s.slice(i + 1);
            }
            return String(id || '');
        },
        sorts: ['new'],
        async feed(a, { limit, cursor }) {
            const j = await xrpc('app.bsky.feed.getAuthorFeed', { actor: a, limit, cursor: /^[A-Za-z0-9:._+\/=-]{1,200}$/.test(cursor || '') ? cursor : '', filter: 'posts_no_replies' });
            return { items: (j.feed || []).filter(x => x && x.post && !x.reason).map(x => postOf(x.post)).filter(Boolean), cursor: M.text(j.cursor || '', 200) };
        },
        async post(id) {
            const i = id.lastIndexOf('/');
            const j = await xrpc('app.bsky.feed.getPostThread', { uri: 'at://' + id.slice(0, i) + '/app.bsky.feed.post/' + id.slice(i + 1), depth: 0, parentHeight: 0 });
            const t = j.thread || {}, ty = String(t.$type || '');
            if (ty.endsWith('#notFoundPost')) throw M.err(404, 'not_found', 'Beitrag nicht gefunden.');
            if (ty.endsWith('#blockedPost')) throw M.err(410, 'gone', 'Beitrag ist nicht verfügbar.');
            const p = t.post ? postOf(t.post) : null; if (!p) throw M.err(404, 'not_found', 'Beitrag nicht gefunden.');
            return { item: p };
        },
        async user(a) { return { item: userOf(await xrpc('app.bsky.actor.getProfile', { actor: a })) }; },
        async search(q, { type, limit }) {
            if (type === 'users') { const j = await xrpc('app.bsky.actor.searchActors', { q, limit }); return { items: (j.actors || []).map(userOf) }; }
            const j = await xrpc('app.bsky.feed.searchPosts', { q, limit, sort: 'latest' });   // kann ohne Anmeldung verweigert werden → provider_refused
            return { items: (j.posts || []).map(postOf).filter(Boolean) };
        },
        async autocomplete(q) {
            const j = await xrpc('app.bsky.actor.searchActorsTypeahead', { q, limit: 8 });
            return { items: (j.actors || []).filter(a => a && a.handle).map(a => M.suggestion({ provider: 'bluesky', kind: 'user', value: a.handle, label: (a.displayName ? a.displayName + ' · ' : '') + '@' + a.handle, nsfw: labelled(a.labels), avatar: a.avatar })) };
        },
    };
};
