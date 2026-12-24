#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-videodl“ (server/module/86-video-dl.sh) – nur Attrappen: systemctl/runuser/setup_ytdlp sind Platzhalter,
# alle Pfade in einem Wegwerf-Ordner (kein systemd, kein Netz). Aufruf: bash tools/tests/video_dl_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$HERE/../../server/module/86-video-dl.sh"; t $(( $? == 0 )) "bash -n 86-video-dl.sh"
has "$RSRC" '^gn_modul_ok 86-video-dl\.sh && \. "\$GN_MOD_DIR/86-video-dl\.sh"' && has "$RSRC" '^    video-dl\) \[ -f "\$CONF" \].*cmd_video_dl ;;'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
[ "$(grep -cE '^        vdl_auto ' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update legen den Timer an"
has "$HERE/../../server/libexec/ghostnode-backup.sh" '--exclude=data/video-dl '; t $(( $? == 0 )) "heruntergeladene Videos kommen nie ins Backup"

CONF_DIR=$T/etc; WEB_DIR=$T/web; APP_USER=www-test; HAS_SYSTEMD=1; VDL_UNIT_DIR=$T/systemd
mkdir -p "$WEB_DIR/tools" "$VDL_UNIT_DIR"; : > "$WEB_DIR/tools/video-dl.php"
eval "$(root_block videodl)"
declare -F vdl_auto vdl_service_text vdl_timer_text cmd_video_dl >/dev/null; t $(( $? == 0 )) "Block gefunden"
LOG=$T/log; : > "$LOG"
want() { [ "$1" = web ] && [ "${WEB:-1}" = 1 ]; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; setup_ytdlp() { echo setup_ytdlp >> "$LOG"; return "${YRC:-0}"; }
warn() { echo "WARN $*" >> "$LOG"; }; die() { echo "DIE $*" >> "$LOG"; exit 1; }; is_active() { return 0; }; c_b=; c_0=

WEB=0 vdl_auto; t $(( $? == 0 )) "ohne Webseiten-Rolle: ok"
[ ! -e "$VDL_UNIT_DIR/ghostnode-video-dl.timer" ] && ! has "$LOG" setup_ytdlp; t $(( $? == 0 )) "ohne Webseiten-Rolle: kein Timer, kein yt-dlp"
vdl_auto; t $(( $? == 0 )) "vdl_auto"
has "$LOG" '^setup_ytdlp$'; t $(( $? == 0 )) "yt-dlp wird ohne Bot eingerichtet"
S=$VDL_UNIT_DIR/ghostnode-video-dl.service; TI=$VDL_UNIT_DIR/ghostnode-video-dl.timer
has "$S" "^User=www-test$" && has "$S" "^ExecStart=.*php $WEB_DIR/tools/video-dl\.php lauf$"; t $(( $? == 0 )) "Dienst läuft als Webseiten-Benutzer"
for k in NoNewPrivileges=true ProtectSystem=strict ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= "ReadWritePaths=$WEB_DIR/data"; do has "$S" "^$k\$"; t $(( $? == 0 )) "Härtung $k"; done
! grep -qiE 'password|passwort|EnvironmentFile|cookie' "$S"; t $(( $? == 0 )) "keine Zugangsdaten in der Dienst-Datei"
has "$TI" '^OnUnitInactiveSec=1min$' && has "$LOG" 'systemctl enable --now ghostnode-video-dl.timer'; t $(( $? == 0 )) "Minuten-Timer eingeschaltet"
: > "$LOG"; YRC=1 vdl_auto; t $(( $? == 0 )) "yt-dlp nicht ladbar: bricht nicht ab"; has "$LOG" '^WARN .*yt-dlp' && [ -e "$TI" ]; t $(( $? == 0 )) "… Warnung, Timer bleibt"

runuser() { echo "runuser $*" >> "$LOG"; }
ARGS=(); out=$(cmd_video_dl 2>&1); t $(( $? == 0 )) "status läuft"
has "$LOG" "runuser -u www-test -- php $WEB_DIR/tools/video-dl.php status"; t $(( $? == 0 )) "Stand wird als Webseiten-Benutzer gelesen"
( ARGS=(einrichten); cmd_video_dl ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl abgelehnt"

WEB=0 vdl_auto; [ ! -e "$TI" ] && [ ! -e "$S" ] && has "$LOG" 'systemctl disable --now ghostnode-video-dl.timer'; t $(( $? == 0 )) "Webseiten-Rolle weg: Timer wird entfernt"

echo "Video-Downloader (Root): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
