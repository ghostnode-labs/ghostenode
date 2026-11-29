# SPDX-License-Identifier: GPL-2.0-or-later
"""gnv1-Token: gleiche Prüfung wie vo_token_verify() der Webseite."""
import unittest

from gnauth import token as tk
from tests.fakes import AUTH, HOST, NOW

# mit PHP vo_token_make() (inc/modules/voice.php) und dem Test-Schlüssel AUTH erzeugt – prüft, dass beide Seiten gleich rechnen
PHP_GOLDEN = ('gnv1.eyJ2IjoxLCJ1aWQiOjQyLCJuYW1lIjoiTMO8bmEg4pyoIiwiZ3JvdXBzIjpbImduX3VzZXIiLCJnbl9yb2xlXzMiLCJnbl9jbHViXzciLCJnbl92MTgiXSwi'
              'aWF0IjoxODAwMDAwMDAwLCJleHAiOjE4MDAwMDAxMjAsImp0aSI6IkFBQUFBQUFBQUFBQUFBQUFBQUFBQUEiLCJhdWQiOiJ2b2ljZS50ZXN0LmludmFsaWQifQ'
              '.D_W4oytQXSoeaOaCeNl6P_tYUvYJ42E50SjvSReH9XE')


def payload(**kw):
    p = {'v': 1, 'uid': 42, 'name': 'Lüna', 'groups': ['gn_user', 'gn_v18'], 'iat': NOW, 'exp': NOW + 120, 'jti': 'J' * 22, 'aud': HOST}
    p.update(kw)
    return p


class TokenTest(unittest.TestCase):
    def test_php_golden(self):
        p, why = tk.verify(PHP_GOLDEN, AUTH, HOST, NOW + 5)
        self.assertEqual(why, '')
        self.assertEqual(p['uid'], 42)
        self.assertEqual(p['name'], 'Lüna ✨')
        self.assertEqual(p['groups'], ['gn_user', 'gn_role_3', 'gn_club_7', 'gn_v18'])

    def test_valid(self):
        p, why = tk.verify(tk.make(payload(), AUTH), AUTH, HOST, NOW)
        self.assertEqual((p['uid'], why), (42, ''))

    def test_expired(self):
        self.assertEqual(tk.verify(tk.make(payload(), AUTH), AUTH, HOST, NOW + 121), (None, 'expired'))

    def test_wrong_aud(self):
        self.assertEqual(tk.verify(tk.make(payload(aud='voice.other.invalid'), AUTH), AUTH, HOST, NOW), (None, 'aud'))
        self.assertEqual(tk.verify(tk.make(payload(), AUTH), AUTH, '', NOW), (None, 'aud'))

    def test_bad_mac(self):
        t = tk.make(payload(), AUTH)
        self.assertEqual(tk.verify(t[:-2] + ('AA' if t[-2:] != 'AA' else 'BB'), AUTH, HOST, NOW), (None, 'mac'))
        self.assertEqual(tk.verify(tk.make(payload(), 'x' * 40), AUTH, HOST, NOW), (None, 'mac'))
        # Payload getauscht (z. B. andere uid), MAC vom Original
        a, b = tk.make(payload(), AUTH), tk.make(payload(uid=1), AUTH)
        self.assertEqual(tk.verify(b.rsplit('.', 1)[0] + '.' + a.rsplit('.', 1)[1], AUTH, HOST, NOW), (None, 'mac'))

    def test_guest_and_garbage(self):
        for pw in ('', 'passwort', 'gnv1.', 'gnv1.abc.def', None, 'gnv2.' + tk.make(payload(), AUTH)[5:]):
            self.assertEqual(tk.verify(pw, AUTH, HOST, NOW)[0], None)

    def test_payload_rules(self):
        for bad in (payload(v=2), payload(uid=0), payload(uid='42'), payload(jti='kurz'), payload(exp=None), payload(groups='gn_admin')):
            self.assertIsNone(tk.verify(tk.make(bad, AUTH), AUTH, HOST, NOW)[0], bad)
        self.assertEqual(tk.verify(tk.make(payload(iat=NOW + 100, exp=NOW + 200), AUTH), AUTH, HOST, NOW), (None, 'time'))
        self.assertEqual(tk.verify(tk.make(payload(exp=NOW + 3600), AUTH), AUTH, HOST, NOW), (None, 'time'))

    def test_short_secret(self):
        self.assertEqual(tk.verify(tk.make(payload(), 'kurz'), 'kurz', HOST, NOW), (None, 'secret'))

    def test_clean(self):
        self.assertEqual(tk.clean_groups(['gn_admin', 'GN_X', 'admin', 'gn_v18', 'gn_v18', 5]), ['gn_user', 'gn_admin', 'gn_v18'])
        self.assertEqual(tk.clean_name('  <b>Lu\x00na</b>  \n x'), 'bLuna/b x')
        self.assertEqual(len(tk.clean_name('x' * 99)), 40)


if __name__ == '__main__':
    unittest.main()
