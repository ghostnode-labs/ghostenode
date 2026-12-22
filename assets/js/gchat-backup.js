/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B6 – verschlüsselte Sicherung „GCB1“ des Browser-Chats. Eigene Umsetzung, nur WebCrypto und scrypt (gn-scrypt.js).
 * Vorher laden: gc-e2ecore.js, gchat-proto.js, gn-scrypt.js (dazu gchat-store.js für den Speicher, der übergeben wird).
 * Keine Oberfläche, kein Netz, kein Chat-Ablauf: beides wird eingespritzt.
 *
 * Format (binär; zum Server als Base64):
 *   Kopf 41 Byte: "GCB1" | logN | r | p | art (1 = eigenes Passwort, 2 = Code) | flags = 0 | salz(16) | device_id(8) | erstellt u64BE Sekunden
 *   iv(12) | wrap(idDh PKCS#8) (48+16)   AAD = Kopf ‖ "dh"
 *   iv(12) | wrap(idSig PKCS#8) (48+16)  AAD = Kopf ‖ "sig"
 *   iv(12) | AES-GCM(JSON, mit Leerzeichen auf Vielfache von 4096 Byte) + 16    AAD = Kopf ‖ "data"
 * JSON: { v:1, uid, device, ik_dh, ik_sig, name, rev, at, pins, kv, prefs } – nie Sitzungen, Pre-Keys, rcsend:*, Verlauf oder Passwort.
 * KB = scrypt(NFKC(Passwort bzw. Code), Salz) → HKDF-SHA256(Salz = Kopf) → Kw („gcb1|wrap“) und Kd („gcb1|data“), beide nicht auslesbar.
 * Beim Ändern der Vertrauensliste wird nur der dritte Teil mit neuem IV ersetzt (Kopf, Kd und die umhüllten Schlüssel liegen dafür in dev.backup).
 *
 * ---------------------------------------------------------------- Schnittstelle
 *   GChatBackup.generateCode() → 'XXXX-XXXX-XXXX-XXXX-XXXX-XXXX' (120 Bit) · normalizeCode(text) → 24 Zeichen oder '' · lastGroupOk(code, eingabe)
 *   GChatBackup.checkPassword(passwort, { names?: [Benutzername, Anzeigename] }) → { ok, problems: [deutsche Sätze] }
 *   GChatBackup.header(bytes) → { logN, r, p, kind: 'password'|'code', device, created } (ohne Passwort; wirft wie beim Öffnen)
 *   GChatBackup.create(env) → bk
 *       env = { store, net: { call(aktion, daten) → Promise },
 *               publish?(body, { instance }) → Promise   body = GChatProto.bundle(dev) + reset: true; inst, protos usw. ergänzt der Aufrufer
 *               helloTargets?(pins) → [{ person, device }]  die bestätigten Geräte (B5 entscheidet). Pflicht fürs Einspielen
 *               mergePin?(name, lokal, gesichert) → pin     bei Widerspruch nach gleichzeitiger Änderung (ohne: lokal gilt, Name steht in conflicts)
 *               prefs?() → JSON · onState?(ergebnis) · worker?: false|URL · minGapMs? · now? }
 *       Fehler von net.call: e.code wie die Webseite ('conflict' mit e.ver, 'missing', 'rate', 'limit', 'foreign', 'off', 'locked'), e.retry.
 *
 *   bk.status() → { configured, ver, at, off }                                     ohne Netz
 *   bk.list() → Sicherungen des Kontos (Webseite)
 *   bk.create({ secret, kind: 'code'|'password', names?, name?, replace?, progress?, signal? }) → { device, uploaded, error? }
 *       Neues Gerät MIT Sicherung einrichten (Passwort vorher abfragen). 'exists', wenn schon eingerichtet (replace: true löscht alles Lokale).
 *       uploaded = false: Gerät steht, Hochladen holt bk.refresh() nach. Danach ganz normal „publish“.
 *   bk.restore({ device, secret, progress?, signal? }) → { mode: 'restored'|'merged', device, published, added: { kv, pins }, error? }
 *       Abbruchsicher: bis zur einen Speicher-Transaktion ändert sich nichts. Solange dev.publishReset steht, NICHTS senden → bk.resume().
 *   bk.resume() → { published }      nach jedem Öffnen rufen: holt „publish mit reset“ nach (wiederholbar)
 *       Die „hello“ stehen in store.hellos(); B5/B7 senden sie NACH dem publish. dev.restored = { at } (für „n Nachrichten nicht lesbar“).
 *   bk.probe({ device, secret, progress?, signal? }) → { device, created, at, rev, name, pins, kv, thisDevice }   ändert nichts
 *   bk.changePassword({ oldSecret, newSecret, kind, names?, progress?, signal? }) → { ver }
 *   bk.reconnect({ secret }) → { ver }   nach „password“: Passwort wurde anderswo geändert (gleiches Gerät)
 *   bk.refresh({ force?, recreate? }) → { state: 'none'|'current'|'saved'|'deleted'|'password'|'off', ver?, added?, conflicts? }
 *   bk.changed()   nach Änderungen an Vertrauen oder Raum-/Album-Schlüsseln (und nach dem Öffnen): sichert gebremst (höchstens 1× je Minute,
 *                  40× je Tag). Ergebnis bzw. { state: 'error', error } an onState. bk.stop() beim Sperren/Abmelden.
 *   bk.remove({ device } | { all: true }) → { deleted }
 *
 * Fehler: GcError, code 'password' (falsch – oder Kopf verändert, das lässt sich nicht unterscheiden) | 'damaged' | 'newer' | 'older' |
 *   'toobig' (logN > 18) | 'params' (zu schwach/ungültig) | 'account' | 'device' | 'exists' | 'setup' | 'weak' (e.problems) | 'size' | 'conflict' |
 *   'missing' | 'rate' | 'net' | 'server' | 'foreign' | 'off' | 'locked' | 'memory' | 'worker' | 'aborted' | 'args' – e.retry wie gewohnt.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = node ? factory(require('./gc-e2ecore.js'), require('./gchat-proto.js'), require('./gn-scrypt.js'))
        : factory(root.GcE2ECore, root.GChatProto, root.GnScrypt);
    if (node) module.exports = api; else root.GChatBackup = api;
}(typeof self !== 'undefined' ? self : this, function (C, P, S) {
    'use strict';

    const HEAD = 41, WRAP = 64, PART = 12 + WRAP, BLOCK = 4096, FIXED = HEAD + 2 * PART + 12 + 16;
    const MAX_BYTES = 262144, LOGN_NEW = 17, LOGN_MAX_OPEN = 18, MIN_PASSWORD = 14, MAX_PASSWORD = 1000;
    const MIN_GAP_MS = 60000, DAY_MS = 86400000, AUTO_PER_DAY = 40, RETRY_MS = 5 * 60000, LATER_MS = 3600000;
    const KINDS = { password: 1, code: 2 };
    const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    const KEY = { dh: { name: 'X25519', use: ['deriveBits'] }, sig: { name: 'Ed25519', use: ['sign'] } };

    const TEXT = {
        password: 'Das Passwort bzw. der Code passt nicht zu dieser Sicherung (oder ihr Kopf ist beschädigt).',
        damaged: 'Die Sicherung ist beschädigt und lässt sich nicht verwenden.',
        newer: 'Diese Sicherung stammt aus einer neueren Version. Lade die Seite neu.',
        older: 'Diese Sicherung ist zu alt für diese Version.',
        toobig: 'Diese Sicherung verlangt mehr Arbeitsspeicher, als ein Browser verlässlich hat. Sie lässt sich hier nicht öffnen.',
        params: 'Die Werte der Sicherung sind ungültig oder zu schwach.',
        account: 'Diese Sicherung gehört zu einem anderen Konto.',
        device: 'Diese Sicherung gehört zu einem anderen Gerät.',
        exists: 'In diesem Browser ist schon ein anderes Gerät eingerichtet. Es wird nicht überschrieben.',
        setup: 'In diesem Browser ist noch keine Sicherung eingerichtet.',
        weak: 'Das Passwort ist zu schwach.',
        size: 'Die Sicherung wäre zu groß (höchstens 256 KB). Verlasse nicht mehr benötigte verschlüsselte Räume oder Alben.',
        conflict: 'Die Sicherung wurde gleichzeitig geändert. Bitte noch einmal versuchen.',
        missing: 'Keine Sicherung gefunden.',
        rate: 'Zu oft. Bitte später noch einmal versuchen.',
        net: 'Die Webseite ist gerade nicht erreichbar.',
        server: 'Die Webseite hat die Anfrage abgelehnt.',
        foreign: 'Diese Sicherung gehört zu einem früher verbundenen VRChat-Konto.',
        off: 'Der Browser-Chat ist gerade abgeschaltet.',
        locked: 'Der verschlüsselte Chat ist gesperrt.',
        memory: 'Dieses Gerät hat nicht genug freien Arbeitsspeicher. Schließe andere Tabs und versuche es noch einmal.',
        worker: 'Die Schlüsselableitung lässt sich in diesem Browser nicht starten.',
        aborted: 'Abgebrochen.',
        args: 'Ungültiger Aufruf der Sicherung.',
    };
    const RETRY = { net: 1, rate: 1, conflict: 1, locked: 1, memory: 1, aborted: 1, off: 1 };
    function fail(code, message) { const e = new C.GcError(message || TEXT[code], code); e.retry = !!RETRY[code]; return e; }
    const ours = e => e instanceof C.GcError;

    const subtle = () => globalThis.crypto.subtle;
    const isObj = v => !!v && typeof v === 'object' && !Array.isArray(v);
    const gcm = (iv, aad) => ({ name: 'AES-GCM', iv, additionalData: aad, tagLength: 128 });
    const aadOf = (head, what) => C.concat(head, C.utf8(what));
    /** Reihenfolge der Schlüssel egal: nur so lassen sich zwei Stände vergleichen */
    function stable(v) {
        if (Array.isArray(v)) return '[' + v.map(x => stable(x === undefined ? null : x)).join(',') + ']';
        if (!isObj(v)) return JSON.stringify(v === undefined ? null : v);
        return '{' + Object.keys(v).filter(k => v[k] !== undefined).sort().map(k => JSON.stringify(k) + ':' + stable(v[k])).join(',') + '}';
    }
    const contentHash = c => C.sha256hex(stable({ name: c.name, pins: c.pins, kv: c.kv, prefs: c.prefs }));

    // ---------------------------------------------------------------- Code und Passwort
    function generateCode() {
        const r = C.random(24);   // 256 ist durch 32 teilbar: jedes Zeichen gleich wahrscheinlich
        return Array.from(r, x => CROCKFORD[x & 31]).join('').match(/.{4}/g).join('-');
    }
    function normalizeCode(t) {
        const s = String(t).normalize('NFKC').toUpperCase().replace(/[\s\-‐-―]/g, '').replace(/O/g, '0').replace(/[IL]/g, '1');
        return /^[0-9A-HJKMNP-TV-Z]{24}$/.test(s) ? s : '';
    }
    const lastGroupOk = (code, input) => { const c = normalizeCode(code); return !!c && normalizeCode(c.slice(0, 20) + String(input)) === c; };

    // eine kleine eigene Liste: Grundwörter, die allein oder aneinandergehängt kein Passwort sind
    const COMMON = ['passwort', 'password', 'kennwort', 'geheim', 'hallo', 'hello', 'qwertz', 'qwerty', 'asdf', 'asdfgh', 'yxcvbn', 'willkommen',
        'welcome', 'schatz', 'sonne', 'sommer', 'winter', 'admin', 'login', 'letmein', 'iloveyou', 'ichliebedich', 'dragon', 'monkey', 'master',
        'vrchat', 'nexus', 'ghostnode', 'ghost', 'chat', 'sicherung', 'backup', 'test', 'abc', 'super', 'mein', 'dein', 'liebe', 'schalke', 'bayern',
        'berlin', 'hamburg', 'fussball', 'football', 'computer', 'internet', 'start', 'danke'];
    const letters = s => s.toLowerCase().replace(/[^a-zäöüß]/g, '');
    const onlyCommon = s => {
        if (!s) return true;
        const reach = new Array(s.length + 1).fill(false);
        reach[0] = true;
        for (let i = 0; i < s.length; i++) if (reach[i]) for (const w of COMMON) if (s.startsWith(w, i)) reach[i + w.length] = true;
        return reach[s.length];
    };
    function checkPassword(password, opts) {
        const pw = typeof password === 'string' ? password.normalize('NFKC') : '', low = pw.toLowerCase(), chars = Array.from(pw), problems = [];
        if (chars.length < MIN_PASSWORD) problems.push('Mindestens ' + MIN_PASSWORD + ' Zeichen.');
        if (chars.length > MAX_PASSWORD) problems.push('Höchstens ' + MAX_PASSWORD + ' Zeichen.');
        const names = ['ghostnode'].concat((opts && opts.names) || []).map(n => String(n || '').normalize('NFKC').toLowerCase().trim()).filter(n => n.length >= 3);
        let rest = low;
        for (const n of names) rest = rest.split(n).join('');
        if (names.some(n => low.includes(n)) && Array.from(rest.replace(/[\s\d\p{P}\p{S}]/gu, '')).length < 8) problems.push('Nicht aus deinem Namen oder „GhostNode“ bauen.');
        if (chars.length >= MIN_PASSWORD) {
            let steps = 0;
            for (let i = 1; i < chars.length; i++) if (Math.abs(chars[i].codePointAt(0) - chars[i - 1].codePointAt(0)) <= 1) steps++;
            const repeated = /^(.{1,6}?)\1+.{0,5}$/su.test(low) && /^(.{1,6}?)\1{2,}/su.test(low);
            if (new Set(Array.from(low)).size < 6 || repeated || steps > chars.length * 0.7) problems.push('Zu eintönig: keine Wiederholungen oder Zeichenfolgen wie „123456“.');
            else if (onlyCommon(letters(low))) problems.push('Zu leicht zu erraten: nicht nur häufige Wörter und Zahlen.');
        }
        return { ok: problems.length === 0, problems };
    }
    /** → die Zeichenfolge, aus der abgeleitet wird; prüft die Stärke beim Festlegen */
    function newSecret(secret, kind, names) {
        if (!KINDS[kind] || typeof secret !== 'string') throw fail('args');
        if (kind === 'code') {
            const c = normalizeCode(secret);
            if (!c) throw fail('args');
            return c;
        }
        const r = checkPassword(secret, { names });
        if (!r.ok) { const e = fail('weak', TEXT.weak + ' ' + r.problems.join(' ')); e.problems = r.problems; throw e; }
        return secret;
    }

    // ---------------------------------------------------------------- Format
    function makeHead(kind, salt, device, created) {
        const h = new Uint8Array(HEAD);
        h.set(C.utf8('GCB1'), 0); h.set([LOGN_NEW, 8, 1, KINDS[kind], 0], 4); h.set(salt, 9); h.set(C.unhex(device), 25);
        new DataView(h.buffer).setBigUint64(33, BigInt(created));
        return h;
    }
    /** prüft alles, was sich ohne Passwort prüfen lässt – bevor gerechnet wird */
    function parse(bytes) {
        if (!(bytes instanceof Uint8Array) || bytes.length < 5 || C.text(bytes.subarray(0, 3)) !== 'GCB') throw fail('damaged');
        if (bytes[3] !== 0x31) throw fail(bytes[3] > 0x31 && bytes[3] <= 0x39 ? 'newer' : bytes[3] === 0x30 ? 'older' : 'damaged');
        if (bytes.length > MAX_BYTES || bytes.length < FIXED + BLOCK || (bytes.length - FIXED) % BLOCK) throw fail('damaged');
        const logN = bytes[4], r = bytes[5], p = bytes[6], art = bytes[7];
        if (bytes[8] !== 0 || (art !== 1 && art !== 2)) throw fail('newer');
        if (logN < LOGN_NEW || r !== 8 || p < 1 || p > 4) throw fail('params');
        if (logN > LOGN_MAX_OPEN) throw fail('toobig');
        const at = i => ({ iv: bytes.slice(i, i + 12), data: bytes.slice(i + 12, i + PART) });
        return {
            head: bytes.slice(0, HEAD), logN, r, p, kind: art === 1 ? 'password' : 'code', salt: bytes.slice(9, 25), device: C.hex(bytes.subarray(25, 33)),
            created: Number(new DataView(bytes.buffer, bytes.byteOffset + 33, 8).getBigUint64(0)),
            dh: at(HEAD), sig: at(HEAD + PART), data: bytes.slice(HEAD + 2 * PART),
        };
    }
    const header = bytes => { const x = parse(bytes); return { logN: x.logN, r: x.r, p: x.p, kind: x.kind, device: x.device, created: x.created }; };
    const fromB64 = s => { const b = C.unb64(s, MAX_BYTES); if (!b) throw fail('damaged'); return b; };

    /** Passwort → HKDF-Basis (die Rohbytes werden sofort überschrieben) */
    async function stretch(secret, salt, params, env, o) {
        let kb;
        try { kb = await S.derive(secret, salt, params, { worker: env.worker, progress: o.progress, signal: o.signal }); }
        catch (e) { throw ours(e) ? e : fail(e && TEXT[e.code] ? e.code : 'worker'); }
        try { return await subtle().importKey('raw', kb, 'HKDF', false, ['deriveKey']); } finally { kb.fill(0); }
    }
    async function subKeys(base, head) {
        const make = (info, use) => subtle().deriveKey({ name: 'HKDF', hash: 'SHA-256', salt: head, info: C.utf8(info) }, base, { name: 'AES-GCM', length: 256 }, false, use);
        const [kw, kd] = await Promise.all([make('gcb1|wrap', ['wrapKey', 'unwrapKey']), make('gcb1|data', ['encrypt', 'decrypt'])]);
        return { kw, kd };
    }
    async function wrap(privateKey, kw, head, what) {
        const iv = C.random(12), data = new Uint8Array(await subtle().wrapKey('pkcs8', privateKey, kw, gcm(iv, aadOf(head, what))));
        if (data.length !== WRAP) throw fail('damaged');
        return { iv, data };
    }
    const unwrap = (part, kw, head, what, extractable) =>
        subtle().unwrapKey('pkcs8', part.data, kw, gcm(part.iv, aadOf(head, what)), { name: KEY[what].name }, extractable, KEY[what].use);
    async function sealData(kd, head, payload) {
        const json = C.utf8(JSON.stringify(payload)), len = Math.max(1, Math.ceil(json.length / BLOCK)) * BLOCK;
        if (FIXED + len > MAX_BYTES) throw fail('size');
        const plain = new Uint8Array(len).fill(0x20);
        plain.set(json, 0);
        const iv = C.random(12);
        try { return C.concat(iv, new Uint8Array(await subtle().encrypt(gcm(iv, aadOf(head, 'data')), kd, plain))); }
        finally { plain.fill(0); json.fill(0); }
    }
    async function openData(kd, head, data) {
        let plain;
        try { plain = new Uint8Array(await subtle().decrypt(gcm(data.subarray(0, 12), aadOf(head, 'data')), kd, data.subarray(12))); }
        catch (e) { throw fail('damaged'); }
        let j;
        try { j = JSON.parse(C.text(plain)); } catch (e) { throw fail('damaged'); }
        finally { plain.fill(0); }
        if (!isObj(j)) throw fail('damaged');
        if (j.v !== 1) throw fail(Number.isInteger(j.v) && j.v > 1 ? 'newer' : Number.isInteger(j.v) ? 'older' : 'damaged');
        const key = s => { const b = typeof s === 'string' ? C.unb64(s, 32) : null; return !!b && b.length === 32; };
        if (typeof j.uid !== 'string' || typeof j.device !== 'string' || !key(j.ik_dh) || !key(j.ik_sig) || !isObj(j.pins) || !isObj(j.kv)
            || !Number.isSafeInteger(j.rev) || !Number.isSafeInteger(j.at)) throw fail('damaged');
        return j;
    }
    /** alles aus dem Format: Teile zusammensetzen */
    const assemble = (m, data) => C.concat(fromB64(m.head), fromB64(m.dh), fromB64(m.sig), data);
    const material = (head, dh, sig, kd) => ({ head: C.b64(head), dh: C.b64(C.concat(dh.iv, dh.data)), sig: C.b64(C.concat(sig.iv, sig.data)), kd });

    /**
     * Sicherung öffnen und vollständig prüfen. Ändert nichts.
     * → { info (parse), payload, kw, kd, dhKey, sigKey (nicht auslesbar) }
     */
    async function unlock(bytes, secret, uid, env, o) {
        const x = parse(bytes);
        if (typeof secret !== 'string' || !secret || secret.length > 4 * MAX_PASSWORD) throw fail('password');
        const word = x.kind === 'code' ? normalizeCode(secret) : secret;
        if (!word) throw fail('password');
        const { kw, kd } = await subKeys(await stretch(word, x.salt, { logN: x.logN, r: x.r, p: x.p }, env, o), x.head);
        const tries = await Promise.all([
            unwrap(x.dh, kw, x.head, 'dh', false).then(v => ({ v }), () => null),
            unwrap(x.sig, kw, x.head, 'sig', false).then(v => ({ v }), () => null),
            openData(kd, x.head, x.data).then(v => ({ v }), e => ({ e })),
        ]);
        const [dh, sig, data] = tries;
        // gar nichts geht auf → Passwort (oder Kopf); geht ein Teil auf, war das Passwort richtig und etwas anderes ist kaputt
        const opened = !!dh || !!sig || !data.e || data.e.code !== 'damaged';
        if (!opened) throw fail('password');
        if (data.e) throw data.e;
        if (!dh || !sig) throw fail('damaged');
        const payload = data.v;
        if (payload.uid.toLowerCase() !== uid) throw fail('account');
        if (payload.device !== x.device || (await P.deviceId(payload.ik_sig)) !== x.device) throw fail('damaged');
        // gehören die privaten Schlüssel zu den öffentlichen? Signatur-Probe und DH mit einem Wegwerf-Paar (ohne die Schlüssel auszulesen)
        const probe = C.random(32), eph = await P.webKeys.gen();
        const signed = C.b64(await C.sign(sig.v, probe));
        const a = await P.webKeys.dh(dh.v, C.unb64(eph.pub, 32)), b = await P.webKeys.dh(eph.priv, C.unb64(payload.ik_dh, 32));
        if (!(await C.verify(payload.ik_sig, probe, signed)) || C.hex(a) !== C.hex(b)) throw fail('damaged');
        return { info: x, payload, kw, kd, dhKey: dh.v, sigKey: sig.v };
    }

    // ---------------------------------------------------------------- Ablauf
    function create(env) {
        const e0 = env || {}, store = e0.store, net = e0.net;
        if (!store || !store.tx || !net || typeof net.call !== 'function') throw fail('args');
        const uid = String(store.uid).toLowerCase(), now = () => (e0.now ? e0.now() : Date.now());
        const gap = e0.minGapMs === undefined ? MIN_GAP_MS : e0.minGapMs;
        let timer = null, stopped = false, last = null;   // last = zuletzt gebauter Block (Wiederholung nach verlorener Antwort)

        const lock = fn => globalThis.navigator.locks.request('gchat-bak:' + uid, () => Promise.resolve().then(fn).then(v => ({ v }), e => ({ e })))
            .then(r => { if ('e' in r) throw r.e; return r.v; });
        async function call(action, data) {
            try { return await net.call(action, data); }
            catch (e) {
                if (ours(e) && !e.code) throw e;
                const code = e && ['conflict', 'missing', 'rate', 'limit', 'foreign', 'off', 'locked'].includes(e.code) ? e.code : e && (e.retry || e.net || e.name === 'TypeError') ? 'net' : 'server';
                const out = fail(code === 'limit' ? 'server' : code, code === 'limit' || code === 'server' ? String((e && e.message) || TEXT.server).slice(0, 200) : undefined);
                if (code === 'limit') out.code = 'limit';
                if (e && Number.isInteger(e.ver)) out.ver = e.ver;
                throw out;
            }
        }
        async function fetchBlob(device) {
            if (!/^[0-9a-f]{16}$/.test(String(device))) throw fail('args');
            const r = await call('backup_get', { device });
            if (!r || typeof r.data !== 'string' || !Number.isInteger(r.ver) || r.ver < 1) throw fail('server');
            const bytes = fromB64(r.data);
            if (parse(bytes).device !== device) throw fail('damaged');   // vertauschte Sicherungen: erkannt, bevor gerechnet wird
            return { bytes, ver: r.ver };
        }
        const self = () => store.get('dev', 'self');
        const ownId = dev => P.deviceId(dev.idSig.pub);
        /** dev.backup in einer Speicher-Transaktion ändern; fn(backup, dev) */
        const update = fn => store.tx(async t => {
            const dev = await t.get('dev', 'self');
            if (!dev) throw fail('setup');
            fn(dev.backup, dev);
            t.put('dev', 'self', dev);
        });

        /** was in die Sicherung gehört – und sonst nichts */
        async function collect(name) {
            const pins = await store.list('pin');
            if (pins.damaged.length) throw fail('damaged');   // nie eine gute Sicherung durch eine lückenhafte ersetzen
            const prefs = e0.prefs ? await e0.prefs() : {};
            return { name: String(name || ''), pins: Object.fromEntries(pins.map(x => [x.id, x.value])), kv: await store.exportKv(), prefs: prefs === undefined ? {} : prefs };
        }
        const payloadOf = (dev, device, content, rev) => ({ v: 1, uid, device, ik_dh: dev.idDh.pub, ik_sig: dev.idSig.pub, name: content.name, rev, at: now(), pins: content.pins, kv: content.kv, prefs: content.prefs });

        /**
         * Gesicherten Stand in den lokalen übernehmen, ohne etwas zu überschreiben (außer mergePin verlangt es für Pins).
         * → { added: { kv, pins }, conflicts: [Pin-Namen] }
         */
        async function mergeIn(payload) {
            const kv = Object.fromEntries(Object.entries(payload.kv).filter(([n]) => /^(rc_read:|al_)/.test(n)));
            const conflicts = [], stronger = [];
            for (const x of await store.list('pin')) {
                if (!Object.prototype.hasOwnProperty.call(payload.pins, x.id) || stable(payload.pins[x.id]) === stable(x.value)) continue;
                conflicts.push(x.id);
                const chosen = e0.mergePin ? await e0.mergePin(x.id, x.value, payload.pins[x.id]) : undefined;
                if (chosen !== undefined && stable(chosen) !== stable(x.value)) stronger.push([x.id, chosen]);
            }
            const added = await store.importBackup({ kv, pins: payload.pins });
            if (stronger.length) await store.tx(async t => { for (const [id, v] of stronger) t.put('pin', id, v); });
            return { added, conflicts };
        }

        /** sichern; der Aufrufer hält die Sperre */
        async function push(opts) {
            const o = opts || {};
            let added = null, conflicts = [];
            for (let round = 0; round < 2; round++) {
                const dev = await self(), b = dev && dev.backup;
                if (!b) return { state: 'none' };
                if (b.off && !o.recreate) return { state: b.off };
                const device = await ownId(dev), content = await collect(b.name), hash = await contentHash(content);
                if (hash === b.hash && b.ver > 0 && !o.force && !b.off) return Object.assign({ state: 'current', ver: b.ver }, added ? { added, conflicts } : {});
                const base = b.off === 'deleted' ? 0 : b.ver, rev = b.rev + 1;
                let data = last && last.hash === hash && last.base === base && last.head === b.head ? last.data : null;
                if (!data) data = C.b64(assemble(b, await sealData(b.kd, fromB64(b.head), payloadOf(dev, device, content, rev))));
                last = { hash, base, head: b.head, data };
                try {
                    const r = await call('backup_put', { device, data, base });
                    last = null;
                    await update(x => { if (x && x.head === b.head) Object.assign(x, { ver: r.ver, rev, hash, at: now(), off: '' }); });
                    return Object.assign({ state: 'saved', ver: r.ver }, added ? { added, conflicts } : {});
                } catch (e) {
                    if (e.code !== 'conflict') throw e;
                    last = null;
                    // Der Server hat keine (mehr): gelöscht – nicht von selbst wieder anlegen
                    if (e.ver === 0) { await update(x => { if (x) Object.assign(x, { off: 'deleted', ver: 0, hash: '' }); }); return { state: 'deleted' }; }
                    if (round) throw e;
                    const got = await fetchBlob(device), x = parse(got.bytes), head = C.b64(x.head);
                    let use = null;
                    if (head === b.head) use = b;
                    else if (b.next && head === b.next.head) use = b.next;   // Passwortwechsel kam an, nur die Antwort nicht
                    if (!use) { await update(y => { if (y) y.off = 'password'; }); return { state: 'password' }; }
                    const payload = await openData(use.kd, x.head, x.data);
                    if (payload.uid.toLowerCase() !== uid || payload.device !== device) throw fail('damaged');
                    const merged = await mergeIn(payload);
                    added = merged.added; conflicts = merged.conflicts;
                    await update(y => {
                        if (!y) return;
                        if (use !== y && y.next && y.next.head === use.head) { Object.assign(y, { head: use.head, dh: use.dh, sig: use.sig, kd: use.kd }); delete y.next; }
                        Object.assign(y, { ver: got.ver, rev: Math.max(y.rev, payload.rev), hash: '' });
                    });
                }
            }
            throw fail('conflict');
        }

        const api = {
            async status() {
                const dev = await self(), b = dev && dev.backup;
                return b ? { configured: true, ver: b.ver, at: b.at, off: b.off || '' } : { configured: false, ver: 0, at: 0, off: '' };
            },
            async list() { const r = await call('backup_list', {}); return (r && r.items) || []; },

            create: opts => lock(async () => {
                const o = opts || {}, word = newSecret(o.secret, o.kind, o.names);
                if (!o.replace && (await store.isSetUp())) throw fail('exists');
                const salt = C.random(16), base = await stretch(word, salt, S.DEFAULT, e0, o);
                // ab hier kein Warten auf die Person: erzeugen, umhüllen, nicht auslesbar zurückladen, auslesbare Objekte fallen lassen
                let x = await P.newBackupPair('X25519'), s = await P.newBackupPair('Ed25519');
                const pub = { dh: x.pub, sig: s.pub }, device = await P.deviceId(pub.sig);
                const head = makeHead(o.kind, salt, device, Math.floor(now() / 1000));
                const { kw, kd } = await subKeys(base, head);
                const dh = await wrap(x.priv, kw, head, 'dh'), sig = await wrap(s.priv, kw, head, 'sig');
                x = null; s = null;
                const identity = {
                    idDh: { pub: pub.dh, priv: await store.keys.restore({ data: dh.data, iv: dh.iv, aad: aadOf(head, 'dh'), key: kw }) },
                    idSig: { pub: pub.sig, priv: await unwrap(sig, kw, head, 'sig', false) },
                };
                const dev = await P.newDevice({ keys: store.keys, identity, randomIds: true });
                dev.backup = Object.assign(material(head, dh, sig, kd), { ver: 0, rev: 0, hash: '', at: 0, off: '', name: String(o.name || '').slice(0, 80) });
                await store.setup({ dev });
                try { const r = await push({ force: true }); return { device, uploaded: r.state === 'saved' }; }
                catch (e) { return { device, uploaded: false, error: e }; }
            }),

            restore: opts => lock(async () => {
                const o = opts || {};
                if (!e0.helloTargets) throw fail('args');
                const local = await self();
                if (local && (await ownId(local)) !== o.device) throw fail('exists');   // vor dem Abruf: kostet keinen Versuch
                const got = await fetchBlob(o.device), u = await unlock(got.bytes, o.secret, uid, e0, o), p = u.payload;
                const mat = material(u.info.head, u.info.dh, u.info.sig, u.kd);
                const targets = async pins => (await e0.helloTargets(pins)).filter(t => t && typeof t.person === 'string' && typeof t.device === 'string'
                    && !(t.person === uid && t.device === p.device));
                if (local) {
                    // dasselbe Gerät ist schon da: nur Fehlendes ergänzen, nie Schlüssel, Sitzungen oder Vorhandenes anfassen
                    const merged = await mergeIn(p), all = await store.list('pin'), hello = await targets(Object.fromEntries(all.map(x => [x.id, x.value])));
                    await store.tx(async t => {
                        for (const h of hello) await t.hello(h.person, h.device);
                        const dev = await t.get('dev', 'self');
                        if (!dev.backup || dev.backup.off) { dev.backup = Object.assign({}, mat, { ver: got.ver, rev: p.rev, hash: '', at: now(), off: '', name: p.name }); t.put('dev', 'self', dev); }
                    });
                    return Object.assign({ mode: 'merged', device: p.device, added: merged.added, conflicts: merged.conflicts }, await finish());
                }
                const identity = {
                    idDh: { pub: p.ik_dh, priv: await store.keys.restore({ data: u.info.dh.data, iv: u.info.dh.iv, aad: aadOf(u.info.head, 'dh'), key: u.kw }) },
                    idSig: { pub: p.ik_sig, priv: u.sigKey },
                };
                const dev = await P.newDevice({ keys: store.keys, identity, randomIds: true });   // neuer SPK, 50 neue OPKs, zufällige Nummern
                const kv = Object.fromEntries(Object.entries(await store.exportKv()).concat(Object.entries(p.kv).filter(([n]) => /^(rc_read:|al_)/.test(n))));
                const content = { name: String(p.name || ''), pins: p.pins, kv, prefs: p.prefs };
                dev.backup = Object.assign({}, mat, { ver: got.ver, rev: p.rev, hash: await contentHash(content), at: now(), off: '', name: content.name });
                dev.publishReset = true;          // steht, bis die Webseite die neuen Schlüssel hat – übersteht Neuladen und Schließen
                dev.restored = { at: now() };
                await store.setup({ dev, pins: p.pins, kv, hello: await targets(p.pins) });   // EINE Transaktion: ganz oder gar nicht
                return Object.assign({ mode: 'restored', device: p.device, added: { kv: Object.keys(kv).length, pins: Object.keys(p.pins).length }, prefs: p.prefs }, await finish());
            }),

            resume: () => lock(finish),

            probe: opts => lock(async () => {
                const o = opts || {}, got = await fetchBlob(o.device), u = await unlock(got.bytes, o.secret, uid, e0, o), p = u.payload, local = await self();
                return { device: p.device, created: u.info.created, at: p.at, rev: p.rev, name: String(p.name || ''), kind: u.info.kind,
                    pins: Object.keys(p.pins).length, kv: Object.keys(p.kv).length, thisDevice: !!local && (await ownId(local)) === p.device };
            }),

            changePassword: opts => lock(async () => {
                const o = opts || {}, word = newSecret(o.newSecret, o.kind, o.names), dev = await self();
                if (!dev || !dev.backup) throw fail('setup');
                const device = await ownId(dev);
                let got = await fetchBlob(device);
                const u = await unlock(got.bytes, o.oldSecret, uid, e0, o);
                if (u.payload.device !== device) throw fail('device');
                const salt = C.random(16), base = await stretch(word, salt, S.DEFAULT, e0, o);
                const head = makeHead(o.kind, salt, device, Math.floor(now() / 1000)), k = await subKeys(base, head);
                // Moment 3: kurz auslesbar, sofort neu umhüllt
                const rewrap = async (part, what) => wrap(await unwrap(part, u.kw, u.info.head, what, true), k.kw, head, what);
                const mat = material(head, await rewrap(u.info.dh, 'dh'), await rewrap(u.info.sig, 'sig'), k.kd);
                let payload = u.payload;
                for (let round = 0; ; round++) {
                    await mergeIn(payload);
                    const now2 = await self(), content = await collect(now2.backup.name), rev = Math.max(now2.backup.rev, payload.rev) + 1;
                    const data = C.b64(assemble(mat, await sealData(k.kd, head, payloadOf(now2, device, content, rev))));
                    await update(x => { x.next = mat; });   // falls die Antwort verloren geht
                    try {
                        const r = await call('backup_put', { device, data, base: got.ver }), hash = await contentHash(content);
                        await update(x => { Object.assign(x, mat, { ver: r.ver, rev, hash, at: now(), off: '' }); delete x.next; });
                        last = null;
                        return { ver: r.ver };
                    } catch (e) {
                        if (e.code !== 'conflict' || round || e.ver === 0) throw e;
                        got = await fetchBlob(device);
                        if (C.b64(parse(got.bytes).head) !== C.b64(u.info.head)) throw e;   // gleichzeitig anderswo geändert
                        payload = await openData(u.kd, u.info.head, parse(got.bytes).data);
                    }
                }
            }),

            reconnect: opts => lock(async () => {
                const o = opts || {}, dev = await self();
                if (!dev) throw fail('setup');
                const device = await ownId(dev), got = await fetchBlob(device), u = await unlock(got.bytes, o.secret, uid, e0, o);
                if (u.payload.device !== device) throw fail('device');
                await mergeIn(u.payload);
                const mat = material(u.info.head, u.info.dh, u.info.sig, u.kd);
                await update((b, d) => {
                    d.backup = Object.assign({}, mat, { ver: got.ver, rev: Math.max(b ? b.rev : 0, u.payload.rev), hash: '', at: b ? b.at : 0, off: '', name: b ? b.name : u.payload.name });
                });
                last = null;
                return { ver: got.ver };
            }),

            refresh: opts => lock(() => push(opts)),

            changed() {
                stopped = false;
                schedule(Math.min(gap, 2000));
            },
            stop() { stopped = true; if (timer) clearTimeout(timer); timer = null; },

            remove: opts => lock(async () => {
                const o = opts || {};
                if (!o.all && !/^[0-9a-f]{16}$/.test(String(o.device))) throw fail('args');
                const r = await call('backup_del', o.all ? { all: 1 } : { device: o.device });
                // ohne eingerichtetes Gerät (oder gesperrt) ist lokal nichts zu vergessen – gelöscht ist trotzdem
                try {
                    const dev = await self();
                    if (dev && dev.backup && (o.all || (await ownId(dev)) === o.device)) await update((b, d) => { delete d.backup; });
                } catch (e) { if (!ours(e) || e.code !== 'locked') throw e; }
                last = null;
                return { deleted: (r && r.deleted) || 0 };
            }),
        };

        async function finish() {
            const dev = await self();
            if (!dev || !dev.publishReset) return { published: !!dev };
            if (!e0.publish) return { published: false };
            const body = Object.assign(P.bundle(dev), { reset: true });
            try { await e0.publish(body, { instance: await store.instance() }); }
            catch (e) { return { published: false, error: e }; }
            await store.tx(async t => {
                const d = P.published(await t.get('dev', 'self'), body);
                delete d.publishReset;
                t.put('dev', 'self', d);
            });
            return { published: true };
        }

        const tell = r => { if (e0.onState) { try { e0.onState(r); } catch (e) { /* Anzeige */ } } };
        function schedule(ms) {
            if (stopped || timer) return;
            timer = setTimeout(auto, ms);
        }
        /** die gebremste Erneuerung: Abstand und Tagesmenge stehen im Speicher, gelten also auch über Neuladen und Tabs */
        async function auto() {
            timer = null;
            if (stopped) return;
            try {
                const r = await lock(async () => {
                    const dev = await self(), b = dev && dev.backup;
                    if (!b || b.off) return null;
                    if ((await contentHash(await collect(b.name))) === b.hash && b.ver > 0) return null;
                    const t = now(), day = b.day && t - b.day.from < DAY_MS && t >= b.day.from ? b.day : { from: t, n: 0 };
                    const wait = Math.max(b.tried && t >= b.tried ? b.tried + gap - t : 0, day.n >= AUTO_PER_DAY ? day.from + DAY_MS - t : 0);
                    if (wait > 0) return { wait };
                    await update(x => { if (x) Object.assign(x, { tried: t, day: { from: day.from, n: day.n + 1 } }); });
                    return push();
                });
                if (!r) return;
                if (r.wait) schedule(r.wait); else tell(r);
            } catch (e) {
                if (e && e.code === 'locked') return;
                tell({ state: 'error', error: e });
                if (e && e.retry) schedule(e.code === 'rate' ? LATER_MS : RETRY_MS);
            }
        }
        return api;
    }

    return { create, generateCode, normalizeCode, lastGroupOk, checkPassword, header, MIN_PASSWORD, MAX_BYTES, LOGN_NEW, LOGN_MAX_OPEN, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
