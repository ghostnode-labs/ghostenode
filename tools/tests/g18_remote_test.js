// SPDX-License-Identifier: AGPL-3.0-only
// Tests: Ghost18 E5 – Fernsteuerung von Browser zu Browser (assets/js/g18-remote-core.js) über den Treiber aus E4 (assets/js/g18-toys-core.js)
// mit dem virtuellen Spielzeug. Signatur (ECDSA P-256, WebCrypto), Wiederholung, Frische, Zähler, Absender, Werte-Grenzen, Höchststärken,
// Einwilligung/Herzschlag/Not-Aus über G18Toys.command, Stopp immer, Totmann der Gegenseite, Widerruf, Rot. Keine echten Geräte, kein Netz.
//   node tools/tests/g18_remote_test.js
'use strict';
const assert = require('assert');
const path = require('path');
const G = require(path.join(__dirname, '..', '..', 'assets', 'js', 'g18-toys-core.js'));
const R = require(path.join(__dirname, '..', '..', 'assets', 'js', 'g18-remote-core.js'));

if (!globalThis.crypto || !globalThis.crypto.subtle) { console.log('--   Node ohne WebCrypto – übersprungen'); process.exit(0); }

let fails = 0, n = 0;
async function t(name, fn) { n++; try { await fn(); console.log('ok   ' + name); } catch (e) { fails++; console.log('FAIL ' + name + '\n     ' + (e && e.stack || e).toString().split('\n').slice(0, 3).join('\n     ')); } }
const noTimers = { setInterval: () => 1, clearInterval: () => {}, setTimeout: () => 1, clearTimeout: () => {} };

(async () => {
    let clock = 1_800_000_000_000;
    const now = () => clock;
    const GID = 'a1b2c3d4e5f6a7b8c9d0', GID2 = '0123456789abcdef0123';
    const FROM = 'f'.repeat(64), FROM2 = 'e'.repeat(64);

    // Treiber mit virtuellem Spielzeug, Herzschlag frisch, Einwilligung „Fernsteuerung“, Zentrale 80 %
    async function setup(opt = {}) {
        const drv = new G.Driver({ section: 'remote', consent: { remote: true }, max: 0.8, beatMs: 5000, now, timers: noTimers });
        const vc = new G.VirtualClient(); drv.use(vc); await vc.connect();
        await drv.beat({ ok: true, max: opt.zmax === undefined ? 80 : opt.zmax, consent: opt.consent || { remote: 1 } });
        const kp = await R.genKey();
        const rec = new R.Receiver(drv, { now, timers: noTimers, Player: G.Player, patternFn: id => (G.BUILTIN[id] ? G.patternFn(id) : null), rmax: opt.rmax === undefined ? 0.5 : opt.rmax });
        rec.v.start = clock - 1;
        const grants = [{ id: GID, status: 'aktiv', ready: true, pub: kp.pub, cap: opt.cap === undefined ? 40 : opt.cap, expires: 0, from: FROM, name: 'Ben' }];
        await rec.setGrants(grants);
        rec.start();
        const sg = new R.Signer(kp.priv, GID, { now });
        const level = () => Math.max(0, ...Object.keys(vc.levels).filter(k => k.includes(':s')).map(k => vc.levels[k]));
        return { drv, vc, kp, rec, sg, level, grants };
    }

    await t('Schlüssel: privater Schlüssel nicht extrahierbar, öffentlicher 65 Byte (Base64url), Fingerabdruck 16 Hex', async () => {
        const kp = await R.genKey();
        assert.strictEqual(kp.priv.extractable, false);
        assert.strictEqual(R.unb64u(kp.pub).length, 65); assert.strictEqual(R.unb64u(kp.pub)[0], 4);
        assert.match(await R.kidOf(kp.pub), /^[0-9a-f]{16}$/);
        await assert.rejects(() => crypto.subtle.exportKey('pkcs8', kp.priv));
    });

    await t('gültiger Befehl „set“ → Stärke = min(Wert, Obergrenze der Freigabe, eigene Fern-Höchststärke, Zentrale)', async () => {
        const s = await setup({ cap: 40, rmax: 0.5 });
        const r = await s.rec.handle(await s.sg.sign('set', { lv: 1 }), FROM);
        assert.ok(r.ok, JSON.stringify(r));
        assert.ok(s.level() <= 0.4 + 1e-9 && s.level() >= 0.35, 'Freigabe 40 %: ' + s.level());
        clock += 10;
        const s2 = await setup({ cap: 100, rmax: 0.3 });
        await s2.rec.handle(await s2.sg.sign('set', { lv: 1 }), FROM);
        assert.ok(s2.level() <= 0.3 + 1e-9 && s2.level() > 0.2, 'Fern-Höchststärke 30 %: ' + s2.level());
        clock += 10;
        const s3 = await setup({ cap: 100, rmax: 1, zmax: 20 });
        await s3.rec.handle(await s3.sg.sign('set', { lv: 1 }), FROM);
        assert.ok(s3.level() <= 0.2 + 1e-9, 'Zentrale 20 %: ' + s3.level());
    });

    await t('Wiederholung (gleicher Befehl zweimal) abgelehnt, Zähler muss steigen', async () => {
        const s = await setup();
        const m = await s.sg.sign('set', { lv: 0.2 });
        assert.ok((await s.rec.handle(m, FROM)).ok);
        const r2 = await s.rec.handle(JSON.parse(JSON.stringify(m)), FROM);
        assert.ok(!r2.ok && /doppelt/.test(r2.why), JSON.stringify(r2));
        const old = Object.assign({}, m, { n: m.n - 5 });
        assert.ok(!(await s.rec.handle(old, FROM)).ok);
    });

    await t('Frische: älter als 10 s oder > 10 s in der Zukunft abgelehnt', async () => {
        const s = await setup();
        const m = await s.sg.sign('set', { lv: 0.2 });
        clock += 10_001;
        const r = await s.rec.handle(m, FROM);
        assert.ok(!r.ok && /alt|Uhrzeit/.test(r.why), JSON.stringify(r));
        const fut = new R.Signer(s.kp.priv, GID, { now: () => clock + 20_000 });
        assert.ok(!(await s.rec.handle(await fut.sign('set', { lv: 0.1 }), FROM)).ok);
        clock += 10;
    });

    await t('Befehle von vor dem Laden der Empfänger-Seite gelten nie (Zähler ≤ Startzeit)', async () => {
        const s = await setup();
        const m = await s.sg.sign('set', { lv: 0.2 });
        s.rec.v.start = clock + 1;   // Seite „neu geladen“
        assert.ok(!(await s.rec.handle(m, FROM)).ok);
        clock += 10;
    });

    await t('Signatur: veränderter Wert, fremder Schlüssel, falscher Absender, fremde Freigabe → abgelehnt', async () => {
        const s = await setup();
        const m = await s.sg.sign('set', { lv: 0.1 });
        assert.ok(!(await s.rec.handle(Object.assign({}, m, { a: { lv: 0.9 } }), FROM)).ok, 'Wert geändert');
        const other = await R.genKey(), sg2 = new R.Signer(other.priv, GID, { now });
        const r = await s.rec.handle(await sg2.sign('set', { lv: 0.3 }), FROM);
        assert.ok(!r.ok && /Signatur/.test(r.why), JSON.stringify(r));
        assert.ok(/Absender/.test((await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM2)).why), 'Absender');
        const sg3 = new R.Signer(s.kp.priv, GID2, { now });
        assert.ok(/Freigabe/.test((await s.rec.handle(await sg3.sign('set', { lv: 0.3 }), FROM)).why), 'fremde Freigabe');
        assert.ok(!(await s.rec.handle(Object.assign({}, m, { s: '' }), FROM)).ok, 'ohne Signatur');
        assert.ok(!(await s.rec.handle(Object.assign({}, m, { a: { lv: 5 } }), FROM)).ok, 'Werte außerhalb (auch signiert nie)');
        assert.strictEqual(s.level(), 0, 'nichts ausgeführt');
    });

    await t('Stopp geht immer – auch unsigniert, auch bei Rot oder Empfang aus', async () => {
        const s = await setup();
        await s.rec.handle(await s.sg.sign('set', { lv: 0.4 }), FROM);
        assert.ok(s.level() > 0);
        const r = await s.rec.handle({ c: 'stop' }, 'x');
        assert.ok(r.ok); assert.strictEqual(s.level(), 0);
        assert.ok(s.vc.log.some(x => x.StopAllDevices), 'StopAllDevices geschickt');
    });

    await t('Ausführung nur über G18Toys.command: ohne Einwilligung, ohne Herzschlag, bei Not-Aus, versteckt → nichts', async () => {
        const s = await setup({ consent: { toys: 1 } });   // keine Einwilligung „remote“
        const r = await s.rec.handle(await s.sg.sign('set', { lv: 0.5 }), FROM);
        assert.ok(!r.ok && /Einwilligung/.test(r.why), JSON.stringify(r)); assert.strictEqual(s.level(), 0);
        clock += 10;
        const s2 = await setup();
        clock += 6000;   // Herzschlag weg
        const r2 = await s2.rec.handle(await s2.sg.sign('set', { lv: 0.5 }), FROM);
        assert.ok(!r2.ok, JSON.stringify(r2)); assert.strictEqual(s2.level(), 0);
        const s3 = await setup();
        await s3.drv.beat({ ok: false, why: 'panik' });
        const r3 = await s3.rec.handle(await s3.sg.sign('set', { lv: 0.5 }), FROM);
        assert.ok(!r3.ok && /Not-Aus/.test(r3.why), JSON.stringify(r3));
        const s4 = await setup();
        s4.drv.hidden = true;
        assert.ok(!(await s4.rec.handle(await s4.sg.sign('set', { lv: 0.5 }), FROM)).ok);
        clock += 10;
    });

    await t('echte Geräte brauchen zusätzlich die Einwilligung „Spielzeug“ (Test-Modus nicht)', async () => {
        const drv = new G.Driver({ consent: { remote: true }, max: 1, now, timers: noTimers });
        const fake = { connected: () => true, virtual: false, list: () => [], on() {}, stopAll: () => Promise.resolve() };
        drv.use(fake); await drv.beat({ ok: true, max: 100, consent: { remote: 1 } });
        assert.match(drv.reason('remote'), /Spielzeug/);
    });

    await t('Totmann der Gegenseite: ohne Lebenszeichen ≤ 5 s → alles gestoppt; „ping“ hält am Leben', async () => {
        const s = await setup();
        await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM);
        clock += 3000; await s.rec.handle(await s.sg.sign('ping'), FROM); await s.drv.beat({ ok: true, max: 80, consent: { remote: 1 } });
        clock += 3000; s.rec.tick();
        assert.ok(s.level() > 0, 'ping hält');
        clock += 5001; s.rec.tick();
        await new Promise(r => setImmediate(r));
        assert.strictEqual(s.level(), 0, 'nach 5 s ohne Lebenszeichen gestoppt');
    });

    await t('Widerruf / gesenkte Obergrenze / neuer Schlüssel → sofort Stopp; danach keine Befehle mehr', async () => {
        const s = await setup();
        await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM);
        const removed = await s.rec.setGrants([]);
        assert.deepStrictEqual(removed, [GID]); assert.strictEqual(s.level(), 0);
        assert.ok(!(await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM)).ok);
        clock += 10;
        const s2 = await setup({ cap: 50 });
        await s2.rec.handle(await s2.sg.sign('set', { lv: 0.3 }), FROM);
        await s2.rec.setGrants([Object.assign({}, s2.grants[0], { cap: 20 })]);
        assert.strictEqual(s2.level(), 0, 'gesenkt → Stopp');
        const r = await s2.rec.handle(await s2.sg.sign('set', { lv: 1 }), FROM);
        assert.ok(r.ok && s2.level() <= 0.2 + 1e-9, 'neue Obergrenze gilt: ' + s2.level());
        await s2.rec.setGrants([Object.assign({}, s2.grants[0], { cap: 20, status: 'beendet' })]);
        assert.strictEqual(s2.level(), 0);
        clock += 10;
    });

    await t('abgelaufene Freigabe und nicht „ready“ (Gegenseite ohne Tor) werden nicht angenommen', async () => {
        const s = await setup();
        await s.rec.setGrants([Object.assign({}, s.grants[0], { expires: Math.floor(clock / 1000) + 1 })]);
        clock += 2000;
        assert.match((await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM)).why, /abgelaufen/);
        await s.rec.setGrants([Object.assign({}, s.grants[0], { ready: false })]);
        assert.match((await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM)).why, /Freigabe/);
    });

    await t('Rot (Safeword): stoppt und sperrt bis Grün; Empfang aus: nichts', async () => {
        const s = await setup();
        await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM);
        s.rec.setRed(true); await new Promise(r => setImmediate(r));
        assert.strictEqual(s.level(), 0);
        assert.match((await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM)).why, /Rot/);
        s.rec.setRed(false);
        assert.ok((await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM)).ok);
        await s.rec.stop('aus');
        assert.strictEqual(s.level(), 0);
        assert.match((await s.rec.handle(await s.sg.sign('set', { lv: 0.3 }), FROM)).why, /aus/);
    });

    await t('Muster: nur eingebaute, Stärke ≤ Obergrenze; unbekannte abgelehnt', async () => {
        const s = await setup({ cap: 30, rmax: 1 });
        const r = await s.rec.handle(await s.sg.sign('pattern', { id: 'puls', speed: 1, strength: 1, seconds: 10 }), FROM);
        assert.ok(r.ok, JSON.stringify(r));
        await new Promise(res => setImmediate(res));
        assert.ok(s.level() > 0 && s.level() <= 0.3 + 1e-9, 'Muster gekappt: ' + s.level());
        assert.ok(!(await s.rec.handle(await s.sg.sign('pattern', { id: 'gibtsnicht' }), FROM)).ok);
        await assert.rejects(() => s.sg.sign('pattern', { id: 't;loop;0,0;1,100' }));
        await s.rec.handle({ c: 'stop' });
        assert.strictEqual(s.level(), 0);
    });

    await t('zwei Steuernde: solange eine Person aktiv ist, wird die andere abgewiesen', async () => {
        const s = await setup();
        const kp2 = await R.genKey();
        await s.rec.setGrants([s.grants[0], { id: GID2, status: 'aktiv', ready: true, pub: kp2.pub, cap: 40, expires: 0, from: FROM2, name: 'Cleo' }]);
        await s.rec.handle(await s.sg.sign('set', { lv: 0.2 }), FROM);
        const sg2 = new R.Signer(kp2.priv, GID2, { now });
        assert.match((await s.rec.handle(await sg2.sign('set', { lv: 0.3 }), FROM2)).why, /anderes/);
        clock += 5001; await s.drv.beat({ ok: true, max: 80, consent: { remote: 1 } });
        assert.ok((await s.rec.handle(await sg2.sign('set', { lv: 0.3 }), FROM2)).ok, 'nach dem Totmann darf die andere Person');
    });

    await t('Signatur-Grundlage: sortierte Schlüssel, Protokoll-Kennung, Werte normalisiert', async () => {
        assert.strictEqual(R.stable({ b: 1, a: { d: 2, c: 3 } }), '{"a":{"c":3,"d":2},"b":1}');
        assert.strictEqual(R.base({ g: 'x', ts: 1, n: 2, c: 'set', a: { lv: 0.5 } }), 'g18r1|x|1|2|set|{"lv":0.5}');
        assert.deepStrictEqual(R.args('set', { lv: 7 }), { lv: 1 });
        assert.deepStrictEqual(R.args('pattern', { id: 'welle', speed: 99, strength: -1, seconds: 9999 }), { id: 'welle', speed: 4, strength: 0, seconds: 600 });
    });

    await t('Live-Verbindung (Attrappe): hello mit Art „toyweb“ + Anmeldung, Nachrichten weiter, Steuer-Ereignis, Abbruch gemeldet', async () => {
        const sent = [], states = [], msgs = [], ctl = [];
        let inst = null;
        function FakeWS(url) { inst = this; this.url = url; this.readyState = 1; this.send = d => sent.push(JSON.parse(d)); this.close = () => { this.onclose && this.onclose({}); }; setImmediate(() => this.onopen && this.onopen()); }
        const L = new R.Live({ url: 'wss://site.test/live/ws', token: () => Promise.resolve('a'.repeat(64)), recv: true, WebSocket: FakeWS, timers: noTimers,
            onMsg: (m, f) => msgs.push([m, f]), onCtl: e => ctl.push(e), onState: s => states.push(s) });
        L.open();
        await new Promise(r => setImmediate(r)); await new Promise(r => setImmediate(r));
        assert.deepStrictEqual(sent[0], { t: 'hello', scope: 'toyweb', token: 'a'.repeat(64), recv: true });
        inst.onmessage({ data: JSON.stringify({ t: 'ready', box: FROM, toyweb: true }) });
        assert.ok(L.ready());
        assert.ok(L.send(FROM2, { c: 'ping' })); assert.strictEqual(sent[1].t, 'send'); assert.strictEqual(sent[1].to, FROM2);
        assert.ok(!L.send('kaputt', {}));
        inst.onmessage({ data: JSON.stringify({ t: 'msg', msg: '{"c":"stop"}', from: FROM }) });
        inst.onmessage({ data: JSON.stringify({ t: 'toyweb', ev: 'stop' }) });
        assert.deepStrictEqual(msgs[0], [{ c: 'stop' }, FROM]); assert.deepStrictEqual(ctl, ['stop']);
        L.close('test');
        assert.strictEqual(L.state, 'aus'); assert.ok(states.includes('bereit'));
    });

    await t('Prüfung E5: ohne Absender (vom Live-Dienst) wird nichts ausgeführt', async () => {
        clock += 10;
        const s = await setup({ cap: 100, rmax: 1 });
        for (const f of [undefined, '', null, 7]) { const r = await s.rec.handle(await s.sg.sign('set', { lv: 0.5 }), f); assert.ok(!r.ok && /Absender/.test(r.why), String(f)); }
        assert.strictEqual(s.level(), 0);
        assert.ok((await s.rec.handle(await s.sg.sign('set', { lv: 0.5 }), FROM)).ok);
    });

    await t('Prüfung E5: eigene Fern-Höchststärke senken hält laufende Fernsteuerung sofort an (nicht erst beim nächsten Befehl)', async () => {
        clock += 10;
        const s = await setup({ cap: 100, rmax: 0.8, zmax: 100 });
        await s.rec.handle(await s.sg.sign('set', { lv: 0.8 }), FROM);
        assert.ok(s.level() > 0.7, 'vorher ' + s.level());
        s.rec.setMax(0.8);   // gleicher Wert (jeder Herzschlag) → nichts
        assert.ok(s.level() > 0.7 && s.rec.active === GID);
        s.rec.setMax(0.2);
        await new Promise(r => setImmediate(r));
        assert.strictEqual(s.level(), 0); assert.strictEqual(s.rec.active, '');
        clock += 10;
        await s.rec.handle(await s.sg.sign('set', { lv: 0.8 }), FROM);
        assert.ok(s.level() <= 0.2 + 1e-9 && s.level() > 0, 'danach gekappt: ' + s.level());
    });

    await t('Prüfung E6: Zähler bleiben über Listen-Aktualisierungen erhalten (leere/neu geladene Liste erlaubt kein Wiederholen)', async () => {
        clock += 10;
        const s = await setup({ cap: 100, rmax: 1, zmax: 100 });
        const m = await s.sg.sign('set', { lv: 0.3 });
        assert.ok((await s.rec.handle(m, FROM)).ok);
        await s.rec.setGrants([]);                 // z. B. Netzfehler: Liste kurz leer
        await s.rec.setGrants(s.grants);           // und wieder geladen
        clock += 2000;                             // Befehl ist noch frisch (≤ 10 s)
        const r = await s.rec.handle(JSON.parse(JSON.stringify(m)), FROM);
        assert.ok(!r.ok && /doppelt/.test(r.why), 'Wiederholung nach leerer Liste: ' + JSON.stringify(r));
        await s.rec.setGrants(s.grants);           // nur neu geladen (gleiche Liste)
        assert.ok(!(await s.rec.handle(JSON.parse(JSON.stringify(m)), FROM)).ok, 'Wiederholung nach neu geladener Liste');
        assert.ok((await s.rec.handle(await s.sg.sign('set', { lv: 0.2 }), FROM)).ok, 'neuer Befehl geht weiter');
    });

    await t('Prüfung E6: nach Safeword, „Empfang aus“ und Vergessen gelten nur Befehle, die danach signiert wurden', async () => {
        clock += 10;
        const s = await setup({ cap: 100, rmax: 1, zmax: 100 });
        // Safeword: vorher signiert (noch frisch, Zähler nie gesehen) → nach Grün abgelehnt; danach signiert → ok
        let pre = await s.sg.sign('set', { lv: 0.3 });
        clock += 1;
        s.rec.setRed(true); await new Promise(r => setImmediate(r));
        clock += 1; s.rec.setRed(false);
        let r = await s.rec.handle(pre, FROM);
        assert.ok(!r.ok && /doppelt|alt/.test(r.why), 'Safeword: ' + JSON.stringify(r));
        clock += 1;
        assert.ok((await s.rec.handle(await s.sg.sign('set', { lv: 0.2 }), FROM)).ok, 'nach Grün neu signiert');
        // Empfang aus → wieder an
        clock += 1; pre = await s.sg.sign('set', { lv: 0.3 });
        clock += 1; await s.rec.stop('aus'); clock += 1; s.rec.start();
        r = await s.rec.handle(pre, FROM);
        assert.ok(!r.ok && /doppelt|alt/.test(r.why), 'Empfang aus: ' + JSON.stringify(r));
        clock += 1;
        assert.ok((await s.rec.handle(await s.sg.sign('set', { lv: 0.2 }), FROM)).ok, 'nach Wieder-Ein neu signiert');
        // Vergessen (Not-Aus / Tor zu / Schlüssel gelöscht): Freigaben weg, Liste neu geladen → vorher signierte bleiben ungültig
        clock += 1; pre = await s.sg.sign('set', { lv: 0.3 });
        clock += 1; s.rec.v.clear();
        assert.strictEqual(s.rec.v.grants.size, 0);
        assert.match((await s.rec.handle(pre, FROM)).why, /Freigabe/);
        await s.rec.setGrants(s.grants);
        r = await s.rec.handle(pre, FROM);
        assert.ok(!r.ok && /doppelt|alt/.test(r.why), 'Vergessen: ' + JSON.stringify(r));
        clock += 1;
        assert.ok((await s.rec.handle(await s.sg.sign('set', { lv: 0.2 }), FROM)).ok, 'nach Vergessen neu signiert');
    });

    console.log('\n' + (fails ? fails + ' von ' + n + ' Tests FEHLGESCHLAGEN' : 'Alle ' + n + ' Tests bestanden'));
    process.exit(fails ? 1 : 0);
})();
