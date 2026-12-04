// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// Protokoll, Anmeldung, Sitzungen, Verwaltung – nur lokal (Wegwerf-Ordner, lokales bare-Repo, 127.0.0.1).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { setup } = require('./helpers');

test('initialize, Versionen, Sitzung, Transport-Regeln', async t => {
    const h = await setup(); t.after(h.close);
    const { token } = await h.issue('Claude');
    const c = await h.client(token);
    assert.equal(c.status, 200);
    assert.equal(c.init.result.protocolVersion, '2025-06-18', 'unterstützte Version wird übernommen');
    assert.equal(c.init.result.serverInfo.name, 'ghostnode-vault');
    assert.deepEqual(c.init.result.capabilities, { tools: { listChanged: false } });
    assert.match(c.init.result.instructions, /memory_read.*sha/);
    assert.match(c.sid, /^[A-Za-z0-9_-]{30,}$/);
    const c2 = await h.client(token, { version: '1999-01-01' });
    assert.equal(c2.init.result.protocolVersion, '2025-11-25', 'unbekannte Version → neueste eigene');
    assert.notEqual(c2.sid, c.sid);

    assert.equal((await c.post({ jsonrpc: '2.0', method: 'notifications/initialized' })).status, 202, 'Benachrichtigung → 202');
    assert.deepEqual((await c.rpc('ping', {})).j.result, {});
    assert.equal((await c.rpc('gibtsnicht', {})).j.error.code, -32601);
    assert.equal((await c.rpc('tools/call', { name: 'rm_rf', arguments: {} })).j.error.code, -32602);
    assert.equal((await c.post({ jsonrpc: '2.0', id: 9, method: 'ping' }, { 'Mcp-Session-Id': '' })).status, 400, 'ohne Sitzung → 400');
    assert.equal((await c.post({ jsonrpc: '2.0', id: 9, method: 'ping' }, { 'Mcp-Session-Id': 'falsch' })).status, 404, 'unbekannte Sitzung → 404');
    assert.equal((await c.post({ jsonrpc: '2.0', id: 9, method: 'ping' }, { 'MCP-Protocol-Version': '2020-01-01' })).status, 400, 'falsche Protokollversion → 400');
    const pe = await fetch(h.base + '/mcp', { method: 'POST', headers: { Authorization: 'Bearer ' + token, 'Mcp-Session-Id': c.sid, 'Content-Type': 'application/json' }, body: '{kaputt' });
    assert.equal(pe.status, 400); assert.equal((await pe.json()).error.code, -32700);
    const batch = await c.post([{ jsonrpc: '2.0', id: 'a', method: 'ping' }, { jsonrpc: '2.0', method: 'notifications/x' }]);
    assert.equal(batch.j.length, 1); assert.equal(batch.j[0].id, 'a');

    const g = await fetch(h.base + '/mcp', { headers: { Authorization: 'Bearer ' + token, Accept: 'text/event-stream', 'Mcp-Session-Id': c.sid } });
    assert.equal(g.status, 405, 'GET (Server-Strom) wird nicht angeboten');
    // nur SSE angenommen → Antwort als Ereignis
    const sse = await c.post({ jsonrpc: '2.0', id: 77, method: 'ping' }, { Accept: 'text/event-stream' });
    assert.equal(sse.headers.get('content-type'), 'text/event-stream');
    assert.match(sse.j, /^event: message\ndata: \{"jsonrpc":"2.0","id":77,"result":\{\}\}\n\n$/);
    // fremdes Token darf die Sitzung nicht benutzen
    const other = (await h.issue('Andere')).token;
    const r = await fetch(h.base + '/mcp', { method: 'POST', headers: { Authorization: 'Bearer ' + other, 'Mcp-Session-Id': c.sid, 'Content-Type': 'application/json' }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    assert.equal(r.status, 404);
    const del = await fetch(h.base + '/mcp', { method: 'DELETE', headers: { Authorization: 'Bearer ' + token, 'Mcp-Session-Id': c.sid } });
    assert.equal(del.status, 204);
    assert.equal((await c.rpc('ping', {})).status, 404, 'nach DELETE ist die Sitzung weg');
});

test('Anmeldung: ohne/falsches/gesperrtes Token, Origin, Fehlversuche', async t => {
    const h = await setup(); t.after(h.close);
    const r0 = await fetch(h.base + '/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
    assert.equal(r0.status, 401);
    assert.match(r0.headers.get('www-authenticate'), /^Bearer realm="GhostNode MCP"/);
    assert.equal((await h.client('gnmcp_' + 'x'.repeat(43))).status, 401);
    const { token, entry } = await h.issue('Wegwerf');
    const c = await h.client(token);
    assert.equal(c.status, 200);
    const rv = await h.adminCall('POST', 'tokens/revoke', { id: entry.id, by: 'test' });
    assert.equal(rv.j.entry.revoked > 0, true);
    assert.equal((await c.rpc('ping', {})).status, 401, 'gesperrtes Token: sofort abgelehnt (auch in offener Sitzung)');
    assert.equal((await h.client(token)).status, 401);
    const ok = (await h.issue('Gut')).token;
    assert.equal((await h.client(ok, { headers: { Origin: 'https://evil.example' } })).status, 403, 'fremde Origin → 403');
    assert.equal((await h.client(ok, { headers: { Origin: 'https://claude.ai' } })).status, 200, 'claude.ai erlaubt');
    let last = 0;
    for (let i = 0; i < 25; i++) last = (await fetch(h.base + '/mcp', { method: 'POST', headers: { Authorization: 'Bearer gnmcp_' + 'y'.repeat(43), 'X-Real-IP': '203.0.113.9' }, body: '{}' })).status;
    assert.equal(last, 429, 'viele Fehlversuche von einer Adresse → 429');
});

test('Verwaltung nur lokal, nur mit Schlüssel; Tokens nur als Hash; Audit 0600', async t => {
    const h = await setup(); t.after(h.close);
    assert.equal((await h.adminCall('GET', 'tokens', null, { Authorization: 'Bearer falsch' })).status, 401);
    assert.equal((await h.adminCall('GET', 'tokens', null, { 'X-Real-IP': '198.51.100.1' })).status, 404, 'über nginx (X-Real-IP) nie erreichbar');
    assert.equal((await h.adminCall('POST', 'tokens', { name: '<script>' })).status, 400, 'Name geprüft');
    const ro = await h.issue('Nur Lesen', false);
    assert.deepEqual(ro.entry.scopes, ['read']);
    assert.match(ro.token, /^gnmcp_[A-Za-z0-9_-]{43}$/);
    const list = (await h.adminCall('GET', 'tokens')).j.tokens;
    assert.equal(list.length, 1); assert.equal(list[0].hash, undefined, 'Liste ohne Hash');
    const file = fs.readFileSync(path.join(h.cfg.dataDir, 'tokens.json'), 'utf8');
    assert.ok(!file.includes(ro.token) && file.includes('"hash"'), 'Klartext-Token nie gespeichert');
    assert.equal(fs.statSync(path.join(h.cfg.dataDir, 'tokens.json')).mode & 0o777, 0o600);
    const st = (await h.adminCall('GET', 'status')).j;
    assert.equal(st.tokens.active, 1); assert.equal(st.public_url, 'https://mcp.example.org');
    const au = (await h.adminCall('GET', 'audit?limit=5')).j.entries;
    assert.equal(au[0].tool, 'token_issue');
    assert.equal(fs.statSync(path.join(h.cfg.dataDir, 'audit.log')).mode & 0o777, 0o600);
    assert.ok(!fs.readFileSync(path.join(h.cfg.dataDir, 'audit.log'), 'utf8').includes(ro.token), 'Token nie im Audit-Log');
    assert.equal((await fetch(h.base + '/health')).status, 200);
    assert.equal((await fetch(h.base + '/.well-known/oauth-protected-resource')).status, 404);
});

test('Bremse: Anfragen je Token und Schreibvorgänge je Minute', async t => {
    const h = await setup({ MCPVAULT_REQ_PER_MIN: '8', MCPVAULT_WRITES_PER_MIN: '2' }); t.after(h.close);
    const c = await h.client((await h.issue('Schnell')).token);
    const r1 = await c.call('memory_create', { path: 'Inbox/a.md', content: 'a\n' });
    const r2 = await c.call('memory_create', { path: 'Inbox/b.md', content: 'b\n' });
    const r3 = await c.call('memory_create', { path: 'Inbox/c.md', content: 'c\n' });
    assert.equal(r1.isError, false); assert.equal(r2.isError, false);
    assert.equal(r3.isError, true); assert.equal(r3.structuredContent.error, 'rate_limited');
    let st = 0; for (let i = 0; i < 6; i++) st = (await c.rpc('ping', {})).status;
    assert.equal(st, 429, 'zu viele Anfragen → 429');
});
