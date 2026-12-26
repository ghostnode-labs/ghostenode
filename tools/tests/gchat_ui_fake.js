// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B7 – kleines Gerüst für die Oberflächen-Prüfungen: Seite wie gchat.php (gleiche strenge Richtlinie, Skripte aus
// inc/data/gchat-files.txt) und gchatapi.php über den Schein-Briefkasten (gchat_fake.js) samt Sicherungen. Nur Testdaten, nur 127.0.0.1.
'use strict';
const fs = require('fs');
const http = require('http');
const path = require('path');
const F = require('./gchat_fake.js');
const assert = require('assert');

const ROOT = path.join(__dirname, '..', '..');
const CSP = "default-src 'none'; script-src 'self'; worker-src 'self'; style-src 'self'; img-src 'self' blob:; media-src blob:; connect-src 'self'; font-src 'self'; "
    + "form-action 'none'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'; require-trusted-types-for 'script'; trusted-types gn-scrypt";
const FILES = fs.readFileSync(path.join(ROOT, 'inc/data/gchat-files.txt'), 'utf8').split('\n').filter(l => /^(css|js|img) /.test(l)).map(l => l.split(' '));
const TYPES = { js: 'text/javascript; charset=utf-8', css: 'text/css; charset=utf-8', svg: 'image/svg+xml', png: 'image/png' };

/** Datei aus dem Repo; Seitenbilder und Logo kommen ggf. aus einem anderen Arbeitsbaum (GCHAT_PAGES, GCHAT_BRAND) */
function resolve(rel) {
    if (rel.startsWith('assets/img/pages/') && process.env.GCHAT_PAGES) return path.join(process.env.GCHAT_PAGES, path.basename(rel));
    if (rel.startsWith('assets/img/brand/') && process.env.GCHAT_BRAND) return path.join(process.env.GCHAT_BRAND, path.basename(rel));
    return path.join(ROOT, rel);
}

function page(csrf, home) {
    const tags = FILES.map(([k, f]) => (k === 'css' ? '<link rel="stylesheet" href="' + f + '">' : k === 'js' ? '<script src="' + f + '" defer></script>' : '')).join('');
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        + '<meta name="csrf-token" content="' + csrf + '"><meta name="gchat-home" content="' + home + '"><title>Chat – GhostNode</title>' + tags
        + '</head><body><main id="gchat" aria-live="polite"><div class="gch-note"><h1>Chat wird vorbereitet</h1></div></main></body></html>';
}

/** → { box, url, close(), backups, users: Set } ; Anmeldung = Cookie „gcu“ (Konto-Kennung) */
async function start() {
    const box = F.mailbox(), backups = {}, x = { box, backups, stateFail: null, log: [], many: false, names: {}, blocks: {}, deny: null, extraNames: {}, reports: [] };
    const bk = (uid, a, b) => {
        const mine = (backups[uid] = backups[uid] || {});
        if (a === 'backup_list') return { items: Object.entries(mine).map(([device, v]) => ({ device, ver: v.ver, created: v.created, updated: v.updated, size: v.data.length })) };
        if (a === 'backup_put') {
            const cur = mine[b.device], have = cur ? cur.ver : 0;
            if (b.base !== have) throw F.err(409, 'conflict', 'Die Sicherung wurde inzwischen geändert – neu laden.');
            const t = Math.floor(Date.now() / 1000);
            mine[b.device] = { ver: have + 1, data: b.data, created: cur ? cur.created : t, updated: t };
            return { ver: have + 1 };
        }
        if (a === 'backup_get') { if (!mine[b.device]) throw F.err(404, 'missing', 'Keine Sicherung gefunden.'); return { data: mine[b.device].data, ver: mine[b.device].ver }; }
        const n = b.all ? Object.keys(mine).length : (mine[b.device] ? 1 : 0);
        if (b.all) backups[uid] = {}; else delete mine[b.device];
        return { deleted: n };
    };
    const server = http.createServer((q, r) => {
        const u = new URL(q.url, 'http://x'), name = u.pathname.slice(1), uid = ((q.headers.cookie || '').match(/gcu=([^;]+)/) || [])[1];
        const send = (code, type, body, extra) => { r.writeHead(code, Object.assign({ 'content-type': type, 'content-security-policy': CSP, 'cache-control': 'no-store' }, extra)); r.end(body); };
        if (name === 'gchat.php') return send(200, 'text/html; charset=utf-8', page('tok-test', 'http://127.0.0.1:1'));
        if (FILES.some(([, f]) => f === name) || /^assets\/js\/gn-scrypt\.js$/.test(name)) {
            try { return send(200, TYPES[name.split('.').pop()], fs.readFileSync(resolve(name))); } catch (e) { return send(404, 'text/plain', ''); }
        }
        if (name !== 'gchatapi.php') return send(404, 'text/plain', '');
        let raw = '';
        q.on('data', d => { raw += d; });
        q.on('end', async () => {
            const a = u.searchParams.get('a') || '', out = (code, o) => send(code, 'application/json', JSON.stringify(o));
            x.log.push({ uid, a, active: q.headers['x-gn-active'] === '1' });
            try {
                if (!uid) return out(401, { error: 'Bitte anmelden.', code: 'locked', retry: true });
                if (q.headers['x-csrf-token'] !== 'tok-test') return out(403, { error: 'Anfrage abgelehnt.', code: 'csrf' });
                const b = raw ? JSON.parse(raw) : {};
                if (b.data && a === 'blob_put' && box.panic) return out(503, { error: 'Not-Aus: Bilder und Sprachnachrichten sind gerade gesperrt.', code: 'panic', retry: true });
                if (x.stateFail && a === 'state') throw x.stateFail;
                if (x.deny) { const e = x.deny(uid, a, b); if (e) throw e; }
                const list = () => ({ items: Array.from(x.blocks[uid] || []).map(id => ({ uid: id, name: x.names[id] || '' })) });
                if (a === 'blocks') return out(200, list());
                if (a === 'block') { const set = (x.blocks[uid] = x.blocks[uid] || new Set()); if (b.on) set.add(b.uid); else set.delete(b.uid); box.blocks[uid] = [...set]; return out(200, list()); }
                if (a === 'state') return out(200, { me: uid, name: x.name || '', preview: false, panic: !!x.panic || box.panic, devices: Object.entries(box.devs).filter(([, d]) => d.uid === uid).map(([device, d]) => ({ device, kind: d.kind === undefined ? 'web' : d.kind, mine: true, created: d.created, last_seen: d.created, shared: false })) });
                if (a === 'logout') return out(200, { ok: true });
                if (a === 'report') { x.reports.push({ uid, body: b }); return out(200, { ok: true }); }
                if (/^backup_/.test(a)) return out(200, bk(uid, a, b));
                // Sammelabfrage (Webseite ab der nächsten Ausbaustufe): many = true → vorhanden, sonst unbekannt wie beim heutigen Server
                if (a === 'devices_many' && !x.many) throw F.err(400, 'unknown', 'Unbekannte Aktion.');
                if (a === 'devices_many' && x.many) {
                    assert(Array.isArray(b.uids) && b.uids.length <= 50);
                    const items = {};
                    for (const u2 of b.uids.slice(0, x.many === 'part' ? 1 : 50)) items[u2] = (await box.api(uid)('devices', { uid: u2 })).devices;
                    return out(200, { items, names: Object.assign(Object.fromEntries(b.uids.filter(u2 => x.names[u2] && items[u2] && items[u2].length).map(u2 => [u2, x.names[u2]])), x.extraNames) });
                }
                if (a === 'blob_get') { const r2 = await box.api(uid)(a, b); return send(200, 'application/octet-stream', Buffer.from(r2.__blob, 'base64')); }
                if (a === 'devices' && x.names[b.uid] && b.uid !== uid) return out(200, Object.assign(await box.api(uid)(a, b), { name: x.names[b.uid] }));
                return out(200, await box.api(uid)(a, b));
            } catch (e) {
                if (e.net) return q.socket.destroy();
                return out(e.status || 500, Object.assign({ error: e.message, code: e.code || '', retry: !!e.retry }, e.seq !== undefined ? { seq: e.seq } : {}));
            }
        });
    });
    await new Promise(res => server.listen(0, '127.0.0.1', res));
    x.url = 'http://localhost:' + server.address().port + '/';
    x.close = () => server.close();
    return x;
}

module.exports = { start, CSP, FILES };
