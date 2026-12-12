/* SPDX-License-Identifier: AGPL-3.0-only
 * Creator-Seiten (creator.php): Großansicht des Portfolios (Lightbox) und Bestätigungsfragen – ohne Inline-Skript.
 * Zählt jede Großansicht einmal je Seitenaufruf (POST action=hit). Eigene Umsetzung. */
(function () {
  var lb = document.getElementById('crLb'); if (!lb || typeof lb.showModal !== 'function') return;
  var th = Array.prototype.slice.call(document.querySelectorAll('.cr-th')), cur = 0, last = null, seen = {};
  function show(i) {
    cur = (i + th.length) % th.length; var a = th[cur];
    document.getElementById('crLbI').src = a.href; document.getElementById('crLbI').alt = a.dataset.title || 'Portfolio-Bild';
    document.getElementById('crLbT').textContent = a.dataset.title || '';
    document.getElementById('crLbC').textContent = a.dataset.cat || '';
    document.getElementById('crLbD').textContent = a.dataset.descr || '';
    var r = document.querySelector('#crLbR input[name=ref]'); if (r) r.value = a.dataset.id;
    if (!seen[a.dataset.id]) { seen[a.dataset.id] = 1; try { var f = new FormData(); f.append('action', 'hit'); f.append('item', a.dataset.id); fetch('creator.php', { method: 'POST', body: f, keepalive: true, credentials: 'same-origin' }); } catch (e) {} }
  }
  th.forEach(function (a, i) { a.addEventListener('click', function (ev) { if (ev.ctrlKey || ev.metaKey || ev.shiftKey) return; ev.preventDefault(); last = a; show(i); lb.showModal(); }); });
  lb.addEventListener('click', function (ev) { var b = ev.target.closest('[data-lb]'); if (b) { var k = b.dataset.lb; if (k === 'close') lb.close(); else show(cur + (k === 'next' ? 1 : -1)); } else if (ev.target === lb) lb.close(); });
  lb.addEventListener('keydown', function (ev) { if (ev.target.closest('textarea, select, input')) return; if (ev.key === 'ArrowRight') show(cur + 1); if (ev.key === 'ArrowLeft') show(cur - 1); });
  lb.addEventListener('close', function () { if (last) last.focus(); });
})();

/* data-confirm an Formularen (z. B. „Bild löschen“) */
document.addEventListener('submit', function (e) { var m = e.target.getAttribute('data-confirm'); if (m && !confirm(m)) e.preventDefault(); });
