// SPDX-License-Identifier: AGPL-3.0-only
/* Persönliche Seite (loona.php): Menü auf schmalen Bildschirmen, Rückfragen beim Bearbeiten und drei Spielereien
   (Nase auf der Startseite, Konsole bei Technik, Drop bei Musik). Ohne JavaScript bleibt alles lesbar. */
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

    // Nase: sie ist tabu, auch hier
    var nase = d.querySelector('.lo-nase'), blase = d.querySelector('.lo-blase'), boops = 0, uhr;
    var antworten = ['Hey! Nicht die Nase!', 'Die Nase ist empfindlich.', 'Du machst das mit Absicht, oder?', 'Ha… haa… HATSCHI!', 'Okay, ab zu „Meine Grenzen“ mit dir.'];
    if (nase && blase) {
        nase.hidden = false;
        nase.addEventListener('click', function () {
            blase.hidden = false;
            blase.textContent = antworten[Math.min(boops++, antworten.length - 1)];
            nase.parentNode.classList.remove('lo-boop');
            void nase.offsetWidth;   // Bewegung neu starten
            nase.parentNode.classList.add('lo-boop');
            clearTimeout(uhr);
            uhr = setTimeout(function () { blase.hidden = true; }, 5000);
        });
    }

    // Drop: vier Sekunden Vollgas
    var drop = d.querySelector('[data-drop]');
    if (drop) {
        drop.parentNode.hidden = false;
        drop.addEventListener('click', function () {
            var buehne = drop.closest('.lo-buehnenlicht');
            buehne.classList.add('lo-drop');
            drop.disabled = true;
            setTimeout(function () { buehne.classList.remove('lo-drop'); drop.disabled = false; }, 4000);
        });
    }

    // Konsole: feste Antworten, nichts wird ausgeführt oder verschickt
    var ausgabe = d.querySelector('.lo-konsole code');
    if (ausgabe) {
        var platz = d.createElement('label'), feld = d.createElement('input'), rahmen = ausgabe.parentNode, befehle = {
            hilfe: function () { return Object.keys(befehle).join('  '); },
            whoami: function () { return 'sylvie (online auch: loona)'; },
            uptime: function () { return 'Seit gestern Mittag wach. Glaube ich.'; },
            ls: function () { return 'fertig/  fast-fertig/  morgen-bestimmt/  nicht-anfassen/'; },
            spiele: function () { return 'zelda  minecraft  hytale  gta  forza-horizon'; },
            musik: function () { return 'edm > pop > rock'; },
            boop: function () { return 'boop: Zugriff auf /nase verweigert'; },
            pizza: function () { return 'Wird angenommen. Danke!'; },
            sudo: function () { return 'Netter Versuch.'; },
            date: function () { return new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + ' Uhr. Noch früh.'; },
            leeren: function () { ausgabe.textContent = ''; return ''; }
        };
        platz.className = 'lo-eingabe';
        platz.textContent = 'Tipp was ein, zum Beispiel „hilfe“, und drück Enter';
        feld.type = 'text'; feld.maxLength = 60; feld.autocomplete = 'off'; feld.spellcheck = false;
        feld.setAttribute('autocapitalize', 'off'); feld.setAttribute('enterkeyhint', 'go');
        platz.appendChild(feld);
        rahmen.parentNode.appendChild(platz);
        feld.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || e.isComposing) return;
            var text = feld.value.trim(), wort = text.toLowerCase().split(/\s+/)[0];
            feld.value = '';
            if (!text) return;
            var da = Object.prototype.hasOwnProperty.call(befehle, wort);
            var antwort = da ? befehle[wort]() : wort + ': kenne ich nicht. Versuch mal „hilfe“.';
            if (wort !== 'leeren') ausgabe.textContent = (ausgabe.textContent + '\n$ ' + text + '\n' + antwort).slice(-6000).trimStart();
            rahmen.scrollTop = rahmen.scrollHeight;
        });
    }
})();
