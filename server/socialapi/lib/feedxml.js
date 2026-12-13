// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * Kleiner RSS-2.0-/Atom-Leser für die GhostSocial API (Open RSS, YouTube-Kanal-Feed). Eigene Umsetzung, nur Zeichenketten-Arbeit:
 * kein XML-Parser, keine DTD, keine Entitäten außer den fünf festen + Zahlen – ein Feed mit <!DOCTYPE oder <!ENTITY wird abgelehnt.
 * Gleiche Aufgabe wie np_openrss() der Webseite (inc/modules/nexuspulse.php) und rssParse() des Bots – neu geschrieben, nicht kopiert.
 */
const { decodeEntities, err } = require('./model');

const MAX = 4 * 1024 * 1024;
const esc = s => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
function inner(xml, tag) {   // Inhalt des ersten <tag>…</tag> (mit CDATA), sonst ''
    const m = new RegExp('<' + esc(tag) + '(?:\\s[^>]*)?>([\\s\\S]*?)</' + esc(tag) + '\\s*>', 'i').exec(xml);
    if (!m) return '';
    const c = /^\s*<!\[CDATA\[([\s\S]*?)\]\]>\s*$/.exec(m[1]);
    return c ? c[1] : decodeEntities(m[1].replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, '$1'));
}
function attr(xml, tag, name, where) {   // Attribut des ersten passenden <tag …>; where = Bedingung auf den Attribut-Text
    const re = new RegExp('<' + esc(tag) + '(\\s[^>]*?)/?>', 'gi');
    let m;
    while ((m = re.exec(xml))) {
        if (where && !where.test(m[1])) continue;
        const a = new RegExp('\\s' + esc(name) + '\\s*=\\s*(?:"([^"]*)"|\'([^\']*)\')', 'i').exec(m[1]);
        if (a) return decodeEntities(a[1] != null ? a[1] : a[2]);
    }
    return '';
}
/** → { title, entries: [{ id, title, link, author, authorUrl, published, html, image, raw }] } */
function parseFeed(xml) {
    xml = String(xml || '');
    if (xml.length > MAX) throw err(502, 'upstream_error', 'Feed zu groß.');
    if (/<!DOCTYPE|<!ENTITY/i.test(xml)) throw err(502, 'upstream_error', 'Feed mit DTD/Entitäten wird nicht gelesen.');
    if (!/<(rss|feed|rdf:RDF)[\s>]/i.test(xml)) throw err(502, 'upstream_error', 'Antwort ist kein RSS-/Atom-Feed.');
    const atom = /<feed[\s>]/i.test(xml) && !/<rss[\s>]/i.test(xml);
    const head = xml.split(atom ? /<entry[\s>]/i : /<item[\s>]/i)[0];
    const out = { title: inner(head, 'title').trim(), entries: [] };
    const re = atom ? /<entry[\s>][\s\S]*?<\/entry\s*>/gi : /<item[\s>][\s\S]*?<\/item\s*>/gi;
    let m;
    while ((m = re.exec(xml)) && out.entries.length < 100) {
        const x = m[0];
        const link = atom ? (attr(x, 'link', 'href', /rel\s*=\s*["']alternate["']/i) || attr(x, 'link', 'href')) : inner(x, 'link').trim();
        const authorBlock = /<author[\s>][\s\S]*?<\/author\s*>/i.exec(x);
        const html = inner(x, 'content:encoded') || inner(x, 'description') || inner(x, 'content') || inner(x, 'summary') || inner(x, 'media:description');
        let image = attr(x, 'media:content', 'url', /(medium\s*=\s*["']image|type\s*=\s*["']image)/i) || attr(x, 'media:thumbnail', 'url') || attr(x, 'enclosure', 'url', /type\s*=\s*["']image\//i);
        if (!image) { const im = /<img[^>]+src\s*=\s*["'](https:\/\/[^"']+)["']/i.exec(html); if (im) image = decodeEntities(im[1]); }
        out.entries.push({
            id: (inner(x, atom ? 'id' : 'guid') || link).trim(), title: inner(x, 'title').trim(), link,
            author: (inner(x, 'dc:creator') || (authorBlock ? inner(authorBlock[0], 'name') : '') || (atom ? '' : inner(x, 'author'))).trim(),
            authorUrl: authorBlock ? inner(authorBlock[0], 'uri').trim() : '',
            published: (inner(x, 'pubDate') || inner(x, 'published') || inner(x, 'updated') || inner(x, 'dc:date')).trim(),
            html, image, raw: x,
        });
    }
    return out;
}
module.exports = { parseFeed, inner, attr };
