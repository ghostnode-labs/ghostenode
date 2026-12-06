// SPDX-License-Identifier: AGPL-3.0-only
// GhostNode: Texte der Startseite (deutsch). Orientierung: customize.dist/translations/messages.de.js (Tag 2026.10.2, Überschreib-Mechanismus);
// customize.dist/pages.js setzt main_catch_phrase als HTML ein (Pages.setHTML) – darum dürfen hier Links stehen.
define(['/common/translations/messages.de.js'], function (Messages) {
    // Platzhalter @GN_SITE@ setzt „ghostnode docs“ beim Einspielen ein (nur gültige Hauptdomain); sonst entfallen die Links zur Webseite.
    var gnSite = '@GN_SITE@';
    var gnOk = /^https:\/\/[a-z0-9.-]+$/.test(gnSite);
    var links = '<a href="/customize/vorlagen/index.html">Vorlagen zum Importieren</a>' +
        (gnOk ? ' · <a href="' + gnSite + '/wiki.php">Hilfe &amp; Wiki</a> · <a href="' + gnSite + '/">GhostNode-Webseite</a>' : '');
    Messages.main_title = "GhostNode Dokumente: Ende-zu-Ende verschlüsselt zusammenarbeiten";
    Messages.main_catch_phrase = "Willkommen bei GhostNode Dokumente!<br>Texte, Tabellen, Kanban und mehr – Ende-zu-Ende verschlüsselt, anmelden mit deinem GhostNode-Konto.<br>" + links;
    Messages.home_host = "Das ist der GhostNode-Dokumentenserver auf Basis von CryptPad. Deine Dokumente werden schon in deinem Browser verschlüsselt; der Server sieht sie nie im Klartext. Die Anmeldung erfolgt mit deinem GhostNode-Konto.";
    return Messages;
});
