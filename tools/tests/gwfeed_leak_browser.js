// SPDX-License-Identifier: AGPL-3.0-only
// Browser-Durchgang zum Leck-Test (gwfeed_leak_test.php startet ihn): node gwfeed_leak_browser.js <playwright-Pfad> <Port> <Konto mit Tor> <Konto ohne>
// Prüft im echten Browser: CSP erlaubt nur die eigene Bildquelle, keine Anfragen nach außen außer der GhostSocials-Bildadresse, keine Inline-Skript-
// Verstöße, Zurück-Taste lädt neu, Raster ohne Querscrollen auf Handy und Rechner, ohne Tor nichts davon.
// Ein kleiner HTTPS-Server (Wegwerf-Zertifikat) spielt site.test (reicht an den Test-Server durch) und social.site.test (Bild-Attrappe mit der
// echten Cross-Origin-Resource-Policy) – so wertet der Browser Kopfzeile, Site-Grenze, Cookies und Umleitungen wie im Betrieb aus.
const { chromium } = require(process.argv[2]);
const [port, inUid, outUid, corp] = process.argv.slice(3);
const fs = require('fs'), os = require('os'), http = require('http'), https = require('https'), { execFileSync } = require('child_process');
const base = 'https://site.test';
let failed = 0;
const t = (c, m) => { console.log((c ? 'ok ' : 'FAIL ') + 'Browser: ' + m); if (!c) failed++; };
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
let policy = corp;
for (const k of Object.keys(process.env)) if (/_proxy$/i.test(k)) delete process.env[k];   // der Durchgang bleibt ganz auf diesem Rechner
(async () => {
  const dir = fs.mkdtempSync(os.tmpdir() + '/gwfeed-tls-');
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=site.test', '-addext', 'subjectAltName=DNS:site.test,DNS:social.site.test',
    '-keyout', dir + '/k.pem', '-out', dir + '/c.pem'], { stdio: 'ignore' });
  const server = https.createServer({ key: fs.readFileSync(dir + '/k.pem'), cert: fs.readFileSync(dir + '/c.pem') }, (q, a) => {
    if (String(q.headers.host).startsWith('social.')) {
      a.writeHead(200, { 'Content-Type': 'image/png', 'Cache-Control': 'no-store', 'Cross-Origin-Resource-Policy': policy });
      return a.end(png);
    }
    const p = http.request({ host: '127.0.0.1', port, path: q.url, method: q.method, headers: q.headers }, r => { a.writeHead(r.statusCode, r.headers); r.pipe(a); });
    p.on('error', () => { a.writeHead(502); a.end(); });
    q.pipe(p);
  });
  await new Promise(r => server.listen(0, '127.0.0.1', r));
  fs.rmSync(dir, { recursive: true, force: true });
  const to = '127.0.0.1:' + server.address().port;
  const browser = await chromium.launch({ args: ['--host-resolver-rules=MAP site.test ' + to + ', MAP social.site.test ' + to + ', MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--no-proxy-server', '--ignore-certificate-errors'] });
  for (const size of [{ width: 390, height: 800 }, { width: 1400, height: 900 }]) {
    const ctx = await browser.newContext({ viewport: size, ignoreHTTPSErrors: true });
    const outside = [], errors = [];
    const watch = r => { if (new URL(r.url()).hostname !== 'site.test') outside.push(r.url()); };
    ctx.on('request', watch);
    policy = corp;
    const page = await ctx.newPage();
    page.on('console', m => { if (/Content Security Policy|Refused to/i.test(m.text())) errors.push(m.text()); });
    page.on('pageerror', e => errors.push(String(e)));
    await page.goto(base + '/_login?u=' + inUid);
    await page.goto(base + '/g18.php?s=beitraege');
    const w = size.width;
    t(await page.locator('.g18f-bar').count() === 1, w + ' px: Ansicht mit Tor');
    t(await page.locator('img.g18f-img').count() === 0 && outside.length === 0, w + ' px: vor dem Klick keine Bilder und keine Anfrage nach außen');
    await page.locator('.g18f-imgswitch button').click();
    await page.waitForSelector('img.g18f-img', { state: 'attached', timeout: 10000 }).catch(() => {});
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => document.querySelectorAll('img.g18f-img').forEach(i => { i.loading = 'eager'; }));
    await page.waitForLoadState('networkidle');
    t(await page.locator('img.g18f-img').count() >= 1, w + ' px: nach dem Klick Bilder');
    t(outside.every(u => /^https:\/\/social\.site\.test\/gn\/m\//.test(u)), w + ' px: nach außen nur GhostSocials-Bildadressen (' + outside.length + ')');
    t(await page.evaluate(() => [...document.querySelectorAll('img.g18f-img')].every(i => i.complete && i.naturalWidth > 0)), w + ' px: alle Bilder geladen (CSP lässt sie zu)');
    t(errors.length === 0, w + ' px: keine CSP- oder Skriptfehler' + (errors.length ? ': ' + errors[0] : ''));
    t(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), w + ' px: kein Querscrollen');
    await page.goto(base + '/community.php');
    t(!/LeckKompass|\/gn\/m\//.test(await page.content()), w + ' px: Community ohne Inhalte der Ansicht');
    await page.goBack();
    await page.waitForLoadState('networkidle');
    t(await page.locator('.g18f-bar').count() === 1, w + ' px: Zurück-Taste lädt die Ansicht neu');
    if (w > 1000) {   // Gegenprobe: mit „same-origin“ (früherer Stand) lädt das Bild nicht – der Browser wertet die Kopfzeile wirklich aus
      policy = 'same-origin';   // ohne Zwischenspeicher: die Attrappe schickt no-store
      await page.goto(base + '/g18.php?s=beitraege');
      await page.evaluate(() => document.querySelectorAll('img.g18f-img').forEach(i => { i.loading = 'eager'; }));
      await page.waitForLoadState('networkidle');
      t(await page.evaluate(() => [...document.querySelectorAll('img.g18f-img')].some(i => i.src.includes('social.site.test') && i.naturalWidth === 0)), w + ' px: Gegenprobe – „same-origin“ sperrt die Bilder');
    }
    await ctx.close();
    const other = await browser.newContext({ viewport: size, ignoreHTTPSErrors: true });
    const p2 = await other.newPage();
    await p2.goto(base + '/_login?u=' + outUid);
    await p2.goto(base + '/g18.php?s=beitraege');
    t(!/LeckKompass|g18f-|gwm=|\/gn\/m\//.test(await p2.content()), w + ' px: ohne Tor nichts');
    await other.close();
  }
  await browser.close();
  server.close();
  process.exit(failed ? 1 : 0);
})().catch(e => { console.log('FAIL Browser: ' + e.message); process.exit(1); });
