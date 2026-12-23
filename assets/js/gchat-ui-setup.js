/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B7 – Einrichten, Wiederherstellen, „Gerät entfernt“ und Sperrbildschirm; dazu die Wahl des Sicherungs-Geheimnisses
 * (auch für „Passwort ändern“). Vorher laden: gchat-ui-kit.js. Die Kopplung mit der App (window.GChatPair, gchat-pair.js) zeigt pairPanel.
 */
(function (root) {
    'use strict';
    const K = root.GChatUIKit, { T, h, clear, icon, logo, button, card, field, check, safeText } = K;

    /** Was dieser Browser braucht → null oder der Satz, der angezeigt wird */
    async function browserProblem() {
        const bad = () => T('Dieser Browser ist zu alt für den verschlüsselten Chat (nötig: Chrome/Edge 137, Firefox 130, Safari 17).');
        if (!root.isSecureContext) return T('Der Chat braucht eine sichere Verbindung (https).');
        if (!root.indexedDB) return T('Dieser Browser kann nichts speichern. Erlaube Website-Daten oder nimm ein normales Fenster.');
        if (!root.navigator.locks || typeof root.Worker !== 'function' || !root.crypto || !root.crypto.subtle) return bad();
        try { await root.GcE2ECore.supported(); } catch (e) { return bad(); }
        return null;
    }

    const progressBar = () => {
        const bar = h('progress', { max: '1', value: '0', 'aria-label': T('Fortschritt') }), label = h('p', { class: 'gc-hint', role: 'status' });
        const box = h('div', { class: 'gc-progress', hidden: true }, label, bar);
        return {
            el: box,
            start(text) { box.hidden = false; label.textContent = text; bar.value = 0; },
            step(f, stage) { bar.value = Math.max(0, Math.min(1, Number(f) || 0)); if (stage === 'devices') label.textContent = T('Geräte werden geprüft …'); },
            stop() { box.hidden = true; },
        };
    };

    /** Wahl „Code erzeugen“ (vorgewählt) oder eigenes Passwort → { el, take() → { secret, kind } | null } */
    function secretChooser(names) {
        const name = K.newId('kind');
        const radio = (value, label, on) => h('label', {}, h('input', { type: 'radio', name, value, checked: on, onchange: () => show(value) }), h('span', {}, label));
        const p1 = h('input', { type: 'password', autocomplete: 'new-password', maxlength: '1000' }), p2 = h('input', { type: 'password', autocomplete: 'new-password', maxlength: '1000' });
        const problems = h('ul', { class: 'gc-error', role: 'status' });
        const own = h('div', { hidden: true },
            field(T('Neues Passwort'), p1, T('Mindestens 14 Zeichen. Nimm nicht dein GhostID-Passwort. Am besten drei Wörter, die nichts miteinander zu tun haben.')),
            field(T('Passwort wiederholen'), p2), problems);
        let kind = 'code';
        const show = v => { kind = v; own.hidden = v !== 'password'; };
        const lint = () => {
            clear(problems);
            if (!p1.value) return false;
            const r = root.GChatBackup.checkPassword(p1.value, { names });
            problems.append(...r.problems.map(x => h('li', {}, T(x))));
            return r.ok;
        };
        p1.addEventListener('input', lint);
        const el = h('fieldset', { class: 'gc-fieldset' }, h('legend', {}, T('Womit soll die Sicherung geschützt sein?')),
            h('div', { class: 'gc-check' }, radio('code', T('Code erzeugen (empfohlen)'), true)), h('div', { class: 'gc-check' }, radio('password', T('Eigenes Passwort'), false)), own);
        async function take() {
            if (kind === 'password') {
                if (!lint()) { p1.focus(); return null; }
                if (p1.value !== p2.value) { clear(problems).append(h('li', {}, T('Die Passwörter sind nicht gleich.'))); p2.focus(); return null; }
                return { secret: p1.value, kind };
            }
            const code = root.GChatBackup.generateCode();
            const input = h('input', { type: 'text', autocomplete: 'off', autocapitalize: 'characters', spellcheck: 'false', maxlength: '6', 'data-first': '' }), err = h('p', { class: 'gc-error', role: 'alert' });
            const ok = await K.dialog({
                title: T('Dein Sicherungs-Code'), alert: true,
                body: [h('p', {}, T('Schreib den Code auf oder speichere ihn in einem Passwort-Programm. Wir können ihn nicht zurücksetzen, denn wir kennen ihn nicht.')),
                    h('p', { class: 'gc-code' }, code), button(T('Code kopieren'), () => root.navigator.clipboard.writeText(code).then(() => K.announce(T('Kopiert. Andere Programme können die Zwischenablage lesen.')), () => {})),
                    h('p', { class: 'gc-hint' }, T('Beim Kopieren: Andere Programme können die Zwischenablage lesen. Kopiere danach etwas anderes.')),
                    field(T('Zur Probe: die letzte Gruppe eintippen'), input), err],
                actions: [{ label: T('Abbrechen'), value: false }, { label: T('Weiter'), primary: true, value: true, run: () => { if (root.GChatBackup.lastGroupOk(code, input.value)) return true; err.textContent = T('Das stimmt noch nicht.'); return false; } }],
            });
            return ok === true ? { secret: code, kind } : null;
        }
        return { el, take, wipe: () => { p1.value = p2.value = ''; clear(problems); } };
    }

    const browserName = () => {
        const u = root.navigator.userAgent;
        const b = /Edg\//.test(u) ? 'Edge' : /Firefox\//.test(u) ? 'Firefox' : /Chrome\//.test(u) ? 'Chrome' : /Safari\//.test(u) ? 'Safari' : 'Browser';
        const os = /Android/.test(u) ? 'Android' : /iPhone|iPad/.test(u) ? 'iOS' : /Windows/.test(u) ? 'Windows' : /Mac/.test(u) ? 'macOS' : /Linux/.test(u) ? 'Linux' : '';
        return (b + ' ' + os).trim();
    };

    /**
     * Sicherungen dieses Kontos zum Einspielen bzw. Löschen. o: { bk, onRestored(ergebnis), onChanged() } → Element
     */
    function restoreList(items, o) {   // o.deleteOnly: in einem eingerichteten Browser lässt sich nichts einspielen
        const list = h('ul', { class: 'gc-devlist' });
        for (const b of items) {
            const secret = h('input', { type: 'password', autocomplete: 'off', maxlength: '1000' }), err = h('p', { class: 'gc-error', role: 'alert' }), bar = progressBar();
            const del = button(T('Sicherung löschen'), async () => {
                if (!(await K.confirm(T('Sicherung löschen?'), [T('Danach lässt sich dieses Gerät nicht mehr wiederherstellen.')], T('Löschen'), true))) return;
                try { await o.bk.remove({ device: b.device }); o.onChanged(); } catch (e) { err.textContent = T(e.message); }
            }, { class: 'danger' });
            const go = button(T('Wiederherstellen'), async () => {
                err.textContent = '';
                if (!secret.value) { secret.focus(); return; }
                go.disabled = true;
                bar.start(T('Sicherung wird geöffnet …'));
                try {
                    const done = await o.bk.restore({
                        device: b.device, secret: secret.value, progress: bar.step,
                        confirm: a => K.confirm(T('Sicherung vom {zeit} einspielen?', { zeit: K.dateTime(a.at) }), [
                            T('Gerät: {name}, angelegt am {zeit}.', { name: safeText(a.name) || T('ohne Namen'), zeit: K.dateTime(a.created * 1000) }),
                            T('Ein älterer Browser mit demselben Schlüssel wird abgemeldet. Alte Nachrichten kommen nicht zurück.')], T('Einspielen')),
                    });
                    secret.value = '';
                    await o.onRestored(done);
                } catch (e) {
                    if (e.code !== 'aborted') err.textContent = T(e.message);
                    if (e.code === 'removed' || e.code === 'foreign') err.textContent += ' ' + T('Diese Sicherung taugt nur noch zum Löschen.');
                } finally { go.disabled = false; bar.stop(); }
            });
            list.append(h('li', { class: 'gc-backup-item' },
                h('p', {}, T('Sicherung von {zeit}', { zeit: K.dateTime((b.updated || b.created) * 1000) }), ' ', h('span', { class: 'gc-id' }, b.device.slice(0, 8))),
                b.other ? h('p', { class: 'gc-hint' }, T('Gehört zu einem früher verbundenen VRChat-Konto. Sie lässt sich nur noch löschen.')) : o.deleteOnly ? null : [field(T('Code oder Passwort'), secret), go],
                del, bar.el, err));
        }
        return list;
    }

    const canPair = () => !!(root.GChatPair && typeof root.GChatPair.create === 'function');

    /**
     * Kopplung mit der App VRC Nexus: die App zeigt den Code, dieser Browser nimmt ihn an und zeigt die Zahl, die IN DER APP eingetippt wird.
     * o: { store, chat, net, bk, me, code?, onInput?(text), shared() → bool, onDone(ergebnis) } → { el, running(), cancel(), focus() }. Je Versuch eine neue Instanz.
     */
    function pairPanel(o) {
        let pair = null, answer = null;
        const input = h('input', { type: 'text', autocomplete: 'off', autocapitalize: 'characters', spellcheck: 'false', maxlength: '40', value: o.code || '' });
        input.addEventListener('input', () => o.onInput && o.onInput(input.value));
        const status = h('div', { class: 'gc-pair-status', role: 'status' }), ask = h('div', {}), err = h('p', { class: 'gc-error', role: 'alert' });
        const stop = button(T('Kopplung abbrechen'), () => cancel(), { hidden: true });
        const go = button(T('Koppeln'), run, { class: 'primary' });
        const form = h('div', {}, field(T('Code aus der App'), input, T('20 Zeichen. Trennstriche und Kleinschreibung sind egal.')), go);
        const el = h('div', {},
            h('p', {}, T('In VRC Nexus „Browser koppeln“ wählen und den Code hier eingeben. Deine Kontakte sehen dann keine Warnung.')),
            h('p', { class: 'gc-warn' }, T('Koppeln nur, wenn du gerade selbst in der App einen Code erzeugt hast. Niemand vom Team fragt nach diesem Code.')),
            h('p', { class: 'gc-hint' }, T('Den Verlauf der letzten 30 Tage (nur Text) kannst du in der App mitschicken. Dort ist das zuerst ausgeschaltet. Auf einem fremden Rechner läge er dann auch dort.')),
            form, status, ask, stop, err);

        /** nur bei noch nicht eingerichtetem Browser, gefragt von gchat-pair.js (vor der Verbindung zur App): „Sicherung anlegen?“ → null = ohne */
        const backup = previous => new Promise(resolve => {
            const chooser = secretChooser([o.me]);
            const end = v => { answer = null; chooser.wipe(); clear(ask); resolve(v); };
            answer = () => end(null);
            const problems = previous ? h('p', { class: 'gc-error', role: 'alert' }, (previous.problems || [previous.message]).map(x => T(x)).join(' ')) : null;
            const yes = button(T('Sicherung anlegen'), async () => {
                const s = await chooser.take();
                if (s && answer) end({ bk: o.bk, secret: s.secret, kind: s.kind, names: [o.me], name: browserName() });
            }, { class: 'primary' });
            clear(ask).append(...[h('h3', {}, T('Sicherung anlegen?')), h('p', { class: 'gc-warn' }, T('Der Code gilt nur 3 Minuten und die Zeit läuft schon. Bitte jetzt gleich entscheiden.')), problems, chooser.el, h('div', { class: 'gc-actions' }, yes, button(T('Ohne Sicherung'), () => end(null)))].filter(Boolean));
            yes.focus();
        });
        function show(z) {
            clear(status);
            if (z.step === 'connect') status.append(h('p', {}, T('Warte auf die App …')));
            else if (z.step === 'number') status.append(h('p', {}, T('Tippe diese Zahl in der App ein:')), h('p', { class: 'gc-code gc-number' }, String(z.number).replace(/^(\d{3})(\d{3})$/, '$1 $2')));
            else if (z.step === 'install') status.append(h('p', {}, T('Wird übernommen …')));
        }
        async function run() {
            if (pair) return;
            err.textContent = '';
            const code = root.GChatPair.normalizeCode(input.value);
            if (!code) { err.textContent = T('Das ist kein gültiger Code (20 Zeichen).'); input.focus(); return; }
            const shared = !!o.shared();
            let mine = null;
            try { mine = pair = root.GChatPair.create(Object.assign({ store: o.store, chat: o.chat, net: o.net, onState: z => { if (mine === pair) show(z); }, name: browserName(), shared }, shared ? {} : { backup })); }
            catch (e) { pair = null; err.textContent = T(e.message); return; }
            root.GChatStore.persist();
            form.hidden = true;
            stop.hidden = false;
            const z = await mine.run(code);
            if (mine !== pair) return;
            pair = null;
            answer = null;
            clear(ask); clear(status);
            form.hidden = false;
            stop.hidden = true;
            input.value = '';
            if (o.onInput) o.onInput('');
            if (z.step === 'done') await o.onDone(z.result);
            else if (z.step === 'error') { err.textContent = T(z.error); input.focus(); }
        }
        function cancel() {
            if (!pair) return;
            if (pair.cancel() === false) return;   // die Übernahme läuft schon
            if (answer) answer();
        }
        return { el, running: () => !!pair, cancel, focus() { el.scrollIntoView({ block: 'nearest' }); (o.code ? go : input).focus(); } };
    }

    /** „Für welches Konto?“ – vor dem Einrichten und Koppeln deutlich sichtbar */
    const accountLine = (name, me) => h('p', { class: 'gc-account' }, T('Du richtest den Chat für dieses Konto ein:'), ' ', h('strong', {}, h('bdi', {}, name || me)), name ? [' ', h('span', { class: 'gc-id' }, me)] : null);

    /**
     * Einrichten. o: { store, chat, bk, host, net, gone: ''|…, shared, backups, done(), wipe(), me, code?, panel(kopplung), paired(ergebnis) }
     */
    function setupScreen(o) {
        const host = clear(o.host);
        const err = h('p', { class: 'gc-error', role: 'alert' }), bar = progressBar();
        let shared = false, withBackup = true;
        const chooser = secretChooser([o.me]);
        const sharedBox = check(T('Das ist ein geteiltes Gerät (zum Beispiel nicht dein eigener Rechner)'), false, on => { shared = on; renderBackup(); },
            T('Dann gibt es keine Sicherung, der Chat vergisst dieses Gerät beim Abmelden und die Webseite entfernt es nach 24 Stunden.'));
        const backupBox = check(T('Sicherung anlegen'), true, on => { withBackup = on; renderBackup(); },
            T('Damit ist dieser Browser nach dem Löschen der Website-Daten wieder dasselbe Gerät. Ohne Sicherung geht das später nicht.'));
        const renderBackup = () => {
            backupBox.hidden = shared;
            chooser.el.hidden = shared || !withBackup;
        };
        const go = button(o.gone ? T('Neu einrichten') : T('Chat einrichten'), async () => {
            err.textContent = '';
            go.disabled = true;
            root.GChatStore.persist();   // noch im Klick: Browser fragen manchmal nach
            try {
                const useBackup = !shared && withBackup;
                const secret = useBackup ? await chooser.take() : null;
                if (useBackup && !secret) return;
                if (useBackup) {
                    bar.start(T('Schlüssel werden erzeugt …'));
                    const r = await o.bk.create({ secret: secret.secret, kind: secret.kind, names: [o.me], name: browserName(), progress: bar.step });
                    chooser.wipe();
                    await o.chat.publish();
                    await o.done(r.uploaded ? '' : T('Das Gerät ist eingerichtet. Die Sicherung wird nachgeholt.'));
                } else {
                    bar.start(T('Schlüssel werden erzeugt …'));
                    await o.chat.setup({ shared, fresh: !!o.gone });
                    await o.done('');
                }
            } catch (e) {
                if (e.code !== 'aborted') err.textContent = T(e.message);
            } finally { go.disabled = false; bar.stop(); }
        }, { class: 'primary' });

        const panel = canPair() ? pairPanel({ store: o.store, chat: o.chat, net: o.net, bk: o.bk, me: o.me, code: o.code, shared: () => shared, onDone: o.paired }) : null;
        const pairBox = panel ? card('xl', T('Mit der App koppeln'), accountLine(o.account, o.me), panel.el) : null;
        o.panel(panel);

        renderBackup();
        const goneText = o.gone ? card('xl', null, h('div', { class: 'gc-banner warn', role: 'alert' }, icon('warn'), h('div', {}, h('p', {}, T(o.goneText)), h('p', {}, T('Dein Verlauf in diesem Browser bleibt.')),
            h('div', { class: 'gc-actions' }, button(T('Alles auf diesem Gerät löschen'), o.wipe, { class: 'danger' }))))) : null;
        host.append(h('div', { class: 'gc-page' },
            h('div', { class: 'gc-hero' }, logo(56), h('h1', { tabindex: '-1', 'data-focus': '' }, T('Verschlüsselten Chat einrichten'))),
            accountLine(o.account, o.me),
            h('div', { class: 'gc-grid' },
                goneText,
                o.shared && o.gone ? card('xl', null, h('p', {}, T('Dieses Gerät war als geteilt markiert. Lösche am besten alles, wenn du fertig bist.')), button(T('Alles auf diesem Gerät löschen'), o.wipe, { class: 'danger' })) : null,
                card('l', T('Neues Gerät'),
                    h('p', {}, T('Deine Nachrichten werden in deinem Browser verschlüsselt. Auf unserem Server liegen sie nur unlesbar. Wer wem wann schreibt, sieht der Server technisch immer.')),
                    h('p', {}, T('Im Browser kommt das Programm bei jedem Öffnen von unserem Server. Für besonders Vertrauliches nimm die App.')),
                    sharedBox, backupBox, chooser.el, go, bar.el, err),
                card('s', T('Gut zu wissen'),
                    h('p', {}, T('Privates Fenster: Nach dem Schließen ist hier alles weg.')),
                    h('p', {}, T('Manche Browser löschen Website-Daten nach längerer Pause. Mit Sicherung richtest du dann alles wieder ein.'))),
                o.code ? pairBox : null,
                o.backups.length ? card('xl', T('Sicherung wiederherstellen'), restoreList(o.backups, { bk: o.bk, onRestored: o.restored, onChanged: o.reload })) : null,
                o.code ? null : pairBox)));
        if (panel && o.code) panel.focus();
        return host;
    }

    /** Gesperrt / abgemeldet: nichts Lesbares mehr auf der Seite; nur ein Klick der Person öffnet wieder */
    function lockScreen(host, o) {
        const err = h('p', { class: 'gc-error', role: 'alert' });
        clear(host).append(h('div', { class: 'gc-center' }, logo(72), h('h1', { tabindex: '-1', 'data-focus': '' }, o.title || T('Chat gesperrt')),
            h('p', {}, o.text || T('Nachrichten sind ausgeblendet. Die Schlüssel bleiben auf diesem Gerät.')),
            o.unlock ? button(T('Entsperren'), async () => { try { await o.unlock(); } catch (e) { err.textContent = T(e.message); } }, { class: 'primary' }) : null,
            o.home ? h('a', { class: 'gc-btn', href: o.home }, T('Zur Webseite')) : null, err));
        const f = host.querySelector('h1');
        if (f) f.focus();
    }

    root.GChatUISetup = { browserProblem, accountLine, canPair, pairPanel, setupScreen, lockScreen, restoreList, secretChooser, progressBar, browserName };
}(window));
