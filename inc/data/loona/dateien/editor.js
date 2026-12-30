// SPDX-License-Identifier: AGPL-3.0-only
/* Persönliche Seite, Texte bearbeiten: Höhe der Felder, Zeichenzähler, „geändert“, Vorgabe ohne Neuladen und Warnung beim Verlassen.
   Alles nur Komfort – das Formular funktioniert auch ohne JavaScript. */
(function () {
    'use strict';
    var d = document;
    // Entwürfe liegen nur in diesem Tab (sessionStorage); gesperrter Speicher darf nichts kaputt machen
    function ablage(seite, wert) {
        try {
            var k = 'lo-entwurf:' + seite, s = window.sessionStorage;
            if (wert === undefined) { var o = JSON.parse(s.getItem(k) || '{}'); return o && typeof o === 'object' ? o : {}; }
            if (wert === null || !Object.keys(wert).length) s.removeItem(k); else s.setItem(k, JSON.stringify(wert));
        } catch (e) { /* ohne Entwurf weiter */ }
        return {};
    }
    var gespeichert = d.querySelector('[data-entwurf-weg]');
    if (gespeichert) ablage(gespeichert.getAttribute('data-entwurf-weg'), null);
    var form = d.querySelector('.lo-editor'), offen = !!d.querySelector('[data-ungespeichert]'), absenden = false;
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
    var seite = form ? form.getAttribute('data-seite') : '';
    // je geändertem Feld: a = Stand vor der ersten Änderung, n = neue Eingabe
    function merken(f, i) {
        var e = ablage(seite), alt = Object.prototype.hasOwnProperty.call(e, f.name) ? e[f.name] : null;
        var a = alt && typeof alt.a === 'string' ? alt.a : anfang[i];
        if (f.value === a) delete e[f.name]; else e[f.name] = { a: a, n: f.value };
        ablage(seite, e);
    }
    function geaendert(f, i) { hoehe(f); stand(f); merken(f, i); }
    felder.forEach(function (f, i) {
        hoehe(f);
        stand(f);
        f.addEventListener('input', function () { geaendert(f, i); });
    });
    function anbieten() {
        var e = ablage(seite), offene = felder.map(function (f, i) { return [f, i]; }).filter(function (p) {
            var x = e[p[0].name];
            return x && typeof x.n === 'string' && x.n.replace(/\r\n?/g, '\n').trim() !== p[0].value.replace(/\r\n?/g, '\n').trim();
        });
        if (!offene.length) return;
        var kasten = d.createElement('div'), text = d.createElement('p'), reihe = d.createElement('p');
        kasten.className = 'lo-zettel lo-konflikt lo-entwurf';
        kasten.setAttribute('role', 'status');
        text.textContent = 'Es gibt einen ungespeicherten Entwurf (' + offene.length + (offene.length === 1 ? ' Feld).' : ' Felder).');
        reihe.className = 'lo-knoepfe';
        function knopf(name, tun) {
            var b = d.createElement('button');
            b.type = 'button';
            b.className = 'lo-btn';
            b.textContent = name;
            b.addEventListener('click', function () { tun(); kasten.remove(); });
            reihe.appendChild(b);
        }
        knopf('Entwurf wiederherstellen', function () {
            offene.forEach(function (p) { p[0].value = e[p[0].name].n; hoehe(p[0]); stand(p[0]); });
            offene[0][0].focus();
        });
        knopf('Entwurf verwerfen', function () { ablage(seite, null); });
        kasten.appendChild(text);
        kasten.appendChild(reihe);
        form.parentNode.insertBefore(kasten, form);
    }
    if (form) anbieten();
    if (form) form.addEventListener('click', function (e) {
        var knopf = e.target.closest('button[name="vorgabe"]');
        if (!knopf) return;
        e.preventDefault();
        var f = knopf.closest('.lo-feld').querySelector('textarea');
        f.value = f.getAttribute('data-vorgabe');
        geaendert(f, felder.indexOf(f));
        f.focus();
    });
    d.addEventListener('submit', function (e) { if (!e.defaultPrevented) absenden = true; });
    window.addEventListener('pageshow', function () { absenden = false; });
    window.addEventListener('beforeunload', function (e) {
        if (absenden) return;
        if (offen || felder.some(function (f, i) { return f.value !== anfang[i]; })) { e.preventDefault(); e.returnValue = ''; }
    });
})();
