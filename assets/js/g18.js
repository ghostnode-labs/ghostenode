/* SPDX-License-Identifier: AGPL-3.0-only */
/* 🔞 Ghost18 (g18.php) – kleine Helfer ohne Inline-Code (strenge CSP): Seitenleiste auf dem Handy auf-/zuklappen, Texte der Besitzerin
   (Deutsch/Englisch nach der Sprachwahl der Seite: localStorage „gnLang“), Auftrag kopieren. Keine Inhalte im Browser-Speicher. */
(function () {
    'use strict';
    var shell = document.getElementById('g18Shell'), tog = document.getElementById('g18SideToggle');
    if (shell && tog) tog.addEventListener('click', function () { var o = shell.classList.toggle('side-open'); tog.setAttribute('aria-expanded', o ? 'true' : 'false'); });
    var lang = 'de';
    try { lang = localStorage.getItem('gnLang') === 'en' ? 'en' : 'de'; } catch (e) { lang = 'de'; }
    if (lang === 'en') document.querySelectorAll('[data-g18-lang]').forEach(function (el) { el.hidden = el.getAttribute('data-g18-lang') !== 'en'; });
    document.querySelectorAll('[data-g18-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = document.getElementById(b.getAttribute('data-g18-copy')); if (!t) return;
            t.select();
            var done = function () { b.textContent = '✔ Kopiert'; };
            if (navigator.clipboard) navigator.clipboard.writeText(t.value).then(done, function () { try { document.execCommand('copy'); done(); } catch (e) { /* leer */ } });
            else { try { document.execCommand('copy'); done(); } catch (e) { /* leer */ } }
        });
    });
}());
