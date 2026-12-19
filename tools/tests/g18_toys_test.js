// SPDX-License-Identifier: AGPL-3.0-only
// Tests: Ghost18 E4 – Geräte-Treiber im Browser (assets/js/g18-toys-core.js) gegen eine Attrappe der Intiface-Brücke
// (eigener kleiner WebSocket-Server nur mit Node-Bordmitteln, RFC 6455, nur Textrahmen). Keine echten Geräte, kein echtes Intiface.
//   node tools/tests/g18_toys_test.js
'use strict';
const assert = require('assert');
const http = require('http');
const nc = require('crypto');
const path = require('path');
const G = require(path.join(__dirname, '..', '..', 'assets', 'js', 'g18-toys-core.js'));

if (typeof WebSocket === 'undefined') { console.log('--   Node ohne WebSocket-Client (ab Node 22) – übersprungen'); process.exit(0); }

// ---------------------------------------------------------------- Attrappe: Intiface (Buttplug v3)
function fakeIntiface(opt) {
    opt = opt || {};
    const srv = http.createServer();
    const got = [];   // alle empfangenen Nachrichten (Typ + Inhalt)
    const socks = new Set();
    const devices = opt.devices || [
        { DeviceIndex: 0, DeviceName: 'Vib', DeviceMessages: { ScalarCmd: [{ ActuatorType: 'Vibrate', StepCount: 20 }, { ActuatorType: 'Vibrate', StepCount: 10 }], StopDeviceCmd: {}, SensorReadCmd: [{ SensorType: 'Battery', SensorRange: [[0, 100]] }] } },
        { DeviceIndex: 3, DeviceName: 'Hub', DeviceMessages: { LinearCmd: [{ StepCount: 100 }], StopDeviceCmd: {} } },
        { DeviceIndex: 5, DeviceName: 'Dreh', DeviceMessages: { RotateCmd: [{ StepCount: 20 }], StopDeviceCmd: {} } },
    ];
    const send = (s, obj) => {
        const p = Buffer.from(JSON.stringify(obj));
        let h;
        if (p.length < 126) h = Buffer.from([0x81, p.length]);
        else if (p.length < 65536) { h = Buffer.alloc(4); h[0] = 0x81; h[1] = 126; h.writeUInt16BE(p.length, 2); }
        else { h = Buffer.alloc(10); h[0] = 0x81; h[1] = 127; h.writeBigUInt64BE(BigInt(p.length), 2); }
        s.write(Buffer.concat([h, p]));
    };
    srv.on('upgrade', (req, s) => {
        const acc = nc.createHash('sha1').update(req.headers['sec-websocket-key'] + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
        s.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ' + acc + '\r\n\r\n');
        socks.add(s); s.on('close', () => socks.delete(s)); s.on('error', () => {});
        let buf = Buffer.alloc(0);
        s.on('data', d => {
            buf = Buffer.concat([buf, d]);
            for (;;) {
                if (buf.length < 2) return;
                const op = buf[0] & 0x0f; let len = buf[1] & 0x7f, o = 2;
                if (len === 126) { if (buf.length < 4) return; len = buf.readUInt16BE(2); o = 4; } else if (len === 127) { if (buf.length < 10) return; len = Number(buf.readBigUInt64BE(2)); o = 10; }
                if (buf.length < o + 4 + len) return;
                const mask = buf.subarray(o, o + 4), pl = Buffer.from(buf.subarray(o + 4, o + 4 + len));
                for (let i = 0; i < pl.length; i++) pl[i] ^= mask[i % 4];
                buf = buf.subarray(o + 4 + len);
                if (op === 8) { s.end(); return; }
                if (op !== 1) continue;
                for (const m of JSON.parse(pl.toString('utf8'))) {
                    const type = Object.keys(m)[0], b = m[type], id = b.Id;
                    got.push({ type, b });
                    if (opt.silent && type !== 'RequestServerInfo') continue;
                    if (type === 'RequestServerInfo') send(s, [{ ServerInfo: { Id: id, ServerName: 'Attrappe', MessageVersion: opt.version || 3, MaxPingTime: opt.ping || 0 } }]);
                    else if (type === 'RequestDeviceList') send(s, [{ DeviceList: { Id: id, Devices: devices } }]);
                    else if (type === 'SensorReadCmd') send(s, [{ SensorReading: { Id: id, DeviceIndex: b.DeviceIndex, SensorIndex: b.SensorIndex, SensorType: b.SensorType, Data: [42] } }]);
                    else if (type === 'StartScanning') { send(s, [{ Ok: { Id: id } }]); setTimeout(() => send(s, [{ DeviceAdded: { Id: 0, DeviceIndex: 9, DeviceName: 'Neu', DeviceMessages: { ScalarCmd: [{ ActuatorType: 'Oscillate', StepCount: 10 }] } } }]), 10); }
                    else send(s, [{ Ok: { Id: id } }]);
                }
            }
        });
    });
    return new Promise(res => srv.listen(0, '127.0.0.1', () => res({
        url: 'ws://127.0.0.1:' + srv.address().port, got, port: srv.address().port,
        of: t => got.filter(x => x.type === t), clear: () => { got.length = 0; },
        push: obj => socks.forEach(s => send(s, obj)),
        drop: () => socks.forEach(s => s.destroy()),
        close: () => new Promise(r => { socks.forEach(s => s.destroy()); srv.close(() => r()); }),
    })));
}

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + ' – ' + (e && e.message)); } }
const wait = ms => new Promise(r => setTimeout(r, ms));
const until = async (f, ms = 1000) => { const end = Date.now() + ms; while (Date.now() < end) { if (f()) return true; await wait(5); } return f(); };
const ALL = { toys: true, spiel: true, labor: true, extras: true, editor: true, kreativ: true };
function mk(opt) {
    let now = 1000000;
    const clock = { now: () => now, add: ms => { now += ms; } };
    const d = new G.Driver(Object.assign({ section: 'spiel', consent: ALL, max: 1, beatMs: 5000, now: clock.now }, opt || {}));
    return { d, clock };
}
class FakeTarget { constructor() { this.h = {}; this.visibilityState = 'visible'; } addEventListener(e, f) { (this.h[e] = this.h[e] || []).push(f); } fire(e) { (this.h[e] || []).forEach(f => f({})); } }

(async () => {
    const S = await fakeIntiface();

    await t('Adresse: nur Loopback, nur Ports 1024–65535', async () => {
        assert.strictEqual(G.bridgeUrl('127.0.0.1', 12345), 'ws://127.0.0.1:12345');
        assert.strictEqual(G.bridgeUrl('localhost', '12346'), 'ws://localhost:12346');
        for (const [h, p] of [['192.168.1.5', 12345], ['example.com', 12345], ['127.0.0.1', 80], ['127.0.0.1', 70000], ['localhost', '1234x'], ['127.0.0.1.evil', 12345]])
            assert.throws(() => G.bridgeUrl(h, p));
    });

    let c, d, clock;
    await t('Handshake: RequestServerInfo (v3, eigener Name) → RequestDeviceList, Geräte gelesen', async () => {
        ({ d, clock } = mk());
        c = new G.Client({ WebSocket, name: 'GhostNode Web' });
        d.use(c);
        const si = await c.connect(S.url);
        assert.strictEqual(si.name, 'Attrappe');
        const rsi = S.of('RequestServerInfo')[0].b;
        assert.strictEqual(rsi.MessageVersion, 3); assert.strictEqual(rsi.ClientName, 'GhostNode Web');
        assert.strictEqual(S.of('RequestDeviceList').length, 1);
        const order = S.got.map(x => x.type);
        assert.ok(order.indexOf('StopAllDevices') > order.indexOf('RequestServerInfo') && order.indexOf('StopAllDevices') < order.indexOf('RequestDeviceList'), 'nach dem Handshake zuerst StopAllDevices');
        const L = c.list();
        assert.deepStrictEqual(L.map(x => x.index), [0, 3, 5]);
        assert.strictEqual(L[0].scalars.length, 2); assert.strictEqual(L[0].scalars[1].steps, 10);
        assert.strictEqual(L[1].linear.length, 1); assert.strictEqual(L[2].rotate.length, 1);
        assert.ok(c.connected());
    });

    await t('Scannen: StartScanning, DeviceAdded kommt in die Liste, StopScanning', async () => {
        await c.scan(true);
        assert.ok(await until(() => c.devices.has(9)));
        assert.strictEqual(c.devices.get(9).scalars[0].type, 'Oscillate');
        await c.scan(false);
        assert.strictEqual(S.of('StartScanning').length, 1); assert.strictEqual(S.of('StopScanning').length, 1);
        S.push([{ DeviceRemoved: { Id: 0, DeviceIndex: 9 } }]);
        assert.ok(await until(() => !c.devices.has(9)));
    });

    await t('Akku: SensorReadCmd (Battery) → Prozent', async () => {
        assert.strictEqual(await c.battery(0), 42);
        assert.strictEqual(S.of('SensorReadCmd')[0].b.SensorType, 'Battery');
        assert.strictEqual(await c.battery(5), null);
    });

    await t('ohne Herzschlag der Webseite: kein Befehl geht raus', async () => {
        S.clear();
        const r = await d.level('spiel', 0.8);
        assert.strictEqual(r.ok, false); assert.match(r.why, /Webseite/);
        assert.strictEqual(S.of('ScalarCmd').length, 0);
    });

    await t('Befehle: ScalarCmd (alle Motoren, Stufen), RotateCmd, LinearCmd', async () => {
        await d.beat({ ok: true, max: 100, consent: ALL });
        S.clear();
        const r = await d.level('spiel', 0.5);
        assert.ok(r.ok, r.why);
        const sc = S.of('ScalarCmd').find(x => x.b.DeviceIndex === 0).b;
        assert.deepStrictEqual(sc.Scalars, [{ Index: 0, Scalar: 0.5, ActuatorType: 'Vibrate' }, { Index: 1, Scalar: 0.5, ActuatorType: 'Vibrate' }]);
        const ro = S.of('RotateCmd')[0].b;
        assert.strictEqual(ro.DeviceIndex, 5); assert.strictEqual(ro.Rotations[0].Speed, 0.5); assert.strictEqual(ro.Rotations[0].Clockwise, true);
        assert.strictEqual(S.of('LinearCmd').length, 0, 'Stärke-Befehle bewegen keine Hub-Geräte');
        await d.command({ src: 'spiel', device: 3, type: 'linear', position: 0.9, duration: 400 });
        const li = S.of('LinearCmd')[0].b;
        assert.strictEqual(li.DeviceIndex, 3); assert.strictEqual(li.Vectors[0].Position, 0.9); assert.strictEqual(li.Vectors[0].Duration, 400);
        S.clear();
        await d.level('spiel', 0.5);
        assert.strictEqual(S.of('ScalarCmd').length, 0, 'gleicher Wert wird nicht doppelt gesendet');
        await d.command({ src: 'spiel', device: 0, type: 'scalar', actuator: 1, value: 0.33 });
        assert.deepStrictEqual(S.of('ScalarCmd')[0].b.Scalars, [{ Index: 1, Scalar: 0.3, ActuatorType: 'Vibrate' }], 'einzelner Motor, auf 10 Stufen gerundet');
    });

    await t('Höchststärke: Zentrale kappt, die Seite kann nur senken, Quelle kann weiter senken', async () => {
        await d.beat({ ok: true, max: 40, consent: ALL });
        S.clear();
        let r = await d.level('spiel', 1);
        assert.strictEqual(r.value, 0.4);
        assert.ok(S.of('ScalarCmd').every(x => x.b.Scalars.every(s => s.Scalar <= 0.4)));
        assert.strictEqual(d.setLocalMax(0.9), 0.4, 'Seite darf die Zentrale nicht übersteigen');
        d.setLocalMax(0.25); S.clear();
        r = await d.level('spiel', 0.7);
        assert.strictEqual(r.value, 0.25);
        d.setSourceMax('remote', 0.1); d.consent.remote = true;
        r = await d.level('remote', 1);
        assert.strictEqual(r.value, 0.1);
        d.setSourceMax('remote', null); delete d.consent.remote;
        await d.beat({ ok: true, max: 100, consent: ALL });
        assert.strictEqual(d.cap('spiel'), 0.25, 'höhere Zentrale hebt die Seiten-Grenze nicht an');
        d.setLocalMax(1);
        // Hub: Höchststärke verlangsamt (voller Hub ≥ 150 ms / Grenze)
        d.setLocalMax(0.5); S.clear();
        await d.command({ src: 'spiel', device: 3, type: 'linear', position: 0.0, duration: 10 });
        assert.ok(S.of('LinearCmd')[0].b.Vectors[0].Duration >= 270, 'Hub gebremst: ' + S.of('LinearCmd')[0].b.Vectors[0].Duration);
        d.setLocalMax(0); r = await d.level('spiel', 1);
        assert.strictEqual(r.ok, false);
        d.setLocalMax(1);
    });

    await t('Einwilligung: nie Befehle ohne Einwilligung der Funktion bzw. „Spielzeug“ für echte Geräte', async () => {
        S.clear();
        await d.beat({ ok: true, max: 100, consent: { toys: true, spiel: false } });
        let r = await d.level('spiel', 0.6);
        assert.strictEqual(r.ok, false); assert.match(r.why, /Einwilligung/);
        await d.beat({ ok: true, max: 100, consent: { toys: false, spiel: true } });
        r = await d.level('spiel', 0.6);
        assert.strictEqual(r.ok, false); assert.match(r.why, /Spielzeug/);
        r = await d.level('', 0.6); assert.strictEqual(r.ok, false);
        assert.strictEqual(S.of('ScalarCmd').length + S.of('RotateCmd').length + S.of('LinearCmd').length, 0);
        await d.beat({ ok: true, max: 100, consent: ALL });
    });

    await t('ALLES STOPPEN: beendet Abspieler, sendet StopAllDevices – auch ohne Einwilligung und ohne Herzschlag', async () => {
        const p = new G.Player(d, { hz: 50 });
        await p.play(G.patternFn('welle'), { src: 'spiel', name: 'w' });
        assert.ok(p.playing());
        await d.beat({ ok: true, max: 100, consent: {} });   // Einwilligung weg
        clock.add(60000);                                    // Herzschlag alt
        S.clear();
        const ok = await d.stopAll();
        assert.strictEqual(ok, true);
        assert.strictEqual(S.of('StopAllDevices').length, 1);
        assert.ok(!p.playing(), 'Abspieler beendet');
        const r = await d.command({ type: 'stop' });
        assert.ok(r.ok); assert.strictEqual(S.of('StopAllDevices').length, 2);
        await d.beat({ ok: true, max: 100, consent: ALL });
    });

    await t('Totmann: Herzschlag bleibt aus → StopAllDevices, danach gesperrt bis zum nächsten Herzschlag', async () => {
        await d.level('spiel', 0.7);
        S.clear();
        clock.add(4000); d.tick();
        assert.strictEqual(S.of('StopAllDevices').length, 0, 'innerhalb von 5 s nichts');
        clock.add(1500); d.tick();
        assert.ok(await until(() => S.of('StopAllDevices').length === 1));
        d.tick(); d.tick();
        await wait(20);
        assert.strictEqual(S.of('StopAllDevices').length, 1, 'nur einmal');
        let r = await d.level('spiel', 0.5);
        assert.strictEqual(r.ok, false);
        await d.beat({ ok: true, max: 100, consent: ALL });
        r = await d.level('spiel', 0.5);
        assert.ok(r.ok);
    });

    await t('Totmann: Tor fällt / Not-Aus (Herzschlag-Antwort) → StopAll + dauerhaft gesperrt', async () => {
        S.clear();
        await d.beat({ ok: false, why: 'panik' });
        assert.strictEqual(S.of('StopAllDevices').length, 1);
        assert.strictEqual(d.hard, 'panik');
        await d.beat({ ok: true, max: 100, consent: ALL });
        const r = await d.level('spiel', 0.5);
        assert.strictEqual(r.ok, false); assert.match(r.why, /Not-Aus/);
        const s2 = mk(); s2.d.use(new G.VirtualClient()); await s2.d.client.connect(); await s2.d.beat({ ok: true, consent: ALL });
        await s2.d.beat({ ok: false, why: 'alter' });
        assert.strictEqual(s2.d.hard, 'tor');
        assert.strictEqual(s2.d.client.log.filter(x => x.StopAllDevices).length, 1);
    });

    await t('Totmann: Tab versteckt, Seite verlassen → StopAll; Befehle erst wieder sichtbar', async () => {
        ({ d, clock } = mk());
        c = new G.Client({ WebSocket }); d.use(c); await c.connect(S.url); await d.beat({ ok: true, max: 100, consent: ALL });
        const win = new FakeTarget(), doc = new FakeTarget();
        d.bindPage(win, doc);
        S.clear();
        doc.visibilityState = 'hidden'; doc.fire('visibilitychange');
        assert.ok(await until(() => S.of('StopAllDevices').length === 1));
        let r = await d.level('spiel', 0.4); assert.strictEqual(r.ok, false);
        doc.visibilityState = 'visible'; doc.fire('visibilitychange');
        r = await d.level('spiel', 0.4); assert.ok(r.ok, r.why);
        win.fire('pagehide');
        assert.ok(await until(() => S.of('StopAllDevices').length === 2));
    });

    await t('Verbindung zu Intiface weg → Abspieler gestoppt, Status „aus“', async () => {
        const p = new G.Player(d, { hz: 20 });
        await p.play(G.patternFn('puls'), { src: 'spiel' });
        let stopped = '';
        d.on('stop', w => { stopped = w; });
        S.drop();
        assert.ok(await until(() => c.state === 'aus' && !p.playing()));
        assert.strictEqual(stopped, 'getrennt');
        const r = await d.level('spiel', 0.3); assert.strictEqual(r.ok, false);
    });

    await t('Intiface zu alt (Nachrichtenformat < 3) → Verbindung abgelehnt', async () => {
        const S2 = await fakeIntiface({ version: 2 });
        const c2 = new G.Client({ WebSocket });
        await assert.rejects(c2.connect(S2.url), /zu alt/);
        assert.ok(!c2.connected());
        await S2.close();
    });

    await t('keine Antwort → Zeitüberschreitung, nicht verbunden', async () => {
        const S3 = await fakeIntiface({ silent: true, version: 3 });
        const c3 = new G.Client({ WebSocket, timeout: 100 });
        await assert.rejects(c3.connect(S3.url));
        assert.ok(!c3.connected());
        await S3.close();
    });

    await t('Ping: bei MaxPingTime regelmäßig Ping', async () => {
        const S4 = await fakeIntiface({ ping: 400 });
        const c4 = new G.Client({ WebSocket });
        await c4.connect(S4.url);
        assert.ok(await until(() => S4.of('Ping').length >= 1, 1000));
        c4.close(); await S4.close();
    });

    await t('Test-Modus (virtuell): ohne Einwilligung „Spielzeug“, aber nie ohne Einwilligung der Funktion; Stopp setzt auf 0', async () => {
        const { d: v } = mk({ section: 'kreativ' });
        const vc = v.use(new G.VirtualClient()); await vc.connect();
        await v.beat({ ok: true, max: 50, consent: { kreativ: true } });
        let r = await v.level('kreativ', 0.9);
        assert.ok(r.ok, r.why); assert.strictEqual(vc.levels['0:s0'], 0.5);
        r = await v.level('labor', 0.9); assert.strictEqual(r.ok, false);
        await v.stopAll();
        assert.strictEqual(vc.levels['0:s0'], 0);
    });

    await t('Muster: Codes prüfen (Zeitleiste/Mixer), Werte, ungültige abgelehnt', async () => {
        const m = G.parseCode('t;loop;0,0;2,100,ease;4,0,step');
        assert.strictEqual(m.points.length, 3);
        assert.strictEqual(G.toCode(m), 't;loop;0,0;2,100,ease;4,0,step');
        const f = G.patternFn('t;once;0,0;10,100');
        assert.strictEqual(f(5, {}), 0.5); assert.strictEqual(f(20, {}), 1);
        for (const bad of ['', 'x', 't;loop;0,0', 't;loop;0,0;0,50', 't;loop;0,0;1,150', 't;wild;0,0;2,2', 'm;mul;welle;nix;5', 'm;div;welle;puls', 't;loop;0,0;1,1,<b>'])
            assert.throws(() => G.parseCode(bad), 'sollte abgelehnt werden: ' + bad);
        const mix = G.patternFn('m;mul;p00000001;welle;5', id => id === 'p00000001' ? 't;loop;0,50;4,50' : '');
        assert.ok(Math.abs(mix(2, {}) - 0.5) < 1e-9);
        assert.throws(() => G.patternFn('m;max;p00000001;welle', () => 'm;max;welle;puls'), /Mixer/);
        assert.strictEqual(G.patternLength('t;once;0,0;7.5,10'), 7.5);
        G.builtinList().forEach(b => { const fn = G.patternFn(b.id); for (let x = 0; x < 30; x += 0.7) { const v = fn(x, { rnd: () => 0.5 }); assert.ok(v >= 0 && v <= 1, b.id + ' ' + v); } });
    });

    await t('Abspieler: Dauer endet mit 0, Stärke-Faktor wirkt', async () => {
        const { d: v, clock: k } = mk();
        const vc = v.use(new G.VirtualClient()); await vc.connect(); await v.beat({ ok: true, max: 100, consent: ALL });
        const p = new G.Player(v, { now: k.now, timers: { setInterval: () => 1, clearInterval: () => {} } });
        await p.play(() => 1, { src: 'spiel', strength: 0.6, seconds: 2 });
        assert.strictEqual(vc.levels['0:s0'], 0.6);
        k.add(2100); await p.step();
        assert.ok(!p.playing()); assert.strictEqual(vc.levels['0:s0'], 0);
    });

    await t('Funscript: lokal gelesen, Hübe als LinearCmd, Vibration aus Geschwindigkeit, gekappt', async () => {
        assert.throws(() => G.parseFunscript('kein json'));
        assert.throws(() => G.parseFunscript('{"actions":[]}'));
        const fs = G.parseFunscript(JSON.stringify({ inverted: false, actions: [{ at: 0, pos: 0 }, { at: 500, pos: 100 }, { at: 1000, pos: 0 }] }));
        assert.strictEqual(fs.dur, 1000);
        const { d: v, clock: k } = mk({ section: 'extras' });
        const vc = v.use(new G.VirtualClient()); await vc.connect(); await v.beat({ ok: true, max: 50, consent: ALL });
        const fp = new G.FunPlayer(v, { now: k.now, timers: { setInterval: () => 1, clearInterval: () => {} } });
        await fp.play(fs, { src: 'extras', vibe: true });
        k.add(10); await fp.step();
        const lin = vc.log.filter(x => x.LinearCmd).pop();
        assert.ok(lin && lin.LinearCmd.Vectors[0].Position === 1);
        assert.ok(lin.LinearCmd.Vectors[0].Duration >= 300, 'bei 50 % mind. 300 ms für den vollen Hub');
        assert.ok(vc.levels['0:s0'] <= 0.5 && vc.levels['0:s0'] > 0);
        k.add(2000); await fp.step();
        assert.ok(!fp.fs);
        const inv = G.parseFunscript({ inverted: true, actions: [{ at: 0, pos: 10 }, { at: 100, pos: 90 }] });
        assert.strictEqual(inv.actions[0].pos, 90);
    });

    await t('Aufnahme → Zeitleisten-Code (≤ 60 Punkte, gültig)', async () => {
        let now = 0; const r = new G.Recorder({ now: () => now });
        r.begin();
        for (let i = 0; i < 300; i++) { r.add(Math.abs(Math.sin(i / 7))); now += 100; }
        const code = r.end();
        const m = G.parseCode(code);
        assert.ok(m.points.length >= 2 && m.points.length <= 60);
        const r2 = new G.Recorder({ now: () => now }); r2.begin(); r2.add(0.2);
        assert.throws(() => r2.end(), /kurz/);
    });

    await t('Packs: nur gültige Muster, keine Bezüge auf fremde Tresor-Muster, Namen bereinigt', async () => {
        const p = G.packMake('Mein Pack', [{ name: 'A', code: 't;loop;0,0;2,100' }]);
        const back = G.packRead(JSON.stringify(p));
        assert.strictEqual(back.patterns.length, 1);
        const evil = { kind: G.PACK_KIND, v: 1, name: '<x>', patterns: [{ name: '<img>Gut', code: 't;loop;0,0;2,50' }, { name: 'B', code: 'm;mul;p12345678;welle' }, { name: 'C', code: 'boom' }, { name: '', code: 't;loop;0,0;1,1' }] };
        const r = G.packRead(evil);
        assert.strictEqual(r.patterns.length, 1); assert.strictEqual(r.skipped, 3);
        assert.ok(!/[<>]/.test(r.patterns[0].name + r.name));
        assert.throws(() => G.packRead('{"kind":"x"}'));
    });

    await t('Spiele: Würfel/Roulette/Edging', async () => {
        const dd = G.dice(() => 0.5); assert.ok(dd.value > 0.2 && dd.value <= 1 && dd.seconds >= 3);
        assert.strictEqual(G.roulette([1, 2, 3], () => 0.99), 3); assert.strictEqual(G.roulette([], Math.random), null);
        const e = new G.Edge(() => 0); e.next();
        assert.strictEqual(e.limit, 0.55);
        e.rise(0.5); assert.ok(e.hold().points > 0);
        e.next(); e.rise(0.6); assert.ok(e.over); assert.strictEqual(e.hold().points, 0);
    });

    await t('Prüfung: grobe Stufen runden nie über die Höchststärke; erster Hub ohne bekannte Position ist gebremst', async () => {
        const sent = [];
        const fake = { virtual: false, connected: () => true, on() {}, close() {}, stopAll: () => Promise.resolve(),
            list: () => [G.parseDevice({ DeviceIndex: 0, DeviceName: 'An/Aus', DeviceMessages: { ScalarCmd: [{ ActuatorType: 'Vibrate', StepCount: 1 }], RotateCmd: [{ StepCount: 2 }] } }),
                         G.parseDevice({ DeviceIndex: 1, DeviceName: 'Hub', DeviceMessages: { LinearCmd: [{ StepCount: 100 }] } })],
            scalar: (i, sc) => { sent.push(['s', sc]); return Promise.resolve(); }, rotate: (i, r) => { sent.push(['r', r]); return Promise.resolve(); },
            linear: (i, v) => { sent.push(['l', v]); return Promise.resolve(); } };
        const m = mk(); m.d.use(fake); await m.d.beat({ ok: true, max: 50, consent: ALL });
        await m.d.level('spiel', 1);
        for (const [k, v] of sent) for (const x of v) if (k === 's') assert.ok(x.Scalar <= 0.5, 'Scalar ' + x.Scalar); else if (k === 'r') assert.ok(x.Speed <= 0.5, 'Speed ' + x.Speed);
        await m.d.beat({ ok: true, max: 30, consent: ALL }); sent.length = 0; m.d.sent.clear();
        await m.d.level('spiel', 0.3);
        for (const [k, v] of sent) for (const x of v) assert.ok((k === 's' ? x.Scalar : x.Speed) <= 0.3);
        await m.d.beat({ ok: true, max: 50, consent: ALL }); sent.length = 0;
        await m.d.command({ src: 'spiel', device: 1, type: 'linear', position: 1, duration: 0 });
        assert.ok(sent[0][1][0].Duration >= 300, 'erster Hub gebremst: ' + sent[0][1][0].Duration);
        for (const v of [NaN, -1, 5, 'x', Infinity]) { sent.length = 0; m.d.sent.clear(); await m.d.level('spiel', v); for (const [k, w] of sent) for (const x of w) assert.ok((k === 's' ? x.Scalar : x.Speed) <= 0.5); }
    });

    await S.close();
    console.log('\n' + (fails ? fails + ' von ' + n + ' Tests FEHLGESCHLAGEN' : 'Alle ' + n + ' Tests bestanden'));
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
