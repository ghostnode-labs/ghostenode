// SPDX-License-Identifier: AGPL-3.0-only
/* GhostMedia-Player: eigene Bedienung für jedes <video> in der Großansicht (medien.js und nsfw.js bauen das Video, dieses Skript legt die
 * Leiste darüber). Eigene Umsetzung mit den Bordmitteln des Browsers (HTMLMediaElement, Vollbild, Bild-in-Bild) – keine Bibliothek.
 * Tasten, sobald der Player angeklickt/fokussiert ist: Leertaste/K, ← → 5 s, J/L 10 s, ↑ ↓ Lautstärke, M, F Vollbild, 0–9. Sonst blättern ← →. */
(() => {
    'use strict';
    const boxes = ['mdLbMedia', 'lbMedia'].map(i => document.getElementById(i)).filter(Boolean);
    if (!boxes.length || !('MutationObserver' in window)) return;
    const mem = { get(k) { try { return localStorage.getItem('gp-' + k); } catch (x) { return null; } }, set(k, v) { try { localStorage.setItem('gp-' + k, String(v)); } catch (x) {} } };
    const I = {
        play: 'M8 5v14l11-7z', pause: 'M6 5h4v14H6zM14 5h4v14h-4z', back: 'M11 6v12l-8.5-6zM21 6v12l-8.5-6z', fwd: 'M13 6v12l8.5-6zM3 6v12l8.5-6z',
        vol: 'M3 9v6h4l5 5V4L7 9zM15 8.5v7a4 4 0 0 0 0-7zM15 4v2.2a6 6 0 0 1 0 11.6V20a8 8 0 0 0 0-16z', mute: 'M3 9v6h4l5 5V4L7 9zM21 9.4 19.6 8 17 10.6 14.4 8 13 9.4l2.6 2.6-2.6 2.6 1.4 1.4 2.6-2.6 2.6 2.6 1.4-1.4-2.6-2.6z',
        full: 'M4 4h6v2H6v4H4zM14 4h6v6h-2V6h-4zM4 14h2v4h4v2H4zM18 14h2v6h-6v-2h4z', small: 'M8 4h2v6H4V8h4zM14 4h2v4h4v2h-6zM4 14h6v6H8v-4H4zM14 14h6v2h-4v4h-2z',
        kino: 'M3 6h18v12H3zm2 2v8h14V8z', pip: 'M3 5h18v14H3zm2 2v10h14V7zm6 4h7v5h-7z'
    };
    const svg = n => '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="' + I[n] + '"/></svg>';
    const btn = (a, icon, label) => '<button type="button" class="gp-b" data-gp="' + a + '" aria-label="' + label + '" title="' + label + '">' + svg(icon) + '</button>';
    const time = s => { s = Math.max(0, Math.floor(s || 0)); const h = Math.floor(s / 3600), m = Math.floor(s / 60) % 60; return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s % 60).padStart(2, '0'); };
    const root = el => el.closest('[role=dialog]');
    const fsEl = () => document.fullscreenElement || document.webkitFullscreenElement || null;
    let cur = null;

    function build(v) {
        const w = document.createElement('div');
        w.className = 'gp'; w.tabIndex = 0; w.setAttribute('role', 'group'); w.setAttribute('aria-label', 'Videoplayer');
        v.replaceWith(w); w.append(v);
        v.controls = false; v.removeAttribute('controls'); v.tabIndex = -1;
        w.insertAdjacentHTML('beforeend', '<div class="gp-hint" aria-hidden="true"></div><div class="gp-bar">'
            + '<input type="range" class="gp-seek" min="0" max="0" step="0.1" value="0" aria-label="Stelle im Video">'
            + '<div class="gp-row">' + btn('play', 'play', 'Abspielen') + btn('back', 'back', '10 Sekunden zurück') + btn('fwd', 'fwd', '10 Sekunden vor')
            + btn('mute', 'vol', 'Ton aus') + '<input type="range" class="gp-vol" min="0" max="1" step="0.05" aria-label="Lautstärke">'
            + '<span class="gp-time" data-no-i18n>0:00 / 0:00</span><span class="gp-gap"></span>'
            + '<select class="gp-rate" aria-label="Tempo" data-no-i18n>' + [0.25, 0.5, 0.75, 1, 1.25, 1.5, 2].map(r => '<option value="' + r + '"' + (r === 1 ? ' selected' : '') + '>' + String(r).replace('.', ',') + '×</option>').join('') + '</select>'
            + (document.pictureInPictureEnabled ? btn('pip', 'pip', 'Bild in Bild') : '') + btn('kino', 'kino', 'Kinomodus') + btn('full', 'full', 'Vollbild') + '</div></div>');
        const q = s => w.querySelector(s), seek = q('.gp-seek'), vol = q('.gp-vol'), hint = q('.gp-hint');
        let drag = false, idle = 0, hintT = 0, tap = 0, clickT = 0;
        const known = () => isFinite(v.duration) && v.duration > 0;
        const set = (a, icon, label) => { const b = q('[data-gp=' + a + ']'); if (!b || b.getAttribute('aria-label') === label) return; b.innerHTML = svg(icon); b.setAttribute('aria-label', label); b.title = label; };
        const say = s => { hint.textContent = s; hint.classList.add('on'); clearTimeout(hintT); hintT = setTimeout(() => hint.classList.remove('on'), 650); };
        const wake = () => { w.classList.remove('gp-idle'); clearTimeout(idle); idle = setTimeout(() => { if (!v.paused && !drag && !w.querySelector('.gp-bar :focus-visible')) w.classList.add('gp-idle'); }, 2600); };
        const draw = () => {
            const d = known() ? v.duration : 0;
            w.classList.toggle('gp-live', !d);
            seek.max = d; if (!drag) seek.value = v.currentTime;
            const t = drag ? +seek.value : v.currentTime;
            let buf = 0; for (let i = 0; i < v.buffered.length; i++) if (v.buffered.start(i) <= v.currentTime + .5) buf = Math.max(buf, v.buffered.end(i));
            seek.style.setProperty('--gp-p', (d ? t / d * 100 : 0) + '%'); seek.style.setProperty('--gp-l', (d ? Math.min(100, buf / d * 100) : 0) + '%');
            seek.setAttribute('aria-valuetext', time(t) + ' / ' + time(d));
            q('.gp-time').textContent = time(t) + ' / ' + time(d);
        };
        const state = () => { set('play', v.paused ? 'play' : 'pause', v.paused ? 'Abspielen' : 'Pause'); w.classList.toggle('gp-paused', v.paused); wake(); };
        const sound = () => { const off = v.muted || v.volume === 0; set('mute', off ? 'mute' : 'vol', off ? 'Ton an' : 'Ton aus'); vol.value = off ? 0 : v.volume; vol.style.setProperty('--gp-p', vol.value * 100 + '%'); };
        const jump = s => { if (!known()) return; v.currentTime = Math.min(Math.max(0, v.currentTime + s), Math.max(0, v.duration - .1)); say((s > 0 ? '+' : '−') + Math.abs(s) + ' s'); draw(); wake(); };
        const volume = x => { v.volume = Math.min(1, Math.max(0, x)); v.muted = v.volume === 0; mem.set('vol', v.volume); };
        const act = {
            play() { if (v.paused) v.play().catch(() => {}); else v.pause(); },
            back() { jump(-10); }, fwd() { jump(10); },
            mute() { v.muted = !v.muted; if (!v.muted && v.volume === 0) v.volume = .5; },
            pip() { if (document.pictureInPictureElement) document.exitPictureInPicture().catch(() => {}); else v.requestPictureInPicture().catch(() => {}); },
            kino() { const on = !root(w).classList.contains('gp-kino'); mem.set('kino', on ? 1 : 0); kino(root(w), on); },
            full() {
                if (fsEl()) (document.exitFullscreen || document.webkitExitFullscreen).call(document);
                else if (w.requestFullscreen) w.requestFullscreen().catch(() => {});
                else if (w.webkitRequestFullscreen) w.webkitRequestFullscreen();
                else if (v.webkitEnterFullscreen) v.webkitEnterFullscreen();   // iPhone
            }
        };
        const kept = parseFloat(mem.get('vol')); if (kept > 0 && kept <= 1) v.volume = kept;
        w.addEventListener('click', e => {
            e.stopPropagation();   // nie die Großansicht schließen/blättern
            const b = e.target.closest('[data-gp]');
            if (b) { act[b.dataset.gp](); wake(); return; }
            if (e.target !== v && e.target !== w) return;
            w.focus({ preventScroll: true });
            if (e.pointerType === 'touch' || (window.matchMedia && matchMedia('(hover: none)').matches)) {   // Handy: tippen = Leiste, doppelt tippen links/rechts = 10 s
                const now = Date.now(), r = w.getBoundingClientRect(), x = (e.clientX - r.left) / r.width;
                if (now - tap < 320 && (x < .4 || x > .6)) { tap = 0; jump(x < .4 ? -10 : 10); return; }
                tap = now;
                if (w.classList.contains('gp-idle')) wake(); else if (x >= .4 && x <= .6) act.play(); else wake();
                return;
            }
            clearTimeout(clickT);
            if (e.detail > 1) act.full(); else clickT = setTimeout(act.play, 200);
        });
        w.addEventListener('pointermove', wake); w.addEventListener('focusin', wake);
        seek.addEventListener('input', () => { drag = true; draw(); wake(); });
        seek.addEventListener('change', () => { if (known()) v.currentTime = +seek.value; drag = false; draw(); });
        vol.addEventListener('input', () => volume(+vol.value));
        q('.gp-rate').addEventListener('change', e => { v.playbackRate = +e.target.value; });
        ['timeupdate', 'progress', 'durationchange', 'loadedmetadata', 'seeked', 'emptied'].forEach(n => v.addEventListener(n, draw));
        v.addEventListener('loadedmetadata', () => { v.playbackRate = +q('.gp-rate').value; });
        ['play', 'pause', 'ended'].forEach(n => v.addEventListener(n, state)); v.addEventListener('volumechange', sound);
        v.addEventListener('waiting', () => w.classList.add('gp-wait')); ['playing', 'canplay', 'error', 'pause', 'seeked'].forEach(n => v.addEventListener(n, () => w.classList.remove('gp-wait')));
        w._key = e => {
            const inp = e.target.closest('select');
            if (inp || e.ctrlKey || e.metaKey || e.altKey) return false;
            const k = e.key.length === 1 ? e.key.toLowerCase() : e.key, onBtn = e.target.closest('button');
            if (k === ' ' && onBtn) return true;   // Knopf selbst auslösen lassen
            if (k === ' ' || k === 'k') act.play();
            else if (k === 'ArrowLeft') jump(-5); else if (k === 'ArrowRight') jump(5);
            else if (k === 'j') jump(-10); else if (k === 'l') jump(10);
            else if (k === 'ArrowUp' || k === 'ArrowDown') { volume((v.muted ? 0 : v.volume) + (k === 'ArrowUp' ? .1 : -.1)); say(Math.round(v.volume * 100) + ' %'); }
            else if (k === 'm') act.mute(); else if (k === 'f') act.full();
            else if (/^[0-9]$/.test(k) && known()) { v.currentTime = v.duration * k / 10; draw(); }
            else return false;
            e.preventDefault(); wake(); return true;
        };
        w._full = () => set('full', fsEl() === w ? 'small' : 'full', fsEl() === w ? 'Vollbild beenden' : 'Vollbild');
        draw(); state(); sound();
        return w;
    }
    function kino(dlg, on) { if (dlg) { dlg.classList.toggle('gp-kino', on); const b = dlg.querySelector('[data-gp=kino]'); if (b) b.setAttribute('aria-pressed', on ? 'true' : 'false'); } }
    function scan(box) {
        const v = box.querySelector('video');
        if (v && !v.closest('.gp')) cur = build(v);
        else if (!v) cur = null;
        kino(root(box), !!v && mem.get('kino') === '1');   // Kinomodus nur bei Videos – bei Bildern bleibt die Seitenleiste
    }
    boxes.forEach(b => { new MutationObserver(() => scan(b)).observe(b, { childList: true, subtree: true }); scan(b); });
    // vor den Tasten der Galerie: im Player gehören ← → F usw. dem Video
    document.addEventListener('keydown', e => {
        if (!cur || !cur.isConnected || !(cur.contains(e.target) || fsEl() === cur)) return;
        if (cur._key(e)) e.stopImmediatePropagation();
    }, true);
    ['fullscreenchange', 'webkitfullscreenchange'].forEach(n => document.addEventListener(n, () => { if (cur) cur._full(); }));
})();
