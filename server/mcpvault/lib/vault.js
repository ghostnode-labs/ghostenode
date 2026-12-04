// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Der Vault als Git-Klon auf dem Server (eigene Umsetzung). Regeln:
 *  - Lesen: höchstens alle syncMs (30 s) vorher holen (fetch + reset auf origin/<branch>), vor jedem Schreiben immer.
 *  - Schreiben: eine Änderung = ein Commit (Autor „GhostNode MCP“) + Push. Push abgelehnt → einmal fetch + rebase + Push,
 *    sonst lokalen Commit verwerfen (Stand = origin) und einen klaren Fehler melden. Nie --force.
 *  - Alles läuft nacheinander (eine Warteschlange), damit nie mitten in einem Abgleich gelesen oder geschrieben wird.
 * git läuft nur über execFile (keine Shell), der Deploy-Key nur mit fest eingetragenen GitHub-Host-Schlüsseln.
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { execFile } = require('child_process');
const { ToolError } = require('./paths');

/** Git-Blob-SHA (wie „git hash-object“) – Versionskennung einer Datei für memory_update */
const blobSha = buf => crypto.createHash('sha1').update(`blob ${buf.length}\0`).update(buf).digest('hex');
const q = s => "'" + String(s).replace(/'/g, "'\\''") + "'";

function createVault({ cfg, now = Date.now, log = () => {} }) {
    const dir = cfg.vaultDir;
    const env = Object.assign({}, process.env, {
        GIT_TERMINAL_PROMPT: '0', GIT_CONFIG_NOSYSTEM: '1', GIT_CONFIG_GLOBAL: '/dev/null', LC_ALL: 'C',
        GIT_AUTHOR_NAME: cfg.authorName, GIT_AUTHOR_EMAIL: cfg.authorEmail, GIT_COMMITTER_NAME: cfg.authorName, GIT_COMMITTER_EMAIL: cfg.authorEmail,
    });
    if (cfg.sshKey) env.GIT_SSH_COMMAND = `ssh -i ${q(cfg.sshKey)} -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=${q(cfg.knownHosts || '/dev/null')} -o GlobalKnownHostsFile=/dev/null -o BatchMode=yes -o ConnectTimeout=15`;
    const state = { lastSync: -1e15, lastError: '', ready: false, head: '' };

    const git = (args, opt = {}) => new Promise((res, rej) => {
        execFile('git', args, { cwd: opt.cwd || dir, env, timeout: 60000, maxBuffer: 16 * 1024 * 1024, encoding: 'utf8' }, (e, out, err) => {
            if (e) { e.stderr = String(err || ''); rej(e); } else res(out);
        });
    });
    const shortErr = e => String((e && (e.stderr || e.message)) || e).replace(/\s+/g, ' ').replace(/(https?:\/\/)[^@\s]+@/g, '$1***@').trim().slice(0, 300);

    // ---- Warteschlange: immer nur ein Vorgang am Klon
    let chain = Promise.resolve();
    function exclusive(fn) { const p = chain.then(fn, fn); chain = p.catch(() => {}); return p; }

    async function ensureRepo() {
        if (fs.existsSync(path.join(dir, '.git'))) return;
        if (!cfg.repo) throw new ToolError('vault_unavailable', 'Kein Vault-Repo eingerichtet (MCPVAULT_REPO).');
        fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
        await git(['init', '-q', '-b', cfg.branch], { cwd: dir });
        await git(['remote', 'add', 'origin', cfg.repo]);
        await git(['config', 'core.quotepath', 'false']);
        await git(['config', 'core.autocrlf', 'false']);
    }
    async function remoteRef() {
        try { return (await git(['rev-parse', '-q', '--verify', `refs/remotes/origin/${cfg.branch}`])).trim(); } catch (e) { return ''; }
    }
    async function syncNow() {
        await ensureRepo();
        try { await git(['fetch', '-q', '--prune', 'origin', `+refs/heads/${cfg.branch}:refs/remotes/origin/${cfg.branch}`]); }
        catch (e) { if (!/couldn't find remote ref/i.test(e.stderr || '')) throw e; }   // leeres Repo: noch kein Zweig
        const r = await remoteRef();
        if (r) { await git(['reset', '-q', '--hard', r]); await git(['clean', '-qfd']); }
        state.lastSync = now(); state.lastError = ''; state.ready = true;
        try { state.head = (await git(['rev-parse', '--short', 'HEAD'])).trim(); } catch (e) { state.head = ''; }
    }
    /** vor dem Lesen: höchstens alle syncMs; scheitert der Abruf, wird mit dem letzten Stand gelesen (Hinweis im Status) */
    async function syncForRead() {
        if (now() - state.lastSync < cfg.syncMs) return;
        try { await syncNow(); }
        catch (e) {
            state.lastError = shortErr(e); state.lastSync = now() - cfg.syncMs + 5000;   // nicht bei jedem Aufruf neu versuchen
            log('warn', 'sync_failed', { error: state.lastError });
            if (!state.ready) throw new ToolError('vault_unavailable', 'Der Vault ist gerade nicht erreichbar (Abgleich mit GitHub fehlgeschlagen).');
        }
    }
    async function syncForWrite() {
        try { await syncNow(); }
        catch (e) { state.lastError = shortErr(e); log('warn', 'sync_failed', { error: state.lastError }); throw new ToolError('vault_unavailable', 'Abgleich mit GitHub vor dem Schreiben fehlgeschlagen – nichts geändert. Bitte später erneut versuchen.'); }
    }
    async function dropLocal() {
        try { await git(['rebase', '--abort']); } catch (e) { /* kein Rebase offen */ }
        const r = await remoteRef();
        try { if (r) await git(['reset', '-q', '--hard', r]); else await git(['reset', '-q', '--hard']); await git(['clean', '-qfd']); } catch (e) { /* Zustand prüft der nächste Abgleich */ }
        state.lastSync = -1e15;
    }
    /** commit(paths, message) → Commit-SHA (oder '' wenn nichts geändert war); Push mit genau einem Rebase-Versuch */
    async function commit(paths, message, { force = false } = {}) {
        await git(['add', '-A', ...(force ? ['-f'] : []), '--', ...paths]);   // force nur für den Papierkorb (.trash ist oft in .gitignore)
        try { await git(['diff', '--cached', '--quiet']); return ''; } catch (e) { if (e.code !== 1) throw e; }
        await git(['commit', '-q', '--no-verify', '-m', message]);
        const push = () => git(['push', '-q', 'origin', `HEAD:refs/heads/${cfg.branch}`]);
        try { await push(); }
        catch (e1) {
            log('warn', 'push_retry', { error: shortErr(e1) });
            try {
                await git(['fetch', '-q', 'origin', `+refs/heads/${cfg.branch}:refs/remotes/origin/${cfg.branch}`]);
                await git(['rebase', '-q', `origin/${cfg.branch}`]);
            } catch (e2) {
                await dropLocal();
                throw new ToolError('conflict', 'Konflikt: jemand hat dieselbe Stelle gleichzeitig geändert. Nichts gespeichert – Notiz neu lesen und erneut ändern.');
            }
            try { await push(); }
            catch (e3) { await dropLocal(); throw new ToolError('push_failed', 'Speichern bei GitHub fehlgeschlagen – nichts gespeichert. Bitte später erneut versuchen.'); }
        }
        const sha = (await git(['rev-parse', 'HEAD'])).trim();
        state.head = sha.slice(0, 7); state.lastSync = now();
        return sha;
    }
    async function history(rel, n) {
        const out = await git(['log', '--follow', '-n', String(n), '--format=%H%x1f%an%x1f%aI%x1f%s', '--', rel]).catch(() => '');
        return out.split('\n').filter(Boolean).map(l => { const [commit, author, date, subject] = l.split('\x1f'); return { commit, author, date, subject }; });
    }
    return { dir, exclusive, syncForRead, syncForWrite, commit, dropLocal, history, state, git };
}

module.exports = { createVault, blobSha };
