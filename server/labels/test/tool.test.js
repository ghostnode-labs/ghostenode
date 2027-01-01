'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { plcPlan, plcSigned, recordPlan, wsCheck } = require('../tool');
const { createServer } = require('../app');
const { setup, custom, vectors, SRC } = require('./helpers');

const data = () => ({
  did: SRC, rotationKeys: ['did:key:zRot1', 'did:key:zRot2'], alsoKnownAs: ['at://labels.kurz.example'],
  verificationMethods: { atproto: 'did:key:zSign', atproto_kem: 'did:key:zKem', fremd: 'did:key:zX' },
  services: { atproto_pds: { type: 'AtprotoPersonalDataServer', endpoint: 'https://sky.example.org' }, sonst: { type: 'X', endpoint: 'https://x.example' } },
});
const EP = 'https://labels.kurz.example';

test('PLC: nur ergänzen, alles Vorhandene bleibt', () => {
  const d = data();
  const p = plcPlan(d, vectors.didKey, EP);
  assert.equal(p.aendern, true);
  assert.deepEqual(Object.keys(p.body).sort(), ['services', 'verificationMethods'], 'rotationKeys/alsoKnownAs werden nie mitgeschickt');
  for (const [k, v] of Object.entries(d.verificationMethods)) assert.equal(p.body.verificationMethods[k], v);
  for (const [k, v] of Object.entries(d.services)) assert.deepEqual(p.body.services[k], v);
  assert.equal(p.body.verificationMethods.atproto_label, vectors.didKey);
  assert.deepEqual(p.body.services.atproto_labeler, { type: 'AtprotoLabeler', endpoint: EP });
  const again = plcPlan({ ...d, ...p.body }, vectors.didKey, EP);
  assert.equal(again.aendern, false);
  const back = plcPlan({ ...d, ...p.body }, '', '', true);
  assert.deepEqual(back.body.verificationMethods, d.verificationMethods);
  assert.deepEqual(back.body.services, d.services);
});

test('PLC: signierte Änderung darf nur dem Plan entsprechen', () => {
  const d = data(), plan = plcPlan(d, vectors.didKey, EP);
  const operation = { ...d, ...plan.body, type: 'plc_operation', sig: 'x', prev: 'y' };
  assert.equal(plcSigned({ vorher: d, plan, operation }), 'ok');
  for (const bad of [{ rotationKeys: ['did:key:zFremd'] }, { alsoKnownAs: [] }, { type: 'plc_tombstone' }, { services: d.services }, { verificationMethods: { ...plan.body.verificationMethods, atproto: 'x' } }]) {
    assert.throws(() => plcSigned({ vorher: d, plan, operation: { ...operation, ...bad } }), /weicht ab/);
  }
});

test('PLC: unvollständige Daten → Abbruch', () => {
  for (const bad of [{}, null, { ...data(), services: {} }, { ...data(), rotationKeys: [] }, { ...data(), verificationMethods: {} }]) assert.throws(() => plcPlan(bad, vectors.didKey, EP));
  assert.throws(() => plcPlan(data(), 'did:key:zDnae', EP));
  assert.throws(() => plcPlan(data(), vectors.didKey, 'http://x'));
  assert.throws(() => plcPlan(data(), vectors.didKey, EP + '/pfad'));
});

test('Datensatz: Änderung erkannt, createdAt bleibt, nichts Veröffentlichtes verschwindet', () => {
  const jetzt = '2026-01-01T00:00:00.000Z';
  const a = recordPlan({ record: null, definitionen: null, jetzt });
  assert.equal(a.aendern, true); assert.equal(a.record.policies.labelValues.length, 8);
  assert.equal(recordPlan({ record: a.record, definitionen: null, jetzt: '2027-01-01T00:00:00.000Z' }).aendern, false);
  const b = recordPlan({ record: a.record, definitionen: { eigene: [custom('code-fuchs'), custom('porn')] }, jetzt: 'x' });
  assert.equal(b.aendern, true); assert.equal(b.record.createdAt, jetzt);
  assert.deepEqual(b.record.policies.labelValues.slice(8), ['code-fuchs']);
  assert.throws(() => recordPlan({ record: b.record, definitionen: null, jetzt }), /code-fuchs/);
  const c = recordPlan({ record: a.record, definitionen: { eigene: [custom('furry', { angelegt: 1, name_de: 'Furry-Fan' })] }, jetzt });
  assert.equal(c.aendern, true);
  assert.deepEqual([c.record.policies.labelValues.length, c.record.policies.labelValueDefinitions[0].locales[0].name], [8, 'Furry-Fan']);
});

test('Kommandozeile: Geheimnis nur über stdin; Probe und Prüfung', () => {
  const tool = path.join(__dirname, '..', 'tool.js');
  const run = (args, input) => spawnSync(process.execPath, [tool, ...args], { input, encoding: 'utf8' });
  assert.equal(run(['didkey'], vectors.key + '\n').stdout.trim(), vectors.didKey);
  assert.equal(run(['probe', vectors.didKey, SRC], vectors.key).stdout.trim(), 'ok');
  const wrong = run(['probe', vectors.didKey, SRC], '11'.repeat(32));
  assert.equal(wrong.status, 1);
  assert.ok(!(wrong.stdout + wrong.stderr).includes('11'.repeat(32)));
  const l = vectors.labels[0];
  const q = JSON.stringify({ labels: [{ ...l.label, sig: { $bytes: Buffer.from(l.sig, 'hex').toString('base64') } }] });
  assert.equal(run(['verify', vectors.didKey], q).stdout.trim(), '1');
  assert.equal(run(['verify', vectors.didKey], q.replace('"furry"', '"dj"')).status, 1);
});

test('ws-Prüfung gegen den eigenen Dienst', async (t) => {
  const { store } = setup();
  const { server, stream } = createServer(store);
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  t.after(() => { stream.closeAll(); server.closeAllConnections(); server.close(); });
  assert.equal(await wsCheck('http://127.0.0.1:' + server.address().port), true);
  assert.equal(await wsCheck('http://127.0.0.1:1', 1000), false);
});
