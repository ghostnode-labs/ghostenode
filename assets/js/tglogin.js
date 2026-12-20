// SPDX-License-Identifier: AGPL-3.0-only
// auth-telegram.php: Antwort von Telegram aus dem Fragment (#tgAuthResult=…) ins versteckte Feld legen, aus der Adresszeile entfernen
// und per POST (mit CSRF-Token der Sitzung) an den Server schicken. Geprüft wird nur serverseitig (inc/modules/tglogin.php).
// Eigenes Skript – telegram-widget.js wird bewusst nicht geladen.
(function () {
    'use strict';
    var form = document.getElementById('tglForm'), r = document.getElementById('tglR');
    if (!form || !r) return;
    var m = /(?:^#|&)tgAuthResult=([A-Za-z0-9+\/_=-]{1,4096})(?:&|$)/.exec(location.hash || '');
    try { history.replaceState(null, '', location.pathname); } catch (e) { /* alter Browser */ }
    if (!m) {
        var w = document.getElementById('tglWait'), miss = document.getElementById('tglMiss');
        if (w) w.hidden = true;
        if (miss) miss.hidden = false;
        return;
    }
    r.value = m[1];
    form.submit();
})();
