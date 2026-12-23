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
# <<< gn-backupcfg
