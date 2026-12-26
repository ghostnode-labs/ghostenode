/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B7 – Ansicht „Chats“: Unterhaltungsliste, Verlauf, Eingabe, Geräte-Hinweise, Sicherheitsnummer.
 * Vorher laden: gchat-ui-kit.js, gchat-ui-media.js, gchat-ui-group.js. ctx (aus gchat-ui.js): { store, chat, net, me, bk, prefs, savePrefs, people, nameOf, idShort, fail, go }.
 * „Melden“ schickt nur selbst ausgewählte Nachrichten (Text) unverschlüsselt ans Team – erst nach der Vorschau, nie von selbst.
 * Fremdtexte nur als Textknoten (kit.safeText / kit.linked).
 */
(function (root) {
    'use strict';
    const K = root.GChatUIKit, { T, h, clear, icon, iconButton, button, safeText, safeName } = K;
    const HUNG_MS = 10 * 60000, TEXT_MAX = 4000, PERSON = /^(?:usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10}|gn_[a-z2-7]{12})$/;
    const TYPING_MS = 6000, isGroup = id => /^g:/.test(id);
    const EMOJI_PICK = ['😀', '😂', '🙂', '😉', '😊', '😍', '🤔', '😮', '😢', '😭', '😡', '👍', '👎', '👏', '🙏', '🎉', '🔥', '✨', '❤️', '💜', '🦊', '🐺', '🐾', '☕'];
    // Gründe wie ER_DM_REASONS (inc/modules/encreport.php); Grenzen: ER_DM_MSGS, ER_DM_TEXT, ER_DM_NOTE
    const REASONS = () => [['minor', T('Verdacht auf Minderjährige')], ['harass', T('Belästigung oder Drohung')], ['sexual', T('Unerwünschte sexuelle Inhalte')], ['scam', T('Betrug oder Spam')], ['other', T('Sonstiges')]];
    const REPORT_MAX = 20, REPORT_NOTE = 300, REPORT_SHOWN = 200;
    const reportText = m => Array.from(safeText(m.text)).slice(0, TEXT_MAX).join('').trim();
    const views = {};   // Entwurf je Person lebt im verschlüsselten Speicher (kv „draft:…“), nie offen im Browser

    function create(ctx, host) {
        const { store, chat } = ctx;
        const seenUpTo = {};
        let current = '', sigList = '', sigMsgs = '', sigBanner = '', reply = null, editing = null, draftTimer = null, busy = false, reading = false, query = '';
        const listBox = h('ul', { class: 'gc-convs' });
        const search = h('input', { type: 'search', class: 'gc-search', 'aria-label': T('Unterhaltungen durchsuchen'), placeholder: T('Suchen …'), autocomplete: 'off', oninput: e => { query = e.target.value.toLowerCase(); sigList = ''; refresh(); } });
        const listPane = h('div', { class: 'gc-list' },
            h('div', { class: 'gc-list-head' }, h('h1', { tabindex: '-1', 'data-focus': '' }, T('Chats')), button(T('Neue Unterhaltung'), newChat, { class: 'primary' }),
                chat.groups ? button(T('Neue Gruppe'), () => gui.newGroup()) : null),
            search, listBox);
        const convPane = h('div', { class: 'gc-conv' });
        const wrap = h('div', { class: 'gc-split' }, listPane, convPane);
        let groups = new Map(), typingTimer = null;
        const media = root.GChatUIMedia.create(ctx, {
            conv: () => current,
            replyFor: () => (reply ? { id: reply.id, text: safeText(reply.text).slice(0, 140), me: !!reply.me } : null),
            draft: () => (el && el.input ? el.input.value.trim() : ''),
            nameOf: m => (m.me ? T('Du') : nameOf(m.from || current)),
            rerender: () => { sigMsgs = sigBanner = ''; el = null; if (current) open(current, false); },
            sent: id => {
                if (el && el.id === id && el.input) { el.input.value = ''; reply = editing = null; renderContext(); updateCount(); el.input.focus(); }
                dirtyDraft = null;
                store.module.del(draftKey(id)).catch(() => {});
                sigMsgs = '';
                refresh();
            },
        });
        const gui = root.GChatUIGroup.create(ctx, { open: id => open(id, true), refresh: () => { sigList = sigMsgs = sigBanner = ''; el = null; return open(current, false); }, back: () => back() });
        host.append(wrap);
        let el = null;   // Teile der offenen Unterhaltung

        // ------------------------------------------------------------ Liste
        async function conversations() {
            const rows = await store.list('msg'), pins = await store.list('pin'), unread = await chat.unread(), map = new Map();
            for (const x of rows) {
                const conv = x.id.slice(0, x.id.indexOf('|')), m = x.value;
                const c = map.get(conv) || { id: conv, last: null, text: [] };
                if (!c.last || m.at >= c.last.at) c.last = m;
                if (m.text && !m.deleted) c.text.push(m.text.toLowerCase());
                map.set(conv, c);
            }
            for (const p of pins) if (p.id !== ctx.me && !map.has(p.id)) map.set(p.id, { id: p.id, last: null, text: [] });
            groups = new Map(chat.groups ? (await chat.groups.all()).map(g => ['g:' + g.id, g]) : []);
            for (const id of groups.keys()) if (!map.has(id)) map.set(id, { id, last: null, text: [] });
            for (const id of Array.from(map.keys())) if (isGroup(id) && !groups.has(id)) map.delete(id);
            if (current && !map.has(current) && !isGroup(current)) map.set(current, { id: current, last: null, text: [] });
            return Array.from(map.values()).map(c => Object.assign(c, { unread: unread[c.id] || 0 }))
                .sort((a, b) => (b.last ? b.last.at : 0) - (a.last ? a.last.at : 0) || a.id.localeCompare(b.id));
        }
        const groupName = id => safeName((groups.get(id) || {}).name || '') || T('Gruppe');
        const nameOf = id => (id === 'system' ? T('Hinweise') : isGroup(id) ? groupName(id) : ctx.nameOf(id));
        const titleOf = id => (id === 'system' ? T('Hinweise') : isGroup(id) ? groupName(id) : ctx.title(id));
        /** unter dem Namen: woher er kommt und immer die Kurzkennung */
        const originOf = id => (id === 'system' ? '' : isGroup(id) ? T('Gruppe · {n} Mitglieder', { n: ((groups.get(id) || {}).members || []).length }) : (ctx.fromVrc(id) ? T('laut VRChat') + ' · ' : '') + ctx.idShort(id));
        const preview = m => {
            if (!m) return T('Noch keine Nachrichten');
            if (m.deleted) return T('Nachricht gelöscht');
            if (m.sys) return T('Hinweis');
            const t = safeText(m.text) || (m.img ? T('Bild') : m.voice ? T('Sprachnachricht') : '');
            return (m.me ? T('Du') + ': ' : m.from ? ctx.nameOf(m.from) + ': ' : '') + t.replace(/\s+/g, ' ').slice(0, 80);
        };
        function renderList(all) {
            const shown = all.filter(c => !query || titleOf(c.id).toLowerCase().includes(query) || c.id.includes(query) || c.text.some(t => t.includes(query)));
            const sig = JSON.stringify([current, query, shown.map(c => [c.id, titleOf(c.id), originOf(c.id), ctx.blocks.has(c.id), c.last && c.last.at, preview(c.last), c.unread, !!(groups.get(c.id) || {}).invite])]);
            if (sig === sigList) return;
            sigList = sig;
            // Zeilen bleiben dieselben Elemente, nur Inhalt und Reihenfolge ändern sich: sonst ginge ein Klick oder der Fokus beim Neuzeichnen verloren
            const rows = new Map(Array.from(listBox.querySelectorAll('.gc-row')).map(x => [x.dataset.id, x])), want = [];
            if (!shown.length) want.push(h('li', { class: 'gc-empty' }, query ? T('Nichts gefunden.') : T('Noch keine Unterhaltung. Starte eine mit „Neue Unterhaltung“.')));
            for (const c of shown) {
                const b = rows.get(c.id) || h('button', { type: 'button', class: 'gc-row', 'data-id': c.id, onclick: () => open(c.id, true) });
                if (!b.parentElement) h('li', {}, b);
                b.classList.toggle('on', c.id === current);
                if (c.id === current) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current');
                clear(b).append(...[
                    h('span', { class: 'gc-row-top' }, h('bdi', { class: 'gc-row-name' }, titleOf(c.id)), h('span', { class: 'gc-row-time' }, c.last ? K.short(c.last.at) : '')),
                    c.id === 'system' ? null : h('span', { class: 'gc-row-origin' }, originOf(c.id) + (ctx.blocks.has(c.id) ? ' · ' + T('blockiert') : '')),
                    h('span', { class: 'gc-row-bottom' }, h('bdi', { class: 'gc-row-last' }, (groups.get(c.id) || {}).invite ? T('Einladung') : preview(c.last)),
                        c.unread ? h('span', { class: 'gc-badge' }, String(c.unread), h('span', { class: 'gc-sr' }, ' ' + T('ungelesen'))) : null)].filter(Boolean));
                want.push(b.parentElement);
            }
            for (const li of Array.from(listBox.children)) if (!want.includes(li)) li.remove();
            const focused = document.activeElement;
            want.forEach((li, i) => { if (listBox.children[i] !== li) listBox.insertBefore(li, listBox.children[i] || null); });
            if (focused && focused !== document.activeElement && focused.isConnected) focused.focus();
        }
        listBox.addEventListener('keydown', e => {
            if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
            const rows = Array.from(listBox.querySelectorAll('.gc-row')), i = rows.indexOf(document.activeElement);
            if (i < 0) return;
            e.preventDefault();
            const next = rows[Math.max(0, Math.min(rows.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))];
            next.focus();
        });

        // ------------------------------------------------------------ Neue Unterhaltung
        function parsePerson(text) {
            const s = String(text).trim().toLowerCase(), url = s.match(/\/user\/(usr_[0-9a-f-]{36}|[0-9a-z]{10})(?![0-9a-z-])/);
            if (url) return url[1];
            // alte 10-stellige Kennungen nur aus einem Profil-Link: sonst gälte jedes Wort mit zehn Buchstaben als Kennung
            return PERSON.test(s) && /^(usr_|gn_)/.test(s) ? s : '';
        }
        function newChat() {
            const who = h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false', maxlength: '200' }), name = h('input', { type: 'text', autocomplete: 'off', maxlength: '40' });
            const err = h('p', { class: 'gc-error', role: 'alert' });
            K.dialog({
                title: T('Neue Unterhaltung'),
                body: [K.field(T('VRChat-ID oder Profil-Link'), who, T('Beispiel: usr_… (steht im Profil auf der VRChat-Webseite in der Adresse)')), K.field(T('Name für dich (freiwillig)'), name, T('Nur du siehst diesen Namen.')), err],
                actions: [{ label: T('Abbrechen'), value: null }, {
                    label: T('Öffnen'), primary: true, run: async () => {
                        const id = parsePerson(who.value);
                        if (!id) { err.textContent = T('Das ist keine gültige VRChat-ID.'); return false; }
                        if (id === ctx.me) { err.textContent = T('Das bist du selbst.'); return false; }
                        try { await chat.learn(id); }
                        catch (e) { err.textContent = T(e.message); return false; }
                        if (safeName(name.value)) await ctx.setName(id, safeName(name.value));
                        root.setTimeout(() => open(id, true), 0);
                        return true;
                    },
                }],
            });
        }
        function rename(id) {
            const name = h('input', { type: 'text', maxlength: '40', value: ctx.prefs.names[id] || '', autocomplete: 'off' });
            K.dialog({
                title: T('Name ändern'), body: [K.field(T('Name für dich (freiwillig)'), name, T('Nur du siehst diesen Namen.')), h('p', { class: 'gc-url' }, id)],
                actions: [{ label: T('Abbrechen'), value: null }, { label: T('Speichern'), primary: true, run: async () => { await ctx.setName(id, safeName(name.value)); sigList = sigMsgs = sigBanner = ''; el = null; await open(id, false); return true; } }],
            });
        }

        // ------------------------------------------------------------ Unterhaltung
        async function open(id, focus) {
            if (id !== current) { flushDraft(); stopTyping(); media.release(); current = id; reply = editing = null; el = null; sigMsgs = sigBanner = ''; }
            else if (el && !focus) return refresh();
            wrap.classList.toggle('has-conv', !!id);
            if (isGroup(id) && chat.groups) { const g = await chat.groups.info(id.slice(2)); if (g) groups.set(id, g); else { back(); return; } }
            if (!el) build(id);
            await loadDraft(id);
            sigList = '';
            await refresh();
            if (focus && el) (el.input || el.title).focus();
            markSeen();
            lookAgain(id);
        }
        /** Beim Öffnen nach den Geräten beider Seiten sehen (nur wenn schon verglichen): sonst bliebe das Schild nach einem neuen Gerät grün */
        async function lookAgain(id) {
            if (id === 'system' || isGroup(id) || !(await store.module.get(markKey(id)).catch(() => null))) return;
            try { await chat.safety(id); } catch (e) { return; }
            await refresh();
        }
        function build(id) {
            clear(convPane);
            const title = h('h2', { tabindex: '-1' }, h('bdi', {}, titleOf(id)));
            const blocked = ctx.blocks.has(id), group = isGroup(id) ? groups.get(id) : null, shield = iconButton('nummer', T('Sicherheitsnummer vergleichen'), () => safety(id), { 'data-state': 'nummer' });
            const msgs = h('div', { class: 'gc-msgs', tabindex: '-1' }), banners = h('div', { class: 'gc-banners' });
            const head = h('header', { class: 'gc-conv-head' },
                iconButton('zurueck', T('Zurück zur Liste'), back, { class: 'gc-iconbtn gc-back' }),
                h('div', { class: 'gc-conv-title' }, title, id === 'system' ? null
                    : group ? h('button', { type: 'button', class: 'gc-id gc-idbtn', title: T('Mitglieder anzeigen'), onclick: () => gui.info(group.id) }, originOf(id))
                    : h('button', { type: 'button', class: 'gc-id gc-idbtn', title: T('Ganze Kennung anzeigen'), onclick: () => K.info(T('Kennung'), [id, originOf(id)]) }, originOf(id))),
                group ? [iconButton('gruppe', T('Mitglieder und Gruppe'), () => gui.info(group.id)), iconButton('warn', T('Nachrichten melden'), () => reportWho(id))]
                    : id === 'system' ? null : [shield, iconButton('bearbeiten', T('Name ändern'), () => rename(id)), iconButton('warn', T('Nachrichten melden'), () => report(id)),
                    iconButton('gc-blockiert', blocked ? T('Blockierung aufheben') : T('Person blockieren'), () => block(id, !blocked), { 'aria-pressed': String(blocked) })]);
            const typing = h('p', { class: 'gc-typing', role: 'status', 'aria-live': 'polite' });
            el = { id, title, msgs, banners, typing, shield, blocked, group, input: null, send: null, ctxBar: null, count: null, picker: null };
            convPane.append(head, banners, msgs);
            if (group && group.invite) return;   // Einladung: erst ansehen, dann schreiben (renderMessages zeigt die Auswahl)
            if (id !== 'system') convPane.append(typing);
            if (group && group.left) convPane.append(h('div', { class: 'gc-composer gc-blocked' }, h('p', {}, T('Du bist nicht mehr in dieser Gruppe.')), button(T('Aus der Liste entfernen'), () => gui.forget(group.id))));
            else if (id !== 'system') convPane.append(blocked ? h('div', { class: 'gc-composer gc-blocked' }, h('p', {}, T('Du hast diese Person blockiert. Ihr könnt euch nicht schreiben.')), button(T('Blockierung aufheben'), () => block(id, false))) : composer(id));
        }
        // ------------------------------------------------------------ Melden (auch in blockierter Unterhaltung)
        async function report(id, given, inGroup) {
            const list = given || (await store.history(id)).filter(reportable).slice(-REPORT_SHOWN);
            if (!list.length) { K.info(T('Nachrichten melden'), [T('Hier gibt es nichts, was du melden kannst.')]); return; }
            reportPick(id, list, { picked: new Set(), reason: '', note: '', group: !!inGroup });
        }
        const who = (id, m) => (m.me ? T('Du') : nameOf(m.from || id));
        /** Bilder und Sprachnachrichten gehen nie mit: nur der Platzhalter (den setzt der Server selbst) und der geschriebene Text dazu */
        const kindOf = m => (m.img ? 'img' : m.voice ? 'voice' : '');
        const reportable = m => !m.sys && !m.deleted && !!(kindOf(m) || reportText(m));
        const mediaText = m => (kindOf(m) === 'img' ? T('[Bild, nicht übertragen]') : T('[Sprachnachricht, nicht übertragen]')) + (reportText(m) ? '\n' + T('Text dazu: {text}', { text: reportText(m) }) : '');
        const shownText = m => (kindOf(m) ? mediaText(m) : reportText(m));
        /** in Gruppen meldet man eine Person: zuerst wählen, dann wie im Einzelchat (nur ihre und die eigenen Nachrichten) */
        async function reportWho(conv) {
            const list = await store.history(conv), people = Array.from(new Set(list.filter(m => reportable(m) && !m.me && m.from).map(m => m.from)));
            if (!people.length) { K.info(T('Nachrichten melden'), [T('Hier gibt es nichts, was du melden kannst.')]); return; }
            K.dialog({
                title: T('Wen meldest du?'), focusTitle: true,
                body: [h('div', { class: 'gc-menu' }, people.map(u => button(nameOf(u), () => { K.closeDialog(null); report(u, list.filter(m => reportable(m) && (m.me || m.from === u)).slice(-REPORT_SHOWN), true); })))],
                actions: [{ label: T('Abbrechen'), value: null }],
            });
        }
        function reportPick(id, list, s) {
            const err = h('p', { class: 'gc-error', role: 'alert' });
            const rows = h('ul', { class: 'gc-pick', 'aria-label': T('Nachrichten auswählen') }, list.map(m => {
                const c = K.check(h('span', {}, h('span', { class: 'gc-hint' }, who(id, m) + ' · ' + K.dateTime(m.at)), h('bdi', { class: 'gc-pick-text' }, shownText(m).slice(0, 200))), s.picked.has(m.id), on => {
                    err.textContent = '';
                    if (!on) { s.picked.delete(m.id); return; }
                    if (s.picked.size < REPORT_MAX) { s.picked.add(m.id); return; }
                    c.querySelector('input').checked = false;
                    err.textContent = T('Höchstens {n} Nachrichten je Meldung.', { n: REPORT_MAX });
                });
                return h('li', {}, c);
            }));
            const reason = h('select', { onchange: e => { s.reason = e.target.value; } }, h('option', { value: '' }, T('Bitte wählen')), REASONS().map(([v, l]) => h('option', { value: v }, l)));
            reason.value = s.reason;
            const note = h('textarea', { rows: '2', maxlength: String(REPORT_NOTE), value: s.note, oninput: e => { s.note = e.target.value; } });
            K.dialog({
                title: T('Nachrichten melden'), focusTitle: true,
                body: [h('p', {}, T('Wähle die Nachrichten aus, die das Team sehen soll (höchstens {n}). Bilder und Sprachnachrichten selbst werden nie gesendet – nur, dass es sie gab, und der geschriebene Text dazu.', { n: REPORT_MAX })), rows,
                    K.field(T('Grund'), reason), K.field(T('Kurzer Text dazu (freiwillig)'), note), err],
                actions: [{ label: T('Abbrechen'), value: null }, {
                    label: T('Weiter zur Vorschau'), primary: true, run: () => {
                        const chosen = list.filter(m => s.picked.has(m.id));
                        if (!chosen.some(m => !m.me)) { err.textContent = T('Wähle mindestens eine Nachricht der anderen Person aus.'); return false; }
                        if (!s.reason) { err.textContent = T('Bitte einen Grund wählen.'); return false; }
                        root.setTimeout(() => reportPreview(id, list, s, chosen), 0);
                        return true;
                    },
                }],
            });
            rows.scrollTop = rows.scrollHeight;   // die neuesten stehen unten
        }
        function reportPreview(id, list, s, chosen) {
            const msgs = chosen.map(m => Object.assign({ at: m.at, from: m.me ? 'me' : 'them', text: reportText(m) }, kindOf(m) ? { kind: kindOf(m) } : {}, s.group ? { group: true } : {})), note = safeText(s.note).replace(/\s+/g, ' ').trim();
            const err = h('p', { class: 'gc-error', role: 'alert' });
            K.dialog({
                title: T('Vorschau: Das wird gesendet'), focusTitle: true, alert: true,
                body: [h('p', { class: 'gc-warn' }, h('strong', {}, T('Diese Nachrichten gehen unverschlüsselt ans Team.'))),
                    h('p', {}, T('Gemeldet wird: {name}', { name: nameOf(id) })),
                    h('p', {}, T('Grund: {grund}', { grund: REASONS().find(r => r[0] === s.reason)[1] })),
                    note ? h('p', {}, T('Dein Text:'), ' ', h('bdi', {}, note)) : null,
                    h('ul', { class: 'gc-pick' }, chosen.map((m, i) => h('li', {}, h('p', { class: 'gc-hint' }, who(id, m) + ' · ' + K.dateTime(m.at)), h('p', { class: 'gc-text', dir: 'auto' }, shownText(chosen[i]))))),
                    s.reason === 'minor' ? h('p', { class: 'gc-warn' }, T('Speichere, verschicke und leite keine Bilder oder Bildschirmfotos weiter, die Minderjährige zeigen – auch nicht als Beweis. Bei akuter Gefahr wende dich an die Polizei.')) : null,
                    h('p', { class: 'gc-hint' }, T('Das Team sieht die Meldung als „nicht bestätigt“. Die gemeldete Person erfährt nichts davon. Schlüssel und der übrige Verlauf werden nicht gesendet.')), err],
                actions: [{ label: T('Zurück'), run: () => { root.setTimeout(() => reportPick(id, list, s), 0); return true; } }, { label: T('Abbrechen'), value: null }, {
                    label: T('An das Team senden'), primary: true, run: async () => {
                        err.textContent = '';
                        try { await ctx.net.call('report', { uid: id, reason: s.reason, note, msgs }); }
                        catch (e) { err.textContent = T(e.message); return false; }
                        root.setTimeout(() => reported(id), 0);
                        return true;
                    },
                }],
            });
        }
        function reported(id) {
            const blocked = ctx.blocks.has(id);
            K.dialog({
                title: T('Gemeldet'), focusTitle: true,
                body: [h('p', {}, T('Danke. Das Team sieht sich die Meldung an.')), blocked ? null : h('p', {}, T('Möchtest du diese Person auch blockieren? Dann könnt ihr euch nicht mehr schreiben.'))],
                actions: blocked ? [{ label: T('Schließen'), value: null }]
                    : [{ label: T('Nicht blockieren'), value: null }, { label: T('Person blockieren'), primary: true, run: () => { root.setTimeout(() => block(id, true), 0); return true; } }],
            });
        }
        async function block(id, on) {
            if (on && !(await K.confirm(T('{name} blockieren?', { name: nameOf(id) }), [T('Ihr könnt euch dann nicht mehr schreiben. Das gilt auch für GhostCommunity und die App. In den Einstellungen hebst du es wieder auf.')], T('Blockieren'), true))) return;
            try { await ctx.setBlock(id, on); } catch (e) { ctx.fail(e); return; }
            flushDraft();
            el = null; sigMsgs = sigBanner = sigList = '';
            await open(id, false);
            K.announce(on ? T('Blockiert.') : T('Blockierung aufgehoben.'));
        }
        function back() {
            const id = current;
            flushDraft(); stopTyping(); media.release(); current = ''; el = null; reply = editing = null; sigList = '';
            wrap.classList.remove('has-conv');
            clear(convPane);
            refresh().then(() => { const b = listBox.querySelector('[data-id="' + id + '"]'); (b || listPane.querySelector('h1')).focus(); });
        }
        convPane.addEventListener('keydown', e => {
            if (e.key !== 'Escape' || K.dialogOpen()) return;
            if (el && el.picker && !el.picker.hidden) { togglePicker(false); return; }
            if (reply || editing) { cancelContext(); return; }
            back();
        });

        function composer(id) {
            const input = h('textarea', { rows: '2', maxlength: String(TEXT_MAX), 'aria-label': T('Nachricht an {name}', { name: nameOf(id) }), placeholder: T('Nachricht schreiben …') });
            const count = h('span', { class: 'gc-count', 'aria-hidden': 'true' });
            const picker = h('div', { class: 'gc-picker', role: 'group', 'aria-label': T('Emoji einfügen'), hidden: true },
                EMOJI_PICK.map(x => h('button', { type: 'button', class: 'gc-emoji', onclick: () => insert(x) }, x)));
            const send = h('button', { type: 'submit', class: 'gc-iconbtn gc-send', 'aria-label': T('Senden'), title: T('Senden') }, icon('senden'));
            const ctxBar = h('div', { class: 'gc-ctx', hidden: true });
            const extra = media.composer();
            const form = h('form', { class: 'gc-composer', onsubmit: e => { e.preventDefault(); submit(); } },
                ctxBar, picker, extra.stop, extra.bar,
                h('div', { class: 'gc-compose-row' }, iconButton('reaktion', T('Emoji einfügen'), () => togglePicker(), { class: 'gc-iconbtn gc-emoji-btn', 'aria-expanded': 'false' }), extra.buttons, input, send),
                count);
            input.addEventListener('input', () => { updateCount(); saveDraftSoon(); typed(id, input.value); });
            input.addEventListener('keydown', e => {
                if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && !root.matchMedia('(pointer: coarse)').matches) { e.preventDefault(); submit(); }
            });
            Object.assign(el, { input, send, ctxBar, count, picker });
            return form;
        }
        function togglePicker(on) {
            const show = on === undefined ? el.picker.hidden : on;
            el.picker.hidden = !show;
            const b = convPane.querySelector('.gc-emoji-btn');
            b.setAttribute('aria-expanded', String(show));
            if (show) el.picker.querySelector('button').focus(); else b.focus();
        }
        function insert(x) {
            const i = el.input, a = i.selectionStart, b = i.selectionEnd;
            if (i.value.length + x.length > TEXT_MAX) return;
            i.setRangeText(x, a, b, 'end');
            togglePicker(false);
            i.focus();
            updateCount();
            saveDraftSoon();
        }
        function updateCount() {
            const n = el.input.value.length;
            el.count.textContent = n > TEXT_MAX - 500 ? T('{n} von {max} Zeichen', { n, max: TEXT_MAX }) : '';
        }
        // ------------------------------------------------------------ Entwurf
        const draftKey = id => 'draft:' + id;
        let dirtyDraft = null;
        function saveDraftSoon() {
            if (editing || !el || !el.input) return;
            dirtyDraft = { id: el.id, text: el.input.value };
            root.clearTimeout(draftTimer);
            draftTimer = root.setTimeout(flushDraft, 400);
        }
        function flushDraft() {
            root.clearTimeout(draftTimer);
            const d = dirtyDraft;
            dirtyDraft = null;
            if (!d) return;
            const p = d.text ? store.module.put(draftKey(d.id), d.text) : store.module.del(draftKey(d.id));
            p.catch(() => { /* gesperrt oder voll: nur der Entwurf fehlt */ });
        }
        async function loadDraft(id) {
            if (!el || !el.input || el.input.value || editing) return;
            const t = await store.module.get(draftKey(id)).catch(() => '');
            if (el && el.id === id && typeof t === 'string' && !el.input.value) { el.input.value = t; updateCount(); }
        }

        // ------------------------------------------------------------ Senden und Aktionen
        function renderContext() {
            const bar = clear(el.ctxBar), m = editing || reply;
            bar.hidden = !m;
            if (!m) return;
            bar.append(h('div', { class: 'gc-ctx-text' }, h('strong', {}, editing ? T('Nachricht bearbeiten') : T('Antwort auf')), h('bdi', {}, safeText(m.text).slice(0, 120) || preview(m))),
                iconButton('schliessen', editing ? T('Bearbeiten abbrechen') : T('Antwort abbrechen'), cancelContext));
        }
        function cancelContext() {
            const wasEdit = !!editing;
            reply = editing = null;
            renderContext();
            if (wasEdit) { el.input.value = ''; loadDraft(el.id); }
            updateCount();
            el.input.focus();
        }
        async function submit() {
            if (busy || !el) return;
            const id = el.id, value = el.input.value, text = value.trim(), r = reply, ed = editing;
            if (!text) return;
            busy = true;
            el.send.disabled = true;
            el.input.value = '';
            stopTyping();
            if (dirtyDraft && dirtyDraft.id === id) { root.clearTimeout(draftTimer); dirtyDraft = null; }   // sonst käme das Gesendete als Entwurf zurück
            togglePickerClose();
            const before = new Set((await store.history(id)).map(m => m.id));
            try {
                if (ed) await chat.edit(id, ed.id, text);
                else await chat.send(id, Object.assign({ text }, r ? { reply: { id: r.id, text: safeText(r.text).slice(0, 140), me: !!r.me } } : {}));
                reply = editing = null;
                const here = el && el.id === id && el.input;
                if (here) { renderContext(); el.count.textContent = ''; }
                // auch wenn inzwischen eine andere Unterhaltung offen ist
                if (!ed && !(here && el.input.value)) await store.module.del(draftKey(id)).catch(() => {});
                if (ed) await loadDraft(id);
            } catch (e) {
                // steht die Nachricht schon im Verlauf, nicht noch einmal anbieten (sonst doppelt)
                const stored = !ed && (await store.history(id).catch(() => [])).some(m => m.me && !before.has(m.id) && m.text === text);
                if (!stored) {
                    if (el && el.id === id && el.input) el.input.value = value + (el.input.value ? '\n' + el.input.value : '');
                    else if (!ed) await store.module.put(draftKey(id), value).catch(() => {});
                } else { await store.module.del(draftKey(id)).catch(() => {}); if (el && el.id === id && el.input) { reply = null; renderContext(); } }
                ctx.fail(e);
            } finally {
                busy = false;
                if (el && el.send) { el.send.disabled = false; el.input.focus(); }
                await refresh();
            }
        }
        // ------------------------------------------------------------ „schreibt gerade“
        let typingFor = '';
        function typed(id, value) {
            if (ctx.prefs.typing === false || isGroup(id) || ctx.blocks.has(id)) return;
            typingFor = value.trim() ? id : '';
            chat.typing(id, !!value.trim()).catch(() => {});
        }
        function stopTyping() {
            if (typingFor) chat.typing(typingFor, false).catch(() => {});
            typingFor = '';
        }
        /** von der Gegenseite: höchstens 6 s nach dem letzten Zeichen zeigen */
        function showTyping(person, on) {
            if (!el || el.id !== person || !el.typing || ctx.prefs.typing === false || ctx.blocks.has(person)) return;
            root.clearTimeout(typingTimer);
            const node = el.typing, text = on ? T('{name} schreibt …', { name: nameOf(person) }) : '';
            if (node.textContent !== text) node.textContent = text;
            if (on) typingTimer = root.setTimeout(() => { node.textContent = ''; }, TYPING_MS);
        }
        const togglePickerClose = () => { if (el.picker) { el.picker.hidden = true; const b = convPane.querySelector('.gc-emoji-btn'); if (b) b.setAttribute('aria-expanded', 'false'); } };
        const act = fn => async () => { try { await fn(); } catch (e) { ctx.fail(e); } await refresh(); };

        function startReply(m) { reply = m; editing = null; renderContext(); el.input.focus(); }
        function startEdit(m) {
            flushDraft();
            editing = m; reply = null;
            el.input.value = m.text;
            renderContext();
            updateCount();
            el.input.focus();
        }
        async function removeMsg(id, m) {
            if (!(await K.confirm(T('Nachricht löschen?'), [isGroup(id) ? T('Die Nachricht wird bei allen in der Gruppe ausgeblendet. Was schon gelesen wurde, ist bekannt.') : T('Die Nachricht wird bei dir und bei der anderen Person ausgeblendet. Was schon gelesen wurde, ist bekannt.')], T('Löschen'), true))) return;
            await act(() => chat.remove(id, m.id))();
            el && el.input.focus();
        }
        function actions(id, m) {
            const locked = ctx.blocks.has(id), mine = m.me;   // blockiert: nur Kopieren (alles andere ginge nicht hinaus)
            const items = [
                locked ? null : button(T('Antworten'), () => { K.closeDialog(null); startReply(m); }),
                m.text ? button(T('Kopieren'), () => { K.closeDialog(null); root.navigator.clipboard.writeText(safeText(m.text)).then(() => ctx.fail({ message: 'Kopiert. Andere Programme können die Zwischenablage lesen.' }), () => {}); }) : null,
                !locked && mine && m.text && !m.img && !m.voice ? button(T('Bearbeiten'), () => { K.closeDialog(null); startEdit(m); }) : null,
                !locked && mine ? button(T('Löschen'), () => { K.closeDialog(null); removeMsg(id, m); }, { class: 'danger' }) : null,
            ];
            const reacts = locked ? null : h('div', { class: 'gc-picker', role: 'group', 'aria-label': T('Reagieren') }, root.GChatCore.EMOJI.map(x => {
                const on = !!(m.reacts && (m.reacts[x] || []).includes('me'));
                return h('button', { type: 'button', class: 'gc-emoji' + (on ? ' on' : ''), 'aria-pressed': String(on), onclick: () => { K.closeDialog(null); act(() => chat.react(id, m.id, x, !on))(); } }, x);
            }));
            K.dialog({ title: T('Nachricht'), body: [h('p', { class: 'gc-quote' }, h('bdi', {}, safeText(m.text).slice(0, 200) || preview(m))), reacts, h('div', { class: 'gc-menu' }, items)], actions: [{ label: T('Schließen'), value: null }] });
        }

        // ------------------------------------------------------------ Zustände einer Sendung
        async function queue() {
            const out = await store.list('outbox'), redo = await store.list('redo'), all = new Map();
            const add = (mid, o) => { if (!mid) return; const c = all.get(mid) || { mid, at: o.at, to: '', conv: '', kind: o.kind, outbox: [], redo: [], failed: '' }; all.set(mid, c); return c; };
            for (const x of out) {
                const v = x.value, p = v.payload || {};
                if (p.t === 'hello') continue;
                const c = add(p.id, { at: p.at, kind: p.t });
                if (!c) continue;
                c.outbox.push(x.id); c.conv = c.conv || p.conv || ''; if (v.failed) c.failed = v.failed;
            }
            for (const x of redo) {
                if (x.value.late) continue;   // nur noch ein einzelnes Gerät: die Nachricht gilt als gesendet
                const p = x.value.payload || {}, c = add(p.id, { at: p.at, kind: p.t });
                if (!c) continue;
                c.redo.push(x.id); c.conv = c.conv || p.conv || '';
            }
            return all;
        }
        function stateOf(m, q) {
            if (m.unsent) return { code: 'maybe', text: T('vielleicht nicht angekommen') };
            const e = q.get(m.id);
            if (e) {
                if (e.failed === 'TRUST') return { code: 'wait', text: T('wartet auf deine Entscheidung'), drop: true };
                if (e.failed) return { code: 'failed', text: T('nicht gesendet'), drop: true };
                if (Date.now() - m.at > HUNG_MS) return { code: 'hung', text: T('Sendung hängt'), drop: true };
                return { code: 'sending', text: T('wird gesendet …') };
            }
            return m.read ? { code: 'read', text: T('gelesen') } : { code: 'sent', text: T('gesendet') };
        }
        async function drop(conv, e, m) {
            if (!(await K.confirm(T('Sendung verwerfen?'), [T('Sie wird nicht mehr gesendet. Ob schon etwas angekommen ist, ist nicht sicher.')], T('Verwerfen'), true))) return;
            await act(async () => {
                for (const id of e.outbox) await store.outboxDrop(id);
                await store.tx(async t => { for (const id of e.redo) t.del('redo', id); if (m) t.message(conv, Object.assign({}, m, { unsent: true })); });
                sigMsgs = '';
            })();
        }

        // ------------------------------------------------------------ Verlauf zeichnen
        const sysText = m => {
            if (m.kind === 'grp') return gui.lineText(m);
            let t = safeText(m.text).replace(/^\s*\u26A0\s*/, '');
            if (m.kind === 'lost') return T(t, { name: nameOf(m.from) }) + (m.n > 1 ? ' (' + m.n + '×)' : '');
            const a = t.match(/^Nachricht konnte nicht entschlüsselt werden \((.*)\)\.$/);
            if (a) return T('Nachricht konnte nicht entschlüsselt werden ({grund}).', { grund: T(a[1]) });
            const b = t.match(/^(\d+) Nachricht\(en\) aus der Zeit vor der Wiederherstellung sind hier nicht lesbar\. Neue Nachrichten kommen wieder an\.$/);
            if (b) return T('{n} Nachricht(en) aus der Zeit vor der Wiederherstellung sind hier nicht lesbar. Neue Nachrichten kommen wieder an.', { n: b[1] });
            return T(t) + (m.n > 1 ? ' (' + m.n + '×)' : '');
        };
        /** Zitat immer aus dem eigenen Verlauf: was mitgeschickt wurde, kann erfunden sein */
        function quote(id, m, byId) {
            const o = byId.get(m.reply.id);
            if (!o || o.sys) return h('p', { class: 'gc-quote' }, T('Zitat (nicht prüfbar)'));
            const who = o.me ? T('Du') : nameOf(o.from || id);
            return h('button', { type: 'button', class: 'gc-quote', onclick: () => jump(o.id), 'aria-label': T('Zur beantworteten Nachricht') }, h('strong', {}, h('bdi', {}, who)),
                h('bdi', {}, o.deleted ? T('Nachricht gelöscht') : safeText(o.text).slice(0, 140) || (o.img ? T('Bild') : o.voice ? T('Sprachnachricht') : preview(o))));
        }
        function message(id, m, q, byId) {
            if (m.sys) return h('div', { class: 'gc-sys' }, icon(m.kind ? 'geraete' : 'warn', 20), m.kind === 'rev' ? h('span', { class: 'gc-sr' }, T('Hinweis')) : null, h('span', {}, sysText(m)), h('span', { class: 'gc-time' }, K.short(m.at)));
            const who = m.me ? T('Du') : nameOf(m.from || id), st = m.me ? stateOf(m, q) : null;
            const body = [];
            if (isGroup(id) && !m.me) body.push(h('p', { class: 'gc-from' }, h('bdi', {}, who)));
            if (m.reply && !m.deleted) body.push(quote(id, m, byId));
            if (m.deleted) body.push(h('p', { class: 'gc-gone' }, T('Nachricht gelöscht')));
            else {
                if (m.hr) body.push(h('p', { class: 'gc-note-line' }, T('Herzfrequenz: {n}', { n: m.hr })));
                if (m.img || m.voice) body.push(media.bubble(m));
                if (m.text) body.push(h('p', { class: 'gc-text', dir: 'auto' }, K.linked(m.text, K.openLink)));
                if (m.unsure) body.push(h('p', { class: 'gc-missed' }, T('Absender nicht eindeutig: Der Schlüssel dieser Nachricht wurde auch unter einem anderen Namen geschickt.')));
                if (m.missed && m.missed.length) body.push(h('p', { class: 'gc-missed' }, T('Nicht erreicht: {namen}', { namen: m.missed.map(u => ctx.nameOf(u)).join(', ') })));
            }
            const chips = !m.deleted && m.reacts ? Object.entries(m.reacts).map(([x, list]) => {
                if (!root.GChatCore.EMOJI.includes(x) || !list.length) return null;
                const on = list.includes('me');
                return h('button', { type: 'button', class: 'gc-chip' + (on ? ' on' : ''), disabled: ctx.blocks.has(id), 'aria-pressed': String(on), 'aria-label': T('Reaktion {emoji}: {n}', { emoji: x, n: list.length }), onclick: act(() => chat.react(id, m.id, x, !on)) }, x + ' ' + list.length);
            }).filter(Boolean) : [];
            const e = m.me && q.get(m.id);
            return h('article', { class: 'gc-msg ' + (m.me ? 'me' : 'them') + (st ? ' st-' + st.code : ''), 'data-id': m.id, tabindex: '-1', 'aria-label': T('Nachricht von {name}, {zeit}', { name: who, zeit: K.dateTime(m.at) }) },
                body,
                chips.length ? h('div', { class: 'gc-chips' }, chips) : null,
                h('footer', {}, h('time', { datetime: new Date(m.at).toISOString() }, K.time(m.at)), m.edited ? h('span', {}, T('bearbeitet')) : null,
                    st ? h('span', { class: 'gc-state' }, st.text) : null,
                    st && st.drop && e ? button(T('Verwerfen'), () => drop(id, e, m), { class: 'small' }) : null,
                    m.deleted || (ctx.blocks.has(id) && !m.text) ? null : iconButton('mehr', T('Aktionen zu dieser Nachricht'), () => actions(id, m), { class: 'gc-iconbtn gc-more' })));
        }
        function jump(id) {
            const a = Array.from(el.msgs.children).find(x => x.dataset.id === id);
            if (!a) { K.announce(T('Die Nachricht ist hier nicht mehr da.')); return; }
            a.scrollIntoView({ block: 'center' });
            a.focus();
        }
        /** ungefragt in eine Gruppe geholt: nichts anzeigen und nichts senden, bis die Person entschieden hat */
        function invitation(id, g) {
            const admin = g.admin, sig = JSON.stringify(['invite', K.lang(), nameOf(admin), g.name]);
            if (sig === sigMsgs) return;
            sigMsgs = sig;
            clear(el.msgs).append(h('div', { class: 'gc-invite' },
                h('p', {}, T('{name} hat dich in die Gruppe „{gruppe}“ aufgenommen. Ihr hattet noch keinen Kontakt.', { name: ctx.nameOf(admin), gruppe: groupName(id) })),
                h('p', { class: 'gc-hint' }, T('Bis du sie ansiehst, wird nichts angezeigt und nichts von dir gesendet.')),
                h('div', { class: 'gc-actions' },
                    button(T('Ansehen'), act(async () => { await chat.groups.accept(g.id); el = null; sigMsgs = sigBanner = sigList = ''; await open(id, false); }), { class: 'primary' }),
                    button(T('Verlassen'), act(async () => { await chat.groups.leave(g.id); back(); })),
                    button(T('Blockieren'), act(async () => { if (!(await K.confirm(T('{name} blockieren?', { name: ctx.nameOf(admin) }), [T('Ihr könnt euch dann nicht mehr schreiben. Die Gruppe wird verlassen.')], T('Blockieren'), true))) return; await ctx.setBlock(admin, true); await chat.groups.leave(g.id); back(); }), { class: 'danger' }))));
        }
        async function renderMessages(id) {
            if (el.group && el.group.invite) { invitation(id, el.group); return; }
            const list = await store.history(id), q = await queue();
            media.keep(list);
            const late = e => e.conv === id && (e.failed || Date.now() - e.at > HUNG_MS);
            // „gelesen“ hängt still; die Meldung über ein entferntes Gerät bekommt eine eigene Zeile und lässt sich nicht verwerfen
            const stuck = Array.from(q.values()).filter(e => late(e) && ['react', 'edit', 'del'].includes(e.kind)), untold = Array.from(q.values()).some(e => late(e) && e.kind === 'devrev');
            const sig = JSON.stringify([K.lang(), nameOf(id), !!ctx.panic, list.map(m => (m.from ? nameOf(m.from) : '')), list, Array.from(q.values()).map(e => [e.mid, e.failed, Date.now() - e.at > HUNG_MS]), stuck.length, untold]);
            if (!el || el.id !== id || sig === sigMsgs) return;
            const first = !sigMsgs, box = el.msgs, atEnd = first || box.scrollHeight - box.scrollTop - box.clientHeight < 60, top = box.scrollTop;
            sigMsgs = sig;
            const focused = document.activeElement && box.contains(document.activeElement) ? document.activeElement : null;
            const fid = focused && (focused.closest('.gc-msg') || {}).dataset, keep = focused && { id: fid && fid.id, label: focused.getAttribute('aria-label') || focused.textContent };
            const nodes = [], byId = new Map(list.filter(m => !m.sys).map(m => [m.id, m]));
            // was sich nicht geändert hat, bleibt dasselbe Element: Klick, Fokus, Markierung und laufende Wiedergabe bleiben erhalten
            const old = new Map(Array.from(box.children).filter(x => x.gcKey).map(x => [x.gcKey, x]));
            const reuse = (key, sigOne, make) => {
                const have = old.get(key);
                if (have && have.gcSig === sigOne) return have;
                const node = make();
                node.gcKey = key;
                node.gcSig = sigOne;
                return node;
            };
            let lastDay = '';
            for (const m of list) {
                const d = K.day(m.at);
                if (d !== lastDay) { lastDay = d; nodes.push(reuse('day:' + d, d, () => h('h3', { class: 'gc-day' }, d))); }
                const e = m.me ? q.get(m.id) : null, quoted = m.reply && byId.get(m.reply.id);
                const sigOne = JSON.stringify([K.lang(), !!ctx.panic, ctx.blocks.has(id), m, m.sys ? sysText(m) : nameOf(m.from || id), (m.missed || []).map(u => ctx.nameOf(u)),
                    m.me && !m.sys ? stateOf(m, q) : null, e ? [e.outbox, e.redo] : null, quoted ? [quoted.text, !!quoted.deleted, quoted.from ? nameOf(quoted.from) : ''] : !!m.reply]);
                nodes.push(reuse('msg:' + m.id, sigOne, () => message(id, m, q, byId)));
            }
            if (!list.length) nodes.push(h('p', { class: 'gc-empty' }, T('Noch keine Nachrichten. Nachrichten sind von Gerät zu Gerät verschlüsselt.')));
            if (stuck.length) nodes.push(h('div', { class: 'gc-sys' }, icon('warn', 20), h('span', {}, T('Eine Änderung (Reaktion, Bearbeitung oder Löschung) hängt.')),
                button(T('Verwerfen'), async () => { for (const e of stuck) await drop(id, e, null); }, { class: 'small' })));
            if (untold) nodes.push(h('div', { class: 'gc-sys' }, icon('geraete', 20), h('span', {}, T('Die Meldung über ein entferntes Gerät ist noch nicht zugestellt. Es wird weiter versucht.'))));
            const want = new Set(nodes);
            for (const x of Array.from(box.childNodes)) if (!want.has(x)) box.removeChild(x);
            let at = box.firstChild;
            for (const x of nodes) if (x === at) at = at.nextSibling; else box.insertBefore(x, at);
            box.scrollTop = atEnd ? box.scrollHeight : top;
            if (keep && document.activeElement !== focused) {
                const a = keep.id && Array.from(box.querySelectorAll('.gc-msg')).find(x => x.dataset.id === keep.id);
                const target = a && Array.from(a.querySelectorAll('button')).find(x => (x.getAttribute('aria-label') || x.textContent) === keep.label);
                (target || a || box).focus();
            }
        }

        // ------------------------------------------------------------ Geräte-Hinweise der Gegenseite
        const devShort = d => d.slice(0, 4) + ' ' + d.slice(4, 8);
        function banner(id, n) {
            const dev = devShort(n.device), when = n.created ? K.dateTime(n.created * 1000) : '';
            const buttons = [];
            let text, why = null, warn = true;
            if (n.why === 'new') {
                text = T('{name} hat ein neues Gerät ({geraet}). Bis du es annimmst, wird nichts dorthin gesendet.', { name: nameOf(id), geraet: dev });
                if (n.held) text += ' ' + T('{n} Nachricht(en) davon sind zurückgehalten.', { n: n.held });
                why = T('Jemand könnte sich als diese Person ausgeben. Frag sie auf einem anderen Weg, ob sie gerade ein neues Gerät eingerichtet hat, oder vergleicht die Sicherheitsnummer.');
                buttons.push(button(T('Annehmen'), () => askAccept(id, n), { class: 'primary' }), button(T('Ablehnen'), act(() => chat.decide(id, n.device, false))));
            } else if (n.why === 'no') {
                text = T('Du hast ein Gerät abgelehnt ({geraet}). Von dort kommt nichts an.', { geraet: dev });
                buttons.push(button(T('Doch annehmen'), () => askAccept(id, n)));
            } else if (n.why === 'bad') {
                text = T('Die Schlüssel eines Geräts ({geraet}) passen nicht zusammen. Dorthin wird nichts gesendet.', { geraet: dev });
            } else if (n.why === 'nokey') {
                text = T('Für ein Gerät ({geraet}) gibt es gerade keine prüfbaren Schlüssel. Dorthin wird nichts gesendet.', { geraet: dev });
            } else {
                warn = false;
                text = n.why === 'cert' ? T('Ein bestätigtes Gerät ist dazugekommen ({geraet}). Die Sicherheitsnummer ist neu.', { geraet: dev }) : T('Ein neues Gerät ist dazugekommen ({geraet}). Die Sicherheitsnummer hat sich geändert.', { geraet: dev });
                buttons.push(button(T('Nummer vergleichen'), () => safety(id)), button(T('Verstanden'), act(() => chat.dismiss(id))));
            }
            return h('div', { class: 'gc-banner' + (warn ? ' warn' : ''), role: warn ? 'alert' : 'status' }, icon(warn ? 'warn' : 'geraete'),
                h('div', {}, h('p', {}, text), when ? h('p', { class: 'gc-hint' }, T('Gerät angemeldet: {zeit}', { zeit: when })) : null,
                    why ? h('details', {}, h('summary', {}, T('Was bedeutet das?')), h('p', {}, why)) : null, h('div', { class: 'gc-actions' }, buttons)));
        }
        function askAccept(id, n) {
            K.dialog({
                title: T('Neues Gerät annehmen?'), alert: true,
                body: [h('p', {}, T('Gerät {geraet} von {name}, angemeldet {zeit}.', { geraet: K.devNumber(n.device), name: nameOf(id), zeit: n.created ? K.dateTime(n.created * 1000) : T('unbekannt') })),
                    h('p', {}, T('Jemand könnte sich als diese Person ausgeben. Am sichersten vergleicht ihr zuerst die Sicherheitsnummer.'))],
                actions: [{ label: T('Nummer vergleichen'), primary: true, run: () => { root.setTimeout(() => safety(id), 0); return true; } },
                    { label: T('Ohne Vergleich annehmen'), run: async () => { await act(() => chat.decide(id, n.device, true))(); return true; } },
                    { label: T('Abbrechen'), value: false }],
            });
        }
        /** ein Satz je Grund, warum die Sicherheitsnummer neu ist ('' = neues Gerät, 'cert' = bestätigtes Gerät, 'rev' = entfernt) */
        const changedText = why => (why === 'rev' ? T('Ein Gerät wurde entfernt. Die Sicherheitsnummer ist neu.')
            : why === 'cert' ? T('Ein bestätigtes Gerät ist dazugekommen. Die Sicherheitsnummer ist neu.') : T('Ein neues Gerät ist dazugekommen. Die Sicherheitsnummer hat sich geändert.'));
        function changedBanner(id, info) {
            return h('div', { class: 'gc-banner' + (info.why === 'cert' ? '' : ' warn'), role: 'status' }, icon('geraete'),
                h('div', {}, h('p', {}, changedText(info.why)), h('div', { class: 'gc-actions' },
                    button(T('Neu vergleichen'), () => safety(id), { class: 'primary' }),
                    // nach einem Widerruf bleibt der Hinweis, bis die Nummer neu verglichen ist
                    info.why === 'rev' ? null : button(T('Verstanden'), act(() => chat.dismiss(id))))));
        }
        // Merker beim Bestätigen: genau diese eigenen und fremden Geräte-Kennungen. Kommt oder geht eines – oder fehlt der Merker (z. B. nach
        // einer Sicherung) –, gilt die Nummer hier nicht als bestätigt.
        const markKey = id => 'verified:' + id;
        const idList = a => Array.from(new Set(a)).sort().join(' ');
        async function devicesNow(id) {
            const st = await chat.status(), own = await store.get('info', ctx.me), their = await store.get('info', id);
            return { own: idList([st.device, ...((own && own.listed) || [])]), theirs: idList((their && their.listed) || []) };
        }
        async function sameDevices(id, now) {
            const mark = await store.module.get(markKey(id)).catch(() => null);
            return !!mark && mark.own === now.own && mark.theirs === now.theirs;
        }
        /** Schild im Kopf: grün nur, wenn verglichen UND seitdem nichts neu ist */
        async function renderShield(id, changed) {
            const pin = await store.get('pin', id), info = await store.get('info', id);
            const same = await sameDevices(id, await devicesNow(id));
            if (!el || el.id !== id) return;
            // nur die Geräte, die die Person heute hat: ein widerrufenes („abgelehnt“) zählt nicht mehr; nach einem Widerruf erst nach neuem Vergleich
            const listed = (info && info.listed) || [];
            const sure = !!(same && pin && pin.verified && !pin.renew && !changed && listed.length
                && listed.every(d => ((pin.dev || {})[d] || {}).st === 'ok' && !['bad', 'nokey'].includes((info.warn || {})[d])));
            const state = changed ? 'nummer-neu' : sure ? 'nummer-ok' : 'nummer';
            const label = changed ? T('Sicherheitsnummer vergleichen (neu)') : sure ? T('Sicherheitsnummer vergleichen (bestätigt)') : T('Sicherheitsnummer vergleichen');
            if (el.shield.dataset.state === state && el.shield.getAttribute('aria-label') === label) return;
            el.shield.setAttribute('aria-label', label);
            el.shield.title = label;
            if (el.shield.dataset.state !== state) {   // das Symbol nur ersetzen, wenn es ein anderes ist
                el.shield.dataset.state = state;
                clear(el.shield).append(icon(state));
            }
        }
        /** Name und Herkunft im Kopf nachziehen (der Name kann erst später oder geändert ankommen) */
        function renderHead(id) {
            // Mitgliedschaft geändert (verlassen, entfernt): Kopf und Eingabe neu bauen
            const g = isGroup(id) ? groups.get(id) : null;
            if (g && el.group && (!!g.left !== !!el.group.left || !!g.invite !== !!el.group.invite)) { el = null; sigMsgs = sigBanner = ''; build(id); }
            const name = titleOf(id), origin = originOf(id);
            const b = el.title.querySelector('bdi'), btn = el.title.parentElement.querySelector('.gc-idbtn');
            if (b.textContent !== name) b.textContent = name;
            if (btn && btn.textContent !== origin) btn.textContent = origin;
        }
        function groupBanner(id) {
            const g = groups.get(id), open2 = g && !g.invite ? g.pending : [];
            const sig = JSON.stringify([K.lang(), (open2 || []).map(u => ctx.nameOf(u))]);
            if (!el || el.id !== id || sig === sigBanner) return;
            sigBanner = sig;
            clear(el.banners).append(...(open2 && open2.length ? [h('div', { class: 'gc-banner warn', role: 'status' }, icon('warn'),
                h('div', {}, h('p', {}, T('Deine Änderung ist noch nicht allen mitgeteilt: {namen}. Es wird weiter versucht. Lass den Chat offen, bis alle es wissen.', { namen: open2.map(u => ctx.nameOf(u)).join(', ') }))))] : []));
        }
        async function renderBanners(id) {
            if (isGroup(id)) { groupBanner(id); return; }
            const all = id === 'system' ? [] : await chat.notices(id);
            const info = id === 'system' ? null : await store.get('info', id);
            const changed = info && info.changed ? { why: info.why || '' } : null;
            // die Zeilen je Gerät („dazugekommen“) stecken im Sammel-Hinweis
            const list = changed ? all.filter(n => n.why !== 'cert' && n.why !== 'added') : all;
            if (id !== 'system') await renderShield(id, !!changed);
            const was = id === 'system' ? '' : ctx.was(id);
            const sig = JSON.stringify([K.lang(), nameOf(id), list, changed, was]);
            if (!el || el.id !== id || sig === sigBanner) return;
            sigBanner = sig;
            // der Verlauf darf unter dem Finger nicht verrutschen: um die Höhe des Hinweises mitschieben
            const box = el.msgs, atEnd = box.scrollHeight - box.scrollTop - box.clientHeight < 60, top = box.scrollTop, h0 = el.banners.offsetHeight;
            const renamed = was ? h('div', { class: 'gc-banner', role: 'status' }, icon('warn'), h('div', {}, h('p', {}, T('Diese Person hieß bisher „{name}“.', { name: was })),
                h('div', { class: 'gc-actions' }, button(T('Verstanden'), act(async () => { await ctx.seenRename(id); sigBanner = ''; }))))) : null;
            clear(el.banners).append(...[renamed, changed ? changedBanner(id, changed) : null, ...list.map(n => banner(id, n))].filter(Boolean));
            box.scrollTop = atEnd ? box.scrollHeight : Math.max(0, top + el.banners.offsetHeight - h0);
        }
        async function safety(id) {
            let r, now;
            try { r = await chat.safety(id); now = { own: (await devicesNow(id)).own, theirs: idList(r.shown) }; } catch (e) { ctx.fail(e); return; }
            const groups = r.number ? r.number.replace(/\D/g, '').match(/.{1,5}/g) : [];
            const status = { ok: T('angenommen'), new: T('wartet auf deine Entscheidung'), no: T('abgelehnt'), bad: T('nicht verwendbar') };
            // „bestätigt“ nur, wenn verglichen, seitdem nichts neu und jedes Gerät angenommen ist
            const sure = !!(r.number && r.verified && !r.changed && r.devices.every(d => d.st === 'ok') && await sameDevices(id, now));
            const refused = id !== ctx.me && r.devices.some(d => d.st === 'no');   // noch gelistet: so lässt sich die Nummer nie bestätigen
            const body = [
                r.number ? h('p', {}, T('Vergleicht diese Nummer persönlich oder in einem Anruf. Ist sie bei euch beiden gleich, liest niemand heimlich mit.'))
                    : h('p', {}, r.wait ? T('Entscheide zuerst über deine eigenen neuen Geräte (Bereich „Geräte“).') : T('Es gibt gerade keine Nummer: Ein Gerät lässt sich nicht prüfen.')),
                r.changed ? h('p', { class: 'gc-warn' }, changedText(r.why)) : null,
                r.number ? h('p', { class: 'gc-safety', 'aria-label': groups.join(' ') }, groups.map(g => h('span', {}, g))) : null,
                sure ? h('p', { class: 'gc-ok' }, T('Du hast diese Nummer bestätigt.')) : refused ? h('p', { class: 'gc-warn' }, T('Du hast ein Gerät dieser Person abgelehnt. Erst wenn sie es entfernt, lässt sich die Nummer bestätigen.'))
                    : r.number && r.verified && !r.changed ? h('p', { class: 'gc-warn' }, T('Hier ist diese Nummer noch nicht bestätigt. Vergleicht sie noch einmal.'))
                    : r.number ? h('p', { class: 'gc-warn' }, T('Diese Nummer ist neu und noch nicht verglichen.')) : null,
                h('ul', { class: 'gc-devlist' }, r.devices.map(d => h('li', {}, devShort(d.device) + ' – ' + (status[d.st] || d.st)))),
            ];
            const acts = [{ label: T('Schließen'), value: null }];
            if (r.wait) acts.push({ label: T('Zu den Geräten'), primary: true, run: () => { root.setTimeout(() => ctx.go('devices'), 0); return true; } });
            if (sure) acts.push({ label: T('Häkchen entfernen'), run: async () => { await chat.verify(id, false); await store.module.del(markKey(id)); sigBanner = ''; await refresh(); return true; } });
            else if (r.number && !refused) acts.push({ label: T('Stimmt überein'), primary: true, run: async () => { try { await chat.verify(id, true, r.shown); await store.module.put(markKey(id), now); } catch (e) { ctx.fail(e); return false; } K.announce(T('Bestätigt.')); sigBanner = ''; await refresh(); return true; } });
            K.dialog({ title: T('Sicherheitsnummer'), body, actions: acts });
        }

        // ------------------------------------------------------------ Gelesen
        async function markSeen() {
            if (reading || !current || current === 'system' || document.hidden) return;
            const id = current;
            reading = true;
            try {
                if ((groups.get(id) || {}).invite) return;
                const unread = (await chat.unread())[id];
                const last = (await store.history(id)).filter(m => !m.me && !m.sys && !m.deleted).pop();
                // je neuester Nachricht nur einmal: sonst schriebe und fragte jeder Abruf, auch wenn das Senden gerade nicht geht
                if (unread || (last && seenUpTo[id] !== last.id)) {
                    if (last) seenUpTo[id] = last.id;
                    if (ctx.prefs.receipts && !isGroup(id)) await chat.sendRead(id); else if (unread) await chat.markRead(id);
                    if (unread) { sigList = ''; await refresh(); ctx.badge(); }
                }
            } catch (e) { /* „gelesen“ still: nie stören */ } finally { reading = false; }
        }

        let running = null, again = false;
        function refresh() {
            if (running) { again = true; return running; }
            running = (async () => {
                do {
                    again = false;
                    renderList(await conversations());
                    if (current && isGroup(current) && !groups.has(current)) back();
                    if (current && el) { renderHead(current); await renderBanners(current); await renderMessages(current); }
                } while (again);
            })().catch(e => { if (e && e.code !== 'locked') ctx.fail(e); }).finally(() => { running = null; });
            return running;
        }
        return {
            open, refresh, markSeen, back, newChat,
            current: () => current,
            flush: flushDraft,
            typing: showTyping,
            destroy: () => { flushDraft(); stopTyping(); media.release(); },
        };
    }
    root.GChatUIChat = { create, views };
}(window));
