// SPDX-License-Identifier: AGPL-3.0-only
// Service Worker ohne Browser: ein Worker (sw.js) mit Push und Klick, Klickziele nur auf der eigenen Seite, nexus-sw.js verweist nur dorthin,
// nur sw.js wird angemeldet.   node tools/tests/sw_push_test.js   (Browser-Nachweis: tools/tests/sw_push_browser.js)
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const root = path.join(__dirname, '..', '..');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
let fails = 0, n = 0;
const t = (ok, name) => { n++; console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) fails++; };

function load(file, windows) {
    const h = {}, shown = [], opened = [];
    const self = { addEventListener: (k, f) => { (h[k] = h[k] || []).push(f); }, location: new URL('https://example.test/sub/' + file),
        registration: { scope: 'https://example.test/sub/', showNotification: (title, o) => { shown.push([title, o]); return Promise.resolve(); } },
        clients: { claim: () => Promise.resolve(), matchAll: () => Promise.resolve(windows || []), openWindow: u => { opened.push(u); return Promise.resolve(); } },
        skipWaiting: () => Promise.resolve() };
    const ctx = vm.createContext({ self, URL, location: self.location, caches: {}, fetch: () => Promise.reject(new Error('kein Netz')),
        importScripts: (...a) => a.forEach(x => vm.runInContext(read(x.split('?')[0]), ctx)) });
    vm.runInContext(read(file), ctx);
    const fire = async (k, e) => { const w = []; e.waitUntil = p => w.push(p); for (const f of h[k] || []) f(e); await Promise.all(w); };
    return { h, shown, opened, fire };
}
const click = async (w, url) => { let closed = false; await w.fire('notificationclick', { notification: { data: { url }, close: () => { closed = true; } } }); return closed; };

(async () => {
    for (const file of ['sw.js', 'nexus-sw.js']) {
        const w = load(file);
        t((w.h.push || []).length === 1 && (w.h.notificationclick || []).length === 1, file + ': genau ein Push- und ein Klick-Handler');
        await w.fire('push', { data: { json: () => ({ title: 'Probe', body: 'da', tag: 'x', url: 'nexus.php' }) } });
        t(w.shown.length === 1 && w.shown[0][0] === 'Probe' && w.shown[0][1].body === 'da' && w.shown[0][1].data.url === 'nexus.php', file + ': Push zeigt die Meldung');
        await w.fire('push', { data: { json: () => { throw new Error('x'); }, text: () => 'nur Text' } });
        t(w.shown.length === 2 && w.shown[1][1].body === 'nur Text', file + ': Klartext statt JSON wird angezeigt');
        await w.fire('push', { data: null });
        t(w.shown.length === 3, file + ': leere Meldung zeigt trotzdem eine Benachrichtigung');
        await click(w, 'postfach.php?x=1#a');
        t(w.opened[0] === 'https://example.test/sub/postfach.php?x=1#a', file + ': Klick öffnet die eigene Adresse');
        for (const bad of ['https://boese.test/x', '//boese.test/x', 'javascript:alert(1)', 'data:text/html,x', 'http://example.test/sub/x', '/anderer-ordner', 'https://example.test.boese.test/sub/', '\\\\boese.test\\x', undefined]) {
            w.opened.length = 0;
            await click(w, bad);
            t(w.opened.length === 1 && w.opened[0] === 'https://example.test/sub/nexus.php', file + ': fremdes Ziel ' + JSON.stringify(bad) + ' → nexus.php');
        }
        let focused = 0;
        const w2 = load(file, [{ url: 'https://example.test/sub/nexus.php#tab', focus: () => { focused++; return Promise.resolve(); } }]);
        await click(w2, 'nexus.php');
        t(focused === 1 && w2.opened.length === 0, file + ': offenes Fenster wird nach vorn geholt');
    }
    // GhostSky schon offen: die Seite bekommt Bescheid; andere Meldungen bleiben wie bisher
    const got = [];
    const win = url => ({ url, focus: () => Promise.resolve(), postMessage: m => got.push(m) });
    await click(load('sw.js', [win('https://example.test/sub/ghostsky.php')]), 'ghostsky.php#mitteilungen');
    t(got.length === 1 && got[0].gsw === 'mitteilungen', 'offene GhostSky-Seite wechselt zu den Mitteilungen');
    got.length = 0;
    await click(load('sw.js', [win('https://example.test/sub/nexus.php')]), 'nexus.php#mitteilungen');
    await click(load('sw.js', [win('https://example.test/sub/postfach.php')]), 'postfach.php');
    const o = load('sw.js', [win('https://example.test/sub/ghostsky.php')]);
    await click(o, 'https://boese.test/ghostsky.php#mitteilungen');
    t(got.length === 0 && o.opened[0] === 'https://example.test/sub/nexus.php', 'andere Arten und fremde Herkunft: unverändert');
    const js = read('assets/js/nexus.js'), nav = read('inc/core/sitenav.php');
    t(!js.includes('nexus-sw.js') && js.includes("serviceWorker.register('sw.js')") && nav.includes('serviceWorker.register("sw.js")'), 'angemeldet wird überall nur sw.js');
    t(!read('nexus-sw.js').includes('addEventListener'), 'nexus-sw.js ist nur noch ein Verweis');
    // Abmelden: die Startseite lädt abgemeldet.js nur für Gäste mit der Kennung, das beendet das Abo dieses Browsers
    let ended = 0, addr = '';
    const sub = { unsubscribe: () => { ended++; return Promise.resolve(true); } };
    vm.runInNewContext(read('assets/js/abgemeldet.js'), { navigator: { serviceWorker: { getRegistration: () => Promise.resolve({ pushManager: { getSubscription: () => Promise.resolve(sub) } }) } }, location: { pathname: '/index.php' }, history: { replaceState: (a, b, u) => { addr = u; } } });
    await new Promise(x => setTimeout(x, 20));
    t(ended === 1 && addr === '/index.php', 'nach dem Abmelden endet das Push-Abo dieses Browsers');
    t(read('admin.php').includes("Location: index.php?abgemeldet=1") && /\$user === null && isset\(\$_GET\['abgemeldet'\]\)\)[^\n]*abgemeldet\.js/.test(read('index.php')), '… nur nach dem Abmelden und nur für Gäste');
    console.log('\n' + (n - fails) + '/' + n + ' ok');
    process.exit(fails ? 1 : 0);
})();
