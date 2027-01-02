#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016,SC2329
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-skysicherung“ (server/module/93-zusatz93.sh) – nur Attrappen: systemctl/runuser/install/chown sind Platzhalter,
# alle Pfade in einem Wegwerf-Ordner. Aufruf: bash tools/tests/sky_sicherung_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
M=$HERE/../../server/module/93-zusatz93.sh

bash -n "$M"; t $(( $? == 0 )) "bash -n 93-zusatz93.sh"
has "$RSRC" '^gn_modul_ok 93-zusatz93\.sh && \. "\$GN_MOD_DIR/93-zusatz93\.sh"'; t $(( $? == 0 )) "Modul geladen"
[ "$(grep -cE '^        skys_auto ' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update richten ein"
has "$RSRC" 'declare -F skys_check >/dev/null && want web && skys_check'; t $(( $? == 0 )) "ghostnode check prüft mit"
has "$HERE/../../inc/modules/sky_sicherung.php" "^const SKYS_DIR = '/var/lib/ghostnode-zusatz93';" && has "$M" '^SKYS_DATA=\$\{SKYS_DATA:-/var/lib/ghostnode-zusatz93\}'; t $(( $? == 0 )) "Webseite und Server nennen denselben Ordner"

CONF_DIR=$T/etc; WEB_DIR=$T/web; APP_USER=www-test; HAS_SYSTEMD=1; SKYS_UNIT_DIR=$T/systemd; SKYS_DATA=$T/var/sich
mkdir -p "$CONF_DIR" "$WEB_DIR/tools" "$SKYS_UNIT_DIR" "$T/var"; : > "$WEB_DIR/tools/zusatz93.php"
eval "$(root_block skysicherung)"
declare -F skys_auto skys_check skys_service_text skys_timer_text skys_hook_text >/dev/null; t $(( $? == 0 )) "Block gefunden"
LOG=$T/log; : > "$LOG"
want() { [ "$1" = web ] && [ "${WEB:-1}" = 1 ]; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; chown() { echo "chown $*" >> "$LOG"; }
install() { echo "install $*" >> "$LOG"; mkdir -p "${@: -1}"; }
ok() { echo "OK $*" >> "$LOG"; }; warn() { echo "WARN $*" >> "$LOG"; }; fail() { echo "FAIL $*" >> "$LOG"; }; is_active() { return "${INAKTIV:-0}"; }

WEB=0 skys_auto; t $(( $? == 0 )) "ohne Webseiten-Rolle: ok"
[ ! -e "$SKYS_UNIT_DIR/ghostnode-zusatz93.timer" ] && [ ! -e "$SKYS_DATA" ]; t $(( $? == 0 )) "ohne Webseiten-Rolle: nichts angelegt"
skys_auto; t $(( $? == 0 )) "skys_auto"
S=$SKYS_UNIT_DIR/ghostnode-zusatz93.service; A=$SKYS_UNIT_DIR/ghostnode-zusatz93-auftrag.service
TI=$SKYS_UNIT_DIR/ghostnode-zusatz93.timer; AT=$SKYS_UNIT_DIR/ghostnode-zusatz93-auftrag.timer; H=$CONF_DIR/backup.d/zusatz93.sh
has "$LOG" "install -d -m 0700 -o www-test -g www-test $SKYS_DATA"; t $(( $? == 0 )) "Ordner 0700, Webseiten-Benutzer"
has "$S" "^User=www-test$" && has "$S" "^ExecStart=.*php $WEB_DIR/tools/zusatz93\.php taeglich$" && has "$A" "zusatz93\.php auftrag$"; t $(( $? == 0 )) "Dienste laufen als Webseiten-Benutzer"
for k in NoNewPrivileges=true ProtectSystem=strict ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= "ReadWritePaths=$SKYS_DATA" UMask=0077; do has "$S" "^$k\$" && has "$A" "^$k\$"; t $(( $? == 0 )) "Härtung $k"; done
for k in Nice=10 IOSchedulingClass=idle CPUWeight=20 CPUQuota=50% IOWeight=10 MemoryMax=1G; do has "$S" "^$k\$" && has "$A" "^$k\$"; t $(( $? == 0 )) "Last klein: $k"; done
[ "$(grep -c '^ReadWritePaths=' "$S")" = 1 ]; t $(( $? == 0 )) "Schreibrecht nur auf den Sicherungsordner"
! grep -qiE 'password|passwort|EnvironmentFile' "$S" "$A"; t $(( $? == 0 )) "keine Zugangsdaten in den Dienst-Dateien"
has "$A" "^ConditionPathExists=$SKYS_DATA/auftrag$" && ! has "$S" '^ConditionPathExists'; t $(( $? == 0 )) "Auftrags-Dienst nur mit Auftrag"
has "$TI" '^OnCalendar=\*-\*-\* 14:05:00 Europe/Berlin$' && has "$TI" '^RandomizedDelaySec=3h$' && has "$AT" '^OnCalendar=minutely$'; t $(( $? == 0 )) "täglich mit Zufallsverzögerung (14–17 Uhr), Aufträge jede Minute"
! command -v systemd-analyze >/dev/null 2>&1 || systemd-analyze calendar '*-*-* 14:05:00 Europe/Berlin' >/dev/null 2>&1; t $(( $? == 0 )) "Zeitangabe gültig"
has "$LOG" 'systemctl enable --now ghostnode-zusatz93.timer' && has "$LOG" 'systemctl enable --now ghostnode-zusatz93-auftrag.timer'; t $(( $? == 0 )) "Timer eingeschaltet"
bash -n "$H" && [ "$(stat -c %a "$H")" = 640 ]; t $(( $? == 0 )) "Backup-Haken 0640, gültig"
[ -f "$H" ] && ! basename "$SKYS_HOOK" | grep -qiE 'sky|sicherung'; t $(( $? == 0 )) "Name des Backup-Hakens ist neutral (die Zentrale zeigt ihn)"
! grep -qiE 'bluesky|sky-sicherung\.(sh|tar)' "$H"; t $(( $? == 0 )) "… auch im Kopf und im Archiv-Teil"

# Haken im Backup: die neuesten 3 Stände + Stand-Dateien, nie die Bilder
runuser() { echo "runuser ${1} ${2} ${3} ${4}" >> "$LOG"; shift 3; "$@"; }
W=$T/w; mkdir -p "$W"; ZUSATZ93_BACKUP_FEHLER=0
( . "$H" ); t $(( $? == 0 )) "ohne Stand: nichts"; [ ! -e "$W/zusatz93.tar" ]; t $(( $? == 0 )) "… kein Archiv"
mkdir -p "$SKYS_DATA/repo" "$SKYS_DATA/blobs"; echo '{}' > "$SKYS_DATA/stand.json"; echo '{}' > "$SKYS_DATA/einstellungen.json"
for d in 20261001 20261101 20261201 20261231 20270101; do echo "c$d" > "$SKYS_DATA/repo/$d-140500.car"; echo '{}' > "$SKYS_DATA/repo/$d-140500.json"; done
echo b > "$SKYS_DATA/blobs/bbild"; echo x > "$SKYS_DATA/repo/.tmp-1"; echo k > "$SKYS_DATA/repo/20270102-140500.defekt"
inhalt() { tar -tf "$W/zusatz93.tar" | sort | tr '\n' ' '; }
. "$H"; [ "$ZUSATZ93_BACKUP_FEHLER" = 0 ] && [ "$(inhalt)" = 'einstellungen.json repo/20261201-140500.car repo/20261201-140500.json repo/20261231-140500.car repo/20261231-140500.json repo/20270101-140500.car repo/20270101-140500.json stand.json ' ]; t $(( $? == 0 )) "Archiv: nur die 3 neuesten Stände + Stand, keine blobs, keine Reste ($(inhalt))"
has "$LOG" '^runuser -u www-test -- bash'; t $(( $? == 0 )) "gelesen als Webseiten-Benutzer"
mkdir -p "$SKYS_DATA/weitere/aaaa/repo"; echo f > "$SKYS_DATA/weitere/aaaa/repo/20270103-140500.car"; echo '{"did":"x"}' > "$SKYS_DATA/weitere/aaaa/einstellungen.json"; echo '{}' > "$SKYS_DATA/vorschlag.json"
. "$H"; ! tar -tf "$W/zusatz93.tar" | grep -qE 'weitere|vorschlag|lauf'; t $(( $? == 0 )) "weitere Konten und Vorschlag gehen nie ins Server-Backup"
has "$H" '^ZUSATZ93_MAX=2147483648$'; t $(( $? == 0 )) "Obergrenze 2 GB"
has "$HERE/../../inc/modules/sky_sicherung.php" '^const SKYS_BACKUP_MAX = 2147483648;'; t $(( $? == 0 )) "… wie in der Webseite"
truncate -s 5000 "$SKYS_DATA/repo/20270101-140500.car"
sed 's/^ZUSATZ93_MAX=.*/ZUSATZ93_MAX=1000/' "$H" > "$T/h2"; out=$( . "$T/h2" 2>&1 )
[[ "$out" == *'passt nicht ins Backup'* ]] && [ "$(inhalt)" = 'einstellungen.json repo/20261201-140500.car repo/20261201-140500.json repo/20261231-140500.car repo/20261231-140500.json stand.json ' ]; t $(( $? == 0 )) "über der Grenze: weggelassen, mit Hinweis"
( runuser() { return 1; }; ZUSATZ93_BACKUP_FEHLER=0; . "$H" 2>/dev/null; [ "$ZUSATZ93_BACKUP_FEHLER" = 1 ] ); t $(( $? == 0 )) "Fehler im Haken wird gemeldet"
! grep -vE '^[[:space:]]*(#|ZUSATZ93_ORDNER=|if \[ -f)' "$H" | grep -E 'echo|_FEHLER' | grep -qiE 'bluesky|skys|sky-sicherung[^.]'; t $(( $? == 0 )) "Ausgaben und Fehlervariable des Hakens sind neutral"

# ghostnode check
ALTER=3600; timeout() { shift; "$@"; }; runuser() { echo "runuser $*" >> "$LOG"; printf '%s\n' "$ALTER"; }
: > "$LOG"; skys_check; has "$LOG" '^OK Optionaler Hintergrunddienst \(Modul 93\): letzter guter Lauf vor 1 Stunden' && ! has "$LOG" '^FAIL'; t $(( $? == 0 )) "check: frisch"
: > "$LOG"; ALTER=400000; skys_check; has "$LOG" '^FAIL Optionaler Hintergrunddienst \(Modul 93\): seit 4 Tagen'; t $(( $? == 0 )) "check: älter als 3 Tage → Fehler"
: > "$LOG"; ALTER=-; skys_check; ! has "$LOG" '^(OK|FAIL)'; t $(( $? == 0 )) "check: aus → nichts"
: > "$LOG"; ALTER='1; rm -rf /'; skys_check; ! has "$LOG" '^(OK|FAIL)'; t $(( $? == 0 )) "check: fremde Ausgabe wird nicht übernommen"
: > "$LOG"; ALTER=60; INAKTIV=1 skys_check; has "$LOG" '^FAIL .*Timer läuft nicht'; t $(( $? == 0 )) "check: Timer aus → Fehler"

# Abschalten: Dienste und Haken weg, Daten bleiben
: > "$LOG"; WEB=0 skys_auto
[ ! -e "$S" ] && [ ! -e "$A" ] && [ ! -e "$TI" ] && [ ! -e "$AT" ] && [ ! -e "$H" ] && [ -f "$SKYS_DATA/repo/20270101-140500.car" ]; t $(( $? == 0 )) "Webseiten-Rolle weg: aufgeräumt, Daten bleiben"
has "$LOG" 'systemctl disable --now ghostnode-zusatz93.timer' && has "$LOG" '^WARN .*\(Modul 93\) abgeschaltet'; t $(( $? == 0 )) "… mit Hinweis"

# M3: nichts, was in der Zentrale erscheint, nennt die Funktion
! grep -oE '(^|[^_])(warn|fail|ok) "[^"]*(\$\([^)]*\)[^"]*)*"' "$M" | grep -qiE 'bluesky|sky|sicherung|\$SKYS_(DATA|UNIT)'; t $(( $? == 0 )) "Meldungen des Moduls sind neutral"
! grep -E '^Description=' "$M" | grep -qiE 'bluesky|sky|sicherung'; t $(( $? == 0 )) "Beschreibungen der Dienste sind neutral"

# alles, was in Prozessanzeige, Backup-Reiter, Dienstlisten und Protokoll auftauchen kann
WEB=1; WEB_DIR=$T/web; SKYS_UNIT_DIR=$T/systemd2; mkdir -p "$SKYS_UNIT_DIR"
sichtbar=$(   # mit den Vorgaben des Moduls (ohne die Test-Pfade)
    unset SKYS_DATA SKYS_HOOK; eval "$(root_block skysicherung)"
    echo "$SKYS_DATA $SKYS_HOOK $(skys_units) $(skys_tool)"
    for a in taeglich auftrag; do skys_service_text $a; skys_timer_text $a; done
    skys_hook_text)
has <(printf "%s\n" "$sichtbar") '^/var/lib/ghostnode-zusatz93 ' && ! grep -vE '^[[:space:]]*#' <<<"${sichtbar//$T/}" | grep -qiE 'sky|sicherung'; t $(( $? == 0 )) "ExecStart, Ordner, Dienste, Timer, Haken und Archivname nennen weder „sky“ noch „sicherung“"
! ls "$HERE/../../tools" | grep -qiE 'sky.?sicherung'; t $(( $? == 0 )) "Programmdatei neutral"
! grep -rnE 'ghostnode-zusatz93|sky-sicherung|zusatz93\.php' "$HERE/../../server/libexec" "$HERE/../../server/lib" >/dev/null; t $(( $? == 0 )) "keine eigene Nennung in Agent-, Sudo- oder Dienstlisten"

# nie einem Verweis folgen
mkdir -p "$T/fremd"; SKYS_DATA=$T/var/link; ln -s "$T/fremd" "$SKYS_DATA"; : > "$LOG"; skys_auto
has "$LOG" '^WARN .*kein Ordner' && ! has "$LOG" '^install -d -m 0700'; t $(( $? == 0 )) "Verweis statt Ordner: nichts angelegt"

echo "Bluesky-Sicherung (Root): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
