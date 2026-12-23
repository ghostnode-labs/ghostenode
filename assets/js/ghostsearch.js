'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// ghostsearch.php: Wahl der Suchmaschine und des Bereichs umsetzen (Adresse, Feldname, feste Parameter stehen an jeder Option),
// letzte Wahl nur im Browser merken, „/“ springt ins Suchfeld. Kein Netzverkehr, keine Vorschläge.
(function () {
    var form = document.getElementById('gs-form'), engine = document.getElementById('gs-engine'), area = document.getElementById('gs-area');
    if (!form || !engine || !area) return;
    var q = document.getElementById('gs-q'), name = document.getElementById('gs-name');
    var KEY = 'gn_search_choice';

    function areasOf(opt) { try { return JSON.parse(opt.dataset.areas); } catch (e) { return {}; } }

    function apply() {
        var opt = engine.options[engine.selectedIndex], areas = areasOf(opt);
        if (!areas[area.value]) area.value = Object.keys(areas)[0];
        var a = areas[area.value];
        if (!a) return;
        form.action = a[0];
        q.name = a[1];
        Array.prototype.forEach.call(form.querySelectorAll('.gs-p'), function (n) { n.remove(); });
        Object.keys(a[2] || {}).forEach(function (k) {
            var i = document.createElement('input');
            i.type = 'hidden'; i.className = 'gs-p'; i.name = k; i.value = a[2][k];
            form.insertBefore(i, form.firstChild);
        });
        var post = opt.dataset.post === '1';
        form.method = post ? 'post' : 'get';
        if (post) { form.removeAttribute('target'); form.removeAttribute('rel'); }
        else { form.target = '_blank'; form.setAttribute('rel', 'noopener noreferrer'); }
        name.textContent = opt.dataset.name;
    }

    function save() {
        try { localStorage.setItem(KEY, JSON.stringify({ e: engine.value, a: area.value })); } catch (e) { /* ohne Speicher */ }
    }

    try {
        var s = JSON.parse(localStorage.getItem(KEY) || 'null');
        if (s && Array.prototype.some.call(engine.options, function (o) { return o.value === s.e; })) { engine.value = s.e; area.value = s.a; }
    } catch (e) { /* kaputter Eintrag */ }
    // Karten: nur Suchmaschinen mit Karten – beim Wechsel des Bereichs ggf. die erste passende wählen
    area.addEventListener('change', function () {
        var want = area.value;
        if (!areasOf(engine.options[engine.selectedIndex])[want]) {
            var hit = Array.prototype.find.call(engine.options, function (o) { return areasOf(o)[want]; });
            if (hit) engine.value = hit.value;
        }
        apply(); save();
    });
    engine.addEventListener('change', function () { apply(); save(); });
    document.getElementById('gs-controls').hidden = false;
    apply();
    document.addEventListener('keydown', function (e) {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
        var t = e.target.tagName;
        if (t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || e.target.isContentEditable) return;
        e.preventDefault(); q.focus();
    });
})();
