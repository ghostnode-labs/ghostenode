// SPDX-License-Identifier: AGPL-3.0-only
// Deterministisches CBOR (DRISL / DAG-CBOR) für die wenigen Typen, die GhostLabels braucht – nur Kodieren.
// Eigene Umsetzung. Gelesen, nichts übernommen: RFC 8949, ipld.io DAG-CBOR, atproto.com/specs/data-model.
// Geprüft gegen feste Vektoren der Referenz (test/vectors.json).
'use strict';

function head(major, n) {
  const m = major << 5;
  if (n < 24) return Buffer.from([m | n]);
  if (n < 0x100) return Buffer.from([m | 24, n]);
  if (n < 0x10000) { const b = Buffer.alloc(3); b[0] = m | 25; b.writeUInt16BE(n, 1); return b; }
  if (n < 0x100000000) { const b = Buffer.alloc(5); b[0] = m | 26; b.writeUInt32BE(n, 1); return b; }
  const b = Buffer.alloc(9); b[0] = m | 27; b.writeBigUInt64BE(BigInt(n), 1); return b;
}

// Schlüssel: kürzere zuerst, gleich lange bytweise (kanonische Reihenfolge)
function keyOrder(a, b) { return a.length - b.length || Buffer.compare(a, b); }

function encodeInto(v, out) {
  if (v === null) out.push(Buffer.from([0xf6]));
  else if (typeof v === 'boolean') out.push(Buffer.from([v ? 0xf5 : 0xf4]));
  else if (typeof v === 'number') {
    if (!Number.isSafeInteger(v)) throw new TypeError('CBOR: nur ganze Zahlen');
    out.push(v >= 0 ? head(0, v) : head(1, -1 - v));
  } else if (typeof v === 'string') {
    const b = Buffer.from(v, 'utf8'); out.push(head(3, b.length), b);
  } else if (v instanceof Uint8Array) {
    out.push(head(2, v.length), Buffer.from(v));
  } else if (Array.isArray(v)) {
    out.push(head(4, v.length));
    for (const x of v) encodeInto(x, out);
  } else if (typeof v === 'object') {
    const keys = Object.keys(v).filter((k) => v[k] !== undefined).map((k) => Buffer.from(k, 'utf8')).sort(keyOrder);
    out.push(head(5, keys.length));
    for (const k of keys) { out.push(head(3, k.length), k); encodeInto(v[k.toString('utf8')], out); }
  } else throw new TypeError('CBOR: Typ nicht unterstützt');
}

function encode(v) { const out = []; encodeInto(v, out); return Buffer.concat(out); }

module.exports = { encode };
