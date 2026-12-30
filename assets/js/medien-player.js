// SPDX-License-Identifier: AGPL-3.0-only
/* Warteschlange für Kacheln von Quellen, deren Server nur wenige Abrufe gleichzeitig zulässt (<img data-q="Adresse"> ohne src): höchstens 4
 * gleichzeitig, sichtbare zuerst, die nächste erst nach load/error; bei Fehlern später noch einmal (mit etwas Zufall, ohne Platz zu belegen),
 * am Ende ein Platzhalter. */
(() => {
    'use strict';
    const MAX = 4, PAUSE = [800, 1500, 3000, 5000, 8000, 12000], NONE = 'assets/img/box-none.svg';
    const waiting = new Set(), running = new Map();
    let timer = 0, run = 0, seen = null;
    const tileOf = img => img.closest('[data-i]') || img;
    function watch() {
        if (!seen && 'IntersectionObserver' in window) seen = new IntersectionObserver(all => all.forEach(e => { e.target.dataset.sicht = e.isIntersecting ? '1' : ''; }), { rootMargin: '200px' });
        return seen;
    }
    const soon = () => { if (!timer) timer = setTimeout(pump, 60); };   // kurz warten, bis der Beobachter die sichtbaren Kacheln kennt
    function finish(img) { delete img.dataset.q; if (seen) seen.unobserve(tileOf(img)); }
    function pump() {
        clearTimeout(timer); timer = 0;
        running.forEach((off, img) => { if (!img.isConnected) { off(); img.removeAttribute('src'); running.delete(img); } });
        waiting.forEach(img => { if (!img.isConnected) waiting.delete(img); });
        while (running.size < MAX && waiting.size) {
            let next = null;
            for (const img of waiting) if (tileOf(img).dataset.sicht) { next = img; break; }
            if (!next) next = waiting.values().next().value;
            waiting.delete(next);
            start(next);
        }
    }
    function start(img) {
        const n = +img.dataset.n || 0;
        const off = () => { img.removeEventListener('load', ok); img.removeEventListener('error', bad); };
        const ok = () => { off(); running.delete(img); finish(img); pump(); };
        const bad = () => {
            off(); running.delete(img); img.removeAttribute('src');
            if (n >= PAUSE.length) { finish(img); img.src = NONE; }
            else {
                const mine = run;
                img.dataset.n = n + 1;
                setTimeout(() => { if (mine === run && img.isConnected) { waiting.add(img); pump(); } }, PAUSE[n] * (0.6 + Math.random() * 0.8));
            }
            pump();
        };
        running.set(img, off);
        img.addEventListener('load', ok);
        img.addEventListener('error', bad);
        img.src = img.dataset.q + (n ? '&r=' + n : '');
    }
    window.mdReihe = {
        /** alle noch nicht geladenen Kacheln in diesem Raster anstellen */
        add(box) {
            box.querySelectorAll('img[data-q]').forEach(img => {
                if (img.dataset.da) return;
                img.dataset.da = '1';
                if (watch()) seen.observe(tileOf(img));
                waiting.add(img);
            });
            if (waiting.size) soon();
        },
        /** neue Suche oder andere Quelle: alles abbrechen */
        clear() {
            run++;
            running.forEach((off, img) => { off(); img.removeAttribute('src'); });
            running.clear(); waiting.clear();
            if (seen) seen.disconnect();
        },
    };
})();
/* GhostMedia-Player: eigene Bedienung für jedes <video> im Rahmen .gp-box einer Großansicht (.gp-dlg). Eigene Umsetzung mit den Bordmitteln des Browsers (HTMLMediaElement, Vollbild, Bild-in-Bild) – keine Bibliothek.
 * Tasten, sobald der Player angeklickt/fokussiert ist: Leertaste/K, ← → 5 s, J/L 10 s, ↑ ↓ Lautstärke, M, N nächstes, F Vollbild, 0–9. Sonst blättern ← →. */
(() => {
    'use strict';
    const boxes = [...document.querySelectorAll('.gp-box')];
    if (!boxes.length || !('MutationObserver' in window)) return;
    const mem = { get(k) { try { return localStorage.getItem('gp-' + k); } catch (x) { return null; } }, set(k, v) { try { localStorage.setItem('gp-' + k, String(v)); } catch (x) {} } };
    const I = {
        play: 'M8 5v14l11-7z', pause: 'M6 5h4v14H6zM14 5h4v14h-4z', back: 'M11 6v12l-8.5-6zM21 6v12l-8.5-6z', fwd: 'M13 6v12l8.5-6zM3 6v12l8.5-6z',
        vol: 'M3 9v6h4l5 5V4L7 9zM15 8.5v7a4 4 0 0 0 0-7zM15 4v2.2a6 6 0 0 1 0 11.6V20a8 8 0 0 0 0-16z', mute: 'M3 9v6h4l5 5V4L7 9zM21 9.4 19.6 8 17 10.6 14.4 8 13 9.4l2.6 2.6-2.6 2.6 1.4 1.4 2.6-2.6 2.6 2.6 1.4-1.4-2.6-2.6z',
        full: 'M4 4h6v2H6v4H4zM14 4h6v6h-2V6h-4zM4 14h2v4h4v2H4zM18 14h2v6h-6v-2h4z', small: 'M8 4h2v6H4V8h4zM14 4h2v4h4v2h-6zM4 14h6v6H8v-4H4zM14 14h6v2h-4v4h-2z',
        next: 'M5 5v14l10-7zM16 5h3v14h-3z', auto: 'M12 4a8 8 0 0 1 7.7 6h-2.1A6 6 0 1 0 18 13h2A8 8 0 1 1 12 4zM10 8.5v7l5.5-3.5z',
        kino: 'M3 6h18v12H3zm2 2v8h14V8z', pip: 'M3 5h18v14H3zm2 2v10h14V7zm6 4h7v5h-7z'
    };
    const svg = n => '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="' + I[n] + '"/></svg>';
    const btn = (a, icon, label) => '<button type="button" class="gp-b" data-gp="' + a + '" aria-label="' + label + '" title="' + label + '">' + svg(icon) + '</button>';
    const time = s => { s = Math.max(0, Math.floor(s || 0)); const h = Math.floor(s / 3600), m = Math.floor(s / 60) % 60; return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s % 60).padStart(2, '0'); };
    const root = el => el.closest('[role=dialog]');
    const fsEl = () => document.fullscreenElement || document.webkitFullscreenElement || null;
    let seen = Date.now();   // letzte echte Eingabe: nach 2 Stunden ohne läuft nichts mehr von selbst weiter
    ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(n => document.addEventListener(n, e => { if (e.isTrusted) seen = Date.now(); }, { passive: true, capture: true }));
    window.gpSeit = () => Date.now() - seen;   // auch für die Diashow der Seite
    let cur = null, rate = 1, mute = null;   // Tempo und Ton gelten auch für das nächste Video
    const auto = () => { const a = mem.get('auto'); return a === null ? !(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) : a === '1'; };

    function build(v) {
        const w = document.createElement('div'), host = boxes.find(b => b.contains(v));
        w.className = 'gp'; w.tabIndex = 0; w.setAttribute('role', 'group'); w.setAttribute('aria-label', 'Videoplayer');
        v.replaceWith(w); w.append(v);
        v.controls = false; v.removeAttribute('controls'); v.tabIndex = -1;
        w.insertAdjacentHTML('beforeend', '<div class="gp-hint" aria-hidden="true"></div><div class="gp-bar">'
            + '<input type="range" class="gp-seek" min="0" max="0" step="0.1" value="0" aria-label="Stelle im Video">'
            + '<div class="gp-row">' + btn('play', 'play', 'Abspielen') + btn('back', 'back', '10 Sekunden zurück') + btn('fwd', 'fwd', '10 Sekunden vor') + btn('next', 'next', 'Nächstes Video')
            + btn('mute', 'vol', 'Ton aus') + '<input type="range" class="gp-vol" min="0" max="1" step="0.05" aria-label="Lautstärke">'
            + '<span class="gp-time" data-no-i18n>0:00 / 0:00</span><span class="gp-gap"></span>'
            + btn('auto', 'auto', 'Automatisch weiter')
            + '<select class="gp-rate" aria-label="Tempo" data-no-i18n>' + [0.25, 0.5, 0.75, 1, 1.25, 1.5, 2].map(r => '<option value="' + r + '"' + (r === rate ? ' selected' : '') + '>' + String(r).replace('.', ',') + '×</option>').join('') + '</select>'
            + (document.pictureInPictureEnabled ? btn('pip', 'pip', 'Bild in Bild') : '') + btn('kino', 'kino', 'Kinomodus') + btn('full', 'full', 'Vollbild') + '</div></div>');
        const q = s => w.querySelector(s), seek = q('.gp-seek'), vol = q('.gp-vol'), hint = q('.gp-hint');
        let drag = false, idle = 0, hintT = 0, tap = 0, clickT = 0;
        const stop = v.loop, next = () => { const d = document.querySelector('.gn-lock') ? null : root(w);   // Sitzung gesperrt: nie weiter
             return !!d && !d.dispatchEvent(new CustomEvent('gp-next', { cancelable: true })); };   // die Seite blättert (true = es gab ein nächstes)
        let shown = 0;
        const loop = () => { const on = auto(); v.loop = !on && stop; const b = q('[data-gp=auto]'); b.setAttribute('aria-pressed', on ? 'true' : 'false'); b.title = 'Automatisch weiter: ' + (on ? 'an' : 'aus'); };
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
        const volume = x => { v.volume = Math.min(1, Math.max(0, x)); v.muted = mute = v.volume === 0; mem.set('vol', v.volume); };
        const act = {
            play() { if (v.paused) v.play().catch(() => {}); else v.pause(); },
            back() { jump(-10); }, fwd() { jump(10); },
            next() { next(); },
            auto() { mem.set('auto', auto() ? 0 : 1); loop(); say(auto() ? 'Automatisch weiter' : 'Bleibt beim Video'); },
            mute() { v.muted = mute = !v.muted; if (!v.muted && v.volume === 0) v.volume = .5; },
            pip() { if (document.pictureInPictureElement) document.exitPictureInPicture().catch(() => {}); else v.requestPictureInPicture().catch(() => {}); },
            kino() { const on = !root(w).classList.contains('gp-kino'); mem.set('kino', on ? 1 : 0); kino(root(w), on); },
            full() {
                if (fsEl()) (document.exitFullscreen || document.webkitExitFullscreen).call(document);
                else if (host.requestFullscreen) host.requestFullscreen().catch(() => {});   // der Rahmen bleibt beim nächsten Video stehen
                else if (host.webkitRequestFullscreen) host.webkitRequestFullscreen();
                else if (v.webkitEnterFullscreen) v.webkitEnterFullscreen();   // iPhone
            }
        };
        const kept = parseFloat(mem.get('vol')); if (kept > 0 && kept <= 1) v.volume = kept;
        w.addEventListener('click', e => {
            e.stopPropagation();   // nie die Großansicht schließen/blättern
            const b = e.target.closest('[data-gp]');
            if (b) { act[b.dataset.gp](); wake(); return; }
            if (e.target !== v && e.target !== w) return;
            hint.classList.remove('on');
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
        ['pointerup', 'change'].forEach(n => q('.gp-bar').addEventListener(n, e => { if (e.target.closest(n === 'change' ? 'select' : 'input')) setTimeout(() => w.focus({ preventScroll: true }), 0); }));   // nach der Maus gehört der Fokus wieder dem Player
        vol.addEventListener('input', () => volume(+vol.value));
        q('.gp-rate').addEventListener('change', e => { v.playbackRate = rate = +e.target.value; });
        ['timeupdate', 'progress', 'durationchange', 'loadedmetadata', 'seeked', 'emptied'].forEach(n => v.addEventListener(n, draw));
        v.addEventListener('loadedmetadata', () => { v.playbackRate = rate; });
        v.addEventListener('ended', () => {   // sehr kurze Clips erst ein paar Mal zeigen (mindestens 8 s), dann weiter
            if (!auto() || !w.isConnected) return;
            shown += known() ? v.duration / v.playbackRate : 8;
            if (window.gpSeit() > 7200000) { hint.textContent = 'Schaust du noch? Zum Weiterschauen klicken'; hint.classList.add('on'); clearTimeout(hintT); return; }
            if (shown < 8) { v.currentTime = 0; v.play().catch(() => {}); } else next();
        });
        ['play', 'pause', 'ended'].forEach(n => v.addEventListener(n, state)); v.addEventListener('volumechange', sound); v.addEventListener('play', () => hint.classList.remove('on'));
        v.addEventListener('waiting', () => w.classList.add('gp-wait')); ['playing', 'canplay', 'error', 'pause', 'seeked'].forEach(n => v.addEventListener(n, () => w.classList.remove('gp-wait')));
        // Tasten am Player selbst: Seiten-weite Listener (Aktivität, Not-Aus) sehen sie vorher (capture), das Blättern der Galerie nicht mehr
        w.addEventListener('keydown', e => { if (key(e)) e.stopPropagation(); });
        const key = e => {
            const inp = e.target.closest('select');
            if (inp || e.ctrlKey || e.metaKey || e.altKey) return false;
            const k = e.key.length === 1 ? e.key.toLowerCase() : e.key, onBtn = e.target.closest('button');
            if (k === ' ' && onBtn) return true;   // Knopf selbst auslösen lassen
            if (k === ' ' || k === 'k') act.play();
            else if (k === 'ArrowLeft') jump(-5); else if (k === 'ArrowRight') jump(5);
            else if (k === 'j') jump(-10); else if (k === 'l') jump(10);
            else if (k === 'ArrowUp' || k === 'ArrowDown') { volume((v.muted ? 0 : v.volume) + (k === 'ArrowUp' ? .1 : -.1)); say(Math.round(v.volume * 100) + ' %'); }
            else if (k === 'n') next(); else if (k === 'm') act.mute(); else if (k === 'f') act.full();
            else if (/^[0-9]$/.test(k) && known()) { v.currentTime = v.duration * k / 10; draw(); }
            else return false;
            e.preventDefault(); wake(); return true;
        };
        w._full = () => { const on = !!fsEl() && fsEl().contains(w); set('full', on ? 'small' : 'full', on ? 'Vollbild beenden' : 'Vollbild'); };
        if (mute !== null) v.muted = mute;
        loop(); w._full(); draw(); state(); sound();
        return w;
    }
    function kino(dlg, on) { if (dlg) { dlg.classList.toggle('gp-kino', on); const b = dlg.querySelector('[data-gp=kino]'); if (b) b.setAttribute('aria-pressed', on ? 'true' : 'false'); } }
    let hadFocus = false;
    document.addEventListener('gp-next', () => { hadFocus = !!cur && cur.contains(document.activeElement); }, true);
    function scan(box) {
        const v = box.querySelector('video');
        if (v && !v.closest('.gp')) { cur = build(v); if (hadFocus || fsEl() === box) cur.focus({ preventScroll: true }); hadFocus = false; }
        else if (!v) { cur = null; if (!box.firstChild && fsEl() === box) document.exitFullscreen().catch(() => {}); }   // Großansicht zu
        kino(root(box), !!v && mem.get('kino') === '1');   // Kinomodus nur bei Videos – bei Bildern bleibt die Seitenleiste
    }
    boxes.forEach(b => { new MutationObserver(() => scan(b)).observe(b, { childList: true, subtree: true }); scan(b); });
    ['fullscreenchange', 'webkitfullscreenchange'].forEach(n => document.addEventListener(n, () => { if (!cur) return; cur._full(); if (fsEl() && fsEl().contains(cur)) cur.focus({ preventScroll: true }); }));
})();
