// SPDX-License-Identifier: AGPL-3.0-only
// Gast-Ansicht in EN/FR/JA (Playwright/Chromium, Wegwerf-Daten): sichtbare Texte, title, aria-label, alt, placeholder und der Seitentitel –
// kein deutscher Rest, Titel werden übersetzt und auf Deutsch wiederhergestellt, Inhalte von Menschen im Titel bleiben.
// Ausgenommen: data-no-i18n, Inhalte, die Einträge der Lizenz-Liste (Rechtstext), auf Datenschutz/Impressum alles außer Rahmen und Navigation.
//   node tools/tests/site_gast_browser.js [--alle]     (--alle listet jeden unveränderten Text zum Durchsehen, auch Eigennamen)
'use strict';
const { spawn } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');

const ALL = process.argv.includes('--alle');
const PAGES = ['index.php', 'admin.php', 'admin.php?signup=1', 'admin.php?invite=-', 'downloads.php', 'community.php', 'ghostsearch.php', 'live.php', 'gamehub.php',
    'status.php', 'hilfe.php', 'feedback.php', 'impressum.php', 'regeln.php', 'transparenz.php', 'infrastruktur.php', 'lizenzen.php', 'datenschutz.php'];
// wahrscheinlich deutsch: Umlaut/ß, Funktionswörter, typische Endungen (Eigennamen und Technik-Begriffe fallen nicht darunter)
const GERMAN = /[äöüÄÖÜß]|(^|[^\p{L}])(und|oder|der|die|das|den|dem|ein|eine|mit|für|von|vom|zum|zur|auf|bei|nicht|kein|ist|sind|wird|dein|deine|du|wir|nur|auch|wie|wenn|mehr|zurück|eigener|freie)([^\p{L}]|$)|\p{L}{4,}(ung|ungen|keit|heit|lich|schaft)(?!\p{L})/iu;
const TITLES = {   // Seite → Titel je Sprache
    'index.php': ['GhostNode · Community & free services', 'GhostNode · Communauté et services libres', 'GhostNode · コミュニティと自由なサービス'],
    'admin.php': ['Hub · GhostNode', 'Centre · GhostNode', 'センター · GhostNode'],
    'lizenzen.php': ['Sources & licences · GhostNode', 'Sources et licences · GhostNode', '出典とライセンス · GhostNode'],
};
let fails = 0, n = 0;
const t = (ok, name) => { n++; if (!ok) fails++; if (!ok || !ALL) console.log((ok ? 'ok   ' : 'FAIL ') + name); };

const collect = () => {
    const SKIP = 'script, style, noscript, textarea, code, pre, [contenteditable], [data-no-i18n], .user-content, .cm-post, .md, .lz-card';
    const legal = /impressum|datenschutz/.test(location.pathname), out = [];
    const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT); let node;
    while ((node = w.nextNode())) {
        const el = node.nodeType === 3 ? node.parentElement : node;
        if (el.closest(SKIP) || (legal && !el.closest('nav, header, footer, .gn-nav'))) continue;
        if (node.nodeType === 3) { const s = node.nodeValue.trim().replace(/\s+/g, ' '); if (/\p{L}{2}/u.test(s)) out.push(['text', s]); }
        else for (const a of ['title', 'aria-label', 'alt', 'placeholder']) { const v = node.getAttribute(a); if (v && /\p{L}{2}/u.test(v)) out.push([a, v.trim()]); }
    }
    return out;
};

(async () => {
    const srv = spawn('php', [path.join(__dirname, 'site_gast_browser_server.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
    const info = JSON.parse(await new Promise(res => srv.stdout.once('data', d => res(String(d).split('\n')[0]))));
    const browser = await chromium.launch();
    try {
        for (const p of PAGES) {
            const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: 'de' });
            const page = await ctx.newPage(), errors = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.goto(info.base + '/' + p);
            await page.waitForFunction(() => window.GnI18n);
            const titleDe = await page.title();
            const de = new Set((await page.evaluate(collect)).map(x => x.join('\t')));
            for (const [i, lang] of ['en', 'fr', 'ja'].entries()) {
                await page.evaluate(l => window.GnI18n.set(l), lang);
                await page.waitForTimeout(80);
                const rest = [...new Set((await page.evaluate(collect)).filter(x => de.has(x.join('\t')) && (ALL || GERMAN.test(x[1]))).map(x => x[0] + ': ' + x[1]))]
                    // Sprachnamen und deutsche Eigennamen in Beispielen
                    .filter(s => ALL || !/Freund[*:_·I]|Deutsch, English|Français/.test(s));
                if (ALL) rest.forEach(s => console.log(`${lang} ${p} | ${s}`));
                else t(!rest.length, `${p} ${lang}: kein deutscher Rest` + (rest.length ? ' – ' + rest.slice(0, 8).join(' | ') : ''));
                if (TITLES[p]) t(await page.title() === TITLES[p][i], `${p} ${lang}: Seitentitel ${await page.title()}`);
            }
            await page.evaluate(() => window.GnI18n.set('de'));
            t(await page.title() === titleDe, `${p}: Titel auf Deutsch wiederhergestellt`);
            if (p === 'index.php') {
                await page.evaluate(() => { document.title = 'Sommerfest für alle · Downloads · GhostNode'; window.GnI18n.set('ja'); });
                await page.waitForTimeout(80);
                t((await page.title()).startsWith('Sommerfest für alle · '), 'Inhalte vor dem Seitennamen bleiben im Titel');
            }
            t(!errors.length, `${p}: keine Skriptfehler ${errors.join(' | ')}`);
            await ctx.close();
        }
    } finally { await browser.close(); srv.stdin.end(); }
    console.log(fails ? `\n✖ ${fails} von ${n} fehlgeschlagen` : `\n✔ ${n} Prüfungen bestanden`);
    process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
