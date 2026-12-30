// SPDX-License-Identifier: AGPL-3.0-only
/* Persönliche Seite, Texte bearbeiten: Höhe der Felder, Zeichenzähler, „geändert“, Vorgabe ohne Neuladen und Warnung beim Verlassen.
   Alles nur Komfort – das Formular funktioniert auch ohne JavaScript. */
(function () {
    'use strict';
    var d = document, form = d.querySelector('.lo-editor'), offen = !!d.querySelector('[data-ungespeichert]'), absenden = false;
    var felder = form ? Array.prototype.slice.call(form.querySelectorAll('textarea')) : [];
    function glatt(f) {
        var v = f.value.replace(/\r\n?/g, '\n');
        return (f.hasAttribute('data-einzeilig') ? v.replace(/\s+/g, ' ') : v.replace(/ +$/gm, '').replace(/\n{3,}/g, '\n\n')).trim();
    }
    var anfang = felder.map(function (f) { return f.value; });
    function hoehe(f) {
        if (window.CSS && CSS.supports('field-sizing', 'content')) return;
        f.style.height = 'auto';
        f.style.height = (f.scrollHeight + 2) + 'px';
    }
    function stand(f) {
        var kasten = f.closest('.lo-feld'), max = +form.getAttribute('data-max'), n = Array.from(glatt(f)).length;
        var neu = glatt(f) !== f.getAttribute('data-vorgabe').trim(), z = kasten.querySelector('.lo-zaehler');
        kasten.classList.toggle('lo-geaendert', neu);
        kasten.querySelector('.lo-marke-neu').hidden = !neu;
        kasten.querySelector('.lo-zurueck').hidden = !neu;
        z.hidden = false;
        z.textContent = n + ' / ' + max + ' Zeichen' + (n > max ? ' – zu lang' : '');
        z.classList.toggle('lo-zuviel', n > max);
    }
    felder.forEach(function (f) {
        hoehe(f);
        stand(f);
        f.addEventListener('input', function () { hoehe(f); stand(f); });
    });
    if (form) form.addEventListener('click', function (e) {
        var knopf = e.target.closest('button[name="vorgabe"]');
        if (!knopf) return;
        e.preventDefault();
        var f = knopf.closest('.lo-feld').querySelector('textarea');
        f.value = f.getAttribute('data-vorgabe');
        hoehe(f);
        stand(f);
        f.focus();
    });
    d.addEventListener('submit', function (e) { if (!e.defaultPrevented) absenden = true; });
    window.addEventListener('pageshow', function () { absenden = false; });
    window.addEventListener('beforeunload', function (e) {
        if (absenden) return;
        if (offen || felder.some(function (f, i) { return f.value !== anfang[i]; })) { e.preventDefault(); e.returnValue = ''; }
    });
})();
