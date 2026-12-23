'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity – Freundes-Log (inc/views/gc/friendlog.php; Server: inc/modules/gcfriendlog.php). Nur DOM mit textContent, keine Inline-Skripte.
(function () {
    var app = window.GcApp, list = document.getElementById('flList');
    if (!app || !list) return;
    var el = app.el, T = function (s) { return typeof window.gnT === 'function' ? window.gnT(s) : s; };
    var filter = document.getElementById('flFilter'), clear = document.getElementById('flClear');
    var fields = Array.prototype.slice.call(document.querySelectorAll('[data-fl]'));
    var data = null;
    var TEXT = { follow_out: 'Du folgst jetzt:', unfollow_out: 'Du folgst nicht mehr:', friend: 'Ihr seid jetzt befreundet:', follow_in: 'Folgt dir jetzt:', meet: 'Ihr hattet beide zugesagt:' };

    function person(i) {
        var a = el('a', 'fl-who', i.name || 'Unbekannt'); a.href = 'community.php?v=profile&id=' + encodeURIComponent(i.other);
        return a;
    }
    function render() {
        var on = !!data.settings.log_on, kinds = filter.value ? filter.value.split(' ') : null;
        var items = (data.items || []).filter(function (i) { return !kinds || kinds.indexOf(i.kind) >= 0; });
        list.textContent = '';
        list.setAttribute('aria-busy', 'false');
        if (!items.length) {
            list.appendChild(el('p', 'muted', !on ? 'Dein Freundes-Log ist aus. Es wird nichts gespeichert.' : (kinds ? 'Keine Einträge dieser Art.' : 'Noch keine Einträge.')));
            return;
        }
        var ul = el('ul', 'fl-items');
        items.forEach(function (i) {
            var li = el('li'), t = el('time', 'fl-when', app.when(i.at)), body = el('p', 'fl-what');
            try { t.dateTime = new Date(i.at * 1000).toISOString(); } catch (e) { /* ohne Zeitangabe */ }
            body.appendChild(el('span', '', TEXT[i.kind] || ''));
            body.appendChild(document.createTextNode(' '));
            if (i.kind === 'meet') { body.appendChild(el('b', '', i.event || '')); body.appendChild(document.createTextNode(' · ')); }
            body.appendChild(person(i));
            li.appendChild(t); li.appendChild(body); ul.appendChild(li);
        });
        list.appendChild(ul);
    }
    function apply(r) {
        data = r;
        fields.forEach(function (f) {
            var v = r.settings[f.getAttribute('data-fl')];
            if (f.type === 'checkbox') f.checked = !!v; else f.value = String(v);
            f.disabled = !!r.preview && !(f.type === 'checkbox' && f.checked);   // „Ansicht als Rolle“: nur ausschalten
        });
        clear.disabled = !!r.preview || !(r.items || []).length;
        render();
    }
    function fail(e) { list.textContent = ''; list.setAttribute('aria-busy', 'false'); list.appendChild(el('p', 'gc-err', '' + e.message)); }
    function load() { return app.api('flog_get', {}).then(apply); }

    fields.forEach(function (f) {
        f.addEventListener('change', function () {
            var k = f.getAttribute('data-fl'), v = f.type === 'checkbox' ? (f.checked ? '1' : '0') : f.value;
            if (k === 'log_on' && v === '0' && (data.items || []).length && !window.confirm(T('Dein Freundes-Log wird jetzt gelöscht. Ausschalten?'))) { f.checked = true; return; }
            f.disabled = true;
            app.api('flog_set', { k: k, v: v }).then(apply).catch(function (e) { app.say('' + e.message); return load().catch(fail); }).then(function () { if (!f.disabled) f.focus(); });
        });
    });
    Array.prototype.forEach.call(document.querySelectorAll('.gc-form'), function (f) { f.addEventListener('submit', function (e) { e.preventDefault(); }); });
    filter.addEventListener('change', function () { if (data) render(); });
    clear.addEventListener('click', function () {
        if (!window.confirm(T('Wirklich den ganzen Verlauf löschen? Das lässt sich nicht rückgängig machen.'))) return;
        clear.disabled = true;
        app.api('flog_clear', {}).then(function (r) { apply(r); if (clear.disabled) filter.focus(); }).catch(function (e) { app.say('' + e.message); clear.disabled = false; });
    });
    load().catch(fail);
})();
