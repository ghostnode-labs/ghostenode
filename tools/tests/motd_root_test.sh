#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für das Anmeldebild (Block „gn-motd“, Modul 60, und server/libexec/ghostnode-motd.py) – nur Attrappen in einem Wegwerf-Ordner:
# nichts unter /etc oder /var wird angefasst, kein Netz, kein PHP, keine Datenbank.
#  1. an/aus: Ubuntu-Hinweise nur ohne Ausführrecht (nie gelöscht), 90-updates-available/98-reboot-required bleiben, motd-news ENABLED=0,
#     „aus“ stellt Rechte + Dateien EXAKT wieder her, zweimal „an“ ändert nichts, „aus“ bleibt bei install/update aus.
#  2. Programm: Kopf, jede Warnung mit Attrappen-Dateien, keine Farben ohne Terminal/mit NO_COLOR, Farben im Terminal, Laufzeit, Code 0 auch
#     bei fehlenden/kaputten Dateien, keine Geheimnisse in der Ausgabe.
# Aufruf: bash tools/tests/motd_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd); SRC="$REPO/server/libexec/ghostnode-motd.py"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
bash -n "$REPO/server/module/60-motd.sh"; t $(( $? == 0 )) "bash -n Modul 60"
python3 -I -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "$SRC"; t $(( $? == 0 )) "Python übersetzt: ghostnode-motd.py"
head -n1 "$SRC" | grep -qx '#!/usr/bin/python3'; t $(( $? == 0 )) "Shebang /usr/bin/python3"
! grep -q '@[A-Z_]*@' "$SRC"; t $(( $? == 0 )) "keine Platzhalter im Programm"
grep -q 'subprocess.run' "$SRC" && [ "$(grep -c 'run(\[' "$SRC")" -le 3 ]; t $(( $? == 0 )) "Programm startet nur systemctl (kein PHP, kein git, kein Netz)"
n=$(grep -v '^ *#' "$SRC" | grep -ciE 'curl|wget|import .*(socket|urllib|http|sqlite3|requests)'); is "$n" 0 "Programm importiert kein Netz-/Datenbank-Modul"

# ---- 1. Modul laden
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"
GN_MOD_DIR=$REPO/server/module
eval "$(root_block motd)"
declare -F motd_an motd_aus motd_auto motd_status cmd_motd >/dev/null; t $(( $? == 0 )) "gn-motd-Block gefunden"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
gn_libexec_install() { install -m "$3" "${GN_MOD_DIR%/module}/libexec/$1" "$2"; }   # ohne chown (Test läuft nicht als root)
MOTD_DIR=$T/etc/update-motd.d; MOTD_FILE=$MOTD_DIR/05-ghostnode; MOTD_NEWS=$T/etc/default/motd-news
MOTD_STATE=$CONF_DIR/motd.state; MOTD_NEWS_ORIG=$CONF_DIR/motd-news.orig; MOTD_CONF=$CONF_DIR/motd.conf
mkdir -p "$MOTD_DIR" "$T/etc/default"
ubuntu() {   # legt Ubuntus Skripte mit unterschiedlichen Rechten an
    rm -rf "$MOTD_DIR"; mkdir -p "$MOTD_DIR"
    local n; for n in 00-header 10-help-text 50-motd-news 50-landscape-sysinfo 80-esm 88-esm-announce 91-contract-ux-info 80-livepatch 90-updates-available 98-reboot-required 85-fwupd; do printf '#!/bin/sh\necho %s\n' "$n" > "$MOTD_DIR/$n"; done
    chmod 755 "$MOTD_DIR"/*; chmod 775 "$MOTD_DIR/50-motd-news"; chmod 700 "$MOTD_DIR/88-esm-announce"
    printf '# motd-news\nENABLED=1\nURLS="https://motd.ubuntu.com"\nWAIT=5\n' > "$MOTD_NEWS"; chmod 644 "$MOTD_NEWS"; touch -d '2026-01-01 00:00:00' "$MOTD_NEWS"
    rm -f "$MOTD_STATE" "$MOTD_NEWS_ORIG" "$MOTD_CONF"
}
snap() { ( cd "$T/etc" && find update-motd.d default ghostnode -type f -printf '%p %m %T@\n' 2>/dev/null | LC_ALL=C sort; for f in default/motd-news; do [ -f "$f" ] && md5sum "$f"; done; cat update-motd.d/* 2>/dev/null | md5sum ); }
ubuntu; snap > "$T/orig.snap"
motd_an > /dev/null 2>&1; t $(( $? == 0 )) "an läuft"
[ -f "$MOTD_FILE" ] && [ -x "$MOTD_FILE" ] && [ "$(stat -c %a "$MOTD_FILE")" = 755 ]; t $(( $? == 0 )) "05-ghostnode vorhanden, 0755"
cmp -s "$SRC" "$MOTD_FILE"; t $(( $? == 0 )) "05-ghostnode = Programm"
for n in 00-header 10-help-text 50-motd-news 50-landscape-sysinfo 80-esm 88-esm-announce 91-contract-ux-info 80-livepatch 90-updates-available; do [ -f "$MOTD_DIR/$n" ] && [ ! -x "$MOTD_DIR/$n" ]; t $(( $? == 0 )) "$n abgeschaltet, nicht gelöscht"; done
for n in 98-reboot-required 85-fwupd; do [ -x "$MOTD_DIR/$n" ]; t $(( $? == 0 )) "$n bleibt"; done
grep -qx 'ENABLED=0' "$MOTD_NEWS" && grep -q '^URLS=' "$MOTD_NEWS"; t $(( $? == 0 )) "motd-news ENABLED=0, Rest unverändert"
[ "$(stat -c %a "$MOTD_STATE")" = 600 ]; t $(( $? == 0 )) "Zustandsdatei 0600"
grep -qE "^mode	775	$MOTD_DIR/50-motd-news$" "$MOTD_STATE" && grep -qE "^mode	700	$MOTD_DIR/88-esm-announce$" "$MOTD_STATE"; t $(( $? == 0 )) "ursprüngliche Rechte gemerkt"
# idempotent
snap > "$T/an1.snap"; cp "$MOTD_STATE" "$T/state1"
motd_an > /dev/null 2>&1; motd_an > /dev/null 2>&1; snap > "$T/an2.snap"
diff <(grep -v 'state\|motd.state' "$T/an1.snap") <(grep -v 'state\|motd.state' "$T/an2.snap") > /dev/null; t $(( $? == 0 )) "zweimal an ändert nichts (Dateien, Rechte, Inhalt)"
cmp -s "$T/state1" "$MOTD_STATE"; t $(( $? == 0 )) "zweimal an: Zustandsdatei unverändert (keine Doppelten)"
motd_auto > /dev/null 2>&1; cmp -s "$T/state1" "$MOTD_STATE"; t $(( $? == 0 )) "motd_auto (update) ist idempotent"
# aus: wie vorher
motd_aus > /dev/null 2>&1; t $(( $? == 0 )) "aus läuft"
snap > "$T/aus.snap"
diff <(grep -v '^ghostnode/' "$T/orig.snap" | grep -v ' ghostnode ') <(grep -v '^ghostnode/' "$T/aus.snap" | grep -v ' ghostnode ') > "$T/aus.diff"; t $(( $? == 0 )) "aus stellt Rechte, Dateien, Inhalt und Zeitstempel von motd-news EXAKT wieder her $(head -c 300 "$T/aus.diff")"
[ ! -e "$MOTD_FILE" ] && [ ! -e "$MOTD_STATE" ] && [ ! -e "$MOTD_NEWS_ORIG" ]; t $(( $? == 0 )) "aus entfernt 05-ghostnode, Zustand und Kopie"
for n in 00-header 10-help-text 50-motd-news 88-esm-announce; do [ "$(stat -c %a "$MOTD_DIR/$n")" = "$([ $n = 50-motd-news ] && echo 775 || { [ $n = 88-esm-announce ] && echo 700 || echo 755; })" ]; t $(( $? == 0 )) "$n: Rechte wie vorher"; done
# aus bleibt aus bei install/update
motd_auto > /dev/null 2>&1; [ ! -e "$MOTD_FILE" ] && [ -x "$MOTD_DIR/10-help-text" ]; t $(( $? == 0 )) "nach aus: install/update (motd_auto) schalten nicht wieder ein"
grep -q "^MOTD_AUS='1'$" "$MOTD_CONF"; t $(( $? == 0 )) "MOTD_AUS=1 in motd.conf"
motd_an > /dev/null 2>&1; [ -x "$MOTD_FILE" ] && ! grep -q MOTD_AUS "$MOTD_CONF" 2>/dev/null; t $(( $? == 0 )) "„an“ schaltet wieder ein und löscht die Abwahl"
motd_aus > /dev/null 2>&1; snap > "$T/aus2.snap"; diff <(grep -v '^ghostnode/' "$T/orig.snap" | grep -v ' ghostnode ') <(grep -v '^ghostnode/' "$T/aus2.snap" | grep -v ' ghostnode ') > /dev/null; t $(( $? == 0 )) "zweiter Durchlauf an/aus ebenfalls exakt"
# frisches System: auto schaltet ein; ohne motd-news-Datei: angelegt und bei aus wieder entfernt
ubuntu; rm -f "$MOTD_NEWS"; motd_auto > /dev/null 2>&1; [ -x "$MOTD_FILE" ] && grep -qx 'ENABLED=0' "$MOTD_NEWS"; t $(( $? == 0 )) "motd_auto schaltet auf frischem System ein (motd-news angelegt)"
motd_aus > /dev/null 2>&1; [ ! -e "$MOTD_NEWS" ] && [ ! -e "$MOTD_FILE" ]; t $(( $? == 0 )) "aus entfernt die angelegte motd-news wieder"
# motd-news ohne ENABLED-Zeile → angehängt, bei aus wie vorher
ubuntu; printf 'URLS=x\n' > "$MOTD_NEWS"; cp -p "$MOTD_NEWS" "$T/news.before"; motd_an > /dev/null 2>&1; grep -qx 'ENABLED=0' "$MOTD_NEWS"; t $(( $? == 0 )) "motd-news ohne ENABLED: ENABLED=0 ergänzt"
motd_aus > /dev/null 2>&1; cmp -s "$T/news.before" "$MOTD_NEWS"; t $(( $? == 0 )) "… und bei aus byte-gleich zurück"
# Zustandsdatei mit bösen Einträgen: nur gültige Pfade/Rechte werden angewendet
ubuntu; : > "$T/fremd"; chmod 600 "$T/fremd"; printf 'mode\t777\t%s\nmode\t4755\t%s/../fremd\nmode\t0755\t%s/a b\n' "$T/fremd" "$MOTD_DIR" "$MOTD_DIR" > "$MOTD_STATE"
motd_aus > /dev/null 2>&1; [ "$(stat -c %a "$T/fremd")" = 600 ]; t $(( $? == 0 )) "aus ändert nie Dateien außerhalb des MOTD-Ordners"
# Hilfe/Aufruf
ARGS=(foo); ( cmd_motd ) > "$T/x.out" 2>&1; grep -q 'Aufruf: ghostnode motd' "$OUT"; t $(( $? == 0 )) "unbekannte Unterbefehle → Aufruf-Hinweis"
ARGS=(status); ubuntu; motd_an >/dev/null 2>&1; : > "$OUT"; cmd_motd > /dev/null 2>&1; grep -q 'OK Anmeldebild: an' "$OUT"; t $(( $? == 0 )) "status zeigt an"

# ---- 2. Programm
B=$T/b; mkdir -p "$B/etc/ghostnode" "$B/var/lib/ghostnode" "$B/proc" "$B/var/backups/ghostnode" "$B/var/lib/update-notifier" "$B/etc/ghostnode"
NOW=1796000000   # feste Zeit (Dezember 2026)
printf 'DOMAIN='"'"'example.org'"'"'\nWEB_DIR='"'"'/var/www/ghostnode'"'"'\nDB_PASS='"'"'geheim-passwort-123'"'"'\n' > "$B/etc/ghostnode/setup.conf"
printf 'SMTP_PASS=top-secret-456\n' > "$B/etc/ghostnode/secrets.env"
printf '0.42 0.30 0.25 1/100 1\n' > "$B/proc/loadavg"; printf '5000.5 100.0\n' > "$B/proc/uptime"
printf 'MemTotal: 16000000 kB\nMemAvailable: 12000000 kB\n' > "$B/proc/meminfo"
printf 'ghosthost\n' > "$B/etc/hostname"
FAKE=$T/fakesysctl; cat > "$FAKE" <<'SC'
#!/bin/bash
case "$1" in
  list-unit-files) printf 'nginx.service enabled enabled\nmariadb.service enabled enabled\nphp8.4-fpm.service enabled enabled\nghostnode-bot.service enabled enabled\nghostnode-mastodon.service enabled enabled\nssh.service enabled enabled\n' ;;
  is-active) shift; shift; for u in "$@"; do case "$u" in ghostnode-bot.service) echo failed ;; *) echo active ;; esac; done; exit 3 ;;
esac
SC
chmod 755 "$FAKE"
python3 - "$B" "$NOW" <<'PY'
import json, sys, time
b, now = sys.argv[1], int(sys.argv[2])
json.dump({'host': 'ghosthost', 'domain': 'example.org', 'apt_upgradable': 7, 'versions': {'webseite': {'hash': 'abc1234', 'date': '2026-12-08T17:30:05+00:00', 'msg': 'x'}},
           'f2b': [{'jail': 'sshd', 'banned': ['1.2.3.4', '5.6.7.8'], 'total': 9}], 'mastodon': {'installed': True, 'containers': {'web': True, 'sidekiq': False}},
           'secret_token': 'GEHEIM-TOKEN-789'}, open(b + '/var/lib/ghostnode/status.json', 'w'))
PY
touch -d @$((NOW - 120)) "$B/var/lib/ghostnode/status.json"
printf '\n7 updates can be applied immediately.\n3 of these updates are standard security updates.\n' > "$B/var/lib/update-notifier/updates-available"
printf 'x' > "$B/var/backups/ghostnode/ghostnode-2026-12-08.tar.age"; touch -d @$((NOW - 3600)) "$B/var/backups/ghostnode/ghostnode-2026-12-08.tar.age"
printf '%s 0\n' $((NOW - 3600)) > "$B/var/lib/ghostnode/cron-backup.status"
runraw() { python3 "$SRC" --base "$B" --systemctl "$FAKE" --now "$NOW" --disk 1000:600 "$@"; }
run() { runraw --farbe aus "$@"; }
run < /dev/null > "$T/m.out" 2> "$T/m.err"; RC=$?
is "$RC" 0 "Programm: Code 0"
[ ! -s "$T/m.err" ]; t $(( $? == 0 )) "Programm: keine Fehlerausgabe"
cp "$T/m.out" "$T/m.show"
[ "$(wc -l < "$T/m.out")" -le 25 ]; t $(( $? == 0 )) "höchstens 25 Zeilen ($(wc -l < "$T/m.out"))"
grep -q 'GhostNode · ghosthost · example.org' "$T/m.out"; t $(( $? == 0 )) "Kopf: Host + Domain"
grep -q 'Webseite abc1234 · ' "$T/m.out"; t $(( $? == 0 )) "Kopf: Commit + Datum"
! grep -q '⚠' "$T/m.out"; t $(( $? == 0 )) "gesunder Zustand: keine Warnung ($(grep '⚠' "$T/m.out" | head -c 200))"
grep -q '✔ nginx' "$T/m.out" && grep -q '✔ mariadb' "$T/m.out" && grep -q '✔ php-fpm' "$T/m.out" && grep -q '✖ bot' "$T/m.out"; t $(( $? == 0 )) "Dienste: ✔/✖ je installiertem Dienst"
! grep -q 'apache2\|mailcow\|wings' "$T/m.out"; t $(( $? == 0 )) "nicht installierte Dienste fehlen"
grep -q '✖ mastodon 1/2' "$T/m.out"; t $(( $? == 0 )) "Mastodon-Container aus dem Zwischenspeicher"
grep -q 'Last 0.42 0.30 0.25' "$T/m.out" && grep -q 'RAM 3,8/15,3 GB' "$T/m.out" && grep -q 'Platte / 40 %' "$T/m.out" && grep -q 'Laufzeit 1 h 23 min' "$T/m.out"; t $(( $? == 0 )) "Last, RAM, Platte, Laufzeit"
grep -q 'Updates: 7 offen (3 Sicherheit)' "$T/m.out"; t $(( $? == 0 )) "Updates + Sicherheitsupdates aus dem Cache"
grep -q 'Backup .* · 1 KB' "$T/m.out" && grep -q 'fail2ban 2 gesperrt' "$T/m.out"; t $(( $? == 0 )) "Backup-Zeit/-Größe, fail2ban"
grep -q 'Schnellbefehle  ghostnode check · update · backup · bericht · mastodon status · hilfe' "$T/m.out"; t $(( $? == 0 )) "Schnellbefehle (mastodon status nur mit Mastodon)"
! grep -qE 'geheim-passwort-123|top-secret-456|GEHEIM-TOKEN-789' "$T/m.out"; t $(( $? == 0 )) "keine Geheimnisse in der Ausgabe"
# nur Befehle, die es im Root-Script gibt
for c in check update backup bericht mastodon hilfe; do grep -qE "^ *(    )?$c\)|[|( ]$c[|)]|^  $c " "$RSRC" || grep -q "^  $c " "$RSRC"; t $(( $? == 0 )) "Schnellbefehl „$c“ existiert im Root-Script"; done
# Warnungen einzeln
banner() { run "$@" < /dev/null 2>&1 | grep '⚠'; }
printf '{"panik": true, "wartung": false}' > "$B/var/lib/ghostnode/safety.json"; touch -d @$((NOW - 60)) "$B/var/lib/ghostnode/safety.json"
banner | grep -q 'Not-Aus (Panik) der Webseite ist AN'; t $(( $? == 0 )) "Warnung: Not-Aus"
printf '{"panik": false, "wartung": true}' > "$B/var/lib/ghostnode/safety.json"; touch -d @$((NOW - 60)) "$B/var/lib/ghostnode/safety.json"
banner | grep -q 'Wartungsmodus'; t $(( $? == 0 )) "Warnung: Wartungsmodus"
touch -d @$((NOW - 7200)) "$B/var/lib/ghostnode/safety.json"; banner | grep -q 'Wartungsmodus'; t $(( $? != 0 )) "veralteter Zwischenspeicher (> 30 min) wird ignoriert"
rm -f "$B/var/lib/ghostnode/safety.json"
touch "$B/etc/ghostnode/update-sperre"; banner | grep -q 'Update-Freigabe gesperrt (nach Not-Aus) – aufheben: ghostnode freigabe sperre aus'; t $(( $? == 0 )) "Warnung: update-sperre"; rm -f "$B/etc/ghostnode/update-sperre"
bkage() { touch -d @$((NOW - $1 * 3600)) "$B/var/backups/ghostnode/ghostnode-2026-12-08.tar.age"; printf '%s 0\n' $((NOW - $1 * 3600)) > "$B/var/lib/ghostnode/cron-backup.status"; }
bkage 27; banner | grep -q 'Letztes Backup ist 27 h alt'; t $(( $? == 0 )) "Warnung: Backup älter als 26 h"
bkage 25; banner | grep -q 'Backup'; t $(( $? != 0 )) "25 h alt: keine Warnung"
bkage 1
printf '%s 1\n' $((NOW - 3600)) > "$B/var/lib/ghostnode/cron-backup.status"; banner | grep -q 'Letztes Backup fehlgeschlagen (Code 1'; t $(( $? == 0 )) "Warnung: Backup fehlgeschlagen"
printf '%s 3\n' $((NOW - 3600)) > "$B/var/lib/ghostnode/cron-backup.status"; banner | grep -q 'unvollständig (Code 3'; t $(( $? == 0 )) "Warnung: Backup unvollständig (Code 3)"
printf '%s 0\n' $((NOW - 3600)) > "$B/var/lib/ghostnode/cron-backup.status"
banner --disk 1000:140 | grep -q 'Platte / ist zu 86 % voll'; t $(( $? == 0 )) "Warnung: Platte 86 %"
banner --disk 1000:150 | grep -q 'Platte'; t $(( $? != 0 )) "Platte genau 85 %: keine Warnung (erst über 85 %)"
touch "$B/var/run/reboot-required" 2>/dev/null || { mkdir -p "$B/var/run"; touch "$B/var/run/reboot-required"; }; banner | grep -q 'Neustart nötig'; t $(( $? == 0 )) "Warnung: Neustart nötig"; rm -f "$B/var/run/reboot-required"
rm -f "$B/var/backups/ghostnode/"*; rm -f "$B/var/lib/ghostnode/cron-backup.status"; banner | grep -q 'Noch kein Backup'; t $(( $? == 0 )) "Warnung: noch kein Backup (Ordner leer)"
# Warnungen stehen vor den Diensten
printf '{"panik": true, "wartung": false}' > "$B/var/lib/ghostnode/safety.json"; touch -d @$((NOW - 60)) "$B/var/lib/ghostnode/safety.json"
run < /dev/null 2>&1 | awk '/⚠/ {w=NR} /Dienste/ {d=NR} END {exit !(w && d && w < d)}'; t $(( $? == 0 )) "Warnungen stehen vor den Diensten"
rm -f "$B/var/lib/ghostnode/safety.json"
# Farben
runraw < /dev/null > "$T/c.out" 2>&1; grep -q $'\033\[1;36m' "$T/c.out"; t $(( $? == 0 )) "Standard (pam_motd, keine Terminal): Farben an"
run --farbe aus < /dev/null > "$T/c.out" 2>&1; ! grep -q $'\033' "$T/c.out"; t $(( $? == 0 )) "--farbe aus: keine Farbcodes"
NO_COLOR=1 python3 "$SRC" --base "$B" --systemctl "$FAKE" --now "$NOW" < /dev/null | grep -q $'\033'; t $(( $? != 0 )) "NO_COLOR: keine Farbcodes"
printf "MOTD_FARBE='0'\n" > "$B/etc/ghostnode/motd.conf"; runraw < /dev/null > "$T/c.out" 2>&1; ! grep -q $'\033' "$T/c.out"; t $(( $? == 0 )) "MOTD_FARBE=0 in motd.conf: keine Farbcodes"
printf "MOTD_FARBE='1'\n" > "$B/etc/ghostnode/motd.conf"; runraw < /dev/null > "$T/c.out" 2>&1; grep -q $'\033' "$T/c.out"; t $(( $? == 0 )) "MOTD_FARBE=1: Farben"; rm -f "$B/etc/ghostnode/motd.conf"
cat > "$T/ptyrun.py" <<'PY'
import os, pty, sys, select
env = dict(os.environ); env.pop('NO_COLOR', None)
if sys.argv[1] == 'nocolor': env['NO_COLOR'] = '1'
env['TERM'] = 'xterm'
pid, fd = pty.fork()
if pid == 0:
    os.execvpe('python3', ['python3'] + sys.argv[2:], env)
out = b''
while True:
    try:
        r, _, _ = select.select([fd], [], [], 10)
        if not r: break
        d = os.read(fd, 4096)
        if not d: break
        out += d
    except OSError: break
os.waitpid(pid, 0)
sys.stdout.buffer.write(out)
PY
python3 "$T/ptyrun.py" color "$SRC" --base "$B" --systemctl "$FAKE" --now "$NOW" --disk 1000:600 > "$T/pty.out"; grep -q $'\033\[1;36m' "$T/pty.out"; t $(( $? == 0 )) "im Terminal: cyan/gold-Farben"
python3 "$T/ptyrun.py" nocolor "$SRC" --base "$B" --systemctl "$FAKE" --now "$NOW" --disk 1000:600 > "$T/pty2.out"; ! grep -q $'\033' "$T/pty2.out" && [ -s "$T/pty2.out" ]; t $(( $? == 0 )) "Terminal + NO_COLOR: keine Farbcodes"
# Laufzeit
s=$(date +%s%N); run < /dev/null > /dev/null 2>&1; e=$(date +%s%N); ms=$(( (e - s) / 1000000 ))
t $(( ms < 1000 )) "Laufzeit unter 1 s (${ms} ms)"
# fehlende/kaputte Dateien: immer Code 0 und eine Ausgabe
E=$T/leer; mkdir -p "$E"; python3 "$SRC" --base "$E" --systemctl /nicht/da > "$T/e.out" 2> "$T/e.err"; RC=$?; is "$RC" 0 "leerer Baum: Code 0"; grep -q 'GhostNode' "$T/e.out"; t $(( $? == 0 )) "leerer Baum: Kopf wird trotzdem gezeigt"
[ ! -s "$T/e.err" ]; t $(( $? == 0 )) "leerer Baum: keine Fehlerausgabe"
K=$T/kaputt; cp -r "$B" "$K"; printf '{kaputt' > "$K/var/lib/ghostnode/status.json"; printf 'x y z' > "$K/proc/loadavg"; printf '\xff\xfe' > "$K/proc/meminfo"; printf 'nicht json' > "$K/var/lib/ghostnode/safety.json"; printf 'abc' > "$K/var/lib/ghostnode/cron-backup.status"
python3 "$SRC" --base "$K" --systemctl "$FAKE" > "$T/k.out" 2> "$T/k.err"; RC=$?; is "$RC" 0 "kaputte Dateien: Code 0"; [ ! -s "$T/k.err" ]; t $(( $? == 0 )) "kaputte Dateien: keine Fehlerausgabe"
printf '#!/bin/sh\nsleep 30\n' > "$T/slow"; chmod 755 "$T/slow"; s=$(date +%s); python3 "$SRC" --base "$B" --systemctl "$T/slow" > "$T/s.out" 2>&1; RC=$?; e=$(date +%s)
is "$RC" 0 "hängendes systemctl: Code 0"; t $(( e - s <= 7 )) "hängendes systemctl: Abbruch nach höchstens ~5 s ($((e - s)) s)"
grep -q 'GhostNode' "$T/s.out"; t $(( $? == 0 )) "hängendes systemctl: Ausgabe trotzdem"
# Steuerzeichen aus Dateien werden nicht ausgegeben
printf '{"host": "evil\\u001b[31mhost", "versions": {"webseite": {"hash": "ab\\u001b]0;x\\u0007c", "date": "x"}}}' > "$K/var/lib/ghostnode/status.json"; touch -d @$((NOW - 60)) "$K/var/lib/ghostnode/status.json"
python3 "$SRC" --base "$K" --systemctl "$FAKE" --now "$NOW" --farbe aus < /dev/null 2>&1 | grep -q $'\033'; t $(( $? != 0 )) "Steuerzeichen aus Dateien erscheinen nie in der Ausgabe"
# Farb-Befehl + vorschau über das Kommando
MOTD_CONF=$T/farbe.conf; ARGS=(farbe aus); cmd_motd > /dev/null 2>&1; grep -qx "MOTD_FARBE='0'" "$MOTD_CONF"; t $(( $? == 0 )) "farbe aus schreibt MOTD_FARBE=0"
ARGS=(farbe an); cmd_motd > /dev/null 2>&1; grep -qx "MOTD_FARBE='1'" "$MOTD_CONF" && [ "$(grep -c MOTD_FARBE "$MOTD_CONF")" = 1 ]; t $(( $? == 0 )) "farbe an ersetzt den Wert (ein Eintrag)"
MOTD_CONF=$CONF_DIR/motd.conf
ARGS=(vorschau); ubuntu; motd_an > /dev/null 2>&1; cmd_motd < /dev/null > "$T/v.out" 2>&1; grep -q 'GhostNode' "$T/v.out" && ! grep -q $'\033' "$T/v.out"; t $(( $? == 0 )) "ghostnode motd vorschau zeigt das Bild, ohne Terminal ohne Farbcodes"

echo "motd_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
