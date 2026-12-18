// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web – kleiner WebSocket-Server (nur Server-Seite, nur was der Browser braucht). Eigene Umsetzung nach RFC 6455
 * (https://www.rfc-editor.org/rfc/rfc6455): Handshake (Abschnitt 4.2), Rahmen (5.2), Maskierung (5.3), Steuerrahmen (5.5), Schließen (7).
 * Bewusst klein: keine Erweiterungen (permessage-deflate), keine Fragmentierung (Browser schicken kleine Nachrichten ungeteilt),
 * feste Höchstgröße je Nachricht. Unmaskierte, fragmentierte oder zu große Rahmen beenden die Verbindung.
 * Ressourcen: liest der Browser nicht mehr (Sendepuffer > maxQueue) oder schickt er mehr als maxPings Ping-Rahmen je Sekunde,
 * endet die Verbindung – sonst wüchse der Speicher der Brücke ohne Grenze.
 */
const crypto = require('crypto');
const { EventEmitter } = require('events');

const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

/** Handshake prüfen → Accept-Wert oder null */
function acceptKey(req) {
    const h = req.headers || {};
    if (req.method !== 'GET') return null;
    if (String(h.upgrade || '').toLowerCase() !== 'websocket') return null;
    if (!String(h.connection || '').toLowerCase().split(',').map(s => s.trim()).includes('upgrade')) return null;
    if (String(h['sec-websocket-version'] || '') !== '13') return null;
    const key = String(h['sec-websocket-key'] || '');
    if (!/^[A-Za-z0-9+/]{22}==$/.test(key)) return null;
    return crypto.createHash('sha1').update(key + GUID).digest('base64');
}
/** HTTP-Antwort auf einen abgelehnten Handshake und Socket schließen */
function refuse(socket, code, text) {
    try { socket.end('HTTP/1.1 ' + code + ' ' + text + '\r\nConnection: close\r\nContent-Length: 0\r\n\r\n'); } catch (e) { /* egal */ }
    socket.destroy();
}

function header(op, len) {
    if (len < 126) return Buffer.from([0x80 | op, len]);
    if (len < 65536) { const b = Buffer.alloc(4); b[0] = 0x80 | op; b[1] = 126; b.writeUInt16BE(len, 2); return b; }
    const b = Buffer.alloc(10); b[0] = 0x80 | op; b[1] = 127; b.writeBigUInt64BE(BigInt(len), 2); return b;
}

class WsConn extends EventEmitter {
    /** @param {import('net').Socket} socket @param {{maxBytes?: number, maxQueue?: number, maxPings?: number}} [o] */
    constructor(socket, o = {}) {
        super();
        this.socket = socket; this.maxBytes = o.maxBytes || 8192; this.buf = Buffer.alloc(0); this.open = true; this.closeSent = false;
        this.maxQueue = o.maxQueue || 512 * 1024; this.maxPings = o.maxPings || 10; this.pingSec = 0; this.pingN = 0;
        socket.setNoDelay && socket.setNoDelay(true);
        socket.on('data', d => this.onData(d));
        socket.on('close', () => this.finish(1006, ''));
        socket.on('error', () => this.finish(1006, ''));
    }
    onData(d) {
        if (!this.open) return;
        this.buf = this.buf.length ? Buffer.concat([this.buf, d]) : d;
        if (this.buf.length > this.maxBytes + 14 + 65536) return this.fail(1009, 'zu groß');
        while (this.open && this.buf.length >= 2) {
            const b0 = this.buf[0], b1 = this.buf[1];
            const fin = !!(b0 & 0x80), rsv = b0 & 0x70, op = b0 & 0x0f, masked = !!(b1 & 0x80);
            let len = b1 & 0x7f, off = 2;
            if (rsv) return this.fail(1002, 'RSV');
            if (!masked) return this.fail(1002, 'unmaskiert');
            if (len === 126) { if (this.buf.length < 4) return; len = this.buf.readUInt16BE(2); off = 4; }
            else if (len === 127) {
                if (this.buf.length < 10) return;
                const big = this.buf.readBigUInt64BE(2);
                if (big > BigInt(this.maxBytes)) return this.fail(1009, 'zu groß');
                len = Number(big); off = 10;
            }
            const ctrl = op >= 0x8;
            if (ctrl && (len > 125 || !fin)) return this.fail(1002, 'Steuerrahmen');
            if (!ctrl && !fin) return this.fail(1003, 'fragmentiert');
            if (op === 0x0) return this.fail(1003, 'fragmentiert');
            if (len > this.maxBytes) return this.fail(1009, 'zu groß');
            if (this.buf.length < off + 4 + len) return;
            const mask = this.buf.subarray(off, off + 4);
            const data = Buffer.from(this.buf.subarray(off + 4, off + 4 + len));
            for (let i = 0; i < data.length; i++) data[i] ^= mask[i & 3];
            this.buf = this.buf.subarray(off + 4 + len);
            switch (op) {
                case 0x1: {
                    const s = data.toString('utf8');
                    if (Buffer.byteLength(s, 'utf8') !== data.length || s.includes('\ufffd')) return this.fail(1007, 'UTF-8');
                    this.emit('text', s); break;
                }
                case 0x2: this.emit('binary', data); break;
                case 0x8: {
                    const code = data.length >= 2 ? data.readUInt16BE(0) : 1005;
                    if (!this.closeSent) this.sendRaw(0x8, data.length >= 2 ? data.subarray(0, 2) : Buffer.alloc(0));
                    this.closeSent = true;
                    this.finish(code, '');
                    return;
                }
                case 0x9: {
                    const sec = Math.floor(Date.now() / 1000);
                    if (sec !== this.pingSec) { this.pingSec = sec; this.pingN = 0; }
                    if (++this.pingN > this.maxPings) return this.fail(1008, 'Ping-Flut');
                    this.sendRaw(0xA, data); break;
                }
                case 0xA: this.lastPong = Date.now(); break;
                default: return this.fail(1003, 'Opcode');
            }
        }
    }
    sendRaw(op, payload) {
        if (!this.open || this.socket.destroyed) return false;
        if ((this.socket.writableLength || 0) > this.maxQueue) {   // Gegenseite liest nicht → nicht weiter puffern, Verbindung beenden
            try { this.socket.destroy(); } catch (e) { /* egal */ }
            this.finish(1008, 'Sendepuffer voll');
            return false;
        }
        this.socket.write(Buffer.concat([header(op, payload.length), payload]));
        return true;
    }
    sendText(s) { return this.sendRaw(0x1, Buffer.from(String(s), 'utf8')); }
    sendJson(o) { return this.sendText(JSON.stringify(o)); }
    sendBinary(b) { return this.sendRaw(0x2, Buffer.isBuffer(b) ? b : Buffer.from(b)); }
    ping() { return this.sendRaw(0x9, Buffer.alloc(0)); }
    /** sauber schließen (Code + kurzer Grund, höchstens 120 Byte) */
    close(code = 1000, reason = '') {
        if (!this.open) return;
        if (!this.closeSent) {
            const r = Buffer.from(String(reason), 'utf8').subarray(0, 120);
            const p = Buffer.alloc(2 + r.length); p.writeUInt16BE(code, 0); r.copy(p, 2);
            this.sendRaw(0x8, p); this.closeSent = true;
        }
        const s = this.socket;
        setTimeout(() => { try { s.destroy(); } catch (e) { /* egal */ } }, 500).unref();
        this.finish(code, reason);
    }
    fail(code, why) { this.close(code, why); }
    finish(code, reason) {
        if (!this.open) return;
        this.open = false;
        try { this.socket.end(); } catch (e) { /* egal */ }
        this.emit('close', code, reason);
    }
}

/** Upgrade annehmen → WsConn (vorher acceptKey prüfen) */
function upgrade(req, socket, accept, o) {
    socket.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ' + accept + '\r\n\r\n');
    return new WsConn(socket, o);
}

module.exports = { acceptKey, refuse, upgrade, WsConn, GUID };
