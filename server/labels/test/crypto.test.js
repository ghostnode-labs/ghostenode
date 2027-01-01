'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { encode } = require('../cbor');
const s = require('../sign');
const { vectors: v, decode } = require('./helpers');

test('CBOR wie die Referenz', () => {
  for (const c of v.cbor) assert.equal(encode(c.v).toString('hex'), c.hex, JSON.stringify(c.v).slice(0, 60));
  assert.equal(encode({ sig: new Uint8Array([0, 1, 2, 255]), op: -1 }).toString('hex'), v.bytes.hex);
  for (const c of v.cbor) assert.deepEqual(decode(Buffer.from(c.hex, 'hex')), c.v);
  assert.throws(() => encode(1.5));
  assert.throws(() => encode(Symbol('x')));
  assert.equal(encode({ a: 1, b: undefined }).toString('hex'), encode({ a: 1 }).toString('hex'));
});

test('did:key und Signatur gegen die Referenz', () => {
  const key = s.loadKey(v.key);
  assert.equal(key.didKey, v.didKey);
  for (const l of v.labels) {
    assert.equal(encode(s.labelBody(l.label)).toString('hex'), l.cbor);
    assert.equal(s.verifyLabel(v.didKey, l.label, Buffer.from(l.sig, 'hex')), true, 'Referenz-Signatur gilt');
    const mine = s.signLabel(key, l.label);
    assert.equal(mine.length, 64);
    assert.equal(s.verifyLabel(v.didKey, l.label, mine), true);
    assert.equal(s.verifyLabel(v.didKey, { ...l.label, val: 'dj' }, mine), false);
  }
  assert.throws(() => s.loadKey('00'.repeat(32)));
  assert.throws(() => s.loadKey('ff'.repeat(32)));
  assert.throws(() => s.loadKey('kurz'));
});

test('immer low-S, hohes S wird abgelehnt', () => {
  const key = s.loadKey(v.key);
  for (let i = 0; i < 200; i++) {
    const data = Buffer.from('n' + i);
    const sig = s.signBytes(key, data);
    const sv = BigInt('0x' + sig.subarray(32).toString('hex'));
    assert.ok(sv <= s.N / 2n);
    assert.ok(s.verifyBytes(key.didKey, data, sig));
    const high = Buffer.concat([sig.subarray(0, 32), Buffer.from((s.N - sv).toString(16).padStart(64, '0'), 'hex')]);
    assert.equal(s.verifyBytes(key.didKey, data, high), false);
    assert.deepEqual(s.lowS(high), sig);
  }
});
