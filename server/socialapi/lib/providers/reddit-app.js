// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Reddit als anonymer „installierter Client“ einer Reddit-Mobil-App (Webcache-Anbieter, Grauzone, nur Besitzerin).
 * Die Idee, Reddit so zu lesen, stammt aus der Beschreibung quelloffener Frontends: Redlib (redlib-org/redlib, AGPL-3.0) – nur Idee;
 * deren Quellcode wurde nicht gelesen oder übernommen, alles hier ist eigene Umsetzung.
 *
 * Ablauf: POST https://www.reddit.com/api/v1/access_token mit grant_type=https://oauth.reddit.com/grants/installed_client und einer
 * zufälligen, dauerhaft gemerkten device_id (Basic-Anmeldung: Client-ID aus REDDIT_APP_CLIENT_ID, leeres Geheimnis) → anonymes Token
 * (bis zum Ablauf zwischengespeichert) → Lesen über https://oauth.reddit.com/r/<name>/<hot|new|top|rising>.json und /subreddits/search.json.
 * Client-ID, User-Agent und evtl. weitere Köpfe stehen NUR in der Umgebung (REDDIT_APP_CLIENT_ID, REDDIT_APP_USER_AGENT, REDDIT_APP_HEADERS als JSON),
 * nie im Code; ohne Client-ID und User-Agent ist der Anbieter „nicht eingerichtet“ und wird übersprungen.
 *
 * Harte Grenzen (Grauzone, kein Missbrauch): keine Anmeldung mit einem echten Benutzerkonto, kein Passwort, kein CAPTCHA-Lösen, keine
 * IP-Wechsel/Proxy-Pools, kein Zufallsverändern von Kennungen; höchstens 1 Abruf je 2 s für alle Aufrufer zusammen (auch das Token);
 * 429 ⇒ Pause nach Retry-After, 403-Sperre ⇒ Pause 5 → 60 min (wachsend). Reddit blockt solche Zugriffe aktiv – kann jederzeit aufhören.
 * Alle Werte der Köpfe und das Token erscheinen nie in Status, Fehlern oder Protokoll.
 *   SOCIALAPI_REDDIT_APP=aus (Vorgabe) | besitzerin – es gibt bewusst keinen Modus „alle“.
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const M = require('../model');
const reddit = require('./reddit');

const { postOf, gone, SUB, SORTS } = reddit;
const TIMES = ['day', 'week', 'month', 'year', 'all'];
const OAUTH = 'https://oauth.reddit.com', TOKEN_URL = 'https://www.reddit.com/api/v1/access_token';
const GRANT = 'https://oauth.reddit.com/grants/installed_client';

module.exports = function create({ cfg, http, kv, now, sleep = ms => new Promise(r => setTimeout(r, ms)) }) {
    const c = cfg.redditApp;
    const gap = c.intervalMs || 2000, maxWait = 30000;
    let nextAt = 0, pausedUntil = 0, blocks = 0, tok = null, device = '', lastError = '';
    const configured = () => !!(c.clientId && c.userAgent);
    const on = () => c.mode !== 'aus' && configured();

    async function slot() {
        const t = now();
        if (pausedUntil > t) throw M.err(503, 'provider_paused', 'Reddit-App pausiert gerade – später erneut.', { retry_after: Math.ceil((pausedUntil - t) / 1000) });
        const at = Math.max(t, nextAt);
        if (at - t > maxWait) throw M.err(429, 'upstream_budget', 'Zu viele Abrufe in der Warteschlange – später erneut.', { retry_after: Math.ceil((at - t) / 1000) });
        nextAt = at + gap;
        if (at > t) await sleep(at - t);
    }
    function pause(ms) { pausedUntil = Math.max(pausedUntil, now() + Math.min(3600000, ms)); }
    /** 429 ⇒ Pause nach Retry-After; 403/401-Sperre ⇒ wachsende Pause 5 → 60 min */
    function onBlock(e) {
        lastError = e && e.code ? String(e.code) : 'error';
        if (e && e.status === 429) pause((e.retry_after || 60) * 1000);
    }
    function refused(status) {
        blocks++; pause(Math.min(60, 5 * 2 ** (blocks - 1)) * 60000); lastError = 'refused_' + status;
        return M.err(502, 'provider_refused', 'Reddit verweigert den Zugriff (HTTP ' + status + ') – Abrufe pausieren.', { upstream: status });
    }

    /** dauerhafte, zufällige Geräte-Kennung (einmal erzeugt, danach unverändert – nie neu gewürfelt, um Sperren zu umgehen) */
    function deviceId() {
        if (device) return device;
        const f = cfg.dataDir ? path.join(cfg.dataDir, 'reddit-app-device.json') : '';
        try { if (f) { const j = JSON.parse(fs.readFileSync(f, 'utf8')); if (j && /^[A-Za-z0-9]{20,30}$/.test(j.id)) return (device = j.id); } } catch (e) { /* noch keine */ }
        device = crypto.randomBytes(15).toString('hex').slice(0, 24);
        try { if (f) { const tmp = f + '.' + process.pid + '.tmp'; fs.writeFileSync(tmp, JSON.stringify({ id: device }), { mode: 0o600 }); fs.renameSync(tmp, f); } } catch (e) { /* nur Speicher */ }
        return device;
    }
    const baseHeaders = () => Object.assign({}, c.headers, { 'User-Agent': c.userAgent, Accept: 'application/json' });

    async function token() {
        if (tok && tok.exp > now() + 60000) return tok.v;
        const saved = await kv.get('reddit-app-token');
        if (saved && saved.exp > now() + 60000) { tok = saved; return tok.v; }
        await slot();
        let r;
        try {
            r = await http('reddit-app', TOKEN_URL, { method: 'POST', as: 'text', body: 'grant_type=' + encodeURIComponent(GRANT) + '&device_id=' + deviceId(), okStatus: [401, 403], timeout: 20000,
                headers: Object.assign(baseHeaders(), { Authorization: 'Basic ' + Buffer.from(c.clientId + ':').toString('base64'), 'Content-Type': 'application/x-www-form-urlencoded' }) });
        } catch (e) { onBlock(e); throw e; }
        if (r.status === 401 || r.status === 403) throw refused(r.status);
        let d = null; try { d = JSON.parse(r.data); } catch (e) { /* kein JSON */ }
        if (!d || typeof d.access_token !== 'string') { lastError = 'no_token'; throw M.err(502, 'provider_refused', 'Reddit-App: kein Token erhalten.'); }
        blocks = 0;
        tok = { v: d.access_token, exp: now() + Math.max(300, Number(d.expires_in) || 3600) * 1000 };
        await kv.set('reddit-app-token', tok, Math.floor((tok.exp - now()) / 1000));
        return tok.v;
    }
    async function get(p) {
        const t = await token();
        await slot();
        let r;
        try { r = await http('reddit-app', OAUTH + p, { as: 'text', okStatus: [401, 403], maxBytes: 8 * 1024 * 1024, timeout: 20000, headers: Object.assign(baseHeaders(), { Authorization: 'Bearer ' + t }) }); }
        catch (e) { onBlock(e); throw e; }
        let j = null; try { j = JSON.parse(r.data); } catch (e) { /* Sperrseite (HTML) */ }
        if (r.status === 401) { tok = null; throw refused(401); }   // Token ungültig: verwerfen, beim nächsten Mal neu holen (mit Pause)
        if (r.status === 403) {
            const why = j && typeof j.reason === 'string' ? j.reason : '';
            if (why) throw M.err(403, 'forbidden', 'Dieses Subreddit ist nicht öffentlich lesbar (' + M.text(why, 30) + ').');   // privat/„quarantined“: kein Alarm
            throw refused(403);
        }
        blocks = 0;
        if (!j) { lastError = 'no_json'; throw M.err(502, 'upstream_error', 'Reddit liefert kein JSON.'); }
        lastError = '';
        return j;
    }
    const listing = j => (j && j.data && Array.isArray(j.data.children) ? j.data.children : null);

    async function subNsfw(sub) {   // wie bei reddit-direkt: unbekannt ⇒ im Zweifel 18+
        const saved = await kv.get('ra-about|' + sub);
        if (saved && typeof saved.over18 === 'boolean') return saved.over18;
        try {
            const d = (await get('/r/' + sub + '/about.json?raw_json=1')).data;
            if (!d || typeof d !== 'object') return true;
            const v = d.over18 === true || d.over_18 === true;
            await kv.set('ra-about|' + sub, { over18: v }, 86400);
            return v;
        } catch (e) { if (e && e.code === 'forbidden') return true; throw e; }
    }
    async function bulk(sub, sort, t) {
        const l = listing(await get('/r/' + sub + '/' + sort + '.json?limit=100&raw_json=1' + (sort === 'top' ? '&t=' + t : '')));
        if (!l) { lastError = 'bad_shape'; throw M.err(502, 'upstream_error', 'Reddit: unerwartete Antwort.'); }
        const items = l.filter(x => x.kind === 't3' && x.data && !gone(x.data)).map(x => postOf(x.data));
        if (items.length && items.some(i => !i.nsfw) && await subNsfw(sub)) for (const i of items) i.nsfw = true;
        return { items };
    }
    return {
        id: 'reddit-app', label: 'Reddit-App', verdict: 'grauzone',
        status() {
            const e = on();
            let hint;
            if (c.mode === 'aus') hint = 'aus (ghostnode socialapi reddit-app an)';
            else if (!configured()) hint = 'nicht eingerichtet (ghostnode socialapi zugang: Client-ID und User-Agent)';
            else hint = 'anonymer Client einer Reddit-App – Grauzone, nur Besitzerin, kann jederzeit blockiert werden'
                + (pausedUntil > now() ? ' – pausiert bis ' + new Date(pausedUntil).toISOString().slice(11, 16) + ' UTC' : '')
                + (tok && tok.exp > now() ? ' – Token gültig bis ' + new Date(tok.exp).toISOString().slice(11, 16) + ' UTC' : ' – kein Token')
                + (lastError ? ' – letzter Fehler: ' + lastError : '');
            return { enabled: e, mode: e ? 'app' : '', grey: true, caps: { feed: e, post: false, user: false, search: false, autocomplete: e }, hint };
        },
        key(type, id) { id = String(id || '').replace(/^\/?r\//i, ''); if (!SUB.test(id)) throw M.err(400, 'bad_request', 'Ungültiger Subreddit-Name.'); return id.toLowerCase(); },
        sorts: ['hot', 'new', 'top', 'rising'], maxLimit: 100, times: TIMES,
        bulk,
        async feed(sub, { sort, limit }) { const r = await bulk(sub, sort, 'week'); return { items: r.items.slice(0, limit), cursor: '' }; },
        async autocomplete(q) {
            const l = listing(await get('/subreddits/search.json?raw_json=1&include_over_18=on&limit=10&q=' + encodeURIComponent(q))) || [];
            return { items: l.filter(x => x.kind === 't5' && x.data && x.data.display_name).map(x => M.suggestion({ provider: 'reddit', kind: 'source', value: x.data.display_name, label: 'r/' + x.data.display_name, nsfw: x.data.over18 === true, followers: x.data.subscribers, avatar: x.data.community_icon || x.data.icon_img })) };
        },
    };
};
