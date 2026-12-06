# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-pelican: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-pelican (Gameserver-Panel Pelican, Teil 1: Installation, Datenbank, nginx, SSO (pel_*) – Konstanten PEL_*VERSION/SHA stehen oben im Script)
# ---------------------------------------------------------------- Gameserver-Panel (Pelican, optional)
# Eigene Umsetzung nach https://pelican.dev/docs (Panel: getting-started, webserver-config, panel-setup, update; Wings: install).
# Installiert nur mit „ghostnode pelican install“ (oder „install --rolle=panel“); danach hält „ghostnode update“ es auf den festen
# Versionen oben (PEL_*), mit Backup vorher. Die GhostNode-Dienste (Webseite, Bot, HypeRate, Live, Lavalink, Mumble) bleiben unberührt.
#   Panel      /var/www/pelican (Benutzer „pelican“, eigener PHP-FPM-Pool /run/php/pelican.sock, nginx-Block panel.<domain>)
#   PHP        Version der Webseite, wenn ≥ 8.4 – sonst PHP 8.4 daneben (eigener Pool); „php“ auf der Kommandozeile bleibt die der Webseite
#   Datenbank  eigene Datenbank „pelican_panel“ + Benutzer in der vorhandenen MariaDB (≥ 10.11) – sonst MariaDB installieren, sonst SQLite
#   Wings      /usr/local/bin/pelican-wings + Dienst „pelican-wings“ (Name bewusst ≠ „wings“, damit die Pterodactyl-Erkennung unverändert bleibt)
#   Geheimnisse /etc/ghostnode/pelican.env (0600), erster Admin-Zugang /etc/ghostnode/pelican-admin.txt (0600) – nie in Ausgaben/Protokollen
PEL_DIR=/var/www/pelican
PEL_USER=pelican
PEL_HOME=/var/lib/ghostnode-pelican
PEL_BIN=/opt/ghostnode/pelican-bin          # php (Verweis auf die Panel-PHP-Version) + composer – nur für Panel-Befehle im PATH
PEL_CONF=$CONF_DIR/pelican.conf
PEL_SECRETS=$CONF_DIR/pelican.env
PEL_ADMIN_FILE=$CONF_DIR/pelican-admin.txt
PEL_STATE=/var/lib/ghostnode/pelican.json
PEL_WINGS_BIN=/usr/local/bin/pelican-wings
PEL_DB_NAME=pelican_panel
PEL_DB_USER=pelican
PEL_CONF_VARS=(PEL_HOST PEL_PHPV PEL_DB PEL_PANEL_INSTALLED PEL_WINGS_INSTALLED PEL_WINGS_API PEL_WINGS_SFTP PEL_SSO PEL_SSO_AUTO PEL_SUBPICK PEL_THEME)
PEL_SECRET_VARS=(PEL_DB_PASS PEL_OIDC_CLIENT_ID PEL_OIDC_SECRET)

pel_installed() { [ -f "$PEL_CONF" ]; }
pel_load() {
    # shellcheck source=/dev/null
    if [ -f "$PEL_CONF" ] && conf_source_ok "$PEL_CONF"; then . "$PEL_CONF"; fi
    # shellcheck source=/dev/null
    if [ -f "$PEL_SECRETS" ] && conf_source_ok "$PEL_SECRETS"; then . "$PEL_SECRETS"; fi
    PEL_HOST=${PEL_HOST:-panel.${DOMAIN:-example.org}}; PEL_WINGS_API=${PEL_WINGS_API:-8080}; PEL_WINGS_SFTP=${PEL_WINGS_SFTP:-2022}; PEL_THEME=${PEL_THEME:-1}; PEL_SUBPICK=${PEL_SUBPICK:-1}; PEL_SSO_AUTO=${PEL_SSO_AUTO:-1}
    return 0
}
pel_save() {
    save_kv "$PEL_CONF" "${PEL_CONF_VARS[@]}"; chmod 640 "$PEL_CONF"
    save_kv "$PEL_SECRETS" "${PEL_SECRET_VARS[@]}"; chmod 600 "$PEL_SECRETS"
}
# Befehl als Panel-Benutzer im Panel-Ordner – mit leerer Umgebung (die Geheimnisse dieses Scripts gehen nie an das Panel)
pel_run() { ( cd "$PEL_DIR" && runuser -u "$PEL_USER" -- env -i PATH="$PEL_BIN:/usr/local/bin:/usr/bin:/bin" HOME="$PEL_HOME" COMPOSER_HOME="$PEL_HOME/composer" LANG=C.UTF-8 "$@" ); }
pel_artisan() { pel_run php artisan "$@"; }
# kleines PHP im gestarteten Panel (Laravel) – Werte nur über Umgebungsvariablen, nie in der Befehlszeile
pel_php_boot() { local code=$1; shift; pel_run "$@" php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$code"; }
pel_fetch() {   # pel_fetch URL SHA256 ZIEL – laden und prüfen; bei falscher Prüfsumme nichts behalten (fail closed)
    local url=$1 sum=$2 out=$3
    rm -f "$out"
    curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m 600 -o "$out" "$url" || { rm -f "$out"; die "Download fehlgeschlagen: $url"; }
    if ! echo "$sum  $out" | sha256sum -c --quiet - >/dev/null 2>&1; then
        rm -f "$out"; die "Prüfsumme stimmt nicht (erwartet $sum): $url – abgebrochen, nichts verändert."
    fi
}
pel_ver_ge() { dpkg --compare-versions "$1" ge "$2"; }

pel_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    if [ "$PTERO" = 1 ]; then
        echo "${c_warn}⚠ Auf diesem Server läuft Pterodactyl (Panel und/oder Wings). Pelican wird NICHT darüber installiert.${c_0}"
        echo "  Umstieg (Pelican-Doku: https://pelican.dev/docs/guides/migrating-from-pterodactyl):"
        echo "   1. Backup: Datenbank, /var/www/pterodactyl und /etc/pterodactyl (ghostnode backup sichert nur die GhostNode-Teile)."
        echo "   2. Panel: Pterodactyl offline nehmen (php artisan down, pteroq abschalten, schedule:run aus dem Cron), dann mit dem"
        echo "      offiziellen migrate-panel.sh (oder von Hand: .env übernehmen, php artisan migrate --seed --force) umziehen."
        echo "   3. Wings auf jedem Node: migrate-wings.sh (oder Binärdatei tauschen, /etc/pterodactyl/config.yml → /etc/pelican/config.yml)."
        echo "   Nutzer, Server, Nodes, Eggs, Datenbanken, Backups und API-Schlüssel werden übernommen; Themes/Änderungen nicht."
        echo "  Dieses Script richtet Pelican nur auf Servern ohne Pterodactyl ein (eigene Wings „pelican-wings“) – nach dem Umzug bitte selbst pflegen."
        return 1
    fi
    if [ -d "$PEL_DIR" ] && ! pel_installed; then die "$PEL_DIR gibt es schon, wurde aber nicht von diesem Script eingerichtet – nichts verändert. (Eigenes Pelican? Dann bitte selbst pflegen.)"; fi
    [ "$HAS_SYSTEMD" = 1 ] || warn "Ohne systemd (Container?) laufen Warteschlange und Wings nicht als Dienst – nur zum Testen."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    case "$(dpkg --print-architecture)" in amd64) PEL_ARCH=amd64; PEL_WINGS_SHA256=$PEL_WINGS_SHA256_AMD64 ;; arm64) PEL_ARCH=arm64; PEL_WINGS_SHA256=$PEL_WINGS_SHA256_ARM64 ;; *) die "Pelican Wings gibt es nur für amd64/arm64." ;; esac
    local virt; virt=$(systemd-detect-virt 2>/dev/null || true)
    case "$virt" in openvz|lxc|lxc-libvirt) warn "Virtualisierung „$virt“: Wings (Docker) läuft dort meist nicht – das Panel geht trotzdem." ;; esac
}

pel_db_choose() {   # → PEL_DB=mariadb|sqlite (sicherste dokumentierte Wahl: MariaDB ≥ 10.11 / MySQL ≥ 8.4, sonst SQLite)
    [ -n "${PEL_DB:-}" ] && return 0
    local v cand
    if command -v mysqladmin >/dev/null && mysqladmin --protocol=socket -uroot ping >/dev/null 2>&1; then
        v=$(mysql --protocol=socket -uroot -N -e 'SELECT VERSION()' 2>/dev/null || true)
        if [[ "$v" == *MariaDB* ]] && pel_ver_ge "${v%%-*}" 10.11; then PEL_DB=mariadb; ok "vorhandene MariaDB ${v%%-*} wird mitbenutzt (eigene Datenbank „$PEL_DB_NAME“)"; return 0; fi
        if [[ "$v" != *MariaDB* ]] && [ -n "$v" ] && pel_ver_ge "${v%%-*}" 8.4; then PEL_DB=mariadb; ok "vorhandene MySQL ${v%%-*} wird mitbenutzt"; return 0; fi
        warn "Datenbank-Server ${v:-?} ist älter als von Pelican verlangt (MariaDB 10.11 / MySQL 8.4) – Panel nutzt SQLite."
    elif ! dpkg -l 'mariadb-server' 'mysql-server*' 2>/dev/null | grep -q '^ii'; then
        cand=$(apt-cache policy mariadb-server 2>/dev/null | awk '/Candidate:/{print $2}' | sed 's/^[0-9]*://')
        if [ -n "$cand" ] && [ "$cand" != "(none)" ] && pel_ver_ge "$cand" 10.11; then
            apt-get install -y -qq mariadb-server >/dev/null; svc enable mariadb
            local i; for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
            PEL_DB=mariadb; ok "MariaDB $cand für das Panel installiert"; return 0
        fi
    fi
    v=$(dpkg-query -W -f='${Version}' libsqlite3-0 2>/dev/null || true)
    pel_ver_ge "${v:-0}" 3.35 || die "Weder MariaDB ≥ 10.11 noch SQLite ≥ 3.35 verfügbar – Pelican kann hier nicht laufen."
    PEL_DB=sqlite; apt-get install -y -qq sqlite3 >/dev/null || true
    ok "Panel nutzt SQLite ($v) – Datei $PEL_DIR/database/database.sqlite"
}

pel_php_repo() {   # PHP $PEL_PHP aus dem Paketquellen-Zusatz (Debian: packages.sury.org, Ubuntu: PPA ondrej/php) – nur für php$PEL_PHP*
    local cand; cand=$(apt-cache policy "php$PEL_PHPV-fpm" 2>/dev/null | awk '/Candidate:/{print $2}')
    [ -n "$cand" ] && [ "$cand" != "(none)" ] && return 0
    step "PHP $PEL_PHPV-Paketquelle (nur für das Panel)"
    install -d -m 0755 /etc/apt/keyrings
    local tmp origin; tmp=$(mktemp -d)
    if [ "$ID" = debian ]; then
        curl -fsSL --proto '=https' -m 60 -o "$tmp/k.deb" https://packages.sury.org/debsuryorg-archive-keyring.deb || { rm -rf "$tmp"; die "Schlüssel von packages.sury.org nicht ladbar."; }
        dpkg-deb -x "$tmp/k.deb" "$tmp/x"
        gpg --show-keys --with-colons "$tmp/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" 2>/dev/null | grep -q "^fpr:*:*:*:*:*:*:*:*:$PEL_SURY_FPR:" \
            || { rm -rf "$tmp"; die "Schlüssel von packages.sury.org hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
        install -m 0644 "$tmp/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" /etc/apt/keyrings/ghostnode-php.gpg
        echo "deb [signed-by=/etc/apt/keyrings/ghostnode-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/ghostnode-php.list
        origin='origin packages.sury.org'
    else
        curl -fsSL --proto '=https' -m 60 "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$PEL_ONDREJ_FPR" | gpg --dearmor > "$tmp/k.gpg" 2>/dev/null || true
        gpg --show-keys --with-colons "$tmp/k.gpg" 2>/dev/null | grep -q "^fpr:*:*:*:*:*:*:*:*:$PEL_ONDREJ_FPR:" || { rm -rf "$tmp"; die "PPA-Schlüssel (ondrej/php) hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
        install -m 0644 "$tmp/k.gpg" /etc/apt/keyrings/ghostnode-php.gpg
        echo "deb [signed-by=/etc/apt/keyrings/ghostnode-php.gpg] https://ppa.launchpadcontent.net/ondrej/php/ubuntu $VERSION_CODENAME main" > /etc/apt/sources.list.d/ghostnode-php.list
        origin='release o=LP-PPA-ondrej-php'
    fi
    rm -rf "$tmp"
    # Zusatzquelle nur für PHP $PEL_PHPV: alles andere (auch die PHP-Version der Webseite) bleibt beim System
    printf 'Package: *\nPin: %s\nPin-Priority: 100\n\nPackage: php%s php%s-* php-common\nPin: %s\nPin-Priority: 500\n' "$origin" "$PEL_PHPV" "$PEL_PHPV" "$origin" > /etc/apt/preferences.d/ghostnode-php
    apt-get update -qq
    ok "Paketquelle für PHP $PEL_PHPV eingetragen (Vorrang nur für php$PEL_PHPV-Pakete)"
}

pel_php_setup() {
    local site=""; command -v php >/dev/null && site=$(php_ver)
    if [ -z "${PEL_PHPV:-}" ]; then
        if [ -n "$site" ] && pel_ver_ge "$site" 8.4 && ! pel_ver_ge "$site" 8.6; then PEL_PHPV=$site; else PEL_PHPV=$PEL_PHP; fi
    fi
    pel_php_repo
    local p=php$PEL_PHPV
    # shellcheck disable=SC2086
    install_quiet $p-fpm $p-cli $p-gd $p-mysql $p-mbstring $p-bcmath $p-xml $p-curl $p-zip $p-intl $p-sqlite3 curl tar unzip git \
        || die "PHP $PEL_PHPV ließ sich nicht installieren (Paketabhängigkeiten?) – nichts weiter verändert. Details: apt-get install $p-fpm"
    # „php“ bleibt die Version der Webseite (Cron, Kommandozeile, setup_web)
    if [ -n "$site" ] && [ "$site" != "$PEL_PHPV" ] && [ -x "/usr/bin/php$site" ]; then update-alternatives --set php "/usr/bin/php$site" >/dev/null 2>&1 || warn "update-alternatives php → $site fehlgeschlagen – bitte prüfen: php -v"; fi
    local mods m; mods=$("/usr/bin/php$PEL_PHPV" -m)
    for m in gd pdo_mysql mbstring bcmath xml curl zip intl pdo_sqlite; do grep -qix "$m" <<<"$mods" || die "PHP $PEL_PHPV: Erweiterung $m fehlt."; done
    local pool=/etc/php/$PEL_PHPV/fpm/pool.d/pelican.conf new
    new=$(printf '%s\n' "; erzeugt von ghostnode-root.sh – Gameserver-Panel (Pelican), eigener Benutzer und Socket" "[pelican]" "user = $PEL_USER" "group = $PEL_USER" \
        "listen = /run/php/pelican.sock" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660" \
        "pm = dynamic" "pm.max_children = 12" "pm.start_servers = 2" "pm.min_spare_servers = 1" "pm.max_spare_servers = 4" "pm.max_requests = 1000" \
        "php_admin_value[upload_max_filesize] = 100M" "php_admin_value[post_max_size] = 100M" "php_admin_value[memory_limit] = 256M" \
        "php_admin_value[date.timezone] = $TZ_NAME" "php_admin_flag[expose_php] = off" "php_admin_value[session.cookie_secure] = 1")
    if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool"; chmod 644 "$pool"
        if is_active "php$PEL_PHPV-fpm"; then svc reload "php$PEL_PHPV-fpm" 2>/dev/null || svc restart "php$PEL_PHPV-fpm"; fi
    fi
    svc enable "php$PEL_PHPV-fpm"
    install -d -m 0755 "$PEL_BIN"; ln -sfn "/usr/bin/php$PEL_PHPV" "$PEL_BIN/php"
    ok "PHP $PEL_PHPV für das Panel (Pool „pelican“)$([ -n "$site" ] && [ "$site" != "$PEL_PHPV" ] && echo " – Webseite bleibt auf PHP $site")"
}

pel_composer() {
    if [ -x "$PEL_BIN/composer" ] && echo "$PEL_COMPOSER_SHA256  $PEL_BIN/composer" | sha256sum -c --quiet - >/dev/null 2>&1; then return 0; fi
    local tmp; tmp=$(mktemp)
    pel_fetch "https://getcomposer.org/download/$PEL_COMPOSER_VERSION/composer.phar" "$PEL_COMPOSER_SHA256" "$tmp"
    install -m 0755 "$tmp" "$PEL_BIN/composer"; rm -f "$tmp"
    ok "Composer $PEL_COMPOSER_VERSION (Prüfsumme geprüft)"
}

pel_user() {
    id "$PEL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$PEL_HOME" --shell /usr/sbin/nologin "$PEL_USER"
    install -d -o "$PEL_USER" -g "$PEL_USER" -m 0750 "$PEL_HOME"
}

pel_panel_files() {   # Release-Archiv laden, prüfen und (über die alte Fassung) entpacken – .env, storage/ und plugins/ bleiben
    local work; work=$(mktemp -d /var/tmp/ghostnode-pelican.XXXXXX)
    pel_fetch "https://github.com/pelican-dev/panel/releases/download/$PEL_PANEL_VERSION/panel.tar.gz" "$PEL_PANEL_SHA256" "$work/panel.tar.gz"
    # zusätzlich gegen die veröffentlichte checksum.txt prüfen (beide müssen stimmen)
    if curl -fsSL --proto '=https' -m 60 -o "$work/checksum.txt" "https://github.com/pelican-dev/panel/releases/download/$PEL_PANEL_VERSION/checksum.txt"; then
        grep -q "^$PEL_PANEL_SHA256 " "$work/checksum.txt" || { rm -rf "$work"; die "checksum.txt der Veröffentlichung passt nicht zur fest eingetragenen Prüfsumme – abgebrochen."; }
    fi
    if tar -tzf "$work/panel.tar.gz" | grep -qE '^/|(^|/)\.\.(/|$)'; then rm -rf "$work"; die "Archiv enthält unsichere Pfade – abgebrochen."; fi
    install -d -m 0755 "$PEL_DIR"
    tar -xzf "$work/panel.tar.gz" -C "$PEL_DIR" --no-same-owner --no-same-permissions
    rm -rf "$work"
    pel_perms
    pel_run php "$PEL_BIN/composer" install --no-dev --optimize-autoloader --no-interaction --quiet || die "composer install im Panel fehlgeschlagen."
    ok "Panel-Dateien $PEL_PANEL_VERSION in $PEL_DIR (SHA-256 geprüft)"
}

pel_perms() {   # Panel gehört „pelican“; andere Benutzer (auch nginx) sehen nur public/ – .env, storage/ (Sitzungen) bleiben privat
    chown -R "$PEL_USER:$PEL_USER" "$PEL_DIR"
    chmod -R u+rwX,g+rX,g-w,o-rwx "$PEL_DIR"
    chmod o+x "$PEL_DIR"; chmod -R o+rX "$PEL_DIR/public"
    if [ -d "$PEL_DIR/storage/app/public" ]; then chmod o+x "$PEL_DIR/storage" "$PEL_DIR/storage/app"; chmod -R o+rX "$PEL_DIR/storage/app/public"; fi
    [ -f "$PEL_DIR/.env" ] && chmod 600 "$PEL_DIR/.env"
    return 0
}

pel_env() {   # .env einmal anlegen (APP_KEY per artisan, Datenbank-Zugang zufällig) – danach nie überschreiben
    local env=$PEL_DIR/.env
    if [ ! -f "$env" ]; then
        PEL_DB_PASS=${PEL_DB_PASS:-$(rand 32)}
        ( umask 077
          printf '%s\n' "# erzeugt von ghostnode-root.sh – APP_KEY nie verlieren (verschlüsselte Daten hängen daran); gesichert im täglichen Backup" \
            "APP_ENV=production" "APP_DEBUG=false" "APP_KEY=" "APP_URL=https://$PEL_HOST" "APP_INSTALLED=true" "APP_LOCALE=de" "APP_TIMEZONE=$TZ_NAME"
          if [ "$PEL_DB" = mariadb ]; then printf '%s\n' "DB_CONNECTION=mariadb" "DB_HOST=localhost" "DB_PORT=3306" "DB_SOCKET=/run/mysqld/mysqld.sock" \
                "DB_DATABASE=$PEL_DB_NAME" "DB_USERNAME=$PEL_DB_USER" "DB_PASSWORD=$PEL_DB_PASS"
          else printf '%s\n' "DB_CONNECTION=sqlite" "DB_DATABASE=database.sqlite"; fi
          printf '%s\n' "CACHE_STORE=file" "SESSION_DRIVER=file" "SESSION_SECURE_COOKIE=true" "QUEUE_CONNECTION=database" "MAIL_MAILER=log"
        ) > "$env"
        chown "$PEL_USER:$PEL_USER" "$env"; chmod 600 "$env"
        ok ".env angelegt (Datenbank-Zugang zufällig, nur in $env und $PEL_SECRETS)"
    fi
    # 9.5.3: .env kann aus der Panel-Vorlage stammen (APP_URL=http://panel.test, Web-Installer an, kein DB-Zugang) → eigene Werte erzwingen
    if ! grep -qx "APP_URL=https://$PEL_HOST" "$env" || ! grep -qx 'APP_INSTALLED=true' "$env" || ! grep -qx 'APP_ENV=production' "$env"; then
        local kv
        for kv in APP_ENV=production APP_DEBUG=false "APP_URL=https://$PEL_HOST" APP_INSTALLED=true APP_LOCALE=de "APP_TIMEZONE=$TZ_NAME" \
                  CACHE_STORE=file SESSION_DRIVER=file SESSION_SECURE_COOKIE=true QUEUE_CONNECTION=database; do pel_env_set "${kv%%=*}" "${kv#*=}"; done
        [ "$PEL_DB" = sqlite ] && { pel_env_set DB_CONNECTION sqlite; pel_env_set DB_DATABASE database.sqlite; }
        pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
        ok ".env angepasst: Adresse https://$PEL_HOST, Web-Installer aus (Einrichtung macht dieses Script)"
    fi
    if [ "$PEL_DB" = sqlite ] && [ ! -f "$PEL_DIR/database/database.sqlite" ]; then install -o "$PEL_USER" -g "$PEL_USER" -m 0640 /dev/null "$PEL_DIR/database/database.sqlite"; fi
    if ! grep -q '^APP_KEY=base64:' "$env"; then pel_artisan key:generate --force --no-interaction >/dev/null || die "APP_KEY konnte nicht erzeugt werden."; ok "APP_KEY erzeugt"; fi
}

pel_env_set() {   # pel_env_set KEY WERT – Zeile in der Panel-.env setzen/ergänzen (Wert nie auf einer Kommandozeile, Datei bleibt 0600)
    local env=$PEL_DIR/.env tmp
    tmp=$(mktemp "$env.XXXXXX") || return 1
    K=$1 V=$2 awk 'BEGIN{k=ENVIRON["K"]; v=ENVIRON["V"]} index($0, k "=") == 1 { if (!d) print k "=" v; d=1; next } { print } END { if (!d) print k "=" v }' "$env" > "$tmp"
    chmod 600 "$tmp"; chown "$PEL_USER:$PEL_USER" "$tmp" 2>/dev/null || true; mv -f "$tmp" "$env"
}
pel_db_setup() {
    [ "$PEL_DB" = mariadb ] || return 0
    local env=$PEL_DIR/.env
    local envpw; envpw=$(sed -n 's/^DB_PASSWORD=//p' "$env" 2>/dev/null | head -n1 | sed "s/^[\"']//; s/[\"']\$//")
    PEL_DB_PASS=${envpw:-${PEL_DB_PASS:-}}   # 9.5.3: die .env gilt (das Panel liest nur sie); pel_save übernimmt den Wert
    # 9.5.3: Sonderzeichen ($, #, Leerzeichen …) liest Laravel anders als mysql (z. B. „$x“ als Variable) → Anmeldung scheitert.
    # Nur Buchstaben/Ziffern sind auf beiden Seiten gleich – sonst ein neues Passwort (wird unten in .env und MariaDB gesetzt).
    if [ -n "$PEL_DB_PASS" ] && [[ ! "$PEL_DB_PASS" =~ ^[A-Za-z0-9]{16,}$ ]]; then
        PEL_DB_PASS=$(rand 32); warn "Datenbank-Passwort des Panels enthielt Zeichen, die Laravel anders liest – neues erzeugt (nur in $env und $PEL_SECRETS)"
    fi
    if [ -z "$PEL_DB_PASS" ]; then   # 9.5.3: fehlt überall → neues zufälliges Passwort (wird unten per ALTER USER gesetzt)
        PEL_DB_PASS=$(rand 32); ok "Datenbank-Passwort des Panels fehlte – neues erzeugt (nur in $env und $PEL_SECRETS)"
    fi
    if [ -f "$env" ] && { [ "$envpw" != "$PEL_DB_PASS" ] || ! grep -qx 'DB_CONNECTION=mariadb' "$env"; }; then   # .env muss zum Passwort passen, das unten gesetzt wird
        pel_env_set DB_CONNECTION mariadb; pel_env_set DB_HOST localhost; pel_env_set DB_PORT 3306; pel_env_set DB_SOCKET /run/mysqld/mysqld.sock
        pel_env_set DB_DATABASE "$PEL_DB_NAME"; pel_env_set DB_USERNAME "$PEL_DB_USER"; pel_env_set DB_PASSWORD "$PEL_DB_PASS"
    fi
    mysql --protocol=socket -uroot <<EOF || die "Panel-Datenbank/-Benutzer konnte nicht eingerichtet werden (MariaDB als root über den Socket)."
CREATE DATABASE IF NOT EXISTS \`$PEL_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$PEL_DB_USER'@'localhost' IDENTIFIED BY '$PEL_DB_PASS';
ALTER USER '$PEL_DB_USER'@'localhost' IDENTIFIED BY '$PEL_DB_PASS';
GRANT ALL PRIVILEGES ON \`$PEL_DB_NAME\`.* TO '$PEL_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    # 9.5.3: zwischengespeicherte Laravel-Einstellungen (altes Passwort) verwerfen, Warteschlange mit neuem Zugang starten
    pel_artisan config:clear --no-interaction >/dev/null 2>&1 || true
    PEL_RESTART_QUEUE=1
    # Probe: Anmeldung so, wie das Panel sie macht (Passwort über die Umgebung, nie auf der Kommandozeile)
    MYSQL_PWD=$PEL_DB_PASS mysql --protocol=socket -S /run/mysqld/mysqld.sock -u"$PEL_DB_USER" -N -e 'SELECT 1' "$PEL_DB_NAME" >/dev/null 2>&1 \
        || die "Anmeldung als „$PEL_DB_USER“ an „$PEL_DB_NAME“ klappt nicht – bitte „ghostnode bericht“ schicken (enthält keine Passwörter)."
    ok "Datenbank „$PEL_DB_NAME“, Benutzer „$PEL_DB_USER“ (nur lokal, Anmeldung geprüft)"
}

pel_migrate() {
    pel_artisan migrate --seed --force --no-interaction >/dev/null || die "Datenbank-Migration des Panels fehlgeschlagen – Protokoll: $PEL_DIR/storage/logs/"
    pel_artisan storage:link --no-interaction >/dev/null 2>&1 || true
    pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
    pel_artisan filament:optimize --no-interaction >/dev/null 2>&1 || true
    ok "Datenbank aktuell (migrate --seed)"
}

pel_admin() {   # erster Admin: Einmal-Passwort nur in $PEL_ADMIN_FILE (0600), nie auf dem Bildschirm
    local have out; out=$(pel_php_boot 'echo PHP_EOL, "GNCOUNT=", App\Models\User::count(), PHP_EOL;' 2>&1) || true
    have=$(sed -n 's/^GNCOUNT=//p' <<<"$out" | tail -1)
    if ! [[ "$have" =~ ^[0-9]+$ ]]; then   # 9.5.3: Grund zeigen (erste Fehlerzeile, Geheimnisse maskiert)
        grep -m3 -E 'SQLSTATE|Exception|Error|error' <<<"$out" | cut -c1-260 | sed -E 's/(pass(word)?|secret|token|key)([=:] *)[^ ,;]{6,}/\1\3•••/Ig; s/^/    /' >&2 || true
        die "Das Panel startet nicht (Benutzer nicht lesbar, Grund oben) – Protokoll: $PEL_DIR/storage/logs/"
    fi
    [ "$have" = 0 ] || { ok "Panel-Konten vorhanden ($have) – kein neuer Admin"; return 0; }
    local pw mail="${LE_EMAIL:-admin@$DOMAIN}"
    pw="$(rand 20)-$(rand 6)"
    pel_php_boot '$s = $app->make(App\Services\Users\UserCreationService::class); $s->handle(["email" => getenv("GN_MAIL"), "username" => "admin", "password" => getenv("GN_PW"), "root_admin" => true]); echo "ok";' \
        GN_MAIL="$mail" GN_PW="$pw" >/dev/null || die "Admin-Konto im Panel konnte nicht angelegt werden."
    ( umask 077; printf '%s\n' "# Pelican-Panel – erster Zugang ($(date '+%d.%m.%Y %H:%M')). Nur für root. Nach der ersten Anmeldung Passwort ändern," \
        "# Zwei-Faktor einschalten und diese Datei löschen." "Adresse:  https://$PEL_HOST" "Benutzer: admin" "E-Mail:   $mail" "Passwort: $pw" > "$PEL_ADMIN_FILE" )
    chmod 600 "$PEL_ADMIN_FILE"
    ok "Admin „admin“ angelegt – Einmal-Passwort steht in $PEL_ADMIN_FILE (bei der ersten Anmeldung ändern)"
}

pel_units() {   # Warteschlange als Dienst, Aufgabenplaner über den vorhandenen Cron
    if [ "$HAS_SYSTEMD" = 1 ]; then
        cat > /etc/systemd/system/pelican-queue.service <<EOF
# erzeugt von ghostnode-root.sh – Warteschlange des Gameserver-Panels (Pelican)
[Unit]
Description=Pelican-Panel Warteschlange (GhostNode)
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
User=$PEL_USER
Group=$PEL_USER
WorkingDirectory=$PEL_DIR
Environment=PATH=$PEL_BIN:/usr/local/bin:/usr/bin:/bin
ExecStart=/usr/bin/php$PEL_PHPV $PEL_DIR/artisan queue:work --tries=3 --sleep=3
Restart=always
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ProtectHome=true

[Install]
WantedBy=multi-user.target
EOF
        systemctl daemon-reload; svc enable pelican-queue
        if [ "${PEL_RESTART_QUEUE:-0}" = 1 ]; then systemctl restart pelican-queue || true; fi
    fi
    printf '# erzeugt von ghostnode-root.sh – Aufgabenplaner des Gameserver-Panels (Pelican)\nSHELL=/bin/sh\nPATH=%s:/usr/local/bin:/usr/bin:/bin\n* * * * * %s /usr/bin/php%s %s/artisan schedule:run >/dev/null 2>&1\n' \
        "$PEL_BIN" "$PEL_USER" "$PEL_PHPV" "$PEL_DIR" > /etc/cron.d/ghostnode-pelican
    chmod 644 /etc/cron.d/ghostnode-pelican
    ok "Warteschlange (pelican-queue) und Aufgabenplaner (Cron jede Minute)"
}

# GhostNode-Anmeldung als Standard im Panel (nur mit PEL_SSO=1 und PEL_SSO_AUTO=1, „ghostnode pelican sso an|aus“).
# Quelle gelesen (nur zur Orientierung): Pelican v1.0.0-rc.4 routes/auth.php (GET /auth/oauth/redirect/{driver}), Filament-Panels
# app (/login), admin (/admin/login), server (/server/login), Abmelden POST …/logout → Weiterleitung auf die Login-Seite;
# app/Http/Controllers/Auth/OAuthController.php (Fehler → /auth/login → /login, Erfolg → „/“). Plugin „Generic OIDC Providers“ 1.2.0:
# Anbieter-Kennung „ghostnode“ = {driver}.
#   GET …/login         → 302 /auth/oauth/redirect/ghostnode, außer: ?lokal=1 (Notzugang: normale Panel-Anmeldung für das Admin-Konto),
#                         Abmelde-Marke gn_pel_lo (nach „Abmelden“ bis zum Schließen des Browsers bzw. bis zum Klick auf „GhostNode“),
#                         Versuchs-Marke gn_pel_try (60 s – schlägt die Anmeldung fehl, zeigt das Panel seine Login-Seite mit Fehler
#                         statt einer Schleife), Livewire-Seitenwechsel (X-Livewire-Navigate) und alles außer GET.
#   POST …/logout        setzt gn_pel_lo (keine sofortige Neu-Anmeldung nach dem Abmelden).
#   GET /auth/oauth/redirect/ghostnode   löscht gn_pel_lo (die Person wählt die GhostNode-Anmeldung ausdrücklich).
#   /admin/login → nach der Anmeldung (das Panel leitet immer auf „/“) einmal weiter nach /admin (nur dieser feste Pfad).
pel_sso_auto_on() { [ "${PEL_SSO:-0}" = 1 ] && [ "${PEL_SSO_AUTO:-1}" = 1 ]; }
pel_nginx_sec() {   # Sicherheits-Header (in Blöcken mit eigenem add_header werden die des Servers nicht geerbt)
    echo "$1add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "$1add_header X-Content-Type-Options nosniff always;"
    echo "$1add_header Referrer-Policy strict-origin-when-cross-origin always;"
}
pel_nginx_front() {   # Anfrage direkt an index.php des Panels (Laravel liest REQUEST_URI)
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;"
    echo "        fastcgi_param SCRIPT_NAME /index.php;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:/run/php/pelican.sock;"
}
pel_nginx_sso_map() {   # http-Ebene (vor den server-Blöcken)
    echo "map \"\$request_method:\$arg_lokal:\$cookie_gn_pel_lo:\$cookie_gn_pel_try:\$http_x_livewire_navigate\" \$gn_pel_sso { default 0; \"GET::::\" 1; }"
    echo "map \$uri \$gn_pel_next { default \"\"; ~^/admin/ /admin; }"
    echo "map \"\$request_method:\$cookie_gn_pel_next\" \$gn_pel_go { default 0; \"GET:/admin\" 1; }"
}
pel_nginx_sso_locations() {   # im HTTPS-Block
    local ck="Path=/; Secure; HttpOnly; SameSite=Lax"
    echo "    # GhostNode-Anmeldung als Standard – Notzugang: https://$PEL_HOST/login?lokal=1"
    echo "    location ~ ^/(admin/|server/)?login\$ {"
    echo "        if (\$gn_pel_sso) {"
    echo "            add_header Set-Cookie \"gn_pel_try=1; Max-Age=60; $ck\" always;"
    echo "            add_header Set-Cookie \"gn_pel_next=\$gn_pel_next; Max-Age=300; $ck\" always;"
    echo "            add_header Cache-Control \"no-store\" always;"
    echo "            return 302 /auth/oauth/redirect/ghostnode;"
    echo "        }"
    echo "        try_files \$uri /index.php?\$query_string;"
    echo "    }"
    echo "    location = /auth/oauth/redirect/ghostnode {"
    echo "        add_header Set-Cookie \"gn_pel_lo=; Max-Age=0; $ck\" always;"
    pel_nginx_sec "        "
    pel_nginx_front
    echo "    }"
    echo "    location ~ ^/(admin/|server/)?logout\$ {"
    echo "        add_header Set-Cookie \"gn_pel_lo=1; $ck\" always;"
    pel_nginx_sec "        "
    pel_nginx_front
    echo "    }"
    echo "    location = / {"
    echo "        if (\$gn_pel_go) {"
    echo "            add_header Set-Cookie \"gn_pel_next=; Max-Age=0; $ck\" always;"
    echo "            return 302 /admin;"
    echo "        }"
    echo "        try_files \$uri /index.php?\$query_string;"
    echo "    }"
}

pel_nginx() {   # eigener Block für panel.<domain>: ohne Zertifikat nur ACME + Hinweis (kein Login über http), mit Zertifikat HTTPS
    local f=/etc/nginx/sites-available/ghostnode-pelican.conf cert=/etc/letsencrypt/live/$PEL_HOST v6="" tls="" bak=""
    [ -s /proc/net/if_inet6 ] && v6=1
    [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] && tls=1
    install -d -m 0755 /var/www/letsencrypt
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    {
        echo "# erzeugt von ghostnode-root.sh – Gameserver-Panel (Pelican) $PEL_HOST (nicht von Hand ändern)"
        if [ -n "$tls" ] && pel_sso_auto_on; then pel_nginx_sso_map; fi
        echo "server {"
        echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
        echo "    server_name $PEL_HOST;"
        echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
        if [ -n "$tls" ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
        else echo "    location / { default_type text/plain; return 503 \"Gameserver-Panel: HTTPS-Zertifikat fehlt noch (ghostnode pelican install).\"; }"; fi
        echo "}"
        if [ -n "$tls" ]; then
            echo "server {"
            echo "    listen 443 ssl;"; [ -n "$v6" ] && echo "    listen [::]:443 ssl;"
            echo "    server_name $PEL_HOST;"
            echo "    root $PEL_DIR/public;"
            echo "    index index.php;"
            echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
            echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
            echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
            echo "    add_header X-Content-Type-Options nosniff always;"
            echo "    add_header Referrer-Policy strict-origin-when-cross-origin always;"
            echo "    access_log /var/log/nginx/ghostnode-pelican.access.log;"; echo "    error_log /var/log/nginx/ghostnode-pelican.error.log error;"
            echo "    client_max_body_size 100m;"; echo "    client_body_timeout 120s;"; echo "    sendfile off;"
            if pel_sso_auto_on; then pel_nginx_sso_locations; fi
            echo "    location / { try_files \$uri \$uri/ /index.php?\$query_string; }"
            echo "    location ~ \\.php\$ {"
            echo "        fastcgi_split_path_info ^(.+\\.php)(/.+)\$;"
            echo "        fastcgi_pass unix:/run/php/pelican.sock;"
            echo "        fastcgi_index index.php;"
            echo "        include fastcgi_params;"
            echo "        fastcgi_param PHP_VALUE \"upload_max_filesize = 100M \\n post_max_size=100M\";"
            echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
            echo "        fastcgi_param HTTP_PROXY \"\";"
            echo "        fastcgi_intercept_errors off;"
            echo "        fastcgi_buffer_size 16k;"; echo "        fastcgi_buffers 4 16k;"
            echo "        fastcgi_connect_timeout 300;"; echo "        fastcgi_send_timeout 300;"; echo "        fastcgi_read_timeout 300;"
            echo "    }"
            echo "    location ~ /\\.(?!well-known) { deny all; }"
            echo "}"
        fi
    } > "$f"
    ln -sf "$f" /etc/nginx/sites-enabled/ghostnode-pelican.conf
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f /etc/nginx/sites-enabled/ghostnode-pelican.conf "$f"; fi
        die "nginx-Konfiguration für $PEL_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    ok "nginx: $PEL_HOST → $PEL_DIR/public$([ -n "$tls" ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')$([ -n "$tls" ] && pel_sso_auto_on && echo ' · Anmeldung: nur GhostNode (automatisch, Notzugang /login?lokal=1)')"
}

pel_cert() {   # eigenes Zertifikat für panel.<domain> (Name = Host, so wie Wings es erwartet), gleiches Webroot-Verfahren wie „certs“
    local cert=/etc/letsencrypt/live/$PEL_HOST
    if [ -s "$cert/fullchain.pem" ]; then return 0; fi
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $PEL_HOST – später: $0 pelican install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $PEL_HOST. Später: $0 certs, dann $0 pelican install"; return 0; }
    if ! dns_ok "$PEL_HOST"; then
        warn "$PEL_HOST zeigt (noch) nicht auf diesen Server ($(public_ip)) – erwartet über den Wildcard-Eintrag „*“ der Domain. DNS prüfen (getent hosts $PEL_HOST), dann: $0 pelican install"
        return 0
    fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$PEL_HOST" -d "$PEL_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $PEL_HOST nicht erhalten – Port 80 offen? Später: $0 pelican install"; return 0; }
    # Wings liest das Zertifikat beim Start – nach jeder Verlängerung neu starten
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    printf '#!/bin/sh\n# erzeugt von ghostnode-root.sh – Wings nach Verlängerung des Panel-Zertifikats neu starten\n[ "$RENEWED_LINEAGE" = "%s" ] || exit 0\n(systemctl try-restart pelican-wings || true) >/dev/null 2>&1\n(systemctl try-reload-or-restart nginx || service nginx reload) >/dev/null 2>&1\nexit 0\n' "$cert" > /etc/letsencrypt/renewal-hooks/deploy/ghostnode-pelican.sh
    chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ghostnode-pelican.sh
    ok "Zertifikat für $PEL_HOST (Verlängerung automatisch)"
}

pel_plugin_heal() {   # 9.5.3: Plugin-Tabelle fehlt → Panel bootet nicht (Plugin liest beim Start „generic_oidc_providers“).
    # Plugin kurz parken, Migrationen (Panel + Plugin) nachholen, zurücklegen. Klappt das nicht: Plugin bleibt geparkt, Panel läuft ohne GhostNode-Anmeldung.
    local p=$PEL_DIR/plugins/generic-oidc-providers park=$PEL_HOME/plugin-park out
    [ -d "$p" ] || return 0
    out=$(pel_php_boot 'echo PHP_EOL, "GNBOOT=ok", PHP_EOL;' 2>&1) || true
    grep -q '^GNBOOT=ok' <<<"$out" && return 0
    grep -q 'generic_oidc_providers' <<<"$out" || return 0
    warn "Plugin-Tabelle „generic_oidc_providers“ fehlt – wird nachgeholt (Plugin dafür kurz geparkt)."
    rm -rf "$park"; install -d -m 0750 -o "$PEL_USER" -g "$PEL_USER" "$park"
    mv "$p" "$park/"
    pel_artisan migrate --force --no-interaction >/dev/null 2>&1 || true
    if [ -d "$park/generic-oidc-providers/database/migrations" ]; then
        pel_artisan migrate --force --no-interaction --realpath --path="$park/generic-oidc-providers/database/migrations" >/dev/null 2>&1 || true
    fi
    mv "$park/generic-oidc-providers" "$PEL_DIR/plugins/"
    out=$(pel_php_boot 'echo PHP_EOL, "GNBOOT=ok", PHP_EOL;' 2>&1) || true
    if grep -q '^GNBOOT=ok' <<<"$out"; then ok "Plugin-Tabelle angelegt – Panel startet wieder"; rm -rf "$park"; return 0; fi
    mv "$p" "$park/"; PEL_SSO_SKIP=1
    warn "Plugin „Generic OIDC Providers“ geparkt ($park) – Panel läuft mit eigener Anmeldung; „Mit GhostNode anmelden“ bleibt aus."
}

pel_sso() {   # „Mit GhostNode anmelden“: offizielles Plugin „Generic OIDC Providers“ + OIDC-App auf der Webseite (Recht panel.access)
    PEL_SSO=0
    [ "${PEL_SSO_SKIP:-0}" = 1 ] && return 0
    if ! want web; then warn "Webseite läuft nicht auf diesem Server – Anmeldung mit GhostNode bitte später einrichten (Panel geht mit eigener Anmeldung)."; return 0; fi
    [ -f "$WEB_DIR/tools/pelican-oidc.php" ] || { warn "Webseite zu alt für die Panel-Anmeldung – zuerst: $0 update"; return 0; }
    [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ] || { warn "Anmeldung mit GhostNode erst mit HTTPS für $PEL_HOST."; return 0; }
    local tmp; tmp=$(mktemp -d)
    if [ ! -f "$PEL_DIR/plugins/generic-oidc-providers/plugin.json" ] || [ "$(cat "$PEL_DIR/plugins/.ghostnode-oidc-commit" 2>/dev/null)" != "$PEL_PLUGINS_COMMIT" ]; then
        git -c advice.detachedHead=false clone -q --filter=blob:none --no-checkout https://github.com/pelican-dev/plugins "$tmp/p" \
            && git -C "$tmp/p" -c advice.detachedHead=false checkout -q "$PEL_PLUGINS_COMMIT" -- generic-oidc-providers \
            && [ "$(git -C "$tmp/p" rev-parse "$PEL_PLUGINS_COMMIT^{commit}")" = "$PEL_PLUGINS_COMMIT" ] \
            || { rm -rf "$tmp"; warn "Plugin „Generic OIDC Providers“ nicht ladbar – Anmeldung mit GhostNode bleibt aus."; return 0; }
        rm -rf "$PEL_DIR/plugins/generic-oidc-providers"
        cp -a "$tmp/p/generic-oidc-providers" "$PEL_DIR/plugins/"
        echo "$PEL_PLUGINS_COMMIT" > "$PEL_DIR/plugins/.ghostnode-oidc-commit"
        chown -R "$PEL_USER:$PEL_USER" "$PEL_DIR/plugins"
    fi
    rm -rf "$tmp"
    pel_artisan p:plugin:install generic-oidc-providers --no-interaction >/dev/null 2>&1 || true   # meldet „already installed“, wenn schon da
    pel_artisan p:plugin:composer --no-interaction >/dev/null 2>&1 || true
    # OIDC-App auf der Webseite (idempotent); neues Geheimnis nur beim Anlegen oder wenn es hier fehlt
    local rot=() out cid sec
    [ -n "${PEL_OIDC_SECRET:-}" ] || rot=(--rotate)
    out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pelican-oidc.php" ensure "--panel-url=https://$PEL_HOST" "${rot[@]}") || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostNode bleibt aus."; return 0; }
    cid=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
    sec=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] || { warn "OIDC-App: unerwartete Antwort der Webseite – Anmeldung mit GhostNode bleibt aus."; return 0; }
    [ -n "$sec" ] && PEL_OIDC_SECRET=$sec
    PEL_OIDC_CLIENT_ID=$cid
    pel_save
    pel_php_boot '$m = Boy132\GenericOIDCProviders\Models\GenericOIDCProvider::firstOrNew(["id" => "ghostnode"]);
        $m->fill(["display_name" => "GhostNode", "display_color" => "#38d5e6", "base_url" => getenv("GN_BASE"), "client_id" => getenv("GN_CID"), "client_secret" => getenv("GN_SEC"),
            "create_missing_users" => true, "link_missing_users" => false, "verify_jwt" => true, "use_pkce" => true]);
        $m->save(); echo "ok";' GN_BASE="https://$DOMAIN" GN_CID="$PEL_OIDC_CLIENT_ID" GN_SEC="$PEL_OIDC_SECRET" >/dev/null 2>&1 \
        || { warn "OIDC-Anbieter im Panel nicht gespeichert (Plugin-Version?) – Anmeldung mit GhostNode bleibt aus. Protokoll: $PEL_DIR/storage/logs/"; return 0; }
    PEL_SSO=1
    ok "„Mit GhostNode anmelden“ im Panel (nur Konten mit Recht „panel.access“; Panel-Admin + 2FA bleiben als Rückfall)"
}
# <<< gn-pelican
