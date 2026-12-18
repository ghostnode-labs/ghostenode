/* 🎮 GhostGames: Rückfrage vor dem Absenden (data-confirm) – ohne Inline-Skripte. Eigene Umsetzung. */
document.addEventListener('submit', function (e) {
    var f = e.target, m = f && f.getAttribute ? f.getAttribute('data-confirm') : null;
    if (m && !window.confirm(m)) e.preventDefault();
});
