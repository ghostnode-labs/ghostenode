// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Die Werkzeuge des MCP-Servers (Namen aus dem Entwurf „GhostNode Shared Memory“, docs/architecture.md der Besitzerin):
 * memory_search, memory_read, memory_list, memory_history (Recht read) und memory_create, memory_update, memory_append,
 * memory_link, memory_move_to_trash (Recht write). Nichts wird endgültig gelöscht; jede Änderung ist ein Git-Commit.
 * Eigene Umsetzung.
 */
const fs = require('fs');
const path = require('path');
const { ToolError, clean, resolve, caseConflict, isProtected, mimeOf } = require('./paths');
const { blobSha } = require('./vault');

const str = (d, extra = {}) => Object.assign({ type: 'string', description: d }, extra);
const PATH = str('Pfad der Notiz relativ zum Vault, z. B. „Projekte/GhostNode.md“');
const SHA = str('Versionskennung (sha) aus memory_read – schützt vor dem Überschreiben fremder Änderungen');
const RO = { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false };
const RW = (destructive, idempotent) => ({ readOnlyHint: false, destructiveHint: destructive, idempotentHint: idempotent, openWorldHint: false });

const DEFS = [
    { name: 'memory_search', scope: 'read', title: 'Vault durchsuchen', annotations: RO,
      description: 'Volltextsuche über die Markdown-Notizen des Vaults (alle Suchwörter müssen vorkommen, Groß-/Kleinschreibung egal). Liefert Pfad, Titel, Fundstelle.',
      inputSchema: { type: 'object', properties: { query: str('Suchwörter'), path: str('optional: nur in diesem Ordner suchen'), limit: { type: 'integer', minimum: 1, maximum: 50, description: 'höchstens so viele Treffer (Vorgabe 20)' } }, required: ['query'], additionalProperties: false } },
    { name: 'memory_read', scope: 'read', title: 'Notiz lesen', annotations: RO,
      description: 'Liest eine Notiz (.md) oder ein Bild. Liefert Inhalt und sha (für memory_update/memory_append).',
      inputSchema: { type: 'object', properties: { path: PATH }, required: ['path'], additionalProperties: false } },
    { name: 'memory_list', scope: 'read', title: 'Ordner auflisten', annotations: RO,
      description: 'Listet Unterordner und Notizen eines Ordners (ohne versteckte Ordner wie .obsidian).',
      inputSchema: { type: 'object', properties: { folder: str('Ordner relativ zum Vault, leer = oberste Ebene'), recursive: { type: 'boolean', description: 'auch Unterordner (höchstens 1000 Einträge)' } }, additionalProperties: false } },
    { name: 'memory_history', scope: 'read', title: 'Änderungsverlauf', annotations: RO,
      description: 'Git-Verlauf einer Notiz (Commit, Autor, Datum, Nachricht).',
      inputSchema: { type: 'object', properties: { path: PATH, limit: { type: 'integer', minimum: 1, maximum: 100, description: 'Vorgabe 20' } }, required: ['path'], additionalProperties: false } },
    { name: 'memory_create', scope: 'write', title: 'Notiz anlegen', annotations: RW(false, false),
      description: 'Legt eine neue Notiz an (der Pfad darf noch nicht existieren). Vorher mit memory_search nach vorhandenen Notizen suchen.',
      inputSchema: { type: 'object', properties: { path: PATH, content: str('Markdown-Inhalt (gern mit YAML-Frontmatter)') }, required: ['path', 'content'], additionalProperties: false } },
    { name: 'memory_update', scope: 'write', title: 'Notiz ersetzen', annotations: RW(true, false),
      description: 'Ersetzt den Inhalt einer vorhandenen Notiz. Braucht die sha aus memory_read; hat sich die Notiz inzwischen geändert, wird nichts gespeichert.',
      inputSchema: { type: 'object', properties: { path: PATH, content: str('neuer vollständiger Markdown-Inhalt'), sha: SHA }, required: ['path', 'content', 'sha'], additionalProperties: false } },
    { name: 'memory_append', scope: 'write', title: 'An Notiz anhängen', annotations: RW(false, false),
      description: 'Hängt Text an das Ende einer vorhandenen Notiz an. Mit sha nur, wenn die Notiz unverändert ist.',
      inputSchema: { type: 'object', properties: { path: PATH, text: str('anzuhängender Markdown-Text'), sha: SHA }, required: ['path', 'text'], additionalProperties: false } },
    { name: 'memory_link', scope: 'write', title: 'Notizen verlinken', annotations: RW(false, true),
      description: 'Fügt in der Notiz „from“ einen Wikilink [[…]] auf die Notiz „to“ hinzu (im Abschnitt „## Links“, wird bei Bedarf angelegt). Schon vorhanden → keine Änderung.',
      inputSchema: { type: 'object', properties: { from: str('Notiz, in die der Link kommt'), to: str('Ziel-Notiz'), label: str('optional: angezeigter Text'), section: str('optional: Überschrift des Abschnitts (Vorgabe „Links“)'), sha: SHA }, required: ['from', 'to'], additionalProperties: false } },
    { name: 'memory_move_to_trash', scope: 'write', title: 'In den Papierkorb', annotations: RW(true, false),
      description: 'Verschiebt eine Notiz in Obsidians Papierkorb (.trash) – kein endgültiges Löschen, im Git-Verlauf wiederherstellbar.',
      inputSchema: { type: 'object', properties: { path: PATH, sha: SHA }, required: ['path'], additionalProperties: false } },
];
const WRITE = new Set(DEFS.filter(d => d.scope === 'write').map(d => d.name));

function createTools({ cfg, vault, now = Date.now }) {
    const root = cfg.vaultDir;
    const abs = rel => resolve(root, rel);
    const readBuf = rel => { try { return fs.readFileSync(abs(rel)); } catch (e) { if (e.code === 'ENOENT' || e.code === 'EISDIR' || e.code === 'ENOTDIR') return null; throw e; } };
    const need = rel => { const b = readBuf(rel); if (b === null) throw new ToolError('not_found', `Notiz „${rel}“ gibt es nicht.`); return b; };
    const checkSha = (buf, sha) => {
        if (sha === undefined || sha === null || sha === '') return;
        if (typeof sha !== 'string' || blobSha(buf) !== sha) throw new ToolError('sha_mismatch', 'Die Notiz wurde inzwischen geändert – nichts gespeichert. Bitte neu lesen (memory_read) und die Änderung erneut anwenden.', { current_sha: blobSha(buf) });
    };
    const checkContent = (s, what = 'Inhalt') => {
        if (typeof s !== 'string') throw new ToolError('invalid_content', `${what} fehlt.`);
        if (s.includes('\u0000')) throw new ToolError('invalid_content', `${what} enthält ein Nullzeichen.`);
        return s;
    };
    const checkNote = buf => {
        if (buf.length > cfg.maxNoteBytes) throw new ToolError('too_large', `Notiz zu groß (höchstens ${Math.round(cfg.maxNoteBytes / 1024)} KB).`);
        const s = buf.toString('utf8');
        if (/^---\r?\n/.test(s) && !/\r?\n(---|\.\.\.)\s*(\r?\n|$)/.test(s.slice(3))) throw new ToolError('invalid_frontmatter', 'YAML-Frontmatter wird mit „---“ geöffnet, aber nicht geschlossen.');
    };
    const writable = rel => {
        if (isProtected(rel, cfg.protected)) throw new ToolError('protected', `„${rel}“ liegt in einem geschützten Bereich (${cfg.protected.join(', ')}) – nur lesen. Änderungen dort macht die Besitzerin selbst.`);
        const cc = caseConflict(root, rel);
        if (cc && cc !== rel) throw new ToolError('case_conflict', `Es gibt schon „${cc}“ (nur andere Groß-/Kleinschreibung) – bitte diesen Namen verwenden.`);
    };
    const put = (rel, text) => { const b = Buffer.from(text, 'utf8'); checkNote(b); const p = abs(rel); fs.mkdirSync(path.dirname(p), { recursive: true }); fs.writeFileSync(p, b); return blobSha(b); };
    const titleOf = (rel, s) => {
        const fm = /^---\r?\n([\s\S]*?)\r?\n---/.exec(s); const t = fm && /^title:\s*["']?(.+?)["']?\s*$/m.exec(fm[1]);
        if (t) return t[1].slice(0, 200);
        const h = /^#\s+(.+)$/m.exec(s); return h ? h[1].trim().slice(0, 200) : path.basename(rel, path.extname(rel));
    };

    function walk(folderRel, fn, maxEntries = 50000) {
        let n = 0;
        const go = (dirAbs, rel) => {
            let ents; try { ents = fs.readdirSync(dirAbs, { withFileTypes: true }); } catch (e) { return; }
            ents.sort((a, b) => a.name.localeCompare(b.name));
            for (const e of ents) {
                if (n >= maxEntries || e.name.startsWith('.') || e.isSymbolicLink()) continue;
                const r = rel ? rel + '/' + e.name : e.name;
                if (e.isDirectory()) { if (fn(r, true) !== false) go(path.join(dirAbs, e.name), r); }
                else if (e.isFile()) { n++; fn(r, false); }
            }
        };
        go(abs(folderRel), folderRel);
    }

    // ---- Lesen
    async function memory_search(a) {
        const q = String(a.query || '').normalize('NFC').toLowerCase().trim();
        const terms = [...new Set(q.split(/\s+/).filter(Boolean))].slice(0, 8);
        if (!terms.length || q.length > 300) throw new ToolError('invalid_query', 'Suchwörter fehlen (höchstens 300 Zeichen).');
        const folder = a.path ? clean(a.path, { kind: 'folder' }) : '';
        const limit = Math.min(50, Math.max(1, parseInt(a.limit, 10) || 20));
        const hits = [];
        walk(folder, (rel, isDir) => {
            if (isDir || path.extname(rel).toLowerCase() !== '.md') return;
            let s; try { const st = fs.statSync(abs(rel)); if (st.size > cfg.maxNoteBytes * 2) return; s = fs.readFileSync(abs(rel), 'utf8'); } catch (e) { return; }
            const low = s.toLowerCase(), name = rel.toLowerCase();
            let score = 0;
            for (const t of terms) {
                const inName = name.includes(t); let c = 0, i = -1;
                while ((i = low.indexOf(t, i + 1)) !== -1 && c < 100) c++;
                if (!c && !inName) return;
                score += c + (inName ? 5 : 0);
            }
            const at = Math.max(0, low.indexOf(terms[0]));
            const line = s.slice(0, at).split('\n').length;
            const snippet = (at > 80 ? '…' : '') + s.slice(Math.max(0, at - 80), at + 160).replace(/\s+/g, ' ').trim() + (at + 160 < s.length ? '…' : '');
            hits.push({ path: rel, title: titleOf(rel, s), score, line, snippet });
        });
        hits.sort((x, y) => y.score - x.score || x.path.localeCompare(y.path));
        return { query: a.query, total: hits.length, results: hits.slice(0, limit) };
    }
    async function memory_read(a) {
        const rel = clean(a.path, { kind: 'file' });
        const buf = readBuf(rel);
        if (buf === null) throw new ToolError('not_found', `„${rel}“ gibt es nicht.`);
        const mime = mimeOf(rel);
        if (mime) {
            if (buf.length > cfg.maxImageBytes) throw new ToolError('too_large', 'Bild zu groß (höchstens 5 MB).');
            return { $content: [{ type: 'image', data: buf.toString('base64'), mimeType: mime }], path: rel, sha: blobSha(buf), size: buf.length, mimeType: mime };
        }
        if (buf.length > cfg.maxNoteBytes * 2) throw new ToolError('too_large', 'Notiz zu groß zum Lesen.');
        return { path: rel, sha: blobSha(buf), size: buf.length, content: buf.toString('utf8') };
    }
    async function memory_list(a) {
        const folder = clean(a.folder || '', { kind: 'folder' });
        if (folder) { let st; try { st = fs.statSync(abs(folder)); } catch (e) { st = null; } if (!st || !st.isDirectory()) throw new ToolError('not_found', `Ordner „${folder}“ gibt es nicht.`); }
        const entries = []; let truncated = false;
        walk(folder, (rel, isDir) => {
            if (entries.length >= 1000) { truncated = true; return false; }
            const ext = path.extname(rel).toLowerCase();
            if (isDir) entries.push({ path: rel, type: 'folder' });
            else if (ext === '.md') entries.push({ path: rel, type: 'note' });
            else if (mimeOf(rel)) entries.push({ path: rel, type: 'image' });
            if (isDir && !a.recursive) return false;
        });
        return { folder, entries, truncated };
    }
    async function memory_history(a) {
        const rel = clean(a.path, { kind: 'file' });
        const n = Math.min(100, Math.max(1, parseInt(a.limit, 10) || 20));
        return { path: rel, history: await vault.history(rel, n) };
    }

    // ---- Schreiben (immer: abgleichen → prüfen → ändern → Commit + Push; bei Fehler lokalen Stand verwerfen)
    async function memory_create(a) {
        const rel = clean(a.path); checkContent(a.content); writable(rel);
        if (readBuf(rel) !== null || fs.existsSync(abs(rel))) throw new ToolError('exists', `„${rel}“ gibt es schon – zum Ändern memory_read + memory_update.`);
        const sha = put(rel, a.content);
        return { $paths: [rel], path: rel, sha, created: true };
    }
    async function memory_update(a) {
        const rel = clean(a.path); checkContent(a.content); writable(rel);
        if (typeof a.sha !== 'string' || !/^[0-9a-f]{40}$/.test(a.sha)) throw new ToolError('sha_required', 'sha fehlt – zuerst memory_read, dann die sha mitgeben.');
        const old = need(rel); checkSha(old, a.sha);
        const sha = put(rel, a.content);
        return { $paths: [rel], $old: a.sha, path: rel, sha, previous_sha: a.sha, changed: sha !== a.sha };
    }
    async function memory_append(a) {
        const rel = clean(a.path); checkContent(a.text, 'Text'); writable(rel);
        if (!a.text.trim()) throw new ToolError('invalid_content', 'Text ist leer.');
        const old = need(rel); checkSha(old, a.sha);
        let s = old.toString('utf8'); if (s && !s.endsWith('\n')) s += '\n';
        const sha = put(rel, s + a.text + (a.text.endsWith('\n') ? '' : '\n'));
        return { $paths: [rel], $old: blobSha(old), path: rel, sha, previous_sha: blobSha(old) };
    }
    async function memory_link(a) {
        const from = clean(a.from), to = clean(a.to); writable(from);
        if (from === to) throw new ToolError('invalid_link', 'Eine Notiz verlinkt nicht auf sich selbst.');
        const old = need(from); checkSha(old, a.sha);
        if (readBuf(to) === null) throw new ToolError('not_found', `Ziel „${to}“ gibt es nicht.`);
        const label = a.label === undefined ? '' : String(a.label).replace(/[\[\]|\r\n]/g, ' ').trim().slice(0, 100);
        const section = a.section === undefined ? 'Links' : String(a.section).replace(/[\r\n#]/g, ' ').trim().slice(0, 80) || 'Links';
        const target = to.replace(/\.md$/i, '');
        let s = old.toString('utf8');
        const esc = x => x.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        if (new RegExp('\\[\\[' + esc(target) + '(\\.md)?(\\||#|\\]\\])', 'i').test(s)) return { path: from, sha: blobSha(old), to, changed: false };
        const link = `- [[${target}${label ? '|' + label : ''}]]`;
        const lines = s.split('\n');
        const hi = lines.findIndex(l => new RegExp('^(#{1,6})\\s+' + esc(section) + '\\s*$', 'i').test(l));
        if (hi === -1) s = s.replace(/\s*$/, '') + `\n\n## ${section}\n${link}\n`;
        else {
            const lvl = /^#+/.exec(lines[hi])[0].length;
            let end = lines.findIndex((l, i) => i > hi && /^(#{1,6})\s/.test(l) && /^#+/.exec(l)[0].length <= lvl);
            if (end === -1) end = lines.length;
            let ins = end; while (ins > hi + 1 && lines[ins - 1].trim() === '') ins--;
            lines.splice(ins, 0, link); s = lines.join('\n'); if (!s.endsWith('\n')) s += '\n';
        }
        const sha = put(from, s);
        return { $paths: [from], $old: blobSha(old), path: from, sha, to, changed: true };
    }
    async function memory_move_to_trash(a) {
        const rel = clean(a.path); writable(rel);
        const old = need(rel); checkSha(old, a.sha);
        let dest = cfg.trashDir + '/' + rel;
        if (fs.existsSync(path.join(root, dest))) {
            const st = new Date(now()).toISOString().replace(/[-:]/g, '').replace('T', '-').slice(0, 15);
            dest = dest.replace(/\.md$/i, '') + ` (${st}).md`;
        }
        const destAbs = path.join(root, dest);
        fs.mkdirSync(path.dirname(destAbs), { recursive: true });
        fs.renameSync(abs(rel), destAbs);
        return { $paths: [rel, dest], $old: blobSha(old), path: rel, trashed_to: dest, restore_hint: 'Wiederherstellen: in Obsidian aus dem Papierkorb (.trash) zurückholen oder über den Git-Verlauf.' };
    }

    const HANDLERS = { memory_search, memory_read, memory_list, memory_history, memory_create, memory_update, memory_append, memory_link, memory_move_to_trash };

    /** call(name, args, client) → Ergebnis-Objekt; Schreiben nacheinander, mit Abgleich vorher und Commit + Push danach */
    async function call(name, args, client) {
        const h = HANDLERS[name];
        if (!h) throw new ToolError('unknown_tool', `Unbekanntes Werkzeug: ${name}`);
        if (WRITE.has(name) && !client.scopes.includes('write')) throw new ToolError('forbidden', 'Dieser Zugang darf nur lesen.');
        if (!WRITE.has(name)) return vault.exclusive(async () => { await vault.syncForRead(); return h(args || {}); });
        return vault.exclusive(async () => {
            await vault.syncForWrite();
            let r;
            try {
                r = await h(args || {});
                if (r.changed === false && !r.$paths) return r;
                const target = r.trashed_to ? `${r.path} → ${r.trashed_to}` : r.path;
                const commit = await vault.commit(r.$paths, `${name}: ${target} (Client: ${client.name})`, { force: !!r.trashed_to });
                return Object.assign(r, { commit: commit || null });
            } catch (e) { await vault.dropLocal(); throw e; }
        });
    }
    return { call, defs: scopes => DEFS.filter(d => scopes.includes(d.scope)).map(({ scope, ...d }) => d), isWrite: n => WRITE.has(n) };
}

module.exports = { createTools, DEFS };
