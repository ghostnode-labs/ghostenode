// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostNode Social API – Zwischenspeicher in Stufen: Arbeitsspeicher (LRU) → dauerhaft (SQLite über node:sqlite, sonst JSON-Dateien,
 * wahlweise Redis/Valkey über einen kleinen eigenen RESP2-Client). Eigene Umsetzung, nur eingebaute Module.
 * Eintrag: { v: Wert, t: gespeichert (ms), exp: frisch bis (ms), keep: liegt höchstens bis (ms) }.
 * RESP nach der öffentlichen Protokollbeschreibung (redis.io/docs/latest/develop/reference/protocol-spec) – kein fremder Client-Code.
 */
const fs = require('fs');
const path = require('path');
const net = require('net');
const tls = require('tls');
const crypto = require('crypto');

function memoryStore(max = 2000) {
    const m = new Map();
    return {
        name: 'memory',
        async get(k) { const e = m.get(k); if (!e) return null; m.delete(k); m.set(k, e); return e; },
        async set(k, e) { m.delete(k); m.set(k, e); while (m.size > max) m.delete(m.keys().next().value); },
        async del(k) { m.delete(k); },
        async delPrefix(p) { let n = 0; for (const k of [...m.keys()]) if (k.startsWith(p)) { m.delete(k); n++; } return n; },
        async purge(now) { let n = 0; for (const [k, e] of [...m]) if (e.keep <= now) { m.delete(k); n++; } return n; },
        async count() { return m.size; },
        close() { m.clear(); },
    };
}

function sqliteStore(file) {
    const { DatabaseSync } = require('node:sqlite');   // Node ≥ 22.5; fehlt es, fängt createCache den Fehler und nimmt Dateien
    const db = new DatabaseSync(file);
    db.exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA busy_timeout=3000;'
        + 'CREATE TABLE IF NOT EXISTS cache (k TEXT PRIMARY KEY, v TEXT NOT NULL, t INTEGER NOT NULL, exp INTEGER NOT NULL, keep INTEGER NOT NULL) WITHOUT ROWID;'
        + 'CREATE INDEX IF NOT EXISTS cache_keep ON cache (keep);');
    const q = {
        get: db.prepare('SELECT v, t, exp, keep FROM cache WHERE k = ?'),
        set: db.prepare('INSERT INTO cache (k, v, t, exp, keep) VALUES (?, ?, ?, ?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v, t = excluded.t, exp = excluded.exp, keep = excluded.keep'),
        del: db.prepare('DELETE FROM cache WHERE k = ?'),
        delPrefix: db.prepare("DELETE FROM cache WHERE substr(k, 1, ?) = ?"),
        purge: db.prepare('DELETE FROM cache WHERE keep <= ?'),
        count: db.prepare('SELECT COUNT(*) AS n FROM cache'),
    };
    return {
        name: 'sqlite',
        async get(k) { const r = q.get.get(k); if (!r) return null; try { return { v: JSON.parse(r.v), t: Number(r.t), exp: Number(r.exp), keep: Number(r.keep) }; } catch (e) { return null; } },
        async set(k, e) { q.set.run(k, JSON.stringify(e.v), e.t, e.exp, e.keep); },
        async del(k) { q.del.run(k); },
        async delPrefix(p) { return Number(q.delPrefix.run(p.length, p).changes); },
        async purge(now) { return Number(q.purge.run(now).changes); },
        async count() { return Number(q.count.get().n); },
        close() { try { db.close(); } catch (e) { /* schon zu */ } },
    };
}

function fileStore(dir) {
    fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
    const f = k => path.join(dir, crypto.createHash('sha256').update(k).digest('hex') + '.json');
    const read = p => { try { const j = JSON.parse(fs.readFileSync(p, 'utf8')); return j && typeof j.k === 'string' ? j : null; } catch (e) { return null; } };
    const each = fn => { let n = 0; for (const name of fs.readdirSync(dir)) { if (!/^[0-9a-f]{64}\.json$/.test(name)) continue; const p = path.join(dir, name), j = read(p); if (!j || fn(j)) { try { fs.unlinkSync(p); n++; } catch (e) { /* weg */ } } } return n; };
    return {
        name: 'files',
        async get(k) { const j = read(f(k)); return j && j.k === k ? { v: j.v, t: j.t, exp: j.exp, keep: j.keep } : null; },
        async set(k, e) { const p = f(k), tmp = p + '.' + process.pid + '.tmp'; fs.writeFileSync(tmp, JSON.stringify({ k, v: e.v, t: e.t, exp: e.exp, keep: e.keep }), { mode: 0o600 }); fs.renameSync(tmp, p); },   // atomar
        async del(k) { try { fs.unlinkSync(f(k)); } catch (e) { /* gab es nicht */ } },
        async delPrefix(p) { return each(j => j.k.startsWith(p)); },
        async purge(now) { return each(j => !(j.keep > now)); },
        async count() { return fs.readdirSync(dir).filter(n => /^[0-9a-f]{64}\.json$/.test(n)).length; },
        close() {},
    };
}

/** RESP2: ein Wert ab Position i → [wert, nächstePosition] oder null (noch unvollständig) */
function respParse(buf, i = 0) {
    const nl = buf.indexOf('\r\n', i);
    if (nl < 0) return null;
    const type = String.fromCharCode(buf[i]), line = buf.toString('utf8', i + 1, nl);
    if (type === '+') return [line, nl + 2];
    if (type === '-') return [Object.assign(new Error(line), { resp: true }), nl + 2];
    if (type === ':') return [Number(line), nl + 2];
    if (type === '$') { const n = Number(line); if (n < 0) return [null, nl + 2]; if (buf.length < nl + 2 + n + 2) return null; return [buf.toString('utf8', nl + 2, nl + 2 + n), nl + 2 + n + 2]; }
    if (type === '*') { const n = Number(line); if (n < 0) return [null, nl + 2]; const out = []; let p = nl + 2; for (let k = 0; k < n; k++) { const r = respParse(buf, p); if (!r) return null; out.push(r[0]); p = r[1]; } return [out, p]; }
    throw new Error('RESP: unbekannter Typ');
}
const respEncode = args => Buffer.concat([Buffer.from('*' + args.length + '\r\n'), ...args.map(a => { const b = Buffer.from(String(a)); return Buffer.concat([Buffer.from('$' + b.length + '\r\n'), b, Buffer.from('\r\n')]); })]);

function redisStore(url, { connect } = {}) {
    const u = new URL(url), prefix = 'gnsa:';
    let sock = null, buf = Buffer.alloc(0), queue = [], ready = null;
    const fail = e => { const q = queue; queue = []; sock = null; ready = null; buf = Buffer.alloc(0); for (const w of q) w.reject(e); };
    function open() {
        if (ready) return ready;
        ready = new Promise((resolve, reject) => {
            const opt = { host: u.hostname, port: Number(u.port) || 6379 };
            const s = connect ? connect(opt) : (u.protocol === 'rediss:' ? tls.connect(opt) : net.connect(opt));
            sock = s; s.setTimeout(5000, () => s.destroy(new Error('Redis: Zeitlimit')));
            s.on('data', d => { buf = Buffer.concat([buf, d]); try { for (let r; (r = respParse(buf)); ) { buf = buf.subarray(r[1]); const w = queue.shift(); if (w) (r[0] instanceof Error ? w.reject(r[0]) : w.resolve(r[0])); } } catch (e) { s.destroy(e); } });
            s.on('error', e => { reject(e); fail(e); });
            s.on('close', () => fail(new Error('Redis: Verbindung beendet')));
            s.once(u.protocol === 'rediss:' && !connect ? 'secureConnect' : 'connect', async () => {
                try {
                    const pass = decodeURIComponent(u.password || ''), usr = decodeURIComponent(u.username || '');
                    if (pass) await raw(usr ? ['AUTH', usr, pass] : ['AUTH', pass]);
                    const dbn = u.pathname.replace(/^\//, ''); if (/^\d+$/.test(dbn) && dbn !== '0') await raw(['SELECT', dbn]);
                    resolve();
                } catch (e) { reject(e); s.destroy(); }
            });
        });
        ready.catch(() => { ready = null; });
        return ready;
    }
    const raw = args => new Promise((resolve, reject) => { queue.push({ resolve, reject }); sock.write(respEncode(args)); });
    const cmd = async (...args) => { await open(); return raw(args); };
    return {
        name: 'redis',
        async get(k) { const s = await cmd('GET', prefix + k); if (!s) return null; try { return JSON.parse(s); } catch (e) { return null; } },
        async set(k, e) { await cmd('SET', prefix + k, JSON.stringify(e), 'PX', Math.max(1000, e.keep - Date.now())); },
        async del(k) { await cmd('DEL', prefix + k); },
        async delPrefix(p) {
            let cur = '0', n = 0; const pat = prefix + p.replace(/[\\*?[\]]/g, '\\$&') + '*';
            do { const r = await cmd('SCAN', cur, 'MATCH', pat, 'COUNT', '500'); cur = String(r[0]); if (r[1].length) n += Number(await cmd('DEL', ...r[1])); } while (cur !== '0');
            return n;
        },
        async purge() { return 0; },   // Redis räumt selbst auf (PX)
        async count() { return Number(await cmd('DBSIZE')); },
        close() { if (sock) sock.destroy(); },
    };
}

/**
 * createCache({ backend: auto|sqlite|files|memory, dir, redisUrl, now, log })
 * get(key) → { value, age, fresh, ttl } | null · set(key, value, ttlSec, staleSec) · del · delPrefix · stats · purge · close
 */
function createCache({ backend = 'auto', dir = '', redisUrl = '', now = Date.now, log = () => {}, memMax = 2000, connect } = {}) {
    const mem = memoryStore(memMax);
    let disk = null;
    if (redisUrl) disk = redisStore(redisUrl, { connect });
    else if (dir && backend !== 'memory') {
        if (backend !== 'files') { try { fs.mkdirSync(dir, { recursive: true, mode: 0o700 }); disk = sqliteStore(path.join(dir, 'cache.sqlite')); } catch (e) { if (backend === 'sqlite') throw e; log('warn', 'cache_sqlite_unavailable', { message: e.message }); } }
        if (!disk) disk = fileStore(path.join(dir, 'cache'));
    }
    const st = { hits: 0, stale: 0, misses: 0, sets: 0, errors: 0 };
    const safe = async (fn, def) => { if (!disk) return def; try { return await fn(disk); } catch (e) { st.errors++; log('warn', 'cache_backend_error', { backend: disk.name, message: String(e.message).slice(0, 200) }); return def; } };
    const view = e => { const t = now(); return { value: e.v, age: Math.max(0, Math.round((t - e.t) / 1000)), fresh: e.exp > t, ttl: Math.round((e.exp - e.t) / 1000) }; };
    return {
        backend: disk ? disk.name : 'memory',
        async get(key) {
            const t = now();
            let e = await mem.get(key);
            if (!e || e.exp <= t) {   // nicht (mehr) frisch im Arbeitsspeicher → dauerhafte Stufe fragen (ein anderer Worker war vielleicht schneller)
                const d = await safe(s => s.get(key), null);
                if (d && (!e || d.t > e.t)) { e = d; await mem.set(key, e); }
            }
            if (!e || e.keep <= t) { st.misses++; return null; }
            if (e.exp > t) st.hits++; else st.stale++;
            return view(e);
        },
        async set(key, value, ttlSec, staleSec = 0) {
            const t = now(), e = { v: value, t, exp: t + ttlSec * 1000, keep: t + (ttlSec + staleSec) * 1000 };
            st.sets++; await mem.set(key, e); await safe(s => s.set(key, e));
        },
        async del(key) { await mem.del(key); await safe(s => s.del(key)); },
        async delPrefix(p) { const a = await mem.delPrefix(p); const b = await safe(s => s.delPrefix(p), 0); return Math.max(a, b); },
        async purge() { const t = now(); await mem.purge(t); return safe(s => s.purge(t), 0); },
        async stats() { return Object.assign({ backend: disk ? disk.name : 'memory', memory: await mem.count(), stored: await safe(s => s.count(), null) }, st); },
        close() { mem.close(); if (disk) disk.close(); },
    };
}
module.exports = { createCache, respParse, respEncode };
