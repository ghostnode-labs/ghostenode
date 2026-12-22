# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""Anmeldung, Fremd-Client-Regel, Sitzungsprüfung und ACL-Bau – ohne Ice (Ice-Typen baut iceglue.py daraus).

Rückgaben an murmur (authenticate): >= 0 = angenommen (user_id), -1 = abgelehnt (WrongUserPW, auch wenn die Webseite
nicht erreichbar ist), -2 = „weiß nicht“
(murmur prüft selbst – nur für den Namen SuperUser: Notfall-Anmeldung, auch wenn die Webseite nicht erreichbar ist).
"""
import logging
import threading
import time
from collections import namedtuple

from . import token as tk

log = logging.getLogger('gnauth')

SUPERUSER = 'SuperUser'
UID_OFFSET_DEFAULT = 1000000
EVENT_GROUP = 'gn_ev_'       # Event-Räume: endet das Event, trifft das nur, wer in diesem Raum sitzt
# Code für ein gewöhnliches Mumble-Programm (Webseite: inc/modules/voiceext.php). Die Gruppe steht nur im Token, nie im Abgleich. An ihr – nicht an
# der fälschbaren Programm-Kennung – wird die Sitzung als „fremdes Programm“ erkannt
EXT_GROUP = 'gn_ext'
ADULT_GROUP = 'gn_v18'       # in fremden Programmen nie: dort gibt es keinen Notschalter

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

# Bewusst ohne P_LISTEN: „Kanal mithören“ (ab 1.4) prüft murmur nur beim Anmelden des Mithörers, danach nie wieder – es übersteht den Verlust der
# Rechte, die Wiederverwendung eines Raums und sogar das Neuverbinden (Test 1.5.517). Mithören gibt es deshalb für niemanden (siehe reconcile.sessions).
P_SEE = P_TRAVERSE | P_ENTER
P_TALK = P_SPEAK | P_WHISPER | P_TEXTMESSAGE
P_MOD = P_MUTEDEAFEN | P_MOVE | P_KICK
P_REQUIRE_DENY = P_SEE | P_LISTEN | P_TALK | P_MOVE        # wer die Pflicht-Gruppe (gn_v18) nicht hat: weder rein noch reden noch hineinziehen

# Eine ACL-Zeile (wie MumbleServer.ACL ohne „inherited“; userid immer -1 = Gruppen-Eintrag)
Acl = namedtuple('Acl', 'apply_here apply_subs group allow deny')
# Ein Benutzer am Server (Auszug aus MumbleServer.User)
UserInfo = namedtuple('UserInfo', 'session userid name channel release os mute deaf', defaults=(False, False))

UNLISTED_MAX = 3    # so viele Abgleiche hintereinander darf eine verbundene Person in der Liste der Webseite fehlen
PENDING = 60        # Sekunden, die ein Name nach der Anmeldung reserviert bleibt, bis die Sitzung gemeldet ist


def is_nexus(release):
    """Eigene Programme: VRC Nexus meldet sich mit release „VRC Nexus …“ (apps/vrc-nexus/backend/mumble.js), die Browser-Brücke
    GhostVoice Web mit „GhostVoice Web“ (server/voiceweb/lib/mumble.js). Fälschbar → nur Schutz vor Versehen."""
    r = release.strip().lower() if isinstance(release, str) else ''
    return r.startswith('vrc nexus') or r.startswith('ghostvoice web')


def foreign_allowed(groups, policy, ext_off=False):
    """Fremde Mumble-Programme (auch jede Sitzung mit gn_ext). policy 'none': niemand. Nie mit gn_v18, auch nicht Admins.
    Admins (gn_admin) wie bisher; sonst nur mit Code (gn_ext) bei 'members'. ext_off (Not-Aus, Wartung, Regel) sperrt alle Code-Sitzungen."""
    groups = groups or ()
    ext = EXT_GROUP in groups
    if policy == 'none' or ADULT_GROUP in groups or (ext and ext_off):
        return False
    return 'gn_admin' in groups or (ext and policy == 'members')


def root_acl():
    """Wurzelkanal, fail-closed: @all darf nichts (auch nicht registrieren); Konten dürfen nur durchgehen."""
    return [
        Acl(True, True, 'all', 0, P_ALL),
        Acl(True, False, 'gn_user', P_TRAVERSE, 0),
        Acl(True, False, 'gn_mod', P_TRAVERSE | P_MOD, 0),
        Acl(True, False, 'gn_admin', P_SEE | P_TALK | P_MOD | P_MAKECHANNEL, 0),
    ]


def channel_acl(spec):
    """ACL eines Kanals aus der fertigen Webseiten-Vorgabe {enter, speak, moderate, require} (vo_sync_export).

    Reihenfolge zählt (spätere Zeilen gewinnen): zuerst @all alles verweigern, dann erlauben, zuletzt die Pflicht-Gruppen
    (z. B. gn_v18) als Verweigerung für alle, die sie NICHT haben (Gruppe mit „!“ = umgekehrt) – gilt auch für Admins.
    18+-Räume (gn_v18): „Verschieben“ hat dort niemand. murmur prüft beim Hineinziehen sonst nur dieses Recht der ziehenden Person, nicht
    „Betreten“ der gezogenen – so käme jemand ohne Freigabe hinein, bis die Sitzungsprüfung ihn trennt (Test 1.5.517). Ohne das Recht zählt
    „Betreten“. Hinauswerfen geht weiter; aus dem Raum heraus verschiebt die Sprach-Moderation der Zentrale (Ice).
    """
    spec = spec if isinstance(spec, dict) else {}
    out = [Acl(True, True, 'all', 0, P_ALL)]
    for key, bits in (('enter', P_SEE), ('speak', P_TALK), ('moderate', P_MOD)):
        for g in _groups(spec.get(key)):
            out.append(Acl(True, False, g, bits, 0))
    need = _groups(spec.get('require'))
    if ADULT_GROUP in need:
        out.append(Acl(True, True, 'all', 0, P_MOVE))
    for g in need:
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
        self.ext_off = False
        self.users = {}                        # GhostNode-ID → {'active': bool, 'groups': [...], 'ext': bool} aus dem letzten Abgleich
        self.synced = False
        self.sessions = {}                     # Mumble-user_id → Gruppen beim Anmelden (aus dem Token)
        self.names = {}                        # vergebener Anzeigename (casefold, wie murmur ohne Groß/Klein) → Mumble-user_id
        self.live = {}                         # Mumble-user_id → laufende Sitzungen
        self.issued = {}                       # Mumble-user_id → Ausstellungszeit des Tokens (nur seit dem Start des Dienstes)
        self.sync_time = 0                     # Stand der Abgleich-Daten (Uhr der Webseite, wie iat)
        self.sessions_dirty = False            # sessions geändert, seit sie gespeichert wurden (service.py)
        self._unlisted = {}                    # Mumble-user_id → Abgleiche in Folge ohne Eintrag der Webseite
        self._pending = {}                     # Mumble-user_id → bis wann eine neue Sitzung erwartet wird
        self._seen = {}                        # jti → Ablaufzeit (Einmal-Nutzung, auch wenn die Webseite zweimal „ok“ sagen würde)
        self._lock = threading.Lock()

    # ------------------------------------------------------------------ Abgleich-Daten übernehmen
    def apply_sync(self, data):
        srv = data.get('server') if isinstance(data, dict) else None
        if not isinstance(srv, dict):
            raise ValueError('Abgleich ohne server-Teil')
        users = {}
        for u in data.get('users') or []:
            if isinstance(u, dict) and isinstance(u.get('uid'), int):
                on = u.get('active') is True
                # stale: die Webseite kann die Rechte gerade nicht lesen → groups None = nicht vergleichen, der Stand der Anmeldung gilt weiter
                users[u['uid']] = {'active': on, 'groups': None if on and u.get('stale') is True else tk.clean_groups(u.get('groups')) if on else [],
                                   'ext': u.get('ext') is not False}
        off = srv.get('uid_offset')
        with self._lock:
            self.enabled = srv.get('enabled') is True
            policy = srv.get('foreign_clients')
            self.foreign_policy = policy if policy in ('none', 'members') else 'admin'
            self.ext_off = srv.get('ext_off') is True
            if isinstance(off, int) and not isinstance(off, bool) and off >= 1000:
                self.uid_offset = off
            self.users = users
            t = data.get('time')
            self.sync_time = t if isinstance(t, int) and not isinstance(t, bool) else 0
            self.synced = True

    # ------------------------------------------------------------------ murmur: authenticate(name, pw, …)
    def authenticate(self, name, pw):
        """→ (user_id, neuer Name, Gruppen). Nie das Passwort/Token protokollieren."""
        if name == SUPERUSER:
            log.info('Anmeldung SuperUser → murmur prüft das SuperUser-Passwort selbst (Notfallzugang)')
            return -2, '', []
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
            # Code für ein fremdes Programm gerade nicht erlaubt: vor dem Einlösen ablehnen (auch vor dem ersten Abgleich – fail closed)
            claimed = tk.clean_groups(p.get('groups'))
            if EXT_GROUP in claimed and not foreign_allowed([g for g in claimed if g != ADULT_GROUP], self.foreign_policy, self.ext_off):
                log.info('Anmeldung abgelehnt (Konto %d): andere Mumble-Programme nicht freigegeben', uid)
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
        if EXT_GROUP in groups:                # die Webseite stellt beides nie zusammen aus – hier noch einmal, denn das entscheidet über 18+
            groups = [g for g in groups if g != ADULT_GROUP]
        mid = offset + uid
        with self._lock:
            disp = self._free_name(tk.clean_name(p.get('name')) or 'gn-%d' % uid, mid, uid)
            self.names[disp.casefold()] = mid
            self._pending[mid] = now + PENDING
            self.sessions[mid] = groups
            self.issued[mid] = int(p['iat'])
            self.sessions_dirty = True
        log.info('Anmeldung ok: Konto %d (%d Gruppen)', uid, len(groups))
        return mid, disp, groups

    def _prune(self, now):
        for j in [j for j, e in self._seen.items() if e < now]:
            del self._seen[j]

    def _free_name(self, name, mid, uid):
        """Name, den kein anderes Konto belegt – murmur würde sonst dessen Verbindung beenden. „SuperUser“ ist nie frei."""
        cand, n = name, 1
        while cand.casefold() == SUPERUSER.casefold() or self.names.get(cand.casefold(), mid) != mid:
            cand = name[:30] + ' #%d' % uid + ('' if n == 1 else '.%d' % n)
            n += 1
        return cand

    def _release(self, mid):
        """Namen eines Kontos freigeben – erst, wenn keine Sitzung läuft und keine neue erwartet wird (Sperre hält der Aufrufer)."""
        if self.live.get(mid) or self._pending.get(mid, 0) > self.clock():
            return
        self.live.pop(mid, None)
        self._pending.pop(mid, None)
        self.issued.pop(mid, None)
        if self.sessions.pop(mid, None) is not None:
            self.sessions_dirty = True
        for k in [k for k, v in self.names.items() if v == mid]:
            del self.names[k]

    def _join(self, user):
        if user.userid < self.uid_offset:
            return
        running = self.live.setdefault(user.userid, set())
        if user.session not in running:
            running.add(user.session)
            self._pending.pop(user.userid, None)
        if user.name:                          # auch nach einem Neustart des Dienstes sind laufende Namen belegt
            self.names.setdefault(user.name.casefold(), user.userid)

    # ------------------------------------------------------------------ Prüfung je Sitzung (Abgleich + Ereignisse)
    def joined(self, user):
        """murmur meldet eine Sitzung (verbunden oder geändert)."""
        with self._lock:
            self._join(user)

    def forget(self, userid, session):
        """Eine Sitzung ist beendet. Läuft noch eine andere desselben Kontos (neu verbunden), bleibt der Name belegt."""
        with self._lock:
            self.live.get(userid, set()).discard(session)
            self._release(userid)

    def observe(self, users):
        """Vollständige Liste vom Server: gleicht aus, was durch verlorene Ereignisse oder abgebrochene Anmeldungen fehlt."""
        with self._lock:
            present = {(u.userid, u.session) for u in users}
            for mid in list(self.live):
                self.live[mid] = {s for s in self.live[mid] if (mid, s) in present}
            for u in users:
                self._join(u)
            for mid in set(self.names.values()) | set(self.live) | set(self.sessions):
                self._release(mid)

    def restore(self, sessions):
        """Nach einem Neustart des Dienstes: womit sich die noch Verbundenen angemeldet haben. murmur behält ihre Gruppen – ohne diesen Stand
        fiele ein Recht, das währenddessen oder danach entzogen wurde, nie auf."""
        with self._lock:
            for k, v in sessions.items() if isinstance(sessions, dict) else ():
                if isinstance(k, str) and k.isascii() and k.isdigit() and isinstance(v, list):
                    self.sessions.setdefault(int(k), tk.clean_groups(v))

    def dump_sessions(self):
        """Stand für restore() (nur Nummern und Gruppen) und Merker zurücksetzen."""
        with self._lock:
            self.sessions_dirty = False
            return {str(k): v for k, v in self.sessions.items()}

    def unverifiable(self, users):
        """Je vollem Abgleich einmal: Mumble-user_ids, deren Rechte sich nicht (mehr) prüfen lassen → neu verbinden. Entweder ist unbekannt, womit sie
        sich angemeldet haben (Zustand verloren), oder die Webseite nennt sie nicht mehr (über 24 h verbunden, während „live“ gestört ist)."""
        with self._lock:
            out, missing = set(), {}
            for mid in {u.userid for u in users if u.userid >= self.uid_offset}:
                if mid - self.uid_offset not in self.users:
                    missing[mid] = self._unlisted.get(mid, 0) + 1
                if mid not in self.sessions or missing.get(mid, 0) >= UNLISTED_MAX:
                    out.add(mid)
            self._unlisted = missing
            return out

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
            offset, enabled, policy, synced, ext_off = self.uid_offset, self.enabled, self.foreign_policy, self.synced, self.ext_off
            gid = user.userid - offset
            sync_u = self.users.get(gid) if user.userid >= offset else None
            auth_g = self.sessions.get(user.userid)
            newer = self.issued.get(user.userid, -1) >= self.sync_time > 0
        if user.userid < offset:
            return 'Nur mit GhostID (VRC Nexus).'
        if synced and not enabled:
            return 'Die Sprachräume sind gerade ausgeschaltet.'
        if sync_u is not None and not sync_u['active']:
            return 'Zugang entzogen.'
        groups = auth_g if auth_g is not None else (sync_u and sync_u['groups'] or [])
        ext = EXT_GROUP in groups
        # Ohne ersten Abgleich (Neustart, Webseite weg) ist die Regel unbekannt: laufende Code-Sitzungen bleiben, neue scheitern oben
        if (ext and synced) or (not ext and not is_nexus(user.release)):
            if ext and ext_off:
                return 'Andere Mumble-Programme sind gerade gesperrt – bitte VRC Nexus oder den Browser nutzen.'
            if ext and sync_u is not None and not sync_u['ext'] and not newer:
                return 'Dein Zugang für andere Mumble-Programme wurde entzogen.'
            # nur was die Sitzung beim Anmelden bekam, zählt für die 18+-Regel (ohne Token-Stand trennt ohnehin unverifiable())
            if not foreign_allowed(groups if auth_g is not None else [g for g in groups if g != ADULT_GROUP], policy, ext_off):
                return 'Bitte mit VRC Nexus verbinden (dieses Mumble-Programm ist für dich gerade nicht freigegeben).'
        # Token jünger als der letzte Abgleich (gerade beigetreten oder zugesagt und neu verbunden): erst der nächste kann etwas darüber sagen
        if auth_g is not None and sync_u is not None and sync_u['groups'] is not None and not newer:
            lost = [g for g in auth_g if g not in sync_u['groups'] and g != EXT_GROUP]
            if any(not g.startswith(EVENT_GROUP) for g in lost):
                return 'Deine Rechte haben sich geändert – bitte neu verbinden.'
            groups = [g for g in groups if g not in lost]
        need = (channel_require or {}).get(user.channel) or []
        missing = [g for g in need if g not in groups]
        if missing:
            return 'Das Event ist vorbei.' if all(g.startswith(EVENT_GROUP) for g in missing) else 'Kein Zugang zu diesem Kanal.'
        return None
