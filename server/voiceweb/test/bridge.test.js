// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// Brücke Ende zu Ende mit Attrappen: echter HTTP/WebSocket-Server auf 127.0.0.1, Schein-Webseite (redeem/check) und
// Schein-mumble-server (TCP statt TLS) – kein echtes Konto, kein echter Sprachserver, kein Netz.
const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('http');
const crypto = require('crypto');
const Token = require('../lib/token');
const { Bridge } = require('../lib/bridge');
const { MumbleSession } = require('../lib/mumble');
const { TestWs, FakeMurmur, plainConnect, wsFrame, sleep } = require('./helpers');

const SEC = 'test-token-' + crypto.randomBytes(24).toString('hex');
const AUD = 'voiceweb.example.org';
const nowS = () => Math.floor(Date.now() / 1000);
let jn = 0;
const tok = (o = {}) => Token.make({ v: 1, uid: 12, ch: 3, mch: 5, iat: nowS(), exp: nowS() + 60, jti: 'jti' + String(++jn).padStart(16, '0') + crypto.randomBytes(4).toString('hex'), aud: AUD, ...o }, SEC);

async function setup(over = {}) {
    const mur = new FakeMurmur(); await mur.listen();
    const site = { calls: [], checks: [], answer: null, kick: [],
        async redeem(t) { this.calls.push(t); const v = Token.verify(t, SEC, AUD); if (this.answer) return this.answer(v); return { ok: true, uid: v.p.uid, username: 'tester-12', password: 'gnv1.test', mumble_channel: v.p.mch, channel_name: 'GhostNode', panic_default: 'mute' }; },
        async check(uids) { this.checks.push(uids); return { ok: true, kick: this.kick }; } };
    const logs = [];
    const br = new Bridge({ publicHost: AUD, origins: ['https://example.org'], tokenSecret: SEC, authTimeoutMs: 400, checkMs: 999999, ...over },
        { site, newMumble: () => new MumbleSession({ host: '127.0.0.1', port: mur.port, connect: plainConnect }), log: (l, m) => logs.push(l + ' ' + m) });
    const srv = http.createServer((q, r) => { r.writeHead(404); r.end(); });
    srv.on('upgrade', (req, sock, head) => { if (req.url !== '/ws') return sock.destroy(); br.handleUpgrade(req, sock, head); });
    await new Promise(r => srv.listen(0, '127.0.0.1', r));
    const port = srv.address().port;
    const done = async () => { br.stop(); await new Promise(r => srv.close(r)); await mur.close(); };
    return { mur, site, br, port, logs, done };
}

test('Ende zu Ende: Anmeldung, Kanal, Push-to-Talk, Empfang, Mute, Trennen', async () => {
    const S = await setup();
    try {
        const c = new TestWs(S.port);
        assert.equal(await c.waitOpen(), 101);
        const t = tok();
        c.json({ t: 'auth', token: t });
        const ready = await c.wait(m => m.t === 'ready');
        assert.equal(ready.channel.id, 3); assert.equal(ready.channel.name, 'GhostNode'); assert.equal(ready.panic_default, 'mute');
        assert.deepEqual(S.site.calls, [t], 'Token genau einmal bei der Webseite eingelöst');
        assert.equal(S.mur.auths[0].password, 'gnv1.test', 'murmur bekommt das gnv1 der Webseite, nicht das Browser-Token');
        assert.equal(S.mur.auths[0].username, 'tester-12');
        assert.equal(S.mur.versions[0].release, 'GhostVoice Web');
        assert.equal(S.mur.versions[0].version_v1, (1 << 16) | (4 << 8), 'Version 1.4.0 → Altformat für Sprache');
        await sleep(50);
        assert.deepEqual(S.mur.joins, [5], 'betritt den im Token gebundenen Mumble-Kanal');
        assert.ok(ready.users.some(u => u.name === 'Anna' && u.self_mute === true), 'Personen im Kanal mit Stumm-Anzeige');
        // ohne gedrückte Taste: nichts an murmur
        c.bin(Buffer.from('frame0')); await sleep(50);
        assert.equal(S.mur.voice.length, 0, 'ohne Push-to-Talk wird nichts gesendet');
        c.json({ t: 'ptt', on: true }); c.bin(Buffer.from('frame1')); c.bin(Buffer.from('frame2'));
        await sleep(80);
        assert.equal(S.mur.voice.length, 2);
        assert.equal(S.mur.voice[0][0], 4 << 5); assert.ok(S.mur.voice[1].subarray(-6).equals(Buffer.from('frame2')));
        c.json({ t: 'ptt', on: false }); await sleep(50);
        assert.equal(S.mur.voice.length, 3, 'Loslassen schickt eine Endmarke');
        assert.equal(S.mur.voice[2][S.mur.voice[2].length - 2] & 0x20, 0x20);
        // Empfang: Sitzung 7 spricht → Binär 0x01 · u32 Sitzung · Ende · Opus
        S.mur.speak(Buffer.from('hallo'));
        await new Promise(r => (c.bins.length ? r() : c.once('binary', r)));
        const b = c.bins[0];
        assert.equal(b[0], 1); assert.equal(b.readUInt32BE(1), 7); assert.equal(b[5], 0); assert.equal(b.subarray(6).toString(), 'hallo');
        // Mute: setzt self_mute am Server, Senden gesperrt
        c.json({ t: 'mute', on: true }); c.json({ t: 'ptt', on: true }); c.bin(Buffer.from('x')); await sleep(60);
        assert.deepEqual(S.mur.selfMute, [true]); assert.equal(S.mur.voice.length, 3, 'stumm → nichts gesendet');
        const u = await c.wait(m => m.t === 'user' && m.u.me && m.u.self_mute === true);
        assert.equal(u.here, true);
        c.json({ t: 'ping' }); await c.wait(m => m.t === 'pong');
        c.json({ t: 'bye' });
        assert.equal(await c.waitClose(), 1000);
        await sleep(30);
        assert.deepEqual(S.br.stats(), { sessions: 0, connections: 0 });
        assert.ok(!S.logs.join('\n').includes(t) && !S.logs.join('\n').includes('gnv1.test'), 'weder Token noch gnv1 im Protokoll');
    } finally { await S.done(); }
});

test('Herkunft: fremde oder fehlende Origin → 403, falscher Pfad egal, kein Einlösen', async () => {
    const S = await setup();
    try {
        assert.equal(await new TestWs(S.port, { origin: 'https://evil.example' }).waitOpen(), 403);
        assert.equal(await new TestWs(S.port, { origin: '' }).waitOpen(), 403);
        assert.equal(S.site.calls.length, 0);
    } finally { await S.done(); }
});

test('Token: ungültig, abgelaufen, anderer Empfänger, schon benutzt → Ablehnung ohne Sprachserver', async () => {
    const S = await setup();
    try {
        const cases = [['gnw1.kaputt.x', 4401], [tok({ exp: nowS() - 5, iat: nowS() - 65 }), 4401], [tok({ aud: 'anders.example.org' }), 4401]];
        for (const [t, code] of cases) {
            const c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: t });
            const e = await c.wait(m => m.t === 'error'); assert.ok(e.msg.length > 0);
            assert.equal(await c.waitClose(), code);
        }
        assert.equal(S.site.calls.length, 0, 'ungültige Tokens erreichen die Webseite nie');
        const t = tok();
        const a = new TestWs(S.port); await a.waitOpen(); a.json({ t: 'auth', token: t }); await a.wait(m => m.t === 'ready');
        const b = new TestWs(S.port); await b.waitOpen(); b.json({ t: 'auth', token: t });
        const e = await b.wait(m => m.t === 'error'); assert.match(e.msg, /schon benutzt/);
        assert.equal(S.site.calls.length, 1, 'Wiederverwendung: kein zweites Einlösen');
        assert.equal(S.mur.auths.length, 1);
        a.end();
    } finally { await S.done(); }
});

test('Webseite lehnt ab (gesperrt, Not-Aus, Wartung) oder antwortet falsch → kein Sprachserver', async () => {
    const S = await setup();
    try {
        S.site.answer = () => ({ error: 'Dein Konto ist gesperrt.', status: 403 });
        let c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() });
        assert.match((await c.wait(m => m.t === 'error')).msg, /gesperrt/); assert.equal(await c.waitClose(), 4403);
        S.site.answer = v => ({ ok: true, uid: v.p.uid + 1, username: 'x', password: 'gnv1.test', mumble_channel: 5 });
        c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() });
        assert.equal(await c.waitClose(), 4403, 'anderes Konto in der Antwort → ablehnen');
        S.site.answer = v => ({ ok: true, uid: v.p.uid, username: 'x', password: 'gnv1.test', mumble_channel: 99 });
        c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() });
        assert.equal(await c.waitClose(), 4403, 'anderer Kanal in der Antwort → ablehnen');
        S.site.answer = () => { throw new Error('ECONNREFUSED geheim'); };
        c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() });
        const e = await c.wait(m => m.t === 'error'); assert.equal(await c.waitClose(), 4500); assert.ok(!/geheim/.test(e.msg), 'interne Fehler nicht an den Browser');
        assert.equal(S.mur.auths.length, 0);
        // murmur lehnt das gnv1 ab
        S.site.answer = v => ({ ok: true, uid: v.p.uid, username: 'x', password: 'gnv1.falsch', mumble_channel: 5 });
        c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() });
        assert.match((await c.wait(m => m.t === 'error')).msg, /abgelaufen|abgelehnt/);
    } finally { await S.done(); }
});

test('Grenzen: Anmelde-Zeit, erste Nachricht muss auth sein, unmaskiert/zu groß, je Adresse, gesamt', async () => {
    const S = await setup({ maxPerIp: 2, max: 3 });
    try {
        let c = new TestWs(S.port); await c.waitOpen();
        assert.equal(await c.waitClose(1500), 4408, 'ohne Anmeldung nach der Frist getrennt');
        c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'ptt', on: true });
        assert.equal(await c.waitClose(), 4400);
        c = new TestWs(S.port); await c.waitOpen(); c.raw(wsFrame(1, Buffer.from('{"t":"ping"}'), { mask: false }));
        assert.equal(await c.waitClose(), 1002, 'unmaskierter Rahmen');
        c = new TestWs(S.port); await c.waitOpen(); c.raw(wsFrame(2, Buffer.alloc(5000)));
        assert.equal(await c.waitClose(), 1009, 'zu große Nachricht');
        c = new TestWs(S.port); await c.waitOpen(); c.raw(wsFrame(1, Buffer.from('{"t":'), { fin: false }));
        assert.equal(await c.waitClose(), 1003, 'Fragmentierung nicht unterstützt');
        const a = new TestWs(S.port, { xrealip: '198.51.100.9' }), b = new TestWs(S.port, { xrealip: '198.51.100.9' });
        await a.waitOpen(); await b.waitOpen();
        assert.equal(await new TestWs(S.port, { xrealip: '198.51.100.9' }).waitOpen(), 429, 'je Adresse (X-Real-IP vom eigenen nginx)');
        const d = new TestWs(S.port, { xrealip: '198.51.100.10' }); await d.waitOpen();
        assert.equal(await new TestWs(S.port, { xrealip: '198.51.100.11' }).waitOpen(), 503, 'gesamt voll');
        a.end(); b.end(); d.end();
    } finally { await S.done(); }
});

test('Gleiches Konto zweimal: alte Sitzung wird getrennt; Prüfung der Webseite trennt gesperrte Konten', async () => {
    const S = await setup();
    try {
        const a = new TestWs(S.port); await a.waitOpen(); a.json({ t: 'auth', token: tok() }); await a.wait(m => m.t === 'ready');
        const b = new TestWs(S.port); await b.waitOpen(); b.json({ t: 'auth', token: tok() }); await b.wait(m => m.t === 'ready');
        assert.equal(await a.waitClose(), 4409);
        S.site.kick = [{ uid: 12, reason: 'Not-Aus der Webseite.' }];
        await S.br.check();
        assert.deepEqual(S.site.checks, [[12]]);
        assert.match((await b.wait(m => m.t === 'error')).msg, /Not-Aus/);
        assert.equal(await b.waitClose(), 4403);
    } finally { await S.done(); }
});

test('Sprachserver trennt (Kick) → Browser bekommt Meldung und Verbindung endet', async () => {
    const S = await setup();
    try {
        const c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() }); await c.wait(m => m.t === 'ready');
        S.mur.kickSelf('Zugang entzogen.');
        assert.match((await c.wait(m => m.t === 'closed')).msg, /Zugang entzogen/);
        assert.equal(await c.waitClose(), 4000);
    } finally { await S.done(); }
});

test('Kanal-Bindung: verschoben → Sitzung endet; Sprache/Personen anderer Kanäle erreichen den Browser nicht', async () => {
    const S = await setup();
    try {
        const c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() }); await c.wait(m => m.t === 'ready');
        await sleep(50);
        // Anna (7) wechselt in einen anderen Kanal → „gone“, ihre Sprache wird verworfen
        S.mur.last.write(require('../lib/proto').frame('UserState', { session: 7, channel_id: 66 }));
        await c.wait(m => m.t === 'gone' && m.session === 7);
        S.mur.speak(Buffer.from('fremd')); await sleep(60);
        assert.equal(c.bins.length, 0, 'keine Sprache aus anderem Kanal');
        // eigene Sitzung wird in Kanal 66 verschoben → Ende
        S.mur.last.write(require('../lib/proto').frame('UserState', { session: 9, channel_id: 66 }));
        assert.match((await c.wait(m => m.t === 'error')).msg, /nur in diesem einen Kanal/);
        assert.equal(await c.waitClose(), 4403);
    } finally { await S.done(); }
});

test('Kanal lässt sich nicht betreten → Sitzung endet nach joinTimeoutMs, ohne Sprache zu senden', async () => {
    const S = await setup({ joinTimeoutMs: 150 });
    try {
        S.mur.onConn = (orig => function (s) { orig.call(this, s); s.removeAllListeners('data'); const rd = new (require('../lib/proto').FrameReader)(); const P = require('../lib/proto');
            s.on('data', d => { for (const f of rd.push(d)) if (f.name === 'Authenticate') { s.write(P.frame('UserState', { session: 9, name: 'x', channel_id: 0 })); s.write(P.frame('ServerSync', { session: 9 })); } else if (f.name === 'UDPTunnel') this.voice.push(f.body); }); })(S.mur.onConn);
        const c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() }); await c.wait(m => m.t === 'ready');
        c.json({ t: 'ptt', on: true }); c.bin(Buffer.from('frame1')); await sleep(40);
        assert.equal(S.mur.voice.length, 0, 'nicht im Kanal → nichts gesendet');
        assert.match((await c.wait(m => m.t === 'error')).msg, /nicht betreten/);
    } finally { await S.done(); }
});

test('Webseite mehrfach nicht erreichbar → alle Sitzungen getrennt (fail closed)', async () => {
    const S = await setup({ failLimit: 2 });
    try {
        const c = new TestWs(S.port); await c.waitOpen(); c.json({ t: 'auth', token: tok() }); await c.wait(m => m.t === 'ready');
        S.site.check = async () => { throw new Error('down'); };
        await S.br.check(); await sleep(30);
        assert.equal(S.br.stats().sessions, 1, 'einmaliger Ausfall: noch verbunden');
        await S.br.check();
        assert.match((await c.wait(m => m.t === 'error')).msg, /nicht erreichbar/);
        assert.equal(await c.waitClose(), 4503);
    } finally { await S.done(); }
});

test('WebSocket: Ping-Flut beendet die Verbindung', async () => {
    const S = await setup();
    try {
        const c = new TestWs(S.port); await c.waitOpen();
        for (let i = 0; i < 15; i++) c.raw(wsFrame(0x9, Buffer.alloc(0)));
        assert.equal(await c.waitClose(), 1008);
    } finally { await S.done(); }
});
