# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-voiceweb: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-voiceweb (🎙 GhostVoice Web: Sprachraum im Browser – Brücke ghostvoice-bridge; Tests: tools/tests/voiceweb_root_test.sh, tools/tests/voiceweb_test.php)
# Eigene Umsetzung (Besitzerin 2026-12-18: eigener Dienst mit eigener Subdomain auf dem JETZIGEN Server, späterer Umzug über die Ziel-Adresse).
# Gelesen, nichts übernommen: systemd.exec(5), systemd.resource-control(5), nginx-Doku „WebSocket proxying“, murmur.ini (autoban*).
#   Code     server/voiceweb/ (Node.js, nur eingebaute Module – keine Fremdbibliotheken, nichts herunterzuladen) → $VW_DIR, root-eigen, nur lesbar.
#   Dienst   ghostnode-voiceweb als eigener Systembenutzer gn-voiceweb, nur 127.0.0.1:$VW_PORT, gehärtete Unit (kein Schreiben außer $VW_DATA,
#            keine Rechte, Node ohne eval/new Function). Von außen nur wss://voiceweb.<domain>/ws über nginx (TLS, HSTS, Bremse je Adresse).
#   Mumble   Die Brücke verbindet je Browser-Sitzung zum vorhandenen mumble-server (Standard 127.0.0.1:64738, Zertifikat gegen voice.<domain>
#            geprüft) mit eigenem Client-Zertifikat ($VW_DATA/client.*) und dem Einmal-Token gnv1, das die Webseite beim Einlösen ausstellt.
#            Zweiter Host später: ghostnode voice web install --mumble=voice.example.org:64738 (Ziel-Adresse bleibt in $VW_ENV).
#   Schlüssel $VW_ENV (0640 root:root, systemd liest sie): Token-Schlüssel + Einlöse-Schlüssel (zufällig, bleiben bei update); die Webseite
#            bekommt dieselben Werte über den PHP-FPM-Pool + web.env (GN_VOICEWEB_*). Nie in Git, argv oder Ausgaben.
#   Befehl   ghostnode voice web [status|install|update|remove] [--host=voiceweb.DOMAIN] [--mumble=HOST:PORT] [--mumble-name=NAME]
VW_UNIT=ghostnode-voiceweb
VW_USER=gn-voiceweb
VW_PORT=${VW_PORT:-18105}                                   # nur 127.0.0.1
VW_DIR=${VW_DIR:-/opt/ghostnode/voiceweb}
VW_DATA=${VW_DATA:-/var/lib/ghostnode-voiceweb}             # Client-Zertifikat der Brücke – gehört dem Dienst (0700)
VW_ENV=${VW_ENV:-$CONF_DIR/voiceweb.env}
VW_UNIT_DIR=${VW_UNIT_DIR:-/etc/systemd/system}
VW_NGINX_DIR=${VW_NGINX_DIR:-/etc/nginx}
VW_LE_LIVE=${VW_LE_LIVE:-/etc/letsencrypt/live}
VW_APACHE_CONF=${VW_APACHE_CONF:-/etc/apache2/conf-available/ghostnode-security.conf}
VW_WEB_VARS=(GN_VOICEWEB_URL GN_VOICEWEB_TOKEN_SECRET GN_VOICEWEB_REDEEM_SECRET)
vw_src() { echo "${VW_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/voiceweb}"; }
vw_installed() { [ -f "$VW_DIR/app.js" ] && [ -f "$VW_ENV" ]; }
vw_val() { [ -f "$1" ] || return 0; sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1; }   # Wert aus einer save_kv-Datei lesen, ohne sie auszuführen
vw_opt() { local a; for a in "${ARGS[@]}"; do case "$a" in "--$1="*) printf '%s' "${a#--"$1"=}"; return 0 ;; esac; done; return 0; }
vw_host() {   # öffentliche Adresse der Brücke: --host= > gespeichert > voiceweb.<domain>
    local h; h=$(vw_opt host); [ -n "$h" ] || h=$(vw_val "$VW_ENV" VOICEWEB_PUBLIC_HOST); [ -n "$h" ] || h="voiceweb.$DOMAIN"
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    [[ "$h" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "Ungültige Adresse für den Sprachraum: $h"
    printf '%s' "$h"
}
vw_secret_new() { local s; s=$(openssl rand -base64 48 2>/dev/null | tr -d '\n=' | tr '+/' '-_'); [ "${#s}" -ge 60 ] || s=$(rand 64); printf '%s' "$s"; }
vw_install_code() {   # vw_install_code QUELLE ZIEL – nur Laufzeit-Dateien (ohne Tests), root-eigen, geprüft, atomar → 0 geändert, 1 unverändert, 2 Fehler
    local src=$1 dst=$2 new="$2.new"
    [ -f "$src/app.js" ] && [ -f "$src/lib/bridge.js" ] && [ -f "$src/package.json" ] || { warn "Sprachraum (Web): Quelle unvollständig ($src)."; return 2; }
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/app.js" "$src/package.json" "$src/lib" "$new/" || { rm -rf "$new"; return 2; }
    if command -v node >/dev/null 2>&1; then
        ( cd "$new" && find . -name '*.js' -print0 | xargs -0 -n1 node --check ) >/dev/null 2>&1 || { rm -rf "$new"; warn "Sprachraum (Web): Code fehlerhaft – alte Version bleibt."; return 2; }
    fi
    if [ -d "$dst" ] && diff -rq "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    chown -R root:root "$new" 2>/dev/null || true; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
vw_client_cert() {   # eigenes Client-Zertifikat der Brücke für murmur (EC P-256, 10 Jahre) – nur einmal anlegen, gehört dem Dienst
    install -d -m 0700 "$VW_DATA"; chown "$VW_USER:$VW_USER" "$VW_DATA" 2>/dev/null || true
    [ -s "$VW_DATA/client.key" ] && [ -s "$VW_DATA/client.crt" ] && return 0
    command -v openssl >/dev/null || install_quiet openssl || { warn "openssl fehlt – Brücke ohne Client-Zertifikat."; return 1; }
    ( umask 077; openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 -subj "/CN=GhostVoice Web" \
        -keyout "$VW_DATA/client.key" -out "$VW_DATA/client.crt" >/dev/null 2>&1 ) || { warn "Client-Zertifikat ließ sich nicht anlegen."; return 1; }
    chown "$VW_USER:$VW_USER" "$VW_DATA/client.key" "$VW_DATA/client.crt" 2>/dev/null || true; chmod 600 "$VW_DATA/client.key"; chmod 644 "$VW_DATA/client.crt"
    ok "Client-Zertifikat der Brücke angelegt ($VW_DATA/client.crt)"
}
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
vw_env_write() {   # $VW_ENV (0640 root:root) – Schlüssel bleiben, wenn gültig; Ziel-Adresse des Sprachservers nur mit --mumble= ändern → 0 geändert
    local PORT=$VW_PORT HOST=127.0.0.1 VOICEWEB_PUBLIC_HOST VOICEWEB_ORIGINS VOICEWEB_TOKEN_SECRET VOICEWEB_REDEEM_SECRET VOICEWEB_SITE_URL VOICEWEB_SITE_CONNECT=""
    local VOICEWEB_MUMBLE_ADDR VOICEWEB_MUMBLE_NAME VOICEWEB_MUMBLE_FP VOICEWEB_CERT VOICEWEB_KEY VOICEWEB_MAX old="" re='^[A-Za-z0-9_-]{43,128}$' m
    install -d -m 0750 "$CONF_DIR"
    [ -f "$VW_ENV" ] && old=$(cat "$VW_ENV")
    VOICEWEB_PUBLIC_HOST=$(vw_host); VOICEWEB_ORIGINS="https://$DOMAIN,https://www.$DOMAIN"
    VOICEWEB_TOKEN_SECRET=$(vw_val "$VW_ENV" VOICEWEB_TOKEN_SECRET); [[ "$VOICEWEB_TOKEN_SECRET" =~ $re ]] || VOICEWEB_TOKEN_SECRET=$(vw_secret_new)
    VOICEWEB_REDEEM_SECRET=$(vw_val "$VW_ENV" VOICEWEB_REDEEM_SECRET)
    if ! [[ "$VOICEWEB_REDEEM_SECRET" =~ $re ]] || [ "$VOICEWEB_REDEEM_SECRET" = "$VOICEWEB_TOKEN_SECRET" ]; then VOICEWEB_REDEEM_SECRET=$(vw_secret_new); fi
    if [ -f "${WEB_DIR:-/nonexistent}/api.php" ] || want web; then   # Webseite auf diesem Server: lokal verbinden (Absender 127.0.0.1, wie der Voice-Abgleich)
        if [ -d "${VW_LE_LIVE}/ghostnode" ]; then VOICEWEB_SITE_URL="https://$DOMAIN/api.php"; VOICEWEB_SITE_CONNECT="127.0.0.1:443"
        else VOICEWEB_SITE_URL="http://$DOMAIN/api.php"; VOICEWEB_SITE_CONNECT="127.0.0.1:80"; fi
    else VOICEWEB_SITE_URL="https://$DOMAIN/api.php"; fi
    m=$(vw_opt mumble); [ -n "$m" ] || m=$(vw_val "$VW_ENV" VOICEWEB_MUMBLE_ADDR); [ -n "$m" ] || m="127.0.0.1:64738"
    [[ "$m" =~ ^[A-Za-z0-9.-]{1,253}:[0-9]{1,5}$ ]] || die "Ungültige Ziel-Adresse des Sprachservers: $m (Form HOST:PORT)"
    VOICEWEB_MUMBLE_ADDR=$m
    VOICEWEB_MUMBLE_NAME=$(vw_opt mumble-name); [ -n "$VOICEWEB_MUMBLE_NAME" ] || VOICEWEB_MUMBLE_NAME=$(vw_val "$VW_ENV" VOICEWEB_MUMBLE_NAME); [ -n "$VOICEWEB_MUMBLE_NAME" ] || VOICEWEB_MUMBLE_NAME=${VOICE_HOST:-voice.$DOMAIN}
    [[ "$VOICEWEB_MUMBLE_NAME" =~ ^[A-Za-z0-9.-]{1,253}$ ]] || die "Ungültiger Name des Sprachservers: $VOICEWEB_MUMBLE_NAME"
    VOICEWEB_MUMBLE_FP=$(vw_val "$VW_ENV" VOICEWEB_MUMBLE_FP); [[ "$VOICEWEB_MUMBLE_FP" =~ ^[0-9A-Fa-f:]{0,100}$ ]] || VOICEWEB_MUMBLE_FP=""
    VOICEWEB_MAX=$(vw_val "$VW_ENV" VOICEWEB_MAX); [[ "$VOICEWEB_MAX" =~ ^[0-9]{1,4}$ ]] || VOICEWEB_MAX=100
    VOICEWEB_CERT="$VW_DATA/client.crt"; VOICEWEB_KEY="$VW_DATA/client.key"
    ( umask 077; save_kv "$VW_ENV" PORT HOST VOICEWEB_PUBLIC_HOST VOICEWEB_ORIGINS VOICEWEB_TOKEN_SECRET VOICEWEB_REDEEM_SECRET VOICEWEB_SITE_URL VOICEWEB_SITE_CONNECT \
        VOICEWEB_MUMBLE_ADDR VOICEWEB_MUMBLE_NAME VOICEWEB_MUMBLE_FP VOICEWEB_CERT VOICEWEB_KEY VOICEWEB_MAX )
    chown root:root "$VW_ENV" 2>/dev/null || true; chmod 640 "$VW_ENV"
    [ "$old" != "$(cat "$VW_ENV")" ]
}
# shellcheck disable=SC2034   # kv_upsert liest die Werte über den Namen (Block gn-voice)
vw_web_env() {   # Webseite: GN_VOICEWEB_* in den PHP-FPM-Pool + web.env; „aus“ entfernt sie (leere Werte). Webseite woanders → JSON-Datei für data/keys
    local mode=${1:-an} GN_VOICEWEB_URL="" GN_VOICEWEB_TOKEN_SECRET="" GN_VOICEWEB_REDEEM_SECRET="" pv pool ch=0
    if [ "$mode" = an ]; then
        GN_VOICEWEB_URL="wss://$(vw_val "$VW_ENV" VOICEWEB_PUBLIC_HOST)/ws"
        GN_VOICEWEB_TOKEN_SECRET=$(vw_val "$VW_ENV" VOICEWEB_TOKEN_SECRET); GN_VOICEWEB_REDEEM_SECRET=$(vw_val "$VW_ENV" VOICEWEB_REDEEM_SECRET)
    fi
    if ! { [ -f "${WEB_DIR:-/nonexistent}/api.php" ] || want web; }; then
        if [ "$mode" = an ]; then
            ( umask 077; printf '{"token_secret":"%s","redeem_secret":"%s","url":"%s"}\n' "$GN_VOICEWEB_TOKEN_SECRET" "$GN_VOICEWEB_REDEEM_SECRET" "$GN_VOICEWEB_URL" > "$CONF_DIR/voiceweb-fuer-plesk.json" )
            chmod 600 "$CONF_DIR/voiceweb-fuer-plesk.json"; ok "Webseite nicht auf diesem Server: Schlüssel in $CONF_DIR/voiceweb-fuer-plesk.json → als data/keys/voiceweb.json hochladen"
        else rm -f "$CONF_DIR/voiceweb-fuer-plesk.json"; fi
        return 0
    fi
    pv=$(php_ver 2>/dev/null) || pv=""
    pool=${VW_POOL:-/etc/php/$pv/fpm/pool.d/ghostnode.conf}
    if [ -n "$pv" ] && [ -f "$pool" ] && kv_upsert "$pool" pool "${VW_WEB_VARS[@]}"; then ch=1; fi
    [ -f "$CONF_DIR/web.env" ] && { kv_upsert "$CONF_DIR/web.env" env "${VW_WEB_VARS[@]}" || true; }
    if [ "$ch" = 1 ]; then svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null || true; ok "Webseite kennt den Sprachraum ($([ "$mode" = an ] && echo "$GN_VOICEWEB_URL" || echo 'entfernt'))"; fi
    return 0
}
vw_mumble_ini() {   # murmur: alle Web-Sitzungen kommen von EINER Adresse (der Brücke) → erfolgreiche Verbindungen nicht für die Auto-Sperre zählen
    [ "${PTERO:-0}" = 0 ] || return 0
    [ "$(vw_val "$VW_ENV" VOICEWEB_MUMBLE_ADDR)" = "127.0.0.1:64738" ] || return 0   # Sprachserver auf einem anderen Host: dort einstellen
    local ini; ini=$(mumble_ini_path); [ -f "$ini" ] || return 0
    # shellcheck disable=SC2034   # mumble_ini_set liest den Wert über den Namen
    local VW_FALSE=false
    if mumble_ini_set "$ini" autobanSuccessfulConnections VW_FALSE; then
        chown root:mumble-server "$ini" 2>/dev/null || true; chmod 640 "$ini"
        svc restart mumble-server; ok "Mumble: erfolgreiche Anmeldungen zählen nicht mehr für die Auto-Sperre (alle Browser-Sitzungen kommen über die Brücke)"
    fi
    return 0
}
vw_apache_migrate() {   # Mikrofon NUR für community.php erlauben (vorhandene Apache-Datei; neue bekommen es aus setup_web) – idempotent, configtest + Rückbau
    local f=$VW_APACHE_CONF snap deny='Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
    local mic='Header always set Permissions-Policy "camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()"'
    local cam='Header always set Permissions-Policy "camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"'
    [ -f "$f" ] || return 0
    grep -q 'microphone=(self)' "$f" && return 0
    grep -qi 'Permissions-Policy' "$f" || return 0   # keine eigene Zeile: die Webseite setzt den Kopf selbst (community.php erlaubt das Mikrofon)
    snap=$(mktemp); cp -a "$f" "$snap"
    if grep -qx '<Else>' "$f"; then   # Aufbau mit Kamera-Ausnahme für alter18.php: ElseIf vor dem ersten <Else> einfügen
        awk -v mic="$mic" '!d && $0 == "<Else>" { print "# Mikrofon nur auf community.php (🎙 Sprachraum, GhostVoice Web) – überall sonst weiter gesperrt"
            print "<ElseIf \"%{REQUEST_URI} == '"'"'/community.php'"'"'\">"; print mic; print "</ElseIf>"; d = 1 } { print }' "$snap" > "$f.tmp"
    elif grep -qxF "$deny" "$f"; then   # alte einzelne Zeile: kompletter Aufbau (Kamera alter18.php, Mikrofon community.php, sonst gesperrt)
        awk -v deny="$deny" -v mic="$mic" -v cam="$cam" '$0 == deny {
            print "<If \"%{REQUEST_URI} == '"'"'/alter18.php'"'"'\">"; print cam; print "</If>"
            print "<ElseIf \"%{REQUEST_URI} == '"'"'/community.php'"'"'\">"; print mic; print "</ElseIf>"
            print "<Else>"; print; print "</Else>"; next } { print }' "$snap" > "$f.tmp"
    else rm -f "$snap"; warn "Apache: Permissions-Policy-Zeile nicht erkannt – Mikrofon für community.php nicht freigegeben (Sprachraum im Browser blockiert)."; return 1; fi
    cat "$f.tmp" > "$f"; rm -f "$f.tmp"
    if apachectl configtest >/dev/null 2>&1; then svc reload apache2 >/dev/null 2>&1 || true; ok "Apache: Mikrofon nur für community.php erlaubt"
    else cat "$snap" > "$f"; rm -f "$snap"; warn "Apache: Mikrofon-Freigabe nicht übernommen (configtest schlug fehl, alter Stand ist zurück)."; return 1; fi
    rm -f "$snap"
}
vw_unit_text() {   # Inhalt der systemd-Unit (auf stdout; ohne Geheimnisse)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Einstellungen/Schlüssel stehen in $VW_ENV (0640 root), nie hier
[Unit]
Description=GhostNode Sprachraum im Browser (GhostVoice Web, Brücke zu mumble-server)
After=network-online.target mumble-server.service
Wants=network-online.target

[Service]
Type=simple
User=$VW_USER
Group=$VW_USER
WorkingDirectory=$VW_DIR
EnvironmentFile=$VW_ENV
ExecStart=/usr/bin/node --disallow-code-generation-from-strings $VW_DIR/app.js
Restart=on-failure
RestartSec=5
RestartPreventExitStatus=78
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$VW_DATA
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
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
MemoryMax=512M
TasksMax=64
LimitNOFILE=4096

[Install]
WantedBy=multi-user.target
EOF
}
vw_unit() {   # → 0 geändert
    local u="$VW_UNIT_DIR/$VW_UNIT.service"
    vw_unit_text > "$u.tmp"
    if cmp -s "$u.tmp" "$u"; then rm -f "$u.tmp"; return 1; fi
    mv "$u.tmp" "$u"; systemctl daemon-reload; return 0
}
vw_cert() {   # eigenes Zertifikat für voiceweb.<domain> (Webroot wie MCP/Panel); Verlängerung lädt nginx über den vorhandenen Deploy-Hook neu
    local host; host=$(vw_host)
    [ -s "$VW_LE_LIVE/$host/fullchain.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode voice web install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host. Später: ghostnode certs, dann ghostnode voice web install"; return 0; }
    if ! dns_ok "$host"; then warn "$host zeigt (noch) nicht auf diesen Server – DNS: A-Eintrag „${host%%.*}“ → $(public_ip) (oder Wildcard „*“), dann: ghostnode voice web install"; return 0; fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode voice web install"; return 0; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
vw_nginx_conf() {   # vw_nginx_conf TLS(0|1) → Inhalt des vhosts; ohne Zertifikat nur ACME + 503 (Sprache nie unverschlüsselt)
    local host v6='' cert; host=$(vw_host); cert="$VW_LE_LIVE/$host"; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – 🎙 Sprachraum im Browser (GhostVoice Web) für $host (nicht von Hand ändern, „ghostnode voice web install“ schreibt neu)"
    echo "limit_req_zone \$binary_remote_addr zone=gnvoiceweb:10m rate=20r/m;"
    echo "limit_conn_zone \$binary_remote_addr zone=gnvoicewebc:10m;"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$1" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$1" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy no-referrer always;"
    echo "    access_log /var/log/nginx/ghostnode-voiceweb.access.log;"; echo "    error_log /var/log/nginx/ghostnode-voiceweb.error.log;"
    echo "    client_max_body_size 16k;"
    echo "    location = /ws {"
    echo "        limit_req zone=gnvoiceweb burst=10 nodelay;"; echo "        limit_req_status 429;"
    echo "        limit_conn gnvoicewebc 8;"
    echo "        proxy_pass http://127.0.0.1:$VW_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_buffering off;"
    echo "        proxy_read_timeout 300s;"; echo "        proxy_send_timeout 300s;"
    echo "    }"
    echo "    location / { return 404; }"
    echo "}"
}
vw_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$VW_NGINX_DIR/sites-available/ghostnode-voiceweb.conf" l="$VW_NGINX_DIR/sites-enabled/ghostnode-voiceweb.conf" bak='' tls=0 host; host=$(vw_host)
    [ "${FRONT:-nginx}" = nginx ] || die "Der Sprachraum im Browser braucht nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: ghostnode install"
    [ -s "$VW_LE_LIVE/$host/fullchain.pem" ] && [ -s "$VW_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$VW_NGINX_DIR/sites-available" "$VW_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    vw_nginx_conf "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $host fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 1 ]; then ok "nginx: wss://$host/ws → 127.0.0.1:$VW_PORT (HSTS, Bremse je Adresse)"
    else warn "nginx: $host noch ohne Zertifikat – der Sprachraum geht erst mit HTTPS (DNS prüfen, dann: ghostnode voice web install)"; fi
}
vw_health() { [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$VW_PORT/health" 2>/dev/null)" = 200 ]; }
vw_install() {   # „install“: Node, Benutzer, Code, Zertifikat, Einstellungen, Webseite, Mumble, Apache, Dienst, TLS, nginx – wiederholbar
    local rc=0 host; host=$(vw_host)
    step "🎙 Sprachraum im Browser (GhostVoice Web) – $host → nur 127.0.0.1:$VW_PORT"
    [ "${PTERO:-0}" = 0 ] || die "Mit Pterodactyl läuft Mumble im Panel – der Sprachraum im Browser braucht den direkten mumble-server."
    [ "$HAS_SYSTEMD" = 1 ] || die "Der Sprachraum im Browser braucht systemd."
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    install_node
    install -d -m 0755 /opt/ghostnode
    svc_user "$VW_USER"
    vw_install_code "$(vw_src)" "$VW_DIR" || rc=$?
    [ "$rc" = 2 ] && { [ -f "$VW_DIR/app.js" ] || die "Sprachraum (Web): Code ließ sich nicht einspielen."; }
    vw_client_cert || true
    vw_env_write || true
    vw_web_env an
    vw_mumble_ini
    vw_apache_migrate || true
    need_port "$VW_PORT" node
    vw_unit || true
    svc enable "$VW_UNIT"; svc restart "$VW_UNIT"
    local i=0; while [ $i -lt 10 ] && ! vw_health; do sleep 1; i=$((i + 1)); done
    if vw_health; then ok "Dienst läuft auf 127.0.0.1:$VW_PORT"; else warn "Sprachraum antwortet noch nicht – Protokoll: journalctl -u $VW_UNIT -n 30"; fi
    vw_cert
    vw_nginx
    ok "Einstellungen + Schlüssel: $VW_ENV (0640 root, stehen nie auf dem Bildschirm) · Sprachserver: $(vw_val "$VW_ENV" VOICEWEB_MUMBLE_ADDR)"
    echo "  Nächste Schritte:"
    dns_ok "$host" 2>/dev/null || echo "   • DNS: A-Eintrag „${host%%.*}“ (bzw. $host) → $(public_ip 2>/dev/null) – danach erneut: ghostnode voice web install"
    echo "   • Testen: https://$DOMAIN/community.php → „🎙 Sprachraum (Test)“ → Verbinden (Recht „GhostCommunity“ nötig)"
    echo "   • Sprachserver später auf einem zweiten Host: ghostnode voice web install --mumble=voice.example.org:64738"
}
vw_update() {   # „update“ (auch aus „ghostnode update“): Code, Einstellungen, Webseite, Unit abgleichen – nur bei Änderung neu starten
    local rc=0 re=0
    vw_installed || { warn "Sprachraum im Browser ist nicht eingerichtet – ghostnode voice web install"; return 1; }
    step "🎙 Sprachraum im Browser (GhostVoice Web)"
    vw_install_code "$(vw_src)" "$VW_DIR" || rc=$?
    [ "$rc" = 2 ] && return 1
    [ "$rc" = 0 ] && re=1
    vw_env_write && re=1
    vw_web_env an
    vw_mumble_ini
    vw_apache_migrate || true
    vw_unit && re=1
    if [ "$re" = 1 ] || ! is_active "$VW_UNIT"; then svc restart "$VW_UNIT"; ok "aktualisiert und neu gestartet"; else ok "unverändert"; fi
}
vw_status() {
    local host; host=$(vw_host)
    step "🎙 Sprachraum im Browser (GhostVoice Web)"
    if ! vw_installed; then warn "nicht eingerichtet – ghostnode voice web install"; return 0; fi
    is_active "$VW_UNIT" && ok "Dienst $VW_UNIT läuft" || warn "Dienst $VW_UNIT läuft nicht (journalctl -u $VW_UNIT -n 30)"
    vw_health && ok "antwortet auf 127.0.0.1:$VW_PORT ($(curl -s -m 5 "http://127.0.0.1:$VW_PORT/health" 2>/dev/null | tr -cd '[:alnum:]{}":,_ ' | cut -c1-120))" || warn "antwortet nicht auf 127.0.0.1:$VW_PORT"
    if [ -s "$VW_LE_LIVE/$host/fullchain.pem" ]; then ok "Adresse für den Browser: wss://$host/ws"; else warn "kein Zertifikat für $host – DNS prüfen, dann: ghostnode voice web install"; fi
    ok "Sprachserver: $(vw_val "$VW_ENV" VOICEWEB_MUMBLE_ADDR) (Zertifikat geprüft gegen $(vw_val "$VW_ENV" VOICEWEB_MUMBLE_NAME))"
    [ -s "$VW_DATA/client.crt" ] && ok "Client-Zertifikat der Brücke vorhanden" || warn "kein Client-Zertifikat – ghostnode voice web install"
}
vw_check() {   # für „ghostnode check“ (nur lesen)
    vw_installed || return 0
    is_active "$VW_UNIT" && ok "Sprachraum im Browser läuft" || fail "Sprachraum im Browser ($VW_UNIT) läuft nicht – journalctl -u $VW_UNIT"
}
vw_remove() {   # Dienst, Code, vhost, Einstellungen und die Werte der Webseite entfernen; Client-Zertifikat bleibt ($VW_DATA)
    step "🎙 Sprachraum im Browser entfernen"
    if [ "$HAS_SYSTEMD" = 1 ]; then systemctl disable --now "$VW_UNIT" >/dev/null 2>&1 || true; rm -f "$VW_UNIT_DIR/$VW_UNIT.service"; systemctl daemon-reload 2>/dev/null || true; fi
    [ -n "$VW_DIR" ] && [ "$(basename "$VW_DIR")" = voiceweb ] || die "Ordner unklar – nichts gelöscht."
    rm -rf "${VW_DIR:?}" "$VW_DIR.new" "$VW_DIR.old"
    if [ -f "$VW_NGINX_DIR/sites-available/ghostnode-voiceweb.conf" ]; then
        rm -f "$VW_NGINX_DIR/sites-enabled/ghostnode-voiceweb.conf" "$VW_NGINX_DIR/sites-available/ghostnode-voiceweb.conf"
        nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    fi
    vw_web_env aus
    rm -f "$VW_ENV"
    ok "Dienst, Code, nginx-Block, Schlüssel und Werte der Webseite entfernt (Karte zeigt „noch nicht eingerichtet“). Client-Zertifikat bleibt in $VW_DATA – wieder an: ghostnode voice web install"
}
cmd_voice() {   # ghostnode voice web [status|install|update|remove] [--host=…] [--mumble=HOST:PORT] [--mumble-name=…]
    local pos=() a use="Aufruf: ghostnode voice web [status|install|update|remove] [--host=voiceweb.DOMAIN] [--mumble=HOST:PORT] [--mumble-name=NAME]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --host=*|--mumble=*|--mumble-name=*) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    [ "${pos[0]:-}" = web ] || die "$use"
    case "${pos[1]:-status}" in
        status) vw_status ;;
        install|an) vw_install ;;
        update) vw_update || exit $? ;;
        remove|aus) vw_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-voiceweb
