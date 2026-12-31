'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { LabelStore } = require('../store');
const { loadKey, verifyLabel } = require('../sign');
const { toLabel, makeSigner } = require('../labeler');
const { setup, SRC, DID, did } = require('./helpers');

const uri = (d) => `at://${d}/app.bsky.actor.profile/self`;

test('seq streng steigend, auch nach Rückspiel eines alten Stands', () => {
  let t = 1000000;
  const a = setup({ now: () => t });
  a.signer.sign({ uri: uri(DID), val: 'furry' });
  a.signer.sign({ uri: uri(DID), val: 'dj' });
  assert.deepEqual(a.store.list.map((r) => r.seq), [1000000, 1000001]);
  const file = path.join(a.dir, 'labels.jsonl');
  const backup = fs.readFileSync(file);
  t = 2000000; a.signer.sign({ uri: uri(DID), val: 'artist' });
  a.store.close(); fs.writeFileSync(file, backup);
  t = 3000000;
  const b = setup({ dir: a.dir, now: () => t });
  assert.equal(b.signer.sign({ uri: uri(DID), val: 'artist' }).seq, 3000000);
  t = 5;   // Uhr zurückgestellt
  const r = b.signer.sign({ uri: uri(DID), val: 'furry', neg: true });
  assert.equal(r.seq, 3000001);
  assert.ok(r.cts > b.store.list[0].cts, 'cts der Negation neuer als das Original');
});

test('Negation und Verdichtung: überholte Zeilen entfallen, Negation bleibt', () => {
  const a = setup();
  a.signer.sign({ uri: uri(DID), val: 'furry' });
  a.signer.sign({ uri: uri(did('c')), val: 'dj' });
  a.signer.sign({ uri: uri(DID), val: 'furry', neg: true });
  const got = [];
  for (let r = a.store.nextAfter(0); r; r = a.store.nextAfter(r.seq)) got.push([r.val, !!r.neg]);
  assert.deepEqual(got, [['dj', false], ['furry', true]]);
  assert.equal(a.store.list.length, 3, 'nur anhängend');
  const l = toLabel(a.store.get(uri(DID), 'furry'));
  assert.equal(l.neg, true);
  assert.equal(toLabel(a.store.get(uri(did('c')), 'dj')).neg, undefined);
  assert.ok(verifyLabel(a.key.didKey, l, l.sig));
});

test('halbe letzte Zeile wird abgeschnitten, Schaden davor bricht ab', () => {
  const a = setup();
  a.signer.sign({ uri: uri(DID), val: 'furry' });
  a.store.close();
  const file = path.join(a.dir, 'labels.jsonl');
  const good = fs.readFileSync(file, 'utf8');
  for (const tail of ['{"seq":99', '\0\0\0\0\n', '\0\0\0']) {
    fs.writeFileSync(file, good + tail);
    const s = new LabelStore(file, SRC);
    assert.equal(s.list.length, 1); assert.equal(fs.readFileSync(file, 'utf8'), good); s.close();
  }
  for (const bad of ['kaputt\n' + good, good + 'kaputt\n' + good, good + good, good + '{"seq":1}\n']) {
    fs.writeFileSync(file, bad);
    assert.throws(() => new LabelStore(file, SRC), /beschädigt/);
    assert.equal(fs.readFileSync(file, 'utf8'), bad, 'nichts verändert');
  }
  fs.writeFileSync(file, good);
  assert.throws(() => new LabelStore(file, did('z')), /andere/);
});

test('volle Platte mitten in der Zeile: nichts gemeldet, nächstes Schreiben räumt den Rest weg', () => {
  const a = setup();
  a.signer.sign({ uri: uri(DID), val: 'furry' });
  const file = path.join(a.dir, 'labels.jsonl'), good = fs.readFileSync(file, 'utf8');
  let told = 0; a.store.onAppend(() => told++);
  const { writeSync, ftruncateSync } = fs;
  try {
    fs.writeSync = (fd, buf, off) => { writeSync(fd, buf, off, 20); throw Object.assign(new Error('voll'), { code: 'ENOSPC' }); };
    fs.ftruncateSync = () => { throw new Error('auch das nicht'); };
    assert.throws(() => a.signer.sign({ uri: uri(DID), val: 'dj' }), /voll/);
    assert.throws(() => a.signer.sign({ uri: uri(DID), val: 'dj' }), /auch das nicht/, 'nie hinter den Rest');
  } finally { fs.writeSync = writeSync; fs.ftruncateSync = ftruncateSync; }
  assert.equal(told, 0); assert.equal(a.store.get(uri(DID), 'dj'), undefined);
  assert.ok(fs.readFileSync(file, 'utf8').length > good.length);
  a.signer.sign({ uri: uri(DID), val: 'dj' });
  a.store.close();
  assert.deepEqual(new LabelStore(file, SRC).list.map((r) => r.val), ['furry', 'dj']);
});

test('Schlüsselwechsel: neu signiert, cts gleich, nur angehängt, keine alte Signatur mehr ausgeliefert', () => {
  const a = setup();
  a.signer.sign({ uri: uri(DID), val: 'furry' });
  a.signer.sign({ uri: uri(DID), val: 'dj' });
  a.signer.sign({ uri: uri(DID), val: 'dj', neg: true });
  const cts = a.store.get(uri(DID), 'furry').cts;
  const key2 = loadKey('11'.repeat(32));
  const signer2 = makeSigner(a.store, key2);
  assert.equal(signer2.resign(), 2);
  assert.equal(signer2.resign(), 0);
  assert.equal(a.store.list.length, 5);
  let n = 0;
  for (let r = a.store.nextAfter(0); r; r = a.store.nextAfter(r.seq), n++) assert.ok(verifyLabel(key2.didKey, toLabel(r), toLabel(r).sig));
  assert.equal(n, 2);
  assert.equal(a.store.get(uri(DID), 'furry').cts, cts);
  assert.equal(a.store.get(uri(DID), 'dj').neg, true);
});
