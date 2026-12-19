/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * Ghost18 – EIN Tresor für alle Bereiche (g18.php). Eigene Umsetzung. Läuft auch in Node (reine Regeln, Tests: tools/tests/g18_tresor_test.js).
 *
 * - Ein Passwort öffnet alle Bereiche zugleich: Abruf aller eigenen Blöcke (g18api.php act=all, nur Chiffretext der gerade offenen Bereiche),
 *   eine scrypt-Rechnung je Salz (G18Crypto Keyring.unlockAll). Blöcke mit anderem Salz, aber demselben Passwort werden mit dem Haupt-Schlüssel neu
 *   verschlüsselt – erst nach erfolgreicher Gegenprobe und nur über die Version (Konflikt → alter Block bleibt, weiter lesbar). Nie wird gelöscht.
 *   Bereiche mit einem ANDEREN Passwort bleiben unverändert; die Seite fragt dort nach dem alten Passwort (adopt) – oder man löscht nur diesen Bereich.
 * - Offen-Dauer: der Schlüssel liegt als NICHT exportierbarer CryptoKey in IndexedDB („g18v“) nur in diesem Browser – 2 Stunden ab dem Entsperren
 *   oder „dauerhaft (dieses Gerät)“, wenn der Server das Recht meldet (data-g18v-cfg „dauer“, bei jeder Seite und alle 30 s über act=ping neu).
 *   Das Passwort wird nie gespeichert; kein Schlüssel im lokalen oder Sitzungs-Speicher des Browsers, in Cookies oder auf dem Server.
 * - Sperr-Marker (Prüfung Opus 2026-12-19): Sperren schreibt ZUERST synchron die Uhrzeit in localStorage („g18v_locked“, nur eine Zahl, kein
 *   Geheimnis), erst danach wird der Eintrag in IndexedDB gelöscht. Bricht das Löschen ab (schnelles Weiterklicken, Tab zu), gilt jeder Eintrag, der
 *   nicht NACH dieser Uhrzeit entstand, als gesperrt und wird beim nächsten Start gelöscht. Die Anmeldeseite (admin.php) sendet das Sperr-Signal:
 *   wer sich in diesem Browser (neu) anmeldet – auch ein anderes Konto –, findet keinen gespeicherten Schlüssel mehr vor.
 * - Sofort sperren (Schlüssel löschen, alle Tabs über BroadcastChannel): „🔒 Jetzt sperren“, Ablauf, Tor zu (Not-Aus, Privat, Abmelden … → 403 oder
 *   die neutrale Seite mit dem Sperr-Signal), andere Bindung (Server: Sitzung/Sperr-Zähler/Not-Aus-Zähler), Recht entzogen (bei „dauerhaft“),
 *   Formulare Ausschalten, Ein-Klick-Privat und Tresor löschen (erst sperren, dann absenden).
 * Andere Skripte (g18-vault.js, g18-kink.js) benutzen window.G18Tresor: kr (gemeinsamer Schlüsselbund), unlock, adopt, lock, closed, blocks und die
 * Ereignisse „g18t:open“ (entsperrt/wiederhergestellt) und „g18t:lock“ (gesperrt – Ansichten leeren).
 */
(function (root, factory) {
    'use strict';
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else { root.G18Tresor = api; if (api.start) api.start(); }
}(typeof self !== 'undefined' ? self : this, function (root) {
    'use strict';
    var DB = 'g18v', STORE = 'k', KEY = 'tresor', CH = 'g18v', TTL = 7200, MARK = 'g18v_locked';

    /** Einstellungen der Seite (JSON aus data-g18v-cfg) – alles Unlesbare zählt als Sperr-Signal */
    function cfgParse(s) {
        try { var c = JSON.parse(String(s || '')); if (c && typeof c === 'object' && c.v === 1) return c; } catch (e) { /* leer */ }
        return { v: 1, lock: 1 };
    }
    function ttlMs(cfg) { return (cfg && cfg.ttl > 0 ? cfg.ttl : TTL) * 1000; }
    /** gespeicherter Eintrag noch gültig? '' = ja, sonst Grund. lockedAt = Sperr-Marker (ms, 0 = keiner). Reine Regel (Node-Test). */
    function check(rec, cfg, now, lockedAt) {
        if (!rec || typeof rec !== 'object' || rec.v !== 1) return 'leer';
        if (!cfg || cfg.lock || !cfg.bind) return 'tor';
        if (lockedAt > 0 && !(rec.at > lockedAt)) return 'gesperrt';   // vor dem letzten Sperren entstanden (Löschen evtl. abgebrochen)
        if (rec.uid !== cfg.uid) return 'konto';
        if (rec.bind !== cfg.bind) return 'bindung';
        if (rec.mode === 'dauer') return cfg.dauer === true ? '' : 'recht';
        if (rec.mode !== '2h') return 'art';
        if (!(rec.at > 0) || !(rec.exp > now) || rec.exp - rec.at > ttlMs(cfg) || rec.at > now + 60000) return 'ablauf';
        return '';
    }
    /** neuer Eintrag: „dauerhaft“ nur mit Recht, sonst 2 Stunden ab jetzt */
    function makeRecord(ring, cfg, mode, now) {
        var m = mode === 'dauer' && cfg && cfg.dauer === true ? 'dauer' : '2h';
        return { v: 1, uid: cfg.uid, bind: cfg.bind, mode: m, at: now, exp: m === 'dauer' ? 0 : now + ttlMs(cfg), ring: ring };
    }
    /** Formulare, vor deren Absenden der Tresor gesperrt wird (Ausschalten, Tresor löschen, Ein-Klick-Privat) */
    var LOCK_ACTS = ['g18_optout', 'g18v_wipe', 'a94_private_on', 'logout'];

    var api = { check: check, makeRecord: makeRecord, cfgParse: cfgParse, LOCK_ACTS: LOCK_ACTS };
    if (typeof document === 'undefined' || typeof window === 'undefined') return api;

    // ---------------------------------------------------------------- Browser
    var C = root.G18Crypto || null;
    var cfgEl = document.querySelector('[data-g18v-cfg]');
    var cfg = cfgParse(cfgEl ? cfgEl.getAttribute('data-g18v-cfg') : '');
    var kr = C ? new C.Keyring() : null;
    var meta = document.querySelector('meta[name="csrf-token"]'), token = meta ? meta.getAttribute('content') : '';
    var bc = null, rec = null, timer = 0, lastPing = 0;
    try { bc = typeof BroadcastChannel === 'function' ? new BroadcastChannel(CH) : null; } catch (e) { bc = null; }
    api.kr = kr; api.cfg = cfg; api.blocks = {};

    function idb() {
        return new Promise(function (res, rej) {
            var r;
            try { r = root.indexedDB.open(DB, 1); } catch (e) { rej(e); return; }
            r.onupgradeneeded = function () { r.result.createObjectStore(STORE); };
            r.onsuccess = function () { var d = r.result; d.onversionchange = function () { d.close(); }; res(d); };
            r.onerror = function () { rej(r.error); };
            r.onblocked = function () { rej(new Error('blockiert')); };
        });
    }
    function tx(rw, fn) {
        return idb().then(function (d) {
            return new Promise(function (res, rej) {
                var t = d.transaction(STORE, rw), q = fn(t.objectStore(STORE)), out;
                if (q) q.onsuccess = function () { out = q.result; };
                t.oncomplete = function () { d.close(); res(out); };
                t.onerror = t.onabort = function () { d.close(); rej(t.error); };
            });
        });
    }
    function idbGet() { return tx('readonly', function (s) { return s.get(KEY); }).catch(function () { return null; }); }
    function idbPut(r) { return tx('readwrite', function (s) { return s.put(r, KEY); }); }
    function idbWipe() {
        return tx('readwrite', function (s) { return s.delete(KEY); }).catch(function () {
            try { root.indexedDB.deleteDatabase(DB); } catch (e) { /* kein IndexedDB: nichts gespeichert */ }
        });
    }
    /** Sperr-Marker: synchron, VOR dem (asynchronen) Löschen in IndexedDB. Nie werfend (privates Fenster: dann nur IndexedDB). */
    function markLocked(at) { try { var o = +root.localStorage.getItem(MARK) || 0; root.localStorage.setItem(MARK, String(Math.max(o, at))); } catch (e) { /* leer */ } }
    function lockedAt() { try { return +root.localStorage.getItem(MARK) || 0; } catch (e) { return 0; } }
    function say(t) { if (bc) try { bc.postMessage({ t: t }); } catch (e) { /* leer */ } }
    function emit(name, detail) { try { document.dispatchEvent(new CustomEvent(name, { detail: detail || {} })); } catch (e) { /* leer */ } }
    function call(method, params) {
        var o = { method: method, credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' } }, url = 'g18api.php';
        var q = new URLSearchParams(params);
        if (method === 'GET') url += '?' + q.toString(); else o.body = q;
        return fetch(url, o).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'Anfrage abgelehnt (' + r.status + ').' }; }).then(function (j) { j.status = r.status; return j; });
        });
    }
    api.call = call;

    function unlocked() { return !!(kr && kr.unlocked()); }
    api.unlocked = unlocked;
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    /** Tresor-Leiste: Zustand zeigen (Texte stehen im DOM, hier nur sichtbar/unsichtbar + Uhrzeit) */
    function show() {
        var st = rec && unlocked() ? (rec.mode === 'dauer' ? 'dauer' : 'open') : (unlocked() ? 'open' : 'locked');
        document.querySelectorAll('[data-g18v-bar]').forEach(function (bar) {
            bar.querySelectorAll('[data-g18v-state]').forEach(function (x) { x.hidden = x.getAttribute('data-g18v-state') !== st; });
            var t = bar.querySelector('[data-g18v-until]');
            if (t) { var d = new Date(rec && rec.exp ? rec.exp : Date.now()); t.textContent = rec && rec.exp ? pad(d.getHours()) + ':' + pad(d.getMinutes()) : '–'; if (rec && rec.exp) t.setAttribute('datetime', d.toISOString()); }
            var dr = bar.querySelector('input[name="g18v_mode"][value="dauer"]');
            if (dr && cfg.dauer !== true) { var lb = dr.closest('label'); if (lb) lb.hidden = true; dr.checked = false; dr.disabled = true; var h = bar.querySelector('input[name="g18v_mode"][value="2h"]'); if (h) h.checked = true; }
        });
    }
    /** nur diesen Tab leeren (Speicher + Ansichten) – der gespeicherte Schlüssel bleibt */
    function forget(reason) {
        if (timer) clearTimeout(timer);
        timer = 0; rec = null;
        var was = unlocked();
        if (kr) kr.clear();
        show();
        if (was) emit('g18t:lock', { reason: reason || '' });
    }
    /** sperren: Speicher leeren, gespeicherten Schlüssel löschen, alle Tabs benachrichtigen */
    function lock(reason) {
        markLocked(Date.now());   // zuerst: übersteht auch ein abgebrochenes Löschen
        forget(reason || 'sperren');
        say('lock');
        return idbWipe();
    }
    api.lock = lock;
    /** Tor zu (403, andere Bindung): sperren und neu laden – der Server zeigt dann die neutrale Seite */
    function closed() { return lock('tor').then(function () { window.location.reload(); }); }
    api.closed = closed;
    function arm() {
        if (timer) clearTimeout(timer);
        timer = 0;
        if (rec && rec.mode === '2h') timer = setTimeout(function () { lock('ablauf'); }, Math.max(0, Math.min(rec.exp - Date.now(), 2147483000)));
    }
    function mode() {
        var x = document.querySelector('input[name="g18v_mode"]:checked');
        return x && x.value === 'dauer' && cfg.dauer === true ? 'dauer' : '2h';
    }
    /** offenen Schlüsselbund im Browser behalten (2 h oder dauerhaft). Ohne IndexedDB (z. B. privates Fenster): nur dieser Tab. */
    function remember(m) {
        if (!unlocked() || cfg.lock || !cfg.bind) return Promise.resolve(false);
        var r = makeRecord(kr.snapshot(), cfg, m || mode(), Math.max(Date.now(), lockedAt() + 1));
        return idbPut(r).then(function () { rec = r; arm(); show(); say('open'); return true; }, function () { rec = null; show(); return false; });
    }
    api.remember = remember;
    /**
     * gespeicherten Schlüssel holen (wenn noch gültig) – sonst löschen. fromTab: Nachricht eines anderen Tabs – dann sind die Einstellungen
     * DIESES Tabs evtl. veraltet (z. B. alter Tab vor dem neuen Anmelden): bei anderer Bindung/anderem Konto/Recht nur nicht übernehmen, nicht löschen.
     */
    function restore(fromTab) {
        return idbGet().then(function (r) {
            var why = check(r, cfg, Date.now(), lockedAt());
            if (why && fromTab && ['bindung', 'konto', 'recht'].indexOf(why) >= 0) { forget('anderer Tab'); return false; }
            if (why) { if (r) return lock(why).then(function () { return false; }); show(); return false; }
            if (!kr) { rec = r; show(); return false; }   // Seite ohne Verschlüsselung: nur den Zustand zeigen
            if (!kr.restore(r.ring)) return lock('defekt').then(function () { return false; });
            rec = r; arm(); show();
            emit('g18t:open', { restored: true });
            return true;
        });
    }
    api.restore = restore;

    function loadAll() {
        return call('GET', { act: 'all' }).then(function (r) {
            if (r.status === 403) { closed(); throw new Error('Zugang beendet.'); }
            if (!r.ok) throw new Error(r.error || 'Fehler beim Laden.');
            api.blocks = r.blocks && typeof r.blocks === 'object' ? r.blocks : {};
            return api.blocks;
        });
    }
    /** Inhalt mit dem Haupt-Schlüssel neu verschlüsseln, Gegenprobe, nur über die Version speichern → neuer Stand { ver, data } (wirft sonst) */
    function reseal(kind, doc, base) {
        var want = JSON.stringify(doc), blob;
        return kr.seal(doc).then(function (b) { blob = b; return kr.open(b); }).then(function (chk) {
            if (JSON.stringify(chk) !== want) throw new Error('Gegenprobe fehlgeschlagen – nichts geändert.');
            return call('POST', { act: 'g18v_put', kind: kind, base: String(base), data: blob, device: 'web' });
        }).then(function (r) {
            if (r.status === 403 && r.why) { closed(); throw new Error('Zugang beendet.'); }
            if (!r.ok) throw new Error(r.error || (r.status === 409 ? 'Gleichzeitig anderswo geändert – bitte neu laden.' : 'Speichern fehlgeschlagen.'));
            api.blocks[kind] = { ver: r.ver, data: blob };
            return api.blocks[kind];
        });
    }
    /** gleiches Passwort, anderes Salz → auf den Haupt-Schlüssel umstellen. Fehler: Block bleibt, wie er ist (weiter lesbar). → Anzahl */
    function migrate() {
        var prim = kr.primaryId(), n = 0;
        return Object.keys(api.blocks).reduce(function (p, k) {
            return p.then(function () {
                var b = api.blocks[k], id = '';
                try { id = b && b.data ? C.parse(b.data).id : ''; } catch (e) { id = ''; }
                if (!id || id === prim || !kr.knows(b.data)) return;
                return kr.open(b.data).then(function (doc) { return reseal(k, C.checkDoc(doc, k), b.ver); }).then(function () { n++; }, function () { /* bleibt lesbar */ });
            });
        }, Promise.resolve()).then(function () { return n; });
    }
    /**
     * EIN Passwort für alles. opt.allowNew === false: ohne vorhandene Blöcke nicht neu anlegen. Neuer Tresor: ≥ 10 Zeichen + Wiederholung.
     * → { migrated: Anzahl umgestellter Bereiche, foreign: [Bereiche mit anderem Passwort] }
     */
    function unlock(pw, pw2, progress, opt) {
        opt = opt || {};
        if (!kr) return Promise.reject(new Error('Dieser Browser kann nicht sicher verschlüsseln.'));
        if (cfg.lock) return Promise.reject(new Error('Zugang beendet.'));
        return loadAll().then(function (bl) {
            var kinds = Object.keys(bl).filter(function (k) { return bl[k] && bl[k].data; });
            if (!kinds.length) {
                if (opt.allowNew === false) throw new Error('Noch kein Tresor – bitte zuerst in einem Tresor-Bereich anlegen.');
                if (String(pw).length < 10) throw new Error('Bitte mindestens 10 Zeichen.');
                if (pw !== pw2) throw new Error('Die Passwörter stimmen nicht überein.');
            }
            return kr.unlockAll(pw, kinds.map(function (k) { return bl[k].data; }), progress);
        }).then(function () { return migrate(); }).then(function (n) {
            var foreign = Object.keys(api.blocks).filter(function (k) { return api.blocks[k].data && !kr.knows(api.blocks[k].data); });
            return remember().then(function () { emit('g18t:open', { restored: false, migrated: n, foreign: foreign }); return { migrated: n, foreign: foreign }; });
        }, function (e) { if (kr) kr.clear(); show(); throw e; });
    }
    api.unlock = unlock;
    /** Bereich mit anderem (altem) Passwort übernehmen: öffnen, mit dem Haupt-Schlüssel neu verschlüsseln, speichern. b = { ver, data }. Nie löschen. */
    function adopt(kind, pw, progress, b) {
        b = b || api.blocks[kind];
        if (!unlocked()) return Promise.reject(new Error('Tresor ist gesperrt.'));
        if (!b || !b.data) return Promise.reject(new Error('Hier ist nichts zu übernehmen.'));
        var P;
        try { P = C.parse(b.data); } catch (e) { return Promise.reject(e); }
        return C.deriveKey(pw, P.salt, P.logN, P.r, P.p, progress).then(function (key) { return C.openWith(b.data, key); })
            .then(function (doc) { return reseal(kind, C.checkDoc(doc, kind), b.ver); });
    }
    api.adopt = adopt;

    /** Tor noch offen, Bindung/Recht unverändert? (alle 30 s, beim Zurückkehren in den Tab) */
    function ping() {
        if (cfg.lock) return;
        lastPing = Date.now();
        call('GET', { act: 'ping' }).then(function (r) {
            if (r.status === 403 || (r.ok && r.bind !== cfg.bind)) { closed(); return; }
            if (!r.ok) return;
            cfg.dauer = r.dauer === true;
            if (rec && rec.mode === 'dauer' && !cfg.dauer) { lock('recht'); return; }
            show();
            if (!unlocked() && kr) restore();   // nach Verbindungsabbruch wieder öffnen (nur mit gültigem, gespeichertem Schlüssel)
        }, function () { if (unlocked()) forget('offline'); });   // keine Verbindung: nichts entschlüsselt lassen
    }
    /** Tab wieder sichtbar: anderer Tab gesperrt (auch ohne BroadcastChannel)? */
    function recheck() {
        if (document.visibilityState === 'hidden') return;
        idbGet().then(function (r) { if (unlocked() && rec && (!r || check(r, cfg, Date.now(), lockedAt()) !== '')) forget('anderer Tab'); });
        if (Date.now() - lastPing > 5000) ping();
    }

    api.start = function () {
        if (cfg.lock) { lock('tor'); return; }   // neutrale Seite / Tor zu: Schlüssel weg, alle Tabs sperren
        api.ready = restore();
        if (bc) bc.onmessage = function (ev) {
            var t = ev && ev.data && ev.data.t;
            if (t === 'lock') forget('anderer Tab');
            else if (t === 'open' && !unlocked() && kr) restore(true);
        };
        document.querySelectorAll('[data-g18v-lockall]').forEach(function (b) { b.addEventListener('click', function () { lock('knopf'); }); });
        document.querySelectorAll('input[name="g18v_mode"]').forEach(function (x) { x.addEventListener('change', function () { if (unlocked()) remember(); }); });
        document.addEventListener('submit', function (ev) {
            var f = ev.target, a = f && f.querySelector ? f.querySelector('input[name="act"], input[name="action"]') : null;
            if (!a || LOCK_ACTS.indexOf(a.value) < 0 || f.getAttribute('data-g18v-locked')) return;
            ev.preventDefault();
            f.setAttribute('data-g18v-locked', '1');
            lock('formular').then(function () { f.submit(); }, function () { f.submit(); });
        }, true);
        setInterval(ping, 30000);
        document.addEventListener('visibilitychange', recheck);
        window.addEventListener('focus', recheck);
        window.addEventListener('pagehide', function () { forget('verlassen'); });   // Seite verlassen: Ansicht und Speicher leeren (gespeicherter Schlüssel bleibt)
        window.addEventListener('pageshow', function (ev) { if (ev.persisted && kr) restore(); });
        show();
    };
    return api;
}));
