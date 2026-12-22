// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B8 – Kopplung: echte Dateien aus assets/js in Chromium ↔ echte Chat-Klasse der App (mit chatpair.js), Angriffe und Abbrüche.
// Ohne weitere Angabe gegen den Schein-Briefkasten (gchat_fake.js) als kleiner Webserver auf 127.0.0.1; gegen den echten PHP-Server über
// gchat_pair_server.php. Aufruf (Playwright, App-Quellen):  GCHAT_APP_BACKEND=<App>/backend node tools/tests/gchat_pair_browser.js
// Nur Testdaten, keine Konten, kein Netz außer 127.0.0.1.
'use strict';
const assert = require('assert');
const fs = require('fs');
const http = require('http');
const path = require('path');
const F = require('./gchat_fake.js');

const fake = !process.env.GCS;
const sleep = ms => new Promise(r => { setTimeout(r, ms); });
const SCRIPTS = ['gc-e2ecore', 'gchat-proto', 'gchat-store', 'gchat-trust', 'gchat-core', 'gn-scrypt', 'gchat-backup', 'gchat-pair'];
if (!process.env.GCHAT_APP_BACKEND || !fs.existsSync(path.join(process.env.GCHAT_APP_BACKEND, 'chatpair.js'))) { console.log('--   GCHAT_APP_BACKEND fehlt – übersprungen'); process.exit(0); }

/** Schein-Briefkasten als Webserver: Browser = Cookie gcstest (gchatapi.php), App = Token (nexuschat.php) */
async function fakeServer() {
    const box = F.mailbox(), people = {};
    for (const [k, c] of [['ann', 'a'], ['bob', 'b'], ['cat', 'c']]) people[k] = { user: k, vrc: F.U(c), token: 'tok-' + k };
    const byUser = Object.fromEntries(Object.values(people).map(p => [p.user, p])), byToken = Object.fromEntries(Object.values(people).map(p => [p.token, p]));
    const server = http.createServer((req, res) => {
        const url = new URL(req.url, 'http://x');
        if (url.pathname === '/') { res.writeHead(200, { 'Content-Type': 'text/html', 'Content-Security-Policy': "default-src 'none'; script-src 'self'; worker-src 'self'; connect-src 'self'; require-trusted-types-for 'script'" }); return res.end('<!doctype html><meta charset=utf-8><title>t</title>' + SCRIPTS.map(f => '<script src=/assets/js/' + f + '.js></script>').join('')); }
        if (/^\/assets\/js\/g[a-z0-9-]+\.js$/.test(url.pathname)) { res.writeHead(200, { 'Content-Type': 'text/javascript' }); return res.end(fs.readFileSync(path.join(__dirname, '..', '..', url.pathname))); }
        const parts = [];
        req.on('data', d => parts.push(d));
        req.on('end', async () => {
            const reply = (status, o) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(o)); };
            try {
                const web = url.pathname === '/gchatapi.php', body = JSON.parse(Buffer.concat(parts).toString() || '{}');
                const who = web ? byUser[(/gcstest=(\w+)/.exec(req.headers.cookie || '') || [])[1]] : byToken[body.token];
                if (!who) return reply(401, { error: 'locked', code: 'locked' });
                delete body.token;
                if (web && url.searchParams.get('a').startsWith('backup_')) return reply(200, backup(who, url.searchParams.get('a'), body));
                reply(200, await box.api(who.vrc, web)(url.searchParams.get('a'), body));
            } catch (e) { reply(e.status || 400, { error: e.message, code: e.code }); }
        });
    });
    const backups = {};
    const backup = (who, a, b) => {
        const mine = backups[who.vrc] = backups[who.vrc] || {};
        if (a === 'backup_put') { const have = mine[b.device] ? mine[b.device].ver : 0; mine[b.device] = { ver: have + 1, data: b.data }; return { ver: have + 1 }; }
        if (a === 'backup_list') return { items: Object.entries(mine).map(([device, x]) => ({ device, ver: x.ver })) };
        return mine[b.device] || {};
    };
    await new Promise(r => { server.listen(0, '127.0.0.1', r); });
    return { base: 'http://127.0.0.1:' + server.address().port, people, box, close: () => { server.closeAllConnections(); server.close(); } };
}

(async () => {
    const world = fake ? await fakeServer() : JSON.parse(process.env.GCS), { base, people } = world, { ann, bob, cat } = people;
    process.env.NEXUS_CHAT_BASE = base;
    process.env.NEXUS_GCHAT_URL = base + '/';
    const { Chat } = require(path.resolve(process.env.GCHAT_APP_BACKEND, 'chat.js'));
    const appClient = p => {
        const mem = {}, notes = [], c = new Chat({ db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: p.token, account: { vrc_id: p.vrc } }) }, vrc: { friendList: () => [] }, tools: { host: { notify: (...n) => notes.push(n) } } },
            { encrypt: s => s, decrypt: s => s });
        c.sig.available = () => false; c.sig.device = async () => null;
        c.sync = async () => { c.helloAt = 0; c.put(c.key('chat_heal'), {}); await c.poll(); };
        c.got = (who, me) => (c.convs()[who] || []).filter(m => !m.sys && m.me === me).map(m => m.text);
        c.mem = mem; c.notes = notes;
        return c;
    };
    const browser = await require('playwright').chromium.launch(), noisy = [];
    let fails = 0, n = 0;
    /** ein Browser-Profil (eigener Speicher); fresh = noch kein Gerät */
    const tab = async p => {
        const ctx = await browser.newContext();
        await ctx.addCookies([{ name: 'gcstest', value: String(p.user), url: base }]);
        const page = await ctx.newPage();
        page.on('pageerror', e => noisy.push(String(e)));
        const x = { page, ctx, run: (fn, arg) => page.evaluate(fn, arg) };
        x.load = async (hash) => {
            await page.goto(base + '/' + (hash || ''));
            await page.evaluate(async ([uid, user]) => {
                window.csrf = 'tok-' + user;
                window.net = GChatCore.httpNet('gchatapi.php', () => window.csrf);
                window.store = await GChatStore.open({ uid, confirmedAt: Date.now() });
                window.chat = GChatCore.create({ store, net });
                window.code = GChatPair.takeCode(location, history);
                window.z = [];
                window.pairStart = (input, opts) => {
                    const o = opts || {}, asked = window.asked = [];
                    const bk = GChatBackup.create({ store, net, publish: () => chat.publish() });
                    const words = (o.backup || []).slice();
                    window.pair = GChatPair.create(Object.assign({ store, chat, net, pollMs: o.pollMs || 700, onState: s => z.push(s) },
                        o.backup ? { backup: async e => { asked.push(e ? e.code : ''); const w = words.shift(); return w === undefined ? null : { bk, secret: w, kind: 'password' }; } } : {}));
                    window.done = pair.run(input);
                };
            }, [p.vrc, p.user]);
        };
        await x.load();
        x.start = (code, opts) => x.run(([c, o]) => pairStart(c, o), [code, opts || null]);
        x.result = () => x.run(() => done);
        x.states = () => x.run(() => z.map(s => s.step));
        x.number = async () => { await page.waitForFunction(() => z.some(s => s.step === 'number' || s.step === 'error'), null, { timeout: 30000 }); return x.run(() => (z.find(s => s.step === 'number') || {}).number || ''); };
        x.setUp = () => x.run(() => store.isSetUp());
        return x;
    };
    /** App-Seite weiterdrehen, bis der Schritt erreicht ist */
    const drive = async (app, ...steps) => {
        let s;
        for (let i = 0; i < 80; i++) {
            s = await app.pair.state();
            if (steps.includes(s.step)) return s;
            await sleep(400);
        }
        throw new Error('App hängt bei ' + JSON.stringify(s));
    };
    const codeOf = s => s.code.replace(/-/g, '');
    const pairUp = async (app, t, opts, start) => {
        const s = await app.pair.start(start || {});
        await t.start(codeOf(s), opts);
        await drive(app, 'number', 'failed');
        const number = await t.number();
        await app.pair.number(number);
        const end = await drive(app, 'done', 'failed', 'expired');
        const r = await t.result();
        return { r, end, number };
    };
    const t = async (label, fn) => {
        n++;
        if (!fake) await fetch(base + '/reset');   // die Stunden-Grenzen (10 Kopplungen je Konto) gelten hier je Prüfung
        try { const x = await fn(); console.log('ok   ' + label + (x ? ' – ' + x : '')); } catch (e) { fails++; console.log('FAIL ' + label + ' – ' + String(e.stack).split('\n').slice(0, 8).join(' ')); }
    };
    const A = ann.vrc, B = bob.vrc;
    let app, app2, bobApp, web;
    try {
        await t('Glücksfall (Code aus der Adresse, sofort entfernt): Zahl in der App eintippen → Zertifikat, Vertrauensliste, Verlauf, danach Nachrichten', async () => {
            app = appClient(ann); bobApp = appClient(bob);
            await app.device(); await bobApp.device();
            await bobApp.send(A, 'vor der Kopplung'); await app.sync(); await app.send(B, 'meine Antwort'); await bobApp.sync();
            const open = await app.open(B);
            await app.action('chat_verify', { uid: B, safety: open.safety });
            const s = await app.pair.start({ history: true });
            assert.ok(s.url.endsWith('#k=' + codeOf(s)) && s.rows.length > 20 && s.expires_in > 170);
            web = await tab(ann);
            await web.load('#k=' + codeOf(s));
            assert.strictEqual(await web.run(() => location.href.includes(window.code) || location.hash), '');
            await web.start(await web.run(() => code));
            const num = await drive(app, 'number', 'failed');
            assert.strictEqual(num.step, 'number', num.error);
            assert.ok(!JSON.stringify(num).includes(await web.number()), 'die App zeigt die Zahl nicht an');
            await app.pair.number((await web.number()).replace(/(...)/, '$1 '));
            const end = await drive(app, 'done', 'failed'), r = await web.result();
            assert.deepStrictEqual([end.step, end.confirmed, r.step, r.result && r.result.published, r.result && r.result.confirmed], ['done', true, 'done', true, true], JSON.stringify(r));
            assert.strictEqual(r.result.history, 2);
            const me = await web.run(async () => (await chat.status()).device), appDev = (await app.device()).id;
            assert.deepStrictEqual([app.trust.pin(A, me).st, app.trust.pin(A, me).how], ['ok', 'pair']);
            const pins = await web.run(async ([a, b]) => ({ own: await store.get('pin', a), bob: await store.get('pin', b) }), [A, B]);
            assert.deepStrictEqual([pins.own.dev[appDev].st, pins.own.dev[appDev].how, pins.bob.verified], ['ok', 'pair', true]);
            assert.strictEqual((await web.run(async a => (await net.call('devices', { uid: a })).devices, A)).find(d => d.device === me).cert.by, appDev);
            await bobApp.send(A, 'nach der Kopplung'); await app.sync(); await web.run(async () => { await chat.poll(); });
            assert.deepStrictEqual(await web.run(async b => (await chat.history(b)).filter(m => !m.sys).map(m => m.text), B), ['vor der Kopplung', 'meine Antwort', 'nach der Kopplung']);
            await web.run(async b => { await chat.send(b, { text: 'aus dem Browser' }); }, B);
            await app.sync(); await bobApp.sync(); await bobApp.sync();
            assert.ok(bobApp.got(A, false).includes('aus dem Browser') && app.got(B, true).includes('aus dem Browser'), 'Abgleich eigener Geräte');
        });
        await t('Kontakt (App) erkennt das neue Gerät am Zertifikat: verglichen bleibt verglichen, gesendet wird auch an den Browser', async () => {
            const open = await bobApp.open(A);
            await bobApp.action('chat_verify', { uid: A, safety: open.safety });
            const c = await tab(ann), before = Object.keys(bobApp.known()[A].dev).length;
            const x = await pairUp(app, c);
            assert.strictEqual(x.r.step, 'done', JSON.stringify(x.r));
            assert.strictEqual(x.r.result.history, 0, 'ohne Häkchen kein Verlauf');
            await bobApp.send(A, 'an alle drei'); await c.run(async () => { await chat.poll(); });
            const id = await c.run(async () => (await chat.status()).device), pin = bobApp.trust.pin(A, id);
            assert.deepStrictEqual([pin.st, pin.how, bobApp.known()[A].verified], ['ok', 'cert', true]);
            assert.strictEqual(Object.keys(bobApp.known()[A].dev).length, before + 1);
            assert.ok((await c.run(async b => (await chat.history(b)).map(m => m.text), B)).includes('an alle drei'));
            await c.ctx.close();
        });
        await t('Falsche Zahl: dreimal, dann Abbruch – nichts gespeichert, die App vertraut dem Browser nicht', async () => {
            const c = await tab(ann), pinsBefore = JSON.stringify(app.known()[A].dev), s = await app.pair.start({});
            await c.start(codeOf(s));
            await drive(app, 'number');
            const right = await c.number(), wrong = String((Number(right) + 1) % 1000000).padStart(6, '0');
            await assert.rejects(app.pair.number('12'), /sechs Ziffern/);
            assert.strictEqual((await app.pair.number(wrong)).tries_left, 2);
            assert.strictEqual((await app.pair.number(wrong)).tries_left, 1);
            assert.strictEqual((await app.pair.number(wrong)).step, 'failed');
            await assert.rejects(app.pair.number(right), /keine Zahl erwartet/);
            const r = await c.result();
            assert.deepStrictEqual([r.step, r.code], ['error', 'gone'], JSON.stringify(r));
            assert.strictEqual(await c.setUp(), false);
            assert.strictEqual(JSON.stringify(app.known()[A].dev), pinsBefore);
            await c.ctx.close();
        });
        await t('Abbruch in der App in jedem Schritt: Browser bekommt „gibt es nicht“, nichts gespeichert', async () => {
            for (const at of ['code', 'connect', 'number']) {
                const c = await tab(ann), s = await app.pair.start({});
                if (at !== 'code') { await c.start(codeOf(s)); await drive(app, at === 'connect' ? 'connect' : 'number', 'number'); }
                await app.pair.cancel();
                if (at === 'code') await c.start(codeOf(s));
                const r = await c.result();
                assert.deepStrictEqual([r.step, r.code], ['error', 'gone'], at + ' ' + JSON.stringify(r));
                assert.strictEqual(await c.setUp(), false, at);
                await c.ctx.close();
            }
        });
        await t('Abbruch im Browser (auch beim Warten auf m4), Neuladen: nichts gespeichert; derselbe Code ist danach verbraucht; alte Kennung', async () => {
            const c = await tab(ann), s = await app.pair.start({});
            await c.start(codeOf(s));
            await drive(app, 'number'); await c.number();
            assert.strictEqual(await c.run(() => pair.cancel()), true);
            assert.strictEqual((await c.result()).step, 'cancelled');
            assert.strictEqual(await c.setUp(), false);
            await c.load();
            await c.start(codeOf(s));
            const r = await c.result();
            assert.deepStrictEqual([r.step, r.code], ['error', 'used'], JSON.stringify(r));
            await app.pair.cancel();
            const s2 = await app.pair.start({}), s3 = await app.pair.start({});   // der zweite Code verdrängt den ersten
            await c.load(); await c.start(codeOf(s2));
            assert.strictEqual((await c.result()).code, 'gone');
            await c.load(); await c.start(codeOf(s3));
            await drive(app, 'number');
            await c.load();   // Neuladen mitten in der Kopplung
            assert.strictEqual(await c.setUp(), false);
            await app.pair.cancel();
            await c.start('keincode');
            assert.strictEqual((await c.result()).code, 'code');
            await c.ctx.close();
        });
        await t('Zwei Browser mit demselben Code: nur der erste bekommt eine Zahl; fremdes Konto kommt an den Code nicht heran', async () => {
            const c1 = await tab(ann), c2 = await tab(ann), other = await tab(bob), s = await app.pair.start({});
            await other.start(codeOf(s));
            assert.strictEqual((await other.result()).code, 'gone');
            await c1.start(codeOf(s)); await drive(app, 'connect', 'number');
            await c2.start(codeOf(s));
            const r2 = await c2.result();
            assert.deepStrictEqual([r2.step, r2.code, (await c2.states()).includes('number')], ['error', 'used', false], JSON.stringify(r2));
            await app.pair.cancel(); await c1.result();
            for (const c of [c1, c2, other]) await c.ctx.close();
        });
        await t('Server verfälscht oder vertauscht Nachrichten (m1 zur App, m2 zum Browser, m4) → Abbruch, nichts übernommen', async () => {
            // m1 verändert
            let c = await tab(ann), s = await app.pair.start({});
            const flip = msg => { const m = JSON.parse(msg); m.b = (m.b[10] === 'A' ? 'B' : 'A') === m.b[10] ? m.b : m.b.slice(0, 10) + (m.b[10] === 'A' ? 'B' : 'A') + m.b.slice(11); return JSON.stringify(m); };
            await c.page.route('**/gchatapi.php?a=pair_put', async r => { const b = r.request().postDataJSON(); if (b.step === 1) b.msg = flip(b.msg); await r.continue({ postData: JSON.stringify(b) }); });
            await c.start(codeOf(s));
            const a = await drive(app, 'failed', 'number');
            assert.strictEqual(a.step, 'failed');
            assert.strictEqual((await c.result()).code, 'gone');
            await c.ctx.close();
            // der Browser bekommt statt m2 seine eigene m1 (vertauscht) bzw. ein verändertes m2 / m4
            for (const [step, how] of [['2', 'swap'], ['2', 'flip'], ['4', 'flip']]) {
                c = await tab(ann); s = await app.pair.start({});
                await c.page.route('**/gchatapi.php?a=pair_get', async r => {
                    const res = await r.fetch(), d = await res.json();
                    if (d.msgs && d.msgs[step]) d.msgs[step] = how === 'swap' ? d.msgs['1'] : flip(d.msgs[step]);
                    await r.fulfill({ response: res, json: d });
                });
                await c.start(codeOf(s));
                if (step === '4') { await drive(app, 'number'); await app.pair.number(await c.number()); }
                else await drive(app, 'connect', 'number', 'failed');
                const r = await c.result();
                assert.deepStrictEqual([r.step, r.code, await c.setUp()], ['error', 'mac', false], step + how + JSON.stringify(r));
                await app.pair.cancel();
                await c.ctx.close();
            }
        });
        await t('m2 mit freien Bytes, aber richtigem Siegel (wer den Code kennt) → Abbruch ohne Zahl', async () => {
            const G = require('../../assets/js/gchat-pair.js'), C = require('../../assets/js/gc-e2ecore.js');
            const c = await tab(ann), s = await app.pair.start({}), k = await G.keys(codeOf(s));
            await c.page.route('**/gchatapi.php?a=pair_get', async r => {
                const res = await r.fetch(), d = await res.json();
                if (d.msgs && d.msgs['2']) { const m = await G.unwrap(k.km, 2, k.pid, d.msgs['2']); d.msgs['2'] = await G.wrap(k.km, 2, k.pid, Object.assign({}, m.obj, { x: 1 })); }
                await r.fulfill({ response: res, json: d });
            });
            await c.start(codeOf(s));
            await drive(app, 'connect', 'number');
            const x = await c.result();
            assert.deepStrictEqual([x.step, x.code, (await c.states()).includes('number'), await c.setUp()], ['error', 'mac', false, false], JSON.stringify(x));
            await app.pair.cancel(); await c.ctx.close();
        });
        await t('Ablauf: nach 3 Minuten ist der Code auf beiden Seiten tot', async () => {
            const c = await tab(ann), s = await app.pair.start({});
            app.pair.now = () => Date.now() + 181000;
            const a = await app.pair.state();
            app.pair.now = () => Date.now();
            assert.strictEqual(a.step, 'expired');
            await c.run(() => { const real = Date.now; let skew = 0; Date.now = () => real() + skew; setTimeout(() => { skew = 181000; }, 1500); });
            const s2 = await app.pair.start({});
            await c.start(codeOf(s2));
            const r = await c.result();
            assert.deepStrictEqual([r.step, r.code, await c.setUp()], ['error', 'expired', false], JSON.stringify(r));
            await app.pair.cancel(); await c.ctx.close();
        });
        await t('Mit Sicherung: erst zu schwaches Passwort (noch einmal gefragt), dann gespeichert; Schlüssel wie in m1', async () => {
            const catApp = appClient(cat);
            await catApp.device();
            const c = await tab(cat), s = await catApp.pair.start({});
            await c.start(codeOf(s), { backup: ['kurz', 'ein langes Test-Passwort 2026!'] });
            await drive(catApp, 'number', 'failed');
            const number = await c.number();
            assert.deepStrictEqual(await c.run(() => [asked, z[0].step]), [['', 'weak'], 'connect'], 'gefragt vor der ersten Nachricht');
            await catApp.pair.number(number);
            await drive(catApp, 'done', 'failed');
            const x = { r: await c.result() };
            assert.strictEqual(x.r.step, 'done', JSON.stringify(x.r));
            assert.deepStrictEqual([x.r.result.backup, await c.run(() => asked)], ['saved', ['', 'weak']]);
            const id = await c.run(async () => (await chat.status()).device);
            assert.strictEqual(catApp.trust.pin(cat.vrc, id).st, 'ok');
            assert.ok((await c.run(() => net.call('backup_list', {}))).items.some(i => i.device === id));
            await catApp.send(B, 'mit Sicherung'); await bobApp.sync();
            await c.run(async () => { await chat.poll(); });
            assert.ok((await c.run(async b => (await chat.history(b)).map(m => m.text), B)).includes('mit Sicherung'));
            await c.ctx.close();
        });
        await t('Browser schon eingerichtet: Kopplung bestätigt das vorhandene Gerät (setCert), auch die App nimmt es an', async () => {
            const catApp = appClient(cat);
            await catApp.device();
            const c = await tab(cat);
            await c.run(async () => { await chat.setup(); });
            const id = await c.run(async () => (await chat.status()).device);
            await catApp.ownDevices();
            assert.strictEqual(catApp.trust.pin(cat.vrc, id).st, 'new');
            const x = await pairUp(catApp, c);
            assert.strictEqual(x.r.step, 'done', JSON.stringify(x.r));
            assert.deepStrictEqual([await c.run(async () => (await chat.status()).device), catApp.trust.pin(cat.vrc, id).st], [id, 'ok']);
            assert.ok((await c.run(w => net.call('devices', { uid: w }), cat.vrc)).devices.find(d => d.device === id).cert.by);
            await c.ctx.close();
        });
        await t('Sicherung: fertiger Eintrag, der nicht zu den Schlüsseln passt, wird abgelehnt', async () => {
            const c = await tab(bob);
            const code = await c.run(async () => {
                const P = GChatProto, x = await P.newBackupPair('X25519'), s = await P.newBackupPair('Ed25519'), core = await P.newDevice({ keys: store.keys });
                core.idDh.pub = x.pub;
                const bk = GChatBackup.create({ store, net, publish: () => chat.publish() });
                try { await bk.create({ secret: 'ein langes Test-Passwort 2026!', kind: 'password', prepared: { x, s, record: { v: 1, core, id: await P.deviceId(s.pub) } } }); return 'gespeichert'; }
                catch (e) { return [e.code, await store.isSetUp()]; }
            });
            assert.deepStrictEqual(code, ['args', false]);
            await c.ctx.close();
        });
        await t('Im Browser entfernt („devrev“): die App beliefert das Gerät nicht mehr', async () => {
            const catApp = appClient(cat);
            await catApp.device();
            const one = await tab(cat), two = await tab(cat);
            assert.strictEqual((await pairUp(catApp, one)).r.step, 'done');
            assert.strictEqual((await pairUp(catApp, two)).r.step, 'done');
            const id = await two.run(async () => (await chat.status()).device);
            assert.strictEqual(catApp.trust.pin(cat.vrc, id).st, 'ok');
            await one.run(async d => { await chat.poll(); await chat.ownDevices(); await chat.removeDevice(d); await chat.flush(); }, id);
            await catApp.sync();
            assert.deepStrictEqual([catApp.trust.pin(cat.vrc, id).st, catApp.trust.pin(cat.vrc, id).how], ['no', 'rev']);
            await one.ctx.close(); await two.ctx.close();
        });
        await t('Widerruf in beide Richtungen sichtbar: Kontakt im Browser sieht Zeile und „nicht mehr verglichen“; App-Entfernen kommt an', async () => {
            const bobWeb = await tab(bob), catApp = appClient(cat), cat2 = appClient(cat), C = cat.vrc;
            await catApp.device();
            await bobWeb.run(async () => { await chat.setup(); });
            await cat2.device();
            await catApp.ownDevices(); await cat2.ownDevices();
            const one = (await catApp.device()).id, two = (await cat2.device()).id;
            catApp.decide(C, two, true); cat2.decide(C, one, true);
            await bobWeb.run(async u => { const s = await chat.safety(u); await chat.verify(u, true, s.shown); }, C);
            await catApp.send(B, 'vor dem Entfernen'); await bobWeb.run(async () => { await chat.poll(); });
            await catApp.action('chat_device_remove', { device: two });
            await catApp.revTick();
            await bobWeb.run(async () => { await chat.poll(); });
            const x = await bobWeb.run(async u => ({ s: await chat.safety(u), lines: (await chat.history(u)).filter(m => m.kind === 'rev').map(m => m.text), pin: await store.get('pin', u) }), C);
            assert.deepStrictEqual([x.lines, x.s.verified, x.s.changed, x.s.why, x.pin.verified, x.pin.dev[two].st], [['Diese Person hat ein Gerät entfernt – neue Sicherheitsnummer.'], false, true, 'rev', true, 'no']);
            const again = await bobWeb.run(async u => { const s = await chat.safety(u); await chat.verify(u, true, s.shown); return chat.safety(u); }, C);
            assert.deepStrictEqual([again.verified, again.changed], [true, false]);
            await bobWeb.ctx.close();
        });
        await t('Browser entfernt ein Gerät: Blockierte bekommen keine Meldung; unpassender Schlüssel wird nie weitergemeldet', async () => {
            const catApp = appClient(cat), C = cat.vrc;
            await catApp.device();
            const one = await tab(cat), two = await tab(cat);
            // höchstens 4 Browser je Konto: die aus den Prüfungen davor entfernen
            await one.run(async me => { for (const d of (await net.call('devices', { uid: me })).devices) if (d.kind === 'web') await net.call('remove', { device: d.device }); }, C);
            await one.run(async () => { await chat.setup(); }); await two.run(async () => { await chat.setup(); });
            const r = await one.run(async ([me, dev, bob]) => {
                const real = net.call, sent = [];
                await chat.ownDevices();
                await net.call('block', { uid: bob, on: true }).catch(() => {});
                net.call = (a, d, o) => (a === 'blocks' ? Promise.resolve({ items: [{ uid: bob }] }) : real(a, d, o));
                await store.tx(async t => { t.put('pin', bob, { v: 1, verified: false, dev: {} }); });
                const out = await chat.removeDevice(dev);
                const to = (await store.list('redo')).map(x => x.value.to).concat((await chat.pending()).map(x => x.to));
                // unter dieser ID ein anderer Schlüssel, kein Pin: entfernt, aber nichts gemeldet
                await store.tx(async t => { const p = await t.get('pin', me); delete p.dev[dev]; t.put('pin', me, p); });
                net.call = async (a, d, o) => { if (a === 'remove') return { ok: true, gone: true }; const x = await real(a, d, o); if (a === 'devices') x.devices = [{ device: dev, ik_sig: btoa('x'.repeat(32)) }]; return x; };
                const bad = await chat.removeDevice(dev);
                net.call = real;
                await net.call('block', { uid: bob, on: false }).catch(() => {});
                return { out, to, bad };
            }, [C, await two.run(async () => (await chat.status()).device), B]);
            assert.deepStrictEqual([r.out.told, r.to.includes(B), r.bad.told], [true, false, false], JSON.stringify(r));
            await one.ctx.close(); await two.ctx.close();
        });
        await t('App wurde anderswo entfernt (410): Meldung, Schlüssel verworfen, Verlauf bleibt, neu nur auf Klick', async () => {
            app2 = appClient(ann);
            await app2.device();
            const old = (await app.device()).id;
            await app2.action('chat_device_remove', { device: old });
            await assert.rejects(app.sync(), e => e.code === 'removed');
            assert.strictEqual(app.removed(), true);
            assert.deepStrictEqual([app.mem['chat_dev:' + A], app.mem['chat_sess:' + A]], ['', '']);
            assert.ok(app.got(B, false).includes('vor der Kopplung'), 'Verlauf bleibt');
            assert.strictEqual(app.notes.filter(x => /entfernt/.test(x[0])).length, 1);
            await assert.rejects(app.device(), e => e.code === 'removed');
            assert.strictEqual((await app.action('chat_list', {})).removed, true);
            const again = await app.action('chat_setup_again', {});
            assert.ok(!again.removed && app.removed() === false);
            assert.notStrictEqual((await app.device()).id, old);
        });
        await t('Keine Fehler in den Seiten', async () => { assert.deepStrictEqual(noisy, []); });
    } finally {
        await browser.close();
        if (fake) world.close();
    }
    console.log(fails ? fails + ' von ' + n + ' fehlgeschlagen' : 'alle ' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})();
