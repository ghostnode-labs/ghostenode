/* Con-Rechner: Reiter, Filter & Summen der Ausgaben, Rechner, Schnellstart, Packliste ohne Neuladen, Kursvorschlag */
(function () {
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    const T = s => (window.gnT ? window.gnT(s) : s);
    const num = v => { let s = String(v || '').replace(/[^\d,.\-]/g, ''); if (s.lastIndexOf(',') > s.lastIndexOf('.')) s = s.replace(/\./g, '').replace(',', '.'); else s = s.replace(/,/g, ''); return parseFloat(s) || 0; };
    const dec = v => (Math.round(v * 100) / 100).toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const eur = v => dec(v) + ' €';
    const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // ---------- Reiter (merkt sich die Auswahl in der Adresse; Pfeiltasten) ----------
    const bar = $('#cnTabs');
    if (bar) {
    const tabs = $$('[data-tab]', bar).map(b => b.dataset.tab);
    function show(name) {
        if (!tabs.includes(name)) name = 'overview';
        $$('[data-tab]', bar).forEach(b => {
            const on = b.dataset.tab === name;
            b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
            if (on && bar.scrollWidth > bar.clientWidth) bar.scrollLeft = b.offsetLeft - bar.offsetLeft - (bar.clientWidth - b.offsetWidth) / 2;
        });
        $$('.cn-pane').forEach(p => { p.hidden = p.dataset.pane !== name; });
        const q = new URLSearchParams(location.search);
        ['msg', 'error', 'undo', 'uid'].forEach(k => q.delete(k));
        history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '') + '#' + name);
        try { localStorage.setItem('con-tab', name); } catch (e) { /* ohne Speicher */ }
    }
    bar.addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) show(b.dataset.tab); });
    bar.addEventListener('keydown', e => {
        const i = tabs.indexOf((document.activeElement || {}).dataset?.tab);
        if (i < 0) return;
        const j = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : null;
        if (j === null) return;
        e.preventDefault();
        const n = tabs[(j + tabs.length) % tabs.length];
        show(n); $('#tab-' + n).focus();
    });
    document.addEventListener('click', e => { const a = e.target.closest('[data-tabjump]'); if (a) { e.preventDefault(); show(a.dataset.tabjump); bar.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' }); } });
    let start = location.hash.slice(1);
    if (!start) { try { start = localStorage.getItem('con-tab') || ''; } catch (e) { /* ohne Speicher */ } }
    show(start || 'overview');
    window.addEventListener('hashchange', () => show(location.hash.slice(1)));
    }

    // ---------- Allgemeines ----------
    // Rückfragen (confirm/prompt) sind Browser-Dialoge: vorab übersetzen
    window.addEventListener('submit', e => { const f = e.target; if (f.dataset.confirm) f.dataset.confirm = T(f.dataset.confirm); if (f.dataset.prompt) f.dataset.prompt = T(f.dataset.prompt); }, true);
    document.addEventListener('click', e => {
        if (e.target.closest('[data-print]')) { window.print(); return; }
        const c = e.target.closest('[data-copy]');
        if (c) {
            const area = $(c.dataset.copy);
            const done = () => { const s = document.createElement('span'); s.setAttribute('role', 'status'); s.textContent = ' ' + T('Kopiert.'); c.after(s); setTimeout(() => s.remove(), 2500); };
            if (navigator.clipboard) navigator.clipboard.writeText(area.value).then(done, () => { area.select(); document.execCommand('copy'); done(); });
            else { area.select(); document.execCommand('copy'); done(); }
        }
        const then = e.target.closest('[data-then]');
        if (then) {   // Schnellerfassung → alle Details, mit den schon eingegebenen Werten
            const from = then.closest('form');
            const fill = { id: '', status: 'paid', date: $('.cn-wrap').dataset.today || '', amount: from.elements.amount.value, title: from.elements.title.value, category: from.elements.category.value, currency: from.elements.currency.value, payer: from.elements.payer.value };
            then.closest('.pm').hidden = true;
            then.dataset.fill = JSON.stringify(fill);
            window.PageUI.open(then.dataset.then, then);
            splitModes($('#' + then.dataset.then));
        }
        if (e.target.closest('[data-open]')) setTimeout(() => $$('.pm:not([hidden])').forEach(splitModes), 0);
    });

    // ---------- Aufteilung: passende Felder zeigen ----------
    function splitModes(root) {
        $$('[data-splitmode]', root || document).forEach(sel => {
            const box = sel.closest('.cn-splitbox'), eq = sel.value === 'equal';
            $$('.cn-sv', box).forEach(i => { i.hidden = eq; });
            $$('input[type=checkbox]', box).forEach(i => { i.hidden = !eq; });
        });
    }
    document.addEventListener('change', e => { if (e.target.matches('[data-splitmode]')) splitModes(e.target.closest('form')); });
    // andere Währung im Con-Dialog: nie den Kurs der vorigen Währung stehen lassen
    document.addEventListener('change', e => {
        const s = e.target.closest('select[data-rates]');
        if (!s) return;
        const known = s.form.elements.id.value ? JSON.parse(s.dataset.rates) : {};
        s.form.elements.fx_rate.value = (known[s.value] || '').replace('.', ',');
    });
    splitModes();

    // ---------- Bearbeiten in der Liste: Formular erst beim Öffnen aus der einen Vorlage bauen ----------
    function buildEdit(box) {
        const tpl = $('#expEditTpl');
        if (!tpl || $('.cn-editform', box)) return;
        const v = JSON.parse(box.dataset.values), f = tpl.content.firstElementChild.cloneNode(true);
        const el = n => f.elements[n];
        el('id').value = box.dataset.id;
        ['title', 'amount', 'currency', 'category', 'status', 'date', 'due', 'method', 'payer', 'rate', 'per', 'qty', 'unit', 'cancel_until', 'returned', 'docs'].forEach(k => { if (el(k)) el(k).value = v[k]; });
        if (v.rate_ph) el('rate').placeholder = v.rate_ph;
        el('deposit').checked = v.deposit;
        if (v.per || v.cancel_until || v.deposit) $('.cn-more', f).open = true;
        if (el('split_mode')) {
            el('split_mode').value = v.split_mode;
            $$('input[name="split[]"]', f).forEach(i => { i.checked = v.split.includes(i.value); });
            $$('.cn-sv', f).forEach(i => { i.value = v.split_val[i.name.slice(10, -1)] || ''; });
        }
        const hint = $('.cn-noscript', box); if (hint) hint.hidden = true;
        box.append(f);
        splitModes(f);
    }
    document.addEventListener('toggle', e => { if (e.target.classList && e.target.classList.contains('cn-edit') && e.target.open) buildEdit(e.target); }, true);
    $$('.cn-edit[open]').forEach(buildEdit);

    // ---------- Ausgaben: Filter, Sortierung, Summe ----------
    const list = $('#expList');
    function refreshExp() {
        const cat = $('#expCat').value, st = $('#expStatus').value, q = $('[data-filter="#expList > .cn-exp"]').value.trim().toLowerCase();
        const items = $$('.cn-exp', list);
        let sum = 0, n = 0;
        items.forEach(it => {
            const ok = (!cat || it.dataset.cat === cat) && (!st || it.dataset.status === st) && (!q || it.dataset.search.includes(q));
            it.hidden = !ok;
            if (ok) { sum += +it.dataset.amount; n++; }
        });
        const k = $('#expSort').value;
        items.sort((a, b) => k === 'amount' ? b.dataset.amount - a.dataset.amount : k === 'cat' ? a.dataset.cat.localeCompare(b.dataset.cat) : k === 'due' ? a.dataset.due.localeCompare(b.dataset.due) : b.dataset.date.localeCompare(a.dataset.date))
             .forEach(x => list.append(x));
        $('#expSum').innerHTML = items.length && !$('#expMore') ? '<span>' + n + ' / ' + items.length + '</span> <b><span>Summe:</span> ' + eur(sum / 100) + '</b>' : '';
        const empty = $('[data-empty-for="#expList > .cn-exp"]');
        if (empty && items.length) empty.hidden = n > 0;
    }
    if (list) {
        let loading = false;
        const all = () => {   // nur ein Teil angezeigt: erst alles holen, damit Suche und Summe stimmen
            const more = $('#expMore');
            if (!more || loading) return;
            loading = true;
            fetch(more.dataset.all, { credentials: 'same-origin' }).then(r => r.text()).then(html => {
                const neu = new DOMParser().parseFromString(html, 'text/html').getElementById('expList');
                if (!neu) return;
                list.replaceChildren(...neu.children);
                more.remove();
                refreshExp();
            }).catch(() => { loading = false; });
        };
        ['#expCat', '#expStatus', '#expSort'].forEach(s => $(s).addEventListener('change', () => { refreshExp(); all(); }));
        $('[data-filter="#expList > .cn-exp"]').addEventListener('input', () => { setTimeout(refreshExp, 0); all(); });
        refreshExp();
    }

    // ---------- Start-Ansicht: Pläne suchen und filtern ----------
    const ps = $('#planSearch');
    if (ps) {
        const run = () => {
            const q = ps.value.trim().toLowerCase(), art = $('#planArt').value, old = $('#planOld').checked;
            let n = 0;
            $$('.cn-plan').forEach(c => { const ok = (!q || c.dataset.search.includes(q)) && (!art || c.dataset.art === art) && (old || c.dataset.old !== '1'); c.hidden = !ok; if (ok) n++; });
            $('#planNone').hidden = n > 0;
        };
        ['input', 'change'].forEach(ev => { ps.addEventListener(ev, run); $('#planArt').addEventListener(ev, run); $('#planOld').addEventListener(ev, run); });
        run();
    }

    // ---------- Zeitplan: nur Favoriten ----------
    const of = $('#onlyFav');
    if (of) of.addEventListener('change', () => {
        $$('.cn-sitem').forEach(i => { i.hidden = of.checked && i.dataset.fav !== '1'; });
        $$('.cn-sday').forEach(d => { d.hidden = !$$('.cn-sitem', d).some(i => !i.hidden); });
    });

    // ---------- Packliste ohne Neuladen ----------
    const packCount = () => {
        const rows = $$('.cn-packrow');
        const on = i => rows.filter(r => $$('.cn-check', r)[i].classList.contains('on')).length;
        const a = $('#packCount'), b = $('#packCountBack');
        if (a) a.textContent = on(0) + ' / ' + rows.length;
        if (b) b.textContent = on(1) + ' / ' + rows.length;
    };
    $$('.cn-packtoggle').forEach(f => f.addEventListener('submit', e => {
        e.preventDefault();
        const btn = f.querySelector('button'), on = !btn.classList.contains('on');
        const set = v => { btn.classList.toggle('on', v); btn.setAttribute('aria-pressed', v ? 'true' : 'false'); if (f.elements.dir.value === 'go') f.closest('.cn-packrow').classList.toggle('done', v); packCount(); };
        set(on);
        const body = new URLSearchParams(new FormData(f)); body.append('ajax', '1'); body.append('on', on ? '1' : '0');
        fetch(location.pathname + location.search, { method: 'POST', credentials: 'same-origin', body }).then(r => { if (!r.ok) throw 0; }).catch(() => location.reload());
    }));

    // ---------- Schnellstart: sofort rechnen (der Server rechnet, gespeichert wird nichts) ----------
    const est = $('#estForm');
    if (est) {
        let timer = 0, run = 0;
        const calc = () => {
            const me = ++run;
            const body = new URLSearchParams(new FormData(est));
            fetch(est.getAttribute('action'), { method: 'POST', credentials: 'same-origin', body }).then(r => r.text()).then(html => {
                const neu = new DOMParser().parseFromString(html, 'text/html').getElementById('estResult');
                if (neu && me === run) $('#estResult').innerHTML = neu.innerHTML;
            }).catch(() => { /* der Knopf „Ausrechnen“ geht weiterhin */ });
        };
        est.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(calc, 400); });
    }

    // ---------- Kursvorschlag (EZB) – füllt nur die Felder, gespeichert wird erst mit „Kurse speichern“ ----------
    const fxb = $('[data-fxsuggest]');
    if (fxb) fxb.addEventListener('click', () => {
        const info = $('[data-fxinfo]');
        const form = fxb.closest('form');
        const body = new URLSearchParams({ action: 'fx_suggest', _csrf: (form.elements._csrf || {}).value || '' });
        fetch('planer.php', { method: 'POST', credentials: 'same-origin', body }).then(r => r.json()).then(j => {
            if (j.error) { info.textContent = T(j.error); return; }
            let n = 0;
            $$('[data-fx]', form).forEach(i => { if (j.rates[i.dataset.fx]) { i.value = j.rates[i.dataset.fx].replace('.', ','); n++; } });
            info.textContent = n ? T('Vorschlag der EZB eingetragen – zum Übernehmen noch speichern.') + (j.date ? ' (' + j.date.split('-').reverse().join('.') + ')' : '') : T('Für diese Währungen gibt es keinen Vorschlag.');
        }).catch(() => { info.textContent = T('Der Kursdienst ist gerade nicht erreichbar.'); });
    });

    // ---------- Rechner ----------
    const today = $('.cn-wrap').dataset.today;
    const take = (box, fill) => { const b = $('.cn-take', box); if (b) b.dataset.fill = JSON.stringify(Object.assign({ id: '', status: 'planned', currency: 'EUR', date: today }, fill)); };
    const line = (l, v, strong) => '<div class="' + (strong ? 'big' : '') + '"><span>' + l + '</span><b>' + v + '</b></div>';
    const CALC = {
        room(box, v) {
            const total = num(v.total), nights = Math.max(1, +v.nights || 1), p = Math.max(1, +v.persons || 1), tax = num(v.tax) * nights;
            const pp = total / p + tax;
            take(box, { title: T('Hotel'), amount: dec(total + tax * p), category: 'hotel' });
            return line(T('Pro Person'), eur(pp), true) + line(T('Pro Person & Nacht'), eur(pp / nights)) + line(T('Zimmer pro Nacht'), eur(total / nights)) + (tax ? line(T('Kurtaxe gesamt'), eur(tax * p)) : '');
        },
        car(box, v) {
            const dist = (+v.km || 0) * (+v.trip || 1), energy = dist / 100 * num(v.cons), total = energy * num(v.price) + num(v.extra), p = Math.max(1, +v.persons || 1);
            take(box, { title: T('Anreise Auto'), amount: dec(total), category: 'travel' });
            return line(T('Pro Person'), eur(total / p), true) + line(T('Gesamt'), eur(total)) + line(T(v.ev ? 'Strom' : 'Sprit'), (Math.round(energy * 10) / 10).toLocaleString('de-DE') + (v.ev ? ' kWh' : ' l'))
                + line(T('Kosten pro km'), eur(dist ? total / dist : 0));
        },
        train(box, v) {
            const per = num(v.price) * (1 - Math.min(100, +v.discount || 0) / 100) + num(v.extra), trips = Math.max(1, +v.trips || 1), p = Math.max(1, +v.persons || 1);
            const total = per * trips * p;
            take(box, { title: T('Bahn/Flug'), amount: dec(total), category: 'travel' });
            return line(T('Gesamt'), eur(total), true) + line(T('Pro Person'), eur(total / p)) + line(T('Pro Fahrt & Person'), eur(per));
        },
        daily(box, v) {
            const avail = num(v.avail), days = Math.max(1, +v.days || 1), food = num(v.food), res = Math.min(90, +v.reserve || 0) / 100;
            const perDay = avail * (1 - res) / days, fun = perDay - food;
            return line(T('Pro Tag'), eur(perDay), true) + line(T('davon Essen'), eur(food)) + line(T('frei für Spaß / Dealers Den'), '<span class="' + (fun < 0 ? 'neg' : 'pos') + '">' + eur(fun) + '</span>') + line(T('Reserve'), eur(avail * res));
        },
        save(box, v) {
            const need = Math.max(0, num(v.need) - num(v.have));
            const days = v.until ? Math.round((Date.parse(v.until + 'T00:00:00Z') - Date.parse(today + 'T00:00:00Z')) / 86400000) : 0;
            if (days <= 0) return line(T('Noch aufzubringen'), eur(need), true) + '<p class="muted small">' + esc(T('Das Datum liegt in der Vergangenheit.')) + '</p>';
            return line(T('Pro Monat'), eur(need / Math.max(1, days / 30.44)), true) + line(T('Pro Woche'), eur(need / Math.max(1, days / 7))) + line(T('Pro Tag'), eur(need / days)) + line(T('Verbleibende Tage'), days);
        },
        fx(box, v) {
            const a = num(v.amount), rate = num(v.rate), fee = (+v.fee || 0) / 100;
            if (!rate) return '<p class="muted small">' + esc(T('Kurs fehlt')) + '</p>';
            return line(dec(a) + ' ' + esc(v.cur), eur(a * rate * (1 + fee)), true) + line('1 €', (1 / rate).toLocaleString('de-DE', { maximumFractionDigits: 4 }) + ' ' + esc(v.cur)) + (fee ? line(T('davon Gebühr'), eur(a * rate * fee)) : '')
                + '<div class="cn-fxtable">' + [5, 10, 20, 50, 100].map(x => '<span>' + x + ' ' + esc(v.cur) + ' = <b>' + eur(x * rate * (1 + fee)) + '</b></span>').join('') + '</div>';
        },
        bill(box, v) {
            const total = num(v.total), p = Math.max(1, +v.persons || 1), tip = (+v.tip || 0) / 100;
            const all = total * (1 + tip);
            take(box, { title: T('Essen (mein Anteil)'), amount: dec(all / p), category: 'food', status: 'paid' });
            return line(T('Pro Person'), eur(all / p), true) + line(T('Trinkgeld') + ' ' + Math.round(tip * 100) + ' %', eur(total * tip)) + line(T('Gesamt mit Trinkgeld'), eur(all)) + line(T('Aufgerundet pro Person'), eur(Math.ceil(all / p)));
        },
        dd(box, v) {
            const wish = +box.dataset.wish || 0, free = num(v.rest) - num(v.keep);
            return line(T('Dealers-Den-Limit'), '<span class="' + (free < 0 ? 'neg' : 'pos') + '">' + eur(Math.max(0, free)) + '</span>', true) + line(T('Wunschliste offen'), eur(wish))
                + line(T(free - wish >= 0 ? 'Danach übrig' : 'Fehlt für alle Wünsche'), '<span class="' + (free - wish < 0 ? 'neg' : 'pos') + '">' + eur(Math.abs(free - wish)) + '</span>');
        },
    };
    // erst nach den nachgeladenen Übersetzungen (defer), damit auch übernommene Titel in der Sprache der Seite sind
    document.addEventListener('DOMContentLoaded', () => $$('.cn-calc').forEach(box => {
        const fn = CALC[box.dataset.calc];
        if (!fn) return;
        const run = () => {
            const v = {};
            $$('input, select', box).forEach(i => { v[i.name] = i.type === 'checkbox' ? i.checked : i.value; });
            $('.cn-result', box).innerHTML = fn(box, v);
        };
        box.addEventListener('input', run);
        run();
    }));
})();
