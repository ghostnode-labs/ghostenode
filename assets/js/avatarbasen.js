/* 🧩 Avatar-Basen: Rückfragen vor dem Absenden (data-confirm) und „Link kopieren“ – ohne Inline-Skripte */
(function () {
    'use strict';
    document.addEventListener('submit', function (ev) {
        var f = ev.target;
        if (f && f.getAttribute && f.hasAttribute('data-confirm') && !window.confirm(f.getAttribute('data-confirm'))) ev.preventDefault();
    }, true);
    document.addEventListener('click', function (ev) {
        var b = ev.target && ev.target.closest ? ev.target.closest('[data-copy]') : null;
        if (!b) return;
        var inp = document.querySelector(b.getAttribute('data-copy'));
        if (!inp) return;
        inp.select();
        var done = function () { var t = b.textContent; b.textContent = 'Kopiert ✓'; setTimeout(function () { b.textContent = t; }, 1500); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(inp.value).then(done, function () { document.execCommand('copy'); done(); });
        else { document.execCommand('copy'); done(); }
    });
})();
