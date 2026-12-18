// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web – Brücke Browser (WebSocket über nginx/WSS) ↔ mumble-server (eine Mumble-Verbindung je Browser-Sitzung).
 * Prototyp (Etappe 3, docs/ghostcommunity-plan.md Abschnitt 2): ein Kanal, Push-to-Talk, Opus wird nicht umkodiert.
 *
 * Anmeldung (kein Passwort im Browser):
 *  1. Browser schickt als ERSTE Nachricht {t:"auth", token:"gnw1…"} (nie in der Adresse – die stünde im Protokoll von nginx).
 *  2. Brücke prüft das Token selbst: Signatur (VOICEWEB_TOKEN_SECRET), Ablauf, aud = eigene Adresse, jti noch nie gesehen.
 *  3. Brücke löst es bei der Webseite ein (signiert, eigener Schlüssel): die Webseite markiert es in der Datenbank als benutzt,
 *     prüft Konto (aktiv, nicht gebannt, Recht community.use), Not-Aus und Wartung erneut und stellt dafür ein normales
 *     Mumble-Einmal-Token (gnv1, 120 s) aus. Damit gelten dieselben Gruppen/ACL/Panik wie in der App – kein zweites Rechtesystem.
 *  4. Brücke meldet sich mit diesem gnv1 bei murmur an (eigenes Client-Zertifikat der Brücke, Release „GhostVoice Web“)
 *     und betritt den im Token gebundenen Kanal; die ACL des Servers entscheidet.
 * Browser → Brücke: Text {t:"ptt",on} {t:"mute",on} {t:"ping"} {t:"bye"}; Binär = ein Opus-Paket (20 ms), nur bei gedrückter Taste.
 * Brücke → Browser: Text {t:"ready"|"user"|"gone"|"info"|"error"|"closed"|"pong"}; Binär = 0x01 · u32 Sitzung · u8 Ende · Opus.
 * Regelmäßig (checkMs, 10 s) fragt die Brücke die Webseite, ob Konten getrennt werden müssen (Bann, Not-Aus, Wartung, Voice aus).
 * Ist die Webseite failLimit-mal hintereinander nicht erreichbar (oder antwortet falsch), trennt die Brücke alle Sitzungen (fail closed).
 * Kanal-Bindung: Sprache geht nur hin und her, solange die eigene Sitzung im gebundenen Kanal ist. Verschiebt der Server die Sitzung
 * in einen anderen Kanal (z. B. Moderation) oder lässt er sie nicht hinein, endet die Sitzung; Personen anderer Kanäle sieht der Browser nicht.
 */
const { EventEmitter } = require('events');
const WS = require('./ws');
const Token = require('./token');

const OPUS_MAX = 1275;   // größtes Opus-Paket (RFC 6716, 3.2.1)
const cut = (s, n) => { s = String(s === undefined || s === null ? '' : s); return s.length > n ? s.slice(0, n) : s; };
const clean = s => cut(s, 200).replace(/[\u0000-\u001f\u007f]/g, ' ');

class Bridge extends EventEmitter {
    /**
     * @param {object} cfg  publicHost, origins[], tokenSecret, max, maxPerIp, authTimeoutMs, checkMs, idleMs
     * @param {object} deps site ({redeem, check}), newMumble (() => MumbleSession), log (level, msg), now (→ Sekunden)
     */
    constructor(cfg, deps) {
        super();
        this.cfg = { max: 100, maxPerIp: 4, authTimeoutMs: 10000, checkMs: 10000, failLimit: 3, joinTimeoutMs: 5000, idleMs: 90000, frameRate: 60, ...cfg };
        this.d = deps; this.log = deps.log || (() => {});
        this.seen = new Token.SeenSet();
        this.conns = new Set(); this.byUid = new Map(); this.perIp = new Map();
        this.timer = null; this.checkFails = 0;
    }
    start() {
        this.timer = setInterval(() => this.check().catch(() => {}), this.cfg.checkMs);
        if (this.timer.unref) this.timer.unref();
    }
    stop() { if (this.timer) clearInterval(this.timer); this.timer = null; for (const c of [...this.conns]) this.end(c, 1001, 'Dienst wird beendet.'); }
    stats() { return { sessions: [...this.conns].filter(c => c.uid).length, connections: this.conns.size }; }

    clientIp(req) {
        const ra = String((req.socket && req.socket.remoteAddress) || '');
        const xr = String((req.headers && req.headers['x-real-ip']) || '');
        if (/^(127\.0\.0\.1|::1|::ffff:127\.0\.0\.1)$/.test(ra) && /^[0-9a-fA-F:.]{2,45}$/.test(xr)) return xr;   // nur vom eigenen nginx übernehmen
        return ra;
    }
    /** HTTP-Upgrade auf /ws: Herkunft, Grenzen, Handshake */
    handleUpgrade(req, socket, head) {
        const origin = String((req.headers && req.headers.origin) || '');
        if (!this.cfg.origins.includes(origin)) { this.log('info', 'Verbindung abgelehnt: fremde Herkunft'); return WS.refuse(socket, 403, 'Forbidden'); }
        const accept = WS.acceptKey(req);
        if (!accept) return WS.refuse(socket, 400, 'Bad Request');
        const ip = this.clientIp(req);
        if (this.conns.size >= this.cfg.max) return WS.refuse(socket, 503, 'Service Unavailable');
        if ((this.perIp.get(ip) || 0) >= this.cfg.maxPerIp) return WS.refuse(socket, 429, 'Too Many Requests');
        if (head && head.length) socket.unshift(head);
        const ws = WS.upgrade(req, socket, accept, { maxBytes: 4096 });
        const c = { ws, ip, uid: 0, m: null, ptt: false, muted: false, ch: 0, mch: 0, bucket: this.cfg.frameRate, last: Date.now(), bad: 0, closed: false };
        this.conns.add(c); this.perIp.set(ip, (this.perIp.get(ip) || 0) + 1);
        c.authTimer = setTimeout(() => { if (!c.uid) this.end(c, 4408, 'Keine Anmeldung.'); }, this.cfg.authTimeoutMs);
        if (c.authTimer.unref) c.authTimer.unref();
        c.idle = setInterval(() => {
            if (Date.now() - c.last > this.cfg.idleMs) return this.end(c, 4408, 'Zeitüberschreitung.');
            c.bucket = this.cfg.frameRate;   // Paket-Budget je Sekunde (Sprache 50/s + Luft)
        }, 1000);
        if (c.idle.unref) c.idle.unref();
        ws.on('text', s => this.onText(c, s));
        ws.on('binary', b => this.onBinary(c, b));
        ws.on('close', () => this.cleanup(c));
        return c;
    }
    onText(c, s) {
        c.last = Date.now();
        let j = null;
        try { j = JSON.parse(s); } catch (e) { j = null; }
        if (!j || typeof j !== 'object' || typeof j.t !== 'string') return this.strike(c);
        if (!c.uid) {
            if (j.t !== 'auth' || c.authing) return this.end(c, 4400, 'Zuerst anmelden.');
            c.authing = true;
            return this.auth(c, j.token).catch(e => { this.log('warn', 'Anmeldung fehlgeschlagen: ' + clean(e && e.message)); this.end(c, 4500, 'Anmeldung gerade nicht möglich.'); });
        }
        switch (j.t) {
            case 'ping': c.ws.sendJson({ t: 'pong' }); return;
            case 'ptt': {
                const on = j.on === true;
                if (c.ptt && !on && c.m) c.m.sendOpus(Buffer.alloc(0), true);   // Ende der Sprech-Phase
                c.ptt = on; return;
            }
            case 'mute': c.muted = j.on === true; if (c.muted) c.ptt = false; if (c.m) c.m.setSelfMute(c.muted); return;
            case 'bye': return this.end(c, 1000, 'Getrennt.');
            default: return this.strike(c);
        }
    }
    onBinary(c, b) {
        c.last = Date.now();
        if (!c.uid || !c.m) return this.strike(c);
        if (!c.ptt || c.muted) return;                       // ohne gedrückte Taste wird nichts gesendet
        if (!this.inChannel(c)) return;                      // nur im gebundenen Kanal sprechen
        if (b.length < 1 || b.length > OPUS_MAX) return this.strike(c);
        if (c.bucket <= 0) return;                          // mehr als frameRate Pakete je Sekunde: verwerfen
        c.bucket--;
        c.m.sendOpus(b, false);
    }
    strike(c) { if (++c.bad > 20) this.end(c, 4400, 'Ungültige Nachrichten.'); }

    async auth(c, tok) {
        const v = Token.verify(tok, this.cfg.tokenSecret, this.cfg.publicHost, this.d.now ? this.d.now() : undefined);
        if (!v.ok) {
            this.log('info', 'Token abgelehnt (' + v.why + ')');
            return this.end(c, 4401, v.why === 'expired' ? 'Zugang abgelaufen – bitte neu verbinden.' : 'Zugang ungültig.');
        }
        const p = v.p;
        if (!this.seen.add(p.jti, p.exp, this.d.now ? this.d.now() : undefined)) {
            this.log('warn', 'Token schon benutzt (Konto ' + p.uid + ')');
            return this.end(c, 4401, 'Zugang schon benutzt.');
        }
        const r = await this.d.site.redeem(tok);
        tok = null;
        if (c.closed) return;
        if (!r || r.ok !== true || r.uid !== p.uid || r.mumble_channel !== p.mch || typeof r.password !== 'string' || typeof r.username !== 'string') {
            this.log('info', 'Einlösen abgelehnt (Konto ' + p.uid + ')');
            return this.end(c, 4403, clean((r && r.error) || 'Zugang abgelehnt.'));
        }
        const old = this.byUid.get(p.uid);
        if (old && old !== c) this.end(old, 4409, 'An anderer Stelle verbunden.');
        c.uid = p.uid; c.ch = p.ch; c.mch = p.mch; this.byUid.set(p.uid, c);
        clearTimeout(c.authTimer);
        const m = this.d.newMumble();
        c.m = m;
        c.shown = new Set();
        m.on('voice', v => {
            if (c.closed || !c.ws.open || !this.inChannel(c)) return;
            const su = m.users.get(v.session);
            if (!su || su.channel !== c.mch) return;          // nur Sprache aus dem gebundenen Kanal (kein Flüstern aus anderen Kanälen)
            const h = Buffer.alloc(6); h[0] = 1; h.writeUInt32BE(v.session >>> 0, 1); h[5] = v.end ? 1 : 0;
            c.ws.sendBinary(Buffer.concat([h, v.opus]));
        });
        m.on('user', u => {
            if (c.closed || !c.ws.open) return;
            if (u.session === m.session && c.ready) {
                if (u.channel === c.mch) { c.joined = true; clearTimeout(c.joinTimer); }
                else if (c.joined) { this.log('info', 'Sitzung verließ den Kanal (Konto ' + c.uid + ')'); return this.end(c, 4403, 'Der Sprachraum ist nur in diesem einen Kanal möglich – bitte neu verbinden.'); }
            }
            if (u.channel === c.mch || u.session === m.session) { c.shown.add(u.session); c.ws.sendJson({ t: 'user', u: this.pub(u, m), here: u.channel === c.mch }); }
            else if (c.shown.delete(u.session)) c.ws.sendJson({ t: 'gone', session: u.session });   // Personen anderer Kanäle bleiben unsichtbar
        });
        m.on('gone', s => { if (!c.closed && c.ws.open && c.shown.delete(s)) c.ws.sendJson({ t: 'gone', session: s }); });
        m.on('denied', d => { if (!c.closed && c.ws.open) c.ws.sendJson({ t: 'info', msg: d.reason || 'Keine Berechtigung.' }); });
        m.on('closed', e => { if (!c.closed) this.end(c, c.ready ? 4000 : 4502, clean(e.error || 'Sprachserver getrennt.')); });
        let ready;
        try { ready = await m.connect(r.username, r.password); }
        catch (e) { r.password = ''; if (!c.closed) this.end(c, 4502, clean(e.message)); return; }
        r.password = '';
        if (c.closed) { m.close(); return; }
        c.ready = true;
        if (this.inChannel(c, true)) c.joined = true; else m.join(p.mch);
        c.joinTimer = setTimeout(() => { if (!c.joined && !c.closed) this.end(c, 4403, 'Der Kanal lässt sich gerade nicht betreten.'); }, this.cfg.joinTimeoutMs);
        if (c.joinTimer.unref) c.joinTimer.unref();
        this.log('info', 'Sitzung verbunden (Konto ' + p.uid + ')');
        const roster = m.roster(p.mch); for (const u of roster) c.shown.add(u.session);
        c.ws.sendJson({ t: 'ready', session: ready.session, channel: { id: p.ch, name: clean(r.channel_name || '') }, users: roster.map(u => this.pub(u, m)), panic_default: r.panic_default === 'disconnect' ? 'disconnect' : 'mute' });
    }
    /** eigene Sitzung steht im gebundenen Kanal? (raw: ohne joined-Flag) */
    inChannel(c, raw = false) {
        if (!c.m || c.m.session === null || (!raw && !c.joined)) return false;
        const me = c.m.users.get(c.m.session);
        return !!me && me.channel === c.mch;
    }
    pub(u, m) { return { session: u.session, name: clean(u.name), me: u.session === m.session, mute: !!(u.mute || u.suppress), self_mute: !!u.self_mute, deaf: !!(u.deaf || u.self_deaf), recording: !!u.recording }; }

    /** Webseite fragen, wer getrennt werden muss (Bann, Not-Aus, Wartung, Voice aus) */
    async check() {
        const uids = [...this.byUid.keys()];
        if (!uids.length) return;
        let r = null;
        try { r = await this.d.site.check(uids); } catch (e) { r = null; }
        if (!r || r.ok !== true || !Array.isArray(r.kick)) {   // fail closed: Webseite mehrfach nicht erreichbar → alle trennen
            this.checkFails++;
            this.log('warn', 'Prüfung bei der Webseite nicht möglich (' + this.checkFails + '/' + this.cfg.failLimit + ')');
            if (this.checkFails >= this.cfg.failLimit) {
                for (const c of [...this.conns]) if (c.uid) this.end(c, 4503, 'Die Webseite ist gerade nicht erreichbar – der Sprachraum wurde getrennt.');
                this.checkFails = 0;
            }
            return;
        }
        this.checkFails = 0;
        for (const k of r.kick) {
            const uid = Number(k && typeof k === 'object' ? k.uid : k);
            const c = this.byUid.get(uid);
            if (c) { this.log('info', 'Sitzung getrennt (Konto ' + uid + ')'); this.end(c, 4403, clean((k && k.reason) || r.reason || 'Zugang beendet.')); }
        }
    }
    end(c, code, msg) {
        if (c.closed) return;
        c.closed = true;
        try { if (c.ws.open) { c.ws.sendJson({ t: code >= 4000 && code !== 4000 ? 'error' : 'closed', msg }); c.ws.close(code, ''); } } catch (e) { /* egal */ }
        this.cleanup(c);
    }
    cleanup(c) {
        c.closed = true;
        if (!this.conns.delete(c)) return;
        clearTimeout(c.authTimer); clearTimeout(c.joinTimer); clearInterval(c.idle);
        const n = (this.perIp.get(c.ip) || 1) - 1; if (n > 0) this.perIp.set(c.ip, n); else this.perIp.delete(c.ip);
        if (c.uid && this.byUid.get(c.uid) === c) this.byUid.delete(c.uid);
        if (c.m) { try { c.m.close(); } catch (e) { /* egal */ } c.m = null; }
        if (c.ws.open) c.ws.close(1000, '');
    }
}

module.exports = { Bridge, OPUS_MAX };
