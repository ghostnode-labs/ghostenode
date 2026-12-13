// SPDX-License-Identifier: AGPL-3.0-only
// passwort-neu.php: Token aus dem Fragment (#t=…) ins versteckte Feld legen und sofort aus der Adresszeile/Verlauf entfernen.
// Das Fragment geht nie an den Server (kein Zugriffs-Log, kein Referer); übertragen wird es nur per POST.
(function () {
    'use strict';
    var f = document.getElementById('pwnT');
    if (!f) return;
    var m = /^#t=([A-Za-z0-9_-]{43})$/.exec(location.hash || '');
    if (m) {
        f.value = m[1];
        try { history.replaceState(null, '', location.pathname); } catch (e) { location.hash = ''; }
    }
    var miss = document.getElementById('pwnMiss');
    if (miss) miss.hidden = f.value !== '';
    var p = document.getElementById('pwnP');
    if (p && f.value !== '') p.focus();
})();
