# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-web: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-web (Webseite: Apache/nginx vorne, Server-Blöcke, Reverse-Proxy je Dienst – Tests: tools/tests/basis_root_test.sh)
# Vorhandene Apache-Datei sicher umbauen (Kamera-/Mikrofon-Ausnahmen): apache_conf_umbauen DATEI PFLICHTZEILE BEFEHL…
# BEFEHL bekommt als letztes Argument eine Kopie der Datei und schreibt den neuen Stand auf stdout. Übernommen wird er nur, wenn alles
# geklappt hat, er nicht leer ist, die Pflichtzeile enthält und nicht kürzer ist; ersetzt wird per mv im selben Ordner (Rechte/Besitzer
# bleiben). 0 = übernommen, 1 = nicht geschrieben (alter Stand unberührt), 2 = configtest fehlgeschlagen (alter Stand zurück).
apache_conf_umbauen() {
    local f=$1 need=$2 alt neu; shift 2
    alt=$(mktemp "$f.alt.XXXXXX") || return 1
    neu=$(mktemp "$f.neu.XXXXXX") || { rm -f "$alt"; return 1; }
    if ! { cp -a "$f" "$alt" && cp -a "$f" "$neu" && "$@" "$alt" > "$neu" && [ -s "$neu" ] && grep -qxF -- "$need" "$neu" \
            && [ "$(wc -l < "$neu")" -ge "$(wc -l < "$alt")" ] && mv -f "$neu" "$f"; }; then
        rm -f "$alt" "$neu"; return 1
    fi
    if ! apachectl configtest >/dev/null 2>&1; then
        mv -f "$alt" "$f" || warn "Apache: alter Stand ließ sich nicht zurücklegen – er liegt in $alt"
        return 2
    fi
    rm -f "$alt"
}
setup_web() {
    # Bot-Dashboard-Anmeldung über die Webseite (botdash.php): gemeinsamer Schlüssel, automatisch auf beiden Seiten
    local GN_BOT_SSO_SECRET="${BOT_SSO_SECRET:-}" GN_BOT_SSO_URL="https://${BOT_HOST:-discord.$DOMAIN}" GN_LIVE_SECRET="${LIVE_SECRET:-}"
    # Voice 2.0: Sprach-Host + Token-/Abgleich-Schlüssel für inc/modules/voice.php (Pterodactyl-Modus: kein Ice → leer, Sprachräume bleiben aus)
    local GN_VOICE_HOST="${VOICE_HOST:-}" GN_VOICE_AUTH_SECRET="${GN_VOICE_AUTH_SECRET:-}" GN_VOICE_SYNC_SECRET="${GN_VOICE_SYNC_SECRET:-}"
    [ "${PTERO:-0}" = 0 ] || { GN_VOICE_HOST=; GN_VOICE_AUTH_SECRET=; GN_VOICE_SYNC_SECRET=; }
    step "Webseite (Apache + PHP-FPM$([ "$FRONT" = nginx ] && echo ' hinter nginx'))"
    # Vorhandenes PHP (z. B. vom Pterodactyl-Panel) behalten: gleiche Version nachinstallieren, nichts umstellen
    local PV0="" pk; command -v php >/dev/null && PV0=$(php_ver)
    if [ -n "$PV0" ]; then pk="php$PV0-fpm php$PV0-cli php$PV0-sqlite3 php$PV0-mysql php$PV0-curl php$PV0-mbstring php$PV0-zip php$PV0-gd php$PV0-xml php$PV0-intl"
    else pk="php-fpm php-cli php-sqlite3 php-mysql php-curl php-mbstring php-zip php-gd php-xml php-intl"; fi
    # shellcheck disable=SC2086
    if [ "$FRONT" = nginx ]; then install_quiet apache2 $pk; else apt-get install -y -qq apache2 $pk >/dev/null; fi
    local PV; PV=$(php_ver)
    local mods; mods=$(php -m)
    for m in sodium pdo_sqlite pdo_mysql curl mbstring zip gd openssl; do grep -qix "$m" <<<"$mods" || die "PHP-Erweiterung $m fehlt."; done
    ok "PHP $PV mit allen Erweiterungen (sodium, pdo_sqlite, pdo_mysql, curl, mbstring, zip, gd)"

    # Code: Git-Checkout als Benutzer ghostnode (Updates = git pull, wie „Pull ausführen“ in Plesk)
    install -d -m 0755 "$WEB_DIR"
    # shellcheck disable=SC2010   # unten werden nur die festen Namen data/ und uploads/ geprüft
    if [ -d "$WEB_DIR/.git" ]; then
        local rc=0; GN_GIT_PIN=webseite gn_git_update "$WEB_DIR" || rc=$?   # 9.4: nur signierte Versionen (wenn eingerichtet), immer nur Fast-Forward
        case $rc in 0) ok "Webseite: $GN_GIT_INFO" ;; 2) warn "Webseite nicht aktualisiert: $GN_GIT_INFO" ;; *) warn "Webseite nicht aktualisiert: $GN_GIT_INFO (git -C $WEB_DIR status)" ;; esac
    elif [ -z "$(ls -A "$WEB_DIR" | grep -vxE 'data|uploads')" ]; then
        # leer (oder nur data/ und uploads/ aus einem früheren Lauf/Umzug) → in ein Zwischenverzeichnis holen und dazulegen
        local tmp; tmp=$(mktemp -d /var/tmp/ghostnode-web.XXXXXX); chown "$APP_USER:" "$tmp"
        git clone -q "$REPO_WEB" "$tmp/web" || { rm -rf "$tmp"; die "Webseite konnte nicht geholt werden ($REPO_WEB) – Internet/DNS prüfen."; }
        signing_configured && ! git_v "$tmp/web" verify-commit HEAD >/dev/null 2>&1 && warn "Frisch geholte Webseite ist nicht signiert – bitte prüfen (git -C $WEB_DIR log --show-signature -1)."
        cp -a -n "$tmp/web/." "$WEB_DIR/"; rm -rf "$tmp"
        ok "Webseite geholt ($REPO_WEB)"
    else warn "$WEB_DIR ist nicht leer und kein Git-Checkout – Code bleibt, wie er ist."; fi
    install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$WEB_DIR/data" "$WEB_DIR/data/keys"
    install -d -o "$APP_USER" -g "$APP_USER" -m 0755 "$WEB_DIR/uploads"
    # 9.4: Code gehört root (PHP als ghostnode kann ihn nicht ändern), nur data/ und uploads/ gehören ghostnode
    code_perms "$WEB_DIR" "data:$APP_USER" "uploads:$APP_USER"
    chmod 711 "$WEB_DIR/data"   # Apache muss nichts aus data/ lesen (per .htaccess gesperrt), PHP läuft als ghostnode

    # PHP-FPM-Pool: läuft als ghostnode, Grenzen für Uploads (Poster, Galerie), Umgebungsvariablen für die Seite
    local POOL=/etc/php/$PV/fpm/pool.d/ghostnode.conf pm_lines
    TUNE_READY=; pm_lines=$(tune_pm_lines "$POOL")   # vor dem Überschreiben (bei TUNE=off bleiben die vorhandenen Zeilen)
    {
        echo "; erzeugt von ghostnode-root.sh – Änderungen hier werden beim nächsten Lauf überschrieben"
        echo "[ghostnode]"
        echo "user = $APP_USER"; echo "group = $APP_USER"
        echo "listen = /run/php/ghostnode.sock"; echo "listen.owner = www-data"; echo "listen.group = www-data"; echo "listen.mode = 0660"
        printf '%s\n' "$pm_lines"   # Werte aus der Feinabstimmung (tune_pm_lines: Kerne, RAM, Worker-Größe; /etc/ghostnode/tune.conf)
        echo "php_admin_value[upload_max_filesize] = 64M"; echo "php_admin_value[post_max_size] = 70M"; echo "php_admin_value[memory_limit] = 384M"
        echo "php_admin_value[max_execution_time] = 120"; echo "php_admin_value[date.timezone] = $TZ_NAME"; echo "php_admin_flag[expose_php] = off"
        echo "php_admin_value[session.cookie_secure] = 1"; echo "php_admin_value[session.cookie_httponly] = 1"
        [ -x /usr/bin/msmtp ] && echo "php_admin_value[sendmail_path] = \"/usr/bin/msmtp -t -i\""
        for v in GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET STATUS_WEBHOOK REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET OPENRSS_TOKEN TWITCH_EXT_CLIENT_ID TWITCH_EXT_SECRET GN_BOT_SSO_SECRET GN_BOT_SSO_URL GN_LIVE_SECRET GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET GN_KOFI_TOKEN GN_GIST_TOKEN GN_TELEGRAM_LOGIN_TOKEN GN_TELEGRAM_LOGIN_BOT GN_BOT_TELEGRAM_CHATS18 "${VOICE_WEB_VARS[@]}"; do
            [ -n "${!v:-}" ] && printf 'env[%s] = "%s"\n' "$v" "${!v//\"/}"
        done
        echo 'env[PATH] = /usr/local/bin:/usr/bin:/bin'
        if declare -F zd_pool_line >/dev/null; then zd_pool_line; fi   # Block gn-zweitdomain: zusätzlicher Host nur aus der Server-Einstellung (GN_ALT_DOMAIN)
        echo "env[GN_HSTS_SUB] = ${HSTS_SUBDOMAINS:-1}"   # 9.4: HSTS mit Subdomains (0 = nur die Hauptdomain)
    } > "$POOL"
    chmod 640 "$POOL"
    # eigener kleiner Pool nur für sozapi.php: GhostSocials fragt dort zurück, während die Webseite auf GhostSocials wartet – voll ausgelastete
    # Arbeiter der Webseite dürfen diese Rückfrage nie aufhalten
    sozapi_pool_text "$POOL" > "/etc/php/$PV/fpm/pool.d/ghostnode-sozapi.conf"; chmod 640 "/etc/php/$PV/fpm/pool.d/ghostnode-sozapi.conf"
    # Standard-Pool „www“ bleibt (das Pterodactyl-Panel nutzt ihn); ältere Script-Versionen hatten ihn abgeschaltet → zurückholen
    if [ -f "/etc/php/$PV/fpm/pool.d/www.conf.aus" ] && [ ! -f "/etc/php/$PV/fpm/pool.d/www.conf" ]; then mv "/etc/php/$PV/fpm/pool.d/www.conf.aus" "/etc/php/$PV/fpm/pool.d/www.conf"; fi
    # gleiche Variablen für Cron (Kommandozeile)
    save_kv "$CONF_DIR/web.env" GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET STATUS_WEBHOOK REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET OPENRSS_TOKEN TWITCH_EXT_CLIENT_ID TWITCH_EXT_SECRET GN_BOT_SSO_SECRET GN_BOT_SSO_URL GN_LIVE_SECRET GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET GN_KOFI_TOKEN GN_GIST_TOKEN GN_TELEGRAM_LOGIN_TOKEN GN_TELEGRAM_LOGIN_BOT GN_BOT_TELEGRAM_CHATS18 "${VOICE_WEB_VARS[@]}"
    chown root:"$APP_USER" "$CONF_DIR/web.env" "$CONF_DIR"; chmod 640 "$CONF_DIR/web.env"; chmod 750 "$CONF_DIR"
    setup_lic_key
    setup_beweis_key
    # Kommandozeilen-PHP: gleiche Grenzen
    printf 'memory_limit = 384M\ndate.timezone = %s\n%s\n' "$TZ_NAME" "$([ -x /usr/bin/msmtp ] && echo 'sendmail_path = "/usr/bin/msmtp -t -i"')" > "/etc/php/$PV/cli/conf.d/90-ghostnode.ini"
    svc restart "php$PV-fpm"

    a2enmod -q proxy proxy_fcgi proxy_http setenvif rewrite headers expires deflate ssl http2 mime >/dev/null
    a2dismod -q mpm_prefork >/dev/null 2>&1 || true; a2enmod -q mpm_event >/dev/null 2>&1 || true
    a2disconf -q "php$PV-fpm" >/dev/null 2>&1 || true
    cat > /etc/apache2/conf-available/ghostnode-security.conf <<'EOF'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
Header always set X-Content-Type-Options "nosniff"
Header always set Referrer-Policy "strict-origin-when-cross-origin"
# 9.4: zentrale Sicherheits-Header (die Webseite setzt dieselben als Rückfall; eigene, strengere Werte einzelner Seiten bleiben)
Header setifempty X-Frame-Options "SAMEORIGIN"
Header setifempty Content-Security-Policy "frame-ancestors 'self'; base-uri 'self'; object-src 'none'"
# Kamera nur auf alter18.php (🎥 Video-Hilfe der 18+-Prüfung, inc/modules/videocheck.php) – überall sonst weiter gesperrt
<If "%{REQUEST_URI} == '/alter18.php'">
Header always set Permissions-Policy "camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"
</If>
# Kamera auch auf links.php (🔗 GhostLinks: QR-Scanner im Browser, nichts wird gesendet)
<ElseIf "%{REQUEST_URI} == '/links.php'">
Header always set Permissions-Policy "camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"
</ElseIf>
# Mikrofon nur auf community.php (🎙 Sprachraum, GhostVoice Web) – überall sonst weiter gesperrt
<ElseIf "%{REQUEST_URI} == '/community.php'">
Header always set Permissions-Policy "camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()"
</ElseIf>
<Else>
Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"
</Else>
Header always set Cross-Origin-Opener-Policy "same-origin-allow-popups"
# Hinter nginx spricht Apache nur HTTP/1.1 – sonst kündigt mod_http2 „Upgrade: h2,h2c“ an, nginx reicht das weiter und HTTP/2-Clients
# (curl, API-Programme, Claude-Konnektoren) verwerfen die Antwort. Eigene Server-Blöcke mit „Protocols h2 …“ (Apache vorne) gelten weiter.
Protocols http/1.1
EOF
    a2enconf -q ghostnode-security >/dev/null

    local vh='*:80' extra='    Protocols h2 http/1.1'
    if [ "$FRONT" = nginx ]; then
        need_port "$BACKEND_PORT" apache2
        # Apache nur intern; nginx (vorne) reicht die echte Absender-IP und https weiter
        [ -f /etc/apache2/ports.conf.orig ] || cp /etc/apache2/ports.conf /etc/apache2/ports.conf.orig
        printf '# erzeugt von ghostnode-root.sh – Apache läuft hinter nginx\nListen 127.0.0.1:%s\n' "$BACKEND_PORT" > /etc/apache2/ports.conf
        a2enmod -q remoteip >/dev/null
        vh="127.0.0.1:$BACKEND_PORT"
        extra=$(printf '    RemoteIPHeader X-Forwarded-For\n    RemoteIPInternalProxy 127.0.0.1\n    SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on')
        for f in /etc/apache2/sites-available/ghostnode-hr.conf /etc/apache2/sites-available/ghostnode-bot.conf /etc/apache2/sites-available/ghostnode-turn.conf; do
            [ -f "$f" ] && { a2dissite -q "$(basename "$f" .conf)" >/dev/null 2>&1 || true; rm -f "$f"; }
        done
    fi
    cat > /etc/apache2/sites-available/ghostnode.conf <<EOF
# erzeugt von ghostnode-root.sh
<VirtualHost $vh>
    ServerName $DOMAIN
    ServerAlias www.$DOMAIN
$(declare -F zd_apache_alias_lines >/dev/null && zd_apache_alias_lines)
    DocumentRoot $WEB_DIR
    DirectoryIndex index.php index.html
$extra
    <Directory $WEB_DIR>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
        CGIPassAuth On
    </Directory>
    # Git-Daten, Werkzeuge, Daten und interne Doku (docs/ – Anleitungen mit 18+-Blöcken nur über hilfe.php) nie ausliefern (zusätzlich zur .htaccess)
    <DirectoryMatch "^$WEB_DIR/(\.git|data|inc|tools|server|ext|docs)(/|$)">
        Require all denied
    </DirectoryMatch>
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/ghostnode.sock|fcgi://localhost"
    </FilesMatch>
    <FilesMatch "^sozapi\.php$">
        SetHandler "proxy:unix:/run/php/ghostnode-sozapi.sock|fcgi://sozapi"
    </FilesMatch>
$(web_php_fehlt_lines)
    LimitRequestBody 73400320
    ErrorLog \${APACHE_LOG_DIR}/ghostnode-error.log
    CustomLog \${APACHE_LOG_DIR}/ghostnode-access.log combined
    # phpMyAdmin (geheimer Pfad, nur über pma.php) – Datei schreibt setup_pma, fehlt sie, passiert nichts
    IncludeOptional /etc/apache2/ghostnode-pma*.conf
    # 9.6: F-Droid-Paketquelle (nur statische Dateien, kein PHP) – Datei schreibt „ghostnode fdroid update“
    IncludeOptional /etc/apache2/ghostnode-fdroid*.conf
</VirtualHost>
EOF
    a2ensite -q ghostnode >/dev/null; a2dissite -q 000-default >/dev/null 2>&1 || true
    apache2ctl configtest >/dev/null 2>&1 || die "Apache-Konfiguration fehlerhaft: $(apache2ctl configtest 2>&1 | tail -3)"
    if [ "$FRONT" = nginx ]; then svc enable apache2; svc restart apache2; front_secret_ensure || true; nginx_site ghostnode "$DOMAIN www.$DOMAIN" "$BACKEND_PORT" web   # 🛡 Nachweis vor dem Block
    else svc enable apache2; svc reload apache2 2>/dev/null || svc restart apache2; fi
    ok "Apache: $DOMAIN → $WEB_DIR$([ "$FRONT" = nginx ] && echo " (über nginx → 127.0.0.1:$BACKEND_PORT)")"
}

sozapi_pool_text() {   # sozapi_pool_text POOL – wie der Pool der Webseite (Grenzen, Umgebung), eigener Socket, wenige Prozesse auf Abruf
    sed -e 's/^\[ghostnode\]$/[ghostnode-sozapi]/' -e 's|^listen = .*|listen = /run/php/ghostnode-sozapi.sock|' -e '/^pm[ .=]/d' "$1"
    printf '%s\n' 'pm = ondemand' 'pm.max_children = 6' 'pm.process_idle_timeout = 60s' 'pm.max_requests = 500'
}
web_sozapi_migrate() {   # eigener Pool + Apache-Zeile für sozapi.php bei „update“ nachziehen: idempotent, je geprüft, bei Fehler alter Stand
    command -v php >/dev/null 2>&1 || return 0
    local pv d pool new want snap site alt="" geaendert=0 i sock=${SOZAPI_SOCK:-/run/php/ghostnode-sozapi.sock}
    pv=$(php_ver); d=${PHP_POOL_DIR:-/etc/php/$pv/fpm/pool.d}; pool=$d/ghostnode.conf; new=$d/ghostnode-sozapi.conf
    [ -f "$pool" ] || return 0   # keine von uns eingerichtete Webseite
    want=$(sozapi_pool_text "$pool")
    if [ "$(cat "$new" 2>/dev/null)" != "$want" ]; then
        snap=$(mktemp); if [ -f "$new" ]; then cp -a "$new" "$snap"; else rm -f "$snap"; fi
        printf '%s\n' "$want" > "$new"; chmod 640 "$new"
        if tune_fpm_test "$pv" >/dev/null 2>&1; then rm -f "${snap}.alt"; if [ -f "$snap" ]; then mv "$snap" "${snap}.alt"; alt=${snap}.alt; fi; geaendert=1; svc reload "php$pv-fpm" >/dev/null 2>&1 || true; ok "PHP-FPM: eigener Pool für die Server-Schnittstelle"
        else
            if [ -f "$snap" ]; then cat "$snap" > "$new"; rm -f "$snap"; else rm -f "$new"; fi
            warn "PHP-FPM: eigener Pool für die Server-Schnittstelle nicht übernommen (php-fpm$pv -t schlug fehl, alter Stand bleibt)."; return 1
        fi
    fi
    site=${SOZAPI_SITE:-/etc/apache2/sites-available/ghostnode.conf}
    [ -f "$site" ] || return 0
    if grep -q 'ghostnode-sozapi\.sock' "$site"; then [ -z "$alt" ] || rm -f "$alt"; return 0; fi
    # erst umstellen, wenn der neue Pool wirklich lauscht – sonst bekäme die Server-Schnittstelle 503
    for ((i = 0; i < 20; i++)); do [ -S "$sock" ] && break; sleep "${SOZAPI_WARTE:-0.5}"; done
    if [ ! -S "$sock" ]; then
        if [ "$geaendert" = 1 ]; then
            if [ -n "$alt" ]; then cat "$alt" > "$new"; rm -f "$alt"; else rm -f "$new"; fi
            svc reload "php$pv-fpm" >/dev/null 2>&1 || true
        fi
        warn "PHP-FPM: der eigene Pool für die Server-Schnittstelle antwortet nicht ($sock) – Apache bleibt beim bisherigen Weg."; return 1
    fi
    [ -z "$alt" ] || rm -f "$alt"
    snap=$(mktemp); cp -a "$site" "$snap"
    awk '{ print } /SetHandler "proxy:unix:\/run\/php\/ghostnode\.sock/ { in_php = 1 }
        in_php && /<\/FilesMatch>/ { in_php = 0
            print "    <FilesMatch \"^sozapi\\.php$\">"
            print "        SetHandler \"proxy:unix:/run/php/ghostnode-sozapi.sock|fcgi://sozapi\""
            print "    </FilesMatch>" }' "$snap" > "$site.tmp"
    cat "$site.tmp" > "$site"; rm -f "$site.tmp"
    if grep -q 'ghostnode-sozapi\.sock' "$site" && apachectl configtest >/dev/null 2>&1; then rm -f "$snap"; svc reload apache2 >/dev/null 2>&1 || true; ok "Apache: Server-Schnittstelle über den eigenen Pool"
    else cat "$snap" > "$site"; rm -f "$snap"; warn "Apache: eigener Pool für die Server-Schnittstelle nicht eingetragen (alter Stand bleibt)."; return 1; fi
}
web_php_fehlt_lines() {   # fehlende .php-Dateien nicht an PHP-FPM geben („File not found.“): 404 über ErrorDocument wie jede fehlende Adresse
    # <If> wirkt nach <FilesMatch>; es greift nur, wenn es die Datei nicht gibt – vorhandene (auch mit PATH_INFO) laufen unverändert über PHP.
    # Gelesen: Apache-Doku „<If>“ und „Expressions“ (-f, REQUEST_FILENAME).
    cat <<'EOF'
    <If "%{REQUEST_FILENAME} =~ /\.php$/ && ! -f %{REQUEST_FILENAME}">
        SetHandler default-handler
    </If>
EOF
}
web_php_fehlt_migrate() {   # vorhandene Apache-Datei bei „update“ nachziehen: idempotent, configtest + Rückbau
    local site=${SOZAPI_SITE:-/etc/apache2/sites-available/ghostnode.conf} snap
    [ -f "$site" ] && grep -q 'ghostnode\.sock' "$site" || return 0   # keine von uns eingerichtete Webseite
    ! grep -qF -- '! -f %{REQUEST_FILENAME}' "$site" || return 0
    snap=$(mktemp) && cp -a "$site" "$snap" || return 1
    GN_NEU=$(web_php_fehlt_lines) awk '/^<\/VirtualHost>/ && !fertig { print ENVIRON["GN_NEU"]; fertig = 1 } { print }' "$snap" > "$site.tmp" && cat "$site.tmp" > "$site"
    rm -f "$site.tmp"
    if grep -qF -- '! -f %{REQUEST_FILENAME}' "$site" && apachectl configtest >/dev/null 2>&1; then
        rm -f "$snap"; svc reload apache2 >/dev/null 2>&1 || true; ok "Apache: fehlende PHP-Dateien zeigen die normale Fehlerseite"
    else cat "$snap" > "$site"; rm -f "$snap"; warn "Apache: Regel für fehlende PHP-Dateien nicht eingetragen (alter Stand bleibt)."; return 1; fi
}
setup_beweis_key() {   # Schlüsselpaar zum Versiegeln: öffentlich für die Webseite, privat nur root (tools/beweis-oeffnen.php); der private wird nie ersetzt
    local priv=$CONF_DIR/beweis.key pub=$CONF_DIR/beweis.pub
    ( umask 077; php -r 'if (!function_exists("sodium_crypto_box_keypair")) exit(1);
        $k = is_file($argv[1]) ? base64_decode(trim(file_get_contents($argv[1])), true) : sodium_crypto_box_keypair();
        if (!is_string($k) || strlen($k) !== 64) exit(1);
        if (!is_file($argv[1])) file_put_contents($argv[1], base64_encode($k) . "\n");
        file_put_contents($argv[2], base64_encode(sodium_crypto_box_publickey($k)) . "\n");' "$priv" "$pub" ) || { warn "Schlüssel zum Versiegeln nicht angelegt (PHP-Erweiterung sodium fehlt?)."; return 0; }
    chown root:root "$priv" 2>/dev/null || true; chmod 600 "$priv"; chown root:"$APP_USER" "$pub" 2>/dev/null || true; chmod 640 "$pub"
}

# HTTP/2 für unsere TLS-Server-Blöcke: nginx ≥ 1.25.1 → eigene Zeile „http2 on;“, ältere → „listen … ssl http2;“, unbekannte Version → nichts (wie bisher)
nginx_ver() { local v; v=$(nginx -v 2>&1 | sed -n 's#.*nginx/\([0-9]*\.[0-9]*\.[0-9]*\).*#\1#p' | head -1); echo "$v"; }
nginx_h2_mode() {   # → new | old | unknown
    local v maj min pat; v=$(nginx_ver); [ -n "$v" ] || { echo unknown; return 0; }
    IFS=. read -r maj min pat <<<"$v"
    if [ "$maj" -gt 1 ] || { [ "$maj" = 1 ] && { [ "$min" -gt 25 ] || { [ "$min" = 25 ] && [ "$pat" -ge 1 ]; }; }; }; then echo new; else echo old; fi
}
nginx_h2_listen() { [ "$(nginx_h2_mode)" = old ] && printf ' http2'; return 0; }   # Suffix für „listen 443 ssl“
nginx_h2_on() { [ "$(nginx_h2_mode)" = new ] && echo "    http2 on;"; return 0; }   # eigene Zeile direkt nach den listen-Zeilen
nginx_h2_migrate() {   # vorhandene, von uns erzeugte Server-Blöcke nachziehen (idempotent): nginx -t, bei Fehler alles zurück, Reload nur bei Änderung
    command -v nginx >/dev/null 2>&1 || return 0
    local mode f snap changed=0 why; mode=$(nginx_h2_mode); [ "$mode" != unknown ] || return 0
    snap=$(mktemp -d)
    for f in "${NGINX_SITES_DIR:-/etc/nginx/sites-available}"/*.conf; do
        [ -f "$f" ] && grep -q 'erzeugt von ghostnode-root.sh' "$f" 2>/dev/null && grep -qE '^[[:space:]]*listen .*443 ssl' "$f" || continue
        if [ "$mode" = new ]; then grep -qE '^[[:space:]]*http2 on;' "$f" && continue; else grep -qE 'listen .*443 ssl[^;]* http2' "$f" && continue; fi
        cp -a "$f" "$snap/$(basename "$f")"
        if [ "$mode" = new ]; then
            # nach dem letzten listen-443-ssl-Block jedes Servers (außer dem Standard-Block, der nur ablehnt) „http2 on;“ einfügen
            awk '
                { buf[NR]=$0 }
                END { for (i=1;i<=NR;i++) { print buf[i]
                        if (buf[i] ~ /^[[:space:]]*listen .*443 ssl/ && buf[i] !~ /default_server/ && buf[i+1] !~ /^[[:space:]]*listen .*443 ssl/) { ind=buf[i]; sub(/listen.*/, "", ind); print ind "http2 on;" } } }' "$f" > "$f.tmp-h2" && cat "$f.tmp-h2" > "$f"; rm -f "$f.tmp-h2"
        else sed -i -E '/^[[:space:]]*listen .*443 ssl/ { /default_server/! s/ ssl;/ ssl http2;/ }' "$f"; fi
        cmp -s "$f" "$snap/$(basename "$f")" && { rm -f "$snap/$(basename "$f")"; continue; }   # Standard-Block u. Ä.: nichts zu tun
        changed=1
    done
    if [ "$changed" = 1 ]; then
        if why=$(nginx -t 2>&1); then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || warn "nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"; ok "nginx: HTTP/2 in den Server-Blöcken eingeschaltet"
        else for f in "$snap"/*; do cp -a "$f" "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/$(basename "$f")"; done
            warn "nginx: HTTP/2 nicht eingeschaltet (nginx -t schlug fehl, alter Stand ist zurück): $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"; fi
    fi
    rm -rf "$snap"
}
nginx_upgrade_migrate() {   # vorhandene, von uns erzeugte Blöcke: „proxy_hide_header Upgrade;“ nach jedem „proxy_set_header Connection "";“ (idempotent, nginx -t + Rückbau)
    command -v nginx >/dev/null 2>&1 || return 0
    local f snap changed=0 why; snap=$(mktemp -d)
    for f in "${NGINX_SITES_DIR:-/etc/nginx/sites-available}"/*.conf; do
        [ -f "$f" ] && grep -q 'erzeugt von ghostnode-root.sh' "$f" 2>/dev/null && grep -q 'proxy_set_header Connection "";' "$f" || continue
        grep -q 'proxy_hide_header Upgrade;' "$f" && continue
        cp -a "$f" "$snap/$(basename "$f")"
        sed -i 's/^\([[:space:]]*\)proxy_set_header Connection "";$/&\n\1proxy_hide_header Upgrade;/' "$f"
        cmp -s "$f" "$snap/$(basename "$f")" && { rm -f "$snap/$(basename "$f")"; continue; }
        changed=1
    done
    if [ "$changed" = 1 ]; then
        if why=$(nginx -t 2>&1); then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || warn "nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"; ok "nginx: „Upgrade“ vom Hintergrund-Server wird ausgeblendet (HTTP/2-Antworten kommen vollständig an)"
        else for f in "$snap"/*; do cp -a "$f" "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/$(basename "$f")"; done
            warn "nginx: Upgrade-Kopfzeile nicht ausgeblendet (nginx -t schlug fehl, alter Stand ist zurück): $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"; fi
    fi
    rm -rf "$snap"
}
nginx_con_migrate() {   # vorhandene Web-Blöcke: alte Adresse /con.php → /conplan.php (Datei umbenannt, „con“ ist unter Windows reserviert); idempotent, nginx -t + Rückbau
    command -v nginx >/dev/null 2>&1 || return 0
    local f snap changed=0 why; snap=$(mktemp -d)
    for f in "${NGINX_SITES_DIR:-/etc/nginx/sites-available}"/*.conf; do
        [ -f "$f" ] && grep -q 'erzeugt von ghostnode-root.sh' "$f" 2>/dev/null && grep -qE '^[[:space:]]*location /live/ \{' "$f" || continue
        grep -q 'location = /con.php' "$f" && continue
        cp -a "$f" "$snap/$(basename "$f")"
        sed -i 's/^\([[:space:]]*\)location \/live\/ {$/\1location = \/con.php { return 301 \/conplan.php$is_args$args; }\n&/' "$f"
        cmp -s "$f" "$snap/$(basename "$f")" && { rm -f "$snap/$(basename "$f")"; continue; }
        changed=1
    done
    if [ "$changed" = 1 ]; then
        if why=$(nginx -t 2>&1); then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || warn "nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"; ok "nginx: /con.php leitet auf /conplan.php weiter"
        else for f in "$snap"/*; do cp -a "$f" "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/$(basename "$f")"; done
            warn "nginx: Weiterleitung /con.php nicht eingerichtet (nginx -t schlug fehl, alter Stand ist zurück): $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"; fi
    fi
    rm -rf "$snap"
}
nginx_data_migrate() {   # vorhandene Web-Blöcke: data/ nie ausliefern (DB, Schlüssel, Ausweis-Kopien – Verteidigung in der Tiefe zu data/.htaccess); idempotent, nginx -t + Rückbau
    command -v nginx >/dev/null 2>&1 || return 0
    local f snap changed=0 why; snap=$(mktemp -d)
    for f in "${NGINX_SITES_DIR:-/etc/nginx/sites-available}"/*.conf; do
        [ -f "$f" ] && grep -q 'erzeugt von ghostnode-root.sh' "$f" 2>/dev/null && grep -qE '^[[:space:]]*location /live/ \{' "$f" || continue
        grep -q 'location ^~ /data/ { return 404; }' "$f" && continue
        cp -a "$f" "$snap/$(basename "$f")"
        sed -i 's/^\([[:space:]]*\)location \/live\/ {$/\1location ^~ \/data\/ { return 404; }\n&/' "$f"
        cmp -s "$f" "$snap/$(basename "$f")" && { rm -f "$snap/$(basename "$f")"; continue; }
        changed=1
    done
    if [ "$changed" = 1 ]; then
        if why=$(nginx -t 2>&1); then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || warn "nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"; ok "nginx: data/ wird nie ausgeliefert (404)"
        else for f in "$snap"/*; do cp -a "$f" "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/$(basename "$f")"; done
            warn "nginx: Sperre für /data/ nicht eingerichtet (nginx -t schlug fehl, alter Stand ist zurück): $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"; fi
    fi
    rm -rf "$snap"
}
# 🛡 Nachweis „Anfrage kam über das öffentliche nginx“ (Härtung GhostVPN, 2026-12-18). Apache lauscht auf 127.0.0.1:$BACKEND_PORT und übernimmt
# per mod_remoteip die Absender-Adresse aus X-Forwarded-For – ein Prozess auf dem Server selbst (Container, anderer Dienst, SSRF mit setzbaren
# Köpfen) könnte Apache direkt ansprechen und sich als GhostVPN-Gerät (10.77.0.x) ausgeben. Darum setzt nginx in jedem Weg zur Webseite den Kopf
# X-GN-Front mit einem Geheimnis (überschreibt einen vom Browser gesendeten gleichnamigen Kopf); die Webseite (inc/modules/ghostvpn.php,
# vpn_front_ok) erkennt eine VPN-Adresse nur mit passendem Kopf (hash_equals), sonst nie (fail closed). Kein Unix-Socket: Apache kann nicht auf
# einem Unix-Socket lauschen (Listen kennt nur Adresse:Port), und der Kopf deckt alle Wege (Haupt-Block, Zweit-Domain, Login-IP, Sylvan-Alias) ab.
#   $CONF_DIR/front.key          64 Hex-Zeichen, root:<Web-Benutzer> 0640 – liest nur PHP (nie Git, Protokoll, argv, Bildschirm)
#   $CONF_DIR/front-nginx.conf   „proxy_set_header X-GN-Front "…";“, root 0600 – nginx liest seine Konfiguration als root (include im location-Block)
front_secret_ensure() {   # Geheimnis einmal zufällig erzeugen (32 Byte aus /dev/urandom, nie über argv), Rechte jedes Mal; FRONT_CHANGED=1, wenn das Include neu ist
    local key=${GN_FRONT_KEY:-$CONF_DIR/front.key} inc=${GN_FRONT_NGINX:-$CONF_DIR/front-nginx.conf} s='' want
    FRONT_CHANGED=0
    install -d -m 0750 "${key%/*}" 2>/dev/null || true
    [ -f "$key" ] && [ ! -L "$key" ] && s=$(head -c 200 "$key" 2>/dev/null | tr -d '\n')
    if ! [[ "$s" =~ ^[0-9a-f]{64}$ ]]; then
        [ -e "$key" ] && warn "Nachweis „über nginx“: $key war unbrauchbar – wird neu erzeugt."
        rm -f "$key.tmp"
        s=$( (umask 077; head -c 32 /dev/urandom | od -An -v -tx1 | tr -d ' \n') 2>/dev/null ) || s=''
        [[ "$s" =~ ^[0-9a-f]{64}$ ]] || { warn "Nachweis „über nginx“ konnte nicht erzeugt werden – GhostVPN zählt bis dahin nicht (normale Anmeldung mit 2FA geht weiter)."; return 1; }
        ( umask 077; printf '%s\n' "$s" > "$key.tmp" ) && mv -f "$key.tmp" "$key" || { rm -f "$key.tmp"; warn "Nachweis „über nginx“: $key nicht schreibbar."; return 1; }
        ok "Nachweis „über nginx“ für GhostVPN erzeugt ($key – steht nie auf dem Bildschirm)"
    fi
    chown root:"$APP_USER" "$key" 2>/dev/null || true; chmod 0640 "$key"
    want=$(printf '# erzeugt von ghostnode-root.sh – Nachweis „Anfrage kam über nginx“ für die Webseite (nie ausgeben, nie in Git; nur root)\nproxy_set_header X-GN-Front "%s";' "$s")
    if [ ! -f "$inc" ] || [ -L "$inc" ] || [ "$(cat "$inc" 2>/dev/null)" != "$want" ]; then
        rm -f "$inc.tmp"; ( umask 077; printf '%s\n' "$want" > "$inc.tmp" ) && mv -f "$inc.tmp" "$inc" || { rm -f "$inc.tmp"; warn "Nachweis „über nginx“: $inc nicht schreibbar."; return 1; }
        FRONT_CHANGED=1
    fi
    chown root:root "$inc" 2>/dev/null || true; chmod 0600 "$inc"
    return 0
}
front_nginx_line() {   # Zeile für einen proxy-Block zur Webseite (Apache): Nachweis-Include; fehlt er (alter Stand), wird ein vom Browser gesendeter Kopf geleert
    local inc=${GN_FRONT_NGINX:-$CONF_DIR/front-nginx.conf}
    if [ -s "$inc" ]; then echo "        include $inc;"; else echo '        proxy_set_header X-GN-Front "";'; fi
}
nginx_front_migrate() {   # vorhandene, von uns erzeugte Blöcke: Nachweis in jedem Weg zur Webseite (proxy_pass auf Apache + X-Real-IP) – idempotent, nginx -t + Rückbau
    command -v nginx >/dev/null 2>&1 || return 0
    local f b snap changed=0 why line be="http://127.0.0.1:${BACKEND_PORT:-18080};"
    front_secret_ensure || true
    [ "${FRONT_CHANGED:-0}" = 1 ] && changed=1
    line=$(front_nginx_line); line=${line#"${line%%[![:space:]]*}"}
    snap=$(mktemp -d)
    for f in "${NGINX_SITES_DIR:-/etc/nginx/sites-available}"/*.conf; do
        [ -f "$f" ] && grep -q 'erzeugt von ghostnode-root.sh' "$f" 2>/dev/null && grep -qF "proxy_pass $be" "$f" || continue
        b=${f##*/}; cp -a "$f" "$snap/$b"
        # alte Nachweis-Zeilen weg, dann je location mit proxy_pass auf Apache direkt nach „X-Real-IP $remote_addr“ die aktuelle Zeile (gleiche Einrückung)
        awk -v be="$be" -v add="$line" '
            /^[[:space:]]*location[[:space:]]/ { pp = "" }
            /^[[:space:]]*proxy_pass[[:space:]]/ { pp = $0; sub(/^[[:space:]]*proxy_pass[[:space:]]+/, "", pp) }
            /^[[:space:]]*proxy_set_header X-GN-Front / || /^[[:space:]]*include [^;]*front-nginx\.conf;[[:space:]]*$/ { next }
            { print }
            /^[[:space:]]*proxy_set_header X-Real-IP \$remote_addr;/ && pp == be { ind = $0; sub(/[^[:space:]].*$/, "", ind); print ind add }' "$snap/$b" > "$f.tmp-front" && cat "$f.tmp-front" > "$f"
        rm -f "$f.tmp-front"
        cmp -s "$f" "$snap/$b" && { rm -f "$snap/$b"; continue; }
        changed=1
    done
    if [ "$changed" = 1 ]; then
        if why=$(nginx -t 2>&1); then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || warn "nginx ließ sich nicht neu laden – bitte prüfen: nginx -t"; ok "nginx: Nachweis „über nginx“ in allen Wegen zur Webseite (GhostVPN zählt nur so)"
        else for f in "$snap"/*; do [ -f "$f" ] && cp -a "$f" "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/${f##*/}"; done
            warn "nginx: Nachweis „über nginx“ nicht eingerichtet (nginx -t schlug fehl, alter Stand ist zurück – GhostVPN zählt bis dahin nicht): $(printf '%s' "$why" | grep -v 'X-GN-Front' | tail -2 | tr '\n' ' ' | cut -c1-200)"; fi
    fi
    rm -rf "$snap"
}
# Standard-Blöcke: was zu keinem Namen passt (IP-Adresse, fremder Host), darf nie der erste Server-Block beantworten – sonst verriete die
# Antwort (Weiterleitung, Zertifikat) eine Domain, die nur dort steht. Eigene Blöcke nur, solange kein anderer default_server da ist
# (z. B. Pterodactyl-Panel); schlägt „nginx -t“ fehl, werden sie wieder entfernt.
#   443: Handshake ablehnen; altes nginx (< 1.19.4) kennt das nicht → eigenes, namenloses Zertifikat und 444.
#   80:  444 (ACME bleibt bedient) – nur mit Hauptzertifikat: ohne HTTPS ist die Webseite auch über die IP-Adresse erreichbar.
nginx_default_da() {   # nginx_default_da PORT → 0 = für *:PORT gibt es schon einen default_server (Blöcke einzelner IPs zählen nicht)
    local ng=${MS_NGINX_DIR:-/etc/nginx}
    { grep -Rhs '^[[:space:]]*listen' "$ng/sites-enabled/" "$ng/conf.d/" || true; } \
        | grep -E "^[[:space:]]*listen[[:space:]]+(0\.0\.0\.0:|\*:|\[::\]:)?$1[[:space:]][^;]*default_server" >/dev/null
}
nginx_default_block() {   # nginx_default_block NAME (Inhalt auf stdin) → 0 = geschrieben und gültig
    local ng=${MS_NGINX_DIR:-/etc/nginx} f
    f="$ng/sites-available/$1.conf"
    cat > "$f" && ln -sf "$f" "$ng/sites-enabled/$1.conf" || return 1
    nginx -t >/dev/null 2>&1 || { rm -f "$ng/sites-enabled/$1.conf" "$f"; return 1; }
}
nginx_standard_bloecke() {
    local ng=${MS_NGINX_DIR:-/etc/nginx} v6='' main=${GN_MAIN_CERT:-/etc/letsencrypt/live/ghostnode} dir=${CONF_DIR:-/etc/ghostnode} kopf='# erzeugt von ghostnode-root.sh – unbekannte Namen'
    [ -s /proc/net/if_inet6 ] && v6=1
    install -d -m 0755 "$ng/sites-available" "$ng/sites-enabled" 2>/dev/null || true
    if [ ! -f "$ng/sites-available/00-ghostnode-default-tls.conf" ] && ! nginx_default_da 443; then
        { echo "$kopf auf HTTPS ablehnen"; echo "server {"; echo "    listen 443 ssl default_server;"
          [ -n "$v6" ] && echo "    listen [::]:443 ssl default_server;"; echo "    server_name _;"; echo "    ssl_reject_handshake on;"; echo "}"; } \
            | nginx_default_block 00-ghostnode-default-tls || {
            if { [ -s "$dir/nginx-leer.pem" ] && [ -s "$dir/nginx-leer.key" ]; } || { install -d -m 0750 "$dir" && ( umask 077; openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
                    -subj /CN=invalid -keyout "$dir/nginx-leer.key" -out "$dir/nginx-leer.pem" >/dev/null 2>&1 ); }; then
                { echo "$kopf auf HTTPS abweisen"; echo "server {"; echo "    listen 443 ssl default_server;"
                  [ -n "$v6" ] && echo "    listen [::]:443 ssl default_server;"; echo "    server_name _;"
                  echo "    ssl_certificate $dir/nginx-leer.pem;"; echo "    ssl_certificate_key $dir/nginx-leer.key;"; echo "    return 444;"; echo "}"; } \
                    | nginx_default_block 00-ghostnode-default-tls || true
            fi; }
    fi
    if [ ! -s "$main/fullchain.pem" ] || [ ! -s "$main/privkey.pem" ]; then
        rm -f "$ng/sites-enabled/00-ghostnode-default-http.conf" "$ng/sites-available/00-ghostnode-default-http.conf"
    elif [ ! -f "$ng/sites-available/00-ghostnode-default-http.conf" ] && ! nginx_default_da 80; then
        { echo "$kopf auf HTTP abweisen"; echo "server {"; echo "    listen 80 default_server;"
          [ -n "$v6" ] && echo "    listen [::]:80 default_server;"; echo "    server_name _;"
          echo "    location /.well-known/acme-challenge/ { root ${MS_ACME:-/var/www/letsencrypt}; }"; echo "    location / { return 444; }"; echo "}"; } \
            | nginx_default_block 00-ghostnode-default-http || true
    fi
}

# nginx als Reverse Proxy vorne: ein Server-Block je Name, Ziel = interner Port (Apache, Bot, HypeRate, Panel-Zuweisung)
nginx_site() {   # nginx_site NAME "HOSTS" PORT web|sse|plain|redirect|static|upload – schreibt HTTP + (mit Zertifikat) HTTPS selbst (static: PORT = Ordner)
    local name=$1 hosts=$2 port=$3 kind=$4 f=/etc/nginx/sites-available/$1.conf up
    up=$port; [[ "$up" == *:* ]] || up="127.0.0.1:$up"
    command -v nginx >/dev/null || { apt-get install -y -qq nginx >/dev/null; rm -f /etc/nginx/sites-enabled/default; }
    nginx_standard_bloecke
    # merken, damit „certs“ alle Blöcke mit HTTPS neu schreiben kann
    install -d -m 0750 "$CONF_DIR"; touch "$CONF_DIR/nginx-sites"
    grep -v "^$name|" "$CONF_DIR/nginx-sites" > "$CONF_DIR/nginx-sites.tmp" || true
    printf '%s|%s|%s|%s\n' "$name" "$hosts" "$port" "$kind" >> "$CONF_DIR/nginx-sites.tmp"; mv "$CONF_DIR/nginx-sites.tmp" "$CONF_DIR/nginx-sites"
    install -d -m 0755 /var/www/letsencrypt
    local cert=/etc/letsencrypt/live/ghostnode v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    local tls=""; [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] && tls=1
    body() {   # Inhalt eines Server-Blocks (gleich für HTTP ohne Zertifikat und HTTPS)
        if [ "$kind" = redirect ]; then echo "    location / { return 302 https://$DOMAIN\$request_uri; }"; return; fi
        if [ "$kind" = upload ]; then upl_nginx_body "$port"; return; fi   # 📤 GhostDrop (Block gn-upload): nur statische Dateien, PORT = Ordner
        if [ "$kind" = static ]; then   # ⬆️ Freigabe-Seite: nur statische Dateien von root (kein PHP, kein Proxy), strenge CSP, nie in einem Rahmen
            echo "    access_log /var/log/nginx/$name.access.log;"; echo "    error_log /var/log/nginx/$name.error.log;"
            echo "    root $port;"; echo "    index index.html;"; echo "    autoindex off;"; echo "    client_max_body_size 1k;"; echo "    server_tokens off;"
            echo "    add_header Content-Security-Policy \"default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self' https://$DOMAIN; base-uri 'none'; form-action 'none'; frame-ancestors 'none'\" always;"
            echo "    add_header X-Frame-Options \"DENY\" always;"; echo "    add_header X-Content-Type-Options \"nosniff\" always;"
            echo "    add_header Referrer-Policy \"no-referrer\" always;"; echo "    add_header Cache-Control \"no-store\" always;"
            echo "    add_header Cross-Origin-Opener-Policy \"same-origin\" always;"; echo "    add_header X-Robots-Tag \"noindex\" always;"
            echo "    add_header Permissions-Policy \"publickey-credentials-get=(self), publickey-credentials-create=(self), camera=(), microphone=(), geolocation=()\" always;"
            echo "    location / { limit_except GET HEAD { deny all; } try_files \$uri =404; }"
            echo "    location ~ /\\. { deny all; }"
            return
        fi
        echo "    access_log /var/log/nginx/$name.access.log;"; echo "    error_log /var/log/nginx/$name.error.log;"
        echo "    client_max_body_size 70m;"
        if [ "$kind" = web ]; then   # Live-Dienst (WebSocket) auf derselben Domain
            echo "    location /live/ {"
            echo "        proxy_pass http://127.0.0.1:$LIVE_PORT;"
            echo "        proxy_http_version 1.1;"
            echo "        proxy_set_header Upgrade \$http_upgrade;"
            echo "        proxy_set_header Connection \"upgrade\";"
            echo "        proxy_set_header Host \$host;"
            echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
            echo "        proxy_read_timeout 3600s;"
            echo "        proxy_send_timeout 3600s;"
            echo "    }"
            echo "    location = /con.php { return 301 /conplan.php\$is_args\$args; }"   # alte Adresse (Datei heißt wegen Windows jetzt conplan.php)
            echo "    location ^~ /data/ { return 404; }"   # Verteidigung in der Tiefe: data/ (DB, Schlüssel, Ausweis-Kopien) nie ausliefern – zusätzlich zu data/.htaccess
        fi
        if [ "$kind" = web ] && [ -n "${WEB_DIR:-}" ]; then   # 9.3: Fehlerseiten, die auch ohne PHP/Apache erscheinen (errors/*.html, reines HTML)
            echo "    error_page 400 /__gn_err/400.html;"; echo "    error_page 401 /__gn_err/401.html;"; echo "    error_page 403 /__gn_err/403.html;"; echo "    error_page 404 /__gn_err/404.html;"; echo "    error_page 408 /__gn_err/408.html;"; echo "    error_page 429 /__gn_err/429.html;"   # nur von nginx selbst erzeugte Fehler (proxy_intercept_errors bleibt aus: JSON-Clients der Dienste bekommen kein HTML)
            echo "    error_page 413 /__gn_err/413.html;"; echo "    error_page 500 /__gn_err/500.html;"; echo "    error_page 502 /__gn_err/502.html;"
            echo "    error_page 503 /__gn_err/503.html;"; echo "    error_page 504 /__gn_err/504.html;"
            echo "    location ^~ /__gn_err/ { internal; alias $WEB_DIR/errors/; add_header Cache-Control \"no-store\" always; add_header X-Robots-Tag \"noindex\" always; }"
        fi
        echo "    location / {"
        echo "        proxy_pass http://$up;"
        echo "        proxy_http_version 1.1;"
        echo "        proxy_set_header Host \$host;"
        echo "        proxy_set_header X-Real-IP \$remote_addr;"
        [ "$kind" = web ] && front_nginx_line   # 🛡 Nachweis „über nginx“ nur zur Webseite (nie an Bot, HypeRate, Panel …)
        echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
        echo "        proxy_set_header X-Forwarded-Proto \$scheme;"
        echo "        proxy_set_header Connection \"\";"
        echo "        proxy_hide_header Upgrade;"   # „Upgrade: h2c“ vom Hintergrund-Server ist unter HTTP/2 verboten (Antwort käme leer an)
        if [ "$kind" = sse ]; then echo "        proxy_buffering off;"; echo "        proxy_cache off;"; echo "        proxy_read_timeout 3600s;"; echo "        gzip off;"
        else echo "        proxy_read_timeout 120s;"
            # ⚡ ghostnode tempo an brotli: nginx komprimiert selbst (sonst liefert Apache schon gzip und Brotli käme nie zum Zug)
            [ "$kind" != redirect ] && [ -e "${TEMPO_BROTLI_CONF:-/etc/nginx/conf.d/90-ghostnode-tempo-brotli.conf}" ] && echo '        proxy_set_header Accept-Encoding "";'
        fi
        echo "    }"
    }
    {
        echo "# erzeugt von ghostnode-root.sh – HTTP$([ -n "$tls" ] && echo ' → HTTPS') für: $hosts (nicht von Hand ändern, wird bei install/certs neu geschrieben)"
        echo "server {"
        echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
        echo "    server_name $hosts;"
        echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
        if [ -n "$tls" ]; then echo "    location / { return 301 https://\$host\$request_uri; }"; else body; fi
        echo "}"
        if [ -n "$tls" ]; then
            echo "server {"
            echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
            echo "    server_name $hosts;"
            echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
            echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_cache shared:GhostNodeSSL:10m;"; echo "    ssl_session_timeout 1d;"
            echo "    add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always;"   # 9.4: mit Subdomains (HSTS_SUBDOMAINS=0 in setup.conf schaltet das ab)
            body
            echo "}"
        fi
    } > "$f"
    unset -f body
    ln -sf "$f" "/etc/nginx/sites-enabled/$name.conf"
    if ! nginx -t >/dev/null 2>&1; then
        # sofort zurücknehmen – nginx (und damit z. B. das Pterodactyl-Panel) läuft mit der alten Konfiguration weiter
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        rm -f "/etc/nginx/sites-enabled/$name.conf" "$f"
        die "nginx-Konfiguration fehlerhaft ($name) – zurückgenommen, nichts verändert: $why"
    fi
    if is_active nginx; then svc reload nginx 2>/dev/null || svc restart nginx; else svc enable nginx 2>/dev/null || true; svc restart nginx; fi   # z. B. frisch installiert, während Apache noch auf 80 lag
}
nginx_refresh() {   # alle gemerkten Blöcke neu schreiben (z. B. nach neuem Zertifikat → HTTPS überall)
    [ -f "$CONF_DIR/nginx-sites" ] || return 0
    local n h p k
    while IFS='|' read -r n h p k; do [ -n "$n" ] && [ -f "/etc/nginx/sites-available/$n.conf" ] && nginx_site "$n" "$h" "$p" "$k"; done < <(cat "$CONF_DIR/nginx-sites")
    return 0
}

proxy_vhost() {   # proxy_vhost NAME HOST PORT [sse]
    local name=$1 host=$2 port=$3 sse=${4:-}
    if [ "$FRONT" = nginx ]; then nginx_site "$name" "$host" "$port" "${sse:-plain}"; return 0; fi
    cat > "/etc/apache2/sites-available/$name.conf" <<EOF
# erzeugt von ghostnode-root.sh
<VirtualHost *:80>
    ServerName $host
    ProxyPreserveHost On
    ProxyRequests Off
    # echte Absender-IP fest setzen (nicht vom Browser übernehmen) – für Limits je IP
    RequestHeader set X-Real-IP "%{REMOTE_ADDR}s"
    RequestHeader set X-Forwarded-Proto "https"
$( [ -n "$sse" ] && printf '    # Server-Sent Events: nicht puffern, nicht komprimieren, lange offen halten\n    SetEnv no-gzip 1\n    ProxyTimeout 3600\n    ProxyPass / http://127.0.0.1:%s/ flushpackets=on keepalive=On\n' "$port" || printf '    ProxyTimeout 60\n    ProxyPass / http://127.0.0.1:%s/\n' "$port" )
    ProxyPassReverse / http://127.0.0.1:$port/
    ErrorLog \${APACHE_LOG_DIR}/$name-error.log
    CustomLog \${APACHE_LOG_DIR}/$name-access.log combined
</VirtualHost>
EOF
    a2ensite -q "$name" >/dev/null
    apache2ctl configtest >/dev/null 2>&1 || die "Apache-Konfiguration fehlerhaft ($name): $(apache2ctl configtest 2>&1 | tail -3)"
    svc reload apache2 2>/dev/null || svc restart apache2
}
# <<< gn-web

# >>> gn-weblogs (Zugriffs-/Fehlerprotokolle der GhostNode-Seiten in nginx: 14 Tage – Datenschutz; Tests: tools/tests/server_root_test.sh)
# Die Protokolle /var/log/nginx/ghostnode-*.log enthalten volle IP-Adressen. Das nginx-Paket rotiert mit „/var/log/nginx/*.log“ dieselben Dateien
# (Frist je nach Paket verschieden), ein zweiter Eintrag wäre für logrotate ein Fehler. „ignoreduplicates“ (logrotate ≥ 3.21) in unserer Datei, deren
# Name VOR „nginx“ sortiert: unsere Regel gilt für ghostnode-*.log, die Paketregel für den Rest (access.log, error.log – fail2ban unverändert).
WL_DIR=${WL_DIR:-/etc/logrotate.d}
WL_CONF=${WL_CONF:-/etc/logrotate.conf}
WL_LOGS=${WL_LOGS:-/var/log/nginx}
WL_TAGE=14
WL_MARKE='# erzeugt von ghostnode-root.sh – GhostNode-Webprotokolle'
wl_datei() { echo "$WL_DIR/ghostnode-nginx"; }
wl_text() {
    cat <<EOF
$WL_MARKE (IP-Adressen): täglich, $WL_TAGE Tage, komprimiert. Eigene Regel gewünscht: erste Zeile entfernen, dann bleibt die Datei unangetastet.
$WL_LOGS/ghostnode-*.log {
	ignoreduplicates
	daily
	rotate $WL_TAGE
	maxage $WL_TAGE
	missingok
	compress
	delaycompress
	create 0640 www-data adm
	sharedscripts
	postrotate
		invoke-rc.d nginx rotate >/dev/null 2>&1 || true
	endscript
}
EOF
}
wl_version_ok() {   # logrotate ≥ 3.21 (ignoreduplicates)
    local v; v=$(logrotate --version 2>&1 </dev/null | sed -n 's/^logrotate \([0-9][0-9]*\.[0-9][0-9]*\).*/\1/p' | head -n 1)
    [ -n "$v" ] || return 1
    [ "${v%%.*}" -gt 3 ] || { [ "${v%%.*}" -eq 3 ] && [ "$((10#${v#*.}))" -ge 21 ]; }
}
wl_fehler() { logrotate -d "$WL_CONF" 2>&1 </dev/null | grep -E '^error:' | grep -E 'ghostnode-nginx|duplicate log entry for .*/ghostnode-|ignoreduplicates' | head -n 2; }   # -d ändert nichts
weblog_rotation() {   # idempotent; nie „die“
    local f tmp why; f=$(wl_datei)
    command -v nginx >/dev/null 2>&1 && [ -d "$WL_DIR" ] || return 0
    if [ -e "$f" ] && ! head -n 1 "$f" | grep -qF "$WL_MARKE"; then warn "Webprotokolle: $f ist von Hand angepasst – bleibt unverändert."; return 0; fi
    if ! command -v logrotate >/dev/null 2>&1; then warn "Webprotokolle: logrotate fehlt – ohne es werden die Protokolle nie gelöscht: apt-get install -y logrotate, dann ghostnode update"; return 0; fi
    if ! wl_version_ok; then warn "Webprotokolle: logrotate ist älter als 3.21 – eigene 14-Tage-Regel nicht möglich, es gilt die Regel des nginx-Pakets (prüfen: cat $WL_DIR/nginx)."; return 0; fi
    tmp=$(mktemp) || return 0; wl_text > "$tmp"
    if [ -f "$f" ] && cmp -s "$tmp" "$f"; then rm -f "$tmp"; return 0; fi
    install -m 0644 "$tmp" "$f"; rm -f "$tmp"
    why=$(wl_fehler) || true
    if [ -n "$why" ]; then rm -f "$f"; warn "Webprotokolle: logrotate lehnt die 14-Tage-Regel ab – wieder entfernt: $(printf '%s' "$why" | tr '\n' ' ' | cut -c1-240)"; return 0; fi
    ok "Webprotokolle (nginx, ghostnode-*.log): $WL_TAGE Tage, täglich, komprimiert ($f)"
}
weblog_check() {
    command -v nginx >/dev/null 2>&1 && [ -d "$WL_DIR" ] || return 0
    local f why; f=$(wl_datei)
    if [ ! -f "$f" ]; then warn "Webprotokolle: keine eigene 14-Tage-Regel ($f) – ghostnode update"; return 0; fi
    why=$(wl_fehler) || true
    if [ -n "$why" ]; then fail "Webprotokolle: logrotate meldet: $(printf '%s' "$why" | tr '\n' ' ' | cut -c1-240)"
    else ok "Webprotokolle mit IP-Adressen: eigene Löschregel ($f)"; fi
}
# <<< gn-weblogs
