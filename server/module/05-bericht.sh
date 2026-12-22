# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-bericht: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-bericht (ghostnode bericht: Zustand ohne Geheimnisse zum Weitergeben)
cmd_bericht() {   # Zustand zum Weitergeben (z. B. an Claude) – ohne Passwörter, Tokens oder Schlüssel
    local mask='s/(pass(word)?|secret|token|key|supw)([^=:]*)[=:]["'"'"' ]*[^"'"'"' ,}]+/\1\3=***/Ig'
    echo "===== GhostNode-Bericht $(date '+%d.%m.%Y %H:%M') ====="
    echo "System:     $(. /etc/os-release; echo "$PRETTY_NAME") · $(uname -r) · $(nproc) Kerne · RAM $(free -h | awk '/^Mem/{print $3"/"$2}') · Platte $(df -h / | awk 'NR==2{print $3"/"$2" ("$5")"}')"
    echo "Rolle:      ${ROLE:-?} · Domain ${DOMAIN:-?} · Datenbank ${DB_ENGINE:-?} · Betrieb ${RUN_MODE:-?} · Auto-Update ${AUTO_UPDATE:-1}"
    echo "Installer:  $(git -C "$(dirname "$(readlink -f "$0")")/.." log -1 --format='%h %cd' --date=short 2>/dev/null || echo ?)"
    want web && echo "Webseite:   $(git -c safe.directory='*' -C "$WEB_DIR" log -1 --format='%h %cd' --date=short 2>/dev/null || echo ?) · DB-Treiber $(grep -o '"driver": *"[a-z]*"' "$WEB_DIR/data/config.php" 2>/dev/null | cut -d'"' -f4 || echo ?) · Präfix $(grep -o '"prefix": *"[A-Za-z0-9_]*"' "$WEB_DIR/data/config.php" 2>/dev/null | cut -d'"' -f4)"
    [ -f /opt/ghostnode/discord-bot/package.json ] && echo "Bot:        $(grep -o '"version": *"[^"]*"' /opt/ghostnode/discord-bot/package.json | cut -d'"' -f4)"
    echo "PHP:        $(php -r 'echo PHP_VERSION;' 2>/dev/null) · Node $(node -v 2>/dev/null) · nginx $(nginx -v 2>&1 | cut -d/ -f2) · MariaDB $(mysql -V 2>/dev/null | grep -o 'Distrib [0-9.]*\|from [0-9.]*' | head -1)"
    [ -f /var/lib/ghostnode/old-db-imported ] && echo "Alte MySQL: übernommen am $(cat /var/lib/ghostnode/old-db-imported) (kein Spiegel mehr)"
    if [ "$DB_ENGINE" = mariadb ] && want db; then
        local pre; pre=$(mariadb_prefix)
        echo "MariaDB:    $(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'" 2>/dev/null) Tabellen · Präfix ${pre:-–} · Konten: $(mysql --protocol=socket -uroot -N -e "SELECT GROUP_CONCAT(username SEPARATOR ', ') FROM \`$DB_NAME\`.\`${pre}users\`" 2>/dev/null)"
    fi
    echo; echo "--- Dienste"
    local u; for u in nginx apache2 "php$(php_ver 2>/dev/null)-fpm" mariadb ghostnode-live ghostnode-bot ghostnode-lavalink ghostnode-hr coturn mumble-server ghostnode-mumble-auth vsftpd cron fail2ban; do
        if [ -f "/lib/systemd/system/$u.service" ] || [ -f "/etc/systemd/system/$u.service" ] || [ -x "/etc/init.d/$u" ]; then printf '  %-22s %s\n' "$u" "$(is_active "$u" && echo läuft || echo AUS)"; fi
    done
    if mstdn_installed; then (mstdn_load; echo; echo "--- Mastodon"; echo "  https://$MSTDN_HOST · ${MSTDN_INSTALLED:-?} (fest $MSTDN_VERSION) · Registrierung $MSTDN_REG · SSO $MSTDN_SSO"
        mstdn_dc ps --format '{{.Service}} {{.State}}' 2>/dev/null | sed 's/^/  /'); fi
    if docs_installed; then (docs_load; echo; echo "--- GhostPad (CryptPad)"; echo "  https://$DOCS_HOST · ${DOCS_INSTALLED:-?} (fest $DOCS_VERSION) · SSO $DOCS_SSO · Office $DOCS_OFFICE · Dienst $(is_active "$DOCS_UNIT" && echo läuft || echo AUS)"); fi
    _cl_names=$(cloud_names 2>/dev/null || true)
    if [ -n "$_cl_names" ]; then (echo; echo "--- Cloud-Kopie (je Ziel)"
        while IFS= read -r _n; do cloud_use "$_n" && cloud_load && cloud_last || continue
            echo "  $_n: $([ "$CLOUD_ENABLED" = 1 ] && echo an || echo aus) · ${CLOUD_TYPE:-?} · $CLOUD_REMOTE:$CLOUD_DIR · behalten $CLOUD_KEEP$([ "${CLOUD_LOCK_DAYS:-0}" -gt 0 ] && echo " · Object Lock $CLOUD_LOCK_DAYS T") · letzter Lauf $(cloud_when "$CL_TIME") rc=${CL_RC:-–} · letzter Erfolg $(cloud_when "$CL_OK")${CL_COUNT:+ · $CL_COUNT Backups}${CL_TOTAL:+ · $(cloud_size "$CL_TOTAL")}$([ "$CL_CLIENT" = standard ] && echo " · ⚠ Standard-client_id")"
        done <<<"$_cl_names"); fi
    if fd_enabled; then echo; echo "--- F-Droid-Paketquelle"; echo "  https://$DOMAIN/fdroid/repo · $(grep -oE '"updated":[0-9]+' "$(fd_web_dir)/status.json" 2>/dev/null | cut -d: -f2 | xargs -r -I{} date -d @{} '+%d.%m. %H:%M' || true) · $(ls "$FD_WORK"/repo/*.apk 2>/dev/null | wc -l) APKs"; fi
    if declare -F bk_crypt_check >/dev/null; then echo; echo "--- Backup-Verschlüsselung"; bk_crypt_check 2>&1 | sed 's/^/  /'; fi
    echo; echo "--- Geplante Aufgaben"; for u in /var/lib/ghostnode/cron-*.status; do [ -f "$u" ] && { read -r t rc < "$u"; printf '  %-22s %s rc=%s\n' "$(basename "$u" .status | cut -c6-)" "$(date -d "@$t" '+%d.%m. %H:%M')" "$rc"; }; done
    echo; echo "--- Letzte Fehler Webseite (apache)"; tail -n 12 /var/log/apache2/ghostnode-error.log 2>/dev/null | cut -c1-300 | sed -E "$mask" | sed 's/^/  /'
    echo; echo "--- Letzte Fehler PHP-FPM"; tail -n 8 /var/log/php*-fpm.log 2>/dev/null | cut -c1-300 | sed -E "$mask" | sed 's/^/  /'
    for u in ghostnode-bot ghostnode-hr ghostnode-live ghostnode-mumble-auth; do echo; echo "--- $u (letzte Zeilen)"; journalctl -u "$u" -n 6 --no-pager -o cat 2>/dev/null | cut -c1-240 | sed -E "$mask" | sed 's/^/  /'; done
    echo; echo "--- Cron-Protokoll"; tail -n 10 /var/log/ghostnode-cron.log 2>/dev/null | sed 's/^/  /'
    echo "===== Ende (enthält keine Passwörter/Schlüssel) ====="
}
# <<< gn-bericht
