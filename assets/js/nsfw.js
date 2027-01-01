/* Medien im NSFW-Modus (frühere NSFW-Galerie, Daten aus <script type="application/json" id="nsData">, Aktionen an medien.php) – Suche, Lightbox, Favoriten, gespeicherte Suchen, Posten nach Discord. Texte werden immer maskiert. */
(function () {
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const store = { get(k, d) { try { const v = localStorage.getItem('ns-' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem('ns-' + k, JSON.stringify(v)); } catch (e) {} } };
    const NS = window.NS || (() => { try { return JSON.parse(document.getElementById('nsData').textContent); } catch (e) { return null; } })();
    if (!NS) return;

    const typing = el => !!el && (el.isContentEditable || el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && !/^(range|checkbox|radio|button|submit|reset|color)$/i.test(el.type)));   // nur echte Texteingabe – Regler und Auswahllisten halten die Taste nie auf
    // Panik-Taste: Shift + P → sofort zur Startseite (und Verlauf ersetzen)
    document.addEventListener('keydown', e => {
        if (e.shiftKey && (e.key === 'P' || e.key === 'p') && !typing(document.activeElement)) { document.body.style.display = 'none'; location.replace('index.php'); }
    });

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
    function toast(msg, bad) {
        $$('.ns-toast').forEach(t => t.parentNode.removeChild(t));
        const t = document.createElement('div');
        t.className = 'ns-toast' + (bad ? ' bad' : '');
        t.textContent = msg;
        document.body.append(t);
        setTimeout(() => t.classList.add('out'), 2600);
        setTimeout(() => t.remove(), 3200);
    }

    if (!NS.age) {
        $('#ageForm').addEventListener('submit', e => { e.preventDefault(); api('age_ok', { confirm: e.target.confirm.checked ? 1 : '' }).then(() => location.reload()).catch(x => toast(x.message, true)); });
        return;
    }

    // =============== Reiter ===============
    const loaded = {}, TABKEY = 'tab-' + (NS.uid || 0);   // zuletzt offener Reiter je Konto (nur in diesem Browser)
    function tab(n) {
        if (!$('[data-pane="' + n + '"]')) n = 'start';
        $$('#tabs [data-tab]').forEach(b => { b.classList.toggle('on', b.dataset.tab === n); b.setAttribute('aria-pressed', b.dataset.tab === n ? 'true' : 'false'); });
        $$('[data-pane]').forEach(p => { p.hidden = p.dataset.pane !== n; });
        store.set(TABKEY, n);
        if (n === 'favs') loadFavs();
        if (n === 'saved' && !loaded.saved) { loaded.saved = true; loadSaved(); }
        if (n === 'search' && !loaded.search) { loaded.search = true; if (store.get('last', null) && !posts.length) search(false); }
    }
    $('#tabs').addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) tab(b.dataset.tab); });
    document.body.classList.add('ns-js');   // ohne JavaScript bleiben die Vorschaubilder der Startansicht immer unscharf

    // Unschärfe (pro Browser)
    const blur = $('#blurToggle');
    blur.checked = store.get('blur', NS.blur);
    const applyBlur = () => document.body.classList.toggle('ns-blur', blur.checked);
    const nlBlur = $('#nlBlur');
    blur.addEventListener('change', () => { store.set('blur', blur.checked); if (nlBlur) nlBlur.checked = blur.checked; applyBlur(); });
    if (nlBlur) { nlBlur.checked = blur.checked; nlBlur.addEventListener('change', () => { blur.checked = nlBlur.checked; store.set('blur', blur.checked); applyBlur(); }); }
    applyBlur();

    // =============== Suche ===============
    const srcImg = (p, px) => p && p.img ? '<img class="gn-pi" src="' + esc(p.img) + '" width="' + px + '" height="' + px + '" alt=""> ' : '';   // Bild der Quelle
    const form = $('#searchForm'), prov = $('#provider');
    // Quellen mit eigenen Listen (Angaben kommen vom Server): Auswahl neben der Quelle
    const listSel = document.createElement('select');
    listSel.hidden = true;
    prov.after(listSel);
    listSel.addEventListener('change', () => search(false));
    function listsFor(p) {
        listSel.hidden = !p.lists;
        if (!p.lists) return;
        listSel.setAttribute('aria-label', p.listlabel || '');
        listSel.innerHTML = p.lists.map(l => '<option value="' + esc(l.id) + '" data-no-i18n>' + esc(l.name) + '</option>').join('');
    }
    prov.innerHTML = Object.entries(NS.providers).map(([id, p]) => '<option value="' + esc(id) + '" data-bild="' + esc(p.img || '') + '">' + esc(p.name) + (p.needs_key ? ' (Schlüssel nötig)' : '') + '</option>').join('');
    $('#favProv').innerHTML += Object.entries(NS.providers).filter(([id]) => id !== 'strip').filter(([id]) => id !== 'eigen').filter(([, p]) => !p.priv && !p.nofav).map(([id, p]) => '<option value="' + esc(id) + '" data-bild="' + esc(p.img || '') + '">' + esc(p.name) + '</option>').join('');
    const last = store.get('last', null);
    prov.value = last && NS.providers[last.provider] ? last.provider : NS.default;
    if (last) { form.q.value = last.q || ''; form.order.value = last.order || 'new'; }
    let ratingWish = store.get('rating', (last && last.rating) || 'nsfw');   // gewählte Bewertung – bleibt, auch wenn eine Quelle sie nicht kennt
    const wishRating = v => { ratingWish = v; store.set('rating', v); form.rating.value = v; };
    const RD = NS.reddit;   // 9.7: nur gesetzt, wenn die Quelle für diese Person an ist
    const XS = NS.x, RG = NS.redgifs;   // 9.8
    const PX = NS.pixiv;                // Pixiv: Grauzone, nur Besitzerin
    const SOCIAL = NS.social || ['reddit', 'redgifs', 'x'];
    const isSocial = id => SOCIAL.includes(id);
    const isStrip = id => id === 'strip';   // 🔞 GhostStrip: nur vorhanden, wenn der Server die Quelle liefert (volles Tor); keine Favoriten, kein Discord, nie gespeichert
    const isPriv = id => !!(NS.providers[id] || {}).priv;   // private Quellen (Angaben vom Server): keine Favoriten, Links, Merklisten
    const info = id => NS.providers[id] || {};   // Bedien-Angaben der Quelle vom Server (chips, open, nofav, latest, hash, ph)
    const isBox = id => id === 'eigen';   // eigene Dateien (medien-box.js; nur vorhanden, wenn der Server die Quelle liefert)
    const ORDER_STD = form.order.innerHTML;
    let rgKind = store.get('rg-kind', 'gifs'), rgTags = null;
    function provChanged() {
        const p = NS.providers[prov.value];
        $$('[data-quelle]').forEach(b => { if (b.dataset.quelle === prov.value) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current'); });   // linke Leiste im Gleichklang
        const isRd = prov.value === 'reddit' && RD, isX = prov.value === 'x' && XS, isRg = prov.value === 'redgifs' && RG, isPx = prov.value === 'pixiv' && PX, isGs = isStrip(prov.value);
        $('#provHint').innerHTML = esc(p.hint) + (p.needs_key ? ' – <a href="#" data-gosettings>API-Schlüssel eintragen</a>' : '')
            + (isRd && !RD.ready ? '<br>' + esc(RD.hint) : '') + (isRd && !RD.subs.length ? ' – <a href="#" data-gosettings>Subreddits eintragen</a>' : '')
            + (isX && !XS.ready && XS.acc_on && XS.accounts.length ? '<br>' + esc(XS.hint) : '') + (isX && !XS.accounts.length && !(XS.tags || []).length ? ' – <a href="#" data-gosettings>𝕏 Konten oder Hashtags eintragen</a>' : '')
            + (isX && (XS.tags || []).length && !XS.tags_on ? '<br>' + esc(XS.tags_hint) : '')
            + (isRg && !RG.ready ? '<br>' + esc(RG.hint) : '')
            + (isPx ? '<br><span class="ns-grey" role="note">' + gnUi('warnung') + ' ' + esc(PX.notice) + '</span>' + (!PX.ready ? '<br>' + esc(PX.hint) : '') : '');
        $$('#rating option').forEach(o => { o.disabled = (!p.nsfw && o.value !== 'safe') || (!p.sfw && o.value === 'safe'); });
        form.rating.value = ratingWish;
        if (!form.rating.selectedOptions[0] || form.rating.selectedOptions[0].disabled) form.rating.value = p.nsfw ? 'nsfw' : 'safe';
        // RedGIFs: eigene Sortierungen; Reddit/X: Sortierung je Subreddit bzw. immer neueste
        const wantRg = !!isRg, hasRg = form.order.dataset.rg === '1';
        if (wantRg !== hasRg) {
            form.order.innerHTML = wantRg ? Object.entries(RG.sorts).map(([k, l]) => '<option value="' + esc(k) + '">' + esc(l) + '</option>').join('') : ORDER_STD;
            form.order.dataset.rg = wantRg ? '1' : '';
            form.order.value = wantRg ? store.get('rg-sort', 'trending') : 'new';
        }
        if (window.mdBox) window.mdBox.provChanged(isBox(prov.value), form, ORDER_STD);
        listsFor(p);
        if (sf) setTimeout(sf.sync);   // erst wenn Sortierung und Inhalt stehen
        form.order.disabled = !!(isRd || isX || isGs || p.priv || p.latest);
        form.rating.disabled = !!p.priv;
        form.order.title = isRd ? 'Bei Reddit: Sortierung je Subreddit unter Einstellungen' : isX ? 'Bei X: immer die neuesten Beiträge' : isGs ? 'Bei GhostStrip: immer die neuesten Beiträge' : p.latest ? 'Hier immer die neuesten Beiträge' : '';
        $('#saveSearch').disabled = isGs || isBox(prov.value) || !!p.priv;
        $('#saveSearch').title = isGs ? 'GhostStrip-Suchen lassen sich nicht speichern' : 'Suche merken';
        const cats = $('#cats');
        if (isX) {
            cats.hidden = false;
            const cur = form.q.value.trim().replace(/^@/, '').toLowerCase();
            const chip = (v, label, on) => '<button type="button" class="ns-chip' + (on ? ' on' : '') + '" data-cat="' + esc(v) + '" aria-pressed="' + on + '">' + label + '</button>';
            cats.innerHTML = '<span class="ns-small">Quelle:</span>' + chip('', 'alle gemischt', cur === '')
                + XS.accounts.map(a => chip(a.name, '@' + esc(a.name) + (a.media_only ? ' <small>' + gnUi('bild') + '</small>' : ''), cur === a.name.toLowerCase())).join('')
                + (XS.tags_on ? (XS.tags || []).map(t => chip('#' + t, '#' + esc(t), cur === '#' + t)).join('') : '');
            form.q.placeholder = 'X-Konto oder #Hashtag aus deiner Liste – leer = alle gemischt';
        } else if (isRg) {
            cats.hidden = false;
            const chips = () => '<span class="ns-small">Art:</span>' + [['gifs', 'Videos & GIFs'], ['images', 'Bilder']].map(([k, l]) => '<button type="button" class="ns-chip' + (rgKind === k ? ' on' : '') + '" data-rgkind="' + k + '" aria-pressed="' + (rgKind === k) + '">' + l + '</button>').join('')
                + (rgTags && rgTags.length ? '<span class="ns-small">Beliebt:</span>' + rgTags.slice(0, 24).map(t => '<button type="button" class="ns-chip' + (form.q.value === t.tag ? ' on' : '') + '" data-cat="' + esc(t.tag) + '">' + esc(t.tag) + '</button>').join('') : '');
            cats.innerHTML = chips();
            if (rgTags === null) { rgTags = []; api('redgifs_tags').then(r => { rgTags = r.tags || []; if (prov.value === 'redgifs') cats.innerHTML = chips(); }).catch(() => {}); }
            form.q.placeholder = 'Suchbegriff/Tag (leer = furry) · @Ersteller · RedGIFs-Adresse';
        } else if (isRd) {
            cats.hidden = false;
            const cur = form.q.value.trim().replace(/^\/?r\//i, '').toLowerCase();
            cats.innerHTML = '<span class="ns-small">Subreddit:</span><button type="button" class="ns-chip' + (cur === '' ? ' on' : '') + '" data-cat="" aria-pressed="' + (cur === '') + '">alle gemischt</button>'
                + RD.subs.map(s => '<button type="button" class="ns-chip' + (cur === s.name.toLowerCase() ? ' on' : '') + '" data-cat="' + esc(s.name) + '" aria-pressed="' + (cur === s.name.toLowerCase()) + '">r/' + esc(s.name) + ' <small>' + esc(RD.sorts[s.sort] || s.sort) + (s.nsfw_only ? ' · 18+' : '') + '</small></button>').join('');
            form.q.placeholder = 'Subreddit aus deiner Liste – leer = alle gemischt';
        } else if (p.chips) {   // Quelle mit eigener Liste: Einträge als Schnellwahl
            cats.hidden = false;
            const cur = form.q.value.trim().toLowerCase();
            cats.innerHTML = '<span class="ns-small">Quelle:</span>' + [''].concat(p.chips).map(c => '<button type="button" class="ns-chip' + (cur === c ? ' on' : '') + '" data-cat="' + esc(c) + '" aria-pressed="' + (cur === c) + '">' + (c === '' ? 'alle gemischt' : esc(c)) + '</button>').join('');
            form.q.placeholder = p.ph || '';
        } else if (p.cats) {
            const nsfw = form.rating.value !== 'safe';
            cats.hidden = false;
            cats.innerHTML = '<span class="ns-small">Kategorie:</span>' + (nsfw ? p.cats.nsfw : p.cats.sfw).map(c => '<button type="button" class="ns-chip' + (form.q.value === c ? ' on' : '') + '" data-cat="' + esc(c) + '">' + esc(c) + '</button>').join('');
            form.q.placeholder = 'Kategorie, z. B. ' + (nsfw ? p.cats.nsfw : p.cats.sfw)[0];
        } else if (isGs) { cats.hidden = true; form.q.placeholder = 'Text, #Hashtag oder @Konto – leer = neueste'; }
        else if (isPx) { cats.hidden = true; form.q.placeholder = 'Schlagwörter, z. B. 風景 fox -ai · leer = Rangliste · @Nutzer-Nr. · Pixiv-Adresse'; }
        else if (p.priv) { cats.hidden = true; form.q.placeholder = 'In den geladenen Beiträgen filtern'; }
        else { cats.hidden = true; form.q.placeholder = isBox(prov.value) ? 'Datei- und Ordnernamen (-wort schließt aus)' : 'Tags, z. B. fox solo -feral'; }
    }
    // Favoriten für Suchen und Begriffe (assets/js/medien-suchfav.js)
    const RATING = { safe: 'Nur sicher (SFW)', nsfw: 'Nur NSFW', questionable: 'Fragwürdig', explicit: 'Explizit', all: 'Alles' };
    const sorts = id => id === 'redgifs' && RG ? RG.sorts : null;
    const sf = window.mdSuchfav.create({
        data: NS.sfav, api, toast, form, input: form.q, anchor: form.q.closest('.ns-tagwrap'), src: id => NS.providers[id], ratings: RATING, sorts,
        snapshot: () => ({ provider: prov.value, q: form.q.value.trim(), order: form.order.disabled ? '' : form.order.value, rating: form.rating.disabled ? '' : form.rating.value,
            folder: info(prov.value).lists ? listSel.value : '', kind: prov.value === 'redgifs' ? rgKind : '' }),
        run: s => {
            if (!NS.providers[s.provider]) return;
            if (s.kind) { rgKind = s.kind; store.set('rg-kind', rgKind); }
            if (s.rating) wishRating(s.rating);
            prov.value = s.provider; form.q.value = s.q || ''; provChanged();
            if (s.order) form.order.value = s.order;
            if (s.folder && info(s.provider).lists) listSel.value = s.folder;
            tab('search'); search(false);
        },
    });
    const alsFavorit = s => { const p = info(s.provider); return { provider: s.provider, q: s.q || '', order: p.latest || p.priv ? '' : s.order || '', rating: p.priv ? '' : s.rating || '', folder: '', kind: '' }; };
    prov.addEventListener('change', () => { if (NS.providers[prov.value].cats || NS.providers[prov.value].chips || prov.value === 'x' || prov.value === 'reddit') form.q.value = ''; provChanged(); });
    form.order.addEventListener('change', () => { if (form.order.dataset.rg === '1') store.set('rg-sort', form.order.value); });
    $('#cats').addEventListener('click', e => { const b = e.target.closest('[data-rgkind]'); if (b) { rgKind = b.dataset.rgkind; store.set('rg-kind', rgKind); provChanged(); if (form.q.value.trim()) search(false); } });
    form.rating.addEventListener('change', () => { wishRating(form.rating.value); provChanged(); });
    $('#cats').addEventListener('click', e => { const b = e.target.closest('[data-cat]'); if (b) { form.q.value = b.dataset.cat; provChanged(); search(false); } });
    document.addEventListener('click', e => { if (e.target.closest('[data-gosettings]')) { e.preventDefault(); $('#lb').hidden = true; document.body.style.overflow = ''; tab('settings'); } });
    provChanged();
    if (last && last.provider === 'redgifs' && RG && RG.sorts[last.order]) form.order.value = last.order;

    let posts = [], shown = [], page = 1, busy = false, again = false, current = null, cursor = '', mehr = false;
    /** Treffer zeigen (gefiltert nach Art); nichts Passendes dabei → Hinweis */
    function show() {
        const box = $('#results');
        shown = window.mdArt.filter(posts);
        if (shown.length || !posts.length) return renderGrid(box, shown);
        box._list = null; box.innerHTML = '<div class="ns-empty">' + esc(window.mdArt.leer(mehr)) + '</div>';
    }
    window.mdArt.init(form, () => { if (!posts.length) return; if (window.mdReihe) window.mdReihe.clear(); $('#results')._list = null; show(); if (!busy && window.mdArt.nachladen(shown.length, mehr)) search(true); },
        p => p.provider === 'iwara' || p.rg ? 'video' : p.provider === 'pixiv' && p.tags.includes('ugoira') ? 'gif' : '');   // Videoportal, Video-Link (das Bild ist nur die Vorschau), Bildfolge
    function search(more) {
        sf.sync();
        if (busy) { if (!more) again = true; return; }   // neue Suche während einer laufenden: danach nachholen
        busy = true;
        let gut = false;   // nach einem Fehler nie von selbst weiterladen
        const box = $('#results');
        if (!more) { page = 1; posts = []; shown = []; mehr = false; window.mdArt.neu(); cursor = ''; if (window.mdReihe) window.mdReihe.clear(); box._list = null; box.innerHTML = '<div class="ns-empty">Suche …</div>'; } else page++;
        const q = more && current ? Object.assign({}, current, { page })   // weiterblättern: laufende Suche, nicht das inzwischen geänderte Formular
            : { provider: prov.value, q: form.q.value.trim(), rating: form.rating.value, order: form.order.value, page };
        if (!more && window.mdBox && isBox(prov.value)) q.folder = window.mdBox.folder();
        if (!more) q.kind = q.provider === 'redgifs' ? rgKind : '';
        if (!more && (NS.providers[q.provider] || {}).lists) q.folder = listSel.value;
        if (!isBox(q.provider) && !isPriv(q.provider)) store.set('last', q);   // eigene Dateien: Suche und Ordner nicht im Browser merken
        current = q;
        api('search', Object.assign({}, q, { cursor: more ? cursor : '' })).then(r => {
            gut = true; cursor = r.cursor || ''; mehr = !!r.more;
            const have = new Set(posts.map(p => p.key));
            posts = posts.concat(r.posts.filter(p => !p.key || !have.has(p.key)));
            if (window.mdBox && isBox(q.provider)) window.mdBox.result(r);
            show();
            const hid = r.hidden ? r.hidden + ' Treffer durch die Sperrlisten ausgeblendet.' : '';
            const msg = (r.notes || []).concat(posts.length && hid ? [hid] : []);
            if (msg.length) toast(msg.join(' · '), !!(r.notes && r.notes.length));
            if (!posts.length) box.innerHTML = '<div class="ns-empty">' + (r.empty ? esc(r.empty) : r.more ? 'Auf diesen Seiten nichts Passendes – mit „Mehr laden“ weitersuchen.' : 'Nichts gefunden.') + (hid ? ' ' + hid : '')
                + (r.why && r.why.length ? '<div class="ns-small ns-why">Warum: ' + r.why.map(esc).join(' · ') + '</div>' : '') + '</div>';   // nur Besitzerin bekommt „why“
            $('#moreBtn').hidden = !r.more;
        }).catch(x => { if (!more) $('#moreBtn').hidden = true; if (!more) box.innerHTML = '<div class="ns-error">' + gnUi('warnung') + ' ' + esc(x.message) + '</div>'; else toast(x.message, true); page = Math.max(1, page - 1); })
            .finally(() => { busy = false; if (again) { again = false; search(false); } else if (gut && posts.length && window.mdArt.nachladen(shown.length, mehr)) search(true); });
    }
    form.addEventListener('submit', e => { e.preventDefault(); $('#ac').hidden = true; search(false); });
    $('#moreBtn').addEventListener('click', () => { window.mdArt.neu(); search(true); });
    // Endlos-Scrollen
    if ('IntersectionObserver' in window) new IntersectionObserver(en => { if (en[0].isIntersecting && !$('#moreBtn').hidden && !busy && !$('[data-pane=search]').hidden) search(true); }, { rootMargin: '600px' }).observe($('#moreBtn'));

    const RT = { s: ['S', 'Sicher'], q: ['Q', 'Fragwürdig'], e: ['E', 'Explizit'] };

    // ---- Bilder laden mit Ausweichweg: direkt → über den eigenen Server → größere Variante über den Server ----
    // Blockiert der Browser die Bilder-Seite (Werbeblocker, DNS-/Jugendschutzfilter, Hotlink-Schutz), schaltet die Galerie
    // nach einigen Fehlschlägen automatisch auf „über den Server“ um.
    const auto = { direct: 0, on: store.get('autoproxy', false) };
    const isProxy = u => /(?:medien|nsfw)\.php\?img=/.test(u || '');
    function sources(p, kind) {
        if (p.priv && kind === 'preview') return [p.v_preview];   // nie ersatzweise das Original laden
        const direct = { preview: p.v_preview, sample: p.v_sample, url: p.v_url }[kind], prox = { preview: p.x_preview, sample: p.x_sample, url: p.x_url }[kind];
        const extra = kind === 'preview' ? [p.x_sample] : kind === 'sample' ? [p.x_url] : [];
        const list = (auto.on ? [prox, direct] : [direct, prox]).concat(extra).filter(Boolean);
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
        let fb = [];
        try { fb = JSON.parse(el.dataset.fb); } catch (x) {}
        if (!isProxy(el.getAttribute('src'))) auto.direct++;
        if (fb.length) { el.dataset.fb = JSON.stringify(fb.slice(1)); el.dataset.fell = '1'; el.src = fb[0]; return; }
        const item = el.closest('.ns-item');
        if (item) item.classList.add('broken');
        else if (el.closest('#lbMedia')) $('#lbMedia').innerHTML = '<div class="ns-error">Das Bild ließ sich weder direkt noch über deinen Server laden. <a href="#" data-gosettings>Bilder-Test</a> zeigt den Grund.</div>';
    }, true);
    document.addEventListener('load', e => {
        const el = e.target;
        if (!el || !el.dataset || el.dataset.fell !== '1' || auto.on || !isProxy(el.getAttribute('src')) || auto.direct < 3) return;
        auto.on = true;
        store.set('autoproxy', true);
        toast('Dein Browser konnte die Bilder nicht direkt laden – sie kommen ab jetzt über deinen Server.');
    }, true);
    const dur = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');   // 9.6: Iwara-Videolänge
    /** 9.8: Abzeichen für GhostSocial-API-Beiträge (Video/GIF/Galerie/RedGIFs-Link) */
    function socialBadge(p) {
        const m = p.media || [], f = m[0] || {};
        let b = f.t === 'video' ? '▶ Video' + (f.dur ? ' ' + dur(f.dur) : '') : f.t === 'gif' ? 'GIF' : p.rg ? '▶ RedGIFs' : '';
        if (m.length > 1) b += (b ? ' · ' : '') + m.length + ' Bilder';
        else if (p.provider === 'pixiv' && p.pages > 1) b += (b ? ' · ' : '') + p.pages + ' Seiten';
        if (p.provider === 'pixiv' && p.tags.includes('ugoira')) b += (b ? ' · ' : '') + '▶ Ugoira';
        return b ? '<b>' + esc(b) + '</b>' : '';
    }
    // Vorschaubild der Kachel; private Quellen lädt die Warteschlange (assets/js/medien-player.js)
    const thumb = p => p.priv && /^medien\.php\?/.test(p.v_preview) ? '<img data-q="' + esc(p.v_preview) + '" alt="" referrerpolicy="no-referrer">'
        : media('img', sources(p, 'preview'), 'alt="" loading="lazy" referrerpolicy="no-referrer"');
    function renderGrid(box, list) {
        const old = box._list, keep = old && old.length && list.length >= old.length && list[0].priv && box.children.length === old.length && old.every((p, i) => p.key === list[i].key) ? old.length : 0;   // private Quellen: nur Neues anhängen
        const html = list.slice(keep).map((p, k) => { const i = keep + k; return '<button type="button" class="ns-item r-' + esc(p.rating) + '" data-i="' + i + '" title="' + esc(p.title || p.tags.slice(0, 12).join(' ')) + '">'
            + thumb(p)
            + '<span class="ns-badges"><b class="ns-rt">' + (isStrip(p.provider) || isBox(p.provider) ? '18+' : RT[p.rating][0]) + '</b>' + (p.provider === 'reddit' && p.tags[0] ? '<b>r/' + esc(p.tags[0]) + '</b>' : '') + ((p.provider === 'x' || isStrip(p.provider) || info(p.provider).hash) && p.acct ? '<b>@' + esc(p.acct) + '</b>' : '')
            + (isSocial(p.provider) || isStrip(p.provider) ? socialBadge(p) : p.provider === 'iwara' ? '<b>▶ Video' + (p.duration ? ' ' + dur(p.duration) : '') + '</b>' : p.video ? '<b>▶ ' + esc(p.ext) + '</b>' : p.ext === 'gif' ? '<b>GIF</b>' : '') + (p.fav ? '<b class="fav">' + gnUi('stern') + '</b>' : '') + '</span>'
            + (p.score ? '<span class="ns-score">' + gnUi('hochladen') + ' ' + p.score + '</span>' : '') + '</button>'; }).join('');
        if (keep) box.insertAdjacentHTML('beforeend', html); else box.innerHTML = html;
        box._list = list;
        if (window.mdReihe) window.mdReihe.add(box);
    }
    ['#results', '#favBox'].forEach(s => $(s).addEventListener('click', e => { const b = e.target.closest('[data-i]'); if (b) openLb(e.currentTarget._list, +b.dataset.i, b); }));

    // Tag-Vorschläge
    let acTimer = null, acSel = -1;
    const ac = $('#ac');
    form.q.addEventListener('input', () => {
        clearTimeout(acTimer);
        const p = NS.providers[prov.value];
        const term = form.q.value.split(/\s+/).pop();
        if (!p.auto || term.replace(/^[-~]/, '').length < 2) { ac.hidden = true; return; }
        acTimer = setTimeout(() => api('autocomplete', { provider: prov.value, term }).then(r => {
            acSel = -1;
            ac.hidden = !r.tags.length;
            ac.innerHTML = r.tags.map(t => '<button type="button" data-tag="' + esc(t.tag) + '"><span>' + esc(t.tag) + '</span>' + (t.count ? '<small>' + Number(t.count).toLocaleString('de-DE') + '</small>' : '') + '</button>').join('');
        }).catch(() => { ac.hidden = true; }), 250);
    });
    const pickTag = t => { const parts = form.q.value.split(/\s+/); parts[parts.length - 1] = t; form.q.value = parts.join(' ') + ' '; ac.hidden = true; form.q.focus(); };
    ac.addEventListener('click', e => { const b = e.target.closest('[data-tag]'); if (b) pickTag(b.dataset.tag); });
    form.q.addEventListener('keydown', e => {
        if (ac.hidden) return;
        const items = $$('button', ac);
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); acSel = (acSel + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length; items.forEach((b, i) => b.classList.toggle('on', i === acSel)); }
        if ((e.key === 'Enter' || e.key === 'Tab') && acSel >= 0) { e.preventDefault(); pickTag(items[acSel].dataset.tag); }
        if (e.key === 'Escape') ac.hidden = true;
    });
    document.addEventListener('click', e => { if (!e.target.closest('.ns-tagwrap')) ac.hidden = true; });

    // =============== Lightbox ===============
    const lb = $('#lb');
    let lbList = [], lbIdx = 0;
    // Fokus merken (Kachel oder Leisten-Knopf), in die Großansicht setzen und nach dem Schließen zurückgeben
    let lbBack = null;
    function fokusMerken(el) {
        const box = el && el.closest && el.closest('[id]'), i = el && el.dataset ? el.dataset.i : undefined;
        return () => setTimeout(() => {   // erst danach: die Leisten sind dann nicht mehr „inert“
            let z = el;
            if (z && !z.isConnected && box && i !== undefined) z = box.querySelector('[data-i="' + i + '"]');   // Raster neu gezeichnet
            if (z && z.isConnected && z !== document.body && lb.hidden) z.focus({ preventScroll: true });
        }, 0);
    }
    function openLb(list, i, from) {
        if (lb.hidden) lbBack = fokusMerken(from || document.activeElement);
        lbList = list; lbIdx = i; renderLb(); lb.hidden = false; document.body.style.overflow = 'hidden';
        $('.ns-lbx', lb).focus({ preventScroll: true });
    }
    // Diashow: blättert automatisch weiter (Taste S), bei Videos erst nach dem Ende
    let slide = null;
    const slideSec = () => +(localStorage.getItem('ns-slide') || 6);
    function stopSlide() { clearTimeout(slide); slide = null; const b = $('[data-a=slide]'); if (b) b.textContent = '▶ Diashow'; }
    function nextSlide() {
        clearTimeout(slide);
        slide = setTimeout(() => { if (lb.hidden) return stopSlide(); onward(() => { if (!slide) return; lbIdx = (lbIdx + 1) % lbList.length; renderLb(); armSlide(); }); }, slideSec() * 1000);
    }
    function armSlide() {
        const b = $('[data-a=slide]'); if (b) b.textContent = 'Diashow (' + slideSec() + ' s)';
        const v = $('#lbMedia video');
        if (v) { clearTimeout(slide); slide = 1; v.loop = false; v.addEventListener('ended', () => { if (slide) onward(() => { if (!slide) return; lbIdx = (lbIdx + 1) % lbList.length; renderLb(); armSlide(); }); }, { once: true }); }
        else nextSlide();
    }
    // Von selbst weiter (Diashow, Player): vorher fragt der Browser den Server, ob der Bereich noch offen ist (zählt nicht als Aktivität). Nein → sofort zu.
    function onward(go) {
        const p = lbList[lbIdx];
        if (window.gpSeit && window.gpSeit() > 7200000) { stopSlide(); toast('Schaust du noch? Zum Weiterschauen klicken'); return; }   // wie im Player: 2 Stunden ohne Eingabe
        api('gate').then(() => { if (!lb.hidden && lbList[lbIdx] === p && !document.querySelector('.gn-lock')) go(); })
            .catch(x => { if (x.status) { closeLb(); document.body.style.display = 'none'; location.replace('medien.php'); } else stopSlide(); });
    }
    function toggleSlide() { if (slide) stopSlide(); else armSlide(); }
    function closeLb() {
        stopSlide(); stopPlayer(); lb.hidden = true; document.body.style.overflow = ''; $('#lbMedia').innerHTML = '';
        if (lbBack) { lbBack(); lbBack = null; }
    }

    // =============== 9.8: Abspielen für Reddit, RedGIFs und X ===============
    // Medien kommen immer direkt vom Anbieter (Seite sendet keinen Referer: <meta name="referrer" content="no-referrer">) – nie über diesen Server.
    // GIFs: stumm, Endlosschleife. Videos: mp4; Reddit-Videos mit Ton über HLS (hls.js, Apache-2.0, assets/vendor/hls.js-1.7.4), bei Fehlern mp4 ohne Ton bzw. kleinere Fassung.
    let hlsObj = null, hlsLoad = null, gIdx = 0;
    function stopPlayer() { if (hlsObj) { try { hlsObj.destroy(); } catch (x) {} hlsObj = null; } }
    function loadHls() {
        if (window.Hls) return Promise.resolve(window.Hls);
        if (!hlsLoad) hlsLoad = new Promise((res, rej) => { const sc = document.createElement('script'); sc.src = NS.hls; sc.async = true; sc.onload = () => (window.Hls ? res(window.Hls) : rej(new Error('hls'))); sc.onerror = () => { hlsLoad = null; rej(new Error('hls')); }; document.head.append(sc); });
        return hlsLoad;
    }
    function playVideo(v, m, p) {
        const fall = [m.src, m.sd].filter((u, i, a) => u && a.indexOf(u) === i);
        let k = 0;
        const next = () => { stopPlayer(); if (k < fall.length) { v.src = fall[k++]; v.play().catch(() => {}); } else $('#lbMedia').insertAdjacentHTML('beforeend', '<div class="ns-error">Das Video ließ sich hier nicht abspielen – „Beim Anbieter öffnen“ geht immer.</div>'); };
        v.addEventListener('error', () => { if (!hlsObj) next(); });
        const wantHls = m.hls && (m.hls === m.src || (m.audio !== false && p.provider === 'reddit'));   // Video nur als HLS-Liste, oder Reddit (Ton nur über HLS)
        if (!wantHls) return next();
        if (v.canPlayType('application/vnd.apple.mpegurl')) { v.src = m.hls; v.play().catch(() => {}); return; }   // Safari kann HLS selbst
        loadHls().then(H => {
            if (!H.isSupported() || lbList[lbIdx] !== p) return next();
            hlsObj = new H({ enableWorker: false, capLevelToPlayerSize: true });
            hlsObj.on(H.Events.ERROR, (ev, d) => { if (d && d.fatal) next(); });
            hlsObj.loadSource(m.hls); hlsObj.attachMedia(v);
            v.play().catch(() => {});
        }).catch(next);
    }
    function renderSocial(p) {
        stopPlayer();
        const list = p.rgMedia || p.pmedia || p.media || [], m = list[Math.min(gIdx, list.length - 1)];
        const box = $('#lbMedia');
        if (!m) { box.innerHTML = '<div class="ns-iw">' + media('img', sources(p, 'sample'), 'alt="" referrerpolicy="no-referrer"') + (p.rg ? '<button type="button" class="ns-iwplay" data-a="rgplay" aria-label="RedGIFs abspielen">▶</button>' : '') + '</div>'; return; }
        const pos = list.length > 1 ? '<div class="ns-gbar"><button type="button" class="btn btn-sm" data-g="-1" aria-label="Vorheriges Bild der Galerie">‹</button><span>' + (gIdx + 1) + ' / ' + list.length + '</span><button type="button" class="btn btn-sm" data-g="1" aria-label="Nächstes Bild der Galerie">›</button></div>' : '';
        const pxMore = p.provider === 'pixiv' && p.pages > 1 && !p.rgMedia ? '<div class="ns-iwbar"><button type="button" class="btn btn-sm btn-gold" data-a="pxpages">' + (p.pages > 20 ? 'Erste 20 von ' : 'Alle ') + Number(p.pages) + ' Seiten laden</button></div>'
            : p.provider === 'pixiv' && p.tags.includes('ugoira') ? '<div class="ns-iwbar"><a class="btn btn-sm" href="' + esc(p.page) + '" target="_blank" rel="noopener noreferrer">▶ Bewegtes Bild auf Pixiv ansehen</a></div>' : '';
        if (m.t === 'image') { box.innerHTML = '<img src="' + esc(m.src) + '" alt="' + esc(m.alt || '') + '" referrerpolicy="no-referrer">' + pos + pxMore + (p.rg ? '<div class="ns-iwbar"><button type="button" class="btn btn-sm btn-gold" data-a="rgplay">▶ RedGIFs abspielen</button></div>' : ''); return; }
        const gif = m.t === 'gif', calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;   // weniger Bewegung: GIFs nicht von selbst starten
        box.innerHTML = '<video playsinline preload="metadata"' + (gif ? (calm ? ' loop muted controls' : ' autoplay loop muted') : ' controls autoplay') + (m.poster ? ' poster="' + esc(m.poster) + '"' : '') + ' aria-label="' + esc(gif ? 'GIF' : 'Video') + '"></video>' + pos
            + (p.rg ? '<div class="ns-iwbar"><button type="button" class="btn btn-sm btn-gold" data-a="rgplay">▶ Original von RedGIFs</button></div>' : '');
        const v = $('video', box);
        if (gif) { v.muted = true; v.src = m.src; if (!calm) v.play().catch(() => {}); v.addEventListener('error', () => { if (m.sd && v.src !== m.sd) v.src = m.sd; }); }
        else playVideo(v, m, p);
    }
    function rgPlay(p, btn) {   // RedGIFs-Link in einem Reddit-Beitrag: über den Dienst auflösen, dann direkt von RedGIFs abspielen
        btn.disabled = true; btn.textContent = '…';
        api('redgifs_play', { id: p.rg }).then(r => { if (lbList[lbIdx] !== p) return; p.rgMedia = r.media; gIdx = 0; renderSocial(p); })
            .catch(x => { btn.disabled = false; btn.textContent = '▶'; toast(x.message, true); });
    }
    const SRC_LINK = { reddit: 'Auf Reddit öffnen', redgifs: 'Auf RedGIFs öffnen', x: '𝕏 Auf X öffnen', pixiv: 'Auf Pixiv öffnen' };
    function pxPages(p, btn) {   // Pixiv: alle Seiten eines Werks (Bilder über deinen Server)
        btn.disabled = true; btn.textContent = '…';
        api('pixiv_pages', { id: p.id }).then(r => { if (lbList[lbIdx] !== p) return; p.rgMedia = r.media; gIdx = 0; renderSocial(p); })
            .catch(x => { btn.disabled = false; btn.textContent = 'Seiten laden'; toast(x.message, true); });
    }

    /** Schlagwort-Knopf mit kleinem Stern (eigene Quellen ohne Stern) */
    const tagKnopf = (p, t, k) => { const star = p.priv || p.nofav ? '' : sf.sternBegriff(t, p.provider), b = '<button type="button"' + (k ? ' class="' + k + '"' : '') + ' data-t="' + esc(t) + '">' + esc(t) + '</button>'; return star ? '<span class="sf-tag">' + b + star + '</span>' : b; };
    function renderLb() {
        const p = lbList[lbIdx];
        if (!p) return;
        const P = NS.providers[p.provider] || { name: p.provider };
        if (isSocial(p.provider) || isStrip(p.provider)) renderSocial(p);   // GhostStrip: Bilder (auch mehrere) über strip.php
        else { stopPlayer();
        if (isBox(p.provider) && !p.video && window.mdBox) window.mdBox.view(p, $('#lbMedia'));   // erst die fertige Vorschau, dann das große Bild
        else $('#lbMedia').innerHTML = p.provider === 'iwara'   // 9.6: erst Vorschaubild, Abspielen holt frische Adressen (laufen bei Iwara ab)
            ? '<div class="ns-iw">' + media('img', sources(p, 'sample'), 'alt="" referrerpolicy="no-referrer"') + '<button type="button" class="ns-iwplay" data-a="iwplay" aria-label="Video abspielen">▶</button></div>'
            : p.video ? media('video', sources(p, 'url'), 'controls autoplay loop playsinline referrerpolicy="no-referrer"')
            : media('img', sources(p, 'sample'), 'alt="" referrerpolicy="no-referrer" data-full="1" title="Klicken für volle Auflösung"' + (p.priv ? ' data-wait="0"' : '')); }
        const artist = new Set(p.artists);
        $('#lbSide').innerHTML = '<div class="ns-lbtitle">' + srcImg(P, 22) + esc(P.name) + (isBox(p.provider) || p.priv ? '' : ' #' + esc(p.id)) + '</div>' + ((isBox(p.provider) || p.priv) && p.folder ? '<div class="ns-meta"><span data-no-i18n>' + esc(p.folder) + '</span></div>' : '') + (p.title ? (p.priv ? '<p class="ns-lbtext" data-no-i18n style="white-space:pre-wrap;margin:.4rem 0">' + esc(p.title) + '</p>' : '<div class="ns-lbtitle" data-no-i18n>' + esc(p.title) + '</div>') : '')
            + '<div class="ns-meta"><span class="ns-rt r-' + esc(p.rating) + '">' + (isStrip(p.provider) ? '18+ Darkroom' : isBox(p.provider) ? '18+' : RT[p.rating][1]) + '</span>' + (p.w ? '<span>' + p.w + '×' + p.h + '</span>' : '') + (p.ext ? '<span>' + esc(p.ext.toUpperCase()) + '</span>' : '') + (p.score ? '<span>' + gnUi('hochladen') + ' ' + p.score + '</span>' : '') + (p.favs ? '<span>' + gnUi('herz') + ' ' + p.favs + '</span>' : '') + '</div>'
            + (isStrip(p.provider) ? (p.at ? '<div class="ns-meta"><span>' + esc(new Date(p.at).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' })) + '</span></div>' : '')
                + (p.text ? '<p class="ns-lbtext" data-no-i18n style="white-space:pre-wrap;margin:.4rem 0">' + esc(p.text) + '</p>' : '') : '')
            + '<div class="ns-acts">' + (isStrip(p.provider) || isBox(p.provider) || p.priv || P.nofav ? '' : '<button type="button" class="btn btn-sm' + (p.fav ? ' btn-gold' : '') + '" data-a="fav">' + (p.fav ? 'Favorit' : '☆ Favorit') + '</button>')
            + (isStrip(p.provider) ? (p.dr ? '<a class="btn btn-sm btn-gold" href="' + esc(p.dr) + '" target="_blank" rel="noopener noreferrer" title="Profil von @' + esc(p.acct) + ' im Darkroom">Im Darkroom öffnen</a>' : '')
                + '<a class="btn btn-sm" href="' + esc(p.page) + '" target="_blank" rel="noopener">GhostStrip-Seite</a>'
            : p.provider === 'iwara' ? '<a class="btn btn-sm btn-gold" href="' + esc(p.page) + '" target="_blank" rel="noopener noreferrer">▶ Auf Iwara ansehen</a>'
                : isSocial(p.provider) ? '<a class="btn btn-sm btn-gold" href="' + esc(p.page) + '" target="_blank" rel="noopener noreferrer">' + (P.open ? esc(P.open) : SRC_LINK[p.provider]) + '</a>' + (p.rg ? '<a class="btn btn-sm" href="https://www.redgifs.com/watch/' + esc(p.rg) + '" target="_blank" rel="noopener noreferrer">RedGIFs</a>' : '')
                : isBox(p.provider) || p.priv ? ''
                : '<a class="btn btn-sm" href="' + esc(p.page) + '" target="_blank" rel="noopener noreferrer">Seite</a><a class="btn btn-sm" href="' + esc(p.url) + '" target="_blank" rel="noopener noreferrer">Original</a>')
            + (isBox(p.provider) || p.priv ? '' : '<button type="button" class="btn btn-sm" data-a="copy">⧉ Link</button>') + '<button type="button" class="btn btn-sm" data-a="slide" title="Taste S · Rechtsklick = Tempo">' + (slide ? 'Diashow (' + slideSec() + ' s)' : '▶ Diashow') + '</button>' + (NS.discord && !isSocial(p.provider) && !isBox(p.provider) && !isStrip(p.provider) && !p.priv ? '<button type="button" class="btn btn-sm" data-a="discord">Discord</button>' : '') + '</div>'
            + '<div id="dcBox"></div>'
            + (p.artists.length && !isStrip(p.provider) ? '<h4>Künstler</h4><div class="ns-tags">' + p.artists.map(a => tagKnopf(p, a, 'art')).join('') + '</div>' : '')
            + (p.sources.length ? '<h4>Quellen</h4><div class="ns-srcs">' + p.sources.slice(0, 5).map(s => '<a href="' + esc(s) + '" target="_blank" rel="noopener noreferrer">' + esc(s.replace(/^https?:\/\/(www\.)?/, '').slice(0, 50)) + '</a>').join('') + '</div>' : '')
            + ((isStrip(p.provider) || isBox(p.provider) || p.priv) && !p.tags.length ? '' : '<h4>' + (isStrip(p.provider) ? 'Hashtags' : 'Tags') + ' <small>(klicken = hinzufügen, ⇧-Klick = ausschließen)</small></h4>')
            + '<div class="ns-tags">' + p.tags.filter(t => !artist.has(t)).map(t => tagKnopf(p, t, '')).join('') + '</div>'
            + '<p class="ns-small">← → blättern (im angeklickten Video: spulen)' + (isStrip(p.provider) || isBox(p.provider) || p.priv || P.nofav ? '' : ' · F = Favorit') + ' · Esc = schließen</p>';
        $$('.ns-nav').forEach(b => { b.hidden = lbList.length < 2; });
        // eigene Quellen bekommen die Zusatz-Knöpfe nur, wenn der Beitrag einen Beleg dafür mitbringt
        const extra = !p.priv || !!(p.dl || p.wh);
        if (window.mdAblage && extra) window.mdAblage.lightbox(p, $('#lbSide .ns-acts'));
        if (extra) document.dispatchEvent(new CustomEvent('md:lightbox', { detail: { post: p, acts: $('#lbSide .ns-acts') } }));
        if (window.mdBox && isBox(p.provider)) window.mdBox.lightbox(p, $('#lbSide .ns-acts'), { api, toast, gone: () => { posts = posts.filter(x => x.key !== p.key); closeLb(); show(); } });
    }
    // Player: nächstes Video in den Treffern (Bilder überspringen); kurz vor dem Ende weitere Treffer holen. Läuft die Diashow, blättert sie selbst.
    lb.addEventListener('gp-next', e => {
        if (slide && $('#lbMedia video') && $('#lbMedia video').ended) return;
        const all = ['#results', '#favBox'].map(s => $(s) && $(s)._list).find(l => l && l[lbIdx] === lbList[lbIdx]);
        if (all) lbList = all;
        if (all === shown && lbIdx > shown.length - 5 && !$('#moreBtn').hidden) search(true);
        for (let i = lbIdx + 1; i < lbList.length; i++) { const p = lbList[i]; if (p.provider !== 'iwara' && (p.video || (p.media && p.media[0] && p.media[0].t !== 'image'))) { e.preventDefault(); const from = lbList[lbIdx]; onward(() => { if (lbList[lbIdx] !== from) return; lbIdx = i; gIdx = 0; renderLb(); if (slide) armSlide(); }); return; } }
    });
    lb.addEventListener('click', e => {
        if (e.target === lb || e.target.closest('[data-close]')) return closeLb();
        const nav = e.target.closest('[data-nav]');
        if (nav) { lbIdx = (lbIdx + +nav.dataset.nav + lbList.length) % lbList.length; gIdx = 0; renderLb(); return; }
        const g = e.target.closest('[data-g]');
        if (g) { const n = (lbList[lbIdx].rgMedia || lbList[lbIdx].media || []).length; gIdx = (gIdx + +g.dataset.g + n) % n; renderSocial(lbList[lbIdx]); return; }
        const im = e.target.closest('img[data-full]');
        if (im && !im.classList.contains('full')) { const l = sources(lbList[lbIdx], 'url'); im.dataset.fb = JSON.stringify(l.slice(1)); im.src = l[0]; im.classList.add('full'); return; }
        const t = e.target.closest('[data-t]');
        if (t && lbList[lbIdx].provider === 'reddit') {   // Reddit: Klick auf das Subreddit öffnet es (nur aus der eigenen Liste)
            const s = RD && RD.subs.find(x => x.name.toLowerCase() === t.dataset.t.toLowerCase());
            if (s) { prov.value = 'reddit'; form.q.value = s.name; closeLb(); tab('search'); provChanged(); search(false); }
            return;
        }
        if (t && lbList[lbIdx].provider === 'x') {   // X: Klick auf das Konto öffnet es (nur aus der eigenen Liste)
            const a = XS && XS.accounts.find(x => x.name.toLowerCase() === t.dataset.t.replace(/^@/, '').toLowerCase());
            if (a) { prov.value = 'x'; form.q.value = a.name; closeLb(); tab('search'); provChanged(); search(false); }
            return;
        }
        if (t && info(lbList[lbIdx].provider).hash) {   // Hashtag = neue Suche, Konto = seine Beiträge
            prov.value = lbList[lbIdx].provider; form.q.value = (t.classList.contains('art') ? '@' : '#') + t.dataset.t;
            closeLb(); tab('search'); provChanged(); search(false); return;
        }
        if (t && lbList[lbIdx].provider === 'pixiv') {   // Pixiv: Schlagwort = neue Suche, Künstlerin = ihre Werke (@Nummer)
            const cur = lbList[lbIdx];
            prov.value = 'pixiv'; form.q.value = t.classList.contains('art') ? (cur.acct ? '@' + cur.acct : '') : t.dataset.t;
            closeLb(); tab('search'); provChanged(); search(false); return;
        }
        if (t && isStrip(lbList[lbIdx].provider)) {   // GhostStrip: Hashtag = Suche (⇧ = ausschließen)
            const tag = (e.shiftKey ? '-' : '') + '#' + t.dataset.t;
            if (!current || current.provider !== 'strip') form.q.value = '';
            prov.value = 'strip';
            const parts = form.q.value.trim().split(/\s+/).filter(Boolean);
            if (!parts.includes(tag)) parts.push(tag);
            form.q.value = parts.join(' ');
            closeLb(); tab('search'); provChanged(); search(false); return;
        }
        if (t && lbList[lbIdx].provider === 'redgifs') {   // RedGIFs: Tag = neue Suche, Künstlerin = @Ersteller
            prov.value = 'redgifs'; form.q.value = t.classList.contains('art') ? '@' + t.dataset.t : t.dataset.t.replace(/_/g, ' ');
            closeLb(); tab('search'); provChanged(); search(false); return;
        }
        if (t) {
            const tag = (e.shiftKey ? '-' : '') + t.dataset.t;
            if (!current || current.provider !== lbList[lbIdx].provider) prov.value = lbList[lbIdx].provider;
            const parts = form.q.value.trim().split(/\s+/).filter(Boolean);
            if (!parts.includes(tag)) parts.push(tag);
            form.q.value = parts.join(' ');
            closeLb(); tab('search'); provChanged(); search(false);
            return;
        }
        const a = e.target.closest('[data-a]');
        if (!a) return;
        const p = lbList[lbIdx];
        if (a.dataset.a === 'fav') toggleFav(p).then(renderLb);
        const link = new URL(p.page, location.href).href;   // GhostStrip: Seite mit Tor (relativ gespeichert)
        if (a.dataset.a === 'copy') (navigator.clipboard ? navigator.clipboard.writeText(link) : Promise.reject()).then(() => toast('Link kopiert.')).catch(() => prompt('Link:', link));
        if (a.dataset.a === 'discord') discordBox(p);
        if (a.dataset.a === 'slide') toggleSlide();
        if (a.dataset.a === 'iwplay') iwPlay(p, a);
        if (a.dataset.a === 'rgplay') rgPlay(p, a);
        if (a.dataset.a === 'pxpages') pxPages(p, a);
    });
    // 9.6: Iwara-Video direkt abspielen – der Browser lädt von Iwara, die Seite holt nur die (kurzlebigen) Adressen
    function iwPlay(p, btn) {
        btn.disabled = true; btn.textContent = '…';
        api('iwara_play', { id: p.id }).then(r => {
            if (lbList[lbIdx] !== p) return;
            const opts = r.sources.map((s, i) => '<option value="' + i + '"' + (s.q === '540' ? ' selected' : '') + '>' + esc(s.q === 'Source' ? 'Original' : s.q === 'Vorschau' ? s.q : s.q + 'p') + '</option>').join('');
            const pick = Math.max(0, r.sources.findIndex(s => s.q === '540'));
            $('#lbMedia').innerHTML = '<video controls autoplay playsinline preload="metadata" referrerpolicy="no-referrer" src="' + esc(r.sources[pick].src) + '"></video>'
                + '<div class="ns-iwbar"><label>Qualität <select class="ns-iwq">' + opts + '</select></label><a class="btn btn-sm" href="' + esc(p.page) + '" target="_blank" rel="noopener noreferrer">▶ Auf Iwara ansehen</a></div>';
            const v = $('#lbMedia video');
            v.addEventListener('error', () => { $('#lbMedia').insertAdjacentHTML('beforeend', '<div class="ns-error">Iwara hat das Abspielen hier abgelehnt – „▶ Auf Iwara ansehen“ geht immer.</div>'); }, { once: true });
            $('#lbMedia .ns-iwq').addEventListener('change', e => { const t = v.currentTime; v.src = r.sources[+e.target.value].src; v.addEventListener('loadedmetadata', () => { v.currentTime = t; v.play().catch(() => {}); }, { once: true }); });
        }).catch(x => { btn.disabled = false; btn.textContent = '▶'; toast(x.message, true); });
    }
    document.addEventListener('keydown', e => {
        if (lb.hidden || document.querySelector('.gn-lock')) return;   // Sperre davor: Tasten gehören ihr
        if (e.key === 'Tab') {   // Fokus bleibt in der Großansicht
            const f = $$('button:not([disabled]), a[href], input, select, textarea, summary, video[controls], [tabindex]:not([tabindex="-1"])', lb).filter(x => x.getClientRects().length);
            const i = f.indexOf(document.activeElement), raus = !lb.contains(document.activeElement);
            if (f.length && (raus || (e.shiftKey ? i === 0 : i === f.length - 1))) { e.preventDefault(); f[e.shiftKey ? f.length - 1 : 0].focus(); }
        }
        if (e.key === 'Escape') closeLb();
        if ((e.key === 's' || e.key === 'S') && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) toggleSlide();
        if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { lbIdx = (lbIdx + (e.key === 'ArrowRight' ? 1 : -1) + lbList.length) % lbList.length; gIdx = 0; renderLb(); }
        const gl = lbList[lbIdx] ? (lbList[lbIdx].rgMedia || lbList[lbIdx].media || []) : [];
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && gl.length > 1) { e.preventDefault(); const n = gl.length; gIdx = (gIdx + (e.key === 'ArrowDown' ? 1 : -1) + n) % n; renderSocial(lbList[lbIdx]); }
        if ((e.key === 'f' || e.key === 'F') && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName) && lbList[lbIdx] && !isStrip(lbList[lbIdx].provider) && !isBox(lbList[lbIdx].provider) && !lbList[lbIdx].priv && !info(lbList[lbIdx].provider).nofav) toggleFav(lbList[lbIdx]).then(renderLb);
    });
    const slim = p => JSON.stringify({ provider: p.provider, id: p.id, url: p.url, sample: p.sample, preview: p.preview, ext: p.ext, video: p.video, w: p.w, h: p.h, rating: p.rating, score: p.score, tags: p.tags, artists: p.artists, sources: p.sources, page: p.page, title: p.title, duration: p.duration,
        media: p.media, rg: p.rg, acct: p.acct, pages: p.pages, dl: p.dl });
    function toggleFav(p) {
        return api('fav_toggle', { post: slim(p) }).then(r => {
            p.fav = r.fav;
            toast(r.msg);
            posts.filter(x => x.key === p.key).forEach(x => { x.fav = r.fav; });
            if (!$('[data-pane=search]').hidden) show();
        }).catch(x => toast(x.message, true));
    }

    // Discord
    let dcChannels = null;
    function discordBox(p) {
        const box = $('#dcBox');
        box.innerHTML = '<div class="ns-small">Lade Kanäle …</div>';
        (dcChannels ? Promise.resolve({ channels: dcChannels }) : api('discord_channels')).then(r => {
            dcChannels = r.channels;
            const ok = p.rating === 's' ? r.channels : r.channels.filter(c => c.nsfw);
            if (!ok.length) { box.innerHTML = '<div class="ns-error">Kein altersbeschränkter (NSFW-)Kanal auf dem Server. In Discord: Kanal bearbeiten → „Altersbeschränkter Kanal“ einschalten.</div>'; return; }
            const lastCh = store.get('dc-ch', '');
            box.innerHTML = '<form class="ns-dcform"><select name="channel">' + ok.map(c => '<option value="' + esc(c.id) + '"' + (c.id === lastCh ? ' selected' : '') + '>#' + esc(c.name) + (c.nsfw ? ' (18+)' : '') + '</option>').join('') + '</select>'
                + '<input type="text" name="note" maxlength="500" placeholder="Kommentar (optional)"><button class="btn btn-sm btn-gold">Posten</button></form>';
            $('form', box).addEventListener('submit', e => {
                e.preventDefault();
                store.set('dc-ch', e.target.channel.value);
                api('discord_post', { post: slim(p), channel: e.target.channel.value, note: e.target.note.value }).then(x => { toast(x.msg); box.innerHTML = ''; }).catch(x => toast(x.message, true));
            });
        }).catch(x => { box.innerHTML = '<div class="ns-error">' + gnUi('warnung') + ' ' + esc(x.message) + '</div>'; });
    }

    // =============== Favoriten ===============
    let favs = [];
    function loadFavs() {
        const box = $('#favBox');
        box.innerHTML = '<div class="ns-empty">Lade …</div>';
        api('favs').then(r => { favs = r.posts; renderFavs(); }).catch(x => { box.innerHTML = '<div class="ns-error">' + gnUi('warnung') + ' ' + esc(x.message) + '</div>'; });
    }
    function renderFavs() {
        const f = $('#favFilter').value.trim().toLowerCase().split(/\s+/).filter(Boolean), pv = $('#favProv').value;
        const list = favs.filter(p => (!pv || p.provider === pv) && f.every(t => t[0] === '-' ? !p.tags.includes(t.slice(1)) : p.tags.some(x => x.includes(t))));
        $('#favCount').textContent = list.length + ' von ' + favs.length;
        if (!list.length) { $('#favBox').innerHTML = '<div class="ns-empty">' + (favs.length ? 'Keine Treffer.' : 'Noch keine Favoriten – in der Lightbox auf ☆ klicken oder F drücken.') + '</div>'; $('#favBox')._list = []; return; }
        renderGrid($('#favBox'), list);
    }
    $('#favFilter').addEventListener('input', renderFavs);
    lb.addEventListener('contextmenu', e => {
        if (!e.target.closest('[data-a=slide]')) return;
        e.preventDefault();
        const v = prompt('Sekunden pro Bild:', slideSec());
        if (v && +v >= 2) { try { localStorage.setItem('ns-slide', String(Math.min(120, +v))); } catch (x) {} if (slide) armSlide(); }
    });
    // Favoriten exportieren (Links als Text oder alles als JSON)
    $('#favExport').addEventListener('click', () => {
        if (!favs.length) return toast('Keine Favoriten.', true);
        const asJson = confirm('OK = vollständige Liste als JSON (zum Sichern)\nAbbrechen = nur die Links als Textdatei');
        const data = asJson ? JSON.stringify(favs.map(p => ({ provider: p.provider, id: p.id, page: p.page, url: p.url, rating: p.rating, artists: p.artists, tags: p.tags })), null, 1)
                            : favs.map(p => p.page + '  ' + (p.artists.length ? '(' + p.artists.join(', ') + ')' : '')).join('\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([data], { type: asJson ? 'application/json' : 'text/plain' }));
        a.download = 'nsfw-favoriten.' + (asJson ? 'json' : 'txt');
        a.click();
    });
    $('#favSlide').addEventListener('click', e => { const l = $('#favBox')._list || []; if (!l.length) return; openLb(l, 0, e.currentTarget); armSlide(); });
    // Diashow aus der rechten Leiste: durch die Treffer (bzw. die offenen Favoriten)
    $('#sideSlide').addEventListener('click', e => {
        const l = ($('[data-pane=favs]').hidden ? $('#results') : $('#favBox'))._list || [];
        if (!l.length) return toast('Erst suchen – dann läuft die Diashow durch die Treffer.', true);
        openLb(l, 0, e.currentTarget); armSlide();
    });
    $('#favProv').addEventListener('change', renderFavs);

    // =============== Gespeicherte Suchen ===============
    function renderSaved(items) {
        $('#savedBox').innerHTML = items.length ? items.map(s => { return '<div class="ns-saved">' + sf.beschreiben(s)
            + '<span>' + sf.sternSuche(alsFavorit(s)) + '<button type="button" class="btn btn-sm btn-gold" data-run="' + esc(s.id) + '">Öffnen</button><button type="button" class="btn btn-sm btn-danger" data-sdel="' + esc(s.id) + '" aria-label="Suche löschen" title="Suche löschen">' + gnUi('loeschen') + '</button></span></div>'; }).join('')
            : '<div class="ns-empty">Noch nichts gespeichert – in der Suche auf klicken.</div>';
        $('#savedBox')._items = items;
    }
    function loadSaved() { api('saved').then(r => renderSaved(r.items)).catch(x => toast(x.message, true)); }
    $('#saveSearch').addEventListener('click', () => {
        if (isStrip(prov.value)) return toast('GhostStrip-Suchen lassen sich nicht speichern.', true);
        const name = prompt('Name für diese Suche:', form.q.value.trim() || NS.providers[prov.value].name);
        if (name === null) return;
        api('saved_add', { name, provider: prov.value, q: form.q.value, rating: form.rating.value, order: form.order.value }).then(r => { toast(r.msg); renderSaved(r.items); loaded.saved = true; }).catch(x => toast(x.message, true));
    });
    $('#savedBox').addEventListener('click', e => {
        const run = e.target.closest('[data-run]'), del = e.target.closest('[data-sdel]');
        if (run) { const s = $('#savedBox')._items.find(x => x.id === run.dataset.run); prov.value = s.provider; form.q.value = s.q; wishRating(s.rating); form.order.value = s.order; provChanged(); tab('search'); search(false); }
        if (del && confirm('Gespeicherte Suche löschen?')) api('saved_delete', { id: del.dataset.sdel }).then(r => renderSaved(r.items)).catch(x => toast(x.message, true));
    });

    // =============== Bilder-Test ===============
    const probe = url => new Promise(res => {
        const i = new Image(), t0 = Date.now();
        const done = ok => { clearTimeout(tm); res(ok ? 'ok (' + (Date.now() - t0) + ' ms)' : '✗ blockiert oder Fehler'); };
        const tm = setTimeout(() => { i.src = ''; res('✗ keine Antwort (Zeitüberschreitung)'); }, 10000);
        i.referrerPolicy = 'no-referrer';
        i.onload = () => done(i.naturalWidth > 0);
        i.onerror = () => done(false);
        i.src = url + (url.includes('?') ? '&' : '?') + '_t=' + Date.now();
    });
    $('#diagBtn').addEventListener('click', async () => {
        const box = $('#diagBox'), defSel = $('#settingsForm select[name=default]'), prov = defSel ? defSel.value : NS.default;   // ohne Verwaltungsrecht kein Auswahlfeld
        box.innerHTML = '<div class="ns-small">Teste …</div>';
        try {
            const r = await api('diag', { provider: prov });
            let h = '<div>Suche über die API: <b>' + esc(r.api) + '</b></div>';
            if (r.url) {
                h += '<div>Bild über deinen Server: <b>' + esc(r.server) + '</b></div>';
                box.innerHTML = h + '<div class="ns-small">Prüfe den Browser …</div>';
                const direct = await probe(r.url), viaServer = await probe(r.proxy);
                h += '<div>Bild direkt im Browser (' + esc(r.host) + '): <b>' + esc(direct) + '</b></div><div>Bild im Browser über den Server: <b>' + esc(viaServer) + '</b></div>';
                const dOk = direct.startsWith('ok'), sOk = viaServer.startsWith('ok');
                h += '<p class="ns-diaghint">' + (dOk ? 'Alles in Ordnung – die Bilder sollten laden. Falls nicht: Seite neu laden (Strg+F5).'
                    : sOk ? 'Dein Browser oder Netz blockiert <b>' + esc(r.host) + '</b> – typisch für Werbeblocker (z. B. uBlock mit Filterlisten), Jugendschutz- oder DNS-Filter im Router bzw. beim Anbieter. Über deinen Server klappt es: die Galerie weicht automatisch aus. Für schnelleres Laden „Bilder über deinen Server laden“ einschalten.'
                    : r.server.startsWith('ok') ? 'Der Server bekommt das Bild, liefert es aber nicht an den Browser aus – evtl. eine Sicherheitsregel des Hosters. Bitte Fehlermeldung aus der Browser-Konsole (F12) schicken.'
                    : 'Weder Browser noch Server erreichen die Bilder. Meldung vom Server: ' + esc(r.server)) + '</p>';
                if (!dOk && sOk && !auto.on) { auto.on = true; store.set('autoproxy', true); }
            } else h += '<p class="ns-diaghint">Keine Treffer zum Testen.</p>';
            box.innerHTML = h;
        } catch (x) { box.innerHTML = '<div class="ns-error">' + gnUi('warnung') + ' ' + esc(x.message) + '</div>'; }
    });

    // =============== Einstellungen ===============
    $('#settingsForm').addEventListener('submit', e => {
        e.preventDefault();
        const data = {};
        new FormData(e.target).forEach((v, k) => { data[k] = v; });
        api('settings_save', data).then(r => { toast(r.msg); setTimeout(() => location.reload(), 700); }).catch(x => toast(x.message, true));
    });

    // =============== 9.7: Reddit-Einstellungen (nur Besitzerin) ===============
    if (RD && $('#redditCard')) {
        let rdSubs = RD.subs.map(s => Object.assign({}, s));
        const okName = n => /^[A-Za-z0-9_]{2,21}$/.test(n);
        const rdRender = () => {
            $('#rdList').innerHTML = rdSubs.length ? rdSubs.map((s, i) => '<div class="ns-rdrow"><b>r/' + esc(s.name) + '</b>'
                + '<label>Sortierung <select data-rdsort="' + i + '">' + Object.entries(RD.sorts).map(([k, l]) => '<option value="' + esc(k) + '"' + (s.sort === k ? ' selected' : '') + '>' + esc(l) + '</option>').join('') + '</select></label>'
                + '<label class="ns-check"><input type="checkbox" data-rdnsfw="' + i + '"' + (s.nsfw_only ? ' checked' : '') + '> nur NSFW-Posts</label>'
                + '<button type="button" class="btn btn-sm btn-danger" data-rddel="' + i + '" aria-label="r/' + esc(s.name) + ' entfernen" title="Entfernen">' + gnUi('loeschen') + '</button></div>').join('')
                : '<div class="ns-empty">Noch keine Subreddits.</div>';
        };
        const rdAdd = () => {
            const n = $('#rdName').value.trim().replace(/^\/?r\//i, '');
            if (!okName(n)) return toast('Ungültiger Subreddit-Name (2–21 Zeichen: Buchstaben, Ziffern, _).', true);
            if (rdSubs.some(s => s.name.toLowerCase() === n.toLowerCase())) return toast('r/' + n + ' steht schon in der Liste.', true);
            if (rdSubs.length >= 25) return toast('Höchstens 25 Subreddits.', true);
            rdSubs.push({ name: n, sort: 'new', nsfw_only: false });
            $('#rdName').value = '';
            rdRender();
        };
        $('#rdAdd').addEventListener('click', rdAdd);
        $('#rdName').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); rdAdd(); } });
        $('#rdList').addEventListener('change', e => {
            const t = e.target;
            if (t.dataset.rdsort !== undefined) rdSubs[+t.dataset.rdsort].sort = t.value;
            if (t.dataset.rdnsfw !== undefined) rdSubs[+t.dataset.rdnsfw].nsfw_only = t.checked;
        });
        $('#rdList').addEventListener('click', e => { const b = e.target.closest('[data-rddel]'); if (b) { rdSubs.splice(+b.dataset.rddel, 1); rdRender(); } });
        $('#rdSave').addEventListener('click', () => {
            api('reddit_save', { subs: JSON.stringify(rdSubs), block: $('#rdBlock').value }).then(r => {
                RD.subs = r.reddit.subs; RD.block = r.reddit.block; rdSubs = RD.subs.map(s => Object.assign({}, s));
                rdRender(); provChanged(); toast(r.msg);
            }).catch(x => toast(x.message, true));
        });
        rdRender();
    }

    // =============== 9.8: X-Konten und Hashtags (je Konto) ===============
    if (XS && $('#xCard')) {
        let xAcc = XS.accounts.map(a => Object.assign({}, a)), xTags = (XS.tags || []).slice();
        const xTagsRender = () => {
            $('#xTags').innerHTML = xTags.length ? xTags.map((t, i) => '<div class="ns-rdrow"><b>#' + esc(t) + '</b>'
                + '<button type="button" class="btn btn-sm btn-danger" data-xtdel="' + i + '" aria-label="#' + esc(t) + ' entfernen" title="Entfernen">' + gnUi('loeschen') + '</button></div>').join('')
                : '<div class="ns-empty">Noch keine Hashtags.</div>';
        };
        const xTagAdd = () => {
            const t = $('#xTag').value.trim().replace(/^#/, '').toLowerCase();
            if (!/^[\p{L}\p{N}_]{1,60}$/u.test(t)) return toast('Ungültiger Hashtag (1–60 Zeichen: Buchstaben, Ziffern, _).', true);
            if (xTags.includes(t)) return toast('#' + t + ' steht schon in der Liste.', true);
            if (xTags.length >= 10) return toast('Höchstens 10 Hashtags.', true);
            xTags.push(t);
            $('#xTag').value = '';
            xTagsRender();
        };
        $('#xTagAdd').addEventListener('click', xTagAdd);
        $('#xTag').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); xTagAdd(); } });
        $('#xTags').addEventListener('click', e => { const b = e.target.closest('[data-xtdel]'); if (b) { xTags.splice(+b.dataset.xtdel, 1); xTagsRender(); } });
        xTagsRender();
        const xRender = () => {
            $('#xList').innerHTML = xAcc.length ? xAcc.map((a, i) => '<div class="ns-rdrow"><b>@' + esc(a.name) + '</b>'
                + '<label class="ns-check"><input type="checkbox" data-xmedia="' + i + '"' + (a.media_only ? ' checked' : '') + '> nur Beiträge mit Bild/Video</label>'
                + '<button type="button" class="btn btn-sm btn-danger" data-xdel="' + i + '" aria-label="@' + esc(a.name) + ' entfernen" title="Entfernen">' + gnUi('loeschen') + '</button></div>').join('')
                : '<div class="ns-empty">Noch keine X-Konten.</div>';
        };
        const xAdd = () => {
            const n = $('#xName').value.trim().replace(/^https:\/\/(www\.)?(x|twitter)\.com\//i, '').replace(/^@/, '').replace(/\/.*$/, '');
            if (!/^[A-Za-z0-9_]{1,15}$/.test(n)) return toast('Ungültiger X-Name (1–15 Zeichen: Buchstaben, Ziffern, _).', true);
            if (xAcc.some(a => a.name.toLowerCase() === n.toLowerCase())) return toast('@' + n + ' steht schon in der Liste.', true);
            if (xAcc.length >= 25) return toast('Höchstens 25 X-Konten.', true);
            xAcc.push({ name: n, media_only: true });
            $('#xName').value = '';
            xRender();
        };
        $('#xAdd').addEventListener('click', xAdd);
        $('#xName').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); xAdd(); } });
        $('#xList').addEventListener('change', e => { if (e.target.dataset.xmedia !== undefined) xAcc[+e.target.dataset.xmedia].media_only = e.target.checked; });
        $('#xList').addEventListener('click', e => { const b = e.target.closest('[data-xdel]'); if (b) { xAcc.splice(+b.dataset.xdel, 1); xRender(); } });
        $('#xSave').addEventListener('click', () => {
            const xd = { accounts: JSON.stringify(xAcc), block: $('#xBlock').value, tags: xTags.join(' '), lang: $('#xLang').value };
            if ($('#xFirst')) xd.first = $('#xFirst').value;   // Nitter-Reihenfolge – nur die Besitzerin sieht das Feld
            api('x_save', xd).then(r => {
                XS.accounts = r.x.accounts; XS.block = r.x.block; XS.tags = r.x.tags; XS.lang = r.x.lang;
                xAcc = XS.accounts.map(a => Object.assign({}, a)); xTags = XS.tags.slice();
                xRender(); xTagsRender(); provChanged(); toast(r.msg);
            }).catch(x => toast(x.message, true));
        });
        xRender();
    }

    // =============== Eigene Liste einer Quelle speichern (Karte nur, wenn der Server sie liefert) ===============
    $$('[data-listsave]').forEach(b => b.addEventListener('click', () => {
        const box = b.closest('.panel'), id = b.dataset.src, list = $('[data-list]', box), block = $('[data-block]', box);
        api(b.dataset.listsave, { list: list.value, block: block.value }).then(r => {
            NS.providers[id].chips = r.chips; list.value = r.list; block.value = r.block;
            if (prov.value === id) provChanged();
            toast(r.msg);
        }).catch(x => toast(x.message, true));
    }));

    // =============== 🏠 Start (Landingpage) ===============
    const LANG = (() => {   // wie die Sprachwahl der Seite (assets/js/site-i18n.js): gnLang, sonst Browsersprache; nur Englisch, sonst Deutsch
        let l = ''; try { l = localStorage.getItem('gnLang') || ''; } catch (e) {}
        if (!['de', 'en', 'fr', 'ja'].includes(l)) l = [].concat(navigator.languages || [], navigator.language || []).map(x => String(x).slice(0, 2).toLowerCase()).find(x => ['de', 'en', 'fr', 'ja'].includes(x)) || 'de';
        return l === 'en' ? 'en' : 'de';
    })();
    const applyLang = () => $$('.nl-l').forEach(el => { el.hidden = el.getAttribute('lang') !== LANG; });
    applyLang();
    const ST = NS.start || {};
    function openSource(id, q, run) {
        if (!NS.providers[id]) return;
        prov.value = id; if (q !== undefined) form.q.value = q;
        if (id === 'x' || id === 'reddit' || id === 'pixiv' || NS.providers[id].cats || NS.providers[id].chips) { if (q === undefined) form.q.value = ''; }
        provChanged(); loaded.search = true; tab('search');
        if (run) search(false); else form.q.focus();
    }
    document.addEventListener('click', e => {
        const sq = e.target.closest('[data-quelle]'); if (sq) return openSource(sq.dataset.quelle, '', true);
        const go = e.target.closest('[data-tabgo]');
        if (go) { tab(go.dataset.tabgo); if (go.dataset.focus === 'blacklist') { const ta = $('#settingsForm textarea[name=blacklist]'); if (ta) ta.focus(); } return; }
        const o = e.target.closest('[data-open]'); if (o) return openSource(o.dataset.open);
        const qk = e.target.closest('[data-quick]'); if (qk) return openSource(qk.dataset.quick, qk.dataset.q, true);
        const rs = e.target.closest('[data-runsaved]');
        if (rs) { const s = (ST.saved || []).find(x => x.id === rs.dataset.runsaved); if (s && NS.providers[s.provider]) { wishRating(s.rating); form.order.value = s.order; openSource(s.provider, s.q, true); } }
    });
    // Texte bearbeiten (nur Besitzerin; prüft und speichert der Server)
    const ed = $('#nlEditor');
    if (ed && ST.owner) {
        const msg = (t, bad) => { const m = $('#nlEdMsg'); m.textContent = t; m.classList.toggle('bad', !!bad); };
        const ph = (l, k) => (ST.texts && ST.texts[l] && ST.texts[l][k] ? ST.texts[l][k].ph : '');
        function setText(l, k, v) {
            const el = $('.nl-v[data-k="' + k + '"][data-l="' + l + '"]');
            if (!el) return;
            const t = v === '' ? ph(l, k) : v, kind = el.dataset.kind;
            el.classList.toggle('nl-ph', v === '');
            if (kind === 'list') el.innerHTML = '<ul class="nl-list">' + t.split('\n').map(x => '<li>' + esc(x) + '</li>').join('') + '</ul>';
            else if (kind === 'block') el.innerHTML = esc(t).replace(/\n/g, '<br>');
            else el.textContent = t;
        }
        const applyTexts = (tx, preview) => { Object.entries(tx || {}).forEach(([l, o]) => Object.entries(o || {}).forEach(([k, v]) => setText(l, k, typeof v === 'string' ? v : (v.set ? v.text : '')))); $('#nlGrid').classList.toggle('nl-previewing', !!preview); };
        const fieldsJson = () => { const o = { de: {}, en: {} }; $$('[data-ek]', ed).forEach(i => { o[i.dataset.el][i.dataset.ek] = i.value; }); return JSON.stringify(o); };
        function check(json) {
            return api('start_texts_check', { json }).then(r => {
                if (r.errors && r.errors.length) { msg('' + r.errors.slice(0, 6).join(' · '), true); return false; }
                applyTexts(r.preview, true); msg('Vorschau oben – noch nicht gespeichert.'); return true;
            }).catch(x => { msg('' + x.message, true); return false; });
        }
        function save(json) {
            api('start_texts_save', { json }).then(r => {
                ST.texts = r.texts; applyTexts(r.texts, false);
                Object.entries(r.texts).forEach(([l, o]) => Object.entries(o).forEach(([k, v]) => { const i = $('[data-ek="' + k + '"][data-el="' + l + '"]', ed); if (i) i.value = v.set ? v.text : ''; }));
                msg('' + r.msg); toast(r.msg);
            }).catch(x => msg('' + x.message, true));
        }
        $('#nlEditBtn').addEventListener('click', e => { ed.hidden = !ed.hidden; e.currentTarget.setAttribute('aria-expanded', String(!ed.hidden)); if (!ed.hidden) $('#nlJson').focus(); });
        $('#nlPreview').addEventListener('click', () => check($('#nlJson').value));
        $('#nlSaveJson').addEventListener('click', () => save($('#nlJson').value));
        $('#nlPreviewF').addEventListener('click', () => check(fieldsJson()));
        $('#nlSaveF').addEventListener('click', () => save(fieldsJson()));
    }
    tab(store.get(TABKEY, 'start'));
})();
