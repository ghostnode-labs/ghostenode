// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
/*
 * GhostVoice Web – eine Mumble-Verbindung je Browser-Sitzung (TLS zum vorhandenen mumble-server, Sprache über UDPTunnel = TCP).
 * Ablauf nach der offiziellen Beschreibung (https://mumble-protocol.readthedocs.io/en/latest/establishing_connection.html):
 * TLS → Version → Authenticate (Benutzername + Einmal-Token gnv1 als Passwort; der Ice-Authenticator prüft es) → Kanal-/Personen-Zustand
 * → ServerSync (eigene Sitzung) → bereit. Kein Wiederverbinden: das Token gilt nur einmal, der Browser holt sich ein neues.
 * Die Brücke meldet sich als Version 1.4.0 („GhostVoice Web“), damit der Server Sprache im dokumentierten Altformat schickt.
 * Das Token wird nie gespeichert, geloggt oder in Fehlern ausgegeben.
 */
const tls = require('tls');
const { EventEmitter } = require('events');
const P = require('./proto');

const RELEASE = 'GhostVoice Web';
const VERSION_V1 = (1 << 16) | (4 << 8) | 0;   // 1.4.0
const NAME_MAX = 120;
const MAX_USERS = 2000;
const cut = (s, n) => { s = String(s === undefined || s === null ? '' : s); return s.length > n ? s.slice(0, n) : s; };
const normFp = s => String(s || '').replace(/[^0-9a-f]/gi, '').toLowerCase();

class MumbleSession extends EventEmitter {
    /**
     * @param {object} o
     * @param {string} o.host        Verbindungsadresse (z. B. 127.0.0.1)
     * @param {number} o.port
     * @param {string} [o.servername] Name für die Zertifikatsprüfung (z. B. voice.example.org)
     * @param {string} [o.fingerprint] SHA-256 des Server-Zertifikats (angeheftet, für selbstsignierte Server)
     * @param {Buffer} [o.cert] @param {Buffer} [o.key]  Client-Zertifikat der Brücke
     * @param {Buffer} [o.ca]        zusätzliche CA (Tests)
     * @param {Function} [o.connect] Ersatz für tls.connect (Tests)
     * @param {number} [o.timeoutMs=30000] @param {number} [o.pingMs=15000]
     */
    constructor(o) {
        super();
        this.o = { timeoutMs: 30000, pingMs: 15000, ...o };
        this.state = 'idle'; this.session = null; this.users = new Map(); this.channels = new Map();
        this.sock = null; this.reader = new P.FrameReader(); this.seq = 0; this.timer = null; this.lastRx = 0; this.closed = false;
    }
    /** verbinden; löst bei ServerSync auf, schlägt bei Ablehnung/Fehler fehl */
    connect(username, password) {
        if (this.state !== 'idle') return Promise.reject(new Error('Schon verbunden.'));
        this.state = 'connecting';
        return new Promise((resolve, reject) => {
            this._res = resolve; this._rej = reject;
            const pin = normFp(this.o.fingerprint);
            const opt = { host: this.o.host, port: this.o.port, minVersion: 'TLSv1.2', rejectUnauthorized: !pin };
            if (this.o.servername) opt.servername = this.o.servername;
            if (this.o.cert && this.o.key) { opt.cert = this.o.cert; opt.key = this.o.key; }
            if (this.o.ca) opt.ca = this.o.ca;
            const sock = (this.o.connect || tls.connect)(opt);
            this.sock = sock;
            if (sock.setNoDelay) sock.setNoDelay(true);
            sock.on('secureConnect', () => {
                if (pin) {
                    const c = sock.getPeerCertificate && sock.getPeerCertificate();
                    if (!c || normFp(c.fingerprint256) !== pin) return this.fail(new Error('Zertifikat des Sprachservers passt nicht zum Fingerabdruck.'));
                }
                this.state = 'authenticating'; this.lastRx = Date.now();
                this.send('Version', { version_v1: VERSION_V1, release: RELEASE, os: 'Linux', os_version: 'GhostVoice Web' });
                this.send('Authenticate', { username: cut(username, 128), password: String(password || ''), opus: true });
                password = null;
                this.timer = setInterval(() => this.tick(), Math.max(20, Math.min(this.o.pingMs, this.o.timeoutMs / 2)));
                if (this.timer.unref) this.timer.unref();
            });
            sock.on('data', chunk => {
                this.lastRx = Date.now();
                let frames;
                try { frames = this.reader.push(chunk); } catch (e) { return this.fail(new Error('Sprachserver: ' + e.message)); }
                for (const f of frames) {
                    try { this.handle(f); } catch (e) { return this.fail(new Error('Sprachserver: ungültige Nachricht (' + (f.name || f.type) + ').')); }
                    if (this.closed) return;
                }
            });
            sock.on('error', e => { this.lastError = this.netMsg(e); });
            sock.on('close', () => { if (!this.closed) this.fail(new Error(this.lastError || 'Verbindung zum Sprachserver getrennt.')); });
        });
    }
    netMsg(e) {
        const c = String((e && e.code) || '');
        if (c === 'ECONNREFUSED') return 'Sprachserver nicht erreichbar.';
        if (/CERT|SELF_SIGNED|UNABLE_TO_VERIFY/i.test(c)) return 'Zertifikat des Sprachservers nicht vertrauenswürdig.';
        return 'Verbindungsfehler zum Sprachserver.';
    }
    tick() {
        if (!this.sock) return;
        if (Date.now() - this.lastRx > this.o.timeoutMs) return this.fail(new Error('Sprachserver antwortet nicht mehr.'));
        this.send('Ping', { timestamp: Date.now() });
    }
    send(name, obj) {
        if (!this.sock || this.sock.destroyed) return false;
        this.sock.write(P.frame(name, Buffer.isBuffer(obj) ? obj : P.encode(name, obj || {})));
        return true;
    }
    handle(f) {
        if (f.name === 'UDPTunnel') {
            const v = P.voiceIn(Buffer.from(f.body));
            if (v && v.session !== this.session) this.emit('voice', v);
            return;
        }
        if (!f.name || !P.SCHEMA[f.name]) return;   // CryptSetup u. a.: ohne UDP nicht nötig
        const m = P.decode(f.name, f.body);
        switch (f.name) {
            case 'Reject': return this.fail(new Error(P.REJECT_DE[m.type] || 'Anmeldung am Sprachserver abgelehnt.'), 'reject');
            case 'ServerSync':
                this.session = m.session === undefined ? null : m.session;
                this.state = 'ready';
                if (this._res) { const r = this._res; this._res = this._rej = null; r({ session: this.session, welcome: cut(m.welcome_text, 2000) }); }
                return;
            case 'ChannelState': {
                if (m.channel_id === undefined) return;
                const c = this.channels.get(m.channel_id) || { id: m.channel_id, name: '' };
                if (m.name !== undefined) c.name = cut(m.name, NAME_MAX);
                if (this.channels.size < MAX_USERS || this.channels.has(m.channel_id)) this.channels.set(m.channel_id, c);
                return;
            }
            case 'ChannelRemove': this.channels.delete(m.channel_id); return;
            case 'UserState': {
                if (m.session === undefined) return;
                let u = this.users.get(m.session);
                if (!u) {
                    if (this.users.size >= MAX_USERS) return;
                    u = { session: m.session, name: '', channel: 0, mute: false, deaf: false, suppress: false, self_mute: false, self_deaf: false, recording: false };
                    this.users.set(m.session, u);
                }
                if (m.name !== undefined) u.name = cut(m.name, NAME_MAX);
                if (m.channel_id !== undefined) u.channel = m.channel_id;
                for (const k of ['mute', 'deaf', 'suppress', 'self_mute', 'self_deaf', 'recording']) if (m[k] !== undefined) u[k] = m[k];
                this.emit('user', { ...u });
                return;
            }
            case 'UserRemove': {
                this.users.delete(m.session);
                if (this.session !== null && m.session === this.session) return this.fail(new Error((m.ban ? 'Vom Sprachserver gesperrt' : 'Vom Sprachserver getrennt') + (m.reason ? ': ' + cut(m.reason, 200) : '.')), 'kick');
                this.emit('gone', m.session);
                return;
            }
            case 'PermissionDenied': this.emit('denied', { reason: cut(m.reason, 200), type: m.type }); return;
            default: return;
        }
    }
    /** eigenen Kanal wechseln (die ACL des Servers entscheidet) */
    join(channelId) { return this.state === 'ready' && this.send('UserState', { session: this.session, channel_id: channelId >>> 0 }); }
    setSelfMute(on) { return this.state === 'ready' && this.send('UserState', { session: this.session, self_mute: !!on }); }
    /** ein Opus-Paket (20 ms) senden; Folgenummer zählt in 10-ms-Schritten */
    sendOpus(opus, end) {
        if (this.state !== 'ready') return false;
        const ok = this.send('UDPTunnel', P.voiceOut(this.seq, opus, end));
        this.seq += 2;
        return ok;
    }
    /** Personen in einem Kanal (für den Browser); die eigene Sitzung immer dabei */
    roster(channelId) {
        return [...this.users.values()].filter(u => u.channel === channelId || u.session === this.session).map(u => ({ ...u, me: u.session === this.session }));
    }
    fail(err, kind) {
        if (this.closed) return;
        this.closed = true; this.state = 'closed';
        if (this.timer) { clearInterval(this.timer); this.timer = null; }
        if (this.sock) { try { this.sock.destroy(); } catch (e) { /* egal */ } this.sock = null; }
        if (this._rej) { const r = this._rej; this._rej = this._res = null; r(err); }
        this.emit('closed', { error: err.message, kind: kind || 'error' });
    }
    close() {
        if (this.closed) return;
        this.closed = true; this.state = 'closed';
        if (this.timer) { clearInterval(this.timer); this.timer = null; }
        if (this.sock) { try { this.sock.end(); this.sock.destroy(); } catch (e) { /* egal */ } this.sock = null; }
        if (this._rej) { const r = this._rej; this._rej = this._res = null; r(new Error('Verbindung beendet.')); }
        this.emit('closed', { error: '', kind: 'close' });
    }
}

module.exports = { MumbleSession, RELEASE, VERSION_V1 };
