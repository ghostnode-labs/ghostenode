/* Alte Anmeldung (VRC Nexus, Push): nur noch ein Verweis auf den einen Service Worker sw.js, damit vorhandene Anmeldungen weiter Meldungen
 * anzeigen. Neu angemeldet wird nur sw.js; beim nächsten Seitenbesuch ersetzt es diese Datei von selbst (das Push-Abo bleibt dabei erhalten).
 * Die ?v=…-Kennung umgeht einen alten Zwischenspeicher des Browsers. */
importScripts('sw.js?v=2');
