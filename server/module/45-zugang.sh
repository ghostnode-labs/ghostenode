# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-zugang: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-zugang (Notzugang: gespeicherte Zugänge aller Dienste anzeigen – Tests: tools/tests/zugang_root_test.sh)
# Nur root, nur im Terminal, nur in einer SSH-Sitzung, und nur wenn der SSH-Server KEINE Passwörter annimmt (nur Schlüssel) –
# dieselbe Prüfung wie „update ohne Signatur“ (ssh_key_only_session). Jede Anzeige landet im Systemprotokoll (ohne Geheimnis).
zug_file_ok() { [ -f "$1" ] && [ -s "$1" ]; }
zug_items() {   # NAME|Beschreibung – nur, was es auf diesem Server gibt
    [ -n "${DB_PASS:-}" ] && [ "${DB_ENGINE:-}" = mariadb ] && echo "webseite-db|Datenbank der Webseite (MariaDB, $DB_NAME)"
    want web 2>/dev/null && echo "webseite|Anmeldung an der Webseite (Notfall: Sperre lösen, Passwort, Zwei-Faktor → ghostnode login)"
    zug_file_ok "${MCOW_ADMIN_FILE:-/nonexistent}" && echo "mailcow|Mailcow-Verwaltung (admin)"
    zug_file_ok "${MSTDN_ADMIN_FILE:-/nonexistent}" && echo "mastodon|Mastodon-Besitzerkonto"
    zug_file_ok "${PEL_ADMIN_FILE:-/nonexistent}" && echo "pelican|Gameserver-Panel (erstes Admin-Konto)"
    { [ -f "${SYL_SECRETS:-/nonexistent}" ] && [ -f "${SYL_CONF:-/nonexistent}" ]; } && echo "sylvan|Sylvan-Club-Forum: Datenbank (für WoltLab)"
    [ -n "${MUMBLE_SUPW:-}" ] && echo "mumble|Mumble-SuperUser"
    [ -n "${FTP_PASS:-}" ] && want ftp 2>/dev/null && echo "ftp|Poster-FTPS"
    command -v mysql >/dev/null && { local u; u=$(zug_dbr_until); echo "datenbank|Datenbank-Root für ${ZUG_DBR_MIN} Minuten (neues Passwort, löscht sich selbst)${u:+ – AKTIV bis $(date -d "@$u" '+%H:%M')}"; }
    zug_file_ok "${CRED:-/nonexistent}" && echo "alle|Übersicht aller erzeugten Zugänge ($CRED)"
    return 0
}
zug_gate() {   # → 0 erlaubt; sonst Grund in ZUG_WHY (nicht per $(…) aufrufen: dort ist stdout kein Terminal)
    ZUG_WHY=""
    [ "$(id -u)" = 0 ] || { ZUG_WHY="nur als root"; return 1; }
    [ -t 0 ] && [ -t 1 ] || { ZUG_WHY="nur direkt im Terminal (nie in Protokolle/Pipes)"; return 1; }
    ssh_key_only_session || { ZUG_WHY="nur in einer SSH-Sitzung, wenn der SSH-Server keine Passwörter annimmt (PasswordAuthentication no, KbdInteractiveAuthentication no) – Prüfen: sshd -T | grep -i authentication; einrichten: ghostnode sshkey"; return 1; }
    return 0
}
zug_show() {   # zug_show NAME
    local n=$1
    case "$n" in
        webseite-db) echo "  Datenbank der Webseite: MariaDB auf localhost, Datenbank $DB_NAME, Benutzer $DB_USER"; echo "  Passwort: $DB_PASS" ;;
        webseite) echo "  Die Webseite speichert keine Passwörter im Klartext. Notfall-Zugang:"; echo "    ghostnode login            (Sperre lösen, neues Passwort, Zwei-Faktor zurücksetzen)" ;;
        mailcow) sed 's/^/  /' "$MCOW_ADMIN_FILE" ;;
        mastodon) sed 's/^/  /' "$MSTDN_ADMIN_FILE" ;;
        pelican) sed 's/^/  /' "$PEL_ADMIN_FILE" ;;
        sylvan) syl_load; echo "  Sylvan Club – Datenbank: localhost, $SYL_DB_NAME, Benutzer $SYL_DB_USER"; echo "  Passwort: $SYL_DB_PASS" ;;
        mumble) echo "  Mumble ($VOICE_HOST:64738) – Benutzer SuperUser"; echo "  Passwort: $MUMBLE_SUPW" ;;
        ftp) echo "  Poster-FTPS: $DOMAIN, Port 21, explizites TLS, Benutzer $FTP_USER"; echo "  Passwort: $FTP_PASS" ;;
        alle) sed 's/^/  /' "$CRED" ;;
        datenbank) zug_dbr_on ;;
        *) return 1 ;;
    esac
}
# ---- Datenbank-Root auf Zeit: eigener MariaDB-Benutzer mit allen Rechten (ohne GRANT OPTION), nur localhost/127.0.0.1,
# Passwort nur einmal im Terminal. Abschalten nach ZUG_DBR_MIN Minuten über einen dauerhaften systemd-Timer (feste Uhrzeit,
# Persistent=true: auch nach einem Neustart), zusätzlich bei jedem „ghostnode update“/„zugang“, wenn die Zeit abgelaufen ist.
ZUG_DBR_USER=${ZUG_DBR_USER:-gn_notroot}
ZUG_DBR_MIN=${ZUG_DBR_MIN:-30}
ZUG_DBR_STATE=${ZUG_DBR_STATE:-/var/lib/ghostnode/db-notroot.until}
ZUG_DBR_UNIT_DIR=${ZUG_DBR_UNIT_DIR:-/etc/systemd/system}
zug_dbr_ok() { command -v mysql >/dev/null && mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1; }
zug_dbr_until() { [ -f "$ZUG_DBR_STATE" ] && sed -n 's/^\([0-9]\{9,11\}\)$/\1/p' "$ZUG_DBR_STATE" | head -1; }
zug_dbr_off() {   # zug_dbr_off [Grund] – Sitzungen beenden, Benutzer löschen, Timer weg (ohne Sperre: Abschalten ist immer erlaubt)
    local id
    if zug_dbr_ok; then
        for id in $(mysql --protocol=socket -uroot -N -e "SELECT ID FROM information_schema.PROCESSLIST WHERE USER='$ZUG_DBR_USER'" 2>/dev/null); do
            [[ "$id" =~ ^[0-9]+$ ]] && mysql --protocol=socket -uroot -e "KILL CONNECTION $id" >/dev/null 2>&1
        done
        mysql --protocol=socket -uroot -e "DROP USER IF EXISTS '$ZUG_DBR_USER'@'localhost', '$ZUG_DBR_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" >/dev/null 2>&1 \
            || { warn "Datenbank-Root „$ZUG_DBR_USER“ ließ sich nicht löschen – von Hand: mysql -e \"DROP USER '$ZUG_DBR_USER'@'localhost', '$ZUG_DBR_USER'@'127.0.0.1'\""; return 1; }
    fi
    rm -f "$ZUG_DBR_STATE"
    if [ -f "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.timer" ]; then
        systemctl disable --now ghostnode-db-notroot-off.timer >/dev/null 2>&1 || true
        rm -f "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.timer" "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.service"
        systemctl daemon-reload >/dev/null 2>&1 || true
    fi
    command -v logger >/dev/null && logger -t ghostnode -p auth.notice "Datenbank-Root „$ZUG_DBR_USER“ abgeschaltet (${1:-von Hand})" 2>/dev/null || true
    ok "Datenbank-Root „$ZUG_DBR_USER“ abgeschaltet (${1:-von Hand}) – Sitzungen beendet"
}
zug_dbr_cleanup() {   # abgelaufen? → abschalten (update, zugang, Timer)
    local u; u=$(zug_dbr_until)
    [ -n "$u" ] && [ "$(date +%s)" -ge "$u" ] && zug_dbr_off "Zeit abgelaufen"
    return 0
}
zug_dbr_on() {   # nur hinter zug_gate aufrufen
    zug_dbr_ok || die "MariaDB als root über den Socket nicht erreichbar."
    local pw until when self
    pw=$(rand 32); [[ "$pw" =~ ^[A-Za-z0-9]{32}$ ]] || die "Zufallspasswort fehlerhaft."
    until=$(( $(date +%s) + ZUG_DBR_MIN * 60 )); when=$(date -u -d "@$until" '+%Y-%m-%d %H:%M:%S UTC')
    self=$(readlink -f "$0" 2>/dev/null || echo /usr/local/sbin/ghostnode)
    # erst den Abschalt-Timer, dann den Benutzer – fehlt der Timer, gibt es keinen Benutzer
    install -d -m 0755 "$ZUG_DBR_UNIT_DIR" "$(dirname "$ZUG_DBR_STATE")"
    printf '%s\n' "[Unit]" "Description=GhostNode: Datenbank-Root auf Zeit abschalten" "[Service]" "Type=oneshot" "ExecStart=$self zugang datenbank aus --zeit" > "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.service"
    printf '%s\n' "[Unit]" "Description=GhostNode: Datenbank-Root auf Zeit abschalten ($when)" "[Timer]" "OnCalendar=$when" "Persistent=true" "AccuracySec=15s" "[Install]" "WantedBy=timers.target" > "$ZUG_DBR_UNIT_DIR/ghostnode-db-notroot-off.timer"
    systemctl daemon-reload && systemctl enable --now ghostnode-db-notroot-off.timer >/dev/null 2>&1 || { rm -f "$ZUG_DBR_UNIT_DIR"/ghostnode-db-notroot-off.*; die "Abschalt-Timer ließ sich nicht einrichten – kein Datenbank-Root angelegt."; }
    printf '%s\n' "$until" > "$ZUG_DBR_STATE"; chmod 600 "$ZUG_DBR_STATE"
    mysql --protocol=socket -uroot <<SQL >/dev/null 2>&1 || { zug_dbr_off "Fehler beim Anlegen"; die "Datenbank-Root ließ sich nicht anlegen."; }
DROP USER IF EXISTS '$ZUG_DBR_USER'@'localhost', '$ZUG_DBR_USER'@'127.0.0.1';
CREATE USER '$ZUG_DBR_USER'@'localhost' IDENTIFIED BY '$pw' WITH MAX_USER_CONNECTIONS 5;
CREATE USER '$ZUG_DBR_USER'@'127.0.0.1' IDENTIFIED BY '$pw' WITH MAX_USER_CONNECTIONS 5;
GRANT ALL PRIVILEGES ON *.* TO '$ZUG_DBR_USER'@'localhost';
GRANT ALL PRIVILEGES ON *.* TO '$ZUG_DBR_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    echo "  Datenbank-Root für $ZUG_DBR_MIN Minuten – gilt bis $(date -d "@$until" '+%H:%M') Uhr, danach gelöscht (laufende Sitzungen werden beendet)"
    echo "    Benutzer: $ZUG_DBR_USER   (alle Rechte, nur localhost / 127.0.0.1, höchstens 5 Verbindungen)"
    echo "    Passwort: $pw"
    echo "    Auf dem Server:   mysql -u $ZUG_DBR_USER -p"
    echo "    Vom PC (HeidiSQL/DBeaver): SSH-Tunnel zu diesem Server, Ziel 127.0.0.1:3306"
    echo "    Früher abschalten: ghostnode zugang datenbank aus"
    pw=""
}
cmd_zugang() {   # ghostnode zugang [liste|NAME]
    local n=${ARGS[0]:-liste}
    [ "$n" = zugang ] && n=${ARGS[1]:-liste}
    zug_dbr_cleanup
    if [ "$n" = datenbank ] && { [ "${ARGS[1]:-}" = aus ] || [ "${ARGS[1]:-}" = off ]; }; then   # Abschalten: immer erlaubt (auch vom Timer)
        [ "$(id -u)" = 0 ] || die "nur als root"
        zug_dbr_off "$([[ " ${ARGS[*]} " == *" --zeit "* ]] && echo 'Zeit abgelaufen' || echo 'von Hand')"; return
    fi
    if [ "$n" = liste ] || [ "$n" = list ]; then
        echo "  Notzugang – vorhanden auf diesem Server (anzeigen: ghostnode zugang NAME):"
        zug_items | while IFS='|' read -r a b; do printf '    %-12s %s\n' "$a" "$b"; done
        zug_gate || echo "  Anzeige gesperrt: $ZUG_WHY"
        return 0
    fi
    zug_items | cut -d'|' -f1 | grep -x -- "$n" >/dev/null || die "Unbekannt oder hier nicht vorhanden: $n (Liste: ghostnode zugang)"
    zug_gate || die "Notzugang gesperrt: $ZUG_WHY"
    command -v logger >/dev/null && logger -t ghostnode -p auth.notice "Notzugang „$n“ angezeigt (root, SSH ${SSH_CONNECTION%% *})" 2>/dev/null || true
    zug_show "$n"
    echo "  (Angezeigt nur hier im Terminal; im Systemprotokoll steht nur, DASS „$n“ angezeigt wurde.)"
}
# <<< gn-zugang
