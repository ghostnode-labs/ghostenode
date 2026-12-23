// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity E5-B7 – die Prüf-Auflagen der Oberfläche in einem echten Browser gegen den Schein-Briefkasten (Aufbau wie
// gchat_ui_browser.js). Aufruf: node tools/tests/gchat_ui_rules.js [chromium|firefox|webkit] (GCHAT_SHOTS = Ordner für Bildschirmfotos).
'use strict';
const assert = require('assert');
const path = require('path');
const F = require('./gchat_fake.js');
const U = require('./gchat_ui_fake.js');
const A = F.U('a'), B = F.U('b');

(async () => {
    const srv = await U.start(), name = process.argv[2] || 'chromium', shots = process.env.GCHAT_SHOTS || '';
    const browser = await require('playwright')[name].launch();
    console.log(name + ' ' + browser.version());
    let fails = 0, n = 0;
    const noisy = [];
    const t = async (label, fn) => {
        n++;
        try { await fn(); console.log('ok   ' + label); }
        catch (e) {
            fails++; console.log('FAIL ' + label + ' – ' + String(e.message).split('\n').slice(0, 6).join(' '));
            for (const c of browser.contexts()) for (const pg of c.pages()) if (await pg.locator('.gc-dialog').count()) await pg.keyboard.press('Escape').catch(() => {});
            if (shots) for (const [i, c] of browser.contexts().entries()) for (const pg of c.pages()) await pg.screenshot({ path: path.join(shots, 'fail-' + n + '-' + i + '.png') }).catch(() => {});
        }
    };
    const open = async (uid, o) => {
        const x = o || {};
        const ctx = await browser.newContext({ viewport: { width: 1024, height: 700 }, locale: 'de-DE' });
        await ctx.addCookies([{ name: 'gcu', value: uid, url: srv.url }]);
        const page = await ctx.newPage();
        page.on('pageerror', e => { if (!/access control checks/.test(String(e))) noisy.push(String(e)); });
        page.on('console', m => { if (m.type() === 'error' && !/favicon|Failed to load resource|access control checks/.test(m.text())) noisy.push(m.text()); });
        await page.addInitScript(() => { window.__csp = []; document.addEventListener('securitypolicyviolation', e => window.__csp.push(e.violatedDirective)); });
        if (x.init) await ctx.addInitScript(x.init);
        if (x.route) await ctx.route(x.route[0], x.route[1]);
        await page.goto(srv.url + 'gchat.php');
        return { page, ctx };
    };
    const btn = (p, text) => p.getByRole('button', { name: text, exact: true });
    const nav = (p, text) => p.locator('.gc-nav-item', { hasText: text });
    const dialog = p => p.locator('.gc-dialog');
    const inApp = p => p.locator('.gc-nav').waitFor({ timeout: 90000 });
    const setup = async (p, backup) => {
        if (!backup) await p.getByLabel('Sicherung anlegen').uncheck();
        await btn(p, 'Chat einrichten').click();
        let code = '';
        if (backup) { await dialog(p).waitFor(); code = await p.locator('.gc-code').textContent(); await dialog(p).locator('input').fill(code.slice(-4)); await btn(p, 'Weiter').click(); }
        await inApp(p);
        return code;
    };
    const openConv = async (p, id) => { await nav(p, 'Chats').click(); await p.locator('.gc-row[data-id="' + id + '"]').click(); await p.locator('.gc-conv-head').waitFor(); };
    const see = (p, text) => p.locator('.gc-msg .gc-text', { hasText: text }).first().waitFor({ timeout: 40000 });
    const say = async (p, text) => { await p.locator('.gc-composer textarea').fill(text); await p.locator('.gc-composer textarea').press('Enter'); await see(p, text); };
    /** wartet, bis der Name verschlüsselt im Browser liegt (er wird erst kurz nach dem Anzeigen gespeichert) */
    const savedName = async (p, me, who, want) => {
        for (const end = Date.now() + 40000; Date.now() < end; await p.waitForTimeout(100)) {
            const have = await p.evaluate(async ([uid, id]) => {
                const store = await GChatStore.open({ uid, confirmedAt: Date.now() });
                const prefs = await store.module.get('uiprefs').catch(() => null);
                store.close();
                return ((prefs && prefs.seen) || {})[id] || '';
            }, [me, who]);
            if (have === want) return;
        }
        throw new Error('Name nicht gespeichert: ' + want);
    };
    const safety = async p => { await p.locator('.gc-conv-head .gc-iconbtn[data-state]').click(); await dialog(p).locator('.gc-safety span').first().waitFor({ timeout: 30000 }); };
    /** Stand im Speicher des Browsers so setzen, wie ihn der Ablauf hinterlassen würde */
    const poke = (p, me, fn, arg) => p.evaluate(async ([uid, src, a]) => {
        const store = await GChatStore.open({ uid, confirmedAt: Date.now() });
        const body = { info: async (tx, x) => { const i = (await tx.get('info', x.who)) || { changed: false, why: '', warn: {}, ses2: {}, created: {}, listed: [] }; i.changed = x.changed; i.why = x.why || ''; tx.put('info', x.who, i); },
            msg: async (tx, x) => { tx.message(x.who, x.m); },
            // „failed“ = bleibt liegen: so zeigt der Ablauf einen Eintrag, der nicht hinausgeht
            out: async (tx, x) => { for (const o of x.entries) await tx.outbox({ to: x.who, device: 'ffffffffffffffff', body: '{}', payload: o, failed: 'x' }); } }[src];
        await store.tx(tx => body(tx, a));
        store.close();
    }, [me, fn, arg]);

    let a, p, bob;
    try {
        bob = await F.client(srv.box, B);
        a = await open(A); p = a.page;
        const code = await setup(p, true);
        await bob.chat.send(A, { text: 'hallo von bob' });
        await openConv(p, B);
        await see(p, 'hallo von bob');

        await t('1: „bestätigt“ nur ohne Neuerung und mit lauter angenommenen Geräten (auch bei „cert“ und „rev“)', async () => {
            await safety(p);
            assert.ok(await dialog(p).getByText('Diese Nummer ist neu und noch nicht verglichen.').isVisible());
            await btn(p, 'Stimmt überein').click();
            await safety(p);
            assert.ok(await dialog(p).getByText('Du hast diese Nummer bestätigt.').isVisible());
            await p.keyboard.press('Escape');
            await p.locator('.gc-conv-head [data-state="nummer-ok"]').waitFor();
            for (const why of ['cert', 'rev', '']) {
                await poke(p, A, 'info', { who: B, changed: true, why });
                await p.locator('.gc-conv-head [data-state="nummer-neu"]').waitFor({ timeout: 30000 });
                await safety(p);
                assert.strictEqual(await dialog(p).getByText('Du hast diese Nummer bestätigt.').count(), 0, why);
                assert.strictEqual(await btn(p, 'Häkchen entfernen').count(), 0, why);
                assert.ok(await btn(p, 'Stimmt überein').isVisible(), why);
                if (shots && why === 'rev') await p.screenshot({ path: path.join(shots, '7-nummer-neu-1024.png') });
                await p.keyboard.press('Escape');
                await poke(p, A, 'info', { who: B, changed: false });
                await p.locator('.gc-conv-head [data-state="nummer-ok"]').waitFor({ timeout: 30000 });
            }
            const bob2 = await F.client(srv.box, B);
            await bob2.chat.send(A, { text: 'vom zweiten' });
            await p.locator('.gc-banner', { hasText: 'neues Gerät' }).getByRole('button', { name: 'Ablehnen' }).click({ timeout: 40000 });
            await p.locator('.gc-banner', { hasText: 'abgelehnt' }).waitFor();
            await safety(p);
            assert.ok(await dialog(p).getByText('– abgelehnt').isVisible());
            assert.strictEqual(await btn(p, 'Häkchen entfernen').count(), 0, 'ein abgelehntes Gerät');
            assert.strictEqual(await dialog(p).getByText('Du hast diese Nummer bestätigt.').count(), 0);
            assert.ok(await dialog(p).getByText('Du hast ein Gerät dieser Person abgelehnt. Erst wenn sie es entfernt, lässt sich die Nummer bestätigen.').isVisible());
            assert.strictEqual(await btn(p, 'Stimmt überein').count(), 0, 'abgelehnt und noch gelistet: nichts zu bestätigen');
            await p.keyboard.press('Escape');
            // erst wenn die Person es entfernt, lässt sich die Nummer bestätigen
            const bobRemoves = async dev => assert.strictEqual((await bob.chat.removeDevice(dev)).gone, true);
            await bobRemoves((await bob2.chat.status()).device);
            // bestätigt ist die Nummer danach entweder schon (nur das abgelehnte Gerät fehlt jetzt) oder nach neuem Vergleich
            const compare = async () => {
                for (const end = Date.now() + 40000; ; await p.waitForTimeout(1000)) {
                    await safety(p);
                    const stale = await dialog(p).getByText('– abgelehnt').count();
                    if (!stale && await btn(p, 'Stimmt überein').count()) { await btn(p, 'Stimmt überein').click(); break; }
                    const done = !stale && await btn(p, 'Häkchen entfernen').count();
                    await p.keyboard.press('Escape');
                    if (done) break;
                    assert.ok(Date.now() < end, 'Nummer lässt sich nicht bestätigen');
                }
                await p.locator('.gc-conv-head [data-state="nummer-ok"]').waitFor({ timeout: 30000 });
            };
            await compare();
            // Widerruf eines angenommenen Geräts: Hinweis, nach neuem Vergleich wieder grün
            const bob3 = await F.client(srv.box, B);
            await bob3.chat.send(A, { text: 'vom dritten' });
            await p.locator('.gc-banner', { hasText: 'neues Gerät' }).getByRole('button', { name: 'Annehmen' }).click({ timeout: 40000 });
            await btn(p, 'Ohne Vergleich annehmen').click();
            await see(p, 'vom dritten');
            await compare();
            await bobRemoves((await bob3.chat.status()).device);
            await p.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' }).waitFor({ timeout: 40000 });
            await p.locator('.gc-conv-head [data-state="nummer-neu"]').waitFor({ timeout: 30000 });
            await compare();
            bob3.close();
            // ohne Merker (wie nach dem Einspielen einer Sicherung): neutral, neuer Vergleich macht wieder grün
            await p.evaluate(async ([uid, who]) => { const store = await GChatStore.open({ uid, confirmedAt: Date.now() }); await store.module.del('verified:' + who); store.close(); }, [A, B]);
            await p.locator('.gc-conv-head [data-state="nummer"]').waitFor({ timeout: 40000 });
            await safety(p);
            await dialog(p).getByText('Hier ist diese Nummer noch nicht bestätigt.').waitFor();
            await btn(p, 'Stimmt überein').click();
            await p.locator('.gc-conv-head [data-state="nummer-ok"]').waitFor({ timeout: 30000 });
            bob2.close();
        });

        await t('4: ein Hinweis verschiebt den Verlauf nicht', async () => {
            for (let i = 0; i < 14; i++) await bob.chat.send(A, { text: 'Zeile ' + i });
            await see(p, 'Zeile 13');
            await poke(p, A, 'info', { who: B, changed: false });
            await p.waitForTimeout(6000);
            await p.locator('.gc-msgs').evaluate(el => { el.scrollTop = 120; });
            const top = () => p.locator('.gc-msg', { hasText: 'Zeile 6' }).evaluate(el => Math.round(el.getBoundingClientRect().top));
            const before = await top();
            await poke(p, A, 'info', { who: B, changed: true, why: 'rev' });
            await p.locator('.gc-banner', { hasText: 'Ein Gerät wurde entfernt' }).waitFor({ timeout: 30000 });
            await p.waitForTimeout(300);
            assert.ok(Math.abs((await top()) - before) <= 2, 'Nachricht bleibt an ihrer Stelle: ' + before + ' → ' + (await top()));
            await poke(p, A, 'info', { who: B, changed: false });
        });

        await t('8: Link nennt die Domain groß, warnt bei Benutzerangaben und xn--, Fokus auf der Überschrift', async () => {
            await bob.chat.send(A, { text: 'schau https://www.bank.example@xn--bse-sna.example/' + 'a'.repeat(900) });
            await p.locator('.gc-msg .gc-link').last().click({ timeout: 40000 });
            assert.strictEqual(await dialog(p).locator('.gc-domain strong').textContent(), 'xn--bse-sna.example');
            assert.ok(await dialog(p).getByText('Benutzerangaben').isVisible());
            assert.ok(await dialog(p).getByText('Sonderzeichen (xn--)').isVisible());
            assert.strictEqual(await p.evaluate(() => document.activeElement.tagName), 'H2');
            assert.ok(await dialog(p).locator('.gc-url').evaluate(el => el.clientHeight < 130 && el.scrollHeight > el.clientHeight));
            if (shots) await p.screenshot({ path: path.join(shots, '8-link-1024.png') });
            await p.keyboard.press('Escape');
        });

        await t('9: nur Reaktion, Bearbeiten, Löschen gelten als hängende Änderung; „gelesen“ still; Widerrufs-Meldung ohne „Verwerfen“', async () => {
            const old = Date.now() - 3600000;
            await poke(p, A, 'out', { who: B, entries: [{ t: 'read', id: 'r1', at: old, conv: B }] });
            await p.waitForTimeout(6500);
            assert.strictEqual(await p.getByText('Eine Änderung').count(), 0);
            await poke(p, A, 'out', { who: B, entries: [{ t: 'devrev', ik: [], id: 'd1', at: old, conv: B }] });
            const line = p.locator('.gc-sys', { hasText: 'Meldung über ein entferntes Gerät' });
            await line.waitFor({ timeout: 30000 });
            assert.strictEqual(await line.getByRole('button').count(), 0);
            assert.strictEqual(await p.getByText('Eine Änderung').count(), 0);
            await poke(p, A, 'out', { who: B, entries: [{ t: 'react', id: 'x1', at: old, conv: B }] });
            await p.locator('.gc-sys', { hasText: 'Eine Änderung' }).getByRole('button', { name: 'Verwerfen' }).waitFor({ timeout: 30000 });
        });

        await t('11: Zitat kommt aus dem eigenen Verlauf, Fremdes ist „nicht prüfbar“', async () => {
            const mine = await p.locator('.gc-msg.them', { hasText: 'hallo von bob' }).getAttribute('data-id');
            await bob.chat.send(A, { text: 'echtes Zitat', reply: { id: mine, text: 'ERFUNDEN', me: true } });
            await bob.chat.send(A, { text: 'falsches Zitat', reply: { id: 'gibtesnicht', text: 'NIE GESAGT', me: true } });
            await see(p, 'falsches Zitat');
            assert.strictEqual(await p.locator('.gc-msg', { hasText: 'echtes Zitat' }).locator('.gc-quote bdi').last().textContent(), 'hallo von bob');
            assert.strictEqual(await p.locator('.gc-msg', { hasText: 'falsches Zitat' }).locator('.gc-quote').textContent(), 'Zitat (nicht prüfbar)');
            assert.ok(!(await p.content()).includes('NIE GESAGT') && !(await p.locator('.gc-msgs').textContent()).includes('ERFUNDEN'));
        });

        await t('13: Gesendetes kommt nach einem Wechsel nicht als Entwurf zurück', async () => {
            const carl = await F.client(srv.box, F.U('e'));
            await carl.chat.send(A, { text: 'von carl' });
            await p.locator('.gc-row[data-id="' + F.U('e') + '"]').waitFor({ timeout: 40000 });
            await openConv(p, B);
            await p.locator('.gc-composer textarea').fill('schnell weg');
            await p.locator('.gc-composer textarea').press('Enter');
            await p.locator('.gc-row[data-id="' + F.U('e') + '"]').click();
            await p.waitForTimeout(1500);
            await openConv(p, B);
            await see(p, 'schnell weg');
            await p.waitForTimeout(500);
            assert.strictEqual(await p.locator('.gc-composer textarea').inputValue(), '');
        });

        await t('17: Wörter sind keine alte Kennung (nur aus dem Profil-Link)', async () => {
            await btn(p, 'Neue Unterhaltung').click();
            await dialog(p).locator('input').first().fill('helloworld');
            await btn(p, 'Öffnen').click();
            await dialog(p).getByText('keine gültige VRChat-ID').waitFor();
            await p.keyboard.press('Escape');
        });

        await t('6: Name „laut VRChat“ mit Kurzkennung, eigener Name geht vor, Änderung wird gemeldet, ganze Kennung abrufbar', async () => {
            srv.many = true;
            srv.names[B] = 'Bobby\u202E Bär';
            await p.reload(); await inApp(p);
            const row = p.locator('.gc-row[data-id="' + B + '"]');
            await row.locator('.gc-row-name', { hasText: 'Bobby Bär' }).waitFor({ timeout: 40000 });
            await savedName(p, A, B, 'Bobby Bär');
            assert.strictEqual(await row.locator('.gc-row-origin').textContent(), 'laut VRChat · bbbbbbbb');
            await openConv(p, B);
            assert.strictEqual(await p.locator('.gc-idbtn').textContent(), 'laut VRChat · bbbbbbbb');
            await p.locator('.gc-idbtn').click();
            await dialog(p).getByText(B).waitFor();
            await p.keyboard.press('Escape');
            srv.names[B] = 'Jemand Anderes';
            const nobody = F.U('9');
            srv.extraNames = { [nobody]: 'Untergeschoben' };   // ungefragt mitgeschickt
            await p.reload(); await inApp(p);
            await openConv(p, B);
            const note = p.locator('.gc-banner', { hasText: 'Diese Person hieß bisher „Bobby Bär“.' });
            await note.waitFor({ timeout: 40000 });
            await p.locator('.gc-conv-title h2', { hasText: 'Jemand Anderes' }).waitFor({ timeout: 30000 });
            if (shots) await p.screenshot({ path: path.join(shots, '9-name-1024.png') });
            await savedName(p, A, B, 'Jemand Anderes');
            assert.strictEqual(await p.evaluate(async ([uid, id]) => {
                const store = await GChatStore.open({ uid, confirmedAt: Date.now() });
                const prefs = await store.module.get('uiprefs');
                store.close();
                return Object.keys(prefs.seen || {}).includes(id);
            }, [A, nobody]), false, 'Namen nur zu Kennungen, nach denen gefragt wurde');
            srv.extraNames = {};
            await note.getByRole('button', { name: 'Verstanden' }).click();
            await note.waitFor({ state: 'detached' });
            await p.getByRole('button', { name: 'Name ändern' }).click();
            await dialog(p).locator('input').fill('Mein Bob');
            await btn(p, 'Speichern').click();
            await p.locator('.gc-conv-title h2', { hasText: 'Mein Bob' }).waitFor();
            assert.strictEqual(await p.locator('.gc-idbtn').textContent(), 'bbbbbbbb');
            assert.ok(!/verifiziert/i.test(await p.locator('#gchat').innerText()));
        });

        await t('7: Blockieren in der Unterhaltung, Liste mit Aufheben in den Einstellungen', async () => {
            await p.getByRole('button', { name: 'Person blockieren' }).click();
            await dialog(p).getByRole('button', { name: 'Blockieren' }).click();
            await p.locator('.gc-blocked').waitFor();
            assert.strictEqual(await p.locator('.gc-composer textarea').count(), 0);
            assert.ok(srv.blocks[A].has(B));
            // blockiert: je Nachricht nur „Kopieren“, keine Reaktion (nichts, was einen Fehler ergäbe)
            await p.locator('.gc-msg.them', { hasText: 'hallo von bob' }).first().getByRole('button', { name: 'Aktionen zu dieser Nachricht' }).click();
            await dialog(p).locator('.gc-menu').waitFor();
            assert.deepStrictEqual(await dialog(p).locator('.gc-menu button').allTextContents(), ['Kopieren']);
            assert.strictEqual(await dialog(p).locator('.gc-emoji').count(), 0);
            await p.keyboard.press('Escape');
            await p.locator('.gc-msg.me', { hasText: 'danach' }).count();
            await p.locator('.gc-msg.me').last().getByRole('button', { name: 'Aktionen zu dieser Nachricht' }).click();
            assert.deepStrictEqual(await dialog(p).locator('.gc-menu button').allTextContents(), ['Kopieren']);
            await p.keyboard.press('Escape');
            await nav(p, 'Einstellungen').click();
            const item = p.locator('.gc-card', { hasText: 'Blockierte Personen' }).locator('li');
            await item.getByRole('button', { name: 'Blockierung aufheben' }).click();
            await p.getByText('Du hast niemanden blockiert.').waitFor();
            assert.strictEqual(srv.blocks[A].size, 0);
            await openConv(p, B);
            await p.locator('.gc-composer textarea').waitFor();
        });

        await t('Melden: Auswahl (höchstens 20), Vorschau zeigt genau das Gesendete, erst dann raus; auch blockiert; danach Blockieren anbieten', async () => {
            await openConv(p, B);
            for (let i = 0; i < 5; i++) await bob.chat.send(A, { text: 'mehr ' + i });
            await see(p, 'mehr 4');
            const report = () => p.getByRole('button', { name: 'Nachrichten melden', exact: true }).click();
            const next = () => btn(p, 'Weiter zur Vorschau').click();
            await report();
            await dialog(p).locator('.gc-pick').waitFor();
            const boxes = dialog(p).locator('.gc-pick input');
            const total = await boxes.count();
            assert.ok(total > 20, 'genug Nachrichten: ' + total);
            assert.strictEqual(await dialog(p).locator('.gc-pick input:checked').count(), 0, 'nichts vorausgewählt');
            await next();
            await dialog(p).getByText('Wähle mindestens eine Nachricht der anderen Person aus.').waitFor();
            for (let i = 0; i < 21; i++) await boxes.nth(i).click();
            assert.strictEqual(await dialog(p).locator('.gc-pick input:checked').count(), 20);
            await dialog(p).getByText('Höchstens 20 Nachrichten je Meldung.').waitFor();
            for (let i = 0; i < 20; i++) await boxes.nth(i).click();
            await dialog(p).locator('.gc-pick label', { hasText: 'hallo von bob' }).first().click();
            await dialog(p).locator('.gc-pick label', { hasText: 'Zeile 3' }).first().click();
            await next();
            await dialog(p).getByText('Bitte einen Grund wählen.').waitFor();
            await dialog(p).locator('select').selectOption('minor');
            await dialog(p).locator('textarea').fill('Bitte <b>ansehen</b>');
            if (shots) await p.screenshot({ path: path.join(shots, 'melden-auswahl-1024.png') });
            await next();
            await dialog(p).getByText('Diese Nachrichten gehen unverschlüsselt ans Team.').waitFor();
            assert.ok(await dialog(p).getByText('Speichere, verschicke und leite keine Bilder').isVisible());
            assert.deepStrictEqual(await dialog(p).locator('.gc-pick .gc-text').allTextContents(), ['hallo von bob', 'Zeile 3']);
            assert.strictEqual(srv.reports.length, 0, 'vor dem Senden geht nichts raus');
            if (shots) await p.screenshot({ path: path.join(shots, 'melden-vorschau-1024.png') });
            await btn(p, 'Zurück').click();
            await dialog(p).locator('select').waitFor();
            assert.strictEqual(await dialog(p).locator('.gc-pick input:checked').count(), 2, 'die Auswahl bleibt');
            await next();
            await btn(p, 'An das Team senden').click();
            await dialog(p).getByRole('heading', { name: 'Gemeldet' }).waitFor();
            assert.strictEqual(srv.reports.length, 1);
            const sent = srv.reports[0].body;
            assert.deepStrictEqual(Object.keys(sent).sort(), ['msgs', 'note', 'reason', 'uid'], 'keine Schlüssel, kein Verlauf');
            assert.deepStrictEqual([sent.uid, sent.reason, sent.note, sent.msgs.map(m => m.from + ':' + m.text)], [B, 'minor', 'Bitte <b>ansehen</b>', ['them:hallo von bob', 'them:Zeile 3']]);
            assert.deepStrictEqual(sent.msgs.map(m => Object.keys(m).sort().join()), ['at,from,text', 'at,from,text']);
            await dialog(p).getByRole('button', { name: 'Person blockieren' }).click();
            await dialog(p).getByRole('button', { name: 'Blockieren', exact: true }).click();
            await p.locator('.gc-blocked').waitFor();
            await report();
            await dialog(p).locator('.gc-pick label', { hasText: 'hallo von bob' }).first().click();
            await dialog(p).locator('select').selectOption('other');
            await next();
            await btn(p, 'An das Team senden').click();
            await dialog(p).getByRole('heading', { name: 'Gemeldet' }).waitFor();
            assert.strictEqual(await dialog(p).getByRole('button', { name: 'Person blockieren' }).count(), 0);
            await btn(p, 'Schließen').click();
            assert.strictEqual(srv.reports.length, 2);
            await p.locator('.gc-blocked button').click();
            await p.locator('.gc-composer textarea').waitFor();
        });

        await t('10: Grün nur, wenn die Webseite den Stand bestätigt', async () => {
            await nav(p, 'Sicherung').click();
            await p.locator('.gc-ok', { hasText: 'Die Sicherung ist aktuell.' }).waitFor({ timeout: 60000 });
            srv.deny = (uid, act) => (uid === A && /^backup_(put|list)/.test(act) ? F.err(500, 'kaputt', 'Die Webseite ist gerade nicht erreichbar.') : null);
            await bob.chat.send(A, { text: 'ändert nichts' });
            await nav(p, 'Einstellungen').click();
            await p.getByLabel('Lesebestätigungen senden').click();
            await nav(p, 'Sicherung').click();
            await p.getByRole('heading', { name: 'Zustand' }).waitFor({ timeout: 60000 });
            assert.strictEqual(await p.locator('.gc-ok', { hasText: 'Die Sicherung ist aktuell.' }).count(), 0);
            await p.locator('.gc-card', { hasText: 'Zustand' }).locator('.gc-warn').waitFor();
            srv.deny = null;
        });

        await t('3 + 4: neues eigenes Gerät fällt auf (Zähler, Hinweis in „Chats“), Rückfrage, „Das bin ich nicht“ bietet Entfernen und Abmelden an', async () => {
            const other = await F.client(srv.box, A);
            await openConv(p, B);
            await say(p, 'danach');
            const warn = p.locator('.gc-ownwarn');
            await warn.waitFor({ timeout: 40000 });
            assert.strictEqual((await nav(p, 'Geräte').locator('.gc-badge-warn').textContent()).trim(), '1 neue Geräte');
            if (shots) await p.screenshot({ path: path.join(shots, '10-neues-geraet-1024.png') });
            await p.reload(); await inApp(p);
            await warn.waitFor({ timeout: 40000 });
            await warn.getByRole('button', { name: 'Geräte ansehen' }).click();
            await btn(p, 'Das bin ich').click();
            await dialog(p).getByText('angemeldet').waitFor();
            assert.strictEqual(await p.evaluate(() => document.activeElement.textContent), 'Nummer vergleichen');
            await btn(p, 'Abbrechen').click();
            await btn(p, 'Das bin ich').click();
            await btn(p, 'Nummer vergleichen').click();
            await dialog(p).getByText('Nimm das andere Gerät in die Hand und öffne dort die Geräteliste').waitFor();
            await dialog(p).getByText('Findest du dort keine Nummer, aktualisiere die App. Bist du unsicher, nimm es nicht an.').waitFor();
            await btn(p, 'Abbrechen').click();
            await btn(p, 'Das bin ich nicht').click();
            await dialog(p).getByRole('link', { name: 'Überall abmelden' }).waitFor();
            assert.match(await dialog(p).getByRole('link', { name: 'Überall abmelden' }).getAttribute('href'), /me\.php\?tab=privacy$/);
            await btn(p, 'Gerät entfernen').click();
            await dialog(p).getByRole('button', { name: 'Entfernen', exact: true }).click();
            await p.waitForFunction(() => document.querySelectorAll('.gc-device').length === 1);
            await nav(p, 'Chats').click();
            assert.ok(await warn.isHidden());
            other.close();
        });

        await t('Verglichen, dann ein neues eigenes Gerät: nicht mehr „bestätigt“', async () => {
            const E = F.U('f'), c = await open(E), q = c.page;
            await setup(q, false);
            await bob.chat.send(E, { text: 'vergleichen' });
            await openConv(q, B);
            await see(q, 'vergleichen');
            await safety(q);
            await btn(q, 'Stimmt überein').click();
            await q.locator('.gc-conv-head [data-state="nummer-ok"]').waitFor({ timeout: 30000 });
            const mine = await F.client(srv.box, E);
            await openConv(q, B);   // beim Öffnen wird nachgesehen
            await q.locator('.gc-conv-head [data-state="nummer"]').waitFor({ timeout: 40000 });
            await q.locator('.gc-conv-head .gc-iconbtn[data-state]').click();
            await dialog(q).waitFor();
            assert.strictEqual(await dialog(q).getByText('Du hast diese Nummer bestätigt.').count(), 0);
            assert.strictEqual(await btn(q, 'Häkchen entfernen').count(), 0);
            mine.close();
            await c.ctx.close();
        });

        await t('16: im eingerichteten Browser lassen sich weitere Sicherungen nur löschen', async () => {
            srv.backups[A]['0011223344556677'] = { ver: 1, data: 'AAAA', created: 1700000000, updated: 1700000000 };
            await nav(p, 'Sicherung').click();
            const card = p.locator('.gc-card', { hasText: 'Weitere Sicherungen' });
            await card.waitFor({ timeout: 60000 });
            assert.deepStrictEqual(await card.getByRole('button').allTextContents(), ['Sicherung löschen']);
            assert.strictEqual(await card.locator('input').count(), 0);
        });

        await t('17: „Speicher voll“ heißt auch so; die Anleitung für eine nachträgliche Sicherung stimmt (Verlauf bleibt)', async () => {
            const c = await open(F.U('c')), q = c.page;
            await setup(q, false);
            await bob.chat.send(F.U('c'), { text: 'bleibt erhalten' });
            await openConv(q, B);
            await see(q, 'bleibt erhalten');
            await q.evaluate(() => { const real = IDBObjectStore.prototype.put; window.__put = real; IDBObjectStore.prototype.put = function () { throw new DOMException('voll', 'QuotaExceededError'); }; });
            await bob.chat.send(F.U('c'), { text: 'passt nicht mehr' });
            await q.locator('.gc-offline', { hasText: 'Der Speicher des Browsers ist voll.' }).waitFor({ timeout: 40000 });
            assert.strictEqual(await q.getByText('Keine Verbindung').count(), 0);
            await q.evaluate(() => { IDBObjectStore.prototype.put = window.__put; });
            await nav(q, 'Sicherung').click();
            await q.getByText('„Neu einrichten“ wählen und den Code aufschreiben.').waitFor();
            await nav(q, 'Geräte').click();
            await btn(q, 'Diesen Browser entfernen').click();
            await dialog(q).getByRole('button', { name: 'Entfernen', exact: true }).click();
            await btn(q, 'Neu einrichten').waitFor({ timeout: 40000 });
            assert.ok(await q.getByLabel('Sicherung anlegen').isChecked());
            await btn(q, 'Neu einrichten').click();
            await dialog(q).waitFor();
            const k = await q.locator('.gc-code').textContent();
            await dialog(q).locator('input').fill(k.slice(-4));
            await btn(q, 'Weiter').click();
            await inApp(q);
            await openConv(q, B);
            await see(q, 'bleibt erhalten');
            await c.ctx.close();
        });

        await t('15: halb getippter Kopplungs-Code bleibt; Verlassen beendet die Kopplung auch nach „Das bin ich“', async () => {
            const stub = () => {
                window.__log = [];
                window.GChatPair = { normalizeCode: x => String(x).toUpperCase().replace(/[\s-]/g, '').length === 20 ? String(x).toUpperCase().replace(/[\s-]/g, '') : '',
                    takeCode: loc => (/^#k=(.+)$/.exec(loc.hash) || [])[1] || '',
                    create: o => { let end; return { run: () => { window.__log.push('run'); o.onState({ step: 'connect' }); return new Promise(r => { end = r; }); }, cancel: () => { window.__log.push('cancel'); end({ step: 'cancelled' }); return true; }, state: () => ({}) }; } };
            };
            const d = await open(F.U('d'), { route: ['**/assets/js/gchat-pair.js*', r => r.fulfill({ contentType: 'text/javascript', body: '(' + stub + ')();' })] }), q = d.page;
            await setup(q, false);
            const second = await F.client(srv.box, F.U('d'));
            await nav(q, 'Geräte').click();
            await q.getByLabel('Code aus der App').fill('ABCD-EF');
            await btn(q, 'Das bin ich').click();
            await btn(q, 'Ohne Vergleich annehmen').click();
            await q.locator('.gc-device .gc-ok').waitFor({ timeout: 30000 });
            assert.strictEqual(await q.getByLabel('Code aus der App').inputValue(), 'ABCD-EF');
            await q.getByLabel('Code aus der App').fill('ABCDEFGHJKMNPQRSTVWX');
            await btn(q, 'Koppeln').click();
            const third = await F.client(srv.box, F.U('d'));
            await q.locator('.gc-nav-item', { hasText: 'Geräte' }).click();
            await q.getByLabel('Code aus der App').waitFor();
            await btn(q, 'Koppeln').count();
            await q.getByLabel('Code aus der App').fill('ABCDEFGHJKMNPQRSTVWX');
            await btn(q, 'Koppeln').click();
            await btn(q, 'Das bin ich').click({ timeout: 40000 }).then(() => btn(q, 'Ohne Vergleich annehmen').click()).catch(() => {});
            await q.waitForTimeout(800);
            assert.strictEqual((await q.evaluate(() => window.__log)).pop(), 'run', 'die laufende Kopplung übersteht „Das bin ich“');
            await nav(q, 'Chats').click();
            assert.strictEqual((await q.evaluate(() => window.__log)).pop(), 'cancel', 'Verlassen beendet sie');
            // Code aus der Adresse: bleibt auch beim erneuten Zeichnen der Ansicht stehen
            await q.goto('about:blank');
            await q.goto(srv.url + 'gchat.php#k=WWWWWXXXXXYYYYYZZZZZ'); await inApp(q);
            await nav(q, 'Geräte').click();
            await q.getByLabel('Code aus der App').waitFor();
            assert.strictEqual(await q.getByLabel('Code aus der App').inputValue(), 'WWWWWXXXXXYYYYYZZZZZ');
            await nav(q, 'Chats').click();
            await nav(q, 'Geräte').click();
            await q.getByLabel('Code aus der App').waitFor();
            assert.strictEqual(await q.getByLabel('Code aus der App').inputValue(), 'WWWWWXXXXXYYYYYZZZZZ');
            second.close(); third.close();
            await d.ctx.close();
        });

        await t('5: fehlgeschlagenes Abmelden wird gesagt („Erneut versuchen“), Erfolg nennt die Webseite; 14: Titel und Ansage sind leer', async () => {
            await nav(p, 'Einstellungen').click();
            srv.deny = (uid, act) => (act === 'logout' ? F.err(500, 'kaputt') : null);
            await btn(p, 'Abmelden').click();
            await dialog(p).getByRole('button', { name: 'Abmelden' }).click();
            await p.getByRole('heading', { name: 'Abmelden hat nicht geklappt' }).waitFor();
            assert.strictEqual(await p.getByRole('heading', { name: 'Abgemeldet' }).count(), 0);
            srv.deny = null;
            await btn(p, 'Erneut versuchen').click();
            await p.getByRole('heading', { name: 'Abgemeldet' }).waitFor();
            await p.getByText('Auf der Webseite bist du noch angemeldet.').waitFor();
            await p.waitForTimeout(200);
            assert.strictEqual(await p.title(), 'Chat – GhostNode');
            assert.strictEqual(await p.locator('.gc-sr[role=status]').textContent(), '');
            assert.deepStrictEqual(await p.evaluate(() => window.__csp), []);
        });
        void code;
    } finally {
        await browser.close();
        srv.close();
    }
    if (noisy.length) { fails++; console.log('FAIL Konsole: ' + Array.from(new Set(noisy)).slice(0, 5).join(' | ')); }
    console.log((n - fails) + '/' + n + ' bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.log('FAIL ' + e.stack); process.exit(1); });
