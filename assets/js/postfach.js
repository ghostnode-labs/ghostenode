/* 📬 Postfach (postfach.php): Adresse kopieren – ohne Inline-Skript */
(function () {
    'use strict';
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-pf-copy]');
        if (!b) return;
        var txt = b.getAttribute('data-pf-copy'), old = b.textContent;
        var done = function () { b.textContent = '✓ Kopiert'; setTimeout(function () { b.textContent = old; }, 1500); };
        if (navigator.clipboard) navigator.clipboard.writeText(txt).then(done, function () { window.prompt('Adresse kopieren:', txt); });
        else window.prompt('Adresse kopieren:', txt);
    });
})();
