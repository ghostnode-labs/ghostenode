'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { Definitions, BASE, check, adultWord, labelerRecord } = require('../defs');
const { tmp, custom } = require('./helpers');

const open = (dir) => new Definitions(path.join(dir, 'definitionen.json'));
const vals = (d) => [...d.custom.keys()];

test('Grundbestand fest: acht Werte, zwei davon nur per Vergabe', () => {
  assert.deepEqual(BASE.map((d) => d.val), ['furry', 'fursuiter', 'dj', 'vrchat-creator', 'artist', 'convention', 'flauschbande', 'ghostnode-team']);
  assert.deepEqual(BASE.filter((d) => d.art === 'vergabe').map((d) => d.val), ['flauschbande', 'ghostnode-team']);
});

test('gesperrte Kürzel und 18+-Wörter', () => {
  const d = open(tmp());
  const bad = ['porn', 'sexual', 'nudity', 'graphic-media', 'gore', 'spam', 'impersonation', 'bot', '!hide', '!warn', 'furry',
    'ab', 'a', 'Gross', 'mit_strich', 'zahl2', '-vorn', 'hinten-', 'x'.repeat(33), 'nsfw-fan', 'kink-fan', 'porno-club', 'fetisch', 'yiff-crew', 'sex'];
  const rej = d.merge(10, bad.map((v) => custom(v)));
  assert.equal(rej.length, bad.length);
  assert.deepEqual(vals(d), []);
  for (const t of [{ name_de: 'Erotik' }, { text_en: 'Adults only' }, { text_de: 'Ab 18+' }, { name_en: 'NSFW artist' }]) assert.equal(check(custom('harmlos', t)), '18+');
  for (const ok of ['Sussex', 'Nudel', 'Murmeltier', 'Team 2018']) assert.equal(adultWord(ok), false, ok);
  for (const t of [{ art: 'alle' }, { zustand: 'weg' }, { angelegt: 0 }, { name_de: '' }, { name_de: 'x'.repeat(65) }, { text_de: 'a\u0000b' }]) assert.ok(check(custom('harmlos', t)), JSON.stringify(t));
});

test('Kürzel und Art unveränderlich, nie neu vergeben; fehlende Definition ändert nichts', () => {
  const dir = tmp();
  let d = open(dir);
  assert.deepEqual(d.merge(10, [custom('code-fuchs')]), []);
  assert.equal(d.merge(11, [custom('code-fuchs', { art: 'vergabe' })])[0].why, 'Art geändert');
  assert.equal(d.merge(12, [custom('code-fuchs', { angelegt: 5 })])[0].why, 'Kürzel neu vergeben');
  assert.equal(d.get('code-fuchs').art, 'selbst');
  d.merge(13, []);
  assert.deepEqual(vals(d), ['code-fuchs'], 'fehlt in der Liste → bleibt');
  d = open(dir);
  assert.deepEqual(vals(d), ['code-fuchs'], 'dauerhaft gemerkt');
  assert.equal(d.merge(14, [custom('code-fuchs', { art: 'vergabe' })]).length, 1, 'auch nach Neustart');
  d.merge(15, [custom('code-fuchs', { name_de: 'Neu', zustand: 'stillgelegt' })]);
  assert.equal(d.get('code-fuchs').zustand, 'stillgelegt');
  d.merge(9, [custom('code-fuchs', { name_de: 'Alt' })]);
  assert.equal(d.get('code-fuchs').name_de, 'Neu', 'ältere Fassung wird nicht übernommen');
});

test('das 41. eigene Abzeichen wird abgelehnt', () => {
  const d = open(tmp());
  const name = (i) => 'wert-' + String.fromCharCode(97 + Math.floor(i / 26), 97 + (i % 26));
  const list = Array.from({ length: 41 }, (_, i) => custom(name(i)));
  const rej = d.merge(10, list);
  assert.deepEqual(rej, [{ val: name(40), why: 'mehr als 40' }]);
  assert.equal(d.custom.size, 40);
  assert.deepEqual(d.merge(11, [custom(name(0), { name_de: 'Anders' })]), [], 'vorhandene bleiben änderbar');
});

test('Datensatz: Darstellung fest, nichts aus dem Abgleich', () => {
  const d = open(tmp());
  d.merge(10, [{ ...custom('code-fuchs'), severity: 'alert', blurs: 'content', adultOnly: true, defaultSetting: 'hide' }]);
  const r = labelerRecord(d, '2026-01-01T00:00:00.000Z');
  assert.equal(r.policies.labelValues.length, 9);
  assert.deepEqual(r.subjectTypes, []); assert.deepEqual(r.reasonTypes, []);
  for (const x of r.policies.labelValueDefinitions) {
    assert.deepEqual([x.severity, x.blurs, x.defaultSetting, x.adultOnly], ['inform', 'none', 'warn', false]);
    assert.deepEqual(x.locales.map((l) => l.lang), ['de', 'en']);
    assert.match(x.identifier, /^[a-z-]+$/);
  }
});

test('Grundwerte: Name, Text und Zustand änderbar, Kürzel und Art nie; zählen nicht zu den 40', () => {
  const dir = tmp();
  let d = open(dir);
  const furry = (x) => custom('furry', { angelegt: 1, name_de: 'Furry-Fan', ...x });
  for (const x of [{ art: 'vergabe' }, { angelegt: 1767139200 }]) assert.equal(d.merge(10, [furry(x)])[0].why, 'Grundwert');
  assert.equal(d.merge(10, [furry({ name_de: 'NSFW' })])[0].why, '18+');
  assert.equal(d.get('furry').name_de, 'Furry');
  const name = (i) => 'wert-' + String.fromCharCode(97 + Math.floor(i / 26), 97 + (i % 26));
  assert.deepEqual(d.merge(11, [furry(), ...Array.from({ length: 40 }, (_, i) => custom(name(i)))]), []);
  for (const b of BASE) assert.equal(check({ ...b, angelegt: 1, name_de: 'Neu' }), null, b.val);
  d = open(dir);
  assert.equal(d.get('furry').name_de, 'Furry-Fan', 'nach Neustart noch da');
  assert.equal(d.all().length, 48); assert.equal(d.all()[0].val, 'furry'); assert.equal(d.all()[1].name_de, 'Fursuiter');
  const r = labelerRecord(d, '2026-01-01T00:00:00.000Z');
  assert.equal(new Set(r.policies.labelValues).size, 48);
  assert.equal(r.policies.labelValueDefinitions[0].locales[0].name, 'Furry-Fan');
  d.merge(12, []);
  assert.equal(d.get('furry').name_de, 'Furry-Fan', 'fehlender Eintrag ändert nichts');
});
