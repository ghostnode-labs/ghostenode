# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-backupcfg: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-backupcfg (Einstellungen + Prüfung der Server-Backups – Tests lösen diesen Block heraus: tools/tests/cloud_root_test.sh)
# ghostnode backup einstellen [--tage=N] [--zeit=HH:MM]  Aufbewahrung (3–365 Tage) + Uhrzeit (/etc/ghostnode/backup.conf, Cron-Zeile)
# ghostnode backup einstellen --nur-cloud=an|aus          lokal nur das neueste Archiv (BACKUP_LOCAL_NEWEST; Löschen: Block gn-cloud)
# ghostnode backup einstellen --groesse=ok               Größe des neuesten vollständigen Archivs als neue Vergleichsgröße bestätigen
#                                                        (nach bewusstem Verkleinern; löscht nichts, braucht kein Ziel), danach „pruefen“
# ghostnode backup pruefen                               neuestes Archiv prüfen: echte Datei, Größe > 0, age-Kopf (Empfänger + MAC-Zeile);
#                                                        unverschlüsselt nur „tar -t“. Es wird NIE entschlüsselt (privater Schlüssel liegt nie hier).
# Eigene Umsetzung. Gelesen (nur zur Orientierung): age-Format (github.com/C2SP/C2SP, age.md: Kopfzeile, Empfänger „-> “, MAC „--- “).
BACKUP_CONF=$CONF_DIR/backup.conf
BACKUP_ARCH_DIR=/var/backups/ghostnode
BACKUP_SIZE_STATE=/var/lib/ghostnode/backup-groesse.status   # Größe des letzten vollständigen Archivs (schreibt ghostnode-backup)
BACKUP_VERIFY_STATUS=/var/lib/ghostnode/backup-verify.status
BACKUP_CRON_FILE=/etc/cron.d/ghostnode
BACKUP_SCRIPT=/usr/local/sbin/ghostnode-backup
BK_OPT_TAGE=; BK_OPT_ZEIT=; BK_OPT_NURCLOUD=; BK_OPT_GROESSE=
bk_days_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$1" -ge 3 ] && [ "$1" -le 365 ]; }
bk_time_ok() { [[ "${1:-}" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]]; }
bk_conf_load() {   # nur bekannte Schlüssel, geprüft – die Datei wird nie ausgeführt
    BACKUP_KEEP_DAYS=14; BACKUP_TIME=03:17; BACKUP_LOCAL_NEWEST=0
    [ -r "$BACKUP_CONF" ] || return 0
    local k v
    k=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); bk_days_ok "$k" && BACKUP_KEEP_DAYS=$k
    v=$(sed -n "s/^BACKUP_TIME='\([0-9:]*\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); bk_time_ok "$v" && BACKUP_TIME=$v
    v=$(sed -n "s/^BACKUP_LOCAL_NEWEST='\([01]\)'\$/\1/p" "$BACKUP_CONF" | head -n 1); [ -z "$v" ] || BACKUP_LOCAL_NEWEST=$v
    return 0
}
bk_cron_spec() { bk_conf_load; local h=${BACKUP_TIME%%:*} m=${BACKUP_TIME##*:}; echo "$((10#$m)) $((10#$h)) * * *"; }
bk_settings() {
    local a; for a in "${ARGS[@]}"; do case "$a" in --tage=*) BK_OPT_TAGE=${a#*=} ;; --zeit=*) BK_OPT_ZEIT=${a#*=} ;; --nur-cloud=*) BK_OPT_NURCLOUD=${a#*=} ;; --groesse=*|--größe=*) BK_OPT_GROESSE=${a#*=} ;; esac; done
    if [ -n "$BK_OPT_GROESSE" ]; then
        [ "$BK_OPT_GROESSE" = ok ] || die "--groesse=ok – nichts verändert."
        [ -z "$BK_OPT_TAGE$BK_OPT_ZEIT$BK_OPT_NURCLOUD" ] || die "--groesse=ok nur allein verwenden – nichts verändert."
        local r=0; bk_size_ok || r=$?; exit "$r"
    fi
    bk_conf_load
    if [ -z "$BK_OPT_TAGE$BK_OPT_ZEIT$BK_OPT_NURCLOUD" ]; then
        if [ "$BACKUP_LOCAL_NEWEST" = 1 ]; then
            echo "Server-Backup: täglich $BACKUP_TIME · lokal nur das neueste, $(cloud_local_older | wc -l) Archive warten noch auf ihre Kopie ($BACKUP_ARCH_DIR)"
            echo "  ohne nachgewiesene Kopie höchstens $BACKUP_KEEP_DAYS Tage · Liste und von Hand: ghostnode backup aufraeumen"
        else echo "Server-Backup: täglich $BACKUP_TIME · aufbewahrt $BACKUP_KEEP_DAYS Tage ($BACKUP_ARCH_DIR)"; fi
        echo "  ändern: ghostnode backup einstellen --tage=N (3–365) --zeit=HH:MM --nur-cloud=an|aus"
        echo "  gewollt verkleinert: ghostnode backup einstellen --groesse=ok (löscht nichts)"; return 0
    fi
    case "$BK_OPT_NURCLOUD" in
        '') ;;
        aus) BACKUP_LOCAL_NEWEST=0 ;;
        an) [ -n "$(cloud_enabled_names)" ] || die "„Nur Cloud“ braucht mindestens ein eingeschaltetes Cloud-Ziel (ghostnode cloud einrichten bzw. an) – nichts verändert."
            grep -qE '^(age1|ssh-)' "$CLOUD_RECIPIENTS" 2>/dev/null || die "„Nur Cloud“ braucht einen öffentlichen age-Schlüssel in $CLOUD_RECIPIENTS (server/SECURITY.md) – nichts verändert."
            BACKUP_LOCAL_NEWEST=1 ;;
        *) die "--nur-cloud=an oder aus – nichts verändert." ;;
    esac
    if [ -n "$BK_OPT_TAGE" ]; then bk_days_ok "$BK_OPT_TAGE" || die "Tage ungültig: „$BK_OPT_TAGE“ (3–365) – nichts verändert."; BACKUP_KEEP_DAYS=$((10#$BK_OPT_TAGE)); fi
    if [ -n "$BK_OPT_ZEIT" ]; then bk_time_ok "$BK_OPT_ZEIT" || die "Uhrzeit ungültig: „$BK_OPT_ZEIT“ (HH:MM) – nichts verändert."; BACKUP_TIME=$BK_OPT_ZEIT; fi
    mkdir -p "$(dirname "$BACKUP_CONF")"
    save_kv "$BACKUP_CONF" BACKUP_KEEP_DAYS BACKUP_TIME BACKUP_LOCAL_NEWEST && chmod 640 "$BACKUP_CONF" || die "Speichern fehlgeschlagen ($BACKUP_CONF)."
    local spec tmp; spec=$(bk_cron_spec)
    if [ -f "$BACKUP_CRON_FILE" ] && grep -qE '^[0-9]{1,2} [0-9]{1,2} \* \* \* root ghostnode-run backup /usr/local/sbin/ghostnode-backup$' "$BACKUP_CRON_FILE"; then
        tmp=$(mktemp "$BACKUP_CRON_FILE.XXXXXX") || die "Cron-Datei: temporäre Datei fehlgeschlagen."
        sed -E "s#^[0-9]{1,2} [0-9]{1,2} \* \* \* (root ghostnode-run backup /usr/local/sbin/ghostnode-backup)\$#$spec \1#" "$BACKUP_CRON_FILE" > "$tmp" && chmod 644 "$tmp" && mv -f "$tmp" "$BACKUP_CRON_FILE" \
            || { rm -f "$tmp"; die "Cron-Datei ließ sich nicht schreiben."; }
    else warn "Cron-Zeile für das Backup nicht gefunden – gilt nach dem nächsten „ghostnode update“."; fi
    grep -q 'BACKUP_KEEP_DAYS' "$BACKUP_SCRIPT" 2>/dev/null || warn "Aufbewahrung gilt nach dem nächsten „ghostnode update“ (ghostnode-backup ist noch die alte Fassung)."
    if [ "$BK_OPT_NURCLOUD" = an ]; then cloud_install_uploader || warn "Upload-Script ließ sich nicht schreiben ($CLOUD_UPLOADER) – ohne das wird lokal nichts aufgeräumt."; fi
    if [ "$BACKUP_LOCAL_NEWEST" = 1 ]; then
        ok "Server-Backup: täglich $BACKUP_TIME · lokal nur das neueste (ältere nach nachgewiesener Cloud-Kopie gelöscht, ohne Kopie höchstens $BACKUP_KEEP_DAYS Tage)"
        local n; while IFS= read -r n; do
            [ -n "$n" ] || continue
            ( cloud_use "$n" && cloud_load && echo "  Aufbewahrung im Ziel „$n“: $CLOUD_KEEP Tage, je Tag das letzte vollständige Archiv (ändern: ghostnode cloud aendern $n --keep=TAGE)" )
        done < <(cloud_enabled_names)
    else ok "Server-Backup: täglich $BACKUP_TIME · aufbewahrt $BACKUP_KEEP_DAYS Tage (ältere Archive löscht der nächste Lauf)"; fi
}
bk_size_ok() {   # gewollt verkleinert: nur die Vergleichsgröße neu merken (neuestes VOLLSTÄNDIGES Archiv) und neu prüfen – löscht nichts
    local f size rc=0
    f=$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) ! -name '*-unvollstaendig.tar*' -printf '%T@ %p\n' 2>/dev/null | sort -k1,1nr | head -n 1 | cut -d' ' -f2- || true)
    [ -n "$f" ] || die "Kein vollständiges Backup in $BACKUP_ARCH_DIR – nichts verändert (zuerst: ghostnode backup)."
    size=$(stat -c %s -- "$f" 2>/dev/null) && [ "$size" -gt 0 ] || die "${f##*/} ist leer oder nicht lesbar – nichts verändert."
    bk_verify "$f" >/dev/null 2>&1 || rc=$?
    [ "$rc" != 1 ] || die "${f##*/} ist beschädigt – Vergleichsgröße unverändert (ghostnode backup pruefen)."
    mkdir -p "$(dirname "$BACKUP_SIZE_STATE")" && printf 'size=%s\nfile=%s\n' "$size" "${f##*/}" > "$BACKUP_SIZE_STATE.tmp" && chmod 640 "$BACKUP_SIZE_STATE.tmp" && mv -f "$BACKUP_SIZE_STATE.tmp" "$BACKUP_SIZE_STATE" \
        || die "Speichern fehlgeschlagen ($BACKUP_SIZE_STATE)."
    ok "Neue Vergleichsgröße: ${f##*/} ($size Bytes) – gelöscht wurde nichts."
    rc=0; bk_verify || rc=$?
    return "$rc"
}
bk_verify_write() {   # bk_verify_write CODE DATEI GRÖSSE MELDUNG
    local d; d=$(dirname "$BACKUP_VERIFY_STATUS"); mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "size=${3:-0}"; echo "msg=$(printf '%s' "${4:-}" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cut -c1-300)"; } > "$BACKUP_VERIFY_STATUS.tmp" \
        && chmod 640 "$BACKUP_VERIFY_STATUS.tmp" && mv -f "$BACKUP_VERIFY_STATUS.tmp" "$BACKUP_VERIFY_STATUS"
}
bk_verify() {   # bk_verify [DATEI] (sonst das neueste) → 0 in Ordnung, 1 beschädigt/fehlt, 2 lesbar, aber Warnung (unverschlüsselt, deutlich kleiner als das vorige)
    local list f prev name size psize hdr rc=0 msg n
    list=$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null | sort -k1,1nr | cut -d' ' -f2- || true)
    f=$(sed -n 1p <<<"$list"); prev=$(sed -n 2p <<<"$list")
    [ -z "${1:-}" ] || { prev=$(grep -vxF -- "$1" <<<"$list" | head -n 1 || true); f=$1; }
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
    if [ "$rc" != 1 ]; then
        psize=; [ ! -r "$BACKUP_SIZE_STATE" ] || psize=$(sed -n 's/^size=\([0-9]\{1,15\}\)$/\1/p' "$BACKUP_SIZE_STATE" | head -n 1 || true)
        [ -n "$psize" ] || { [ -z "$prev" ] || psize=$(stat -c %s "$prev" 2>/dev/null || echo 0); }
        if [ "${psize:-0}" -gt 0 ] && [ $((size * 2)) -lt "$psize" ]; then msg="$msg · ⚠ weniger als halb so groß wie das letzte vollständige ($psize Bytes) – gewollt: ghostnode backup einstellen --groesse=ok"; rc=2; fi
    fi
    if [ "$rc" != 1 ] && [[ "$name" == *-unvollstaendig.tar* ]]; then msg="$msg · ⚠ unvollständig (ein Teil-Backup fehlte)"; rc=2; fi
    if [ "$rc" != 1 ] && [ "$(stat -c %Y "$f" 2>/dev/null || echo 0)" -gt $(($(date +%s) + 300)) ]; then msg="$msg · ⚠ Änderungszeit in der Zukunft (Uhr prüfen)"; rc=2; fi
    bk_verify_write "$rc" "$name" "$size" "$msg"
    case $rc in 0) cloud_say "✔ $msg" ;; 2) cloud_err "WARNUNG: $msg" ;; *) cloud_err "$msg" ;; esac
    return "$rc"
}
# ---- Rückspiel-Test (O-16): „ghostnode backup test [DATEI]“ – fasst den laufenden Betrieb nie an
# Archiv lesbar und vollständig? Datenbank-Dump in eine frische Wegwerf-Datenbank, SQLite-Dateien mit integrity_check, Stichprobe der
# Dateien; alles wird wieder entfernt. Der Dump gilt als fremde Eingabe: der Client läuft als „nobody“ im Sandbox-Modus ohne lokales
# Nachladen, der Datenbank-Benutzer hat nur Rechte auf die Wegwerf-Datenbank (MariaDB-Doku „mariadb command-line client“, nur gelesen).
# Verschlüsselte Archive lassen sich hier nicht öffnen (privater Schlüssel liegt nie auf dem Server) – darum prüft das tägliche Backup
# einmal im Monat seine Teile vor dem Verschlüsseln. Monatslauf und Hand-Test haben getrennte Statusdateien.
BACKUP_RT_STATUS=/var/lib/ghostnode/backup-restoretest.status
BACKUP_RT_HAND=/var/lib/ghostnode/backup-restoretest-hand.status
BACKUP_RT_LOCK=/run/ghostnode-backup-test.lock
BACKUP_RT_SOCKET=   # nur Tests: eigener MariaDB-Socket
BACKUP_RT_DAYS=30
BK_RT_W=; BK_RT_DB=; BK_RT_WARN=; BK_RT_OK=; BK_RT_FD=; BK_RT_ZIEL=; BK_RT_NAME=; BK_RT_FERTIG=1
bk_rt_write() {   # bk_rt_write CODE DATEI MELDUNG [laeuft|abgebrochen|uebersprungen]
    local z=${BK_RT_ZIEL:-$BACKUP_RT_STATUS} d; d=$(dirname "$z"); mkdir -p "$d"
    { echo "time=$(date +%s)"; echo "rc=$1"; echo "file=${2:-}"; echo "state=${4:-}"; echo "msg=$(printf '%s' "${3:-}" | tr '\r\n\t' '   ' | tr -d '\000-\037\177' | cut -c1-300)"; } > "$z.tmp" \
        && chmod 640 "$z.tmp" && mv -f "$z.tmp" "$z"
}
bk_rt_ende() { BK_RT_FERTIG=1; bk_rt_write "$@"; }
bk_rt_feld() { sed -n "s/^$2=\([A-Za-z0-9]\{1,20\}\)\$/\1/p" "$1" 2>/dev/null | head -n 1 || true; }
bk_rt_faellig() {   # 0 = Monatslauf fällig: älter als BACKUP_RT_DAYS; nach Fehler, Abbruch oder Überspringen schon am nächsten Tag
    local t rc st alter
    t=$(bk_rt_feld "$BACKUP_RT_STATUS" time); [[ "$t" =~ ^[0-9]{1,15}$ ]] || return 0
    rc=$(bk_rt_feld "$BACKUP_RT_STATUS" rc); st=$(bk_rt_feld "$BACKUP_RT_STATUS" state); alter=$(( $(date +%s) - t ))
    if [ "$rc" = 1 ] || [ -n "$st" ]; then [ "$alter" -ge $((20 * 3600)) ]; return; fi
    [ "$alter" -ge $((BACKUP_RT_DAYS * 86400 - 3600)) ]
}
bk_rt_frei() { df -Pk "$1" 2>/dev/null | awk 'NR==2 {print $4}' || true; }   # KiB
bk_rt_sql() { mysql ${BACKUP_RT_SOCKET:+"--socket=$BACKUP_RT_SOCKET"} --protocol=socket -uroot -N "$@"; }
bk_rt_db_weg() {   # bk_rt_db_weg NAME → Verbindungen, Datenbank und Benutzer entfernen (Name ist immer gn_rt_<10 hex>)
    [[ "$1" =~ ^gn_rt_[0-9a-f]{10}$ ]] || return 0
    printf 'KILL USER `%s`@`localhost`;\n' "$1" | bk_rt_sql >/dev/null 2>&1 || true
    printf 'SET SESSION lock_wait_timeout=60;\nDROP DATABASE IF EXISTS `%s`;\nDROP USER IF EXISTS `%s`@`localhost`;\n' "$1" "$1" | bk_rt_sql >/dev/null 2>&1
}
bk_rt_reste() {   # nach Erhalt der Sperre: was ein hart beendeter Lauf (SIGKILL, Neustart) liegen ließ
    local n d
    find "$BACKUP_ARCH_DIR" -maxdepth 1 -type d -name '.arbeit-probe.*' -exec rm -rf -- {} + 2>/dev/null || true
    command -v mysql >/dev/null 2>&1 || return 0
    for n in $( { bk_rt_sql -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'gn\\_rt\\_%'"; bk_rt_sql -e "SELECT user FROM mysql.user WHERE user LIKE 'gn\\_rt\\_%'"; } 2>/dev/null | sort -u ); do
        bk_rt_db_weg "$n" || echo "WARNUNG: Rest $n ließ sich nicht entfernen" >&2
    done
}
bk_rt_aufraeumen() {   # Wegwerf-Datenbank, -Benutzer und Arbeitsordner entfernen; ohne Ergebnis: „abgebrochen“
    if [ -n "$BK_RT_DB" ]; then bk_rt_db_weg "$BK_RT_DB" || echo "WARNUNG: Wegwerf-Datenbank $BK_RT_DB ließ sich nicht entfernen – der nächste Test räumt sie weg" >&2; fi
    case "$BK_RT_W" in "$BACKUP_ARCH_DIR"/.arbeit-probe.?*) rm -rf -- "$BK_RT_W" ;; esac
    BK_RT_DB=; BK_RT_W=
    [ "$BK_RT_FERTIG" = 1 ] || bk_rt_ende 2 "$BK_RT_NAME" "abgebrochen (Zeitgrenze oder Signal)" abgebrochen
}
bk_rt_warn() { BK_RT_WARN="${BK_RT_WARN:+$BK_RT_WARN; }$1"; }
bk_rt_gut() { BK_RT_OK="${BK_RT_OK:+$BK_RT_OK · }$1"; }
bk_rt_sqlite() {   # bk_rt_sqlite DATEI → 0 = integrity_check ok und mindestens eine Tabelle
    php -r '$d = new PDO("sqlite:" . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        exit($d->query("PRAGMA integrity_check")->fetchColumn() === "ok" && (int)$d->query("SELECT COUNT(*) FROM sqlite_master")->fetchColumn() > 0 ? 0 : 1);' -- "$1" >/dev/null 2>&1 </dev/null
}
bk_rt_client_ok() {   # Dump nur mit abgesichertem Client: Sandbox-Modus, und als „nobody“
    mysql --sandbox --binary-mode --local-infile=0 --version >/dev/null 2>&1 && command -v runuser >/dev/null 2>&1 && id -u nobody >/dev/null 2>&1
}
bk_rt_datenbank() {   # bk_rt_datenbank DUMP.gz → 1 = Dump unbrauchbar
    local dump=$1 pw err n users t c ende frei dd brauch
    gzip -t "$dump" 2>/dev/null || { echo "datenbank.sql.gz ist beschädigt"; return 1; }
    ende=$(gzip -dc "$dump" | tail -n 3 || true)
    grep -q -- '-- Dump completed' <<<"$ende" || { echo "Datenbank-Dump ist abgebrochen (Schlusszeile fehlt)"; return 1; }
    command -v mysql >/dev/null 2>&1 || { bk_rt_warn "Datenbank nicht eingespielt (mysql fehlt)"; return 0; }
    bk_rt_client_ok || { bk_rt_warn "Datenbank nicht eingespielt: der mysql-Client kennt keinen Sandbox-Modus (MariaDB ab 10.11.8) bzw. runuser/nobody fehlt"; return 0; }
    dd=$(bk_rt_sql -e 'SELECT @@datadir' 2>/dev/null) || { bk_rt_warn "Datenbank nicht eingespielt (kein Zugriff auf MariaDB)"; return 0; }
    brauch=$(( $(stat -c %s "$dump") * 12 / 1024 + 262144 )); frei=$(bk_rt_frei "$dd")
    if [[ "$frei" =~ ^[0-9]+$ ]] && [ "$frei" -lt "$brauch" ]; then bk_rt_warn "Datenbank nicht eingespielt: zu wenig Platz (frei $((frei / 1024)) MB, nötig $((brauch / 1024)) MB)"; return 0; fi
    BK_RT_DB=gn_rt_$(od -An -N5 -tx1 /dev/urandom | tr -d ' \n')
    pw=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
    printf 'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nCREATE USER `%s`@`localhost` IDENTIFIED BY '\''%s'\'';\nGRANT ALL PRIVILEGES ON `%s`.* TO `%s`@`localhost`;\n' \
        "$BK_RT_DB" "$BK_RT_DB" "$pw" "$BK_RT_DB" "$BK_RT_DB" | bk_rt_sql >/dev/null 2>&1 || { bk_rt_warn "Wegwerf-Datenbank ließ sich nicht anlegen"; return 0; }
    # DEFINER-Angaben brauchen Rechte, die der Wegwerf-Benutzer nicht hat. Passwort nur über die Umgebung, nie als Argument.
    if ! err=$( [ -z "$BK_RT_FD" ] || exec {BK_RT_FD}>&-   # ein verwaister Client (oder gzip/sed davor) hält die Test-Sperre nicht fest
        { gzip -dc "$dump" | sed -E 's/DEFINER=`[^`]*`@`[^`]*`//g' | (
            cd / && export MYSQL_PWD=$pw MYSQL_HISTFILE=/dev/null &&
            exec timeout --foreground -k 30 3600 runuser -u nobody -- mysql ${BACKUP_RT_SOCKET:+"--socket=$BACKUP_RT_SOCKET"} --protocol=socket --sandbox --binary-mode --local-infile=0 \
                -u"$BK_RT_DB" --default-character-set=utf8mb4 "$BK_RT_DB" ); } 2>&1 ); then
        if grep -qE 'ERROR (1227|1419) |log_bin_trust_function_creators|TRIGGER command denied' <<<"$err"; then
            bk_rt_warn "Datenbank nicht vollständig prüfbar: Trigger/Funktionen brauchen Rechte, die der Wegwerf-Benutzer nicht hat (Binärprotokoll)"; return 0
        fi
        echo "Datenbank-Dump ließ sich nicht einspielen: $(tail -n 1 <<<"$err" | cut -c1-160)"; return 1
    fi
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
    # Namen mit Steuerzeichen erscheinen maskiert (\…) und bleiben außen vor – sie können so keine Zeilen vortäuschen
    tar --numeric-owner --quoting-style=escape -tvzf "$arch" 2>/dev/null \
        | sed -nE 's/^-[^ ]+ +[0-9]+\/[0-9]+ +([0-9]+) [0-9-]+ [0-9:]+ (.+)$/\1\t\2/p' | grep -vF '\' | grep -vE $'\t(/|(.*/)?\\.\\.(/|$))' > "$ziel.liste" || true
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
bk_rt_kern() {   # 0 = dieser Teil wird ganz geprüft (alle übrigen Teil-Archive nur mit gzip -t)
    case "${1#./}" in einstellungen.tar.gz|webseite-data.tar.gz|datenbank.sql.gz|datenbank-sqlite|datenbank-sqlite/*) return 0 ;; esac
    return 1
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
        if bk_rt_kern "${f##*/}"; then tar -tzf "$f" >/dev/null 2>&1 || { echo "${f##*/} ist beschädigt"; return 1; }
        else gzip -t "$f" 2>/dev/null || { echo "${f##*/} ist beschädigt"; return 1; }; fi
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
    rest=$(find "$a" -maxdepth 1 -mindepth 1 ! -name 'einstellungen.tar.gz' ! -name 'webseite-data.tar.gz' ! -name 'datenbank.sql.gz' ! -name 'datenbank-sqlite' ! -name '.*' -printf '%f ' 2>/dev/null)
    [ -z "$rest" ] || bk_rt_gut "Dienste-Sicherungen nur gzip-geprüft bzw. ungeprüft: ${rest% }"
}
bk_rt_auspacken() {   # bk_rt_auspacken ARCHIV.tar → nur die Kern-Teile nach $BK_RT_W/a; Dienst-Archive nur durch gzip -t leiten (kein Platzbedarf)
    local f=$1 m
    mkdir "$BK_RT_W/a" || return 1
    tar -tf "$f" > "$BK_RT_W/namen" 2>/dev/null || return 1
    : > "$BK_RT_W/kern"
    while IFS= read -r m; do
        if bk_rt_kern "$m"; then printf '%s\n' "$m" >> "$BK_RT_W/kern"
        elif [[ "$m" == *.tar.gz ]]; then tar -xOf "$f" --no-wildcards -- "$m" 2>/dev/null | gzip -t 2>/dev/null || { echo "${m#./} ist beschädigt" > "$BK_RT_W/grund"; return 1; }
        fi
    done < "$BK_RT_W/namen"
    [ -s "$BK_RT_W/kern" ] || return 0
    tar -xf "$f" -C "$BK_RT_W/a" --no-same-owner --no-same-permissions --no-recursion --verbatim-files-from --no-wildcards -T "$BK_RT_W/kern" 2>/dev/null
}
bk_test_lauf() {   # bk_test_lauf DATEI-ODER-LEER TEILE-ODER-LEER → läuft in einer Subshell (Aufräumen per trap)
    local f=$1 teile=$2 name=$BK_RT_NAME kern=0 brauch frei list names why x
    trap bk_rt_aufraeumen EXIT; trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM
    renice -n 19 -p "$BASHPID" >/dev/null 2>&1 || true; ionice -c3 -p "$BASHPID" >/dev/null 2>&1 || true
    mkdir -p "$BACKUP_ARCH_DIR"
    # Platz nur für das, was wirklich entpackt wird: Dump, Einstellungen, SQLite-Kopie und die Stichprobe – keine Dienst-Archive
    if [ -n "$teile" ]; then
        for x in datenbank.sql.gz webseite-data.tar.gz datenbank-sqlite; do [ -e "$teile/$x" ] && kern=$(( kern + $(du -sk "$teile/$x" | cut -f1) )); done
    elif list=$(tar -tvf "$f" 2>/dev/null); then
        kern=$(awk '{ n = $NF; sub(/^\.\//, "", n) } n ~ /^(einstellungen\.tar\.gz|webseite-data\.tar\.gz|datenbank\.sql\.gz)$|^datenbank-sqlite\// { s += $3 } END { printf "%d", s / 1024 }' <<<"$list")
    fi
    brauch=$(( kern * 2 + 262144 )); frei=$(bk_rt_frei "$BACKUP_ARCH_DIR")
    if [[ "$frei" =~ ^[0-9]+$ ]] && [ "$frei" -lt "$brauch" ]; then
        bk_rt_ende 2 "$name" "übersprungen: zu wenig freier Platz (frei $((frei / 1024)) MB, nötig $((brauch / 1024)) MB)" uebersprungen
        cloud_err "Rückspiel-Test übersprungen: zu wenig freier Platz (frei $((frei / 1024)) MB, nötig $((brauch / 1024)) MB)."; exit 2
    fi
    BK_RT_FERTIG=0; bk_rt_write 2 "$name" "läuft …" laeuft
    BK_RT_W=$(mktemp -d -p "$BACKUP_ARCH_DIR" .arbeit-probe.XXXXXX) || die "Arbeitsordner ließ sich nicht anlegen."
    if [ -z "$teile" ]; then
        # nur normale Dateien und Ordner mit harmlosen Namen (keine Links, keine absoluten Pfade, kein „..“)
        if ! list=$(tar -tvf "$f" 2>/dev/null) || [ -z "$list" ]; then why="Archiv nicht lesbar"
        elif grep -qvE '^[-d]' <<<"$list" || { names=$(tar -tf "$f" 2>/dev/null); grep -qE '^/|(^|/)\.\.(/|$)' <<<"$names"; }; then why="Archiv enthält Links oder unzulässige Pfade"
        elif ! bk_rt_auspacken "$f"; then why=$(cat "$BK_RT_W/grund" 2>/dev/null); why=${why:-Archiv ließ sich nicht vollständig entpacken}
        else why=; fi
        [ -z "$why" ] || { bk_rt_ende 1 "$name" "$why"; cloud_err "$why: $name"; exit 1; }
        teile=$BK_RT_W/a
    fi
    # Grund bzw. Zwischenstand über eine Datei: bk_rt_pruefen muss in dieser Shell laufen (Wegwerf-Datenbank wird per trap entfernt)
    if ! bk_rt_pruefen "$teile" > "$BK_RT_W/grund"; then
        why=$(head -n 1 "$BK_RT_W/grund"); why=${why:-Prüfung fehlgeschlagen}
        bk_rt_ende 1 "$name" "$why"; cloud_err "Rückspiel-Test fehlgeschlagen: $why"; exit 1
    fi
    if [ -n "$BK_RT_WARN" ]; then bk_rt_ende 2 "$name" "$BK_RT_WARN – $BK_RT_OK"; cloud_err "WARNUNG: $BK_RT_WARN"; cloud_say "  geprüft: $BK_RT_OK"; exit 2; fi
    bk_rt_ende 0 "$name" "ok: $BK_RT_OK"; cloud_say "✔ Rückspiel-Test ok: $BK_RT_OK"; exit 0
}
bk_test() {   # → 0 ok, 1 unbrauchbar, 2 Warnung/nicht prüfbar
    local a f='' teile='' monat=0 name='' hdr rc=0 lockfd=
    BK_RT_W=; BK_RT_DB=; BK_RT_WARN=; BK_RT_OK=; BK_RT_FD=; BK_RT_FERTIG=1
    for a in "${ARGS[@]:1}"; do case "$a" in
        --teile=*) teile=${a#*=} ;; --name=*) name=${a#*=} ;; --monatlich) monat=1 ;; --yes|-y) ;;
        -*) die "Aufruf: ghostnode backup test [DATEI]" ;; *) f=$a ;; esac; done
    if [ "$monat" = 1 ]; then BK_RT_ZIEL=$BACKUP_RT_STATUS; bk_rt_faellig || return 0; else BK_RT_ZIEL=$BACKUP_RT_HAND; fi
    if command -v flock >/dev/null 2>&1; then
        exec {lockfd}> "$BACKUP_RT_LOCK" || die "Sperre $BACKUP_RT_LOCK nicht nutzbar."
        flock -n "$lockfd" || { cloud_say "Ein Rückspiel-Test läuft schon – nichts getan."; return 0; }
        BK_RT_FD=$lockfd
    fi
    bk_rt_reste
    if [ -n "$teile" ]; then
        [ -d "$teile" ] || die "Ordner mit Teilen nicht gefunden: $teile"
        [[ "$name" =~ ^ghostnode-[A-Za-z0-9_.-]{1,80}\.tar(\.age)?$ ]] || name=
        cloud_say "Rückspiel-Test der Teile des laufenden Backups …"
    else
        if [ -z "$f" ]; then
            f=$(find "$BACKUP_ARCH_DIR" -maxdepth 1 -type f \( -name 'ghostnode-*.tar.age' -o -name 'ghostnode-*.tar' \) -printf '%T@ %p\n' 2>/dev/null | sort -k1,1nr | head -n 1 | cut -d' ' -f2- || true)
            [ -n "$f" ] || { cloud_err "Kein Backup in $BACKUP_ARCH_DIR – zuerst: ghostnode backup"; bk_rt_write 1 "" "kein Backup gefunden"; bk_rt_frei_sperre; return 1; }
        fi
        [ -f "$f" ] && [ ! -L "$f" ] || die "Keine normale Datei: $f"
        name=${f##*/}
        hdr=$(head -c 22 "$f" | tr -d '\000')
        if [ "$hdr" = "age-encryption.org/v1" ]; then
            cloud_say "$name ist verschlüsselt. Der private Schlüssel liegt nie auf dem Server – der Inhalt lässt sich hier nicht prüfen."
            cloud_say "  Das tägliche Backup prüft seine Teile einmal im Monat vor dem Verschlüsseln (letzter Stand: ghostnode backup test status)."
            cloud_say "  Die Datei selbst testen: am eigenen Rechner „age -d -i ghostnode-backup.key $name > probe.tar“, probe.tar hochladen,"
            cloud_say "  dann „ghostnode backup test /root/probe.tar“ und die Datei danach löschen (sie enthält Daten und Geheimnisse im Klartext)."
            bk_rt_frei_sperre; return 2
        fi
        cloud_say "Rückspiel-Test von $name …"
    fi
    BK_RT_NAME=$name
    ( bk_test_lauf "$f" "$teile" ) || rc=$?
    bk_rt_frei_sperre
    return "$rc"
}
bk_rt_frei_sperre() { [ -z "$BK_RT_FD" ] || exec {BK_RT_FD}>&-; BK_RT_FD=; }
bk_rt_status() {
    local z t rc msg st out=1 gefunden=0
    for z in "$BACKUP_RT_STATUS" "$BACKUP_RT_HAND"; do
        [ -r "$z" ] || continue
        t=$(bk_rt_feld "$z" time); rc=$(bk_rt_feld "$z" rc); msg=$(sed -n 's/^msg=//p' "$z"); st=$(bk_rt_feld "$z" state)
        echo "$([ "$z" = "$BACKUP_RT_STATUS" ] && echo "Monatlicher Rückspiel-Test" || echo "Letzter Test von Hand"): $(date -d "@${t:-0}" '+%d.%m.%Y %H:%M' 2>/dev/null) – $msg$([ "$st" = laeuft ] && echo ' (läuft noch oder wurde hart beendet)')"
        [ "$gefunden" = 1 ] || { out=${rc:-1}; gefunden=1; }
    done
    [ "$gefunden" = 1 ] || { echo "Noch kein Rückspiel-Test – ghostnode backup test"; return 0; }
    return "$out"
}

# ---- Lösch-Protokoll (O-16): eine Rückspielung darf gelöschte Konten nicht zurückbringen
# Die Webseite notiert je Löschung Konto-Nummer und Zeitpunkte (data/loeschprotokoll). Hier liegt eine zweite Kopie außerhalb der Webseite,
# die eine Rückspielung von data/ und Datenbank überlebt. Frist (rechnet die Webseite): längste Server-/Cloud-Aufbewahrung + eigene
# Backups der Webseite + 7 Tage, mindestens 100 Tage.
BACKUP_LP_FILE=/var/lib/ghostnode/loeschprotokoll.tsv
BACKUP_LP_MIN=100
bk_lp_tage() {   # längste Aufbewahrung auf Server bzw. in der Cloud (Tage)
    local t v f
    bk_conf_load; t=$BACKUP_KEEP_DAYS
    for f in "$CONF_DIR"/cloud.d/*.conf; do
        [ -r "$f" ] || continue
        for v in $(sed -n "s/^CLOUD_KEEP='\([0-9]\{1,4\}\)'\$/\1/p; s/^CLOUD_LOCK_DAYS='\([0-9]\{1,4\}\)'\$/\1/p" "$f"); do [ $((10#$v)) -le "$t" ] || t=$((10#$v)); done
    done
    echo "$t"
}
bk_lp_php() { ( cd / && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/loeschprotokoll.php" "$@" ); }
bk_lp_da() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/loeschprotokoll.php" ]; }
bk_lp_abgleich() {   # Webseite ↔ Kopie (root liest und schreibt nie selbst im Web-Ordner); die Kopie verliert nie einen gültigen Eintrag
    bk_lp_da || return 0
    local d tmp tage grenze z zeit rc=0 php_rc=0
    local muster=$'^[1-9][0-9]{0,9}\t[0-9]{9,12}\t[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
    d=$(dirname "$BACKUP_LP_FILE"); mkdir -p "$d"
    [ -f "$BACKUP_LP_FILE" ] || ( umask 077; : > "$BACKUP_LP_FILE" )
    tage=$(bk_lp_tage)
    tmp=$(mktemp "$BACKUP_LP_FILE.XXXXXX") || return 1
    bk_lp_php abgleich "--tage=$tage" < "$BACKUP_LP_FILE" > "$tmp" || php_rc=$?
    rc=$php_rc
    [ "$tage" -ge "$BACKUP_LP_MIN" ] || tage=$BACKUP_LP_MIN
    grenze=$(( $(date +%s) - tage * 86400 ))
    while IFS= read -r z; do
        [[ "$z" =~ $muster ]] || continue
        zeit=$(cut -f2 <<<"$z")
        # Abgelaufenes darf nur verschwinden, wenn die Webseite sauber geantwortet hat (sie kennt die genaue Frist)
        if [ "$php_rc" = 0 ] && [ "$((10#$zeit))" -lt "$grenze" ]; then continue; fi
        grep -qxF -- "$z" "$tmp" || { printf '%s\n' "$z" >> "$tmp"; rc=1; }
    done < "$BACKUP_LP_FILE"
    # alte und neue Einträge zusammen: weder ein fehlender alter noch ein neuer geht verloren
    { grep -aE "$muster" "$tmp" || true; } | sort -u > "$tmp.neu" || { rm -f "$tmp" "$tmp.neu"; return 1; }
    rm -f "$tmp"; chmod 600 "$tmp.neu"; mv -f "$tmp.neu" "$BACKUP_LP_FILE" || return 1
    return "$rc"
}
bk_nachloeschen() {   # nach JEDER Rückspielung: wieder aufgetauchte Konten erneut löschen (auch wenn data/ die Einträge nicht mehr hat)
    if declare -F kdl_rueckspielung >/dev/null; then kdl_rueckspielung || true; fi   # Freigabe der Dienste-Löschung gilt nie über eine Rückspielung hinweg
    bk_lp_da || { cloud_say "Kein Lösch-Protokoll auf diesem Server (keine Webseite oder älterer Stand)."; return 0; }
    local rc=0
    bk_lp_abgleich || { cloud_err "Lösch-Protokoll ließ sich nicht vollständig abgleichen (data/loeschprotokoll beschreibbar?) – die Kopie bleibt erhalten."; rc=1; }
    if [ -r "$BACKUP_LP_FILE" ]; then bk_lp_php anwenden < "$BACKUP_LP_FILE" || rc=1; else bk_lp_php anwenden </dev/null || rc=1; fi
    return "$rc"
}
# <<< gn-backupcfg
