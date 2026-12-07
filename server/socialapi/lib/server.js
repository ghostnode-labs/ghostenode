// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostNode Social API – Wege /v1/…, Schlüssel und Rechte, Prüfung der Eingaben, Bremse je Aufrufer, Zwischenspeicher,
 * 18+-Filter und Not-Aus, einheitliches Fehlerformat, Protokoll ohne Personendaten. Eigene Umsetzung (Aufbau: docs/social-api.md).
 * Die Idee „ein Zwischenspeicher-Dienst vor allen Plattformen“ kennt man u. a. vom Bot Lawliet (github.com/Aninoss/lawliet-bot,
 * GPL-3.0; dort nur der Client öffentlich: core/restclient/RestClient.java). Wege, Rechte-Modell und Antwortformat sind hier eigene.
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { ApiError, err } = require('./model');
const { TYPES } = require('./config');
const { createWebcache } = require('./webcache');
const { createProviders } = require('./providers');

const sha = s => crypto.createHash('sha256').update(String(s)).digest();
/** Freigabe eines Anbieters: aus | besitzerin | alle (status().access; ältere Anbieter: grey ⇒ besitzerin, sonst alle) */
const accessOf = st => (!st.enabled ? 'aus' : ['aus', 'besitzerin', 'alle'].includes(st.access) ? st.access : (st.grey ? 'besitzerin' : 'alle'));
/** darf dieser Aufrufer den Anbieter nutzen? besitzerin ⇒ nur Recht „grauzone“ (auch „admin“ reicht nicht); alle ⇒ jeder mit „read“ */
const accessOk = (client, st) => { const a = accessOf(st); return a === 'alle' || (a === 'besitzerin' && client.scopes.has('grauzone')); };
const short = s => sha(s).toString('hex').slice(0, 24);

function createApp({ cfg, cache, upstream, now = Date.now, log = () => {}, sleep, random }) {
    const started = now(), errors = [], counters = { requests: 0, denied: 0 };
    const note = (level, event, f = {}) => { if (level !== 'info') { errors.push(Object.assign({ t: new Date(now()).toISOString(), event }, f)); if (errors.length > 50) errors.shift(); } log(level, event, f); };
    const kv = {   // kleine Ablage der Anbieter (Token, IDs, Tagesbudgets) im selben Zwischenspeicher
        async get(k) { const e = await cache.get('kv|' + k); return e && e.fresh ? e.value : null; },
        async set(k, v, ttl) { await cache.set('kv|' + k, v, Math.max(30, Math.min(2 * 86400, Math.floor(ttl) || 60)), 0); },
    };
    const providers = createProviders({ cfg, kv, now, sleep, http: (bucket, url, opt) => upstream.request(bucket, url, opt) });

    // ---- Not-Aus (18+): Datei im Datenordner, damit er Neustarts überlebt und für alle Worker gilt
    const panicFile = cfg.dataDir ? path.join(cfg.dataDir, 'panic.json') : '';
    let panic = { on: false, read: -1e15 };
    function panicOn() {
        if (panicFile && now() - panic.read > 2000) {
            panic.read = now();
            try { panic.on = JSON.parse(fs.readFileSync(panicFile, 'utf8')).on === true; }
            catch (e) { panic.on = e.code === 'ENOENT' ? false : true; }   // unlesbar ⇒ im Zweifel AUS (nichts 18+)
        }
        return panic.on;
    }
    function panicSet(on) {
        panic = { on, read: now() };
        if (panicFile) { fs.mkdirSync(cfg.dataDir, { recursive: true, mode: 0o700 }); const tmp = panicFile + '.' + process.pid + '.tmp'; fs.writeFileSync(tmp, JSON.stringify({ on, t: new Date(now()).toISOString() }), { mode: 0o600 }); fs.renameSync(tmp, panicFile); }
    }

    // ---- Aufrufer
    function auth(headers) {
        const m = /^Bearer ([A-Za-z0-9._~+\/=-]{20,200})$/.exec(String(headers.authorization || ''));
        if (!m) return null;
        const h = sha(m[1]); let found = null;
        for (const c of cfg.clients) if (c.hash.length === h.length && crypto.timingSafeEqual(c.hash, h)) found = c;   // immer alle vergleichen
        return found;
    }
    const buckets = new Map();
    function throttle(name) {
        const cap = cfg.clientPerMin, t = now();
        let b = buckets.get(name); if (!b) { b = { tokens: cap, t }; buckets.set(name, b); }
        b.tokens = Math.min(cap, b.tokens + (t - b.t) / 60000 * cap); b.t = t;
        if (b.tokens < 1) throw err(429, 'rate_limited', 'Zu viele Anfragen – kurz warten.', { retry_after: Math.ceil((1 - b.tokens) / cap * 60) });
        b.tokens -= 1;
    }
    const need = (client, scope) => { if (!client.scopes.has(scope) && !(scope !== 'grauzone' && scope !== 'adult' && client.scopes.has('admin'))) throw err(403, 'forbidden', 'Dieser Schlüssel hat das Recht „' + scope + '“ nicht.'); };

    // ---- Eingaben
    function intParam(v, def, min, max, name) {
        if (v == null || v === '') return def;
        if (!/^[0-9]{1,4}$/.test(v)) throw err(400, 'bad_request', 'Ungültiger Wert für „' + name + '“.');
        return Math.min(max, Math.max(min, parseInt(v, 10)));
    }
    function textParam(v, max, name, required) {
        v = String(v == null ? '' : v).trim();
        if (/[\u0000-\u001f\u007f]/.test(v) || v.length > max) throw err(400, 'bad_request', 'Ungültiger Wert für „' + name + '“.');
        if (required && !v) throw err(400, 'bad_request', '„' + name + '“ fehlt.');
        return v;
    }

    const inflight = new Map();
    /** holen mit Zwischenspeicher: frisch → sofort; sonst abrufen; Fehler der Plattform → letzter Stand (stale); 404/410 kurz merken */
    async function cached(key, ttl, fetcher) {
        const hit = await cache.get(key);
        if (hit && hit.fresh) {
            if (hit.value && hit.value.neg) throw err(hit.value.neg.status, hit.value.neg.code, hit.value.neg.message);
            return { data: hit.value, cache: { hit: true, age: hit.age, ttl: hit.ttl, stale: false } };
        }
        let p = inflight.get(key);
        if (!p) { p = fetcher().finally(() => inflight.delete(key)); inflight.set(key, p); }   // gleiche Abrufe zusammenlegen
        try {
            const data = await p;
            await cache.set(key, data, ttl, cfg.staleMax);
            return { data, cache: { hit: false, age: 0, ttl, stale: false } };
        } catch (e) {
            if (!(e instanceof ApiError)) throw e;
            if (e.status === 404 || e.status === 410) {
                await cache.set(key, { neg: { status: e.status, code: e.code, message: e.message } }, cfg.negTtl, 0);
                throw e;
            }
            const stale = hit && hit.value && !hit.value.neg && [429, 502, 503, 504].includes(e.status);
            if (stale) return { data: hit.value, cache: { hit: true, age: hit.age, ttl: hit.ttl, stale: true, reason: e.code } };
            throw e;
        }
    }

    async function providerCall(client, pid, type, rest, query) {
        const p = providers[pid];
        if (!p) throw err(404, 'unknown_provider', 'Diesen Anbieter gibt es nicht.');
        if (!TYPES.includes(type)) throw err(404, 'not_found', 'Diesen Weg gibt es nicht.');
        need(client, 'read');
        const st = p.status();
        if (!st.enabled) throw err(503, 'provider_not_configured', p.label + ': ' + st.hint + '.', { provider: pid });
        if (!accessOk(client, st)) throw err(403, 'grauzone_only', p.label + ': Grauzone – nur Besitzerin.', { provider: pid });
        if (p.onlyClients && !p.onlyClients.includes(client.name)) throw err(403, 'grauzone_only', p.label + ': nur für den Besitzerin-Zugang der Webseite.', { provider: pid });   // z. B. Nitter: nie Bot
        const acc = accessOf(st);   // gehört in jeden Schlüssel des Zwischenspeichers: Ergebnisse aus „besitzerin“ landen nie unter „alle“
        if (!st.caps[type]) throw err(501, 'not_supported', p.label + ' kann das in diesem Modus nicht.', { provider: pid });

        const adult = query.get('adult') === '1' || query.get('nsfw') === '1';   // „nsfw“ = Schreibweise des Webcache (Reddit)
        if (adult) {
            if (!client.scopes.has('adult')) throw err(403, 'adult_scope', 'Dieser Schlüssel darf keine 18+-Inhalte abrufen.');
            if (!cfg.adult || panicOn()) throw err(403, 'adult_paused', '18+ ist abgeschaltet (Not-Aus).');
        }
        const limit = intParam(query.get('limit'), Math.min(25, p.maxLimit || 50), 1, p.maxLimit || 50, 'limit');
        const cursor = textParam(query.get('cursor'), 200, 'cursor');
        let sort = textParam(query.get('sort'), 12, 'sort') || p.sorts[0];
        if (!p.sorts.includes(sort)) throw err(400, 'bad_request', 'Sortierung nicht möglich – erlaubt: ' + p.sorts.join(', ') + '.');
        const base = 'v1|' + pid + '|' + type + '|';
        const ttl = cfg.ttl[pid][type];
        let out;
        /** Art der Liste (Anbieter mit eigenen Arten, z. B. RedGIFs gifs|images; X statuses|media) – sonst wie bisher posts|users bei der Suche */
        const kindOf = (list, def) => {
            const k = textParam(query.get('type'), 10, 'type') || def;
            if (!list.includes(k)) throw err(400, 'bad_request', '„type“ muss ' + list.join(' oder ') + ' sein.');
            return k;
        };

        if (type === 'feed') {
            const src = p.key('feed', rest);
            const kind = p.feedTypes ? kindOf(p.feedTypes, p.feedTypes[0]) : '';
            out = await cached(base + src + '|' + st.mode + '|' + acc + '|' + sort + '|' + kind + '|' + limit + '|' + short(cursor), ttl, () => p.feed(src, { sort, limit, cursor, kind }));
            const all = out.data.items || [], items = adult ? all : all.filter(i => !i.nsfw);
            return { source: src, mode: st.mode, access: acc, items, cursor: out.data.cursor || '', adult_filtered: all.length - items.length, cache: out.cache };
        }
        if (type === 'post' || type === 'user') {
            const id = p.key(type, rest);
            out = await cached(base + id + '|' + st.mode + '|' + acc, ttl, () => p[type](id));   // 404/410 ersetzt den alten Eintrag (gelöschte Inhalte verschwinden sofort)
            if (out.data.item.nsfw && !adult) throw err(403, 'adult_required', 'Dieser Inhalt ist 18+.', { provider: pid });
            return { id, mode: st.mode, access: acc, item: out.data.item, cache: out.cache };
        }
        if (type === 'tags') {   // ganze Schlagwort-Liste (nach Häufigkeit); keine Inhalte, nur Namen und Anzahl
            const tl = intParam(query.get('limit'), 100, 1, 500, 'limit');
            out = await cached(base + st.mode + '|' + acc, ttl, () => p.tags());
            return { mode: st.mode, access: acc, items: (out.data.items || []).slice(0, tl), total: (out.data.items || []).length, cache: out.cache };
        }
        const q = textParam(query.get('q'), p.qMax || 100, 'q', true);   // qMax: Anbieter mit längeren Abfragen (X: bis zu 10 Hashtags)
        const source = textParam(query.get('source'), 100, 'source');
        if (type === 'search') {
            const kind = kindOf(p.searchTypes || ['posts', 'users'], (p.searchTypes || ['posts'])[0]);
            const page = p.searchTypes ? '|' + sort + '|' + short(cursor) : '';   // Anbieter mit eigenen Arten blättern (cursor) und sortieren
            const canon = p.searchKey ? p.searchKey(q, { type: kind, source }) : q;   // Anbieter mit fester Schreibweise (X-Hashtags: sortiert, ohne #) teilen sich einen Eintrag
            out = await cached(base + st.mode + '|' + acc + '|' + kind + '|' + limit + '|' + (adult ? 'a1' : 'a0') + page + '|' + short(source.toLowerCase() + '\n' + canon.toLowerCase()), ttl, () => p.search(q, { type: kind, limit, source, adult, sort, cursor }));
        } else {
            if (q.length < 2) return { mode: st.mode, access: acc, items: [], adult_filtered: 0, cache: { hit: false, age: 0, ttl: 0, stale: false } };
            out = await cached(base + st.mode + '|' + acc + '|' + short(source.toLowerCase() + '\n' + q.toLowerCase()), ttl, () => p.autocomplete(q, { source }));
        }
        const all = out.data.items || [], items = adult ? all : all.filter(i => !i.nsfw);
        return Object.assign({ mode: st.mode, access: acc, items, adult_filtered: all.length - items.length, cache: out.cache }, type === 'search' && p.searchTypes ? Object.assign({ cursor: out.data.cursor || '' }, out.data.note ? { note: String(out.data.note).slice(0, 200) } : {}) : {});
    }

    const webcache = createWebcache({ cfg, cache, providers, kv, now, note, panicOn, need, textParam, intParam, cached, random, providerCall, accessOk, accessOf });

    async function statusBody() {
        const list = [];
        for (const p of Object.values(providers)) { const st = p.status(); list.push(Object.assign({ id: p.id, label: p.label, verdict: st.grey ? 'grauzone' : p.verdict, sorts: p.sorts }, st, { access: accessOf(st) }, p.budget ? { budget: await p.budget() } : {})); }
        return list;
    }

    async function route(req) {
        const u = new URL(req.url, 'http://x');
        let segs;
        try { segs = u.pathname.split('/').filter(Boolean).map(decodeURIComponent); } catch (e) { throw err(400, 'bad_request', 'Ungültige Adresse.'); }
        if (segs.length === 1 && segs[0] === 'health') { if (req.method !== 'GET' && req.method !== 'HEAD') throw err(405, 'bad_request', 'Nur GET.'); return { meta: {}, body: { ok: true, service: 'ghostnode-socialapi' } }; }
        if (segs[0] !== 'v1') throw err(404, 'not_found', 'Diesen Weg gibt es nicht.');
        const client = auth(req.headers || {});
        if (!client) { counters.denied++; throw err(401, 'unauthorized', 'Schlüssel fehlt oder ist falsch.'); }
        const meta = { client: client.name };
        throttle(client.name);

        if (segs[1] === 'admin') {
            if (req.method !== 'POST') throw err(405, 'bad_request', 'Nur POST.');
            let j; try { j = JSON.parse(String(req.body || '{}')); } catch (e) { throw err(400, 'bad_request', 'Ungültiges JSON.'); }
            if (!j || typeof j !== 'object' || Array.isArray(j)) throw err(400, 'bad_request', 'Ungültiges JSON.');
            if (segs[2] === 'panic' && segs.length === 3) {
                if (!client.scopes.has('panic') && !client.scopes.has('admin')) throw err(403, 'forbidden', 'Dieser Schlüssel hat das Recht „panic“ nicht.');
                if (typeof j.on !== 'boolean') throw err(400, 'bad_request', '„on“ muss true oder false sein.');
                panicSet(j.on); note('warn', 'panic', { client: client.name, on: j.on });
                return { meta: Object.assign(meta, { type: 'panic' }), body: { ok: true, adult: cfg.adult && !j.on } };
            }
            if (segs[2] === 'invalidate' && segs.length === 3) {
                need(client, 'admin');
                const p = providers[String(j.provider || '')]; if (!p) throw err(404, 'unknown_provider', 'Diesen Anbieter gibt es nicht.');
                const types = j.type ? [String(j.type)] : TYPES; let n = 0;
                if (types.some(t => !TYPES.includes(t))) throw err(400, 'bad_request', 'Unbekannte Art.');
                for (const t of types) {
                    if (j.source != null && j.source !== '') { if (!['feed', 'post', 'user'].includes(t)) continue; let k; try { k = p.key(t, String(j.source)); } catch (e) { if (j.type) throw e; continue; } n += await cache.delPrefix('v1|' + p.id + '|' + t + '|' + k + '|'); }
                    else n += await cache.delPrefix('v1|' + p.id + '|' + t + '|');
                }
                note('warn', 'invalidate', { client: client.name, provider: p.id, removed: n });
                return { meta: Object.assign(meta, { provider: p.id, type: 'invalidate' }), body: { ok: true, removed: n } };
            }
            throw err(404, 'not_found', 'Diesen Weg gibt es nicht.');
        }
        if (req.method !== 'GET') throw err(405, 'bad_request', 'Nur GET.');
        if (segs.length === 2 && segs[1] === 'status') {
            need(client, 'read');
            return { meta: Object.assign(meta, { type: 'status' }), body: { ok: true, version: cfg.version, uptime: Math.round((now() - started) / 1000), adult: cfg.adult && !panicOn(), panic: panicOn(),
                cache: await cache.stats(), providers: await statusBody(), breakers: upstream.state(), counters, errors: errors.slice(-50), warnings: cfg.warnings } };
        }
        if (segs.length === 2 && segs[1] === 'providers') { need(client, 'read'); return { meta: Object.assign(meta, { type: 'providers' }), body: { ok: true, providers: await statusBody() } }; }
        if (segs.length < 3) throw err(404, 'not_found', 'Diesen Weg gibt es nicht.');
        const pid = segs[1], type = segs[2], rest = segs.slice(3).join('/');
        Object.assign(meta, { provider: pid, type });
        const wc = pid === 'reddit' && (type === 'single' || type === 'bulk'
            || (type === 'autocomplete' && (rest !== '' || (providers.reddit.status().mode !== 'api' && (providers.arcticshift.status().enabled || providers['reddit-app'].status().enabled || providers.redditapis.status().enabled || providers['reddit-direkt'].status().enabled)))));
        if (wc) {   // Webcache für Reddit (lib/webcache.js)
            try {
                const r = type === 'autocomplete' ? await webcache.autocomplete(client, rest, u.searchParams) : await webcache.call(client, type, rest, u.searchParams);
                meta.hit = r.cache.hit; meta.stale = r.cache.stale;
                return { meta, body: Object.assign({ ok: true, provider: pid, type }, r) };
            } catch (e) { if (e instanceof ApiError && !e.provider) e.provider = pid; throw e; }
        }
        const noRest = type === 'search' || type === 'autocomplete' || type === 'tags';
        if (noRest ? rest !== '' : rest === '') throw err(noRest ? 404 : 400, noRest ? 'not_found' : 'bad_request', 'Quelle oder ID fehlt bzw. ist hier nicht erlaubt.');
        try {
            const r = await providerCall(client, pid, type, rest, u.searchParams);
            meta.hit = r.cache.hit; meta.stale = r.cache.stale;
            return { meta, body: Object.assign({ ok: true, provider: pid, type }, r) };
        } catch (e) { if (e instanceof ApiError && !e.provider) e.provider = pid; throw e; }
    }

    /** handle({ method, url, headers, body }) → { status, headers, body (Objekt) } – wirft nie */
    async function handle(req) {
        const t0 = now(); counters.requests++;
        const headers = { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' };
        let status = 200, body, meta = {};
        try { const r = await route(req); body = r.body; meta = r.meta; }
        catch (e) {
            const a = e instanceof ApiError ? e : null;
            status = a ? a.status : 500;
            const error = { code: a ? a.code : 'internal', message: a ? a.message : 'Interner Fehler.' };
            if (a && a.provider) { error.provider = a.provider; meta.provider = a.provider; }
            if (a && a.retry_after) { error.retry_after = a.retry_after; headers['Retry-After'] = String(a.retry_after); }
            // Grund in festen Wörtern (z. B. Nitter: local_no_sessions) – nie Adressen/Konten; Grauzonen-Anbieter erreicht ohnehin nur die Besitzerin
            for (const k of ['reason', 'public']) if (a && typeof a[k] === 'string' && /^[a-z_]{1,40}$/.test(a[k])) error[k] = a[k];
            body = { ok: false, error }; meta.code = error.code;
            if (!a) note('error', 'internal', { message: String(e && e.message).slice(0, 200) });
            else if (status >= 500 || status === 429) note('warn', 'request_failed', { provider: a.provider || '', code: a.code, status });
        }
        log('info', 'request', Object.assign({ status, ms: now() - t0 }, meta));   // keine Adresse, kein Suchtext, kein Schlüssel
        return { status, headers, body };
    }
    return { handle, providers, panicOn, panicSet, settle: webcache.settle };
}
module.exports = { createApp };
