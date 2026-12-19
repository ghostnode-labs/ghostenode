// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostVoice Web – 🎙 Sprachraum (Test) in community.php (Etappe 3 + 4, docs/ghostcommunity-plan.md Abschnitt 2). Keine Inline-Skripte.
 * Eigene Umsetzung nach W3C WebCodecs (AudioEncoder/AudioDecoder, Codec „opus“), Web Audio API (AudioWorklet, AudioBufferSourceNode)
 * und WebSocket API. Ablauf:
 *  • „Verbinden“: Einmal-Token bei der Webseite holen (POST act=voiceweb_token, Sitzung + CSRF über assets/js/csrf.js),
 *    WebSocket zur Brücke öffnen, Token als ERSTE Nachricht schicken (nie in der Adresse). Kein Passwort im Browser.
 *  • Zuhören: je sprechender Person ein Opus-Decoder → eigener Lautstärke-Knoten → kleiner Zeitpuffer (~80 ms).
 *  • Sprechen nur, solange die Taste gedrückt ist (Push-to-Talk). Das Mikrofon wird erst beim ERSTEN Drücken angefragt.
 *    Opus 48 kHz mono, 20-ms-Pakete, unverändert an die Brücke (kein Umkodieren).
 *  • Zustand (verbunden, stumm, taub, spricht) steht immer als Text da – nie nur als Farbe.
 * Etappe 4: Funktionsprüfung beim Start (WebCodecs-Opus Dekoder/Kodierer inkl. 20-ms-Pakete) mit klarer Meldung statt Fehler;
 *  Kanalbaum (POST act=voiceweb_channels, nur freigegebene Kanäle) – Wechsel = neues Token für den gewählten Kanal (act=voiceweb_token + channel);
 *  Stumm (Mikro), Taub (Wiedergabe aus, nur lokal im Browser; schaltet das Mikro mit stumm), Lautstärke je Person (nur lokal, nie gespeichert),
 *  Tasten M (stumm) und D (taub) innerhalb der Karte. Token-/Auth-Logik liegt unverändert auf der Webseite und der Brücke.
 */
(function () {
    'use strict';
    var card = document.getElementById('voiceweb');
    if (!card || card.getAttribute('data-vw') !== '1') return;
    var $ = function (id) { return document.getElementById(id); };
    var bConn = $('vwConnect'), bPtt = $('vwPtt'), bMute = $('vwMute'), bLeave = $('vwLeave'), stateEl = $('vwState'), list = $('vwUsers');
    var T = function (x) { return typeof window.gnT === 'function' ? window.gnT(x) : x; };
    var bDeaf = $('vwDeaf'), selChan = $('vwChan');
    var hasDec = typeof window.AudioDecoder === 'function' && typeof window.EncodedAudioChunk === 'function' && typeof window.AudioContext === 'function';
    var hasEnc = typeof window.AudioEncoder === 'function' && typeof window.AudioData === 'function' && typeof window.AudioWorkletNode === 'function';
    var canDec = hasDec, canEnc = hasEnc, probed = false;   // wird in probe() per isConfigSupported endgültig gesetzt
    var ENC_CFG = { codec: 'opus', sampleRate: 48000, numberOfChannels: 1, bitrate: 32000, opus: { frameDuration: 20000, application: 'voip' } };
    var RATE = 48000, FRAME = 960;   // 20 ms

    var ws = null, ctx = null, me = 0, chanName = '', muted = false, deaf = false, talking = false, lastMsg = '', pingT = null, switching = false, chanId = 0;
    var users = new Map(), decs = new Map(), speaking = new Map(), vols = new Map(), rows = new Map(), order = '';
    var mic = null, enc = null, micBusy = null;

    function say(t) { stateEl.textContent = T(t); }
    function buttons(on) {
        bConn.disabled = on || !canDec; bPtt.disabled = !on || !canEnc; bMute.disabled = !on; bDeaf.disabled = !on; bLeave.disabled = !on;
        if (selChan) selChan.disabled = !canDec || (!on && !!ws);
    }
    function sendJ(o) { if (ws && ws.readyState === 1) ws.send(JSON.stringify(o)); }
    function setMuteUi() { bMute.setAttribute('aria-pressed', muted ? 'true' : 'false'); bMute.textContent = muted ? T('🔇 Mikro: stumm') : T('🎙 Mikro: an'); }
    function setDeafUi() { bDeaf.setAttribute('aria-pressed', deaf ? 'true' : 'false'); bDeaf.textContent = deaf ? T('🔕 Lautsprecher: taub') : T('🔈 Lautsprecher: an'); }

    // ---------------------------------------------------------------- Funktionsprüfung (Etappe 4)
    /** Prüft einmal, ob der Browser Opus über WebCodecs hören (Dekoder) und sprechen (Kodierer, 20-ms-Pakete) kann – nie ein Fehler, immer eine klare Meldung */
    function probe() {
        if (!hasDec) return Promise.resolve();
        var d = AudioDecoder.isConfigSupported({ codec: 'opus', sampleRate: RATE, numberOfChannels: 1 }).then(function (r) { return !!(r && r.supported); }, function () { return false; });
        var e = hasEnc ? AudioEncoder.isConfigSupported(ENC_CFG).then(function (r) {
            // Browser, die „opus.frameDuration“ nicht kennen, geben es in der bestätigten Einstellung nicht zurück → dann lieber nicht senden
            return !!(r && r.supported && r.config && r.config.opus && Number(r.config.opus.frameDuration) === 20000);
        }, function () { return false; }) : Promise.resolve(false);
        return Promise.all([d, e]).then(function (v) { canDec = v[0]; canEnc = canDec && v[1]; });
    }
    function capMsg() {
        if (!hasDec || !canDec) return 'Dein Browser kann den Sprachraum noch nicht (Opus-Audio über WebCodecs fehlt) – bitte einen aktuellen Chrome oder Edge nutzen. Firefox und Safari folgen.';
        if (!canEnc) return 'Dein Browser kann nur zuhören, nicht sprechen (Opus-Kodierer fehlt) – zum Sprechen bitte einen aktuellen Chrome oder Edge nutzen.';
        return '';
    }

    // ---------------------------------------------------------------- Kanalbaum (Etappe 4)
    function post(act, extra) {
        var fd = new FormData(); fd.append('act', act);
        if (extra) Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
        return fetch('community.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { error: 'Antwort nicht lesbar.' }; }); });
    }
    function loadChannels() {
        if (!selChan) return;
        post('voiceweb_channels').then(function (j) {
            if (!j || j.error || !Array.isArray(j.channels)) { selChan.textContent = ''; var o = document.createElement('option'); o.value = '0'; o.textContent = T('Standardkanal'); selChan.appendChild(o); return; }
            var kids = new Map();
            j.channels.forEach(function (c) { var k = c.parent || 0; if (!kids.has(k)) kids.set(k, []); kids.get(k).push(c); });
            selChan.textContent = '';
            var walk = function (pid, depth) {
                (kids.get(pid) || []).forEach(function (c) {
                    var o = document.createElement('option'); o.value = String(c.id);
                    o.textContent = new Array(depth + 1).join('\u2003') + (depth ? '↳ ' : '') + c.name + (c.can_speak ? '' : ' (' + T('nur hören') + ')');
                    if (c.default) o.selected = true;
                    selChan.appendChild(o); if (depth < 12) walk(c.id, depth + 1);
                });
            };
            walk(0, 0);
            if (!selChan.options.length) { var e = document.createElement('option'); e.value = '0'; e.textContent = T('Standardkanal'); selChan.appendChild(e); }
            chanId = parseInt(selChan.value, 10) || 0;
        }).catch(function () { /* Auswahl bleibt leer, Verbinden nutzt den Standardkanal */ });
    }

    // ---------------------------------------------------------------- Personenliste
    function rowFor(u) {
        var r = rows.get(u.session);
        if (r) return r;
        var li = document.createElement('li');
        var n = document.createElement('b');
        var tag = document.createElement('span'); tag.className = 'vw-tag';
        var talk = document.createElement('span'); talk.className = 'vw-talk'; talk.textContent = T('🔊 spricht'); talk.hidden = true;
        var wrap = document.createElement('label'); wrap.className = 'vw-vol';
        var lt = document.createElement('span'); wrap.appendChild(lt);
        var inp = document.createElement('input'); inp.type = 'range'; inp.min = '0'; inp.max = '200'; inp.step = '5'; inp.value = String(vols.has(u.session) ? vols.get(u.session) : 100);
        var out = document.createElement('output'); out.textContent = inp.value + ' %';
        inp.setAttribute('aria-valuetext', inp.value + ' %');
        inp.addEventListener('input', function () {
            var v = parseInt(inp.value, 10) || 0; vols.set(u.session, v); out.textContent = v + ' %'; inp.setAttribute('aria-valuetext', v + ' %');
            var d = decs.get(u.session); if (d && !deaf) d.gain.gain.value = v / 100;
        });
        wrap.appendChild(inp); wrap.appendChild(out);
        li.appendChild(n); li.appendChild(tag); li.appendChild(talk); li.appendChild(wrap);
        r = { li: li, n: n, tag: tag, talk: talk, wrap: wrap, lt: lt, inp: inp };
        rows.set(u.session, r);
        return r;
    }
    function render() {
        var arr = Array.from(users.values()).sort(function (a, b) { return a.me === b.me ? a.name.localeCompare(b.name) : (a.me ? -1 : 1); });
        var key = arr.map(function (u) { return u.session; }).join(',');
        rows.forEach(function (r, s) { if (!users.has(s)) rows.delete(s); });
        arr.forEach(function (u) {
            var r = rowFor(u);
            r.n.textContent = u.name + (u.me ? ' (' + T('du') + ')' : '');
            var tags = [];
            if (u.mute) tags.push(T('vom Server stumm'));
            if (u.self_mute) tags.push(T('stumm'));
            if (u.deaf) tags.push(T('taub'));
            if (u.recording) tags.push(T('nimmt auf'));
            r.tag.textContent = tags.join(' · '); r.tag.hidden = !tags.length;
            r.talk.hidden = !(speaking.has(u.session) || (u.me && talking));
            r.wrap.hidden = !!u.me;
            r.lt.textContent = T('Lautstärke von') + ' ' + u.name;
            r.inp.setAttribute('aria-label', T('Lautstärke von') + ' ' + u.name);
        });
        if (key !== order || list.children.length !== arr.length) {   // nur bei geänderter Reihenfolge neu einhängen (Fokus bleibt sonst am Regler)
            order = key;
            arr.forEach(function (u) { list.appendChild(rows.get(u.session).li); });
            Array.from(list.children).forEach(function (c) { if (!arr.some(function (u) { return rows.get(u.session).li === c; })) list.removeChild(c); });
        }
    }
    function talkMark(session) {
        var had = speaking.has(session);
        clearTimeout(speaking.get(session));
        speaking.set(session, setTimeout(function () { speaking.delete(session); render(); }, 400));
        if (!had) render();
    }

    // ---------------------------------------------------------------- Zuhören
    function decoder(session) {
        var o = decs.get(session);
        if (o) return o;
        var gain = ctx.createGain(); gain.gain.value = deaf ? 0 : (vols.has(session) ? vols.get(session) : 100) / 100; gain.connect(ctx.destination);
        o = { next: 0, ts: 0, gain: gain, d: null };
        o.d = new AudioDecoder({
            output: function (ad) { play(o, ad); },
            error: function () { decs.delete(session); try { gain.disconnect(); } catch (e) { /* egal */ } }
        });
        o.d.configure({ codec: 'opus', sampleRate: RATE, numberOfChannels: 1 });
        decs.set(session, o);
        return o;
    }
    function play(o, ad) {
        try {
            var n = ad.numberOfFrames, f = new Float32Array(n);
            ad.copyTo(f, { planeIndex: 0, format: 'f32-planar' });
            var buf = ctx.createBuffer(1, n, ad.sampleRate);
            buf.copyToChannel(f, 0);
            var src = ctx.createBufferSource(); src.buffer = buf; src.connect(o.gain);
            var now = ctx.currentTime;
            if (o.next < now + 0.02 || o.next > now + 0.5) o.next = now + 0.08;   // kleiner Puffer gegen Schwankungen
            src.start(o.next); o.next += buf.duration;
        } catch (e) { /* ein kaputtes Paket überspringen */ }
        finally { ad.close(); }
    }
    function onAudio(ab) {
        if (!(ab instanceof ArrayBuffer) || ab.byteLength < 7 || !ctx || deaf) return;   // taub: gar nicht erst dekodieren
        var v = new DataView(ab);
        if (v.getUint8(0) !== 1) return;
        var session = v.getUint32(1), data = new Uint8Array(ab, 6);
        var o = decoder(session);
        try { o.d.decode(new EncodedAudioChunk({ type: 'key', timestamp: o.ts, data: data })); o.ts += 20000; } catch (e) { /* Decoder zu */ }
        talkMark(session);
    }

    // ---------------------------------------------------------------- Sprechen
    function startMic() {
        if (mic) return Promise.resolve(true);
        if (micBusy) return micBusy;
        if (!canEnc) { say(capMsg()); return Promise.resolve(false); }
        var cfg = ENC_CFG;
        micBusy = AudioEncoder.isConfigSupported(cfg).then(function (sup) {
            if (!sup || !sup.supported) throw new Error('Opus-Kodierung wird von diesem Browser nicht unterstützt.');
            return navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 } });
        }).then(function (stream) {
            return ctx.audioWorklet.addModule('assets/js/voiceweb-worklet.js').then(function () { return stream; });
        }).then(function (stream) {
            var src = ctx.createMediaStreamSource(stream);
            var node = new AudioWorkletNode(ctx, 'gn-capture');
            var sink = ctx.createGain(); sink.gain.value = 0;   // still, aber im Graphen, damit der Worklet läuft
            src.connect(node); node.connect(sink); sink.connect(ctx.destination);
            enc = new AudioEncoder({
                output: function (chunk) {
                    if (!ws || ws.readyState !== 1) return;
                    var b = new Uint8Array(chunk.byteLength); chunk.copyTo(b); ws.send(b);
                },
                error: function (e) { say(T('Kodierer-Fehler: ') + (e && e.message ? e.message : 'unbekannt')); }
            });
            enc.configure(cfg);
            var acc = new Float32Array(FRAME), fill = 0, ts = 0;
            node.port.onmessage = function (ev) {
                if (!talking) { fill = 0; return; }
                var d = ev.data, i = 0;
                while (i < d.length) {
                    var k = Math.min(FRAME - fill, d.length - i);
                    acc.set(d.subarray(i, i + k), fill); fill += k; i += k;
                    if (fill === FRAME) {
                        enc.encode(new AudioData({ format: 'f32-planar', sampleRate: RATE, numberOfFrames: FRAME, numberOfChannels: 1, timestamp: ts, data: acc }));
                        ts += 20000; acc = new Float32Array(FRAME); fill = 0;
                    }
                }
            };
            mic = { stream: stream, src: src, node: node, sink: sink };
            return true;
        }).catch(function (e) {
            say(e && e.name === 'NotAllowedError' ? 'Mikrofon nicht freigegeben – Zuhören geht weiter.' : T('Mikrofon nicht verfügbar: ') + (e && e.message ? e.message : T('unbekannt')));
            return false;
        }).then(function (ok) { micBusy = null; return ok; });
        return micBusy;
    }
    function stopMic() {
        if (!mic) return;
        try { mic.stream.getTracks().forEach(function (t) { t.stop(); }); mic.src.disconnect(); mic.node.disconnect(); mic.sink.disconnect(); } catch (e) { /* egal */ }
        try { if (enc && enc.state !== 'closed') enc.close(); } catch (e) { /* egal */ }
        mic = null; enc = null;
    }
    var want = false;
    function press(on) {
        want = on;
        if (!ws || ws.readyState !== 1) return;
        if (on) {
            if (muted || deaf || talking) return;
            startMic().then(function (ok) {
                if (!ok || !want || !ws || ws.readyState !== 1) return;
                talking = true; sendJ({ t: 'ptt', on: true });
                bPtt.setAttribute('aria-pressed', 'true'); bPtt.textContent = T('🎤 Du sprichst …');
                render();
            });
        } else if (talking) {
            talking = false;
            try { if (enc && enc.state === 'configured') enc.flush().catch(function () {}); } catch (e) { /* egal */ }
            setTimeout(function () { sendJ({ t: 'ptt', on: false }); }, 40);   // letzte Pakete noch hinaus
            bPtt.setAttribute('aria-pressed', 'false'); bPtt.textContent = T('🎤 Gedrückt halten zum Sprechen');
            render();
        }
    }

    // ---------------------------------------------------------------- Verbindung
    function onJson(s) {
        var j; try { j = JSON.parse(s); } catch (e) { return; }
        switch (j.t) {
            case 'ready':
                me = j.session; chanName = (j.channel && j.channel.name) || '';
                users.clear(); (j.users || []).forEach(function (u) { users.set(u.session, u); });
                buttons(true); render();
                say(T('Verbunden mit') + ' „' + chanName + '“.' + (canEnc ? ' ' + T('Zum Sprechen die Taste gedrückt halten (oder Leertaste auf der Taste). M = Mikro stumm, D = taub.') : ' ' + T('Nur Zuhören – dein Browser kann nicht in Opus kodieren.')));
                pingT = setInterval(function () { sendJ({ t: 'ping' }); }, 20000);
                if (muted) sendJ({ t: 'mute', on: true });
                break;
            case 'user':
                if (j.here) users.set(j.u.session, j.u); else users.delete(j.u.session);
                if (j.u.me) { muted = !!j.u.self_mute; setMuteUi(); }
                render(); break;
            case 'gone': users.delete(j.session); render(); break;
            case 'info': say(String(j.msg || '')); break;
            case 'error': case 'closed': lastMsg = String(j.msg || ''); break;
            default: break;
        }
    }
    function cleanup() {
        clearInterval(pingT); pingT = null; talking = false; want = false;
        stopMic();
        decs.forEach(function (o) { try { o.d.close(); o.gain.disconnect(); } catch (e) { /* egal */ } });
        decs.clear(); users.clear(); speaking.forEach(function (t) { clearTimeout(t); }); speaking.clear(); rows.clear(); order = '';
        while (list.firstChild) list.removeChild(list.firstChild);
        ws = null; muted = false; deaf = false; render(); buttons(false); setMuteUi(); setDeafUi();
        bPtt.setAttribute('aria-pressed', 'false'); bPtt.textContent = T('🎤 Gedrückt halten zum Sprechen');
    }
    function connect() {
        if (ws) return;
        if (!canDec) { say(capMsg()); return; }
        bConn.disabled = true; if (selChan) selChan.disabled = true; lastMsg = ''; say('Verbinde …');
        try { ctx = ctx || new AudioContext({ sampleRate: RATE, latencyHint: 'interactive' }); ctx.resume(); }
        catch (e) { say('Audio im Browser nicht verfügbar.'); buttons(false); return; }
        var extra = {}; var ch = selChan ? parseInt(selChan.value, 10) || 0 : 0; if (ch > 0) extra.channel = String(ch);   // Wechsel = neues Token für genau diesen Kanal
        post('voiceweb_token', extra)
            .then(function (t) {
                if (!t || t.error || !t.url || !t.token) throw new Error((t && t.error) || 'Kein Zugang erhalten.');
                var sock = new WebSocket(t.url);
                sock.binaryType = 'arraybuffer';
                ws = sock;
                sock.onopen = function () { sock.send(JSON.stringify({ t: 'auth', token: t.token })); t.token = ''; };
                sock.onmessage = function (ev) { if (typeof ev.data === 'string') onJson(ev.data); else onAudio(ev.data); };
                sock.onclose = function () {
                    if (ws !== sock) return;
                    cleanup();
                    if (switching) { switching = false; connect(); return; }
                    say(lastMsg || 'Getrennt.');
                };
                sock.onerror = function () { lastMsg = lastMsg || 'Verbindung zum Sprachraum fehlgeschlagen.'; };
            })
            .catch(function (e) { switching = false; say(e.message || 'Verbindung fehlgeschlagen.'); buttons(false); });
    }
    function toggleMute() {
        if (!ws || bMute.disabled) return;
        muted = !muted; if (muted) press(false);
        sendJ({ t: 'mute', on: muted }); setMuteUi();
    }
    function toggleDeaf() {
        if (!ws || bDeaf.disabled) return;
        deaf = !deaf;
        decs.forEach(function (o, sess) { o.gain.gain.value = deaf ? 0 : (vols.has(sess) ? vols.get(sess) : 100) / 100; });
        if (deaf && !muted) toggleMute();   // taub = auch Mikro aus (wie bei Mumble); Zurück bleibt das Mikro aus, bis es bewusst wieder an ist
        setDeafUi(); say(deaf ? 'Lautsprecher aus (taub) – du hörst niemanden, dein Mikro ist stumm.' : 'Lautsprecher wieder an. Das Mikro bleibt stumm, bis du es einschaltest.');
    }

    bConn.addEventListener('click', connect);
    bLeave.addEventListener('click', function () { lastMsg = 'Getrennt.'; switching = false; sendJ({ t: 'bye' }); if (ws) ws.close(1000); });
    bMute.addEventListener('click', toggleMute);
    bDeaf.addEventListener('click', toggleDeaf);
    if (selChan) selChan.addEventListener('change', function () {
        var v = parseInt(selChan.value, 10) || 0; if (v === chanId) return; chanId = v;
        if (ws) { switching = true; lastMsg = ''; say('Wechsle den Kanal …'); sendJ({ t: 'bye' }); try { ws.close(1000); } catch (e) { switching = false; } }
    });
    card.addEventListener('keydown', function (e) {   // Kurztasten nur in dieser Karte, nie in Eingabefeldern, nie mit Strg/Alt/Meta
        if (e.ctrlKey || e.altKey || e.metaKey || e.repeat) return;
        var t = e.target && e.target.tagName; if (t === 'INPUT' || t === 'SELECT' || t === 'TEXTAREA') return;
        var k = (e.key || '').toLowerCase();
        if (k === 'm') { e.preventDefault(); toggleMute(); } else if (k === 'd') { e.preventDefault(); toggleDeaf(); }
    });
    bPtt.addEventListener('pointerdown', function (e) { if (e.button !== 0) return; try { bPtt.setPointerCapture(e.pointerId); } catch (x) { /* egal */ } press(true); });
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (ev) { bPtt.addEventListener(ev, function () { press(false); }); });
    bPtt.addEventListener('keydown', function (e) { if ((e.key === ' ' || e.key === 'Enter') && !e.repeat) { e.preventDefault(); press(true); } });
    bPtt.addEventListener('keyup', function (e) { if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); press(false); } });
    bPtt.addEventListener('blur', function () { press(false); });
    window.addEventListener('pagehide', function () { sendJ({ t: 'bye' }); });

    // Start: Funktionsprüfung, dann Kanalliste
    buttons(false); bConn.disabled = true;
    if (!hasDec) { canDec = false; canEnc = false; buttons(false); say(capMsg()); }
    else probe().then(function () {
        probed = true; buttons(false);
        var m = capMsg(); say(m !== '' ? m : 'Nicht verbunden.');
        if (canDec) loadChannels();
    }, function () { canDec = false; canEnc = false; buttons(false); say(capMsg()); });
})();
