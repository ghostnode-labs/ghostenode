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
BACKUP_CONF=$CONF_DIR/backup.conf; BACKUP_ARCH_DIR=$CLOUD_BACKUP_DIR; BACKUP_CRON_FILE=$T/cron; BACKUP_SCRIPT=$T/sbin/ghostnode-backup; BACKUP_SIZE_STATE=$T/var/backup-groesse.status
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
    if [ "${LEER:-0}" != 1 ]; then
        mk "$A1" '2026-12-01 03:17'; mk "$A2" '2026-12-02 03:17' zweite; mk "$A3" '2026-12-03 03:17' drittes-laengeres
        cp_to sb "$A1" "$A2" "$A3"
    fi
    ziel sb 1
    : > "$OUT"; : > "$MOCK_LOG"; :
    if [ -f "$BACKUP_SIZE_STATE" ]; then unlink "$BACKUP_SIZE_STATE"; fi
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
neu; ziel zwei 1; MOCK_FAIL_LSF=zwei auto; is "$(da)" "001" "zwei Ziele, „zwei“ gestört → Nachweis aus „sb“ gilt"; grep -q 'WARNUNG: Abfrage von Ziel „zwei“' "$T/o"; t $(( $? == 0 )) "… mit Warnung"
neu; ziel zwei 1; MOCK_FAIL_LSF=sb auto; is "$(da)" "111" "das Ziel mit den Kopien gestört, das andere leer → nichts gelöscht"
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
    { declare -f; declare -p CLOUD_OLD_CONF CLOUD_OLD_STATUS CLOUD_CONF_D CLOUD_STATUS_D CLOUD_RCLONE_CONF CLOUD_BACKUP_DIR CLOUD_BIN CLOUD_RECIPIENTS CLOUD_BACKUP_LOCK CLOUD_LIST_TIMEOUT CLOUD_PROMPT_TIMEOUT BACKUP_CONF BACKUP_SIZE_STATE CONF_DIR OUT CLOUD_CONF_VARS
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
zwei() { neu; ziel zwei 1; rm "$MOCK_ROOT/sb/gn/$A3"; mkdir -p "$CLOUD_STATUS_D"; echo ok_time=1 > "$CLOUD_STATUS_D/sb.status"; echo ok_time=2 > "$CLOUD_STATUS_D/zwei.status"; }   # „sb“ kommt zuerst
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
grep -q 'Ziel „sb“: 14 Tage' "$T/o"; t $(( $? == 0 )) "… nennt die Aufbewahrung im Ziel"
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

# ---- unvollständige Archive, plötzlich viel kleiner, Zukunfts-Zeit
U=ghostnode-2026-12-04_0317-unvollstaendig.tar.age
neu; an; mk "$U" '2026-12-04 03:17' und-etwas-laenger-als-vorher; cp_to sb "$U"; auto; is "$(da)/$([ -e "$CLOUD_BACKUP_DIR/$U" ] && echo u)" "001/u" "neuestes unvollständig: das letzte vollständige bleibt"
ref() { mkdir -p "$T/var"; printf 'size=%s\nfile=x\n' "$1" > "$BACKUP_SIZE_STATE"; chmod 640 "$BACKUP_SIZE_STATE"; }
neu; an; ref 100000; auto; is "$(da)" "111" "neuestes weniger als halb so groß → nichts gelöscht"; grep -q 'halb so groß' "$T/o"; t $(( $? == 0 )) "… Warnung"
neu; ref 100000; man; is "$(da)" "111" "… von Hand ohne „ja“ → nichts"
neu; ref 100000; man --ja; is "$(da)/$(sed -n 's/^size=//p' "$BACKUP_SIZE_STATE")" "001/$(stat -c %s "$CLOUD_BACKUP_DIR/$A3")" "… von Hand mit ja → gelöscht, neue Größe gilt"
neu; ref 100000; unlink "$CLOUD_BACKUP_DIR/$A1"; unlink "$CLOUD_BACKUP_DIR/$A2"; man --ja; is "$(sed -n 's/^size=//p' "$BACKUP_SIZE_STATE")" "$(stat -c %s "$CLOUD_BACKUP_DIR/$A3")" "… auch ohne Löschbares lässt sich die neue Größe bestätigen"
neu; ref 100000; chmod 666 "$BACKUP_SIZE_STATE"; auto; is "$(da)" "001" "fremd beschreibbare Statusdatei wird nicht gelesen (Vergleich mit dem vorigen)"
neu; printf '%0300d' 1 >> "$CLOUD_BACKUP_DIR/$A2"; touch -d '2026-12-02 03:17' "$CLOUD_BACKUP_DIR/$A2"; cp -p "$CLOUD_BACKUP_DIR/$A2" "$MOCK_ROOT/sb/gn/"; auto; is "$(da)" "111" "ohne Statusdatei: Vergleich mit dem vorigen Archiv"
Z=ghostnode-2027-06-01_0317.tar.age
neu; an; mk "$Z" "$(date -d '+40 days' '+%F %T')" zukunft-zukunft-zukunft; auto
is "$([ "$(cloud_newest)" = "$CLOUD_BACKUP_DIR/$A3" ] && echo ja)/$(da)/$([ -e "$CLOUD_BACKUP_DIR/$Z" ] && echo z)" "ja/001/z" "Zukunfts-Zeit gilt nicht als neuestes"; grep -q 'Zukunft' "$T/o"; t $(( $? == 0 )) "… mit Warnung"
# ---- unmittelbar vor rm noch einmal prüfen
neu; an; cloud_local_plan; printf x >> "$CLOUD_BACKUP_DIR/$A1"; mv "$CLOUD_BACKUP_DIR/$A2" "$T/a2"; ln -s "$T/a2" "$CLOUD_BACKUP_DIR/$A2"; cloud_local_delete > "$T/o" 2>&1
is "$(da)/$([ -L "$CLOUD_BACKUP_DIR/$A2" ] && [ -f "$T/a2" ] && echo ok)" "111/ok" "zwischen Nachweis und Löschen verändert (Größe, Link) → bleibt"

# ---- Aufbewahrung im Ziel: CLOUD_KEEP Tage
prune() { ( cloud_use sb; cloud_load; CLOUD_KEEP=$1; cloud_prune >/dev/null 2>&1 ); }
remote() { LEER=1 neu; local n; for n in "$@"; do echo x > "$MOCK_ROOT/sb/gn/ghostnode-2026-12-$n.tar.age"; done; echo y > "$MOCK_ROOT/sb/gn/ghostnode-hand.tar.age"; }
rest() { ls "$MOCK_ROOT/sb/gn" | grep -v hand | sed 's/ghostnode-2026-12-//;s/.tar.age//' | tr '\n' ' '; }
remote 01_0317 02_0317 03_0317 04_0100 04_0200 04_0300 04_0400 04_0500; prune 3
is "$(rest)" "02_0317 03_0317 04_0300 04_0400 04_0500 " "3 Tage: je Tag das letzte, dazu die 3 neuesten – viele an einem Tag verdrängen nichts"
[ -e "$MOCK_ROOT/sb/gn/ghostnode-hand.tar.age" ]; t $(( $? == 0 )) "Name ohne Datum wird nie gelöscht"
remote 01_0317 02_0317-unvollstaendig 03_0317-unvollstaendig 04_0317-unvollstaendig 05_0317-unvollstaendig 06_0317-unvollstaendig 07_0317-unvollstaendig; prune 3
is "$(rest)" "01_0317 05_0317-unvollstaendig 06_0317-unvollstaendig 07_0317-unvollstaendig " "dauerhaft unvollständig: das letzte vollständige bleibt"
remote 01_0317 02_0100 02_0200-unvollstaendig 03_0317 04_0317 05_0317; prune 5
is "$(rest)" "01_0317 02_0100 03_0317 04_0317 05_0317 " "am Tag zählt das letzte vollständige, nicht ein späteres unvollständiges"

# ---- ganzes ghostnode-backup: Kennzeichen im Namen, Tage-Grenze, wenig Platz; Sperrpfad
grep -qF 'exec 9>/run/ghostnode-backup.lock' "$HERE/../../server/libexec/ghostnode-backup.sh" && grep -q '^CLOUD_BACKUP_LOCK=/run/ghostnode-backup.lock ' "$HERE/../../server/module/39-cloud.sh"; t $(( $? == 0 )) "gleicher Sperrpfad in ghostnode-backup und „backup aufraeumen“"
root_grep -qF 'read -r -t "$CLOUD_PROMPT_TIMEOUT"'; t $(( $? == 0 )) "Rückfrage hat eine Zeitgrenze"
mkdir -p "$T/stub" "$CONF_DIR/backup.d" "$T/tmp"; chmod 750 "$CONF_DIR/backup.d"
printf '#!/bin/sh\n[ "$1" = +%%Y-%%m-%%d_%%H%%M ] && [ -n "$FAKE_T" ] && { echo "$FAKE_T"; exit 0; }\nexec /usr/bin/date "$@"\n' > "$T/stub/date"
printf '#!/bin/sh\n[ -n "$MOCK_DF_KB" ] && { echo "F 1 2 3 4 M"; echo "/d 99999999 1 $MOCK_DF_KB 1%% /"; exit 0; }\nexec /usr/bin/df "$@"\n' > "$T/stub/df"
printf '#!/bin/sh\no=; while [ $# -gt 0 ]; do case $1 in -o) o=$2; shift 2 ;; *) shift ;; esac; done\n{ echo age-encryption.org/v1; cat; } > "$o"\n' > "$T/stub/age"
chmod +x "$T/stub"/*
printf 'age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq\n' > "$CLOUD_RECIPIENTS"
tpl=$(cat "$HERE/../../server/libexec/ghostnode-backup.sh"; printf x); tpl=${tpl%x}
for p in "CONF_DIR=$CONF_DIR" "WEB_DIR=$T/web" DB_ENGINE=sqlite DB_NAME=gn APP_USER=gnweb "BACKUP_RECIPIENTS=$CLOUD_RECIPIENTS" "BACKUP_CONF=$BACKUP_CONF" WANT_WEB= "CLOUD_BACKUP_HOOK=$(cloud_backup_hook)"; do tpl=${tpl//"@${p%%=*}@"/"${p#*=}"}; done
tpl=${tpl//"D=/var/backups/ghostnode"/"D=$CLOUD_BACKUP_DIR"}; tpl=${tpl//"/run/ghostnode-backup.lock"/"$CLOUD_BACKUP_LOCK"}
tpl=${tpl//"-C / etc/ghostnode"/"-C $T etc"}; tpl=${tpl//"/var/lib/mumble-server"/"$T/x1"}; tpl=${tpl//"/opt/ghostnode/discord-bot/data"/"$T/x2"}; tpl=${tpl//"/usr/local/bin/ghostnode"/"$T/x3"}
tpl=${tpl//"/var/lib/ghostnode/backup-groesse.status"/"$BACKUP_SIZE_STATE"}; tpl=${tpl//"/var/lib/ghostnode/backup-lauf.status"/"$T/var/backup-lauf.status"}; tpl=${tpl//"/usr/local/sbin/ghostnode-cloud-upload"/"$CLOUD_UPLOADER"}
printf '%s' "$tpl" > "$T/backup.sh"; chmod 700 "$T/backup.sh"
lauf() { env -i TMPDIR="$T/tmp" FAKE_T="$1" PATH="$T/stub:/usr/bin:/bin" MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" MOCK_DF_KB="${MOCK_DF_KB:-}" bash "$T/backup.sh" > "$T/o" 2>&1; }
leer() { LEER=1 neu; if [ -f "$CONF_DIR/backup.d/x.sh" ]; then unlink "$CONF_DIR/backup.d/x.sh"; fi; cloud_install_uploader; }
alt() { local f; for f in "$CLOUD_BACKUP_DIR"/ghostnode-*; do touch -d '40 days ago' "$f"; done; }
kaputt() { echo 'X_BACKUP_FEHLER=1' > "$CONF_DIR/backup.d/x.sh"; chmod 640 "$CONF_DIR/backup.d/x.sh"; }
for ein in 0 1; do
    printf "BACKUP_KEEP_DAYS='3'\nBACKUP_LOCAL_NEWEST='%s'\n" "$ein" > "$BACKUP_CONF"
    leer; lauf 2026-12-01_0317; alt; kaputt; lauf 2026-12-02_0317; rc=$?; alt; lauf 2026-12-03_0317
    is "$rc/$([ -e "$CLOUD_BACKUP_DIR/ghostnode-2026-12-01_0317.tar.age" ] && echo da)/$([ -e "$CLOUD_BACKUP_DIR/ghostnode-2026-12-03_0317-unvollstaendig.tar.age" ] && echo u)/$([ -e "$CLOUD_BACKUP_DIR/ghostnode-2026-12-02_0317-unvollstaendig.tar.age" ] && echo u2)" "4/da/u/" "Code 4, nur-cloud=$ein: Name -unvollstaendig, Tage-Grenze lässt das letzte vollständige"
done
printf "BACKUP_KEEP_DAYS='3'\nBACKUP_LOCAL_NEWEST='0'\n" > "$BACKUP_CONF"
leer; head -c 300000 /dev/urandom > "$CONF_DIR/gross"; lauf 2026-12-01_0317; alt; unlink "$CONF_DIR/gross"; lauf 2026-12-02_0317
[ -e "$CLOUD_BACKUP_DIR/ghostnode-2026-12-01_0317.tar.age" ]; t $(( $? == 0 )) "plötzlich viel kleiner: Tage-Grenze löscht nichts"
alt; lauf 2026-12-03_0317; [ -e "$CLOUD_BACKUP_DIR/ghostnode-2026-12-01_0317.tar.age" ] && grep -q 'halb so groß' "$T/o"; t $(( $? == 0 )) "… auch in der nächsten Nacht noch nicht (Vergleichsgröße bleibt)"
an; leer; lauf 2026-12-01_0317; head -n 5 "$CLOUD_BACKUP_DIR/ghostnode-2026-12-01_0317.tar.age" > "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age"; touch -d '2 days ago' "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age"; cp "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age" "$MOCK_ROOT/sb/gn/"; unlink "$MOCK_ROOT/sb/gn/ghostnode-2026-12-01_0317.tar.age"
MOCK_DF_KB=1000 lauf 2026-12-02_0317; rc=$?
is "$rc/$([ -e "$MOCK_ROOT/sb/gn/ghostnode-2026-12-01_0317.tar.age" ] && echo hoch)/$([ -e "$CLOUD_BACKUP_DIR/ghostnode-2026-11-30_0317.tar.age" ] || echo weg)" "5/hoch/weg" "wenig Platz: erst hochladen und aufräumen, dann erst Code 5"
grep -q 'ghostnode cloud jetzt' "$T/o" && grep -q 'ghostnode backup aufraeumen' "$T/o"; t $(( $? == 0 )) "… Meldung nennt beide Befehle"

# ---- Gesamtgrenze für alle Ziele
zwei; CLOUD_UPLOAD_TIMEOUT=; CLOUD_TOTAL_TIMEOUT=3; cloud_install_uploader; CLOUD_TOTAL_TIMEOUT=12600
s=$SECONDS; env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" MOCK_HANG_COPY=sb bash "$CLOUD_UPLOADER" --auto 0 > "$T/o" 2>&1
t $(( SECONDS - s < 30 )) "Gesamtgrenze: nach der Zeit ist Schluss"; cloud_use zwei; cloud_last; is "$CL_RC" "0" "… die Zeit wird geteilt: das zweite Ziel bekommt trotzdem sein Archiv ($CL_MSG)"
zwei; CLOUD_TOTAL_TIMEOUT=0; cloud_install_uploader; CLOUD_TOTAL_TIMEOUT=12600
env -i PATH=/usr/bin:/bin MOCK_ROOT="$MOCK_ROOT" MOCK_LOG="$MOCK_LOG" bash "$CLOUD_UPLOADER" --auto 0 > "$T/o" 2>&1; cloud_use zwei; cloud_last
[[ "$CL_MSG" == *Gesamtgrenze* ]]; t $(( $? == 0 )) "Gesamtgrenze erschöpft: Ziel meldet sie (bekommen: $CL_MSG)"
cloud_install_uploader

# ---- A1: auffällig kleines neuestes Archiv bleibt nicht unbemerkt, auch im Ziel wird nichts gelöscht
klein() { LEER=1 neu; an; mk ghostnode-2026-12-09_0317.tar.age '2026-12-09 03:17'; ref 100000; local n; for n in 01 02 03 04 05 06; do echo x > "$MOCK_ROOT/sb/gn/ghostnode-2026-12-${n}_0317.tar.age"; done; }
klein; cp_to sb ghostnode-2026-12-09_0317.tar.age; ( cloud_use sb; cloud_load; CLOUD_KEEP=1; cloud_save; cloud_upload ) > "$T/o" 2>&1
is "$(ls "$MOCK_ROOT/sb/gn" | wc -l)" "7" "Ziel: solange auffällig klein, wird nichts gelöscht"; grep -q 'nichts gelöscht' "$T/o"; t $(( $? == 0 )) "… mit Meldung"
cloud_use sb; cloud_last; [[ "$CL_RC/$CL_MSG" == 0/*"auffällig klein"* ]]; t $(( $? == 0 )) "… steht im Status des Ziels"
: > "$OUT"; cloud_check; grep -q 'WARN .*halb so groß' "$OUT" && ! grep -q 'OK Archive: lokal' "$OUT"; t $(( $? == 0 )) "check warnt statt „ok“"
man --ja; ( cloud_use sb; cloud_upload ) > "$T/o" 2>&1; is "$(ls "$MOCK_ROOT/sb/gn" | wc -l)" "3" "nach Bestätigung mit „aufraeumen“ räumt das Ziel wieder auf"

# ---- A2: gerade Hochgeladenes nie; Zukunfts-Datum zählt nicht und bleibt
remote 01_0317 02_0317 03_0317 04_0317 05_0317
( cloud_use sb; cloud_load; CLOUD_KEEP=1; CLOUD_JUST=ghostnode-2026-12-01_0317.tar.age; cloud_prune ) >/dev/null 2>&1
is "$(rest)" "01_0317 03_0317 04_0317 05_0317 " "das gerade hochgeladene Archiv wird nie gelöscht"
remote 01_0317 02_0317 03_0317 04_0317
for n in 2099-01-01 2099-01-02 2099-01-03; do echo x > "$MOCK_ROOT/sb/gn/ghostnode-${n}_0317.tar.age"; done
( cloud_use sb; cloud_load; CLOUD_KEEP=2; cloud_prune ) > "$T/o" 2>&1
is "$(ls "$MOCK_ROOT/sb/gn" | grep -c '^ghostnode-2099')/$(ls "$MOCK_ROOT/sb/gn" | grep -c '^ghostnode-2026')" "3/3" "Zukunft: bleibt, belegt weder Tag noch geschützten Platz (3 neueste echte bleiben)"
grep -q 'Datum in der Zukunft' "$T/o"; t $(( $? == 0 )) "… wird gemeldet"
# stark nachgehende Uhr: alle vorhandenen liegen „in der Zukunft“, das neue trägt das falsche alte Datum
remote 01_0317 02_0317 03_0317 04_0317; echo neu > "$MOCK_ROOT/sb/gn/ghostnode-2001-01-01_0317.tar.age"
( date() { if [ "${1:-}" = +%Y-%m-%d ]; then echo 2001-01-01; else command date "$@"; fi; }; cloud_use sb; cloud_load; CLOUD_KEEP=1; CLOUD_JUST=ghostnode-2001-01-01_0317.tar.age; cloud_prune ) >/dev/null 2>&1
is "$(ls "$MOCK_ROOT/sb/gn" | grep -c '\.tar\.age$')" "6" "nachgehende Uhr: nichts gelöscht, auch das neue bleibt"

# ---- B1: eigene .partial-Reste
remote 01_0317
P1=ghostnode-2026-12-02_0317.tar.age.a1b2c3d4.partial; P2=ghostnode-2026-12-03_0317.tar.age.partial; P3=ghostnode-2026-12-04_0317.tar.age.ffff0000.partial
F1=fremd.tar.age.partial; F2=ghostnode-hand.tar.age.partial; F3=ghostnode-2026-12-02_0317.tar.age.a1b2c3d4.partial.txt
for n in "$P1" "$P2" "$P3" "$F1" "$F2" "$F3"; do echo x > "$MOCK_ROOT/sb/gn/$n"; done
for n in "$P1" "$P2" "$F1" "$F2" "$F3"; do touch -d '3 days ago' "$MOCK_ROOT/sb/gn/$n"; done
prune 14; m=; for n in "$P1" "$P2" "$P3" "$F1" "$F2" "$F3"; do if [ -e "$MOCK_ROOT/sb/gn/$n" ]; then m+=1; else m+=0; fi; done
is "$m" "001111" "nur eigene .partial-Reste älter als 1 Tag gehen"

# ---- B2: wer am längsten leer ausging, zuerst
zwei; st() { cloud_use "$1"; mkdir -p "$CLOUD_STATUS_D"; printf 'ok_time=%s\n' "$2" > "$CLOUD_STATUS"; }
st sb 2000; st zwei 1000; is "$(cloud_fair_order sb zwei | tr '\n' ' ')" "zwei sb " "Reihenfolge nach letztem Erfolg"
: > "$MOCK_LOG"; cloud_each cloud_upload > "$T/o" 2>&1; is "$(grep '^copyto' "$MOCK_LOG" | head -n 1 | grep -c ' zwei:')" "1" "… so wird hochgeladen"

# ---- B3: TERM an das Backup beendet auch rclone und gibt die Sperre frei; A1: danach „backup pruefen“
printf '#!/bin/sh\necho "$@" >> "%s/gn.args"\nexit 2\n' "$T" > "$T/x3"; chmod 700 "$T/x3"
cat > "$T/sbin/haengt" <<HAENGT
#!/bin/bash
timeout -k 5 60 bash -c 'echo \$\$ > "$T/kind.pid"; exec sleep 60'
HAENGT
chmod 700 "$T/sbin/haengt"
leer; : > "$T/gn.args"; lauf 2026-12-01_0317; rc=$?
is "$rc/$(grep -c '^backup pruefen$' "$T/gn.args")" "0/1" "nach dem Backup läuft „backup pruefen“; seine Warnung ändert den Code nicht"
leer; cp "$CLOUD_UPLOADER" "$T/uploader.echt"; cp "$T/sbin/haengt" "$CLOUD_UPLOADER"; if [ -f "$T/kind.pid" ]; then unlink "$T/kind.pid"; fi
env -i TMPDIR="$T/tmp" FAKE_T=2026-12-02_0317 PATH="$T/stub:/usr/bin:/bin" bash "$T/backup.sh" > "$T/o" 2>&1 & BK=$!
for i in $(seq 1 100); do [ -s "$T/kind.pid" ] && break; sleep 0.2; done
KIND=$(cat "$T/kind.pid" 2>/dev/null); s=$SECONDS; kill -TERM "$BK"; wait "$BK"; rc=$?
is "$rc" "143" "TERM: Backup endet mit 143"
is "$(sed -n 's/^state=//p' "$T/var/backup-lauf.status")/$(sed -n 's/^rc=//p' "$T/var/backup-lauf.status")" "abgebrochen/143" "… Laufstand „abgebrochen“"; t $(( SECONDS - s < 15 )) "… sofort"
sleep 1; [ -n "$KIND" ] && ! kill -0 "$KIND" 2>/dev/null; t $(( $? == 0 )) "… das Programm in der eigenen Prozessgruppe ist beendet"
flock -n "$CLOUD_BACKUP_LOCK" true; t $(( $? == 0 )) "… die Sperre ist frei"
cp "$T/uploader.echt" "$CLOUD_UPLOADER"
# HUP (Verbindung weg) vor dem fertigen Archiv: nie „fertig“
printf '#!/bin/bash\necho x > "%s/tar.da"\nsleep 2\nexec /usr/bin/tar "$@"\n' "$T" > "$T/stub/tar"; chmod 700 "$T/stub/tar"
leer; env -i TMPDIR="$T/tmp" FAKE_T=2026-12-02_0317 PATH="$T/stub:/usr/bin:/bin" bash "$T/backup.sh" > "$T/o" 2>&1 & BK=$!
for i in $(seq 1 100); do [ -s "$T/tar.da" ] && break; sleep 0.1; done
kill -HUP "$BK"; wait "$BK"; rc=$?
is "$rc/$(sed -n 's/^state=//p' "$T/var/backup-lauf.status")" "129/abgebrochen" "HUP vor dem fertigen Archiv: Laufstand „abgebrochen“"
unlink "$T/stub/tar"

# ---- „einstellen --groesse=ok“: nur die Vergleichsgröße neu, nichts löschen, ohne Ziel, danach „pruefen“
BACKUP_VERIFY_STATUS=$T/var/backup-verify.status
vfeld() { sed -n "s/^$1=//p" "$BACKUP_VERIFY_STATUS"; }
mac() { local t; t=$(date -r "$CLOUD_BACKUP_DIR/$A3" +%s); printf -- '--- %043d\n' 0 >> "$CLOUD_BACKUP_DIR/$A3"; touch -d "@$t" "$CLOUD_BACKUP_DIR/$A3"; }   # vollständiger age-Kopf
neu; mac; an; rm -rf "${CLOUD_CONF_D:?}"; ref 100000; unset MOCK_FAIL_COPY
bk_verify > "$T/o" 2>&1; is "$?/$(vfeld rc)" "2/2" "auffällig klein → pruefen warnt"
vfeld msg | grep -qF 'ghostnode backup einstellen --groesse=ok'; t $(( $? == 0 )) "… und nennt den Befehl"
: > "$MOCK_LOG"; ( ARGS=(einstellen --groesse=ok); bk_settings ) > "$T/o" 2>&1 < /dev/null; rc=$?
is "$rc/$(da)/$(wc -l < "$MOCK_LOG")" "0/111/0" "--groesse=ok ohne Ziel: ok, nichts gelöscht, kein rclone"
is "$(sed -n 's/^size=//p' "$BACKUP_SIZE_STATE")/$(sed -n 's/^file=//p' "$BACKUP_SIZE_STATE")" "$(stat -c %s "$CLOUD_BACKUP_DIR/$A3")/$A3" "… Vergleichsgröße = neuestes vollständiges Archiv"
is "$(vfeld rc)/$(vfeld file)" "0/$A3" "… „pruefen“ lief danach, Warnung ist weg"
P=ghostnode-2026-12-04_0317-unvollstaendig.tar.age; neu; mac; mk "$P" '2026-12-04 03:17'; ref 100000
( ARGS=(einstellen --groesse=ok); bk_settings ) > "$T/o" 2>&1 < /dev/null
is "$(sed -n 's/^file=//p' "$BACKUP_SIZE_STATE")" "$A3" "… ein unvollständiges Archiv ist nie die Vergleichsgröße"
for bad in "--groesse=ja" "--groesse=ok --tage=5" "--groesse="; do
    neu; ref 100000; ( ARGS=(einstellen $bad); bk_settings ) > "$T/o" 2>&1 < /dev/null
    if [ "$bad" != "--groesse=" ]; then is "$(sed -n 's/^size=//p' "$BACKUP_SIZE_STATE")" "100000" "„$bad“ → nichts verändert"; fi
done
neu; printf 'kaputt' > "$CLOUD_BACKUP_DIR/$A3"; touch -d '2026-12-03 03:17' "$CLOUD_BACKUP_DIR/$A3"; ref 100000; ( ARGS=(einstellen --groesse=ok); bk_settings ) > "$T/o" 2>&1 < /dev/null; is "$?/$(sed -n 's/^size=//p' "$BACKUP_SIZE_STATE")" "1/100000" "--groesse=ok bei beschädigtem Archiv: abgelehnt, Vergleichsgröße bleibt"
LEER=1 neu; ref 100000; ( ARGS=(einstellen --groesse=ok); bk_settings ) > "$T/o" 2>&1 < /dev/null; is "$?/$(sed -n 's/^size=//p' "$BACKUP_SIZE_STATE")" "1/100000" "ohne Archiv → Abbruch, nichts verändert"

# ---- nach 3 Fehlschlägen in Folge kommt ein Ziel zuletzt dran (weiter versucht), nach Erfolg wieder normal
feld() { sed -n "s/^$2=//p" "$CLOUD_STATUS_D/$1.status"; }
zwei; CLOUD_UPLOAD_TIMEOUT=1
for i in 1 2 3; do MOCK_HANG_COPY=sb cloud_each cloud_upload > "$T/o" 2>&1; is "$(feld sb fails)/$(feld zwei fails)" "$i/0" "Lauf $i: Fehlschläge in Folge gezählt"; done
grep -q 'Ziel „sb“ ist 3-mal in Folge fehlgeschlagen' "$T/o"; t $(( $? == 0 )) "… klar gemeldet"
feld sb msg | grep -q '^3-mal in Folge fehlgeschlagen'; t $(( $? == 0 )) "… auch im Zielstatus"
st() { cloud_use "$1"; printf 'ok_time=%s\nfails=%s\n' "$2" "$3" > "$CLOUD_STATUS"; }
: > "$OUT"; cloud_check > /dev/null 2>&1; grep -q 'WARN Cloud-Kopie „sb“: 3-mal in Folge' "$OUT"; t $(( $? == 0 )) "… und in check"
is "$(cloud_fair_order sb zwei | tr '\n' ' ')" "zwei sb " "… kommt zuletzt, obwohl es nie Erfolg hatte"
: > "$MOCK_LOG"; MOCK_HANG_COPY=sb cloud_each cloud_upload > "$T/o" 2>&1
is "$(grep '^copyto' "$MOCK_LOG" | sed 's/.* \([a-z]*\):gn.*/\1/' | tr '\n' ' ')/$(feld sb fails)" "zwei sb /4" "… und wird weiter versucht"
st sb 0 2; st zwei 2000 0; is "$(cloud_fair_order sb zwei | tr '\n' ' ')" "sb zwei " "bei zwei Fehlschlägen noch nach letztem Erfolg"
st sb 0 4; CLOUD_UPLOAD_TIMEOUT=; cloud_each cloud_upload > "$T/o" 2>&1; is "$(feld sb fails)" "0" "Erfolg → Zähler wieder 0"
is "$(cloud_fair_order sb zwei | wc -l)" "2" "… beide wieder normal"
CLOUD_DEADLINE=1; st sb 0 2; ( cloud_use sb; cloud_upload ) > "$T/o" 2>&1; unset CLOUD_DEADLINE; is "$(feld sb fails)" "2" "nicht versucht (Gesamtgrenze) zählt nicht"

# ---- Laufstand für die Zentrale: fertig / Archiv fertig, aber Lauf nicht zu Ende
LS=$T/var/backup-lauf.status; lf() { sed -n "s/^$1=//p" "$LS"; }
leer; lauf 2026-12-01_0317; is "$(lf state)/$(lf rc)/$(lf file)" "fertig/0/ghostnode-2026-12-01_0317.tar.age" "Laufstand: fertig mit Code und Archiv"
leer; cp "$CLOUD_UPLOADER" "$T/uploader.echt"; printf '#!/bin/bash\ncp "%s" "%s"\nkill -9 $PPID\n' "$LS" "$T/lauf.mitte" > "$CLOUD_UPLOADER"
lauf 2026-12-02_0317
is "$(sed -n 's/^state=//p' "$T/lauf.mitte")/$(sed -n 's/^file=//p' "$T/lauf.mitte")" "archiv/ghostnode-2026-12-02_0317.tar.age" "Laufstand beim Hochladen: Archiv fertig"
is "$(lf state)" "archiv" "hart beendet beim Hochladen → bleibt „archiv“ (nicht „fertig“)"
cp "$T/uploader.echt" "$CLOUD_UPLOADER"
python3 -I - "$HERE/../../server/libexec/ghostnode-agent.py" "$LS" <<'PY'; t $(( $? == 0 )) "Agent: toter Prozess → nicht mehr „am Laufen“"
import ast, re, sys
src = open(sys.argv[1], encoding='utf-8').read()
fn = next(n for n in ast.parse(src).body if isinstance(n, ast.FunctionDef) and n.name == 'backup_run_info')
g = {'re': re, 'BACKUP_RUN': sys.argv[2], 'BACKUP_NAME_RE': re.compile(r'ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?')}
exec(compile(ast.Module([fn], []), 'agent', 'exec'), g)
r = g['backup_run_info']()
assert r['state'] == 'archiv' and r['alive'] is False and r['file'].endswith('.tar.age') and 'pid' not in r, r
PY

# ---- B4: Root-Tests, die ghostnode-backup ausführen, schreiben nie an die echten Orte
for f in libexec_trust backupsqlite; do
    grep -qF 'backup-groesse.status"/"$R/' "$HERE/${f}_root_test.sh" && grep -qF 'backup-lauf.status"/"$R/' "$HERE/${f}_root_test.sh" && grep -qF 'ghostnode-cloud-upload"/"$R/' "$HERE/${f}_root_test.sh" && grep -qF 'ghostnode-backup.lock"/"$R/' "$HERE/${f}_root_test.sh"; t $(( $? == 0 )) "$f: Statusdatei, Uploader und Sperre umgeleitet"
done

echo "backupnurbox_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
