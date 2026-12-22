/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B3 – Speicher des verschlüsselten Chats im Browser (IndexedDB), Schlüsselkasten, Ausgang und Eingang.
 * Eigene Umsetzung, ohne fremde Bibliothek. Vertrag: Kopf von gc-e2e-bridge.js. Vorher laden: gc-e2ecore.js.
 *
 * Aufbau: EINE Datenbank „gchat“ mit zwei Ablagen.
 *   ctl  'current' = { acct, gen } (angemeldetes Konto), 'acct:<hash>' = { sk, locked } – sk = AES-256-GCM, nicht auslesbar.
 *   rec  Schlüssel [acct, Ablage, id], Wert { v (Stempel), at, iv, ct, k: [CryptoKey …] } bzw. { v, key }.
 * Alles außer Schlüsselobjekten, Stempel, Zeit und den Suchschlüsseln (Kennungen) ist JSON unter sk mit zufälligem IV,
 * AAD „gcst1|<uid>|<Ablage>|<id>|<at>“. Jede Transaktion prüft in sich selbst, ob Konto und Sperr-Stand noch passen: nach Sperren,
 * Abmelden oder Kontowechsel (auch in einem anderen Tab) schreibt und liefert eine alte Instanz nichts mehr (code 'locked').
 * Schreibende Transaktionen laufen mit durability 'strict'; ein Versprechen ist erst bei „complete“ erfüllt.
 *
 * ---------------------------------------------------------------- Schnittstelle
 *   GChatStore.open({ uid, unlock?, forceWrap? }) → store
 *       uid = die vom Server bestätigte eigene Kennung. Macht dieses Konto zum aktuellen (andere Instanzen anderer Konten werden 'locked').
 *       Nach lock() nur mit unlock: true. forceWrap: Schlüsselkasten-Ersatzmodus erzwingen (Tests).
 *   GChatStore.destroy() → ganze Datenbank aller Konten löschen (geteiltes Gerät) · GChatStore.wipe(uid) · GChatStore.persist()
 *
 *   store.tx(async t => …)  EINE Änderung: läuft unter der Konto-Sperre, liest frisch, schreibt am Ende ALLES in EINER Transaktion.
 *       t.get(ablage, id) · t.list(ablage, präfix?) → [{ id, at, value }] · t.put(ablage, id, wert, at?) · t.del(ablage, id)
 *       t.bumpTrust() · t.nextSeq() → Sendezähler · t.outbox({ to, device, body, … }) → id · t.inbox({ type, from, device, data }) → id
 *       t.seen(hash) → bool · t.markSeen(hash) · t.message(conv, { id, at, … }) · t.delMessage(conv, msg)
 *       Geänderte 'pin'-Einträge ändern „trust“ in derselben Transaktion von selbst: in 'pin' gehören nur Vertrauensdaten.
 *       In fn: kein Netz, kein store.tx (verklemmt), keine Module rufen. Wirft fn, wird nichts gespeichert.
 *   store.get/list wie oben, einzeln ohne Sperre · store.history(conv, limit?) · store.trust() · store.nextSeq()
 *   store.isSetUp() · store.setup({ dev, pins?, kv? }) (leert das Konto, neues Gerät) · store.instance() → Instanz-Kennung
 *   store.exportKv() → { rc_read:…, al_… } · store.importBackup({ kv, pins }) (nur neue Namen) → { kv, pins } Anzahl
 *   store.module = { get, put, del, getKey, putKey, delKey }   → GnE2E.store
 *   store.keys = { mode 'n'|'w', gen(), dh(priv, pub), adopt(auslesbarer Schlüssel), restore({ data, iv, aad, key }) } → opts.keys des Protokollkerns
 *   store.flush(async eintrag => …) → { sent, pending, failed }   Ausgang senden (gleicher Chiffretext bei Wiederholung)
 *       send wirft e.retry = true → bleibt; sonst endgültig: Eintrag bleibt mit „failed“ liegen, bis store.outboxDrop(id).
 *   store.on(typ, fn) · store.setGate(async (from, device) => 'ok'|'hold'|'drop') · store.deliver()   Eingang zustellen
 *       Ohne Tor wird nichts zugestellt. Aus einem Handler nie auf deliver() warten.
 *   store.onLock(fn(was)) · store.lock() · store.signOut() · store.wipe() · store.close()
 *
 * Fehler: GcError mit code 'locked' | 'quota' | 'storage' | 'damaged' | 'conflict' | 'keys' | 'unsupported' | 'args'; alle außer
 * 'args' haben retry = true (nie ist die Nachricht schuld – der Protokollkern darf sie deshalb nicht verwerfen).
 */
(function (root, factory) {
    'use strict';
    const node = typeof module === 'object' && module.exports;
    const api = factory(root, node ? require('./gc-e2ecore.js') : root.GcE2ECore);
    if (node) module.exports = api; else root.GChatStore = api;
}(typeof self !== 'undefined' ? self : this, function (root, C) {
    'use strict';

    const DB = 'gchat', DB_VERSION = 1, CHANNEL = 'gchat', OPEN_TIMEOUT_MS = 15000;
    const INBOX_MS = 30 * 86400000, SEEN_MS = 40 * 86400000, HANDLER_TIMEOUT_MS = 60000, HISTORY_MAX = 500;
    const KV_BACKUP = /^(rc_read:|al_)/;

    const TEXT = {
        locked: 'Der verschlüsselte Chat ist gesperrt.',
        quota: 'Der Speicher des Browsers ist voll. Gib Speicherplatz frei – bis dahin wird nichts gesendet oder empfangen.',
        storage: 'Der Browser kann hier nichts speichern (privater Modus, blockierte Website-Daten oder ein Fehler des Speichers).',
        damaged: 'Ein gespeicherter Eintrag des Chats ist beschädigt.',
        conflict: 'Der Stand wurde gleichzeitig geändert. Bitte noch einmal versuchen.',
        keys: 'Die Schlüssel dieses Browsers lassen sich gerade nicht benutzen.',
        unsupported: C.TOO_OLD,
        args: 'Ungültiger Aufruf des Chat-Speichers.',
    };
    function fail(code) { const e = new C.GcError(TEXT[code], code); e.retry = code !== 'args'; return e; }
    const ours = e => e instanceof C.GcError;
    function mapError(e) {
        if (ours(e)) return e;
        const n = (e && e.name) || '';
        return fail(n === 'QuotaExceededError' || n === 'NS_ERROR_DOM_QUOTA_REACHED' ? 'quota' : 'storage');
    }

    const subtle = () => root.crypto.subtle;
    /** WebKit bricht das Erzeugen selten ohne Grund mit OperationError ab → bis zu 4 Versuche */
    async function xPair(extractable) {
        for (let left = 3; ; left--) {
            try { return await subtle().generateKey({ name: 'X25519' }, extractable, ['deriveBits']); }
            catch (e) { if (!left || !e || e.name !== 'OperationError') throw e; }
        }
    }
    const stampNew = () => C.hex(C.random(8));
    const pad = (n, w) => String(n).padStart(w, '0');
    const isKey = v => !!v && typeof v === 'object' && Object.prototype.toString.call(v) === '[object CryptoKey]';
    const has = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
    const rec = (acct, space, id) => [acct, space, id];
    const range = (acct, space, prefix) => root.IDBKeyRange.bound([acct, space, prefix || ''], [acct, space, (prefix || '') + '\uffff']);
    const acctRange = acct => root.IDBKeyRange.bound([acct], [acct, []]);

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
        tx.objectStore('rec').delete(acctRange(acct));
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
        try {
            const candidate = await subtle().generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
            const session = await conn.run(['ctl'], 'readwrite', (tx, result, abort, cb) => {
                const ctl = tx.objectStore('ctl');
                ctl.get('acct:' + acct).onsuccess = cb(found => {
                    const a = found || { sk: candidate, locked: false };
                    if (a.locked && o.unlock !== true) return abort(fail('locked'));
                    if (!isKey(a.sk)) return abort(fail('damaged'));
                    ctl.get('current').onsuccess = cb(cur => {
                        const gen = cur && cur.acct === acct ? cur.gen : stampNew();
                        if (!cur || cur.acct !== acct) { ctl.put({ acct, gen }, 'current'); announce(channel, { acct, what: 'switch' }); }
                        if (!found || a.locked) ctl.put({ sk: a.sk, locked: false }, 'acct:' + acct);
                        result({ sk: a.sk, gen });
                    });
                });
            });
            const store = create({ uid, acct, sk: session.sk, gen: session.gen, conn, lock, channel });
            await store._init(o.forceWrap === true);
            return store;
        } catch (e) {
            conn.close(); if (channel) channel.close();
            throw mapError(e);
        }
    }

    function create(env) {
        const { uid, acct, sk, conn, lock, channel } = env;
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
                then();
            });
        }
        const txRun = (mode2, body) => {
            if (dead) return Promise.reject(fail('locked'));
            return conn.run(['ctl', 'rec'], mode2, (tx, result, abort, cb) => guarded(tx, abort, cb, () => body(tx.objectStore('rec'), result, abort, cb)));
        };
        const alive = () => txRun('readonly', () => {});

        // ------------------------------------------------------------ Verschlüsseln
        const aad = (space, id, at) => C.utf8('gcst1|' + uid + '|' + space + '|' + id + '|' + at);
        async function seal(space, id, value, at) {
            const v = stampNew(), p = pack(value, v), iv = C.random(12);
            const ct = new Uint8Array(await subtle().encrypt({ name: 'AES-GCM', iv, additionalData: aad(space, id, at), tagLength: 128 }, sk, C.utf8(p.json)));
            return { v, at, iv, ct, k: p.keys };
        }
        async function unseal(space, id, r) {
            try {
                const plain = await subtle().decrypt({ name: 'AES-GCM', iv: r.iv, additionalData: aad(space, id, r.at), tagLength: 128 }, sk, r.ct);
                return unpack(C.text(new Uint8Array(plain)), r.k, r.v);
            } catch (e) { throw fail('damaged'); }
        }
        const readRaw = (space, id) => txRun('readonly', (s, result, abort, cb) => { s.get(rec(acct, space, id)).onsuccess = cb(v => result(v)); });
        async function get(space, id) {
            const r = await readRaw(space, id);
            return r === undefined ? null : unseal(space, id, r);
        }
        const listRaw = (space, prefix) => txRun('readonly', (s, result, abort, cb) => {
            let keys;
            s.getAllKeys(range(acct, space, prefix)).onsuccess = cb(v => { keys = v; });
            s.getAll(range(acct, space, prefix)).onsuccess = cb(v => result(v.map((r, i) => ({ id: keys[i][2], r }))));
        });
        /** → [{ id, at, value }]; nicht lesbare Einträge stehen in .damaged ([{ id, at }]) und werden nie stillschweigend gelöscht */
        async function list(space, prefix) {
            const out = [], damaged = [];
            for (const { id, r } of await listRaw(space, prefix)) {
                try { out.push({ id, at: r.at, value: await unseal(space, id, r) }); }
                catch (e) { damaged.push({ id, at: r.at }); }
            }
            out.damaged = damaged;
            return out;
        }

        // ------------------------------------------------------------ die eine Änderung
        /** Schreibt ohne die Konto-Sperre zu nehmen; der Aufrufer hält sie (tx) oder braucht sie nicht (ein einzelner Wert) */
        async function commit(writes, reads) {
            const sealed = [];
            for (const w of writes.values()) {
                sealed.push({ key: rec(acct, w.space, w.id), value: w.del ? undefined : await seal(w.space, w.id, w.value, w.at) });
            }
            await txRun('readwrite', (s, result, abort, cb) => {
                const checks = [...reads.values()];
                const apply = () => { for (const w of sealed) if (w.value === undefined) s.delete(w.key); else s.put(w.value, w.key); };
                let left = checks.length;
                if (!left) return apply();
                for (const c of checks) {
                    s.get(rec(acct, c.space, c.id)).onsuccess = cb(cur => {
                        if ((cur ? cur.v : null) !== c.v) return abort(fail('conflict'));
                        if (!--left) apply();
                    });
                }
            });
        }

        async function change(fn) {
            await alive();
            const reads = new Map(), writes = new Map();
            let bump = false, counters = null, open2 = true;
            const k = (space, id) => space + '\u0000' + id;
            const use = () => { if (!open2) throw fail('args'); };
            /** Stempel merken (für die Prüfung beim Schreiben) */
            const note = (space, id, r) => { if (!reads.has(k(space, id))) reads.set(k(space, id), { space, id, v: r ? r.v : null }); };
            const t = {
                async get(space, id) {
                    use();
                    const w = writes.get(k(space, id));
                    if (w) return w.del ? null : clone(w.value);
                    const r = await readRaw(space, id);
                    note(space, id, r);
                    return r === undefined ? null : unseal(space, id, r);
                },
                async list(space, prefix) {
                    use();
                    const found = new Map();
                    const damaged = [];
                    for (const { id, r } of await listRaw(space, prefix)) {
                        note(space, id, r);
                        try { found.set(id, { id, at: r.at, value: await unseal(space, id, r) }); }
                        catch (e) { damaged.push({ id, at: r.at }); }
                    }
                    for (const w of writes.values()) {
                        if (w.space !== space || !w.id.startsWith(prefix || '')) continue;
                        if (w.del) found.delete(w.id); else found.set(w.id, { id: w.id, at: w.at, value: clone(w.value) });
                    }
                    const out = [...found.values()].sort((a, b) => (a.id < b.id ? -1 : 1));
                    out.damaged = damaged;
                    return out;
                },
                put(space, id, value, at) {
                    use();
                    if (typeof space !== 'string' || typeof id !== 'string' || value === undefined) throw fail('args');
                    pack(value, '0');   // Fehler gleich an der Stelle melden
                    writes.set(k(space, id), { space, id, value: clone(value), at: at === undefined ? Date.now() : at });
                },
                del(space, id) { use(); writes.set(k(space, id), { space, id, del: true }); },
                bumpTrust() { use(); bump = true; },
                async nextSeq() { return (await t._count('seq')); },
                async _count(name) {
                    counters = counters || (await t.get('meta', 'counters')) || {};
                    counters[name] = (counters[name] || 0) + 1;
                    t.put('meta', 'counters', counters);
                    return counters[name];
                },
                async outbox(entry) {
                    if (!entry || typeof entry.to !== 'string' || typeof entry.body !== 'string') throw fail('args');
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
                async seen(hash) {
                    use();
                    if (writes.has(k('seen', hash))) return true;
                    const r = await readRaw('seen', hash);
                    note('seen', hash, r);
                    return r !== undefined;
                },
                markSeen(hash) { t.put('seen', hash, 1); },
                message(conv, msg) { t.put('msg', msgId(conv, msg), msg, msg.at); },
                delMessage(conv, msg) { t.del('msg', msgId(conv, msg)); },
            };
            let result;
            try { result = await fn(t); } finally { open2 = false; }

            // Änderungen an den Vertrauensdaten → „trust“ in derselben Transaktion
            for (const w of writes.values()) {
                if (bump || w.space !== 'pin') continue;
                const r = await readRaw('pin', w.id);
                note('pin', w.id, r);
                const before = r === undefined ? null : await unseal('pin', w.id, r).catch(() => undefined);
                if (before === undefined || JSON.stringify(before) !== JSON.stringify(w.del ? null : w.value)) bump = true;
            }
            if (bump) writes.set(k('meta', 'trust'), { space: 'meta', id: 'trust', value: { t: C.hex(C.random(16)) }, at: Date.now() });
            // Verlauf je Unterhaltung begrenzen
            const convs = new Set([...writes.values()].filter(w => w.space === 'msg' && !w.del).map(w => w.id.slice(0, w.id.indexOf('|') + 1)));
            for (const prefix of convs) {
                const ids = new Set((await listRaw('msg', prefix)).map(x => x.id));
                for (const w of writes.values()) if (w.space === 'msg' && w.id.startsWith(prefix)) { if (w.del) ids.delete(w.id); else ids.add(w.id); }
                for (const id of [...ids].sort().slice(0, Math.max(0, ids.size - HISTORY_MAX))) writes.set(k('msg', id), { space: 'msg', id, del: true });
            }
            if (writes.size) await commit(writes, reads); else await alive();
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
        const tx = fn => lock('gchat:' + acct, () => change(fn));

        // ------------------------------------------------------------ Schlüsselkasten
        const X = { name: 'X25519' };
        const gcm = (iv, aadBytes) => (aadBytes ? { name: 'AES-GCM', iv, additionalData: aadBytes } : { name: 'AES-GCM', iv });
        async function loadKek() {
            if (kek) return kek;
            const found = await txRun('readonly', (s, result, abort, cb) => { s.get(rec(acct, 'meta', 'kek')).onsuccess = cb(v => result(v)); });
            if (found && isKey(found.key)) { kek = found.key; return kek; }
            const fresh = await subtle().generateKey({ name: 'AES-GCM', length: 256 }, false, ['wrapKey', 'unwrapKey']);
            kek = await txRun('readwrite', (s, result, abort, cb) => {
                s.get(rec(acct, 'meta', 'kek')).onsuccess = cb(v => {
                    if (v && isKey(v.key)) return result(v.key);
                    s.put({ v: stampNew(), key: fresh }, rec(acct, 'meta', 'kek'));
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
                if (mode === 'n') {
                    const p = await xPair(false);
                    return { pub: C.b64(new Uint8Array(await subtle().exportKey('raw', p.publicKey))), priv: p.privateKey };
                }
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
                const peer = await subtle().importKey('raw', pub, X, false, []);
                return new Uint8Array(await subtle().deriveBits({ name: 'X25519', public: peer }, key, 256));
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
            const at = rec(acct, 'meta', 'probe');
            try {
                const p = await xPair(false), other = await xPair(false);
                await txRun('readwrite', s => { s.put({ v: stampNew(), key: p.privateKey }, at); });
                const got = await readRaw('meta', 'probe');
                await subtle().deriveBits({ name: 'X25519', public: other.publicKey }, got.key, 256);
                return true;
            } catch (e) {
                if (ours(e) && (e.code === 'locked' || e.code === 'quota')) throw e;
                return false;
            } finally { await txRun('readwrite', s => { s.delete(at); }).catch(() => {}); }
        }
        /** Ersatzmodus → direkt: alle umhüllten Schlüssel in EINER Transaktion umziehen */
        async function migrate() {
            const k = await loadKek();
            const direct = async holder => { if (holder && holder.priv && !isKey(holder.priv)) holder.priv = await unwrapX(holder.priv, k, false); };
            await change(async t => {
                const dev = await t.get('dev', 'self');
                if (dev) {
                    await direct(dev.idDh); await direct(dev.spk);
                    for (const group of [dev.oldSpk, dev.opks]) for (const x of Object.values(group || {})) await direct(x);
                    t.put('dev', 'self', dev);
                }
                const peers = await t.list('peer');
                if (peers.damaged.length) throw fail('damaged');
                for (const p of peers) { for (const st of p.value.list || []) await direct(st.dhs); t.put('peer', p.id, p.value, p.at); }
                t.put('meta', 'keybox', { mode: 'n' });
                t.del('meta', 'kek');
            });
            // andere Tabs rechnen noch im alten Modus: sie müssen neu öffnen
            gen = await conn.run(['ctl'], 'readwrite', (tx2, result, abort, cb) => guarded(tx2, abort, cb, () => {
                const next = stampNew();
                tx2.objectStore('ctl').put({ acct, gen: next }, 'current');
                result(next);
            }));
            kek = null;
        }

        // ------------------------------------------------------------ Ausgang
        async function flush(send) {
            if (typeof send !== 'function') throw fail('args');
            return lock('gchat-out:' + acct, async () => {
                const blocked = new Set(), failed = [];
                let sent = 0;
                for (const item of await list('outbox')) {
                    const entry = Object.assign({ id: item.id }, item.value), to = entry.to + '|' + entry.device;
                    if (entry.failed) { failed.push(entry); continue; }
                    if (blocked.has(to)) continue;
                    await alive();
                    try { await send(entry); }
                    catch (e) {
                        blocked.add(to);   // Reihenfolge je Gerät halten
                        if (e && (e.retry === true || e.net === true || e.code === 'locked')) { if (e.code === 'locked') break; continue; }
                        entry.failed = String((e && e.code) || 'error');
                        await tx(async t => { if (await t.get('outbox', item.id)) t.put('outbox', item.id, Object.assign({}, item.value, { failed: entry.failed }), item.at); });
                        failed.push(entry);
                        continue;
                    }
                    await txRun('readwrite', s => { s.delete(rec(acct, 'outbox', item.id)); });
                    sent++;
                }
                const rest = await list('outbox');
                return { sent, pending: rest.filter(x => !x.value.failed).length, failed, damaged: rest.damaged.length };
            });
        }

        // ------------------------------------------------------------ Eingang
        const drop = id => txRun('readwrite', s => { s.delete(rec(acct, 'inbox', id)); });
        const timed = p => new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(fail('storage')), HANDLER_TIMEOUT_MS);
            p.then(v => { clearTimeout(timer); resolve(v); }, e => { clearTimeout(timer); reject(e); });
        });
        async function deliverOnce() {
            const items = await list('inbox'), now = Date.now();
            let done = 0;
            for (const bad of items.damaged) if (now - bad.at > INBOX_MS) await drop(bad.id);
            for (const item of items) {
                const e = item.value;
                if (now - item.at > INBOX_MS) { await drop(item.id); continue; }
                const fn = handlers[e.type];
                if (!fn || !gate) continue;
                await alive();
                try {
                    const verdict = await gate(e.from, e.device);
                    if (verdict === 'drop') { await drop(item.id); continue; }
                    if (verdict !== 'ok') continue;
                    await timed(Promise.resolve().then(() => fn(e.from, e.type === 'hello' ? e.device : e.data)));
                } catch (err) { if (ours(err) && err.code === 'locked') throw err; continue; }   // bleibt im Eingang
                await drop(item.id);
                done++;
            }
            return done;
        }
        /** → Zahl der zugestellten; läuft schon ein Durchlauf, wird danach noch einmal nachgesehen */
        function deliver() {
            if (dead) return Promise.reject(fail('locked'));
            if (delivering) { again = true; return delivering; }
            delivering = lock('gchat-in:' + acct, async () => {
                let done = 0;
                do { again = false; done += await deliverOnce(); } while (again);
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
            ctl.get('acct:' + acct).onsuccess = cb(a => { if (a) ctl.put({ sk: a.sk, locked: true }, 'acct:' + acct); });
            ctl.get('current').onsuccess = cb(cur => {
                if (cur && cur.acct === acct) ctl.put({ acct: what === 'signout' ? '' : acct, gen: stampNew() }, 'current');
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
                const r = await readRaw('key', name(n));
                if (r === undefined) return null;
                if (!isKey(r.key)) throw fail('damaged');
                return r.key;
            },
            async putKey(n, key) {
                name(n);
                if (!isKey(key) || (key.type !== 'public' && key.extractable !== false)) throw fail('args');
                await txRun('readwrite', s => { s.put({ v: stampNew(), key }, rec(acct, 'key', n)); });
            },
            async delKey(n) { name(n); await txRun('readwrite', s => { s.delete(rec(acct, 'key', n)); }); },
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
            async isSetUp() { return (await readRaw('dev', 'self')) !== undefined; },
            /**
             * Gerät einrichten oder wiederherstellen: löscht in EINER Transaktion alles Bisherige des Kontos (außer dem Schlüsselkasten),
             * legt dev, die Vertrauensliste und die gesicherten Namen an. Andere Tabs müssen danach neu öffnen.
             * @param {{dev:object, pins?:object, kv?:object}} data  pins/kv: { name: wert }
             */
            setup(data) {
                const d = data || {};
                if (!d.dev) return Promise.reject(fail('args'));
                return lock('gchat:' + acct, async () => {
                    const rows = [['dev', 'self', d.dev], ['meta', 'keybox', { mode }], ['meta', 'trust', { t: C.hex(C.random(16)) }], ['meta', 'instance', { id: C.hex(C.random(16)) }]];
                    for (const [n, v] of Object.entries(d.kv || {})) { if (!KV_BACKUP.test(n)) throw fail('args'); rows.push(['kv', name(n), v]); }
                    for (const [n, v] of Object.entries(d.pins || {})) rows.push(['pin', name(n), v]);
                    const sealed = [];
                    for (const [space, id, value] of rows) sealed.push([rec(acct, space, id), await seal(space, id, value, Date.now())]);
                    const next = stampNew();
                    await conn.run(['ctl', 'rec'], 'readwrite', (tx2, result, abort, cb) => guarded(tx2, abort, cb, () => {
                        const s = tx2.objectStore('rec');
                        s.getAllKeys(acctRange(acct)).onsuccess = cb(found => {
                            for (const key of found) if (!(key[1] === 'meta' && key[2] === 'kek')) s.delete(key);
                            for (const [key, value] of sealed) s.put(value, key);
                            tx2.objectStore('ctl').put({ acct, gen: next }, 'current');
                        });
                    }));
                    gen = next;
                    announce(channel, { acct, what: 'setup' });
                });
            },
            async exportKv() {
                const out = {}, all = await list('kv');
                if (all.damaged.some(x => KV_BACKUP.test(x.id))) throw fail('damaged');
                for (const x of all) if (KV_BACKUP.test(x.id)) out[x.id] = x.value;
                return out;
            },
            /** eingespielte Sicherung: nur Namen anlegen, die es noch nicht gibt; danach gilt ein neues „trust“ */
            importBackup(data) {
                const d = data || {};
                return tx(async t => {
                    const n = { kv: 0, pins: 0 };
                    for (const [space, from, field] of [['kv', d.kv, 'kv'], ['pin', d.pins, 'pins']]) {
                        const there = await t.list(space);
                        const names = new Set(there.map(x => x.id).concat(there.damaged.map(x => x.id)));
                        for (const [id, value] of Object.entries(from || {})) {
                            if ((space === 'kv' && !KV_BACKUP.test(id)) || names.has(id)) continue;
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
                    await change(async t => {
                        const old = (await t.list('seen')).filter(x => Date.now() - x.at > SEEN_MS);
                        for (const x of old) t.del('seen', x.id);
                    }).catch(e => { if (e.code !== 'quota') throw e; });   // voller Speicher: Lesen und Löschen müssen gehen
                });
                kick();
            },
        };
        return store;
    }

    return { open, wipe, destroy, persist, TEXT: Object.freeze(Object.assign({}, TEXT)), INBOX_DAYS: 30, HISTORY_MAX };
}));
