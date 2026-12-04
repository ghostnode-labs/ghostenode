// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostNode MCP-Server – Einstellungen aus der Umgebung (systemd: EnvironmentFile=/etc/ghostnode/mcp.env, geschrieben von
 * „ghostnode mcp install“). Geheimnisse stehen hier nie im Klartext: vom Verwaltungsschlüssel nur der SHA-256,
 * Zugangs-Tokens der KI-Clients liegen (ebenfalls nur als SHA-256) in tokens.json im Datenordner.
 */
const path = require('path');

const num = (v, d, min, max) => { const n = parseInt(String(v ?? ''), 10); return Number.isFinite(n) ? Math.min(max, Math.max(min, n)) : d; };
const list = v => String(v || '').split(',').map(s => s.trim()).filter(Boolean);

function load(env = process.env) {
    const warnings = [];
    const dataDir = env.MCPVAULT_DATA || '/var/lib/ghostnode-mcp';
    const adminHash = /^[0-9a-f]{64}$/.test(String(env.MCPVAULT_ADMIN_KEY_SHA256 || '')) ? Buffer.from(env.MCPVAULT_ADMIN_KEY_SHA256, 'hex') : null;
    if (!adminHash) warnings.push('MCPVAULT_ADMIN_KEY_SHA256 fehlt – Verwaltung (Tokens) aus.');
    const publicUrl = /^https:\/\/[A-Za-z0-9.-]+(:[0-9]{2,5})?$/.test(String(env.MCPVAULT_PUBLIC_URL || '')) ? env.MCPVAULT_PUBLIC_URL : '';
    const origins = new Set(list(env.MCPVAULT_ORIGINS || 'https://claude.ai,https://claude.com'));
    if (publicUrl) origins.add(publicUrl);
    const branch = /^[A-Za-z0-9._\/-]{1,80}$/.test(String(env.MCPVAULT_BRANCH || '')) && !String(env.MCPVAULT_BRANCH).includes('..') ? env.MCPVAULT_BRANCH : 'main';
    const email = /^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+$/.test(String(env.MCPVAULT_AUTHOR_EMAIL || '')) ? env.MCPVAULT_AUTHOR_EMAIL : 'mcp@ghostnode.invalid';
    return {
        host: env.HOST || '127.0.0.1',
        port: num(env.PORT, 18099, 1, 65535),
        dataDir,
        vaultDir: path.join(dataDir, 'vault'),
        repo: String(env.MCPVAULT_REPO || ''),
        branch,
        sshKey: env.MCPVAULT_SSH_KEY || '',
        knownHosts: env.MCPVAULT_KNOWN_HOSTS || '',
        authorName: 'GhostNode MCP',
        authorEmail: email,
        adminHash,
        publicUrl,
        origins,
        protected: list(env.MCPVAULT_PROTECTED ?? '00-Core').map(s => s.replace(/^\/+|\/+$/g, '')).filter(Boolean),
        maxNoteBytes: num(env.MCPVAULT_MAX_NOTE_KB, 512, 16, 4096) * 1024,
        maxImageBytes: 5 * 1024 * 1024,
        maxBody: 2 * 1024 * 1024,                   // eine Notiz (512 KB) passt auch JSON-maskiert hinein (nginx: client_max_body_size 2m)
        syncMs: num(env.MCPVAULT_SYNC_SECONDS, 30, 5, 3600) * 1000,
        reqPerMin: num(env.MCPVAULT_REQ_PER_MIN, 120, 5, 10000),
        writesPerMin: num(env.MCPVAULT_WRITES_PER_MIN, 20, 1, 1000),
        writesPerHour: num(env.MCPVAULT_WRITES_PER_HOUR, 200, 1, 100000),
        sessionTtlMs: 3600 * 1000,
        trashDir: '.trash',                         // Obsidians eigener Papierkorb-Ordner („In den Obsidian-Papierkorb verschieben“)
        warnings,
    };
}
module.exports = { load };
