# SPDX-License-Identifier: AGPL-3.0-only
"""Anrufprotokoll: Zeit, GEKÜRZTE Nummer, Dauer, Ergebnis – sonst nichts (kein Ton, keine volle Nummer). Aufbewahrung 30 Tage (einstellbar)."""
import json
import os
import time


def mask_number(digits):
    """'491701234567' -> '+49 1xx…67'. Zu kurz/leer -> 'unbekannte Nummer'. Nationale Nummern (0…) gelten als deutsch (+49)."""
    d = ''.join(c for c in (digits or '') if c.isdigit())
    if d.startswith('00'):
        d = d[2:]
    elif d.startswith('0'):
        d = '49' + d[1:]
    if len(d) < 8:
        return 'unbekannte Nummer'
    return '+%s %sxx…%s' % (d[:2], d[2], d[-2:])


class CallLog:
    def __init__(self, path, days=30, clock=time.time):
        self.path, self.days, self.clock = path, max(1, int(days)), clock

    def _read(self):
        out = []
        try:
            with open(self.path, encoding='utf-8') as f:
                for line in f:
                    try:
                        e = json.loads(line)
                    except ValueError:
                        continue
                    if isinstance(e, dict) and isinstance(e.get('t'), (int, float)):
                        out.append(e)
        except OSError:
            pass
        return out

    def prune(self):
        """Einträge älter als die Aufbewahrungszeit entfernen (atomar)."""
        cut = self.clock() - self.days * 86400
        keep = [e for e in self._read() if e['t'] >= cut]
        tmp = self.path + '.tmp'
        try:
            with os.fdopen(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o640), "w", encoding="utf-8") as f:
                for e in keep:
                    f.write(json.dumps(e, ensure_ascii=False) + '\n')
            os.replace(tmp, self.path)
        except OSError:
            pass
        return len(keep)

    def add(self, masked, seconds, result):
        e = {'t': int(self.clock()), 'nummer': masked, 'dauer_s': int(seconds), 'ergebnis': result}
        try:
            fd = os.open(self.path, os.O_WRONLY | os.O_CREAT | os.O_APPEND, 0o640)
            with os.fdopen(fd, 'a', encoding='utf-8') as f:
                f.write(json.dumps(e, ensure_ascii=False) + '\n')
        except OSError:
            return False
        return True

    def last_24h(self):
        start = self.clock() - 86400
        return sum(1 for e in self._read() if e['t'] >= start and e.get('ergebnis') == 'ok')
