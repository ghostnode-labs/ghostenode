# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""Anwesenheit melden und Befehle der Webseite ausführen (voice/sync op=live, Gegenstück: inc/modules/gcvoicelive.php).

Alle 3 s ein Aufruf. Die vollständige Liste geht nur bei Änderung mit, spätestens alle 30 s. Ist die Webseite weg, läuft der
Dienst weiter; Liste und Bestätigungen werden beim nächsten Erfolg nachgereicht. Ins Protokoll kommen nur Nummern und Kürzel,
nie Namen, Texte oder Schlüssel.
"""
import html
import logging
import re

from . import core
from .website import SyncError

log = logging.getLogger('gnauth')

INTERVAL = 3            # Sekunden zwischen zwei Aufrufen
FULL_AFTER = 27         # spätestens dann wieder die ganze Liste (höchstens 30 s Abstand)
SLOW = 15               # antwortet die Webseite nicht, wächst der Abstand bis hierhin: jeder Versuch hält die Sitzungsprüfung bis zu 3 s auf
QUIET = 60              # Fehler höchstens so oft melden; so lange auch Pause, wenn die Webseite „live“ nicht kennt
MAX_USERS = 5000        # Grenzen der Webseite (VO_LIVE_MAX_USERS / VO_LIVE_MAX_DONE)
MAX_DONE = 500
ACTIONS = ('kick', 'mute', 'unmute', 'move', 'text')
KICK_TEXT = 'Von der Moderation getrennt.'
_CONTROL = re.compile(r'[\x00-\x1f\x7f<>]+')


def client_kind(release):
    """'web' (Browser-Brücke), 'app' (VRC Nexus) oder 'mumble' (anderes Programm)."""
    if not core.is_nexus(release):
        return 'mumble'
    return 'web' if release.strip().lower().startswith('ghostvoice web') else 'app'


def _int(v, low):
    return isinstance(v, int) and not isinstance(v, bool) and v >= low


class Live:
    def __init__(self, core_, site, clock):
        self.core, self.site, self.clock = core_, site, clock
        self.done = []              # noch nicht angenommene Bestätigungen
        self._ran = {}              # Befehls-ID → Zeit (nie zweimal ausführen)
        self._last = None
        self._pause = INTERVAL
        self._retry = INTERVAL
        self._logged = None
        self.reset()

    def reset(self):
        """Nächster Aufruf schickt wieder die ganze Liste."""
        self._sent = None
        self._sent_at = 0

    def users(self, server):
        off = self.core.uid_offset
        out = [{'session': u.session, 'uid': u.userid - off, 'ch': max(0, u.channel), 'client': client_kind(u.release),
                'mute': bool(u.mute), 'deaf': bool(u.deaf)} for u in server.get_users() if u.userid > off]
        return sorted(out, key=lambda u: u['session'])[:MAX_USERS]

    def _warn(self, now, text, arg):
        if self._logged is None or not 0 <= now - self._logged < QUIET:
            self._logged = now
            log.warning(text, arg)

    def tick(self, server, require, fatal):
        """Aus der Hauptschleife. Nur Fehler, die fatal(e) als „mumble-server weg“ erkennt, gehen nach oben."""
        now = self.clock()
        if self._last is not None and 0 <= now - self._last < self._pause:
            return
        self._last, self._pause = now, INTERVAL
        try:
            self._exchange(now, server, require, fatal)
            self._retry = INTERVAL
        except SyncError as e:
            self.reset()
            self._pause, self._retry = self._retry, min(SLOW, self._retry * 2)
            if e.status in (400, 404):      # ältere Webseite ohne „live“
                self._pause = QUIET
            self._warn(now, 'Anwesenheit nicht gemeldet: %s', e)
        except Exception as e:
            if fatal(e):
                raise
            self.reset()
            self._warn(now, 'Anwesenheit/Befehle fehlgeschlagen (%s)', type(e).__name__)

    def _exchange(self, now, server, require, fatal):
        users = self.users(server)
        payload = {}
        if users != self._sent or not 0 <= now - self._sent_at < FULL_AFTER:
            payload['users'] = users
        done = self.done[:MAX_DONE]
        if done:
            payload['done'] = done
        res = self.site.live(payload)
        if res.get('ok') is not True:       # nicht angenommen (nicht neuer als der gespeicherte Stand) → später erneut
            self.reset()
            return
        if 'users' in payload:
            self._sent, self._sent_at = users, now
        del self.done[:len(done)]
        cmds = res.get('cmds')
        self._ran = {i: t for i, t in self._ran.items() if 0 <= now - t < 600}
        for c in cmds if isinstance(cmds, list) else []:
            if not isinstance(c, dict) or not _int(c.get('id'), 1) or c['id'] in self._ran:
                continue
            self._ran[c['id']] = now
            err = self._run(server, require, fatal, c)
            self.done.append({'id': c['id'], 'ok': not err, 'err': err} if err else {'id': c['id'], 'ok': True})
            log.info('Befehl %d: %s', c['id'], err or 'ausgeführt')
        del self.done[:-MAX_DONE]

    def _run(self, server, require, fatal, c):
        """→ '' oder Fehlerkürzel. require = None: Pflicht-Gruppen noch unbekannt (vor dem ersten Abgleich) → niemanden verschieben. Sitzung UND Konto müssen passen; session 0 = alle Sitzungen des Kontos."""
        action, uid, session = c.get('action'), c.get('uid'), c.get('session')
        if action not in ACTIONS or not _int(uid, 1) or not _int(session, 0):
            return 'unknown'
        mid = self.core.uid_offset + uid
        try:
            targets = [u for u in server.get_users() if u.userid == mid and session in (0, u.session)]
            if not targets:
                return 'gone'
            text = c.get('text') if isinstance(c.get('text'), str) else ''
            text = _CONTROL.sub(' ', text).strip()[:200]
            if action == 'text' and not text:
                return 'empty'
            ch = c.get('ch')
            if action == 'move' and (require is None or not _int(ch, 0) or ch not in server.get_channels()):
                return 'channel'
            err = ''
            for u in targets:
                if action == 'kick':
                    server.kick(u.session, text or KICK_TEXT)
                elif action == 'mute':
                    server.set_state(u.session, mute=True)
                elif action == 'unmute':
                    server.set_state(u.session, mute=False, deaf=False)
                elif action == 'text':
                    server.send(u.session, html.escape(text))       # Mumble zeigt Nachrichten als HTML
                elif client_kind(u.release) == 'web':               # die Browser-Brücke ist an einen Kanal gebunden
                    err = 'web'
                elif any(g not in (self.core.session_groups(u.userid) or []) for g in require.get(ch) or []):
                    err = 'denied'
                else:
                    server.set_state(u.session, channel=ch)
            return err
        except Exception as e:
            if fatal(e):
                raise
            return 'error'
