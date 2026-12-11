/* „Tip Us“-Menü (inc/core/support.php): Pfeil öffnet/schließt, Esc und Klick daneben schließen. Ohne dieses Skript bleibt der Hauptlink (Ko-fi) voll nutzbar. */
(function () {
    'use strict';
    var box = document.getElementById('gn-tip');
    if (!box) return;
    var btn = box.querySelector('.gn-tip-more');
    if (!btn) return;
    function set(open) { box.classList.toggle('open', open); btn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    btn.addEventListener('click', function () { set(!box.classList.contains('open')); });
    document.addEventListener('click', function (e) { if (!box.contains(e.target)) set(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && box.classList.contains('open')) { set(false); btn.focus(); } });
})();
