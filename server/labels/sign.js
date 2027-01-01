// SPDX-License-Identifier: AGPL-3.0-only
// secp256k1-Signaturen für Labels: ECDSA über SHA-256, 64 Byte r‖s, low-S (atproto.com/specs/cryptography, /label).
// Eigene Umsetzung, nur node:crypto. Zum Vergleich gelesen: bluesky-social/atproto ozone mod-service/util.ts (signLabel).
'use strict';
const crypto = require('node:crypto');
const { encode } = require('./cbor');

const N = BigInt('0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141');
const B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

function b58encode(buf) {
  let n = BigInt('0x' + (buf.toString('hex') || '0')), s = '';
  while (n > 0n) { s = B58[Number(n % 58n)] + s; n /= 58n; }
  for (const b of buf) { if (b) break; s = '1' + s; }
  return s;
}
function b58decode(s) {
  let n = 0n;
  for (const c of s) { const i = B58.indexOf(c); if (i < 0) throw new Error('kein base58'); n = n * 58n + BigInt(i); }
  let h = n.toString(16); if (h.length % 2) h = '0' + h;
  let zeros = 0; while (s[zeros] === '1') zeros++;
  return Buffer.concat([Buffer.alloc(zeros), n ? Buffer.from(h, 'hex') : Buffer.alloc(0)]);
}

// 32 Byte geheimer Schlüssel (hex) → { priv, pub (KeyObject), compressed, didKey }
function loadKey(hex) {
  if (typeof hex !== 'string' || !/^[0-9a-f]{64}$/.test(hex.trim())) throw new Error('Signierschlüssel: 64 Hex-Zeichen erwartet');
  const d = Buffer.from(hex.trim(), 'hex');
  const n = BigInt('0x' + d.toString('hex'));
  if (n === 0n || n >= N) throw new Error('Signierschlüssel außerhalb des Bereichs');
  // SEC1 (RFC 5915): Version 1, privater Schlüssel, Kurve secp256k1
  const der = Buffer.concat([Buffer.from('302e0201010420', 'hex'), d, Buffer.from('a00706052b8104000a', 'hex')]);
  const priv = crypto.createPrivateKey({ key: der, format: 'der', type: 'sec1' });
  const pub = crypto.createPublicKey(priv);
  const jwk = pub.export({ format: 'jwk' });
  const x = Buffer.from(jwk.x, 'base64url'), y = Buffer.from(jwk.y, 'base64url');
  const compressed = Buffer.concat([Buffer.from([y[y.length - 1] & 1 ? 3 : 2]), x]);
  const didKey = 'did:key:z' + b58encode(Buffer.concat([Buffer.from([0xe7, 0x01]), compressed]));
  return { priv, pub, compressed, didKey };
}

function lowS(sig) {
  const s = BigInt('0x' + sig.subarray(32).toString('hex'));
  if (s <= N / 2n) return sig;
  return Buffer.concat([sig.subarray(0, 32), Buffer.from((N - s).toString(16).padStart(64, '0'), 'hex')]);
}

function signBytes(key, data) {
  return lowS(crypto.sign('sha256', data, { key: key.priv, dsaEncoding: 'ieee-p1363' }));
}

// Prüfung nur gegen did:key (secp256k1); verlangt 64 Byte und low-S wie die AppView
function verifyBytes(didKey, data, sig) {
  if (!didKey.startsWith('did:key:z') || sig.length !== 64) return false;
  const raw = b58decode(didKey.slice(9));
  if (raw.length !== 35 || raw[0] !== 0xe7 || raw[1] !== 0x01) return false;
  if (BigInt('0x' + Buffer.from(sig.subarray(32)).toString('hex')) > N / 2n) return false;
  // SubjectPublicKeyInfo mit komprimiertem Punkt
  const der = Buffer.concat([Buffer.from('3036301006072a8648ce3d020106052b8104000a032200', 'hex'), raw.subarray(2)]);
  const pub = crypto.createPublicKey({ key: der, format: 'der', type: 'spki' });
  return crypto.verify('sha256', data, { key: pub, dsaEncoding: 'ieee-p1363' }, sig);
}

// Signiertes Objekt: ohne sig, mit ver, ohne $type, neg nur wenn true
function labelBody(l) {
  const o = { ver: 1, src: l.src, uri: l.uri, val: l.val, cts: l.cts };
  if (l.neg) o.neg = true;
  return o;
}
const signLabel = (key, l) => signBytes(key, encode(labelBody(l)));
const verifyLabel = (didKey, l, sig) => verifyBytes(didKey, encode(labelBody(l)), sig);

module.exports = { N, b58encode, b58decode, loadKey, lowS, signBytes, verifyBytes, labelBody, signLabel, verifyLabel };
