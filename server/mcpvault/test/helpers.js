// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// Test-Hilfen: Wegwerf-Ordner mit einem lokalen „bare“-Repo als GitHub-Ersatz (kein Netz, kein echtes Konto).
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const { execFileSync } = require('child_process');
const { load } = require('../lib/config');
const { createServer } = require('../app');

const GENV = Object.assign({}, process.env, { GIT_CONFIG_NOSYSTEM: '1', GIT_CONFIG_GLOBAL: '/dev/null', GIT_AUTHOR_NAME: 'Besitzerin', GIT_AUTHOR_EMAIL: 'owner@example.invalid', GIT_COMMITTER_NAME: 'Besitzerin', GIT_COMMITTER_EMAIL: 'owner@example.invalid' });
const git = (cwd, ...a) => execFileSync('git', a, { cwd, env: GENV, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });

/** Fremder Klon (z. B. Obsidian auf dem PC der Besitzerin): Dateien schreiben, committen, pushen */
function otherClone(bare, dir) {
    if (!fs.existsSync(dir)) git(path.dirname(dir), 'clone', '-q', bare, dir);
    return {
        dir,
        write(files, msg = 'Obsidian') {
            git(dir, 'pull', '-q', '--rebase', 'origin', 'main');
            for (const [p, c] of Object.entries(files)) { fs.mkdirSync(path.dirname(path.join(dir, p)), { recursive: true }); fs.writeFileSync(path.join(dir, p), c); }
            git(dir, 'add', '-A'); git(dir, 'commit', '-q', '-m', msg); git(dir, 'push', '-q', 'origin', 'HEAD:main');
        },
    };
}

async function setup(env = {}, deps = {}) {
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'gnmcp-'));
    const bare = path.join(tmp, 'remote.git');
    git(tmp, 'init', '-q', '--bare', '-b', 'main', bare);
    const seed = otherClone(bare, path.join(tmp, 'seed'));
    git(seed.dir, 'checkout', '-q', '-B', 'main');
    fs.mkdirSync(path.join(seed.dir, '00-Core')); fs.mkdirSync(path.join(seed.dir, 'Projekte')); fs.mkdirSync(path.join(seed.dir, '.obsidian'));
    fs.writeFileSync(path.join(seed.dir, '00-Core/AI_INSTRUCTIONS.md'), '---\ntype: core\n---\n# Instructions\nNichts löschen.\n');
    fs.writeFileSync(path.join(seed.dir, 'Projekte/GhostNode.md'), '# GhostNode\nDie Webseite läuft auf dem Root-Server. Geisterhafte Grüße.\n');
    fs.writeFileSync(path.join(seed.dir, 'Projekte/VRC Nexus.md'), '---\ntitle: VRC Nexus App\n---\nDesktop-App für VRChat.\n');
    fs.writeFileSync(path.join(seed.dir, '.obsidian/app.json'), '{}');
    fs.writeFileSync(path.join(seed.dir, '.gitignore'), '.trash/\n');   // wie oft in Obsidian-Vaults
    fs.writeFileSync(path.join(seed.dir, 'bild.png'), Buffer.from('89504e470d0a1a0a0000000d49484452', 'hex'));
    git(seed.dir, 'add', '-A'); git(seed.dir, 'commit', '-q', '-m', 'Start'); git(seed.dir, 'push', '-q', 'origin', 'HEAD:main');

    const adminKey = crypto.randomBytes(30).toString('base64url');
    const cfg = load(Object.assign({ MCPVAULT_DATA: path.join(tmp, 'data'), MCPVAULT_REPO: bare, MCPVAULT_BRANCH: 'main', PORT: '0',
        MCPVAULT_ADMIN_KEY_SHA256: crypto.createHash('sha256').update(adminKey).digest('hex'), MCPVAULT_PUBLIC_URL: 'https://mcp.example.org',
        MCPVAULT_AUTHOR_EMAIL: 'mcp@example.org' }, env));
    const logs = [];
    const s = createServer(cfg, Object.assign({ log: (level, event, f) => logs.push({ level, event, f }) }, deps.make ? deps.make(cfg) : {}));
    await new Promise(r => s.server.listen(0, '127.0.0.1', r));
    const base = `http://127.0.0.1:${s.server.address().port}`;

    const adminCall = async (method, p, body, headers = {}) => {
        const r = await fetch(base + '/admin/' + p, { method, headers: Object.assign({ Authorization: 'Bearer ' + adminKey, 'Content-Type': 'application/json' }, headers), body: body ? JSON.stringify(body) : undefined });
        return { status: r.status, j: await r.json().catch(() => null) };
    };
    const issue = async (name, write = true) => (await adminCall('POST', 'tokens', { name, write, by: 'test' })).j;

    /** MCP-Client: initialize + Hilfen */
    async function client(token, { version = '2025-06-18', headers = {} } = {}) {
        const h = Object.assign({ Authorization: 'Bearer ' + token, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' }, headers);
        const r = await fetch(base + '/mcp', { method: 'POST', headers: h, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: version, capabilities: {}, clientInfo: { name: 'test-client', version: '1' } } }) });
        const init = await r.json();
        const sid = r.headers.get('mcp-session-id');
        let id = 1;
        const post = async (body, extra = {}) => {
            const res = await fetch(base + '/mcp', { method: 'POST', headers: Object.assign({}, h, { 'Mcp-Session-Id': sid, 'MCP-Protocol-Version': init.result ? init.result.protocolVersion : version }, extra), body: JSON.stringify(body) });
            const txt = await res.text();
            return { status: res.status, headers: res.headers, j: txt ? (() => { try { return JSON.parse(txt); } catch (e) { return txt; } })() : null };
        };
        const call = async (name, args) => (await post({ jsonrpc: '2.0', id: ++id, method: 'tools/call', params: { name, arguments: args } })).j.result;
        return { init, sid, status: r.status, post, call, rpc: (method, params) => post({ jsonrpc: '2.0', id: ++id, method, params }) };
    }
    const close = () => new Promise(r => s.server.close(() => { fs.rmSync(tmp, { recursive: true, force: true }); r(); }));
    return { tmp, bare, cfg, base, s, logs, adminKey, adminCall, issue, client, close, seed, git: (...a) => git(...a), otherClone: dir => otherClone(bare, path.join(tmp, dir)) };
}

module.exports = { setup, git };
