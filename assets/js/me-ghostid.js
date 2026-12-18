/* Mein Bereich: „GhostID kopieren“ – kopiert die eigene Kontonummer in die Zwischenablage (kein Netz, keine Speicherung) */
(function () {
    'use strict';
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-copy-ghostid]') : null;
        if (!b) return;
        var v = b.getAttribute('data-copy-ghostid') || '', old = b.textContent;
        var done = function (ok) { b.textContent = ok ? '✓ Kopiert' : 'Nicht möglich'; setTimeout(function () { b.textContent = old; }, 1800); };
        var fallback = function () {
            var t = document.createElement('textarea'); t.value = v; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
            document.body.appendChild(t); t.select(); var ok = false;
            try { ok = document.execCommand('copy'); } catch (x) { ok = false; }
            document.body.removeChild(t); done(ok);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(v).then(function () { done(true); }, fallback); else fallback();
    });
}());
