/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5: der Teil hinter „#“ (Kopplungs-Code der App: gchat.php#k=…) übersteht die Anmeldung, ohne die Chat-Adresse zu verlassen.
 * Ohne Sitzung (Startseite mit #gch-go): Code nur im sessionStorage DIESER Adresse und dieses Tabs merken, aus der Adresse nehmen, dann zur
 * Hauptseite – sie bekommt ihn nie zu sehen (auch nicht in Rücksprung-Adressen oder Protokollen). Zurück auf der Chat-Seite: wieder anhängen
 * (höchstens 3 Minuten) und sofort löschen.
 * Mit #gch-ask (Anmeldung war schon einmal da) wird nur gemerkt – weiter geht es erst auf Klick. Muss vor allen anderen Skripten laufen; wer den Code liest, nimmt ihn mit replaceState weg.
 */
(function () {
    'use strict';
    var KEY = 'gch-frag', MAX_MS = 180000, CODE = /^#k=[A-Za-z0-9_.~-]{1,200}$/;
    var go = document.getElementById('gch-go'), ask = document.getElementById('gch-ask'), hash = location.hash, store = null;
    try { store = window.sessionStorage; } catch (e) { /* Speicher gesperrt: der Code geht dann verloren, nie nach außen */ }
    var bare = location.pathname + location.search;
    if (go || ask) {
        if (CODE.test(hash) && store) { try { store.setItem(KEY, JSON.stringify([Date.now(), hash])); } catch (e) { /* dito */ } }
        if (hash) history.replaceState(null, '', bare);   // sonst nähme die Weiterleitung ihn mit
        if (go) location.replace(go.href);
        return;
    }
    // „?weiter=1“ / „?neu=1“ gelten nur für diesen einen Aufruf: ein Neuladen nach 401 zählt nicht als Klick
    if (/^\?(weiter|neu)=1$/.test(location.search)) { bare = location.pathname; history.replaceState(null, '', bare + hash); }
    if (!store) return;
    var kept = null;
    try { kept = JSON.parse(store.getItem(KEY)); store.removeItem(KEY); } catch (e) { return; }
    if (!hash && kept && Date.now() - kept[0] < MAX_MS && CODE.test(kept[1])) history.replaceState(null, '', bare + kept[1]);
}());
