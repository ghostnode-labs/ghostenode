#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# „Archive nur in der Cloud“ (ghostnode backup einstellen --nur-cloud=an, backup aufraeumen): es geht um Löschen – geprüft wird vor
# allem, was BLEIBEN muss. Nur Attrappen: rclone ist ein Platzhalter-Script mit einer „Cloud“ in einem Wegwerf-Ordner; kein Netz, keine Konten.
# Aufruf: bash tools/tests/backupnurbox_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; chmod 750 "$CONF_DIR"
eval "$(sed -n '/^save_kv() {/,/^}/p' "$RSRC")"
eval "$(root_block cloud)"
eval "$(root_block backupcfg)"
OUT=$T/out.log; : > "$OUT"
step() { :; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; echo "DIE $*" >&2; exit 1; }
CLOUD_OLD_CONF=$CONF_DIR/cloud.conf; CLOUD_OLD_STATUS=$T/var/cloud.status; CLOUD_CONF_D=$CONF_DIR/cloud.d; CLOUD_STATUS_D=$T/var/cloud.d
CLOUD_RCLONE_CONF=$CONF_DIR/rclone.conf; CLOUD_BACKUP_DIR=$T/backups; CLOUD_BIN=$T/bin/rclone; CLOUD_UPLOADER=$T/sbin/ghostnode-cloud-upload
CLOUD_RECIPIENTS=$CONF_DIR/backup-recipients.txt; CLOUD_BACKUP_LOCK=$T/backup.lock; CLOUD_LIST_TIMEOUT=20
BACKUP_CONF=$CONF_DIR/backup.conf; BACKUP_ARCH_DIR=$CLOUD_BACKUP_DIR; BACKUP_CRON_FILE=$T/cron; BACKUP_SCRIPT=$T/sbin/ghostnode-backup
mkdir -p "$T/bin" "$T/sbin" "$T/remote"; printf '#!/bin/bash\n# BACKUP_KEEP_DAYS\n' > "$BACKUP_SCRIPT"
printf '17 3 * * * root ghostnode-run backup /usr/local/sbin/ghostnode-backup\n' > "$BACKUP_CRON_FILE"

export MOCK_ROOT=$T/remote MOCK_LOG=$T/rclone.log; : > "$MOCK_LOG"
cat > "$CLOUD_BIN" <<'MOCK'
#!/bin/bash
args=(); while [ $# -gt 0 ]; do case "$1" in --config) shift 2 ;; *) args+=("$1"); shift ;; esac; done
echo "${args[*]}" >> "$MOCK_LOG"
path() { local r=${1%%:*} p=${1#*:}; echo "$MOCK_ROOT/$r/$p"; }
case "${args[0]}" in
  version) echo "rclone v1.76.0" ;;
  copyto) [ "${MOCK_FAIL_COPY:-0}" = 1 ] && exit 1; [ "${MOCK_HANG_COPY:-}" = "${args[2]%%:*}" ] && exec sleep 60; [ "${MOCK_KILL_COPY:-}" = "${args[2]%%:*}" ] && { kill -9 "$MOCK_LAUF"; exit 1; }; d=$(path "${args[2]}"); mkdir -p "$(dirname "$d")"; cp -p "${args[1]}" "$d" ;;
  lsf)
    fmt=tsp; sep=';'; tgt=; i=1
    while [ $i -lt ${#args[@]} ]; do case "${args[$i]}" in --format) i=$((i+1)); fmt=${args[$i]} ;; --separator) i=$((i+1)); sep=${args[$i]} ;; --files-only) ;; *) tgt=${args[$i]} ;; esac; i=$((i+1)); done
    d=$(path "$tgt")
    # nur die Abfrage fürs lokale Aufräumen (Format „sp“) stören – Upload und Aufräumen im Ziel laufen normal
    if [ "$fmt" = sp ] && [ "${MOCK_FAIL_LSF:-}" = "${tgt%%:*}" ]; then for f in "$d"/*; do [ -f "$f" ] && echo "$(stat -c %s "$f")$sep${f##*/}"; done; exit 1; fi
    if [ "$fmt" = sp ] && [ "${MOCK_SLOW:-}" = "${tgt%%:*}" ]; then for f in "$d"/*; do [ -f "$f" ] && echo "$(stat -c %s "$f")$sep${f##*/}"; done; exec sleep 30; fi
    [ -e "$d" ] || exit 3
    if [ -f "$d" ]; then files=("$d"); else files=(); for f in "$d"/*; do [ -f "$f" ] && files+=("$f"); done; fi
    for f in ${files[@]+"${files[@]}"}; do
      line=; for (( k=0; k<${#fmt}; k++ )); do c=${fmt:$k:1}; [ $k -gt 0 ] && line+=$sep
        case $c in t) line+=$(date -r "$f" '+%Y-%m-%d %H:%M:%S') ;; s) line+=$(stat -c %s "$f") ;; p) line+=${f##*/} ;; esac; done
      echo "$line"
    done ;;
  deletefile) f=$(path "${args[1]}"); rm -- "${f:?}" ;;
  config) echo "type = sftp" ;;
  *) exit 2 ;;
esac
MOCK
chmod +x "$CLOUD_BIN"
printf '[sb]\ntype = sftp\n[zwei]\ntype = sftp\n' > "$CLOUD_RCLONE_CONF"; chmod 600 "$CLOUD_RCLONE_CONF"

ziel() {   # ziel NAME AN
    cloud_use "$1"; CLOUD_ENABLED=$2; CLOUD_REMOTE=$1; CLOUD_TYPE=sftp; CLOUD_DIR=gn; CLOUD_KEEP=14; CLOUD_BWLIMIT=; CLOUD_LOCK_DAYS=0; CLOUD_HOST=; CLOUD_USER=; CLOUD_PORT=; cloud_save
}
A1=ghostnode-2026-12-01_0317.tar.age; A2=ghostnode-2026-12-02_0317.tar.age; A3=ghostnode-2026-12-03_0317.tar.age
mk() { printf 'age-encryption.org/v1\n-> X25519 abc\n%s %s\n' "$1" "${3:-}" > "$CLOUD_BACKUP_DIR/$1"; touch -d "$2" "$CLOUD_BACKUP_DIR/$1"; }
cp_to() { local r=$1 n; shift; mkdir -p "$MOCK_ROOT/$r/gn"; for n in "$@"; do cp -p "$CLOUD_BACKUP_DIR/$n" "$MOCK_ROOT/$r/gn/$n"; done; }
neu() {   # frischer Stand: drei Archive, alle Kopien in „sb“, fremde Dateien + Link dabei
    rm -rf "${CLOUD_BACKUP_DIR:?}" "${MOCK_ROOT:?}" "${CLOUD_CONF_D:?}"; mkdir -p "$CLOUD_BACKUP_DIR" "$MOCK_ROOT/sb/gn" "$MOCK_ROOT/zwei/gn"; chmod 700 "$CLOUD_BACKUP_DIR"
    mk "$A1" '2026-12-01 03:17'; mk "$A2" '2026-12-02 03:17' zweite; mk "$A3" '2026-12-03 03:17' drittes-laengeres
    cp_to sb "$A1" "$A2" "$A3"; ziel sb 1
    : > "$OUT"; : > "$MOCK_LOG"
}
da() { local n out=; for n in "$A1" "$A2" "$A3"; do if [ -e "$CLOUD_BACKUP_DIR/$n" ]; then out+=1; else out+=0; fi; done; echo "$out"; }
auto() { cloud_local_auto "${1:-0}" > "$T/o" 2>&1; }
an() { printf "BACKUP_KEEP_DAYS='14'\nBACKUP_TIME='03:17'\nBACKUP_LOCAL_NEWEST='1'\n" > "$BACKUP_CONF"; chmod 640 "$BACKUP_CONF"; }
an

# ---- Grundfall: Kopien nachgewiesen → nur das neueste bleibt
neu; auto; is "$(da)" "001" "alle Kopien da → ältere gelöscht, neueste bleibt"
# ---- Einstellung aus / kaputt / unsicher → wie bisher, kein einziger rclone-Aufruf
neu; rm -f "$BACKUP_CONF"; auto; is "$(da)/$(wc -l < "$MOCK_LOG")/$(cat "$T/o")" "111/0/" "Einstellung fehlt → nichts, kein rclone-Aufruf, keine Ausgabe"
for v in 0 2 an ''; do neu; printf "BACKUP_LOCAL_NEWEST='%s'\n" "$v" > "$BACKUP_CONF"; auto; is "$(da)" "111" "BACKUP_LOCAL_NEWEST='$v' → aus"; done
neu; an; chmod 666 "$BACKUP_CONF"; auto; is "$(da)" "111" "backup.conf für andere beschreibbar → gilt nicht"; an
neu; mv "$BACKUP_CONF" "$T/real.conf"; ln -s "$T/real.conf" "$BACKUP_CONF"; auto; is "$(da)" "111" "backup.conf ist ein Link → gilt nicht"; rm -f "$BACKUP_CONF"; an
# ---- Kopie fehlt / falsche Größe
neu; rm "$MOCK_ROOT/sb/gn/$A1"; auto; is "$(da)" "101" "Kopie von A1 fehlt → A1 bleibt, A2 weg"
neu; printf x >> "$MOCK_ROOT/sb/gn/$A2"; auto; is "$(da)" "011" "falsche Größe in der Cloud → A2 bleibt"
neu; truncate -s -1 "$MOCK_ROOT/sb/gn/$A2"; auto; is "$(da)" "011" "ein Byte zu klein → A2 bleibt"
# ---- neueste Kopie fehlt oder ist falsch → gar nichts
neu; rm "$MOCK_ROOT/sb/gn/$A3"; auto; is "$(da)" "111" "neueste Kopie fehlt → nichts gelöscht"
grep -q 'neueste Archiv.*nicht.*nachgewiesen\|in keinem Ziel' "$T/o"; t $(( $? == 0 )) "… mit Warnung"
neu; printf x >> "$MOCK_ROOT/sb/gn/$A3"; auto; is "$(da)" "111" "neueste Kopie falsche Größe → nichts gelöscht"
# ---- neuestes unverschlüsselt (.tar) → nichts
neu; printf 'klartext' > "$CLOUD_BACKUP_DIR/ghostnode-2026-12-04_0317.tar"; cp -p "$CLOUD_BACKUP_DIR/ghostnode-2026-12-04_0317.tar" "$MOCK_ROOT/sb/gn/"; auto
is "$(da)" "111" "neuestes ist unverschlüsselt → nichts gelöscht"
neu; printf 'kein age-Kopf' > "$CLOUD_BACKUP_DIR/$A3"; cp -p "$CLOUD_BACKUP_DIR/$A3" "$MOCK_ROOT/sb/gn/"; auto; is "$(da)" "111" "neuestes ohne age-Kopf → nichts gelöscht"
# ---- Abfrage-Fehler und Zeitüberschreitung (auch wenn die Attrappe vorher eine volle Liste ausgibt)
neu; MOCK_FAIL_LSF=sb auto; is "$(da)" "111" "Abfrage-Fehler → nichts gelöscht"; grep -q 'WARNUNG.*nichts gelöscht' "$T/o"; t $(( $? == 0 )) "… klare Warnung"
neu; s=$SECONDS; CLOUD_LIST_TIMEOUT=1 MOCK_SLOW=sb auto; is "$(da)" "111" "Zeitüberschreitung → nichts gelöscht"; t $(( SECONDS - s < 15 )) "… bricht nach der Frist ab"
# ---- Backup-Code
for c in 4 1 2 ""; do neu; cloud_local_auto "$c" > "$T/o" 2>&1; is "$(da)" "111" "Backup-Code „$c“ → nichts gelöscht"; done
neu; auto 3; is "$(da)" "001" "Code 3 (nur SQLite-Kopie fehlt) → aufgeräumt"
# ---- Ziele: aus / zwei
neu; ziel sb 0; auto; is "$(da)/$(grep -c '^lsf' "$MOCK_LOG")" "111/0" "Ziel aus → nichts gelöscht, keine Abfrage"
neu; ziel zwei 1; auto; is "$(da)" "001" "zwei Ziele, nur eins hat die Dateien → aufgeräumt"
neu; ziel zwei 1; rm "$MOCK_ROOT/sb/gn/$A3"; cp_to zwei "$A3"; auto; is "$(da)" "111" "neueste nur in Ziel „zwei“, ältere nur in „sb“ → nichts (Nachweis muss aus demselben Ziel sein)"
neu; ziel zwei 1; MOCK_FAIL_LSF=zwei auto; is "$(da)" "111" "zwei Ziele, eine Abfrage scheitert → nichts gelöscht"
neu; ziel zwei 0; cp_to zwei "$A1"; rm "$MOCK_ROOT/sb/gn/$A1"; auto; is "$(da)" "101" "Kopie nur in einem ausgeschalteten Ziel zählt nicht"
# ---- fremde Dateien, Links, Ordner
neu
FREMD=(alte-mysql-20261127-164340.sql.gz pelican-code-alt-20261130-1137.tar.gz ghostnode-2026-11-01_0317.tar ghostnode-hand.tar.age ghostnode-2026-11-02_0317.tar.age.bak pixelfed-2026-11-01.tar.age matrix-2026-11-01.tar.age)
for n in "${FREMD[@]}"; do echo x > "$CLOUD_BACKUP_DIR/$n"; touch -d '2026-11-01' "$CLOUD_BACKUP_DIR/$n"; cp -p "$CLOUD_BACKUP_DIR/$n" "$MOCK_ROOT/sb/gn/"; done
mkdir "$CLOUD_BACKUP_DIR/vor-umzug-20261127-164340"; cp -p "$CLOUD_BACKUP_DIR/$A1" "$CLOUD_BACKUP_DIR/vor-umzug-20261127-164340/"
echo ziel > "$T/linkziel"; LNK=ghostnode-2026-11-30_0317.tar.age; ln -s "$T/linkziel" "$CLOUD_BACKUP_DIR/$LNK"; cp "$T/linkziel" "$MOCK_ROOT/sb/gn/$LNK"
auto; is "$(da)" "001" "mit fremden Dateien: eigene ältere gelöscht"
m=0; for n in "${FREMD[@]}"; do [ -e "$CLOUD_BACKUP_DIR/$n" ] || m=1; done
[ "$m" = 0 ] && [ -L "$CLOUD_BACKUP_DIR/$LNK" ] && [ -e "$T/linkziel" ] && [ -e "$CLOUD_BACKUP_DIR/vor-umzug-20261127-164340/$A1" ]; t $(( $? == 0 )) "fremde Dateien, Link, Link-Ziel und Unterordner bleiben"
# ---- neuestes nach Änderungszeit UND nach Datum im Namen bleiben
neu; touch -d '2026-12-09' "$CLOUD_BACKUP_DIR/$A1"; cp -p "$CLOUD_BACKUP_DIR/$A1" "$MOCK_ROOT/sb/gn/"; auto
is "$(da)" "101" "alte Datei mit neuer Änderungszeit: sie und das nach Namen neueste bleiben"
# ---- unsicherer Ordner
neu; chmod 777 "$CLOUD_BACKUP_DIR"; auto; is "$(da)" "111" "Ordner für andere beschreibbar → nichts"; chmod 700 "$CLOUD_BACKUP_DIR"
neu; mv "$CLOUD_BACKUP_DIR" "$T/echt"; ln -s "$T/echt" "$CLOUD_BACKUP_DIR"; auto; is "$(da)" "111" "Ordner ist ein Link → nichts"; rm "$CLOUD_BACKUP_DIR"; rm -rf "${T:?}/echt"
if [ "$(id -u)" = 0 ]; then neu; chown 65534 "$CLOUD_BACKUP_DIR"; auto; is "$(da)" "111" "Ordner gehört nicht root → nichts"; chown 0 "$CLOUD_BACKUP_DIR"; fi

# ---- von Hand: backup aufraeumen
man() { ( ARGS=(aufraeumen "$@"); cloud_local_manual ) > "$T/o" 2>&1 < /dev/null; }
neu; man; rc=$?; is "$rc/$(da)" "1/111" "ohne Terminal und ohne --ja → abgelehnt, nichts gelöscht"
grep -q 'Ohne Terminal nur mit --ja' "$T/o" && grep -q "löschbar.*$A1" "$T/o" && grep -q 'werden frei' "$T/o"; t $(( $? == 0 )) "… zeigt vorher Liste und Platz"
neu; man --yes; is "$(da)" "111" "--yes ersetzt --ja nicht"
neu; rm "$MOCK_ROOT/sb/gn/$A1"; man --ja; rc=$?; is "$rc/$(da)" "0/101" "--ja: nur Nachgewiesenes gelöscht"
grep -q "bleibt (keine Kopie.*$A1" "$T/o" && grep -q 'Tage-Grenze' "$T/o"; t $(( $? == 0 )) "… nie hochgeladenes Archiv wird einzeln genannt"
neu; MOCK_FAIL_LSF=sb man --ja; rc=$?; is "$rc/$(da)" "1/111" "von Hand bei Abfrage-Fehler → nichts"
neu; exec {sperre}>"$CLOUD_BACKUP_LOCK"; flock -n "$sperre"; man --ja; rc=$?; is "$rc/$(da)/$(wc -l < "$MOCK_LOG")" "1/111/0" "während eines Backups (Sperre) → nichts, keine Abfrage"; exec {sperre}>&-
neu; man --ja; man --ja; rc=$?; is "$rc/$(da)" "0/001" "zweiter Lauf: nichts mehr zu tun"
if command -v script >/dev/null 2>&1; then
    { declare -f; declare -p CLOUD_OLD_CONF CLOUD_OLD_STATUS CLOUD_CONF_D CLOUD_STATUS_D CLOUD_RCLONE_CONF CLOUD_BACKUP_DIR CLOUD_BIN CLOUD_RECIPIENTS CLOUD_BACKUP_LOCK CLOUD_LIST_TIMEOUT BACKUP_CONF CONF_DIR OUT CLOUD_CONF_VARS
      echo 'ARGS=(aufraeumen); cloud_local_manual'; } > "$T/tty.sh"
    for a in nein ja; do neu; ( sleep 2; printf '%s\n' "$a" ) | script -qec "bash $T/tty.sh" /dev/null > "$T/o" 2>&1; is "$(da)" "$([ $a = ja ] && echo 001 || echo 111)" "im Terminal Antwort „$a“"; done
fi

# ---- eigenständiges Upload-Script: hochladen, dann aufräumen (leere Umgebung, ohne Hauptscript)
up() { env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" MOCK_FAIL_COPY="${MOCK_FAIL_COPY:-0}" bash "$CLOUD_UPLOADER" --auto "$1" > "$T/o" 2>&1; }
neu; cloud_install_uploader; rm "$MOCK_ROOT/sb/gn/$A3"; up 0; rc=$?
is "$rc/$(da)" "0/001" "Upload-Script: erst hochgeladen, dann aufgeräumt $(head -c 300 "$T/o")"
neu; rm "$MOCK_ROOT/sb/gn/$A3"; MOCK_FAIL_COPY=1 up 0; rc=$?; is "$(da)" "111" "Upload scheitert → nichts gelöscht"; t $(( rc != 0 )) "… Code des Uploads bleibt"
neu; ziel sb 0; up 0; is "$?/$(da)" "0/111" "Upload-Script, alle Ziele aus → nichts"
neu; up 2; is "$(da)/$(wc -l < "$MOCK_LOG")" "111/0" "Upload-Script --auto 2 → nichts"

# ---- zweites Ziel hängt (Zeitgrenze) bzw. der ganze Lauf stirbt dabei
zwei() { neu; ziel zwei 1; rm "$MOCK_ROOT/sb/gn/$A3"; }
zwei; CLOUD_UPLOAD_TIMEOUT=2; cloud_install_uploader; CLOUD_UPLOAD_TIMEOUT=
s=$SECONDS; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" MOCK_HANG_COPY=zwei bash "$CLOUD_UPLOADER" --auto 0 > "$T/o" 2>&1; rc=$?
is "$rc/$(da)" "1/001" "hängendes zweites Ziel: erstes hochgeladen und aufgeräumt, Code 1"; t $(( SECONDS - s < 30 )) "… nach der Zeitgrenze beendet (Backup-Sperre wird frei)"
cloud_use zwei; cloud_last; [ "$CL_RC" = 1 ] && [[ "$CL_MSG" == *Zeitüberschreitung* ]]; t $(( $? == 0 )) "… Status des Ziels: Zeitüberschreitung"
cloud_use sb; cloud_last; is "$CL_RC" "0" "… erstes Ziel ok"
zwei; cloud_install_uploader
env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" MOCK_KILL_COPY=zwei bash -c 'export MOCK_LAUF=$$; exec bash "$0" --auto 0' "$CLOUD_UPLOADER" > "$T/o" 2>&1
is "$(da)" "001" "Lauf wird beim zweiten Ziel getötet: das Aufräumen nach dem ersten ist schon geschehen"
limit() { ( CLOUD_UPLOAD_TIMEOUT=; CLOUD_BWLIMIT=$2; cloud_upload_limit "$1" ); }
is "$(limit 16106127360 '')/$(limit 16106127360 10M)/$(limit 16106127360 512K)/$(limit 1048576 '')" "18960/18960/65040/3601" "Zeitgrenze: 1 h + 1 s je MiB, bei kleiner Bandbreite länger"

# ---- einstellen --nur-cloud
set_() { ( ARGS=(einstellen "$@"); bk_settings ) > "$T/o" 2>&1; }
neu; rm -f "$BACKUP_CONF" "$CLOUD_RECIPIENTS"; printf 'age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq\n' > "$CLOUD_RECIPIENTS"
set_ --nur-cloud=an; rc=$?; bk_conf_load; is "$rc/$BACKUP_LOCAL_NEWEST" "0/1" "an: mit Ziel + age-Schlüssel"
grep -q 'Ziel „sb“: die neuesten 14' "$T/o"; t $(( $? == 0 )) "… nennt die Aufbewahrung im Ziel"
set_ --tage=30; bk_conf_load; is "$BACKUP_LOCAL_NEWEST/$BACKUP_KEEP_DAYS" "1/30" "--tage verliert nur-cloud nicht"
set_ --zeit=02:05; bk_conf_load; is "$BACKUP_LOCAL_NEWEST/$BACKUP_KEEP_DAYS/$BACKUP_TIME" "1/30/02:05" "--zeit verliert nichts"
set_; grep -q 'lokal nur das neueste, 2 Archive warten noch auf ihre Kopie' "$T/o"; t $(( $? == 0 )) "Status-Ausgabe: wartende Archive $(head -c 300 "$T/o")"
set_ --nur-cloud=aus; bk_conf_load; is "$BACKUP_LOCAL_NEWEST/$BACKUP_KEEP_DAYS/$BACKUP_TIME" "0/30/02:05" "aus behält Tage + Zeit"
set_; grep -q 'aufbewahrt 30 Tage' "$T/o"; t $(( $? == 0 )) "Status bei aus wie bisher"
vorher=$(cat "$BACKUP_CONF")
ziel sb 0; set_ --nur-cloud=an --tage=5; rc=$?; t $(( rc != 0 )) "an ohne eingeschaltetes Ziel → Abbruch"; is "$(cat "$BACKUP_CONF")" "$vorher" "… nichts geändert"
ziel sb 1; rm "$CLOUD_RECIPIENTS"; set_ --nur-cloud=an; rc=$?; t $(( rc != 0 )) "an ohne age-Schlüssel → Abbruch"; is "$(cat "$BACKUP_CONF")" "$vorher" "… nichts geändert"
set_ --nur-cloud=ja; t $(( $? != 0 )) "ungültiger Wert abgelehnt"

# ---- „ghostnode check“
an; neu; : > "$OUT"; cloud_check; grep -q 'OK Archive: lokal nur das neueste, 2 ältere warten' "$OUT"; t $(( $? == 0 )) "check nennt wartende Archive"
ziel sb 0; : > "$OUT"; cloud_check; grep -q 'WARN .*alle Cloud-Ziele sind aus' "$OUT"; t $(( $? == 0 )) "check warnt: an, aber kein Ziel"

# ---- Einbau
root_grep -qF 'aufraeumen|aufräumen) [ -f "$CONF" ]'; t $(( $? == 0 )) "Befehl „backup aufraeumen“ eingebaut"
root_grep -qF -- '--nur-cloud=an --nur-cloud=aus'; t $(( $? == 0 )) "Tab-Vervollständigung"

echo "backupnurbox_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
