/* SPDX-License-Identifier: AGPL-3.0-only */
/* Ghost18 E5 – Fernsteuerung von Browser zu Browser (eigene Umsetzung). Läuft im Browser (window.G18Remote) und in Node (Tests: tools/tests/g18_remote_test.js).
   Nur Bordmittel: WebCrypto (ECDSA P-256 mit SHA-256), WebSocket. Keine fremden Bibliotheken.

   Befehl (JSON-Objekt, geht über den Live-Dienst – der setzt „from“ = Kennung der sendenden Person selbst):
     { v: 'g18r1', g: <Freigabe-ID>, ts: <ms>, n: <Zähler>, c: 'set'|'pattern'|'ping'|'stop', a: {…}, s: <Signatur, Base64url, 64 Byte r‖s> }
   Signiert wird 'g18r1|' + g + '|' + ts + '|' + n + '|' + c + '|' + JSON(a, Schlüssel sortiert).
   Empfänger prüft (fail closed): Freigabe bekannt + aktiv + nicht abgelaufen, Absender = Kennung der Freigabe, Befehl bekannt, Zeitstempel ≤ 10 s alt
   (und nicht mehr als 10 s in der Zukunft), Zähler größer als jeder bisher angenommene dieser Freigabe UND größer als der Zeitpunkt, an dem die Seite
   des Empfängers geladen bzw. zuletzt Safeword/„Empfang aus“/Vergessen ausgelöst wurde (kein Wiederholen alter Befehle; Zähler bleiben über
   Listen-Aktualisierungen erhalten), Signatur mit dem öffentlichen Schlüssel der Freigabe.
   Ausgeführt wird nur über den Treiber (G18Toys.Driver.command, Quelle 'remote') – Einwilligung, Herzschlag, Zentrale, Fern-Höchststärke
   (setSourceMax('remote', …)) und die Obergrenze der Freigabe gelten dort bzw. werden vorher abgerundet. „stop“ geht immer (auch unsigniert).
   Ohne Lebenszeichen der steuernden Person (≤ 5 s) fällt die Fernsteuerung auf 0. */
(function (root, factory) {
    var m = factory();
    if (typeof module === 'object' && module.exports) module.exports = m;
    else root.G18Remote = m;
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var PROTO = 'g18r1', FRESH_MS = 10000, IDLE_MS = 5000, CMDS = ['set', 'pattern', 'ping', 'stop'];
    var ALG = { name: 'ECDSA', namedCurve: 'P-256' }, SIG = { name: 'ECDSA', hash: 'SHA-256' };
    function subtle() { var c = typeof crypto !== 'undefined' ? crypto : (typeof globalThis !== 'undefined' ? globalThis.crypto : null); if (!c || !c.subtle) throw new Error('WebCrypto fehlt in diesem Browser.'); return c.subtle; }
    function clamp01(x) { x = Number(x); return isFinite(x) ? Math.max(0, Math.min(1, x)) : 0; }
    function round(x, d) { var p = Math.pow(10, d); return Math.round(x * p) / p; }

    // ------------------------------------------------------------------ Kodierung
    function b64u(bytes) {
        var b = new Uint8Array(bytes), s = '';
        for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]);
        var x = typeof btoa === 'function' ? btoa(s) : Buffer.from(s, 'binary').toString('base64');
        return x.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function unb64u(str) {
        str = String(str || '');
        if (!/^[A-Za-z0-9_-]*$/.test(str)) throw new Error('Kodierung ungültig.');
        var x = str.replace(/-/g, '+').replace(/_/g, '/'); while (x.length % 4) x += '=';
        var s = typeof atob === 'function' ? atob(x) : Buffer.from(x, 'base64').toString('binary'), o = new Uint8Array(s.length);
        for (var i = 0; i < s.length; i++) o[i] = s.charCodeAt(i);
        return o;
    }
    function utf8(s) { return new TextEncoder().encode(s); }
    /** JSON mit sortierten Schlüsseln (gleiche Bytes auf beiden Seiten) */
    function stable(v) {
        if (v === null || typeof v !== 'object') return JSON.stringify(v);
        if (Array.isArray(v)) return '[' + v.map(stable).join(',') + ']';
        return '{' + Object.keys(v).sort().map(function (k) { return JSON.stringify(k) + ':' + stable(v[k]); }).join(',') + '}';
    }
    function base(m) { return [PROTO, m.g, m.ts, m.n, m.c, stable(m.a || {})].join('|'); }

    /** Argumente je Befehl auf erlaubte Werte bringen (Senden UND Empfangen) */
    function args(c, a) {
        a = a && typeof a === 'object' ? a : {};
        if (c === 'set') return { lv: round(clamp01(a.lv), 3) };
        if (c === 'pattern') {
            var id = String(a.id || '');
            if (!/^[a-z]{2,12}$/.test(id)) throw new Error('Unbekanntes Muster.');
            return { id: id, speed: round(Math.max(0.25, Math.min(4, Number(a.speed) || 1)), 2), strength: round(clamp01(a.strength === undefined ? 0.6 : a.strength), 3),
                seconds: Math.max(0, Math.min(600, parseInt(a.seconds, 10) || 0)) };
        }
        return {};
    }

    // ------------------------------------------------------------------ Schlüssel
    /** neues Schlüsselpaar: privater Schlüssel NICHT extrahierbar; öffentlicher als Base64url (65 Byte unkomprimiert) */
    function genKey() {
        var S = subtle();
        return S.generateKey(ALG, false, ['sign', 'verify']).then(function (kp) {
            return S.exportKey('raw', kp.publicKey).then(function (raw) { return { priv: kp.privateKey, pub: b64u(raw) }; });
        });
    }
    function importPub(b64) {
        var raw = unb64u(b64);
        if (raw.length !== 65 || raw[0] !== 4) return Promise.reject(new Error('Öffentlicher Schlüssel ungültig.'));
        return subtle().importKey('raw', raw, ALG, false, ['verify']);
    }
    /** Fingerabdruck wie der Server (erste 16 Hex-Zeichen von SHA-256 über die 65 Byte) */
    function kidOf(b64) {
        return subtle().digest('SHA-256', unb64u(b64)).then(function (h) {
            return Array.prototype.map.call(new Uint8Array(h).slice(0, 8), function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
        });
    }

    /** Schlüsselablage im Browser: IndexedDB „g18“ (nur nicht extrahierbare Schlüssel, je Freigabe); ohne IndexedDB nur im Speicher dieses Tabs */
    function KeyStore(idb) {
        this.mem = new Map(); this.idb = idb === undefined ? (typeof indexedDB !== 'undefined' ? indexedDB : null) : idb;
    }
    KeyStore.prototype.db = function () {
        var self = this;
        if (!this.idb) return Promise.resolve(null);
        if (this._db) return this._db;
        this._db = new Promise(function (res) {
            try {
                var rq = self.idb.open('g18', 1);
                rq.onupgradeneeded = function () { if (!rq.result.objectStoreNames.contains('rkeys')) rq.result.createObjectStore('rkeys'); };
                rq.onsuccess = function () { res(rq.result); };
                rq.onerror = function () { res(null); };
            } catch (e) { res(null); }
        });
        return this._db;
    };
    KeyStore.prototype.tx = function (mode, fn) {
        return this.db().then(function (db) {
            if (!db) return null;
            return new Promise(function (res) {
                try { var t = db.transaction('rkeys', mode), st = t.objectStore('rkeys'), rq = fn(st); t.oncomplete = function () { res(rq ? rq.result : null); }; t.onerror = function () { res(null); }; }
                catch (e) { res(null); }
            });
        });
    };
    KeyStore.prototype.get = function (id) { var self = this; if (this.mem.has(id)) return Promise.resolve(this.mem.get(id)); return this.tx('readonly', function (s) { return s.get(id); }).then(function (v) { if (v) self.mem.set(id, v); return v || null; }); };
    KeyStore.prototype.put = function (id, rec) { this.mem.set(id, rec); return this.tx('readwrite', function (s) { return s.put(rec, id); }); };
    KeyStore.prototype.del = function (id) { this.mem.delete(id); return this.tx('readwrite', function (s) { return s.delete(id); }); };
    /** alles löschen (Not-Aus, Einwilligung weg, Ausschalten) */
    KeyStore.prototype.clear = function () { this.mem.clear(); return this.tx('readwrite', function (s) { return s.clear(); }); };
    /** nur diese Freigaben behalten */
    KeyStore.prototype.keep = function (ids) {
        var self = this, keep = {}; (ids || []).forEach(function (i) { keep[i] = 1; });
        Array.from(this.mem.keys()).forEach(function (k) { if (!keep[k]) self.mem.delete(k); });
        return this.tx('readonly', function (s) { return s.getAllKeys ? s.getAllKeys() : null; }).then(function (keys) {
            return Promise.all((keys || []).filter(function (k) { return !keep[k]; }).map(function (k) { return self.del(k); }));
        });
    };

    // ------------------------------------------------------------------ Senden (steuernde Person)
    function Signer(priv, grant, opt) { opt = opt || {}; this.priv = priv; this.g = String(grant); this.last = 0; this.now = opt.now || function () { return Date.now(); }; }
    /** → Promise(Befehl) – Zähler steigt immer (mindestens die aktuelle Zeit in ms) */
    Signer.prototype.sign = function (c, a) {
        if (CMDS.indexOf(c) < 0) return Promise.reject(new Error('Unbekannter Befehl.'));
        var t = this.now(), m;
        try { m = { v: PROTO, g: this.g, ts: t, n: Math.max(this.last + 1, t), c: c, a: args(c, a) }; } catch (e) { return Promise.reject(e); }
        this.last = m.n;
        return subtle().sign(SIG, this.priv, utf8(base(m))).then(function (sig) { m.s = b64u(sig); return m; });
    };

    // ------------------------------------------------------------------ Prüfen (empfangende Person)
    /** opt: { now } – Startzeit = jetzt (Befehle mit kleinerem Zähler gelten als alt) */
    function Verifier(opt) {
        opt = opt || {};
        this.now = opt.now || function () { return Date.now(); };
        this.start = this.now(); this.grants = new Map(); this.last = {};
    }
    /** Liste vom Server (r_state.mine): nur aktive mit Schlüssel. → Promise([entfernte IDs]) */
    Verifier.prototype.setGrants = function (list, nowSec) {
        var self = this, next = new Map(), jobs = [], removed = [];
        (list || []).forEach(function (g) {
            if (!g || g.status !== 'aktiv' || !g.pub || !g.ready || !/^[0-9a-f]{20}$/.test(String(g.id))) return;
            var old = self.grants.get(g.id), exp = g.expires ? Number(g.expires) * 1000 : 0;
            var rec = { id: g.id, pub: g.pub, cap: clamp01((g.cap | 0) / 100), expires: exp, from: String(g.from || ''), name: String(g.name || ''), key: old && old.pub === g.pub ? old.key : null };
            next.set(g.id, rec);
            if (!rec.key) jobs.push(importPub(g.pub).then(function (k) { rec.key = k; }, function () { next.delete(g.id); }));
        });
        this.grants.forEach(function (g, id) { var n = next.get(id); if (!n || n.pub !== g.pub || n.cap < g.cap) removed.push(id); });
        // Prüfung E6 (wie die App, vrc_nexus backend/g18remote.js): Zähler („last“) bleiben über Listen-Aktualisierungen erhalten – sonst ließe sich
        // nach einer kurz leeren Liste (Netzfehler, Neuladen der Liste) ein ≤ 10 s alter Befehl einmal wiederholen
        return Promise.all(jobs).then(function () { self.grants = next; return removed; });
    };
    /** ab jetzt gelten nur Befehle, die NACH diesem Zeitpunkt signiert wurden (Safeword, Empfang aus) – Freigaben bleiben bekannt */
    Verifier.prototype.forget = function () { this.start = Math.max(this.start, this.now()); };
    /** alles vergessen (Not-Aus, Tor zu, Schlüssel gelöscht): Freigaben weg und nur noch Befehle, die danach signiert wurden */
    Verifier.prototype.clear = function () { this.grants = new Map(); this.forget(); };
    /** → Promise({ ok, why, grant, c, a }) – zählt den Befehl nur, wenn alles stimmt */
    Verifier.prototype.verify = function (m, from) {
        var self = this, no = function (why) { return Promise.resolve({ ok: false, why: why }); };
        if (!m || typeof m !== 'object' || m.v !== PROTO) return no('Format unbekannt.');
        var g = this.grants.get(String(m.g || ''));
        if (!g || !g.key) return no('Keine gültige Freigabe.');
        if (g.expires && this.now() > g.expires) return no('Freigabe abgelaufen.');
        if (!g.from || typeof from !== 'string' || from !== g.from) return no('Falscher Absender.');   // Absender setzt der Live-Dienst – ohne ihn nie (Prüfung E5)
        if (CMDS.indexOf(m.c) < 0) return no('Unbekannter Befehl.');
        var ts = Number(m.ts), n = Number(m.n), t = this.now();
        if (!isFinite(ts) || Math.abs(t - ts) > FRESH_MS) return no('Befehl zu alt oder Uhrzeit falsch.');
        if (!isFinite(n) || n !== Math.floor(n) || n <= Math.max(this.last[g.id] || 0, this.start)) return no('Befehl doppelt oder zu alt.');
        var a; try { a = args(m.c, m.a); } catch (e) { return no(e.message); }
        if (stable(a) !== stable(m.a || {})) return no('Werte außerhalb der Grenzen.');
        var sig; try { sig = unb64u(m.s); } catch (e) { return no('Signatur fehlt.'); }
        if (sig.length !== 64) return no('Signatur fehlt.');
        return subtle().verify(SIG, g.key, sig, utf8(base(m))).then(function (ok) {
            if (!ok) return { ok: false, why: 'Signatur falsch.' };
            if (n <= Math.max(self.last[g.id] || 0, self.start)) return { ok: false, why: 'Befehl doppelt oder zu alt.' };   // zwei gleichzeitige Prüfungen
            self.last[g.id] = n;
            return { ok: true, grant: g, c: m.c, a: a };
        }, function () { return { ok: false, why: 'Signatur falsch.' }; });
    };

    // ------------------------------------------------------------------ Ausführen (empfangende Person)
    /** opt: { verifier, Player (G18Toys.Player), patternFn (G18Toys.patternFn), now, timers, rmax 0–1 } */
    function Receiver(driver, opt) {
        opt = opt || {};
        this.d = driver; this.v = opt.verifier || new Verifier({ now: opt.now }); this.now = opt.now || function () { return Date.now(); };
        this.T = opt.timers || { setInterval: setInterval.bind(null), clearInterval: clearInterval.bind(null) };
        this.on = false; this.red = false; this.lastAt = 0; this.active = ''; this.patFn = opt.patternFn || null;
        this.player = opt.Player ? new opt.Player(driver, { now: opt.now, timers: opt.timers }) : null;
        this.h = {}; this.log = [];
        this.setMax(opt.rmax === undefined ? 0 : opt.rmax);
        var self = this; driver.onHalt(function () { self.active = ''; self.lastAt = 0; });
        this.timer = null;
    }
    Receiver.prototype.emit = function (ev, x) { (this.h[ev] || []).forEach(function (f) { try { f(x); } catch (e) { /* Ansicht */ } }); };
    Receiver.prototype.onEv = function (ev, f) { (this.h[ev] = this.h[ev] || []).push(f); return this; };
    Receiver.prototype.note = function (t) { this.log.unshift({ at: this.now(), t: String(t).slice(0, 160) }); this.log.length = Math.min(this.log.length, 30); this.emit('log', this.log); };
    /** eigene Fern-Höchststärke (0–1) – der Treiber kappt zusätzlich mit der Zentrale */
    Receiver.prototype.setMax = function (v) {
        var nv = clamp01(v), lower = this.rmax !== undefined && nv < this.rmax;
        this.rmax = nv; this.d.setSourceMax('remote', nv);
        if (lower && this.active) this.halt('Fern-Höchststärke gesenkt');   // Prüfung E5: laufende Stärke nicht bis zum nächsten Befehl über der neuen Grenze lassen
    };
    Receiver.prototype.start = function () {
        var self = this; this.on = true;
        if (!this.timer) this.timer = this.T.setInterval(function () { self.tick(); }, 500);
        this.emit('state');
    };
    /** Empfang aus: alles stoppen */
    Receiver.prototype.stop = function (why) {
        this.on = false; this.v.forget();   // nach „Empfang aus“ nie ein vorher signierter Befehl
        if (this.timer) { this.T.clearInterval(this.timer); this.timer = null; }
        return this.halt(why || 'aus');
    };
    /** sofort alles anhalten (Treiber: StopAllDevices + Abspieler) */
    Receiver.prototype.halt = function (why) {
        var had = !!this.active; this.active = ''; this.lastAt = 0;
        if (this.player) this.player.stop(true);
        if (why) this.note('⏹ ' + why);
        this.emit('state');
        return this.d.stopAll('stopp').then(function () { return had; });
    };
    /** Ampel Rot / Safeword: stoppt und sperrt, bis bewusst Grün */
    Receiver.prototype.setRed = function (on) { this.red = !!on; if (on) { this.v.forget(); this.halt('Rot – gesperrt bis Grün'); } else { this.note('🟢 Grün'); this.emit('state'); } };
    /** Totmann der Gegenseite: ohne Lebenszeichen ≤ 5 s → anhalten */
    Receiver.prototype.tick = function () { if (this.active && this.now() - this.lastAt > IDLE_MS) this.halt('Keine Lebenszeichen der steuernden Person'); };
    /** neue Freigabe-Liste: entfernte, geänderte oder gesenkte Freigaben → sofort anhalten */
    Receiver.prototype.setGrants = function (list) {
        var self = this;
        return this.v.setGrants(list).then(function (removed) { if (removed.length && self.active) return self.halt('Freigabe beendet oder geändert').then(function () { return removed; }); return removed; });
    };
    /** Nachricht vom Live-Dienst → Promise({ ok, why }) */
    Receiver.prototype.handle = function (m, from) {
        var self = this;
        if (m && m.c === 'stop') { return this.halt('Stopp der steuernden Person').then(function () { return { ok: true }; }); }   // Stopp geht immer
        if (!this.on) return Promise.resolve({ ok: false, why: 'Empfang ist aus.' });
        if (this.red) return Promise.resolve({ ok: false, why: 'Rot – gesperrt bis Grün.' });
        return this.v.verify(m, from).then(function (r) {
            if (!r.ok) { self.note('⛔ ' + r.why); return r; }
            if (!self.on || self.red) return { ok: false, why: 'Empfang ist aus.' };
            var g = r.grant;
            if (self.active && self.active !== g.id && self.now() - self.lastAt <= IDLE_MS) return { ok: false, why: 'Gerade steuert jemand anderes.' };
            if (self.active !== g.id) self.note('🔗 ' + (g.name || 'Freigabe') + ' steuert');
            self.active = g.id; self.lastAt = self.now();
            if (r.c === 'ping') { self.emit('state'); return { ok: true }; }
            if (r.c === 'set') {
                if (self.player) self.player.stop(true);
                return self.d.command({ src: 'remote', device: 'all', type: 'level', value: Math.min(r.a.lv, g.cap) }).then(function (x) { if (!x.ok) self.note('⛔ ' + x.why); self.emit('state'); return x; });
            }
            if (r.c === 'pattern') {
                var fn = null; try { fn = self.patFn ? self.patFn(r.a.id) : null; } catch (e) { fn = null; }   // nur eingebaute Muster (die Ansicht übergibt sie)
                if (!fn || !self.player) return { ok: false, why: 'Unbekanntes Muster.' };
                var why = self.d.reason('remote'); if (why) { self.note('⛔ ' + why); return { ok: false, why: why }; }
                self.player.play(fn, { src: 'remote', speed: r.a.speed, strength: Math.min(r.a.strength, g.cap), seconds: r.a.seconds, name: r.a.id });
                self.emit('state');
                return { ok: true };
            }
            return { ok: false, why: 'Unbekannter Befehl.' };
        });
    };

    // ------------------------------------------------------------------ Live-Dienst (Verbindungsart „toyweb“)
    /** opt: { url, token: () => Promise(string), recv: bool, WebSocket, onMsg(m, from), onCtl(ev), onState(state, why), timers, renewMs } */
    function Live(opt) {
        this.o = opt; this.ws = null; this.state = 'aus'; this.wanted = false; this.retry = 0; this.renew = null; this.seq = 0;
        this.T = opt.timers || { setTimeout: setTimeout.bind(null), clearTimeout: clearTimeout.bind(null), setInterval: setInterval.bind(null), clearInterval: clearInterval.bind(null) };
    }
    Live.prototype.set = function (s, why) { this.state = s; if (this.o.onState) this.o.onState(s, why || ''); };
    Live.prototype.hello = function () {
        var self = this, ws = this.ws;
        return this.o.token().then(function (t) { if (self.ws === ws && ws && ws.readyState === 1) ws.send(JSON.stringify({ t: 'hello', scope: 'toyweb', token: t, recv: !!self.o.recv })); },
            function (e) { self.close(e && e.message ? e.message : 'Anmeldung fehlgeschlagen'); });
    };
    Live.prototype.open = function () {
        var self = this, W = this.o.WebSocket || (typeof WebSocket !== 'undefined' ? WebSocket : null);
        this.wanted = true;
        if (this.ws || !W) { if (!W) this.set('fehler', 'Kein WebSocket.'); return; }
        var ws; try { ws = new W(this.o.url); } catch (e) { this.set('fehler', 'Adresse ungültig.'); return; }
        this.ws = ws; this.set('verbinde');
        ws.onopen = function () { self.hello(); };
        ws.onmessage = function (ev) {
            var m; try { m = JSON.parse(String(ev.data)); } catch (e) { return; }
            if (m.t === 'ready') { self.retry = 0; self.set('bereit'); if (!self.renew) self.renew = self.T.setInterval(function () { self.hello(); }, self.o.renewMs || 120000); return; }
            if (m.t === 'msg') { var o; try { o = JSON.parse(String(m.msg)); } catch (e) { return; } if (self.o.onMsg) self.o.onMsg(o, String(m.from || '')); return; }
            if (m.t === 'toyweb') { if (self.o.onCtl) self.o.onCtl(String(m.ev || '')); return; }
            if (m.t === 'error' && self.o.onError) self.o.onError(String(m.error || ''), m.id);
            if (m.t === 'sent' && self.o.onSent) self.o.onSent(m);
        };
        var gone = function (ev) {
            if (self.ws !== ws) return;
            self.ws = null; if (self.renew) { self.T.clearInterval(self.renew); self.renew = null; }
            self.set(self.wanted ? 'getrennt' : 'aus', ev && ev.reason ? String(ev.reason) : '');
            if (self.wanted) { var d = Math.min(30000, 2000 * Math.pow(2, self.retry++)); self.T.setTimeout(function () { if (self.wanted && !self.ws) self.open(); }, d); }
        };
        ws.onclose = gone; ws.onerror = function () { try { ws.close(); } catch (e) { /* zu */ } gone(); };
    };
    Live.prototype.close = function (why) {
        this.wanted = false;
        var ws = this.ws; this.ws = null;
        if (this.renew) { this.T.clearInterval(this.renew); this.renew = null; }
        if (ws) { try { ws.close(); } catch (e) { /* zu */ } }
        this.set('aus', why || '');
    };
    Live.prototype.ready = function () { return this.state === 'bereit' && !!this.ws; };
    /** signierten Befehl an eine Kennung schicken → false, wenn nicht verbunden */
    Live.prototype.send = function (to, obj) {
        if (!this.ready() || !/^[0-9a-f]{64}$/.test(String(to))) return false;
        try { this.ws.send(JSON.stringify({ t: 'send', to: to, msg: JSON.stringify(obj), id: ++this.seq })); return true; } catch (e) { return false; }
    };

    return { PROTO: PROTO, FRESH_MS: FRESH_MS, IDLE_MS: IDLE_MS, CMDS: CMDS, b64u: b64u, unb64u: unb64u, stable: stable, base: base, args: args,
        genKey: genKey, importPub: importPub, kidOf: kidOf, KeyStore: KeyStore, Signer: Signer, Verifier: Verifier, Receiver: Receiver, Live: Live };
}));
