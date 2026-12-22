# SPDX-License-Identifier: GPL-2.0-or-later
"""ACL- und Kanal-Abgleich aus einem Beispiel-voice/sync gegen einen gefälschten Server."""
import unittest

from gnauth import core
from gnauth.reconcile import ChannelInfo, Reconciler
from tests.fakes import AUTH, HOST, NOW, FakeServer, FakeSite, sample, user


def rules(acls):
    return [(a.group, a.allow, a.deny, a.apply_subs) for a in acls]


class AclTest(unittest.TestCase):
    def test_root_fail_closed(self):
        r = core.root_acl()
        self.assertEqual(r[0], core.Acl(True, True, 'all', 0, core.P_ALL))
        g = {a.group: a for a in r}
        self.assertEqual(g['gn_user'].allow, core.P_TRAVERSE)                 # nur durchgehen, nicht sprechen/betreten
        self.assertFalse(g['gn_user'].apply_subs)
        self.assertTrue(core.P_ALL & core.P_SELFREGISTER and core.P_ALL & core.P_REGISTER)   # niemand registriert sich selbst
        self.assertNotIn('', g)

    def test_channel_order_and_require(self):
        spec = sample()['channels'][2]['acl']          # 18+-Kanal R-3
        a = core.channel_acl(spec)
        self.assertEqual(a[0].group, 'all')
        self.assertEqual(a[0].deny, core.P_ALL)
        self.assertEqual(a[-1].group, '!gn_v18')        # Pflicht-Gruppe zuletzt → gewinnt auch gegen Admin-Erlaubnis
        self.assertEqual(a[-1].deny & (core.P_ENTER | core.P_TRAVERSE | core.P_SPEAK | core.P_MOVE), core.P_ENTER | core.P_TRAVERSE | core.P_SPEAK | core.P_MOVE)
        self.assertTrue(a[-1].apply_subs)
        allow = {(x.group, x.allow) for x in a[1:-1]}
        self.assertIn(('gn_v18', core.P_SEE), allow)
        self.assertIn(('gn_admin', core.P_MOD), allow)
        self.assertNotIn('gn_user', [x.group for x in a])   # nicht für alle Konten

    def test_nobody_is_dragged_into_adult_rooms(self):
        """murmur zieht jemanden auch ohne dessen „Betreten“ hinein, wenn die ziehende Person dort „Verschieben“ hat → in 18+-Räumen hat es niemand."""
        a = core.channel_acl({'enter': ['gn_user', 'gn_admin'], 'moderate': ['gn_admin', 'gn_mod'], 'require': ['gn_v18']})
        last = max(i for i, x in enumerate(a) if x.allow & core.P_MOVE)
        self.assertTrue([x for x in a[last + 1:] if x.group == 'all' and x.deny == core.P_MOVE and x.apply_subs])
        self.assertTrue([x for x in a if x.group == 'gn_mod' and x.allow & core.P_KICK])
        for req in ([], ['gn_ev_5']):                 # überall sonst bleibt „Verschieben“
            self.assertFalse([x for x in core.channel_acl({'moderate': ['gn_mod'], 'require': req})[1:] if x.group == 'all'])

    def test_channel_bad_input(self):
        a = core.channel_acl({'enter': ['gn_x', 'evil group', '@all', None], 'speak': 'gn_user', 'require': ['!gn_v18']})
        self.assertEqual(rules(a), [('all', 0, core.P_ALL, True), ('gn_x', core.P_SEE, 0, False)])
        self.assertEqual(rules(core.channel_acl(None)), [('all', 0, core.P_ALL, True)])

    def test_club_channel(self):
        a = core.channel_acl(sample()['channels'][1]['acl'])
        self.assertEqual([x.group for x in a if x.allow & core.P_ENTER], ['gn_club_7', 'gn_admin'])
        self.assertEqual([x.group for x in a if x.allow & core.P_KICK], ['gn_club_7_mod', 'gn_admin', 'gn_mod'])


class ReconcileTest(unittest.TestCase):
    def setUp(self):
        self.s = FakeServer()
        self.site = FakeSite(sample())
        self.c = core.Core(AUTH, HOST, self.site.consume, clock=lambda: NOW)
        self.r = Reconciler(self.s, self.c)

    def test_first_run_creates_and_maps(self):
        rep = self.r.run(sample(), self.site)
        names = {c.name: c for c in self.s.ch.values()}
        self.assertEqual(set(names), {'Root', 'GhostNode', 'Club Sternwarte', 'R-3', 'R-4'})   # archiviert → nicht angelegt
        self.assertEqual(names['R-4'].parent, names['R-3'].id)                                   # Eltern zuerst
        self.assertEqual(names['R-3'].description, '')
        self.assertEqual(names['GhostNode'].description, 'Allgemein')
        self.assertEqual(sorted(m['id'] for m in rep), [1, 2, 3, 4])
        self.assertEqual(self.site.maps, [rep])
        self.assertEqual(self.r.require, {names['R-3'].id: ['gn_v18'], names['R-4'].id: ['gn_v18']})
        for cid, (acls, groups, inherit) in self.s.acl.items():
            self.assertFalse(inherit, cid)
            self.assertEqual(acls[0].group, 'all', cid)
        root_groups = set(self.s.acl[0][1])
        self.assertTrue({'gn_user', 'gn_admin', 'gn_mod', 'gn_v18', 'gn_club_7', 'gn_club_7_mod', 'gn_role_3'} <= root_groups)
        self.assertEqual(self.s.conf['welcometext'], 'Willkommen (Test)')

    def test_second_run_idempotent(self):
        rep = self.r.run(sample(), self.site)
        d = sample()
        for c in d['channels']:
            m = next((x['mumble_id'] for x in rep if x['id'] == c['id']), -1)
            c['mumble_id'] = m
        self.s.calls.clear()
        self.assertEqual(self.r.run(d, self.site), [])
        self.assertEqual(self.s.calls, [])                       # nichts geändert, nichts geschrieben

    def test_lost_map_adopts_instead_of_duplicate(self):
        self.r.run(sample(), self.site)
        n = len(self.s.ch)
        r2 = Reconciler(self.s, self.c)                           # Webseite hat die IDs nie bekommen (mumble_id -1)
        rep = r2.run(sample(), self.site)
        self.assertEqual(len(self.s.ch), n)
        self.assertEqual(len(rep), 4)

    def test_rename_move_archive_and_delete(self):
        rep = self.r.run(sample(), self.site)
        ids = {m['id']: m['mumble_id'] for m in rep}
        d = sample()
        for c in d['channels']:
            c['mumble_id'] = ids.get(c['id'], -1)
        d['channels'][1]['server_name'] = 'Club Neu'
        d['channels'][1]['parent'] = 1
        d['channels'][0]['archived'] = True
        d['channels'][0]['acl'] = {'enter': ['gn_admin'], 'speak': [], 'moderate': ['gn_admin', 'gn_mod'], 'require': []}
        del d['channels'][3]                                        # R-4 auf der Webseite gelöscht
        self.r.run(d, self.site)
        self.assertEqual(self.s.ch[ids[2]].name, 'Club Neu')
        self.assertEqual(self.s.ch[ids[2]].parent, ids[1])
        self.assertEqual(self.s.ch[ids[1]].description, '')         # archiviert: Beschreibung weg, Kanal bleibt
        self.assertEqual([a.group for a in self.s.acl[ids[1]][0] if a.allow & core.P_ENTER], ['gn_admin'])
        self.assertIn(ids[4], self.s.ch)                             # nie gelöscht …
        self.assertEqual(rules(self.s.acl[ids[4]][0]), rules(core.lockdown_acl()))   # … nur gesperrt
        self.assertEqual(self.r.require[ids[4]], ['gn_admin'])

    def test_missing_server_channel_recreated(self):
        rep = self.r.run(sample(), self.site)
        ids = {m['id']: m['mumble_id'] for m in rep}
        d = sample()
        for c in d['channels']:
            c['mumble_id'] = ids.get(c['id'], -1)
        del self.s.ch[ids[4]]                                       # am Server von Hand gelöscht
        rep2 = self.r.run(d, self.site)
        self.assertEqual([m['id'] for m in rep2], [4])
        self.assertNotEqual(rep2[0]['mumble_id'], ids[4])

    def test_existing_user_acl_and_unmanaged_channels_untouched(self):
        self.s.ch[50] = ChannelInfo(50, 'Von Hand', 0, '', 0)
        self.s.acl[50] = ([], [], True)
        self.r.run(sample(), self.site)
        self.assertEqual(self.s.acl[50], ([], [], True))            # erbt die gesperrte Wurzel-ACL

    def test_sessions_kicked(self):
        self.r.run(sample(), self.site)
        adult = next(c.id for c in self.s.ch.values() if c.name == 'R-3')
        self.c.authenticate('x', __import__('tests.test_auth', fromlist=['tok']).tok(uid=1, jti='O' * 22, groups=['gn_user', 'gn_admin']))
        self.s.users = [user(1, 1000043), user(2, 1000042, release='Mumble 1.5'), user(3, 0, release='Mumble'),
                        user(4, 1000001, channel=adult, release='Mumble 1.5'), user(5, 1000001, release='Mumble 1.5')]
        kicked = self.r.sessions()
        self.assertEqual(sorted(kicked), [1, 2, 4])                  # gesperrt, Mitglied mit Mumble, Admin ohne 18+ im 18+-Kanal

    def test_listeners_stopped(self):
        """murmur prüft Mithörer nie wieder und stellt sie beim Verbinden her → niemand darf mithören, vorhandene werden abgemeldet."""
        self.r.run(sample(), self.site)
        for cid in self.s.acl:
            self.assertFalse([a for a in self.s.acl[cid][0] if a.allow & core.P_LISTEN], cid)
        self.c.restore({'1000042': ['gn_user'], '1000043': ['gn_user']})
        self.s.users = [user(1, 1000042), user(2, 1000043)]
        self.s.listening = {1: [2, 3], 2: [2]}
        self.assertEqual(self.r.sessions(), [2])                     # Gesperrte fliegen ohnehin
        self.assertNotIn(1, self.s.listening)

        def gone(session):
            raise ValueError('Sitzung weg')
        self.s.stop_listening = gone
        self.assertEqual(self.r.sessions([user(1, 1000042), user(2, 1000043)]), [2])   # ein Fehler stoppt die Prüfung der übrigen nicht

    def test_report_failure_does_not_skip_sessions(self):
        self.s.users = [user(2, 1000043)]
        self.site.report_map = lambda m: (_ for _ in ()).throw(OSError('weg'))
        with self.assertRaises(OSError):
            self.r.run(sample(), self.site)
        self.assertEqual([x for x, _ in self.s.kicked], [2])

    def test_event_groups_do_not_pile_up(self):
        d = sample()
        d['groups']['gn_ev_5'] = 'Event'
        d['users'][0]['groups'] = ['gn_user', 'gn_ev_7']            # Kanal zu Event 7 kommt erst beim nächsten Abgleich
        self.r.run(d, self.site)
        self.assertTrue({'gn_ev_5', 'gn_ev_7'} <= set(self.s.acl[0][1]))
        self.r.run(sample(), self.site)
        self.assertFalse([g for g in self.s.acl[0][1] if g.startswith('gn_ev_')])
        self.assertIn('gn_club_7', self.s.acl[0][1])

    def test_one_bad_channel_does_not_stop_the_rest(self):
        orig = self.s.add_channel

        def add(name, parent):
            if name == 'Club Sternwarte':
                raise ValueError('Name abgelehnt')      # wie MumbleServer.InvalidChannelException
            return orig(name, parent)
        self.s.add_channel = add
        rep = self.r.run(sample(), self.site)
        self.assertEqual(sorted(m['id'] for m in rep), [1, 3, 4])
        self.assertIn(0, self.s.acl)                     # Wurzel-ACL trotzdem gesetzt

    def test_connection_loss_aborts(self):
        r = Reconciler(self.s, self.c, fatal=lambda e: isinstance(e, ConnectionError))

        def gone(name, parent):
            raise ConnectionError('Ice weg')
        self.s.add_channel = gone
        with self.assertRaises(ConnectionError):
            r.run(sample(), self.site)

    def test_website_down_keeps_acl(self):
        self.r.run(sample(), self.site)
        before = dict(self.s.acl)
        self.site.down = True
        with self.assertRaises(Exception):
            self.r.run(self.site.fetch(), self.site)
        self.assertEqual(self.s.acl, before)


if __name__ == '__main__':
    unittest.main()
