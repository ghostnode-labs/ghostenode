/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B9 – Oberfläche für Bilder und Sprachnachrichten: Anzeige (nur Rasterbilder, nie SVG/HTML), Vergrößern, Aufnehmen,
 * Anhören vor dem Senden. Alles Entschlüsselte liegt nur als Blob-Adresse im Speicher und wird wieder freigegeben (Unterhaltung wechseln,
 * Sperren, Not-Aus). Vorher laden: gchat-ui-kit.js, gchat-media.js. ctx wie in gchat-ui.js. Verhalten wie VRC Nexus
 * renderer/js/nexus-chatvoice.js (eigener Code GhostNode).
 */
(function (root) {
    'use strict';
    const K = root.GChatUIKit, M = root.GChatMedia, { T, h, clear, iconButton, button } = K;
    const CACHE_MAX = 24, PANIC_MS = 8000;
    const REC_TYPES = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/webm'];
    const clock = ms => { const s = Math.max(0, Math.round(ms / 1000)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); };
    const recType = () => (root.MediaRecorder && root.MediaRecorder.isTypeSupported ? REC_TYPES.find(x => root.MediaRecorder.isTypeSupported(x)) || '' : '');

    /** host: { conv(), replyFor(), sent() (nach dem Senden), draft(), rerender(), nameOf(m) } */
    function create(ctx, host) {
        const cache = new Map();   // Blob-Nummer → { node, url }
        let timer = null, gen = 0, rec = null, preview = null, bar = null, observer = null, sending = false;

        let dialogs = 0;   // eigene offene Fenster (Großbild, Sende-Vorschau) – nie die einer anderen Ansicht
        const ownDialog = () => dialogs > 0;
        const busy = () => cache.size > 0 || !!rec || !!preview || ownDialog();
        const showDialog = o => { dialogs++; watch(); return K.dialog(o).then(v => { dialogs--; return v; }); };
        function watch() {
            if (timer || !busy()) return;
            timer = root.setInterval(async () => {
                if (!busy()) { root.clearInterval(timer); timer = null; return; }
                try { const s = await ctx.net.call('state', {}); if (s.panic) panic(); } catch (e) { /* beim nächsten Mal */ }
            }, PANIC_MS);
        }
        /** Not-Aus: Aufnahme weg, Wiedergabe aus, Großbild und Sende-Vorschau sofort zu, Entschlüsseltes aus dem Speicher */
        function panic() {
            ctx.panic = true;
            if (ownDialog()) K.closeDialog(null);
            release();
            ctx.fail({ message: root.GChatCore.TEXT.panic });
            host.rerender();
        }
        function drop(id) {
            const e = cache.get(id);
            if (!e) return;
            const audio = e.node.querySelector('audio');
            if (audio) { audio.pause(); audio.removeAttribute('src'); audio.load(); }
            if (e.url) root.URL.revokeObjectURL(e.url);
            cache.delete(id);
        }
        function release() {
            gen++;
            for (const id of [...cache.keys()]) drop(id);
            stopRecording(true);
            dropPreview();
            if (observer) { observer.disconnect(); observer = null; }
        }

        // ------------------------------------------------------------ Anzeige
        const errorText = e => T((e && e.message) || M.TEXT.image);
        const altOf = m => K.safeText(m.text).trim().slice(0, 300) || T('Bild von {name}, {zeit}', { name: host.nameOf(m), zeit: K.dateTime(m.at) });
        const note = (text, cls) => h('p', { class: 'gc-note-line' + (cls ? ' ' + cls : '') }, text);

        async function loadInto(entry, m, show) {
            const mine = gen;
            try {
                const x = await ctx.chat.attachment(m);
                if (mine !== gen || !cache.has(entry.id)) return;
                entry.url = root.URL.createObjectURL(new root.Blob([x.bytes], { type: x.mime }));
                show(entry.url, x.mime);
            } catch (e) {
                if (mine !== gen) return;
                if (e.code === 'panic') { panic(); return; }
                entry.started = false;
                clear(entry.node).append(note(errorText(e), 'gc-warn'), button(T('Erneut versuchen'), () => { entry.started = true; clear(entry.node).append(note(T('Wird geladen …'))); loadInto(entry, m, show); }, { class: 'small' }));
            }
        }
        function enlarge(entry, alt) {
            showDialog({ title: T('Bild'), focusTitle: true, body: [h('img', { class: 'gc-bigimg', src: entry.url, alt })], actions: [{ label: T('Schließen'), value: null }] });
        }
        function imageNode(entry, m) {
            const alt = altOf(m);
            entry.node.append(note(T('Bild wird geladen …')));
            entry.load = () => loadInto(entry, m, url => {
                const img = h('img', { class: 'gc-photo', src: url, alt, decoding: 'async' });
                img.addEventListener('error', () => { clear(entry.node).append(note(T(M.TEXT.image), 'gc-warn')); }, { once: true });
                clear(entry.node).append(h('button', { type: 'button', class: 'gc-imgbtn', 'aria-label': T('Bild vergrößern: {alt}', { alt }), onclick: () => enlarge(entry, alt) }, img));
            });
            if (root.IntersectionObserver) {
                observer = observer || new root.IntersectionObserver(list => {
                    for (const x of list) {
                        if (!x.isIntersecting) continue;
                        observer.unobserve(x.target);
                        const e = [...cache.values()].find(c => c.node === x.target);
                        if (e && !e.started) { e.started = true; e.load(); }
                    }
                }, { rootMargin: '200px' });
                observer.observe(entry.node);
            } else { entry.started = true; entry.load(); }
        }
        function voiceNode(entry, m) {
            const length = clock(m.voice.d);
            const play = button(T('Sprachnachricht anhören ({dauer})', { dauer: length }), () => {
                entry.started = true;
                clear(entry.node).append(note(T('Wird geladen …')));
                loadInto(entry, m, (url, mime) => {
                    const audio = h('audio', { class: 'gc-audio', controls: true, preload: 'auto', src: url, 'aria-label': T('Sprachnachricht, {dauer}', { dauer: length }) });
                    clear(entry.node).append(audio, h('span', { class: 'gc-hint' }, length));
                    if (!audio.canPlayType(mime)) { clear(entry.node).append(note(T('Dieser Browser kann dieses Format nicht abspielen. Hör es in der App an.'), 'gc-warn')); return; }
                    audio.addEventListener('error', () => {   // Hinweis und neuer Versuch (ein einmaliger Abspielfehler darf die Nachricht nicht unhörbar machen)
                        if (cache.get(entry.id) !== entry) return;
                        if (entry.url) { root.URL.revokeObjectURL(entry.url); entry.url = ''; }
                        entry.started = false;
                        clear(entry.node).append(note(T('Die Sprachnachricht konnte nicht abgespielt werden. Prüfe die Tonausgabe (Lautsprecher oder Kopfhörer) und versuch es noch einmal.'), 'gc-warn'));
                        voiceNode(entry, m);
                    }, { once: true });
                    const p = audio.play();
                    if (p && p.catch) p.catch(() => { /* Start erst per Klick */ });
                    audio.focus();
                });
            });
            entry.node.append(play);
        }
        /** Baustein für eine Nachricht mit Anhang; bleibt beim Neuzeichnen derselbe (sonst bräche die Wiedergabe ab) */
        function bubble(m) {
            const meta = m.img || m.voice;
            if (!M || !meta) return null;
            if (ctx.panic) return note(T('Not-Aus: Bilder und Sprachnachrichten sind gerade gesperrt.'), 'gc-warn');
            let e = cache.get(meta.b);
            if (!e) {
                e = { id: meta.b, node: h('div', { class: 'gc-att' }), url: '', started: false, at: Date.now() };
                cache.set(meta.b, e);
                if (m.img) imageNode(e, m); else voiceNode(e, m);
                while (cache.size > CACHE_MAX) { const old = [...cache.values()].find(x => !x.node.isConnected && x !== e); if (!old) break; drop(old.id); }
                watch();
            }
            return e.node;
        }
        /** Anhänge gelöschter oder verschwundener Nachrichten freigeben */
        function keep(list) {
            const have = new Set(list.map(m => (!m.deleted && !m.sys && (m.img || m.voice) ? (m.img || m.voice).b : '')));
            for (const id of [...cache.keys()]) if (!have.has(id)) drop(id);
        }

        // ------------------------------------------------------------ Bild senden
        function pickImage() {
            const conv = host.conv();
            const input = h('input', { type: 'file', accept: M.IMG_MIMES.join(','), class: 'gc-sr', 'aria-hidden': 'true', tabindex: '-1' });
            input.addEventListener('change', async () => {
                const file = input.files && input.files[0];
                input.remove();
                if (!file || host.conv() !== conv) return;
                try {
                    const s = await ctx.net.call('state', {});
                    if (s.panic) { panic(); return; }
                    const p = await M.prepareImage(file);
                    if (host.conv() !== conv) return;
                    imageDialog(conv, p);
                } catch (e) { ctx.fail(e); }
            });
            document.body.append(input);
            input.click();
        }
        function imageDialog(conv, p) {
            const url = root.URL.createObjectURL(new root.Blob([p.bytes], { type: p.mime })), reply = host.replyFor();
            const caption = h('textarea', { rows: '2', maxlength: '4000', value: host.draft() });
            const err = h('p', { class: 'gc-error', role: 'alert' });
            showDialog({
                title: T('Bild senden'),
                body: [h('img', { class: 'gc-preview', src: url, alt: T('Vorschau des gewählten Bildes') }),
                    p.animated ? h('p', { class: 'gc-hint' }, T('Bewegte Bilder werden als Standbild gesendet.')) : null,
                    h('p', { class: 'gc-hint' }, T('Das Bild wird verkleinert und neu gespeichert: Aufnahmeort und Kameradaten fallen dabei weg.')),
                    K.field(T('Beschreibung (freiwillig)'), caption, T('Wird mitgeschickt und dient als Bildbeschreibung für Vorleseprogramme.')), err],
                actions: [{ label: T('Abbrechen'), value: null }, {
                    label: T('Senden'), primary: true, run: async () => {
                        if (sending) return false;
                        sending = true;
                        err.textContent = '';
                        try { await ctx.chat.sendImage(conv, p.bytes, caption.value.trim(), reply); }
                        catch (e) { err.textContent = T(e.message); return false; }
                        finally { sending = false; }
                        root.setTimeout(() => host.sent(conv), 0);
                        return true;
                    },
                }],
            }).then(() => root.URL.revokeObjectURL(url));
        }

        // ------------------------------------------------------------ Sprache aufnehmen
        const release2 = stream => { if (stream) stream.getTracks().forEach(t => t.stop()); };
        function paintBar() {
            if (!bar) return;
            clear(bar);
            bar.hidden = !(rec || preview);
            if (rec) {
                const time = h('span', { class: 'gc-rectime' }, clock(Date.now() - rec.t0));
                rec.time = time;
                bar.append(h('p', { class: 'gc-rec', role: 'status' }, T('Aufnahme läuft'), ' ', time, ' / ' + clock(M.VOICE_MS)),
                    h('div', { class: 'gc-actions' }, button(T('Fertig'), () => stopRecording(false), { class: 'primary' }), button(T('Abbrechen'), () => stopRecording(true))));
            } else if (preview) {
                bar.append(h('p', {}, T('Sprachnachricht, {dauer}', { dauer: clock(preview.d) })), preview.audio,
                    h('div', { class: 'gc-actions' }, button(T('Senden'), sendPreview, { class: 'primary' }), button(T('Verwerfen'), () => { dropPreview(); paintBar(); })));
            }
        }
        function dropPreview() {
            if (!preview) return;
            preview.audio.pause();
            preview.audio.removeAttribute('src');
            root.URL.revokeObjectURL(preview.url);
            preview = null;
            paintBar();
        }
        function stopRecording(cancel) {
            const r = rec;
            if (!r) return;
            r.cancel = r.cancel || cancel;
            root.clearInterval(r.timer);
            if (!r.recorder) { rec = null; paintBar(); return; }
            try { if (r.recorder.state !== 'inactive') r.recorder.stop(); else finish(r); } catch (e) { finish(r); }
            if (cancel) { rec = null; release2(r.stream); paintBar(); }
        }
        async function finish(r) {
            if (rec === r) rec = null;
            release2(r.stream);
            paintBar();
            if (r.cancel || r.conv !== host.conv()) return;
            const d = Math.min(M.VOICE_MS, Date.now() - r.t0);
            if (d < 700) { ctx.fail({ message: 'Zu kurz aufgenommen.' }); return; }
            const bytes = new Uint8Array(await new root.Blob(r.chunks).arrayBuffer()), mime = M.sniffVoice(bytes);
            if (!mime || bytes.length > M.VOICE_MAX) { ctx.fail({ message: mime ? M.TEXT.big2 : M.TEXT.nope }); return; }
            const url = root.URL.createObjectURL(new root.Blob([bytes], { type: mime }));
            preview = { bytes, d, url, conv: r.conv, audio: h('audio', { class: 'gc-audio', controls: true, src: url, 'aria-label': T('Aufnahme anhören') }) };
            watch();
            paintBar();
            const b = bar && bar.querySelector('button');
            if (b) b.focus();
        }
        async function record() {
            const conv = host.conv();
            if (rec || preview) return;
            const type = recType();
            if (!type || !root.navigator.mediaDevices) { K.info(T('Aufnahme nicht möglich'), [T('Dieser Browser kann keine Sprachnachrichten in einem Format aufnehmen, das die App abspielt (WebM oder Ogg mit Opus). Safari kann das je nach Version nicht. Text und Bilder gehen.')]); return; }
            const r = rec = { conv, cancel: false, chunks: [], t0: Date.now() };
            const mine = gen;
            paintBar();
            try {
                const s = await ctx.net.call('state', {});
                if (s.panic) { panic(); return; }
                if (rec !== r || mine !== gen) return;
                r.stream = await root.navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
            } catch (e) {
                if (rec === r) rec = null;
                paintBar();
                ctx.fail({ message: e && e.name === 'NotAllowedError' ? 'Kein Zugriff auf das Mikrofon. Erlaube es in den Einstellungen des Browsers.' : 'Das Mikrofon lässt sich nicht öffnen.' });
                return;
            }
            // inzwischen abgebrochen oder gesperrt: Mikrofon sofort wieder zu
            if (rec !== r || mine !== gen || conv !== host.conv()) { release2(r.stream); if (rec === r) rec = null; paintBar(); return; }
            try {
                r.recorder = new root.MediaRecorder(r.stream, { mimeType: type, audioBitsPerSecond: 32000 });
                r.recorder.ondataavailable = e => { if (e.data && e.data.size) r.chunks.push(e.data); };
                r.recorder.onstop = () => { if (!r.cancel) finish(r); };
                r.t0 = Date.now();
                r.recorder.start(1000);
            } catch (e) { release2(r.stream); rec = null; paintBar(); ctx.fail({ message: 'Das Mikrofon lässt sich nicht öffnen.' }); return; }
            r.timer = root.setInterval(() => {
                if (r.time) r.time.textContent = clock(Date.now() - r.t0);
                if (Date.now() - r.t0 >= M.VOICE_MS) stopRecording(false);
            }, 250);
            watch();
            paintBar();
            const b = bar && bar.querySelector('button');
            if (b) b.focus();
        }
        /** Spitzenwerte für die Wellenform der App; klappt das Dekodieren nicht, ohne */
        async function waveOf(bytes) {
            const AC = root.AudioContext || root.webkitAudioContext;
            if (!AC) return '';
            const ac = new AC();
            try { return M.waveOf((await ac.decodeAudioData(bytes.slice().buffer)).getChannelData(0)); }
            catch (e) { return ''; }
            finally { if (ac.close) ac.close().catch(() => {}); }
        }
        async function sendPreview() {
            const p = preview;
            if (!p || sending || p.conv !== host.conv()) return;
            sending = true;
            try {
                await ctx.chat.sendVoice(p.conv, p.bytes, p.d, await waveOf(p.bytes));
                if (preview === p) dropPreview();
                host.sent(p.conv);
            } catch (e) { if (e.code === 'panic') panic(); else ctx.fail(e); }
            finally { sending = false; paintBar(); }
        }

        /** nach dem Ende des Not-Aus nur auf Klick wieder freigeben (ohne Neuladen) */
        async function recheck() {
            let s;
            try { s = await ctx.net.call('state', {}); } catch (e) { ctx.fail(e); return; }
            if (s.panic) { ctx.fail({ message: root.GChatCore.TEXT.panic }); return; }
            ctx.panic = false;
            for (const x of root.document.querySelectorAll('.gc-quietnote')) x.hidden = true;
            K.announce(T('Bilder und Sprachnachrichten sind wieder frei.'));
            host.rerender();
        }
        /** Knöpfe und Aufnahmeleiste für die Eingabezeile */
        function composer() {
            bar = h('div', { class: 'gc-recbar', hidden: true });
            const off = ctx.panic;
            const img = iconButton('bild', T('Bild senden'), pickImage, { disabled: off });
            const mic = iconButton('mikro', T('Sprachnachricht aufnehmen'), record, { disabled: off });
            paintBar();
            const stop = off ? h('div', { class: 'gc-panicbar', role: 'status' }, h('p', {}, T('Not-Aus: Bilder und Sprachnachrichten sind gerade gesperrt. Ist er vorbei, lade die Seite neu oder prüfe erneut.')), button(T('Erneut prüfen'), recheck, { class: 'small' })) : null;
            return { buttons: [img, mic], bar, stop };
        }
        return { bubble, keep, composer, release, panic };
    }
    root.GChatUIMedia = { create };
}(window));
