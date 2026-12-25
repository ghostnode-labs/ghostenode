#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-only
"""GhostNode: geschützte Downloads aus dem privaten Werkzeug-Repo holen (läuft als root; „ghostnode admindl“).

Eigene Umsetzung. Gelesen, nichts übernommen: GitHub REST API (Releases, Release-Assets), curl(1).

Aufruf:  ghostnode-admindl holen|status|check [--gruppe=NAME]

Grundsätze
  * Der GitHub-Schlüssel steht nur in ADL_TOKEN (0600 root). curl bekommt ihn als Konfiguration über die Standardeingabe – nie in argv,
    Protokoll, Webseite oder Datenbank. Weiterleitungen folgen wir selbst und ohne Schlüssel, nur per HTTPS zu bekannten GitHub-Rechnern.
  * Nur feste Tag- und Dateinamen-Muster, Größen- und Platzgrenze, Prüfsumme (GitHub „digest“ und SHA256SUMS.txt). Passt etwas nicht,
    bleibt der alte Stand dieser Reihe.
  * Neue Ausgabe erst vollständig in einen eigenen Ordner, dann liste.json atomar ersetzen, danach Altes löschen.

Überschreibbar (nur root, für Tests): ADL_DIR, ADL_TOKEN, ADL_EXTRA, ADL_API, ADL_HOSTS, ADL_MAX_FILE, ADL_MAX_TOTAL, ADL_RESERVE, ADL_CURL.
"""
import fcntl
import grp
import hashlib
import json
import os
import re
import resource
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.parse

DIR = os.environ.get('ADL_DIR', '/var/lib/ghostnode/admindl')
TOKEN_FILE = os.environ.get('ADL_TOKEN', '/etc/ghostnode/admindl.token')
EXTRA_FILE = os.environ.get('ADL_EXTRA', '/etc/ghostnode/admindl-extra.conf')
API = os.environ.get('ADL_API', 'https://api.github.com').rstrip('/')
# Weiterleitungen nur dorthin: exakter Rechnername, ein führender Punkt erlaubt Unterdomänen
HOSTS = os.environ.get('ADL_HOSTS', '.githubusercontent.com').split()
MAX_FILE = int(os.environ.get('ADL_MAX_FILE', str(600 * 1024 * 1024)))
MAX_TOTAL = int(os.environ.get('ADL_MAX_TOTAL', str(2048 * 1024 * 1024)))
RESERVE = int(os.environ.get('ADL_RESERVE', str(1024 * 1024 * 1024)))
CURL = os.environ.get('ADL_CURL', 'curl')
REPO = 'ghostnode-labs/admintools'
SUMS = 'SHA256SUMS.txt'
TOKEN_RE = re.compile(r'^(github_pat_[A-Za-z0-9_]{20,250}|gh[a-z]_[A-Za-z0-9]{20,250})$')
NAME_RE = re.compile(r'^(?!.*\.\.)[A-Za-z0-9][A-Za-z0-9._-]{0,120}$')

# (Reihe, Bereich, Tag-Vorsatz, Dateimuster) – {v} = Ausgabe, * = beliebig aus A–Z a–z 0–9 . _ -
ROWS = [
    ('windows', 'admin', 'admin-windows-v', ['GhostNode-Admin-Windows-{v}-Setup.exe', 'GhostNode-Admin-Windows-{v}-Portable.exe', SUMS]),
    ('android', 'admin', 'admin-v', ['GhostNode-Admin-{v}.apk']),
    ('wear', 'admin', 'admin-wear-v', ['GhostNode-Admin-Wear-{v}.apk']),
    ('edge', 'admin', 'edge-v', ['ghostnode.icuewidget', 'ghostnode-admin.icuewidget', 'GhostNode-Edge-Setup.exe',
                                 'Install-GhostEdgeRunner.bat', 'Install-GhostEdgeRunner.ps1', SUMS]),
    ('welt', 'admin', 'weltpanel-v', ['*.unitypackage']),
]


class Fail(Exception):
    """Verständliche Meldung ohne Geheimnisse und ohne Adressen mit Kennungen."""


def say(msg):
    print(msg, flush=True)


def extra_rows():
    """zusätzliche Reihen (Bereich „extra“) aus der Server-Datei: Kennung|Name|Beschreibung|Tag-Vorsatz|Muster,Muster"""
    out, bad = [], []
    try:
        with open(EXTRA_FILE, encoding='utf-8') as f:
            lines = f.read(65536).splitlines()
    except FileNotFoundError:
        return out, bad
    taken = {r[0] for r in ROWS}
    for n, line in enumerate(lines, 1):
        line = line.strip()
        if not line or line.startswith('#'):
            continue
        p = [x.strip() for x in line.split('|')]
        pats = [x.strip() for x in p[4].split(',') if x.strip()] if len(p) == 5 else []
        if (len(p) != 5 or not re.match(r'^[a-z0-9-]{1,32}$', p[0]) or p[0] in taken or not p[1]
                or not re.match(r'^[a-z0-9][a-z0-9-]{0,40}-v$', p[3]) or not pats
                or not all(re.match(r'^(?:[A-Za-z0-9._*-]|\{v\}){1,120}$', x) for x in pats)):
            bad.append(n)
            continue
        taken.add(p[0])
        out.append((p[0], 'extra', p[3], pats, p[1][:80], p[2][:300]))
    return out, bad


def matcher(pattern, version):
    rx = re.escape(pattern.replace('{v}', version)).replace(r'\*', '[A-Za-z0-9._-]*')
    return re.compile('^' + rx + '$')


def read_token():
    try:
        with open(TOKEN_FILE, encoding='ascii') as f:
            tok = f.read(400).strip()
    except FileNotFoundError:
        return None
    except (OSError, UnicodeDecodeError):
        raise Fail('Schlüssel-Datei nicht lesbar.')
    if not TOKEN_RE.match(tok):
        raise Fail('Der gespeicherte Schlüssel hat keine gültige Form – neu eintragen: ghostnode admindl schluessel')
    return tok


def curl(url, out, token=None, accept=None, limit=MAX_FILE, timeout=1800):
    """ein Abruf OHNE Folgen von Weiterleitungen → (HTTP-Code, Kopfzeilen)"""
    if any(c in url for c in '"\\\r\n \t'):
        raise Fail('Unerwartete Adresse.')
    conf = ['url = "%s"' % url, 'header = "User-Agent: ghostnode-admindl"']
    if accept:
        conf.append('header = "Accept: %s"' % accept)
    if token:
        conf.append('header = "Authorization: Bearer %s"' % token)
        conf.append('header = "X-GitHub-Api-Version: 2022-11-28"')
    hdr = out + '.kopf'
    argv = [CURL, '-q', '--silent', '--proto', '=https', '--tlsv1.2', '--connect-timeout', '30', '--max-time', str(timeout),
            '--speed-limit', '1024', '--speed-time', '120', '--max-filesize', str(limit), '--dump-header', hdr, '--output', out,
            '--write-out', '%{http_code}', '--config', '-']

    def cap():   # auch ohne Längenangabe des Servers nie mehr als erlaubt auf die Platte
        resource.setrlimit(resource.RLIMIT_FSIZE, (limit + 65536, limit + 65536))

    try:
        r = subprocess.run(argv, input='\n'.join(conf) + '\n', capture_output=True, text=True, preexec_fn=cap, timeout=timeout + 60)
        head = ''
        if os.path.exists(hdr):
            with open(hdr, encoding='latin-1') as f:
                head = f.read(65536)
    except subprocess.TimeoutExpired:
        raise Fail('Zeitüberschreitung beim Laden.')
    finally:
        if os.path.exists(hdr):
            os.unlink(hdr)
    if r.returncode in (63, -25, 153):
        raise Fail('Datei größer als erlaubt.')
    if r.returncode != 0:
        raise Fail('Verbindung abgebrochen oder nicht möglich (curl %d).' % r.returncode)
    try:
        code = int(r.stdout.strip()[-3:])
    except ValueError:
        raise Fail('Keine verwertbare Antwort.')
    return code, head


def denied(code):
    if code in (401, 403, 404):
        return 'GitHub verweigert den Zugriff (HTTP %d): Schlüssel abgelaufen, entzogen oder ohne „Contents: Read“ für %s – neu eintragen: ghostnode admindl schluessel' % (code, REPO)
    return 'GitHub antwortet mit HTTP %d.' % code


def releases(token, work):
    out = []
    for page in (1, 2, 3):
        f = os.path.join(work, 'r%d.json' % page)
        code, _ = curl('%s/repos/%s/releases?per_page=100&page=%d' % (API, REPO, page), f, token, 'application/vnd.github+json', 8 * 1024 * 1024, 120)
        if code != 200:
            raise Fail(denied(code))
        try:
            with open(f, encoding='utf-8') as h:
                data = json.load(h)
        except (ValueError, UnicodeDecodeError):
            raise Fail('Antwort von GitHub ist unvollständig oder kein JSON.')
        if not isinstance(data, list):
            raise Fail('Unerwartete Antwort von GitHub.')
        out += [x for x in data if isinstance(x, dict)]
        if len(data) < 100:
            break
    return out


def newest(rels, prefix):
    best = None
    rx = re.compile('^' + re.escape(prefix) + r'(\d{1,6}(?:\.\d{1,6}){0,3})$')
    for r in rels:
        m = rx.match(str(r.get('tag_name', '')))
        if not m or r.get('draft') is not False or r.get('prerelease') is not False:
            continue
        key = tuple(int(x) for x in m.group(1).split('.'))
        if best is None or key > best[0]:
            best = (key, m.group(1), r)
    return best


def pick_files(rel, version, patterns):
    rx = [matcher(p, version) for p in patterns]
    out, seen = [], set()
    for a in rel.get('assets') or []:
        if not isinstance(a, dict):
            continue
        name, size, aid = a.get('name'), a.get('size'), a.get('id')
        if not isinstance(name, str) or not NAME_RE.match(name) or name in seen or not any(x.match(name) for x in rx):
            continue   # fremde Namen bleiben liegen
        if not isinstance(size, int) or not isinstance(aid, int) or size <= 0 or aid <= 0:
            raise Fail('Unbrauchbare Angaben zu %s.' % name)
        if size > MAX_FILE:
            raise Fail('%s ist größer als erlaubt.' % name)
        d = a.get('digest')
        m = re.match(r'^sha256:([0-9a-f]{64})$', d) if isinstance(d, str) else None
        if d and not m:
            raise Fail('Unbekannte Prüfsumme bei %s.' % name)
        seen.add(name)
        out.append({'name': name, 'size': size, 'asset': aid, 'digest': m.group(1) if m else None})
    return sorted(out, key=lambda x: x['name'])


def redirect_target(head):
    loc = None
    for line in head.splitlines():
        if line.lower().startswith('location:'):
            loc = line[9:].strip()
    if not loc:
        raise Fail('Weiterleitung ohne Ziel.')
    u = urllib.parse.urlsplit(loc)
    host = (u.hostname or '').lower()
    ok = any(host == h or (h.startswith('.') and host.endswith(h)) for h in HOSTS)
    if u.scheme != 'https' or u.username or u.password or not ok:
        raise Fail('Weiterleitung zu einem unbekannten Rechner abgelehnt.')
    return loc


def fetch_asset(token, f, dest):
    code, head = curl('%s/repos/%s/releases/assets/%d' % (API, REPO, f['asset']), dest, token, 'application/octet-stream', f['size'])
    if code in (301, 302, 303, 307, 308):
        code, head = curl(redirect_target(head), dest, None, 'application/octet-stream', f['size'])
    if code != 200:
        raise Fail(denied(code) if code in (401, 403) else '%s: HTTP %d beim Laden.' % (f['name'], code))


def sha256(path):
    h = hashlib.sha256()
    with open(path, 'rb') as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b''):
            h.update(chunk)
    return h.hexdigest()


def read_sums(path):
    out = {}
    with open(path, encoding='utf-8', errors='replace') as fh:
        for line in fh.read(65536).lstrip('\ufeff').splitlines():
            m = re.match(r'^([0-9a-fA-F]{64})\s+\*?(?:\./)?(\S+)\s*$', line)
            if m:
                out[m.group(2)] = m.group(1).lower()
    return out


def load_list():
    try:
        with open(os.path.join(DIR, 'liste.json'), encoding='utf-8') as f:
            j = json.load(f)
        return {r['reihe']: r for r in j['reihen']}
    except (OSError, ValueError, KeyError, TypeError):
        return {}


def intact(entry, deep=False):
    try:
        for f in entry['dateien']:
            p = os.path.join(DIR, 'dateien', entry['ordner'], f['name'])
            if os.path.islink(p) or os.path.getsize(p) != f['size'] or (deep and sha256(p) != f['sha256']):
                return False
        return True
    except (OSError, KeyError, TypeError):
        return False


def share(path, gid, mode):
    if gid is not None:
        os.chown(path, -1, gid)
    os.chmod(path, mode)


def write_json(name, data, gid):
    fd, tmp = tempfile.mkstemp(prefix='.' + name + '.', dir=DIR)
    with os.fdopen(fd, 'w', encoding='utf-8') as f:
        json.dump(data, f, ensure_ascii=False, indent=1)
        f.flush()
        os.fsync(f.fileno())
    share(tmp, gid, 0o640)
    os.replace(tmp, os.path.join(DIR, name))


def build_row(token, row, ver, rel, files, gid):
    """eine Reihe vollständig in einen neuen Ordner laden und prüfen → Eintrag der Liste"""
    key, area = row[0], row[1]
    store = os.path.join(DIR, 'dateien')
    tmp = tempfile.mkdtemp(prefix='.neu-', dir=store)
    try:
        for f in files:
            dest = os.path.join(tmp, f['name'])
            fetch_asset(token, f, dest)
            if os.path.getsize(dest) != f['size']:
                raise Fail('%s ist unvollständig oder hat die falsche Größe.' % f['name'])
            f['sha256'] = sha256(dest)
            if f['digest'] and f['digest'] != f['sha256']:
                raise Fail('%s: Prüfsumme (GitHub) stimmt nicht.' % f['name'])
        sums = {}
        for f in files:
            if f['name'] == SUMS:
                sums = read_sums(os.path.join(tmp, SUMS))
                if not sums:
                    raise Fail('%s ist leer oder unlesbar.' % SUMS)
        for f in files:
            if f['name'] in sums and sums[f['name']] != f['sha256']:
                raise Fail('%s: Prüfsumme aus %s stimmt nicht.' % (f['name'], SUMS))
            if not f['digest'] and f['name'] not in sums:
                raise Fail('%s: ohne Prüfsumme – nicht übernommen.' % f['name'])
        for f in files:
            share(os.path.join(tmp, f['name']), gid, 0o640)
        folder = '%s-%s-%s' % (key, ver, secrets.token_hex(4))
        share(tmp, gid, 0o750)
        os.rename(tmp, os.path.join(store, folder))
    except BaseException:
        shutil.rmtree(tmp, ignore_errors=True)
        raise
    try:
        when = int(time.mktime(time.strptime(str(rel.get('published_at'))[:19], '%Y-%m-%dT%H:%M:%S')))
    except ValueError:
        when = 0
    entry = {'reihe': key, 'bereich': area, 'tag': rel['tag_name'], 'version': ver, 'datum': when, 'ordner': folder,
             'dateien': [{'id': hashlib.sha256(('%s|%s|%s|%s' % (key, rel['tag_name'], f['name'], f['sha256'])).encode()).hexdigest()[:24],
                          'name': f['name'], 'size': f['size'], 'sha256': f['sha256']} for f in files]}
    return entry


def fetch(gid):
    os.umask(0o077)
    os.makedirs(os.path.join(DIR, 'dateien'), exist_ok=True)
    for d in (DIR, os.path.join(DIR, 'dateien')):
        share(d, gid, 0o750)
    lock = open(os.path.join(DIR, '.sperre'), 'w')
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        say('Ein Abruf läuft schon.')
        return 0
    extras, bad = extra_rows()
    errors = ['Zeile %d der Zusatz-Datei ist ungültig.' % n for n in bad]
    old = load_list()
    store = os.path.join(DIR, 'dateien')
    for x in os.listdir(store):   # Reste abgebrochener Läufe (die Sperre ist unsere)
        if x.startswith('.neu-'):
            shutil.rmtree(os.path.join(store, x), ignore_errors=True)
    try:
        token = read_token()
        if token is None:
            say('Noch nicht eingerichtet – Schlüssel eintragen: ghostnode admindl schluessel')
            return 0
        with tempfile.TemporaryDirectory(prefix='.ab-', dir=DIR) as work:
            rels = releases(token, work)
    except Fail as e:
        write_json('status.json', {'stand': int(time.time()), 'ok': int(old_ok()), 'fehler': str(e)}, gid)
        say('Fehler: %s (vorhandene Dateien bleiben)' % e)
        return 1

    plan, total, new = [], 0, []
    for row in ROWS + extras:
        key, prefix, patterns = row[0], row[2], row[3]
        have = old.get(key)
        if have and (have.get('bereich') != row[1] or not intact(have)):
            have = None
        try:
            best = newest(rels, prefix)
            files = pick_files(best[2], best[1], patterns) if best else []
            if not [f for f in files if f['name'] != SUMS]:
                entry = have   # nichts (mehr) da: alten Stand behalten
            elif have and have.get('tag') == best[2]['tag_name'] and sorted((f['name'], f['size']) for f in have['dateien']) == [(f['name'], f['size']) for f in files] \
                    and all(f['digest'] in (None, h['sha256']) for f, h in zip(files, sorted(have['dateien'], key=lambda x: x['name']))):
                entry = have
            else:
                need = sum(f['size'] for f in files)
                if total + need > MAX_TOTAL:
                    raise Fail('Platzgrenze für alle Werkzeuge erreicht.')
                if shutil.disk_usage(store).free < need + RESERVE:
                    raise Fail('Zu wenig freier Platz auf dem Server.')
                entry = build_row(token, row, best[1], best[2], files, gid)
                new.append(key)
        except Fail as e:
            errors.append('%s: %s' % (key, e))
            entry = have
        if not entry:
            continue
        total += sum(f['size'] for f in entry['dateien'])
        if row[1] == 'extra':
            entry = dict(entry, name=row[4], desc=row[5])
        plan.append(entry)

    write_json('liste.json', {'format': 1, 'stand': int(time.time()), 'reihen': plan}, gid)
    used = {e['ordner'] for e in plan}
    for x in os.listdir(store):
        if x not in used:
            shutil.rmtree(os.path.join(store, x), ignore_errors=True)
    write_json('status.json', {'stand': int(time.time()), 'ok': int(time.time()) if not errors else int(old_ok()), 'fehler': ' · '.join(errors)[:600]}, gid)
    for e in errors:
        say('Fehler: %s (alter Stand bleibt)' % e)
    say('Stand: %d Reihe(n), neu geladen: %s' % (len(plan), ', '.join(new) if new else 'nichts'))
    return 1 if errors else 0


def old_ok():
    try:
        with open(os.path.join(DIR, 'status.json'), encoding='utf-8') as f:
            return int(json.load(f).get('ok', 0))
    except (OSError, ValueError, TypeError, AttributeError):
        return 0


def when(ts):
    return time.strftime('%d.%m.%Y %H:%M', time.localtime(ts)) if ts else 'noch nie'


def status(deep=False):
    print('Schlüssel:       %s' % ('eingetragen' if os.path.isfile(TOKEN_FILE) else 'fehlt – ghostnode admindl schluessel'))
    try:
        with open(os.path.join(DIR, 'status.json'), encoding='utf-8') as f:
            s = json.load(f)
    except (OSError, ValueError):
        s = {}
    print('Letzter Abruf:   %s' % when(s.get('stand', 0)))
    print('Ohne Fehler:     %s' % when(s.get('ok', 0)))
    if s.get('fehler'):
        print('Meldung:         %s' % s['fehler'])
    rc = 1 if s.get('fehler') else 0
    for e in load_list().values():
        good = intact(e, deep)
        size = sum(f.get('size', 0) for f in e.get('dateien', []))
        print('  %-10s v%-10s %d Datei(en), %.1f MB%s' % (e.get('reihe'), e.get('version'), len(e.get('dateien', [])), size / 1048576,
                                                       '' if good else '  BESCHÄDIGT – ghostnode admindl holen'))
        rc = rc or (0 if good else 1)
    _, bad = extra_rows()
    for n in bad:
        print('Zusatz-Datei:    Zeile %d ungültig' % n)
        rc = 1
    return rc


def main(argv):
    cmd = argv[0] if argv else 'status'
    group = next((a.split('=', 1)[1] for a in argv[1:] if a.startswith('--gruppe=')), 'ghostnode')
    try:
        gid = grp.getgrnam(group).gr_gid
    except KeyError:
        gid = None
    if cmd == 'holen':
        return fetch(gid)
    if cmd in ('status', 'check'):
        return status(cmd == 'check')
    say('Aufruf: ghostnode-admindl holen|status|check [--gruppe=NAME]')
    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
