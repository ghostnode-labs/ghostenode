/* SPDX-License-Identifier: AGPL-3.0-only
 * Video-Downloader (YouTube/Twitch) in GhostMedia – nur im HTML freigeschalteter Konten. Kasten in der rechten Leiste, Knopf auf YouTube-Kacheln
 * und in der Großansicht, Live-Zeilen; Karte „Kanäle mit Erlaubnis“ (Besitzerin). Eigene Umsetzung. Der Server prüft alles selbst. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    let D;
    try { D = JSON.parse($('#vdlData').textContent); } catch (e) { return; }
    const box = $('#vdlBox');
    if (!box) return;
    // Übersetzungen dieses Kastens stehen nicht im öffentlichen Wörterbuch, sondern nur hier – ins geladene Wörterbuch einhängen
    const words = () => {
        const d = window.SiteDict || (window.SiteDictExtra = window.SiteDictExtra || {});
        Object.entries(D.i18n || {}).forEach(([l, m]) => { d[l] = Object.assign({}, d[l] || {}, m); });
        if (window.GnI18n && window.GnI18n.lang !== 'de') window.GnI18n.set(window.GnI18n.lang);
    };
    words();
    window.addEventListener('load', words);
    const el = (tag, props, kids) => {
        const n = Object.assign(document.createElement(tag), props || {});
        (kids || []).forEach(k => n.append(k));
        return n;
    };
    const icon = name => window.gnUiEl ? window.gnUiEl(name) : document.createTextNode('');
    const form = $('#vdlForm'), msg = $('#vdlMsg'), list = $('#vdlList'), ziel = $('#vdlZiel');
    const setText = (n, v) => { if (n.textContent !== v) n.textContent = v; };
    const say = (t, bad) => { setText(msg, t); msg.classList.toggle('bad', !!bad); };

    function api(act, data) {
        const body = new URLSearchParams();
        body.append('act', act);
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v ?? ''));
        return fetch('medien.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body }).then(async r => {
            let j; try { j = await r.json(); } catch (e) { throw Object.assign(new Error('Unerwartete Antwort (HTTP ' + r.status + ').'), { status: r.status }); }
            if (!r.ok || j.error) throw Object.assign(new Error(j.error || 'Fehler ' + r.status), { status: r.status });
            return j;
        });
    }

    function send(url) {
        const data = { url, qual: $('#vdlQual').value, ziel: ziel ? ziel.value : 'geraet' };
        const A = data.ziel === 'speicher' ? window.mdAblage : null;
        return (A && A.ready ? A.ready() : Promise.resolve()).then(() => {
            if (A && A.folder) {
                const f = A.folder();
                if (f === null) return say('Bitte oben einen Namen für den neuen Ordner eingeben.', true);
                data.ordner = f;
            }
            say('Wird eingereiht …');
            return api('vdl_add', data).then(r => { say(r.msg); show(r.stand); return r; });
        }).catch(x => say(x.message, true));
    }
    form.addEventListener('submit', e => {
        e.preventDefault();
        const i = $('#vdlUrl');
        send(i.value.trim()).then(r => { if (r) i.value = ''; });
    });
    if (ziel) ziel.addEventListener('change', () => { $('#vdlOrdnerHint').hidden = ziel.value !== 'speicher'; });

    // ---------- Live-Zeilen
    const ST = { neu: 'Wartet', laedt: 'Lädt gerade', fertig: 'Bereit', da: 'War schon da', fehler: 'Fehler' };
    const size = b => b >= 1073741824 ? (b / 1073741824).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' GB'
        : b >= 1048576 ? (b / 1048576).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB' : b > 0 ? Math.ceil(b / 1024) + ' KB' : '';
    const rows = new Map();
    let timer = 0, visible = true, first = null, stopped = false, pending = false;

    function progress(li, x) {
        if (x.status !== 'laedt') { if (li._bar) { li._bar.remove(); li._txt.remove(); li._bar = null; } return; }
        if (!li._bar) {
            li._bar = el('div', { className: 'mda-prog' }, [el('span')]);
            li._bar.setAttribute('role', 'progressbar');
            li._bar.setAttribute('aria-label', x.name);
            li._bar.setAttribute('aria-valuemin', '0');
            li._bar.setAttribute('aria-valuemax', '100');
            li._txt = el('small', { className: 'mda-progtxt' });
            li.insertBefore(li._bar, li._acts);
            li.insertBefore(li._txt, li._acts);
        }
        // Speicher-Ziel: erste Hälfte von der Quelle, zweite in den Speicher; Gerät: nur die erste
        const p = x.lauf, put = !!p && p.phase === 'ablegen', half = x.ziel === 'speicher' ? 50 : 100, known = !!p && p.gesamt > 0;
        const pct = Math.min(99, Math.floor((put ? 50 : 0) + (known ? p.bytes / p.gesamt : 0) * half));
        li._bar.classList.toggle('offen', !known);
        li._bar.firstChild.style.width = known ? pct + '%' : '';
        if (known) li._bar.setAttribute('aria-valuenow', pct); else li._bar.removeAttribute('aria-valuenow');
        const k = x.id + (put ? 'b' : 'a');
        if (p && (!first || first.k !== k || p.bytes < first.b)) first = { k, b: p.bytes, z: p.zeit };
        const sec = p ? p.zeit - first.z : 0, speed = sec >= 0.4 ? (p.bytes - first.b) / sec : 0;
        const left = speed > 0 && known ? Math.ceil((p.gesamt - p.bytes) / speed) : 0;
        li._txt.replaceChildren(el('span', { textContent: put ? 'In den Speicher' : 'Von der Quelle' }), ...[known ? (size(p.bytes) || '0 KB') + ' / ' + size(p.gesamt) : p ? size(p.bytes) : '', speed ? size(speed) + '/s' : '',
            left > 1 ? (left >= 60 ? Math.ceil(left / 60) + ' min' : left + ' s') : ''].filter(Boolean).map(v => { const n = el('span', { textContent: v }); n.dataset.noI18n = ''; return n; }));
        setText(li._st, known ? pct + ' %' : ST.laedt);
    }
    function actions(li, x) {
        const sig = x.status + '|' + (x.holen || '') + '|' + x.grund + '|' + x.bytes;
        if (li._sig === sig) return;   // nur bei Änderungen neu bauen, sonst geht der Fokus verloren
        li._sig = sig;
        const kids = [];
        if (x.holen) {
            const a = el('a', { className: 'btn btn-sm btn-gold', href: x.holen, textContent: 'Auf mein Gerät' });
            a.setAttribute('download', '');
            kids.push(a);
        }
        const del = el('button', { type: 'button', className: 'btn btn-sm', textContent: x.status === 'neu' || x.status === 'laedt' ? 'Abbrechen' : x.holen ? 'Löschen' : 'Ausblenden' });
        del.setAttribute('aria-label', del.textContent + ': ' + x.name);
        del.addEventListener('click', () => api('vdl_delete', { id: x.id }).then(r => show(r.stand)).catch(e => say(e.message, true)));
        kids.push(del);
        li._acts.replaceChildren(...kids);
        li._note.textContent = x.grund || (x.holen ? [size(x.bytes), 'wird ' + new Date(x.bis * 1000).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }) + ' gelöscht'].filter(Boolean).join(' · ')
            : x.status === 'fertig' && x.ziel === 'speicher' ? 'In deinem Speicher · ' + size(x.bytes) : x.status === 'fertig' ? 'Datei gelöscht (24 Stunden vorbei).' : '');
        li._note.hidden = !li._note.textContent;
    }
    function show(s) {
        if (!s) return;
        const ids = new Set(s.live.map(x => x.id));
        rows.forEach((li, id) => { if (!ids.has(id)) { li.remove(); rows.delete(id); } });
        s.live.forEach((x, i) => {
            let li = rows.get(x.id);
            if (!li) {
                li = el('li', {}, [el('b'), el('span', { className: 'mda-logst' }), el('small'), el('div', { className: 'vdl-acts' })]);
                li.firstChild.dataset.noI18n = '';
                [, li._st, li._note, li._acts] = li.children;
                rows.set(x.id, li);
            }
            li.className = 'st-' + (ST[x.status] ? x.status : 'neu');
            setText(li.firstChild, x.name);
            if (x.status !== 'laedt') setText(li._st, x.status === 'fertig' && x.ziel === 'speicher' ? 'Gespeichert' : ST[x.status] || x.status);
            progress(li, x);
            actions(li, x);
            if (list.children[i] !== li) list.insertBefore(li, list.children[i] || null);
        });
        pending = s.offen > 0;
        if (pending) schedule(!visible ? 6000 : s.live.some(x => x.status === 'laedt') ? 1000 : 3000);
    }
    function schedule(ms) {
        clearTimeout(timer);
        if (stopped) return;
        timer = setTimeout(() => {
            if (document.hidden || document.querySelector('.gn-lock')) return schedule(8000);
            api('vdl_status').then(r => show(r.stand)).catch(x => {
                if ([400, 401, 403, 423].includes(x.status)) { stopped = true; say(x.message, true); }
                else schedule(10000);
            });
        }, ms);
    }
    if ('IntersectionObserver' in window) new IntersectionObserver(en => {
        const now = en[en.length - 1].isIntersecting;
        if (now && !visible && pending) schedule(0);
        visible = now;
    }).observe(box);

    // ---------- YouTube-Kacheln und Großansicht
    const yt = p => D.youtube && p && p.provider === 'youtube' && /^[A-Za-z0-9_-]{11}$/.test(p.id);
    const watch = p => 'https://www.youtube.com/watch?v=' + p.id;
    function decorate(grid) {
        const l = grid._list || [];
        $$('[data-i]', grid).forEach(tile => {
            const p = l[+tile.dataset.i];
            if (!yt(p)) return;
            let w = tile.parentNode;
            if (!w.classList.contains('vdl-wrap') && !w.classList.contains('mda-wrap')) {
                w = el('div', { className: 'vdl-wrap' });
                tile.replaceWith(w);
                w.append(tile);
            }
            if ($('.vdl-dl', w)) return;
            const b = el('button', { type: 'button', className: 'vdl-dl' }, [icon('herunterladen')]);
            b.title = 'Herunterladen: ' + (p.title || p.id);
            b.setAttribute('aria-label', b.title);
            b.addEventListener('click', e => { e.stopPropagation(); send(watch(p)); });
            w.append(b);
        });
    }
    if (D.youtube) $$('#mdResults, #mdFavs').forEach(grid => {
        new MutationObserver(() => decorate(grid)).observe(grid, { childList: true });
    });
    document.addEventListener('md:lightbox', e => {
        const { post, acts } = e.detail || {};
        if (!acts || !yt(post)) return;
        const b = el('button', { type: 'button', className: 'btn btn-sm' }, [icon('herunterladen'), ' Herunterladen']);
        const out = el('span', { className: 'vdl-msg' });
        out.setAttribute('role', 'status');
        b.addEventListener('click', ev => { ev.stopPropagation(); send(watch(post)).then(() => { out.textContent = msg.textContent; }); });
        acts.append(b, out);
    });

    // ---------- Karte „Kanäle mit Erlaubnis“
    const chForm = $('#vdlChForm');
    if (chForm && D.kanaele) {
        const chList = $('#vdlChList'), chMsg = $('#vdlChMsg'), chLog = $('#vdlChLog');
        const history = items => chLog.replaceChildren(...(items || []).map(c => {
            const id = el('b', { textContent: c.id }), when = el('small', { textContent: [c.am, c.note].filter(Boolean).join(' · ') });
            id.dataset.noI18n = ''; when.dataset.noI18n = '';
            return el('li', {}, [id, el('span', { className: 'mda-logst', textContent: c.was }), when]);
        }));
        const fail = x => { chMsg.textContent = x.message; chMsg.classList.add('bad'); };
        const paint = items => {
            chList.replaceChildren(...items.map(c => {
                const id = el('b', { textContent: c.id }), note = el('small', { textContent: c.note + ' · ' + c.am });
                id.dataset.noI18n = ''; note.dataset.noI18n = '';
                const del = el('button', { type: 'button', className: 'btn btn-sm', textContent: 'Entfernen' });
                del.setAttribute('aria-label', 'Entfernen: ' + c.note);
                del.addEventListener('click', () => { if (window.confirm('Kanal von der Liste nehmen?')) api('vdl_channel_del', { kanal: c.id }).then(r => { paint(r.kanaele); history(r.verlauf); }).catch(fail); });
                return el('li', {}, [id, del, note]);
            }));
            if (!items.length) chList.append(el('li', { textContent: 'Noch keine Kanäle.' }));
        };
        chForm.addEventListener('submit', e => {
            e.preventDefault();
            api('vdl_channel_add', { kanal: chForm.elements.kanal.value, notiz: chForm.elements.notiz.value }).then(r => { paint(r.kanaele); history(r.verlauf); chForm.reset(); chMsg.textContent = 'Eingetragen.'; chMsg.classList.remove('bad'); }).catch(fail);
        });
        paint(D.kanaele);
        history(D.verlauf);
    }

    show(D.stand);
})();
