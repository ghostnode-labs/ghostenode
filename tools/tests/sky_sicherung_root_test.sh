#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016,SC2329
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-skysicherung“ (server/module/93-sky-sicherung.sh) – nur Attrappen: systemctl/runuser/install/chown sind Platzhalter,
# alle Pfade in einem Wegwerf-Ordner. Aufruf: bash tools/tests/sky_sicherung_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
M=$HERE/../../server/module/93-sky-sicherung.sh

bash -n "$M"; t $(( $? == 0 )) "bash -n 93-sky-sicherung.sh"
has "$RSRC" '^gn_modul_ok 93-sky-sicherung\.sh && \. "\$GN_MOD_DIR/93-sky-sicherung\.sh"'; t $(( $? == 0 )) "Modul geladen"
[ "$(grep -cE '^        skys_auto ' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update richten ein"
has "$RSRC" 'declare -F skys_check >/dev/null && want web && skys_check'; t $(( $? == 0 )) "ghostnode check prüft mit"
has "$HERE/../../inc/modules/sky_sicherung.php" "^const SKYS_DIR = '/var/lib/ghostnode-sky-sicherung';" && has "$M" '^SKYS_DATA=\$\{SKYS_DATA:-/var/lib/ghostnode-sky-sicherung\}'; t $(( $? == 0 )) "Webseite und Server nennen denselben Ordner"

CONF_DIR=$T/etc; WEB_DIR=$T/web; APP_USER=www-test; HAS_SYSTEMD=1; SKYS_UNIT_DIR=$T/systemd; SKYS_DATA=$T/var/sich
mkdir -p "$CONF_DIR" "$WEB_DIR/tools" "$SKYS_UNIT_DIR" "$T/var"; : > "$WEB_DIR/tools/sky-sicherung.php"
eval "$(root_block skysicherung)"
declare -F skys_auto skys_check skys_service_text skys_timer_text skys_hook_text >/dev/null; t $(( $? == 0 )) "Block gefunden"
LOG=$T/log; : > "$LOG"
want() { [ "$1" = web ] && [ "${WEB:-1}" = 1 ]; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; chown() { echo "chown $*" >> "$LOG"; }
install() { echo "install $*" >> "$LOG"; mkdir -p "${@: -1}"; }
ok() { echo "OK $*" >> "$LOG"; }; warn() { echo "WARN $*" >> "$LOG"; }; fail() { echo "FAIL $*" >> "$LOG"; }; is_active() { return "${INAKTIV:-0}"; }

WEB=0 skys_auto; t $(( $? == 0 )) "ohne Webseiten-Rolle: ok"
[ ! -e "$SKYS_UNIT_DIR/ghostnode-sky-sicherung.timer" ] && [ ! -e "$SKYS_DATA" ]; t $(( $? == 0 )) "ohne Webseiten-Rolle: nichts angelegt"
skys_auto; t $(( $? == 0 )) "skys_auto"
S=$SKYS_UNIT_DIR/ghostnode-sky-sicherung.service; A=$SKYS_UNIT_DIR/ghostnode-sky-sicherung-auftrag.service
TI=$SKYS_UNIT_DIR/ghostnode-sky-sicherung.timer; AT=$SKYS_UNIT_DIR/ghostnode-sky-sicherung-auftrag.timer; H=$CONF_DIR/backup.d/sky-sicherung.sh
has "$LOG" "install -d -m 0700 -o www-test -g www-test $SKYS_DATA"; t $(( $? == 0 )) "Ordner 0700, Webseiten-Benutzer"
has "$S" "^User=www-test$" && has "$S" "^ExecStart=.*php $WEB_DIR/tools/sky-sicherung\.php taeglich$" && has "$A" "sky-sicherung\.php auftrag$"; t $(( $? == 0 )) "Dienste laufen als Webseiten-Benutzer"
for k in NoNewPrivileges=true ProtectSystem=strict ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= "ReadWritePaths=$SKYS_DATA" UMask=0077; do has "$S" "^$k\$" && has "$A" "^$k\$"; t $(( $? == 0 )) "Härtung $k"; done
[ "$(grep -c '^ReadWritePaths=' "$S")" = 1 ]; t $(( $? == 0 )) "Schreibrecht nur auf den Sicherungsordner"
! grep -qiE 'password|passwort|EnvironmentFile' "$S" "$A"; t $(( $? == 0 )) "keine Zugangsdaten in den Dienst-Dateien"
has "$A" "^ConditionPathExists=$SKYS_DATA/auftrag$" && ! has "$S" '^ConditionPathExists'; t $(( $? == 0 )) "Auftrags-Dienst nur mit Auftrag"
has "$TI" '^OnCalendar=\*-\*-\* 14:05:00 Europe/Berlin$' && has "$TI" '^RandomizedDelaySec=3h$' && has "$AT" '^OnUnitInactiveSec=1min$'; t $(( $? == 0 )) "täglich mit Zufallsverzögerung (14–17 Uhr), Aufträge jede Minute"
! command -v systemd-analyze >/dev/null 2>&1 || systemd-analyze calendar '*-*-* 14:05:00 Europe/Berlin' >/dev/null 2>&1; t $(( $? == 0 )) "Zeitangabe gültig"
has "$LOG" 'systemctl enable --now ghostnode-sky-sicherung.timer' && has "$LOG" 'systemctl enable --now ghostnode-sky-sicherung-auftrag.timer'; t $(( $? == 0 )) "Timer eingeschaltet"
bash -n "$H" && [ "$(stat -c %a "$H")" = 640 ]; t $(( $? == 0 )) "Backup-Haken 0640, gültig"

# Haken im Backup: Stände + Stand, nie die Bilder
runuser() { echo "runuser $*" >> "$LOG"; shift 3; "$@"; }
W=$T/w; mkdir -p "$W"; SKYS_BACKUP_FEHLER=0
( . "$H" ); t $(( $? == 0 )) "ohne Stand: nichts"; [ ! -e "$W/sky-sicherung.tar" ]; t $(( $? == 0 )) "… kein Archiv"
mkdir -p "$SKYS_DATA/repo" "$SKYS_DATA/blobs"; echo '{}' > "$SKYS_DATA/stand.json"; echo '{}' > "$SKYS_DATA/einstellungen.json"
echo c > "$SKYS_DATA/repo/20270101-140500.car"; echo b > "$SKYS_DATA/blobs/bbild"; echo x > "$SKYS_DATA/repo/.tmp-1"
. "$H"; [ "$SKYS_BACKUP_FEHLER" = 0 ] && [ "$(tar -tf "$W/sky-sicherung.tar" | sort | tr '\n' ' ')" = 'einstellungen.json repo/ repo/20270101-140500.car stand.json ' ]; t $(( $? == 0 )) "Archiv: CAR-Stände + Stand, keine blobs, keine Reste"
has "$LOG" '^runuser -u www-test -- tar'; t $(( $? == 0 )) "gelesen als Webseiten-Benutzer"
( runuser() { return 1; }; SKYS_BACKUP_FEHLER=0; . "$H" 2>/dev/null; [ "$SKYS_BACKUP_FEHLER" = 1 ] ); t $(( $? == 0 )) "Fehler im Haken wird gemeldet"

# ghostnode check
ALTER=3600; timeout() { shift; "$@"; }; runuser() { echo "runuser $*" >> "$LOG"; printf '%s\n' "$ALTER"; }
: > "$LOG"; skys_check; has "$LOG" '^OK Bluesky-Sicherung: letzte gute Sicherung vor 1 Stunden' && ! has "$LOG" '^FAIL'; t $(( $? == 0 )) "check: frisch"
: > "$LOG"; ALTER=400000; skys_check; has "$LOG" '^FAIL Bluesky-Sicherung: seit 4 Tagen'; t $(( $? == 0 )) "check: älter als 3 Tage → Fehler"
: > "$LOG"; ALTER=-; skys_check; ! has "$LOG" '^(OK|FAIL)'; t $(( $? == 0 )) "check: aus → nichts"
: > "$LOG"; ALTER='1; rm -rf /'; skys_check; ! has "$LOG" '^(OK|FAIL)'; t $(( $? == 0 )) "check: fremde Ausgabe wird nicht übernommen"
: > "$LOG"; ALTER=60; INAKTIV=1 skys_check; has "$LOG" '^FAIL .*Timer läuft nicht'; t $(( $? == 0 )) "check: Timer aus → Fehler"

# Abschalten: Dienste und Haken weg, Daten bleiben
: > "$LOG"; WEB=0 skys_auto
[ ! -e "$S" ] && [ ! -e "$A" ] && [ ! -e "$TI" ] && [ ! -e "$AT" ] && [ ! -e "$H" ] && [ -f "$SKYS_DATA/repo/20270101-140500.car" ]; t $(( $? == 0 )) "Webseiten-Rolle weg: aufgeräumt, Daten bleiben"
has "$LOG" 'systemctl disable --now ghostnode-sky-sicherung.timer' && has "$LOG" '^WARN .*bleiben in'; t $(( $? == 0 )) "… mit Hinweis"

# nie einem Verweis folgen
mkdir -p "$T/fremd"; SKYS_DATA=$T/var/link; ln -s "$T/fremd" "$SKYS_DATA"; : > "$LOG"; skys_auto
has "$LOG" '^WARN .*kein Ordner' && ! has "$LOG" '^install -d -m 0700'; t $(( $? == 0 )) "Verweis statt Ordner: nichts angelegt"

echo "Bluesky-Sicherung (Root): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
