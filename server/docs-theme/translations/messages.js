// SPDX-License-Identifier: AGPL-3.0-only
// GhostNode: Texte der Startseite (englisch). Orientierung: customize.dist/translations/messages.js (Tag 2026.10.2, Überschreib-Mechanismus);
// main_catch_phrase wird als HTML eingesetzt (Pages.setHTML in customize.dist/pages.js).
define(['/common/translations/messages.js'], function (Messages) {
    var gnSite = '@GN_SITE@';
    var gnOk = /^https:\/\/[a-z0-9.-]+$/.test(gnSite);
    var links = '<a href="/customize/vorlagen/index.html">Templates to import</a>' +
        (gnOk ? ' · <a href="' + gnSite + '/wiki.php">Help &amp; wiki</a> · <a href="' + gnSite + '/">GhostNode website</a>' : '');
    Messages.main_title = "GhostNode Documents: end-to-end encrypted collaboration";
    Messages.main_catch_phrase = "Welcome to GhostNode Documents!<br>Documents, spreadsheets, kanban and more – end-to-end encrypted, sign in with your GhostNode account.<br>" + links;
    Messages.home_host = "This is the GhostNode document server, powered by CryptPad. Your documents are encrypted in your browser; the server never sees them in plain text. Sign in with your GhostNode account.";
    return Messages;
});
