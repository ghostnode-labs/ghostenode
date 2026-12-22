# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""api.php?r=voice/sync der Webseite (Server zu Server).

Signatur wie vo_sync_sign(): X-GN-Voice-Time = Unix-Zeit, X-GN-Voice-Signature = hex(HMAC-SHA256(GN_VOICE_SYNC_SECRET,
Zeit "\\n" Methode "\\n" "voice/sync" "\\n" Inhalt)). GET → Kanalbaum/ACL/Gruppen/Einstellungen, POST {op:map|consume|live}.
Optional GN_VOICE_SYNC_CONNECT=127.0.0.1:443: Verbindung lokal, Zertifikat und Host trotzdem die der Webseite.
"""
import hashlib
import hmac
import http.client
import ipaddress
import json
import socket
import ssl
import time
import urllib.parse

SYNC_PATH = 'voice/sync'
MAX_BODY = 8 * 1024 * 1024


class SyncError(Exception):
    def __init__(self, msg, status=0):
        super().__init__(msg)
        self.status = status


def sign(secret, ts, method, path, raw):
    msg = ('%s\n%s\n%s\n' % (ts, method.upper(), path)).encode('utf-8') + raw
    return hmac.new(secret.encode('utf-8'), msg, hashlib.sha256).hexdigest()


def _loopback(host):
    try:
        return ipaddress.ip_address(host).is_loopback
    except ValueError:
        return host == 'localhost'


class _PinnedHTTPS(http.client.HTTPSConnection):
    """HTTPS an eine feste Adresse (z. B. 127.0.0.1), aber SNI/Zertifikat/Host = Name der Webseite."""

    def __init__(self, host, addr, port, timeout, context):
        super().__init__(host, port, timeout=timeout, context=context)
        self._addr = addr
        self._ctx = context

    def connect(self):
        sock = socket.create_connection((self._addr, self.port), self.timeout)
        self.sock = self._ctx.wrap_socket(sock, server_hostname=self.host)


def http_transport(method, url, headers, body, timeout, connect=''):
    """Echter Transport (urllib-frei, damit kein Proxy aus der Umgebung greift). → (status, bytes)"""
    u = urllib.parse.urlsplit(url)
    host, port = u.hostname or '', u.port
    path = (u.path or '/') + ('?' + u.query if u.query else '')
    addr = host
    if connect:
        a, _, p = connect.rpartition(':')
        addr, port = (a.strip('[]') or host), int(p)
    if u.scheme == 'https':
        ctx = ssl.create_default_context()
        ctx.minimum_version = ssl.TLSVersion.TLSv1_2
        conn = _PinnedHTTPS(host, addr, port or 443, timeout, ctx)
    elif u.scheme == 'http' and _loopback(addr):
        conn = http.client.HTTPConnection(addr, port or 80, timeout=timeout)
        headers = dict(headers, Host=host)
    else:
        raise SyncError('Abgleich nur über HTTPS (oder http an 127.0.0.1)')
    try:
        conn.request(method, path, body=body, headers=headers)
        r = conn.getresponse()
        data = r.read(MAX_BODY + 1)
        if len(data) > MAX_BODY:
            raise SyncError('Antwort zu groß')
        return r.status, data
    finally:
        conn.close()


class Website:
    def __init__(self, url, secret, connect='', transport=None, clock=time.time, timeout=45.0, consume_timeout=3.0, live_timeout=3.0, map_timeout=5.0):
        if not url:
            raise SyncError('GN_VOICE_SYNC_URL fehlt')
        self.url, self.secret, self.connect = url, secret, connect
        self.transport = transport or http_transport
        self.clock = clock
        # timeout gilt nur für fetch() – das läuft neben der Hauptschleife (service.py); alles andere hält sie bzw. eine Anmeldung auf
        self.timeout, self.consume_timeout, self.live_timeout, self.map_timeout = timeout, consume_timeout, live_timeout, map_timeout

    def _call(self, method, payload=None, timeout=None):
        raw = b'' if payload is None else json.dumps(payload, separators=(',', ':')).encode('utf-8')
        ts = str(int(self.clock()))
        headers = {'X-GN-Voice-Time': ts, 'X-GN-Voice-Signature': sign(self.secret, ts, method, SYNC_PATH, raw),
                   'Accept': 'application/json', 'User-Agent': 'ghostnode-mumble-auth'}
        if payload is not None:
            headers['Content-Type'] = 'application/json'
        try:
            status, body = self.transport(method, self.url, headers, raw if payload is not None else None, timeout or self.timeout, self.connect)
        except SyncError:
            raise
        except (OSError, http.client.HTTPException, ValueError) as e:   # Netz/TLS/Zeitüberschreitung – nie als Ice-Fehler behandeln
            raise SyncError('Webseite nicht erreichbar (%s)' % type(e).__name__)
        try:
            data = json.loads(body.decode('utf-8')) if body else {}
        except (ValueError, UnicodeDecodeError):
            raise SyncError('Antwort ist kein JSON (HTTP %d)' % status, status)
        if status != 200 or not isinstance(data, dict):
            err = data.get('error') if isinstance(data, dict) else ''
            raise SyncError('HTTP %d%s' % (status, (': ' + str(err)[:200]) if err else ''), status)
        return data

    def fetch(self):
        d = self._call('GET')
        if d.get('v') != 1 or not isinstance(d.get('server'), dict) or not isinstance(d.get('channels'), list):
            raise SyncError('Abgleich: unbekanntes Format')
        return d

    def consume(self, jti, uid):
        """Einmal-Nutzung bestätigen lassen → True nur bei {"ok": true}. Jeder Fehler → Ausnahme bzw. False."""
        return self._call('POST', {'op': 'consume', 'jti': jti, 'uid': uid}, self.consume_timeout).get('ok') is True

    def live(self, payload):
        """Anwesenheit melden, Bestätigungen abgeben, offene Befehle holen → {ok, cmds}."""
        return self._call('POST', dict(payload, op='live'), self.live_timeout)

    def report_map(self, mapping):
        return self._call('POST', {'op': 'map', 'map': mapping}, self.map_timeout)
