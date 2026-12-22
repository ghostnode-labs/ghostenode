// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B5 – Teil von gchat_core_server.php (startet Server und Testkonten; dort steht der Aufruf).
'use strict';
const assert = require('assert');
const path = require('path');
const { base, people } = JSON.parse(process.env.GCS), { ann, bob, cat } = people, A = ann.vrc, B = bob.vrc;
process.env.NEXUS_CHAT_BASE = base;
const { Chat } = require(path.resolve(process.env.GCHAT_APP_BACKEND, 'chat.js'));

/** echte Chat-Klasse der App mit echtem Netzaufruf (nexuschat.php, Token) */
function appClient(p) {
    const mem = {}, c = new Chat({ db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: p.token, account: { vrc_id: p.vrc } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } },
        { encrypt: s => s, decrypt: s => s });
    if (c.sig) { c.sig.available = () => false; c.sig.device = async () => null; }
    c.sync = async () => { c.helloAt = 0; if (c.trust) c.put(c.key('chat_heal'), {}); await c.poll(); };
    c.list2 = me => Object.values(c.convs()).flat().filter(m => !m.sys && m.me === me).map(m => m.text);
    c.bad = () => Object.values(c.convs()).flat().filter(m => m.sys).map(m => m.text);
    return c;
}

(async () => {
    const browser = await require('playwright').chromium.launch(), noisy = [];
    let fails = 0, n = 0;
    const tab = async (p, setup) => {
        const ctx = await browser.newContext(), login = v => ctx.addCookies([{ name: 'gcstest', value: String(v), url: base }]);
        await login(p.user);
        const page = await ctx.newPage();
        page.on('pageerror', e => noisy.push(String(e)));
        await page.goto(base + '/');
        await page.evaluate(async ([uid, user, setup2]) => {
            window.csrf = 'tok-' + user;
            window.net = GChatCore.httpNet('gchatapi.php', () => window.csrf);
            window.store = await GChatStore.open({ uid, confirmedAt: Date.now() });
            window.chat = GChatCore.create({ store, net });
            if (setup2) await chat.setup();
            window.tryIt = async fn => { try { await fn(); return null; } catch (e) { return { status: e.status, code: e.code, retry: !!e.retry, net: !!e.net }; } };
            window.texts = async (who, me) => (await chat.history(who)).filter(m => !m.sys && m.me === me).map(m => m.text);
            window.errors = async () => (await store.list('msg')).filter(x => x.value.sys).map(x => x.value.text);
        }, [p.vrc, p.user, setup !== false]);
        return { page, ctx, login, run: (fn, arg) => page.evaluate(fn, arg) };
    };
    const t = async (label, fn) => {
        n++;
        try { const x = await fn(); console.log('ok   ' + label + (x ? ' – ' + x : '')); } catch (e) { fails++; console.log('FAIL ' + label + ' – ' + String(e.stack).split('\n').slice(0, 7).join(' ')); }
    };
    let a, a2, bobApp;
    const send = (x, text) => x.run(([to, s]) => chat.send(to, { text: s }), [B, text]), poll = x => x.run(async () => { await chat.poll(); });
    try {
        await t('Einrichten über gchatapi.php, Rundlauf Browser ↔ App in beide Richtungen, gleiche Sicherheitsnummer', async () => {
            bobApp = appClient(bob); await bobApp.device();
            a = await tab(ann);
            for (let i = 0; i < 5; i++) { await send(a, 'zur App ' + i + ' äöü 🦊'); await bobApp.sync(); await bobApp.send(A, 'zum Browser ' + i + ' ß✓'); await poll(a); }
            assert.deepStrictEqual(bobApp.list2(false), [...Array(5)].map((_, i) => 'zur App ' + i + ' äöü 🦊'));
            assert.deepStrictEqual(await a.run(w => texts(w, false), B), [...Array(5)].map((_, i) => 'zum Browser ' + i + ' ß✓'));
            const o = await bobApp.open(A), v = await a.run(w => chat.safety(w), B);
            assert.ok(o.safety && o.safety === v.number);
            await poll(a);
            assert.ok((await a.run(w => chat.history(w), B)).filter(m => m.me).every(m => m.read), 'Gelesen der App kommt an');
            assert.deepStrictEqual([bobApp.bad(), await a.run(() => errors())], [[], []]);
        });
        await t('Reagieren, Bearbeiten, Löschen in beide Richtungen', async () => {
            const m = await a.run(w => chat.send(w, { text: 'zu ändern' }), B);
            await bobApp.sync();
            await bobApp.control(A, { t: 'react', ref: m.id, emoji: '🔥', on: true });
            await a.run(([w, r]) => chat.edit(w, r, 'geändert'), [B, m.id]);
            await bobApp.sync(); await poll(a);
            assert.strictEqual(bobApp.msgOf(A, m.id).text, 'geändert');
            assert.deepStrictEqual((await a.run(w => chat.history(w), B)).find(x => x.id === m.id).reacts, { '🔥': ['them'] });
            await a.run(([w, r]) => chat.remove(w, r), [B, m.id]);
            await bobApp.sync();
            assert.ok(bobApp.msgOf(A, m.id).deleted);
        });
        await t('Antwort auf „send“ geht verloren (Server hat sie ausgeführt): nächster Versuch, nichts doppelt', async () => {
            const lose = async r => { await r.fetch(); await r.abort('connectionreset'); };
            await a.page.route('**/gchatapi.php?a=send', lose);
            await send(a, 'verloren 1'); await send(a, 'verloren 2');
            assert.strictEqual(await a.run(async () => (await chat.pending()).length), 2);
            await a.page.unroute('**/gchatapi.php?a=send', lose);
            await a.run(() => chat.flush());
            await bobApp.sync();
            for (const x of ['verloren 1', 'verloren 2']) assert.strictEqual(bobApp.list2(false).filter(y => y === x).length, 1, x);
            assert.deepStrictEqual(bobApp.bad(), []);
        });
        await t('Zurückgespulter Zähler: Server sagt „rueckgespult“ (409) → neu aufgebaut, Nachricht kommt an, danach beide Richtungen', async () => {
            const inst = await a.run(() => store.instance());
            await a.run(() => store.tx(async x => { const c = await x.get('meta', 'counters'); c.seq = 1; x.put('meta', 'counters', c); x.del('meta', 'lastsend'); }));
            await send(a, 'nach dem Rückspulen');
            assert.notStrictEqual(await a.run(() => store.instance()), inst);
            await bobApp.sync();
            assert.ok(bobApp.list2(false).includes('nach dem Rückspulen'));
            await bobApp.send(A, 'zurück nach Neuaufbau'); await poll(a);
            assert.ok((await a.run(w => texts(w, false), B)).includes('zurück nach Neuaufbau'));
            assert.deepStrictEqual([bobApp.bad(), await a.run(() => errors())], [[], []]);
        });
        await t('Zweiter Browser: Zertifikat besteht die Prüfung des Servers, Abgleich eigener Geräte, falsches Zertifikat → 400 cert', async () => {
            a2 = await tab(ann);
            const id2 = await a2.run(async () => (await chat.status()).device), id = await a.run(async () => (await chat.status()).device);
            const dev = (await a.run(w => net.call('devices', { uid: w }), A)).devices.find(d => d.device === id2);
            const cert = await a.run(d => chat.certify(d), dev);
            await a2.run(c => chat.setCert(c), cert);
            const row = (await a.run(w => net.call('devices', { uid: w }), A)).devices.find(d => d.device === id2);
            assert.deepStrictEqual(row.cert, cert);
            await a.run(() => chat.ownDevices());
            assert.strictEqual(await a.run(async ([w, d]) => (await store.get('pin', w)).dev[d].how, [A, id2]), 'cert');
            const bad = await a2.run(async c => { const { core } = await store.get('dev', 'self'); return tryIt(async () => net.call('publish', Object.assign(GChatProto.bundle(core), { inst: await store.instance(), cert: Object.assign({}, c, { at: c.at + 1 }) }))); }, cert);
            assert.deepStrictEqual([bad.status, bad.code, bad.retry], [400, 'cert', false]);
            await a2.run(([w, d]) => chat.decide(w, d, true), [A, id]);
            await send(a, 'an beide'); await poll(a2);
            assert.ok((await a2.run(w => texts(w, true), B)).includes('an beide'));
            await bobApp.sync();
        });
        await t('Fehlercodes: NODEV, unreg, 401 locked, 403 csrf, 400 long, unbekannte Aktion', async () => {
            const code = (x, fn, arg) => x.run(fn, arg);
            assert.strictEqual((await code(a, w => tryIt(() => chat.send(w, { text: 'x' })), cat.vrc)).code, 'NODEV');
            assert.strictEqual((await code(a, w => tryIt(() => chat.e2e.sendPayload(w, { t: 'rkey' })), 'usr_00000000-1111-2222-3333-444444444444')).code, 'NODEV');
            let e = await code(a, async () => tryIt(async () => net.call('fetch', { device: 'ab'.repeat(8), inst: await store.instance() })));
            assert.deepStrictEqual([e.status, e.code, e.retry], [404, 'unreg', false]);
            e = await code(a, async w => tryIt(async () => net.call('send', { device: (await chat.status()).device, inst: await store.instance(), seq: 1e6, msgs: [{ to: w, dev: 'ab'.repeat(8), body: 'x'.repeat(30001) }] })), B);
            assert.deepStrictEqual([e.status, e.code, e.retry], [400, 'long', false]);
            e = await code(a, () => tryIt(() => net.call('gibtsnicht', {})));
            assert.deepStrictEqual([e.status, e.retry], [400, false]);
            await a.login('');
            e = await code(a, w => tryIt(() => chat.e2e.sendPayload(w, { t: 'rkey' })), B);
            assert.deepStrictEqual([e.status, e.code, e.retry], [401, 'locked', true]);
            await a.login(ann.user);
            await a.run(() => { window.csrf = 'alt'; });
            e = await code(a, w => tryIt(() => chat.e2e.sendPayload(w, { t: 'rkey' })), B);
            assert.deepStrictEqual([e.status, e.code, e.retry], [403, 'csrf', true]);
            await a.run(u => { window.csrf = 'tok-' + u; }, ann.user);
        });
        await t('„miss“ für verschwundene Geräte; 403 preview und confirm ohne „später noch einmal“; schon Entferntes ist kein Fehler', async () => {
            const gone = 'ab'.repeat(8), bobDev = (await bobApp.device()).id;
            const r = await a.run(async ([w, d]) => net.call('send', { device: (await chat.status()).device, inst: await store.instance(), seq: await store.nextSeq(), msgs: [{ to: w, dev: d, body: '{}' }] }), [B, gone]);
            assert.deepStrictEqual([r.ok, r.miss], [0, [gone]]);
            assert.deepStrictEqual(await a.run(w => chat.e2e.sendPayload(w, { t: 'rkey' }), B), [bobDev]);
            const view = [{ name: 'gcsview', value: '1', url: base }];
            await a.ctx.addCookies(view);
            const e = await a.run(w => tryIt(() => chat.send(w, { text: 'aus der Ansicht' })), B);
            assert.deepStrictEqual([e.status, e.code, e.retry], [403, 'preview', false]);
            await a.ctx.clearCookies({ name: 'gcsview' });
            await poll(a); await bobApp.sync();
            assert.strictEqual(bobApp.list2(false).filter(x => x === 'aus der Ansicht').length, 1);
            const own = appClient(ann), ownId = (await own.device()).id;
            const c = await a.run(d => tryIt(() => chat.removeDevice(d)), ownId);
            assert.deepStrictEqual([c.status, c.code, c.retry], [403, 'confirm', false]);
            await a.run(d => chat.removeDevice(d), gone);
        });
        await t('Gerät gehört zu einer anderen Anmeldung (403 foreign): neu einrichten statt kreisen, Verlauf bleibt', async () => {
            const c = await tab(cat), n = await a.run(w => chat.history(w).then(h => h.length), B);
            await c.run(w => chat.send(w, { text: 'von C' }), B); await bobApp.sync();
            await c.login(ann.user);
            await c.run(u => { window.csrf = 'tok-' + u; }, ann.user);
            const e = await c.run(() => tryIt(() => chat.publish()));
            assert.deepStrictEqual([e.status, e.code, e.retry], [403, 'foreign', false]);
            assert.strictEqual((await c.run(() => chat.status())).gone, 'foreign');
            assert.deepStrictEqual(await c.run(w => texts(w, true), B), ['von C']);
            await c.login(cat.user);
            await c.run(u => { window.csrf = 'tok-' + u; }, cat.user);
            await c.run(() => chat.setup({ fresh: true }));
            await c.run(w => chat.send(w, { text: 'wieder da' }), B); await bobApp.sync();
            assert.ok(bobApp.list2(false).includes('wieder da') && n);
        });
        await t('Anfragegrenze (429) beim Holen von Schlüsseln: vorübergehend, danach geht es weiter', async () => {
            const e = await a2.run(async w => { let r = null; for (let i = 0; i < 70 && !r; i++) r = await tryIt(() => net.call('bundles', { uid: w, skip: [] })); return r; }, B);
            assert.deepStrictEqual([e.status, e.code, e.retry], [429, 'rate', true]);
            await send(a, 'Sitzung steht schon'); await bobApp.sync();
            assert.ok(bobApp.list2(false).includes('Sitzung steht schon'));
        });
        await t('Entfernt (410) und anderswo (409): Verlauf bleibt; neu eingerichtet geht es weiter', async () => {
            const id2 = await a2.run(async () => (await chat.status()).device), before = await a2.run(w => chat.history(w), B);
            await a.run(d => chat.removeDevice(d), id2);
            assert.strictEqual((await a2.run(() => tryIt(() => chat.poll()))).code, 'removed');
            assert.deepStrictEqual(await a2.run(w => chat.history(w), B), before);
            await a2.run(() => chat.setup({ fresh: true }));
            assert.deepStrictEqual(await a2.run(w => chat.history(w), B), before);
            await a2.run(async () => { const { core } = await store.get('dev', 'self'); await net.call('publish', Object.assign(GChatProto.bundle(core), { opks: [], inst: 'andere-instanz-0123456789', reset: 1 })); });
            const e = await a2.run(() => tryIt(() => chat.poll()));
            assert.strictEqual(e.code, 'anderswo');
            assert.deepStrictEqual([await a2.run(() => chat.status()), (await a2.run(w => chat.history(w), B)).length], [{ setup: false, gone: 'anderswo', device: '', shared: false }, before.length]);
            await bobApp.sync();
            await bobApp.send(A, 'zum Schluss'); await poll(a);
            assert.ok((await a.run(w => texts(w, false), B)).includes('zum Schluss'));
        });
    } finally { await browser.close(); }
    if (noisy.length) { fails++; console.log('FAIL Seite: ' + noisy.slice(0, 3).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
