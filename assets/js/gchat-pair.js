/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B8 – Kopplung des Browser-Chats mit der App VRC Nexus („nexus-pair-v1“, Plan 5.2), ohne Oberfläche.
 * Eigene Umsetzung; Gegenstück apps/vrc-nexus/backend/chatpair.js (eigener Code GhostNode), gemeinsame Vektoren
 * tools/tests/fixtures/chat-e2e/pair.json. Vorher laden: gc-e2ecore.js, gchat-proto.js, gchat-store.js, gchat-trust.js, gchat-core.js,
 * gchat-backup.js.
 *
 * Richtung: Die App zeigt Code und QR, dieser Browser bekommt den Code (getippt oder aus der Adresse „#k=…“), zeigt die sechsstellige Zahl,
 * und die Person tippt sie IN DER APP ein. Nur dann schickt die App Zertifikat und Vertrauensliste (m4).
 *
 *   pid = hex(HKDF(S, 32×0, "nexus-pair-v1|pid", 16))          Km = HKDF(S, 32×0, "nexus-pair-v1|mac", 32)
 *   Nachricht i = { b: Base64(JSON), mac: Base64(HMAC(Km, "nexus-pair-v1|m<i>|" + pid + "|" + b)) }
 *   th = SHA-256("nexus-pair-v1|t|" + b1 + "|" + b2 + "|" + b3)
 *   Kab ‖ Kba ‖ Ks = HKDF(X25519(eA, eB), Salz = Km, "nexus-pair-v1|key|" + hex(th), 96)       Zahl = uint40BE(Ks[0..5]) mod 10^6
 *
 * REGEL (strenge Form): m1, m2 und m3 dürfen kein einziges freies Byte haben. Ihr „b“ muss genau Base64(JSON.stringify) der Felder aus Plan 5.2
 * in deren Reihenfolge sein, mit richtigen Typen und kanonischem Base64 fester Länge. Die Zahl hängt an b1–b3 und cb bindet nur die BYTES von
 * eB und nB: ein frei wählbarer Rest ließe sich durchprobieren, bis die Zahl passt. Der Browser prüft so m2, die App m1 und m3.
 * Eine neue Kopplung hebt ein früheres „abgelehnt“ für das Gerät der App bewusst auf (die Person hat die Zahl eben selbst bestätigt).
 *
 * ---------------------------------------------------------------- Schnittstelle für die Oberfläche
 *   GChatPair.normalizeCode(text) → 20 Zeichen oder ''        (Trennstriche, Leerzeichen, klein, O/I/L erlaubt)
 *   GChatPair.takeCode(location, history) → Code oder ''      liest „#k=…“ und entfernt es SOFORT aus der Adresse (auch ungültige)
 *       Auf der Chat-Adresse ohne Sitzung merkt gchat-start.js (B10) den Teil hinter „#“, nimmt ihn aus der Adresse und hängt ihn nach der
 *       Anmeldung unverändert wieder als „#k=…“ an – takeCode läuft also erst danach, auf der Chat-Seite.
 *   GChatPair.create({ store, chat, net, onState?, name?, shared?, backup?, now?, pollMs? }) → pair
 *       store = offene GChatStore-Instanz, chat = GChatCore.create(...) darauf, net = dieselbe wie im Chat
 *       backup?: async (fehler) → { bk, secret, kind: 'code'|'password', names?, name? } | null
 *           Frage „Sicherung anlegen?“ – nur, wenn in diesem Browser noch kein Gerät eingerichtet ist; VOR der ersten Nachricht an die App
 *           (Schritt noch nicht 'connect'), damit ohne Sicherung nie auslesbare Schlüssel entstehen. null = ohne. Die 3 Minuten laufen mit.
 *           fehler = Ergebnis des vorigen Versuchs (z. B. code 'weak' mit problems) → noch einmal fragen. bk = GChatBackup.create(...) zum selben store.
 *           Danach bk.resume() / bk.changed() wie gewohnt. Ohne diese Funktion lässt sich die Sicherung erst nach „neu einrichten“ anlegen.
 *       onState(z): z = { step, expires_in?, number?, error?, code?, result? }
 *           step 'connect' (warte auf die App) → 'number' (z.number = „123456“: in der App eintippen) → 'install' → 'done' | 'error' | 'cancelled'
 *           result bei 'done': { published, confirmed, backup, history, clashes: [Personen] } – published false = meldet sich beim nächsten
 *           Abruf an; confirmed false = die App hat die Rückmeldung nicht mehr bekommen (sie erkennt das Gerät am Zertifikat)
 *   pair.run(code) → Promise<letzter Zustand>   (lehnt nie ab; einmal je Instanz – neuer Versuch = neuer Code, neue Instanz)
 *   pair.cancel() → bool   false = die Übernahme läuft schon und wird beendet
 *
 * Die Seite zeigt: „Koppeln nur, wenn du gerade selbst in der App einen Code erzeugt hast.“ Neuladen bricht ab (nichts wurde gespeichert).
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(root, require('./gc-e2ecore.js'), require('./gchat-proto.js'), require('./gchat-trust.js'), require('./gchat-backup.js'))
        : factory(root, root.GcE2ECore, root.GChatProto, root.GChatTrust, root.GChatBackup);
    if (node) module.exports = api; else root.GChatPair = api;
}(typeof self !== 'undefined' ? self : this, function (root, C, P, T, B) {
    'use strict';

    const NS = 'nexus-pair-v1', TTL_MS = 180000, POLL_MS = 1500, MSG_MAX = 16384, M4_MAX = 524288;
    const HISTORY_MAX = 5000, PEOPLE_MAX = 5000;
    const PERSON = /^(?:usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/, DEV = /^[0-9a-f]{16}$/, MSG_ID = /^[0-9A-Za-z_-]{1,40}$/;
    const ZERO = new Uint8Array(32);
    const TEXT = {
        code: 'Das ist kein gültiger Code (20 Zeichen).',
        used: 'Dieser Code wurde schon benutzt. Erzeuge in der App einen neuen.',
        gone: 'Diesen Code gibt es nicht (mehr). Erzeuge in der App einen neuen.',
        expired: 'Der Code ist abgelaufen. Erzeuge in der App einen neuen.',
        mac: 'Die Antwort passt nicht zu diesem Code. Zur Sicherheit wurde abgebrochen.',
        cert: 'Die Bestätigung der App ist ungültig. Zur Sicherheit wurde nichts übernommen.',
        exists: 'In diesem Browser wurde inzwischen ein anderes Gerät eingerichtet. Bitte neu koppeln.',
        net: 'Die Webseite ist gerade nicht erreichbar.',
        failed: 'Die Kopplung ist fehlgeschlagen.',
    };
    const fail = (code, text) => { const e = new C.GcError(text || TEXT[code] || TEXT.failed, code); e.retry = false; return e; };
    const obj = o => !!o && typeof o === 'object' && !Array.isArray(o);
    const str = v => (typeof v === 'string' ? v : '');
    const int = v => (Number.isSafeInteger(v) && v > 0 ? v : 0);
    const bytes = (s, n) => { const b = C.unb64(s, n); return b && b.length === n && C.b64(b) === s ? b : null; };

    function normalizeCode(text) {
        const s = String(text || '').toUpperCase().replace(/[\s-]/g, '').replace(/O/g, '0').replace(/[IL]/g, '1');
        return /^[0-9A-HJKMNP-TV-Z]{20}$/.test(s) ? s : '';
    }
    function takeCode(location, history) {
        const m = /^#k=(.*)$/.exec(str(location && location.hash));
        if (!m) return '';
        history.replaceState(history.state, '', location.pathname + (location.search || ''));
        return normalizeCode(m[1]);
    }
    async function keys(code) {
        const s = C.utf8(code);
        return { pid: C.hex(await C.hkdf(s, ZERO, NS + '|pid', 16)), km: await C.hkdf(s, ZERO, NS + '|mac', 32) };
    }
    const macOf = (km, i, pid, b) => C.hmac(km, C.utf8(NS + '|m' + i + '|' + pid + '|' + b));
    async function wrap(km, i, pid, o) {
        const b = C.b64(C.utf8(JSON.stringify(o)));
        return JSON.stringify({ b, mac: C.b64(await macOf(km, i, pid, b)) });
    }
    /** → { b, obj }; alles Unpassende ist 'mac' */
    async function unwrap(km, i, pid, msg) {
        try {
            if (typeof msg !== 'string' || msg.length > (i === 4 ? M4_MAX : MSG_MAX)) throw 0;
            const m = JSON.parse(msg), mac = bytes(m.mac, 32), want = await macOf(km, i, pid, str(m.b));
            let diff = mac ? 0 : 1;
            for (let k = 0; mac && k < 32; k++) diff |= mac[k] ^ want[k];
            if (diff) throw 0;
            const o = JSON.parse(C.text(C.unb64(m.b)));
            if (!obj(o) || o.v !== 1) throw 0;
            return { b: m.b, obj: o };
        } catch (e) { throw fail('mac'); }
    }
    /** die eine erlaubte Schreibweise einer Nachricht 1–3 (bekannte Felder, feste Reihenfolge, richtige Typen) – sonst null */
    function canonical(step, x) {
        const key = v => !!bytes(v, 32), text = (v, max) => typeof v === 'string' && v.length <= max;
        if (step === 3) return key(x.eb) && key(x.nb) ? { v: 1, eb: x.eb, nb: x.nb } : null;
        const s = x.spk;
        if (!text(x.uid, 64) || !key(x.ik_dh) || !key(x.ik_sig) || !s || !Number.isSafeInteger(s.id) || s.id < 0 || !key(s.pub) || !bytes(s.sig, 64) || !text(x.name, 120)) return null;
        const head = { v: 1, uid: x.uid, ik_dh: x.ik_dh, ik_sig: x.ik_sig, spk: { id: s.id, pub: s.pub, sig: s.sig }, name: x.name };
        if (step === 1) return key(x.cb) ? Object.assign(head, { cb: x.cb }) : null;
        return key(x.ea) && key(x.na) ? Object.assign(head, { ea: x.ea, na: x.na }) : null;
    }
    /** m = Ergebnis von unwrap(): genau diese Bytes und keine anderen, sonst 'mac' */
    function strict(step, m) {
        const o = canonical(step, m.obj);
        if (!o || m.b !== C.b64(C.utf8(JSON.stringify(o)))) throw fail('mac');
        return o;
    }
    const commit = async (eb, nb) => C.b64(await C.sha256(C.concat(C.utf8(NS + '|cb'), eb, nb)));
    async function derive(shared, km, b1, b2, b3) {
        const th = await C.sha256(C.utf8(NS + '|t|' + b1 + '|' + b2 + '|' + b3));
        const o = await C.hkdf(shared, km, NS + '|key|' + C.hex(th), 96), ks = o.slice(64, 96);
        let n = 0;
        for (let i = 0; i < 5; i++) n = n * 256 + ks[i];
        return { th, kab: o.slice(0, 32), kba: o.slice(32, 64), ks, number: String(n % 1000000).padStart(6, '0') };
    }
    const aad = (step, pid) => NS + '|m' + step + '|' + pid;
    async function seal(key, step, pid, o, iv) {
        iv = iv || C.random(12);
        return { v: 1, iv: C.b64(iv), ct: C.b64(await C.seal(key, iv, aad(step, pid), C.utf8(JSON.stringify(o)))) };
    }
    async function open(key, step, pid, body) {
        const iv = bytes(body && body.iv, 12), ct = iv && C.unb64(str(body.ct));
        if (!ct) throw fail('mac');
        try { return JSON.parse(C.text(await C.open(key, iv, aad(step, pid), ct))); } catch (e) { throw fail('mac'); }
    }

    // ---------------------------------------------------------------- Übernommenes streng prüfen
    async function pinRecord(r) {
        if (!obj(r) || !obj(r.dev)) return null;
        const dev = {};
        for (const [id, p] of Object.entries(r.dev)) {
            if (!DEV.test(id) || !obj(p) || !bytes(p.ik_sig, 32) || !['ok', 'new', 'no'].includes(p.st) || !['tofu', 'cert', 'pair', 'user', 'rev'].includes(p.how)) continue;
            if ((await P.deviceId(p.ik_sig)) !== id) continue;
            dev[id] = Object.assign({ ik_sig: p.ik_sig, ik_dh: bytes(p.ik_dh, 32) ? p.ik_dh : '', st: p.st, how: p.how, at: int(p.at) }, DEV.test(str(p.by)) ? { by: p.by } : {});
        }
        return Object.assign({ v: 1, verified: r.verified === true, dev }, r.renew === true ? { renew: true } : {});
    }
    function historyOf(h, me, now) {
        const out = [];
        for (const [conv, list] of Object.entries(obj(h) ? h : {})) {
            if (!PERSON.test(conv) || conv === me || !Array.isArray(list)) continue;
            for (const x of list) {
                if (out.length >= HISTORY_MAX || !obj(x) || !MSG_ID.test(str(x.id)) || !str(x.text) || !int(x.at)) continue;
                const m = { id: x.id, me: x.me === true, text: C.cut(x.text, 4000), at: Math.min(x.at, now) };
                if (obj(x.reply)) m.reply = { id: str(x.reply.id).slice(0, 40), text: C.cut(str(x.reply.text), 140), me: !!x.reply.me };
                if (int(x.edited)) m.edited = x.edited;
                out.push([conv, m]);
            }
        }
        return out;
    }
    const groupsOf = g => (Array.isArray(g) ? g : []).slice(0, 200).filter(x => obj(x) && /^[0-9a-f]{16}$/.test(str(x.id)) && Array.isArray(x.members))
        .map(x => ({ id: x.id, name: C.cut(str(x.name), 40), admin: str(x.admin).toLowerCase(), members: x.members.slice(0, 50).map(u => str(u).toLowerCase()).filter(u => PERSON.test(u)) }));

    function create(opts) {
        const o = opts || {}, store = o.store, chat = o.chat, net = o.net, now = o.now || (() => Date.now()), pollMs = o.pollMs || POLL_MS;
        if (!store || !chat || !net || typeof net.call !== 'function') throw fail('failed');
        const me = store.uid;
        let used = false, stopped = false, installing = false, wake = null, last = { step: 'idle' }, deadline = 0;
        const emit = z => {
            last = Object.assign({ expires_in: Math.max(0, Math.ceil((deadline - now()) / 1000)) }, z);
            if (o.onState) { try { o.onState(last); } catch (e) { /* Anzeige */ } }
            return last;
        };
        const alive = () => { if (stopped) throw fail('cancelled', 'Abgebrochen.'); if (now() >= deadline) throw fail('expired'); };
        const sleep = () => new Promise(r => { const t = setTimeout(r, pollMs); wake = () => { clearTimeout(t); r(); }; });
        /** Aufruf beim Server, bei Netzfehlern bis zum Ablauf wiederholt (die Kopplungs-Schritte vertragen Wiederholung) */
        async function call(action, data) {
            for (;;) {
                alive();
                try { return await net.call(action, data); }
                catch (e) {
                    if (e.code === 'used' || e.code === 'gone' || e.code === 'expired') throw fail(e.code);
                    if (!(e.net || e.retry)) throw e;
                    await sleep();
                }
            }
        }
        async function waitFor(pid, step) {
            for (;;) {
                const r = await call('pair_get', { pid });
                const m = r && r.msgs && r.msgs[String(step)];
                if (m) return m;
                await sleep();
            }
        }
        const locked = fn => root.navigator.locks.request('gchat-core:' + me, () => Promise.resolve().then(fn).then(v => ({ v }), e => ({ e }))).then(r => { if ('e' in r) throw r.e; return r.v; });
        /** Ed25519-Schlüssel nicht auslesbar neu laden (das auslesbare Paar ist nur für die Sicherung da) – umhüllen und auspacken wie
         *  adoptKey in gchat-store.js, der private Schlüssel liegt dabei nie als Bytes im Skript */
        async function sealKey(key) {
            const s = root.crypto.subtle, once = await s.generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']), alg = { name: 'AES-GCM', iv: C.random(12) };
            return s.unwrapKey('pkcs8', await s.wrapKey('pkcs8', key, once, alg), once, alg, { name: 'Ed25519' }, false, ['sign']);
        }
        /** die Frage nach der Sicherung; ein zu schwaches Passwort wird gleich hier noch einmal erfragt */
        async function askBackup() {
            let choice = await o.backup(null);
            while (choice && choice.kind === 'password') {
                const check = B.checkPassword(choice.secret, { names: choice.names });
                if (check.ok) break;
                const e = fail('weak', 'Das Passwort ist zu schwach.');
                e.problems = check.problems;
                alive();
                choice = await o.backup(e);
            }
            alive();
            return choice || null;
        }
        /** das eigene Gerät: das vorhandene, sonst ein neues, das erst nach m4 gespeichert wird */
        async function ownDevice() {
            const rec = await store.get('dev', 'self');
            if (rec) return { rec, core: rec.core, id: rec.id };
            let identity, pair = null;
            const choice = o.backup ? await askBackup() : null;
            if (choice) {
                const x = await P.newBackupPair('X25519'), s = await P.newBackupPair('Ed25519');
                identity = { idDh: { pub: x.pub, priv: await store.keys.adopt(x.priv) }, idSig: { pub: s.pub, priv: await sealKey(s.priv) } };
                pair = { x, s };
            }
            const core = await P.newDevice({ keys: store.keys, identity, randomIds: true, now: now() });
            return { rec: null, core, pair, choice, id: await P.deviceId(core.idSig.pub) };
        }

        /** m4: alles prüfen, bevor irgendetwas gespeichert wird */
        async function check(plain, mine, app) {
            if (!obj(plain) || plain.v !== 1 || !obj(plain.cert) || plain.cert.by !== app.id) throw fail('cert');
            if (!(await T.verifyCert(me, app.ik_sig, { ik_sig: mine.core.idSig.pub, ik_dh: mine.core.idDh.pub }, plain.cert))) throw fail('cert');
            const pins = {};
            for (const [who, r] of Object.entries(obj(plain.pins) ? plain.pins : {}).slice(0, PEOPLE_MAX)) {
                if (!PERSON.test(who) || who === me) continue;
                const p = await pinRecord(r);
                if (p) pins[who] = p;
            }
            const own = (await pinRecord(plain.own)) || { v: 1, verified: false, dev: {} };
            delete own.dev[mine.id];
            pins[me] = own;
            return { cert: { by: plain.cert.by, sig: plain.cert.sig, at: plain.cert.at }, pins, history: historyOf(plain.history, me, now()), groups: groupsOf(plain.groups) };
        }
        /** mit dem Vorhandenen zusammenführen (je Gerät gilt die strengere Entscheidung); das eben gekoppelte Gerät der App ist bestätigt */
        async function merge(t, data, app, clashes) {
            const out = {};
            for (const [who, incoming] of Object.entries(data.pins)) {
                const mine = await t.get('pin', who);
                let pin = incoming;
                if (mine) { const r = B.strictPin(mine, incoming); pin = r.pin; if (r.clash) clashes.push(who); }
                if (who === me) pin.dev[app.id] = { ik_sig: app.ik_sig, ik_dh: app.ik_dh, st: 'ok', how: 'pair', at: now() };
                out[who] = pin;
                t.put('pin', who, pin);
            }
            return out;
        }
        async function install(data, mine, app, choice) {
            const clashes = [], result = { published: true, confirmed: false, backup: '', history: 0, clashes };
            await locked(async () => {
                const rec = await store.get('dev', 'self');
                if (rec ? rec.core.idSig.pub !== mine.core.idSig.pub : !!mine.rec) throw fail('exists');
                await store.tx(async t => { await merge(t, data, app, clashes); });
                if (!rec) {
                    const record = Object.assign({ v: 1, core: mine.core, id: mine.id, published: 0, dirty: true, cert: data.cert }, o.shared ? { shared: true } : {});
                    // vor dem Einrichten noch einmal prüfen: ein anderer Tab (auch die Sicherung) könnte schneller gewesen sein
                    if (await store.isSetUp()) throw fail('exists');
                    if (choice) result.backup = await withBackup(choice, mine, record);
                    else {
                        const pins = Object.fromEntries((await store.list('pin')).map(x => [x.id, x.value]));
                        await store.setup({ dev: record, pins, keep: true });
                    }
                }
                await store.tx(async t => {
                    for (const [conv, m] of data.history) {
                        if (await t.has('mid', conv + '|' + m.id)) continue;
                        t.put('mid', conv + '|' + m.id, { at: m.at });
                        t.message(conv, m);
                        result.history++;
                    }
                    t.put('meta', 'groups', data.groups);
                });
                try {
                    if (rec) await chat.setCert(data.cert); else await chat.publish();
                } catch (e) {
                    if (!(e.retry || e.net)) throw e;
                    result.published = false;
                }
            });
            return result;
        }
        async function withBackup(choice, mine, record) {
            let c = choice;
            for (;;) {
                try {
                    const r = await c.bk.create({ secret: c.secret, kind: c.kind, names: c.names, name: c.name, prepared: { x: mine.pair.x, s: mine.pair.s, record } });
                    return r.uploaded ? 'saved' : 'pending';
                } catch (e) {
                    if (e.code !== 'weak' && e.code !== 'args') throw e;
                    c = await o.backup(e);
                    if (!c) {
                        const pins = Object.fromEntries((await store.list('pin')).map(x => [x.id, x.value]));
                        await store.setup({ dev: record, pins, keep: true });
                        return '';
                    }
                }
            }
        }

        async function steps(code) {
            const { pid, km } = await keys(code);
            const mine = await ownDevice();
            emit({ step: 'connect' });
            const eph = await C.newPair('X25519', ['deriveBits']);
            const eb = new Uint8Array(await root.crypto.subtle.exportKey('raw', eph.publicKey)), nb = C.random(32), core = mine.core;
            const m1 = await wrap(km, 1, pid, { v: 1, uid: me, ik_dh: core.idDh.pub, ik_sig: core.idSig.pub, spk: { id: core.spk.id, pub: core.spk.pub, sig: core.spk.sig },
                name: C.cut(str(o.name) || 'Browser', 60), cb: await commit(eb, nb) });
            await call('pair_put', { pid, step: 1, msg: m1 });
            const m2 = await unwrap(km, 2, pid, await waitFor(pid, 2)), x = strict(2, m2), ea = bytes(x.ea, 32);
            if (x.uid.toLowerCase() !== me.toLowerCase() || !(await P.verifySpk(x))) throw fail('mac');
            const app = { id: await P.deviceId(x.ik_sig), ik_sig: x.ik_sig, ik_dh: x.ik_dh };
            if (app.id === mine.id || C.crashy(ea)) throw fail('mac');
            const m3 = await wrap(km, 3, pid, { v: 1, eb: C.b64(eb), nb: C.b64(nb) });
            await call('pair_put', { pid, step: 3, msg: m3 });
            const shared = await P.webKeys.dh(eph.privateKey, ea);
            if (shared.every(v => v === 0)) throw fail('mac');
            const k = await derive(shared, km, JSON.parse(m1).b, m2.b, JSON.parse(m3).b);
            emit({ step: 'number', number: k.number });
            const m4 = await unwrap(km, 4, pid, await waitFor(pid, 4));
            const data = await check(await open(k.kab, 4, pid, m4.obj), mine, app);
            alive();
            installing = true;
            emit({ step: 'install' });
            const result = await install(data, mine, app, mine.choice || null);
            mine.pair = null;
            // erst jetzt die Rückmeldung; ist die Zeile schon weg (lange überlegt), erkennt die App das Gerät am Zertifikat
            try { await net.call('pair_put', { pid, step: 5, msg: await wrap(km, 5, pid, await seal(k.kba, 5, pid, { ok: 1 })) }); result.confirmed = true; }
            catch (e) { /* nicht schlimm */ }
            if (result.published) { try { await chat.ownDevices(); await chat.poll(); } catch (e) { /* beim nächsten Abruf */ } }
            return result;
        }

        return {
            async run(input) {
                if (used) return emit({ step: 'error', code: 'used', error: TEXT.used });
                const code = normalizeCode(input);
                if (!code) return emit({ step: 'error', code: 'code', error: TEXT.code });
                used = true;
                deadline = now() + TTL_MS;
                try { return emit({ step: 'done', result: await steps(code) }); }
                catch (e) {
                    if (e.code === 'cancelled') return emit({ step: 'cancelled' });
                    const known = e instanceof C.GcError || !!e.code || !!e.status;
                    return emit({ step: 'error', code: e.net ? 'net' : known ? e.code : 'failed', error: known || e.net ? e.message : TEXT.failed });
                }
            },
            cancel() {
                if (installing) return false;
                stopped = true;
                if (wake) wake();
                return true;
            },
            state: () => last,
        };
    }

    return { create, normalizeCode, takeCode, keys, wrap, unwrap, strict, commit, derive, seal, open, pinRecord, TTL_MS, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
