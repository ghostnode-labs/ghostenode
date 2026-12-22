'use strict';
// GhostCommunity: Menü auf-/zuklappen (Handy) und Direkt-Zugriff (Strg+D) – Suche über die Menüpunkte, mit Tastatur bedienbar (Pfeile, Enter, Escape). Keine Netzwerkaufrufe.
(function () {
    var side = document.querySelector('.hs-side[data-gc-items]'), q = document.getElementById('gcQ'), res = document.getElementById('gcRes'), hint = document.getElementById('gcHint');
    if (!side || !q || !res) return;
    var items = [];
    try { items = JSON.parse(side.getAttribute('data-gc-items') || '[]'); } catch (e) { items = []; }
    var shell = document.getElementById('hsShell'), toggle = document.getElementById('hsToggle');
    function setSide(on) { if (!shell || !toggle) return; shell.classList.toggle('side-open', on); toggle.setAttribute('aria-expanded', on ? 'true' : 'false'); }
    if (toggle) toggle.addEventListener('click', function () { setSide(!shell.classList.contains('side-open')); });
    side.addEventListener('click', function (e) { if (e.target.closest('.hs-tabs a')) setSide(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && shell && shell.classList.contains('side-open') && document.activeElement !== q) { setSide(false); if (toggle) toggle.focus(); } });
    function norm(s) { return String(s || '').toLowerCase().replace(/[^a-z0-9äöüß+*]+/g, ' ').trim(); }
    function find(text) {
        var toks = norm(text).split(' ').filter(Boolean);
        if (!toks.length) return [];
        return items.filter(function (it) { var hay = norm(it.l + ' ' + it.g); return toks.every(function (t) { return hay.indexOf(t) !== -1; }); }).slice(0, 12);
    }
    function render() {
        var list = find(q.value);
        res.textContent = '';
        list.forEach(function (it) {
            var li = document.createElement('li'), a = document.createElement('a');
            a.href = it.h; if (it.m) { const m = document.createElement('img'); m.className = 'gn-pi'; m.src = it.m; m.width = 18; m.height = 18; m.alt = ''; a.append(m, ' ' + it.l + ' · ' + it.g); }
            else a.textContent = it.i + ' ' + it.l + ' · ' + it.g;
            li.appendChild(a); res.appendChild(li);
        });
        res.hidden = !list.length;
        hint.textContent = q.value.trim() ? (list.length ? list.length + ' Treffer – Enter öffnet den ersten, Pfeil nach unten wählt.' : 'Kein Menüpunkt gefunden.') : '';
        return list;
    }
    function open() {
        if (shell && window.matchMedia('(max-width: 700px)').matches) setSide(true);
        q.focus(); q.select();
    }
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && (e.key === 'd' || e.key === 'D')) { e.preventDefault(); open(); }
    });
    q.addEventListener('input', render);
    q.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { var l = find(q.value); if (l.length) { e.preventDefault(); window.location.href = l[0].h; } }
        else if (e.key === 'ArrowDown') { var a = res.querySelector('a'); if (a) { e.preventDefault(); a.focus(); } }
        else if (e.key === 'Escape') { q.value = ''; render(); }
    });
    res.addEventListener('keydown', function (e) {
        var cur = document.activeElement;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            var n = e.key === 'ArrowDown' ? cur.parentNode.nextElementSibling : cur.parentNode.previousElementSibling;
            if (n) n.querySelector('a').focus(); else if (e.key === 'ArrowUp') q.focus();
        } else if (e.key === 'Escape') { q.focus(); }
    });
})();
