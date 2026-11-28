/* GhostNode – Umschalter „Seiten-Thema“ (GhostNode dunkel / Warm hell). Standard ist immer GhostNode; nur eine ausdrückliche Wahl ändert das.
 * Gemerkt im Browser (localStorage „gnSiteTheme“ = „warm“; kein Eintrag = GhostNode). Angemeldet zusätzlich im Konto (me.php, Aktion „sitetheme“),
 * damit die Wahl auf anderen Geräten gilt. Angewendet wird <html data-site-theme="warm"> – vor dem ersten Zeichnen per kleinem Skript im <head> (inc/core/sitenav.php). */
(function () {
    const root = document.documentElement;
    const cur = () => (root.getAttribute('data-site-theme') === 'warm' ? 'warm' : 'ghostnode');
    function paint() {
        const t = cur();
        document.querySelectorAll('.gn-theme [data-t]').forEach(b => b.setAttribute('aria-pressed', b.dataset.t === t ? 'true' : 'false'));
        const m = document.querySelector('meta[name="theme-color"]'); if (m) m.setAttribute('content', t === 'warm' ? '#faf9f5' : '#040609');
    }
    function set(t, save) {
        if (t === 'warm') root.setAttribute('data-site-theme', 'warm'); else root.removeAttribute('data-site-theme');
        try { if (t === 'warm') localStorage.setItem('gnSiteTheme', 'warm'); else localStorage.removeItem('gnSiteTheme'); } catch (e) { /* ohne Speicher: gilt nur für diese Seite */ }
        paint();
        if (save) { try { fetch('me.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'fetch' }, body: 'action=sitetheme&theme=' + encodeURIComponent(t) }).catch(() => {}); } catch (e) { /* offline */ } }
    }
    document.addEventListener('click', e => {
        const b = e.target.closest && e.target.closest('.gn-theme [data-t]'); if (!b) return;
        const g = b.closest('.gn-theme'); set(b.dataset.t === 'warm' ? 'warm' : 'ghostnode', !!(g && g.dataset.save));
    });
    window.addEventListener('storage', e => { if (e.key === 'gnSiteTheme') set(e.newValue === 'warm' ? 'warm' : 'ghostnode', false); });   // zweiter Tab
    paint();
})();
