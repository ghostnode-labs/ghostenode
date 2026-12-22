# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""Abgleich Webseite → mumble-server: Kanäle anlegen/umbenennen/verschieben, ACL setzen, Einstellungen, Sitzungen prüfen.

Der Server wird über einen Adapter angesprochen (iceglue.IceServer auf dem Server, FakeServer in den Tests):
  get_channels() → {id: ChannelInfo}           add_channel(name, parent) → id
  set_channel(ChannelInfo)                     get_acl(id) → (acls: [core.Acl], groups: [Name], inherit)
  set_acl(id, acls, groups, inherit)           get_conf(key) → str      set_conf(key, value)
  get_users() → [core.UserInfo]                kick(session, reason)          stop_listening(session) → [Kanal-IDs]
Nichts wird gelöscht: Kanäle, die die Webseite nicht mehr kennt, werden nur noch für gn_admin geöffnet (gesperrt).
"""
import logging
from collections import namedtuple

from . import core

log = logging.getLogger('gnauth')

ChannelInfo = namedtuple('ChannelInfo', 'id name parent description position')

# Webseiten-Einstellung → murmur-Konfigurationsschlüssel (Ice setConf; welche 1.5 sofort übernimmt: siehe ROOTSERVER.md)
CONF_KEYS = (('welcome', 'welcometext'), ('bandwidth', 'bandwidth'), ('max_users', 'users'))
MAX_CHANNELS = 5000


def _norm_acl(acls):
    return [(bool(a.apply_here), bool(a.apply_subs), a.group, int(a.allow), int(a.deny)) for a in acls]


class Reconciler:
    def __init__(self, server, core_, managed=None, fatal=None):
        self.s = server
        self.core = core_
        self.fatal = fatal or (lambda e: False)   # True = Verbindung zu murmur weg (Ice.LocalException) → ganzer Abgleich bricht ab
        self.managed = set(managed or ())       # Mumble-Kanal-IDs, die schon einmal von der Webseite kamen (Zustandsdatei)
        self.require = {}                       # Mumble-Kanal-ID → Pflicht-Gruppen (für die Sitzungsprüfung)
        self.known_groups = set()

    # ------------------------------------------------------------------ Kanäle
    def channels(self, data):
        """→ Liste {id, mumble_id} für op=map (nur Änderungen)."""
        chans = [c for c in (data.get('channels') or []) if isinstance(c, dict) and isinstance(c.get('id'), int)][:MAX_CHANNELS]
        byid = {c['id']: c for c in chans}
        server = dict(self.s.get_channels())
        claimed = {c.get('mumble_id') for c in chans if isinstance(c.get('mumble_id'), int) and c.get('mumble_id', -1) > 0 and c.get('mumble_id') in server}
        mapping, used, report, require = {}, set(), [], {}
        groups = set(['gn_user', 'gn_admin', 'gn_mod'])
        groups.update(g for g in (data.get('groups') or {}) if isinstance(g, str) and core.tk.GROUP_RX.match(g))
        for u in data.get('users') or []:                       # auch Gruppen, deren Kanal erst beim nächsten Abgleich kommt
            groups.update(core.tk.clean_groups(u.get('groups')) if isinstance(u, dict) else ())

        def depth(c, n=0):
            p = byid.get(c.get('parent') or 0)
            return n if p is None or n > 64 else depth(p, n + 1)

        for c in sorted(chans, key=lambda c: (depth(c), c.get('position') or 0, c['id'])):
            try:
                wid = c['id']
                pid = c.get('parent') or 0
                parent_m = 0 if pid == 0 else mapping.get(pid)
                if parent_m is None:
                    log.warning('Kanal %d: Elternkanal %d fehlt am Server – übersprungen', wid, pid)
                    continue
                name = str(c.get('server_name') or '')[:100] or 'Kanal-%d' % wid
                desc = '' if c.get('archived') else str(c.get('description') or '')[:2000]
                pos = c.get('position') if isinstance(c.get('position'), int) else 0
                mid = c.get('mumble_id')
                if not (isinstance(mid, int) and mid > 0 and mid in server and mid not in used):
                    mid = None
                    for sid, sc in server.items():   # übernehmen statt doppelt anlegen (z. B. wenn op=map beim letzten Mal scheiterte)
                        if sid > 0 and sc.parent == parent_m and sc.name == name and sid not in used and sid not in claimed:
                            mid = sid
                            break
                if mid is None:
                    if c.get('archived'):
                        if isinstance(c.get('mumble_id'), int) and c['mumble_id'] > 0:
                            report.append({'id': wid, 'mumble_id': -1})
                        continue                      # archivierte Kanäle werden nicht neu angelegt
                    mid = self.s.add_channel(name, parent_m)
                    server[mid] = ChannelInfo(mid, name, parent_m, '', 0)
                    log.info('Kanal angelegt: Webseite %d → Mumble %d', wid, mid)
                used.add(mid)
                mapping[wid] = mid
                cur = server[mid]
                want = ChannelInfo(mid, name, parent_m, desc, pos)
                if cur != want:
                    self.s.set_channel(want)
                    server[mid] = want
                spec = c.get('acl') if isinstance(c.get('acl'), dict) else {}
                acls = core.channel_acl(spec)
                groups.update(core.acl_groups(acls))
                self._acl(mid, acls)
                req = [g for g in (spec.get('require') or []) if isinstance(g, str) and core.tk.GROUP_RX.match(g)]
                if req:
                    require[mid] = req
                if mid != c.get('mumble_id'):
                    report.append({'id': wid, 'mumble_id': mid})
            except Exception as e:     # ein Kanal scheitert (z. B. Name abgelehnt) → übrige weiter; Verbindung weg → nach oben
                if self.fatal(e):
                    raise
                log.warning('Kanal %s: Abgleich fehlgeschlagen (%s) – übersprungen, bleibt gesperrt', c.get('id'), type(e).__name__)

        # Kanäle, die früher von der Webseite kamen, jetzt aber nicht mehr: sperren (nicht löschen – Admin entscheidet am Server)
        for mid in sorted(self.managed - used):
            if mid in server and mid > 0:
                self._acl(mid, core.lockdown_acl())
                require[mid] = ['gn_admin']
        self.managed = (self.managed & set(server)) | used
        self.require = require
        self.known_groups = groups
        self._acl(0, core.root_acl(), root_groups=sorted(groups))
        return report

    def _acl(self, cid, acls, root_groups=None):
        cur_acls, cur_groups, inherit = self.s.get_acl(cid)
        if root_groups is None:
            want_groups = list(cur_groups)                       # vorhandene Gruppen des Kanals behalten
        else:
            # Wurzel: alle gn_-Gruppen anlegen (Authenticator füllt sie je Sitzung). Gruppen vergangener Events fallen weg, sonst kämen mit jedem Event welche dazu
            want_groups = sorted({g for g in cur_groups if not g.startswith(core.EVENT_GROUP)} | set(root_groups))
        if not inherit and _norm_acl(cur_acls) == _norm_acl(acls) and set(cur_groups) == set(want_groups):
            return False
        self.s.set_acl(cid, acls, want_groups, False)
        log.info('ACL gesetzt: Kanal %d (%d Einträge)', cid, len(acls))
        return True

    # ------------------------------------------------------------------ Einstellungen
    def settings(self, data):
        srv = data.get('server') or {}
        changed = []
        for src, key in CONF_KEYS:
            v = srv.get(src)
            if v is None or isinstance(v, bool):
                continue
            v = str(v)[:5000]
            if self.s.get_conf(key) != v:
                self.s.set_conf(key, v)
                changed.append(key)
        if changed:
            log.info('Server-Einstellungen geändert: %s', ', '.join(changed))
        return changed

    # ------------------------------------------------------------------ Sitzungen
    def sessions(self, users=None):
        """Alle verbundenen Personen prüfen (gesperrt, Rechte weg, fremdes Programm, 18+-Kanal ohne gn_v18) → Liste gekickter Sitzungen."""
        kicked = []
        if users is None:
            users = self.s.get_users()
            self.core.observe(users)
            lost = self.core.unverifiable(users) if self.core.synced else ()
        else:
            lost = ()
        for u in users:
            why = self.core.check_user(u, self.require) or ('Bitte neu verbinden.' if u.userid in lost else None)
            if why:
                try:
                    self.s.kick(u.session, why)
                    kicked.append(u.session)
                    log.info('Sitzung %d (Mumble-ID %d) getrennt: %s', u.session, u.userid, why)
                except Exception as e:   # Sitzung schon weg o. Ä.
                    log.warning('Sitzung %d ließ sich nicht trennen (%s)', u.session, type(e).__name__)
                continue
            try:
                heard = self.s.stop_listening(u.session)
                if heard:
                    log.info('Sitzung %d: Mithören in %d Kanälen beendet', u.session, len(heard))
            except Exception as e:       # Sitzung schon weg o. Ä. – die Prüfung der übrigen läuft weiter
                log.warning('Sitzung %d: Mithören nicht prüfbar (%s)', u.session, type(e).__name__)
        return kicked

    def run(self, data, website=None):
        """Ein kompletter Abgleich. website.report_map(map) meldet neue Mumble-IDs zurück."""
        self.core.apply_sync(data)
        report = self.channels(data)
        self.settings(data)
        self.sessions()                                # vor der Rückmeldung: scheitert sie, werden Gesperrte trotzdem getrennt
        if report and website is not None:
            website.report_map(report)
        return report
