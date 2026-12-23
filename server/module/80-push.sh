# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-push: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-push (🔔 GhostPush: eigener Meldedienst ntfy unter push.<domain> – Tests: tools/tests/push_root_test.sh, ghostpush_test.php)
# Eigene Umsetzung. Gelesen, nichts übernommen: ntfy-Doku docs.ntfy.sh/install, /config, /publish, /subscribe/phone und der Quelltext von
# ntfy 2.39.0 (server/server_admin.go); ntfy selbst (Apache-2.0 / GPL-2.0, github.com/binwiederhier/ntfy) läuft unverändert.
#   Dienst   ghostnode-push.service, eigener Benutzer, NUR 127.0.0.1:$PUSH_PORT, alles verboten (auth-default-access deny-all), keine
#            Registrierung, keine Anmeldung in der Weboberfläche, Weboberfläche aus, keine Anhänge, Nachrichten 12 h, kein upstream (ntfy.sh).
#   nginx    push.<domain>: eigener Block, eigenes Zertifikat, kein Zugriffsprotokoll; NUR /v1/health und /gn_<thema>/(json|sse|raw|ws|auth)
#            lesend – keine Veröffentlichung, keine Verwaltung, kein /v1/users|account|metrics von außen.
#   Zugang   $PUSH_ENV (0640 root:<Web-Benutzer>): Verwaltungs-Token (Benutzer anlegen/löschen) und Sende-Token (nur gn_* schreiben).
#            Geräte legt die Webseite an (Mein Bereich → GhostPush), nie root, nie ein Passwort im Protokoll.
#   Lauf     ghostnode-push-lauf.timer (jede Minute) → /usr/local/sbin/ghostnode-push-melden (server/libexec/ghostnode-push.sh)
#   Befehl   ghostnode push [status|install|update [--neu]|check|test|remove [--ja]] [--host=push.DOMAIN]   (--neu = frische Dienst-Zugänge)
# Neue Version: https://github.com/binwiederhier/ntfy/releases lesen, PUSH_VERSION und beide SHA-256 (checksums.txt UND selbst
# nachgerechnet an der heruntergeladenen Datei) ändern. Stand 2.39.0 (2026-12-22, Sicherheitsausgabe).
PUSH_VERSION=2.39.0
PUSH_SHA256_AMD64=42fa440d6a6fa141eb1a7e4ae410be9d47e42589401b861f68cfbb5d93b9c7bb
PUSH_SHA256_ARM64=bbc4d6db1d16c6eef630fb217698c867c5bbe7260c0036e090cb1e62c7da1bbf
PUSH_PORT=18140                                   # nur 127.0.0.1 (nächster freier Bereich nach 18130–18132)
PUSH_USER=gn-ntfy
PUSH_UNIT=ghostnode-push
PUSH_DIR=${PUSH_DIR:-/opt/ghostnode/ntfy}
PUSH_CONF_DIR=${PUSH_CONF_DIR:-/etc/gn-ntfy}       # eigener Ordner: der Dienst-Benutzer darf /etc/ghostnode nicht sehen
PUSH_DATA=${PUSH_DATA:-/var/lib/ghostnode-ntfy}
PUSH_ENV=${PUSH_ENV:-$CONF_DIR/ntfy.env}
PUSH_UNIT_DIR=${PUSH_UNIT_DIR:-/etc/systemd/system}
PUSH_NGINX_DIR=${PUSH_NGINX_DIR:-/etc/nginx}
PUSH_LE_LIVE=${PUSH_LE_LIVE:-/etc/letsencrypt/live}
PUSH_ACME=${PUSH_ACME:-/var/www/letsencrypt}
PUSH_HELPER=${PUSH_HELPER:-/usr/local/sbin/ghostnode-push-melden}
PUSH_HOOK=${PUSH_HOOK:-$CONF_DIR/backup.d/push.sh}
PUSH_BASE_URL=${PUSH_BASE_URL:-https://github.com/binwiederhier/ntfy/releases/download}
PUSH_NAME=ghostnode-push

push_env_val() { [ -f "$PUSH_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$PUSH_ENV" | tail -n 1; }   # nur lesen, nie ausführen
push_installed() { [ -f "$PUSH_ENV" ] && [ -x "$PUSH_DIR/ntfy" ]; }
push_tool() { printf '%s' "${WEB_DIR:-/nonexistent}/tools/ghostpush.php"; }
push_host() {   # --host= > gespeichert > push.<domain>; nie die Adresse der Webseite selbst
    local h='' a
    for a in "${ARGS[@]}"; do [[ "$a" == --host=* ]] && h=${a#--host=}; done
    [ -n "$h" ] || h=$(push_env_val PUSH_URL); h=${h#https://}
    [ -n "$h" ] || h="push.${DOMAIN:-}"
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    [[ "$h" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "Ungültige Adresse für GhostPush: $h"
    [ "$h" != "${DOMAIN:-}" ] && [ "$h" != "www.${DOMAIN:-}" ] || die "GhostPush braucht eine EIGENE Adresse, nicht die der Webseite."
    printf '%s' "$h"
}
push_arch() { case "$(dpkg --print-architecture 2>/dev/null)" in amd64) echo amd64 ;; arm64) echo arm64 ;; *) return 1 ;; esac; }

push_download() {   # feste Version laden, SHA-256 prüfen, dann erst entpacken; alte Versionen bleiben (Rückweg)
    local arch want tmp file dst
    arch=$(push_arch) || die "GhostPush gibt es nur für amd64/arm64."
    want=$PUSH_SHA256_AMD64; [ "$arch" = arm64 ] && want=$PUSH_SHA256_ARM64
    dst=$PUSH_DIR/ntfy-$PUSH_VERSION
    if [ ! -x "$dst/ntfy" ]; then
        file=ntfy_${PUSH_VERSION}_linux_${arch}.tar.gz
        tmp=$(mktemp -d) || die "Kein temporärer Ordner."
        curl -fsSL -m 300 -o "$tmp/$file" "$PUSH_BASE_URL/v$PUSH_VERSION/$file" || { rm -rf "$tmp"; die "ntfy $PUSH_VERSION ließ sich nicht laden – nichts geändert."; }
        printf '%s  %s\n' "$want" "$tmp/$file" | sha256sum -c --quiet - >/dev/null 2>&1 || { rm -rf "$tmp"; die "Prüfsumme von $file stimmt NICHT – nichts installiert."; }
        tar -xzf "$tmp/$file" -C "$tmp" "ntfy_${PUSH_VERSION}_linux_${arch}/ntfy" || { rm -rf "$tmp"; die "Archiv $file hat nicht den erwarteten Inhalt – nichts installiert."; }
        install -d -m 0755 "$PUSH_DIR" "$dst"
        install -m 0755 "$tmp/ntfy_${PUSH_VERSION}_linux_${arch}/ntfy" "$dst/ntfy"
        rm -rf "$tmp"
        ok "ntfy $PUSH_VERSION geladen und geprüft"
    fi
    ln -sfn "ntfy-$PUSH_VERSION/ntfy" "$PUSH_DIR/ntfy"
}
push_as() { runuser -u "$PUSH_USER" -- "$@" </dev/null; }   # Dateien im Ordner des Dienstes nie als root anfassen (Verknüpfungen)
push_wait() { local i=0; while [ $i -lt 30 ] && ! push_health; do sleep 1; i=$((i + 1)); done; push_health; }
push_back() {   # push_back ALTES-ZIEL – neue Version startet nicht: altes Programm und Benutzer-Datenbank von vorher (Nachrichten dürfen weg)
    [ -n "$1" ] && [ -x "$PUSH_DIR/$1" ] || return 1
    svc stop "$PUSH_UNIT" || true
    ln -sfn "$1" "$PUSH_DIR/ntfy"
    push_as rm -f "$PUSH_DATA/cache.db" "$PUSH_DATA/cache.db-wal" "$PUSH_DATA/cache.db-shm"
    if push_as test -f "$PUSH_DATA/user.db.vorher"; then push_as rm -f "$PUSH_DATA/user.db-wal" "$PUSH_DATA/user.db-shm"; push_as mv -f "$PUSH_DATA/user.db.vorher" "$PUSH_DATA/user.db"; fi
    svc restart "$PUSH_UNIT" || true
    push_wait
}
push_prune() {   # nur die laufende und die vorige Version behalten (je rund 80 MB)
    local d keep=" $(dirname "$(readlink "$PUSH_DIR/ntfy")") $(dirname "${1:-x/x}") "
    for d in "$PUSH_DIR"/ntfy-[0-9]*; do
        [ -d "$d" ] && [ ! -L "$d" ] && [[ "$keep" != *" ${d##*/} "* ]] && rm -rf "${d:?}"
    done
    return 0
}
push_yml_text() {   # push_yml_text HOST
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostPush (ntfy). Nicht von Hand ändern, „ghostnode push update“ schreibt neu.
base-url: "https://$1"
listen-http: "127.0.0.1:$PUSH_PORT"
auth-file: "$PUSH_DATA/user.db"
auth-default-access: "deny-all"
cache-file: "$PUSH_DATA/cache.db"
cache-duration: "12h"
enable-signup: false
enable-login: false
enable-reservations: false
require-login: false
web-root: "disable"
behind-proxy: true
visitor-request-limit-exempt-hosts: "127.0.0.1"
message-size-limit: "4k"
log-level: "warn"
EOF
}
push_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostPush (ntfy), nur 127.0.0.1:$PUSH_PORT
[Unit]
Description=GhostPush (eigener Meldedienst, ntfy)
After=network-online.target
Wants=network-online.target

[Service]
User=$PUSH_USER
Group=$PUSH_USER
ExecStart=$PUSH_DIR/ntfy serve --config $PUSH_CONF_DIR/server.yml
Restart=on-failure
RestartSec=5
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$PUSH_DATA
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProcSubset=pid
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictSUIDSGID=true
RestrictNamespaces=true
RestrictRealtime=true
LockPersonality=true
RemoveIPC=true
MemoryDenyWriteExecute=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
IPAddressDeny=any
IPAddressAllow=localhost
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
MemoryMax=256M
TasksMax=64
LimitNOFILE=8192

[Install]
WantedBy=multi-user.target
EOF
}
push_timer_units() {
    cat > "$PUSH_UNIT_DIR/$PUSH_UNIT-lauf.service" <<EOF
# erzeugt von ghostnode-root.sh – GhostPush: Warnwege anbinden und Warteschlange zustellen
[Unit]
Description=GhostPush-Lauf

[Service]
Type=oneshot
ExecStart=$PUSH_HELPER lauf
TimeoutStartSec=300
Nice=10
EOF
    cat > "$PUSH_UNIT_DIR/$PUSH_UNIT-lauf.timer" <<EOF
# erzeugt von ghostnode-root.sh – jede Minute
[Unit]
Description=GhostPush-Lauf (jede Minute)

[Timer]
OnBootSec=2min
OnUnitInactiveSec=1min
AccuracySec=10s
Unit=$PUSH_UNIT-lauf.service

[Install]
WantedBy=timers.target
EOF
}
push_cli() { runuser -u "$PUSH_USER" -- "$PUSH_DIR/ntfy" "$@" </dev/null; }   # NTFY_PASSWORD nur über die Umgebung, nie als Argument
push_new_token() {   # push_new_token BENUTZER → Token auf stdout (nie auf den Bildschirm)
    local out
    out=$(push_cli token --config "$PUSH_CONF_DIR/server.yml" add "$1" 2>&1) || return 1
    [[ "$out" =~ (tk_[a-z0-9]{29}) ]] || return 1
    printf '%s' "${BASH_REMATCH[1]}"
}
push_api_ok() {   # gilt der Verwaltungs-Token? (Token über eine 0600-Datei, nie argv)
    local tok cfg code
    tok=$(push_env_val PUSH_ADMIN_TOKEN); [ -n "$tok" ] || return 1
    cfg=$(mktemp) || return 1; chmod 600 "$cfg"; printf 'header = "Authorization: Bearer %s"\n' "$tok" > "$cfg"
    code=$(curl -s -o /dev/null -m 8 -w '%{http_code}' --config "$cfg" "http://127.0.0.1:$PUSH_PORT/v1/users" 2>/dev/null) || code=000
    rm -f "$cfg"; [ "$code" = 200 ]
}
push_health() { curl -s -m 5 "http://127.0.0.1:$PUSH_PORT/v1/health" 2>/dev/null | grep -q '"healthy":true'; }
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
push_accounts() {   # zwei Dienst-Konten + Zugang für die Webseite; gültiger Zugang bleibt (außer mit --neu), Geräte-Konten bleiben immer
    local host=$1 u pw neu=0 PUSH_URL PUSH_LOCAL PUSH_ADMIN_TOKEN PUSH_SEND_TOKEN PUSH_SITE yml=$PUSH_CONF_DIR/server.yml
    PUSH_URL="https://$host"; PUSH_LOCAL="http://127.0.0.1:$PUSH_PORT"; PUSH_SITE="https://${DOMAIN}"
    [[ " ${ARGS[*]:-} " == *" --neu "* ]] && neu=1
    if [ "$neu" = 0 ] && push_api_ok && [ -n "$(push_env_val PUSH_SEND_TOKEN)" ]; then
        PUSH_ADMIN_TOKEN=$(push_env_val PUSH_ADMIN_TOKEN); PUSH_SEND_TOKEN=$(push_env_val PUSH_SEND_TOKEN)
    else
        for u in gn-admin gn-send; do
            push_cli user --config "$yml" del "$u" >/dev/null 2>&1 || true
            pw=$(rand 40)
            if [ "$u" = gn-admin ]; then ( export NTFY_PASSWORD=$pw; push_cli user --config "$yml" add --role=admin "$u" >/dev/null 2>&1 ) || die "GhostPush: Konto $u ließ sich nicht anlegen."
            else ( export NTFY_PASSWORD=$pw; push_cli user --config "$yml" add "$u" >/dev/null 2>&1 ) || die "GhostPush: Konto $u ließ sich nicht anlegen."; fi
        done
        pw=''
        push_cli access --config "$yml" gn-send 'gn_*' write-only >/dev/null 2>&1 || die "GhostPush: Senderecht ließ sich nicht setzen."
        PUSH_ADMIN_TOKEN=$(push_new_token gn-admin) || die "GhostPush: kein Verwaltungs-Token."
        PUSH_SEND_TOKEN=$(push_new_token gn-send) || die "GhostPush: kein Sende-Token."
        ok "Dienst-Konten angelegt (Zugang nur in $PUSH_ENV)"
    fi
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$PUSH_ENV" PUSH_URL PUSH_LOCAL PUSH_ADMIN_TOKEN PUSH_SEND_TOKEN PUSH_SITE )
    chown root:"$APP_USER" "$PUSH_ENV" "$CONF_DIR" 2>/dev/null || true
    chmod 640 "$PUSH_ENV"; chmod 750 "$CONF_DIR"
}
push_nginx_proxy() {   # gemeinsame Weiterleitung an den Dienst (IP nur aus der Verbindung, nie aus der Anfrage)
    echo "        limit_except GET OPTIONS { deny all; }"
    echo "        proxy_pass http://127.0.0.1:$PUSH_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_buffering off;"
    echo "        proxy_request_buffering off;"
    echo "        proxy_read_timeout 1h;"
    echo "        proxy_send_timeout 1h;"
}
push_nginx_conf() {   # push_nginx_conf HOST TLS(0|1) → vhost; ohne Zertifikat nur ACME + 503 (nie unverschlüsselt)
    local host=$1 v6='' cert="$PUSH_LE_LIVE/$1" hsts topics='gn_[0-9a-f]{32}(,gn_[0-9a-f]{32}){0,7}'
    [ -s /proc/net/if_inet6 ] && v6=1
    hsts="max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')"
    echo "# erzeugt von ghostnode-root.sh – 🔔 GhostPush für $host (nicht von Hand ändern, „ghostnode push update“ schreibt neu)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$PUSH_NAME.error.log crit;"
    echo "    location /.well-known/acme-challenge/ { root $PUSH_ACME; }"
    if [ "$2" = 1 ]; then echo "    location / { return 404; }"; else echo "    location / { return 503; }"; fi   # nie unverschlüsselt weiterleiten (Zugangsdaten)
    echo "}"
    [ "$2" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"$hsts\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy no-referrer always;"
    echo "    access_log off;"                                             # Themen stehen in der Adresse
    echo "    error_log /var/log/nginx/$PUSH_NAME.error.log crit;"
    echo "    client_max_body_size 1k;"
    # der Dienst bekommt die Adresse unverändert – deshalb nur Schreibweisen, die nginx und der Dienst gleich lesen (keine Kodierung außer dem Komma, kein „#“, kein „.“)
    echo "    if (\$request_uri !~ \"^/([-_A-Za-z0-9/,]|%2[Cc])*(\\?[^#]*)?\$\") { return 404; }"
    echo "    location = /v1/health {"; push_nginx_proxy; echo "    }"
    echo "    location ~ \"^/$topics/ws\$\" {"; push_nginx_proxy
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "    }"
    echo "    location ~ \"^/$topics/(json|sse|raw|auth)\$\" {"; push_nginx_proxy
    echo "        proxy_set_header Connection \"\";"
    echo "    }"
    echo "    location / { return 404; }"
    echo "}"
}
push_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen → 0 ok
    local host=$1 f="$PUSH_NGINX_DIR/sites-available/$PUSH_NAME.conf" l="$PUSH_NGINX_DIR/sites-enabled/$PUSH_NAME.conf" bak='' tls=0 why
    command -v nginx >/dev/null || { warn "GhostPush: nginx fehlt – zuerst: ghostnode install"; return 1; }
    [ -s "$PUSH_LE_LIVE/$host/fullchain.pem" ] && [ -s "$PUSH_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$PUSH_NGINX_DIR/sites-available" "$PUSH_NGINX_DIR/sites-enabled" "$PUSH_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    push_nginx_conf "$host" "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        warn "GhostPush: nginx-Konfiguration fehlerhaft – zurückgenommen: $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostPush: nginx ließ sich nicht neu laden."; return 1; }
    [ "$tls" = 1 ] && ok "nginx: https://$host/ → nur die Geräte-Themen (lesend) und /v1/health" || warn "nginx: $host noch ohne Zertifikat – nur 503 (DNS prüfen, dann: ghostnode push update)"
}
push_cert() {
    local host=$1 out
    [ -s "$PUSH_LE_LIVE/$host/fullchain.pem" ] && [ -s "$PUSH_LE_LIVE/$host/privkey.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode push update"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host."; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$PUSH_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode push update"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
push_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Benutzer-Datenbank und Einstellungen, NICHT die Nachrichten
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: GhostPush (Benutzer und Rechte, keine Nachrichten; ntfy.env liegt in den Einstellungen)
if [ -f $PUSH_DATA/user.db ]; then
    { python3 -I -c 'import sqlite3, sys
s = sqlite3.connect("file:" + sys.argv[1] + "?mode=ro", uri=True); d = sqlite3.connect(sys.argv[2]); s.backup(d); d.close(); s.close()' $PUSH_DATA/user.db "\$W/push-benutzer.db" \\
      && chmod 600 "\$W/push-benutzer.db" && cp $PUSH_CONF_DIR/server.yml "\$W/push-server.yml"; } \\
        || { echo "GhostPush-Backup fehlgeschlagen" >&2; PUSH_BACKUP_FEHLER=1; }
fi
EOF
}
push_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web && [ -f "$(push_tool)" ] || die "GhostPush braucht die Webseite auf diesem Server mit aktuellem Stand – zuerst: ghostnode update"
    [ "${FRONT:-nginx}" = nginx ] || die "GhostPush braucht nginx vorne."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostPush braucht systemd."
    push_arch >/dev/null || die "GhostPush gibt es nur für amd64/arm64."
    local free; free=$(df -Pk "${PUSH_FREE_DIR:-/var}" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge 1048576 ] || die "Zu wenig freier Platz für GhostPush (mindestens 1 GB)."
}
push_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar
    local host tmp old=''
    host=$(push_host) || return 1
    step "🔔 GhostPush – $host"
    push_preflight
    if ! push_installed; then need_port "$PUSH_PORT" ntfy; fi
    svc_user "$PUSH_USER"
    old=$(readlink "$PUSH_DIR/ntfy" 2>/dev/null || true)
    push_download
    install -d -m 0750 "$PUSH_CONF_DIR"; chown "root:$PUSH_USER" "$PUSH_CONF_DIR" 2>/dev/null || true
    install -d -m 0700 "$PUSH_DATA"; chown "$PUSH_USER:$PUSH_USER" "$PUSH_DATA" 2>/dev/null || true
    tmp=$(mktemp "$PUSH_CONF_DIR/.yml.XXXXXX") || die "Kann $PUSH_CONF_DIR nicht beschreiben."
    push_yml_text "$host" > "$tmp"; chmod 640 "$tmp"; chown "root:$PUSH_USER" "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$PUSH_CONF_DIR/server.yml"
    push_unit_text > "$PUSH_UNIT_DIR/$PUSH_UNIT.service"; chmod 644 "$PUSH_UNIT_DIR/$PUSH_UNIT.service"
    systemctl daemon-reload
    if [ -n "$old" ] && [ "$old" != "ntfy-$PUSH_VERSION/ntfy" ] && push_as test -f "$PUSH_DATA/user.db"; then   # Versionswechsel: Stand vorher sichern
        svc stop "$PUSH_UNIT" || true
        push_as cp -f "$PUSH_DATA/user.db" "$PUSH_DATA/user.db.vorher" || { push_back "$old" || true; die "GhostPush: Sicherung vor dem Versionswechsel nicht möglich – alte Version läuft weiter."; }
    else old=''; fi
    svc enable "$PUSH_UNIT"
    svc restart "$PUSH_UNIT" || true   # neue Einstellungen bzw. Programmversion übernehmen (push_wait prüft)
    if ! push_wait; then
        push_back "$old" && die "GhostPush: ntfy $PUSH_VERSION startet nicht – zurück auf ${old%%/*} (journalctl -u $PUSH_UNIT)."
        die "GhostPush antwortet nicht auf 127.0.0.1:$PUSH_PORT – journalctl -u $PUSH_UNIT"
    fi
    if [ -n "$old" ]; then push_as rm -f "$PUSH_DATA/user.db.vorher"; push_prune "$old"; fi
    ok "läuft auf 127.0.0.1:$PUSH_PORT (von außen nur über nginx)"
    push_accounts "$host"
    gn_libexec_install ghostnode-push.sh "$PUSH_HELPER" 0700 WEB_DIR="$WEB_DIR" APP_USER="$APP_USER" PUSH_ENV="$PUSH_ENV"
    push_timer_units
    systemctl daemon-reload
    systemctl enable --now "$PUSH_UNIT-lauf.timer" >/dev/null 2>&1 || warn "GhostPush: Timer nicht eingeschaltet – systemctl status $PUSH_UNIT-lauf.timer"
    install -d -m 0750 "$CONF_DIR/backup.d"
    push_hook_text > "$PUSH_HOOK"; chmod 640 "$PUSH_HOOK"
    if dns_ok "$host"; then push_cert "$host" || true
    else warn "GhostPush: $host zeigt (noch) nicht auf diesen Server – DNS-Eintrag anlegen, dann: ghostnode push update"; fi
    push_nginx "$host" || return 1
    echo "  Weiter: Webseite → Mein Bereich → GhostPush → Gerät hinzufügen (Zwei-Faktor nötig), dann: ghostnode push test"
}
push_status() {
    step "🔔 GhostPush"
    push_installed || { warn "nicht eingerichtet – ghostnode push install"; return 0; }
    local host; host=$(push_host) || return 1
    ok "Adresse: $host · ntfy $PUSH_VERSION"
    is_active "$PUSH_UNIT" && ok "Dienst läuft" || warn "Dienst läuft nicht – journalctl -u $PUSH_UNIT"
    is_active "$PUSH_UNIT-lauf.timer" && ok "Lauf (jede Minute) aktiv" || warn "Timer aus – ghostnode push update"
    push_health && ok "antwortet auf 127.0.0.1:$PUSH_PORT" || warn "antwortet nicht auf 127.0.0.1:$PUSH_PORT"
    [ -s "$PUSH_LE_LIVE/$host/fullchain.pem" ] && ok "Zertifikat vorhanden" || warn "kein Zertifikat für $host – ghostnode push update"
    [ -f "$PUSH_NGINX_DIR/sites-enabled/$PUSH_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode push update"
    [ -f "$(push_tool)" ] && (cd "$WEB_DIR" && runuser -u "$APP_USER" -- php "$(push_tool)" status </dev/null) | sed 's/^/  /' || warn "Zahlen nicht lesbar"
    return 0
}
push_code() { curl -s -o /dev/null -m 8 -w '%{http_code}' "$@" 2>/dev/null || true; }
push_check() {   # Sicherheits-Selbsttest (nur lesen): anonym nichts, Verwaltung von außen gesperrt
    push_installed || return 0
    local host base="http://127.0.0.1:$PUSH_PORT" t=gn_00000000000000000000000000000000
    host=$(push_host) || return 0
    push_health && ok "GhostPush: antwortet" || { fail "GhostPush: antwortet nicht – ghostnode push status"; return 0; }
    [ "$(push_code "$base/$t/json?poll=1")" = 403 ] && ok "GhostPush: ohne Anmeldung nichts lesbar" || fail "GhostPush: ohne Anmeldung LESBAR – ghostnode push update"
    [ "$(push_code -d x "$base/$t")" = 403 ] && ok "GhostPush: ohne Anmeldung nichts sendbar" || fail "GhostPush: ohne Anmeldung SENDBAR – ghostnode push update"
    if [ -s "$PUSH_LE_LIVE/$host/fullchain.pem" ]; then
        [ "$(push_code --resolve "$host:443:127.0.0.1" "https://$host/v1/users")" = 404 ] && ok "GhostPush: Verwaltung von außen gesperrt" || fail "GhostPush: /v1/users von außen erreichbar – ghostnode push update"
    fi
}
push_test() {
    push_installed || die "GhostPush ist nicht eingerichtet – zuerst: ghostnode push install"
    (cd "$WEB_DIR" && runuser -u "$APP_USER" -- php "$(push_tool)" test </dev/null) || die "Testmeldung nicht zugestellt – ghostnode push status"
}
push_cert_remove() {   # nur das eigene Zertifikat (gilt nur für diese Adresse, sonst nirgends benutzt)
    local host=$1 pem="$PUSH_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | sort -u || true)
    used=$(grep -RlF "/live/$host/" "$PUSH_NGINX_DIR/sites-enabled" "$PUSH_NGINX_DIR/conf.d" 2>/dev/null | head -n 1 || true)
    if [ "$host" != ghostnode ] && [ "$names" = "DNS:$host" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt (geteilt oder nicht eindeutig)"; fi
}
push_remove() {   # alles weg: Dienst, Timer, nginx, Zertifikat, Zugang, Daten, Geräte-Einträge der Webseite
    local host a ja=0 ans=''
    push_installed || [ -f "$PUSH_ENV" ] || [ -d "$PUSH_DATA" ] || [ -d "$PUSH_DIR" ] || die "GhostPush ist nicht eingerichtet."   # auch nach einem abgebrochenen Lauf
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „ghostnode push remove --ja“."
        read -r -p "  GhostPush samt allen Geräten entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    host=$(push_env_val PUSH_URL); host=${host#https://}
    step "🔔 GhostPush entfernen"
    systemctl disable --now "$PUSH_UNIT-lauf.timer" "$PUSH_UNIT" >/dev/null 2>&1 || true
    rm -f "$PUSH_UNIT_DIR/$PUSH_UNIT.service" "$PUSH_UNIT_DIR/$PUSH_UNIT-lauf.service" "$PUSH_UNIT_DIR/$PUSH_UNIT-lauf.timer" "$PUSH_HELPER" "$PUSH_HOOK"
    systemctl daemon-reload 2>/dev/null || true
    if [ -f "$(push_tool)" ]; then (cd "$WEB_DIR" && runuser -u "$APP_USER" -- php "$(push_tool)" entfernt </dev/null) >/dev/null 2>&1 || warn "Geräte-Einträge der Webseite ließen sich nicht löschen."; fi
    rm -f "$PUSH_NGINX_DIR/sites-enabled/$PUSH_NAME.conf" "$PUSH_NGINX_DIR/sites-available/$PUSH_NAME.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] && push_cert_remove "$host"
    rm -f "$PUSH_ENV"
    [ "$(basename "$PUSH_DATA")" = ghostnode-ntfy ] && rm -rf "${PUSH_DATA:?}"
    [ "$(basename "$PUSH_CONF_DIR")" = gn-ntfy ] && rm -rf "${PUSH_CONF_DIR:?}"
    [ "$(basename "$PUSH_DIR")" = ntfy ] && rm -rf "${PUSH_DIR:?}"
    rm -rf /var/lib/ghostnode-push
    ok "GhostPush entfernt – „ghostnode update“ richtet es nicht wieder ein."
}
cmd_push() {   # ghostnode push [status|install|update [--neu]|check|test|remove [--ja]] [--host=…]
    local pos=() a use="Aufruf: ghostnode push [status|install|update [--neu]|check|test|remove [--ja]] [--host=push.DOMAIN]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --host=*|--ja|--neu) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) push_status ;;
        install|an) push_install || exit 1 ;;
        update) push_installed || die "GhostPush ist nicht eingerichtet – zuerst: ghostnode push install"; push_install || exit 1 ;;
        check) push_installed || die "GhostPush ist nicht eingerichtet."; push_check; [ "$FAILS" = 0 ] || exit 1 ;;
        test) push_test ;;
        remove|entfernen) push_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-push
