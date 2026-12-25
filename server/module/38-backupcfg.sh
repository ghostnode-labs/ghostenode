# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-backupcfg: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-backupcfg (Einstellungen + Prüfung der Server-Backups – Tests lösen diesen Block heraus: tools/tests/cloud_root_test.sh)
# ghostnode backup einstellen [--tage=N] [--zeit=HH:MM]  Aufbewahrung (3–365 Tage) + Uhrzeit (/etc/ghostnode/backup.conf, Cron-Zeile)
# ghostnode backup pruefen                               neuestes Archiv prüfen: echte Datei, Größe > 0, age-Kopf (Empfänger + MAC-Zeile);
#                                                        unverschlüsselt nur „tar -t“. Es wird NIE entschlüsselt (privater Schlüssel liegt nie hier).
# Eigene Umsetzung. Gelesen (nur zur Orientierung): age-Format (github.com/C2SP/C2SP, age.md: Kopfzeile, Empfänger „-> “, MAC „--- “).
BACKUP_CONF=$CONF_DIR/backup.conf
BACKUP_ARCH_DIR=/var/backups/ghostnode
BACKUP_VERIFY_STATUS=/var/lib/ghostnode/backup-verify.status
BACKUP_CRON_FILE=/etc/cron.d/ghostnode
BACKUP_SCRIPT=/usr/local/sbin/ghostnode-backup
BK_OPT_TAGE=; BK_OPT_ZEIT=
bk_days_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$1" -ge 3 ] && [ "$1" -le 365 ]; }
bk_time_ok() { [[ "${1:-}" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]]; }
bk_conf_load() {   # nur bekannte Schlüssel, geprüft – die Datei wird nie ausgeführt
    BACKUP_KEEP_DAYS=14; BACKUP_TIME=03:17
    [ -r "$BACKUP_CONF" ] || return 0
    local k v
    k=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); bk_days_ok "$k" && BACKUP_KEEP_DAYS=$k
    v=$(sed -n "s/^BACKUP_TIME='\([0-9:]*\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); bk_time_ok "$v" && BACKUP_TIME=$v
    return 0
}
bk_cron_spec() { bk_conf_load; local h=${BACKUP_TIME%%:*} m=${BACKUP_TIME##*:}; echo "$((10#$m)) $((10#$h)) * * *"; }
bk_settings() {
    local a; for a in "${ARGS[@]}"; do case "$a" in --tage=*) BK_OPT_TAGE=${a#*=} ;; --zeit=*) BK_OPT_ZEIT=${a#*=} ;; esac; done
    bk_conf_load
    if [ -z "$BK_OPT_TAGE$BK_OPT_ZEIT" ]; then
        echo "Server-Backup: täglich $BACKUP_TIME · aufbewahrt $BACKUP_KEEP_DAYS Tage ($BACKUP_ARCH_DIR)"
        echo "  ändern: ghostnode backup einstellen --tage=N (3–365) --zeit=HH:MM"; return 0
    fi
    if [ -n "$BK_OPT_TAGE" ]; then bk_days_ok "$BK_OPT_TAGE" || die "Tage ungültig: „$BK_OPT_TAGE“ (3–365) – nichts verändert."; BACKUP_KEEP_DAYS=$((10#$BK_OPT_TAGE)); fi
    if [ -n "$BK_OPT_ZEIT" ]; then bk_time_ok "$BK_OPT_ZEIT" || die "Uhrzeit ungültig: „$BK_OPT_ZEIT“ (HH:MM) – nichts verändert."; BACKUP_TIME=$BK_OPT_ZEIT; fi
    mkdir -p "$(dirname "$BACKUP_CONF")"
    save_kv "$BACKUP_CONF" BACKUP_KEEP_DAYS BACKUP_TIME && chmod 640 "$BACKUP_CONF" || die "Speichern fehlgeschlagen ($BACKUP_CONF)."
    local spec tmp; spec=$(bk_cron_spec)
    if [ -f "$BACKUP_CRON_FILE" ] && grep -qE '^[0-9]{1,2} [0-9]{1,2} \* \* \* root ghostnode-run backup /usr/local/sbin/ghostnode-backup$' "$BACKUP_CRON_FILE"; then
        tmp=$(mktemp "$BACKUP_CRON_FILE.XXXXXX") || die "Cron-Datei: temporäre Datei fehlgeschlagen."
        sed -E "s#^[0-9]{1,2} [0-9]{1,2} \* \* \* (root ghostnode-run backup /usr/local/sbin/ghostnode-backup)\$#$spec \1#" "$BACKUP_CRON_FILE" > "$tmp" && chmod 644 "$tmp" && mv -f "$tmp" "$BACKUP_CRON_FILE" \
            || { rm -f "$tmp"; die "Cron-Datei ließ sich nicht schreiben."; }
    else warn "Cron-Zeile für das Backup nicht gefunden – gilt nach dem nächsten „ghostnode update“."; fi
    grep -q 'BACKUP_KEEP_DAYS' "$BACKUP_SCRIPT" 2>/dev/null || warn "Aufbewahrung gilt nach dem nächsten „ghostnode update“ (ghostnode-backup ist noch die alte Fassung)."
    ok "Server-Backup: täglich $BACKUP_TIME · aufbewahrt $BACKUP_KEEP_DAYS Tage (ältere Archive löscht der nächste Lauf)"
}
bk_verify_write() {   # bk_verify_write CODE DATEI GRÖSSE MELDUNG
    local d; d=$(dirname "$BACKUP_VERIFY_STATUS"); mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "size=${3:-0}"; echo "msg=$(printf '%s' "${4:-}" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cut -c1-300)"; } > "$BACKUP_VERIFY_STATUS.tmp" \
        && chmod 640 "$BACKUP_VERIFY_STATUS.tmp" && mv -f "$BACKUP_VERIFY_STATUS.tmp" "$BACKUP_VERIFY_STATUS"
}
bk_verify() {   # → 0 in Ordnung, 1 beschädigt/fehlt, 2 lesbar, aber Warnung (unverschlüsselt, deutlich kleiner als das vorige)
    local list f prev name size psize hdr rc=0 msg n
    list=$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null | sort -k1,1nr | cut -d' ' -f2- || true)
    f=$(sed -n 1p <<<"$list"); prev=$(sed -n 2p <<<"$list")
    if [ -z "$f" ]; then cloud_err "Kein Backup in $BACKUP_ARCH_DIR – zuerst: ghostnode backup"; bk_verify_write 1 "" 0 "kein Backup gefunden"; return 1; fi
    name=${f##*/}
    if [ -L "$f" ] || [ ! -f "$f" ]; then bk_verify_write 1 "$name" 0 "keine echte Datei"; cloud_err "$name ist keine echte Datei."; return 1; fi
    size=$(stat -c %s "$f" 2>/dev/null || echo 0)
    echo "Prüfe $name ($size Bytes) – ohne Entschlüsseln"
    if [ "${size:-0}" -le 0 ]; then bk_verify_write 1 "$name" 0 "Datei ist leer"; cloud_err "Datei ist leer."; return 1; fi
    if [[ "$name" == *.tar.age ]]; then
        hdr=$(head -c 65536 "$f" | tr -d '\000' | LC_ALL=C tr -c '\n -~' '?')
        if [ "$(head -n 1 <<<"$hdr")" != "age-encryption.org/v1" ]; then msg="kein age-Kopf – Datei beschädigt oder nicht verschlüsselt"; rc=1
        elif ! grep -qE '^-> [A-Za-z0-9+/=._-]+' <<<"$hdr"; then msg="age-Kopf ohne Empfänger – beschädigt"; rc=1
        elif ! grep -qE '^--- [A-Za-z0-9+/]{43}$' <<<"$hdr"; then msg="age-Kopf unvollständig (MAC fehlt) – beschädigt"; rc=1
        else n=$(grep -cE '^-> X25519 ' <<<"$hdr" || true); msg="ok: age-Kopf gültig (${n:-0} Schlüssel), $size Bytes"; fi
    else
        if n=$(tar -tf "$f" 2>/dev/null | wc -l) && [ "$n" -gt 0 ]; then
            msg="lesbar ($n Einträge), aber UNVERSCHLÜSSELT – age-Schlüssel in backup-recipients.txt eintragen"; rc=2
            n=$(tar -tf "$f" 2>/dev/null | grep -cE '(^|/)einstellungen\.tar\.gz$' || true)   # -c liest alles (kein „grep -q“: tar bekäme SIGPIPE)
            [ "${n:-0}" -gt 0 ] || { msg="tar ohne einstellungen.tar.gz – unvollständig"; rc=1; }
        else msg="tar nicht lesbar – beschädigt"; rc=1; fi
    fi
    if [ "$rc" != 1 ] && [ -n "$prev" ]; then
        psize=$(stat -c %s "$prev" 2>/dev/null || echo 0)
        if [ "${psize:-0}" -gt 0 ] && [ $((size * 2)) -lt "$psize" ]; then msg="$msg · ⚠ weniger als halb so groß wie das vorige ($psize Bytes)"; rc=2; fi
    fi
    bk_verify_write "$rc" "$name" "$size" "$msg"
    case $rc in 0) cloud_say "✔ $msg" ;; 2) cloud_err "WARNUNG: $msg" ;; *) cloud_err "$msg" ;; esac
    return "$rc"
}
# ---- Rückspiel-Test (O-16): „ghostnode backup test [DATEI]“ – fasst den laufenden Betrieb nie an
# Archiv lesbar und vollständig? Datenbank-Dump in eine frische Wegwerf-Datenbank (eigener Wegwerf-Benutzer, nur auf diese Datenbank),
# SQLite-Dateien mit integrity_check, Stichprobe der Dateien; alles wird wieder entfernt. Verschlüsselte Archive lassen sich hier nicht
# öffnen (privater Schlüssel liegt nie auf dem Server) – darum prüft das tägliche Backup einmal im Monat seine Teile vor dem Verschlüsseln.
BACKUP_RT_STATUS=/var/lib/ghostnode/backup-restoretest.status
BACKUP_RT_LOCK=/run/ghostnode-backup-test.lock
BACKUP_RT_DAYS=30
BK_RT_W=; BK_RT_DB=; BK_RT_WARN=; BK_RT_OK=
bk_rt_write() {   # bk_rt_write CODE DATEI MELDUNG
    local d; d=$(dirname "$BACKUP_RT_STATUS"); mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "msg=$(printf '%s' "${3:-}" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cut -c1-300)"; } > "$BACKUP_RT_STATUS.tmp" \
        && chmod 640 "$BACKUP_RT_STATUS.tmp" && mv -f "$BACKUP_RT_STATUS.tmp" "$BACKUP_RT_STATUS"
}
bk_rt_faellig() {   # 0 = der letzte Test ist älter als BACKUP_RT_DAYS (oder es gab keinen)
    local t; t=$(sed -n 's/^time=\([0-9]\{1,15\}\)$/\1/p' "$BACKUP_RT_STATUS" 2>/dev/null | head -n 1)
    [ -z "$t" ] || [ $(( $(date +%s) - t )) -ge $((BACKUP_RT_DAYS * 86400 - 3600)) ]
}
bk_rt_frei() { df -Pk "$1" 2>/dev/null | awk 'NR==2 {print $4}' || true; }   # KiB
bk_rt_sql() { mysql --protocol=socket -uroot -N "$@"; }
bk_rt_aufraeumen() {   # Wegwerf-Datenbank, -Benutzer und Arbeitsordner restlos entfernen
    if [ -n "$BK_RT_DB" ]; then
        printf 'DROP DATABASE IF EXISTS `%s`;\nDROP USER IF EXISTS `%s`@`localhost`;\n' "$BK_RT_DB" "$BK_RT_DB" | bk_rt_sql >/dev/null 2>&1 \
            || echo "WARNUNG: Wegwerf-Datenbank $BK_RT_DB ließ sich nicht entfernen – von Hand: mysql -e 'DROP DATABASE \`$BK_RT_DB\`'" >&2
    fi
    case "$BK_RT_W" in "$BACKUP_ARCH_DIR"/.arbeit.?*) rm -rf -- "$BK_RT_W" ;; esac
    BK_RT_DB=; BK_RT_W=
}
bk_rt_warn() { BK_RT_WARN="${BK_RT_WARN:+$BK_RT_WARN; }$1"; }
bk_rt_gut() { BK_RT_OK="${BK_RT_OK:+$BK_RT_OK · }$1"; }
bk_rt_sqlite() {   # bk_rt_sqlite DATEI → 0 = integrity_check ok und mindestens eine Tabelle
    php -r '$d = new PDO("sqlite:" . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        exit($d->query("PRAGMA integrity_check")->fetchColumn() === "ok" && (int)$d->query("SELECT COUNT(*) FROM sqlite_master")->fetchColumn() > 0 ? 0 : 1);' -- "$1" >/dev/null 2>&1 </dev/null
}
bk_rt_datenbank() {   # bk_rt_datenbank DUMP.gz → 1 = Dump unbrauchbar
    local dump=$1 pw err n users t c ende frei dd brauch
    gzip -t "$dump" 2>/dev/null || { echo "datenbank.sql.gz ist beschädigt"; return 1; }
    ende=$(gzip -dc "$dump" | tail -n 3 || true)
    grep -q -- '-- Dump completed' <<<"$ende" || { echo "Datenbank-Dump ist abgebrochen (Schlusszeile fehlt)"; return 1; }
    command -v mysql >/dev/null 2>&1 || { bk_rt_warn "Datenbank nicht eingespielt (mysql fehlt)"; return 0; }
    dd=$(bk_rt_sql -e 'SELECT @@datadir' 2>/dev/null) || { bk_rt_warn "Datenbank nicht eingespielt (kein Zugriff auf MariaDB)"; return 0; }
    brauch=$(( $(stat -c %s "$dump") * 12 / 1024 + 262144 )); frei=$(bk_rt_frei "$dd")
    if [[ "$frei" =~ ^[0-9]+$ ]] && [ "$frei" -lt "$brauch" ]; then bk_rt_warn "Datenbank nicht eingespielt: zu wenig Platz (frei $((frei / 1024)) MB, nötig $((brauch / 1024)) MB)"; return 0; fi
    BK_RT_DB=gn_rt_$(od -An -N5 -tx1 /dev/urandom | tr -d ' \n')
    pw=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
    printf 'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nCREATE USER `%s`@`localhost` IDENTIFIED BY '\''%s'\'';\nGRANT ALL PRIVILEGES ON `%s`.* TO `%s`@`localhost`;\n' \
        "$BK_RT_DB" "$BK_RT_DB" "$pw" "$BK_RT_DB" "$BK_RT_DB" | bk_rt_sql >/dev/null 2>&1 || { bk_rt_warn "Wegwerf-Datenbank ließ sich nicht anlegen"; return 0; }
    # als Wegwerf-Benutzer: der Dump kann so nie eine andere Datenbank berühren; DEFINER-Angaben brauchen Rechte, die er nicht hat
    if ! err=$( { gzip -dc "$dump" | sed -E 's/DEFINER=`[^`]*`@`[^`]*`//g' | MYSQL_PWD=$pw mysql --protocol=socket -u"$BK_RT_DB" --default-character-set=utf8mb4 "$BK_RT_DB"; } 2>&1 ); then
        echo "Datenbank-Dump ließ sich nicht einspielen: $(tail -n 1 <<<"$err" | cut -c1-160)"; return 1; fi
    n=$(bk_rt_sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BK_RT_DB'")
    users=0
    for t in $(bk_rt_sql -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$BK_RT_DB' AND table_name LIKE '%users'"); do
        [[ "$t" =~ ^[A-Za-z0-9_]+$ ]] || continue
        c=$(bk_rt_sql -e "SELECT COUNT(*) FROM \`$BK_RT_DB\`.\`$t\`"); [ "$c" -le "$users" ] || users=$c
    done
    if [ "${n:-0}" -le 0 ] || [ "$users" -le 0 ]; then echo "Eingespielte Datenbank ist leer (Tabellen: ${n:-0}, Konten: $users)"; return 1; fi
    bk_rt_gut "Datenbank eingespielt ($n Tabellen, $users Konten)"
}
bk_rt_stichprobe() {   # bk_rt_stichprobe ARCHIV.tar.gz ZIEL → bis zu 20 Dateien entpacken, Größe vergleichen; SQLite-Datenbanken ganz
    local arch=$1 ziel=$2 size name n=0 bad=0
    mkdir -p "$ziel"
    tar --numeric-owner --quoting-style=literal -tvzf "$arch" 2>/dev/null \
        | sed -nE 's/^-[^ ]+ +[0-9]+\/[0-9]+ +([0-9]+) [0-9-]+ [0-9:]+ (.+)$/\1\t\2/p' | grep -vE $'\t(/|(.*/)?\\.\\.(/|$))' > "$ziel.liste" || true
    { shuf -n 20 "$ziel.liste"; grep -E $'\tdata/db/[^/]+\\.sqlite$' "$ziel.liste" || true; } | sort -u > "$ziel.wahl"
    [ -s "$ziel.wahl" ] || { echo "webseite-data enthält keine Dateien"; return 1; }
    cut -f2- "$ziel.wahl" > "$ziel.namen"
    tar -xzf "$arch" -C "$ziel" --no-same-owner --no-same-permissions --verbatim-files-from --no-wildcards -T "$ziel.namen" 2>/dev/null || { echo "Stichprobe ließ sich nicht entpacken"; return 1; }
    while IFS=$'\t' read -r size name; do
        n=$((n + 1)); [ -f "$ziel/$name" ] && [ "$(stat -c %s "$ziel/$name")" = "$size" ] || bad=$((bad + 1))
    done < "$ziel.wahl"
    [ "$bad" = 0 ] || { echo "Stichprobe: $bad von $n Dateien fehlen oder sind unvollständig"; return 1; }
    bk_rt_gut "Stichprobe $n Dateien"
}
bk_rt_pruefen() {   # bk_rt_pruefen ORDNER-MIT-TEILEN → 1 = unbrauchbar (Grund auf stdout)
    local a=$1 f list nsq=0 rest=
    [ -f "$a/einstellungen.tar.gz" ] || { echo "einstellungen.tar.gz fehlt"; return 1; }
    if want web; then
        [ -f "$a/webseite-data.tar.gz" ] || { echo "webseite-data.tar.gz fehlt"; return 1; }
        [ "${DB_ENGINE:-}" != mariadb ] || [ -f "$a/datenbank.sql.gz" ] || { echo "datenbank.sql.gz fehlt"; return 1; }
        [ -d "$a/datenbank-sqlite/webseite" ] || bk_rt_warn "SQLite-Kopie der Webseiten-Datenbank fehlt"
    fi
    for f in "$a"/*.tar.gz; do
        list=$(tar -tzf "$f" 2>/dev/null) && [ -n "$list" ] || { echo "${f##*/} ist beschädigt oder leer"; return 1; }
    done
    bk_rt_gut "$(find "$a" -maxdepth 1 -name '*.tar.gz' | wc -l) Teil-Archive lesbar"
    list=$(tar -tzf "$a/einstellungen.tar.gz"); grep -qE '(^|/)etc/ghostnode/setup\.conf$' <<<"$list" || bk_rt_warn "setup.conf fehlt in den Einstellungen"
    if want web; then
        list=$(tar -tzf "$a/webseite-data.tar.gz"); grep -qE '^data/keys/\.[a-z0-9_-]+_key_[0-9a-f]+\.php$' <<<"$list" || bk_rt_warn "keine Schlüssel (data/keys) – verschlüsselte Angaben wären verloren"
        bk_rt_stichprobe "$a/webseite-data.tar.gz" "$BK_RT_W/s" > "$BK_RT_W/sp" || { head -n 1 "$BK_RT_W/sp"; return 1; }
    fi
    if command -v php >/dev/null 2>&1; then
        while IFS= read -r f; do nsq=$((nsq + 1)); bk_rt_sqlite "$f" || { echo "SQLite-Datei beschädigt: ${f##*/}"; return 1; }; done < <(find "$a/datenbank-sqlite" "$BK_RT_W/s/data/db" -type f -name '*.sqlite' 2>/dev/null)
        [ "$nsq" = 0 ] || bk_rt_gut "$nsq SQLite-Dateien ok"
    fi
    if want web && [ -f "$a/datenbank.sql.gz" ]; then bk_rt_datenbank "$a/datenbank.sql.gz" || return 1; fi
    rest=$(find "$a" -maxdepth 1 -mindepth 1 ! -name 'einstellungen.tar.gz' ! -name 'webseite-data.tar.gz' ! -name 'datenbank.sql.gz' ! -name 'datenbank-sqlite' ! -name 'bot-data.tar.gz' ! -name 'mumble.tar.gz' ! -name '.*' -printf '%f ' 2>/dev/null)
    [ -z "$rest" ] || bk_rt_gut "nicht geprüft (Dienste-Sicherungen): ${rest% }"
}
bk_test_lauf() {   # bk_test_lauf DATEI-ODER-LEER TEILE-ODER-LEER NAME → läuft in einer Subshell (Aufräumen per trap)
    local f=$1 teile=$2 name=$3 size=0 brauch frei list names why
    trap bk_rt_aufraeumen EXIT; trap 'exit 130' INT; trap 'exit 143' TERM
    if [ -n "$teile" ]; then size=$(( $(du -sk "$teile" | cut -f1) * 1024 )); else size=$(stat -c %s "$f"); fi
    mkdir -p "$BACKUP_ARCH_DIR"
    brauch=$(( size * 5 / 1024 + 524288 )); frei=$(bk_rt_frei "$BACKUP_ARCH_DIR")
    if [[ "$frei" =~ ^[0-9]+$ ]] && [ "$frei" -lt "$brauch" ]; then
        bk_rt_write 2 "$name" "übersprungen: zu wenig freier Platz (frei $((frei / 1024)) MB, nötig $((brauch / 1024)) MB)"
        cloud_err "Rückspiel-Test übersprungen: zu wenig freier Platz (frei $((frei / 1024)) MB, nötig $((brauch / 1024)) MB)."; exit 2
    fi
    BK_RT_W=$(mktemp -d -p "$BACKUP_ARCH_DIR" .arbeit.XXXXXX) || die "Arbeitsordner ließ sich nicht anlegen."
    if [ -z "$teile" ]; then
        # nur normale Dateien und Ordner mit harmlosen Namen (keine Links, keine absoluten Pfade, kein „..“)
        if ! list=$(tar -tvf "$f" 2>/dev/null) || [ -z "$list" ]; then why="Archiv nicht lesbar"
        elif grep -qvE '^[-d]' <<<"$list" || { names=$(tar -tf "$f" 2>/dev/null); grep -qE '^/|(^|/)\.\.(/|$)' <<<"$names"; }; then why="Archiv enthält Links oder unzulässige Pfade"
        elif ! { mkdir "$BK_RT_W/a" && tar -xf "$f" -C "$BK_RT_W/a" --no-same-owner --no-same-permissions 2>/dev/null; }; then why="Archiv ließ sich nicht vollständig entpacken"
        else why=; fi
        [ -z "$why" ] || { bk_rt_write 1 "$name" "$why"; cloud_err "$why: $name"; exit 1; }
        teile=$BK_RT_W/a
    fi
    # Grund bzw. Zwischenstand über eine Datei: bk_rt_pruefen muss in dieser Shell laufen (Wegwerf-Datenbank wird per trap entfernt)
    if ! bk_rt_pruefen "$teile" > "$BK_RT_W/grund"; then
        why=$(head -n 1 "$BK_RT_W/grund"); why=${why:-Prüfung fehlgeschlagen}
        bk_rt_write 1 "$name" "$why"; cloud_err "Rückspiel-Test fehlgeschlagen: $why"; exit 1
    fi
    if [ -n "$BK_RT_WARN" ]; then bk_rt_write 2 "$name" "$BK_RT_WARN – $BK_RT_OK"; cloud_err "WARNUNG: $BK_RT_WARN"; cloud_say "  geprüft: $BK_RT_OK"; exit 2; fi
    bk_rt_write 0 "$name" "ok: $BK_RT_OK"; cloud_say "✔ Rückspiel-Test ok: $BK_RT_OK"; exit 0
}
bk_test() {   # → 0 ok, 1 unbrauchbar, 2 Warnung/nicht prüfbar
    local a f='' teile='' monat=0 name='' hdr rc=0 lockfd
    BK_RT_W=; BK_RT_DB=; BK_RT_WARN=; BK_RT_OK=
    for a in "${ARGS[@]:1}"; do case "$a" in
        --teile=*) teile=${a#*=} ;; --name=*) name=${a#*=} ;; --monatlich) monat=1 ;; --yes|-y) ;;
        -*) die "Aufruf: ghostnode backup test [DATEI]" ;; *) f=$a ;; esac; done
    if [ "$monat" = 1 ] && ! bk_rt_faellig; then return 0; fi
    if command -v flock >/dev/null 2>&1; then
        exec {lockfd}> "$BACKUP_RT_LOCK" || die "Sperre $BACKUP_RT_LOCK nicht nutzbar."
        flock -n "$lockfd" || { cloud_say "Ein Rückspiel-Test läuft schon – nichts getan."; return 0; }
    fi
    if [ -n "$teile" ]; then
        [ -d "$teile" ] || die "Ordner mit Teilen nicht gefunden: $teile"
        [[ "$name" =~ ^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?$ ]] || name=
        cloud_say "Rückspiel-Test der Teile des laufenden Backups …"
    else
        if [ -z "$f" ]; then
            f=$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null | sort -k1,1nr | head -n 1 | cut -d' ' -f2- || true)
            [ -n "$f" ] || { cloud_err "Kein Backup in $BACKUP_ARCH_DIR – zuerst: ghostnode backup"; bk_rt_write 1 "" "kein Backup gefunden"; return 1; }
        fi
        [ -f "$f" ] && [ ! -L "$f" ] || die "Keine normale Datei: $f"
        name=${f##*/}
        hdr=$(head -c 22 "$f" | tr -d '\000')
        if [ "$hdr" = "age-encryption.org/v1" ]; then
            cloud_say "$name ist verschlüsselt. Der private Schlüssel liegt nie auf dem Server – der Inhalt lässt sich hier nicht prüfen."
            cloud_say "  Das tägliche Backup prüft seine Teile einmal im Monat vor dem Verschlüsseln (letzter Stand: ghostnode backup test status)."
            cloud_say "  Die Datei selbst testen: am eigenen Rechner „age -d -i ghostnode-backup.key $name > probe.tar“, probe.tar hochladen,"
            cloud_say "  dann „ghostnode backup test /root/probe.tar“ und die Datei danach löschen (sie enthält Daten und Geheimnisse im Klartext)."
            return 2
        fi
        cloud_say "Rückspiel-Test von $name …"
    fi
    ( bk_test_lauf "$f" "$teile" "$name" ) || rc=$?
    return "$rc"
}
bk_rt_status() {
    if [ ! -r "$BACKUP_RT_STATUS" ]; then echo "Noch kein Rückspiel-Test – ghostnode backup test"; return 0; fi
    local t rc msg; t=$(sed -n 's/^time=\([0-9]*\)$/\1/p' "$BACKUP_RT_STATUS"); rc=$(sed -n 's/^rc=\([0-9]\)$/\1/p' "$BACKUP_RT_STATUS"); msg=$(sed -n 's/^msg=//p' "$BACKUP_RT_STATUS")
    echo "Letzter Rückspiel-Test: $(date -d "@${t:-0}" '+%d.%m.%Y %H:%M' 2>/dev/null) – $msg"
    return "${rc:-1}"
}

# ---- Lösch-Protokoll (O-16): eine Rückspielung darf gelöschte Konten nicht zurückbringen
# Die Webseite notiert je Löschung Konto-Nummer und Zeitpunkte (data/loeschprotokoll). Hier liegt eine zweite Kopie außerhalb der Webseite,
# die eine Rückspielung von data/ und Datenbank überlebt; Frist = längste Backup-Aufbewahrung (lokal oder Cloud) + 7 Tage.
BACKUP_LP_FILE=/var/lib/ghostnode/loeschprotokoll.tsv
bk_lp_tage() {
    local t v f
    bk_conf_load; t=$BACKUP_KEEP_DAYS
    for f in "$CONF_DIR"/cloud.d/*.conf; do
        [ -r "$f" ] || continue
        for v in $(sed -n "s/^CLOUD_KEEP='\([0-9]\{1,4\}\)'\$/\1/p; s/^CLOUD_LOCK_DAYS='\([0-9]\{1,4\}\)'\$/\1/p" "$f"); do [ $((10#$v)) -le "$t" ] || t=$((10#$v)); done
    done
    echo $((t + 7))
}
bk_lp_php() { ( cd / && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/loeschprotokoll.php" "$@" ); }
bk_lp_da() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/loeschprotokoll.php" ]; }
bk_lp_abgleich() {   # Webseite ↔ Kopie (root liest und schreibt nie selbst im Web-Ordner)
    bk_lp_da || return 0
    local d tmp; d=$(dirname "$BACKUP_LP_FILE"); mkdir -p "$d"
    [ -f "$BACKUP_LP_FILE" ] || ( umask 077; : > "$BACKUP_LP_FILE" )
    tmp=$(mktemp "$BACKUP_LP_FILE.XXXXXX") || return 1
    if bk_lp_php abgleich "--tage=$(bk_lp_tage)" < "$BACKUP_LP_FILE" > "$tmp"; then chmod 600 "$tmp"; mv -f "$tmp" "$BACKUP_LP_FILE"
    else rm -f "$tmp"; return 1; fi
}
bk_nachloeschen() {   # nach JEDER Rückspielung: wieder aufgetauchte Konten erneut löschen
    bk_lp_da || { cloud_say "Kein Lösch-Protokoll auf diesem Server (keine Webseite oder älterer Stand)."; return 0; }
    bk_lp_abgleich || { cloud_err "Lösch-Protokoll ließ sich nicht abgleichen."; return 1; }
    bk_lp_php anwenden
}
# <<< gn-backupcfg
