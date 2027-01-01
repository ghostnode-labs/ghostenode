// SPDX-License-Identifier: AGPL-3.0-only
// com.atproto.label.subscribeLabels: WebSocket, der nur sendet (RFC 6455; Rahmen nach atproto.com/specs/event-stream).
// Eigene Umsetzung. Zum Vergleich gelesen: skyware-js/labeler LabelerServer.ts, atproto xrpc-server stream/frames.ts.
'use strict';
const crypto = require('node:crypto');
const { encode } = require('./cbor');
const { toLabel } = require('./labeler');

const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
const LIMITS = { perIp: 5, total: 100, maxBuffer: 1024 * 1024, drainMs: 30000, pingMs: 30000, maxIn: 4096 };

function frame(opcode, payload) {
  const n = payload.length;
  let head;
  if (n < 126) head = Buffer.from([0x80 | opcode, n]);
  else if (n < 65536) { head = Buffer.from([0x80 | opcode, 126, 0, 0]); head.writeUInt16BE(n, 2); }
  else { head = Buffer.alloc(10); head[0] = 0x80 | opcode; head[1] = 127; head.writeBigUInt64BE(BigInt(n), 2); }
  return Buffer.concat([head, payload]);
}
const message = (header, body) => frame(2, Buffer.concat([encode(header), encode(body)]));
const closeFrame = (code) => { const b = Buffer.alloc(2); b.writeUInt16BE(code); return frame(8, b); };

// je Anschluss: IPv6 auf /64 zusammenfassen
function ipGroup(ip) {
  const s = String(ip || '').trim().toLowerCase().replace(/^::ffff:(?=\d+\.)/, '');
  if (!s.includes(':')) return s;
  const [a, b = ''] = s.split('::');
  const left = a ? a.split(':') : [], right = b ? b.split(':') : [];
  const full = s.includes('::') ? [...left, ...Array(Math.max(0, 8 - left.length - right.length)).fill('0'), ...right] : left;
  return full.slice(0, 4).map((x) => x.replace(/^0+(?=.)/, '')).join(':') + '::/64';
}

function refuse(socket, status, extra = '') {
  socket.end(`HTTP/1.1 ${status}\r\nConnection: close\r\nContent-Length: 0\r\n${extra}\r\n`);
  socket.destroySoon();   // auch schließen, wenn die Gegenseite offen lässt
}

function createStream(store, options = {}) {
  const cfg = { ...LIMITS, ...options };
  const clients = new Set();
  const perIp = new Map();

  function upgrade(req, socket) {
    socket.on('error', () => socket.destroy());
    let url;
    try { url = new URL(req.url, 'http://local'); } catch { return refuse(socket, '400 Bad Request'); }
    if (url.pathname !== '/xrpc/com.atproto.label.subscribeLabels') return refuse(socket, '404 Not Found');
    if (req.method !== 'GET') return refuse(socket, '405 Method Not Allowed');
    const h = req.headers;
    const wsKey = h['sec-websocket-key'];
    if (String(h.upgrade).toLowerCase() !== 'websocket' || !/(^|,)\s*upgrade\s*(,|$)/i.test(h.connection || '')
      || typeof wsKey !== 'string' || Buffer.from(wsKey, 'base64').length !== 16) return refuse(socket, '400 Bad Request');
    if (h['sec-websocket-version'] !== '13') return refuse(socket, '426 Upgrade Required', 'Sec-WebSocket-Version: 13\r\n');
    const raw = url.searchParams.get('cursor');
    if (raw !== null && !/^\d{1,15}$/.test(raw)) return refuse(socket, '400 Bad Request');
    // nginx setzt X-Forwarded-For auf die Adresse der Verbindung; der Dienst hört nur auf 127.0.0.1
    const ip = ipGroup(String(h['x-forwarded-for'] || socket.remoteAddress).split(',').pop());
    if (clients.size >= cfg.total || (perIp.get(ip) || 0) >= cfg.perIp) return refuse(socket, '429 Too Many Requests');

    const accept = crypto.createHash('sha1').update(wsKey + GUID).digest('base64');
    socket.setNoDelay(true);
    socket.write(`HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ${accept}\r\n\r\n`);
    serve(socket, ip, raw === null ? null : Number(raw));
  }

  function serve(socket, ip, cursor) {
    const c = { socket, closed: false };
    clients.add(c); perIp.set(ip, (perIp.get(ip) || 0) + 1);
    let last = cursor === null ? store.lastSeq : cursor;
    let waiting = false, drainTimer = null, alive = true, inbuf = Buffer.alloc(0), off = () => {};

    const done = () => {
      if (c.closed) return;
      c.closed = true; off(); clearInterval(ping); clearTimeout(drainTimer);
      clients.delete(c);
      const n = perIp.get(ip) - 1; if (n) perIp.set(ip, n); else perIp.delete(ip);
    };
    const drop = () => { done(); socket.destroy(); };
    const close = (code) => { if (c.closed) return; socket.write(closeFrame(code)); done(); socket.end(); setTimeout(() => socket.destroy(), 1000).unref(); };
    const send = (buf) => {
      const ok = socket.write(buf);
      if (socket.writableLength > cfg.maxBuffer) { drop(); return false; }
      return ok;
    };
    // Nachliefern und Echtzeit sind derselbe Weg: ein Zeiger über das Protokoll, keine Warteschlange je Leser
    const pump = () => {
      while (!c.closed && !waiting) {
        const r = store.nextAfter(last);
        if (!r) return;
        last = r.seq;
        if (!send(message({ op: 1, t: '#labels' }, { seq: r.seq, labels: [toLabel(r)] })) && !c.closed) {
          waiting = true;
          drainTimer = setTimeout(drop, cfg.drainMs);
          socket.once('drain', () => { waiting = false; clearTimeout(drainTimer); pump(); });
        }
      }
    };
    const ping = setInterval(() => {
      if (!alive) return drop();
      alive = false; send(frame(9, Buffer.alloc(0)));
    }, cfg.pingMs);

    socket.on('close', done);
    socket.on('end', drop);
    socket.on('data', (d) => {
      inbuf = Buffer.concat([inbuf, d]);
      while (!c.closed && inbuf.length >= 2) {
        const opcode = inbuf[0] & 0x0f, masked = inbuf[1] & 0x80, len = inbuf[1] & 0x7f;
        if (!masked) return close(1002);
        // Wir erwarten nur Steuerrahmen (ping, pong, close) – Daten von Lesern gibt es nicht
        if (opcode < 8) return close(1003);
        if (len > 125 || !(inbuf[0] & 0x80)) return close(1002);
        if (inbuf.length < 6 + len) break;
        const mask = inbuf.subarray(2, 6);
        const payload = Buffer.from(inbuf.subarray(6, 6 + len));
        for (let i = 0; i < payload.length; i++) payload[i] ^= mask[i % 4];
        inbuf = inbuf.subarray(6 + len);
        if (opcode === 8) return close(1000);
        if (opcode === 9) send(frame(10, payload));
        else if (opcode === 10) alive = true;
      }
      if (inbuf.length > cfg.maxIn) drop();
    });

    // seq ist zeitbasiert: erst jenseits von „jetzt“ liegt ein Zeiger wirklich in der Zukunft (nach einem Rückspiel kein Hänger)
    if (cursor !== null && cursor > Math.max(store.lastSeq, store.now())) {
      send(message({ op: -1 }, { error: 'FutureCursor', message: 'Cursor in the future.' }));
      return close(1008);
    }
    // OutdatedCursor entfällt: es wird nichts verworfen, jeder alte Cursor ist bedienbar
    off = store.onAppend(pump);
    pump();
  }

  return { upgrade, clients, closeAll: () => { for (const c of clients) c.socket.destroy(); } };
}

module.exports = { createStream, frame, ipGroup, LIMITS };
