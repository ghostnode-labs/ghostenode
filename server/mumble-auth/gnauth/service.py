# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""Hauptschleife: Ice verbinden, Authenticator anhängen, alle 3 s Anwesenheit und Befehle (live.py), alle 60 s voice/sync holen und
anwenden, Ereignisse prüfen.

Konfiguration nur aus der Umgebung (systemd EnvironmentFile /etc/ghostnode/mumble-auth.env, root-only):
  GN_VOICE_AUTH_SECRET, GN_VOICE_SYNC_SECRET (verschieden, je ≥ 32 Zeichen), GN_VOICE_HOST, GN_VOICE_SYNC_URL,
  GN_VOICE_SYNC_CONNECT (optional, z. B. 127.0.0.1:443), GN_MUMBLE_ICE (Standard „tcp -h 127.0.0.1 -p 6502“),
  GN_MUMBLE_ICE_SECRET, GN_MUMBLE_SERVER_ID (1), GN_VOICE_SYNC_INTERVAL (60), GN_MUMBLE_SLICE (optional), STATE_DIRECTORY.
"""
import json
import logging
import os
import queue
import re
import signal
import sys
import threading
import time

from . import core, live, reconcile, website

log = logging.getLogger('gnauth')
EX_CONFIG = 78          # systemd: RestartPreventExitStatus=78 (falsche Einrichtung → nicht endlos neu starten)


class ConfigError(Exception):
    pass


def load_config(env):
    def g(k, d=''):
        return (env.get(k) or d).strip()
    cfg = {
        'auth_secret': g('GN_VOICE_AUTH_SECRET'), 'sync_secret': g('GN_VOICE_SYNC_SECRET'), 'host': g('GN_VOICE_HOST').lower(),
        'sync_url': g('GN_VOICE_SYNC_URL'), 'sync_connect': g('GN_VOICE_SYNC_CONNECT'),
        'ice': g('GN_MUMBLE_ICE', 'tcp -h 127.0.0.1 -p 6502'), 'ice_secret': g('GN_MUMBLE_ICE_SECRET'),
        'server_id': g('GN_MUMBLE_SERVER_ID', '1'), 'interval': g('GN_VOICE_SYNC_INTERVAL', '60'),
        'slice': g('GN_MUMBLE_SLICE'), 'state_dir': g('STATE_DIRECTORY', '/var/lib/ghostnode-mumble-auth').split(':')[0],
    }
    errs = []
    if len(cfg['auth_secret']) < 32:
        errs.append('GN_VOICE_AUTH_SECRET fehlt/zu kurz')
    if len(cfg['sync_secret']) < 32:
        errs.append('GN_VOICE_SYNC_SECRET fehlt/zu kurz')
    if cfg['auth_secret'] and cfg['auth_secret'] == cfg['sync_secret']:
        errs.append('GN_VOICE_AUTH_SECRET und GN_VOICE_SYNC_SECRET müssen verschieden sein')
    if not re.match(r'^[a-z0-9.\-]{1,253}$', cfg['host']) or '.' not in cfg['host']:
        errs.append('GN_VOICE_HOST fehlt/ungültig')
    if not re.match(r'^https?://', cfg['sync_url']):
        errs.append('GN_VOICE_SYNC_URL fehlt')
    if not re.match(r'^tcp -h (127\.0\.0\.1|::1|localhost) -p \d{2,5}$', cfg['ice']):
        errs.append('GN_MUMBLE_ICE muss auf 127.0.0.1 zeigen (z. B. „tcp -h 127.0.0.1 -p 6502“)')
    if not cfg['ice_secret']:
        errs.append('GN_MUMBLE_ICE_SECRET fehlt (icesecretwrite)')
    try:
        cfg['server_id'] = int(cfg['server_id'])
        cfg['interval'] = max(15, min(3600, int(cfg['interval'])))
    except ValueError:
        errs.append('GN_MUMBLE_SERVER_ID/GN_VOICE_SYNC_INTERVAL keine Zahl')
    if errs:
        raise ConfigError('; '.join(errs))
    return cfg


class State:
    """Kleine Zustandsdatei (verwaltete Kanal-IDs, Gruppen der laufenden Sitzungen, letzter Abgleich) – keine Geheimnisse, keine Tokens, keine Namen."""

    def __init__(self, d):
        self.path = os.path.join(d, 'state.json') if d else ''
        self.status_path = os.path.join(d, 'status.json') if d else ''

    def _read(self):
        try:
            with open(self.path, encoding='utf-8') as f:
                d = json.load(f)
            return d if isinstance(d, dict) else {}
        except (OSError, ValueError):
            return {}

    def load(self):
        return [int(x) for x in self._read().get('managed') or [] if isinstance(x, int)]

    def load_sessions(self):
        return self._read().get('sessions') or {}

    def _write(self, path, data):
        if not path:
            return
        tmp = path + '.tmp'
        try:
            with open(tmp, 'w', encoding='utf-8') as f:
                json.dump(data, f)
            os.replace(tmp, path)
        except OSError as e:
            log.warning('Zustand nicht gespeichert (%s)', type(e).__name__)

    def save(self, managed, sessions):
        self._write(self.path, {'managed': sorted(managed), 'sessions': sessions})

    def status(self, **kv):
        self._write(self.status_path, dict(kv, time=int(time.time())))


class Service:
    def __init__(self, cfg, link, site, clock=time.time, server_factory=None):
        self.cfg, self.link, self.site, self.clock = cfg, link, site, clock
        self.server_factory = server_factory
        self.core = core.Core(cfg['auth_secret'], cfg['host'], site.consume, clock)
        self.state = State(cfg['state_dir'])
        self.core.restore(self.state.load_sessions())
        self.live = live.Live(self.core, site, clock)
        self.rec = None
        self.events = queue.Queue()
        self.stop = threading.Event()
        self.connected = False
        self.last_sync = 0
        self.last_attach = 0
        self._uptime = None
        self._fetch = None              # laufende Abfrage voice/sync: Queue, in die ihr Ergebnis kommt

    def _fatal(self, e):
        f = getattr(self.link, 'fatal', None)
        return f(e) if f else True

    def on_event(self, kind, user):
        self.events.put((kind, user))

    def _connect(self):
        self.link.connect(self.core, self.on_event)
        if self.server_factory is None:
            from .iceglue import IceServer
            self.server_factory = IceServer
        self.rec = reconcile.Reconciler(self.server_factory(self.link), self.core, self.state.load(), fatal=self._fatal)
        self.connected = True
        self.last_attach = int(self.clock())
        self._uptime = None
        self._fetch = None              # Antwort auf eine Frage von vor der Unterbrechung nicht mehr anwenden
        self.live.reset()

    def _fetch_start(self):
        """voice/sync neben der Hauptschleife holen: Antwortet die Webseite langsam, werden Sitzungen (fremdes Programm, 18+-Raum, Rechte) trotzdem
        weiter sofort geprüft und Befehle ausgeführt. Es läuft immer höchstens eine Abfrage, angewendet wird nur in der Hauptschleife."""
        out = self._fetch = queue.Queue(1)

        def work():
            try:
                out.put((self.site.fetch(), None))
            except Exception as e:
                out.put((None, e))
        threading.Thread(target=work, name='voice-sync', daemon=True).start()

    def _fetched(self, timeout):
        """→ Daten oder None (noch unterwegs); Fehler der Abfrage kommen hier heraus."""
        try:
            data, err = self._fetch.get(timeout=timeout) if timeout > 0 else self._fetch.get_nowait()
        except queue.Empty:
            return None
        self._fetch = None
        if err is not None:
            raise err
        return data

    def _sync(self, data=None):
        if data is None:
            data = self.site.fetch()
        report = self.rec.run(data, self.site)
        self._save()
        self.last_sync = int(self.clock())
        if report:
            log.info('Kanal-IDs an die Webseite gemeldet: %d', len(report))

    def _save(self):
        self.state.save(self.rec.managed, self.core.dump_sessions())

    def _heartbeat(self):
        """murmur neu gestartet? (Uptime kleiner) → Authenticator und Rückrufe neu anhängen."""
        up = self.link.uptime()
        if self._uptime is not None and up < self._uptime:
            log.warning('mumble-server wurde neu gestartet → Authenticator neu angemeldet')
            self.link.attach()
            self.last_attach = int(self.clock())
        self._uptime = up

    def _events(self, timeout=0.0):
        """Ereignisse von murmur (verbunden, Zustand geändert, getrennt) – wartet höchstens timeout Sekunden auf das erste."""
        try:
            first = self.events.get(timeout=timeout) if timeout > 0 else self.events.get_nowait()
        except queue.Empty:
            return
        items = [first]
        while True:
            try:
                items.append(self.events.get_nowait())
            except queue.Empty:
                break
        for kind, u in items:
            if kind == 'user' and self.rec is not None and u is not None:
                self.core.joined(u)
                self.rec.sessions([u])          # fremdes Programm / 18+-Kanal ohne gn_v18 → sofort trennen
            elif kind == 'gone' and u is not None:
                self.core.forget(u.userid, u.session)

    def run(self):
        backoff = 5
        next_sync = next_hb = 0
        while not self.stop.is_set():
            try:
                if not self.connected:
                    self._connect()
                    backoff = 5
                    next_sync = next_hb = 0
                if self.clock() >= next_hb:
                    self._heartbeat()
                    self.state.status(ok=True, module=getattr(self.link, 'module', ''), attached=self.last_attach, synced=self.last_sync)
                    next_hb = self.clock() + 5
                # vor dem Abgleich: nach einem Neustart kennt die Webseite so schon alle Verbundenen
                self.live.tick(self.rec.s, self.rec.require if self.rec.known_groups else None, self._fatal)
                wait = 0.0
                if self._fetch is None and self.clock() >= next_sync:
                    self._fetch_start()
                    wait = 1.0                  # meist ist die Antwort gleich da
                if self._fetch is not None:
                    try:
                        data = self._fetched(wait)
                        if data is not None:
                            self._sync(data)
                    except website.SyncError as e:
                        # Webseite weg: Anmeldungen scheitern ohnehin (consume), vorhandene ACL bleibt (fail closed)
                        log.warning('Abgleich mit der Webseite fehlgeschlagen: %s', e)
                    except Exception as e:
                        if self._fatal(e):
                            raise
                        # z. B. unerwartete Daten oder eine abgelehnte Ice-Aktion: nicht neu verbinden (sonst wäre der Authenticator kurz weg)
                        log.error('Abgleich unvollständig: %s', type(e).__name__ + (': ' + str(e)[:200] if str(e) else ''))
                    if self._fetch is None:     # beantwortet oder gescheitert
                        next_sync = self.clock() + self.cfg['interval']
                        next_hb = 0
                self._events(timeout=1.0)
                if self.core.sessions_dirty:
                    self._save()
            except Exception as e:     # Ice weg o. Ä. → neu verbinden; Logins sind solange ohne Authenticator gesperrt
                log.warning('Verbindung zu mumble-server (Ice) verloren: %s – neuer Versuch in %d s', type(e).__name__ + (': ' + str(e)[:200] if str(e) else ''), backoff)
                self.state.status(ok=False, error=type(e).__name__, attached=self.last_attach, synced=self.last_sync)
                self.connected = False
                self.rec = None
                try:
                    self.link.close()
                except Exception:
                    pass
                self.stop.wait(backoff)
                backoff = min(60, backoff * 2)


def main(argv=None):
    logging.basicConfig(level=logging.INFO, format='%(levelname)s %(message)s', stream=sys.stderr)
    try:
        cfg = load_config(os.environ)
    except ConfigError as e:
        log.error('Einrichtung unvollständig: %s', e)
        return EX_CONFIG
    try:
        import Ice  # noqa: F401
    except ImportError:
        log.error('python3-zeroc-ice fehlt – Authenticator kann nicht laufen (Mumble bleibt gesperrt, nur SuperUser)')
        return EX_CONFIG
    from .iceglue import IceLink
    link = IceLink(cfg['ice'], cfg['ice_secret'], cfg['server_id'], cfg['state_dir'], cfg['slice'])
    site = website.Website(cfg['sync_url'], cfg['sync_secret'], cfg['sync_connect'])
    svc = Service(cfg, link, site)
    for sig in (signal.SIGTERM, signal.SIGINT):
        signal.signal(sig, lambda *_: svc.stop.set())
    log.info('GhostNode-Authenticator startet (Host %s, Ice %s)', cfg['host'], cfg['ice'])
    svc.run()
    link.close()
    return 0
