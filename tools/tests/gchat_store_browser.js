// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B3 – Speicher und Schlüsselableitung in echten Browsern (Playwright). Aufruf:
//   node tools/tests/gchat_store_browser.js [chromium|firefox|webkit] [Filter]
// GCHAT_PROTO=<Pfad zu gchat-proto.js>, solange der Protokollkern noch nicht in assets/js liegt. PLAYWRIGHT_BROWSERS_PATH wie üblich.
// Die Testseite kommt von einem eigenen kleinen Server auf localhost mit strenger CSP (auch Trusted Types); nichts geht ins Netz.
'use strict';
const fs = require('fs');
const http = require('http');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const PROTO = process.env.GCHAT_PROTO || path.join(ROOT, 'assets', 'js', 'gchat-proto.js');
const FILES = ['assets/js/gc-e2ecore.js', 'proto.js', 'assets/js/gchat-store.js', 'assets/js/gn-scrypt.js', 'assets/js/gc-e2e-bridge.js',
    'assets/js/gc-roomcrypt.js', 'tools/tests/gc_e2e_fake.js', 'tools/tests/gchat_store_suite.js'];
const CSP = "default-src 'none'; script-src 'self'; worker-src 'self'; connect-src 'self'; require-trusted-types-for 'script'";

let fails = 0, total = 0;
const out = (good, name, info) => { total++; if (!good) fails++; console.log((good ? 'ok   ' : 'FAIL ') + name + (info ? ' – ' + info : '')); };
const assert = require('assert');

(async () => {
    if (!fs.existsSync(PROTO)) { console.log('FAIL Protokollkern fehlt – GCHAT_PROTO=<Pfad zu gchat-proto.js> setzen'); process.exit(1); }
    const server = http.createServer((q, r) => {
        const url = q.url.split('?')[0].slice(1);
        if (FILES.includes(url)) {
            r.writeHead(200, { 'content-type': 'text/javascript; charset=utf-8', 'content-security-policy': CSP });
            // der Kern bringt seinen Stand von gc-e2ecore.js mit (liegt daneben)
            r.end(fs.readFileSync(url === 'proto.js' ? PROTO : url === 'assets/js/gc-e2ecore.js' ? path.join(path.dirname(PROTO), 'gc-e2ecore.js') : path.join(ROOT, url)));
        } else if (url === '') {
            r.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'content-security-policy': CSP });
            r.end('<!doctype html><meta charset="utf-8"><title>test</title>' + FILES.map(f => '<script src="/' + f + '?v=1"></script>').join(''));
        } else { r.writeHead(404); r.end(); }
    });
    await new Promise(res => server.listen(0, '127.0.0.1', res));
    const base = 'http://localhost:' + server.address().port + '/';
    const name = process.argv[2] || 'chromium', filter = process.argv[3] || '';
    const browser = await require('playwright')[name].launch();
    const noisy = [];
    try {
        console.log(name + ' ' + browser.version());
        const context = await browser.newContext();
        const open = async () => {
            const p = await context.newPage();
            p.on('console', m => { if (m.type() === 'error' || m.type() === 'warning') noisy.push(m.text()); });
            p.on('pageerror', e => noisy.push(String(e)));
            await p.goto(base);
            return p;
        };
        const page = await open();
        for (const line of await page.evaluate(f => window.StoreSuite.run(f), filter)) out(line.startsWith('ok'), line.slice(5));
        console.log('     Schlüsselkasten in diesem Browser: ' + await page.evaluate(() => (window.__modes || ['?']).join(',')));

        const scenario = async (label, fn) => {
            if (filter && !label.includes(filter)) return;
            try { const info = await fn(); out(true, label, info); } catch (e) { out(false, label, e.message.split('\n').slice(0, 1).join('') + (e.actual ? ' ' + JSON.stringify(e.actual) : '')); }
        };

        await scenario('scrypt: RFC 7914 und Worker unter strenger CSP, Zeit für N=2^17', async () => {
            const r = await page.evaluate(async () => {
                const S = window.GnScrypt, C = window.GcE2ECore, enc = s => C.utf8(s), salt = new Uint8Array(16).fill(9);
                const v1 = C.hex(await S.scrypt(enc(''), enc(''), 16, 1, 1, 64));
                const v2 = C.hex(await S.scrypt(enc('password'), enc('NaCl'), 1024, 8, 16, 64));
                const v3 = C.hex(await S.scrypt(enc('pleaseletmein'), enc('SodiumChloride'), 16384, 8, 1, 64));
                let steps = 0, ticks = 0;
                const timer = setInterval(() => ticks++, 50);
                const t0 = performance.now(), a = C.hex(await S.derive('äöü ✓'.normalize('NFC'), salt, S.DEFAULT, { progress: () => steps++ }));
                const worker = performance.now() - t0;
                clearInterval(timer);
                const t1 = performance.now(), b = C.hex(await S.derive('äöü ✓'.normalize('NFD'), salt, S.DEFAULT, { worker: false }));
                let weak = '';
                try { await S.derive('x', salt, { logN: 14, r: 8, p: 1 }); } catch (e) { weak = e.code; }
                const c = new AbortController(), t2 = performance.now();
                let stopped = '';
                await S.derive('x', salt, { logN: 20, r: 8, p: 4 }, { signal: c.signal, progress: () => c.abort() }).catch(e => { stopped = e.code; });
                return { stopped, stopMs: performance.now() - t2, v1, v2, v3, a, b, worker, main: performance.now() - t1, steps, ticks, weak };
            });
            assert.ok(r.v1.startsWith('77d6576238657b203b19ca42c18a0497') && r.v2.startsWith('fdbabe1c9d3472007856e7190d01e9fe') && r.v3.startsWith('7023bdcb3afd7348461c06cd81fd38eb'), 'RFC-Vektoren');
            const want = require('crypto').scryptSync('äöü ✓', Buffer.alloc(16, 9), 32, { N: 1 << 17, r: 8, p: 1, maxmem: 200 << 20 }).toString('hex');
            assert.strictEqual(r.a, want); assert.strictEqual(r.b, want);
            assert.strictEqual(r.weak, 'params');
            assert.ok(['aborted', 'memory', 'worker'].includes(r.stopped) && r.stopMs < 30000, 'Abbruch bei 1 GB: ' + r.stopped + ' ' + r.stopMs);
            assert.ok(r.steps > 2 && r.ticks > 2, 'Seite blieb bedienbar, Fortschritt kam');
            return 'Abbruch ' + r.stopped + ', Worker ' + Math.round(r.worker) + ' ms, ohne Worker ' + Math.round(r.main) + ' ms';
        });

        const uid = () => 'usr_' + require('crypto').randomBytes(8).toString('hex');
        const prepare = (p, u) => p.evaluate(async u2 => { window.s = await GChatStore.open({ uid: u2, confirmedAt: Date.now() }); if (!(await s.isSetUp())) await s.setup({ dev: {} }); return true; }, u);

        await scenario('Drei Tabs senden gleichzeitig je 100 Nachrichten: nie zweimal derselbe Zustand', async () => {
            const u = uid(), tabs = [page, await open(), await open()];
            for (const p of tabs) await prepare(p, u);
            // Kontakt mit dem echten Protokollkern
            await page.evaluate(async () => {
                const P = GChatProto, dev = await P.newDevice({ keys: s.keys, opkCount: 1 }), bob = await P.newDevice({ opkCount: 1 }), b = P.bundle(bob);
                await s.setup({ dev });
                const pin = { ik_sig: bob.idSig.pub, ik_dh: bob.idDh.pub };
                const i = await P.initiate(dev, P.emptyPeer(), b, { pin, device: await P.deviceId(bob.idSig.pub), keys: s.keys });
                await s.tx(async x => { x.put('peer', 'bob', i.peer); x.put('meta', 'pin', pin); });
            });
            for (const p of tabs.slice(1)) await p.evaluate(async u2 => { window.s = await GChatStore.open({ uid: u2 }); }, u);
            const sendAll = p => p.evaluate(async () => {
                const jobs = [];
                for (let i = 0; i < 100; i++) jobs.push(s.tx(async x => {
                    const r = await GChatProto.send(await x.get('peer', 'bob'), 'n' + i, { pin: await x.get('meta', 'pin') });
                    x.put('peer', 'bob', r.peer); await x.outbox({ to: 'bob', device: 'd', body: r.body });
                }));
                await Promise.all(jobs);
                return true;
            });
            await Promise.all(tabs.map(sendAll));
            // zwei Tabs leeren gleichzeitig den Ausgang: jede Nachricht geht genau einmal raus
            const drain = p => p.evaluate(async () => { const got = []; await s.flush(async e => { got.push(e.body); }); return got; });
            const [x, y] = await Promise.all([drain(tabs[1]), drain(tabs[2])]);
            const bodies = x.concat(y), ids = bodies.map(b => { const h = JSON.parse(b).h; return h.dh + ':' + h.n; });
            assert.strictEqual(bodies.length, 300);
            assert.strictEqual(new Set(ids).size, 300, '(dh,n) doppelt');
            assert.deepStrictEqual(bodies.map(b => JSON.parse(b).h.n), [...Array(300).keys()], 'Reihenfolge');
            await tabs[1].close(); await tabs[2].close();
            return '300 Nachrichten, 300 verschiedene (dh,n)';
        });

        await scenario('Absturz zwischen Speichern und Senden: nach dem Neuladen derselbe Chiffretext', async () => {
            const u = uid(), p = await open();
            await prepare(p, u);
            await p.evaluate(async () => { await s.tx(async x => { x.put('peer', 'n', 1); await x.outbox({ to: 'b', device: 'd', body: 'CHIFFRE-1' }); }); });
            // Senden läuft, Tab stirbt mittendrin
            p.evaluate(async () => { await s.flush(() => new Promise(() => {})); }).catch(() => {});
            await p.waitForTimeout(200);
            await p.close();
            const q = await open();
            await prepare(q, u);
            const got = await q.evaluate(async () => { const l = []; await s.flush(async e => { l.push(e.body); }); return l; });
            assert.deepStrictEqual(got, ['CHIFFRE-1']);
            await q.close();
        });

        await scenario('Neuladen mitten im Schreiben (6×): Sitzungsstand und Ausgang passen immer zusammen', async () => {
            const u = uid(), p = await open();
            await prepare(p, u);
            let last = 0;
            for (let round = 0; round < 6; round++) {
                await p.evaluate(() => {
                    (async () => { for (;;) await s.tx(async x => { const n = ((await x.get('peer', 'c')) || 0) + 1; x.put('peer', 'c', n); await x.outbox({ to: 'b', device: 'd', body: String(n) }); }); })().catch(() => {});
                });
                await p.waitForTimeout(40 + round * 37);
                await p.reload();
                await prepare(p, u);
                const r = await p.evaluate(async () => ({ n: (await s.get('peer', 'c')) || 0, box: (await s.list('outbox')).map(x => Number(x.value.body)), bad: (await s.list('outbox')).damaged.length }));
                assert.deepStrictEqual(r.box, [...Array(r.n).keys()].map(i => i + 1), 'Stand ' + r.n + ' / Ausgang ' + r.box.length);
                assert.strictEqual(r.bad, 0);
                assert.ok(r.n >= last);
                last = r.n;
            }
            await p.close();
            assert.ok(last > 5, 'es wurde geschrieben: ' + last);
            return last + ' Änderungen überstanden';
        });

        await scenario('Eingang übersteht das Neuladen; zwei Tabs stellen nicht gleichzeitig zu', async () => {
            const u = uid(), p = await open();
            await prepare(p, u);
            await p.evaluate(async () => { await s.tx(async x => { for (let i = 0; i < 5; i++) await x.inbox({ type: 'rkey', from: 'b', device: 'd', data: i }); }); });
            await p.close();
            const a = await open(), b = await open();
            await prepare(a, u); await prepare(b, u);
            const start = q => q.evaluate(() => {
                window.got = []; window.parallel = 0;
                s.setGate(async () => 'ok');
                s.on('rkey', async (f, d) => {
                    await navigator.locks.request('zaehler', { ifAvailable: true }, async l => { if (!l) window.parallel++; await new Promise(r => setTimeout(r, 20)); });
                    got.push(d);
                });
            });
            await Promise.all([start(a), start(b)]);
            // (waitForFunction taugt hier nicht: ein Promise gilt sofort als erfüllt)
            for (let i = 0; i < 100 && (await a.evaluate(async () => (await s.list('inbox')).length)) > 0; i++) await a.waitForTimeout(100);
            await a.waitForTimeout(200);
            const ga = await a.evaluate(() => [got, parallel]), gb = await b.evaluate(() => [got, parallel]);
            assert.deepStrictEqual(ga[0].concat(gb[0]).sort(), [0, 1, 2, 3, 4], 'zugestellt ' + JSON.stringify([ga, gb]));
            assert.strictEqual(ga[1] + gb[1], 0, 'gleichzeitig zugestellt');
            await a.close(); await b.close();
        });

        if (name === 'chromium') await scenario('Wirklich voller Speicher: nichts gesendet, was nicht gespeichert ist; danach geht es weiter', async () => {
            // eigener Kontext: Chromium merkt sich den freien Platz, die Grenze muss vor dem ersten Schreiben gelten
            const own = await browser.newContext(), p = await own.newPage(), u = uid();
            await p.goto(base);
            const cdp = await own.newCDPSession(p), origin = new URL(base).origin;
            await cdp.send('Storage.overrideQuotaForOrigin', { origin, quotaSize: 1000000 });
            await prepare(p, u);
            const r = await p.evaluate(async () => {
                const sent = []; let n = 0, err = null;
                const block = 'x'.repeat(40000);
                for (let i = 1; i <= 200 && !err; i++) {
                    try { await s.tx(async x => { x.put('peer', 'c', i); x.put('peer', 'fill' + i, C2(block)); await x.outbox({ to: 'b', device: 'd', body: String(i) }); }); n = i; }
                    catch (e) { err = e.code; }
                }
                const state = await s.get('peer', 'c'), box = (await s.list('outbox')).map(x => x.value.body);
                await s.flush(async e => { sent.push(e.body); }).catch(e => { err += '+' + e.code; });
                return { n, err, state, box: box.length, sent: sent.length };
                function C2(b) { return b + Math.random(); }
            });
            await cdp.send('Storage.overrideQuotaForOrigin', { origin });
            assert.ok(r.err && r.err.startsWith('quota'), JSON.stringify(r));
            assert.deepStrictEqual([r.state, r.box], [r.n, r.n], JSON.stringify(r));
            const later = await p.evaluate(async () => { await s.tx(async x => { x.put('peer', 'c', -1); }); const l = []; await s.flush(async e => { l.push(e.body); }); return [await s.get('peer', 'c'), (await s.list('outbox')).length]; });
            assert.deepStrictEqual(later, [-1, 0]);
            await own.close();
            return r.n + ' gespeichert, dann „' + r.err + '“, ' + r.sent + ' gesendet';
        });

        if (name === 'chromium') await scenario('Browser löscht die Website-Daten im Betrieb: „locked“, nichts wird mit altem Stand gesendet oder neu angelegt', async () => {
            const p = await open(), u = uid(), cdp = await context.newCDPSession(p);
            await prepare(p, u);
            await p.evaluate(async () => { await s.tx(async x => { x.put('peer', 'c', 1); await x.outbox({ to: 'b', device: 'd', body: '1' }); }); });
            await cdp.send('Storage.clearDataForOrigin', { origin: new URL(base).origin, storageTypes: 'indexeddb' });
            const r = await p.evaluate(async () => {
                const c = f => f().then(() => 'ging', e => e.code), sent = [];
                return [await c(() => s.tx(async x => { x.put('peer', 'c', 2); })), await c(() => s.flush(async e => { sent.push(e); })), await c(() => s.module.put('a', 1)), sent.length, (await StoreSuite.raw()).length];
            });
            assert.deepStrictEqual(r, ['locked', 'locked', 'locked', 0, 0]);
            await p.close();
        });

        await scenario('Alter Tab holt sein Konto nach einem Kontowechsel nicht zurück; neu geladen geht es', async () => {
            const A = uid(), B = uid(), a = await open();
            const go = (p, u2, extra) => p.evaluate(([x, e]) => GChatStore.open(Object.assign({ uid: x }, e)).then(async n => { window.s = n; if (!(await n.isSetUp())) await n.setup({ dev: { who: x } }); return 'offen'; }, e2 => e2.code + (e2.stale ? '/stale' : '')), [u2, extra || {}]);
            const alive = p => p.evaluate(() => s.get('dev', 'self').then(v => v.who, e => e.code));
            assert.strictEqual(await go(a, A), 'offen', 'neue Seite nach fremden Konten in älteren Seiten');
            const b = await open();
            assert.strictEqual(await go(b, B), 'offen');
            assert.deepStrictEqual([await alive(a), await alive(b)], ['locked', B]);
            assert.strictEqual(await go(a, A), 'locked/stale');
            assert.strictEqual(await go(a, A, { unlock: true }), 'locked/stale', 'auch nicht mit unlock');
            assert.strictEqual(await alive(b), B, 'neues Konto bleibt offen');
            await a.reload();
            assert.strictEqual(await go(a, A), 'offen', 'neu geladen (Server hat die Kennung frisch bestätigt)');
            assert.strictEqual(await go(b, B), 'locked/stale', 'jetzt ist der andere Tab der alte');
            // Uhr war kurz falsch (Zeit liegt in der Zukunft): niemand wird ausgesperrt
            await a.evaluate(() => new Promise((res, rej) => { const r = indexedDB.open('gchat'); r.onsuccess = () => { const x = r.result.transaction('ctl', 'readwrite'), c = x.objectStore('ctl'); c.get('current').onsuccess = ev => c.put(Object.assign(ev.target.result, { at: Date.now() + 9e9 }), 'current'); x.oncomplete = () => { r.result.close(); res(); }; x.onerror = rej; }; }));
            assert.strictEqual(await go(b, B), 'offen');
            await a.close(); await b.close();
        });

        await scenario('Sperren, Abmelden und Kontowechsel wirken im anderen Tab', async () => {
            const u = uid(), a = await open(), b = await open();
            await prepare(a, u); await prepare(b, u);
            await b.evaluate(() => { window.told = []; s.onLock(w => told.push(w)); });
            await a.evaluate(() => s.lock());
            await b.waitForFunction(() => told.includes('lock'), null, { timeout: 5000, polling: 50 });
            assert.strictEqual(await b.evaluate(() => s.module.put('a', 1).then(() => 'geschrieben', e => e.code)), 'locked');
            await a.evaluate(u2 => GChatStore.open({ uid: u2, unlock: true, confirmedAt: Date.now() }).then(n => { window.s = n; }), u);
            await prepare(a, uid());   // anderes Konto in Tab A
            assert.strictEqual(await b.evaluate(() => s.get('dev', 'self').then(() => 'gelesen', e => e.code)), 'locked');
            await a.close(); await b.close();
        });
    } finally { await browser.close(); server.close(); }
    const bad = noisy.filter(x => !/favicon\.ico/.test(x));   // die Testseite hat bewusst kein Symbol
    out(bad.length === 0, 'keine Fehler oder Warnungen auf der Konsole', bad.slice(0, 5).join(' | '));
    console.log((total - fails) + '/' + total + ' Prüfungen bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL Abbruch – ' + e.stack); process.exit(1); });
