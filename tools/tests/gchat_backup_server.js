// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B6 – Teil von gchat_backup_server.php (startet Server und Testkonten; dort steht der Aufruf).
'use strict';
const assert = require('assert');
const path = require('path');
const V = require('./gchat_backup_vectors.js');
const { base, people } = JSON.parse(process.env.GCS), { ann, bob } = people, A = ann.vrc, B = bob.vrc;
process.env.NEXUS_CHAT_BASE = base;
const { Chat } = require(path.resolve(process.env.GCHAT_APP_BACKEND, 'chat.js'));
const CODE = '0123-4567-89AB-CDEF-GHJK-MNPQ', KEY = '0123456789ABCDEFGHJKMNPQ', PW = 'Kirschbaum wandert nachts';

/** echte Chat-Klasse der App mit echtem Netzaufruf (nexuschat.php, Token) */
function appClient(p) {
    const mem = {}, c = new Chat({ db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: p.token, account: { vrc_id: p.vrc } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } },
        { encrypt: s => s, decrypt: s => s });
    if (c.sig) { c.sig.available = () => false; c.sig.device = async () => null; }
    c.sync = async () => { c.helloAt = 0; if (c.trust) c.put(c.key('chat_heal'), {}); await c.poll(); };
    c.got = () => Object.values(c.convs()).flat().filter(m => !m.sys && !m.me).map(m => m.text);
    c.bad = () => Object.values(c.convs()).flat().filter(m => m.sys).map(m => m.text);
    return c;
}

(async () => {
    const browser = await require('playwright').chromium.launch(), noisy = [];
    let fails = 0, n = 0, app;
    /** neuer Browser von Ann, verdrahtet wie in der Oberfläche; noch nicht eingerichtet */
    const open = async () => {
        const ctx = await browser.newContext();
        await ctx.addCookies([{ name: 'gcstest', value: String(ann.user), url: base }]);
        const page = await ctx.newPage(), run = (fn, arg) => page.evaluate(fn, arg);
        page.on('pageerror', e => noisy.push(String(e)));
        const start = async () => {
            await page.goto(base + '/');
            await run(async ([uid, user]) => {
                window.states = []; window.sent = [];
                const net = GChatCore.httpNet('gchatapi.php', () => 'tok-' + user);
                window.net = { call: (a, d, o) => { if (a === 'send') sent.push(...d.msgs.map(m => { const h = JSON.parse(m.body).h; return m.dev + h.dh + '|' + h.n; })); return net.call(a, d, o); } };
                window.store = await GChatStore.open({ uid, confirmedAt: Date.now() });
                window.chat = GChatCore.create({ store, net: window.net, onChange: w => { if (w === 'devices') bk.changed(); if (w === 'gone') bk.stop(); } });
                window.bk = GChatBackup.create({ store, net: window.net, publish: () => chat.publish(), minGapMs: 300, onState: r => states.push(r.state) });
                window.tryIt = fn => Promise.resolve().then(fn).then(v => ({ v }), e => ({ code: e.code, retry: !!e.retry, message: e.message }));
                window.texts = async (who, me) => (await chat.history(who)).filter(m => !m.sys && m.me === me).map(m => m.text);
            }, [A, ann.user]);
        };
        await start();
        return { page, run, start, blob: async d => Buffer.from((await run(x => net.call('backup_get', { device: x }), d)).data, 'base64') };
    };
    const good = r => { assert.ok(!r.code, r.code + ' ' + r.message); return r.v; };
    const t = async (label, fn) => {
        n++;
        try { const x = await fn(); console.log('ok   ' + label + (x ? ' – ' + x : '')); } catch (e) { fails++; console.log('FAIL ' + label + ' – ' + String(e.stack).split('\n').slice(0, 7).join(' ')); }
    };
    const restore = async (x, device, secret) => {
        const r = good(await x.run(o => tryIt(async () => { const y = await bk.restore(o); return Object.assign(y, { error: y.error && y.error.code }); }), { device, secret: secret || CODE }));
        return r;
    };
    const both = async (x, tag) => {
        await x.run(([w, s]) => chat.send(w, { text: s }), [B, 'hin ' + tag]);
        await app.sync(); await app.send(A, 'zurück ' + tag); await x.run(() => chat.poll());
        assert.ok(app.got().includes('hin ' + tag), 'App bekommt „hin“');
        assert.ok((await x.run(w => texts(w, false), B)).includes('zurück ' + tag), 'Browser bekommt „zurück“');
        assert.deepStrictEqual(app.bad(), []);
    };
    let a, a2, device, inst;
    try {
        await t('Einrichten mit Sicherung, chatten; neue Vertrauensdaten sichern sich von selbst', async () => {
            app = appClient(bob); await app.device();
            a = await open();
            const made = good(await a.run(c => tryIt(() => bk.create({ secret: c, kind: 'code', name: 'Test' })), CODE));
            assert.strictEqual(made.uploaded, true);
            device = made.device;
            await a.run(() => chat.poll());
            assert.deepStrictEqual(await a.run(() => chat.status()), { setup: true, gone: '', device, shared: false });
            await both(a, '1');
            await a.page.waitForFunction(() => states.includes('saved'), null, { timeout: 15000 });
            const p = V.read(await a.blob(device), KEY).payload;
            assert.ok(Object.values(p.pins[B].dev).some(d => d.st === 'ok'));
            assert.deepStrictEqual((await a.run(() => bk.list())).map(x => [x.device, x.other]), [[device, undefined]]);
            inst = await a.run(() => store.instance());
        });
        await t('Einspielen in einem zweiten Browser: anmelden mit reset, dann „hello“, beide Richtungen mit der App', async () => {
            a2 = await open();
            const r = await restore(a2, device);
            assert.deepStrictEqual([r.mode, r.published, r.opened, r.error], ['restored', true, 0, undefined]);
            assert.ok(r.at > 0 && (await a2.run(() => store.tx(x => x.hellos()))).length >= 1, '„hello“ wartet bis nach der Anmeldung');
            await a2.run(() => chat.poll());
            assert.strictEqual((await a2.run(() => store.tx(x => x.hellos()))).length, 0);
            await both(a2, '2');
            assert.notStrictEqual(await a2.run(() => store.instance()), inst);
        });
        await t('Der alte Browser ist verdrängt: nichts geht hinaus, er sichert nicht mehr, sein Verlauf bleibt', async () => {
            const before = await a.run(w => texts(w, true), B);
            await a.run(w => tryIt(() => chat.send(w, { text: 'vom alten' })), B);
            await a.run(() => tryIt(() => chat.poll()));
            await app.sync();
            assert.ok(!app.got().includes('vom alten'));
            assert.strictEqual((await a.run(() => chat.status())).gone, 'anderswo');
            assert.strictEqual(good(await a.run(() => tryIt(() => bk.refresh({ force: true })))).state, 'none');
            assert.deepStrictEqual((await a.run(w => texts(w, true), B)).slice(0, before.length), before);
        });
        await t('Zurückholen im alten Browser: Verlauf noch da, beide Richtungen, jetzt ist der zweite verdrängt', async () => {
            const r = await restore(a, device);
            assert.deepStrictEqual([r.mode, r.published], ['restored', true]);
            assert.ok((await a.run(w => texts(w, false), B)).includes('zurück 1'), 'Verlauf bleibt beim Einspielen');
            await a.run(() => chat.poll());
            await both(a, '3');
            assert.strictEqual((await a2.run(() => tryIt(() => chat.poll()))).code, 'anderswo');
            const nonces = (await a.run(() => sent)).concat(await a2.run(() => sent));
            assert.strictEqual(new Set(nonces).size, nonces.length, 'nie zweimal derselbe Schlüssel mit derselben Nonce');
            return nonces.length + ' Umschläge';
        });
        await t('Abbruch nach dem Speichern, vor der Anmeldung: nach dem Neuladen holt resume() sie nach', async () => {
            await a2.page.route('**/gchatapi.php?a=publish', r => r.abort());
            const r = await restore(a2, device);
            assert.deepStrictEqual([r.mode, r.published], ['restored', false]);
            await a2.page.unroute('**/gchatapi.php?a=publish');
            await a2.start();
            assert.strictEqual(good(await a2.run(() => tryIt(() => bk.resume()))).published, true);
            await a2.run(() => chat.poll());
            await both(a2, '4');
        });
        await t('Antwort auf backup_put verloren: beim nächsten Mal gesichert, ohne Widerspruch; Passwort ändern', async () => {
            const lose = async r => { await r.fetch(); await r.abort('connectionreset'); };
            await a2.run(() => { bk.stop(); });
            await a2.page.route('**/gchatapi.php?a=backup_put', lose);
            await a2.run(() => store.module.put('al_a', { v: 2, keys: {}, maxGen: 1 }));
            const e = await a2.run(() => tryIt(() => bk.refresh()));
            assert.deepStrictEqual([e.code, e.retry], ['net', true]);
            await a2.page.unroute('**/gchatapi.php?a=backup_put', lose);
            await a2.start();
            const r = good(await a2.run(() => tryIt(() => bk.refresh({ force: true }))));
            assert.deepStrictEqual([r.state, r.conflicts], ['saved', []]);
            good(await a2.run(o => tryIt(() => bk.changePassword(o)), { oldSecret: CODE, newSecret: PW, kind: 'password' }));
            const blob = await a2.blob(device);
            assert.strictEqual(V.read(blob, PW).payload.kv.al_a.maxGen, 1);
            assert.throws(() => V.read(blob, KEY));
        });
        await t('Gerät entfernt: Einspielen sagt „removed“; neu einrichten behält Verlauf und Ablehnung, erst replace löscht alles', async () => {
            const bobDev = Object.keys((await a2.run(w => store.get('pin', w), B)).dev)[0];
            await a2.run(([w, d]) => chat.decide(w, d, false), [B, bobDev]);
            const lines = await a2.run(w => texts(w, false), B);
            await a2.run(d => chat.removeDevice(d), device);
            const r = await restore(a2, device, PW);
            assert.deepStrictEqual([r.published, r.error], [false, 'removed']);
            assert.strictEqual((await a2.run(() => chat.status())).gone, 'removed');
            const made = good(await a2.run(c => tryIt(() => bk.create({ secret: c, kind: 'code' })), CODE));
            assert.ok(made.uploaded && made.device !== device);
            await a2.run(() => chat.poll());
            assert.deepStrictEqual(await a2.run(w => texts(w, false), B), lines);
            assert.strictEqual((await a2.run(w => store.get('pin', w), B)).dev[bobDev].st, 'no', 'abgelehnt bleibt abgelehnt');
            assert.strictEqual((await a2.run(w => tryIt(() => chat.send(w, { text: 'nie' })), B)).code, 'TRUST');
            assert.strictEqual(good(await a2.run(d => tryIt(() => bk.remove({ device: d })), device)).deleted, 1);
            assert.strictEqual((await a2.run(c => tryIt(() => bk.create({ secret: c, kind: 'code' })), CODE)).code, 'exists');
            good(await a2.run(c => tryIt(() => bk.create({ secret: c, kind: 'code', replace: true })), CODE));
            assert.deepStrictEqual([await a2.run(w => texts(w, false), B), await a2.run(w => store.get('pin', w), B)], [[], null]);
        });
        await t('Tagesgrenze für Abrufe (429): vorübergehend, nichts geändert', async () => {
            const d = (await a2.run(() => chat.status())).device;
            const e = await a2.run(async x => { let r; for (let i = 0; i < 12; i++) { r = await tryIt(() => net.call('backup_get', { device: x })); if (r.code) break; } return tryIt(() => bk.probe({ device: x, secret: 'egal' })); }, d);
            assert.deepStrictEqual([e.code, e.retry], ['rate', true]);
            assert.strictEqual((await a2.run(() => chat.status())).device, d);
        });
    } finally { await browser.close(); }
    if (noisy.length) { fails++; console.log('FAIL Seite: ' + noisy.slice(0, 3).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
