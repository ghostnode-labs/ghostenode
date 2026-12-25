/* SPDX-License-Identifier: AGPL-3.0-only */
/*
 * GhostCommunity E5-B7 – Start und Rahmen der Chat-Oberfläche: Browser prüfen, Speicher öffnen, Ablauf und Sicherung verbinden,
 * Navigation, Abruf-Takt, Sperren. Zuletzt laden (nach gchat-pair.js, gchat-ui-kit.js, -chat.js, -setup.js, -manage.js).
 *
 * Weitere Bereiche (Räume, Alben) melden sich vor DOMContentLoaded an:
 *   GChatUI.registerView({ id, label, icon, render(host, ctx) })      icon = Name aus assets/img/pages bzw. assets/img/gchat
 * Kopplung (optional): window.GChatPair aus gchat-pair.js; die Oberfläche dafür steht in gchat-ui-setup.js (pairPanel).
 * Namen: selbst vergebene gehen vor, sonst der VRChat-Anzeigename, den die Webseite mit „devices“/„devices_many“ mitschickt („laut VRChat“).
 */
(function (root) {
    'use strict';
    const K = root.GChatUIKit, S = root.GChatUISetup, M = root.GChatUIManage, { T, h, clear, icon, logo, button } = K;
    const POLL_VISIBLE = 5000, POLL_HIDDEN = 30000, POLL_MAX = 300000, ACTIVE_MS = 60000;
    const extra = [];
    // Kopplungs-Code aus „#k=…“: so früh wie möglich lesen und aus der Adresse nehmen
    let pairCode = root.GChatPair ? root.GChatPair.takeCode(root.location, root.history) : '';
    // ohne Kopplung bleibt auch kein Code stehen
    if (/^#k=/.test(root.location.hash)) root.history.replaceState(null, '', root.location.pathname + root.location.search);
    const GONE_TEXT = () => root.GChatCore.TEXT;

    async function boot() {
        const host = document.getElementById('gchat');
        if (!host) return;
        host.removeAttribute('aria-live');   // sonst liest ein Vorleser bei jedem Neuzeichnen alles vor
        const meta = n => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
        const home = meta('gchat-home') + '/community.php';
        const live = K.liveRegion();
        const body = h('div', { class: 'gc-app' });
        clear(host).append(body, live);
        K.setHost(body);
        // nichts hinter „#“ bleibt in der Adresse; „#to=“ öffnet eine Unterhaltung
        const hash = root.location.hash.slice(1);
        if (hash) root.history.replaceState(null, '', root.location.pathname + root.location.search);

        const note = (title, text, extraNodes) => {
            clear(body).className = 'gc-app gc-full';
            K.setHost(body);
            body.append(h('div', { class: 'gc-center' }, logo(72), h('h1', { tabindex: '-1', 'data-focus': '' }, title), h('p', {}, text), extraNodes || null));
        };
        // zurück über den Einlass – nur auf Klick
        const again = () => root.location.assign('gchat.php?weiter=1');
        const homeLink = () => h('a', { class: 'gc-btn', href: home }, T('Zur Webseite'));

        const problem = await S.browserProblem();
        if (problem) { note(T('Der Chat läuft hier nicht'), problem, homeLink()); return; }

        const csrf = meta('csrf-token');
        const raw = root.GChatCore.httpNet('gchatapi.php', () => csrf);
        let running = false;
        // Sitzung dieser Adresse abgelaufen: nie von selbst neu laden oder weiterleiten – Hinweis, der Weg erst auf Klick
        let expired = () => {};
        const ended = e => { if (running && e && e.status === 401) { running = false; expired(); } throw e; };
        let heard = () => {};   // Anzeigenamen, die bei Geräte-Antworten mitkommen
        const net = { call: (a, d, o) => raw.call(a, d, o).then(r => { heard(a, d, r); return r; }).catch(ended), bin: (a, d) => raw.bin(a, d).catch(ended) };
        // „X-GN-Active“ nur nach echter Eingabe der Person (gegen die Leerlauf-Sperre), höchstens einmal je Minute, nie durch das Abfragen
        let activeAt = 0;
        const active = ev => {
            if (!ev.isTrusted || !running || Date.now() - activeAt < ACTIVE_MS) return;
            activeAt = Date.now();
            root.fetch('gchatapi.php?a=state', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, 'X-GN-Active': '1' }, body: '{}', credentials: 'same-origin', cache: 'no-store', redirect: 'error' }).catch(() => {});
        };
        for (const type of ['pointerdown', 'keydown']) document.addEventListener(type, active, { capture: true, passive: true });
        let state;
        try { state = await net.call('state', {}); }
        catch (e) {
            if (e.status === 401) { note(T('Bitte neu anmelden'), T('Deine Anmeldung ist abgelaufen.'), [button(T('Neu anmelden'), again, { class: 'primary' }), homeLink()]); return; }
            note(T('Gerade nicht möglich'), T(e.message), [button(T('Erneut versuchen'), () => root.location.reload(), { class: 'primary' }), homeLink()]);
            return;
        }

        const app = { store: null, chat: null, bk: null, timer: null, delay: POLL_VISIBLE, stopped: true, view: 'chats', chats: null, unreadTotal: -1, leaving: false, dead: false };
        // Kontoname: was die Webseite nennt (state.name bzw. meta „gchat-user“), sonst nur die Kennung
        const ctx = { net, me: state.me, home, privacy: meta('gchat-home') + '/me.php?tab=privacy', prefs: { receipts: true, typing: true, names: {} }, lastBackup: null, account: K.safeName(state.name || meta('gchat-user')), panic: !!state.panic };

        expired = () => {
            app.leaving = true;
            stop();
            K.closeDialog(null);
            K.hush();
            note(T('Bitte neu anmelden'), T('Deine Anmeldung auf dieser Adresse ist abgelaufen. Deine Schlüssel und dein Verlauf bleiben auf diesem Gerät.'),
                [button(T('Neu anmelden'), again, { class: 'primary' }), homeLink()]);
            const f = body.querySelector('h1');
            if (f) f.focus();
        };

        // ------------------------------------------------------------ Namen
        // prefs: names = selbst vergeben, seen = letzter Name laut VRChat, was = davor (bis „Verstanden“) – alles verschlüsselt im Browser
        const asked = new Map();
        let nameTimer = null, ready = false;
        const idShort = id => id.replace(/^(usr_|gn_)/, '').slice(0, 8);
        const own = id => K.safeName(ctx.prefs.names[id] || '');
        const vrc = id => K.safeName((ctx.prefs.seen || {})[id] || '');
        const fromVrc = id => !own(id) && !!vrc(id);
        /** Überschrift: nur der Name (Herkunft und Kurzkennung stehen dabei) */
        const title = id => own(id) || vrc(id) || T('Kontakt {id}', { id: idShort(id) });
        /** in Sätzen: Namen laut VRChat immer mit Kurzkennung, gleiche eigene Namen auch */
        function nameOf(id) {
            const n = own(id);
            if (!n) return vrc(id) ? vrc(id) + ' · ' + idShort(id) : T('Kontakt {id}', { id: idShort(id) });
            const same = Object.keys(ctx.prefs.names).some(o => o !== id && own(o).toLowerCase() === n.toLowerCase());
            return same ? n + ' · ' + idShort(id) : n;
        }
        function learnName(id, raw) {
            const n = K.safeName(raw);
            if (!ready || !n || id === ctx.me) return;
            const p = ctx.prefs, seen = p.seen || (p.seen = {});
            if (seen[id] === n) return;
            if (seen[id]) (p.was || (p.was = {}))[id] = seen[id];
            seen[id] = n;
            root.clearTimeout(nameTimer);
            nameTimer = root.setTimeout(async () => { if (ready) { await savePrefs(); if (app.chats) app.chats.refresh(); } }, 300);
        }
        heard = (a, d, r) => {
            if (a === 'devices' && r && typeof r.name === 'string') learnName(String(d.uid).toLowerCase(), r.name);
            else if (a === 'devices_many' && r && r.names) {   // nur Namen zu den Kennungen, nach denen gefragt wurde
                const wanted = new Set((d.uids || []).map(x => String(x).toLowerCase()));
                for (const [id, n] of Object.entries(r.names)) if (typeof n === 'string' && wanted.has(id)) learnName(id, n);
            }
        };
        /** Namen der Unterhaltungen einmal je Sitzung nachfragen; nach einem Fehler frühestens in 5 Minuten wieder */
        async function loadNames() {
            const groups = app.chat.groups ? await app.chat.groups.all() : [];
            const ids = new Set((await app.store.list('msg')).map(x => x.id.split('|')[0]).concat((await app.store.list('pin')).map(x => x.id), ...groups.map(g => g.members)));
            const todo = Array.from(ids).filter(id => id !== 'system' && !id.startsWith('g:') && id !== ctx.me && !(Date.now() < asked.get(id))).slice(0, 50);
            if (!todo.length) return;
            for (const id of todo) asked.set(id, Infinity);
            try { await net.call('devices_many', { uids: todo }); }
            catch (e) { for (const id of todo) asked.set(id, Date.now() + 5 * 60000); }
        }
        const savePrefs = () => app.store.module.put('uiprefs', ctx.prefs).then(() => app.bk.changed()).catch(e => ctx.fail(e));
        Object.assign(ctx, {
            nameOf, title, fromVrc, idShort, savePrefs, was: id => K.safeName((ctx.prefs.was || {})[id] || ''),
            seenRename: async id => { delete (ctx.prefs.was || {})[id]; await savePrefs(); },
            setName: async (id, n) => { if (n) ctx.prefs.names[id] = n; else delete ctx.prefs.names[id]; await savePrefs(); },
        });

        // ------------------------------------------------------------ Blockieren (gilt wie in GhostCommunity und der App, liegt beim Server)
        ctx.blocks = new Map();
        const takeBlocks = r => { ctx.blocks = new Map(((r && r.items) || []).map(x => [String(x.uid).toLowerCase(), K.safeName(x.name)])); };
        ctx.loadBlocks = async () => takeBlocks(await net.call('blocks', {}));
        ctx.setBlock = async (id, on) => takeBlocks(await net.call('block', { uid: id, on }));

        // ------------------------------------------------------------ Meldungen
        let toast = null, toastTimer = null;
        ctx.fail = e => {
            if (!e || e.code === 'locked' && !e.message || e.status === 401) return;   // 401 zeigt der eigene Hinweis
            if (e.code === 'panic') e = { message: 'Not-Aus: Bilder, Sprachnachrichten und Alben sind gerade gesperrt. Text geht weiter.' };
            const text = T(e.message || 'Fehler.');
            if (!toast) return;
            clear(toast).append(h('p', {}, text), K.iconButton('schliessen', T('Meldung schließen'), () => { toast.hidden = true; }));
            toast.hidden = false;
            K.announce(text);
            root.clearTimeout(toastTimer);
            toastTimer = root.setTimeout(() => { toast.hidden = true; }, 12000);
        };

        // ------------------------------------------------------------ Öffnen
        async function openStore(unlock) {
            if (unlock) state = await net.call('state', {});
            app.store = await root.GChatStore.open({ uid: state.me, unlock, confirmedAt: Date.now() });
            app.store.onLock(was => { if (!app.leaving) locked(was); });
            app.chat = root.GChatCore.create({ store: app.store, net, onChange: what => onChange(what), onTyping: (who, on) => { if (app.chats) app.chats.typing(who, on); } });
            app.bk = root.GChatBackup.create({
                store: app.store, net, publish: () => app.chat.publish(), prefs: () => ctx.prefs,
                onState: r => { ctx.lastBackup = r; if (r && r.state === 'error') ctx.fail(r.error); },
            });
            ctx.me = state.me;
            ctx.account = K.safeName(state.name || meta('gchat-user'));
            ctx.panic = !!state.panic;
            Object.assign(ctx, { store: app.store, chat: app.chat, bk: app.bk });
        }
        /** laufende Kopplung beenden, bevor die Seite neu gezeichnet oder gesperrt wird */
        const setPair = panel => { if (app.pair && app.pair !== panel) app.pair.cancel(); app.pair = panel; };
        ctx.setPair = setPair;
        ctx.takePairCode = () => { const c = pairCode; pairCode = ''; return c; };
        ctx.paired = async r => {
            ctx.pairDraft = '';   // der Code ist verbraucht
            await enter();
            const lines = [T('Dieser Browser ist jetzt mit der App gekoppelt.')];
            if (r.history) lines.push(T('{n} Nachrichten aus dem Verlauf übernommen.', { n: r.history }));
            if (r.backup === 'saved') lines.push(T('Die Sicherung ist angelegt.'));
            if (r.backup === 'pending') lines.push(T('Das Gerät ist eingerichtet. Die Sicherung wird nachgeholt.'));
            if (r.clashes && r.clashes.length) lines.push(T('Bei diesen Personen widersprachen sich zwei Stände. Es gilt der strengere: {namen}', { namen: Array.from(new Set(r.clashes)).map(nameOf).join(', ') }));
            if (!r.published) lines.push(T('Die Webseite kennt die neuen Schlüssel noch nicht. Das wird nachgeholt.'));
            await K.info(T('Fertig'), lines);
        };
        ctx.getPair = () => app.pair;
        ctx.pairDraft = '';
        function stop() {
            ready = false;
            root.clearTimeout(nameTimer);
            setPair(null);
            app.stopped = true;
            root.clearTimeout(app.timer);
            if (app.bk) app.bk.stop();
            if (app.chats) app.chats.destroy();
        }
        async function locked(was) {
            stop();
            K.closeDialog(null);
            K.hush();
            if (was === 'setup') { app.store.close(); await start(false); return; }
            app.chats = null;
            if (was === 'wipe') { note(T('Gelöscht'), T('Der Chat wurde in diesem Browser gelöscht.'), [button(T('Seite neu laden'), () => root.location.reload()), homeLink()]); return; }
            clear(body).className = 'gc-app gc-full';
            ctx.prefs = { receipts: true, typing: true, names: {} };
            S.lockScreen(body, {
                home, unlock: async () => {
                    try { app.store.close(); await openStore(true); }
                    catch (e) { if (e.stale) { root.location.reload(); return; } throw e; }
                    await enter();
                },
            });
        }
        async function start(unlock) {
            try { await openStore(unlock); }
            catch (e) {
                if (e.stale) { root.location.reload(); return; }
                if (e.code === 'locked') {
                    clear(body).className = 'gc-app gc-full';
                    S.lockScreen(body, { home, unlock: async () => { await openStore(true); await enter(); } });
                    return;
                }
                note(T('Gerade nicht möglich'), T(e.message), homeLink());
                return;
            }
            await enter();
        }
        async function enter() {
            try {
                const saved = await app.store.module.get('uiprefs').catch(() => null);
                ctx.prefs = Object.assign({ receipts: true, typing: true, names: {} }, saved || {});
                const st = await app.chat.status();
                if (!st.setup) { await showSetup(st); return; }
                ready = true;
                await ctx.loadBlocks().catch(() => {});
                showShell();
                await pendingDevices();
                try { await app.bk.resume(); } catch (e) { ctx.fail(e); }
                app.bk.changed();
                app.stopped = false;
                await tick();
            } catch (e) { note(T('Gerade nicht möglich'), T(e.message), [button(T('Erneut versuchen'), () => root.location.reload()), homeLink()]); }
        }

        // ------------------------------------------------------------ Einrichten
        let setupRun = 0;
        async function showSetup(st) {
            const run = ++setupRun;   // „entfernt“ kommt über Ereignis UND Abruf: nur der letzte Aufruf zeichnet
            stop();
            app.chats = null;
            clear(body).className = 'gc-app gc-full';
            K.setHost(body);
            let backups = [];
            try { backups = await app.bk.list(); } catch (e) { /* ohne Liste geht Einrichten trotzdem */ }
            if (run !== setupRun) return;
            const inner = h('div', {});
            body.append(inner);
            toast = h('div', { class: 'gc-toast', role: 'alert', hidden: true });
            body.append(toast);
            S.setupScreen({
                code: ctx.takePairCode(), panel: setPair, paired: ctx.paired, account: ctx.account,
                store: app.store, chat: app.chat, bk: app.bk, net, host: inner, me: ctx.me, gone: st.gone, goneText: GONE_TEXT()[st.gone], shared: st.shared, backups,
                wipe: () => wipeAll(), reload: async () => showSetup(await app.chat.status()),
                done: async msg => { await enter(); if (msg) ctx.fail({ message: msg }); },
                restored: async r => {
                    if (r.error && (r.error.code === 'removed' || r.error.code === 'foreign')) { await K.info(T('Nicht möglich'), [T(r.error.message), T('Diese Sicherung taugt nur noch zum Löschen.')]); await showSetup(await app.chat.status()); return; }
                    if (r.prefs) { ctx.prefs = Object.assign({ receipts: true, typing: true, names: {} }, r.prefs); await savePrefs(); }
                    await enter();
                    const lines = [T('Wiederhergestellt: Stand vom {zeit}.', { zeit: K.dateTime(r.at) })];
                    if (r.opened) lines.push(T('{n} Gerät(e) von Kontakten musst du neu annehmen.', { n: r.opened }));
                    if (r.conflicts && r.conflicts.length) lines.push(T('Bei diesen Personen widersprachen sich zwei Stände. Es gilt der strengere: {namen}', { namen: r.conflicts.map(nameOf).join(', ') }));
                    if (!r.published) lines.push(T('Die Webseite kennt die neuen Schlüssel noch nicht. Das wird nachgeholt.'));
                    await K.info(T('Fertig'), lines);
                },
            });
            const f = body.querySelector('h1');
            if (f) f.focus();
        }

        // ------------------------------------------------------------ Rahmen
        const views = () => [
            { id: 'chats', label: T('Chats'), icon: 'gc-chat' },
            { id: 'devices', label: T('Geräte'), icon: 'geraete' },
            { id: 'backup', label: T('Sicherung'), icon: 'backup' },
            { id: 'settings', label: T('Einstellungen'), icon: 'einstellungen' },
        ].concat(extra.map(v => ({ id: v.id, label: T(v.label), icon: v.icon, render: v.render })));
        let nav = null, main = null, content = null, badgeEl = null, offline = null, ownBadge = null, ownWarn = null;
        /** ein neues eigenes Gerät muss auffallen: Zähler an „Geräte“ und in „Chats“ ein Hinweis, der bleibt, bis entschieden ist */
        async function pendingDevices() {
            if (!ownBadge || !ownBadge.isConnected) return;
            const pin = await app.store.get('pin', ctx.me).catch(() => null), st = await app.chat.status().catch(() => ({}));
            const n = Object.entries((pin && pin.dev) || {}).filter(([id, p]) => p.st === 'new' && id !== st.device).length;
            clear(ownBadge).append(String(n), h('span', { class: 'gc-sr' }, ' ' + T('neue Geräte')));
            ownBadge.hidden = !n;
            const show = !!n && app.view === 'chats';
            if (ownWarn.hidden === !show && ownWarn.dataset.n === String(n)) return;
            ownWarn.dataset.n = String(n);
            clear(ownWarn).append(icon('warn'), h('p', {}, n === 1 ? T('Ein neues Gerät ist in deinem Konto angemeldet. Warst du das? Entscheide, bevor du weiterschreibst.') : T('{n} neue Geräte sind in deinem Konto angemeldet. Warst du das? Entscheide, bevor du weiterschreibst.', { n })),
                button(T('Geräte ansehen'), () => go('devices'), { class: 'primary' }));
            ownWarn.hidden = !show;
        }
        ctx.pendingDevices = pendingDevices;
        function showShell() {
            app.chats = null;
            clear(body).className = 'gc-app';
            main = h('div', { class: 'gc-view' });
            offline = h('div', { class: 'gc-offline', role: 'status', hidden: true });
            toast = h('div', { class: 'gc-toast', role: 'alert', hidden: true });
            const panic = ctx.panic ? h('div', { class: 'gc-quietnote', role: 'status' }, h('p', {}, T('Not-Aus: Bilder, Sprachnachrichten und Alben sind gerade gesperrt. Text geht weiter.'))) : null;
            ownWarn = h('div', { class: 'gc-ownwarn', role: 'alert', hidden: true });
            content = h('div', { class: 'gc-content' }, offline, panic, ownWarn, main, toast);
            const items = views().map(v => {
                const badge = v.id === 'chats' ? (badgeEl = h('span', { class: 'gc-badge', hidden: true })) : v.id === 'devices' ? (ownBadge = h('span', { class: 'gc-badge gc-badge-warn', hidden: true })) : null;
                return h('button', { type: 'button', class: 'gc-nav-item', 'data-view': v.id, onclick: () => go(v.id) }, icon(v.icon), h('span', {}, v.label), badge);
            });
            nav = h('nav', { class: 'gc-nav', 'aria-label': T('Bereiche') }, h('div', { class: 'gc-brand' }, logo(36), h('span', {}, T('Chat'))), items,
                h('button', { type: 'button', class: 'gc-nav-item gc-nav-lock', onclick: ctx.lock }, icon('sperren'), h('span', {}, T('Sperren'))));
            body.append(h('a', { class: 'gc-skip', href: '#gc-main', onclick: e => { e.preventDefault(); const f = main.querySelector('[data-focus]'); if (f) f.focus(); } }, T('Zum Inhalt springen')), nav, content);
            main.id = 'gc-main';
            K.setHost(content);
            go(app.view, true);
        }
        async function go(id, quiet) {
            setPair(null);
            K.closeDialog(null);
            const v = views().find(x => x.id === id) || views()[0];
            app.view = v.id;
            for (const b of nav.querySelectorAll('.gc-nav-item[data-view]')) { const on = b.dataset.view === v.id; b.classList.toggle('on', on); if (on) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current'); }
            if (app.chats) app.chats.destroy();
            app.chats = null;
            const host2 = h('div', { class: 'gc-view-inner' });
            clear(main).append(host2);
            body.classList.toggle('gc-in-conv', false);
            try {
                if (v.id === 'chats') {
                    app.chats = root.GChatUIChat.create(ctx, host2);
                    await app.chats.refresh();
                } else if (v.render) await v.render(host2, ctx);
                else await M[v.id](ctx, host2);
                await pendingDevices();
                if (!quiet) { const f = host2.querySelector('[data-focus]'); if (f) f.focus(); }
            } catch (e) { if (e.code !== 'locked') ctx.fail(e); }
        }
        ctx.go = go;
        ctx.rebuild = view => { app.view = view; showShell(); };

        async function updateBadge() {
            if (!badgeEl) return 0;
            const u = await app.chat.unread().catch(() => ({}));
            const n = Object.values(u).reduce((a, b) => a + b, 0);
            clear(badgeEl).append(String(n), h('span', { class: 'gc-sr' }, ' ' + T('ungelesen')));
            badgeEl.hidden = !n;
            document.title = (n ? '(' + n + ') ' : '') + T('Chat – GhostNode');
            if (app.unreadTotal >= 0 && n > app.unreadTotal) {
                const from = Object.keys(u).find(k => u[k]);
                const group = from && from.startsWith('g:') && app.chat.groups ? await app.chat.groups.info(from.slice(2)).catch(() => null) : null;
                K.announce(T('Neue Nachricht von {name}', { name: from === 'system' ? T('Hinweise') : group ? K.safeName(group.name) : nameOf(from) }));
            }
            app.unreadTotal = n;
            return n;
        }
        ctx.badge = () => { updateBadge(); };

        async function onChange(what) {
            if (app.leaving) return;
            if (what === 'gone') { app.bk.stop(); await showSetup(await app.chat.status()); return; }
            if (what === 'devices') app.bk.changed();
            const view = app.chats;   // die Ansicht kann während des Wartens wechseln
            if (view) { await view.refresh(); view.markSeen(); }
            else if (what === 'devices' && app.view === 'devices' && !K.dialogOpen() && !(app.pair && app.pair.running())) go('devices', true);
            await updateBadge();
            await pendingDevices();
        }

        // ------------------------------------------------------------ Abruf-Takt
        const next = () => {
            if (app.stopped) return;
            root.clearTimeout(app.timer);
            app.timer = root.setTimeout(tick, Math.max(app.delay, document.hidden ? POLL_HIDDEN : 0));
        };
        async function tick() {
            if (app.stopped) return;
            root.clearTimeout(app.timer);
            try {
                await app.chat.poll();
                app.delay = POLL_VISIBLE;
                if (offline) offline.hidden = true;
                await loadNames();
            } catch (e) {
                if (app.stopped) return;
                if (e.code === 'locked') return;
                const st = await app.chat.status().catch(() => null);
                if (st && st.gone) { await showSetup(st); return; }
                if (e.code === 'quota' || e.code === 'storage') {   // kein Netzproblem: beim Namen nennen
                    app.delay = Math.min(POLL_MAX, app.delay * 2);
                    if (offline) { clear(offline).append(h('p', {}, T(e.message))); offline.hidden = false; }
                } else if (e.retry || e.net) {
                    app.delay = Math.min(POLL_MAX, app.delay * 2);
                    if (offline) { clear(offline).append(h('p', {}, T('Keine Verbindung: {grund} Es wird weiter versucht.', { grund: T(e.message) }))); offline.hidden = false; }
                } else {
                    app.stopped = true;
                    if (offline) { clear(offline).append(h('p', {}, T('Abruf angehalten: {grund}', { grund: T(e.message) })), button(T('Erneut versuchen'), () => { app.stopped = false; app.delay = POLL_VISIBLE; tick(); })); offline.hidden = false; }
                }
            }
            const view = app.chats;
            if (view) { await view.refresh(); view.markSeen(); }
            await updateBadge();
            await pendingDevices();
            next();
        }
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) { if (app.chats) app.chats.flush(); return; }
            app.delay = POLL_VISIBLE;
            if (!app.stopped) tick();
        });
        root.addEventListener('pagehide', () => { if (app.chats) app.chats.flush(); });

        // ------------------------------------------------------------ Sperren, Abmelden, Löschen
        /** ging doch nicht: Abruf wieder anwerfen und den Grund zeigen */
        const resume = e => { app.leaving = false; ctx.fail(e); if (nav && nav.isConnected) { app.stopped = false; tick(); } };
        ctx.lock = () => app.store.lock().catch(e => ctx.fail(e));
        ctx.signOut = async () => {
            const st = await app.chat.status();
            if (!(await K.confirm(T('Abmelden?'), [st.shared ? T('Dieses Gerät ist geteilt: Schlüssel und Verlauf werden gelöscht und das Gerät abgemeldet.') : T('Die Nachrichten werden ausgeblendet. Schlüssel bleiben auf diesem Gerät.')], T('Abmelden'), false))) return;
            app.leaving = true;
            stop();
            let stillListed = false;
            try {
                if (st.shared && st.setup) await app.chat.removeDevice(st.device).catch(() => { stillListed = true; });
                if (st.shared) await app.store.wipe(); else await app.store.signOut();
            } catch (e) { resume(e); return; }
            K.hush();
            await leave(st.shared, stillListed);
        };
        /** die Anmeldung auf dieser Adresse beenden – nie „abgemeldet“ melden, wenn es nicht geklappt hat */
        async function leave(shared, stillListed) {
            const local = shared ? T('Auf diesem Gerät ist alles gelöscht.') : T('Die Nachrichten sind ausgeblendet.');
            const main2 = h('p', {}, T('Auf der Webseite bist du noch angemeldet.'));
            const listed = stillListed ? h('p', { class: 'gc-warn' }, T('Das Gerät ließ sich nicht abmelden. Entferne es in der Geräteliste eines anderen Geräts.')) : null;
            try { await net.call('logout', {}); }
            catch (e) {
                if (e.status !== 401) {
                    note(T('Abmelden hat nicht geklappt'), local + ' ' + T('Deine Anmeldung auf dieser Adresse läuft noch.'), [listed, main2, button(T('Erneut versuchen'), () => leave(shared, stillListed), { class: 'primary' }), homeLink()]);
                    return;
                }
            }
            note(T('Abgemeldet'), T('Du bist auf dieser Adresse abgemeldet.') + ' ' + local, [listed, main2, homeLink()]);
        }
        async function wipeAll() {
            const st = await app.chat.status(), bs = await app.bk.status().catch(() => ({ configured: false }));
            let unregister = st.setup && !bs.configured;
            const box = st.setup ? K.check(T('Dieses Gerät auch bei der Webseite abmelden'), unregister, on => { unregister = on; }, T('Eine Sicherung lässt sich danach nicht mehr einspielen.')) : null;
            const ok = await K.dialog({
                title: T('Alles auf diesem Gerät löschen?'), alert: true, body: [h('p', {}, T('Schlüssel, Verlauf und Vertrauensliste in diesem Browser werden gelöscht.')), box],
                actions: [{ label: T('Abbrechen'), value: false }, { label: T('Alles löschen'), value: true, danger: true }],
            });
            if (ok !== true) return;
            app.leaving = true;
            stop();
            try {
                if (unregister) await app.chat.removeDevice(st.device);
                await app.store.wipe();
            } catch (e) { resume(e); return; }
            K.hush();
            note(T('Gelöscht'), T('Der Chat wurde in diesem Browser gelöscht.'), [button(T('Seite neu laden'), () => root.location.reload(), { class: 'primary' }), homeLink()]);
        }
        ctx.wipeAll = wipeAll;

        running = true;
        await start(false);
        const to = hash.match(/^to=([0-9a-z_-]{10,40})$/);
        if (to && app.chats) await app.chats.open(to[1], true);
        // schon eingerichtet: der Code wartet in „Geräte“ auf den Klick der Person (nie von selbst koppeln: der Link könnte von anderen stammen)
        if (pairCode && app.view === 'chats' && app.chats) { await go('devices', true); if (app.pair) app.pair.focus(); }
    }

    root.GChatUI = { registerView: v => { extra.push(v); } };
    document.addEventListener('DOMContentLoaded', () => { boot().catch(e => { const h1 = document.getElementById('gchat'); if (h1) { h1.textContent = e.message; } }); });
}(window));
