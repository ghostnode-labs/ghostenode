/* SPDX-License-Identifier: AGPL-3.0-only */
/* g18.php – beim Verlassen verbergen, nach „Zurück“ aus dem Seiten-Zwischenspeicher neu laden: der Server prüft den Zugang erneut, vorher ist nichts zu sehen. */
window.addEventListener('pagehide', function (e) { if (e.persisted) document.documentElement.style.visibility = 'hidden'; });
window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });

/* Bild-Adressen von GhostSocials gelten nur wenige Minuten. Lädt ein Bild danach nicht mehr, holt ein Neuladen frische (höchstens einmal je Seite). */
(function () {
  var started = Date.now(), done = false;
  document.addEventListener('error', function (e) {
    var img = e.target;
    if (done || !img || img.tagName !== 'IMG' || !img.classList.contains('g18f-img') || img.src.indexOf('/gn/m/') < 0) return;
    if (Date.now() - started < 240000) return;
    done = true;
    location.reload();
  }, true);
})();
