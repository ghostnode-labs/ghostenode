// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * RedGIFs (api.redgifs.com) – offizielle öffentliche API mit vorläufigem Schlüssel („temporary token“), ohne Konto.
 * Eigene Umsetzung. Zur Orientierung gelesen (nichts übernommen):
 *   - die MIT-lizenzierte Python-Bibliothek „redgifs“ von scrazzz, v2.4.0 (github.com/scrazzz/redgifs,
 *     redgifs.readthedocs.io/en/stable/) – welche Wege es gibt (Suche, Ersteller, Schlagwörter, einzelnes GIF) und die Sortierungen;
 *   - die öffentliche API-Beschreibung von RedGIFs (github.com/Redgifs/api, Wiki „Temporary tokens“).
 * Am 2026-12-05 einmal vom Container aus geprüft (nur Antwortform, keine Inhalte gespeichert):
 *   GET /v2/auth/temporary → { token, addr, agent, … } – der Schlüssel gilt nur für dieselbe Absender-Adresse und denselben
 *     User-Agent („WrongSender“, 401, sonst). Darum: fester User-Agent, Schlüssel nur im Dienst (kv), nie an Aufrufer/Browser,
 *     bei 401 einmal neu holen und wiederholen.
 *   GET /v2/gifs/search?query=&order=trending|top|top7|top28|latest&count=&page=&type=g|i   (2026-12: „search_text“ wird von RedGIFs ignoriert – nur „query“ filtert; Leerzeichen statt _)
 *   GET /v2/users/<name>/search?order=new|top&count=&page=&type=g|i   GET /v1/users/<name>
 *   GET /v2/gifs/<id>?users=yes   GET /v1/tags   GET /v2/search/suggest?query=
 *   Medien liegen auf media.redgifs.com (CDN77): ohne Referer → 206, mit fremdem Referer → 403. Die Galerie lädt Medien
 *   immer mit referrerpolicy="no-referrer" direkt vom CDN in den Browser – nie über diesen Server.
 * Werbung („boosted_gifs“, „promoted_gifs“, Einträge mit cta/promoted) wird verworfen. Alles bei RedGIFs gilt als 18+.
 * Freigabe: SOCIALAPI_REDGIFS=aus|besitzerin|alle (Vorgabe alle – offizielle API).
 */
const M = require('../model');

const API = 'https://api.redgifs.com';
const ID = /^[a-z]{3,80}$/, NAME = /^[A-Za-z0-9_.-]{2,60}$/;
const SORTS = ['trending', 'top', 'top7', 'top28', 'latest'];
const USER_ORDER = { latest: 'new', top: 'top' };   // Ersteller-Listen kennen nur diese beiden (geprüft)
const KIND = { gifs: 'g', images: 'i' };
const TOKEN_TTL = 20 * 3600;   // RedGIFs nennt 24 h; etwas früher erneuern

module.exports = function create({ cfg, http, kv, now }) {
    const c = cfg.redgifs, on = () => c.mode !== 'aus';
    let tok = null, lastError = '';

    async function token(fresh) {
        if (!fresh && tok && tok.exp > now() + 60000) return tok.v;
        if (!fresh) { const saved = await kv.get('redgifs-token'); if (saved && saved.exp > now() + 60000 && saved.ua === c.userAgent) { tok = saved; return tok.v; } }
        const r = await http('redgifs', API + '/v2/auth/temporary', { headers: { 'User-Agent': c.userAgent } });
        if (!r.data || typeof r.data.token !== 'string' || r.data.token.length < 20 || r.data.token.length > 4000) { lastError = 'token'; throw M.err(502, 'provider_refused', 'RedGIFs: kein vorläufiger Schlüssel.'); }
        tok = { v: r.data.token, exp: now() + TOKEN_TTL * 1000, ua: c.userAgent };
        await kv.set('redgifs-token', tok, TOKEN_TTL);
        return tok.v;
    }
    /** Abruf mit Schlüssel; 401 (abgelaufen / „WrongSender“) ⇒ einmal neuen Schlüssel holen und wiederholen */
    async function api(path) {
        for (let i = 0; i < 2; i++) {
            const r = await http('redgifs', API + path, { headers: { Authorization: 'Bearer ' + await token(i > 0), 'User-Agent': c.userAgent }, okStatus: [400, 401] });
            if (r.status === 401) { tok = null; lastError = 'token_rejected'; continue; }
            if (r.status === 400) throw M.err(400, 'bad_request', 'RedGIFs lehnt die Anfrage ab (Sortierung oder Suchtext).');
            lastError = '';
            return r.data || {};
        }
        throw M.err(502, 'provider_refused', 'RedGIFs nimmt den vorläufigen Schlüssel nicht an.');
    }

    const isAd = g => !g || typeof g !== 'object' || !!g.promoted || (g.cta && typeof g.cta === 'object');
    function postOf(g) {
        const id = String(g.id || '').toLowerCase();
        if (!ID.test(id)) return null;
        const u = g.urls || {}, img = Number(g.type) === 2;
        const name = NAME.test(String(g.userName || '')) ? String(g.userName) : '';
        const m = img ? M.media('image', u.hd || u.sd, { preview: u.sd || u.thumbnail || u.poster, width: g.width, height: g.height })
            : M.media('video', u.hd || u.sd, { preview: u.poster || u.thumbnail, sd: u.sd, width: g.width, height: g.height, audio: typeof g.hasAudio === 'boolean' ? g.hasAudio : undefined, duration: g.duration });
        if (!m) return null;
        return M.post({
            provider: 'redgifs', id, url: 'https://www.redgifs.com/watch/' + id,
            author: { handle: name, name, url: name ? 'https://www.redgifs.com/users/' + encodeURIComponent(name) : '' },
            title: '', description: g.description, media: [m], likes: g.likes, views: g.views,
            nsfw: true, created_at: g.createDate, source: name, tags: [].concat(Array.isArray(g.tags) ? g.tags : [], Array.isArray(g.niches) ? g.niches : []),
            platform: { kind: img ? 'image' : 'gif', verified: g.verified === true, sexuality: Array.isArray(g.sexuality) ? g.sexuality.join(',') : '' },
        });
    }
    function listOf(j, page) {
        if (!j || !Array.isArray(j.gifs)) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'RedGIFs: unerwartete Antwort.'); }
        const items = j.gifs.filter(g => !isAd(g)).map(postOf).filter(Boolean);   // nur „gifs“ – boosted_gifs/promoted_gifs (Werbung) nie
        const pages = Number(j.pages) || 0;
        return { items, cursor: pages > page && j.gifs.length ? String(page + 1) : '' };
    }
    const pageOf = cursor => { const n = /^[0-9]{1,4}$/.test(cursor || '') ? parseInt(cursor, 10) : 1; return Math.max(1, Math.min(1000, n)); };

    return {
        id: 'redgifs', label: 'RedGIFs', verdict: 'offiziell',
        status() {
            const e = on();
            return { enabled: e, mode: e ? 'api' : '', grey: false, access: c.mode,
                caps: { feed: e, post: e, user: e, search: e, autocomplete: e, tags: e },
                hint: !e ? 'aus (ghostnode socialapi redgifs an)' : 'offizielle API mit vorläufigem Schlüssel – ' + (c.mode === 'alle' ? 'für alle mit 18+-Freigabe' : 'nur Besitzerin') + (lastError ? ' – letzter Fehler: ' + lastError : '') };
        },
        key(type, id) {
            id = String(id || '').trim();
            if (type === 'post') {
                const m = /^(?:https:\/\/(?:www\.|v3\.)?redgifs\.com\/(?:watch|ifr)\/)?([A-Za-z]{3,80})(?:[?#].*)?$/.exec(id);
                if (!m) throw M.err(400, 'bad_request', 'Ungültige RedGIFs-ID oder -Adresse.');
                return m[1].toLowerCase();
            }
            id = id.replace(/^@/, '').replace(/^https:\/\/(?:www\.)?redgifs\.com\/users\//, '').replace(/[/?#].*$/, '');
            if (!NAME.test(id)) throw M.err(400, 'bad_request', 'Ungültiger RedGIFs-Name.');
            return id.toLowerCase();
        },
        sorts: SORTS, maxLimit: 80, searchTypes: ['gifs', 'images'], feedTypes: ['gifs', 'images'],
        async search(q, { limit, sort, cursor, type }) {
            const page = pageOf(cursor);
            return listOf(await api('/v2/gifs/search?query=' + encodeURIComponent(String(q).replace(/_/g, ' ').replace(/\s+/g, ' ').trim()) + '&order=' + sort + '&count=' + limit + '&page=' + page + '&type=' + (KIND[type] || 'g')), page);
        },
        async feed(name, { limit, sort, cursor, kind }) {   // Beiträge eines Erstellers
            const page = pageOf(cursor), order = USER_ORDER[sort] || 'new';   // trending/top7/top28 kennen Ersteller-Listen nicht ⇒ neueste
            return listOf(await api('/v2/users/' + encodeURIComponent(name) + '/search?order=' + order + '&count=' + limit + '&page=' + page + '&type=' + (KIND[kind] || 'g')), page);
        },
        async post(id) {
            const j = await api('/v2/gifs/' + encodeURIComponent(id) + '?users=yes');
            const p = j && j.gif && !isAd(j.gif) ? postOf(j.gif) : null;
            if (!p) throw M.err(404, 'not_found', 'Bei RedGIFs nicht gefunden.');
            return { item: p };
        },
        async user(name) {
            const d = await api('/v1/users/' + encodeURIComponent(name));
            if (!d || !d.username) throw M.err(404, 'not_found', 'Ersteller nicht gefunden.');
            return { item: M.user({ provider: 'redgifs', id: d.username, handle: d.username, name: d.name || d.username, url: 'https://www.redgifs.com/users/' + encodeURIComponent(d.username),
                description: d.description, avatar: d.profileImageUrl, followers: d.followers, following: d.following, posts: d.publishedGifs != null ? d.publishedGifs : d.gifs,
                nsfw: true, created_at: d.creationtime, platform: { verified: d.verified === true, views: d.views } }) };
        },
        async autocomplete(q) {
            const l = await api('/v2/search/suggest?query=' + encodeURIComponent(q));
            if (!Array.isArray(l)) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'RedGIFs: unerwartete Antwort.'); }
            return { items: l.filter(x => x && typeof x.text === 'string' && (x.type === 'tag' || !x.type)).slice(0, 15)
                .map(x => M.suggestion({ provider: 'redgifs', kind: 'source', value: x.text, label: x.text, nsfw: true, followers: x.gifs })) };
        },
        async tags() {
            const j = await api('/v1/tags');
            if (!j || !Array.isArray(j.tags)) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'RedGIFs: unerwartete Antwort.'); }
            return { items: j.tags.filter(t => t && typeof t.name === 'string').sort((a, b) => (Number(b.count) || 0) - (Number(a.count) || 0)).slice(0, 2000)
                .map(t => M.suggestion({ provider: 'redgifs', kind: 'source', value: t.name, label: t.name, nsfw: true, followers: t.count })) };
        },
    };
};
