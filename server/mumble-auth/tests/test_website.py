# SPDX-License-Identifier: GPL-2.0-or-later
"""voice/sync-Client (Signatur wie vo_sync_sign), Konfiguration, Ice-Hilfen ohne Ice, Dienst-Schleife mit Fakes."""
import json
import struct
import tempfile
import unittest

from gnauth import iceglue, service, website
from gnauth import token as tk
from tests.fakes import AUTH, HOST, NOW, SYNC, FakeServer, FakeSite, sample


class Recorder:
    def __init__(self, status=200, body=None):
        self.status, self.body, self.calls = status, body, []

    def __call__(self, method, url, headers, body, timeout, connect):
        self.calls.append((method, url, headers, body, timeout, connect))
        b = self.body if isinstance(self.body, bytes) else json.dumps(self.body if self.body is not None else {'ok': True}).encode()
        return self.status, b


class WebsiteTest(unittest.TestCase):
    def site(self, rec):
        return website.Website('https://example.invalid/api.php?r=voice/sync', SYNC, '127.0.0.1:443', transport=rec, clock=lambda: 1800000000)

    def test_signature_matches_php(self):
        # Wert mit PHP vo_sync_sign(SYNC, '1800000000', 'GET', 'voice/sync', '') berechnet
        self.assertEqual(website.sign(SYNC, '1800000000', 'get', 'voice/sync', b''), '0989334e3371b191ee0d953e62985533f59d12028763aa08d5f06b136212c782')

    def test_get_signed(self):
        rec = Recorder(body=sample())
        d = self.site(rec).fetch()
        self.assertEqual(d['v'], 1)
        m, url, h, body, _, conn = rec.calls[0]
        self.assertEqual((m, body, conn), ('GET', None, '127.0.0.1:443'))
        self.assertEqual(h['X-GN-Voice-Time'], '1800000000')
        self.assertEqual(h['X-GN-Voice-Signature'], website.sign(SYNC, '1800000000', 'GET', 'voice/sync', b''))
        self.assertNotIn(SYNC, json.dumps(h))

    def test_consume(self):
        rec = Recorder(body={'ok': True})
        self.assertTrue(self.site(rec).consume('J' * 22, 42))
        m, _, h, body, timeout, _ = rec.calls[0]
        self.assertEqual(json.loads(body), {'op': 'consume', 'jti': 'J' * 22, 'uid': 42})
        self.assertEqual(h['X-GN-Voice-Signature'], website.sign(SYNC, '1800000000', 'POST', 'voice/sync', body))
        self.assertLessEqual(timeout, 5)
        self.assertFalse(self.site(Recorder(body={'ok': False})).consume('J' * 22, 42))
        self.assertFalse(self.site(Recorder(body={'ok': 'yes'})).consume('J' * 22, 42))

    def test_errors_raise(self):
        for rec in (Recorder(401, {'error': 'Signatur ungültig'}), Recorder(429, {'error': 'Zu viele'}), Recorder(200, b'<html>'), Recorder(500, b'')):
            with self.assertRaises(website.SyncError):
                self.site(rec).consume('J' * 22, 1)
        with self.assertRaises(website.SyncError):
            self.site(Recorder(body={'v': 2})).fetch()

    def test_network_error_is_sync_error(self):
        def boom(*a):
            raise ConnectionRefusedError(111, 'refused')
        with self.assertRaises(website.SyncError):
            self.site(boom).fetch()
        with self.assertRaises(website.SyncError):
            self.site(boom).consume('J' * 22, 1)

    def test_plain_http_only_loopback(self):
        with self.assertRaises(website.SyncError):
            website.http_transport('GET', 'http://example.invalid/api.php?r=voice/sync', {}, None, 1, '')


class ConfigTest(unittest.TestCase):
    ENV = {'GN_VOICE_AUTH_SECRET': AUTH, 'GN_VOICE_SYNC_SECRET': SYNC, 'GN_VOICE_HOST': HOST,
           'GN_VOICE_SYNC_URL': 'https://example.invalid/api.php?r=voice/sync', 'GN_MUMBLE_ICE_SECRET': 'x' * 48}

    def test_ok(self):
        c = service.load_config(self.ENV)
        self.assertEqual((c['ice'], c['server_id'], c['interval']), ('tcp -h 127.0.0.1 -p 6502', 1, 60))

    def test_rejects(self):
        for k, v in (('GN_VOICE_SYNC_SECRET', AUTH), ('GN_VOICE_AUTH_SECRET', 'kurz'), ('GN_MUMBLE_ICE', 'tcp -h 0.0.0.0 -p 6502'),
                     ('GN_MUMBLE_ICE_SECRET', ''), ('GN_VOICE_HOST', ''), ('GN_VOICE_SYNC_URL', 'ftp://x')):
            env = dict(self.ENV, **{k: v})
            with self.assertRaises(service.ConfigError, msg=k):
                service.load_config(env)

    def test_error_text_has_no_secret(self):
        env = dict(self.ENV, GN_VOICE_SYNC_SECRET=AUTH)
        try:
            service.load_config(env)
        except service.ConfigError as e:
            self.assertNotIn(AUTH, str(e))


class IceHelpersTest(unittest.TestCase):
    def test_slice_module(self):
        self.assertEqual(iceglue.slice_module('#include <x>\n\nmodule MumbleServer\n{\n'), 'MumbleServer')
        self.assertEqual(iceglue.slice_module('module Murmur {'), 'Murmur')
        self.assertEqual(iceglue.slice_module('module Evil {'), '')

    def test_decode_string_result(self):
        s = 'module MumbleServer { };'.encode()
        out = struct.pack('<iBB', 6 + 1 + len(s), 1, 0) + bytes([len(s)]) + s
        self.assertEqual(iceglue.decode_string_result(out), 'module MumbleServer { };')
        big = ('x' * 300).encode()
        out = struct.pack('<iBB', 6 + 5 + 300, 1, 0) + b'\xff' + struct.pack('<i', 300) + big
        self.assertEqual(iceglue.decode_string_result(out), 'x' * 300)
        for bad in (b'', struct.pack('<iBB', 99, 1, 0) + b'\x05ab', struct.pack('<iBB', 8, 1, 0) + b'\x05ab'):
            with self.assertRaises(ValueError):
                iceglue.decode_string_result(bad)
        self.assertEqual(iceglue.empty_encaps(), b'\x06\x00\x00\x00\x01\x00')


class FakeLink:
    def __init__(self):
        self.module, self.attached, self.up, self.fail = 'MumbleServer', 0, 100, False

    def connect(self, core_, on_event):
        if self.fail:
            raise OSError('Ice weg')
        self.attached += 1

    def attach(self):
        self.attached += 1

    def uptime(self):
        return self.up

    def close(self):
        pass


class ServiceTest(unittest.TestCase):
    def test_loop_once(self):
        d = tempfile.mkdtemp()
        cfg = service.load_config(dict(ConfigTest.ENV, STATE_DIRECTORY=d))
        srv, link, site = FakeServer(), FakeLink(), FakeSite(sample())
        svc = service.Service(cfg, link, site, clock=lambda: NOW, server_factory=lambda _l: srv)
        svc._connect()
        svc._heartbeat()
        svc._sync()
        self.assertEqual(link.attached, 1)
        self.assertTrue(site.maps)
        self.assertEqual(sorted(svc.state.load()), sorted(m['mumble_id'] for m in site.maps[0]))
        link.up = 5                                       # murmur neu gestartet → neu anhängen
        svc._heartbeat()
        self.assertEqual(link.attached, 2)
        # Anmeldung über den Dienst: Token einmalig, Webseite bestätigt
        t = tk.make({'v': 1, 'uid': 42, 'name': 'L', 'groups': ['gn_user'], 'iat': NOW, 'exp': NOW + 120, 'jti': 'Q' * 22, 'aud': HOST}, AUTH)
        self.assertEqual(svc.core.authenticate('x', t)[0], 1000042)
        self.assertEqual(svc.core.authenticate('x', t)[0], -1)
        with open(d + '/state.json') as f:
            self.assertNotIn('Q' * 22, f.read())


if __name__ == '__main__':
    unittest.main()


class FakeM:
    """Ersatz für das Slice-Modul (MumbleServer) – nur die Typen, die iceglue baut."""
    class ServerAuthenticator:
        pass

    class ServerCallback:
        pass

    class ACL:
        def __init__(self, applyHere, applySubs, inherited, userid, group, allow, deny):
            self.applyHere, self.applySubs, self.inherited, self.userid, self.group, self.allow, self.deny = applyHere, applySubs, inherited, userid, group, allow, deny

    class Group:
        def __init__(self, name, inherited, inherit, inheritable, add, remove, members):
            self.name, self.inherited, self.inherit, self.inheritable, self.add, self.remove, self.members = name, inherited, inherit, inheritable, add, remove, members


class FakePrx:
    def __init__(self):
        M = FakeM
        self.acl = {0: ([M.ACL(True, False, False, 5, '', 0x4, 0), M.ACL(True, True, True, -1, 'all', 0, 0)],
                        [M.Group('gn_user', False, True, True, [], [], [1, 2]), M.Group('erbt', True, True, True, [], [], [])], False)}
        self.set = None

    def getACL(self, cid):
        return self.acl[cid]

    def setACL(self, cid, acls, groups, inherit):
        self.set = (cid, acls, groups, inherit)


class IceAdapterTest(unittest.TestCase):
    def test_acl_translation_keeps_user_entries_and_groups(self):
        from gnauth import core
        link = type('L', (), {})()
        link.M, link.server = FakeM, FakePrx()
        s = iceglue.IceServer(link)
        own, groups, inherit = s.get_acl(0)
        self.assertEqual((own, groups, inherit), ([], ['gn_user'], False))   # geerbte und Benutzer-Einträge nicht im Vergleich
        s.set_acl(0, core.root_acl(), ['gn_user', 'gn_v18'], False)
        cid, acls, grp, inh = link.server.set
        self.assertEqual([a.group for a in acls], ['all', 'gn_user', 'gn_mod', 'gn_admin', ''])   # Benutzer-Eintrag (userid 5) bleibt
        self.assertTrue(all(not a.inherited for a in acls))
        self.assertEqual([(g.name, g.inherit, g.inheritable) for g in grp], [('gn_user', True, True), ('gn_v18', True, True)])

    def test_authenticator_servant_never_raises(self):
        class Boom:
            def authenticate(self, name, pw):
                raise RuntimeError(pw)
        a = iceglue._make_auth(FakeM, Boom())
        with self.assertLogs('gnauth') as cm:
            self.assertEqual(a.authenticate('x', 'GEHEIM-TOKEN', [], '', False), (-1, '', []))
        self.assertNotIn('GEHEIM-TOKEN', '\n'.join(cm.output))
        self.assertEqual((a.nameToId('x'), a.idToName(3), a.getInfo(3)), (-2, '', (False, {})))


class SliceFallbackTest(unittest.TestCase):
    def test_without_ice_include(self):
        t = '#include <Ice/SliceChecksumDict.ice>\nmodule MumbleServer\n{\n\tinterface Meta { idempotent Ice::SliceChecksumDict getSliceChecksums(); };\n};\n'
        out = iceglue.without_ice_include(t)
        self.assertNotIn('#include', out)
        self.assertNotIn('Ice::', out)
        self.assertIn('dictionary<string, string> GnSliceChecksumDict;', out)
        self.assertLess(out.index('module MumbleServer'), out.index('GnSliceChecksumDict;'))
        self.assertEqual(iceglue.without_ice_include('module Murmur {};'), 'module Murmur {};')
