'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity – „Wer ist da?“ (inc/views/gc/voice.php; Server: inc/modules/gcvoice.php voice_who). Nur DOM mit textContent, keine Inline-Skripte.
// Erneuert alle 15 s, nur bei sichtbarer Seite. „Hier beitreten“ (und ?join=<Kanal>) wählt den Kanal im Sprachraum (voiceweb.js) nur vor:
// kein Verbinden, kein Mikrofon. Namen und Kanalnamen werden nie übersetzt (data-no-i18n).
(function () {
    var app = window.GcApp, list = document.getElementById('gvList'), box = document.getElementById('gvShow');
    if (!app || !list || !box) return;
    var el = app.el, EVERY = 15000;
    var state = document.getElementById('gvState'), saved = document.getElementById('gvSaved');
    var preview = box.hasAttribute('data-preview');
    var timer = 0, busy = false, last = 0, shown = '', saving = false;

    function note(t) {   // nur bei Änderung: Vorleser sollen nicht alle 15 s dasselbe ansagen
        if (state.textContent !== t) state.textContent = t;
        state.hidden = !t;
    }
    function raw(tag, cls, text) { var n = el(tag, cls, text); n.setAttribute('data-no-i18n', ''); return n; }

    // ---------- Liste ----------
    function who(c, fresh) {
        var p = el('span', 'gv-who' + (c.n ? ' on' : ''));
        if (!fresh) return p;
        p.appendChild(el('span', '', c.n === 0 ? 'Niemand da' : c.n === 1 ? '1 Person' : c.n + ' Personen'));
        if (c.me || c.names.length) {
            p.appendChild(document.createTextNode(', '));
            p.appendChild(el('span', '', 'davon'));
            p.appendChild(document.createTextNode(' '));
            if (c.me) { p.appendChild(el('span', '', 'du')); if (c.names.length) p.appendChild(document.createTextNode(', ')); }
            if (c.names.length) p.appendChild(raw('span', '', c.names.join(', ')));
        }
        return p;
    }
    function render(d) {
        var key = JSON.stringify([d.state, d.channels]);
        if (key === shown) return;
        shown = key;
        var focus = list.contains(document.activeElement) ? document.activeElement.getAttribute('data-ch') : null;
        list.textContent = '';
        note(d.state === 'off' ? 'Die Sprachräume sind gerade ausgeschaltet.' : d.state === 'stale' ? 'Wer da ist: gerade keine Angabe.' : '');
        if (!d.channels.length) {
            if (d.state !== 'off') list.appendChild(app.empty('Du hast noch keinen Sprachraum.'));
            return;
        }
        var kids = {};
        d.channels.forEach(function (c) { (kids[c.parent] = kids[c.parent] || []).push(c); });
        (function walk(parent, into, depth) {
            (kids[parent] || []).forEach(function (c) {
                var li = el('li'), row = el('div', 'gv-row'), info = el('div', 'gv-info');
                var name = raw('span', 'gv-name', c.name); name.id = 'gvCh' + c.id;
                info.appendChild(name); info.appendChild(who(c, d.state === 'ok'));
                row.appendChild(info);
                if (c.join && document.getElementById('vwChan')) {
                    var b = el('button', 'btn', 'Hier beitreten'); b.type = 'button';
                    b.setAttribute('data-ch', c.id); b.setAttribute('aria-describedby', name.id);
                    b.addEventListener('click', function () { choose(c.id); });
                    row.appendChild(b);
                }
                li.appendChild(row);
                if (kids[c.id] && depth < 12) { var ul = el('ul'); walk(c.id, ul, depth + 1); li.appendChild(ul); }
                into.appendChild(li);
            });
        })(0, list.appendChild(el('ul', 'gv-tree')), 0);
        if (focus) { var again = list.querySelector('button[data-ch="' + focus + '"]'); if (again) again.focus(); }
    }

    // ---------- „Hier beitreten“ ----------
    var wanted = 0, watch = null;
    function preselect() {
        var sel = document.getElementById('vwChan'), leave = document.getElementById('vwLeave');
        if (!sel || !wanted) return;
        var has = Array.prototype.some.call(sel.options, function (o) { return o.value === String(wanted); });
        if (!has) return;   // Kanalliste lädt noch (MutationObserver) oder der Browser kann den Sprachraum nicht
        var id = wanted; wanted = 0;
        if (sel.disabled || (leave && !leave.disabled)) {   // verbunden oder gerade dabei: ein Wechsel würde sofort neu verbinden
            app.say('Du bist gerade verbunden. Bitte erst trennen oder den Kanal im Sprachraum selbst wechseln.');
            return;
        }
        sel.value = String(id);
        sel.dispatchEvent(new Event('change'));
        app.say('Der Kanal ist vorgewählt, noch nicht verbunden. Zum Verbinden „Verbinden“ drücken.');
        var go = document.getElementById('vwConnect');
        if (go && !go.disabled) go.focus({ preventScroll: true });
    }
    function choose(id) {
        var sel = document.getElementById('vwChan'), card = document.getElementById('voiceweb');
        if (!sel || !card) return;
        wanted = id;
        if (!watch && window.MutationObserver) { watch = new MutationObserver(preselect); watch.observe(sel, { childList: true }); }
        card.scrollIntoView({ block: 'start' });
        card.focus({ preventScroll: true });
        preselect();
    }

    // ---------- Laden ----------
    function mark(v) { Array.prototype.forEach.call(box.querySelectorAll('input'), function (i) { i.checked = i.value === v; }); }
    function plan(ms) {
        window.clearTimeout(timer);
        if (document.visibilityState !== 'hidden') timer = window.setTimeout(load, ms);
    }
    function load() {
        if (busy) return;
        busy = true;
        app.api('voice_who').then(function (d) {
            list.setAttribute('aria-busy', 'false');
            render(d);
            if (!saving) { mark(d.show); box.disabled = preview; }
        }).catch(function (e) {
            list.setAttribute('aria-busy', 'false'); list.textContent = ''; shown = '';
            note('⚠ ' + e.message);
        }).then(function () { busy = false; last = Date.now(); plan(EVERY); });
    }
    box.addEventListener('change', function (e) {
        var v = e.target.value;
        saving = true; box.disabled = true; saved.textContent = '';
        app.api('priv_set', { k: 'voice_show', v: v }).then(function (r) {
            mark(r.privacy.voice_show); saved.textContent = 'Gespeichert.';
        }).catch(function (err) {
            saved.textContent = '⚠ ' + err.message;
        }).then(function () { saving = false; box.disabled = preview; var c = box.querySelector('input:checked'); if (c) c.focus(); shown = ''; load(); });
    });
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') window.clearTimeout(timer);
        else plan(Math.max(0, EVERY - (Date.now() - last)));
    });
    load();
    // Link aus Club-/Event-Ansicht: community.php?v=voice&join=<Kanal>. voiceweb.js wird nach dieser Datei geladen → erst wenn alles da ist.
    var join = /[?&]join=([1-9][0-9]{0,9})(&|$)/.exec(window.location.search);
    if (join) window.addEventListener('load', function () { choose(Number(join[1])); });
})();
