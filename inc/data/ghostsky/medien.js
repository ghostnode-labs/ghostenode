/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostMedia → GhostSky: eine weitere Aktion der gemeinsamen Auswahl (window.mdAuswahl). Übergibt nur die Belege; alles Weitere prüft der Server.
 * Eigene Umsetzung. */
(() => {
    'use strict';
    const nsfw = document.currentScript.dataset.nsfw || '';
    const A = window.mdAuswahl;
    if (!A) return;
    A.aktion({
        id: 'gsw', text: 'In GhostSky posten', symbol: 'senden',
        // nur Quellen mit Weitergabe-Beleg; eigene Ablage und Kanäle nie
        kann: p => !!p.wh && p.provider !== 'eigen' && p.provider !== 'tg',
        tun: posts => {
            if (posts.length > 4) { A.melden('Höchstens 4 Bilder je Beitrag.'); return; }
            sessionStorage.setItem('gswMedien', JSON.stringify({ tokens: posts.map(p => p.wh), nsfw }));
            location.href = 'ghostsky.php?neu=medien';
        },
    });
})();
