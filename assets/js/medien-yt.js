/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostMedia – YouTube für Mitglieder: Abos, Sperrliste, Einstellungen, Verlauf (nur auf diesem Gerät), SponsorBlock, Schlaftimer,
 * nächstes Video. Eigene Umsetzung; Ideengeber: NouTube (https://github.com/nonbili/NouTube, AGPL-3.0), kein Code übernommen.
 * Mit dem eingebetteten Player wird nur per postMessage gesprochen (kein fremdes Skript); angenommen wird nur, was von
 * https://www.youtube-nocookie.com UND aus genau diesem Rahmen kommt. */
(function () {
    'use strict';
    const M = window.md;
    if (!M || !M.D.yt) return;
    const YT = M.D.yt, P = YT.prefs, ORIGIN = 'https://www.youtube-nocookie.com', VID = /^[A-Za-z0-9_-]{11}$/;
    const $ = s => document.querySelector(s), esc = M.esc;
    const subs = new Set(YT.subs || []);
    const clock = s => { s = Math.floor(s); const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60); return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s % 60).padStart(2, '0'); };

    // ---------- Verlauf (localStorage je Konto, Vorgabe aus)
    const HK = 'md-yt-hist-' + M.D.uid, ON = 'md-yt-hist-on-' + M.D.uid;
    const ls = { get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }, del(k) { try { localStorage.removeItem(k); } catch (e) {} } };
    const histOn = () => ls.get(ON) === '1';
    function hist() { if (!histOn()) return []; try { const l = JSON.parse(ls.get(HK) || '[]'); return Array.isArray(l) ? l.filter(x => x && x.p && VID.test(x.p.id) && !x.p.unrated) : []; } catch (e) { return []; } }
    const histSave = l => ls.set(HK, JSON.stringify(l.slice(0, 300)));
    if (!histOn()) ls.del(HK);
    function remember(p, pos, dur) {
        if (!histOn() || p.unrated) return;   // unbekannte Altersfreigabe wird nie gemerkt
        const l = hist(), old = l.find(x => x.p.id === p.id);
        const e = { p, pos: pos === null ? (old ? old.pos : 0) : pos, dur: dur || (old ? old.dur : 0), at: Date.now() };
        histSave([e].concat(l.filter(x => x.p.id !== p.id)));
    }
    function resume(id) { const e = hist().find(x => x.p.id === id); return e && e.pos > 10 && (!e.dur || e.pos < e.dur - 10) ? Math.floor(e.pos) : 0; }

    function badge(p) {
        if (p.provider !== 'youtube') return '';
        const e = hist().find(x => x.p.id === p.id);
        return (p.title ? '<span class="yt-title" data-no-i18n>' + esc(p.title) + '</span>' : '') + (p.unrated ? '<span class="md-badges" style="left:auto;right:6px"><b>ungeprüft</b></span>' : '')
            + (e && e.dur > 0 && e.pos > 0 ? '<span class="yt-bar" style="width:' + Math.min(100, e.pos / e.dur * 100).toFixed(1) + '%"></span>' : '');
    }
    function renderHist() {
        const box = $('#mdHist'), l = hist();
        $('#ytHistInfo').textContent = !histOn() ? 'Der Verlauf ist aus. Einschalten unter „Einstellungen“ – er bleibt nur auf diesem Gerät.' : l.length ? l.length + ' Videos (höchstens 300). Gemerkt wird erst, wenn du ein Video einbettest.' : 'Noch nichts angesehen.';
        $('#ytHistClear').hidden = !l.length;
        if (l.length) M.renderGrid(box, l.map(x => x.p)); else { box.innerHTML = ''; box._list = []; }
    }
    $('#ytHistClear').addEventListener('click', () => { if (confirm('Den ganzen Verlauf auf diesem Gerät löschen?')) { ls.del(HK); renderHist(); } });

    // ---------- Player (nur nach dem Klick auf „Von YouTube laden“)
    let cur = null, sleep = { mode: '', timer: 0 };
    function send(o) { if (cur && cur.f.contentWindow) cur.f.contentWindow.postMessage(JSON.stringify(Object.assign({ id: cur.fid, channel: 'widget' }, o)), ORIGIN); }
    const command = (func, args) => send({ event: 'command', func, args: args || [] });
    function src(id, auto) {
        const start = resume(id);
        return ORIGIN + '/embed/' + id + '?rel=0&enablejsapi=1&origin=' + encodeURIComponent(location.origin) + (start ? '&start=' + start : '') + (auto ? '&autoplay=1' : '');
    }
    function detach() {
        if (!cur) return;
        clearInterval(cur.hello);
        if (cur.time > 0) remember(cur.p, cur.time, cur.dur);
        cur = null;
    }
    function stopSleep() { clearTimeout(sleep.timer); sleep = { mode: '', timer: 0 }; const s = $('#ytSleep'); if (s) s.value = ''; }
    function attach(f, p) {
        detach();
        const c = cur = { f, p, fid: 'gn-' + p.id, segs: [], skipped: {}, at: {}, time: 0, dur: 0, saved: 0, ended: false, heard: false, tries: 0 };
        remember(p, null, 0);
        const hello = () => { if (c !== cur || c.heard || ++c.tries > 40) return clearInterval(c.hello); send({ event: 'listening' }); };
        c.hello = setInterval(hello, 250);
        f.addEventListener('load', hello);
        if (P.sponsor) M.api('yt_segmente', { id: p.id }).then(r => { if (c === cur) c.segs = r.segments || []; }).catch(() => {});   // Ausfall: Video läuft normal
        const side = $('#mdLbSide');
        const skip = document.createElement('div');
        skip.className = 'yt-skip'; skip.id = 'ytSkip'; skip.setAttribute('role', 'status'); skip.setAttribute('aria-live', 'polite');
        document.querySelector('#mdLbMedia').append(skip);
        const t = document.createElement('div');
        t.className = 'yt-tools';
        t.innerHTML = '<label class="md-f"><span>Schlaftimer</span><select id="ytSleep"><option value="">Aus</option><option value="15">15 Min.</option><option value="30">30 Min.</option><option value="60">60 Min.</option><option value="video">nach diesem Video</option></select></label>';
        const old = side.querySelector('.yt-tools'); if (old) old.remove();
        side.querySelector('.md-acts').after(t);
        const sel = t.querySelector('select');
        sel.value = sleep.mode;
        sel.addEventListener('change', () => {
            clearTimeout(sleep.timer);
            sleep = { mode: sel.value, timer: 0 };
            if (+sel.value > 0) sleep.timer = setTimeout(() => { command('pauseVideo'); stopSleep(); M.toast('Schlaftimer: Wiedergabe angehalten.'); }, +sel.value * 60000);
        });
    }
    function notice(c, i) {
        const box = $('#ytSkip'); if (!box) return;
        const seg = c.segs[i];
        box.innerHTML = '<span class="small">' + esc((YT.cats[seg[2]] || 'Stelle') + ' übersprungen') + '</span> <button type="button" class="btn btn-sm">Rückgängig</button>';
        box.querySelector('button').addEventListener('click', () => { c.skipped[i] = true; command('seekTo', [seg[0], true]); box.textContent = ''; });
        clearTimeout(c.noticeT);
        c.noticeT = setTimeout(() => { if (!box.contains(document.activeElement)) box.textContent = ''; }, 8000);
    }
    window.addEventListener('message', e => {
        if (!cur || e.origin !== ORIGIN || e.source !== cur.f.contentWindow || typeof e.data !== 'string') return;
        let d; try { d = JSON.parse(e.data); } catch (x) { return; }
        if (!d || typeof d !== 'object') return;
        const c = cur;
        c.heard = true;
        const info = d.info;
        if ((d.event !== 'infoDelivery' && d.event !== 'initialDelivery') || !info || typeof info !== 'object') return;
        if (Number.isFinite(info.duration) && info.duration > 0) c.dur = info.duration;
        if (Number.isFinite(info.currentTime) && info.currentTime >= 0) {
            const t = c.time = info.currentTime;
            c.segs.forEach((s, i) => {
                if (c.skipped[i] || t < s[0] || t >= s[1] - 0.3 || Date.now() - (c.at[i] || 0) < 1500) return;
                c.at[i] = Date.now();
                command('seekTo', [s[1], true]);
                notice(c, i);
            });
            if (Math.abs(t - c.saved) >= 5) { c.saved = t; remember(c.p, t, c.dur); }
        }
        if (info.playerState === 1) c.ended = false;
        if (info.playerState === 2 && c.time > 0) remember(c.p, c.time, c.dur);
        if (info.playerState === 0 && !c.ended) {
            c.ended = true;
            remember(c.p, c.dur || c.time, c.dur);
            c.time = 0;
            if (sleep.mode === 'video') return stopSleep();
            if (P.autonext) M.playNext();
        }
    });

    // ---------- Listen (Abos, Sperrliste)
    function lists(r) {
        subs.clear();
        (r.subs || []).forEach(s => subs.add(s.id));
        const sl = $('#ytSubList'), bl = $('#ytBlockList');
        sl.innerHTML = (r.subs || []).map(s => '<li><span>' + esc(s.name) + '</span><button type="button" class="btn btn-sm" data-unsub="' + esc(s.id) + '" aria-label="' + esc(s.name + ' abbestellen') + '">Abbestellen</button></li>').join('') || '<li class="muted">Noch keine Abos.</li>';
        bl.innerHTML = (r.blocks || []).map(b => { const n = b.kind === 'channel' ? b.label || b.value : b.value; return '<li><span>' + esc((b.kind === 'channel' ? 'Kanal: ' : 'Wort: ') + n) + '</span><button type="button" class="btn btn-sm" data-unblock="' + esc(b.id) + '" aria-label="' + esc(n + ' entsperren') + '">Entfernen</button></li>'; }).join('') || '<li class="muted">Nichts gesperrt.</li>';
    }
    const act = (name, data) => M.api(name, data).then(r => { lists(r); if (r.msg) M.toast(r.msg); return r; }).catch(x => { M.toast(x.message, true); return null; });
    const loadLists = () => M.api('yt_list').then(lists).catch(x => M.toast(x.message, true));
    $('#ytAdd').addEventListener('submit', e => { e.preventDefault(); const f = e.currentTarget; act('yt_sub_add', { input: f.elements.input.value }).then(r => { if (r) f.reset(); }); });
    $('#ytWord').addEventListener('submit', e => { e.preventDefault(); const f = e.currentTarget; act('yt_block_add', { kind: 'word', value: f.elements.value.value }).then(r => { if (r) f.reset(); }); });
    $('#ytSubList').addEventListener('click', e => { const b = e.target.closest('[data-unsub]'); if (b) act('yt_sub_del', { channel: b.dataset.unsub }); });
    $('#ytBlockList').addEventListener('click', e => { const b = e.target.closest('[data-unblock]'); if (b) act('yt_block_del', { id: b.dataset.unblock }); });
    $('#ytClear').addEventListener('click', () => { if (confirm('Wirklich alle YouTube-Abos löschen?')) act('yt_sub_clear', { confirm: '1' }); });
    $('#ytFile').addEventListener('change', e => {
        const i = e.currentTarget, f = i.files && i.files[0];
        if (!f) return;
        if (f.size > 1048576) { i.value = ''; return M.toast('Die Datei ist zu groß (höchstens 1 MB).', true); }
        f.text().then(text => act('yt_import', { text })).finally(() => { i.value = ''; });
    });
    $('#ytExport').addEventListener('click', () => M.api('yt_export').then(r => {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([r.opml], { type: 'text/xml' }));
        a.download = 'youtube-abos.opml';
        document.body.append(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    }).catch(x => M.toast(x.message, true)));

    // ---------- Einstellungen
    const hb = $('#ytHist');
    hb.checked = histOn();
    hb.addEventListener('change', () => { if (hb.checked) ls.set(ON, '1'); else { ls.del(ON); ls.del(HK); } M.toast(hb.checked ? 'Verlauf an (nur dieses Gerät).' : 'Verlauf aus und gelöscht.'); });
    function savePrefs(data) {
        M.api('yt_prefs', data).then(r => { Object.assign(P, r.prefs); $('#ytCats').disabled = !P.sponsor; M.toast(r.msg); dirty = true; }).catch(x => M.toast(x.message, true));
    }
    document.querySelectorAll('[data-ytpref]').forEach(c => c.addEventListener('change', () => savePrefs({ [c.dataset.ytpref]: c.checked ? '1' : '0' })));
    document.querySelectorAll('[data-ytcat]').forEach(c => c.addEventListener('change', () => savePrefs({ cats: [...document.querySelectorAll('[data-ytcat]:checked')].map(x => x.dataset.ytcat).join(',') })));

    // ---------- Abo-Ansicht
    let shown = 40, run = 0, dirty = true;
    const chan = $('#ytChan');
    function feed() {
        const my = ++run;
        let waits = 0, total = 0, last = Infinity;
        dirty = false;
        const box = $('#mdSubs'), info = $('#ytInfo'), load = $('#ytLoad');
        if (!box.childElementCount) box.innerHTML = '<p class="muted">Lade …</p>';
        const step = () => M.api('yt_feed', { channel: chan.value, limit: shown }).then(r => {
            if (my !== run) return;
            total = r.total;
            const sel = chan.value;
            chan.innerHTML = '<option value="">Alle Kanäle</option>' + r.channels.map(c => '<option value="' + esc(c.id) + '">' + esc(c.name + (c.fail ? ' (nicht erreichbar)' : c.alt ? ' (nicht aktuell)' : '')) + '</option>').join('');
            chan.value = sel;
            const at = document.activeElement, i = at && box.contains(at) ? at.dataset.i : undefined;
            if (r.posts.length) M.renderGrid(box, r.posts);
            else { box._list = []; box.innerHTML = '<p class="muted">' + (!r.channels.length ? 'Noch keine Abos – unter „Einstellungen“ hinzufügen oder importieren, oder in der Großansicht „Kanal abonnieren“.' : r.offen ? 'Lade …' : 'Keine Videos.') + '</p>'; }
            if (i !== undefined) { const el = box.querySelector('[data-i="' + i + '"]'); if (el) el.focus({ preventScroll: true }); }
            $('#ytMore').hidden = !r.more;
            const failed = r.channels.filter(c => c.fail).length, old = r.channels.filter(c => c.alt).length;
            info.textContent = [r.hinweis, r.hidden ? r.hidden + ' ausgeblendet (Sperrliste/Shorts)' : '', failed ? failed + ' Kanäle gerade nicht erreichbar' : '', old ? old + ' Kanäle nicht aktuell' : ''].filter(Boolean).join(' · ');
            const stop = !!r.limit || r.bremse === 'tag';   // heute nicht mehr
            load.hidden = !r.offen || stop;
            if (!r.bremse || r.offen < last) waits = 0;   // Fortschritt ⇒ Geduld zurücksetzen
            last = r.offen;
            if (r.offen && !stop) {
                $('#ytProg').value = total ? (total - r.offen) / total : 0;
                $('#ytProgT').textContent = (total - r.offen) + ' von ' + total + ' Kanälen';
                if (r.bremse && ++waits > 6) { load.hidden = true; info.textContent = (r.bremse === 'dienst' ? 'Der Dienst für YouTube antwortet nicht' : 'YouTube bremst gerade') + ' – später „Aktualisieren“.'; return; }
                setTimeout(() => { if (my === run && !$('[data-pane=ytsubs]').hidden) step(); else if (my === run) dirty = true; }, r.bremse ? 20000 : 600);
            }
        }).catch(x => { if (my !== run) return; load.hidden = true; box.innerHTML = '<p class="md-error" role="alert">' + gnUi('warnung') + ' ' + esc(x.message) + '</p>'; });
        step();
    }
    chan.addEventListener('change', () => { shown = 40; $('#mdSubs').innerHTML = ''; feed(); });
    $('#ytReload').addEventListener('click', feed);
    $('#ytMore').addEventListener('click', () => { shown += 40; feed(); });
    document.addEventListener('md:tab', e => {
        if (e.detail === 'ytsubs' && (dirty || !$('#mdSubs').childElementCount)) feed();
        if (e.detail === 'ythist') renderHist();
        if (e.detail === 'mysettings') loadLists();
    });

    // ---------- Großansicht: abonnieren, ausblenden, „weiter ab“
    document.addEventListener('md:lightbox', e => {
        const p = e.detail.post, acts = e.detail.acts;
        const old = $('#mdLbSide .yt-tools'); if (old) old.remove();
        if (p.provider !== 'youtube') return;
        const start = resume(p.id), consent = document.querySelector('#mdLbMedia .md-consent');
        if (start && consent) { const n = document.createElement('p'); n.className = 'small'; n.textContent = 'Geht weiter ab ' + clock(start) + '.'; consent.querySelector('[data-a="embed"]').before(n); }
        if (!/^UC[A-Za-z0-9_-]{22}$/.test(p.channel || '') || !acts) return;
        const name = (p.artists && p.artists[0]) || '';
        const sub = document.createElement('button'), block = document.createElement('button');
        sub.type = block.type = 'button'; sub.className = block.className = 'btn btn-sm';
        const label = () => { sub.textContent = subs.has(p.channel) ? 'Abo beenden' : 'Kanal abonnieren'; sub.setAttribute('aria-pressed', subs.has(p.channel) ? 'true' : 'false'); };
        label();
        sub.addEventListener('click', () => M.api(subs.has(p.channel) ? 'yt_sub_del' : 'yt_sub_add', { channel: p.channel, name }).then(r => { lists(r); label(); dirty = true; M.toast(r.msg); }).catch(x => M.toast(x.message, true)));
        block.textContent = 'Kanal ausblenden';
        block.addEventListener('click', () => act('yt_block_add', { kind: 'channel', value: p.channel, label: name }).then(r => { if (r) { dirty = true; block.disabled = true; } }));
        acts.append(sub, block);
    });

    window.mdYt = { badge, src, attach, detach, close() { detach(); stopSleep(); } };
})();
