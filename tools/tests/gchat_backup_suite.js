// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B6 – Seiten-Teil der Browser-Prüfungen der Sicherung (geladen von gchat_backup_browser.js). Alle Daten sind erfunden.
'use strict';
(function () {
    const C = window.GcE2ECore, P = window.GChatProto, St = window.GChatStore, B = window.GChatBackup;
    const never = () => new Promise(() => {});
    const T = window.T = { hang: '', reached: '', published: [], states: [], world: '' };

    /** Netz zur Schein-Webseite des Testlaufs; Fehlerform wie in der Schnittstelle beschrieben */
    const net = {
        async call(action, data) {
            const r = await fetch('/api/' + action + '?w=' + T.world, { method: 'POST', body: JSON.stringify(data) });
            const j = await r.json();
            if (!r.ok) throw Object.assign(new Error(j.error || 'x'), { code: j.code, ver: j.ver, retry: r.status === 429 || r.status >= 500 });
            return j;
        },
    };
    const targets = pins => Object.keys(pins).filter(k => pins[k].state !== 'rejected').map(k => ({ person: k.split('|')[0], device: k.split('|')[1] }));

    T.open = async (uid, world, forceWrap, extra) => {
        T.world = world;
        window.s = await St.open({ uid, confirmedAt: Date.now(), forceWrap: !!forceWrap, unlock: true });
        window.bk = B.create(Object.assign({
            store: s, net,
            helloTargets: async pins => { if (T.hang === 'targets') { T.reached = 'targets'; await never(); } T.reached = 'targets-done'; return targets(pins); },
            publish: async (body, more) => {
                if (T.hang === 'publish-before') { T.reached = 'publish-before'; await never(); }
                await net.call('publish', Object.assign({}, body, more));
                if (T.hang === 'publish-after') { T.reached = 'publish-after'; await never(); }
            },
            onState: r => T.states.push({ state: r.state, ver: r.ver, code: r.error && r.error.code }),
        }, extra || {}));
        return s.keys.mode;
    };
    /** Fehler als Wert: { code, message, problems } */
    T.run = fn => Promise.resolve().then(fn).then(v => ({ v }), e => ({ code: e.code || e.name, message: e.message, problems: e.problems }));

    T.pin = (n, extra) => Object.assign({ ik_sig: C.b64(new Uint8Array(32).fill(n)), ik_dh: C.b64(new Uint8Array(32).fill(n + 1)), seit: 1, wie: 'tofu' }, extra || {});
    /** Vertrauensliste, erlaubte Schlüssel – und alles, was NIE in die Sicherung darf */
    T.plant = async () => {
        await s.tx(async t => {
            t.put('pin', 'usr_bob|00112233445566aa', T.pin(1));
            t.put('pin', 'usr_bob|00112233445566bb', T.pin(3, { wie: 'user' }));
            t.put('pin', 'usr_eve|00112233445566cc', T.pin(5, { state: 'rejected' }));
            t.put('peer', 'usr_bob|00112233445566aa', { marke: 'SITZUNG-GEHEIM' });
            t.put('meta', 'sonstiges', 'META-GEHEIM');
            await t.outbox({ to: 'usr_bob', device: '00112233445566aa', body: 'AUSGANG-GEHEIM' });
            await t.inbox({ type: 'rkey', from: 'usr_bob', device: 'd', data: 'EINGANG-GEHEIM' });
            t.message('usr_bob', { id: 'm1', at: 5, text: 'VERLAUF-GEHEIM' });
        });
        const m = s.module;
        await m.put('rc_read:raum1', { k: 'RAUM-ERLAUBT' });
        await m.put('al_album1', { k: 'ALBUM-ERLAUBT' });
        await m.put('rcsend:raum1', 'SENDEKETTE-GEHEIM');
        await m.put('rcsend:index', 'SENDEINDEX-GEHEIM');
        await m.put('rc_new', 'MERKLISTE-GEHEIM');
    };
    /** Stand des Speichers – ohne private Schlüssel */
    T.state = async () => {
        const dev = await s.get('dev', 'self');
        const obj = async sp => Object.fromEntries((await s.list(sp)).map(x => [x.id, x.value]));
        const out = {
            setUp: !!dev, pins: await obj('pin'), kv: await obj('kv'), hellos: (await s.list('hello')).filter(x => x.value.open).map(x => x.id).sort(),
            peers: (await s.list('peer')).length, outbox: (await s.list('outbox')).length, msgs: (await s.list('msg')).length, trust: await s.trust(), instance: await s.instance(),
        };
        if (dev) {
            const b = dev.backup;
            Object.assign(out, {
                ik_dh: dev.idDh.pub, ik_sig: dev.idSig.pub, device: await P.deviceId(dev.idSig.pub), spk: dev.spk.id, spkPub: dev.spk.pub,
                opks: Object.keys(dev.opks).map(Number).sort((a, c) => a - c), pending: dev.pendingOpks.length, publishReset: !!dev.publishReset, restored: !!dev.restored,
                backup: b ? { ver: b.ver, rev: b.rev, off: b.off, next: !!b.next, kdExtractable: b.kd.extractable } : null,
                extractable: [dev.idDh.priv, dev.idSig.priv].filter(k => k && k.extractable === true).length,
            });
        }
        return out;
    };
    /** rechnet der (nicht auslesbare) Identitätsschlüssel wie das Original? DH mit festem Gegenüber + Signatur gegen ik_sig */
    T.proveKeys = async peerPub => {
        const dev = await s.get('dev', 'self'), data = C.utf8('probe');
        const dh = C.hex(await s.keys.dh(dev.idDh.priv, C.unb64(peerPub, 32)));
        const ok = await C.verify(dev.idSig.pub, data, C.b64(await C.sign(dev.idSig.priv, data)));
        let exported = 0;
        for (const k of [dev.idDh.priv, dev.idSig.priv]) if (k.type) { try { await crypto.subtle.exportKey('pkcs8', k); exported++; } catch (e) { /* so soll es */ } }
        return { dh, ok, exported };
    };
    T.peer = async () => (await P.webKeys.gen()).pub;
    T.raw = () => new Promise((res, rej) => {
        const r = indexedDB.open('gchat');
        r.onsuccess = () => {
            const out = [], tx = r.result.transaction(['ctl', 'rec'], 'readonly');
            for (const n of ['ctl', 'rec']) tx.objectStore(n).openCursor().onsuccess = ev => {
                const c = ev.target.result;
                if (!c) return;
                out.push(JSON.stringify(c.value, (k, v) => (v instanceof Uint8Array ? Array.from(v, x => String.fromCharCode(x)).join('') : v)) + JSON.stringify(c.key));
                c.continue();
            };
            tx.oncomplete = () => { r.result.close(); res(out.join('\n')); };
            tx.onerror = () => rej(tx.error);
        };
        r.onerror = () => rej(r.error);
    });
}());
