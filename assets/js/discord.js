/* Discord-Zentrale – Oberfläche. Alle Daten kommen als JSON von discord.php; Texte werden immer maskiert. */
(function () {
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => [...(r || document).querySelectorAll(s)];
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const img = (u, cls) => /^https:\/\//.test(u || '') ? '<img class="' + cls + '" src="' + esc(u) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '<span class="' + cls + ' dc-noimg">🤖</span>';
    const dt = ts => ts ? new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '–';
    const d = s => { const x = new Date(s); return isNaN(x) ? '' : x.toLocaleDateString('de-DE'); };
    const num = n => Number(n || 0).toLocaleString('de-DE');
    const store = { get(k, def) { try { const v = localStorage.getItem('dc-' + k); return v === null ? def : JSON.parse(v); } catch (e) { return def; } }, set(k, v) { try { localStorage.setItem('dc-' + k, JSON.stringify(v)); } catch (e) {} } };

    function api(act, data) {
        const body = new URLSearchParams();
        body.append('act', act);
        if (state.guild && !(data && 'guild' in data)) body.append('guild', state.guild);
        Object.entries(data || {}).forEach(([k, v]) => { if (Array.isArray(v)) v.forEach(x => body.append(k + '[]', x)); else body.append(k, v ?? ''); });
        return fetch('discord.php', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body }).then(async r => {
            let j;
            try { j = await r.json(); } catch (e) { throw new Error('Unerwartete Antwort vom Server (HTTP ' + r.status + ').'); }
            if (!r.ok || j.error) throw new Error(j.error || 'Fehler ' + r.status);
            return j;
        });
    }
    function postForm(act, form, extra) {
        const body = new URLSearchParams(new FormData(form));
        body.append('act', act);
        if (state.guild && !body.has('guild')) body.append('guild', state.guild);
        Object.entries(extra || {}).forEach(([k, v]) => body.set(k, v));
        return fetch('discord.php', { method: 'POST', credentials: 'same-origin', body }).then(async r => { const j = await r.json(); if (!r.ok || j.error) throw new Error(j.error || 'Fehler'); return j; });
    }
    function toast(msg, bad) {
        $$('.dc-toast').forEach(x => x.parentNode.removeChild(x));
        const t = document.createElement('div');
        t.className = 'dc-toast' + (bad ? ' bad' : '');
        t.textContent = msg;
        document.body.append(t);
        setTimeout(() => t.classList.add('out'), 2800);
        setTimeout(() => t.remove(), 3400);
    }
    const loading = (box, t) => { box.innerHTML = '<div class="dc-loading">' + esc(t || 'Lade …') + '</div>'; };
    const fail = box => x => { box.innerHTML = '<div class="dc-error">⚠ ' + esc(x.message) + '</div>'; };
    const state = { guild: '', channels: [], roles: [], members: [], loaded: {} };
    // Datum aus <input type=datetime-local> (Ortszeit des Browsers) eindeutig als UTC übertragen
    const toISO = v => { if (!v) return ''; const t = new Date(v); return isNaN(t) ? '' : t.toISOString(); };

    // =============== Einrichtung ===============
    if (!window.DC.configured) {
        $('#setupForm').addEventListener('submit', e => {
            e.preventDefault();
            const b = e.target.querySelector('button'); b.disabled = true; b.textContent = 'Prüfe …';
            api('setup_save', { token: e.target.token.value }).then(() => location.reload())
                .catch(x => { const err = $('#setupErr'); err.hidden = false; err.textContent = '⚠ ' + x.message; b.disabled = false; b.textContent = 'Verbinden'; });
        });
        return;
    }

    // =============== Dialog ===============
    const modal = $('#dcModal');
    const openModal = html => { $('#dcModalBody').innerHTML = html; modal.hidden = false; document.body.style.overflow = 'hidden'; };
    const closeModal = () => { modal.hidden = true; document.body.style.overflow = ''; };
    modal.addEventListener('click', e => { if (e.target === modal || e.target.closest('[data-close]')) closeModal(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !modal.hidden) closeModal(); });
    document.addEventListener('click', e => { const c = e.target.closest('[data-copy]'); if (c) { e.preventDefault(); (navigator.clipboard ? navigator.clipboard.writeText(c.dataset.copy) : Promise.reject()).then(() => toast('Kopiert.')).catch(() => prompt('Kopieren:', c.dataset.copy)); } });

    // =============== Reiter ===============
    const TABS = $$('#tabs [data-tab]').map(b => b.dataset.tab);
    function tab(name) {
        if (!TABS.includes(name)) name = 'commands';
        $$('#tabs [data-tab]').forEach(b => b.classList.toggle('on', b.dataset.tab === name));
        $$('.dc-pane').forEach(p => { p.hidden = p.dataset.pane !== name; });
        store.set('tab', name);
        const loaders = { settings: renderSettings, commands: loadCommands, panels: loadPanels, auto: loadAuto };
        if (loaders[name] && !state.loaded[name]) { state.loaded[name] = true; loaders[name](); }
    }
    $('#tabs').addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) tab(b.dataset.tab); });

    // =============== Start ===============
    function init() {
        api('init', { guild: '' }).then(r => {
            state.bot = r.bot;
            state.guild = r.guild;
            state.defaultChannel = r.channel;
            $('#botInfo').innerHTML = img(r.bot.avatar, 'dc-botav') + '<b>' + esc(r.bot.name) + '</b>';
            const sel = $('#guildSel');
            sel.innerHTML = r.guilds.length ? r.guilds.map(g => '<option value="' + esc(g.id) + '"' + (g.id === r.guild ? ' selected' : '') + '>' + esc(g.name) + '</option>').join('') : '<option value="">– kein Server –</option>';
            if (r.sent) toast('⏰ ' + r.sent + ' geplante Nachricht(en) gesendet.');
            if (!r.guilds.length) {
                $$('.dc-pane').forEach(p => { p.hidden = p.dataset.pane !== 'settings'; });
                $('#globalErr').hidden = false;
                $('#globalErr').innerHTML = '⚠ Der Bot ist noch auf keinem Server. <a href="' + esc(r.bot.invite) + '" target="_blank" rel="noopener noreferrer">Jetzt einladen ↗</a> und danach die Seite neu laden.';
                renderSettings();
                return;
            }
            loadChannels().then(() => tab(store.get('tab', 'commands')));
        }).catch(x => { $('#globalErr').hidden = false; $('#globalErr').textContent = '⚠ ' + x.message; });
    }
    $('#guildSel').addEventListener('change', e => {
        state.guild = e.target.value;
        state.loaded = {};
        api('settings_save', { guild: state.guild }).catch(() => {});
        loadChannels().then(() => tab(store.get('tab', 'commands')));
    });
    function loadChannels() {
        return api('channels').then(r => {
            state.channels = r.channels;
            const cats = r.channels.filter(c => c.type === 4);
            const writable = r.channels.filter(c => c.type === 0 || c.type === 5);
            const opt = c => '<option value="' + esc(c.id) + '">' + esc(c.icon + ' ' + c.name) + '</option>';
            const grouped = [...writable.filter(c => !c.parent).map(opt), ...cats.map(cat => { const k = writable.filter(c => c.parent === cat.id); return k.length ? '<optgroup label="' + esc(cat.name) + '">' + k.map(opt).join('') + '</optgroup>' : ''; })].join('');
            $$('.dc-chsel').forEach(s => {
                if (s.dataset.empty === undefined) s.dataset.empty = s.options[0] && s.options[0].value === '' ? s.options[0].textContent : '';
                const keep = s.value; s.innerHTML = (s.dataset.empty ? '<option value="">' + esc(s.dataset.empty) + '</option>' : '') + grouped; if (keep) s.value = keep;
            });
            $('#settingsForm select[name=channel]').value = state.defaultChannel || '';
            $$('.dc-catsel').forEach(s => { s.innerHTML = '<option value="">– keine –</option>' + cats.map(c => '<option value="' + esc(c.id) + '">' + esc(c.name) + '</option>').join(''); });
        }).catch(x => toast(x.message, true));
    }

    // =============== Rollen (für Auswahlfelder) ===============
    const ensureRoles = () => state.roles.length ? Promise.resolve() : api('roles').then(r => { state.roles = r.roles.filter(x => !x.everyone); });
    function fillRoleSelects() {
        $$('.dc-rolesel').forEach(s => { const keep = s.value; s.innerHTML = '<option value="">– keine –</option>' + state.roles.filter(r => !r.managed && !r.everyone).map(r => '<option value="' + esc(r.id) + '">' + esc(r.name) + '</option>').join(''); s.value = keep; });
    }
    // Discord-Markdown für die Vorschau der Befehls-Antworten (Text ist vorher maskiert)
    const md = s => esc(s).replace(/```([\s\S]+?)```/g, '<pre>$1</pre>').replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\*\*(.+?)\*\*/g, '<b>$1</b>').replace(/__(.+?)__/g, '<u>$1</u>')
        .replace(/\*(.+?)\*/g, '<i>$1</i>').replace(/~~(.+?)~~/g, '<s>$1</s>').replace(/\|\|(.+?)\|\|/g, '<span class="dc-spoiler">$1</span>').replace(/^&gt; (.*)$/gm, '<blockquote>$1</blockquote>')
        .replace(/\[([^\]]+)\]\((https:\/\/[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>').replace(/\n/g, '<br>');

    // =============== Einstellungen ===============
    function renderSettings() {
        const b = state.bot;
        if (!b) return;
        $('#botBox').innerHTML = '<div class="dc-mrow">' + img(b.avatar, 'dc-av lg') + '<b>' + esc(b.name) + '</b><small>ID ' + esc(b.id) + '</small></div><div class="dc-actions"><a class="btn btn-gold" href="' + esc(b.invite) + '" target="_blank" rel="noopener noreferrer">➕ Bot auf Server einladen ↗</a><button type="button" class="btn btn-sm" data-copy="' + esc(b.invite) + '">⧉ Link</button></div>';
    }
    $('#settingsForm').addEventListener('submit', e => { e.preventDefault(); api('settings_save', { channel: e.target.channel.value }).then(r => { toast(r.msg); state.defaultChannel = e.target.channel.value; }).catch(x => toast(x.message, true)); });
    $('#tokenForm').addEventListener('submit', e => { e.preventDefault(); api('setup_save', { token: e.target.token.value }).then(r => { toast(r.msg); setTimeout(() => location.reload(), 800); }).catch(x => toast(x.message, true)); });
    $('#removeBot').addEventListener('click', () => { if (confirm('Bot-Verbindung entfernen? Der Bot bleibt auf deinen Servern, die Zentrale kann ihn aber nicht mehr steuern.')) api('setup_remove').then(() => location.reload()).catch(x => toast(x.message, true)); });


    const cr = $('#cronReset');
    if (cr) cr.addEventListener('click', () => { if (confirm('Neuen Cron-Schlüssel erzeugen? Die alte Adresse funktioniert dann nicht mehr.')) api('cron_reset').then(r => { toast(r.msg); setTimeout(() => location.reload(), 800); }).catch(x => toast(x.message, true)); });

    // =============== Slash-Befehle ===============
    let cmdData = null;
    function loadCommands() {
        const setup = $('#cmdSetup');
        loading(setup);
        api('cmds').then(r => {
            cmdData = r;
            const ready = r.pubkey && r.app_id;
            const epOk = r.endpoint_set === r.endpoint;
            setup.innerHTML = '<div class="panel dc-cmdsetup"><div class="panel-title">⚙ Einrichtung</div><ol class="dc-steps">'
                + '<li class="' + (ready ? 'done' : '') + '">Anwendung erkennen ' + (ready ? '✔ <small>App-ID ' + esc(r.app_id) + '</small>' : '') + '</li>'
                + '<li class="' + (epOk ? 'done' : '') + '">Discord mitteilen, wohin Befehle geschickt werden – <b>Interactions Endpoint URL</b>:<div class="dc-cron"><code>' + esc(r.endpoint) + '</code><button type="button" class="btn btn-sm" data-copy="' + esc(r.endpoint) + '">⧉</button></div>'
                + (r.https ? '' : '<div class="dc-error">⚠ Diese Seite läuft gerade ohne HTTPS. Discord akzeptiert nur https://-Adressen – SSL beim Hoster aktivieren und die Zentrale über https:// öffnen.</div>')
                + (r.sodium ? '' : '<div class="dc-error">⚠ Auf dem Server fehlt die PHP-Erweiterung sodium (für die Signaturprüfung).</div>') + '</li>'
                + '<li class="' + (r.registered ? 'done' : '') + '">Befehle auf dem Server registrieren ' + (r.registered ? '✔ <small>zuletzt ' + esc(dt(r.registered)) + '</small>' : '') + '</li></ol>'
                + '<div class="dc-actions"><button type="button" class="btn btn-gold" id="botSetup">' + (epOk ? '⟳ Befehle neu registrieren' : '🚀 Automatisch einrichten') + '</button>'
                + (epOk ? '' : '<button type="button" class="btn btn-sm" id="botSetupManual" title="Wenn du die Adresse selbst im Developer-Portal eingetragen hast">Adresse selbst eingetragen</button>') + '</div>'
                + '<p class="dc-small">„Automatisch einrichten“ trägt die Adresse bei Discord ein (Discord prüft sie dabei sofort) und registriert die Befehle. Klappt das nicht, kopiere die Adresse ins Developer-Portal unter <b>General Information → Interactions Endpoint URL</b>.</p></div>';
            $('#botSetup').onclick = e => { e.target.disabled = true; api(epOk ? 'cmds_register' : 'bot_setup', { set_endpoint: epOk ? '' : '1' }).then(x => { toast(x.msg); loadCommands(); }).catch(x => { toast(x.message, true); e.target.disabled = false; }); };
            if ($('#botSetupManual')) $('#botSetupManual').onclick = () => api('bot_setup', {}).then(() => api('endpoint_confirm')).then(x => { toast('Befehle registriert.'); loadCommands(); }).catch(x => toast(x.message, true));
            const srcSel = (name, list, val) => '<select data-cdef="' + name + '">' + list.map(p => '<option value="' + esc(p) + '"' + (p === val ? ' selected' : '') + '>' + esc(r.providers[p]) + '</option>').join('') + '</select>';
            $('#cmdBuiltins').innerHTML = r.builtins.map(b => '<label class="dc-cmd' + (b.on ? '' : ' off') + '"><input type="checkbox" data-ctoggle="' + esc(b.name) + '"' + (b.on ? ' checked' : '') + '><span><code>/' + esc(b.name) + '</code>' + (b.nsfw ? ' <span class="dc-tag bad">18+</span>' : '') + '</span>'
                + '<small>' + esc(b.desc) + (b.options.length ? ' · ' + esc(b.options.join(', ')) : '') + '</small>' + (b.uses ? '<em>' + b.uses + '×</em>' : '') + '</label>').join('')
                + '<div class="dc-row" style="margin-top: 12px;"><div><label class="field">Standard-Quelle für /nsfw</label>' + srcSel('nsfw_default', r.sources_nsfw, r.nsfw_default) + '</div><div><label class="field">Standard-Quelle für /bild</label>' + srcSel('sfw_default', r.sources_sfw, r.sfw_default) + '</div></div>'
                + '<p class="dc-small">/nsfw funktioniert nur in altersbeschränkten Kanälen (Discord blendet ihn woanders sogar aus). Darstellungen Minderjähriger sind immer gesperrt. API-Schlüssel für Rule34/Gelbooru trägst du in der <a href="nsfw.php">NSFW-Galerie</a> unter Einstellungen ein.</p>';
            $('#cmdCustom').innerHTML = r.custom.length ? r.custom.map(c => '<div class="dc-sitem"><div><b><code>/' + esc(c.name) + '</code></b>' + (c.nsfw ? ' <span class="dc-tag bad">18+</span>' : '') + (c.ephemeral ? ' <span class="dc-tag">nur für Aufrufende</span>' : '') + '<small>' + esc(c.desc || '') + ' · ' + (c.uses || 0) + '× benutzt</small><small>' + esc(c.response.slice(0, 120)) + '</small></div>'
                + '<span class="dc-macts"><button type="button" data-cedit="' + esc(c.name) + '" title="Bearbeiten">✎</button><button type="button" class="bad" data-cdel="' + esc(c.name) + '" title="Löschen">🗑</button></span></div>').join('') : '<div class="dc-empty">Noch keine eigenen Befehle – z. B. /regeln, /discord, /hug {user}.</div>';
            $('#cmdTestSel').innerHTML = r.builtins.filter(b => b.on).concat(r.custom).map(b => '<option value="' + esc(b.name) + '">/' + esc(b.name) + '</option>').join('');
            $('#cmdLog').innerHTML = r.log.length ? r.log.map(l => '<div class="dc-audit' + (l.ok ? '' : ' bad') + '"><time>' + esc(dt(l.ts)) + '</time><b>/' + esc(l.what) + '</b><span>' + esc(l.user) + (l.note ? ' · ' + esc(l.note) : '') + '</span></div>').join('') : '<div class="dc-empty">Noch keine Benutzung.</div>';
        }).catch(fail(setup));
    }
    $('#cmdBuiltins').addEventListener('change', e => {
        const t = e.target.closest('[data-ctoggle]'), d = e.target.closest('[data-cdef]');
        if (t) api('cmd_toggle', { name: t.dataset.ctoggle, on: t.checked ? '1' : '' }).then(r => { toast(r.msg); t.closest('.dc-cmd').classList.toggle('off', !t.checked); }).catch(x => toast(x.message, true));
        if (d) api('cmd_defaults', { [d.dataset.cdef]: d.value }).then(r => toast(r.msg)).catch(x => toast(x.message, true));
    });
    function cmdModal(c) {
        openModal('<h2>' + (c ? '✎ /' + esc(c.name) : '✨ Eigener Befehl') + '</h2><form id="cmdForm"><div class="dc-row"><div><label class="field">Name (ohne /)</label><input type="text" name="name" maxlength="32" required placeholder="regeln"></div><div><label class="field">Beschreibung</label><input type="text" name="desc" maxlength="100" placeholder="Zeigt die Server-Regeln"></div></div>'
            + '<label class="field">Antwort</label><textarea name="response" rows="5" maxlength="2000" required placeholder="{user} knuddelt {text}! 🤗"></textarea>'
            + '<label class="dc-check"><input type="checkbox" name="embed" value="1" id="cEmbed"> als Infobox</label><div id="cEmbedF" hidden><div class="dc-row"><div><label class="field">Titel</label><input type="text" name="title" maxlength="256"></div><div style="max-width:110px"><label class="field">Farbe</label><input type="color" name="color" value="#5865f2"></div></div></div>'
            + '<label class="field">Bild/GIF (optional)</label><input type="text" name="image" placeholder="https://…/bild.gif">'
            + '<label class="dc-check"><input type="checkbox" name="ephemeral" value="1"> Antwort nur für die aufrufende Person sichtbar</label><label class="dc-check"><input type="checkbox" name="nsfw" value="1"> 🔞 nur in altersbeschränkten Kanälen</label>'
            + '<div class="dc-actions"><button class="btn btn-gold">Speichern</button></div></form>');
        const f = $('#cmdForm');
        if (c) { ['name', 'desc', 'response', 'title', 'image'].forEach(k => { f[k].value = c[k] || ''; }); f.embed.checked = !!c.embed; f.ephemeral.checked = !!c.ephemeral; f.nsfw.checked = !!c.nsfw; f.color.value = '#' + Number(c.color || 0x5865f2).toString(16).padStart(6, '0'); }
        const sync = () => { $('#cEmbedF').hidden = !f.embed.checked; };
        f.embed.addEventListener('change', sync); sync();
        f.addEventListener('submit', ev => { ev.preventDefault(); postForm('cmd_save', f, { old: c ? c.name : '' }).then(r => { toast(r.msg); closeModal(); loadCommands(); }).catch(x => toast(x.message, true)); });
    }
    $('#cmdNew').addEventListener('click', () => cmdModal(null));
    $('#cmdCustom').addEventListener('click', e => {
        const ed = e.target.closest('[data-cedit]'), del = e.target.closest('[data-cdel]');
        if (ed) cmdModal(cmdData.custom.find(c => c.name === ed.dataset.cedit));
        if (del && confirm('/' + del.dataset.cdel + ' löschen?')) api('cmd_delete', { name: del.dataset.cdel }).then(r => { toast(r.msg); loadCommands(); }).catch(x => toast(x.message, true));
    });
    // Discord-Markdown inkl. <t:…>-Zeitstempel und Erwähnungen für die Test-Vorschau
    const dcText = s => md(String(s || '')).replace(/&lt;t:(\d+)(?::([tTdDfFR]))?&gt;/g, (m, t, f) => '<span class="dc-ts">' + esc(f === 'R' ? relTime(+t) : dt(+t)) + '</span>')
        .replace(/&lt;@!?(\d+)&gt;/g, '<span class="dc-mention">@Du</span>').replace(/&lt;@&amp;(\d+)&gt;/g, (m, id) => '<span class="dc-mention">@' + esc((state.roles.find(r => r.id === id) || {}).name || 'Rolle') + '</span>').replace(/&lt;#(\d+)&gt;/g, '<span class="dc-mention">#Kanal</span>');
    const relTime = t => { const d = t - Date.now() / 1000, a = Math.abs(d), u = a < 3600 ? [Math.round(a / 60), 'Minute', 'Minuten'] : a < 86400 ? [Math.round(a / 3600), 'Stunde', 'Stunden'] : [Math.round(a / 86400), 'Tag', 'Tagen']; return (d > 0 ? 'in ' : 'vor ') + u[0] + ' ' + (u[0] === 1 ? u[1] : u[2]); };
    function renderResponse(d) {
        const btn = (d.components || []).flatMap(r => r.components || []);
        return '<div class="dc-pmsg">' + img(state.bot && state.bot.avatar, 'dc-av') + '<div><div class="dc-pname">' + esc(state.bot ? state.bot.name : 'Bot') + ' <span class="dc-botbadge">BOT</span>' + (d.flags & 64 ? ' <small>👁 nur für dich sichtbar</small>' : '') + '</div>'
            + (d.content ? '<div class="dc-ptext">' + dcText(d.content) + '</div>' : '')
            + (d.embeds || []).map(e => '<div class="dc-embed" style="--ec:#' + Number(e.color || 0x4f545c).toString(16).padStart(6, '0') + '">' + (e.thumbnail && /^https:/.test(e.thumbnail.url) ? '<img class="dc-ethumb" src="' + esc(e.thumbnail.url) + '" alt="" referrerpolicy="no-referrer">' : '')
                + (e.title ? '<div class="dc-etitle">' + esc(e.title) + '</div>' : '') + (e.description ? '<div class="dc-edesc">' + dcText(e.description) + '</div>' : '')
                + (e.fields ? '<div class="dc-efields">' + e.fields.map(x => '<div class="' + (x.inline ? 'in' : '') + '"><b>' + esc(x.name) + '</b><span>' + dcText(x.value) + '</span></div>').join('') + '</div>' : '')
                + (e.image && /^https?:/.test(e.image.url) ? '<img class="dc-eimage" src="' + esc(e.image.url) + '" alt="" referrerpolicy="no-referrer">' : '') + (e.footer ? '<div class="dc-efooter">' + esc(e.footer.text) + '</div>' : '') + '</div>').join('')
            + (d.poll ? '<div class="dc-poll"><b>📊 ' + esc(d.poll.question.text) + '</b>' + d.poll.answers.map(a => '<div class="dc-pans"><span>' + esc(((a.poll_media.emoji || {}).name || '') + ' ' + a.poll_media.text) + '</span></div>').join('') + '</div>' : '')
            + (btn.length ? '<div class="dc-btns">' + btn.map(b => '<span class="dc-btn s' + b.style + '">' + esc(((b.emoji || {}).name || '') + ' ' + (b.label || '')) + '</span>').join('') + '</div>' : '') + '</div></div>';
    }
    $('#cmdTest').addEventListener('submit', e => {
        e.preventDefault();
        const opts = {};
        (e.target.opts.value.match(/(\w+)=("[^"]*"|\S+)/g) || []).forEach(p => { const i = p.indexOf('='); opts[p.slice(0, i)] = p.slice(i + 1).replace(/^"|"$/g, ''); });
        const out = $('#cmdTestOut');
        out.innerHTML = '<div class="dc-loading">…</div>';
        api('cmd_test', { name: e.target.name.value, options: JSON.stringify(opts) }).then(r => { out.innerHTML = renderResponse(r.response); }).catch(x => { out.innerHTML = '<div class="dc-error">⚠ ' + esc(x.message) + '</div>'; });
    });

    // =============== Rollen-Knöpfe ===============
    let panels = [];
    const STYLES = { 1: 'Blau', 2: 'Grau', 3: 'Grün', 4: 'Rot' };
    function panelRow(b) {
        const r = document.createElement('div');
        r.className = 'dc-field dc-pfield';
        r.innerHTML = '<select name="b_role[]" class="dc-prole"></select><input type="text" name="b_emoji[]" placeholder="🦊" maxlength="64" title="Emoji"><input type="text" name="b_label[]" placeholder="Beschriftung" maxlength="80">'
            + '<select name="b_style[]">' + Object.entries(STYLES).map(([k, v]) => '<option value="' + k + '">' + v + '</option>').join('') + '</select><button type="button" class="dc-x" title="Entfernen">×</button>';
        r.querySelector('select').innerHTML = state.roles.filter(x => !x.managed && !x.everyone).map(x => '<option value="' + esc(x.id) + '">' + esc(x.name) + '</option>').join('');
        if (b) { r.querySelector('.dc-prole').value = b.role; r.querySelector('[name="b_emoji[]"]').value = b.emoji || ''; r.querySelector('[name="b_label[]"]').value = b.label; r.querySelector('[name="b_style[]"]').value = String(b.style || 2); }
        else r.querySelector('[name="b_label[]"]').value = (state.roles.find(x => x.id === r.querySelector('.dc-prole').value) || {}).name || '';
        r.querySelector('.dc-prole').addEventListener('change', e => { const l = r.querySelector('[name="b_label[]"]'); if (!l.dataset.touched) l.value = e.target.selectedOptions[0].textContent; });
        r.querySelector('[name="b_label[]"]').addEventListener('input', e => { e.target.dataset.touched = '1'; });
        r.querySelector('.dc-x').onclick = () => r.parentNode.removeChild(r);
        $('#panelRows').append(r);
    }
    function resetPanelForm() { const f = $('#panelForm'); f.reset(); f.id.value = ''; $('#panelRows').innerHTML = ''; $('#panelFormTitle').textContent = '🎛 Rollen-Knöpfe erstellen'; $('#panelReset').hidden = true; }
    function loadPanels() {
        const box = $('#panelList');
        loading(box);
        ensureRoles().then(() => api('panels')).then(r => {
            panels = r.panels.filter(p => !p.guild || p.guild === state.guild);
            if (!$$('#panelRows .dc-field').length) panelRow();
            const chName = id => (state.channels.find(c => c.id === id) || {}).name || id;
            const roleName = id => (state.roles.find(x => x.id === id) || {}).name || '?';
            box.innerHTML = panels.length ? panels.map(p => '<div class="dc-sitem"><div><b>' + esc(p.title) + '</b><small>#' + esc(chName(p.channel)) + ' · ' + esc({ toggle: 'an/aus', unique: 'nur eine', add: 'nur hinzufügen' }[p.mode]) + '</small><div class="dc-roles">'
                + p.buttons.map(b => '<span class="dc-role">' + esc((b.emoji ? b.emoji + ' ' : '') + b.label) + ' → ' + esc(roleName(b.role)) + '</span>').join('') + '</div></div>'
                + '<span class="dc-macts"><button type="button" data-pedit="' + esc(p.id) + '" title="Bearbeiten">✎</button><button type="button" class="bad" data-pdel="' + esc(p.id) + '" title="Löschen">🗑</button></span></div>').join('')
                : '<div class="dc-empty">Noch keine Rollen-Knöpfe.</div>';
        }).catch(fail(box));
    }
    $('#panelAdd').addEventListener('click', () => { if ($$('#panelRows .dc-field').length >= 25) return toast('Höchstens 25 Knöpfe.', true); panelRow(); });
    $('#panelReset').addEventListener('click', resetPanelForm);
    $('#panelForm').addEventListener('submit', e => { e.preventDefault(); postForm('panel_save', e.target).then(r => { toast(r.msg); resetPanelForm(); loadPanels(); }).catch(x => toast(x.message, true)); });
    $('#panelList').addEventListener('click', e => {
        const ed = e.target.closest('[data-pedit]'), del = e.target.closest('[data-pdel]');
        if (ed) {
            const p = panels.find(x => x.id === ed.dataset.pedit), f = $('#panelForm');
            f.id.value = p.id; f.channel.value = p.channel; f.title.value = p.title; f.desc.value = p.desc; f.mode.value = p.mode; f.color.value = '#' + Number(p.color).toString(16).padStart(6, '0');
            $('#panelRows').innerHTML = ''; p.buttons.forEach(panelRow);
            $('#panelFormTitle').textContent = '✎ Rollen-Knöpfe bearbeiten'; $('#panelReset').hidden = false;
            f.scrollIntoView({ behavior: 'smooth' });
        }
        if (del) { const msg = confirm('Auch die Nachricht in Discord löschen?\n(OK = ja, Abbrechen = nur aus der Liste entfernen)'); api('panel_delete', { id: del.dataset.pdel, message: msg ? '1' : '' }).then(r => { toast(r.msg); loadPanels(); }).catch(x => toast(x.message, true)); }
    });

    // =============== Automatik ===============
    let autoData = null;
    function loadAuto() {
        const list = $('#apList');
        loading(list);
        ensureRoles().then(() => { fillRoleSelects(); return api('auto'); }).then(r => {
            autoData = r;
            const f = $('#welcomeForm'), w = r.welcome;
            ['on', 'embed', 'bye_on'].forEach(k => { f[k].checked = !!w[k]; });
            ['channel', 'bye_channel', 'autorole', 'text', 'bye_text', 'color'].forEach(k => { f[k].value = w[k] || ''; });
            const chName = id => (state.channels.find(c => c.id === id) || {}).name || id;
            list.innerHTML = r.autoposts.length ? r.autoposts.map(a => '<div class="dc-sitem' + (a.paused ? ' paused' : '') + '"><div><b>' + (a.kind === 'rss' ? '📡 ' : (a.rating !== 'safe' ? '🔞 ' : '🖼 ')) + esc(a.name) + '</b>'
                + '<small>#' + esc(chName(a.channel)) + ' · alle ' + (a.interval >= 60 ? Math.round(a.interval / 60 * 10) / 10 + ' h' : a.interval + ' min') + ' · ' + (a.count || 0) + ' Posts' + (a.last_post ? ' · zuletzt ' + esc(dt(a.last_post)) : '') + (a.paused ? ' · ⏸ pausiert' : ' · nächster ' + esc(dt(a.next_at))) + '</small>'
                + (a.last_error ? '<small class="bad">⚠ ' + esc(a.last_error) + '</small>' : '') + '</div><span class="dc-macts"><button type="button" data-apact="autopost_now" data-id="' + esc(a.id) + '" title="Jetzt posten">📨</button><button type="button" data-apedit="' + esc(a.id) + '" title="Bearbeiten">✎</button>'
                + '<button type="button" data-apact="autopost_toggle" data-id="' + esc(a.id) + '" title="' + (a.paused ? 'Fortsetzen' : 'Pausieren') + '">' + (a.paused ? '▶' : '⏸') + '</button><button type="button" class="bad" data-apact="autopost_delete" data-id="' + esc(a.id) + '" title="Löschen">🗑</button></span></div>').join('')
                : '<div class="dc-empty">Keine Auto-Posts.</div>';
            $('#autoCron').innerHTML = 'Begrüßung, Auto-Posts und geplante Nachrichten laufen über diese Adresse – alle 5 Minuten aufrufen lassen (Cronjob beim Hoster oder cron-job.org):<div class="dc-cron"><code>' + esc(r.cron) + '</code><button type="button" class="btn btn-sm" data-copy="' + esc(r.cron) + '">⧉</button></div>'
                + (r.cron_last ? 'Zuletzt gelaufen: ' + esc(dt(r.cron_last)) : 'Noch nie gelaufen.');
        }).catch(fail(list));
    }
    $('#welcomeForm').addEventListener('submit', e => { e.preventDefault(); postForm('welcome_save', e.target).then(r => toast(r.msg)).catch(x => toast(x.message, true)); });
    $('#welcomeTest').addEventListener('click', () => api('welcome_test').then(r => toast(r.msg)).catch(x => toast(x.message, true)));
    $('#welcomeRun').addEventListener('click', () => api('welcome_run').then(r => toast(r.msg)).catch(x => toast(x.message, true)));
    function apModal(a) {
        const r = autoData;
        const chOpts = state.channels.filter(c => c.type === 0 || c.type === 5).map(c => '<option value="' + esc(c.id) + '" data-nsfw="' + (c.nsfw ? 1 : '') + '">#' + esc(c.name) + (c.nsfw ? ' 🔞' : '') + '</option>').join('');
        openModal('<h2>' + (a ? '✎ Auto-Post' : '📡 Neuer Auto-Post') + '</h2><form id="apForm"><input type="hidden" name="id"><div class="dc-row"><div><label class="field">Art</label><select name="kind"><option value="images">🖼 Bilder-API</option><option value="rss">📡 RSS-/Atom-Feed</option></select></div><div><label class="field">Name</label><input type="text" name="name" maxlength="80" placeholder="optional"></div></div>'
            + '<label class="field">Kanal</label><select name="channel" required>' + chOpts + '</select>'
            + '<div data-ap="images"><div class="dc-row"><div><label class="field">Quelle</label><select name="provider">' + Object.entries(r.providers).map(([k, p]) => '<option value="' + esc(k) + '">' + esc(p.name) + '</option>').join('') + '</select></div>'
            + '<div><label class="field">Inhalt</label><select name="rating">' + Object.entries(r.ratings).map(([k, l]) => '<option value="' + esc(k) + '">' + esc(l) + '</option>').join('') + '</select></div></div>'
            + '<label class="field">Tags bzw. Kategorie</label><input type="text" name="q" placeholder="z. B. fox solo score:>100">'
            + (r.saved.length ? '<select id="apSaved"><option value="">📌 aus gespeicherter Suche der NSFW-Galerie …</option>' + r.saved.map((s, i) => '<option value="' + i + '">' + esc(s.name) + '</option>').join('') + '</select>' : '')
            + '<label class="field">Kommentar zum Bild (optional)</label><input type="text" name="note" maxlength="300"></div>'
            + '<div data-ap="rss" hidden><label class="field">Feed-Adresse</label><input type="text" name="url" placeholder="https://…/feed.xml"></div>'
            + '<label class="field">Wie oft</label><select name="interval"><option value="30">alle 30 Minuten</option><option value="60">stündlich</option><option value="180">alle 3 Stunden</option><option value="240" selected>alle 4 Stunden</option><option value="720">alle 12 Stunden</option><option value="1440">täglich</option><option value="10080">wöchentlich</option></select>'
            + '<label class="dc-check"><input type="checkbox" name="now" value="1" checked> gleich den ersten Beitrag senden</label><p class="dc-small" id="apHint"></p><div class="dc-actions"><button class="btn btn-gold">Speichern</button></div></form>');
        const f = $('#apForm');
        const sync = () => {
            $$('[data-ap]', f).forEach(d => { d.hidden = d.dataset.ap !== f.kind.value; });
            const p = r.providers[f.provider.value] || {};
            $$('option', f.rating).forEach(o => { o.disabled = (!p.nsfw && o.value !== 'safe') || (!p.sfw && o.value === 'safe'); });
            if (f.rating.selectedOptions[0].disabled) f.rating.value = p.sfw ? 'safe' : 'nsfw';
            const ns = f.kind.value === 'images' && f.rating.value !== 'safe', chN = f.channel.selectedOptions[0] && f.channel.selectedOptions[0].dataset.nsfw;
            $('#apHint').innerHTML = ns && !chN ? '<span class="bad">⚠ NSFW geht nur in altersbeschränkte Kanäle (🔞).</span>' : ns ? '🔞 Darstellungen Minderjähriger sind immer gesperrt.' : '';
        };
        ['kind', 'provider', 'rating', 'channel'].forEach(k => f[k].addEventListener('change', sync));
        if ($('#apSaved')) $('#apSaved').addEventListener('change', e => { const s = r.saved[+e.target.value]; if (!s) return; f.provider.value = s.provider; f.rating.value = s.rating; f.q.value = s.q; if (!f.name.value) f.name.value = s.name; sync(); });
        if (a) { ['id', 'kind', 'name', 'channel', 'provider', 'rating', 'q', 'note', 'url', 'interval'].forEach(k => { if (a[k] !== undefined) f[k].value = a[k]; }); f.now.checked = false; }
        else { f.rating.value = 'safe'; f.provider.value = 'e926'; }
        sync();
        f.addEventListener('submit', ev => { ev.preventDefault(); const b = f.querySelector('button'); b.disabled = true; postForm('autopost_save', f).then(x => { toast(x.msg); closeModal(); loadAuto(); }).catch(x => { toast(x.message, true); b.disabled = false; loadAuto(); }); });
    }
    $('#apNew').addEventListener('click', () => apModal(null));
    $('#apList').addEventListener('click', e => {
        const b = e.target.closest('[data-apact]'), ed = e.target.closest('[data-apedit]');
        if (ed) apModal(autoData.autoposts.find(a => a.id === ed.dataset.apedit));
        if (!b || (b.dataset.apact === 'autopost_delete' && !confirm('Auto-Post löschen?'))) return;
        b.disabled = true;
        api(b.dataset.apact, { id: b.dataset.id }).then(r => { toast(r.msg); loadAuto(); }).catch(x => { toast(x.message, true); loadAuto(); });
    });

    init();
})();
