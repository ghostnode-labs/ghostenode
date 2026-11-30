// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// 9.6 fdroid.php: Adresse der F-Droid-Paketquelle kopieren (ohne Inline-Skript). Den QR-Code zeichnet assets/js/qr.js (data-qr).
(function () {
    document.querySelectorAll('[data-fd-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = b.getAttribute('data-fd-copy') || '', old = b.textContent;
            var done = function () { b.textContent = '✔ Kopiert'; setTimeout(function () { b.textContent = old; }, 1800); };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(t).then(done, function () {});
        });
    });
})();
