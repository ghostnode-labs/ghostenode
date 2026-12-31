// SPDX-License-Identifier: AGPL-3.0-only
// Nur anhängende Label-Datei (eine JSON-Zeile je Label), mit fsync. Eine halbe letzte Zeile (Absturz beim Schreiben) wird
// abgeschnitten; jeder andere Schaden bricht den Start ab (nie raten, nie stillschweigend Labels verlieren).
'use strict';
const fs = require('node:fs');
const path = require('node:path');

const key = (uri, val) => uri + ' ' + val;

class LabelStore {
  constructor(file, src, now = Date.now) {
    this.file = file; this.src = src; this.now = now;
    this.list = [];                 // alle Zeilen, seq streng steigend
    this.latest = new Map();        // (uri,val) → letzte Zeile
    this.lastSeq = 0;
    this.dirty = false;             // Rest eines gescheiterten Schreibens liegt noch am Dateiende
    this.listeners = new Set();
    this.#load();
  }

  #load() {
    fs.mkdirSync(path.dirname(this.file), { recursive: true, mode: 0o700 });
    this.fd = fs.openSync(this.file, fs.constants.O_RDWR | fs.constants.O_CREAT | fs.constants.O_APPEND, 0o600);
    let data = fs.readFileSync(this.file);
    const end = data.lastIndexOf(0x0a) + 1;
    let keep = end;
    // Nach Stromausfall kann auch eine „ganze“ letzte Zeile nur aus Nullbytes bestehen
    if (end > 0) {
      const prev = data.lastIndexOf(0x0a, end - 2) + 1;
      if (data.subarray(prev, end - 1).every((b) => b === 0)) keep = prev;
    }
    if (keep !== data.length) {
      console.warn(`[labels] unvollständiges Dateiende abgeschnitten (${data.length - keep} Byte)`);
      fs.ftruncateSync(this.fd, keep); fs.fsyncSync(this.fd);
      data = data.subarray(0, keep);
    }
    this.size = keep;
    const lines = data.toString('utf8').split('\n');
    lines.pop();
    lines.forEach((line, i) => {
      let r;
      try { r = JSON.parse(line); } catch { throw new Error(`Label-Datei beschädigt (Zeile ${i + 1}) – aus dem Backup zurückholen`); }
      if (!Number.isSafeInteger(r.seq) || r.seq <= this.lastSeq || typeof r.uri !== 'string' || typeof r.val !== 'string'
        || typeof r.cts !== 'string' || typeof r.sig !== 'string') throw new Error(`Label-Datei beschädigt (Zeile ${i + 1})`);
      if (r.src !== this.src) throw new Error('Label-Datei gehört zu einer anderen Labeler-Kennung (LABELS_DID falsch?)');
      this.#index(r);
    });
  }

  #index(r) { this.list.push(r); this.latest.set(key(r.uri, r.val), r); this.lastSeq = r.seq; }

  get(uri, val) { return this.latest.get(key(uri, val)); }
  isLatest(r) { return this.latest.get(key(r.uri, r.val)) === r; }

  // Zeitbasiert: bleibt auch nach dem Zurückspielen eines alten Stands steigend
  nextSeq() { return Math.max(this.lastSeq + 1, this.now()); }

  append(rec) {
    const r = { seq: this.nextSeq(), src: this.src, ...rec };
    const buf = Buffer.from(JSON.stringify(r) + '\n', 'utf8');
    if (this.dirty) { fs.ftruncateSync(this.fd, this.size); this.dirty = false; }   // nie hinter einen halben Rest schreiben
    try {
      let off = 0;
      while (off < buf.length) off += fs.writeSync(this.fd, buf, off, buf.length - off);
      fs.fsyncSync(this.fd);
    } catch (e) {
      this.dirty = true;
      try { fs.ftruncateSync(this.fd, this.size); this.dirty = false; } catch { /* vor dem nächsten Schreiben bzw. beim Start abgeschnitten */ }
      throw e;
    }
    this.size += buf.length;
    this.#index(r);
    for (const fn of this.listeners) fn();
    return r;
  }

  // erste Position mit seq > after
  indexAfter(after) {
    let lo = 0, hi = this.list.length;
    while (lo < hi) { const m = (lo + hi) >> 1; if (this.list[m].seq > after) hi = m; else lo = m + 1; }
    return lo;
  }

  // nächstes noch gültiges Label (je Paar nur das neueste; überholte Zeilen entfallen, Negationen bleiben)
  nextAfter(after) {
    for (let i = this.indexAfter(after); i < this.list.length; i++) if (this.isLatest(this.list[i])) return this.list[i];
    return null;
  }

  onAppend(fn) { this.listeners.add(fn); return () => this.listeners.delete(fn); }
  close() { fs.closeSync(this.fd); }
}

// Je Paar dauerhaft: höchstes „seit“ einer „aus“-Zeile. Ein „an“ wird nur mit größerem „seit“ signiert – so bringt ein zurückgespielter
// Stand der Webseite nichts Widerrufenes zurück. Ganze Datei neu schreiben, fsync, dann umbenennen (Absturz: alter oder neuer Stand).
class SeitMemory {
  constructor(file) {
    this.file = file; this.map = new Map();
    let raw;
    try { raw = fs.readFileSync(file, 'utf8'); } catch (e) { if (e.code === 'ENOENT') return; throw e; }
    let j;
    try { j = JSON.parse(raw); } catch { j = null; }   // beschädigt → Start bricht ab (nie raten: Widerrufe wären vergessen)
    if (!j || !Array.isArray(j.aus) || j.aus.some((e) => !Array.isArray(e) || typeof e[0] !== 'string' || !Number.isSafeInteger(e[1]))) {
      throw new Error('Merkdatei der Rücknahmen beschädigt – aus dem Backup zurückholen');
    }
    this.map = new Map(j.aus);
  }

  get(uri, val) { return this.map.get(key(uri, val)) || 0; }

  // [[uri, val, seit], …] – nur Erhöhungen; erst gespeichert, dann gemerkt
  raise(entries) {
    const next = new Map(this.map);
    let changed = false;
    for (const [uri, val, seit] of entries) {
      if (seit > (next.get(key(uri, val)) || 0)) { next.set(key(uri, val), seit); changed = true; }
    }
    if (!changed) return;
    fs.mkdirSync(path.dirname(this.file), { recursive: true, mode: 0o700 });
    const tmp = this.file + '.neu';
    const fd = fs.openSync(tmp, 'w', 0o600);
    try { fs.writeFileSync(fd, JSON.stringify({ aus: [...next] }) + '\n'); fs.fsyncSync(fd); } finally { fs.closeSync(fd); }
    fs.renameSync(tmp, this.file);
    const dir = fs.openSync(path.dirname(this.file), 'r');
    try { fs.fsyncSync(dir); } finally { fs.closeSync(dir); }
    this.map = next;
  }
}

module.exports = { LabelStore, SeitMemory };
