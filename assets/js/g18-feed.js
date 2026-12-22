/* SPDX-License-Identifier: AGPL-3.0-only */
/* g18.php – nach „Zurück“ aus dem Seiten-Zwischenspeicher neu laden, damit der Server den Zugang erneut prüft. */
window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
