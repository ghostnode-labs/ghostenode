#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-medienablage“ (server/module/78-medien-ablage.sh) – nur Attrappen: systemctl/runuser/install/chown sind Platzhalter,
# alle Pfade in einem Wegwerf-Ordner. Aufruf: bash tools/tests/medien_ablage_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$HERE/../../server/module/78-medien-ablage.sh"; t $(( $? == 0 )) "bash -n 78-medien-ablage.sh"
has "$RSRC" '^gn_modul_ok 78-medien-ablage\.sh && \. "\$GN_MOD_DIR/78-medien-ablage\.sh"' && has "$RSRC" '^    medien-ablage\) \[ -f "\$CONF" \].*cmd_medien_ablage ;;'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
[ "$(grep -cE '^        ma_auto ' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update legen den Timer an"

CONF_DIR=$T/etc; WEB_DIR=$T/web; APP_USER=www-test; HAS_SYSTEMD=1; MAB_UNIT_DIR=$T/systemd; MAB_BELEGT=$T/var/medien-ablage-belegt.json
mkdir -p "$CONF_DIR/cloud.d" "$CONF_DIR/speicher" "$CONF_DIR/import" "$WEB_DIR/tools" "$MAB_UNIT_DIR"; : > "$WEB_DIR/tools/medien-ablage.php"
NC_SP_ENV=$CONF_DIR/nextcloud-speicher.env; NC_CONF=$CONF_DIR/nextcloud.conf
SP_CLOUD_D=$CONF_DIR/cloud.d; SP_CLOUD_RCONF=$CONF_DIR/rclone.conf
printf "CLOUD_HOST='u1-sub1.your-storagebox.de'\nCLOUD_USER='u1-sub1'\nCLOUD_TYPE='sftp'\n" > "$CONF_DIR/cloud.d/box.conf"
echo "SP_USER='u1-sub2'" > "$CONF_DIR/speicher/speicher.conf"
echo "SPI_USER='u1-sub3'" > "$CONF_DIR/import/import.conf"
echo "NCS_USER='u1-sub4'" > "$NC_SP_ENV"
printf "NC_HB_USER='u1-sub5'\nNC_GEHEIM='nie-in-die-liste'\n" > "$NC_CONF"
echo "SP_PASS='nie-in-die-liste'" >> "$CONF_DIR/speicher/speicher.conf"
eval "$(root_func nc_sp_val)"; eval "$(root_func sp_backup_targets)"; eval "$(root_block medienablage)"
declare -F ma_auto ma_belegt_write ma_service_text ma_timer_text cmd_medien_ablage >/dev/null; t $(( $? == 0 )) "Block gefunden"
LOG=$T/log; : > "$LOG"
want() { [ "$1" = web ] && [ "${WEB:-1}" = 1 ]; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; chown() { echo "chown $*" >> "$LOG"; }
warn() { echo "WARN $*" >> "$LOG"; }; die() { echo "DIE $*" >> "$LOG"; exit 1; }; install_quiet() { :; }; is_active() { return 0; }; c_b=; c_0=

WEB=0 ma_auto; t $(( $? == 0 )) "ohne Webseiten-Rolle: ok"
[ ! -e "$MAB_UNIT_DIR/ghostnode-medien-ablage.timer" ]; t $(( $? == 0 )) "ohne Webseiten-Rolle: kein Timer"
ma_auto; t $(( $? == 0 )) "ma_auto"
S=$MAB_UNIT_DIR/ghostnode-medien-ablage.service; TI=$MAB_UNIT_DIR/ghostnode-medien-ablage.timer
has "$S" "^User=www-test$" && has "$S" "^ExecStart=.*php $WEB_DIR/tools/medien-ablage\.php lauf$"; t $(( $? == 0 )) "Dienst läuft als Webseiten-Benutzer"
for k in NoNewPrivileges=true ProtectSystem=strict ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= "ReadWritePaths=$WEB_DIR/data"; do has "$S" "^$k\$"; t $(( $? == 0 )) "Härtung $k"; done
! grep -qiE 'password|passwort|EnvironmentFile' "$S"; t $(( $? == 0 )) "keine Zugangsdaten in der Dienst-Datei"
has "$TI" '^OnUnitInactiveSec=1min$' && has "$LOG" 'systemctl enable --now ghostnode-medien-ablage.timer'; t $(( $? == 0 )) "Minuten-Timer eingeschaltet"
python3 -I -c 'import json,sys; u=json.load(open(sys.argv[1]))["users"]; assert sorted(u)==["u1-sub%d"%i for i in range(1,6)]; assert u["u1-sub1"].startswith("Backup")' "$MAB_BELEGT"; t $(( $? == 0 )) "Liste: alle vergebenen Sub-Accounts mit Zweck"
! grep -q 'nie-in-die-liste' "$MAB_BELEGT" && [ "$(stat -c %a "$MAB_BELEGT")" = 640 ] && has "$LOG" 'chown root:www-test'; t $(( $? == 0 )) "Liste ohne Geheimnisse, 0640 root:Webseite"

runuser() { echo "runuser $*" >> "$LOG"; }
ARGS=(); out=$(cmd_medien_ablage 2>&1); t $(( $? == 0 )) "status läuft"
has "$LOG" "runuser -u www-test -- php $WEB_DIR/tools/medien-ablage.php status"; t $(( $? == 0 )) "Stand wird als Webseiten-Benutzer gelesen"
( ARGS=(einrichten); cmd_medien_ablage ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl abgelehnt"

# umgekehrt: Backup, Zusatzspeicher, Import und GhostCloud nehmen den Zugang der Medien-Ablage nicht
timeout() { shift; "$@"; }; KONTO=u1-sub7
runuser() { echo "runuser $*" >> "$LOG"; printf '%s\n' "$KONTO"; return "${RRC:-0}"; }
[ "$(ma_konto)" = u1-sub7 ] && has "$LOG" "runuser -u www-test -- php $WEB_DIR/tools/medien-ablage.php konto"; t $(( $? == 0 )) "Zugang der Webseite wird als Webseiten-Benutzer gelesen"
( ma_conflict U1-SUB7 ) 2>"$T/e"; t $(( $? != 0 )) "derselbe Sub-Account abgelehnt (auch groß geschrieben)"; has "$T/e" 'Medien-Ablage'; t $(( $? == 0 )) "… mit Grund"
( ma_conflict u1-sub8 ) 2>/dev/null; t $(( $? == 0 )) "anderer Sub-Account erlaubt"
KONTO=-; [ -z "$(ma_konto)" ] && ( ma_conflict u1-sub7 ); t $(( $? == 0 )) "kein Zugang eingetragen: erlaubt"
KONTO='u1-sub7; rm -rf /'; ! ma_konto >/dev/null; t $(( $? == 0 )) "unerwartete Ausgabe der Webseite wird verworfen"
: > "$LOG"; RRC=1 KONTO=''; ( ma_conflict u1-sub7 ); t $(( $? == 0 )) "Webseite nicht lesbar: nur Warnung"; has "$LOG" 'WARN .*nicht prüfen'; t $(( $? == 0 )) "… und die steht da"
RRC=0; KONTO=u1-sub7; eval "$(root_func nc_sp_used_by)"
[[ "$(nc_sp_used_by u1-sub7 extern)" == Medien-Ablage* ]] && [ -z "$(nc_sp_used_by u1-sub8 extern)" ]; t $(( $? == 0 )) "GhostCloud erkennt den Zugang als vergeben"
M=$HERE/../../server/module
[ "$(grep -c 'ma_conflict "\$\(cu\|CLOUD_USER\)" || die' "$M/39-cloud.sh")" = 2 ] && has "$M/40-speicher.sh" 'ma_conflict "\$SP_USER" \|\| die' && has "$M/62-speicherimport.sh" 'ma_conflict "\$u" \|\| return 1'; t $(( $? == 0 )) "Backup-Kopie, Zusatzspeicher und Import prüfen mit"

# Namen: der Voice-Authenticator (MA_UNIT, lib/10-konstanten.sh) und die Medien-Ablage teilen sich nie eine Einheit
[ "$(cd "$HERE/../../server" && grep -hoE '^[A-Z][A-Z0-9_]+=' lib/*.sh | sort -u | grep -Fxf <(grep -hoE '^[A-Z][A-Z0-9_]+=' module/*.sh | sort -u))" = "" ]; t $(( $? == 0 )) "kein Modul überschreibt eine Konstante des Kerns"
( MA_UNIT=ghostnode-mumble-auth; eval "$(root_block medienablage)"; [ "$MA_UNIT" = ghostnode-mumble-auth ] ); t $(( $? == 0 )) "Name des Voice-Dienstes bleibt"
MA_UNIT=ghostnode-mumble-auth; MAB_STATE=$T/stand; mkdir -p "$MAB_STATE" "$MAB_UNIT_DIR/multi-user.target.wants"; : > "$MAB_STATE/status.json"; : > "$MAB_UNIT_DIR/$MA_UNIT.service"
ln -s ../ghostnode-medien-ablage.service "$MAB_UNIT_DIR/multi-user.target.wants/ghostnode-medien-ablage.service"; ok() { :; }; : > "$LOG"; ma_auto
has "$LOG" '^systemctl stop ghostnode-medien-ablage.service' && has "$LOG" '^systemctl restart ghostnode-mumble-auth' && [ ! -L "$MAB_UNIT_DIR/multi-user.target.wants/ghostnode-medien-ablage.service" ] && [ ! -e "$MAB_STATE" ] && has "$S" 'medien-ablage.php lauf$'; t $(( $? == 0 )) "Altlast: Einheit wieder frei, Voice-Dienst läuft unter eigenem Namen"
: > "$LOG"; ma_auto; ! has "$LOG" '^systemctl (stop|restart)'; t $(( $? == 0 )) "… nur einmal, danach nichts mehr"
# jeder Befehl mit eigenem Unterbefehl kommt an der Optionsprüfung vorbei (Liste aus dem Verteiler: alle, die einen cmd_-Block aufrufen)
sed -n '/^for a in "\$@"; do/,/^done/p' "$RSRC" > "$T/opt"; fehlt=
for c in $(sed -n '/^case "\$CMD" in/,$p' "$RSRC" | sed -nE 's/^    ([a-z0-9|-]+)\) .*cmd_[a-z_0-9]+.*/\1/p' | tr '|' '\n' | grep -vxE 'bericht|report|usedb|scripts|status|crons|olddb|migrate'); do
    grep -qE "(^|[ |(\"=])$c([ |)]|\\\$)" "$T/opt" || fehlt+=" $c"
done
echo "${fehlt:+ohne Freigabe in der Optionsprüfung:$fehlt}"; [ -z "$fehlt" ] && grep -q 'medien-ablage' "$T/opt"; t $(( $? == 0 )) "Unterbefehle werden für alle Befehle angenommen"

mkdir -p "$T/alt"; chmod 751 "$T/alt"; ( MAB_BELEGT=$T/alt/b.json; ma_belegt_write ); [ "$(stat -c %a "$T/alt")" = 751 ]; t $(( $? == 0 )) "vorhandener Ordner behält seine Rechte"
WEB=0 ma_auto; [ ! -e "$TI" ] && [ ! -e "$S" ] && has "$LOG" 'systemctl disable --now ghostnode-medien-ablage.timer'; t $(( $? == 0 )) "Webseiten-Rolle weg: Timer wird entfernt"

echo "Medien-Ablage (Root): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
