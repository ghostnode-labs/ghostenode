// SPDX-License-Identifier: AGPL-3.0-only
// Abgleich mit der Webseite (labelsync.php, siehe SYNC.md): Soll-Stand holen, streng prüfen, nur Unterschiede signieren.
// Kaputte, leere oder unvollständige Antworten ändern nichts; fehlende Zeilen bedeuten nie „entfernen“.
'use strict';
const crypto = require('node:crypto');

const MAX_BODY = 256 * 1024, MAX_PAGES = 200, MAX_PAGE_ROWS = 500, TIMEOUT_MS = 10000;
const DID_RE = /^did:(plc:[a-z2-7]{24}|web:[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)$/;
const CAPS = new Map([['ghostnode-team', 5]]), CAP_GRANT = 25; // neue Vergaben je Wert und Tag (UTC)
const PER_HOUR = 9500, PER_HOUR_NEW = 8000, PER_DAY_NEW = 80000; // unter den Grenzen der AppView (10.000/h, 100.000/Tag)
const BATCH = 40, PAUSE_MS = 250;                              // höchstens 4 je Sekunde

const hmac = (keyHex, text) => crypto.createHmac('sha256', Buffer.from(keyHex, 'hex')).update(text).digest('hex');
const sha256 = (b) => crypto.createHash('sha256').update(b).digest('hex');
const requestString = (path, query, ts, nonce) => ['GNLS1-REQ', 'GET', path, query, ts, nonce].join('\n');
const responseString = (nonce, body) => ['GNLS1-RES', nonce, sha256(body)].join('\n');
const signRequest = (secret, path, query, ts, nonce) => hmac(secret, requestString(path, query, ts, nonce));
const signResponse = (secret, nonce, body) => hmac(secret, responseString(nonce, body));

function same(a, b) {
  const x = Buffer.from(String(a)), y = Buffer.from(String(b));
  return x.length === y.length && crypto.timingSafeEqual(x, y);
}

async function readLimited(res) {
  const parts = []; let n = 0;
  for await (const chunk of res.body) {
    n += chunk.length;
    if (n > MAX_BODY) throw new Error('Antwort zu groß');
    parts.push(chunk);
  }
  return Buffer.concat(parts);
}

function parsePage(body) {
  const j = JSON.parse(body.toString('utf8'));
  if (!j || j.ok !== true || j.v !== 1 || typeof j.vollstaendig !== 'boolean' || !Number.isSafeInteger(j.stand)
    || !Number.isSafeInteger(j.fassung) || j.fassung < 0 || !Array.isArray(j.liste) || j.liste.length > MAX_PAGE_ROWS) throw new Error('Antwortformat');
  if (!j.vollstaendig && !(typeof j.weiter === 'string' && /^[A-Za-z0-9_-]{1,400}$/.test(j.weiter))) throw new Error('Fortsetzung fehlt');
  for (const r of j.liste) {
    if (!r || typeof r.did !== 'string' || !DID_RE.test(r.did) || typeof r.val !== 'string' || r.val.length > 64
      || (r.soll !== 'an' && r.soll !== 'aus') || !Number.isSafeInteger(r.seit) || r.seit <= 0) throw new Error('Zeile ungültig');
  }
  return j;
}

// Alle Seiten holen; wirft bei jedem Fehler – dann wird gar nichts angewendet
async function fetchDesired(url, secret, { fetchImpl = fetch, now = Date.now } = {}) {
  const u = new URL(url);
  let cursor = '', fassung = null, defs = null;
  const rows = [], seen = new Set(), cursors = new Set();
  for (let page = 0; page < MAX_PAGES; page++) {
    u.search = cursor ? '?nach=' + cursor : '';
    const ts = String(Math.floor(now() / 1000)), nonce = crypto.randomBytes(16).toString('hex');
    const res = await fetchImpl(u.href, {
      method: 'GET', redirect: 'error', signal: AbortSignal.timeout(TIMEOUT_MS),
      headers: { 'X-GN-Labels-Zeit': ts, 'X-GN-Labels-Nonce': nonce, 'X-GN-Labels-Signatur': signRequest(secret, u.pathname, u.search.slice(1), ts, nonce) },
    });
    if (res.status !== 200) throw new Error('HTTP ' + res.status);
    const body = await readLimited(res);
    if (!same(res.headers.get('x-gn-labels-signatur') || '', signResponse(secret, nonce, body))) throw new Error('Signatur der Antwort falsch');
    const j = parsePage(body);
    if (fassung === null) {
      fassung = j.fassung;
      if (!Array.isArray(j.abzeichen) || j.abzeichen.length > 200) throw new Error('Definitionen fehlen');
      defs = j.abzeichen;
    } else if (j.fassung !== fassung) throw new Error('Fassung während des Abrufs geändert');
    for (const r of j.liste) {
      const k = r.did + ' ' + r.val;
      if (seen.has(k)) throw new Error('Zeile doppelt');
      seen.add(k); rows.push({ did: r.did, val: r.val, soll: r.soll, seit: r.seit });
    }
    if (j.vollstaendig) return { fassung, abzeichen: defs, liste: rows };
    if (cursors.has(j.weiter)) throw new Error('Fortsetzung wiederholt sich');
    cursors.add(j.weiter); cursor = j.weiter;
  }
  throw new Error('zu viele Seiten');
}

const profileUri = (did) => `at://${did}/app.bsky.actor.profile/self`;

// Unterschiede zum Protokoll; Entzüge zuerst. published = Set der im Datensatz veröffentlichten Werte.
// „seit“ wird nur mit „seit“ verglichen, nie mit der Signierzeit. Ein „aus“ entzieht immer (auch ein älteres); was dabei wegfällt, wird
// als marks zurückgegeben – der Aufrufer speichert sie VOR dem Signieren. Ein „an“ zählt nur, wenn es neuer ist als jede Rücknahme des Paars.
function diff(store, defs, published, rows, memory) {
  const off = [], on = [], marks = []; let held = 0, unknown = 0, stale = 0;
  for (const r of rows) {
    const uri = profileUri(r.did), cur = store.get(uri, r.val);
    const mark = Math.max(r.soll === 'aus' ? r.seit : 0, memory.get(uri, r.val), (r.soll === 'aus' && cur && !cur.neg && cur.seit) || 0);
    if (r.soll === 'aus') marks.push([uri, r.val, mark]);
    const d = defs.get(r.val);
    if (!d) { unknown++; continue; }
    if (r.soll === 'aus') {
      if (!cur || !cur.neg) off.push({ uri, val: r.val, neg: true, seit: mark });   // auch nach Rückspiel: verlorene Negationen nachholen
    } else if (r.seit <= memory.get(uri, r.val)) {
      stale++;                                                          // veralteter Stand der Webseite: nie (wieder) signieren
      if (cur && !cur.neg) off.push({ uri, val: r.val, neg: true, seit: mark });
    } else if (!cur || cur.neg) {
      if (d.zustand !== 'aktiv') continue;                             // stillgelegt: keine neuen Vergaben
      if (!published || !published.has(r.val)) { held++; continue; }   // erst die Definition, dann das Abzeichen
      on.push({ uri, val: r.val, neg: false, seit: r.seit });
    }
  }
  return { todo: [...off, ...on], marks, held, unknown, stale };
}

// Zähler aus dem Protokoll (überlebt Neustarts); Neu-Signaturen nach Schlüsselwechsel (re) zählen nicht
function counters(store, now) {
  const day = new Date(now).toISOString().slice(0, 10);
  const c = { hour: 0, hourNew: 0, dayNew: 0, perVal: Object.create(null) };   // ohne Prototyp: „constructor“ ist ein gültiges Kürzel
  for (let i = store.list.length - 1; i >= 0; i--) {
    const r = store.list[i];
    if (r.seq < now - 86400000) break;
    if (r.re) continue;
    const inHour = r.seq > now - 3600000;
    if (inHour) c.hour++;
    if (r.neg) continue;
    if (inHour) c.hourNew++;
    c.dayNew++;
    if (r.cts.slice(0, 10) === day) c.perVal[r.val] = (c.perVal[r.val] || 0) + 1;
  }
  return c;
}

async function apply(todo, { store, defs, sign, now = Date.now, sleep = (ms) => new Promise((r) => setTimeout(r, ms)) }) {
  const c = counters(store, now());
  const out = { signed: 0, capped: 0, pending: 0 };
  for (const t of todo) {
    if (out.signed >= BATCH || c.hour >= PER_HOUR) { out.pending++; continue; }
    if (!t.neg) {
      if (c.hourNew >= PER_HOUR_NEW || c.dayNew >= PER_DAY_NEW) { out.pending++; continue; }
      const cap = defs.get(t.val).art === 'vergabe' ? (CAPS.get(t.val) || CAP_GRANT) : Infinity;
      if ((c.perVal[t.val] || 0) >= cap) { out.capped++; continue; }
    }
    if (out.signed) await sleep(PAUSE_MS);
    sign(t);
    out.signed++; c.hour++;
    if (!t.neg) { c.hourNew++; c.dayNew++; c.perVal[t.val] = (c.perVal[t.val] || 0) + 1; }
  }
  return out;
}

module.exports = { fetchDesired, parsePage, diff, apply, counters, profileUri, signRequest, signResponse, requestString, responseString, DID_RE, MAX_BODY };
