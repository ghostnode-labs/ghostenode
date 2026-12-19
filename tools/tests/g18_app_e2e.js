// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 E6 – Ende-zu-Ende Webseite ↔ VRC Nexus (nur Attrappen, nur 127.0.0.1). Wird von tools/tests/ghost18_remote_test.php gestartet,
 * wenn G18_APP_DIR auf apps/vrc-nexus eines vrc_nexus-Checkouts zeigt (sonst übersprungen).
 *   1. Freigaben über nexusacct.php?a=g18_remote (wie backend/account.js) → backend/g18remote.js Verifier nimmt sie an,
 *      ein signierter Befehl (privater Schlüssel aus dem PHP-Test) wird mit der Obergrenze der Webseite geprüft.
 *   2. apps/nexus-live/live.js mit seinem eingebauten Prüfweg gegen das echte g18live.php (kind „app“): „ready“ mit der Browser-Kennung.
 * Aufruf: node g18_app_e2e.js <appDir> <port> <secret> <appToken> <boxA> <boxB> <privPem-Datei> <grantId> <cap%> <rmax>
 */
'use strict';
const assert = require('assert');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const [, , dir, port, secret, tok, boxA, boxB, pemFile, gid, cap, rmax] = process.argv;
const G = require(path.join(dir, 'backend', 'g18remote.js'));
const { createLive } = require(path.join(dir, '..', 'nexus-live', 'live.js'));
const base = 'http://127.0.0.1:' + port;
let n = 0;
const ok = (c, name) => { n++; assert.ok(c, name); console.log('ok   ' + name); };

(async () => {
    // 1. Freigaben wie account.call('g18_remote', {}, token)
    const r = await fetch(base + '/nexusacct.php?a=g18_remote', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: tok }) });
    const d = await r.json();
    ok(r.status === 200 && Array.isArray(d.mine) && d.rmax === Number(rmax), 'nexusacct.php?a=g18_remote: Liste + rmax');
    const V = new G.Verifier();
    V.setGrants(d.mine);
    const g = V.grants.get(gid);
    ok(!!g && g.from === boxB && Math.abs(g.cap - Number(cap) / 100) < 1e-9, 'App-Verifier nimmt die Freigabe der Webseite an (Kennung, Obergrenze)');
    const priv = crypto.createPrivateKey(fs.readFileSync(pemFile));
    const sign = (c, a, n2) => { const m = { v: G.PROTO, g: gid, ts: Date.now(), n: n2, c, a: G.args(c, a) }; m.s = crypto.sign('sha256', Buffer.from(G.base(m), 'utf8'), { key: priv, dsaEncoding: 'ieee-p1363' }).toString('base64url'); return m; };
    const t0 = Date.now() + 1000;
    const v1 = V.verify(sign('set', { lv: 0.5 }, t0), boxB);
    ok(v1.ok && v1.c === 'set', 'signierter Befehl (Schlüssel der Webseiten-Freigabe) wird von der App angenommen');
    ok(!V.verify(sign('set', { lv: 0.5 }, t0 + 1), boxA).ok, 'falscher Absender → abgelehnt');
    ok(!V.verify(sign('set', { lv: 0.5 }, t0), boxB).ok, 'Wiederholung → abgelehnt');

    // 2. Live-Dienst mit eingebautem Prüfweg → echtes g18live.php
    const L = createLive({ secret, backend: base });
    await new Promise(res => L.server.listen(0, '127.0.0.1', res));
    const url = 'ws://127.0.0.1:' + L.server.address().port + '/live/ws';
    const hello = token => new Promise((res, rej) => {
        const ws = new WebSocket(url);
        const tm = setTimeout(() => { try { ws.close(); } catch (e) { /* zu */ } rej(new Error('Zeitüberschreitung')); }, 10000);
        ws.onopen = () => ws.send(JSON.stringify({ t: 'hello', scope: 'toyapp', token }));
        ws.onmessage = ev => { const m = JSON.parse(ev.data); if (m.t === 'ready' || m.t === 'error') { clearTimeout(tm); ws.close(); res(m); } };
        ws.onerror = () => {};
    });
    try {
        const m = await hello(tok);
        ok(m.t === 'ready' && m.toyapp === true && m.box === boxA && m.recv === true, 'live.js „toyapp“ über g18live.php: bereit mit der Browser-Kennung des Kontos');
        const bad = await hello('e'.repeat(64));
        ok(bad.t === 'error', 'live.js „toyapp“: unbekanntes Token → abgelehnt');
    } finally { await new Promise(res => L.server.close(res)); }
    console.log('Ende-zu-Ende: alle ' + n + ' bestanden');
    process.exit(0);
})().catch(e => { console.error('FAIL ' + (e && e.message)); process.exit(1); });
