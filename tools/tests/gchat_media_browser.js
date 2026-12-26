// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B9 – Bilder, Sprachnachrichten, Tippen und Gruppen in einem echten Browser (Playwright) gegen den Schein-Briefkasten,
// mit derselben strengen Richtlinie wie die Chat-Adresse. Aufruf: node tools/tests/gchat_media_browser.js [chromium|firefox|webkit]
//   GCHAT_PAGES / GCHAT_BRAND wie gchat_ui_browser.js; GCHAT_SHOTS = Ordner für Bildschirmfotos. Nichts geht ins Netz.
//   Sprachaufnahme mit dem künstlichen Mikrofon von Chromium/Firefox; fehlt eines, wird der Aufnahme-Teil übersprungen (WebKit).
'use strict';
const assert = require('assert');
const path = require('path');
const F = require('./gchat_fake.js');
const U = require('./gchat_ui_fake.js');
const audit = require('./gchat_ui_audit.js');
const A = F.U('a'), B = F.U('b'), C = F.U('c');

/** JPEG (aus dem Browser) mit angehängtem EXIF-Abschnitt samt „Aufnahmeort“ */
function withExif(jpeg) {
    const body = Buffer.concat([Buffer.from('Exif\0\0II*\0\x08\0\0\0\0\0'), Buffer.from('GEHEIMER-ORT 52.5200N 13.4050E')]);
    const head = Buffer.from([0xff, 0xe1, (body.length + 2) >> 8, (body.length + 2) & 255]);
    return Buffer.concat([jpeg.subarray(0, 2), head, body, jpeg.subarray(2)]);
}

(async () => {
    const srv = await U.start(), name = process.argv[2] || 'chromium', shots = process.env.GCHAT_SHOTS || '';
    srv.many = true;
    const launch = name === 'chromium' ? { args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] }
        : name === 'firefox' ? { firefoxUserPrefs: { 'media.navigator.streams.fake': true, 'media.navigator.permission.disabled': true } } : {};
    const browser = await require('playwright')[name].launch(launch);
    console.log(name + ' ' + browser.version());
    let fails = 0, n = 0;
    const noisy = [];
    const t = async (label, fn) => {
        n++;
        try { const info = await fn(); console.log('ok   ' + label + (info ? ' – ' + info : '')); }
        catch (e) {
            fails++; console.log('FAIL ' + label + ' – ' + String(e.message).split('\n').slice(0, 8).join(' '));
            if (shots) for (const [i, c] of browser.contexts().entries()) for (const pg of c.pages()) await pg.screenshot({ path: path.join(shots, 'fail-' + n + '-' + i + '.png') }).catch(() => {});
        }
    };
    const open = async (uid, viewport) => {
        const ctx = await browser.newContext({ viewport: viewport || { width: 1024, height: 700 }, locale: 'de-DE' });
        await ctx.addCookies([{ name: 'gcu', value: uid, url: srv.url }]);
        if (name === 'chromium') await ctx.grantPermissions(['microphone'], { origin: new URL(srv.url).origin });
        const page = await ctx.newPage();
        page.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) noisy.push(m.text()); });
        page.on('pageerror', e => noisy.push(String(e)));
        page.on('dialog', d => { noisy.push('Browser-Dialog: ' + d.message()); d.dismiss(); });
        await page.addInitScript(() => {
            window.__csp = []; document.addEventListener('securitypolicyviolation', e => window.__csp.push(e.violatedDirective + ' ' + e.blockedURI));
            window.__urls = new Set();
            const make = URL.createObjectURL.bind(URL), drop = URL.revokeObjectURL.bind(URL);
            URL.createObjectURL = b => { const u = make(b); window.__urls.add(u); return u; };
            URL.revokeObjectURL = u => { window.__urls.delete(u); drop(u); };
        });
        await page.goto(srv.url + 'gchat.php');
        return page;
    };
    const btn = (p, text) => p.getByRole('button', { name: text, exact: true });
    const dialog = p => p.locator('.gc-dialog');
    const openConv = async (p, id) => { await p.locator('.gc-row[data-id="' + id + '"]').click(); await p.locator('.gc-composer').waitFor(); };
    const urls = p => p.evaluate(() => window.__urls.size);
    const noCsp = async p => assert.deepStrictEqual(await p.evaluate(() => window.__csp), []);
    async function setup(p) {
        await btn(p, 'Chat einrichten').click();
        await dialog(p).waitFor();
        const code = await p.locator('.gc-code').textContent();
        await dialog(p).locator('input').fill(code.slice(-4));
        await btn(p, 'Weiter').click();
        await p.locator('.gc-nav').waitFor({ timeout: 90000 });
    }
    const pick = async (p, button, file) => {
        const [chooser] = await Promise.all([p.waitForEvent('filechooser'), btn(p, button).click()]);
        await chooser.setFiles(file);
    };

    let p, bob, carl;
    /** auf ein Ereignis warten statt auf eine feste Zeit (großzügig; ob es eintrat, prüft danach der Aufrufer) */
    const until = async (done, ms) => { const end = Date.now() + (ms || 30000); while (!(await done()) && Date.now() < end) await new Promise(r => setTimeout(r, 100)); };
    try {
        bob = await F.client(srv.box, B);
        carl = await F.client(srv.box, C);
        p = await open(A);
        await setup(p);
        await bob.chat.send(A, { text: 'Hallo' });
        await p.locator('.gc-row[data-id="' + B + '"]').waitFor({ timeout: 30000 });
        await openConv(p, B);

        await t('Bild senden: Vorschau, neu kodiert (EXIF/Ort weg), Beschreibung als Alternativtext, Tastatur zum Vergrößern', async () => {
            const jpeg = Buffer.from((await p.evaluate(() => { const c = document.createElement('canvas'); c.width = 2600; c.height = 1000; const x = c.getContext('2d'); x.fillStyle = '#38d5e6'; x.fillRect(0, 0, 2600, 1000); return c.toDataURL('image/jpeg'); })).split(',')[1], 'base64');
            const file = withExif(jpeg);
            assert.ok(file.includes('GEHEIMER-ORT'));
            await pick(p, 'Bild senden', { name: 'IMG_20251225_wohnung.jpg', mimeType: 'image/jpeg', buffer: file });
            await dialog(p).locator('.gc-preview').waitFor();
            await dialog(p).locator('textarea').fill('Blick vom Balkon');
            await dialog(p).getByRole('button', { name: 'Senden', exact: true }).click();
            await p.locator('.gc-msg.me .gc-photo').waitFor({ timeout: 30000 });
            assert.strictEqual(await p.locator('.gc-msg.me .gc-photo').getAttribute('alt'), 'Blick vom Balkon');
            let m;
            await until(async () => { await bob.sync(); m = (await bob.store.history(A)).find(x => x.img); return !!m; });
            const got = await bob.chat.attachment(m).catch(e => { throw new Error(e.message + ' – Anhang ' + JSON.stringify(m.img && m.img.b) + ', beim Server: ' + JSON.stringify(Object.entries(srv.box.blobs).map(([id, z]) => [id, [...z.allow]]))); });
            assert.ok(!Buffer.from(got.bytes).includes('GEHEIMER-ORT') && !Buffer.from(got.bytes).includes('Exif'));
            await p.waitForFunction(() => document.querySelector('.gc-photo') && document.querySelector('.gc-photo').naturalWidth > 0, null, { timeout: 30000 });
            assert.ok(Math.max(...await p.evaluate(() => [document.querySelector('.gc-photo').naturalWidth, document.querySelector('.gc-photo').naturalHeight])) === 2048);
            const sent = srv.box.calls.filter(x => x.a === 'blob_put').pop().b;
            assert.ok(!JSON.stringify(sent).includes('wohnung'), 'kein Dateiname an den Server');
            await p.locator('.gc-msg.me .gc-imgbtn').focus();
            await p.keyboard.press('Enter');
            await dialog(p).locator('.gc-bigimg').waitFor();
            await p.keyboard.press('Escape');
            assert.strictEqual(await dialog(p).count(), 0);
            assert.ok(await p.evaluate(() => document.activeElement.classList.contains('gc-imgbtn')), 'Fokus zurück');
            await noCsp(p);
        });

        await t('Bild empfangen; SVG und kaputte Datei als Bild: nur Hinweis, nie angezeigt; Dateiwahl ohne SVG', async () => {
            const png = Buffer.from((await p.evaluate(() => { const c = document.createElement('canvas'); c.width = 60; c.height = 40; c.getContext('2d').fillRect(0, 0, 30, 40); return c.toDataURL('image/png'); })).split(',')[1], 'base64');
            await bob.chat.sendImage(A, new Uint8Array(png), 'von Bob');
            await p.locator('.gc-msg.them .gc-photo').waitFor({ timeout: 30000 });
            await bob.chat.sendImage(A, new Uint8Array(png), 'kaputt');
            const id = Object.keys(srv.box.blobs).pop();
            srv.box.blobs[id].data = Buffer.from(srv.box.blobs[id].data).fill(1, 0, 20);
            await p.locator('.gc-msg.them .gc-att', { hasText: 'beschädigt' }).waitFor({ timeout: 30000 });
            await pick(p, 'Bild senden', { name: 'x.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>') });
            await p.locator('.gc-toast', { hasText: 'Nur Bilder als PNG' }).waitFor();
            assert.strictEqual(await dialog(p).count(), 0);
        });

        if (name !== 'webkit') await t('Sprachnachricht: aufnehmen, abbrechen, anhören vor dem Senden, senden, beim Empfang abspielen', async () => {
            await btn(p, 'Sprachnachricht aufnehmen').click();
            await p.locator('.gc-rec').waitFor();
            await btn(p, 'Abbrechen').click();
            assert.ok(await p.locator('.gc-recbar').isHidden());
            await btn(p, 'Sprachnachricht aufnehmen').click();
            await p.locator('.gc-rec').waitFor();
            await p.waitForTimeout(1600);
            await btn(p, 'Fertig').click();
            await p.locator('.gc-recbar audio').waitFor();
            const before = (await bob.store.history(A)).filter(x => x.voice).length;
            await p.locator('.gc-recbar').getByRole('button', { name: 'Senden' }).click();
            await p.locator('.gc-msg.me .gc-att button', { hasText: 'Sprachnachricht anhören' }).waitFor({ timeout: 30000 });
            await bob.sync();
            const m = (await bob.store.history(A)).filter(x => x.voice)[before];
            assert.ok(m.voice.d >= 1000 && /^audio\/(webm|ogg)$/.test(m.voice.m), m.voice.m + ' ' + m.voice.d);
            const got = await bob.chat.attachment(m);
            await bob.chat.sendVoice(A, got.bytes, m.voice.d, m.voice.w);
            const their = p.locator('.gc-msg.them .gc-att button', { hasText: 'Sprachnachricht anhören' });
            await their.waitFor({ timeout: 30000 });
            await p.evaluate(() => { document.addEventListener('error', e => { if (e.target && e.target.tagName === 'AUDIO') window.gnAudioErr = (e.target.error ? e.target.error.code + ' ' + e.target.error.message : '?'); }, true); });
            await their.click();
            const player = () => p.locator('.gc-msg.them audio').waitFor({ timeout: 10000 }).then(() => true, async e => {
                const why = await p.evaluate(() => window.gnAudioErr || 'kein Fehlerereignis');
                // Rechner ohne Tonausgabe (kommt auf GitHub in Firefox vor): Dann müssen Hinweis und Knopf für den neuen Versuch da sein
                if (/MediaSink/.test(why)) { await p.locator('.gc-msg.them .gc-att', { hasText: 'Prüfe die Tonausgabe' }).waitFor(); await their.last().waitFor(); return false; }
                throw new Error('kein Abspieler: ' + why + ' – ' + e.message.split('\n')[0]);
            });
            if (await player()) {   // Abspielfehler: Hinweis, und der Knopf für einen neuen Versuch ist wieder da und spielt
                await p.locator('.gc-msg.them audio').last().evaluate(a => a.dispatchEvent(new Event('error')), undefined, { timeout: 5000 }).catch(async e => { if (!/MediaSink/.test(await p.evaluate(() => window.gnAudioErr || ''))) throw e; });   // der echte Tonfehler kann schneller sein
                await p.locator('.gc-msg.them .gc-att', { hasText: 'Prüfe die Tonausgabe' }).waitFor();
                await their.last().waitFor();
                assert.strictEqual(await p.locator('.gc-msg.them audio').count(), 0);
                await their.last().click();
                await player();
            }
            await noCsp(p);
            return m.voice.m;
        });

        await t('Mikrofon abgelehnt: verständliche Meldung, keine Aufnahme', async () => {
            const q = await open(A === B ? A : F.U('d'));
            await setup(q);
            await q.evaluate(() => { navigator.mediaDevices.getUserMedia = () => Promise.reject(Object.assign(new Error('x'), { name: 'NotAllowedError' })); });
            const dan = await F.client(srv.box, F.U('e'));
            await dan.chat.send(F.U('d'), { text: 'x' });
            await q.locator('.gc-row[data-id="' + F.U('e') + '"]').waitFor({ timeout: 30000 });
            await openConv(q, F.U('e'));
            await btn(q, 'Sprachnachricht aufnehmen').click();
            await q.locator('.gc-toast', { hasText: name === 'webkit' ? /Mikrofon|WebM/ : 'Kein Zugriff auf das Mikrofon' }).or(dialog(q)).first().waitFor();
            await q.context().close();
        });

        await t('Unterhaltung wechseln gibt Blob-Adressen frei', async () => {
            assert.ok(await urls(p) > 0);
            await p.locator('.gc-nav-item', { hasText: 'Geräte' }).click();
            await p.getByRole('heading', { name: 'Geräte', exact: true }).waitFor();
            assert.strictEqual(await urls(p), 0);
            await p.locator('.gc-nav-item', { hasText: 'Chats' }).click();
            await openConv(p, B);
        });

        await t('Schild: ein Klick geht nicht verloren, auch wenn das Symbol zwischen Drücken und Loslassen ersetzt wird', async () => {
            const shield = p.locator('.gc-conv-head [aria-label^="Sicherheitsnummer"]');
            await shield.waitFor();
            const z = await shield.boundingBox();
            await p.mouse.move(z.x + z.width / 2, z.y + z.height / 2);
            await p.mouse.down();
            await shield.evaluate(b => { const c = b.firstElementChild; b.replaceChild(c.cloneNode(true), c); });
            await p.mouse.up();
            await dialog(p).waitFor({ timeout: 30000 });
            await p.keyboard.press('Escape');
            assert.strictEqual(await shield.evaluate(b => getComputedStyle(b.firstElementChild).pointerEvents), 'none');
        });

        await t('Neue Nachricht: unveränderte Nachrichten bleiben dasselbe Element, der Fokus bleibt', async () => {
            const first = p.locator('.gc-msg').first();
            await first.evaluate(n => { n.__same = 1; n.querySelector('button, a') ? n.querySelector('button, a').focus() : n.focus(); window.__focus = document.activeElement; });
            await bob.chat.send(A, { text: 'noch eine für den Fokus' });
            await p.locator('.gc-msg .gc-text', { hasText: 'noch eine für den Fokus' }).waitFor({ timeout: 30000 });
            assert.strictEqual(await first.evaluate(n => n.__same), 1);
            assert.ok(await p.evaluate(() => document.activeElement === window.__focus && window.__focus.isConnected), 'Fokus weg');
        });

        await t('Tippen: Anzeige beim Empfänger und beim Sender abschaltbar', async () => {
            await p.locator('.gc-composer textarea').fill('ich tippe');
            await until(async () => { await bob.sync(); const x = bob.typed.slice(-1)[0]; return !!x && x[0] === A && x[1] === true; });
            assert.deepStrictEqual(bob.typed.slice(-1)[0], [A, true]);
            await p.locator('.gc-composer textarea').fill('');
            await bob.chat.typing(A, true);
            await p.locator('.gc-typing', { hasText: 'schreibt' }).waitFor({ timeout: 20000 });
            await p.locator('.gc-typing', { hasText: 'schreibt' }).waitFor({ state: 'hidden', timeout: 12000 }).catch(async () => assert.strictEqual(await p.locator('.gc-typing').textContent(), ''));
            await p.locator('.gc-nav-item', { hasText: 'Einstellungen' }).click();
            await p.getByLabel('„… schreibt gerade“ zeigen').uncheck();
            await p.locator('.gc-nav-item', { hasText: 'Chats' }).click();
            await openConv(p, B);
            const count = () => srv.box.calls.filter(x => x.a === 'send' && x.uid === A && x.b.msgs.every(m => m.eph)).length, before = count();
            await p.locator('.gc-composer textarea').fill('leise');
            await p.waitForTimeout(800);
            assert.strictEqual(count(), before);
            await p.locator('.gc-composer textarea').fill('');
        });

        await t('Gruppe: anlegen, schreiben, Namen, Mitglieder, entfernen, verlassen', async () => {
            await carl.chat.send(A, { text: 'ich auch' });
            await p.locator('.gc-row[data-id="' + C + '"]').waitFor({ timeout: 30000 });
            await btn(p, 'Neue Gruppe').click();
            await dialog(p).getByLabel('Gruppenname').fill('<b>Rudel</b>');
            for (const box of await dialog(p).locator('.gc-pick input').all()) await box.check();
            await dialog(p).getByRole('button', { name: 'Gruppe erstellen' }).click();
            await p.locator('.gc-conv-title h2', { hasText: '<b>Rudel</b>' }).waitFor({ timeout: 30000 });
            await p.locator('.gc-composer textarea').fill('Hallo Rudel');
            await p.locator('.gc-composer textarea').press('Enter');
            await p.locator('.gc-msg .gc-text', { hasText: 'Hallo Rudel' }).waitFor();
            await bob.sync(); await carl.sync();
            const gid = (await bob.chat.groups.all())[0].id;
            assert.ok((await carl.store.history('g:' + gid)).some(x => x.text === 'Hallo Rudel'));
            await bob.chat.send('g:' + gid, { text: 'Hi von Bob' });
            await p.locator('.gc-msg.them .gc-text', { hasText: 'Hi von Bob' }).waitFor({ timeout: 30000 });
            assert.ok(await p.locator('.gc-msg.them .gc-from').count() >= 1);
            await btn(p, 'Mitglieder und Gruppe').click();
            await dialog(p).locator('.gc-member').first().waitFor();
            assert.strictEqual(await dialog(p).locator('.gc-member').count(), 3);
            await dialog(p).locator('.gc-member button').last().click();
            await p.getByRole('alertdialog').getByRole('button', { name: 'Entfernen', exact: true }).click();
            await p.locator('.gc-sys', { hasText: 'entfernt – neue Schlüssel' }).waitFor({ timeout: 30000 });
            await btn(p, 'Mitglieder und Gruppe').click();
            await dialog(p).getByRole('button', { name: 'Gruppe verlassen' }).click();
            await p.getByRole('alertdialog').getByRole('button', { name: 'Verlassen', exact: true }).click();
            await p.locator('.gc-row[data-id="g:' + gid + '"]').waitFor({ state: 'detached', timeout: 30000 });
            await bob.sync();
            assert.ok((await bob.chat.groups.info(gid)).members.indexOf(A) < 0);
            await noCsp(p);
        });

        await t('Not-Aus: Bilder verschwinden aus Ansicht und Speicher, Knöpfe gesperrt, Text geht weiter', async () => {
            await openConv(p, B);
            await p.locator('.gc-att').first().scrollIntoViewIfNeeded();
            await p.locator('.gc-photo').first().waitFor({ timeout: 30000 });
            srv.box.panic = true;
            await p.locator('.gc-note-line', { hasText: 'Not-Aus' }).first().waitFor({ timeout: 30000 });
            assert.strictEqual(await p.locator('.gc-photo').count(), 0);
            assert.strictEqual(await urls(p), 0);
            assert.ok(await btn(p, 'Bild senden').isDisabled() && await btn(p, 'Sprachnachricht aufnehmen').isDisabled());
            await p.locator('.gc-composer textarea').fill('geht noch');
            await p.locator('.gc-composer textarea').press('Enter');
            await p.locator('.gc-msg .gc-text', { hasText: 'geht noch' }).waitFor();
            srv.box.panic = false;
        });

        await t('Not-Aus bei offenem Großbild und offener Sende-Vorschau: sofort zu; danach „Erneut prüfen“', async () => {
            await openConv(p, B);
            await p.locator('.gc-nav-item', { hasText: 'Geräte' }).click();
            await p.locator('.gc-nav-item', { hasText: 'Chats' }).click();
            await openConv(p, B);
            // vom Fall davor: die Sperre bleibt bis zum Klick
            if (await btn(p, 'Erneut prüfen').count()) await btn(p, 'Erneut prüfen').click();
            await p.locator('.gc-att').first().scrollIntoViewIfNeeded();
            await p.locator('.gc-imgbtn').first().click();
            await dialog(p).locator('.gc-bigimg').waitFor();
            srv.box.panic = true;
            await p.locator('.gc-bigimg').waitFor({ state: 'detached', timeout: 30000 });
            assert.strictEqual(await urls(p), 0);
            await btn(p, 'Erneut prüfen').click();
            await p.locator('.gc-toast', { hasText: 'Not-Aus' }).waitFor();
            srv.box.panic = false;
            await btn(p, 'Erneut prüfen').click();
            await p.locator('.gc-panicbar').waitFor({ state: 'detached', timeout: 30000 });
            assert.ok(await btn(p, 'Bild senden').isEnabled());
            const png = Buffer.from((await p.evaluate(() => { const c = document.createElement('canvas'); c.width = 30; c.height = 30; c.getContext('2d').fillRect(0, 0, 15, 30); return c.toDataURL('image/png'); })).split(',')[1], 'base64');
            await pick(p, 'Bild senden', { name: 'a.png', mimeType: 'image/png', buffer: png });
            await dialog(p).locator('.gc-preview').waitFor();
            srv.box.panic = true;
            await p.locator('.gc-preview').waitFor({ state: 'detached', timeout: 30000 });
            assert.strictEqual(await urls(p), 0);
            srv.box.panic = false;
            await btn(p, 'Erneut prüfen').click();
            await p.locator('.gc-panicbar').waitFor({ state: 'detached', timeout: 30000 });
        });

        await t('Melden: Bild und Sprachnachricht als Platzhalter mit Bildbeschreibung – nie Bild, Aufnahme oder Schlüssel', async () => {
            await btn(p, 'Nachrichten melden').click();
            const picks = dialog(p).locator('.gc-pick li', { hasText: '[Bild, nicht übertragen]' });
            await picks.first().waitFor();
            assert.ok(await dialog(p).locator('.gc-pick li', { hasText: 'Text dazu: von Bob' }).count() > 0);
            await picks.last().locator('input').check();
            const them = dialog(p).locator('.gc-pick li', { hasText: 'Kontakt' }).filter({ hasText: 'nicht übertragen' });
            await them.first().locator('input').check();
            await dialog(p).locator('select').selectOption('minor');
            await btn(p, 'Weiter zur Vorschau').click();
            await dialog(p).getByText('Das wird gesendet').waitFor();
            const shown = await dialog(p).locator('.gc-pick').textContent();
            assert.ok(shown.includes('nicht übertragen'), shown);
            await btn(p, 'An das Team senden').click();
            await p.locator('.gc-dialog h2', { hasText: 'Gemeldet' }).waitFor();
            const sent = srv.reports.pop().body;
            assert.ok(sent.msgs.every(m => /^(img|voice)$/.test(m.kind)), JSON.stringify(sent.msgs));
            for (const m of sent.msgs) if (m.text) assert.ok(shown.includes('Text dazu: ' + m.text), 'Vorschau zeigt nicht, was gesendet wird: ' + m.text);
            assert.ok(sent.msgs.some(m => m.text === 'von Bob'), JSON.stringify(sent.msgs));
            assert.ok(!JSON.stringify(sent).includes('"k"'));
            await btn(p, 'Nicht blockieren').click();
        });

        await t('Ungefragte Gruppe: deutliche Einladung mit Ansehen, Verlassen, Blockieren', async () => {
            const eve = await F.client(srv.box, F.U('f'));
            const g = await eve.chat.groups.create('Werbung', [A]);
            await eve.chat.send('g:' + g.id, { text: 'kauf jetzt' });
            const row = p.locator('.gc-row[data-id="g:' + g.id + '"]');
            await row.waitFor({ timeout: 30000 });
            await row.click();
            await p.locator('.gc-invite').waitFor();
            assert.strictEqual(await p.locator('.gc-composer').count(), 0);
            assert.strictEqual(await p.getByText('kauf jetzt').count(), 0);
            for (const x of ['Ansehen', 'Verlassen', 'Blockieren']) assert.ok(await btn(p, x).isVisible(), x);
            await btn(p, 'Ansehen').click();
            await p.locator('.gc-msg .gc-text', { hasText: 'kauf jetzt' }).waitFor({ timeout: 30000 });
        });

        await t('360/1024 px, beide Themen: Schrift ≥ 12px, Kontrast ≥ 4,5:1, Treffer, kein Quer-Scrollen (Bilder, Sprache, Gruppe)', async () => {
            const problems = [];
            let count = 0;
            for (const [w, h] of [[360, 740], [1024, 700]]) {
                await p.setViewportSize({ width: w, height: h });
                await p.reload();
                await p.locator('.gc-nav').waitFor({ timeout: 90000 });
                await openConv(p, B);
                await p.locator('.gc-att').first().scrollIntoViewIfNeeded();   // Bilder laden erst, wenn sie ins Bild kommen
                await p.locator('.gc-photo').first().waitFor({ timeout: 30000 });
                for (const theme of ['ghostnode', 'warm']) {
                    await p.evaluate(x => document.documentElement.setAttribute('data-site-theme', x), theme);
                    const r = await audit(p, 28);
                    count += r.checked;
                    for (const x of r.problems) problems.push(w + '/' + theme + ': ' + x);
                }
                if (shots) await p.screenshot({ path: path.join(shots, 'media-' + w + '.png') });
            }
            assert.deepStrictEqual(problems, []);
            return count + ' Elemente';
        });

        await t('Keine Fehler in der Konsole, keine Richtlinien-Verstöße', async () => { await noCsp(p); assert.deepStrictEqual(noisy, []); });
    } finally {
        await browser.close();
        srv.close();
    }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
