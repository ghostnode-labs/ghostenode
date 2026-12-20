'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// 📜 Regel-Zentrale (admin.php?tab=regeln): JSON kopieren, Regel-Editor (Regeln verschieben, löschen, hinzufügen), Textfelder wachsen mit.
// Eigene Umsetzung, ohne Abhängigkeit. Klicks laufen über data-act (kein Inline-Skript wegen der CSP). Gespeichert wird nur über das Formular (Server prüft alles).
(function () {
    var NEXT = 1000;   // Feldindex neuer Regeln (muss nur eindeutig sein; die Reihenfolge ergibt sich aus der Stelle im Dokument)

    function grow(t) { t.style.height = 'auto'; if (t.scrollHeight > 0) t.style.height = (t.scrollHeight + 2) + 'px'; }
    function growAll(root) { (root || document).querySelectorAll('textarea[data-rz-grow]').forEach(grow); }
    function say(from, msg) {
        var scope = from && (from.closest('form') || from.closest('.panel'));
        var s = (scope && scope.querySelector('[data-rz-status]')) || document.querySelector('[data-rz-status]');
        if (s) s.textContent = msg;
    }
    function list() { return document.querySelector('[data-rz-list]'); }
    function cards() { var l = list(); return l ? Array.prototype.slice.call(l.querySelectorAll(':scope > [data-rz-rule]')) : []; }
    /** Beschriftungen der Knöpfe („Regel 3 nach oben“) und Zähler nach jeder Änderung neu setzen */
    function renumber() {
        var cs = cards();
        cs.forEach(function (c, i) {
            c.querySelectorAll('button[data-rz-lab]').forEach(function (b) { b.setAttribute('aria-label', 'Regel ' + (i + 1) + ' ' + b.dataset.rzLab); });
        });
        var n = document.querySelector('[data-rz-count]');
        if (n) n.textContent = String(cs.length);
    }
    function copyText(ta, from) {
        var done = function () { say(from, 'Kopiert.'); };
        var fallback = function () {
            ta.focus(); ta.select();
            try { if (document.execCommand('copy')) { done(); return; } } catch (e) { /* ignorieren */ }
            say(from, 'Kopieren nicht möglich – bitte den Text markieren und Strg+C drücken.');
        };
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(ta.value).then(done, fallback);
        else fallback();
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-act]');
        if (!b) return;
        var act = b.dataset.act;
        if (act === 'rz-copy') {
            var ta = document.getElementById(b.dataset.target || '');
            if (ta) { e.preventDefault(); copyText(ta, b); }
            return;
        }
        if (act === 'rz-toggle-all') {
            e.preventDefault();
            var ds = document.querySelectorAll('details.rz-sec');
            var anyOpen = Array.prototype.some.call(ds, function (d) { return d.open; });
            ds.forEach(function (d) { d.open = !anyOpen; });
            growAll();
            return;
        }
        if (act === 'rz-compact') {
            e.preventDefault();
            var fm = b.closest('form'), on = !fm.classList.contains('rz-compact');
            fm.classList.toggle('rz-compact', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.textContent = on ? '☰ Alles zeigen' : '☰ Nur Titel zeigen';
            growAll();
            return;
        }
        var card = b.closest('[data-rz-rule]');
        if (act === 'rz-up' || act === 'rz-down') {
            e.preventDefault();
            if (!card) return;
            var sib = act === 'rz-up' ? card.previousElementSibling : card.nextElementSibling;
            if (!sib || !sib.hasAttribute('data-rz-rule')) { say(b, act === 'rz-up' ? 'Schon die erste Regel.' : 'Schon die letzte Regel.'); return; }
            if (act === 'rz-up') card.parentNode.insertBefore(card, sib); else card.parentNode.insertBefore(sib, card);
            renumber();
            b.focus();
            if (card.scrollIntoView) card.scrollIntoView({ block: 'nearest' });
            say(b, 'Regel ist jetzt Nummer ' + (cards().indexOf(card) + 1) + '.');
            return;
        }
        if (act === 'rz-del') {
            e.preventDefault();
            if (!card) return;
            var next = card.nextElementSibling && card.nextElementSibling.hasAttribute('data-rz-rule') ? card.nextElementSibling : card.previousElementSibling;
            var host = card.closest('form');
            card.remove();
            renumber();
            say(host, 'Regel gelöscht – wird erst mit „Speichern“ übernommen.');
            var f = next && next.hasAttribute && next.hasAttribute('data-rz-rule') ? next.querySelector('input[type=text], textarea') : null;
            (f || (host && host.querySelector('[data-act="rz-add"]')) || document.body).focus();
            return;
        }
        if (act === 'rz-add') {
            e.preventDefault();
            var form = b.closest('form'), l = list(), tpl = form && form.querySelector('template[data-rz-tpl]');
            if (!l || !tpl) return;
            var max = parseInt(form.dataset.rzMax || '40', 10);
            if (cards().length >= max) { say(b, 'Höchstens ' + max + ' Regeln je Satz.'); return; }
            // Die Vorlage bleibt hinter der letzten Regel, damit alle Karten direkte Nachbarn sind.
            if (form.classList.contains('rz-compact')) form.querySelector('[data-act="rz-compact"]').click();
            tpl.insertAdjacentHTML('beforebegin', tpl.innerHTML.replace(/__i__/g, String(NEXT++)));
            renumber();
            var nc = cards().pop(), first = nc && nc.querySelector('input[type=text]:not([name^="r_icon"])');
            if (first) first.focus();
            say(b, 'Neue Regel hinzugefügt – Symbol, Titel und Text ausfüllen.');
        }
    });
    document.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches('textarea[data-rz-grow]')) grow(e.target);
    });
    // aufgeklappte Abschnitte/Hinweise: erst jetzt hat das Textfeld eine Höhe
    document.addEventListener('toggle', function (e) {
        if (e.target.tagName === 'DETAILS' && e.target.open) growAll(e.target);
    }, true);
    window.addEventListener('load', function () { growAll(); renumber(); });
    window.addEventListener('resize', function () { growAll(); });
    if (document.readyState !== 'loading') { growAll(); renumber(); } else document.addEventListener('DOMContentLoaded', function () { growAll(); renumber(); });
})();
