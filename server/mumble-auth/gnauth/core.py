# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""Anmeldung, Fremd-Client-Regel, Sitzungsprüfung und ACL-Bau – ohne Ice (Ice-Typen baut iceglue.py daraus).

Rückgaben an murmur (authenticate): >= 0 = angenommen (user_id), -1 = abgelehnt (WrongUserPW, auch wenn die Webseite
nicht erreichbar ist), -2 = „weiß nicht“
(murmur prüft selbst – nur für den Namen SuperUser: Notfall-Anmeldung, auch wenn die Webseite nicht erreichbar ist).
"""
import hmac
import logging
import threading
import time
from collections import namedtuple

from . import token as tk

log = logging.getLogger('gnauth')

SUPERUSER = 'SuperUser'
TEL_NAME = 'GhostTelefon'     # Dienstkonto der Telefon-Brücke (server/telefon, ghostnode telefon) – nur mit eigenem Geheimnis, nur im Telefon-Kanal
TEL_GROUP = 'gn_tel'
UID_OFFSET_DEFAULT = 1000000

# Rechte-Bits aus der Slice-Datei von mumble-server (MumbleServer.ice / Murmur.ice, „Permission…“-Konstanten)
P_WRITE = 0x01
P_TRAVERSE = 0x02
P_ENTER = 0x04
P_SPEAK = 0x08
P_MUTEDEAFEN = 0x10
P_MOVE = 0x20
P_MAKECHANNEL = 0x40
P_LINKCHANNEL = 0x80
P_WHISPER = 0x100
P_TEXTMESSAGE = 0x200
P_MAKETEMPCHANNEL = 0x400
P_LISTEN = 0x800
P_KICK = 0x10000
P_BAN = 0x20000
P_REGISTER = 0x40000
P_SELFREGISTER = 0x80000
P_RESETUSERCONTENT = 0x100000
P_ALL = (P_WRITE | P_TRAVERSE | P_ENTER | P_SPEAK | P_MUTEDEAFEN | P_MOVE | P_MAKECHANNEL | P_LINKCHANNEL | P_WHISPER
         | P_TEXTMESSAGE | P_MAKETEMPCHANNEL | P_LISTEN | P_KICK | P_BAN | P_REGISTER | P_SELFREGISTER | P_RESETUSERCONTENT)

P_SEE = P_TRAVERSE | P_ENTER | P_LISTEN
P_TALK = P_SPEAK | P_WHISPER | P_TEXTMESSAGE
P_MOD = P_MUTEDEAFEN | P_MOVE | P_KICK
P_REQUIRE_DENY = P_SEE | P_TALK | P_MOVE        # wer die Pflicht-Gruppe (gn_v18) nicht hat: weder rein noch reden noch hineinziehen

# Eine ACL-Zeile (wie MumbleServer.ACL ohne „inherited“; userid immer -1 = Gruppen-Eintrag)
Acl = namedtuple('Acl', 'apply_here apply_subs group allow deny')
# Ein Benutzer am Server (Auszug aus MumbleServer.User)
UserInfo = namedtuple('UserInfo', 'session userid name channel release os')


def is_nexus(release):
    """Eigene Programme: VRC Nexus meldet sich mit release „VRC Nexus …“ (apps/vrc-nexus/backend/mumble.js), die Browser-Brücke
    GhostVoice Web mit „GhostVoice Web“ (server/voiceweb/lib/mumble.js). Fälschbar → nur Schutz vor Versehen."""
    r = release.strip().lower() if isinstance(release, str) else ''
    return r.startswith('vrc nexus') or r.startswith('ghostvoice web')


def foreign_allowed(groups, policy):
    """Fremde Mumble-Programme: nur Besitzer/Admin (gn_admin) – und nur, wenn die Webseite das nicht ganz verbietet ('none')."""
    return policy != 'none' and 'gn_admin' in (groups or ())


def root_acl(tel=False):
    """Wurzelkanal, fail-closed: @all darf nichts (auch nicht registrieren); Konten dürfen nur durchgehen. tel: Telefon-Konto darf durchgehen."""
    out = [
        Acl(True, True, 'all', 0, P_ALL),
        Acl(True, False, 'gn_user', P_TRAVERSE, 0),
        Acl(True, False, 'gn_mod', P_TRAVERSE | P_MOD, 0),
        Acl(True, False, 'gn_admin', P_SEE | P_TALK | P_MOD | P_MAKECHANNEL, 0),
    ]
    if tel:
        out.append(Acl(True, False, TEL_GROUP, P_TRAVERSE, 0))
    return out


def tel_channel_acl():
    """Telefon-Kanal (nicht von der Webseite verwaltet): nur das Telefon-Konto (hören/sprechen/Text) und gn_admin/gn_mod (Team)."""
    return [
        Acl(True, True, 'all', 0, P_ALL),
        Acl(True, False, TEL_GROUP, P_SEE | P_SPEAK | P_TEXTMESSAGE, 0),
        Acl(True, False, 'gn_mod', P_SEE | P_TALK | P_MOD, 0),
        Acl(True, False, 'gn_admin', P_SEE | P_TALK | P_MOD, 0),
    ]


def channel_acl(spec):
    """ACL eines Kanals aus der fertigen Webseiten-Vorgabe {enter, speak, moderate, require} (vo_sync_export).

    Reihenfolge zählt (spätere Zeilen gewinnen): zuerst @all alles verweigern, dann erlauben, zuletzt die Pflicht-Gruppen
    (z. B. gn_v18) als Verweigerung für alle, die sie NICHT haben (Gruppe mit „!“ = umgekehrt) – gilt auch für Admins.
    """
    spec = spec if isinstance(spec, dict) else {}
    out = [Acl(True, True, 'all', 0, P_ALL)]
    for key, bits in (('enter', P_SEE), ('speak', P_TALK), ('moderate', P_MOD)):
        for g in _groups(spec.get(key)):
            out.append(Acl(True, False, g, bits, 0))
    for g in _groups(spec.get('require')):
        out.append(Acl(True, True, '!' + g, 0, P_REQUIRE_DENY))
    return out


def lockdown_acl():
    """Kanal, den die Webseite nicht mehr kennt (gelöscht): bleibt am Server, aber nur noch für gn_admin."""
    return [Acl(True, True, 'all', 0, P_ALL), Acl(True, False, 'gn_admin', P_SEE | P_MOD, 0)]


def _groups(v):
    out = []
    for g in v if isinstance(v, list) else []:
        if isinstance(g, str) and tk.GROUP_RX.match(g) and g not in out:
            out.append(g)
    return out


def acl_groups(acls):
    """Gruppen-Namen, die in einer ACL vorkommen (ohne @all und ohne „!“)."""
    out = []
    for a in acls:
        g = a.group.lstrip('!~')
        if g != 'all' and g not in out:
            out.append(g)
    return out


class Core:
    """Zustand des Authenticators. Ice ruft authenticate() aus mehreren Threads → alles hinter einer Sperre."""

    def __init__(self, auth_secret, aud, consume, clock=time.time):
        self.auth_secret = auth_secret
        self.aud = (aud or '').strip().lower()
        self.consume = consume                 # consume(jti, uid) → True nur bei Erfolg; Fehler/Netz = False (fail closed)
        self.clock = clock
        self.uid_offset = UID_OFFSET_DEFAULT
        self.enabled = True
        self.foreign_policy = 'admin'
        self.users = {}                        # GhostNode-ID → {'active': bool, 'groups': [...]} aus dem letzten Abgleich
        self.synced = False
        self.sessions = {}                     # Mumble-user_id → Gruppen beim Anmelden (aus dem Token)
        self.names = {}                        # vergebener Anzeigename → Mumble-user_id
        self.tel_secret = ''                   # Telefon-Brücke: Geheimnis (leer = Funktion aus)
        self._seen = {}                        # jti → Ablaufzeit (Einmal-Nutzung, auch wenn die Webseite zweimal „ok“ sagen würde)
        self._lock = threading.Lock()

    def enable_telefon(self, secret):
        """Dienstkonto der Telefon-Brücke zulassen (Geheimnis ≥ 32 Zeichen, verschieden von den anderen Schlüsseln)."""
        with self._lock:
            self.tel_secret = secret if isinstance(secret, str) and len(secret) >= 32 and secret not in (self.auth_secret,) else ''
            if self.tel_secret:
                self.names[TEL_NAME] = self.tel_id()      # Name reserviert: GhostIDs bekommen sonst ein Suffix

    def tel_id(self):
        return self.uid_offset - 1                        # unterhalb aller GhostID-Konten (offset + uid)

    # ------------------------------------------------------------------ Abgleich-Daten übernehmen
    def apply_sync(self, data):
        srv = data.get('server') if isinstance(data, dict) else None
        if not isinstance(srv, dict):
            raise ValueError('Abgleich ohne server-Teil')
        users = {}
        for u in data.get('users') or []:
            if isinstance(u, dict) and isinstance(u.get('uid'), int):
                users[u['uid']] = {'active': u.get('active') is True, 'groups': tk.clean_groups(u.get('groups')) if u.get('active') is True else []}
        off = srv.get('uid_offset')
        with self._lock:
            self.enabled = srv.get('enabled') is True
            self.foreign_policy = 'none' if srv.get('foreign_clients') == 'none' else 'admin'
            if isinstance(off, int) and not isinstance(off, bool) and off >= 1000:
                self.uid_offset = off
            self.users = users
            self.synced = True

    # ------------------------------------------------------------------ murmur: authenticate(name, pw, …)
    def authenticate(self, name, pw):
        """→ (user_id, neuer Name, Gruppen). Nie das Passwort/Token protokollieren."""
        if name == SUPERUSER:
            log.info('Anmeldung SuperUser → murmur prüft das SuperUser-Passwort selbst (Notfallzugang)')
            return -2, '', []
        if name == TEL_NAME:
            with self._lock:
                good = bool(self.tel_secret) and isinstance(pw, str) and hmac.compare_digest(pw.encode('utf-8'), self.tel_secret.encode('utf-8'))
                off = self.synced and not self.enabled
                tid = self.tel_id()
            if not good or off:
                log.info('Anmeldung Telefon-Konto abgelehnt (%s)', 'Sprachräume ausgeschaltet' if good else 'Geheimnis falsch oder Funktion aus')
                return -1, '', []
            log.info('Anmeldung ok: Telefon-Brücke')
            return tid, TEL_NAME, [TEL_GROUP]
        now = int(self.clock())
        p, why = tk.verify(pw, self.auth_secret, self.aud, now)
        if p is None:
            log.info('Anmeldung abgelehnt: %s', 'kein GhostNode-Token (keine Gäste)' if why == 'format' else 'Token ungültig (' + why + ')')
            return -1, '', []
        uid, jti = p['uid'], p['jti']
        with self._lock:
            if not self.enabled:
                log.info('Anmeldung abgelehnt (Konto %d): Sprachräume ausgeschaltet', uid)
                return -1, '', []
            u = self.users.get(uid)
            if u is not None and not u['active']:
                log.info('Anmeldung abgelehnt (Konto %d): gesperrt', uid)
                return -1, '', []
            self._prune(now)
            if jti in self._seen:
                log.warning('Anmeldung abgelehnt (Konto %d): Token schon benutzt', uid)
                return -1, '', []
            self._seen[jti] = int(p['exp']) + 60
            offset = self.uid_offset
        try:
            ok = self.consume(jti, uid) is True
        except Exception as e:          # Webseite nicht erreichbar o. Ä. → ablehnen (fail closed). Bewusst -1 statt -3: bei -3 fällt
            # murmur 1.5 auf seine eigene Prüfung (Serverpasswort) zurück – im Test so beobachtet; -1 lehnt immer ab
            log.warning('Anmeldung abgelehnt (Konto %d): Webseite nicht erreichbar (%s)', uid, type(e).__name__)
            return -1, '', []
        if not ok:
            log.info('Anmeldung abgelehnt (Konto %d): Token von der Webseite nicht bestätigt', uid)
            return -1, '', []
        groups = tk.clean_groups(p.get('groups'))
        mid = offset + uid
        with self._lock:
            disp = tk.clean_name(p.get('name')) or 'gn-%d' % uid
            other = self.names.get(disp)
            if other is not None and other != mid:
                disp = (disp[:30] + ' #%d' % uid)
            for k in [k for k, v in self.names.items() if v == mid]:
                del self.names[k]
            self.names[disp] = mid
            self.sessions[mid] = groups
        log.info('Anmeldung ok: Konto %d (%d Gruppen)', uid, len(groups))
        return mid, disp, groups

    def _prune(self, now):
        for j in [j for j, e in self._seen.items() if e < now]:
            del self._seen[j]

    # ------------------------------------------------------------------ Prüfung je Sitzung (Abgleich + Ereignisse)
    def forget(self, userid):
        with self._lock:
            for k in [k for k, v in self.names.items() if v == userid]:
                del self.names[k]

    def session_groups(self, userid):
        with self._lock:
            g = self.sessions.get(userid)
            if g is None:
                u = self.users.get(userid - self.uid_offset)
                g = u['groups'] if u and u['active'] else None
            return g

    def check_user(self, user, channel_require=None):
        """→ Grund zum Hinauswerfen oder None. channel_require: Mumble-Kanal-ID → Pflicht-Gruppen (18+)."""
        if user.userid == 0:
            return None                                       # SuperUser (Notfall-Verwaltung)
        with self._lock:
            offset, enabled, policy, synced = self.uid_offset, self.enabled, self.foreign_policy, self.synced
            tel_on, tid = bool(self.tel_secret), self.tel_id()
            gid = user.userid - offset
            sync_u = self.users.get(gid) if user.userid >= offset else None
            auth_g = self.sessions.get(user.userid)
        if tel_on and user.userid == tid:
            if user.name != TEL_NAME:
                return 'Reservierte Kennung.'                 # fremdes Programm mit der Telefon-ID
            return 'Die Sprachräume sind gerade ausgeschaltet.' if synced and not enabled else None   # Telefon-Brücke: kein GhostID-Konto
        if user.userid < offset:
            return 'Nur mit GhostID (VRC Nexus).'
        if synced and not enabled:
            return 'Die Sprachräume sind gerade ausgeschaltet.'
        if sync_u is not None and not sync_u['active']:
            return 'Zugang entzogen.'
        groups = auth_g if auth_g is not None else (sync_u['groups'] if sync_u else [])
        if not is_nexus(user.release) and not foreign_allowed(groups, policy):
            return 'Bitte mit VRC Nexus verbinden (andere Mumble-Programme nur für Admins).'
        if auth_g is not None and sync_u is not None:
            lost = [g for g in auth_g if g not in sync_u['groups']]
            if lost:
                return 'Deine Rechte haben sich geändert – bitte neu verbinden.'
        need = (channel_require or {}).get(user.channel) or []
        if any(g not in groups for g in need):
            return 'Kein Zugang zu diesem Kanal.'
        return None
