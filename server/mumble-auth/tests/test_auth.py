# SPDX-License-Identifier: GPL-2.0-or-later
"""Anmeldung (authenticate), Einmal-Nutzung, keine Gäste, Fremd-Client-Regel, Sitzungsprüfung."""
import logging
import unittest

from gnauth import core
from gnauth import token as tk
from tests.fakes import AUTH, HOST, NOW, FakeSite, sample, user


def tok(**kw):
    p = {'v': 1, 'uid': 42, 'name': 'Lüna', 'groups': ['gn_user', 'gn_v18', 'gn_club_7'], 'iat': NOW, 'exp': NOW + 120, 'jti': 'J' * 22, 'aud': HOST}
    p.update(kw)
    return tk.make(p, AUTH)


class AuthTest(unittest.TestCase):
    def setUp(self):
        self.site = FakeSite()
        self.c = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)

    def test_valid_login(self):
        mid, name, groups = self.c.authenticate('luna-42', tok())
        self.assertEqual(mid, 1000042)
        self.assertEqual(name, 'Lüna')
        self.assertEqual(groups, ['gn_user', 'gn_v18', 'gn_club_7'])
        self.assertEqual(self.site.consumed, [('J' * 22, 42)])

    def test_uid_offset_from_sync(self):
        d = sample()
        d['server']['uid_offset'] = 2000000
        self.c.apply_sync(d)
        self.assertEqual(self.c.authenticate('x', tok())[0], 2000042)

    def test_expired_wrong_aud_bad_mac(self):
        self.assertEqual(self.c.authenticate('x', tok(exp=NOW - 1, iat=NOW - 121))[0], -1)
        self.assertEqual(self.c.authenticate('x', tok(aud='voice.fremd.invalid'))[0], -1)
        self.assertEqual(self.c.authenticate('x', tok()[:-3] + 'abc')[0], -1)
        self.assertEqual(self.site.consumed, [])   # kaputte Tokens erreichen die Webseite gar nicht

    def test_replay_local(self):
        t = tok()
        self.assertGreater(self.c.authenticate('x', t)[0], 0)
        self.assertEqual(self.c.authenticate('x', t)[0], -1)
        self.assertEqual(len(self.site.consumed), 1)

    def test_replay_consume_fails(self):
        """Ein zweiter Authenticator-Lauf (oder Neustart) kennt die jti nicht – die Webseite lehnt ab → abgelehnt."""
        self.site.consume_ok = False
        self.assertEqual(self.c.authenticate('x', tok())[0], -1)

    def test_website_down_fail_closed(self):
        self.site.down = True
        self.assertEqual(self.c.authenticate('x', tok())[0], -1)      # abgelehnt, nie durchlassen
        self.site.down = False
        self.assertEqual(self.c.authenticate('x', tok())[0], -1)      # dieselbe jti später: lokal schon verbraucht

    def test_superuser_emergency(self):
        self.site.down = True
        self.assertEqual(self.c.authenticate('SuperUser', 'egal'), (-2, '', []))

    def test_guests_rejected(self):
        for pw in ('', 'serverpasswort', 'gnv1.x.y'):
            self.assertEqual(self.c.authenticate('Gast', pw)[0], -1)
        self.assertEqual(self.site.consumed, [])

    def test_blocked_or_disabled(self):
        self.c.apply_sync(sample())
        self.assertEqual(self.c.authenticate('x', tok(uid=43))[0], -1)    # in voice/sync active=false
        d = sample()
        d['server']['enabled'] = False
        self.c.apply_sync(d)
        self.assertEqual(self.c.authenticate('x', tok())[0], -1)

    def test_groups_filtered_and_name_unique(self):
        mid, name, g = self.c.authenticate('x', tok(groups=['GN_ADMIN', 'gn_admin;drop', 'gn_role_3'], name='<i>X</i>'))
        self.assertEqual(g, ['gn_user', 'gn_role_3'])
        self.assertEqual(name, 'iX/i')
        mid2, name2, _ = self.c.authenticate('y', tok(uid=7, jti='K' * 22, name='<i>X</i>'))
        self.assertNotEqual(name2, name)
        self.assertTrue(name2.endswith('#7'))

    def test_password_never_logged(self):
        t = tok()
        with self.assertLogs('gnauth', level=logging.DEBUG) as cm:
            self.c.authenticate('x', t)
            self.c.authenticate('x', t)
            self.c.authenticate('x', tok(aud='a.b'))
        joined = '\n'.join(cm.output)
        self.assertNotIn(t, joined)
        self.assertNotIn(t.split('.')[1][:20], joined)
        self.assertNotIn('J' * 22, joined)


class ForeignClientTest(unittest.TestCase):
    def setUp(self):
        self.site = FakeSite()
        self.c = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
        self.c.apply_sync(sample())

    def test_is_nexus(self):
        self.assertTrue(core.is_nexus('VRC Nexus'))
        self.assertTrue(core.is_nexus('vrc nexus 6.1.0'))
        self.assertTrue(core.is_nexus('GhostVoice Web'), 'Browser-Brücke (server/voiceweb) zählt als eigenes Programm')
        self.assertFalse(core.is_nexus('Mumble 1.5.634'))
        self.assertFalse(core.is_nexus('GhostVoice'))
        self.assertFalse(core.is_nexus(''))
        self.assertFalse(core.is_nexus(None))

    def test_rule(self):
        self.assertTrue(core.foreign_allowed(['gn_user', 'gn_admin'], 'admin'))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_mod'], 'admin'))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_admin'], 'none'))

    def test_member_with_mumble_client_kicked(self):
        self.c.authenticate('x', tok())
        self.assertIsNotNone(self.c.check_user(user(1, 1000042, release='Mumble 1.5.634')))
        self.assertIsNone(self.c.check_user(user(1, 1000042)))

    def test_admin_with_mumble_client_ok(self):
        self.c.authenticate('o', tok(uid=1, jti='O' * 22, groups=['gn_user', 'gn_admin', 'gn_mod', 'gn_role_1']))
        self.assertIsNone(self.c.check_user(user(2, 1000001, release='Mumble 1.5.634')))
        d = sample()
        d['server']['foreign_clients'] = 'none'
        self.c.apply_sync(d)
        self.assertIsNotNone(self.c.check_user(user(2, 1000001, release='Mumble 1.5.634')))

    def test_foreign_client_never_with_18(self):
        """Ein fremdes Programm mit gn_v18 (z. B. das Token der App abgeschrieben) wird getrennt – auch Admin/Besitzerin; die App nicht."""
        self.c.authenticate('o', tok(uid=1, jti='O' * 22, groups=['gn_user', 'gn_admin', 'gn_v18']))
        self.assertIsNotNone(self.c.check_user(user(2, 1000001, release='Mumble 1.5.634')))
        self.assertIsNone(self.c.check_user(user(2, 1000001)))

    def test_superuser_and_unknown(self):
        self.assertIsNone(self.c.check_user(user(3, 0, release='Mumble')))
        self.assertIsNotNone(self.c.check_user(user(4, 17)))            # murmur-eigene Registrierung → kein Konto
        # nach Neustart des Dienstes (Gruppen nur aus dem Abgleich): Admin mit Mumble ok, Mitglied nicht
        fresh = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
        fresh.apply_sync(sample())
        self.assertIsNone(fresh.check_user(user(5, 1000001, release='Mumble')))
        self.assertIsNotNone(fresh.check_user(user(6, 1000042, release='Mumble')))

    def test_revoked_and_blocked(self):
        self.c.authenticate('x', tok())
        self.assertIsNone(self.c.check_user(user(1, 1000042)))
        d = sample()
        d['time'] = NOW + 5                      # Abgleich nach dem Ausstellen des Tokens
        d['users'][0]['groups'] = ['gn_user', 'gn_role_3', 'gn_club_7']     # 18+ entzogen
        self.c.apply_sync(d)
        self.assertIn('Rechte', self.c.check_user(user(1, 1000042)))
        d['users'][0]['active'] = False
        self.c.apply_sync(d)
        self.assertEqual(self.c.check_user(user(1, 1000042)), 'Zugang entzogen.')

    def test_stale_entry_keeps_session(self):
        """Webseite kann Rechte gerade nicht lesen (stale): Stand der Anmeldung gilt weiter, auch über viele Abgleiche; „active: false“ trennt immer."""
        self.c.authenticate('luna-42', tok(groups=['gn_user', 'gn_club_7', 'gn_ev_5'], iat=NOW - 60))
        d = sample()
        d['time'] = NOW
        d['users'] = [{'uid': 42, 'active': True, 'groups': ['gn_user'], 'stale': True}]
        self.c.apply_sync(d)
        u = user(1, 1000042, channel=9)
        self.assertIsNone(self.c.check_user(u, {9: ['gn_ev_5']}))
        self.assertIsNotNone(self.c.check_user(u, {9: ['gn_v18']}))
        for _ in range(core.UNLISTED_MAX + 1):
            self.assertEqual(self.c.unverifiable([u]), set())
        for bad in ({'stale': False}, {'stale': 1}, {'stale': True, 'active': False}):
            d['users'] = [dict({'uid': 42, 'active': True, 'groups': ['gn_user']}, **bad)]
            self.c.apply_sync(d)
            self.assertIsNotNone(self.c.check_user(u))

    def test_locked_beats_everything(self):
        """Sprach-Sperre (active: false) trennt auch bei neuerem Token, nach einem Neustart und ohne bekannten Anmeldestand."""
        self.c.authenticate('luna-42', tok(iat=NOW))
        d = sample()
        d['time'] = NOW - 40
        d['users'] = [{'uid': 42, 'active': False, 'groups': []}]
        self.c.apply_sync(d)
        self.assertEqual(self.c.check_user(user(1, 1000042)), 'Zugang entzogen.')
        for state in (self.c.dump_sessions(), {}):
            fresh = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
            fresh.restore(state)
            fresh.apply_sync(d)
            self.assertEqual(fresh.check_user(user(1, 1000042)), 'Zugang entzogen.')
        self.assertEqual(self.c.authenticate('luna-42', tok(jti='Q' * 22))[0], -1)

    def test_token_newer_than_sync(self):
        """Beigetreten bzw. zugesagt und gleich neu verbunden: der ältere Abgleich darf niemanden hinauswerfen, der nächste schon."""
        d = sample()
        d['users'][0]['groups'] = ['gn_user']
        for iat, stand, ok in ((NOW, NOW - 40, True), (NOW, NOW, True), (NOW - 1, NOW, False), (NOW, None, False)):
            self.setUp()
            self.c.authenticate('x', tok(iat=iat, groups=['gn_user', 'gn_club_7', 'gn_ev_5']))
            d['time'] = stand
            self.c.apply_sync(d)
            self.assertEqual(self.c.check_user(user(1, 1000042, channel=9), {9: ['gn_ev_5']}) is None, ok, (iat, stand))
        fresh = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
        fresh.restore(self.c.dump_sessions())
        d['time'] = NOW - 40
        fresh.apply_sync(d)
        self.assertIn('Rechte', fresh.check_user(user(1, 1000042)))      # nach einem Neustart zählt immer der Abgleich

    def test_adult_channel_requirement(self):
        self.c.authenticate('y', tok(uid=1, jti='O' * 22, groups=['gn_user', 'gn_admin']))   # Admin OHNE gn_v18
        self.assertIsNotNone(self.c.check_user(user(2, 1000001, channel=9), {9: ['gn_v18']}))
        self.assertIsNone(self.c.check_user(user(2, 1000001, channel=8), {9: ['gn_v18']}))

    def test_event_end_only_hits_people_inside(self):
        """Verlust einer gn_ev_-Gruppe trennt nur, wer in diesem Event-Raum sitzt – niemanden aus seinem Club-Kanal."""
        self.c.authenticate('x', tok(groups=['gn_user', 'gn_club_7', 'gn_ev_5']))
        d = sample()
        d['time'] = NOW + 5
        d['users'][0]['groups'] = ['gn_user', 'gn_club_7', 'gn_ev_5']
        self.c.apply_sync(d)
        require = {9: ['gn_ev_5']}
        self.assertIsNone(self.c.check_user(user(1, 1000042, channel=9), require))
        d['users'][0]['groups'] = ['gn_user', 'gn_club_7']                 # Event vorbei
        self.c.apply_sync(d)
        self.assertIsNone(self.c.check_user(user(1, 1000042, channel=3), require))
        self.assertEqual(self.c.check_user(user(1, 1000042, channel=9), require), 'Das Event ist vorbei.')
        d['users'][0]['groups'] = ['gn_user']                              # zusätzlich Club verlassen → wie bisher überall
        self.c.apply_sync(d)
        self.assertIn('Rechte', self.c.check_user(user(1, 1000042, channel=3), require))

    def test_recycled_event_channel(self):
        """Derselbe Kanal für ein neues Event: wer noch mit der alten Gruppe drin sitzt, wird getrennt."""
        self.c.authenticate('x', tok(groups=['gn_user', 'gn_ev_5']))
        d = sample()
        d['users'][0]['groups'] = ['gn_user', 'gn_ev_5']
        self.c.apply_sync(d)
        self.assertIsNotNone(self.c.check_user(user(1, 1000042, channel=9), {9: ['gn_ev_6']}))
        self.assertIsNone(self.c.check_user(user(1, 1000042, channel=9), {9: ['gn_ev_5']}))


if __name__ == '__main__':
    unittest.main()


class ExtCodeTest(unittest.TestCase):
    """Code für ein Mumble-Programm (Gruppe gn_ext, Webseite inc/modules/voiceext.php)."""

    def setUp(self):
        self.now = NOW
        self.site = FakeSite()
        self.c = core.Core(AUTH, HOST, self.site.consume, clock=lambda: self.now)
        self.sync()

    def sync(self, policy='members', ext_off=False, groups=None, ext=None, time=NOW + 60, active=True):
        d = sample()
        d['time'] = time
        d['server']['foreign_clients'] = policy
        d['server']['ext_off'] = ext_off
        u = {'uid': 42, 'mumble_uid': 1000042, 'active': active, 'name': 'Lüna', 'groups': groups or ['gn_user', 'gn_v18', 'gn_club_7']}
        if ext is not None:
            u['ext'] = ext
        d['users'] = [u]
        self.c.apply_sync(d)

    def login(self, jti='E' * 22, groups=None, ttl=300):
        return self.c.authenticate('x', tok(jti=jti, exp=self.now + ttl, iat=self.now, groups=groups or ['gn_user', 'gn_club_7', 'gn_ext']))

    def check(self, release='Mumble 1.5.634', channel=0, require=None):
        return self.c.check_user(user(1, 1000042, channel=channel, release=release), require)

    def test_rule(self):
        self.assertTrue(core.foreign_allowed(['gn_user', 'gn_ext'], 'members'))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_ext'], 'admin'))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_ext'], 'none'))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_ext'], 'members', True))
        self.assertFalse(core.foreign_allowed(['gn_user'], 'members'))
        self.assertTrue(core.foreign_allowed(['gn_user', 'gn_admin', 'gn_ext'], 'admin'))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_admin', 'gn_ext'], 'admin', True))
        self.assertFalse(core.foreign_allowed(['gn_user', 'gn_admin', 'gn_ext', 'gn_v18'], 'members'))

    def test_member_stays_over_two_syncs(self):
        self.assertEqual(self.login()[0], 1000042)
        self.assertIsNone(self.check())
        for t in (NOW + 120, NOW + 180):
            self.sync(time=t)                     # der Abgleich nennt gn_ext nie → kein „Rechte geändert“
            self.assertIsNone(self.check())

    def test_code_once_and_300_seconds(self):
        self.assertEqual(self.login()[0], 1000042)
        self.assertEqual(self.login()[0], -1)     # dieselbe jti ein zweites Mal
        self.now = NOW + 301
        self.assertEqual(self.login(jti='F' * 22, ttl=-1)[0], -1)
        self.assertEqual(len(self.site.consumed), 1)

    def test_never_18(self):
        mid, _, groups = self.login(groups=['gn_user', 'gn_v18', 'gn_ext'])
        self.assertNotIn('gn_v18', groups)
        self.sync(time=NOW + 120, groups=['gn_user', 'gn_v18', 'gn_club_7'])      # nachträglicher Rechtegewinn
        self.assertNotIn('gn_v18', self.c.session_groups(mid))
        self.assertIsNotNone(self.check(channel=9, require={9: ['gn_v18']}))

    def test_ext_off_and_policy(self):
        self.login()
        for kw in ({'ext_off': True}, {'policy': 'admin'}, {'policy': 'none'}):
            self.sync(**kw)
            self.assertIsNotNone(self.check(), kw)
        self.sync()
        self.assertIsNone(self.check())
        self.assertIsNotNone(self.check(release='VRC Nexus 6', require={0: ['gn_v18']}))

    def test_spoofed_release_still_foreign(self):
        self.login()
        self.sync(ext_off=True)
        self.assertIsNotNone(self.check(release='VRC Nexus 6.0.0'))

    def test_login_refused_while_not_allowed(self):
        self.sync(ext_off=True)
        self.assertEqual(self.login()[0], -1)
        self.sync(policy='admin')
        self.assertEqual(self.login(jti='F' * 22)[0], -1)
        fresh = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)      # noch kein Abgleich
        self.assertEqual(fresh.authenticate('x', tok(jti='G' * 22, groups=['gn_user', 'gn_ext']))[0], -1)
        self.assertEqual(self.site.consumed, [])                                 # nicht verbraucht

    def test_real_revocation_still_works(self):
        for kw in ({'ext': False}, {'groups': ['gn_user']}, {'active': False}):
            self.setUp()
            self.login()
            self.sync(time=NOW + 120, **kw)
            self.assertIsNotNone(self.check(), kw)

    def test_token_newer_than_sync(self):
        self.sync(time=NOW - 60, ext=False)       # älterer Stand: noch ohne Recht
        self.login()
        self.assertIsNone(self.check())

    def test_restart_keeps_session_without_website(self):
        self.login()
        saved = self.c.dump_sessions()
        fresh = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
        fresh.restore(saved)
        self.assertIsNone(fresh.check_user(user(1, 1000042, release='Mumble 1.5.634')))   # Regel noch unbekannt: nicht trennen
        d = sample()
        d['server']['foreign_clients'] = 'members'
        d['users'] = [{'uid': 42, 'active': True, 'groups': ['gn_user', 'gn_club_7'], 'stale': True}]
        fresh.apply_sync(d)
        self.assertIsNone(fresh.check_user(user(1, 1000042, release='Mumble 1.5.634')))
        d['server']['ext_off'] = True
        fresh.apply_sync(d)
        self.assertIsNotNone(fresh.check_user(user(1, 1000042, release='Mumble 1.5.634')))

    def test_old_website(self):
        """Ohne ext_off/ext und mit 'admin' wie bisher: nichts wird offener."""
        d = sample()
        self.c.apply_sync(d)
        self.assertEqual(self.login()[0], -1)
