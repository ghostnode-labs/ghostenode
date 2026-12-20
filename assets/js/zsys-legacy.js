// SPDX-License-Identifier: AGPL-3.0-only
// Zentrale → System: alte Adressen mit Anker (z. B. admin.php?tab=server#sv-su) auf die neue Seite der Karte weiterleiten.
(function () {
  var s = document.currentScript, h = (location.hash || '').replace(/^#/, ''), map;
  if (!s || !h) return;
  try { map = JSON.parse(s.getAttribute('data-map') || '{}'); } catch (e) { return; }
  if (Object.prototype.hasOwnProperty.call(map, h) && !document.getElementById(h)) location.replace(map[h] + '#' + encodeURIComponent(h));
})();
