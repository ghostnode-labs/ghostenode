// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostNode Social API – Webcache für Reddit: /v1/reddit/single|bulk|autocomplete.
 * Die Idee (ein Dienst vor Reddit, der Listen vorab holt und zwischenspeichert; der Client fragt „ein Beitrag“, „alle Beiträge“,
 * „Subreddit-Vorschläge“) stammt aus dem Client des Bots Lawliet (github.com/Aninoss/lawliet-bot, GPL-3.0,
 * modules/reddit/RedditDownloader.java: reddit/single/…, reddit/bulk/…, reddit_autocomplete/…). Dessen Server-Code ist nicht
 * öffentlich; wie er arbeitet, ist unbekannt und hier nicht nachgebaut. Wege, Rechte, Zwischenspeicher und „nicht wiederholen“ sind eigen.
 *
 * Quelle je Anfrage:
 *   1. offizielle Data API (Anbieter „reddit“, Zugangsdaten gesetzt) – für alle Aufrufer mit Recht „read“;
 *   2. sonst „redditapis“ (Dienst eines Dritten, Grauzone: nur Recht „grauzone“);
 *   3. sonst „reddit-direkt“ (Grauzone) – nur Schlüssel mit Recht „grauzone“, und nur wenn SOCIALAPI_REDDIT_DIREKT=besitzerin;
 *   4. sonst 503.
 * 18+ gilt wie überall: nur mit Recht „adult“ UND nsfw=1 UND ohne Not-Aus; sonst werden 18+-Beiträge nie geliefert.
 */
const { err } = require('./model');

const TIMES = ['day', 'week', 'month', 'year', 'all'];
const KEY = /^[A-Za-z0-9_-]{1,64}$/;
const SEEN_MAX = 150, SEEN_TTL = 86400;

/** Grauzone: nur Schlüssel mit Recht „grauzone“ (auch „admin“ reicht nicht) */
const grey = client => { if (!client.scopes.has('grauzone')) throw err(403, 'grauzone_only', 'Reddit-Webcache über Grauzonen-Anbieter: nur Besitzerin.', { provider: 'reddit' }); };

function createWebcache({ cfg, cache, providers, kv, now, note, panicOn, need, textParam, intParam, cached, random = Math.random, providerCall }) {
    const bg = new Map();   // laufende Hintergrund-Aktualisierungen (Schlüssel → Versprechen; settle() wartet darauf, nützlich für Tests)

    /** Quelle wählen → { id, p, mode } oder wirft */
    function source(client) {
        const off = providers.reddit, st = off.status();
        if (st.enabled && st.mode === 'api') return { id: 'reddit', p: off, mode: 'api' };   // offiziell: für alle
        const ra = providers.redditapis, rs = ra.status();   // 2. RedditAPIs (Dritter): nur wenn für diesen Aufrufer erlaubt
        if (rs.enabled && client.scopes.has('grauzone')) return { id: 'redditapis', p: ra, mode: 'redditapis' };
        const d = providers['reddit-direkt'], ds = d.status();   // 3. direkt (nur Besitzerin)
        if (ds.enabled) { grey(client); return { id: 'reddit-direkt', p: d, mode: 'direkt' }; }
        if (rs.enabled) grey(client);   // RedditAPIs an, aber nur für die Besitzerin → 403 statt „nicht eingerichtet“
        throw err(503, 'provider_not_configured', 'Reddit-Webcache: ' + off.status().hint + ' – oder „ghostnode socialapi redditapis an“ / „reddit-direkt an“ (Grauzone).', { provider: 'reddit' });
    }
    function adultFlag(client, query) {
        const v = query.get('nsfw') != null ? query.get('nsfw') : query.get('adult');
        if (v != null && v !== '' && v !== '0' && v !== '1') throw err(400, 'bad_request', '„nsfw“ muss 0 oder 1 sein.');
        const adult = v === '1';
        if (adult) {
            if (!client.scopes.has('adult')) throw err(403, 'adult_scope', 'Dieser Schlüssel darf keine 18+-Inhalte abrufen.');
            if (!cfg.adult || panicOn()) throw err(403, 'adult_paused', '18+ ist abgeschaltet (Not-Aus).');
        }
        return adult;
    }
    function listParams(src, rest, query) {
        const segs = rest.split('/').filter(Boolean);
        if (!segs.length || segs.length > 2) throw err(400, 'bad_request', 'Aufbau: …/<subreddit>[/<hot|new|top|rising>].');
        const sub = src.p.key('feed', segs[0]);
        const sort = (segs[1] || query.get('sort') || 'hot').toLowerCase();
        if (!src.p.sorts.includes(sort)) throw err(400, 'bad_request', 'Sortierung nicht möglich – erlaubt: ' + src.p.sorts.join(', ') + '.');
        let t = textParam(query.get('t'), 8, 't').toLowerCase();
        const times = src.p.times || TIMES;
        if (t && !times.includes(t)) throw err(400, 'bad_request', '„t“ muss ' + times.join(', ') + ' sein.');
        t = (src.p.timeSorts || ['top']).includes(sort) ? (t || 'week') : '';
        return { sub, sort, t };
    }

    /** Liste holen: frisch → sofort; veraltet (aber noch nicht verworfen) → sofort ausliefern und im Hintergrund erneuern (stale-while-revalidate);
     *  fehlt sie ganz → abrufen. Fehler beim Erneuern lassen den alten Stand stehen. */
    async function list(src, { sub, sort, t }) {
        const ttl = cfg.ttl[src.id].feed;
        const key = 'v1|' + src.id + '|bulk|' + sub + '|' + sort + '|' + t + '|' + src.mode;
        const fetcher = () => src.p.bulk ? src.p.bulk(sub, sort, t) : src.p.feed(sub, { sort, limit: 100, cursor: '', t });
        const hit = await cache.get(key);
        if (hit && !hit.fresh && hit.value && !hit.value.neg) {
            if (!bg.has(key)) {
                bg.set(key, cached(key, ttl, fetcher).catch(e => note('warn', 'webcache_refresh_failed', { provider: src.id, code: e && e.code || 'internal' })).finally(() => bg.delete(key)));
            }
            return { data: hit.value, cache: { hit: true, age: hit.age, ttl: hit.ttl, stale: true, revalidating: true } };
        }
        return cached(key, ttl, fetcher);
    }

    async function seenGet(k) { const v = await kv.get(k); return Array.isArray(v) ? v.filter(x => typeof x === 'string') : []; }

    async function call(client, type, rest, query) {
        need(client, 'read');
        const src = source(client), adult = adultFlag(client, query);
        if (type === 'bulk') {
            const lp = listParams(src, rest, query), out = await list(src, lp);
            const all = out.data.items || [], items = adult ? all : all.filter(i => !i.nsfw);
            const limit = intParam(query.get('limit'), 100, 1, 100, 'limit');
            return { source: lp.sub, sort: lp.sort, t: lp.t, mode: src.mode, via: src.id, items: items.slice(0, limit), total: items.length, adult_filtered: all.length - items.length, cache: out.cache };
        }
        // single: ein zufälliger Beitrag je Schlüssel (channel/guild), ohne Wiederholung, bis die zwischengespeicherte Liste durch ist
        const lp = listParams(src, rest, query);
        const who = textParam(query.get('channel') || query.get('guild'), 64, 'channel');
        if (!who) throw err(400, 'bad_request', '„channel“ oder „guild“ fehlt.');
        if (!KEY.test(who)) throw err(400, 'bad_request', 'Ungültiger Wert für „channel“/„guild“.');
        const out = await list(src, lp);
        const all = out.data.items || [], pool = (adult ? all : all.filter(i => !i.nsfw)).filter(i => !(i.platform && i.platform.stickied));
        if (!pool.length) throw err(404, 'no_post', 'Keine passenden Beiträge' + (all.length && !adult ? ' (18+ ausgeblendet)' : '') + '.', { provider: 'reddit' });
        const sk = 'rc-seen|' + src.id + '|' + who + '|' + lp.sub + '|' + lp.sort + '|' + lp.t;
        const seen = new Set(await seenGet(sk));
        let fresh = pool.filter(i => !seen.has(i.id)), reset = false;
        if (!fresh.length) { fresh = pool; reset = true; seen.clear(); }   // Liste einmal durch → von vorn
        const pick = fresh[Math.min(fresh.length - 1, Math.floor(random() * fresh.length))];
        const ids = new Set(pool.map(i => i.id)), keep = [...seen].filter(i => ids.has(i)).slice(-(SEEN_MAX - 1));   // nur noch vorhandene IDs, begrenzt
        keep.push(pick.id);
        await kv.set(sk, keep, SEEN_TTL);
        return { source: lp.sub, sort: lp.sort, t: lp.t, mode: src.mode, via: src.id, item: pick, remaining: fresh.length - 1, cycle_reset: reset, adult_filtered: all.length - pool.length, cache: out.cache };
    }

    /** Vorschläge: offiziell → bestehender Weg des Anbieters „reddit“; sonst reddit-direkt (Grauzone). rest = Suchtext (Pfadform) oder ?q= */
    async function autocomplete(client, rest, query) {
        need(client, 'read');
        const src = source(client);
        const q = new URLSearchParams(query); if (rest) q.set('q', rest);
        if (q.get('nsfw') != null && q.get('adult') == null) q.set('adult', q.get('nsfw'));
        return Object.assign(await providerCall(client, src.id, 'autocomplete', '', q), { via: src.id });
    }
    const settle = () => Promise.all([...bg.values()]);
    return { call, autocomplete, settle, source };
}
module.exports = { createWebcache };
