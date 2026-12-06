# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-db: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-db (Datenbank: MariaDB/SQLite, data/config.php, Benutzer, alte MySQL übernehmen – Tests: tools/tests/basis_root_test.sh)
write_db_cfg() {   # write_db_cfg PRÄFIX – data/config.php auf die lokale MariaDB
    local cfg="$WEB_DIR/data/config.php" j
    j=$(DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" PRE="$1" php -r 'echo json_encode(["driver"=>"mysql","host"=>"localhost","port"=>3306,"name"=>getenv("DB_NAME"),"user"=>getenv("DB_USER"),"pass"=>getenv("DB_PASS"),"prefix"=>getenv("PRE"),"socket"=>"/run/mysqld/mysqld.sock"], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);')
    install -d -o "$APP_USER" -g "$APP_USER" "$WEB_DIR/data"
    printf '<?php http_response_code(404); exit; ?>\n%s' "$j" > "$cfg"
    chown "$APP_USER:$APP_USER" "$cfg"; chmod 600 "$cfg"
}
mariadb_prefix() {   # Präfix der GhostNode-Tabellen in der MariaDB (z. B. gn_) – dort, wo roles, users und settings zusammen liegen
    mysql --protocol=socket -uroot -N -e "SELECT LEFT(r.table_name, LENGTH(r.table_name) - 5) FROM information_schema.tables r
        JOIN information_schema.tables u ON u.table_schema = r.table_schema AND u.table_name = CONCAT(LEFT(r.table_name, LENGTH(r.table_name) - 5), 'users')
        JOIN information_schema.tables s ON s.table_schema = r.table_schema AND s.table_name = CONCAT(LEFT(r.table_name, LENGTH(r.table_name) - 5), 'settings')
        WHERE r.table_schema = '$DB_NAME' AND r.table_name LIKE '%roles' ORDER BY LENGTH(r.table_name) LIMIT 1" 2>/dev/null || true
}
cmd_usedb() {   # Webseite auf die lokale MariaDB umschalten (z. B. nach Übernahme der alten MySQL)
    step "Webseite auf MariaDB umschalten"
    want web && [ "$DB_ENGINE" = mariadb ] || die "Nur mit Rolle „alles“ und MariaDB."
    local pre n cfg="$WEB_DIR/data/config.php"
    pre=$(mariadb_prefix)
    n=$(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'" 2>/dev/null || echo 0)
    [ "${n:-0}" -gt 0 ] && [ -n "$pre$(mysql --protocol=socket -uroot -N -e "SHOW TABLES IN \`$DB_NAME\` LIKE 'users'" 2>/dev/null)" ] || die "In MariaDB „$DB_NAME“ liegt noch keine GhostNode-Datenbank – zuerst: $0 olddb"
    ok "MariaDB „$DB_NAME“: $n Tabellen, Präfix „${pre:-–}“"
    echo "  Konten dort:"; mysql --protocol=socket -uroot -N -e "SELECT CONCAT('    ', username, IF(last_login IS NULL, '', CONCAT('  (zuletzt ', last_login, ')'))) FROM \`$DB_NAME\`.\`${pre}users\` ORDER BY username" 2>/dev/null | head -20
    if [ -f "$cfg" ] && grep -q '"driver": *"mysql"' "$cfg" && grep -q "\"prefix\": *\"$pre\"" "$cfg"; then ok "Webseite nutzt MariaDB bereits"; return 0; fi
    if [ "$YES" != 1 ] && [ -t 0 ]; then read -r -p "  Webseite jetzt auf diese Daten umschalten? (SQLite-Stand wird gesichert) [j/N] " a; [[ "$a" =~ ^[jJyY] ]] || { warn "abgebrochen"; return 0; }; fi
    [ -f "$cfg" ] && cp -a "$cfg" "$cfg.vor-umschalten-$(date +%Y%m%d-%H%M%S)"
    write_db_cfg "$pre"
    svc reload "php$(php_ver)-fpm" 2>/dev/null || true
    ok "Webseite nutzt jetzt MariaDB (Präfix „$pre“) – alte Einstellung gesichert als data/config.php.vor-umschalten-…"
    echo "  Anmelden mit deinem alten Konto (Passwort vergessen? $0 login passwort BENUTZER)"
}
sqlite_users() {   # Anzahl Benutzer in den SQLite-Dateien der Webseite (0 = leer/frisch)
    php -r '$n = 0; foreach (glob($argv[1] . "/data/{,db/}*.{sqlite,db}", GLOB_BRACE) ?: [] as $f) { try { $p = new PDO("sqlite:" . $f); $n += (int)$p->query("SELECT COUNT(*) FROM users")->fetchColumn(); } catch (Throwable $e) {} } echo $n;' "$WEB_DIR" 2>/dev/null || echo 0
}
setup_db() {
    step "Datenbank ($DB_ENGINE)"
    local cfg="$WEB_DIR/data/config.php"
    if [ "$DB_ENGINE" = sqlite ]; then
        [ -f "$cfg" ] || ok "SQLite – nichts einzurichten (Datei liegt in data/)"
        return
    fi
    local dbsvc=mariadb
    if dpkg -l 'mysql-server*' 2>/dev/null | grep -q '^ii'; then
        dbsvc=mysql; ok "vorhandene MySQL wird mitbenutzt (z. B. vom Pterodactyl-Panel) – nur eigene Datenbank + Benutzer"
    else apt-get install -y -qq mariadb-server >/dev/null; fi
    svc enable "$dbsvc"
    for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
    mysql --protocol=socket -uroot <<EOF
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    # Zugang für die Webseite – gleiches Format wie Admin → Datenbank (data/config.php)
    if [ -f "$cfg" ] && ! grep -q '"driver": *"mysql"' "$cfg"; then
        # SQLite-Einstellung vorhanden (z. B. weil die Seite vor der Datenbank aufgerufen wurde): umstellen, wenn dort noch nichts
        # Wichtiges liegt oder die alte MySQL übernommen wurde – sonst würde die Seite die MariaDB nie benutzen
        local n; n=$(sqlite_users)
        if [ -f /var/lib/ghostnode/old-db-imported ] || [ "$n" = 0 ]; then
            cp -a "$cfg" "$cfg.sqlite-$(date +%Y%m%d-%H%M%S)"; local p2; p2=$(mariadb_prefix); write_db_cfg "${p2:-gn_}"
            ok "Webseite von SQLite auf MariaDB umgestellt$([ "$n" != 0 ] && echo " (SQLite hatte $n Benutzer – MariaDB mit der übernommenen alten MySQL ist maßgeblich)")"
        else
            warn "data/config.php nutzt SQLite mit $n Benutzer(n) – nicht überschrieben. Zu MariaDB umziehen: Admin → Datenbank (Zugang steht in $CRED)."
        fi
    else
        local pre=gn_; [ -f "$cfg" ] && pre=$(grep -o '"prefix": *"[A-Za-z0-9_]*"' "$cfg" | sed -E 's/.*"([A-Za-z0-9_]*)"$/\1/')
        write_db_cfg "${pre:-gn_}"
    fi
    ok "MariaDB: Datenbank „$DB_NAME“, Benutzer „$DB_USER“ (nur lokal)"
}

# ---------------------------------------------------------------- alte MySQL: einmal übernehmen, danach als Backup-Ziel
old_db_cnf() {   # Zugang zur alten MySQL (nur root lesbar)
    umask 077
    printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword="%s"\ndefault-character-set=utf8mb4\n' "$OLD_DB_HOST" "${OLD_DB_PORT:-3306}" "$OLD_DB_USER" "${OLD_DB_PASS//\"/\\\"}" > "$CONF_DIR/old-db.cnf"
    chmod 600 "$CONF_DIR/old-db.cnf"; umask 022
}
setup_olddb() {
    [ -n "${OLD_DB_HOST:-}" ] && [ "$DB_ENGINE" = mariadb ] || return 0
    step "Alte MySQL ($OLD_DB_USER@$OLD_DB_HOST/$OLD_DB_NAME)"
    old_db_cnf
    local err
    if ! err=$(mysql --defaults-extra-file="$CONF_DIR/old-db.cnf" --connect-timeout=15 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()" "$OLD_DB_NAME" 2>&1); then
        warn "Alte MySQL nicht erreichbar: ${err##*: } – in Plesk beim Datenbank-Benutzer Fernzugriff erlauben (Host $(public_ip) oder beliebig), Port $OLD_DB_PORT beim alten Anbieter offen? Danach: $0 olddb"
        return 0
    fi
    ok "erreichbar – $err Tabellen"
    mkdir -p /var/lib/ghostnode
    if [ -f /var/lib/ghostnode/old-db-imported ]; then ok "schon übernommen am $(cat /var/lib/ghostnode/old-db-imported) – neu holen mit: $0 olddb --force"
    else
        ( MIG_DB_ONLY=1 MIG_FROM=$OLD_DB_HOST MIG_SRC_PORT=${OLD_DB_PORT:-3306} MIG_SRC_DB=$OLD_DB_NAME MIG_SRC_USER=$OLD_DB_USER MIG_SRC_PASS=$OLD_DB_PASS MIG_DB="" MIG_FILES=""; export MIG_SRC_PASS; cmd_migrate ) \
            && date '+%d.%m.%Y %H:%M' > /var/lib/ghostnode/old-db-imported \
            || { warn "Übernahme der alten MySQL fehlgeschlagen – vorheriger Stand ist wiederhergestellt. Erneut: $0 olddb"; return 0; }
        warn "Ohne die Schlüsseldateien aus Plesk (data/keys) lassen sich verschlüsselt gespeicherte Werte nicht lesen: im Admin „Mit Discord anmelden“ (Client-Secret) neu eintragen und das VRChat-Dienstkonto neu verbinden."
    fi
    [ "${OLD_DB_MIRROR:-0}" = 1 ] && ok "Alte MySQL ist ab jetzt Backup-Ziel: jede Nacht (03:17) wird die neue Datenbank dorthin gespiegelt" || ok "Alte MySQL bleibt unverändert (kein Spiegeln)"
}
# <<< gn-db
