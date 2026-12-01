// SPDX-License-Identifier: GPL-3.0-or-later
// GhostNode-Look für Roundcube: dunkler Modus als Vorgabe. Elastic merkt sich die Wahl im Cookie „colorMode“ (dark|light);
// gibt es das Cookie noch nicht, setzen wir „dark“ – wer im Menü auf hell stellt, bleibt hell. Eigener Code, keine Abhängigkeiten.
(function () {
    'use strict';
    try {
        if (!/(?:^|;\s*)colorMode=/.test(document.cookie)) {
            document.cookie = 'colorMode=dark; path=/; max-age=31536000; SameSite=Lax; Secure';
            document.documentElement.classList.add('dark-mode');
        }
    } catch (e) { /* ohne Cookies bleibt die Vorgabe von Elastic */ }
})();
