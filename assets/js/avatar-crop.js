// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * 9.6 Profilbild zuschneiden („Mein Bereich“ → 🖼 Profilbild, inc/modules/avatar_view.php) – eigene Umsetzung ohne Bibliothek.
 * Der Browser schickt das ORIGINAL plus den gewählten Ausschnitt (cx, cy, cs in Pixeln des Originals); der Server schneidet zu und
 * kodiert neu (inc/modules/avatar.php). Bedienung: ziehen (Maus/Touch), Pfeiltasten verschieben, +/− und Regler zoomen.
 * Fursona: das gezeichnete SVG aus dem Furry Hub (gleiche Herkunft) wird hier auf 512 × 512 gerastert und wie ein Upload geschickt.
 */
(function () {
    var form = document.getElementById('av-form');
    if (!form) return;
    var input = form.querySelector('input[type=file]'), wrap = form.querySelector('.av-crop'), stage = form.querySelector('.av-stage');
    var img = stage.querySelector('img'), zoom = form.querySelector('.av-zoom input');
    var st = { nw: 0, nh: 0, min: 1, s: 1, x: 0, y: 0, url: '' };
    var W = function () { return stage.clientWidth || 320; };
    function clamp() {
        var w = W();
        st.x = Math.min(0, Math.max(w - st.nw * st.s, st.x));
        st.y = Math.min(0, Math.max(w - st.nh * st.s, st.y));
    }
    function draw() {
        clamp();
        img.style.transform = 'translate(' + st.x + 'px,' + st.y + 'px) scale(' + st.s + ')';
        var w = W();
        form.elements.cx.value = String(Math.round(-st.x / st.s));
        form.elements.cy.value = String(Math.round(-st.y / st.s));
        form.elements.cs.value = String(Math.round(w / st.s));
    }
    function setZoom(v, cx, cy) {   // v 0..100 → Maßstab min … 4 × min, Mittelpunkt bleibt
        v = Math.max(0, Math.min(100, v));
        var w = W(), old = st.s, ns = st.min * (1 + 3 * v / 100);
        cx = cx === undefined ? w / 2 : cx; cy = cy === undefined ? w / 2 : cy;
        st.x = cx - (cx - st.x) * ns / old; st.y = cy - (cy - st.y) * ns / old; st.s = ns;
        zoom.value = String(Math.round(v));
        draw();
    }
    input.addEventListener('change', function () {
        var f = input.files && input.files[0];
        if (!f || !/^image\/(png|jpeg|webp|gif)$/.test(f.type)) { wrap.hidden = true; return; }
        if (st.url) URL.revokeObjectURL(st.url);
        st.url = URL.createObjectURL(f);
        img.onload = function () {
            st.nw = img.naturalWidth; st.nh = img.naturalHeight;
            wrap.hidden = false;
            var w = W();
            st.min = w / Math.min(st.nw, st.nh); st.s = st.min;
            st.x = (w - st.nw * st.s) / 2; st.y = (w - st.nh * st.s) / 2;
            zoom.value = '0'; draw();
        };
        img.src = st.url;
    });
    zoom.addEventListener('input', function () { setZoom(+zoom.value); });
    var drag = null;
    stage.addEventListener('pointerdown', function (e) { drag = { px: e.clientX, py: e.clientY, x: st.x, y: st.y }; stage.setPointerCapture(e.pointerId); });
    stage.addEventListener('pointermove', function (e) { if (!drag) return; st.x = drag.x + e.clientX - drag.px; st.y = drag.y + e.clientY - drag.py; draw(); });
    stage.addEventListener('pointerup', function () { drag = null; });
    stage.addEventListener('pointercancel', function () { drag = null; });
    stage.addEventListener('wheel', function (e) { e.preventDefault(); var r = stage.getBoundingClientRect(); setZoom(+zoom.value + (e.deltaY < 0 ? 5 : -5), e.clientX - r.left, e.clientY - r.top); }, { passive: false });
    stage.addEventListener('keydown', function (e) {
        var k = e.key, step = e.shiftKey ? 40 : 10;
        if (k === 'ArrowLeft') st.x += step; else if (k === 'ArrowRight') st.x -= step;
        else if (k === 'ArrowUp') st.y += step; else if (k === 'ArrowDown') st.y -= step;
        else if (k === '+' || k === '=') { setZoom(+zoom.value + 5); e.preventDefault(); return; }
        else if (k === '-' || k === '_') { setZoom(+zoom.value - 5); e.preventDefault(); return; }
        else return;
        e.preventDefault(); draw();
    });
    addEventListener('resize', function () { if (!wrap.hidden && st.nw) { var v = +zoom.value; st.min = W() / Math.min(st.nw, st.nh); st.s = st.min; setZoom(v); } });

    // Fursona aus dem Furry Hub: SVG (gleiche Herkunft) → 512 × 512 PNG → als Upload mit Quelle „fursona“
    document.querySelectorAll('[data-act="av-fursona"]').forEach(function (b) {
        b.addEventListener('click', function () {
            if (typeof DataTransfer === 'undefined') { alert('Dein Browser kann das Bild hier nicht übernehmen – lade es im Furry Hub herunter und dann als eigenes Bild hoch.'); return; }
            b.disabled = true;
            var pic = new Image();
            pic.onload = function () {
                var c = document.createElement('canvas'); c.width = 512; c.height = 512;
                var g = c.getContext('2d'), s = Math.max(512 / (pic.naturalWidth || 512), 512 / (pic.naturalHeight || 512));
                g.fillStyle = '#0b121b'; g.fillRect(0, 0, 512, 512);
                g.drawImage(pic, (512 - (pic.naturalWidth || 512) * s) / 2, (512 - (pic.naturalHeight || 512) * s) / 2, (pic.naturalWidth || 512) * s, (pic.naturalHeight || 512) * s);
                c.toBlob(function (blob) {
                    if (!blob) { b.disabled = false; return; }
                    var dt = new DataTransfer(); dt.items.add(new File([blob], 'fursona.png', { type: 'image/png' }));
                    input.files = dt.files;
                    form.elements.src.value = 'fursona'; form.elements.cx.value = '0'; form.elements.cy.value = '0'; form.elements.cs.value = '0';
                    if (form.requestSubmit) form.requestSubmit(); else form.submit();
                }, 'image/png');
            };
            pic.onerror = function () { b.disabled = false; alert('Fursona-Bild nicht ladbar.'); };
            pic.src = b.getAttribute('data-src');
        });
    });
})();
