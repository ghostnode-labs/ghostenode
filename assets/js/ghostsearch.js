'use strict';
// SPDX-License-Identifier: AGPL-3.0-only
// ghostsearch.php: Suchmaschine und Bereich aufeinander abstimmen, Knopf beschriften, letzte Wahl nur im Browser merken,
// „/“ springt ins Suchfeld. Kein Netzverkehr, keine Vorschläge; ohne JavaScript geht das Formular genauso.
(function () {
    var form = document.getElementById('gs-form'), engine = document.getElementById('gs-engine'), area = document.getElementById('gs-area');
    if (!form || !engine || !area) return;
    var q = document.getElementById('gs-q'), name = document.getElementById('gs-name');
    var KEY = 'gn_search_choice';

    function has(opt, a) { return (opt.dataset.areas || '').split(' ').indexOf(a) >= 0; }

    function apply() {
        var opt = engine.options[engine.selectedIndex];
        if (!has(opt, area.value)) area.value = opt.dataset.areas.split(' ')[0];
        name.textContent = opt.dataset.name;
    }

    function save() {
        try { localStorage.setItem(KEY, JSON.stringify({ e: engine.value, a: area.value })); } catch (e) { /* ohne Speicher */ }
    }

    try {
        var s = JSON.parse(localStorage.getItem(KEY) || 'null');
        if (s && Array.prototype.some.call(engine.options, function (o) { return o.value === s.e; })) { engine.value = s.e; area.value = s.a; }
    } catch (e) { /* kaputter Eintrag */ }
    // Bereich, den die gewählte Suchmaschine nicht hat: erste passende wählen
    area.addEventListener('change', function () {
        var want = area.value;
        if (!has(engine.options[engine.selectedIndex], want)) {
            var hit = Array.prototype.find.call(engine.options, function (o) { return has(o, want); });
            if (hit) engine.value = hit.value;
        }
        apply(); save();
    });
    engine.addEventListener('change', function () { apply(); save(); });
    apply();
    document.addEventListener('keydown', function (e) {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
        var t = e.target.tagName;
        if (t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || e.target.isContentEditable) return;
        e.preventDefault(); q.focus();
    });
})();
