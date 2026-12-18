// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// Test-Helfer: roher WebSocket-Client (eigene Rahmen, mit Origin-Kopf) und ein Schein-mumble-server (TCP, ohne TLS) – nur 127.0.0.1.
const net = require('net');
const crypto = require('crypto');
const { EventEmitter } = require('events');
const P = require('../lib/proto');

function wsFrame(op, payload, { mask = true, fin = true } = {}) {
    const len = payload.length;
    const hdr = len < 126 ? Buffer.from([(fin ? 0x80 : 0) | op, (mask ? 0x80 : 0) | len])
        : (() => { const b = Buffer.alloc(4); b[0] = (fin ? 0x80 : 0) | op; b[1] = (mask ? 0x80 : 0) | 126; b.writeUInt16BE(len, 2); return b; })();
    if (!mask) return Buffer.concat([hdr, payload]);
    const k = crypto.randomBytes(4), d = Buffer.from(payload);
    for (let i = 0; i < d.length; i++) d[i] ^= k[i & 3];
    return Buffer.concat([hdr, k, d]);
}

/** verbindet, macht den Handshake; Ereignisse: open(status), json(obj), binary(buf), close(code) */
class TestWs extends EventEmitter {
    constructor(port, { origin = 'https://example.org', path = '/ws', xrealip = '' } = {}) {
        super();
        this.msgs = []; this.bins = []; this.status = 0; this.closeCode = null; this.buf = Buffer.alloc(0); this.opened = false;
        this.s = net.connect(port, '127.0.0.1', () => {
            const key = crypto.randomBytes(16).toString('base64');
            this.s.write('GET ' + path + ' HTTP/1.1\r\nHost: voiceweb.example.org\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\n'
                + 'Sec-WebSocket-Key: ' + key + '\r\n' + (origin ? 'Origin: ' + origin + '\r\n' : '') + (xrealip ? 'X-Real-IP: ' + xrealip + '\r\n' : '') + '\r\n');
        });
        this.s.on('data', d => this.onData(d));
        this.s.on('close', () => { if (this.closeCode === null) this.closeCode = 1006; this.emit('close', this.closeCode); });
        this.s.on('error', () => {});
    }
    onData(d) {
        this.buf = Buffer.concat([this.buf, d]);
        if (!this.opened) {
            const i = this.buf.indexOf('\r\n\r\n');
            if (i < 0) return;
            this.status = Number(/^HTTP\/1\.1 (\d{3})/.exec(this.buf.subarray(0, i).toString())?.[1] || 0);
            this.buf = this.buf.subarray(i + 4); this.opened = true; this.emit('open', this.status);
        }
        while (this.buf.length >= 2) {
            const op = this.buf[0] & 0x0f; let len = this.buf[1] & 0x7f, off = 2;
            if (len === 126) { if (this.buf.length < 4) return; len = this.buf.readUInt16BE(2); off = 4; }
            if (this.buf.length < off + len) return;
            const p = this.buf.subarray(off, off + len); this.buf = this.buf.subarray(off + len);
            if (op === 1) { const j = JSON.parse(p.toString()); this.msgs.push(j); this.emit('json', j); }
            else if (op === 2) { this.bins.push(Buffer.from(p)); this.emit('binary', Buffer.from(p)); }
            else if (op === 8) { this.closeCode = p.length >= 2 ? p.readUInt16BE(0) : 1005; }
        }
    }
    json(o) { this.s.write(wsFrame(1, Buffer.from(JSON.stringify(o)))); }
    bin(b, o) { this.s.write(wsFrame(2, b, o)); }
    raw(b) { this.s.write(b); }
    end() { this.s.destroy(); }
    /** wartet auf eine Nachricht, die pred erfüllt (auch schon empfangene) */
    wait(pred, ms = 3000) {
        const hit = this.msgs.find(pred); if (hit) return Promise.resolve(hit);
        return new Promise((res, rej) => {
            const t = setTimeout(() => { this.off('json', f); rej(new Error('Zeitüberschreitung: ' + JSON.stringify(this.msgs))); }, ms);
            const f = j => { if (pred(j)) { clearTimeout(t); this.off('json', f); res(j); } };
            this.on('json', f);
        });
    }
    waitClose(ms = 3000) {
        if (this.s.destroyed) return Promise.resolve(this.closeCode);
        return new Promise((res, rej) => { const t = setTimeout(() => rej(new Error('kein close')), ms); this.once('close', c => { clearTimeout(t); res(c); }); });
    }
    waitOpen(ms = 3000) {
        if (this.opened) return Promise.resolve(this.status);
        return new Promise((res, rej) => { const t = setTimeout(() => rej(new Error('kein open')), ms); this.once('open', s => { clearTimeout(t); res(s); }); this.once('close', () => { clearTimeout(t); res(this.status); }); });
    }
}

/** Schein-mumble-server: nimmt nur password === good an, Kanal 5 „GhostNode“, Person „Anna“ (Sitzung 7); eigene Sitzung 9 */
class FakeMurmur extends EventEmitter {
    constructor({ good = 'gnv1.test', release = 'GhostVoice Web' } = {}) {
        super();
        this.good = good; this.release = release; this.auths = []; this.versions = []; this.joins = []; this.voice = []; this.selfMute = []; this.conns = [];
        this.srv = net.createServer(s => this.onConn(s));
    }
    listen() { return new Promise(r => this.srv.listen(0, '127.0.0.1', () => { this.port = this.srv.address().port; r(this.port); })); }
    close() { for (const s of this.conns) s.destroy(); return new Promise(r => this.srv.close(() => r())); }
    onConn(s) {
        this.conns.push(s);
        const rd = new P.FrameReader();
        s.on('error', () => {});
        s.on('data', d => {
            for (const f of rd.push(d)) {
                if (f.name === 'Version') this.versions.push(P.decode('Version', f.body));
                else if (f.name === 'Authenticate') {
                    const a = P.decode('Authenticate', f.body); this.auths.push(a);
                    if (a.password !== this.good) { s.write(P.frame('Reject', { type: 3, reason: 'nein' })); s.end(); continue; }
                    s.write(P.frame('ChannelState', { channel_id: 0, name: 'Root' }));
                    s.write(P.frame('ChannelState', { channel_id: 5, parent: 0, name: 'GhostNode' }));
                    s.write(P.frame('UserState', { session: 7, name: 'Anna', channel_id: 5, self_mute: true }));
                    s.write(P.frame('UserState', { session: 9, name: a.username, channel_id: 0 }));
                    s.write(P.frame('ServerSync', { session: 9, max_bandwidth: 72000, welcome_text: 'hi' }));
                } else if (f.name === 'UserState') {
                    const m = P.decode('UserState', f.body);
                    if (m.channel_id !== undefined) { this.joins.push(m.channel_id); s.write(P.frame('UserState', { session: 9, channel_id: m.channel_id })); }
                    if (m.self_mute !== undefined) { this.selfMute.push(m.self_mute); s.write(P.frame('UserState', { session: 9, self_mute: m.self_mute })); }
                } else if (f.name === 'UDPTunnel') { this.voice.push(Buffer.from(f.body)); this.emit('voice', Buffer.from(f.body)); }
            }
        });
        this.last = s;
    }
    /** Sprachpaket von Sitzung 7 an den zuletzt verbundenen Client */
    speak(opus, end = false) {
        const pkt = Buffer.concat([Buffer.from([(4 << 5) | 0]), P.mvarintEncode(7), P.mvarintEncode(10), P.mvarintEncode(opus.length | (end ? 0x2000 : 0)), opus]);
        this.last.write(P.frame('UDPTunnel', pkt));
    }
    kickSelf(reason) { this.last.write(P.frame('UserRemove', { session: 9, reason })); }
}

/** tls.connect-Ersatz: TCP zum Schein-Server, „secureConnect“ nach dem Verbinden */
const plainConnect = opt => { const s = net.connect(opt.port, opt.host); s.on('connect', () => s.emit('secureConnect')); return s; };
const sleep = ms => new Promise(r => setTimeout(r, ms));

module.exports = { TestWs, FakeMurmur, plainConnect, wsFrame, sleep };
