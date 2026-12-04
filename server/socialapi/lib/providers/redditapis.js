// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * RedditAPIs (api.redditapis.com) – Dienst eines Dritten, der Reddit-Daten liest und als eigene Schnittstelle (Bearer-Schlüssel, bezahlt je Abruf) anbietet.
 * Bekannt ist, dass der Bot Lawliet für seinen Webcache einen solchen Dienst nutzt (Hinweis der Besitzerin; Lawliets Cache-Code wurde NICHT gelesen).
 * Die Schnittstelle ist nach der öffentlichen Dokumentation des Dienstes (docs.redditapis.com) umgesetzt: GET /api/reddit/posts und /api/reddit/typeahead.
 * Einstufung: GRAUZONE – Dritter, Betreiber nicht benannt, Daten stammen laut Angebot aus einem „Pool von Konten“; Nutzungsbedingungen von Reddit ungeklärt.
 *   SOCIALAPI_REDDITAPIS=aus | besitzerin (Vorgabe, sobald REDDITAPIS_KEY gesetzt ist): nur Schlüssel mit Recht „grauzone“. Es gibt bewusst keinen Modus „alle“.
 * Nur Lesen. Reddit-Zugangsdaten (Benutzername/Passwort) gehen nie an diesen Dienst. Kosten: ~0,0015 US-$ je Abruf → Tagesbudget (SOCIALAPI_REDDITAPIS_BUDGET),
 * Listen 10 min, Vorschläge 1 h im Zwischenspeicher. 402 = Guthaben leer → Anbieter pausiert (Retry-After, Vorgabe 1 h).
 */
const M = require('../model');
const reddit = require('./reddit');

const { SUB } = reddit;
const BASE = 'https://api.redditapis.com/api/reddit/';
const IMG = /\.(jpe?g|png|gif|webp)(\?|$)/i;

module.exports = function create({ cfg, http, kv, now }) {
    const c = cfg.redditapis;
    const on = () => c.mode !== 'aus' && !!c.key;
    const day = () => 'ra-calls|' + new Date(now()).toISOString().slice(0, 10);
    let pausedUntil = 0, lastUsed = 0;

    async function get(path) {
        const t = now();
        if (pausedUntil > t) throw M.err(503, 'provider_paused', 'RedditAPIs: Guthaben leer oder pausiert – später erneut.', { retry_after: Math.ceil((pausedUntil - t) / 1000) });
        const used = Number(await kv.get(day())) || 0;
        if (used >= c.budget) { lastUsed = used; throw M.err(429, 'budget_exhausted', 'Tagesbudget für RedditAPIs ist aufgebraucht.', { retry_after: 3600 }); }
        lastUsed = used + 1;
        await kv.set(day(), used + 1, 2 * 86400);   // vor dem Abruf zählen (auch Fehlversuche kosten ggf.)
        const r = await http('redditapis', BASE + path, { as: 'text', okStatus: [402], headers: { Authorization: 'Bearer ' + c.key } });
        if (r.status === 402) {
            const ra = Math.min(6 * 3600, Math.max(60, parseInt(r.headers && r.headers['retry-after'], 10) || 3600));
            pausedUntil = now() + ra * 1000;
            throw M.err(503, 'provider_paused', 'RedditAPIs: Guthaben ist aufgebraucht – Abrufe pausieren.', { retry_after: ra });
        }
        let j; try { j = JSON.parse(r.data); } catch (e) { throw M.err(502, 'upstream_error', 'RedditAPIs liefert kein JSON.'); }
        if (!j || typeof j !== 'object') throw M.err(502, 'upstream_error', 'RedditAPIs: unerwartete Antwort.');
        return j;
    }
    function postOf(p, sub) {
        const id = String(p.id || '').replace(/^t3_/, ''), s = p.subreddit || sub, link = typeof p.link_url === 'string' ? p.link_url : '';
        const media = [];
        if (IMG.test(link)) media.push(M.media(/\.gif(\?|$)/i.test(link) ? 'gif' : 'image', link));
        else if (link && !/^https:\/\/(www\.|old\.)?reddit\.com\//.test(link) && !/^https:\/\/(i|v)\.redd\.it\//.test(link)) media.push(M.media('link', link));
        else if (/^https:\/\/i\.redd\.it\//.test(link)) media.push(M.media('image', link));
        else if (/^https:\/\/v\.redd\.it\//.test(link)) media.push(M.media('video', link));
        return M.post({
            provider: 'reddit', id, url: 'https://www.reddit.com/r/' + s + '/comments/' + id + '/',
            author: { handle: p.author, name: p.author, url: p.author && p.author !== '[deleted]' && /^[A-Za-z0-9_-]{3,20}$/.test(p.author) ? 'https://www.reddit.com/user/' + p.author : '' },
            title: p.title, description: p.text, media: media.filter(Boolean), likes: p.upvotes, comments: p.comments,
            nsfw: p.over_18 !== false,   // null/fehlt = unbekannt ⇒ wie 18+ behandeln (ohne 18+ nie geliefert)
            created_at: p.created_utc || p.created, source: s, platform: { nsfw_known: typeof p.over_18 === 'boolean', spoiler: p.spoiler === true, flair: p.flair || '' },
        });
    }
    const SORTS = ['new', 'hot', 'top', 'rising', 'controversial', 'best'];
    async function bulk(sub, sort, t) {
        const j = await get('posts?subreddit=' + encodeURIComponent(sub) + '&sort=' + sort + (t ? '&t=' + t : '') + '&limit=100');
        if (!Array.isArray(j.posts)) throw M.err(502, 'upstream_error', 'RedditAPIs: unerwartete Antwort.');
        return { items: j.posts.filter(p => p && typeof p === 'object' && p.id && p.author !== '[deleted]' && p.text !== '[removed]').map(p => postOf(p, sub)), cursor: M.text(j.after || '', 40) };
    }
    return {
        id: 'redditapis', label: 'RedditAPIs', verdict: 'grauzone',
        status() {
            const e = on(), nearly = e && c.budget > 0 && lastUsed >= 0.8 * c.budget;
            return { enabled: e, mode: e ? 'redditapis' : '', grey: true,   // immer Grauzone: nur Schlüssel mit Recht „grauzone“ (Entscheidung der Besitzerin: kein Modus „alle“)
                caps: { feed: e, post: false, user: false, search: false, autocomplete: e },
                hint: !e ? (c.mode === 'aus' ? 'aus (ghostnode socialapi redditapis an)' : 'REDDITAPIS_KEY fehlt')
                    : 'Dienst eines Dritten (bezahlt je Abruf) – Grauzone, nur Besitzerin'
                        + (pausedUntil > now() ? ' – pausiert (Guthaben/Limit)' : '') + (nearly ? ' – ACHTUNG: Tagesbudget fast aufgebraucht (' + lastUsed + '/' + c.budget + ')' : '') };
        },
        key(type, id) { id = String(id || '').replace(/^\/?r\//i, ''); if (!SUB.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Subreddit-Name.'); return id.toLowerCase(); },
        sorts: SORTS, maxLimit: 100, times: ['hour', 'day', 'week', 'month', 'year', 'all'], timeSorts: ['top', 'controversial'],
        bulk,
        async feed(sub, { sort, limit, t }) { const r = await bulk(sub, sort, ['top', 'controversial'].includes(sort) ? (t || 'week') : ''); return { items: r.items.slice(0, limit), cursor: r.cursor }; },
        async autocomplete(q) {
            const j = await get('typeahead?q=' + encodeURIComponent(q) + '&limit=10&nsfw=true');   // immer mit 18+ holen, gefiltert wird danach (ein Eintrag für alle Aufrufer)
            const l = Array.isArray(j.suggestions) ? j.suggestions : Array.isArray(j.results) ? j.results : Array.isArray(j.subreddits) ? j.subreddits : Array.isArray(j) ? j : [];
            return { items: l.filter(x => x && x.name).map(x => M.suggestion({ provider: 'reddit', kind: 'source', value: x.name, label: 'r/' + x.name, nsfw: x.over_18 !== false, followers: x.subscribers, avatar: x.icon_url })) };
        },
        async budget() { return { used: Number(await kv.get(day())) || 0, limit: c.budget }; },
    };
};
