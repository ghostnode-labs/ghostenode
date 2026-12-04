// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * MCP über „Streamable HTTP“ – eigene Umsetzung nach der offiziellen Spezifikation (modelcontextprotocol.io/specification,
 * Stände 2025-03-26, 2025-06-18 und 2025-11-25: Basic → Transports → Streamable HTTP, Lifecycle, Server → Tools). Kein SDK.
 *  - ein Endpunkt /mcp: POST mit JSON-RPC 2.0 (Antwort als application/json oder – wenn der Client nur das annimmt – als SSE),
 *    GET → 405 (keine vom Server ausgehenden Nachrichten), DELETE beendet die Sitzung.
 *  - initialize handelt die Protokollversion aus und vergibt eine Sitzung (Mcp-Session-Id), gebunden an das Token.
 *  - Anmeldung: Authorization: Bearer <Token> (Token nur als SHA-256 gespeichert). OAuth ist (noch) nicht eingebaut.
 *  - Origin-Prüfung (Schutz vor DNS-Rebinding), Bremsen je Token und für Fehlversuche je Adresse.
 * Verwaltung (/admin/…): nur direkt auf 127.0.0.1 (nie über nginx) und nur mit dem Verwaltungsschlüssel der Webseite.
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { ToolError } = require('./paths');
const { createLimiter, sha } = require('./tokens');

const SUPPORTED = ['2025-11-25', '2025-06-18', '2025-03-26'];
const VERSION = require('../package.json').version;
const json = (status, body, headers = {}) => ({ status, headers, body });
const rpcErr = (id, code, message, data) => ({ jsonrpc: '2.0', id: id === undefined ? null : id, error: Object.assign({ code, message }, data ? { data } : {}) });

function instructions(cfg) {
    return 'Gemeinsames Gedächtnis von GhostNode: ein Obsidian-Vault (Markdown, Git-Verlauf). Regeln: '
        + '1) Vor dem Speichern mit memory_search nach vorhandenen Notizen suchen und lieber diese ergänzen statt Doppeltes anzulegen. '
        + '2) Zum Ändern zuerst memory_read (liefert sha), dann memory_update/memory_append mit dieser sha – so geht nie eine fremde Änderung verloren. '
        + '3) Keine Fakten erfinden, Unsicherheit kennzeichnen, Quelle und Datum festhalten. '
        + '4) Nichts löschen: memory_move_to_trash verschiebt in den Papierkorb. '
        + (cfg.protected.length ? `5) Geschützt (nur lesen): ${cfg.protected.join(', ')}. ` : '')
        + 'Gibt es „00-Core/AI_INSTRUCTIONS.md“, diese Notiz zuerst lesen.';
}

function createApp({ cfg, tokens, tools, vault, now = Date.now, log = () => {} }) {
    const sessions = new Map();
    const reqLimit = createLimiter(cfg.reqPerMin, 60000, now);
    const writeMin = createLimiter(cfg.writesPerMin, 60000, now);
    const writeHour = createLimiter(cfg.writesPerHour, 3600000, now);
    const failLimit = createLimiter(20, 60000, now);
    const auditFile = path.join(cfg.dataDir, 'audit.log');

    function audit(entry) {
        try {
            fs.mkdirSync(cfg.dataDir, { recursive: true, mode: 0o700 });
            try { if (fs.statSync(auditFile).size > 5 * 1024 * 1024) fs.renameSync(auditFile, auditFile + '.1'); } catch (e) { /* neu */ }
            fs.appendFileSync(auditFile, JSON.stringify(Object.assign({ t: new Date(now()).toISOString() }, entry)) + '\n', { mode: 0o600 });
        } catch (e) { log('error', 'audit_failed', { error: e.message }); }
    }
    function auditTail(n) {
        let s = ''; try { s = fs.readFileSync(auditFile, 'utf8'); } catch (e) { return []; }
        return s.split('\n').filter(Boolean).slice(-n).reverse().map(l => { try { return JSON.parse(l); } catch (e) { return null; } }).filter(Boolean);
    }
    function sweep() { const t = now(); for (const [id, s] of sessions) if (t - s.last > cfg.sessionTtlMs) sessions.delete(id); }
    const ipOf = h => String(h['x-real-ip'] || '').slice(0, 64) || 'lokal';
    const bearer = h => { const m = /^Bearer\s+(\S{1,200})$/i.exec(String(h.authorization || '')); return m ? m[1] : ''; };

    function cors(h) {
        const o = h.origin;
        if (!o || !cfg.origins.has(o)) return {};
        return { 'Access-Control-Allow-Origin': o, 'Vary': 'Origin', 'Access-Control-Expose-Headers': 'Mcp-Session-Id',
            'Access-Control-Allow-Headers': 'Authorization, Content-Type, Accept, Mcp-Session-Id, MCP-Protocol-Version, Last-Event-ID',
            'Access-Control-Allow-Methods': 'POST, GET, DELETE, OPTIONS', 'Access-Control-Max-Age': '600' };
    }

    // ---- JSON-RPC: eine Nachricht → Antwort-Objekt oder null (Benachrichtigung/Antwort des Clients)
    async function rpc(msg, ctx) {
        if (!msg || typeof msg !== 'object' || Array.isArray(msg) || msg.jsonrpc !== '2.0') return rpcErr(msg && msg.id, -32600, 'Invalid Request');
        const isReq = typeof msg.method === 'string' && msg.id !== undefined && msg.id !== null;
        if (typeof msg.method !== 'string') return null;              // Antwort des Clients – wir fragen nie etwas
        if (!isReq) return null;                                     // Benachrichtigung (z. B. notifications/initialized)
        const id = msg.id, p = msg.params && typeof msg.params === 'object' ? msg.params : {};
        try {
            switch (msg.method) {
                case 'ping': return { jsonrpc: '2.0', id, result: {} };
                case 'tools/list': return { jsonrpc: '2.0', id, result: { tools: tools.defs(ctx.client.scopes) } };
                case 'tools/call': {
                    const name = String(p.name || ''), args = p.arguments && typeof p.arguments === 'object' && !Array.isArray(p.arguments) ? p.arguments : {};
                    if (!tools.defs(['read', 'write']).some(d => d.name === name)) return rpcErr(id, -32602, `Unbekanntes Werkzeug: ${name}`);
                    return { jsonrpc: '2.0', id, result: await callTool(name, args, ctx) };
                }
                case 'initialize': return rpcErr(id, -32600, 'initialize nur als einzelne Anfrage ohne Sitzung.');
                default: return rpcErr(id, -32601, `Methode nicht gefunden: ${msg.method}`);
            }
        } catch (e) { log('error', 'rpc_failed', { method: msg.method, error: e.message }); return rpcErr(id, -32603, 'Interner Fehler'); }
    }
    async function callTool(name, args, ctx) {
        const write = tools.isWrite(name), c = ctx.client;
        const base = { client: c.name, token: c.id, tool: name, path: String(args.path || args.from || '').slice(0, 300) };
        try {
            if (write && c.scopes.includes('write')) {
                const wait = writeMin(c.id) || writeHour(c.id);
                if (wait) throw new ToolError('rate_limited', `Zu viele Änderungen – in ${wait} s erneut versuchen.`, { retry_after: wait });
            }
            const r = await tools.call(name, args, c);
            const content = r.$content || [];
            const out = {};
            for (const k of Object.keys(r)) if (!k.startsWith('$') && k !== 'content') out[k] = r[k];
            if (write) audit(Object.assign(base, { ok: true, old_sha: r.$old || null, new_sha: r.sha || null, commit: r.commit || null, moved_to: r.trashed_to || undefined }));
            if (typeof r.content === 'string') content.push({ type: 'text', text: JSON.stringify(out) }, { type: 'text', text: r.content });
            else content.push({ type: 'text', text: JSON.stringify(out, null, 1) });
            return { content, structuredContent: typeof r.content === 'string' ? Object.assign({}, out, { content: r.content }) : out, isError: false };
        } catch (e) {
            if (!(e instanceof ToolError)) { log('error', 'tool_failed', { tool: name, error: e.message }); e = new ToolError('internal', 'Interner Fehler im Werkzeug.'); }
            if (write) audit(Object.assign(base, { ok: false, code: e.code }));
            const body = Object.assign({ error: e.code, message: e.message }, e.data || {});
            return { content: [{ type: 'text', text: JSON.stringify(body) }], structuredContent: body, isError: true };
        }
    }

    // ---- /mcp
    async function mcp(req) {
        const h = req.headers;
        if (h.origin && !cfg.origins.has(h.origin)) return json(403, rpcErr(null, -32600, 'Origin nicht erlaubt'));
        const hc = cors(h);
        if (req.method === 'OPTIONS') return { status: 204, headers: hc, body: null };
        const ip = ipOf(h);
        const client = tokens.verify(bearer(h));
        if (!client) {
            const w = failLimit(ip);
            if (w) return json(429, rpcErr(null, -32000, 'Zu viele Fehlversuche'), Object.assign({ 'Retry-After': String(w) }, hc));
            log('warn', 'auth_failed', { ip_hash: sha(ip).slice(0, 12) });
            return json(401, rpcErr(null, -32001, 'Token fehlt oder ungültig'), Object.assign({ 'WWW-Authenticate': 'Bearer realm="GhostNode MCP", error="invalid_token"' }, hc));
        }
        const wait = reqLimit(client.id);
        if (wait) return json(429, rpcErr(null, -32000, 'Zu viele Anfragen'), Object.assign({ 'Retry-After': String(wait) }, hc));
        sweep();
        const sid = String(h['mcp-session-id'] || '');
        if (req.method === 'GET') return json(405, rpcErr(null, -32000, 'Kein SSE-Strom vom Server – nur POST.'), Object.assign({ Allow: 'POST, DELETE' }, hc));
        if (req.method === 'DELETE') {
            const s = sessions.get(sid);
            if (!s || s.token !== client.id) return json(404, rpcErr(null, -32001, 'Sitzung unbekannt'), hc);
            sessions.delete(sid); return { status: 204, headers: hc, body: null };
        }
        if (req.method !== 'POST') return json(405, rpcErr(null, -32000, 'Methode nicht erlaubt'), Object.assign({ Allow: 'POST, DELETE, OPTIONS' }, hc));
        const accept = String(h.accept || '');
        const sseOnly = /text\/event-stream/i.test(accept) && !/application\/json|\*\/\*/i.test(accept);
        let msg; try { msg = JSON.parse(req.body); } catch (e) { return json(400, rpcErr(null, -32700, 'Parse error'), hc); }
        const reply = (status, body, extra = {}) => sseOnly && body
            ? { status, headers: Object.assign({ 'Content-Type': 'text/event-stream' }, hc, extra), body: `event: message\ndata: ${JSON.stringify(body)}\n\n`, raw: true }
            : json(status, body, Object.assign({}, hc, extra));

        // initialize: neue Sitzung
        if (msg && !Array.isArray(msg) && msg.method === 'initialize') {
            if (msg.jsonrpc !== '2.0' || msg.id === undefined || msg.id === null) return reply(400, rpcErr(msg.id, -32600, 'Invalid Request'));
            const want = msg.params && msg.params.protocolVersion;
            const version = SUPPORTED.includes(want) ? want : SUPPORTED[0];
            const mine = [...sessions.entries()].filter(([, s]) => s.token === client.id).sort((a, b) => a[1].last - b[1].last);
            while (mine.length >= 20) sessions.delete(mine.shift()[0]);   // höchstens 20 Sitzungen je Token
            const id = crypto.randomBytes(24).toString('base64url');
            const ci = msg.params && msg.params.clientInfo || {};
            sessions.set(id, { token: client.id, version, created: now(), last: now(), client: String(ci.name || '').slice(0, 60) });
            log('info', 'session', { token: client.id, version, client: String(ci.name || '').slice(0, 60) });
            return reply(200, { jsonrpc: '2.0', id: msg.id, result: {
                protocolVersion: version,
                capabilities: { tools: { listChanged: false } },
                serverInfo: { name: 'ghostnode-vault', title: 'GhostNode Obsidian-Vault', version: VERSION },
                instructions: instructions(cfg),
            } }, { 'Mcp-Session-Id': id });
        }
        if (!sid) return reply(400, rpcErr(null, -32000, 'Mcp-Session-Id fehlt – zuerst initialize.'));
        const s = sessions.get(sid);
        if (!s || s.token !== client.id) return reply(404, rpcErr(null, -32001, 'Sitzung unbekannt oder abgelaufen – bitte neu verbinden (initialize).'));
        const pv = h['mcp-protocol-version'];
        if (pv !== undefined && !SUPPORTED.includes(String(pv))) return reply(400, rpcErr(null, -32000, `Protokollversion ${String(pv).slice(0, 20)} wird nicht unterstützt (${SUPPORTED.join(', ')}).`));
        s.last = now();
        const ctx = { client, session: s };
        if (Array.isArray(msg)) {   // Stapel (nur 2025-03-26 erlaubt; ältere Clients)
            if (!msg.length || msg.length > 20) return reply(400, rpcErr(null, -32600, 'Invalid Request'));
            const out = []; for (const m of msg) { const r = await rpc(m, ctx); if (r) out.push(r); }
            return out.length ? reply(200, out) : { status: 202, headers: hc, body: null };
        }
        const r = await rpc(msg, ctx);
        return r ? reply(200, r) : { status: 202, headers: hc, body: null };
    }

    // ---- /admin (nur lokal: nie über nginx, Verwaltungsschlüssel der Webseite/des Root-Scripts)
    async function admin(req, sub) {
        const h = req.headers;
        if (h['x-real-ip'] || h['x-forwarded-for'] || h.origin) return json(404, { ok: false, error: 'not_found' });
        if (!cfg.adminHash) return json(503, { ok: false, error: 'admin_off' });
        const k = bearer(h), kh = Buffer.from(sha(k), 'hex');
        if (!k || !crypto.timingSafeEqual(kh, cfg.adminHash)) return json(401, { ok: false, error: 'unauthorized' });
        let b = {}; if (req.method === 'POST') { try { b = JSON.parse(req.body || '{}') || {}; } catch (e) { return json(400, { ok: false, error: 'bad_json' }); } }
        try {
            if (req.method === 'GET' && sub === 'tokens') return json(200, { ok: true, tokens: tokens.list() });
            if (req.method === 'POST' && sub === 'tokens') {
                const r = tokens.issue({ name: b.name, write: b.write === true, by: b.by });
                audit({ tool: 'token_issue', client: String(b.by || '').slice(0, 60), token: r.entry.id, name: r.entry.name, scopes: r.entry.scopes, ok: true });
                return json(200, { ok: true, token: r.token, entry: r.entry });
            }
            if (req.method === 'POST' && sub === 'tokens/revoke') {
                const e = tokens.revoke(String(b.id || ''), b.by);
                for (const [id, s] of sessions) if (s.token === e.id) sessions.delete(id);
                audit({ tool: 'token_revoke', client: String(b.by || '').slice(0, 60), token: e.id, name: e.name, ok: true });
                return json(200, { ok: true, entry: e });
            }
            if (req.method === 'GET' && sub === 'audit') return json(200, { ok: true, entries: auditTail(Math.min(500, Math.max(1, parseInt(req.query.get('limit'), 10) || 50))) });
            if (req.method === 'GET' && sub === 'status') {
                const all = tokens.list();
                return json(200, { ok: true, version: VERSION, public_url: cfg.publicUrl, branch: cfg.branch, protected: cfg.protected,
                    repo: cfg.repo.replace(/\/\/[^@/]+@/, '//***@'), sessions: sessions.size,
                    tokens: { active: all.filter(t => !t.revoked).length, revoked: all.filter(t => t.revoked).length },
                    vault: { ready: vault.state.ready, head: vault.state.head, last_sync: vault.state.lastSync > 0 ? new Date(vault.state.lastSync).toISOString() : null, last_error: vault.state.lastError } });
            }
            if (req.method === 'POST' && sub === 'sync') { await vault.exclusive(() => vault.syncForWrite()); return json(200, { ok: true, head: vault.state.head }); }
        } catch (e) { return json(400, { ok: false, error: e instanceof ToolError ? e.code : 'invalid', message: e.message }); }
        return json(404, { ok: false, error: 'not_found' });
    }

    async function handle(req) {
        const u = new URL(req.url, 'http://x');
        req.query = u.searchParams;
        if (u.pathname === '/health') return json(200, { ok: true });
        if (u.pathname === '/mcp' || u.pathname === '/mcp/') return mcp(req);
        if (u.pathname.startsWith('/admin/')) return admin(req, u.pathname.slice(7));
        return json(404, { error: 'not_found' });
    }
    return { handle, sessions, audit };
}

module.exports = { createApp, SUPPORTED };
