# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mailcow: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Mailcow (optional – „ghostnode mailcow install“, ersetzt in Stufen den eigenen Mail-Stack): mailcow-dockerized (GPL-3.0), offizielles
# Git-Repository, fest mit Tag UND vollem Commit (Stand 2026-12-20; neueste stabile 2026-12a, Sicherheitsversion GHSA-84cv-59h8-6554, GHSA-73v2-g9fm-rj8j). Die Abbilder legt docker-compose.yml dieses
# Commits fest. Neue Version: Tag aus „git ls-remote --tags https://github.com/mailcow/mailcow-dockerized“ (Form JJJJ-MM[x], kein nightly),
# Release-Hinweise lesen (neue Zeilen in mailcow.conf, Mindest-Docker), Commit des Tags hier eintragen, dann „ghostnode update“
# (Backup vorher). Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
MCOW_VERSION=2026-12a
MCOW_COMMIT=2dbcac6c142f57ee4f2e1ebb7f8fade0b1900be4

# >>> gn-mailcow (9.6: Mailcow statt eigenem Mail-Stack – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mailcow_root_test.sh)
# ---------------------------------------------------------------- Mailcow (optional, ersetzt Postfix/Dovecot/rspamd/Roundcube in Stufen)
# Eigene Umsetzung. Studiert (nur zur Orientierung, nichts übernommen): mailcow-dockerized $MCOW_VERSION (GPL-3.0, github.com/mailcow/
# mailcow-dockerized) – docs.mailcow.email (Installation, „Reverse Proxy“, „IP bindings“, „Disable IPv6“, API, Identity Provider, Backup),
# generate_config.sh (Namen der Einstellungen in mailcow.conf), docker-compose.yml (Ports, Netz, Volumes), data/web/json_api.php (Form der
# API-Aufrufe), Dovecot-Doku (doveadm import, Master-Benutzer). Mailcow selbst wird unverändert als eigenständiges Programm aus dem
# offiziellen Git-Repository geholt (fester Tag + Commit, MCOW_* oben) – in dieses Repository wird nichts davon kopiert.
#   Befehl      ghostnode mailcow [status|install|update|import|sync|umschalten|zurueck|logs|remove]
#   Stufen      1 install     Mailcow läuft NEBEN dem bisherigen Stack: Weboberfläche 127.0.0.1:18097 (hinter unserem nginx),
#                             Mail-Ports nur 127.0.0.1:10025/10465/10587/10993/10995/14190 – von außen ändert sich nichts.
#               2 import      Domains, Postfächer (aus den Webseiten-Konten), Aliasse, vorhandener DKIM-Schlüssel (DNS bleibt gültig),
#                             alte Mails (Maildir /var/vmail/u<ID> + Postfach der Webseite) – beliebig oft wiederholbar.
#               3 umschalten  braucht ein frisches „ghostnode backup“; hält Postfix/Dovecot/rspamd/Roundcube an (nichts wird gelöscht
#                             oder deinstalliert) und gibt Mailcow die Ports 25/465/587/993/995/4190.
#               4 zurueck     gibt die Ports zurück und startet den alten Stack wieder. Mailcow läuft parallel weiter.
#   Profilbilder    ghostnode mailcow avatar [an|aus|status] (Standard: an): SOGo zeigt die GhostNode-Profilbilder der Postfach-Konten (Gravatar-Adresse im
#                   SOGo-JavaScript → /gn-avatar/ → avatar-mail.php der Webseite; gravatar.com wird nie angefragt), siehe mcow_nginx_text/mcow_avatar_files.
#   GhostNode-Look  ghostnode mailcow theme [an|aus|status] (Standard: an; install/update setzen ihn von selbst): SOGo über die von Mailcow
#               dafür vorgesehene Datei data/conf/sogo/custom-theme.js (server/mailcow-theme/, docs.mailcow.email → SOGo „Themes“), die
#               Oberfläche (Anmeldung/Verwaltung) als Theme-Ordner data/web/css/themes/ghostnode/ (theme.css + dark.css), gewählt über
#               die Mailcow-API (edit/ui_theme = „System → Konfiguration → Anpassen“). Beides liegt außerhalb der Git-Dateien von Mailcow.
#   Netz        Mailcows nginx nur an 127.0.0.1; unser nginx ist der einzige Weg nach außen (mail.<domain>, unsere Zertifikate,
#               SKIP_LETS_ENCRYPT=y, Kopie nach data/assets/ssl + eigener Verlängerungs-Hook). Mail-Ports nach dem Umschalten nur
#               über IPv4 (0.0.0.0): mit IPv6 sähe Postfix im Container die Adresse des Docker-Netzes und würde ihr vertrauen
#               (offenes Relay, siehe Mailcow-Doku „Disable IPv6“) – deshalb ENABLE_IPV6=false UND keine IPv6-Bindung.
#   Geheimnisse /etc/ghostnode/mailcow.env (0640 root:Web-Benutzer): API-Schlüssel, Dovecot-Master-Passwort, no-reply-Passwort – einmal
#               erzeugt, nie überschrieben, nie auf dem Bildschirm, nie in Befehlszeilen (curl liest Kopfzeilen aus einer 0600-Datei,
#               JSON kommt über stdin). Mailcows eigene Datenbank-Passwörter stehen nur in /opt/ghostnode/mailcow/mailcow.conf (0600 root).
#   Firewall    die Mail-Ports bleiben System-Ports (ghostnode firewall kann sie weder öffnen noch schließen); weil Docker an ufw vorbei
#               veröffentlicht, stehen sie nach dem Umschalten zusätzlich in docker-ports.conf (Kette DOCKER-USER, ghostnode-docker-fw).
MCOW_REPO=${MCOW_REPO:-https://github.com/mailcow/mailcow-dockerized}
MCOW_DIR=/opt/ghostnode/mailcow
MCOW_CONF=$CONF_DIR/mailcow.conf                  # Stand der Rolle – ohne Geheimnisse
MCOW_ENV=$CONF_DIR/mailcow.env                    # Geheimnisse + Schalter für die Webseite (0640 root:$APP_USER)
MCOW_ADMIN_FILE=$CONF_DIR/mailcow-admin.txt          # erstes Admin-Passwort der Mailcow-Oberfläche (0600 root) – nie auf dem Bildschirm
MCOW_PREV=$CONF_DIR/mailcow-vorher.env            # Mail-Einstellungen von Panel/Mastodon vor dem Umschalten (0600 root) – für „zurueck“
MCOW_LOG=/var/log/ghostnode-mailcow.log
MCOW_UNIT=ghostnode-mailcow
MCOW_UNIT_DIR=/etc/systemd/system
MCOW_NGINX_DIR=/etc/nginx
MCOW_SITE=ghostnode-mailcow.conf
MCOW_HTTP_PORT=18097                              # nur 127.0.0.1 – Weboberfläche + API hinter unserem nginx
MCOW_HTTPS_PORT=18098                             # nur 127.0.0.1 – ungenutzt (TLS macht unser nginx), muss aber einen freien Port haben
MCOW_NET=mailcowdockerized_mailcow-network        # Docker-Netz von Mailcow (COMPOSE_PROJECT_NAME=mailcowdockerized)
MCOW_NET_PREFIX=172.22.1                          # IPV4_NETWORK in mailcow.conf; Gateway .1, Postfix .253
MCOW_LIVE_PORTS=(25 465 587 993 995 4190)         # gehören nach dem Umschalten Mailcow (TCP)
MCOW_OLD_UNITS=(postfix dovecot rspamd clamav-daemon)
MCOW_VMAIL_OLD=${MP_VMAIL_DIR:-/var/vmail}        # Maildirs des bisherigen Dovecot (u<ID>/Maildir) – werden nur gelesen
MCOW_IMPORT_DIR=/var/lib/ghostnode/mailcow-import # Mails aus der Datenbank der Webseite als Maildir (Zwischenablage für doveadm import)
MCOW_BACKUP_DIR=/var/backups/ghostnode
MCOW_BACKUP_BIN=/usr/local/sbin/ghostnode-backup
MCOW_BACKUP_MAX_AGE=21600                         # „umschalten“ verlangt ein Backup, das höchstens 6 Stunden alt ist
MCOW_MSMTPRC=/etc/msmtprc
MCOW_CERT_HOOK=/etc/letsencrypt/renewal-hooks/deploy/ghostnode-mailcow.sh
MCOW_LE_DIR=/etc/letsencrypt/live
MCOW_CRON=/etc/cron.d/ghostnode-mailcow
MCOW_MIN_RAM_MB=5900                              # Mailcow mit ClamAV, SOGo und Volltextsuche braucht ≥ 6 GB
MCOW_CONF_VARS=(MCOW_HOST MCOW_DOMAIN MCOW_INSTALLED MCOW_STAGE MCOW_OIDC MCOW_IMPORTED MCOW_SWITCHED MCOW_WAS_ACTIVE MCOW_WAS_SITES MCOW_UFW_ADDED MCOW_VMAIL_BACKUP MCOW_BACKUP_TIMEOUT MCOW_OIDC_BASE MCOW_THEME MCOW_THEME_UI MCOW_AVATAR)
MCOW_ENV_VARS=(MCOW_API_URL MCOW_API_KEY MCOW_HOST MCOW_LIVE MCOW_IMAP MCOW_SMTP MCOW_MASTER_USER MCOW_MASTER_PASS MCOW_NOREPLY_PASS)

mcow_installed() { [ -f "$MCOW_CONF" ]; }
mcow_live() { [ -f "$MCOW_CONF" ] && grep -qx "MCOW_STAGE='live'" "$MCOW_CONF"; }
mcow_load() {
    # shellcheck source=/dev/null
    if [ -f "$MCOW_CONF" ] && conf_source_ok "$MCOW_CONF"; then . "$MCOW_CONF"; fi
    MCOW_DOMAIN=${MCOW_DOMAIN:-$(pf_mail_domain)}; MCOW_HOST=${MCOW_HOST:-mail.$MCOW_DOMAIN}; MCOW_STAGE=${MCOW_STAGE:-parallel}
    MCOW_OIDC=${MCOW_OIDC:-0}; MCOW_IMPORTED=${MCOW_IMPORTED:-0}; MCOW_SWITCHED=${MCOW_SWITCHED:-0}; MCOW_VMAIL_BACKUP=${MCOW_VMAIL_BACKUP:-1}
    MCOW_THEME=${MCOW_THEME:-an}; MCOW_THEME_UI=${MCOW_THEME_UI:-0}; MCOW_AVATAR=${MCOW_AVATAR:-an}
    MCOW_WAS_ACTIVE=${MCOW_WAS_ACTIVE:-}; MCOW_WAS_SITES=${MCOW_WAS_SITES:-}; MCOW_UFW_ADDED=${MCOW_UFW_ADDED:-}
    return 0
}
mcow_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MCOW_CONF" "${MCOW_CONF_VARS[@]}"; chmod 640 "$MCOW_CONF"; }
mcow_dc() {   # 9.6: ohne unsere exportierten Variablen – sonst überschreiben z. B. SMTP_PORT/SMTP_HOST aus secrets.env Mailcows .env (Port 25 doppelt belegt)
    ( cd "$MCOW_DIR" || exit 1
      local v; for v in $(sed -n 's/^\([A-Z][A-Z0-9_]*\)=.*/\1/p' mailcow.conf 2>/dev/null); do unset "$v" 2>/dev/null || true; done   # Mailcows .env gilt, nicht unsere Umgebung
      docker compose "$@" )
}
mcow_run_log() { "$@" >>"$MCOW_LOG" 2>&1; }
mcow_host_ok() { [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ] && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]; }
mcow_pins_ok() {   # fester Tag (JJJJ-MM[x]) UND voller Commit – sonst (z. B. „TODO“) wird nichts installiert
    [[ "${MCOW_VERSION:-}" =~ ^20[0-9]{2}-[0-9]{2}[a-z]?$ ]] && [[ "${MCOW_COMMIT:-}" =~ ^[0-9a-f]{40}$ ]] && [[ "$MCOW_REPO" == https://github.com/mailcow/mailcow-dockerized ]]
}

# ---- Geheimnisse (mailcow.env): einmal erzeugt, danach nie verändert; nur MCOW_LIVE/MCOW_IMAP/MCOW_SMTP folgen der Stufe
mcow_env_get() { [ -f "$MCOW_ENV" ] || return 0; sed -n "s/^$1='\\([^']*\\)'\$/\\1/p" "$MCOW_ENV" | head -1; }
mcow_env_write() {   # mcow_env_write parallel|live – fehlende Geheimnisse erzeugen, Schalter für die Webseite setzen (atomar, 0640 root:Web-Benutzer)
    local stage=${1:-parallel}
    local MCOW_API_KEY MCOW_MASTER_USER MCOW_MASTER_PASS MCOW_NOREPLY_PASS MCOW_API_URL MCOW_LIVE MCOW_IMAP MCOW_SMTP
    MCOW_API_KEY=$(mcow_env_get MCOW_API_KEY); MCOW_MASTER_USER=$(mcow_env_get MCOW_MASTER_USER)
    MCOW_MASTER_PASS=$(mcow_env_get MCOW_MASTER_PASS); MCOW_NOREPLY_PASS=$(mcow_env_get MCOW_NOREPLY_PASS)
    [[ "$MCOW_API_KEY" =~ ^[A-Za-z0-9-]{24,128}$ ]] || MCOW_API_KEY="gn-$(rand 44)"
    [[ "$MCOW_MASTER_USER" =~ ^[a-z0-9]{6,40}$ ]] || MCOW_MASTER_USER="gnm$(rand 14 | tr 'A-Z' 'a-z')"
    [[ "$MCOW_MASTER_PASS" =~ ^[A-Za-z0-9]{24,128}$ ]] || MCOW_MASTER_PASS=$(rand 48)
    [[ "$MCOW_NOREPLY_PASS" =~ ^[A-Za-z0-9]{24,128}$ ]] || MCOW_NOREPLY_PASS=$(rand 48)
    MCOW_API_URL="http://127.0.0.1:$MCOW_HTTP_PORT"
    if [ "$stage" = live ]; then MCOW_LIVE=1; MCOW_IMAP=127.0.0.1:993; MCOW_SMTP=127.0.0.1:587
    else MCOW_LIVE=0; MCOW_IMAP=127.0.0.1:10993; MCOW_SMTP=127.0.0.1:10587; fi
    install -d -m 0750 "$CONF_DIR"
    save_kv "$MCOW_ENV" "${MCOW_ENV_VARS[@]}"
    chown root:"$APP_USER" "$MCOW_ENV" 2>/dev/null || true; chmod 640 "$MCOW_ENV"
}

# ---- mailcow.conf (gehört Mailcow; wir legen sie einmal an und pflegen danach nur „unsere“ Zeilen)
mcow_conf_get() { [ -f "$MCOW_DIR/mailcow.conf" ] || return 0; sed -n "s/^$1=//p" "$MCOW_DIR/mailcow.conf" | head -1; }
mcow_conf_put() {   # mcow_conf_put SCHLÜSSEL (Wert in GN_V – nie als Argument) → 0 geändert, 1 unverändert
    local f=$MCOW_DIR/mailcow.conf tmp
    case "$GN_V" in *$'\n'*|*"'"*|*'"'*|*' '*|*'$'*) die "Ungültiger Wert für $1 in mailcow.conf." ;; esac
    [ "$(grep -m1 "^$1=" "$f" 2>/dev/null || true)" = "$1=$GN_V" ] && return 1
    tmp=$(umask 077; mktemp "$f.XXXXXX")
    GN_K=$1 awk 'BEGIN{k=ENVIRON["GN_K"]"="; l=k ENVIRON["GN_V"]} index($0,k)==1 {if(!d) print l; d=1; next} {print} END{if(!d) print l}' "$f" > "$tmp"
    chmod 600 "$tmp"; mv -f "$tmp" "$f"
}
mcow_conf_new() {   # erste mailcow.conf: Zufallspasswörter für Mailcows eigene Datenbank/Redis (bleiben nur dort), Rest setzt mcow_conf_apply
    local f=$MCOW_DIR/mailcow.conf
    [ -s "$f" ] && return 0
    ( umask 077; printf '%s\n' "# erzeugt von ghostnode-root.sh – Einstellungen für Mailcow $MCOW_VERSION (Datei gehört Mailcow; unsere Zeilen pflegt „ghostnode mailcow install“)." \
        "# Nur root. Passwörter hier NIE ändern (Datenverlust)." \
        "MAILCOW_PASS_SCHEME=BLF-CRYPT" "DBNAME=mailcow" "DBUSER=mailcow" "DBPASS=$(rand 32)" "DBROOT=$(rand 32)" "REDISPASS=$(rand 32)" \
        "SOGO_URL_ENCRYPTION_KEY=$(rand 16)" "COMPOSE_PROJECT_NAME=mailcowdockerized" "DOVEADM_PORT=127.0.0.1:19991" "SQL_PORT=127.0.0.1:13306" "REDIS_PORT=127.0.0.1:7654" \
        "NGINX_MAX_BODY_SIZE=128m" "ACL_ANYONE=disallow" "MAILDIR_GC_TIME=7200" "MAILDIR_SUB=Maildir" "SOGO_EXPIRE_SESSION=480" "LOG_LINES=9999" \
        "ADDITIONAL_SAN=" "AUTODISCOVER_SAN=n" "SKIP_IP_CHECK=y" "SKIP_HTTP_VERIFICATION=y" "SKIP_UNBOUND_HEALTHCHECK=n" "SKIP_OLEFY=n" "SKIP_SOGO=n" "SKIP_FTS=n" \
        "FTS_HEAP=128" "FTS_PROCS=1" "ALLOW_ADMIN_EMAIL_LOGIN=n" "USE_WATCHDOG=y" "WATCHDOG_NOTIFY_BAN=n" "WATCHDOG_NOTIFY_START=n" "WATCHDOG_EXTERNAL_CHECKS=n" \
        "WATCHDOG_VERBOSE=n" "IPV6_NETWORK=fd4d:6169:6c63:6f77::/64" "WEBAUTHN_ONLY_TRUSTED_VENDORS=n" "SPAMHAUS_DQS_KEY=" "DISABLE_NETFILTER_ISOLATION_RULE=n" > "$f" )
    chmod 600 "$f"
}
mcow_port_lines() {   # mcow_port_lines parallel|live → „SCHLÜSSEL WERT“ je Zeile (Bindungen der Mail-Ports)
    if [ "${1:-parallel}" = live ]; then
        printf '%s\n' "SMTP_PORT 0.0.0.0:25" "SMTPS_PORT 0.0.0.0:465" "SUBMISSION_PORT 0.0.0.0:587" "IMAPS_PORT 0.0.0.0:993" "POPS_PORT 0.0.0.0:995" "SIEVE_PORT 0.0.0.0:4190"
    else
        printf '%s\n' "SMTP_PORT 127.0.0.1:10025" "SMTPS_PORT 127.0.0.1:10465" "SUBMISSION_PORT 127.0.0.1:10587" "IMAPS_PORT 127.0.0.1:10993" "POPS_PORT 127.0.0.1:10995" "SIEVE_PORT 127.0.0.1:14190"
    fi
    printf '%s\n' "IMAP_PORT 127.0.0.1:10143" "POP_PORT 127.0.0.1:10110"   # unverschlüsselte Ports nie öffentlich
}
mcow_conf_apply() {   # mcow_conf_apply parallel|live → unsere Zeilen in mailcow.conf (→ 0, wenn sich etwas geändert hat)
    local stage=${1:-parallel} ch=1 k v mem clam=y
    mcow_conf_new
    ln -sfn mailcow.conf "$MCOW_DIR/.env"
    mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MCOW_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    [ "${mem:-0}" -ge 7600 ] && clam=n   # ClamAV braucht allein ~1,5 GB – erst ab 8 GB eingeschaltet (nur beim ersten Anlegen gesetzt)
    [ -n "$(mcow_conf_get SKIP_CLAMD)" ] || { GN_V=$clam mcow_conf_put SKIP_CLAMD && ch=0; }
    while read -r k v; do
        [ -n "$k" ] || continue
        GN_V=$v mcow_conf_put "$k" && ch=0
    done <<EOF
MAILCOW_HOSTNAME $MCOW_HOST
TZ ${TZ_NAME:-Europe/Berlin}
HTTP_BIND 127.0.0.1
HTTP_PORT $MCOW_HTTP_PORT
HTTPS_BIND 127.0.0.1
HTTPS_PORT $MCOW_HTTPS_PORT
HTTP_REDIRECT n
SKIP_LETS_ENCRYPT y
ENABLE_SSL_SNI n
ENABLE_IPV6 false
IPV4_NETWORK $MCOW_NET_PREFIX
API_ALLOW_FROM $MCOW_NET_PREFIX.1,127.0.0.1
$(mcow_port_lines "$stage")
EOF
    GN_V=$(mcow_env_get MCOW_API_KEY) mcow_conf_put API_KEY && ch=0
    GN_V=$(mcow_env_get MCOW_MASTER_USER) mcow_conf_put DOVECOT_MASTER_USER && ch=0
    GN_V=$(mcow_env_get MCOW_MASTER_PASS) mcow_conf_put DOVECOT_MASTER_PASS && ch=0
    return $ch
}
mcow_override_text() {   # docker-compose.override.yml (von Mailcow vorgesehen): alte Maildirs + Zwischenablage nur lesbar für „doveadm import“
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mailcow) – nicht von Hand ändern
services:
  dovecot-mailcow:
    volumes:
      - $MCOW_IMPORT_DIR:/ghostnode-import/web:ro
$( [ -d "$MCOW_VMAIL_OLD" ] && echo "      - $MCOW_VMAIL_OLD:/ghostnode-import/vmail:ro" )
EOF
}

# ---- GhostNode-Look (SOGo + Mailcow-Oberfläche). Eigene Umsetzung; Quellen siehe server/mailcow-theme/*. Nichts davon fasst Daten an.
MCOW_THEME_MARK=ghostnode-mailcow-theme
MCOW_THEME_CHANGED=0; MCOW_THEME_READY=0   # READY = Dateien des Looks liegen (nur dann wählt mcow_theme_live das Theme der Oberfläche)
mcow_theme_src() { echo "${MCOW_THEME_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/mailcow-theme}"; }
mcow_theme_put() {   # mcow_theme_put QUELLE ZIEL → 0 geschrieben, 1 unverändert, 2 Fehler (atomar: Temp-Datei + mv)
    if [ -f "$2" ] && cmp -s "$1" "$2"; then return 1; fi
    install -d -m 0755 "$(dirname "$2")" && cp "$1" "$2.gn-tmp" && chmod 644 "$2.gn-tmp" && mv -f "$2.gn-tmp" "$2" || { rm -f "$2.gn-tmp"; return 2; }
    return 0
}
mcow_theme_files() {   # mcow_theme_files an|aus – nur Dateien (vor „up“); setzt MCOW_THEME_CHANGED=1, wenn die SOGo-Datei neu ist
    local mode=${1:-an} src js bak ui rc=0
    src=$(mcow_theme_src); js=$MCOW_DIR/data/conf/sogo/custom-theme.js; bak=$js.vor-ghostnode; ui=$MCOW_DIR/data/web/css/themes/ghostnode
    MCOW_THEME_CHANGED=0; MCOW_THEME_READY=0
    if [ "$mode" = an ]; then
        if ! [ -s "$src/custom-theme.js" ] || ! [ -s "$src/theme.css" ] || ! [ -s "$src/theme.json" ]; then warn "GhostNode-Look für Mailcow fehlt ($src) – übersprungen."; return 1; fi
        if [ -f "$js" ] && ! grep -q "$MCOW_THEME_MARK" "$js" && [ ! -e "$bak" ]; then cp -a "$js" "$bak" && ok "Vorhandene SOGo-Datei gesichert: $bak"; fi
        mcow_theme_put "$src/custom-theme.js" "$js" || rc=$?
        case $rc in 0) MCOW_THEME_CHANGED=1 ;; 1) ;; *) warn "SOGo-Look nicht geschrieben ($js)."; return 1 ;; esac
        mcow_theme_put "$src/theme.css" "$ui/theme.css" || [ $? = 1 ] || { warn "Mailcow-Look nicht geschrieben ($ui)."; return 1; }
        mcow_theme_put "$src/theme.css" "$ui/dark.css" || [ $? = 1 ] || { warn "Mailcow-Look (dunkel) nicht geschrieben ($ui)."; return 1; }
        mcow_theme_put "$src/theme.json" "$ui/theme.json" || [ $? = 1 ] || return 1
        MCOW_THEME_READY=1
    else
        if [ -f "$bak" ]; then
            if ! cmp -s "$bak" "$js"; then mv -f "$bak" "$js"; MCOW_THEME_CHANGED=1; else rm -f "$bak"; fi
        elif [ -f "$js" ] && grep -q "$MCOW_THEME_MARK" "$js"; then
            printf '/* SOGo-Vorgabe – GhostNode-Look aus (ghostnode mailcow theme an schaltet ihn wieder ein) */\n' > "$js.gn-tmp" && mv -f "$js.gn-tmp" "$js"; MCOW_THEME_CHANGED=1   # leer = Mailcow-Vorgabe; die Datei muss bleiben (der Compose-Mount würde sonst einen Ordner anlegen)
        fi
        [ -n "$MCOW_DIR" ] && rm -rf "$MCOW_DIR/data/web/css/themes/ghostnode"
    fi
    return 0
}
mcow_theme_live() {   # mcow_theme_live FRISCH – nach „up“ und bereiter API: SOGo neu starten (nur bei geänderter Datei), Oberfläche wählen/abwählen
    local fresh=${1:-0} body
    if [ "$MCOW_THEME_CHANGED" = 1 ] && [ "$fresh" != 1 ]; then
        mcow_run_log mcow_dc restart sogo-mailcow && ok "SOGo neu gestartet (Look/Profilbilder geändert; Browser-Cache leeren)" || warn "SOGo nicht neu gestartet – Protokoll: $MCOW_LOG"
    fi
    MCOW_THEME_CHANGED=0
    if [ "$MCOW_THEME" = an ] && [ "$MCOW_THEME_READY" = 1 ] && [ "${MCOW_THEME_UI:-0}" != 1 ]; then
        body='{"items":["ghostnode"],"attr":{"ui_theme":"ghostnode"}}'
        if printf '%s' "$body" | mcow_api POST edit/ui_theme | mcow_api_ok; then MCOW_THEME_UI=1; mcow_save; ok "Mailcow-Oberfläche: Theme „ghostnode“ gewählt"
        else warn "Theme der Mailcow-Oberfläche nicht gewählt (Verwaltung → System → Konfiguration → Anpassen → „GhostNode“) – SOGo-Look gilt trotzdem."; fi
    elif [ "$MCOW_THEME" != an ] && [ "${MCOW_THEME_UI:-0}" = 1 ]; then
        body='{"items":["ghostnode"],"attr":{"ui_theme":""}}'
        if printf '%s' "$body" | mcow_api POST edit/ui_theme | mcow_api_ok; then MCOW_THEME_UI=0; mcow_save; ok "Mailcow-Oberfläche: Vorgabe-Theme"
        else warn "Theme der Mailcow-Oberfläche nicht zurückgesetzt – Verwaltung → System → Konfiguration → Anpassen."; fi
    fi
    return 0
}
mcow_theme_cmd() {   # ghostnode mailcow theme [an|aus|status]
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    case "${1:-status}" in
        status|"") echo "  GhostNode-Look für Mailcow/SOGo: $MCOW_THEME (Oberfläche gewählt: $([ "$MCOW_THEME_UI" = 1 ] && echo ja || echo nein))" ;;
        an|aus) MCOW_THEME=$1; mcow_save
            mcow_theme_files "$MCOW_THEME" || return 1
            mcow_theme_live 0
            [ "$MCOW_THEME" = an ] && ok "GhostNode-Look an" || ok "GhostNode-Look aus – SOGo/Mailcow zeigen die Vorgabe" ;;
        *) die "Aufruf: ghostnode mailcow theme [an|aus|status]" ;;
    esac
}

# ---- Profilbilder im Webmail: SOGo muss Gravatar „anhaben“ (Vorgabe in SoObjects/SOGo/SOGoDefaults.plist: SOGoGravatarEnabled = NO). Mailcow kennt dafür
#      keine Zusatzdatei (bootstrap-sogo.sh liest nur data/conf/sogo/sogo.conf) – wir setzen eine markierte Zeile; vor einem Tag-Wechsel wird die Datei
#      zurückgesetzt (mcow_fetch), danach neu gesetzt. Eigene Umsetzung; studiert: Alinto/sogo (Gravatar.service.js, sgAvatarImage.directive.js).
MCOW_AVATAR_MARK=ghostnode-mailcow-avatar
mcow_avatar_files() {   # mcow_avatar_files an|aus → setzt MCOW_THEME_CHANGED=1, wenn sich sogo.conf geändert hat (dann startet mcow_theme_live SOGo neu)
    local mode=${1:-an} f=$MCOW_DIR/data/conf/sogo/sogo.conf tmp
    [ -f "$f" ] || return 0
    tmp=$f.gn-tmp
    if [ "$mode" = an ]; then
        grep -q "$MCOW_AVATAR_MARK" "$f" && return 0
        if grep -Eq '^[[:space:]]*SOGoGravatarEnabled[[:space:]]*=' "$f"; then warn "SOGo-Profilbilder: sogo.conf setzt SOGoGravatarEnabled schon selbst – nicht angefasst."; return 0; fi
        if ! grep -Eq '^[[:space:]]*SOGoMailAuxiliaryUserAccountsEnabled' "$f"; then warn "SOGo-Profilbilder: Ankerzeile in sogo.conf nicht gefunden (neue Mailcow-Version?) – bitte prüfen."; return 1; fi
        cp -a "$f" "$tmp" && awk -v m="$MCOW_AVATAR_MARK" '{ print } /^[[:space:]]*SOGoMailAuxiliaryUserAccountsEnabled/ && !d { print "    // " m " – Profilbilder von GhostNode statt gravatar.com (nginx tauscht die Adresse)"; print "    SOGoGravatarEnabled = YES;"; d = 1 }' "$f" > "$tmp" \
            && mv -f "$tmp" "$f" || { rm -f "$tmp"; warn "SOGo-Profilbilder: sogo.conf nicht geschrieben."; return 1; }
        MCOW_THEME_CHANGED=1; ok "SOGo: Profilbilder von GhostNode eingeschaltet (sogo.conf)"
    elif grep -q "$MCOW_AVATAR_MARK" "$f"; then
        cp -a "$f" "$tmp" && sed "/$MCOW_AVATAR_MARK/,+1d" "$f" > "$tmp" && mv -f "$tmp" "$f" || { rm -f "$tmp"; warn "SOGo-Profilbilder: sogo.conf nicht zurückgesetzt."; return 1; }
        MCOW_THEME_CHANGED=1; ok "SOGo: Profilbilder von GhostNode ausgeschaltet (sogo.conf wie bei Mailcow)"
    fi
    return 0
}
mcow_avatar_cmd() {   # ghostnode mailcow avatar [an|aus|status]
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    case "${1:-status}" in
        status|"") echo "  Profilbilder im Webmail (SOGo): $MCOW_AVATAR (sogo.conf: $(grep -q "$MCOW_AVATAR_MARK" "$MCOW_DIR/data/conf/sogo/sogo.conf" 2>/dev/null && echo gesetzt || echo 'nicht gesetzt'))" ;;
        an|aus) MCOW_AVATAR=$1; mcow_save
            mcow_avatar_files "$MCOW_AVATAR" || return 1
            ( mcow_nginx ) || true
            mcow_theme_live 0
            [ "$MCOW_AVATAR" = an ] && ok "Profilbilder im Webmail an (Browser-Cache leeren)" || ok "Profilbilder im Webmail aus – SOGo zeigt wieder die Vorgabe" ;;
        *) die "Aufruf: ghostnode mailcow avatar [an|aus|status]" ;;
    esac
}

# ---- Quelle: offizielles Git-Repository, fester Tag, Commit geprüft (fail closed)
mcow_fetch() {
    local head
    install -d -m 0755 "$(dirname "$MCOW_DIR")"   # gemeinsamer Ordner: andere Dienste (eigene Benutzer) starten von hier – geschützt ist nur $MCOW_DIR
    if [ ! -d "$MCOW_DIR/.git" ]; then
        [ -e "$MCOW_DIR" ] && [ -n "$(ls -A "$MCOW_DIR" 2>/dev/null)" ] && die "$MCOW_DIR existiert, ist aber kein Mailcow-Checkout – bitte prüfen (nichts verändert)."
        mcow_run_log git clone --quiet --no-checkout "$MCOW_REPO" "$MCOW_DIR" || die "Mailcow nicht ladbar ($MCOW_REPO) – Protokoll: $MCOW_LOG"
    else
        [ "$(git -C "$MCOW_DIR" config --get remote.origin.url 2>/dev/null)" = "$MCOW_REPO" ] || die "$MCOW_DIR zeigt auf eine andere Quelle als $MCOW_REPO – nichts verändert."
        if [ "$(git -C "$MCOW_DIR" rev-parse HEAD 2>/dev/null || true)" != "$MCOW_COMMIT" ]; then
            mcow_run_log git -C "$MCOW_DIR" fetch --quiet --tags origin || die "Mailcow-Update nicht ladbar – Protokoll: $MCOW_LOG"
            # unsere SOGo-Datei zurück auf den Stand des Checkouts, damit der Wechsel nicht an einer „eigenen Änderung“ scheitert (der Look wird danach neu gesetzt)
            if grep -q "$MCOW_THEME_MARK\|SOGo-Vorgabe – GhostNode-Look aus" "$MCOW_DIR/data/conf/sogo/custom-theme.js" 2>/dev/null; then git -C "$MCOW_DIR" checkout --quiet -- data/conf/sogo/custom-theme.js 2>/dev/null || true; fi
            if grep -q "$MCOW_AVATAR_MARK" "$MCOW_DIR/data/conf/sogo/sogo.conf" 2>/dev/null; then git -C "$MCOW_DIR" checkout --quiet -- data/conf/sogo/sogo.conf 2>/dev/null || true; fi   # dito: markierte Zeile für die Profilbilder
        fi
    fi
    head=$(git -C "$MCOW_DIR" rev-parse "refs/tags/$MCOW_VERSION^{commit}" 2>/dev/null || true)
    [ "$head" = "$MCOW_COMMIT" ] || die "Mailcow-Tag $MCOW_VERSION zeigt auf ${head:-nichts} statt auf den eingetragenen Commit $MCOW_COMMIT – nichts installiert."
    if [ "$(git -C "$MCOW_DIR" rev-parse HEAD 2>/dev/null || true)" != "$MCOW_COMMIT" ] || [ ! -f "$MCOW_DIR/docker-compose.yml" ]; then
        mcow_run_log git -C "$MCOW_DIR" checkout --quiet --detach "$MCOW_COMMIT" || die "Mailcow $MCOW_VERSION ließ sich nicht auschecken (eigene Änderungen in $MCOW_DIR?) – Protokoll: $MCOW_LOG"
    fi
    [ "$(git -C "$MCOW_DIR" rev-parse HEAD)" = "$MCOW_COMMIT" ] && [ -f "$MCOW_DIR/docker-compose.yml" ] || die "Mailcow-Checkout stimmt nicht mit $MCOW_COMMIT überein."
    chmod 750 "$MCOW_DIR"
    ok "Mailcow $MCOW_VERSION (Commit ${MCOW_COMMIT:0:12}, geprüft) in $MCOW_DIR"
}

# ---- Zertifikat: unseres (Let's Encrypt über unser nginx) → Kopie für Postfix/Dovecot/nginx in den Containern
mcow_cert_names() { openssl x509 -in "$1" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2; }
mcow_cert_src() {   # → Ordner mit fullchain.pem + privkey.pem, dessen Zertifikat mail.<domain> enthält (eigenes vor dem gemeinsamen); sonst Rückgabe 1
    local d
    for d in "$MCOW_LE_DIR/$MCOW_HOST" "$MCOW_LE_DIR/ghostnode"; do
        if [ -s "$d/fullchain.pem" ] && [ -s "$d/privkey.pem" ] && mcow_cert_names "$d/fullchain.pem" | grep -x "$MCOW_HOST" >/dev/null; then echo "$d"; return 0; fi
    done
    return 1
}
mcow_cert_get() {   # eigenes Zertifikat nur, wenn mail.<domain> in keinem vorhandenen steht (Webroot wie bei Mastodon)
    mcow_cert_src >/dev/null && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $MCOW_HOST – später: ghostnode mailcow install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $MCOW_HOST."; return 0; }
    dns_ok "$MCOW_HOST" || { warn "$MCOW_HOST zeigt (noch) nicht auf diesen Server – DNS-Eintrag (A) anlegen, dann: ghostnode mailcow install"; return 0; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local names=(-d "$MCOW_HOST") n out
    for n in "autoconfig.$MCOW_DOMAIN" "autodiscover.$MCOW_DOMAIN"; do dns_ok "$n" && names+=(-d "$n"); done
    out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$MCOW_HOST" "${names[@]}" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $MCOW_HOST nicht erhalten – Port 80 offen? Später: ghostnode mailcow install"; return 0; }
    ok "Zertifikat für $MCOW_HOST (Verlängerung automatisch)"
}
mcow_cert_hook_text() {   # Verlängerungs-Hook (wie tls_deploy_hook): Kopie erneuern, betroffene Container neu starten
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode mailcow) – Zertifikat für Mailcow bereitstellen (Postfix, Dovecot, nginx im Container)
D=$MCOW_DIR
[ -f "\$D/mailcow.conf" ] || exit 0
for L in $MCOW_LE_DIR/$MCOW_HOST $MCOW_LE_DIR/ghostnode; do
    if [ -s "\$L/fullchain.pem" ] && [ -s "\$L/privkey.pem" ] && openssl x509 -in "\$L/fullchain.pem" -noout -text 2>/dev/null | grep "DNS:$MCOW_HOST\\b" >/dev/null; then
        install -d -m 0755 "\$D/data/assets/ssl"
        cmp -s "\$L/fullchain.pem" "\$D/data/assets/ssl/cert.pem" && cmp -s "\$L/privkey.pem" "\$D/data/assets/ssl/key.pem" && exit 0
        install -m 0644 "\$L/fullchain.pem" "\$D/data/assets/ssl/cert.pem.neu" && install -m 0600 "\$L/privkey.pem" "\$D/data/assets/ssl/key.pem.neu" || exit 1
        mv -f "\$D/data/assets/ssl/cert.pem.neu" "\$D/data/assets/ssl/cert.pem"; mv -f "\$D/data/assets/ssl/key.pem.neu" "\$D/data/assets/ssl/key.pem"
        (cd "\$D" && docker compose restart postfix-mailcow dovecot-mailcow nginx-mailcow) >/dev/null 2>&1 || true
        exit 0
    fi
done
exit 0
EOF
}
mcow_certs() {   # Zertifikat in data/assets/ssl; ohne eigenes ein selbst erzeugtes (nur damit die Container starten – Warnung)
    local ssl=$MCOW_DIR/data/assets/ssl src
    install -d -m 0755 "$ssl"
    [ -s "$ssl/dhparams.pem" ] || { [ -s "$MCOW_DIR/data/assets/ssl-example/dhparams.pem" ] && install -m 0644 "$MCOW_DIR/data/assets/ssl-example/dhparams.pem" "$ssl/dhparams.pem"; } || true
    install -d -m 0755 "$(dirname "$MCOW_CERT_HOOK")"
    mcow_cert_hook_text > "$MCOW_CERT_HOOK"; chmod 755 "$MCOW_CERT_HOOK"
    if src=$(mcow_cert_src); then
        if ! cmp -s "$src/fullchain.pem" "$ssl/cert.pem" || ! cmp -s "$src/privkey.pem" "$ssl/key.pem"; then
            install -m 0644 "$src/fullchain.pem" "$ssl/cert.pem"; install -m 0600 "$src/privkey.pem" "$ssl/key.pem"; MCOW_CERT_CHANGED=1
        fi
        ok "Zertifikat für $MCOW_HOST → Mailcow (Kopie aus $src, Verlängerung über $(basename "$MCOW_CERT_HOOK"))"
    elif [ ! -s "$ssl/cert.pem" ] || [ ! -s "$ssl/key.pem" ]; then
        ( umask 077; openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=$MCOW_HOST" -keyout "$ssl/key.pem" -out "$ssl/cert.pem" >/dev/null 2>&1 ) || die "Vorläufiges Zertifikat ließ sich nicht erzeugen (openssl)."
        chmod 644 "$ssl/cert.pem"; MCOW_CERT_CHANGED=1
        warn "Noch kein gültiges Zertifikat für $MCOW_HOST – Mailcow startet mit einem vorläufigen, selbst erzeugten. Vor dem Umschalten: DNS + ghostnode certs, dann ghostnode mailcow install"
    fi
    return 0
}

# ---- nginx: mail.<domain> → Mailcow (127.0.0.1); der API-Schlüssel-Kopf von außen wird nie durchgereicht
mcow_nginx_text() {   # mcow_nginx_text ZERT-ORDNER|"" "NAMEN"
    local v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Mailcow $MCOW_HOST (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $2;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ -n "$1" ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Mail: HTTPS-Zertifikat fehlt noch (ghostnode certs).\"; }"; fi
    echo "}"
    [ -n "$1" ] || return 0
    [ "${MCOW_AVATAR:-an}" = aus ] || echo "limit_req_zone \$binary_remote_addr zone=gn_mailavatar:2m rate=30r/s;   # Profilbilder im Webmail: je Besucher höchstens 30/s (+ Spitze)"
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $2;"
    echo "    ssl_certificate $1/fullchain.pem;"; echo "    ssl_certificate_key $1/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "    access_log /var/log/nginx/ghostnode-mailcow.access.log;"; echo "    error_log /var/log/nginx/ghostnode-mailcow.error.log error;"
    echo "    client_max_body_size 128m;"
    if [ "${MCOW_AVATAR:-an}" != aus ]; then   # Profilbilder: nur die Webseite liefert sie, nur 32 Hex-Zeichen (MD5) werden weitergereicht, kein Cookie
        echo "    location ~ \"^/gn-avatar/([0-9a-f]{32})\$\" {"
        echo "        limit_req zone=gn_mailavatar burst=80 nodelay; limit_req_status 429;"
        echo "        proxy_pass https://127.0.0.1/avatar-mail.php?h=\$1&s=\$arg_s&d=\$arg_d;"
        echo "        proxy_http_version 1.1; proxy_ssl_server_name on; proxy_ssl_name ${DOMAIN:-localhost};"
        echo "        proxy_set_header Host ${DOMAIN:-localhost}; proxy_set_header Connection \"\"; proxy_set_header Cookie \"\"; proxy_set_header Authorization \"\"; proxy_set_header X-API-Key \"\";"
        echo "        proxy_hide_header Set-Cookie;"
        echo "    }"
        echo "    location /gn-avatar/ { return 404; }"
    fi
    echo "    location / {"
    echo "        proxy_pass http://127.0.0.1:$MCOW_HTTP_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$http_host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header X-API-Key \"\";"
    echo "        proxy_set_header Accept-Encoding \"\";   # 9.6: für sub_filter unkomprimiert"
    if [ "${MCOW_AVATAR:-an}" != aus ]; then
        echo "        sub_filter_types application/javascript text/javascript application/x-javascript; sub_filter_once off;   # text/html gilt immer"
        echo "        sub_filter 'https://www.gravatar.com/avatar/' 'https://\$host/gn-avatar/';   # SOGo (Gravatar.service.js) fragt sonst gravatar.com – stattdessen die Profilbilder von GhostNode"
    else
        echo "        sub_filter_types text/html; sub_filter_once off;"
    fi
    echo "        sub_filter '</i> Single Sign-On</a>' '</i> Mit GhostID anmelden</a>';   # Mailcows SSO-Knopf (= OIDC der Webseite) beschriften"
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "        proxy_connect_timeout 75; proxy_send_timeout 3650; proxy_read_timeout 3650;"
    echo "        proxy_buffer_size 128k; proxy_buffers 64 512k; proxy_busy_buffers_size 512k;"
    echo "    }"
    echo "}"
}
mcow_site_enabled() { [ -e "$MCOW_NGINX_DIR/sites-enabled/$1" ]; }
mcow_nginx() {   # nginx-Block schreiben und einschalten – solange Roundcube unter mail.<domain> läuft (vor dem Umschalten) nur schreiben
    local f=$MCOW_NGINX_DIR/sites-available/$MCOW_SITE en=$MCOW_NGINX_DIR/sites-enabled/$MCOW_SITE src="" hosts=$MCOW_HOST n bak="" was=0
    src=$(mcow_cert_src) || src=""
    if [ -n "$src" ]; then for n in "autoconfig.$MCOW_DOMAIN" "autodiscover.$MCOW_DOMAIN"; do mcow_cert_names "$src/fullchain.pem" | grep -x "$n" >/dev/null && hosts+=" $n"; done; fi
    install -d -m 0755 /var/www/letsencrypt "$MCOW_NGINX_DIR/sites-available" "$MCOW_NGINX_DIR/sites-enabled"
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    mcow_site_enabled "$MCOW_SITE" && was=1
    mcow_nginx_text "$src" "$hosts" > "$f"
    if [ "$MCOW_STAGE" != live ] && mcow_site_enabled "$(basename "${RCW_SITE:-ghostnode-webmail.conf}")"; then
        rm -f "$en"; rm -f "$bak"
        ok "nginx: Block für $MCOW_HOST vorbereitet – bis zum Umschalten bleibt dort der bisherige Webmailer. Vorher ansehen: ssh -L $MCOW_HTTP_PORT:127.0.0.1:$MCOW_HTTP_PORT root@SERVER → http://127.0.0.1:$MCOW_HTTP_PORT"
        return 0
    fi
    if [ "$MCOW_STAGE" = live ]; then   # mail./autoconfig./autodiscover. gehören jetzt Mailcow – alte Blöcke nur abschalten (Dateien bleiben für „zurueck“)
        for n in "$(basename "${RCW_SITE:-ghostnode-webmail.conf}")" "$(basename "${MP_AUTO_SITE:-ghostnode-mailauto.conf}")"; do rm -f "$MCOW_NGINX_DIR/sites-enabled/$n"; done
    fi
    if declare -F rcw_front >/dev/null; then ( MAIL_HOST=$MCOW_HOST; rcw_front 1 ) || true; fi   # Name aus der Umleitung im Block „ghostnode-turn“ nehmen
    ln -sf "$f" "$en"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; [ "$was" = 1 ] || rm -f "$en"; else rm -f "$en" "$f"; fi
        warn "nginx-Konfiguration für $MCOW_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    ok "nginx: $hosts → 127.0.0.1:$MCOW_HTTP_PORT$([ -n "$src" ] && echo ' (HTTPS)' || echo ' (noch ohne Zertifikat)')"
}

mcow_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Mailcow $MCOW_VERSION (Docker Compose in $MCOW_DIR)
[Unit]
Description=GhostNode: Mailcow (Docker Compose)
Requires=docker.service
After=docker.service network-online.target
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
WorkingDirectory=$MCOW_DIR
ExecStart=/usr/bin/docker compose up -d --remove-orphans
ExecStop=/usr/bin/docker compose down
TimeoutStartSec=900
TimeoutStopSec=300

[Install]
WantedBy=multi-user.target
EOF
}
mcow_up() {   # Container (neu) erstellen – nur geänderte werden ersetzt; mit systemd als Dienst für den Neustart des Servers
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then
        mcow_unit_text > "$MCOW_UNIT_DIR/$MCOW_UNIT.service"
        systemctl daemon-reload; systemctl enable "$MCOW_UNIT" >/dev/null 2>&1 || true
    fi
    mcow_run_log mcow_dc up -d --remove-orphans || return 1
    if [ "${MCOW_CERT_CHANGED:-0}" = 1 ]; then mcow_run_log mcow_dc restart postfix-mailcow dovecot-mailcow nginx-mailcow || true; MCOW_CERT_CHANGED=0; fi
    return 0
}

# ---- Mailcow-API vom Server aus (nur 127.0.0.1): Schlüssel aus einer 0600-Datei, Daten über stdin – nie in Argumenten
mcow_api() {   # mcow_api GET|POST PFAD [JSON auf stdin] → Antwort auf stdout; Rückgabe 0 nur bei HTTP 2xx
    local m=$1 path=$2 hdr out rc=0 code
    [[ "$path" =~ ^(get|add|edit)/[A-Za-z0-9_./@,-]{1,200}$ ]] && [[ "$path" != *..* ]] || return 2
    hdr=$(umask 077; mktemp "${MCOW_RUN_DIR:-/run}/gn-mailcow.XXXXXX") || return 1
    { printf 'X-API-Key: %s\n' "$(mcow_env_get MCOW_API_KEY)"; printf 'Host: %s\n' "$MCOW_HOST"; printf 'Accept: application/json\n'; } > "$hdr"
    if [ "$m" = GET ]; then out=$(curl --noproxy '*' -sS -m "${MCOW_API_TIMEOUT:-60}" -H @"$hdr" -w '\n%{http_code}' "http://127.0.0.1:$MCOW_HTTP_PORT/api/v1/$path" 2>/dev/null) || rc=1
    else out=$(curl --noproxy '*' -sS -m "${MCOW_API_TIMEOUT:-60}" -H @"$hdr" -H 'Content-Type: application/json' -X POST --data-binary @- -w '\n%{http_code}' "http://127.0.0.1:$MCOW_HTTP_PORT/api/v1/$path" 2>/dev/null) || rc=1; fi
    rm -f "$hdr"
    code=${out##*$'\n'}; [[ "$out" == *$'\n'* ]] && out=${out%$'\n'*} || out=""
    printf '%s\n' "$out"
    [ "$rc" = 0 ] && [[ "$code" =~ ^2[0-9][0-9]$ ]]
}
mcow_api_ok() {   # stdin: Antwort eines Schreibaufrufs → 0, wenn kein Eintrag vom Typ danger/error dabei ist
    python3 -I -c 'import json, sys
try: r = json.load(sys.stdin)
except Exception: sys.exit(1)
r = r if isinstance(r, list) else [r]
sys.exit(1 if (not r or any(isinstance(x, dict) and x.get("type") in ("danger", "error") for x in r)) else 0)'
}
mcow_api_wait() {   # nach dem Start: bis die API antwortet (Datenbank-Schema, PHP-FPM) – höchstens MCOW_WAIT × 5 s
    local i
    for i in $(seq 1 "${MCOW_WAIT:-60}"); do
        mcow_api GET get/status/version >/dev/null 2>&1 && return 0
        sleep "${MCOW_WAIT_SLEEP:-5}"
    done
    return 1
}
mcow_site() { ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailcow.php" "$@" ); }
mcow_site_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/mailcow.php" ]; }

mcow_oidc() {   # „Mit GhostID anmelden“: OIDC-App der Webseite ↔ generischer OIDC-Anbieter in Mailcow (Geheimnis nur über Pipes)
    if ! mcow_site_ok; then warn "Anmeldung mit GhostID bleibt aus (Webseite nicht auf diesem Server oder zu alt)."; return 0; fi
    if ! mcow_cert_src >/dev/null; then MCOW_OIDC=0; warn "Anmeldung mit GhostID wartet auf das Zertifikat für $MCOW_HOST (ghostnode certs, dann ghostnode mailcow install)."; return 0; fi
    local rot=() j base="https://$DOMAIN"
    [ "$MCOW_OIDC" = 1 ] || rot=(--rotate)
    [ "${MCOW_OIDC_BASE:-}" = "$base" ] || rot=(--rotate)   # 9.6: Adresse der Webseite neu/anders (früher: aus der Kommandozeile falsch berechnet) → Anbieter neu eintragen
    j=$(mcow_site oidc ensure --url="https://$MCOW_HOST" --base="$base" "${rot[@]}" 2>/dev/null) || { warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostID bleibt aus."; return 0; }
    if printf '%s' "$j" | grep '"secret":""' >/dev/null; then ok "Anmeldung mit GhostID: unverändert (Rechte mail.webmail / mail.send)"; return 0; fi
    if printf '%s' "$j" | python3 -I -c 'import json, sys
d = json.load(sys.stdin)
for k in ("client_id", "secret", "authorize_url", "token_url", "userinfo_url", "redirect_url"):
    if not isinstance(d.get(k), str) or not d[k]: sys.exit(1)
print(json.dumps({"items": ["identity-provider"], "attr": {"authsource": "generic-oidc", "authorize_url": d["authorize_url"], "token_url": d["token_url"],
    "userinfo_url": d["userinfo_url"], "client_id": d["client_id"], "client_secret": d["secret"], "redirect_url": d["redirect_url"],
    "client_scopes": "openid profile email", "ignore_ssl_error": False, "login_provisioning": False}}))' | mcow_api POST edit/identity-provider | mcow_api_ok; then
        MCOW_OIDC=1; MCOW_OIDC_BASE=$base; mcow_save
        mcow_site oidc an >/dev/null 2>&1 || true
        ok "Anmeldung mit GhostID eingerichtet (Mailcow-Oberfläche + SOGo; Rechte mail.webmail / mail.send)"
    else
        MCOW_OIDC=0; mcow_save
        warn "Mailcow hat die Anmeldung mit GhostID nicht übernommen – erneut: ghostnode mailcow install"
    fi
    j=""
    return 0
}
mcow_admin_pw() {   # Mailcow kommt mit dem bekannten Start-Passwort (admin/moohoo) – sofort durch ein zufälliges ersetzen (nur in $MCOW_ADMIN_FILE, 0600 root)
    [ -s "$MCOW_ADMIN_FILE" ] && return 0
    local pw; pw="$(rand 28)-$(rand 4)9"
    if GN_PW=$pw python3 -I -c 'import json, os
p = os.environ["GN_PW"]
print(json.dumps({"items": ["admin"], "attr": {"password": p, "password2": p, "active": 1}}))' | mcow_api POST edit/admin | mcow_api_ok; then
        ( umask 077; printf 'Mailcow-Verwaltung https://%s/admin\nBenutzer: admin\nPasswort: %s\n(erzeugt von ghostnode-root.sh am %s – nach der ersten Anmeldung Zwei-Faktor einrichten)\n' "$MCOW_HOST" "$pw" "$(date '+%d.%m.%Y %H:%M')" > "$MCOW_ADMIN_FILE" )
        chmod 600 "$MCOW_ADMIN_FILE"
        ok "Start-Passwort der Mailcow-Verwaltung ersetzt – Zugang steht in $MCOW_ADMIN_FILE (nur root)"
    else
        warn "Start-Passwort der Mailcow-Verwaltung NICHT ersetzt (admin/moohoo gilt noch!) – erneut: ghostnode mailcow install; bis dahin bleibt $MCOW_HOST gesperrt."; pw=""; return 1
    fi
    pw=""
}
mcow_dkim_import() {   # vorhandenen DKIM-Schlüssel (rspamd, Selektor gn2026) nach Mailcow – der DNS-Eintrag bleibt gültig; der Schlüssel geht nur über eine Pipe
    declare -F mail_load >/dev/null || return 0
    mail_load
    [ -s "${MAIL_DKIM_KEY:-/nonexistent}" ] || { ok "Kein vorhandener DKIM-Schlüssel – Mailcow erzeugt beim Anlegen der Domain einen eigenen (DNS-Eintrag: Mailcow-Oberfläche → Domain → DKIM)"; return 0; }
    local have pub
    pub=$(mail_dkim_pub)
    have=$(mcow_api GET "get/dkim/$MCOW_DOMAIN" 2>/dev/null | python3 -I -c 'import json, sys
try: d = json.load(sys.stdin)
except Exception: d = {}
print((d.get("dkim_selector") or "") + " " + (d.get("pubkey") or "") if isinstance(d, dict) else " ")' 2>/dev/null || true)
    if [ -n "$pub" ] && [ "$have" = "$MAIL_DKIM_SELECTOR $pub" ]; then ok "DKIM: Mailcow signiert mit dem vorhandenen Schlüssel (Selektor $MAIL_DKIM_SELECTOR)"; return 0; fi
    if GN_F=$MAIL_DKIM_KEY GN_D=$MCOW_DOMAIN GN_S=$MAIL_DKIM_SELECTOR python3 -I -c 'import json, os
print(json.dumps({"domain": os.environ["GN_D"], "dkim_selector": os.environ["GN_S"], "overwrite_existing": 1, "private_key_file": open(os.environ["GN_F"]).read()}))' \
        | mcow_api POST add/dkim_import | mcow_api_ok; then ok "DKIM-Schlüssel übernommen (Selektor $MAIL_DKIM_SELECTOR) – der vorhandene DNS-Eintrag bleibt gültig"
    else warn "DKIM-Schlüssel nicht übernommen – in der Mailcow-Oberfläche (Domain → DKIM → Importieren) nachholen, sonst passt der DNS-Eintrag nicht mehr."; return 1; fi
}
mcow_sync() {   # Abgleich Webseite → Mailcow (Domains, Postfächer, Aliasse, Admin-Postfach) – die Logik liegt in der Webseite (inc/modules/mailcow.php)
    mcow_site_ok || { warn "Abgleich braucht die Webseite auf diesem Server (tools/mailcow.php)."; return 1; }
    local out rc=0
    out=$(mcow_site sync 2>&1) || rc=$?
    printf '%s\n' "$out" | cut -c1-300 | sed 's/^/    /'
    [ "$rc" = 0 ] && ok "Abgleich Webseite → Mailcow" || warn "Abgleich mit Fehlern – Details oben; erneut: ghostnode mailcow sync"
    return $rc
}

# ---- Übernahme alter Mails (nur lesen): /var/vmail/u<ID>/Maildir + Postfach der Webseite → doveadm import (überspringt schon vorhandene)
mcow_import() {
    mcow_load
    mcow_site_ok || { warn "Übernahme braucht die Webseite auf diesem Server."; return 1; }
    local boxes uid addr state n=0 bad=0 old web q date
    boxes=$(mcow_site boxes 2>/dev/null) || { warn "Liste der Postfächer nicht gelesen."; return 1; }
    [ -n "$boxes" ] || { warn "Noch keine Postfächer in Mailcow – zuerst: ghostnode mailcow sync"; return 1; }
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$MCOW_IMPORT_DIR")" 2>/dev/null || true
    install -d -m 0750 -o "$APP_USER" -g "$APP_USER" "$MCOW_IMPORT_DIR"
    mcow_site maildir --dir="$MCOW_IMPORT_DIR" >>"$MCOW_LOG" 2>&1 || warn "Mails aus der Datenbank der Webseite nicht vollständig bereitgestellt – Protokoll: $MCOW_LOG"
    chmod -R a+rX "$MCOW_IMPORT_DIR" 2>/dev/null || true   # im Container liest der Benutzer vmail (5000); von außen schützt /var/lib/ghostnode (0750)
    local ov=$MCOW_DIR/docker-compose.override.yml
    if [ -f "$ov" ] && ! grep -q 'erzeugt von ghostnode-root.sh' "$ov"; then warn "Eigene docker-compose.override.yml in $MCOW_DIR – Übernahme übersprungen (Ordner /ghostnode-import dort selbst einhängen)."; return 1; fi
    if [ "$(mcow_override_text)" != "$(cat "$ov" 2>/dev/null || true)" ]; then mcow_override_text > "$ov"; chmod 640 "$ov"; mcow_run_log mcow_dc up -d dovecot-mailcow || { warn "Dovecot-Container nicht neu erstellt – Protokoll: $MCOW_LOG"; return 1; }; sleep "${MCOW_WAIT_SLEEP:-5}"; fi
    while read -r uid addr state; do
        [[ "$uid" =~ ^[1-9][0-9]{0,9}$ ]] && [[ "$addr" =~ ^[a-z0-9]([a-z0-9._-]{0,62}[a-z0-9])?@[a-z0-9.-]{4,200}$ ]] && [ "${state:-0}" != 0 ] || continue
        old=$MCOW_VMAIL_OLD/u$uid/Maildir; web=$MCOW_IMPORT_DIR/$addr/Maildir; q=(all)
        if [ -d "$old" ]; then
            mcow_run_log mcow_dc exec -T dovecot-mailcow doveadm import -s -u "$addr" "maildir:/ghostnode-import/vmail/u$uid/Maildir" "" all || { bad=$((bad+1)); continue; }
            # Mails, die schon als Kopie im alten Maildir lagen, nicht ein zweites Mal aus der Datenbank holen: nur was älter ist als dessen älteste Mail
            date=$(find "$old/cur" "$old/new" -type f -printf '%T@\n' 2>/dev/null | sort -n | head -1 | cut -d. -f1)
            if [[ "$date" =~ ^[0-9]{6,12}$ ]]; then q=(BEFORE "$(LC_ALL=C date -d "@$date" '+%d-%b-%Y')"); fi
        fi
        if [ -d "$web/cur" ] && [ -n "$(ls -A "$web/cur" 2>/dev/null)" ]; then
            mcow_run_log mcow_dc exec -T dovecot-mailcow doveadm import -s -u "$addr" "maildir:/ghostnode-import/web/$addr/Maildir" "" "${q[@]}" || { bad=$((bad+1)); continue; }
        fi
        n=$((n+1))
    done <<<"$boxes"
    MCOW_IMPORTED=$(date +%s); mcow_save
    if [ "$bad" = 0 ]; then ok "Alte Mails übernommen: $n Postfächer (Quelle bleibt unverändert: $MCOW_VMAIL_OLD, Postfach der Webseite)"
    else warn "Alte Mails: $n Postfächer übernommen, $bad mit Fehlern – Protokoll: $MCOW_LOG; erneut: ghostnode mailcow import"; return 1; fi
}

# ---- Backup: Mailcows eigenes Sicherungs-Script (helper-scripts/backup_and_restore.sh) im täglichen ghostnode-backup
mcow_backup_hook_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Wiederherstellen: server/ROOTSERVER.md → Mailcow.
if [ -f $MCOW_CONF ] && [ -x $MCOW_DIR/helper-scripts/backup_and_restore.sh ]; then
    mkdir -p "\$W/mailcow"
    WAS="crypt redis rspamd postfix mysql"
    if grep -q "^MCOW_VMAIL_BACKUP='1'" $MCOW_CONF; then WAS="\$WAS vmail"; fi
    # Vorfall 21.12.2026: Mailcows Script startet einen Container (mailcow-backup) und wartet auf dessen „docker run“. Lief Mailcow nicht, oder
    # starb der Container, hing der Client >36 Minuten und hielt die globale Sperre (/run/ghostnode.lock). Darum (1) nur starten, wenn die
    # Mailcow-Container laufen und kein Rest „mailcow-backup“ existiert, (2) harte Zeitgrenze (MCOW_BACKUP_TIMEOUT in Sekunden: Umgebung vor
    # $MCOW_CONF, sonst 1800 – mit Postfächern 14400) – danach die ganze Prozessgruppe beenden und den Container entfernen. Fehler → ..._BACKUP_FEHLER=1.
    MC_VM=0; if grep -q "^MCOW_VMAIL_BACKUP='1'" $MCOW_CONF; then MC_VM=1; fi
    MC_TCONF=\$(sed -n "s/^MCOW_BACKUP_TIMEOUT='\([0-9]*\)'\$/\1/p" $MCOW_CONF 2>/dev/null | head -n 1 || true)
    MC_TIMEOUT=\${MCOW_BACKUP_TIMEOUT:-\$MC_TCONF}
    [[ "\$MC_TIMEOUT" =~ ^[1-9][0-9]{0,5}\$ ]] || { MC_TIMEOUT=1800; [ "\$MC_VM" = 0 ] || MC_TIMEOUT=14400; }
    MC_RC=0; MC_FEHLT=
    for MC_C in mysql-mailcow redis-mailcow rspamd-mailcow postfix-mailcow dovecot-mailcow; do
        [ -n "\$(timeout 30 docker ps -q --filter "name=\${MC_C}" --filter status=running 2>/dev/null </dev/null || true)" ] || MC_FEHLT="\${MC_FEHLT:+\$MC_FEHLT }\$MC_C"
    done
    if [ -n "\$MC_FEHLT" ]; then
        MC_RC=125
        echo "Mailcow-Backup übersprungen: Container laufen nicht (\$MC_FEHLT) – sonst würde Mailcows Sicherung hängen (ghostnode mailcow status)" >&2
        echo "== \$(date '+%F %T') Backup übersprungen: Container laufen nicht: \$MC_FEHLT" >> $MCOW_LOG 2>/dev/null || true
    elif [ -n "\$(timeout 30 docker ps -aq --filter 'name=^mailcow-backup\$' 2>/dev/null </dev/null || true)" ]; then
        MC_RC=125
        echo "Mailcow-Backup übersprungen: ein Container „mailcow-backup“ existiert schon (läuft ein anderes Backup, oder Rest eines Abbruchs?) – nichts angefasst; prüfen: docker ps -a, dann docker rm -f mailcow-backup" >&2
        echo "== \$(date '+%F %T') Backup übersprungen: Container mailcow-backup existiert schon" >> $MCOW_LOG 2>/dev/null || true
    else
        # umask 022 nur für Mailcows Script: ghostnode-backup läuft mit umask 077, dann können Mailcows Sicherungs-Container (eigene Benutzer)
        # nicht in den Ordner schreiben (12.12.2026). \$W selbst bleibt root-only (0700) – nach außen wird nichts lesbar. Meldungen ins Protokoll.
        chmod 0755 "\$W/mailcow"
        # timeout (ohne --foreground) macht sich selbst zum Leiter einer eigenen Prozessgruppe (= \$!): beenden wir die Gruppe, trifft es auch einen
        # Docker-Client, der TERM ignoriert. Die Sperren (fd 9 Backup, fd 200 global) gibt die Gruppe nicht weiter – ein Rest hält sie nie fest.
        ( umask 022; MAILCOW_BACKUP_LOCATION="\$W/mailcow" THREADS=2 exec timeout -k 30 "\$MC_TIMEOUT" $MCOW_DIR/helper-scripts/backup_and_restore.sh backup \$WAS </dev/null 9>&- 200>&- ) > "\$W/.mailcow.log" 2>&1 &
        MC_PID=\$!; wait "\$MC_PID" 2>/dev/null || MC_RC=\$?
        if [ "\$MC_RC" != 0 ]; then
            # Reste beseitigen: hängender Client/Prozesse der Gruppe (nur unsere) und toter Container würden sonst die Sperre halten
            kill -KILL -- "-\$MC_PID" >/dev/null 2>&1 || true
            timeout 60 docker rm -f mailcow-backup >/dev/null 2>&1 </dev/null || true
            case "\$MC_RC" in 124|137) echo "Mailcow-Backup nach \${MC_TIMEOUT}s abgebrochen (Zeitgrenze MCOW_BACKUP_TIMEOUT)" >> "\$W/.mailcow.log" ;; esac
        fi
        { echo "== \$(date '+%F %T') Backup (\$WAS): Rückgabe \$MC_RC"; tail -n 40 "\$W/.mailcow.log"; } >> $MCOW_LOG 2>/dev/null || true
        rm -f "\$W/.mailcow.log"
    fi
    { [ "\$MC_RC" = 0 ] \\
      && tar -czf "\$W/mailcow-einstellungen.tar.gz" -C $CONF_DIR $(basename "$MCOW_CONF") $(basename "$MCOW_ENV") -C $MCOW_DIR mailcow.conf; } \\
        || { echo "Mailcow-Backup fehlgeschlagen (Rückgabe \$MC_RC; laufen die Container? ghostnode mailcow status; Protokoll: $MCOW_LOG)" >&2; MAILCOW_BACKUP_FEHLER=1; }
fi
EOF
}
mcow_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    mcow_backup_hook_text > "$CONF_DIR/backup.d/mailcow.sh"; chmod 640 "$CONF_DIR/backup.d/mailcow.sh"
    ok "tägliches Backup enthält Mailcow (Datenbank, Schlüssel, Einstellungen$([ "$MCOW_VMAIL_BACKUP" = 1 ] && echo ', Postfächer' || echo ' – ohne Postfächer: MCOW_VMAIL_BACKUP=1 in mailcow.conf'))"
}
mcow_backup_fresh() {   # gibt es ein Backup, das höchstens MCOW_BACKUP_MAX_AGE Sekunden alt ist?
    local f age
    f=$(ls -t "$MCOW_BACKUP_DIR"/ghostnode-*.tar "$MCOW_BACKUP_DIR"/ghostnode-*.tar.age 2>/dev/null | head -1) || true   # nie ein halbes .tmp-Archiv
    [ -n "$f" ] && [ -s "$f" ] || return 1
    age=$(( $(date +%s) - $(stat -c %Y "$f" 2>/dev/null || echo 0) ))
    [ "$age" -ge 0 ] && [ "$age" -le "$MCOW_BACKUP_MAX_AGE" ]
}

# ---- Firewall: Mail-Ports bleiben System-Ports; Docker-Kette (DOCKER-USER) lässt sie nach dem Umschalten von außen durch
mcow_port_busy() { ss -ltnH "sport = :$1" 2>/dev/null | grep . >/dev/null; }
mcow_fw() {   # mcow_fw AN(0|1)
    local p f=${DOCKER_PORTS_CONF:-/etc/ghostnode/docker-ports.conf} tmp
    if command -v ufw >/dev/null 2>&1; then
        if [ "${1:-0}" = 1 ]; then
            local have; have=$(ufw status 2>/dev/null || true)
            for p in "${MCOW_LIVE_PORTS[@]}"; do
                grep -qE "^$p/tcp +ALLOW" <<<"$have" && continue   # Regel des bisherigen Stacks – bleibt unverändert
                if ufw allow "$p/tcp" comment 'Mailcow' >/dev/null 2>&1; then [[ " ${MCOW_UFW_ADDED:-} " == *" $p "* ]] || MCOW_UFW_ADDED="${MCOW_UFW_ADDED:+$MCOW_UFW_ADDED }$p"; else warn "ufw-Regel für Port $p nicht gesetzt."; fi
            done
        else
            for p in ${MCOW_UFW_ADDED:-}; do [[ "$p" =~ ^[0-9]{1,5}$ ]] && { ufw delete allow "$p/tcp" >/dev/null 2>&1 || true; }; done   # nur, was Mailcow selbst geöffnet hat
            MCOW_UFW_ADDED=""
        fi
        mcow_save
    fi
    [ -f "$f" ] || { [ "${1:-0}" = 1 ] && declare -F setup_docker_fw >/dev/null && setup_docker_fw; }
    if [ -f "$f" ]; then
        tmp=$(mktemp "$f.XXXXXX")
        grep -v ' # gn-mailcow$' "$f" > "$tmp" || true
        if [ "${1:-0}" = 1 ]; then for p in "${MCOW_LIVE_PORTS[@]}"; do echo "$p/tcp # gn-mailcow" >> "$tmp"; done; fi
        chmod 644 "$tmp"; mv -f "$tmp" "$f"
        if declare -F setup_docker_fw >/dev/null; then setup_docker_fw >/dev/null 2>&1 || warn "Docker-Firewall nicht neu geschrieben – ghostnode update --only=fw"; fi
    fi
    FW_PROT_CACHE=""
    return 0
}

# ---- System-Mails (Webseite, Panel, Mastodon) über no-reply@ per Submission; vorherige Einstellungen bleiben für „zurueck“ erhalten
mcow_msmtp_text() {
    local pw; pw=$(mcow_env_get MCOW_NOREPLY_PASS)
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mailcow umschalten) – System-Mails über Mailcow als no-reply@$MCOW_DOMAIN
defaults
auth on
tls on
tls_starttls on
tls_trust_file /etc/ssl/certs/ca-certificates.crt
syslog LOG_MAIL
account default
host $MCOW_HOST
port 587
from no-reply@$MCOW_DOMAIN
user no-reply@$MCOW_DOMAIN
password "$pw"
EOF
}
mcow_prev_put() {   # mcow_prev_put SCHLÜSSEL (Wert in GN_V) – einmal merken, nie überschreiben (damit „zurueck“ den Stand VOR Mailcow kennt)
    grep -q "^$1=" "$MCOW_PREV" 2>/dev/null && return 0
    ( umask 077; printf '%s=%s\n' "$1" "$(printf '%s' "$GN_V" | base64 -w0)" >> "$MCOW_PREV" )
}
mcow_prev_get() { [ -f "$MCOW_PREV" ] || return 1; local v; v=$(sed -n "s/^$1=//p" "$MCOW_PREV" | head -1); grep -q "^$1=" "$MCOW_PREV" || return 1; printf '%s' "$v" | base64 -d 2>/dev/null; }
mcow_sysmail() {   # mcow_sysmail AN(0|1)
    local k v pw
    if [ "${1:-0}" = 1 ]; then
        if [ -f "$MCOW_MSMTPRC" ] && ! grep -q 'ghostnode mailcow umschalten' "$MCOW_MSMTPRC"; then cp -a "$MCOW_MSMTPRC" "$MCOW_MSMTPRC.vor-mailcow"; fi
        command -v msmtp >/dev/null 2>&1 || apt-get install -y -qq msmtp >/dev/null 2>&1 || true
        ( umask 077; mcow_msmtp_text > "$MCOW_MSMTPRC.tmp" ); chown root:"$APP_USER" "$MCOW_MSMTPRC.tmp" 2>/dev/null || true; chmod 640 "$MCOW_MSMTPRC.tmp"; mv -f "$MCOW_MSMTPRC.tmp" "$MCOW_MSMTPRC"
        ok "System-Mails der Webseite → $MCOW_HOST:587 als no-reply@$MCOW_DOMAIN"
        if declare -F pel_installed >/dev/null && pel_installed && [ -f "${PEL_DIR:-/nonexistent}/.env" ]; then
            for k in MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_SCHEME MAIL_USERNAME MAIL_PASSWORD MAIL_FROM_ADDRESS; do GN_V=$(pel_env_get "$k") mcow_prev_put "PEL_$k"; done
            pw=$(mcow_env_get MCOW_NOREPLY_PASS)
            pel_env_set MAIL_MAILER smtp; pel_env_set MAIL_HOST "$MCOW_HOST"; pel_env_set MAIL_PORT 587; pel_env_set MAIL_SCHEME smtp
            pel_env_set MAIL_USERNAME "no-reply@$MCOW_DOMAIN"; pel_env_set MAIL_PASSWORD "$pw"; pel_env_set MAIL_FROM_ADDRESS "no-reply@$MCOW_DOMAIN"
            pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true
            ok "Panel-Mail → Mailcow (no-reply@$MCOW_DOMAIN)"
        fi
        if declare -F mstdn_installed >/dev/null && mstdn_installed && [ -f "${MSTDN_ENV:-/nonexistent}" ]; then
            for k in SMTP_SERVER SMTP_PORT SMTP_LOGIN SMTP_PASSWORD SMTP_FROM_ADDRESS SMTP_AUTH_METHOD SMTP_OPENSSL_VERIFY_MODE SMTP_ENABLE_STARTTLS SMTP_TLS SMTP_SSL; do GN_V=$(mstdn_env_get "$k") mcow_prev_put "MSTDN_$k"; done
            pw=$(mcow_env_get MCOW_NOREPLY_PASS)
            mstdn_env_put SMTP_SERVER "$MCOW_HOST" || true; mstdn_env_put SMTP_PORT 587 || true; mstdn_env_put SMTP_LOGIN "no-reply@$MCOW_DOMAIN" || true
            mstdn_env_put SMTP_PASSWORD "$pw" || true; mstdn_env_put SMTP_FROM_ADDRESS "no-reply@$MCOW_DOMAIN" || true; mstdn_env_put SMTP_AUTH_METHOD plain || true
            mstdn_env_put SMTP_OPENSSL_VERIFY_MODE peer || true; mstdn_env_put SMTP_ENABLE_STARTTLS always || true; mstdn_env_put SMTP_TLS "" || true; mstdn_env_put SMTP_SSL "" || true
            ( mstdn_load; pf_mstdn_vars; mstdn_files; mstdn_run_log mstdn_dc up -d --remove-orphans ) || warn "Mastodon nicht neu gestartet – ghostnode mastodon install"
            ok "Mastodon-Mail → Mailcow (no-reply@$MCOW_DOMAIN, über das Mailcow-Netz)"
        fi
    else
        if [ -f "$MCOW_MSMTPRC.vor-mailcow" ]; then mv -f "$MCOW_MSMTPRC.vor-mailcow" "$MCOW_MSMTPRC"; ok "msmtp wieder wie vor dem Umschalten"
        elif grep -q 'ghostnode mailcow umschalten' "$MCOW_MSMTPRC" 2>/dev/null; then rm -f "$MCOW_MSMTPRC"; if declare -F setup_mail >/dev/null && want mail; then ( setup_mail ) || true; fi; fi
        if declare -F pel_installed >/dev/null && pel_installed && [ -f "${PEL_DIR:-/nonexistent}/.env" ] && [ "$(pel_env_get MAIL_HOST)" = "$MCOW_HOST" ]; then
            for k in MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_SCHEME MAIL_USERNAME MAIL_PASSWORD MAIL_FROM_ADDRESS; do if v=$(mcow_prev_get "PEL_$k"); then pel_env_set "$k" "$v"; fi; done
            pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true
            ok "Panel-Mail wieder wie vor dem Umschalten"
        fi
        if declare -F mstdn_installed >/dev/null && mstdn_installed && [ -f "${MSTDN_ENV:-/nonexistent}" ] && [ "$(mstdn_env_get SMTP_SERVER)" = "$MCOW_HOST" ]; then
            for k in SMTP_SERVER SMTP_PORT SMTP_LOGIN SMTP_PASSWORD SMTP_FROM_ADDRESS SMTP_AUTH_METHOD SMTP_OPENSSL_VERIFY_MODE SMTP_ENABLE_STARTTLS SMTP_TLS SMTP_SSL; do if v=$(mcow_prev_get "MSTDN_$k"); then mstdn_env_put "$k" "$v" || true; fi; done
            ( mstdn_load; pf_mstdn_vars; mstdn_files; mstdn_run_log mstdn_dc up -d --remove-orphans ) || warn "Mastodon nicht neu gestartet – ghostnode mastodon install"
            ok "Mastodon-Mail wieder wie vor dem Umschalten"
        fi
    fi
    return 0
}

# ---- alter Stack: nur anhalten/wieder starten – Pakete, Einstellungen, Maildirs und die Mails der Webseite bleiben unangetastet
mcow_old_stop() {
    local u act="" sites="" n
    for u in "${MCOW_OLD_UNITS[@]}"; do if is_active "$u"; then act+="${act:+ }$u"; fi; done
    for n in "$(basename "${RCW_SITE:-ghostnode-webmail.conf}")" "$(basename "${MP_AUTO_SITE:-ghostnode-mailauto.conf}")"; do mcow_site_enabled "$n" && sites+="${sites:+ }$n"; done
    [ -n "${MCOW_WAS_ACTIVE:-}" ] || MCOW_WAS_ACTIVE=${act:-keine}
    [ -n "${MCOW_WAS_SITES:-}" ] || MCOW_WAS_SITES=${sites:-keine}
    mcow_save
    for u in $act; do
        svc stop "$u" >/dev/null 2>&1 || true
        if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl disable "$u" >/dev/null 2>&1 || true; fi
    done
    [ -f "${MAIL_CRON:-/nonexistent}" ] && mv -f "$MAIL_CRON" "$MAIL_CRON.pause"   # Namen mit Punkt übergeht cron – kein „postfix reload“ alle 2 min
    ok "Bisheriger Mail-Stack angehalten (${act:-lief nicht}) – nichts gelöscht, nichts deinstalliert"
}
mcow_old_start() {
    local u n
    [ -f "${MAIL_CRON:-/nonexistent}.pause" ] && mv -f "$MAIL_CRON.pause" "$MAIL_CRON"
    for u in ${MCOW_WAS_ACTIVE:-}; do
        [ "$u" = keine ] && continue
        if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl enable "$u" >/dev/null 2>&1 || true; fi
        svc start "$u" >/dev/null 2>&1 || warn "$u startet nicht – journalctl -u $u"
    done
    for n in ${MCOW_WAS_SITES:-}; do
        [ "$n" = keine ] && continue
        [ -f "$MCOW_NGINX_DIR/sites-available/$n" ] && ln -sf "$MCOW_NGINX_DIR/sites-available/$n" "$MCOW_NGINX_DIR/sites-enabled/$n"
    done
    ok "Bisheriger Mail-Stack läuft wieder (${MCOW_WAS_ACTIVE:-nichts})"
}

mcow_switch() {   # ghostnode mailcow umschalten
    mcow_installed || die "Mailcow ist hier nicht eingerichtet – zuerst: ghostnode mailcow install"
    mcow_load
    [ "$MCOW_STAGE" != live ] || { ok "Mailcow hat die Mail-Ports schon (umgeschaltet am $(date -d "@${MCOW_SWITCHED:-0}" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?'))."; return 0; }
    [ "${MCOW_INSTALLED:-}" = "$MCOW_VERSION" ] || die "Mailcow ist nicht fertig eingerichtet – zuerst: ghostnode mailcow install"
    mcow_cert_src >/dev/null || die "Für $MCOW_HOST gibt es noch kein gültiges Zertifikat – zuerst DNS + ghostnode certs, dann ghostnode mailcow install. Nichts umgeschaltet."
    mcow_api GET get/status/version >/dev/null 2>&1 || die "Die Mailcow-API antwortet nicht – ghostnode mailcow status. Nichts umgeschaltet."
    mcow_backup_fresh || die "Vor dem Umschalten bitte ein frisches Backup: ghostnode backup (höchstens $((MCOW_BACKUP_MAX_AGE / 3600)) Stunden alt). Nichts umgeschaltet."
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Umschalten bitte im Terminal ausführen oder --yes angeben."
        echo "  ⚠ Danach nimmt Mailcow alle Mails an (Ports ${MCOW_LIVE_PORTS[*]}). Postfix, Dovecot, rspamd und der bisherige Webmailer werden angehalten"
        echo "    (nicht gelöscht). Bisherige App-Passwörter der Webseite gelten dann nicht mehr – neue gibt es in der Mailcow-Oberfläche. Zurück: ghostnode mailcow zurueck"
        local a; read -r -p "  Jetzt auf Mailcow umschalten? Tippe UMSCHALTEN: " a; [ "$a" = UMSCHALTEN ] || die "Abgebrochen – nichts geändert."
    fi
    step "Mailcow übernimmt die Mail-Ports – $MCOW_HOST"
    ( mcow_sync ) || die "Abgleich der Postfächer fehlgeschlagen – nichts umgeschaltet."
    ( mcow_dkim_import ) || warn "DKIM bitte vor dem Umschalten prüfen (siehe oben)."
    ( mcow_import ) || warn "Alte Mails nicht vollständig übernommen – nachholen mit: ghostnode mailcow import (die Quelle bleibt erhalten)"
    mcow_old_stop
    local p busy=""
    for p in "${MCOW_LIVE_PORTS[@]}"; do if mcow_port_busy "$p"; then busy+=" $p"; fi; done
    if [ -n "$busy" ]; then mcow_old_start; MCOW_WAS_ACTIVE=""; MCOW_WAS_SITES=""; mcow_save; die "Port(s)$busy sind noch belegt (ss -ltnp) – alter Stack läuft wieder, nichts umgeschaltet."; fi
    MCOW_STAGE=live; mcow_conf_apply live || true
    if ! mcow_up; then
        MCOW_STAGE=parallel; mcow_conf_apply parallel || true; mcow_up || true; mcow_old_start; MCOW_WAS_ACTIVE=""; MCOW_WAS_SITES=""; mcow_save
        die "Mailcow ließ sich nicht an die Mail-Ports binden – alter Stack läuft wieder (Protokoll: $MCOW_LOG)."
    fi
    MCOW_SWITCHED=$(date +%s); mcow_save
    mcow_env_write live
    mcow_fw 1
    mcow_nginx || warn "nginx für $MCOW_HOST nicht umgestellt – ghostnode mailcow install"
    mcow_sysmail 1
    if mcow_site_ok && [ -f "$WEB_DIR/tools/mailprog.php" ]; then ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailprog.php" set --programme=0 --webmail= >/dev/null 2>&1 ) || true; fi
    mcow_state
    ok "Umgeschaltet: Mailcow nimmt jetzt Mails an. Prüfen: ghostnode mailcow status · ghostnode mail check · Testmail von außen."
    echo "  Zurück (alter Stack wieder aktiv, Mailcow läuft parallel weiter): ghostnode mailcow zurueck"
}
mcow_back() {   # ghostnode mailcow zurueck
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    [ "$MCOW_STAGE" = live ] || { ok "Der bisherige Mail-Stack ist aktiv – nichts zurückzuschalten."; return 0; }
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Zurückschalten bitte im Terminal ausführen oder --yes angeben."
        echo "  ⚠ Mails, die seit dem Umschalten nur in Mailcow angekommen sind, bleiben dort (Weboberfläche über den SSH-Tunnel, siehe ROOTSERVER.md)."
        local a; read -r -p "  Zurück zum bisherigen Mail-Stack? Tippe ZURUECK: " a; [ "$a" = ZURUECK ] || die "Abgebrochen – nichts geändert."
    fi
    step "Zurück zum bisherigen Mail-Stack"
    MCOW_STAGE=parallel; mcow_conf_apply parallel || true
    mcow_up || warn "Mailcow nicht neu gebunden – Protokoll: $MCOW_LOG"
    local p busy=""
    for p in "${MCOW_LIVE_PORTS[@]}"; do if mcow_port_busy "$p"; then busy+=" $p"; fi; done
    [ -z "$busy" ] || warn "Port(s)$busy sind noch belegt – der alte Stack startet evtl. nicht (ss -ltnp)."
    mcow_save
    mcow_env_write parallel
    mcow_fw 0
    rm -f "$MCOW_NGINX_DIR/sites-enabled/$MCOW_SITE"
    mcow_sysmail 0
    mcow_old_start
    ( mcow_nginx ) || true
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; fi
    if mcow_site_ok && [ -f "$WEB_DIR/tools/mailprog.php" ]; then
        local args=()
        declare -F mp_on >/dev/null && mp_on && args+=(--programme=1)
        declare -F rcw_on >/dev/null && rcw_on && args+=(--webmail="https://$MCOW_HOST")
        [ ${#args[@]} -eq 0 ] || ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailprog.php" set "${args[@]}" >/dev/null 2>&1 ) || true
    fi
    MCOW_WAS_ACTIVE=""; MCOW_WAS_SITES=""; mcow_save
    mcow_state
    ok "Zurückgeschaltet: der bisherige Stack nimmt wieder Mails an; Mailcow läuft parallel weiter (nur 127.0.0.1). Erneut: ghostnode mailcow umschalten"
}

mcow_state() {   # Stand für Admin → Server (ohne Geheimnisse)
    install -d -m 0750 -o root -g "$APP_USER" /var/lib/ghostnode 2>/dev/null || true
    local f=${MCOW_STATE:-/var/lib/ghostnode/mailcow.json}
    printf '{"installed":true,"url":"https://%s","domain":"%s","version":"%s","stage":"%s","oidc":%s,"imported":%s,"switched":%s,"updated":%s}\n' \
        "$MCOW_HOST" "$MCOW_DOMAIN" "${MCOW_INSTALLED:-?}" "$MCOW_STAGE" "$([ "$MCOW_OIDC" = 1 ] && echo true || echo false)" "${MCOW_IMPORTED:-0}" "${MCOW_SWITCHED:-0}" "$(date +%s)" > "$f.tmp"
    chown root:"$APP_USER" "$f.tmp" 2>/dev/null || true; chmod 640 "$f.tmp"; mv -f "$f.tmp" "$f"
}
mcow_services() { echo "unbound-mailcow mysql-mailcow redis-mailcow rspamd-mailcow php-fpm-mailcow sogo-mailcow dovecot-mailcow postfix-mailcow nginx-mailcow"; }
mcow_check() {   # für „ghostnode check“: Container, API, Zertifikat, Ports – nie eine Anmeldung mit echten Konten
    mcow_load
    local s run p
    run=$(mcow_dc ps --status running --services 2>/dev/null || true)
    for s in $(mcow_services); do grep -qx "$s" <<<"$run" || fail "Mailcow-Container „$s“ läuft nicht (ghostnode mailcow logs)"; done
    if mcow_api GET get/status/version >/dev/null 2>&1; then ok "Mailcow-API antwortet (127.0.0.1:$MCOW_HTTP_PORT)"; else fail "Mailcow-API antwortet nicht (ghostnode mailcow logs)"; fi
    if mcow_cert_src >/dev/null; then ok "Zertifikat für $MCOW_HOST"; else warn "Mailcow noch ohne gültiges Zertifikat ($MCOW_HOST)"; fi
    if [ "$MCOW_STAGE" = live ]; then
        for p in "${MCOW_LIVE_PORTS[@]}"; do mcow_port_busy "$p" || fail "Mail-Port $p ist nicht offen (Mailcow sollte ihn halten)"; done
        if ss -ltnH 'sport = :25' 2>/dev/null | grep '\[::\]\|\*:25' >/dev/null; then fail "Port 25 lauscht auch über IPv6 – mit ENABLE_IPV6=false wäre das ein offenes Relay. Bindungen in $MCOW_DIR/mailcow.conf prüfen (0.0.0.0:25)."; fi
        for s in postfix dovecot; do if is_active "$s"; then warn "$s (alter Stack) läuft trotz Mailcow – ghostnode mailcow status"; fi; done
    else ok "Mailcow läuft parallel (Mail-Ports nur 127.0.0.1) – Umschalten: ghostnode mailcow umschalten"; fi
    return 0
}
mcow_status() {
    if ! mcow_installed; then echo "Mailcow: nicht eingerichtet – ghostnode mailcow install (optional, ersetzt in Stufen den eigenen Mail-Stack; RAM ≥ 6 GB)"; return 0; fi
    mcow_load
    echo "${c_b}Mailcow${c_0}  https://$MCOW_HOST"
    echo "  Version:    ${MCOW_INSTALLED:-?} (fest: $MCOW_VERSION, Commit ${MCOW_COMMIT:0:12})"
    echo "  Stufe:      $([ "$MCOW_STAGE" = live ] && echo "umgeschaltet – Mailcow hält die Ports ${MCOW_LIVE_PORTS[*]} (seit $(date -d "@${MCOW_SWITCHED:-0}" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?'))" || echo 'parallel – Mail-Ports nur 127.0.0.1 (10025/10465/10587/10993/10995/14190); der bisherige Stack nimmt die Mails an')"
    echo "  Anmeldung:  $([ "$MCOW_OIDC" = 1 ] && echo 'mit GhostID (Rechte mail.webmail / mail.send)' || echo 'noch nicht eingerichtet (braucht das Zertifikat)')"
    echo "  Übernahme:  $([ "${MCOW_IMPORTED:-0}" -gt 0 ] 2>/dev/null && date -d "@$MCOW_IMPORTED" '+alte Mails zuletzt am %d.%m.%Y %H:%M' || echo 'alte Mails noch nicht übernommen (ghostnode mailcow import)')"
    echo "  Zertifikat: $(mcow_cert_src 2>/dev/null || echo 'fehlt (vorläufiges, selbst erzeugtes)')"
    echo "  Backup:     täglich über $CONF_DIR/backup.d/mailcow.sh$([ "$MCOW_VMAIL_BACKUP" = 1 ] && echo ' (mit Postfächern)' || echo ' (ohne Postfächer)')"
    if mcow_site_ok; then mcow_site status 2>/dev/null | sed 's/^/  Webseite:   /' || true; fi
    local run s; run=$(mcow_dc ps --status running --services 2>/dev/null || true)
    for s in $(mcow_services); do printf '  %-20s %s\n' "$s" "$(grep -qx "$s" <<<"$run" && echo läuft || echo aus)"; done
    [ "$MCOW_STAGE" = live ] || echo "  Nächste Schritte: ghostnode mailcow sync → ghostnode mailcow import → ghostnode backup → ghostnode mailcow umschalten"
}

mcow_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    mcow_pins_ok || die "Mailcow ist nicht fest eingetragen (MCOW_VERSION + MCOW_COMMIT oben im Script) – nichts installiert."
    want web || die "Die Webseite läuft nicht auf diesem Server – Mailcow gehört zum Postfach der Webseite."
    mail_domain_ok "$MCOW_DOMAIN" || die "Ungültige Mail-Domain: $MCOW_DOMAIN"
    mcow_host_ok "$MCOW_HOST" || die "Ungültiger Name für Mailcow: $MCOW_HOST (erwartet mail.$MCOW_DOMAIN)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    [ "${HAS_SYSTEMD:-0}" = 1 ] || warn "Ohne systemd (Container?) startet Mailcow nicht automatisch – nur zum Testen."
    case "$(dpkg --print-architecture 2>/dev/null)" in amd64|arm64) ;; *) die "Mailcow-Abbilder gibt es nur für amd64/arm64." ;; esac
    local mem free p
    mem=$(awk '/^MemTotal:/{print int($2/1024)}' "${MCOW_MEMINFO:-/proc/meminfo}" 2>/dev/null || echo 0)
    [ "${mem:-0}" -ge "$MCOW_MIN_RAM_MB" ] || die "Nur ${mem:-?} MB RAM – Mailcow braucht mindestens 6 GB (mit ClamAV 8 GB). Nichts installiert."
    free=$(df -Pm /var/lib 2>/dev/null | awk 'NR==2{print $4}' || echo 0)
    [ "${free:-0}" -ge 20480 ] || warn "Nur $(( ${free:-0} / 1024 )) GB frei unter /var/lib – für Mailcow (Abbilder + Postfächer) sind ≥ 20 GB empfohlen."
    if ! mcow_installed; then
        for p in "$MCOW_HTTP_PORT" "$MCOW_HTTPS_PORT" 10025 10465 10587 10143 10993 10110 10995 14190; do
            mcow_port_busy "$p" && die "Port $p (für Mailcow, nur 127.0.0.1) ist schon belegt – nichts installiert."
        done
    fi
    return 0
}
mcow_install() {   # einrichten oder (wenn schon da) auf die feste Version bringen – läuft immer in der aktuellen Stufe weiter (nie von selbst umschalten)
    mcow_load
    local fresh=0; mcow_installed || fresh=1
    mcow_preflight
    step "Mailcow $MCOW_VERSION – $MCOW_HOST ($([ "$MCOW_STAGE" = live ] && echo umgeschaltet || echo 'parallel zum bisherigen Mail-Stack'))"
    if [ "$fresh" = 0 ] && [ "${MCOW_INSTALLED:-}" != "$MCOW_VERSION" ] && [ -x "$MCOW_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MCOW_BACKUP_BIN" || brc=$?
        case $brc in
            0) ok "Backup vor dem Mailcow-Update" ;;
            3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt. Mailcow-Update läuft weiter." ;;
            *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2
               die "Backup fehlgeschlagen (Code $brc, Grund oben) – Mailcow-Update abgebrochen (nichts verändert)." ;;
        esac
    fi
    mstdn_docker
    command -v git >/dev/null 2>&1 || apt-get install -y -qq git >/dev/null
    mcow_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode mailcow install“ setzt fort)
    mcow_fetch
    mcow_env_write "$MCOW_STAGE"
    mcow_conf_apply "$MCOW_STAGE" || true
    mcow_cert_get
    mcow_certs
    mcow_theme_files "$MCOW_THEME" || true
    mcow_avatar_files "$MCOW_AVATAR" || true   # nach dem Look (der setzt MCOW_THEME_CHANGED zurück)
    if [ "${MCOW_INSTALLED:-}" != "$MCOW_VERSION" ]; then
        mcow_run_log mcow_dc pull -q || die "Mailcow-Abbilder nicht ladbar (ghcr.io erreichbar?) – Protokoll: $MCOW_LOG"
        ok "Abbilder geladen (wie in docker-compose.yml des geprüften Commits festgelegt)"
    fi
    mcow_up || die "Mailcow startet nicht – Protokoll: $MCOW_LOG; ghostnode mailcow logs"
    mcow_api_wait || die "Die Mailcow-API antwortet nicht (erster Start braucht einige Minuten) – später erneut: ghostnode mailcow install"
    mcow_admin_pw || die "Mailcow läuft (nur 127.0.0.1), wird aber erst nach außen freigegeben, wenn das Start-Passwort ersetzt ist."
    MCOW_INSTALLED=$MCOW_VERSION; mcow_save
    mcow_theme_live "$fresh" || true
    ( mcow_nginx ) || true
    if mcow_site_ok && [ -f "$WEB_DIR/tools/inbox-deliver.php" ] && ! pf_mail_on; then   # ohne bisherigen Mailserver: Domain der Adressen in der Webseite setzen
        ( cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-mail-domain="$MCOW_DOMAIN" >/dev/null 2>&1 ) || warn "Mail-Domain nicht in der Webseite gespeichert."
    fi
    mcow_oidc
    ( mcow_sync ) || true
    ( mcow_dkim_import ) || true
    mcow_backup_hook
    if [ "$MCOW_STAGE" = live ]; then mcow_fw 1; fi
    mcow_state
    mcow_check
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Mailcow läuft parallel${c_0} – von außen hat sich nichts geändert. Weiter in dieser Reihenfolge:"
        echo "   1. Webseite → Admin → Rollen: Rechte „mail.webmail“/„mail.send“ (Postfach mit Anmeldung) und „mail.admin“ (Admin-Postfach) vergeben."
        echo "   2. ghostnode mailcow sync      Postfächer, Aliasse, Admin-Postfach anlegen (läuft danach alle 5 min von selbst)"
        echo "   3. ghostnode mailcow import    alte Mails übernehmen (wiederholbar, Quelle bleibt)"
        echo "   4. ghostnode backup && ghostnode mailcow umschalten     · zurück jederzeit: ghostnode mailcow zurueck"
        echo "  Zugang zur Mailcow-Verwaltung (Benutzer admin): $MCOW_ADMIN_FILE – dort Zwei-Faktor einrichten. Einzelheiten: server/ROOTSERVER.md → Mailcow"
    fi
}
mcow_remove() {   # Container + nginx + Dienst weg – Postfächer (Docker-Volumes), Schlüssel und Einstellungen bleiben; nur im parallelen Betrieb
    mcow_installed || die "Mailcow ist hier nicht eingerichtet."
    mcow_load
    [ "$MCOW_STAGE" != live ] || die "Mailcow hält gerade die Mail-Ports – zuerst: ghostnode mailcow zurueck"
    if [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        local a; read -r -p "  Mailcow abschalten und entfernen? Postfächer (Docker-Volumes) und Schlüssel bleiben. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "Mailcow entfernen"
    if [ -x "$MCOW_BACKUP_BIN" ]; then
        local brc=0; run_backup "$MCOW_BACKUP_BIN" || brc=$?
        if [ "$brc" = 0 ] || [ "$brc" = 3 ]; then ok "Backup vorher ($MCOW_BACKUP_DIR)"; else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi
    fi
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl disable "$MCOW_UNIT" >/dev/null 2>&1 || true; rm -f "$MCOW_UNIT_DIR/$MCOW_UNIT.service"; systemctl daemon-reload; fi
    [ -f "$MCOW_DIR/docker-compose.yml" ] && { mcow_run_log mcow_dc down --remove-orphans || warn "Container nicht sauber gestoppt – docker ps prüfen."; }   # ohne -v: die Volumes (Postfächer, Datenbank) bleiben
    rm -f "$MCOW_NGINX_DIR/sites-enabled/$MCOW_SITE" "$MCOW_NGINX_DIR/sites-available/$MCOW_SITE" "$MCOW_CERT_HOOK" "$CONF_DIR/backup.d/mailcow.sh" "${MCOW_STATE:-/var/lib/ghostnode/mailcow.json}"
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; fi
    if ! { declare -F rcw_on >/dev/null && rcw_on; }; then if declare -F rcw_front >/dev/null; then ( MAIL_HOST=$MCOW_HOST; rcw_front 0 ) || true; fi; fi
    if mcow_site_ok; then mcow_site oidc remove >/dev/null 2>&1 && ok "OIDC-App auf der Webseite entfernt"; fi
    mv -f "$MCOW_ENV" "$MCOW_ENV.entfernt" 2>/dev/null || true   # die Webseite erkennt Mailcow an dieser Datei – ohne sie läuft alles mit dem bisherigen Stack
    chmod 600 "$MCOW_ENV.entfernt" 2>/dev/null || true
    mv -f "$MCOW_CONF" "$MCOW_CONF.entfernt"
    ok "Entfernt. Behalten: Postfächer und Datenbank (Docker-Volumes mailcowdockerized_*), $MCOW_DIR (mailcow.conf), Schlüssel $MCOW_ENV.entfernt, $MCOW_ADMIN_FILE, Zertifikat."
    echo "  Wieder einschalten: mv $MCOW_ENV.entfernt $MCOW_ENV; ghostnode mailcow install   ·   Ganz löschen (von Hand, endgültig): cd $MCOW_DIR && docker compose down -v"
}
# ---- Zusatzdomains (z. B. eine alte Projekt-Domain): Domain + DKIM in Mailcow anlegen, DNS-Einträge ausgeben. Postfächer dort
# verwaltet man in Mailcow selbst – der Abgleich fasst fremde Domains nie an (inc/modules/mailcow.php: mcow_extra_domain).
mcow_dns_records() {   # mcow_dns_records DOMAIN SELEKTOR DKIM-TXT → „NAME<TAB>TTL<TAB>TYP<TAB>WERT“ (relativ zur Domain) – eine Quelle für
    # die Anzeige hier und für die eigenen Nameserver (ghostnode dns domain add/uebernehmen, Block „gn-dns“)
    local d=$1 sel=$2 txt=$3 h; h=${MCOW_HOST:-$(pf_mcow_host)}
    printf '@\t3600\tMX\t10 %s.\n' "$h"
    printf '@\t3600\tTXT\tv=spf1 mx -all\n'
    printf '_dmarc\t3600\tTXT\tv=DMARC1; p=quarantine; adkim=s; aspf=s\n'
    [ -n "$txt" ] && printf '%s._domainkey\t3600\tTXT\t%s\n' "$sel" "$txt"
    printf '_imaps._tcp\t3600\tSRV\t0 1 993 %s.\n' "$h"
    printf '_submissions._tcp\t3600\tSRV\t0 1 465 %s.\n' "$h"
    printf '_autodiscover._tcp\t3600\tSRV\t0 1 443 %s.\n' "$h"
    return 0
}
mcow_domain_dns() {   # mcow_domain_dns DOMAIN SELEKTOR DKIM-TXT → Einträge für die DNS-Verwaltung der Domain
    local d=$1 sel=$2 txt=$3 h n ttl t v; h=${MCOW_HOST:-$(pf_mcow_host)}
    echo "  DNS-Einträge für $d (beim Anbieter der Domain eintragen – mit eigenen Nameservern: ghostnode dns domain add $d):"
    while IFS=$'\t' read -r n ttl t v; do
        [ "$n" = @ ] && n="$d." || n="$n.$d."
        [ "$t" = TXT ] && v="\"$v\""
        printf '    %-30s %-4s %s\n' "$n" "$t" "$v"
    done < <(mcow_dns_records "$d" "$sel" "$txt")
    [ -n "$txt" ] || echo "    $sel._domainkey.$d. TXT   (Schlüssel: Mailcow-Admin → Konfiguration → ARC/DKIM-Schlüssel)"
    echo "  SRV-Einträge sind optional (Mail-Programme finden den Server selbst; Outlook über _autodiscover – kein CNAME: das Zertifikat gilt nur für $h)."
    echo "  Langer DKIM-Wert: lehnt das Panel ihn ab, in Stücke von höchstens 255 Zeichen teilen (\"…\" \"…\")."
    mcow_live || echo "  Hinweis: Mailcow läuft noch parallel – Mails für $d kommen erst nach „ghostnode mailcow umschalten“ an (Port 25)."
}
mcow_domain_cmd() {   # ghostnode mailcow domain [list|add DOMAIN|seite DOMAIN an|aus|status|fueralle DOMAIN an|aus]
    if [ "${1:-}" = seite ]; then mseite_cmd "${2:-}" "${3:-}"; return; fi   # Block „gn-mailseite“ („aus“ geht auch ohne Mailcow)
    mcow_installed || die "Mailcow ist nicht eingerichtet – zuerst: ghostnode mailcow install"
    mcow_load
    mcow_site_ok || die "Braucht die Webseite auf diesem Server (tools/mailcow.php)."
    local what=${1:-list} d=${2:-} out k v sel=dkim txt="" created=0 dk=0
    case "$what" in
        list|liste|"")
            out=$(mcow_site domain list 2>&1) || { printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /'; die "Mailcow-API nicht erreichbar."; }
            echo "  Domains in Mailcow (Domain · Art · Stand · Postfächer):"; printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /' ;;
        fueralle|für-alle)
            d=$(printf '%s' "$d" | tr 'A-Z' 'a-z'); v=${3:-}
            mail_domain_ok "$d" && { [ "$v" = an ] || [ "$v" = aus ]; } || die "Aufruf: ghostnode mailcow domain fueralle DOMAIN an|aus"
            step "Zweite Adresse für alle Konten – $d $v"
            out=$(mcow_site domain fueralle "$d" "$v" 2>&1) || { printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /'; die "Nichts geändert – Details oben."; }
            ok "Gespeichert – der Abgleich läuft jetzt"
            ( mcow_sync ) || true ;;
        add|neu|hinzufuegen|hinzufügen)
            d=$(printf '%s' "$d" | tr 'A-Z' 'a-z')
            mail_domain_ok "$d" || die "Aufruf: ghostnode mailcow domain add DOMAIN (z. B. sylvanclub.eu)"
            step "Zusatzdomain $d in Mailcow"
            out=$(mcow_site domain add "$d" 2>&1) || { printf '%s\n' "$out" | cut -c1-200 | sed 's/^/    /'; die "Domain $d nicht angelegt – Details oben."; }
            while IFS='=' read -r k v; do case "$k" in created) created=$v ;; dkim_created) dk=$v ;; selector) [[ "$v" =~ ^[A-Za-z0-9_-]{1,40}$ ]] && sel=$v ;; dkim_txt) txt=$v ;; esac; done <<<"$out"
            if [ "$created" = 1 ]; then ok "Domain $d angelegt"; else ok "Domain $d war schon da"; fi
            [ "$dk" = 1 ] && ok "DKIM-Schlüssel erzeugt (Selektor „$sel“, 2048 Bit)"
            mcow_domain_dns "$d" "$sel" "$txt"
            echo "  Postfächer/Aliasse für $d: https://${MCOW_HOST:-$(pf_mcow_host)}/admin → E-Mail → Konfiguration (alte Mails: dort „Sync-Jobs“ vom alten Anbieter)." ;;
        *) die "Aufruf: ghostnode mailcow domain [list|add DOMAIN|seite DOMAIN an|aus|status|fueralle DOMAIN an|aus]" ;;
    esac
}

cmd_mailcow() {
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    local sub=${pos[0]:-status}
    [ "$sub" = status ] || [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    case "$sub" in
        status) mcow_status ;;
        install|update)
            if [ "$sub" = update ] && ! mcow_installed; then die "Nicht eingerichtet – zuerst: ghostnode mailcow install"; fi
            mcow_install ;;
        sync|abgleich) mcow_installed || die "Nicht eingerichtet."; mcow_load; mcow_sync || exit 1 ;;
        import|uebernehmen|übernehmen) mcow_installed || die "Nicht eingerichtet."; mcow_load; step "Alte Mails nach Mailcow übernehmen"; ( mcow_sync ) || true; ( mcow_dkim_import ) || true; mcow_import || exit 1 ;;
        umschalten|switch) mcow_switch ;;
        domain|domains|domaene|domäne) mcow_domain_cmd "${pos[1]:-list}" "${pos[2]:-}" "${pos[3]:-}" ;;   # Zusatzdomains (z. B. alte Projekt-Domain)
        zurueck|zurück|rollback) mcow_back ;;
        remove|entfernen) mcow_remove ;;
        theme|look) mcow_theme_cmd "${pos[1]:-status}" ;;
        avatar|avatare|profilbilder) mcow_avatar_cmd "${pos[1]:-status}" ;;
        logs|log) mcow_installed || die "Nicht eingerichtet."; mcow_load
            mcow_dc logs --no-color --tail 40 nginx-mailcow php-fpm-mailcow postfix-mailcow dovecot-mailcow 2>&1 | cut -c1-300 | sed -E "s/(pass(wor[dt])?|secret|token|api[-_]?key)([^=:]{0,40}[=:] *)(['\"]?)[^ '\",;]{6,}/\1\3\4•••/Ig" || true
            if [ -f "$MCOW_LOG" ]; then echo "── $MCOW_LOG"; tail -n 30 "$MCOW_LOG"; fi ;;
        *) die "Aufruf: ghostnode mailcow [status|install|update|sync|import|umschalten|domain|zurueck|theme|avatar|logs|remove]" ;;
    esac
}
# <<< gn-mailcow
