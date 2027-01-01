// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostSocial API – einheitliche Modelle (SocialPost, SocialUser, SocialMedia, Vorschlag) und Fehler.
 * Eigene Umsetzung. Die Idee „ein Beitragsmodell für alle Plattformen“ stammt aus der Anfrage der Besitzerin; als Anschauung
 * wurde das Beitragsmodell des Bots Lawliet gelesen (github.com/Aninoss/lawliet-bot, GPL-3.0, modules/reddit/RedditPost.java) –
 * nichts davon übernommen: andere Felder, andere Namen, verschachtelte Objekte statt flacher Liste.
 */

class ApiError extends Error {
    /** @param {number} status HTTP-Status  @param {string} code maschinenlesbar  @param {string} message deutsch, ohne Geheimnisse */
    constructor(status, code, message, extra = {}) { super(message); this.status = status; this.code = code; Object.assign(this, extra); }
}
const err = (status, code, message, extra) => new ApiError(status, code, message, extra);

const CTRL = /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g;
/** Text säubern: nur Zeichenketten/Zahlen, Steuerzeichen raus, Länge begrenzt (nach Codepunkten, nie mitten im Zeichen) */
function text(v, max = 300) {
    if (typeof v === 'number' && Number.isFinite(v)) v = String(v);
    if (typeof v !== 'string') return '';
    const s = v.replace(CTRL, '').trim();
    return s.length <= max ? s : Array.from(s).slice(0, max).join('');
}
/** nur https-Adressen ohne Zugangsdaten, sonst '' */
function httpsUrl(v, max = 2000) {
    if (typeof v !== 'string' || v.length > max || !/^https:\/\//i.test(v)) return '';
    let u; try { u = new URL(v); } catch (e) { return ''; }
    if (u.protocol !== 'https:' || u.username || u.password || !u.hostname.includes('.')) return '';
    return u.href;
}
/** Zeit → ISO 8601 (UTC) oder ''; Zahlen < 1e11 gelten als Sekunden */
function iso(v) {
    if (v == null || v === '') return '';
    let d;
    if (typeof v === 'number') d = new Date(v < 1e11 ? v * 1000 : v);
    else d = new Date(String(v));
    return Number.isNaN(d.getTime()) || d.getTime() <= 0 ? '' : d.toISOString();
}
/** Zahl ≥ 0 oder null (unbekannt) */
function count(v) {
    if (v == null || v === '') return null;
    const n = Number(v);
    return Number.isFinite(n) && n >= 0 ? Math.floor(n) : null;
}
const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };
function decodeEntities(s) {
    return String(s).replace(/&(#x[0-9a-f]{1,6}|#[0-9]{1,7}|[a-z]{2,8});/gi, (m, e) => {
        if (e[0] === '#') { const n = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10); return n > 0 && n <= 0x10ffff && !(n >= 0xd800 && n <= 0xdfff) ? String.fromCodePoint(n) : ''; }
        const k = e.toLowerCase(); return Object.prototype.hasOwnProperty.call(ENT, k) ? ENT[k] : m;
    });
}
/** HTML → reiner Text (Absätze/Zeilenumbrüche als Leerzeichen bzw. Zeilen, Skripte und Stile ganz weg) */
function htmlToText(html, max = 4000) {
    let s = String(html == null ? '' : html);
    s = s.replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, ' ').replace(/<!--[\s\S]*?-->/g, ' ');
    s = s.replace(/<br\s*\/?>/gi, '\n').replace(/<\/(p|div|li|h[1-6]|blockquote)\s*>/gi, '\n').replace(/<[^>]{0,2000}>/g, '');
    s = decodeEntities(s).replace(/[ \t\r\f\v]+/g, ' ').replace(/ ?\n ?/g, '\n').replace(/\n{3,}/g, '\n\n');
    return text(s.replace(/</g, '‹'), max);   // übrig gebliebene „<“ können kein Tag mehr sein
}

const MEDIA_TYPES = ['image', 'video', 'gif', 'audio', 'link'];
/** SocialMedia oder null (ohne gültige https-Adresse).
 *  Zusätze nur, wenn vorhanden (ältere Aufrufer sehen dieselbe Form): hls (HLS-Liste, .m3u8), sd (kleinere Fassung), audio (true/false), duration (Sekunden). */
function media(type, url, extra = {}) {
    const u = httpsUrl(url);
    if (!u) return null;
    const m = { type: MEDIA_TYPES.includes(type) ? type : 'link', url: u, preview: httpsUrl(extra.preview), width: count(extra.width), height: count(extra.height), alt: text(extra.alt, extra.altMax || 500) };
    if (extra.hls) { const h = httpsUrl(extra.hls); if (h) m.hls = h; }
    if (extra.sd) { const h = httpsUrl(extra.sd); if (h) m.sd = h; }
    if (typeof extra.audio === 'boolean') m.audio = extra.audio;
    if (extra.duration != null && Number.isFinite(Number(extra.duration)) && Number(extra.duration) >= 0) m.duration = Math.round(Number(extra.duration) * 10) / 10;
    return m;
}
/** Schlagwörter: Liste kurzer Texte (höchstens 60), doppelte raus */
function tags(list) {
    const out = [];
    for (const t of Array.isArray(list) ? list : []) { const v = text(t, 64); if (v && !out.includes(v)) out.push(v); if (out.length >= 60) break; }
    return out;
}
function author(a = {}) {
    return { id: text(a.id, 200), handle: text(a.handle, 200), name: text(a.name, 200), url: httpsUrl(a.url), avatar: httpsUrl(a.avatar) };
}
function plain(o) {   // plattformeigene Zusätze: nur flache, einfache Werte
    const out = {};
    for (const [k, v] of Object.entries(o || {})) {
        if (!/^[a-z][a-z0-9_]{0,30}$/.test(k)) continue;
        if (typeof v === 'boolean' || v === null) out[k] = v;
        else if (typeof v === 'number') { if (Number.isFinite(v)) out[k] = v; }
        else if (typeof v === 'string') out[k] = text(v, 500);
    }
    return out;
}
/** SocialPost */
function post(p) {
    return {
        provider: text(p.provider, 20), id: text(p.id, 300), url: httpsUrl(p.url), author: author(p.author),
        title: text(p.title, 300), description: text(p.description, 4000),
        media: (p.media || []).filter(Boolean).slice(0, 20),
        statistics: { likes: count(p.likes), comments: count(p.comments), shares: count(p.shares), views: count(p.views) },
        nsfw: p.nsfw === true, created_at: iso(p.created_at), source: text(p.source, 200), lang: text(p.lang, 12), platform: plain(p.platform),
        ...(Array.isArray(p.tags) ? { tags: tags(p.tags) } : {}),
    };
}
/** SocialUser */
function user(u) {
    return {
        provider: text(u.provider, 20), id: text(u.id, 300), handle: text(u.handle, 200), name: text(u.name, 200), url: httpsUrl(u.url),
        description: text(u.description, 2000), avatar: httpsUrl(u.avatar), banner: httpsUrl(u.banner),
        statistics: { followers: count(u.followers), following: count(u.following), posts: count(u.posts) },
        nsfw: u.nsfw === true, created_at: iso(u.created_at), platform: plain(u.platform),
    };
}
/** Vorschlag für die Autovervollständigung */
function suggestion(s) {
    return { provider: text(s.provider, 20), kind: s.kind === 'user' ? 'user' : 'source', value: text(s.value, 200), label: text(s.label, 200), nsfw: s.nsfw === true, followers: count(s.followers), avatar: httpsUrl(s.avatar) };
}

module.exports = { ApiError, err, text, httpsUrl, iso, count, decodeEntities, htmlToText, media, tags, post, user, suggestion };
