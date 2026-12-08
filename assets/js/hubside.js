'use strict';
// Seitenleiste mit Ankern (D2 Nexus …): Handy-Menü auf-/zuklappen, aktiver Eintrag beim Scrollen (aria-current="location").
// Seiten mit Reitern (Furry Hub) bringen ihre eigene Steuerung mit und tragen data-hs-anchors nicht.
(function () {
    var shell = document.querySelector('.hs-shell[data-hs-anchors]');
    if (!shell) return;
    var toggle = shell.querySelector('.hs-side-toggle'), now = shell.querySelector('[data-hs-now]');
    var links = Array.prototype.slice.call(shell.querySelectorAll('.hs-tabs a[href^="#"]'));
    var items = links.map(function (a) { return { a: a, el: document.getElementById(a.getAttribute('href').slice(1)) }; }).filter(function (x) { return x.el; });
    function setSide(open) { shell.classList.toggle('side-open', open); if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    if (toggle) toggle.addEventListener('click', function () { setSide(!shell.classList.contains('side-open')); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && shell.classList.contains('side-open')) { setSide(false); if (toggle) toggle.focus(); } });
    function mark(a) {
        items.forEach(function (x) { if (x.a === a) { x.a.setAttribute('aria-current', 'location'); x.a.classList.add('active'); } else { x.a.removeAttribute('aria-current'); x.a.classList.remove('active'); } });
        if (a && now) { var lb = a.querySelector('b'); now.textContent = (lb || a).textContent.trim(); }
    }
    var raf = 0;
    function spy() {
        raf = 0;
        var cur = items[0] ? items[0].a : null, y = 110;
        items.forEach(function (x) { if (x.el.getBoundingClientRect().top <= y) cur = x.a; });
        if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4 && items.length) cur = items[items.length - 1].a;
        mark(cur);
    }
    function queue() { if (!raf) raf = requestAnimationFrame(spy); }
    window.addEventListener('scroll', queue, { passive: true });
    window.addEventListener('resize', queue);
    window.addEventListener('hashchange', queue);
    links.forEach(function (a) { a.addEventListener('click', function () { setSide(false); mark(a); }); });
    spy();
})();
