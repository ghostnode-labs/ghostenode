/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E6-3 – die EINE Stelle zwischen den E6-Modulen (gc-roomcrypt.js, gc-albumcrypt.js) und dem, was sie nicht selbst bauen:
 * das Geräte-/Schlüssel-Modul aus E5 (window.GnE2E) und die Server-Aktionen aus E6-1/E6-2. Heißt dort etwas anders, wird NUR hier angepasst.
 *
 * Erwartet von E5 (GnE2E). ALLES ist Pflicht; fehlt eine Funktion oder „trust“, geht nichts (GcError code 'setup'):
 *   open() → { me, device: { id }, trust }
 *        Wirft, wenn nicht eingerichtet, gesperrt oder abgemeldet. Wird vor jeder Aktion neu gerufen, also immer den aktuellen Stand liefern.
 *        me      eigene Kennung, wie sie in Mitgliederlisten steht (VRChat-ID bzw. öffentliche gn_-Kennung)
 *        trust   Zahl oder Text ohne eigene Bedeutung: dauerhaft gespeichert, in allen Tabs gleich, nie ein Wert, den es schon gab (Zähler oder
 *                Zufall). Ändert sich bei JEDER Entscheidung über ein Gerät (angenommen, abgelehnt, widerrufen, Sicherheitsnummer verglichen,
 *                einfacherem Verfahren zugestimmt) in derselben Transaktion wie die Entscheidung, und nach einer eingespielten Sicherung.
 *                Danach nehmen Kanäle und Alben neue Sende-Schlüssel: Angenommene bekommen sie, Abgelehnte lesen nicht weiter mit.
 *   sendPayload(kennung, objekt) → [Gerätekennungen dieser Person, an die gesendet wurde]
 *        Steuernachricht (JSON, höchstens 20 000 Zeichen) über die 1:1-Sitzungen an alle bestätigten Geräte der Person UND die eigenen anderen
 *        bestätigten Geräte. NIE an abgelehnte, widerrufene oder noch nicht entschiedene. kennung = eigene: nur an die eigenen anderen Geräte.
 *        Fehler: kein Netz, Zeitablauf, HTTP 5xx, Anfragegrenze (429), abgelaufene Anmeldung (401) → retry = true. Chat gesperrt oder
 *        abgemeldet → code 'locked'. Beides wird nachgereicht. Entscheidung über ein Gerät offen oder alle abgelehnt → code 'TRUST'.
 *        Kein Gerät → code 'NODEV'. Alles andere gilt als endgültig.
 *   on(typ, fn)   je Typ genau ein Handler. fn(absender, objekt) für 'rkey', 'akey', 'akreq'; fn(absender, gerätekennung) für 'hello'.
 *        Der Absender ist von E5 geprüft, das sendende Gerät ist bestätigt (auch ein eigenes). Was von einem noch nicht entschiedenen Gerät
 *        kommt, hält E5 zurück und liefert es nach dem Annehmen; von abgelehnten Geräten kommt nie etwas an. Kopien der eigenen anderen
 *        Geräte (auch akreq) werden mit der eigenen Kennung zugestellt, nicht verworfen.
 *        'hello' = ein bestätigtes Gerät dieser Person hat die Sitzung neu aufgebaut → der laufende Kanal-Schlüssel geht noch einmal an sie.
 *        Umgekehrt schickt E5 selbst ein „hello“ an ein Gerät, wenn ihm etwas entgangen sein kann: nach einer eingespielten Sicherung, nach einer
 *        nicht lesbaren Nachricht und nach dem Wieder-Annehmen eines abgelehnten Geräts (dessen Schlüssel kamen in der Zwischenzeit nicht an).
 *        Rückgabe bei rkey, akey und hello: ein Promise, erfüllt = dauerhaft gespeichert. akreq gibt nichts zurück (die Antwort sendet selbst).
 *        Eine Nachricht lässt sich nur EINMAL entschlüsseln. Reihenfolge deshalb: entschlüsseln → Inhalt mit dem Sitzungsstand in einer
 *        Transaktion verschlüsselt in einen Eingang legen → beim Server bestätigen → Sperren loslassen → Handler rufen → erst wenn sein Promise
 *        erfüllt ist, aus dem Eingang streichen. Lehnt es ab oder ist (noch) kein Handler angemeldet (andere Seite offen, Tab geschlossen):
 *        im Eingang lassen und beim nächsten open(), Anmelden oder Abruf erneut zustellen, auch nach dem Neuladen;
 *        nach 30 Tagen verwerfen. Doppelte Zustellung schadet nicht.
 *   sign(bytes) → Uint8Array(64)         Ed25519 mit dem nicht auslesbaren Identitätsschlüssel DIESES Geräts
 *   pinnedKey(kennung, geraet)           auch für das eigene Gerät: der gepinnte öffentliche Ed25519-Schlüssel (Base64) oder ''/null.
 *                                        Ohne Pin gilt eine Signatur als „nicht bestätigt“: die Gerätekennung ist die Prüfsumme des Schlüssels,
 *                                        ein untergeschobener Schlüssel erscheint also immer als neues, nicht gepinntes Gerät.
 *                                        Abgelehnte, widerrufene und noch nicht entschiedene Geräte: IMMER ''. Sonst bleibt der Pin
 *                                        bestehen, auch wenn der Server das Gerät nicht mehr listet (ehemalige Mitglieder).
 *   knownKey(kennung, geraet)            wie pinnedKey, aber auch für abgelehnte, widerrufene und offene Geräte (der gemerkte Schlüssel). Liegt nur
 *                                        einer Meldung bei: wer jemanden ablehnt, muss ihn trotzdem nachprüfbar melden können. Nie ein Vertrauensurteil.
 *   learn(kennung)                       Geräteliste dieser Person holen, prüfen (Kennung, Signatur des Pre-Keys) und nach den Vertrauensregeln
 *                                        pinnen – wie vor dem Senden, nur ohne zu senden. Auch für die eigene Kennung (neue eigene Geräte bleiben
 *                                        offen). Wirft, wenn gerade nicht möglich. Für Absender, mit denen es noch keinen Kontakt gab.
 *   store.get/put/del(name)              JSON-Werte, verschlüsselt im Browser (get → null/undefined, wenn nichts da)
 *   store.getKey/putKey/delKey(name)     nicht auslesbare CryptoKey-Objekte (IndexedDB)
 *
 * Speicher – daran hängt, dass nie derselbe AES-Schlüssel mit demselben IV zweimal benutzt wird:
 *   - put/putKey/del/delKey sind erfüllt, wenn der Wert dauerhaft liegt: Ereignis „complete“ einer IndexedDB-Transaktion mit
 *     durability: 'strict', nicht schon „success“ der Anfrage. Klappt es nicht: ablehnen, nie still weitermachen. Danach wird verschlüsselt gesendet.
 *   - get/getKey lesen immer den gespeicherten Stand, auch den eines anderen Tabs: kein Zwischenspeicher je Tab.
 *   - Je Konto getrennt. Ein offenes GnE2E gehört fest zu einem Konto; nach Abmelden oder Kontowechsel (auch in einem anderen Tab) wirft jede
 *     Funktion mit code 'locked', nie landet etwas beim neuen Konto.
 *   - Wird das Gerät neu eingerichtet (neue Gerätekennung), löscht E5 vorher alles hier Genannte außer dem, was aus der Sicherung kommt.
 * Sperren: open, sendPayload, sign, pinnedKey, knownKey, learn und store dürfen nie auf eine Sperre warten, die E5 beim Aufruf eines Handlers
 *   hält, und umgekehrt: die Module rufen sie, während sie eigene Sperren („gc-e6:…“) halten, auf die auch die Handler warten.
 *
 * Namen im Speicher:
 *   rc_read:<raum>    empfangene Ketten (nur Lesen) + gesehene (Sitzung, Index)   → darf in die Schlüssel-Sicherung
 *   al_<album>        Album-Schlüssel, höchste Generation, bekannte Mitglieder   → darf in die Schlüssel-Sicherung
 *   rcsend:<raum>     EIGENE Sende-Kette (+ CryptoKey gleichen Namens)           → NIE sichern oder zurückspielen: ein alter Stand
 *                     würde denselben AES-Schlüssel mit demselben IV noch einmal benutzen.
 *   rcsend:index      Kanäle mit eigener Sende-Kette und offene „hello“ (für das Nachreichen nach dem Neuladen) → NIE sichern
 *   rc_new            Merkliste noch nie geöffneter Kanäle (Mengen-Grenze)          → muss nicht in die Sicherung
 *   Beim Einspielen einer Sicherung nur Namen anlegen, die es noch nicht gibt; vorhandene nie überschreiben. Danach „trust“ ändern.
 *
 * Fehlt dem Browser ein Verfahren (Ed25519, X25519 …), scheitert jede Aktion mit GcError code „unsupported“ und klarem Text.
 *
 * Für die Seite (E6-4): attach() an beiden Modulen einmal beim Laden, RoomCrypt.resume() nach jedem Entsperren (setzt unterbrochenes Verteilen fort),
 *   clear() beim Sperren und Abmelden. newMembers und newDevices (Personen mit neuem Gerät) aus history()/photos() sichtbar anzeigen: jede Liste
 *   kommt genau einmal. held = Entscheidung über ein Gerät offen, skipped = nicht erreicht.
 * Netz (vom Aufrufer, mit Sitzung + CSRF): net.call(aktion, daten) → JSON (wirft Error mit dem Text der Webseite),
 *   net.bin(aktion, daten) → Uint8Array. Aktionsnamen stehen unten in ACTIONS. Bei album_put ist daten.ct ein Uint8Array
 *   (als Datei-Feld „ct“ multipart senden), alles andere ist JSON. Vorübergehende Fehler (kein Netz, Zeitablauf, HTTP 5xx, 429, abgelaufene
 *   Anmeldung) tragen error.retry = true; alles andere gilt als endgültig, sonst blockierte ein akey für ein fremdes Album den Eingang für immer.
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
        roomMembers: 'enc_members', roomHistory: 'enc_history', roomSend: 'enc_send', roomReport: 'enc_report', roomPins: 'enc_pins',
        albumMembers: 'album_members', albumPhotos: 'album_photos', albumPhoto: 'album_photo', albumGet: 'album_get', albumPut: 'album_put', albumReport: 'album_report',
    });
    const NEED = ['open', 'sendPayload', 'on', 'sign', 'pinnedKey', 'knownKey', 'learn'], STORE = ['get', 'put', 'del', 'getKey', 'putKey', 'delKey'];
    const LEARN_GAP = 10 * 60000, LEARN_RETRY = 60000;   // unbekannte Absender: je Person höchstens alle 10 Minuten nachfragen, nach einem Fehler nach 1 Minute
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
        const setup = () => new C.GcError('Verschlüsselung ist nicht eingerichtet.', 'setup');
        const has = (o, names) => !!o && names.every(n => typeof o[n] === 'function');
        if (!has(e2e, NEED) || !has(e2e.store, STORE) || !has(net, ['call'])) throw setup();
        let account = '', capable = null;
        const learned = new Map();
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
                const trust = d && (typeof d.trust === 'string' || Number.isFinite(d.trust)) ? String(d.trust) : '';
                if (!me || !device || !trust) throw setup();
                account = me;
                return { me, device, trust: device + '|' + trust };   // Kennzeichen der eigenen Sende-Schlüssel: gilt nur für dieses Gerät und diese Entscheidungen
            },
            lock: (name, fn) => lock('gc-e6:' + account + ':' + name, fn),
            async sign(bytes) {
                const s = await e2e.sign(bytes);
                if (!s || s.length !== 64) throw new C.GcError('Signieren ist fehlgeschlagen.', 'sign');
                return new Uint8Array(s);
            },
            /** → Geräte der Person, an die gesendet wurde */
            async send(to, payload) { const l = await e2e.sendPayload(to, payload); return Array.isArray(l) ? l.filter(x => typeof x === 'string') : []; },
            on: (type, fn) => e2e.on(type, fn),
            /** (person, gerät, ik_sig aus der Server-Liste oder '' = nicht mehr gelistet) → Schlüssel, gegen den geprüft werden darf, sonst '' */
            async trustedKey(person, device, serverKey) {
                const pin = await e2e.pinnedKey(person, device);
                if (!(await fits(device, pin)) || (serverKey && serverKey !== pin)) return '';
                return pin;
            },
            /** Schlüssel, der einer Meldung beiliegt (kein Vertrauensurteil): laut Liste, sonst der gemerkte – passt immer zur Geräte-ID */
            async deviceKey(person, device, serverKey) {
                if (await fits(device, serverKey)) return serverKey;
                const known = await e2e.knownKey(person, device);
                return (await fits(device, known)) ? known : '';
            },
            /** Absender ohne gemerkten Schlüssel einmal nachschlagen; rows = Zeilen der Webseite. Ohne eigene Sperre rufen (geht ins Netz) */
            async learn(rows) {
                const seen = new Set();
                for (const r of rows) {
                    const person = String((r && r.author) || '').toLowerCase(), device = r && r.device, id = person + '|' + device, who = account + '|' + person;
                    if (!person || typeof device !== 'string' || !/^[0-9a-f]{16}$/.test(device) || seen.has(id)) continue;
                    seen.add(id);
                    if (Date.now() - (learned.get(who) || 0) < LEARN_GAP || await e2e.knownKey(person, device)) continue;
                    learned.set(who, Date.now());
                    try { await e2e.learn(person); } catch (e) { learned.set(who, Date.now() - LEARN_GAP + LEARN_RETRY); return; }   // gerade nicht prüfbar → „nicht bestätigt“
                }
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
