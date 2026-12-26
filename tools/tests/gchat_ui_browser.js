// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B7 – die Oberfläche in einem echten Browser (Playwright) gegen den Schein-Briefkasten, mit derselben strengen Richtlinie
// wie die Chat-Adresse. Aufruf: node tools/tests/gchat_ui_browser.js [chromium|firefox|webkit]
//   GCHAT_PAGES / GCHAT_BRAND = Ordner mit Seitenbildern bzw. Logo, falls sie noch nicht in diesem Arbeitsbaum liegen.
//   GCHAT_SHOTS = Ordner für Bildschirmfotos. Nichts geht ins Netz.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const F = require('./gchat_fake.js');
const U = require('./gchat_ui_fake.js');
const A = F.U('a'), B = F.U('b');
const EVIL = '<img src=x onerror="window.__xss=1"><script>window.__xss=2</script> javascript:alert(1) \u202Egpj.exe\u202C https://example.org/pfad?q=<b>';

(async () => {
    const srv = await U.start(), name = process.argv[2] || 'chromium', shots = process.env.GCHAT_SHOTS || '';
    const browser = await require('playwright')[name].launch();
    console.log(name + ' ' + browser.version());
    let fails = 0, n = 0;
    const noisy = [];
    const t = async (label, fn) => {
        n++;
        try { const info = await fn(); console.log('ok   ' + label + (info ? ' – ' + info : '')); }
        catch (e) {
            fails++; console.log('FAIL ' + label + ' – ' + String(e.message).split('\n').slice(0, 6).join(' '));
            if (shots) for (const [i, c] of browser.contexts().entries()) for (const pg of c.pages()) await pg.screenshot({ path: path.join(shots, 'fail-' + n + '-' + i + '.png') }).catch(() => {});
        }
    };
    const open = async (uid, o) => {
        const x = o || {};
        const ctx = x.ctx || await browser.newContext({ viewport: x.viewport || { width: 1024, height: 700 }, hasTouch: !!x.touch, locale: x.locale || 'de-DE' });
        await ctx.addCookies([{ name: 'gcu', value: uid, url: srv.url }]);
        const page = await ctx.newPage();
        // WebKit meldet eine beim Neuladen abgebrochene Anfrage derselben Herkunft als „access control checks“
        page.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text()) && !(name === 'webkit' && /access control checks/.test(m.text()))) noisy.push(m.text()); });
        page.on('pageerror', e => { if (!(name === 'webkit' && /access control checks/.test(String(e)))) noisy.push(String(e)); });
        page.on('dialog', d => { noisy.push('Browser-Dialog: ' + d.message()); d.dismiss(); });
        await page.addInitScript(() => { window.__csp = []; document.addEventListener('securitypolicyviolation', e => window.__csp.push(e.violatedDirective + ' ' + e.blockedURI)); });
        await page.goto(srv.url + 'gchat.php' + (x.hash || ''));
        return { page, ctx };
    };
    const btn = (p, text) => p.getByRole('button', { name: text, exact: true });
    const nav = (p, text) => p.locator('.gc-nav-item', { hasText: text });
    const dialog = p => p.locator('.gc-dialog');
    const inApp = p => p.locator('.gc-nav').waitFor({ timeout: 90000 });
    /** Einrichten mit Code-Sicherung → Code */
    async function setupWithCode(p) {
        await btn(p, 'Chat einrichten').click();
        await dialog(p).waitFor();
        const code = await p.locator('.gc-code').textContent();
        await dialog(p).locator('input').fill(code.slice(-4));
        await btn(p, 'Weiter').click();
        await inApp(p);
        return code;
    }
    const msgTexts = p => p.locator('.gc-msg .gc-text').allTextContents();
    const waitText = (p, s) => p.locator('.gc-msg .gc-text', { hasText: s }).first().waitFor({ timeout: 30000 });
    const openConv = async (p, id) => { await p.locator('.gc-row[data-id="' + id + '"]').click(); await p.locator('.gc-composer').waitFor(); };
    const say = async (p, text) => { await p.locator('.gc-composer textarea').fill(text); await p.locator('.gc-composer textarea').press('Enter'); };
    const msg = (p, text) => p.locator('.gc-msg').filter({ has: p.locator('.gc-text, .gc-gone', { hasText: text }) }).last();
    const action = async (p, text, what) => { await msg(p, text).locator('.gc-more').click(); await dialog(p).getByRole('button', { name: what, exact: true }).click(); };
    const sync = () => bob.sync();
    const noCsp = async p => assert.deepStrictEqual(await p.evaluate(() => window.__csp), []);

    let a, code, bob;
    try {
        bob = await F.client(srv.box, B);

        await t('Einrichten: Hinweise, Code wird einmal gezeigt und geprüft, Sicherung liegt auf dem Server', async () => {
            a = await open(A);
            const p = a.page;
            await p.getByRole('heading', { name: 'Verschlüsselten Chat einrichten' }).waitFor();
            assert.ok(await p.getByText('Privates Fenster: Nach dem Schließen ist hier alles weg.').isVisible());
            assert.strictEqual(await p.getByText('Auch den Verlauf der letzten 30 Tage').count(), 0, 'ohne Kopplung kein Verlaufs-Häkchen');
            await btn(p, 'Chat einrichten').click();
            await dialog(p).waitFor();
            code = await p.locator('.gc-code').textContent();
            assert.match(code, /^([0-9A-HJKMNP-TV-Z]{4}-){5}[0-9A-HJKMNP-TV-Z]{4}$/);
            await dialog(p).locator('input').fill('0000');
            await btn(p, 'Weiter').click();
            assert.ok(await p.getByText('Das stimmt noch nicht.').isVisible());
            await dialog(p).locator('input').fill(code.slice(-4));
            await btn(p, 'Weiter').click();
            await inApp(p);
            assert.strictEqual(Object.keys(srv.backups[A]).length, 1);
            assert.strictEqual(await p.evaluate(() => document.querySelector('main#gchat').hasAttribute('aria-live')), false);
            await noCsp(p);
        });

        await t('Unterhaltung: Nachricht von außen, ungelesen, öffnen, lesen, antworten', async () => {
            const p = a.page;
            await bob.chat.send(A, { text: 'Hallo Ann 🦊' });
            const row = p.locator('.gc-row[data-id="' + B + '"]');
            await row.waitFor({ timeout: 30000 });
            assert.strictEqual(await row.locator('.gc-badge').textContent(), '1 ungelesen');
            await openConv(p, B);
            await waitText(p, 'Hallo Ann 🦊');
            await p.waitForFunction(() => !document.querySelector('.gc-row .gc-badge'));
            await say(p, 'Hallo Bob');
            await waitText(p, 'Hallo Bob');
            await sync();
            assert.deepStrictEqual(await bob.texts(A), ['Hallo Bob']);
            await p.locator('.gc-msg.me .gc-state', { hasText: 'gelesen' }).first().waitFor({ timeout: 30000 }).catch(() => {});
            await bob.chat.sendRead(A);
            await p.locator('.gc-msg.me .gc-state', { hasText: 'gelesen' }).waitFor({ timeout: 30000 });
        });

        await t('Antwort, Reaktion, Bearbeiten, Löschen', async () => {
            const p = a.page;
            await action(p, 'Hallo Ann', 'Antworten');
            await say(p, 'Antwort darauf');
            await p.locator('.gc-msg .gc-quote', { hasText: 'Hallo Ann' }).waitFor();
            await action(p, 'Hallo Ann', '🔥');
            await p.locator('.gc-chip', { hasText: '🔥 1' }).waitFor();
            await action(p, 'Hallo Bob', 'Bearbeiten');
            assert.strictEqual(await p.locator('.gc-composer textarea').inputValue(), 'Hallo Bob');
            await say(p, 'Hallo Robert');
            await waitText(p, 'Hallo Robert');
            assert.ok(await msg(p, 'Hallo Robert').getByText('bearbeitet').isVisible());
            await action(p, 'Antwort darauf', 'Löschen');
            await btn(p, 'Löschen').click();
            await p.locator('.gc-gone', { hasText: 'Nachricht gelöscht' }).waitFor();
            await sync();
            const seen = await bob.store.history(A);
            assert.strictEqual(seen.find(m => m.text === 'Hallo Robert').edited > 0, true);
            assert.strictEqual(seen.some(m => m.deleted), true);
            assert.deepStrictEqual(seen.find(m => m.me && m.text === 'Hallo Ann 🦊').reacts, { '🔥': ['them'] });
        });

        await t('Entwurf bleibt (Wechsel, Neuladen); Umschalt+Eingabe = neue Zeile; Längengrenze', async () => {
            const p = a.page, box = p.locator('.gc-composer textarea');
            await box.fill('halb fertig');
            await box.press('Shift+Enter');
            assert.strictEqual(await box.inputValue(), 'halb fertig\n');
            await nav(p, 'Geräte').click();
            await p.getByRole('heading', { name: 'Geräte', exact: true }).waitFor();
            await nav(p, 'Chats').click();
            await openConv(p, B);
            await p.waitForFunction(() => document.querySelector('.gc-composer textarea').value === 'halb fertig\n');
            await p.waitForTimeout(600);
            await p.reload();
            await inApp(p);
            await openConv(p, B);
            await p.waitForFunction(() => document.querySelector('.gc-composer textarea').value === 'halb fertig\n');
            assert.strictEqual(await box.getAttribute('maxlength'), '4000');
            await box.fill('x'.repeat(3600));
            assert.strictEqual(await p.locator('.gc-count').textContent(), '3600 von 4000 Zeichen');
            await box.fill('');
        });

        await t('Einschleusen in Nachricht, Antwort, Name und Suche bleibt Text; Bidi entschärft; Link fragt nach', async () => {
            const p = a.page;
            await bob.chat.send(A, { text: EVIL });
            await waitText(p, 'window.__xss=1');
            await p.getByRole('button', { name: 'Name ändern' }).click();
            await dialog(p).locator('input').fill('<b onclick=alert(1)>Bob\u202E</b>\u200B');
            await btn(p, 'Speichern').click();
            await p.locator('.gc-conv-title h2', { hasText: '<b onclick=alert(1)>Bob</b>' }).waitFor();
            await p.locator('.gc-search').fill('<img src=x onerror=window.__xss=3>');
            await p.waitForTimeout(300);
            await p.locator('.gc-search').fill('');
            const r = await p.evaluate(() => ({ xss: window.__xss || 0, evil: document.querySelectorAll('#gchat script, #gchat img[src="x"], #gchat b').length, text: Array.from(document.querySelectorAll('.gc-msg .gc-text')).pop().textContent, links: Array.from(document.querySelectorAll('#gchat a[href]')).map(x => x.getAttribute('href')) }));
            assert.strictEqual(r.xss, 0);
            assert.strictEqual(r.evil, 0);
            assert.ok(!/[\u202A-\u202E\u2066-\u2069]/.test(r.text));
            assert.ok(r.links.every(h => !/^javascript/i.test(h)), r.links.join());
            const link = p.locator('.gc-msg .gc-link').last();
            assert.strictEqual(await link.textContent(), 'https://example.org/pfad?q=');
            await link.click();
            const open2 = dialog(p).getByRole('link', { name: 'Jetzt öffnen' });
            assert.strictEqual(await open2.getAttribute('rel'), 'noopener noreferrer');
            assert.strictEqual(await open2.getAttribute('referrerpolicy'), 'no-referrer');
            await p.keyboard.press('Escape');
            await dialog(p).waitFor({ state: 'detached' });
            assert.strictEqual(await p.evaluate(() => document.activeElement.className), 'gc-link');
            await noCsp(p);
        });

        await t('Neue Unterhaltung: ungültig, ich selbst, ohne Gerät', async () => {
            const p = a.page;
            await btn(p, 'Neue Unterhaltung').click();
            const f = dialog(p).locator('input').first();
            await f.fill('<script>'); await btn(p, 'Öffnen').click();
            await p.getByText('Das ist keine gültige VRChat-ID.').waitFor();
            await f.fill(A); await btn(p, 'Öffnen').click();
            await p.getByText('Das bist du selbst.').waitFor();
            await f.fill('https://vrchat.com/home/user/' + F.U('e')); await btn(p, 'Öffnen').click();
            await dialog(p).waitFor({ state: 'detached' });
            await openConv(p, F.U('e'));
            await say(p, 'niemand da');
            await p.locator('.gc-toast', { hasText: 'noch nicht eingerichtet' }).waitFor();
            assert.strictEqual(await p.locator('.gc-composer textarea').inputValue(), 'niemand da');
            await p.locator('.gc-composer textarea').fill('');
            await openConv(p, B);
        });

        await t('Senden ohne Verbindung: „wird gesendet“, nach 10 Minuten „hängt“ mit Verwerfen', async () => {
            const p = a.page;
            srv.box.fail = (uid, act) => (uid === A && act === 'send' ? 'lost' : null);
            srv.box.fail = (uid, act) => (uid === A && act === 'send' ? Object.assign(new Error('weg'), { status: 503, retry: true }) : null);
            await say(p, 'bleibt liegen');
            await msg(p, 'bleibt liegen').locator('.gc-state', { hasText: 'wird gesendet' }).waitFor();
            await p.evaluate(() => { const real = Date.now.bind(Date); Date.now = () => real() + 11 * 60000; });
            await msg(p, 'bleibt liegen').locator('.gc-state', { hasText: 'Sendung hängt' }).waitFor({ timeout: 30000 });
            await msg(p, 'bleibt liegen').getByRole('button', { name: 'Verwerfen' }).click();
            await dialog(p).getByRole('button', { name: 'Verwerfen' }).click();
            await msg(p, 'bleibt liegen').locator('.gc-state', { hasText: 'vielleicht nicht angekommen' }).waitFor();
            srv.box.fail = null;
            await p.reload(); await inApp(p); await openConv(p, B);
            await sync();
            assert.ok(!(await bob.texts(A)).includes('bleibt liegen'));
        });

        await t('Sicherheitsnummer vergleichen und bestätigen; neues Gerät: zurückgehalten, erklärt, annehmen', async () => {
            const p = a.page;
            await p.getByRole('button', { name: 'Sicherheitsnummer vergleichen' }).click();
            await dialog(p).locator('.gc-safety span').first().waitFor();
            assert.strictEqual(await dialog(p).locator('.gc-safety span').count(), 12);
            await btn(p, 'Stimmt überein').click();
            await dialog(p).waitFor({ state: 'detached' });
            const bob2 = await F.client(srv.box, B);
            await bob2.chat.send(A, { text: 'von Gerät zwei' });
            const banner = p.locator('.gc-banner', { hasText: 'neues Gerät' });
            await banner.waitFor({ timeout: 30000 });
            assert.ok(!(await msgTexts(p)).includes('von Gerät zwei'));
            await banner.locator('summary').click();
            await banner.getByRole('button', { name: 'Annehmen' }).click();
            await dialog(p).getByText('angemeldet').first().waitFor();
            assert.strictEqual(await p.evaluate(() => document.activeElement.textContent), 'Nummer vergleichen', 'Hauptknopf');
            await btn(p, 'Ohne Vergleich annehmen').click();
            await waitText(p, 'von Gerät zwei');
            bob2.close();
        });

        await t('Widerruf und geänderte Nummer: je Grund ein Satz, „Neu vergleichen“; nach einem Widerruf bleibt der Hinweis', async () => {
            const p = a.page;
            // Zustand wie nach einem „devrev“ des Kontakts, direkt im Speicher dieses Browsers gesetzt
            const set = why => p.evaluate(async ([uid, who, why2]) => {
                const store = await GChatStore.open({ uid, confirmedAt: Date.now() });
                await store.tx(async tx => {
                    const info = (await tx.get('info', who)) || { changed: false, why: '', warn: {}, ses2: {}, created: {}, listed: [] };
                    info.changed = true; info.why = why2;
                    tx.put('info', who, info);
                    if (why2 === 'rev') tx.message(who, { id: 'rev:test', sys: true, kind: 'rev', from: who, text: 'Diese Person hat ein Gerät entfernt – neue Sicherheitsnummer.', at: Date.now() });
                });
                store.close();
            }, [A, B, why]);
            await set('rev');
            const banner = p.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' });
            await banner.waitFor({ timeout: 30000 });
            await p.locator('.gc-sys', { hasText: 'Diese Person hat ein Gerät entfernt' }).waitFor();
            assert.strictEqual(await banner.getByRole('button', { name: 'Verstanden' }).count(), 0);
            await banner.getByRole('button', { name: 'Neu vergleichen' }).click();
            await dialog(p).getByText('Ein Gerät wurde entfernt').waitFor();
            await p.keyboard.press('Escape');
            await set('cert');
            await p.locator('.gc-banner', { hasText: 'Ein bestätigtes Gerät ist dazugekommen.' }).waitFor({ timeout: 30000 });
            await set('');
            const added = p.locator('.gc-banner', { hasText: 'Ein neues Gerät ist dazugekommen.' });
            await added.waitFor({ timeout: 30000 });
            await added.getByRole('button', { name: 'Verstanden' }).click();
            await added.waitFor({ state: 'detached' });
        });

        await t('Gruppen-/App-Hinweise: „in der App ansehen“', async () => {
            await bob.chat.e2e.sendPayload(A, { t: 'call', op: 'offer', id: 'c1', at: Date.now() });
            await a.page.locator('.gc-sys', { hasText: 'Anruf – das geht nur in der App.' }).waitFor({ timeout: 30000 });
        });

        let a2;
        await t('Zweiter eigener Browser: „Das bin ich“, entfernen → dort „wurde entfernt“, keine Automatik', async () => {
            a2 = await open(A);
            await a2.page.locator('input[type=checkbox]').nth(1).uncheck();
            await btn(a2.page, 'Chat einrichten').click();
            await inApp(a2.page);
            const p = a.page;
            await nav(p, 'Geräte').click();
            const dev = p.locator('.gc-device', { hasText: 'Anderer Browser' });
            await dev.getByRole('button', { name: 'Das bin ich', exact: true }).click();
            await dialog(p).getByText('Gerätenummer').waitFor();
            await btn(p, 'Nummer vergleichen').click();
            await dialog(p).locator('.gc-code').waitFor();
            await btn(p, 'Stimmt überein').click();
            await dev.getByText('bestätigt', { exact: true }).waitFor({ timeout: 30000 });
            if (shots) await p.screenshot({ path: path.join(shots, '4-geraete-1024.png') });
            await dev.getByRole('button', { name: 'Entfernen', exact: true }).click();
            await dialog(p).getByRole('button', { name: 'Entfernen', exact: true }).click();
            await p.waitForFunction(() => document.querySelectorAll('.gc-device').length === 1);
            await a2.page.getByRole('heading', { name: 'Verschlüsselten Chat einrichten' }).waitFor({ timeout: 60000 });
            await a2.page.getByText('Dieses Gerät wurde entfernt. Richte den Chat neu ein.').waitFor();
            assert.strictEqual(Object.values(srv.box.devs).filter(d => d.uid === A).length, 1);
            await a2.page.waitForTimeout(1500);
            assert.strictEqual(Object.values(srv.box.devs).filter(d => d.uid === A).length, 1, 'keine automatische Neuanmeldung');
            await btn(a2.page, 'Alles auf diesem Gerät löschen').first().click();
            await dialog(a2.page).getByRole('button', { name: 'Alles löschen' }).click();
            await a2.page.getByRole('heading', { name: 'Gelöscht' }).waitFor();
            await a2.ctx.close();
        });

        let pw = 'Kirschbaum Fernrohr Sandale';
        await t('Sicherung: Zustand, prüfen (falsch/richtig), Passwort ändern, schwaches abgelehnt', async () => {
            const p = a.page;
            await nav(p, 'Sicherung').click();
            await p.getByText('Die Sicherung ist aktuell.').waitFor({ timeout: 60000 });
            const probe = p.locator('.gc-card', { hasText: 'Probiert nur' });
            await probe.locator('input').fill('0000-0000-0000-0000-0000-0000');
            await probe.getByRole('button', { name: 'Sicherung prüfen' }).click();
            await probe.getByText('passt nicht').waitFor({ timeout: 60000 });
            await probe.locator('input').fill(code);
            await probe.getByRole('button', { name: 'Sicherung prüfen' }).click();
            await probe.getByText('In Ordnung.').waitFor({ timeout: 60000 });
            const ch = p.locator('.gc-card', { hasText: 'Bisheriger Code' });
            await ch.locator('input[type=password]').first().fill(code);
            await ch.getByLabel('Eigenes Passwort').check();
            const fields = ch.locator('input[type=password]');
            await fields.nth(1).fill('kurz'); await fields.nth(2).fill('kurz');
            await ch.getByRole('button', { name: 'Passwort ändern' }).click();
            await ch.getByText('Mindestens 14 Zeichen.').last().waitFor();
            await fields.nth(1).fill(pw); await fields.nth(2).fill(pw);
            await ch.getByRole('button', { name: 'Passwort ändern' }).click();
            await dialog(p).getByRole('button', { name: 'Verstanden' }).click({ timeout: 90000 });
            await p.getByText('geschützt mit eigenem Passwort').waitFor({ timeout: 60000 });
        });

        await t('Wiederherstellen in frischem Browser: Zeitpunkt bestätigen; der alte Browser meldet „anderswo“', async () => {
            const b2 = await open(A), p = b2.page;
            await p.getByText('Sicherung wiederherstellen').waitFor();
            await p.locator('.gc-backup-item input').fill('falsch falsch falsch');
            await btn(p, 'Wiederherstellen').click();
            await p.locator('.gc-backup-item .gc-error', { hasText: 'passt nicht' }).waitFor({ timeout: 60000 });
            await p.locator('.gc-backup-item input').fill(pw);
            await btn(p, 'Wiederherstellen').click();
            await dialog(p).waitFor({ timeout: 60000 });
            assert.match(await dialog(p).locator('h2').textContent(), /Sicherung vom \d\d\.\d\d\.\d{4}, \d\d:\d\d einspielen\?/);
            await btn(p, 'Einspielen').click();
            await dialog(p).getByRole('button', { name: 'Verstanden' }).click({ timeout: 90000 });
            await inApp(p);
            await a.page.getByText('an anderer Stelle benutzt').waitFor({ timeout: 60000 });
            await a.page.close(); await a.ctx.close();
            a = b2;
            await noCsp(p);
        });

        await t('Einspielen fragt Geräte gesammelt ab (devices_many), mit Rückfall auf Einzelabfragen', async () => {
            const me = F.U('9'), s = await open(me), p = s.page;
            const secret = await setupWithCode(p), others = [await F.client(srv.box, F.U('7')), await F.client(srv.box, F.U('8'))];
            for (const o of others) await o.chat.send(me, { text: 'hallo' });
            await p.waitForFunction(() => document.querySelectorAll('.gc-row').length === 2, null, { timeout: 40000 });
            await nav(p, 'Sicherung').click();
            await p.getByText('Die Sicherung ist aktuell.').waitFor({ timeout: 60000 });
            await s.ctx.close();
            const used = [];
            for (const many of [true, 'part', false]) {
                srv.many = many;
                const from = srv.log.length, v = await open(me);
                await v.page.locator('.gc-backup-item input').fill(secret);
                await btn(v.page, 'Wiederherstellen').click();
                await btn(v.page, 'Einspielen').click({ timeout: 90000 });
                await dialog(v.page).getByRole('button', { name: 'Verstanden' }).click({ timeout: 90000 });
                await inApp(v.page);
                const seen = srv.log.slice(from).filter(x => x.uid === me).map(x => x.a), first = seen.indexOf('publish');
                used.push(many + ': ' + seen.slice(0, first).filter(a => a === 'devices_many').length + '/' + seen.slice(0, first).filter(a => a === 'devices').length);
                await v.ctx.close();
            }
            assert.deepStrictEqual(used, ['true: 1/0', 'part: 1/1', 'false: 1/2'], used.join(', '));
            srv.many = false;
            others.forEach(o => o.close());
        });

        await t('Sperren blendet alles aus, Entsperren nur per Klick', async () => {
            const p = a.page;
            await sync();   // die Gegenseite übernimmt das „hello“ der Wiederherstellung
            await bob.chat.send(A, { text: 'GEHEIM-9' });
            await nav(p, 'Chats').click();
            await p.locator('.gc-row[data-id="' + B + '"]').waitFor({ timeout: 30000 });
            await openConv(p, B);
            await waitText(p, 'GEHEIM-9');
            await nav(p, 'Sperren').click();
            await p.getByRole('heading', { name: 'Chat gesperrt' }).waitFor();
            assert.ok(!(await p.content()).includes('GEHEIM-9'));
            await p.reload();
            await p.getByRole('heading', { name: 'Chat gesperrt' }).waitFor();
            await btn(p, 'Entsperren').click();
            await inApp(p);
            await openConv(p, B);
            await waitText(p, 'GEHEIM-9');
        });

        await t('Sicherung löschen und Zustand „keine Sicherung“', async () => {
            const p = a.page;
            await nav(p, 'Sicherung').click();
            const card = p.locator('.gc-card', { hasText: 'Geht jederzeit' });
            await card.getByRole('button', { name: 'Sicherung löschen' }).click();
            await dialog(p).getByRole('button', { name: 'Löschen', exact: true }).click();
            await p.getByText('Für diesen Browser gibt es keine Sicherung.').waitFor({ timeout: 60000 });
            assert.strictEqual(Object.keys(srv.backups[A] || {}).length, 0);
        });

        await t('Tastatur: Sprungmarke, Bereiche, Liste mit Pfeilen, Fenster mit Fokusfalle, Escape zurück', async () => {
            const p = a.page;
            await nav(p, 'Chats').click();
            await p.locator('.gc-row').first().focus();
            await p.keyboard.press('ArrowDown');
            await p.keyboard.press('ArrowUp');
            await p.keyboard.press('Enter');
            await p.waitForFunction(() => document.activeElement.tagName === 'TEXTAREA' || document.activeElement.tagName === 'H2').catch(async () => {
                throw new Error('Fokus auf ' + await p.evaluate(() => document.activeElement.outerHTML.slice(0, 200) + ' | ' + document.querySelector('.gc-split').className));
            });
            await p.getByRole('button', { name: 'Sicherheitsnummer vergleichen' }).focus();
            await p.keyboard.press('Enter');
            await dialog(p).waitFor();
            for (let i = 0; i < 12; i++) { await p.keyboard.press('Tab'); assert.ok(await p.evaluate(() => !!document.activeElement.closest('.gc-dialog')), 'Fokus bleibt im Fenster'); }
            assert.ok(await p.locator('.gc-nav').isVisible(), 'Seitenleiste bleibt sichtbar');
            const box = await dialog(p).boundingBox(), navBox = await p.locator('.gc-nav').boundingBox();
            assert.ok(box.x >= navBox.x + navBox.width, 'Fenster liegt neben der Seitenleiste');
            await p.keyboard.press('Escape');
            await dialog(p).waitFor({ state: 'detached' });
            assert.strictEqual(await p.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Sicherheitsnummer vergleichen');
        });

        await t('Geteiltes Gerät: keine Sicherung; Abmelden löscht alles und entfernt das Gerät', async () => {
            const s = await open(F.U('c')), p = s.page;
            await p.locator('input[type=checkbox]').first().check();
            assert.ok(!(await p.getByText('Sicherung anlegen').isVisible()));
            await btn(p, 'Chat einrichten').click();
            await inApp(p);
            await nav(p, 'Einstellungen').click();
            await btn(p, 'Abmelden').click();
            await dialog(p).getByRole('button', { name: 'Abmelden' }).click();
            await p.getByRole('heading', { name: 'Abgemeldet' }).waitFor();
            assert.strictEqual(Object.values(srv.box.devs).filter(d => d.uid === F.U('c')).length, 0);
            await s.ctx.close();
        });

        await t('Kopplung: Code aus der Adresse, Warnung, Zahl, Sicherungsfrage, Abbruch, Fehler (Schnittstelle von gchat-pair.js)', async () => {
            const ctx = await browser.newContext({ locale: 'de-DE' });
            // Stellvertreter mit genau der Schnittstelle: die Schritte löst der Test selbst aus
            const stub = () => {
                window.__log = [];
                window.GChatPair = {
                    normalizeCode: t => { const x = String(t).toUpperCase().replace(/[\s-]/g, ''); return /^[0-9A-HJKMNP-TV-Z]{20}$/.test(x) ? x : ''; },
                    takeCode: (loc, hist) => { const m = /^#k=(.*)$/.exec(loc.hash); if (!m) return ''; hist.replaceState(null, '', loc.pathname); return window.GChatPair.normalizeCode(m[1]); },
                    create: o => {
                        let end;
                        const done = z => { end(z); return z; };
                        window.__pair = { step: z => { o.onState(z); }, done, ask: async () => { const r = await o.backup(null); window.__log.push(r ? 'backup ' + r.kind + ' ' + !!r.bk : 'ohne'); } };
                        window.__log.push('create ' + o.shared + ' ' + typeof o.backup);
                        return { run: code => { window.__log.push('run ' + code); o.onState({ step: 'connect' }); return new Promise(res => { end = res; }); }, cancel: () => { window.__log.push('cancel'); done({ step: 'cancelled' }); return true; }, state: () => ({}) };
                    },
                };
            };
            // die echte Datei darf den Stellvertreter nicht überschreiben
            await ctx.route('**/assets/js/gchat-pair.js*', r => r.fulfill({ contentType: 'text/javascript', body: '(' + stub + ')();' }));
            const s = await open(F.U('d'), { ctx, hash: '#k=ABCDEFGHJKMNPQRSTVWX' }), p = s.page;
            const input = p.getByLabel('Code aus der App');
            await input.waitFor();
            assert.strictEqual(await p.evaluate(() => location.hash), '');
            assert.strictEqual(await input.inputValue(), 'ABCDEFGHJKMNPQRSTVWX');
            assert.ok(await p.getByText('Koppeln nur, wenn du gerade selbst in der App einen Code erzeugt hast.').isVisible());
            assert.deepStrictEqual(await p.evaluate(() => window.__log), [], 'nie von selbst koppeln');
            await btn(p, 'Koppeln').click();
            await p.getByText('Warte auf die App').waitFor();
            await p.evaluate(() => window.__pair.step({ step: 'number', number: '123456' }));
            await p.getByText('123 456').waitFor();
            await p.evaluate(() => { window.__pair.ask(); });
            await p.getByText('Der Code gilt nur 3 Minuten').waitFor();
            await btn(p, 'Sicherung anlegen').click();
            const c = await p.locator('.gc-dialog .gc-code').textContent();
            await dialog(p).locator('input').fill(c.slice(-4));
            await btn(p, 'Weiter').click();
            await p.waitForFunction(() => window.__log.some(x => x === 'backup code true'));
            await btn(p, 'Kopplung abbrechen').click();
            await input.waitFor();
            await input.fill('zu kurz');
            await btn(p, 'Koppeln').click();
            await p.getByText('Das ist kein gültiger Code').waitFor();
            await input.fill('ABCD-EFGH-JKMN-PQRS-TVWX');
            await btn(p, 'Koppeln').click();
            await p.evaluate(() => window.__pair.done({ step: 'error', code: 'expired', error: 'Der Code ist abgelaufen. Erzeuge in der App einen neuen.' }));
            await p.getByText('Der Code ist abgelaufen.').waitFor();
            assert.deepStrictEqual(await p.evaluate(() => window.__log), ['create false function', 'run ABCDEFGHJKMNPQRSTVWX', 'backup code true', 'cancel', 'create false function', 'run ABCDEFGHJKMNPQRSTVWX']);
            await noCsp(p);
            await ctx.close();
        });

        await t('Kopplung mit der echten gchat-pair.js: lädt unter der Richtlinie, unbekannter Code → verständliche Meldung', async () => {
            if (!process.env.GCHAT_PAIR && !fs.existsSync(path.join(__dirname, '..', '..', 'assets/js/gchat-pair.js'))) return 'gchat-pair.js nicht vorhanden – übersprungen';
            const s = await open(F.U('6')), p = s.page;
            await p.getByLabel('Code aus der App').fill('ABCDEFGHJKMNPQRSTVWX');
            await btn(p, 'Koppeln').click();
            await btn(p, 'Ohne Sicherung').click({ timeout: 5000 }).catch(() => { /* je nach Stand wird erst später gefragt */ });
            assert.ok(!(await p.locator('#gchat').innerText()).includes('null'));
            await p.locator('.gc-card', { hasText: 'Code aus der App' }).locator('.gc-error:not(:empty)').last().waitFor({ timeout: 30000 });
            await noCsp(p);
            await s.ctx.close();
        });

        await t('Tätigkeit: „X-GN-Active“ nur nach echter Eingabe, nie beim Abfragen; 401 im Betrieb zeigt einen Hinweis, nie von selbst neu laden; App-Gerät braucht frische Anmeldung', async () => {
            const me = F.U('5'), s = await open(me), p = s.page;
            await p.locator('input[type=checkbox]').nth(1).uncheck();
            await btn(p, 'Chat einrichten').click();
            await inApp(p);
            await p.reload();
            await inApp(p);
            const from = srv.log.length;
            await p.waitForTimeout(6500);
            await p.evaluate(() => document.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true })));
            await p.waitForTimeout(300);
            const quiet = srv.log.slice(from).filter(x => x.uid === me);
            assert.ok(quiet.some(x => x.a === 'fetch') && !quiet.some(x => x.active), 'Abfragen und unechte Ereignisse melden keine Tätigkeit');
            await p.keyboard.press('Tab');
            await p.keyboard.press('Tab');
            await p.waitForTimeout(400);
            assert.strictEqual(srv.log.slice(from).filter(x => x.uid === me && x.active).length, 1, 'einmal je Minute');
            // ein App-Gerät daneben: Hinweis, und „confirm“ wird erklärt
            const app = await F.client(srv.box, me);
            srv.box.devs[await app.id()].kind = '';
            await nav(p, 'Geräte').click();
            await p.getByText('Um ein App-Gerät zu entfernen').waitFor({ timeout: 30000 });
            srv.box.fail = (uid, act) => (act === 'remove' ? Object.assign(new Error('Um ein App-Gerät zu entfernen, melde dich bitte noch einmal an.'), { status: 403, code: 'confirm' }) : null);
            await p.locator('.gc-device', { hasText: 'App' }).getByRole('button', { name: 'Entfernen', exact: true }).click();
            await dialog(p).getByRole('button', { name: 'Entfernen', exact: true }).click();
            await p.getByRole('heading', { name: 'Bitte neu anmelden' }).waitFor();
            await btn(p, 'Verstanden').click();
            let loads = 0;
            p.on('load', () => { loads++; });
            srv.box.fail = (uid, act) => (uid === me && act === 'fetch' ? Object.assign(new Error('Bitte anmelden.'), { status: 401, code: 'locked', retry: true }) : null);
            await p.getByRole('heading', { name: 'Bitte neu anmelden' }).waitFor({ timeout: 30000 });
            await p.waitForTimeout(1500);   // ein schon laufender Abruf darf zu Ende gehen
            const calls = srv.log.length;
            await p.waitForTimeout(8000);
            assert.strictEqual(loads, 0, 'nie von selbst neu laden');
            assert.deepStrictEqual(srv.log.slice(calls).filter(x => x.uid === me).map(x => x.a), [], 'kein weiteres Abfragen');
            srv.box.fail = null;
            await btn(p, 'Neu anmelden').click();
            await p.waitForURL(/gchat\.php\?weiter=1$/);
            await inApp(p);
            assert.strictEqual(loads, 1);
            app.close();
            await s.ctx.close();
        });

        await t('Kontoname vor dem Einrichten, ruhiger Hinweis bei Not-Aus, Code verlässt die Adresse auch ohne Kopplung', async () => {
            srv.name = 'Anni\u202E Test'; srv.panic = true;
            const ctx = await browser.newContext({ locale: 'de-DE' });
            await ctx.route('**/assets/js/gchat-pair.js*', r => r.fulfill({ contentType: 'text/javascript', body: '' }));
            const s = await open(F.U('4'), { ctx, hash: '#k=ABCDEFGHJKMNPQRSTVWX' }), p = s.page;
            await p.getByRole('heading', { name: 'Verschlüsselten Chat einrichten' }).waitFor();
            assert.strictEqual(await p.evaluate(() => location.hash), '');
            assert.strictEqual(await p.locator('.gc-account strong').first().textContent(), 'Anni Test');
            await p.locator('input[type=checkbox]').nth(1).uncheck();
            await btn(p, 'Chat einrichten').click();
            await inApp(p);
            await p.getByText('Not-Aus: Bilder, Sprachnachrichten und Alben sind gerade gesperrt.').waitFor();
            await noCsp(p);
            srv.name = ''; srv.panic = false;
            await ctx.close();
        });

        await t('Sprache Englisch: Oberfläche übersetzt, Fremdtext bleibt', async () => {
            const e = await open(A, { ctx: a.ctx });
            await e.page.evaluate(() => localStorage.setItem('gnLang', 'en'));
            await e.page.reload();
            await inApp(e.page);
            assert.ok(await e.page.locator('.gc-nav-item', { hasText: 'Settings' }).isVisible());
            assert.ok(await e.page.getByRole('button', { name: 'New conversation' }).isVisible());
            await e.page.evaluate(() => localStorage.removeItem('gnLang'));
            await e.page.close();
        });

        // ---------------------------------------------------------------- Aussehen: Kontrast, Schrift, Treffer, Quer-Scroll
        const audit = require('./gchat_ui_audit.js');
        let count = 0;
        await t('390/1024/1600 px, beide Themen: Schrift ≥ 12px, Kontrast ≥ 4,5:1, Treffer ≥ 28/44px, kein Quer-Scrollen', async () => {
            const problems = [];
            for (const [w, h, touch] of [[390, 780, true], [1024, 700, false], [1600, 900, false]]) {
                const ctx = await browser.newContext({ locale: 'de-DE', viewport: { width: w, height: h }, hasTouch: touch, isMobile: touch && name !== 'firefox', });
                // dasselbe Konto, eigenes frisches Gerät je Breite (IndexedDB wandert nicht mit)
                const v = await open(F.U(String(w % 10 === 0 && w === 390 ? 'f' : w === 1024 ? '1' : '2')), { ctx }), p = v.page, me = F.U(w === 390 ? 'f' : w === 1024 ? '1' : '2');
                for (const theme of ['ghostnode', 'warm']) {
                    await p.evaluate(th => { if (th === 'warm') localStorage.setItem('gnSiteTheme', 'warm'); else localStorage.removeItem('gnSiteTheme'); }, theme);
                    await p.reload();
                    await p.locator('h1[data-focus], .gc-nav').first().waitFor({ timeout: 60000 });
                    const check = async label => { const r = await audit(p, touch ? 44 : 28); count += r.checked; for (const x of r.problems) problems.push(w + '/' + theme + '/' + label + ': ' + x); };
                    if (await p.getByRole('heading', { name: 'Verschlüsselten Chat einrichten' }).count()) {
                        await check('einrichten');
                        if (shots && w === 390 && theme === 'ghostnode') await p.screenshot({ path: path.join(shots, '1-einrichten-390.png') });
                        await setupWithCode(p);
                    } else await inApp(p);
                    const peer = await F.client(srv.box, B);
                    await peer.chat.send(me, { text: 'Kommst du heute Abend mit in die Welt? Details: https://example.org/treffen ' + theme });
                    await p.locator('.gc-row[data-id="' + B + '"]').waitFor({ timeout: 40000 }).catch(() => {});
                    await check('liste');
                    if (!(await p.locator('.gc-composer').isVisible())) await openConv(p, B);
                    await waitText(p, 'Kommst du heute');
                    await p.locator('.gc-composer textarea').fill('Ja, gern. Ich bin ab 20 Uhr da.');
                    await p.getByRole('button', { name: 'Senden', exact: true }).click();
                    await waitText(p, 'ab 20 Uhr').catch(async e => { throw new Error('nicht sichtbar, ' + w + '/' + theme + ': ' + (await p.locator('#gchat').innerText()).replace(/\n/g, ' ').slice(0, 900)); });
                    let got;
                    const t0 = Date.now();   // je Runde kommt ein Gerät der Gegenseite dazu; unter Last gemessen bis 4 s, auf GitHub langsamer
                    while (!got && Date.now() - t0 < 40000) { await p.waitForTimeout(300); await peer.sync(); got = (await peer.store.history(me)).filter(m => !m.me && !m.sys).pop(); }
                    assert.ok(got, 'die Antwort kommt bei der Gegenseite an (' + w + '/' + theme + ', ' + (Date.now() - t0) + ' ms): ' + (await p.locator('.gc-msg.me').last().innerText()).replace(/\n/g, ' ') + ' | ' + (await p.locator('.gc-toast, .gc-offline').allInnerTexts()).join(' / '));
                    await peer.chat.react(me, got.id, '👍', true);
                    await p.locator('.gc-chip').first().waitFor({ timeout: 30000 });
                    await check('verlauf');
                    if (shots && theme === 'ghostnode' && w !== 1024) await p.screenshot({ path: path.join(shots, (w === 390 ? '2-verlauf-390' : '3-verlauf-1600') + '.png') });
                    if (shots && theme === 'warm' && w === 1024) await p.screenshot({ path: path.join(shots, '5-verlauf-warm-1024.png') });
                    await msg(p, 'ab 20 Uhr').locator('.gc-more').click();
                    await check('aktionen');
                    await p.keyboard.press('Escape');
                    await p.getByRole('button', { name: 'Sicherheitsnummer vergleichen' }).click();
                    await dialog(p).waitFor();
                    await check('nummer');
                    await p.keyboard.press('Escape');
                    for (const [label, sel] of [['geraete', 'Geräte'], ['sicherung', 'Sicherung'], ['einstellungen', 'Einstellungen']]) {
                        await nav(p, sel).click();
                        await p.locator('.gc-page .gc-card').first().waitFor({ timeout: 40000 });
                        await p.waitForTimeout(200);
                        await check(label);
                        if (shots && w === 1600 && theme === 'warm' && label === 'sicherung') await p.screenshot({ path: path.join(shots, '6-sicherung-warm-1600.png') });
                    }
                    await nav(p, 'Einstellungen').click();
                    await btn(p, 'Chat sperren').click();
                    await p.getByRole('heading', { name: 'Chat gesperrt' }).waitFor();
                    await check('gesperrt');
                    await btn(p, 'Entsperren').click();
                    await inApp(p);
                    peer.close();
                    await noCsp(p);
                }
                await ctx.close();
            }
            assert.strictEqual(problems.length, 0, problems.length + ' Funde: ' + Array.from(new Set(problems)).slice(0, 12).join(' | '));
            return count + ' Elemente geprüft';
        });
    } finally {
        await browser.close();
        srv.close();
    }
    if (noisy.length) { fails++; console.log('FAIL Konsole: ' + Array.from(new Set(noisy)).slice(0, 5).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
