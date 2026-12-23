#!/bin/bash
# SPDX-License-Identifier: AGPL-3.0-only
# erzeugt von ghostnode-root.sh (ghostnode push install) – GhostPush-Lauf als root, jede Minute (ghostnode-push-lauf.timer):
#   1. vorhandene Warnwege anbinden (nicht ersetzen): Ergebnis von Backup und Auto-Update (/var/lib/ghostnode/cron-*.status),
#      Dienste (2 Fehlschläge in Folge, „läuft wieder“ danach), Plattenfüllstand, Alter des letzten Backups, fail2ban nur als Sammelzahl
#   2. die Warteschlange der Webseite zustellen (php tools/ghostpush.php lauf)
# Gemeldet werden nur feste Arten (nie Protokollzeilen oder Geheimnisse). Nichts hier darf einen anderen Auftrag stören: Rückgabe immer 0.
WEB=${GNP_WEB:-@WEB_DIR@}
APP=${GNP_APP:-@APP_USER@}
ENVF=${GNP_ENV:-@PUSH_ENV@}
S=${GNP_STATE:-/var/lib/ghostnode-push}
CS=${GNP_CRON_STATE:-/var/lib/ghostnode}
BK=${GNP_BACKUP_DIR:-/var/backups/ghostnode}
UNITS=${GNP_UNITS:-"nginx:nginx apache2:webseite mariadb:datenbank ghostnode-bot:bot ghostnode-live:live ghostnode-hr:hyperate coturn:turn mumble-server:mumble"}
[ -f "$ENVF" ] && [ -f "$WEB/tools/ghostpush.php" ] || exit 0
mkdir -p "$S" 2>/dev/null || exit 0
chmod 700 "$S" 2>/dev/null

php_tool() { timeout 90 runuser -u "$APP" -- php "$WEB/tools/ghostpush.php" "$@" </dev/null >/dev/null 2>&1 || true; }
melden() {   # melden ART [KENNUNG] – nur feste Formen
    [[ "$1" =~ ^[a-z_]{2,20}$ && "${2:-}" =~ ^[a-z0-9_-]{0,32}$ ]] || return 0
    php_tool melden "$1" "${2:-}"
}
note() { [ -f "$S/$1" ] && cat "$S/$1" 2>/dev/null || true; }
keep() { printf '%s\n' "$2" > "$S/$1" 2>/dev/null || true; }

cron_result() {   # cron_result NAME ART – neues Ergebnis mit Fehlercode (75 = lief schon) einmal melden
    local t rc
    [ -f "$CS/cron-$1.status" ] || return 0
    read -r t rc < "$CS/cron-$1.status" || return 0
    [[ "$t" =~ ^[0-9]{1,12}$ && "$rc" =~ ^[0-9]{1,3}$ ]] || return 0
    [ "$(note "seen-$1")" != "$t" ] || return 0
    keep "seen-$1" "$t"
    [ "$rc" != 0 ] && [ "$rc" != 75 ] && melden "$2"
}
check_units() {
    local pair u name n
    for pair in $UNITS; do
        u=${pair%%:*}; name=${pair#*:}
        systemctl is-enabled --quiet "$u" 2>/dev/null || { rm -f "$S/down-$name" "$S/gemeldet-$name"; continue; }
        if systemctl is-active --quiet "$u" 2>/dev/null; then
            rm -f "$S/down-$name"
            if [ -f "$S/gemeldet-$name" ]; then rm -f "$S/gemeldet-$name"; melden dienst_ok "$name"; fi
        else
            n=$(note "down-$name"); [[ "$n" =~ ^[0-9]{1,6}$ ]] || n=0
            n=$((n + 1)); keep "down-$name" "$n"
            if [ "$n" -ge 2 ] && [ ! -f "$S/gemeldet-$name" ]; then keep "gemeldet-$name" 1; melden dienst_aus "$name"; fi
        fi
    done
}
check_disk() {   # Stufe 0 < 85 % ≤ 1 < 95 % ≤ 2; nur beim Ansteigen melden (je Platte)
    local mnt pct lvl old key
    while read -r pct mnt; do
        pct=${pct%\%}
        [[ "$pct" =~ ^[0-9]{1,3}$ ]] || continue
        lvl=0; [ "$pct" -ge 85 ] && lvl=1; [ "$pct" -ge 95 ] && lvl=2
        key="disk$(printf '%s' "$mnt" | tr -c 'A-Za-z0-9' '_')"
        old=$(note "$key"); [[ "$old" =~ ^[0-9]$ ]] || old=0
        keep "$key" "$lvl"
        if [ "$lvl" -gt "$old" ]; then
            if [ "$lvl" = 2 ]; then melden platte_kritisch; else melden platte_voll; fi
        fi
    done < <(df -P -x tmpfs -x devtmpfs -x overlay -x squashfs 2>/dev/null | awk 'NR > 1 && $1 ~ /^\// { print $5, $6 }')
}
check_backup_age() {   # letztes Archiv älter als 36 h → höchstens einmal am Tag
    local last now age
    [ -d "$BK" ] || return 0
    last=$(find "$BK" -maxdepth 1 -type f \( -name 'ghostnode-*.tar' -o -name 'ghostnode-*.tar.age' \) -printf '%T@\n' 2>/dev/null | sort -n | tail -n 1)
    [ -n "$last" ] || return 0
    now=$(date +%s); age=$((now - ${last%.*}))
    [ "$age" -gt 129600 ] || { rm -f "$S/backup-alt"; return 0; }
    [ "$(note backup-alt)" != "$(date +%F)" ] || return 0
    keep backup-alt "$(date +%F)"
    melden backup_alt
}
check_fail2ban() {   # nur die Summe aller Sperren – Anstieg um 20 oder mehr seit dem letzten Blick
    local jails j n total=0 old
    command -v fail2ban-client >/dev/null 2>&1 || return 0
    jails=$(fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p' | tr -d ',')
    for j in $jails; do
        [[ "$j" =~ ^[A-Za-z0-9_-]{1,40}$ ]] || continue
        n=$(fail2ban-client status "$j" 2>/dev/null | sed -n 's/.*Total banned:[[:space:]]*//p' | head -n 1)
        [[ "$n" =~ ^[0-9]{1,9}$ ]] && total=$((total + n))
    done
    old=$(note bans); keep bans "$total"
    [[ "$old" =~ ^[0-9]{1,12}$ ]] || return 0
    [ $((total - old)) -ge 20 ] && melden server_angriff
}

case "${1:-lauf}" in
    melden) melden "${2:-}" "${3:-}" ;;
    lauf)
        exec 9>"$S/lock" && flock -n 9 || exit 0
        cron_result backup backup_fehler
        cron_result update update_fehler
        check_units
        last=$(note last-slow); [[ "$last" =~ ^[0-9]{1,12}$ ]] || last=0
        if [ $(($(date +%s) - last)) -ge 300 ]; then
            keep last-slow "$(date +%s)"
            check_disk
            check_backup_age
            check_fail2ban
        fi
        php_tool lauf ;;
esac
exit 0
