'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const net = require('node:net');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { createServer } = require('../app');
const { verifyLabel } = require('../sign');
const { ipGroup } = require('../ws');
const { setup, connect, DID, did, SRC } = require('./helpers');

const uri = (d) => `at://${d}/app.bsky.actor.profile/self`;
async function start(t, opts, ctxOpts) {
  const ctx = setup(ctxOpts);
  const { server, stream } = createServer(ctx.store, opts);
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const port = server.address().port;
  t.after(() => { stream.closeAll(); server.closeAllConnections(); server.close(); });
  return { ...ctx, server, stream, port, base: 'http://127.0.0.1:' + port };
}
const seqs = (c) => c.messages.map((m) => m[1].seq);
const labelsOf = (c) => c.messages.map((m) => m[1].labels[0]);

test('nur zwei lesende Endpunkte und _health; nichts Schreibendes', async (t) => {
  const s = await start(t);
  assert.equal((await fetch(s.base + '/xrpc/_health')).status, 200);
  for (const p of ['/', '/xrpc/', '/xrpc/com.atproto.moderation.createReport', '/xrpc/tools.ozone.moderation.emitEvent', '/labels.jsonl', '/xrpc/_health/../x']) assert.equal((await fetch(s.base + p)).status, 404, p);
  for (const method of ['POST', 'PUT', 'DELETE']) {
    assert.equal((await fetch(s.base + '/xrpc/com.atproto.label.queryLabels?uriPatterns=*', { method })).status, 405);
    assert.equal((await fetch(s.base + '/xrpc/com.atproto.label.createLabel', { method })).status, 404);
  }
  assert.equal((await fetch(s.base + '/xrpc/com.atproto.label.subscribeLabels')).status, 426);
  assert.equal(s.store.list.length, 0);
});

test('queryLabels: Muster, Quelle, Seiten, Signatur, Grenzen', async (t) => {
  const s = await start(t);
  for (const c of 'bcd') s.signer.sign({ uri: uri(did(c)), val: 'furry' });
  s.signer.sign({ uri: uri(did('b')), val: 'furry', neg: true });
  const q = async (p) => { const r = await fetch(s.base + '/xrpc/com.atproto.label.queryLabels?' + p); return { status: r.status, ...(await r.json()) }; };
  const all = await q('uriPatterns=*');
  assert.equal(all.labels.length, 3);
  for (const l of all.labels) assert.ok(verifyLabel(s.key.didKey, l, Buffer.from(l.sig.$bytes, 'base64')));
  assert.equal((await q('uriPatterns=' + encodeURIComponent(uri(did('c'))))).labels.length, 1);
  assert.equal((await q('uriPatterns=' + encodeURIComponent('at://' + did('b') + '/*'))).labels[0].neg, true);
  assert.equal((await q('uriPatterns=*&sources=' + did('z'))).labels.length, 0);
  assert.equal((await q('uriPatterns=*&sources=' + SRC)).labels.length, 3);
  const p1 = await q('uriPatterns=*&limit=2');
  const p2 = await q('uriPatterns=*&limit=2&cursor=' + p1.cursor);
  assert.equal(p1.labels.length + p2.labels.length, 3);
  for (const bad of ['', 'uriPatterns=*&limit=0', 'uriPatterns=*&limit=251', 'uriPatterns=*&limit=x', 'uriPatterns=a*b', 'uriPatterns=*&cursor=-1']) assert.equal((await q(bad)).status, 400, bad);
});

test('Strom: ohne Cursor nur Neues, cursor=0 alles (verdichtet), Echtzeit, Rahmen', async (t) => {
  const s = await start(t);
  s.signer.sign({ uri: uri(DID), val: 'furry' });
  s.signer.sign({ uri: uri(DID), val: 'dj' });
  s.signer.sign({ uri: uri(DID), val: 'furry', neg: true });
  const live = await connect(s.port);
  const all = await connect(s.port, { query: '?cursor=0' });
  assert.equal(live.status, 101);
  await all.wait((c) => c.messages.length === 2);
  assert.deepEqual(labelsOf(all).map((l) => [l.val, !!l.neg]), [['dj', false], ['furry', true]]);
  assert.deepEqual(all.messages[0][0], { op: 1, t: '#labels' });
  assert.equal(live.messages.length, 0);
  s.signer.sign({ uri: uri(DID), val: 'artist' });
  await all.wait((c) => c.messages.length === 3); await live.wait((c) => c.messages.length === 1);
  assert.deepEqual(seqs(all), [...seqs(all)].sort((a, b) => a - b));
  const l = labelsOf(live)[0];
  assert.equal(l.ver, 1); assert.equal(l.src, SRC); assert.equal(l.neg, undefined);
  assert.ok(verifyLabel(s.key.didKey, l, l.sig));
  const resume = await connect(s.port, { query: '?cursor=' + seqs(all)[1] });
  await resume.wait((c) => c.messages.length === 1);
  assert.equal(labelsOf(resume)[0].val, 'artist');
});

test('FutureCursor; Cursor zwischen letztem seq und jetzt (nach Rückspiel) hängt nicht', async (t) => {
  const s = await start(t);
  const f = await connect(s.port, { query: '?cursor=999999999999999' });
  await f.wait((c) => c.closed);
  assert.deepEqual(f.messages[0], [{ op: -1 }, { error: 'FutureCursor', message: 'Cursor in the future.' }]);
  const r = await connect(s.port, { query: '?cursor=' + (Date.now() - 1000) });
  await new Promise((x) => setTimeout(x, 100));
  assert.equal(r.closed, false); assert.equal(r.messages.length, 0);
});

test('falsche Upgrade-Anfragen', async (t) => {
  const s = await start(t);
  const code = async (o) => (await connect(s.port, o)).status;
  assert.equal(await code({ method: 'POST' }), 405);
  assert.equal(await code({ drop: ['Sec-WebSocket-Key'] }), 400);
  assert.equal(await code({ headers: { 'Sec-WebSocket-Key': 'kurz' } }), 400);
  assert.equal(await code({ headers: { Upgrade: 'h2c' } }), 400);
  assert.equal(await code({ headers: { 'Sec-WebSocket-Version': '8' } }), 426);
  assert.equal(await code({ query: '?cursor=abc' }), 400);
  assert.equal(await code({ query: '?cursor=-1' }), 400);
  const other = await new Promise((resolve) => {
    const req = http.request({ port: s.port, host: '127.0.0.1', path: '/xrpc/_health', headers: { Connection: 'Upgrade', Upgrade: 'websocket' } });
    req.on('response', (res) => resolve(res.statusCode)); req.on('error', () => resolve(0)); req.end();
  });
  assert.equal(other, 404);
});

test('abgelehnte Verbindungen bleiben nicht offen, auch wenn die Gegenseite nicht schließt', async (t) => {
  const s = await start(t);
  const sock = net.connect({ port: s.port, host: '127.0.0.1', allowHalfOpen: true });
  t.after(() => sock.destroy());
  sock.on('error', () => {}); sock.resume();
  sock.write('GET /anders HTTP/1.1\r\nHost: x\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n');
  await new Promise((r) => sock.on('end', r));
  await new Promise((r) => setTimeout(r, 50));
  assert.equal(await new Promise((r) => s.server.getConnections((e, n) => r(n))), 0);
});

test('Riesenrahmen, reservierte und zerstückelte Rahmen: Trennung ohne Speicherwachstum', async (t) => {
  const s = await start(t);
  for (const raw of [[0x89, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff], [0x82, 0xff, 0, 0, 0, 0, 0x7f, 0xff, 0xff, 0xff], [0x09, 0x80, 1, 2, 3, 4], [0x00, 0x80, 1, 2, 3, 4], [0x81, 0xfe, 0xff, 0xff]]) {
    const c = await connect(s.port); c.sock.write(Buffer.from(raw)); await c.wait((x) => x.closed);
  }
  const c = await connect(s.port);
  c.sock.write(Buffer.from([0x89]));   // halber Rahmen: wartet nur, Rest folgt byteweise
  for (const b of [0x82, 0, 0, 0, 0, 0x68, 0x69]) { await new Promise((r) => setTimeout(r, 5)); c.sock.write(Buffer.from([b])); }
  await c.wait((x) => x.control.some((y) => y.op === 10 && y.p.toString() === 'hi'));
  c.sock.destroy();
  await new Promise((r) => setTimeout(r, 50));
  assert.equal(s.stream.clients.size, 0);
});

test('Ping/Pong, Schließen, Daten und unmaskierte Rahmen beenden', async (t) => {
  const s = await start(t, { pingMs: 60 });
  const a = await connect(s.port);
  a.send(9, Buffer.from('hi'));
  await a.wait((c) => c.control.some((x) => x.op === 10 && x.p.toString() === 'hi'));
  await a.wait((c) => c.closed);   // antwortet nicht auf unsere Pings
  assert.ok(a.control.some((x) => x.op === 9));
  const b = await connect(s.port); b.send(8); await b.wait((c) => c.closed);
  const c2 = await connect(s.port); c2.send(1, Buffer.from('x')); await c2.wait((c) => c.closed);
  assert.equal(c2.control.find((x) => x.op === 8).p.readUInt16BE(0), 1003);
  const d = await connect(s.port); d.send(9, Buffer.from('x'), false); await d.wait((c) => c.closed);
  assert.equal(s.stream.clients.size, 0);
});

test('Grenzen je IP und gesamt', async (t) => {
  const s = await start(t, { perIp: 2, total: 3 });
  const from = (ip) => connect(s.port, { headers: { 'X-Forwarded-For': ip } });
  const a = await from('192.0.2.1'); await from('192.0.2.1');
  assert.equal((await from('192.0.2.1')).status, 429);
  assert.equal((await from('192.0.2.2')).status, 101);
  assert.equal((await from('192.0.2.3')).status, 429);
  a.sock.destroy();
  await new Promise((r) => setTimeout(r, 100));
  assert.equal((await from('192.0.2.3')).status, 101);
  assert.equal(ipGroup('::ffff:192.0.2.1'), '192.0.2.1');
  assert.equal(ipGroup('2001:db8:1:2:3:4:5:6'), ipGroup('2001:0db8:0001:0002::9'));
});

test('langsame Leser werden getrennt', async (t) => {
  const s = await start(t, { maxBuffer: 2000, drainMs: 200 });
  const slow = await connect(s.port);
  slow.sock.pause();
  for (let i = 0; i < 20000 && s.stream.clients.size; i++) {
    s.signer.sign({ uri: uri('did:web:n' + i + '.example'), val: 'furry' });
    if (i % 200 === 0) await new Promise((r) => setImmediate(r));
  }
  await new Promise((r) => setTimeout(r, 400));
  assert.equal(s.stream.clients.size, 0);
  slow.sock.destroy();
});

test('Dienst startet nur mit systemd-Credentials, hört nur auf 127.0.0.1', () => {
  const app = path.join(__dirname, '..', 'app.js');
  const r = spawnSync(process.execPath, [app], { env: { LABELS_DID: SRC, LABELS_KEY: '11'.repeat(32) }, encoding: 'utf8', timeout: 5000 });
  assert.equal(r.status, 1); assert.match(r.stderr, /CREDENTIALS_DIRECTORY/);
  assert.match(fs.readFileSync(app, 'utf8'), /server\.listen\(port, '127\.0\.0\.1'/);
});
