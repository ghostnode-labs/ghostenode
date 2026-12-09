/* Furry Hub – lebendiger Avatar: Blinzeln, Atmen, Ohrzucken, Pupillen folgen der Maus, Hüpfen beim Klick.
 * Eigene Umsetzung (nur CSS-Animationen auf den SVG-Gruppen aus sonaSVG() + ein paar Zeitgeber), keine Bibliothek.
 * Alles steht still bei „weniger Bewegung“ (prefers-reduced-motion), unsichtbaren Elementen und verstecktem Tab.
 * Wo ein Element data-fh-anim="full" trägt (Avatar-Werkstatt) gibt es alles, bei "lite" (Community, Pfotenabdrücke,
 * Tamagotchi) nur Blinzeln und Atmen. */
(function () {
    'use strict';
    const mq = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    const fine = window.matchMedia ? window.matchMedia('(hover: hover) and (pointer: fine)') : null;
    const reduced = () => !!(mq && mq.matches);
    const between = (a, b) => a + Math.random() * (b - a);
    const svgOf = root => root.querySelector('svg.fh-sona');
    const items = new Map();
    let pointer = null, raf = 0;

    const io = 'IntersectionObserver' in window
        ? new IntersectionObserver(es => es.forEach(e => { const s = items.get(e.target); if (s) { s.vis = e.isIntersecting; sync(s); } }), { threshold: 0.01 })
        : null;

    function blink(s) {
        const svg = svgOf(s.root); if (!svg) return;
        svg.classList.add('fh-blink');
        setTimeout(() => svg.classList.remove('fh-blink'), 130);
        if (Math.random() < 0.2) setTimeout(() => { svg.classList.add('fh-blink'); setTimeout(() => svg.classList.remove('fh-blink'), 120); }, 260);   // Doppelblinzeln
    }
    function twitch(s) {
        const svg = svgOf(s.root); if (!svg) return;
        const e = svg.querySelector(Math.random() < 0.5 ? '.fh-ear-l' : '.fh-ear-r'); if (!e) return;
        e.classList.add('tw'); setTimeout(() => e.classList.remove('tw'), 450);
    }
    function arm(s) {
        disarm(s);
        const loop = (key, fn, lo, hi) => { s[key] = setTimeout(() => { if (!s.root.isConnected) return destroy(s); if (s.on) fn(s); loop(key, fn, lo, hi); }, between(lo, hi)); };
        loop('tb', blink, 3000, 7000);
        if (s.full) loop('tt', twitch, 6000, 14000);
    }
    function disarm(s) { clearTimeout(s.tb); clearTimeout(s.tt); }
    function sync(s) {
        if (!s.root.isConnected) return destroy(s);
        const calm = reduced(), run = s.vis && !document.hidden && !calm;
        s.root.classList.toggle('fh-live', !calm);
        s.root.classList.toggle('fh-paused', !(s.vis && !document.hidden));
        if (run && !s.on) { s.on = true; arm(s); }
        if (!run && s.on) { s.on = false; disarm(s); }
        if (calm) s.root.style.removeProperty('--lx'), s.root.style.removeProperty('--ly');
    }
    function destroy(s) { disarm(s); if (io) io.unobserve(s.root); items.delete(s.root); }
    function reg(root) {
        if (items.has(root)) return;
        const s = { root, full: root.dataset.fhAnim === 'full', vis: !io, on: false };
        items.set(root, s);
        if (io) io.observe(root);
        if (s.full) root.addEventListener('pointerdown', () => { if (!reduced()) fx(root, 'fh-hop', 520); });
        sync(s);
    }
    function scan(n) {
        if (n.nodeType !== 1) return;
        if (n.hasAttribute('data-fh-anim')) reg(n);
        n.querySelectorAll('[data-fh-anim]').forEach(reg);
    }
    // Klasse kurz setzen (Hüpfen, Aufpoppen)
    function fx(root, cls, ms) { root.classList.remove(cls); void root.offsetWidth; root.classList.add(cls); clearTimeout(root['_t' + cls]); root['_t' + cls] = setTimeout(() => root.classList.remove(cls), ms); }

    // Pupillen folgen dem Zeiger (nur Maus-Geräte, nur sichtbarer „full“-Avatar)
    function follow() {
        raf = 0; if (!pointer) return;
        items.forEach(s => {
            if (!s.full || !s.on) return;
            const r = s.root.getBoundingClientRect(); if (!r.width) return;
            const dx = pointer.x - (r.left + r.width / 2), dy = pointer.y - (r.top + r.height * 0.55), d = Math.hypot(dx, dy) || 1, k = Math.min(1, d / (r.width * 0.9));
            s.root.style.setProperty('--lx', (dx / d * 3 * k).toFixed(2));
            s.root.style.setProperty('--ly', (dy / d * 2.4 * k).toFixed(2));
        });
    }
    if (fine && fine.matches) {
        document.addEventListener('pointermove', e => { if (e.pointerType !== 'mouse' || reduced()) return; pointer = { x: e.clientX, y: e.clientY }; if (!raf) raf = requestAnimationFrame(follow); }, { passive: true });
        document.addEventListener('mouseleave', () => { pointer = null; items.forEach(s => { s.root.style.setProperty('--lx', 0); s.root.style.setProperty('--ly', 0); }); });
    }

    /** Neues SVG weich einblenden (~200 ms), statt hart zu ersetzen (Emotionswechsel). */
    function swap(root, html) {
        finishSwap(root);
        const old = svgOf(root);
        if (!old || reduced() || !root.isConnected || !root.offsetWidth) { root.innerHTML = html; return; }
        const t = document.createElement('div'); t.innerHTML = html;
        const nu = t.firstElementChild; if (!nu) { root.innerHTML = html; return; }
        nu.classList.add('fh-xin'); root.classList.add('fh-xroot'); root.appendChild(nu);
        void nu.getBoundingClientRect(); nu.classList.add('go');
        root._xf = { nu, timer: setTimeout(() => finishSwap(root), 230) };
    }
    function finishSwap(root) {
        const x = root._xf; if (!x) return;
        clearTimeout(x.timer); root._xf = null;
        Array.from(root.children).forEach(c => { if (c !== x.nu) c.remove(); });
        x.nu.classList.remove('fh-xin', 'go'); root.classList.remove('fh-xroot');
    }
    const pop = root => { if (root && !reduced()) fx(root, 'fh-pop', 650); };

    /** Eigenständiges SVG, das ohne Seite animiert (CSS im SVG, keine Skripte). */
    const ANIM_CSS = '.fh-fig{transform-origin:100px 200px;animation:fa-b 4.2s ease-in-out infinite}'
        + '@keyframes fa-b{50%{transform:translateY(-.8px) scale(1.015)}}'
        + '.fh-eye{animation:fa-k 5.3s infinite}@keyframes fa-k{0%,93%,100%{transform:scaleY(1)}95.5%{transform:scaleY(.08)}}'
        + '.fh-ear-l{animation:fa-l 9s infinite}.fh-ear-r{animation:fa-r 13s infinite}'
        + '@keyframes fa-l{0%,90%,100%{transform:rotate(0)}93%{transform:rotate(-9deg)}96%{transform:rotate(3deg)}}'
        + '@keyframes fa-r{0%,92%,100%{transform:rotate(0)}95%{transform:rotate(9deg)}98%{transform:rotate(-3deg)}}'
        + '.fh-charm{animation:fa-s 3.4s ease-in-out infinite}@keyframes fa-s{0%,100%{transform:rotate(-7deg)}50%{transform:rotate(7deg)}}'
        + '@media (prefers-reduced-motion:reduce){*{animation:none!important}}';
    const animatedSVG = svg => svg.replace(/^(<svg[^>]*>)/, '$1<style>' + ANIM_CSS + '</style>');

    document.addEventListener('visibilitychange', () => items.forEach(sync));
    if (mq && mq.addEventListener) mq.addEventListener('change', () => items.forEach(sync));
    const start = () => { scan(document.body); new MutationObserver(ms => ms.forEach(m => m.addedNodes.forEach(scan))).observe(document.body, { childList: true, subtree: true }); };
    if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
    window.FHAnim = { swap, pop, animatedSVG, reduced };
})();
