#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111,SC2329,SC2015
# Tests für den Block „gn-tgmedien“ (server/module/79-medien-telegram.sh) und den Dienst server/tgmedien/ – nur mit Attrappen: systemctl,
# systemd-creds, runuser, pip/venv und das Programm sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc,
# nie eine Verbindung zu Telegram.
#   bash tools/tests/tgmedien_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
ok_() { t $(( $? == 0 )) "$1"; }
has() { grep -qE -- "$2" "$1"; }
hasf() { grep -qF -- "$2" "$1"; }
SRV=$HERE/../../server
M=$SRV/module/79-medien-telegram.sh
bash -n "$M"; ok_ "bash -n Modul"
has "$RSRC" '^gn_modul_ok 79-medien-telegram\.sh && \. "\$GN_MOD_DIR/79-medien-telegram\.sh"'; ok_ "Modul geladen"
hasf "$RSRC" 'medien-telegram) [ -f "$CONF" ] || die'; ok_ "Befehl verteilt"
has "$RSRC" 'if mtg_installed; then \( mtg_install \) \|\| warn'; ok_ "ghostnode update zieht nur Eingerichtetes nach"
! grep -nE 'mtg_(install|auto)' "$RSRC" | grep -vE 'mtg_installed|^[0-9]+:mtg_install\(\)|install\|update\) mtg_install|\( mtg_install \)' | grep -q .; ok_ "nie von selbst eingerichtet"
! grep -v '^ *#' "$M" | grep -qE '(API_HASH|api_hash)=|--api-hash|--code=|--passwort'; ok_ "Geheimnisse nie als Argument"

# ---- Python (Attrappen-Client)
if command -v python3 >/dev/null 2>&1; then
    PYTHONDONTWRITEBYTECODE=1 timeout 120 python3 -m unittest discover -s "$HERE/tgmedien" > "$T/py.log" 2>&1; rc=$?
    [ "$rc" = 0 ] || tail -n 30 "$T/py.log"
    t $(( rc == 0 )) "Python-Tests (Positivliste, Kanalauswahl, Kennungen, FloodWait, Range)"
else echo "übersprungen: python3 fehlt"; fi

# ---- Block mit Attrappen
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
OUT=$T/out.log; : > "$OUT"; SVC=$T/svc.log; : > "$SVC"; CLI=$T/cli.log; : > "$CLI"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
want() { return 0; }; HAS_SYSTEMD=1; APP_USER=www-data; WEB_DIR=$T/web; c_b=''; c_0=''; ARGS=()
MTG_DIR=$T/opt/tgmedien; MTG_DATA=$T/var/ghostnode-tgmedien; MTG_UNIT_DIR=$T/units; MTG_SRC_DIR=$SRV/tgmedien
MTG_RUN=$T/run/ghostnode-tgmedien; MTG_TMP=$T/run/ghostnode-tgmedien-root
mkdir -p "$MTG_UNIT_DIR"
systemctl() { echo "$*" >> "$SVC"; [ -z "${SYSTEMCTL_FAIL:-}" ] || [[ "$*" != $SYSTEMCTL_FAIL ]]; }
is_active() { [ -f "$MTG_UNIT_DIR/$1" ]; }
svc_user() { echo "useradd $1" >> "$SVC"; }
install_quiet() { return 0; }
id() { case "$*" in "-gn www-data") echo www-data ;; "-u gn-tgmedien") [ -f "$T/benutzer" ] ;; *) command id "$@" ;; esac; }
userdel() { rm -f "$T/benutzer"; }
install() { local a=(); while [ $# -gt 0 ]; do case "$1" in -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done; command install "${a[@]}"; }
chown() { echo "chown $*" >> "$SVC"; }
python3() {   # venv-Attrappe; die Versionsabfragen gehen an das echte Python
    if [ "${1:-}" = -I ] && [ "${2:-}" = -m ] && [ "${3:-}" = venv ]; then
        mkdir -p "$4/bin" "$4/lib"
        printf '#!/usr/bin/env bash\necho "PIP $*" >> "%s"\nif [ -n "${PIP_FAIL:-}" ] && [[ "$*" == *requirements-1.* ]]; then exit 1; fi\nexit 0\n' "$CLI" > "$4/bin/python"; chmod 755 "$4/bin/python"; return 0
    fi
    command python3 "$@"
}
runuser() { echo "$*" >> "$T/runuser.log"; shift 3; "$@"; }
eval "$(root_block tgmedien)"
declare -F cmd_medien_telegram mtg_install mtg_login mtg_abmelden mtg_remove >/dev/null; ok_ "gn-tgmedien-Block gefunden"
fail() { echo "FAIL $*" >> "$OUT"; }
run() { ( set -Eeuo pipefail; "$@" ) >> "$OUT" 2>&1; }   # wie im Root-Script

mtg_pins_ok; ok_ "Sperrlisten passen zu den Summen im Script"
for f in "$SRV"/tgmedien/requirements-*.txt; do
    awk '/^#/ || /^$/ {next} !/--hash=sha256:[0-9a-f]{64}/ || $1 !~ /==/ {exit 1}' "$f"; ok_ "jedes Paket fest mit SHA-256 (${f##*/})"
done
grep -q "^VERSION = \"$MTG_VERSION\"\$" "$SRV/tgmedien/bibliothek.py"; ok_ "Version in bibliothek.py passt"
hasf "$HERE/../../docs/third-party.md" "Telethon $MTG_VERSION"; ok_ "docs/third-party.md nennt die Version"

mtg_installed; t $(( $? != 0 )) "zuerst nicht eingerichtet"
! run mtg_login; ok_ "login ohne Einrichtung abgelehnt"
PIP_FAIL=1 run mtg_install; t $(( $? != 0 )) "Paketfehler bricht ab"
[ ! -e "$MTG_DIR/venv" ] && [ ! -f "$MTG_UNIT_DIR/ghostnode-tgmedien.socket" ]; ok_ "nach Paketfehler nichts halb eingerichtet"
: > "$CLI"
run mtg_install; ok_ "install"
mtg_installed; ok_ "eingerichtet"
[ "$(grep -c -- '--require-hashes' "$CLI")" = 2 ] && ! grep '^PIP.*pip install' "$CLI" | grep -vq -- '--require-hashes --no-deps'; ok_ "nur mit --require-hashes --no-deps"
hasf "$CLI" '--no-build-isolation'; ok_ "Quellpaket mit festem Bau-Werkzeug"
S=$MTG_UNIT_DIR/ghostnode-tgmedien.service; K=$MTG_UNIT_DIR/ghostnode-tgmedien.socket
hasf "$K" 'ListenStream=/run/ghostnode-tgmedien/api.sock' && hasf "$K" 'SocketMode=0660' && hasf "$K" 'SocketGroup=www-data' && hasf "$K" 'SocketUser=gn-tgmedien'; ok_ "Socket nur Dienst + Webseiten-Gruppe"
! has "$K" 'ListenStream=[0-9]'; ok_ "kein Netz-Port"
for z in User=gn-tgmedien ProtectSystem=strict NoNewPrivileges=true ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= \
    ProtectProc=invisible MemoryDenyWriteExecute=true SystemCallFilter=@system-service LimitCORE=0 UMask=0077 StandardOutput=null; do
    grep -qxF -- "$z" "$S"; ok_ "Härtung: $z"
done
has "$S" "^InaccessiblePaths=-$WEB_DIR -$CONF_DIR -/var/backups " && ! has "$S" '^(SupplementaryGroups|ReadWritePaths)=|www-data'; ok_ "kein Zugriff auf Webseite und andere Dienste"
! hasf "$S" 'LoadCredentialEncrypted'; ok_ "ohne Zugang kein Credential"
! grep -rq 'ghostnode-tgmedien\|gn-tgmedien' "$SRV/libexec/ghostnode-backup.sh"; ok_ "Sitzung nicht im Backup"
[ "$MTG_DATA" != "${MTG_DATA#"$T"}" ] && has "$M" '^MTG_DATA=\$\{MTG_DATA:-/var/lib/ghostnode-tgmedien\}'; ok_ "Ablage unter /var/lib (nicht /etc/ghostnode)"

# ---- login/kanaele/abmelden: das Programm ist eine Attrappe
mtg_cli() {
    echo "CLI $*" >> "$CLI"
    case "$1" in
        login) [ -z "${LOGIN_FAIL:-}" ] || return 1; echo "Frage am Terminal"; printf '{"api_id":1,"api_hash":"GEHEIMHASH","session":"GEHEIMSITZUNG"}' >&3 ;;
        kanaele) cat <&3 > "$T/kanaele.zugang" ;;
        abmelden) [ -z "${LOGOUT_FAIL:-}" ] || return 1; cat <&3 >/dev/null ;;
        status) [ "${2:-}" != --pruefen ] || return "${PRUEF:-0}"; echo "  Auswahl:     0 sfw, 0 18" ;;
    esac
}
systemd-creds() {   # „verschlüsseln“ = umdrehen
    case "$1" in
        encrypt) [ -z "${NO_CREDS:-}" ] || return 1; rev ;;
        decrypt) rev ;;
    esac
}
export MTG_TEST_TTY=1
: > "$OUT"
leer() { [ -z "$(ls -A "$MTG_DATA")" ] && [ -z "$(ls -A "$MTG_TMP" 2>/dev/null)" ]; }
for creds in '' 1; do
    : > "$OUT"
    LOGIN_FAIL=1 NO_CREDS=$creds run mtg_login; t $(( $? != 0 )) "abgebrochene Anmeldung (${creds:+ohne }systemd-creds)"
    hasf "$OUT" 'nichts gespeichert'; ok_ "… mit Meldung unter set -e/pipefail"
    ! mtg_logged_in && leer; ok_ "… nichts gespeichert, keine Zwischendatei liegengeblieben"
done
# Verweise im Ordner des Dienst-Benutzers: nie folgen
echo "nur-root" > "$T/ziel"; ln -s "$T/ziel" "$MTG_DATA/zugang.cred"
! mtg_logged_in; ok_ "Verweis gilt nicht als Zugang"
! run mtg_secret; ok_ "Verweis wird nicht gelesen"
: > "$OUT"; ! run mtg_login && hasf "$OUT" 'nichts gespeichert' && [ "$(cat "$T/ziel")" = nur-root ] && [ -z "$(ls -A "$MTG_TMP")" ]; ok_ "Verweis am Ziel: abgelehnt, nichts durchgeschrieben"
rm -f "$MTG_DATA/zugang.cred"; ln -s "$T/ziel" "$MTG_DATA/zugang.cred.neu"
run mtg_login; ok_ "untergeschobener Verweis auf die Zwischendatei wird ersetzt"
[ "$(cat "$T/ziel")" = nur-root ] && [ ! -L "$MTG_DATA/zugang.cred" ] && [ "$(stat -c %a "$MTG_TMP")" = 700 ]; ok_ "… ohne durchzuschreiben; root-Ordner 0700"
rm -f "$MTG_DATA/zugang.cred"
run mtg_login; ok_ "login (mit systemd-creds)"
[ -s "$MTG_DATA/zugang.cred" ] && [ ! -e "$MTG_DATA/zugang.json" ] && [ "$(stat -c %a "$MTG_DATA/zugang.cred")" = 600 ]; ok_ "nur verschlüsselt, 0600"
hasf "$T/runuser.log" '-u gn-tgmedien -- sh -c'; ok_ "geschrieben als Dienst-Benutzer"
! grep -qE '^chown .*ghostnode-tgmedien/' "$SVC"; ok_ "root ändert dort keine Besitzer"
! grep -rq GEHEIM "$MTG_DATA" "$OUT" "$SVC" "$CLI" "$MTG_UNIT_DIR"; ok_ "Zugang weder im Klartext noch in Ausgabe/Protokoll/Unit"
grep -qxF "LoadCredentialEncrypted=zugang:$MTG_DATA/zugang.cred" "$S"; ok_ "Unit lädt das Credential"
! run mtg_login; ok_ "zweite Anmeldung erst nach abmelden"
run mtg_kanaele; ok_ "kanaele"
hasf "$T/kanaele.zugang" GEHEIMSITZUNG; ok_ "Zugang nur über die Pipe an das Programm"
ARGS=(status); run cmd_medien_telegram; hasf "$OUT" 'gespeichert (verschlüsselt)'; ok_ "status"
! grep -q GEHEIM "$OUT"; ok_ "status zeigt nichts Geheimes"
for f in "0:OK Optionaler Lese-Dienst läuft, Sitzung gültig" "2:WARN Optionaler Lese-Dienst: Sitzung abgelaufen" "1:FAIL Optionaler Lese-Dienst antwortet nicht"; do
    : > "$OUT"; PRUEF=${f%%:*} run mtg_check; hasf "$OUT" "${f#*:}"; ok_ "check: ${f#*:}"
done
! grep -qi telegram <(sed 's/ghostnode medien-telegram[^)]*//g' "$OUT"); ok_ "check neutral formuliert"
has "$RSRC" 'declare -F mtg_check >/dev/null && mtg_check'; ok_ "Teil von ghostnode check"
ARGS=(remove --ja); ! run cmd_medien_telegram; ok_ "remove erst nach abmelden"
ARGS=(abmelden); MTG_TEST_TTY='' ; ! run cmd_medien_telegram < /dev/null; ok_ "abmelden ohne Terminal und ohne --ja abgelehnt"
ARGS=(abmelden --ja); LOGOUT_FAIL=1 run cmd_medien_telegram; t $(( $? != 0 )) "Telegram lehnt ab"
mtg_logged_in; ok_ "dann bleibt alles"
: > "$MTG_DATA/kanaele.json"
run cmd_medien_telegram; ok_ "abmelden"
! mtg_logged_in && [ ! -e "$MTG_DATA/kanaele.json" ]; ok_ "lokale Dateien gelöscht"
! hasf "$S" LoadCredentialEncrypted; ok_ "Credential aus der Unit entfernt"
MTG_TEST_TTY=1; ARGS=()
NO_CREDS=1 run mtg_login; ok_ "login ohne systemd-creds"
[ -s "$MTG_DATA/zugang.json" ] && [ "$(stat -c %a "$MTG_DATA/zugang.json")" = 600 ]; ok_ "dann Datei 0600"
ARGS=(abmelden --ja --lokal); : > "$CLI"; run cmd_medien_telegram; ok_ "abmelden --lokal"
! grep -q 'CLI abmelden' "$CLI" && ! mtg_logged_in; ok_ "--lokal löscht nur hier"

# ---- an/aus/update/remove
ARGS=(aus); : > "$SVC"; run cmd_medien_telegram; [ -f "$CONF_DIR/medien-telegram.aus" ] && hasf "$SVC" 'disable --now ghostnode-tgmedien.socket'; ok_ "aus"
ARGS=(); : > "$OUT"; run mtg_check; hasf "$OUT" 'ausgeschaltet'; ok_ "check: ausgeschaltet"
ARGS=(); : > "$SVC"; run mtg_install; ! hasf "$SVC" 'enable ghostnode-tgmedien'; ok_ "update lässt ausgeschaltet aus"
ARGS=(an); : > "$SVC"; run cmd_medien_telegram; [ ! -f "$CONF_DIR/medien-telegram.aus" ] && hasf "$SVC" 'enable ghostnode-tgmedien.socket'; ok_ "an"
[ "$(find "$MTG_DIR" -maxdepth 1 -name 'venv-*' | wc -l)" = 1 ] && [ -f "$MTG_DIR/venv/app/dienst.py" ]; ok_ "genau ein venv samt Programm"
ARGS=(unsinn); ! run cmd_medien_telegram; ok_ "unbekannter Unterbefehl"
mkdir -p "$MTG_RUN"; : > "$MTG_RUN/api.sock"
: > "$OUT"; run mtg_check; ok_ "check nach an/aus"
ARGS=(remove --ja); run cmd_medien_telegram; ok_ "remove"
[ ! -e "$MTG_RUN" ] && [ ! -e "$MTG_TMP" ]; ok_ "/run aufgeräumt"
[ ! -e "$MTG_DIR" ] && [ ! -e "$MTG_DATA" ] && [ ! -e "$S" ] && [ ! -e "$K" ]; ok_ "alles weg"

echo "gn-tgmedien: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
