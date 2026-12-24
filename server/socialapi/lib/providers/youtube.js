// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * YouTube – offiziell, für alle.
 *  - „api“: YouTube Data API v3 mit API-Schlüssel (developers.google.com/youtube/v3/docs: channels.list, playlistItems.list,
 *    videos.list, search.list). Kontingent: 10 000 Einheiten/Tag, search.list eigenes Kontingent (100 Aufrufe/Tag) → eigenes Tagesbudget.
 *  - „feed“: ohne Schlüssel der öffentliche Atom-Feed je Kanal (youtube.com/feeds/videos.xml?channel_id=UC…) – nur „feed“.
 * Developer Policies III.E.4: API-Daten höchstens 30 Tage speichern → die GhostSocial API speichert höchstens 24 h (+ 6 h im Fehlerfall).
 * Der Schlüssel steht nur in der Abruf-Adresse an Google und erscheint nie in Antworten, Fehlern oder Protokollen. Eigene Umsetzung.
 */
const M = require('../model');
const { parseFeed, inner, attr } = require('../feedxml');

const CH = /^UC[A-Za-z0-9_-]{22}$/, HANDLE = /^@[A-Za-z0-9._-]{3,30}$/, VID = /^[A-Za-z0-9_-]{11}$/, PAGE = /^[A-Za-z0-9_-]{1,200}$/;
const API = 'https://www.googleapis.com/youtube/v3/';
/** Dauer aus ISO 8601 (P#DT#H#M#S) in Sekunden; unbekannt/0 (live, geplant) → 0 */
function seconds(iso) {
    const m = /^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/.exec(String(iso || ''));
    return m ? (+m[1] || 0) * 86400 + (+m[2] || 0) * 3600 + (+m[3] || 0) * 60 + (+m[4] || 0) : 0;
}
/** höchstens 60 s → sicher ein Short; sonst unbekannt (Shorts dürfen länger sein) */
const shortByDuration = iso => { const d = seconds(iso); return d > 0 && d <= 60 ? true : null; };

module.exports = function create({ cfg, http, kv, now }) {
    const c = cfg.youtube, mode = () => (!c.on ? '' : c.key ? 'api' : 'feed');
    const needApi = () => { if (mode() !== 'api') throw M.err(501, 'not_supported', 'Das geht bei YouTube nur mit API-Schlüssel (YOUTUBE_API_KEY).'); };
    let chain = Promise.resolve();
    const locked = fn => { const p = chain.then(fn, fn); chain = p.then(() => {}, () => {}); return p; };   // eins nach dem anderen (atomar in diesem Worker)
    const FEED = 'youtube-feed';   // Kanal-Listen haben eine eigene Minutenbremse – Suche und Einzelabruf behalten Luft
    async function api(method, params, bucket = 'youtube') {
        const qs = Object.entries(params).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('&');
        const r = await http(bucket, API + method + '?' + qs + '&key=' + encodeURIComponent(c.key), { okStatus: [403] });
        if (r.status === 403) {
            const reason = r.data && r.data.error && Array.isArray(r.data.error.errors) && r.data.error.errors[0] ? String(r.data.error.errors[0].reason || '') : '';
            if (/quota|rateLimit/i.test(reason)) throw M.err(429, 'budget_exhausted', 'YouTube-Kontingent für heute aufgebraucht.', { retry_after: 3600 });
            throw M.err(502, 'provider_refused', 'YouTube verweigert den Zugriff.');
        }
        return r.data || {};
    }
    const thumb = t => (t && (t.maxres || t.standard || t.high || t.medium || t.default) || {}).url;
    function videoOf(v) {
        const id = typeof v.id === 'string' ? v.id : (v.id && v.id.videoId) || (v.contentDetails && v.contentDetails.videoId) || (v.snippet && v.snippet.resourceId && v.snippet.resourceId.videoId) || '';
        if (!VID.test(id)) return null;
        const s = v.snippet || {}, st = v.statistics || {}, cd = v.contentDetails || {}, url = 'https://www.youtube.com/watch?v=' + id;
        const chId = s.videoOwnerChannelId || s.channelId, chName = s.videoOwnerChannelTitle || s.channelTitle;
        return M.post({
            provider: 'youtube', id, url, author: { id: chId, handle: chName, name: chName, url: CH.test(String(chId || '')) ? 'https://www.youtube.com/channel/' + chId : '' },
            title: s.title, description: s.description, media: [M.media('video', url, { preview: thumb(s.thumbnails) })],
            likes: st.likeCount, comments: st.commentCount, views: st.viewCount, nsfw: !!(cd.contentRating && cd.contentRating.ytRating === 'ytAgeRestricted'),
            created_at: (cd.videoPublishedAt) || s.publishedAt, source: chName, lang: s.defaultAudioLanguage || s.defaultLanguage,
            platform: { duration: cd.duration || '', live: s.liveBroadcastContent || '', nsfw_known: !!v.contentDetails && 'contentRating' in cd, short: shortByDuration(cd.duration) },
        });
    }
    async function channel(src, bucket) {   // Kanal samt Uploads-Liste (im Zwischenspeicher – spart 1 Einheit je Abruf)
        const k = 'yt-ch|' + src.toLowerCase(), hit = await kv.get(k);
        if (hit) return hit;
        const j = await api('channels', Object.assign({ part: 'snippet,statistics,contentDetails' }, CH.test(src) ? { id: src } : { forHandle: src }), bucket);
        const it = j.items && j.items[0]; if (!it) throw M.err(404, 'not_found', 'Kanal nicht gefunden.');
        const s = it.snippet || {}, st = it.statistics || {};
        const out = { uploads: (it.contentDetails && it.contentDetails.relatedPlaylists && it.contentDetails.relatedPlaylists.uploads) || '',
            user: M.user({ provider: 'youtube', id: it.id, handle: s.customUrl || '', name: s.title, url: 'https://www.youtube.com/channel/' + it.id, description: s.description, avatar: thumb(s.thumbnails),
                followers: st.hiddenSubscriberCount ? null : st.subscriberCount, posts: st.videoCount, created_at: s.publishedAt, platform: { views: Number(st.viewCount) || 0, country: s.country || '' } }) };
        await kv.set(k, out, cfg.ttl.youtube.user);
        return out;
    }
    /** eigenes Tagesbudget für search.list: vorher fest einplanen (unter Sperre), bei Bremse/Fehler zurückbuchen */
    const reserveSearch = () => locked(async () => {
        const k = 'yt-search|' + new Date(now()).toISOString().slice(0, 10), n = Number(await kv.get(k)) || 0;
        if (n >= c.searchPerDay) throw M.err(429, 'budget_exhausted', 'Tagesbudget für YouTube-Suchen ist aufgebraucht.', { retry_after: 3600 });
        await kv.set(k, n + 1, 86400);
        return k;
    });
    const refundSearch = k => locked(async () => { await kv.set(k, Math.max(0, (Number(await kv.get(k)) || 0) - 1), 86400); });
    /** Im Kanal-Feed steht bei Shorts <link rel="alternate" href="…/shorts/ID">, sonst …/watch?v=ID (geprüft 2026-12-24) */
    const shortByLink = link => (/^https:\/\/www\.youtube\.com\/shorts\//.test(link) ? true : /^https:\/\/www\.youtube\.com\/watch\?/.test(link) ? false : null);
    /** Kanal-Feed im API-Betrieb (kostet kein Kontingent, zwischengespeichert) → [{ id, short }] neueste zuerst; null = nicht lesbar */
    async function feedIds(channelId) {
        if (!CH.test(channelId)) return null;
        const k = 'yt-rss|' + channelId, hit = await kv.get(k);
        if (hit) return hit;
        const out = [];
        try {
            const r = await http(FEED, 'https://www.youtube.com/feeds/videos.xml?channel_id=' + channelId, { as: 'text', timeout: 5000 });
            for (const e of parseFeed(r.data).entries) { const id = inner(e.raw, 'yt:videoId').trim(); if (VID.test(id)) out.push({ id, short: shortByLink(e.link) }); }
        } catch (e) { return null; }
        if (!out.length) return null;
        await kv.set(k, out, cfg.ttl.youtube.feed);
        return out;
    }
    /**
     * Sparsame Kanal-Liste: Videos aus dem Kanal-Feed, die geprüfte Angabe je Video (samt nsfw_known) 24 h gemerkt; videos.list nur
     * gebündelt für noch unbekannte (0 oder 1 Einheit). Was videos.list nicht kennt (gelöscht/privat), fällt weg.
     */
    async function cheapFeed(list) {
        const known = new Map(), missing = [];
        for (const { id } of list) { const hit = await kv.get('yt-v|' + id); if (hit) known.set(id, hit); else missing.push(id); }
        if (missing.length) {
            const v = await api('videos', { part: 'snippet,statistics,contentDetails', id: missing.join(','), maxResults: 50 }, FEED);
            const by = new Map((v.items || []).map(i => [i.id, i]));
            for (const id of missing) {
                const p = by.has(id) ? videoOf(by.get(id)) : null;
                known.set(id, p || { gone: true });
                await kv.set('yt-v|' + id, known.get(id), p ? 86400 : 3600);
            }
        }
        const items = [];
        for (const { id, short } of list) {
            const p = known.get(id);
            if (!p || p.gone) continue;
            items.push(short === null ? p : Object.assign({}, p, { platform: Object.assign({}, p.platform, { short }) }));
        }
        return { items, cursor: '' };
    }
    async function rssFeed(src) {
        if (!CH.test(src)) throw M.err(501, 'not_supported', 'Ohne API-Schlüssel braucht YouTube die Kanal-ID (UC…), kein @handle.');
        const r = await http('youtube', 'https://www.youtube.com/feeds/videos.xml?channel_id=' + src, { as: 'text' });
        const f = parseFeed(r.data), items = [];
        for (const e of f.entries) {
            const id = inner(e.raw, 'yt:videoId').trim(); if (!VID.test(id)) continue;
            const url = 'https://www.youtube.com/watch?v=' + id;
            items.push(M.post({ provider: 'youtube', id, url, author: { id: src, handle: e.author, name: e.author, url: 'https://www.youtube.com/channel/' + src }, title: e.title, description: M.htmlToText(e.html, 2000),
                media: [M.media('video', url, { preview: e.image })], views: attr(e.raw, 'media:statistics', 'views') || null, likes: attr(e.raw, 'media:starRating', 'count') || null,
                nsfw: false, created_at: e.published, source: e.author || f.title, platform: { nsfw_known: false, short: shortByLink(e.link) } }));
        }
        return { items, cursor: '' };
    }
    return {
        id: 'youtube', label: 'YouTube', verdict: 'offiziell',
        status() { const m = mode(); return { enabled: m !== '', mode: m, grey: false, caps: { feed: m !== '', post: m === 'api', user: m === 'api', search: m === 'api', autocomplete: false },
            hint: m === 'api' ? 'Data API v3' : m === 'feed' ? 'nur Kanal-Feeds (kein YOUTUBE_API_KEY)' : 'abgeschaltet (SOCIALAPI_YOUTUBE=0)' }; },
        key(type, id) {
            id = String(id || '').trim();
            if (type === 'feed' || type === 'user') { if (!CH.test(id) && !HANDLE.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Kanal (UC… oder @handle).'); return id; }
            if (type === 'post') { if (!VID.test(id)) throw M.err(400, 'bad_request', 'Ungültige Video-ID.'); return id; }
            return id;
        },
        sorts: ['new'],
        async feed(src, { limit, cursor }) {
            if (mode() !== 'api') return rssFeed(src);
            if (!cursor && limit <= 15 && CH.test(src)) { const list = await feedIds(src); if (list) return cheapFeed(list.slice(0, limit)); }   // Feed kaputt ⇒ bisheriger Weg
            const ch = await channel(src, FEED); if (!ch.uploads) return { items: [], cursor: '' };
            const p = await api('playlistItems', Object.assign({ part: 'contentDetails', playlistId: ch.uploads, maxResults: limit }, PAGE.test(cursor || '') ? { pageToken: cursor } : {}), FEED);
            const ids = (p.items || []).map(i => i.contentDetails && i.contentDetails.videoId).filter(i => VID.test(String(i)));
            if (!ids.length) return { items: [], cursor: '' };
            const v = await api('videos', { part: 'snippet,statistics,contentDetails', id: ids.join(','), maxResults: 50 }, FEED);
            const by = new Map((v.items || []).map(i => [i.id, i]));
            const items = ids.map(i => by.get(i)).filter(Boolean).map(videoOf).filter(Boolean);
            const shorts = new Map(((items.length && await feedIds(String((ch.user && ch.user.id) || ''))) || []).map(e => [e.id, e.short]));
            for (const it of items) if (typeof shorts.get(it.id) === 'boolean') it.platform.short = shorts.get(it.id);
            return { items, cursor: M.text(p.nextPageToken || '', 200) };   // gelöschte/private Videos fehlen in videos.list → fallen heraus
        },
        async post(id) {
            needApi();
            const v = await api('videos', { part: 'snippet,statistics,contentDetails', id });
            const it = (v.items || []).find(i => i && i.id === id), p = it && videoOf(it); if (!p) throw M.err(404, 'not_found', 'Video nicht gefunden (gelöscht oder privat).');
            return { item: p };
        },
        async user(src) { needApi(); return { item: (await channel(src)).user }; },
        async search(q, { type, limit, adult }) {
            needApi();
            const slot = await reserveSearch();
            let j;
            try { j = await api('search', { part: 'snippet', type: type === 'users' ? 'channel' : 'video', q, maxResults: limit, safeSearch: adult ? 'none' : 'strict' }); }
            catch (e) { await refundSearch(slot); throw e; }
            if (type === 'users') return { items: (j.items || []).filter(i => i.id && CH.test(String(i.id.channelId))).map(i => M.user({ provider: 'youtube', id: i.id.channelId, name: i.snippet && i.snippet.title, url: 'https://www.youtube.com/channel/' + i.id.channelId, description: i.snippet && i.snippet.description, avatar: thumb(i.snippet && i.snippet.thumbnails), created_at: i.snippet && i.snippet.publishedAt })) };
            // search.list liefert keine contentDetails (Altersbeschränkung) – für Videos daher videos.list nachladen (1 Einheit), damit
            // „nsfw“ verlässlich ist (platform.nsfw_known = true). Reihenfolge wie in der Suche; fehlende (privat/gelöscht) fallen heraus.
            const ids = (j.items || []).map(i => i && i.id && i.id.videoId).filter(i => VID.test(String(i)));
            if (!ids.length) return { items: [] };
            const v = await api('videos', { part: 'snippet,statistics,contentDetails', id: ids.join(','), maxResults: 50 });
            const by = new Map((v.items || []).map(i => [i.id, i]));
            return { items: ids.map(i => by.get(i)).filter(Boolean).map(videoOf).filter(Boolean) };
        },
        async autocomplete() { throw M.err(501, 'not_supported', 'YouTube bietet über die offizielle API keine Vorschläge.'); },
    };
};
