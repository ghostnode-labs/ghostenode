/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B7 – Einrichten, Wiederherstellen, „Gerät entfernt“ und Sperrbildschirm; dazu die Wahl des Sicherungs-Geheimnisses
 * (auch für „Passwort ändern“). Vorher laden: gchat-ui-kit.js. Die Kopplung (B8) hängt sich über window.GChatPair ein.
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
                    h('p', { class: 'gc-code' }, code), button(T('Code kopieren'), () => root.navigator.clipboard.writeText(code).then(() => K.announce(T('Kopiert.')), () => {})),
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
    function restoreList(items, o) {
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
                b.other ? h('p', { class: 'gc-hint' }, T('Gehört zu einem früher verbundenen VRChat-Konto. Sie lässt sich nur noch löschen.')) : [field(T('Code oder Passwort'), secret), go],
                del, bar.el, err));
        }
        return list;
    }

    /**
     * Einrichten. o: { store, chat, bk, host, net, gone: ''|…, shared, backups, done(), wipe(), me }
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
        const area = h('div', {});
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

        const pairing = root.GChatPair && typeof root.GChatPair.open === 'function';
        let history = false;
        const pairBox = pairing ? card('xl', T('Mit der App koppeln'),
            h('p', {}, T('Wenn du VRC Nexus hast, bestätigt die App diesen Browser. Deine Kontakte sehen dann keine Warnung.')),
            check(T('Auch den Verlauf der letzten 30 Tage übertragen (nur Text)'), false, on => { history = on; }, T('Auf einem fremden Rechner läge er dann auch dort.')),
            button(T('Koppeln starten'), () => root.GChatPair.open({ store: o.store, chat: o.chat, bk: o.bk, net: o.net, history, shared, host: area, onDone: () => o.done('') }))) : null;

        renderBackup();
        const goneText = o.gone ? card('xl', null, h('div', { class: 'gc-banner warn', role: 'alert' }, icon('warn'), h('div', {}, h('p', {}, T(o.goneText)), h('p', {}, T('Dein Verlauf in diesem Browser bleibt.')),
            h('div', { class: 'gc-actions' }, button(T('Alles auf diesem Gerät löschen'), o.wipe, { class: 'danger' }))))) : null;
        host.append(h('div', { class: 'gc-page' },
            h('div', { class: 'gc-hero' }, logo(56), h('h1', { tabindex: '-1', 'data-focus': '' }, T('Verschlüsselten Chat einrichten'))),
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
                o.backups.length ? card('xl', T('Sicherung wiederherstellen'), restoreList(o.backups, { bk: o.bk, onRestored: o.restored, onChanged: o.reload })) : null,
                pairBox, area)));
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

    root.GChatUISetup = { browserProblem, setupScreen, lockScreen, restoreList, secretChooser, progressBar, browserName };
}(window));
