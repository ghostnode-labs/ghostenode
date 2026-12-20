/* SPDX-License-Identifier: AGPL-3.0-only */
/* 📜 lizenzen.php – Filterfeld und Art-Chips. Ohne Skript bleibt die ganze Liste sichtbar (Leiste ist bis dahin versteckt). */
(function () {
  'use strict';
  var bar = document.getElementById('lz-bar'), grid = document.getElementById('lz-grid'), q = document.getElementById('lz-q');
  if (!bar || !grid || !q) return;
  bar.hidden = false;
  var kind = '';
  var chips = bar.querySelectorAll('button[data-kind]');
  function apply() {
    var needle = q.value.trim().toLowerCase(), shown = {};
    grid.querySelectorAll('.lz-card').forEach(function (c) {
      var ok = (!kind || c.getAttribute('data-kind') === kind) && (!needle || (c.getAttribute('data-hay') || '').indexOf(needle) !== -1);
      c.hidden = !ok;
      if (ok) shown[c.getAttribute('data-kind')] = true;
    });
    grid.querySelectorAll('.lz-group').forEach(function (h) {
      var k = h.getAttribute('data-kind'), hasEmptyNote = h.querySelector('.lz-empty');
      h.hidden = !(shown[k] || (hasEmptyNote && !needle && (!kind || kind === k)));
    });
    if (window.nxMasonry && typeof window.nxMasonry.refresh === 'function') { try { window.nxMasonry.refresh(); } catch (e) { /* egal */ } }
  }
  chips.forEach(function (b) {
    b.addEventListener('click', function () {
      kind = b.getAttribute('data-kind') || '';
      chips.forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
      apply();
    });
  });
  q.addEventListener('input', apply);
})();
