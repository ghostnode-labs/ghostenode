// SPDX-License-Identifier: AGPL-3.0-only
// GhostLive (live.php): Player (Safari spielt HLS selbst, sonst hls.js 1.7.4 aus assets/vendor), Kopieren, Seite neu laden, wenn sich der Stand ändert.
(function () {
    'use strict';
    var video = document.getElementById('lv-video'), fail = document.getElementById('lv-fail');

    function broken() { if (fail) fail.hidden = false; }
    if (video) {
        var url = video.getAttribute('data-src');
        var native = video.canPlayType('application/vnd.apple.mpegurl') !== '';
        var apple = /Apple/.test(navigator.vendor || '');
        if (native && (apple || !(window.Hls && window.Hls.isSupported()))) {
            video.src = url;
            video.addEventListener('error', broken);
        } else if (window.Hls && window.Hls.isSupported()) {
            var hls = new window.Hls({ enableWorker: false, autoStartLoad: false });
            hls.on(window.Hls.Events.ERROR, function (ev, data) { if (data && data.fatal) broken(); });
            hls.attachMedia(video);
            hls.loadSource(url);
            // erst beim Abspielen laden: wer nur schaut, ob etwas läuft, verbraucht nichts
            video.addEventListener('play', function () { hls.startLoad(-1); }, { once: true });
        } else {
            broken();
        }
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-copy]'), function (b) {
        var field = document.getElementById(b.getAttribute('data-copy'));
        if (!field || !navigator.clipboard) return;
        b.hidden = false;
        b.addEventListener('click', function () {
            navigator.clipboard.writeText(field.value).then(function () {
                var label = b.querySelector('span'), old = label.textContent;
                label.textContent = 'Kopiert';
                setTimeout(function () { label.textContent = old; }, 2000);
            }, function () { field.select(); });
        });
    });

    // Restzeit läuft mit (ab dem Laden gezählt, unabhängig von der Uhr des Geräts)
    Array.prototype.forEach.call(document.querySelectorAll('[data-rest]'), function (el) {
        var end = Date.now() + 1000 * Number(el.getAttribute('data-rest'));
        setInterval(function () {
            var m = Math.max(0, Math.ceil((end - Date.now()) / 60000));
            el.textContent = (m >= 60 ? Math.floor(m / 60) + ' h ' : '') + (m % 60) + ' min';
        }, 15000);
    });

    // Stand prüfen; nie neu laden, solange ein Schlüssel angezeigt wird oder jemand etwas eintippt
    if (document.body.hasAttribute('data-still')) return;
    var sig = document.body.getAttribute('data-sig');
    setInterval(function () {
        if (document.hidden) return;
        fetch('live.php?s=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                var el = document.activeElement;
                if (!j || typeof j.s !== 'string' || j.s === sig) return;
                if (el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) && !el.readOnly) return;
                if (document.querySelector('.lv-report[open]')) return;
                location.replace('live.php');
            })
            .catch(function () {});
    }, 15000);
})();
