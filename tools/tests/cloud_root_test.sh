#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die optionale Cloud-Kopie der Backups in server/ghostnode-root.sh (Block „gn-cloud“) – nur mit Mocks:
# rclone ist ein Platzhalter-Script, das eine „Cloud“ in einem Wegwerf-Ordner nachbildet; kein Netz, keine echten Konten.
# Aufruf: bash tools/tests/cloud_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen (+ feste Versionen, save_kv), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
eval "$(sed -n '/^RCLONE_VERSION=/p; /^RCLONE_SHA256_AMD64=/p; /^RCLONE_SHA256_ARM64=/p; /^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-cloud/,/^# <<< gn-cloud/p' "$SCRIPT")"
declare -F cloud_upload cloud_prune cloud_setup cloud_status cloud_check cloud_rclone_install cloud_uploader_script cloud_backup_hook cmd_cloud >/dev/null; t $(( $? == 0 )) "gn-cloud-Block gefunden"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
CLOUD_OLD_CONF=$CONF_DIR/cloud.conf; CLOUD_OLD_STATUS=$T/var/lib/ghostnode/cloud.status; CLOUD_CONF_D=$CONF_DIR/cloud.d; CLOUD_STATUS_D=$T/var/lib/ghostnode/cloud.d
CLOUD_RCLONE_CONF=$CONF_DIR/rclone.conf
CLOUD_BACKUP_DIR=$T/backups; CLOUD_BIN=$T/bin/rclone; CLOUD_UPLOADER=$T/sbin/ghostnode-cloud-upload; CLOUD_RECIPIENTS=$CONF_DIR/backup-recipients.txt
mkdir -p "$CLOUD_BACKUP_DIR" "$T/bin" "$T/sbin" "$T/remote"

# ---- rclone-Platzhalter: protokolliert jeden Aufruf, „Cloud“ = $MOCK_ROOT/<ziel>/<pfad>
export MOCK_ROOT=$T/remote MOCK_LOG=$T/rclone.log; : > "$MOCK_LOG"
cat > "$CLOUD_BIN" <<'MOCK'
#!/bin/bash
cfg=
args=(); while [ $# -gt 0 ]; do case "$1" in --config) cfg=$2; shift 2 ;; *) args+=("$1"); shift ;; esac; done
echo "${args[*]}" >> "$MOCK_LOG"
path() { local r=${1%%:*} p=${1#*:}; echo "$MOCK_ROOT/$r/$p"; }
cmd=${args[0]}
case "$cmd" in
  version) echo "rclone v1.76.0"; echo "- os/version: mock" ;;
  copyto)
    { [ "${MOCK_FAIL_COPY:-0}" = 1 ] || [ "${MOCK_FAIL_REMOTE:-}" = "${args[2]%%:*}" ]; } && { echo "ERROR : Failed to copy: couldn't upload: token=ya29.GEHEIMTOKEN1234 invalid" >&2; exit 1; }
    d=$(path "${args[2]}"); mkdir -p "$(dirname "$d")"
    if [[ " ${args[*]} " == *" --immutable "* ]] && [ -e "$d" ] && ! cmp -s "${args[1]}" "$d"; then echo "ERROR : immutable file modified" >&2; exit 1; fi
    cp -p "${args[1]}" "$d"
    [ "${MOCK_TRUNC:-0}" = 1 ] && truncate -s 1 "$d"; exit 0 ;;
  lsf)
    fmt=tsp; sep=';'; tgt=; i=1
    while [ $i -lt ${#args[@]} ]; do case "${args[$i]}" in --format) i=$((i+1)); fmt=${args[$i]} ;; --separator) i=$((i+1)); sep=${args[$i]} ;; --files-only) ;; *) tgt=${args[$i]} ;; esac; i=$((i+1)); done
    d=$(path "$tgt"); [ -e "$d" ] || { echo "ERROR : directory not found" >&2; exit 3; }
    if [ -f "$d" ]; then files=("$d"); else files=(); for f in "$d"/*; do [ -f "$f" ] && files+=("$f"); done; fi
    for f in ${files[@]+"${files[@]}"}; do
      line=; for (( k=0; k<${#fmt}; k++ )); do c=${fmt:$k:1}; [ $k -gt 0 ] && line+=$sep
        case $c in t) if [ "${MOCK_BADTIME:-0}" = 1 ]; then line+=unbekannt; else line+=$(date -r "$f" '+%Y-%m-%d %H:%M:%S'); fi ;; s) line+=$(stat -c %s "$f") ;; p) line+=${f##*/} ;; esac; done
      echo "$line"
    done ;;
  deletefile) f=$(path "${args[1]}"); rm -- "${f:?}" ;;
  cat) cat "$(path "${args[1]}")" ;;
  listremotes) sed -n 's/^\[\(.*\)\]$/\1:/p' "$cfg" ;;
  config)
    if [ "${args[1]:-}" = show ]; then awk -v n="[${args[2]}]" '$0==n{f=1; print; next} /^\[/{f=0} f' "$cfg"; else echo "INTERAKTIV" ; fi ;;
  *) echo "unbekannt: $cmd" >&2; exit 2 ;;
esac
MOCK
chmod +x "$CLOUD_BIN"
calls() { grep -c "^$1" "$MOCK_LOG" || true; }
AGEHEAD=$'age-encryption.org/v1\n-> X25519 abcdefghijklmnopqrstuvwxyz0123456789ABCDEFG\nverschluesselt'
mkbk() { printf '%s %s\n' "${2:-$AGEHEAD}" "$1" > "$CLOUD_BACKUP_DIR/$1"; touch -d "$3" "$CLOUD_BACKUP_DIR/$1"; }

# ---- feste Version: Prüfsummen eingetragen, Installation verweigert bei Platzhalter/falscher Prüfsumme
[[ "$RCLONE_VERSION" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; t $(( $? == 0 )) "RCLONE_VERSION ist eine stabile Version"
[[ "$RCLONE_SHA256_AMD64" =~ ^[0-9a-f]{64}$ && "$RCLONE_SHA256_ARM64" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "SHA-256 für amd64 und arm64 eingetragen"
grep -q 'rclone.*MIT' "$HERE/../../server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md nennt rclone + Lizenz"
cloud_arch() { echo amd64; }
mkdir -p "$T/zip/rclone-$RCLONE_VERSION-linux-amd64"; printf '#!/bin/sh\necho "rclone %s"\n' "$RCLONE_VERSION" > "$T/zip/rclone-$RCLONE_VERSION-linux-amd64/rclone"; chmod +x "$T/zip/rclone-$RCLONE_VERSION-linux-amd64/rclone"
(cd "$T/zip" && zip -qr "$T/fake.zip" .)
DL_LOG=$T/dl.log; : > "$DL_LOG"
cloud_download() { echo "$1" >> "$DL_LOG"; cp "$T/fake.zip" "$2"; }
IB=$T/inst/rclone
( CLOUD_BIN=$IB; cloud_rclone_install ) 2>/dev/null; rc=$?
t $(( rc != 0 )) "falsche Prüfsumme → Installation abgelehnt"; [ ! -e "$IB" ] && [ ! -e "$IB.new" ]; t $(( $? == 0 )) "… und nichts installiert"
grep -qx "https://github.com/rclone/rclone/releases/download/$RCLONE_VERSION/rclone-$RCLONE_VERSION-linux-amd64.zip" "$DL_LOG"; t $(( $? == 0 )) "Download von der offiziellen GitHub-Veröffentlichung (feste Version)"
: > "$DL_LOG"; ( CLOUD_BIN=$IB; RCLONE_SHA256_AMD64=TODO; cloud_rclone_install ) 2>"$T/err"; rc=$?
t $(( rc != 0 )) "Platzhalter „TODO“ → Installation verweigert"; [ ! -s "$DL_LOG" ] && grep -q 'nicht fest eingetragen' "$T/err"; t $(( $? == 0 )) "… ohne Download, mit Hinweis"
( CLOUD_BIN=$IB; RCLONE_SHA256_AMD64=$(sha256sum "$T/fake.zip" | cut -d' ' -f1); cloud_rclone_install ) 2>/dev/null; rc=$?
is "$rc/$("$IB" version 2>/dev/null)" "0/rclone $RCLONE_VERSION" "richtige Prüfsumme → feste Version installiert"
: > "$DL_LOG"; ( CLOUD_BIN=$IB; cloud_rclone_install ); [ ! -s "$DL_LOG" ]; t $(( $? == 0 )) "schon installiert → kein erneuter Download"

# ---- Einstellungen: prüfen, nie ausführen
cloud_use test; mkdir -p "$CLOUD_CONF_D"; printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='\$(touch %s/evil)'\nBOESE='x'\n" "$T" > "$CLOUD_CONF"; cloud_load
[ ! -e "$T/evil" ] && [ -z "${BOESE:-}" ]; t $(( $? == 0 )) "cloud.conf wird nie ausgeführt, unbekannte Schlüssel ignoriert"
cloud_valid 2>/dev/null; t $(( $? != 0 )) "Ziel-Name mit \$( ) abgelehnt"
v() { ( CLOUD_REMOTE=$1; CLOUD_DIR=$2; CLOUD_KEEP=$3; CLOUD_BWLIMIT=$4; cloud_valid 2>/dev/null ) && echo 1 || echo 0; }
is "$(v gdrive ghostnode-backups 14 '')$(v b2 bucket/ordner 1 10M)$(v sb x 365 4M:20M)" "111" "gültige Werte (Ordner, bucket/ordner, Bandbreite)"
l() { ( CLOUD_REMOTE=s3box; CLOUD_DIR=b/x; CLOUD_KEEP=7; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=$1; cloud_valid 2>/dev/null ) && echo 1 || echo 0; }
is "$(l 0)$(l 30)$(l 3650)$(l 3651)$(l -1)$(l 030)$(l x)" "1110000" "Object-Lock-Tage: 0–3650, sonst abgelehnt"
for n in 1 gdrive hetzner-s3 a_b; do cloud_name_ok "$n" || echo "BAD $n"; done | grep -q BAD; t $(( $? != 0 )) "gültige Zielnamen"
cloud_name_ok ../x || cloud_name_ok 'a b' || cloud_name_ok '' || cloud_name_ok -x || cloud_name_ok "$(printf 'x%.0s' {1..33})" || cloud_name_ok 'a;b'; t $(( $? != 0 )) "ungültige Zielnamen (.., Leerzeichen, leer, -, zu lang, ;)"
rm -f "$CLOUD_CONF"
is "$(v gdrive ../x 14 '')$(v gdrive a/../b 14 '')$(v gdrive /abs 14 '')$(v 'a;b' x 14 '')$(v gdrive x 0 '')$(v gdrive x 999 '')$(v gdrive x 014 '')$(v gdrive x 14 '10M;rm')$(v gdrive 'x y' 14 '')" "000000000" "ungültige Werte abgelehnt (.., absolut, ;, Anzahl 0/999/014, Bandbreite, Leerzeichen)"

# ---- eingerichtet: Zugang (mit Token) + Ziel
cat > "$CLOUD_RCLONE_CONF" <<'EOF'
[gdrive]
type = drive
client_id = 123-abc.apps.googleusercontent.com
client_secret = GOCSPX-GEHEIMESCLIENTSECRET
scope = drive.file
token = {"access_token":"ya29.GEHEIMTOKEN1234","token_type":"Bearer","refresh_token":"1//GEHEIMREFRESH","expiry":"2026-12-01T00:00:00Z"}

[s3box]
type = s3
access_key_id = AKIAGEHEIMKEYID
secret_access_key = GEHEIMSECRETKEY
EOF
chmod 600 "$CLOUD_RCLONE_CONF"
# bis 9.5: ein Ziel in cloud.conf + cloud.status → wird beim ersten Aufruf Ziel „1“
CLOUD_ENABLED=1; CLOUD_REMOTE=gdrive; CLOUD_TYPE=drive; CLOUD_DIR=ghostnode-backups; CLOUD_KEEP=14; CLOUD_BWLIMIT=
save_kv "$CLOUD_OLD_CONF" CLOUD_ENABLED CLOUD_REMOTE CLOUD_TYPE CLOUD_DIR CLOUD_KEEP CLOUD_BWLIMIT
mkdir -p "$(dirname "$CLOUD_OLD_STATUS")"; printf 'time=1700000000\nrc=0\nfile=ghostnode-alt.tar.age\nsize=5\ncount=3\nok_time=1700000000\nmsg=ok\n' > "$CLOUD_OLD_STATUS"
N=$(cloud_names 2>"$T/mig"); is "$N" "1" "alte cloud.conf → Ziel „1“"
[ ! -e "$CLOUD_OLD_CONF" ] && [ -f "$CLOUD_OLD_CONF.vor-9.6" ] && grep -q '„1“ übernommen' "$T/mig"; t $(( $? == 0 )) "… alte Datei bleibt als cloud.conf.vor-9.6, mit Hinweis"
cloud_use 1; cloud_load; is "$CLOUD_ENABLED/$CLOUD_REMOTE/$CLOUD_DIR/$CLOUD_KEEP/$CLOUD_LOCK_DAYS" "1/gdrive/ghostnode-backups/14/0" "… Einstellungen übernommen (Object Lock 0)"
cloud_last; is "$CL_OK/$CL_COUNT/$CL_FILE" "1700000000/3/ghostnode-alt.tar.age" "… letztes Ergebnis kopiert"; [ -f "$CLOUD_OLD_STATUS" ]; t $(( $? == 0 )) "… alte cloud.status bleibt"
[ "$(stat -c %a "$CLOUD_CONF")" = 640 ] && [ "$(stat -c %a "$CLOUD_CONF_D")" = 750 ]; t $(( $? == 0 )) "… Rechte 640 / Ordner 750"
N=$(cloud_names 2>"$T/mig"); is "$N/$(wc -c < "$T/mig")" "1/0" "zweiter Aufruf: nichts mehr zu übernehmen"
printf "CLOUD_ENABLED='0'\n" > "$CLOUD_OLD_CONF"; cloud_names >/dev/null 2>&1; cloud_load
is "$CLOUD_ENABLED" "1" "neue alte cloud.conf überschreibt Ziel „1“ nie"; ls "$CONF_DIR" | grep -q '^cloud.conf.vor-9.6\.[0-9]*$' && [ ! -e "$CLOUD_OLD_CONF" ]; t $(( $? == 0 )) "… sie wird nur umbenannt"
cloud_save; grep -q "^CLOUD_REMOTE='gdrive'$" "$CLOUD_CONF" && ! grep -qi 'token\|secret' "$CLOUD_CONF"; t $(( $? == 0 )) "Ziel-Datei ohne Geheimnisse"
R=$MOCK_ROOT/gdrive/ghostnode-backups; mkdir -p "$R"

# ---- nie Klartext hochladen
mkbk ghostnode-2026-11-28_0317.tar.age "" "2026-11-28 03:17"
mkbk ghostnode-2026-11-30_0317.tar "KLARTEXT-TAR" "2026-11-30 03:17"
: > "$MOCK_LOG"; rc=0; cloud_upload >"$T/o" 2>&1 || rc=$?
is "$rc" "2" "neuestes Backup unverschlüsselt (.tar) → abgelehnt (Code 2)"
is "$(calls copyto)" "0" "… nichts hochgeladen (auch nicht das ältere .tar.age)"
grep -q 'NICHT verschlüsselt' "$T/o"; t $(( $? == 0 )) "… mit deutlicher Warnung"
cloud_last; is "$CL_RC/$CL_OK" "2/1700000000" "… Ergebnis im Status (Code 2, letzter Erfolg bleibt)"
rm -f "${CLOUD_BACKUP_DIR:?}/ghostnode-2026-11-30_0317.tar"
mkbk ghostnode-2026-11-30_0317.tar.age "KEIN-AGE-KOPF" "2026-11-30 03:17"
: > "$MOCK_LOG"; rc=0; cloud_upload >/dev/null 2>&1 || rc=$?
is "$rc/$(calls copyto)" "2/0" "Endung .tar.age ohne age-Kopf → ebenfalls abgelehnt"
touch -d "2026-11-30 03:18" "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age.tmp"
mkbk ghostnode-2026-11-30_0317.tar.age "" "2026-11-30 03:17"
is "$(basename "$(cloud_newest)")" "ghostnode-2026-11-30_0317.tar.age" "halb geschriebene .tmp-Datei zählt nicht als Backup"

# ---- hochladen + aufräumen: nur ghostnode-*.tar.age, die neuesten 14 bleiben, alles andere unberührt
for i in $(seq 1 16); do d=$(printf '2026-10-%02d' "$i"); printf 'alt' > "$R/ghostnode-${d}_0317.tar.age"; touch -d "$d 03:17" "$R/ghostnode-${d}_0317.tar.age"; done
printf x > "$R/notiz.txt"; printf x > "$R/ghostnode-2026-01-01_0317.tar"; printf x > "$R/anders-ghostnode-1.tar.age"; printf x > "$R/ghostnode-2026-01-01_0317.tar.age.bak"
mkdir -p "$R/unterordner"; printf x > "$R/unterordner/ghostnode-2020-01-01_0317.tar.age"; touch -d "2020-01-01" "$R/notiz.txt" "$R/anders-ghostnode-1.tar.age" "$R/ghostnode-2026-01-01_0317.tar"
: > "$MOCK_LOG"; rc=0; cloud_upload >"$T/o" 2>&1 || rc=$?
is "$rc" "0" "verschlüsseltes Backup hochgeladen"
cmp -s "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age" "$R/ghostnode-2026-11-30_0317.tar.age"; t $(( $? == 0 )) "… Datei in der Cloud gleich"
grep -q "^copyto $CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age gdrive:ghostnode-backups/ghostnode-2026-11-30_0317.tar.age --immutable" "$MOCK_LOG"; t $(( $? == 0 )) "copyto mit --immutable an den festen Namen"
! grep -q -- '--bwlimit' "$MOCK_LOG"; t $(( $? == 0 )) "ohne CLOUD_BWLIMIT keine Bandbreitenbegrenzung"
is "$(ls "$R" | grep -c '^ghostnode-.*\.tar\.age$')" "14" "Aufräumen: genau 14 ghostnode-*.tar.age bleiben"
[ ! -e "$R/ghostnode-2026-10-01_0317.tar.age" ] && [ ! -e "$R/ghostnode-2026-10-02_0317.tar.age" ] && [ ! -e "$R/ghostnode-2026-10-03_0317.tar.age" ] && [ -e "$R/ghostnode-2026-10-04_0317.tar.age" ]; t $(( $? == 0 )) "… die ältesten drei gelöscht"
[ -e "$R/notiz.txt" ] && [ -e "$R/ghostnode-2026-01-01_0317.tar" ] && [ -e "$R/anders-ghostnode-1.tar.age" ] && [ -e "$R/ghostnode-2026-01-01_0317.tar.age.bak" ] && [ -e "$R/unterordner/ghostnode-2020-01-01_0317.tar.age" ]; t $(( $? == 0 )) "… andere Dateien im Ordner unberührt"
is "$(calls deletefile)" "3" "… genau drei Löschaufrufe"
! grep '^deletefile' "$MOCK_LOG" | grep -vq '/ghostnode-[0-9_-]*\.tar\.age$'; t $(( $? == 0 )) "… nur ghostnode-*.tar.age gelöscht"
cloud_last; is "$CL_RC/$CL_FILE/$CL_COUNT/$CL_SIZE" "0/ghostnode-2026-11-30_0317.tar.age/14/$(stat -c %s "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age")" "Status: Code, Datei, Anzahl, Größe"
is "$CL_TOTAL/$CL_CLIENT/$CL_LOCK" "$(( 13 * 3 + $(stat -c %s "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age") ))/eigen/0" "Status: Gesamtgröße in der Cloud, eigener Drive-Client, Object Lock"
[ "$CL_OK" -gt 0 ] && [ "$(stat -c %a "$CLOUD_STATUS")" = 640 ]; t $(( $? == 0 )) "cloud.status: Zeit des Erfolgs, Rechte 640"
: > "$MOCK_LOG"; rc=0; cloud_upload >/dev/null 2>&1 || rc=$?; is "$rc/$(calls deletefile)" "0/0" "zweiter Lauf: gleiche Datei → nichts überschrieben, nichts gelöscht"
CLOUD_KEEP=3; cloud_save; cloud_upload >/dev/null 2>&1; is "$(ls "$R" | grep -c '^ghostnode-.*\.tar\.age$')" "3" "CLOUD_KEEP=3 → drei bleiben"
[ -e "$R/ghostnode-2026-11-30_0317.tar.age" ]; t $(( $? == 0 )) "… das neue Backup ist dabei"
CLOUD_KEEP=14; CLOUD_BWLIMIT=8M; cloud_save
mkbk ghostnode-2026-12-01_0317.tar.age "" "2026-12-01 03:17"
: > "$MOCK_LOG"; cloud_upload >/dev/null 2>&1; grep -q '^copyto .* --bwlimit 8M' "$MOCK_LOG"; t $(( $? == 0 )) "CLOUD_BWLIMIT=8M → --bwlimit 8M"
CLOUD_BWLIMIT=; cloud_save

# ---- Fehler: Meldung ohne Geheimnisse, letzter Erfolg bleibt
cloud_last; OK_BEFORE=$CL_OK; TOT_BEFORE=$CL_TOTAL
mkbk ghostnode-2026-12-02_0317.tar.age "" "2026-12-02 03:17"
rc=0; MOCK_FAIL_COPY=1 cloud_upload >"$T/o" 2>&1 || rc=$?
is "$rc" "1" "Hochladen fehlgeschlagen → Code 1"
! grep -q 'GEHEIMTOKEN' "$T/o" "$CLOUD_STATUS"; t $(( $? == 0 )) "… Token aus der rclone-Meldung nicht in Ausgabe/cloud.status"
cloud_last; is "$CL_RC/$CL_OK/$CL_TOTAL" "1/$OK_BEFORE/$TOT_BEFORE" "… letzter Erfolg und Gesamtgröße bleiben erhalten"
rc=0; MOCK_TRUNC=1 cloud_upload >/dev/null 2>&1 || rc=$?; is "$rc" "1" "Größe in der Cloud anders → nicht als kopiert gezählt"
rm -f "${R:?}/ghostnode-2026-12-02_0317.tar.age"; cloud_upload >/dev/null 2>&1

# ---- täglich: nur wenn eingeschaltet, nur nach Code 0/3
: > "$MOCK_LOG"; cloud_auto 1 >/dev/null 2>&1; cloud_auto "" >/dev/null 2>&1; is "$(wc -l < "$MOCK_LOG")" "0" "cloud_auto nach fehlgeschlagenem Backup (Code 1/leer) → kein rclone-Aufruf"
mkbk ghostnode-2026-12-02_0400.tar.age "" "2026-12-02 04:00"
: > "$MOCK_LOG"; cloud_auto 3 >/dev/null 2>&1; is "$(calls copyto)" "1" "cloud_auto 3 (nur Spiegel fehlte) → Upload"
CLOUD_ENABLED=0; cloud_save; : > "$MOCK_LOG"; out=$(cloud_auto 0 2>&1); is "$(wc -l < "$MOCK_LOG")/$out" "0/" "ausgeschaltet → still, kein rclone-Aufruf"
rc=0; cloud_upload >/dev/null 2>&1 || rc=$?; is "$rc" "4" "„jetzt“ bei ausgeschalteter Kopie → Hinweis, Code 4"
CLOUD_ENABLED=1; cloud_save

# ---- eigenständiges Upload-Script (für ghostnode-backup)
cloud_install_uploader; t $(( $? == 0 )) "Upload-Script geschrieben"
bash -n "$CLOUD_UPLOADER" && [ "$(stat -c %a "$CLOUD_UPLOADER")" = 700 ]; t $(( $? == 0 )) "… bash -n, Rechte 700"
mkbk ghostnode-2026-12-03_0317.tar.age "" "2026-12-03 03:17"
: > "$MOCK_LOG"; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" bash "$CLOUD_UPLOADER" --auto 2 >/dev/null 2>&1; is "$(wc -l < "$MOCK_LOG")" "0" "Upload-Script --auto 2 → nichts"
: > "$MOCK_LOG"; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" bash "$CLOUD_UPLOADER" --auto 0 >/dev/null 2>&1; rc=$?
is "$rc/$(calls copyto)" "0/1" "Upload-Script --auto 0 → lädt hoch (ohne Hauptscript, leere Umgebung)"
[ -e "$R/ghostnode-2026-12-03_0317.tar.age" ]; t $(( $? == 0 )) "… Datei angekommen"

# ---- Einbau in ghostnode-backup: nur nach Erfolg, Code bleibt der des Backups
grep -q '^\$(cloud_backup_hook)$' "$SCRIPT" && ! grep -q '^exit \\\${SPIEGEL_FEHLER:-0}$' "$SCRIPT"; t $(( $? == 0 )) "ghostnode-backup endet mit dem Cloud-Einbau"
awk '/cat > \/usr\/local\/sbin\/ghostnode-backup <<EOF/{f=1} f&&/^EOF$/{print prev; exit} f{prev=$0}' "$SCRIPT" | grep -qx '\$(cloud_backup_hook)'; t $(( $? == 0 )) "… als letzte Zeile des Backup-Scripts"
HOOK_LOG=$T/hook.log; printf '#!/bin/sh\necho "$@" >> %s\nexit 1\n' "$HOOK_LOG" > "$T/sbin/up-mock"; chmod +x "$T/sbin/up-mock"
mkbs() { { echo '#!/bin/bash'; echo 'set -euo pipefail'; echo "$1"; echo "$2"; CLOUD_UPLOADER=$T/sbin/up-mock cloud_backup_hook; } > "$T/bs.sh"; : > "$HOOK_LOG"; bash "$T/bs.sh" 2>/dev/null; echo "$?:$(cat "$HOOK_LOG")"; }
is "$(mkbs 'false' '')" "1:" "Backup bricht ab → Cloud-Kopie läuft nicht"
is "$(mkbs 'true' '')" "0:--auto 0" "Backup ok → Cloud-Kopie mit Code 0; ihr Fehler ändert den Code nicht"
is "$(mkbs 'true' 'SPIEGEL_FEHLER=3')" "3:--auto 3" "nur Spiegel fehlte → Cloud-Kopie mit Code 3, Backup-Code bleibt 3"

# ---- einrichten nur im Terminal; status/liste ohne Geheimnisse
: > "$OUT"; : > "$MOCK_LOG"; ( cloud_setup ) </dev/null >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "einrichten ohne Terminal → abgebrochen"; grep -q '^DIE .*nur direkt im Terminal' "$OUT" && ! grep -q '^config' "$MOCK_LOG"; t $(( $? == 0 )) "… mit Hinweis, rclone config nicht gestartet"
S=$(cloud_status 2>&1)
grep -q 'Typ: drive' <<<"$S" && grep -q 'Ziel „1“' <<<"$S"; t $(( $? == 0 )) "status zeigt Ziel und Typ (drive)"
! grep -qiE 'GEHEIM|ya29|GOCSPX|AKIA|refresh|client_secret|access_key|123-abc' <<<"$S"; t $(( $? == 0 )) "status zeigt keine Tokens/Schlüssel aus rclone.conf"
grep -q '^config show gdrive$' "$MOCK_LOG"; t $(( $? == 0 )) "… Typ kommt aus „rclone config show“"
is "$(cloud_remote_type s3box)" "s3" "Typ eines S3-Ziels"
is "$(cloud_remote_type fehlt)" "?" "unbekanntes Ziel → ?"
L=$(cloud_list 2>&1)
grep -q 'ghostnode-2026-12-03_0317.tar.age' <<<"$L" && ! grep -qE 'notiz.txt|anders-ghostnode|\.tar\.age\.bak|ghostnode-2026-01-01_0317.tar ' <<<"$L"; t $(( $? == 0 )) "liste zeigt nur ghostnode-*.tar.age"

# ---- Verbindungstest
: > "$MOCK_LOG"; cloud_test >/dev/null 2>&1; rc=$?
is "$rc/$(calls copyto)/$(calls cat)/$(calls deletefile)" "0/1/1/1" "test: hochladen, zurücklesen, löschen"
! ls "$R" | grep -q verbindungstest; t $(( $? == 0 )) "… Testdatei wieder weg"
! grep '^copyto' "$MOCK_LOG" | grep -q '\.tar\.age'; t $(( $? == 0 )) "… Testdatei heißt nicht wie ein Backup"

# ---- check: Warnung, wenn der letzte Erfolg älter als 2 Tage ist
: > "$OUT"; cloud_check; grep -q '^OK Cloud-Kopie „1“: zuletzt erfolgreich' "$OUT"; t $(( $? == 0 )) "check: frischer Erfolg → ok"
sed -i "s/^ok_time=.*/ok_time=$(( $(date +%s) - 3 * 86400 ))/" "$CLOUD_STATUS"; : > "$OUT"; cloud_check; grep -q '^WARN Cloud-Kopie „1“: letzte erfolgreiche .*älter als 2 Tage' "$OUT"; t $(( $? == 0 )) "check: Erfolg vor 3 Tagen → Warnung"
rm -f "${CLOUD_STATUS:?}"; : > "$OUT"; cloud_check; grep -q '^WARN Cloud-Kopie „1“: letzte erfolgreiche noch nie' "$OUT"; t $(( $? == 0 )) "check: noch nie → Warnung"
CLOUD_ENABLED=0; cloud_save; : > "$OUT"; cloud_check; ! grep -q '^WARN' "$OUT"; t $(( $? == 0 )) "check: ausgeschaltet → keine Warnung"
cloud_use 1

# ---- aus: Zugang bleibt; --zugang-loeschen nur im Terminal
CLOUD_ENABLED=1; cloud_save; : > "$OUT"; cloud_off >/dev/null; cloud_use 1; cloud_load
is "$CLOUD_ENABLED" "0" "aus → ausgeschaltet"; [ -s "$CLOUD_RCLONE_CONF" ]; t $(( $? == 0 )) "… Zugang bleibt"
( CLOUD_WIPE=1; cloud_off ) </dev/null >/dev/null 2>&1; [ -s "$CLOUD_RCLONE_CONF" ] && grep -q '^DIE --zugang-loeschen nur direkt im Terminal' "$OUT"; t $(( $? == 0 )) "--zugang-loeschen ohne Terminal → nichts gelöscht"
( cloud_on ) >/dev/null 2>&1; cloud_use 1; cloud_load; is "$CLOUD_ENABLED" "1" "an → wieder eingeschaltet"

# ---- mehrere Ziele: zweites Ziel (S3 mit Object Lock), drittes (Drive mit Standard-client_id)
cat >> "$CLOUD_RCLONE_CONF" <<'EOF'

[gdrive2]
type = drive
scope = drive.file
token = {"access_token":"ya29.GEHEIMZWEI","refresh_token":"1//GEHEIMREFRESH2"}
EOF
cloud_use 1; cloud_load; CLOUD_ENABLED=1; cloud_save
cloud_use s3; CLOUD_ENABLED=1; CLOUD_REMOTE=s3box; CLOUD_TYPE=s3; CLOUD_DIR=bucket/gn; CLOUD_KEEP=2; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=30; cloud_save
cloud_use drive2; CLOUD_ENABLED=1; CLOUD_REMOTE=gdrive2; CLOUD_TYPE=drive; CLOUD_DIR=gn; CLOUD_KEEP=5; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=0; cloud_save
is "$(cloud_names | tr '\n' ' ')" "1 drive2 s3 " "drei Ziele, sortiert"
printf 'x' > "$CLOUD_CONF_D/kaputt name.conf"; printf 'x' > "$CLOUD_CONF_D/s3.conf.entfernt-1"
is "$(cloud_names | tr '\n' ' ')" "1 drive2 s3 " "… ungültige Namen und umbenannte Dateien zählen nicht"; rm -f "$CLOUD_CONF_D/kaputt name.conf"
SR=$MOCK_ROOT/s3box/bucket/gn; mkdir -p "$SR"
for d in 2026-09-01 2026-09-02 2026-09-03; do printf 'alt' > "$SR/ghostnode-${d}_0317.tar.age"; touch -d "$d 03:17" "$SR/ghostnode-${d}_0317.tar.age"; done
for h in 30 50; do f="$SR/ghostnode-jung-$h.tar.age"; printf 'jung' > "$f"; touch -d "@$(( $(date +%s) - h * 3600 ))" "$f"; done
mkbk ghostnode-2026-12-04_0317.tar.age "" "@$(( $(date +%s) - 60 ))"

# jedes Ziel für sich: Fehler bei „1“ hält die anderen nicht auf, Gesamtcode = höchster
: > "$MOCK_LOG"; rc=0; MOCK_FAIL_REMOTE=gdrive cloud_each cloud_upload >"$T/o" 2>&1 || rc=$?
is "$rc" "1" "Ziel „1“ scheitert → Gesamtcode 1"
[ -e "$SR/ghostnode-2026-12-04_0317.tar.age" ] && [ -e "$MOCK_ROOT/gdrive2/gn/ghostnode-2026-12-04_0317.tar.age" ]; t $(( $? == 0 )) "… die anderen Ziele bekommen das Backup trotzdem"
grep -q '── Ziel „s3“' "$T/o" && grep -q '── Ziel „drive2“' "$T/o"; t $(( $? == 0 )) "… Ausgabe je Ziel getrennt"
(cloud_use 1; cloud_last; [ "$CL_RC" = 1 ]); t $(( $? == 0 )) "… Fehler steht im Status von „1“"
(cloud_use s3; cloud_last; [ "$CL_RC/$CL_LOCK" = 0/30 ]); t $(( $? == 0 )) "… Erfolg im Status von „s3“ (mit Object-Lock-Tagen)"
! grep -q GEHEIM "$T/o"; t $(( $? == 0 )) "… keine Geheimnisse in der Ausgabe"

# Object Lock: nie jünger als Sperrtage + 1 löschen
ls "$SR" > "$T/s3ls"
grep -q 'ghostnode-jung-30' "$T/s3ls" && grep -q 'ghostnode-jung-50' "$T/s3ls"; t $(( $? == 0 )) "Object Lock: über CLOUD_KEEP=2 hinaus bleiben junge Backups (< 31 Tage)"
! grep -q 'ghostnode-2026-09-0' "$T/s3ls"; t $(( $? == 0 )) "… ältere als 31 Tage werden gelöscht"
(cloud_use s3; cloud_last; [ "$CL_COUNT" = 3 ]); t $(( $? == 0 )) "… Anzahl zählt die gesperrten mit"
for d in 2026-09-01 2026-09-02; do printf 'alt' > "$SR/ghostnode-${d}_0317.tar.age"; touch -d "$d 03:17" "$SR/ghostnode-${d}_0317.tar.age"; done
: > "$MOCK_LOG"; ( cloud_use s3; MOCK_BADTIME=1 cloud_upload ) >/dev/null 2>&1
is "$(calls deletefile)" "0" "Object Lock: Alter unbekannt → nichts gelöscht"
( cloud_use s3; cloud_load; CLOUD_LOCK_DAYS=0; cloud_save; cloud_upload ) >/dev/null 2>&1; is "$(ls "$SR" | grep -c '\.tar\.age$')" "2" "ohne Object Lock → nur CLOUD_KEEP=2 bleiben"
( cloud_use s3; cloud_load; CLOUD_LOCK_DAYS=30; cloud_save )

# Google Drive mit Standard-client_id → Warnung (ohne den Wert), eigener Client → keine
(cloud_use drive2; cloud_last; [ "$CL_CLIENT" = standard ]); t $(( $? == 0 )) "Drive ohne eigene client_id → Status „standard“"
(cloud_use 1; cloud_upload >/dev/null 2>"$T/e1"); ! grep -q 'Standard-client_id' "$T/e1"; t $(( $? == 0 )) "eigener Client → keine Warnung"
(cloud_use drive2; cloud_upload >/dev/null 2>"$T/e2"); grep -q 'Standard-client_id von rclone' "$T/e2"; t $(( $? == 0 )) "Standard-client_id → Warnung beim Hochladen"
: > "$OUT"; cloud_check; grep -q '^WARN Ziel „drive2“ (Google Drive) nutzt die Standard-client_id' "$OUT"; t $(( $? == 0 )) "check warnt je Ziel vor der Standard-client_id"
S=$(cloud_status 2>&1); grep -q 'Ziel „drive2“' <<<"$S" && grep -q 'Ziel „s3“' <<<"$S" && grep -q 'Object Lock: 30 Tage' <<<"$S" && grep -q '⚠ Ziel „drive2“' <<<"$S"; t $(( $? == 0 )) "status ohne Namen: alle Ziele, Object Lock, client-Warnung"
! grep -qiE 'GEHEIM|ya29|123-abc|client_id = ' <<<"$S$(cat "$OUT" "$T/e2")"; t $(( $? == 0 )) "… client_id und Tokens erscheinen nie"
S=$(cloud_status s3 2>&1); grep -q 'Ziel „s3“' <<<"$S" && ! grep -q 'Ziel „drive2“' <<<"$S"; t $(( $? == 0 )) "status NAME: nur dieses Ziel"
Z=$(cloud_targets 2>&1); grep -qE '^  s3 +an +s3 +s3box:bucket/gn +2 ' <<<"$Z" && grep -qE '^  drive2 +an +drive ' <<<"$Z" && grep -qE '^  1 ' <<<"$Z"; t $(( $? == 0 )) "ziele: Übersicht aller Ziele"
rc=0; cloud_each cloud_list fehlt >/dev/null 2>&1 || rc=$?; is "$rc" "1" "unbekanntes Ziel → Fehler"
rc=0; cloud_each cloud_list '../x' >/dev/null 2>&1 || rc=$?; is "$rc" "1" "ungültiger Zielname → Fehler"

# an/aus je Ziel und für alle; täglich nur eingeschaltete Ziele
( cloud_off s3 ) >/dev/null 2>&1; is "$(cloud_enabled_names | tr '\n' ' ')" "1 drive2 " "aus s3 → nur s3 aus"
mkbk ghostnode-2026-12-04_0400.tar.age "" "@$(( $(date +%s) - 30 ))"
: > "$MOCK_LOG"; cloud_auto 0 >/dev/null 2>&1; rc=$?
is "$rc/$(calls copyto)" "0/2" "cloud_auto: zwei eingeschaltete Ziele → zwei Uploads"
! grep -q '^copyto .* s3box:' "$MOCK_LOG"; t $(( $? == 0 )) "… das ausgeschaltete Ziel nicht"
rc=0; cloud_each cloud_upload s3 >/dev/null 2>&1 || rc=$?; is "$rc" "4" "jetzt s3 (aus) → Code 4"
( cloud_off ) >/dev/null 2>&1; is "$(cloud_enabled_names | wc -l)" "0" "aus ohne Namen → alle aus"
: > "$MOCK_LOG"; cloud_auto 0 >/dev/null 2>&1; is "$(wc -l < "$MOCK_LOG")" "0" "alle aus → täglich kein rclone-Aufruf"
rc=0; cloud_each cloud_upload >/dev/null 2>&1 || rc=$?; is "$rc" "4" "jetzt (alle aus) → Code 4"
( cloud_on ) >/dev/null 2>&1; is "$(cloud_enabled_names | tr '\n' ' ')" "1 drive2 s3 " "an ohne Namen → alle an"
( CLOUD_WIPE=1; cloud_off s3 ) </dev/null >/dev/null 2>&1; [ -s "$CLOUD_RCLONE_CONF" ]; t $(( $? == 0 )) "--zugang-loeschen mit Namen → abgelehnt, Zugang bleibt"
( cloud_on s3 ) >/dev/null 2>&1

# Upload-Script mit mehreren Zielen (leere Umgebung)
cloud_install_uploader
mkbk ghostnode-2026-12-04_0500.tar.age "" "@$(( $(date +%s) - 10 ))"
: > "$MOCK_LOG"; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" MOCK_FAIL_REMOTE=gdrive2 bash "$CLOUD_UPLOADER" --auto 0 >/dev/null 2>&1; rc=$?
is "$rc/$(calls copyto)" "1/3" "Upload-Script: drei Ziele versucht, eins scheitert → Code 1"
[ -e "$SR/ghostnode-2026-12-04_0500.tar.age" ] && [ -e "$R/ghostnode-2026-12-04_0500.tar.age" ]; t $(( $? == 0 )) "… die anderen beiden angekommen"
: > "$MOCK_LOG"; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" bash "$CLOUD_UPLOADER" --ziel s3 >/dev/null 2>&1; rc=$?
is "$rc/$(calls copyto)" "0/1" "Upload-Script --ziel s3 → nur dieses Ziel"
grep -q 'cloud_migrate' "$CLOUD_UPLOADER"; t $(( $? == 0 )) "Upload-Script übernimmt eine alte cloud.conf selbst"

# entfernen: nur im Terminal, nur umbenennen
: > "$OUT"; ( cloud_remove drive2 ) </dev/null >/dev/null 2>&1; [ -f "$CLOUD_CONF_D/drive2.conf" ] && grep -q '^DIE .*nur direkt im Terminal' "$OUT"; t $(( $? == 0 )) "entfernen ohne Terminal → nichts verändert"
: > "$OUT"; ( cloud_remove fehlt ) </dev/null >/dev/null 2>&1; grep -q '^DIE Ziel „fehlt“ gibt es nicht' "$OUT"; t $(( $? == 0 )) "entfernen: unbekanntes Ziel → Hinweis"
: > "$OUT"; ( cloud_remove ) </dev/null >/dev/null 2>&1; grep -q '^DIE Aufruf: ghostnode cloud entfernen NAME' "$OUT"; t $(( $? == 0 )) "entfernen ohne Namen → Aufruf-Hinweis"
grep -qF 'mv -f "$CLOUD_CONF" "$CLOUD_CONF.entfernt-$stamp"' "$SCRIPT" && ! sed -n '/^cloud_remove() {/,/^}/p' "$SCRIPT" | grep -qE '\brm |shred|deletefile'; t $(( $? == 0 )) "entfernen benennt nur um (kein rm, kein Löschen in der Cloud)"

# ---- Agent: cloud-Angaben in status.json (ohne Geheimnisse)
sed -n "/^    cat >> \/usr\/local\/sbin\/ghostnode-agent <<'EOF2'/,/^EOF2/p" "$SCRIPT" | sed '1d;$d' > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
( cloud_use 1; cloud_status_write 0 ghostnode-2026-12-03_0317.tar.age 1234 14 ok 99999 )
mkdir -p "$T/old/etc"; printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='alt'\nCLOUD_TYPE='sftp'\nCLOUD_DIR='x'\nCLOUD_KEEP='7'\n" > "$T/old/etc/cloud.conf"
cat > "$T/agent_t.py" <<'PYT'
import sys, json, importlib.util
T, cd, sd = sys.argv[1:4]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
a.CLOUD_CONF_D = cd; a.CLOUD_STATUS_D = sd; a.CLOUD_CONF = T + '/fehlt'; a.CLOUD_BIN = T + '/bin/rclone'
print(json.dumps(a.cloud_info(), sort_keys=True))
a.CLOUD_CONF_D = T + '/fehlt.d'; a.CLOUD_CONF = T + '/old/etc/cloud.conf'; a.CLOUD_STATUS = T + '/fehlt'; print(json.dumps(a.cloud_info(), sort_keys=True))
a.CLOUD_CONF = T + '/fehlt'; print('none', json.dumps(a.cloud_info()))
PYT
python3 "$T/agent_t.py" "$T" "$CLOUD_CONF_D" "$CLOUD_STATUS_D" > "$T/agent.log" 2>&1
J=$(sed -n 1p "$T/agent.log")
python3 -c '
import json,sys; c=json.loads(sys.argv[1]); t=c["targets"]
assert [x["name"] for x in t]==["1","drive2","s3"]
o=t[0]; assert c["configured"] and c["rclone"] and o["type"]=="drive" and o["remote"]=="gdrive" and o["keep"]==14 and o["count"]==14 and o["last"]["rc"]==0 and o["total"]==99999 and o["client"]=="eigen" and o["ok_time"]>0
assert t[1]["client"]=="standard" and t[2]["lock_days"]==30 and t[2]["type"]=="s3" and t[2]["dir"]=="bucket/gn"
assert c["enabled"] and c["remote"]=="gdrive" and c["count"]==14 and c["last"]["size"]==1234' "$J" 2>"$T/aerr"; t $(( $? == 0 )) "Agent: „targets“ je Ziel (Typ, Anzahl, Gesamtgröße, Client, Object Lock) + alte Felder $(head -c 300 "$T/aerr") $(head -c 300 "$T/agent.log")"
! grep -qiE 'GEHEIM|ya29|123-abc|refresh' <<<"$J"; t $(( $? == 0 )) "Agent: keine Geheimnisse in den Cloud-Angaben"
python3 -c 'import json,sys; c=json.loads(sys.argv[1]); assert [x["name"] for x in c["targets"]]==["1"] and c["remote"]=="alt" and c["keep"]==7' "$(sed -n 2p "$T/agent.log")" 2>/dev/null; t $(( $? == 0 )) "Agent: alte cloud.conf (noch nicht übernommen) → Ziel „1“"
grep -q '^none {"configured": false, "targets": \[\]}$' "$T/agent.log"; t $(( $? == 0 )) "Agent: nichts eingerichtet → configured false"
grep -q "out\['cloud'\] = cloud_info()" "$SCRIPT"; t $(( $? == 0 )) "Agent: status.json bekommt „cloud“"
grep -q "'backup': (\[ '/usr/local/sbin/ghostnode-backup'\], 7200)" "$SCRIPT"; t $(( $? == 0 )) "Agent: Backup-Aktion darf 2 h laufen (mehrere Ziele)"

# ---- Agent: Aufträge aus Zentrale → 💾 Backup (cloud_test/cloud_upload/cloud_toggle) + Server-Archive/Hooks in status.json
mkdir -p "$T/bk/archiv/ordner.tar" "$T/bk/hooks"
printf x > "$T/bk/archiv/ghostnode-2026-12-04_0317.tar.age"; printf xyz > "$T/bk/archiv/ghostnode-2026-12-05_0317.tar.age"; touch -d '2026-12-04 03:20' "$T/bk/archiv/ghostnode-2026-12-04_0317.tar.age"
printf a > "$T/bk/archiv/ghostnode-alt.tar"; touch -d '2026-11-01 03:20' "$T/bk/archiv/ghostnode-alt.tar"
printf t > "$T/bk/archiv/ghostnode-2026-12-06_0317.tar.age.tmp"; printf s > "$T/bk/archiv/fremd.txt"; ln -s /etc/passwd "$T/bk/archiv/ghostnode-link.tar.age"
mkdir -p "$T/bk/archiv/ghostnode-ordner.tar"
: > "$T/bk/hooks/mastodon.sh"; : > "$T/bk/hooks/pelican.sh"; : > "$T/bk/hooks/'böse'.sh"; : > "$T/bk/hooks/liesmich.txt"
printf 'age1abc\n' > "$T/bk/recipients"
ln -s "$CLOUD_CONF_D/s3.conf" "$CLOUD_CONF_D/link.conf"
cat > "$T/agent_bk.py" <<'PYT'
import sys, json, importlib.util
T, cd = sys.argv[1:3]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a)
a.CLOUD_CONF_D = cd; a.CLOUD_CONF = T + '/fehlt'
def sa(act, arg):
    r = a.special_action(act, arg)
    return 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
for act, arg in [('cloud_test', 's3'), ('cloud_upload', '1'), ('cloud_toggle', 'drive2 aus'), ('cloud_toggle', 's3 an'),
                 ('cloud_test', 'fehlt'), ('cloud_test', '../s3'), ('cloud_test', 's3;reboot'), ('cloud_test', '-rf'), ('cloud_test', ''), ('cloud_upload', 's3 x'),
                 ('cloud_test', 'link'), ('cloud_toggle', 's3'), ('cloud_toggle', 's3 vielleicht'), ('cloud_toggle', 's3  an'), ('cloud_toggle', 'fehlt an'), ('cloud_toggle', 's3 an x'),
                 ('cloud_upload', 'a' * 33), ('cloud_test', 's3\nreboot')]:
    print('SA|' + act + '|' + json.dumps(arg) + '|' + sa(act, arg))
print('PLAIN', sorted(x for x in ('cloud_test', 'cloud_upload', 'cloud_toggle') if x in a.PLAIN), 'backup' in a.PLAIN)
print('ACTRE', all(__import__('re').fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', x) for x in ('cloud_test', 'cloud_upload', 'cloud_toggle')))
a.CLOUD_CONF_D = T + '/fehlt.d'; a.CLOUD_CONF = T + '/old/etc/cloud.conf'
print('LEGACY', sa('cloud_test', '1'), sa('cloud_test', '2'))
a.BACKUP_DIR = T + '/bk/archiv'; a.BACKUP_HOOKS_D = T + '/bk/hooks'; a.BACKUP_RECIPIENTS = T + '/bk/recipients'
print('BK', json.dumps(a.backup_info(), sort_keys=True))
a.BACKUP_DIR = T + '/fehlt'; a.BACKUP_HOOKS_D = T + '/fehlt'; a.BACKUP_RECIPIENTS = T + '/fehlt'
print('BK0', json.dumps(a.backup_info(), sort_keys=True))
PYT
python3 "$T/agent_bk.py" "$T" "$CLOUD_CONF_D" > "$T/agent_bk.log" 2>&1
sa() { grep -F "SA|$1|$2|" "$T/agent_bk.log" | cut -d'|' -f4; }
is "$(sa cloud_test '"s3"')" "/x cloud test s3 t=900" "Agent: cloud_test → ghostnode cloud test NAME (Argumente einzeln, keine Shell) $(head -c 300 "$T/agent_bk.log")"
is "$(sa cloud_upload '"1"')" "/x cloud jetzt 1 t=7200" "Agent: cloud_upload → ghostnode cloud jetzt NAME (2 h wie backup)"
is "$(sa cloud_toggle '"drive2 aus"')/$(sa cloud_toggle '"s3 an"')" "/x cloud aus drive2 t=300//x cloud an s3 t=300" "Agent: cloud_toggle NAME an|aus → ghostnode cloud an|aus NAME"
n=$(grep -c '^SA|.*|ERR$' "$T/agent_bk.log"); is "$n" "14" "Agent: unbekannte/ungültige Ziele und Argumente abgelehnt (Pfad, ;, -rf, leer, Link, Zeilenumbruch, an|aus)"
grep -q "^PLAIN \[\] True$" "$T/agent_bk.log"; t $(( $? == 0 )) "Agent: Cloud-Aufträge brauchen den Server-Code (nicht in PLAIN), Backup wie bisher nicht"
grep -q "^ACTRE True$" "$T/agent_bk.log"; t $(( $? == 0 )) "Agent: Auftragsnamen passen zur Prüfung in requests()"
grep -q "^LEGACY /x cloud test 1 t=900 ERR$" "$T/agent_bk.log"; t $(( $? == 0 )) "Agent: alte cloud.conf → nur Ziel „1“"
B=$(sed -n 's/^BK //p' "$T/agent_bk.log")
python3 -c '
import json,sys; b=json.loads(sys.argv[1])
assert [x["name"] for x in b["archives"]]==["ghostnode-2026-12-05_0317.tar.age","ghostnode-2026-12-04_0317.tar.age","ghostnode-alt.tar"], b["archives"]
assert b["archives"][0]["size"]==3 and b["archives"][0]["enc"] and not b["archives"][2]["enc"] and b["count"]==3 and b["total"]==5
assert set(b["archives"][0])=={"name","size","time","enc"}
assert b["hooks"]==["mastodon","pelican"] and b["recipients"] is True and b["keep_days"]==14 and b["schedule"]=="17 3 * * *"' "$B" 2>"$T/bkerr"; t $(( $? == 0 )) "Agent: Server-Archive (nur Name/Größe/Zeit, keine Links/Ordner/.tmp/fremden Dateien), Hooks, Empfänger $(head -c 300 "$T/bkerr")"
python3 -c 'import json,sys; b=json.loads(sys.argv[1]); assert b["archives"]==[] and b["hooks"]==[] and b["recipients"] is False and b["count"]==0' "$(sed -n 's/^BK0 //p' "$T/agent_bk.log")" 2>/dev/null; t $(( $? == 0 )) "Agent: nichts vorhanden → leere Listen, kein Fehler"
grep -q "out\['backup'\] = backup_info()" "$SCRIPT"; t $(( $? == 0 )) "Agent: status.json bekommt „backup“"
! sed -n '/^def backup_info():/,/^    return /p' "$SCRIPT" | grep -qE "open\(|tarfile|read\("; t $(( $? == 0 )) "Agent: backup_info öffnet keine Archive und liest keine Schlüssel"
rm -f "$CLOUD_CONF_D/link.conf"

# ---- Befehl, Hilfe, Vervollständigung, Prüfung
grep -q '^    cloud) \[ -f "\$CONF" \] || die .*cmd_cloud ;;$' "$SCRIPT"; t $(( $? == 0 )) "Befehl „ghostnode cloud“ eingebaut"
grep -qF '  cloud [ziele|status|einrichten|test|jetzt|liste|an|aus|entfernen] [NAME]' "$SCRIPT" && grep -q 'compgen -W "ziele status einrichten test jetzt liste an aus entfernen"' "$SCRIPT"; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
grep -q '^    cloud_check$' "$SCRIPT"; t $(( $? == 0 )) "„ghostnode check“ prüft die Cloud-Kopie"
grep -q 'cloud_migrate || warn' "$SCRIPT" && grep -qF 'if [ -n "$(cloud_enabled_names)" ]; then ( cloud_rclone_install )' "$SCRIPT"; t $(( $? == 0 )) "update: Übernahme + rclone, sobald ein Ziel an ist"
grep -qF -- '--- Cloud-Kopie (je Ziel)' "$SCRIPT"; t $(( $? == 0 )) "bericht: Cloud-Kopie je Ziel"

echo "cloud_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
