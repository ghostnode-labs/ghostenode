/* SPDX-License-Identifier: AGPL-3.0-only */
/* 🔞 Ghost18 (g18.php) – kleine Helfer ohne Inline-Code (strenge CSP): Seitenleiste auf dem Handy auf-/zuklappen, Texte der Besitzerin
   (Deutsch/Englisch nach der Sprachwahl der Seite: localStorage „gnLang“), Eintrag der dritten Textfassung im Sprachmenü (nur hinter dem Tor), Auftrag kopieren. Keine Inhalte im Browser-Speicher. */
(function () {
    'use strict';
    // Rückfrage vor endgültigem Löschen (Bereich ausschalten, Widerruf). Am window in der Erfassungsphase: läuft vor dem Sperr-Handler
    // von g18-tresor.js (document), sonst wäre dort schon abgeschickt.
    window.addEventListener('submit', function (ev) {
        var f = ev.target, a = f && f.querySelector ? f.querySelector('input[name="act"]') : null;
        if (!a || (a.value !== 'g18_optout' && a.value !== 'g18_revoke') || f.getAttribute('data-g18v-locked')) return;
        var en = false;
        try { en = localStorage.getItem('gnLang') === 'en'; } catch (e) { en = false; }
        var q = a.value === 'g18_optout'
            ? (en ? 'Switch this area off?\n\nAll consents and the related vault entries and shares are permanently deleted. This cannot be undone.'
                : 'Bereich ausschalten?\n\nDabei werden alle Einwilligungen sowie die zugehörigen Tresor-Einträge und Freigaben endgültig gelöscht. Das lässt sich nicht rückgängig machen.')
            : (en ? 'Withdraw consent?\n\nStored entries and shares of this feature are permanently deleted. This cannot be undone.'
                : 'Einwilligung widerrufen?\n\nGespeicherte Einträge und Freigaben dieser Funktion werden endgültig gelöscht. Das lässt sich nicht rückgängig machen.');
        if (!window.confirm(q)) { ev.preventDefault(); ev.stopImmediatePropagation(); }
    }, true);

    var shell = document.getElementById('g18Shell'), tog = document.getElementById('g18SideToggle');
    if (shell && tog) tog.addEventListener('click', function () { var o = shell.classList.toggle('side-open'); tog.setAttribute('aria-expanded', o ? 'true' : 'false'); });
    var lang = 'de';
    try { lang = localStorage.getItem('gnLang') === 'en' ? 'en' : 'de'; } catch (e) { lang = 'de'; }
    if (lang === 'en') document.querySelectorAll('[data-g18-lang]').forEach(function (el) { el.hidden = el.getAttribute('data-g18-lang') !== 'en'; });
    // dritte Textfassung (nur Ghost18-Seiten hinter dem Tor; Name kommt aus data-label): das Formular #g18Tlang liefert der Server nur dort; dieser Teil hängt daraus einen
    // Eintrag unten an das Sprachmenü der Seite (site-i18n.js baut es bei jeder Sprachwahl neu – deshalb nach jedem Neubau wieder anhängen).
    // Gemerkt wird die Wahl serverseitig je Konto (Formular → g18.php), nie im Browser-Speicher; die Seite selbst bleibt dabei Deutsch („gnLang“ = de).
    var tf = document.getElementById('g18Tlang');
    if (tf) {
        var tOn = tf.getAttribute('data-on') === '1', tLabel = tf.getAttribute('data-label') || '';
        var send = function (v) { tf.elements.v.value = v; tf.submit(); };
        var curLang = function () { try { return (window.GnI18n && window.GnI18n.lang) || localStorage.getItem('gnLang') || 'de'; } catch (e) { return 'de'; } };
        var decorate = function (box) {
            var menu = box.querySelector('.gn-lang-menu');
            if (!menu || menu.querySelector('[data-g18-tl]')) return;
            var b = document.createElement('button');
            b.type = 'button'; b.setAttribute('role', 'menuitem'); b.setAttribute('data-g18-tl', 'sex'); b.textContent = '' + tLabel;
            var shown = tOn && curLang() === 'de';
            if (shown) {
                b.className = 'on';
                var de = menu.querySelector('[data-l="de"]'); if (de) de.classList.remove('on');
                var btn = box.querySelector('.gn-lang-btn'); if (btn) { btn.textContent = 'DE'; btn.title = tLabel; }
            }
            menu.appendChild(b);
        };
        var hook = function () {
            var box = document.querySelector('.gn-lang');
            if (!box || box.getAttribute('data-g18-tl') === '1') return !!box;
            box.setAttribute('data-g18-tl', '1');
            decorate(box);
            new MutationObserver(function () { decorate(box); }).observe(box, { childList: true });
            // Erfassungsphase: vor dem Klick-Handler von site-i18n.js
            box.addEventListener('click', function (e) {
                var t = e.target.closest ? e.target.closest('button') : null;
                if (!t) return;
                if (t.getAttribute('data-g18-tl') === 'sex') {
                    e.stopPropagation();
                    if (window.GnI18n && curLang() !== 'de') window.GnI18n.set('de');
                    if (!tOn) send('sex'); else box.classList.remove('open');
                } else if (t.hasAttribute('data-l') && tOn) {
                    send('de');   // andere Sprache gewählt → dritte Fassung aus (site-i18n.js merkt sich die Sprache wie immer)
                }
            }, true);
            return true;
        };
        if (!hook()) document.addEventListener('DOMContentLoaded', function () { if (!hook()) setTimeout(hook, 0); });
    }
    document.querySelectorAll('[data-g18-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = document.getElementById(b.getAttribute('data-g18-copy')); if (!t) return;
            t.select();
            var done = function () { b.textContent = 'Kopiert'; };
            if (navigator.clipboard) navigator.clipboard.writeText(t.value).then(done, function () { try { document.execCommand('copy'); done(); } catch (e) { /* leer */ } });
            else { try { document.execCommand('copy'); done(); } catch (e) { /* leer */ } }
        });
    });
}());
