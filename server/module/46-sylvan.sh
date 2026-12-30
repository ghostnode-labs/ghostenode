# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-sylvan: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-sylvan (Sylvan Club: WoltLab-Forum auf der alten Projekt-Domain – Tests lösen diesen Block heraus: tools/tests/sylvan_root_test.sh)
# Eigener Benutzer, eigener PHP-FPM-Pool (open_basedir), eigene MariaDB-Datenbank, eigener nginx-Block + Zertifikat, tägliches Backup.
# WoltLab Suite (kommerziell, Lizenz der Besitzerin) wird NICHT mitgeliefert: entweder das Installationspaket hochladen (install.php +
# WCFSetup.tar.gz nach $SYL_DIR) oder ein vorhandenes Forum übernehmen (ghostnode sylvan import). Die nginx-Regeln sind eigene, nach
# WoltLabs Dokumentation zur URL-Umschreibung (manual.woltlab.com, „URL-Umschreibung/nginx“) geschrieben.
# privat.<domain> / hr.<domain> (alte Rückfall-Adressen der Apps, apps/vrc-nexus/backend/servers.js) zeigen auf die Webseite bzw.
# die HypeRate-Weiterleitung dieses Servers.
SYL_CONF=${SYL_CONF:-$CONF_DIR/sylvan.conf}
SYL_SECRETS=${SYL_SECRETS:-$CONF_DIR/sylvan.env}
SYL_DIR=${SYL_DIR:-/var/www/sylvanclub}
SYL_STATE=${SYL_STATE:-/var/lib/ghostnode-sylvan}
SYL_USER=${SYL_USER:-sylvan}
SYL_SOCK=${SYL_SOCK:-/run/php/sylvan.sock}
SYL_PHP_DIR=${SYL_PHP_DIR:-$SYL_STATE/php}   # Container-PHP: Dockerfile, Pool, compose.yml
SYL_RUN_DIR=${SYL_RUN_DIR:-$SYL_STATE/run}   # Container-PHP: Socket (0750 sylvan:www-data)
SYL_SITE=${SYL_SITE:-ghostnode-sylvan.conf}
SYL_NGINX_DIR=${SYL_NGINX_DIR:-/etc/nginx}
SYL_LE_LIVE=${SYL_LE_LIVE:-/etc/letsencrypt/live}
SYL_CONF_VARS=(SYL_DOMAIN SYL_ALIAS SYL_PHPV SYL_PHP_FIX SYL_PHP_MODE SYL_DB_NAME SYL_DB_USER SYL_INSTALLED)

syl_installed() { [ -f "$SYL_CONF" ]; }
syl_load() {
    if [ -f "$SYL_CONF" ] && conf_source_ok "$SYL_CONF"; then . "$SYL_CONF"; fi
    if [ -f "$SYL_SECRETS" ]; then SYL_DB_PASS=$(sed -n "s/^SYL_DB_PASS='\([A-Za-z0-9]*\)'\$/\1/p" "$SYL_SECRETS" | head -1); fi
    SYL_DOMAIN=${SYL_DOMAIN:-sylvanclub.eu}; SYL_ALIAS=${SYL_ALIAS:-1}
    SYL_DB_NAME=${SYL_DB_NAME:-sylvan_wcf}; SYL_DB_USER=${SYL_DB_USER:-sylvan}; SYL_DB_PASS=${SYL_DB_PASS:-}
}
syl_save() {
    install -d -m 0750 "$CONF_DIR"; save_kv "$SYL_CONF" "${SYL_CONF_VARS[@]}"; chmod 640 "$SYL_CONF"
    ( umask 077; printf "# erzeugt von ghostnode-root.sh – Zugang des Forums zur eigenen Datenbank (nur root)\nSYL_DB_PASS='%s'\n" "$SYL_DB_PASS" > "$SYL_SECRETS.tmp" )
    mv "$SYL_SECRETS.tmp" "$SYL_SECRETS"; chmod 600 "$SYL_SECRETS"
}
syl_domain_ok() { mail_domain_ok "${1:-}" && [ "$1" != "${DOMAIN:-}" ] && [[ "$1" != *".${DOMAIN:-none.invalid}" ]]; }
syl_names() {   # alle Namen des Blocks: Domain, www., (Rückfall-Adressen der Apps)
    local n="$SYL_DOMAIN www.$SYL_DOMAIN"
    [ "${SYL_ALIAS:-1}" = 1 ] && n="$n privat.$SYL_DOMAIN hr.$SYL_DOMAIN"
    echo "$n"
}
syl_cert_dir() { echo "$SYL_LE_LIVE/$SYL_DOMAIN"; }
syl_tls() { local c; c=$(syl_cert_dir); [ -s "$c/fullchain.pem" ] && [ -s "$c/privkey.pem" ]; }
syl_cert_has() {   # syl_cert_has NAME – steht der Name im Zertifikat?
    openssl x509 -in "$(syl_cert_dir)/fullchain.pem" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2 | grep -x "$1" >/dev/null
}
syl_apps() {   # WoltLab-Anwendungen in Unterordnern (forum/, gallery/ …): Ordner mit eigener index.php – nur einfache Namen
    local d n
    [ -d "$SYL_DIR" ] || return 0
    for d in "$SYL_DIR"/*/; do
        n=$(basename "$d")
        [[ "$n" =~ ^[A-Za-z0-9_-]{1,40}$ ]] || continue
        case "$n" in acp|lib|log|tmp|cache|templates|language|attachments|images|icon|style|font|fonts|js|media_files|_data) continue ;; esac
        [ -f "$d/index.php" ] && echo "$n"
    done
    return 0
}

syl_sock() { if [ "${SYL_PHP_MODE:-host}" = docker ]; then echo "$SYL_RUN_DIR/php.sock"; else echo "$SYL_SOCK"; fi; }
syl_user_dirs() {
    id -u "$SYL_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir "$SYL_STATE" --shell /usr/sbin/nologin --user-group "$SYL_USER" \
        || die "Benutzer $SYL_USER ließ sich nicht anlegen."
    install -d -m 0755 -o "$SYL_USER" -g "$SYL_USER" "$SYL_DIR"
    install -d -m 0700 -o "$SYL_USER" -g "$SYL_USER" "$SYL_STATE" "$SYL_STATE/tmp" "$SYL_STATE/sessions"
    chmod 0711 "$SYL_STATE"   # nginx muss bis zum Socket-Ordner (run/) durchgehen dürfen, lesen kann es hier nichts
}
syl_php() {   # PHP-FPM + Erweiterungen, die WoltLab Suite verlangt – vom System, oder (feste Version, die das System nicht hat) als Container
    local v sys; sys=$(php_ver 2>/dev/null || true)
    v=${SYL_PHP_FIX:-}; [ -n "$v" ] || v=$sys   # --php=8.4: feste Version (WoltLab unterstützt nicht jede neue PHP-Version)
    [ -n "$v" ] || { install_quiet php-cli || die "PHP fehlt und ließ sich nicht installieren."; v=$(php_ver); sys=$v; }
    dpkg --compare-versions "$v" ge 8.1 || die "WoltLab Suite braucht PHP ≥ 8.1 (hier: $v)."
    syl_user_dirs
    local cand=""; [ "$v" = "$sys" ] || cand=$(apt-cache policy "php$v-fpm" 2>/dev/null | awk '/Candidate:/{print $2}')
    if [ "$v" != "$sys" ] && { [ -z "$cand" ] || [ "$cand" = "(none)" ]; }; then
        syl_php_docker "$v"; return
    fi
    syl_php_docker_off
    local p=php$v
    install_quiet "$p-fpm" "$p-mysql" "$p-mbstring" "$p-xml" "$p-intl" "$p-curl" "$p-zip" "$p-gd" "$p-gmp" || die "PHP-Pakete für das Forum ($p-fpm, $p-mysql …) ließen sich nicht installieren."
    install_quiet "$p-imagick" >/dev/null 2>&1 || true   # optional (bessere Bildverarbeitung), WoltLab nimmt sonst GD
    local pool=/etc/php/$v/fpm/pool.d/sylvan.conf new
    new=$(SYL_PHP_MODE=host syl_pool_text)
    if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool"; chmod 644 "$pool"
        if is_active "$p-fpm"; then svc reload "$p-fpm" 2>/dev/null || svc restart "$p-fpm"; fi
    fi
    syl_host_pool_off "$v"
    svc enable "$p-fpm"; is_active "$p-fpm" || svc restart "$p-fpm"
    SYL_PHPV=$v; SYL_PHP_MODE=host
    ok "PHP $v: eigener Pool „sylvan“ (Benutzer $SYL_USER, nur $SYL_DIR)"
}
syl_host_pool_off() {   # syl_host_pool_off [AUSSER-VERSION] – Pools „sylvan“ anderer System-PHP-Versionen entfernen
    local f d ver
    for f in /etc/php/*/fpm/pool.d/sylvan.conf; do
        [ -f "$f" ] || continue
        d=${f%/fpm/pool.d/sylvan.conf}; ver=${d##*/}
        [ "$ver" = "${1:-}" ] && continue
        rm -f "$f"; svc reload "php$ver-fpm" 2>/dev/null || true
    done
}
syl_pool_text() {   # Pool „sylvan“; im Container ohne Benutzerwechsel (läuft schon als sylvan), Socket-Ordner schützt der Host (0750 sylvan:www-data)
    printf '%s\n' "; erzeugt von ghostnode-root.sh – Sylvan Club (WoltLab-Forum), eigener Benutzer und Socket" "[sylvan]"
    if [ "${SYL_PHP_MODE:-host}" = docker ]; then printf '%s\n' "listen = $(syl_sock)" "listen.mode = 0666" "clear_env = yes" "catch_workers_output = yes" "decorate_workers_output = no"
    else printf '%s\n' "user = $SYL_USER" "group = $SYL_USER" "listen = $(syl_sock)" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660"; fi
    printf '%s\n' "pm = ondemand" "pm.max_children = 12" "pm.process_idle_timeout = 60s" "pm.max_requests = 500" \
        "php_admin_value[open_basedir] = $SYL_DIR:$SYL_STATE/tmp:$SYL_STATE/sessions:/etc/ssl/certs:/usr/share/zoneinfo:/dev/urandom" \
        "php_admin_value[upload_tmp_dir] = $SYL_STATE/tmp" "php_admin_value[sys_temp_dir] = $SYL_STATE/tmp" "php_admin_value[session.save_path] = $SYL_STATE/sessions" \
        "php_admin_value[upload_max_filesize] = 64M" "php_admin_value[post_max_size] = 70M" "php_admin_value[memory_limit] = 256M" \
        "php_admin_value[max_execution_time] = 120" "php_admin_value[date.timezone] = ${TZ_NAME:-Europe/Berlin}" \
        "php_admin_flag[expose_php] = off" "php_admin_flag[display_errors] = off" "php_admin_value[session.cookie_secure] = 1" \
        "php_admin_value[pdo_mysql.default_socket] = /run/mysqld/mysqld.sock" "php_admin_value[mysqli.default_socket] = /run/mysqld/mysqld.sock"
}

# ---- PHP-Version, die das System nicht hat (z. B. 8.4 auf Ubuntu 26.04): offizielles PHP-Abbild (fest per Prüfsumme) + WoltLabs Erweiterungen.
# Läuft als Benutzer sylvan, ohne Rechte (cap_drop ALL, no-new-privileges), sieht nur Forum-Ordner, Zwischenordner, MariaDB-Socket.
syl_php_base() {   # syl_php_base VERSION → Basis-Abbild (fest) oder Rückgabe 1
    case "$1" in
        8.4) echo "php:8.4-fpm-bookworm@sha256:54ce0ded7582385bf6b522aff920d2eff5ec60da9476d8c52ce6aa69c9c5c7cb" ;;   # 8.4.28 (2026-11)
        *) return 1 ;;
    esac
}
syl_dockerfile_text() {   # syl_dockerfile_text BASIS
    printf '%s\n' "# erzeugt von ghostnode-root.sh – PHP für den Sylvan Club (WoltLab-Erweiterungen); Basis fest per Prüfsumme" "FROM $1" \
        'RUN set -eux; apt-get update; apt-get install -y --no-install-recommends libicu-dev libgmp-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev; \' \
        '    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \' \
        '    docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli intl gmp zip gd exif opcache; \' \
        '    rm -rf /var/lib/apt/lists/* /usr/local/etc/php-fpm.d/*'
}
syl_compose_text() {   # syl_compose_text ABBILD UID GID
    cat <<EOF
# erzeugt von ghostnode-root.sh – PHP $SYL_PHPV für den Sylvan Club (nicht von Hand ändern; neu: ghostnode sylvan install)
services:
  php:
    image: $1
    restart: unless-stopped
    user: "$2:$3"
    command: ["php-fpm", "-F", "-y", "/usr/local/etc/php-fpm.d/00-global.conf"]
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    volumes:
      - $SYL_DIR:$SYL_DIR
      - $SYL_STATE/tmp:$SYL_STATE/tmp
      - $SYL_STATE/sessions:$SYL_STATE/sessions
      - $SYL_RUN_DIR:$SYL_RUN_DIR
      - $SYL_PHP_DIR/fpm.d:/usr/local/etc/php-fpm.d:ro
      - /run/mysqld:/run/mysqld
    logging:
      driver: json-file
      options: {max-size: "10m", max-file: "3"}
EOF
}
syl_dc() { docker compose -p ghostnode-sylvan-php -f "$SYL_PHP_DIR/compose.yml" "$@"; }
syl_php_docker() {   # syl_php_docker VERSION
    local v=$1 base tag h uid gid i
    base=$(syl_php_base "$v") || die "PHP $v gibt es weder vom System noch als Container-Vorlage (möglich: 8.4). Zurück: ghostnode sylvan install --php=auto"
    step "PHP $v als Container (System hat nur $(php_ver 2>/dev/null || echo '?'))"
    command -v docker >/dev/null || { declare -F mstdn_docker >/dev/null && mstdn_docker; }
    command -v docker >/dev/null && docker compose version >/dev/null 2>&1 || die "Docker (mit Compose) fehlt."
    svc enable docker; is_active docker || svc restart docker
    install -d -m 0755 "$SYL_PHP_DIR" "$SYL_PHP_DIR/fpm.d"   # gleich lesbar: bricht der Schritt später ab, muss der laufende Container (Benutzer sylvan) seine Einstellungen weiter öffnen können
    install -d -m 0750 -o "$SYL_USER" -g www-data "$SYL_RUN_DIR"
    syl_dockerfile_text "$base" > "$SYL_PHP_DIR/Dockerfile"
    h=$(sha256sum "$SYL_PHP_DIR/Dockerfile" | cut -c1-12); tag="ghostnode/sylvan-php:$v-$h"
    if ! docker image inspect "$tag" >/dev/null 2>&1; then
        docker build -q -t "$tag" "$SYL_PHP_DIR" >/dev/null 2>"$SYL_PHP_DIR/build.log" || { tail -5 "$SYL_PHP_DIR/build.log" | sed 's/^/    /'; die "PHP-Abbild ließ sich nicht bauen (Protokoll: $SYL_PHP_DIR/build.log)."; }
        ok "Abbild $tag gebaut (Basis $(echo "$base" | cut -d@ -f1), fest per Prüfsumme)"
    fi
    uid=$(id -u "$SYL_USER"); gid=$(id -g "$SYL_USER")
    SYL_PHPV=$v; SYL_PHP_MODE=docker
    printf '%s\n' "; erzeugt von ghostnode-root.sh" "[global]" "error_log = /proc/self/fd/2" "daemonize = no" "include = /usr/local/etc/php-fpm.d/sylvan.conf" > "$SYL_PHP_DIR/fpm.d/00-global.conf"
    syl_pool_text > "$SYL_PHP_DIR/fpm.d/sylvan.conf"
    syl_compose_text "$tag" "$uid" "$gid" > "$SYL_PHP_DIR/compose.yml"
    chmod 0644 "$SYL_PHP_DIR/fpm.d/"*.conf; chmod 0755 "$SYL_PHP_DIR" "$SYL_PHP_DIR/fpm.d"
    syl_dc up -d --remove-orphans >/dev/null 2>&1 || die "PHP-Container startet nicht – Protokoll: docker compose -p ghostnode-sylvan-php logs"
    i=0; while [ $i -lt 30 ] && [ ! -S "$(syl_sock)" ]; do sleep 1; i=$((i + 1)); done
    [ -S "$(syl_sock)" ] || die "PHP-Container läuft, aber kein Socket in $SYL_RUN_DIR – Protokoll: docker compose -p ghostnode-sylvan-php logs"
    syl_host_pool_off
    docker image ls --format '{{.Repository}}:{{.Tag}}' ghostnode/sylvan-php 2>/dev/null | grep -vx "$tag" | xargs -r docker image rm >/dev/null 2>&1 || true   # alte Fassungen
    ok "PHP $(docker run --rm --entrypoint php "$tag" -r 'echo PHP_VERSION;' 2>/dev/null || echo "$v") im Container (Benutzer $SYL_USER, ohne Rechte, nur $SYL_DIR)"
}
syl_php_docker_off() {   # Container stoppen (Wechsel zurück zum System-PHP) – Abbild bleibt für ein schnelles Zurück
    [ -f "$SYL_PHP_DIR/compose.yml" ] || return 0
    command -v docker >/dev/null && syl_dc down >/dev/null 2>&1 || true
    rm -f "$SYL_PHP_DIR/compose.yml"
}

syl_db() {   # eigene Datenbank + Benutzer (nur localhost); Passwort nur Buchstaben/Ziffern, nur in $SYL_SECRETS
    if ! mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1; then
        install_quiet mariadb-server || die "MariaDB fehlt und ließ sich nicht installieren."
        svc enable mariadb; svc restart mariadb
        mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1 || die "MariaDB als root über den Socket nicht erreichbar."
    fi
    [[ "${SYL_DB_PASS:-}" =~ ^[A-Za-z0-9]{24,}$ ]] || SYL_DB_PASS=$(rand 32)
    [[ "$SYL_DB_NAME" =~ ^[a-z0-9_]{1,32}$ ]] && [[ "$SYL_DB_USER" =~ ^[a-z0-9_]{1,32}$ ]] || die "Ungültiger Datenbank-Name/-Benutzer in $SYL_CONF."
    mysql --protocol=socket -uroot <<EOF || die "Datenbank für das Forum ließ sich nicht einrichten."
CREATE DATABASE IF NOT EXISTS \`$SYL_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$SYL_DB_USER'@'localhost' IDENTIFIED BY '$SYL_DB_PASS';
ALTER USER '$SYL_DB_USER'@'localhost' IDENTIFIED BY '$SYL_DB_PASS';
GRANT ALL PRIVILEGES ON \`$SYL_DB_NAME\`.* TO '$SYL_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    MYSQL_PWD=$SYL_DB_PASS mysql --protocol=socket -u"$SYL_DB_USER" -N -e 'SELECT 1' "$SYL_DB_NAME" >/dev/null 2>&1 \
        || die "Anmeldung als „$SYL_DB_USER“ an „$SYL_DB_NAME“ klappt nicht."
    ok "Datenbank „$SYL_DB_NAME“, Benutzer „$SYL_DB_USER“ (nur lokal, Anmeldung geprüft)"
}

syl_cert() {   # ein Zertifikat für alle Namen, die schon auf diesen Server zeigen (Webroot wie bei „certs“); später erweitert
    local n want=() missing=0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $SYL_DOMAIN"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat. Erst: ghostnode certs, dann: ghostnode sylvan install"; return 0; }
    for n in $(syl_names); do
        if dns_ok "$n"; then want+=("$n"); syl_tls && ! syl_cert_has "$n" && missing=1
        else warn "$n zeigt (noch) nicht auf diesen Server ($(public_ip)) – DNS-Eintrag (A/AAAA) setzen, dann: ghostnode sylvan install"; fi
    done
    [ ${#want[@]} -gt 0 ] || return 0
    [[ " ${want[*]} " == *" $SYL_DOMAIN "* ]] || { warn "Ohne $SYL_DOMAIN selbst kein Zertifikat (Name des Zertifikats)."; return 0; }
    if syl_tls && [ "$missing" = 0 ]; then return 0; fi
    command -v certbot >/dev/null || install_quiet certbot || { warn "certbot fehlt."; return 0; }
    install -d -m 0755 /var/www/letsencrypt
    local args=() out; for n in "${want[@]}"; do args+=(-d "$n"); done
    out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --expand --cert-name "$SYL_DOMAIN" "${args[@]}" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $SYL_DOMAIN nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode sylvan install"; return 0; }
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    printf '#!/bin/sh\n# erzeugt von ghostnode-root.sh – nginx nach Verlängerung des Sylvan-Club-Zertifikats neu laden\n[ "$RENEWED_LINEAGE" = "%s" ] || exit 0\n(systemctl try-reload-or-restart nginx || service nginx reload) >/dev/null 2>&1\nexit 0\n' "$(syl_cert_dir)" \
        > /etc/letsencrypt/renewal-hooks/deploy/ghostnode-sylvan.sh
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode-sylvan.sh
    ok "Zertifikat: ${want[*]} (Verlängerung automatisch)"
}

syl_nginx_sec() {   # in Blöcken mit eigenem add_header werden die des Servers nicht geerbt → überall gleich
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy strict-origin-when-cross-origin always;"
}
syl_nginx_tls() {   # syl_nginx_tls NAMEN
    local c; c=$(syl_cert_dir)
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "${SYL_V6:-}" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $1;"
    echo "    ssl_certificate $c/fullchain.pem;"; echo "    ssl_certificate_key $c/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
}
syl_nginx_text() {   # syl_nginx_text MIT_TLS(0|1) → nginx-Block (HTTP: ACME + Umleitung; HTTPS: Forum, www → Domain, Rückfall-Adressen)
    local tls=${1:-0} a names; names=$(syl_names)
    SYL_V6=""; [ -s /proc/net/if_inet6 ] && SYL_V6=1
    local hr_up=${HR_UPSTREAM:-127.0.0.1:${HR_PORT:-18091}}; [[ "$hr_up" == *:* ]] || hr_up="127.0.0.1:$hr_up"
    echo "# erzeugt von ghostnode-root.sh – Sylvan Club ($names) (nicht von Hand ändern; neu: ghostnode sylvan install)"
    echo "server {"
    echo "    listen 80;"; [ -n "$SYL_V6" ] && echo "    listen [::]:80;"
    echo "    server_name $names;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Sylvan Club: HTTPS-Zertifikat fehlt noch (ghostnode sylvan install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    if syl_cert_has "www.$SYL_DOMAIN"; then
        echo "server {"; syl_nginx_tls "www.$SYL_DOMAIN"; syl_nginx_sec; echo "    return 301 https://$SYL_DOMAIN\$request_uri;"; echo "}"
    fi
    if [ "${SYL_ALIAS:-1}" = 1 ] && [ -n "${DOMAIN:-}" ] && syl_cert_has "privat.$SYL_DOMAIN"; then   # alte Rückfall-Adresse der Apps → Webseite
        echo "server {"; syl_nginx_tls "privat.$SYL_DOMAIN"
        echo "    client_max_body_size 64m;"
        echo "    location / {"
        echo "        proxy_pass http://127.0.0.1:${BACKEND_PORT:-18080};"
        echo "        proxy_http_version 1.1;"
        echo "        proxy_set_header Host $DOMAIN;"
        echo "        proxy_set_header X-Real-IP \$remote_addr;"
        if declare -F front_nginx_line >/dev/null; then front_nginx_line; else echo '        proxy_set_header X-GN-Front "";'; fi   # 🛡 Nachweis „über nginx“ (gn-web)
        echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
        echo "        proxy_set_header X-Forwarded-Proto https;"
        echo "        proxy_set_header Connection \"\";"
        echo "        proxy_read_timeout 120s;"
        echo "    }"
        echo "}"
    fi
    if [ "${SYL_ALIAS:-1}" = 1 ] && syl_cert_has "hr.$SYL_DOMAIN"; then   # alte Rückfall-Adresse der HypeRate-Weiterleitung (SSE)
        echo "server {"; syl_nginx_tls "hr.$SYL_DOMAIN"
        echo "    location / {"
        echo "        proxy_pass http://$hr_up;"
        echo "        proxy_http_version 1.1;"
        echo "        proxy_set_header Host ${HR_HOST:-hr.${DOMAIN:-localhost}};"
        echo "        proxy_set_header X-Real-IP \$remote_addr;"
        echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
        echo "        proxy_set_header X-Forwarded-Proto https;"
        echo "        proxy_set_header Connection \"\";"
        echo "        proxy_buffering off;"; echo "        proxy_cache off;"; echo "        proxy_read_timeout 3600s;"; echo "        gzip off;"
        echo "    }"
        echo "}"
    fi
    echo "server {"; syl_nginx_tls "$SYL_DOMAIN"; syl_nginx_sec
    echo "    root $SYL_DIR;"
    echo "    index index.php index.html;"
    echo "    client_max_body_size 70m;"; echo "    client_body_timeout 120s;"
    echo "    access_log /var/log/nginx/ghostnode-sylvan.access.log;"; echo "    error_log /var/log/nginx/ghostnode-sylvan.error.log error;"
    echo "    location ~ /\\.(?!well-known) { deny all; }"
    # interne Ordner/Dateien von WoltLab nie direkt ausliefern (Klassen, Vorlagen, Protokolle, private Anhänge)
    echo "    location ~ ^/(?:[^/]+/)*(?:lib|log|templates|language|attachments|media_files|_data/private)/ { deny all; }"
    echo "    location ~* \\.(?:tpl|sql|log|bak|inc|sh)\$ { deny all; }"
    # PHP nur für Einstiegsdateien im Hauptordner, in Anwendungs-Ordnern und deren acp/ – nie in Upload-/Bild-/Zwischen-Ordnern
    echo "    location ~ ^/(?:[^/]+/)*(?:tmp|cache|_data|images|icon|style|font|fonts|js|media_files|attachments)/.*\\.php\$ { deny all; }"
    echo "    location ~ ^/(?:[A-Za-z0-9_-]+/)?(?:acp/)?[A-Za-z0-9_.-]+\\.php\$ {"
    echo "        try_files \$uri =404;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:$(syl_sock);"
    echo "        fastcgi_read_timeout 300;"
    echo "        fastcgi_buffer_size 32k;"; echo "        fastcgi_buffers 8 32k;"
    echo "    }"
    echo "    location ~ \\.php\$ { return 404; }"
    echo "    location ~* \\.(?:css|js|mjs|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|eot|mp3|mp4|webm)\$ { try_files \$uri =404; expires 30d; add_header Cache-Control \"public\"; access_log off; }"
    # schöne Adressen: alles, was keine Datei ist, an index.php des jeweiligen Ordners (Pfad als Abfrage, wie WoltLabs .htaccess)
    for a in $(syl_apps); do
        echo "    location /$a/ { try_files \$uri \$uri/ @wcf_$a; }"
        echo "    location @wcf_$a { rewrite ^/$a/(.*)\$ /$a/index.php?\$1 last; }"
    done
    echo "    location / { try_files \$uri \$uri/ @wcf; }"
    echo "    location @wcf { rewrite ^/(.*)\$ /index.php?\$1 last; }"
    echo "}"
}
syl_nginx() {   # schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$SYL_NGINX_DIR/sites-available/$SYL_SITE" l="$SYL_NGINX_DIR/sites-enabled/$SYL_SITE" bak='' tls=0
    [ "${FRONT:-nginx}" = nginx ] || die "Das Forum braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    syl_tls && tls=1
    install -d -m 0755 "$SYL_NGINX_DIR/sites-available" "$SYL_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    syl_nginx_text "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $SYL_DOMAIN fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "${1:-}" = leise ]; then :
    elif [ "$tls" = 1 ]; then ok "nginx: https://$SYL_DOMAIN → $SYL_DIR$(a=$(syl_apps | paste -sd, -); [ -n "$a" ] && echo " (Anwendungen: $a)")"
    else warn "nginx: $SYL_DOMAIN noch ohne Zertifikat – DNS prüfen, dann: ghostnode sylvan install"; fi
}

syl_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Datenbank + Forum-Dateien (ohne Zwischenspeicher)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): Sylvan Club (WoltLab-Forum)
if [ -f $SYL_CONF ] && [ -d $SYL_DIR ]; then
    { mysqldump --single-transaction --routines --default-character-set=utf8mb4 $SYL_DB_NAME | gzip > "\$W/sylvan-datenbank.sql.gz"
      tar -czf "\$W/sylvan-forum.tar.gz" -C $SYL_DIR --exclude=./tmp --exclude=./cache --exclude='./*/cache' . ; } \\
        || { echo "Sylvan-Club-Backup fehlgeschlagen" >&2; SYL_BACKUP_FEHLER=1; }
fi
EOF
}
syl_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    syl_backup_hook_text > "$CONF_DIR/backup.d/sylvan.sh"; chmod 640 "$CONF_DIR/backup.d/sylvan.sh"
    if [ -f /usr/local/sbin/ghostnode-backup ] && ! grep -q 'backup.d' /usr/local/sbin/ghostnode-backup; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Forum-Datenbank + Dateien"
}

syl_perms() {   # Dateien gehören dem Forum-Benutzer; Zugangsdaten (config.inc.php) nur für ihn
    chown -R "$SYL_USER:$SYL_USER" "$SYL_DIR" 2>/dev/null || true
    chmod 0755 "$SYL_DIR"
    # als root hochgeladen/entpackt (z. B. 0700/0600) → nginx sieht die Dateien nicht (404), PHP kann sie nicht lesen
    find "$SYL_DIR" -mindepth 1 -type d ! -perm -0755 -exec chmod u+rwx,go+rx,go-w {} + 2>/dev/null || true
    find "$SYL_DIR" -mindepth 1 -type f ! -name config.inc.php ! -perm -0644 -exec chmod u+rw,go+r,go-w {} + 2>/dev/null || true
    local p=$SYL_DIR; while [ "$p" != / ] && [ -n "$p" ]; do p=$(dirname "$p"); [ -d "$p" ] && chmod o+x "$p" 2>/dev/null; done   # Weg zum Ordner für nginx begehbar
    find "$SYL_DIR" -maxdepth 3 -name config.inc.php -type f -exec chmod 0600 {} + 2>/dev/null || true
}
syl_config_files() {   # WoltLab-Konfigurationen mit Datenbank-Zugang (Kern: config.inc.php mit $dbName)
    [ -d "$SYL_DIR" ] || return 0
    find "$SYL_DIR" -maxdepth 3 -name config.inc.php -type f -exec grep -l '^\$dbName *=' {} + 2>/dev/null || true
}
syl_config_rewrite() {   # syl_config_rewrite DATEI – Datenbank-Zugang auf diesen Server umstellen (Passwort nur Buchstaben/Ziffern → sed-sicher)
    local f=$1
    [[ "$SYL_DB_PASS" =~ ^[A-Za-z0-9]+$ ]] || die "Ungültiges Datenbank-Passwort (intern)."
    sed -i -E "s/^\\\$dbHost *=.*/\$dbHost = 'localhost';/; s/^\\\$dbPort *=.*/\$dbPort = 0;/; s/^\\\$dbUser *=.*/\$dbUser = '$SYL_DB_USER';/; s/^\\\$dbPassword *=.*/\$dbPassword = '$SYL_DB_PASS';/; s/^\\\$dbName *=.*/\$dbName = '$SYL_DB_NAME';/" "$f"
}
syl_import() {   # ghostnode sylvan import --dateien=ARCHIV(.tar.gz|.tgz|.tar|.zip) --datenbank=DUMP(.sql|.sql.gz) [--ueberschreiben]
    local files="" dump="" force=0 a
    for a in "${ARGS[@]}"; do case "$a" in --dateien=*) files=${a#*=} ;; --datenbank=*) dump=${a#*=} ;; --ueberschreiben|--überschreiben) force=1 ;; esac; done
    [ -n "$files$dump" ] || die "Aufruf: ghostnode sylvan import --dateien=/root/forum.tar.gz --datenbank=/root/forum.sql.gz [--ueberschreiben]"
    syl_installed || die "Zuerst: ghostnode sylvan install"
    syl_load
    [ -z "$files" ] || [ -f "$files" ] || die "Datei nicht gefunden: $files"
    [ -z "$dump" ] || [ -f "$dump" ] || die "Datei nicht gefunden: $dump"
    if [ -n "$files" ] && [ -n "$(ls -A "$SYL_DIR" 2>/dev/null)" ] && [ "$force" != 1 ]; then
        die "$SYL_DIR ist nicht leer – mit --ueberschreiben ersetzen (vorher wird gesichert)."
    fi
    step "Sylvan Club: altes Forum übernehmen"
    local bk; bk=/var/backups/ghostnode/sylvan-vor-import-$(date +%Y%m%d-%H%M%S); install -d -m 0700 "$bk"
    if [ -f "$CONF_DIR/backup.d/sylvan.sh" ] && conf_source_ok "$CONF_DIR/backup.d/sylvan.sh"; then ( W=$bk; . "$CONF_DIR/backup.d/sylvan.sh" ) 2>/dev/null || true; fi
    ok "Sicherung des bisherigen Stands: $bk"
    if [ -n "$files" ]; then
        local stage="$SYL_STATE/import" top
        rm -rf "$stage"; install -d -m 0700 -o "$SYL_USER" -g "$SYL_USER" "$stage"
        case "$files" in
            *.zip) command -v unzip >/dev/null || install_quiet unzip || die "unzip fehlt."
                   runuser -u "$SYL_USER" -- unzip -q "$files" -d "$stage" || die "Archiv ließ sich nicht entpacken." ;;
            *) runuser -u "$SYL_USER" -- tar -xf "$files" -C "$stage" --no-same-owner --no-same-permissions || die "Archiv ließ sich nicht entpacken." ;;
        esac
        find "$stage" -type l -delete 2>/dev/null || true   # keine Verweise aus dem Archiv (WoltLab braucht keine; nginx würde ihnen folgen)
        # Hauptordner = der flachste Ordner mit index.php UND config.inc.php (z. B. httpdocs/ aus Plesk)
        top=$(find "$stage" -maxdepth 4 -name config.inc.php -type f -printf '%d %h\n' 2>/dev/null | sort -n | while read -r _ d; do [ -f "$d/index.php" ] && { echo "$d"; break; }; done)
        [ -n "$top" ] || { rm -rf "$stage"; die "Im Archiv kein WoltLab-Forum gefunden (index.php + config.inc.php)."; }
        find "$SYL_DIR" -mindepth 1 -maxdepth 1 -exec rm -rf {} + 2>/dev/null || true
        cp -a "$top/." "$SYL_DIR/" || die "Dateien ließen sich nicht kopieren."
        rm -rf "$stage"
        ok "Dateien übernommen ($(du -sh "$SYL_DIR" 2>/dev/null | cut -f1))"
    fi
    if [ -n "$dump" ]; then
        local cat=cat; case "$dump" in *.gz) cat="gzip -dc" ;; esac
        # USE/CREATE DATABASE aus fremden Dumps entfernen – sonst landet alles in einer anderen Datenbank
        if $cat "$dump" | sed -E '/^(USE|CREATE DATABASE|DROP DATABASE)[[:space:]]/Id' | mysql --protocol=socket -uroot --default-character-set=utf8mb4 "$SYL_DB_NAME"; then
            ok "Datenbank übernommen ($(mysql --protocol=socket -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$SYL_DB_NAME'" 2>/dev/null) Tabellen)"
        else die "Import der Datenbank fehlgeschlagen – der vorige Stand liegt in $bk."; fi
    fi
    local f n=0
    while read -r f; do [ -n "$f" ] || continue; syl_config_rewrite "$f"; n=$((n + 1)); done < <(syl_config_files)
    [ "$n" -gt 0 ] && ok "Datenbank-Zugang in $n config.inc.php auf diesen Server umgestellt" || warn "Keine config.inc.php mit \$dbName gefunden – Zugang von Hand eintragen (ghostnode sylvan zugang)."
    find "$SYL_DIR" -maxdepth 3 -path '*/cache/*' -type f -name '*.php' -delete 2>/dev/null || true   # Zwischenspeicher vom alten Server
    syl_perms
    syl_nginx
    echo "  Fertig. Prüfen: https://$SYL_DOMAIN – zeigt es noch auf die alte Adresse, im ACP unter Anwendungen die Domain anpassen."
}

syl_zugang() {   # Datenbank-Zugang für den WoltLab-Installer anzeigen – nur im Terminal (nie in Protokolle)
    syl_installed || die "Zuerst: ghostnode sylvan install"
    zug_gate || die "Notzugang gesperrt: $ZUG_WHY"
    syl_load
    echo "  Für den WoltLab-Installer (https://$SYL_DOMAIN/install.php):"
    echo "    Datenbank-Server: localhost"
    echo "    Datenbank:        $SYL_DB_NAME"
    echo "    Benutzer:         $SYL_DB_USER"
    echo "    Passwort:         $SYL_DB_PASS"
}
syl_status() {
    if ! syl_installed; then echo "  Sylvan Club: nicht eingerichtet (ghostnode sylvan install [--domain=sylvanclub.eu])"; return 0; fi
    syl_load
    local n st
    echo "  Sylvan Club (WoltLab-Forum) – $SYL_DOMAIN"
    echo "    Ordner:     $SYL_DIR ($(if [ -f "$SYL_DIR/index.php" ]; then echo 'Forum vorhanden'; elif [ -f "$SYL_DIR/install.php" ]; then echo 'Installer bereit'; else echo 'leer – Paket hochladen oder ghostnode sylvan import'; fi))"
    if [ "${SYL_PHP_MODE:-host}" = docker ]; then
        echo "    PHP:        ${SYL_PHPV:-?} im Container ($(syl_dc ps --status running -q 2>/dev/null | grep . >/dev/null && echo läuft || echo 'läuft nicht'); Socket $(syl_sock))"
    else echo "    PHP:        ${SYL_PHPV:-?} (Pool sylvan, $(is_active "php${SYL_PHPV:-x}-fpm" && echo läuft || echo 'läuft nicht'))"; fi
    echo "    Datenbank:  $SYL_DB_NAME (Benutzer $SYL_DB_USER)"
    for n in $(syl_names); do
        if syl_tls && syl_cert_has "$n"; then st="HTTPS"; elif dns_ok "$n"; then st="DNS ok, noch ohne Zertifikat"; else st="DNS zeigt noch nicht hierher"; fi
        echo "    $n: $st"
    done
    echo "    Backup:     täglich ($CONF_DIR/backup.d/sylvan.sh)"
}
syl_install() {
    step "Sylvan Club (WoltLab-Forum)"
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: ghostnode install"
    syl_load
    local a; for a in "${ARGS[@]}"; do case "$a" in --domain=*) SYL_DOMAIN=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z') ;; --ohne-rueckfall) SYL_ALIAS=0 ;; --mit-rueckfall) SYL_ALIAS=1 ;;
        --php=*) SYL_PHP_FIX=${a#*=}; [ "$SYL_PHP_FIX" = auto ] && SYL_PHP_FIX=""; [ -z "$SYL_PHP_FIX" ] || [[ "$SYL_PHP_FIX" =~ ^8\.[0-9]$ ]] || die "--php=8.x oder --php=auto" ;; esac; done
    syl_domain_ok "$SYL_DOMAIN" || die "Ungültige Domain „$SYL_DOMAIN“ (nicht die GhostNode-Domain selbst)."
    syl_php
    syl_db
    SYL_INSTALLED=$(date +%Y-%m-%d)
    syl_save
    syl_nginx leise  # erst HTTP (ACME), dann Zertifikat, dann HTTPS
    syl_cert
    syl_nginx
    syl_perms
    syl_backup_hook
    if [ ! -f "$SYL_DIR/index.php" ] && [ ! -f "$SYL_DIR/install.php" ]; then
        echo "  Nächster Schritt – eins von beiden:"
        echo "    • Neues Forum: install.php + WCFSetup.tar.gz (WoltLab-Paket) nach $SYL_DIR hochladen (Besitzer $SYL_USER), dann"
        echo "      https://$SYL_DOMAIN/install.php öffnen – Datenbank-Zugang: ghostnode sylvan zugang"
        echo "    • Altes Forum übernehmen: ghostnode sylvan import --dateien=/root/forum.tar.gz --datenbank=/root/forum.sql.gz"
    fi
    echo "  GhostNode-Pakete fürs Forum (Marktplatz → ⭐ Start → WoltLab Suite, im ACP: Pakete → Paket hochladen):"
    echo "    GhostNode-WoltLab-VRC-Nexus.tar (VRChat-BBCodes, Profilfeld, Online-Box, GhostID) · GhostNode-WoltLab-Style-SylvanClub.tar"
    return 0
}
syl_remove() {   # Block, Pool und Hooks weg – Dateien, Datenbank und Zugang bleiben (Daten nie stillschweigend löschen)
    syl_installed || { ok "Nicht eingerichtet."; return 0; }
    syl_load
    rm -f "$SYL_NGINX_DIR/sites-enabled/$SYL_SITE" "$SYL_NGINX_DIR/sites-available/$SYL_SITE" /etc/letsencrypt/renewal-hooks/deploy/ghostnode-sylvan.sh "$CONF_DIR/backup.d/sylvan.sh"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    syl_host_pool_off; syl_php_docker_off
    mv "$SYL_CONF" "$SYL_CONF.entfernt-$(date +%Y%m%d)"
    ok "Sylvan Club abgeschaltet. Erhalten: $SYL_DIR, Datenbank $SYL_DB_NAME, $SYL_SECRETS (erneut einschalten: ghostnode sylvan install)"
}
cmd_sylvan() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) syl_status ;;
        install|update) syl_install ;;
        import|uebernehmen|übernehmen) syl_import ;;
        zugang) syl_zugang ;;
        remove|entfernen|aus) syl_remove ;;
        *) die "Aufruf: ghostnode sylvan [status|install [--domain=…] [--ohne-rueckfall] [--php=8.4|auto]|import --dateien=… --datenbank=…|zugang|remove]" ;;
    esac
}
# <<< gn-sylvan
