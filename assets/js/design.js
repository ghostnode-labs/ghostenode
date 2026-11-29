'use strict';
/* 9.4 Design-System (design.php): Beispiel-Bausteine bedienbar machen – Hinweis (Toast), Chips, Reiter mit Pfeiltasten. */
(function () {
    var host = document.getElementById('dsToasts');
    function toast(msg, bad) {
        if (!host) return;
        var t = document.createElement('div');
        t.className = 'gn-toast' + (bad ? ' bad' : ' ok');
        t.textContent = msg;
        host.appendChild(t);
        setTimeout(function () { t.remove(); }, 3200);
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-ds-toast]');
        if (b) { toast(b.getAttribute('data-ds-toast'), !!b.getAttribute('data-ds-bad')); return; }
        var c = e.target.closest('.gn-chip[aria-pressed]');
        if (c) { c.parentNode.querySelectorAll('.gn-chip[aria-pressed]').forEach(function (x) { x.setAttribute('aria-pressed', x === c ? 'true' : 'false'); }); return; }
        var tb = e.target.closest('[data-ds-tabs] .gn-tab');
        if (tb) select(tb);
    });
    function select(tb) {
        tb.parentNode.querySelectorAll('.gn-tab').forEach(function (x) { var on = x === tb; x.setAttribute('aria-selected', on ? 'true' : 'false'); x.tabIndex = on ? 0 : -1; });
        tb.focus();
    }
    document.addEventListener('keydown', function (e) {
        var tb = e.target.closest && e.target.closest('[data-ds-tabs] .gn-tab');
        if (!tb || (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft')) return;
        var all = Array.prototype.slice.call(tb.parentNode.querySelectorAll('.gn-tab')), i = all.indexOf(tb);
        select(all[(i + (e.key === 'ArrowRight' ? 1 : all.length - 1)) % all.length]); e.preventDefault();
    });
})();
