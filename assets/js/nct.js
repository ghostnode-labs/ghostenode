// SPDX-License-Identifier: AGPL-3.0-only
// Zentrale → Server → ☁️ Nextcloud → Werkzeuge: blendet je gewählter Aufgabe nur die nötigen Felder ein (data-nct-need an der Option).
// Ohne Skript bleiben alle Felder sichtbar; geprüft wird ohnehin auf dem Server (Webseite, Root-Agent, Root-Script). Eigene Umsetzung.
(function () {
    'use strict';
    function apply(form) {
        var sel = form.querySelector('select[name="tool"]');
        if (!sel) return;
        var opt = sel.options[sel.selectedIndex];
        var need = ((opt && opt.getAttribute('data-nct-need')) || '').split(',').filter(Boolean);
        form.querySelectorAll('[data-nct-f]').forEach(function (l) {
            var f = l.getAttribute('data-nct-f');
            if (f === 'otp') return;   // Server-Code gilt für jede Aufgabe
            var on = need.indexOf(f) !== -1;
            l.hidden = !on;
            l.querySelectorAll('input,select').forEach(function (i) { i.disabled = !on; });
        });
    }
    document.querySelectorAll('form[data-nct-form]').forEach(function (form) {
        var sel = form.querySelector('select[name="tool"]');
        if (sel) sel.addEventListener('change', function () { apply(form); });
        apply(form);
    });
})();
