// SPDX-License-Identifier: AGPL-3.0-only
/*
 * 🔞 18+-Auszeit (Kinderschutz bei Inaktivität, Besitzerin 2026-12-19) – Gegenstück zu inc/modules/auszeit18.php und auszeit18.php.
 * Eigene Umsetzung (Muster: assets/js/lock.js). Läuft nur auf 18+-Seiten mit eingeschalteter Auszeit; Einstellungen aus data-Attributen
 * des <script>-Tags (kein Inline-Skript).
 * - Aktivität = echte Interaktion (Klicken, Mausrad, Tastatur, Touch; nur isTrusted, nur sichtbarer Tab). Nur dann meldet das Skript „Ich bin aktiv“ an den Server
 *   (POST + CSRF, höchstens einmal je Minute). Ohne Interaktion wird NIE etwas gemeldet.
 * - Alle Tabs dieses Browsers teilen die letzte Aktivität (localStorage) und die Sperre (BroadcastChannel / storage-Ereignis).
 * - Abgelaufen: Inhalt sofort verbergen, Tresor-Schlüssel verwerfen (G18Tresor.lock bzw. Sperr-Marker), Server sperren, zur Startseite
 *   (location.replace – „Zurück“ landet nicht wieder auf der Seite; der Server lässt ohnehin nichts mehr durch).
 * - Keine Animationen (reduzierte Bewegung braucht hier nichts Eigenes).
 */
(function () {
    'use strict';
    if (window.__gnAz18) return;
    window.__gnAz18 = true;
    var tag = document.currentScript || document.querySelector('script[data-az18]');
    if (!tag) return;
    var min = parseInt(tag.getAttribute('data-min'), 10) || 0;
    if (min < 30) return;
    var span = min * 60000;
    var left = parseInt(tag.getAttribute('data-left'), 10);
    var csrf = tag.getAttribute('data-csrf') || '';
    var KEY = 'gn-az18-act', CH = 'gn-az18';
    var lastLocal = Date.now() - (isNaN(left) ? 0 : Math.max(0, span - left * 1000));
    var lastPing = 0, timer = null, gone = false;

    function shared() { try { return +localStorage.getItem(KEY) || 0; } catch (e) { return 0; } }
    function last() { return Math.max(lastLocal, shared()); }

    var bc = null;
    try { bc = new BroadcastChannel(CH); } catch (e) { bc = null; }
    function tell(t) { try { if (bc) bc.postMessage({ t: t }); } catch (e) { /* egal */ } }
    try { if (bc) bc.onmessage = function (ev) { if (ev && ev.data && ev.data.t === 'lock') expire(false); }; } catch (e) { /* egal */ }
    try { window.addEventListener('storage', function (ev) { if (ev.key === CH + '-lock' && ev.newValue) expire(false); }); } catch (e) { /* egal */ }

    function post(a, keep) {
        return fetch('auszeit18.php?a=' + a, { method: 'POST', credentials: 'same-origin', cache: 'no-store', keepalive: !!keep,
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrf } });
    }
    function expire(report) {
        if (gone) return;
        gone = true;
        clearTimeout(timer);
        try { document.documentElement.style.visibility = 'hidden'; } catch (e) { /* egal */ }
        try { if (window.G18Tresor && typeof window.G18Tresor.lock === 'function') window.G18Tresor.lock('auszeit'); } catch (e) { /* egal */ }
        try { var o = +localStorage.getItem('g18v_locked') || 0; localStorage.setItem('g18v_locked', String(Math.max(o, Date.now()))); } catch (e) { /* privat/gesperrt */ }
        if (report) {
            tell('lock');
            try { localStorage.setItem(CH + '-lock', String(Date.now())); } catch (e) { /* egal */ }
            try { post('lock', true).catch(function () { /* Server sperrt beim nächsten Aufruf selbst */ }); } catch (e) { /* egal */ }
        }
        location.replace('index.php');
    }
    function plan() {
        clearTimeout(timer);
        var wait = last() + span - Date.now();
        if (wait <= 0) { expire(true); return; }
        timer = setTimeout(plan, Math.min(wait + 250, 60000));
    }
    function ping() {
        lastPing = Date.now();
        post('ping').then(function (r) {
            if (r.status === 403) return r.json().then(function (j) { if (j && j.locked) expire(false); }, function () { /* egal */ });
        }).catch(function () { /* offline: Server misst selbst */ });
    }
    function activity(ev) {
        if (gone) return;
        if (ev && ev.isTrusted === false) return;   // nur echte Eingaben (keine von Skripten ausgelösten Ereignisse)
        if (document.hidden) return;
        var now = Date.now();
        if (now - last() >= span) { expire(true); return; }   // schon abgelaufen (Tab im Hintergrund): keine Verlängerung
        lastLocal = now;
        try { localStorage.setItem(KEY, String(now)); } catch (e) { /* egal */ }
        if (now - lastPing >= 60000) ping();
        plan();
    }
    // kein „scroll“/„input“: die feuern auch ohne Menschen (nachladende Bilder, Skripte, Autovervollständigen)
    ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(function (n) {
        document.addEventListener(n, activity, { passive: true, capture: true });
    });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) plan(); });
    window.addEventListener('pageshow', function (ev) { if (ev.persisted) location.reload(); });   // aus dem Zurück-Speicher: Server entscheidet neu
    if (tag.getAttribute('data-locked') === '1') { expire(false); return; }
    plan();
})();
