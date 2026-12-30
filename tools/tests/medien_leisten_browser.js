// SPDX-License-Identifier: AGPL-3.0-only
// Medien-Seitenleisten im Browser (Playwright/Chromium, Farbflächen, Suche nachgestellt, kein Netz): beide Modi bei 1600/1280/1000/700/360 px –
// Besitzerin, normale Person mit Tor, Mitglied und Gast.   node tools/tests/medien_leisten_browser.js [Bilder-Ordner]
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

const COL = ['#2b6f8f', '#8f6f2b', '#4f7f4b', '#6b4f8f', '#8f4b5a', '#2f5f6f', '#70702f', '#44557f', '#7f5a3a', '#3a7f6a', '#5a3a6f', '#6f7f8f'];
const flaeche = i => 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="640" height="640"><rect width="640" height="640" fill="' + COL[i % COL.length] + '"/></svg>');
const posts = prov => COL.map((c, i) => { const u = flaeche(i); return { provider: prov, id: String(100 + i), key: prov + ':' + (100 + i), page: 'https://example.org/' + i, url: u, sample: u, preview: u,
    v_preview: u, v_sample: u, v_url: u, x_preview: u, x_sample: u, x_url: u, ext: 'png', video: false, w: 640, h: 640, rating: 's', score: 3, tags: ['flaeche'], artists: [], sources: [] }; });

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'medien_box_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    const searched = [], reqs = [], delay = {};
    let more = false, gesperrt = false, liste = null; let fehler = [], kaputt = 0;
    const alive = setInterval(() => srv.stdin.write('\n'), 10000);   // der Testserver beendet sich sonst nach 60 s ohne Eingabe

    async function open(role, mode, w, extra) {
        const ctx = await browser.newContext(Object.assign({ viewport: { width: w, height: 900 }, locale: 'de-DE', deviceScaleFactor: 2, hasTouch: w < 500 }, extra || {}));
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/medien.php', async r => {
            if (r.request().method() !== 'POST') return r.fallback();
            const q = new URLSearchParams(r.request().postData() || ''), act = q.get('act');
            reqs.push(Object.fromEntries(q));
            if (gesperrt) return r.fulfill({ status: 423, json: { error: 'Sitzung gesperrt' } });
            if (act === 'search') {
                searched.push(q.get('provider'));
                await new Promise(z => setTimeout(z, delay[q.get('provider')] || 0));
                return r.fulfill({ json: { ok: true, more, hidden: 0, notes: [], posts: posts(q.get('provider')) } }).catch(() => {});
            }
            if (act === 'ablage_verlauf') return r.fulfill({ json: { ok: true, mehr: false, liste: liste || [1, 2, 3].map(i => ({ id: i, quelle: 'Test', name: 'testfarbe_' + i + '.png', status: i === 3 ? 'neu' : 'fertig', grund: '', bytes: 2000, am: 1700000000 })) } });
            if (act === 'ablage_status') {
                if (kaputt) return r.fulfill(kaputt === 403 ? { status: 403, contentType: 'text/plain', body: 'Sitzung abgelaufen' } : { status: kaputt, json: { error: 'Testfehler' } });
                const l = liste || [1, 2, 3].map(i => ({ id: i, name: 'testfarbe_' + i + '.png', status: i === 3 ? 'neu' : 'fertig', bytes: 2000 }));
                return r.fulfill({ json: { ok: true, stand: { offen: l.filter(x => /neu|laedt/.test(x.status)).length, gespeichert: l.filter(x => x.status === 'fertig').length, gesamt: l.length, fehler: fehler.length, liste: fehler.map(x => Object.assign({ ordner: '', am: 1700000000 }, x)), hinweis: '', verbunden: true, live: l.map(x => Object.assign({ ordner: '', am: 1700000000, alter: 0 }, x)) } } });
            }
            return r.fallback();
        });
        if (role !== 'gast') await page.goto(info.base + '/__testlogin' + (role === 'person' ? '?o=1' : ''));
        if (role !== 'gast') await page.goto(info.base + '/medien.php?modus=' + mode);
        await page.goto(info.base + '/medien.php');
        await page.evaluate(() => localStorage.clear());
        await page.goto(info.base + '/medien.php');
        return { ctx, page, errors };
    }

    // Geometrie der drei Spalten
    const geo = page => page.evaluate(() => {
        const r = s => { const e = document.querySelector(s); if (!e) return null; const b = e.getBoundingClientRect(); return { x: b.x, y: b.y, r: b.right, b: b.bottom, w: b.width, h: b.height }; };
        return { left: r('.mdl-left'), main: r('.mdl-main'), right: r('.mdl-right'), scroll: document.documentElement.scrollWidth, client: document.documentElement.clientWidth };
    });
    const overlap = (a, b) => !!a && !!b && a.x < b.r - 1 && b.x < a.r - 1 && a.y < b.b - 1 && b.y < a.b - 1;
    const sizes = page => page.evaluate(() => {
        const els = [...document.querySelectorAll('.mdl-left, .mdl-right')].flatMap(a => [...a.querySelectorAll('*')]).filter(e => e.getClientRects().length && !e.closest('.ba-native'));
        const small = els.filter(e => e.matches('button, a[href], select, label.ns-check') && e.getBoundingClientRect().height < 28).map(e => e.outerHTML.slice(0, 90));
        const font = els.filter(e => [...e.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())).filter(e => parseFloat(getComputedStyle(e).fontSize) < 12).map(e => e.outerHTML.slice(0, 90));
        return { small, font };
    });
    const zurueck = (page, sel) => page.waitForFunction(q => document.activeElement === document.querySelector(q), sel, { timeout: 2000 }).then(() => true, () => false);
    const openLeft = async page => { const b = page.locator('.mdl-left .mdl-toggle'); if (await b.isVisible() && await b.getAttribute('aria-expanded') !== 'true') await b.click(); };
    const openRight = async page => { const b = page.locator('.mdl-right .mdl-toggle'); if (await b.count() && await b.isVisible() && await b.getAttribute('aria-expanded') !== 'true') await b.click(); };

    const CASES = [
        { role: 'besitzerin', mode: 'nsfw', right: true, dl: true }, { role: 'person', mode: 'nsfw', right: true, dl: false },
        { role: 'person', mode: 'sfw', right: true, dl: false }, { role: 'gast', mode: 'sfw', right: false, dl: false },
    ];
    try {
        for (const c of CASES) {
            for (const w of [1600, 1280, 1000, 700, 360]) {
                const name = c.role + ' ' + c.mode + ' ' + w;
                const { ctx, page, errors } = await open(c.role, c.mode, w);
                const sfw = c.mode === 'sfw', sel = sfw ? '#mdProv' : '#provider', res = sfw ? '#mdResults' : '#results';
                const html = await page.content();
                t((await page.locator('.mdl-right').count() === 1) === c.right, name + ': rechte Leiste ' + (c.right ? 'da' : 'nicht im HTML'));
                t(/mdaData|mdaCard|mdwBox|medien-ablage|medien-auswahl/.test(html) === c.dl, name + ': Download-Teile ' + (c.dl ? 'da' : 'nicht im HTML'));
                if (sfw) t(!/redgifs|rule34|gelbooru|iwara|pixiv|storagebox/i.test(await page.locator('.mdl-left').innerHTML()), name + ': keine fremden Quellen in der Leiste');
                let g = await geo(page);
                t(g.scroll <= g.client, name + ': kein Querscrollen (' + g.scroll + '/' + g.client + ')');
                t(!overlap(g.left, g.main) && !overlap(g.right, g.main) && !overlap(g.left, g.right), name + ': keine Überlappung');
                if (w >= 1200) t(g.left.r <= g.main.x && (!c.right || (g.right.x >= g.main.r && Math.abs(g.right.w - 280) < 2)) && Math.abs(g.left.w - 232) < 2 && (c.right || g.client - g.main.r <= 20), name + ': Leiste | Inhalt' + (c.right ? ' | Leiste' : ' bis zum Rand'));
                else if (w > 700) t(g.left.r <= g.main.x && (!c.right || (g.right.b <= g.main.y + 1 && await page.locator('.mdl-right .mdl-toggle').isVisible() && await page.locator('#mdlRight').isHidden())), name + ': rechts als zugeklappter Block über dem Inhalt');
                else t(g.left.b <= g.main.y + 1 && await page.locator('.mdl-left .mdl-toggle').isVisible() && await page.locator('#mdlLeft').isHidden() && (!c.right || await page.locator('#mdlRight').isHidden()), name + ': beide zugeklappt, Knöpfe sichtbar');

                // Quelle links wählen: wechselt die Quelle, öffnet die Suche und sucht
                await openLeft(page);
                const src = page.locator('.mdl-src [data-quelle]').nth(1), id = await src.getAttribute('data-quelle'), before = searched.length;
                await src.click();
                await page.locator(res + ' [data-i]').first().waitFor();
                t(await page.locator(sel).inputValue() === id && await page.locator('[data-pane=search]').isVisible() && searched.slice(before).includes(id), name + ': Quelle „' + id + '“ links → Suche');
                t(await page.locator('.mdl-src [aria-current="true"]').count() === 1 && await page.locator('.mdl-src [data-quelle="' + id + '"]').getAttribute('aria-current') === 'true', name + ': aktive Quelle markiert');
                const feld = await page.evaluate(s => { const e = document.querySelector(s); return !!(e.closest('.md-f') || e.nextElementSibling).getClientRects().length; }, sel);
                t(feld === (w <= 700), name + ': Auswahlfeld nur auf dem Handy sichtbar');
                if (w <= 700) t(await page.locator('#mdlLeft').isHidden(), name + ': linke Leiste nach der Wahl wieder zu');
                t(await page.evaluate(() => [...document.querySelectorAll('[data-pane=search] form button, [data-pane=search] form select')].filter(e => e.getClientRects().length).every(e => e.scrollWidth <= e.clientWidth + 1)), name + ': Knöpfe im Suchformular nicht abgeschnitten');
                // Gleichklang in Gegenrichtung
                const other = await page.locator('.mdl-src [data-quelle]').nth(0).getAttribute('data-quelle');
                await page.evaluate(([s, v]) => { const e = document.querySelector(s); e.value = v; e.dispatchEvent(new Event('change', { bubbles: true })); }, [sel, other]);
                t(await page.locator('.mdl-src [data-quelle="' + other + '"]').getAttribute('aria-current') === 'true', name + ': Auswahlfeld → Leiste');

                await openLeft(page); await openRight(page);
                const s = await sizes(page);
                t(!s.small.length && !s.font.length, name + ': Ziele ≥ 28 px, Text ≥ 12 px ' + s.small.concat(s.font).join(' '));
                g = await geo(page);
                t(g.scroll <= g.client && !overlap(g.right, g.main) && !overlap(g.left, g.main), name + ': aufgeklappt ohne Querscrollen und Überlappung');

                // Großansicht: Leisten bleiben ab 1200 px frei
                await page.evaluate(() => window.scrollTo(0, 0));
                await page.locator(res + ' [data-i]').first().click();
                const lb = sfw ? '#mdLb' : '#lb';
                await page.locator(lb).waitFor();
                if (w > 700) {
                    const free = await page.evaluate(([l, wide]) => [...document.querySelectorAll(wide ? '.mdl-left, .mdl-right' : '.mdl-left')].every(a => { const b = a.getBoundingClientRect(), d = document.querySelector(l).getBoundingClientRect(); return b.right <= d.left || b.left >= d.right; }), [lb, w >= 1200]);
                    t(free, name + ': Großansicht verdeckt die Leisten nicht');
                    t(await page.evaluate(() => [...document.querySelectorAll('.mdl-left, .mdl-right')].every(a => a.inert)), name + ': Leisten währenddessen nicht bedienbar');
                    const img = await page.locator(lb + ' .gp-box img').boundingBox(), side = await page.locator(lb + ' .gp-side').boundingBox();
                    t(img.width >= 240 && !overlap({ x: img.x, y: img.y, r: img.x + img.width, b: img.y + img.height }, { x: side.x, y: side.y, r: side.x + side.width, b: side.y + side.height }), name + ': Bild groß genug, neben bzw. über den Angaben');
                    if (shots && c.role === 'besitzerin' && w >= 1000) await page.screenshot({ path: path.join(shots, 'grossansicht-' + w + '.png') });
                }
                let drin = true;
                for (let i = 0; i < 14; i++) { await page.keyboard.press(i < 10 ? 'Tab' : 'Shift+Tab'); drin = drin && await page.evaluate(l => document.querySelector(l).contains(document.activeElement), lb); }
                t(drin, name + ': Tab bleibt in der Großansicht');
                await page.keyboard.press('Escape');
                t(await page.locator(lb).isHidden() && await page.evaluate(() => [...document.querySelectorAll('.mdl-left, .mdl-right')].every(a => !a.inert)), name + ': Esc schließt, Leisten wieder frei');
                t(await zurueck(page, res + ' [data-i="0"]'), name + ': Fokus wieder auf der Kachel');

                if (!sfw && w >= 1200) {
                    await page.locator('#sideSlide').click();
                    t(await page.locator(lb).isVisible() && /Diashow \(/.test(await page.locator('#lbSide [data-a=slide]').textContent()), name + ': Diashow aus der rechten Leiste');
                    t(await page.evaluate(() => !!document.activeElement.closest('#lb')), name + ': Fokus in der Großansicht');
                    await page.keyboard.press('Escape');
                    t(await zurueck(page, '#sideSlide'), name + ': Fokus wieder auf dem Leisten-Knopf');
                }
                if (c.dl && w >= 1200) {
                    await page.locator('#mdwListe li b').first().waitFor();
                    t(await page.locator('#mdwListe li').count() === 3, name + ': letzte Downloads');
                    await page.locator('#mdwLinks button', { hasText: 'Verlauf' }).click();
                    t(await page.locator('#mdaLog').isVisible(), name + ': Knopf führt zum vollen Verlauf');
                }
                t(errors.length === 0, name + ': keine Skriptfehler ' + errors.join(' | '));
                await ctx.close();
            }
            if (c.mode === 'nsfw') {   // Panik-Taste mit Fokus in jeder Leiste
                const ziele = [['links Schalter', '.mdl-switch button'], ['links Bereich', '#tabs [data-tab]'], ['links Quelle', '.mdl-src [data-quelle]'], ['rechts Häkchen', '#blurToggle'], ['rechts Diashow', '#sideSlide'], ['rechts Merken', '#saveSearch']]
                    .concat(c.dl ? [['rechts Verlauf', '#mdwLinks button'], ['rechts Filter', '.md-ownerfilter button'], ['rechts Auswahl', '#mdwKopf button:not([disabled])']] : []);
                for (const [side, focus] of ziele) {
                    const { ctx, page } = await open(c.role, c.mode, 1600);
                    await page.locator(focus).first().focus();
                    const hat = await page.evaluate(() => !!document.activeElement.closest('.mdl-left, .mdl-right'));
                    await page.keyboard.press('Shift+P');
                    t(hat && await page.waitForURL(/index\.php/, { timeout: 4000 }).then(() => true, () => false), c.role + ': Panik-Taste mit Fokus ' + side);
                    await ctx.close();
                }
            }
        }

        // 5 schnelle Quellen-Klicks bei langsamen Antworten: am Ende gehören Treffer, Auswahl und Markierung zusammen
        for (const mode of ['sfw', 'nsfw']) {
            const { ctx, page, errors } = await open('person', mode, 1600);
            const sfw = mode === 'sfw', sel = sfw ? '#mdProv' : '#provider', res = sfw ? '#mdResults' : '#results';
            const ids = await page.evaluate(() => [...document.querySelectorAll('.mdl-src [data-quelle]')].map(b => b.dataset.quelle));
            delay[ids[0]] = 700; delay[ids[1]] = 300;
            for (const i of [0, 1, 2, 3, 1]) await page.locator('.mdl-src [data-quelle="' + ids[i] + '"]').click();
            await page.waitForTimeout(2000);
            const end = await page.evaluate(([s, r]) => ({ sel: document.querySelector(s).value, liste: (document.querySelector(r)._list || [{}])[0].provider, cur: document.querySelector('.mdl-src [aria-current="true"]').dataset.quelle }), [sel, res]);
            t(end.sel === ids[1] && end.liste === ids[1] && end.cur === ids[1], mode + ': 5 schnelle Klicks → ' + JSON.stringify(end));
            delete delay[ids[0]]; delete delay[ids[1]];
            // Sperre über der offenen Großansicht: Tab erreicht jedes ihrer Felder, Pfeile und Esc wirken nicht dahinter
            await page.locator(res + ' [data-i="0"]').first().click();
            const L = sfw ? '#mdLb' : '#lb';
            await page.locator(L).waitFor();
            await page.evaluate(l => { document.querySelector(l).inert = true; const g = document.createElement('div'); g.className = 'gn-lock'; g.innerHTML = '<input id="lk1"><input id="lk2"><button id="lk3">x</button>'; g.style.cssText = 'position:fixed;inset:0;z-index:99999'; document.body.append(g); document.querySelector('#lk1').focus(); }, L);
            const wo = [], bild = await page.locator(L).innerHTML();
            for (let i = 0; i < 2; i++) { await page.keyboard.press('Tab'); wo.push(await page.evaluate(() => document.activeElement.id)); }
            await page.locator('#lk1').focus(); await page.keyboard.press('ArrowRight'); await page.keyboard.press('Escape');
            t(wo.join() === 'lk2,lk3', mode + ': Sperre über der Großansicht per Tab bedienbar (' + wo.join() + ')');
            t(await page.locator(L).innerHTML() === bild && await page.evaluate(l => !document.querySelector(l).hidden, L), mode + ': Pfeil und Esc wirken nicht hinter der Sperre');
            await page.evaluate(l => { document.querySelector('.gn-lock').remove(); document.querySelector(l).inert = false; }, L);
            await page.keyboard.press('Escape');
            if (sfw) {   // „Mehr laden“ blättert die laufende Suche weiter
                more = true;
                await page.locator('.mdl-src [data-quelle="' + ids[0] + '"]').click();
                await page.locator('#mdMore').waitFor();
                await page.waitForTimeout(600);   // das Nachladen am Seitenende abwarten
                reqs.length = 0;
                await page.evaluate(() => { document.querySelector('#mdQ').value = 'anders'; document.querySelector('#mdMore').click(); });
                await page.waitForTimeout(600);
                t(reqs.length >= 1 && reqs.every(q => q.q === '' && q.provider === ids[0] && +q.page > 1), 'SFW: „Mehr laden“ nutzt die laufende Suche ' + JSON.stringify(reqs.slice(0, 2)));
                more = false;
                t(await page.evaluate(() => !!document.querySelector('main#main.mdl-main') && !document.querySelector('#main .mdl-left, #main .mdl-right')), 'SFW: „Zum Inhalt“ landet in der Mitte, hinter den Leisten');
            } else {   // Bewertung: eine Quelle nur mit „sicher“ verstellt die Wahl nicht dauerhaft
                await page.locator('.mdl-src [data-quelle="e621"]').click();
                await page.selectOption('#rating', 'all');
                await page.locator('.mdl-src [data-quelle="e926"]').click();
                const nur = await page.locator('#rating').inputValue();
                await page.locator('.mdl-src [data-quelle="e621"]').click();
                t(nur === 'safe' && await page.locator('#rating').inputValue() === 'all', 'Bewertung nach e926 wieder wie gewählt');
            }
            t(errors.length === 0, mode + ': keine Skriptfehler ' + errors.join(' | '));
            await ctx.close();
        }

        // Liste der letzten Downloads: HTML im Dateinamen bleibt Text; nach gesperrter Sitzung neu laden, dazwischen nicht fragen
        {
            liste = [{ id: 1, quelle: 'x', name: '<img src=x onerror="window.__x=1"><b>hallo</b>.png', status: '<script>window.__x=2</script>', grund: '', bytes: 1, am: 1 }];
            const { ctx, page } = await open('besitzerin', 'nsfw', 1600);
            await page.locator('#mdwListe li b').first().waitFor();
            t(await page.evaluate(() => !window.__x && !document.querySelector('#mdwListe img, #mdwListe script, #mdwListe b b') && document.querySelector('#mdwListe li b').textContent.startsWith('<img')), 'Dateiname mit HTML nur als Text');
            gesperrt = true; await page.goto(page.url()); await page.locator('#mdwMsg.bad').waitFor();
            const vorher = reqs.filter(q => q.act === 'ablage_status').length;
            await page.waitForTimeout(500);
            t(reqs.filter(q => q.act === 'ablage_status').length === vorher, 'gesperrt: keine weiteren Anfragen von selbst');
            gesperrt = false; liste = [{ id: 2, quelle: 'x', name: 'wieder.png', status: 'fertig', grund: '', bytes: 1, am: 1 }];
            await page.evaluate(() => window.dispatchEvent(new Event('focus')));
            t(await page.locator('#mdwListe li b', { hasText: 'wieder.png' }).waitFor({ timeout: 3000 }).then(() => true, () => false), 'nach dem Entsperren neu geladen');
            t(reqs.filter(q => q.act === 'ablage_status').every(q => q.seite === 'nsfw'), 'Anfragen nennen den Modus der Seite');
            // Live: Balken wächst, zweite Hälfte beim Ablegen, danach „Gespeichert“
            const lauf = (phase, bytes, zeit) => [{ id: 9, name: 'gross.mp4', status: 'laedt', bytes: 0, lauf: phase && { phase, bytes, gesamt: 41943040, zeit } }, { id: 10, name: 'naechste.jpg', status: 'neu', bytes: 0 }, { id: 2, name: 'wieder.png', status: 'fertig', bytes: 1 }];
            const text = s => page.waitForFunction(x => document.querySelector('#mdwListe').textContent.includes(x), s, { timeout: 13000 }).then(() => true, () => false);
            liste = lauf('holen', 10485760, 100);
            await page.reload();
            t(await text('12 %') && await text('10 MB / 40 MB'), 'Live: Prozent und Größe beim Laden');
            await page.evaluate(() => { document.querySelector('#mdwListe li')._merk = 1; });
            liste = lauf('holen', 20971520, 102);
            t(await text('25 %') && await text('5 MB/s') && await text('4 s'), 'Live: Tempo und Restzeit, ohne neu zu laden');
            t(await page.evaluate(() => document.querySelector('#mdwListe li')._merk === 1 && document.querySelector('.mda-prog').getAttribute('aria-valuenow') === '25' && !document.querySelector('.mda-total').hidden), 'Live: Zeile bleibt stehen, Balken auch für Vorlesehilfen');
            if (process.env.SHOT) await page.locator('.mdl-right').screenshot({ path: process.env.SHOT });
            // Fehlerliste bleibt beim Sekundentakt stehen, eigene Meldungen auch
            fehler = [{ id: 77, name: 'kaputt.png', grund: 'HTTP 404' }];
            await page.locator('#mdwListe li.mdw-fehler button').first().focus();
            await page.evaluate(() => { window.__n = 0; new MutationObserver(m => window.__n += m.length).observe(document.querySelector('#mdwListe'), { childList: true, characterData: true, subtree: true }); });
            const vor = reqs.filter(q => q.act === 'ablage_status').length;
            await page.waitForTimeout(2600);
            t(reqs.filter(q => q.act === 'ablage_status').length >= vor + 2 && await page.evaluate(() => document.activeElement.closest('#mdwListe li.mdw-fehler') !== null && window.__n === 0), 'Live: Fokus in der Fehlerliste bleibt, gleicher Stand wird nicht neu gemeldet');
            fehler = [];
            kaputt = 502; t(await text('Keine Verbindung'), 'Live: Verbindungsfehler sichtbar statt stehendem Balken'); kaputt = 0;
            await page.evaluate(() => window.dispatchEvent(new Event('focus')));
            liste = lauf('ablegen', 20971520, 104);
            t(await text('75 %') && await text('In den Speicher'), 'Live: zweite Hälfte beim Ablegen');
            liste = lauf(null);
            t(await page.locator('.mda-prog.offen').waitFor({ timeout: 5000 }).then(() => true, () => false) && await text('Lädt gerade'), 'Live: ohne Zahlen laufender Balken');
            liste = [{ id: 9, name: 'gross.mp4', status: 'fertig', bytes: 41943040 }];
            t(await page.waitForFunction(() => !document.querySelector('.mda-prog') && document.querySelector('.mda-total').hidden && document.querySelectorAll('#mdwListe li').length === 1 && /Gespeichert/.test(document.querySelector('#mdwListe').textContent), null, { timeout: 5000 }).then(() => true, () => false), 'Live: fertig – Balken weg');
            // eigene Meldung: der letzte Stand kommt nach; 403 als reiner Text: Namen weg, Ruhe
            fehler = [{ id: 78, name: 'weg.png', grund: 'HTTP 404' }]; liste = lauf('holen', 1048576, 200);
            await page.reload(); await text('gross.mp4'); await page.locator('#mdwListe li.mdw-fehler').waitFor();
            kaputt = 403;
            t(await page.waitForFunction(() => !document.body.innerText.includes('gross.mp4') && !document.body.innerText.includes('weg.png') && !document.querySelector('#mdwListe li') && document.querySelector('#mdwMsg.bad'), null, { timeout: 5000 }).then(() => true, () => false), 'Live: Zugriff abgelaufen – Namen aus Leiste und Fehlerliste weg');
            const n403 = reqs.filter(q => q.act === 'ablage_status').length; await page.waitForTimeout(11000);
            t(reqs.filter(q => q.act === 'ablage_status').length === n403, 'Live: nach 403 keine weiteren Anfragen');
            kaputt = 0; fehler = []; liste = [{ id: 9, name: 'gross.mp4', status: 'fertig', bytes: 1 }]; await page.reload(); await text('Gespeichert');
            const ruhe = reqs.filter(q => q.act === 'ablage_status').length; await page.waitForTimeout(1500);
            t(reqs.filter(q => q.act === 'ablage_status').length === ruhe, 'Live: nichts offen – keine Anfragen mehr');
            await ctx.close();
            liste = null;
        }

        // Theme „Warm“: offener Bereich nicht in Cyan
        {
            const { ctx, page } = await open('person', 'sfw', 1600);
            await page.evaluate(() => document.documentElement.setAttribute('data-site-theme', 'warm'));
            t(await page.locator('.mdl-left .hs-tabs button.on').evaluate(e => { const s = getComputedStyle(e); return !/56, 213, 230/.test(s.backgroundImage) && /217, 119, 87/.test(s.backgroundImage); }), 'Warm: offener Bereich in den Farben des Themes');
            await ctx.close();
        }

        if (shots) {
            const gitter = await open('person', 'sfw', 1600, { viewport: { width: 1600, height: 1000 } });
            await gitter.page.screenshot({ path: path.join(shots, 'sfw-start-1600.png') });
            await gitter.ctx.close();
            for (const [file, role, mode, w] of [['nsfw-besitzerin-1600', 'besitzerin', 'nsfw', 1600], ['nsfw-besitzerin-390', 'besitzerin', 'nsfw', 390], ['sfw-mitglied-1600', 'person', 'sfw', 1600]]) {
                const { ctx, page } = await open(role, mode, w, { viewport: { width: w, height: w < 500 ? 844 : 1000 } });
                await openLeft(page);
                await page.locator('.mdl-src [data-quelle]').first().click();
                await page.locator((mode === 'sfw' ? '#mdResults' : '#results') + ' [data-i]').first().waitFor();
                await page.waitForTimeout(400);
                await page.screenshot({ path: path.join(shots, file + '.png') });
                if (w < 500) { await openLeft(page); await openRight(page); await page.waitForTimeout(400); await page.screenshot({ path: path.join(shots, file + '-offen.png'), fullPage: true }); }
                await ctx.close();
            }
        }
    } finally {
        await browser.close();
        clearInterval(alive);
        srv.stdin.end();
    }
    console.log(n + ' Prüfungen, ' + fails + ' Fehler');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
