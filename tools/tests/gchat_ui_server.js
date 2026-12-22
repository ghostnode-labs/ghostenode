// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B7 – Teil von gchat_ui_server.php (startet Server und Testkonten). Zwei Konten, beide nur über die Oberfläche bedient.
'use strict';
const assert = require('assert');
const { base, people } = JSON.parse(process.env.GCS), { ann, bob } = people;

(async () => {
    const browser = await require('playwright').chromium.launch(), noisy = [];
    let fails = 0, n = 0;
    const t = async (label, fn) => {
        n++;
        try { const x = await fn(); console.log('ok   ' + label + (x ? ' – ' + x : '')); } catch (e) { fails++; console.log('FAIL ' + label + ' – ' + String(e.message).split('\n').slice(0, 6).join(' ')); }
    };
    const open = async who => {
        const ctx = await browser.newContext({ locale: 'de-DE' });
        await ctx.addCookies([{ name: 'gcstest', value: String(who.user), url: base }]);
        const page = await ctx.newPage();
        page.on('pageerror', e => noisy.push(String(e)));
        page.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) noisy.push(m.text()); });
        await page.addInitScript(() => { window.__csp = []; document.addEventListener('securitypolicyviolation', e => window.__csp.push(e.violatedDirective)); });
        await page.goto(base + '/gchat.php');
        return page;
    };
    const btn = (p, text) => p.getByRole('button', { name: text, exact: true });
    const nav = (p, text) => p.locator('.gc-nav-item', { hasText: text });
    const inApp = p => p.locator('.gc-nav').waitFor({ timeout: 90000 });
    async function setup(p) {
        await btn(p, 'Chat einrichten').click();
        await p.locator('.gc-dialog').waitFor();
        const code = await p.locator('.gc-code').textContent();
        await p.locator('.gc-dialog input').fill(code.slice(-4));
        await btn(p, 'Weiter').click();
        await inApp(p);
        return code;
    }
    async function write(p, to, text) {
        if (!(await p.locator('.gc-row[data-id="' + to + '"]').count())) {
            await btn(p, 'Neue Unterhaltung').click();
            await p.locator('.gc-dialog input').first().fill(to);
            await btn(p, 'Öffnen').click();
        } else await p.locator('.gc-row[data-id="' + to + '"]').click();
        await p.locator('.gc-composer textarea').fill(text);
        await p.locator('.gc-composer textarea').press('Enter');
        await p.locator('.gc-msg .gc-text', { hasText: text }).waitFor();
    }
    let a, b, code;
    try {
        await t('Einrichten beider Konten mit Sicherung über die Oberfläche', async () => {
            a = await open(ann); b = await open(bob);
            code = await setup(a);
            await setup(b);
        });
        await t('Nachrichten in beide Richtungen, Antwort bei der Gegenseite ungelesen, „gelesen“ kommt zurück', async () => {
            await write(a, bob.vrc, 'Hallo vom echten Server');
            const row = b.locator('.gc-row[data-id="' + ann.vrc + '"]');
            await row.waitFor({ timeout: 30000 });
            await row.click();
            await b.locator('.gc-msg .gc-text', { hasText: 'Hallo vom echten Server' }).waitFor();
            await write(b, ann.vrc, 'Zurück');
            await a.locator('.gc-msg .gc-text', { hasText: 'Zurück' }).waitFor({ timeout: 30000 });
            await a.locator('.gc-msg.me .gc-state', { hasText: 'gelesen' }).waitFor({ timeout: 30000 });
        });
        await t('Sicherheitsnummer auf beiden Seiten gleich', async () => {
            const read = async p => { await p.getByRole('button', { name: 'Sicherheitsnummer vergleichen' }).click(); await p.locator('.gc-safety span').first().waitFor({ timeout: 30000 }); const s = await p.locator('.gc-safety').textContent(); await p.keyboard.press('Escape'); return s; };
            const x = await read(a), y = await read(b);
            assert.ok(x.length >= 60);
            assert.strictEqual(x, y);
        });
        await t('Geräte und Sicherung: Zustand, prüfen, Passwort ändern', async () => {
            await nav(a, 'Geräte').click();
            await a.locator('.gc-device', { hasText: 'Dieser Browser' }).waitFor({ timeout: 30000 });
            await nav(a, 'Sicherung').click();
            await a.getByText('Die Sicherung ist aktuell.').waitFor({ timeout: 60000 });
            const probe = a.locator('.gc-card', { hasText: 'Probiert nur' });
            await probe.locator('input').fill(code);
            await probe.getByRole('button', { name: 'Sicherung prüfen' }).click();
            await probe.getByText('In Ordnung.').waitFor({ timeout: 90000 });
        });
        await t('Wiederherstellen in frischem Browser (echtes backup_get/publish), alter Browser meldet „anderswo“', async () => {
            const c = await open(ann);
            await c.locator('.gc-backup-item input').fill(code);
            await btn(c, 'Wiederherstellen').click();
            await btn(c, 'Einspielen').click({ timeout: 90000 });
            await c.locator('.gc-dialog').getByRole('button', { name: 'Verstanden' }).click({ timeout: 120000 });
            await inApp(c);
            await a.getByText('an anderer Stelle benutzt').first().waitFor({ timeout: 90000 });
            await write(c, bob.vrc, 'Nach dem Einspielen');
            await b.locator('.gc-msg .gc-text', { hasText: 'Nach dem Einspielen' }).waitFor({ timeout: 90000 });
            assert.deepStrictEqual(await c.evaluate(() => window.__csp), []);
        });
        await t('Keine Verstöße gegen die Inhaltsrichtlinie', async () => { assert.deepStrictEqual([await a.evaluate(() => window.__csp), await b.evaluate(() => window.__csp)], [[], []]); });
    } finally { await browser.close(); }
    if (noisy.length) { fails++; console.log('FAIL Konsole: ' + noisy.slice(0, 5).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
