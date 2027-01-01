# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-pixelfed: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# 📸 Pixelfed (optional – „ghostnode pixelfed install“): Bilder-Dienst auf pixel.<domain>. Pixelfed hat noch keine 1.0 – darum fest auf
# einen geprüften Stand: Tag UND Commit (Stand 2026-12-12: v0.15.2 = neuester Tag, Commit b19607f…, 22.10.2026; verlangt PHP ^8.4|^8.5,
# Laravel 13, Horizon 5). Neuer Stand: „git ls-remote --tags https://github.com/pixelfed/pixelfed“ (Tag → Commit), CHANGELOG.md + composer.json
# (PHP-Version, Erweiterungen) und config/remote-auth.php (OIDC-Schlüssel) des neuen Stands lesen, PXF_VERSION + PXF_COMMIT ändern, dann
# „ghostnode pixelfed update“ (Backup → Wartung → Sicherungspunkt Code + Datenbank → neuer Stand → Prüfung, sonst Rücknahme).
# „ghostnode update“ wechselt den Pixelfed-Stand NIE von selbst (nur Einstellungen, nginx, Dienste) – es meldet nur, dass einer wartet.
# Composer (MIT): getcomposer.org/download/<v>/composer.phar(.sha256sum) – gleiche Version wie beim Gameserver-Panel.
PXF_VERSION=v0.15.2
PXF_COMMIT=b19607f1315b45aead25bc827c5e691a62317894
PXF_REPO=https://github.com/pixelfed/pixelfed
PXF_COMPOSER_VERSION=2.11.4
PXF_COMPOSER_SHA256=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
PXF_PHP=8.4                                # Pixelfed v0.15.2: PHP ^8.4|^8.5 (composer.json)
# Mindest-PHP laut Sicherheitshinweisen zu Pixelfed v0.15.2 (Stand 2026-12-13): PHP ≥ 8.5.12 – darunter Warnung in check/status/update; „update“
# bricht ab, wenn der einzuspielende Pixelfed-Stand (PXF_VERSION) mindestens PXF_PHP_MIN_AB ist (verlangt es), sonst nur Warnung.
PXF_PHP_MIN=8.5.12
PXF_PHP_MIN_AB=v0.15.2

# >>> gn-pixelfed (📸 Pixelfed auf pixel.<domain> – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/pixelfed_root_test.sh)
# Eigene Umsetzung nach der offiziellen Doku (docs.pixelfed.org: Installation – Voraussetzungen, nginx, Horizon als Dienst, schedule:run jede
# Minute, ActivityPub, OAuth/passport:keys) und dem Quelltext des festen Stands v0.15.2 (config/remote-auth.php: PF_OIDC_*;
# app/Http/Controllers/RemoteOidcController.php: Kennung = OIDC-„sub“ in user_oidc_mappings, Name aus preferred_username, E-Mail Pflicht;
# app/Services/ConfigCacheService.php: Einstellungen der Admin-Oberfläche überschreiben die .env; config/instance.php: PAGE_404_HEADER/PAGE_404_BODY
# (Text der 404-Seite, ohne „Pixelfed“), ConfigCacheService::$allowed: uikit.custom.css + uikit.show_custom.css). Nichts übernommen.
#   Adresse     eigene Subdomain pixel.<domain> (--domain= beim ersten Einrichten), nginx-Block mit eigenem Zertifikat
#   Code        $PXF_DIR (git, fester Commit), gehört dem Linux-Benutzer „pixelfed“; nginx sieht nur public/ und storage/app/public
#   PHP         eigener FPM-Pool „pixelfed“ (Socket /run/php/pixelfed.sock), PHP ≥ 8.4 – die Webseite bleibt auf ihrer Version
#   Datenbank   eigene Datenbank „pixelfed“ + Benutzer in der vorhandenen MariaDB (nur localhost), Passwort zufällig nur in $PXF_ENV (0640 root)
#               und in der .env von Pixelfed (0600 pixelfed)
#   Cache/Queue eigener Valkey (sonst Redis < 7.4 – BSD; Redis 7.4 ist nicht OSI) nur über einen Unix-Socket als Benutzer pixelfed, kein Port
#   Dienste     ghostnode-pixelfed-horizon (Warteschlange), ghostnode-pixelfed-kv (Valkey), Cron schedule:run jede Minute,
#               ghostnode-pixelfed-wache.timer (jede Minute: Not-Aus → Wartung), ghostnode-pixelfed-sync.timer (10 min: Zugang abgleichen)
#   Anmeldung   „Mit GhostNode anmelden“ (PF_OIDC_*) gegen die OIDC der Webseite, App „pixelfed“, Recht pixelfed.access (Besitzerin vergibt).
#               Eigene Registrierung Standard aus (--registrierung=aus|pruefung|offen, „pruefung“ empfohlen, nur mit Mailversand; App-Registrierung
#               und Mastodon-Anmeldung immer aus). Notzugang: lokales Konto, Zugang in
#               $PXF_ADMIN_FILE (0600). Abgleich: Konten ohne Recht (gesperrt, gebannt, abgelaufen) werden in Pixelfed deaktiviert (Sitzungen,
#               Tokens weg) – wieder aktiviert werden nur die, die der Abgleich selbst deaktiviert hat.
#   Jugendfrei  Regeln + Beschreibung der Instanz: keine 18+-Inhalte; sensible Medien in öffentlichen Zeitleisten ausgeblendet.
#               Not-Aus der Webseite → Pixelfed in Wartung (artisan down = auch Föderation 503) + Horizon angehalten (nichts geht hinaus).
#   Backup      Hook in /etc/ghostnode/backup.d: Datenbank-Dump + storage/ (ohne Zwischenspeicher/Protokolle) + .env (APP_KEY, OAuth-Schlüssel)
#   Geheimnisse nie in argv, nie im Protokoll, nie im Stand für die Webseite ($PXF_STATE); Werte gehen nur über Dateien/Umgebung.
PXF_DIR=${PXF_DIR:-/var/www/pixelfed}
PXF_USER=${PXF_USER:-pixelfed}
PXF_HOME=${PXF_HOME:-/var/lib/ghostnode-pixelfed}
PXF_BIN=${PXF_BIN:-/opt/ghostnode/pixelfed-bin}      # php (Verweis auf die Pixelfed-PHP-Version) + composer
PXF_CONF=${PXF_CONF:-$CONF_DIR/pixelfed.conf}
PXF_ENV=${PXF_ENV:-$CONF_DIR/pixelfed.env}           # 0640 root: Datenbank-Passwort, OIDC-Zugang
PXF_ADMIN_FILE=${PXF_ADMIN_FILE:-$CONF_DIR/pixelfed-admin.txt}
PXF_STATE=${PXF_STATE:-/var/lib/ghostnode/pixelfed.json}
PXF_SAFETY=${PXF_SAFETY:-/var/lib/ghostnode/safety.json}   # Not-Aus/Wartung der Webseite (vom Agent) – Rückfall, wenn die Webseite nicht hier läuft
PXF_LOG=${PXF_LOG:-/var/log/ghostnode-pixelfed.log}
PXF_UNIT_DIR=${PXF_UNIT_DIR:-/etc/systemd/system}
PXF_NGINX_DIR=${PXF_NGINX_DIR:-/etc/nginx}
PXF_LE_LIVE=${PXF_LE_LIVE:-/etc/letsencrypt/live}
PXF_CRON=${PXF_CRON:-/etc/cron.d/ghostnode-pixelfed}
PXF_PHP_ETC=${PXF_PHP_ETC:-/etc/php}
PXF_PHP_BIN_DIR=${PXF_PHP_BIN_DIR:-/usr/bin}
PXF_KV_RUN=${PXF_KV_RUN:-/run/ghostnode-pixelfed-kv}
PXF_BACKUPS=${PXF_BACKUPS:-/var/backups/ghostnode}
PXF_BACKUP_BIN=${PXF_BACKUP_BIN:-/usr/local/sbin/ghostnode-backup}
PXF_LOCK=${PXF_LOCK:-/run/ghostnode-pixelfed.lock}   # eigene kleine Sperre (Not-Aus-Wache, nginx-Block, FPM-Pool) – nie die globale
# Kennung der Instanz – Standard „pixelfed“ (pixel.<domain>). Eine zweite Instanz (🔞 Darkroom, Block „gn-darkroom“, 68-darkroom.sh) nutzt
# dieselben Funktionen in einer Subshell mit eigenen Werten (dr_ctx): Dienste ghostnode-<ID>-*, FPM-Pool [<ID>] + Socket, nginx-Block,
# Backup-Hook backup.d/<ID>.sh + Fehler-Variable, Befehl in den Timern, Werkzeug der Webseite, Recht.
PXF_ID=${PXF_ID:-pixelfed}
PXF_CMD=${PXF_CMD:-pixelfed}                          # „ghostnode <CMD> wache|sync auto“ in den Timern, Hinweise
PXF_TOOL=${PXF_TOOL:-tools/pixelfed-oidc.php}         # Werkzeug der Webseite (OIDC-App, Liste für den Abgleich, Not-Aus-Stand)
PXF_PERM=${PXF_PERM:-pixelfed.access}
PXF_BK_VAR=${PXF_BK_VAR:-PXF_BACKUP_FEHLER}           # Fehler-Variable des Backup-Hooks (ghostnode-backup: *_BACKUP_FEHLER)
PXF_LABEL=${PXF_LABEL:-Pixelfed}
PXF_TITLE=${PXF_TITLE:-📸 Pixelfed}
PXF_PREFIX=${PXF_PREFIX:-pixel}                        # Vorschlag für die Subdomain
PXF_SOCK=/run/php/$PXF_ID.sock
PXF_CSS_FILE=${PXF_CSS_FILE:-$CONF_DIR/pixelfed-custom.css}   # eigene CSS (≤ 5000 Bytes, root) – wird bei update/einstellen neu gesetzt (Darkroom: darkroom-custom.css)
PXF_SITE=ghostnode-$PXF_ID.conf
PXF_DB_NAME=pixelfed
PXF_DB_USER=pixelfed
PXF_ADMIN_NAME=gnnotfall                              # lokales Notfall-Konto (Pixelfed erlaubt nur Buchstaben/Ziffern + ein Trennzeichen)
PXF_SYNC_MAX=${PXF_SYNC_MAX:-25}                      # mehr Sperren auf einmal → nichts tun (Schutz bei einer fehlerhaften Antwort der Webseite)
# 🧩 PXF_BIO_LEN … PXF_IMPORT: Grenzen + Instagram-Import (ghostnode pixelfed|darkroom einstellen, Zentrale → Dienste) – bleiben bei update
PXF_CONF_VARS=(PXF_HOST PXF_INSTALLED PXF_PHPV PXF_KV_BIN PXF_KV_PKG_OURS PXF_UPLOAD_BILD_MB PXF_UPLOAD_VIDEO_MB PXF_SSO PXF_FED PXF_READY PXF_BIO_LEN PXF_NAME_LEN PXF_CAPTION_LEN PXF_ALBUM_LEN PXF_IMPORT PXF_REG)
PXF_IFTAS_MAX_NEW=${PXF_IFTAS_MAX_NEW:-500}             # Föderation an: höchstens so viele neue Domain-Sperren je Lauf (IFTAS-Liste wie beim Mastodon-Modul)
PXF_ENV_VARS=(PXF_DB_PASS PXF_OIDC_CLIENT_ID PXF_OIDC_SECRET)

pxf_installed() { [ -f "$PXF_CONF" ]; }
pxf_load() {
    # shellcheck source=/dev/null
    if [ -f "$PXF_CONF" ] && conf_source_ok "$PXF_CONF"; then . "$PXF_CONF"; fi
    if [ ! -f "$PXF_CONF" ] && [ -n "${PXF_WANT_HOST:-}" ]; then PXF_HOST=$PXF_WANT_HOST; fi   # --domain= nur beim ersten Einrichten
    PXF_HOST=${PXF_HOST:-$PXF_PREFIX.${DOMAIN:-example.org}}
    PXF_UPLOAD_BILD_MB=${PXF_UPLOAD_BILD_MB:-15}; PXF_UPLOAD_VIDEO_MB=${PXF_UPLOAD_VIDEO_MB:-50}
    [[ "$PXF_UPLOAD_BILD_MB" =~ ^[1-9][0-9]{0,2}$ ]] || PXF_UPLOAD_BILD_MB=15
    [[ "$PXF_UPLOAD_VIDEO_MB" =~ ^[0-9]{1,3}$ ]] || PXF_UPLOAD_VIDEO_MB=50
    PXF_SSO=${PXF_SSO:-0}; [ "$PXF_ID" = darkroom ] && PXF_FED=${PXF_FED:-0} || PXF_FED=${PXF_FED:-1}; [ "$PXF_FED" = 1 ] || PXF_FED=0   # Föderation: GhostPictures Standard AN (Besitzerin 2026-12-13), wenn keine Wahl gespeichert ist; Darkroom immer AUS
    case "${PXF_REG:-aus}" in pruefung|offen) ;; *) PXF_REG=aus ;; esac              # eigene Registrierung: Standard AUS (--registrierung=)
    pxf_num_ok "${PXF_BIO_LEN:-}" 1 2000 || PXF_BIO_LEN=125; pxf_num_ok "${PXF_NAME_LEN:-}" 1 100 || PXF_NAME_LEN=30   # Vorgaben = Pixelfed (config/pixelfed.php)
    pxf_num_ok "${PXF_CAPTION_LEN:-}" 1 5000 || PXF_CAPTION_LEN=500; pxf_num_ok "${PXF_ALBUM_LEN:-}" 1 20 || PXF_ALBUM_LEN=10   # Album: bisher fest 10
    [ "${PXF_IMPORT:-0}" = 1 ] || PXF_IMPORT=0   # Instagram-Import (config pixelfed.import.instagram.enabled): Standard aus
    PXF_READY=${PXF_READY:-0}; PXF_KV_PKG_OURS=${PXF_KV_PKG_OURS:-0}
    return 0
}
pxf_num_ok() { [[ "${1:-}" =~ ^(0|[1-9][0-9]{0,3})$ ]] && [ "$1" -ge "$2" ] && [ "$1" -le "$3" ]; }   # pxf_num_ok WERT MIN MAX (ganze Zahl, ohne führende Null)
pxf_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$PXF_CONF" "${PXF_CONF_VARS[@]}"; chmod 640 "$PXF_CONF"; }
pxf_log() { ( umask 077; "$@" >>"$PXF_LOG" 2>&1 ); }   # Ausgaben nur ins Protokoll (0600)

# ---- Geheimnisse ($PXF_ENV, 0640 root:root): nur über diese Funktionen – Werte nie als Programm-Argument
pxf_env_get() { [ -f "$PXF_ENV" ] || return 0; sed -n "s/^$1='\\(.*\\)'\$/\\1/p" "$PXF_ENV" | tail -n 1; }
pxf_env_set() {   # pxf_env_set SCHLÜSSEL=WERT … (Shell-Funktion – kein neuer Prozess, nichts in argv)
    # shellcheck disable=SC2034   # werden über "${PXF_ENV_VARS[@]}" (save_kv) gelesen
    local PXF_DB_PASS PXF_OIDC_CLIENT_ID PXF_OIDC_SECRET kv k
    for k in "${PXF_ENV_VARS[@]}"; do printf -v "$k" '%s' "$(pxf_env_get "$k")"; done
    for kv in "$@"; do k=${kv%%=*}; case " ${PXF_ENV_VARS[*]} " in *" $k "*) printf -v "$k" '%s' "${kv#*=}" ;; *) die "Unbekannter Schlüssel $k" ;; esac; done
    install -d -m 0750 "$CONF_DIR"
    ( umask 027; save_kv "$PXF_ENV" "${PXF_ENV_VARS[@]}" ); chmod 640 "$PXF_ENV"; chown root:root "$PXF_ENV" 2>/dev/null || true
}

# ---- feste Werte prüfen (ohne gültigen Pin wird nichts installiert)
pxf_pins_ok() {
    local bad=0
    [[ "${PXF_VERSION:-}" =~ ^v[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ PXF_VERSION ungültig: ${PXF_VERSION:-leer}" >&2; bad=1; }
    [[ "${PXF_COMMIT:-}" =~ ^[0-9a-f]{40}$ ]] || { echo "  ✖ PXF_COMMIT ungültig (40 Hex-Zeichen nötig)" >&2; bad=1; }
    [ "${PXF_REPO:-}" = https://github.com/pixelfed/pixelfed ] || { echo "  ✖ PXF_REPO ist nicht das offizielle Repository" >&2; bad=1; }
    [[ "${PXF_COMPOSER_VERSION:-}" =~ ^[0-9]{1,2}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ PXF_COMPOSER_VERSION ungültig" >&2; bad=1; }
    [[ "${PXF_COMPOSER_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || { echo "  ✖ PXF_COMPOSER_SHA256 ungültig (64 Hex-Zeichen nötig)" >&2; bad=1; }
    return $bad
}
pxf_host_ok() {   # gültige Subdomain, nicht die Hauptdomain
    [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ] && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]
}
pxf_upload_mb() { local b=${PXF_UPLOAD_BILD_MB:-15} v=${PXF_UPLOAD_VIDEO_MB:-50}; [ "$v" -gt "$b" ] && echo "$v" || echo "$b"; }   # Pixelfed kennt nur EINE Grenze (MAX_PHOTO_SIZE)
pxf_media_types() { printf 'image/jpeg,image/png,image/gif,image/webp'; [ "${PXF_UPLOAD_VIDEO_MB:-50}" -gt 0 ] && printf ',video/mp4'; return 0; }

# ---- Mailversand + eigene Registrierung. Bestätigungsmails gehen an fremde Adressen – darum zählt nur ein Weg nach außen:
#   mailcow   umgeschaltete Mailcow (ghostnode mailcow umschalten): Submission <mail-host>:587 (STARTTLS) als no-reply@<mail-domain>; Passwort
#             (MCOW_NOREPLY_PASS) nur aus /etc/ghostnode/mailcow.env in die .env der Instanz (0600, Besitzer der Instanz) – nie argv/Protokoll
#   postfach  lokales Postfix des Scripts (127.0.0.1:25, ohne Zugangsdaten) – nur mit SMTP-Konto zum Weiterleiten oder eigenem Mailserver
# Ohne einen dieser Wege bleibt die Registrierung aus (gespeicherter Wert wirkt erst, wenn Mail wieder geht; neue Angabe wird abgelehnt).
pxf_mail_avail() {   # → „mailcow“ | „postfach“ auf stdout; Rückgabe 1 = kein Weg nach außen
    if declare -F mcow_live >/dev/null && mcow_live && declare -F mcow_env_get >/dev/null && [[ "$(mcow_env_get MCOW_NOREPLY_PASS)" =~ ^[A-Za-z0-9]{24,128}$ ]]; then echo mailcow; return 0; fi
    if declare -F pf_enabled >/dev/null && pf_enabled && ! { declare -F pf_mcow_live >/dev/null && pf_mcow_live; } \
       && { { declare -F pf_relay_ok >/dev/null && pf_relay_ok; } || { declare -F pf_mail_on >/dev/null && pf_mail_on; }; }; then echo postfach; return 0; fi
    return 1
}
pxf_reg() {   # wirksame Registrierung: aus | pruefung | offen (ohne Mailweg immer aus; Darkroom: nie offen)
    local r=${PXF_REG:-aus}
    case "$r" in pruefung|offen) pxf_mail_avail >/dev/null || r=aus ;; *) r=aus ;; esac
    [ "$r" = offen ] && [ "${PXF_REG_OFFEN_OK:-1}" != 1 ] && r=aus
    echo "$r"
}
pxf_mail_mode() {   # → mailcow | postfach | lokal (bisher: Postfix ohne Weg nach außen, Mails nur ins Postfach der Webseite); Rückgabe 1 = nur Protokoll
    if [ "${PXF_MAIL_NUR_REG:-0}" = 1 ] && [ "$(pxf_reg)" = aus ]; then return 1; fi   # Darkroom: Mail nur für die geprüfte Registrierung
    pxf_mail_avail && return 0
    if [ "${PXF_MAIL_NUR_REG:-0}" != 1 ] && declare -F pf_enabled >/dev/null && pf_enabled; then echo lokal; return 0; fi
    return 1
}
pxf_mcow_addr() { ( mcow_load; printf '%s %s\n' "$MCOW_HOST" "$MCOW_DOMAIN" ); }   # „mail.<domain> <domain>“ (Subshell: Werte von Mailcow bleiben dort)
pxf_mail_lines() {   # MAIL_*-Zeilen der .env (ohne Passwort – das setzt pxf_dotenv)
    local mm hd; mm=$(pxf_mail_mode) || mm=""
    case "$mm" in
        mailcow) hd=$(pxf_mcow_addr)
            printf '%s\n' MAIL_MAILER=smtp MAIL_DRIVER=smtp "MAIL_HOST=${hd%% *}" MAIL_PORT=587 MAIL_ENCRYPTION=tls MAIL_SCHEME=smtp "MAIL_USERNAME=no-reply@${hd#* }" MAIL_AUTO_TLS=true \
                "MAIL_FROM_ADDRESS=no-reply@${hd#* }" ;;
        postfach) printf '%s\n' MAIL_MAILER=smtp MAIL_DRIVER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=25 MAIL_ENCRYPTION=null MAIL_SCHEME=smtp MAIL_USERNAME=null MAIL_PASSWORD=null MAIL_AUTO_TLS=false \
                "MAIL_FROM_ADDRESS=noreply@${DOMAIN:-$PXF_HOST}" ;;
        lokal) printf '%s\n' MAIL_MAILER=smtp MAIL_DRIVER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=25 MAIL_ENCRYPTION=null MAIL_SCHEME=smtp MAIL_USERNAME=null MAIL_PASSWORD=null MAIL_AUTO_TLS=false ;;
        *) printf '%s\n' MAIL_MAILER=log MAIL_DRIVER=log MAIL_USERNAME=null MAIL_PASSWORD=null ;;   # kein Zugang bleibt in der .env stehen
    esac
}
pxf_reg_dotenv() {   # .env-Werte der Registrierung (die Admin-Oberfläche setzt pxf_settings zusätzlich)
    local r; r=$(pxf_reg)
    printf '%s\n' "OPEN_REGISTRATION=$([ "$r" = offen ] && echo true || echo false)" "INSTANCE_CUR_REG=$([ "$r" = pruefung ] && echo true || echo false)" \
        ENFORCE_EMAIL_VERIFICATION=true INSTANCE_CUR_REG_NOTIFY_ADMIN_ON_VERIFY=false INSTANCE_CUR_REG_NOTIFY_ADMIN_ON_USER_RESPONSE=false
}
pxf_reg_text() { case "$(pxf_reg)" in pruefung) echo "mit Prüfung (Registrierung wird von der Moderation geprüft)" ;; offen) echo "offen (mit E-Mail-Bestätigung)" ;; *) echo aus ;; esac; }

# ---- Befehle als Pixelfed-Benutzer im Code-Ordner – mit leerer Umgebung (Geheimnisse dieses Scripts gehen nie an Pixelfed).
# Jeder Aufruf als anderer Benutzer: 200>&- (die globale Sperre /run/ghostnode.lock bleibt beim Root-Script, wie in svc/nosd_restart) und
# setsid -w (eigene Sitzung: kein Zugriff auf das Terminal des Root-Scripts, TIOCSTI); stdin nur, wo Daten übergeben werden, sonst /dev/null.
pxf_run() { ( cd "$PXF_DIR" && setsid -w runuser -u "$PXF_USER" -- env -i PATH="$PXF_BIN:/usr/local/bin:/usr/bin:/bin" HOME="$PXF_HOME" COMPOSER_HOME="$PXF_HOME/composer" LANG=C.UTF-8 "$@" ) 200>&- 9>&-; }
pxf_artisan() { pxf_run php artisan "$@" </dev/null; }
# Der Dienst-Benutzer muss PHP + Composer in $PXF_BIN erreichen (echter Server 2026-12-13: /opt/ghostnode war 0750 root:root → „Could not open input file“).
# Prüft als pixelfed; ist der Weg gesperrt, wird der Elternordner (/opt/ghostnode, wie bei live/hr/bot/socialapi/mcp) auf 0755 gesetzt – sonst klarer Abbruch.
pxf_bin_ok() { local f; for f in "$PXF_BIN" "$PXF_BIN/php"; do pxf_as test -x "$f" </dev/null 2>/dev/null || return 1; done; pxf_as test -r "$PXF_BIN/composer" </dev/null 2>/dev/null; }
pxf_bin_access() {
    local par; par=$(dirname "$PXF_BIN")
    pxf_bin_ok && return 0
    if [ -d "$par" ] && [ ! -L "$par" ]; then
        chmod 0755 "$par" 2>/dev/null || true
        declare -F gn_path_traverse >/dev/null && gn_path_traverse "$PXF_BIN"
        if pxf_bin_ok; then ok "$par für Benutzer $PXF_USER durchgängig gemacht (0755) – PHP/Composer in $PXF_BIN sind lesbar"; return 0; fi
    fi
    warn "Benutzer $PXF_USER kann $PXF_BIN (php, composer) nicht lesen/ausführen – Ordner $par und Rechte prüfen (z. B. chmod 755 $par)."
    return 1
}
pxf_composer_run() { pxf_bin_access || return 1; pxf_run php "$PXF_BIN/composer" install --no-dev --optimize-autoloader --no-interaction --no-progress </dev/null; }
pxf_web() { ( cd /tmp && setsid -w runuser -u "$APP_USER" -- "$@" ) </dev/null 200>&- 9>&-; }   # Werkzeug der Webseite als Web-Benutzer
pxf_is_down() { [ -f "$PXF_DIR/storage/framework/down" ]; }
# kleines PHP im gestarteten Pixelfed (Laravel) – Werte über Umgebungsvariablen (GN_*, stehen in argv von env/runuser: nur Unkritisches);
# Geheimnisse (Passwort des Notfall-Kontos) nur über stdin
pxf_php_boot_in() { local code=$1; shift; pxf_run "$@" php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$code"; }   # mit stdin
pxf_php_boot() { pxf_php_boot_in "$@" </dev/null; }

# ---- Dateien, die das Script schreibt (Text auf stdout – so prüfbar)
pxf_pool_text() {   # open_basedir: Code + eigenes tmp; nicht gesperrt: proc_open (Symfony Process für ffmpeg/jpegoptim/optipng/pngquant –
    # die laufen zwar meist in Horizon (CLI, ohne diese Grenzen), Hochladen/Vorschau aber auch im Web)
    local mb; mb=$(pxf_upload_mb)
    printf '%s\n' "; erzeugt von ghostnode-root.sh – Pixelfed ($PXF_HOST), eigener Benutzer und Socket" "[$PXF_ID]" "user = $PXF_USER" "group = $PXF_USER" \
        "listen = $PXF_SOCK" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660" \
        "pm = dynamic" "pm.max_children = 16" "pm.start_servers = 2" "pm.min_spare_servers = 1" "pm.max_spare_servers = 4" "pm.max_requests = 500" \
        "php_admin_value[upload_max_filesize] = ${mb}M" "php_admin_value[post_max_size] = $((mb + 5))M" "php_admin_value[memory_limit] = 512M" \
        "php_admin_value[max_execution_time] = 300" "php_admin_value[date.timezone] = ${TZ_NAME:-Europe/Berlin}" \
        "php_admin_value[open_basedir] = $PXF_DIR:$PXF_HOME/tmp:/etc/ssl/certs:/usr/share/zoneinfo:/dev/urandom" \
        "php_admin_value[upload_tmp_dir] = $PXF_HOME/tmp" "php_admin_value[sys_temp_dir] = $PXF_HOME/tmp" "env[TMPDIR] = $PXF_HOME/tmp" \
        "php_admin_value[disable_functions] = exec,passthru,shell_exec,system,popen,pcntl_exec,dl,show_source,highlight_file" \
        "php_admin_flag[expose_php] = off" "php_admin_flag[display_errors] = off" "php_admin_value[session.cookie_secure] = 1"
}
pxf_kv_conf_text() {   # eigener Valkey/Redis: nur Unix-Socket (kein Port), Daten in $PXF_HOME/kv (Warteschlange übersteht Neustarts)
    printf '%s\n' "# erzeugt von ghostnode-root.sh – Cache + Warteschlange für Pixelfed (nur Unix-Socket, kein Netz)" \
        "port 0" "unixsocket $PXF_KV_RUN/kv.sock" "unixsocketperm 770" "dir $PXF_HOME/kv" "appendonly yes" 'save ""' \
        "maxmemory 256mb" "maxmemory-policy noeviction" "daemonize no" "supervised no" "loglevel warning" 'logfile ""' "protected-mode yes"
}
pxf_kv_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Cache + Warteschlange für Pixelfed (eigene Valkey-/Redis-Instanz, nur Unix-Socket)
[Unit]
Description=$PXF_LABEL: Cache und Warteschlange (GhostNode)
After=network.target

[Service]
Type=simple
User=$PXF_USER
Group=$PXF_USER
RuntimeDirectory=$(basename "$PXF_KV_RUN")
RuntimeDirectoryMode=0750
ExecStart=${PXF_KV_BIN:-/usr/bin/valkey-server} $PXF_HOME/kv.conf
Restart=always
RestartSec=2
NoNewPrivileges=true
PrivateTmp=true
PrivateDevices=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$PXF_HOME/kv
RestrictAddressFamilies=AF_UNIX
CapabilityBoundingSet=
LockPersonality=true
RestrictRealtime=true
RestrictSUIDSGID=true

[Install]
WantedBy=multi-user.target
EOF
}
pxf_horizon_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Warteschlange von Pixelfed (Laravel Horizon)
[Unit]
Description=$PXF_LABEL: Warteschlange Horizon (GhostNode)
After=network-online.target mariadb.service ghostnode-$PXF_ID-kv.service
Requires=ghostnode-$PXF_ID-kv.service
Wants=network-online.target

[Service]
User=$PXF_USER
Group=$PXF_USER
WorkingDirectory=$PXF_DIR
Environment=PATH=$PXF_BIN:/usr/local/bin:/usr/bin:/bin
ExecStart=/usr/bin/php${PXF_PHPV:-$PXF_PHP} $PXF_DIR/artisan horizon
ExecStop=/usr/bin/php${PXF_PHPV:-$PXF_PHP} $PXF_DIR/artisan horizon:terminate
UMask=0022
Restart=always
RestartSec=5
TimeoutStopSec=120
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ProtectHome=true

[Install]
WantedBy=multi-user.target
EOF
}
pxf_timer_texts() {   # pxf_timer_texts NAME INTERVALL BEFEHL-ARGUMENT → Dienst + Timer (Root-Script mit „auto“: bei laufender Sperre still übersprungen)
    local n=$1 iv=$2 sub=$3
    printf '%s\n' "# erzeugt von ghostnode-root.sh – Pixelfed: $sub" "[Unit]" "Description=$PXF_LABEL: $sub (GhostNode)" "" "[Service]" "Type=oneshot" \
        "ExecStart=${PXF_GHOSTNODE_BIN:-/usr/local/bin/ghostnode} $PXF_CMD $sub auto" "TimeoutStartSec=300" > "$PXF_UNIT_DIR/ghostnode-$PXF_ID-$n.service"
    printf '%s\n' "# erzeugt von ghostnode-root.sh – Pixelfed: $sub" "[Unit]" "Description=$PXF_LABEL: $sub alle $iv (GhostNode)" "" "[Timer]" "OnBootSec=2min" \
        "OnUnitActiveSec=$iv" "AccuracySec=15s" "" "[Install]" "WantedBy=timers.target" > "$PXF_UNIT_DIR/ghostnode-$PXF_ID-$n.timer"
}
pxf_cron_text() { printf '# erzeugt von ghostnode-root.sh – Aufgabenplaner von Pixelfed (jede Minute)\nSHELL=/bin/sh\nPATH=%s:/usr/local/bin:/usr/bin:/bin\n* * * * * %s /usr/bin/php%s %s/artisan schedule:run >/dev/null 2>&1\n' \
    "$PXF_BIN" "$PXF_USER" "${PXF_PHPV:-$PXF_PHP}" "$PXF_DIR"; }

# ---- .env von Pixelfed: Schlüssel, die das Script verwaltet (bei jedem Lauf gesetzt) – Geheimnisse kommen getrennt dazu
pxf_dotenv_plain() {   # KEY=WERT je Zeile (keine Geheimnisse)
    local mb from; mb=$(pxf_upload_mb); from="pixel@${DOMAIN:-$PXF_HOST}"
    local fed=false; [ "${PXF_FED:-0}" = 1 ] && fed=true
    printf '%s\n' 'APP_NAME="GhostNode Bilder"' APP_ENV=production APP_DEBUG=false "APP_URL=https://$PXF_HOST" "APP_DOMAIN=$PXF_HOST" "ADMIN_DOMAIN=$PXF_HOST" \
        SESSION_DOMAIN=null TRUST_PROXIES=127.0.0.1 APP_LOCALE=de APP_FALLBACK_LOCALE=en FORCE_HTTPS_URLS=true ENABLE_CONFIG_CACHE=true \
        DB_CONNECTION=mysql DB_HOST=localhost DB_PORT=3306 DB_SOCKET=/run/mysqld/mysqld.sock "DB_DATABASE=$PXF_DB_NAME" "DB_USERNAME=$PXF_DB_USER" \
        REDIS_CLIENT=phpredis REDIS_SCHEME=null "REDIS_HOST=$PXF_KV_RUN/kv.sock" REDIS_PORT=0 REDIS_PASSWORD=null REDIS_PREFIX=pixelfed_ HORIZON_PREFIX=pixelfed-horizon- \
        CACHE_STORE=redis CACHE_DRIVER=redis QUEUE_DRIVER=redis QUEUE_CONNECTION=redis SESSION_DRIVER=database BROADCAST_DRIVER=log LOG_CHANNEL=daily LOG_LEVEL=warning \
        'PAGE_404_HEADER="Seite nicht gefunden"' 'PAGE_404_BODY="Der Link ist möglicherweise fehlerhaft oder die Seite wurde entfernt."' \
        "ACTIVITY_PUB=$fed" "AP_REMOTE_FOLLOW=$fed" "AP_INBOX=$fed" "AP_OUTBOX=$fed" "AP_SHAREDINBOX=$fed" OAUTH_ENABLED=true \
        PF_ALLOW_APP_REGISTRATION=false PF_LOGIN_WITH_MASTODON_ENABLED=false PF_ADMIN_INVITES_ENABLED=false \
        PF_HIDE_NSFW_ON_PUBLIC_FEEDS=true STORIES_ENABLED=false PF_ENABLE_CLOUD=false PF_INSTANCE_USE_BEAGLE_API=false INSTANCE_NOTIFY_APP_GATEWAY=false \
        IMAGE_DRIVER=gd PF_OPTIMIZE_IMAGES=true PF_OPTIMIZE_VIDEOS=true "MAX_PHOTO_SIZE=$((mb * 1024))" "MEDIA_TYPES=$(pxf_media_types)" "MAX_ALBUM_LENGTH=${PXF_ALBUM_LEN:-10}" \
        "MAX_BIO_LENGTH=${PXF_BIO_LEN:-125}" "MAX_NAME_LENGTH=${PXF_NAME_LEN:-30}" "MAX_CAPTION_LENGTH=${PXF_CAPTION_LEN:-500}" \
        "IMPORT_INSTAGRAM=$([ "${PXF_IMPORT:-0}" = 1 ] && echo true || echo false)" \
        "INSTANCE_DESCRIPTION=\"GhostNode Bilder – jugendfrei: keine 18+-Inhalte. $([ "$(pxf_reg)" = aus ] && echo 'Anmeldung nur mit der GhostID.' || echo 'Anmeldung mit der GhostID oder eigene Registrierung.')\"" INSTANCE_CONTACT_FORM=false \
        'MAIL_FROM_NAME="GhostNode Bilder"'
    pxf_reg_dotenv
    local ml; ml=$(pxf_mail_lines)
    printf '%s\n' "$ml"
    grep -q '^MAIL_FROM_ADDRESS=' <<<"$ml" || printf '%s\n' "MAIL_FROM_ADDRESS=$from"
    if [ "${PXF_SSO:-0}" = 1 ]; then
        printf '%s\n' PF_OIDC_ENABLED=true 'PF_OIDC_SCOPES="openid profile email"' "PF_OIDC_AUTHORIZE_URL=https://$DOMAIN/oauth/authorize" "PF_OIDC_TOKEN_URL=https://$DOMAIN/oauth/token" \
            "PF_OIDC_PROFILE_URL=https://$DOMAIN/oauth/userinfo" "PF_OIDC_LOGOUT_URL=https://$DOMAIN/" PF_OIDC_USERNAME_FIELD=preferred_username PF_OIDC_FIELD_ID=sub
    else printf '%s\n' PF_OIDC_ENABLED=false; fi
}
# Grenze root ↔ pixelfed: $PXF_DIR gehört dem Dienst-Benutzer – root liest/schreibt dort NIE selbst (ein gelegter Verweis könnte root auf fremde
# Dateien lenken). .env lesen/schreiben, Rechte setzen, git, composer und artisan laufen als pixelfed; Inhalte gehen über stdin/stdout.
pxf_as() { setsid -w runuser -u "$PXF_USER" -- "$@" 200>&- 9>&-; }   # stdin bleibt (z. B. .env schreiben) – sonst Aufrufer mit </dev/null
pxf_dotenv_read() { pxf_as sh -c '[ -f "$1" ] && cat "$1"; exit 0' sh "$PXF_DIR/.env" </dev/null 2>/dev/null || true; }
pxf_dotenv_write() { pxf_as sh -c 'umask 077; cat > "$1.gn-neu" && mv -f "$1.gn-neu" "$1"' sh "$PXF_DIR/.env"; }   # stdin → .env (0600, als pixelfed)
pxf_dotenv_get() { pxf_dotenv_read | sed -n "s/^$1=//p" | tail -n 1; return 0; }
pxf_appkey_ok() { case "$(pxf_dotenv_get APP_KEY)" in base64:?*) return 0 ;; esac; return 1; }   # „APP_KEY gesetzt“ (Wert wird nie ausgegeben)
pxf_dotenv() {   # alle verwalteten Schlüssel + Geheimnisse setzen (übrige Zeilen bleiben); → PXF_ENV_CHANGED=1, wenn sich etwas geändert hat
    local cur want new
    PXF_ENV_CHANGED=0
    cur=$(pxf_dotenv_read)
    want=$(pxf_dotenv_plain; printf 'DB_PASSWORD=%s\n' "$(pxf_env_get PXF_DB_PASS)"
        # APP_KEY: nur setzen, wenn noch keiner da ist (nie neu erzeugen – sonst sind verschlüsselte Daten/Sitzungen verloren). Root erzeugt ihn selbst:
        # „artisan key:generate“ ersetzt nur eine vorhandene APP_KEY=-Zeile und tut sonst nichts (Pixelfed liefert nur .env.example, unsere .env hat keine).
        case "$(printf '%s\n' "$cur" | sed -n 's/^APP_KEY=//p' | tail -n 1)" in base64:?*) ;; *) printf 'APP_KEY=base64:%s\n' "$(openssl rand -base64 32)" ;; esac
        if [ "${PXF_SSO:-0}" = 1 ]; then printf 'PF_OIDC_CLIENT_ID=%s\nPF_OIDC_CLIENT_SECRET=%s\n' "$(pxf_env_get PXF_OIDC_CLIENT_ID)" "$(pxf_env_get PXF_OIDC_SECRET)"; fi
        if [ "$(pxf_mail_mode 2>/dev/null)" = mailcow ]; then printf 'MAIL_PASSWORD=%s\n' "$(mcow_env_get MCOW_NOREPLY_PASS)"; fi)
    # Werte nur über die Umgebung an awk (nie in argv): je Schlüssel die erste Zeile ersetzen, weitere gleiche Zeilen entfernen, fehlende anhängen
    new=$(printf '%s\n' "$cur" | GN_WANT="$want" awk 'BEGIN { n = split(ENVIRON["GN_WANT"], w, "\n"); for (i = 1; i <= n; i++) { if (w[i] == "") continue; p = index(w[i], "="); k = substr(w[i], 1, p - 1); v[k] = w[i]; ord[++m] = k } }
        { p = index($0, "="); k = (p > 1 && $0 !~ /^#/) ? substr($0, 1, p - 1) : ""; if (k != "" && (k in v)) { if (!(k in done)) { print v[k]; done[k] = 1 } next } print }
        END { for (i = 1; i <= m; i++) if (!(ord[i] in done)) print v[ord[i]] }' | sed '/./,$!d')
    [ "$new" = "$cur" ] && return 0
    printf '%s\n' "$new" | pxf_dotenv_write || { warn "Pixelfed: .env nicht geschrieben."; return 1; }
    PXF_ENV_CHANGED=1
}

pxf_nginx_text() {   # pxf_nginx_text MIT_TLS(0|1) → nginx-Block (ohne Zertifikat: nur ACME + Hinweis, kein Login über http)
    local tls=${1:-0} cert=$PXF_LE_LIVE/$PXF_HOST v6="" mb; mb=$(pxf_upload_mb)
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Pixelfed $PXF_HOST (nicht von Hand ändern; neu: ghostnode pixelfed install)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $PXF_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Pixelfed: HTTPS-Zertifikat fehlt noch (ghostnode pixelfed install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $PXF_HOST;"
    echo "    root $PXF_DIR/public;"
    echo "    index index.php;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy strict-origin-when-cross-origin always;"
    echo "    access_log /var/log/nginx/ghostnode-pixelfed.access.log;"; echo "    error_log /var/log/nginx/ghostnode-pixelfed.error.log error;"
    echo "    client_max_body_size $((mb + 5))m;"; echo "    client_body_timeout 300s;"
    echo "    charset utf-8;"
    if pxf_notaus; then   # Not-Aus der Webseite: root-kontrollierter Kill-Switch – nichts erreicht PHP (auch keine Föderation)
        echo "    # GN-PIXELFED-NOTAUS (ghostnode pixelfed wache) – aufgehoben, sobald der Not-Aus der Webseite aus ist"
        echo "    location / { default_type text/plain; add_header Retry-After 600 always; return 503 \"Pixelfed ist gerade in Wartung.\"; }"
        echo "}"
        return 0
    fi
    # eigene Registrierung aus: nur „Mit GhostNode anmelden“ legt Konten an (Pixelfed prüft OPEN_REGISTRATION zusätzlich selbst); mit Registrierung
    # (pruefung/offen) leitet Pixelfed /register selbst weiter (Antrag /auth/sign_up bzw. Formular) und Passwort-Zurücksetzen per Mail ist nötig
    if [ "$(pxf_reg)" = aus ]; then
        echo "    location = /register { return 302 /login; }"
        echo "    location ^~ /password/ { return 404; }"   # kein Passwort-Zurücksetzen per Mail: Konten kommen nur über GhostID (lokales Passwort: ghostnode $PXF_CMD passwort NAME)
    fi
    echo "    location ^~ /i/app-email-verify { return 404; }"   # App-Registrierung bleibt immer aus
    echo "    location ~ \\.php\$ {"
    echo "        if (\$uri != /index.php) { return 404; }"   # nur der Einstieg – nie andere PHP-Dateien (z. B. in storage/)
    echo "        fastcgi_split_path_info ^(.+\\.php)(/.+)\$;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:$PXF_SOCK;"
    echo "        fastcgi_read_timeout 300;"
    echo "        fastcgi_buffer_size 32k;"; echo "        fastcgi_buffers 8 32k;"
    echo "    }"
    echo "    location / { try_files \$uri \$uri/ /index.php?\$query_string; }"
    echo "    location = /favicon.ico { access_log off; log_not_found off; }"
    echo "    location = /robots.txt { access_log off; log_not_found off; }"
    echo "    location ~ /\\.(?!well-known).* { deny all; }"
    echo "}"
}
pxf_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner): Pixelfed (Datenbank, Medien, .env mit APP_KEY + OAuth-Schlüssel)
if [ -f $PXF_CONF ] && [ -d $PXF_DIR ]; then
    { mysqldump --single-transaction --routines --default-character-set=utf8mb4 $PXF_DB_NAME | gzip > "\$W/$PXF_ID-datenbank.sql.gz"
      tar -czf "\$W/$PXF_ID-daten.tar.gz" -C $PXF_DIR --exclude=./storage/logs --exclude=./storage/framework/cache --exclude=./storage/framework/views --exclude=./storage/debugbar .env storage ; } \\
        || { echo "Pixelfed-Backup fehlgeschlagen" >&2; $PXF_BK_VAR=1; }
fi
EOF
}

# ---- Einrichten: Bausteine
pxf_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: ghostnode install"
    pxf_pins_ok || die "Pixelfed-Stand nicht fest eingetragen (siehe oben) – nichts installiert."
    pxf_host_ok "$PXF_HOST" || die "Ungültige Adresse „$PXF_HOST“ (Subdomain wie pixel.${DOMAIN:-example.org})."
    [ "${FRONT:-nginx}" = nginx ] || die "Pixelfed braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    if [ -d "$PXF_DIR" ] && ! pxf_installed && [ -n "$(ls -A "$PXF_DIR" 2>/dev/null)" ] && [ ! -f "$PXF_HOME/.von-ghostnode" ]; then   # nach „remove“ (Daten behalten) geht es weiter
        die "$PXF_DIR gibt es schon, wurde aber nicht von diesem Script eingerichtet – nichts verändert."
    fi
}
pxf_user() {
    id -u "$PXF_USER" >/dev/null 2>&1 || useradd --system --home-dir "$PXF_HOME" --shell /usr/sbin/nologin --user-group "$PXF_USER" || die "Benutzer $PXF_USER ließ sich nicht anlegen."
    install -d -m 0750 -o root -g "$PXF_USER" "$PXF_HOME"   # root schreibt hier (kv.conf, Marken, Abgleich) – pixelfed darf nur lesen
    install -d -m 0750 -o "$PXF_USER" -g "$PXF_USER" "$PXF_HOME/kv" "$PXF_HOME/composer"; install -d -m 0700 -o "$PXF_USER" -g "$PXF_USER" "$PXF_HOME/tmp"
    install -d -m 0700 "$PXF_HOME/rollback"   # nur root: Sicherungspunkt vor Updates
    [ -f "$PXF_HOME/.von-ghostnode" ] || { echo "# $PXF_DIR wurde von ghostnode-root.sh eingerichtet" > "$PXF_HOME/.von-ghostnode"; chmod 644 "$PXF_HOME/.von-ghostnode"; }
}
pxf_php_choose() {   # → PXF_PHPV: PHP der Webseite, wenn 8.4/8.5; sonst die des Gameserver-Panels (falls ≥ 8.4); sonst 8.4 daneben
    [ -n "${PXF_PHPV:-}" ] && return 0
    local site=""; command -v php >/dev/null && site=$(php_ver 2>/dev/null || true)
    case "$site" in 8.4|8.5) PXF_PHPV=$site; return 0 ;; esac
    case "${PEL_PHPV:-}" in 8.4|8.5) PXF_PHPV=$PEL_PHPV; return 0 ;; esac
    PXF_PHPV=$PXF_PHP
}
pxf_php_origin() { if [ "${ID:-debian}" = debian ]; then echo 'origin packages.sury.org'; else echo 'release o=LP-PPA-ondrej-php'; fi; }
pxf_php_setup() {
    pxf_php_choose
    local p=php$PXF_PHPV cand
    cand=$(apt-cache policy "$p-fpm" 2>/dev/null | awk '/Candidate:/{print $2}')
    if [ -z "$cand" ] || [ "$cand" = "(none)" ]; then
        declare -F pel_php_repo >/dev/null || die "PHP $PXF_PHPV fehlt und die Paketquelle (Block gn-pelican) ist nicht geladen."
        ( PEL_PHPV=$PXF_PHPV; pel_php_repo ) || die "Paketquelle für PHP $PXF_PHPV nicht eingerichtet."
        # eigene Vorrang-Regel nur für unsere PHP-Version (die des Gameserver-Panels bleibt in /etc/apt/preferences.d/ghostnode-php)
        printf 'Package: php%s php%s-*\nPin: %s\nPin-Priority: 500\n' "$PXF_PHPV" "$PXF_PHPV" "$(pxf_php_origin)" > /etc/apt/preferences.d/ghostnode-php-pixelfed
        apt-get update -qq || true
    fi
    install_quiet "$p-fpm" "$p-cli" "$p-bcmath" "$p-curl" "$p-gd" "$p-intl" "$p-mbstring" "$p-xml" "$p-zip" "$p-mysql" "$p-redis" \
        git unzip jpegoptim optipng pngquant ffmpeg acl \
        || die "PHP $PXF_PHPV/Werkzeuge für Pixelfed ließen sich nicht installieren – nichts weiter verändert. Details: apt-get install $p-fpm $p-redis"
    local mods m; mods=$("$PXF_PHP_BIN_DIR/php$PXF_PHPV" -m 2>/dev/null || true)
    for m in bcmath ctype curl exif gd iconv intl json mbstring openssl redis tokenizer xml zip pdo_mysql; do grep -qix "$m" <<<"$mods" || die "PHP $PXF_PHPV: Erweiterung $m fehlt."; done
    local f; for f in "$PXF_PHP_ETC"/*/fpm/pool.d/"$PXF_ID".conf "$PXF_PHP_ETC"/*/fpm/pool.d/"$PXF_ID".conf.notaus; do   # Pools anderer PHP-Versionen (früherer Wechsel) entfernen
        [ -f "$f" ] || continue; case "$f" in "$PXF_PHP_ETC/$PXF_PHPV/"*) continue ;; esac
        rm -f "$f"; f=${f#"$PXF_PHP_ETC"/}; svc reload "php${f%%/*}-fpm" 2>/dev/null || true
    done
    pxf_mit_sperre pxf_pool_apply || die "Pixelfed: FPM-Pool nicht eingerichtet (Sperre $PXF_LOCK belegt?)."
    install -d -m 0755 "$PXF_BIN"; ln -sfn "$PXF_PHP_BIN_DIR/php$PXF_PHPV" "$PXF_BIN/php"
    ok "PHP $PXF_PHPV: eigener Pool „$PXF_ID“ (Benutzer $PXF_USER)"
}
pxf_php_full() {   # volle PHP-Version der Instanz (z. B. 8.5.4) auf stdout; Rückgabe 1 = nicht ermittelbar
    local b="$PXF_PHP_BIN_DIR/php${PXF_PHPV:-$PXF_PHP}" v
    [ -x "$b" ] || return 1
    v=$("$b" -r 'echo PHP_VERSION;' </dev/null 2>/dev/null | sed -n 's/^\([0-9]\{1,2\}\.[0-9]\{1,3\}\.[0-9]\{1,3\}\).*/\1/p' | head -n 1)
    [ -n "$v" ] && echo "$v"
}
pxf_ver_ge() { [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n 1)" = "$2" ]; }   # pxf_ver_ge A B → A ≥ B (Versionsvergleich)
pxf_php_distro() {   # pxf_php_distro PAKET → Paketversion auf stdout, wenn Ubuntu/Debian-Paket (…ubuntu…/…+deb…/…-N) UND installiert = Kandidat der Quelle; sonst 1
    command -v dpkg-query >/dev/null 2>&1 && command -v apt-cache >/dev/null 2>&1 || return 1
    local inst cand
    inst=$(dpkg-query -W -f='${Version}' "$1" 2>/dev/null) || return 1
    printf '%s' "$inst" | grep -E '(ubuntu|\+deb[0-9]+|\+deb|-[0-9]+$)' >/dev/null || return 1
    printf '%s' "$inst" | grep -E 'sury|~deb' >/dev/null && return 1   # fremde Quelle (z. B. Sury) → dort gibt es echte neue Versionen
    cand=$(apt-cache policy "$1" 2>/dev/null | sed -n 's/^ *Candidate: *//p' | head -n 1)
    [ -n "$cand" ] && [ "$cand" = "$inst" ] || return 1
    printf '%s\n' "$inst"
}
pxf_php_check() {   # 0 = PHP ok (oder nicht ermittelbar), 1 = älter als PXF_PHP_MIN (Warnung mit Befehl zur Behebung; Abbruch entscheidet der Aufrufer)
    local v fix pv; v=$(pxf_php_full) || return 0
    pxf_ver_ge "$v" "$PXF_PHP_MIN" && return 0
    # Distro-Paket (Ubuntu/Debian): Sicherheitskorrekturen werden zurückportiert, die Upstream-Nummer bleibt (z. B. 8.5.4-0ubuntu1.8).
    # Ist das installierte Paket der aktuelle Stand der Quelle, gilt es als gepflegt → nur Hinweis, kein Abbruch.
    pv=$(pxf_php_distro "php${PXF_PHPV:-$PXF_PHP}-fpm") && { ok "$PXF_LABEL: PHP $v aus dem Distro-Paket ($pv, Sicherheitskorrekturen von Ubuntu/Debian zurückportiert) – aktueller Stand der Paketquelle"; return 0; }
    if pxf_ver_ge "${PXF_PHPV:-$PXF_PHP}" "${PXF_PHP_MIN%.*}"; then fix="apt install --only-upgrade 'php${PXF_PHPV:-$PXF_PHP}*'  (danach: ghostnode $PXF_CMD update)"
    else fix="PHP ${PXF_PHP_MIN%.*} einrichten (apt install php${PXF_PHP_MIN%.*}-cli php${PXF_PHP_MIN%.*}-fpm …), dann PXF_PHPV='${PXF_PHP_MIN%.*}' in $PXF_CONF setzen und: ghostnode $PXF_CMD update"; fi
    warn "$PXF_LABEL: PHP $v (php${PXF_PHPV:-$PXF_PHP}) ist älter als $PXF_PHP_MIN – die Sicherheitshinweise zu Pixelfed $PXF_PHP_MIN_AB verlangen mindestens $PXF_PHP_MIN. Beheben: $fix"
    return 1
}
pxf_notaus() { if [ -n "${PXF_NOTAUS:-}" ]; then [ "$PXF_NOTAUS" = 1 ]; else [ -f "$PXF_HOME/panik-down" ]; fi; }   # Soll: Kill-Switch an?
pxf_pool_file() { echo "$PXF_PHP_ETC/${PXF_PHPV:-$PXF_PHP}/fpm/pool.d/$PXF_ID.conf"; }   # bei Not-Aus: <Datei>.notaus (lädt php-fpm nicht)
pxf_pool_others() { local f; for f in "$(dirname "$(pxf_pool_file)")"/*.conf; do [ -f "$f" ] && [ "$f" != "$(pxf_pool_file)" ] && return 0; done; return 1; }
pxf_pool_apply() {   # Pool schreiben – ohne Not-Aus aktiv (*.conf), mit Not-Aus abgeschaltet (*.conf.notaus); nur unter pxf_mit_sperre → 0 ok, 1 Fehler
    local pool off new fpm=php${PXF_PHPV:-$PXF_PHP}-fpm ch=0
    pool=$(pxf_pool_file); off=$pool.notaus; new=$(pxf_pool_text)
    install -d -m 0755 "$(dirname "$pool")"
    if ! pxf_notaus; then
        if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool" && chmod 644 "$pool" || return 1; ch=1; fi
        rm -f "$off"
        svc enable "$fpm" 9>&-
        if [ "$ch" = 1 ] && is_active "$fpm"; then { svc reload "$fpm" 2>/dev/null || svc restart "$fpm"; } 9>&-; fi
        is_active "$fpm" || svc restart "$fpm" 9>&-
        is_active "$fpm"
    else   # Not-Aus: Kill-Switch als root – Pool aus; ist er der einzige dieser PHP-Version, steht php-fpm ganz (ohne Pool startet es nicht)
        printf '%s\n' "$new" > "$off"; chmod 644 "$off"
        if [ -f "$pool" ]; then rm -f "$pool" || return 1
            if pxf_pool_others; then { svc reload "$fpm" 2>/dev/null || svc restart "$fpm"; } 9>&-; else [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl stop "$fpm" >/dev/null 2>&1 9>&- || true; }; fi
        fi
        [ ! -f "$pool" ]
    fi
}
pxf_mit_sperre() {   # pxf_mit_sperre BEFEHL … – unter der eigenen Sperre (Not-Aus-Wache ↔ install/update: nginx-Block, Pool, Marke)
    local rc=0
    { flock -w "${PXF_LOCK_WAIT:-120}" 9 || { warn "Pixelfed: Sperre $PXF_LOCK belegt – übersprungen."; return 1; }; "$@" || rc=$?; } 9>"$PXF_LOCK"
    return $rc
}
pxf_composer() {
    if [ -x "$PXF_BIN/composer" ] && echo "$PXF_COMPOSER_SHA256  $PXF_BIN/composer" | sha256sum -c --quiet - >/dev/null 2>&1; then return 0; fi
    local tmp; tmp=$(mktemp)
    curl -fsSL --proto '=https' --tlsv1.2 --retry 2 -m 300 -o "$tmp" "https://getcomposer.org/download/$PXF_COMPOSER_VERSION/composer.phar" || { rm -f "$tmp"; die "Composer nicht ladbar."; }
    echo "$PXF_COMPOSER_SHA256  $tmp" | sha256sum -c --quiet - >/dev/null 2>&1 || { rm -f "$tmp"; die "Prüfsumme von Composer stimmt nicht – abgebrochen, nichts verändert."; }
    install -d -m 0755 "$PXF_BIN"; install -m 0755 "$tmp" "$PXF_BIN/composer"; rm -f "$tmp"
    ok "Composer $PXF_COMPOSER_VERSION (Prüfsumme geprüft)"
}
pxf_kv_choose() {   # Valkey (BSD) bevorzugt; Redis nur, wenn nicht 7.4.x (RSALv2/SSPL, nicht OSI) → PXF_KV_PKG, PXF_KV_BIN
    local c v
    for c in valkey-server redis-server; do
        v=$(apt-cache policy "$c" 2>/dev/null | awk '/Candidate:/{print $2}')
        [ -n "$v" ] && [ "$v" != "(none)" ] || continue
        if [ "$c" = redis-server ] && [[ "${v#*:}" == 7.4* ]]; then warn "redis-server $v steht unter RSALv2/SSPL (nicht OSI) – nicht verwendet."; continue; fi
        PXF_KV_PKG=$c; PXF_KV_BIN=/usr/bin/$c; return 0
    done
    return 1
}
pxf_kv() {
    pxf_kv_choose || die "Weder valkey-server noch eine passende redis-server-Version in den Paketquellen – Pixelfed braucht eins davon."
    if ! dpkg -s "$PXF_KV_PKG" >/dev/null 2>&1; then
        install_quiet "$PXF_KV_PKG" || die "$PXF_KV_PKG ließ sich nicht installieren."
        PXF_KV_PKG_OURS=1
        systemctl disable --now "$PXF_KV_PKG" >/dev/null 2>&1 || true   # Standard-Instanz des Pakets (Port 6379) braucht hier niemand
    fi
    local conf=$PXF_HOME/kv.conf new; new=$(pxf_kv_conf_text)
    if [ ! -f "$conf" ] || [ "$(cat "$conf")" != "$new" ]; then printf '%s\n' "$new" > "$conf"; chown "root:$PXF_USER" "$conf" 2>/dev/null || true; chmod 640 "$conf"; PXF_KV_RESTART=1; fi
    install -d -m 0755 "$PXF_UNIT_DIR"; pxf_kv_unit_text > "$PXF_UNIT_DIR/ghostnode-$PXF_ID-kv.service"
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl daemon-reload; svc enable "ghostnode-$PXF_ID-kv"
        if [ "${PXF_KV_RESTART:-0}" = 1 ] || ! is_active "ghostnode-$PXF_ID-kv"; then systemctl restart "ghostnode-$PXF_ID-kv" || die "Cache/Warteschlange startet nicht – journalctl -u ghostnode-$PXF_ID-kv"; fi
    fi
    ok "Cache + Warteschlange: eigene ${PXF_KV_PKG%-server}-Instanz (nur Unix-Socket $PXF_KV_RUN/kv.sock)"
}
pxf_db() {   # eigene Datenbank + Benutzer (nur localhost); Passwort nur Buchstaben/Ziffern, nur in $PXF_ENV und der .env von Pixelfed
    if ! mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1; then
        install_quiet mariadb-server || die "MariaDB fehlt und ließ sich nicht installieren."
        svc enable mariadb; svc restart mariadb
        mysql --protocol=socket -uroot -N -e 'SELECT 1' >/dev/null 2>&1 || die "MariaDB als root über den Socket nicht erreichbar."
    fi
    local pw; pw=$(pxf_env_get PXF_DB_PASS)
    [[ "$pw" =~ ^[A-Za-z0-9]{32,}$ ]] || { pw=$(rand 40); pxf_env_set PXF_DB_PASS="$pw"; }
    mysql --protocol=socket -uroot <<EOF || die "Datenbank für Pixelfed ließ sich nicht einrichten."
CREATE DATABASE IF NOT EXISTS \`$PXF_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$PXF_DB_USER'@'localhost' IDENTIFIED BY '$pw';
ALTER USER '$PXF_DB_USER'@'localhost' IDENTIFIED BY '$pw';
GRANT ALL PRIVILEGES ON \`$PXF_DB_NAME\`.* TO '$PXF_DB_USER'@'localhost';
FLUSH PRIVILEGES;
EOF
    MYSQL_PWD=$pw mysql --protocol=socket -u"$PXF_DB_USER" -N -e 'SELECT 1' "$PXF_DB_NAME" >/dev/null 2>&1 || die "Anmeldung als „$PXF_DB_USER“ an „$PXF_DB_NAME“ klappt nicht."
    ok "Datenbank „$PXF_DB_NAME“, Benutzer „$PXF_DB_USER“ (nur lokal, Anmeldung geprüft)"
}
pxf_git() { setsid -w runuser -u "$PXF_USER" -- env -i PATH=/usr/bin:/bin HOME="$PXF_HOME" git -C "$PXF_DIR" -c advice.detachedHead=false "$@" </dev/null 200>&- 9>&-; }
pxf_code() {   # Code auf den festen Commit bringen (Tag muss auf genau diesen Commit zeigen) – .env, storage/ bleiben (nicht im Git) → 0 ok, 1 Fehler
    local want=$PXF_COMMIT tag=$PXF_VERSION
    install -d -m 0755 -o "$PXF_USER" -g "$PXF_USER" "$PXF_DIR"
    if [ ! -d "$PXF_DIR/.git" ]; then
        pxf_git init -q . && pxf_git remote add origin "$PXF_REPO" || return 1
    fi
    [ "$(pxf_git remote get-url origin 2>/dev/null)" = "$PXF_REPO" ] || { warn "Pixelfed: Quelle des Code-Ordners ist nicht $PXF_REPO – nichts verändert."; return 1; }
    pxf_log pxf_git fetch -q --depth 1 origin "refs/tags/$tag:refs/tags/$tag" || { warn "Pixelfed $tag nicht ladbar (GitHub erreichbar?)."; return 1; }
    [ "$(pxf_git rev-parse "refs/tags/$tag^{commit}" 2>/dev/null)" = "$want" ] || { warn "Tag $tag zeigt nicht auf den fest eingetragenen Commit $want – abgebrochen (nichts verändert)."; return 1; }
    pxf_log pxf_git checkout -q -f "$want" || return 1
    [ "$(pxf_git rev-parse HEAD)" = "$want" ] || return 1
    return 0
}
pxf_perms() {   # als pixelfed (Besitzer): Code privat; andere (auch nginx) sehen nur public/ und storage/app/public – .env, storage/ (Sitzungen) bleiben privat
    pxf_as sh -c 'cd "$1" || exit 0
        chmod -R u+rwX,g+rX,g-w,o-rwx . 2>/dev/null; chmod o+x .
        [ -d public ] && chmod -R o+rX public
        if [ -d storage/app/public ]; then chmod o+x storage storage/app; chmod -R o+rX storage/app/public; fi
        [ -f .env ] && chmod 600 .env
        exit 0' sh "$PXF_DIR" </dev/null || true
    pxf_media_acl
    declare -F gn_path_traverse >/dev/null && gn_path_traverse "$PXF_DIR"
    return 0
}
# Medien für nginx lesbar halten (echter Server 2026-12-13: neue Uploads „No Preview Available“). Grund, gelesen in v0.15.2: Medien landen über
# die Disk „local“ (config/filesystems.php, root storage/app) mit Sichtbarkeit „private“ → Flysystem setzt ausdrücklich 0640/0750 (chmod nach dem
# Schreiben – eine umask hilft dort nicht). Die Schalter PF_FILESYSTEM_LOCAL_*_PRIVATE taugen nicht: aus der .env kommen Zeichenketten, Flysystem
# verlangt Zahlen (strict_types) – das bräche jeden Upload. Darum ohne Eingriff in Pixelfed:
#   1. Standard-ACL auf storage/app/public: nginx-Benutzer (www-data) r-x, wird an neue Ordner/Dateien vererbt; 0640/0750 lassen über die
#      ACL-Maske genau Lesen/Durchgehen zu. Gesetzt als Besitzer (pixelfed), ohne Verweisen zu folgen (setfacl -P), nur, wenn das Dateisystem ACLs kann.
#   2. Horizon mit UMask=0022 (Dateien, die Bildwerkzeuge direkt schreiben). PHP-FPM kennt keine umask je Pool – dafür 1. und 3.
#   3. Selbstheilung im Abgleich (10 min): fehlendes o+r/o+x in storage/app/public nachtragen (find -xdev, keine Verweise, nie auf FUSE/Netz).
PXF_WEB_USER=${PXF_WEB_USER:-www-data}
pxf_media_fs_ok() {   # storage/app/public liegt auf einem lokalen Dateisystem (nicht FUSE/Netz – z. B. eine eingehängte Storage-Box)
    local t; t=$(pxf_as stat -f -c %T "$PXF_DIR/storage/app/public" </dev/null 2>/dev/null) || return 1
    case "$t" in fuse*|nfs*|cifs|smb*|smb2|sshfs|9p) return 1 ;; esac
    return 0
}
pxf_media_acl() {   # → 0 gesetzt/nicht nötig, 1 nicht möglich (Selbstheilung übernimmt)
    command -v setfacl >/dev/null 2>&1 || { warn "$PXF_LABEL: setfacl fehlt (Paket acl) – Medien-Rechte nur über den 10-min-Abgleich."; return 1; }
    pxf_media_fs_ok || return 1
    pxf_as setfacl -R -P -m "u:$PXF_WEB_USER:rX" -m "d:u:$PXF_WEB_USER:rX" "$PXF_DIR/storage/app/public" </dev/null >>"$PXF_LOG" 2>&1 \
        || { warn "$PXF_LABEL: ACL für $PXF_WEB_USER auf storage/app/public nicht gesetzt (Dateisystem ohne ACL?) – Medien-Rechte nur über den 10-min-Abgleich."; return 1; }
}
pxf_media_heal() {   # als pixelfed: fehlende Leserechte in storage/app/public nachtragen → Anzahl auf stdout
    [ -n "${PXF_DIR:-}" ] || return 0
    pxf_media_fs_ok || { echo 0; return 0; }
    pxf_as sh -c 'd="$1/storage/app/public"; [ -d "$d" ] && [ ! -L "$d" ] || { echo 0; exit 0; }
        find "$d" -xdev \( -type d ! -perm -o=rx -print -exec chmod o+rx {} + \) -o \( -type f ! -perm -o=r -print -exec chmod o+r {} + \) 2>/dev/null | wc -l' sh "$PXF_DIR" </dev/null 2>/dev/null || echo 0
}
pxf_build() {   # nach dem Code-Wechsel: Pakete, Schlüssel (einmal), Migrationen, Zwischenspeicher → 0 ok, 1 Fehler
    pxf_log pxf_composer_run || { warn "composer install fehlgeschlagen – Protokoll: $PXF_LOG"; return 1; }
    pxf_dotenv
    pxf_appkey_ok || { warn "Pixelfed: APP_KEY fehlt in der .env (sie lässt sich nicht schreiben?) – Protokoll: $PXF_LOG"; return 1; }
    pxf_log pxf_artisan storage:link --no-interaction || true
    PXF_MIGRATE_RAN=1   # ab hier kann die Datenbank verändert sein (auch eine halb gelaufene Migration) → Rücknahme spielt den Dump zurück
    pxf_log pxf_artisan migrate --force --no-interaction || { warn "Datenbank-Migration fehlgeschlagen – Protokoll: $PXF_LOG"; return 1; }
    [ -f "$PXF_DIR/storage/oauth-private.key" ] || { pxf_log pxf_artisan passport:keys --no-interaction || return 1; }
    pxf_log pxf_artisan instance:actor --no-interaction || true      # idempotent (legt den Instanz-Akteur für die Föderation an, falls er fehlt)
    pxf_log pxf_artisan horizon:publish --no-interaction || true
    pxf_caches || return 1
    return 0
}
pxf_caches() { pxf_log pxf_artisan optimize:clear --no-interaction || true; pxf_log pxf_artisan config:cache --no-interaction && pxf_log pxf_artisan route:cache --no-interaction && pxf_log pxf_artisan view:cache --no-interaction; }

# Jugendfrei + Registrierung (Standard aus): Werte der Admin-Oberfläche (ConfigCacheService, überschreiben die .env) bei jedem Lauf setzen.
# Schlüssel laut v0.15.2 (config/pixelfed.php, config/instance.php, ConfigCacheService::$allowed): pixelfed.open_registration,
# instance.curated_registration.enabled (Antrag → Prüfung in der Admin-Oberfläche; /register leitet bei geschlossener Registrierung dorthin um),
# pixelfed.enforce_email_verification (OIDC-Konten kommen mit email_verified_at – RemoteOidcController – und sind nicht betroffen).
PXF_RULES='["Jugendfrei: keine 18+-Inhalte (keine Nacktheit, keine sexuellen Inhalte) – auch nicht mit Inhaltswarnung. Für verifizierte Erwachsene gibt es einen eigenen, geschützten Bereich über die GhostID.","Keine Gewaltdarstellung, kein Hass, keine Hetze.","Nur eigene Bilder oder Bilder, an denen du die Rechte hast.","Keine Bilder von Personen ohne deren Zustimmung.","Konten gibt es nur über „Mit GhostID anmelden“ – es gelten die Regeln von GhostNode."]'
PXF_RULE_REG_PRUEFUNG='Konten über „Mit GhostID anmelden“ oder eigene Registrierung – die Registrierung wird von der Moderation geprüft. Es gelten die Regeln von GhostNode.'
PXF_RULE_REG_OFFEN='Konten über „Mit GhostID anmelden“ oder eigene Registrierung (mit E-Mail-Bestätigung). Es gelten die Regeln von GhostNode.'
pxf_rules_reg() {   # pxf_rules_reg JSON-LISTE → letzte Regel (Konten/Registrierung) passend zur wirksamen Registrierung ersetzt
    local r; r=$(pxf_reg)
    [ "$r" = aus ] && { printf '%s\n' "$1"; return 0; }
    python3 -I -c 'import json,sys; l=json.loads(sys.argv[1]); l[-1]=sys.argv[2]; print(json.dumps(l, ensure_ascii=False))' "$1" "$([ "$r" = offen ] && echo "$PXF_RULE_REG_OFFEN" || echo "$PXF_RULE_REG_PRUEFUNG")"
}
pxf_rz_own() {   # 📜 Regeln der Regel-Zentrale gespeichert (Block „gn-regeln“)? → leere Ausgabe + 0 (dann setzt rz_pxf_reapply sie über stdin); sonst 1
    declare -F rz_pxf_stored rz_pxf_reapply >/dev/null || return 1
    rz_pxf_stored "$(rz_pxf_ziel)" >/dev/null || return 1
    printf ''
}
pxf_settings() {
    pxf_php_boot '$s = App\Services\ConfigCacheService::class;
        $s::put("pixelfed.open_registration", getenv("GN_REG") === "offen"); $s::put("instance.curated_registration.enabled", getenv("GN_REG") === "pruefung");
        $s::put("pixelfed.enforce_email_verification", true);
        if ((string)getenv("GN_RULES") !== "") $s::put("app.rules", getenv("GN_RULES")); $c = (string)$s::get("app.short_description"); if (trim($c) === "" || in_array(trim($c), explode("\n", getenv("GN_DESC_OLD")), true)) $s::put("app.short_description", getenv("GN_DESC"));   // Texte der Besitzerin (Admin-Oberfläche) bleiben
        $s::put("pixelfed.media_types", getenv("GN_TYPES")); $s::put("pixelfed.max_photo_size", (int)getenv("GN_MAX"));
        foreach (["max_album_length" => "GN_ALBUM", "max_bio_length" => "GN_BIO", "max_name_length" => "GN_NAME", "max_caption_length" => "GN_CAPTION"] as $k => $e) $s::put("pixelfed." . $k, (int)getenv($e));
        $s::put("pixelfed.import.instagram.enabled", getenv("GN_IMPORT") === "1");
        $s::put("federation.activitypub.enabled", getenv("GN_FED") === "1"); echo "GNSET=ok";' \
        GN_REG="$(pxf_reg)" GN_RULES="$(pxf_rz_own || pxf_rules_reg "$PXF_RULES")" GN_DESC="GhostNode Bilder – jugendfrei, nur mit GhostID." GN_DESC_OLD="$(printf "%s\n" "GhostNode Bilder – jugendfrei, nur mit GhostID." "GhostNode Bilder – jugendfrei: keine 18+-Inhalte. Anmeldung nur mit der GhostID." "Pixelfed - Photo sharing for everyone")" GN_TYPES="$(pxf_media_types)" GN_MAX=$(( $(pxf_upload_mb) * 1024 )) GN_FED="${PXF_FED:-0}" \
        GN_ALBUM="${PXF_ALBUM_LEN:-10}" GN_BIO="${PXF_BIO_LEN:-125}" GN_NAME="${PXF_NAME_LEN:-30}" GN_CAPTION="${PXF_CAPTION_LEN:-500}" GN_IMPORT="${PXF_IMPORT:-0}" \
        2>>"$PXF_LOG" > "$PXF_HOME/.set.out" || true
    grep -q '^GNSET=ok' "$PXF_HOME/.set.out" 2>/dev/null || { rm -f "$PXF_HOME/.set.out"; warn "Pixelfed: Regeln/Registrierung nicht gesetzt (Protokoll: $PXF_LOG)."; return 1; }
    rm -f "$PXF_HOME/.set.out"
    if pxf_rz_own >/dev/null; then rz_pxf_reapply || true; fi   # 📜 Regeln aus der Regel-Zentrale (über stdin, nie argv)
    ok "Pixelfed: jugendfreie Regeln, eigene Registrierung $(pxf_reg_text), Upload bis $(pxf_upload_mb) MB"
}
# ---- eigene CSS: Pixelfeds Admin-CSS (ConfigCache uikit.custom.css + uikit.show_custom.css, höchstens 5000 Zeichen) verschwindet, wenn Admins die
# allgemeinen Einstellungen speichern. Darum optional $PXF_CSS_FILE (root, ≤ 5000 Bytes): bei update/einstellen und „css datei“ erneut gesetzt.
# Prüfung (python, eine Stelle): normale Datei (kein Verweis), root-eigen und für andere nicht schreibbar, UTF-8, keine Steuerzeichen, kein „<“
# (→ kein </style), kein Backslash (CSS-Escapes könnten Verbotenes verschleiern), kein @import/expression/javascript:/image-set/src(),
# url( nur auf die eigene Adresse (/pfad, #anker) oder data:image/(png|jpeg|gif|webp) – nie auf fremde Hosts.
PXF_CSS_MAX=5000
PXF_CSS_PY='import os, re, stat, sys
f, root = sys.argv[1], sys.argv[2] == "1"
def bad(m): print("ERR: " + m); sys.exit(1)
try: st = os.lstat(f)
except OSError: bad("Datei nicht lesbar")
if not stat.S_ISREG(st.st_mode): bad("keine normale Datei (Verweise sind nicht erlaubt)")
if root:
    for x in (st, os.stat(os.path.dirname(os.path.abspath(f)))):
        if x.st_uid not in (0, os.getuid()) or x.st_mode & 0o022: bad("Datei oder Ordner gehört nicht root bzw. ist für andere schreibbar")
if st.st_size > int(sys.argv[3]): bad("größer als " + sys.argv[3] + " Bytes")
try: t = open(f, "rb").read().decode("utf-8")
except Exception: bad("kein gültiges UTF-8")
if not t.strip(): bad("leer")
if re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", t): bad("enthält Steuerzeichen")
if "<" in t: bad("enthält „<“ (z. B. </style) – nicht erlaubt")
if "\\" in t: bad("enthält einen Backslash – nicht erlaubt (CSS-Escapes)")
l = t.lower()
if re.search(r"@import|expression\s*\(|javascript:|behavior\s*:|-moz-binding|image-set\s*\(|\bsrc\s*\(|cross-fade\s*\(|\belement\s*\(|\bpaint\s*\(", l): bad("enthält @import/expression/javascript:/image-set/src( – nicht erlaubt")
for m in re.finditer(r"url\s*\(([^)]*)(\)|$)", l):
    a = m.group(1).strip().strip("\"\x27").strip()
    if not (a.startswith("#") or (a.startswith("/") and not a.startswith("//")) or re.match(r"data:image/(png|jpeg|gif|webp);", a)): bad("url( nur auf die eigene Adresse (/pfad) oder data:image erlaubt – kein fremder Host")
sys.stdout.write(t)'
pxf_css_read() {   # pxf_css_read DATEI [1 = root-eigen verlangen (Standard 1)] → geprüfter Inhalt auf stdout; Rückgabe 1 + „ERR: Grund“ auf stdout
    python3 -I -c "$PXF_CSS_PY" "$1" "${2:-1}" "$PXF_CSS_MAX"
}
pxf_css_apply() {   # Datei da → in Pixelfed setzen (bleibt nach Speichern der allgemeinen Einstellungen erhalten, sobald update/einstellen läuft); keine Datei → nichts anfassen
    [ -e "$PXF_CSS_FILE" ] || [ -L "$PXF_CSS_FILE" ] || return 0
    local css out
    css=$(pxf_css_read "$PXF_CSS_FILE" 1) || { warn "$PXF_LABEL: eigene CSS ($PXF_CSS_FILE) nicht gesetzt – ${css#ERR: }"; return 1; }
    out=$(printf '%s' "$css" | pxf_php_boot_in '$cs = App\Services\ConfigCacheService::class; $c = (string)stream_get_contents(STDIN);
        if ($c === "" || strlen($c) > 5000) { echo "GNCSS=fehler"; exit(2); }
        $cs::put("uikit.custom.css", $c); $cs::put("uikit.show_custom.css", true); echo "GNCSS=ok";' 2>>"$PXF_LOG") || out=""
    grep -q '^GNCSS=ok' <<<"$out" || { warn "$PXF_LABEL: eigene CSS nicht gesetzt (Protokoll: $PXF_LOG)."; return 1; }
    ok "$PXF_LABEL: eigene CSS gesetzt ($(printf '%s' "$css" | wc -c) Bytes aus $PXF_CSS_FILE)"
}
pxf_css_clear() {   # eigene CSS in Pixelfed ausschalten + leeren
    local out
    out=$(pxf_php_boot '$cs = App\Services\ConfigCacheService::class; $cs::put("uikit.show_custom.css", false); $cs::put("uikit.custom.css", ""); echo "GNCSS=ok";' 2>>"$PXF_LOG") || out=""
    grep -q '^GNCSS=ok' <<<"$out" || { warn "$PXF_LABEL: CSS in Pixelfed nicht zurückgesetzt (Protokoll: $PXF_LOG)."; return 1; }
    ok "$PXF_LABEL: eigene CSS aus"
}
pxf_css_cmd() {   # ghostnode pixelfed|darkroom css [zeigen | datei PFAD | entfernen]
    pxf_installed || die "$PXF_LABEL ist hier nicht eingerichtet."
    pxf_load
    local a=${ARGS[1]:-zeigen} f=${ARGS[2]:-} out
    case "$a" in
        zeigen|show)
            if [ -e "$PXF_CSS_FILE" ] || [ -L "$PXF_CSS_FILE" ]; then
                if out=$(pxf_css_read "$PXF_CSS_FILE" 1); then echo "  Eigene CSS ($PXF_CSS_FILE, $(printf '%s' "$out" | wc -c) Bytes) – wird bei update/einstellen gesetzt:"; printf '%s\n' "$out" | sed 's/^/    /'
                else warn "$PXF_LABEL: $PXF_CSS_FILE ist ungültig – ${out#ERR: }"; fi
            else echo "  Keine eigene CSS ($PXF_CSS_FILE fehlt) – setzen: ghostnode $PXF_CMD css datei PFAD"; fi ;;
        datei|file)
            [ -n "$f" ] || die "Aufruf: ghostnode $PXF_CMD css datei PFAD (höchstens $PXF_CSS_MAX Bytes)"
            out=$(pxf_css_read "$f" 0) || die "$PXF_LABEL: CSS-Datei abgelehnt – ${out#ERR: }"
            ( umask 022; printf '%s' "$out" > "$PXF_CSS_FILE.neu" ) && chown root:root "$PXF_CSS_FILE.neu" 2>/dev/null; chmod 644 "$PXF_CSS_FILE.neu" && mv -f "$PXF_CSS_FILE.neu" "$PXF_CSS_FILE" || die "$PXF_LABEL: $PXF_CSS_FILE nicht geschrieben."
            [ -f "$PXF_DIR/artisan" ] && pxf_css_apply || true ;;
        entfernen|remove) rm -f "$PXF_CSS_FILE"; [ -f "$PXF_DIR/artisan" ] && pxf_css_clear || true; ok "$PXF_LABEL: Datei $PXF_CSS_FILE entfernt" ;;
        *) die "Aufruf: ghostnode $PXF_CMD css [zeigen|datei PFAD|entfernen]" ;;
    esac
}
pxf_admin() {   # lokales Notfall-Konto (Admin) – Passwort nur in $PXF_ADMIN_FILE (0600), nie auf dem Bildschirm
    local out pw
    out=$(pxf_php_boot 'echo PHP_EOL, "GNADMIN=", (int)App\Models\User::where("is_admin", true)->count(), PHP_EOL;' 2>>"$PXF_LOG") || true
    out=$(sed -n 's/^GNADMIN=//p' <<<"$out" | tail -1)
    [[ "$out" =~ ^[0-9]+$ ]] || { warn "Pixelfed: Konten nicht lesbar – kein Notfall-Konto angelegt (Protokoll: $PXF_LOG)."; return 1; }
    [ "$out" = 0 ] || return 0
    pw="$(rand 24)-$(rand 8)"
    out=$(pxf_php_boot_in '$u = App\Models\User::create(["name" => "GhostNode Notfall", "username" => getenv("GN_NAME"), "email" => getenv("GN_MAIL"), "password" => Illuminate\Support\Facades\Hash::make(rtrim((string)fgets(STDIN), "\n")),
        "email_verified_at" => now(), "is_admin" => true]); echo PHP_EOL, "GNOK=", $u->id, PHP_EOL;' GN_NAME="$PXF_ADMIN_NAME" GN_MAIL="notfall@$PXF_HOST" 2>>"$PXF_LOG" <<<"$pw") || out=""
    grep -q '^GNOK=' <<<"$out" || { warn "Pixelfed: Notfall-Konto nicht angelegt (Protokoll: $PXF_LOG)."; return 1; }
    ( umask 077; printf '%s\n' "# Pixelfed – lokales Notfall-Konto (Admin, $(date '+%d.%m.%Y %H:%M')). Nur für root. Normale Anmeldung: „Mit GhostID anmelden“." \
        "Adresse:  https://$PXF_HOST/login" "Benutzer: notfall@$PXF_HOST" "Passwort: $pw" > "$PXF_ADMIN_FILE" )
    chmod 600 "$PXF_ADMIN_FILE"
    ok "Notfall-Konto „$PXF_ADMIN_NAME“ angelegt – Zugang steht in $PXF_ADMIN_FILE"
}
pxf_units() {
    install -d -m 0755 "$PXF_UNIT_DIR"
    pxf_horizon_unit_text > "$PXF_UNIT_DIR/ghostnode-$PXF_ID-horizon.service"
    pxf_timer_texts wache 1min wache
    pxf_timer_texts sync 10min sync
    pxf_cron_text > "$PXF_CRON"; chmod 644 "$PXF_CRON"
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl daemon-reload
        svc enable "ghostnode-$PXF_ID-horizon"
        systemctl enable --now "ghostnode-$PXF_ID-wache.timer" "ghostnode-$PXF_ID-sync.timer" >/dev/null 2>&1 || warn "Timer für Not-Aus/Abgleich nicht aktiv – systemctl status ghostnode-$PXF_ID-wache.timer"
    fi
    ok "Dienste: Horizon (Warteschlange), Aufgabenplaner (Cron jede Minute), Not-Aus-Wache (1 min), Zugangs-Abgleich (10 min)"
}
pxf_horizon_start() {   # nur ohne Not-Aus / gescheiterte Rücknahme
    [ "${HAS_SYSTEMD:-1}" = 1 ] || return 0
    pxf_held && return 0
    systemctl restart "ghostnode-$PXF_ID-horizon" >/dev/null 2>&1 9>&- || warn "Horizon startet nicht – journalctl -u ghostnode-$PXF_ID-horizon"
}
pxf_nginx_write() {   # schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter) → 0 ok, 1 Fehler (Grund in PXF_NGINX_WHY)
    local f=$PXF_NGINX_DIR/sites-available/$PXF_SITE l=$PXF_NGINX_DIR/sites-enabled/$PXF_SITE bak='' tls=0
    PXF_NGINX_WHY=""
    [ -s "$PXF_LE_LIVE/$PXF_HOST/fullchain.pem" ] && [ -s "$PXF_LE_LIVE/$PXF_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 "$PXF_NGINX_DIR/sites-available" "$PXF_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    pxf_nginx_text "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        PXF_NGINX_WHY=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        return 1
    fi
    rm -f "$bak"
    { svc reload nginx 2>/dev/null || svc restart nginx; } 9>&-
    [ "${1:-}" = leise ] || ok "nginx: $PXF_HOST$([ "$tls" = 1 ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')"
    return 0
}
pxf_nginx() { pxf_nginx_write "$@" || die "nginx-Konfiguration für $PXF_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $PXF_NGINX_WHY"; }
pxf_cert() {   # eigenes Zertifikat für pixel.<domain> (Webroot wie „certs“)
    [ -s "$PXF_LE_LIVE/$PXF_HOST/fullchain.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $PXF_HOST"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat. Erst: ghostnode certs, dann: ghostnode $PXF_CMD install"; return 0; }
    if ! dns_ok "$PXF_HOST"; then warn "$PXF_HOST zeigt (noch) nicht auf diesen Server ($(public_ip)) – DNS-Eintrag „${PXF_HOST%%.*}“ (A/AAAA) setzen, dann: ghostnode $PXF_CMD install"; return 0; fi
    command -v certbot >/dev/null || install_quiet certbot || { warn "certbot fehlt."; return 0; }
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$PXF_HOST" -d "$PXF_HOST" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $PXF_HOST nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode $PXF_CMD install"; return 0; }
    ok "Zertifikat für $PXF_HOST (Verlängerung automatisch)"
}
pxf_sso() {   # OIDC-App „pixelfed“ auf der Webseite (Recht pixelfed.access) → PF_OIDC_* in der .env; ohne Webseite/HTTPS bleibt es aus
    PXF_SSO=0
    if ! want web; then warn "Webseite läuft nicht auf diesem Server – „Mit GhostID anmelden“ bleibt aus (nur das Notfall-Konto)."; return 0; fi
    [ -f "$WEB_DIR/$PXF_TOOL" ] || { warn "Webseite zu alt für die Pixelfed-Anmeldung – zuerst: ghostnode update"; return 0; }
    [ -s "$PXF_LE_LIVE/$PXF_HOST/fullchain.pem" ] || { warn "„Mit GhostID anmelden“ erst mit HTTPS für $PXF_HOST."; return 0; }
    local rot=() out cid sec
    [ -n "$(pxf_env_get PXF_OIDC_SECRET)" ] || rot=(--rotate)
    out=$(pxf_web php "$WEB_DIR/$PXF_TOOL" ensure "--url=https://$PXF_HOST" "${rot[@]}" 2>>"$PXF_LOG") || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung bleibt aus."; return 0; }
    cid=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
    sec=$(printf '%s' "$out" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
    [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] || { warn "OIDC-App: unerwartete Antwort der Webseite – Anmeldung bleibt aus."; return 0; }
    [ -z "$sec" ] || [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "OIDC-App: Geheimnis hat ein unerwartetes Format – Anmeldung bleibt aus."; return 0; }
    if [ -n "$sec" ]; then pxf_env_set PXF_OIDC_CLIENT_ID="$cid" PXF_OIDC_SECRET="$sec"; else pxf_env_set PXF_OIDC_CLIENT_ID="$cid"; fi
    [[ "$(pxf_env_get PXF_OIDC_SECRET)" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "OIDC-Geheimnis fehlt oder ist ungültig – Anmeldung bleibt aus (neu: Datei $PXF_ENV prüfen, dann ghostnode $PXF_CMD install)."; return 0; }
    PXF_SSO=1
    ok "„Mit GhostID anmelden“ (nur Konten mit Recht $PXF_PERM; gesperrte/gebannte nie)"
}
pxf_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    pxf_backup_hook_text > "$CONF_DIR/backup.d/$PXF_ID.sh"; chmod 640 "$CONF_DIR/backup.d/$PXF_ID.sh"
    if [ -f "$PXF_BACKUP_BIN" ] && ! grep -q 'backup.d' "$PXF_BACKUP_BIN"; then want cron && setup_cron; fi
    ok "tägliches Backup enthält Pixelfed (Datenbank, Medien, .env)"
}

# ---- Sicherungspunkt + Rücknahme (Update)
pxf_snapshot() {   # Code-Stand (Commit) + Datenbank-Dump vor dem Update → 0 ok
    local rb=$PXF_HOME/rollback
    install -d -m 0700 "$rb"
    ( umask 077; mysqldump --single-transaction --routines --default-character-set=utf8mb4 "$PXF_DB_NAME" | gzip > "$rb/db.sql.gz" ) || { rm -f "$rb/db.sql.gz"; return 1; }
    gzip -t "$rb/db.sql.gz" 2>/dev/null || return 1
    pxf_git rev-parse HEAD > "$rb/commit" 2>/dev/null || return 1
    [[ "$(cat "$rb/commit")" =~ ^[0-9a-f]{40}$ ]] || return 1
    ( umask 077; pxf_dotenv_read > "$rb/env" ); [ -s "$rb/env" ] || return 1
    return 0
}
pxf_rollback() {   # zurück auf den Stand vor dem Update: Code (Commit) + .env, Datenbank nur, wenn die Migration gelaufen ist → 0 ok, 1 gescheitert
    local rb=$PXF_HOME/rollback old
    old=$(cat "$rb/commit" 2>/dev/null || true)
    [[ "$old" =~ ^[0-9a-f]{40}$ ]] && [ -s "$rb/db.sql.gz" ] && [ -s "$rb/env" ] || { warn "Kein vollständiger Sicherungspunkt – Rücknahme nicht möglich."; return 1; }
    warn "Pixelfed-Update fehlgeschlagen – Rücknahme auf ${old:0:12} …"
    pxf_log pxf_git checkout -q -f "$old" || { warn "Rücknahme: Code nicht zurückgesetzt."; return 1; }
    pxf_dotenv_write < "$rb/env" || { warn "Rücknahme: .env nicht zurückgesetzt."; return 1; }
    if [ "${PXF_MIGRATE_RAN:-0}" = 1 ]; then
        printf 'DROP DATABASE IF EXISTS `%s`;\nCREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n' "$PXF_DB_NAME" "$PXF_DB_NAME" | mysql --protocol=socket -uroot \
            && gzip -dc "$rb/db.sql.gz" | mysql --protocol=socket -uroot --default-character-set=utf8mb4 "$PXF_DB_NAME" || { warn "Rücknahme: Datenbank nicht zurückgespielt."; return 1; }
    else ok "Rücknahme: Migration lief nicht – Datenbank unverändert gelassen"; fi
    pxf_log pxf_composer_run || { warn "Rücknahme: composer install des alten Stands fehlgeschlagen."; return 1; }
    pxf_caches || { warn "Rücknahme: Zwischenspeicher nicht erzeugt."; return 1; }
    ok "Rücknahme fertig: Pixelfed läuft wieder auf ${old:0:12}$([ "${PXF_MIGRATE_RAN:-0}" = 1 ] && echo ' (Datenbank vom Sicherungspunkt)')"
    return 0
}
pxf_rollback_clear() { rm -rf "${PXF_HOME:?}/rollback"; install -d -m 0700 "$PXF_HOME/rollback"; }   # Sicherungspunkt (Klartext) nur während des Updates
pxf_held() { [ -f "$PXF_HOME/panik-down" ] || [ -f "$PXF_HOME/rollback-fehlgeschlagen" ]; }   # Wartung bleibt: Not-Aus oder gescheiterte Rücknahme

# ---- Not-Aus der Webseite → Wartung (jede Minute, Timer „wache“)
pxf_panik_lesen() {   # → „1“/„0“ auf stdout, Rückgabe 1 = unbekannt (dann ändert die Wache nichts)
    local out
    if want web && [ -f "$WEB_DIR/$PXF_TOOL" ]; then
        out=$(pxf_web timeout 20 php "$WEB_DIR/$PXF_TOOL" zustand 2>/dev/null) || out=""
        case "$out" in *'"panik":true'*) echo 1; return 0 ;; *'"panik":false'*) echo 0; return 0 ;; esac
    fi
    [ -f "$PXF_SAFETY" ] || return 1   # Rückfall: Stand des Agents (höchstens 30 min alt)
    [ $(( $(date +%s) - $(stat -c %Y "$PXF_SAFETY" 2>/dev/null || echo 0) )) -le 1800 ] || return 1
    out=$(python3 -I -c 'import json,sys; j=json.load(open(sys.argv[1])); p=j.get("panik"); print(1 if p is True else 0 if p is False else "")' "$PXF_SAFETY" 2>/dev/null) || return 1
    [ -n "$out" ] || return 1
    echo "$out"
}
pxf_wache() {   # jede Minute (Timer, ohne globale Sperre – eigene Sperre $PXF_LOCK): Not-Aus der Webseite → Kill-Switch an/aus
    pxf_installed || return 0
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || return 0
    local p
    p=$(pxf_panik_lesen) || { [ "${1:-}" = auto ] || warn "Not-Aus-Stand der Webseite nicht lesbar – Pixelfed bleibt, wie es ist."; return 0; }
    PXF_LOCK_WAIT=${PXF_WACHE_WAIT:-50} pxf_mit_sperre pxf_wache_apply "$p" || return 0   # Fehler sind gemeldet; der Timer läuft in 1 min wieder
    return 0
}
pxf_wache_apply() {   # pxf_wache_apply 1|0 – idempotent; nie „die“: was scheitert, versucht der nächste Lauf (1 min) erneut
    local mark=$PXF_HOME/panik-down nf=$PXF_NGINX_DIR/sites-available/$PXF_SITE neu=0 rc=0
    if [ "$1" = 1 ]; then
        if [ ! -f "$mark" ]; then
            neu=1
            if pxf_is_down; then echo 0 > "$mark"; else echo 1 > "$mark"; fi   # 1 = die Wache setzt Wartung und hebt sie später auf
            chmod 644 "$mark"
        fi
        PXF_NOTAUS=1 pxf_pool_apply || { warn "Not-Aus: PHP-Pool ließ sich nicht abschalten!"; rc=1; }                     # 1. kein PHP mehr
        [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl stop "ghostnode-$PXF_ID-horizon" >/dev/null 2>&1 9>&- || true; }       # 2. nichts geht hinaus
        if [ "$(cat "$mark")" = 1 ] && ! pxf_is_down; then pxf_log pxf_artisan down --no-interaction || true; fi       # 3. Laravel-Wartung
        if ! grep -q 'GN-PIXELFED-NOTAUS' "$nf" 2>/dev/null; then                                                      # 4. nginx 503 zuletzt
            PXF_NOTAUS=1 pxf_nginx_write leise || { warn "Not-Aus: nginx-503-Block nicht übernommen (nginx -t: $PXF_NGINX_WHY) – PHP-Pool und Horizon sind aus, nächster Versuch in 1 min."; rc=1; }
        fi
        if [ "$neu" = 1 ]; then ok "Not-Aus der Webseite: Pixelfed gesperrt (PHP-Pool aus, Horizon aus, Wartung, nginx 503) – Föderation pausiert"; pxf_state || true; fi
        return $rc
    elif [ -f "$mark" ]; then
        local war; war=$(cat "$mark")
        # Marke erst weg, wenn Pool UND nginx zurück sind – sonst bleibt alles gesperrt und der nächste Lauf versucht es erneut
        PXF_NOTAUS=0 pxf_pool_apply || { warn "Not-Aus vorbei, aber PHP-Pool nicht zurück – nächster Versuch in 1 min."; return 1; }
        PXF_NOTAUS=0 pxf_nginx_write leise || { warn "Not-Aus vorbei, aber nginx-Block nicht zurück (nginx -t: $PXF_NGINX_WHY) – bleibt gesperrt, nächster Versuch in 1 min."; return 1; }
        rm -f "$mark"
        if [ "$war" = 1 ] && [ ! -f "$PXF_HOME/rollback-fehlgeschlagen" ]; then pxf_log pxf_artisan up --no-interaction || true; fi
        pxf_horizon_start
        ok "Not-Aus vorbei: Pixelfed wieder erreichbar$([ -f "$PXF_HOME/rollback-fehlgeschlagen" ] && echo ' – bleibt aber in Wartung (Rücknahme eines Updates gescheitert)')"
        pxf_state || true
    fi
    return 0
}
pxf_bringup() { pxf_held && return 0; if pxf_is_down; then pxf_log pxf_artisan up --no-interaction || true; fi; pxf_horizon_start; return 0; }   # nur unter pxf_mit_sperre

# ---- Zugang abgleichen (alle 10 min): ohne Recht pixelfed.access → Konto deaktiviert (Sitzungen + Tokens weg)
# Konto-Abgleich in Pixelfed. Gelesen im festen Stand v0.15.2: Pixelfed prüft users.status NICHT je Anfrage (keine Middleware) – darum Sitzungen,
# OAuth-Tokens und remember_token neu; LoginController::loginBlocked sperrt „suspended“ bei der Passwort-Anmeldung, der Listener AuthLogin
# setzt „disabled“ bei jeder Anmeldung zurück auf aktiv → wir nutzen „suspended“ (Profil ebenso). Gesperrte/gebannte/abgelaufene GhostNode-Konten
# (GN_BLOCK) immer sofort, Konten ohne Recht (Zugang entzogen) höchstens GN_MAX je Lauf (Schutz vor einer falschen Antwort der Webseite).
PXF_SYNC_PHP='$allowed = array_flip(array_filter(explode(",", (string)getenv("GN_SUBS")), "strlen"));
$blocked = array_flip(array_filter(explode(",", (string)getenv("GN_BLOCK")), "strlen"));
$mine = array_map("intval", (array)(json_decode((string)getenv("GN_MINE"), true) ?: []));
$hard = []; $soft = []; $on = [];
foreach (App\Models\UserOidcMapping::all() as $m) {
    $u = App\Models\User::find($m->user_id); if (!$u) continue;
    $sub = (string)$m->oidc_id; $ok = isset($allowed[$sub]) && !isset($blocked[$sub]);
    if (!$ok && $u->status === null) { if (isset($blocked[$sub])) $hard[] = $u; else $soft[] = $u; }
    elseif ($ok && $u->status === "suspended" && in_array((int)$u->id, $mine, true)) $on[] = $u;
}
$over = count($soft) > (int)getenv("GN_MAX") ? count($soft) : 0;
$off = $over ? $hard : array_merge($hard, $soft);
foreach ($off as $u) {
    $u->status = "suspended"; $u->remember_token = Illuminate\Support\Str::random(60); $u->save();
    if ($u->profile) { $u->profile->status = "suspended"; $u->profile->save(); }
    Illuminate\Support\Facades\DB::table("sessions")->where("user_id", $u->id)->delete();
    $t = Illuminate\Support\Facades\DB::table("oauth_access_tokens")->where("user_id", $u->id)->pluck("id")->all();
    Illuminate\Support\Facades\DB::table("oauth_refresh_tokens")->whereIn("access_token_id", $t)->delete(); Illuminate\Support\Facades\DB::table("oauth_access_tokens")->where("user_id", $u->id)->delete();
    $mine[] = (int)$u->id;
}
foreach ($on as $u) { $u->status = null; $u->save(); if ($u->profile) { $u->profile->status = null; $u->profile->save(); } $mine = array_values(array_diff($mine, [(int)$u->id])); }
echo PHP_EOL, "GNSYNC=", json_encode(["off" => count($off), "hard" => count($hard), "on" => count($on), "ueber" => $over, "mine" => array_values(array_unique($mine))]), PHP_EOL;'
pxf_sync() {   # alle 10 min (Timer): immer, sobald es Pixelfed gibt (auch ohne eingeschaltete Anmeldung – vorhandene Zuordnungen zählen)
    pxf_installed || return 0
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || return 0
    pxf_iftas || true   # Föderation an: Domain-Sperrliste (höchstens einmal am Tag)
    local healed; healed=$(pxf_media_heal); [[ "$healed" =~ ^[0-9]+$ ]] || healed=0   # Medien für nginx lesbar (auch ohne Webseite)
    [ "$healed" = 0 ] || ok "$PXF_LABEL: Leserechte für $healed neue Medien-Dateien/-Ordner nachgetragen (nginx)"
    if ! { want web && [ -f "$WEB_DIR/$PXF_TOOL" ]; }; then [ "${1:-}" = auto ] || warn "Abgleich: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    local st=$PXF_HOME/sync.json lists subs block mine res
    lists=$(pxf_liste) || return 0
    subs=$(sed -n 1p <<<"$lists"); block=$(sed -n 2p <<<"$lists")
    mine=$(cat "$st" 2>/dev/null || echo '[]'); [[ "$mine" =~ ^\[[0-9,]*\]$ ]] || mine='[]'
    res=$(pxf_php_boot "$PXF_SYNC_PHP" GN_SUBS="$subs" GN_BLOCK="$block" GN_MINE="$mine" GN_MAX="$PXF_SYNC_MAX" 2>>"$PXF_LOG") || true
    res=$(sed -n 's/^GNSYNC=//p' <<<"$res" | tail -1)
    [ -n "$res" ] || { warn "Abgleich in Pixelfed fehlgeschlagen (Protokoll: $PXF_LOG)."; return 0; }
    printf '%s' "$res" | python3 -I -c 'import json,sys; print(json.dumps([int(x) for x in json.load(sys.stdin)["mine"]], separators=(",", ":")))' > "$st.tmp" 2>/dev/null && { chmod 600 "$st.tmp"; mv -f "$st.tmp" "$st"; }
    printf '%s' "$res" | python3 -I -c 'import json,sys,time; d=json.load(sys.stdin); print(json.dumps({"time": int(time.time()), "off": int(d["off"]), "hard": int(d["hard"]), "on": int(d["on"]), "ueber": int(d["ueber"])}))' > "$PXF_HOME/sync-stand.json.tmp" 2>/dev/null \
        && { chmod 644 "$PXF_HOME/sync-stand.json.tmp"; mv -f "$PXF_HOME/sync-stand.json.tmp" "$PXF_HOME/sync-stand.json"; }
    case "$res" in *'"ueber":0,'*) ;; *) warn "Abgleich: $(sed -E 's/.*"ueber":([0-9]+).*/\1/' <<<"$res") Konten ohne Recht auf einmal (mehr als $PXF_SYNC_MAX) – NICHT gesperrt (gesperrte/gebannte schon). Webseite/Rollen prüfen." ;; esac
    case "$res" in *'"off":0,'*'"on":0,'*) ;; *) ok "Abgleich: $res" ;; esac
    pxf_admin_sync "$subs" "$block" "$(sed -n 3p <<<"$lists")" || true   # RootAdmin → Admin (gleiche Liste, gleicher Lauf)
    pxf_state || true
    return 0
}
pxf_liste() {   # Liste der Webseite → Zeile 1: erlaubte „sub“, Zeile 2: sofort gesperrte „sub“, Zeile 3: Besitzerin (nur Darkroom; Komma-Listen); Rückgabe 1 = nicht lesbar/ungültig
    local out
    out=$(pxf_web timeout 60 php "$WEB_DIR/$PXF_TOOL" liste 2>/dev/null) || { warn "Abgleich: Liste der Webseite nicht lesbar – nichts geändert."; return 1; }
    printf '%s' "$out" | python3 -I -c 'import json,re,sys
j=json.load(sys.stdin)
assert j.get("v")==1 and j.get("ok") is True and isinstance(j.get("subs"),list) and isinstance(j.get("gesperrt"),list)
j.setdefault("besitzerin", [])
assert isinstance(j["besitzerin"],list)
for k in ("subs","gesperrt","besitzerin"):
    assert all(isinstance(x,str) and re.fullmatch(r"[0-9]{1,12}",x) for x in j[k])
print(",".join(j["subs"])); print(",".join(j["gesperrt"])); print(",".join(j["besitzerin"]))' 2>/dev/null || { warn "Abgleich: Antwort der Webseite ungültig – nichts geändert."; return 1; }
}

# ---- RootAdmin → Admin (#62, Block gn-sso wie Panel/Mastodon): RootAdmin der Webseite (/etc/ghostnode/superusers, sso_subs mit dem Recht der
# Instanz) werden in Pixelfed/Darkroom is_admin=1 – NUR über die OIDC-Zuordnung (user_oidc_mappings.oidc_id = sub), nie über Benutzernamen.
# Zusätzlich muss das Konto gerade Zugang haben (Liste des Abgleichs: erlaubt und nicht gesperrt) – im Darkroom heißt das darkroom.access +
# Verified 18+ (oidc_darkroom_allowed_subs); in Pixelfed gesperrte Konten (users.status) werden nie Admin. Entzogen wird nur, was dieser Abgleich
# vergeben hat (Liste /etc/ghostnode/sso-admin-<ID>.json, 0600 root) – in Pixelfed bleiben Admins von Hand. Das Notfall-Konto gnnotfall bleibt
# immer Admin. 🔞 Darkroom: Admin sind NUR Besitzerin, RootAdmin und das Notfall-Konto – jedes andere Admin-Recht (auch von Hand bzw. in der
# Oberfläche vergeben) wird beim Abgleich entzogen; Zahl und Namen stehen nur im Terminal und in $PXF_HOME/admin-entzogen (0600).
PXF_ADMIN_SYNC_PHP='$want = array_values(array_filter(explode(",", (string)getenv("GN_SUBS")), fn($s) => (bool)preg_match("/^[0-9]{1,12}$/", $s)));
$prev = array_values(array_map("intval", (array)(json_decode((string)getenv("GN_PREV"), true) ?: [])));
$keep = (string)getenv("GN_KEEP");
$managed = []; $granted = []; $revoked = []; $admins = [];
foreach ($want as $sub) {
    $m = App\Models\UserOidcMapping::where("oidc_id", $sub)->first(); if (!$m) continue;
    $u = App\Models\User::find($m->user_id); if (!$u || $u->status !== null) continue;
    if ($u->is_admin) { if (in_array((int)$u->id, $prev, true)) $managed[] = (int)$u->id; $admins[] = $sub; continue; }
    $u->is_admin = true; $u->save(); $managed[] = (int)$u->id; $granted[] = $sub; $admins[] = $sub;
}
foreach ($prev as $id) {
    if (in_array($id, $managed, true)) continue;
    $u = App\Models\User::find($id);
    if (!$u || !$u->is_admin || ($keep !== "" && $u->username === $keep)) continue;
    // 🔞 Darkroom: Besitzerin/RootAdmin verlieren das Recht nie nur, weil sie gerade in der Zugangs-Liste fehlen (leer/unvollständig)
    $m = getenv("GN_STRIKT") === "1" ? App\Models\UserOidcMapping::where("user_id", $u->id)->first() : null;
    if ($m && in_array((string)$m->oidc_id, explode(",", (string)getenv("GN_ROOTS")), true)) { $managed[] = (int)$u->id; continue; }
    $u->is_admin = false; $u->save();
    $m = App\Models\UserOidcMapping::where("user_id", $u->id)->first(); $revoked[] = $m ? (string)$m->oidc_id : "";
}
if (getenv("GN_STRIKT") === "1" && $keep !== "") {
    $roots = array_values(array_filter(explode(",", (string)getenv("GN_ROOTS")))); $hand = [];
    foreach (App\Models\User::where("is_admin", true)->get() as $u) {
        if ($u->username === $keep) continue;
        $m = App\Models\UserOidcMapping::where("user_id", $u->id)->first();
        if ($m && in_array((string)$m->oidc_id, $roots, true)) continue;
        $u->is_admin = false; $u->save(); $hand[] = preg_replace("/[^A-Za-z0-9_.-]/", "", (string)$u->username);
    }
    echo PHP_EOL, "GNHAND=", implode(" ", $hand), PHP_EOL;
}
if ($keep !== "") { $n = App\Models\User::where("username", $keep)->first(); if ($n && !$n->is_admin) { $n->is_admin = true; $n->save(); } }
echo PHP_EOL, "GNSYNC=", json_encode(["managed" => $managed, "granted" => $granted, "revoked" => $revoked, "admins" => $admins]), PHP_EOL;'
pxf_admin_hand() {   # Zeile für status/check: von Hand vergebene Admin-Rechte, die der Abgleich entzogen hat (nur im Terminal)
    [ -s "$PXF_HOME/admin-entzogen" ] && head -n 1 "$PXF_HOME/admin-entzogen"
}
pxf_admin_sync() {   # pxf_admin_sync ERLAUBT GESPERRT [BESITZERIN] (Komma-Listen aus pxf_liste) → 0 abgeglichen/nichts zu tun, 1 Fehler (Zustand unverändert)
    declare -F sso_subs sso_state_get sso_state_put sso_json sso_valid sso_result sso_web_ok sso_web_tool >/dev/null || return 0
    sso_web_ok || return 0
    local su want prev out res rc=0 roots="" strikt=0 hand
    su=$(sso_subs "$PXF_ID") || { warn "$PXF_LABEL-Admin für RootAdmin: Webseite nicht erreichbar – übersprungen."; return 1; }
    if [ "$PXF_ID" = darkroom ] && [ -n "${3:-}" ]; then strikt=1; su="$su,$3"; roots=$su; fi   # 🔞 Besitzerin zählt wie RootAdmin; ohne sie kein Entzug
    want=$(python3 -I -c 'import sys
s=lambda x: {v for v in x.split(",") if v}
print(",".join(sorted(s(sys.argv[1]) & s(sys.argv[2]) - s(sys.argv[3]), key=int)))' "$su" "${1:-}" "${2:-}") || return 1
    {   flock -w 60 8 || { warn "$PXF_LABEL-Admin für RootAdmin: Abgleich läuft schon."; return 0; }
        prev=$(sso_state_get "$PXF_ID" '{"managed":[],"granted":[],"revoked":[],"admins":[]}')
        out=$(pxf_php_boot "$PXF_ADMIN_SYNC_PHP" GN_SUBS="$want" GN_PREV="$(sso_json "$prev" managed)" GN_KEEP="$PXF_ADMIN_NAME" GN_STRIKT="$strikt" GN_ROOTS="$roots" 2>>"$PXF_LOG" 8>&-) || true
        res=$(sso_result "$out")
        hand=$(sed -n 's/^GNHAND=//p' <<<"$out" | tail -1 | tr -cd '[:alnum:] _.-')
        if [ -n "$hand" ]; then
            local n; n=$(wc -w <<<"$hand"); n=${n// /}
            ( umask 077; printf '%s: %s von Hand vergebene Admin-Rechte entzogen: %s\n' "$(date '+%F %H:%M')" "$n" "$hand" > "$PXF_HOME/admin-entzogen" ) 2>/dev/null || true
            warn "$PXF_LABEL: $n von Hand vergebene Admin-Rechte entzogen (nur Besitzerin, RootAdmin und Notfall-Konto): $hand"
        fi
        if sso_valid "$res"; then
            sso_state_put "$PXF_ID" "$res"
            printf '%s' "$res" | sso_web_tool log "--dienst=$PXF_ID" >/dev/null 2>&1 8>&- || true
            if [ "$(sso_json "$res" '#granted')$(sso_json "$res" '#revoked')" != 00 ] || [ "${PXF_ADMIN_LAUT:-0}" = 1 ]; then
                ok "$PXF_LABEL-Admin für RootAdmin: $(sso_json "$res" '#admins') Admin(s) über GhostID · $(sso_json "$res" '#granted') vergeben · $(sso_json "$res" '#revoked') entzogen"
            fi
        else warn "$PXF_LABEL-Admin für RootAdmin: Abgleich fehlgeschlagen (Protokoll: $PXF_LOG)."; rc=1; fi
    } 8>"$PXF_HOME/.admin-sync.lock"
    return $rc
}
pxf_admin_sync_now() {   # aus „ghostnode sso admin-sync“ (auch nach „ghostnode rootadmin …“): sofort, ohne auf den 10-min-Abgleich zu warten
    pxf_installed || return 0
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || return 0
    { want web && [ -f "$WEB_DIR/$PXF_TOOL" ]; } || return 0
    local lists; lists=$(pxf_liste) || return 1
    PXF_ADMIN_LAUT=1 pxf_admin_sync "$(sed -n 1p <<<"$lists")" "$(sed -n 2p <<<"$lists")" "$(sed -n 3p <<<"$lists")"
}

# ---- Föderation an: IFTAS-„Do Not Interact“-Liste als Domain-Sperren (gleiche Quelle + Prüfung wie das Mastodon-Modul: mstdn_iftas_fetch,
# mstdn_py ifcsv). suspend → Instance.banned, silence → Instance.unlisted (wie die Admin-Oberfläche von Pixelfed: AdminInstanceController,
# danach InstanceService::refresh). Nur selbst gesetzte Sperren werden wieder aufgehoben. Lizenz der Liste: wie beim Mastodon-Modul offen.
PXF_IFTAS_PHP='$in = json_decode((string)stream_get_contents(STDIN), true);
if (!is_array($in) || !is_array($in["list"] ?? null) || !is_array($in["managed"] ?? null)) { echo "GNIF=fehler", PHP_EOL; exit(2); }
$want = []; foreach ($in["list"] as $e) if (is_array($e) && in_array($e["s"] ?? "", ["suspend", "silence"], true)) $want[(string)$e["d"]] = $e["s"];
$managed = array_flip(array_map("strval", $in["managed"])); $new = 0; $max = (int)getenv("GN_MAX");
foreach ($want as $d => $sv) {
    $i = App\Models\Instance::where("domain", $d)->first();
    if ($i && ($i->banned || $i->unlisted) && !isset($managed[$d])) continue;   // von Hand moderiert: nicht anfassen
    if (!$i) { if ($new >= $max) continue; $i = new App\Models\Instance; $i->domain = $d; $i->manually_added = true; $new++; }
    $i->banned = $sv === "suspend"; $i->unlisted = $sv === "silence"; $i->save(); $managed[$d] = 1;
}
foreach (array_keys($managed) as $d) if (!isset($want[$d])) { $i = App\Models\Instance::where("domain", $d)->first(); if ($i) { $i->banned = false; $i->unlisted = false; $i->save(); } unset($managed[$d]); }
App\Services\InstanceService::refresh();
echo PHP_EOL, "GNIF=", json_encode(["managed" => array_keys($managed), "neu" => $new]), PHP_EOL;'
pxf_iftas() {
    [ "${PXF_FED:-0}" = 1 ] || return 0
    declare -F mstdn_iftas_fetch mstdn_py >/dev/null || { warn "Föderation: Sperrliste nicht verfügbar (Block gn-mastodon fehlt)."; return 1; }
    local st=$PXF_HOME/iftas.json last tmp managed res
    last=$(python3 -I -c 'import json,sys; print(int(json.load(open(sys.argv[1])).get("last",0)))' "$st" 2>/dev/null || echo 0)
    [ $(( $(date +%s) - last )) -ge 86400 ] || return 0
    tmp=$(mktemp -d)
    if ! mstdn_iftas_fetch "${MSTDN_IFTAS_URL_DEFAULT:-}" "$tmp/raw.csv" || ! mstdn_py ifcsv "$tmp/raw.csv" "$PXF_HOST" "${MSTDN_IFTAS_MAX_ROWS:-20000}" > "$tmp/list.json" 2>/dev/null; then
        rm -rf "$tmp"; warn "Föderation: IFTAS-Sperrliste nicht ladbar/ungültig – vorhandene Sperren bleiben."; return 1
    fi
    managed=$(python3 -I -c 'import json,sys; print(json.dumps(json.load(open(sys.argv[1])).get("managed",[])))' "$st" 2>/dev/null || echo '[]')
    res=$(python3 -I -c 'import json,sys; print(json.dumps({"list": json.load(open(sys.argv[1])), "managed": json.loads(sys.argv[2])}))' "$tmp/list.json" "$managed" \
        | pxf_php_boot_in "$PXF_IFTAS_PHP" GN_MAX="$PXF_IFTAS_MAX_NEW" 2>>"$PXF_LOG") || true
    rm -rf "$tmp"
    res=$(sed -n 's/^GNIF=//p' <<<"$res" | tail -1)
    case "$res" in '{'*) ;; *) warn "Föderation: Sperrliste nicht angewendet (Protokoll: $PXF_LOG)."; return 1 ;; esac
    printf '%s' "$res" | python3 -I -c 'import json,sys,time; d=json.load(sys.stdin); print(json.dumps({"last": int(time.time()), "managed": d["managed"], "neu": d["neu"]}))' > "$st.tmp" && { chmod 600 "$st.tmp"; mv -f "$st.tmp" "$st"; }
    ok "Föderation: IFTAS-Sperrliste angewendet ($(python3 -I -c 'import json,sys; print(len(json.load(open(sys.argv[1]))["managed"]))' "$st") Domains)"
}

pxf_state() {
    install -d -m 0750 -o root -g "${APP_USER:-root}" "$(dirname "$PXF_STATE")" 2>/dev/null || true
    local bytes=0 commit=""
    bytes=$(du -sb "$PXF_DIR/storage/app" 2>/dev/null | cut -f1) || bytes=0; [[ "$bytes" =~ ^[0-9]+$ ]] || bytes=0
    commit=$(pxf_git rev-parse HEAD 2>/dev/null || true); [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || commit=""
    local ss=$PXF_HOME/sync-stand.json sy_t=0 sy_u=0 sy_h=0 ift=0
    sy_t=$(python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(int(d["time"]), int(d["ueber"]), int(d["hard"]))' "$ss" 2>/dev/null || echo '0 0 0'); read -r sy_t sy_u sy_h <<<"$sy_t"
    ift=$(python3 -I -c 'import json,sys; print(len(json.load(open(sys.argv[1])).get("managed",[])))' "$PXF_HOME/iftas.json" 2>/dev/null || echo 0)
    printf '{"installed":true,"url":"https://%s","version":"%s","pinned":"%s","commit":"%s","pinned_commit":"%s","php":"%s","sso":%s,"federation":%s,"upload_mb":%s,"panik":%s,"down":%s,"storage_bytes":%s,"admin_file":%s,"rollback_failed":%s,"sync_time":%s,"sync_over":%s,"sync_hard":%s,"iftas_domains":%s,"reg":"%s","reg_mail":%s,"bild_mb":%s,"video_mb":%s,"bio_len":%s,"name_len":%s,"caption_len":%s,"album_len":%s,"import":%s,"updated":%s}\n' \
        "$PXF_HOST" "${PXF_INSTALLED:-?}" "$PXF_VERSION" "${commit:0:12}" "${PXF_COMMIT:0:12}" "${PXF_PHPV:-?}" "$([ "${PXF_SSO:-0}" = 1 ] && echo true || echo false)" \
        "$([ "${PXF_FED:-0}" = 1 ] && echo true || echo false)" "$(pxf_upload_mb)" "$([ -f "$PXF_HOME/panik-down" ] && echo true || echo false)" \
        "$(pxf_is_down && echo true || echo false)" "$bytes" "$([ -f "$PXF_ADMIN_FILE" ] && echo true || echo false)" "$([ -f "$PXF_HOME/rollback-fehlgeschlagen" ] && echo true || echo false)" \
        "${sy_t:-0}" "${sy_u:-0}" "${sy_h:-0}" "${ift:-0}" "$(case "${PXF_REG:-aus}" in pruefung|offen) echo "$PXF_REG" ;; *) echo aus ;; esac)" \
        "$(pxf_mail_avail >/dev/null && echo true || echo false)" "${PXF_UPLOAD_BILD_MB:-15}" "${PXF_UPLOAD_VIDEO_MB:-50}" "${PXF_BIO_LEN:-125}" "${PXF_NAME_LEN:-30}" \
        "${PXF_CAPTION_LEN:-500}" "${PXF_ALBUM_LEN:-10}" "$([ "${PXF_IMPORT:-0}" = 1 ] && echo true || echo false)" "$(date +%s)" > "$PXF_STATE.tmp"   # reg = gespeichert (wirksam: pxf_reg; Darkroom-Karte rechnet mit der Sperre)
    chown root:"${APP_USER:-root}" "$PXF_STATE.tmp" 2>/dev/null || true; chmod 640 "$PXF_STATE.tmp"; mv -f "$PXF_STATE.tmp" "$PXF_STATE"
}

# ---- install / update / status / remove / backup
pxf_args() {   # --domain=, --bild-mb=, --video-mb=, --foederation=an|aus, --registrierung=aus|pruefung|offen
    local a
    for a in "${ARGS[@]}"; do case "$a" in
        --domain=*) PXF_WANT_HOST=$(printf '%s' "${a#*=}" | tr 'A-Z' 'a-z') ;;
        --bild-mb=*) PXF_ARG_BILD=${a#*=}; [[ "$PXF_ARG_BILD" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$PXF_ARG_BILD" -le 500 ] || die "--bild-mb=1…500" ;;
        --video-mb=*) PXF_ARG_VIDEO=${a#*=}; [[ "$PXF_ARG_VIDEO" =~ ^[0-9]{1,3}$ ]] && [ "$PXF_ARG_VIDEO" -le 500 ] || die "--video-mb=0…500 (0 = keine Videos)" ;;
        --foederation=*|--föderation=*) case "${a#*=}" in an) PXF_ARG_FED=1 ;; aus) PXF_ARG_FED=0 ;; *) die "--foederation=an|aus" ;; esac ;;
        --registrierung=*) case "${a#*=}" in aus) PXF_ARG_REG=aus ;; pruefung|prüfung) PXF_ARG_REG=pruefung ;; offen) PXF_ARG_REG=offen ;; *) die "--registrierung=aus|pruefung|offen" ;; esac ;;
    esac; done
    return 0
}
pxf_reg_arg() {   # --registrierung= übernehmen – ohne Mailweg nach außen wird pruefung/offen abgelehnt (nichts verändert)
    [ -n "${PXF_ARG_REG:-}" ] || { if [ "${PXF_REG:-aus}" != aus ] && ! pxf_mail_avail >/dev/null; then warn "$PXF_LABEL: Registrierung „$PXF_REG“ eingestellt, aber kein Mailversand nach außen – bleibt aus, bis Mail geht."; fi; return 0; }
    if [ "$PXF_ARG_REG" = offen ] && [ "${PXF_REG_OFFEN_OK:-1}" != 1 ]; then die "$PXF_LABEL: --registrierung=offen gibt es hier nicht – nur aus oder pruefung."; fi
    if [ "$PXF_ARG_REG" != aus ] && ! pxf_mail_avail >/dev/null; then
        die "$PXF_LABEL: --registrierung=$PXF_ARG_REG braucht Mailversand für Bestätigungsmails – keiner eingerichtet. Entweder Mailcow (ghostnode mailcow install … umschalten) oder das Postfach mit SMTP-Konto bzw. eigenem Mailserver (ghostnode postfach an, ghostnode mail an). Nichts verändert."
    fi
    PXF_REG=$PXF_ARG_REG
}
# ---- 🧩 Einstellungen ohne Stand-Wechsel (Zentrale → Dienste, Auftrag „dienst … einstellen“; im Terminal: ghostnode pixelfed|darkroom einstellen …)
# Gespeichert in $PXF_CONF (bleibt bei install/update/„ghostnode update“), dann wie die Pflege: .env (MAX_*-Grenzen, IMPORT_INSTAGRAM, Registrierung,
# Föderation), Zwischenspeicher, Werte der Admin-Oberfläche (pxf_settings), nginx (Upload-Grenze, gesperrte Registrierungs-Orte), Horizon neu, Stand.
# Schlüssel laut Pixelfed v0.15.2 (nur gelesen: config/pixelfed.php, app/Services/ConfigCacheService.php): MAX_BIO_LENGTH, MAX_NAME_LENGTH,
# MAX_CAPTION_LENGTH, MAX_ALBUM_LENGTH, IMPORT_INSTAGRAM – dieselben Schlüssel (pixelfed.max_*, pixelfed.import.instagram.enabled) erlaubt
# ConfigCacheService::$allowed, darum setzt pxf_settings sie zusätzlich (die Admin-Oberfläche überschreibt sonst die .env). Grenzen der Spalten:
# profiles.bio und statuses.caption sind TEXT, profiles.name VARCHAR(255) – die Bereiche unten bleiben darunter.
PXF_EINSTELLEN_HILFE='[--registrierung=aus|pruefung|offen] [--foederation=an|aus] [--bild-mb=1…500] [--video-mb=0…500] [--bio=1…2000] [--name=1…100] [--bildtext=1…5000] [--album=1…20] [--import=an|aus]'
pxf_actor() {   # Instanz-Akteur (ActivityPub-Schlüssel) nach „optimize:clear“ neu + einmal lokal abrufen (zwischengespeichert) – nur GhostPictures mit Föderation an, nie der Darkroom
    [ "$PXF_ID" != darkroom ] && [ "${PXF_FED:-0}" = 1 ] || return 0
    pxf_log pxf_artisan instance:actor --no-interaction || { warn "$PXF_LABEL: Instanz-Akteur nicht neu erzeugt (Protokoll: $PXF_LOG) – Föderation kann bis dahin scheitern."; return 0; }
    # lokal (127.0.0.1 mit Host-Kopf, kein Aufruf nach außen); -k: das Zertifikat gilt dem Namen, nicht der Adresse
    if curl --noproxy '*' -fsSk -m 20 -o /dev/null --resolve "$PXF_HOST:443:127.0.0.1" -H 'Accept: application/activity+json' "https://$PXF_HOST/i/actor" 2>>"$PXF_LOG"; then
        ok "$PXF_LABEL: Instanz-Akteur neu erzeugt, /i/actor antwortet (zwischengespeichert)"
    else warn "$PXF_LABEL: Instanz-Akteur erzeugt, aber /i/actor antwortet (noch) nicht – Föderation prüfen (Protokoll: $PXF_LOG)."; fi
    return 0
}
pxf_einstellen() {   # pxf_einstellen (Optionen aus ARGS[1…]) – nie den Pixelfed-Stand wechseln, nie die Darkroom-Sperre
    pxf_installed || die "$PXF_LABEL ist hier nicht eingerichtet."
    local a n=0 bio="" name="" cap="" alb="" imp=""
    for a in "${ARGS[@]:1}"; do case "$a" in
        --bild-mb=*|--video-mb=*|--registrierung=*) n=$((n + 1)) ;;   # Werte prüft pxf_args
        --foederation=*|--föderation=*) [ "$PXF_ID" = darkroom ] && die "Darkroom: Föderation ist immer aus (18+-Instanz – nichts verlässt den Server)."; n=$((n + 1)) ;;
        --bio=*) bio=${a#*=}; pxf_num_ok "$bio" 1 2000 || die "--bio=1…2000 (Zeichen im Profiltext)"; n=$((n + 1)) ;;
        --name=*) name=${a#*=}; pxf_num_ok "$name" 1 100 || die "--name=1…100 (Zeichen im Anzeigenamen)"; n=$((n + 1)) ;;
        --bildtext=*) cap=${a#*=}; pxf_num_ok "$cap" 1 5000 || die "--bildtext=1…5000 (Zeichen der Bildbeschreibung)"; n=$((n + 1)) ;;
        --album=*) alb=${a#*=}; pxf_num_ok "$alb" 1 20 || die "--album=1…20 (Bilder je Beitrag)"; n=$((n + 1)) ;;
        --import=*) case "${a#*=}" in an) imp=1 ;; aus) imp=0 ;; *) die "--import=an|aus (Instagram-Import)" ;; esac; n=$((n + 1)) ;;
        --yes|-y) ;;
        *) die "Unbekannte Angabe „$(printf '%s' "$a" | tr -cd '[:alnum:]=._-' | cut -c1-40)“ – Aufruf: ghostnode $PXF_CMD einstellen $PXF_EINSTELLEN_HILFE" ;;
    esac; done
    [ "$n" -gt 0 ] || die "Aufruf: ghostnode $PXF_CMD einstellen $PXF_EINSTELLEN_HILFE"
    pxf_args; pxf_load
    [ -f "$PXF_DIR/artisan" ] || die "$PXF_LABEL ist nicht vollständig eingerichtet – zuerst: ghostnode $PXF_CMD install"
    [ -n "${PXF_ARG_BILD:-}" ] && PXF_UPLOAD_BILD_MB=$PXF_ARG_BILD; [ -n "${PXF_ARG_VIDEO:-}" ] && PXF_UPLOAD_VIDEO_MB=$PXF_ARG_VIDEO
    [ "$PXF_ID" != darkroom ] && [ -n "${PXF_ARG_FED:-}" ] && PXF_FED=$PXF_ARG_FED
    [ -n "$bio" ] && PXF_BIO_LEN=$bio; [ -n "$name" ] && PXF_NAME_LEN=$name; [ -n "$cap" ] && PXF_CAPTION_LEN=$cap; [ -n "$alb" ] && PXF_ALBUM_LEN=$alb; [ -n "$imp" ] && PXF_IMPORT=$imp
    pxf_reg_arg
    [ "$PXF_ID" = darkroom ] && PXF_FED=0   # Darkroom: nie gespeichert als an
    [ "${PXF_FED:-0}" = 1 ] || PXF_FED=0
    pxf_save
    pxf_load   # Darkroom: Föderation bleibt aus (dr_ctx überschreibt pxf_load), Sperre für „offen“
    pxf_dotenv || die "$PXF_LABEL: .env nicht geschrieben – Einstellungen gespeichert, wirken beim nächsten: ghostnode $PXF_CMD install"
    pxf_appkey_ok || die "$PXF_LABEL: APP_KEY fehlt in der .env – ohne ihn antwortet Laravel mit Fehler 500."
    if [ "${PXF_ENV_CHANGED:-0}" = 1 ]; then pxf_caches || warn "$PXF_LABEL: Zwischenspeicher nicht neu erzeugt (Protokoll: $PXF_LOG)"; pxf_actor; fi
    pxf_settings || true
    pxf_css_apply || true
    pxf_mit_sperre pxf_nginx_write leise || warn "$PXF_LABEL: nginx nicht neu geschrieben – ${PXF_NGINX_WHY:-Sperre belegt} (wirkt beim nächsten Lauf)"
    pxf_log pxf_artisan horizon:terminate --no-interaction || true
    pxf_iftas || true
    pxf_state || true
    ( umask 077; printf '%s einstellen: Registrierung %s, Föderation %s, Bild %s MB, Video %s MB, Profiltext %s, Name %s, Bildtext %s, Album %s, Import %s\n' "$(date '+%F %T')" \
        "${PXF_REG:-aus}" "${PXF_FED:-0}" "$PXF_UPLOAD_BILD_MB" "$PXF_UPLOAD_VIDEO_MB" "$PXF_BIO_LEN" "$PXF_NAME_LEN" "$PXF_CAPTION_LEN" "$PXF_ALBUM_LEN" "$PXF_IMPORT" >> "$PXF_LOG" ) 2>/dev/null || true
    ok "$PXF_LABEL: Registrierung $(pxf_reg_text) · Föderation $([ "${PXF_FED:-0}" = 1 ] && echo an || echo aus) · Upload Bild ${PXF_UPLOAD_BILD_MB} MB / Video ${PXF_UPLOAD_VIDEO_MB} MB · Profiltext ${PXF_BIO_LEN} · Name ${PXF_NAME_LEN} · Bildtext ${PXF_CAPTION_LEN} Zeichen · Album ${PXF_ALBUM_LEN} Bilder · Instagram-Import $([ "$PXF_IMPORT" = 1 ] && echo an || echo aus)"
}
pxf_install() {   # pxf_install [neu|update|pflege] – „pflege“ (aus „ghostnode update“): nie den Pixelfed-Stand wechseln
    local mode=${1:-neu} fresh=0 brc
    pxf_args; pxf_load
    [ -n "${PXF_ARG_BILD:-}" ] && PXF_UPLOAD_BILD_MB=$PXF_ARG_BILD; [ -n "${PXF_ARG_VIDEO:-}" ] && PXF_UPLOAD_VIDEO_MB=$PXF_ARG_VIDEO; [ -n "${PXF_ARG_FED:-}" ] && PXF_FED=$PXF_ARG_FED
    pxf_reg_arg
    pxf_installed || fresh=1
    pxf_preflight
    step "📸 Pixelfed ($PXF_VERSION) – $PXF_HOST"
    local want_switch=0
    if [ "$fresh" = 1 ] || [ ! -f "$PXF_DIR/artisan" ]; then want_switch=1
    elif [ "${PXF_INSTALLED:-}" != "$PXF_VERSION" ] || [ "$(pxf_git rev-parse HEAD 2>/dev/null)" != "$PXF_COMMIT" ]; then
        if [ "$mode" = update ]; then want_switch=1
        else warn "Pixelfed: neuer fester Stand $PXF_VERSION wartet (läuft: ${PXF_INSTALLED:-?}) – einspielen mit: ghostnode $PXF_CMD update"; fi
    fi
    pxf_user
    pxf_php_setup
    if ! pxf_php_check && [ "$mode" = update ] && pxf_ver_ge "$PXF_VERSION" "$PXF_PHP_MIN_AB"; then
        die "$PXF_LABEL: Update abgebrochen – Pixelfed $PXF_VERSION verlangt PHP ≥ $PXF_PHP_MIN (nichts am Code oder an der Datenbank verändert)."
    fi
    pxf_composer
    pxf_kv
    pxf_db
    pxf_save   # ab hier gilt Pixelfed als eingerichtet (Wiederholung mit „ghostnode $PXF_CMD install“ setzt fort)
    pxf_mit_sperre pxf_nginx leise; pxf_cert; pxf_mit_sperre pxf_nginx
    pxf_sso
    if [ "$want_switch" = 1 ]; then
        if [ "$fresh" = 0 ] && [ -f "$PXF_DIR/artisan" ]; then   # Update: Backup → Wartung → Sicherungspunkt → neuer Stand → Prüfung, sonst Rücknahme
            if [ -x "$PXF_BACKUP_BIN" ]; then
                brc=0; run_backup || brc=$?
                case $brc in 0|3) ok "Backup vor dem Pixelfed-Update" ;; *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; die "Backup fehlgeschlagen (Code $brc) – Pixelfed-Update abgebrochen (nichts verändert)." ;; esac
            fi
            pxf_log pxf_artisan down --no-interaction || true
            [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl stop "ghostnode-$PXF_ID-horizon" >/dev/null 2>&1 || true; }
            pxf_snapshot || { pxf_mit_sperre pxf_bringup || true; die "Sicherungspunkt (Datenbank-Dump) fehlgeschlagen – Update abgebrochen, Pixelfed läuft unverändert."; }
            ok "Sicherungspunkt: Code ${PXF_INSTALLED:-?} + Datenbank ($PXF_HOME/rollback)"
            PXF_MIGRATE_RAN=0
            if ! { pxf_code && pxf_perms && pxf_build; }; then
                if ! pxf_rollback; then   # Rücknahme gescheitert: Pixelfed bleibt in Wartung, Horizon aus, Sicherungspunkt bleibt liegen (0700 root)
                    date '+%F %T' > "$PXF_HOME/rollback-fehlgeschlagen"
                    pxf_state || true
                    die "Pixelfed-Update auf $PXF_VERSION fehlgeschlagen UND Rücknahme gescheitert – Pixelfed bleibt in Wartung (Horizon aus). Sicherungspunkt: $PXF_HOME/rollback (Commit, Datenbank-Dump, .env), tägliches Backup in $PXF_BACKUPS. Protokoll: $PXF_LOG. Danach: ghostnode $PXF_CMD update"
                fi
                pxf_rollback_clear; pxf_perms
                pxf_mit_sperre pxf_bringup || true
                die "Pixelfed-Update auf $PXF_VERSION fehlgeschlagen – Rücknahme ausgeführt, alter Stand läuft. Protokoll: $PXF_LOG"
            fi
            pxf_rollback_clear; rm -f "$PXF_HOME/rollback-fehlgeschlagen"
        else
            pxf_code || die "Pixelfed-Code nicht geladen (Protokoll: $PXF_LOG)."
            pxf_perms
            pxf_build || die "Pixelfed ließ sich nicht einrichten (Protokoll: $PXF_LOG)."
        fi
        PXF_INSTALLED=$PXF_VERSION; pxf_save
        ok "Pixelfed $PXF_VERSION (Commit ${PXF_COMMIT:0:12}, Tag geprüft)"
    else
        pxf_dotenv
        pxf_appkey_ok || die "Pixelfed: APP_KEY fehlt in der .env – ohne ihn antwortet Laravel mit Fehler 500."
        if [ "$PXF_ENV_CHANGED" = 1 ]; then pxf_caches || warn "Pixelfed: Zwischenspeicher nicht neu erzeugt (Protokoll: $PXF_LOG)"; fi
    fi
    pxf_perms
    pxf_settings || true
    pxf_css_apply || true
    pxf_admin || true
    pxf_units
    PXF_READY=1; pxf_save
    if ! pxf_held; then pxf_mit_sperre pxf_bringup || warn "Pixelfed: nicht eingeschaltet (Sperre belegt) – erneut: ghostnode $PXF_CMD install"
    else warn "Pixelfed bleibt in Wartung: $([ -f "$PXF_HOME/panik-down" ] && echo 'Not-Aus der Webseite' || echo "Rücknahme eines Updates gescheitert – ghostnode $PXF_CMD update")"; fi
    pxf_log pxf_artisan horizon:terminate --no-interaction || true   # Horizon lädt neuen Code/neue Werte (systemd startet neu)
    pxf_held || pxf_actor   # NACH allem Cache-Leeren (build/Pflege): Instanz-Akteur neu + lokal abgerufen (nur GhostPictures, Föderation an)
    pxf_backup_hook
    pxf_wache || true   # Not-Aus gerade an? → sofort in Wartung
    pxf_state
    pxf_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "   Fertig: https://$PXF_HOST – Anmeldung „Mit GhostID anmelden“ (Recht $PXF_PERM vergibt die Besitzerin unter Zentrale → Rollen)."
        [ -f "$PXF_ADMIN_FILE" ] && echo "   Notfall-Konto (Admin): Zugang in $PXF_ADMIN_FILE (nur root)."
    fi
    return 0
}
pxf_check() {
    pxf_load
    is_active "ghostnode-$PXF_ID-kv" && ok "Pixelfed: Cache/Warteschlange läuft" || fail "Pixelfed: Cache/Warteschlange läuft nicht (journalctl -u ghostnode-$PXF_ID-kv)"
    if [ -f "$PXF_HOME/panik-down" ]; then warn "Pixelfed: Not-Aus der Webseite – in Wartung, Horizon angehalten"
    else is_active "ghostnode-$PXF_ID-horizon" && ok "Pixelfed: Horizon läuft" || fail "Pixelfed: Horizon läuft nicht (journalctl -u ghostnode-$PXF_ID-horizon)"; fi
    is_active "php${PXF_PHPV:-$PXF_PHP}-fpm" && ok "Pixelfed: PHP-FPM ${PXF_PHPV:-?} läuft" || fail "Pixelfed: PHP-FPM ${PXF_PHPV:-?} läuft nicht"
    pxf_php_check || true
    local h; h=$(pxf_admin_hand) && warn "$PXF_LABEL: $h"
    if [ -s "$PXF_LE_LIVE/$PXF_HOST/fullchain.pem" ]; then
        local c; c=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code}' --resolve "$PXF_HOST:443:127.0.0.1" "https://$PXF_HOST/login" 2>/dev/null) || true
        [[ "${c:-000}" =~ ^(200|302|503)$ ]] && ok "https://$PXF_HOST/login → $c" || fail "Pixelfed antwortet mit ${c:-000} (Protokoll: $PXF_DIR/storage/logs/)"
    else warn "Pixelfed noch ohne HTTPS ($PXF_HOST)"; fi
    return 0
}
pxf_status() {
    if ! pxf_installed; then echo "$PXF_TITLE: nicht eingerichtet – ghostnode $PXF_CMD install [--domain=${PXF_PREFIX}.${DOMAIN:-example.org}]"; return 0; fi
    pxf_load
    echo "$PXF_TITLE  https://$PXF_HOST"
    echo "  Stand:       ${PXF_INSTALLED:-?} (fest: $PXF_VERSION, Commit ${PXF_COMMIT:0:12})$([ "${PXF_INSTALLED:-}" != "$PXF_VERSION" ] && echo " – einspielen: ghostnode $PXF_CMD update")"
    echo "  PHP:         ${PXF_PHPV:-?} (Pool $PXF_ID)   Upload bis $(pxf_upload_mb) MB   Föderation: $([ "${PXF_FED:-0}" = 1 ] && echo "an (mit IFTAS-Sperrliste)" || echo "aus (Standard)")"
    pxf_php_check || true
    echo "  Anmeldung:   $([ "${PXF_SSO:-0}" = 1 ] && echo "Mit GhostNode (Recht $PXF_PERM)" || echo 'nur Notfall-Konto')   Registrierung: $(pxf_reg_text)$([ "${PXF_REG:-aus}" != aus ] && [ "$(pxf_reg)" = aus ] && echo " (eingestellt: $PXF_REG – ohne Mailversand aus)")"
    echo "  Not-Aus:     $([ -f "$PXF_HOME/panik-down" ] && echo 'an – Pixelfed in Wartung' || echo aus)$(pxf_is_down && echo '   (Wartungsmodus aktiv)')"
    [ -f "$PXF_HOME/rollback-fehlgeschlagen" ] && echo "  ⚠ Rücknahme eines Updates gescheitert ($(cat "$PXF_HOME/rollback-fehlgeschlagen")) – Pixelfed bleibt in Wartung; Sicherungspunkt: $PXF_HOME/rollback"
    local h; h=$(pxf_admin_hand) && echo "  Admins:      $h"
    local u; for u in ghostnode-$PXF_ID-horizon ghostnode-$PXF_ID-kv "php${PXF_PHPV:-$PXF_PHP}-fpm" ghostnode-$PXF_ID-wache.timer ghostnode-$PXF_ID-sync.timer; do printf '  %-32s %s\n' "$u" "$(is_active "$u" && echo läuft || echo aus)"; done
    echo "  Backup:      täglich ($CONF_DIR/backup.d/$PXF_ID.sh) – jetzt: ghostnode $PXF_CMD backup"
}
pxf_bk_keep() {   # Aufbewahrung wie ghostnode-backup: BACKUP_KEEP_DAYS aus backup.conf (3–365), sonst 14
    local k=""; k=$(sed -n "s/^BACKUP_KEEP_DAYS='\([0-9]*\)'\$/\1/p" "${BACKUP_CONF:-/etc/ghostnode/backup.conf}" 2>/dev/null | head -n 1 || true)
    [[ "$k" =~ ^[1-9][0-9]{0,2}$ ]] && [ "$k" -ge 3 ] && [ "$k" -le 365 ] || k=14
    echo "$k"
}
pxf_rcpt_ok() {   # age-Empfänger nur, wenn Datei + Ordner root gehören und für niemand sonst schreibbar sind (wie gn_vertraut in ghostnode-backup)
    local f=${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} x
    [ -s "$f" ] && [ ! -L "$f" ] && command -v age >/dev/null || return 1
    for x in "$f" "$(dirname "$f")"; do [ "$(stat -c %u "$x" 2>/dev/null)" = 0 ] && (( ! (8#$(stat -c %a "$x") & 8#022) )) || return 1; done
    return 0
}
pxf_backup_now() {   # eigenes Pixelfed-Backup, GEPRÜFT (Hook ohne Fehler, gzip -t, tar -t), dann mit den age-Empfängern verschlüsselt → PXF_BACKUP_DATEI
    pxf_installed || die "Pixelfed ist hier nicht eingerichtet."
    pxf_load
    [ -f "$CONF_DIR/backup.d/$PXF_ID.sh" ] && conf_source_ok "$CONF_DIR/backup.d/$PXF_ID.sh" || die "Backup-Hook $CONF_DIR/backup.d/$PXF_ID.sh fehlt – zuerst: ghostnode $PXF_CMD install"
    install -d -m 0700 "$PXF_BACKUPS"
    local w t out; w=$(mktemp -d "$PXF_BACKUPS/.$PXF_ID-XXXXXX"); t=$(date +%Y%m%d-%H%M%S); chmod 700 "$w"
    # shellcheck disable=SC2034   # W liest der Hook
    if ! ( W=$w; printf -v "$PXF_BK_VAR" 0; # shellcheck source=/dev/null
           . "$CONF_DIR/backup.d/$PXF_ID.sh"; [ "${!PXF_BK_VAR}" = 0 ] ); then rm -rf "$w"; die "Pixelfed-Backup fehlgeschlagen (Hook) – nichts gespeichert."; fi
    gzip -t "$w/$PXF_ID-datenbank.sql.gz" 2>/dev/null && [ "$(gzip -dc "$w/$PXF_ID-datenbank.sql.gz" | head -c 4096 | wc -c)" -gt 0 ] \
        || { rm -rf "$w"; die "Pixelfed-Backup: Datenbank-Dump leer oder kaputt – nichts gespeichert."; }
    # ganze Liste lesen (grep -c statt -q): sonst endet tar mit SIGPIPE, sobald .env (steht vorn) gefunden ist, und pipefail meldet „kaputt“
    tar -tzf "$w/$PXF_ID-daten.tar.gz" >/dev/null 2>&1 && [ "$(tar -tzf "$w/$PXF_ID-daten.tar.gz" 2>/dev/null | grep -cx '\.env\|\./\.env')" -ge 1 ] || { rm -rf "$w"; die "Pixelfed-Backup: Daten-Archiv kaputt oder ohne .env – nichts gespeichert."; }
    local n=1; while [ -e "$PXF_BACKUPS/$PXF_ID-$t.tar.age" ] || [ -e "$PXF_BACKUPS/$PXF_ID-$t.tar" ]; do t=${t%%_*}_$n; n=$((n + 1)); done   # zwei Backups in derselben Sekunde überschreiben sich nie
    if pxf_rcpt_ok; then
        out=$PXF_BACKUPS/$PXF_ID-$t.tar.age
        ( umask 077; tar -cf - -C "$w" . | age -R "${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt}" -o "$out.tmp" ) && [ -s "$out.tmp" ] && mv -f "$out.tmp" "$out" \
            || { rm -rf "$w" "$out.tmp"; die "Pixelfed-Backup: Verschlüsseln fehlgeschlagen – nichts gespeichert."; }
    else
        if [ "${PXF_NUR_VERSCHLUESSELT:-0}" = 1 ]; then rm -rf "$w"; die "$PXF_LABEL-Backup nur verschlüsselt – öffentlichen age-Schlüssel in ${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} eintragen (server/SECURITY.md); nichts gespeichert."; fi
        warn "Pixelfed-Backup unverschlüsselt – öffentlichen age-Schlüssel in ${BACKUP_RECIPIENTS:-/etc/ghostnode/backup-recipients.txt} eintragen (server/SECURITY.md)."
        out=$PXF_BACKUPS/$PXF_ID-$t.tar
        ( umask 077; tar -cf "$out.tmp" -C "$w" . ) && tar -tf "$out.tmp" >/dev/null && mv -f "$out.tmp" "$out" || { rm -rf "$w" "$out.tmp"; die "Pixelfed-Backup: Archiv nicht geschrieben."; }
    fi
    chmod 600 "$out"; rm -rf "$w"
    find "$PXF_BACKUPS" -maxdepth 1 \( -name "$PXF_ID-*.tar" -o -name "$PXF_ID-*.tar.age" \) -mtime +"$(pxf_bk_keep)" -delete 2>/dev/null || true
    PXF_BACKUP_DATEI=$out
    ok "Pixelfed-Backup geprüft und gespeichert: $out (Datenbank + Medien + .env$([[ "$out" == *.age ]] && echo ', verschlüsselt'))"
}
pxf_remove() {   # Dienste, nginx, Pool, Timer, Hook und OIDC-App weg – Code, Medien, Datenbank bleiben (außer ausdrücklich --daten-loeschen)
    pxf_installed || { ok "Pixelfed ist nicht eingerichtet."; return 0; }
    pxf_load
    local wipe=0 a; for a in "${ARGS[@]}"; do [ "$a" = --daten-loeschen ] && wipe=1; done
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        local ans; read -r -p "  Pixelfed abschalten$([ "$wipe" = 1 ] && echo ' UND alle Bilder + Datenbank löschen')? Tippe ENTFERNEN: " ans; [ "$ans" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "📸 Pixelfed entfernen"
    exec 9>"$PXF_LOCK"; flock -w 120 9 || die "Sperre $PXF_LOCK belegt (Not-Aus-Wache?) – nichts entfernt, bitte gleich erneut."   # bis zum Ende des Laufs
    if [ "$wipe" = 1 ]; then   # Löschen nur nach EIGENEM, geprüftem Pixelfed-Backup (Hook ohne Fehler, gzip -t, tar -t, gespeichert)
        PXF_BACKUP_DATEI=""
        ( pxf_backup_now ) || die "Pixelfed-Backup fehlgeschlagen – NICHTS entfernt, Daten bleiben."
        PXF_BACKUP_DATEI=$(ls -t "$PXF_BACKUPS"/"$PXF_ID"-*.tar* 2>/dev/null | head -n 1 || true)
        [ -s "$PXF_BACKUP_DATEI" ] || die "Pixelfed-Backup nicht gefunden – NICHTS entfernt."
    elif [ -x "$PXF_BACKUP_BIN" ]; then
        if run_backup; then ok "Backup vorher"; else warn "Backup fehlgeschlagen (Code ≠ 0) – weiter, Daten bleiben ohnehin."; fi
    fi
    local u; for u in "ghostnode-$PXF_ID-horizon.service" "ghostnode-$PXF_ID-wache.timer" "ghostnode-$PXF_ID-sync.timer" "ghostnode-$PXF_ID-kv.service"; do
        [ "${HAS_SYSTEMD:-1}" = 1 ] && { systemctl disable --now "$u" >/dev/null 2>&1 || true; }; done
    rm -f "$PXF_UNIT_DIR/ghostnode-$PXF_ID-"{horizon,kv,wache,sync}.service "$PXF_UNIT_DIR/ghostnode-$PXF_ID-"{wache,sync}.timer "$PXF_CRON"
    [ "${HAS_SYSTEMD:-1}" = 1 ] && systemctl daemon-reload
    rm -f "$PXF_NGINX_DIR/sites-enabled/$PXF_SITE" "$PXF_NGINX_DIR/sites-available/$PXF_SITE" "$CONF_DIR/backup.d/$PXF_ID.sh" "$PXF_STATE"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 9>&- 2>/dev/null || true; }
    rm -f "$PXF_PHP_ETC"/*/fpm/pool.d/"$PXF_ID".conf "$PXF_PHP_ETC"/*/fpm/pool.d/"$PXF_ID".conf.notaus; svc reload "php${PXF_PHPV:-$PXF_PHP}-fpm" 9>&- 2>/dev/null || true
    if want web && [ -f "$WEB_DIR/$PXF_TOOL" ]; then pxf_web php "$WEB_DIR/$PXF_TOOL" remove >/dev/null 2>&1 && ok "OIDC-App auf der Webseite entfernt"; fi
    if [ "$wipe" = 1 ]; then
        mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS \`$PXF_DB_NAME\`; DROP USER IF EXISTS '$PXF_DB_USER'@'localhost';" 2>/dev/null || warn "Datenbank nicht gelöscht."
        rm -rf "$PXF_DIR" "$PXF_HOME"
        rm -f "$PXF_ENV" "$PXF_ADMIN_FILE"
        mv "$PXF_CONF" "$PXF_CONF.entfernt-$(date +%Y%m%d)"
        ok "Pixelfed entfernt – Daten gelöscht. Letztes geprüftes Backup: $PXF_BACKUP_DATEI – wird wie alle Pixelfed-Backups nach $(pxf_bk_keep) Tagen (BACKUP_KEEP_DAYS) gelöscht; bei Bedarf vorher wegkopieren."
    else
        mv "$PXF_CONF" "$PXF_CONF.entfernt-$(date +%Y%m%d)"
        ok "Pixelfed abgeschaltet. Erhalten: $PXF_DIR (Code, Medien, .env), Datenbank „$PXF_DB_NAME“, $PXF_ENV (erneut einschalten: ghostnode $PXF_CMD install)"
    fi
}
# ---- lokales Passwort setzen (#64): z. B. für den Sudo-Modus („Passwort bestätigen“) von Konten, die über GhostNode angelegt wurden
# (RemoteOidcController vergibt ein zufälliges, unbekanntes Passwort) oder für das Notfall-Konto. Eingabe zweimal unsichtbar im Terminal,
# Weitergabe nur über stdin an PHP (nie argv/Umgebung/Protokoll), Mindestlänge 12; Konto genau über den Benutzernamen (App\Models\User,
# v0.15.2). Protokoll-Zeile ohne Passwort ($PXF_LOG + syslog auth).
PXF_PASSWORT_PHP='$pw = rtrim((string)fgets(STDIN), "\r\n");
if (mb_strlen($pw) < 12) { echo PHP_EOL, "GNPW=kurz", PHP_EOL; exit; }
$u = App\Models\User::where("username", (string)getenv("GN_NAME"))->first();
if (!$u) { echo PHP_EOL, "GNPW=nouser", PHP_EOL; exit; }
$u->password = Illuminate\Support\Facades\Hash::make($pw); $u->save();
echo PHP_EOL, "GNPW=ok ", (int)$u->id, PHP_EOL;'
pxf_tty() { [ -t 0 ]; }
pxf_passwort() {   # pxf_passwort NAME
    pxf_installed || die "$PXF_LABEL ist hier nicht eingerichtet."
    pxf_load
    local name=${1#@} p1 p2 out id
    [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,29}$ ]] || die "Aufruf: ghostnode $PXF_CMD passwort NAME (Benutzername in $PXF_LABEL, ohne @)"
    [ -f "$PXF_DIR/artisan" ] || die "$PXF_LABEL ist nicht vollständig eingerichtet – zuerst: ghostnode $PXF_CMD install"
    pxf_tty || die "Passwort nur im Terminal eingeben (unsichtbar) – nicht über eine Pipe oder ein Skript."
    read -r -s -p "  Neues Passwort für @$name ($PXF_LABEL, mind. 12 Zeichen, unsichtbar): " p1; echo
    read -r -s -p "  Noch einmal: " p2; echo
    if [ "$p1" != "$p2" ]; then p1=""; p2=""; die "Die beiden Eingaben sind verschieden – nichts geändert."; fi
    if [ "${#p1}" -lt 12 ]; then p1=""; p2=""; die "Zu kurz (mindestens 12 Zeichen) – nichts geändert."; fi
    case "$p1" in *$'\n'*|*$'\r'*) p1=""; p2=""; die "Zeilenumbrüche sind im Passwort nicht erlaubt – nichts geändert." ;; esac
    out=$(printf '%s\n' "$p1" | pxf_php_boot_in "$PXF_PASSWORT_PHP" GN_NAME="$name" 2>>"$PXF_LOG") || true
    p1=""; p2=""
    case "$out" in
        *GNPW=ok*) id=$(sed -n 's/^GNPW=ok \([0-9]*\)$/\1/p' <<<"$out" | tail -1)
            local line; line="$(date '+%F %T') passwort: lokales Passwort für @$name (Konto ${id:-?}) von root gesetzt (ghostnode $PXF_CMD passwort)"
            ( umask 077; printf '%s\n' "$line" >> "$PXF_LOG" )
            command -v logger >/dev/null 2>&1 && logger -p auth.notice -t "ghostnode-$PXF_ID" -- "$line" 2>/dev/null || true
            ok "$PXF_LABEL: Passwort für @$name gesetzt – gilt für die Anmeldung mit Passwort und „Passwort bestätigen“; „Mit GhostID anmelden“ bleibt unverändert." ;;
        *GNPW=nouser*) die "Kein Konto @$name in $PXF_LABEL (Benutzername genau wie in $PXF_LABEL)." ;;
        *GNPW=kurz*) die "Zu kurz (mindestens 12 Zeichen) – nichts geändert." ;;
        *) die "Passwort nicht gesetzt – läuft $PXF_LABEL? Protokoll: $PXF_LOG" ;;
    esac
}
cmd_pixelfed() {
    local sub=${ARGS[0]:-status}
    case "$sub" in
        status) pxf_status ;;
        install) pxf_install neu ;;
        update) pxf_installed || die "Nicht eingerichtet – zuerst: ghostnode pixelfed install"; pxf_install update ;;
        remove|entfernen) pxf_remove ;;
        backup|sichern) pxf_backup_now ;;
        wache) pxf_wache "${ARGS[1]:-}" ;;
        sync|abgleich) pxf_sync "${ARGS[1]:-}" ;;
        passwort|password) pxf_passwort "${ARGS[1]:-}" ;;
        regeln) declare -F rz_cmd >/dev/null || die "Modul gn-regeln fehlt (server/module/73-regeln.sh)."; rz_cmd pixelfed ;;   # 📜 Regel-Zentrale (Block „gn-regeln“)
        css) pxf_css_cmd ;;   # eigene CSS (Datei in /etc/ghostnode, bleibt bei update/einstellen gesetzt)
        einstellen|settings) pxf_einstellen ;;   # 🧩 Registrierung, Föderation, Upload- und Text-Grenzen (bleiben bei update)
        benutzer|domain|pflege|zahlen) declare -F dst_cmd >/dev/null || die "Modul gn-dienste fehlt (server/module/70-dienste.sh)."; dst_cmd pixelfed "${ARGS[@]}" ;;   # 🧩 Block „gn-dienste“
        logs|log) pxf_installed || die "Nicht eingerichtet."; pxf_load
            journalctl -u ghostnode-pixelfed-horizon -u ghostnode-pixelfed-kv -u ghostnode-pixelfed-wache -n 60 --no-pager 2>/dev/null | LC_ALL=C sed 's/[\x00-\x08\x0b-\x1f\x7f]//g' || true
            echo "── Pixelfed (storage/logs, gelesen als $PXF_USER)"
            pxf_as sh -c 'f=$(ls -t "$1"/storage/logs/*.log 2>/dev/null | head -n 1); [ -n "$f" ] && tail -n 40 "$f"; exit 0' sh "$PXF_DIR" </dev/null 2>/dev/null \
                | LC_ALL=C sed 's/[\x00-\x08\x0b-\x1f\x7f]//g; s/\x1b//g' || true ;;
        *) die "Aufruf: ghostnode pixelfed [status|install|update [--domain=pixel.D] [--bild-mb=15] [--video-mb=50] [--foederation=an|aus] [--registrierung=aus|pruefung|offen]|einstellen $PXF_EINSTELLEN_HILFE|css [zeigen|datei PFAD|entfernen]|zahlen|benutzer suche TEXT|rolle NAME admin|keine|sperren|entsperren|bestaetigen|freigeben NAME|antraege|domain liste|sperren D|freigeben D|pflege cache|medien|sync|passwort NAME|backup|regeln|remove [--daten-loeschen]|logs]" ;;
    esac
}
# <<< gn-pixelfed
