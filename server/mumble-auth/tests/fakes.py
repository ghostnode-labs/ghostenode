# SPDX-License-Identifier: GPL-2.0-or-later
"""Test-Doubles: gefälschter mumble-server (statt Ice) und gefälschte Webseite – keine echten Server, keine echten Konten."""
import json
import os

from gnauth import core
from gnauth.reconcile import ChannelInfo

HERE = os.path.dirname(os.path.abspath(__file__))
AUTH = 'test-only-secret-0123456789abcdef0123456789'
SYNC = 'test-sync-secret-0123456789abcdef0123456789'
HOST = 'voice.test.invalid'
NOW = 1800000000


def sample():
    with open(os.path.join(HERE, 'sample_sync.json'), encoding='utf-8') as f:
        return json.load(f)


class FakeServer:
    def __init__(self):
        self.ch = {0: ChannelInfo(0, 'Root', -1, '', 0)}
        self.acl = {0: ([], [], True)}
        self.conf = {'welcometext': 'alt', 'bandwidth': '72000', 'users': '100'}
        self.users = []
        self.kicked = []
        self.listening = {}            # Sitzung → Kanäle, die sie von außen mithört
        self.calls = []
        self._next = 1

    def get_channels(self):
        return dict(self.ch)

    def add_channel(self, name, parent):
        cid = self._next
        self._next += 1
        self.ch[cid] = ChannelInfo(cid, name, parent, '', 0)
        self.acl[cid] = ([], [], True)
        self.calls.append(('add', name, parent))
        return cid

    def set_channel(self, info):
        self.ch[info.id] = info
        self.calls.append(('state', info.id))

    def get_acl(self, cid):
        a, g, i = self.acl.get(cid, ([], [], True))
        return list(a), list(g), i

    def set_acl(self, cid, acls, groups, inherit):
        self.acl[cid] = (list(acls), list(groups), inherit)
        self.calls.append(('acl', cid))

    def get_conf(self, key):
        return self.conf.get(key, '')

    def set_conf(self, key, value):
        self.conf[key] = value
        self.calls.append(('conf', key))

    def get_users(self):
        return list(self.users)

    def kick(self, session, reason):
        self.kicked.append((session, reason))
        self.users = [u for u in self.users if u.session != session]

    def stop_listening(self, session):
        return self.listening.pop(session, [])

    def set_state(self, session, **changes):
        self.calls.append(('set', session, changes))
        self.users = [u._replace(**changes) if u.session == session else u for u in self.users]

    def send(self, session, text):
        self.calls.append(('send', session, text))


class FakeSite:
    def __init__(self, data=None, consume_ok=True, down=False):
        self.data = data
        self.consume_ok = consume_ok
        self.down = down
        self.consumed = []
        self.maps = []
        self.lives = []          # empfangene live-Meldungen
        self.cmds = []           # Befehle für die nächste Antwort
        self.live_ok = True

    def live(self, payload):
        if self.down:
            from gnauth.website import SyncError
            raise SyncError('down')
        self.lives.append(json.loads(json.dumps(payload)))
        cmds, self.cmds = (self.cmds, []) if self.live_ok else ([], self.cmds)
        return {'ok': self.live_ok, 'cmds': cmds}

    def consume(self, jti, uid):
        if self.down:
            raise OSError('Webseite nicht erreichbar')
        self.consumed.append((jti, uid))
        return self.consume_ok

    def fetch(self):
        if self.down:
            from gnauth.website import SyncError
            raise SyncError('down')
        return self.data

    def report_map(self, m):
        self.maps.append(m)


def user(session, userid, channel=0, release='VRC Nexus 6.0.0'):
    return core.UserInfo(session, userid, 'n%d' % session, channel, release, 'win')
