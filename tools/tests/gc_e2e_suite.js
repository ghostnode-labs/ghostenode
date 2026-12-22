// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E6-3 – Prüfungen der Browser-Module gegen die App-Vektoren (tools/tests/fixtures/e2e/) und gegen die strengeren
// Empfangsregeln. Läuft unverändert in Node (gc_e2e_modules_test.js) und in einem Browser. Alle Schlüssel sind Testdaten.
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const m = node ? {
        C: require('../../assets/js/gc-e2ecore.js'), B: require('../../assets/js/gc-e2e-bridge.js'), R: require('../../assets/js/gc-roomcrypt.js'),
        A: require('../../assets/js/gc-albumcrypt.js'), I: require('../../assets/js/gc-imgstrip.js'), F: require('./gc_e2e_fake.js'),
    } : { C: root.GcE2ECore, B: root.GcE2EBridge, R: root.GcRoomCrypt, A: root.GcAlbumCrypt, I: root.GcImgStrip, F: root.GcE2EFake };
    const api = factory(m);
    if (node) module.exports = api; else root.GcE2ESuite = api;
}(typeof self !== 'undefined' ? self : this, function (mods) {
    'use strict';
    const { C, B, R, A, I, F } = mods;
    const S = () => globalThis.crypto.subtle;

    function ok(c, msg) { if (!c) throw new Error('Erwartung nicht erfüllt: ' + msg); }
    function eq(a, b, msg) {
        const x = JSON.stringify(a), y = JSON.stringify(b);
        if (x !== y) throw new Error((msg || 'ungleich') + ': ' + String(x).slice(0, 120) + ' != ' + String(y).slice(0, 120));
    }
    async function rejects(fn, msg, re) {
        try { await fn(); } catch (e) {
            ok(e && e.name === 'GcError', msg + ' (fremder Fehler ' + (e && e.name) + ': ' + (e && e.message) + ')');
            if (re) ok(re.test(e.message), msg + ' Text: ' + e.message);
            return e;
        }
        throw new Error('nicht abgelehnt: ' + msg);
    }
    const lone = s => /[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/.test(s);
    const queue = list => n => { const v = list.shift(); ok(v && v.length === n, 'Zufall ' + n); return v; };

    return async function run(vec, log) {
        let n = 0, fails = 0;
        const failed = [];
        async function t(name, fn) {
            n++;
            try { await fn(); log('ok   ' + name); }
            catch (e) { fails++; failed.push(name + ' – ' + (e && e.message)); log('FAIL ' + name + ' – ' + (e && e.message)); }
        }

        // Ed25519 ist in WebKit zufällig: dort Signaturen nur prüfen, nie Bytes vergleichen
        const probe = await F.device('x');
        const deterministic = C.b64(await C.sign(probe.key, C.utf8('a'))) === C.b64(await C.sign(probe.key, C.utf8('a')));

        const RK = vec.raumschluessel, RN = vec.raumnachricht, AK = vec.albumschluessel, AB = vec.albumbild, G = vec.mitglieder, SG = vec.signaturen, BB = vec.bildbereinigung;
        const PERSON = { a: 'usr_aaaaaaaa-1111-2222-3333-444444444444', c: 'usr_cccccccc-1111-2222-3333-444444444444', d: 'usr_dddddddd-1111-2222-3333-444444444444' };
        const vdev = {};
        for (const d of RN.devices) vdev[d.person] = await F.device(d.person, d.priv_pkcs8, d.pub);
        const devList = Object.fromEntries(RN.devices.map(d => [d.person, [{ device: d.device, ik_sig: d.pub }]]));

        /** Brücke mit Attrappe; calls liefert die Antworten der „Webseite“ */
        function rig(dev, calls, net) {
            const fake = F.e2e(dev, net);
            const handler = async (a, d) => { ok(calls[a], 'unerwartete Aktion ' + a); return calls[a](d); };
            return { fake, bridge: B.create(fake, net && net.web ? net.web.net(dev.person) : { call: handler, bin: handler }) };
        }

        await t('Fähigkeiten: Ed25519, X25519, HKDF, HMAC, AES-GCM', async () => { ok(await C.supported(), 'supported'); });

        await t('Fähigkeiten: einzelner Aussetzer beim Erzeugen (WebKit) gilt nicht als „zu alt“', async () => {
            const sub = S(), real = sub.generateKey;
            let n = 0;
            sub.generateKey = function (...x) { if (n++ % 2 === 0) { const e = new Error('x'); e.name = 'OperationError'; throw e; } return real.apply(sub, x); };
            try { ok(await C.supported() && n === 6, 'Versuche ' + n); } finally { delete sub.generateKey; if (sub.generateKey !== real) sub.generateKey = real; }
        });
        await t('Fähigkeiten: fehlt Ed25519, gibt es eine klare Meldung statt eines Ersatzes', async () => {
            const sub = S(), real = sub.generateKey;
            const { bridge } = rig(vdev[PERSON.a], {});
            sub.generateKey = async () => { throw new Error('NotSupportedError'); };
            try { await rejects(() => new R.RoomCrypt(bridge).send(7, { text: 'x' }), 'ohne Ed25519', /zu alt/); } finally { delete sub.generateKey; if (sub.generateKey !== real) sub.generateKey = real; }
        });

        // ---------------------------------------------------------------- Raum
        await t('Raumschlüssel: Kette (alle Schritte)', async () => {
            let k = 0;
            for (const v of RK.vectors.filter(x => x.op === 'chain')) for (const s of v.steps) {
                const x = await R.messageKey(v.in.ck0, v.in.idx0, s.index);
                eq([C.hex(x.key), C.hex(x.iv)], [s.aes_key_hex, s.iv_hex], v.name + ' ' + s.index);
                k++;
            }
            ok(k >= 8, 'Schritte');
        });
        await t('Raumschlüssel: Wechselregeln wie die Vektoren', async () => {
            for (const v of RK.vectors.filter(x => x.op === 'rotation')) {
                const p = Object.assign({ done: true }, v.in.previous);
                eq(R.rotationDue(p, v.in.epoch, undefined, v.in.now_ms, v.in.force), v.new_session, v.name);
            }
        });
        await t('Raumschlüssel: rkey-Steuernachricht feldgenau und bytegleich (fester Zufall)', async () => {
            const v = RK.vectors.find(x => x.name === 'neue-sitzung'), s = v.session, p = v.payload;
            const me = v.in.from, others = v.in.members.filter(x => x !== me);
            const devices = v.in.members.map(x => ({ vrc_id: x, devices: [{ device: 'x', ik_sig: 'y' }] }));
            const { fake, bridge } = rig(Object.assign({}, vdev[me]), { enc_members: () => ({ epoch: v.in.epoch, members: devices }) });
            const ids = [p.id, p.id].map(C.unhex);
            const rc = new R.RoomCrypt(bridge, {
                now: () => p.at, random: queue([C.unhex(s.sid), C.unb64(s.ck0), ...ids]),
                newSigningKey: async () => ({ privateKey: await F.importSign(s.sig_priv_pkcs8), publicKey: C.unb64(s.sig_pub) }),
            });
            await rc.ensure(v.in.room);
            eq(fake.sent.map(x => x.to), others, 'Empfänger');
            eq(JSON.stringify(fake.sent[0].payload), JSON.stringify(p), 'Nachricht');
        });
        await t('Raumschlüssel: ungültige Fälle abgelehnt', async () => {
            for (const v of RK.invalid) {
                if (v.op === 'chain') await rejects(() => R.messageKey(v.ck0, v.idx0, v.index), v.name);
                else {
                    ok(!R.validKey(v.payload), v.name);
                    const { fake, bridge } = rig(vdev[PERSON.a], {});
                    eq(await new R.RoomCrypt(bridge).onKey(PERSON.c, v.payload), false, v.name);
                    eq(fake.json.size, 0, v.name + ' gespeichert');
                }
            }
        });

        await t('Raumnachricht: Senden bytegleich zur App (alle Nachrichten-Vektoren)', async () => {
            let exact = 0;
            for (const v of RN.vectors.filter(x => x.op === 'message' && x.name !== 'halbes-zeichen-aeltere-app')) {
                const i = v.in, st = v.steps, s = i.session, me = i.author, dev = vdev[me];
                let ck = C.unb64(s.ck0);
                for (let k = 0; k < s.index; k++) ck = await C.hmac(ck, new Uint8Array([2]));
                let sent;
                const members = Object.keys(devList).sort().map(x => ({ vrc_id: x, devices: devList[x] }));
                const lh = await R.listHash(members);
                const { fake, bridge } = rig(dev, { enc_members: () => ({ epoch: 'e', members }), enc_send: d => { sent = d; return { id: 1 }; } });
                // Geräte-Signatur aus dem Vektor einsetzen (WebKit signiert zufällig); echtes Signieren prüfen die übrigen Tests
                fake.sign = async bytes => { eq(C.text(bytes), st.device_signature_payload, v.name + ' Signaturtext'); return C.unb64(st.device_signature); };
                fake.json.set('rcsend:' + RN.room, JSON.stringify({ sid: s.sid, ck: C.b64(ck), idx: s.index, count: 0, created: i.at, epoch: 'e', lh, sigPub: s.sig_pub, done: true }));
                fake.keys.set('rcsend:' + RN.room, await F.importSign(s.sig_priv_pkcs8));
                const mid = JSON.parse(st.plaintext_json).mid;
                await new R.RoomCrypt(bridge, { now: () => i.at, random: queue([C.unhex(mid)]) }).send(RN.room, i.send);
                eq(sent.env.c, v.row.env.c, v.name + ' Chiffretext');
                eq([sent.env.v, sent.env.s, sent.env.i, sent.mid], [1, s.sid, s.index, mid], v.name);
                if (deterministic) eq(sent.env.sig, v.row.env.sig, v.name + ' Sitzungssignatur');
                else ok(await C.verify(s.sig_pub, C.concat(C.utf8(st.aad), C.unb64(sent.env.c)), sent.env.sig), v.name + ' Sitzungssignatur');
                exact++;
            }
            ok(exact >= 8, 'Anzahl ' + exact);
        });
        const roomState = (v, ck0, idx0, sigPub) => ({ v: 1, peers: { [v.row.author + '|' + v.row.env.s]: { ck0, idx0, sigPub } }, seen: {} });
        await t('Raumnachricht: alle App-Zeilen öffnen und sind bestätigt', async () => {
            const { bridge } = rig(vdev[PERSON.a], {});
            const rc = new R.RoomCrypt(bridge);
            for (const v of RN.vectors.filter(x => x.op === 'message')) {
                const s = v.in.session;
                const o = await rc.openRow(RN.room, v.row, devList, roomState(v, s.ck0, 0, s.sig_pub));
                eq([o.status, o.confirmed, o.label], ['ok', true, ''], v.name);
                const want = JSON.parse(v.steps.plaintext_json).text;
                if (v.name === 'halbes-zeichen-aeltere-app') ok(!lone(o.text) && o.truncated && o.text === want.slice(0, -1), v.name + ' ohne halbes Zeichen');
                else eq(o.text, want, v.name);
            }
            const h = RK.vectors.find(x => x.op === 'message_index');
            const o = await rc.openRow(h.in.room, h.row, devList, roomState(h, h.in.ck0, h.in.idx0, h.in.sig_pub));
            eq([o.status, o.text], ['ok', 'TEST 99'], 'Index 99');
        });
        await t('Raumnachricht: Meldetext und Signatur wie die App', async () => {
            const v = RN.vectors.find(x => x.op === 'report');
            eq(await R.reportPayload(RN.room, v.in.mid, v.body.ts, v.body.text), v.steps.device_signature_payload, 'Text');
            ok(await C.verify(v.in.author_pub, C.utf8(v.steps.device_signature_payload), v.body.rsig), 'Signatur');
        });
        const invalidMap = { abgelehnt: 'broken', fehlt: 'pending', 'nicht bestätigt': 'unconfirmed' };
        await t('Raumnachricht: alle ungültigen Vektoren (abgelehnt / fehlt / nicht bestätigt)', async () => {
            const { fake, bridge } = rig(vdev[PERSON.a], {});
            const rc = new R.RoomCrypt(bridge), pinned = fake.pinnedKey;
            const sid = RN.vectors[0].in.session.sid;
            for (const v of RN.invalid) {
                // „Gerät unbekannt“: weder gelistet noch gepinnt
                fake.pinnedKey = v.devices && !(v.devices[v.row.author] || []).some(x => x.device === v.row.device) ? async () => '' : pinned;
                const state = { v: 1, peers: { [v.row.author + '|' + sid]: { ck0: v.ck0, idx0: v.idx0, sigPub: v.sig_pub } }, seen: {} };
                const o = await rc.openRow(v.room, v.row, v.devices || devList, state);
                eq(o.status, invalidMap[v.expect], v.name);
                eq(o.confirmed, false, v.name);
                if (o.status !== 'unconfirmed') ok(o.text === undefined, v.name + ' ohne Text');
                else eq(o.label, 'nicht bestätigt', v.name);
            }
        });

        /** eine Zeile selbst bauen (wie ein abweichender Absender) */
        async function craft(extra, opts) {
            const o = opts || {}, s = RN.vectors[0].in.session, author = PERSON.a, dev = vdev[author];
            const i = o.i || 0, mid = o.mid || '00000000000000' + (10 + i), aad = R.aadOf(RN.room, s.sid, i);
            const msg = Object.assign({ t: 'msg', mid, at: 1767225601000, text: 'TEST', dev: dev.id }, extra);
            if (msg.rs === undefined) msg.rs = C.b64(await C.sign(dev.key, C.utf8(await R.reportPayload(RN.room, mid, msg.at, msg.text))));
            const k = await R.messageKey(s.ck0, 0, i);
            const ct = await C.seal(k.key, k.iv, aad, C.utf8(o.raw !== undefined ? o.raw : JSON.stringify(msg)));
            const sig = C.b64(await C.sign(await F.importSign(s.sig_priv_pkcs8), C.concat(C.utf8(aad), ct)));
            return { id: o.id || i + 1, author, device: dev.id, mid, created: 1767225601, env: { v: 1, s: s.sid, i, c: C.b64(ct), sig } };
        }
        const openCrafted = async (rows, fakeChange) => {
            const s = RN.vectors[0].in.session;
            const { fake, bridge } = rig(vdev[PERSON.c], {});
            if (fakeChange) fakeChange(fake);
            const rc = new R.RoomCrypt(bridge);
            fake.json.set('rc_read:' + RN.room, JSON.stringify({ v: 1, peers: { [PERSON.a + '|' + s.sid]: { ck0: s.ck0, idx0: 0, sigPub: s.sig_pub } }, seen: {} }));
            return { rc, fake, out: await rc.openRows(RN.room, rows, devList) };
        };

        await t('Streng: doppelte (Sitzung, Index) wird verworfen, auch nach Neuladen', async () => {
            const row = await craft({}), copy = Object.assign({}, row, { id: 9 });
            const x = await openCrafted([copy, row]);
            eq(x.out.map(o => [o.id, o.status]), [[1, 'ok'], [9, 'duplicate']], 'ältere zählt');
            ok(x.out[1].text === undefined, 'ohne Text');
            eq(R.RoomCrypt.fold(x.out).length, 1, 'fold');
            eq((await x.rc.openRows(RN.room, [copy], devList))[0].status, 'duplicate', 'später');
            eq((await x.rc.openRows(RN.room, [row], devList))[0].status, 'ok', 'Original bleibt');
        });
        await t('Streng: zweite verschiedene Nachricht am selben Index wird verworfen', async () => {
            const a = await craft({ text: 'eins' }), b = await craft({ text: 'zwei' }, { id: 2, mid: '00000000000000ff' });
            eq((await openCrafted([a, b])).out.map(o => o.status), ['ok', 'duplicate'], 'Index');
        });
        await t('Streng: zu lange Felder werden beim Empfang gekürzt, nie mitten im Emoji', async () => {
            const long = 'T'.repeat(3998) + '👨‍👩‍👧' + 'x'.repeat(50);
            const o = (await openCrafted([await craft({ text: long, ref: 'r'.repeat(99), reply: 'p'.repeat(99), emoji: '🔥🔥🔥🔥🔥' })])).out[0];
            eq([o.status, o.truncated, o.text], ['unconfirmed', true, 'T'.repeat(3998)], 'Text (so nicht meldbar, also nicht bestätigt)');
            eq([o.ref.length, o.reply.length, o.emoji], [16, 16, '🔥🔥🔥🔥'], 'Felder');
            eq([C.cut('ab🦊', 3), C.cut('ab🦊', 4), C.cut('a👨‍👩‍👧', 5), C.cut('🇩🇪🇩🇪', 6), C.cut('abc', 2)], ['ab', 'ab🦊', 'a', '🇩🇪', 'ab'], 'cut');
        });
        await t('Streng: fehlende/falsche Geräte-Signatur oder fremdes Gerät → „nicht bestätigt“ mit Text', async () => {
            const cases = [craft({ rs: '' }), craft({ rs: 5 }), craft({ rs: C.b64(new Uint8Array(64)) }), craft({ dev: 'ffffffffffffffff' })];
            for (const c of await Promise.all(cases)) {
                const o = (await openCrafted([c])).out[0];
                eq([o.status, o.confirmed, o.label, o.text], ['unconfirmed', false, 'nicht bestätigt', 'TEST'], 'rs');
            }
            const row = await craft({});
            eq((await openCrafted([row], f => { f.pinnedKey = async () => vdev[PERSON.c].pub; })).out[0].status, 'unconfirmed', 'Pin weicht ab');
            eq((await openCrafted([row], f => { f.pinnedKey = async () => vdev[PERSON.a].pub; })).out[0].status, 'ok', 'Pin passt');
        });
        await t('Streng: ohne Sitzungssignatur oder mit falschem Aufbau → abgelehnt', async () => {
            const row = await craft({});
            for (const env of [Object.assign({}, row.env, { sig: undefined }), Object.assign({}, row.env, { v: 2 }), Object.assign({}, row.env, { i: '0' }), Object.assign({}, row.env, { i: -1 }), Object.assign({}, row.env, { i: 2001 }), Object.assign({}, row.env, { c: 'A'.repeat(100000) }), null]) {
                eq((await openCrafted([Object.assign({}, row, { env })])).out[0].status, 'broken', 'env');
            }
            eq((await openCrafted([await craft({ text: { toString: 'x' }, rs: '' })])).out[0].status, 'broken', 'Text kein String');
        });
        await t('Kein Klartext in Fehlertexten (kaputtes JSON im Chiffretext)', async () => {
            const o = (await openCrafted([await craft({}, { raw: 'GEHEIMNIS nicht json' })])).out[0];
            eq(o.status, 'broken', 'broken');
            ok(!JSON.stringify(o).includes('GEHEIM'), 'kein Klartext');
        });
        await t('Streng: unbestätigte Bearbeitung macht die Nachricht „nicht bestätigt“, fremde Bearbeitung wirkt nicht', async () => {
            const base = await craft({ text: 'alt' });
            const edit = await craft({ t: 'edit', text: 'neu', ref: base.mid, rs: '' }, { i: 1 });
            const react = await craft({ t: 'react', text: '', ref: base.mid, emoji: '🔥', rs: '' }, { i: 2 });
            const f = R.RoomCrypt.fold((await openCrafted([base, edit, react])).out)[0];
            eq([f.text, f.status, f.confirmed, f.label], ['neu', 'unconfirmed', false, 'nicht bestätigt'], 'Bearbeitung');
            eq([Object.keys(f.reacts), Object.keys(f.unconfirmedReacts)], [[], ['🔥']], 'Reaktion getrennt');
            const other = R.RoomCrypt.fold([{ t: 'msg', mid: 'm', author: 'a', text: 'alt', confirmed: true }, { t: 'edit', ref: 'm', author: 'b', text: 'x', confirmed: true }, { t: 'msg', mid: 'm', author: 'b', text: 'kapern', confirmed: true }, { t: 'edit', ref: 'm', author: 'a', text: 'neu', confirmed: true }]);
            eq(other.map(m => m.text), ['neu', 'kapern'], 'erste mid zählt');
        });

        // ---------------------------------------------------------------- Raum: ganzer Ablauf
        async function world() {
            const web = F.server(), net = new Set();
            const people = {};
            for (const [k, p] of Object.entries(PERSON)) {
                const dev = await F.device(p);
                web.devices[p] = [dev];
                const fake = F.e2e(dev, net);
                const bridge = B.create(fake, web.net(p));
                const room = new R.RoomCrypt(bridge), album = new A.AlbumCrypt(bridge);
                room.attach(); album.attach();
                people[k] = { id: p, dev, fake, bridge, room, album };
            }
            web.rooms[7] = Object.values(PERSON);
            web.albums[5] = { owner: PERSON.a, members: Object.values(PERSON) };
            return Object.assign({ web, net }, people);
        }
        const texts = h => h.items.map(m => m.status === 'ok' ? m.text : m.status);

        await t('Raum: schreiben, entfernen, Entfernte lesen nichts Neues', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'eins' });
            await w.c.room.send(7, { text: 'zwei' });
            eq(texts(await w.d.room.history(7)), ['eins', 'zwei'], 'd liest');
            eq(texts(await w.a.room.history(7)), ['eins', 'zwei'], 'a liest');
            const before = w.a.fake.sent.length;
            w.web.rooms[7] = [PERSON.a, PERSON.c];
            await w.a.room.send(7, { text: 'drei' });
            ok(w.a.fake.sent.slice(before).every(x => x.to === PERSON.c), 'keine Schlüssel an Entfernte');
            eq(texts(await w.c.room.history(7)), ['eins', 'zwei', 'drei'], 'c liest');
            w.web.rooms[7] = [PERSON.a, PERSON.c, PERSON.d];   // Server zeigt ihr den Verlauf wieder: die neue Kette hat sie nie bekommen
            eq(texts(await w.d.room.history(7)), ['eins', 'zwei', 'pending'], 'd');
        });
        await t('Raum: Wechsel nach 100 Nachrichten; Stand gespeichert, bevor gesendet wird', async () => {
            const w = await world();
            let sid = '', switches = 0;
            for (let i = 0; i < 101; i++) {
                await w.a.room.send(7, { text: 'n' + i });
                const s = w.web.msgs[i].env.s;
                if (s !== sid) { sid = s; switches++; }
            }
            eq([switches, w.web.msgs[99].env.i, w.web.msgs[100].env.i], [2, 99, 0], 'Wechsel');
            const real = w.web.net;
            const br = B.create(w.a.fake, { call: async (x, d) => { if (x === 'enc_send') throw new Error('Netz weg'); return real(PERSON.a).call(x, d); } });
            const before = JSON.parse(w.a.fake.json.get('rcsend:7'));
            let failed = false;
            try { await new R.RoomCrypt(br).send(7, { text: 'weg' }); } catch (e) { failed = true; }
            const after = JSON.parse(w.a.fake.json.get('rcsend:7'));
            ok(failed && after.idx === before.idx + 1 && after.ck !== before.ck, 'Index verbraucht');
        });
        await t('Raum: gleichzeitiges Senden nie zweimal derselbe (Sitzung, Index)', async () => {
            const w = await world();
            await Promise.all(Array.from({ length: 30 }, (_, i) => w.a.room.send(7, { text: 'p' + i })));
            eq(new Set(w.web.msgs.map(m => m.env.s + '|' + m.env.i)).size, 30, 'eindeutig');
            eq((await w.c.room.history(7)).items.filter(m => m.status === 'ok').length, 30, 'alle lesbar');
        });
        await t('Raum: neue Kette bei anderer Mitgliederliste trotz gleicher Epoche und nach abgebrochener Verteilung', async () => {
            const base = { mine: null };
            eq(R.rotationDue({ done: true, epoch: 'e', lh: 'x', count: 1, created: 5 }, 'e', 'y', 6, false), true, 'Liste');
            eq(R.rotationDue({ done: false, epoch: 'e', lh: 'x', count: 1, created: 5 }, 'e', 'x', 6, false), true, 'abgebrochen');
            eq(R.rotationDue({ done: true, epoch: 'e', lh: 'x', count: 1, created: 5 }, 'e', 'x', 6, false), false, 'bleibt');
            eq(R.rotationDue(base.mine, 'e', 'x', 6, false), true, 'keine');
        });
        await t('Raum: geänderte Epoche beim Senden → ein neuer Versuch mit neuer Kette; Melden; Sperren', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'vorher' });
            const real = w.web.net(PERSON.a);
            let once = true;
            const br = B.create(w.a.fake, { call: async (x, d) => { if (x === 'enc_send' && once) { once = false; w.web.rooms[7] = [PERSON.a, PERSON.c]; } return real.call(x, d); } });
            await new R.RoomCrypt(br).send(7, { text: 'nachher 🦊' });
            ok(w.web.msgs[1].env.s !== w.web.msgs[0].env.s, 'neue Kette');
            const h = await w.c.room.history(7);
            eq(texts(h), ['vorher', 'nachher 🦊'], 'lesbar');
            ok((await w.c.room.report(7, h.items[1].id, 'Grund')).verified, 'gemeldet');
            w.c.room.clear();
            await rejects(() => w.c.room.report(7, h.items[1].id, 'Grund'), 'nach clear');
            w.c.fake.locked = true;
            await rejects(() => w.c.room.history(7), 'gesperrt', /gesperrt/);
            await rejects(() => w.c.room.send(7, { text: 'x' }), 'gesperrt senden');
        });

        // ---------------------------------------------------------------- Mitglieder, Signaturen, Bilder
        await t('Mitgliederlisten: Epochen und Prüfsummen wie die App', async () => {
            for (const v of G.vectors) {
                const ids = [...v.in.members].sort();
                eq(ids, v.in.members, v.name + ' Reihenfolge');
                if (v.op === 'room_epoch') { eq((await C.sha256hex('nexus-room-epoch|' + v.in.room + '|' + ids.join(','))).slice(0, 32), v.epoch, v.name); continue; }
                eq(await A.epochOf(v.in.album, v.in.gen, ids), v.epoch, v.name);
                const r = await A.checkMembers(v.in.album, { gen: v.in.gen, epoch: v.epoch, members: ids.map(x => ({ vrc_id: x })) }, v.in.max_gen_known);
                eq(r.lh, v.list_hash, v.name);
            }
        });
        await t('Mitgliederlisten: ungültige abgelehnt', async () => {
            for (const v of G.invalid) await rejects(() => A.checkMembers(v.album, v.info, v.max_gen_known), v.name);
        });
        await t('Sortierung: Zeichencode wie die App; PHP-sort() weicht bei Zahlen-Kennungen ab → abgelehnt', async () => {
            // php -r 'sort($a)' ergibt für diese zwei Kennungen [9999999999, 1e00000010] (Zahlenvergleich), die App erwartet es umgekehrt
            const app = ['1e00000010', '9999999999'], php = ['9999999999', '1e00000010'];
            eq([...php].sort(), app, 'JS');
            for (const [ids, good] of [[app, true], [php, false]]) {
                const info = { gen: 1, epoch: await A.epochOf(5, 1, ids), members: ids.map(x => ({ vrc_id: x })) };
                if (good) await A.checkMembers(5, info, 0); else await rejects(() => A.checkMembers(5, info, 0), 'PHP-Reihenfolge');
            }
        });
        await t('Signaturen: prüfen, signieren, Gerätekennung; ungültige abgelehnt', async () => {
            const { fake, bridge } = rig(vdev[PERSON.a], {});
            for (const v of SG.vectors) {
                if (v.op === 'device_id') { fake.pinnedKey = async () => v.in.pub; eq(await bridge.trustedKey('x', v.device, v.in.pub), v.in.pub, v.name); eq(await bridge.trustedKey('x', '0'.repeat(16), v.in.pub), '', 'falsche Kennung'); continue; }
                ok(await C.verify(v.in.pub, C.utf8(v.in.payload), v.signature), v.name);
                const sig = C.b64(await C.sign(await F.importSign(v.in.priv_pkcs8), C.utf8(v.in.payload)));
                if (deterministic) eq(sig, v.signature, v.name); else ok(await C.verify(v.in.pub, C.utf8(v.in.payload), sig), v.name);
            }
            for (const v of SG.invalid) eq(await C.verify(v.pub, C.utf8(v.payload), v.signature), false, v.name);
        });

        await t('Bildbereinigung: Ausgabe bytegleich', async () => {
            for (const v of BB.vectors) {
                const r = I.stripImage(C.unb64(v.in.image));
                eq([C.b64(r.bytes), r.mime], [v.out, v.mime], v.name);
                eq(await C.sha256hex(r.bytes), v.out_sha256, v.name);
            }
        });
        await t('Bildbereinigung: ungültige abgelehnt', async () => {
            for (const v of BB.invalid) await rejects(() => I.stripImage(C.unb64(v.image)), v.name);
        });
        const le = n => new Uint8Array([n & 255, (n >>> 8) & 255, (n >>> 16) & 255, (n >>> 24) & 255]);
        const chunk = (t, d) => C.concat(C.utf8(t), le(d.length), d, new Uint8Array(d.length & 1));
        const riff = (...c) => { const b = C.concat(C.utf8('WEBP'), ...c); return C.concat(C.utf8('RIFF'), le(b.length), b); };
        const anmf = (...c) => chunk('ANMF', C.concat(new Uint8Array(16), ...c));
        const has = (b, s) => Array.from(b, x => String.fromCharCode(x)).join('').includes(s);
        await t('Streng: animiertes WebP – Metadaten auch in Unterblöcken und hinter der RIFF-Länge weg', async () => {
            const img = chunk('VP8L', new Uint8Array([0x2f, 1, 2, 3, 4]));
            const dirty = C.concat(riff(chunk('VP8X', new Uint8Array([0x3e, 0, 0, 0, 1, 0, 0, 1, 0, 0])), chunk('ANIM', new Uint8Array(6)),
                anmf(chunk('EXIF', C.utf8('GEHEIM-1')), img, chunk('XMP ', C.utf8('GEHEIM-2')), chunk('ZZZZ', C.utf8('GEHEIM-3'))),
                chunk('EXIF', C.utf8('GEHEIM-4'))), C.utf8('GEHEIM-5'), chunk('VP8L', C.utf8('GEHEIM-6')));
            const r = I.stripImage(dirty);
            ok(!has(r.bytes, 'GEHEIM') && has(r.bytes, 'ANMF') && has(r.bytes, 'VP8L'), 'weg');
            eq(C.hex(I.stripImage(r.bytes).bytes), C.hex(r.bytes), 'stabil');
            eq(r.bytes[20], 0x3e & ~0x2c, 'Kennzeichen');
        });
        await t('Grenzen: präparierte Dateien werden abgelehnt', async () => {
            const img = chunk('VP8L', new Uint8Array([1]));
            await rejects(() => I.stripImage(riff(anmf(chunk('EXIF', C.utf8('x'))))), 'Bild ohne Inhalt');
            await rejects(() => I.stripImage(riff(chunk('ANMF', new Uint8Array(4)))), 'ANMF zu kurz');
            await rejects(() => I.stripImage(riff(anmf(C.concat(C.utf8('VP8L'), le(9999), new Uint8Array(4))))), 'Unterblock zu lang');
            await rejects(() => I.stripImage(riff(anmf(anmf(img)))), 'verschachtelt');
            await rejects(() => I.stripImage(riff(chunk('VP8X', new Uint8Array(10)))), 'nur Kopf');
            const many = new Uint8Array(8 * (I.MAX_BLOCKS + 2));
            for (let i = 0; i < I.MAX_BLOCKS + 2; i++) many.set(C.utf8('ZZZZ'), i * 8);
            await rejects(() => I.stripImage(riff(many, img)), 'zu viele Blöcke');
            const png = C.unb64(BB.vectors[0].out);
            const empty = C.concat(new Uint8Array(4), C.utf8('tEXt'), new Uint8Array(4));
            const flood = new Uint8Array(12 * (I.MAX_BLOCKS + 2));
            for (let i = 0; i < I.MAX_BLOCKS + 2; i++) flood.set(empty, i * 12);
            await rejects(() => I.stripImage(C.concat(png.subarray(0, 33), flood, png.subarray(33))), 'zu viele PNG-Blöcke');
            await rejects(() => I.stripImage(C.concat(png.subarray(0, 8), png.subarray(33))), 'PNG ohne IHDR');
            await rejects(() => I.stripImage(new Uint8Array([0xff, 0xd8, 0xff, 0xd9])), 'JPEG ohne Scan');
            const lots = 90000, keep = new Uint8Array(12 * lots), one = C.concat(new Uint8Array(4), C.utf8('IDAT'), new Uint8Array(4));
            for (let i = 0; i < lots; i++) keep.set(one, i * 12);
            const big = C.concat(png.subarray(0, 33), keep, png.subarray(33));
            ok(I.stripImage(big).bytes.length > keep.length, 'viele erlaubte Blöcke');
            await rejects(() => I.stripImage(new Uint8Array(I.MAX_INPUT + 1)), 'zu groß', /zu groß/);
            await rejects(() => I.stripImage('text'), 'kein Bild');
        });
        await t('Grenzen: 3000 zufällig verfälschte Bilder – nur eigene Fehler, keine Hänger', async () => {
            let seed = 7;
            const rnd = m => (seed = (seed * 48271) % 2147483647) % m;
            const bases = BB.vectors.map(v => C.unb64(v.in.image));
            const start = Date.now();
            for (let k = 0; k < 3000; k++) {
                let b = bases[k % bases.length].slice();
                for (let j = 1 + rnd(6); j > 0; j--) b[rnd(b.length)] = rnd(256);
                if (rnd(3) === 0) b = b.subarray(0, rnd(b.length));
                try { I.stripImage(b); } catch (e) { ok(e.name === 'GcError', 'Fehlerart ' + e.name + ' ' + e.message); }
            }
            ok(Date.now() - start < 20000, 'Zeit');
        });

        // ---------------------------------------------------------------- Album: Vektoren
        await t('Albumschlüssel: kid, akey feldgenau bei neuem Schlüssel und Wechsel, kein Wechsel ohne Änderung', async () => {
            const first = AK.vectors.find(x => x.name === 'neuer-schluessel'), second = AK.vectors.find(x => x.name === 'schluesselwechsel'), keep = AK.vectors.find(x => x.name === 'kein-wechsel');
            let info = first.in.info, p = first.payload;
            const { fake, bridge } = rig(vdev[first.in.from], { album_members: () => info });
            let rnd = [C.unb64(first.key), C.unhex(p.id), C.unhex(p.id)];
            const ac = new A.AlbumCrypt(bridge, { now: () => p.at, random: n => queue(rnd)(n) });
            eq(await A.kidOf(first.key), first.kid, 'kid');
            await ac.ensure(AK.album);
            eq(fake.sent.map(x => x.to), first.recipients, 'Empfänger');
            eq(JSON.stringify(fake.sent[0].payload), JSON.stringify(first.payload), 'akey');
            info = second.in.info; p = second.payload; fake.sent.length = 0;
            rnd = [C.unb64(second.key), C.unhex(p.id)];
            await ac.ensure(AK.album);
            eq(fake.sent.map(x => x.to), second.recipients, 'Empfänger 2');
            eq(JSON.stringify(fake.sent[0].payload), JSON.stringify(second.payload), 'akey 2');
            info = keep.in.info; fake.sent.length = 0; rnd = [];
            eq((await ac.ensure(AK.album)).kid, keep.kid, 'gleich');
            eq(fake.sent.length, 0, 'nichts verschickt');
            info = first.in.info;
            await rejects(() => ac.ensure(AK.album), 'ältere Generation', /ältere/);
        });
        await t('Albumschlüssel: akreq wird nur Mitgliedern und höchstens alle 10 Minuten beantwortet', async () => {
            const v = AK.vectors.find(x => x.op === 'akreq');
            let now = v.answer.at;
            const ids = [...v.in.members].sort();
            const info = { gen: 2, epoch: await A.epochOf(AK.album, 2, ids), members: ids.map(x => ({ vrc_id: x, devices: [] })) };
            const { fake, bridge } = rig(vdev[v.in.holder], { album_members: () => info });
            const ac = new A.AlbumCrypt(bridge, { now: () => now, random: queue([C.unhex(v.answer.id), C.unhex(v.answer.id)]) });
            const keys = Object.fromEntries(v.answer.keys.map(k => [k.kid, { k: k.k, from: v.in.holder, at: 1, mine: true }]));
            fake.json.set('al_' + AK.album, JSON.stringify({ v: 2, keys, maxGen: 2, mine: null, known: null }));
            eq(await ac.onRequest(v.in.asker, v.payload), 2, 'beantwortet');
            eq(JSON.stringify(fake.sent[0].payload), JSON.stringify(v.answer), 'Antwort');
            eq(await ac.onRequest(v.in.asker, v.payload), 0, 'gleich nochmal');
            eq(await ac.onRequest('usr_eeeeeeee-1111-2222-3333-444444444444', v.payload), 0, 'fremd');
            eq(await ac.onRequest(v.in.holder, Object.assign({}, v.payload, { kids: ['f'.repeat(16)] })), 0, 'eigenes Gerät, Schlüssel unbekannt');
        });
        await t('Albumschlüssel: ungültige Fälle werden nicht gespeichert', async () => {
            for (const v of AK.invalid) {
                const ids = [...v.members].sort();
                const info = { gen: 2, epoch: await A.epochOf(AK.album, 2, ids), members: ids.map(x => ({ vrc_id: x, devices: [] })) };
                const { fake, bridge } = rig(vdev[PERSON.a], { album_members: () => info });
                eq(await new A.AlbumCrypt(bridge).onKeys(v.from, v.payload), 0, v.name);
                ok(!(fake.json.get('al_' + AK.album) || '{"keys":{}}').includes('"k":"'), v.name + ' gespeichert');
            }
        });

        const plainOf = v => {
            if (v.in.clean !== undefined) return C.unb64(v.in.clean);
            const r = v.in.plain_recipe, data = new Uint8Array(r.data_length);
            for (let i = 0; i < data.length; i++) data[i] = (i * 31 + 7) & 0xff;
            return C.concat(C.unhex(r.head_hex), data, C.unhex(r.tail_hex));
        };
        const ids2 = [PERSON.a, PERSON.c];
        const albumInfo = async album => ({ gen: 1, epoch: await A.epochOf(album, 1, ids2), members: ids2.map(x => ({ vrc_id: x, devices: devList[x] })) });
        const stateWith = (kid, k) => JSON.stringify({ v: 2, keys: { [kid]: { k, from: PERSON.a, at: 1, mine: true } }, maxGen: 1, mine: null, known: null });
        /** Bild aus Vektor-Zeile öffnen */
        async function openPhoto(album, key, row, ct, info) {
            const { fake, bridge } = rig(vdev[PERSON.c], { album_members: () => info, album_photo: () => ({ item: row }), album_get: () => ct });
            fake.json.set('al_' + album, stateWith(row.kid, key));
            return new A.AlbumCrypt(bridge).image(album, row.id);
        }

        await t('Albumbild: Hochladen bytegleich (Bereinigung, Metadaten, bis 12 MB) und wieder öffnen', async () => {
            let count = 0;
            for (const v of AB.vectors.filter(x => x.op === 'photo')) {
                const i = v.in, st = v.steps, plain = plainOf(v), split = v.name === 'unterschrift-halbes-zeichen-aeltere-app';
                const ids = ids2, info = await albumInfo(i.album);
                let put;
                const { fake, bridge } = rig(vdev[i.author], { album_members: () => info, album_put: d => { put = d; return { id: v.row.id }; } });
                fake.sign = async bytes => { eq(C.text(bytes), st.device_signature_payload, v.name + ' Signaturtext'); return C.unb64(st.device_signature); };
                const lh = await A.listHash(ids);
                fake.json.set('al_' + i.album, JSON.stringify({ v: 2, keys: { [i.kid]: { k: i.key, from: i.author, at: 1, mine: true } }, maxGen: 1, mine: { kid: i.kid, gen: 1, lh, epoch: info.epoch, done: true }, known: null }));
                await new A.AlbumCrypt(bridge, { now: () => i.at, random: queue([C.unhex(i.pid)]) }).upload(i.album, i.image !== undefined ? C.unb64(i.image) : plain, i.caption);
                if (!split) {
                    eq(put.meta, v.row.meta, v.name + ' Metadaten');
                    eq([put.ct.length, await C.sha256hex(put.ct)], [st.ct_length, st.ct_sha256], v.name + ' Bild');
                    if (v.ct) eq(C.b64(put.ct), v.ct, v.name);
                }
                const out = await openPhoto(i.album, i.key, v.row, put.ct, info);
                eq([out.status, out.captionProtected, await C.sha256hex(out.bytes)], ['ok', false, st.plain_sha256], v.name);
                ok(!lone(out.caption) && out.caption.length <= 500, v.name + ' Unterschrift');
                if (split) {   // die App-Zeile (halbes Emoji) öffnet ebenfalls, ohne halbes Zeichen
                    const app = await openPhoto(i.album, i.key, v.row, put.ct, info);
                    ok(app.captionTruncated && !lone(app.caption), v.name);
                } else eq(out.caption, C.cut(i.caption, 500), v.name);
                if (out.caption) eq(out.captionLabel, 'nicht geschützt', v.name);
                count++;
            }
            ok(count >= 6, 'Anzahl ' + count);
        });
        await t('Albumbild: Melden-Vektor', async () => {
            const v = AB.vectors.find(x => x.op === 'report');
            eq(A.reportPayload(v.in.album, v.in.pid, v.body.ts, await C.sha256hex(C.unb64(v.body.plain))), v.steps.device_signature_payload, 'Text');
            ok(await C.verify(v.in.author_pub, C.utf8(v.steps.device_signature_payload), v.body.rsig), 'Signatur');
        });
        await t('Albumbild: alle ungültigen Vektoren (abgelehnt / nicht bestätigt)', async () => {
            for (const v of AB.invalid) {
                const info = await albumInfo(v.album);
                if (v.author_pub) info.members[0].devices = [{ device: v.row.device, ik_sig: v.author_pub }];
                const run = () => openPhoto(v.album, v.key, v.row, C.unb64(v.ct), info);
                if (v.expect === 'abgelehnt') await rejects(run, v.name);
                else { const o = await run(); eq([o.status, o.confirmed, o.label], ['unconfirmed', false, 'nicht bestätigt'], v.name); }
            }
        });

        // ---------------------------------------------------------------- Album: ganzer Ablauf
        await t('Album: hochladen, Liste, öffnen, melden, entfernen, Doppelte verwerfen, nachfragen', async () => {
            const w = await world();
            const png = C.unb64(BB.vectors[0].in.image);
            const up = await w.a.album.upload(5, png, 'Sommer 🦊');
            const list = await w.c.album.photos(5);
            eq(list.items.map(x => [x.status, x.caption, x.captionProtected, x.captionLabel]), [['ok', 'Sommer 🦊', false, 'nicht geschützt']], 'Liste');
            const img = await w.c.album.image(5, up.id);
            eq(C.b64(img.bytes), BB.vectors[0].out, 'bereinigtes Bild');
            ok((await w.c.album.report(5, up.id, 'Grund')).verified, 'gemeldet');
            await rejects(() => w.a.album.report(5, up.id, 'x'), 'eigenes Bild', /Eigene/);
            w.web.photos.push(Object.assign({}, w.web.photos[0], { id: 2 }));
            const dup = await w.c.album.photos(5);
            eq([dup.items.map(x => x.id), dup.discarded], [[1], 1], 'Doppelte');
            w.web.photos.pop();
            w.web.albums[5].members = [PERSON.a, PERSON.c];
            const before = w.a.fake.sent.length;
            await w.a.album.upload(5, png, 'ohne d');
            ok(w.a.fake.sent.slice(before).every(x => x.to === PERSON.c), 'kein Schlüssel an Entfernte');
            w.web.albums[5].members = [PERSON.a, PERSON.c, PERSON.d];
            const d1 = await w.d.album.photos(5, { noRequest: true });
            eq(d1.items.map(x => x.status), ['pending', 'ok'], 'Schlüssel fehlt');
            const d2 = await w.d.album.photos(5);
            eq(d2.asked, [PERSON.a], 'nachgefragt');
            await new Promise(r => setTimeout(r, 50));
            eq((await w.d.album.photos(5)).items.map(x => x.status), ['ok', 'ok'], 'nachgereicht');
        });
        await t('Album: Zeile mit anderer Bildnummer, getauschtes Bild und kleinere Generation werden abgelehnt', async () => {
            const w = await world();
            const png = C.unb64(BB.vectors[0].in.image);
            await w.a.album.upload(5, png, '');
            await w.a.album.upload(5, png, '');
            const real = w.web.net(PERSON.c);
            const swap = B.create(w.c.fake, { call: (x, d) => real.call(x, x === 'album_photo' ? Object.assign({}, d, { photo: 2 }) : d), bin: real.bin });
            await rejects(() => new A.AlbumCrypt(swap).image(5, 1), 'andere Zeile');
            w.web.photos[0].ct = w.web.photos[1].ct;
            await rejects(() => w.c.album.image(5, 1), 'getauscht');
            w.web.albums[5].gen = 0; w.web.albums[5].mhash = null;
            await w.c.album.photos(5);
            const s = JSON.parse(w.c.fake.json.get('al_5'));
            s.maxGen = 9;
            w.c.fake.json.set('al_5', JSON.stringify(s));
            await rejects(() => w.c.album.upload(5, png, ''), 'ältere Liste', /ältere/);
        });

        // ---------------------------------------------------------------- bösartige Webseite, bösartiges Mitglied
        const EVE = 'usr_eeeeeeee-1111-2222-3333-444444444444';
        await t('Signaturen: Punkte kleiner Ordnung und mehrdeutige Kodierung abgelehnt (wie libsodium beim Melden)', async () => {
            const one = '01' + '00'.repeat(31), zero = '00'.repeat(32), data = C.utf8('beliebig');
            eq(await C.verify(C.b64(C.unhex(one)), data, C.b64(C.unhex(one + zero))), false, 'Schlüssel = neutrales Element');
            // echter Schlüssel, R = neutrales Element, s = h·a (gültig nach reiner Gleichung)
            eq(await C.verify('C5tFAP93vU92r0v5CaK8SdsuLMCUkA3FmWw9oc+C+1E=', data, 'AQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAADuiarriFQhdWsfvQqebBvzYImPrlPbOhSbQt19JbkBCA=='), false, 'R = neutrales Element');
            let asked = 0;
            const sub = S(), real = sub.importKey;
            sub.importKey = function (...x) { asked++; return real.apply(sub, x); };
            try {
                eq(await C.verify(C.b64(C.unhex('98' + '11'.repeat(26) + '00'.repeat(4) + '80')), data, C.b64(C.random(64))), false, 'kleiner Schlüssel');
                eq(asked, 0, 'WebKit stürzt daran ab: nie übergeben');
            } finally { delete sub.importKey; if (sub.importKey !== real) sub.importKey = real; }
            for (const y of ['ec' + 'ff'.repeat(30) + 'ff', 'ed' + 'ff'.repeat(30) + '7f', 'ee' + 'ff'.repeat(30) + 'ff', '26e8958fc2b227b045c3f489f2ef98f0d5dfac05d3c63339b13802886d53fc85']) {
                eq(await C.verify(C.b64(C.unhex(y)), data, C.b64(C.unhex(one + zero))), false, y.slice(0, 4));
            }
        });
        await t('Webseite schickt dieselbe Zeile zweimal: Reaktion bleibt, Nachricht erscheint einmal', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'x' });
            await w.a.room.send(7, { t: 'react', ref: w.web.msgs[0].mid, emoji: '🔥' });
            w.web.msgs.push(Object.assign({}, w.web.msgs[0]), Object.assign({}, w.web.msgs[1]));
            const h = await w.c.room.history(7);
            eq([h.items.length, h.discarded, h.items[0].reacts['🔥']], [1, 2, [PERSON.a]], 'einmal');
            w.web.msgs = [Object.assign({}, w.web.msgs[0], { id: '1' })];
            eq((await w.c.room.history(7)).items[0].status, 'broken', 'Nummer als Text');
        });
        await t('Zeit weit neben der Zeile → „nicht bestätigt“ (Webseite nähme die Meldung nicht an)', async () => {
            const w = await world();
            for (const off of [-2, 0, 2]) await new R.RoomCrypt(w.a.bridge, { now: () => Date.now() + off * 86400000 }).send(7, { text: 'x' });
            eq((await w.c.room.history(7)).items.map(m => m.status), ['unconfirmed', 'ok', 'unconfirmed'], 'Raum');
            for (const off of [-2, 0]) await new A.AlbumCrypt(w.a.bridge, { now: () => Date.now() + off * 86400000 }).upload(5, C.unb64(BB.vectors[0].in.image), '');
            eq((await w.c.album.photos(5)).items.map(m => m.status), ['ok', 'unconfirmed'], 'Album');
        });
        await t('Melden nach Bearbeitung schickt den angezeigten Text', async () => {
            const w = await world();
            const a = await w.a.room.send(7, { text: 'harmlos' });
            await w.a.room.send(7, { t: 'edit', ref: a.mid, text: 'umgeschrieben' });
            const h = await w.c.room.history(7);
            eq(h.items[0].text, 'umgeschrieben', 'Anzeige');
            ok((await w.c.room.report(7, h.items[0].id, 'g')).verified, 'geprüft');
            eq(w.web.reports[0].text, 'umgeschrieben', 'Meldung');
        });
        await t('Neues Gerät ohne Pin: gefälschtes Bild bleibt „nicht bestätigt“; ohne pinnedKey ist nichts bestätigt', async () => {
            const w = await world();
            await w.a.album.upload(5, C.unb64(BB.vectors[0].in.image), 'echt');
            const st = JSON.parse(w.c.fake.json.get('al_5')), kid = Object.keys(st.keys)[0], k = st.keys[kid].k, pid = 'ab'.repeat(16), at = Date.now();
            const evil = await F.device(EVE), bytes = C.unb64(BB.vectors[0].out), sha = await C.sha256hex(bytes);
            w.web.devices[PERSON.a].push(evil);   // die Webseite schiebt Person a ein Gerät unter; ein Mitglied kennt den Schlüssel des Albums
            const meta = { v: 2, mime: 'image/png', size: bytes.length, at, cap: '', sha, dev: evil.id, rs: C.b64(await C.sign(evil.key, C.utf8(A.reportPayload(5, pid, at, sha)))) };
            w.web.photos.push({ id: 2, album: 5, pid, kid, author: PERSON.a, device: evil.id, meta: C.b64(await A.seal(k, 5, kid, pid, 'meta', C.utf8(JSON.stringify(meta)))), ct: await A.seal(k, 5, kid, pid, 'photo', bytes), created: Math.floor(at / 1000) });
            eq((await w.d.album.photos(5)).items.map(x => x.status), ['unconfirmed', 'ok'], 'gefälscht');
            // dasselbe Bild unter anderer kid (gleiche pid, gleiche Signatur, neue Unterschrift)
            w.web.photos[1] = Object.assign({}, w.web.photos[0], { id: 2, kid: 'f'.repeat(16) });
            await w.c.album.ensure(5);
            const s2 = JSON.parse(w.c.fake.json.get('al_5')), kid2 = s2.mine.kid, row = w.web.photos[0];
            const m2 = JSON.parse(C.text(await A.open(k, 5, kid, row.pid, 'meta', C.unb64(row.meta))));
            m2.cap = 'untergeschoben';
            Object.assign(w.web.photos[1], { kid: kid2, meta: C.b64(await A.seal(s2.keys[kid2].k, 5, kid2, row.pid, 'meta', C.utf8(JSON.stringify(m2)))) });
            const l = await w.d.album.photos(5);
            eq([l.items.map(x => x.caption), l.discarded], [['echt'], 1], 'gleiche pid');
            w.d.fake.pinnedKey = async () => null;
            eq((await w.d.album.photos(5)).items.map(x => x.status), ['unconfirmed'], 'ohne Pin');
        });
        await t('Wer nur beim Senden/Hochladen kurz in der Liste steht, wird gemeldet (Raum und Album)', async () => {
            const w = await world();
            w.web.devices[EVE] = [await F.device(EVE)];
            await w.a.room.history(7);
            await w.a.album.photos(5);
            w.web.rooms[7].push(EVE);
            w.web.albums[5].members.push(EVE);
            eq((await w.a.room.send(7, { text: 'x' })).newMembers, [EVE], 'Senden');
            eq((await w.a.album.upload(5, C.unb64(BB.vectors[0].in.image), '')).newMembers, [EVE], 'Hochladen');
            w.web.rooms[7].pop();
            w.web.albums[5].members.pop();
            eq([(await w.a.room.history(7)).newMembers, (await w.a.room.history(7)).newMembers], [[EVE], []], 'Verlauf, genau einmal');
            eq([(await w.a.album.photos(5)).newMembers, (await w.a.album.photos(5)).newMembers], [[EVE], []], 'Bilderliste, genau einmal');
        });
        await t('Neues oder entferntes Gerät eines Mitglieds → neue Kette', async () => {
            const w = await world();
            await w.a.room.send(7, { text: '1' });
            w.web.devices[PERSON.c].push(await F.device(PERSON.c));
            await w.a.room.send(7, { text: '2' });
            await w.a.room.send(7, { text: '3' });
            w.web.devices[PERSON.c].shift();
            await w.a.room.send(7, { text: '4' });
            const s = w.web.msgs.map(m => m.env.s);
            eq([s[0] !== s[1], s[1] === s[2], s[2] !== s[3]], [true, true, true], 'Ketten');
        });
        await t('Schlüsselflut: 510 fremde Ketten verdrängen keine fremden Schlüssel; akey bleibt klein genug für den Briefkasten', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'alt' });
            const x = C.b64(new Uint8Array(32).fill(7)), st = JSON.parse(w.d.fake.json.get('rc_read:7'));
            for (let i = 0; i < 499; i++) st.peers[PERSON.c + '|' + (4096 + i).toString(16).padStart(16, '0')] = { ck0: x, idx0: 0, sigPub: x, at: Date.now() + i };
            w.d.fake.json.set('rc_read:7', JSON.stringify(st));
            for (let i = 0; i < 11; i++) await w.d.room.onKey(PERSON.c, { room: 7, sid: i.toString(16).padStart(16, '0'), ck: x, sigPub: x });
            eq((await w.d.room.history(7)).items.map(m => m.status), ['ok'], 'alte Nachricht lesbar');
            ok(Object.keys(JSON.parse(w.d.fake.json.get('rc_read:7')).peers).length === 101, 'Grenze je Person');
            const keys = [];
            for (let i = 0; i < 400; i++) { const k = C.b64(C.random(32)); keys.push({ kid: await A.kidOf(k), k }); }
            eq(await w.a.album.onKeys(PERSON.c, { album: 5, keys }), 400, 'angenommen');
            const before = w.a.fake.sent.length, r = await w.a.album.ensure(5);
            const p = w.a.fake.sent[before].payload;
            ok(JSON.stringify(p).length < 20000 && p.keys.length === 200 && p.keys[0].kid === r.kid, 'Größe ' + JSON.stringify(p).length);
        });
        await t('akey für ein Album ohne Mitgliedschaft: endgültig verworfen; vorübergehender Fehler: nicht bestätigen', async () => {
            const { bridge } = rig(vdev[PERSON.a], { album_members: () => { throw new Error('Nur für Mitglieder dieses Albums.'); } });
            const p = { album: 9, keys: [{ kid: '0'.repeat(16), k: 'x' }] };
            eq(await new A.AlbumCrypt(bridge).onKeys(PERSON.c, p), 0, 'verworfen');
            const net = rig(vdev[PERSON.a], { album_members: () => { throw Object.assign(new C.GcError('Kein Netz.'), { retry: true }); } });
            await rejects(() => new A.AlbumCrypt(net.bridge).onKeys(PERSON.c, p), 'Netz');
        });
        await t('Absturz an jeder Stelle des Speicherns: nie zweimal derselbe (Sitzung, Index)', async () => {
            const w = await world(), put = w.a.fake.store.put, putKey = w.a.fake.store.putKey;
            let count = 0, at = 0, late = false;
            const wrap = f => async (...x) => { const hit = ++count === at; if (hit && !late) throw new Error('Absturz'); await f(...x); if (hit) throw new Error('Absturz'); };
            w.a.fake.store.put = wrap(put); w.a.fake.store.putKey = wrap(putKey);
            for (let k = 1; k <= 16; k++) {
                late = k % 2 === 0; at = (k + 1) >> 1; count = 0;
                try { await new R.RoomCrypt(w.a.bridge).send(7, { text: 'a' + k }, k > 8); } catch (e) { /* Absturz */ }
                at = 0;
                await new R.RoomCrypt(w.a.bridge).send(7, { text: 'b' + k });
            }
            const slots = w.web.msgs.map(m => m.env.s + '|' + m.env.i);
            ok(slots.length >= 16 && new Set(slots).size === slots.length, 'eindeutig');
            eq((await w.c.room.history(7)).items.filter(m => m.status !== 'ok').length, 0, 'alle lesbar');
        });
        await t('Vergessen während eines laufenden Sendens lässt nichts zurück', async () => {
            const w = await world();
            let forgotten = null;
            w.a.fake.fail = () => { forgotten = forgotten || w.a.room.forget(7); return false; };   // mitten in der Verteilung
            await w.a.room.send(7, { text: 'x' });
            await forgotten;
            eq([w.a.fake.json.size, w.a.fake.keys.size], [0, 0], 'Raum');
        });

        await t('Schlüssel: nichts Auslesbares gespeichert, eigene Sende-Kette getrennt benannt', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'x' });
            eq([...w.a.fake.keys.keys()], ['rcsend:7'], 'Schlüsselnamen');
            ok([...w.a.fake.keys.values()].every(k => k.extractable === false), 'nicht auslesbar');
            eq([...w.a.fake.json.keys()].sort(), ['rc_read:7', 'rcsend:7', 'rcsend:index'], 'Namen');
            await w.a.room.forget(7);
            eq([w.a.fake.json.size, w.a.fake.keys.size], [0, 0], 'vergessen');
        });

        // ---------------------------------------------------------------- Stand der App: Pins, Nachreichen, Melden, Drehung
        const png1 = () => C.unb64(BB.vectors[0].in.image);
        const net = () => Object.assign(new Error('Zu viele Anfragen – kurz warten.'), { retry: true });
        const got = (who, t, from) => who.fake.sent.slice(from || 0).filter(x => x.payload.t === t).map(x => x.to);

        await t('Pins: ehemalige Mitglieder und nicht mehr gelistete Geräte bleiben bestätigt, abgelehnte nie', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'x' });
            await w.a.album.upload(5, png1(), '');
            const state = async () => [(await w.c.room.history(7)).items[0].status, (await w.c.album.photos(5)).items[0].status];
            eq(await state(), ['ok', 'ok'], 'vorher');
            w.web.devices[PERSON.a] = [];
            eq(await state(), ['ok', 'ok'], 'abgemeldet');
            w.web.rooms[7] = [PERSON.c, PERSON.d];
            w.web.albums[5].members = [PERSON.c, PERSON.d];
            eq(await state(), ['ok', 'ok'], 'ausgetreten');
            const pin = w.c.fake.pinnedKey;
            w.c.fake.pinnedKey = async () => '';   // widerrufen / noch nicht entschieden
            eq(await state(), ['unconfirmed', 'unconfirmed'], 'widerrufen');
            w.web.devices[PERSON.a] = [w.a.dev];
            w.web.rooms[7] = Object.values(PERSON);
            w.web.albums[5].members = Object.values(PERSON);
            eq(await state(), ['unconfirmed', 'unconfirmed'], 'auch wenn der Server das Gerät führt');
            w.c.fake.pinnedKey = pin;
            eq(await state(), ['ok', 'ok'], 'Pin');
        });

        await t('Verteilen: Netzfehler/Anfragegrenze wird im Hintergrund nachgereicht, abgelehnt bleibt abgelehnt (Kanal und Album)', async () => {
            const w = await world();
            let off = true;
            w.a.fake.fail = to => (to === PERSON.d ? Object.assign(new Error('Entscheidung offen'), { code: 'TRUST' }) : off && net());
            const room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5 }), album = new A.AlbumCrypt(w.a.bridge, { pauseMs: 5 });
            const r = await room.send(7, { text: 'eins' }), u = await album.upload(5, png1(), '');
            eq([r.skipped, r.held, u.skipped, u.held], [[PERSON.d], [PERSON.d], [PERSON.d], [PERSON.d]], 'nur die abgelehnte Person');
            eq((await w.c.room.history(7)).items[0].status, 'pending', 'noch ohne Schlüssel');
            off = false;
            await Promise.all([room.flushing.get(7), album.flushing.get(5)]);
            eq([(await w.c.room.history(7)).items[0].status, (await w.c.album.photos(5, { noRequest: true })).items[0].status], ['ok', 'ok'], 'nachgereicht');
            eq([got(w.a, 'rkey'), got(w.a, 'akey')], [[PERSON.c], [PERSON.c]], 'nie an die abgelehnte');
        });
        await t('Verteilen: nach 3 Netzfehlern Schluss; wer währenddessen geht, bekommt nichts; nach dem Sperren ruht es', async () => {
            const w = await world();
            const many = Array.from({ length: 30 }, (_, i) => 'usr_' + String(i).padStart(8, '0') + '-1111-2222-3333-444444444444');
            for (const p of many) w.web.devices[p] = [await F.device(p)];
            w.web.rooms[7] = [PERSON.a].concat(many);
            w.web.albums[5].members = [PERSON.a].concat(many);
            for (const [kind, id, make, run, type] of [['Kanal', 7, () => new R.RoomCrypt(w.a.bridge, { pauseMs: 5 }), c => c.send(7, { text: 'x' }), 'rkey'],
                ['Album', 5, () => new A.AlbumCrypt(w.a.bridge, { pauseMs: 5 }), c => c.upload(5, png1(), ''), 'akey']]) {
                const list = () => (id === 7 ? w.web.rooms[7] : w.web.albums[5].members);
                const set = l => { if (id === 7) w.web.rooms[7] = l; else w.web.albums[5].members = l; };
                // Umstellen nur zwischen zwei Schüben: ein Schub, der die Liste schon geprüft hat, darf noch zu Ende senden (wer in diesem Augenblick
                // geht, war beim Prüfen noch Mitglied; das nächste Senden macht ohnehin eine neue Kette)
                const between = fn => w.a.bridge.lock((id === 7 ? 'rc-send:' : 'al-send:') + id, async () => { fn(); from = w.a.fake.sent.length; w.a.fake.fail = null; });
                const x = make();
                let tries = 0;
                w.a.fake.fail = () => { tries++; return net(); };
                await run(x);
                ok(tries > 0 && tries % 3 === 0 && tries < 30, kind + ' Abbruch ' + tries);   // auf langsamen Rechnern läuft schon der erste Schub im Hintergrund
                let from = w.a.fake.sent.length;
                w.a.fake.fail = null;
                await x.flushing.get(id);
                eq(new Set(got(w.a, type, from)).size, 30, kind + ' alle');
                // neue Kette, zunächst ohne Netz; dann geht jemand
                const y = make();
                set([PERSON.a].concat(many.slice(0, 29)));
                w.a.fake.fail = () => net();
                await run(y);
                await between(() => set([PERSON.a].concat(many.slice(0, 28))));
                await y.flushing.get(id);
                eq(got(w.a, type, from), [], kind + ' Liste geändert → nichts mehr');
                const z = make();
                set(list().concat(many[29]));
                w.a.fake.fail = () => net();
                await run(z);
                const run2 = z.flushing.get(id);   // clear() vergisst den Lauf, enden muss er trotzdem
                await between(() => z.clear());
                await run2;
                eq(got(w.a, type, from), [], kind + ' gesperrt');
            }
        });
        await t('Verteilen: neu aufgebautes Gerät bekommt den laufenden Kanal-Schlüssel noch einmal, Ausgetretene und Fremde nie', async () => {
            const w = await world();
            let now = Date.now();
            const room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5, now: () => now });
            room.attach();
            await room.send(7, { text: '1' });
            await w.c.fake.store.del('rc_read:7');
            eq((await w.c.room.history(7)).items[0].status, 'pending', 'Schlüssel weg');
            const from = w.a.fake.sent.length;
            w.a.fake.handlers.hello(PERSON.c);
            await new Promise(r => setTimeout(r, 1));
            await room.again(PERSON.c);
            await room.again('usr_eeeeeeee-1111-2222-3333-444444444444');
            await new Promise(r => setTimeout(r, 50));
            eq((await w.c.room.history(7)).items[0].status, 'ok', 'wieder lesbar');
            eq(got(w.a, 'rkey', from), [PERSON.c], 'genau einmal');
            now += 3600000;
            await room.again(PERSON.c);
            w.web.rooms[7] = [PERSON.a, PERSON.d];
            await room.flushing.get(7);
            eq(got(w.a, 'rkey', from), [PERSON.c], 'ausgetreten');
        });
        await t('Verteilen: eigenes neu aufgebautes Gerät bekommt den laufenden Kanal-Schlüssel', async () => {
            const w = await world();
            const room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5 });
            room.attach();
            await room.send(7, { text: '1' });
            const from = w.a.fake.sent.length;
            await w.a.fake.handlers.hello(PERSON.a);
            await room.again(PERSON.a);
            await room.flushing.get(7);
            eq(got(w.a, 'rkey', from), [PERSON.a], 'genau einmal an die eigenen Geräte');
        });
        await t('Album: neues oder abgemeldetes Gerät eines Mitglieds → neuer Schlüssel', async () => {
            const w = await world();
            const kid = async () => (await w.a.album.ensure(5)).kid;
            const one = await kid();
            eq(await kid(), one, 'bleibt');
            w.web.devices[PERSON.c].push(await F.device(PERSON.c));
            const two = await kid();
            w.web.devices[PERSON.c].pop();
            ok(two !== one && (await kid()) !== two, 'gewechselt');
        });

        await t('Melden Raum: ganzer signierter Text, ik_sig und Kategorie – auch nach Austritt und Abmeldung des Absenders', async () => {
            const w = await world();
            const long = 'L'.repeat(4000) + '🦊 mehr als die Anzeige';
            const row = await craft({ text: long });
            const s = RN.vectors[0].in.session;
            w.web.devices[PERSON.a] = [vdev[PERSON.a]];
            await w.c.room.onKey(PERSON.a, { room: 7, sid: s.sid, ck: s.ck0, sigPub: s.sig_pub });
            w.web.msgs.push(Object.assign({ room: 7 }, row));
            const h = await w.c.room.history(7);
            eq([h.items[0].status, h.items[0].text.length], ['unconfirmed', 4000], 'Anzeige gekürzt');
            w.web.devices[PERSON.a] = [];
            w.web.rooms[7] = [PERSON.c, PERSON.d];
            ok((await w.c.room.report(7, 1, 'Möglicherweise minderjährig', 'minor')).verified, 'bestätigt');
            const q = w.web.reports[0];
            eq([q.text, q.ik_sig, q.category, q.unverified], [long, vdev[PERSON.a].pub, 'minor', undefined], 'Felder');
            await w.c.room.report(7, 1, 'g', 'quatsch');
            ok(!('category' in w.web.reports[1]), 'nur bekannte Kategorie');
        });
        await t('Melden: ohne gültige Signatur ehrlich als „nicht bestätigt“, Album dann ohne Bild; alte Antwort der Webseite verständlich', async () => {
            for (const rs of ['', C.b64(new Uint8Array(64).fill(7))]) {
                const w = await world();
                const sign = w.a.fake.sign;
                w.a.fake.sign = async () => (rs ? C.unb64(rs) : new Uint8Array(64));
                await w.a.room.send(7, { text: 'böse' });
                await w.a.album.upload(5, png1(), '');
                w.a.fake.sign = sign;
                await w.c.room.history(7);
                const d = await w.c.room.report(7, 1, 'g'), e = await w.c.album.report(5, 1, 'g', 'minor');
                eq([d.verified, e.verified], [false, false], 'nicht bestätigt');
                ok(/nicht bestätigt/.test(d.msg) && /nicht bestätigt/.test(e.msg), 'Text');
                const [x, y] = w.web.reports;
                eq([x.unverified, x.text, y.unverified, y.plain, y.category], [1, 'böse', 1, undefined, 'minor'], 'Felder');
                // Webseite, die nur Geprüftes annimmt
                const real = w.web.net(PERSON.c);
                const old = B.create(w.c.fake, { call: async (a, b) => { if (a === 'enc_report' || a === 'album_report') throw new Error(a === 'enc_report' ? 'Signatur ungültig' : 'Bild fehlt.'); return real.call(a, b); }, bin: real.bin });
                const rc = new R.RoomCrypt(old);
                await rc.history(7);
                await rejects(() => rc.report(7, 1, 'g'), 'Raum', /Team des Servers/);
                await rejects(() => new A.AlbumCrypt(old).report(5, 1, 'g'), 'Album', /Leitung des Albums/);
            }
        });
        await t('Melden: untaugliche letzte Bearbeitung → letzte Fassung mit gültiger Signatur, angezeigter Text beim Grund', async () => {
            const w = await world();
            const a = await w.a.room.send(7, { text: 'harmlos' });
            w.a.fake.sign = async () => new Uint8Array(64);
            await w.a.room.send(7, { t: 'edit', ref: a.mid, text: 'böse' });
            await w.c.room.history(7);
            const d = await w.c.room.report(7, 1, 'Grund');
            ok(/letzte Fassung/.test(d.msg), d.msg);
            eq([w.web.reports[0].text, w.web.reports[0].id], ['harmlos', 1], 'gesendet');
            ok(/nicht bestätigt|Nicht bestätigt/.test(w.web.reports[0].reason) && w.web.reports[0].reason.includes('böse'), 'Grund');
        });
        await t('Melden: Anfrage wie in den App-Vektoren', async () => {
            for (const [V, id] of [[RN, 'room'], [AB, 'album']]) {
                const v = V.vectors.find(x => x.op === 'report');
                eq(await rig(vdev[v.in.author], {}).bridge.deviceKey(v.in.author, v.in.author_device, ''), v.body.ik_sig, id + ' ik_sig');
            }
        });

        // ---------------------------------------------------------------- Vertrag mit E5
        await t('Vertrag: fehlt eine Funktion oder das Kennzeichen der Geräte-Entscheidungen, geht nichts', async () => {
            const w = await world();
            for (const k of ['open', 'sendPayload', 'on', 'sign', 'pinnedKey', 'knownKey', 'learn', 'store']) {
                const part = Object.assign({}, w.a.fake);
                delete part[k];
                await rejects(async () => B.create(part, { call: async () => ({}) }), k, /nicht eingerichtet/);
            }
            for (const v of [undefined, null, '', NaN]) { w.a.fake.trust = v; await rejects(() => w.a.room.send(7, { text: 'x' }), 'trust', /nicht eingerichtet/); }
            eq(w.a.fake.sent.length, 0, 'nichts verteilt');
        });
        await t('Geräte-Entscheidung: angenommen → bekommt den nächsten Schlüssel, abgelehnt → liest nicht weiter mit (Kanal und Album)', async () => {
            const w = await world();
            const no = to => to === PERSON.c && Object.assign(new Error('offen'), { code: 'TRUST' });
            const post = async text => { await w.a.room.send(7, { text }); await w.a.album.upload(5, png1(), text); };
            const seen = async () => [(await w.c.room.history(7)).items, (await w.c.album.photos(5, { noRequest: true })).items.reverse()].map(l => l.map(m => m.status).join());
            w.a.fake.fail = no;
            await post('1');
            w.a.fake.fail = null; w.a.fake.trust++;   // angenommen
            await post('2');
            eq(await seen(), ['pending,ok', 'ok,ok'], 'angenommen');
            w.a.fake.fail = no; w.a.fake.trust++;   // abgelehnt
            await post('3');
            eq(await seen(), ['pending,ok,pending', 'ok,ok,pending'], 'abgelehnt');
            eq((await w.d.room.history(7)).items.map(m => m.status), ['ok', 'ok', 'ok'], 'die anderen lesen weiter');
        });
        await t('Geräte-Entscheidung während des Verteilens: der eben verteilte Schlüssel wird nicht benutzt', async () => {
            for (const forever of [false, true]) {
                const w = await world();
                let once = true;
                w.a.fake.fail = () => { if (forever || once) w.a.fake.trust++; once = false; return false; };
                if (forever) {
                    await rejects(() => w.a.room.send(7, { text: 'x' }), 'Kanal', /gerade geändert/);
                    await rejects(() => w.a.album.upload(5, png1(), ''), 'Album', /gerade geändert/);
                    eq([w.web.msgs.length, w.web.photos.length], [0, 0], 'nichts gesendet');
                    continue;
                }
                await w.a.room.send(7, { text: 'x' });
                eq(w.a.fake.sent[0].payload.sid !== w.web.msgs[0].env.s, true, 'Kanal');
                once = true;
                const from = w.a.fake.sent.length + 0;
                w.a.fake.trust++;
                await w.a.album.upload(5, png1(), '');
                ok(w.a.fake.sent[from].payload.keys[0].kid !== w.web.photos[0].kid, 'Album');
            }
        });
        await t('Neuladen: offene Vormerkungen und „hello“ werden danach nachgereicht, auch wenn dazwischen gesperrt war', async () => {
            const w = await world();
            w.a.fake.fail = to => to === PERSON.c && net();
            await w.a.room.send(7, { text: '1' });
            w.a.room.clear();   // Tab zu
            w.a.fake.fail = null;
            let room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5 });
            await room.resume();
            await room.flushing.get(7);
            eq((await w.c.room.history(7)).items[0].status, 'ok', 'Vormerkung');
            await w.c.fake.store.del('rc_read:7');
            room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5 });
            const real = room.resume;
            room.resume = async () => { throw new Error('Tab zu'); };
            room.attach();
            await w.a.fake.handlers.hello(PERSON.c);   // nur vorgemerkt
            w.a.fake.locked = true;
            await rejects(() => new R.RoomCrypt(w.a.bridge).resume(), 'gesperrt', /gesperrt/);
            await rejects(() => w.a.fake.handlers.hello(PERSON.c), 'gesperrt: nicht als erledigt gemeldet', /gesperrt/);
            w.a.fake.locked = false;
            room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5 });
            ok(real === room.resume, 'echt');
            const from = w.a.fake.sent.length;
            await room.resume();
            await room.flushing.get(7);
            eq((await w.c.room.history(7)).items[0].status, 'ok', 'hello');
            await room.resume();
            await room.again(PERSON.c);
            await room.flushing.get(7);
            eq(got(w.a, 'rkey', from), [PERSON.c], 'genau einmal');
        });
        await t('Sperren mitten im Verteilen: niemand gilt als erledigt; entsperrt im selben Tab geht es weiter', async () => {
            const w = await world();
            let n = 0;
            w.a.fake.fail = () => (n++ ? new C.GcError('Chat ist gesperrt.', 'locked') : net());
            const room = new R.RoomCrypt(w.a.bridge, { pauseMs: 5 }), album = new A.AlbumCrypt(w.a.bridge, { pauseMs: 5 });
            eq((await room.send(7, { text: '1' })).skipped, [], 'nicht als übersprungen gemeldet');
            await album.upload(5, png1(), '');
            room.clear(); album.clear();
            w.a.fake.fail = null;
            await room.resume();
            await room.flushing.get(7);
            await album.ensure(5);
            for (const p of [w.c, w.d]) eq([(await p.room.history(7)).items[0].status, (await p.album.photos(5, { noRequest: true })).items[0].status], ['ok', 'ok'], 'nachgereicht');
        });
        await t('Sperren während des Ladens: kein Klartext mehr an die Seite oder in den Zwischenspeicher', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'x' });
            await w.a.album.upload(5, png1(), '');
            const pin = w.c.fake.pinnedKey;
            w.c.fake.pinnedKey = async (...x) => { w.c.room.clear(); w.c.album.clear(); return pin(...x); };
            await rejects(() => w.c.room.history(7), 'Kanal', /gesperrt/);
            eq(w.c.room.cache.size, 0, 'Zwischenspeicher');
            await rejects(() => w.c.album.photos(5), 'Album', /gesperrt/);
        });
        await t('Neue Geräte: gemeldet, genau einmal – auch wenn die Webseite sie nur in der Chat-Geräteliste führt', async () => {
            const w = await world();
            const news = async () => { const h = await w.a.room.history(7), p = await w.a.album.photos(5); return [h.newDevices, p.newDevices, h.newMembers.length + p.newMembers.length]; };
            await news();
            const more = await F.device(PERSON.c), list = w.web.devices[PERSON.c];
            w.web.devices[PERSON.c] = list.concat(more);
            eq(await news(), [[PERSON.c], ['N usr_cc'], 0], 'gelistet');
            eq(await news(), [[], [], 0], 'einmal');
            w.web.devices[PERSON.c] = list;
            F.e2e(more, w.net);   // bekommt Privat-Chat, steht aber nicht in der Mitgliederliste
            eq([(await w.a.room.send(7, { text: 'x' })).newDevices, (await w.a.album.upload(5, png1(), '')).newDevices], [[PERSON.c], [PERSON.c]], 'beim Senden');
            eq(await news(), [[PERSON.c], ['N usr_cc'], 0], 'in der Anzeige');
            eq(await news(), [[], [], 0], 'wieder einmal');
        });
        await t('Absender ohne Kontakt: Geräteliste wird einmal nachgeschlagen, erst danach geprüft', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'x' });
            await w.a.album.upload(5, png1(), '');
            for (const what of [() => w.c.room.history(7), () => w.c.album.photos(5)]) {
                const fake = w.c.fake, pin = fake.pinnedKey;
                let known = false, asked = 0, broken = true;
                Object.assign(fake, { pinnedKey: async (...x) => (known ? pin(...x) : ''), knownKey: async (...x) => (known ? pin(...x) : ''), learn: async p => { eq(p, PERSON.a, 'Person'); asked++; if (broken) throw new Error('Netz'); known = true; } });
                const bridge = B.create(fake, w.web.net(PERSON.c));
                const run = async b => (what === undefined ? null : (String(what).includes('room') ? new R.RoomCrypt(b).history(7) : new A.AlbumCrypt(b).photos(5)));
                eq([(await run(bridge)).items[0].status, (await run(bridge)).items[0].status, asked], ['unconfirmed', 'unconfirmed', 1], 'Fehler: nicht sofort noch einmal');
                broken = false;
                eq([(await run(B.create(fake, w.web.net(PERSON.c)))).items[0].status, asked], ['ok', 2], 'nachgeschlagen');
                Object.assign(fake, { pinnedKey: pin, knownKey: pin });
            }
        });
        await t('Melden: Schlüssel eines abgelehnten und abgemeldeten Geräts liegt bei → nachprüfbar', async () => {
            const w = await world();
            await w.a.room.send(7, { text: 'böse' });
            await w.a.album.upload(5, png1(), '');
            w.c.fake.pinnedKey = async () => '';
            w.web.devices[PERSON.a] = [];
            eq((await w.c.room.history(7)).items[0].status, 'unconfirmed', 'Anzeige');
            eq([(await w.c.room.report(7, 1, 'g')).verified, (await w.c.album.report(5, 1, 'g')).verified], [true, true], 'bestätigt');
        });
        await t('Schlüssel für nie geöffnete Kanäle: je Person begrenzt, geöffnete und fremde bleiben', async () => {
            const w = await world(), x = C.b64(new Uint8Array(32).fill(7)), key = (room, sid) => ({ room, sid: (sid || '1').repeat(16), ck: x, sigPub: x });
            await w.a.room.history(7);
            await w.a.room.onKey(PERSON.c, key(7));
            await w.a.room.onKey(PERSON.d, key(100, '2'));
            for (let i = 0; i < 130; i++) await w.a.room.onKey(PERSON.c, key(100 + i));
            const has = n => JSON.parse(w.a.fake.json.get('rc_read:' + n) || '{"peers":{}}').peers;
            eq([...w.a.fake.json.keys()].filter(k => k.startsWith('rc_read:')).length, 102, 'Zahl');
            eq([Object.keys(has(7)), Object.keys(has(100)), Object.keys(has(129)), Object.keys(has(130)).length], [[PERSON.c + '|' + '1'.repeat(16)], [PERSON.d + '|' + '2'.repeat(16)], [], 1], 'Inhalt');
        });
        await t('Kurz nicht Mitglied: ein in dieser Zeit angekommener Schlüssel gilt nach der Rückkehr weiter', async () => {
            const w = await world();
            const inbox = [];
            w.d.fake.handlers.rkey = (from, p) => { inbox.push([from, p]); };
            await w.a.room.send(7, { text: '1' });
            w.web.rooms[7] = [PERSON.a, PERSON.c];
            for (const [from, p] of inbox) eq(await w.d.room.onKey(from, p), true, 'angenommen');
            w.web.rooms[7] = Object.values(PERSON);
            await w.a.room.send(7, { text: '2' });
            eq([w.web.msgs[0].env.s === w.web.msgs[1].env.s, (await w.d.room.history(7)).items.map(m => m.status)], [true, ['ok', 'ok']], 'lesbar');
        });
        await t('Angeheftete Nachrichten: geöffnet, neueste zuerst', async () => {
            const w = await world();
            for (const text of ['a', 'b', 'c']) await w.a.room.send(7, { text });
            w.web.msgs[0].pin = w.web.msgs[2].pin = true;
            eq((await w.c.room.pins(7)).map(m => [m.id, m.status, m.text]), [[3, 'ok', 'c'], [1, 'ok', 'a']], 'Liste');
        });
        await t('Viele Ketten: die eigenen bleiben lesbar', async () => {
            const w = await world(), x = C.b64(new Uint8Array(32).fill(7));
            await w.a.room.send(7, { text: 'alt' });
            const st = JSON.parse(w.a.fake.json.get('rc_read:7'));
            for (let i = 0; i < 499; i++) st.peers[(i < 300 ? PERSON.a : 'usr_' + String(i).padStart(8, '0')) + '|' + (4096 + i).toString(16).padStart(16, '0')] = { ck0: x, idx0: 0, sigPub: x, at: Date.now() + i };
            w.a.fake.json.set('rc_read:7', JSON.stringify(st));
            await w.a.room.onKey(PERSON.c, { room: 7, sid: '1'.repeat(16), ck: x, sigPub: x });
            eq((await w.a.room.history(7)).items[0].status, 'ok', 'eigene Nachricht');
            eq(Object.keys(JSON.parse(w.a.fake.json.get('rc_read:7')).peers).length, 500, 'Grenze');
        });
        await t('Album: neue Mitglieder bekommen alle älteren Schlüssel, in Stücken; Antwort nach einem Fehler nicht gesperrt', async () => {
            const w = await world(), keys = [];
            w.web.albums[5].members = [PERSON.a, PERSON.c];
            for (let i = 0; i < 450; i++) { const k = C.b64(C.random(32)); keys.push({ kid: await A.kidOf(k), k }); }
            eq(await w.a.album.onKeys(PERSON.a, { album: 5, keys }), 450, 'eigenes Gerät');
            w.web.albums[5].members = [PERSON.a, PERSON.c, PERSON.d];
            await w.a.album.ensure(5);
            const p = w.a.fake.sent.filter(x => x.to === PERSON.d).map(x => x.payload.keys.length);
            eq([p, Object.keys(JSON.parse(w.d.fake.json.get('al_5')).keys).length], [[200, 200, 51], 451], 'Stücke');
            w.a.fake.fail = () => net();
            const ask = { album: 5, kids: [keys[0].kid] };
            let failed = 0;
            try { await w.a.album.onRequest(PERSON.d, ask); } catch (e) { failed++; }
            w.a.fake.fail = null;
            eq([failed, await w.a.album.onRequest(PERSON.d, ask), await w.a.album.onRequest(PERSON.d, ask)], [1, 1, 0], 'Antwort');
        });
        await t('Allein im Album oder Kanal: das eigene zweite Gerät bekommt die Schlüssel und kann nachfragen', async () => {
            const w = await world(), dev = await F.device(PERSON.a), fake = F.e2e(dev, w.net), bridge = B.create(fake, w.web.net(PERSON.a));
            const room = new R.RoomCrypt(bridge), album = new A.AlbumCrypt(bridge);
            room.attach(); album.attach();
            w.web.devices[PERSON.a].push(dev);
            w.web.rooms[7] = [PERSON.a]; w.web.albums[5].members = [PERSON.a];
            const r = await w.a.room.send(7, { text: 'x' }), u = await w.a.album.upload(5, png1(), '');
            eq([r.skipped, u.skipped, w.a.fake.sent.map(x => x.to)], [[], [], [PERSON.a, PERSON.a]], 'nur an mich');
            eq([(await room.history(7)).items[0].status, (await album.photos(5)).items[0].status], ['ok', 'ok'], 'lesbar');
            await fake.store.del('al_5');
            eq((await album.photos(5)).asked, [PERSON.a], 'nachgefragt');
            await new Promise(r => setTimeout(r, 30));
            eq((await album.photos(5)).items[0].status, 'ok', 'nachgereicht');
        });
        await t('Album: dasselbe Bild auf einer anderen Seite der Liste wird verworfen, die ältere Zeile bleibt', async () => {
            const w = await world();
            await w.a.album.upload(5, png1(), '');
            const row = w.web.photos[0], page = id => { w.web.photos = [Object.assign({}, row, { id })]; };
            const list = async () => (await w.c.album.photos(5)).items.map(x => x.id);
            eq(await list(), [1], 'Seite 1');
            page(9);
            eq(await list(), [], 'Doppel');
            page(1);
            eq(await list(), [1], 'Original bleibt');
        });

        /** JPEG-Kopf mit EXIF-Drehung o */
        const exifJpeg = o => C.concat(new Uint8Array([0xff, 0xd8, 0xff, 0xe1, 0, 32]), C.utf8('Exif'), new Uint8Array([0, 0]), C.unhex('4d4d002a00000008' + '0001' + '0112000300000001' + '000' + o + '0000' + '00000000'), new Uint8Array([0xff, 0xd9]));
        await t('Bild: EXIF-Drehung wird vor dem Entfernen der Metadaten genau einmal selbst gedreht; sonst unverändert', async () => {
            eq([I.orientation(exifJpeg(6)), I.orientation(png1())], [6, 1], 'gelesen');
            const calls = [], src = exifJpeg(6);
            const env = { Blob: class { constructor(p) { this.o = I.orientation(p[0]); } }, createImageBitmap: async x => { calls.push(x.o); return { width: 3, height: 4 }; },
                document: { createElement: () => ({ getContext: () => ({ setTransform: (...m) => calls.push(m.join()), drawImage: () => calls.push('draw') }), toBlob(cb) { calls.push(this.width + 'x' + this.height); cb({ arrayBuffer: async () => new Uint8Array([1, 2]).buffer }); } }) } };
            eq(Array.from(await I.upright(src, env)), [1, 2], 'neu gezeichnet');
            eq(calls, [1, '0,1,-1,0,4,0', 'draw', '4x3'], 'Ablauf');
            eq(I.orientation(src), 6, 'Eingabe unangetastet');
            const straight = png1();
            ok(await I.upright(straight, env) === straight, 'ohne Drehung');
            await rejects(() => I.upright(src, {}), 'nicht drehbar', /richtig herum/);
            const w = await world();
            const ac = new A.AlbumCrypt(w.a.bridge, { image: {} });
            await rejects(() => ac.upload(5, src, ''), 'Hochladen dreht zuerst', /richtig herum/);
            eq(w.web.photos.length, 0, 'nichts hochgeladen');
        });
        if (typeof document !== 'undefined') await t('Bild: echte Zeichenfläche dreht ein PNG mit EXIF-Angabe', async () => {
            const c = document.createElement('canvas');
            c.width = 4; c.height = 2;
            c.getContext('2d').fillRect(0, 0, 4, 2);
            const png = new Uint8Array(await (await new Promise(r => c.toBlob(r, 'image/png'))).arrayBuffer());
            const tif = C.unhex('4d4d002a0000000800010112000300000001000600000000000000' + '00');
            let crc = 0xffffffff;
            const body = C.concat(C.utf8('eXIf'), tif);
            for (const x of body) { crc ^= x; for (let k = 0; k < 8; k++) crc = (crc >>> 1) ^ (0xedb88320 & -(crc & 1)); }
            const be = v => new Uint8Array([v >>> 24, (v >>> 16) & 255, (v >>> 8) & 255, v & 255]);
            const turned = C.concat(png.subarray(0, 33), be(tif.length), body, be((crc ^ 0xffffffff) >>> 0), png.subarray(33));
            const out = await I.upright(turned);
            const head = new DataView(out.buffer, out.byteOffset);
            eq([head.getUint32(16), head.getUint32(20), I.orientation(out)], [2, 4, 1], 'gedreht');
        });

        return { total: n, fails, failed, deterministic };
    };
}));
