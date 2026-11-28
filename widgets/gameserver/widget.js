/* 🎮 Gameserver: Rückfrage vor Stopp/Neustart/Schlüssel entfernen (läuft vor dem allgemeinen data-wg-action-Klick) */
document.addEventListener('click', e => {
    const b = e.target.closest('.wg-type-gameserver [data-wg-action][data-confirm]');
    if (b && !confirm(b.dataset.confirm)) { e.preventDefault(); e.stopImmediatePropagation(); }
}, true);
Widgets.register('gameserver', function () {});
