# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-pelcmd: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-pelcmd (Gameserver-Panel Pelican, Teil 2: Theme, Docker, Wings, Node, Backup-Hook, install/remove/status, cmd_pelican)
# GhostNode-Look: eigenes Theme-Plugin server/themes/pelican-ghostnode-theme → $PEL_DIR/plugins/ghostnode-theme.
# Bewusst OHNE „p:plugin:install“: für Plugins der Kategorie „theme“ ruft das Panel dabei „yarn install && yarn build“ auf (kein Node/yarn
# auf dem Server → Installation scheitert). Unser Plugin braucht weder Build noch Composer-Pakete, Migrationen oder Datenbank – „aktiviert“
# ist nur der Eintrag meta.status in seiner plugin.json (so liest das Panel den Status, app/Models/Plugin.php). Vorgabe-Thema über
# FILAMENT_DEFAULT_THEME in der Panel-.env (nur, wenn dort kein anderes Thema gewählt ist). Startet das Panel danach nicht → Plugin wieder weg.
pel_theme_src() { echo "${PEL_THEME_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes/pelican-ghostnode-theme}"; }
pel_boot_ok() { local out; out=$(pel_php_boot 'echo PHP_EOL, "GNBOOT=ok", PHP_EOL;' 2>&1) || true; grep -q '^GNBOOT=ok' <<<"$out"; }
pel_env_get() { [ -f "$PEL_DIR/.env" ] && sed -n "s/^$1=//p" "$PEL_DIR/.env" | tail -1; return 0; }
pel_theme_off() {   # Plugin-Ordner weg, Vorgabe-Thema zurück auf „none“ (nur wenn es unseres war)
    local dst=$PEL_DIR/plugins/ghostnode-theme changed=0
    if [ -d "$dst" ]; then rm -rf "$dst"; changed=1; fi
    if [ "$(pel_env_get FILAMENT_DEFAULT_THEME)" = ghostnode-theme ]; then pel_env_set FILAMENT_DEFAULT_THEME none; changed=1; fi
    if [ "$changed" = 1 ]; then pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; fi
    return 0
}
pel_theme() {   # pel_theme an|aus → 0 ok/aktuell, 1 nicht eingespielt (Panel läuft dann ohne GhostNode-Look)
    local mode=${1:-an} src dst=$PEL_DIR/plugins/ghostnode-theme tmp def
    if [ "$mode" = aus ]; then pel_theme_off; ok "Panel: GhostNode-Look aus (Panel-eigenes Aussehen)"; return 0; fi
    src=$(pel_theme_src)
    if [ ! -f "$src/plugin.json" ] || [ ! -f "$src/src/GhostNodeThemePlugin.php" ]; then warn "GhostNode-Look für das Panel fehlt ($src) – übersprungen."; return 1; fi
    if ! pel_boot_ok; then   # startet das Panel gerade nicht? Liegt es an einer alten Fassung des Looks, kommt sie weg – sonst nichts anfassen
        if [ -d "$dst" ]; then pel_theme_off; fi
        if ! pel_boot_ok; then warn "Panel startet schon ohne GhostNode-Look nicht – Look übersprungen (erst das Panel reparieren: ghostnode pelican logs)."; return 1; fi
        warn "Panel startete mit der alten Fassung des GhostNode-Looks nicht – entfernt, neue Fassung wird geprüft."
    fi
    install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$PEL_DIR/plugins" "$PEL_HOME"
    tmp=$(mktemp -d "$PEL_HOME/ghostnode-theme.XXXXXX") || return 1
    cp -a "$src/." "$tmp/"
    # plugin.json aus der Quelle + meta.status=enabled (vorhandene Meta-Werte wie load_order bleiben)
    if ! python3 -I - "$tmp/plugin.json" "$dst/plugin.json" <<'PY'
import json, sys
new = json.load(open(sys.argv[1], encoding='utf-8'))
try:
    meta = json.load(open(sys.argv[2], encoding='utf-8')).get('meta') or {}
except Exception:
    meta = {}
meta['status'] = 'enabled'
meta['status_message'] = None
new['meta'] = meta
with open(sys.argv[1], 'w', encoding='utf-8') as f:
    json.dump(new, f, indent=4, ensure_ascii=False)
    f.write('\n')
PY
    then rm -rf "$tmp"; warn "plugin.json des GhostNode-Looks nicht lesbar – übersprungen."; return 1; fi
    def=$(pel_env_get FILAMENT_DEFAULT_THEME)
    if [ -d "$dst" ] && diff -rq "$tmp" "$dst" >/dev/null 2>&1 && case "$def" in ''|none|default) false ;; *) true ;; esac; then
        rm -rf "$tmp"; ok "Panel: GhostNode-Look aktuell"; return 0
    fi
    chown -R "$PEL_USER:$PEL_USER" "$tmp"; chmod -R u+rwX,g+rX,g-w,o-rwx "$tmp"
    rm -rf "$dst"; mv "$tmp" "$dst"
    case "$def" in ''|none|default|ghostnode-theme) pel_env_set FILAMENT_DEFAULT_THEME ghostnode-theme ;; *) ok "Panel: eigenes Vorgabe-Thema „$def“ bleibt – GhostNode-Look ist wählbar (Benutzermenü)" ;; esac
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    if ! pel_boot_ok; then
        pel_theme_off
        warn "Panel startete mit dem GhostNode-Look nicht – Look wieder entfernt, Panel läuft im eigenen Aussehen. Protokoll: $PEL_DIR/storage/logs/"
        return 1
    fi
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    ok "Panel: GhostNode-Look aktiv (dunkel, Cyan/Gold; ausschalten: ghostnode pelican theme aus)"
}

pel_docker() {
    if command -v docker >/dev/null; then ok "Docker vorhanden ($(docker --version 2>/dev/null | cut -d, -f1))"; svc enable docker; return 0; fi
    step "Docker CE $PEL_DOCKER_MAJOR.x (offizielle Paketquelle)"
    install -d -m 0755 /etc/apt/keyrings
    local tmp; tmp=$(mktemp)
    curl -fsSL --proto '=https' -m 60 -o "$tmp" "https://download.docker.com/linux/$ID/gpg" || { rm -f "$tmp"; die "Docker-Schlüssel nicht ladbar."; }
    gpg --show-keys --with-colons "$tmp" 2>/dev/null | grep -q "^fpr:*:*:*:*:*:*:*:*:$PEL_DOCKER_FPR:" || { rm -f "$tmp"; die "Docker-Schlüssel hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
    install -m 0644 "$tmp" /etc/apt/keyrings/docker.asc; rm -f "$tmp"
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$ID $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list
    printf 'Package: docker-ce docker-ce-cli docker-ce-rootless-extras\nPin: version 5:%s.*\nPin-Priority: 1001\n' "$PEL_DOCKER_MAJOR" > /etc/apt/preferences.d/ghostnode-docker
    apt-get update -qq
    apt-get install -y -qq docker-ce docker-ce-cli containerd.io >/dev/null || die "Docker ließ sich nicht installieren."
    svc enable docker
    ok "Docker $(docker --version 2>/dev/null | cut -d, -f1 | awk '{print $3}')"
}

pel_wings() {
    if ! { [ -x "$PEL_WINGS_BIN" ] && echo "$PEL_WINGS_SHA256  $PEL_WINGS_BIN" | sha256sum -c --quiet - >/dev/null 2>&1; }; then
        local tmp; tmp=$(mktemp)
        pel_fetch "https://github.com/pelican-dev/wings/releases/download/$PEL_WINGS_VERSION/wings_linux_$PEL_ARCH" "$PEL_WINGS_SHA256" "$tmp"
        if curl -fsSL --proto '=https' -m 60 -o "$tmp.sums" "https://github.com/pelican-dev/wings/releases/download/$PEL_WINGS_VERSION/checksums.txt"; then
            grep -q "^$PEL_WINGS_SHA256  wings_linux_$PEL_ARCH\$" "$tmp.sums" || { rm -f "$tmp" "$tmp.sums"; die "checksums.txt von Wings passt nicht zur fest eingetragenen Prüfsumme – abgebrochen."; }
        fi
        rm -f "$tmp.sums"
        is_active pelican-wings && systemctl stop pelican-wings
        install -m 0755 "$tmp" "$PEL_WINGS_BIN"; rm -f "$tmp"
        PEL_WINGS_INSTALLED=$PEL_WINGS_VERSION; PEL_RESTART_WINGS=1
        ok "Wings $PEL_WINGS_VERSION ($PEL_ARCH, SHA-256 geprüft) → $PEL_WINGS_BIN"
    fi
    install -d -m 0755 /etc/pelican /var/lib/pelican
    if [ "$HAS_SYSTEMD" = 1 ]; then
        cat > /etc/systemd/system/pelican-wings.service <<EOF
# erzeugt von ghostnode-root.sh – Pelican Wings (Spielserver-Dienst des Gameserver-Panels)
[Unit]
Description=Pelican Wings (GhostNode)
After=docker.service
Requires=docker.service
PartOf=docker.service
ConditionPathExists=/etc/pelican/config.yml

[Service]
User=root
WorkingDirectory=/etc/pelican
LimitNOFILE=4096
RuntimeDirectory=wings
PIDFile=/var/run/wings/daemon.pid
ExecStart=$PEL_WINGS_BIN
Restart=on-failure
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
EOF
        systemctl daemon-reload
    fi
}

pel_node() {   # Node „GhostNode“ für diesen Server im Panel anlegen und Wings-Konfiguration schreiben (nur, wenn noch keine da ist)
    local yml=/etc/pelican/config.yml
    # 9.5.3: Datei aus der Zeit der Panel-Vorlage (remote: http://panel.test) → Wings findet das Panel nicht; beiseitelegen und neu erzeugen
    if [ -f "$yml" ] && ! grep -qE "^remote: *['\"]?https://$PEL_HOST/?['\"]? *\$" "$yml"; then
        mv -f "$yml" "$yml.alt-$(date +%Y%m%d-%H%M%S)"; chmod 600 "$yml".alt-* 2>/dev/null || true
        warn "Wings-Konfiguration zeigte nicht auf https://$PEL_HOST – wird neu erzeugt (alte Datei: $yml.alt-*)."
    fi
    if [ -f "$yml" ]; then
        PEL_WINGS_API=$(awk '/^api:/{a=1;next} a&&/^[^ ]/{a=0} a&&/^  port:/{print $2; exit}' "$yml"); PEL_WINGS_SFTP=$(awk '/bind_port:/{print $2; exit}' "$yml")
        PEL_WINGS_API=${PEL_WINGS_API:-8080}; PEL_WINGS_SFTP=${PEL_WINGS_SFTP:-2022}
    else
        [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ] || { warn "Node noch nicht angelegt (erst mit HTTPS-Zertifikat für $PEL_HOST) – danach: $0 pelican install"; return 0; }
        need_port "$PEL_WINGS_API" pelican-wings; need_port "$PEL_WINGS_SFTP" pelican-wings
        local mem disk id
        mem=$(awk '/^MemTotal:/{print int($2/1024)}' /proc/meminfo); disk=$(df -Pm /var/lib | awk 'NR==2{print $4}')
        id=$(pel_php_boot 'echo (int)App\Models\Node::where("fqdn", getenv("GN_FQDN"))->value("id");' GN_FQDN="$PEL_HOST" 2>/dev/null | tail -1) || true
        if [ "${id:-0}" = 0 ]; then
            pel_artisan p:node:make --no-interaction --name=GhostNode --description="Dieser Server (ghostnode-root.sh)" --fqdn="$PEL_HOST" --public=1 --scheme=https --proxy=0 --maintenance=0 \
                --maxMemory="$mem" --overallocateMemory=0 --maxDisk="$disk" --overallocateDisk=0 --maxCpu=0 --overallocateCpu=-1 --uploadSize=100 \
                --daemonListeningPort="$PEL_WINGS_API" --daemonConnectingPort="$PEL_WINGS_API" --daemonSFTPPort="$PEL_WINGS_SFTP" --daemonSFTPAlias="" --daemonBase=/var/lib/pelican/volumes >/dev/null \
                || { warn "Node konnte nicht automatisch angelegt werden – im Panel: Admin → Nodes → Neu (FQDN $PEL_HOST, Port $PEL_WINGS_API, SFTP $PEL_WINGS_SFTP), Konfiguration nach $yml."; return 0; }
            id=$(pel_php_boot 'echo (int)App\Models\Node::where("fqdn", getenv("GN_FQDN"))->value("id");' GN_FQDN="$PEL_HOST" 2>/dev/null | tail -1) || true
            [[ "$id" =~ ^[1-9][0-9]*$ ]] || { warn "Node angelegt, aber nicht gefunden – im Panel prüfen (Admin → Nodes)."; return 0; }
        fi
        ( umask 077; pel_artisan p:node:configuration "$id" --format=yaml --no-interaction > "$yml.tmp" ) && grep -q '^uuid:' "$yml.tmp" && mv "$yml.tmp" "$yml" \
            || { rm -f "$yml.tmp"; warn "Wings-Konfiguration nicht erzeugt – im Panel: Node → Konfiguration → nach $yml kopieren."; return 0; }
        chmod 600 "$yml"; PEL_RESTART_WINGS=1
        ok "Node „GhostNode“ (#$id, $PEL_HOST, API $PEL_WINGS_API, SFTP $PEL_WINGS_SFTP) – Wings-Konfiguration $yml"
    fi
    # Firewall: nur dazu, nie zurücksetzen – Spielserver-Ports veröffentlicht Docker selbst (an ufw vorbei)
    if command -v ufw >/dev/null; then
        { ufw allow "$PEL_WINGS_API/tcp" comment 'Pelican Wings' && ufw allow "$PEL_WINGS_SFTP/tcp" comment 'Pelican SFTP'; } >/dev/null 2>&1 || warn "ufw-Regeln für Wings nicht gesetzt – von Hand: ufw allow $PEL_WINGS_API/tcp; ufw allow $PEL_WINGS_SFTP/tcp"
    fi
    if [ "$HAS_SYSTEMD" = 1 ]; then
        svc enable pelican-wings
        if [ "${PEL_RESTART_WINGS:-0}" = 1 ]; then systemctl restart pelican-wings || warn "Wings startet nicht – journalctl -u pelican-wings -n 50"; fi   # Spielserver-Container laufen dabei weiter
    fi
    return 0
}

pel_backup_hook() {   # eingebunden von ghostnode-backup: Panel-Datenbank + .env (APP_KEY!) – NICHT die Spielserver-Daten
    install -d -m 0750 "$CONF_DIR/backup.d"
    cat > "$CONF_DIR/backup.d/pelican.sh" <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Spielserver (Wings-Volumes) sichert das Panel selbst.
if [ -f $PEL_CONF ] && [ -d $PEL_DIR ]; then
    { if [ "$PEL_DB" = mariadb ]; then mysqldump --single-transaction --routines $PEL_DB_NAME | gzip > "\$W/pelican-datenbank.sql.gz"
      elif command -v sqlite3 >/dev/null; then sqlite3 $PEL_DIR/database/database.sqlite ".backup '\$W/pelican-datenbank.sqlite'"
      else cp $PEL_DIR/database/database.sqlite "\$W/pelican-datenbank.sqlite"; fi
      tar -czf "\$W/pelican-panel.tar.gz" -C $PEL_DIR .env plugins \$( [ -d $PEL_DIR/storage/app ] && echo storage/app ); } \\
        || { echo "Pelican-Backup fehlgeschlagen" >&2; PEL_BACKUP_FEHLER=1; }
fi
EOF
    chmod 640 "$CONF_DIR/backup.d/pelican.sh"
    # ältere ghostnode-backup ohne Einbindung → neu schreiben lassen
    if [ -f /usr/local/sbin/ghostnode-backup ] && ! grep -q 'backup.d' /usr/local/sbin/ghostnode-backup; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Panel-Datenbank + .env (nicht die Spielserver – die sichert das Panel unter Server → Backups)"
}

pel_state() {   # Status für Admin → Server (der Agent ergänzt, ob die Dienste laufen)
    install -d -m 0750 -o root -g "$APP_USER" /var/lib/ghostnode 2>/dev/null || true
    local admins; admins=$(sso_json "$(sso_state_get pelican '{}')" admins); [[ "$admins" =~ ^\[(\"[0-9]{1,12}\"(,\"[0-9]{1,12}\")*)?\]$ ]] || admins='[]'
    printf '{"installed":true,"url":"https://%s","panel_version":"%s","wings_version":"%s","php":"%s","fpm_unit":"php%s-fpm","db":"%s","sso":%s,"sso_auto":%s,"admin_subs":%s,"wings_config":%s,"updated":%s}\n' \
        "$PEL_HOST" "${PEL_PANEL_INSTALLED:-?}" "${PEL_WINGS_INSTALLED:-?}" "$PEL_PHPV" "$PEL_PHPV" "$PEL_DB" "$([ "${PEL_SSO:-0}" = 1 ] && echo true || echo false)" \
        "$(pel_sso_auto_on && echo true || echo false)" "$admins" "$([ -f /etc/pelican/config.yml ] && echo true || echo false)" "$(date +%s)" > "$PEL_STATE.tmp"
    chown root:"$APP_USER" "$PEL_STATE.tmp" 2>/dev/null || true; chmod 640 "$PEL_STATE.tmp"; mv "$PEL_STATE.tmp" "$PEL_STATE"
}

pel_check() {
    pel_load
    is_active pelican-queue && ok "Panel-Warteschlange läuft" || fail "Panel-Warteschlange läuft nicht (journalctl -u pelican-queue)"
    is_active "php$PEL_PHPV-fpm" && [ -S /run/php/pelican.sock ] && ok "PHP-FPM $PEL_PHPV für das Panel läuft" || fail "PHP-FPM-Pool des Panels fehlt (/run/php/pelican.sock)"
    if [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ]; then
        local c; c=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code}' --resolve "$PEL_HOST:443:127.0.0.1" "https://$PEL_HOST/login" 2>/dev/null) || true
        [[ "${c:-000}" =~ ^(200|302)$ ]] && ok "https://$PEL_HOST/login → $c" || fail "Panel antwortet mit ${c:-000} ($PEL_DIR/storage/logs/)"
    else warn "Panel noch ohne HTTPS ($PEL_HOST)"; fi
    if [ -f /etc/pelican/config.yml ]; then is_active pelican-wings && ok "Wings läuft (API $PEL_WINGS_API, SFTP $PEL_WINGS_SFTP)" || fail "Wings läuft nicht (journalctl -u pelican-wings)"
    else warn "Wings wartet auf die Node-Konfiguration (/etc/pelican/config.yml)"; fi
    return 0
}

pel_install() {   # einrichten oder (wenn schon da) auf die festen Versionen bringen
    pel_load; pel_preflight || return 1
    step "Gameserver-Panel (Pelican $PEL_PANEL_VERSION, Wings $PEL_WINGS_VERSION) – $PEL_HOST"
    local fresh=0; pel_installed || fresh=1
    if [ "$fresh" = 0 ] && [ "${PEL_PANEL_INSTALLED:-}" != "$PEL_PANEL_VERSION" ]; then
        if [ -x /usr/local/sbin/ghostnode-backup ]; then
            local brc=0; run_backup || brc=$?
            case $brc in
                0) ok "Backup vor dem Panel-Update" ;;
                3) warn "Backup gespeichert – nur der Spiegel in die alte MySQL ist fehlgeschlagen. Panel-Update läuft weiter." ;;
                *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2
                   die "Backup fehlgeschlagen (Code $brc, Grund oben; ganze Ausgabe: ghostnode backup) – Panel-Update abgebrochen (nichts verändert)." ;;
            esac
        fi
    fi
    pel_user
    pel_db_choose
    pel_php_setup
    pel_composer
    pel_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode pelican install“ setzt fort)
    if [ "${PEL_PANEL_INSTALLED:-}" != "$PEL_PANEL_VERSION" ] || [ ! -f "$PEL_DIR/artisan" ]; then
        if [ "$fresh" = 0 ] && [ -f "$PEL_DIR/artisan" ]; then
            pel_artisan down --no-interaction >/dev/null 2>&1 || true
            tar -czf "/var/backups/ghostnode/pelican-code-${PEL_PANEL_INSTALLED:-alt}-$(date +%Y%m%d-%H%M).tar.gz" -C "$PEL_DIR" --exclude=./vendor --exclude=./storage/logs . 2>/dev/null \
                && ok "alter Panel-Stand gesichert (/var/backups/ghostnode/pelican-code-*)" || warn "alter Panel-Stand nicht gesichert"
        fi
        pel_panel_files
        pel_env
        pel_db_setup
        pel_plugin_heal
        pel_artisan p:plugin:composer --no-interaction >/dev/null 2>&1 || true   # Composer-Pakete der Plugins nach dem Austausch
        pel_migrate
        pel_perms
        PEL_PANEL_INSTALLED=$PEL_PANEL_VERSION; PEL_RESTART_QUEUE=1; pel_save
        [ "$fresh" = 0 ] && { pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true; }
        pel_artisan up --no-interaction >/dev/null 2>&1 || true
    else
        pel_env; pel_db_setup; pel_plugin_heal
        ok "Panel ist auf $PEL_PANEL_VERSION"
    fi
    pel_admin
    pel_units
    pel_nginx; pel_cert; pel_nginx
    pel_sso
    pel_nginx   # GhostNode-Anmeldung als Standard (nur mit eingerichtetem SSO + PEL_SSO_AUTO=1)
    pf_pelican_mail || true   # 9.6: Panel-Mails ins interne Postfach (nur wenn eingerichtet und keine eigenen Mail-Werte)
    if [ "$PEL_THEME" = 1 ]; then pel_theme an || true; fi   # GhostNode-Look – ein Fehler hält das Panel nie auf
    if [ "$PEL_SUBPICK" = 1 ]; then pelsub_apply an || true; fi   # Konto-Auswahl für Unterbenutzer (Block „gn-pelsub“) – dito
    if [ "${PEL_SSO:-0}" = 1 ]; then avs_pel_plugin || true; fi   # 9.6: Profilbilder von GhostNode (Block „gn-avatar“) – dito
    pel_docker
    pel_wings
    pel_node
    pel_save
    pel_backup_hook
    pel_state
    pel_admin_sync || true   # Superuser → Panel-Admin (über die GhostNode-Anmeldung)
    plim_sync full || true   # 9.6: Panel-Grenzen je Rolle, Sperren bei entzogenem Panel-Recht (Block „gn-pellimits“)
    avs_sync full || true    # 9.6: Profilbilder → Panel (Block „gn-avatar“)
    pel_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Gameserver-Panel:${c_0} https://$PEL_HOST  (über den Wildcard-DNS-Eintrag der Domain)"
        [ -f "$PEL_ADMIN_FILE" ] && echo "   1. Erste Anmeldung: Zugang in $PEL_ADMIN_FILE – Passwort sofort ändern, 2FA einschalten, Datei löschen."
        echo "   2. Webseite → Admin → Rollen: Recht „panel.access“ an die Rollen geben, die das Panel nutzen dürfen (Administratoren haben es)."
        echo "   3. Panel → Admin → Nodes: Node „GhostNode“ prüfen (Ressourcen), Allocations (Spielserver-Ports) anlegen, dann Server erstellen."
        echo "   Spielserver-Daten liegen in /var/lib/pelican/volumes – sichert das Panel (Server → Backups), nicht ghostnode-backup."
    fi
}

pel_remove() {
    pel_installed || die "Das Gameserver-Panel ist hier nicht eingerichtet."
    pel_load
    if [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        local a; read -r -p "  Gameserver-Panel entfernen? Spielserver stoppen dabei. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Gameserver-Panel entfernen"
    [ -x /usr/local/sbin/ghostnode-backup ] && { run_backup && ok "Backup vorher" || warn "Backup fehlgeschlagen ($(printf '%s' "$GN_BACKUP_OUT" | tail -n1)) – weiter, Panel-Ordner wird nur verschoben."; }
    local u; for u in pelican-wings pelican-queue; do systemctl disable --now "$u" >/dev/null 2>&1 || true; rm -f "/etc/systemd/system/$u.service"; done
    [ "$HAS_SYSTEMD" = 1 ] && systemctl daemon-reload
    rm -f /etc/cron.d/ghostnode-pelican /etc/nginx/sites-enabled/ghostnode-pelican.conf /etc/nginx/sites-available/ghostnode-pelican.conf /etc/letsencrypt/renewal-hooks/deploy/ghostnode-pelican.sh
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    rm -f "/etc/php/$PEL_PHPV/fpm/pool.d/pelican.conf"; svc restart "php$PEL_PHPV-fpm" 2>/dev/null || true
    if want web && [ -f "$WEB_DIR/tools/pelican-oidc.php" ]; then (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pelican-oidc.php" remove >/dev/null) && ok "OIDC-App auf der Webseite entfernt"; fi
    local keep; keep=/var/backups/ghostnode/pelican-entfernt-$(date +%Y%m%d-%H%M)
    install -d -m 0700 /var/backups/ghostnode
    mv "$PEL_DIR" "$keep" && ok "Panel-Ordner (mit .env/APP_KEY) verschoben nach $keep"
    rm -f "$PEL_WINGS_BIN" "$PEL_STATE" "$CONF_DIR/backup.d/pelican.sh"
    mv "$PEL_CONF" "$PEL_CONF.entfernt"; mv "$PEL_SECRETS" "$PEL_SECRETS.entfernt"
    ok "Entfernt. Behalten (bitte selbst entscheiden): Datenbank „$PEL_DB_NAME“ (${PEL_DB}), Spielserver-Daten /var/lib/pelican, /etc/pelican, Docker, PHP $PEL_PHPV, Zertifikat $PEL_HOST."
    echo "  Ganz löschen: mysql -e 'DROP DATABASE $PEL_DB_NAME; DROP USER $PEL_DB_USER@localhost'; rm -rf /var/lib/pelican /etc/pelican; certbot delete --cert-name $PEL_HOST"
}

pel_status() {
    if ! pel_installed; then echo "Gameserver-Panel (Pelican): nicht eingerichtet – ghostnode pelican install"; return 0; fi
    pel_load
    echo "${c_b}Gameserver-Panel (Pelican)${c_0}  https://$PEL_HOST"
    echo "  Panel:      ${PEL_PANEL_INSTALLED:-?} (fest: $PEL_PANEL_VERSION) · PHP $PEL_PHPV · Datenbank $PEL_DB$([ "$PEL_DB" = mariadb ] && echo " ($PEL_DB_NAME)")"
    echo "  Wings:      ${PEL_WINGS_INSTALLED:-?} (fest: $PEL_WINGS_VERSION) · API $PEL_WINGS_API · SFTP $PEL_WINGS_SFTP · Konfiguration $([ -f /etc/pelican/config.yml ] && echo vorhanden || echo fehlt)"
    echo "  Anmeldung:  $(pel_sso_auto_on && echo 'nur GhostNode (automatisch, Recht panel.access) · Notzugang /login?lokal=1 · ghostnode pelican sso an|aus' || { [ "${PEL_SSO:-0}" = 1 ] && echo 'GhostNode (Recht panel.access) + eigene Panel-Konten · ghostnode pelican sso an|aus' || echo 'nur eigene Panel-Konten'; })"
    echo "  Aussehen:   GhostNode-Look $([ "$PEL_THEME" = 1 ] && echo an || echo aus)$([ "$PEL_THEME" = 1 ] && [ ! -f "$PEL_DIR/plugins/ghostnode-theme/plugin.json" ] && echo ' (nicht eingespielt – ghostnode pelican theme an)') · ghostnode pelican theme an|aus"
    echo "  Unterbenutzer: Konto-Auswahl $([ "$PEL_SUBPICK" = 1 ] && echo an || echo aus)$([ "$PEL_SUBPICK" = 1 ] && [ ! -f "$PEL_DIR/plugins/ghostnode-subusers/plugin.json" ] && echo ' (nicht eingespielt – ghostnode pelican subuser-picker an)') · ghostnode pelican subuser-picker an|aus"
    local u; for u in pelican-queue pelican-wings "php$PEL_PHPV-fpm" docker; do printf '  %-18s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
}

cmd_pelican() {
    local sub=${ARGS[0]:-status}
    case "$sub" in
        status) pel_status ;;
        install|update) if [ "$sub" = update ] && ! pel_installed; then die "Nicht eingerichtet – zuerst: ghostnode pelican install"; fi; pel_install || exit 1 ;;
        remove|entfernen) pel_remove ;;
        sso) pel_sso_cmd "${ARGS[1]:-status}" ;;
        grenzen|limits) plim_cmd "${ARGS[1]:-status}" ;;   # 9.6: Panel-Grenzen je Rolle (Block „gn-pellimits“)
        subuser-picker|kontowahl) pelsub_cmd "${ARGS[1]:-}" ;;   # eigenes Plugin: Unterbenutzer aus vorhandenen Konten (Block „gn-pelsub“)
        theme|design) pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"; pel_load
            case "${ARGS[1]:-}" in
                '') echo "GhostNode-Look im Panel: $([ "$PEL_THEME" = 1 ] && echo an || echo aus)  (ändern: ghostnode pelican theme an|aus)" ;;
                an) pel_theme an || exit 1; PEL_THEME=1; pel_save ;;
                aus) pel_theme aus; PEL_THEME=0; pel_save ;;
                *) die "Aufruf: ghostnode pelican theme [an|aus]" ;;
            esac ;;
        logs|log) pel_installed || die "Nicht eingerichtet."; pel_load
            journalctl -u pelican-queue -u pelican-wings -n 80 --no-pager 2>/dev/null || true
            local l; l=$(ls -t "$PEL_DIR"/storage/logs/*.log 2>/dev/null | head -1 || true)
            if [ -n "$l" ]; then echo "── $l"; tail -n 40 "$l"; fi ;;
        *) die "Aufruf: ghostnode pelican [status|install|update|remove|logs|theme [an|aus]|subuser-picker [an|aus]|sso [an|aus|status]|grenzen [status|sync]]" ;;
    esac
}
# <<< gn-pelcmd
