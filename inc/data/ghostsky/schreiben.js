/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostSky im Browser: Reagieren (sofort sichtbar, bei Fehler zurück), Fenster „Neuer Beitrag“ mit Thread, Bildern, Video, Linkkarte,
 * Übersetzungs-Vorschlag, automatisch gesicherten Entwürfen und Fortsetzen nach Abbruch. Nur auf Klick. Eigene Umsetzung. */
(() => {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const q = (s, r) => r.querySelector(s);
    const dlg = $('gswCompose'), form = $('gswForm'), box = $('gswParts'), tpl = $('gswPartT'), msg = $('gswMsg2'), send = $('gswSend');
    if (!dlg) return;
    const page = window.gswPage;
    let st = null, opener = null, timer = 0, busy = false, dirty = false, saving = Promise.resolve();
    const seg = window.Intl && Intl.Segmenter ? new Intl.Segmenter() : null;
    const length = t => seg ? [...seg.segment(t)].length : [...t].length;
    const token = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');
    const say = t => { msg.textContent = t || ''; };
    async function call(data) {
        const body = data instanceof FormData ? data : new URLSearchParams(data);
        body.set('konto', form.dataset.konto || '');   // das Konto dieser Seite, nicht das zuletzt gespeicherte
        try {
            const r = await fetch('ghostsky.php', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            return await r.json();
        } catch (e) { return { ok: false, error: 'Gerade nicht erreichbar – bitte noch einmal versuchen.', resume: true }; }
    }

    // ---------- Reagieren: sofort umschalten, bei Fehler zurück
    async function toggle(b) {
        if (b.dataset.busy) return;
        const on = b.getAttribute('aria-pressed') !== 'true', n = q('.gsw-n', b), before = n ? n.textContent : '';
        b.dataset.busy = '1';
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (n) n.textContent = String(Math.max(0, +before + (on ? 1 : -1)));
        const p = { act: b.dataset.do, on: on ? '1' : '', rec: b.dataset.rec || '' };
        ['did', 'rkey', 'actor'].forEach(k => { if (b.dataset[k]) p[k] = b.dataset[k]; });
        const j = await call(p);
        delete b.dataset.busy;
        if (j.ok) { b.dataset.rec = j.rec || ''; return; }
        b.setAttribute('aria-pressed', on ? 'false' : 'true');
        if (n) n.textContent = before;
        page.say(j.error || '');
    }

    // ---------- Fenster
    const parts = () => [...box.children];
    function count(part) {
        const ta = q('.gsw-text', part), n = length(ta.value.trim()), c = q('.gsw-cnt', part);
        c.textContent = n + ' / 300';
        c.classList.toggle('over', n > 300);
    }
    function addPart(text) {
        if (parts().length >= 10) return null;
        box.append(tpl.content.cloneNode(true));
        const p = box.lastElementChild;
        p._files = []; p._media = []; p._alts = []; p._video = ''; p._poll = 0;
        q('.gsw-text', p).value = text || '';
        count(p);
        parts().forEach(x => { q('.gsw-partdel', x).hidden = parts().length < 2; });
        return p;
    }
    /** Vorschau mit Alt-Text je Bild bzw. Video */
    function preview(p) {
        const wrap = q('.gsw-prev', p);
        wrap.replaceChildren();
        const items = p._files.map(f => ({ src: URL.createObjectURL(f.file), ref: f })).concat(p._media.map(m => ({ src: m.src, ref: m })));
        items.forEach((it, i) => {
            const fig = document.createElement('figure');
            const img = document.createElement('img'); img.src = it.src; img.alt = '';
            const alt = document.createElement('textarea'); alt.rows = 3; alt.className = 'gsw-alttext'; alt.maxLength = 1000; alt.value = it.ref.alt || '';
            alt.placeholder = 'Bildbeschreibung (Alt-Text)'; alt.setAttribute('aria-label', 'Bildbeschreibung (Alt-Text)');
            alt.addEventListener('input', () => { it.ref.alt = alt.value; });
            const del = document.createElement('button'); del.type = 'button'; del.className = 'gsw-act'; del.textContent = 'Entfernen';
            del.addEventListener('click', () => { p._files = p._files.filter(x => x !== it.ref); p._media = p._media.filter(x => x !== it.ref); preview(p); changed(); });
            alt.readOnly = !!(st && st.partial); del.hidden = alt.readOnly;
            fig.append(img, alt, del);
            wrap.append(fig);
        });
        if (p._videoName) {
            const fig = document.createElement('figure');
            const info = document.createElement('p'); info.className = 'gsw-note'; info.textContent = p._videoState || '';
            const bar = document.createElement('progress'); bar.max = 100; bar.value = p._progress || 0; bar.setAttribute('aria-label', 'Video wird verarbeitet');
            const alt = document.createElement('textarea'); alt.rows = 3; alt.className = 'gsw-alttext'; alt.maxLength = 1000; alt.value = p._videoAlt || '';
            alt.placeholder = 'Videobeschreibung'; alt.setAttribute('aria-label', 'Videobeschreibung');
            alt.addEventListener('input', () => { p._videoAlt = alt.value; });
            const del = document.createElement('button'); del.type = 'button'; del.className = 'gsw-act'; del.textContent = 'Entfernen';
            del.addEventListener('click', () => { clearTimeout(p._poll); p._video = ''; p._videoName = ''; preview(p); });
            alt.readOnly = !!(st && st.partial); del.hidden = alt.readOnly;
            fig.className = 'gsw-vid';
            fig.append(info, bar, alt, del);
            wrap.append(fig);
        }
        // Anhänge des gespeicherten Stands: nur die Zahl, die Dateien liegen beim Server
        if (p._stored && (p._stored.bilder || p._stored.video)) {
            const note = document.createElement('p'); note.className = 'gsw-note gsw-stored';
            const add = t => { const s = document.createElement('span'); s.textContent = t; note.append(s, ' '); };
            if (p._stored.bilder) { add('Bilder im gespeicherten Stand:'); add(String(p._stored.bilder)); }
            if (p._stored.video) add('Mit dem gespeicherten Video.');
            wrap.append(note);
        }
    }
    async function video(p, file) {
        p._videoName = file.name; p._video = ''; p._videoState = 'Video wird hochgeladen …'; p._progress = 0; preview(p);
        const fd = new FormData(); fd.append('act', 'video'); fd.append('video[]', file);
        const j = await call(fd);
        if (!p._videoName || !p.isConnected) return;
        if (!j.ok) { p._videoName = ''; preview(p); say(j.error); return; }
        const poll = async () => {
            const s = await call({ act: 'videostatus', video: j.video });
            if (!p._videoName || !p.isConnected) return;
            if (s.ok && s.state === 'fertig') { p._video = j.video; p._videoState = 'Video ist bereit.'; p._progress = 100; preview(p); return; }
            if (s.ok && s.state === 'fehler') { p._videoName = ''; preview(p); say('Das Video ließ sich nicht verarbeiten.'); return; }
            p._videoState = 'Video wird verarbeitet …'; p._progress = s.progress || p._progress; preview(p);
            p._poll = setTimeout(poll, 2000);
        };
        poll();
    }
    const labels = () => [...form.querySelectorAll('input[name="label"]:checked')].map(c => c.value).join(',');
    /** Sprache: Auswahlliste, unter „andere“ freies Kürzel */
    const language = () => ($('gswLang').value === '*' ? $('gswLangMore').value.trim() : $('gswLang').value);
    function setLanguage(v) {
        const known = [...$('gswLang').options].some(o => o.value === v && v !== '*');
        $('gswLang').value = known ? v : '*';
        $('gswLangMore').value = known ? '' : v;
        $('gswLangMore').closest('label').hidden = known;
    }
    function data() {
        return {
            parts: parts().map(p => ({ text: q('.gsw-text', p).value, card: q('.gsw-cardrow', p).hidden ? '' : q('.gsw-cardurl', p).value.trim(), media: p._media.map(m => m.token) })),
            einmal: st.einmal, labels: labels(), lang: language(), gate: $('gswGate').value, quotes: $('gswQuotes').checked ? '1' : '0', reply: st.reply, quote: st.quote, nsfw: st.nsfw,
        };
    }
    /** Entwurf sichern – nacheinander, damit nie zwei neue entstehen */
    function save() {
        clearTimeout(timer);
        if (!st || !dirty) return saving;
        dirty = false;
        const me = st;
        saving = saving.then(async () => {
            if (me.sent) return;
            const j = await call({ act: 'draft_save', id: me.draft || 0, data: JSON.stringify(me === st ? data() : me.last) });
            if (j.ok) me.draft = j.id;
        });
        return saving;
    }
    function changed() { if (!st) return; dirty = true; st.last = data(); clearTimeout(timer); timer = setTimeout(save, 1500); }

    /** angefangenes Senden: gesendet wird der gespeicherte Stand, darum sind die Texte dann fest */
    function freeze(on) { box.querySelectorAll('.gsw-text, .gsw-alttext').forEach(t => { t.readOnly = on; });
        box.querySelectorAll('.gsw-prev .gsw-act').forEach(b => { b.hidden = on; });
        box.querySelectorAll('.gsw-in-img, .gsw-in-vid').forEach(i => { i.disabled = on; i.closest('label').hidden = on; });
        if (!on) parts().forEach(p => { if (p._stored) { delete p._stored; preview(p); } }); $('gswAddPart').hidden = on; parts().forEach(p => { q('.gsw-partdel', p).hidden = on || parts().length < 2; }); }
    function open(o) {
        o = o || {};
        opener = document.activeElement;
        st = { einmal: o.einmal || token(), partial: !!o.stand, reply: o.reply || '', quote: o.quote || '', nsfw: o.nsfw || '', draft: o.draft || 0, sent: false };
        box.replaceChildren();
        const side = document.querySelector('.gsw-left');
        if (side) side.classList.remove('side-open');
        form.querySelectorAll('input[name="label"]').forEach(c => { c.checked = (o.labels || '').split(',').includes(c.value); c.disabled = false; });
        setLanguage(o.lang !== undefined ? o.lang : ((window.GnI18n && window.GnI18n.lang) || 'de'));
        $('gswGate').value = o.gate || 'all'; $('gswGate').closest('label').hidden = !!st.reply;
        $('gswQuotes').checked = o.quotes !== '0';
        [['gswReplyLine', st.reply], ['gswQuoteLine', st.quote]].forEach(([id, ref]) => { $(id).hidden = !ref; q('b', $(id)).textContent = o.who || ''; });
        (o.parts || [{ text: '' }]).forEach(p => {
            const el = addPart(p.text);
            if (p.card) { q('.gsw-cardrow', el).hidden = false; q('.gsw-cardurl', el).value = p.card; }
            if (p.media && p.media.length) media(el, p.media, st.nsfw);
        });
        send.textContent = st.partial ? 'Fortsetzen' : 'Senden'; send.disabled = false; say(o.hinweis || '');
        freeze(st.partial);
        dlg.hidden = false;
        q('.gsw-text', box.firstElementChild).focus();
    }
    async function close() {
        if (dlg.hidden || busy) return;
        dlg.hidden = true;   // sofort zu, gesichert wird im Hintergrund (die Felder stehen noch)
        const me = st;
        await save();
        parts().forEach(p => clearTimeout(p._poll));
        if (st !== me) return;
        st = null;
        if (opener && opener.isConnected) opener.focus();
        if (page.current() === 'drafts') page.reload();
    }
    /** Bilder aus GhostMedia: Vorschau, Quelle als Vorschlag, 18+-Pflicht */
    async function media(p, tokens, nsfw) {
        say('Bilder werden geholt …');
        p._loading = true;   // bis die Bilder da sind, nichts senden
        const j = await call({ act: 'medien', tokens: JSON.stringify(tokens), nsfw });
        p._loading = false;
        if (!p.isConnected) return;
        if (!j.ok) { say(j.error); return; }
        say('');
        p._media = j.images.map((src, i) => ({ src, token: tokens[i], alt: '' }));
        const ta = q('.gsw-text', p);
        if (!ta.value && j.suggestion) { ta.value = j.suggestion; count(p); }
        if (j.adult) {
            st.nsfw = '1';
            const boxes = [...form.querySelectorAll('input[name="label"]')];
            if (boxes.length && !boxes.some(c => c.checked)) boxes.find(c => c.value === 'porn').checked = true;
        }
        preview(p);
    }

    async function submit() {
        if (busy) return;
        const over = parts().some(p => length(q('.gsw-text', p).value.trim()) > 300);
        if (over) { say('Der Text ist zu lang (höchstens 300 Zeichen).'); return; }
        if (parts().some(p => p._loading)) { say('Bilder werden geholt …'); return; }
        if (parts().some(p => p._videoName && !p._video)) { say('Das Video ist noch nicht fertig verarbeitet.'); return; }
        const missing = parts().some(p => p._files.concat(p._media).some(x => !(x.alt || '').trim()));
        if (missing && !st.altAsked) { st.altAsked = true; say('Bei mindestens einem Bild fehlt die Beschreibung. Noch einmal „Senden“ klicken, um trotzdem zu senden.'); return; }
        busy = true; send.disabled = true; say('Wird gesendet …');
        clearTimeout(timer);
        // vorher sichern: geht die Antwort verloren, trägt der Entwurf schon die Kennung und setzt fort
        dirty = true;
        await save();
        const d = data(), fd = new FormData();
        fd.append('act', 'publish'); fd.append('einmal', st.einmal); fd.append('draft', st.draft || 0);
        if (st.bestaetigt) fd.append('stand', st.bestaetigt);
        if (st.partial) fd.append('weiter', '1');   // „Fortsetzen“: der Server baut dann nie still neu auf
        ['labels', 'lang', 'gate', 'quotes', 'reply', 'quote', 'nsfw'].forEach(k => fd.append(k, d[k]));
        parts().forEach((p, i) => {
            d.parts[i].video = p._video;
            d.parts[i].alts = p._video ? [p._videoAlt || ''] : p._files.concat(p._media).map(x => x.alt || '');
            p._files.forEach(f => fd.append('img' + i + '[]', f.file));
        });
        fd.append('parts', JSON.stringify(d.parts));
        const j = await call(fd);
        busy = false; send.disabled = false;
        if (j.ok) {
            st.sent = true; dirty = false; dlg.hidden = true; st = null;
            page.say('Gesendet.'); page.reload();
            return;
        }
        say(j.error || '');
        if (j.zusatz) { const s = document.createElement('span'); s.textContent = j.zusatz; msg.append(' ', s); }
        // der Server hat schon etwas mit einem anderen Stand: genau den anzeigen und bestätigen lassen
        if (j.stand) {
            st.bestaetigt = j.stand;
            // so viele Teile wie im gespeicherten Stand, mit genau dessen Texten
            parts().slice(j.texte.length).forEach(p => p.remove());
            while (parts().length < j.texte.length && addPart('')) { /* auffüllen */ }
            parts().forEach((p, i) => {
                q('.gsw-text', p).value = j.texte[i]; count(p);
                // eigene Dateien im Fenster gehören nicht zum gespeicherten Stand: weg damit, dafür die Zahl zeigen
                clearTimeout(p._poll);
                p._files = []; p._media = []; p._video = ''; p._videoName = '';
                p._stored = j.anhang && j.anhang[i];
                preview(p);
            });
        }
        // ein Teil ist (vielleicht) schon online: dieselbe Kennung setzt fort, auch später aus dem Entwurf.
        // Ist das Netz weg, meldet call() selbst resume=true (das Fenster steht dann auf „Fortsetzen“).
        // Nur Antworten ohne das Feld (z. B. Seite gesperrt) ändern nichts.
        if (j.resume === undefined) return;
        st.partial = !!j.resume;
        if (!st.partial) delete st.bestaetigt;
        send.textContent = st.partial ? 'Fortsetzen' : 'Senden';
        freeze(st.partial);
        if (st.partial) { dirty = true; save(); }
    }

    document.addEventListener('click', async e => {
        const t = e.target.closest('button');
        if (!t) return;
        const p = t.closest('.gsw-part');
        if (t.classList.contains('gsw-do')) toggle(t);
        else if (t.classList.contains('gsw-compose')) open(t.dataset.kind === 'reply' ? { reply: t.dataset.ref, who: t.dataset.who } : { quote: t.dataset.ref, who: t.dataset.who });
        else if (t.classList.contains('gsw-del')) {
            if (!window.confirm('Diesen Beitrag wirklich löschen?')) return;
            const j = await call({ act: 'delete', did: t.dataset.did, rkey: t.dataset.rkey });
            if (j.ok) { const a = t.closest('.gsw-post'); if (a) a.remove(); page.say('Beitrag gelöscht.'); } else page.say(j.error);
        } else if (t.id === 'gswNew') open();
        else if (t.id === 'gswClose') close();
        else if (t.id === 'gswAddPart') { const n = addPart(''); if (n) { q('.gsw-text', n).focus(); changed(); } }
        else if (t.classList.contains('gsw-draft-open')) {
            const j = await call({ act: 'draft_load', id: t.dataset.id });
            if (j.ok) open(Object.assign({}, j.data, { draft: j.id, stand: j.stand, hinweis: j.hinweis })); else page.say(j.error);
        } else if (t.classList.contains('gsw-draft-del')) {
            if (!window.confirm('Diesen Entwurf löschen?')) return;
            await call({ act: 'draft_delete', id: t.dataset.id });
            page.reload();
        } else if (!p) return;
        else if (t.classList.contains('gsw-partdel')) { clearTimeout(p._poll); p.remove(); parts().forEach(x => { q('.gsw-partdel', x).hidden = parts().length < 2; }); changed(); }
        else if (t.classList.contains('gsw-cardbtn')) {
            const row = q('.gsw-cardrow', p), url = q('.gsw-cardurl', p);
            if (row.hidden) {
                row.hidden = false;
                const m = q('.gsw-text', p).value.match(/https?:\/\/[^\s<>"]+/);
                if (m && !url.value) url.value = m[0];
                url.focus();
                if (!url.value) return;
            }
            const info = q('.gsw-cardinfo', p);
            info.textContent = '…';
            const j = await call({ act: 'card', url: url.value.trim() });
            info.textContent = j.ok ? j.title + (j.description ? ' – ' + j.description.slice(0, 160) : '') : j.error;
            changed();
        } else if (t.classList.contains('gsw-suggest')) {
            const s = q('.gsw-sugg', p);
            t.disabled = true;
            const j = await call({ act: 'vorschlag', text: q('.gsw-text', p).value, target: $('gswTarget').value, labels: labels(), nsfw: st.nsfw, reply: st.reply, quote: st.quote });
            t.disabled = false;
            if (j.ok) { s.hidden = false; q('.gsw-suggtext', s).textContent = j.text; } else say(j.error);
        } else if (t.classList.contains('gsw-use')) {
            q('.gsw-text', p).value = q('.gsw-suggtext', p).textContent;
            q('.gsw-sugg', p).hidden = true; count(p); changed();
        }
    });
    form.addEventListener('submit', e => { e.preventDefault(); submit(); });
    form.addEventListener('input', e => {
        const p = e.target.closest('.gsw-part');
        if (e.target.classList.contains('gsw-text')) count(p);
        if (e.target.type !== 'file') changed();
    });
    form.addEventListener('change', e => {
        const p = e.target.closest('.gsw-part');
        if (e.target.id === 'gswLang') { const other = e.target.value === '*'; $('gswLangMore').closest('label').hidden = !other; if (other) $('gswLangMore').focus(); changed(); return; }
        if (e.target.classList.contains('gsw-in-img')) {
            if (p._videoName) { say('Bilder und Video zusammen gehen nicht.'); }
            else {
                p._files = p._files.concat([...e.target.files].map(file => ({ file, alt: '' }))).slice(0, 4 - p._media.length);
                preview(p);
            }
            e.target.value = '';
        } else if (e.target.classList.contains('gsw-in-vid') && e.target.files[0]) {
            if (p._files.length || p._media.length) say('Bilder und Video zusammen gehen nicht.'); else video(p, e.target.files[0]);
            e.target.value = '';
        } else changed();
    });
    document.addEventListener('keydown', e => {
        if (dlg.hidden) return;
        if (e.key === 'Escape') { close(); return; }
        if (e.key !== 'Tab') return;
        // Fokus bleibt im Fenster
        const f = [...form.querySelectorAll('button, textarea, input, select')].filter(x => !x.disabled && x.offsetParent);
        const first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    window.addEventListener('pagehide', () => { if (st && dirty) save(); });

    // Übernahme aus GhostMedia
    if (new URLSearchParams(location.search).get('neu') === 'medien') {
        let m = null;
        try { m = JSON.parse(sessionStorage.getItem('gswMedien') || 'null'); } catch (e) { m = null; }
        sessionStorage.removeItem('gswMedien');
        history.replaceState(history.state, '', 'ghostsky.php');
        if (m && Array.isArray(m.tokens) && m.tokens.length) open({ nsfw: m.nsfw, parts: [{ text: '', media: m.tokens }] });
    }
})();
