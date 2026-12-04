// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Pfade im Vault prüfen – eigene Umsetzung nach den Regeln aus „GhostNode Shared Memory“ (docs/security.md der Besitzerin):
 * nur relative Pfade innerhalb des Vaults, kein „..“, keine Punkt-Ordner (.obsidian, .git, .trash), keine Symlinks,
 * schreiben nur *.md, lesen zusätzlich Bilder. Namen so, dass sie auch unter Windows/macOS (Obsidian Git) funktionieren.
 */
const fs = require('fs');
const path = require('path');

class ToolError extends Error {
    constructor(code, message, data) { super(message); this.code = code; this.data = data; }
}
const IMAGES = { '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.webp': 'image/webp' };
const BAD = /[\u0000-\u001f\u007f\\<>:"|?*]/;
const RESERVED = /^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?$/i;

/** clean(p, {kind: 'note'|'file'|'folder'}) → normalisierter relativer Pfad oder ToolError invalid_path */
function clean(p, { kind = 'note' } = {}) {
    if (typeof p !== 'string') throw new ToolError('invalid_path', 'Pfad fehlt.');
    let s = p.normalize('NFC');
    if (kind === 'folder') s = s.replace(/\/+$/, '');
    if (kind === 'folder' && (s === '' || s === '.')) return '';
    const bad = why => { throw new ToolError('invalid_path', `Ungültiger Pfad „${String(p).slice(0, 120)}“: ${why}`); };
    if (s.length > 400) bad('zu lang');
    if (BAD.test(s)) bad('Steuerzeichen, „\\“ oder eines von < > : " | ? * sind nicht erlaubt');
    if (s.startsWith('/')) bad('nur relative Pfade innerhalb des Vaults');
    for (const seg of s.split('/')) {
        if (seg === '') bad('leerer Abschnitt');
        if (seg === '.' || seg === '..') bad('„.“ und „..“ sind nicht erlaubt');
        if (seg.startsWith('.')) bad('versteckte Ordner/Dateien (.obsidian, .git, .trash …) sind gesperrt');
        if (seg.length > 150) bad('Abschnitt zu lang');
        if (/[ .]$/.test(seg)) bad('Abschnitt endet mit Leerzeichen oder Punkt');
        if (RESERVED.test(seg)) bad('reservierter Name');
    }
    if (kind === 'folder') return s;
    const ext = path.extname(s).toLowerCase();
    if (ext === '.md') return s;
    if (kind === 'file' && IMAGES[ext]) return s;
    bad(kind === 'file' ? 'nur .md-Notizen und Bilder (png, jpg, gif, webp)' : 'nur .md-Notizen');
}

/** resolve(root, rel) → absoluter Pfad; lehnt Symlinks auf dem Weg ab (auch wenn das Ziel im Vault läge) */
function resolve(root, rel) {
    const abs = path.resolve(root, rel);
    if (abs !== root && !abs.startsWith(root + path.sep)) throw new ToolError('invalid_path', 'Pfad außerhalb des Vaults.');
    let cur = root;
    for (const seg of rel ? rel.split('/') : []) {
        cur = path.join(cur, seg);
        let st; try { st = fs.lstatSync(cur); } catch (e) { break; }   // Rest existiert noch nicht
        if (st.isSymbolicLink()) throw new ToolError('invalid_path', 'Symbolische Links sind gesperrt.');
    }
    return abs;
}

/** caseConflict(root, rel) → vorhandener Name, der sich nur in Groß-/Kleinschreibung unterscheidet (Windows/macOS-Clients), sonst '' */
function caseConflict(root, rel) {
    let cur = root, done = '';
    for (const seg of rel.split('/')) {
        let names; try { names = fs.readdirSync(cur); } catch (e) { return ''; }
        if (names.includes(seg)) { cur = path.join(cur, seg); done = done ? done + '/' + seg : seg; continue; }
        const other = names.find(n => n.toLowerCase() === seg.toLowerCase());
        return other ? (done ? done + '/' + other : other) : '';
    }
    return '';
}

const isProtected = (rel, list) => list.some(p => { const a = rel.toLowerCase(), b = p.toLowerCase(); return a === b || a.startsWith(b + '/'); });
const mimeOf = rel => IMAGES[path.extname(rel).toLowerCase()] || '';

module.exports = { ToolError, clean, resolve, caseConflict, isProtected, mimeOf, IMAGES };
