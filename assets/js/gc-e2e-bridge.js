/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E6-3 – die EINE Stelle zwischen den E6-Modulen (gc-roomcrypt.js, gc-albumcrypt.js) und dem, was sie nicht selbst bauen:
 * das Geräte-/Schlüssel-Modul aus E5 (window.GnE2E) und die Server-Aktionen aus E6-1/E6-2. Heißt dort etwas anders, wird NUR hier angepasst.
 *
 * Erwartet von E5 (GnE2E):
 *   open() → { me, device: { id } }      me = eigene Kennung, wie sie in Mitgliederlisten steht (VRChat-ID bzw. öffentliche gn_-Kennung);
 *                                        wirft, wenn nicht eingerichtet oder gesperrt
 *   sendPayload(kennung, objekt)         Steuernachricht über die 1:1-Sitzungen an alle Geräte der Person UND die eigenen anderen Geräte.
 *                                        NIE an abgelehnte oder noch nicht entschiedene Geräte. Kein Netz, Zeitablauf, HTTP 5xx oder
 *                                        Anfragegrenze (429): Fehler mit retry = true → wird nachgereicht. Entscheidung über ein Gerät
 *                                        offen: code 'TRUST'. Alles andere gilt als endgültig.
 *   on(typ, fn)                          fn(absender, objekt) für 'rkey', 'akey', 'akreq'; der Absender ist von E5 geprüft.
 *                                        'hello' (fn(absender)): ein bestätigtes Gerät dieser Person hat die Sitzung neu aufgebaut
 *                                        → der laufende Kanal-Schlüssel wird ihr noch einmal geschickt.
 *                                        Bei rkey/akey ist der Rückgabewert ein Promise: erst danach bestätigen („erst speichern, dann ack“),
 *                                        bei Ablehnung des Promise nicht bestätigen. akreq gibt nichts zurück (die Antwort sendet selbst).
 *   sign(bytes) → Uint8Array(64)         Ed25519 mit dem nicht auslesbaren Identitätsschlüssel DIESES Geräts
 *   store.get/put/del(name)              JSON-Werte, verschlüsselt im Browser, je Konto getrennt (get → null/undefined, wenn nichts da)
 *   store.getKey/putKey/delKey(name)     nicht auslesbare CryptoKey-Objekte (IndexedDB)
 *   pinnedKey(kennung, geraet)           PFLICHT, auch für das eigene Gerät: der gepinnte öffentliche Ed25519-Schlüssel (Base64) oder ''/null.
 *                                        Ohne Pin gilt eine Signatur als „nicht bestätigt“: die Gerätekennung ist die Prüfsumme des Schlüssels,
 *                                        ein untergeschobener Schlüssel erscheint also immer als neues, nicht gepinntes Gerät.
 *                                        Abgelehnte, widerrufene und noch nicht entschiedene Geräte: IMMER ''. Sonst bleibt der Pin
 *                                        bestehen, auch wenn der Server das Gerät nicht mehr listet (ehemalige Mitglieder).
 *
 * Namen im Speicher:
 *   rc_read:<raum>    empfangene Ketten (nur Lesen) + gesehene (Sitzung, Index)   → darf in die Schlüssel-Sicherung
 *   al_<album>        Album-Schlüssel, höchste Generation, bekannte Mitglieder   → darf in die Schlüssel-Sicherung
 *   rcsend:<raum>     EIGENE Sende-Kette (+ CryptoKey gleichen Namens)           → NIE sichern oder zurückspielen: ein alter Stand
 *                     würde denselben AES-Schlüssel mit demselben IV noch einmal benutzen.
 *
 *   store.put/putKey muss dauerhaft gespeichert sein, wenn das Promise erfüllt ist (danach wird verschlüsselt gesendet).
 * E5 darf beim Aufruf eines Handlers keine Sperre halten, die sendPayload braucht.
 * Fehlt dem Browser ein Verfahren (Ed25519, X25519 …), scheitert jede Aktion mit GcError code „unsupported“ und klarem Text.
 *
 * Netz (vom Aufrufer, mit Sitzung + CSRF): net.call(aktion, daten) → JSON (wirft Error mit dem Text der Webseite),
 *   net.bin(aktion, daten) → Uint8Array. Aktionsnamen stehen unten in ACTIONS. Bei album_put ist daten.ct ein Uint8Array
 *   (als Datei-Feld „ct“ multipart senden), alles andere ist JSON. Vorübergehende Fehler (kein Netz, Zeitablauf, HTTP 5xx) tragen
 *   error.retry = true; alles andere gilt als endgültig, sonst blockierte ein akey für ein fremdes Album den Briefkasten für immer.
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(root, node ? require('./gc-e2ecore.js') : root.GcE2ECore);
    if (node) module.exports = api;
    else root.GcE2EBridge = api;
}(typeof self !== 'undefined' ? self : this, function (root, C) {
    'use strict';

    const ACTIONS = Object.freeze({
        roomMembers: 'enc_members', roomHistory: 'enc_history', roomSend: 'enc_send', roomReport: 'enc_report',
        albumMembers: 'album_members', albumPhotos: 'album_photos', albumPhoto: 'album_photo', albumGet: 'album_get', albumPut: 'album_put', albumReport: 'album_report',
    });
    const queues = new Map();   // Ersatz für Web Locks außerhalb des Browsers (Tests in Node)

    /** Reihenfolge erzwingen, auch über Tabs hinweg */
    function lock(name, fn) {
        const locks = root && root.navigator && root.navigator.locks;
        // Fehler als Wert durchreichen: Firefox meldet sie sonst zusätzlich als „unbehandelt“ auf der Konsole
        if (locks) return locks.request(name, () => Promise.resolve().then(fn).then(v => ({ v }), e => ({ e }))).then(r => { if ('e' in r) throw r.e; return r.v; });
        if (root && root.document) return Promise.reject(new C.GcError(C.TOO_OLD, 'unsupported'));
        const run = (queues.get(name) || Promise.resolve()).then(fn);
        queues.set(name, run.catch(() => {}));
        return run;
    }

    function create(e2e, net) {
        if (!e2e || !net) throw new C.GcError('Verschlüsselung ist nicht eingerichtet.', 'setup');
        let account = '', capable = null;
        /** Gerätekennung = Prüfsumme des Schlüssels */
        const fits = async (device, key) => {
            const raw = C.unb64(key, 32);
            return !!raw && raw.length === 32 && (await C.sha256hex(raw)).slice(0, 16) === device;
        };
        return {
            /** bei jeder Aktion neu: erkennt „gesperrt“ sofort */
            async identity() {
                // ohne Ed25519 & Co. gäbe es sonst nur unverständliche Fehler oder scheinbar falsche Signaturen
                capable = capable || C.supported();
                try { await capable; } catch (e) { capable = null; throw e; }   // Fehlschlag nicht merken
                const d = await e2e.open();
                const me = d && typeof d.me === 'string' ? d.me.toLowerCase() : '';
                const device = d && d.device && typeof d.device.id === 'string' ? d.device.id : '';
                if (!me || !device) throw new C.GcError('Verschlüsselung ist nicht eingerichtet.', 'setup');
                account = me;
                return { me, device };
            },
            lock: (name, fn) => lock('gc-e6:' + account + ':' + name, fn),
            async sign(bytes) {
                const s = await e2e.sign(bytes);
                if (!s || s.length !== 64) throw new C.GcError('Signieren ist fehlgeschlagen.', 'sign');
                return new Uint8Array(s);
            },
            send: (to, payload) => e2e.sendPayload(to, payload),
            on: (type, fn) => e2e.on(type, fn),
            /** (person, gerät, ik_sig aus der Server-Liste oder '' = nicht mehr gelistet) → Schlüssel, gegen den geprüft werden darf, sonst '' */
            async trustedKey(person, device, serverKey) {
                const pin = typeof e2e.pinnedKey === 'function' ? await e2e.pinnedKey(person, device) : '';
                if (!(await fits(device, pin)) || (serverKey && serverKey !== pin)) return '';
                return pin;
            },
            /** Schlüssel, der einer Meldung beiliegt (kein Vertrauensurteil): laut Liste, sonst der gepinnte – passt immer zur Geräte-ID */
            async deviceKey(person, device, serverKey) {
                return (await fits(device, serverKey)) ? serverKey : this.trustedKey(person, device, '');
            },
            load: async name => { const v = await e2e.store.get(name); return v === undefined ? null : v; },
            save: (name, value) => e2e.store.put(name, value),
            drop: name => e2e.store.del(name),
            loadKey: async name => (await e2e.store.getKey(name)) || null,
            saveKey: (name, key) => e2e.store.putKey(name, key),
            dropKey: name => e2e.store.delKey(name),
            call: (what, data) => net.call(ACTIONS[what], data),
            bin: (what, data) => net.bin(ACTIONS[what], data),
        };
    }

    return { create, ACTIONS };
}));
