// SPDX-License-Identifier: AGPL-3.0-only
// 🔗 GhostLinks im Browser (Playwright/Chromium): jede Punktform × Fehlerkorrektur × Logo/kein Logo wird aus dem Canvas UND aus der
// SVG-Datei (vom Browser gerastert) zurückgelesen, Vorlagen, Eckmuster, Verlauf, Rahmen; alle Inhaltstypen über die Oberfläche; Downloads
// (PNG, SVG, PDF über pdftoppm, ZIP, Druckbogen), Verlauf, Vorlagen-Datei, Kurzlink → QR; Layout 1600/390 ohne Überlauf.
//   node tools/tests/links_browser.js [Bilder-Ordner]
'use strict';
const { spawn, execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const { chromium } = require('playwright');

const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; if (!ok) fails++; if (!ok || process.env.VERBOSE) console.log((ok ? 'ok   ' : 'FAIL ') + name); };

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'links_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'gllnk-'));
    try {
        const ctx = await browser.newContext({ viewport: { width: 1600, height: 1000 }, locale: 'de-DE', acceptDownloads: true });
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('console', m => { if (m.type() === 'error' && !(m.location().url || '').includes('avatar.php')) errors.push(m.text() + ' ' + (m.location().url || '')); });
        await page.goto(info.base + '/links.php');
        await page.waitForFunction(() => window.GLApp);

        // ---- jede Kombination ----
        const res = await page.evaluate(async () => {
            const A = window.GLApp, R = window.GLRender, D = window.GLDecode;
            const readCanvas = c => { const x = c.getContext('2d'); x.globalCompositeOperation = 'destination-over'; x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); return D.decode(x.getImageData(0, 0, c.width, c.height), window.QR.tables); };
            const fromSvg = async sc => {
                const svg = R.svg(sc, sc.w * 8, A.svgData);
                const img = new Image(); img.src = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' })); await img.decode();
                const c = document.createElement('canvas'); c.width = img.width; c.height = img.height; c.getContext('2d').drawImage(img, 0, 0);
                return readCanvas(c);
            };
            const payload = 'https://ghostnode-labs.dev/l/test-ÄÖÜ-ß?x=1&y=ß';
            const fail = [];
            let count = 0;
            const one = async (style, label) => {
                count++;
                const sc = await A.sceneFor(payload, style);
                const c = document.createElement('canvas'); R.draw(c, sc, Math.round(sc.w * 8));
                const a = readCanvas(c), b = await fromSvg(sc);
                if (!a || a.text !== payload) fail.push(label + ' (Canvas)');
                if (!b || b.text !== payload) fail.push(label + ' (SVG)');
            };
            for (const dots of R.DOTS) for (const ecc of ['L', 'M', 'Q', 'H']) for (const logo of ['none', 'wolf']) await one({ dots, ecc, logo, logoSize: 0.22 }, dots + '/' + ecc + '/' + logo);
            for (const eyeOuter of R.EYES) for (const eyeInner of R.EYES) await one({ eyeOuter, eyeInner, dots: 'rounded' }, 'Eck ' + eyeOuter + '/' + eyeInner);
            for (const logo of ['ghostnode', 'service']) for (const logoSpace of [true, false]) await one({ logo, logoSpace, logoSize: 0.2 }, 'Logo ' + logo + '/' + logoSpace);
            await one({ grad: 'linear', fg: '#102a6b', fg2: '#5b0a91', angle: 200, frame: true, framePos: 'top', transparent: true }, 'Verlauf, Rahmen oben, transparent');
            await one({ grad: 'radial', fg: '#000000', fg2: '#1f4d2b', frame: true, margin: 2, eyeColor: '#7a0000', eyeInnerColor: '#000000' }, 'radial, Eckfarben');
            const presets = document.querySelectorAll('.gl-presets button');
            for (let i = 0; i < presets.length; i++) {
                document.querySelectorAll('.gl-presets button')[i].click();
                await one(A.state.style, 'Vorlage ' + i);
            }
            return { fail, count, presets: presets.length };
        });
        t(res.presets >= 8, 'mindestens 8 Vorlagen');
        t(res.fail.length === 0, res.count + ' Kombinationen lesbar (Canvas und SVG): ' + res.fail.slice(0, 8).join('; '));
        console.log('Kombinationen geprüft: ' + res.count);

        // ---- Inhaltstypen über die Oberfläche ----
        await page.evaluate(() => { localStorage.clear(); });
        await page.reload(); await page.waitForFunction(() => window.GLApp);
        const inputs = {
            link: { url: 'example.org/ü' }, short: { url: 'https://ghostnode-labs.dev/l/abc', mark: 'plakat1' }, text: { text: 'Grüße ☕ "x"' }, wifi: { ssid: 'Café;Netz', password: 'geheim;pw:123' },
            vcard: { first: 'Jürgen', last: 'Müller', email: 'j@example.org', phone: '+49 30 123456' }, event: { title: 'Stammtisch; Köln', start: '2027-07-01T18:00', end: '2027-07-01T20:00' },
            email: { to: 'a@example.org', subject: 'Grüße', body: 'Text' }, tel: { number: '030 123456' }, sms: { number: '+4917012345678', text: 'Hallo Jürgen' }, geo: { lat: '52.5', lon: '13.4' },
            epc: { name: 'Jörg Groß', iban: 'DE89 3704 0044 0532 0130 00', sum: '5', ref: 'Spende' }, crypto: { address: '1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2' }, service: { value: 'jürgen' }
        };
        for (const [type, data] of Object.entries(inputs)) {
            await page.selectOption('#gl-content select >> nth=0', type);
            for (const [name, v] of Object.entries(data)) {
                const label = await page.evaluate(([ty, nm]) => window.GLContent.TYPES[ty].fields.find(f => f[0] === nm)[1], [type, name]);
                await page.locator('#gl-content').getByLabel(label, { exact: true }).fill(v);
            }
            await page.waitForTimeout(350);
            const r = await page.evaluate(([ty, d]) => {
                const c = document.getElementById('gl-canvas'), x = c.getContext('2d');
                const got = window.GLDecode.decode(x.getImageData(0, 0, c.width, c.height), window.QR.tables);
                let want; try { want = window.GLContent.build(ty, Object.assign({}, window.GLApp.state.data[ty])); } catch (e) { want = 'Fehler: ' + e.message; }
                return { got: got && got.text, want, lamp: document.getElementById('gl-lamp').dataset.level, hidden: c.hidden };
            }, [type, data]);
            t(!r.hidden && r.got === r.want && r.lamp === 'green', 'Inhaltstyp ' + type + ': Vorschau lesbar (' + r.lamp + ') ' + JSON.stringify(r).slice(0, 200));
        }
        await page.selectOption('#gl-content select >> nth=0', 'epc');
        await page.locator('#gl-content').getByLabel('IBAN', { exact: true }).fill('DE88 3704 0044 0532 0130 00');
        await page.waitForTimeout(300);
        t(await page.evaluate(() => document.getElementById('gl-download').disabled && /Prüfziffer/.test(document.getElementById('gl-empty').textContent)), 'falsche IBAN: kein Code, klare Meldung');

        // ---- Ampel + Automatisch verbessern + Rückgängig ----
        await page.selectOption('#gl-content select >> nth=0', 'link');
        await page.locator('#gl-content').getByLabel('Adresse', { exact: true }).fill('https://example.org/ampel');
        await page.locator('#gl-style input[type=color]').first().evaluate(e => { e.value = '#eeeeee'; e.dispatchEvent(new Event('input', { bubbles: true })); });
        await page.waitForTimeout(500);
        t(await page.evaluate(() => document.getElementById('gl-lamp').dataset.level) === 'red', 'schwacher Kontrast → rote Ampel');
        await page.click('#gl-fix'); await page.waitForTimeout(500);
        t(await page.evaluate(() => document.getElementById('gl-lamp').dataset.level) === 'green', '„Automatisch verbessern“ → grün');
        t(!(await page.isDisabled('#gl-undo')), 'Rückgängig möglich');

        // ---- Downloads ----
        const download = async (click) => { const [d] = await Promise.all([page.waitForEvent('download'), click()]); const p = path.join(tmp, d.suggestedFilename()); await d.saveAs(p); return { p, name: d.suggestedFilename() }; };
        await page.locator('summary:has-text("Ausgabe")').click();
        const decodeFile = async (file, mime) => page.evaluate(async ([b64, m]) => {
            const img = new Image(); img.src = 'data:' + m + ';base64,' + b64; await img.decode();
            const c = document.createElement('canvas'); c.width = img.width; c.height = img.height; const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0);
            const r = window.GLDecode.decode(x.getImageData(0, 0, c.width, c.height), window.QR.tables);
            return { text: r && r.text, w: img.width };
        }, [fs.readFileSync(file).toString('base64'), mime]);
        const mimes = { png: 'image/png', svg: 'image/svg+xml', jpg: 'image/jpeg', webp: 'image/webp' };
        for (const f of ['png', 'jpg', 'webp', 'svg', 'pdf']) {
            await page.selectOption('#gl-format', f);
            const d = await download(() => page.click('#gl-download'));
            if (f === 'pdf') {
                execFileSync('pdftoppm', ['-png', '-r', '200', '-singlefile', d.p, path.join(tmp, 'seite')]);
                const r = await decodeFile(path.join(tmp, 'seite.png'), 'image/png');
                t(r.text === 'https://example.org/ampel', 'PDF (mit pdftoppm gerastert) lesbar: ' + r.text);
            } else {
                const r = await decodeFile(d.p, mimes[f]);
                t(r.text === 'https://example.org/ampel' && d.name.endsWith('.' + f), 'Download ' + f + ' lesbar (' + r.w + ' px)');
            }
        }
        // PDF mit Logo, Verlauf und Rahmen
        await page.evaluate(() => { const b = [...document.querySelectorAll('.gl-presets button')].find(x => x.textContent === 'Wolf'); b.click(); });
        await page.evaluate(() => Object.assign(window.GLApp.state.style, { grad: 'linear', fg2: '#5b0a91', frame: true }));
        await page.evaluate(() => window.GLApp.refresh());
        const d2 = await download(() => page.click('#gl-download'));
        execFileSync('pdftoppm', ['-png', '-r', '200', '-singlefile', d2.p, path.join(tmp, 'wolf')]);
        t((await decodeFile(path.join(tmp, 'wolf.png'), 'image/png')).text === 'https://example.org/ampel', 'PDF mit Logo, Verlauf, Rahmen lesbar');
        if (shots) fs.copyFileSync(path.join(tmp, 'wolf.png'), path.join(shots, 'pdf-wolf.png'));

        // ---- Stapel ----
        await page.click('[data-gl-tab=batch]');
        await page.fill('#gl-batch textarea', 'https://example.org/eins;Plakat Ä\nhttps://example.org/zwei;plakat ä\nhttps://example.org/drei');
        const zip = await download(() => page.click('#gl-batch button:has-text("ZIP")'));
        const list = execFileSync('python3', ['-I', '-c', 'import zipfile,sys\nz=zipfile.ZipFile(sys.argv[1])\nassert z.testzip() is None\nz.extractall(sys.argv[2])\nprint("|".join(z.namelist()))', zip.p, path.join(tmp, 'zip')]).toString().trim();
        t(list === 'Plakat Ä.png|plakat ä-2.png|qr-003.png', 'ZIP öffnet fehlerfrei, Namen: ' + list);
        t((await decodeFile(path.join(tmp, 'zip', 'qr-003.png'), 'image/png')).text === 'https://example.org/drei', 'Code aus dem ZIP lesbar');
        const sheet = await download(() => page.click('#gl-batch button:has-text("Druckbogen")'));
        const txt = execFileSync('pdftotext', ['-enc', 'UTF-8', sheet.p, '-']).toString();
        t(txt.includes('Plakat Ä') && txt.includes('qr-003'), 'Druckbogen-PDF mit Beschriftung');
        execFileSync('pdftoppm', ['-png', '-r', '80', '-singlefile', sheet.p, path.join(tmp, 'bogen')]);
        if (shots) fs.copyFileSync(path.join(tmp, 'bogen.png'), path.join(shots, 'druckbogen.png'));

        // ---- Verlauf, Vorlagen ----
        await page.click('[data-gl-tab=qr]');
        await page.selectOption('#gl-content select >> nth=0', 'wifi');
        await page.locator('#gl-content').getByLabel('Netzwerkname (SSID)', { exact: true }).fill('Netz');
        await page.locator('#gl-content').getByLabel('Passwort', { exact: true }).fill('streng-geheim-1');
        await page.waitForTimeout(400);
        await page.selectOption('#gl-format', 'png');
        await download(() => page.click('#gl-download'));
        const store = await page.evaluate(() => JSON.stringify(Object.entries(localStorage)));
        t(!store.includes('streng-geheim') && store.includes('example.org'), 'Verlauf: WLAN-Passwort nie gespeichert, Links schon');
        await page.click('details.gl-more > summary');
        await page.fill('.gl-templates input[type=text]', 'Meine');
        await page.click('.gl-templates button:has-text("Aktuellen Stil speichern")');
        await page.click('details.gl-more > summary').catch(() => {});
        if (!(await page.isVisible('.gl-templates'))) await page.click('details.gl-more > summary');
        const tplFile = await download(() => page.click('.gl-templates button:has-text("Als Datei speichern")'));
        t(JSON.parse(fs.readFileSync(tplFile.p, 'utf8')).templates[0].name === 'Meine', 'Vorlagen-Datei gespeichert');
        await page.setInputFiles('.gl-templates input[type=file]', { name: 'x.json', mimeType: 'application/json', buffer: Buffer.from('{"format":"nein"}') });
        await page.waitForTimeout(200);
        t((await page.textContent('#gl-msg')).includes('Keine gültige'), 'kaputte Vorlagen-Datei abgelehnt');
        await page.setInputFiles('#gl-style input[type=file] >> nth=0', { name: 'x.svg', mimeType: 'image/png', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>') }).catch(() => {});
        await page.click('[data-gl-tab=scan]');
        t(await page.isVisible('#gl-cam-start') && await page.isVisible('#gl-scan-manual'), 'Scanner: Kamera-Knopf und Eingabe auch ohne BarcodeDetector');   // Dekodieren: links_scan_browser.js
        await page.click('[data-gl-tab=history]');
        t((await page.locator('#gl-history li').count()) >= 1, 'Verlauf zeigt Einträge');

        // ---- Melden (echtes Formular im Browser) ----
        await page.goto(info.base + '/l.php?melden=1&code=abc');
        await page.check('input[name=reason][value=spam]');
        await page.click('button[type=submit]');
        t((await page.textContent('h1')).includes('Meldung gesendet'), 'Meldeformular lässt sich absenden');

        // ---- Kurzlink → QR ----
        await page.goto(info.base + '/__testlogin');
        await page.goto(info.base + '/links.php');
        await page.waitForFunction(() => window.GLApp);
        await page.fill('#gl-target', 'https://example.org/sehr/lange/adresse?mit=parametern');
        await page.fill('#gl-code', 'aushang');
        await page.click('button:has-text("Kurzlink anlegen")');
        await page.waitForFunction(() => window.GLApp);
        t((await page.textContent('.gl-flash')).includes('aushang'), 'Kurzlink angelegt');
        if (shots) await page.screenshot({ path: path.join(shots, 'links-1600.png'), fullPage: true });
        await page.click('.gl-links a:has-text("QR-Code")');
        await page.waitForTimeout(600);
        t((await page.evaluate(() => window.GLApp.state.data.short.url)).endsWith('/l/aushang') && await page.isVisible('#gl-canvas'), '„QR-Code“ belegt den Generator vor');
        await page.evaluate(() => [...document.querySelectorAll('.gl-presets button')].find(x => x.textContent === 'GhostNode Cyan/Gold').click());
        await page.waitForTimeout(500);
        if (shots) await page.screenshot({ path: path.join(shots, 'qr-1600.png') });

        // ---- Layout schmal ----
        await page.setViewportSize({ width: 390, height: 844 });
        for (const tab of ['qr', 'links', 'batch', 'scan', 'history']) {
            await page.click('[data-gl-tab=' + tab + ']');
            const over = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
            t(over <= 0, '390 px ohne Überlauf: ' + tab + ' (' + over + ')');
            if (shots && (tab === 'qr' || tab === 'links')) await page.screenshot({ path: path.join(shots, tab + '-390.png') });
        }
        await page.click('[data-gl-tab=qr]');
        await page.locator('#gl-style summary').first().scrollIntoViewIfNeeded(); await page.mouse.wheel(0, 900); await page.waitForTimeout(300);
        const top = await page.evaluate(() => Math.round(document.querySelector('.gl-preview').getBoundingClientRect().top));
        t(top >= 0 && top <= 80, 'Handy: Vorschau bleibt oben kleben (' + top + ')');
        if (shots) await page.screenshot({ path: path.join(shots, 'qr-390-gescrollt.png') });
        const small = await page.evaluate(() => [...document.querySelectorAll('#gl-gen button, #gl-gen .btn, #gl-gen summary, #gl-gen select, #gl-gen input:not([type=checkbox]):not([type=range])')]
            .filter(e => e.offsetParent && e.getBoundingClientRect().height < 28).map(e => e.outerHTML.slice(0, 60)));
        t(small.length === 0, 'Ziele ≥ 28 px: ' + small.slice(0, 3).join(' '));
        t(errors.length === 0, 'keine Fehler in der Konsole: ' + errors.slice(0, 3).join(' | '));
        const log = fs.readFileSync(info.log, 'utf8');
        t(!/PHP (Warning|Fatal|Notice|Deprecated)/.test(log), 'keine PHP-Meldungen');
    } catch (e) { t(false, 'Abbruch: ' + e.stack); } finally {
        await browser.close(); srv.stdin.end(); fs.rmSync(tmp, { recursive: true, force: true });
    }
    console.log(`links_browser: ${n - fails} ok, ${fails} Fehler`);
    process.exit(fails ? 1 : 0);
})();
