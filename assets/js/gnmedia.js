'use strict';
// 9.3 Wettbewerbe / Showcase / Tutorials: Videos erst nach Klick laden (vorher keine Verbindung zu YouTube/Vimeo),
// Rückfragen vor dem Löschen (data-confirm), Stimmen-Höchstzahl je Kategorie (data-max).
(function () {
    document.addEventListener('click', function (e) {
        var b = e.target.closest('.gm-video-load');
        if (!b) return;
        var box = b.closest('.gm-video');
        var src = box && box.getAttribute('data-src');
        if (!src || !/^https:\/\/(www\.youtube-nocookie\.com\/embed\/|player\.vimeo\.com\/video\/)/.test(src)) return;
        var f = document.createElement('iframe');
        f.src = src;
        f.title = box.getAttribute('data-title') || 'Video';
        f.allow = 'autoplay; fullscreen; picture-in-picture; encrypted-media';
        f.setAttribute('allowfullscreen', '');
        f.referrerPolicy = 'strict-origin-when-cross-origin';
        box.textContent = '';
        box.classList.add('on');
        box.appendChild(f);
        f.focus();
    });
    document.addEventListener('submit', function (e) {
        var f = e.target, q = f.getAttribute && f.getAttribute('data-confirm');
        if (q && !window.confirm(q)) e.preventDefault();
    }, true);
    // höchstens N Stimmen je Kategorie: weitere Kästchen sperren, sobald N gewählt sind
    function limit(box) {
        var max = parseInt(box.getAttribute('data-max'), 10) || 1, all = box.querySelectorAll('input[type=checkbox]:not([data-own])');
        var n = 0; all.forEach(function (i) { if (i.checked) n++; });
        all.forEach(function (i) { i.disabled = !i.checked && n >= max; });
        var out = box.querySelector('[data-left]'); if (out) out.textContent = String(Math.max(0, max - n));
    }
    document.querySelectorAll('[data-max]').forEach(function (box) { limit(box); box.addEventListener('change', function () { limit(box); }); });
})();
