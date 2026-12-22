# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""Echte Ice-Anbindung an mumble-server (ZeroC Ice für Python, Paket python3-zeroc-ice).

mumble-server 1.5: Slice-Modul „MumbleServer“; bis 1.4: „Murmur“. Beides wird erkannt (aus der Slice-Datei bzw. Meta.getSlice).
Ice nur an 127.0.0.1, Geheimnis (icesecretwrite) als Kontext „secret“ bei jedem Aufruf (Ice.ImplicitContext=Shared).
Die Rückruf-Objekte (Authenticator, ServerCallback) hören ebenfalls nur an 127.0.0.1.
Hier steht nur Übersetzung zwischen Ice-Typen und den einfachen Typen aus core/reconcile – Logik steht dort (getestet).
"""
import logging
import os
import re
import struct
import tempfile

from . import core
from .reconcile import ChannelInfo

log = logging.getLogger('gnauth')

SLICE_CANDIDATES = (
    '/etc/mumble/MumbleServer.ice',                 # Debian 13 / Ubuntu 24.04 (mumble-server 1.5)
    '/usr/share/mumble-server/MumbleServer.ice',
    '/usr/share/slice/MumbleServer.ice',
    '/usr/share/mumble-server/Murmur.ice',
    '/usr/share/slice/Murmur.ice',
    '/usr/share/murmur/Murmur.ice',
)
SLICE_INCLUDES = ('/usr/share/ice/slice', '/usr/share/slice', '/usr/share/Ice/slice')


def slice_module(text):
    """Name des Slice-Moduls aus dem Text der .ice-Datei → 'MumbleServer' | 'Murmur' | ''."""
    m = re.search(r'^\s*module\s+(MumbleServer|Murmur)\b', text or '', re.M)
    return m.group(1) if m else ''


def without_ice_include(text):
    """Ausweg ohne Paket zeroc-ice-slice: das einzige Ice-Include (SliceChecksumDict) durch eine gleichwertige eigene
    Definition ersetzen (dictionary<string, string>; getSliceChecksums wird nie aufgerufen)."""
    if '#include <Ice/SliceChecksumDict.ice>' not in text:
        return text
    text = text.replace('#include <Ice/SliceChecksumDict.ice>', '')
    text = re.sub(r'(module\s+(?:MumbleServer|Murmur)\s*\{)', r'\1\n\tdictionary<string, string> GnSliceChecksumDict;', text, count=1)
    return text.replace('Ice::SliceChecksumDict', 'GnSliceChecksumDict')


def empty_encaps(major=1, minor=0):
    """Leere Ice-Kapsel (Größe 6, Kodierung) – Eingabe für einen Aufruf ohne Parameter."""
    return struct.pack('<iBB', 6, major, minor)


def decode_string_result(out):
    """Ergebnis-Kapsel eines Aufrufs, der nur einen string liefert (Meta.getSlice), ohne Slice entschlüsseln."""
    if len(out) < 7:
        raise ValueError('Antwort zu kurz')
    size = struct.unpack_from('<i', out, 0)[0]
    if size < 7 or size > len(out):
        raise ValueError('Kapsel ungültig')
    pos = 6
    n = out[pos]
    pos += 1
    if n == 255:
        if pos + 4 > size:
            raise ValueError('Länge fehlt')
        n = struct.unpack_from('<i', out, pos)[0]
        pos += 4
    if n < 0 or pos + n > size:
        raise ValueError('Zeichenkette ungültig')
    return bytes(out[pos:pos + n]).decode('utf-8')


class IceLink:
    """Verbindung zu murmur über Ice. connect() lädt Slice, holt Meta + Server, hängt Authenticator und Rückrufe an."""

    def __init__(self, endpoint, secret, server_id, state_dir, slice_path=''):
        self.endpoint, self.secret, self.server_id = endpoint, secret, server_id
        self.state_dir, self.slice_path = state_dir, slice_path
        self.Ice = None
        self.M = None
        self.comm = None
        self.adapter = None
        self.meta = None
        self.server = None
        self.module = ''
        self._auth_prx = None
        self._cb_prx = None

    # ---------------------------------------------------------------- Aufbau
    def _init_ice(self):
        import Ice   # python3-zeroc-ice
        self.Ice = Ice
        props = Ice.createProperties()
        props.setProperty('Ice.ImplicitContext', 'Shared')
        props.setProperty('Ice.Default.EncodingVersion', '1.0')
        props.setProperty('Ice.MessageSizeMax', '65536')
        props.setProperty('Ice.ThreadPool.Server.Size', '4')
        props.setProperty('Ice.ThreadPool.Server.SizeMax', '8')
        idd = Ice.InitializationData()
        idd.properties = props
        self.comm = Ice.initialize(idd)
        if self.secret:
            self.comm.getImplicitContext().put('secret', self.secret)

    def _slice_text(self):
        """→ (Herkunft, Text). Zuerst die Slice-Datei des Pakets, sonst die des laufenden Servers (Meta.getSlice)."""
        for p in ([self.slice_path] if self.slice_path else []) + list(SLICE_CANDIDATES):
            if p and os.path.isfile(p):
                with open(p, encoding='utf-8', errors='replace') as f:
                    return p, f.read()
        # keine Datei: Meta.getSlice ohne Slice aufrufen (rohe Ice-Anfrage, Ergebnis = eine Zeichenkette)
        base = self.comm.stringToProxy('Meta:' + self.endpoint)
        ok, out = base.ice_invoke('getSlice', self.Ice.OperationMode.Idempotent, empty_encaps())
        if not ok:
            raise RuntimeError('Meta.getSlice abgelehnt (Ice-Geheimnis falsch?)')
        return 'Meta.getSlice', decode_string_result(out)

    def _load_slice(self):
        src, text = self._slice_text()
        mod = slice_module(text)
        if not mod:
            raise RuntimeError('Slice (%s) ohne Modul MumbleServer/Murmur' % src)
        incs = [d for d in ([self.Ice.getSliceDir()] if self.Ice.getSliceDir() else []) + list(SLICE_INCLUDES) if d and os.path.isdir(d)]
        if not any(os.path.isfile(os.path.join(d, 'Ice', 'SliceChecksumDict.ice')) for d in incs):
            text = without_ice_include(text)
            log.info('Paket zeroc-ice-slice fehlt – Slice ohne Ice-Include geladen')
        # immer eine eigene Kopie laden (feste Datei im Zustandsordner bzw. privates Temp – nichts Fremdes wird ausgeführt)
        d = self.state_dir if os.path.isdir(self.state_dir) else tempfile.gettempdir()
        path = os.path.join(d, mod + '.ice')
        with open(path + '.tmp', 'w', encoding='utf-8') as f:
            f.write(text)
        os.replace(path + '.tmp', path)
        self.Ice.loadSlice('', ['-I' + i for i in incs] + [path])
        self.M = __import__(mod)
        self.module = mod
        log.info('Slice geladen: %s (Modul %s)', src, mod)

    def connect(self, core_, on_event):
        if self.comm is None:
            self._init_ice()
        if self.M is None:
            self._load_slice()
        M, Ice = self.M, self.Ice
        self.meta = M.MetaPrx.checkedCast(self.comm.stringToProxy('Meta:' + self.endpoint).ice_timeout(10000))
        if not self.meta:
            raise RuntimeError('Ice: Meta-Objekt nicht gefunden (falsches Modul?)')
        self.server = self.meta.getServer(self.server_id)
        if not self.server:
            raise RuntimeError('Ice: virtueller Server %d nicht gefunden' % self.server_id)
        if self.adapter is None:
            self.adapter = self.comm.createObjectAdapterWithEndpoints('GhostNodeAuth', 'tcp -h 127.0.0.1')
            self.adapter.activate()
            self._auth_prx = M.ServerAuthenticatorPrx.uncheckedCast(self.adapter.addWithUUID(_make_auth(M, core_)))
            self._cb_prx = M.ServerCallbackPrx.uncheckedCast(self.adapter.addWithUUID(_make_callback(M, on_event)))
        self.attach()
        try:
            maj, mnr, pat, txt = self.meta.getVersion()
            log.info('Verbunden mit mumble-server %d.%d.%d (%s), Modul %s', maj, mnr, pat, txt, self.module)
        except Exception:
            pass

    def attach(self):
        """Authenticator + Rückrufe (erneut) anmelden – nach einem Neustart von murmur sind sie weg."""
        self.server.setAuthenticator(self._auth_prx)
        try:
            self.server.removeCallback(self._cb_prx)
        except Exception:
            pass
        self.server.addCallback(self._cb_prx)

    def fatal(self, e):
        """Verbindung zu murmur weg (Ice-Laufzeitfehler) → neu verbinden; abgelehnte Aktionen (UserException) nicht."""
        Ice = self.Ice
        return Ice is None or isinstance(e, Ice.LocalException)

    def uptime(self):
        return int(self.meta.getUptime())

    def close(self):
        if self.comm is not None:
            try:
                self.comm.destroy()
            except Exception:
                pass
        self.comm = self.adapter = self.meta = self.server = None
        self.M = None


class IceServer:
    """Adapter für reconcile.Reconciler (siehe dort) über einen MumbleServer.ServerPrx."""

    def __init__(self, link):
        self.link = link

    @property
    def _s(self):
        return self.link.server

    def get_channels(self):
        out = {}
        for cid, c in self._s.getChannels().items():
            out[int(cid)] = ChannelInfo(int(c.id), c.name, int(c.parent), c.description, int(c.position))
        return out

    def add_channel(self, name, parent):
        return int(self._s.addChannel(name, parent))

    def set_channel(self, info):
        st = self._s.getChannelState(info.id)
        st.name, st.parent, st.description, st.position = info.name, info.parent, info.description, info.position
        self._s.setChannelState(st)

    def get_acl(self, cid):
        acls, groups, inherit = self._s.getACL(cid)
        own = [core.Acl(a.applyHere, a.applySubs, a.group, a.allow, a.deny) for a in acls if not a.inherited and a.userid == -1]
        return own, [g.name for g in groups if not g.inherited], bool(inherit)

    def set_acl(self, cid, acls, group_names, inherit):
        M = self.link.M
        # vorhandene Einträge für einzelne Benutzer (userid >= 0) behalten – die setzt nur der SuperUser von Hand
        cur, cur_groups, _ = self._s.getACL(cid)
        keep = [a for a in cur if not a.inherited and a.userid != -1]
        new = [M.ACL(a.apply_here, a.apply_subs, False, -1, a.group, a.allow, a.deny) for a in acls] + keep
        byname = {g.name: g for g in cur_groups if not g.inherited}
        grp = []
        for n in group_names:
            g = byname.get(n)
            grp.append(M.Group(n, False, True, True, list(g.add) if g else [], list(g.remove) if g else [], []))
        self._s.setACL(cid, new, grp, inherit)

    def get_conf(self, key):
        return self._s.getConf(key)

    def set_conf(self, key, value):
        self._s.setConf(key, value)

    def get_users(self):
        return [_user_info(u) for u in self._s.getUsers().values()]

    def kick(self, session, reason):
        self._s.kickUser(session, reason)

    def stop_listening(self, session):
        """Alle „Mithörer“ dieser Sitzung abmelden (murmur stellt gespeicherte beim Verbinden ungeprüft wieder her). Bis 1.3 gibt es das nicht."""
        get = getattr(self._s, 'getListeningChannels', None)
        chans = [int(c) for c in get(session)] if get else []
        for c in chans:
            self._s.stopListening(session, c)
        return chans

    def set_state(self, session, **changes):
        """Felder eines verbundenen Benutzers ändern (mute, deaf, channel)."""
        st = self._s.getState(session)
        for k, v in changes.items():
            setattr(st, k, v)
        self._s.setState(st)

    def send(self, session, text):
        self._s.sendMessage(session, text)


def _user_info(u):
    return core.UserInfo(int(u.session), int(u.userid), u.name, int(u.channel), getattr(u, 'release', ''), getattr(u, 'os', ''),
                         bool(getattr(u, 'mute', False) or getattr(u, 'selfMute', False) or getattr(u, 'suppress', False)),
                         bool(getattr(u, 'deaf', False) or getattr(u, 'selfDeaf', False)))


def _make_auth(M, core_):
    class Authenticator(M.ServerAuthenticator):
        def authenticate(self, name, pw, certificates, certhash, certstrong, current=None):
            try:
                return core_.authenticate(name, pw)
            except Exception as e:      # nie durchlassen, nie das Passwort protokollieren
                log.error('authenticate: interner Fehler (%s) → abgelehnt', type(e).__name__)
                return -1, '', []

        def getInfo(self, id, current=None):
            return False, {}

        def nameToId(self, name, current=None):
            return -2

        def idToName(self, id, current=None):
            return ''

        def idToTexture(self, id, current=None):
            return b''
    return Authenticator()


def _make_callback(M, on_event):
    """Ereignisse nur in eine Warteschlange legen – Ice-Aufrufe (kick) macht die Hauptschleife, nicht der Rückruf-Thread."""
    user = _user_info

    class Callback(M.ServerCallback):
        def userConnected(self, state, current=None):
            on_event('user', user(state))

        def userStateChanged(self, state, current=None):
            on_event('user', user(state))

        def userDisconnected(self, state, current=None):
            on_event('gone', user(state))

        def userTextMessage(self, state, message, current=None):
            pass

        def channelCreated(self, state, current=None):
            pass

        def channelRemoved(self, state, current=None):
            on_event('channel', None)

        def channelStateChanged(self, state, current=None):
            pass
    return Callback()
