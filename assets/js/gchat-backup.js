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
 * Beim Ändern der Vertrauensliste wird nur der dritte Teil mit neuem IV ersetzt (Kopf, Kd und die umhüllten Schlüssel liegen dafür im Geräte-Eintrag, backup).
 *
 * ---------------------------------------------------------------- Schnittstelle
 *   GChatBackup.generateCode() → 'XXXX-XXXX-XXXX-XXXX-XXXX-XXXX' (120 Bit) · normalizeCode(text) → 24 Zeichen oder '' · lastGroupOk(code, eingabe)
 *   GChatBackup.checkPassword(passwort, { names?: [Benutzername, Anzeigename] }) → { ok, problems: [deutsche Sätze] }
 *   GChatBackup.header(bytes) → { logN, r, p, kind: 'password'|'code', device, created } (ohne Passwort; wirft wie beim Öffnen)
 *   GChatBackup.strictPin(a, b) → { pin, clash }   zwei Stände derselben Person: je Gerät gilt die strengere Entscheidung
 *   GChatBackup.create(env) → bk
 *       env = { store, net: { call(aktion, daten) → Promise },      dieselbe Schnittstelle wie der Chat (auch „devices“). Muss Zeitgrenzen haben.
 *               publish?(body, { instance }) → Promise   mit dem Ablauf: () => chat.publish(). Ohne ihn: body = GChatProto.bundle(core) + reset: true senden,
 *                                                        inst, protos usw. ergänzt der Aufrufer
 *               mergePin?(person, lokal, gesichert, streng) → pin   nur zum VERSCHÄRFEN: gelockert wird dadurch nie etwas
 *               prefs?() → JSON · onState?(ergebnis) · worker?: false|URL · minGapMs? · now? }
 *       Diese Funktionen laufen unter der Sperre der Sicherung: darin nie bk.* rufen.
 *       Fehler von net.call: e.code wie die Webseite ('conflict' mit e.ver, 'missing', 'rate', 'limit', 'foreign', 'off', 'locked'), e.retry.
 *
 *   Geräte-Eintrag 'dev'/'self' wie im Ablauf (gchat-core.js): { v: 1, core: Gerät des Protokollkerns, id, published, dirty, reset?, restoredAt?, … },
 *   dazu von hier backup und backupAt. Vertrauensliste 'pin' wie in gchat-trust.js: Person → { v: 1, verified, dev: { id: { ik_sig, ik_dh, st, how, at } } }.
 *
 *   Anbindung an gchat-core.js: publish: () => chat.publish(); nach create und restore chat.poll(); onChange('devices') → bk.changed(), ebenso nach
 *       jedem Schreiben von rc_read:…/al_… (GnE2E.store); onChange('gone') → bk.stop(). chat.setup() nur für Geräte OHNE Sicherung.
 *
 *   bk.status() → { configured, ver, at, off, kind, trimmed }                       ohne Netz
 *   bk.list() → [{ device, ver, created, updated, size, other? }]   other = früher verbundenes VRChat-Konto: nur noch löschbar
 *   bk.create({ secret, kind: 'code'|'password', names?, name?, replace?, progress?, signal? }) → { device, uploaded, error? }
 *       prepared = { x, s, record } (nur Kopplung, gchat-pair.js): Schlüsselpaare aus newBackupPair und der fertige Geräte-Eintrag dazu
 *       Neues Gerät MIT Sicherung einrichten (Passwort vorher abfragen). 'exists', wenn schon eingerichtet. Verlauf und Vertrauensliste bleiben;
 *       replace: true ersetzt ein eingerichtetes Gerät und löscht dabei alles Lokale (die alte Sicherung liegt weiter auf der Webseite → bk.remove).
 *       uploaded = false: Gerät steht, Hochladen holt bk.refresh() nach. Danach ganz normal „publish“.
 *   bk.restore({ device, secret, confirm?, progress?, signal? }) → { mode: 'restored'|'merged', device, at, opened, published, added: { kv, pins }, error? }
 *       confirm({ device, at, created, name, kind, rev, pins, kv }) → bool   „Sicherung vom … einspielen?“, nach dem Öffnen, vor jeder Änderung.
 *       Einen alten, echten Stand der Sicherung erkennt niemand: at (steht authentisiert darin) IMMER zeigen.
 *       Die Webseite wird nach den Geräten der Vertrauensliste gefragt (progress(anteil, 'devices')); was dort fehlt oder einen anderen Schlüssel
 *       hat, gilt danach als offen (opened = Zahl). Abbruchsicher: bis zur einen Speicher-Transaktion ändert sich nichts. Solange im Eintrag
 *       reset steht, NICHTS senden → bk.resume(). error.code 'removed': Gerät wurde entfernt, die Schlüssel sind hier wieder verworfen und
 *       diese Sicherung taugt nur noch zum Löschen → bk.create(); 'foreign': gehört zu einer anderen Anmeldung, ebenso. Der Verlauf in diesem Browser bleibt in jedem Fall.
 *   bk.resume() → { published }      nach jedem Öffnen rufen: holt „publish mit reset“ nach (wiederholbar)
 *       Die „hello“ stehen in store.hellos(); der Ablauf sendet sie NACH dem publish. restoredAt für „n Nachrichten nicht lesbar“, backupAt = Stand.
 *   bk.probe({ device, secret, progress?, signal? }) → { device, created, at, rev, name, kind, pins, kv, thisDevice }   ändert nichts
 *   bk.changePassword({ oldSecret, newSecret, kind, names?, progress?, signal? }) → { ver, conflicts }
 *       Fehler mit retry (Antwort verloren): offen, welches Passwort gilt → bk.refresh(): passwordChanged = true heißt das neue, sonst das alte.
 *   bk.reconnect({ secret }) → { ver, conflicts }   nach „password“: Passwort wurde anderswo geändert (gleiches Gerät). 'older': die Webseite liefert
 *       eine Fassung von VOR der letzten hiesigen Sicherung (alter Stand, vielleicht mit einem früheren Passwort) – wird nie übernommen.
 *   bk.refresh({ force?, recreate? }) → { state: 'none'|'current'|'saved'|'deleted'|'password'|'off', ver?, trimmed?, added?, conflicts?, passwordChanged? }
 *       recreate (nur nach Klick): nach „deleted“ wieder anlegen; nach „password“ oder „damaged“ die Fassung der Webseite durch die hiesige ersetzen.
 *       trimmed: kurz vor der Grenze (2 MB bzw. state.limits.backup_bytes, es gilt die kleinere) weggelassen – erst 'prefs' (Einstellungen), dann 'seen' (Merkliste gegen doppelte Kanal-Nachrichten); nie Schlüssel oder Vertrauen.
 *       conflicts: Personen, bei denen zwei Stände sich widersprachen (es gilt der strengere) → anzeigen.
 *   bk.changed()   nach Änderungen an Vertrauen oder Raum-/Album-Schlüsseln (und nach dem Öffnen): sichert gebremst (höchstens 1× je Minute,
 *                  40× je Tag; nur Gelesenes/Einstellungen höchstens alle 6 Stunden). Ergebnis bzw. { state: 'error', error } an onState.
 *                  bk.stop() beim Sperren/Abmelden und bei „anderswo“/„removed“.
 *   bk.remove({ device } | { all: true }) → { deleted }
 *
 * Zusammenführen (gleichzeitige Änderung, Einspielen ins selbe Gerät): je Gerät abgelehnt > offen > angenommen, geänderter Schlüssel höchstens
 *   offen, Kanal-/Album-Schlüssel vereinigt. Ein eigener früherer Stand (verlorene Antwort) oder ein älterer als der zuletzt gesicherte
 *   (die Webseite wurde zurückgesetzt) ändert lokal nichts: sonst nähme er eigene, neuere Entscheidungen zurück.
 *
 * Fehler: GcError, code 'password' (falsch – oder Kopf verändert, das lässt sich nicht unterscheiden) | 'damaged' | 'newer' | 'older' |
 *   'toobig' (logN > 18) | 'params' (zu schwach/ungültig) | 'account' | 'device' | 'exists' | 'setup' | 'weak' (e.problems) | 'size' | 'conflict' |
 *   'local' (Eintrag in DIESEM Browser beschädigt, die Sicherung bleibt wie sie ist) | 'missing' | 'rate' | 'limit' | 'net' | 'server' | 'foreign' |
 *   'off' | 'locked' | 'memory' | 'worker' | 'aborted' | 'args' – e.retry wie gewohnt.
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
    const MAX_BYTES = 2097152, LOGN_NEW = 17, LOGN_MAX_OPEN = 18, MIN_PASSWORD = 14, MAX_PASSWORD = 1000;
    const MIN_GAP_MS = 60000, DAY_MS = 86400000, AUTO_PER_DAY = 40, RETRY_MS = 5 * 60000, LATER_MS = 3600000;
    const SOFT_GAP = 57344, SAFE_BYTES = 262144, SEEN_STEPS = [500, 100, 0];   // Komfortdaten ab (Grenze − SOFT_GAP) kürzen; bis SAFE_BYTES nimmt jede Webseite an; Merkliste je Kanal
    const AUTO_GETS = 3, QUIET_MS = 6 * 3600000, PER_MIN = 150, MANY_MAX = 50;   // Abrufe sind knapp (10/Tag, für das Einspielen) · nur Gelesenes · Gerätelisten je Minute
    const KINDS = { password: 1, code: 2 };
    const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    const KEY = { dh: { name: 'X25519', use: ['deriveBits'] }, sig: { name: 'Ed25519', use: ['sign'] } };

    const TEXT = {
        password: 'Das Passwort bzw. der Code passt nicht zu dieser Sicherung (oder ihr Kopf ist beschädigt).',
        damaged: 'Die Sicherung ist beschädigt und lässt sich nicht verwenden.',
        local: 'Ein gespeicherter Eintrag des Chats in diesem Browser ist beschädigt. Die Sicherung auf der Webseite bleibt unverändert.',
        newer: 'Diese Sicherung stammt aus einer neueren Version. Lade die Seite neu.',
        older: 'Diese Sicherung ist zu alt für diese Version.',
        rollback: 'Die Webseite liefert eine ältere Fassung, als dieser Browser zuletzt gesichert hat. Sie wird nicht übernommen.',
        toobig: 'Diese Sicherung verlangt mehr Arbeitsspeicher, als ein Browser verlässlich hat. Sie lässt sich hier nicht öffnen.',
        params: 'Die Werte der Sicherung sind ungültig oder zu schwach.',
        account: 'Diese Sicherung gehört zu einem anderen Konto.',
        device: 'Diese Sicherung gehört zu einem anderen Gerät.',
        exists: 'In diesem Browser ist schon ein anderes Gerät eingerichtet. Es wird nicht überschrieben.',
        setup: 'In diesem Browser ist noch keine Sicherung eingerichtet.',
        weak: 'Das Passwort ist zu schwach.',
        size: 'Die Sicherung wäre zu groß. Verlasse nicht mehr benötigte verschlüsselte Räume oder Alben.',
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
    const own = (o, k) => isObj(o) && Object.prototype.hasOwnProperty.call(o, k);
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

    // eine kleine eigene Liste: häufige Grundwörter und Tastatur-Reihen zählen nicht zum Passwort, auch nicht als „P@ssw0rt“
    const COMMON = ['passwort', 'password', 'kennwort', 'geheim', 'hallo', 'hello', 'qwertz', 'qwerty', 'asdf', 'yxcv', 'willkommen', 'welcome', 'schatz',
        'sonne', 'sommer', 'winter', 'admin', 'login', 'letmein', 'iloveyou', 'ichliebedich', 'dragon', 'monkey', 'master', 'vrchat', 'nexus', 'ghostnode',
        'ghost', 'chat', 'sicherung', 'backup', 'test', 'super', 'schalke', 'bayern', 'berlin', 'hamburg', 'fussball', 'football', 'computer', 'internet',
        'start', 'danke'];
    const ROWS = ['1234567890', 'abcdefghijklmnopqrstuvwxyz', 'qwertzuiopü', 'qwertyuiop', 'asdfghjklöä', 'yxcvbnm', 'zxcvbnm', '1qay2wsx3edc4rfv5tgb6zhn7ujm8ik9ol0p',
        '1qaz2wsx3edc4rfv5tgb6yhn7ujm8ik9ol0p', '1q2w3e4r5t6z7u8i9o0p', '1q2w3e4r5t6y7u8i9o0p', 'q1w2e3r4t5z6u7i8o9p0', 'q1w2e3r4t5y6u7i8o9p0', 'a1b2c3d4e5f6g7h8i9j0'];
    const WALKS = ROWS.concat(ROWS.map(r => Array.from(r).reverse().join('')));
    const LEET = { 0: 'o', 1: 'i', 3: 'e', 4: 'a', 5: 's', 7: 't', '@': 'a', $: 's', '!': 'i', '€': 'e' };
    /** Zahl der verschiedenen Zeichen, die nach Abzug von Häufigem, Namen, Reihen und Jahreszahlen übrig bleiben */
    function remaining(low, names) {
        const chars = Array.from(low.replace(/[\s\-_.,]/g, '')), gone = new Array(chars.length).fill(false), plain = chars.map(c => LEET[c] || c);
        const hide = (list, word) => { const w = Array.from(word); for (let i = 0; i + w.length <= list.length; i++) if (w.every((c, k) => list[i + k] === c)) gone.fill(true, i, i + w.length); };
        for (const w of COMMON.concat(names.map(n => n.replace(/[\s\-_.,]/g, '')).filter(Boolean))) { hide(chars, w); hide(plain, w); }
        for (let i = 0; i + 4 <= chars.length; i++) {
            const part = chars.slice(i, i + 4).join('');
            if (WALKS.some(r => r.includes(part)) || /^(19|20)\d\d$/.test(part)) gone.fill(true, i, i + 4);
        }
        return new Set(chars.filter((c, i) => !gone[i])).size;
    }
    /** Offline-Raten: ein, zwei Wörter mit Jahreszahl hält auch scrypt nicht auf. Also drei verschiedene Wörter oder ein echtes Durcheinander */
    function mixed(pw) {
        const words = new Set((pw.match(/\p{Lu}?\p{Ll}{2,}|\p{Lu}{3,}/gu) || []).filter(w => w.length > 2).map(w => w.toLowerCase()));
        const tokens = (pw.match(/\p{Lu}?\p{Ll}+|\p{Lu}+|\p{Nd}+|[^\p{L}\p{Nd}]+/gu) || []).length;
        const wide = new Set((pw.match(/\p{Lo}|\p{Extended_Pictographic}/gu) || [])).size;   // Schriften ohne Groß/klein, Bildzeichen
        return words.size >= 3 || tokens >= 7 || wide >= 8;
    }
    function checkPassword(password, opts) {
        const pw = typeof password === 'string' ? password.normalize('NFKC') : '', low = pw.toLowerCase(), chars = Array.from(pw), problems = [];
        if (chars.length < MIN_PASSWORD) problems.push('Mindestens ' + MIN_PASSWORD + ' Zeichen.');
        if (chars.length > MAX_PASSWORD) problems.push('Höchstens ' + MAX_PASSWORD + ' Zeichen.');
        if (problems.length) return { ok: false, problems };
        const names = ((opts && opts.names) || []).map(n => String(n || '').normalize('NFKC').toLowerCase().trim()).filter(n => n.length >= 3);
        const repeated = /^(.{1,8}?)\1+.{0,7}$/su.test(low);
        if (new Set(Array.from(low)).size < 6 || repeated) problems.push('Zu eintönig: keine Wiederholungen.');
        else if (remaining(low, names) < 8) problems.push('Zu leicht zu erraten: nicht nur häufige Wörter, Namen, Jahreszahlen und Reihen wie „123456“ oder „qwertz“.');
        else if (!mixed(pw)) problems.push('Ein Wort mit Zahlen reicht nicht: nimm mindestens drei Wörter, die nichts miteinander zu tun haben, oder lass dir einen Code erzeugen.');
        return { ok: problems.length === 0, problems };
    }
    /** → die Zeichenfolge, aus der abgeleitet wird; prüft die Stärke beim Festlegen */
    function newSecret(secret, kind, names) {
        if (!KINDS[kind] || typeof secret !== 'string') throw fail('args');
        if (kind === 'code') {
            const c = normalizeCode(secret);
            if (!c || new Set(c).size < 8) throw fail('args');   // nur erzeugte Codes (Zufall trifft das nie)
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
    async function sealData(kd, head, payload, max) {
        const json = C.utf8(JSON.stringify(payload)), len = Math.max(1, Math.ceil(json.length / BLOCK)) * BLOCK;
        if (FIXED + len > (max || MAX_BYTES)) throw fail('size');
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

    // ---------------------------------------------------------------- Zusammenführen
    const RANK = { ok: 0, new: 1, no: 2 };
    const rank = d => (own(RANK, d.st) ? RANK[d.st] : 1);
    const isPin = p => isObj(p) && isObj(p.dev) && Object.values(p.dev).every(isObj);
    const differs = (a, b) => !!a && !!b && a !== b;
    /** wartet wieder auf eine Entscheidung der Person; 'user': das hebt auch kein Zertifikat auf */
    const reopen = d => Object.assign(d, { st: 'new', how: 'user' });
    /**
     * Zwei Stände der Vertrauensliste EINER Person (Format gchat-trust.js) → { pin, clash }. Je Gerät gilt die strengere Entscheidung, bei
     * verschiedenen Schlüsseln der eigene und höchstens „offen“. „verified“ bleibt, wenn es einer der beiden hat (sonst nähme der Chat neue
     * Geräte wieder ungefragt an), dafür sind Geräte, die nur der andere kennt, offen: verglichen wurden sie nicht.
     */
    function strictPin(a, b) {
        if (!isPin(a) || !isPin(b)) return { pin: a, clash: stable(a) !== stable(b) };
        const dev = {};
        let clash = !!a.verified !== !!b.verified;
        for (const id of new Set(Object.keys(a.dev).concat(Object.keys(b.dev)))) {
            const x = own(a.dev, id) ? a.dev[id] : null, y = own(b.dev, id) ? b.dev[id] : null, d = Object.assign({}, !x || (y && rank(y) > rank(x)) ? y : x);
            if (x && y) {
                if (rank(x) !== rank(y)) clash = true;
                if (d.st === 'new' && (x.how === 'user' || y.how === 'user')) d.how = 'user';
                if (differs(x.ik_sig, y.ik_sig) || differs(x.ik_dh, y.ik_dh)) { clash = true; Object.assign(d, { ik_sig: x.ik_sig, ik_dh: x.ik_dh }); if (rank(d) < 1) reopen(d); }
                else if (!d.ik_dh) d.ik_dh = x.ik_dh || y.ik_dh || '';
            } else if (rank(d) < 1 && (x ? b : a).verified && !(x ? a : b).verified) { clash = true; reopen(d); }
            dev[id] = d;
        }
        // was ein abgelehntes Gerät bestätigt hat, ist damit auch wieder offen, weiter in der Kette (wie distrust in gchat-trust.js)
        const lost = Object.keys(dev).filter(id => dev[id].st === 'no');
        while (lost.length) {
            const by = lost.pop();
            for (const [id, d] of Object.entries(dev)) if (d.st === 'ok' && d.how === 'cert' && d.by === by) { reopen(d); lost.push(id); }
        }
        // renew („seit dem letzten Vergleich fiel ein Gerät weg“): gilt, wenn es einer der beiden Stände hat
        return { pin: Object.assign({}, a, { verified: !!(a.verified || b.verified), dev }, a.renew || b.renew ? { renew: true } : {}), clash };
    }
    /** Kanal-/Album-Schlüssel vereinigen: Vorhandenes bleibt, nur Fehlendes kommt dazu */
    const fill = (a, b) => { const out = Object.assign({}, a); for (const k of Object.keys(b)) if (!own(out, k)) out[k] = b[k]; return out; };
    function mergeKv(id, a, b) {
        if (!isObj(a) || !isObj(b)) return a;
        if (id.startsWith('rc_read:') && isObj(a.peers) && isObj(b.peers)) return Object.assign({}, a, { peers: fill(a.peers, b.peers) }, isObj(a.seen) && isObj(b.seen) ? { seen: fill(a.seen, b.seen) } : {});
        if (id.startsWith('al_') && a.v === b.v && isObj(a.keys) && isObj(b.keys)) return Object.assign({}, a, { keys: fill(a.keys, b.keys), maxGen: Math.max(a.maxGen || 0, b.maxGen || 0) });
        return a;
    }
    /** ohne das, was schon das bloße Lesen ändert: danach allein wird nicht jede Minute gesichert */
    function lasting(id, v) {
        if (!isObj(v)) return v;
        if (id.startsWith('rc_read:')) return Object.assign({}, v, { seen: undefined, news: undefined, newsDev: undefined });
        return isObj(v.keys) ? Object.assign({}, v, { keys: Object.fromEntries(Object.entries(v.keys).map(([k, x]) => [k, isObj(x) ? Object.assign({}, x, { used: undefined }) : x])) }) : v;
    }
    const coreHash = c => contentHash({ name: c.name, pins: c.pins, kv: Object.fromEntries(Object.entries(c.kv).map(([id, v]) => [id, lasting(id, v)])) });
    /** nahe der Grenze Komfortdaten weglassen, nie Schlüssel oder Vertrauen → { content, trimmed } */
    function trim(content, max) {
        const big = c => C.utf8(JSON.stringify(c)).length > max - SOFT_GAP, trimmed = [];
        let c = content;
        if (!big(c)) return { content: c, trimmed };
        if (stable(c.prefs) !== '{}') { c = Object.assign({}, c, { prefs: {} }); trimmed.push('prefs'); }
        for (const keep of SEEN_STEPS) {
            if (!big(c)) break;
            c = Object.assign({}, c, { kv: Object.fromEntries(Object.entries(c.kv).map(([id, v]) => {
                if (!id.startsWith('rc_read:') || !isObj(v) || !isObj(v.seen) || Object.keys(v.seen).length <= keep) return [id, v];
                if (!trimmed.includes('seen')) trimmed.push('seen');
                return [id, Object.assign({}, v, { seen: Object.fromEntries(Object.entries(v.seen).sort((p, q) => q[1] - p[1]).slice(0, keep)) })];
            })) });
        }
        return { content: c, trimmed };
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
                const passing = e && (e.retry || e.net || e.name === 'TypeError' || (typeof DOMException === 'function' && e instanceof DOMException));   // auch Zeitablauf und Abbruch
                const code = e && ['conflict', 'missing', 'rate', 'limit', 'foreign', 'off', 'locked'].includes(e.code) ? e.code : passing ? 'net' : 'server';
                const out = fail(code === 'limit' ? 'server' : code, code === 'limit' || code === 'server' ? String((e && e.message) || TEXT.server).slice(0, 200) : undefined);
                if (code === 'limit') out.code = 'limit';
                if (e && Number.isInteger(e.ver)) out.ver = e.ver;
                out.status = (e && e.status) || 0;
                if (out.status === 403 && ['csrf', 'need_vrc', 'forbidden'].includes(e.code)) out.retry = true;   // liegt an der Anmeldung, nicht an der Sicherung
                throw out;
            }
        }
        async function fetchBlob(device) {
            if (!/^[0-9a-f]{16}$/.test(String(device))) throw fail('args');
            const r = await call('backup_get', { device });
            if (!r || typeof r.data !== 'string' || !Number.isInteger(r.ver) || r.ver < 1) throw fail('server');
            try {
                const bytes = fromB64(r.data);
                if (parse(bytes).device !== device) throw fail('damaged');   // vertauschte Sicherungen: erkannt, bevor gerechnet wird
                return { bytes, ver: r.ver };
            } catch (e) { e.ver = r.ver; throw e; }
        }
        const self = () => store.get('dev', 'self');
        const ownId = rec => P.deviceId(rec.core.idSig.pub);
        /** Module schreiben einzelne Werte ohne die Konto-Sperre: dann noch einmal auf dem neuen Stand */
        async function change(fn) {
            for (let left = 4; ; left--) { try { return await store.tx(fn); } catch (e) { if (!ours(e) || e.code !== 'conflict' || !left) throw e; } }
        }
        /** Geräte-Eintrag in einer Speicher-Transaktion ändern; fn(backup, eintrag) */
        const update = fn => change(async t => {
            const rec = await t.get('dev', 'self');
            if (!rec) throw fail('setup');
            fn(rec.backup, rec);
            t.put('dev', 'self', rec);
        });
        const newRecord = async (identity, extra) => {
            const core = await P.newDevice({ keys: store.keys, identity, randomIds: true, now: now() });   // neuer SPK, 50 neue OPKs, zufällige Nummern
            return Object.assign({ v: 1, core, id: await P.deviceId(core.idSig.pub), published: 0, dirty: true }, extra);
        };

        /** was in die Sicherung gehört – und sonst nichts → { content, trimmed } */
        /** Größengrenze: die kleinere aus der eigenen und der der Webseite (state.limits.backup_bytes). Gefragt wird nur, wenn es darauf
         *  ankommt; ist die Webseite gerade nicht zu fragen, gilt die eigene (sie lehnt Zu-Großes selbst ab) */
        let cap = 0;
        async function limit(bytes) {
            if (bytes <= SAFE_BYTES - SOFT_GAP) return MAX_BYTES;
            if (!cap) {
                let r;
                try { r = await call('state', {}); } catch (e) { return MAX_BYTES; }
                const v = r && r.limits && r.limits.backup_bytes;
                cap = Number.isSafeInteger(v) && v >= SAFE_BYTES ? Math.min(v, MAX_BYTES) : MAX_BYTES;
            }
            return cap;
        }
        async function collect(name) {
            const pins = await store.list('pin');
            if (pins.damaged.length) throw fail('local');   // nie eine gute Sicherung durch eine lückenhafte ersetzen
            let kv;
            try { kv = await store.exportKv(); } catch (e) { throw ours(e) && e.code === 'damaged' ? fail('local') : e; }
            const prefs = e0.prefs ? await e0.prefs() : {};
            const content = { name: String(name || ''), pins: Object.fromEntries(pins.map(x => [x.id, x.value])), kv, prefs: prefs === undefined ? {} : prefs };
            const max = await limit(C.utf8(JSON.stringify(content)).length);
            return Object.assign(trim(content, max), { max });
        }
        const payloadOf = (core, device, content, rev) => ({ v: 1, uid, device, ik_dh: core.idDh.pub, ik_sig: core.idSig.pub, name: content.name, rev, at: now(), pins: content.pins, kv: content.kv, prefs: content.prefs });
        const about = (u, p) => ({ device: p.device, created: u.info.created, at: p.at, rev: p.rev, name: String(p.name || ''), kind: u.info.kind, pins: Object.keys(p.pins).length, kv: Object.keys(p.kv).length });
        const kvOf = payload => Object.entries(payload.kv).filter(([n]) => /^(rc_read:|al_)/.test(n));
        /** Dieser Stand ist hier schon enthalten: selbst geschrieben, schon zusammengeführt oder älter als der zuletzt gesicherte */
        const known = async (b, payload) => !!b && (payload.rev < b.rev || (b.known || []).includes(await contentHash(payload)));

        /**
         * Gesicherten Stand in den lokalen übernehmen, in EINER Transaktion mit frisch gelesenen Werten. b = backup des Geräte-Eintrags;
         * lists (nur beim Einspielen): Geräte laut Webseite – dann wird auch aus einem schon bekannten Stand Fehlendes ergänzt.
         * → { added: { kv, pins }, conflicts: [Personen], opened }
         */
        async function mergeIn(payload, b, lists) {
            const seen = await known(b, payload);
            if (seen && !lists) return { added: { kv: 0, pins: 0 }, conflicts: [], opened: 0 };
            return change(async t => {
                const added = { kv: 0, pins: 0 }, conflicts = [];
                let opened = 0, changed = false;
                const read = async (space, id) => { try { return await t.get(space, id); } catch (e) { if (ours(e) && e.code === 'damaged') return undefined; throw e; } };   // Beschädigtes nie still ersetzen
                for (const [id, value] of Object.entries(payload.pins)) {
                    const mine = await read('pin', id);
                    if (mine === undefined) continue;
                    let theirs = value;
                    if (lists) { const r = await checkListed(id, theirs, lists, mine); theirs = r.pin; opened += r.opened; }
                    if (mine === null) { t.put('pin', id, theirs); added.pins++; continue; }
                    if (seen || stable(mine) === stable(theirs)) continue;
                    let r = strictPin(mine, theirs);
                    if (e0.mergePin) {
                        const wish = await e0.mergePin(id, mine, theirs, r.pin);
                        if (isPin(wish) && isPin(r.pin)) r = { pin: strictPin(r.pin, Object.assign({}, wish, { dev: Object.fromEntries(Object.entries(wish.dev).filter(([d]) => own(r.pin.dev, d))) })).pin, clash: r.clash };
                    }
                    if (r.clash) conflicts.push(id);
                    if (stable(r.pin) !== stable(mine)) t.put('pin', id, r.pin);
                }
                for (const [id, value] of kvOf(payload)) {
                    const mine = await read('kv', id);
                    if (mine === undefined) continue;
                    const next = mine === null ? value : mergeKv(id, mine, value);
                    if (mine !== null && stable(next) === stable(mine)) continue;
                    t.put('kv', id, next);
                    added.kv++;
                    changed = true;
                }
                if (changed || lists) t.bumpTrust();
                return { added, conflicts, opened };
            });
        }

        // ------------------------------------------------------------ Geräte laut Webseite (nur beim Einspielen)
        /** → { person: { gerät: { ik_sig, ik_dh } } }; ohne Antwort der Webseite geht es nicht weiter, unbekannte Personen haben keine Geräte */
        const devMap = devices => Object.fromEntries((Array.isArray(devices) ? devices : []).filter(d => isObj(d) && typeof d.device === 'string').map(d => [d.device, d]));
        /** Sammelabfrage, höchstens MANY_MAX Personen je Aufruf. Kennt die Webseite sie nicht (oder fehlt eine Person in der Antwort), bleibt es
         *  bei Einzelabfragen: nie gilt „nicht geantwortet“ als „hat keine Geräte“ */
        async function fetchMany(people, o, out) {
            for (let i = 0; i < people.length; i += MANY_MAX) {
                if (o.signal && o.signal.aborted) throw fail('aborted');
                if (o.progress) o.progress(i / people.length, 'devices');
                const part = people.slice(i, i + MANY_MAX);
                for (let left = 1; ; left--) {   // bei 429 genau einmal warten, danach aufgeben (die Person versucht es später) – keine Schleife
                    try {
                        const r = await call('devices_many', { uids: part });
                        if (r && isObj(r.items)) for (const id of part) if (own(r.items, id) && Array.isArray(r.items[id])) out[id] = devMap(r.items[id]);
                        break;
                    } catch (e) {
                        if (e.code === 'rate' && left) { await new Promise(r => setTimeout(r, e0.waitMs === undefined ? 30000 : e0.waitMs)); continue; }
                        if (e.retry || (e.status !== 400 && e.status !== 404)) throw e;
                        return;   // gibt es dort (noch) nicht
                    }
                }
            }
        }
        async function fetchLists(pins, o) {
            const all = Object.keys(pins).filter(x => isPin(pins[x]) && Object.keys(pins[x].dev).length), out = {};
            if (all.length > 1) await fetchMany(all, o, out);
            const people = all.filter(x => !own(out, x));
            for (let i = 0; i < people.length; i++) {
                if (o.signal && o.signal.aborted) throw fail('aborted');
                if (o.progress) o.progress(i / people.length, 'devices');
                for (let left = 5; ; left--) {
                    try {
                        const r = await call('devices', { uid: people[i] });
                        out[people[i]] = devMap(r && r.devices);
                        break;
                    } catch (e) {
                        if (e.code === 'rate' && left) { await new Promise(r => setTimeout(r, 15000)); continue; }
                        if (e.retry || (e.status !== 400 && e.status !== 404)) throw e;   // abgelehnt (Anmeldung, Ansicht als Rolle): sonst gälte fälschlich alles als unbekannt
                        out[people[i]] = {}; break;
                    }
                }
                if (people.length > PER_MIN) await new Promise(r => setTimeout(r, 60000 / PER_MIN));   // unter der Anfragegrenze bleiben
            }
            return out;
        }
        /** In der Sicherung angenommen, auf der Webseite unbekannt oder mit anderem Schlüssel → offen. have = lokaler Eintrag: was dort steht, bleibt */
        function checkListed(id, pin, lists, have) {
            if (!isPin(pin)) return { pin, opened: 0 };
            const dev = {};
            let opened = 0;
            for (const [d, x] of Object.entries(pin.dev)) {
                const s = own(lists, id) && own(lists[id], d) ? lists[id][d] : null;
                dev[d] = Object.assign({}, x);
                if (rank(x) > 0 || (isPin(have) && own(have.dev, d)) || (s && s.ik_sig === x.ik_sig && (!x.ik_dh || s.ik_dh === x.ik_dh))) continue;
                reopen(dev[d]); opened++;
            }
            return { pin: Object.assign({}, pin, { dev }), opened };
        }
        /** nur vorgemerkt: gesendet wird erst nach dem publish, und an offene Geräte erst nach dem Annehmen */
        const helloFor = (pins, device) => Object.entries(pins).flatMap(([person, p]) => (!isPin(p) || !person || person.includes('|') ? [] : Object.entries(p.dev)
            .filter(([d, x]) => x.st !== 'no' && x.ik_dh && !d.includes('|') && !(person === uid && d === device)).map(([d]) => ({ person, device: d }))));

        /** sichern; der Aufrufer hält die Sperre */
        async function push(opts) {
            const o = opts || {}, more = {};
            for (let round = 0; round < 2; round++) {
                const rec = await self(), b = rec && rec.backup;
                if (!b) return { state: 'none' };
                if (b.off && !o.recreate) return { state: b.off };
                const device = await ownId(rec), { content, trimmed, max } = await collect(b.name), hash = await contentHash(content), core = await coreHash(content);
                if (trimmed.length) more.trimmed = trimmed;
                if (hash === b.hash && b.ver > 0 && !o.force && !b.off) return Object.assign({ state: 'current', ver: b.ver }, more);
                const base = b.off === 'deleted' ? 0 : b.ver, rev = b.rev + 1;
                let data = last && last.hash === hash && last.base === base && last.head === b.head ? last.data : null;
                if (!data) data = C.b64(assemble(b, await sealData(b.kd, fromB64(b.head), payloadOf(rec.core, device, content, rev), max)));
                last = { hash, base, head: b.head, data };
                // vor dem Senden merken: geht die Antwort verloren, ist dieser Stand als eigener erkennbar
                if (!(b.known || []).includes(hash)) await update(x => { if (x) x.known = (x.known || []).slice(-3).concat(hash); });
                let r = null;
                try { r = await call('backup_put', { device, data, base }); }
                catch (e) {
                    if (e.code !== 'conflict') throw e;
                    last = null;
                    // Der Server hat keine (mehr): gelöscht – nicht von selbst wieder anlegen
                    if (e.ver === 0) { await update(x => { if (x) Object.assign(x, { off: 'deleted', ver: 0, hash: '' }); }); return { state: 'deleted' }; }
                    if (round) throw e;
                }
                if (r) {
                    last = null;
                    // unter dem bisherigen Kopf gelungen → ein nie bestätigter Passwortwechsel (next) ist beim Server nicht angekommen
                    await update(x => { if (x && x.head === b.head) { Object.assign(x, { ver: r.ver, rev, hash, core, known: [hash], at: now(), off: '', trimmed }); delete x.next; } });
                    return Object.assign({ state: 'saved', ver: r.ver }, more);
                }
                if (o.auto) {
                    // Abrufe sind auf 10 je Tag begrenzt und müssen fürs Einspielen übrig bleiben
                    let over = false;
                    await update(x => { if (x && x.day) { over = (x.day.g || 0) >= AUTO_GETS; if (!over) x.day.g = (x.day.g || 0) + 1; } });
                    if (over) throw Object.assign(fail('conflict'), { later: true });
                }
                let use = null, got, x, head, payload;
                try { got = await fetchBlob(device); x = parse(got.bytes); head = C.b64(x.head); }
                catch (e) { if (!o.recreate || !Number.isInteger(e.ver)) throw e; got = { ver: e.ver }; }   // unlesbar, die Person ersetzt sie
                if (head === b.head) use = b;
                else if (b.next && head === b.next.head) { use = b.next; more.passwordChanged = true; }   // Passwortwechsel kam an, nur die Antwort nicht
                if (!use && !o.recreate) { await update(y => { if (y) y.off = 'password'; }); return { state: 'password' }; }
                if (use) {
                    try {
                        payload = await openData(use.kd, x.head, x.data);
                        if (payload.uid.toLowerCase() !== uid || payload.device !== device) throw fail('damaged');
                    } catch (e) { if (!o.recreate) throw e; payload = null; }
                }
                if (!payload) { delete more.passwordChanged; await update(y => { if (y) Object.assign(y, { ver: got.ver, off: '', hash: '' }); }); continue; }   // ausdrücklich ersetzen
                const merged = await mergeIn(payload, b), theirs = await contentHash(payload);
                more.added = merged.added; more.conflicts = merged.conflicts;
                await update(y => {
                    if (!y) return;
                    if (use === b.next && y.next && y.next.head === use.head) { Object.assign(y, y.next); delete y.next; }
                    Object.assign(y, { ver: got.ver, rev: Math.max(y.rev, payload.rev), hash: '', core: '', known: (y.known || []).slice(-2).concat(theirs) });
                });
            }
            throw fail('conflict');
        }

        const api = {
            async status() {
                const rec = await self(), b = rec && rec.backup;
                return b ? { configured: true, ver: b.ver, at: b.at, off: b.off || '', kind: fromB64(b.head)[7] === 1 ? 'password' : 'code', trimmed: b.trimmed || [] } : { configured: false, ver: 0, at: 0, off: '', kind: '', trimmed: [] };
            },
            async list() { const r = await call('backup_list', {}); return (r && r.items) || []; },

            create: opts => lock(async () => {
                const o = opts || {}, word = newSecret(o.secret, o.kind, o.names);
                if (!o.replace && (await store.isSetUp())) throw fail('exists');
                const salt = C.random(16), base = await stretch(word, salt, S.DEFAULT, e0, o);
                // ab hier kein Warten auf die Person: erzeugen, umhüllen, nicht auslesbar zurückladen, auslesbare Objekte fallen lassen
                const ready = o.prepared || null;   // Kopplung: die öffentlichen Schlüssel kennt die App schon
                let x = ready ? ready.x : await P.newBackupPair('X25519'), s = ready ? ready.s : await P.newBackupPair('Ed25519');
                const pub = { dh: x.pub, sig: s.pub }, device = await P.deviceId(pub.sig);
                if (ready && (ready.record.id !== device || ready.record.core.idDh.pub !== pub.dh)) throw fail('args');
                const head = makeHead(o.kind, salt, device, Math.floor(now() / 1000));
                const { kw, kd } = await subKeys(base, head);
                const dh = await wrap(x.priv, kw, head, 'dh'), sig = await wrap(s.priv, kw, head, 'sig');
                x = null; s = null;
                if (ready) {   // die Umhüllung gehört zu genau diesem Eintrag und lässt sich wirklich wieder öffnen
                    if (ready.record.core.idSig.pub !== pub.sig) throw fail('args');
                    await unwrap(sig, kw, head, 'sig', false);
                    await store.keys.restore({ data: dh.data, iv: dh.iv, aad: aadOf(head, 'dh'), key: kw });
                }
                const extra = { backup: Object.assign(material(head, dh, sig, kd), { ver: 0, rev: 0, hash: '', at: 0, off: '', name: String(o.name || '').slice(0, 80) }) };
                const rec = ready ? Object.assign({}, ready.record, extra) : await newRecord({
                    idDh: { pub: pub.dh, priv: await store.keys.restore({ data: dh.data, iv: dh.iv, aad: aadOf(head, 'dh'), key: kw }) },
                    idSig: { pub: pub.sig, priv: await unwrap(sig, kw, head, 'sig', false) },
                }, extra);
                if (!o.replace && (await store.isSetUp())) throw fail('exists');   // inzwischen anders eingerichtet (Kopplung in einem anderen Tab)
                // neues Gerät im selben Konto: Verlauf und Vertrauensliste bleiben (wie chat.setup), sonst wären abgelehnte Geräte wieder unauffällig
                await store.setup(o.replace ? { dev: rec } : { dev: rec, pins: Object.fromEntries((await store.list('pin')).map(y => [y.id, y.value])), keep: true });
                try { const r = await push({ force: true }); return { device, uploaded: r.state === 'saved' }; }
                catch (e) { return { device, uploaded: false, error: e }; }
            }),

            restore: opts => lock(async () => {
                const o = opts || {}, local = await self();
                if (local && (await ownId(local)) !== o.device) throw fail('exists');   // vor dem Abruf: kostet keinen Versuch
                const got = await fetchBlob(o.device), u = await unlock(got.bytes, o.secret, uid, e0, o), p = u.payload;
                if (o.confirm && !(await o.confirm(about(u, p)))) throw fail('aborted');
                const mat = material(u.info.head, u.info.dh, u.info.sig, u.kd), hash = await contentHash(p), lists = await fetchLists(p.pins, o);
                const core = await coreHash(p), backup = Object.assign({}, mat, { ver: got.ver, rev: p.rev, hash, core, known: [hash], at: p.at, off: '', name: String(p.name || '') });
                const done = { device: p.device, at: p.at };
                const now2 = await self();
                if (!!now2 !== !!local || (now2 && (await ownId(now2)) !== p.device)) throw fail('exists');   // inzwischen anders eingerichtet
                if (local) {
                    // dasselbe Gerät ist schon da: nur Fehlendes ergänzen, nie Schlüssel oder Sitzungen anfassen
                    const merged = await mergeIn(p, now2.backup, lists), pins = Object.fromEntries((await store.list('pin')).map(x => [x.id, x.value]));
                    await change(async t => {
                        for (const h of helloFor(pins, p.device)) await t.hello(h.person, h.device);
                        const rec = await t.get('dev', 'self'), b = rec.backup;
                        if (!b || (b.off && p.rev >= b.rev)) { rec.backup = Object.assign({}, backup, { hash: '', core: '', rev: Math.max(b ? b.rev : 0, p.rev) }); t.put('dev', 'self', rec); }
                    });
                    return Object.assign({ mode: 'merged', added: merged.added, conflicts: merged.conflicts, opened: merged.opened }, done, await finish());
                }
                const identity = {
                    idDh: { pub: p.ik_dh, priv: await store.keys.restore({ data: u.info.dh.data, iv: u.info.dh.iv, aad: aadOf(u.info.head, 'dh'), key: u.kw }) },
                    idSig: { pub: p.ik_sig, priv: u.sigKey },
                };
                // reset steht, bis die Webseite die neuen Schlüssel hat – übersteht Neuladen und Schließen
                const rec = await newRecord(identity, { reset: true, restoredAt: now(), backupAt: p.at, backup }), pins = {}, kv = Object.fromEntries(kvOf(p));
                let opened = 0;
                for (const [id, value] of Object.entries(p.pins)) { const r = checkListed(id, value, lists, null); pins[id] = r.pin; opened += r.opened; }
                // Gerät weg, Vertrauensliste noch da (Schlüssel verworfen nach „anderswo“, beschädigter Eintrag entfernt): ihre Entscheidungen zählen weiter
                for (const x of await store.list('pin')) pins[x.id] = own(pins, x.id) ? strictPin(x.value, pins[x.id]).pin : x.value;
                for (const x of await store.list('kv')) if (/^(rc_read:|al_)/.test(x.id)) kv[x.id] = own(kv, x.id) ? mergeKv(x.id, x.value, kv[x.id]) : x.value;
                await store.setup({ dev: rec, pins, kv, hello: helloFor(pins, p.device), keep: true });   // EINE Transaktion: ganz oder gar nicht; der Verlauf bleibt
                return Object.assign({ mode: 'restored', opened, added: { kv: Object.keys(kv).length, pins: Object.keys(pins).length }, prefs: p.prefs }, done, await finish());
            }),

            resume: () => lock(finish),

            probe: opts => lock(async () => {
                const o = opts || {}, got = await fetchBlob(o.device), u = await unlock(got.bytes, o.secret, uid, e0, o), local = await self();
                return Object.assign(about(u, u.payload), { thisDevice: !!local && (await ownId(local)) === u.payload.device });
            }),

            changePassword: opts => lock(async () => {
                const o = opts || {}, word = newSecret(o.newSecret, o.kind, o.names), rec = await self();
                if (!rec || !rec.backup) throw fail('setup');
                const device = await ownId(rec);
                let got = await fetchBlob(device);
                const u = await unlock(got.bytes, o.oldSecret, uid, e0, o);
                if (u.payload.device !== device) throw fail('device');
                const salt = C.random(16), base = await stretch(word, salt, S.DEFAULT, e0, o);
                const head = makeHead(o.kind, salt, device, Math.floor(now() / 1000)), k = await subKeys(base, head);
                // Moment 3: kurz auslesbar, sofort neu umhüllt
                const rewrap = async (part, what) => wrap(await unwrap(part, u.kw, u.info.head, what, true), k.kw, head, what);
                const mat = material(head, await rewrap(u.info.dh, 'dh'), await rewrap(u.info.sig, 'sig'), k.kd);
                const conflicts = new Set();
                let payload = u.payload;
                for (let round = 0; ; round++) {
                    const b0 = (await self()).backup;
                    for (const x of (await mergeIn(payload, b0)).conflicts) conflicts.add(x);
                    const r2 = await self(), { content, trimmed, max } = await collect(r2.backup.name), rev = Math.max(r2.backup.rev, payload.rev) + 1, hash = await contentHash(content);
                    const data = C.b64(assemble(mat, await sealData(k.kd, head, payloadOf(r2.core, device, content, rev), max)));
                    await update(x => { x.next = mat; x.known = (x.known || []).slice(-3).concat(hash); });   // falls die Antwort verloren geht
                    let r;
                    try { r = await call('backup_put', { device, data, base: got.ver }); }
                    catch (e) {
                        if (e.code !== 'conflict' || round || e.ver === 0) throw e;
                        got = await fetchBlob(device);
                        if (C.b64(parse(got.bytes).head) !== C.b64(u.info.head)) throw e;   // gleichzeitig anderswo geändert
                        payload = await openData(u.kd, u.info.head, parse(got.bytes).data);
                        continue;
                    }
                    last = null;
                    const core = await coreHash(content);
                    await update(x => { Object.assign(x, mat, { ver: r.ver, rev, hash, core, known: [hash], at: now(), off: '', trimmed }); delete x.next; });
                    return { ver: r.ver, conflicts: [...conflicts] };
                }
            }),

            reconnect: opts => lock(async () => {
                const o = opts || {}, rec = await self();
                if (!rec) throw fail('setup');
                const device = await ownId(rec), got = await fetchBlob(device), u = await unlock(got.bytes, o.secret, uid, e0, o);
                if (u.payload.device !== device) throw fail('device');
                // eine untergeschobene alte Fassung würde sonst ein abgelegtes (vielleicht bekanntes) Passwort wieder in Kraft setzen
                if (rec.backup && u.payload.rev < rec.backup.rev) throw fail('older', TEXT.rollback);
                const merged = await mergeIn(u.payload, rec.backup);
                const mat = material(u.info.head, u.info.dh, u.info.sig, u.kd), hash = await contentHash(u.payload);
                await update((b, r) => {
                    r.backup = Object.assign({}, mat, { ver: got.ver, rev: Math.max(b ? b.rev : 0, u.payload.rev), hash: '', core: '', known: [hash], at: b ? b.at : 0, off: '', name: b ? b.name : u.payload.name }, b && b.day ? { day: b.day, tried: b.tried } : {});
                });
                last = null;
                return { ver: got.ver, conflicts: merged.conflicts };
            }),

            refresh: opts => lock(() => push(Object.assign({}, opts, { auto: false }))),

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
                    const rec = await self();
                    if (rec && rec.backup && (o.all || (await ownId(rec)) === o.device)) await update((b, d) => { delete d.backup; });
                } catch (e) { if (!ours(e) || e.code !== 'locked') throw e; }
                last = null;
                return { deleted: (r && r.deleted) || 0 };
            }),
        };

        async function finish() {
            const rec = await self();
            if (!rec || !rec.reset) return { published: !!rec };
            if (!e0.publish) return { published: false };
            const body = Object.assign(P.bundle(rec.core), { reset: true });
            try { await e0.publish(body, { instance: await store.instance() }); }
            catch (e) { return { published: false, error: e }; }
            await change(async t => {
                const r = await t.get('dev', 'self');
                if (!r || !r.reset || r.id !== rec.id) return;   // der Ablauf hat selbst angemeldet und es schon vermerkt
                r.core = P.published(r.core, body);
                r.published = now();
                r.dirty = r.core.spk.id !== body.spk.id || r.core.pendingOpks.length > 0;
                delete r.reset;
                t.put('dev', 'self', r);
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
                    const rec = await self(), b = rec && rec.backup;
                    if (stopped || !b || b.off) return null;
                    const { content } = await collect(b.name), t = now();
                    if (b.ver > 0 && b.hash && (await contentHash(content)) === b.hash) return null;
                    // nur Gelesenes und Einstellungen: selten, sonst fehlte die Tagesmenge für Schlüssel und Entscheidungen
                    if (b.ver > 0 && b.core && (await coreHash(content)) === b.core && Math.abs(t - b.at) < QUIET_MS) return null;
                    const day = b.day && t - b.day.from < DAY_MS && t >= b.day.from ? b.day : { from: t, n: 0, g: 0 };
                    const wait = Math.max(b.tried && t >= b.tried ? b.tried + gap - t : 0, day.n >= AUTO_PER_DAY ? day.from + DAY_MS - t : 0);
                    if (wait > 0) return { wait };
                    await update(x => { if (x) Object.assign(x, { tried: t, day: { from: day.from, n: day.n + 1, g: day.g || 0 } }); });
                    return push({ auto: true });
                });
                if (!r) return;
                if (r.wait) schedule(r.wait); else tell(r);
            } catch (e) {
                if (e && e.code === 'locked') return;
                tell({ state: 'error', error: e });
                if (e && e.retry) schedule(e.code === 'rate' || e.later ? LATER_MS : RETRY_MS);
            }
        }
        return api;
    }

    return { create, generateCode, normalizeCode, lastGroupOk, checkPassword, header, strictPin, MIN_PASSWORD, MAX_BYTES, LOGN_NEW, LOGN_MAX_OPEN, TEXT: Object.freeze(Object.assign({}, TEXT)) };
}));
