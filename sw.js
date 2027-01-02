/* GhostNode – der EINE Service Worker (6.6): Offline-Hinweis, Grundgestaltung im Zwischenspeicher und Push-Benachrichtigungen.
 * Je Ordner (Scope) gibt es nur eine Anmeldung: alles, was die Seite braucht, steht deshalb hier (nexus-sw.js verweist nur noch hierher).
 * Seiten mit persönlichen Daten werden NIE gespeichert (🔞 g18* nicht einmal abgefangen); alles andere kommt immer frisch aus dem Netz. */
const CACHE = 'gn-shell-v1';
const SHELL = ['offline.php', 'assets/css/hud.css', 'assets/img/pwa-192.png'];
self.addEventListener('install', e => { e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(k => Promise.all(k.filter(x => x !== CACHE).map(x => caches.delete(x)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', e => {
    const r = e.request;
    const u = new URL(r.url);
    if (r.method !== 'GET' || u.origin !== location.origin) return;
    // 🔞 Ghost18 (g18.php, später g18api.php): nie anfassen – kein Zwischenspeicher, kein Offline-Ersatz, immer direkt vom Server (no-store)
    if (/\/g18[^/]*$/.test(u.pathname)) return;
    if (r.mode === 'navigate') { e.respondWith(fetch(r).catch(() => caches.match('offline.php'))); return; }
    if (SHELL.some(s => r.url.endsWith(s))) e.respondWith(caches.match(r).then(m => m || fetch(r)));
});

// 🔔 Web-Push (inc/core/webpush.php) – nichts wird dabei zwischengespeichert
self.addEventListener('push', e => {
    let d = {};
    try { d = e.data ? e.data.json() : {}; } catch (x) { d = { title: 'VRC Nexus', body: e.data ? e.data.text() : '' }; }
    if (!d || typeof d !== 'object') d = {};
    e.waitUntil(self.registration.showNotification(d.title || 'VRC Nexus', {
        body: d.body || '', tag: d.tag || undefined, renotify: !!d.tag, icon: 'assets/img/nexus-push.png', badge: 'assets/img/nexus-push.png',
        data: { url: d.url || 'nexus.php' },
    }));
});
/** Klickziel: nur Adressen der eigenen Webseite (gleicher Ursprung, unterhalb des eigenen Ordners), sonst die Startseite der App */
function ownUrl(v) {
    const scope = self.registration.scope;
    try { const u = new URL(String(v || 'nexus.php'), scope); if (u.origin === new URL(scope).origin && u.href.startsWith(scope)) return u.href; } catch (x) { /* keine Adresse */ }
    return new URL('nexus.php', scope).href;
}
self.addEventListener('notificationclick', e => {
    e.notification.close();
    const url = ownUrl(e.notification.data && e.notification.data.url);
    e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
        for (const c of list) if (c.url.split('#')[0] === url.split('#')[0] && 'focus' in c) {
            // GhostSky ist schon offen: die Seite selbst zu den Mitteilungen wechseln lassen (die Adresse allein ändert sich beim Nach-vorn-Holen nicht)
            if (/\/ghostsky\.php#mitteilungen$/.test(url) && c.postMessage) c.postMessage({ gsw: 'mitteilungen' });
            return c.focus();
        }
        return self.clients.openWindow(url);
    }));
});
