/* SPDX-License-Identifier: AGPL-3.0-only
 * Discord-Live-Widget als Zwei-Klick-Einbettung (gleiches Muster wie YouTube/Twitch in medien.js: der Rahmen entsteht erst nach dem Klick,
 * die Adresse wird aus der geprüften Server-ID gebaut). Es wird bewusst nichts gemerkt – jeder Besuch fragt neu (wie auf der Medien-Seite). */
(function () {
    'use strict';
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-dc-load]');
        if (!b) return;
        var box = b.closest('[data-dc-live]');
        var id = box && box.getAttribute('data-guild');
        if (!id || !/^\d{15,22}$/.test(id)) return;
        var warm = document.documentElement.getAttribute('data-site-theme') === 'warm';
        var f = document.createElement('iframe');
        f.src = 'https://discord.com/widget?id=' + id + '&theme=' + (warm ? 'light' : 'dark');
        f.className = 'dc-frame'; f.title = 'Discord-Server (Live-Widget)';
        f.setAttribute('width', '100%'); f.setAttribute('height', '500');
        f.setAttribute('allowtransparency', 'true'); f.setAttribute('frameborder', '0');
        f.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        f.setAttribute('sandbox', 'allow-popups allow-popups-to-escape-sandbox allow-same-origin allow-scripts');
        box.textContent = ''; box.appendChild(f);
    });
})();
