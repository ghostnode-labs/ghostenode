/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B7 – Ansichten „Geräte“, „Sicherung“ und „Einstellungen“. Vorher laden: gchat-ui-kit.js, gchat-ui-setup.js.
 * ctx wie in gchat-ui.js. Jede Ansicht zeichnet beim Öffnen und nach eigenen Änderungen neu.
 */
(function (root) {
    'use strict';
    const K = root.GChatUIKit, S = root.GChatUISetup, { T, h, clear, icon, button, card, field, check, safeText } = K;

    const page = (title, ...cards) => h('div', { class: 'gc-page' }, h('h1', { tabindex: '-1', 'data-focus': '' }, title), h('div', { class: 'gc-grid' }, cards));
    const devShort = d => K.devNumber(d).slice(0, 9);
    const kind = d => (d.kind === 'web' ? T('Anderer Browser') : T('App'));

    // ---------------------------------------------------------------- Geräte
    async function devices(ctx, host) {
        const { chat, net, store } = ctx, st = await chat.status();
        await chat.ownDevices().catch(e => { if (!e.retry) ctx.fail(e); });
        const state = await net.call('state', {}), pin = (await store.get('pin', ctx.me)) || { dev: {} }, notices = await chat.notices(ctx.me);
        if (!host.isConnected) return;   // inzwischen anderswo: ein spätes Neuzeichnen darf nichts übernehmen
        const rows = (state.devices || []).slice().sort((a, b) => (b.device === st.device) - (a.device === st.device) || a.created - b.created);
        const redo = () => (host.isConnected ? devices(ctx, host) : null);
        const act = fn => async () => { try { await fn(); } catch (e) { fail(e); } await redo(); };
        const fail = e => {
            if (e.code === 'confirm') K.info(T('Bitte neu anmelden'), [T('Melde dich auf der Webseite neu an und öffne den Chat noch einmal. Danach lässt sich das Gerät entfernen.')]);
            else ctx.fail(e);
        };
        async function remove(d, self) {
            const text = self ? [T('Die Schlüssel dieses Browsers werden gelöscht. Dein Verlauf bleibt hier liegen, du kannst den Chat neu einrichten.')]
                : [T('Das Gerät bekommt danach keine Nachrichten mehr. Deine Kontakte erfahren davon.')];
            if (!(await K.confirm(self ? T('Diesen Browser entfernen?') : T('Gerät entfernen?'), text, T('Entfernen'), true))) return;
            try {
                const r = await chat.removeDevice(d.device);
                const notes = [];
                if (r.told === false) notes.push(T('Deine Kontakte konnten nicht benachrichtigt werden, bitte sag ihnen Bescheid.'));
                if (!r.gone) notes.push(T('Eine ältere App kann sich dort von selbst wieder anmelden.'), T('Melde auf der Webseite alle GhostID-Geräte ab, damit das nicht passiert.'));
                if (notes.length) await K.info(T('Gerät entfernt'), notes);
            } catch (e) { fail(e); }
            if (!self) await redo();
        }
        /** „Das bin ich“ nur nach Rückfrage; am sichersten nach dem Vergleich der Gerätenummer */
        const facts = d => T('{art}, Gerätenummer {nummer}, angemeldet {zeit}.', { art: kind(d), nummer: K.devNumber(d.device), zeit: K.dateTime(d.created * 1000) });
        function confirmOwn(d) {
            K.dialog({
                title: T('Wirklich dein Gerät?'), alert: true,
                body: [h('p', {}, facts(d)), h('p', {}, T('Es bekommt danach Kopien deiner Nachrichten.'))],
                actions: [{ label: T('Nummer vergleichen'), primary: true, run: () => { root.setTimeout(() => compare(d), 0); return true; } },
                    { label: T('Ohne Vergleich annehmen'), run: async () => { await act(() => chat.decide(ctx.me, d.device, true))(); return true; } },
                    { label: T('Abbrechen'), value: false }],
            });
        }
        function compare(d) {
            K.dialog({
                title: T('Gerätenummer vergleichen'), alert: true,
                body: [h('p', {}, T('Nimm das andere Gerät in die Hand und öffne dort die Geräteliste – in VRC Nexus: Chat → Geräte, im Browser: Geräte. Vergleiche nur mit der Zeile „Dieses Gerät“ bzw. „Dieser Browser“. In der App heißt die Nummer „Kennung“. Steht sie nur bei einem anderen Eintrag der Liste, ist das kein Beweis: Dann ist es nicht das Gerät in deiner Hand.')),
                    h('p', {}, T('Findest du dort keine Nummer, aktualisiere die App. Bist du unsicher, nimm es nicht an.')), h('p', { class: 'gc-code' }, K.devNumber(d.device))],
                actions: [{ label: T('Stimmt überein'), primary: true, run: async () => { await act(() => chat.decide(ctx.me, d.device, true))(); return true; } },
                    { label: T('Stimmt nicht'), run: () => { root.setTimeout(() => refuse(d), 0); return true; } },
                    { label: T('Abbrechen'), value: false }],
            });
        }
        /** nicht dein Gerät: ablehnen und gleich Entfernen und „überall abmelden“ anbieten */
        async function refuse(d) {
            await act(() => chat.decide(ctx.me, d.device, false))();
            K.dialog({
                title: T('Nicht dein Gerät'), alert: true,
                body: [h('p', {}, T('Jemand hat vielleicht Zugang zu deinem Konto. Entferne das Gerät, melde dich auf der Webseite überall ab und ändere dein Passwort.')),
                    h('p', {}, h('a', { class: 'gc-btn', href: ctx.privacy, target: '_blank', rel: 'noopener noreferrer' }, T('Überall abmelden')))],
                actions: [{ label: T('Gerät entfernen'), danger: true, run: () => { root.setTimeout(() => remove(d, false), 0); return true; } }, { label: T('Schließen'), value: null }],
            });
        }
        const list = h('ul', { class: 'gc-devlist' });
        for (const d of rows) {
            const self = d.device === st.device, p = pin.dev[d.device], pending = p && p.st === 'new' && !self;
            list.append(h('li', { class: 'gc-device' },
                h('div', { class: 'gc-device-head' }, icon('geraete'), h('div', {},
                    h('p', {}, h('strong', {}, self ? T('Dieser Browser') : kind(d))),
                    h('p', {}, T('Gerätenummer'), ' ', h('span', { class: 'gc-id' }, K.devNumber(d.device))),
                    h('p', { class: 'gc-hint' }, T('Angemeldet: {zeit}', { zeit: K.dateTime(d.created * 1000) }) + (d.last_seen ? ' · ' + T('zuletzt aktiv: {zeit}', { zeit: K.dateTime(d.last_seen * 1000) }) : '') + (d.shared ? ' · ' + T('geteiltes Gerät') : '')),
                    p && !self ? h('p', { class: p.st === 'ok' ? 'gc-ok' : 'gc-warn' }, p.st === 'ok' ? T('bestätigt') : p.st === 'new' ? T('wartet auf deine Entscheidung – es bekommt noch keine Kopien deiner Nachrichten') : T('abgelehnt')) : null)),
                h('div', { class: 'gc-actions' },
                    pending ? [button(T('Das bin ich'), () => confirmOwn(d), { class: 'primary' }), button(T('Das bin ich nicht'), () => refuse(d))] : null,
                    p && p.st === 'no' ? button(T('Doch annehmen'), () => confirmOwn(d)) : null,
                    button(self ? T('Diesen Browser entfernen') : T('Entfernen'), () => remove(d, self), { class: 'danger' }))));
        }
        const warn = notices.filter(n => n.why === 'bad' || n.why === 'nokey').map(n => h('div', { class: 'gc-banner warn', role: 'alert' }, icon('warn'),
            h('p', {}, T('Die Schlüssel eines Geräts ({geraet}) passen nicht zusammen. Dorthin wird nichts gesendet.', { geraet: devShort(n.device) }))));
        if (!host.isConnected) return;
        // eine laufende Kopplung behält ihr Feld (sonst bräche „Das bin ich“ sie ab); ein halb getippter Code bleibt stehen
        const running = ctx.getPair();
        const fresh = running && running.running() ? '' : ctx.takePairCode();
        if (fresh) ctx.pairDraft = fresh;   // ein Code aus der Adresse bleibt stehen, auch wenn die Ansicht neu gezeichnet wird
        const panel = running && running.running() ? running : S.canPair() ? S.pairPanel({
            store, chat, net, bk: ctx.bk, me: ctx.me, code: ctx.pairDraft, onInput: v => { ctx.pairDraft = v; }, shared: () => !!st.shared, onDone: ctx.paired,
        }) : null;
        ctx.setPair(panel);
        ctx.pendingDevices();
        clear(host).append(page(T('Geräte'),
            card('xl', T('Deine Geräte'), warn, list, h('p', { class: 'gc-hint' }, T('Jeder Browser ist ein eigenes Gerät mit eigenem Schlüssel.')),
                rows.some(d => d.kind !== 'web') ? h('p', { class: 'gc-hint' }, T('Um ein App-Gerät zu entfernen, melde dich vorher auf der Webseite neu an und öffne den Chat danach wieder.'), ' ', h('a', { href: ctx.home }, T('Zur Webseite'))) : null),
            panel ? card('xl', T('Mit der App koppeln'), S.accountLine(ctx.account, ctx.me), panel.el) : null,
            card('xl', T('Gerät verloren?'), h('p', {}, T('Entferne es oben. Melde dich außerdem auf der Webseite überall ab und lösche die Sicherung dieses Geräts.')), h('a', { class: 'gc-btn', href: ctx.home }, T('Zur Webseite')))));
    }

    // ---------------------------------------------------------------- Sicherung
    async function backup(ctx, host) {
        const { bk } = ctx, redo = () => backup(ctx, host);
        let trouble = null, result = null;
        const before = await bk.status();
        if (before.configured) {
            try { result = await bk.refresh(); } catch (e) { trouble = e; }
        }
        const s = await bk.status();
        let items = [];
        try { items = await bk.list(); } catch (e) { trouble = trouble || e; }
        const err = h('p', { class: 'gc-error', role: 'alert' });
        const run = fn => async () => { err.textContent = ''; try { await fn(); } catch (e) { if (e.retry) { await bk.refresh().catch(() => {}); } if (e.code !== 'aborted') err.textContent = T(e.message); return; } await redo(); };

        const damaged = trouble && (trouble.code === 'damaged' || trouble.code === 'local');
        const people = list => list.map(ctx.nameOf).join(', ');
        const conflicts = (result && result.conflicts && result.conflicts.length ? result.conflicts : (ctx.lastBackup && ctx.lastBackup.conflicts) || []);
        const recreate = run(async () => {
            if (!(await K.confirm(T('Sicherung ersetzen?'), [T('Die Fassung auf der Webseite wird durch den Stand dieses Browsers ersetzt.')], T('Ersetzen'), true))) throw Object.assign(new Error(''), { code: 'aborted' });
            await bk.refresh({ recreate: true, force: true });
        });

        const state = [];
        if (!s.configured) state.push(h('p', {}, T('Für diesen Browser gibt es keine Sicherung.')),
            h('p', {}, T('Für den jetzigen Schlüssel geht das nicht nachträglich. So richtest du eine Sicherung ein:')),
            h('ol', {}, h('li', {}, T('Unter „Geräte“ bei „Dieser Browser“ auf „Diesen Browser entfernen“.')),
                h('li', {}, T('Auf der Seite, die dann erscheint, „Sicherung anlegen“ angehakt lassen.')),
                h('li', {}, T('„Neu einrichten“ wählen und den Code aufschreiben.'))),
            h('p', { class: 'gc-hint' }, T('Dein Verlauf bleibt. Deine Kontakte sehen ein neues Gerät und eine neue Sicherheitsnummer.')));
        else {
            // Grün nur, wenn die Webseite gerade bestätigt hat, dass dieser Stand dort liegt
            const good = !damaged && !s.off && s.at > 0 && !!result && (result.state === 'current' || result.state === 'saved');
            state.push(h('p', { class: good ? 'gc-ok' : 'gc-warn' }, damaged ? T('Die Sicherung ist beschädigt.') : s.off === 'password' ? T('Das Passwort wurde anderswo geändert.')
                : s.off === 'deleted' ? T('Die Sicherung wurde auf der Webseite gelöscht.') : s.off ? T('Die Sicherung ist gerade angehalten.') : good ? T('Die Sicherung ist aktuell.')
                    : s.at > 0 ? T('Ob die Sicherung aktuell ist, lässt sich gerade nicht prüfen.') : T('Noch nicht gesichert.')),
                h('p', {}, T('Zuletzt gesichert: {zeit}', { zeit: s.at ? K.dateTime(s.at) : '–' }) + ' · ' + (s.kind === 'code' ? T('geschützt mit Code') : T('geschützt mit eigenem Passwort'))));
            if (s.trimmed && s.trimmed.length) state.push(h('p', { class: 'gc-hint' }, T('Die Sicherung wurde sehr groß: Einstellungen oder Merklisten werden nicht mitgesichert. Schlüssel und Vertrauen sind vollständig.')));
            if (trouble && !damaged) state.push(h('p', { class: 'gc-error' }, T(trouble.message)));
            if (damaged) state.push(h('p', {}, T(trouble.message)), button(T('Durch den Stand dieses Browsers ersetzen'), recreate, { class: 'primary' }));
            if (s.off === 'deleted') state.push(button(T('Sicherung neu anlegen'), run(() => bk.refresh({ recreate: true, force: true })), { class: 'primary' }));
            if (s.off === 'password') {
                const secret = h('input', { type: 'password', autocomplete: 'off', maxlength: '1000' });
                state.push(field(T('Neuer Code oder neues Passwort'), secret), h('div', { class: 'gc-actions' },
                    button(T('Verbinden'), run(async () => { const r = await bk.reconnect({ secret: secret.value }); ctx.lastBackup = r; }), { class: 'primary' }), button(T('Stattdessen ersetzen'), recreate)));
            }
        }
        if (conflicts.length) state.push(h('div', { class: 'gc-banner warn', role: 'status' }, icon('warn'),
            h('p', {}, T('Bei diesen Personen widersprachen sich zwei Stände. Es gilt der strengere: {namen}', { namen: people(conflicts) }))));

        const cards = [card('l', T('Zustand'), state, err)];
        if (s.configured && !s.off) {
            const oldIn = h('input', { type: 'password', autocomplete: 'off', maxlength: '1000' }), chooser = S.secretChooser([ctx.me]), bar = S.progressBar(), e2 = h('p', { class: 'gc-error', role: 'alert' });
            const change = button(T('Passwort ändern'), async () => {
                e2.textContent = '';
                if (!oldIn.value) { oldIn.focus(); return; }
                change.disabled = true;
                try {
                    const next = await chooser.take();
                    if (!next) return;
                    bar.start(T('Sicherung wird neu verschlüsselt …'));
                    const r = await bk.changePassword({ oldSecret: oldIn.value, newSecret: next.secret, kind: next.kind, names: [ctx.me], progress: bar.step });
                    ctx.lastBackup = r; oldIn.value = ''; chooser.wipe();
                    await K.info(T('Passwort geändert'), [T('Das neue Passwort gilt. Das alte öffnet noch bis zu 14 Tage lang Kopien auf dem Server. Glaubst du, dass es jemand kennt, richte den Chat neu ein.')]);
                    await redo();
                } catch (e) {
                    if (e.retry) { const r = await bk.refresh().catch(() => null); e2.textContent = r && r.passwordChanged ? T('Das neue Passwort gilt.') : T('Die Antwort ging verloren. Es gilt weiter das alte Passwort.'); }
                    else e2.textContent = T(e.message);
                } finally { change.disabled = false; bar.stop(); }
            });
            cards.push(card('m', T('Passwort ändern'), field(T('Bisheriger Code oder Passwort'), oldIn), chooser.el, change, bar.el, e2));
            const probeIn = h('input', { type: 'password', autocomplete: 'off', maxlength: '1000' }), pbar = S.progressBar(), e3 = h('p', { class: 'gc-hint', role: 'status' });
            const probe = button(T('Sicherung prüfen'), async () => {
                if (!probeIn.value) { probeIn.focus(); return; }
                probe.disabled = true; e3.textContent = '';
                pbar.start(T('Sicherung wird geöffnet …'));
                try {
                    const st = await ctx.chat.status(), a = await bk.probe({ device: st.device, secret: probeIn.value, progress: pbar.step });
                    probeIn.value = '';
                    e3.textContent = T('In Ordnung. Stand vom {zeit}, {personen} Kontakte.', { zeit: K.dateTime(a.at), personen: a.pins });
                } catch (e) { e3.textContent = T(e.message); }
                finally { probe.disabled = false; pbar.stop(); }
            });
            cards.push(card('m', T('Sicherung prüfen'), h('p', { class: 'gc-hint' }, T('Probiert nur, ob Code oder Passwort passen. Nichts wird verändert.')), field(T('Code oder Passwort'), probeIn), probe, pbar.el, e3));
        }
        if (s.configured) cards.push(card('s', T('Sicherung löschen'), h('p', {}, T('Geht jederzeit. Der Chat auf diesem Gerät läuft weiter.')),
            button(T('Sicherung löschen'), run(async () => {
                if (!(await K.confirm(T('Sicherung löschen?'), [T('Danach lässt sich dieses Gerät nicht mehr wiederherstellen.')], T('Löschen'), true))) throw Object.assign(new Error(''), { code: 'aborted' });
                await bk.remove({ device: (await ctx.chat.status()).device });
            }), { class: 'danger' })));
        const mine = (await ctx.chat.status()).device, others = items.filter(b => b.device !== mine);
        if (others.length) cards.push(card('xl', T('Weitere Sicherungen'), S.restoreList(others, {
            bk, deleteOnly: true, onChanged: redo,
        })));
        clear(host).append(page(T('Sicherung'), ...cards));
    }

    // ---------------------------------------------------------------- Einstellungen
    async function settings(ctx, host) {
        await ctx.loadBlocks().catch(e => ctx.fail(e));
        const blocked = h('ul', { class: 'gc-devlist' });
        for (const [id, server] of ctx.blocks) {
            blocked.append(h('li', {}, h('p', {}, h('bdi', {}, ctx.prefs.names[id] ? ctx.title(id) : server || ctx.title(id)), ' ', h('span', { class: 'gc-id' }, (!ctx.prefs.names[id] && server ? T('laut VRChat') + ' · ' : '') + ctx.idShort(id))),
                button(T('Blockierung aufheben'), async () => { try { await ctx.setBlock(id, false); } catch (e) { ctx.fail(e); return; } K.announce(T('Blockierung aufgehoben.')); if (host.isConnected) await settings(ctx, host); })));
        }
        const lang = h('select', { onchange: e => { K.setLang(e.target.value); ctx.rebuild('settings'); } },
            Object.entries(K.LANGS).map(([k, v]) => h('option', { value: k, selected: k === K.lang() }, v[0])));
        const st = await ctx.chat.status();
        clear(host).append(page(T('Einstellungen'),
            card('m', T('Aussehen'), field(T('Sprache'), lang),
                check(T('Helles Thema „Warm“'), K.theme() === 'warm', on => K.setTheme(on ? 'warm' : 'ghostnode'))),
            card('m', T('Privatsphäre'),
                check(T('Lesebestätigungen senden'), ctx.prefs.receipts, on => { ctx.prefs.receipts = on; ctx.savePrefs(); }, T('Die andere Person sieht dann, dass du gelesen hast.')),
                check(T('„… schreibt gerade“ zeigen'), ctx.prefs.typing !== false, on => { ctx.prefs.typing = on; ctx.savePrefs(); }, T('Gilt für beide Richtungen. Der Server sieht dabei, wer wem gerade schreibt. Die App zeigt das noch nicht.')),
                button(T('Verlauf vor dem Löschen schützen'), async () => { const ok = await root.GChatStore.persist(); K.info(T('Speicher'), [ok ? T('Der Browser behält die Daten.') : T('Der Browser hat abgelehnt. Mit einer Sicherung bist du trotzdem geschützt.')]); })),
            card('m', T('Sperren und abmelden'),
                h('p', {}, T('Sperren blendet die Nachrichten in allen Tabs aus. Abmelden beendet auch die Anmeldung auf dieser Adresse.')),
                h('div', { class: 'gc-actions' }, button(T('Chat sperren'), ctx.lock), button(T('Abmelden'), ctx.signOut)),
                st.shared ? h('p', { class: 'gc-warn' }, T('Geteiltes Gerät: Beim Abmelden wird alles hier gelöscht.')) : null),
            card('m', T('Blockierte Personen'), ctx.blocks.size ? blocked : h('p', {}, T('Du hast niemanden blockiert.'))),
            card('m', T('Alles auf diesem Gerät löschen'), h('p', {}, T('Schlüssel, Verlauf und Vertrauensliste in diesem Browser werden gelöscht. Die Sicherung auf der Webseite bleibt.')),
                button(T('Alles löschen'), ctx.wipeAll, { class: 'danger' }))));
    }

    root.GChatUIManage = { devices, backup, settings };
}(window));
