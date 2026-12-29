/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostBuild (pcbau.php): Oberfläche. Die Regeln stehen in pcbau-check.js. Teile-Namen sind fremde Daten – alles kommt nur als Text
 * in die Seite (textContent), nie als HTML. Ohne Konto bleibt das Setup im Browser (localStorage „gnPcbau“).
 */
(function () {
    'use strict';
    const C = window.PcCheck, conf = JSON.parse(document.getElementById('pb-conf').textContent);
    const KATS = conf.kats, SCHRITT = 40, SPEICHER = 'gnPcbau';
    const GRUPPEN = { kern: 'PC', extra: 'Dazu', platz: 'Arbeitsplatz' };
    const STUFEN = { nicht: ['Passt nicht', 'fehler'], hinweis: ['Hinweis', 'warnung'], unbekannt: ['Unbekannt', 'frage'], passt: ['Passt', 'ok'] };
    const euro = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' });
    const $ = id => document.getElementById(id);
    const daten = {}, ladend = {};
    let setup = leer(), sid = 0, kat = 'cpu', zeige = SCHRITT, setups = conf.setups || [];

    /** Element bauen: el('p', {class:'x'}, 'Text', kind) */
    function el(tag, attr, ...kinder) {
        const e = document.createElement(tag);
        for (const [k, v] of Object.entries(attr || {})) {
            if (v === false || v === null || v === undefined) continue;
            if (k.startsWith('on')) e.addEventListener(k.slice(2), v); else e.setAttribute(k, v === true ? '' : v);
        }
        for (const k of kinder.flat()) if (k !== null && k !== undefined && k !== false) e.append(k);
        return e;
    }
    const roh = (text, tag = 'span', attr = {}) => el(tag, Object.assign({ 'data-no-i18n': true }, attr), String(text));
    const zeichen = n => window.gnUiEl ? window.gnUiEl(n) : document.createTextNode('');
    const knopf = (text, fn, attr = {}) => el('button', Object.assign({ type: 'button', class: 'btn btn-sm', onclick: fn }, attr), text);
    const melde = t => { $('pb-meldung').textContent = t; };

    function leer() { return { v: 1, name: 'Mein Setup', budget: null, marke: '', teile: [] }; }
    function sauber(s) {
        if (!s || s.v !== 1 || !Array.isArray(s.teile)) return leer();
        const o = Object.assign(leer(), { name: String(s.name || 'Mein Setup').slice(0, 80), budget: Number.isInteger(s.budget) ? s.budget : null, marke: String(s.marke || '') });
        o.teile = s.teile.filter(e => e && KATS[e.k] && (e.i || (e.own && e.own.n))).slice(0, conf.max)
            .map(e => Object.assign({ k: e.k, q: e.q >= 1 && e.q <= 16 ? e.q | 0 : 1, p: Number.isInteger(e.p) && e.p >= 0 ? e.p : null }, e.own ? { own: e.own } : { i: String(e.i) }));
        return o;
    }
    function lesen() {
        try { const g = JSON.parse(localStorage.getItem(SPEICHER)); if (g) { setup = sauber(g.setup); sid = conf.konto ? (g.sid | 0) : 0; } } catch (e) { /* ohne Speicher */ }
        if (!setups.some(s => s.id === sid)) sid = 0;
    }
    function merken() { try { localStorage.setItem(SPEICHER, JSON.stringify({ setup, sid })); } catch (e) { /* ohne Speicher */ } }

    // ---------- Daten ----------
    function lade(k) {
        if (daten[k]) return Promise.resolve(daten[k]);
        if (!ladend[k]) ladend[k] = fetch('pcbau.php?daten=' + k + '&v=' + KATS[k].stempel).then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(j => { const l = j.teile; l.nachId = new Map(l.map(t => [t.i, t])); daten[k] = l; return l; })
            .catch(e => { delete ladend[k]; melde('Die Teile-Liste ließ sich nicht laden. Bitte Seite neu laden.'); throw e; });
        return ladend[k];
    }
    const ladeAlle = s => Promise.all([...new Set(s.teile.filter(e => e.i).map(e => e.k))].map(lade));

    /** Selbst eingetragenes Teil in die Kurzschlüssel der Prüfung bringen – nur, was angegeben ist */
    function eigenTeil(k, o) {
        const t = Object.assign({}, o, { eigen: true });
        if (k === 'cpu' && o.igj !== undefined) t.ig = o.igj ? 'ja' : '';
        if (k === 'mb' && o.m2n !== undefined) t.m2 = Array.from({ length: o.m2n }, () => [[], 0, 0]);
        if (k === 'gpu') {
            if (o.p8 !== undefined || o.x6 !== undefined) t.pc = [0, o.p8 || 0, 0, o.x6 || 0];
            if (o.o) t.o = Object.fromEntries(o.o.map(p => [p, 1]));
        }
        return t;
    }
    const teilVon = e => e.own ? eigenTeil(e.k, e.own) : (daten[e.k] && daten[e.k].nachId.get(e.i)) || null;
    function aufloesen(s) {
        const r = {};
        for (const e of s.teile) {
            const t = teilVon(e);
            if (!t) continue;
            if (C.MEHRFACH.includes(e.k)) (r[e.k] = r[e.k] || []).push({ t, q: e.q }); else r[e.k] = t;
        }
        return r;
    }

    // ---------- Beschreibung eines Teils ----------
    const teile = (...a) => a.filter(x => x !== null && x !== undefined && x !== '').join(' · ');
    const mit = (v, einheit) => v === undefined || v === null ? null : v + einheit;
    function werte(k, t) {
        switch (k) {
            case 'cpu': return teile(t.s, t.co && t.co + ' Kerne', mit(t.tdp, ' W TDP'), t.ig === '' ? 'ohne Grafikeinheit' : null);
            case 'mb': return teile(t.s, t.ff, t.cs, t.rt, t.wl ? 'WLAN' : null);
            case 'ram': return teile(t.rt, t.q && t.m ? t.q + ' × ' + t.m + ' GB' : mit(t.gb, ' GB'), mit(t.sp, ' MT/s'), t.cl && 'CL' + t.cl, t.so === 1 ? 'SO-DIMM' : null);
            case 'gpu': return teile(t.cs, mit(t.gb, ' GB'), mit(t.len, ' mm'), mit(t.sw, ' Slots'), mit(t.tdp, ' W'));
            case 'ssd': return teile(mit(t.gb, ' GB'), t.st, t.ff, t['if']);
            case 'psu': return teile(mit(t.w, ' W'), t.ff, t.ef, t.md === 'Full' ? 'voll modular' : null, mit(t.len, ' mm'));
            case 'case': return teile(t.ff, t.gl && 'GPU bis ' + t.gl + ' mm', t.ch && 'Kühler bis ' + t.ch + ' mm', t.ps && t.ps + '-W-Netzteil dabei');
            case 'cooler': return teile(t.w === 1 ? 'Wasserkühlung' : t.w === 0 ? 'Luftkühler' : null, mit(t.rad, ' mm Radiator'), t.w === 0 ? mit(t.ht, ' mm hoch') : null);
            case 'fan': return teile(mit(t.sz, ' mm'), t.q > 1 ? t.q + ' Stück' : null, t.pwm === 1 ? 'PWM' : null);
            case 'monitor': return teile(mit(t['in'], '″'), t.rx && t.ry ? t.rx + '×' + t.ry : null, mit(t.hz, ' Hz'), t.pa);
            case 'keyboard': return teile(t.sz, t.sw, t.cn);
            case 'webcam': return teile(t.re, t.cn);
            default: return teile(t.cn, t.f);
        }
    }

    // ---------- Filter ----------
    const EXTRA = {
        cpu: ['Sockel', t => t.s], mb: ['Sockel', t => t.s], ram: ['RAM-Typ', t => t.rt], gpu: ['Grafikspeicher', t => t.gb && t.gb + ' GB'],
        ssd: ['Bauform', t => t.ff], psu: ['Formfaktor', t => t.ff], 'case': ['Gehäuseart', t => t.ff], cooler: ['Bauart', t => t.w === 1 ? 'Wasser' : t.w === 0 ? 'Luft' : null],
        fan: ['Größe', t => t.sz && t.sz + ' mm'], monitor: ['Auflösung', t => t.rx && t.ry && t.rx + '×' + t.ry], keyboard: ['Bauform', t => t.sz],
    };
    const SORT = {
        cpu: ['Meiste Kerne', 'co'], ram: ['Meiste GB', 'gb'], gpu: ['Meiste GB', 'gb'], ssd: ['Größte', 'gb'], psu: ['Meiste Leistung', 'w'],
        'case': ['Platz für Grafikkarte', 'gl'], cooler: ['Höchste', 'ht'], monitor: ['Größte', 'in'],
    };
    function optionen(sel, erste, werte_) {
        const alt = sel.value;
        sel.replaceChildren(el('option', { value: '' }, erste), ...werte_.map(v => el('option', { value: v, 'data-no-i18n': true }, v)));
        sel.value = werte_.includes(alt) ? alt : '';
    }
    function filterAufbauen() {
        const l = daten[kat] || [];
        const sammle = f => [...new Set(l.map(f).filter(Boolean))].sort((a, b) => String(a).localeCompare(String(b), 'de', { numeric: true }));
        optionen($('pb-hersteller'), 'Alle', sammle(t => t.h));
        optionen($('pb-farbe'), 'Alle', [...new Set(l.flatMap(t => t.f ? t.f.split(',') : []))].sort());
        const x = EXTRA[kat];
        $('pb-extra-l').hidden = !x;
        if (x) { $('pb-extra-n').textContent = x[0]; optionen($('pb-extra'), 'Alle', sammle(x[1])); } else $('pb-extra').value = '';
        const s = $('pb-sort'), sort = [['name', 'Name'], ['neu', 'Neueste zuerst']].concat(SORT[kat] ? [['wert', SORT[kat][0]]] : []);
        s.replaceChildren(...sort.map(([v, t]) => el('option', { value: v }, t)));
    }

    // ---------- Auswahl ----------
    function einsetzen(k, eintrag) {
        const da = setup.teile.find(e => e.k === k && (!KATS[k].mehr || (eintrag.i && e.i === eintrag.i)));
        if (da && KATS[k].mehr) da.q = Math.min(16, da.q + 1);
        else {
            if (da) setup.teile.splice(setup.teile.indexOf(da), 1);
            if (setup.teile.length >= conf.max) { melde('Mehr Teile gehen nicht.'); return; }
            setup.teile.push(Object.assign({ k, q: 1, p: null }, eintrag));
        }
        geaendert();
    }
    function weg(e) { setup.teile.splice(setup.teile.indexOf(e), 1); geaendert(); $('pb-h-wahl').focus(); }

    function geaendert() { merken(); malen(); }

    function waehleKat(k, scrollen) {
        kat = k; zeige = SCHRITT;
        $('pb-suche').value = ''; $('pb-rgb').checked = false;
        for (const id of ['pb-hersteller', 'pb-farbe', 'pb-extra']) $(id).value = '';
        $('pb-h-wahl').textContent = KATS[k].name;
        $('pb-anzahl').textContent = 'Lädt…'; $('pb-treffer').replaceChildren(); $('pb-mehr').hidden = true;
        malen();
        lade(k).then(() => { if (kat !== k) return; filterAufbauen(); malen(); });
        if (scrollen) { $('pb-h-wahl').focus({ preventScroll: true }); $('pb-wahl').scrollIntoView({ block: 'start' }); }
    }

    function suchlinks(name) {
        const q = encodeURIComponent(name);
        return el('span', { class: 'pb-links' }, 'Preise suchen: ', ...[['Geizhals', 'https://geizhals.de/?fs=' + q], ['idealo', 'https://www.idealo.de/preisvergleich/MainSearchProductCategory.html?q=' + q]]
            .map(([n, u]) => el('a', { href: u, target: '_blank', rel: 'noopener noreferrer', referrerpolicy: 'no-referrer', 'data-no-i18n': true }, n)));
    }
    const centsVon = s => { const t = String(s).trim().replace(/\s|€/g, ''); if (!t) return null; const n = Number(t.includes(',') ? t.replace(/\./g, '').replace(',', '.') : t); return isFinite(n) && n >= 0 && n <= 1e6 ? Math.round(n * 100) : null; };
    const feldEuro = c => c === null ? '' : (c / 100).toFixed(2).replace('.', ',');

    function malenGewaehlt() {
        const box = $('pb-gewaehlt');
        box.replaceChildren(...setup.teile.filter(e => e.k === kat).map(e => {
            const t = teilVon(e), name = e.own ? e.own.n : t ? t.n : null;
            const preis = el('input', { type: 'text', inputmode: 'decimal', maxlength: 12, value: feldEuro(e.p), 'aria-label': 'Eigener Preis je Stück in Euro für ' + (name || 'dieses Teil') });
            preis.addEventListener('change', () => { e.p = centsVon(preis.value); preis.value = feldEuro(e.p); merken(); malenSumme(C.pruefe(aufloesen(setup))); });
            return el('div', { class: 'pb-gew' },
                el('div', { class: 'pb-gew-name' }, name ? roh(name, 'strong') : el('strong', {}, 'Dieses Teil ist nicht mehr in den Daten'), e.own ? el('span', { class: 'cm-chip' }, 'selbst eingetragen') : null),
                t ? roh(werte(e.k, t), 'div', { class: 'pb-werte' }) : null,
                el('div', { class: 'pb-gew-zeile' },
                    KATS[kat].mehr ? el('span', { class: 'pb-menge', role: 'group', 'aria-label': 'Menge' },
                        knopf('−', () => { if (e.q > 1) { e.q--; geaendert(); } else weg(e); }, { 'aria-label': 'Eins weniger' }), roh(e.q),
                        knopf('+', () => { if (e.q < 16) { e.q++; geaendert(); } }, { 'aria-label': 'Eins mehr' })) : null,
                    el('label', { class: 'pb-preis' }, el('span', {}, 'Preis €'), preis),
                    knopf('Entfernen', () => weg(e))),
                name ? suchlinks(name) : null);
        }));
    }

    let urteile = { schluessel: '', map: new Map() };
    function malenTreffer() {
        const l = daten[kat];
        if (!l) return;
        const q = $('pb-suche').value.toLocaleLowerCase('de').split(/\s+/).filter(Boolean);
        const h = $('pb-hersteller').value, f = $('pb-farbe').value, x = $('pb-extra').value, rgb = $('pb-rgb').checked, nur = $('pb-passend').checked;
        const stand = aufloesen(setup);
        // Bei Einzel-Plätzen zählt das Setup ohne den jetzigen Inhalt – sonst blendet er seine Alternativen aus
        if (!KATS[kat].mehr) delete stand[kat];
        const schluessel = kat + JSON.stringify(setup.teile);
        if (urteile.schluessel !== schluessel) urteile = { schluessel, map: new Map() };
        const urteil = t => { let u = urteile.map.get(t.i); if (!u) urteile.map.set(t.i, u = C.urteil(stand, kat, t)); return u; };
        let treffer = l.filter(t => (!h || t.h === h) && (!f || (t.f || '').split(',').includes(f)) && (!rgb || t.r === 1) && (!x || String(EXTRA[kat][1](t)) === x)
            && (!q.length || q.every(w => (t.n + ' ' + (t.h || '')).toLocaleLowerCase('de').includes(w))));
        const vorher = treffer.length;
        if (nur) treffer = treffer.filter(t => !urteil(t).nicht);
        const sort = $('pb-sort').value, feld = sort === 'neu' ? 'y' : sort === 'wert' && SORT[kat] ? SORT[kat][1] : null;
        const marke = setup.marke;
        if (feld || marke) treffer = treffer.slice().sort((a, b) => (marke ? (b.h === marke) - (a.h === marke) : 0) || (feld ? (b[feld] || 0) - (a[feld] || 0) : 0));
        $('pb-anzahl').textContent = treffer.length + ' Teile' + (vorher > treffer.length ? ' (' + (vorher - treffer.length) + ' unpassende ausgeblendet)' : '');
        $('pb-treffer').replaceChildren(...treffer.slice(0, zeige).map(t => {
            const u = urteil(t), gewaehlt = setup.teile.some(e => e.k === kat && e.i === t.i);
            const tun = KATS[kat].mehr ? 'Hinzufügen' : 'Wählen';
            return el('li', { class: 'pb-tr' + (gewaehlt ? ' on' : '') },
                el('div', { class: 'pb-tr-text' }, roh(t.n, 'div', { class: 'pb-tr-name' }), roh(werte(kat, t), 'div', { class: 'pb-werte' }),
                    u.nicht ? status('nicht') : u.unbekannt ? status('unbekannt', 'Teilweise unbekannt') : null),
                knopf(gewaehlt && !KATS[kat].mehr ? 'Gewählt' : tun, () => { einsetzen(kat, { i: t.i }); melde(t.n + ' gewählt.'); $('pb-h-wahl').focus(); }, { 'aria-label': tun + ': ' + t.n }));
        }));
        $('pb-mehr').hidden = treffer.length <= zeige;
    }

    const status = (stufe, text) => el('span', { class: 'pb-status pb-' + stufe }, zeichen(STUFEN[stufe] ? STUFEN[stufe][1] : 'kreis'), ' ', el('span', {}, text || STUFEN[stufe][0]));

    const auf = {};   // auf- oder zugeklappte Gruppen (Handy: nur der PC ist offen, der Rest nach Bedarf)
    function gruppe(g, titel, liste_) {
        if (g === 'kern') return el('div', { class: 'pb-gruppe' }, el('h3', {}, titel), liste_);
        const offen = auf[g] !== undefined ? auf[g] : window.matchMedia('(min-width: 720px)').matches || setup.teile.some(e => KATS[e.k].gruppe === g);
        const d = el('details', { class: 'pb-gruppe', open: offen }, el('summary', {}, titel), liste_);
        d.addEventListener('toggle', () => { if (d.isConnected && d.open !== offen) auf[g] = d.open; });
        return d;
    }

    function malenSlots(ergebnis) {
        const box = $('pb-slots');
        box.replaceChildren(...Object.entries(GRUPPEN).map(([g, titel]) => gruppe(g, titel,
            el('ul', {}, Object.entries(KATS).filter(([, k]) => k.gruppe === g).map(([id, k]) => {
                const da = setup.teile.filter(e => e.k === id);
                const checks = da.length ? ergebnis.checks.filter(c => c.kats.includes(id)) : [];
                const stufe = ['nicht', 'hinweis', 'unbekannt', 'passt'].find(s => checks.some(c => c.stufe === s));
                return el('li', {}, el('button', { type: 'button', class: 'pb-slot', 'aria-current': id === kat ? 'true' : null, 'data-kat': id, onclick: () => waehleKat(id, true) },
                    el('span', { class: 'pb-slot-name' }, k.name),
                    ...da.map(e => { const t = teilVon(e); return roh((e.q > 1 ? e.q + ' × ' : '') + (e.own ? e.own.n : t ? t.n : '…'), 'span', { class: 'pb-slot-teil' }); }),
                    !da.length ? el('span', { class: 'pb-slot-leer' }, 'noch frei') : stufe ? status(stufe) : null));
            })))));
    }

    function malenSumme(erg) {
        let summe = 0, ohne = 0;
        for (const e of setup.teile) if (e.p === null) ohne++; else summe += e.p * e.q;
        $('pb-gesamt').replaceChildren(el('span', {}, 'Gesamtpreis: '), roh(euro.format(summe / 100), 'strong'), ohne ? el('span', { class: 'cm-hint pb-block' }, ohne + ' Teile ohne Preis') : '');
        const b = setup.budget, h = $('pb-budget-hinweis');
        h.className = 'cm-hint' + (b !== null && summe > b ? ' pb-zuviel' : '');
        h.textContent = b === null ? '' : summe > b ? 'Budget überschritten um ' + euro.format((summe - b) / 100) + '.' : 'Noch ' + euro.format((b - summe) / 100) + ' im Budget.';
        const w = erg.watt, hatStrom = setup.teile.some(e => e.k === 'cpu' || e.k === 'gpu');
        $('pb-watt').replaceChildren(...(hatStrom ? [el('span', {}, 'Verbrauch etwa '), roh(w.summe + ' W', 'strong'), el('span', {}, ' · empfohlenes Netzteil ab '), roh(w.empfohlen + ' W', 'strong'),
            w.vollstaendig ? '' : el('span', { class: 'cm-hint pb-block' }, 'Unvollständig: bei Prozessor oder Grafikkarte fehlt der Verbrauch.')] : [el('span', { class: 'cm-hint' }, 'Verbrauch erscheint, sobald Prozessor oder Grafikkarte gewählt sind.')]));
        const zeile = c => el('li', { class: 'pb-' + c.stufe }, status(c.stufe), ' ', el('span', {}, c.text));
        const offen = ['nicht', 'hinweis', 'unbekannt'].flatMap(s => erg.checks.filter(c => c.stufe === s));
        const gut = erg.checks.filter(c => c.stufe === 'passt');
        const war = $('pb-pruef').querySelector('details');
        $('pb-pruef').replaceChildren(
            offen.length ? el('ul', { class: 'pb-checks' }, offen.map(zeile)) : '',
            gut.length ? el('details', { open: war && war.open }, el('summary', {}, gut.length + ' Prüfungen bestanden'), el('ul', { class: 'pb-checks' }, gut.map(zeile))) : '',
            erg.checks.length ? '' : el('p', { class: 'cm-hint' }, 'Wähle mindestens zwei Bauteile, die zusammenpassen müssen.'));
    }

    function malen() {
        const erg = C.pruefe(aufloesen(setup));
        // Fokus nach dem Neuzeichnen wiederherstellen
        const f = document.activeElement, merk = f && f.dataset && f.dataset.kat;
        malenSlots(erg);
        if (merk) { const n = $('pb-slots').querySelector('[data-kat="' + merk + '"]'); if (n) n.focus({ preventScroll: true }); }
        malenGewaehlt();
        malenTreffer();
        malenSumme(erg);
        if (document.activeElement !== $('pb-name')) $('pb-name').value = setup.name;
        if (document.activeElement !== $('pb-budget')) $('pb-budget').value = feldEuro(setup.budget);
        $('pb-marke').value = setup.marke;
    }

    // ---------- Dialog ----------
    const dialog = $('pb-dialog');
    function zeigeDialog(titel, ...inhalt) {
        $('pb-dialog-h').textContent = titel;
        $('pb-dialog-inhalt').replaceChildren(...inhalt);
        dialog.showModal();
    }
    const zu = () => knopf('Schließen', () => dialog.close());

    function eigenDialog() {
        const k = kat, felder = KATS[k].felder;
        const feld = (id, text, e) => el('label', { class: 'pb-feld' }, el('span', {}, text), e);
        const name = el('input', { type: 'text', maxlength: 120, required: true }), hersteller = el('input', { type: 'text', maxlength: 60 });
        const eingaben = felder.map(([key, text, art, zusatz]) => {
            if (art === 'zahl') { const i = el('input', { type: 'number', step: 'any', min: zusatz[0], max: zusatz[1] }); return [key, feld(key, text, i), () => i.value === '' ? null : Number(i.value)]; }
            if (art === 'mehr') {
                const boxen = zusatz.map(v => el('input', { type: 'checkbox', value: v }));
                return [key, el('fieldset', {}, el('legend', {}, text), boxen.map(b => el('label', { class: 'pb-check' }, b, roh(' ' + b.value)))), () => { const l = boxen.filter(b => b.checked).map(b => b.value); return l.length ? l : null; }];
            }
            const s = el('select', {}, el('option', { value: '' }, 'unbekannt'), art === 'janein' ? [el('option', { value: '1' }, 'ja'), el('option', { value: '0' }, 'nein')] : zusatz.map(v => el('option', { value: v, 'data-no-i18n': true }, v)));
            return [key, feld(key, text, s), () => s.value === '' ? null : art === 'janein' ? Number(s.value) : s.value];
        });
        const form = el('form', { class: 'pb-form' },
            el('p', { class: 'cm-hint' }, 'Nur der Name ist Pflicht. Was du weglässt, gilt bei den Prüfungen als „unbekannt“.'),
            feld('n', 'Name', name), feld('h', 'Hersteller', hersteller), eingaben.map(x => x[1]),
            el('div', { class: 'cm-row' }, el('button', { type: 'submit', class: 'btn' }, 'Übernehmen'), zu()));
        form.addEventListener('submit', ev => {
            ev.preventDefault();
            const own = { n: name.value.trim() };
            if (!own.n) { name.focus(); return; }
            if (hersteller.value.trim()) own.h = hersteller.value.trim();
            for (const [key, , lies] of eingaben) { const v = lies(); if (v !== null) own[key] = v; }
            dialog.close();
            einsetzen(k, { own });
        });
        zeigeDialog(KATS[k].name + ': eigenes Teil', form);
        name.focus();
    }

    // ---------- Marken-Setup ----------
    function vorschlagen() {
        const marke = $('pb-marke').value;
        if (!marke) { melde('Bitte zuerst eine Marke wählen.'); $('pb-marke').focus(); return; }
        melde('Suche passende Teile…');
        const knopfV = $('pb-vorschlag'); knopfV.disabled = true;
        Promise.all(C.VORSCHLAG.map(lade).concat(ladeAlle(setup))).then(() => {
            const v = C.vorschlag(aufloesen(setup), marke, daten);
            for (const { kat: k, t } of v.neu) if (setup.teile.length < conf.max) setup.teile.push({ k, q: 1, p: null, i: t.i });
            geaendert();
            const fremd = v.neu.filter(x => x.fremd).map(x => KATS[x.kat].name);
            melde((v.neu.length - fremd.length) + ' Plätze mit ' + marke + ' gefüllt.' + (fremd.length ? ' Von anderen Herstellern ergänzt: ' + fremd.join(', ') + '.' : '') + (v.ohne.length ? ' Nichts Passendes für: ' + v.ohne.map(k => KATS[k].name).join(', ') + '.' : ''));
        }).finally(() => { knopfV.disabled = false; });
    }

    // ---------- Mitnehmen ----------
    const zeilen = s => Object.keys(KATS).flatMap(k => s.teile.filter(e => e.k === k).map(e => { const t = teilVon(e); return { k, name: e.own ? e.own.n : t ? t.n : 'Teil nicht mehr in den Daten', q: e.q, p: e.p }; }));
    const gesamt = s => s.teile.reduce((n, e) => n + (e.p || 0) * e.q, 0);
    function herunterladen(name, typ, inhalt) {
        const a = el('a', { href: URL.createObjectURL(new Blob([inhalt], { type: typ })), download: name });
        document.body.append(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    }
    const dateiname = () => (setup.name.replace(/[^a-z0-9äöüß]+/gi, '-').replace(/^-|-$/g, '') || 'setup');
    function alsText() {
        const erg = C.pruefe(aufloesen(setup));
        const t = ['GhostBuild: ' + setup.name, ''].concat(zeilen(setup).map(z => KATS[z.k].name + ': ' + (z.q > 1 ? z.q + ' × ' : '') + z.name + (z.p !== null ? ' – ' + euro.format(z.p * z.q / 100) : '')));
        t.push('', 'Summe der eingetragenen Preise: ' + euro.format(gesamt(setup) / 100), '');
        for (const s of ['nicht', 'hinweis', 'unbekannt']) for (const c of erg.checks.filter(c => c.stufe === s)) t.push(STUFEN[s][0] + ': ' + c.text);
        t.push('', 'Teile-Daten: BuildCores OpenDB (ODC-By 1.0), https://opendatacommons.org/licenses/by/1-0/');
        herunterladen(dateiname() + '.txt', 'text/plain;charset=utf-8', t.join('\n') + '\n');
    }
    function druckblatt() {
        const erg = C.pruefe(aufloesen(setup));
        $('pb-druckblatt').replaceChildren(roh('Einkaufsliste: ' + setup.name, 'h2'),
            el('table', {}, el('thead', {}, el('tr', {}, ['✓', 'Bauteil', 'Teil', 'Menge', 'Preis'].map(x => el('th', {}, x === '✓' ? 'Gekauft' : x)))),
                el('tbody', {}, zeilen(setup).map(z => el('tr', {}, el('td', { class: 'pb-box' }), el('td', {}, KATS[z.k].name), roh(z.name, 'td'), roh(z.q, 'td'), roh(z.p === null ? '' : euro.format(z.p * z.q / 100), 'td'))))),
            el('p', {}, 'Summe der eingetragenen Preise: ' + euro.format(gesamt(setup) / 100)),
            el('ul', {}, erg.checks.filter(c => c.stufe !== 'passt').map(c => el('li', {}, STUFEN[c.stufe][0] + ': ' + c.text))),
            el('p', {}, 'Teile-Daten: BuildCores OpenDB (ODC-By 1.0)'));
    }

    // ---------- Konto ----------
    function sende(werte_) {
        return fetch('pcbau.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new URLSearchParams(werte_) })
            .then(r => r.json().catch(() => ({ error: 'Der Server hat nicht wie erwartet geantwortet.' })))
            .then(j => { if (j.error) { melde(j.error); throw new Error(j.error); } setups = j.setups; malenSetups(); return j; });
    }
    function speichern(neu) {
        sende({ action: 'save', id: neu ? 0 : sid, setup: JSON.stringify(setup) }).then(j => { sid = j.id; merken(); malenSetups(); melde('Gespeichert.'); }).catch(() => {});
    }
    function malenSetups() {
        const ul = $('pb-setups');
        if (!ul) return;
        const gewaehlt = new Set([...ul.querySelectorAll('input:checked')].map(i => +i.value));
        const pruefeAuswahl = () => { $('pb-vergleich').disabled = ul.querySelectorAll('input:checked').length !== 2; };
        ul.replaceChildren(...setups.map(s => el('li', { class: s.id === sid ? 'on' : null },
            el('label', { class: 'pb-check' }, el('input', { type: 'checkbox', value: s.id, checked: gewaehlt.has(s.id), onchange: pruefeAuswahl }), roh(s.name, 'strong'),
                roh(new Date(s.updated * 1000).toLocaleDateString('de-DE'), 'span', { class: 'cm-hint' }), s.geteilt ? el('span', { class: 'cm-chip on' }, 'per Link geteilt') : null),
            el('div', { class: 'cm-row' },
                knopf('Öffnen', () => { if (!s.setup) return; setup = sauber(s.setup); sid = s.id; merken(); ladeAlle(setup).then(() => { malen(); malenSetups(); melde('Geladen: ' + setup.name); }); }),
                knopf('Umbenennen', () => { const n = window.prompt('Neuer Name', s.name); if (n && n.trim()) sende({ action: 'rename', id: s.id, name: n }).then(() => { if (s.id === sid) { setup.name = n.trim().slice(0, 80); merken(); malen(); } }).catch(() => {}); }),
                knopf('Kopieren', () => sende({ action: 'copy', id: s.id }).catch(() => {})),
                knopf(s.geteilt ? 'Neuer Link' : 'Teilen', () => sende({ action: 'share', id: s.id }).then(j => {
                    $('pb-link').hidden = false;
                    const f = $('pb-link-feld'); f.value = new URL('pcbau.php?teilen=' + j.token, location.href).href; f.focus(); f.select();
                    melde('Link erzeugt. Ein früherer Link gilt nicht mehr.');
                }).catch(() => {})),
                s.geteilt ? knopf('Teilen beenden', () => sende({ action: 'unshare', id: s.id }).then(() => { $('pb-link').hidden = true; melde('Der Link ist widerrufen.'); }).catch(() => {})) : null,
                knopf('Löschen', () => { if (window.confirm('Setup „' + s.name + '“ löschen?')) sende({ action: 'delete', id: s.id }).then(() => { if (s.id === sid) { sid = 0; merken(); } }).catch(() => {}); }, { class: 'btn btn-sm btn-danger' })))));
        if (!setups.length) ul.append(el('li', {}, el('span', { class: 'cm-hint' }, 'Noch nichts gespeichert.')));
        pruefeAuswahl();
    }
    function vergleichen() {
        const ids = [...$('pb-setups').querySelectorAll('input:checked')].map(i => +i.value);
        const paar = ids.map(i => sauber((setups.find(s => s.id === i) || {}).setup));
        if (paar.length !== 2) return;
        Promise.all(paar.map(ladeAlle)).then(() => {
            const erg = paar.map(s => C.pruefe(aufloesen(s)));
            const spalte = (s, k) => { const l = zeilen(s).filter(z => z.k === k); return el('td', { 'data-no-i18n': true }, l.length ? l.map(z => el('div', {}, (z.q > 1 ? z.q + ' × ' : '') + z.name)) : '–'); };
            const fuss = (text, f) => el('tr', {}, el('th', { scope: 'row' }, text), paar.map((s, i) => roh(f(s, erg[i]), 'td')));
            zeigeDialog('Vergleich', el('div', { class: 'cm-tblwrap' }, el('table', { class: 'cm-tbl' },
                el('thead', {}, el('tr', {}, el('th', {}, 'Bauteil'), paar.map(s => roh(s.name, 'th', { scope: 'col' })))),
                el('tbody', {}, Object.keys(KATS).filter(k => paar.some(s => s.teile.some(e => e.k === k))).map(k => el('tr', {}, el('th', { scope: 'row' }, KATS[k].name), paar.map(s => spalte(s, k)))),
                    fuss('Gesamtpreis', s => euro.format(gesamt(s) / 100)), fuss('Verbrauch', (s, e) => e.watt.summe + ' W'),
                    fuss('Passt nicht', (s, e) => e.checks.filter(c => c.stufe === 'nicht').length), fuss('Unbekannt', (s, e) => e.checks.filter(c => c.stufe === 'unbekannt').length)))),
                zu());
        });
    }

    // ---------- Start ----------
    document.body.append($('pb-druckblatt'));
    lesen();
    for (const m of conf.marken) $('pb-marke').append(el('option', { value: m, 'data-no-i18n': true }, m));
    let warte = 0;
    const neuFiltern = () => { zeige = SCHRITT; clearTimeout(warte); warte = setTimeout(malenTreffer, 150); };
    $('pb-filter').addEventListener('input', neuFiltern);
    $('pb-filter').addEventListener('change', neuFiltern);
    $('pb-filter').addEventListener('submit', e => e.preventDefault());
    $('pb-mehr').addEventListener('click', () => {
        const n = zeige; zeige += SCHRITT; malenTreffer();
        const b = $('pb-treffer').children[n]; if (b) b.querySelector('button').focus();
    });
    $('pb-eigen').addEventListener('click', eigenDialog);
    $('pb-name').addEventListener('input', () => { setup.name = $('pb-name').value.slice(0, 80) || 'Mein Setup'; merken(); });
    $('pb-budget').addEventListener('change', () => { setup.budget = centsVon($('pb-budget').value); geaendert(); });
    $('pb-marke').addEventListener('change', () => { setup.marke = $('pb-marke').value; geaendert(); });
    $('pb-vorschlag').addEventListener('click', vorschlagen);
    $('pb-druck').addEventListener('click', () => { druckblatt(); window.print(); });
    window.addEventListener('beforeprint', druckblatt);
    $('pb-text').addEventListener('click', alsText);
    $('pb-json').addEventListener('click', () => herunterladen(dateiname() + '.json', 'application/json', JSON.stringify(setup, null, 1)));
    $('pb-neu').addEventListener('click', () => { if (!setup.teile.length || window.confirm('Alle gewählten Teile entfernen?')) { setup = leer(); sid = 0; geaendert(); malenSetups(); } });
    if (conf.konto) {
        $('pb-speichern').addEventListener('click', () => speichern(false));
        $('pb-speichern-neu').addEventListener('click', () => speichern(true));
        $('pb-vergleich').addEventListener('click', vergleichen);
        malenSetups();
    }
    waehleKat('cpu', false);
    ladeAlle(setup).then(malen);
})();
