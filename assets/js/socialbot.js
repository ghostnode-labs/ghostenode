// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// 📣 Social-Bot-Dashboard (socialbot.php): kleine Helfer ohne Abhängigkeiten, keine eingebetteten Skripte (CSP).
// Alles funktioniert auch ohne JavaScript (Formulare, Links); das Skript ergänzt nur Zeichenzähler, Live-Vorschau und die Bereichsauswahl auf dem Handy.
(function () {
    function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

    // Bereichsauswahl (Handy): <select data-sb-nav> → Seite wechseln (nur eigene Seite)
    $$('select[data-sb-nav]').forEach(function (s) {
        s.addEventListener('change', function () { if (/^socialbot\.php\?[A-Za-z0-9_=&%.-]*$/.test(s.value)) location.href = s.value; });
    });

    // Text auf die Höchstlänge kürzen (wie sc_fit im Modul: an Zeilen-/Wortgrenze, mit „…“)
    function fit(text, max) {
        var t = String(text || '').replace(/\r/g, '').trim(), a = Array.from(t);
        if (a.length <= max) return t;
        var cut = a.slice(0, max - 1).join(''), p = Math.max(cut.lastIndexOf('\n'), cut.lastIndexOf(' '));
        if (p > max * 0.6) cut = cut.slice(0, p);
        return cut.replace(/\s+$/, '') + '…';
    }
    function len(s) { return Array.from(String(s || '').replace(/\r/g, '')).length; }

    var form = document.querySelector('form[data-sb-compose]');
    if (form) {
        var shared = form.querySelector('[data-sb-shared]');
        var update = function () {
            $$('[data-sb-target]', form).forEach(function (ta) {
                var t = ta.getAttribute('data-sb-target'), max = parseInt(ta.getAttribute('data-sb-max'), 10) || 0;
                var own = ta.value.trim() !== '', txt = own ? ta.value : (shared ? shared.value : ''), n = len(txt.trim());
                $$('[data-sb-counter="' + t + '"]').forEach(function (c) {
                    c.textContent = n + ' / ' + max + (own ? '' : ' (gemeinsamer Text)') + (n > max ? (own ? ' – zu lang' : ' – wird gekürzt') : '');
                    c.classList.toggle('sb-over', n > max);
                });
                $$('[data-sb-pv-text="' + t + '"]').forEach(function (p) { p.textContent = fit(txt, max) || '…'; });
            });
        };
        form.addEventListener('input', update);
        update();
        var file = form.querySelector('input[type=file][data-sb-file]'), alt = form.querySelector('[data-sb-alt]'), url = '';
        if (file) file.addEventListener('change', function () {
            if (url) URL.revokeObjectURL(url);
            url = file.files && file.files[0] && /^image\/(png|jpeg)$/.test(file.files[0].type) ? URL.createObjectURL(file.files[0]) : '';
            $$('img[data-sb-pv-img]').forEach(function (im) {
                if (!url) return;
                im.src = url; im.hidden = false;
                var ph = im.nextElementSibling;
                if (ph && ph.classList.contains('sb-pv-noimg')) ph.hidden = true;
            });
        });
        if (alt) alt.addEventListener('input', function () { $$('img[data-sb-pv-img]').forEach(function (im) { im.alt = alt.value || 'Vorschau-Bild'; }); });
    }
})();
