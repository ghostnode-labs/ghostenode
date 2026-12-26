/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B9 – „… schreibt gerade“ im verschlüsselten Privat-Chat. Eigene Umsetzung nach docs/chat-events.md Abschnitt 3.6
 * (VRC Nexus sendet und zeigt das noch nicht): der Schlüssel „tkey“ geht einmal über die normale E2E-Sitzung, die Hinweise selbst sind
 * flüchtige Pakete (send mit eph: 1; der Server legt sie höchstens 20 s ab), AES-256-GCM, Zusatzdaten
 * „NexusEph-v1|absender|empfänger|unterhaltung|kid“. Nie über den Double Ratchet (verworfene Pakete machten Sitzungen kaputt).
 * Gesendet wird nur an bestätigte BROWSER-Geräte einer Person, mit der es schon eine Unterhaltung gibt, nie an Blockierte.
 * Wird von gchat-core.js benutzt (GChatTyping.attach); vorher laden: gc-e2ecore.js.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(root, require('./gc-e2ecore.js')) : factory(root, root.GcE2ECore);
    if (node) module.exports = api; else root.GChatTyping = api;
}(typeof self !== 'undefined' ? self : this, function (root, C) {
    'use strict';

    const GAP_MS = 4000, KEY_MS = 7 * 86400000, KEY_PACKETS = 10000, LIST_MS = 60000, FRESH_MS = 30000, KIDS = 2;
    const KID = /^[0-9a-f]{8}$/, DEV = /^[0-9a-f]{16}$/;
    const obj = o => !!o && typeof o === 'object' && !Array.isArray(o);
    const str = v => (typeof v === 'string' ? v : '');
    const aadOf = (from, to, conv, kid) => 'NexusEph-v1|' + from + '|' + to + '|' + conv + '|' + kid;

    async function crypt(mode, key, iv, aad, data) {
        const s = root.crypto.subtle, k = await s.importKey('raw', key, 'AES-GCM', false, [mode]);
        return new Uint8Array(await s[mode]({ name: 'AES-GCM', iv, additionalData: C.utf8(aad), tagLength: 128 }, k, data));
    }

    /**
     * env: { store, me, now, call, need, snap, lookMany, bundlesFor, seal, flush, pinOf, onTyping(person, on) }
     * Zustand: „tsend“ Person → { kid, k, at, n, devices }, „trecv“ „Person|Gerät“ → { keys: [{ kid, k }] }
     */
    function attach(env) {
        const { store, me, now } = env;
        const last = new Map(), lists = new Map(), seenAt = new Map(), blocks = { at: 0, set: new Set() };

        async function blockedSet() {
            if (now() - blocks.at < LIST_MS && blocks.at) return blocks.set;
            const b = await env.call('blocks', {});
            blocks.set = new Set(((b && b.items) || []).map(x => str(x.uid).toLowerCase()));
            blocks.at = now();
            return blocks.set;
        }
        /** bestätigte Browser-Geräte der Person (eine Minute gemerkt, aber die Vertrauensliste gilt immer frisch) */
        async function targets(who) {
            let c = lists.get(who);
            if (!c || now() - c.at > LIST_MS) {
                const seen = await env.lookMany([who]);
                c = { at: now(), seen, list: (seen[who] ? seen[who].ok : []).filter(x => (seen[who].list.find(d => d && d.device === x.device) || {}).kind === 'web').map(x => Object.assign({ person: who }, x)) };
                lists.set(who, c);
            }
            const rec = await store.get('pin', who), out = [];
            for (const x of c.list) if ((env.pinOf(rec, x.device) || {}).st === 'ok') out.push(x);
            return { seen: c.seen, list: out };
        }
        async function newKey(who, seen, list) {
            const rec = await env.need(), k = { kid: C.hex(C.random(4)), k: C.b64(C.random(32)), at: now(), n: 0, devices: list.map(x => x.device) };
            const payload = { t: 'tkey', v: 2, id: C.hex(C.random(8)), at: now(), conv: who, kid: k.kid, k: k.k };
            const bundles = await env.bundlesFor(seen, list, false);
            await store.tx(async t => {
                const r = await t.get('dev', 'self');
                if (!r || r.id !== rec.id) return;
                const ok = [];
                for (const x of list) if (await env.seal(t, r, x, payload, bundles.get(who + '|' + x.device), false)) ok.push(x.device);
                k.devices = ok;
                t.put('tsend', who, k);
            });
            await env.flush();
            return k;
        }
        /** on = tippt. Still: ein Fehler hier stört den Chat nie → gesendet? */
        async function send(who, on) {
            const had = last.get(who);
            if (on ? had && had.on && now() - had.at < GAP_MS : !had || !had.on) return false;
            last.set(who, { on: !!on, at: now() });
            try {
                if ((await blockedSet()).has(who)) return false;
                // erst wenn beide schon geschrieben haben: vor der eigenen Antwort verriete das Tippen, dass man die Nachricht liest
                const past = await store.history(who);
                if (!past.some(m => !m.me && !m.sys) || !past.some(m => m.me && !m.sys)) return false;
                const t0 = await targets(who);
                if (!t0.list.length) return false;
                let k = await store.get('tsend', who);
                const ids = t0.list.map(x => x.device);
                if (!k || now() - k.at >= KEY_MS || k.n >= KEY_PACKETS || ids.some(d => !k.devices.includes(d)) || k.devices.some(d => !ids.includes(d))) k = await newKey(who, t0.seen, t0.list);
                if (!k.devices.length) return false;
                const { rec, inst } = await env.snap(), key = C.unb64(k.k, 32), msgs = [];
                const plain = C.utf8(JSON.stringify({ t: 'typing', on: !!on, at: now() }));
                for (const dev of k.devices) {
                    const iv = C.random(12), ct = await crypt('encrypt', key, iv, aadOf(me, who, who, k.kid), plain);
                    msgs.push({ to: who, dev, eph: 1, body: JSON.stringify({ p: 'eph1', kid: k.kid, n: C.b64(iv), c: C.b64(ct) }) });
                }
                k.n++;
                await store.tx(async t => { t.put('tsend', who, k); });
                await env.call('send', { device: rec.id, inst, msgs: msgs.slice(0, 50) });
                return true;
            } catch (e) { return false; }
        }
        /** „tkey“ eines bestätigten Geräts (in laufender Änderung) */
        async function key(t, from, device, p) {
            if (from === me || !KID.test(str(p.kid)) || !C.unb64(p.k, 32) || C.unb64(p.k, 32).length !== 32) return;
            const id = from + '|' + device, r = (await t.get('trecv', id)) || { keys: [] };
            if (r.keys.some(x => x.kid === p.kid)) return;
            r.keys = r.keys.concat({ kid: p.kid, k: p.k }).slice(-KIDS);
            t.put('trecv', id, r);
        }
        /** flüchtige Pakete aus „fetch“ (eph) */
        async function receive(list) {
            for (const e of Array.isArray(list) ? list.slice(0, 100) : []) {
                try {
                    const from = str(e.from).toLowerCase(), dev = str(e.from_dev);
                    if (!obj(e) || from === me || !DEV.test(dev) || str(e.body).length > 4096) continue;
                    const p = JSON.parse(e.body);
                    if (!obj(p) || p.p !== 'eph1' || !KID.test(str(p.kid))) continue;
                    if ((env.pinOf(await store.get('pin', from), dev) || {}).st !== 'ok') continue;
                    const r = await store.get('trecv', from + '|' + dev), k = r && r.keys.find(x => x.kid === p.kid);
                    const iv = C.unb64(p.n, 12), ct = C.unb64(p.c, 4096);
                    if (!k || !iv || iv.length !== 12 || !ct) continue;
                    const d = JSON.parse(C.text(await crypt('decrypt', C.unb64(k.k, 32), iv, aadOf(from, me, me, p.kid), ct)));
                    const id = from + '|' + dev;
                    if (!obj(d) || d.t !== 'typing' || !Number.isSafeInteger(d.at) || Math.abs(now() - d.at) > FRESH_MS || d.at <= (seenAt.get(id) || 0)) continue;
                    seenAt.set(id, d.at);
                    if (seenAt.size > 500) seenAt.clear();
                    env.onTyping(from, d.on === true);
                } catch (e2) { /* verwerfen */ }
            }
        }
        /** nach einer eigenen Nachricht gleich neu prüfen (vorher galt vielleicht „noch nicht geantwortet“) */
        const reset = who => { last.delete(who); };
        return { send, key, receive, reset };
    }

    return { attach, GAP_MS };
}));
