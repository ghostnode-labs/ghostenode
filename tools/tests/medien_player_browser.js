// SPDX-License-Identifier: AGPL-3.0-only
// GhostMedia-Player im Browser (Playwright/Chromium, erzeugtes Testbild-Video, kein Netz): Leiste, Spulen, Tasten, Kinomodus, Handy,
// echte Teilabrufe – im 18+-Modus (eigene Datei) und im SFW-Modus (Suche nachgestellt).   node tools/tests/medien_player_browser.js [Bilder-Ordner]
'use strict';
const { spawn, execFileSync } = require('child_process');
const fs = require('fs'), os = require('os'), path = require('path');
const { chromium } = require('playwright');
const shots = process.argv[2] || '';
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

// Handy: die linke Leiste ist zugeklappt – erst öffnen, dann den Bereich wählen
const reiter = async (page, sel) => { const m = page.locator('.mdl-left .mdl-toggle'); if (await m.isVisible()) await m.click(); await page.locator(sel).click(); };

(async () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'gnpl-')), film = path.join(dir, 'f.webm');
    execFileSync('ffmpeg', ['-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc=size=640x360:rate=12:duration=60', '-f', 'lavfi', '-i', 'sine=frequency=220:duration=60', '-c:v', 'libvpx', '-b:v', '900k', '-g', '24', '-c:a', 'libopus', '-shortest', film]);
    const data = fs.readFileSync(film);
    const srv = spawn('php', [path.join(__dirname, 'medien_box_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'], env: Object.assign({}, process.env, { GN_TEST_FILM: film }) });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch({ args: ['--autoplay-policy=no-user-gesture-required'] });
    const check = async (page, name, box, side) => {
        const V = f => page.evaluate(([b, s]) => { const v = document.querySelector(b + ' video'); return eval(s); }, [box, f]);
        const until = (f, ms) => page.waitForFunction(([b, s]) => { const v = document.querySelector(b + ' video'); return eval(s); }, [box, f], { timeout: ms || 8000 }).then(() => true, () => false);
        t(await until('v && v.closest(".gp") && v.readyState >= 2 && v.duration > 50'), name + ': Video im eigenen Player, Länge bekannt');
        t(await V('!v.controls && !!v.closest(".gp").querySelector(".gp-seek")'), name + ': eigene Leiste statt Browser-Leiste');
        const g = await page.locator(box + ' .gp').boundingBox(), vw = page.viewportSize();
        const frei = await page.locator(box).evaluate(b => b.closest('.gp-dlg').getBoundingClientRect().width);   // Großansicht liegt zwischen den Seitenleisten
        t(g.width > frei * .65 && (vw.width !== 1600 || g.width >= 680) && g.height > vw.height * .4, name + ': großer Player (' + Math.round(g.width) + '×' + Math.round(g.height) + ')');
        await page.locator(box + ' .gp').hover();
        if (shots) await page.screenshot({ path: path.join(shots, 'player-' + name.replace(/\W+/g, '-') + '.png') });
        await V('v.pause()');
        await page.locator(box + ' .gp-seek').evaluate(e => { e.value = 40; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); });
        t(await until('Math.abs(v.currentTime - 40) < .6 && !v.seeking && v.readyState >= 2'), name + ': Zeitleiste springt auf 0:40');
        await page.locator(box + ' [data-gp=back]').click();
        t(await until('Math.abs(v.currentTime - 30) < .6'), name + ': 10 s zurück');
        await page.locator(box + ' [data-gp=fwd]').click();
        t(await until('Math.abs(v.currentTime - 40) < .6'), name + ': 10 s vor');
        const title = await page.locator(side).innerText();
        await page.locator(box + ' .gp').focus();
        await page.keyboard.press('ArrowRight');
        t(await until('Math.abs(v.currentTime - 45) < .6') && await page.locator(side).innerText() === title, name + ': → im Player spult und blättert nicht');
        await page.keyboard.press('2');
        t(await until('Math.abs(v.currentTime - v.duration * .2) < .6'), name + ': Taste 2 = 20 %');
        await page.keyboard.press(' ');
        t(await until('!v.paused'), name + ': Leertaste spielt ab');
        await page.keyboard.press('m');
        const m = await V('v.muted'); await page.keyboard.press('m'); t(m !== await V('v.muted'), name + ': M schaltet den Ton');
        await page.locator(box + ' .gp-rate').selectOption('1.5'); t(await V('v.playbackRate === 1.5'), name + ': Tempo 1,5×');
        await page.locator(box + ' [data-gp=kino]').click();
        const k = await page.locator(box + ' .gp').boundingBox(); t(await page.locator(side).isHidden() && k.width >= g.width, name + ': Kinomodus ohne Seitenleiste');
        if (shots) { await page.locator(box + ' .gp').hover(); await page.screenshot({ path: path.join(shots, 'kino-' + name.replace(/\W+/g, '-') + '.png') }); }
        await page.locator(box + ' [data-gp=kino]').click(); t(await page.locator(side).isVisible(), name + ': Kinomodus wieder aus');
        const small = await page.evaluate(b => [...document.querySelectorAll(b + ' .gp button, ' + b + ' .gp select')].filter(e => e.offsetParent && e.getBoundingClientRect().height < 32).length, box);
        const over = await page.evaluate(b => { const r = document.querySelector(b + ' .gp').getBoundingClientRect(); return [...document.querySelectorAll(b + ' .gp-row > *')].filter(e => e.offsetParent && (e.getBoundingClientRect().right > r.right + 1 || e.getBoundingClientRect().left < r.left - 1)).length; }, box);
        t(small === 0 && over === 0, name + ': Ziele ≥ 32 px, nichts ragt hinaus');
        await page.locator(box + ' [data-gp=full]').click();
        t(await page.waitForFunction(() => document.fullscreenElement && document.fullscreenElement.querySelector('.gp-bar'), null, { timeout: 4000 }).then(() => true, () => false), name + ': Vollbild mit eigener Leiste');
        await page.evaluate(() => document.exitFullscreen());
    };
    try {
        for (const [w, h] of [[1600, 900], [390, 844]]) {
            const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'de-DE', hasTouch: w < 500 });
            const page = await ctx.newPage(); const errors = [], parts = [];
            page.on('pageerror', e => errors.push(e.message)); page.on('dialog', d => d.accept());
            page.on('response', r => { if (/[?&]box=/.test(r.url()) && r.status() === 206) parts.push(1); });
            await page.goto(info.base + '/__testlogin'); await page.goto(info.base + '/medien.php?modus=nsfw');
            await reiter(page, '#tabs [data-tab=search]');
            await page.evaluate(() => { const s = document.getElementById('provider'); s.value = 'eigen'; s.dispatchEvent(new Event('change', { bubbles: true })); });
            await page.locator('#q').fill('probefilm'); await page.locator('#searchForm button.btn-gold').click();
            await page.waitForFunction(() => document.querySelectorAll('#results [data-i]').length === 1);
            await page.locator('#results [data-i]').first().click();
            await check(page, w + ' 18-Modus', '#lbMedia', '#lbSide');
            t(parts.length > 0, w + ': Teilabrufe (206)');
            if (w === 1600) {   // mittlere Breiten: Großansicht neben der linken Leiste, die Player-Leiste passt hinein
                for (const mw of [701, 761, 830, 900, 1000, 1199, 1200, 1300, 1440]) {
                    await page.setViewportSize({ width: mw, height: 900 });
                    await page.waitForTimeout(300);
                    await page.locator('#lbMedia .gp').hover();
                    const r = await page.evaluate(() => {
                        const p = document.querySelector('#lbMedia .gp').getBoundingClientRect(), l = document.querySelector('.mdl-left').getBoundingClientRect(), d = document.querySelector('#lb').getBoundingClientRect();
                        const els = [...document.querySelectorAll('#lbMedia .gp-row > *, #lbMedia .gp-seek')].filter(e => e.offsetParent).map(e => e.getBoundingClientRect());
                        const raus = els.filter(b => b.right > p.right + 1 || b.left < p.left - 1).length;
                        const drueber = els.reduce((n, a, i) => n + els.slice(i + 1).filter(b => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1).length, 0);
                        return { raus, drueber, frei: l.right <= d.left, w: Math.round(p.width), h: Math.round(p.height) };
                    });
                    t(!r.raus && !r.drueber && r.frei && r.h > 250, mw + ': Player neben der linken Leiste, nichts ragt hinaus oder überlappt ' + JSON.stringify(r));
                    if (shots) await page.screenshot({ path: path.join(shots, 'player-' + mw + '.png') });
                }
                await page.setViewportSize({ width: w, height: h });
            }
            await page.keyboard.press('Escape'); t(await page.locator('#lb').isHidden(), w + ': Esc schließt');
            // Not-Aus-Taste (Umschalt+P) nach jeder Bedienung der Leiste, auch im Vollbild; Aktivität sieht die Player-Tasten; Tor zu → Großansicht weg
            const open = async () => {
                await page.goto(info.base + '/medien.php'); await reiter(page, '#tabs [data-tab=search]');
                await page.evaluate(() => { const s = document.getElementById('provider'); s.value = 'eigen'; s.dispatchEvent(new Event('change', { bubbles: true })); });
                await page.locator('#q').fill('probefilm'); await page.locator('#searchForm button.btn-gold').click();
                await page.waitForFunction(() => document.querySelectorAll('#results [data-i]').length === 1);
                await page.locator('#results [data-i]').first().click(); await page.waitForFunction(() => { const v = document.querySelector('#lbMedia .gp video'); return v && v.readyState >= 1; }); await page.locator('#lbMedia .gp').hover();
            };
            const panik = async () => { await page.keyboard.press('Shift+P'); return page.waitForURL(/index\.php/, { timeout: 4000 }).then(() => true, () => false); };
            for (const [name, sel, focus] of [['Zeitleiste', '.gp-seek'], ['Lautstärke', '.gp-vol'], ['Zeitleiste nur fokussiert', '.gp-seek', 1], ['Tempo fokussiert', '.gp-rate', 1], ['Knopf', '[data-gp=mute]'], ['Vollbild + Zeitleiste', '.gp-seek', 2]]) {
                if (w < 500 && sel === '.gp-vol') continue;
                await open();
                if (focus === 2) { await page.locator('#lbMedia [data-gp=full]').click(); await page.waitForFunction(() => document.fullscreenElement); }
                if (focus === 1) await page.locator('#lbMedia ' + sel).focus(); else await page.locator('#lbMedia ' + sel).click();
                t(await panik(), w + ': Umschalt+P wirkt nach „' + name + '“');
            }
            await open(); await page.locator('#lbMedia .gp-seek').click(); await page.waitForTimeout(50);
            t(await page.evaluate(() => document.activeElement.classList.contains('gp')), w + ': nach der Maus ist der Player fokussiert, nicht der Regler');
            await page.evaluate(() => { window._akt = 0; document.addEventListener('keydown', () => window._akt++, { capture: true }); });
            await page.keyboard.press('ArrowRight'); await page.keyboard.press('k'); t(await page.evaluate(() => window._akt) === 2, w + ': Player-Tasten zählen als Aktivität');
            await page.evaluate(() => { const g = document.createElement('div'); g.className = 'gn-lock'; document.body.append(g); });
            t(await page.evaluate(() => document.getElementById('lb').dispatchEvent(new CustomEvent('x')) && (document.querySelector('#lbMedia [data-gp=next]').click(), true)) && await page.locator('#lbMedia .gp').count() === 1, w + ': gesperrte Sitzung: kein Weiterblättern');
            await page.evaluate(() => document.querySelector('.gn-lock').remove());
            // zweiter Treffer nötig: Liste im Browser verlängern, dann meldet der Server „zu“
            await page.evaluate(() => { const l = document.querySelector('#results')._list; l.push(Object.assign({}, l[0], { id: 'zwei' })); });
            let gates = 0; await page.route('**/medien.php', r => /act=gate/.test(r.request().postData() || '') ? (gates++, gates === 1 ? r.fallback() : r.fulfill({ status: 403, json: { error: 'zu' } })) : r.fallback());
            await page.locator('#lbMedia .gp').hover(); await page.locator('#lbMedia [data-gp=next]').click();
            t(await page.waitForFunction(() => window._gp2 || (window._gp2 = document.querySelector('#lbSide').textContent.includes('probefilm') && document.querySelector('#lbMedia .gp')), null, { timeout: 4000 }).then(() => true, () => false) && gates === 1, w + ': Tor offen (echter Server) → weiter');
            await page.evaluate(() => { const l = document.querySelector('#results')._list; l.push(Object.assign({}, l[0], { id: 'drei' })); window._alt = 1; });
            await page.waitForTimeout(400); await page.locator('#lbMedia .gp').hover(); await page.locator('#lbMedia [data-gp=next]').click();
            t(await page.waitForFunction(() => !window._alt && document.querySelector('#lb') && document.querySelector('#lb').hidden, null, { timeout: 8000 }).then(() => true, () => false) && gates === 2, w + ': Tor zu → Großansicht weg, Seite neu');
            await page.unroute('**/medien.php');
            // Diashow: nach 2 Stunden ohne Eingabe hört auch sie auf und fragt den Server nicht mehr
            await open(); let g2 = 0; page.on('request', r => { if (/act=gate/.test(r.postData() || '')) g2++; });
            await page.evaluate(() => { const l = document.querySelector('#results')._list; l.push(Object.assign({}, l[0], { id: 'zwei' })); });
            await page.locator('#lbSide [data-a=slide]').click();
            await page.evaluate(() => { const n = Date.now; Date.now = () => n() + 7300000; const v = document.querySelector('#lbMedia video'); v.currentTime = v.duration - .3; v.play(); });
            t(await page.waitForFunction(() => /Schaust du noch/.test((document.querySelector('.ns-toast') || {}).textContent || ''), null, { timeout: 8000 }).then(() => true, () => false) && g2 === 0, w + ': Diashow fragt nach 2 Stunden ohne Eingabe nach');
            // SFW-Seite: Suche nachgestellt, zwei Treffer (Video + Bild)
            await page.goto(info.base + '/medien.php?modus=sfw');
            await page.route(/\/probe\.webm/, r => {
                const m = /bytes=(\d+)-(\d*)/.exec(r.request().headers().range || ''), a = m ? +m[1] : 0, b = m && m[2] ? +m[2] : data.length - 1;
                return r.fulfill({ status: m ? 206 : 200, headers: Object.assign({ 'Content-Type': 'video/webm', 'Accept-Ranges': 'bytes' }, m ? { 'Content-Range': 'bytes ' + a + '-' + b + '/' + data.length } : {}), body: data.subarray(a, b + 1) });
            });
            const px = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
            await page.route('**/medien.php', r => r.request().method() === 'POST' && /search/.test(r.request().postData() || '') ? r.fulfill({ json: { ok: true, more: false, posts: [
                { provider: 'e926', id: '1', page: 'https://example.org/1', video: true, ext: 'webm', v_preview: px, v_sample: px, v_url: '/probe.webm', tags: ['probe'], artists: [], w: 640, h: 360 },
                { provider: 'e926', id: '3', page: 'https://example.org/3', video: false, ext: 'gif', v_preview: px, v_sample: px, v_url: px, tags: [], artists: [], w: 1, h: 1 },
                { provider: 'e926', id: '4', page: 'https://example.org/4', video: true, ext: 'webm', v_preview: px, v_sample: px, v_url: '/probe.webm?2', tags: [], artists: [], w: 640, h: 360 },
                { provider: 'e926', id: '2', page: 'https://example.org/2', video: false, ext: 'gif', v_preview: px, v_sample: px, v_url: px, tags: [], artists: [], w: 1, h: 1 }] } }) : r.fallback());
            await page.evaluate(() => { const b = document.querySelector('[data-tab=search]'); if (b) b.click(); document.querySelector('#mdResults').closest('[data-pane]').querySelector('form').requestSubmit(); });
            await page.locator('#mdResults [data-i]').first().click();
            await check(page, w + ' SFW', '#mdLbMedia', '#mdLbSide');
            // Video zu Ende → nächstes Video (Bild dazwischen übersprungen), Vollbild/Ton/Tempo bleiben
            const side = () => page.locator('#mdLbSide h2').innerText();
            t(await page.locator('#mdLbMedia [data-gp=auto]').getAttribute('aria-pressed') === 'true', w + ': „Automatisch weiter“ ist an');
            await page.locator('#mdLbMedia [data-gp=full]').click(); await page.waitForFunction(() => document.fullscreenElement);
            await page.evaluate(() => { const v = document.querySelector('#mdLbMedia video'); v.currentTime = v.duration - .4; v.play(); });
            t(await page.waitForFunction(() => /#4/.test(document.querySelector('#mdLbSide h2').textContent), null, { timeout: 8000 }).then(() => true, () => false), w + ': am Ende kommt das nächste Video');
            t(await page.waitForFunction(() => { const v = document.querySelector('#mdLbMedia video'); return document.fullscreenElement && document.fullscreenElement.contains(v) && !v.paused && v.playbackRate === 1.5; }, null, { timeout: 8000 }).then(() => true, () => false), w + ': Vollbild und Tempo bleiben, spielt von selbst');
            await page.evaluate(() => document.exitFullscreen());
            t(await page.evaluate(() => { const d = document.getElementById('mdLb'); return d.dispatchEvent(new CustomEvent('gp-next', { cancelable: true })); }) && /#4/.test(await side()), w + ': kein weiteres Video → bleibt stehen');
            // 2 Stunden ohne Eingabe: nicht mehr von selbst weiter
            await page.keyboard.press('Home'); await page.locator('#mdLb .md-nav.prev').click(); await page.locator('#mdLb .md-nav.prev').click(); await page.waitForFunction(() => { const v = document.querySelector('#mdLbMedia .gp video'); return v && v.readyState >= 1; });
            await page.evaluate(() => { const n = Date.now; Date.now = () => n() + 7300000; const v = document.querySelector('#mdLbMedia video'); v.currentTime = v.duration - .3; v.play(); });
            t(await page.waitForFunction(() => /Schaust du noch/.test(document.querySelector('#mdLbMedia .gp-hint').textContent), null, { timeout: 8000 }).then(() => true, () => false) && /#1/.test(await side()), w + ': nach 2 Stunden ohne Eingabe: Nachfrage statt weiter');
            await page.locator('#mdLb .md-nav.next').click(); await page.locator('#mdLb .md-nav.next').click(); await page.waitForFunction(() => document.querySelector('#mdLbMedia .gp'));
            await page.locator('#mdLbMedia .gp').hover(); await page.locator('#mdLbMedia [data-gp=auto]').click();
            t(await page.evaluate(() => document.querySelector('#mdLbMedia video').loop), w + ': ausgeschaltet → Video wiederholt sich'); await page.locator('#mdLbMedia [data-gp=auto]').click();
            await page.locator('#mdLb .md-lbx').focus(); await page.keyboard.press('ArrowRight');
            t(await page.locator('#mdLbMedia .gp').count() === 0 && await page.locator('#mdLbMedia img').count() === 1, w + ': → außerhalb des Players blättert');
            const x = await page.evaluate(() => { const b = document.querySelector('#mdLb .md-lbx'), r = b.getBoundingClientRect(); return b.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)); });
            t(x, w + ': Schließen-Knopf frei sichtbar'); await page.locator('#mdLb .md-lbx').click(); t(await page.locator('#mdLb').isHidden(), w + ': … und schließt');
            t(errors.length === 0, w + ': keine Skriptfehler ' + errors.join(' | '));
            await ctx.close();
        }
    } finally { await browser.close(); srv.stdin.end(); fs.rmSync(dir, { recursive: true, force: true }); }
    console.log('\n' + (n - fails) + '/' + n + ' ok'); process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
