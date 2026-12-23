// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5 – Teil von gchat_real_server.php (startet Server und Testkonten; dort steht der Aufruf). Alles über die echte Seite.
'use strict';
const assert = require('assert');
const fs = require('fs');
const http = require('http');
const https = require('https');
const path = require('path');
const { https: PORT, plain, key, cert, people } = JSON.parse(process.env.GCR), { ann, bob } = people, A = ann.vrc, B = bob.vrc;
const MAIN = 'https://localhost:' + PORT, CHAT = 'https://127.0.0.1:' + PORT;
process.env.NEXUS_CHAT_BASE = 'http://127.0.0.1:' + plain;
process.env.NEXUS_GCHAT_URL = CHAT + '/';
const { Chat } = require(path.resolve(process.env.GCHAT_APP_BACKEND, 'chat.js'));
const sleep = ms => new Promise(r => setTimeout(r, ms));

function appClient(p) {
    const mem = {}, c = new Chat({ db: { setting: (k, d) => (k in mem ? mem[k] : d), setSetting: (k, v) => { mem[k] = String(v); } }, account: { current: () => ({ token: p.token, account: { vrc_id: p.vrc } }) }, vrc: { friendList: () => [] }, tools: { host: { notify() {} } } },
        { encrypt: s => s, decrypt: s => s });
    c.sig.available = () => false; c.sig.device = async () => null;
    c.sync = async () => { c.helloAt = 0; c.put(c.key('chat_heal'), {}); await c.poll(); };
    c.got = (who, me) => (c.convs()[who] || []).filter(m => !m.sys && m.me === me).map(m => m.text);
    return c;
}

(async () => {
    // TLS davor, der Host-Kopf bleibt: so unterscheidet die Webseite ihre beiden Adressen
    const proxy = https.createServer({ key: fs.readFileSync(key), cert: fs.readFileSync(cert) }, (q, r) => {
        const up = http.request({ host: '127.0.0.1', port: plain, method: q.method, path: q.url, headers: q.headers }, a => { r.writeHead(a.statusCode, a.headers); a.pipe(r); });
        up.on('error', () => r.destroy());
        q.pipe(up);
    });
    await new Promise(res => proxy.listen(PORT, '127.0.0.1', res));
    const name = process.argv[2] || 'chromium', browser = await require('playwright')[name].launch(), noisy = [];
    console.log(name + ' ' + browser.version());
    let fails = 0, n = 0;
    const t = async (label, fn) => {
        n++;
        try { const x = await fn(); console.log('ok   ' + label + (x ? ' – ' + x : '')); } catch (e) { fails++; console.log('FAIL ' + label + ' – ' + String(e.message).split('\n').slice(0, 6).join(' ')); }
    };
    const expected = m => /favicon|Failed to load resource/.test(m) || (name === 'webkit' && /access control checks|report-only mode/.test(m));   // Vorschlags-Richtlinie der Hauptseite
    const enter = async (page, hash) => {
        await page.goto(CHAT + '/gchat.php' + (hash || ''));
        const ask = page.getByRole('button', { name: 'Weiter zum Chat' }), app = page.locator('.gc-nav, h1[data-focus]');
        await ask.or(app).first().waitFor({ timeout: 90000 });
        if (await ask.count()) await ask.click();
        await app.first().waitFor({ timeout: 90000 });
    };
    const open = async (who, hash) => {
        const ctx = await browser.newContext({ locale: 'de-DE', ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        page.on('pageerror', e => { if (!expected(String(e))) noisy.push(String(e)); });
        page.on('console', m => { if (m.type() === 'error' && !expected(m.text())) noisy.push(m.text()); });
        await page.addInitScript(() => { window.__csp = []; document.addEventListener('securitypolicyviolation', e => window.__csp.push(e.violatedDirective + ' ' + e.blockedURI)); });
        await page.goto(MAIN + '/__login?u=' + who.user);
        await enter(page, hash);
        return page;
    };
    const hook = async (page, url) => { const r = await page.context().request.get(MAIN + url, { ignoreHTTPSErrors: true }); assert.strictEqual(await r.text(), 'ok'); };
    const btn = (p, text) => p.getByRole('button', { name: text, exact: true });
    const nav = (p, text) => p.locator('.gc-nav-item', { hasText: text });
    const inApp = p => p.locator('.gc-nav').waitFor({ timeout: 90000 });
    const dialog = p => p.locator('.gc-dialog');
    const noCsp = async (...pages) => { for (const p of pages) assert.deepStrictEqual(await p.evaluate(() => window.__csp), []); };
    async function setup(p, backup) {
        if (!backup) await p.getByLabel('Sicherung anlegen').uncheck();
        await btn(p, 'Chat einrichten').click();
        let code = '';
        if (backup) {
            await dialog(p).waitFor();
            code = await p.locator('.gc-code').textContent();
            await dialog(p).locator('input').fill(code.slice(-4));
            await btn(p, 'Weiter').click();
        }
        await inApp(p);
        return code;
    }
    const conv = async (p, id) => {
        await nav(p, 'Chats').click();
        const row = p.locator('.gc-row[data-id="' + id + '"]');
        await p.locator('.gc-row, .gc-empty').first().waitFor();
        if (await row.count()) await row.click();
        else { await btn(p, 'Neue Unterhaltung').click(); await dialog(p).locator('input').first().fill(id); await btn(p, 'Öffnen').click(); }
        await p.locator('.gc-composer').waitFor();
    };
    const say = async (p, id, text) => { await conv(p, id); await p.locator('.gc-composer textarea').fill(text); await p.locator('.gc-composer textarea').press('Enter'); await see(p, text); };
    const see = (p, text) => p.locator('.gc-msg .gc-text', { hasText: text }).first().waitFor({ timeout: 90000 });
    let a, b, a2, bobApp2, annApp, code;
    try {
        await t('Einlass über die Hauptseite, Einrichten beider Konten über gchat.php', async () => {
            a = await open(ann); b = await open(bob);
            assert.match(await a.locator('.gc-account').first().textContent(), /usr_aaaaaaaa/);
            code = await setup(a, true);
            await setup(b, true);
            await noCsp(a, b);
            assert.deepStrictEqual(await a.evaluate(() => [location.search, location.hash]), ['', '']);
        });
        await t('Nachrichten in beide Richtungen, „gelesen“, gleiche Sicherheitsnummer', async () => {
            await say(a, B, 'Hallo über die echte Seite');
            await conv(b, A); await see(b, 'Hallo über die echte Seite');
            await say(b, A, 'Antwort von Bob');
            await see(a, 'Antwort von Bob');
            await a.locator('.gc-msg.me .gc-state', { hasText: 'gelesen' }).first().waitFor({ timeout: 90000 });
            const read = async p => { await p.getByRole('button', { name: 'Sicherheitsnummer vergleichen' }).click(); await p.locator('.gc-safety span').first().waitFor({ timeout: 30000 }); const s = await p.locator('.gc-safety').textContent(); await p.keyboard.press('Escape'); return s; };
            assert.strictEqual(await read(a), await read(b));
        });
        await t('Koppeln mit der App: #k= übersteht die Anmeldung, Zahl in der App, neuer Browser bekommt Zertifikat', async () => {
            annApp = appClient(ann); await annApp.device();
            const s = await annApp.pair.start({ history: true });
            a2 = await open(ann, '#k=' + s.code.replace(/-/g, ''));
            assert.strictEqual(await a2.evaluate(() => location.hash), '');
            assert.strictEqual((await a2.getByLabel('Code aus der App').inputValue()).length, 20);
            await btn(a2, 'Koppeln').click();
            await btn(a2, 'Ohne Sicherung').click({ timeout: 30000 });
            let st;
            for (let i = 0; i < 90; i++) { st = await annApp.pair.state(); if (st.step === 'number' || st.step === 'failed') break; await sleep(500); }
            assert.strictEqual(st.step, 'number', JSON.stringify(st));
            const num = (await a2.locator('.gc-number').textContent({ timeout: 60000 })).replace(/\D/g, '');
            await annApp.pair.number(num);
            for (let i = 0; i < 90; i++) { st = await annApp.pair.state(); if (['done', 'failed', 'expired'].includes(st.step)) break; await sleep(500); }
            assert.strictEqual(st.step, 'done', JSON.stringify(st));
            await dialog(a2).getByRole('button', { name: 'Verstanden' }).click({ timeout: 90000 });
            await inApp(a2);
            await say(a2, B, 'vom gekoppelten Browser');
            await conv(b, A); await see(b, 'vom gekoppelten Browser');
            await annApp.sync();
            assert.ok(annApp.got(B, true).includes('vom gekoppelten Browser'), 'Kopie in der App');
            await noCsp(a2);
        });
        await t('Geräteliste: App und beide Browser; das gekoppelte Gerät gilt beim Kontakt ohne Warnung', async () => {
            await nav(a2, 'Geräte').click();
            await a2.locator('.gc-device', { hasText: 'Dieser Browser' }).waitFor({ timeout: 60000 });
            await a2.locator('.gc-device', { hasText: 'App' }).waitFor();
            await a2.locator('.gc-device', { hasText: 'Anderer Browser' }).waitFor();
            await a2.getByText('Um ein App-Gerät zu entfernen').waitFor();
            assert.strictEqual(await b.locator('.gc-banner', { hasText: 'Ablehnen' }).count(), 0);
            return (await a2.locator('.gc-device').count()) + ' Geräte';
        });
        await t('Widerruf: Bob entfernt einen zweiten Browser → Ann sieht Hinweis, Zeile und „Neu vergleichen“', async () => {
            bobApp2 = await open(bob);
            await setup(bobApp2, false);
            await say(bobApp2, A, 'von Bobs zweitem Browser');
            await conv(a, B); await see(a, 'von Bobs zweitem Browser');
            await conv(b, A);
            await nav(b, 'Geräte').click();
            const dev = b.locator('.gc-device', { hasText: 'Anderer Browser' });
            await dev.waitFor({ timeout: 60000 });
            await dev.getByRole('button', { name: 'Entfernen', exact: true }).click();
            await dialog(b).getByRole('button', { name: 'Entfernen', exact: true }).click();
            await b.waitForFunction(() => document.querySelectorAll('.gc-device').length === 1, null, { timeout: 60000 });
            await conv(a, B);
            await a.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' }).waitFor({ timeout: 90000 });
            await a.locator('.gc-sys', { hasText: 'Diese Person hat ein Gerät entfernt' }).waitFor();
            await a.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' }).getByRole('button', { name: 'Neu vergleichen' }).click();
            // Anns eigene neue Geräte (App, gekoppelter Browser) sind hier noch unbestätigt: erst das, dann gibt es wieder eine Nummer
            await btn(a, 'Zu den Geräten').click({ timeout: 30000 });
            await a.locator('.gc-device').first().waitFor({ timeout: 60000 });
            while (await btn(a, 'Das bin ich').count()) { const before = await btn(a, 'Das bin ich').count(); await btn(a, 'Das bin ich').first().click(); await btn(a, 'Ohne Vergleich annehmen').click(); await a.waitForFunction(k => Array.from(document.querySelectorAll('.gc-device button')).filter(x => x.textContent === 'Das bin ich').length < k, before, { timeout: 30000 }); }
            await conv(a, B);
            await a.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' }).getByRole('button', { name: 'Neu vergleichen' }).click();
            await dialog(a).locator('.gc-safety span').first().waitFor({ timeout: 30000 }).catch(async () => { throw new Error('keine Nummer: ' + (await dialog(a).innerText()).replace(/\n/g, ' ')); });
            await btn(a, 'Stimmt überein').click();
            await a.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' }).waitFor({ state: 'detached', timeout: 30000 });
            await bobApp2.getByText('Dieses Gerät wurde entfernt.').first().waitFor({ timeout: 90000 });
        });
        await t('Sicherung: aktuell, prüfen, in frischem Browser einspielen', async () => {
            await nav(a, 'Sicherung').click();
            await a.getByText('Die Sicherung ist aktuell.').waitFor({ timeout: 90000 });
            const probe = a.locator('.gc-card', { hasText: 'Probiert nur' });
            await probe.locator('input').fill(code);
            await probe.getByRole('button', { name: 'Sicherung prüfen' }).click();
            await probe.getByText('In Ordnung.').waitFor({ timeout: 90000 });
            const c = await open(ann);
            await c.locator('.gc-backup-item input').fill(code);
            await btn(c, 'Wiederherstellen').click();
            await btn(c, 'Einspielen').click({ timeout: 90000 });
            await dialog(c).getByRole('button', { name: 'Verstanden' }).click({ timeout: 120000 });
            await inApp(c);
            await a.getByText('an anderer Stelle benutzt').first().waitFor({ timeout: 90000 });
            await say(c, B, 'nach dem Einspielen');
            await conv(b, A); await see(b, 'nach dem Einspielen');
            await noCsp(c);
            await a.context().close();
            a = c;
        });
        await t('401: Hinweis mit Knopf, nie von selbst; erst der Klick führt über den Einlass zurück', async () => {
            await conv(a, B);
            let loads = 0;
            a.on('framenavigated', f => { if (f === a.mainFrame()) loads++; });
            await hook(a, '/__kill');
            await a.getByRole('heading', { name: 'Bitte neu anmelden' }).waitFor({ timeout: 90000 });
            assert.ok(!(await a.content()).includes('nach dem Einspielen'), 'kein Klartext mehr auf der Seite');
            await a.waitForTimeout(6000);
            assert.strictEqual(loads, 0);
            // alle Sitzungen dieser Adresse sind weg: jede Seite wartet auf ihren eigenen Klick
            for (const p of [a, b]) {
                await btn(p, 'Neu anmelden').click({ timeout: 90000 });
                const ask = p.getByRole('button', { name: 'Weiter zum Chat' });
                await ask.or(p.locator('.gc-nav')).first().waitFor({ timeout: 90000 });
                if (await ask.count()) await ask.click();
                await inApp(p);
            }
            await conv(a, B); await see(a, 'nach dem Einspielen');
        });
        await t('Melden: ausgewählte Nachricht kommt über die echte Schnittstelle an (Prüfung in der Datenbank in gchat_real_server.php)', async () => {
            await say(b, A, 'zum Melden');
            await conv(a, B); await see(a, 'zum Melden');
            await a.getByRole('button', { name: 'Nachrichten melden', exact: true }).click();
            await dialog(a).locator('.gc-pick label', { hasText: 'zum Melden' }).first().click();
            await dialog(a).locator('select').selectOption('harass');
            await btn(a, 'Weiter zur Vorschau').click();
            await btn(a, 'An das Team senden').click();
            await dialog(a).getByRole('heading', { name: 'Gemeldet' }).waitFor({ timeout: 30000 });
            await btn(a, 'Nicht blockieren').click();
            await noCsp(a);
        });
        await t('Not-Aus: ruhiger Hinweis, Text geht weiter', async () => {
            await hook(a, '/__panic?on=1');
            await a.reload(); await inApp(a);
            await a.locator('.gc-quietnote', { hasText: 'Not-Aus' }).waitFor();
            await say(a, B, 'trotz Not-Aus');
            await conv(b, A); await see(b, 'trotz Not-Aus');
            await hook(a, '/__panic');
            await noCsp(a, b);
        });
    } finally { await browser.close(); proxy.closeAllConnections(); proxy.close(); }
    if (noisy.length) { fails++; console.log('FAIL Konsole: ' + Array.from(new Set(noisy)).slice(0, 5).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
