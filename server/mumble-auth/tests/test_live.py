# SPDX-License-Identifier: GPL-2.0-or-later
"""Anwesenheit und Befehle (live.py), belegte Namen (core.py) – nur Attrappen."""
import logging
import os
import tempfile
import threading
import time
import unittest

from gnauth import core, live, reconcile
from gnauth import token as tk
from gnauth.service import Service
from tests.fakes import AUTH, HOST, NOW, FakeServer, FakeSite, sample, user

OFF = 1000000


def nofatal(e):
    return False


class Base(unittest.TestCase):
    def setUp(self):
        self.t = NOW
        self.site = FakeSite()
        self.srv = FakeServer()
        self.c = core.Core(AUTH, HOST, self.site.consume, clock=lambda: self.t)
        self.live = live.Live(self.c, self.site, lambda: self.t)

    def tick(self, secs=3, require=None):
        self.t += secs
        self.live.tick(self.srv, require or {}, nofatal)

    def cmd(self, cid, action, uid=42, session=7, **kw):
        self.site.cmds.append(dict({'id': cid, 'action': action, 'uid': uid, 'session': session, 'text': ''}, **kw))

    def login(self, uid, name, jti):
        p = {'v': 1, 'uid': uid, 'name': name, 'groups': [], 'iat': int(self.t), 'exp': int(self.t) + 120, 'jti': jti * 22, 'aud': HOST}
        return self.c.authenticate('x', tk.make(p, AUTH))


class PresenceTest(Base):
    def test_full_list_only_on_change_and_every_30s(self):
        self.srv.users = [user(7, OFF + 42, 3), user(8, 0), user(9, -1), user(10, OFF + 5, 0, 'GhostVoice Web 1'), user(11, OFF + 6, 0, '1.5.0')]
        self.tick()
        self.assertEqual(self.site.lives[0]['users'], [
            {'session': 7, 'uid': 42, 'ch': 3, 'client': 'app', 'mute': False, 'deaf': False},
            {'session': 10, 'uid': 5, 'ch': 0, 'client': 'web', 'mute': False, 'deaf': False},
            {'session': 11, 'uid': 6, 'ch': 0, 'client': 'mumble', 'mute': False, 'deaf': False}])
        self.assertNotIn('n7', str(self.site.lives))          # keine Namen
        self.tick()
        self.assertEqual(self.site.lives[1], {})              # unverändert
        for _ in range(9):
            self.tick()
        self.assertEqual([i for i, p in enumerate(self.site.lives) if 'users' in p], [0, 9])
        self.srv.users = []
        self.tick()
        self.assertEqual(self.site.lives[-1]['users'], [])    # niemand da

    def test_interval(self):
        self.tick()
        self.tick(1)
        self.assertEqual(len(self.site.lives), 1)

    def test_website_down_and_back(self):
        self.srv.users = [user(7, OFF + 42)]
        self.tick()
        self.cmd(1, 'mute')
        self.tick()
        self.site.down = True
        with self.assertLogs('gnauth', logging.WARNING) as logs:
            for _ in range(10):
                self.tick()
        self.assertEqual(len(logs.output), 1)                 # nur einmal je Minute
        self.site.down = False
        self.tick(live.SLOW)
        self.assertIn('users', self.site.lives[-1])
        self.assertEqual(self.site.lives[-1]['done'], [{'id': 1, 'ok': True}])
        self.tick()
        self.assertNotIn('done', self.site.lives[-1])

    def test_hanging_website_slows_down(self):
        calls = []

        def hang(payload):
            calls.append(self.t - NOW)
            raise live.SyncError('Zeitüberschreitung')
        self.site.live = hang
        with self.assertLogs('gnauth', logging.WARNING):
            for _ in range(20):
                self.tick()
        self.assertEqual(calls, [3, 6, 12, 24, 39, 54])       # Abstand höchstens 15 s

    def test_not_accepted_is_resent(self):
        self.site.live_ok = False
        self.tick()
        self.tick()
        self.assertIn('users', self.site.lives[1])

    def test_old_website_backs_off(self):
        calls = []

        def old(payload):
            calls.append(1)
            raise live.SyncError('HTTP 400', 400)
        self.site.live = old
        with self.assertLogs('gnauth', logging.WARNING):
            for _ in range(10):
                self.tick()
        self.assertEqual(len(calls), 1)

    def test_broken_answer_and_ice_loss(self):
        self.site.live = lambda p: {'ok': True, 'cmds': ['x', {'id': 'a'}, {'id': 2, 'action': 'format', 'uid': 1, 'session': 0}]}
        self.tick()
        self.assertEqual(self.live.done, [{'id': 2, 'ok': False, 'err': 'unknown'}])
        self.srv.get_users = lambda: (_ for _ in ()).throw(RuntimeError('weg'))
        self.t += 3
        with self.assertRaises(RuntimeError):
            self.live.tick(self.srv, {}, lambda e: True)


class CommandTest(Base):
    def setUp(self):
        super().setUp()
        self.srv.add_channel('Lobby', 0)
        self.srv.users = [user(7, OFF + 42), user(8, OFF + 43), user(12, OFF + 44, 0, 'GhostVoice Web 1')]

    def done(self):
        self.tick()
        return {d['id']: d.get('err', '') for d in self.site.lives[-1].get('done', [])}

    def test_all_actions(self):
        self.cmd(1, 'mute')
        self.cmd(2, 'unmute')
        self.cmd(3, 'move', ch=1)
        self.cmd(4, 'text', text='<b>Hallo & tschüs</b>')
        self.cmd(5, 'kick', text='Grund')
        self.tick()
        self.assertEqual(self.done(), {1: '', 2: '', 3: '', 4: '', 5: ''})
        self.assertIn(('set', 7, {'mute': True}), self.srv.calls)
        self.assertIn(('set', 7, {'mute': False, 'deaf': False}), self.srv.calls)
        self.assertIn(('set', 7, {'channel': 1}), self.srv.calls)
        self.assertIn(('send', 7, 'b Hallo &amp; tschüs /b'), self.srv.calls)
        self.assertEqual(self.srv.kicked, [(7, 'Grund')])

    def test_session_and_account_must_match(self):
        self.cmd(1, 'kick', uid=42, session=8)        # Sitzung gehört einem anderen Konto
        self.cmd(2, 'kick', uid=99, session=0)
        self.tick()
        self.assertEqual(self.done(), {1: 'gone', 2: 'gone'})
        self.assertEqual(self.srv.kicked, [])

    def test_session_zero_means_all(self):
        self.srv.users.append(user(13, OFF + 42))
        self.cmd(1, 'kick', session=0)
        self.tick()
        self.assertEqual([s for s, _ in self.srv.kicked], [7, 13])

    def test_never_twice(self):
        self.cmd(1, 'mute')
        self.tick()
        self.cmd(1, 'mute')
        self.tick()
        self.assertEqual(len([c for c in self.srv.calls if c[0] == 'set']), 1)

    def test_move_rules(self):
        self.cmd(1, 'move', uid=44, session=12, ch=1)
        self.cmd(2, 'move', ch=99)
        self.cmd(3, 'move', ch=1)
        self.cmd(4, 'text', text='  ')
        self.tick(require={1: ['gn_v18']})
        self.assertEqual(self.done(), {1: 'web', 2: 'channel', 3: 'denied', 4: 'empty'})
        self.assertEqual([c for c in self.srv.calls if c[0] == 'set'], [])

    def test_no_move_before_first_sync(self):
        self.cmd(1, 'move', ch=1)
        self.t += 3
        self.live.tick(self.srv, None, nofatal)
        self.assertEqual(self.done(), {1: 'channel'})

    def test_ice_refuses_one(self):
        def boom(session, **kw):
            raise ValueError('nein')
        self.srv.set_state = boom
        self.cmd(1, 'mute')
        self.cmd(2, 'kick')
        self.tick()
        self.assertEqual(self.done(), {1: 'error', 2: ''})

    def test_no_text_or_name_in_log(self):
        self.cmd(1, 'kick', text='Geheimgrund')
        with self.assertLogs('gnauth', logging.INFO) as logs:
            self.tick()
        self.assertNotRegex('\n'.join(logs.output), 'Geheimgrund|n7')


class NameTest(Base):
    def test_case_and_umlauts(self):
        first = self.login(1, 'Mia Öl', 'A')[1]
        second = self.login(2, 'mia öl', 'B')[1]
        self.assertNotEqual(first.casefold(), second.casefold())
        self.assertEqual(second, 'mia öl #2')

    def test_superuser_and_chosen_suffix(self):
        self.assertNotEqual(self.login(1, 'superuser', 'A')[1].casefold(), 'superuser')
        self.login(3, 'Mia #2', 'B')
        self.login(4, 'Mia', 'C')
        self.assertEqual(self.login(2, 'MIA', 'D')[1], 'MIA #2.2')

    def test_old_session_does_not_release_new_name(self):
        """Neu verbinden: murmur beendet die alte Sitzung, bevor oder nachdem die neue gemeldet ist."""
        for joined_first in (False, True):
            self.setUp()
            self.login(1, 'Mia', 'A')
            self.c.joined(core.UserInfo(5, OFF + 1, 'Mia', 0, '', ''))
            self.login(1, 'Mia', 'B')
            new = core.UserInfo(6, OFF + 1, 'Mia', 0, '', '')
            if joined_first:
                self.c.joined(new)
            self.c.forget(OFF + 1, 5)
            if not joined_first:
                self.assertEqual(self.login(2, 'mia', 'C')[1], 'mia #2')
                self.c.joined(new)
            self.assertEqual(self.login(3, 'MIA', 'D')[1], 'MIA #3')

    def test_released_after_last_session(self):
        self.login(1, 'Mia', 'A')
        self.c.joined(core.UserInfo(5, OFF + 1, 'Mia', 0, '', ''))
        self.c.forget(OFF + 1, 5)
        self.assertEqual(self.login(2, 'mia', 'B')[1], 'mia')

    def test_observe_after_restart_and_lost_events(self):
        rec = reconcile.Reconciler(self.srv, self.c)
        self.srv.users = [core.UserInfo(5, OFF + 1, 'Mia', 0, 'VRC Nexus 9', '')]
        rec.run(sample())
        self.assertEqual(self.login(2, 'mia', 'A')[1], 'mia #2')
        self.srv.users = []                                    # Trennung ohne Ereignis
        self.t += core.PENDING + 1
        rec.run(sample())
        self.assertEqual(self.login(3, 'MIA', 'B')[1], 'MIA')

    def test_failed_login_frees_name_later(self):
        self.login(1, 'Mia', 'A')
        self.c.observe([])
        self.assertEqual(self.login(2, 'mia', 'B')[1], 'mia #2')
        self.t += core.PENDING + 1
        self.c.observe([])
        self.assertEqual(self.login(3, 'Mia', 'C')[1], 'Mia')


class RestartTest(unittest.TestCase):
    """Neustart des Dienstes bei laufenden Sitzungen: murmur behält Verbindungen und Gruppen."""

    def service(self, site, srv, state_dir):
        class Link:
            module = 'x'
            uptime = staticmethod(lambda: 1)
            connect = staticmethod(lambda core_, on_event: None)
            close = staticmethod(lambda: None)
        svc = Service({'auth_secret': AUTH, 'host': HOST, 'state_dir': state_dir, 'interval': 60}, Link(), site, clock=lambda: NOW, server_factory=lambda link: srv)
        svc._events = lambda timeout=0.0: svc.stop.set()
        return svc

    def test_rights_lost_while_restarting(self):
        for keep_state in (True, False):
            with tempfile.TemporaryDirectory() as d:
                site, srv = FakeSite(sample()), FakeServer()
                svc = self.service(site, srv, d)
                p = {'v': 1, 'uid': 42, 'name': 'Mia', 'groups': sample()['users'][0]['groups'], 'iat': NOW, 'exp': NOW + 120, 'jti': 'A' * 22, 'aud': HOST}
                self.assertEqual(svc.core.authenticate('x', tk.make(p, AUTH))[0], OFF + 42)
                srv.users = [user(7, OFF + 42)]
                svc.run()
                self.assertEqual(srv.kicked, [])
                if not keep_state:
                    os.unlink(os.path.join(d, 'state.json'))
                svc = self.service(site, srv, d)
                svc.run()
                if not keep_state:                                 # womit angemeldet? unbekannt → neu verbinden
                    self.assertEqual(srv.kicked, [(7, 'Bitte neu verbinden.')])
                    continue
                self.assertEqual(srv.kicked, [])                   # normaler Neustart stört niemanden
                with open(os.path.join(d, 'state.json'), encoding='utf-8') as f:
                    self.assertNotIn('Mia', f.read())
                site.data['users'][0]['groups'] = ['gn_user']      # Club verlassen, während der Dienst stand
                svc = self.service(site, srv, d)
                svc.run()
                self.assertEqual(srv.kicked, [(7, 'Deine Rechte haben sich geändert – bitte neu verbinden.')])
                srv.users = []
                svc.rec.run(sample())
                svc._save()
                svc.core._pending.clear()
                self.assertEqual(svc.state.load_sessions(), {})    # beendete Sitzungen bleiben nicht liegen

    def test_unlisted_person_must_reconnect(self):
        """Über 24 h verbunden und „live“ gestört: die Webseite nennt die Person nicht mehr, ein Bann fiele nie auf."""
        site, srv = FakeSite(sample()), FakeServer()
        c = core.Core(AUTH, HOST, site.consume, clock=lambda: NOW)
        c.restore({str(OFF + 42): ['gn_user'], str(OFF + 77): ['gn_user'], 'x': 1})
        rec = reconcile.Reconciler(srv, c)
        srv.users = [user(7, OFF + 42), user(8, OFF + 77), user(9, 0, release='Mumble')]
        rec.run(sample())
        rec.sessions([user(8, OFF + 77)])                          # Ereignisse zählen nicht
        rec.run(sample())
        self.assertEqual(srv.kicked, [])
        rec.run(sample())
        self.assertEqual(srv.kicked, [(8, 'Bitte neu verbinden.')])


class ServiceLiveTest(unittest.TestCase):
    def test_presence_before_first_sync_and_survives_down_website(self):
        site, srv, order = FakeSite(sample()), FakeServer(), []
        srv.users = [user(7, OFF + 42)]
        fetch, report = site.fetch, site.live
        site.fetch = lambda: (order.append('sync'), fetch())[1]
        site.live = lambda p: (order.append('live'), report(p))[1]

        class Link:
            module = 'x'

            def connect(self, core_, on_event):
                pass

            def uptime(self):
                return 1

            def close(self):
                pass

        cfg = {'auth_secret': AUTH, 'host': HOST, 'state_dir': '', 'interval': 60}
        svc = Service(cfg, Link(), site, clock=lambda: NOW, server_factory=lambda link: srv)
        svc._events = lambda timeout=0.0: svc.stop.set()
        svc.run()
        self.assertEqual(order[:2], ['live', 'sync'])
        site.down = True
        svc.stop.clear()
        svc.connected = False
        with self.assertLogs('gnauth', logging.WARNING):
            svc.run()
        self.assertTrue(svc.connected)          # Webseite weg ≠ Neuverbindung

    def test_slow_website_does_not_stop_checks(self):
        """voice/sync antwortet lange nicht: fremde Programme mit 18+-Token fliegen trotzdem sofort, alle anderen bleiben, es läuft nur eine Abfrage."""
        site, srv, gate, calls = FakeSite(sample()), FakeServer(), threading.Event(), []
        fetch = site.fetch
        site.fetch = lambda: (calls.append(1), gate.wait(20), fetch())[2]

        class Link:
            module = 'x'
            uptime = staticmethod(lambda: 1)
            connect = staticmethod(lambda core_, on_event: None)
            close = staticmethod(lambda: None)

        svc = Service({'auth_secret': AUTH, 'host': HOST, 'state_dir': '', 'interval': 60}, Link(), site, clock=lambda: NOW, server_factory=lambda link: srv)
        ids = {}
        for uid, groups in ((42, sample()['users'][0]['groups'] + ['gn_v18', 'gn_admin']), (43, ['gn_user'])):
            p = {'v': 1, 'uid': uid, 'name': 'P%d' % uid, 'groups': groups, 'iat': NOW, 'exp': NOW + 120, 'jti': str(uid) * 11, 'aud': HOST}
            ids[uid] = svc.core.authenticate('x', tk.make(p, AUTH))[0]
        t = threading.Thread(target=svc.run, daemon=True)
        t.start()

        def until(f):
            end = time.time() + 10
            while not f() and time.time() < end:
                time.sleep(.02)
            return f()
        try:
            self.assertTrue(until(lambda: calls))
            srv.users = [user(7, ids[42], release='Mumble 1.5'), user(8, ids[43])]
            for u in srv.users:
                svc.on_event('user', u)
            self.assertTrue(until(lambda: srv.kicked))
            time.sleep(1.2)
            self.assertEqual([k[0] for k in srv.kicked], [7])
            self.assertEqual((len(calls), svc.core.synced), (1, False))
            gate.set()
            self.assertTrue(until(lambda: svc.last_sync))
            self.assertTrue(svc.core.synced)
        finally:
            gate.set()
            svc.stop.set()
            t.join(5)
        self.assertFalse(t.is_alive())


if __name__ == '__main__':
    unittest.main()
