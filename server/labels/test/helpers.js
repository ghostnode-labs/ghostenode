'use strict';
// Nur Attrappen: Beispiel-DIDs, Testschlüssel, Wegwerf-Ordner.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const crypto = require('node:crypto');
const { loadKey } = require('../sign');
const { LabelStore, SeitMemory } = require('../store');
const { Definitions } = require('../defs');
const { makeSigner } = require('../labeler');
const vectors = require('./vectors.json');

const SRC = 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa';
const did = (c) => 'did:plc:' + c.repeat(24);
const DID = did('b');
const dirs = [];
process.on('exit', () => { for (const d of dirs) fs.rmSync(d, { recursive: true, force: true }); });
const tmp = () => { const d = fs.mkdtempSync(path.join(os.tmpdir(), 'gnl-')); dirs.push(d); return d; };

function setup({ dir = tmp(), now, key = loadKey(vectors.key) } = {}) {
  const store = new LabelStore(path.join(dir, 'labels.jsonl'), SRC, now);
  const defs = new Definitions(path.join(dir, 'definitionen.json'));
  const memory = new SeitMemory(path.join(dir, 'ruecknahmen.json'), store);
  return { dir, store, defs, memory, key, signer: makeSigner(store, key, now) };
}

const custom = (val, extra = {}) => ({ val, art: 'selbst', zustand: 'aktiv', angelegt: 1767139200, name_de: 'Code-Fuchs', name_en: 'Code fox', text_de: 'Nicht geprüft.', text_en: 'Not verified.', ...extra });

// Dekoder nur für die Tests (Gegenprobe zum Kodierer)
function decode(buf, at = { i: 0 }) {
  const b = buf[at.i++], major = b >> 5, info = b & 31;
  if (major === 7) return info === 20 ? false : info === 21 ? true : null;
  let n = info;
  if (info === 24) { n = buf[at.i]; at.i += 1; } else if (info === 25) { n = buf.readUInt16BE(at.i); at.i += 2; }
  else if (info === 26) { n = buf.readUInt32BE(at.i); at.i += 4; } else if (info === 27) { n = Number(buf.readBigUInt64BE(at.i)); at.i += 8; }
  if (major === 0) return n;
  if (major === 1) return -1 - n;
  if (major === 2 || major === 3) { const s = buf.subarray(at.i, at.i + n); at.i += n; return major === 3 ? s.toString('utf8') : Buffer.from(s); }
  if (major === 4) return Array.from({ length: n }, () => decode(buf, at));
  const o = {}; for (let k = 0; k < n; k++) { const key = decode(buf, at); o[key] = decode(buf, at); } return o;
}
function frames(payload) { const at = { i: 0 }; return [decode(payload, at), decode(payload, at)]; }

// Roher WebSocket-Leser über TCP
function connect(port, { query = '', headers = {}, method = 'GET', drop = [] } = {}) {
  return new Promise((resolve) => {
    const h = { Host: 'x', Upgrade: 'websocket', Connection: 'Upgrade', 'Sec-WebSocket-Version': '13', 'Sec-WebSocket-Key': crypto.randomBytes(16).toString('base64'), ...headers };
    for (const d of drop) delete h[d];
    const sock = net.connect(port, '127.0.0.1');
    let buf = Buffer.alloc(0), status = 0;
    const c = { sock, messages: [], control: [], closed: false, waiters: [] };
    const wake = () => c.waiters.splice(0).forEach((f) => f());
    sock.on('data', (d) => {
      buf = Buffer.concat([buf, d]);
      if (!status) {
        const i = buf.indexOf('\r\n\r\n');
        if (i < 0) return;
        status = Number(buf.subarray(9, 12).toString()); c.status = status; c.head = buf.subarray(0, i).toString(); buf = buf.subarray(i + 4); resolve(c);
      }
      for (;;) {
        if (buf.length < 2) break;
        let n = buf[1] & 127, o = 2;
        if (n === 126) { if (buf.length < 4) break; n = buf.readUInt16BE(2); o = 4; } else if (n === 127) { if (buf.length < 10) break; n = Number(buf.readBigUInt64BE(2)); o = 10; }
        if (buf.length < o + n) break;
        const op = buf[0] & 15, p = Buffer.from(buf.subarray(o, o + n)); buf = buf.subarray(o + n);
        if (op === 2) c.messages.push(frames(p)); else c.control.push({ op, p });
      }
      wake();
    });
    sock.on('close', () => { c.closed = true; wake(); });
    sock.on('error', () => {});
    c.wait = async (pred, ms = 3000) => {
      const end = Date.now() + ms;
      while (!pred(c)) {
        if (Date.now() > end) throw new Error('Zeitüberschreitung');
        await new Promise((r) => { c.waiters.push(r); setTimeout(r, 50); });
      }
      return c;
    };
    c.send = (op, payload = Buffer.alloc(0), masked = true) => {
      const mask = crypto.randomBytes(4), p = Buffer.from(payload);
      if (masked) for (let i = 0; i < p.length; i++) p[i] ^= mask[i % 4];
      sock.write(Buffer.concat([Buffer.from([0x80 | op, (masked ? 0x80 : 0) | p.length]), masked ? mask : Buffer.alloc(0), p]));
    };
    sock.write(`${method} /xrpc/com.atproto.label.subscribeLabels${query} HTTP/1.1\r\n` + Object.entries(h).map(([k, v]) => `${k}: ${v}\r\n`).join('') + '\r\n');
  });
}

module.exports = { SRC, DID, did, tmp, setup, custom, decode, frames, connect, vectors };
