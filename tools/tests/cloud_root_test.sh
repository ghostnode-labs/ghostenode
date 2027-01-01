#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die optionale Cloud-Kopie der Backups in server/ghostnode-root.sh (Block „gn-cloud“) – nur mit Mocks:
# rclone ist ein Platzhalter-Script, das eine „Cloud“ in einem Wegwerf-Ordner nachbildet; kein Netz, keine echten Konten.
# Aufruf: bash tools/tests/cloud_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen (+ feste Versionen, save_kv), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
eval "$(sed -n '/^RCLONE_VERSION=/p; /^RCLONE_SHA256_AMD64=/p; /^RCLONE_SHA256_ARM64=/p; /^save_kv() {/,/^}/p' "$RSRC")"
eval "$(root_block cloud)"
eval "$(root_block backupcfg)"
BACKUP_SIZE_STATE=$T/var/lib/ghostnode/backup-groesse.status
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
grep -q "^copyto $CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age gdrive:ghostnode-backups/ghostnode-2026-11-30_0317.tar.age --transfers 4 --checkers 4 --immutable" "$MOCK_LOG"; t $(( $? == 0 )) "copyto mit --immutable an den festen Namen"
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
: > "$MOCK_LOG"; cloud_auto 3 >/dev/null 2>&1; is "$(calls copyto)" "1" "cloud_auto 3 (nur die SQLite-Kopie fehlte) → Upload"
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
: > "$MOCK_LOG"; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" bash "$CLOUD_UPLOADER" --auto 4 >/dev/null 2>&1; rc=$?
is "$rc/$(calls copyto)" "0/1" "S2: Upload-Script --auto 4 (Backup gespeichert, unsichere Datei ausgelassen) → lädt trotzdem hoch"
[ -e "$R/ghostnode-2026-12-03_0317.tar.age" ]; t $(( $? == 0 )) "… Datei angekommen"

# ---- Einbau in ghostnode-backup: nur nach Erfolg, Code bleibt der des Backups
grep -q '^@CLOUD_BACKUP_HOOK@$' "$ROOT_SERVER_DIR/libexec/ghostnode-backup.sh" && ! grep -q '^exit ${SPIEGEL_FEHLER:-0}$' "$ROOT_SERVER_DIR/libexec/ghostnode-backup.sh"; t $(( $? == 0 )) "ghostnode-backup endet mit dem Cloud-Einbau"
tail -n 1 "$ROOT_SERVER_DIR/libexec/ghostnode-backup.sh" | grep -qx '@CLOUD_BACKUP_HOOK@'; t $(( $? == 0 )) "… als letzte Zeile des Backup-Scripts"
HOOK_LOG=$T/hook.log; printf '#!/bin/sh\necho "$@" >> %s\nexit 1\n' "$HOOK_LOG" > "$T/sbin/up-mock"; chmod +x "$T/sbin/up-mock"
mkbs() { { echo '#!/bin/bash'; echo 'set -euo pipefail'; echo "$1"; echo "$2"; CLOUD_UPLOADER=$T/sbin/up-mock cloud_backup_hook; } > "$T/bs.sh"; : > "$HOOK_LOG"; bash "$T/bs.sh" 2>/dev/null; echo "$?:$(cat "$HOOK_LOG")"; }
is "$(mkbs 'false' '')" "1:" "Backup bricht ab → Cloud-Kopie läuft nicht"
is "$(mkbs 'true' '')" "0:--auto 0" "Backup ok → Cloud-Kopie mit Code 0; ihr Fehler ändert den Code nicht"
is "$(mkbs 'true' 'SPIEGEL_FEHLER=3')" "3:--auto 3" "nur die SQLite-Kopie fehlte → Cloud-Kopie mit Code 3, Backup-Code bleibt 3"
is "$(mkbs 'true' 'SPIEGEL_FEHLER=4')" "4:--auto 4" "S2: unsichere Datei ausgelassen → Cloud-Kopie mit Code 4, Backup-Code bleibt 4"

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
for h in 30 50; do f="$SR/ghostnode-2026-08-${h}_0317.tar.age"; printf 'jung' > "$f"; touch -d "@$(( $(date +%s) - h * 3600 ))" "$f"; done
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
grep -q 'ghostnode-2026-08-30' "$T/s3ls" && grep -q 'ghostnode-2026-08-50' "$T/s3ls"; t $(( $? == 0 )) "Object Lock: über die Tage-Regel hinaus bleiben junge Backups (< 31 Tage)"
! grep -q 'ghostnode-2026-09-01' "$T/s3ls" && grep -q 'ghostnode-2026-09-02' "$T/s3ls"; t $(( $? == 0 )) "… ältere als 31 Tage werden gelöscht"
(cloud_use s3; cloud_last; [ "$CL_COUNT" = 5 ]); t $(( $? == 0 )) "… Anzahl zählt die gesperrten mit (3 neueste + 2 gesperrte)"
for d in 2026-09-01; do printf 'alt' > "$SR/ghostnode-${d}_0317.tar.age"; touch -d "$d 03:17" "$SR/ghostnode-${d}_0317.tar.age"; done
: > "$MOCK_LOG"; ( cloud_use s3; MOCK_BADTIME=1 cloud_upload ) >/dev/null 2>&1
is "$(calls deletefile)" "0" "Object Lock: Alter unbekannt → nichts gelöscht"
( cloud_use s3; cloud_load; CLOUD_LOCK_DAYS=0; cloud_save; cloud_upload ) >/dev/null 2>&1; is "$(ls "$SR" | grep -c '\.tar\.age$')" "3" "ohne Object Lock → nur die 3 neuesten (CLOUD_KEEP=2 Tage)"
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
root_grep -qF 'mv -f "$CLOUD_CONF" "$CLOUD_CONF.entfernt-$stamp"' && ! root_func cloud_remove | grep -qE '\brm |shred|deletefile'; t $(( $? == 0 )) "entfernen benennt nur um (kein rm, kein Löschen in der Cloud)"

# ---- 💾 Zentrale: neu (Storage Box / S3), aendern, entfernen mit Zugang, liste → .list – nur Mocks (ssh-keyscan/ssh-keygen/rclone)
YES=0; KS_LOG=$T/keyscan.log; : > "$KS_LOG"
ssh-keyscan() { echo "$*" >> "$KS_LOG"; [ "${MOCK_KS_FAIL:-0}" = 1 ] && return 1; local h=${*: -1}; echo "# $h:23 SSH-2.0-OpenSSH"; echo "[$h]:23 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHOSTKEYHOSTKEYHOSTKEYHOSTKEYHOSTKEYHOSTKEY12"; }
ssh-keygen() { local f= c=; while [ $# -gt 0 ]; do case "$1" in -f) f=$2; shift ;; -C) c=$2; shift ;; esac; shift; done
    printf -- '-----BEGIN OPENSSH PRIVATE KEY-----\nPRIVATSCHLUESSEL\n-----END OPENSSH PRIVATE KEY-----\n' > "$f"; printf 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUB1 %s\n' "$c" > "$f.pub"; }
CLOUD_KEYS_D=$CONF_DIR/cloud-keys
co() { CO_TYP=; CO_HOST=; CO_USER=; CO_PORT=; CO_DIR=; CO_KEEP=; CO_BW=; CO_LOCK=; CO_ENDPOINT=; CO_REGION=; CO_AN=; CO_STDIN=0; CLOUD_WIPE=0; }
cp -p "$CLOUD_RCLONE_CONF" "$T/rc.before"
co; : > "$OUT"; ( CO_TYP=sftp CO_HOST=u123456.your-storagebox.de CO_USER=u123456 CO_DIR=gn-box CO_KEEP=10 CO_BW=8M; cloud_new box ) </dev/null > "$T/new.out" 2>&1; rc=$?
cloud_use box; cloud_load
is "$rc/$CLOUD_ENABLED/$CLOUD_TYPE/$CLOUD_REMOTE/$CLOUD_DIR/$CLOUD_KEEP/$CLOUD_BWLIMIT/$CLOUD_HOST/$CLOUD_USER/$CLOUD_PORT" "0/0/sftp/gn-box/gn-box/10/8M/u123456.your-storagebox.de/u123456/23" "neu sftp: Ziel angelegt, startet AUS, Port 23 $(head -c 300 "$T/new.out") $(cat "$OUT")"
grep -qxF '[gn-box]' "$CLOUD_RCLONE_CONF" && grep -qx "key_file = $CLOUD_KEYS_D/box" "$CLOUD_RCLONE_CONF" && grep -qx "known_hosts_file = $CLOUD_KEYS_D/box.known_hosts" "$CLOUD_RCLONE_CONF" && grep -qx 'port = 23' "$CLOUD_RCLONE_CONF"; t $(( $? == 0 )) "neu sftp: rclone-Abschnitt mit eigenem Schlüssel + gepinntem Host-Schlüssel"
head -c "$(stat -c %s "$T/rc.before")" "$CLOUD_RCLONE_CONF" | cmp -s - "$T/rc.before"; t $(( $? == 0 )) "neu: vorhandene Zugänge bleiben Byte für Byte unverändert"
is "$(stat -c %a "$CLOUD_RCLONE_CONF")/$(stat -c %a "$CLOUD_KEYS_D")/$(stat -c %a "$CLOUD_KEYS_D/box")/$(stat -c %a "$CLOUD_KEYS_D/box.known_hosts")" "600/700/600/600" "neu sftp: Rechte rclone.conf 600, Schlüsselordner 700, Schlüssel 600"
grep -q 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPUB' "$T/new.out" && ! grep -q PRIVATSCHLUESSEL "$T/new.out" && ! grep -q PRIVATSCHLUESSEL "$CLOUD_CONF"; t $(( $? == 0 )) "neu sftp: zeigt nur den öffentlichen Schlüssel"
grep -q '^\[u123456.your-storagebox.de\]:23 ssh-ed25519' "$CLOUD_KEYS_D/box.known_hosts" && ! grep -q '^#' "$CLOUD_KEYS_D/box.known_hosts"; t $(( $? == 0 )) "neu sftp: known_hosts nur gültige Zeilen"
: > "$OUT"; ( co; CO_TYP=sftp CO_HOST=u1.example CO_USER=u1 CO_DIR=x CO_KEEP=3; cloud_new box ) </dev/null >/dev/null 2>&1; grep -q '^DIE Ziel „box“ gibt es schon' "$OUT"; t $(( $? == 0 )) "neu: vorhandenes Ziel → abgelehnt"
printf '[gn-belegt]\ntype = drive\n' >> "$CLOUD_RCLONE_CONF"
: > "$OUT"; ( co; CO_TYP=sftp CO_HOST=u1.example CO_USER=u1 CO_DIR=x CO_KEEP=3; cloud_new belegt ) </dev/null >/dev/null 2>&1; grep -q '^DIE Zugang „gn-belegt“ steht schon' "$OUT" && [ ! -e "$CLOUD_CONF_D/belegt.conf" ]; t $(( $? == 0 )) "neu: vorhandener Zugang gn-NAME wird nie überschrieben"
nb() { : > "$OUT"; ( co; CO_TYP=$1 CO_HOST=$2 CO_USER=$3 CO_PORT=$4 CO_DIR=$5 CO_KEEP=$6 CO_ENDPOINT=${7:-} CO_LOCK=${8:-}; cloud_new bad ) </dev/null >/dev/null 2>&1; [ -e "$CLOUD_CONF_D/bad.conf" ] && echo 1 || echo 0; }
is "$(nb sftp 'h;reboot' u 23 x 3)$(nb sftp '-oProxyCommand=x' u 23 x 3)$(nb sftp h.example 'u x' 23 x 3)$(nb sftp h.example u 70000 x 3)$(nb sftp h.example u 23 ../x 3)$(nb sftp h.example u 23 x 0)$(nb sftp h.example u 23 x 3 '' 5)$(nb ftp h.example u 23 x 3)$(nb drive h u 23 x 3)$(nb s3 '' '' '' b/x 3 'http://e.example')$(nb s3 '' '' '' b/x 3 'e.example/../x')" "00000000000" "neu: ungültige Host/Benutzer/Port/Ordner/Anzahl/Lock/Typ/http-Endpoint abgelehnt"
grep -q 'ghostnode cloud einrichten bad' <<<"$( : > "$OUT"; ( co; CO_TYP=drive; cloud_new bad ) </dev/null >/dev/null 2>&1; cat "$OUT")"; t $(( $? == 0 )) "neu ohne passenden Typ → Hinweis auf Browser-Anmeldung (einrichten)"
: > "$OUT"; ( co; MOCK_KS_FAIL=1; CO_TYP=sftp CO_HOST=u9.example CO_USER=u9 CO_DIR=x CO_KEEP=3; cloud_new kf ) </dev/null >/dev/null 2>&1
[ ! -e "$CLOUD_CONF_D/kf.conf" ] && ! grep -qxF '[gn-kf]' "$CLOUD_RCLONE_CONF" && [ ! -e "$CLOUD_KEYS_D/kf" ]; t $(( $? == 0 )) "neu sftp: Host-Schlüssel nicht abrufbar → nichts gespeichert"
# S3: Zugang nur über stdin, landet nur in rclone.conf
SEC='GEHEIM/s3+Secret=0123456789abcdef'; KID='AKIDWEB12345678'
: > "$MOCK_LOG"; : > "$OUT"; ( co; CO_TYP=s3 CO_ENDPOINT=https://fsn1.your-objectstorage.com CO_REGION=fsn1 CO_DIR=bucket/web CO_KEEP=7 CO_LOCK=14 CO_STDIN=1; cloud_new hs3 ) <<<"$KID
$SEC" > "$T/s3.out" 2>&1; rc=$?
cloud_use hs3; cloud_load
is "$rc/$CLOUD_ENABLED/$CLOUD_TYPE/$CLOUD_HOST/$CLOUD_LOCK_DAYS/$CLOUD_REMOTE" "0/1/s3/fsn1.your-objectstorage.com/14/gn-hs3" "neu s3: angelegt, Test bestanden → an, Object Lock $(head -c 300 "$T/s3.out")"
awk '/^\[gn-hs3\]$/{f=1;next} /^\[/{f=0} f' "$CLOUD_RCLONE_CONF" > "$T/sec"
grep -qxF "secret_access_key = $SEC" "$T/sec" && grep -qx "access_key_id = $KID" "$T/sec" && grep -qx 'endpoint = https://fsn1.your-objectstorage.com' "$T/sec" && grep -qx 'region = fsn1' "$T/sec" && grep -qx 'provider = Other' "$T/sec"; t $(( $? == 0 )) "neu s3: Zugang in rclone.conf (https-Endpoint, Region)"
! grep -qF "$SEC" "$T/s3.out" "$MOCK_LOG" "$CLOUD_CONF" "$OUT" && ! grep -qsF "$SEC" "$CLOUD_STATUS" && ! grep -qF "$KID" "$CLOUD_CONF" "$MOCK_LOG"; t $(( $? == 0 )) "neu s3: Geheimnis nie in Ausgabe, rclone-Aufrufen (argv), Ziel-Datei oder Status"
! root_func cloud_new | grep -qE 'config (create|update)|--secret|echo "\$sec|echo "\$id'; t $(( $? == 0 )) "neu s3: kein „rclone config create“, Geheimnis nie auf argv/echo"
: > "$OUT"; ( co; CO_TYP=s3 CO_ENDPOINT=e.example CO_DIR=b/x CO_KEEP=3 CO_STDIN=1; cloud_new s3bad ) <<<"kurz
geh eim mit leer" >/dev/null 2>&1; [ ! -e "$CLOUD_CONF_D/s3bad.conf" ] && ! grep -qxF '[gn-s3bad]' "$CLOUD_RCLONE_CONF" && grep -q 'S3-Zugang ungültig' "$OUT"; t $(( $? == 0 )) "neu s3: ungültiger Zugang → nichts gespeichert"
( co; export MOCK_FAIL_COPY=1; CO_TYP=s3 CO_ENDPOINT=e2.example CO_DIR=b/y CO_KEEP=3 CO_STDIN=1; cloud_new s3off ) <<<"$KID
$SEC" >/dev/null 2>&1; (cloud_use s3off; cloud_load; [ "$CLOUD_ENABLED" = 0 ] && [ -f "$CLOUD_CONF" ]); t $(( $? == 0 )) "neu s3: Test fehlgeschlagen → Ziel bleibt aus"
# aendern
: > "$OUT"; ( co; CO_DIR=gn-neu CO_KEEP=20 CO_BW=- CO_AN=1; cloud_edit box ) >/dev/null 2>&1; cloud_use box; cloud_load
is "$CLOUD_DIR/$CLOUD_KEEP/$CLOUD_BWLIMIT/$CLOUD_ENABLED/$CLOUD_HOST" "gn-neu/20//1/u123456.your-storagebox.de" "aendern: Ordner, Anzahl, Bandbreite, an – Rest bleibt $(cat "$OUT")"
ed() { : > "$OUT"; local b; b=$(cat "$CLOUD_CONF_D/box.conf"); ( co; eval "$1"; cloud_edit "${2:-box}" ) >/dev/null 2>&1; [ "$b" = "$(cat "$CLOUD_CONF_D/box.conf" 2>/dev/null)" ] && echo 0 || echo 1; }
is "$(ed 'CO_KEEP=0')$(ed 'CO_KEEP=366')$(ed 'CO_DIR=../etc')$(ed 'CO_DIR=/a//b')$(ed 'CO_BW="1M;reboot"')$(ed 'CO_LOCK=30')$(ed 'CO_AN=2')$(ed '')$(ed 'CO_KEEP=5' fehlt)" "000000000" "aendern: ungültige Werte, Lock bei sftp, nichts angegeben, unbekanntes Ziel → nichts verändert"
( co; CO_LOCK=0; CO_AN=0; cloud_edit hs3 ) >/dev/null 2>&1; (cloud_use hs3; cloud_load; [ "$CLOUD_LOCK_DAYS/$CLOUD_ENABLED" = 0/0 ]); t $(( $? == 0 )) "aendern s3: Object Lock und aus"
grep -q "^CLOUD_KEEP='20'$" "$CLOUD_CONF_D/box.conf" && [ "$(stat -c %a "$CLOUD_CONF_D/box.conf")" = 640 ]; t $(( $? == 0 )) "aendern: nur über cloud_save (640)"
# Vorfall 01.01.2027: beim alphabetisch letzten Ziel brach „aendern“ unter set -e ab, und jedes andere Ziel galt als „gleicher Ordner“
( mkdir -p "$T/zwei" && CLOUD_CONF_D=$T/zwei && for z in 1:ordner-a:r1 zbox:ordner-b:r2 zbox2:ordner-b:r2; do IFS=: read -r zn zd zr <<<"$z"
    printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='%s'\nCLOUD_TYPE='sftp'\nCLOUD_DIR='%s'\nCLOUD_KEEP='14'\nCLOUD_HOST='h.example'\nCLOUD_USER='u'\n" "$zr" "$zd" > "$CLOUD_CONF_D/$zn.conf"; done
  printf '%s|%s|%s|%s\n' "$(cloud_andere 1 r1 ordner-a | paste -sd, -)" "$(cloud_andere zbox r2 ordner-b | paste -sd, -)" "$(cloud_andere zbox r2 | paste -sd, -)" "$(cloud_andere 1 r1 ordner-b | paste -sd, -)" > "$T/zwei.aus"
  rm -f "$CLOUD_CONF_D/zbox2.conf"
  for z in 1 zbox; do : > "$OUT"; ( set -Eeuo pipefail; co; CO_BW=10M; cloud_edit "$z" ) >/dev/null 2>&1; echo "$z $? $(grep -c 'nutzt schon denselben' "$OUT") $(sed -n "s/^CLOUD_BWLIMIT='\(.*\)'$/\1/p" "$CLOUD_CONF_D/$z.conf")" >> "$T/zwei.aus"; done )
is "$(paste -sd' ' "$T/zwei.aus")" "|zbox2|zbox2| 1 0 0 10M zbox 0 0 10M" "aendern mit zwei Zielen: auch das letzte wird gespeichert, keine falsche Warnung; gleicher Ordner wird weiter erkannt"
is "$(grep -cE '=\$\(while .*&& echo' "$HERE/../../server/module/39-cloud.sh")" "0" "kein „x=\$(while … && echo …)“ mehr (bricht unter set -e ab)"
is "$( bk_conf_load() { BACKUP_TIME=12:30; }; cloud_use box; cloud_status_one 2>/dev/null | grep -c 'nach dem Backup um 12:30' )" "1" "status: zeigt die eingestellte Backup-Uhrzeit"
# liste → .list für die Zentrale
mkdir -p "$MOCK_ROOT/gn-box/gn-neu"; printf x > "$MOCK_ROOT/gn-box/gn-neu/ghostnode-2026-12-01_0317.tar.age"; printf y > "$MOCK_ROOT/gn-box/gn-neu/fremd.txt"
( cloud_use box; cloud_list ) >/dev/null 2>&1; L=$CLOUD_STATUS_D/box.list
grep -qE '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]{8}\|1\|ghostnode-2026-12-01_0317\.tar\.age$' "$L" && ! grep -q fremd "$L" && [ "$(stat -c %a "$L")" = 640 ]; t $(( $? == 0 )) "liste: Ergebnis für die Zentrale (nur Backups, 640)"
# entfernen aus der Zentrale (--yes) mit/ohne Zugang
( YES=1; co; cloud_remove s3off ) </dev/null >/dev/null 2>&1
[ ! -e "$CLOUD_CONF_D/s3off.conf" ] && ls "$CLOUD_CONF_D" | grep -q '^s3off.conf.entfernt-' && grep -qxF '[gn-s3off]' "$CLOUD_RCLONE_CONF"; t $(( $? == 0 )) "entfernen --yes: Ziel umbenannt, Zugang bleibt (ohne --zugang-loeschen)"
( YES=1; co; CLOUD_WIPE=1; cloud_remove box ) </dev/null > "$T/rm.out" 2>&1
! grep -qxF '[gn-box]' "$CLOUD_RCLONE_CONF" && [ ! -e "$CLOUD_KEYS_D/box" ] && [ ! -e "$CLOUD_KEYS_D/box.pub" ] && [ ! -e "$CLOUD_KEYS_D/box.known_hosts" ]; t $(( $? == 0 )) "entfernen --zugang-loeschen: Abschnitt + eigener Schlüssel gelöscht"
grep -qxF '[gdrive]' "$CLOUD_RCLONE_CONF" && grep -qxF '[gn-hs3]' "$CLOUD_RCLONE_CONF" && grep -q 'GEHEIMREFRESH' "$CLOUD_RCLONE_CONF" && [ "$(stat -c %a "$CLOUD_RCLONE_CONF")" = 600 ]; t $(( $? == 0 )) "… andere Zugänge unverändert, rclone.conf bleibt 600"
( cloud_use s3x; CLOUD_ENABLED=0; CLOUD_REMOTE=s3box; CLOUD_TYPE=s3; CLOUD_DIR=other; CLOUD_KEEP=3; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=0; CLOUD_HOST=; CLOUD_USER=; CLOUD_PORT=; cloud_save )
: > "$OUT"; ( YES=1; co; CLOUD_WIPE=1; cloud_remove s3x ) </dev/null >/dev/null 2>&1; grep -qxF '[s3box]' "$CLOUD_RCLONE_CONF" && grep -q '^WARN Zugang „s3box“ bleibt' "$OUT"; t $(( $? == 0 )) "entfernen --zugang-loeschen: geteilter Zugang bleibt (anderes Ziel nutzt ihn)"
: > "$OUT"; ( co; cloud_remove hs3 ) </dev/null >/dev/null 2>&1; [ -f "$CLOUD_CONF_D/hs3.conf" ]; t $(( $? == 0 )) "entfernen ohne --yes und ohne Terminal → nichts verändert"
# alles löschen (cloud aus --zugang-loeschen) aus der Zentrale
cp -p "$CLOUD_RCLONE_CONF" "$T/rc.save"; mkdir -p "$CLOUD_KEYS_D"; printf k > "$CLOUD_KEYS_D/z"; ln -s /etc/passwd "$CLOUD_KEYS_D/link"
( YES=1; co; CLOUD_WIPE=1; cloud_off ) </dev/null >/dev/null 2>&1
[ ! -e "$CLOUD_RCLONE_CONF" ] && [ ! -e "$CLOUD_KEYS_D/z" ] && [ -L "$CLOUD_KEYS_D/link" ] && [ -z "$(cloud_enabled_names)" ]; t $(( $? == 0 )) "aus --zugang-loeschen --yes: alle Ziele aus, rclone.conf + eigene Schlüssel gelöscht (Links nicht verfolgt)"
unlink "$CLOUD_KEYS_D/link"; cp -p "$T/rc.save" "$CLOUD_RCLONE_CONF"; for n in 1 drive2 s3; do ( cloud_use "$n"; cloud_load; CLOUD_ENABLED=1; cloud_save ); done
for f in s3x.conf hs3.conf s3off.conf; do [ -f "$CLOUD_CONF_D/$f" ] && unlink "$CLOUD_CONF_D/$f"; done
for f in "${CLOUD_CONF_D:?}"/*.entfernt-*; do [ -f "$f" ] && unlink "$f"; done; co

# ---- Server-Backup: einstellen + pruefen (Block gn-backupcfg)
BACKUP_CONF=$CONF_DIR/backup.conf; BACKUP_ARCH_DIR=$T/bkarch; BACKUP_VERIFY_STATUS=$T/var/lib/ghostnode/backup-verify.status; BACKUP_CRON_FILE=$T/cron.ghostnode; BACKUP_SCRIPT=$T/sbin/ghostnode-backup
mkdir -p "$BACKUP_ARCH_DIR"
printf 'SHELL=/bin/sh\n17 3 * * * root ghostnode-run backup /usr/local/sbin/ghostnode-backup\n41 4 * * * root ghostnode-run update x\n' > "$BACKUP_CRON_FILE"
printf '#!/bin/bash\n# BACKUP_KEEP_DAYS\n' > "$BACKUP_SCRIPT"
is "$(bk_cron_spec)" "17 3 * * *" "einstellen: Standard 03:17 / 14 Tage"
: > "$OUT"; ( ARGS=(einstellen --tage=30 --zeit=02:05); bk_settings ) >/dev/null 2>&1; bk_conf_load
is "$BACKUP_KEEP_DAYS/$BACKUP_TIME/$(sed -n 2p "$BACKUP_CRON_FILE")/$(sed -n 3p "$BACKUP_CRON_FILE")" "30/02:05/5 2 * * * root ghostnode-run backup /usr/local/sbin/ghostnode-backup/41 4 * * * root ghostnode-run update x" "einstellen: Tage + Zeit gespeichert, nur die Backup-Zeile geändert $(cat "$OUT")"
is "$(stat -c %a "$BACKUP_CONF")/$(stat -c %a "$BACKUP_CRON_FILE")" "640/644" "einstellen: Rechte backup.conf 640, Cron 644"
for bad in --tage=2 --tage=366 --tage=abc "--tage=3;reboot" --tage=014x --zeit=24:00 --zeit=3:17 "--zeit=03:17 x" --zeit=03:60; do
    ( ARGS=(einstellen "$bad"); bk_settings ) >/dev/null 2>&1; bk_conf_load; [ "$BACKUP_KEEP_DAYS/$BACKUP_TIME" = "30/02:05" ] || echo "BAD $bad"
done | grep -q BAD; t $(( $? != 0 )) "einstellen: ungültige Tage (2, 366, Text, ;) und Zeiten abgelehnt"
printf "BACKUP_KEEP_DAYS='1'\nBACKUP_TIME='\$(reboot)'\n" > "$BACKUP_CONF"; bk_conf_load; is "$BACKUP_KEEP_DAYS/$BACKUP_TIME" "14/03:17" "backup.conf mit ungültigen Werten → Standard (nie ausgeführt)"
grep -qF '[ "$K" -ge 3 ] && [ "$K" -le 365 ] || K=14' "$RSRC" && root_grep -qF -- '-mtime +$K -delete'; t $(( $? == 0 )) "ghostnode-backup liest die Aufbewahrung geprüft (3–365, sonst 14)"
grep -qF 'echo "$(bk_cron_spec) root ghostnode-run backup /usr/local/sbin/ghostnode-backup"' "$RSRC"; t $(( $? == 0 )) "update schreibt die Backup-Zeit aus backup.conf"
vf() { bk_verify >/dev/null 2>&1; echo "$?"; }
is "$(vf)" "1" "pruefen: kein Archiv → Fehler"
A3=$BACKUP_ARCH_DIR/ghostnode-2026-12-03_0317.tar.age; A4=$BACKUP_ARCH_DIR/ghostnode-2026-12-04_0317.tar.age; A5=$BACKUP_ARCH_DIR/ghostnode-2026-12-05_0317.tar.age
printf '%s\n%s\n%s\n' 'age-encryption.org/v1' '-> X25519 abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ' '--- AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' > "$A3"; head -c 4000 /dev/urandom >> "$A3"; touch -d '2026-12-03 03:20' "$A3"
cp -p "$A3" "$A4"; touch -d '2026-12-04 03:20' "$A4"
ln -s /etc/passwd "$BACKUP_ARCH_DIR/ghostnode-2026-12-09_0317.tar.age"
is "$(vf)/$(sed -n 's/^rc=//p' "$BACKUP_VERIFY_STATUS")/$(sed -n 's/^file=//p' "$BACKUP_VERIFY_STATUS")" "0/0/ghostnode-2026-12-04_0317.tar.age" "pruefen: gültiger age-Kopf → ok (Link als „neuestes“ ignoriert)"
grep -q '^msg=ok: age-Kopf gültig (1 Schlüssel)' "$BACKUP_VERIFY_STATUS" && [ "$(stat -c %a "$BACKUP_VERIFY_STATUS")" = 640 ]; t $(( $? == 0 )) "pruefen: Ergebnis 640 mit Meldung"
! root_func bk_verify | grep -qE 'age -d|age --decrypt|-i [^ ]*key'; t $(( $? == 0 )) "pruefen entschlüsselt nie"
mk() { printf "$1" > "$A5"; head -c 3000 /dev/urandom >> "$A5"; touch -d '2026-12-05 03:20' "$A5"; }
mk 'kein-age\n'; is "$(vf)" "1" "pruefen: falscher Kopf → beschädigt"
mk 'age-encryption.org/v1\n--- AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\n'; is "$(vf)" "1" "pruefen: ohne Empfänger → beschädigt"
mk 'age-encryption.org/v1\n-> X25519 abc\n'; is "$(vf)" "1" "pruefen: ohne MAC-Zeile → beschädigt"
: > "$A5"; touch -d '2026-12-05 03:20' "$A5"; is "$(vf)" "1" "pruefen: leere Datei → Fehler"
printf 'age-encryption.org/v1\n-> X25519 abc\n--- AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\nx' > "$A5"; touch -d '2026-12-05 03:20' "$A5"
is "$(vf)" "2" "pruefen: deutlich kleiner als das vorige → Warnung"
unlink "$A3"; unlink "$A4"; unlink "$A5"; unlink "$BACKUP_ARCH_DIR/ghostnode-2026-12-09_0317.tar.age"
mkdir -p "$T/tarsrc"; printf a > "$T/tarsrc/einstellungen.tar.gz"; tar -cf "$BACKUP_ARCH_DIR/ghostnode-2026-12-06_0317.tar" -C "$T/tarsrc" .
is "$(vf)" "2" "pruefen: unverschlüsselt, aber lesbar → Warnung"; grep -q 'UNVERSCHLÜSSELT' "$BACKUP_VERIFY_STATUS"; t $(( $? == 0 )) "… mit Hinweis"
printf 'kaputt' > "$BACKUP_ARCH_DIR/ghostnode-2026-12-07_0317.tar"; is "$(vf)" "1" "pruefen: kaputtes tar → Fehler"

# ---- Agent: cloud-Angaben in status.json (ohne Geheimnisse)
root_agent_body > "$T/agent_body.py"
{ echo "ROOT_SCRIPT='/x'"; echo "APP_GROUP='root'"; cat "$T/agent_body.py"; } > "$T/agent.py"
( cloud_use 1; cloud_status_write 0 ghostnode-2026-12-03_0317.tar.age 1234 14 ok 99999 )
mkdir -p "$T/old/etc"; printf "CLOUD_ENABLED='1'\nCLOUD_REMOTE='alt'\nCLOUD_TYPE='sftp'\nCLOUD_DIR='x'\nCLOUD_KEEP='7'\n" > "$T/old/etc/cloud.conf"
cat > "$T/agent_t.py" <<'PYT'
import sys, json, importlib.util
T, cd, sd = sys.argv[1:4]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')   # S2: Testpfad /x ist kein echtes Root-Script (eigener Test: libexec_trust_root_test.sh)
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
root_grep -q "out\['cloud'\] = cloud_info()"; t $(( $? == 0 )) "Agent: status.json bekommt „cloud“"
root_grep -q "'backup': (\[ '/usr/local/sbin/ghostnode-backup'\], 18000)"; t $(( $? == 0 )) "Agent: Backup-Aktion darf 5 h laufen (Mailcow mit Postfächern bis 4 h, dazu Cloud-Ziele)"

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
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')   # S2: Testpfad /x ist kein echtes Root-Script (eigener Test: libexec_trust_root_test.sh)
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
root_grep -q "out\['backup'\] = backup_info()"; t $(( $? == 0 )) "Agent: status.json bekommt „backup“"
! sed -n '/^def backup_info():/,/^    return /p' "$RSRC" | grep -qE "open\(|tarfile|read\("; t $(( $? == 0 )) "Agent: backup_info öffnet keine Archive und liest keine Schlüssel"
rm -f "$CLOUD_CONF_D/link.conf"

# ---- Agent: neue Aufträge der Zentrale (anlegen/ändern/entfernen/liste/alles löschen/Plan/Prüfen) + S3-Umschlag + Anzeige-Felder
AG=$T/ag; mkdir -p "$AG/cloud.d" "$AG/status.d" "$AG/keys" "$AG/req" "$AG/res" "$AG/bk"
printf "CLOUD_ENABLED='0'\nCLOUD_REMOTE='gn-box'\nCLOUD_TYPE='sftp'\nCLOUD_DIR='gn'\nCLOUD_KEEP='7'\nCLOUD_HOST='u1.your-storagebox.de'\nCLOUD_USER='u1'\nCLOUD_PORT='23'\n" > "$AG/cloud.d/box.conf"
printf 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUBPUB1 ghostnode-cloud-box\n' > "$AG/keys/box.pub"
printf 'PRIVATSCHLUESSEL\n' > "$AG/keys/box"
printf '2026-12-01 03:20:00|123|ghostnode-2026-12-01_0317.tar.age\n|x|../../etc/passwd\n2026-12-02 03:20:00|9|fremd.txt\n' > "$AG/status.d/box.list"
printf "BACKUP_KEEP_DAYS='30'\nBACKUP_TIME='02:05'\n" > "$AG/backup.conf"
printf 'time=1700000000\nrc=0\nfile=ghostnode-2026-12-04_0317.tar.age\nsize=99\nmsg=ok: age-Kopf gültig\n' > "$AG/verify"
printf 'age1k3yaj2yfn4g8f8vfe8jkxj99m2sm62nupxe0yxgymfuzjhhaw95svsau93\n# Kommentar\nAGE-SECRET-KEY-1GEHEIM\n' > "$AG/rcpt"
printf '@besitzerin\n' > "$AG/superusers"; chmod 644 "$AG/superusers"
cat > "$T/agent_new.py" <<'PYT'
import sys, json, importlib.util, os, subprocess, base64, time, glob
T, AG = sys.argv[1:3]
spec = importlib.util.spec_from_file_location('agent', T + '/agent.py'); a = importlib.util.module_from_spec(spec)
sys.argv = ['agent']; spec.loader.exec_module(a); a.root_script_ok = lambda: (True, '')   # S2: Testpfad /x ist kein echtes Root-Script (eigener Test: libexec_trust_root_test.sh)
a.CLOUD_CONF_D = AG + '/cloud.d'; a.CLOUD_STATUS_D = AG + '/status.d'; a.CLOUD_KEYS_D = AG + '/keys'; a.CLOUD_CONF = AG + '/fehlt'
def sa(act, arg):
    r = a.special_action(act, arg)
    return 'NONE' if r is None else ('ERR' if r[0][0] == 'sh' else ' '.join(r[0][1:]) + ' t=%d' % r[1])
for act, arg in [
    ('cloud_add', 'neu sftp host=u2.your-storagebox.de user=u2 dir=gn keep=7'),
    ('cloud_add', 'neu sftp host=u2.example user=u2 port=23 dir=a/b keep=14 bw=10M'),
    ('cloud_add', 'neu s3 endpoint=fsn1.your-objectstorage.com region=fsn1 dir=bucket/gn keep=7 lock=30'),
    ('cloud_edit', 'box keep=20 dir=neu bw=- an=1'),
    ('cloud_remove', 'box'), ('cloud_remove', 'box zugang'), ('cloud_list', 'box'), ('cloud_wipe', 'alle'),
    ('backup_plan', 'tage=30 zeit=02:05'), ('backup_plan', 'zeit=23:59'),
    # ungültig
    ('cloud_add', 'box sftp host=h.example user=u dir=x keep=3'), ('cloud_add', 'neu ftp host=h.example user=u dir=x keep=3'),
    ('cloud_add', 'neu sftp host=h;reboot user=u dir=x keep=3'), ('cloud_add', 'neu sftp host=-oProxyCommand=x user=u dir=x keep=3'),
    ('cloud_add', 'neu sftp host=h.example user=u dir=../x keep=3'), ('cloud_add', 'neu sftp host=h.example user=u dir=x keep=0'),
    ('cloud_add', 'neu sftp host=h.example user=u dir=x'), ('cloud_add', 'neu sftp host=h.example user=u dir=x keep=3 lock=5'),
    ('cloud_add', 'neu sftp host=h.example user=u dir=x keep=3 keep=4'), ('cloud_add', 'neu s3 endpoint=http://e dir=x keep=3'),
    ('cloud_add', 'neu s3 endpoint=e.example dir=x keep=3 secret=abc'), ('cloud_add', '../x sftp host=h.example user=u dir=x keep=3'),
    ('cloud_add', 'neu sftp host=h.example user=u port=70000 dir=x keep=3'), ('cloud_add', 'neu sftp host=h..example user=u dir=x keep=3'),
    ('cloud_edit', 'box'), ('cloud_edit', 'fehlt keep=3'), ('cloud_edit', 'box keep=999'), ('cloud_edit', 'box an=ja'), ('cloud_edit', 'box host=x.example'),
    ('cloud_edit', 'box bw=1M;reboot'), ('cloud_remove', 'box alles'), ('cloud_remove', 'fehlt'), ('cloud_remove', 'box zugang x'),
    ('cloud_list', 'fehlt'), ('cloud_list', '../box'), ('cloud_wipe', ''), ('cloud_wipe', 'ja'),
    ('backup_plan', 'tage=2'), ('backup_plan', 'tage=366'), ('backup_plan', 'zeit=24:00'), ('backup_plan', ''), ('backup_plan', 'tage=7 tage=8'), ('backup_plan', 'rm=1')]:
    print('SA|' + act + '|' + json.dumps(arg) + '|' + sa(act, arg))
print('PLAIN', sorted(x for x in ('cloud_add', 'cloud_edit', 'cloud_remove', 'cloud_list', 'cloud_wipe', 'backup_plan', 'backup_verify') if x in a.PLAIN))
print('ACTRE', all(__import__('re').fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', x) for x in ('cloud_add', 'cloud_edit', 'cloud_remove', 'cloud_list', 'cloud_wipe', 'backup_plan', 'backup_verify')))
print('VERIFY', ' '.join(a.ACTIONS['backup_verify'][0][1:]), a.ACTIONS['backup_verify'][1])
c = a.cloud_target('box', AG + '/cloud.d/box.conf', AG + '/status.d/box.status')
print('TGT', json.dumps(c, sort_keys=True))
a.BACKUP_DIR = AG + '/bk'; a.BACKUP_HOOKS_D = AG + '/fehlt'; a.BACKUP_RECIPIENTS = AG + '/rcpt'; a.BACKUP_CONF = AG + '/backup.conf'; a.BACKUP_VERIFY = AG + '/verify'
print('BKI', json.dumps(a.backup_info(), sort_keys=True, ensure_ascii=False))
# S3-Umschlag: RSA-OAEP an den öffentlichen Schlüssel aus status.json, nur root kann öffnen, gebunden an Auftrag/Ziel/Zeit
a.SEAL_KEY = AG + '/seal.key'
pub = a.seal_pub()
print('PUB', pub.startswith('-----BEGIN PUBLIC KEY-----') and 'PRIVATE' not in pub, oct(os.stat(a.SEAL_KEY).st_mode & 0o777), a.seal_pub() == pub)
open(AG + '/pub.pem', 'w').write(pub)
def seal(d):
    r = subprocess.run(['openssl', 'pkeyutl', '-encrypt', '-pubin', '-inkey', AG + '/pub.pem', '-pkeyopt', 'rsa_padding_mode:oaep'], input=json.dumps(d).encode(), capture_output=True)
    return base64.b64encode(r.stdout).decode()
SEC = 'GEHEIM/s3+Secret=0123456789abcdef'; rid = 'a' * 16
good = seal({'rid': rid, 'n': 'neu', 'ts': int(time.time()), 'k': 'AKIDWEB12345678', 's': SEC})
print('OPEN', a.seal_open(good, rid, 'neu') == 'AKIDWEB12345678\n' + SEC + '\n')
print('BAD', [a.seal_open(x, r, n) is None for x, r, n in [(good, 'b' * 16, 'neu'), (good, rid, 'anders'),
      (seal({'rid': rid, 'n': 'neu', 'ts': int(time.time()) - 3600, 'k': 'AKIDWEB12345678', 's': SEC}), rid, 'neu'),
      (seal({'rid': rid, 'n': 'neu', 'ts': int(time.time()), 'k': 'AKID WEB', 's': SEC}), rid, 'neu'),
      (good[:-8] + 'AAAAAAA=', rid, 'neu'), ('', rid, 'neu'), (None, rid, 'neu'), ('x' * 600, rid, 'neu')]])
os.chmod(a.SEAL_KEY, 0o640); print('PERM', a.seal_pub() == '' and a.seal_open(good, rid, 'neu') is None); os.chmod(a.SEAL_KEY, 0o600)
# requests(): Umschlag → stdin des Root-Scripts; nie in results/ oder im Protokoll
a.REQ = AG + '/req'; a.RES = AG + '/res'; a.SUPERUSERS = AG + '/superusers'; a.OTP_KEY = AG + '/otp.key'; a.OTP_LAST = AG + '/otp.last'; a.LOG = AG + '/agent.log'
fd = os.open(a.OTP_KEY, os.O_WRONLY | os.O_CREAT, 0o600); os.write(fd, b'JBSWY3DPEHPK3PXP'); os.close(fd)
step0 = int(time.time()) // 30 - 5
codes = iter(a.otp_code(base64.b32decode('JBSWY3DPEHPK3PXP'), step0 + i) for i in range(5))
calls = []
def fake_sh(cmd, t=20, inp=None): calls.append((cmd, inp)); return 0, 'ok ' + ' '.join(cmd[-3:])
a.sh = fake_sh
import fcntl
a.open = open
def req(rid, act, arg, **kw):
    d = dict({'id': rid, 'action': act, 'arg': arg, 'by': 'besitzerin', 'ts': int(time.time()), 'otp': next(codes)}, **kw)
    f = a.REQ + '/' + rid + '.json'; json.dump(d, open(f, 'w')); os.utime(f, (time.time() + len(calls_order), time.time() + len(calls_order))); calls_order.append(rid)
calls_order = []
lockf = '/run/ghostnode-agent.lock'
req(rid, 'cloud_add', 'neu s3 endpoint=fsn1.your-objectstorage.com dir=bucket/gn keep=7', seal=good)
req('c' * 16, 'cloud_add', 'neu2 s3 endpoint=fsn1.your-objectstorage.com dir=bucket/gn keep=7', seal=good)   # Umschlag gehört zu einem anderen Auftrag
req('d' * 16, 'cloud_add', 'neu3 s3 endpoint=fsn1.your-objectstorage.com dir=bucket/gn keep=7')               # ohne Umschlag
req('e' * 16, 'cloud_edit', 'box keep=9', seal=good)                                                            # Umschlag bei anderen Aufträgen ignoriert
a.requests()
for cmd, inp in calls: print('CALL', ' '.join(cmd[4:]), 'INP' if inp else 'NOINP', inp == 'AKIDWEB12345678\n' + SEC + '\n')
res = {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
print('RES', json.dumps({k: (v['state'], v['arg']) for k, v in sorted(res.items())}, ensure_ascii=False))
blob = ''.join(open(f).read() for f in glob.glob(a.RES + '/*.json')) + open(a.LOG).read()
print('LEAK', SEC in blob, good[:40] in blob, 'AKIDWEB' in blob)
# Besitzerin, 2026-12-05: RootAdmin brauchen keinen Server-Code – auch ohne eingerichteten Schlüssel laufen neue Ziele / alles löschen / Bearbeiten
os.unlink(a.OTP_KEY); calls.clear(); codes = iter(['', '', '', '', ''])
req('f' * 16, 'cloud_add', 'neu5 sftp host=h.example user=u dir=x keep=3'); req('0' * 16, 'cloud_wipe', 'alle'); req('1' * 16, 'cloud_edit', 'box keep=8')
a.requests()
res = {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
print('NOOTP', [res['f' * 16]['state'], res['0' * 16]['state'], res['1' * 16]['state']], len(calls))
# normale Admins (kein RootAdmin): neue Ziele nie (auch nicht mit Code), Bearbeiten ohne eingerichteten Schlüssel nicht
calls.clear()
def req2(rid, act, arg):
    d = {'id': rid, 'action': act, 'arg': arg, 'by': 'admin2', 'ts': int(time.time())}
    json.dump(d, open(a.REQ + '/' + rid + '.json', 'w'))
req2('2' * 16, 'cloud_add', 'neu6 sftp host=h.example user=u dir=x keep=3'); req2('3' * 16, 'cloud_edit', 'box keep=8')
a.requests()
res = {os.path.basename(f)[:-5]: json.load(open(f)) for f in glob.glob(a.RES + '/*.json')}
print('ADMIN', [res['2' * 16]['state'], res['3' * 16]['state']], 'nur RootAdmins' in res['2' * 16]['out'], 'agent-2fa' in res['3' * 16]['out'], len(calls))
PYT
python3 "$T/agent_new.py" "$T" "$AG" > "$T/agent_new.log" 2>&1
na() { grep -F "SA|$1|$2|" "$T/agent_new.log" | cut -d'|' -f4; }
is "$(na cloud_add '"neu sftp host=u2.your-storagebox.de user=u2 dir=gn keep=7"')" "/x cloud neu neu --typ=sftp --dir=gn --host=u2.your-storagebox.de --keep=7 --benutzer=u2 --yes t=900" "Agent: cloud_add sftp → ghostnode cloud neu (Argumente einzeln) $(head -c 400 "$T/agent_new.log")"
is "$(na cloud_add '"neu s3 endpoint=fsn1.your-objectstorage.com region=fsn1 dir=bucket/gn keep=7 lock=30"')" "/x cloud neu neu --typ=s3 --dir=bucket/gn --endpoint=fsn1.your-objectstorage.com --keep=7 --lock=30 --region=fsn1 --zugang-stdin --yes t=900" "Agent: cloud_add s3 → Zugang nur über stdin (--zugang-stdin)"
is "$(na cloud_edit '"box keep=20 dir=neu bw=- an=1"')" "/x cloud aendern box --an=1 --bwlimit=- --dir=neu --keep=20 --yes t=300" "Agent: cloud_edit → ghostnode cloud aendern"
is "$(na cloud_remove '"box"')/$(na cloud_remove '"box zugang"')" "/x cloud entfernen box --yes t=300//x cloud entfernen box --yes --zugang-loeschen t=300" "Agent: cloud_remove [zugang]"
is "$(na cloud_list '"box"')/$(na cloud_wipe '"alle"')" "/x cloud liste box t=600//x cloud aus --zugang-loeschen --yes t=300" "Agent: cloud_list, cloud_wipe nur mit „alle“"
is "$(na backup_plan '"tage=30 zeit=02:05"')/$(na backup_plan '"zeit=23:59"')" "/x backup einstellen --tage=30 --zeit=02:05 t=120//x backup einstellen --zeit=23:59 t=120" "Agent: backup_plan → ghostnode backup einstellen"
n=$(grep -c '^SA|.*|ERR$' "$T/agent_new.log"); is "$n" "33" "Agent: ungültige neue/vorhandene Ziele, Werte, Schlüssel, Doppelte, http, Pfade abgelehnt"
grep -q "^PLAIN \['backup_verify'\]$" "$T/agent_new.log"; t $(( $? == 0 )) "Agent: nur backup_verify ohne Server-Code (liest nur), alles andere mit"
grep -q "^ACTRE True$" "$T/agent_new.log" && grep -q "^VERIFY /x backup pruefen 900$" "$T/agent_new.log"; t $(( $? == 0 )) "Agent: Auftragsnamen gültig, backup_verify → ghostnode backup pruefen"
J=$(sed -n 's/^TGT //p' "$T/agent_new.log")
python3 -c '
import json,sys; c=json.loads(sys.argv[1])
assert c["host"]=="u1.your-storagebox.de" and c["user"]=="u1" and c["port"]==23 and c["pubkey"].startswith("ssh-ed25519 AAAAC3") and c["pubkey"].endswith("ghostnode-cloud-box")
assert [f["name"] for f in c["listing"]["files"]]==["ghostnode-2026-12-01_0317.tar.age"] and c["listing"]["files"][0]["size"]==123 and c["listing"]["time"]>0
assert "PRIVAT" not in sys.argv[1]' "$J" 2>"$T/tgterr"; t $(( $? == 0 )) "Agent: Ziel mit Host/Benutzer/Port, öffentlichem Schlüssel, Cloud-Liste (nur Backup-Namen) $(head -c 300 "$T/tgterr")"
J=$(sed -n 's/^BKI //p' "$T/agent_new.log")
python3 -c '
import json,sys; b=json.loads(sys.argv[1])
assert b["local_newest"] is False and b["keep_days"]==30 and b["schedule"]=="5 2 * * *" and b["verify"]["rc"]==0 and b["verify"]["file"]=="ghostnode-2026-12-04_0317.tar.age"
assert b["recipient_keys"]==["age1k3yaj2yf…vsau93"] and b["disk"]["total"]>0 and b["sqlite_copy"] is True and "mirror" not in b' "$J" 2>"$T/bkierr"; t $(( $? == 0 )) "Agent: Plan aus backup.conf, letzte Prüfung, Empfänger (öffentlich, gekürzt), freier Platz, SQLite-Kopie statt Spiegel $(head -c 300 "$T/bkierr")"
! grep -q 'AGE-SECRET-KEY' <<<"$J"; t $(( $? == 0 )) "Agent: ein privater age-Schlüssel in der Empfängerliste wird nie gemeldet"
grep -q "^PUB True 0o600 True$" "$T/agent_new.log"; t $(( $? == 0 )) "Umschlag: Schlüssel 0600 erzeugt, nur öffentlicher Teil gemeldet"
grep -q "^OPEN True$" "$T/agent_new.log" && grep -q "^BAD \[True, True, True, True, True, True, True, True\]$" "$T/agent_new.log" && grep -q "^PERM True$" "$T/agent_new.log"; t $(( $? == 0 )) "Umschlag: nur für diesen Auftrag/dieses Ziel, frisch, gültige Zeichen; falsche Rechte → nichts $(grep -E '^(OPEN|BAD|PERM)' "$T/agent_new.log" | tr '\n' ' ')"
is "$(grep '^CALL' "$T/agent_new.log" | tr '\n' ';')" "CALL bash /x cloud neu neu --typ=s3 --dir=bucket/gn --endpoint=fsn1.your-objectstorage.com --keep=7 --zugang-stdin --yes INP True;CALL bash /x cloud aendern box --keep=9 --yes NOINP False;" "requests: Zugang nur über stdin an den passenden Auftrag"
grep -q '"cccccccccccccccc": \["abgelehnt"' "$T/agent_new.log" && grep -q '"dddddddddddddddd": \["abgelehnt"' "$T/agent_new.log"; t $(( $? == 0 )) "requests: fremder/fehlender Umschlag → abgelehnt, nichts ausgeführt"
grep -q '^LEAK False False False$' "$T/agent_new.log"; t $(( $? == 0 )) "requests: Geheimnis, Umschlag und Schlüssel-ID nie in results/ oder im Agent-Protokoll"
grep -q "^NOOTP \['ok', 'ok', 'ok'\] 3$" "$T/agent_new.log"; t $(( $? == 0 )) "requests: RootAdmin ohne Server-Code (auch ohne Schlüssel): neue Ziele, alles löschen, bearbeiten $(grep '^NOOTP' "$T/agent_new.log")"
grep -q "^ADMIN \['abgelehnt', 'abgelehnt'\] True True 0$" "$T/agent_new.log"; t $(( $? == 0 )) "requests: normale Admins – neue Ziele nur RootAdmins, sonst nur mit eingerichtetem Server-Code $(grep '^ADMIN' "$T/agent_new.log")"
root_grep -q "out\['seal_pub'\] = seal_pub()"; t $(( $? == 0 )) "Agent: status.json bekommt den öffentlichen Umschlag-Schlüssel"

# ---- Befehl, Hilfe, Vervollständigung, Prüfung
grep -q '^    cloud) \[ -f "\$CONF" \] || die .*cmd_cloud ;;$' "$RSRC"; t $(( $? == 0 )) "Befehl „ghostnode cloud“ eingebaut"
grep -qF '  cloud [ziele|status|einrichten|test|jetzt|liste|an|aus|entfernen] [NAME]' "$RSRC" && root_grep -q 'compgen -W "ziele status einrichten neu aendern test jetzt liste an aus entfernen"' && grep -qF '  backup [einstellen [--tage=N] [--zeit=HH:MM]|pruefen]' "$RSRC"; t $(( $? == 0 )) "Hilfe + Tab-Vervollständigung"
root_grep -q '^    cloud_check$'; t $(( $? == 0 )) "„ghostnode check“ prüft die Cloud-Kopie"
grep -q 'cloud_migrate || warn' "$RSRC" && grep -qF 'if [ -n "$(cloud_enabled_names)" ]; then ( cloud_rclone_install )' "$RSRC"; t $(( $? == 0 )) "update: Übernahme + rclone, sobald ein Ziel an ist"
root_grep -qF -- '--- Cloud-Kopie (je Ziel)'; t $(( $? == 0 )) "bericht: Cloud-Kopie je Ziel"

echo "cloud_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
