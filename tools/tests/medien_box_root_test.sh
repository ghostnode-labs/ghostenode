#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-medienbox“ (server/module/79-medien-box.sh) – nur Attrappen, alle Pfade in einem Wegwerf-Ordner.
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
ok() { if "$@" >/dev/null 2>&1; then echo 1; else echo 0; fi; }
has() { grep -qE -- "$2" "$1"; }

t "$(ok bash -n "$HERE/../../server/module/79-medien-box.sh")" "bash -n 79-medien-box.sh"
t "$(ok has "$RSRC" '^gn_modul_ok 79-medien-box\.sh && \. "\$GN_MOD_DIR/79-medien-box\.sh"')" "Modul geladen"
t "$(ok has "$RSRC" '^    medien-box\) \[ -f "\$CONF" \].*cmd_medien_box ;;')" "Befehl verdrahtet"
[ "$(grep -cE '^        mbx_auto ' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update legen den Timer an"

WEB_DIR=$T/web; APP_USER=www-test; HAS_SYSTEMD=1; MBX_UNIT_DIR=$T/systemd
mkdir -p "$WEB_DIR/tools" "$MBX_UNIT_DIR"; : > "$WEB_DIR/tools/medien-box.php"
eval "$(root_block medienbox)"
declare -F mbx_auto mbx_service_text mbx_timer_text cmd_medien_box >/dev/null; t $(( $? == 0 )) "Block gefunden"
LOG=$T/log; : > "$LOG"
want() { [ "$1" = web ] && [ "${WEB:-1}" = 1 ]; }; systemctl() { echo "systemctl $*" >> "$LOG"; }
warn() { echo "WARN $*" >> "$LOG"; }; die() { echo "DIE $*" >> "$LOG"; exit 1; }; install_quiet() { :; }; is_active() { return 0; }; c_b=; c_0=
WEB=0 mbx_auto; t $(( $? == 0 )) "ohne Webseiten-Rolle: ok"
[ ! -e "$MBX_UNIT_DIR/ghostnode-medien-box.timer" ]; t $(( $? == 0 )) "ohne Webseiten-Rolle: kein Timer"
mbx_auto; t $(( $? == 0 )) "mbx_auto"
S=$MBX_UNIT_DIR/ghostnode-medien-box.service; TI=$MBX_UNIT_DIR/ghostnode-medien-box.timer
t "$(ok has "$S" '^User=www-test$')" "Dienst läuft als Webseiten-Benutzer"
t "$(ok has "$S" "^ExecStart=.*php $WEB_DIR/tools/medien-box\.php lauf$")" "ruft den Lauf auf"
for k in NoNewPrivileges=true ProtectSystem=strict ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= "ReadWritePaths=$WEB_DIR/data"; do t "$(ok has "$S" "^$k\$")" "Härtung $k"; done
! grep -qiE 'password|passwort|EnvironmentFile' "$S"; t $(( $? == 0 )) "keine Zugangsdaten in der Dienst-Datei"
t "$(ok has "$TI" '^OnUnitInactiveSec=1min$')" "Timer"
t "$(ok has "$LOG" 'systemctl enable --now ghostnode-medien-box.timer')" "Timer eingeschaltet"
runuser() { echo "runuser $*" >> "$LOG"; }
ARGS=(); cmd_medien_box >/dev/null 2>&1; t $(( $? == 0 )) "status läuft"
t "$(ok has "$LOG" "runuser -u www-test -- php $WEB_DIR/tools/medien-box.php status")" "Stand als Webseiten-Benutzer"
( ARGS=(einrichten); cmd_medien_box ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl abgelehnt"
echo "Medien-Galerie Storage Box (Root): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
