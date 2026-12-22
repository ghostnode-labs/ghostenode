// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B6 – die Sicherung in echten Browsern (Playwright). Aufruf:
//   node tools/tests/gchat_backup_browser.js [browser,…] [Filter]          browser: chromium,firefox,webkit (ohne Angabe alle drei)
// PLAYWRIGHT_BROWSERS_PATH wie üblich. Eigener kleiner Server auf localhost mit strenger CSP und einer Schein-Webseite, die sich bei
// backup_put/get/list/del verhält wie inc/modules/gcchat.php (Version, 409, Kopfprüfung, Grenzen). Nichts geht ins Netz.
'use strict';
const fs = require('fs');
const http = require('http');
const path = require('path');
const assert = require('assert');
const nc = require('crypto');
const V = require('./gchat_backup_vectors.js');

const ROOT = path.join(__dirname, '..', '..');
const FILES = ['assets/js/gc-e2ecore.js', 'assets/js/gchat-proto.js', 'assets/js/gchat-store.js', 'assets/js/gn-scrypt.js', 'assets/js/gchat-backup.js', 'tools/tests/gchat_backup_suite.js'];
const CSP = "default-src 'none'; script-src 'self'; worker-src 'self'; connect-src 'self'; require-trusted-types-for 'script'";

// ---------------------------------------------------------------- Schein-Webseite
const worlds = new Map();
const world = w => {
    if (!worlds.has(w)) worlds.set(w, { items: new Map(), log: [], published: [], hang: {}, lose: {}, fail: {} });
    return worlds.get(w);
};
function api(w, action, d) {
    const x = world(w), err = (status, code, more) => ({ status, body: Object.assign({ error: code, code }, more) });
    const ok = body => ({ status: 200, body });
    if (x.fail[action]) return err(x.fail[action][0], x.fail[action][1]);
    if (action === 'publish') { x.published.push(d); return ok({}); }
    if (action === 'backup_list') return ok({ items: [...x.items].map(([device, r]) => ({ device, ver: r.ver })) });
    if (action === 'backup_get') { const r = x.items.get(d.device); return r ? ok({ data: r.data, ver: r.ver }) : err(404, 'missing'); }
    if (action === 'backup_del') { const n = d.all ? x.items.size : Number(x.items.has(d.device)); if (d.all) x.items.clear(); else x.items.delete(d.device); return ok({ deleted: n }); }
    if (action === 'backup_put') {
        const bin = Buffer.from(String(d.data), 'base64'), have = x.items.has(d.device) ? x.items.get(d.device).ver : 0;
        if (bin.length < 64 || bin.length > 262144 || bin.toString('latin1', 0, 4) !== 'GCB1' || bin[4] < 17 || bin[4] > 20 || bin[5] !== 8 || bin[6] < 1 || bin[6] > 4
            || bin.toString('hex', 25, 33) !== d.device || !Number.isInteger(d.base) || d.base < 0) return err(400, 'format');
        if (d.base !== have && have === d.base + 1 && x.items.get(d.device).data === d.data) return ok({ ver: have });
        if (d.base !== have) return err(409, 'conflict', { ver: have });
        if (!have && x.items.size >= 4) return err(400, 'limit');
        x.items.set(d.device, { data: d.data, ver: have + 1 });
        return ok({ ver: have + 1 });
    }
    return err(400, 'unknown');
}

let fails = 0, total = 0;
const out = (good, name, info) => { total++; if (!good) fails++; console.log((good ? 'ok   ' : 'FAIL ') + name + (info ? ' – ' + info : '')); };
const rnd = () => nc.randomBytes(8).toString('hex');

(async () => {
    const server = http.createServer((q, r) => {
        const u = new URL(q.url, 'http://x'), name = u.pathname.slice(1);
        const head = type => ({ 'content-type': type, 'content-security-policy': CSP });
        if (name.startsWith('api/')) {
            let body = '';
            q.on('data', c => { body += c; });
            q.on('end', () => {
                const w = u.searchParams.get('w'), action = name.slice(4), x = world(w);
                x.log.push(action);
                if (x.hang[action]) return;                                  // Antwort bleibt aus
                const res = api(w, action, JSON.parse(body));
                if (x.lose[action]) { x.lose[action]--; r.writeHead(502, head('application/json')); r.end('{"error":"weg","retry":true}'); return; }   // ausgeführt, Antwort verloren
                r.writeHead(res.status, head('application/json')); r.end(JSON.stringify(res.body));
            });
        } else if (FILES.includes(name)) { r.writeHead(200, head('text/javascript; charset=utf-8')); r.end(fs.readFileSync(path.join(ROOT, name))); }
        else if (name === '') { r.writeHead(200, head('text/html; charset=utf-8')); r.end('<!doctype html><meta charset="utf-8"><title>test</title>' + FILES.map(f => '<script src="/' + f + '?v=1"></script>').join('')); }
        else { r.writeHead(404); r.end(); }
    });
    await new Promise(res => server.listen(0, '127.0.0.1', res));
    const base = 'http://localhost:' + server.address().port + '/';
    const names = (process.argv[2] || 'chromium,firefox,webkit').split(','), filter = process.argv[3] || '';
    const pw = require('playwright');
    const browsers = {}, noisy = [];

    /** eigener „Browser“ (eigener Speicher) mit geöffnetem Chat-Speicher */
    const own = [];
    const page = async (engine, uid, w, opts) => {
        const o = opts || {}, context = o.context || await browsers[engine].newContext();
        if (!o.context) own.push(context);
        const p = await context.newPage();
        p.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') noisy.push(engine + ': ' + m.text()); });
        p.on('pageerror', e => noisy.push(engine + ': ' + String(e)));
        await p.goto(base);
        p.reopen = async () => p.evaluate(([a, b, c]) => T.open(a, b, c), [uid, w, !!o.wrap]);
        p.mode = await p.reopen();
        p.ctx = context;
        return p;
    };
    const run = (p, fn, arg) => p.evaluate(fn, arg);
    const state = p => p.evaluate(() => T.state());
    const good = r => { assert.ok(!r.code, r.code + ' ' + r.message); return r.v; };
    const createOn = (p, opts) => run(p, o => T.run(() => bk.create(o)), Object.assign({ kind: 'code' }, opts));
    const restoreOn = (p, device, secret) => run(p, o => T.run(() => bk.restore(o)), { device, secret });
    const CODE = '0123-4567-89AB-CDEF-GHJK-MNPQ', CODEKEY = '0123456789ABCDEFGHJKMNPQ';
    /** Browser A: einrichten mit Sicherung, Vertrauensliste und Schlüssel dazu, gesichert */
    const source = async (engine, opts) => {
        const uid = 'usr_' + rnd(), w = rnd(), p = await page(engine, uid, w, opts);
        const made = good(await createOn(p, { secret: CODE, name: 'Testbrowser' }));
        assert.strictEqual(made.uploaded, true);
        await run(p, () => T.plant());
        const saved = good(await run(p, () => T.run(() => bk.refresh())));
        assert.strictEqual(saved.state, 'saved');
        return { p, uid, w, device: made.device };
    };
    const blobOf = (w, device) => Buffer.from(world(w).items.get(device).data, 'base64');
    const ALLOWED = ['rc_read:raum1', 'al_album1'];
    const checkRestored = (got, want) => {
        assert.deepStrictEqual(got.pins, want.pins, 'Vertrauensliste');
        assert.deepStrictEqual(Object.keys(got.kv).sort(), ALLOWED.slice().sort(), 'nur erlaubte Namen');
        for (const n of ALLOWED) assert.deepStrictEqual(got.kv[n], want.kv[n]);
        assert.deepStrictEqual([got.peers, got.outbox, got.msgs], [0, 0, 0], 'Sitzungen, Ausgang, Verlauf leer');
        assert.deepStrictEqual([got.device, got.ik_dh, got.ik_sig, got.extractable], [want.device, want.ik_dh, want.ik_sig, 0]);
    };
    const scenario = async (label, fn) => {
        if (filter && !label.includes(filter)) return;
        const t0 = Date.now();
        try { const info = await fn(); out(true, label, (info ? info + ', ' : '') + Math.round((Date.now() - t0) / 1000) + ' s'); }
        catch (e) { out(false, label, e.message.split('\n').slice(0, 6).join(' ')); }
        for (const c of own.splice(0)) await c.close().catch(() => {});
    };

    try {
        for (const n of names) { browsers[n] = await pw[n].launch(); console.log('     ' + n + ' ' + browsers[n].version()); }
        const targetsList = names.map(n => ({ engine: n, wrap: false })).concat(names.includes('chromium') ? [{ engine: 'chromium', wrap: true }] : []);
        const label = t => t.engine + (t.wrap ? ' (Ersatzmodus)' : '');

        await scenario('Sichern in A, Einspielen in B – alle Paarungen', async () => {
            let n = 0;
            const modes = new Set();
            for (const from of targetsList) {
                const a = await source(from.engine, { wrap: from.wrap }), before = await state(a.p);
                const peer = await run(a.p, () => T.peer()), proof = await run(a.p, x => T.proveKeys(x), peer);
                for (const to of targetsList) {
                    const b = await page(to.engine, a.uid, a.w, { wrap: to.wrap }), at = label(from) + ' → ' + label(to);
                    modes.add(label(to) + ':' + b.mode);
                    const pubs = world(a.w).published.length;
                    const r = good(await restoreOn(b, a.device, CODE));
                    assert.deepStrictEqual([r.mode, r.published, r.device], ['restored', true, a.device], at);
                    const s = await state(b);
                    checkRestored(s, before);
                    assert.deepStrictEqual(s.hellos, ['usr_bob|00112233445566aa', 'usr_bob|00112233445566bb'], 'hello nur an bestätigte Geräte');
                    assert.ok(s.trust && s.trust !== before.trust && s.instance && s.instance !== before.instance, 'neue trust- und Instanz-Kennung');
                    assert.ok(!s.publishReset && s.restored && s.pending === 0, at + ' ' + JSON.stringify([s.publishReset, s.pending]));
                    assert.ok(s.spk !== before.spk && s.spkPub !== before.spkPub && s.opks.length === 50 && !s.opks.some(x => before.opks.includes(x)), 'neue Pre-Keys, neue Nummern');
                    assert.ok([s.spk, ...s.opks].every(x => Number.isSafeInteger(x) && x > 0));
                    const body = world(a.w).published[pubs];
                    assert.ok(body && body.reset === true && body.opks.length === 50 && body.spk.id === s.spk && body.ik_sig === before.ik_sig && body.instance === s.instance, 'publish mit reset');
                    assert.ok(!('priv' in body.spk) && !JSON.stringify(body).includes('priv'));
                    const p2 = await run(b, x => T.proveKeys(x), peer);
                    assert.deepStrictEqual([p2.dh, p2.ok, p2.exported], [proof.dh, true, 0], at + ': Schlüssel rechnen gleich');
                    await b.ctx.close(); n++;
                }
                await a.p.ctx.close();
            }
            return n + ' Paarungen; Modi ' + [...modes].join(' ');
        });

        for (const engine of names) {
            await scenario(engine + ': Rohinhalt – kein Klartext, nichts Verbotenes', async () => {
                const a = await source(engine), blob = blobOf(a.w, a.device), text = blob.toString('latin1');
                for (const word of ['usr_', 'rc_read', 'al_album', 'ERLAUBT', 'GEHEIM', 'Testbrowser', 'ik_sig', CODEKEY, CODE]) assert.ok(!text.includes(word), 'Klartext im Block: ' + word);
                const o = V.read(blob, CODEKEY), json = JSON.stringify(o.payload);
                assert.deepStrictEqual(Object.keys(o.payload).sort(), ['at', 'device', 'ik_dh', 'ik_sig', 'kv', 'name', 'pins', 'prefs', 'rev', 'uid', 'v']);
                assert.deepStrictEqual(Object.keys(o.payload.kv).sort(), ALLOWED.slice().sort());
                assert.strictEqual(Object.keys(o.payload.pins).length, 3, 'auch die Ablehnung wird gesichert');
                for (const word of ['SITZUNG-GEHEIM', 'META-GEHEIM', 'AUSGANG-GEHEIM', 'EINGANG-GEHEIM', 'VERLAUF-GEHEIM', 'SENDEKETTE', 'SENDEINDEX', 'MERKLISTE', 'rcsend', '"spk', '"opks', '"priv']) assert.ok(!json.includes(word), 'Verbotenes: ' + word);
                assert.ok(o.idDh.length === 48 && o.idSig.length === 48 && !blob.includes(o.idDh.subarray(16)) && !blob.includes(o.idSig.subarray(16)));
                assert.strictEqual((blob.length - 221) % 4096, 0);
                const raw = await run(a.p, () => T.raw());
                for (const word of [CODEKEY, CODE, 'ERLAUBT', 'usr_bob', o.idDh.subarray(16).toString('base64'), o.idSig.subarray(16).toString('base64')]) assert.ok(!raw.includes(word), 'IndexedDB: ' + word);
                const before = await state(a.p);
                assert.strictEqual(before.backup.kdExtractable, false);
                return blob.length + ' Byte';
            });

            await scenario(engine + ': Abbruch beim Einspielen an jeder Stelle (neu laden und schließen)', async () => {
                const a = await source(engine), want = await state(a.p);
                let n = 0, seen = { nichts: 0, fertig: 0 };
                const attempt = async (stage, how, arm) => {
                    const w = world(a.w), b = await page(engine, a.uid, a.w);
                    await arm(b, w);
                    const reload = async () => {
                        w.hang = {};
                        if (how === 'close') { await b.close(); return page(engine, a.uid, a.w, { context: b.ctx }); }
                        await b.reload(); await b.reopen(); return b;
                    };
                    const q = await reload();
                    let s = await state(q);
                    if (!s.setUp) {
                        seen.nichts++;
                        assert.deepStrictEqual([s.pins, s.kv, s.hellos], [{}, {}, []], stage + ': halber Stand');
                        const r = good(await restoreOn(q, a.device, CODE));
                        assert.deepStrictEqual([r.mode, r.published], ['restored', true], stage);
                    } else {
                        seen.fertig++;
                        assert.strictEqual(s.hellos.length, 2, stage + ': hello');
                        assert.strictEqual(good(await run(q, () => T.run(() => bk.resume()))).published, true, stage);
                    }
                    s = await state(q);
                    checkRestored(s, want);
                    assert.ok(!s.publishReset, stage + ': publish offen');
                    assert.strictEqual(w.published[w.published.length - 1].instance, s.instance, stage + ': veröffentlichte Instanz');
                    await q.ctx.close(); n++;
                };
                const start = b => run(b, o => { bk.restore(o).catch(() => {}); }, { device: a.device, secret: CODE });
                const waitFor = async (b, stage) => { await b.waitForFunction(x => T.reached === x, stage, { timeout: 60000, polling: 25 }); };
                for (const how of ['reload', 'close']) {
                    await attempt('beim Abruf', how, async (b, w) => { w.hang.backup_get = true; await start(b); await b.waitForTimeout(150); });
                    await attempt('während scrypt', how, async b => {
                        await run(b, o => { window.ticks = 0; bk.restore(Object.assign(o, { progress: () => ticks++ })).catch(() => {}); }, { device: a.device, secret: CODE });
                        await b.waitForFunction(() => ticks > 1, null, { timeout: 60000, polling: 10 });
                    });
                    await attempt('geprüft, vor dem Speichern', how, async b => { await run(b, () => { T.hang = 'targets'; }); await start(b); await waitFor(b, 'targets'); });
                    await attempt('vor publish', how, async b => { await run(b, () => { T.hang = 'publish-before'; }); await start(b); await waitFor(b, 'publish-before'); });
                    await attempt('nach publish, vor dem Vermerk', how, async b => { await run(b, () => { T.hang = 'publish-after'; }); await start(b); await waitFor(b, 'publish-after'); });
                }
                for (const ms of [0, 2, 5, 9, 14, 20, 30, 60]) await attempt('beim Speichern +' + ms + ' ms', 'reload', async b => { await start(b); await waitFor(b, 'targets-done'); if (ms) await b.waitForTimeout(ms); });
                return n + ' Abbrüche; danach nichts gespeichert: ' + seen.nichts + '×, vollständig: ' + seen.fertig + '×';
            });

            await scenario(engine + ': falsches Passwort, falsches Konto, vertauschte Sicherungen, Sperren – nichts wird geändert', async () => {
                const a = await source(engine), other = await source(engine);
                const b = await page(engine, a.uid, a.w);
                assert.strictEqual((await restoreOn(b, a.device, CODE.replace('Q', 'R'))).code, 'password');
                assert.strictEqual((await restoreOn(b, '0000000000000000', CODE)).code, 'missing');
                // die Webseite liefert unter a.device die Sicherung eines anderen Geräts bzw. Kontos
                const keep = world(a.w).items.get(a.device);
                world(a.w).items.set(a.device, world(other.w).items.get(other.device));
                assert.strictEqual((await restoreOn(b, a.device, CODE)).code, 'damaged');
                world(a.w).items.set(a.device, keep);
                const c = await page(engine, 'usr_' + rnd(), a.w);
                assert.strictEqual((await restoreOn(c, a.device, CODE)).code, 'account');
                assert.strictEqual((await state(c)).setUp, false);
                const locked = await run(b, o => T.run(() => bk.restore(Object.assign(o, { progress: () => { s.lock(); } }))), { device: a.device, secret: CODE });
                assert.strictEqual(locked.code, 'locked');
                await b.reopen();
                const s = await state(b);
                assert.deepStrictEqual([s.setUp, s.pins, s.kv], [false, {}, {}]);
                assert.strictEqual(world(a.w).published.length, 0);
            });

            await scenario(engine + ': Vorhandenes wird nie überschrieben; Probe-Einspielen ändert nichts', async () => {
                const a = await source(engine), other = await source(engine);
                // anderes Gerät eingerichtet → ablehnen, ohne einen Abruf zu verbrauchen
                const gets = world(a.w).log.filter(x => x === 'backup_get').length;
                world(a.w).items.set(other.device, world(other.w).items.get(other.device));
                assert.strictEqual((await restoreOn(a.p, other.device, CODE)).code, 'exists');
                assert.strictEqual(world(a.w).log.filter(x => x === 'backup_get').length, gets);
                assert.strictEqual((await createOn(a.p, { secret: CODE })).code, 'exists');
                const before = await state(a.p);
                const probe = good(await run(a.p, o => T.run(() => bk.probe(o)), { device: a.device, secret: CODE }));
                assert.deepStrictEqual([probe.device, probe.thisDevice, probe.pins, probe.kv, probe.name], [a.device, true, 3, 2, 'Testbrowser']);
                assert.deepStrictEqual(await state(a.p), before);
                // dasselbe Gerät: nur Fehlendes dazu, Sitzungen und Vorhandenes bleiben
                await run(a.p, async () => { await s.tx(async t => { t.del('pin', 'usr_bob|00112233445566bb'); t.put('pin', 'usr_bob|00112233445566aa', T.pin(1, { wie: 'user' })); }); await s.module.del('al_album1'); });
                const r = good(await restoreOn(a.p, a.device, CODE));
                assert.strictEqual(r.mode, 'merged');
                const s = await state(a.p);
                assert.strictEqual(s.pins['usr_bob|00112233445566aa'].wie, 'user', 'lokal gewinnt');
                assert.ok(s.pins['usr_bob|00112233445566bb'] && s.kv.al_album1, 'Fehlendes ergänzt');
                assert.deepStrictEqual([s.peers, s.msgs, s.spk, s.spkPub], [before.peers, before.msgs, before.spk, before.spkPub]);
                assert.deepStrictEqual(r.conflicts, ['usr_bob|00112233445566aa']);
                assert.ok(s.trust !== before.trust && s.hellos.length === 2);
            });

            await scenario(engine + ': zwei Geräte ändern gleichzeitig – zusammengeführt, nie still überschrieben', async () => {
                const a = await source(engine), b = await page(engine, a.uid, a.w);
                good(await restoreOn(b, a.device, CODE));
                await run(a.p, async () => { await s.tx(async t => { t.put('pin', 'usr_neu_a|0000000000000001', T.pin(7)); t.put('pin', 'usr_bob|00112233445566aa', T.pin(1, { wie: 'user' })); }); await s.module.put('al_nur_a', 1); });
                await run(b, async () => { await s.tx(async t => { t.put('pin', 'usr_neu_b|0000000000000002', T.pin(9)); t.put('pin', 'usr_bob|00112233445566aa', T.pin(1, { state: 'rejected' })); }); await s.module.put('al_nur_b', 2); });
                assert.strictEqual(good(await run(b, () => T.run(() => bk.refresh()))).state, 'saved');
                // A rechnet noch mit dem alten Stand; mergePin: die strengere Entscheidung (abgelehnt) gewinnt
                await run(a.p, u => T.open(u[0], u[1], false, { mergePin: (n, mine, theirs) => (theirs.state === 'rejected' ? theirs : mine) }), [a.uid, a.w]);
                const r = good(await run(a.p, () => T.run(() => bk.refresh())));
                assert.deepStrictEqual([r.state, r.conflicts], ['saved', ['usr_bob|00112233445566aa']]);
                const s = await state(a.p), server = V.read(blobOf(a.w, a.device), CODEKEY).payload;
                for (const n of ['usr_neu_a|0000000000000001', 'usr_neu_b|0000000000000002']) assert.ok(s.pins[n] && server.pins[n], n);
                assert.strictEqual(s.pins['usr_bob|00112233445566aa'].state, 'rejected');
                assert.strictEqual(server.pins['usr_bob|00112233445566aa'].state, 'rejected');
                for (const n of ['al_nur_a', 'al_nur_b']) assert.ok(s.kv[n] && server.kv[n], n);
                const t = good(await run(b, () => T.run(() => bk.refresh({ force: true }))));
                assert.strictEqual(t.state, 'saved');
                assert.ok((await state(b)).pins['usr_neu_a|0000000000000001']);
                // unverändert → kein Hochladen
                const puts = world(a.w).log.filter(x => x === 'backup_put').length;
                assert.strictEqual(good(await run(b, () => T.run(() => bk.refresh()))).state, 'current');
                assert.strictEqual(world(a.w).log.filter(x => x === 'backup_put').length, puts);
            });

            await scenario(engine + ': Passwort ändern, verlorene Antwort, anderswo geändert', async () => {
                const a = await source(engine), b = await page(engine, a.uid, a.w), w = world(a.w);
                good(await restoreOn(b, a.device, CODE));
                const first = blobOf(a.w, a.device), PW1 = 'Kirschbaum wandert nachts', PW2 = 'vier Enten suchen Regen';
                assert.strictEqual((await run(a.p, o => T.run(() => bk.changePassword(o)), { oldSecret: CODE, newSecret: 'zu kurz', kind: 'password' })).code, 'weak');
                assert.strictEqual((await run(a.p, o => T.run(() => bk.changePassword(o)), { oldSecret: CODE.replace('Q', 'R'), newSecret: PW1, kind: 'password' })).code, 'password');
                assert.ok(blobOf(a.w, a.device).equals(first));
                // Antwort verloren: der Server hat den neuen Block schon
                w.lose.backup_put = 1;
                assert.strictEqual((await run(a.p, o => T.run(() => bk.changePassword(o)), { oldSecret: CODE, newSecret: PW1, kind: 'password' })).code, 'net');
                const second = blobOf(a.w, a.device);
                assert.ok(!second.subarray(0, 41).equals(first.subarray(0, 41)) && !second.subarray(9, 25).equals(first.subarray(9, 25)), 'neues Salz');
                assert.strictEqual((await state(a.p)).backup.next, true);
                await run(a.p, async () => { await s.module.put('al_danach', 1); });
                assert.strictEqual(good(await run(a.p, () => T.run(() => bk.refresh()))).state, 'saved');
                assert.deepStrictEqual([(await state(a.p)).backup.next, V.read(blobOf(a.w, a.device), PW1).payload.kv.al_danach], [false, 1]);
                assert.throws(() => V.read(blobOf(a.w, a.device), CODEKEY));
                // B kennt das neue Passwort noch nicht: überschreibt nicht, sondern meldet es
                const keep = blobOf(a.w, a.device);
                await run(b, async () => { await s.module.put('al_von_b', 1); });
                assert.strictEqual(good(await run(b, () => T.run(() => bk.refresh()))).state, 'password');
                assert.ok(blobOf(a.w, a.device).equals(keep));
                assert.strictEqual((await run(b, () => T.run(() => bk.reconnect({ secret: 'falsch falsch falsch' })))).code, 'password');
                good(await run(b, o => T.run(() => bk.reconnect({ secret: o })), PW1));
                assert.strictEqual(good(await run(b, () => T.run(() => bk.refresh()))).state, 'saved');
                const merged = V.read(blobOf(a.w, a.device), PW1).payload.kv;
                assert.ok(merged.al_von_b && merged.al_danach);
                good(await run(b, o => T.run(() => bk.changePassword(o)), { oldSecret: PW1, newSecret: PW2, kind: 'password' }));
                const c = await page(engine, a.uid, a.w);
                assert.strictEqual((await restoreOn(c, a.device, PW1)).code, 'password');
                assert.strictEqual(good(await restoreOn(c, a.device, PW2)).mode, 'restored');
                assert.strictEqual((await state(c)).ik_sig, (await state(a.p)).ik_sig);
            });

            await scenario(engine + ': löschen, Grenzen, ohne Netz, gebremste Erneuerung', async () => {
                const uid = 'usr_' + rnd(), w = rnd(), x = world(w), p = await page(engine, uid, w);
                assert.strictEqual(good(await run(p, () => T.run(() => bk.refresh()))).state, 'none');
                x.fail.backup_put = [503, 'x'];
                const made = good(await createOn(p, { secret: CODE }));
                assert.strictEqual(made.uploaded, false);
                assert.strictEqual((await state(p)).setUp, true);
                const offline = await run(p, () => T.run(() => bk.refresh()));
                assert.strictEqual(offline.code, 'net');
                x.fail.backup_put = [429, 'rate'];
                assert.strictEqual((await run(p, () => T.run(() => bk.refresh()))).code, 'rate');
                x.fail = {};
                assert.strictEqual(good(await run(p, () => T.run(() => bk.refresh()))).state, 'saved');
                // zu groß: nichts wird hochgeladen
                const puts = () => x.log.filter(a => a === 'backup_put').length;
                const n0 = puts();
                await run(p, async () => { await s.module.put('al_riesig', 'x'.repeat(300000)); });
                assert.strictEqual((await run(p, () => T.run(() => bk.refresh()))).code, 'size');
                assert.strictEqual(puts(), n0);
                await run(p, async () => { await s.module.del('al_riesig'); });
                // gebremst: viele Änderungen kurz hintereinander
                await p.evaluate(([u, wo]) => T.open(u, wo, false, { minGapMs: 1500 }), [uid, w]);
                const n1 = puts();
                for (let i = 0; i < 6; i++) { await run(p, async i2 => { await s.module.put('al_n' + i2, i2); bk.changed(); }, i); await p.waitForTimeout(500); }
                await p.waitForTimeout(3500);
                const burst = puts() - n1;
                assert.ok(burst >= 1 && burst <= 4, 'Hochladen: ' + burst);
                assert.ok(V.read(Buffer.from([...x.items.values()][0].data, 'base64'), CODEKEY).payload.kv.al_n5 === 5, 'der letzte Stand kam an');
                const n2 = puts();
                await run(p, () => bk.changed());
                await p.waitForTimeout(2500);
                assert.strictEqual(puts(), n2, 'ohne Änderung kein Hochladen');
                // Tagesmenge erschöpft
                await run(p, async () => { await s.tx(async t => { const d = await t.get('dev', 'self'); d.backup.day = { from: Date.now(), n: 40 }; t.put('dev', 'self', d); }); await s.module.put('al_spaet', 1); bk.changed(); });
                await p.waitForTimeout(3000);
                assert.strictEqual(puts(), n2, 'Tagesmenge');
                await run(p, () => bk.stop());
                // löschen
                assert.deepStrictEqual(good(await run(p, d => T.run(() => bk.remove({ device: d })), made.device)), { deleted: 1 });
                assert.deepStrictEqual([x.items.size, (await state(p)).backup], [0, null]);
                assert.strictEqual(good(await run(p, () => T.run(() => bk.refresh()))).state, 'none');
                assert.strictEqual((await run(p, () => T.run(() => bk.remove({})))).code, 'args');
                // anderswo gelöscht: nicht von selbst wieder anlegen
                const q = await source(engine);
                world(q.w).items.clear();
                await run(q.p, async () => { await s.module.put('al_x', 1); });
                assert.strictEqual(good(await run(q.p, () => T.run(() => bk.refresh()))).state, 'deleted');
                assert.strictEqual(good(await run(q.p, () => T.run(() => bk.refresh()))).state, 'deleted');
                assert.strictEqual(world(q.w).items.size, 0);
                assert.strictEqual(good(await run(q.p, () => T.run(() => bk.refresh({ recreate: true })))).state, 'saved');
                assert.strictEqual(world(q.w).items.size, 1);
                return 'Stoß von 6 Änderungen → ' + burst + '× hochgeladen';
            });

            await scenario(engine + ': zwei Tabs spielen gleichzeitig ein', async () => {
                const a = await source(engine), want = await state(a.p), b = await page(engine, a.uid, a.w), c = await page(engine, a.uid, a.w, { context: b.ctx });
                const [x, y] = await Promise.all([restoreOn(b, a.device, CODE), restoreOn(c, a.device, CODE)]);
                const ok = [x, y].filter(r => !r.code), bad = [x, y].filter(r => r.code);
                assert.ok(ok.some(r => r.v.mode === 'restored') && bad.every(r => r.code === 'locked'), JSON.stringify([x.code || x.v.mode, y.code || y.v.mode]));
                await b.reopen();
                checkRestored(await state(b), want);
                return (x.code || x.v.mode) + ' / ' + (y.code || y.v.mode);
            });
        }
    } finally { for (const b of Object.values(browsers)) await b.close().catch(() => {}); server.close(); }
    const bad = noisy.filter(x => !/favicon\.ico|Failed to load resource|status of (400|404|409|429|502|503)/.test(x));
    out(bad.length === 0, 'keine Fehler oder Warnungen auf der Konsole', bad.slice(0, 5).join(' | '));
    console.log((total - fails) + '/' + total + ' Prüfungen bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL Abbruch – ' + e.stack); process.exit(1); });
