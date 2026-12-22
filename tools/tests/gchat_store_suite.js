// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B3 – Prüfungen des Speichers IM BROWSER (geladen von gchat_store_browser.js). Alle Daten sind erfunden.
'use strict';
(function () {
    const C = window.GcE2ECore, St = window.GChatStore;
    const ok = (c, msg) => { if (!c) throw new Error('Erwartung nicht erfüllt: ' + msg); };
    const eq = (a, b, msg) => { const x = JSON.stringify(a), y = JSON.stringify(b); if (x !== y) throw new Error((msg || 'ungleich') + ': ' + String(x).slice(0, 160) + ' != ' + String(y).slice(0, 160)); };
    async function code(fn, want, msg) {
        try { await fn(); } catch (e) { ok(e && e.name === 'GcError' && e.code === want, (msg || '') + ' erwartet ' + want + ', bekam ' + (e && (e.code || e.name)) + ' ' + (e && e.message)); return e; }
        throw new Error('nicht abgelehnt: ' + (msg || want));
    }
    const uid = () => 'usr_' + C.hex(C.random(8));
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    const until = async (fn, msg) => { for (let i = 0; i < 200; i++) { if (await fn()) return; await sleep(25); } throw new Error('Zeitablauf: ' + msg); };

    // ---------------------------------------------------------------- Rohinhalt der Datenbank
    const openRaw = () => new Promise((res, rej) => {
        const r = indexedDB.open('gchat');
        r.onupgradeneeded = () => { for (const n of ['ctl', 'rec']) r.result.createObjectStore(n); };   // nach destroy(): nie eine leere Datenbank hinterlassen
        r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error);
    });
    async function raw(acct) {
        const db = await openRaw(), out = [];
        for (const name of ['ctl', 'rec']) {
            await new Promise((res, rej) => {
                const tx = db.transaction(name, 'readonly'), q = tx.objectStore(name).openCursor();
                q.onsuccess = () => { const c = q.result; if (c) { out.push({ store: name, key: c.key, value: c.value }); c.continue(); } };
                tx.oncomplete = res; tx.onerror = () => rej(tx.error);
            });
        }
        db.close();
        return acct ? out.filter(r => JSON.stringify(r.key).includes(acct)) : out;
    }
    async function rawWrite(key, change) {
        const db = await openRaw();
        await new Promise((res, rej) => {
            const tx = db.transaction('rec', 'readwrite'), s = tx.objectStore('rec');
            s.get(key).onsuccess = ev => { const v = change(ev.target.result); if (v === null)  s.delete(key); else s.put(v, key); };
            tx.oncomplete = res; tx.onerror = () => rej(tx.error);
        });
        db.close();
    }
    /** Suchschlüssel sind Prüfsummen: der Schlüssel des Eintrags, den fn neu anlegt */
    async function keyMadeBy(u, space, fn) {
        const acct = await acctOf(u), all = async () => (await raw(acct)).filter(r => r.store === 'rec' && r.key[1] === space).map(r => r.key);
        const before = new Set((await all()).map(String));
        await fn();
        const made = (await all()).filter(k => !before.has(String(k)));
        ok(made.length === 1, 'genau ein neuer Eintrag in ' + space + ': ' + made.length);
        return made[0];
    }
    const acctOf = async u => (await C.sha256hex('gcst1|' + u)).slice(0, 32);
    /** alle Texte und Bytes des Rohinhalts als eine Zeichenkette, dazu alle Schlüsselobjekte */
    function flatten(value, texts, keys) {
        if (value === null || value === undefined) return;
        if (Object.prototype.toString.call(value) === '[object CryptoKey]') { keys.push(value); return; }
        if (value instanceof Uint8Array || value instanceof ArrayBuffer) { const u = new Uint8Array(value); texts.push(Array.from(u, x => String.fromCharCode(x)).join(''), C.b64(u)); return; }
        if (typeof value === 'object') { for (const [k, v] of Object.entries(value)) { texts.push(k); flatten(v, texts, keys); } return; }
        texts.push(String(value));
    }

    /** im selben Tab nacheinander verschiedene Konten: als hätte der Server die Kennung gerade eben bestätigt */
    const open = (o, extra) => St.open(Object.assign({ confirmedAt: Date.now() }, o, extra || {}));
    async function fresh(extra) {
        const u = uid();
        const s = await open({ uid: u }, extra);
        return { u, s };
    }
    /** Gerät mit dem Protokollkern und dem Schlüsselkasten des Speichers einrichten */
    async function device(s) {
        const P = window.GChatProto, dev = await P.newDevice({ keys: s.keys, opkCount: 3 });
        await s.setup({ dev });
        return dev;
    }

    const tests = [];
    const t = (name, fn) => tests.push([name, fn]);

    t('Grundlagen: einrichten, speichern, lesen, „trust“ und Instanz-Kennung', async () => {
        const { s } = await fresh();
        ok(!(await s.isSetUp()), 'noch nicht eingerichtet');
        await s.setup({ dev: { v: 1, name: 'a' } });
        ok(await s.isSetUp(), 'eingerichtet');
        const t1 = await s.trust(), i = await s.instance();
        ok(/^[0-9a-f]{32}$/.test(t1) && /^[0-9a-f]{32}$/.test(i), 'Kennungen');
        await s.tx(async x => { x.put('peer', 'usr_y|1111', { list: [1] }); });
        eq(await s.get('peer', 'usr_y|1111'), { list: [1] });
        eq(await s.trust(), t1, 'peer ändert trust nicht');
        await s.tx(async x => { x.put('pin', 'usr_y|1111', { ik_sig: 'A', state: 'tofu' }); });
        const t2 = await s.trust();
        ok(t2 !== t1, 'neuer Pin ändert trust');
        await s.tx(async x => { x.put('pin', 'usr_y|1111', { ik_sig: 'A', state: 'tofu' }); });
        eq(await s.trust(), t2, 'unveränderter Pin ändert nichts');
        await s.tx(async x => { x.put('pin', 'usr_y|1111', { ik_sig: 'A', state: 'rejected' }); });
        ok((await s.trust()) !== t2, 'Entscheidung ändert trust');
        const t3 = await s.trust();
        await s.tx(async x => { x.bumpTrust(); });
        ok((await s.trust()) !== t3, 'bumpTrust');
        eq([await s.nextSeq(), await s.nextSeq()], [1, 2], 'Sendezähler');
        s.close();
    });

    t('tx: wirft fn, wird nichts gespeichert; spätere Änderungen am Objekt zählen nicht; lesen sieht eigene Änderungen', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        const boom = await s.tx(async x => { x.put('peer', 'a', { n: 1 }); throw new Error('boom'); }).catch(e => e.message);
        eq([boom, await s.get('peer', 'a')], ['boom', null]);
        const o = { n: 1 };
        await s.tx(async x => {
            x.put('peer', 'a', o); o.n = 2;
            eq(await x.get('peer', 'a'), { n: 1 }, 'eigene Änderung');
            x.put('peer', 'b', { n: 3 }); x.del('peer', 'a');
            eq((await x.list('peer')).map(r => r.id), ['b'], 'list mit offenen Änderungen');
            x.put('peer', 'a', o);
        });
        eq([await s.get('peer', 'a'), await s.get('peer', 'b')], [{ n: 2 }, { n: 3 }]);
        await code(() => s.tx(async x => { x.put('peer', 'c', new Uint8Array(3)); }), 'args', 'Bytes gingen verloren');
        const exportable = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt']);
        await code(() => s.tx(async x => { x.put('peer', 'c', { k: exportable }); }), 'args', 'auslesbarer Schlüssel');
        // fremde Daten, die wie ein Schlüssel-Verweis aussehen, bleiben Daten
        const evil = { '$ck:0': 0, '$ck:0000000000000000': 1 };
        await s.tx(async x => { x.put('inbox', 'z', { data: evil }); eq((await x.get('inbox', 'z')).data, evil, 'Verweis'); });
        eq((await s.get('inbox', 'z')).data, evil);
        s.close();
    });

    t('Stempel: Änderung an der Sperre vorbei → „conflict“, nichts gespeichert', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await s.module.put('x', 1);
        await code(() => s.tx(async x => { await x.get('kv', 'x'); x.put('peer', 'a', 1); await s.module.put('x', 2); }), 'conflict');
        eq([await s.get('peer', 'a'), await s.module.get('x')], [null, 2]);
        s.close();
    });

    t('Modul-Speicher (GnE2E.store): Werte, nicht auslesbare Schlüssel, frisch gelesen', async () => {
        const { u, s } = await fresh();
        const s2 = await open({ uid: u }), m = s.module;
        eq([await m.get('rcsend:1'), await m.getKey('rcsend:1')], [null, null]);
        await m.put('rcsend:1', { idx: 1 });
        eq(await s2.module.get('rcsend:1'), { idx: 1 }, 'anderer Tab');
        await s2.module.put('rcsend:1', { idx: 2 });
        eq(await m.get('rcsend:1'), { idx: 2 }, 'kein Zwischenspeicher');
        const k = await crypto.subtle.generateKey({ name: 'Ed25519' }, false, ['sign', 'verify']).catch(() => crypto.subtle.generateKey({ name: 'Ed25519' }, false, ['sign', 'verify']));
        await m.putKey('rcsend:1', k.privateKey);
        const got = await s2.module.getKey('rcsend:1');
        ok(got && got.extractable === false, 'Schlüssel');
        await crypto.subtle.sign({ name: 'Ed25519' }, got, new Uint8Array(4));
        const bad = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt']);
        await code(() => m.putKey('b', bad), 'args');
        await m.del('rcsend:1'); await m.delKey('rcsend:1');
        eq([await s2.module.get('rcsend:1'), await s2.module.getKey('rcsend:1')], [null, null]);
        s.close(); s2.close();
    });

    t('durability „strict“ bei jeder schreibenden Transaktion', async () => {
        const seen = [], real = IDBDatabase.prototype.transaction;
        IDBDatabase.prototype.transaction = function (...a) { if (a[1] === 'readwrite') seen.push(a[2] && a[2].durability); return real.apply(this, a); };
        try {
            const { s } = await fresh();
            await s.setup({ dev: {} });
            await s.module.put('a', 1);
            await s.tx(async x => { x.put('peer', 'a', 1); });
            await s.lock();
            s.close();
        } finally { IDBDatabase.prototype.transaction = real; }
        ok(seen.length >= 4 && seen.every(d => d === 'strict'), 'durability ' + JSON.stringify(seen));
    });

    t('Schlüsselkasten: direkt und Ersatzmodus rechnen gleich, Sicherungs-Schlüssel, Umzug', async () => {
        const P = window.GChatProto;
        for (const forceWrap of [false, true]) {
            const { u, s } = await fresh({ forceWrap });
            const mode = s.keys.mode;
            if (forceWrap) eq(mode, 'w');
            const a = await s.keys.gen(), b = await s.keys.gen(), pub = x => C.unb64(x.pub, 32);
            eq(C.hex(await s.keys.dh(a.priv, pub(b))), C.hex(await s.keys.dh(b.priv, pub(a))), mode + ': DH');
            if (mode === 'w') ok(typeof a.priv.w === 'string', 'umhüllt'); else ok(a.priv.extractable === false, 'nicht auslesbar');
            // Einrichten mit Sicherung: auslesbares Paar umhüllen (B6), übernehmen, wiederherstellen
            const pair = await P.newBackupPair('X25519');
            const kw = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
            const iv = C.random(12), aad = C.utf8('kopf|dh'), data = new Uint8Array(await crypto.subtle.wrapKey('pkcs8', pair.priv, kw, { name: 'AES-GCM', iv, additionalData: aad }));
            const adopted = await s.keys.adopt(pair.priv), restored = await s.keys.restore({ data, iv, aad, key: kw });
            const want = C.hex(await s.keys.dh(a.priv, C.unb64(pair.pub, 32)));
            eq(C.hex(await s.keys.dh(adopted, pub(a))), want, 'adopt');
            eq(C.hex(await s.keys.dh(restored, pub(a))), want, 'restore');
            s.close();
        }
        // Umzug w → n: Gerät im Ersatzmodus anlegen, ohne Zwang neu öffnen
        const u = uid();
        let s = await open({ uid: u, forceWrap: true });
        const dev = await device(s), peer = { v: 1, list: [{ dhs: await s.keys.gen() }] };
        await s.tx(async x => { x.put('peer', 'usr_b|aa', peer); });
        const probe = await s.keys.gen(), want = C.hex(await s.keys.dh(dev.idDh.priv, C.unb64(probe.pub, 32)));
        const other = await open({ uid: u, forceWrap: true });
        s.close();
        s = await open({ uid: u });
        const d2 = await s.get('dev', 'self'), p2 = await s.get('peer', 'usr_b|aa');
        const direct = k => Object.prototype.toString.call(k) === '[object CryptoKey]';
        if (s.keys.mode === 'n') {
            ok(direct(d2.idDh.priv) && direct(d2.spk.priv) && Object.values(d2.opks).every(o => direct(o.priv)) && direct(p2.list[0].dhs.priv), 'alle Schlüssel umgezogen');
            await code(() => other.get('dev', 'self'), 'locked', 'alter Tab muss neu öffnen');
        } else ok(typeof d2.idDh.priv.w === 'string', 'Browser kann keine X25519-Schlüssel ablegen: bleibt umhüllt');
        eq(C.hex(await s.keys.dh(d2.idDh.priv, C.unb64(probe.pub, 32))), want, 'nach dem Umzug');
        window.__modes = (window.__modes || []).concat(s.keys.mode);
        s.close(); other.close();
    });

    t('Umzug scheitert an einem beschädigten Eintrag: Chat bleibt im Ersatzmodus benutzbar', async () => {
        const u = uid();
        let s = await open({ uid: u, forceWrap: true });
        const dev = await device(s);
        const bad = await keyMadeBy(u, 'peer', () => s.tx(async x => { x.put('peer', 'kaputt', { v: 1, list: [] }); }));
        await rawWrite(bad, r => { r.ct[0] ^= 1; return r; });
        s.close();
        s = await open({ uid: u });
        eq(s.keys.mode, 'w');
        const k = await s.keys.gen();
        eq((await s.keys.dh(dev.idDh.priv, C.unb64(k.pub, 32))).length, 32);
        eq(typeof (await s.get('dev', 'self')).idDh.priv.w, 'string', 'nichts halb umgezogen');
        s.close();
    });

    t('Protokollkern mit dem Speicher: Hin und Her, kein Klartext und kein auslesbarer Schlüssel in IndexedDB', async () => {
        const P = window.GChatProto;
        for (const forceWrap of [false, true]) {
            const { u, s } = await fresh({ forceWrap });
            const me = await device(s), bob = { dev: await P.newDevice({ opkCount: 3 }), peer: P.emptyPeer() };
            const bobId = await P.deviceId(bob.dev.idSig.pub), myId = await P.deviceId(me.idSig.pub);
            const bobPin = { ik_sig: bob.dev.idSig.pub, ik_dh: bob.dev.idDh.pub }, myPin = { ik_sig: me.idSig.pub, ik_dh: me.idDh.pub };
            const secret = 'GEHEIMTEXT-Zebrastreifen-🦓', secrets = [secret];
            const note = st => { secrets.push(st.rk, st.cks, st.ckr); };
            const contact = 'usr_bob|' + bobId;
            await s.tx(async x => {
                const b = P.bundle(bob.dev);
                const i = await P.initiate(await x.get('dev', 'self'), P.emptyPeer(), Object.assign({}, b, { opk: b.opks[0] }), { pin: bobPin, device: bobId, keys: s.keys });
                const r = await P.send(i.peer, secret, { pin: bobPin });
                x.put('peer', contact, r.peer); await x.outbox({ to: 'usr_bob', device: bobId, body: r.body });
                x.message('usr_bob', { id: 'm1', at: 1700000000123, text: secret });
                r.peer.list.forEach(note);
            });
            await s.flush(async e => {
                const got = await P.receive(bob.dev, bob.peer, JSON.parse(e.body), { device: myId, pin: myPin });
                eq(got.text, secret); bob.dev = got.dev; bob.peer = got.peer;
            });
            const reply = await P.send(bob.peer, 'ANTWORT-' + secret, { pin: myPin });
            const env = JSON.parse(reply.body), hash = await C.sha256hex(reply.body);
            await s.tx(async x => {
                ok(!(await x.seen(hash)), 'noch nicht gesehen');
                const got = await P.receive(await x.get('dev', 'self'), await x.get('peer', contact), env, { device: bobId, pin: bobPin, keys: s.keys });
                x.put('dev', 'self', got.dev); x.put('peer', contact, got.peer); x.markSeen(hash);
                await x.inbox({ type: 'rkey', from: 'usr_bob', device: bobId, data: { ck: 'MODUL-SCHLUESSEL-' + secret } });
                x.message('usr_bob', { id: 'm2', at: 1700000000124, text: got.text });
                got.peer.list.forEach(note);
            });
            await s.tx(async x => { ok(await x.seen(hash), 'gesehen'); });
            await s.module.put('rcsend:5', { ck: 'MODUL-KETTE-' + secret });
            eq((await s.history('usr_bob')).map(m => m.id), ['m1', 'm2']);
            const texts = [], keys = [], rows = await raw(await acctOf(u));
            ok(rows.length > 8, 'Einträge');
            rows.forEach(r => { flatten(r, texts, keys); ok(r.store === 'ctl' || Object.keys(r.value).every(n => ['v', 'iv', 'ct', 'k', 'key'].includes(n)), 'offene Felder: ' + Object.keys(r.value)); });
            const all = texts.join('\n');
            const needles = secrets.filter(Boolean).concat([u, 'usr_bob', bobId, myId, hash, 'rcsend', String(1700000000123), 'GEHEIMTEXT', 'Zebrastreifen', 'MODUL-SCHLUESSEL', 'MODUL-KETTE', me.idSig.pub, bob.dev.idDh.pub]);
            const utf = x => Array.from(C.utf8(x), c => String.fromCharCode(c)).join('');
            for (const n of needles) ok(!all.includes(n) && !all.includes(utf(n)), 'Klartext in IndexedDB: ' + n.slice(0, 20));
            ok(keys.length >= 2, 'Schlüsselobjekte gefunden: ' + keys.length);
            for (const k of keys) {
                ok(k.type === 'public' || k.extractable === false, 'auslesbarer ' + k.algorithm.name);
                for (const f of ['raw', 'pkcs8', 'jwk']) {
                    let out = null;
                    try { out = await crypto.subtle.exportKey(f, k); } catch (e) { /* erwartet */ }
                    ok(k.type === 'public' || out === null, 'Export ' + f + ' ging: ' + k.algorithm.name);
                }
            }
            s.close();
        }
    });

    t('Ausgang: Wiederholung mit gleichem Chiffretext, Reihenfolge je Gerät, endgültiger Fehler bleibt sichtbar', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await s.tx(async x => {
            for (const [device, body] of [['d1', 'A1'], ['d1', 'A2'], ['d2', 'B1'], ['d3', 'C1']]) await x.outbox({ to: 'usr_b', device, body });
        });
        const sent = [];
        const retry = () => Object.assign(new Error('Netz'), { retry: true });
        let r = await s.flush(async e => { if (e.device === 'd1') throw retry(); if (e.device === 'd3') throw Object.assign(new Error('nein'), { code: 'NODEV' }); sent.push(e.body); });
        eq([r.sent, r.pending, r.failed.map(f => f.failed), sent], [1, 2, ['NODEV'], ['B1']], 'erster Lauf (A2 wartet hinter A1)');
        r = await s.flush(async e => { sent.push(e.body); });
        eq([r.sent, r.pending, r.failed.length, sent], [2, 0, 1, ['B1', 'A1', 'A2']], 'zweiter Lauf');
        await s.outboxDrop(r.failed[0].id);
        eq((await s.flush(async () => {})).failed.length, 0);
        // gesperrt während des Sendens: Eintrag bleibt
        await s.tx(async x => { await x.outbox({ to: 'usr_b', device: 'd1', body: 'A3' }); });
        const u = s.uid;
        await code(() => s.flush(async () => { await s.lock(); }), 'locked');
        const again = await open({ uid: u, unlock: true }), list = [];
        await again.flush(async e => { list.push(e.body); });
        eq(list, ['A3']);
        again.close(); s.close();
    });

    t('Eingang: ohne Tor/Handler bleibt alles; Fehler → bleibt; Tor hält zurück oder verwirft; 30 Tage', async () => {
        const { u, s } = await fresh();
        await s.setup({ dev: {} });
        const left = async () => (await s.list('inbox')).map(x => x.value.data);
        const put = (data, device, type) => s.tx(async x => { await x.inbox({ type: type || 'rkey', from: 'usr_b', device: device || 'ok', data }); });
        await put(1); await put(2, 'hold'); await put(3, 'drop'); await put(4, 'ok', 'akey');
        const got = [];
        let broken = true;
        s.on('rkey', async (from, d) => { if (broken) throw new Error('kaputt'); got.push([from, d]); });
        eq([await s.deliver(), await left()], [0, [1, 2, 3, 4]], 'ohne Tor nichts');
        s.setGate(async (from, device) => (device === 'ok' ? 'ok' : device));
        await s.deliver();
        eq([await left(), got], [[1, 2, 4], []], 'Handler scheitert, drop verworfen');
        broken = false;
        await s.deliver();
        eq([await left(), got], [[2, 4], [['usr_b', 1]]], 'zugestellt');
        // Handler später (anderer Tab bzw. nach dem Neuladen), 'hello' bekommt die Gerätekennung, akreq ohne Rückgabe
        const s2 = await open({ uid: u }), other = [];
        s2.setGate(async () => 'ok');
        s2.on('akey', async (from, d) => { other.push(d); });
        await until(async () => (await left()).length === 1, 'neu angemeldet → zugestellt');
        eq([other, await left()], [[4], [2]]);
        await put(null, 'gerät7', 'hello'); await put({ q: 1 }, 'ok', 'akreq');
        s2.on('hello', async (from, device) => { other.push(device); });
        s2.on('akreq', () => { other.push('akreq'); });
        await s2.deliver();
        ok(other.includes('gerät7') && other.includes('akreq'), 'hello/akreq ' + JSON.stringify(other));
        // älter als 30 Tage
        await s.tx(async x => { x.put('inbox', '9999999999999998', { type: 'nie', from: 'usr_b', data: 'alt' }, Date.now() - 31 * 86400000); x.put('inbox', '9999999999999999', { type: 'nie', from: 'usr_b', data: 'jung' }, Date.now() - 29 * 86400000); });
        await s.deliver();
        eq((await left()).filter(x => x === 'alt' || x === 'jung'), ['jung']);
        s.close(); s2.close();
    });

    t('Eingang: Handler ruft den Speicher und den Ausgang (keine Verklemmung), auch unter fremder Sperre', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        let done = false;
        s.setGate(async () => 'ok');
        s.on('rkey', async () => {
            await navigator.locks.request('gc-e6:test', async () => {
                await s.module.put('rc_read:1', { a: 1 });
                await s.tx(async x => { await x.outbox({ to: 'usr_b', device: 'd', body: 'x' }); });
                await s.flush(async () => {});
            });
            done = true;
        });
        // während die Modul-Sperre gehalten wird, darf der Speicher nicht auf die Zustellung warten
        await navigator.locks.request('gc-e6:test', async () => {
            await s.tx(async x => { await x.inbox({ type: 'rkey', from: 'usr_b', device: 'd', data: {} }); });
            await s.module.put('rcsend:1', 1); await s.module.get('rcsend:1'); await s.trust();
            await sleep(100);
        });
        await until(async () => done && (await s.list('inbox')).length === 0, 'zugestellt');
        s.close();
    });

    t('Sperren mitten im Vorgang: nichts wird geschrieben; alle Funktionen werfen „locked“; Entsperren', async () => {
        const { u, s } = await fresh();
        await s.setup({ dev: { n: 1 } });
        const s2 = await open({ uid: u }), told = [];
        s2.onLock(w => told.push(w));
        await s.module.put('rc_read:1', 'bleibt');
        await code(() => s.tx(async x => { x.put('dev', 'self', { n: 2 }); await s2.lock(); }), 'locked');
        const m = s.module, k = s.keys;
        const calls = {
            get: () => s.get('dev', 'self'), list: () => s.list('peer'), tx: () => s.tx(async () => {}), trust: () => s.trust(), nextSeq: () => s.nextSeq(), isSetUp: () => s.isSetUp(),
            history: () => s.history('a'), instance: () => s.instance(), exportKv: () => s.exportKv(), importBackup: () => s.importBackup({}), setup: () => s.setup({ dev: {} }), flush: () => s.flush(async () => {}),
            mget: () => m.get('rc_read:1'), mput: () => m.put('a', 1), mdel: () => m.del('a'), getKey: () => m.getKey('a'), delKey: () => m.delKey('a'), gen: () => k.gen(), deliver: () => s.deliver().then(async v => { await s.get('meta', 'trust'); return v; }),
        };
        for (const [name, fn] of Object.entries(calls)) { await code(fn, 'locked', name); await code(() => open({ uid: u }), 'locked', 'open ohne unlock'); }
        ok(told.includes('lock'), 'Meldung an den Tab: ' + told);
        await sleep(50);
        const again = await open({ uid: u, unlock: true });
        eq([await again.get('dev', 'self'), await again.module.get('rc_read:1')], [{ n: 1 }, 'bleibt']);
        await code(() => s.get('dev', 'self'), 'locked', 'alte Instanz bleibt zu');
        await again.signOut();
        await code(() => again.get('dev', 'self'), 'locked', 'abgemeldet');
        s.close(); s2.close(); again.close();
    });

    t('Kontowechsel: alte Instanz wirft, nichts landet beim neuen Konto', async () => {
        const a = await fresh();
        await a.s.setup({ dev: { who: 'a' } });
        await a.s.module.put('rc_read:1', 'von a');
        let b;
        await code(() => a.s.tx(async x => { x.put('peer', 'x', 'spät'); b = await fresh(); }), 'locked');
        await code(() => a.s.module.put('rc_read:1', 'spät'), 'locked');
        await code(() => a.s.get('dev', 'self'), 'locked');
        eq([await b.s.isSetUp(), await b.s.module.get('rc_read:1'), await b.s.get('peer', 'x')], [false, null, null]);
        const back = await open({ uid: a.u });
        eq([await back.get('dev', 'self'), await back.module.get('rc_read:1'), await back.get('peer', 'x')], [{ who: 'a' }, 'von a', null]);
        await code(() => b.s.isSetUp(), 'locked');
        a.s.close(); b.s.close(); back.close();
    });

    t('Beschädigte und vertauschte Einträge: „damaged“, der Rest geht weiter', async () => {
        const { u, s } = await fresh(), k = {};
        await s.setup({ dev: { n: 1 } });
        for (const [id, v] of [['p1', 1], ['p2', 2], ['p3', 3]]) k[id] = await keyMadeBy(u, 'peer', () => s.tx(async x => { x.put('peer', id, v); }));
        for (const d of ['eins', 'zwei', 'drei']) k[d] = await keyMadeBy(u, 'inbox', () => s.tx(async x => { await x.inbox({ type: 'rkey', from: 'usr_b', device: 'd', data: d }); }));
        await rawWrite(k.p1, r => { r.ct[0] ^= 1; return r; });
        let other;
        await rawWrite(k.p3, r => { other = r; return r; });
        await rawWrite(k.p2, () => other);   // Eintrag unter fremdem Namen
        await code(() => s.get('peer', 'p1'), 'damaged');
        await code(() => s.get('peer', 'p2'), 'damaged');
        eq(await s.get('peer', 'p3'), 3);
        const l = await s.list('peer');
        eq([l.map(x => x.id), l.damaged.length], [['p3'], 2]);
        await rawWrite(k.p3, r => { r.v = '0000000000000000'; return r; });
        await code(() => s.get('peer', 'p3'), 'damaged', 'Stempel gehört zum Eintrag');
        await rawWrite(k.zwei, r => { r.iv[0] ^= 1; return r; });
        const got = [];
        s.setGate(async () => 'ok'); s.on('rkey', async (f, d) => { got.push(d); });
        await until(async () => got.length === 2, 'die anderen zwei');
        eq(got, ['eins', 'drei']);
        await s.tx(async x => { x.del('peer', 'p1'); });
        eq((await s.list('peer')).damaged.length, 2, 'gezielt löschbar');
        eq([await s.dropDamaged('peer'), (await s.list('peer')).damaged.length], [2, 0], 'auf Wunsch entfernen');
        // eine beschädigte Kette verhindert eine lückenhafte Sicherung, eine beschädigte Sende-Kette nicht
        await s.module.put('al_1', 1);
        const send = await keyMadeBy(u, 'kv', () => s.module.put('rcsend:1', 1)), read = await keyMadeBy(u, 'kv', () => s.module.put('rc_read:1', 1));
        await rawWrite(send, r => { r.ct[0] ^= 1; return r; });
        eq(await s.exportKv(), { al_1: 1, 'rc_read:1': 1 });
        await rawWrite(read, r => { r.ct[0] ^= 1; return r; });
        await code(() => s.exportKv(), 'damaged');
        eq(await s.importBackup({ kv: { 'rc_read:1': 'alt' } }), { kv: 0, pins: 0 }, 'beschädigter Name gilt als vorhanden');
        await rawWrite(await keyMadeBy(u, 'peer', () => s.tx(async x => { x.put('peer', 'z', 1); })), r => { delete r.ct; return r; });
        await code(() => s.get('peer', 'z'), 'damaged');
        s.close();
    });

    t('Neu einrichten löscht alles außer dem Mitgebrachten; Sicherung einspielen überschreibt nie', async () => {
        const { s } = await fresh();
        await s.setup({ dev: { n: 1 } });
        const k = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt']);
        for (const n of ['rcsend:index', 'rcsend:1', 'rc_new', 'rc_read:1', 'al_1']) await s.module.put(n, n);
        await s.module.putKey('rcsend:1', k);
        await s.tx(async x => { x.put('peer', 'p', 1); x.put('pin', 'q', { a: 1 }); x.message('c', { id: '1', at: 5 }); await x.outbox({ to: 'a', device: 'b', body: 'c' }); });
        eq(await s.exportKv(), { 'al_1': 'al_1', 'rc_read:1': 'rc_read:1' }, 'nur diese in die Sicherung');
        const t1 = await s.trust(), i1 = await s.instance();
        await code(() => s.setup({ dev: {}, kv: { 'rcsend:1': { idx: 0 } } }), 'args', 'Sende-Kette nie zurückspielen');
        await s.setup({ dev: { n: 2 }, kv: { 'rc_read:1': 'gesichert' }, pins: { q: { a: 2 } } });
        eq([await s.module.get('rcsend:index'), await s.module.get('rcsend:1'), await s.module.get('rc_new'), await s.module.getKey('rcsend:1'), await s.get('peer', 'p'), (await s.list('outbox')).length, (await s.history('c')).length],
            [null, null, null, null, null, 0, 0], 'geleert');
        eq([await s.module.get('rc_read:1'), await s.get('pin', 'q'), await s.get('dev', 'self')], ['gesichert', { a: 2 }, { n: 2 }]);
        ok((await s.trust()) !== t1 && (await s.instance()) !== i1, 'neues trust und neue Instanz');
        const t2 = await s.trust();
        const n = await s.importBackup({ kv: { 'rc_read:1': 'alt', 'al_2': 'neu', 'rcsend:9': 1, 'rc_new': 1 }, pins: { q: { a: 0 }, r: { a: 3 } } });
        eq([n, await s.module.get('rc_read:1'), await s.module.get('al_2'), await s.module.get('rcsend:9'), await s.module.get('rc_new'), await s.get('pin', 'q'), await s.get('pin', 'r')],
            [{ kv: 1, pins: 1 }, 'gesichert', 'neu', null, null, { a: 2 }, { a: 3 }]);
        ok((await s.trust()) !== t2, 'trust nach der Sicherung');
        s.close();
    });

    t('Verlauf: höchstens 500 je Unterhaltung, in Zeitfolge', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await s.tx(async x => { for (let i = 0; i < 498; i++) x.message('c', { id: 'm' + i, at: 1000 + i }); x.message('d', { id: 'x', at: 1 }); });
        await s.tx(async x => { for (let i = 498; i < 503; i++) x.message('c', { id: 'm' + i, at: 1000 + i }); });
        const h = await s.history('c');
        eq([h.length, h[0].id, h[499].id, (await s.history('d')).length, (await s.history('c', 2)).map(m => m.id)], [500, 'm3', 'm502', 1, ['m501', 'm502']]);
        s.close();
    });

    t('Voller Speicher: „quota“, nichts halb gespeichert, danach geht es weiter', async () => {
        const { s } = await fresh();
        await s.setup({ dev: { n: 1 } });
        const real = IDBObjectStore.prototype.put;
        let count = 0;
        IDBObjectStore.prototype.put = function (...a) { if (++count >= 2) throw new DOMException('voll', 'QuotaExceededError'); return real.apply(this, a); };
        try {
            const e = await code(() => s.tx(async x => { x.put('dev', 'self', { n: 2 }); x.put('peer', 'a', 1); await x.outbox({ to: 'a', device: 'b', body: 'c' }); }), 'quota');
            ok(e.retry === true && /voll/.test(e.message), 'klarer Text');
            count = 1;
            await code(() => s.module.put('a', 1), 'quota');
        } finally { IDBObjectStore.prototype.put = real; }
        eq([await s.get('dev', 'self'), await s.get('peer', 'a'), (await s.list('outbox')).length], [{ n: 1 }, null, 0]);
        await s.module.put('a', 2);
        eq(await s.module.get('a'), 2);
        // Sperren und Löschen auch bei vollem Speicher
        const full = () => { throw new DOMException('voll', 'QuotaExceededError'); };
        IDBObjectStore.prototype.put = full;
        try {
            await code(() => s.lock(), 'quota');
            await code(() => s.get('dev', 'self'), 'locked', 'trotzdem zu');
            await St.wipe(s.uid);
        } finally { IDBObjectStore.prototype.put = real; }
        eq((await raw(await acctOf(s.uid))).length, 0, 'gelöscht');
        s.close();
    });

    t('Speicher blockiert (privater Modus / Website-Daten gesperrt): „storage“', async () => {
        const real = IDBFactory.prototype.open;
        IDBFactory.prototype.open = () => { throw new DOMException('gesperrt', 'InvalidStateError'); };
        try { await code(() => open({ uid: 'usr_x' }), 'storage'); } finally { IDBFactory.prototype.open = real; }
        // Firefox fragt nach: ohne Antwort bleibt das Versprechen offen – darum mit Zeitgrenze
        ok(['boolean', 'string'].includes(typeof (await Promise.race([St.persist(), sleep(1000).then(() => 'Nachfrage offen')]))), 'persist');
    });

    t('Löschen: ein Konto (auch gesperrt) und alles', async () => {
        const a = await fresh();
        await a.s.setup({ dev: {} });
        const b = await fresh();
        await b.s.setup({ dev: {} });
        const aid = await acctOf(a.u), bid = await acctOf(b.u);
        await b.s.lock();
        await St.wipe(a.u);
        eq((await raw(aid)).length, 0, 'a weg');
        ok((await raw(bid)).length > 0, 'b bleibt');
        const b2 = await open({ uid: b.u, unlock: true });
        await b2.wipe();
        eq((await raw(bid)).length, 0, 'b weg');
        await code(() => b2.get('dev', 'self'), 'locked');
        const c = await fresh();
        await c.s.setup({ dev: {} });
        await St.destroy();
        eq((await raw()).length, 0, 'alles weg');
        await code(() => c.s.get('dev', 'self'), 'locked', 'offene Instanz');
        const d = await fresh();
        eq(await d.s.isSetUp(), false);
        a.s.close(); b.s.close(); c.s.close(); d.s.close();
    });

    t('Zusammenspiel mit den Räumen (gc-roomcrypt.js über GnE2E.store = diesem Speicher)', async () => {
        const F = window.GcE2EFake, B = window.GcE2EBridge, R = window.GcRoomCrypt;
        const PERSON = ['usr_aaaaaaaa-1111-2222-3333-444444444444', 'usr_cccccccc-1111-2222-3333-444444444444'];
        const web = F.server(), net = new Set(), s = await open({ uid: PERSON[0] }), people = [];
        await s.setup({ dev: {} });
        for (const [i, p] of PERSON.entries()) {
            const dev = await F.device(p);
            web.devices[p] = [dev];
            const fake = F.e2e(dev, net);
            if (i === 0) fake.store = s.module;
            const bridge = B.create(fake, web.net(p)), room = new R.RoomCrypt(bridge);
            room.attach();
            people.push({ fake, bridge, room });
        }
        web.rooms[7] = PERSON;
        const texts = h => h.items.map(m => (m.status === 'ok' ? m.text : m.status));
        const [a, c] = people;
        await a.room.send(7, { text: 'eins' });
        await c.room.send(7, { text: 'zwei' });
        eq(texts(await a.room.history(7)), ['eins', 'zwei'], 'a liest');
        eq(texts(await c.room.history(7)), ['eins', 'zwei'], 'c liest');
        ok(await s.module.get('rcsend:7'), 'Sende-Kette liegt im Speicher');
        const again = new R.RoomCrypt(B.create(a.fake, web.net(PERSON[0])));
        await again.send(7, { text: 'drei' });
        eq(texts(await c.room.history(7)), ['eins', 'zwei', 'drei'], 'nach dem Neuladen weiter');
        s.close();
    });

    // ---------------------------------------------------------------- Zeitgrenzen, Verlust, Verklemmung (Sicherheitsprüfung)
    /** Zeitgrenzen des Speichers (ab 30 s) auf 80 ms verkürzen */
    async function fast(fn) {
        const real = window.setTimeout;
        window.setTimeout = (f, ms, ...a) => real.call(window, f, ms >= 30000 ? 80 : ms, ...a);
        try { return await fn(); } finally { window.setTimeout = real; }
    }

    t('Ausgang und Eingang: gleichzeitig vorgemerkt (Promise.all) geht nichts verloren', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await s.tx(async x => {
            await Promise.all(['d1', 'd2', 'd3', 'd4'].map(device => x.outbox({ to: 'usr_b', device, body: device })));
            await Promise.all([1, 2, 3].map(data => x.inbox({ type: 'nie', from: 'usr_b', device: 'd', data })));
            eq((await Promise.all([x.nextSeq(), x.nextSeq()])).sort(), [1, 2], 'Sendezähler');
        });
        eq([(await s.list('outbox')).map(x => x.value.body), (await s.list('inbox')).map(x => x.value.data)], [['d1', 'd2', 'd3', 'd4'], [1, 2, 3]]);
        s.close();
    });

    t('tx: vergessenes await → nichts gespeichert (nie Sitzungsstand ohne Ausgang)', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await code(() => s.tx(async x => { x.put('peer', 'a', 2); x.outbox({ to: 'usr_b', device: 'd', body: 'verloren' }).catch(() => {}); }), 'args');
        eq([await s.get('peer', 'a'), (await s.list('outbox')).length], [null, 0]);
        s.close();
    });

    t('tx: hängt fn oder ruft es store.tx, gibt die Zeitgrenze die Sperre frei; gespeichert wird nichts', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await fast(async () => {
            let late;
            await code(() => s.tx(async x => { late = x; x.put('peer', 'a', 1); await new Promise(() => {}); }), 'storage');
            await code(async () => late.put('peer', 'a', 1), 'args', 'zu spät');
            await code(() => s.tx(async x => { x.put('peer', 'b', 1); await s.tx(async y => { y.put('peer', 'c', 1); }); }), 'storage');
        });
        await s.tx(async x => { x.put('peer', 'd', 1); });
        eq((await s.list('peer')).map(x => x.id).filter(x => x !== 'c'), ['d']);
        s.close();
    });

    t('Eingang: hängender Handler, hängendes Tor, werfender Handler halten nichts auf und verlieren nichts', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        const left = async () => (await s.list('inbox')).map(x => x.value.data);
        await s.tx(async x => {
            for (let i = 0; i < 6; i++) await x.inbox({ type: 'rkey', from: 'usr_b', device: 'd', data: 'r' + i });
            await x.inbox({ type: 'akey', from: 'usr_b', device: 'd', data: 'a' });
            await x.inbox({ type: 'wirft', from: 'usr_b', device: 'd', data: 'w' });
        });
        let hang = true, calls = 0;
        const got = [];
        await fast(async () => {
            s.on('rkey', (f, d) => { calls++; if (hang) return new Promise(() => {}); got.push(d); });
            s.on('akey', async (f, d) => { got.push(d); });
            s.on('wirft', () => { throw new Error('sofort'); });
            s.setGate(async () => 'ok');
            await s.deliver();
            eq([got, await left()], [['a'], ['r0', 'r1', 'r2', 'r3', 'r4', 'r5', 'w']], 'rkey hängt, akey kommt an');
            ok(calls <= 3, 'je Durchlauf höchstens eine Wartezeit je hängendem Typ: ' + calls);
            hang = false;
            await s.deliver();
            eq([got, await left()], [['a', 'r0', 'r1', 'r2', 'r3', 'r4', 'r5'], ['w']], 'danach alles in Reihenfolge');
            await s.tx(async x => { await x.inbox({ type: 'akey', from: 'usr_b', device: 'd', data: 'b' }); });
            await s.deliver();
            s.setGate(() => new Promise(() => {}));
            await s.tx(async x => { await x.inbox({ type: 'akey', from: 'usr_b', device: 'd', data: 'c' }); });
            await s.deliver();
            eq(await left(), ['w', 'c'], 'hängendes Tor');
        });
        s.close();
    });

    t('Ausgang: hängendes Senden gibt nach der Zeitgrenze frei; Netzfehler von fetch ist nie endgültig; verworfener Eintrag wird nicht gesendet', async () => {
        const { s } = await fresh();
        await s.setup({ dev: {} });
        await s.tx(async x => { for (const device of ['d1', 'd2', 'd3']) await x.outbox({ to: 'usr_b', device, body: device }); });
        let aborted = false;
        await fast(async () => {
            const r = await s.flush((e, signal) => {
                if (e.device === 'd1') { signal.addEventListener('abort', () => { aborted = true; }); return new Promise(() => {}); }
                if (e.device === 'd2') return Promise.reject(new TypeError('Failed to fetch'));
                return Promise.reject(new DOMException('x', 'AbortError'));
            });
            eq([r.sent, r.pending, r.failed.length, aborted], [0, 3, 0, true]);
        });
        const ids = (await s.list('outbox')).map(x => x.id), sent = [];
        await s.flush(async e => { sent.push(e.device); if (e.device === 'd1') await s.outboxDrop(ids[1]); });
        eq([sent, (await s.list('outbox')).length], [['d1', 'd3'], 0]);
        s.close();
    });

    t('Neu einrichten während Ausgang und Eingang laufen: nichts vom alten Gerät geht noch raus oder kommt an', async () => {
        const { s } = await fresh();
        await s.setup({ dev: { n: 1 } });
        await s.tx(async x => { for (const b of ['alt1', 'alt2']) { await x.outbox({ to: 'usr_b', device: 'd' + b, body: b }); await x.inbox({ type: 'rkey', from: 'usr_b', device: 'd', data: b }); } });
        const sent = [], got = [];
        await s.flush(async e => { sent.push(e.body); if (sent.length === 1) await s.setup({ dev: { n: 2 } }); });
        eq(sent, ['alt1']);
        await s.tx(async x => { for (const b of ['alt1', 'alt2']) await x.inbox({ type: 'rkey', from: 'usr_b', device: 'd', data: b }); });
        s.on('rkey', async (f, d) => { got.push(d); if (got.length === 1) await s.setup({ dev: { n: 3 } }); });
        s.setGate(async () => 'ok');
        await s.deliver();
        eq(got, ['alt1']);
        s.close();
    });

    t('Dauerhaft: der Browser übernimmt „strict“ wirklich', async () => {
        const { s } = await fresh();
        const seen = [], real = IDBDatabase.prototype.transaction;
        IDBDatabase.prototype.transaction = function (...a) { const x = real.apply(this, a); if (a[1] === 'readwrite') seen.push(x.durability); return x; };
        try { await s.setup({ dev: {} }); await s.module.put('a', 1); await s.module.del('a'); } finally { IDBDatabase.prototype.transaction = real; }
        ok(seen.length >= 3 && seen.every(d => d === 'strict'), JSON.stringify(seen));
        s.close();
    });

    t('Umzug w → n: neuer Stand und Sperre der alten Tabs in EINER Transaktion; kein umhüllter Schlüssel und kein KEK bleibt', async () => {
        const u = uid();
        let s = await open({ uid: u, forceWrap: true });
        await device(s);
        await s.tx(async x => { x.put('peer', 'usr_b|aa', { v: 1, list: [], pending: { tief: [{ priv: null, box: 1 }] } }); });
        const extra = await s.keys.gen();
        await s.tx(async x => { x.put('peer', 'usr_b|bb', { v: 1, list: [{ dhs: await s.keys.gen(), next: { dhs: extra } }] }); });
        const other = await open({ uid: u, forceWrap: true }), told = [];
        other.onLock(w => told.push(w));
        const box = IDBObjectStore.prototype, put = box.put, ops = new Map();
        box.put = function (v, k) { const l = ops.get(this.transaction) || []; ops.set(this.transaction, l); l.push(this.name + (k === 'current' ? ':current' : k && k[1] ? ':' + k[1] : '')); return put.call(this, v, k); };
        s.close();
        try { s = await open({ uid: u }); } finally { box.put = put; }
        if (s.keys.mode === 'n') {
            const text = JSON.stringify([await s.get('dev', 'self'), (await s.list('peer')).map(x => x.value)]);
            ok(!/"w":/.test(text), 'umhüllter Schlüssel übrig');
            const keys = [];
            (await raw(await acctOf(u))).forEach(r => flatten(r.value, [], keys));
            ok(keys.every(k => !k.usages.includes('unwrapKey')), 'KEK übrig');
            ok([...ops.values()].some(l => l.includes('rec:dev') && l.includes('rec:peer') && l.includes('ctl:current')), 'eine Transaktion: ' + JSON.stringify([...ops.values()]));
            await code(() => other.get('dev', 'self'), 'locked', 'alter Tab');
            await until(async () => told.length > 0, 'alter Tab erfährt es');
        }
        s.close(); other.close();
    });

    t('WebKit-Verlust: ein als „null“ gelesener Datensatz bricht die Liste nicht ab', async () => {
        const { u, s } = await fresh();
        await s.setup({ dev: {} });
        await s.tx(async x => { x.put('peer', 'a', 1); x.put('peer', 'b', 2); });
        const db = (await raw(await acctOf(u))).filter(r => r.store === 'rec' && r.key[1] === 'peer');
        await rawWrite(db[0].key, () => undefined);
        const l = await s.list('peer');
        eq([l.length, l.damaged.length], [1, 1]);
        s.close();
    });

    t('Sitzungen verwerfen: eks bleibt, „hello“ vorgemerkt bis gesendet, Ausgang kommt zurück; Mindestabstand', async () => {
        const { u, s } = await fresh();
        await s.setup({ dev: { eks: { a: [1, 2] } }, hello: [{ person: 'usr_z', device: 'zz' }] });
        await s.tx(async x => {
            x.put('peer', 'usr_b|d1', 1); x.put('peer', 'usr_b|d2', 1); x.put('peer', 'usr_c|d3', 1);
            await x.outbox({ to: 'usr_b', device: 'd1', body: 'b' }); await x.outbox({ to: 'usr_c', device: 'd3', body: 'c' });
        });
        const names = async st => st.tx(async x => (await x.hellos()).map(h => h.person + '|' + h.device));
        const r = await s.tx(x => x.dropSessions('usr_b'));
        eq([r.peers, r.outbox.map(e => e.body)], [['usr_b|d1', 'usr_b|d2'], ['b']]);
        eq([(await s.list('peer')).map(x => x.id), (await s.list('outbox')).map(x => x.value.body), await s.get('dev', 'self')], [['usr_c|d3'], ['c'], { eks: { a: [1, 2] } }]);
        s.close();
        const s2 = await open({ uid: u });
        eq(await names(s2), ['usr_b|d1', 'usr_b|d2', 'usr_z|zz'], 'nach dem Neuladen noch vorgemerkt');
        await code(() => s2.tx(async x => { x.helloDone('usr_b', 'd1'); await x.outbox({ to: 'usr_b', device: 'd1', body: 'x'.repeat(30001) }); }), 'long');
        eq((await names(s2)).length, 3, 'nicht im Ausgang → bleibt vorgemerkt');
        await s2.tx(async x => { x.helloDone('usr_b', 'd1'); await x.outbox({ to: 'usr_b', device: 'd1', body: 'hello' }); });
        eq(await names(s2), ['usr_b|d2', 'usr_z|zz']);
        eq([await s2.tx(x => x.hello('usr_b', 'd1', 6 * 3600000)), (await names(s2)).length], [false, 2], 'höchstens alle 6 Stunden');
        eq([await s2.tx(x => x.hello('usr_b', 'd1')), (await names(s2)).length], [true, 3], 'ohne Abstand (Wieder-Annehmen)');
        eq((await s2.tx(x => x.dropSessions())).peers, ['usr_c|d3'], 'alle');
        eq([(await names(s2)).length, (await s2.list('outbox')).length], [4, 0]);
        eq(await St.bodyHash('abc'), await C.sha256hex('abc'));
        await code(() => St.bodyHash('x'.repeat(30001)), 'long');
        s2.close();
    });

    window.StoreSuite = {
        ok, eq, code, uid, raw,
        async run(filter) {
            const out = [];
            for (const [name, fn] of tests) {
                if (filter && !name.includes(filter)) continue;
                try { await Promise.race([fn(), sleep(60000).then(() => { throw new Error('Zeitablauf'); })]); out.push('ok   ' + name); }
                catch (e) { out.push('FAIL ' + name + ' – ' + (e && e.message)); }
            }
            return out;
        },
    };
}());
