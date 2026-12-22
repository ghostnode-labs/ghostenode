/* SPDX-License-Identifier: AGPL-3.0-only */
/* g18.php – beim Verlassen verbergen, nach „Zurück“ aus dem Seiten-Zwischenspeicher neu laden: der Server prüft den Zugang erneut, vorher ist nichts zu sehen. */
window.addEventListener('pagehide', function (e) { if (e.persisted) document.documentElement.style.visibility = 'hidden'; });
window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
