// SPDX-License-Identifier: AGPL-3.0-only
/* Persönliche Seite (loona.php): Menü auf schmalen Bildschirmen und Rückfragen beim Bearbeiten. */
(function () {
    'use strict';
    var d = document, knopf = d.querySelector('.lo-knopf-menue'), rand = d.querySelector('.lo-rand');
    function menue(auf) {
        rand.classList.toggle('offen', auf);
        knopf.setAttribute('aria-expanded', auf ? 'true' : 'false');
    }
    if (knopf && rand) {
        d.documentElement.classList.add('lo-js');
        knopf.addEventListener('click', function () { menue(!rand.classList.contains('offen')); });
        d.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && rand.classList.contains('offen')) { menue(false); knopf.focus(); }
        });
    }
    d.addEventListener('submit', function (e) {
        var frage = e.target.getAttribute('data-frage');
        if (frage && !window.confirm(frage)) e.preventDefault();
    });
})();
