# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Module gn-pelican + gn-pelcmd (zwei Blöcke, ein Bereich: Gameserver-Panel Pelican): geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Gameserver-Panel (Pelican, optional – „ghostnode pelican install“): feste Versionen + SHA-256 (Stand 2026-12-12, Pelican 1.0.0 final; Prüfsummen aus checksum.txt/checksums.txt und selbst nachgerechnet).
# Auf 1.0.0 final (oder neuer) umstellen: Tags aus „git ls-remote --tags https://github.com/pelican-dev/panel“ bzw. „…/wings“,
# Prüfsummen aus checksum.txt (Panel) und checksums.txt (Wings) der jeweiligen GitHub-Veröffentlichung hier eintragen, Release-Hinweise
# lesen, dann „ghostnode update“ (macht vorher ein Backup, aktualisiert Panel + Wings und migriert die Datenbank).
PEL_PANEL_VERSION=v1.0.0
PEL_PANEL_SHA256=0c902f9757d8f5f876d57d26d0c4be821f3f0b074dc7cb5000028c79f6fd1d0d
PEL_WINGS_VERSION=v1.0.0
PEL_WINGS_SHA256_AMD64=384c869e94ce691474efe4443bfcdd393d7fa648dc4c3fef7ed8121188a60767
PEL_WINGS_SHA256_ARM64=e4c589bc0c085b13af9d8b33f4d1d1e8186f154e0ac5d86755f346034c407d23
# Composer 2.11.4: Quelle https://getcomposer.org/versions (stable) + https://getcomposer.org/download/2.11.4/composer.phar.sha256sum, am 2026-12-18 gegen den Download nachgerechnet; MIT (docs/third-party.md).
PEL_COMPOSER_VERSION=2.11.4                # getcomposer.org/download/<v>/composer.phar(.sha256sum)
PEL_COMPOSER_SHA256=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
PEL_PLUGINS_COMMIT=3a2a0bb42b4fdc1aede6a99659ba3eedab04018f   # github.com/pelican-dev/plugins (Generic OIDC Providers 1.2.0)
PEL_PHP=8.4                                # Panel braucht PHP 8.4/8.5; ältere PHP der Webseite bleibt, 8.4 kommt daneben
PEL_DOCKER_MAJOR=29                        # Docker CE aus download.docker.com, nur Updates innerhalb dieser Hauptversion
PEL_DOCKER_FPR=9DC858229FC7DD38854AE2D88D81803C0EBFCD88       # Docker-Paketschlüssel
PEL_SURY_FPR=15058500A0235D97F5D10063B188E2B695BD4743         # packages.sury.org (Debian, PHP)
PEL_ONDREJ_FPR=14AA40EC0831756756D7F66C4F4EA0AAE5267A6C       # PPA ondrej/php (Ubuntu)

# >>> gn-pelican (Gameserver-Panel Pelican, Teil 1: Installation, Datenbank, nginx, SSO (pel_*) – die Konstanten PEL_* stehen am Anfang dieser Datei)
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
PEL_COMPOSER_GLOBAL=${PEL_COMPOSER_GLOBAL:-/usr/local/bin/composer}   # gleiche geprüfte Datei auch im normalen PATH – „php artisan p:plugin:install“ ruft „composer“ auf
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
pel_is_down() { [ -f "$PEL_DIR/storage/framework/down" ]; }   # Laravel-Wartungsmodus aktiv (artisan down)
pel_up_if_stuck() {   # Panel hängt im Wartungsmodus, obwohl das Update fertig ist (z. B. Abbruch zwischen „down“ und „up“) → wieder einschalten
    pel_is_down || return 0
    [ "${PEL_PANEL_INSTALLED:-}" = "$PEL_PANEL_VERSION" ] && [ -f "$PEL_DIR/vendor/autoload.php" ] || { warn "Panel steht im Wartungsmodus, Update aber nicht fertig – zuerst: ghostnode pelican update"; return 0; }
    if pel_artisan up --no-interaction >/dev/null 2>&1 && ! pel_is_down; then ok "Panel war im Wartungsmodus hängen geblieben – wieder eingeschaltet"; else warn "Panel bleibt im Wartungsmodus – Protokoll: ghostnode pelican logs"; fi
}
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

pel_arch_set() {   # Wings-Prozessor + die dazu fest eingetragene SHA-256 (gemeinsam für Panel-Server und reinen Wings-Knoten, Block gn-wings)
    case "$(dpkg --print-architecture)" in amd64) PEL_ARCH=amd64; PEL_WINGS_SHA256=$PEL_WINGS_SHA256_AMD64 ;; arm64) PEL_ARCH=arm64; PEL_WINGS_SHA256=$PEL_WINGS_SHA256_ARM64 ;; *) die "Pelican Wings gibt es nur für amd64/arm64." ;; esac
}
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
    pel_arch_set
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
    elif ! dpkg -l 'mariadb-server' 'mysql-server*' 2>/dev/null | grep '^ii' >/dev/null; then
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
        gpg --show-keys --with-colons "$tmp/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" 2>/dev/null | grep "^fpr:*:*:*:*:*:*:*:*:$PEL_SURY_FPR:" >/dev/null \
            || { rm -rf "$tmp"; die "Schlüssel von packages.sury.org hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
        install -m 0644 "$tmp/x/usr/share/keyrings/debsuryorg-archive-keyring.gpg" /etc/apt/keyrings/ghostnode-php.gpg
        echo "deb [signed-by=/etc/apt/keyrings/ghostnode-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/ghostnode-php.list
        origin='origin packages.sury.org'
    else
        curl -fsSL --proto '=https' -m 60 "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x$PEL_ONDREJ_FPR" | gpg --dearmor > "$tmp/k.gpg" 2>/dev/null || true
        gpg --show-keys --with-colons "$tmp/k.gpg" 2>/dev/null | grep "^fpr:*:*:*:*:*:*:*:*:$PEL_ONDREJ_FPR:" >/dev/null || { rm -rf "$tmp"; die "PPA-Schlüssel (ondrej/php) hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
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
    new=$(printf '%s\n' "; erzeugt von ghostnode-root.sh – GhostServers (Pelican), eigener Benutzer und Socket" "[pelican]" "user = $PEL_USER" "group = $PEL_USER" \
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

pel_composer() {   # geprüftes composer.phar nach $PEL_BIN/composer UND $PEL_COMPOSER_GLOBAL (Plugins des Panels: „php artisan p:plugin:install“ braucht „composer“ im PATH)
    local tmp="" f
    for f in "$PEL_BIN/composer" "$PEL_COMPOSER_GLOBAL"; do
        if [ -x "$f" ] && echo "$PEL_COMPOSER_SHA256  $f" | sha256sum -c --quiet - >/dev/null 2>&1; then continue; fi
        if [ -z "$tmp" ]; then tmp=$(mktemp); pel_fetch "https://getcomposer.org/download/$PEL_COMPOSER_VERSION/composer.phar" "$PEL_COMPOSER_SHA256" "$tmp"; fi
        install -d -m 0755 "$(dirname "$f")"
        install -m 0755 "$tmp" "$f"
        ok "Composer $PEL_COMPOSER_VERSION (Prüfsumme geprüft) → $f"
    done
    [ -z "$tmp" ] || rm -f "$tmp"
    return 0
}
pel_bin_access() {   # Panel-Benutzer muss PHP-Verweis und Composer lesen können („Could not open input file …/composer“, 2026-12-09)
    chmod 0755 "$PEL_BIN" 2>/dev/null || true; chmod 0755 "$PEL_BIN/composer" 2>/dev/null || true
    gn_path_traverse "$PEL_BIN"
    id "$PEL_USER" >/dev/null 2>&1 || return 0
    runuser -u "$PEL_USER" -- test -r "$PEL_BIN/composer" 2>/dev/null \
        || die "Der Panel-Benutzer „$PEL_USER“ kann $PEL_BIN/composer nicht lesen (Rechte auf dem Weg dorthin: namei -l $PEL_BIN/composer) – nichts am Panel verändert."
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
    # Liste erst ablegen, dann prüfen: „tar … | grep -q“ kann unter pipefail trotz Treffer „falsch“ melden (tar bekommt SIGPIPE)
    if ! tar -tzf "$work/panel.tar.gz" > "$work/liste" || [ ! -s "$work/liste" ] || grep -qE '^/|(^|/)\.\.(/|$)' "$work/liste"; then rm -rf "$work"; die "Archiv enthält unsichere Pfade – abgebrochen."; fi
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
    echo "    # GhostID-Anmeldung als Standard – Notzugang: https://$PEL_HOST/login?lokal=1"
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
        echo "# erzeugt von ghostnode-root.sh – GhostServers (Pelican) $PEL_HOST (nicht von Hand ändern)"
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
            echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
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
    ok "nginx: $PEL_HOST → $PEL_DIR/public$([ -n "$tls" ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')$([ -n "$tls" ] && pel_sso_auto_on && echo ' · Anmeldung: nur GhostID (automatisch, Notzugang /login?lokal=1)')"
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
    warn "Plugin „Generic OIDC Providers“ geparkt ($park) – Panel läuft mit eigener Anmeldung; „Mit GhostID anmelden“ bleibt aus."
}

pel_sso() {   # „Mit GhostID anmelden“: offizielles Plugin „Generic OIDC Providers“ + OIDC-App auf der Webseite (Recht panel.access)
    PEL_SSO=0
    [ "${PEL_SSO_SKIP:-0}" = 1 ] && return 0
    if ! want web; then warn "Webseite läuft nicht auf diesem Server – Anmeldung mit GhostID bitte später einrichten (Panel geht mit eigener Anmeldung)."; return 0; fi
    [ -f "$WEB_DIR/tools/pelican-oidc.php" ] || { warn "Webseite zu alt für die Panel-Anmeldung – zuerst: $0 update"; return 0; }
    [ -s "/etc/letsencrypt/live/$PEL_HOST/fullchain.pem" ] || { warn "Anmeldung mit GhostID erst mit HTTPS für $PEL_HOST."; return 0; }
    local tmp; tmp=$(mktemp -d)
    if [ ! -f "$PEL_DIR/plugins/generic-oidc-providers/plugin.json" ] || [ "$(cat "$PEL_DIR/plugins/.ghostnode-oidc-commit" 2>/dev/null)" != "$PEL_PLUGINS_COMMIT" ]; then
        git -c advice.detachedHead=false clone -q --filter=blob:none --no-checkout https://github.com/pelican-dev/plugins "$tmp/p" \
            && git -C "$tmp/p" -c advice.detachedHead=false checkout -q "$PEL_PLUGINS_COMMIT" -- generic-oidc-providers \
            && [ "$(git -C "$tmp/p" rev-parse "$PEL_PLUGINS_COMMIT^{commit}")" = "$PEL_PLUGINS_COMMIT" ] \
            || { rm -rf "$tmp"; warn "Plugin „Generic OIDC Providers“ nicht ladbar – Anmeldung mit GhostID bleibt aus."; return 0; }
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
    out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/pelican-oidc.php" ensure "--panel-url=https://$PEL_HOST" "${rot[@]}") || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostID bleibt aus."; return 0; }
    cid=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
    sec=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] || { warn "OIDC-App: unerwartete Antwort der Webseite – Anmeldung mit GhostID bleibt aus."; return 0; }
    [ -n "$sec" ] && PEL_OIDC_SECRET=$sec
    PEL_OIDC_CLIENT_ID=$cid
    pel_save
    pel_php_boot '$m = Boy132\GenericOIDCProviders\Models\GenericOIDCProvider::firstOrNew(["id" => "ghostnode"]);
        $m->fill(["display_name" => "GhostID", "display_color" => "#38d5e6", "base_url" => getenv("GN_BASE"), "client_id" => getenv("GN_CID"), "client_secret" => getenv("GN_SEC"),
            "create_missing_users" => true, "link_missing_users" => false, "verify_jwt" => true, "use_pkce" => true]);
        $m->save(); echo "ok";' GN_BASE="https://$DOMAIN" GN_CID="$PEL_OIDC_CLIENT_ID" GN_SEC="$PEL_OIDC_SECRET" >/dev/null 2>&1 \
        || { warn "OIDC-Anbieter im Panel nicht gespeichert (Plugin-Version?) – Anmeldung mit GhostID bleibt aus. Protokoll: $PEL_DIR/storage/logs/"; return 0; }
    PEL_SSO=1
    ok "„Mit GhostID anmelden“ im Panel (nur Konten mit Recht „panel.access“; Panel-Admin + 2FA bleiben als Rückfall)"
}
# <<< gn-pelican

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

# Docker vergibt automatisch angelegte Netze nur aus GN_DOCKER_POOL – nie aus 172.22.x (Mailcow, fest 172.22.1.0/24), 172.18.x (Wings),
# 172.30.12x (Nextcloud) oder 10.95.25.x (Postfach). Vorher hatte sich nach einem Neustart Nextclouds internes Netz 172.22.0.0/16 genommen,
# Mailcow und Mastodon starteten nicht mehr (12.12.2026). Docker wird dafür NIE neu gestartet: gilt ab dem nächsten Docker-/Server-Neustart.
GN_DOCKER_POOL=${GN_DOCKER_POOL:-172.24.0.0/14}
# Zweiter Bereich (Dockers eigener Standard für die Bridge): belegen alte /16-Netze (172.24–172.27) den ersten ganz, findet Docker beim Start sonst
# kein Netz für seine Bridge und startet gar nicht („all predefined address pools have been fully subnetted“, 24.12.2026).
GN_DOCKER_POOL2=${GN_DOCKER_POOL2:-172.17.0.0/16}
GN_DOCKER_DAEMON=${GN_DOCKER_DAEMON:-/etc/docker/daemon.json}
pel_docker_pools() {
    local f=$GN_DOCKER_DAEMON rc
    command -v python3 >/dev/null 2>&1 || { warn "Docker-Adressbereich nicht gesetzt (python3 fehlt)"; return 0; }
    install -d -m 0755 "$(dirname "$f")"
    rc=0; python3 - "$f" "$GN_DOCKER_POOL" "$GN_DOCKER_POOL2" <<'PY' || rc=$?
import json, os, sys, tempfile
f, base, base2 = sys.argv[1:4]
soll = [{'base': base, 'size': 24}, {'base': base2, 'size': 24}]
try:
    with open(f) as h: raw = h.read()
    d = json.loads(raw) if raw.strip() else {}
except FileNotFoundError:
    d = {}
except ValueError:
    sys.exit(3)                                    # kaputte Datei: nie überschreiben
if not isinstance(d, dict): sys.exit(3)
alt = d.get('default-address-pools')
if alt == soll: sys.exit(4)
if alt is not None and alt != soll[:1]: sys.exit(2)   # eigene Festlegung der Besitzerin bleibt; nur unser früherer Einzelbereich wird ergänzt
d['default-address-pools'] = soll
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(f) or '.', prefix='.daemon.json.')
with os.fdopen(fd, 'w') as h: json.dump(d, h, indent=2); h.write('\n')
os.chmod(tmp, 0o644); os.replace(tmp, f)
PY
    case $rc in
        0) ok "Docker: neue Netze nur noch aus $GN_DOCKER_POOL, dann $GN_DOCKER_POOL2 (kein Konflikt mit Mailcow 172.22.1.x) – gilt ab dem nächsten Docker-Neustart, laufende Container unberührt" ;;
        4) ok "Docker: Adressbereiche für neue Netze gesetzt" ;;
        2) ok "Docker: eigener Adressbereich in $f bleibt (default-address-pools)" ;;
        3) warn "Docker: $f ist kein gültiges JSON – nicht verändert; bitte prüfen (Adressbereich $GN_DOCKER_POOL nicht gesetzt)" ;;
        *) warn "Docker: Adressbereich nicht gesetzt ($f)" ;;
    esac
    return 0
}
pel_docker_lebt() {   # 1 = Docker läuft nicht (Grund aus dem Protokoll nennen – sonst scheitert danach jeder Container-Dienst mit einer eigenen Folgemeldung)
    local why
    [ "$HAS_SYSTEMD" = 1 ] || return 0
    is_active docker && return 0
    systemctl reset-failed docker >/dev/null 2>&1 || true; systemctl start docker >/dev/null 2>&1 || true
    is_active docker && return 0
    why=$(journalctl -u docker -b -n 200 -o cat --no-pager 2>/dev/null | grep '^failed to start daemon' | tail -n 1 | cut -c1-300) || true
    warn "Docker startet nicht: ${why:-Grund: journalctl -u docker -b} – bis dahin stehen alle Container-Dienste (Mastodon, Mailcow, Nextcloud, GhostChat, Spielserver)"
    return 1
}
pel_docker() {
    if command -v docker >/dev/null; then ok "Docker vorhanden ($(docker --version 2>/dev/null | cut -d, -f1))"; pel_docker_pools; svc enable docker; pel_docker_lebt || true; return 0; fi
    step "Docker CE $PEL_DOCKER_MAJOR.x (offizielle Paketquelle)"
    install -d -m 0755 /etc/apt/keyrings
    local tmp; tmp=$(mktemp)
    curl -fsSL --proto '=https' -m 60 -o "$tmp" "https://download.docker.com/linux/$ID/gpg" || { rm -f "$tmp"; die "Docker-Schlüssel nicht ladbar."; }
    gpg --show-keys --with-colons "$tmp" 2>/dev/null | grep "^fpr:*:*:*:*:*:*:*:*:$PEL_DOCKER_FPR:" >/dev/null || { rm -f "$tmp"; die "Docker-Schlüssel hat nicht den erwarteten Fingerabdruck – abgebrochen."; }
    install -m 0644 "$tmp" /etc/apt/keyrings/docker.asc; rm -f "$tmp"
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$ID $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list
    printf 'Package: docker-ce docker-ce-cli docker-ce-rootless-extras\nPin: version 5:%s.*\nPin-Priority: 1001\n' "$PEL_DOCKER_MAJOR" > /etc/apt/preferences.d/ghostnode-docker
    apt-get update -qq
    apt-get install -y -qq docker-ce docker-ce-cli containerd.io >/dev/null || die "Docker ließ sich nicht installieren."
    pel_docker_pools                               # Docker liest die Datei beim Start: frisch installiert läuft noch kein Container → einmal neu starten
    systemctl restart docker >/dev/null 2>&1 || true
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
    # 🗄 Zusatzspeicher-Umzug läuft (Wings absichtlich angehalten): nichts neu starten – Wings schriebe sonst in den alten Ordner
    if declare -F sp_move_running >/dev/null && sp_move_running; then warn "Gameserver-Panel: Zusatzspeicher-Umzug läuft – Einrichten/Update übersprungen (danach erneut: ghostnode pelican install)."; return 1; fi
    pel_load; pel_preflight || return 1
    step "Gameserver-Panel (Pelican $PEL_PANEL_VERSION, Wings $PEL_WINGS_VERSION) – $PEL_HOST"
    local fresh=0; pel_installed || fresh=1
    if [ "$fresh" = 0 ] && [ "${PEL_PANEL_INSTALLED:-}" != "$PEL_PANEL_VERSION" ]; then
        if [ -x /usr/local/sbin/ghostnode-backup ]; then
            local brc=0; run_backup || brc=$?
            case $brc in
                0) ok "Backup vor dem Panel-Update" ;;
                3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt. Panel-Update läuft weiter." ;;
                *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2
                   die "Backup fehlgeschlagen (Code $brc, Grund oben; ganze Ausgabe: ghostnode backup) – Panel-Update abgebrochen (nichts verändert)." ;;
            esac
        fi
    fi
    pel_user
    pel_db_choose
    pel_php_setup
    pel_composer
    pel_bin_access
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
        pel_is_down && warn "Panel steht noch im Wartungsmodus – ghostnode pelican wartung aus"
    else
        pel_env; pel_db_setup; pel_plugin_heal
        pel_up_if_stuck
        ok "Panel ist auf $PEL_PANEL_VERSION"
    fi
    pel_admin
    pel_units
    pel_nginx; pel_cert; pel_nginx
    pel_sso
    pel_nginx   # GhostID-Anmeldung als Standard (nur mit eingerichtetem SSO + PEL_SSO_AUTO=1)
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
    pel_admin_sync || true   # RootAdmin → Panel-Admin (über die GhostID-Anmeldung)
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
    if ! pel_installed; then echo "GhostServers (Pelican): nicht eingerichtet – ghostnode pelican install"; return 0; fi
    pel_load
    echo "${c_b}GhostServers (Pelican)${c_0}  https://$PEL_HOST"
    echo "  Panel:      ${PEL_PANEL_INSTALLED:-?} (fest: $PEL_PANEL_VERSION) · PHP $PEL_PHPV · Datenbank $PEL_DB$([ "$PEL_DB" = mariadb ] && echo " ($PEL_DB_NAME)")"
    echo "  Wings:      ${PEL_WINGS_INSTALLED:-?} (fest: $PEL_WINGS_VERSION) · API $PEL_WINGS_API · SFTP $PEL_WINGS_SFTP · Konfiguration $([ -f /etc/pelican/config.yml ] && echo vorhanden || echo fehlt)"
    echo "  Anmeldung:  $(pel_sso_auto_on && echo 'nur GhostID (automatisch, Recht panel.access) · Notzugang /login?lokal=1 · ghostnode pelican sso an|aus' || { [ "${PEL_SSO:-0}" = 1 ] && echo 'GhostNode (Recht panel.access) + eigene Panel-Konten · ghostnode pelican sso an|aus' || echo 'nur eigene Panel-Konten'; })"
    echo "  Aussehen:   GhostNode-Look $([ "$PEL_THEME" = 1 ] && echo an || echo aus)$([ "$PEL_THEME" = 1 ] && [ ! -f "$PEL_DIR/plugins/ghostnode-theme/plugin.json" ] && echo ' (nicht eingespielt – ghostnode pelican theme an)') · ghostnode pelican theme an|aus"
    echo "  Unterbenutzer: Konto-Auswahl $([ "$PEL_SUBPICK" = 1 ] && echo an || echo aus)$([ "$PEL_SUBPICK" = 1 ] && [ ! -f "$PEL_DIR/plugins/ghostnode-subusers/plugin.json" ] && echo ' (nicht eingespielt – ghostnode pelican subuser-picker an)') · ghostnode pelican subuser-picker an|aus"
    echo "  Composer:   $(echo "$PEL_COMPOSER_SHA256  $PEL_COMPOSER_GLOBAL" | sha256sum -c --quiet - >/dev/null 2>&1 && echo "$PEL_COMPOSER_VERSION in $PEL_COMPOSER_GLOBAL (für Panel-Plugins)" || echo "fehlt/anderer Stand in $PEL_COMPOSER_GLOBAL – einspielen: ghostnode pelican update")"
    echo "  Plugins:    Panel-Plugins nur im Panel installieren (p:plugin:install, braucht Composer). Panel liefert nach halber Installation 500 (z. B. „Egg::gameQuery()“): Ordner $PEL_DIR/plugins/<Plugin> prüfen/entfernen, dann ghostnode pelican update"
    if pel_is_down; then warn "Panel steht im Wartungsmodus (Besucher sehen 503) – beenden: ghostnode pelican wartung aus"; fi
    local u; for u in pelican-queue pelican-wings "php$PEL_PHPV-fpm" docker; do printf '  %-18s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
}

cmd_pelican() {
    local sub=${ARGS[0]:-status}
    case "$sub" in status) ;; *) if declare -F sp_move_running >/dev/null && sp_move_running; then die "Zusatzspeicher-Umzug läuft – „ghostnode pelican $sub“ bitte danach (Stand: ghostnode speicher status)."; fi ;; esac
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
        wartung|maintenance) pel_installed || die "Nicht eingerichtet – zuerst: ghostnode pelican install"; pel_load
            case "${ARGS[1]:-status}" in
                status) if pel_is_down; then echo "Wartungsmodus: an (Besucher sehen 503)"; else echo "Wartungsmodus: aus"; fi ;;
                an) pel_artisan down --no-interaction >/dev/null 2>&1 || die "„artisan down“ fehlgeschlagen – ghostnode pelican logs"; ok "Panel im Wartungsmodus" ;;
                aus) pel_artisan up --no-interaction >/dev/null 2>&1 || true
                     pel_is_down && die "Panel bleibt im Wartungsmodus – ghostnode pelican logs"; ok "Wartungsmodus beendet – Panel wieder erreichbar" ;;
                *) die "Aufruf: ghostnode pelican wartung [an|aus|status]" ;;
            esac ;;
        logs|log) pel_installed || die "Nicht eingerichtet."; pel_load
            journalctl -u pelican-queue -u pelican-wings -n 80 --no-pager 2>/dev/null || true
            local l; l=$(ls -t "$PEL_DIR"/storage/logs/*.log 2>/dev/null | head -1 || true)
            if [ -n "$l" ]; then echo "── $l"; tail -n 40 "$l"; fi ;;
        *) die "Aufruf: ghostnode pelican [status|install|update|remove|wartung [an|aus|status]|logs|theme [an|aus]|subuser-picker [an|aus]|sso [an|aus|status]|grenzen [status|sync]]" ;;
    esac
}
# <<< gn-pelcmd
