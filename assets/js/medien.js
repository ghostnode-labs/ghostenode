/* SPDX-License-Identifier: AGPL-3.0-only
 * Medien (SFW-Modus) – Suche, Großansicht, Favoriten, gespeicherte Suchen. Eigene Umsetzung. Daten aus <script type="application/json" id="mdData">,
 * Aktionen per POST an medien.php (der Server prüft alles selbst; hier wird nur angezeigt). Texte werden immer maskiert. */
(function () {
    'use strict';
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const store = { get(k, d) { try { const v = localStorage.getItem('md-' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem('md-' + k, JSON.stringify(v)); } catch (e) {} } };
    let D;
    try { D = JSON.parse($('#mdData').textContent); } catch (e) { return; }
    const SRC = D.sources || {};
    const srcImg = (p, px) => p && p.img ? '<img class="gn-pi" src="' + esc(p.img) + '" width="' + px + '" height="' + px + '" alt=""> ' : '';   // Bild der Quelle

    function api(act, data) {
        const body = new URLSearchParams();
        body.append('act', act);
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v ?? ''));
        return fetch('medien.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body }).then(async r => {
            let j; try { j = await r.json(); } catch (e) { throw new Error('Unerwartete Antwort (HTTP ' + r.status + ').'); }
            if (!r.ok || j.error) throw new Error(j.error || 'Fehler ' + r.status);
            return j;
        });
    }
    function toast(msg, bad) {
        $$('.md-toast').forEach(t => t.remove());
        const t = document.createElement('div');
        t.className = 'md-toast' + (bad ? ' bad' : '');
        t.setAttribute('role', 'status');
        t.textContent = msg;
        document.body.append(t);
        setTimeout(() => t.remove(), 3200);
    }

    // ---------- Reiter
    function tab(n) {
        if (!$('[data-pane="' + n + '"]')) n = 'start';
        $$('#mdTabs [data-tab]').forEach(b => { const on = b.dataset.tab === n; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
        $$('[data-pane]').forEach(p => { p.hidden = p.dataset.pane !== n; });
        markSource();
        if (n === 'favs') loadFavs();
        if (n === 'saved') loadSaved();
        document.dispatchEvent(new CustomEvent('md:tab', { detail: n }));
        if (window.nxMasonry) try { nxMasonry.refresh(); } catch (e) {}
    }
    $('#mdTabs').addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) tab(b.dataset.tab); });
    document.addEventListener('click', e => {
        const q = e.target.closest('[data-quelle]');
        if (q && SRC[q.dataset.quelle]) { prov.value = q.dataset.quelle; form.q.value = ''; provChanged(); tab('search'); search(false); return; }
        const s = e.target.closest('[data-src]');
        if (s) { prov.value = s.dataset.src; form.q.value = ''; provChanged(); tab('search'); search(false); return; }
        const g = e.target.closest('[data-go]');
        if (g) { tab(g.dataset.go); return; }
        const r = e.target.closest('[data-run]');
        if (r) { const it = (D.saved || []).find(x => x.id === r.dataset.run); if (it && SRC[it.provider]) { prov.value = it.provider; form.q.value = it.q || ''; form.order.value = it.order || 'new'; provChanged(); tab('search'); search(false); } }
    });

    // ---------- Suche
    const form = $('#mdForm'), prov = $('#mdProv');
    prov.innerHTML = Object.entries(SRC).map(([id, p]) => '<option value="' + esc(id) + '" data-bild="' + esc(p.img || '') + '">' + esc(p.name) + '</option>').join('');
    const last = store.get('last', null);
    prov.value = last && SRC[last.provider] ? last.provider : (D.default || Object.keys(SRC)[0] || '');
    if (last && SRC[last.provider]) { form.q.value = last.q || ''; form.order.value = last.order || 'new'; }
    /** Quelle links nur in der Suche als aktiv markieren */
    function markSource() {
        const search = $('[data-pane=search]'), sel = $('#mdProv');
        $$('[data-quelle]').forEach(b => { if (search && !search.hidden && sel && b.dataset.quelle === sel.value) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current'); });
    }
    // Quellen mit eigenen Listen (Angaben kommen vom Server): Auswahl neben der Quelle
    const listBox = document.createElement('label'), listName = document.createElement('span'), listSel = document.createElement('select');
    listBox.className = 'md-f'; listBox.hidden = true; listBox.append(listName, listSel);
    prov.closest('label').after(listBox);
    listSel.addEventListener('change', () => search(false));
    function listsFor(p) {
        const has = !!(p && p.lists);
        listBox.hidden = !has;
        form.order.disabled = has;
        const save = $('#mdSave'); if (save) save.disabled = has;
        if (!has) return;
        listName.textContent = p.listlabel || '';
        listSel.innerHTML = p.lists.map(l => '<option value="' + esc(l.id) + '" data-no-i18n>' + esc(l.name) + '</option>').join('');
    }
    function provChanged() {
        const p = SRC[prov.value];
        if (!p) return;
        markSource();
        listsFor(p);
        if (sf) sf.sync();
        $('#mdHint').textContent = p.hint;
        const cats = $('#mdCats');
        if (p.cats) {
            cats.hidden = false;
            cats.innerHTML = '<span class="muted small">Kategorie:</span>' + p.cats.map(c => '<button type="button" class="md-chip' + (form.q.value === c ? ' on' : '') + '" data-cat="' + esc(c) + '" aria-pressed="' + (form.q.value === c) + '">' + esc(c) + '</button>').join('');
            form.q.placeholder = 'Kategorie, z. B. ' + p.cats[0];
        } else { cats.hidden = true; cats.innerHTML = ''; form.q.placeholder = p.priv ? 'In den geladenen Beiträgen filtern' : 'Tags, z. B. fox solo'; }
    }
    // Favoriten für Suchen und Begriffe (assets/js/medien-suchfav.js); ohne Daten (Gäste, ohne Recht) ohne Stern
    const sf = window.mdSuchfav.create({
        data: D.sfav, api, toast, form, input: form.q, anchor: form.q.closest('label'), src: id => SRC[id],
        snapshot: () => ({ provider: prov.value, q: form.q.value.trim(), order: form.order.disabled ? '' : form.order.value, rating: '', folder: (SRC[prov.value] || {}).lists ? listSel.value : '', kind: '' }),
        run: s => {
            if (!SRC[s.provider]) return;
            prov.value = s.provider; form.q.value = s.q || ''; if (s.order) form.order.value = s.order; provChanged();
            if (s.folder && SRC[s.provider].lists) listSel.value = s.folder;
            tab('search'); search(false);
        },
    });
    /** gespeicherte Suche (ohne Rating, Sortierung nur wo die Quelle eine hat) als Favoriten-Eintrag */
    const alsFavorit = s => ({ provider: s.provider, q: s.q || '', order: SRC[s.provider] && SRC[s.provider].lists ? '' : s.order || '', rating: '', folder: '', kind: '' });
    prov.addEventListener('change', () => { if (SRC[prov.value] && SRC[prov.value].cats) form.q.value = ''; provChanged(); });
    $('#mdCats').addEventListener('click', e => { const b = e.target.closest('[data-cat]'); if (b) { form.q.value = b.dataset.cat; provChanged(); search(false); } });
    provChanged();
    sf.sync();

    let posts = [], shown = [], page = 1, cursor = '', busy = false, again = false, current = null, mehr = false;
    /** Treffer zeigen (gefiltert nach Art); nichts Passendes dabei → Hinweis */
    function show() {
        const box = $('#mdResults');
        shown = window.mdArt.filter(posts);
        if (shown.length) return renderGrid(box, shown);
        box._list = null; box.innerHTML = '<p class="muted">' + esc(window.mdArt.leer(mehr)) + '</p>';
    }
    window.mdArt.init(form, () => { if (!posts.length) return; if (window.mdReihe) window.mdReihe.clear(); $('#mdResults')._list = null; show(); if (!busy && window.mdArt.nachladen(shown.length, mehr)) search(true); },
        p => VIDEO[p.provider] ? 'video' : '');
    function search(more) {
        if (!prov.value) return;
        sf.sync();
        if (busy) { if (!more) again = true; return; }   // neue Suche während einer laufenden: danach nachholen
        busy = true;
        let gut = false;   // nach einem Fehler nie von selbst weiterladen
        const box = $('#mdResults');
        if (!more) { page = 1; posts = []; shown = []; mehr = false; window.mdArt.neu(); cursor = ''; if (window.mdReihe) window.mdReihe.clear(); box._list = null; box.innerHTML = '<p class="muted">Suche …</p>'; } else page++;
        // „Mehr laden“: die laufende Suche weiterblättern, nicht das inzwischen geänderte Formular
        const q = more && current ? Object.assign({}, current, { page }) : { provider: prov.value, q: form.q.value.trim(), order: form.order.value, page };
        if (!more && SRC[q.provider] && SRC[q.provider].lists) q.folder = listSel.value;
        current = q;
        if (!(SRC[q.provider] || {}).priv) store.set('last', q);   // private Quellen nicht im Browser merken
        api('search', Object.assign({}, q, { cursor: more ? cursor : '' })).then(r => {
            gut = true; cursor = r.cursor || ''; mehr = !!r.more;
            posts = posts.concat(r.posts || []);
            if (!posts.length) box.innerHTML = r.empty ? '<p class="muted">' + esc(r.empty) + '</p>' : r.more ? '<p class="muted">Auf diesen Seiten nichts Passendes – mit „Mehr laden“ weitersuchen.</p>' : '<p class="muted">Nichts gefunden.' + (r.hidden ? ' (' + Number(r.hidden) + ' Treffer ausgeblendet)' : '') + '</p>';
            else show();
            if (r.notes && r.notes.length) toast(r.notes.join(' · '), true);
            $('#mdMore').hidden = !r.more;
        }).catch(x => { if (!more) box.innerHTML = '<p class="md-error" role="alert">' + gnUi('warnung') + ' ' + esc(x.message) + '</p>'; else toast(x.message, true); page = Math.max(1, page - 1); })
            .finally(() => { busy = false; if (again) { again = false; search(false); } else if (gut && posts.length && window.mdArt.nachladen(shown.length, mehr)) search(true); });
    }
    form.addEventListener('submit', e => { e.preventDefault(); search(false); });
    $('#mdMore').addEventListener('click', () => { window.mdArt.neu(); search(true); });
    if ('IntersectionObserver' in window) new IntersectionObserver(en => { if (en[0].isIntersecting && !$('#mdMore').hidden && !busy && !$('[data-pane=search]').hidden) search(true); }, { rootMargin: '600px' }).observe($('#mdMore'));

    // ---------- Bilder: erst direkt, bei Fehlern über den eigenen Server (signierte SFW-Adresse)
    function sources(p, kind) {
        if (p.priv && kind === 'preview') return [p.v_preview];   // nie ersatzweise das Original laden
        const list = [p['v_' + kind], p['x_' + kind]].concat(kind === 'preview' ? [p.x_sample] : kind === 'sample' ? [p.x_url] : []).filter(Boolean);
        return list.filter((u, i) => list.indexOf(u) === i);
    }
    const media = (tag, list, attrs) => '<' + tag + ' src="' + esc(list[0]) + '" data-fb="' + esc(JSON.stringify(list.slice(1))) + '" ' + attrs + (tag === 'img' ? '>' : '></' + tag + '>');
    // private Quellen: dasselbe Bild später noch einmal (der Server begrenzt gleichzeitige Abrufe), dann Platzhalter
    const WAIT = [1500, 3000, 5000, 8000, 12000];
    function later(el) {
        const n = +el.dataset.wait, src = (el.getAttribute('src') || '').replace(/&r=\d+$/, '');
        if (n >= WAIT.length) { delete el.dataset.wait; delete el.dataset.fb; el.src = 'assets/img/box-none.svg'; return; }
        el.dataset.wait = n + 1;
        setTimeout(() => { if (el.isConnected) el.src = src + '&r=' + (n + 1); }, WAIT[n]);
    }
    document.addEventListener('error', e => {
        const el = e.target;
        if (el && el.tagName === 'IMG' && el.dataset.wait !== undefined) return later(el);
        if (!el || !el.dataset || el.dataset.fb === undefined) return;
        let fb = []; try { fb = JSON.parse(el.dataset.fb); } catch (x) {}
        if (fb.length) { el.dataset.fb = JSON.stringify(fb.slice(1)); el.src = fb[0]; return; }
        const it = el.closest('.md-item'); if (it) it.classList.add('broken');
    }, true);
    // Vorschaubild der Kachel; private Quellen lädt die Warteschlange (assets/js/medien-player.js)
    const thumb = p => p.priv && /^medien\.php\?/.test(p.v_preview) ? '<img data-q="' + esc(p.v_preview) + '" alt="" referrerpolicy="no-referrer">'
        : media('img', sources(p, 'preview'), 'alt="" loading="lazy" referrerpolicy="no-referrer"');
    function renderGrid(box, list) {
        const old = box._list, keep = old && old.length && list.length >= old.length && list[0].priv && box.children.length === old.length && old.every((p, i) => p.key === list[i].key) ? old.length : 0;   // private Quellen: nur Neues anhängen
        const html = list.slice(keep).map((p, k) => { const i = keep + k; return '<button type="button" class="md-item" data-i="' + i + '" aria-label="' + esc((SRC[p.provider] || { name: p.provider }).name + ' #' + p.id) + '">'
            + thumb(p)
            + '<span class="md-badges">' + (p.provider === 'twitch' ? '<b>● Live</b>' : p.provider === 'youtube' ? '<b>▶ Video</b>' : '') + (p.video ? '<b>▶ ' + esc(p.ext) + '</b>' : p.ext === 'gif' ? '<b>GIF</b>' : '') + (p.fav ? '<b>' + gnUi('stern') + '</b>' : '') + '</span>' + (window.mdYt ? window.mdYt.badge(p) : '') + '</button>'; }).join('');
        if (keep) box.insertAdjacentHTML('beforeend', html); else box.innerHTML = html;
        box._list = list;
        if (window.mdReihe) window.mdReihe.add(box);
    }
    const GRIDS = ['#mdResults', '#mdFavs', '#mdSubs', '#mdHist'];
    GRIDS.forEach(s => { const b = $(s); if (b) b.addEventListener('click', e => { const it = e.target.closest('[data-i]'); if (it) openLb(e.currentTarget._list, +it.dataset.i, it); }); });

    // ---------- Großansicht
    const lb = $('#mdLb');
    let lbList = [], lbIdx = 0, lbBack = null;
    function openLb(list, i, from) { lbList = list; lbIdx = i; lbBack = from || document.activeElement; render(); lb.hidden = false; document.body.style.overflow = 'hidden'; $('.md-lbx', lb).focus(); }
    function closeLb() {
        if (window.mdYt) window.mdYt.close();
        lb.hidden = true; document.body.style.overflow = ''; $('#mdLbMedia').innerHTML = '';
        const el = lbBack, box = el && el.closest && el.closest('[id]'), i = el && el.dataset ? el.dataset.i : undefined;
        setTimeout(() => {   // erst danach: die Leisten sind dann nicht mehr „inert“
            let z = el;
            if (z && !z.isConnected && box && i !== undefined) z = box.querySelector('[data-i="' + i + '"]');   // Raster neu gezeichnet
            if (z && z.isConnected && z !== document.body && lb.hidden) z.focus({ preventScroll: true });
        }, 0);
    }
    function render() {
        const p = lbList[lbIdx];
        if (!p) return;
        const P = SRC[p.provider] || { name: p.provider };
        if (window.mdYt) window.mdYt.detach();
        const calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (VIDEO[p.provider]) $('#mdLbMedia').innerHTML = '<div class="md-consent">' + media('img', sources(p, 'sample'), 'alt="" referrerpolicy="no-referrer"')
            + '<p class="small">' + esc(p.title || '') + '</p><button type="button" class="btn btn-gold" data-a="embed">' + esc(VIDEO[p.provider].label) + '</button>'
            + '<p class="muted small">Erst nach dem Klick verbindet sich dein Browser mit ' + esc(VIDEO[p.provider].who) + ' (US-Anbieter, US CLOUD Act). Oder ohne Einbettung: „Zur Quelle“.</p></div>';
        else $('#mdLbMedia').innerHTML = p.media && p.media.length && p.media[0].t !== 'image'
            ? '<video controls playsinline preload="metadata"' + (calm ? '' : ' autoplay') + ' loop muted src="' + esc(p.media[0].src) + '"' + (p.media[0].poster ? ' poster="' + esc(p.media[0].poster) + '"' : '') + '></video>'
            : p.video ? media('video', sources(p, 'url'), 'controls playsinline loop muted' + (calm ? '' : ' autoplay'))
            : media('img', sources(p, 'sample'), 'alt="" referrerpolicy="no-referrer"' + (p.priv ? ' data-wait="0"' : ''));
        const vid = !!VIDEO[p.provider];   // YouTube/Twitch: keine Nummer, kein Dateityp
        $('#mdLbSide').innerHTML = '<h2 class="md-lbtitle">' + srcImg(P, 22) + esc(P.name) + (vid || p.priv ? '' : ' #' + esc(p.id)) + '</h2>' + (p.priv ? '<p class="muted small" data-no-i18n>' + esc(p.folder) + ' · ' + esc(p.at) + '</p>' : '')
            + (p.title ? '<p class="small"' + (p.priv ? ' data-no-i18n style="white-space:pre-wrap"' : '') + '>' + esc(p.title) + '</p>' : '')
            + (vid ? '' : '<p class="muted small">' + (p.w ? esc(p.w + '×' + p.h) + ' · ' : '') + esc(String(p.ext || '').toUpperCase()) + (p.score ? ' · ' + esc(p.score) : '') + '</p>')
            + (p.priv && !p.dl && !p.wh ? '' : '<div class="md-acts">' + (p.priv ? '' : (D.member ? '<button type="button" class="btn btn-sm' + (p.fav ? ' btn-gold' : '') + '" data-a="fav" aria-pressed="' + (p.fav ? 'true' : 'false') + '">' + (p.fav ? 'Favorit' : '☆ Favorit') + '</button>' : '')
            + '<a class="btn btn-sm" href="' + esc(p.page) + '" target="_blank" rel="noopener noreferrer">Zur Quelle</a>') + '</div>')
            + (p.artists && p.artists.length ? '<h3>' + (p.provider === 'youtube' ? 'Kanal' : p.provider === 'twitch' ? 'Streamer' : 'Künstler') + '</h3><p class="small">' + p.artists.map(esc).join(', ') + '</p>' : '')
            + (p.tags && p.tags.length ? '<h3>Tags</h3><div class="md-tags">' + p.tags.slice(0, 60).map(t => '<span class="sf-tag"><button type="button" class="md-chip" data-t="' + esc(t) + '">' + esc(t) + '</button>' + (p.priv ? '' : sf.sternBegriff(t, p.provider)) + '</span>').join('') + '</div>' : '')
            + '<p class="muted small">← → blättern (im angeklickten Video: spulen) · Esc schließen</p>';
        $$('.md-nav', lb).forEach(b => { b.hidden = lbList.length < 2; });
        if (p.priv && !p.dl && !p.wh) return;   // eigene Quellen: Zusatz-Knöpfe nur mit Beleg
        if (window.mdAblage) window.mdAblage.lightbox(p, $('#mdLbSide .md-acts'));
        document.dispatchEvent(new CustomEvent('md:lightbox', { detail: { post: p, acts: $('#mdLbSide .md-acts') } }));
    }
    // ---------- YouTube/Twitch: Zwei-Klick – der Rahmen entsteht erst nach dem Klick, Adresse aus geprüfter ID (youtube-nocookie.com bzw. Twitch mit parent=eigene Domain)
    const VIDEO = { youtube: { label: 'Von YouTube laden (US-Anbieter, setzt Cookies)', who: 'YouTube (Google)' }, twitch: { label: 'Von Twitch laden (US-Anbieter, setzt Cookies)', who: 'Twitch (Amazon)' } };
    function embed(p, auto) {
        let src = '';
        const yt = p.provider === 'youtube' ? window.mdYt : null;   // Mitglieder: Player-Anbindung (assets/js/medien-yt.js)
        if (p.provider === 'youtube' && /^[A-Za-z0-9_-]{11}$/.test(p.id)) src = yt ? yt.src(p.id, auto) : 'https://www.youtube-nocookie.com/embed/' + p.id + '?rel=0';
        if (p.provider === 'twitch' && /^[a-z0-9_]{3,25}$/.test(p.id) && /^[a-z0-9.-]{1,253}$/.test(D.parent || '')) src = 'https://player.twitch.tv/?channel=' + p.id + '&parent=' + D.parent + '&muted=true&autoplay=false';
        if (!src) return toast('Einbetten geht hier nicht – „Zur Quelle“ öffnet es beim Anbieter.', true);
        const f = document.createElement('iframe');
        f.src = src; f.className = 'md-frame'; f.title = (VIDEO[p.provider] || {}).who || 'Video';
        f.setAttribute('allow', 'autoplay; encrypted-media; picture-in-picture; fullscreen'); f.setAttribute('allowfullscreen', ''); f.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        const box = $('#mdLbMedia'); box.innerHTML = ''; box.append(f);
        if (yt) yt.attach(f, p);
    }
    /** „nächstes Video“ (nur wenn in den Einstellungen an): das nächste YouTube-Video der Liste gleich einbetten */
    function playNext() {
        for (let i = lbIdx + 1; i < lbList.length; i++) if (lbList[i].provider === 'youtube') { lbIdx = i; render(); embed(lbList[i], true); return true; }
        return false;
    }
    function toggleFav(p) {
        return api('fav_toggle', { post: JSON.stringify(p) }).then(r => { p.fav = r.fav; toast(r.msg); if (!r.fav && lbList === ($('#mdFavs') || {})._list) loadFavs(); }).catch(x => toast(x.message, true));
    }
    // Player: nächstes Video in den Treffern (Bilder und Einbettungen überspringen); kurz vor dem Ende weitere Treffer holen
    lb.addEventListener('gp-next', e => {
        const all = GRIDS.map(s => $(s)).map(b => b && b._list).find(l => l && l[lbIdx] === lbList[lbIdx]);
        if (all) lbList = all;
        if (all === shown && lbIdx > shown.length - 5 && !$('#mdMore').hidden) search(true);
        for (let i = lbIdx + 1; i < lbList.length; i++) { const p = lbList[i]; if (!VIDEO[p.provider] && (p.video || (p.media && p.media[0] && p.media[0].t !== 'image'))) { lbIdx = i; e.preventDefault(); return render(); } }
    });
    lb.addEventListener('click', e => {
        if (e.target === lb || e.target.closest('[data-close]')) return closeLb();
        const nav = e.target.closest('[data-nav]');
        if (nav) { lbIdx = (lbIdx + +nav.dataset.nav + lbList.length) % lbList.length; return render(); }
        const t = e.target.closest('[data-t]');
        if (t && !SRC[lbList[lbIdx].provider].cats && !['reddit', 'x'].includes(lbList[lbIdx].provider)) { prov.value = lbList[lbIdx].provider; form.q.value = t.dataset.t; closeLb(); provChanged(); tab('search'); search(false); return; }
        const a = e.target.closest('[data-a="fav"]');
        if (a) toggleFav(lbList[lbIdx]).then(render);
        if (e.target.closest('[data-a="embed"]')) embed(lbList[lbIdx]);
    });
    document.addEventListener('keydown', e => {
        if (lb.hidden || document.querySelector('.gn-lock')) return;   // Sperre davor: Tasten gehören ihr
        const field = e.target && e.target.closest && e.target.closest('select, input, textarea, iframe, [contenteditable]:not([contenteditable=false])');
        if (e.key === 'Escape') closeLb();
        else if (field && e.key !== 'Tab') return;   // Pfeiltasten gehören dem Feld, nicht dem Blättern
        else if (e.key === 'ArrowRight' && lbList.length > 1) { lbIdx = (lbIdx + 1) % lbList.length; render(); }
        else if (e.key === 'ArrowLeft' && lbList.length > 1) { lbIdx = (lbIdx - 1 + lbList.length) % lbList.length; render(); }
        else if (e.key === 'Tab') {   // Fokus bleibt in der Großansicht
            const f = $$('button:not([hidden]), a[href], video, select, input, textarea, iframe', lb).filter(x => x.offsetParent !== null && !x.disabled);
            if (!f.length) return;
            if (!lb.contains(document.activeElement)) { e.preventDefault(); f[0].focus(); }
            else if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
            else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
        }
    });

    // ---------- Favoriten & gespeicherte Suchen (nur Mitglieder – der Server prüft das Recht selbst)
    function loadFavs() {
        const box = $('#mdFavs'); if (!box) return;
        box.innerHTML = '<p class="muted">Lade …</p>';
        api('favs').then(r => { if (!r.posts.length) box.innerHTML = '<p class="muted">Noch keine Favoriten.</p>'; else renderGrid(box, r.posts); }).catch(x => { box.innerHTML = '<p class="md-error" role="alert">' + gnUi('warnung') + ' ' + esc(x.message) + '</p>'; });
    }
    function renderSaved(items) {
        D.saved = items;
        const box = $('#mdSavedBox'); if (!box) return;
        box.innerHTML = items.length ? '<ul class="md-saved">' + items.map(s => '<li><button type="button" class="btn btn-sm" data-run="' + esc(s.id) + '">' + sf.beschreiben(Object.assign({}, s, { rating: '' })) + '</button>'
            + sf.sternSuche(alsFavorit(s)) + '<button type="button" class="btn btn-sm" data-del="' + esc(s.id) + '" aria-label="' + esc('„' + s.name + '“ löschen') + '">✕</button></li>').join('') + '</ul>' : '<p class="muted">Noch keine gespeicherten Suchen – in der Suche mit merken.</p>';
    }
    function loadSaved() { if ($('#mdSavedBox')) api('saved').then(r => renderSaved(r.items)).catch(x => toast(x.message, true)); }
    const sb = $('#mdSavedBox');
    if (sb) sb.addEventListener('click', e => { const d = e.target.closest('[data-del]'); if (d) api('saved_delete', { id: d.dataset.del }).then(r => renderSaved(r.items)).catch(x => toast(x.message, true)); });
    const save = $('#mdSave');
    if (save) save.addEventListener('click', () => {
        const name = prompt('Name für diese Suche:', form.q.value.trim() || (SRC[prov.value] || {}).name || 'Suche');
        if (name === null) return;
        api('saved_add', { provider: prov.value, q: form.q.value.trim(), order: form.order.value, name }).then(r => { renderSaved(r.items); toast(r.msg); }).catch(x => toast(x.message, true));
    });
    window.md = { D, api, toast, esc, renderGrid, playNext };
})();
