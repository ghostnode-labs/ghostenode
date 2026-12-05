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
 *   2. „arcticshift“ (kostenloses Archiv eines Dritten, Grauzone, nur „new“) – Recht „grauzone“, oder jeder Schlüssel, wenn die
 *      Besitzerin „ghostnode socialapi arcticshift alle“ gesetzt hat (Freigabe je Anbieter: aus|besitzerin|alle);
 *   3. „reddit-app“ (anonymer Client einer Reddit-App, Grauzone, Vorgabe aus, kann hot/top/rising);
 *   4. „redditapis“ (Dienst eines Dritten, bezahlt, Grauzone);
 *   5. „reddit-direkt“ (Grauzone, Vorgabe aus);
 *   6. sonst 503. Bei Fehler/Pause/Budget/nicht unterstützter Sortierung geht es zum nächsten Anbieter (Rückfall).
 * 18+ gilt wie überall: nur mit Recht „adult“ UND nsfw=1 UND ohne Not-Aus; sonst werden 18+-Beiträge nie geliefert.
 */
const { err } = require('./model');

const TIMES = ['day', 'week', 'month', 'year', 'all'];
const KEY = /^[A-Za-z0-9_-]{1,64}$/;
const SEEN_MAX = 150, SEEN_TTL = 86400;

/** Grauzone: nur Schlüssel mit Recht „grauzone“ (auch „admin“ reicht nicht) */
const grey = client => { if (!client.scopes.has('grauzone')) throw err(403, 'grauzone_only', 'Reddit-Webcache über Grauzonen-Anbieter: nur Besitzerin.', { provider: 'reddit' }); };

function createWebcache({ cfg, cache, providers, kv, now, note, panicOn, need, textParam, intParam, cached, random = Math.random, providerCall, accessOk, accessOf }) {
    const bg = new Map();   // laufende Hintergrund-Aktualisierungen (Schlüssel → Versprechen; settle() wartet darauf, nützlich für Tests)

    /** Quellen in Vorrang-Reihenfolge für diesen Aufrufer → [{ id, p, mode }] oder wirft.
     *  offiziell (alle) → arcticshift (kostenlos) → redditapis (bezahlt) → reddit-direkt; die Grauzonen-Anbieter nur mit Recht „grauzone“. */
    const GREY_ORDER = [['arcticshift', 'arcticshift'], ['reddit-app', 'app'], ['redditapis', 'redditapis'], ['reddit-direkt', 'direkt']];
    function sources(client) {
        const off = providers.reddit, st = off.status();
        // Grauzonen-Anbieter: nur die, die dieser Schlüssel nutzen darf (besitzerin ⇒ Recht „grauzone“, alle ⇒ jeder)
        const allowed = ([id]) => { const s = providers[id].status(); return s.enabled && accessOk(client, s); };
        if (st.enabled && st.mode === 'api') {   // offiziell: für alle, danach die freigegebenen Grauzonen-Anbieter als Rückfall
            const out = [{ id: 'reddit', p: off, mode: 'api' }];
            for (const [id, mode] of GREY_ORDER) if (allowed([id])) out.push({ id, p: providers[id], mode });
            return out;
        }
        const enabled = GREY_ORDER.filter(([id]) => providers[id].status().enabled);
        if (enabled.length) {
            const ok = enabled.filter(allowed);
            if (!ok.length) grey(client);   // 403 statt „nicht eingerichtet“
            return ok.map(([id, mode]) => ({ id, p: providers[id], mode }));
        }
        throw err(503, 'provider_not_configured', 'Reddit-Webcache: ' + off.status().hint + ' – oder „ghostnode socialapi arcticshift|reddit-app|redditapis|reddit-direkt an“ (Grauzone).', { provider: 'reddit' });
    }
    /** Rückfall zum nächsten Anbieter bei Fehler/Pause/Limit/Budget; nicht bei Rechte-/Eingabefehlern oder „nicht lesbar“ */
    const fallsThrough = e => !!e && typeof e.status === 'number' && (e.status >= 429 || e.status === 410) && e.code !== 'adult_paused';
    /** fn(src) der Reihe nach für jede Quelle; „Sortierung nicht möglich“ überspringt die Quelle ohne Abruf */
    async function chain(client, fn) {
        const all = sources(client);
        let last = null;
        for (let i = 0; i < all.length; i++) {
            try { return await fn(all[i]); }
            catch (e) {
                if (!(e && e.skip) && !fallsThrough(e)) throw e;
                if (!last || !e.skip) last = e;
            }
        }
        throw last;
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
        if (!src.p.sorts.includes(sort)) { const e = err(400, 'bad_request', 'Sortierung nicht möglich – erlaubt: ' + src.p.sorts.join(', ') + '.'); e.skip = true; throw e; }
        let t = textParam(query.get('t'), 8, 't').toLowerCase();
        const times = src.p.times || TIMES;
        if (t && !times.includes(t)) { const e = err(400, 'bad_request', '„t“ muss ' + (times.join(', ') || 'leer') + ' sein.'); e.skip = true; throw e; }
        t = (src.p.timeSorts || ['top']).includes(sort) ? (t || 'week') : '';
        return { sub, sort, t };
    }

    /** Liste holen: frisch → sofort; veraltet (aber noch nicht verworfen) → sofort ausliefern und im Hintergrund erneuern (stale-while-revalidate);
     *  fehlt sie ganz → abrufen. Fehler beim Erneuern lassen den alten Stand stehen. */
    async function list(src, { sub, sort, t }) {
        const ttl = cfg.ttl[src.id].feed;
        const key = 'v1|' + src.id + '|bulk|' + sub + '|' + sort + '|' + t + '|' + src.mode + '|' + accessOf(src.p.status());   // Freigabe im Schlüssel: „besitzerin“-Listen nie unter „alle“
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
        const adult = adultFlag(client, query);
        return chain(client, src => callWith(src, adult, type, rest, query));
    }
    async function callWith(src, adult, type, rest, query) {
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

    /** Vorschläge: Quellen der Reihe nach (Rückfall bei Fehler/Pause); rest = Suchtext (Pfadform) oder ?q= */
    async function autocomplete(client, rest, query) {
        need(client, 'read');
        const q = new URLSearchParams(query); if (rest) q.set('q', rest);
        if (q.get('nsfw') != null && q.get('adult') == null) q.set('adult', q.get('nsfw'));
        return chain(client, async src => Object.assign(await providerCall(client, src.id, 'autocomplete', '', q), { via: src.id }));
    }
    const settle = () => Promise.all([...bg.values()]);
    return { call, autocomplete, settle, sources };
}
module.exports = { createWebcache };
