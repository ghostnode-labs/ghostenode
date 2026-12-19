/* SPDX-License-Identifier: AGPL-3.0-only */
/* Ghost18 E4 – Geräte-Treiber im Browser (eigene Umsetzung). Läuft im Browser (window.G18Toys) und in Node (Tests: tools/tests/g18_toys_test.js).
   Verbindung nur zur lokalen Intiface-Brücke (ws://127.0.0.1:<port> oder ws://localhost:<port>) im Nachrichtenformat Buttplug v3
   (öffentliche Protokoll-Beschreibung: buttplug-spec, Nachrichten RequestServerInfo, RequestDeviceList, StartScanning, StopScanning,
   ScalarCmd, LinearCmd, RotateCmd, SensorReadCmd, StopDeviceCmd, StopAllDevices, Ping). Studiert, nicht kopiert: eigenes Projekt
   VRC Nexus apps/vrc-nexus/backend/toys.js, toylab.js (Zeitleisten-Formen lin/step/ease, Mixer mul/max/avg/alt), toyplay.js (Funscript).

   Schutz (fail closed) liegt im Treiber, nicht in der Ansicht:
   - stopAll() geht IMMER (ohne Einwilligung, ohne Herzschlag, auch gesperrt) und beendet zuerst alle laufenden Abspieler.
   - Stärke = min(Wert, Höchststärke der Seite, Höchststärke der Zentrale, Grenze der Quelle) – die Seite kann nur senken.
   - Totmann: ohne frischen Herzschlag der Webseite (≤ beatMs, Standard 5 s) geht kein Befehl raus, und ein ausbleibender Herzschlag
     stoppt alles; Tor zu / Not-Aus → stoppen und dauerhaft sperren; Tab versteckt, Seite verlassen, Verbindung weg → stoppen.
   - Einwilligung je Funktion (Quelle = Bereich der Seite) vor jedem Befehl; echte Geräte zusätzlich mit Einwilligung „toys“.
   Schnittstelle für spätere Empfänger (z. B. Fernsteuerung): driver.command({ src, device, type, value, … }) → { ok, why }. */
(function (root, factory) {
    var m = factory();
    if (typeof module === 'object' && module.exports) module.exports = m;
    else root.G18Toys = m;
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var HOSTS = ['127.0.0.1', 'localhost'];
    var VERSION = 3;
    function clamp01(x) { x = Number(x); return isFinite(x) ? Math.max(0, Math.min(1, x)) : 0; }
    function int(x, lo, hi, def) { var n = parseInt(x, 10); if (!isFinite(n)) return def; return Math.max(lo, Math.min(hi, n)); }
    function arr(x) { return Array.isArray(x) ? x : []; }
    function str(x, max) { return String(x === undefined || x === null ? '' : x).slice(0, max || 200); }

    /** Adresse der Brücke – nur Loopback, nur Ports 1024–65535 */
    function bridgeUrl(host, port) {
        if (HOSTS.indexOf(host) < 0) throw new Error('Nur 127.0.0.1 oder localhost sind erlaubt.');
        var p = parseInt(port, 10);
        if (!(p >= 1024 && p <= 65535) || String(p) !== String(port).trim()) throw new Error('Ungültiger Port (1024–65535).');
        return 'ws://' + host + ':' + p;
    }

    function Emitter() { this._h = {}; }
    Emitter.prototype.on = function (ev, fn) { (this._h[ev] = this._h[ev] || []).push(fn); return this; };
    Emitter.prototype.emit = function (ev, a, b) { (this._h[ev] || []).slice().forEach(function (fn) { try { fn(a, b); } catch (e) { /* Ansicht darf den Treiber nie stoppen */ } }); };

    // ------------------------------------------------------------------ Gerät aus DeviceList/DeviceAdded (v3)
    function parseDevice(d) {
        var m = (d && d.DeviceMessages) || {};
        var dev = { index: d.DeviceIndex | 0, name: str(d.DeviceDisplayName || d.DeviceName || 'Gerät', 80),
            scalars: arr(m.ScalarCmd).map(function (s, i) { return { index: i, type: str(s.ActuatorType || 'Vibrate', 20), steps: int(s.StepCount, 1, 1000, 20), desc: str(s.FeatureDescriptor, 60) }; }),
            linear: arr(m.LinearCmd).map(function (s, i) { return { index: i, steps: int(s.StepCount, 1, 1000, 100) }; }),
            rotate: arr(m.RotateCmd).map(function (s, i) { return { index: i, steps: int(s.StepCount, 1, 1000, 20) }; }),
            sensors: arr(m.SensorReadCmd).map(function (s, i) { return { index: i, type: str(s.SensorType, 20), range: arr(s.SensorRange) }; }),
            battery: null };
        return dev;
    }

    // ------------------------------------------------------------------ Buttplug-v3-Client über WebSocket
    /** opt: { WebSocket, name, timeout (ms), timers } */
    function Client(opt) {
        Emitter.call(this);
        opt = opt || {};
        this.WS = opt.WebSocket || (typeof WebSocket !== 'undefined' ? WebSocket : null);
        this.name = str(opt.name || 'GhostNode Web', 60);
        this.timeout = opt.timeout || 5000;
        this.T = opt.timers || { setTimeout: setTimeout.bind(null), clearTimeout: clearTimeout.bind(null), setInterval: setInterval.bind(null), clearInterval: clearInterval.bind(null) };
        this.ws = null; this.id = 1; this.wait = new Map(); this.devices = new Map(); this.state = 'aus'; this.server = null; this.pinger = null; this.scanning = false;
        this.virtual = false;
    }
    Client.prototype = Object.create(Emitter.prototype);
    Client.prototype.connected = function () { return this.state === 'verbunden'; };
    Client.prototype.connect = function (url) {
        var self = this;
        if (!this.WS) return Promise.reject(new Error('Dieser Browser kann keine WebSocket-Verbindung öffnen.'));
        if (this.ws) this.close();
        return new Promise(function (resolve, reject) {
            var ws, done = false;
            try { ws = new self.WS(url); } catch (e) { reject(new Error('Verbindung blockiert: ' + (e && e.message || e))); return; }
            self.ws = ws; self.state = 'verbinde'; self.emit('state', self.state);
            var fail = function (msg) { if (done) return; done = true; self.close(); reject(new Error(msg)); };
            var tmo = self.T.setTimeout(function () { fail('Keine Antwort von Intiface (Zeitüberschreitung).'); }, self.timeout * 2);
            ws.onmessage = function (ev) { self.onData(ev.data); };
            ws.onerror = function () { fail('Verbindung fehlgeschlagen oder vom Browser blockiert.'); };
            ws.onclose = function () {
                var was = self.state;
                self.reset();
                if (!done) { done = true; self.T.clearTimeout(tmo); reject(new Error('Verbindung fehlgeschlagen oder vom Browser blockiert.')); }
                if (was !== 'aus') self.emit('close');
            };
            ws.onopen = function () {
                self.req({ RequestServerInfo: { ClientName: self.name, MessageVersion: VERSION } }).then(function (r) {
                    var si = r.ServerInfo || {};
                    if ((si.MessageVersion | 0) < VERSION) throw new Error('Intiface ist zu alt (Nachrichtenformat ' + (si.MessageVersion | 0) + ', nötig ' + VERSION + ').');
                    self.server = { name: str(si.ServerName || 'Intiface', 80), version: si.MessageVersion | 0, ping: si.MaxPingTime | 0 };
                    if (self.server.ping > 0) self.pinger = self.T.setInterval(function () { self.req({ Ping: {} }).catch(function () { /* Server trennt selbst */ }); }, Math.max(200, Math.floor(self.server.ping / 2)));
                    // Sicherheit: nach jedem (Wieder-)Verbinden erst alles stoppen – falls die Brücke Geräte beim Trennen nicht selbst angehalten hat
                    return self.req({ StopAllDevices: {} }).catch(function () { /* ältere Brücken: weiter, Gerätebefehle prüfen ohnehin die Grenzen */ }).then(function () { return self.req({ RequestDeviceList: {} }); });
                }).then(function (r) {
                    arr((r.DeviceList || {}).Devices).forEach(function (d) { self.addDevice(d); });
                    done = true; self.T.clearTimeout(tmo);
                    self.state = 'verbunden'; self.emit('state', self.state);
                    resolve(self.server);
                }).catch(function (e) { fail(e.message || 'Handshake fehlgeschlagen.'); });
            };
        });
    };
    Client.prototype.reset = function () {
        if (this.pinger) { this.T.clearInterval(this.pinger); this.pinger = null; }
        this.wait.forEach(function (w) { w.reject(new Error('Verbindung getrennt.')); });
        this.wait.clear(); this.devices.clear(); this.ws = null; this.state = 'aus'; this.scanning = false;
        this.emit('state', this.state); this.emit('devices');
    };
    Client.prototype.close = function () {
        var ws = this.ws;
        if (ws) { ws.onclose = null; ws.onmessage = null; ws.onerror = null; try { ws.close(); } catch (e) { /* leer */ } }
        var was = this.state; this.reset();
        if (was !== 'aus') this.emit('close');
    };
    Client.prototype.rawSend = function (list) {
        if (!this.ws || this.ws.readyState !== 1) return false;
        try { this.ws.send(JSON.stringify(list)); return true; } catch (e) { return false; }
    };
    Client.prototype.req = function (msg) {
        var self = this, type = Object.keys(msg)[0], id = this.id++;
        if (this.id > 4294967000) this.id = 1;
        msg[type].Id = id;
        return new Promise(function (resolve, reject) {
            if (!self.rawSend([msg])) { reject(new Error('Nicht verbunden.')); return; }
            var t = self.T.setTimeout(function () { self.wait.delete(id); reject(new Error('Zeitüberschreitung (' + type + ').')); }, self.timeout);
            self.wait.set(id, { resolve: function (v) { self.T.clearTimeout(t); resolve(v); }, reject: function (e) { self.T.clearTimeout(t); reject(e); } });
        });
    };
    Client.prototype.onData = function (data) {
        var list;
        try { list = JSON.parse(String(data)); } catch (e) { return; }
        var self = this;
        arr(list).forEach(function (m) {
            if (!m || typeof m !== 'object') return;
            var type = Object.keys(m)[0], body = m[type] || {}, id = body.Id | 0;
            if (id && self.wait.has(id)) {
                var w = self.wait.get(id); self.wait.delete(id);
                if (type === 'Error') w.reject(new Error(str(body.ErrorMessage || 'Fehler von Intiface', 200)));
                else { var o = {}; o[type] = body; w.resolve(o); }
                return;
            }
            if (type === 'DeviceAdded') { self.addDevice(body); self.emit('devices'); }
            else if (type === 'DeviceRemoved') { self.devices.delete(body.DeviceIndex | 0); self.emit('devices'); }
            else if (type === 'ScanningFinished') { self.scanning = false; self.emit('scan', false); }
            else if (type === 'Error') self.emit('error', str(body.ErrorMessage, 200));
        });
    };
    Client.prototype.addDevice = function (d) { var dev = parseDevice(d); this.devices.set(dev.index, dev); this.emit('devices'); return dev; };
    Client.prototype.list = function () { return Array.from(this.devices.values()); };
    Client.prototype.scan = function (on) {
        var self = this;
        return this.req(on ? { StartScanning: {} } : { StopScanning: {} }).then(function () { self.scanning = !!on; self.emit('scan', self.scanning); });
    };
    Client.prototype.scalar = function (dev, scalars) { return this.req({ ScalarCmd: { DeviceIndex: dev, Scalars: scalars } }); };
    Client.prototype.linear = function (dev, vectors) { return this.req({ LinearCmd: { DeviceIndex: dev, Vectors: vectors } }); };
    Client.prototype.rotate = function (dev, rotations) { return this.req({ RotateCmd: { DeviceIndex: dev, Rotations: rotations } }); };
    Client.prototype.stopDevice = function (dev) { return this.req({ StopDeviceCmd: { DeviceIndex: dev } }); };
    Client.prototype.stopAll = function () {
        // ohne auf die Antwort zu warten zuerst senden – Stopp darf nie an einer Zeitüberschreitung hängen
        return this.req({ StopAllDevices: {} });
    };
    Client.prototype.battery = function (dev) {
        var d = this.devices.get(dev), s = d && d.sensors.filter(function (x) { return x.type === 'Battery'; })[0], self = this;
        if (!s) return Promise.resolve(null);
        return this.req({ SensorReadCmd: { DeviceIndex: dev, SensorIndex: s.index, SensorType: 'Battery' } }).then(function (r) {
            var data = arr((r.SensorReading || {}).Data), range = arr(s.range[0]), hi = Number(range[1]) || 100;
            var v = Math.round(Math.max(0, Math.min(100, (Number(data[0]) || 0) / hi * 100)));
            if (self.devices.has(dev)) self.devices.get(dev).battery = v;
            return v;
        });
    };

    // ------------------------------------------------------------------ Test-Modus: virtuelles Spielzeug (kein Netz)
    function VirtualClient() {
        Emitter.call(this);
        this.virtual = true; this.state = 'aus'; this.devices = new Map(); this.levels = {}; this.log = []; this.server = null; this.scanning = false;
    }
    VirtualClient.prototype = Object.create(Emitter.prototype);
    VirtualClient.prototype.connected = function () { return this.state === 'verbunden'; };
    VirtualClient.prototype.connect = function () {
        var self = this;
        this.state = 'verbunden'; this.server = { name: 'Test-Modus', version: VERSION, ping: 0 };
        [{ DeviceIndex: 0, DeviceName: 'Test: Vibration (2 Motoren)', DeviceMessages: { ScalarCmd: [{ ActuatorType: 'Vibrate', StepCount: 20 }, { ActuatorType: 'Vibrate', StepCount: 20 }], SensorReadCmd: [{ SensorType: 'Battery', SensorRange: [[0, 100]] }] } },
         { DeviceIndex: 1, DeviceName: 'Test: Hub (linear)', DeviceMessages: { LinearCmd: [{ StepCount: 100 }] } },
         { DeviceIndex: 2, DeviceName: 'Test: Rotation', DeviceMessages: { RotateCmd: [{ StepCount: 20 }] } }]
            .forEach(function (d) { var dev = parseDevice(d); dev.battery = 87; self.devices.set(dev.index, dev); });
        this.emit('state', this.state); this.emit('devices');
        return Promise.resolve(this.server);
    };
    VirtualClient.prototype.close = function () { var was = this.state; this.state = 'aus'; this.devices.clear(); this.levels = {}; this.emit('state', this.state); this.emit('devices'); if (was !== 'aus') this.emit('close'); };
    VirtualClient.prototype.list = Client.prototype.list;
    VirtualClient.prototype.rec = function (msg, key, v) { this.log.push(msg); if (this.log.length > 500) this.log.shift(); if (key !== undefined) { this.levels[key] = v; this.emit('level', key, v); } return Promise.resolve({ Ok: {} }); };
    VirtualClient.prototype.scan = function (on) { this.scanning = false; this.emit('scan', false); return Promise.resolve(); };
    VirtualClient.prototype.scalar = function (dev, sc) { var self = this; sc.forEach(function (s) { self.levels[dev + ':s' + s.Index] = s.Scalar; self.emit('level', dev + ':s' + s.Index, s.Scalar); }); return this.rec({ ScalarCmd: { DeviceIndex: dev, Scalars: sc } }); };
    VirtualClient.prototype.linear = function (dev, v) { return this.rec({ LinearCmd: { DeviceIndex: dev, Vectors: v } }, dev + ':l0', v[0] ? v[0].Position : 0); };
    VirtualClient.prototype.rotate = function (dev, r) { return this.rec({ RotateCmd: { DeviceIndex: dev, Rotations: r } }, dev + ':r0', r[0] ? r[0].Speed : 0); };
    VirtualClient.prototype.stopDevice = function (dev) { var self = this; Object.keys(this.levels).forEach(function (k) { if (k.indexOf(dev + ':') === 0 && k.slice(-2) !== 'l0') { self.levels[k] = 0; self.emit('level', k, 0); } }); return this.rec({ StopDeviceCmd: { DeviceIndex: dev } }); };
    VirtualClient.prototype.stopAll = function () { var self = this; Object.keys(this.levels).forEach(function (k) { if (k.slice(-2) !== 'l0') { self.levels[k] = 0; self.emit('level', k, 0); } }); return this.rec({ StopAllDevices: {} }); };
    VirtualClient.prototype.battery = function (dev) { var d = this.devices.get(dev); return Promise.resolve(d ? d.battery : null); };

    // ------------------------------------------------------------------ Treiber mit Schutz
    var HARD = { panik: 'Not-Aus aktiv – Spielzeug gesperrt.', tor: 'Kein Zugang mehr – Spielzeug gesperrt.' };
    var SOFT = { herzschlag: 'Keine Verbindung zur Webseite – angehalten.', versteckt: 'Tab im Hintergrund – angehalten.', seite: 'Seite verlassen – angehalten.', getrennt: 'Verbindung getrennt – angehalten.', stopp: 'Gestoppt.' };
    var MIN_FULL_STROKE_MS = 150;   // schnellster voller Hub bei 100 %; bei geringerer Höchststärke entsprechend langsamer

    /** opt: { section, consent: {bereich: bool}, max (0–1, Zentrale), beatMs, now(), timers } */
    function Driver(opt) {
        Emitter.call(this);
        opt = opt || {};
        this.section = str(opt.section || '', 20);
        this.consent = Object.assign({}, opt.consent || {});
        this.zMax = clamp01(opt.max === undefined ? 1 : opt.max);
        this.uMax = this.zMax;
        this.srcMax = {};
        this.beatMs = opt.beatMs || 5000;
        this.now = opt.now || function () { return Date.now(); };
        this.T = opt.timers || { setInterval: setInterval.bind(null), clearInterval: clearInterval.bind(null) };
        this.client = null; this.hard = ''; this.soft = ''; this.hidden = false; this.beatAt = 0; this.hooks = []; this.sent = new Map(); this.lastPos = new Map();
        this.watch = null;
    }
    Driver.prototype = Object.create(Emitter.prototype);
    Driver.prototype.use = function (client) {
        var self = this;
        if (this.client && this.client !== client) { this.stopAll('stopp'); this.client.close(); }
        this.client = client; this.sent.clear(); this.lastPos.clear();
        if (client) client.on('close', function () { if (self.client === client) self.halt('getrennt'); });
        this.emit('change');
        return client;
    };
    /** Höchststärke 0–1: Seite (uMax) ≤ Zentrale (zMax) ≤ 1; je Quelle optional weitere Grenze (z. B. Fernsteuerung) */
    Driver.prototype.cap = function (src) {
        var c = Math.min(this.zMax, this.uMax);
        if (src && this.srcMax[src] !== undefined) c = Math.min(c, this.srcMax[src]);
        return clamp01(c);
    };
    Driver.prototype.setZentraleMax = function (v) { this.zMax = clamp01(v); if (this.uMax > this.zMax) this.uMax = this.zMax; this.emit('change'); };
    Driver.prototype.setLocalMax = function (v) { this.uMax = Math.min(clamp01(v), this.zMax); this.emit('change'); return this.uMax; };
    Driver.prototype.setSourceMax = function (src, v) { if (v === null || v === undefined) delete this.srcMax[src]; else this.srcMax[src] = clamp01(v); this.emit('change'); };
    Driver.prototype.beatFresh = function () { return this.beatAt > 0 && this.now() - this.beatAt <= this.beatMs; };
    /** Grund, warum Quelle src gerade nicht steuern darf ('' = darf) */
    Driver.prototype.reason = function (src) {
        if (this.hard) return HARD[this.hard] || HARD.tor;
        if (!this.client || !this.client.connected()) return 'Nicht verbunden.';
        if (!this.beatFresh()) return SOFT.herzschlag;
        if (this.hidden) return SOFT.versteckt;
        if (!src || !this.consent[src]) return 'Für diese Funktion fehlt die Einwilligung.';
        if (!this.client.virtual && !this.consent.toys) return 'Für echte Geräte fehlt die Einwilligung „Spielzeug“.';
        if (this.cap(src) <= 0) return 'Höchststärke ist 0 %.';
        return '';
    };
    Driver.prototype.onHalt = function (fn) { this.hooks.push(fn); return this; };
    /** ALLES STOPPEN – geht immer. Beendet zuerst alle Abspieler, dann StopAllDevices (falls verbunden). */
    Driver.prototype.stopAll = function (why) {
        this.hooks.forEach(function (fn) { try { fn(why || 'stopp'); } catch (e) { /* weiter stoppen */ } });
        this.sent.clear();
        this.emit('stop', why || 'stopp');
        var c = this.client;
        if (c && c.connected()) return c.stopAll().then(function () { return true; }, function () { return false; });
        return Promise.resolve(false);
    };
    /** anhalten mit Grund: panik/tor sperren dauerhaft (bis neu geladen), die anderen nur bis der Grund weg ist */
    Driver.prototype.halt = function (why) {
        if (HARD[why]) this.hard = this.hard || why; else this.soft = why;
        var p = this.stopAll(why);
        this.emit('change');
        return p;
    };
    /** Herzschlag-Antwort der Webseite: { ok, why, max (0–100), consent {bereich: 0|1} } */
    Driver.prototype.beat = function (r) {
        if (!r || !r.ok) { this.beatAt = 0; return this.halt(r && r.why === 'panik' ? 'panik' : 'tor'); }
        this.beatAt = this.now();
        if (r.max !== undefined) this.setZentraleMax((r.max | 0) / 100);
        if (r.consent && typeof r.consent === 'object') { var c = {}; Object.keys(r.consent).forEach(function (k) { c[k] = !!r.consent[k]; }); this.consent = c; }
        if (this.soft === 'herzschlag') this.soft = '';
        this.emit('change');
        return Promise.resolve(true);
    };
    /** Totmann-Prüfung (Takt von außen oder start()) */
    Driver.prototype.tick = function () {
        if (this.beatAt > 0 && !this.beatFresh() && this.soft !== 'herzschlag') { this.beatAt = 0; this.halt('herzschlag'); }
        else if (this.beatAt === 0 && this.client && this.client.connected() && this.sent.size) this.halt('herzschlag');
    };
    Driver.prototype.start = function (ms) { var self = this; if (!this.watch) this.watch = this.T.setInterval(function () { self.tick(); }, ms || 500); return this; };
    Driver.prototype.end = function () { if (this.watch) { this.T.clearInterval(this.watch); this.watch = null; } };
    /** Seite einbinden: versteckter Tab / Seite verlassen → stoppen (EventTargets, in Tests Attrappen) */
    Driver.prototype.bindPage = function (win, doc) {
        var self = this;
        if (doc) doc.addEventListener('visibilitychange', function () {
            if (doc.visibilityState === 'hidden') { self.hidden = true; self.halt('versteckt'); }
            else { self.hidden = false; if (self.soft === 'versteckt') self.soft = ''; self.emit('change'); }
        });
        if (win) {
            win.addEventListener('pagehide', function () { self.halt('seite'); });
            win.addEventListener('beforeunload', function () { self.halt('seite'); });
        }
        return this;
    };
    function devicesOf(c, sel) { return c.list().filter(function (d) { return sel === 'all' || sel === undefined || d.index === (sel | 0); }); }
    /** auf die Stufen des Geräts runden – nie über die Höchststärke (Runden nach oben würde sie bei groben Stufen überschreiten, z. B. 1 Stufe: 0,5 → 1) */
    function q(v, steps, cap) {
        var x = Math.round(clamp01(v) * steps) / steps, c = cap === undefined ? 1 : clamp01(cap);
        return x > c ? Math.floor(c * steps + 1e-9) / steps : x;
    }
    /**
     * Ein Befehl (auch für spätere Empfänger wie die Fernsteuerung). cmd:
     *   { src, device: 'all'|Index, type: 'level'|'scalar'|'rotate'|'linear'|'stop', value 0–1, actuator (Index, nur scalar), clockwise, position 0–1, duration ms }
     * 'stop' geht immer. Alle anderen nur mit Einwilligung, frischem Herzschlag, sichtbarem Tab, ohne Sperre; Stärke gekappt.
     */
    Driver.prototype.command = function (cmd) {
        cmd = cmd || {};
        var c = this.client, self = this, src = str(cmd.src, 20);
        if (cmd.type === 'stop') {
            if (cmd.device === 'all' || cmd.device === undefined) return this.stopAll('stopp').then(function () { return { ok: true }; });
            if (!c || !c.connected()) return Promise.resolve({ ok: false, why: 'Nicht verbunden.' });
            return c.stopDevice(cmd.device | 0).then(function () { return { ok: true }; }, function (e) { return { ok: false, why: e.message }; });
        }
        var why = this.reason(src);
        if (why) return Promise.resolve({ ok: false, why: why });
        var cap = this.cap(src), jobs = [], v = Math.min(clamp01(cmd.value), cap);
        devicesOf(c, cmd.device).forEach(function (d) {
            var k;
            if ((cmd.type === 'level' || cmd.type === 'scalar') && d.scalars.length) {
                var sc = d.scalars.filter(function (s) { return cmd.type === 'level' || cmd.actuator === undefined || s.index === (cmd.actuator | 0); })
                    .map(function (s) { return { Index: s.index, Scalar: q(v, s.steps, cap), ActuatorType: s.type }; });
                k = d.index + ':s:' + (cmd.type === 'level' ? '*' : cmd.actuator);
                var key = JSON.stringify(sc);
                if (sc.length && self.sent.get(k) !== key) { self.sent.set(k, key); jobs.push(c.scalar(d.index, sc)); }
            }
            if ((cmd.type === 'level' || cmd.type === 'rotate') && d.rotate.length) {
                var cw = cmd.clockwise === undefined ? true : !!cmd.clockwise;
                var ro = d.rotate.map(function (r) { return { Index: r.index, Speed: q(v, r.steps, cap), Clockwise: cw }; });
                k = d.index + ':r'; var rk = JSON.stringify(ro);
                if (self.sent.get(k) !== rk) { self.sent.set(k, rk); jobs.push(c.rotate(d.index, ro)); }
            }
            if (cmd.type === 'linear' && d.linear.length) {
                // unbekannte Startposition (erster Hub nach dem Verbinden): vom ungünstigsten Ende aus rechnen, damit auch der erste Hub gebremst ist
                var pos = clamp01(cmd.position), from = self.lastPos.has(d.index) ? self.lastPos.get(d.index) : (pos >= 0.5 ? 0 : 1);
                // Höchststärke begrenzt die Geschwindigkeit: ein voller Hub dauert mindestens MIN_FULL_STROKE_MS / Höchststärke
                var dur = Math.max(int(cmd.duration, 0, 60000, 500), Math.ceil(MIN_FULL_STROKE_MS * Math.abs(pos - from) / cap));
                self.lastPos.set(d.index, pos); self.sent.set(d.index + ':l', 1);
                jobs.push(c.linear(d.index, d.linear.map(function (l) { return { Index: l.index, Duration: dur, Position: Math.round(pos * 100) / 100 }; })));
            }
        });
        return Promise.all(jobs).then(function () { return { ok: true, sent: jobs.length, value: v }; }, function (e) { return { ok: false, why: e.message || 'Fehler beim Senden.' }; });
    };
    Driver.prototype.level = function (src, v, device) { return this.command({ src: src, device: device === undefined ? 'all' : device, type: 'level', value: v }); };

    // ------------------------------------------------------------------ Muster
    var BUILTIN = {
        welle: ['🌊 Welle', function (t) { return 0.5 - 0.5 * Math.cos(2 * Math.PI * t / 4); }],
        puls: ['💥 Puls', function (t) { return (t % 1.5) < 0.5 ? 1 : 0.12; }],
        herz: ['💓 Herzschlag', function (t) { var p = t % 1.1; return p < 0.12 || (p > 0.25 && p < 0.37) ? 1 : 0.1; }],
        treppe: ['📶 Treppe', function (t) { return 0.2 + 0.2 * Math.floor((t % 10) / 2); }],
        atem: ['🫁 Atem', function (t) { var p = t % 8; return p < 4 ? 0.15 + 0.7 * (p / 4) : p < 5 ? 0.85 : 0.85 - 0.7 * ((p - 5) / 3); }],
        saege: ['🪚 Sägezahn', function (t) { return 0.1 + 0.9 * ((t % 3) / 3); }],
        necken: ['😈 Necken', function (t) { var p = t % 25; return p < 20 ? 0.1 + 0.85 * Math.pow(p / 20, 2) : 0; }],
        kante: ['🎯 Kantenritt', function (t) { var p = t % 30; return p < 24 ? 0.3 + 0.65 * (p / 24) : 0.08; }],
        achterbahn: ['🎢 Achterbahn', function (t) { return clamp01(0.55 + 0.3 * Math.sin(t * 1.3) + 0.25 * Math.sin(t * 0.37 + 1)); }],
        zufall: ['🎲 Zufall', function (t, s) { var k = Math.floor(t / 1.5); if (s.k !== k) { s.k = k; s.v = 0.2 + (s.rnd || Math.random)() * 0.8; } return s.v; }],
    };
    var SHAPES = ['lin', 'step', 'ease'], MIX = ['mul', 'max', 'avg', 'alt'];
    function builtinList() { return Object.keys(BUILTIN).map(function (k) { return { id: k, name: BUILTIN[k][0] }; }); }

    /** Muster-Code prüfen: „t;loop|once;t,v[,form];…“ (Zeitleiste) oder „m;mul|max|avg|alt;a;b[;sek]“ (Mixer). Wirft Error mit deutschem Grund. */
    function parseCode(code) {
        var s = str(code, 4000).replace(/\s+/g, ''), p = s.split(';');
        if (p[0] === 't') {
            if (p[1] !== 'loop' && p[1] !== 'once') throw new Error('Zeitleiste: „loop“ oder „once“ fehlt.');
            var pts = [], last = -1;
            p.slice(2).filter(Boolean).forEach(function (x) {
                var f = x.split(','), t = Number(f[0]), v = Number(f[1]), sh = f[2] || 'lin';
                if (!isFinite(t) || !isFinite(v) || t < 0 || t > 600 || v < 0 || v > 100) throw new Error('Zeitleiste: ungültiger Punkt „' + x.slice(0, 20) + '“.');
                if (SHAPES.indexOf(sh) < 0) throw new Error('Zeitleiste: unbekannte Form „' + sh.slice(0, 10) + '“.');
                if (t <= last) throw new Error('Zeitleiste: Zeiten müssen steigen.');
                last = t; pts.push({ t: Math.round(t * 10) / 10, v: Math.round(v), s: sh });
            });
            if (pts.length < 2 || pts.length > 60) throw new Error('Zeitleiste: 2 bis 60 Punkte.');
            if (pts[pts.length - 1].t < 0.5) throw new Error('Zeitleiste: zu kurz.');
            return { kind: 't', loop: p[1] === 'loop', points: pts };
        }
        if (p[0] === 'm') {
            if (MIX.indexOf(p[1]) < 0) throw new Error('Mixer: Art mul, max, avg oder alt.');
            var ok = function (id) { return /^[a-z]{2,12}$/.test(id) && BUILTIN[id] || /^p[0-9a-f]{8}$/.test(id); };
            if (!ok(p[2] || '') || !ok(p[3] || '')) throw new Error('Mixer: unbekanntes Muster.');
            return { kind: 'm', mode: p[1], a: p[2], b: p[3], alt: int(p[4], 1, 60, 5) };
        }
        throw new Error('Unbekannter Muster-Code.');
    }
    function toCode(m) {
        if (m.kind === 't') return 't;' + (m.loop ? 'loop' : 'once') + ';' + m.points.map(function (x) { return x.t + ',' + x.v + (x.s && x.s !== 'lin' ? ',' + x.s : ''); }).join(';');
        return 'm;' + m.mode + ';' + m.a + ';' + m.b + ';' + m.alt;
    }
    function timelineAt(m, t) {
        var p = m.points, dur = p[p.length - 1].t, x = t;
        if (m.loop) x = ((t % dur) + dur) % dur; else if (t >= dur) return p[p.length - 1].v / 100;
        for (var k = 0; k < p.length - 1; k++) {
            var a = p[k], b = p[k + 1];
            if (x < a.t || x > b.t) continue;
            var f = (x - a.t) / (b.t - a.t), g = a.s === 'step' ? 0 : a.s === 'ease' ? 0.5 - 0.5 * Math.cos(Math.PI * f) : f;
            return (a.v + (b.v - a.v) * g) / 100;
        }
        return p[0].v / 100;
    }
    /** Funktion (t Sekunden, Zustand) → 0–1. resolve(id) liefert eigene Muster (Tresor) als Code; Mixer höchstens eine Ebene tief. */
    function patternFn(id, resolve, depth) {
        depth = depth || 0;
        if (BUILTIN[id]) return BUILTIN[id][1];
        var code = /^p[0-9a-f]{8}$/.test(id) && resolve ? resolve(id) : id;
        if (!code) throw new Error('Muster nicht gefunden.');
        var m = parseCode(code);
        if (m.kind === 't') return function (t) { return timelineAt(m, t); };
        if (depth > 0) throw new Error('Mixer darf keinen Mixer enthalten.');
        var A = patternFn(m.a, resolve, 1), B = patternFn(m.b, resolve, 1);
        return function (t, s) {
            s.a = s.a || {}; s.b = s.b || {};
            var a = clamp01(A(t, s.a)), b = clamp01(B(t, s.b));
            if (m.mode === 'mul') return a * b;
            if (m.mode === 'max') return Math.max(a, b);
            if (m.mode === 'avg') return (a + b) / 2;
            return Math.floor(t / m.alt) % 2 ? b : a;
        };
    }
    /** Dauer einer Zeitleiste (s) oder 0 (endlos) */
    function patternLength(code) { try { var m = parseCode(code); return m.kind === 't' && !m.loop ? m.points[m.points.length - 1].t : 0; } catch (e) { return 0; } }

    // ------------------------------------------------------------------ Abspieler (Muster → Stärke)
    /** opt: { timers, now, hz } */
    function Player(driver, opt) {
        Emitter.call(this);
        opt = opt || {};
        this.d = driver; this.T = opt.timers || { setInterval: setInterval.bind(null), clearInterval: clearInterval.bind(null) };
        this.now = opt.now || function () { return Date.now(); }; this.ms = Math.round(1000 / (opt.hz || 10));
        this.job = null; this.timer = null;
        var self = this; driver.onHalt(function () { self.stop(true); });
    }
    Player.prototype = Object.create(Emitter.prototype);
    /** fn(t, zustand) → 0–1; o: { src, speed (0.25–4), strength (0–1), seconds (0 = endlos), device, name } */
    Player.prototype.play = function (fn, o) {
        this.stop(false);
        o = o || {};
        var self = this, job = { fn: fn, src: o.src, speed: Math.max(0.25, Math.min(4, Number(o.speed) || 1)), strength: clamp01(o.strength === undefined ? 1 : o.strength),
            seconds: Math.max(0, Number(o.seconds) || 0), device: o.device, start: this.now(), st: {}, name: str(o.name, 60), last: -1 };
        this.job = job;
        this.timer = this.T.setInterval(function () { self.step(); }, this.ms);
        this.emit('play', job.name);
        return this.step();
    };
    Player.prototype.step = function () {
        var j = this.job, self = this;
        if (!j) return Promise.resolve({ ok: false });
        var t = (this.now() - j.start) / 1000;
        if (j.seconds && t >= j.seconds) { this.stop(false); return this.d.level(j.src, 0, j.device); }
        var v = clamp01(j.fn(t * j.speed, j.st)) * j.strength;
        j.last = v; this.emit('level', v, t);
        return this.d.level(j.src, v, j.device).then(function (r) { if (!r.ok && self.job === j) { self.stop(true); self.emit('blocked', r.why); } return r; });
    };
    /** silent = vom Treiber angehalten (Stopp schickt der Treiber selbst) */
    Player.prototype.stop = function (silent) {
        var j = this.job;
        if (this.timer) { this.T.clearInterval(this.timer); this.timer = null; }
        this.job = null;
        if (j) { this.emit('stop', j.name); if (!silent && this.d.client && this.d.client.connected()) this.d.level(j.src, 0, j.device); }
    };
    Player.prototype.playing = function () { return !!this.job; };

    // ------------------------------------------------------------------ Funscript (lokale Datei, nie hochgeladen)
    function parseFunscript(text) {
        var j;
        try { j = typeof text === 'string' ? JSON.parse(text) : text; } catch (e) { throw new Error('Keine gültige .funscript-Datei.'); }
        var acts = arr(j && j.actions).map(function (a) { return { at: Math.round(Number(a && a.at)), pos: Math.max(0, Math.min(100, Number(a && a.pos))) }; })
            .filter(function (a) { return isFinite(a.at) && a.at >= 0 && isFinite(a.pos); }).sort(function (a, b) { return a.at - b.at; });
        if (acts.length < 2) throw new Error('Das Funscript enthält keine Bewegungen.');
        if (acts.length > 200000) throw new Error('Das Funscript ist zu groß.');
        if (j && j.inverted === true) acts.forEach(function (a) { a.pos = 100 - a.pos; });
        return { actions: acts, dur: acts[acts.length - 1].at };
    }
    /** spielt Hübe (LinearCmd) und auf Wunsch Vibration aus der Hub-Geschwindigkeit */
    function FunPlayer(driver, opt) {
        Emitter.call(this);
        opt = opt || {};
        this.d = driver; this.T = opt.timers || { setInterval: setInterval.bind(null), clearInterval: clearInterval.bind(null) };
        this.now = opt.now || function () { return Date.now(); };
        this.fs = null; this.timer = null; this.k = 0; this.start = 0; this.o = {};
        var self = this; driver.onHalt(function () { self.stop(true); });
    }
    FunPlayer.prototype = Object.create(Emitter.prototype);
    /** o: { src, speed (0.5–2), offset ms, loop, vibe } */
    FunPlayer.prototype.play = function (fs, o) {
        this.stop(false);
        var self = this;
        this.fs = fs; this.o = Object.assign({ src: 'extras', speed: 1, offset: 0, loop: false, vibe: false }, o || {});
        this.o.speed = Math.max(0.5, Math.min(2, Number(this.o.speed) || 1)); this.o.offset = int(this.o.offset, -5000, 5000, 0);
        this.k = 0; this.start = this.now();
        this.timer = this.T.setInterval(function () { self.step(); }, 40);
        this.emit('play');
        return this.step();
    };
    FunPlayer.prototype.pos = function () { return (this.now() - this.start) * this.o.speed + this.o.offset; };
    FunPlayer.prototype.step = function () {
        var f = this.fs, self = this;
        if (!f) return Promise.resolve();
        var t = this.pos(), a = f.actions, jobs = [];
        if (t > f.dur) {
            if (this.o.loop) { this.k = 0; this.start = this.now(); t = this.pos(); }
            else { this.stop(false); return Promise.resolve(); }
        }
        // nächste Wegmarke, die noch nicht angefahren wurde: Hub dorthin mit der Restzeit
        while (this.k < a.length && a[this.k].at <= t) this.k++;
        if (this.k > 0 && this.k < a.length && this.sentK !== this.k) {
            this.sentK = this.k;
            var prev = a[this.k - 1], nx = a[this.k], dur = Math.max(20, Math.round((nx.at - t) / this.o.speed));
            jobs.push(this.d.command({ src: this.o.src, device: 'all', type: 'linear', position: nx.pos / 100, duration: dur }));
            if (this.o.vibe) {
                var speed = Math.abs(nx.pos - prev.pos) / Math.max(1, nx.at - prev.at) * this.o.speed;   // Hub-Anteil je ms
                jobs.push(this.d.command({ src: this.o.src, device: 'all', type: 'scalar', value: Math.min(1, speed / 0.4) }));
            }
            this.emit('progress', t / f.dur);
        }
        return Promise.all(jobs).then(function (rs) {
            var bad = rs.filter(function (r) { return r && !r.ok; })[0];
            if (bad && self.fs === f) { self.stop(true); self.emit('blocked', bad.why); }
        });
    };
    FunPlayer.prototype.stop = function (silent) {
        if (this.timer) { this.T.clearInterval(this.timer); this.timer = null; }
        var had = !!this.fs; this.fs = null; this.sentK = -1;
        if (had) { this.emit('stop'); if (!silent && this.o.vibe && this.d.client && this.d.client.connected()) this.d.command({ src: this.o.src, device: 'all', type: 'scalar', value: 0 }); }
    };

    // ------------------------------------------------------------------ Aufnahme → Zeitleiste
    function Recorder(opt) { opt = opt || {}; this.now = opt.now || function () { return Date.now(); }; this.samples = []; this.t0 = 0; this.on = false; }
    Recorder.prototype.begin = function () { this.samples = []; this.t0 = this.now(); this.on = true; };
    Recorder.prototype.add = function (v) {
        if (!this.on) return;
        var t = (this.now() - this.t0) / 1000;
        if (t > 600) { this.on = false; return; }
        this.samples.push({ t: Math.round(t * 10) / 10, v: Math.round(clamp01(v) * 100) });
    };
    Recorder.prototype.end = function () { this.on = false; return this.toCode(); };
    /** Abtastwerte → höchstens 60 Punkte (nur Wechsel, bei zu vielen gleichmäßig ausgedünnt), immer mit Anfang und Ende */
    Recorder.prototype.toCode = function (loop) {
        var s = this.samples, pts = [];
        s.forEach(function (x, i) {
            var last = pts[pts.length - 1];
            if (last && x.t <= last.t) { last.v = x.v; return; }
            if (!last || Math.abs(x.v - last.v) >= 3 || i === s.length - 1) pts.push({ t: x.t, v: x.v, s: 'lin' });
        });
        if (pts.length && pts[0].t > 0) pts.unshift({ t: 0, v: pts[0].v, s: 'lin' });
        if (pts.length > 60) { var o = [], step = (pts.length - 1) / 59; for (var i = 0; i < 60; i++) o.push(pts[Math.round(i * step)]); pts = o.filter(function (p, k) { return k === 0 || p.t > o[k - 1].t; }); }
        if (pts.length < 2 || pts[pts.length - 1].t < 0.5) throw new Error('Aufnahme zu kurz.');
        return toCode({ kind: 't', loop: !!loop, points: pts });
    };

    // ------------------------------------------------------------------ Packs (Datei, lokal) – nur Muster-Codes, geprüft
    var PACK_KIND = 'ghostnode-g18-toypack';
    function packMake(name, items) {
        return { kind: PACK_KIND, v: 1, name: str(name, 60), patterns: arr(items).slice(0, 100).map(function (x) { return { name: str(x.name, 40), code: str(x.code, 2000) }; }) };
    }
    /** gibt { name, patterns: [{name, code}], skipped } zurück; wirft bei falschem Format */
    function packRead(text) {
        var j;
        try { j = typeof text === 'string' ? JSON.parse(text) : text; } catch (e) { throw new Error('Keine gültige Pack-Datei.'); }
        if (!j || j.kind !== PACK_KIND || j.v !== 1 || !Array.isArray(j.patterns)) throw new Error('Keine gültige Pack-Datei.');
        if (j.patterns.length > 100) throw new Error('Höchstens 100 Muster je Pack.');
        var out = [], skipped = 0;
        j.patterns.forEach(function (p) {
            var name = str(p && p.name, 40).replace(/[\u0000-\u001f<>]/g, '').trim();
            try { var m = parseCode(p && p.code); if (m.kind === 'm' && (/^p/.test(m.a) || /^p/.test(m.b))) throw new Error('fremder Bezug'); if (!name) throw new Error('Name'); out.push({ name: name, code: toCode(m) }); }
            catch (e) { skipped++; }
        });
        return { name: str(j.name, 60).replace(/[\u0000-\u001f<>]/g, ''), patterns: out, skipped: skipped };
    }

    // ------------------------------------------------------------------ Spiele (Spielereien)
    /** Würfel: Stärke und Dauer je Runde zufällig; Roulette: ein zufälliges Gerät; rnd für Tests ersetzbar */
    function dice(rnd) { rnd = rnd || Math.random; return { value: Math.round((0.2 + rnd() * 0.8) * 100) / 100, seconds: 3 + Math.floor(rnd() * 13) }; }
    function roulette(devs, rnd) { rnd = rnd || Math.random; return devs.length ? devs[Math.floor(rnd() * devs.length) % devs.length] : null; }
    /** Edging-Spiel: Stärke steigt; „Halt!“ vor der (verdeckten) Grenze gibt Punkte, darüber kostet die Runde */
    function Edge(rnd) { this.rnd = rnd || Math.random; this.score = 0; this.round = 0; this.limit = 0; this.v = 0; this.over = false; }
    Edge.prototype.next = function () { this.round++; this.v = 0; this.over = false; this.limit = Math.round((0.55 + this.rnd() * 0.4) * 100) / 100; return this.round; };
    Edge.prototype.rise = function (dv) { if (this.over) return this.v; this.v = Math.min(1, this.v + dv); if (this.v > this.limit) this.over = true; return this.v; };
    Edge.prototype.hold = function () { var pts = this.over ? 0 : Math.round(this.v / this.limit * 100); this.score += pts; return { points: pts, over: this.over, limit: this.limit }; };

    return {
        HOSTS: HOSTS, VERSION: VERSION, bridgeUrl: bridgeUrl, Client: Client, VirtualClient: VirtualClient, Driver: Driver, parseDevice: parseDevice,
        BUILTIN: BUILTIN, builtinList: builtinList, parseCode: parseCode, toCode: toCode, timelineAt: timelineAt, patternFn: patternFn, patternLength: patternLength,
        Player: Player, parseFunscript: parseFunscript, FunPlayer: FunPlayer, Recorder: Recorder, packMake: packMake, packRead: packRead, PACK_KIND: PACK_KIND,
        dice: dice, roulette: roulette, Edge: Edge, clamp01: clamp01,
    };
}));
