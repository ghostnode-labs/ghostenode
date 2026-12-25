// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B9 – Teil von gchat_media_server.php (startet Server und Testkonten; dort steht der Aufruf).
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
    // Bilder holt die App selbst per fetch mit ihrem Token (BASE = dieser Testserver)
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
            window.typed = [];
            window.chat = GChatCore.create({ store, net, onTyping: (who, on) => typed.push([who, on]) });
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
    let a, b, bobApp, gid;
    const poll = x => x.run(async () => { await chat.poll(); });
    const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==';
    const webm = Buffer.concat([Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), require('crypto').randomBytes(500)]).toString('base64');
    const bytes = s => Uint8Array.from(Buffer.from(s, 'base64'));
    try {
        await t('Bild und Sprachnachricht Browser → App und zurück über die echte Schnittstelle; Server kennt nur Chiffretext', async () => {
            bobApp = appClient(bob); await bobApp.device();
            a = await tab(ann);
            await a.run(async ([to, i, v]) => { const u = s => Uint8Array.from(atob(s), c => c.charCodeAt(0)); await chat.sendImage(to, u(i), 'Bild'); await chat.sendVoice(to, u(v), 1500, 'AAAA'); }, [B, png, webm]);
            await bobApp.sync();
            const l = Object.values(bobApp.convs())[0].slice(-2);
            const img = await bobApp.image(A + ':' + l[0].id), voice = await bobApp.voice.play(A + ':' + l[1].id);
            assert.deepStrictEqual([img.status, voice.status], [200, 200]);
            assert.strictEqual(Buffer.from(img.body).toString('base64'), png);
            assert.strictEqual(Buffer.from(voice.body).toString('base64'), webm);
            await bobApp.sendImage(A, { buffer: Buffer.from(png, 'base64') }, 'zurück');
            await bobApp.voice.send(A, { buffer: Buffer.from(webm, 'base64') }, { dur: 900, wave: [3, 4] });
            await poll(a);
            const got = await a.run(async w => { const out = []; for (const m of (await chat.history(w)).filter(x => !x.me && (x.img || x.voice))) { const r = await chat.attachment(m); out.push([r.mime, r.bytes.length]); } return out; }, B);
            assert.deepStrictEqual(got, [['image/png', Buffer.from(png, 'base64').length], ['audio/webm', Buffer.from(webm, 'base64').length]]);
            // Löschen entfernt den eigenen Chiffretext beim Server
            const mine = await a.run(async w => (await chat.history(w)).find(x => x.me && x.img), B);
            await a.run(([w, r]) => chat.remove(w, r), [B, mine.id]);
            const e = await a.run(id => tryIt(() => net.bin('blob_get', { id })), mine.img.b);
            assert.strictEqual(e.status, 400);
        });
        await t('Tippen: nur flüchtig ohne Sendezähler, zwischen zwei Sendungen ohne „rueckgespult“; die App merkt nichts', async () => {
            b = await tab(cat);
            await a.run(w => chat.send(w, { text: 'an C' }), cat.vrc); await poll(b);
            await b.run(w => chat.send(w, { text: 'an A' }), A); await poll(a);
            const inst = await a.run(() => store.instance());
            assert.strictEqual(await a.run(w => chat.typing(w, true), cat.vrc), true);
            await poll(b);
            assert.deepStrictEqual(await b.run(() => typed), [[A, true]]);
            await a.run(w => chat.send(w, { text: 'danach' }), cat.vrc); await poll(b);
            assert.ok((await b.run(w => texts(w, false), A)).includes('danach'));
            assert.strictEqual(await a.run(() => store.instance()), inst);
            assert.strictEqual(await a.run(w => chat.typing(w, true), B), false, 'App-Gerät');
        });
        await t('Gruppe Browser + App: anlegen, lesen, schreiben, entfernen; große Sendung in einer Anfrage', async () => {
            const made = await a.run(([x, y]) => chat.groups.create('Rudel', [x, y]), [B, cat.vrc]);
            gid = made.id;
            const conv = 'g:' + gid;
            await bobApp.sync(); await bobApp.sync(); await poll(b);
            assert.strictEqual(bobApp.groups()[gid].name, 'Rudel');
            await a.run(c => chat.send(c, { text: 'los' }), conv);
            await bobApp.sync(); await bobApp.sync(); await poll(b);
            assert.ok(bobApp.convs()[conv].some(m => m.text === 'los'));
            assert.ok((await b.run(c => texts(c, false), conv)).includes('los'));
            await bobApp.send(conv, 'von der App'); await poll(a); await poll(a);
            assert.ok((await a.run(c => texts(c, false), conv)).includes('von der App'));
            await a.run(([g, u]) => chat.groups.manage(g, { remove: [u] }), [gid, cat.vrc]);
            await a.run(c => chat.send(c, { text: 'ohne C' }), conv);
            await bobApp.sync(); await bobApp.sync(); await poll(b);
            assert.ok(bobApp.convs()[conv].some(m => m.text === 'ohne C'));
            assert.ok(!(await b.run(c => texts(c, false), conv)).includes('ohne C'));
            assert.strictEqual((await b.run(g => chat.groups.info(g), gid)).left, true);
        });
        await t('Not-Aus der Webseite: kein Anhang hinauf oder herunter (503 panic), Text geht weiter', async () => {
            await a.run(() => net.call('state', {}));
            await fetch(base + '/__panic?on=1');
            const e = await a.run(([w, i]) => tryIt(() => chat.sendImage(w, Uint8Array.from(atob(i), c => c.charCodeAt(0)), '')), [B, png]);
            assert.deepStrictEqual([e.status, e.code], [503, 'panic']);
            await a.run(w => chat.send(w, { text: 'geht' }), B);
            await bobApp.sync();
            assert.ok(Object.values(bobApp.convs()).flat().some(m => m.text === 'geht'));
            await fetch(base + '/__panic?on=0');
        });
    } finally { await browser.close(); }
    if (noisy.length) { fails++; console.log('FAIL Seite: ' + noisy.slice(0, 3).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
