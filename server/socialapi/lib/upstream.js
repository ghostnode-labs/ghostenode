// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostSocial API – Abrufe nach außen. Eigene Umsetzung, nur eingebaute Module (https, dns, net).
 *  - nur https, kein Benutzer/Passwort in der Adresse, Standard-Port
 *  - jede aufgelöste Adresse (A und AAAA) muss öffentlich sein; die geprüfte Adresse wird für die Verbindung festgehalten
 *    (eigener lookup → kein Wechsel der Adresse zwischen Prüfung und Abruf). Bereiche nach der IANA-Liste besonderer Adressen
 *    (RFC 6890) über net.BlockList. Gleiche Aufgabe wie netsafe.js des Discord-Bots – hier neu und kleiner geschrieben.
 *  - Weiterleitungen werden nicht automatisch verfolgt, sondern einzeln geprüft (höchstens 3)
 *  - Zeitlimit, Größenlimit, Bremse je Anbieter (Token-Eimer) und Sicherung je Anbieter + Zielrechner (Circuit Breaker)
 *  - EINE eng begrenzte Ausnahme (loopback): die eigene Nitter-Instanz der Besitzerin auf http://127.0.0.1:<port> – nur wenn sie
 *    konfiguriert ist (SOCIALAPI_NITTER_LOCAL, vom Root-Script gesetzt), nur für genau diese Bremse („nitter“), genau diese Adresse
 *    und genau diesen Port; Weiterleitungen dorthin bleiben verboten (sie laufen weiter durch checkUrl). Alles andere unverändert.
 */
const https = require('https');
const http = require('http');
const dns = require('dns');
const net = require('net');
const zlib = require('zlib');
const { err, ApiError } = require('./model');

const BLOCK = new net.BlockList();
for (const [a, n] of [['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
    ['192.88.99.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4]]) BLOCK.addSubnet(a, n, 'ipv4');
for (const [a, n] of [['::', 127], ['64:ff9b::', 96], ['64:ff9b:1::', 48], ['100::', 64], ['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8]]) BLOCK.addSubnet(a, n, 'ipv6');
/** true = Adresse ist nicht öffentlich (oder keine Adresse) */
function ipBlocked(ip) {
    const fam = net.isIP(ip);
    if (!fam) return true;
    return BLOCK.check(ip, fam === 6 ? 'ipv6' : 'ipv4');   // IPv4-in-IPv6 (::ffff:a.b.c.d) prüft BlockList gegen die IPv4-Regeln
}
/** Adresse prüfen → URL-Objekt; wirft bei allem außer https://rechner.tld[:443]/… */
function checkUrl(u) {
    let url; try { url = new URL(u); } catch (e) { throw err(502, 'upstream_error', 'Ungültige Adresse.'); }
    if (url.protocol !== 'https:' || url.username || url.password || (url.port && url.port !== '443')) throw err(502, 'upstream_error', 'Nur https-Adressen ohne Zugangsdaten und ohne eigenen Port.');
    const h = url.hostname;
    if (net.isIP(h.replace(/^\[|\]$/g, '')) || !h.includes('.') || h.endsWith('.') || /\.(local|localhost|internal|lan|home|arpa|onion)$/i.test(h)) throw err(502, 'upstream_error', 'Dieser Rechnername ist nicht erlaubt.');
    return url;
}
/** alle Adressen auflösen und prüfen → [{address, family}] */
async function resolvePublic(hostname, lookup = dns.promises.lookup) {
    let all;
    try { all = await lookup(hostname, { all: true, verbatim: true }); } catch (e) { throw err(502, 'upstream_error', 'Rechnername nicht auflösbar.'); }
    if (!all.length || all.some(a => ipBlocked(a.address))) throw err(502, 'upstream_error', 'Rechner zeigt auf ein internes oder privates Netz.');
    return all;
}

/** Antwort lesen (gzip, Größenlimit) – gemeinsam für https und die lokale Ausnahme */
function collect(req, res, maxBytes, resolve, reject) {
    const chunks = []; let n = 0;
    const enc = String(res.headers['content-encoding'] || '').toLowerCase();
    const stream = enc === 'gzip' ? res.pipe(zlib.createGunzip()) : res;
    stream.on('data', d => { n += d.length; if (n > maxBytes) { req.destroy(err(502, 'upstream_error', 'Antwort zu groß.')); return; } chunks.push(d); });
    stream.on('error', e => reject(e instanceof ApiError ? e : err(502, 'upstream_error', 'Antwort unlesbar.')));
    stream.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks) }));
}

/** Standard-Transport: ein https-Abruf ohne Weiterleitung → { status, headers, body: Buffer } */
function httpsTransport(url, { method = 'GET', headers = {}, body, timeout = 12000, maxBytes = 2 * 1024 * 1024, lookup } = {}) {
    return new Promise((resolve, reject) => {
        const u = checkUrl(url);
        resolvePublic(u.hostname, lookup).then(addrs => {
            const pin = addrs[0];
            const req = https.request({
                host: u.hostname, servername: u.hostname, port: 443, path: u.pathname + u.search, method,
                headers: Object.assign({ 'Accept-Encoding': 'gzip' }, headers), agent: false,
                lookup: (h, o, cb) => (o && o.all ? cb(null, [pin]) : cb(null, pin.address, pin.family)),   // festgehaltene, geprüfte Adresse
            }, res => collect(req, res, maxBytes, resolve, reject));
            req.setTimeout(timeout, () => req.destroy(err(504, 'upstream_timeout', 'Plattform antwortet nicht rechtzeitig.')));
            req.on('error', e => reject(e instanceof ApiError ? e : err(502, 'upstream_error', 'Plattform nicht erreichbar.')));
            if (body != null) req.write(body);
            req.end();
        }, reject);
    });
}

/**
 * Transport NUR für die lokale Ausnahme: http zu 127.0.0.1:<port> – ohne DNS (feste Adresse), ohne Weiterleitung.
 * Wird ausschließlich von request() benutzt, nachdem localUrl() Bremse, Adresse und Port geprüft hat.
 * Nicht erreichbar ⇒ ApiError mit offline: true (der Anbieter meldet dann „eigene Instanz läuft nicht“).
 */
function loopbackTransport(url, { method = 'GET', headers = {}, body, timeout = 12000, maxBytes = 2 * 1024 * 1024 } = {}) {
    return new Promise((resolve, reject) => {
        let u; try { u = new URL(url); } catch (e) { reject(err(502, 'upstream_error', 'Ungültige Adresse.')); return; }
        if (u.protocol !== 'http:' || u.hostname !== '127.0.0.1' || !u.port) { reject(err(502, 'upstream_error', 'Nur die eigene lokale Instanz.')); return; }
        const req = http.request({ host: '127.0.0.1', family: 4, port: Number(u.port), path: u.pathname + u.search, method,
            headers: Object.assign({ 'Accept-Encoding': 'gzip' }, headers), agent: false }, res => collect(req, res, maxBytes, resolve, reject));
        req.setTimeout(timeout, () => req.destroy(err(504, 'upstream_timeout', 'Eigene Instanz antwortet nicht rechtzeitig.')));
        req.on('error', e => reject(e instanceof ApiError ? e : err(502, 'upstream_error', 'Eigene Instanz nicht erreichbar.', { offline: true })));
        if (body != null) req.write(body);
        req.end();
    });
}

/**
 * createUpstream({ transport, now, log, perMin: { anbieter: n }, userAgent, loopback: { bucket, port } | null, loopbackTransport })
 * request(bucket, url, { headers, method, body, as: 'json'|'text', timeout, maxBytes, okStatus: [..], redirects: 0..3 }) → { status, data, headers }
 * allowHost(hostname) → bool: optionale Prüfung jedes Weiterleitungsziels (z. B. nur der eigene Rechner, nie eine gesperrte 18+-Instanz).
 * „bucket“ = Name der Bremse (meist der Anbieter). Fehler sind immer ApiError – nie mit Adresse, Kopfzeilen oder Geheimnissen.
 * okStatus: diese Status wertet der Anbieter selbst aus – auch 429/5xx (dann ohne Bremse/Sicherung; nur auf ausdrücklichen Wunsch).
 * loopback: einzige Ausnahme von „nur öffentliche https-Adressen“ – http://127.0.0.1:<port>/… NUR für die Bremse loopback.bucket.
 */
const LOOPBACK_BUCKETS = ['nitter'];   // nur diese Bremse darf eine lokale Ausnahme haben (eigene Nitter-Instanz der Besitzerin)
function createUpstream({ transport = httpsTransport, now = Date.now, log = () => {}, perMin = {}, userAgent = 'GhostNodeSocialAPI', loopback = null, loopbackTransport: lbTransport = loopbackTransport } = {}) {
    const buckets = new Map(), breakers = new Map();
    const lb = loopback && LOOPBACK_BUCKETS.includes(loopback.bucket) && Number.isInteger(loopback.port) && loopback.port >= 1024 && loopback.port <= 65535 ? { bucket: loopback.bucket, port: String(loopback.port) } : null;
    /** URL-Objekt, wenn GENAU die erlaubte lokale Adresse gemeint ist (Bremse, http, 127.0.0.1, Port, ohne Zugangsdaten) – sonst null */
    function localUrl(bucket, url) {
        if (!lb || bucket !== lb.bucket || !String(url).startsWith('http://127.0.0.1:' + lb.port + '/')) return null;   // wörtlich, keine anderen Schreibweisen (0x7f.1 …)
        let u; try { u = new URL(url); } catch (e) { return null; }
        return u.protocol === 'http:' && u.hostname === '127.0.0.1' && u.port === lb.port && !u.username && !u.password ? u : null;
    }
    function take(name) {
        const cap = perMin[name] || 60, t = now();
        let b = buckets.get(name); if (!b) { b = { tokens: cap, t }; buckets.set(name, b); }
        b.tokens = Math.min(cap, b.tokens + (t - b.t) / 60000 * cap); b.t = t;
        if (b.tokens < 1) throw err(429, 'upstream_budget', 'Zu viele Abrufe bei dieser Plattform – kurz warten.', { retry_after: Math.ceil((1 - b.tokens) / cap * 60) });
        b.tokens -= 1;
    }
    const bk = k => { let b = breakers.get(k); if (!b) { b = { fails: 0, until: 0, pause: 0 }; breakers.set(k, b); } return b; };
    function trip(k, forMs) { const b = bk(k); b.pause = forMs || Math.min(15 * 60000, b.pause ? b.pause * 2 : 60000); b.until = now() + b.pause; log('warn', 'breaker_open', { key: k, seconds: Math.round(b.pause / 1000) }); }
    function failed(k) { const b = bk(k); b.fails++; if (b.fails >= 5 || b.pause) trip(k); }
    function succeeded(k) { const b = bk(k); b.fails = 0; b.pause = 0; b.until = 0; }

    async function request(bucket, url, opt = {}) {
        const local = localUrl(bucket, url);
        let u = local || checkUrl(url);
        const key = bucket + '|' + u.hostname, b = bk(key);
        if (b.until > now()) throw err(503, 'provider_paused', 'Plattform antwortet gerade nicht – Abrufe pausieren kurz.', { retry_after: Math.ceil((b.until - now()) / 1000) });
        take(bucket);
        let res, hops = 0;
        const headers = Object.assign({ 'User-Agent': userAgent, Accept: opt.as === 'text' ? 'application/atom+xml, application/rss+xml, application/xml;q=0.9, text/xml;q=0.8' : 'application/json' }, opt.headers || {});
        try {
            for (;;) {
                res = await (local && u === local ? lbTransport : transport)(u.href, { method: opt.method || 'GET', headers, body: opt.body, timeout: opt.timeout, maxBytes: opt.maxBytes });
                if (![301, 302, 303, 307, 308].includes(res.status)) break;
                const loc = res.headers && (res.headers.location || res.headers.Location);
                if (!loc || ++hops > (opt.redirects == null ? 3 : opt.redirects)) throw err(502, 'upstream_error', 'Zu viele Weiterleitungen.');
                const next = checkUrl(new URL(loc, u).href);
                if (opt.allowHost && !opt.allowHost(next.hostname)) throw err(502, 'upstream_error', 'Weiterleitung zu einem nicht erlaubten Rechner – abgebrochen.');   // feste/gesperrte Rechner (eigene Dienste, 18+-Instanz)
                if (next.hostname !== u.hostname) { delete headers.Authorization; delete headers.Cookie; }   // Zugangsdaten nie an einen anderen Rechner
                u = next;
            }
        } catch (e) { failed(key); throw e instanceof ApiError ? e : err(502, 'upstream_error', 'Plattform nicht erreichbar.'); }
        const s = res.status, h = res.headers || {};
        const own = !!(opt.okStatus && opt.okStatus.includes(s));   // vom Anbieter selbst ausgewertet (auch 429/5xx)
        if (!own && (s === 429 || s === 503)) {
            const ra = Math.min(900, Math.max(30, parseInt(h['retry-after'] || h['x-ratelimit-reset'], 10) || 60));
            trip(key, ra * 1000);
            throw err(s === 429 ? 429 : 503, s === 429 ? 'upstream_budget' : 'provider_paused', 'Plattform bremst gerade – später erneut.', { retry_after: ra });
        }
        if (!own && s >= 500) { failed(key); throw err(502, 'upstream_error', 'Plattform meldet einen Fehler (HTTP ' + s + ').'); }
        succeeded(key);
        if (own) { /* vom Anbieter selbst ausgewertet */ }
        else if (s === 401 || s === 403) throw err(502, 'provider_refused', 'Plattform verweigert den Zugriff (HTTP ' + s + ').', { upstream: s });
        else if (s === 404) throw err(404, 'not_found', 'Nicht gefunden.');
        else if (s === 410) throw err(410, 'gone', 'Nicht mehr vorhanden.');
        else if (s < 200 || s >= 300) throw err(502, 'upstream_error', 'Plattform antwortet mit HTTP ' + s + '.');
        const raw = Buffer.isBuffer(res.body) ? res.body.toString('utf8') : String(res.body == null ? '' : res.body);
        if (opt.as === 'text') return { status: s, data: raw, headers: h };
        let data; try { data = raw === '' ? null : JSON.parse(raw); } catch (e) { throw err(502, 'upstream_error', 'Plattform liefert kein JSON.'); }
        return { status: s, data, headers: h };
    }
    function state() {
        const t = now(), out = {};
        for (const [k, b] of breakers) if (b.until > t || b.fails) out[k] = { open: b.until > t, fails: b.fails, retry_after: Math.max(0, Math.ceil((b.until - t) / 1000)) };
        return out;
    }
    return { request, state };
}
module.exports = { createUpstream, httpsTransport, loopbackTransport, ipBlocked, checkUrl, resolvePublic, LOOPBACK_BUCKETS };
