// SPDX-License-Identifier: AGPL-3.0-only
// Browser-Durchgang zum Leck-Test (gwfeed_leak_test.php startet ihn): node gwfeed_leak_browser.js <playwright-Pfad> <Port> <Konto mit Tor> <Konto ohne>
// Prüft im echten Browser: CSP erlaubt nur die eigene Bildquelle, keine Anfragen nach außen außer der GhostSocials-Bildadresse, keine Inline-Skript-
// Verstöße, Zurück-Taste lädt neu, Raster ohne Querscrollen auf Handy und Rechner, ohne Tor nichts davon. Bilder von GhostSocials werden attrappiert.
const { chromium } = require(process.argv[2]);
const [port, inUid, outUid] = process.argv.slice(3);
const base = 'http://127.0.0.1:' + port;
let failed = 0;
const t = (c, m) => { console.log((c ? 'ok ' : 'FAIL ') + 'Browser: ' + m); if (!c) failed++; };
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
(async () => {
  const browser = await chromium.launch();
  for (const size of [{ width: 390, height: 800 }, { width: 1400, height: 900 }]) {
    const ctx = await browser.newContext({ viewport: size });
    const outside = [], errors = [];
    await ctx.route('**/*', r => {
      const u = new URL(r.request().url());
      if (u.hostname === '127.0.0.1') return r.continue();
      outside.push(u.href);
      return u.hostname === 'social.site.test' ? r.fulfill({ status: 200, contentType: 'image/png', body: png }) : r.abort();
    });
    const page = await ctx.newPage();
    page.on('console', m => { if (/Content Security Policy|Refused to/i.test(m.text())) errors.push(m.text()); });
    page.on('pageerror', e => errors.push(String(e)));
    await page.goto(base + '/_login?u=' + inUid);
    await page.goto(base + '/g18.php?s=beitraege');
    const w = size.width;
    t(await page.locator('.g18f-bar').count() === 1, w + ' px: Ansicht mit Tor');
    t(await page.locator('img.g18f-img').count() === 0 && outside.length === 0, w + ' px: vor dem Klick keine Bilder und keine Anfrage nach außen');
    await page.locator('.g18f-imgswitch button').click();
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
    await ctx.close();
    const other = await browser.newContext({ viewport: size });
    const p2 = await other.newPage();
    await p2.goto(base + '/_login?u=' + outUid);
    await p2.goto(base + '/g18.php?s=beitraege');
    t(!/LeckKompass|g18f-|gwm=|\/gn\/m\//.test(await p2.content()), w + ' px: ohne Tor nichts');
    await other.close();
  }
  await browser.close();
  process.exit(failed ? 1 : 0);
})().catch(e => { console.log('FAIL Browser: ' + e.message); process.exit(1); });
