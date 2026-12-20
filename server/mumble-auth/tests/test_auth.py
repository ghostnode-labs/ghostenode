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
        self.c.authenticate('o', tok(uid=1, jti='O' * 22, groups=['gn_user', 'gn_admin', 'gn_mod', 'gn_role_1', 'gn_v18']))
        self.assertIsNone(self.c.check_user(user(2, 1000001, release='Mumble 1.5.634')))
        d = sample()
        d['server']['foreign_clients'] = 'none'
        self.c.apply_sync(d)
        self.assertIsNotNone(self.c.check_user(user(2, 1000001, release='Mumble 1.5.634')))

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
        d['users'][0]['groups'] = ['gn_user', 'gn_role_3', 'gn_club_7']     # 18+ entzogen
        self.c.apply_sync(d)
        self.assertIn('Rechte', self.c.check_user(user(1, 1000042)))
        d['users'][0]['active'] = False
        self.c.apply_sync(d)
        self.assertEqual(self.c.check_user(user(1, 1000042)), 'Zugang entzogen.')

    def test_adult_channel_requirement(self):
        self.c.authenticate('y', tok(uid=1, jti='O' * 22, groups=['gn_user', 'gn_admin']))   # Admin OHNE gn_v18
        self.assertIsNotNone(self.c.check_user(user(2, 1000001, channel=9), {9: ['gn_v18']}))
        self.assertIsNone(self.c.check_user(user(2, 1000001, channel=8), {9: ['gn_v18']}))


if __name__ == '__main__':
    unittest.main()


class TelefonAccountTest(unittest.TestCase):
    """Dienstkonto der Telefon-Brücke (ghostnode telefon): eigenes Geheimnis, nur im Telefon-Kanal, nie als GhostID."""
    SECRET = 'tel-only-secret-0123456789abcdef0123456789'

    def setUp(self):
        self.site = FakeSite()
        self.c = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
        self.c.apply_sync(sample())

    def test_off_by_default(self):
        self.assertEqual(self.c.authenticate(core.TEL_NAME, self.SECRET)[0], -1)

    def test_login_with_secret_only(self):
        self.c.enable_telefon(self.SECRET)
        mid, name, groups = self.c.authenticate(core.TEL_NAME, self.SECRET)
        self.assertEqual((mid, name, groups), (self.c.uid_offset - 1, core.TEL_NAME, ['gn_tel']))
        for pw in ('', 'falsch', self.SECRET[:-1], AUTH):
            self.assertEqual(self.c.authenticate(core.TEL_NAME, pw)[0], -1)
        self.assertEqual(self.site.consumed, [])             # nie über die Webseite

    def test_short_or_shared_secret_not_accepted(self):
        self.c.enable_telefon('kurz')
        self.assertEqual(self.c.authenticate(core.TEL_NAME, 'kurz')[0], -1)
        self.c.enable_telefon(AUTH)
        self.assertEqual(self.c.authenticate(core.TEL_NAME, AUTH)[0], -1)

    def test_secret_is_not_a_token_for_other_names(self):
        self.c.enable_telefon(self.SECRET)
        self.assertEqual(self.c.authenticate('Gast', self.SECRET)[0], -1)

    def test_rooms_off_blocks(self):
        self.c.enable_telefon(self.SECRET)
        d = sample()
        d['server']['enabled'] = False
        self.c.apply_sync(d)
        self.assertEqual(self.c.authenticate(core.TEL_NAME, self.SECRET)[0], -1)

    def test_check_user(self):
        self.c.enable_telefon(self.SECRET)
        tid = self.c.uid_offset - 1
        ok = core.UserInfo(5, tid, core.TEL_NAME, 3, 'GhostNode Telefon-Bruecke', 'Linux')
        self.assertIsNone(self.c.check_user(ok))
        fake = core.UserInfo(6, tid, 'Anderer', 3, 'Mumble', 'x')
        self.assertIsNotNone(self.c.check_user(fake))
        self.assertIsNotNone(self.c.check_user(core.UserInfo(7, tid - 1, 'x', 0, 'Mumble', 'x')))   # normale ID unter dem Offset bleibt gesperrt

    def test_name_reserved(self):
        self.c.enable_telefon(self.SECRET)
        from gnauth import token as tk  # noqa: F401
        mid, name, _ = self.c.authenticate('x', tok(name=core.TEL_NAME))
        self.assertNotEqual(name, core.TEL_NAME)

    def test_acls(self):
        root = core.root_acl(tel=True)
        self.assertIn(core.Acl(True, False, 'gn_tel', core.P_TRAVERSE, 0), root)
        self.assertNotIn('gn_tel', [a.group for a in core.root_acl()])
        ch = core.tel_channel_acl()
        users = [a for a in ch if a.group == 'gn_user']
        self.assertEqual(users, [])                           # normale Konten sehen den Kanal nicht
        self.assertEqual(ch[0].deny, core.P_ALL)
