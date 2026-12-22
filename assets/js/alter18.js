// SPDX-License-Identifier: AGPL-3.0-only
// 🪪 alter18.php – Ausweis-Vorderseite im Browser schwärzen und als Kopie kennzeichnen; hochgeladen wird NUR das fertige Canvas-Bild.
// Das Original verlässt den Browser nie (das Dateifeld hat keinen Namen, wird also nicht mitgeschickt). Eigene Umsetzung (Canvas-API).
// 🎥 PFLICHT (Besitzerin 2026-12-13): kurzes Video (#a18-vc – ohne Dienst zeigt der Server gar kein Formular): zufällige Aufgabe vom Server (3 Bewegungen mit vom Server vorgegebenen
// Einsatzfenstern), ca. 7 s Kamera (getUserMedia, ohne Ton), bis 20 JPEG-Einzelbilder (≤ 640 px, Zeit in ms) nur im Arbeitsspeicher; die Kamera geht nach der Aufnahme sofort aus. Nichts wird im Browser
// gespeichert (kein Browser-Speicher); die Bilder gehen nur zusammen mit der Kopie und nur mit Einwilligung an den Server. Hochladen erst mit Bild UND Video
// (der Server prüft das ebenfalls). 👁 Vorschau für Besitzerin/RootAdmin (data-preview): Aufgabe nur im Browser gewürfelt, nichts wird gesendet oder gezählt.
(function () {
  'use strict';
  var form = document.getElementById('a18-form');
  document.querySelectorAll('form[data-a18-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (ev) { if (!window.confirm(f.getAttribute('data-a18-confirm'))) ev.preventDefault(); });
  });
  if (!form) return;
  var cv = document.getElementById('a18-canvas'), ctx = cv.getContext('2d');
  var fileIn = document.getElementById('a18-file'), send = document.getElementById('a18-send');
  var stat = document.getElementById('a18-status'), count = document.getElementById('a18-count'), empty = document.getElementById('a18-empty');
  var MAX_OUT = 2400, MAX_IN = 30 * 1024 * 1024, maxBytes = parseInt(form.getAttribute('data-max'), 10) || 8 * 1048576;
  var mark = form.getAttribute('data-mark') || 'KOPIE';
  var base = null, rects = [], drag = null, kb = null, busy = false;
  var preview = form.getAttribute('data-preview') === '1';
  var vc = { frames: null, task: null, stream: null, busy: false, consent: null };
  form.hidden = false;

  function tools(on) {
    form.querySelectorAll('[data-a18]').forEach(function (b) { b.disabled = !on || (b.getAttribute('data-a18') === 'undo' && !rects.length); });
    send.disabled = preview || !on || busy || !vc.frames;   // 🎥 Video ist Pflicht
    count.textContent = on ? (rects.length === 1 ? '1 Bereich geschwärzt' : rects.length + ' Bereiche geschwärzt') : '';
  }
  function today() { var d = new Date(); return ('0' + d.getDate()).slice(-2) + '.' + ('0' + (d.getMonth() + 1)).slice(-2) + '.' + d.getFullYear(); }
  /** Bild + schwarze Rechtecke + Kennzeichnung; preview = Rahmen zum Zeigen (nie im Export) */
  function render(preview) {
    if (!base) return;
    var W = base.width, H = base.height;
    cv.width = W; cv.height = H;
    ctx.drawImage(base, 0, 0);
    ctx.fillStyle = '#000';
    rects.forEach(function (r) { ctx.fillRect(r.x, r.y, r.w, r.h); });
    // Kennzeichnung als Kopie (§ 20 PAuswG): schräg über das ganze Bild + Band unten
    var txt = mark + ' · ' + today(), fs = Math.max(14, Math.round(Math.min(W, H) / 14));
    ctx.save();
    ctx.globalAlpha = 0.24; ctx.fillStyle = '#d00'; ctx.font = 'bold ' + fs + 'px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.translate(W / 2, H / 2); ctx.rotate(-Math.atan2(H, W));
    var diag = Math.sqrt(W * W + H * H);
    for (var y = -diag / 2; y < diag / 2; y += fs * 4) ctx.fillText(txt, 0, y);
    ctx.restore();
    // Band OBEN und schmal (höchstens ~9 % der Höhe): Passbild (beginnt erst bei ~20 %) und maschinenlesbare Zone unten bleiben frei
    var band = Math.min(Math.round(fs * 1.6), Math.round(H * 0.09));
    ctx.fillStyle = 'rgba(0,0,0,.72)'; ctx.fillRect(0, 0, W, band);
    ctx.fillStyle = '#fff'; ctx.font = 'bold ' + Math.max(10, Math.round(band * 0.5)) + 'px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.fillText(txt, W / 2, band / 2, W - 20);
    if (preview) {
      var lw = Math.max(2, Math.round(W / 400));
      if (drag && drag.w && drag.h) { ctx.fillStyle = 'rgba(0,0,0,.6)'; ctx.fillRect(drag.x, drag.y, drag.w, drag.h); }
      if (kb && document.activeElement === cv) { ctx.lineWidth = lw * 2; ctx.strokeStyle = '#38d5e6'; ctx.setLineDash([lw * 4, lw * 3]); ctx.strokeRect(kb.x, kb.y, kb.w, kb.h); ctx.setLineDash([]); }
    }
  }
  function norm(r) { return { x: Math.min(r.x, r.x + r.w), y: Math.min(r.y, r.y + r.h), w: Math.abs(r.w), h: Math.abs(r.h) }; }
  function pos(ev) {
    var b = cv.getBoundingClientRect();
    return { x: Math.max(0, Math.min(cv.width, (ev.clientX - b.left) * cv.width / b.width)), y: Math.max(0, Math.min(cv.height, (ev.clientY - b.top) * cv.height / b.height)) };
  }
  cv.addEventListener('pointerdown', function (ev) {
    if (!base) return;
    ev.preventDefault(); cv.setPointerCapture(ev.pointerId);
    var p = pos(ev); drag = { x: p.x, y: p.y, w: 0, h: 0, sx: p.x, sy: p.y };
  });
  cv.addEventListener('pointermove', function (ev) {
    if (!drag) return;
    var p = pos(ev); drag.x = drag.sx; drag.y = drag.sy; drag.w = p.x - drag.sx; drag.h = p.y - drag.sy;
    var n = norm(drag); drag.x = n.x; drag.y = n.y; drag.w = n.w; drag.h = n.h;
    render(true);
  });
  function endDrag() {
    if (!drag) return;
    if (drag.w > 4 && drag.h > 4) rects.push({ x: drag.x, y: drag.y, w: drag.w, h: drag.h });
    drag = null; render(true); tools(true);
  }
  cv.addEventListener('pointerup', endDrag); cv.addEventListener('pointercancel', endDrag);
  // Tastatur: Rahmen verschieben (Pfeile), Größe (Umschalt + Pfeile), Eingabe/Leertaste schwärzt
  cv.addEventListener('focus', function () { if (base && !kb) kb = { x: base.width * 0.05, y: base.height * 0.05, w: base.width * 0.3, h: base.height * 0.1 }; render(true); });
  cv.addEventListener('blur', function () { render(false); });
  cv.addEventListener('keydown', function (ev) {
    if (!base || !kb) return;
    var sx = base.width * 0.02, sy = base.height * 0.02, k = ev.key, done = true;
    if (k === 'ArrowLeft') { if (ev.shiftKey) kb.w = Math.max(sx, kb.w - sx); else kb.x = Math.max(0, kb.x - sx); }
    else if (k === 'ArrowRight') { if (ev.shiftKey) kb.w = Math.min(base.width - kb.x, kb.w + sx); else kb.x = Math.min(base.width - kb.w, kb.x + sx); }
    else if (k === 'ArrowUp') { if (ev.shiftKey) kb.h = Math.max(sy, kb.h - sy); else kb.y = Math.max(0, kb.y - sy); }
    else if (k === 'ArrowDown') { if (ev.shiftKey) kb.h = Math.min(base.height - kb.y, kb.h + sy); else kb.y = Math.min(base.height - kb.h, kb.y + sy); }
    else if (k === 'Enter' || k === ' ') { rects.push({ x: kb.x, y: kb.y, w: kb.w, h: kb.h }); tools(true); }
    else done = false;
    if (done) { ev.preventDefault(); render(true); }
  });
  form.querySelector('[data-a18="undo"]').addEventListener('click', function () { rects.pop(); render(false); tools(true); });
  form.querySelector('[data-a18="clear"]').addEventListener('click', function () { rects = []; render(false); tools(true); });
  form.querySelector('[data-a18="rotate"]').addEventListener('click', function () {
    var c = document.createElement('canvas'); c.width = base.height; c.height = base.width;
    var x = c.getContext('2d'); x.translate(c.width, 0); x.rotate(Math.PI / 2); x.drawImage(base, 0, 0);
    var H = base.height;
    rects = rects.map(function (r) { return { x: H - (r.y + r.h), y: r.x, w: r.h, h: r.w }; });
    base = c; kb = null; render(false); tools(true);
  });

  function load(file) {
    stat.textContent = '';
    if (!file) return;
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { stat.textContent = '⚠ Nur JPEG, PNG oder WebP.'; return; }
    if (file.size > MAX_IN) { stat.textContent = '⚠ Die Datei ist zu groß.'; return; }
    var url = URL.createObjectURL(file), img = new Image();
    img.onload = function () {
      var s = Math.min(1, MAX_OUT / Math.max(img.naturalWidth, img.naturalHeight));
      var c = document.createElement('canvas'); c.width = Math.max(1, Math.round(img.naturalWidth * s)); c.height = Math.max(1, Math.round(img.naturalHeight * s));
      var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(url);
      base = c; rects = []; kb = null;
      cv.classList.add('has-img'); empty.hidden = true;
      render(false); tools(true);
      stat.textContent = 'Jetzt schwärzen – das Original bleibt in deinem Browser.';
    };
    img.onerror = function () { URL.revokeObjectURL(url); stat.textContent = '⚠ Das Bild ließ sich nicht öffnen.'; };
    img.src = url;
  }
  fileIn.addEventListener('change', function () { load(fileIn.files && fileIn.files[0]); });

  // ---------------------------------------------------------------- 🎥 Video (Pflicht)
  var vcBox = document.getElementById('a18-vc');
  function csrfHeaders() { var m = document.querySelector('meta[name="csrf-token"]'); return Object.assign({ Accept: 'application/json' }, m ? { 'X-CSRF-Token': m.content } : {}); }
  if (vcBox) (function () {
    var MAX_FRAMES = 20, FIRST_MS = 100, SIDE = 640;
    var consent = vc.consent = document.getElementById('a18-vc-consent'), st = document.getElementById('a18-vc-status');
    var bStart = vcBox.querySelector('[data-vc="start"]'), bRec = vcBox.querySelector('[data-vc="rec"]'), bDrop = vcBox.querySelector('[data-vc="drop"]');
    var cam = document.getElementById('a18-cam'), video = document.getElementById('a18-video'), cue = document.getElementById('a18-cue'), prog = document.getElementById('a18-prog');
    var canUse = !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.isSecureContext !== false);
    if (!canUse) st.textContent = '⚠ Dieser Browser erlaubt hier keine Kamera. Das Video ist Pflicht – bitte einen anderen Browser oder ein Gerät mit Kamera nehmen, oder über VRChat bestätigen.';
    function buttons() {
      var on = consent.checked && !vc.busy && canUse;
      bStart.disabled = !on || !!vc.stream;
      bRec.disabled = !on || !vc.stream || !vc.task;
      bDrop.disabled = vc.busy || (!vc.stream && !vc.frames);
      tools(!!base);   // Hochladen erst mit Video
    }
    /** 👁 Vorschau: Aufgabe nur im Browser würfeln (wie vc_task_new, aber ohne Server, ohne Zählung) */
    function demoTask() {
      var all = JSON.parse(vcBox.getAttribute('data-moves') || '{}'), keys = Object.keys(all), r = new Uint32Array(8), moves = [], win = [], t;
      window.crypto.getRandomValues(r);
      for (var i = keys.length - 1; i > 0; i--) { var j = r[i] % (i + 1), x = keys[i]; keys[i] = keys[j]; keys[j] = x; }
      moves = keys.slice(0, 3); t = 1000 + (r[4] % 7) * 100;
      for (var k = 0; k < 3; k++) { win.push([t, t + 1200]); t += 1200 + (4 + r[5 + k] % 6) * 100; }
      return { id: '', moves: moves, win: win, steps: moves.map(function (m) { return all[m]; }), step: 400 };
    }
    function stopCam() {
      if (vc.stream) vc.stream.getTracks().forEach(function (t) { t.stop(); });
      vc.stream = null; video.srcObject = null; cam.hidden = true;
    }
    function drop(msg) { stopCam(); vc.frames = null; vc.task = null; cue.textContent = ''; prog.style.width = '0'; st.textContent = msg; buttons(); }
    function label(i) { var s = vc.task.steps[i]; return s[0] + ' ' + s[1]; }
    function labels() { return vc.task.steps.map(function (s, i) { return label(i); }).join(', dann '); }
    function total() { var w = vc.task.win; return w[w.length - 1][1] + 800; }
    consent.addEventListener('change', function () {
      if (!consent.checked && (vc.stream || vc.frames)) drop('Ohne Einwilligung kein Video – und ohne Video kein Hochladen.');
      buttons();
    });
    bDrop.addEventListener('click', function () { drop('Video verworfen – bitte neu aufnehmen (das Video ist Pflicht).'); });
    window.addEventListener('pagehide', stopCam);
    bStart.addEventListener('click', function () {
      vc.busy = true; buttons(); st.textContent = 'Aufgabe wird geholt …';
      (async function () {
        var j;
        if (preview) j = { ok: true, task: demoTask() };   // 👁 nichts an den Server
        else {
          var fd = new FormData(); fd.append('action', 'vc_task');
          var r = await fetch(form.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin', headers: csrfHeaders() });
          j = await r.json().catch(function () { return { ok: false, msg: 'Unerwartete Antwort (' + r.status + ').' }; });
        }
        if (!j.ok || !j.task) throw new Error(j.msg || 'Keine Aufgabe erhalten.');
        vc.task = j.task; vc.frames = null;
        try { vc.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false }); }
        catch (e) { throw new Error((e && e.name === 'NotAllowedError' ? 'Kamera nicht erlaubt' : 'Keine Kamera gefunden') + ' – das Video ist Pflicht. Bitte die Kamera erlauben (oder ein anderes Gerät nehmen) – oder über VRChat bestätigen.'); }
        video.srcObject = vc.stream; cam.hidden = false; await video.play();
        cue.textContent = 'Deine Aufgabe: ' + labels();
        st.textContent = 'Kamera an. Gesicht mittig, gutes Licht, allein im Bild. Dann „Aufnahme starten“ (ca. ' + Math.round(total() / 1000) + ' s): erst geradeaus, dann ' + labels()
          + ' – jeweils, sobald der Hinweis im Bild erscheint, dazwischen wieder geradeaus.' + (typeof j.task.left === 'number' ? ' (Neue Aufgaben heute noch: ' + j.task.left + ')' : '');
      })().catch(function (e) { stopCam(); vc.task = null; st.textContent = '⚠ ' + e.message; }).then(function () { vc.busy = false; buttons(); });
    });
    var plan = function () {   // Einsatzfenster vom Server: in jedem Fenster eine Bewegung, sonst geradeaus
      var p = [[0, '◎ Geradeaus in die Kamera schauen']];
      vc.task.win.forEach(function (w, i) { p.push([w[0], label(i)]); p.push([w[1], '◎ Wieder geradeaus']); });
      return p;
    };
    function wait(ms) { return new Promise(function (res) { window.setTimeout(res, ms); }); }
    function grab(c, x) {
      var w = video.videoWidth, h = video.videoHeight;
      if (!w || !h) return Promise.resolve(null);
      var s = Math.min(1, SIDE / Math.max(w, h)); c.width = Math.round(w * s); c.height = Math.round(h * s);
      x.drawImage(video, 0, 0, c.width, c.height);   // ungespiegelt (die Vorschau spiegelt nur per CSS)
      return new Promise(function (res) { c.toBlob(res, 'image/jpeg', 0.85); }).then(function (b) {
        return b ? new Promise(function (res) { var fr = new FileReader(); fr.onload = function () { res(String(fr.result).split(',')[1] || null); }; fr.onerror = function () { res(null); }; fr.readAsDataURL(b); }) : null;
      });
    }
    bRec.addEventListener('click', function () {
      vc.busy = true; buttons(); vc.frames = null;
      (async function () {
        for (var n = 3; n > 0; n--) { cue.textContent = 'Gleich geht’s los … ' + n; await wait(1000); }
        var c = document.createElement('canvas'), x = c.getContext('2d'), p = plan(), out = [], t0 = performance.now(), last = -1;
        var tick = window.setInterval(function () {
          var t = performance.now() - t0, cur = p[0][1];
          p.forEach(function (q) { if (t >= q[0]) cur = q[1]; });
          cue.textContent = cur; prog.style.width = Math.min(100, t * 100 / total()) + '%';
        }, 100);
        try {
          var step = vc.task.step || 400, n = Math.min(MAX_FRAMES, Math.floor((total() - FIRST_MS) / step) + 1);
          for (var i = 0; i < n; i++) {
            var due = FIRST_MS + i * step, now = performance.now() - t0;
            if (due > now) await wait(due - now);
            var t = Math.round(performance.now() - t0); if (t <= last) t = last + 1;
            var d = await grab(c, x);
            if (!d) throw new Error('Kein Kamerabild – bitte noch einmal.');
            out.push({ t: t, d: d }); last = t;
          }
        } finally { window.clearInterval(tick); c.width = c.height = 1; }
        stopCam();
        var got = out.length;
        vc.frames = preview ? null : out; out = null; cue.textContent = ''; prog.style.width = '100%';
        st.textContent = preview ? '✓ ' + got + ' Einzelbilder aufgenommen (Vorschau – werden nicht gesendet und gleich verworfen). Die Kamera ist aus.'
          : '✓ ' + got + ' Einzelbilder aufgenommen (nur im Arbeitsspeicher). Die Kamera ist aus. Sie werden mit der Kopie hochgeladen – oder „Video verwerfen“ und neu aufnehmen.';
      })().catch(function (e) { drop('⚠ ' + e.message); }).then(function () { vc.busy = false; buttons(); });
    });
    buttons();
  })();

  function blobOf(q) { return new Promise(function (res) { cv.toBlob(res, 'image/jpeg', q); }); }
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (preview) { stat.textContent = 'Vorschau – Hochladen und Video-Senden sind abgeschaltet.'; return; }
    if (busy || !base) return;
    if (!vc.frames || !vc.task) { stat.textContent = '⚠ Das kurze Video ist Pflicht – bitte zuerst das Video aufnehmen (Schritt 4), dann hochladen.'; return; }
    if (!form.reportValidity()) return;
    if (!rects.length && !window.confirm('Du hast nichts geschwärzt. Trotzdem hochladen? Empfohlen: alles außer Foto, Geburtsdatum und „Gültig bis“ schwärzen.')) return;
    busy = true; tools(true); stat.textContent = 'Wird vorbereitet …';
    render(false);
    (async function () {
      var b = null;
      for (var q of [0.9, 0.8, 0.7, 0.6]) { b = await blobOf(q); if (b && b.size <= maxBytes) break; }
      if (!b || b.size > maxBytes) throw new Error('Das Bild ist zu groß.');
      var fd = new FormData(form);   // ohne das Dateifeld (kein name) – nur Einwilligung, Aktion, CSRF-Token
      fd.append('bild', b, 'ausweis-kopie.jpg');
      // 🎥 Pflicht: nur mit Einwilligung (sonst wurde gar nicht aufgenommen)
      if (!vc.consent || !vc.consent.checked) throw new Error('Für das Video bitte ausdrücklich einwilligen (Art. 9 DSGVO).');
      fd.append('vc', '1'); fd.append('vc_task', vc.task.id); fd.append('vc_frames', JSON.stringify(vc.frames));
      var meta = document.querySelector('meta[name="csrf-token"]');
      stat.textContent = 'Wird hochgeladen …';
      var r = await fetch(form.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin', headers: Object.assign({ Accept: 'application/json' }, meta ? { 'X-CSRF-Token': meta.content } : {}) });
      var j = await r.json().catch(function () { return { ok: false, msg: 'Unerwartete Antwort (' + r.status + ').' }; });
      if (!j.ok) throw new Error(j.msg || 'Fehler');
      base = null; rects = []; ctx.clearRect(0, 0, cv.width, cv.height); cv.width = cv.height = 1; fileIn.value = ''; vc.frames = null; vc.task = null;
      stat.textContent = '✓ ' + j.msg;
      window.setTimeout(function () { window.location.reload(); }, 1200);
    })().catch(function (e) { busy = false; tools(!!base); stat.textContent = '⚠ ' + e.message; });
  });
})();
