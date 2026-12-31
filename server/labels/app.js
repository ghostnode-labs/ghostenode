// SPDX-License-Identifier: AGPL-3.0-only
// GhostLabels – eigener Labeler: zwei lesende Endpunkte auf 127.0.0.1, Soll-Stand von der Webseite. Kein schreibender Endpunkt.
'use strict';
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { loadKey } = require('./sign');
const { LabelStore, SeitMemory } = require('./store');
const { Definitions } = require('./defs');
const { makeSigner, toLabel } = require('./labeler');
const { createStream } = require('./ws');
const sync = require('./sync');
const VERSION = require('./package.json').version;

const json = (res, code, body) => {
  res.writeHead(code, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store', 'Access-Control-Allow-Origin': '*', 'X-Content-Type-Options': 'nosniff' });
  res.end(JSON.stringify(body));
};
const jsonLabel = (r) => { const l = toLabel(r); l.sig = { $bytes: l.sig.toString('base64').replace(/=+$/, '') }; return l; };

function queryLabels(store, params) {
  const patterns = params.getAll('uriPatterns'), sources = params.getAll('sources');
  const limit = params.has('limit') ? Number(params.get('limit')) : 50;
  const cursor = params.get('cursor') || '0';
  if (!patterns.length || patterns.length > 100 || sources.length > 100) return null;
  if (!Number.isInteger(limit) || limit < 1 || limit > 250 || !/^\d{1,15}$/.test(cursor)) return null;
  if (patterns.some((p) => p.length > 500 || p.slice(0, -1).includes('*'))) return null;
  const labels = [];
  let last = null;
  if (!sources.length || sources.includes(store.src)) {
    for (let i = store.indexAfter(Number(cursor)); i < store.list.length && labels.length < limit; i++) {
      const r = store.list[i];
      if (!store.isLatest(r)) continue;
      if (!patterns.some((p) => (p.endsWith('*') ? r.uri.startsWith(p.slice(0, -1)) : r.uri === p))) continue;
      labels.push(jsonLabel(r)); last = r.seq;
    }
  }
  return last === null ? { labels } : { cursor: String(last), labels };
}

function createServer(store, streamOptions) {
  const stream = createStream(store, streamOptions);
  const server = http.createServer({ maxHeaderSize: 8192 }, (req, res) => {
    let url;
    try { url = new URL(req.url, 'http://local'); } catch { return json(res, 400, { error: 'InvalidRequest' }); }
    const p = url.pathname;
    if (p !== '/xrpc/_health' && p !== '/xrpc/com.atproto.label.queryLabels' && p !== '/xrpc/com.atproto.label.subscribeLabels') return json(res, 404, { error: 'NotFound' });
    if (req.method !== 'GET' && req.method !== 'HEAD') return json(res, 405, { error: 'MethodNotAllowed' });
    if (p === '/xrpc/_health') return json(res, 200, { version: 'ghostnode-labels/' + VERSION });
    if (p === '/xrpc/com.atproto.label.subscribeLabels') return json(res, 426, { error: 'UpgradeRequired' });
    const out = queryLabels(store, url.searchParams);
    return out ? json(res, 200, out) : json(res, 400, { error: 'InvalidRequest', message: 'uriPatterns/limit/cursor' });
  });
  server.headersTimeout = 10000; server.requestTimeout = 15000; server.maxConnections = 300;
  server.on('upgrade', (req, socket, head) => { if (head.length) socket.destroy(); else stream.upgrade(req, socket); });
  server.on('clientError', (e, socket) => socket.destroy());
  return { server, stream };
}

// Veröffentlichte Werte aus dem Datensatz des eigenen Kontos (öffentliches Lesen am eigenen PDS, ohne Anmeldung)
function publishedValues(url, did, fetchImpl = fetch) {
  return async () => {
    try {
      const u = new URL(url);
      u.search = new URLSearchParams({ repo: did, collection: 'app.bsky.labeler.service', rkey: 'self' }).toString();
      const res = await fetchImpl(u.href, { redirect: 'error', signal: AbortSignal.timeout(10000) });
      if (res.status !== 200) return null;
      const v = (await res.json()).value.policies.labelValues;
      return Array.isArray(v) ? new Set(v) : null;
    } catch { return null; }
  };
}

function writeState(file, state) {
  try { fs.writeFileSync(file + '.neu', JSON.stringify(state) + '\n', { mode: 0o600 }); fs.renameSync(file + '.neu', file); } catch (e) { console.warn('[labels] Zustand nicht geschrieben:', e.code || e.message); }
}

// Ein Abgleich: holen → Definitionen → Unterschiede → signieren. Wirft, wenn die Antwort nicht brauchbar ist.
async function cycle({ fetchDesired, published, store, defs, memory, signer, sleep, now }) {
  const want = await fetchDesired();
  const rejected = defs.merge(want.fassung, want.abzeichen);
  for (const r of rejected) console.warn(`[labels] Definition abgelehnt: ${r.val} (${r.why})`);
  const pub = await published();
  const { todo, marks, held, unknown, stale } = sync.diff(store, defs, pub, want.liste, memory);
  // Merkung nicht speicherbar (Platte voll): Entzüge gehen trotzdem (ihr „seit“ steht auch im Protokoll), neue Abzeichen nicht
  let memoryError = null;
  try { memory.raise(marks); } catch (e) { memoryError = e; }
  const done = await sync.apply(memoryError ? todo.filter((t) => t.neg) : todo, { store, defs, sign: (t) => signer.sign(t), sleep, now });
  if (memoryError) throw new Error('Merkdatei der Rücknahmen nicht gespeichert (' + (memoryError.code || memoryError.message) + ') – nur Entzüge ausgeführt');
  return { rejected: rejected.length, held, unknown, stale, ...done };
}

function credential(name) {
  const dir = process.env.CREDENTIALS_DIRECTORY;
  if (!dir) throw new Error('CREDENTIALS_DIRECTORY fehlt (Start nur über systemd)');
  return fs.readFileSync(path.join(dir, name), 'utf8');
}

function main() {
  const env = process.env;
  const did = env.LABELS_DID || '';
  if (!sync.DID_RE.test(did)) throw new Error('LABELS_DID fehlt oder ist ungültig');
  const secret = (credential('env').match(/^LABELS_SYNC_SECRET='([0-9a-f]{64})'$/m) || [])[1];
  if (!secret) throw new Error('LABELS_SYNC_SECRET fehlt');
  const key = loadKey(credential('key'));
  const data = env.LABELS_DATA || '/var/lib/ghostnode-labels';
  const store = new LabelStore(path.join(data, 'labels.jsonl'), did);
  const defs = new Definitions(path.join(data, 'definitionen.json'));
  const memory = new SeitMemory(path.join(data, 'ruecknahmen.json'), store);
  const signer = makeSigner(store, key);
  const n = signer.resign();
  if (n) console.warn(`[labels] ${n} Labels mit dem neuen Schlüssel signiert`);

  const port = Number(env.LABELS_PORT || 18200);
  const { server } = createServer(store);
  server.listen(port, '127.0.0.1', () => console.log(`[labels] hört auf 127.0.0.1:${port}`));

  if (!env.LABELS_SYNC_URL || !env.LABELS_SYNC_URL.startsWith('https://')) throw new Error('LABELS_SYNC_URL (https) fehlt');
  const published = publishedValues(env.LABELS_RECORD_URL || 'http://127.0.0.1:18180/xrpc/com.atproto.repo.getRecord', did);
  const stateFile = path.join(data, 'abgleich.json');
  const base = Math.max(10, Number(env.LABELS_SYNC_SECONDS) || 10) * 1000;
  let wait = base, lastOk = 0, stale = 0;
  const run = async () => {
    try {
      const r = await cycle({ fetchDesired: () => sync.fetchDesired(env.LABELS_SYNC_URL, secret), published, store, defs, memory, signer });
      if (r.stale !== stale && r.stale) console.warn(`[labels] ${r.stale} veraltete „an“-Zeilen abgelehnt (Stand der Webseite zurückgespielt?)`);   // nur die Zahl
      stale = r.stale;
      lastOk = Date.now(); wait = base;
      writeState(stateFile, { ok: true, zeit: lastOk, ...r });
    } catch (e) {
      const msg = String(e.message || e).slice(0, 200);
      wait = Math.min(wait * 2, 300000);
      console.warn('[labels] Abgleich fehlgeschlagen, nichts geändert:', msg);
      writeState(stateFile, { ok: false, zeit: Date.now(), zuletzt: lastOk, fehler: msg });
    }
    setTimeout(run, wait);
  };
  run();
  for (const s of ['SIGTERM', 'SIGINT']) process.on(s, () => process.exit(0));
}

if (require.main === module) {
  try { main(); } catch (e) { console.error('[labels]', e.message); process.exit(1); }
}

module.exports = { createServer, queryLabels, publishedValues, cycle, jsonLabel };
