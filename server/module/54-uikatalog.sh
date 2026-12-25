# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-uikatalog: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-uikatalog (Windows-App „GhostNode Admin“: Befehlskatalog, Zustand und Protokolle als JSON/Text über SSH – Tests: tools/tests/uikatalog_root_test.sh)
#   ghostnode ui-katalog            JSON (v:1): Gruppen + jeder Befehl, den die App anbietet (argv-Vorlage, Parameter mit Typ/Muster, Flags)
#   ghostnode ui-status             JSON: Rechner, Laufzeit, Last, RAM/Platte, Dienste mit Zustand, letztes Backup, Neustart nötig, Panik/Wartung
#   ghostnode logs DIENST [--zeilen=N]   letzte Zeilen aus journalctl – nur Dienste, die dieses Script verwaltet; Geheimnisse geschwärzt
# Läuft vor load_conf (wie der Wächter), damit die App auch den Zweitserver ohne GhostNode-Installation lesen kann; liest
# /etc/ghostnode/setup.conf nur, legt nichts an und ändert nichts. Flags im Katalog: gefahr = Bestätigung in der App (Wort eintippen),
# superuser = auf der Webseite nur RootAdmins (SUPERUSER_ONLY/su_only im Agent), geheim = verdeckte Eingabe oder Geheimnis in der Ausgabe,
# terminal = fragt selbst nach (TTY nötig) – beides öffnet die App in einem echten Terminal (ssh -t), nie mitgeschnitten.
UI_KATALOG_V=1
# Dienste, die dieses Script einrichtet (Kandidaten – angezeigt werden nur vorhandene); php*-fpm je nach PHP-Version
UI_UNITS="nginx apache2 php8.1-fpm php8.2-fpm php8.3-fpm php8.4-fpm php8.5-fpm mariadb ghostnode-live ghostnode-bot ghostnode-hr ghostnode-lavalink coturn mumble-server ghostnode-mumble-auth vsftpd cron fail2ban ufw ssh postfix rspamd dovecot clamav-daemon knot docker pelican-queue pelican-wings ghostnode-mastodon ghostnode-nextcloud ghostnode-nextcloud-cron.timer ghostnode-mailcow ghostnode-socialapi ghostnode-mcp ghostnode-speicher ghostnode-docker-fw ghostnode-waechter.timer ghostnode-db-notroot-off.timer"
ui_script_info() {   # → „VERSION COMMIT“ (Commit leer, wenn kein Git-Checkout)
    local d c=''; d=$(dirname "$(readlink -f "$0")")
    c=$(git -c safe.directory="$(dirname "$d")" -C "$d" rev-parse --short=12 HEAD 2>/dev/null) || c=''
    [[ "$c" =~ ^[0-9a-f]{7,40}$ ]] || c=''
    printf '%s %s' "${SCRIPT_VERSION:-0}" "$c"
}
ui_units() {   # vorhandene verwaltete Dienste, je Zeile „NAME|aktiv-Zustand|Unterzustand“ (ein systemctl-Aufruf)
    local u list=() raw=''
    for u in $UI_UNITS; do case "$u" in *.timer|*.service) list+=("$u") ;; *) list+=("$u.service") ;; esac; done
    command -v systemctl >/dev/null 2>&1 || return 0
    raw=$(systemctl show -p Id -p LoadState -p ActiveState -p SubState -- "${list[@]}" 2>/dev/null) || true
    [ -n "$raw" ] || return 0
    printf '%s\n' "$raw" | awk -F= '
        /^Id=/ {id=$2} /^LoadState=/ {ls=$2} /^ActiveState=/ {as=$2} /^SubState=/ {ss=$2}
        /^$/ { if (id != "" && ls == "loaded") { sub(/\.service$/, "", id); print id "|" as "|" ss }; id=""; ls=""; as=""; ss="" }
        END { if (id != "" && ls == "loaded") { sub(/\.service$/, "", id); print id "|" as "|" ss } }'
}
ui_web_flags() {   # Panik + Wartung der Webseite als JSON (leer, wenn hier keine Webseite läuft) – nur lesen, 10 s Höchstzeit
    local conf=${GN_UI_CONF:-$CONF} web='' role=''
    [ -r "$conf" ] || return 0
    web=$(sed -n "s/^WEB_DIR='\([^']*\)'$/\1/p" "$conf" | head -1); role=$(sed -n "s/^ROLE='\([^']*\)'$/\1/p" "$conf" | head -1)
    [ "$role" = dienste ] && return 0
    web=${web:-/var/www/ghostnode}
    [ -f "$web/inc/core/common.php" ] && command -v php >/dev/null 2>&1 || return 0
    # shellcheck disable=SC2016   # PHP-Code, keine Shell-Variablen
    GN_UI_WEB=$web runuser -u "${APP_USER:-ghostnode}" -- timeout 10 php -d display_errors=0 -r '
        chdir(getenv("GN_UI_WEB")); $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        require_once "inc/core/common.php"; require_once "inc/core/site.php";
        echo json_encode(["panik" => setting("discord_nsfw_off", "") === "1", "wartung" => setting("maintenance", "0") === "1"]);' 2>/dev/null | head -c 200 || true
}
ui_status() {   # ghostnode ui-status → JSON
    local info units flags
    info=$(ui_script_info); units=$(ui_units); flags=$(ui_web_flags)
    GN_UI_INFO=$info GN_UI_UNITS=$units GN_UI_FLAGS=$flags GN_UI_CONFFILE=${GN_UI_CONF:-$CONF} GN_UI_WA=${WA_CONF:-/etc/ghostnode/waechter.conf} python3 -I - <<'PY'
import json, os, socket, time, glob
E = os.environ.get
proc = E('GN_UI_PROC', '/proc')
def rd(p, d=''):
    try:
        with open(p, encoding='utf-8', errors='replace') as f: return f.read()
    except OSError: return d
out = {'v': 1, 'zeit': int(time.time())}
ver, _, commit = (E('GN_UI_INFO', '') + ' ').partition(' ')
out['script'] = {'version': ver, 'commit': commit.strip() or None}
out['rechner'] = (E('GN_UI_HOSTNAME') or socket.gethostname())[:120]
try: out['laufzeit_s'] = int(float(rd(proc + '/uptime', '0').split()[0]))
except (ValueError, IndexError): out['laufzeit_s'] = None
try: out['last'] = [float(x) for x in rd(proc + '/loadavg').split()[:3]]
except ValueError: out['last'] = None
out['kerne'] = os.cpu_count()
mi = {}
for line in rd(proc + '/meminfo').splitlines():
    k, _, v = line.partition(':')
    try: mi[k.strip()] = int(v.split()[0]) * 1024
    except (ValueError, IndexError): pass
out['ram'] = {'gesamt': mi.get('MemTotal'), 'frei': mi.get('MemAvailable'), 'swap_gesamt': mi.get('SwapTotal'), 'swap_frei': mi.get('SwapFree')}
disks = []
for label, p in (('System', '/'), ('Backups', E('GN_UI_BACKUP_DIR', '/var/backups/ghostnode'))):
    try: s = os.statvfs(p)
    except OSError: continue
    disks.append({'name': label, 'pfad': p, 'gesamt': s.f_blocks * s.f_frsize, 'frei': s.f_bavail * s.f_frsize})
out['platten'] = disks
out['dienste'] = []
for line in E('GN_UI_UNITS', '').splitlines():
    p = line.split('|')
    if len(p) == 3 and p[0]: out['dienste'].append({'name': p[0], 'zustand': p[1], 'detail': p[2]})
bd = E('GN_UI_BACKUP_DIR', '/var/backups/ghostnode')
files = [f for f in glob.glob(os.path.join(bd, 'ghostnode-*')) if os.path.isfile(f)]
files.sort(key=lambda f: os.path.getmtime(f), reverse=True)
out['backup'] = {'anzahl': len(files), 'letztes': None}
if files:
    st = os.stat(files[0]); out['backup']['letztes'] = {'datei': os.path.basename(files[0]), 'zeit': int(st.st_mtime), 'groesse': st.st_size}
rr = E('GN_UI_REBOOT_FILE', '/var/run/reboot-required')
out['neustart_noetig'] = os.path.exists(rr)
pk = [x for x in rd(rr + '.pkgs').split() if x][:50]
out['neustart_pakete'] = pk
conf = E('GN_UI_CONFFILE', '')
c = {}
for line in rd(conf).splitlines():
    k, eq, v = line.partition('=')
    if eq and k in ('ROLE', 'DOMAIN', 'AUTO_UPDATE'): c[k] = v.strip().strip("'")
out['eingerichtet'] = bool(conf) and os.path.isfile(conf)
out['rolle'] = c.get('ROLE') or None
out['domain'] = c.get('DOMAIN') or None
out['auto_update'] = c.get('AUTO_UPDATE') == '1' if 'AUTO_UPDATE' in c else None
out['waechter'] = os.path.isfile(E('GN_UI_WA', ''))
fl = {}
try: fl = json.loads(E('GN_UI_FLAGS', '') or '{}')
except ValueError: fl = {}
out['panik'] = fl.get('panik') if isinstance(fl.get('panik'), bool) else None
out['wartung'] = fl.get('wartung') if isinstance(fl.get('wartung'), bool) else None
print(json.dumps(out, ensure_ascii=False, sort_keys=True))
PY
}
ui_logs() {   # ghostnode logs DIENST [--zeilen=N]
    local unit='' n=100 a u found=0
    for a in "$@"; do
        case "$a" in
            --zeilen=*|--lines=*) n=${a#*=} ;;
            -*) die "Unbekannte Option: $a (ghostnode logs DIENST [--zeilen=N])" ;;
            *) [ -z "$unit" ] || die "Nur ein Dienst – Aufruf: ghostnode logs DIENST [--zeilen=N]"; unit=$a ;;
        esac
    done
    [[ "$n" =~ ^[0-9]{1,4}$ ]] && [ "$n" -ge 1 ] && [ "$n" -le 2000 ] || die "--zeilen: 1 bis 2000"
    if [ -z "$unit" ]; then echo "  Dienste mit Protokoll (ghostnode logs DIENST [--zeilen=N]):"; ui_units | cut -d'|' -f1 | sed 's/^/    /'; return 0; fi
    [[ "$unit" =~ ^[a-z0-9][a-z0-9@._-]{0,63}$ ]] || die "Ungültiger Dienstname."
    while IFS='|' read -r u _; do [ "$u" = "$unit" ] && found=1; done < <(ui_units)
    [ "$found" = 1 ] || die "„$unit“ ist kein von ghostnode verwalteter Dienst auf diesem Server (Liste: ghostnode logs)."
    case "$unit" in *.timer|*.service) ;; *) unit=$unit.service ;; esac
    journalctl -u "$unit" -n "$n" --no-pager -o short-iso 2>&1 \
        | sed -E -e "s/(pass(wor[dt])?|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig" \
                 -e "s/((bearer|basic|bot) +)[A-Za-z0-9._~+\/=-]{8,}/\1•••/Ig" || true
}
ui_katalog() {   # ghostnode ui-katalog → JSON (Quelle der Formulare in der Windows-App)
    local info; info=$(ui_script_info)
    GN_UI_INFO=$info GN_UI_SA="$(sa_source_ids 2>/dev/null || true)" GN_UI_VER="${VER_TOOLS[*]:-}" GN_UI_V=$UI_KATALOG_V python3 -I - <<'PY'
import json, os
E = os.environ.get
SA = [s for s in (E('GN_UI_SA') or '').split() if s]
VER = [s for s in (E('GN_UI_VER') or '').split() if s]
GRUPPEN = [
    ('system', 'System', 'Prüfen, Bericht, geplante Aufgaben, Updates der Webseite und des Bots'),
    ('backup', 'Updates & Backups', 'Server-Backup, Aufbewahrung, Werkzeug-Versionen'),
    ('speicher', 'Speicher & Cloud', 'Cloud-Kopie der Backups und Zusatzspeicher (Storage Box)'),
    ('dns', 'DNS', 'Eigene Nameserver (Knot): Zonen, Einträge, DNSSEC, Sekundär'),
    ('mail', 'Mail', 'Postfach, öffentlicher Mailserver, Mail-Programme, Webmail, Mailcow'),
    ('superuser', 'RootAdmin & Freigaben', 'RootAdmin, Server-Code, Freigabe-Geräte, Admin-Geräte, Notfall-Zugang'),
    ('sicherheit', 'Sicherheit, Firewall & SSH', 'SSH-Schlüssel, Passwort-Anmeldung, Ports'),
    ('socialapi', 'GhostSocial API & MCP', 'GhostSocial API (Zwischenspeicher) und MCP-Server'),
    ('pelican', 'Pelican', 'Gameserver-Panel (Pelican + Wings)'),
    ('mastodon', 'Mastodon', 'Mastodon, Profilbilder, Bann-Abgleich'),
    ('dokumente', 'GhostPad (CryptPad)', 'Verschlüsselte Dokumente (cdocs.<domain>): Zustand, Look, Speicher, Office, Anmeldung'),
    ('nextcloud', 'Nextcloud', 'Dateien, Kalender und Kontakte auf cloud.<domain>: Zustand, Update, Anmeldung, externer Speicher'),
    ('module', 'Webseiten-Module', 'Instagram-Brücke, F-Droid-Paketquelle, Sylvan Club'),
    ('pma', 'Datenbank (pma)', 'phpMyAdmin und Datenbank-Umschaltung'),
    ('waechter', 'Wächter', 'Externer Wächter auf einem Zweitserver'),
    ('einstellungen', 'Einstellungen & Schlüssel', 'Schlüssel, Zertifikate, Musik-Anmeldung, eigene Skripte'),
    ('dienste', 'Dienste & Protokolle', 'Protokolle der verwalteten Dienste'),
]
# Parameter-Typen: domain | ip4 | ip6 | name | enum(werte) | int(min,max) | text(muster) | unit (aus ui-status → dienste)
RX_NAME = r'^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$'
RX_USER = r'^@?[A-Za-z0-9_][A-Za-z0-9_.-]{1,31}$'
def P(name, typ, pflicht=True, hilfe='', **x):
    d = {'name': name, 'typ': typ, 'pflicht': pflicht, 'hilfe': hilfe}
    if typ == 'name': d.setdefault('muster', RX_NAME)
    d.update(x); return d
def ENUM(name, werte, pflicht=True, hilfe='', **x): return P(name, 'enum', pflicht, hilfe, werte=list(werte), **x)
def INT(name, lo, hi, pflicht=True, hilfe='', **x): return P(name, 'int', pflicht, hilfe, min=lo, max=hi, **x)
def TXT(name, muster, pflicht=True, hilfe='', **x): return P(name, 'text', pflicht, hilfe, muster=muster, **x)
DOM = lambda pflicht=True, hilfe='Domain, z. B. example.org': P('domain', 'domain', pflicht, hilfe)
CMDS = []
def C(id, gruppe, titel, beschr, argv, params=(), gefahr=False, superuser=False, geheim=False, terminal=False, lang=False, nur_lesen=False, wort=None):
    e = {'id': id, 'gruppe': gruppe, 'titel': titel, 'beschreibung': beschr, 'argv': argv.split() if isinstance(argv, str) else list(argv),
         'params': list(params), 'gefahr': gefahr, 'superuser': superuser, 'geheim': geheim, 'terminal': terminal or geheim, 'lang': lang, 'nur_lesen': nur_lesen}
    if gefahr: e['bestaetigung'] = wort or ([w for w in e['argv'] if '{' not in w and not w.startswith('-')][-1]).upper()
    CMDS.append(e)
AN_AUS = ('an', 'aus')
# --- Übersicht & System
C('tempo-check', 'system', 'Speedboost prüfen', 'Misst, was bremst (ändert nichts)', 'tempo check', nur_lesen=True)
C('tempo-status', 'system', 'Speedboost-Stand', 'Welche Verbesserungen an sind', 'tempo status', nur_lesen=True)
C('tempo-an', 'system', 'Speedboost an', 'Alle sechs Verbesserungen einschalten (OPcache, BBR, Brotli, Mastodon, zram, Slowlog)', 'tempo an', lang=True)
C('tempo-an-punkt', 'system', 'Speedboost: einzeln an', 'Eine Verbesserung einschalten', 'tempo an {punkt}', [ENUM('punkt', ['opcache', 'bbr', 'brotli', 'mastodon', 'zram', 'slowlog'])], lang=True)
C('tempo-aus-punkt', 'system', 'Speedboost: einzeln aus', 'Eine Verbesserung sauber zurücknehmen', 'tempo aus {punkt}', [ENUM('punkt', ['opcache', 'bbr', 'brotli', 'mastodon', 'zram', 'slowlog'])])
C('tempo-aus', 'system', 'Speedboost aus', 'Alle Verbesserungen zurücknehmen', 'tempo aus', gefahr=True, wort='AUS')
C('motd-status', 'system', 'Anmeldebild', 'GhostNode-Anmeldebild bei SSH: an/aus, abgeschaltete Ubuntu-Hinweise', 'motd status', nur_lesen=True)
C('motd-vorschau', 'system', 'Anmeldebild: Vorschau', 'So sieht die SSH-Anmeldung jetzt aus (nur lesen)', 'motd vorschau', nur_lesen=True)
C('motd-farbe', 'system', 'Anmeldebild: Farben', 'Farben im Anmeldebild an oder aus', 'motd farbe {wert}', [ENUM('wert', ['an', 'aus'])])
C('motd-an', 'system', 'Anmeldebild an', 'GhostNode-Bild statt Ubuntu-Werbung (Ubuntu-Skripte werden nur abgeschaltet, nie gelöscht)', 'motd an')
C('motd-aus', 'system', 'Anmeldebild aus', 'Ubuntus Anmeldebild genau wie vorher; install/update lassen es dann aus', 'motd aus')
C('loginip-status', 'system', 'Login-IP', 'Eigene IP nur für die GhostID-Anmeldung: Schnittstelle, nginx, ufw, Docker, Selbsttest', 'loginip status', nur_lesen=True)
C('vpn-status', 'system', 'GhostVPN', 'WireGuard: Schnittstelle, Port, Geräte (ohne Schlüssel), Wand-Stand der Webseite', 'vpn status', nur_lesen=True)
C('vpn-wand-an', 'system', 'GhostVPN: Wand an', 'VPN-Wand sofort wieder einschalten (Schutz steigt)', 'vpn wand an')
C('videocheck-status', 'system', 'Video-Hilfe (18+)', 'Lokale Auswertung der Ausweis-Prüfung: Modelle, Pakete, Socket', 'videocheck status', nur_lesen=True)
C('videocheck-test', 'system', 'Video-Hilfe: Selbsttest', 'Prüft Modelle (SHA-256), Gesichtserkennung und Texterkennung über den Socket', 'videocheck test', nur_lesen=True)
C('videocheck-an', 'system', 'Video-Hilfe an', 'Lokale Auswertung einrichten bzw. wieder einschalten (feste Pakete und Modelle)', 'videocheck an', lang=True)
C('videocheck-aus', 'system', 'Video-Hilfe aus', 'Die Webseite bietet kein Video mehr an; die Prüfung läuft von Hand', 'videocheck aus', gefahr=True, wort='AUS')
C('check', 'system', 'Alles prüfen', 'Dienste, Seiten, PHP-Erweiterungen, Zertifikate', 'check', lang=True, nur_lesen=True)
C('bericht', 'system', 'Bericht', 'Zustand zum Weitergeben (Versionen, Dienste, letzte Fehler) – ohne Passwörter', 'bericht', nur_lesen=True)
C('crons', 'system', 'Geplante Aufgaben', 'Cron-Aufgaben mit letztem Ergebnis', 'crons', nur_lesen=True)
C('update', 'system', 'Alles aktualisieren', 'Webseite, Bot, Musik, Firewall, Befehl – dann prüfen (nur signierte Versionen, wenn eingerichtet)', 'update', lang=True)
C('bot', 'system', 'Discord-Bot aktualisieren', 'Nur den Bot holen, neu starten und prüfen', 'bot', lang=True)
# --- Updates & Backups
C('backup', 'backup', 'Backup jetzt', 'Server-Backup (Datenbank, data/, Bot-Daten, Einstellungen) – verschlüsselt', 'backup', lang=True)
C('backup-pruefen', 'backup', 'Backup prüfen', 'Neuestes Archiv prüfen (age-Kopf, Größe – nie entschlüsseln)', 'backup pruefen', lang=True, nur_lesen=True)
C('backup-einstellen', 'backup', 'Backup-Einstellungen', 'Aufbewahrung (3–365 Tage) und Uhrzeit des täglichen Backups; ohne Angaben: anzeigen',
  ['backup', 'einstellen', '--tage={tage}', '--zeit={zeit}'], [INT('tage', 3, 365, False, 'Tage aufbewahren (kürzer löscht ältere Archive)'),
  TXT('zeit', r'^([01][0-9]|2[0-3]):[0-5][0-9]$', False, 'Uhrzeit HH:MM')], superuser=True)
C('versionen', 'backup', 'Werkzeug-Versionen', 'Neueste stabile Versionen der fest eingetragenen Werkzeuge mit Sicherheitshinweis', 'versionen liste', lang=True, nur_lesen=True)
C('versionen-update', 'backup', 'Werkzeug aktualisieren', 'Version + Prüfdaten aus der offiziellen Quelle holen (fragt nach „ja“, Backup vorher)',
  'versionen update {werkzeug}', [ENUM('werkzeug', ['alle'] + VER, hilfe='Werkzeug oder „alle“')], terminal=True, lang=True)
# --- Speicher & Cloud
NAME_OPT = P('name', 'name', False, 'Name des Ziels (leer = alle)')
C('cloud-ziele', 'speicher', 'Cloud-Ziele', 'Liste der Cloud-Ziele', 'cloud ziele', nur_lesen=True)
C('cloud-status', 'speicher', 'Cloud-Status', 'Zustand der Cloud-Kopie', 'cloud status {name}', [NAME_OPT], nur_lesen=True)
C('cloud-liste', 'speicher', 'Cloud: Dateien', 'Backups im Ziel anzeigen', 'cloud liste {name}', [NAME_OPT], nur_lesen=True)
C('cloud-test', 'speicher', 'Cloud testen', 'Verbindung zum Ziel prüfen', 'cloud test {name}', [NAME_OPT], lang=True, nur_lesen=True)
C('cloud-jetzt', 'speicher', 'Cloud: jetzt hochladen', 'Neuestes Backup jetzt hochladen', 'cloud jetzt {name}', [NAME_OPT], lang=True)
C('cloud-an', 'speicher', 'Cloud-Ziel an', 'Ziel einschalten', 'cloud an {name}', [NAME_OPT])
C('cloud-aus', 'speicher', 'Cloud-Ziel aus', 'Ziel ausschalten (Zugang bleibt)', 'cloud aus {name}', [NAME_OPT])
C('cloud-einrichten', 'speicher', 'Cloud einrichten', 'Ziel mit Anmeldung im Browser einrichten (Eingaben im Terminal)', 'cloud einrichten {name}', [NAME_OPT], terminal=True, superuser=True)
C('cloud-neu-sftp', 'speicher', 'Cloud-Ziel SFTP', 'Neues Ziel Storage Box/SFTP mit eigenem SSH-Schlüssel (startet ausgeschaltet)',
  ['cloud', 'neu', '{name}', '--typ=sftp', '--host={host}', '--benutzer={benutzer}', '--port={port}', '--dir={dir}', '--keep={keep}'],
  [P('name', 'name', True, 'Name des neuen Ziels'), P('host', 'domain', True, 'Host, z. B. u123456.your-storagebox.de'), P('benutzer', 'name', True, 'Benutzer (eigener Sub-Account)'),
   INT('port', 1, 65535, False, 'Port (Storage Box: 23)'), TXT('dir', r'^[A-Za-z0-9_./-]{1,120}$', False, 'Ordner im Ziel'), INT('keep', 1, 365, False, 'Archive behalten')], superuser=True)
C('cloud-neu-s3', 'speicher', 'Cloud-Ziel S3', 'Neues S3-Ziel – Zugang nur verdeckt im Terminal',
  ['cloud', 'neu', '{name}', '--typ=s3', '--endpoint={endpoint}', '--region={region}', '--lock={lock}'],
  [P('name', 'name', True, 'Name des neuen Ziels'), P('endpoint', 'domain', True, 'Endpoint-Host'), TXT('region', r'^[a-z0-9-]{1,40}$', False, 'Region'), INT('lock', 1, 3650, False, 'Objektsperre in Tagen')],
  geheim=True, superuser=True)
C('cloud-aendern', 'speicher', 'Cloud-Ziel ändern', 'Ordner, Aufbewahrung oder Bandbreite eines Ziels ändern',
  ['cloud', 'aendern', '{name}', '--dir={dir}', '--keep={keep}', '--bwlimit={bwlimit}'],
  [P('name', 'name', True, 'Name des Ziels'), TXT('dir', r'^[A-Za-z0-9_./-]{1,120}$', False, 'Ordner'), INT('keep', 1, 365, False, 'Archive behalten'),
   TXT('bwlimit', r'^([0-9]{1,6}[KMG]?|-)$', False, 'Bandbreite, z. B. 10M (- = ohne Grenze)')])
C('cloud-entfernen', 'speicher', 'Cloud-Ziel entfernen', 'Ziel entfernen (Bestätigung im Terminal)', 'cloud entfernen {name}', [P('name', 'name', True, 'Name des Ziels')], gefahr=True, terminal=True)
C('cloud-entfernen-zugang', 'speicher', 'Cloud-Ziel + Zugang löschen', 'Ziel entfernen und den Zugang (SSH-Schlüssel) mit löschen', 'cloud entfernen {name} --zugang-loeschen',
  [P('name', 'name', True, 'Name des Ziels')], gefahr=True, terminal=True, superuser=True)
C('speicher-status', 'speicher', 'Zusatzspeicher', 'Zustand der Storage Box und der ausgelagerten Bereiche', 'speicher status', nur_lesen=True)
C('speicher-test', 'speicher', 'Zusatzspeicher testen', 'Verbindung und Schreibtest', 'speicher test', nur_lesen=True)
C('speicher-an', 'speicher', 'Zusatzspeicher einhängen', 'rclone mount starten', 'speicher an')
C('speicher-aus', 'speicher', 'Zusatzspeicher aushängen', 'rclone mount anhalten', 'speicher aus', gefahr=True)
C('speicher-bereiche', 'speicher', 'Bereiche', 'Welche Bereiche ausgelagert sind', 'speicher bereich liste', nur_lesen=True)
C('speicher-bereich', 'speicher', 'Bereich umschalten', 'Bereich auslagern bzw. zurückholen (kopieren, prüfen, umschalten – Bestätigung im Terminal)', 'speicher bereich {schalter} {bereich}',
  [ENUM('schalter', AN_AUS), ENUM('bereich', ['alle', 'fdroid', 'mastodon-medien', 'pelican-backups'])], gefahr=True, superuser=True, terminal=True, lang=True)
C('speicher-einrichten', 'speicher', 'Zusatzspeicher einrichten', 'Storage Box (eigener Sub-Account) einrichten', ['speicher', 'einrichten', '--host={host}', '--user={user}', '--port={port}'],
  [P('host', 'domain', True, 'Host der Storage Box'), P('user', 'name', True, 'Sub-Account'), INT('port', 1, 65535, False, 'Port (23)')], terminal=True, superuser=True)
C('speicher-entfernen', 'speicher', 'Zusatzspeicher entfernen', 'Einrichtung entfernen (Bestätigung im Terminal)', 'speicher entfernen', gefahr=True, terminal=True)
C('speicher-import-status', 'speicher', 'Cloud-Import', 'Umzug aus OneDrive/Google Drive/Dropbox …: Stand, Fortschritt, Prüfung', 'speicher import status', nur_lesen=True)
C('speicher-import-einrichten', 'speicher', 'Cloud-Import einrichten', 'Eigener Sub-Account + Token aus „rclone authorize“ (verdeckt im Terminal)', 'speicher import einrichten {anbieter}',
  [ENUM('anbieter', ['onedrive', 'google', 'dropbox', 'pcloud', 'box', 'icloud'])], terminal=True, superuser=True)
C('speicher-import-start', 'speicher', 'Cloud-Import starten', 'Kopieren im Hintergrund (nie löschen; erneut = fortsetzen)', 'speicher import start', lang=True)
C('speicher-import-pruefen', 'speicher', 'Cloud-Import prüfen', 'Quelle gegen die Box vergleichen (vollständig nur bei 0 Unterschieden)', 'speicher import pruefen', lang=True)
C('speicher-import-stoppen', 'speicher', 'Cloud-Import anhalten', 'Laufenden Import anhalten', 'speicher import stoppen')
C('speicher-import-entfernen', 'speicher', 'Cloud-Import-Zugang löschen', 'Token und Box-Zugang löschen (Bestätigung im Terminal)', 'speicher import entfernen', gefahr=True, terminal=True)
# --- DNS
REC = r'^(@|\*|(\*\.)?[A-Za-z0-9_]([A-Za-z0-9_-]{0,62})(\.[A-Za-z0-9_]([A-Za-z0-9_-]{0,62}))*)$'
WERT = r'^[^-\x00-\x1f\x7f$`\\][^\x00-\x1f\x7f$`\\]{0,999}$'   # ; und " erlaubt (TXT/DKIM) – die App setzt jedes Wort in einfache Anführungszeichen
TYP = ENUM('typ', ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS'])
C('dns-status', 'dns', 'DNS-Status', 'Knot, Rolle, Zonen, Sekundär-Server', 'dns status', nur_lesen=True)
C('dns-zonen', 'dns', 'Zonen', 'Alle Zonen', 'dns zone liste', nur_lesen=True)
C('dns-domain-add', 'dns', 'Domain hinzufügen', 'Neue Zone (Vorlage GhostNode oder leer)', 'dns domain add {domain} --vorlage={vorlage}',
  [DOM(), ENUM('vorlage', ['ghostnode', 'leer'], False, 'Vorlage (Standard: ghostnode)')], superuser=True)
C('dns-domain-remove', 'dns', 'Domain entfernen', 'Zone entfernen', 'dns domain remove {domain}', [DOM()], gefahr=True, superuser=True)
C('dns-eintraege', 'dns', 'Einträge', 'Einträge einer Zone', 'dns eintrag liste {domain}', [DOM()], nur_lesen=True)
C('dns-eintrag-add', 'dns', 'Eintrag hinzufügen', 'Eintrag anlegen (Serial automatisch, geprüft vor dem Aktivieren)', 'dns eintrag add {domain} {name} {typ} {wert} --ttl={ttl}',
  [DOM(), TXT('name', REC, True, 'Name (@ = Domain selbst)'), TYP, TXT('wert', WERT, True, 'Wert (darf nicht mit - beginnen)'), INT('ttl', 60, 86400, False, 'TTL in Sekunden')], superuser=True)
C('dns-eintrag-del', 'dns', 'Eintrag löschen', 'Eintrag(e) löschen – ohne Wert alle mit diesem Namen und Typ', 'dns eintrag del {domain} {name} {typ} {wert}',
  [DOM(), TXT('name', REC, True, 'Name'), TYP, TXT('wert', WERT, False, 'Wert (leer = alle)')], gefahr=True, superuser=True, wort='LOESCHEN')
C('dns-eintrag-aendern', 'dns', 'Eintrag ändern', 'Wert eines Eintrags ersetzen', 'dns eintrag aendern {domain} {name} {typ} {alt} {neu}',
  [DOM(), TXT('name', REC, True, 'Name'), TYP, TXT('alt', WERT, True, 'Alter Wert'), TXT('neu', WERT, True, 'Neuer Wert')], superuser=True)
C('dns-dnssec-status', 'dns', 'DNSSEC-Status', 'DNSSEC einer Zone und DS-Einträge für den Registrar', 'dns dnssec status {domain}', [DOM()], nur_lesen=True)
C('dns-dnssec-an', 'dns', 'DNSSEC an', 'Zone signieren', 'dns dnssec an {domain}', [DOM()], superuser=True)
C('dns-dnssec-aus', 'dns', 'DNSSEC aus', 'Signatur abschalten (vorher DS beim Registrar entfernen – Bestätigung im Terminal)', 'dns dnssec aus {domain}', [DOM()], gefahr=True, superuser=True, terminal=True)
C('dns-pruefen', 'dns', 'Domain prüfen', 'Delegation, Glue, Sekundär – zeigt die Schritte beim Registrar', 'dns pruefen {domain}', [DOM()], nur_lesen=True)
C('dns-uebernehmen', 'dns', 'Zone übernehmen (Vorschau)', 'Einträge des bisherigen Anbieters einlesen und als Vorschau zeigen', 'dns uebernehmen {domain}', [DOM()], superuser=True)
C('dns-uebernehmen-aktivieren', 'dns', 'Übernahme aktivieren', 'Vorschau als Zone aktivieren', 'dns uebernehmen {domain} --aus-vorschau --aktivieren', [DOM()], gefahr=True, superuser=True, wort='AKTIVIEREN')
C('dns-export', 'dns', 'Zonen exportieren', 'Zonen für den Wächter/Backup exportieren', 'dns export')
C('dns-update', 'dns', 'DNS-Einstellungen aktualisieren', 'knot.conf und Backup-Hook neu schreiben', 'dns update')
C('dns-install', 'dns', 'DNS einrichten', 'Knot DNS als primären Nameserver einrichten', 'dns install', lang=True)
C('dns-sync', 'dns', 'Zonen abgleichen', 'Zonen zum Sekundär schieben (Primär) bzw. holen (Sekundär)', 'dns sekundaer zonen-sync', lang=True)
C('dns-extern-liste', 'dns', 'Externe Sekundäre', 'Sekundär-Nameserver des Hosters', 'dns sekundaer extern liste', nur_lesen=True)
C('dns-extern-add', 'dns', 'Externen Sekundär hinzufügen', 'AXFR/IXFR + NOTIFY an einen fremden Nameserver erlauben', 'dns sekundaer extern add {name} --ip={ip} --transfer-ip={transfer} --{tsig}',
  [P('name', 'domain', True, 'Name des Nameservers, z. B. ns1.hoster.example'), TXT('ip', r'^[0-9a-fA-F:.]{2,39}(,[0-9a-fA-F:.]{2,39}){0,7}$', True, 'IP(s), mit Komma'),
   TXT('transfer', r'^[0-9a-fA-F:.]{2,39}(,[0-9a-fA-F:.]{2,39}){0,7}$', False, 'Transfer-IP(s), wenn anders'), ENUM('tsig', ['tsig', 'ohne-tsig'], False, 'TSIG-Schlüssel')], superuser=True)
C('dns-extern-entfernen', 'dns', 'Externen Sekundär entfernen', 'Zonenübertragung an diesen Server beenden', 'dns sekundaer extern entfernen {name}', [P('name', 'domain', True, 'Name des Nameservers')], gefahr=True, superuser=True)
# --- Mail
C('postfach-status', 'mail', 'Postfach', 'Internes Postfach (Postfix nur lokal)', 'postfach status', nur_lesen=True)
C('postfach-test', 'mail', 'Postfach testen', 'Testmail an eine GhostID', 'postfach test {konto}', [INT('konto', 1, 999999999, False, 'Konto-ID (Standard 1)')])
C('postfach-an', 'mail', 'Postfach an', 'Internes Postfach einschalten', 'postfach an')
C('postfach-aus', 'mail', 'Postfach aus', 'Internes Postfach ausschalten', 'postfach aus', gefahr=True)
C('mail-status', 'mail', 'Mailserver', 'Öffentlicher Mailserver: Zustand', 'mail status', nur_lesen=True)
C('mail-check', 'mail', 'Mail prüfen', 'Dienste, Ports, DNS, Zertifikat', 'mail check', nur_lesen=True)
C('mail-dns', 'mail', 'Mail-DNS', 'Nötige DNS-Einträge (MX, SPF, DKIM, DMARC)', 'mail dns', nur_lesen=True)
C('mail-test-ausgang', 'mail', 'Versand testen', 'Ausgehende Verbindung prüfen', 'mail test-ausgang')
C('mail-init', 'mail', 'Mail vorbereiten', 'rspamd/DKIM einrichten', 'mail init', lang=True)
C('mail-an', 'mail', 'Mailserver an', 'Port 25 öffentlich – nimmt alle Mails der Domain an', 'mail an', gefahr=True, superuser=True)
C('mail-aus', 'mail', 'Mailserver aus', 'Öffentlichen Mailserver abschalten', 'mail aus', gefahr=True)
C('mail-relay', 'mail', 'Versand über SMTP-Konto', 'Ausgehende Mails über das SMTP-Konto (an|aus|auto)', 'mail relay {wert}', [ENUM('wert', ['an', 'aus', 'auto'])])
C('mail-virenscan', 'mail', 'Virenscan', 'ClamAV an/aus', 'mail virenscan {wert}', [ENUM('wert', AN_AUS)])
C('mail-sperrlisten', 'mail', 'Sperrlisten', 'Spamhaus an/aus (Bedingungen prüfen)', 'mail sperrlisten {wert}', [ENUM('wert', AN_AUS)])
C('mail-programme', 'mail', 'Mail-Programme', 'IMAP/POP3/SMTP mit App-Passwörtern: Zustand oder an/aus', 'mail programme {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('mail-webmail', 'mail', 'Webmail', 'Roundcube: Zustand, an/aus, aktualisieren', 'mail webmail {wert}', [ENUM('wert', ['status', 'an', 'aus', 'update'])], lang=True)
C('mailcow-status', 'mail', 'Mailcow', 'Zustand von Mailcow', 'mailcow status', nur_lesen=True)
C('mailcow-install', 'mail', 'Mailcow einrichten', 'Mailcow parallel einrichten (nur 127.0.0.1)', 'mailcow install', lang=True)
C('mailcow-update', 'mail', 'Mailcow aktualisieren', 'Feste Version, Backup vorher', 'mailcow update', lang=True)
C('mailcow-sync', 'mail', 'Mailcow abgleichen', 'Postfächer aus den Webseiten-Konten', 'mailcow sync', lang=True)
C('mailcow-import', 'mail', 'Alte Mails übernehmen', 'Mails und DKIM nach Mailcow übernehmen', 'mailcow import', lang=True)
C('mailcow-umschalten', 'mail', 'Auf Mailcow umschalten', 'Mailcow bekommt die Mail-Ports (braucht frisches Backup)', 'mailcow umschalten', gefahr=True, terminal=True, lang=True)
C('mailcow-zurueck', 'mail', 'Zurück zum alten Mail-Stack', 'Alter Stack wieder aktiv', 'mailcow zurueck', gefahr=True, terminal=True, lang=True)
C('mailcow-domains', 'mail', 'Mailcow-Domains', 'Zusatzdomains', 'mailcow domain list', nur_lesen=True)
C('mailcow-domain-add', 'mail', 'Mailcow-Domain hinzufügen', 'Zusatzdomain anlegen', 'mailcow domain add {domain}', [DOM()])
C('mailcow-theme', 'mail', 'Mailcow-Look', 'GhostNode-Look in Mailcow', 'mailcow theme {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('mailcow-avatar', 'mail', 'Mailcow-Profilbilder', 'Profilbilder der Webseite in Mailcow', 'mailcow avatar {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('mailcow-logs', 'mail', 'Mailcow-Protokolle', 'Letzte Zeilen der Mailcow-Container', 'mailcow logs', nur_lesen=True)
C('mailcow-remove', 'mail', 'Mailcow entfernen', 'Mailcow entfernen (Bestätigung im Terminal)', 'mailcow remove', gefahr=True, terminal=True)
# --- RootAdmin & Freigaben
C('superuser-liste', 'superuser', 'RootAdmin', 'Wer Server-Aufträge geben darf', 'superuser list', nur_lesen=True)
C('superuser-add', 'superuser', 'RootAdmin ernennen', 'GhostID als RootAdmin eintragen', 'superuser add {konto}', [TXT('konto', RX_USER, True, 'Benutzername der Webseite')], superuser=True)
C('superuser-del', 'superuser', 'RootAdmin entfernen', 'RootAdmin austragen (den letzten nur mit „letzten erzwingen“)', 'superuser -d {konto} --{force}',
  [TXT('konto', RX_USER, True, 'Benutzername'), ENUM('force', ['force'], False, 'auch den letzten RootAdmin entfernen')], gefahr=True, superuser=True, wort='ENTFERNEN')
C('agent-2fa-status', 'superuser', 'Server-Code', 'Server-Code (Authenticator) für normale Admins', 'agent-2fa status', nur_lesen=True)
C('agent-2fa-neu', 'superuser', 'Server-Code einrichten', 'Neuen Server-Code anlegen (QR + Probe-Code im Terminal)', 'agent-2fa neu', geheim=True)
C('agent-2fa-reset', 'superuser', 'Server-Code erneuern', 'Neuen Schlüssel – der alte gilt nicht mehr', 'agent-2fa reset', geheim=True, gefahr=True)
C('agent-2fa-aus', 'superuser', 'Server-Code aus', 'Danach geben nur RootAdmins Server-Aufträge', 'agent-2fa aus', gefahr=True)
C('freigabe-status', 'superuser', 'Freigabe-Geräte', 'Zustand der Freigabe-Geräte', 'freigabe status', nur_lesen=True)
C('freigabe-geraete', 'superuser', 'Freigabe-Geräte anzeigen', 'Eingetragene Geräte mit Fingerabdruck', 'freigabe geraete', nur_lesen=True)
FP = TXT('fingerabdruck', r'^[A-Za-z0-9:+/=_-]{8,128}$', True, 'Fingerabdruck aus der Admin-App')
C('freigabe-geraet-add', 'superuser', 'Freigabe-Gerät eintragen', 'Fingerabdruck vorher in der App vergleichen (Bestätigung im Terminal)', 'freigabe geraet add {fingerabdruck}', [FP], terminal=True, superuser=True)
C('freigabe-geraet-entfernen', 'superuser', 'Freigabe-Gerät entfernen', 'Gerät austragen (Bestätigung im Terminal)', 'freigabe geraet entfernen {fingerabdruck}', [FP], gefahr=True, terminal=True, superuser=True)
C('admin-geraet-liste', 'superuser', 'Admin-Geräte', 'Handys/Uhren der Admin-App', 'admin-geraet liste {konto}', [TXT('konto', RX_USER, False, 'nur dieses Konto')], nur_lesen=True)
C('admin-geraet-neu', 'superuser', 'Admin-Gerät anmelden', 'Einmal-Code + QR (nur im Terminal sichtbar)', 'admin-geraet neu {konto} {art} --tage={tage}',
  [TXT('konto', RX_USER, True, 'GhostID (Admin)'), ENUM('art', ['handy', 'uhr']), INT('tage', 1, 365, False, 'gültig (Tage)')], geheim=True)
C('admin-geraet-sperren', 'superuser', 'Admin-Gerät sperren', 'Gerät sofort sperren', 'admin-geraet sperren {id}', [TXT('id', r'^gnd_[0-9a-f]{24}$', True, 'Kennung gnd_… aus der Liste')], gefahr=True, wort='SPERREN')
C('sso-status', 'superuser', 'GhostID-Anmeldung', 'Anmeldung der Dienste über GhostNode', 'sso status', nur_lesen=True)
C('sso-admin-sync', 'superuser', 'RootAdmin → Admin abgleichen', 'Admin in Panel/Mastodon jetzt abgleichen', 'sso admin-sync')
C('login-liste', 'superuser', 'Webseiten-Konten', 'Notfall: Konten mit Rolle, Status, Zwei-Faktor', 'login liste', nur_lesen=True)
C('login-entsperren', 'superuser', 'Sperren aufheben', 'Notfall: Sperre „Zu viele Fehlversuche“ aufheben', 'login entsperren')
C('login-passwort', 'superuser', 'Einmal-Passwort', 'Notfall: neues Einmal-Passwort (nur im Terminal sichtbar)', 'login passwort {konto}', [TXT('konto', RX_USER, True, 'Benutzername')], geheim=True, gefahr=True, wort='PASSWORT')
C('login-2fa-aus', 'superuser', 'Zwei-Faktor aus', 'Notfall: Zwei-Faktor-Anmeldung eines Kontos abschalten', 'login 2fa-aus {konto}', [TXT('konto', RX_USER, True, 'Benutzername')], gefahr=True, wort='2FA-AUS')
C('login-aktivieren', 'superuser', 'Konto aktivieren', 'Notfall: Konto aktivieren', 'login aktivieren {konto}', [TXT('konto', RX_USER, True, 'Benutzername')])
C('zugang-liste', 'superuser', 'Notzugang: Liste', 'Welche gespeicherten Zugänge es gibt (ohne Inhalt)', 'zugang liste', nur_lesen=True)
C('zugang-zeigen', 'superuser', 'Notzugang anzeigen', 'Gespeicherten Zugang anzeigen – nur im Terminal, nie mitgeschnitten', 'zugang {name}', [P('name', 'name', True, 'Name aus der Liste')], geheim=True)
# --- Sicherheit, Firewall & SSH
C('sshkey-status', 'sicherheit', 'SSH-Anmeldung', 'Schlüssel, Passwort-Anmeldung, Root-Anmeldung', 'sshkey status', nur_lesen=True)
C('sshkey-list', 'sicherheit', 'SSH-Schlüssel', 'Eingetragene Schlüssel für root', 'sshkey list', nur_lesen=True)
C('sshkey-add', 'sicherheit', 'SSH-Schlüssel hinzufügen', 'Öffentlichen Schlüssel (ssh-ed25519 …) für root eintragen', 'sshkey add {schluessel}',
  [TXT('schluessel', r'^(ssh-ed25519|sk-ssh-ed25519@openssh\.com|ecdsa-sha2-nistp(256|384|521)|ssh-rsa) [A-Za-z0-9+/]{40,}={0,3}( [A-Za-z0-9@._ -]{0,100})?$', True, 'Öffentlicher Schlüssel – nie den privaten')], superuser=True)
C('sshkey-remove', 'sicherheit', 'SSH-Schlüssel entfernen', 'Schlüssel Nr. N entfernen (der letzte nur bei erlaubtem Passwort)', 'sshkey remove {nummer}', [INT('nummer', 1, 999, True, 'Nummer aus der Liste')], gefahr=True, superuser=True, wort='ENTFERNEN')
C('sshkey-lock', 'sicherheit', 'Passwort-Anmeldung aus', 'Nur noch Schlüssel – mit 120-s-Test im Terminal, sonst zurück', 'sshkey lock', gefahr=True, superuser=True, terminal=True, wort='LOCK')
C('sshkey-unlock', 'sicherheit', 'Passwort-Anmeldung erlauben', 'Passwort-Anmeldung wieder zulassen', 'sshkey unlock', gefahr=True, superuser=True, wort='UNLOCK')
C('firewall-status', 'sicherheit', 'Firewall', 'Offene Ports, geschützte Ports, Pelican', 'firewall status', nur_lesen=True)
PORT = TXT('port', r'^[0-9]{1,5}(-[0-9]{1,5})?$', True, 'Port oder Bereich, z. B. 25565 oder 27015-27030')
PROTO = ENUM('proto', ['tcp', 'udp', 'beide'])
CIDR = TXT('von', r'^[0-9a-fA-F:.]{2,39}(/[0-9]{1,3})?$', False, 'nur von dieser Adresse/diesem Netz (CIDR)')
C('firewall-auf', 'sicherheit', 'Port öffnen', 'Port freigeben (ufw + Docker-Kette); SSH/80/443 und Dienst-Ports sind geschützt', 'firewall auf {port} {proto} --von={von} --kommentar={kommentar}',
  [PORT, PROTO, CIDR, TXT('kommentar', r'^[A-Za-z0-9ÄÖÜäöüß _.-]{1,60}$', False, 'Kommentar')], gefahr=True, superuser=True, wort='OEFFNEN')
C('firewall-zu', 'sicherheit', 'Port schließen', 'Freigabe entfernen', 'firewall zu {port} {proto} --von={von}', [PORT, PROTO, CIDR], gefahr=True, wort='SCHLIESSEN')
C('firewall-sync', 'sicherheit', 'Firewall abgleichen', 'Eigene Regeln + Pelican-Ports anwenden', 'firewall sync')
C('firewall-pelican', 'sicherheit', 'Pelican-Ports automatisch', 'Ports der Pelican-Server automatisch freigeben (an = nur RootAdmins)', 'firewall pelican {wert}', [ENUM('wert', AN_AUS)], superuser=True)
# --- GhostSocial API & MCP
C('socialapi-status', 'socialapi', 'GhostSocial API', 'Dienst, Zwischenspeicher, Quellen', 'socialapi status', nur_lesen=True)
C('socialapi-install', 'socialapi', 'GhostSocial API einrichten', 'Dienst einrichten (nur 127.0.0.1)', 'socialapi install', lang=True)
C('socialapi-update', 'socialapi', 'GhostSocial API aktualisieren', 'Code holen und neu starten', 'socialapi update', lang=True)
C('socialapi-zugang', 'socialapi', 'GhostSocial-API-Zugänge', 'API-Schlüssel der Quellen – verdeckt im Terminal', 'socialapi zugang', geheim=True)
C('socialapi-restart', 'socialapi', 'GhostSocial API neu starten', 'Rechte des Code-Ordners prüfen und neu starten', 'socialapi restart')
C('nitter-status', 'socialapi', 'Eigene Nitter-Instanz', 'Dienst, Konten-Anzahl, letzter Fehler (Grauzone, nur Besitzerin)', 'nitter status', nur_lesen=True)
C('nitter-install', 'socialapi', 'Nitter einrichten', 'Eigene Nitter-Instanz nur auf 127.0.0.1, an die GhostSocial API gekoppelt', 'nitter install', lang=True, superuser=True)
C('nitter-update', 'socialapi', 'Nitter aktualisieren', 'Feste, geprüfte Abbilder', 'nitter update', lang=True, superuser=True)
C('nitter-konto', 'socialapi', 'Nitter-Konto', 'X-Zweitkonto: Cookies auth_token + ct0 verdeckt eintragen', 'nitter konto', geheim=True, superuser=True)
C('nitter-entfernen', 'socialapi', 'Nitter entfernen', 'Container, Dienst und Cookie-Datei löschen', 'nitter entfernen', gefahr=True, superuser=True)
C('socialapi-remove', 'socialapi', 'GhostSocial API entfernen', 'Dienst und Code entfernen (Einstellungen bleiben)', 'socialapi remove', gefahr=True)
if SA:
    C('socialapi-quelle', 'socialapi', 'Quelle schalten', 'an = Vorgabe, besitzerin = nur die Besitzerin, alle = jedes berechtigte Konto, aus', 'socialapi {quelle} {wert}',
      [ENUM('quelle', SA), ENUM('wert', ['status', 'an', 'aus', 'besitzerin', 'alle'])])
C('mcp-status', 'socialapi', 'MCP-Server', 'Zustand des MCP-Servers (Obsidian-Vault)', 'mcp status', nur_lesen=True)
C('mcp-install', 'socialapi', 'MCP einrichten', 'MCP-Server einrichten', 'mcp install', lang=True)
C('mcp-update', 'socialapi', 'MCP aktualisieren', 'Code holen und neu starten', 'mcp update', lang=True)
C('mcp-tokens', 'socialapi', 'MCP-Tokens', 'Ausgestellte Tokens', 'mcp token liste', nur_lesen=True)
C('mcp-token-neu', 'socialapi', 'MCP-Token ausstellen', 'Neues Token (nur im Terminal sichtbar)', 'mcp token neu {name} --{modus}',
  [TXT('name', r'^[A-Za-z0-9._()-][A-Za-z0-9 ._()-]{0,39}$', True, 'Name des Clients'), ENUM('modus', ['nur-lesen'], False, 'nur lesen')], geheim=True)
C('mcp-token-sperren', 'socialapi', 'MCP-Token sperren', 'Token sofort sperren', 'mcp token sperren {id}', [TXT('id', r'^[A-Za-z0-9_-]{1,64}$', True, 'Token-ID aus der Liste')], gefahr=True, wort='SPERREN')
C('mcp-deploykey', 'socialapi', 'MCP-Deploy-Key', 'Öffentlichen Deploy-Key des Vault-Klons anzeigen', 'mcp deploykey', nur_lesen=True)
C('mcp-remove', 'socialapi', 'MCP entfernen', 'Dienst, Code, vhost entfernen (Daten bleiben)', 'mcp remove', gefahr=True)
# --- Pelican
C('pelican-status', 'pelican', 'Panel', 'Zustand von Panel + Wings', 'pelican status', nur_lesen=True)
C('pelican-install', 'pelican', 'Panel einrichten', 'Pelican + Wings auf panel.<domain>', 'pelican install', lang=True)
C('pelican-update', 'pelican', 'Panel aktualisieren', 'Feste Versionen, Backup vorher, Migrationen', 'pelican update', lang=True)
C('pelican-wartung', 'pelican', 'Panel-Wartungsmodus', 'Wartungsmodus an/aus (nach abgebrochenem Update: aus)', 'pelican wartung {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('pelican-logs', 'pelican', 'Panel-Protokolle', 'Letzte Zeilen von Panel und Wings', 'pelican logs', nur_lesen=True)
C('pelican-theme', 'pelican', 'Panel-Look', 'GhostNode-Look im Panel', 'pelican theme {wert}', [ENUM('wert', AN_AUS)])
C('pelican-sso', 'pelican', 'Panel-Anmeldung', 'Anmeldung nur über GhostID', 'pelican sso {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('pelican-grenzen', 'pelican', 'Panel-Grenzen', 'Grenzen je Rolle anzeigen oder abgleichen', 'pelican grenzen {wert}', [ENUM('wert', ['status', 'sync'])])
C('pelican-subuser', 'pelican', 'Unterbenutzer-Auswahl', 'Unterbenutzer aus vorhandenen Konten wählen', 'pelican subuser-picker {wert}', [ENUM('wert', AN_AUS)])
C('pelican-remove', 'pelican', 'Panel entfernen', 'Panel + Wings entfernen (Bestätigung im Terminal)', 'pelican remove', gefahr=True, terminal=True)
# --- Mastodon
C('mastodon-status', 'mastodon', 'Mastodon', 'Zustand von Mastodon', 'mastodon status', nur_lesen=True)
C('mastodon-install', 'mastodon', 'Mastodon einrichten', 'Mastodon auf social.<domain>', 'mastodon install', lang=True)
C('mastodon-update', 'mastodon', 'Mastodon aktualisieren', 'Feste Abbilder, Backup vor Versionswechsel', 'mastodon update', lang=True)
C('mastodon-logs', 'mastodon', 'Mastodon-Protokolle', 'Letzte Zeilen (Geheimnisse geschwärzt)', 'mastodon logs', nur_lesen=True)
C('mastodon-admin', 'mastodon', 'Besitzer-Konto anlegen', 'Konto anlegen – Passwort nur in der Datei auf dem Server', 'mastodon admin {name} {email}',
  [TXT('name', r'^@?[A-Za-z0-9_]{1,30}$', True, '@name'), TXT('email', r'^[^@\s]{1,64}@[A-Za-z0-9.-]{1,253}\.[A-Za-z]{2,63}$', True, 'E-Mail')])
C('mastodon-register', 'mastodon', 'Registrierung', 'offen, antrag oder zu', 'mastodon register {wert}', [ENUM('wert', ['zu', 'antrag', 'offen'])])
C('mastodon-theme', 'mastodon', 'Mastodon-Look', 'GhostNode-Look', 'mastodon theme {wert}', [ENUM('wert', AN_AUS)])
C('mastodon-maskottchen', 'mastodon', 'Maskottchen', 'Eigenes Maskottchen', 'mastodon maskottchen {wert}', [ENUM('wert', ['fuchs', 'geist', 'aus'])])
C('mastodon-sso', 'mastodon', 'Mastodon-Anmeldung', 'Anmeldung über GhostID', 'mastodon sso {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('mastodon-quelle-status', 'mastodon', 'Mastodon-Quelle', 'Offizielle Abbilder oder GhostNode-Fork – Stand, Commit, Abbilder', 'mastodon quelle status', nur_lesen=True)
C('mastodon-quelle', 'mastodon', 'Mastodon-Quelle wechseln', 'Offizielle Abbilder oder eigener GhostNode-Fork (signiert, auf dem Server gebaut; Backup vorher, Rücknahme bei Fehlern)', 'mastodon quelle {wert}', [ENUM('wert', ['original', 'ghostnode'])], lang=True)
C('mastodon-bauen', 'mastodon', 'GhostNode-Fork bauen', 'Signierte Quelle holen und bauen (20–30 min), ohne umzuschalten', 'mastodon bauen', lang=True)
C('mastodon-rollen', 'mastodon', 'Rollen abgleichen', 'Moderator/Admin/Owner aus der Webseite', 'mastodon rollen')
C('mastodon-abzeichen', 'mastodon', 'Abzeichen-Emojis', '10 Abzeichen (:gn_owner: :gn_admin: :gn_security: … :gn_bot:) einspielen', 'mastodon abzeichen')
C('mastodon-farben', 'mastodon', 'Rollen-Farben', 'Farbige Rollen-Schilder (Owner gold, Admin rot, Moderator grün, Creator blau, VIP gelb, Bot grau …)', 'mastodon farben')
C('mastodon-sperrliste', 'mastodon', 'IFTAS-Sperrliste', 'Sperrliste: Zustand, jetzt, an, aus, Probelauf', 'mastodon sperrliste {wert}', [ENUM('wert', ['status', 'jetzt', 'an', 'aus', 'probelauf'])])
C('mastodon-fetcher-status', 'mastodon', 'FediFetcher', 'Bot „FediFetcher“: Konten, letzter/nächster Lauf (ohne Token)', 'mastodon fetcher status', nur_lesen=True)
C('mastodon-fetcher-an', 'mastodon', 'FediFetcher an', 'Fehlende Antworten/Beiträge holen – Zugang nur lesen (leer = Konto der Besitzerin)', 'mastodon fetcher an {konto}',
  [TXT('konto', r'^@?[A-Za-z0-9_]{1,30}$', False, '@konto (nur lokal)')], lang=True)
C('mastodon-fetcher-aus', 'mastodon', 'FediFetcher aus', 'Zugang in Mastodon widerrufen, Timer und Dateien entfernen (leer = alle Konten)', 'mastodon fetcher aus {konto}',
  [TXT('konto', r'^@?[A-Za-z0-9_]{1,30}$', False, '@konto')], gefahr=True)
C('mastodon-remove', 'mastodon', 'Mastodon entfernen', 'Mastodon entfernen – Daten bleiben (Bestätigung im Terminal)', 'mastodon remove', gefahr=True, terminal=True)
C('mastodon-remove-daten', 'mastodon', 'Mastodon + Daten löschen', 'Auch Daten + Schlüssel löschen (Backup vorher, zwei Bestätigungen im Terminal)', 'mastodon remove --daten-loeschen', gefahr=True, terminal=True, wort='DATEN-LOESCHEN')
# --- Dokumente (CryptPad, Block gn-docs)
C('docs-status', 'dokumente', 'Dokumente', 'Zustand von CryptPad (Version, Dienst, Anmeldung, Speicher)', 'docs status', nur_lesen=True)
C('docs-install', 'dokumente', 'Dokumente einrichten', 'CryptPad auf cdocs.<domain> + cdocs-sandbox.<domain> (bestehende Einrichtung behält ihre Adresse)', 'docs install', lang=True)
C('docs-update', 'dokumente', 'Dokumente aktualisieren', 'Feste Version, Backup vor Versionswechsel, GhostNode-Look neu einspielen', 'docs update', lang=True)
C('docs-theme', 'dokumente', 'Dokumente-Look', 'GhostNode-Look in CryptPad (Farben, Zeichen, Texte)', 'docs theme {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('docs-quota', 'dokumente', 'Speicher je Konto', 'Speicher je Konto und größte Datei; ohne Angaben: anzeigen', ['docs', 'quota', '{mb}', '--upload={upload}'],
  [INT('mb', 1, 1000000, False, 'MB je Konto'), INT('upload', 1, 2048, False, 'größte Datei in MB')])
C('docs-supporter', 'dokumente', 'Supporter-Speicher', 'Abgleich des Supporter-Speichers anzeigen oder jetzt ausführen', 'docs supporter {wert}', [ENUM('wert', ['status', 'sync'])])
C('docs-office-status', 'dokumente', 'Office-Teil', 'Tabellen, Word, Präsentationen: an oder aus?', 'docs office status', nur_lesen=True)
C('docs-office', 'dokumente', 'Office-Teil schalten', 'Office-Teil an/aus (an: Lizenzen im Terminal bestätigen)', 'docs office {wert}', [ENUM('wert', AN_AUS)], terminal=True, lang=True)
C('docs-sso', 'dokumente', 'Dokumente-Anmeldung', 'nur GhostID, oder auch eigene CryptPad-Konten', 'docs sso {wert}', [ENUM('wert', ['status', 'nur', 'offen'])])
C('docs-admin-liste', 'dokumente', 'CryptPad-Admins', 'Liste der CryptPad-Admins (öffentliche Schlüssel)', 'docs admin liste', nur_lesen=True)
C('docs-logs', 'dokumente', 'Dokumente-Protokolle', 'Letzte Zeilen (Geheimnisse geschwärzt)', 'docs logs', nur_lesen=True)
# --- Nextcloud (Block gn-nextcloud)
C('nextcloud-status', 'nextcloud', 'Nextcloud', 'Zustand von Nextcloud (Version, Dienst, Anmeldung, Speicher, Backup)', 'nextcloud status', nur_lesen=True)
C('nextcloud-install', 'nextcloud', 'Nextcloud einrichten', 'Nextcloud auf cloud.<domain> (offizielles Abbild, feste Version)', 'nextcloud install', lang=True)
C('nextcloud-update', 'nextcloud', 'Nextcloud aktualisieren', 'Feste Version, Backup + Sicherungspunkt, Rücknahme bei Fehlern', 'nextcloud update', lang=True)
C('nextcloud-sso', 'nextcloud', 'Nextcloud-Anmeldung', 'nur GhostID (automatisch) oder GhostID-Knopf + lokale Konten', 'nextcloud sso {wert}', [ENUM('wert', ['status', 'an', 'aus'])])
C('nextcloud-speicher-status', 'nextcloud', 'Externer Speicher', 'Storage Box in Nextcloud: an oder aus?', 'nextcloud speicher status', nur_lesen=True)
C('nextcloud-speicher-an', 'nextcloud', 'Externer Speicher an', 'Storage Box (EIGENER Sub-Account, nie Backup/Zusatzspeicher) per SFTP – Passwort unsichtbar im Terminal',
  ['nextcloud', 'speicher', 'an', '--host={host}', '--user={user}', '--port={port}'],
  [P('host', 'domain', True, 'Host, z. B. u123456-sub3.your-storagebox.de'), TXT('user', r'^u[0-9]{3,12}-sub[0-9]{1,4}$', True, 'Sub-Account, z. B. u123456-sub3'), INT('port', 1, 65535, False, 'Port (23)')],
  terminal=True, geheim=True)
C('nextcloud-speicher-aus', 'nextcloud', 'Externer Speicher aus', 'Storage Box aus Nextcloud nehmen (Daten dort bleiben)', 'nextcloud speicher aus', gefahr=True)
C('nextcloud-sync-status', 'nextcloud', 'Zugangs-Abgleich', 'Wer wurde ohne Recht cloud.access deaktiviert?', 'nextcloud sync status', nur_lesen=True)
C('nextcloud-sync', 'nextcloud', 'Zugang jetzt abgleichen', 'Ohne cloud.access → Konto deaktiviert (App-Passwörter weg), mit Recht wieder aktiv', 'nextcloud sync jetzt')
C('nextcloud-push-status', 'nextcloud', 'Push an Handy-Apps', 'Push über Nextclouds Proxy (→ Apple/Google, US-Anbieter): an oder aus?', 'nextcloud push status', nur_lesen=True)
C('nextcloud-push', 'nextcloud', 'Push schalten', 'Push an Handy-Apps an/aus (an: Hinweis zum CLOUD Act, Bestätigung im Terminal)', 'nextcloud push {wert}', [ENUM('wert', AN_AUS)], terminal=True)
C('nextcloud-office-status', 'nextcloud', 'Nextcloud Office', 'Collabora (Dokumente im Browser): an oder aus, Container, Erreichbarkeit', 'nextcloud office status', nur_lesen=True)
C('nextcloud-office', 'nextcloud', 'Nextcloud Office schalten', 'Eigener Collabora-Server an/aus oder auf den Ersatz (eingebaute CODE) umschalten (an: braucht den DNS-Eintrag office.<domain>)', 'nextcloud office {wert}', [ENUM('wert', ['an', 'aus', 'ersatz'])], lang=True)
C('nextcloud-office-auto', 'nextcloud', 'Office: automatischer Wechsel', 'Bei kranker Collabora automatisch auf den Ersatz, danach zurück (Mindestabstand 30 min)', 'nextcloud office auto {wert}', [ENUM('wert', AN_AUS)])
C('nextcloud-logs', 'nextcloud', 'Nextcloud-Protokolle', 'Letzte Zeilen (Geheimnisse geschwärzt)', 'nextcloud logs', nur_lesen=True)
C('nextcloud-remove', 'nextcloud', 'Nextcloud entfernen', 'Nextcloud entfernen – Daten, Datenbank und Schlüssel bleiben (Bestätigung im Terminal)', 'nextcloud remove', gefahr=True, terminal=True)
C('nextcloud-remove-daten', 'nextcloud', 'Nextcloud + Daten löschen', 'Auch Dateien, Datenbank und Schlüssel löschen (Backup vorher, zwei Bestätigungen im Terminal)', 'nextcloud remove --daten-loeschen', gefahr=True, terminal=True, wort='DATEN-LOESCHEN')
C('avatare-status', 'mastodon', 'Profilbilder', 'Abgleich der Profilbilder → Mastodon/Panel', 'avatare status', nur_lesen=True)
C('avatare-sync', 'mastodon', 'Profilbilder abgleichen', 'Jetzt vollständig abgleichen', 'avatare sync', lang=True)
C('bann-status', 'mastodon', 'Bann-Abgleich', 'GhostNode-Bann → Mastodon', 'bann status', nur_lesen=True)
C('bann-sync', 'mastodon', 'Bann abgleichen', 'Jetzt vollständig abgleichen', 'bann sync', lang=True)
C('konto-dienste-status', 'backup', 'Kontolöschung in den Diensten', 'Offene und von Hand zu prüfende Löschungen in den Diensten', 'konto-dienste status', nur_lesen=True)
C('konto-dienste-sync', 'backup', 'Kontolöschung: jetzt ausführen', 'Fällige Löschungen in den Diensten sofort ausführen (sonst jede Minute)', 'konto-dienste sync', lang=True)
# --- Webseiten-Module
C('instagram-status', 'module', 'Instagram-Brücke', 'Zustand des Moduls', 'instagram status', nur_lesen=True)
C('instagram-update', 'module', 'Instagram aktualisieren', 'Signierte Version holen und einspielen', 'instagram update', lang=True)
C('instagram-schluessel', 'module', 'Instagram-Deploy-Key', 'Deploy-Key (nur Lesen) anzeigen/anlegen', 'instagram schluessel')
C('instagram-zugang', 'module', 'Instagram-Zugang', 'App-Secret/Token verdeckt eintragen', 'instagram zugang', geheim=True)
C('instagram-aus', 'module', 'Instagram aus', 'Modul aus der Webseite nehmen', 'instagram aus', gefahr=True)
C('fdroid-status', 'module', 'F-Droid-Quelle', 'Zustand der Paketquelle', 'fdroid status', nur_lesen=True)
C('fdroid-init', 'module', 'F-Droid einrichten', 'Signier-Schlüssel (nur root) + Fingerabdruck', 'fdroid init')
C('fdroid-update', 'module', 'F-Droid aktualisieren', 'APKs prüfen und signiert veröffentlichen', 'fdroid update', lang=True)
C('fdroid-aus', 'module', 'F-Droid aus', 'Paketquelle abschalten', 'fdroid aus', gefahr=True)
C('gamehub-status', 'module', 'Game Hub', 'Spiele-Datenbank: Zahlen, letzter Import, News-Feeds, Zeitplan', 'gamehub status', nur_lesen=True)
C('gamehub-news', 'module', 'Game Hub: News abrufen', 'News-Feeds und Gratis-Spiele jetzt abrufen', 'gamehub news', lang=True)
C('gamehub-import', 'module', 'Game Hub: Spieldaten abgleichen', 'Wikidata (CC0) abgleichen – beim ersten Mal etwa 20 Minuten, danach nur Neues', 'gamehub import', lang=True)
C('movie-status', 'module', 'GhostMovie', 'Filme/Serien: Schlüssel vorhanden (ja/nein), Zwischenspeicher, Abrufe, Zeitplan', 'movie status', nur_lesen=True)
C('movie-test', 'module', 'GhostMovie: Schlüssel prüfen', 'TMDB-Schlüssel testen – nur „gültig“ oder „ungültig“, nie der Wert', 'movie test', nur_lesen=True)
C('movie-zugang', 'module', 'GhostMovie-Zugang', 'TMDB-Schlüssel verdeckt eintragen (nur im Terminal sichtbar)', 'movie zugang', geheim=True)
C('movie-aufraeumen', 'module', 'GhostMovie: aufräumen', 'Zwischenspeicher bereinigen (TMDB-Daten höchstens 150 Tage)', 'movie aufraeumen')
C('sylvan-status', 'module', 'Sylvan Club', 'WoltLab-Forum: Zustand', 'sylvan status', nur_lesen=True)
C('sylvan-update', 'module', 'Sylvan aktualisieren', 'Pool, nginx, Zertifikat', 'sylvan update', lang=True)
C('sylvan-zugang', 'module', 'Sylvan-Datenbankzugang', 'Nur im Terminal sichtbar', 'sylvan zugang', geheim=True)
C('sylvan-remove', 'module', 'Sylvan entfernen', 'Forum entfernen', 'sylvan remove', gefahr=True)
# --- Datenbank (pma)
C('pma-status', 'pma', 'phpMyAdmin', 'Version, Pfad, Prüfung', 'pma status', nur_lesen=True)
C('pma-update', 'pma', 'phpMyAdmin aktualisieren', 'Feste, geprüfte Version', 'pma update', lang=True)
C('pma-update-force', 'pma', 'phpMyAdmin neu einspielen', 'Auch bei gleicher Version neu einspielen', 'pma update --force', gefahr=True, lang=True, wort='FORCE')
C('pma-rollback', 'pma', 'phpMyAdmin zurück', 'Vorherige Version', 'pma rollback', gefahr=True)
C('pma-remove', 'pma', 'phpMyAdmin entfernen', 'Dateien, Apache-Eintrag, DB-Benutzer (Daten der Webseite bleiben)', 'pma remove', gefahr=True, terminal=True)
C('usedb', 'pma', 'Auf MariaDB umschalten', 'Webseite auf die MariaDB umschalten (zeigt vorher die Konten – Bestätigung im Terminal)', 'usedb', gefahr=True, terminal=True, wort='UMSCHALTEN')
C('olddb', 'pma', 'Alte MySQL übernehmen', 'Alte MySQL (z. B. Plesk) übernehmen – Zugang verdeckt im Terminal', 'olddb --neu', geheim=True)
# --- Wächter (auch auf dem Zweitserver ohne GhostNode-Installation)
C('waechter-status', 'waechter', 'Wächter', 'Prüfungen, Zustand, Meldewege', 'waechter status', nur_lesen=True)
C('waechter-pruefen', 'waechter', 'Jetzt prüfen', 'Alle Prüfungen jetzt', 'waechter pruefen', nur_lesen=True)
C('waechter-test', 'waechter', 'Testmeldung', 'Testmeldung an alle Meldewege', 'waechter test')
C('waechter-checks', 'waechter', 'Prüfungen', 'Liste der Prüfungen', 'waechter check liste', nur_lesen=True)
C('waechter-check-add', 'waechter', 'Prüfung hinzufügen', 'Ziel: https://host/pfad, host:port oder IP des Nameservers', 'waechter check add {name} {typ} {ziel}',
  [TXT('name', r'^[a-z0-9_-]{1,32}$', True, 'Name'), ENUM('typ', ['https', 'antwort', 'status', 'tcp', 'smtp', 'tls', 'dns']), TXT('ziel', r'^[A-Za-z0-9._:/\[\]%?=&~+-]{3,300}$', True, 'Ziel')])
C('waechter-check-entfernen', 'waechter', 'Prüfung entfernen', 'Prüfung austragen', 'waechter check entfernen {name}', [TXT('name', r'^[a-z0-9_-]{1,32}$', True, 'Name')], gefahr=True)
C('waechter-kanaele', 'waechter', 'Meldewege', 'Discord/ntfy eingerichtet?', 'waechter kanal liste', nur_lesen=True)
C('waechter-kanal', 'waechter', 'Meldeweg eintragen', 'Webhook/Topic verdeckt im Terminal eingeben', 'waechter kanal {weg}', [ENUM('weg', ['discord', 'ntfy'])], geheim=True)
C('waechter-kanal-entfernen', 'waechter', 'Meldeweg entfernen', 'Meldeweg löschen', 'waechter kanal entfernen {weg}', [ENUM('weg', ['discord', 'ntfy'])], gefahr=True)
C('waechter-einrichten', 'waechter', 'Wächter einrichten', 'Prüfungen + Meldewege (verdeckt) + Zeitplan', 'waechter einrichten --ziel={domain} --ip={ip} --{standard}',
  [DOM(hilfe='Domain des Hauptservers'), P('ip', 'ip4', False, 'IPv4 des Hauptservers (sonst ns1.<domain>)'), ENUM('standard', ['standard'], False, 'Standard-Prüfungen neu setzen')], geheim=True)
C('waechter-an', 'waechter', 'Zeitplan starten', 'Prüfung jede Minute', 'waechter an')
C('waechter-aus', 'waechter', 'Zeitplan anhalten', 'Keine Prüfungen mehr bis „an“', 'waechter aus', gefahr=True)
C('waechter-entfernen', 'waechter', 'Wächter entfernen', 'Zeitplan, Dienst, Einstellungen (Kopie bleibt) – Bestätigung im Terminal', 'waechter entfernen', gefahr=True, terminal=True)
# --- Einstellungen & Schlüssel
C('secrets', 'einstellungen', 'Schlüssel ändern', 'Discord, HypeRate, SMTP … – verdeckt im Terminal', 'secrets', geheim=True)
C('bungie', 'einstellungen', 'Bungie-Werte', 'D2 Nexus: API-Key, client_id, client_secret – verdeckt im Terminal', 'bungie', geheim=True)
C('certs', 'einstellungen', 'Zertifikate holen', "Let's-Encrypt-Zertifikate (erneut) holen", 'certs', lang=True)
C('musik-login', 'einstellungen', 'YouTube-Anmeldung (Musik)', 'Gerätecode-Anmeldung im Terminal (Zweitkonto)', 'musik-login neu', geheim=True)
C('musik-login-aus', 'einstellungen', 'YouTube-Anmeldung entfernen', 'Token löschen', 'musik-login aus', gefahr=True)
C('scripts', 'einstellungen', 'Eigene Skripte', 'Installierte eigene Skripte', 'scripts', nur_lesen=True)
C('scriptload', 'einstellungen', 'Skripte einspielen', 'Eigene Skripte aus server/scripts (Git) auf den Server', 'scriptload', lang=True)
# --- Dienste & Protokolle
C('logs', 'dienste', 'Protokoll', 'Letzte Zeilen eines verwalteten Dienstes (Geheimnisse geschwärzt)', 'logs {dienst} --zeilen={zeilen}',
  [P('dienst', 'unit', True, 'Dienst aus der Übersicht', quelle='dienste', muster=r'^[a-z0-9][a-z0-9@._-]{0,63}$'), INT('zeilen', 1, 2000, False, 'Zeilen (Standard 100)')], nur_lesen=True)
v, _, commit = (E('GN_UI_INFO', '') + ' ').partition(' ')
print(json.dumps({'v': int(E('GN_UI_V', '1')), 'script': {'version': v, 'commit': commit.strip() or None},
                  'gruppen': [{'id': g, 'titel': t, 'beschreibung': b} for g, t, b in GRUPPEN], 'befehle': CMDS}, ensure_ascii=False, indent=1))
PY
}
cmd_ui() {   # ghostnode ui-katalog | ui-status | logs DIENST [--zeilen=N]
    case "$CMD" in
        ui-katalog) ui_katalog ;;
        ui-status) ui_status ;;
        logs|protokolle) ui_logs "${ARGS[@]}" ;;
    esac
}
# <<< gn-uikatalog
