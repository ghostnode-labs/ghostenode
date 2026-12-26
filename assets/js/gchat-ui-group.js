/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B9 – Fenster für private Gruppen: anlegen, Mitglieder ansehen und (nur wer sie erstellt hat) ändern, verlassen.
 * Vorher laden: gchat-ui-kit.js. ctx wie in gchat-ui.js. Verhalten wie VRC Nexus renderer/js/nexus-chat2.js (eigener Code GhostNode).
 */
(function (root) {
    'use strict';
    const K = root.GChatUIKit, { T, h, button, safeText } = K;
    const LINK = /^.*\/user\/(usr_[0-9a-f-]{36}|[0-9a-z]{10})(?![0-9a-z-]).*$/i;
    /** Kennungen oder Profil-Links, getrennt durch Leerzeichen, Komma, Strichpunkt oder Zeile */
    /** eine Angabe je Zeile (auch Komma): ID oder Profil-Link; was keines ist, geht unverändert weiter und wird dort genannt */
    const parseMembers = text => Array.from(new Set(String(text).split(/[\s,;]+/).filter(Boolean).map(x => x.replace(LINK, '$1').toLowerCase())));

    /** host: { open(conv), refresh(), back() } */
    function create(ctx, host) {
        const who = u => (u === ctx.me ? T('Du') : ctx.nameOf(u));
        const names = list => list.map(who).join(', ');
        /** Text einer Hinweiszeile in einer Gruppe */
        function lineText(m) {
            const by = m.from ? who(m.from) : '';
            const list = names(m.who || []);
            switch (m.act) {
                case 'created': return T('Gruppe erstellt.');
                case 'joined': return T('{name} hat dich zur Gruppe hinzugefügt.', { name: by });
                case 'added': return T('{namen} hinzugefügt.', { namen: list });
                case 'removed': return T('{namen} entfernt – neue Schlüssel.', { namen: list });
                case 'left': return T('{name} hat die Gruppe verlassen.', { name: list });
                case 'kicked': return T('Du wurdest aus der Gruppe entfernt.');
                case 'wait': return T('Nachrichten von {name} warten noch auf einen Schlüssel oder deine Entscheidung ({n}).', { name: by, n: m.n || 1 });
                case 'unknown': return T('Nachrichten aus einer unbekannten Gruppe warten ({n}). Sie erscheinen nach der nächsten Änderung oder dem Koppeln mit der App.', { n: m.n || 1 });
                case 'own': return T('Dein Gerät {geraet} bekommt gerade keine Nachrichten dieser Gruppe.', { geraet: String(m.device || '').slice(0, 4) + ' ' + String(m.device || '').slice(4, 8) });
                case 'lost': return T('Nachrichten von {name} ließen sich nicht lesen ({n}).', { name: by, n: m.n || 1 });
                default: return T('Hinweis');
            }
        }
        const missedNote = missed => (missed && missed.length ? T('Nicht erreicht: {namen}. Sie haben den Chat noch nicht eingerichtet oder du musst zuerst über ihr Gerät entscheiden.', { namen: names(missed) }) : '');

        async function newGroup() {
            const contacts = (await ctx.store.list('pin')).map(x => x.id).filter(id => id !== ctx.me && !ctx.blocks.has(id)), chosen = new Set();
            const name = h('input', { type: 'text', autocomplete: 'off', maxlength: '40' });
            const ids = h('textarea', { rows: '2', spellcheck: 'false' });
            const list = h('ul', { class: 'gc-pick', 'aria-label': T('Kontakte') }, contacts.map(id => h('li', {}, K.check(h('bdi', {}, ctx.title(id)), false, on => { if (on) chosen.add(id); else chosen.delete(id); }))));
            const err = h('p', { class: 'gc-error', role: 'alert' });
            K.dialog({
                title: T('Neue Gruppe'),
                body: [K.field(T('Gruppenname'), name), contacts.length ? list : null,
                    K.field(T('Weitere VRChat-IDs oder Profil-Links'), ids, T('Eine je Zeile. Höchstens 50 Mitglieder.')),
                    h('p', { class: 'gc-hint' }, T('Gruppen sind von Gerät zu Gerät verschlüsselt. Wird jemand entfernt, entstehen neue Schlüssel; ab dann liest die Person nichts Neues mit. Was sie schon hatte, behält sie.')), err],
                actions: [{ label: T('Abbrechen'), value: null }, {
                    label: T('Gruppe erstellen'), primary: true, run: async () => {
                        err.textContent = '';
                        try {
                            const r = await ctx.chat.groups.create(name.value, Array.from(chosen).concat(parseMembers(ids.value)));
                            root.setTimeout(async () => { await host.open('g:' + r.id); const note = missedNote(r.missed); if (note) K.info(T('Gruppe erstellt'), [note]); }, 0);
                        } catch (e) { err.textContent = T(e.message); return false; }
                        return true;
                    },
                }],
            });
        }

        async function leave(gid, name) {
            if (!(await K.confirm(T('Gruppe „{name}“ verlassen?', { name }), [T('Die anderen erfahren davon. Der Verlauf dieser Gruppe wird in diesem Browser gelöscht.')], T('Verlassen'), true))) return;
            try { await ctx.chat.groups.leave(gid); } catch (e) { ctx.fail(e); return; }
            host.back();
        }

        async function info(gid) {
            const g = await ctx.chat.groups.info(gid);
            if (!g) return;
            const admin = g.isAdmin && !g.left;
            const run = async (change, ok) => {
                try {
                    const r = await ctx.chat.groups.manage(gid, change);
                    K.closeDialog(null);
                    await host.refresh();
                    const note = missedNote(r.missed);
                    if (note) await K.info(T('Gespeichert'), [note]);
                    else K.announce(ok);
                } catch (e) { ctx.fail(e); }
            };
            const rows = g.members.map(u => h('li', { class: 'gc-member' }, h('span', {}, h('bdi', {}, who(u)), u === g.admin ? h('span', { class: 'gc-hint' }, ' · ' + T('hat die Gruppe erstellt')) : null),
                admin && u !== ctx.me ? button(T('Entfernen'), async () => { if (await K.confirm(T('{name} entfernen?', { name: who(u) }), [T('Danach gibt es neue Schlüssel.')], T('Entfernen'), true)) await run({ remove: [u] }, T('Entfernt.')); else info(gid); }, { class: 'small', 'aria-label': T('{name} entfernen', { name: who(u) }) }) : null));
            const name = h('input', { type: 'text', maxlength: '40', value: safeText(g.name), autocomplete: 'off' });
            const add = h('textarea', { rows: '2', spellcheck: 'false' });
            K.dialog({
                title: T('Mitglieder ({n})', { n: g.members.length }), focusTitle: true,
                body: [g.pending.length ? h('p', { class: 'gc-warn', role: 'status' }, T('Noch nicht allen mitgeteilt: {namen}', { namen: names(g.pending) }) + ' ' + T('Lass den Chat offen, bis alle es wissen.')) : null, h('ul', { class: 'gc-devlist' }, rows),
                    admin ? [K.field(T('Gruppenname'), name), K.field(T('Hinzufügen (VRChat-IDs oder Profil-Links)'), add),
                        h('div', { class: 'gc-actions' }, button(T('Speichern'), () => run({ name: name.value, add: parseMembers(add.value) }, T('Gespeichert.')), { class: 'primary' }))]
                        : h('p', { class: 'gc-hint' }, g.left ? T('Du bist nicht mehr in dieser Gruppe.') : T('Nur wer die Gruppe erstellt hat, kann Mitglieder ändern.')),
                    h('p', { class: 'gc-hint' }, T('Die Mitgliedsliste kennt nur, wer die Verwaltungs-Nachrichten bekommen hat. Nach dem Einrichten eines neuen Browsers erscheinen Gruppen erst nach dem Koppeln mit der App oder nach der nächsten Änderung.'))],
                actions: [{ label: T('Schließen'), value: null }, { label: g.left ? T('Aus der Liste entfernen') : T('Gruppe verlassen'), danger: true, run: () => { root.setTimeout(() => (g.left ? forget(gid) : leave(gid, g.name)), 0); return true; } }],
            });
        }
        async function forget(gid) {
            try { await ctx.chat.groups.leave(gid); } catch (e) { ctx.fail(e); return; }
            host.back();
        }

        return { newGroup, info, lineText, forget };
    }
    root.GChatUIGroup = { create, parseMembers };
}(window));
