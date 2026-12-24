// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B2 – Prüfungen des Protokollkerns (assets/js/gchat-proto.js) gegen die App-Vektoren (fixtures/chat-e2e/vectors.json)
// und Negativfälle. Läuft unverändert in Node (gchat_proto_test.js) und im Browser (gchat_proto_browser.js). Nur Testdaten.
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(node ? require('../../assets/js/gc-e2ecore.js') : root.GcE2ECore, node ? require('../../assets/js/gchat-proto.js') : root.GChatProto);
    if (node) module.exports = api; else root.GChatSuite = api;
}(typeof self !== 'undefined' ? self : this, function (C, P) {
    'use strict';
    const S = () => globalThis.crypto.subtle;
    const PKCS8 = { X25519: '302e020100300506032b656e04220420', Ed25519: '302e020100300506032b657004220420' };

    const FIXED_PUB = '07a37cbc142093c8b755dc1b10e86cb426374ad16aa853ed0bdfc0b2b86d1c7c';

    function ok(c, msg) { if (!c) throw new Error('Erwartung nicht erfüllt: ' + msg); }
    function eq(a, b, msg) {
        const x = JSON.stringify(a), y = JSON.stringify(b);
        if (x !== y) throw new Error((msg || 'ungleich') + ': ' + String(x).slice(0, 160) + ' != ' + String(y).slice(0, 160));
    }
    async function rejects(fn, code, msg) {
        try { await fn(); } catch (e) {
            ok(e && e.name === 'GcError', msg + ' (fremder Fehler ' + (e && e.name) + ': ' + (e && e.message) + ')');
            if (code) eq(e.code, code, msg + ' Code');
            return e;
        }
        throw new Error('nicht abgelehnt: ' + msg);
    }
    const snap = o => JSON.stringify(o);

    /** PKCS#8 (Base64) → { pub, priv: nicht auslesbar } */
    async function importPair(name, pkcs8) {
        const der = C.unb64(pkcs8), usage = name === 'X25519' ? ['deriveBits'] : ['sign'];
        const open = await S().importKey('pkcs8', der, { name }, true, usage);
        const x = (await S().exportKey('jwk', open)).x.replace(/-/g, '+').replace(/_/g, '/');
        return { pub: x + '='.repeat((4 - x.length % 4) % 4), priv: await S().importKey('pkcs8', der, { name }, false, usage) };
    }
    /** Schlüsselkasten mit vorgegebenen Schlüsseln (Reihenfolge der App) */
    function queueKeys(list) {
        const left = list.slice();
        return { left, gen: async () => { ok(left.length, 'mehr Schlüssel erzeugt als die App'); return importPair('X25519', left.shift()); }, dh: P.webKeys.dh };
    }
    /** Schlüsselkasten mit aus einem Startwert abgeleiteten Schlüsseln (dieselbe Folge wie die Attrappe der App im Zufallstest) */
    function seededKeys(label) {
        let n = 0;
        const next = async name => {
            const s = await C.sha256(label + '|' + (++n));
            s[0] |= s[0] ? 0 : 1;   // wie die Attrappe der App: WebKit importiert keinen PKCS#8-Schlüssel, der mit 0x00 beginnt
            return importPair(name, C.b64(C.concat(C.unhex(PKCS8[name]), s)));
        };
        return { gen: () => next('X25519'), gen25519: () => next('Ed25519'), dh: P.webKeys.dh };
    }

    async function vectorDevice(d) {
        const idDh = await importPair('X25519', d.idDh.priv), idSig = await importPair('Ed25519', d.idSig.priv);
        eq([idDh.pub, idSig.pub], [d.idDh.pub, d.idSig.pub], 'öffentliche Teile');
        const spk = await importPair('X25519', d.pre_keys[0]), opks = {};
        for (let i = 1; i < d.pre_keys.length; i++) opks[i] = { priv: (await importPair('X25519', d.pre_keys[i])).priv };
        return { v: 1, idDh, idSig, spk: { id: d.spk.id, pub: d.spk.pub, priv: spk.priv, sig: d.spk.sig, at: d.at }, oldSpk: {}, opks, nextOpk: d.pre_keys.length, spkId: d.spk.id, pendingOpks: d.opks.slice(), eks: {} };
    }

    /** zwei frische Geräte mit Zufallsschlüsseln */
    async function pairUp(opkCount) {
        const make = async () => {
            const dev = await P.newDevice({ opkCount: opkCount === undefined ? 5 : opkCount });
            return { dev, id: await P.deviceId(dev.idSig.pub), pin: { ik_sig: dev.idSig.pub, ik_dh: dev.idDh.pub }, peer: P.emptyPeer() };
        };
        const a = await make(), b = await make();
        const bundleOf = (x, opk) => Object.assign(P.bundle(x.dev), { device: x.id, opk: opk ? x.dev.pendingOpks[opk - 1] : null });
        const initiate = async (from, to, opk, prefer) => { from.peer = (await P.initiate(from.dev, from.peer, bundleOf(to, opk), { pin: to.pin, device: to.id, prefer })).peer; };
        const send = async (from, to, text, ses2) => { const r = await P.send(from.peer, text, { pin: to.pin, ses2: ses2 !== false }); from.peer = r.peer; return r.env; };
        const recv = async (to, from, env) => { const r = await P.receive(to.dev, to.peer, env, { device: from.id, pin: from.pin }); to.dev = r.dev; to.peer = r.peer; return r; };
        return { a, b, bundleOf, initiate, send, recv };
    }

    async function run(vec, log) {
        let total = 0, fails = 0;
        async function t(name, fn) {
            total++;
            try { await fn(); log('ok   ' + name); }
            catch (e) { fails++; log('FAIL ' + name + ' – ' + (e && e.message)); }
        }
        const probe = await importPair('Ed25519', vec.devices[0].idSig.priv);
        const deterministic = C.b64(await C.sign(probe.priv, C.utf8('a'))) === C.b64(await C.sign(probe.priv, C.utf8('a')));   // WebKit signiert zufällig

        await t('Fähigkeiten des Browsers', async () => ok(await P.supported(), 'supported'));
        await t('Vektoren: Geräte-ID und signierter Pre-Key (gültig/ungültig)', async () => {
            for (const d of vec.devices) eq(await P.deviceId(d.idSig.pub), d.device, d.name);
            for (const v of vec.spk) eq(await P.verifySpk(v.bundle), v.valid, v.name);
        });
        await t('Vektoren: newDevice mit denselben Schlüsseln ergibt dasselbe Gerät', async () => {
            const d = vec.devices[0], keys = queueKeys(d.pre_keys);
            const dev = await P.newDevice({ identity: { idDh: await importPair('X25519', d.idDh.priv), idSig: await importPair('Ed25519', d.idSig.priv) }, keys, opkCount: d.opks.length, now: d.at });
            const b = P.bundle(dev);
            eq([keys.left.length, b.spk.id, b.spk.pub, b.opks], [0, d.spk.id, d.spk.pub, d.opks]);
            if (deterministic) eq(b.spk.sig, d.spk.sig, 'Signatur');
            ok(await P.verifySpk(b), 'Signatur gültig');
        });

        for (const script of vec.scripts) {
            await t('Vektoren: ' + script.name, async () => {
                const side = {};
                for (const d of vec.devices) side[d.name] = { dev: await vectorDevice(d), id: d.device, pin: { ik_sig: d.idSig.pub, ik_dh: d.idDh.pub }, peer: P.emptyPeer() };
                const other = n => side[n === 'A' ? 'B' : 'A'];
                let i = 0;
                for (const s of script.steps) {
                    const me = side[s.who], them = other(s.who), where = 'Schritt ' + (++i) + ' ' + s.op + (s.name ? ' ' + s.name : '');
                    const before = snap([me.dev, me.peer]);
                    if (s.op === 'initiate') {
                        const keys = queueKeys(s.keys);
                        const r = await P.initiate(me.dev, me.peer, s.bundle, { pin: them.pin, device: them.id, prefer: s.prefer, keys });
                        eq(snap([me.dev, me.peer]), before, where + ': Eingaben unverändert');
                        me.peer = r.peer;
                        const st = me.peer.list.find(x => x.born === r.session);
                        eq([st.rk, st.cks, st.pre, C.hex(C.unb64(st.ad))], [s.expect.rk, s.expect.cks, s.expect.pre, s.expect.ad_hex], where);
                        eq(keys.left.length, 0, where + ': Schlüssel verbraucht');
                    } else if (s.op === 'send') {
                        const r = await P.send(me.peer, s.text, { pin: them.pin, ses2: s.ses2 });
                        eq(snap([me.dev, me.peer]), before, where + ': Eingaben unverändert');
                        eq(r.body, s.body, where + ': Bytes wie die App');
                        eq(r.peer.list.find(x => x.born === r.session).cks, C.b64(C.unhex(s.expect.next_ck_hex)), where + ': nächste Kette');
                        me.peer = r.peer;
                    } else if (s.op === 'receive') {
                        const keys = queueKeys(s.keys);
                        const r = await P.receive(me.dev, me.peer, s.env, { device: them.id, pin: them.pin, keys });
                        eq(snap([me.dev, me.peer]), before, where + ': Eingaben unverändert');
                        eq(r.text, s.expect.text, where);
                        if (s.prefer) r.peer = P.prefer(r.peer, r.session);
                        eq(keys.left.length, 0, where + ': Schlüssel verbraucht');
                        me.dev = r.dev; me.peer = r.peer;
                    } else if (s.op === 'reject') {
                        const keys = queueKeys(s.keys);
                        const e = await rejects(() => P.receive(me.dev, me.peer, s.env, { device: them.id, pin: them.pin, keys }), s.code, where);
                        eq([e.retry, e.heal, snap([me.dev, me.peer])], [false, s.heal, before], where + ': Neuaufbau wie die App, Stand unverändert');
                        eq(keys.left.length, 0, where + ': Schlüssel verbraucht wie die App');
                    } else if (s.op === 'rotate') {
                        me.dev = await P.rotateSpk(me.dev, { keys: queueKeys(s.keys), now: s.at });
                        eq([me.dev.spk.id, me.dev.spk.pub], [s.expect.spk.id, s.expect.spk.pub], where);
                        if (deterministic) eq(me.dev.spk.sig, s.expect.spk.sig, where + ' Signatur');
                    } else if (s.op === 'drop') {
                        me.peer = P.emptyPeer();
                    } else if (s.op === 'picked') {
                        const r = await P.send(me.peer, 'probe', { pin: them.pin, ses2: s.ses2 });
                        eq([r.env.h.dh, r.peer.list.find(x => x.born === r.session).ek], [s.expect.dh, s.expect.ek], where);
                    } else throw new Error('unbekannter Schritt ' + s.op);
                }
            });
        }

        await t('Vektoren: Sicherheitsnummer 1×1, 2×3, 14×4, unabhängig von der Reihenfolge', async () => {
            for (const v of vec.safety) {
                eq(await P.safetyNumber(v.mine, v.theirs), v.number, v.name);
                eq(await P.safetyNumber(v.theirs.slice().reverse(), v.mine), v.number, v.name + ' getauscht');
            }
        });
        await t('Vektoren: Gruppennachricht, Bild, Sprache (nur WebCrypto, für B9)', async () => {
            const g = vec.group, mk = await C.hmac(C.unb64(g.ck), new Uint8Array([1])), okm = await C.hkdf(mk, new Uint8Array(32), 'NexusGroupMsg-v1', 44);
            eq([C.hex(okm.subarray(0, 32)), C.hex(okm.subarray(32))], [g.key_hex, g.nonce_hex]);
            eq(C.b64(await C.hmac(C.unb64(g.ck), new Uint8Array([2]))), g.next_ck);
            const ct = C.unb64(g.env.c);
            ok(await C.verify(g.sig_pub, C.concat(C.utf8(g.aad), ct), g.env.sig), 'Signatur');
            eq(C.text(await C.open(okm.subarray(0, 32), okm.subarray(32), g.aad, ct)), g.plaintext);
            const k = await S().importKey('raw', C.unb64(vec.image.key), 'AES-GCM', false, ['decrypt']);
            eq(C.b64(new Uint8Array(await S().decrypt({ name: 'AES-GCM', iv: C.unb64(vec.image.nonce) }, k, C.unb64(vec.image.ct)))), vec.image.plain, 'Bild');
            const v = vec.voice;
            eq(await C.sha256hex(C.unb64(v.ct)), v.meta.h);
            eq(C.b64(await C.open(C.unb64(v.meta.k), C.unb64(v.meta.n), 'NexusVoice-v1', C.unb64(v.ct))), v.plain, 'Sprache');
        });

        // ------------------------------------------------------------ Grenzen und Negativfälle
        await t('1000 übersprungene gehen, 1001 nicht (Stand unverändert)', async () => {
            eq([P.MAX_SKIP, P.MAX_SESSIONS], [1000, 4], 'Grenzen wie die App');
            const w = await pairUp();
            await w.initiate(w.a, w.b, 1);
            await w.recv(w.b, w.a, await w.send(w.a, w.b, 'start'));
            await w.recv(w.a, w.b, await w.send(w.b, w.a, 'antwort'));
            const sent = [];
            for (let i = 0; i < P.MAX_SKIP + 2; i++) sent.push(await w.send(w.a, w.b, 'n' + i));
            const before = snap([w.b.dev, w.b.peer]);
            await rejects(() => w.recv(w.b, w.a, sent[P.MAX_SKIP + 1]), 'skip', '1001 übersprungen');
            eq(snap([w.b.dev, w.b.peer]), before, 'unverändert');
            eq((await w.recv(w.b, w.a, sent[P.MAX_SKIP])).text, 'n' + P.MAX_SKIP);
            eq(Object.keys(w.b.peer.list[0].skipped).length, P.MAX_SKIP, 'aufbewahrt');
            eq((await w.recv(w.b, w.a, sent[0])).text, 'n0');
        });
        await t('höchstens 4 Sitzungen; verdrängte erste Nachricht bleibt abgelehnt (Merkliste, auch mit gesetztem obersten Bit)', async () => {
            const w = await pairUp(10), firsts = [];
            for (let i = 0; i < 7; i++) {
                await w.initiate(w.a, w.b, 0, true);
                firsts.push(await w.send(w.a, w.b, 's' + i));
                await w.recv(w.b, w.a, firsts[i]);
                ok(w.b.peer.list.length <= P.MAX_SESSIONS && w.a.peer.list.length <= P.MAX_SESSIONS, 'Grenze');
            }
            eq(w.b.peer.list.length, P.MAX_SESSIONS);
            await rejects(() => w.recv(w.b, w.a, firsts[0]), 'replay', 'verdrängte Sitzung');
            const twisted = JSON.parse(JSON.stringify(firsts[0])), ek = C.unb64(twisted.pre.ek);
            ek[31] ^= 0x80; twisted.pre.ek = C.b64(ek);
            await rejects(() => w.recv(w.b, w.a, twisted), 'replay', 'oberstes Bit');
            const v = await pairUp(2);
            await v.initiate(v.a, v.b, 1); await v.recv(v.b, v.a, await v.send(v.a, v.b, 'x')); await v.recv(v.a, v.b, await v.send(v.b, v.a, 'y'));
            for (let i = 0; i < 6; i++) await v.initiate(v.a, v.b, 0);
            const kept = await v.send(v.a, v.b, 'z');
            ok(!kept.pre && (await v.recv(v.b, v.a, kept)).text === 'z', 'die bestätigte Sitzung wird nie verdrängt');
        });
        await t('Merkliste bleibt, solange der signierte Pre-Key liegt, danach lehnt „unbekannter Pre-Key“ ab', async () => {
            const w = await pairUp(3);
            await w.initiate(w.a, w.b, 0);
            const first = await w.send(w.a, w.b, 'x');
            await w.recv(w.b, w.a, first);
            w.b.peer = P.emptyPeer();
            const now = Date.now();
            w.b.dev = await P.rotateSpk(w.b.dev, { now: now + 8 * 86400000 });
            w.b.dev = await P.rotateSpk(w.b.dev, { now: now + 16 * 86400000 });
            eq([Object.keys(w.b.dev.eks).length, Object.keys(w.b.dev.oldSpk)], [1, ['1', '2']], 'alte Pre-Keys noch da');
            await rejects(() => w.recv(w.b, w.a, first), 'replay', 'gemerkt');
            w.b.dev = await P.rotateSpk(w.b.dev, { now: now + 60 * 86400000 });
            eq(Object.keys(w.b.dev.eks).length, 0, 'aufgeräumt');
            await rejects(() => w.recv(w.b, w.a, first), 'spk', 'Pre-Key gelöscht');
        });
        await t('ohne Pin kein Senden, Annehmen oder Aufbauen; fremde Schlüssel im Paket oder Kopf abgelehnt', async () => {
            const w = await pairUp(), x = await pairUp();
            const b = w.bundleOf(w.b, 1);
            await rejects(() => P.initiate(w.a.dev, w.a.peer, b, { device: w.b.id }), 'alien', 'ohne Pin');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, b, { pin: x.a.pin, device: w.b.id }), 'alien', 'anderer Pin');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, b, { pin: { ik_sig: x.a.pin.ik_sig }, device: w.b.id }), 'alien', 'anderer Pin ohne ik_dh');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, b, { pin: w.b.pin, device: x.a.id }), 'alien', 'andere Geräte-ID');
            // dieselbe Identität hat gültig einen anderen ik_dh unterschrieben: der Pin entscheidet
            const twin = await P.newDevice({ opkCount: 0, identity: { idDh: x.a.dev.idDh, idSig: w.b.dev.idSig } });
            await rejects(() => P.initiate(w.a.dev, w.a.peer, P.bundle(twin), { pin: w.b.pin, device: w.b.id }), 'alien', 'anderer ik_dh, gültig unterschrieben');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, Object.assign({}, b, { ik_dh: x.a.dev.idDh.pub }), { pin: { ik_sig: w.b.pin.ik_sig }, device: w.b.id }), 'spk', 'ik_dh getauscht');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, Object.assign({}, b, { spk: Object.assign({}, b.spk, { id: '1' }) }), { pin: w.b.pin, device: w.b.id }), 'format', 'spk.id als Text');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, Object.assign({}, b, { opk: { id: 1.5, pub: b.opk.pub } }), { pin: w.b.pin, device: w.b.id }), 'format', 'opk.id Bruch');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, Object.assign({}, b, { spk: undefined }), { pin: w.b.pin, device: w.b.id }), 'format', 'ohne spk');
            await rejects(() => P.initiate(w.a.dev, w.a.peer, Object.assign({}, b, { opk: { id: 1, pub: C.b64(new Uint8Array(32)) } }), { pin: w.b.pin, device: w.b.id }), 'weak', 'Nullpunkt');
            await w.initiate(w.a, w.b, 1);
            await rejects(() => P.send(w.a.peer, 'geheim', {}), 'alien', 'senden ohne Pin');
            await rejects(() => P.send(w.a.peer, 'geheim', { pin: x.a.pin }), 'nosession', 'senden mit anderem Pin');
            eq(P.hasSession(w.a.peer, x.a.pin), false);
            const env = await w.send(w.a, w.b, 'geheim');
            await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: w.a.id }), 'alien', 'annehmen ohne Pin');
            await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: w.a.id, pin: { ik_sig: w.a.pin.ik_sig } }), 'alien', 'Pin ohne ik_dh');
            await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: x.a.id, pin: w.a.pin }), 'alien', 'fremde Geräte-ID');
            await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: w.a.id, pin: Object.assign({}, w.a.pin, { ik_dh: x.a.pin.ik_dh }) }), 'alien', 'anderer ik_dh gepinnt');
            await w.recv(w.b, w.a, env);
            const next = await w.send(w.a, w.b, 'zwei');
            await rejects(() => P.receive(w.b.dev, w.b.peer, { h: next.h, c: next.c }, { device: x.a.id, pin: w.a.pin }), 'alien', 'fremde Geräte-ID ohne Kopf');
            await rejects(() => P.receive(w.b.dev, w.b.peer, Object.assign({ h: next.h, c: next.c }), { device: w.a.id, pin: Object.assign({}, w.a.pin, { ik_dh: x.a.pin.ik_dh }) }), 'nosession', 'Sitzung passt nicht zum Pin');
            await rejects(() => P.receive(w.b.dev, w.b.peer, { g: 'ab', s: 'cd', i: 0, c: '' }, { device: w.a.id, pin: w.a.pin }), 'format', 'Gruppe');
            await rejects(() => P.receive(w.b.dev, w.b.peer, { p: 'signal-v1' }, { device: w.a.id, pin: w.a.pin }), 'format', 'signal-v1');
            await rejects(() => P.receive(w.b.dev, w.b.peer, null, { device: w.a.id, pin: w.a.pin }), 'format', 'leer');
        });
        await t('beliebiges JSON vom Server endet immer als GcError ohne retry (die Nachricht kann bestätigt werden)', async () => {
            const w = await pairUp();
            await w.initiate(w.a, w.b, 1);
            await w.recv(w.b, w.a, await w.send(w.a, w.b, 'x'));
            const good = await w.send(w.a, w.b, 'y'), odd = { toString: 1, valueOf: 1 }, before = snap([w.b.dev, w.b.peer]);
            const bad = [1, 'text', [], {}, { h: 'x' }, { h: null, c: good.c }, { h: { dh: odd, n: 0, pn: 0 }, c: good.c }, { h: Object.assign({}, good.h, { n: odd }), c: good.c },
                { h: Object.assign({}, good.h, { dh: '__proto__' }), c: good.c }, { h: Object.assign({}, good.h, { n: 1e300 }), c: good.c }, { h: good.h, c: 5 }, { h: good.h, c: 'AAAA' },
                { pre: 'x' }, { pre: {} }, { pre: { ek: odd, ik_dh: odd, ik_sig: odd } }, { pre: Object.assign({}, good.pre, { ek: w.a.pin.ik_dh, spk: odd }), h: good.h, c: good.c }];
            for (const env of bad) {
                const e = await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: w.a.id, pin: w.a.pin }), null, snap(env));
                eq(e.retry, false, snap(env));
            }
            // tausendfach verschachtelt: darf weder den Stapel sprengen noch als „später erneut“ den Eingang blockieren
            let deep = [];
            for (let i = 0; i < 200000; i++) deep = [deep];
            for (const env of [deep, { x: deep, h: deep, c: deep }, { pre: deep }, { h: { dh: deep, n: 0, pn: 0 }, c: good.c }]) eq((await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: w.a.id, pin: w.a.pin }), null, 'tief')).retry, false, 'tief');
            eq((await rejects(() => P.initiate(w.a.dev, w.a.peer, Object.assign(w.bundleOf(w.b, 1), { spk: deep, x: deep }), { pin: w.b.pin, device: w.b.id }), 'format', 'tiefes Paket')).retry, false);
            // Feldnamen, die Objekte verändern könnten; Zusatzfelder stören nicht und landen nirgends
            const evil = JSON.parse('{"__proto__":{"polluted":1},"constructor":{"prototype":{"polluted":1}}}');
            const r = await P.receive(w.b.dev, w.b.peer, Object.assign(JSON.parse('{"__proto__":{"polluted":1}}'), evil, { h: Object.assign({}, good.h, { extra: 1 }), c: good.c, pre: Object.assign({ extra: 1 }, good.pre) }), { device: w.a.id, pin: w.a.pin });
            ok(r.text === 'y' && ({}).polluted === undefined && !/polluted|extra/.test(snap([r.dev, r.peer])), 'Zusatzfelder');
            eq(snap([w.b.dev, w.b.peer]), before, 'Stand unverändert');
        });
        await t('Schlüssel nicht ladbar: retry statt heal, nichts verbraucht, Meldung ohne Inhalt', async () => {
            const w = await pairUp();
            await w.initiate(w.a, w.b, 1);
            const env = await w.send(w.a, w.b, 'KLARTEXT-GEHEIM');
            const broken = { gen: async () => { throw new Error('KEK fehlt'); }, dh: async () => { const e = new Error('KEK fehlt'); e.name = 'InvalidAccessError'; throw e; } };
            const before = snap(w.b.dev);
            const e = await rejects(() => P.receive(w.b.dev, w.b.peer, env, { device: w.a.id, pin: w.a.pin, keys: broken }), 'keys', 'dh');
            eq([e.retry, e.heal, snap(w.b.dev)], [true, false, before]);
            ok(!/KLARTEXT|KEK/.test(e.message + String(e.stack).split('\n')[0]), 'Meldung');
            await w.recv(w.b, w.a, env);
            const r = await w.send(w.b, w.a, 'zurück');
            const e2 = await rejects(() => P.receive(w.a.dev, w.a.peer, r, { device: w.b.id, pin: w.b.pin, keys: broken }), 'keys', 'Ratchet');
            eq(e2.retry, true);
            // umhüllter Schlüssel lässt sich nicht auspacken: der Browser wirft denselben Fehlernamen wie bei einem schwachen Punkt
            for (const name of ['OperationError', 'DataError', 'TypeError']) {
                const locked = { gen: P.webKeys.gen, dh: async () => { const e = new Error('KEK'); e.name = name; throw e; } };
                const e3 = await rejects(() => P.receive(w.a.dev, w.a.peer, r, { device: w.b.id, pin: w.b.pin, keys: locked }), 'keys', name);
                eq([e3.retry, e3.heal], [true, false], name);
            }
            await rejects(() => P.receive(w.a.dev, w.a.peer, r, { device: w.b.id, pin: w.b.pin, keys: { gen: P.webKeys.gen, dh: async () => new Uint8Array(32) } }), 'weak', 'Null-Ergebnis');
            eq((await w.recv(w.a, w.b, r)).text, 'zurück', 'danach lesbar');
        });
        await t('Erzeugen bricht ab (WebKit): bis zu 3-mal fängt der Kern es auf, danach „später erneut“ und nichts Halbes', async () => {
            const w = await pairUp(), sub = S(), real = sub.generateKey.bind(sub);
            let fail = 0, calls = 0;
            sub.generateKey = (...a) => { calls++; if (fail-- > 0) { const e = new Error('innen'); e.name = 'OperationError'; return Promise.reject(e); } return real(...a); };
            try {
                fail = 3; await w.initiate(w.a, w.b, 1); eq(calls, 5, 'Versuche');
                const env = await w.send(w.a, w.b, 'x'), before = snap([w.a.dev, w.a.peer, w.b.dev, w.b.peer]);
                for (const fn of [() => w.recv(w.b, w.a, env), () => w.initiate(w.a, w.b, 2), () => P.newDevice({ opkCount: 1 }), () => P.rotateSpk(w.b.dev), () => P.addOpks(w.b.dev, 1)]) {
                    fail = 4;
                    const e = await rejects(fn, 'keys', 'dauerhaft'); eq([e.retry, e.heal, /innen/.test(e.message)], [true, false, false]);
                }
                fail = 0; eq(snap([w.a.dev, w.a.peer, w.b.dev, w.b.peer]), before, 'Stand unverändert');
                eq((await w.recv(w.b, w.a, env)).text, 'x', 'danach lesbar');
            } finally { delete sub.generateKey; }
        });
        await t('Schlüssel für die Sicherung: X25519 mit führendem 0x00 lädt überall und ist derselbe; Ed25519 wird neu gewürfelt', async () => {
            const head = C.unhex(PKCS8.X25519), other = await P.webKeys.gen();
            for (const rest of [C.random(31), C.concat(new Uint8Array(3), C.random(28))]) {
                const zero = C.concat(head, new Uint8Array(1), rest), one = C.concat(head, new Uint8Array([1]), rest), kept = C.b64(zero);
                const k0 = await P.importX25519(zero), k1 = await S().importKey('pkcs8', one, { name: 'X25519' }, false, ['deriveBits']);
                eq([k0.extractable, k0.usages, C.b64(zero)], [false, ['deriveBits'], kept], 'nicht auslesbar, Eingabe unverändert');
                eq(C.b64(await P.webKeys.dh(k0, C.unb64(other.pub))), C.b64(await P.webKeys.dh(k1, C.unb64(other.pub))), 'gleiches DH-Ergebnis');
            }
            // feste Werte aus Node/OpenSSL (Testschlüssel 00 02 03 … 1f 20)
            const fixed = C.concat(head, new Uint8Array(1), new Uint8Array(31).map((_, i) => i + 2)), nine = new Uint8Array(32); nine[0] = 9;
            eq(C.hex(await P.webKeys.dh(await P.importX25519(fixed), nine)), FIXED_PUB, 'öffentlicher Schlüssel wie OpenSSL');
            await rejects(() => P.importX25519(C.concat(C.unhex(PKCS8.Ed25519), C.random(32))), 'format', 'Ed25519 nie');
            for (const bad of [null, 'x', head, C.concat(head, C.random(33))]) await rejects(() => P.importX25519(bad), 'format', 'Länge');
            await rejects(() => P.newBackupPair('RSA'), 'format', 'Verfahren');
            // wie B6: umhüllen, dann direkt nicht auslesbar auspacken
            const kek = await S().generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
            for (const name of ['X25519', 'Ed25519']) {
                const p = await P.newBackupPair(name), iv = C.random(12);
                ok(p.priv.extractable && new Uint8Array(await S().exportKey('pkcs8', p.priv))[16] !== 0 && C.unb64(p.pub, 32).length === 32, name);
                const wrapped = await S().wrapKey('pkcs8', p.priv, kek, { name: 'AES-GCM', iv }), back = await S().unwrapKey('pkcs8', wrapped, kek, { name: 'AES-GCM', iv }, { name }, false, name === 'X25519' ? ['deriveBits'] : ['sign']);
                eq(back.extractable, false);
                if (name === 'Ed25519') ok(await C.verify(p.pub, C.utf8('x'), C.b64(await C.sign(back, C.utf8('x')))), 'Signatur');
                else eq(C.hex(await P.webKeys.dh(back, nine)), C.hex(C.unb64(p.pub)), 'öffentlicher Teil passt');
            }
            // beginnt der Schlüssel mit 0x00, wird neu gewürfelt
            const sub = S(), real = sub.exportKey.bind(sub);
            let zeros = 2, seen = 0;
            sub.exportKey = async (f, k) => { const out = await real(f, k); if (f !== 'pkcs8') return out; seen++; const u = new Uint8Array(out); if (zeros-- > 0) u[16] = 0; else if (u[16] === 0) u[16] = 1; return u.buffer; };   // echter Zufall beginnt in 1 von 256 Fällen selbst mit 0x00: hier nicht mitzählen
            try { await P.newBackupPair('Ed25519'); eq(seen, 3, 'neu gewürfelt'); zeros = 1e9; await rejects(() => P.newBackupPair('Ed25519'), 'keys', 'gibt auf'); } finally { delete sub.exportKey; }
        });
        await t('Pin ohne bestätigten ik_dh: fremde Sitzung wird nicht benutzt, aber behalten; Einmal-Schlüssel wachsen nicht grenzenlos', async () => {
            const w = await pairUp();
            await w.initiate(w.a, w.b, 1);
            await w.recv(w.b, w.a, await w.send(w.a, w.b, 'x'));
            const half = { ik_sig: w.a.pin.ik_sig };
            await rejects(() => P.send(w.b.peer, 'y', { pin: half }), 'nosession', 'nicht prüfbar');
            const peer = (await P.initiate(w.b.dev, w.b.peer, w.bundleOf(w.a, 1), { pin: half, device: w.a.id })).peer, r = await P.send(peer, 'y', { pin: half });
            eq(r.peer.list.length, 2, 'behalten');
            w.b.peer = r.peer;
            eq((await w.recv(w.b, w.a, await w.send(w.a, w.b, 'noch lesbar'))).text, 'noch lesbar');
            const small = { gen: async () => ({ pub: w.a.pin.ik_dh, priv: null }), dh: null };
            let dev = await P.newDevice({ opkCount: 3 });
            dev = (await P.addOpks(dev, P.MAX_OPKS, { keys: small })).dev;
            eq([Object.keys(dev.opks).length, dev.opks[3], !!dev.opks[4], dev.pendingOpks.length, dev.pendingOpks[0].id], [P.MAX_OPKS, undefined, true, P.MAX_OPKS, 4], 'älteste fallen weg');
            for (const n of [-1, 1.5, P.MAX_OPKS + 1, undefined]) await rejects(() => P.addOpks(dev, n), 'format', 'Anzahl');
        });
        await t('private Schlüssel sind nicht auslesbar und stehen nicht im Zustand', async () => {
            const w = await pairUp();
            await w.initiate(w.a, w.b, 1);
            await w.recv(w.b, w.a, await w.send(w.a, w.b, 'x'));
            const d = w.b.dev, keys = [d.idDh.priv, d.idSig.priv, d.spk.priv, d.opks[2].priv, w.a.peer.list[0].dhs.priv, w.b.peer.list[0].dhs.priv];
            for (const k of keys) {
                eq(k.extractable, false);
                let out = null;
                try { out = await S().exportKey('pkcs8', k); } catch (e) { /* erwartet */ }
                eq(out, null, 'Export');
            }
            eq(d.opks[1], undefined, 'Einmal-Schlüssel nach Gebrauch gelöscht');
        });
        await t('Geräte nach Wiederherstellung: zufällige Pre-Key-Nummern, published räumt nur Gesendetes weg', async () => {
            const dev = await P.newDevice({ opkCount: 3, randomIds: true });
            const body = P.bundle(dev);
            ok(body.spk.id > 3 || body.opks[0].id > 3, 'zufällig');
            eq(body.opks.map(x => x.id), [0, 1, 2].map(i => body.opks[0].id + i));
            const more = await P.addOpks(dev, 2);
            eq(P.published(more.dev, body).pendingOpks.map(x => x.id), more.opks.map(x => x.id));
            eq([dev.pendingOpks.length, Object.keys(dev.opks).length], [3, 3], 'Eingabe unverändert');
            ok(!P.needsRotation(dev) && P.needsRotation(dev, Date.now() + 8 * 86400000), 'Wechsel nach 7 Tagen');
        });
        return { total, fails };
    }

    return { run, importPair, seededKeys, queueKeys };
}));
