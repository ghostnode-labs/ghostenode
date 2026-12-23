// SPDX-License-Identifier: AGPL-3.0-only
// Browser-Test des Auswahlfelds mit Bildern (assets/js/bild-auswahl.js): Maus, Tastatur, ARIA, Lage, Änderungen durch Skripte, ohne JS.
//   NODE_PATH=$(npm root -g) node tools/tests/bild_auswahl_test.js     (Playwright + Chromium, kein Netz)
'use strict';
const fs = require('fs'), path = require('path');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '../..');
const css = fs.readFileSync(path.join(root, 'assets/css/bild-auswahl.css'), 'utf8');
const js = fs.readFileSync(path.join(root, 'assets/js/bild-auswahl.js'), 'utf8');
let fails = 0, n = 0;
function t(ok, name) { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; }
const img = m => 'data:image/svg+xml;base64,' + fs.readFileSync(path.join(root, 'assets/img/pages/' + m + '.svg')).toString('base64');
const namen = ['Alpha', 'Beta', 'Berta', 'Gamma', 'Delta', 'Echo', 'Foxtrott', 'Golf', 'Hotel', 'India', 'Juliett', 'Kilo', 'Lima', 'Mike', 'November'];
const html = '<!DOCTYPE html><meta charset=utf8><meta name=viewport content="width=device-width, initial-scale=1"><style>:root{--bg-color:#040609;--text-main:#e2e8f0;--border-color:#2a6a73;--accent-cyan:#38d5e6;--accent-gold:#f3c262;--panel-hover:#121c2a}body{margin:20px;font:16px sans-serif;background:#040609;color:#e2e8f0}' + css + '</style>'
    + '<form id="f"><label class="l"><span>Quelle</span><select name="p" id="s" data-bild-auswahl></select></label><button type="button" id="danach">danach</button></form><div id="aussen" style="height:40px">außen</div><div id="luft" style="height:1500px"></div>';

(async () => {
    const b = await chromium.launch();
    const p = await b.newPage({ viewport: { width: 700, height: 600 } });
    const fehler = [];
    p.on('pageerror', e => fehler.push(e.message));
    await p.setContent(html);
    await p.addScriptTag({ content: js });
    // Optionen und Wert erst danach – wie bei medien.js
    await p.evaluate(([namen, bilder]) => {
        const s = document.getElementById('s');
        window.ereignisse = [];
        s.addEventListener('change', () => window.ereignisse.push(s.value));
        s.innerHTML = namen.map((x, i) => '<option value="' + x.toLowerCase() + '" data-bild="' + bilder[i % bilder.length] + '">' + x + '</option>').join('');
        s.value = 'beta';
    }, [namen, ['q-pfote', 'q-wappen', 'q-pinsel'].map(img)]);
    const knopf = p.locator('.ba-knopf'), liste = p.locator('.ba-liste');
    const zustand = () => p.evaluate(() => {
        const l = document.querySelector('.ba-liste'), k = document.querySelector('.ba-knopf'), a = document.getElementById(l.getAttribute('aria-activedescendant') || 'nix');
        return { offen: !l.hidden, expanded: k.getAttribute('aria-expanded'), aktiv: a && a.textContent, wert: document.getElementById('s').value, fokus: document.activeElement === k ? 'knopf' : document.activeElement === l ? 'liste' : document.activeElement.id, text: k.querySelector('.ba-wert').textContent };
    });
    let z = await zustand();
    t(z.text === 'Beta' && z.wert === 'beta', 'Knopf zeigt den vom Skript gesetzten Wert');
    t(await p.locator('.ba-wert img').count() === 1 && await liste.locator('[role=option] img').count() === namen.length, 'Bild im Knopf und in jedem Eintrag');
    t(await knopf.getAttribute('role') === 'combobox' && await knopf.getAttribute('aria-haspopup') === 'listbox' && await knopf.getAttribute('aria-label') === 'Quelle'
        && await liste.getAttribute('role') === 'listbox' && await knopf.getAttribute('aria-controls') === await liste.getAttribute('id'), 'ARIA-Rollen, Name und Verbindung');
    t(await p.locator('#s').getAttribute('aria-hidden') === 'true' && (await p.locator('#s').boundingBox()).width <= 2, 'select bleibt im Formular, unsichtbar');
    t((await knopf.boundingBox()).height >= 28, 'Knopf mindestens 28 px hoch');

    await knopf.click();
    z = await zustand();
    t(z.offen && z.expanded === 'true' && z.fokus === 'liste' && z.aktiv === 'Beta', 'Klick öffnet, Fokus in der Liste, Auswahl aktiv');
    t(await liste.locator('[aria-selected=true]').count() === 1 && (await liste.locator('[role=option]').first().boundingBox()).height >= 28, 'genau ein Eintrag gewählt, Einträge ≥ 28 px');
    t(await liste.evaluate(l => l.scrollHeight > l.clientHeight && l.getBoundingClientRect().bottom <= innerHeight && l.dataset.richtung === 'unten'), 'lange Liste scrollt, bleibt im Fenster, öffnet nach unten');
    await p.keyboard.press('ArrowDown'); t((await zustand()).aktiv === 'Berta', 'Pfeil runter');
    await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp'); await p.keyboard.press('ArrowUp'); t((await zustand()).aktiv === 'Alpha', 'Pfeil hoch hält am Anfang');
    await p.keyboard.press('End'); z = await zustand(); t(z.aktiv === 'November' && await liste.evaluate(l => l.scrollTop > 0), 'Ende springt und scrollt');
    await p.keyboard.press('Home'); t((await zustand()).aktiv === 'Alpha', 'Pos1');
    await p.keyboard.type('g'); t((await zustand()).aktiv === 'Gamma', 'Tippen springt');
    await p.keyboard.type('g'); t((await zustand()).aktiv === 'Golf', 'gleicher Buchstabe blättert');
    await p.waitForTimeout(700); await p.keyboard.type('ber'); t((await zustand()).aktiv === 'Berta', 'mehrere Buchstaben');
    await p.keyboard.press('Escape'); z = await zustand();
    t(!z.offen && z.fokus === 'knopf' && z.wert === 'beta' && z.expanded === 'false', 'Esc schließt ohne Änderung, Fokus zurück');
    await p.keyboard.press('ArrowDown'); await p.keyboard.press('ArrowDown'); await p.keyboard.press('Enter');
    z = await zustand();
    t(!z.offen && z.fokus === 'knopf' && z.wert === 'berta' && z.text === 'Berta', 'Enter wählt, Fokus zurück');
    t(JSON.stringify(await p.evaluate(() => window.ereignisse)) === '["berta"]', 'genau ein change am select');
    t(await p.evaluate(() => new FormData(document.getElementById('f')).get('p')) === 'berta', 'Formular sendet den Wert');
    await knopf.click(); await liste.locator('text=Echo').click();
    t((await zustand()).wert === 'echo' && (await p.evaluate(() => window.ereignisse.length)) === 2, 'Klick auf Eintrag wählt');
    await knopf.click(); await p.locator('#aussen').click();
    z = await zustand(); t(!z.offen && z.wert === 'echo', 'Klick außerhalb schließt');
    await knopf.click(); await p.keyboard.press('Tab');
    z = await zustand(); t(!z.offen && z.fokus === 'danach', 'Tab schließt und geht weiter');
    await p.locator('label.l > span').first().click(); t((await zustand()).fokus === 'knopf', 'Klick auf die Beschriftung fokussiert den Knopf');
    await p.evaluate(() => { document.getElementById('s').selectedIndex = 0; }); t((await zustand()).text === 'Alpha', 'selectedIndex aus Skript wird übernommen');
    await p.evaluate(() => { document.getElementById('s').disabled = true; }); await p.waitForTimeout(20); t(await knopf.isDisabled(), 'gesperrtes select sperrt den Knopf');
    await p.evaluate(() => { document.getElementById('s').disabled = false; });
    // unten am Fensterrand: nach oben
    await p.evaluate(() => { const f = document.getElementById('f'); f.style.marginTop = '900px'; window.scrollTo(0, 0); f.scrollIntoView({ block: 'end' }); });
    await knopf.click();
    t(await liste.evaluate(l => { const k = document.querySelector('.ba-knopf').getBoundingClientRect(), r = l.getBoundingClientRect(); return l.dataset.richtung === 'oben' && r.bottom <= k.top && r.top >= 0; }), 'am unteren Rand öffnet die Liste nach oben');
    await p.keyboard.press('Escape');

    const touch = await b.newPage({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });
    await touch.setContent(html); await touch.addScriptTag({ content: js });
    await touch.evaluate(() => { document.getElementById('s').innerHTML = '<option value="a">Alpha</option><option value="b">Beta</option>'; });
    await touch.locator('.ba-knopf').tap();
    t((await touch.locator('.ba-knopf').boundingBox()).height >= 44 && (await touch.locator('[role=option]').first().boundingBox()).height >= 44, 'Touch: Ziele ≥ 44 px');
    t(await touch.locator('.ba-liste').evaluate(l => { const r = l.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; }), 'schmales Fenster: Liste bleibt im Bild');

    const ohne = await b.newPage({ javaScriptEnabled: false });
    await ohne.setContent(html.replace('data-bild-auswahl></select>', 'data-bild-auswahl><option value="a">Alpha</option></select>'));
    t(await ohne.locator('#s').isVisible() && await ohne.locator('.ba').count() === 0, 'ohne JavaScript bleibt das select nutzbar');
    t(!fehler.length, 'keine Skriptfehler ' + fehler.join(' | '));
    await b.close();
    console.log(fails ? '\n✖ ' + fails + ' von ' + n + ' fehlgeschlagen' : '\n✔ ' + n + ' Tests bestanden');
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
