'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const sync = require('../sync');
const { cycle, publishedValues } = require('../app');
const { setup, custom, did, DID, SRC } = require('./helpers');
const vector = require('./sync-vector.json');

const SECRET = vector.secret;
const URL_ = 'https://example.org/labelsync.php';
const page = (extra = {}) => ({ ok: true, v: 1, stand: 1, fassung: 0, vollstaendig: true, abzeichen: [], liste: [], ...extra });
const row = (d, val, soll = 'an', seit = 1000) => ({ did: d, val, soll, seit });

// Attrappe der Webseite: prüft die Anfrage wie in SYNC.md und signiert die Antwort
function site(pages, o = {}) {
  const calls = [];
  const impl = async (href, init) => {
    const u = new URL(href), h = init.headers;
    assert.equal(init.redirect, 'error'); assert.equal(init.method, 'GET');
    assert.equal(h['X-GN-Labels-Signatur'], sync.signRequest(SECRET, u.pathname, u.search.slice(1), h['X-GN-Labels-Zeit'], h['X-GN-Labels-Nonce']));
    calls.push({ query: u.search, nonce: h['X-GN-Labels-Nonce'] });
    const p = pages[calls.length - 1];
    if (p instanceof Error) throw p;
    const body = typeof p === 'string' ? p : JSON.stringify(p);
    const sig = o.sig ?? sync.signResponse(SECRET, o.nonce ?? h['X-GN-Labels-Nonce'], Buffer.from(body));
    return new Response(body, { status: o.status || 200, headers: { 'X-GN-Labels-Signatur': sig } });
  };
  impl.calls = calls;
  return impl;
}
const get = (pages, o) => sync.fetchDesired(URL_, SECRET, { fetchImpl: site(pages, o) });
const run = (ctx, pages, pub, o) => cycle({
  fetchDesired: () => get(pages, o), published: async () => pub ?? new Set(ctx.defs.all().map((d) => d.val)),
  store: ctx.store, defs: ctx.defs, memory: ctx.memory, signer: ctx.signer, sleep: async () => {},
});
const active = (ctx) => [...ctx.store.latest.values()].filter((r) => !r.neg).map((r) => r.val).sort();

test('Test-Vektor der Schnittstelle', () => {
  assert.equal(sync.requestString(vector.pfad, '', vector.zeit, vector.nonce), vector.anfrage);
  assert.equal(sync.signRequest(SECRET, vector.pfad, '', vector.zeit, vector.nonce), vector.anfrageSignatur);
  assert.equal(sync.signResponse(SECRET, vector.nonce, Buffer.from(vector.antwort)), vector.antwortSignatur);
  const j = sync.parsePage(Buffer.from(vector.antwort));
  assert.equal(j.liste.length, 2);
});

test('Seiten, neue Nonce je Anfrage', async () => {
  const f = site([page({ vollstaendig: false, weiter: 'abc', liste: [row(DID, 'furry')] }), page({ abzeichen: undefined, liste: [row(DID, 'dj')] })]);
  const r = await sync.fetchDesired(URL_, SECRET, { fetchImpl: f });
  assert.equal(r.liste.length, 2);
  assert.equal(f.calls[1].query, '?nach=abc');
  assert.notEqual(f.calls[0].nonce, f.calls[1].nonce);
});

test('kaputte, leere oder unvollständige Antwort ändert nichts', async () => {
  const ctx = setup();
  await run(ctx, [page({ liste: [row(DID, 'furry')] })]);
  const n = ctx.store.list.length;
  const off = [row(DID, 'furry', 'aus')];
  const bad = [
    ['', {}], ['{', {}], ['null', {}], [page({ ok: false, liste: off }), {}], [page({ vollstaendig: undefined, liste: off }), {}],
    [page({ v: 2, liste: off }), {}], [page({ liste: off }), { status: 500 }], [page({ liste: off }), { sig: 'x' }],
    [page({ liste: off }), { sig: '0'.repeat(64) }], [page({ liste: off }), { nonce: 'f'.repeat(32) }],
    [page({ abzeichen: undefined, liste: off }), {}], [page({ fassung: -1, liste: off }), {}],
    [page({ liste: [...off, row('did:plc:x', 'dj')] }), {}], [page({ liste: [...off, row(did('c'), 'dj', 'weg')] }), {}],
    [page({ liste: [...off, ...off] }), {}], [page({ liste: [...off, { did: did('c'), val: 'dj', soll: 'an' }] }), {}],
    [page({ liste: [...off, row(did('c'), 'dj', 'an', 0)] }), {}], [page({ liste: [...off, row(did('c'), 'dj', 'aus', 1.5)] }), {}], [page({ liste: [...off, row(did('c'), 'dj', 'an', '5')] }), {}], [page({ vollstaendig: false, liste: off }), {}],
    [new Error('Netz'), {}], [page({ liste: off, x: 'y'.repeat(sync.MAX_BODY) }), {}],
  ];
  for (const [p, o] of bad) await assert.rejects(run(ctx, [p], undefined, o), undefined, JSON.stringify(p).slice(0, 80));
  // zweite Seite kaputt, Fassung wechselt, Fortsetzung wiederholt sich
  const first = page({ vollstaendig: false, weiter: 'a', liste: off });
  await assert.rejects(run(ctx, [first, 'kaputt']));
  await assert.rejects(run(ctx, [first, page({ fassung: 9 })]), /Fassung/);
  await assert.rejects(run(ctx, [first, page({ vollstaendig: false, weiter: 'a' })]), /wiederholt/);
  await run(ctx, [page()]);   // leer, aber gültig: fehlende Zeilen entfernen nichts
  assert.equal(ctx.store.list.length, n);
  assert.deepEqual(active(ctx), ['furry']);
});

test('nur Unterschiede; Entzug zuerst; verlorene Negation wird nachgeholt', async () => {
  const ctx = setup();
  await run(ctx, [page({ liste: [row(DID, 'furry'), row(DID, 'dj')] })]);
  await run(ctx, [page({ liste: [row(DID, 'furry'), row(DID, 'dj')] })]);
  assert.equal(ctx.store.list.length, 2);
  await run(ctx, [page({ liste: [row(did('c'), 'artist'), row(DID, 'dj', 'aus'), row(did('d'), 'dj', 'aus')] })]);
  assert.deepEqual(ctx.store.list.slice(2).map((r) => [r.val, !!r.neg]), [['dj', true], ['dj', true], ['artist', false]]);
  await run(ctx, [page({ liste: [row(DID, 'dj', 'aus')] })]);
  assert.equal(ctx.store.list.length, 5, 'Negation nur einmal');
});

test('Label vor veröffentlichter Definition wird zurückgehalten, Entzug nie', async () => {
  const ctx = setup();
  const pages = () => [page({ fassung: 10, abzeichen: [custom('code-fuchs')], liste: [row(DID, 'code-fuchs')] })];
  let r = await run(ctx, pages(), new Set(['furry']));
  assert.equal(r.held, 1); assert.equal(ctx.store.list.length, 0);
  r = await cycle({ fetchDesired: () => get(pages()), published: async () => null, store: ctx.store, defs: ctx.defs, memory: ctx.memory, signer: ctx.signer });
  assert.equal(r.held, 1); assert.equal(ctx.store.list.length, 0, 'Datensatz nicht lesbar → zurückhalten');
  r = await run(ctx, pages(), new Set(['code-fuchs']));
  assert.equal(r.signed, 1);
  await run(ctx, [page({ fassung: 10, liste: [row(DID, 'code-fuchs', 'aus')] })], new Set());
  assert.deepEqual(active(ctx), []);
});

test('stillgelegtes Abzeichen: keine neuen Vergaben, bestehende bleiben bis „aus“', async () => {
  const ctx = setup();
  await run(ctx, [page({ fassung: 10, abzeichen: [custom('code-fuchs')], liste: [row(DID, 'code-fuchs')] })]);
  const still = [custom('code-fuchs', { zustand: 'stillgelegt' })];
  await run(ctx, [page({ fassung: 11, abzeichen: still, liste: [row(DID, 'code-fuchs'), row(did('c'), 'code-fuchs')] })]);
  assert.equal(ctx.store.list.length, 1);
  await run(ctx, [page({ fassung: 11, abzeichen: still, liste: [row(DID, 'code-fuchs', 'aus')] })]);
  assert.deepEqual(active(ctx), []);
});

test('unbekannter Wert und abgelehnte Definition werden übergangen', async () => {
  const ctx = setup();
  const r = await run(ctx, [page({ fassung: 10, abzeichen: [custom('porn')], liste: [row(DID, 'porn'), row(DID, 'gibtsnicht'), row(DID, 'furry')] })]);
  assert.deepEqual([r.rejected, r.unknown, r.signed], [1, 2, 1]);
  assert.deepEqual(active(ctx), ['furry']);
});

test('Drossel 4/s und höchstens 40 je Durchlauf', async () => {
  const ctx = setup();
  const sleeps = [];
  const rows = Array.from({ length: 60 }, (_, i) => row('did:web:n' + i + '.example', 'furry'));
  const r = await cycle({ fetchDesired: () => get([page({ liste: rows })]), published: async () => new Set(['furry']), store: ctx.store, defs: ctx.defs, memory: ctx.memory, signer: ctx.signer, sleep: async (ms) => sleeps.push(ms) });
  assert.equal(r.signed, 40); assert.equal(r.pending, 20);
  assert.equal(sleeps.length, 39); assert.ok(sleeps.every((ms) => ms >= 250));
});

test('Tagesdeckel: ghostnode-team 5, Vergabe-Abzeichen 25, selbst ohne; Entzug immer; nächster Tag wieder', async () => {
  let t = Date.parse('2026-03-01T10:00:00Z');
  const ctx = setup({ now: () => t });
  const many = (val, n) => Array.from({ length: n }, (_, i) => row('did:web:p' + i + '.example', val));
  const defs = [custom('helferlein', { art: 'vergabe' })];
  const rows = [...many('ghostnode-team', 8), ...many('flauschbande', 30), ...many('helferlein', 30), ...many('furry', 30)];
  const step = () => cycle({ fetchDesired: () => get([page({ fassung: 10, abzeichen: defs, liste: rows })]), published: async () => new Set(ctx.defs.all().map((d) => d.val)), store: ctx.store, defs: ctx.defs, memory: ctx.memory, signer: ctx.signer, sleep: async () => {}, now: () => t });
  for (let i = 0; i < 5; i++) await step();
  const count = () => { const c = {}; for (const r of ctx.store.latest.values()) if (!r.neg) c[r.val] = (c[r.val] || 0) + 1; return c; };
  assert.deepEqual(count(), { 'ghostnode-team': 5, flauschbande: 25, helferlein: 25, furry: 30 });
  await run(ctx, [page({ liste: many('flauschbande', 25).map((r) => ({ ...r, soll: 'aus' })) })]);
  assert.equal(count().flauschbande, undefined);
  await step();
  assert.equal(count().flauschbande, undefined, 'Deckel zählt Vergaben des Tages, auch entzogene');
  t += 86400000;
  for (let i = 0; i < 3; i++) await step();
  assert.equal(count()['ghostnode-team'], 8);
});

test('Tagesdeckel gilt auch für Kürzel, die in JavaScript vorbelegt sind (constructor)', async () => {
  const ctx = setup();
  const rows = Array.from({ length: 30 }, (_, i) => row('did:web:p' + i + '.example', 'constructor'));
  const r = await run(ctx, [page({ fassung: 10, abzeichen: [custom('constructor', { art: 'vergabe' })], liste: rows })]);
  assert.deepEqual([r.signed, r.capped], [25, 5]);
});

test('Stundengrenze für neue Labels; Negationen gehen weiter', async () => {
  const ctx = setup();
  const list = [];
  for (let i = 0; i < 8000; i++) list.push({ seq: Date.now() - 10000 + i, neg: false, val: 'furry', cts: new Date().toISOString() });
  const store = { list, get: () => undefined };
  const out = await sync.apply([{ uri: 'at://x', val: 'furry', neg: false }, { uri: 'at://x', val: 'dj', neg: true }], { store, defs: ctx.defs, sign: () => {}, sleep: async () => {} });
  assert.deepEqual([out.signed, out.pending], [1, 1]);
});

test('veröffentlichte Werte: nur gültige Antwort zählt', async () => {
  const ok = async (u) => { assert.match(u, /collection=app\.bsky\.labeler\.service/); assert.ok(u.includes(encodeURIComponent(SRC))); return new Response(JSON.stringify({ value: { policies: { labelValues: ['dj'] } } })); };
  assert.deepEqual(await publishedValues('http://127.0.0.1:1/xrpc/com.atproto.repo.getRecord', SRC, ok)(), new Set(['dj']));
  for (const f of [async () => new Response('', { status: 400 }), async () => new Response('{}'), async () => { throw new Error('x'); }]) assert.equal(await publishedValues('http://127.0.0.1:1/', SRC, f)(), null);
});

const { SeitMemory } = require('../store');
const fs = require('node:fs');
const path = require('node:path');
const one = (soll, seit) => [page({ liste: [row(DID, 'furry', soll, seit)] })];

test('zurückgespielte Webseite: Widerrufenes kommt nicht wieder; neu wählen und abwählen geht', async () => {
  const ctx = setup();
  await run(ctx, one('an', 100));
  await run(ctx, one('aus', 200));
  let r = await run(ctx, one('an', 100));                 // alter Stand: „an“ von vor dem Widerruf
  assert.deepEqual([r.stale, r.signed, active(ctx)], [1, 0, []]);
  r = await run(ctx, one('an', 200));                     // gleich alt reicht nicht
  assert.deepEqual([r.stale, r.signed], [1, 0]);
  await run(ctx, one('an', 300));                         // neu gewählt
  assert.deepEqual(active(ctx), ['furry']);
  await run(ctx, one('aus', 400));
  assert.deepEqual(active(ctx), []);
  await run(ctx, one('an', 500));
  assert.deepEqual(active(ctx), ['furry']);
});

test('„aus“ mit älterem „seit“ entzieht trotzdem und sperrt auch das weggefallene „an“', async () => {
  const ctx = setup();
  await run(ctx, one('an', 900));
  await run(ctx, one('aus', 50));
  assert.deepEqual(active(ctx), []);
  const r = await run(ctx, one('an', 900));
  assert.deepEqual([r.stale, r.signed], [1, 0]);
  await run(ctx, one('an', 901));
  assert.deepEqual(active(ctx), ['furry']);
});

test('„seit“ wird nie mit der Signierzeit verglichen', async () => {
  const ctx = setup({ now: () => Date.parse('2030-01-01T00:00:00Z') });
  await run(ctx, one('an', 1));
  await run(ctx, one('aus', 2));
  await run(ctx, one('an', 3));
  assert.deepEqual(active(ctx), ['furry']);
});

test('Neustart, halbe letzte Zeile und Backup-Rückspiel des Dienst-Speichers', async () => {
  let ctx = setup();
  const dir = ctx.dir, file = path.join(dir, 'labels.jsonl'), mem = path.join(dir, 'ruecknahmen.json');
  await run(ctx, one('an', 100));
  const backup = fs.readFileSync(file);                   // Stand vor dem Widerruf (noch ohne Merkdatei)
  await run(ctx, one('aus', 200));
  ctx.store.close(); ctx = setup({ dir });                // Neustart: Merkung bleibt
  assert.equal(ctx.memory.get(sync.profileUri(DID), 'furry'), 200);
  assert.equal((await run(ctx, one('an', 100))).stale, 1);
  // Absturz beim Schreiben der Negation: Merkung steht schon, halbe Zeile wird abgeschnitten, alter „an“-Stand entzieht
  ctx.store.close(); fs.writeFileSync(file, Buffer.concat([backup, Buffer.from('{"seq":99999999999999,"ur')])); ctx = setup({ dir });
  assert.deepEqual(active(ctx), ['furry']);
  let r = await run(ctx, one('an', 100));
  assert.deepEqual([r.stale, r.signed, active(ctx)], [1, 1, []]);
  // Speicher samt Merkdatei zurückgespielt (älter): die „aus“-Zeile der Webseite stellt beides wieder her
  ctx.store.close(); fs.writeFileSync(file, backup); fs.rmSync(mem); ctx = setup({ dir });
  await run(ctx, one('aus', 200));
  assert.deepEqual(active(ctx), []);
  assert.equal((await run(ctx, one('an', 100))).stale, 1);
  // halb geschriebene Merkdatei (nur .neu) stört nicht
  fs.writeFileSync(mem + '.neu', '{"aus":[');
  assert.equal(new SeitMemory(mem, ctx.store).get(sync.profileUri(DID), 'furry'), 200);
});

test('Merkdatei beschädigt, leer oder weg: Start klappt, Widerrufe kommen aus dem Protokoll', async () => {
  let ctx = setup();
  const dir = ctx.dir, mem = path.join(dir, 'ruecknahmen.json');
  await run(ctx, one('an', 100)); await run(ctx, one('aus', 200));
  for (const kaputt of ['{"aus":[', '', '\0\0\0', '{"aus":[["x","y"]]}', '[]', null]) {
    ctx.store.close();
    if (kaputt === null) fs.rmSync(mem); else fs.writeFileSync(mem, kaputt);
    ctx = setup({ dir });
    const r = await run(ctx, one('an', 100));
    assert.deepEqual([r.stale, r.signed, active(ctx)], [1, 0, []], String(kaputt));
    assert.deepEqual(JSON.parse(fs.readFileSync(mem, 'utf8')).aus, [[sync.profileUri(DID) + ' furry', 200]]);
    assert.equal(fs.statSync(mem).mode & 0o777, 0o600);
  }
  // auch nach einem Schlüsselwechsel (Negation neu signiert)
  const { loadKey } = require('../sign');
  const { makeSigner } = require('../labeler');
  assert.equal(makeSigner(ctx.store, loadKey('11'.repeat(32))).resign(), 1);
  assert.equal(new SeitMemory(path.join(dir, 'neu.json'), { list: [ctx.store.list.at(-1)] }).get(sync.profileUri(DID), 'furry'), 200);
});

test('Merkdatei nicht speicherbar: Entzüge gehen, neue Abzeichen nicht; danach wird nachgeholt', async () => {
  const ctx = setup(), mem = path.join(ctx.dir, 'ruecknahmen.json');
  await run(ctx, one('an', 100));
  fs.mkdirSync(mem + '.neu');
  const both = [page({ liste: [row(DID, 'furry', 'aus', 200), row(did('c'), 'dj', 'an', 5)] })];
  await assert.rejects(run(ctx, both), /nur Entzüge/);
  assert.deepEqual(active(ctx), []);
  assert.equal(ctx.store.get(sync.profileUri(did('c')), 'dj'), undefined);
  await assert.rejects(run(ctx, both), /nur Entzüge/);         // bleibt ein Fehler, solange nichts gespeichert ist
  fs.rmdirSync(mem + '.neu');
  await run(ctx, both);
  assert.deepEqual(active(ctx), ['dj']);
  assert.equal(JSON.parse(fs.readFileSync(mem, 'utf8')).aus[0][1], 200);
});

test('Schlüsselwechsel behält „seit“', async () => {
  const ctx = setup();
  await run(ctx, one('an', 700));
  const { loadKey } = require('../sign');
  const { makeSigner } = require('../labeler');
  assert.equal(makeSigner(ctx.store, loadKey('11'.repeat(32))).resign(), 1);
  assert.equal(ctx.store.get(sync.profileUri(DID), 'furry').seit, 700);
});
