// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Reddit direkt (Webcache-Anbieter) – liest Reddits eigene öffentliche Listen-Adressen OHNE Anmeldung:
 *   https://www.reddit.com/r/<name>/<hot|new|top|rising>.json  ·  /r/<name>/about.json  ·  /subreddits/search.json
 * Rechtslage: Der Zugriff ohne Anmeldung/Registrierung widerspricht Reddits API-Bedingungen → GRAUZONE, nur Besitzerin
 * (SOCIALAPI_REDDIT_DIREKT=aus|besitzerin, Vorgabe aus; es gibt bewusst keinen Modus „alle“). Mit offiziellen Zugangsdaten
 * übernimmt stattdessen der offizielle Anbieter („reddit“) – siehe lib/webcache.js. Einstufung: docs/social-api.md.
 * Idee „Webcache“ (ein Dienst holt Reddit-Listen vorab, Aufrufer bekommen Zwischengespeichertes): aus dem Client des Bots Lawliet
 * (github.com/Aninoss/lawliet-bot, GPL-3.0, modules/reddit/*); dessen Server ist nicht öffentlich – wie er arbeitet, ist unbekannt.
 * Alles hier ist eigene Umsetzung.
 *
 * Schonung von Reddit: höchstens 1 Abruf je `direktIntervalMs` (≥ 2 s) für alle Aufrufer zusammen (Warteschlange, keine Bursts);
 * bei 429 (Retry-After) und 403 (Sperrseite) pausiert der Anbieter komplett, bei 403 mit wachsender Pause (5 → 60 min).
 */
const M = require('../model');
const reddit = require('./reddit');

const { postOf, gone, SUB, SORTS } = reddit;
const TIMES = ['day', 'week', 'month', 'year', 'all'];
const BASE = 'https://www.reddit.com';

module.exports = function create({ cfg, http, kv, now, sleep = ms => new Promise(r => setTimeout(r, ms)) }) {
    const c = cfg.reddit;
    const gap = c.direktIntervalMs || 2000, maxWait = 30000;
    let nextAt = 0, pausedUntil = 0, blocks = 0;

    /** ein Platz in der Warteschlange: Abstand ≥ gap zwischen zwei Abrufen, auch bei vielen gleichzeitigen Aufrufern */
    async function slot() {
        const t = now();
        if (pausedUntil > t) throw M.err(503, 'provider_paused', 'Reddit direkt pausiert gerade – später erneut.', { retry_after: Math.ceil((pausedUntil - t) / 1000) });
        const at = Math.max(t, nextAt);
        if (at - t > maxWait) throw M.err(429, 'upstream_budget', 'Zu viele Abrufe in der Warteschlange – später erneut.', { retry_after: Math.ceil((at - t) / 1000) });
        nextAt = at + gap;
        if (at > t) await sleep(at - t);
    }
    function pause(ms) { pausedUntil = Math.max(pausedUntil, now() + ms); }
    async function get(path) {
        await slot();
        let r;
        try {
            r = await http('reddit-direkt', BASE + path, { as: 'text', okStatus: [403], maxBytes: 8 * 1024 * 1024, timeout: 20000, headers: { 'User-Agent': c.direktUserAgent } });
        } catch (e) {
            if (e && e.status === 429) pause((e.retry_after || 60) * 1000);   // Retry-After von Reddit gilt für den ganzen Anbieter
            throw e;
        }
        let j = null; try { j = JSON.parse(r.data); } catch (e) { /* Sperrseite (HTML) oder Unsinn */ }
        if (r.status === 403) {
            const why = j && typeof j.reason === 'string' ? j.reason : '';
            if (why) throw M.err(403, 'forbidden', 'Dieses Subreddit ist nicht öffentlich lesbar (' + M.text(why, 30) + ').');   // privat/„quarantined“: kein Alarm
            blocks++; pause(Math.min(60, 5 * 2 ** (blocks - 1)) * 60000);                                                      // sonst: Reddit sperrt uns → lange Pause
            throw M.err(502, 'provider_refused', 'Reddit verweigert den Zugriff (HTTP 403) – Abrufe pausieren.', { upstream: 403 });
        }
        blocks = 0;
        if (!j) throw M.err(502, 'upstream_error', 'Reddit liefert kein JSON.');
        return j;
    }
    const listing = j => (j && j.data && Array.isArray(j.data.children) ? j.data.children : null);

    /** Ist das Subreddit selbst 18+? (about.json, 24 h gemerkt). Unbekannt ⇒ im Zweifel ja – es wird nie 18+ ausgeliefert. */
    async function subNsfw(sub) {
        const saved = await kv.get('rd-about|' + sub);
        if (saved && typeof saved.over18 === 'boolean') return saved.over18;
        try {
            const d = (await get('/r/' + sub + '/about.json?raw_json=1')).data;
            if (!d || typeof d !== 'object') return true;
            const v = d.over18 === true || d.over_18 === true;
            await kv.set('rd-about|' + sub, { over18: v }, 86400);
            return v;
        } catch (e) {
            if (e && e.code === 'forbidden') return true;   // privat/„quarantined“: nicht lesbar ⇒ gilt als 18+
            throw e;                                         // 404, Pause, Netzfehler: nicht raten und keine falsch markierte Liste speichern
        }
    }

    /** komplette Liste eines Subreddits (bis 100 Beiträge), roh normalisiert; Beiträge in 18+-Subreddits gelten alle als 18+ */
    async function bulk(sub, sort, t) {
        const q = 'limit=100&raw_json=1' + (sort === 'top' ? '&t=' + t : '');
        const l = listing(await get('/r/' + sub + '/' + sort + '.json?' + q));
        if (!l) throw M.err(502, 'upstream_error', 'Reddit: unerwartete Antwort.');
        const items = l.filter(x => x.kind === 't3' && x.data && !gone(x.data)).map(x => postOf(x.data));
        if (items.length && items.some(i => !i.nsfw) && await subNsfw(sub)) for (const i of items) i.nsfw = true;
        return { items };
    }

    return {
        id: 'reddit-direkt', label: 'Reddit direkt', verdict: 'grauzone',
        status() {
            const on = c.direkt !== 'aus';
            return { enabled: on, mode: on ? 'direkt' : '', grey: true,   // immer Grauzone: nur Schlüssel mit Recht „grauzone“
                caps: { feed: on, post: false, user: false, search: false, autocomplete: on },
                hint: on ? 'Reddit-Listen ohne Anmeldung – Grauzone, nur Besitzerin' + (pausedUntil > now() ? ' (pausiert)' : '') : 'aus (ghostnode socialapi reddit-direkt an)' };
        },
        key(type, id) {
            id = String(id || '').replace(/^\/?r\//i, '');
            if (!SUB.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Subreddit-Name.');
            return id.toLowerCase();
        },
        sorts: SORTS, maxLimit: 100,
        times: TIMES,
        bulk,
        async feed(sub, { sort, limit }) { const r = await bulk(sub, sort, 'week'); return { items: r.items.slice(0, limit), cursor: '' }; },
        async autocomplete(q) {
            const l = listing(await get('/subreddits/search.json?raw_json=1&include_over_18=on&limit=10&q=' + encodeURIComponent(q))) || [];
            return { items: l.filter(x => x.kind === 't5' && x.data && x.data.display_name).map(x => M.suggestion({ provider: 'reddit', kind: 'source', value: x.data.display_name, label: 'r/' + x.data.display_name, nsfw: x.data.over18 === true, followers: x.data.subscribers, avatar: x.data.community_icon || x.data.icon_img })) };
        },
    };
};
