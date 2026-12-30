// SPDX-License-Identifier: AGPL-3.0-only
// 🔗 GhostLinks Scanner im Browser (Playwright/Chromium): echte Dekodierung (zxing im Worker, BarcodeDetector aus) von Bilddateien,
// Einfügen, Ziehen, künstlicher Kamera (Videodatei aus den Testbildern, ffmpeg), Handeingabe; Fehlermeldungen der Kamera; Stopp beim
// Verlassen; Artikel nachschlagen (Anbieter als Attrappe, _gl_art_fake.php); Verlauf; Layout 1600/390.
//   node tools/tests/links_scan_browser.js [Bilder-Ordner]
'use strict';
const { spawn, execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
const fix = n => path.join(__dirname, 'fixtures', 'scan', n + '.png');
let fails = 0, n = 0;
const t = (ok, name) => { n++; if (!ok) fails++; if (!ok || process.env.VERBOSE) console.log((ok ? 'ok   ' : 'FAIL ') + name); };
const CASES = { qr: ['QR-Code', 'https://example.org/scan-test'], ean13: ['EAN-13', '4006381333931'], isbn: ['EAN-13', '9783446254190'], code128: ['Code 128', 'GhostNode-128'], datamatrix: ['Data Matrix', 'Matrix 42'],
    ean8: ['EAN-8', '96385074'], upca: ['UPC-A', '036000291452'], upce: ['UPC-E', '012345000065'], code39: ['Code 39', 'CODE39TEST'], itf: ['ITF', '14012345678908'], aztec: ['Aztec', 'Aztec 7'], pdf417: ['PDF417', 'PDF417 Test'] };
const noNative = () => { delete window.BarcodeDetector; };

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'links_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'glscan-'));
    const video = name => {   // Testbild mittig auf 640×480 als Video für die künstliche Kamera
        const f = path.join(tmp, name + '.y4m');
        execFileSync('ffmpeg', ['-loglevel', 'error', '-y', '-loop', '1', '-i', fix(name), '-t', '1', '-r', '10', '-vf', 'scale=480:360:force_original_aspect_ratio=decrease:flags=neighbor,pad=640:480:(ow-iw)/2:(oh-ih)/2:white,format=yuv420p', f]);
        return f;
    };
    const launch = name => chromium.launch({ args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', ...(name ? ['--use-file-for-fake-video-capture=' + video(name)] : [])] });
    const errors = [];
    async function open(browser, init, viewport) {
        const ctx = await browser.newContext({ viewport: viewport || { width: 1600, height: 1000 }, locale: 'de-DE', permissions: ['camera'] });
        await ctx.addInitScript(noNative);
        if (init) await ctx.addInitScript(init);
        const page = await ctx.newPage();
        page.on('pageerror', e => errors.push(e.message));
        page.on('console', m => { if (m.type() === 'error' && !(m.location().url || '').includes('avatar.php')) errors.push(m.text() + ' ' + (m.location().url || '')); });
        const requests = [];
        page.on('request', r => requests.push({ url: r.url(), method: r.method(), body: r.postData() || '' }));
        await page.goto(info.base + '/links.php');
        await page.waitForFunction(() => window.GLApp);
        return { ctx, page, requests };
    }
    const result = page => page.locator('#gl-scan-out');
    const waitText = async (page, text) => { try { await page.waitForFunction(x => document.getElementById('gl-scan-out').textContent.includes(x), text, { timeout: 20000 }); return true; } catch (e) { return false; } };
    let browser = await launch('qr');
    try {
        // ---- erst beim Öffnen laden ----
        let { page, requests } = await open(browser);
        await page.waitForTimeout(500);
        t(!requests.some(r => /zxing|gl-scan-worker/.test(r.url)), 'Bibliothek wird vor dem Öffnen des Scanners nicht geladen');
        await page.click('[data-gl-tab=scan]');
        await page.waitForTimeout(1500);
        t(page.workers().length === 1, 'Öffnen des Scanners: Worker läuft');
        t(await page.isHidden('#gl-scan video') && await page.isHidden('#gl-cam-stop'), 'Kamera startet nicht von selbst');

        // ---- Kamera ----
        await page.click('#gl-cam-start');
        t(await waitText(page, 'https://example.org/scan-test'), 'Kamera liest QR-Code: ' + (await result(page).textContent()).slice(0, 120));
        t(await page.isHidden('#gl-scan video') && await page.isVisible('#gl-cam-start'), 'nach dem Fund ist die Kamera aus');
        const open1 = await result(page).locator('a:has-text("Öffnen")');
        t(await open1.getAttribute('href') === 'https://example.org/scan-test' && (await open1.getAttribute('rel')).includes('noopener') && (await result(page).locator('.gl-host').textContent()) === 'example.org', 'Link: Knopf „Öffnen“ und voller Zielname');
        t(page.url().includes('/links.php') && page.context().pages().length === 1, 'nichts wird automatisch geöffnet');
        t(requests.every(r => r.url.startsWith(info.base) || r.url.startsWith('blob:') || r.url.startsWith('data:')), 'keine Anfrage an fremde Server: ' + requests.filter(r => !r.url.startsWith(info.base)).map(r => r.url).slice(0, 2).join(' '));
        t(!requests.some(r => r.method === 'POST'), 'beim Lesen wird nichts gesendet');

        // ---- Bilddateien: alle Formate ----
        for (const [name, [label, text]] of Object.entries(CASES)) {
            await page.evaluate(() => document.getElementById('gl-scan-out').replaceChildren());
            await page.setInputFiles('#gl-scan input[type=file]', fix(name));
            const ok = await waitText(page, label);
            const body = await result(page).textContent();
            t(ok && body.includes(name === 'upca' ? '0036000291452' : text), 'Bilddatei ' + name + ': ' + body.slice(0, 160));
        }

        // ---- Einfügen und Ziehen ----
        const b64 = fs.readFileSync(fix('datamatrix')).toString('base64');
        for (const how of ['paste', 'drop']) {
            await page.evaluate(() => document.getElementById('gl-scan-out').replaceChildren());
            await page.evaluate(([b, h]) => {
                const dt = new DataTransfer();
                dt.items.add(new File([Uint8Array.from(atob(b), c => c.charCodeAt(0))], 'x.png', { type: 'image/png' }));
                if (h === 'paste') document.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
                else document.querySelector('[data-gl-panel=scan]').dispatchEvent(new DragEvent('drop', { dataTransfer: dt, bubbles: true, cancelable: true }));
            }, [b64, how]);
            t(await waitText(page, 'Matrix 42'), (how === 'paste' ? 'Zwischenablage' : 'Ziehen') + ': Data Matrix gelesen');
        }
        await page.setInputFiles('#gl-scan input[type=file]', { name: 'x.svg', mimeType: 'image/png', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>') });
        t(await waitText(page, 'keine SVG'), 'SVG-Datei abgelehnt');

        // ---- von Hand / Handscanner, Einordnung ----
        const type = async v => { await page.fill('#gl-scan-manual', v); await page.press('#gl-scan-manual', 'Enter'); };
        await type('4006381333932');
        t(await waitText(page, 'Prüfziffer stimmt nicht') && (await result(page).locator('button:has-text("Artikel nachschlagen")').count()) === 0, 'falsche Prüfziffer: Warnung, kein Nachschlagen');
        await type('javascript:alert(1)');
        t(await waitText(page, 'Schaden') && (await result(page).locator('a').count()) === 0, 'javascript: nur Text, kein Knopf');
        await type('WIFI:T:WPA;S:Cafe\\;Netz;P:sehr-geheim-7;;');
        t(await waitText(page, 'Cafe;Netz') && !(await result(page).textContent()).includes('sehr-geheim-7'), 'WLAN: Passwort verdeckt');
        await page.check('#gl-scan-out input[type=checkbox]');
        t((await result(page).textContent()).includes('sehr-geheim-7'), 'WLAN: Passwort auf Wunsch sichtbar');
        await type('BEGIN:VCARD\nVERSION:3.0\nFN:Erika Muster\nTEL:+4930123456\nEMAIL:e@example.org\nEND:VCARD'.replace(/\n/g, ' '));
        await page.evaluate(() => window.GLCode && null);
        const store = await page.evaluate(() => localStorage.getItem('glScans') || '');
        t(!store.includes('sehr-geheim') && store.includes('4006381333932') && store.includes('example.org'), 'Verlauf: Codes ja, WLAN nie');

        // ---- Artikel nachschlagen ----
        await type('4006381333931');
        t(!requests.some(r => r.method === 'POST'), 'kein Abruf ohne Klick');
        await result(page).locator('button:has-text("Artikel nachschlagen")').click();
        t(await waitText(page, 'Testmarke'), 'Produkt angezeigt');
        let body = await result(page).textContent();
        t(body.includes('Zucker, Palmöl') && body.includes('Schalenfrüchte') && body.includes('Nutri-Score E') && body.includes('539 kcal') && body.includes('30,9 g') && body.includes('bitte auf der Packung prüfen') && body.includes('Open Database License'), 'Zutaten, Allergene, Nährwerte, Hinweis, Lizenz');
        t(body.includes('Green-Score D') && body.includes('E322 – Lecithine') && body.includes('Stark verarbeitetes') && body.includes('Glutenfrei') && body.includes('mit Palmöl') && body.includes('68 %') && body.includes('Nuss-Nougat-Creme "Test"') && !body.includes('&quot;') && body.includes('2,5 µg') && body.includes('120 mg'), 'neue Angaben, Einheiten, keine HTML-Kodierung: ' + body.slice(0, 200));
        t(await result(page).locator('.gl-levels li').count() === 3 && (await result(page).locator('.gl-levels').textContent()).includes('viel'), 'Ampel mit Text');
        const packs = await result(page).locator('.gl-packs li').allTextContents();
        t(packs.join('|') === 'Glasgefäß: Weißglas – in den Altglascontainer|Deckel: Kunststoff – in die Wertstofftonne|zz-thing: unobtainium', 'Verpackung deutsch und zusammengefasst: ' + packs.join('|'));
        // Bilder: vorne sofort, die anderen erst auf Klick, nie von fremden Servern
        const imgPosts = () => requests.filter(r => r.body.includes('article_img'));
        await page.waitForFunction(() => { const i = document.querySelector('.gl-thumb img'); return i && i.complete && i.naturalWidth > 0; });
        t(imgPosts().length === 1 && imgPosts()[0].body === 'action=article_img&kind=front&number=4006381333931', 'Vorschaubild über den eigenen Server');
        await result(page).locator('button:has-text("Zutatenbild anzeigen")').click();
        await page.waitForFunction(() => { const i = [...document.querySelectorAll('.gl-shotbox img')]; return i.length === 1 && i[0].naturalWidth > 0; });
        t(imgPosts().length === 2 && (await result(page).locator('a[href*="creativecommons.org"]').count()) === 1, 'Zutatenbild erst auf Klick, Quelle CC BY-SA');
        t(requests.every(r => r.url.startsWith(info.base) || r.url.startsWith('blob:') || r.url.startsWith('data:')), 'auch mit Bildern keine Anfrage an fremde Server');
        const [copied] = await page.evaluate(async () => { let got = ''; navigator.clipboard.writeText = async x => { got = x; }; const b = [...document.querySelectorAll('#gl-scan-out button')].filter(x => x.textContent === 'Kopieren' && x.offsetParent); b[0].click(); return [[b.length, got]]; });
        t(copied[0] === 1 && ['Name: Test-Aufstrich', 'Marke: Testmarke', 'Nummer: 4006381333931', 'Nutri-Score: E'].every(x => copied[1].includes(x)), '„Kopieren“ enthält die Grundangaben: ' + JSON.stringify(copied));
        // Vergleich und Ähnliche
        await result(page).locator('button:has-text("Zum Vergleich")').click();
        t(await page.isVisible('#gl-scan-compare') && (await page.locator('#gl-scan-compare-body').textContent()).includes('539 kcal'), 'Vergleich zeigt das Produkt');
        await result(page).locator('button:has-text("Ähnliche mit besserem")').click();
        t(await waitText(page, 'Zweiter "Aufstrich"'), 'Ähnliche angezeigt');
        t((await result(page).locator('img[src="x"]').count()) === 0 && body.includes('<img src=x'), 'fremde Angaben nur als Text');
        const post = requests.filter(r => r.method === 'POST');
        t(post[0].body === 'action=article&kind=product&number=4006381333931' && post.every(p => /^action=(article|article_img|article_similar)&(kind=(product|front|ingredients)&)?number=4006381333931$/.test(p.body)), 'gesendet wird nur die Nummer: ' + JSON.stringify(post.map(p => p.body)));
        await page.waitForTimeout(400);
        if (shots) await page.screenshot({ path: path.join(shots, 'scan-1600.png'), fullPage: true });
        await type('9783446254190');
        await result(page).locator('button:has-text("Artikel nachschlagen")').click();
        t(await waitText(page, 'Schnell, dein Leben : Roman') && (await result(page).textContent()).includes('Schenk, Sylvie'), 'Buch: Titel und Autor');
        const bt = await result(page).textContent();
        t(['160 Seiten', 'Testreihe (7)', 'Deutsch', 'Frankreich', 'Belletristik', 'Ein Buch & seine Geschichte.', 'ISBN 9783446254206'].every(x => bt.includes(x)) && (await result(page).locator('a[href="https://d-nb.info/1100000001"]').count()) === 1, 'Buch: neue Angaben');
        // unlesbare Zutaten
        await type('4260644048943');
        await result(page).locator('button:has-text("Artikel nachschlagen")').click();
        t(await waitText(page, 'schlecht erkannt'), 'unlesbare Zutaten: Hinweis');
        body = await result(page).textContent();
        t(await result(page).locator('details:has-text("Une syrup")').evaluate(d => !d.open) && !body.includes('ohne Palmöl') && !body.includes('NOVA') && !body.includes('E330') && !body.includes('&quot;') && body.includes('Sirup "Vegan" & mehr'), 'Text eingeklappt, nichts daraus abgeleitet');
        // Suche nach Name: nur auf Klick/Enter
        const searches = () => requests.filter(r => r.body.includes('article_search'));
        await page.fill('#gl-scan-term', 'Aufstrich');
        await page.waitForTimeout(600);
        t(searches().length === 0, 'keine Suche beim Tippen');
        await page.press('#gl-scan-term', 'Enter');
        t(await waitText(page, 'Treffer') && await waitText(page, 'Zweiter "Aufstrich"') && searches().length === 1 && searches()[0].body === 'action=article_search&kind=product&q=Aufstrich', 'Produktsuche mit Enter');
        await result(page).locator('.gl-hit').first().click();
        t(await waitText(page, 'Testmarke') && await waitText(page, 'Nährwerte'), 'Treffer öffnet das Ergebnis');
        await result(page).locator('button:has-text("Zurück zu den Treffern")').click();
        t((await result(page).locator('.gl-hit').count()) === 2, 'zurück zu den Treffern ohne neue Suche');
        await page.selectOption('#gl-scan-kind', 'book');
        await page.fill('#gl-scan-term', 'Schenk Leben');
        await result(page).evaluate(() => 0);
        await page.click('.gl-search button[type=submit]');
        await page.waitForFunction(() => document.getElementById('gl-scan-out').textContent.includes('Deutsche Nationalbibliothek'));
        await result(page).locator('.gl-hit').first().click();
        t(await waitText(page, '160 Seiten') && searches().length === 2, 'Buchsuche: Treffer öffnet das Buch ohne weiteren Abruf');
        if (shots) await page.screenshot({ path: path.join(shots, 'book-1600.png'), fullPage: true });
        await type('96385074');
        await result(page).locator('.gl-check:has-text("Immer nachschlagen") input').check();
        t(await waitText(page, 'nichts eingetragen') && (await result(page).locator('a[href="https://world.openfoodfacts.org/product/96385074"]').count()) === 1, 'nicht gefunden: Nummer und Links');
        const before = requests.filter(r => r.method === 'POST').length;
        await type('4006381333931');
        t(await waitText(page, 'Testmarke') && requests.filter(r => r.method === 'POST').length === before + 1, '„Immer nachschlagen“ wirkt');
        await page.evaluate(() => localStorage.removeItem('glAlwaysLookup'));

        // ---- Verlauf ----
        const count = () => page.locator('#gl-scan-hist li').count();
        t((await count()) >= 10, 'Verlauf zeigt Einträge (' + (await count()) + ')');
        await page.click('#gl-scan-hist button:has-text("Verlauf löschen")');
        t((await count()) === 0, 'Verlauf löschbar');
        await page.uncheck('#gl-scan-hist input[type=checkbox]');
        await type('Nur einmal');
        t((await count()) === 0 && !(await page.evaluate(() => localStorage.getItem('glScans') || '')).includes('Nur einmal'), 'Verlauf abschaltbar');

        // ---- Stopp beim Verlassen ----
        await page.context().close();
        ({ page } = await open(browser, () => {
            const real = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
            window.__tracks = [];
            navigator.mediaDevices.getUserMedia = async c => { const s = await real(c); window.__tracks.push(...s.getTracks()); return s; };
            // Leser, der nie etwas findet: die Kamera bleibt an
            window.BarcodeDetector = class { static async getSupportedFormats() { return ['qr_code']; } };
        }));
        await page.route('**/gl-scan-worker.js', r => r.fulfill({ contentType: 'text/javascript', body: 'onmessage = e => postMessage({ id: e.data.id, results: [] });' }));
        await page.click('[data-gl-tab=scan]');
        const live = () => page.evaluate(() => window.__tracks.filter(x => x.readyState === 'live').length);
        const startCam = async () => { await page.click('#gl-cam-start'); await page.waitForFunction(() => window.__tracks.some(x => x.readyState === 'live')); await page.waitForTimeout(400); };
        await startCam();
        t(await page.isVisible('#gl-cam-stop') && await page.isVisible('#gl-scan video'), 'sichtbarer Stopp-Knopf');
        await page.click('#gl-cam-stop');
        t((await live()) === 0 && await page.isHidden('#gl-scan video'), 'Stopp-Knopf schaltet die Kamera aus');
        await startCam(); await page.click('[data-gl-tab=qr]');
        t((await live()) === 0, 'Reiter verlassen: Kamera aus');
        await page.click('[data-gl-tab=scan]'); await startCam();
        await page.evaluate(() => dispatchEvent(new Event('pagehide')));
        t((await live()) === 0, 'Seite verlassen: Kamera aus');
        await page.context().close();

        // ---- Fehlermeldungen ----
        for (const [name, want] of [['NotAllowedError', 'nicht erlaubt'], ['NotFoundError', 'keine Kamera'], ['NotReadableError', 'anderen Programm']]) {
            const o = await open(browser, 'navigator.mediaDevices.getUserMedia = async () => { throw new DOMException("x", "' + name + '"); };');
            await o.page.click('[data-gl-tab=scan]'); await o.page.click('#gl-cam-start');
            t(await waitText(o.page, want) && await o.page.isVisible('#gl-cam-start') && await o.page.isHidden('#gl-cam-stop'), 'Meldung ' + name);
            await o.ctx.close();
        }
        const ins = await open(browser, () => { Object.defineProperty(window, 'isSecureContext', { value: false }); });
        await ins.page.click('[data-gl-tab=scan]'); await ins.page.click('#gl-cam-start');
        t(await waitText(ins.page, 'https'), 'ohne HTTPS: klare Meldung');
        await ins.ctx.close();

        // ---- eingebauter Leser hat Vorrang, wenn er alle Formate kann ----
        const nat = await open(browser, () => {
            window.BarcodeDetector = class { static async getSupportedFormats() { return ['qr_code', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'data_matrix', 'aztec', 'pdf417']; } async detect() { return [{ format: 'qr_code', rawValue: 'vom Browser' }]; } };
        });
        await nat.page.click('[data-gl-tab=scan]');
        await nat.page.setInputFiles('#gl-scan input[type=file]', fix('qr'));
        t(await waitText(nat.page, 'vom Browser') && nat.page.workers().length === 0, 'BarcodeDetector mit allen Formaten wird bevorzugt');
        await nat.ctx.close();

        // ---- Kamera mit Strichcode, Handy ----
        await browser.close(); browser = await launch('ean13');
        const m = await open(browser, null, { width: 390, height: 844 });
        await m.page.click('[data-gl-tab=scan]'); await m.page.click('#gl-cam-start');
        t(await waitText(m.page, '4006381333931'), 'Kamera liest EAN-13: ' + (await result(m.page).textContent()).slice(0, 120));
        await m.page.locator('#gl-scan-out button:has-text("Artikel nachschlagen")').click();
        await waitText(m.page, 'Testmarke');
        await m.page.locator('#gl-scan-out summary:has-text("Mehr Nährwerte")').click();
        await m.page.locator('#gl-scan-out summary:has-text("Herkunft")').click();
        await m.page.locator('#gl-scan-out button:has-text("Zum Vergleich")').click();
        await m.page.waitForFunction(() => { const i = document.querySelector('.gl-thumb img'); return i && i.naturalWidth > 0; });
        const over = await m.page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
        t(over <= 0, '390 px ohne Überlauf (' + over + ')');
        const widths = await m.page.evaluate(() => [...document.querySelectorAll('[data-gl-panel=scan] .gl-card')].filter(e => e.offsetParent).map(e => Math.round(e.getBoundingClientRect().width)));
        t(widths.length === 4 && widths.every(w => w > 300), '390 px: jede Karte volle Breite: ' + widths.join(' '));
        const small = await m.page.evaluate(() => [...document.querySelectorAll('[data-gl-panel=scan] button, [data-gl-panel=scan] a.btn, [data-gl-panel=scan] select, [data-gl-panel=scan] input:not([type=checkbox]), [data-gl-panel=scan] .gl-check')]
            .filter(e => e.offsetParent && e.getBoundingClientRect().height < 28).map(e => e.outerHTML.slice(0, 60)));
        t(small.length === 0, 'Ziele ≥ 28 px: ' + small.slice(0, 3).join(' '));
        await m.page.evaluate(() => scrollTo(0, 0));
        if (shots) await m.page.screenshot({ path: path.join(shots, 'scan-390.png'), fullPage: true });
        t(errors.length === 0, 'keine Fehler in der Konsole: ' + errors.slice(0, 3).join(' | '));
        const log = fs.readFileSync(info.log, 'utf8');
        t(!/PHP (Warning|Fatal|Notice|Deprecated)/.test(log), 'keine PHP-Meldungen');
    } catch (e) { t(false, 'Abbruch: ' + e.stack); } finally {
        await browser.close(); srv.stdin.end(); fs.rmSync(tmp, { recursive: true, force: true });
    }
    console.log(`links_scan_browser: ${n - fails} ok, ${fails} Fehler`);
    process.exit(fails ? 1 : 0);
})();
