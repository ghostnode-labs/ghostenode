#!/usr/bin/python3
# erzeugt von ghostnode-root.sh (ghostnode motd) – GhostNode-Anmeldebild: /etc/update-motd.d/05-ghostnode (root:root 0755), läuft bei
# jeder SSH-Anmeldung über pam_motd als root. Eigene Umsetzung.
# Regeln: nur lesen (Dateien unter /etc, /var, /proc und „systemctl is-active“); KEIN Netz, kein PHP, keine Datenbank, keine Geheimnisse –
# Zugangsdaten werden nie gelesen. Alles Teilweise Fehlende wird ausgelassen. Jeder Abschnitt ist einzeln abgesichert, Gesamtlaufzeit
# höchstens 5 s (Alarm), Ausgabe immer, Ende immer mit Code 0 – eine Anmeldung scheitert nie an diesem Skript.
# Farben (Cyan/Gold) standardmäßig an, aus mit NO_COLOR oder MOTD_FARBE='0' in motd.conf; „ghostnode motd vorschau“ entfernt sie, wenn stdout kein Terminal ist.
# Aufruf zum Testen/Vorschau: ghostnode-motd [--base ORDNER] [--systemctl PROGRAMM] [--now SEKUNDEN] [--disk GESAMT:FREI] [--farbe an|aus]
#   --base      alle absoluten Pfade (/etc, /var, /proc, /run) liegen unter diesem Ordner (nur Tests; nie aus der Umgebung gelesen)
import datetime, json, os, re, signal, subprocess, sys, time

ARGS = {'base': '', 'systemctl': '', 'now': '', 'disk': '', 'farbe': ''}
_a = sys.argv[1:]
while _a:
    _k = _a.pop(0)
    if _k.startswith('--') and _k[2:] in ARGS and _a: ARGS[_k[2:]] = _a.pop(0)
BASE = ARGS['base'].rstrip('/')
def P(p): return BASE + p
NOW = int(ARGS['now']) if ARGS['now'].isdigit() else int(time.time())
CONF = P('/etc/ghostnode'); STATE = P('/var/lib/ghostnode')

def _iso(s): return int(datetime.datetime.fromisoformat(str(s)).timestamp())   # ISO-8601 mit Zeitzone → Sekunden
def clean(s, n=80):   # nur druckbare Zeichen aus Dateien übernehmen (kein Escape-Müll aus fremden Dateien)
    return ''.join(ch for ch in str(s) if ch.isprintable())[:n]
def read(path, n=65536):
    try:
        with open(path, 'r', encoding='utf-8', errors='replace') as f: return f.read(n)
    except Exception: return ''
def root_owned(path):
    try: return os.stat(path).st_uid in (0, os.geteuid())   # root (im Betrieb läuft das Programm als root)
    except Exception: return False
def age(path):
    try: return NOW - int(os.path.getmtime(path))
    except Exception: return None
def jload(path, max_age):   # JSON nur, wenn root-eigen und nicht zu alt
    try:
        a = age(path)
        if a is None or a > max_age or not root_owned(path): return None
        d = json.loads(read(path, 4 * 1024 * 1024))
        return d if isinstance(d, dict) else None
    except Exception: return None
def fmt_time(t, short=False): return time.strftime('%d.%m. %H:%M' if short else '%d.%m.%Y %H:%M', time.localtime(t))
def fmt_age(s):
    if s < 3600: return '%d min' % max(1, s // 60)
    if s < 172800: return '%d h' % (s // 3600)
    return '%d Tage' % (s // 86400)
def gb(b): return ('%.1f' % (b / 1073741824.0)).replace('.', ',')
def size_h(b):
    if b >= 1073741824: return gb(b) + ' GB'
    return '%d MB' % max(1, int(b / 1048576)) if b >= 1048576 else '%d KB' % max(1, int(b / 1024))

def use_color():
    # Standard AN (auch über pam_motd, wo stdout eine Pipe ist – SSH-Terminals stellen ANSI-Farben dar); AUS mit NO_COLOR, TERM=dumb,
    # MOTD_FARBE='0' in /etc/ghostnode/motd.conf („ghostnode motd farbe aus“) oder --farbe aus; --farbe an erzwingt sie.
    if ARGS['farbe'] == 'aus' or os.environ.get('NO_COLOR') or os.environ.get('TERM') == 'dumb': return False
    if ARGS['farbe'] == 'an': return True
    p = P('/etc/ghostnode/motd.conf')
    try:
        if root_owned(p) and re.search(r"^MOTD_FARBE='?0'?\s*$", read(p, 2000), re.M): return False
    except Exception: pass
    return True
if use_color(): C_ACC, C_GOLD, C_OK, C_BAD, C_DIM, C_OFF = '\033[1;36m', '\033[1;33m', '\033[32m', '\033[31m', '\033[2m', '\033[0m'
else: C_ACC = C_GOLD = C_OK = C_BAD = C_DIM = C_OFF = ''

lines_head, banners, body = [], [], []
status = None
LATE = []
def section(fn):
    if LATE: return   # Zeit abgelaufen: die übrigen Abschnitte entfallen, bisherige Ausgabe bleibt
    try: fn()
    except Exception: pass
def _alarm(*_): LATE.append(1); raise TimeoutError('zu langsam')
try: signal.signal(signal.SIGALRM, _alarm); signal.alarm(5)
except Exception: pass

def conf_kv(path, key):
    for l in read(path).splitlines():
        m = re.match(r"^%s='?([^'\n]*)'?\s*$" % re.escape(key), l.strip())
        if m: return m.group(1)
    return ''

def load_status():
    global status
    status = jload(STATE + '/status.json', 900)
section(load_status)

# ---- 1. Kopf
def head():
    host = clean((status or {}).get('host', '')) or clean(read(P('/etc/hostname')).strip(), 60) or 'server'
    dom = clean(conf_kv(CONF + '/setup.conf', 'DOMAIN'), 60) or clean((status or {}).get('domain', ''), 60)
    lines_head.append('%s GhostNode%s · %s%s' % (C_ACC, C_OFF, host, (' · ' + C_GOLD + dom + C_OFF) if dom else ''))
    v = ((status or {}).get('versions') or {}).get('webseite') or {}
    h = clean(v.get('hash', ''), 12); d = ''
    try: d = fmt_time(_iso(v.get('date', '')))
    except Exception: d = ''
    if not h:   # Rückfall: nur die Datei .git/HEAD lesen (kein git-Aufruf: ein manipuliertes Repository könnte als root etwas auslösen)
        web = conf_kv(CONF + '/setup.conf', 'WEB_DIR') or '/var/www/ghostnode'
        if re.fullmatch(r'/[A-Za-z0-9_./-]{1,100}', web):
            hd = read(P(web) + '/.git/HEAD', 300).strip()
            m = re.fullmatch(r'ref: (refs/[A-Za-z0-9_./-]{1,100})', hd)
            if m: hd = read(P(web) + '/.git/' + m.group(1), 100).strip()
            if re.fullmatch(r'[0-9a-f]{40}', hd): h = hd[:7]
    if h: lines_head.append(' Webseite %s%s' % (h, (' · ' + d) if d else ''))
section(head)

# ---- 2. Warnungen
def warns():
    sf = jload(STATE + '/safety.json', 1800) or {}
    if sf.get('panik'): banners.append('Not-Aus (Panik) der Webseite ist AN')
    if sf.get('wartung'): banners.append('Wartungsmodus der Webseite ist AN')
    if os.path.exists(CONF + '/update-sperre'): banners.append('Update-Freigabe gesperrt (nach Not-Aus) – aufheben: ghostnode freigabe sperre aus')
section(warns)

backup_info = {}
def backups():
    d = P('/var/backups/ghostnode'); files = []
    try:
        for n in os.listdir(d):
            if re.fullmatch(r'ghostnode-[0-9A-Za-z_.-]+\.tar(\.age)?', n):
                st = os.stat(d + '/' + n)
                files.append((int(st.st_mtime), st.st_size, n))
    except Exception: pass
    files.sort(reverse=True)
    rc = None; t_rc = None
    m = re.fullmatch(r'(\d+) (\d+)', read(STATE + '/cron-backup.status', 100).strip())
    if m: t_rc, rc = int(m.group(1)), int(m.group(2))
    have = bool(files) or os.path.isdir(d) or t_rc is not None
    if not have: return
    if files: backup_info.update(time=files[0][0], size=files[0][1])
    if rc not in (None, 0):
        banners.append('Letztes Backup %s (Code %d, %s)' % ('unvollständig' if rc in (3, 4) else 'fehlgeschlagen', rc, fmt_time(t_rc, True)))
    last = max([x for x in (files[0][0] if files else None, t_rc if rc == 0 else None) if x] or [0])
    if last == 0: banners.append('Noch kein Backup gefunden')
    elif NOW - last > 26 * 3600: banners.append('Letztes Backup ist %s alt (%s)' % (fmt_age(NOW - last), fmt_time(last, True)))
section(backups)

def disk():
    if ARGS['disk']:
        tot, free = [int(x) for x in ARGS['disk'].split(':')]; used = tot - free
    else:
        sv = os.statvfs(P('/')); tot, free = sv.f_blocks * sv.f_frsize, sv.f_bavail * sv.f_frsize; used = tot - sv.f_bfree * sv.f_frsize
    pct = int(round(100.0 * used / max(1, used + free)))
    disk.pct = pct; disk.tot = tot
    if pct > 85: banners.append('Platte / ist zu %d %% voll' % pct)
disk.pct = None; disk.tot = 0
section(disk)
def reboot():
    if os.path.exists(P('/var/run/reboot-required')) or os.path.exists(P('/run/reboot-required')): banners.append('Neustart nötig (reboot-required)')
section(reboot)

# ---- 3. Dienste (systemctl is-active, nie Netz)
SERV = [('nginx', ['nginx.service']), ('apache2', ['apache2.service']), ('php-fpm', ['php*-fpm.service']), ('mariadb', ['mariadb.service', 'mysql.service']),
        ('bot', ['ghostnode-bot.service']), ('live', ['ghostnode-live.service']), ('hyperate', ['ghostnode-hr.service']),
        ('mastodon', ['ghostnode-mastodon.service']), ('mailcow', ['ghostnode-mailcow.service']), ('wings', ['pelican-wings.service']),
        ('mumble', ['mumble-server.service'])]
def systemctl_path():
    if ARGS['systemctl']: return ARGS['systemctl']
    for p in ('/usr/bin/systemctl', '/bin/systemctl'):
        if os.access(p, os.X_OK): return p
    return ''
def run(cmd, t=2):
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=t, stdin=subprocess.DEVNULL, env={'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C'})
        return r.returncode, r.stdout
    except Exception: return 1, ''
def services():
    items = []   # (label, ok)
    sc = systemctl_path()
    if sc:
        rc, o = run([sc, 'list-unit-files', '--type=service', '--no-legend', '--no-pager'])
        known = {l.split()[0] for l in o.splitlines() if l.split()}
        pick = []
        for label, pats in SERV:
            for pat in pats:
                rx = re.compile(re.escape(pat).replace(r'\*', '[0-9.]+'))
                us = sorted(u for u in known if rx.fullmatch(u))
                if us: pick.append((label, us[-1])); break
        if pick:
            rc, o = run([sc, 'is-active', '--'] + [u for _, u in pick])
            st = o.split('\n')
            for i, (label, u) in enumerate(pick): items.append((label, i < len(st) and st[i].strip() == 'active'))
    elif status and isinstance(status.get('services'), list):   # Rückfall: Zwischenspeicher des Agents
        names = {'ghostnode-bot': 'bot', 'ghostnode-live': 'live', 'ghostnode-hr': 'hyperate', 'ghostnode-mastodon': 'mastodon', 'pelican-wings': 'wings', 'mumble-server': 'mumble'}
        for s in status['services']:
            n = clean(s.get('name', ''), 30)
            if n in ('nginx', 'apache2', 'php-fpm', 'mariadb') or n in names: items.append((names.get(n, n), bool(s.get('active'))))
    # Mastodon: Container aus dem Zwischenspeicher des Agents (kein Docker-Aufruf)
    ct = ((status or {}).get('mastodon') or {}).get('containers')
    out = []
    for label, ok in items:
        extra = ''
        if label == 'mastodon' and isinstance(ct, dict) and ct:
            up = sum(1 for v in ct.values() if v)
            if up < len(ct): ok = False; extra = ' %d/%d' % (up, len(ct))
        out.append('%s%s %s%s' % ((C_OK + '✔' if ok else C_BAD + '✖'), C_OFF, label, extra))
    if not out: return
    cur = ' Dienste'; pad = ' ' * 9
    rows = []
    for o in out:
        vis = re.sub(r'\033\[[0-9;]*m', '', cur + '  ' + o)
        if len(vis) > 78: rows.append(cur); cur = pad + o
        else: cur += '  ' + o
    rows.append(cur)
    body.extend(rows)
section(services)

# ---- 4. Last, RAM, Platte, Laufzeit, Updates
def sysinfo():
    parts = []
    la = read(P('/proc/loadavg'), 100).split()[:3]
    if len(la) == 3: parts.append('Last ' + ' '.join(la))
    mem = {}
    for l in read(P('/proc/meminfo'), 8192).splitlines():
        k, _, v = l.partition(':')
        if v.split(): mem[k] = int(v.split()[0]) * 1024
    if mem.get('MemTotal'):
        used = mem['MemTotal'] - mem.get('MemAvailable', 0)
        parts.append('RAM %s/%s GB' % (gb(used), gb(mem['MemTotal'])))
    if disk.pct is not None: parts.append('Platte / %d %%' % disk.pct)
    up = read(P('/proc/uptime'), 100).split()
    if up:
        s = int(float(up[0])); d, h = s // 86400, (s % 86400) // 3600
        parts.append('Laufzeit %s' % ('%d Tage %d h' % (d, h) if d else '%d h %d min' % (h, (s % 3600) // 60)))
    if parts: body.append(' ' + ' · '.join(parts))
section(sysinfo)

def updates():
    txt = read(P('/var/lib/update-notifier/updates-available'), 2000); nums = []
    for l in txt.splitlines():
        m = re.search(r'\d+', l)
        if m: nums.append(int(m.group()))
    tot = nums[0] if nums else None; sec = nums[1] if len(nums) > 1 else 0
    if tot is None and status and isinstance(status.get('apt_upgradable'), int) and status['apt_upgradable'] >= 0: tot, sec = status['apt_upgradable'], None
    if tot is None: return
    if tot == 0: body.append(' Updates: alles aktuell'); return
    s = ' Updates: %d offen' % tot
    if sec: s += ' (%s%d Sicherheit%s)' % (C_GOLD, sec, C_OFF)
    body.append(s + ' · ghostnode update')
section(updates)

def misc():
    parts = []
    if backup_info: parts.append('Backup %s · %s' % (fmt_time(backup_info['time'], True), size_h(backup_info['size'])))
    f2b = (status or {}).get('f2b')
    if isinstance(f2b, list) and f2b:
        parts.append('fail2ban %d gesperrt' % sum(len(j.get('banned') or []) for j in f2b if isinstance(j, dict)))
    try:
        n = len([x for x in os.listdir(STATE + '/requests') if x.endswith('.json')])
        if n: parts.append('%d Aufträge offen' % n)
    except Exception: pass
    if parts: body.append(' ' + ' · '.join(parts))
section(misc)

# ---- 6. Schnellbefehle (nur Befehle, die es im Root-Script gibt)
def quick():
    cmds = ['check', 'update', 'backup', 'bericht']
    mst = os.path.exists(CONF + '/mastodon.conf') or bool(((status or {}).get('mastodon') or {}).get('installed'))
    s = ' · '.join(cmds + (['mastodon status'] if mst else []) + ['hilfe'])
    body.append('')
    body.append(' %sSchnellbefehle%s  ghostnode %s' % (C_GOLD, C_OFF, s))
section(quick)

def emit():
    out = list(lines_head)
    if banners: out.append(''); out.extend(' %s⚠ %s%s' % (C_GOLD, b, C_OFF) for b in banners)
    out.append(''); out.extend(body)
    out = [l.rstrip() for l in out]
    sys.stdout.write('\n'.join(out) + '\n'); sys.stdout.flush()
try: emit()
except BaseException: pass
try: signal.alarm(0)
except Exception: pass
sys.exit(0)
