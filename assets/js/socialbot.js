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
    // Bluesky zählt Grapheme (data-sb-graphemes): ein zusammengesetztes Emoji ist ein Zeichen
    function split(s, graphemes) {
        if (graphemes && window.Intl && Intl.Segmenter) return Array.from(new Intl.Segmenter().segment(s), function (x) { return x.segment; });
        return Array.from(s);
    }
    function fit(text, max, graphemes) {
        var t = String(text || '').replace(/\r/g, '').trim(), a = split(t, graphemes);
        if (a.length <= max) return t;
        var cut = a.slice(0, max - 1).join(''), p = Math.max(cut.lastIndexOf('\n'), cut.lastIndexOf(' '));
        if (p > max * 0.6) cut = cut.slice(0, p);
        return cut.replace(/\s+$/, '') + '…';
    }
    function len(s, graphemes) { return split(String(s || '').replace(/\r/g, ''), graphemes).length; }

    // Raster ohne Lücken: das Mauerwerk der Webseite (assets/js/masonry.js) legt die Karten; danach wird jede Karte bis zur nächsten Karte
    // darunter (bzw. bis zum Rasterende) verlängert, damit keine Lücken bleiben. Die Höhe passt genau auf ihre Fläche (span × 4 px) –
    // masonry.js lässt solche Karten unverändert („füllt genau ihre Fläche“). Bei Größenänderungen wird erst zurückgesetzt, dann neu gefüllt.
    var ROW = 4, filled = [], fillT = 0;
    function unfill() {
        filled.forEach(function (k) { k.style.minHeight = ''; delete k.dataset.sbFill; });
        filled = [];
    }
    function fillGrid(g) {
        if (!g.classList.contains('nxm-on') || g.classList.contains('nxm-c1')) return;
        var top0 = g.getBoundingClientRect().top, cols = g.classList.contains('nxm-c4') ? 4 : 2, cw = g.getBoundingClientRect().width / cols, left0 = g.getBoundingClientRect().left;
        var cards = [], maxB = 0;
        Array.prototype.forEach.call(g.children, function (k) {
            if (!k.getClientRects().length) return;
            var span = parseInt(String(k.style.gridRowEnd).replace('span ', ''), 10) || 0;
            if (!span) return;
            var r = k.getBoundingClientRect(), cs = getComputedStyle(k), mt = parseFloat(cs.marginTop) || 0;
            var c0 = Math.round((r.left - left0) / cw), n = Math.max(1, Math.round(r.width / cw));
            var t = Math.round((r.top - mt - top0) / ROW) * ROW, b = t + span * ROW;
            cards.push({ k: k, c0: c0, n: n, t: t, b: b, span: span, m: mt + (parseFloat(cs.marginBottom) || 0) });
            maxB = Math.max(maxB, b);
        });
        cards.forEach(function (a) {
            var limit = maxB;
            cards.forEach(function (o) {
                if (o === a || o.t < a.b || o.c0 >= a.c0 + a.n || o.c0 + o.n <= a.c0) return;
                limit = Math.min(limit, o.t);
            });
            var add = Math.floor((limit - a.b) / ROW);
            if (add < 2) return;
            var s = a.span + add;
            a.k.style.gridRowEnd = 'span ' + s;
            a.k.style.minHeight = (s * ROW - a.m) + 'px';
            a.k.dataset.sbFill = '1';
            filled.push(a.k);
        });
    }
    function refill(reset) {
        clearTimeout(fillT);
        if (reset) unfill();
        fillT = setTimeout(function () { $$('.sb-main .grid2').forEach(fillGrid); }, 700);
    }
    window.addEventListener('load', function () { refill(false); });
    var lastW = window.innerWidth;
    window.addEventListener('resize', function () { if (window.innerWidth !== lastW) { lastW = window.innerWidth; refill(true); } });
    document.addEventListener('toggle', function () { refill(true); }, true);

    var form = document.querySelector('form[data-sb-compose]');
    if (form) {
        var shared = form.querySelector('[data-sb-shared]');
        var update = function () {
            $$('[data-sb-target]', form).forEach(function (ta) {
                var t = ta.getAttribute('data-sb-target'), max = parseInt(ta.getAttribute('data-sb-max'), 10) || 0;
                var gr = ta.hasAttribute('data-sb-graphemes');
                var own = ta.value.trim() !== '', txt = own ? ta.value : (shared ? shared.value : ''), n = len(txt.trim(), gr);
                $$('[data-sb-counter="' + t + '"]').forEach(function (c) {
                    c.textContent = n + ' / ' + max + (own ? '' : ' (gemeinsamer Text)') + (n > max ? (own ? ' – zu lang' : ' – wird gekürzt') : '');
                    c.classList.toggle('sb-over', n > max);
                });
                $$('[data-sb-pv-text="' + t + '"]').forEach(function (p) { p.textContent = fit(txt, max, gr) || '…'; });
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
