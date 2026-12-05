// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Arctic Shift (arctic-shift.photon-reddit.com) – kostenloses Archiv/Live-Abbild von Reddit-Beiträgen eines Dritten.
 * Projekt: github.com/ArthurHeitmann/arctic_shift; gelesen wurde nur die öffentliche API-Beschreibung (api/README.md), kein Code – eigene Umsetzung.
 * Genutzt: GET /api/posts/search?subreddit=<name>&sort=desc&limit=<1..100> (immer nach created_utc, neueste zuerst)
 *          GET /api/subreddits/search?subreddit_prefix=<text>&limit=10 (Vorschläge, nach Abonnenten).
 * Die API sortiert NUR nach Datum: „new“ geht nativ; hot/top/rising/… gibt es dort nicht und werden NICHT angenähert → fallen zum nächsten Anbieter durch.
 * Einstufung: GRAUZONE – Dritter, keine Lizenz gefunden, Nutzung nach Treu und Glauben („fair use“); Betreiber bittet um höchstens ein paar Abrufe je Sekunde.
 *   SOCIALAPI_ARCTICSHIFT=aus | besitzerin | alle (Vorgabe besitzerin): besitzerin = nur Schlüssel mit Recht „grauzone“;
 *   alle = jeder Schlüssel (nur auf ausdrücklichen Wunsch der Besitzerin: „ghostnode socialapi arcticshift alle“).
 * Schonung: höchstens 1 Abruf je Sekunde für alle Aufrufer (Warteschlange); 429 (Retry-After / X-RateLimit-Reset, Sekunden) ⇒ Anbieter pausiert.
 * over_18 fehlt/unbekannt ⇒ wie 18+ behandelt (ohne 18+ nie geliefert). Nur Lesen, keine Zugangsdaten.
 */
const M = require('../model');
const reddit = require('./reddit');

const { postOf, gone, SUB } = reddit;
const BASE = 'https://arctic-shift.photon-reddit.com/api/';

module.exports = function create({ cfg, http, now, sleep = ms => new Promise(r => setTimeout(r, ms)) }) {
    const c = cfg.arcticshift;
    const gap = c.intervalMs || 1000, maxWait = 15000;
    let nextAt = 0, pausedUntil = 0, lastError = '';
    const on = () => c.mode !== 'aus';

    async function slot() {
        const t = now();
        if (pausedUntil > t) throw M.err(503, 'provider_paused', 'Arctic Shift pausiert gerade – später erneut.', { retry_after: Math.ceil((pausedUntil - t) / 1000) });
        const at = Math.max(t, nextAt);
        if (at - t > maxWait) throw M.err(429, 'upstream_budget', 'Zu viele Abrufe in der Warteschlange – später erneut.', { retry_after: Math.ceil((at - t) / 1000) });
        nextAt = at + gap;
        if (at > t) await sleep(at - t);
    }
    async function get(path) {
        await slot();
        let r;
        try { r = await http('arcticshift', BASE + path, { as: 'text', maxBytes: 8 * 1024 * 1024, timeout: 20000, headers: { 'User-Agent': c.userAgent } }); }
        catch (e) {
            lastError = e && e.code ? String(e.code) : 'error';
            if (e && (e.status === 429 || e.status === 503)) pausedUntil = Math.max(pausedUntil, now() + (e.retry_after || 60) * 1000);
            throw e;
        }
        let j; try { j = JSON.parse(r.data); } catch (e) { lastError = 'no_json'; throw M.err(502, 'upstream_error', 'Arctic Shift liefert kein JSON.'); }
        if (!j || typeof j !== 'object') { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Arctic Shift: unerwartete Antwort.'); }
        if (j.error) { lastError = 'api_error'; throw M.err(502, 'upstream_error', 'Arctic Shift meldet einen Fehler.'); }
        lastError = '';
        return j;
    }
    const rows = j => (Array.isArray(j.data) ? j.data : Array.isArray(j) ? j : null);

    function toPost(d, sub) {
        const id = String(d.id || '').replace(/^t3_/, ''), s = d.subreddit || sub;
        const known = typeof d.over_18 === 'boolean';
        const p = postOf(Object.assign({}, d, { id, subreddit: s, permalink: d.permalink || '/r/' + s + '/comments/' + id + '/' }));
        if (!known) { p.nsfw = true; }   // unbekannt ⇒ wie 18+
        p.provider = 'reddit'; p.platform = Object.assign({}, p.platform, { nsfw_known: known });
        return p;
    }
    async function bulk(sub, sort) {
        if (sort !== 'new') throw M.err(400, 'bad_request', 'Arctic Shift kennt nur „new“.');
        const l = rows(await get('posts/search?subreddit=' + encodeURIComponent(sub) + '&sort=desc&limit=100'));
        if (!l) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Arctic Shift: unerwartete Antwort.'); }
        return { items: l.filter(d => d && typeof d === 'object' && d.id && !gone(d)).map(d => toPost(d, sub)) };
    }
    return {
        id: 'arcticshift', label: 'Arctic Shift', verdict: 'grauzone',
        status() {
            const e = on();
            return { enabled: e, mode: e ? 'arcticshift' : '', grey: true, access: c.mode,
                caps: { feed: e, post: false, user: false, search: false, autocomplete: e },
                hint: !e ? 'aus (ghostnode socialapi arcticshift an)' : 'kostenloses Archiv eines Dritten (nur „new“) – Grauzone, ' + (c.mode === 'alle' ? 'für alle freigegeben' : 'nur Besitzerin')
                    + (pausedUntil > now() ? ' – pausiert (Limit)' : '') + (lastError ? ' – letzter Fehler: ' + lastError : '') };
        },
        key(type, id) { id = String(id || '').replace(/^\/?r\//i, ''); if (!SUB.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Subreddit-Name.'); return id.toLowerCase(); },
        sorts: ['new'], maxLimit: 100, times: [], timeSorts: [],
        bulk,
        async feed(sub, { sort, limit }) { const r = await bulk(sub, sort); return { items: r.items.slice(0, limit), cursor: '' }; },
        async autocomplete(q) {
            const l = rows(await get('subreddits/search?subreddit_prefix=' + encodeURIComponent(q) + '&limit=10'));
            if (!l) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Arctic Shift: unerwartete Antwort.'); }
            return { items: l.filter(x => x && (x.display_name || x.subreddit)).map(x => {
                const name = String(x.display_name || x.subreddit);
                return M.suggestion({ provider: 'reddit', kind: 'source', value: name, label: 'r/' + name, nsfw: !(x.over18 === false || x.over_18 === false), followers: x.subscribers, avatar: x.community_icon || x.icon_img });
            }) };
        },
    };
};
