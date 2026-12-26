# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 40-konfig: Einstellungen und Geheimnisse: rand, conf_source_ok (S2), load_conf, gn_secrets_unexport (S3), ask/save_kv, ask_config/ask_secrets, Voice-Schlüssel.
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

# ---------------------------------------------------------------- Einstellungen & Geheimnisse
rand() { local s; s=$(head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9'); printf '%s' "${s:0:${1:-32}}"; }   # ohne SIGPIPE (pipefail)
conf_source_ok() {   # conf_source_ok DATEI – darf diese Einstellungsdatei als Bash geladen werden? 0 = ja; unsicher → Abbruch mit Hinweis
    # Nur Dateien, die root (bzw. dem ausführenden Benutzer, für Tests) gehören und die weder Gruppe noch Andere ändern können –
    # auch nicht über den Ordner (Datei ersetzen) oder eine Verknüpfung. Sonst könnte ein anderer Benutzer Befehle als root ausführen.
    local f=$1 me x o m
    me=$(id -u)
    [ -e "$f" ] || return 1
    for x in "$f" "$(dirname "$f")" "$(readlink -f "$f")" "$(dirname "$(readlink -f "$f")")"; do
        [ -n "$x" ] || continue
        o=$(stat -L -c '%u' -- "$x" 2>/dev/null) && m=$(stat -L -c '%a' -- "$x" 2>/dev/null) || die "Einstellungsdatei nicht lesbar: $f"
        if { [ "$o" != 0 ] && [ "$o" != "$me" ]; } || (( 8#$m & 8#022 )); then
            die "Unsichere Einstellungsdatei: $f ($x gehört uid $o, Rechte $m) – wird nicht geladen. Nur root darf sie ändern: chown root:root \"$x\"; chmod go-w \"$x\""
        fi
    done
    [ -f "$(readlink -f "$f")" ] || die "Einstellungsdatei ist keine normale Datei: $f"
    return 0
}
load_conf() {
    # nur anlegen/korrigieren, wenn nötig – gehärtete Dienste (ProtectSystem=strict, z. B. der Cloud-Import) sehen /etc nur lesbar
    if [ ! -d "$CONF_DIR" ] || [ -L "$CONF_DIR" ] || { [ -w "$CONF_DIR" ] && [ "$(stat -c '%u %a' -- "$CONF_DIR" 2>/dev/null)" != '0 750' ]; }; then install -d -m 0750 "$CONF_DIR"; fi
    if [ -f "$CONF" ] && conf_source_ok "$CONF"; then . "$CONF"; fi
    # Geheimnisse nur als Shell-Variablen, nie exportiert: sonst erbt sie jedes Kind (apt, curl, docker, composer, npm …).
    # Wer einen Wert braucht, bekommt ihn ausdrücklich (Datei 0600, stdin oder „VAR=… befehl“ nur für diesen einen Aufruf).
    if [ -f "$SECRETS" ] && conf_source_ok "$SECRETS"; then . "$SECRETS"; fi
    gn_secrets_unexport
    return 0
}
gn_secrets_unexport() {   # Exportmarke von allen Geheimnissen entfernen – auch von Werten, die schon aus der Umgebung des Aufrufers kamen
    local v
    for v in "${SECRET_VARS[@]}"; do export -n "$v" 2>/dev/null || true; done
}
ask() {   # ask VAR "Frage" [Vorgabe] [geheim]
    local var=$1 q=$2 def=${3:-} secret=${4:-} cur=${!1:-} ans
    [ -n "$cur" ] && return 0
    if [ "$YES" = 1 ] || [ ! -t 0 ]; then printf -v "$var" '%s' "$def"; return 0; fi
    if [ -n "$secret" ]; then read -r -s -p "  $q${def:+ [$def]}: " ans; echo; else read -r -p "  $q${def:+ [$def]}: " ans; fi
    printf -v "$var" '%s' "${ans:-$def}"
}
save_kv() {   # save_kv DATEI VAR... – Format VAR='wert', lesbar für bash und systemd (EnvironmentFile)
    local f=$1 v val; shift
    # jeder Schreibfehler (z. B. volle Platte) bricht ab, die alte Datei bleibt – auch wenn der Aufrufer Fehler abfängt (dann wirkt set -e hier nicht)
    { : > "$f.tmp" && chmod 600 "$f.tmp"; } || { rm -f "$f.tmp"; die "$f nicht gespeichert (Schreibfehler, Platte voll?) – die alte Datei bleibt."; return 1; }
    for v in "$@"; do
        val=${!v:-}
        case "$val" in *"'"*|*$'\n'*) die "Wert für $v darf kein ' und keinen Zeilenumbruch enthalten." ;; esac
        printf "%s='%s'\n" "$v" "$val" >> "$f.tmp" || { rm -f "$f.tmp"; die "$f nicht gespeichert (Schreibfehler, Platte voll?) – die alte Datei bleibt."; return 1; }
    done
    mv "$f.tmp" "$f"
}
SECRET_VARS=(HYPERATE_API_KEY DISCORD_TOKEN DISCORD_APP_ID DISCORD_GUILD_ID RELEASE_CHANNEL_ID DISCORD_CLIENT_SECRET
             GN_DISCORD_CLIENT_ID GN_DISCORD_CLIENT_SECRET SMTP_HOST SMTP_PORT SMTP_USER SMTP_PASS SMTP_FROM STATUS_WEBHOOK
             REDDIT_CLIENT_ID REDDIT_CLIENT_SECRET OPENRSS_TOKEN TWITCH_EXT_CLIENT_ID TWITCH_EXT_SECRET DB_PASS TURN_SECRET FTP_PASS MUMBLE_SUPW MUMBLE_PASS MUMBLE_ICE_SECRET MUMBLE_LOCK_PASS GN_VOICE_AUTH_SECRET GN_VOICE_SYNC_SECRET BOT_SSO_SECRET OLD_DB_PASS LIVE_SECRET GN_BUNGIE_KEY GN_BUNGIE_CLIENT_ID GN_BUNGIE_CLIENT_SECRET LAVALINK_PASSWORD YT_REFRESH_TOKEN GN_KOFI_TOKEN GN_GIST_TOKEN
             GN_BOT_MATRIX_HS GN_BOT_MATRIX_TOKEN GN_BOT_MATRIX_ROOMS GN_BOT_TELEGRAM_TOKEN GN_BOT_TELEGRAM_CHATS GN_BOT_TELEGRAM_CHATS18 GN_TELEGRAM_LOGIN_TOKEN GN_TELEGRAM_LOGIN_BOT GN_BOT_HOME_GUILD GN_BOT_OWNER_ID)
CONF_VARS=(ROLE RUN_MODE DOMAIN LE_EMAIL WEB_DIR DB_ENGINE DB_NAME DB_USER HR_HOST BOT_HOST TURN_HOST VOICE_HOST HR_UPSTREAM BOT_UPSTREAM FTP_USER TZ_NAME OLD_DB_HOST OLD_DB_PORT OLD_DB_NAME OLD_DB_USER AUTO_UPDATE YT_OAUTH HSTS_SUBDOMAINS LAVALINK_VERSION LAVALINK_SHA256)

ask_config() {
    step "Einstellungen"
    ask ROLE      "Rolle: alles (Webseite + Dienste hier) oder dienste (Webseite bleibt auf Plesk)" "alles"
    ask DOMAIN    "Haupt-Domain der Webseite" "ghostnode-labs.dev"
    ask LE_EMAIL  "E-Mail für Let's Encrypt (Ablauf-Warnungen)" ""
    if [ "$ROLE" = alles ]; then
        ask WEB_DIR   "Verzeichnis der Webseite" "/var/www/ghostnode"
        ask DB_ENGINE "Datenbank: mariadb oder sqlite" "mariadb"
        if [ "$DB_ENGINE" = mariadb ]; then
            ask OLD_DB_HOST "Alte MySQL einmalig übernehmen (z. B. Plesk) – Adresse des alten Datenbank-Servers (leer = keine)" ""   # kein Spiegel mehr (2026-12-08): Backups enthalten eine SQLite-Kopie
            if [ -n "$OLD_DB_HOST" ]; then
                ask OLD_DB_PORT   "… Port" "3306"
                ask OLD_DB_NAME   "… Name der alten Datenbank" ""
                ask OLD_DB_USER   "… Benutzer der alten Datenbank" ""
                [ -n "$OLD_DB_NAME" ] && [ -n "$OLD_DB_USER" ] || die "Für die alte MySQL bitte Name und Benutzer angeben."
            fi
        fi
    fi
    ask AUTO_UPDATE "Automatische Updates von GitHub jede Nacht (Webseite, Bot, HypeRate, dieses Script)? 1/0" "1"
    ask HR_HOST    "Adresse der HypeRate-Weiterleitung" "hr.$DOMAIN"
    ask BOT_HOST   "Adresse des Discord-Bot-Dashboards" "discord.$DOMAIN"
    ask TURN_HOST  "Adresse des TURN-Servers (Anrufe)" "turn.$DOMAIN"
    ask VOICE_HOST "Adresse des Mumble-Servers" "voice.$DOMAIN"
    RUN_MODE=${RUN_MODE:-systemd}   # Weiterleitung & Bot laufen als eigene Dienste (keine Pterodactyl-Eggs mehr; egg nur noch per RUN_MODE=egg)
    if [ "$RUN_MODE" = egg ]; then
        ask HR_UPSTREAM  "Zuweisung des HypeRate-Servers im Panel (IP:Port, am besten 127.0.0.1:…)" "127.0.0.1:$HR_PORT"
        ask BOT_UPSTREAM "Zuweisung des Bot-Servers im Panel (IP:Port)" "127.0.0.1:$BOT_PORT"
    fi
    ask TZ_NAME   "Zeitzone" "Europe/Berlin"
    WEB_DIR=${WEB_DIR:-/var/www/ghostnode}; DB_ENGINE=${DB_ENGINE:-mariadb}
    DB_NAME=${DB_NAME:-ghostnode}; DB_USER=${DB_USER:-ghostnode}; FTP_USER=${FTP_USER:-poster}
    case "$ROLE" in dienste|alles) ;; *) die "Rolle muss dienste oder alles sein." ;; esac
    case "$RUN_MODE" in egg|systemd) ;; *) die "Betriebsart muss egg oder systemd sein." ;; esac
    case "$DB_ENGINE" in mariadb|sqlite) ;; *) die "Datenbank muss mariadb oder sqlite sein." ;; esac
    if [ "$RUN_MODE" = egg ]; then for u in "$HR_UPSTREAM" "$BOT_UPSTREAM"; do [[ "$u" =~ ^[0-9.]+:[0-9]{2,5}$ ]] || die "Zuweisung ungültig: $u (Form 127.0.0.1:18091)"; done; fi
    apply_role
    [[ "$DOMAIN" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || die "Domain ungültig: $DOMAIN"
    save_kv "$CONF" "${CONF_VARS[@]}"; chmod 640 "$CONF"
    ok "gespeichert in $CONF"
}
ask_secrets() {
    step "Schlüssel (leer lassen = Funktion bleibt aus, später mit „$0 secrets“ nachtragen)"
    [ "$RUN_MODE" = egg ] && ok "Weiterleitung & Bot laufen in Pterodactyl – ihre Schlüssel trägst du dort in den Egg-Variablen ein."
    if want hr && [ "$RUN_MODE" = systemd ]; then ask HYPERATE_API_KEY "HypeRate-API-Key" "" s; fi
    if want bot && [ "$RUN_MODE" = systemd ]; then
        ask DISCORD_TOKEN         "Discord-Bot-Token" "" s
        ask DISCORD_APP_ID        "Discord-Application-ID" ""
        ask DISCORD_GUILD_ID      "Discord-Server-ID (optional)" ""
        ask RELEASE_CHANNEL_ID    "Kanal-ID für Release-Meldungen (optional)" ""
        ask DISCORD_CLIENT_SECRET "OAuth2-Client-Secret für das Bot-Dashboard" "" s
    fi
    if want web; then
        ask GN_DISCORD_CLIENT_ID     "Discord-Client-ID für „Mit Discord anmelden“ auf der Webseite (optional, sonst im Admin)" ""
        ask GN_DISCORD_CLIENT_SECRET "… und das zugehörige Client-Secret" "" s
        ask STATUS_WEBHOOK           "Status-Webhook (z. B. Discord, optional)" ""
        ask GN_BUNGIE_KEY            "Bungie-API-Key (D2 Nexus: Anmeldung + Webseite, optional)" "" s
        ask GN_BUNGIE_CLIENT_ID      "… Bungie-OAuth-Client-ID" ""
        ask GN_BUNGIE_CLIENT_SECRET  "… Bungie-OAuth-Client-Secret" "" s
        ask GN_KOFI_TOKEN            "Ko-fi-Verification-Token für die VIP-Listen (optional, Ko-fi → Webhooks)" "" s
        ask GN_GIST_TOKEN            "GitHub-Token nur mit Recht „Gists“ für den VIP-Gist-Spiegel (optional)" "" s
    fi
    if want mail; then
        ask SMTP_HOST "SMTP-Server für E-Mails (leer = kein Mailversand)" ""
        if [ -n "${SMTP_HOST:-}" ]; then
            ask SMTP_PORT "SMTP-Port (587 = STARTTLS, 465 = TLS)" "587"
            ask SMTP_USER "SMTP-Benutzer" ""
            ask SMTP_PASS "SMTP-Passwort" "" s
            ask SMTP_FROM "Absender-Adresse" "noreply@$DOMAIN"
        fi
    fi
    if [ -n "${OLD_DB_HOST:-}" ]; then ask OLD_DB_PASS "Passwort der alten MySQL ($OLD_DB_USER@$OLD_DB_HOST)" "" s; fi
    if want voice && [ "$PTERO" = 0 ]; then ask MUMBLE_PASS "Mumble-Serverpasswort (leer = zufällig und niemandem bekannt – Anmeldung nur mit GhostID)" "" s; fi
    DB_PASS=${DB_PASS:-$(rand 32)}; TURN_SECRET=${TURN_SECRET:-$(rand 48)}; FTP_PASS=${FTP_PASS:-$(rand 20)}; MUMBLE_SUPW=${MUMBLE_SUPW:-$(rand 24)}; BOT_SSO_SECRET=${BOT_SSO_SECRET:-$(rand 48)}; LAVALINK_PASSWORD=${LAVALINK_PASSWORD:-$(rand 40)}; LIVE_SECRET=${LIVE_SECRET:-$(rand 48)}
    voice_secrets_gen
    save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ok "gespeichert in $SECRETS (nur root lesbar)"
}
voice_secrets_gen() {   # Voice 2.0: nur erzeugen, was fehlt (idempotent) – Token-Schlüssel ≠ Abgleich-Schlüssel, Ice-Geheimnis, unbekanntes Serverpasswort
    GN_VOICE_AUTH_SECRET=${GN_VOICE_AUTH_SECRET:-$(rand 48)}
    GN_VOICE_SYNC_SECRET=${GN_VOICE_SYNC_SECRET:-$(rand 48)}
    while [ "$GN_VOICE_SYNC_SECRET" = "$GN_VOICE_AUTH_SECRET" ]; do GN_VOICE_SYNC_SECRET=$(rand 48); done
    MUMBLE_ICE_SECRET=${MUMBLE_ICE_SECRET:-$(rand 48)}
    MUMBLE_LOCK_PASS=${MUMBLE_LOCK_PASS:-$(rand 40)}
}
voice_secrets_ensure() {   # bei „update“: fehlende Voice-Schlüssel erzeugen und speichern (vorhandene bleiben unverändert)
    if [ -n "${GN_VOICE_AUTH_SECRET:-}" ] && [ -n "${GN_VOICE_SYNC_SECRET:-}" ] && [ "$GN_VOICE_AUTH_SECRET" != "$GN_VOICE_SYNC_SECRET" ] \
        && [ -n "${MUMBLE_ICE_SECRET:-}" ] && [ -n "${MUMBLE_LOCK_PASS:-}" ]; then return 0; fi
    voice_secrets_gen
    save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
    ok "Voice-Schlüssel erzeugt (in $SECRETS, nur root lesbar)"
}
