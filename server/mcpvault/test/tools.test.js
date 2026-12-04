// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
// Werkzeuge gegen ein lokales bare-Repo (GitHub-Ersatz): jede Änderung = Commit + Push, sha-Schutz, Pfad-Regeln, Konflikte.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { setup, git } = require('./helpers');
const { createVault } = require('../lib/vault');
const { clean } = require('../lib/paths');

const ok = r => { assert.equal(r.isError, false, JSON.stringify(r.structuredContent)); return r.structuredContent; };
const bad = (r, code) => { assert.equal(r.isError, true); assert.equal(r.structuredContent.error, code, JSON.stringify(r.structuredContent)); return r.structuredContent; };
const remoteLog = h => git(h.bare, 'log', '--format=%an|%ae|%s', 'main');
const remoteFile = (h, p) => { try { return git(h.bare, 'show', 'main:' + p); } catch (e) { return null; } };

test('alle Werkzeuge: lesen, suchen, anlegen, ändern, anhängen, verlinken, Verlauf, Papierkorb', async t => {
    const h = await setup(); t.after(h.close);
    const c = await h.client((await h.issue('Claude Desktop')).token);
    const names = (await c.rpc('tools/list', {})).j.result.tools.map(x => x.name).sort();
    assert.deepEqual(names, ['memory_append', 'memory_create', 'memory_history', 'memory_link', 'memory_list', 'memory_move_to_trash', 'memory_read', 'memory_search', 'memory_update']);
    const tl = (await c.rpc('tools/list', {})).j.result.tools.find(x => x.name === 'memory_read');
    assert.equal(tl.inputSchema.type, 'object'); assert.equal(tl.annotations.readOnlyHint, true);

    // lesen + Liste + Suche
    const rd = await c.call('memory_read', { path: 'Projekte/GhostNode.md' });
    const meta = ok(rd); assert.match(meta.sha, /^[0-9a-f]{40}$/);
    assert.equal(meta.sha, git(h.bare, 'rev-parse', 'main:Projekte/GhostNode.md').trim(), 'sha = Git-Blob-SHA');
    assert.equal(rd.content[1].text, '# GhostNode\nDie Webseite läuft auf dem Root-Server. Geisterhafte Grüße.\n');
    const img = await c.call('memory_read', { path: 'bild.png' });
    assert.equal(img.content[0].type, 'image'); assert.equal(img.content[0].mimeType, 'image/png');
    const ls = ok(await c.call('memory_list', {}));
    assert.deepEqual(ls.entries.map(e => e.path), ['00-Core', 'bild.png', 'Projekte']);
    assert.ok(!JSON.stringify(ls).includes('.obsidian'));
    assert.equal(ok(await c.call('memory_list', { recursive: true })).entries.length, 6);
    const se = ok(await c.call('memory_search', { query: 'root-server webseite' }));
    assert.equal(se.total, 1); assert.equal(se.results[0].path, 'Projekte/GhostNode.md'); assert.equal(se.results[0].title, 'GhostNode');
    assert.match(se.results[0].snippet, /Root-Server/);
    assert.equal(ok(await c.call('memory_search', { query: 'vrchat' })).results[0].title, 'VRC Nexus App', 'Titel aus dem Frontmatter');
    assert.equal(ok(await c.call('memory_search', { query: 'webseite', path: '00-Core' })).total, 0, 'Ordner-Filter');
    assert.equal(ok(await c.call('memory_search', { query: 'nexus' })).total, 1, 'Treffer im Dateinamen');

    // anlegen
    const cr = ok(await c.call('memory_create', { path: 'Inbox/Idee.md', content: '---\nstatus: proposal\n---\n# Idee\n' }));
    assert.match(cr.commit, /^[0-9a-f]{40}$/);
    assert.equal(remoteFile(h, 'Inbox/Idee.md'), '---\nstatus: proposal\n---\n# Idee\n', 'auf GitHub (bare) angekommen');
    assert.match(remoteLog(h).split('\n')[0], /^GhostNode MCP\|mcp@example\.org\|memory_create: Inbox\/Idee\.md \(Client: Claude Desktop\)$/);
    bad(await c.call('memory_create', { path: 'Inbox/Idee.md', content: 'x' }), 'exists');
    bad(await c.call('memory_create', { path: 'inbox/neu.md', content: 'x' }), 'case_conflict');
    bad(await c.call('memory_create', { path: 'Inbox/kaputt.md', content: '---\nstatus: x\n# ohne Ende' }), 'invalid_frontmatter');

    // ändern mit sha
    bad(await c.call('memory_update', { path: 'Inbox/Idee.md', content: 'neu' }), 'sha_required');
    bad(await c.call('memory_update', { path: 'Inbox/Idee.md', content: 'neu', sha: 'a'.repeat(40) }), 'sha_mismatch');
    const up = ok(await c.call('memory_update', { path: 'Inbox/Idee.md', content: '# Idee\nVersion 2\n', sha: cr.sha }));
    assert.equal(up.previous_sha, cr.sha); assert.notEqual(up.sha, cr.sha);
    const stale = bad(await c.call('memory_update', { path: 'Inbox/Idee.md', content: 'alt', sha: cr.sha }), 'sha_mismatch');
    assert.equal(stale.current_sha, up.sha, 'aktuelle sha wird mitgeteilt');
    bad(await c.call('memory_update', { path: 'Inbox/fehlt.md', content: 'x', sha: cr.sha }), 'not_found');

    // anhängen
    const ap = ok(await c.call('memory_append', { path: 'Inbox/Idee.md', text: '- Punkt A' }));
    assert.equal(remoteFile(h, 'Inbox/Idee.md'), '# Idee\nVersion 2\n- Punkt A\n');
    bad(await c.call('memory_append', { path: 'Inbox/Idee.md', text: 'x', sha: up.sha }), 'sha_mismatch');

    // verlinken (Abschnitt anlegen, dann ergänzen, doppelt = keine Änderung)
    const lk = ok(await c.call('memory_link', { from: 'Inbox/Idee.md', to: 'Projekte/GhostNode.md' }));
    assert.equal(lk.changed, true);
    assert.equal(remoteFile(h, 'Inbox/Idee.md'), '# Idee\nVersion 2\n- Punkt A\n\n## Links\n- [[Projekte/GhostNode]]\n');
    ok(await c.call('memory_link', { from: 'Inbox/Idee.md', to: 'Projekte/VRC Nexus.md', label: 'App]]|x' }));
    assert.equal(remoteFile(h, 'Inbox/Idee.md'), '# Idee\nVersion 2\n- Punkt A\n\n## Links\n- [[Projekte/GhostNode]]\n- [[Projekte/VRC Nexus|App   x]]\n');
    const before = remoteLog(h);
    assert.equal(ok(await c.call('memory_link', { from: 'Inbox/Idee.md', to: 'Projekte/GhostNode.md' })).changed, false);
    assert.equal(remoteLog(h), before, 'schon verlinkt → kein Commit');
    bad(await c.call('memory_link', { from: 'Inbox/Idee.md', to: 'Gibtsnicht.md' }), 'not_found');

    // Verlauf
    const hi = ok(await c.call('memory_history', { path: 'Inbox/Idee.md' })).history;
    assert.equal(hi.length, 5); assert.equal(hi[0].author, 'GhostNode MCP'); assert.match(hi[4].subject, /^memory_create/);

    // Papierkorb (kein Löschen)
    const tr = ok(await c.call('memory_move_to_trash', { path: 'Inbox/Idee.md' }));
    assert.equal(tr.trashed_to, '.trash/Inbox/Idee.md');
    assert.equal(remoteFile(h, 'Inbox/Idee.md'), null);
    assert.match(remoteFile(h, '.trash/Inbox/Idee.md'), /Version 2/);
    bad(await c.call('memory_read', { path: '.trash/Inbox/Idee.md' }), 'invalid_path');
    ok(await c.call('memory_create', { path: 'Inbox/Idee.md', content: 'zweite\n' }));
    assert.match(ok(await c.call('memory_move_to_trash', { path: 'Inbox/Idee.md' })).trashed_to, /^\.trash\/Inbox\/Idee \(\d{8}-\d{6}\)\.md$/, 'gleicher Name im Papierkorb → Zeitstempel');
    // Audit: jede Änderung mit Client und sha, ohne Inhalt
    const au = (await h.adminCall('GET', 'audit?limit=100')).j.entries.filter(e => e.tool && e.tool.startsWith('memory_'));
    assert.ok(au.length >= 10);
    assert.ok(au.some(e => e.tool === 'memory_update' && e.ok && e.old_sha === cr.sha && e.new_sha === up.sha && e.client === 'Claude Desktop'));
    assert.ok(au.some(e => e.ok === false && e.code === 'sha_mismatch'));
    assert.ok(!JSON.stringify(au).includes('Version 2'), 'kein Notiz-Inhalt im Audit-Log');
});

test('Pfad-Regeln: Traversal, Punkt-Ordner, Symlinks, Endungen, Größe, geschützte Bereiche', async t => {
    const h = await setup({ MCPVAULT_MAX_NOTE_KB: '16' }); t.after(h.close);
    const c = await h.client((await h.issue('Prüfer')).token);
    for (const p of ['../x.md', 'a/../../x.md', '/etc/passwd', '.obsidian/app.json', '.git/config', 'Projekte/.git/x.md', 'a\\b.md', 'a//b.md', 'con.md', 'x.md ', 'a/./b.md', 'b\u0000.md'])
        bad(await c.call('memory_read', { path: p }), 'invalid_path');
    for (const p of ['notiz.txt', 'skript.js', 'bild.png', 'Projekte'])
        bad(await c.call('memory_create', { path: p, content: 'x' }), 'invalid_path');
    bad(await c.call('memory_list', { folder: '../' }), 'invalid_path');
    bad(await c.call('memory_search', { query: 'x', path: '../..' }), 'invalid_path');
    bad(await c.call('memory_history', { path: '../../etc/passwd.md' }), 'invalid_path');
    bad(await c.call('memory_create', { path: 'Inbox/gross.md', content: 'x'.repeat(17 * 1024) }), 'too_large');
    bad(await c.call('memory_create', { path: '00-Core/neu.md', content: 'x' }), 'protected');
    const core = ok(await c.call('memory_read', { path: '00-Core/AI_INSTRUCTIONS.md' }));
    bad(await c.call('memory_update', { path: '00-core/AI_INSTRUCTIONS.md', content: 'x', sha: core.sha }), 'protected');
    bad(await c.call('memory_move_to_trash', { path: '00-Core/AI_INSTRUCTIONS.md' }), 'protected');
    // Symlink im Repo (z. B. von einem anderen Rechner eingecheckt) → gesperrt, auch beim Schreiben
    const pc = h.otherClone('sym');
    fs.symlinkSync('/etc', path.join(pc.dir, 'Link')); fs.symlinkSync('../Projekte/GhostNode.md', path.join(pc.dir, 'Projekte/Kopie.md'));
    pc.write({}, 'Symlinks');
    await h.adminCall('POST', 'sync');
    assert.ok(fs.lstatSync(path.join(h.cfg.vaultDir, 'Link')).isSymbolicLink());
    bad(await c.call('memory_read', { path: 'Link/hostname.md' }), 'invalid_path');
    bad(await c.call('memory_read', { path: 'Projekte/Kopie.md' }), 'invalid_path');
    bad(await c.call('memory_create', { path: 'Link/neu.md', content: 'x' }), 'invalid_path');
    assert.ok(!ok(await c.call('memory_list', { recursive: true })).entries.some(e => e.path.startsWith('Link')), 'Symlinks nicht in der Liste');
    assert.equal(clean('Projekte/Café.md'), 'Projekte/Café.md'.normalize('NFC'));
});

test('Nur-Lesen-Token kann nicht schreiben', async t => {
    const h = await setup(); t.after(h.close);
    const c = await h.client((await h.issue('Gemini', false)).token);
    const names = (await c.rpc('tools/list', {})).j.result.tools.map(x => x.name).sort();
    assert.deepEqual(names, ['memory_history', 'memory_list', 'memory_read', 'memory_search']);
    ok(await c.call('memory_read', { path: 'Projekte/GhostNode.md' }));
    const before = remoteLog(h);
    bad(await c.call('memory_create', { path: 'Inbox/x.md', content: 'x' }), 'forbidden');
    bad(await c.call('memory_move_to_trash', { path: 'Projekte/GhostNode.md' }), 'forbidden');
    assert.equal(remoteLog(h), before);
});

test('Abgleich: Änderungen aus Obsidian werden gesehen; sha schützt vor verlorenen Änderungen', async t => {
    const h = await setup({ MCPVAULT_SYNC_SECONDS: '5' }); t.after(h.close);
    const c = await h.client((await h.issue('Claude')).token);
    const r1 = ok(await c.call('memory_read', { path: 'Projekte/GhostNode.md' }));
    const pc = h.otherClone('pc');
    pc.write({ 'Projekte/GhostNode.md': '# GhostNode\nam PC geändert\n' });
    // vor jedem Schreiben wird abgeglichen → alte sha passt nicht mehr
    const m = bad(await c.call('memory_update', { path: 'Projekte/GhostNode.md', content: 'überschreibt alles', sha: r1.sha }), 'sha_mismatch');
    assert.equal(remoteFile(h, 'Projekte/GhostNode.md'), '# GhostNode\nam PC geändert\n', 'nichts überschrieben');
    ok(await c.call('memory_update', { path: 'Projekte/GhostNode.md', content: '# GhostNode\nzusammen\n', sha: m.current_sha }));
    assert.equal(remoteFile(h, 'Projekte/GhostNode.md'), '# GhostNode\nzusammen\n');
});

test('Push abgelehnt: einmal rebase + erneut pushen; echter Konflikt → klarer Fehler, nichts kaputt', async t => {
    let hook = null;
    const h = await setup({}, { make: cfg => { const v = createVault({ cfg }); const orig = v.syncForWrite; v.syncForWrite = async () => { await orig(); if (hook) { const f = hook; hook = null; f(); } }; return { vault: v }; } });
    t.after(h.close);
    const c = await h.client((await h.issue('Claude')).token);
    const pc = h.otherClone('pc2');
    // zwischen Abgleich und Push ändert der PC eine andere Datei → Rebase klappt
    hook = () => pc.write({ 'Projekte/VRC Nexus.md': 'vom PC\n' });
    const r = ok(await c.call('memory_create', { path: 'Inbox/parallel.md', content: 'vom Server\n' }));
    assert.match(r.commit, /^[0-9a-f]{40}$/);
    assert.equal(remoteFile(h, 'Inbox/parallel.md'), 'vom Server\n');
    assert.equal(remoteFile(h, 'Projekte/VRC Nexus.md'), 'vom PC\n', 'Änderung vom PC bleibt erhalten (kein force-push)');
    // gleiche Datei, gleiche Stelle → Konflikt
    const cur = ok(await c.call('memory_read', { path: 'Inbox/parallel.md' }));
    hook = () => pc.write({ 'Inbox/parallel.md': 'PC gewinnt\n' });
    bad(await c.call('memory_update', { path: 'Inbox/parallel.md', content: 'Server will\n', sha: cur.sha }), 'conflict');
    assert.equal(remoteFile(h, 'Inbox/parallel.md'), 'PC gewinnt\n');
    assert.equal(git(h.cfg.vaultDir, 'status', '--porcelain'), '', 'Klon sauber');
    assert.equal(git(h.cfg.vaultDir, 'rev-parse', 'HEAD').trim(), git(h.bare, 'rev-parse', 'main').trim(), 'Klon = Stand von GitHub');
    // danach geht es normal weiter
    const now2 = ok(await c.call('memory_read', { path: 'Inbox/parallel.md' }));
    ok(await c.call('memory_update', { path: 'Inbox/parallel.md', content: 'beides\n', sha: now2.sha }));
});

test('Vault nicht erreichbar → klarer Fehler statt Absturz', async t => {
    const h = await setup({ MCPVAULT_REPO: '/gibt/es/nicht.git' }); t.after(h.close);
    const c = await h.client((await h.issue('Claude')).token);
    bad(await c.call('memory_read', { path: 'Projekte/GhostNode.md' }), 'vault_unavailable');
    bad(await c.call('memory_create', { path: 'Inbox/x.md', content: 'x' }), 'vault_unavailable');
    assert.match((await h.adminCall('GET', 'status')).j.vault.last_error, /nicht\.git|does not exist|not appear/i);
});
