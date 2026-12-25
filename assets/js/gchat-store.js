/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B3 – Speicher des verschlüsselten Chats im Browser (IndexedDB), Schlüsselkasten, Ausgang und Eingang.
 * Eigene Umsetzung, ohne fremde Bibliothek. Vertrag: Kopf von gc-e2e-bridge.js. Vorher laden: gc-e2ecore.js, gchat-proto.js.
 *
 * Aufbau: EINE Datenbank „gchat“ mit zwei Ablagen.
 *   ctl  'current' = { acct, gen, at } (angemeldetes Konto, at = wann der Server die Kennung bestätigt hat),
 *        'acct:<hash>' = { sk, hk, locked } – sk = AES-256-GCM, hk = HMAC-SHA-256, beide nicht auslesbar.
 *   rec  Schlüssel [acct, Ablage, HMAC(Gruppe), HMAC(id)], Wert { v (Stempel), iv, ct, k: [CryptoKey …] } bzw. { v, key }.
 * Offen lesbar sind nur Ablage-Namen, Anzahl und Länge. Kennungen, Namen, Zeiten und Inhalte sind JSON unter sk mit zufälligem IV,
 * AAD „gcst1|<uid>|<Ablage>|<HMAC(Gruppe)>|<HMAC(id)>|<Stempel>“: ein Eintrag gilt nur an seinem Platz. Einen ÄLTEREN Stand desselben
 * Eintrags erkennt der Browser nicht (Kopie des ganzen Profils) – dafür ist der Sendezähler beim Server da.
 * Jede Transaktion prüft in sich selbst, ob Konto und Sperr-Stand noch passen: nach Sperren, Abmelden oder Kontowechsel (auch in einem
 * anderen Tab) schreibt und liefert eine alte Instanz nichts mehr (code 'locked').
 * Schreibende Transaktionen laufen mit durability 'strict'; ein Versprechen ist erst bei „complete“ erfüllt.
 * Grenze: Ein Skript, das auf dieser Herkunft läuft, kann alles lesen, was der Chat lesen kann (Verlauf, Ketten, Kanal-/Albumschlüssel),
 * nur die nicht auslesbaren Schlüssel nicht mitnehmen. exportKv gibt ihm nichts, was get/list nicht auch gäben.
 *
 * ---------------------------------------------------------------- Schnittstelle
 *   GChatStore.open({ uid, unlock?, confirmedAt?, forceWrap? }) → store
 *       uid = die vom Server bestätigte eigene Kennung. Macht dieses Konto zum aktuellen (andere Instanzen anderer Konten werden 'locked').
 *       confirmedAt = wann der Server das bestätigt hat (ms), ohne Angabe: Laden der Seite. Hat danach ein anderes Konto geöffnet, ist
 *       diese Seite veraltet: 'locked' mit stale = true, auch mit unlock → Seite neu laden. Date.now() nur nach frischer Server-Antwort.
 *       Nach lock() und signOut() nur mit unlock: true (Klick der Person bzw. frische Anmeldung, nie von selbst).
 *       forceWrap: Schlüsselkasten-Ersatzmodus erzwingen (Tests).
 *   GChatStore.destroy() → ganze Datenbank aller Konten löschen (geteiltes Gerät) · GChatStore.wipe(uid) · GChatStore.persist()
 *
 *   store.tx(async t => …)  EINE Änderung: läuft unter der Konto-Sperre, liest frisch, schreibt am Ende ALLES in EINER Transaktion.
 *       t.get(ablage, id) · t.has(ablage, id) · t.list(ablage, präfix?) → [{ id, at, value }] · t.put(ablage, id, wert, at?) · t.del(ablage, id)
 *       t.bumpTrust() · t.nextSeq() → Sendezähler · t.outbox({ to, device, body, msgs?: [≤ 50 { to, device, body }], … }) → id · t.inbox({ type, from, device, data }) → id
 *       t.seen(hash) → bool · t.markSeen(hash) · t.message(conv, { id, at, … }) · t.delMessage(conv, msg)
 *       t.hello(person, gerät, abstandMs?) · t.hellos() → [{ person, device, at }] · t.helloDone(person, gerät)
 *       t.dropSessions(person?) → { peers, outbox }   Sitzungen verwerfen („rueckgespult“, Wieder-Annehmen): merkt je Gerät ein „hello“ vor und
 *           nimmt noch nicht Gesendetes aus dem Ausgang (sein Schlüssel kann schon benutzt sein): aus dem Verlauf NEU verschlüsseln.
 *           'dev' samt eks bleibt unberührt. 'peer'-Einträge heißen deshalb „Person|Gerät“.
 *       ablage: [a-z]{1,20}. ids mit „Person|…“ beginnen lassen: Präfix „Person|“ liest dann nur diese Gruppe, andere Präfixe alles.
 *       Geänderte 'pin'-Einträge ändern „trust“ in derselben Transaktion von selbst: in 'pin' gehören nur Vertrauensdaten.
 *       Schlüssel aus store.keys nur in 'dev' und 'peer' und nur als { priv } ablegen (sonst gehen sie beim Umzug w → n verloren).
 *       In fn: kein Netz, kein store.tx, keine Module rufen; nach 60 s wird abgebrochen. Wirft fn oder fehlt ein await: nichts gespeichert.
 *   store.get/list wie oben, einzeln ohne Sperre · store.history(conv, limit?) · store.trust() · store.nextSeq()
 *   store.isSetUp() · store.setup({ dev, pins?, kv?, hello?, keep? }) (leert das Konto bis auf keep, neues Gerät) · store.instance() → Instanz-Kennung
 *   store.exportKv() → { rc_read:…, al_… } · store.importBackup({ kv, pins }) (nur neue Namen) → { kv, pins } Anzahl
 *   store.dropDamaged(ablage) → Anzahl   nicht mehr lesbare Einträge entfernen (nur auf Wunsch der Person)
 *   store.module = { get, put, del, getKey, putKey, delKey }   → GnE2E.store
 *   store.keys = { mode 'n'|'w', gen(), dh(priv, pub), adopt(auslesbarer Schlüssel), restore({ data, iv, aad, key }) } → opts.keys des Protokollkerns
 *       adopt/restore: nur Schlüssel aus GChatProto.newBackupPair (WebKit lädt private Schlüssel mit 0x00 am Anfang nicht; dort ausgeschlossen).
 *   store.flush(async (eintrag, signal) => …) → { sent, pending, failed }   Ausgang senden (gleicher Chiffretext bei Wiederholung)
 *       e.retry = true, Netzfehler von fetch, Abbruch oder 60 s ohne Ergebnis (signal bricht ab) → bleibt; nach 3 in Folge Schluss.
 *       Sonst endgültig: Eintrag bleibt mit „failed“ liegen, bis store.outboxDrop(id).
 *       Sendezähler (seq) ERST HIER mit store.nextSeq() ziehen, bei jeder Wiederholung neu – nie beim Vormerken: sonst käme eine
 *       wiederholte ältere Nummer nach einer neueren an und der Server meldete fälschlich „rueckgespult“.
 *   store.on(typ, fn) · store.setGate(async (from, device) => 'ok'|'hold'|'drop') · store.deliver()   Eingang zustellen
 *       Ohne Tor wird nichts zugestellt. Von selbst nur nach neuem Eingang, on() und setGate(): bei jedem Abruf deliver() rufen, sonst bleibt
 *       liegen, was einmal scheiterte. Tor/Handler länger als 60 s = gescheitert (kommt noch einmal, also doppelte Zustellung vertragen).
 *       Aus einem Handler nie auf deliver() warten.
 *
 * Empfang, je Nachricht EINE store.tx (nicht eine für den ganzen Abruf): GChatStore.bodyHash(body) (> 30 000 Zeichen: 'long' → bestätigen,
 *   nicht lesen) → in der tx: t.seen(hash)? → GChatProto.receive mit frisch gelesenem dev und peer → t.put dev, peer · t.inbox bzw. t.message ·
 *   t.markSeen(hash) → erst danach beim Server bestätigen. So ist der Klartext entweder ganz gespeichert oder die Nachricht noch da.
 *
 *   store.onLock(fn(was)) · store.lock() · store.signOut() · store.wipe() · store.close()
 *       was = 'setup': das Konto ist noch offen, diese Instanz aber überholt → neu öffnen (ohne unlock).
 *
 * Fehler: GcError mit code 'locked' | 'quota' | 'storage' | 'damaged' | 'conflict' | 'keys' | 'unsupported' | 'long' | 'args'; alle außer
 * 'long' und 'args' haben retry = true (nie ist die Nachricht schuld – der Protokollkern darf sie deshalb nicht verwerfen).
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(root, node ? require('./gc-e2ecore.js') : root.GcE2ECore, node ? require('./gchat-proto.js') : root.GChatProto);
    if (node) module.exports = api; else root.GChatStore = api;
}(typeof self !== 'undefined' ? self : this, function (root, C, P) {
    'use strict';

    const DB = 'gchat', DB_VERSION = 1, CHANNEL = 'gchat', OPEN_TIMEOUT_MS = 15000;
    const DAY_MS = 86400000, INBOX_MS = 30 * DAY_MS, SEEN_MS = 40 * DAY_MS, HISTORY_MAX = 500, HISTORY_SLACK = 50, NET_STOP = 3;
    const BODY_MAX = 30000;   // Grenze des Briefkastens: längere Texte weder lesen noch vormerken (der Server nähme sie nie an)
    /** Zeitgrenze für alles, was unter einer Sperre auf fremden Code wartet: fn von tx, Senden, Tor, Handler */
    const WAIT_MS = 60000;
    const LOADED = Date.now();   // Seite geladen = die Kennung war spätestens jetzt vom Server bestätigt (bfcache: bleibt alt, das ist gewollt)
    const KV_BACKUP = /^(rc_read:|al_)/;
    const KEEP = ['msg', 'mid', 'lines', 'unread', 'readsent', 'seen', 'held', 'heldinfo', 'grp', 'gpeer', 'gpend', 'gkey', 'gnote', 'gleft', 'gwait', 'delmark'];   // darf ein neues Gerät desselben Kontos übernehmen

    const TEXT = {
        locked: 'Der verschlüsselte Chat ist gesperrt.',
        quota: 'Der Speicher des Browsers ist voll. Gib Speicherplatz frei – bis dahin wird nichts gesendet oder empfangen.',
        storage: 'Der Browser kann hier nichts speichern (privater Modus, blockierte Website-Daten oder ein Fehler des Speichers).',
        damaged: 'Ein gespeicherter Eintrag des Chats ist beschädigt.',
        conflict: 'Der Stand wurde gleichzeitig geändert. Bitte noch einmal versuchen.',
        keys: 'Die Schlüssel dieses Browsers lassen sich gerade nicht benutzen.',
        unsupported: C.TOO_OLD,
        long: 'Die Nachricht ist zu lang.',
        args: 'Ungültiger Aufruf des Chat-Speichers.',
    };
    function fail(code) { const e = new C.GcError(TEXT[code], code); e.retry = code !== 'args' && code !== 'long'; return e; }
    const ours = e => e instanceof C.GcError;
    function mapError(e) {
        if (ours(e)) return e;
        const n = (e && e.name) || '';
        return fail(n === 'QuotaExceededError' || n === 'NS_ERROR_DOM_QUOTA_REACHED' ? 'quota' : 'storage');
    }

    const subtle = () => root.crypto.subtle;
    const xPair = extractable => C.newPair('X25519', ['deriveBits'], extractable);
    const stampNew = () => C.hex(C.random(8));
    const pad = (n, w) => String(n).padStart(w, '0');
    const isKey = v => !!v && typeof v === 'object' && Object.prototype.toString.call(v) === '[object CryptoKey]';
    const has = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
    /** alle Schlüssel, die mit diesen Teilen beginnen (Felder kommen in IndexedDB nach allen Texten) */
    const under = parts => root.IDBKeyRange.bound(parts, parts.concat([[]]));
    /** Netzfehler von fetch (TypeError) und Abbrüche (DOMException) sind nie endgültig, auch wenn sie nicht gekennzeichnet sind */
    const passing = e => !!e && (e.retry === true || e.net === true || e.name === 'TypeError' || (typeof root.DOMException === 'function' && e instanceof root.DOMException));
    function timed(p, onLate) {
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => { const e = fail('storage'); e.late = true; reject(e); if (onLate) onLate(); }, WAIT_MS);
            p.then(v => { clearTimeout(timer); resolve(v); }, e => { clearTimeout(timer); reject(e); });
        });
    }
    const call = fn => Promise.resolve().then(fn);

    // ---------------------------------------------------------------- Werte ↔ JSON + Schlüsselobjekte
    function pack(value, stamp) {
        const keys = [], tag = '$ck:' + stamp;
        const json = JSON.stringify(value, function (k, v) {
            if (isKey(v)) {
                if (v.type !== 'public' && v.extractable !== false) throw fail('args');   // nie einen auslesbaren Schlüssel ablegen
                return { [tag]: keys.push(v) - 1 };
            }
            if (ArrayBuffer.isView(v) || v instanceof ArrayBuffer) throw fail('args');     // ginge stillschweigend verloren
            return v;
        });
        if (json === undefined) throw fail('args');
        return { json, keys };
    }
    function unpack(json, keys, stamp) {
        const tag = '$ck:' + stamp;
        return JSON.parse(json, (k, v) => {
            if (v && typeof v === 'object' && has(v, tag)) {
                const key = keys && keys[v[tag]];
                if (!isKey(key)) throw fail('damaged');
                return key;
            }
            return v;
        });
    }

    // ---------------------------------------------------------------- IndexedDB
    function openDb() {
        return new Promise((resolve, reject) => {
            let done = false, req;
            const end = (err, db) => {
                if (done) { if (db) db.close(); return; }
                done = true; clearTimeout(timer);
                if (err) reject(mapError(err)); else resolve(db);
            };
            const timer = setTimeout(() => end(fail('storage')), OPEN_TIMEOUT_MS);
            try { req = root.indexedDB.open(DB, DB_VERSION); } catch (e) { end(e); return; }
            req.onupgradeneeded = () => {
                for (const n of ['ctl', 'rec']) if (!req.result.objectStoreNames.contains(n)) req.result.createObjectStore(n);
            };
            req.onsuccess = () => end(null, req.result);
            req.onerror = ev => { if (ev && ev.preventDefault) ev.preventDefault(); end(req.error || fail('storage')); };
        });
    }
    /** Verbindung, die sich nach einem Schließen durch den Browser neu aufbaut */
    function connection() {
        let db = null, pending = null, closed = false;
        const get = async () => {
            if (closed) throw fail('locked');
            if (db) return db;
            pending = pending || openDb().then(d => {
                if (closed) { d.close(); throw fail('locked'); }
                d.onversionchange = () => { d.close(); if (db === d) db = null; };   // Löschen der Datenbank nie blockieren
                d.onclose = () => { if (db === d) db = null; };
                db = d; return d;
            }).finally(() => { pending = null; });
            return pending;
        };
        /**
         * Eine Transaktion. body(tx, result, abort, guardedCb) läuft synchron; in den Rückrufen nur IndexedDB-Anfragen.
         * → erfüllt erst bei „complete“
         */
        async function run(stores, mode, body, retried) {
            const d = await get();
            let tx;
            try { tx = d.transaction(stores, mode, mode === 'readwrite' ? { durability: 'strict' } : undefined); }
            catch (e) {
                if (!retried && e && e.name === 'InvalidStateError') { if (db === d) db = null; return run(stores, mode, body, true); }
                throw mapError(e);
            }
            return new Promise((resolve, reject) => {
                let out, failure = null;
                const abort = e => { failure = failure || mapError(e); try { tx.abort(); } catch (x) { /* schon beendet */ } };
                const cb = fn => ev => { try { fn(ev.target.result); } catch (e) { abort(e); } };
                tx.oncomplete = () => resolve(out);
                tx.onabort = () => reject(failure || mapError(tx.error || { name: 'AbortError' }));
                tx.onerror = ev => { failure = failure || mapError(ev.target && ev.target.error); };
                try { body(tx, v => { out = v; }, abort, cb); } catch (e) { abort(e); }
            });
        }
        return { run, close() { closed = true; if (db) db.close(); db = null; } };
    }

    function locker(locks) {
        // Fehler als Wert durchreichen: Firefox meldet sie sonst zusätzlich als „unbehandelt“ auf der Konsole
        return (name, fn) => locks.request(name, () => Promise.resolve().then(fn).then(v => ({ v }), e => ({ e }))).then(r => { if ('e' in r) throw r.e; return r.v; });
    }

    async function accountId(uid) {
        if (typeof uid !== 'string' || !/^[A-Za-z0-9_-]{1,80}$/.test(uid)) throw fail('args');
        return (await C.sha256hex('gcst1|' + uid.toLowerCase())).slice(0, 32);
    }
    function environment() {
        if (!root.indexedDB || !root.IDBKeyRange) throw fail('storage');
        if (!root.crypto || !root.crypto.subtle || !root.navigator || !root.navigator.locks) throw fail('unsupported');
    }
    function announce(channel, msg) { try { if (channel) channel.postMessage(msg); } catch (e) { /* nur ein Hinweis: die Prüfung steckt in jeder Transaktion */ } }
    const newChannel = () => { try { return typeof root.BroadcastChannel === 'function' ? new root.BroadcastChannel(CHANNEL) : null; } catch (e) { return null; } };

    // ---------------------------------------------------------------- Löschen
    function wipeIn(tx, acct) {
        const ctl = tx.objectStore('ctl');
        tx.objectStore('rec').delete(under([acct]));
        ctl.delete('acct:' + acct);
        const q = ctl.get('current');
        // nur löschen, nie schreiben: Löschen muss auch bei vollem Speicher gehen (ohne „current“ sind alle Instanzen gesperrt)
        q.onsuccess = () => { if (q.result && q.result.acct === acct) ctl.delete('current'); };
    }
    async function wipe(uid) {
        environment();
        const acct = await accountId(uid), conn = connection(), channel = newChannel();
        try { await conn.run(['ctl', 'rec'], 'readwrite', tx => wipeIn(tx, acct)); announce(channel, { acct, what: 'wipe' }); }
        finally { conn.close(); if (channel) channel.close(); }
    }
    function destroy() {
        environment();
        return new Promise((resolve, reject) => {
            let req;
            const channel = newChannel();
            announce(channel, { acct: '*', what: 'wipe' });
            const timer = setTimeout(() => reject(fail('storage')), OPEN_TIMEOUT_MS);
            const end = err => { clearTimeout(timer); if (channel) channel.close(); if (err) reject(mapError(err)); else resolve(); };
            try { req = root.indexedDB.deleteDatabase(DB); } catch (e) { end(e); return; }
            req.onsuccess = () => end();
            req.onerror = () => end(req.error || fail('storage'));
        });
    }
    /** nach einem Klick rufen: bittet den Browser, die Daten nicht von selbst zu löschen → true/false */
    async function persist() {
        try {
            const s = root.navigator && root.navigator.storage;
            if (!s || !s.persist) return false;
            return (await s.persisted()) || (await s.persist());
        } catch (e) { return false; }
    }

    // ---------------------------------------------------------------- öffnen
    async function open(opts) {
        const o = opts || {};
        environment();
        await C.supported();
        const uid = String(o.uid || '').toLowerCase(), acct = await accountId(uid);
        const conn = connection(), lock = locker(root.navigator.locks);
        const channel = newChannel();
        const confirmed = Math.min(Date.now(), Number.isFinite(o.confirmedAt) ? o.confirmedAt : LOADED);
        try {
            const candidate = await subtle().generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
            const names = await subtle().generateKey({ name: 'HMAC', hash: 'SHA-256', length: 256 }, false, ['sign']);
            const session = await conn.run(['ctl'], 'readwrite', (tx, result, abort, cb) => {
                const ctl = tx.objectStore('ctl');
                ctl.get('acct:' + acct).onsuccess = cb(found => {
                    const a = found || { sk: candidate, hk: names, locked: false };
                    if (a.locked && o.unlock !== true) return abort(fail('locked'));
                    if (!isKey(a.sk) || !isKey(a.hk)) return abort(fail('damaged'));
                    ctl.get('current').onsuccess = cb(cur => {
                        const same = !!cur && cur.acct === acct, at = (cur && cur.at) || 0;
                        // Diese Seite ist älter als der Kontowechsel: sie holt ihr Konto nicht zurück (auch nicht mit unlock), nur neu geladen
                        if (!same && at > confirmed && at <= Date.now()) { const e = fail('locked'); e.stale = true; return abort(e); }
                        const gen = same ? cur.gen : stampNew();
                        if (!same) { ctl.put({ acct, gen, at: confirmed }, 'current'); announce(channel, { acct, what: 'switch' }); }
                        if (!found || a.locked) ctl.put({ sk: a.sk, hk: a.hk, locked: false }, 'acct:' + acct);
                        result({ sk: a.sk, hk: a.hk, gen, later: same && (confirmed > at || at > Date.now()) });
                    });
                });
            });
            // jüngere Bestätigung merken; klappt das bei vollem Speicher nicht, geht das Öffnen trotzdem
            if (session.later) await conn.run(['ctl'], 'readwrite', (tx, result, abort, cb) => {
                const ctl = tx.objectStore('ctl');
                ctl.get('current').onsuccess = cb(cur => { if (cur && cur.acct === acct && cur.gen === session.gen) ctl.put(Object.assign({}, cur, { at: confirmed }), 'current'); });
            }).catch(e => { if (e.code !== 'quota') throw e; });
            const store = create({ uid, acct, sk: session.sk, hk: session.hk, gen: session.gen, conn, lock, channel });
            await store._init(o.forceWrap === true);
            return store;
        } catch (e) {
            conn.close(); if (channel) channel.close();
            throw mapError(e);
        }
    }

    function create(env) {
        const { uid, acct, sk, hk, conn, lock, channel } = env;
        let gen = env.gen, dead = false, mode = 'n', kek = null;
        const handlers = Object.create(null), lockListeners = [];
        let gate = null, delivering = null, again = false;

        // ------------------------------------------------------------ Prüfung in jeder Transaktion
        /** ruft then() nur, wenn Konto und Sperr-Stand noch passen – sonst Abbruch 'locked'. stores enthält immer 'ctl' */
        function guarded(tx, abort, cb, then) {
            const ctl = tx.objectStore('ctl');
            let cur;
            ctl.get('current').onsuccess = cb(v => { cur = v; });
            ctl.get('acct:' + acct).onsuccess = cb(a => {
                if (dead || !cur || cur.acct !== acct || cur.gen !== gen || !a || a.locked) return abort(fail('locked'));
                then(ctl, cur);
            });
        }
        const txRun = (mode2, body) => {
            if (dead) return Promise.reject(fail('locked'));
            return conn.run(['ctl', 'rec'], mode2, (tx, result, abort, cb) => guarded(tx, abort, cb, (ctl, cur) => body(tx.objectStore('rec'), result, abort, cb, ctl, cur)));
        };
        const alive = () => txRun('readonly', () => {});
        /** alle anderen offenen Instanzen dieses Kontos ungültig machen (sie müssen neu öffnen) */
        const renew = next => (ctl, cur) => { ctl.put({ acct, gen: next, at: cur.at || 0 }, 'current'); };

        // ------------------------------------------------------------ Suchschlüssel
        /** Kennungen, Namen und Zeiten stehen nie offen in der Datenbank: [acct, Ablage, HMAC(Gruppe), HMAC(id)]. Gruppe = Teil der id bis zum
         *  ersten „|“ (Person, Unterhaltung); bei 'kv': darf in die Sicherung oder nicht. Nur ganze Gruppen lassen sich gezielt lesen. */
        const groupOf = (space, id) => (space === 'kv' ? (KV_BACKUP.test(id) ? 'b' : '') : id.slice(0, id.indexOf('|') + 1));
        const tag = async text => C.hex(new Uint8Array(await subtle().sign('HMAC', hk, C.utf8(text))).subarray(0, 16));
        const groupTag = (space, group) => tag('g|' + space + '|' + group);
        async function keyOf(space, id) {
            if (typeof space !== 'string' || !/^[a-z]{1,20}$/.test(space) || typeof id !== 'string') throw fail('args');
            const [g, i] = await Promise.all([groupTag(space, groupOf(space, id)), tag('i|' + space + '|' + id)]);
            return [acct, space, g, i];
        }
        const readKey = key => txRun('readonly', (s, result, abort, cb) => { s.get(key).onsuccess = cb(v => result(v)); });
        const deleteKey = key => txRun('readwrite', s => { s.delete(key); });

        // ------------------------------------------------------------ Verschlüsseln
        const aad = (key, v) => C.utf8(['gcst1', uid, key[1], key[2], key[3], v].join('|'));
        /** → { key, value } fertig zum Ablegen; Name und Zeit liegen mit im Chiffretext */
        async function seal(space, id, value, at) {
            const key = await keyOf(space, id), v = stampNew(), p = pack({ i: id, a: at, d: value }, v), iv = C.random(12);
            const ct = new Uint8Array(await subtle().encrypt({ name: 'AES-GCM', iv, additionalData: aad(key, v), tagLength: 128 }, sk, C.utf8(p.json)));
            return { key, value: { v, iv, ct, k: p.keys } };
        }
        /** → { id, at, value } */
        async function unseal(key, r) {
            try {
                const plain = await subtle().decrypt({ name: 'AES-GCM', iv: r.iv, additionalData: aad(key, r.v), tagLength: 128 }, sk, r.ct);
                const o = unpack(C.text(new Uint8Array(plain)), r.k, r.v);
                return { id: o.i, at: o.a, value: o.d };
            } catch (e) { throw fail('damaged'); }
        }
        async function get(space, id) {
            const key = await keyOf(space, id), r = await readKey(key);
            return r === undefined ? null : (await unseal(key, r)).value;
        }
        /** ungelesene Zeilen [{ key, r }]; Anfang mit „|“ → nur diese Gruppe, sonst die ganze Ablage */
        async function listRaw(space, prefix) {
            const p = prefix || '', bar = space === 'kv' ? -1 : p.indexOf('|');
            const at = under(bar < 0 ? [acct, space] : [acct, space, await groupTag(space, p.slice(0, bar + 1))]);
            return txRun('readonly', (s, result, abort, cb) => {
                let keys;
                s.getAllKeys(at).onsuccess = cb(v => { keys = v; });
                s.getAll(at).onsuccess = cb(v => result(v.map((r, i) => ({ key: keys[i], r }))));
            });
        }
        const byId = (a, b) => (a.id < b.id ? -1 : a.id > b.id ? 1 : 0);
        async function decode(rows, prefix) {
            const out = [], damaged = [];
            await Promise.all(rows.map(async ({ key, r }) => {
                try { const x = await unseal(key, r); if (x.id.startsWith(prefix || '')) out.push(x); } catch (e) { damaged.push({ key }); }
            }));
            out.sort(byId);
            out.damaged = damaged;
            return out;
        }
        /** → [{ id, at, value }] nach id; nicht lesbare Einträge stehen in .damaged (ohne Namen) und werden nie stillschweigend gelöscht */
        const list = async (space, prefix) => decode(await listRaw(space, prefix), prefix);

        // ------------------------------------------------------------ die eine Änderung
        /** Schreibt ohne die Konto-Sperre zu nehmen; der Aufrufer hält sie (tx) oder braucht sie nicht (ein einzelner Wert) */
        async function commit(writes, reads, more) {
            const sealed = await Promise.all([...writes.values()].map(async w => (w.del ? { key: await keyOf(w.space, w.id) } : seal(w.space, w.id, w.value, w.at))));
            await txRun('readwrite', (s, result, abort, cb, ctl, cur) => {
                const checks = [...reads.values()];
                const apply = () => {
                    for (const w of sealed) if (w.value === undefined) s.delete(w.key); else s.put(w.value, w.key);
                    if (more) more(ctl, cur);
                };
                let left = checks.length;
                if (!left) return apply();
                for (const c of checks) {
                    s.get(c.key).onsuccess = cb(now => {
                        if ((now ? now.v : null) !== c.v) return abort(fail('conflict'));
                        if (!--left) apply();
                    });
                }
            });
        }

        async function change(fn, more) {
            await alive();
            const reads = new Map(), writes = new Map();
            let bump = false, counters = null, open2 = true, pending = 0;
            const k = (space, id) => space + '\u0000' + id;
            const use = () => { if (!open2) throw fail('args'); };
            /** Stempel merken (für die Prüfung beim Schreiben) */
            const note = (key, r) => { const n = key.join('|'); if (!reads.has(n)) reads.set(n, { key, v: r ? r.v : null }); };
            const raw = async (space, id) => { const key = await keyOf(space, id), r = await readKey(key); note(key, r); return { key, r }; };
            const t = {
                async get(space, id) {
                    use();
                    const w = writes.get(k(space, id));
                    if (w) return w.del ? null : clone(w.value);
                    const { key, r } = await raw(space, id);
                    return r === undefined ? null : (await unseal(key, r)).value;
                },
                async list(space, prefix) {
                    use();
                    const rows = await listRaw(space, prefix);
                    for (const { key, r } of rows) note(key, r);
                    const items = await decode(rows, prefix), found = new Map(items.map(x => [x.id, x]));
                    for (const w of writes.values()) {
                        if (w.space !== space || !w.id.startsWith(prefix || '')) continue;
                        if (w.del) found.delete(w.id); else found.set(w.id, { id: w.id, at: w.at, value: clone(w.value) });
                    }
                    const out = [...found.values()].sort(byId);
                    out.damaged = items.damaged;
                    return out;
                },
                /** gibt es den Eintrag (auch einen beschädigten)? */
                async has(space, id) {
                    use();
                    const w = writes.get(k(space, id));
                    return w ? !w.del : (await raw(space, id)).r !== undefined;
                },
                put(space, id, value, at) {
                    use();
                    if (typeof space !== 'string' || typeof id !== 'string' || value === undefined) throw fail('args');
                    // clone meldet Ungültiges gleich an der Stelle
                    writes.set(k(space, id), { space, id, value: clone(value), at: at === undefined ? Date.now() : at });
                },
                del(space, id) { use(); writes.set(k(space, id), { space, id, del: true }); },
                bumpTrust() { use(); bump = true; },
                nextSeq: () => t._count('seq'),
                async _count(name) {
                    // EIN Stand für alle, auch bei Promise.all: sonst bekämen zwei Einträge dieselbe Nummer und einer ginge verloren
                    counters = counters || t.get('meta', 'counters').then(v => v || {});
                    const c = await counters;
                    use();
                    c[name] = (c[name] || 0) + 1;
                    t.put('meta', 'counters', c);
                    return c[name];
                },
                async outbox(entry) {
                    if (!entry || typeof entry.to !== 'string' || typeof entry.device !== 'string' || typeof entry.body !== 'string') throw fail('args');
                    // Gruppen: mehrere Empfänger in einer Sendung
                    if (entry.msgs !== undefined && !(Array.isArray(entry.msgs) && entry.msgs.length && entry.msgs.length <= 50 && entry.msgs.every(m => m && typeof m.to === 'string' && typeof m.device === 'string' && typeof m.body === 'string'))) throw fail('args');
                    if (entry.body.length > BODY_MAX || (entry.msgs || []).some(m => m.body.length > BODY_MAX)) throw fail('long');
                    const id = pad(await t._count('out'), 16);
                    t.put('outbox', id, entry);
                    return id;
                },
                async inbox(entry) {
                    if (!entry || typeof entry.type !== 'string' || typeof entry.from !== 'string') throw fail('args');
                    const id = pad(await t._count('in'), 16);
                    t.put('inbox', id, entry);
                    return id;
                },
                /** „hello“ vormerken → vorgemerkt? gapMs: nicht, wenn das letzte an dieses Gerät jünger ist (Neuaufbau kann der Server auslösen) */
                async hello(person, device, gapMs) {
                    const id = peerId(person, device), old = await t.get('hello', id), now = Date.now();
                    if (old && (old.open || (gapMs && Math.abs(now - old.at) < gapMs))) return old.open;
                    t.put('hello', id, { open: true, at: now });
                    return true;
                },
                hellos: async () => (await t.list('hello')).filter(x => x.value.open).map(x => { const i = x.id.lastIndexOf('|'); return { person: x.id.slice(0, i), device: x.id.slice(i + 1), at: x.value.at }; }),
                /** in derselben Änderung rufen, die das „hello“ in den Ausgang legt */
                helloDone(person, device) { t.put('hello', peerId(person, device), { open: false, at: Date.now() }); },
                async dropSessions(person) {
                    const of = person === undefined ? '' : peerId(person, ''), peers = (await t.list('peer', of)).map(x => x.id), outbox = [];
                    for (const id of peers) {
                        t.del('peer', id);
                        const i = id.lastIndexOf('|');
                        if (i > 0) await t.hello(id.slice(0, i), id.slice(i + 1));
                    }
                    for (const x of await t.list('outbox')) if (!of || x.value.to + '|' === of) { outbox.push(x.value); t.del('outbox', x.id); }
                    return { peers, outbox };
                },
                seen: hash => t.has('seen', hash),
                markSeen(hash) { t.put('seen', hash, 1); },
                message(conv, msg) { t.put('msg', msgId(conv, msg), msg, msg.at); },
                delMessage(conv, msg) { t.del('msg', msgId(conv, msg)); },
            };
            // Vergessenes await: der Sitzungsstand wäre gespeichert, die Nachricht nicht → dann lieber nichts speichern
            for (const n of ['get', 'list', 'has', '_count', 'outbox', 'inbox', 'hello', 'hellos', 'dropSessions']) {
                const f = t[n];
                t[n] = (...a) => { pending++; return f(...a).finally(() => { pending--; }); };
            }
            let result;
            try {
                result = await timed(call(() => fn(t)));   // hängt fn (Netz, store.tx in tx), wird die Sperre frei und nichts gespeichert
                if (pending) throw fail('args');
            } finally { open2 = false; }

            // Änderungen an den Vertrauensdaten → „trust“ in derselben Transaktion
            for (const w of writes.values()) {
                if (bump || w.space !== 'pin') continue;
                const { key, r } = await raw('pin', w.id);
                const before = r === undefined ? null : await unseal(key, r).then(x => x.value, () => undefined);
                if (before === undefined || JSON.stringify(before) !== JSON.stringify(w.del ? null : w.value)) bump = true;
            }
            if (bump) writes.set(k('meta', 'trust'), { space: 'meta', id: 'trust', value: { t: C.hex(C.random(16)) }, at: Date.now() });
            // Verlauf je Unterhaltung begrenzen; mit Spielraum, damit nicht jede Nachricht den ganzen Verlauf entschlüsselt
            const convs = new Set([...writes.values()].filter(w => w.space === 'msg' && !w.del).map(w => groupOf('msg', w.id)));
            for (const group of convs) {
                const mine = [...writes.values()].filter(w => w.space === 'msg' && w.id.startsWith(group)), rows = await listRaw('msg', group);
                if (rows.length + mine.length <= HISTORY_MAX + HISTORY_SLACK) continue;
                const ids = new Set((await decode(rows)).map(x => x.id));
                for (const w of mine) if (w.del) ids.delete(w.id); else ids.add(w.id);
                for (const id of [...ids].sort().slice(0, Math.max(0, ids.size - HISTORY_MAX))) writes.set(k('msg', id), { space: 'msg', id, del: true });
            }
            if (writes.size) await commit(writes, reads, more); else await alive();
            if ([...writes.values()].some(w => w.space === 'inbox' && !w.del)) { announce(channel, { acct, what: 'inbox' }); kick(); }
            return result;
        }
        /** Kopie mit denselben Schlüsselobjekten: was fn hinterher noch an seinem Objekt ändert, wird nicht gespeichert */
        function clone(value) {
            const mark = stampNew(), p = pack(value, mark);   // Zufallsmarke: fremde Daten können keinen Schlüssel-Verweis vortäuschen
            return unpack(p.json, p.keys, mark);
        }
        function msgId(conv, msg) {
            if (typeof conv !== 'string' || !conv || conv.includes('|') || !msg || !Number.isSafeInteger(msg.at) || msg.at < 0 || typeof msg.id !== 'string') throw fail('args');
            return conv + '|' + pad(msg.at, 15) + '|' + msg.id;
        }
        function peerId(person, device) {
            if (typeof person !== 'string' || !person || person.includes('|') || typeof device !== 'string' || device.includes('|')) throw fail('args');
            return person + '|' + device;
        }
        const tx = fn => lock('gchat:' + acct, () => change(fn));

        // ------------------------------------------------------------ Schlüsselkasten
        const X = { name: 'X25519' };
        const gcm = (iv, aadBytes) => (aadBytes ? { name: 'AES-GCM', iv, additionalData: aadBytes } : { name: 'AES-GCM', iv });
        async function loadKek() {
            if (kek) return kek;
            const at = await keyOf('meta', 'kek'), found = await readKey(at);
            if (found && isKey(found.key)) { kek = found.key; return kek; }
            const fresh = await subtle().generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
            kek = await txRun('readwrite', (s, result, abort, cb) => {
                s.get(at).onsuccess = cb(v => {
                    if (v && isKey(v.key)) return result(v.key);
                    s.put({ v: stampNew(), key: fresh }, at);
                    result(fresh);
                });
            });
            return kek;
        }
        const unwrapX = (blob, key, extractable) => subtle().unwrapKey('pkcs8', C.unb64(blob.w), key, gcm(C.unb64(blob.iv)), X, extractable, ['deriveBits']);
        async function wrapX(privateKey, key) {
            const iv = C.random(12);
            return { w: C.b64(new Uint8Array(await subtle().wrapKey('pkcs8', privateKey, key, gcm(iv)))), iv: C.b64(iv) };
        }
        /** umhüllen und sofort gegenprüfen: ein Schlüssel, den der Browser nicht mehr laden kann, darf nie gespeichert werden */
        async function wrapChecked(privateKey, key) {
            const blob = await wrapX(privateKey, key);
            await unwrapX(blob, key, false);
            return blob;
        }
        const keyGuard = async fn => { try { await alive(); return await fn(); } catch (e) { throw ours(e) ? e : fail('keys'); } };
        async function adoptKey(privateKey) {
            if (!isKey(privateKey) || privateKey.extractable !== true) throw fail('args');
            if (mode === 'w') return wrapChecked(privateKey, await loadKek());
            const once = await subtle().generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
            return unwrapX(await wrapX(privateKey, once), once, false);
        }
        const keys = {
            get mode() { return mode; },
            gen: () => keyGuard(async () => {
                if (mode === 'n') return P.webKeys.gen();
                const k = await loadKek();
                for (let left = 20; left; left--) {
                    const p = await xPair(true);
                    const priv = await wrapX(p.privateKey, k);
                    // WebKit lädt private Schlüssel, die mit 0x00 beginnen, nicht: sofort gegenprüfen und sonst neu würfeln
                    try { await unwrapX(priv, k, false); } catch (e) { continue; }
                    return { pub: C.b64(new Uint8Array(await subtle().exportKey('raw', p.publicKey))), priv };
                }
                throw fail('keys');
            }),
            dh: (priv, pub) => keyGuard(async () => {
                const key = isKey(priv) ? priv : await unwrapX(priv, await loadKek(), false);
                return P.webKeys.dh(key, pub);
            }),
            adopt: privateKey => keyGuard(() => adoptKey(privateKey)),
            /** X25519-Schlüssel aus der Sicherung (PKCS#8, AES-GCM-umhüllt mit key, Verwendung 'unwrapKey') */
            restore: ({ data, iv, aad: aadBytes, key }) => keyGuard(async () => {
                const k = await subtle().unwrapKey('pkcs8', data, key, gcm(iv, aadBytes), X, mode === 'w', ['deriveBits']);
                return mode === 'w' ? wrapChecked(k, await loadKek()) : k;
            }),
        };

        /** Selbsttest: lässt sich ein X25519-Schlüssel ablegen und nach dem Lesen noch benutzen? */
        async function probe() {
            const at = await keyOf('meta', 'probe');
            try {
                const p = await xPair(false), other = await xPair(false);
                await txRun('readwrite', s => { s.put({ v: stampNew(), key: p.privateKey }, at); });
                const got = await readKey(at);
                await subtle().deriveBits({ name: 'X25519', public: other.publicKey }, got.key, 256);
                return true;
            } catch (e) {
                if (ours(e) && (e.code === 'locked' || e.code === 'quota')) throw e;
                return false;
            } finally { await deleteKey(at).catch(() => {}); }
        }
        /** Ersatzmodus → direkt: alle umhüllten Schlüssel ({ priv: { w, iv } }, gleich wo in 'dev' und 'peer') in EINER Transaktion umziehen */
        async function migrate() {
            const k = await loadKek(), next = stampNew();
            async function direct(o) {
                if (!o || typeof o !== 'object' || isKey(o)) return;
                for (const [n, v] of Object.entries(o)) {
                    if (n === 'priv' && v && typeof v.w === 'string' && typeof v.iv === 'string') o.priv = await unwrapX(v, k, false);
                    else await direct(v);
                }
            }
            await change(async t => {
                for (const space of ['dev', 'peer']) {
                    const items = await t.list(space);
                    if (items.damaged.length) throw fail('damaged');
                    for (const x of items) { await direct(x.value); t.put(space, x.id, x.value, x.at); }
                }
                t.put('meta', 'keybox', { mode: 'n' });
                t.del('meta', 'kek');
            }, renew(next));   // andere Tabs rechnen noch mit dem alten Umhüllungsschlüssel: in derselben Transaktion ungültig machen
            gen = next;
            announce(channel, { acct, what: 'setup' });
            kek = null;
        }

        // ------------------------------------------------------------ Ausgang
        async function flush(send) {
            if (typeof send !== 'function') throw fail('args');
            return lock('gchat-out:' + acct, async () => {
                const blocked = new Set(), failed = [];
                let sent = 0, net = 0;
                for (const item of await list('outbox')) {
                    const entry = Object.assign({ id: item.id }, item.value), to = entry.to + '|' + entry.device, key = await keyOf('outbox', item.id);
                    if (entry.failed) { failed.push(entry); continue; }
                    if (blocked.has(to)) continue;
                    if ((await readKey(key)) === undefined) continue;   // inzwischen verworfen oder neu eingerichtet (prüft zugleich die Sperre)
                    const stop = new AbortController();
                    try { await timed(call(() => send(entry, stop.signal)), () => stop.abort()); }
                    catch (e) {
                        blocked.add(to);   // Reihenfolge je Gerät halten
                        if (e && e.code === 'locked') break;
                        if (passing(e)) { if (++net >= NET_STOP) break; continue; }
                        entry.failed = String((e && e.code) || 'error');
                        await tx(async t => { if (await t.has('outbox', item.id)) t.put('outbox', item.id, Object.assign({}, item.value, { failed: entry.failed }), item.at); });
                        failed.push(entry);
                        continue;
                    }
                    net = 0;
                    await deleteKey(key);
                    sent++;
                }
                const rest = await list('outbox');
                return { sent, pending: rest.filter(x => !x.value.failed).length, failed, damaged: rest.damaged.length };
            });
        }

        // ------------------------------------------------------------ Eingang
        /** hung = Typen, deren Handler in diesem Durchlauf hängen blieb ('' = das Tor selbst): nicht für jeden weiteren Eintrag noch einmal warten */
        async function deliverOnce(hung) {
            if (!gate) return 0;
            let done = 0;
            for (const item of await list('inbox')) {
                if (hung.has('')) break;
                const e = item.value, fn = handlers[e.type], key = await keyOf('inbox', item.id);
                if ((await readKey(key)) === undefined) continue;   // neu eingerichtet (prüft zugleich die Sperre)
                let over = Date.now() - item.at > INBOX_MS;         // zu alt: noch EIN Versuch, dann weg
                if (fn && !hung.has(e.type)) {
                    try {
                        const verdict = await timed(call(() => gate(e.from, e.device)), () => hung.add(''));
                        if (verdict === 'ok') {
                            await timed(call(() => fn(e.from, e.type === 'hello' ? e.device : e.data)), () => hung.add(e.type));
                            done++; over = true;
                        } else if (verdict === 'drop') over = true;
                    } catch (err) { if (ours(err) && err.code === 'locked') throw err; }   // bleibt im Eingang
                }
                if (over) await deleteKey(key);
            }
            return done;
        }
        /** → Zahl der zugestellten; läuft schon ein Durchlauf, wird danach noch einmal nachgesehen */
        function deliver() {
            if (dead) return Promise.reject(fail('locked'));
            if (delivering) { again = true; return delivering; }
            delivering = lock('gchat-in:' + acct, async () => {
                const hung = new Set();
                let done = 0;
                do { again = false; done += await deliverOnce(hung); } while (again);
                return done;
            }).finally(() => { delivering = null; if (again) { again = false; kick(); } });
            return delivering;
        }
        function kick() { if (!dead) setTimeout(() => { if (!dead) deliver().catch(() => { /* bleibt im Eingang */ }); }, 0); }

        // ------------------------------------------------------------ Sperren, Meldungen
        const tell = what => { for (const fn of lockListeners) { try { fn(what); } catch (e) { /* Anzeige */ } } };
        if (channel) channel.onmessage = ev => {
            const m = ev.data || {};
            if (m.what === 'inbox') { if (m.acct === acct) kick(); return; }
            if (m.acct !== acct && m.acct !== '*' && m.what !== 'switch') return;
            alive().catch(e => { if (e.code === 'locked' || m.acct === '*') { kek = null; tell(m.what); } });
        };
        const setCtl = (what, body) => conn.run(['ctl', 'rec'], 'readwrite', (tx2, result, abort, cb) => body(tx2, cb))
            .then(() => { kek = null; announce(channel, { acct, what }); tell(what); });
        /** wirkt sofort, wartet auf keine Sperre; die Schlüssel bleiben */
        const lockNow = what => setCtl(what, (tx2, cb) => {
            const ctl = tx2.objectStore('ctl');
            ctl.get('acct:' + acct).onsuccess = cb(a => { if (a) ctl.put({ sk: a.sk, hk: a.hk, locked: true }, 'acct:' + acct); });
            ctl.get('current').onsuccess = cb(cur => {
                if (cur && cur.acct === acct) ctl.put(what === 'signout' ? { acct: '', gen: stampNew(), at: Date.now() } : { acct, gen: stampNew(), at: cur.at || 0 }, 'current');
            });
        }).catch(async e => {
            if (!ours(e) || e.code !== 'quota') throw e;
            // voller Speicher: wenigstens alle offenen Instanzen sperren (Löschen braucht keinen Platz); nach dem Neuladen nicht mehr gesperrt
            await setCtl(what, tx2 => { tx2.objectStore('ctl').delete('current'); });
            throw e;
        });

        // ------------------------------------------------------------ Modul-Speicher (GnE2E.store)
        const name = n => { if (typeof n !== 'string' || !n || n.length > 300) throw fail('args'); return n; };
        const single = (space, id, value) => commit(new Map([['x', value === undefined ? { space, id, del: true } : { space, id, value, at: Date.now() }]]), new Map());
        const moduleStore = Object.freeze({
            async get(n) { return get('kv', name(n)); },
            async put(n, value) { if (value === undefined) throw fail('args'); return single('kv', name(n), value); },
            async del(n) { return single('kv', name(n), undefined); },
            async getKey(n) {
                const r = await readKey(await keyOf('key', name(n)));
                if (r === undefined) return null;
                if (!isKey(r.key)) throw fail('damaged');
                return r.key;
            },
            async putKey(n, key) {
                name(n);
                if (!isKey(key) || (key.type !== 'public' && key.extractable !== false)) throw fail('args');
                const at = await keyOf('key', n);
                await txRun('readwrite', s => { s.put({ v: stampNew(), key }, at); });
            },
            async delKey(n) { await deleteKey(await keyOf('key', name(n))); },
        });

        const store = {
            uid,
            keys,
            module: moduleStore,
            tx,
            get,
            list,
            async history(conv, limit) {
                if (typeof conv !== 'string' || !conv || conv.includes('|')) throw fail('args');
                const all = await list('msg', conv + '|');
                return all.slice(Math.max(0, all.length - (limit || HISTORY_MAX))).map(x => x.value);
            },
            async trust() { const v = await get('meta', 'trust'); return v ? v.t : ''; },
            nextSeq: () => tx(t => t.nextSeq()),
            async instance() { const v = await get('meta', 'instance'); return v ? v.id : ''; },
            async isSetUp() { return (await readKey(await keyOf('dev', 'self'))) !== undefined; },
            /**
             * Gerät einrichten oder wiederherstellen: löscht in EINER Transaktion alles Bisherige des Kontos (außer dem Schlüsselkasten),
             * legt dev, die Vertrauensliste und die gesicherten Namen an. Andere Tabs müssen danach neu öffnen.
             * @param {{dev:object, pins?:object, kv?:object, hello?:Array<{person:string, device:string}>}} data  pins/kv: { name: wert };
             *        hello: an diese Geräte „hello“ vormerken (nach einer eingespielten Sicherung)
             *        keep: true = Verlauf und Merklisten bleiben (KEEP) – nie Schlüssel, Sitzungen, Ausgang, Modul-Speicher
             */
            setup(data) {
                const d = data || {};
                const keep = d.keep === true ? KEEP : [];
                if (!d.dev) return Promise.reject(fail('args'));
                return lock('gchat:' + acct, async () => {
                    const rows = [['dev', 'self', d.dev], ['meta', 'keybox', { mode }], ['meta', 'trust', { t: C.hex(C.random(16)) }], ['meta', 'instance', { id: C.hex(C.random(16)) }]];
                    for (const [n, v] of Object.entries(d.kv || {})) { if (!KV_BACKUP.test(n)) throw fail('args'); rows.push(['kv', name(n), v]); }
                    for (const x of d.hello || []) rows.push(['hello', peerId(x.person, x.device), { open: true, at: Date.now() }]);
                    for (const [n, v] of Object.entries(d.pins || {})) rows.push(['pin', name(n), v]);
                    const sealed = await Promise.all(rows.map(([space, id, value]) => seal(space, id, value, Date.now())));
                    const next = stampNew(), kekAt = (await keyOf('meta', 'kek')).join('|');
                    await txRun('readwrite', (s, result, abort, cb, ctl, cur) => {
                        s.getAllKeys(under([acct])).onsuccess = cb(found => {
                            for (const key of found) if (key.join('|') !== kekAt && !keep.includes(key[1])) s.delete(key);
                            for (const x of sealed) s.put(x.value, x.key);
                            renew(next)(ctl, cur);
                        });
                    });
                    gen = next;
                    announce(channel, { acct, what: 'setup' });
                });
            },
            async exportKv() {
                const out = {}, all = await list('kv'), group = await groupTag('kv', 'b');
                if (all.damaged.some(x => x.key[2] === group)) throw fail('damaged');   // nie eine gute Sicherung durch eine lückenhafte ersetzen
                for (const x of all) if (KV_BACKUP.test(x.id)) out[x.id] = x.value;
                return out;
            },
            /** eingespielte Sicherung: nur Namen anlegen, die es noch nicht gibt; danach gilt ein neues „trust“ */
            importBackup(data) {
                const d = data || {};
                return tx(async t => {
                    const n = { kv: 0, pins: 0 };
                    for (const [space, from, field] of [['kv', d.kv, 'kv'], ['pin', d.pins, 'pins']]) {
                        for (const [id, value] of Object.entries(from || {})) {
                            if ((space === 'kv' && !KV_BACKUP.test(id)) || (await t.has(space, id))) continue;
                            t.put(space, name(id), value);
                            n[field]++;
                        }
                    }
                    t.bumpTrust();
                    return n;
                });
            },
            flush,
            outboxDrop: id => tx(async t => { t.del('outbox', id); }),
            /** nicht mehr lesbare Einträge einer Ablage auf Wunsch der Person entfernen → Anzahl */
            async dropDamaged(space) {
                const bad = (await list(space)).damaged;
                for (const x of bad) await deleteKey(x.key);
                return bad.length;
            },
            on(type, fn) {
                if (typeof type !== 'string' || (fn !== null && typeof fn !== 'function')) throw fail('args');
                if (fn) { handlers[type] = fn; kick(); } else delete handlers[type];
            },
            setGate(fn) { gate = fn; if (fn) kick(); },
            deliver,
            onLock(fn) { lockListeners.push(fn); },
            lock: () => lockNow('lock'),
            signOut: () => lockNow('signout'),
            async wipe() {
                await setCtl('wipe', tx2 => wipeIn(tx2, acct));
                store.close();
            },
            close() { dead = true; kek = null; conn.close(); if (channel) channel.close(); },
            async _init(forceWrap) {
                let ready = false;
                await lock('gchat:' + acct, async () => {
                    const box = await get('meta', 'keybox');
                    mode = box && box.mode === 'w' ? 'w' : 'n';
                    if (forceWrap) {
                        // ein bestehendes Gerät im Direktmodus bleibt lesbar: neue Schlüssel werden ab jetzt umhüllt
                        mode = 'w';
                        if (!box || box.mode !== 'w') await change(async t => { t.put('meta', 'keybox', { mode: 'w' }); });
                    } else if (!box) {
                        mode = (await probe()) ? 'n' : 'w';
                        await change(async t => { t.put('meta', 'keybox', { mode }); });
                    } else if (mode === 'w' && (await probe().catch(() => false))) {
                        // Umzug ist EINE Transaktion: scheitert er (beschädigter Eintrag, voller Speicher), bleibt alles im Ersatzmodus benutzbar
                        try { await migrate(); mode = 'n'; } catch (e) { if (e && e.code === 'locked') throw e; }
                    }
                    ready = true;
                    // einmal am Tag aufräumen; bei vollem Speicher müssen Lesen und Löschen trotzdem gehen
                    const last = await get('meta', 'cleaned').catch(() => null);
                    if (last === null || Math.abs(Date.now() - last) > DAY_MS) {
                        for (const x of await list('seen')) if (Date.now() - x.at > SEEN_MS) await deleteKey(await keyOf('seen', x.id));
                        await single('meta', 'cleaned', Date.now());
                    }
                }).catch(e => { if (e.code !== 'quota' || !ready) throw e; });
                kick();
            },
        };
        return store;
    }

    /** Prüfsumme eines empfangenen Textes für seen/markSeen; zu lange werden gar nicht erst gelesen */
    async function bodyHash(body) {
        if (typeof body !== 'string') throw fail('args');
        if (body.length > BODY_MAX) throw fail('long');
        return C.sha256hex(body);
    }

    return { open, wipe, destroy, persist, bodyHash, BODY_MAX, TEXT: Object.freeze(Object.assign({}, TEXT)), INBOX_DAYS: 30, HISTORY_MAX };
}));
