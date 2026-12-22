// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B5 – Vertrauen und Chat-Ablauf in echten Browsern (Playwright): echter Speicher, Web Locks, zwei Tabs. Aufruf:
//   node tools/tests/gchat_core_browser.js [chromium|firefox|webkit]
// Die Seite kommt von einem kleinen Server auf localhost mit strenger CSP; der Schein-Briefkasten läuft in Node. Nichts geht ins Netz.
'use strict';
const assert = require('assert');
const fs = require('fs');
const http = require('http');
const path = require('path');
const F = require('./gchat_fake.js');
const Web = require('./gc_e2e_fake.js');

const ROOT = path.join(__dirname, '..', '..');
const FILES = ['gc-e2ecore.js', 'gchat-proto.js', 'gchat-store.js', 'gchat-trust.js', 'gchat-core.js', 'gc-e2e-bridge.js', 'gc-roomcrypt.js'].map(f => 'assets/js/' + f);
const CSP = "default-src 'none'; script-src 'self'; connect-src 'self'; require-trusted-types-for 'script'";
const A = F.U('a'), B = F.U('b');

(async () => {
    const server = http.createServer((q, r) => {
        const url = q.url.split('?')[0].slice(1);
        if (FILES.includes(url)) { r.writeHead(200, { 'content-type': 'text/javascript; charset=utf-8', 'content-security-policy': CSP }); r.end(fs.readFileSync(path.join(ROOT, url))); }
        else if (url === '') { r.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'content-security-policy': CSP }); r.end('<!doctype html><meta charset="utf-8"><title>test</title>' + FILES.map(f => '<script src="/' + f + '"></script>').join('')); }
        else { r.writeHead(404); r.end(); }
    });
    await new Promise(res => server.listen(0, '127.0.0.1', res));
    const base = 'http://localhost:' + server.address().port + '/', name = process.argv[2] || 'chromium';
    const box = F.mailbox(), web = Web.server(), noisy = [];
    web.rooms[7] = [A, B];
    const browser = await require('playwright')[name].launch();
    let fails = 0, n = 0;
    try {
        console.log(name + ' ' + browser.version());
        /** neuer Tab; context = derselbe Browser. window.chat ist danach angemeldet */
        const tab = async (context, uid, setup) => {
            const p = await context.newPage();
            p.on('console', m => { if ((m.type() === 'error' || m.type() === 'warning') && !m.text().includes('favicon.ico')) noisy.push(m.text()); });
            p.on('pageerror', e => noisy.push(String(e)));
            const wrap = fn => fn().then(v => ({ v }), e => ({ e: { message: e.message, code: e.code, status: e.status, retry: e.retry } }));
            await p.exposeFunction('nodeBox', (a, d) => wrap(() => box.api(uid)(a, d)));
            await p.exposeFunction('nodeSite', (a, d) => wrap(() => web.net(uid).call(a, d)));
            const start = async () => {
                await p.goto(base);
                await p.evaluate(async ([uid2, setup2]) => {
                    const un = async x => { const r = await x; if (r.e) throw Object.assign(new Error(r.e.message), r.e); return r.v; };
                    const net = { call: (a, d) => un(window.nodeBox(a, d || {})) };
                    window.store = await GChatStore.open({ uid: uid2, confirmedAt: Date.now() });
                    window.chat = GChatCore.create({ store, net });
                    if (setup2) await chat.setup();
                    const bridge = GcE2EBridge.create(chat.e2e, { call: (a, d) => un(window.nodeSite(a, d)) });
                    window.room = new GcRoomCrypt.RoomCrypt(bridge, { pauseMs: 1, againMs: 0 });
                    room.attach();
                    window.sync = async () => { await chat.poll(); await store.deliver(); };
                    window.texts = async peer => (await chat.history(peer)).filter(m => !m.sys).map(m => m.text);
                }, [uid, setup !== false]);
            };
            await start();
            return { p, start, run: (fn, arg) => p.evaluate(fn, arg) };
        };
        const scenario = async (label, fn) => {
            n++;
            try { const info = await fn(); console.log('ok   ' + label + (info ? ' – ' + info : '')); }
            catch (e) { fails++; console.log('FAIL ' + label + ' – ' + e.message.split('\n').slice(0, 3).join(' ') + (e.actual !== undefined ? ' ' + JSON.stringify(e.actual) : '')); }
        };
        const ctxA = await browser.newContext(), ctxB = await browser.newContext();
        let a, a2, b;
        await scenario('Einrichten, beide Richtungen, gleiche Sicherheitsnummer', async () => {
            a = await tab(ctxA, A); b = await tab(ctxB, B);
            await a.run(async to => { await chat.send(to, { text: 'hallo 🦊' }); }, B);
            await b.run(async from => { await sync(); await chat.send(from, { text: 'zurück' }); }, A);
            await a.run(async () => { await sync(); });
            assert.deepStrictEqual(await a.run(p => texts(p), B), ['hallo 🦊', 'zurück']);
            assert.deepStrictEqual(await b.run(p => texts(p), A), ['hallo 🦊', 'zurück']);
            const [x, y] = [await a.run(p => chat.safety(p), B), await b.run(p => chat.safety(p), A)];
            assert.ok(x.number && x.number === y.number);
        });
        await scenario('Zwei Tabs eines Browsers senden und holen gleichzeitig: nichts doppelt, kein Sitzungsstand zweimal', async () => {
            a2 = await tab(ctxA, A, false);
            const sendMany = (t, tag) => t.run(async ([to, tag2]) => { await Promise.all([...Array(8)].map((_, i) => chat.send(to, { text: tag2 + i }))); }, [B, tag]);
            await Promise.all([sendMany(a, 'x'), sendMany(a2, 'y')]);
            await b.run(async from => { await sync(); await Promise.all([1, 2, 3].map(i => chat.send(from, { text: 'b' + i }))); }, A);
            await Promise.all([a.run(() => sync()), a2.run(() => sync())]);
            await a.run(() => chat.flush());
            await b.run(() => sync());
            const got = await b.run(p => texts(p), A);
            for (const tag of ['x', 'y']) for (let i = 0; i < 8; i++) assert.strictEqual(got.filter(t => t === tag + i).length, 1, tag + i);
            const mine = await a.run(p => texts(p), B);
            for (let i = 1; i <= 3; i++) assert.strictEqual(mine.filter(t => t === 'b' + i).length, 1, 'b' + i);
            assert.strictEqual((await b.run(async () => (await store.list('msg')).filter(x => x.value.sys).length)), 0);
            const heads = box.calls.filter(c => c.a === 'send' && c.uid === A).flatMap(c => c.b.msgs.map(m => { const h = JSON.parse(m.body).h; return m.dev + h.dh + h.n; }));
            assert.strictEqual(new Set(heads).size, heads.length);
            return heads.length + ' Umschläge';
        });
        await scenario('Neu laden: Gerät, Sitzungen und Verlauf bleiben; private Schlüssel nicht auslesbar', async () => {
            const id = await a.run(async () => (await chat.status()).device);
            await a.start();
            assert.strictEqual(await a.run(async () => (await chat.status()).device), id);
            await a.run(async to => { await chat.send(to, { text: 'nach dem Laden' }); }, B);
            await b.run(() => sync());
            assert.ok((await b.run(p => texts(p), A)).includes('nach dem Laden'));
            const bad = await a.run(async () => {
                const rec = await store.get('dev', 'self'), keys = [rec.core.idSig.priv, rec.core.idDh.priv, rec.core.spk.priv];
                const out = [];
                for (const k of keys) if (k instanceof CryptoKey) { try { await crypto.subtle.exportKey('pkcs8', k); out.push('auslesbar'); } catch (e) { /* gut */ } } else if (!k.w) out.push('unbekannt');
                return out;
            });
            assert.deepStrictEqual(bad, []);
            return 'Schlüsselkasten ' + await a.run(() => store.keys.mode);
        });
        await scenario('Neues Gerät des Kontakts (verifiziert) wird nicht beliefert, bis „Annehmen“', async () => {
            const v = await a.run(p => chat.safety(p), B);
            await a.run(([p, shown]) => chat.verify(p, true, shown), [B, v.shown]);
            const b2 = await tab(await browser.newContext(), B), id = await b2.run(async () => (await chat.status()).device);
            await a.run(async to => { await chat.send(to, { text: 'nur alt' }); }, B);
            await b2.run(() => sync());
            assert.deepStrictEqual(await b2.run(p => texts(p), A), []);
            await a.run(([p, d]) => chat.decide(p, d, true), [B, id]);
            await a.run(async to => { await chat.send(to, { text: 'jetzt beide' }); }, B);
            await b2.run(() => sync());
            assert.deepStrictEqual(await b2.run(p => texts(p), A), ['jetzt beide']);
        });
        await scenario('Räume über die echte Anbindung: Schlüssel kommen an, auch während zwei Tabs abholen', async () => {
            for (const [t, uid] of [[a, A], [b, B]]) {
                const id = await t.run(async () => (await chat.status()).device);
                web.devices[uid] = [{ id, pub: box.devs[id].ik_sig }];
            }
            await a.run(() => room.send(7, { text: 'Raum eins' }));
            await b.run(() => sync());
            await Promise.all([a.run(() => sync()), a2.run(() => sync())]);
            const h = await b.run(async () => (await room.history(7)).items.map(m => [m.status, m.text]));
            assert.deepStrictEqual(h, [['ok', 'Raum eins']]);
        });
        await scenario('Sperren wirkt in allen Tabs', async () => {
            await a.run(() => store.lock());
            const code = await a2.run(async () => { try { await chat.e2e.open(); return ''; } catch (e) { return e.code; } });
            assert.strictEqual(code, 'locked');
        });
    } finally {
        await browser.close();
        server.close();
    }
    if (noisy.length) { fails++; console.log('FAIL Konsole: ' + noisy.slice(0, 5).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
