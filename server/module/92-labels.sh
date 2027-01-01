# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-labels: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-labels (🏷 GhostLabels: eigener Bluesky-Labeler für freiwillige Abzeichen – Tests: tools/tests/labels_root_test.sh)
# Eigene Umsetzung. Gelesen, nichts übernommen: atproto.com/specs/label, /specs/did (atproto_label, #atproto_labeler),
# bluesky-social/atproto (PDS identity.signPlcOperation/submitPlcOperation), did-plc-Spezifikation, skyware-js/labeler scripts/plc.ts.
#   Dienst   ghostnode-labels.service (node server/labels, ohne npm-Pakete), Benutzer gn-labels, NUR 127.0.0.1:$LB_PORT, gehärtet.
#   Geheim   $LB_KEY (Signierschlüssel) und $LB_ENV (Sync-Geheimnis), beide 0600 root → systemd LoadCredential. Nie in argv/Ausgabe.
#   Daten    $LB_DATA (Label-Protokoll, Definitionen) · $LB_PUBLIC (0640: nur Adressen/DID für die Webseite)
#   Konto    eigenes GhostSky-Konto mit Handle = Labeler-Adresse. Kein Passwort gespeichert: für jede Änderung setzt das Script per
#            Verwaltung ein Zufallspasswort, meldet sich an, ab, und setzt danach ein neues.
#   PLC      nur atproto_label und atproto_labeler werden ergänzt; alles andere bleibt byte-gleich (geprüft vor dem Senden).
#   Befehl   ghostnode labels [status|install --domain=…|einrichten|check|werte|an|aus|schluessel-wechsel|remove [--eintrag] [--daten-loeschen] [--ja]]
LB_PORT=18200                                     # nur 127.0.0.1
LB_USER=gn-labels
LB_UNIT=ghostnode-labels
LB_NAME=ghostnode-labels
LB_DIR=${LB_DIR:-/opt/ghostnode/labels}
LB_DATA=${LB_DATA:-/var/lib/ghostnode-labels}
LB_ENV=${LB_ENV:-$CONF_DIR/labels.env}
LB_KEY=${LB_KEY:-$CONF_DIR/labels.key}
LB_PUBLIC=${LB_PUBLIC:-$CONF_DIR/labels.public}
LB_UNIT_DIR=${LB_UNIT_DIR:-/etc/systemd/system}
LB_NGINX_DIR=${LB_NGINX_DIR:-/etc/nginx}
LB_LE_LIVE=${LB_LE_LIVE:-/etc/letsencrypt/live}
LB_ACME=${LB_ACME:-/var/www/letsencrypt}
LB_HOOK=${LB_HOOK:-$CONF_DIR/backup.d/labels.sh}
LB_TTY=${LB_TTY:-/dev/tty}
LB_PLC=https://plc.directory
LB_WAIT=${LB_WAIT:-20}

lb_val() { [ -f "$LB_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$LB_ENV" | tail -n 1; }   # nur lesen, nie ausführen
lb_installed() { [ -f "$LB_ENV" ] && [ -f "$LB_UNIT_DIR/$LB_UNIT.service" ]; }
lb_off() { [ -f "$LB_DIR/aus" ]; }
lb_host() { lb_val LABELS_HOST; }
lb_did() { lb_val LABELS_DID; }
lb_health() { curl -s -m 5 "http://127.0.0.1:$LB_PORT/xrpc/_health" 2>/dev/null | grep -q 'ghostnode-labels'; }
lb_wait() { local i=0; while [ "$i" -lt "$LB_WAIT" ] && ! lb_health; do sleep 1; i=$((i + 1)); done; lb_health; }
lb_src() { echo "${LB_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/labels}"; }
lb_tool() { local d=$LB_DIR; [ -f "$d/tool.js" ] || d=$(lb_src); node "$d/tool.js" "$@"; }   # Geheimnisse nur über stdin; nach „remove“ aus dem Quellordner (Rückweg)
lb_wechsel_offen() { [ -s "$LB_KEY.neu" ]; }      # abgebrochener Schlüsselwechsel: der neue Schlüssel kann schon im Verzeichnis stehen
lb_didkey() { lb_tool didkey < "$1"; }            # lb_didkey SCHLÜSSELDATEI
lb_opt() { local a v=''; for a in "${ARGS[@]}"; do [[ "$a" == "--$1="* ]] && v=${a#--"$1"=}; done; printf '%s' "$v"; }
lb_flag() { local a; for a in "${ARGS[@]}"; do [ "$a" = "--$1" ] && return 0; done; return 1; }
lb_json() { python3 -I -c 'import json, sys
try:
    v = json.load(sys.stdin)
    for k in sys.argv[1].split("."): v = v[k]
except Exception: v = ""
print(v if isinstance(v, str) else json.dumps(v), end="")' "$1"; }
lb_konto_did() {   # DID des GhostSky-Kontos mit genau diesem Handle (Kontenliste)
    [ -f "$SKY_KONTEN" ] || return 0
    awk -v h="$1" '$1==h && $3=="ok" {print $2}' "$SKY_KONTEN" | tail -n 1
}
lb_mail_problem() {   # lb_mail_problem DID → Meldung auf stdout, leer = Code per E-Mail möglich
    local mail
    [ -n "$(sky_env_val PDS_EMAIL_SMTP_URL)" ] || { echo "GhostSky hat keinen Mailversand (SMTP in der Einrichtung eintragen, dann: ghostnode sky update) – ohne ihn kommt kein Bestätigungs-Code an."; return 0; }
    sky_api GET "com.atproto.admin.getAccountInfo?did=$1" admin
    [ "$SKY_CODE" = 200 ] || { echo "Konto beim Dienst nicht abfragbar ($(sky_fehler))."; return 0; }
    mail=$(sky_json email); SKY_BODY=''
    case "$mail" in
        ''|*@"$(sky_host)"|*@*."$(sky_host)") echo "Das Labeler-Konto hat keine echte E-Mail-Adresse: ghostnode sky konto abmelden $(lb_konto_name "$1") --email=ADRESSE" ;;
    esac
}
lb_konto_name() { awk -v d="$1" '$2==d && $3=="ok" {print $1}' "$SKY_KONTEN" 2>/dev/null | tail -n 1; }
lb_need_sky() {
    declare -F sky_installed >/dev/null && sky_installed || die "GhostLabels braucht GhostSky – zuerst: ghostnode sky install"
    sky_off && die "GhostSky ist abgeschaltet – zuerst: ghostnode sky an"
    sky_offen && die "GhostSky: ein Versionswechsel ist offen – zuerst: ghostnode sky update"
    sky_health || die "GhostSky antwortet nicht – ghostnode sky status"
}
lb_host_ok() {   # lb_host_ok HOST – eigene Adresse, nirgends sonst belegt
    local h=$1 f LC_ALL=C
    [[ "$h" =~ ^labels\.([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || die "Die Adresse muss labels.<deine-kurz-domain> sein (nicht: $h)."
    [ "$h" != "${DOMAIN:-}" ] && [ "$h" != "$(sky_host)" ] || die "Die Labeler-Adresse muss eine eigene sein."
    for f in "$LB_NGINX_DIR"/sites-enabled/* "$LB_NGINX_DIR"/conf.d/*.conf; do
        [ -f "$f" ] && [ "${f##*/}" != "$LB_NAME.conf" ] || continue
        ! awk -v h="$h" '{ sub(/#.*/, ""); gsub(/[;{}]/, " ; "); c = split($0, w, /[ \t]+/); for (i = 1; i <= c; i++) { if (w[i] == "server_name") on = 1; else if (w[i] == ";") on = 0; else if (on && tolower(w[i]) == h) found = 1 } } END { exit !found }' "$f" \
            || die "$h wird schon von $f bedient – bei einem GhostLinks-Namen: ghostnode links name entfernen labels"
    done
}

# ---- Geheimnisse, Einstellungen
lb_secrets() {   # Schlüssel und Sync-Geheimnis behalten; neu nur, solange noch kein Protokoll da ist
    local k
    LB_SECRET=$(lb_val LABELS_SYNC_SECRET)
    [[ "$LB_SECRET" =~ ^[0-9a-f]{64}$ ]] || LB_SECRET=$(openssl rand -hex 32 2>/dev/null || true)
    [[ "$LB_SECRET" =~ ^[0-9a-f]{64}$ ]] || die "GhostLabels: kein Geheimnis erzeugbar (openssl) – nichts geändert."
    if [ -s "$LB_KEY" ]; then
        [[ "$(cat "$LB_KEY")" =~ ^[0-9a-f]{64}$ ]] || die "GhostLabels: $LB_KEY ist beschädigt – aus dem Backup zurückholen (ROOTSERVER.md)."
        return 0
    fi
    [ ! -s "$LB_DATA/labels.jsonl" ] || die "GhostLabels: Labels sind da, aber $LB_KEY fehlt – aus dem Backup zurückholen (ROOTSERVER.md). NICHTS neu erzeugt (sonst: ghostnode labels schluessel-wechsel nach dem Zurückholen)."
    k=$(lb_new_key) || die "GhostLabels: Signierschlüssel ließ sich nicht erzeugen (openssl)."
    printf '%s\n' "$k" | sky_write "$LB_KEY" 0600 root:root || die "GhostLabels: $LB_KEY nicht geschrieben – nichts weiter geändert."
}
lb_new_key() {   # secp256k1, die 32 Byte nach dem DER-Kopf (wie beim PLC-Schlüssel von GhostSky)
    local k
    k=$(openssl ecparam -name secp256k1 -genkey -noout -outform DER 2>/dev/null | tail -c +8 | head -c 32 | od -An -v -tx1 | tr -d ' \n' || true)
    [[ "$k" =~ ^[0-9a-f]{64}$ ]] || return 1
    printf '%s' "$k"
}
lb_env_text() {   # lb_env_text HOST DID – Format VAR='wert'
    printf "# erzeugt von ghostnode-root.sh – GhostLabels. GEHEIM (0600 root).\nLABELS_HOST='%s'\nLABELS_DID='%s'\nLABELS_SYNC_SECRET='%s'\n" "$1" "$2" "$LB_SECRET"
}
# shellcheck disable=SC2034   # kv_upsert liest die Werte über den Namen (Block gn-voice)
lb_web_env() {   # lb_web_env an|aus – die Webseite bekommt nur Sync-Geheimnis, Adresse und DID (PHP-FPM-Pool + web.env)
    local GN_LABELS_SYNC_SECRET='' GN_LABELS_HOST='' GN_LABELS_DID='' pv pool ch=0
    if [ "$1" = an ]; then GN_LABELS_SYNC_SECRET=$(lb_val LABELS_SYNC_SECRET); GN_LABELS_HOST=$(lb_host); GN_LABELS_DID=$(lb_did); fi
    pv=$(php_ver 2>/dev/null) || pv=""
    pool=${LB_POOL:-/etc/php/$pv/fpm/pool.d/ghostnode.conf}
    if { [ -n "$pv" ] || [ -n "${LB_POOL:-}" ]; } && [ -f "$pool" ] && kv_upsert "$pool" pool GN_LABELS_SYNC_SECRET GN_LABELS_HOST GN_LABELS_DID; then ch=1; fi
    [ -f "$CONF_DIR/web.env" ] && { kv_upsert "$CONF_DIR/web.env" env GN_LABELS_SYNC_SECRET GN_LABELS_HOST GN_LABELS_DID || true; }
    if [ "$ch" = 1 ]; then svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm" 2>/dev/null || true; fi
    return 0
}

# ---- Code, Units
lb_install_code() {   # nur Laufzeit-Dateien, root-eigen; erst vollständig kopieren, dann tauschen
    local src neu=$LB_DIR.neu f
    src=$(lb_src)
    [ -f "$src/app.js" ] && [ -f "$src/tool.js" ] || die "GhostLabels: Code fehlt unter $src."
    rm -rf "${neu:?}"; install -d -m 0755 "$neu"
    for f in "$src"/*.js "$src/package.json"; do install -m 0644 "$f" "$neu/" || die "GhostLabels: Code ließ sich nicht kopieren."; done
    [ ! -f "$LB_DIR/aus" ] || : > "$neu/aus"
    rm -rf "${LB_DIR:?}.alt"; [ ! -d "$LB_DIR" ] || mv -T "$LB_DIR" "$LB_DIR.alt"
    mv -T "$neu" "$LB_DIR" && rm -rf "${LB_DIR:?}.alt"
}
lb_unit_text() {   # lb_unit_text DID
    cat <<UNIT
# erzeugt von ghostnode-root.sh – GhostLabels, nur 127.0.0.1:$LB_PORT
[Unit]
Description=GhostLabels (eigener Bluesky-Labeler)
After=network-online.target ghostnode-sky.service
Wants=network-online.target

[Service]
User=$LB_USER
Group=$LB_USER
WorkingDirectory=$LB_DIR
LoadCredential=key:$LB_KEY
LoadCredential=env:$LB_ENV
Environment=LABELS_DID=$1
Environment=LABELS_PORT=$LB_PORT
Environment=LABELS_DATA=$LB_DATA
Environment=LABELS_SYNC_URL=https://${DOMAIN}/labelsync.php
Environment=LABELS_RECORD_URL=http://127.0.0.1:${SKY_PORT}/xrpc/com.atproto.repo.getRecord
ExecStart=$(command -v node || echo /usr/bin/node) $LB_DIR/app.js
Restart=always
RestartSec=5
UMask=0077
NoNewPrivileges=yes
CapabilityBoundingSet=
AmbientCapabilities=
ProtectSystem=strict
ReadWritePaths=$LB_DATA
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
ProtectProc=invisible
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictSUIDSGID=yes
LockPersonality=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
MemoryMax=256M
TasksMax=64
LimitNOFILE=1024

[Install]
WantedBy=multi-user.target
UNIT
}
lb_timer_units() {   # veröffentlicht neue Abzeichen selbsttätig (nur wenn sich etwas geändert hat; läuft ghostnode gerade, übersprungen)
    sky_write "$LB_UNIT_DIR/$LB_UNIT-werte.service" 0644 root:root <<UNIT || return 1
# erzeugt von ghostnode-root.sh – GhostLabels: Abzeichen-Definitionen veröffentlichen
[Unit]
Description=GhostLabels: Abzeichen veröffentlichen
After=ghostnode-sky.service $LB_UNIT.service

[Service]
Type=oneshot
ExecStart=/usr/local/bin/ghostnode labels werte auto
UNIT
    sky_write "$LB_UNIT_DIR/$LB_UNIT-werte.timer" 0644 root:root <<UNIT
# erzeugt von ghostnode-root.sh
[Unit]
Description=GhostLabels: Abzeichen veröffentlichen (alle 5 Minuten)

[Timer]
OnBootSec=5min
OnUnitActiveSec=5min

[Install]
WantedBy=timers.target
UNIT
}
lb_hook_text() {   # eingebunden von ghostnode-backup; Schlüssel und Einstellungen liegen in /etc/ghostnode (schon im Backup)
    cat <<HOOK
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup: GhostLabels (Label-Protokoll + Definitionen), gelesen als Dienst-Benutzer
if [ -d $LB_DATA ]; then
    for lb_f in labels.jsonl definitionen.json ruecknahmen.json; do
        ( cd / && runuser -u $LB_USER -- test -f $LB_DATA/\$lb_f ) || continue
        ( cd / && runuser -u $LB_USER -- cat $LB_DATA/\$lb_f ) > "\$W/labels-\$lb_f" && chmod 600 "\$W/labels-\$lb_f" \\
            || { echo "GhostLabels-Backup fehlgeschlagen" >&2; LB_BACKUP_FEHLER=1; }
    done
fi
HOOK
}

# ---- nginx
lb_nginx_proxy() {
    echo "        proxy_pass http://127.0.0.1:$LB_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-For \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
}
lb_nginx_conf() {   # lb_nginx_conf an|aus HOST DID → vhost; ohne Zertifikat nur ACME + 503
    local host=$2 v6='' tls=0 cert="$LB_LE_LIVE/$2"
    [ -s /proc/net/if_inet6 ] && v6=1
    [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] && tls=1
    echo "# erzeugt von ghostnode-root.sh – 🏷 GhostLabels für $host (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    location /.well-known/acme-challenge/ { root $LB_ACME; }"
    if [ "$tls" = 1 ] && [ "$1" = an ]; then echo "    location / { return 301 https://$host\$request_uri; }"; else echo "    location / { return 503; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    [ "$1" != an ] || echo "limit_req_zone \$binary_remote_addr zone=gn_labels:2m rate=10r/s;"
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    access_log off;"
    echo "    error_log /var/log/nginx/$LB_NAME.error.log crit;"
    echo "    client_max_body_size 1k;"
    if [ "$1" != an ]; then echo "    location / { return 503; }"; echo "}"; return 0; fi
    echo "    location = /xrpc/com.atproto.label.subscribeLabels {"
    echo "        limit_except GET { deny all; }"
    echo "        limit_req zone=gn_labels burst=30 nodelay;"; echo "        limit_req_status 429;"
    lb_nginx_proxy
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection \"upgrade\";"
    echo "        proxy_buffering off;"
    echo "        proxy_read_timeout 1d;"
    echo "        proxy_send_timeout 1d;"
    echo "    }"
    echo "    location = /xrpc/com.atproto.label.queryLabels {"
    echo "        limit_except GET { deny all; }"
    echo "        limit_req zone=gn_labels burst=30 nodelay;"; echo "        limit_req_status 429;"
    lb_nginx_proxy
    echo "    }"
    echo "    location = /xrpc/_health {"
    echo "        limit_except GET { deny all; }"
    lb_nginx_proxy
    echo "    }"
    echo "    location = /.well-known/atproto-did { types { } default_type text/plain; return 200 \"$3\"; }"
    echo "    location / { return 404; }"
    echo "}"
}
lb_nginx() {   # lb_nginx an|aus – schreiben, prüfen, bei Fehler zurücknehmen
    local f="${LB_NGINX_DIR:?}/sites-available/${LB_NAME:?}.conf" l="${LB_NGINX_DIR:?}/sites-enabled/${LB_NAME:?}.conf" bak='' why NGINX_RELOAD_OK=1
    command -v nginx >/dev/null || { warn "GhostLabels: nginx fehlt – zuerst: ghostnode install"; return 1; }
    install -d -m 0755 "$LB_NGINX_DIR/sites-available" "$LB_NGINX_DIR/sites-enabled" "$LB_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    lb_nginx_conf "$1" "$(lb_host)" "$(lb_did)" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "${l:?}" "${f:?}"; fi
        warn "GhostLabels: nginx-Konfiguration fehlerhaft – zurückgenommen: $why"; return 1
    fi
    [ -z "$bak" ] || rm -f "${bak:?}"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostLabels: nginx ließ sich nicht neu laden."; return 1; }
    [ "$NGINX_RELOAD_OK" != 0 ] || return 1
}
lb_cert() { SKY_LE_LIVE=$LB_LE_LIVE SKY_ACME=$LB_ACME sky_cert "$1"; }

# ---- Einrichten (install/update, wiederholbar)
lb_install() {
    local host did n
    if lb_off && [ "${LB_AN:-0}" != 1 ]; then warn "GhostLabels ist abgeschaltet – nichts geändert. Einschalten: ghostnode labels an"; return 0; fi
    host=$(lb_opt domain | tr 'A-Z' 'a-z'); [ -n "$host" ] || host=$(lb_host)
    [ -n "$host" ] || die "Aufruf: ghostnode labels install --domain=labels.<kurz>"
    [ -n "${DOMAIN:-}" ] || die "Keine Domain eingerichtet – zuerst: ghostnode install"
    [ "${FRONT:-nginx}" = nginx ] || die "GhostLabels braucht nginx vorne."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostLabels braucht systemd."
    step "🏷 GhostLabels – $host"
    lb_need_sky
    [ -z "$(lb_host)" ] || [ "$(lb_host)" = "$host" ] || die "GhostLabels läuft schon als $(lb_host) – die Adresse steht im Netzwerk und wird nicht still gewechselt (erst: ghostnode labels remove --eintrag)."
    lb_host_ok "$host"
    did=$(lb_konto_did "$host")
    [ -n "$did" ] || die "Noch kein GhostSky-Konto mit dem Handle $host. Zuerst:
    ghostnode sky konto anlegen labels            (mit echter E-Mail-Adresse für den Code)
    DNS: A $host → dieser Server, TXT _atproto.$host = did=… (die DID zeigt „ghostnode sky konto liste“)
    ghostnode sky konto name labels $host"
    [ -z "$(lb_did)" ] || [ "$(lb_did)" = "$did" ] || die "Der Handle $host gehört jetzt zu einer anderen DID als bisher – nichts geändert."
    n=$(lb_mail_problem "$did"); [ -z "$n" ] || warn "Vor „labels einrichten“ beheben: $n"
    lb_wechsel_offen && warn "Ein Schlüsselwechsel ist offen – ghostnode labels schluessel-wechsel"
    install_node
    command -v node >/dev/null || die "Node.js fehlt – nichts eingerichtet."
    svc_user "$LB_USER"
    install -d -m 0755 "$(dirname "$LB_DIR")"   # /opt/ghostnode teilen sich alle Dienste
    install -d -m 0750 "$CONF_DIR" "$CONF_DIR/backup.d"
    install -d -m 0700 "$LB_DATA"; chown -R "$LB_USER:$LB_USER" "$LB_DATA" 2>/dev/null || true
    lb_secrets
    lb_install_code
    need_port "$LB_PORT" node
    lb_env_text "$host" "$did" | sky_write "$LB_ENV" 0600 root:root || return 1   # „|| return“: in „lb_install || …“ greift set -e nicht
    printf "# erzeugt von ghostnode-root.sh – GhostLabels, keine Geheimnisse\nLABELS_HOST='%s'\nLABELS_DID='%s'\nLABELS_URL='https://%s'\n" "$host" "$did" "$host" | sky_write "$LB_PUBLIC" 0640 "root:$APP_USER" || return 1
    chown "root:$APP_USER" "$CONF_DIR" 2>/dev/null || true; chmod 750 "$CONF_DIR"
    lb_unit_text "$did" | sky_write "$LB_UNIT_DIR/$LB_UNIT.service" 0644 root:root || return 1
    lb_timer_units || return 1
    lb_hook_text | sky_write "$LB_HOOK" 0640 root:root || return 1
    lb_web_env an
    rm -f "${LB_DIR:?}/aus"
    systemctl daemon-reload
    svc enable "$LB_UNIT" || true
    svc restart "$LB_UNIT" || warn "GhostLabels: Dienst ließ sich nicht starten."
    svc enable "$LB_UNIT-werte.timer" || true; svc start "$LB_UNIT-werte.timer" || true
    lb_wait && ok "läuft auf 127.0.0.1:$LB_PORT (von außen nur über nginx)" || warn "antwortet noch nicht – journalctl -u $LB_UNIT -n 30"
    lb_nginx an || return 1                          # zuerst Port 80 für die Zertifikats-Prüfung
    if dns_ok "$host"; then lb_cert "$host" || true; lb_nginx an || return 1
    else warn "$host zeigt (noch) nicht auf diesen Server – A-Eintrag anlegen, dann: ghostnode labels install"; fi
    [ -s "$LB_LE_LIVE/$host/fullchain.pem" ] && ok "nginx: https://$host/ (nur die Lese-Wege, sonst 404)" || warn "noch ohne Zertifikat – nur 503"
    echo "  Weiter: ghostnode labels einrichten   (Eintrag im Namensverzeichnis + Abzeichen veröffentlichen), dann: ghostnode labels check"
}
lb_update() { lb_installed || return 0; lb_install; }
lb_web_sync() { lb_installed && ! lb_off && lb_web_env an; return 0; }

# ---- Anmeldung am Labeler-Konto (nur für die Dauer einer Änderung)
lb_set_password() {   # lb_set_password DID PASSWORT (Werte nur über stdin)
    sky_api POST com.atproto.admin.updateAccountPassword admin < <(printf '{"did":"%s","password":"%s"}' "$1" "$2")
    [ "$SKY_CODE" = 200 ]
}
lb_login() {   # lb_login DID → LB_JWT, LB_RJWT
    local pw
    LB_JWT=''; LB_RJWT=''
    pw=$(rand 32); [ "${#pw}" = 32 ] || return 1
    lb_set_password "$1" "$pw" || return 1
    sky_api POST com.atproto.server.createSession offen < <(printf '{"identifier":"%s","password":"%s"}' "$1" "$pw")
    pw=''
    [ "$SKY_CODE" = 200 ] || return 1
    LB_JWT=$(sky_json accessJwt); LB_RJWT=$(sky_json refreshJwt); SKY_BODY=''
    [[ "$LB_JWT" =~ ^[A-Za-z0-9._-]+$ && "$LB_RJWT" =~ ^[A-Za-z0-9._-]+$ ]]
}
lb_api() {   # lb_api METHODE NSID TOKEN [< JSON] → SKY_CODE, SKY_BODY; Token nur über eine 0600-Datei
    local cfg out data=()
    cfg=$(mktemp) && out=$(mktemp) || die "Kein temporärer Platz."
    chmod 600 "$cfg" "$out"
    printf 'header = "Authorization: Bearer %s"\n' "$3" > "$cfg"
    [ "$1" != POST ] || [ "$2" = com.atproto.server.deleteSession ] || [ "$2" = com.atproto.identity.requestPlcOperationSignature ] || data=(-H 'Content-Type: application/json' --data-binary @-)
    SKY_CODE=$(curl -s -m 30 -o "$out" -w '%{http_code}' --config "$cfg" -X "$1" "${data[@]}" "http://127.0.0.1:$SKY_PORT/xrpc/$2" 2>/dev/null) || SKY_CODE=000
    SKY_BODY=$(cat "$out" 2>/dev/null || true); rm -f "${cfg:?}" "${out:?}"
}
lb_logout() {   # lb_logout DID – Sitzung beenden, Passwort wieder unbekannt machen
    [ -z "${LB_RJWT:-}" ] || lb_api POST com.atproto.server.deleteSession "$LB_RJWT"
    lb_set_password "$1" "$(rand 32)" || warn "Passwort des Labeler-Kontos ließ sich nicht erneuern – ghostnode sky konto passwort $(lb_konto_name "$1")"
    LB_JWT=''; LB_RJWT=''; SKY_BODY=''
}

# ---- Abzeichen veröffentlichen (app.bsky.labeler.service)
lb_record_plan() {   # lb_record_plan DID → LB_PLAN ({"aendern":…,"record":…}); 1 = nicht möglich
    local rec defs=null
    sky_api GET "com.atproto.repo.getRecord?repo=$1&collection=app.bsky.labeler.service&rkey=self" offen
    case "$SKY_CODE" in
        200) rec=$(printf '%s' "$SKY_BODY" | lb_json value) ;;
        400) [ "$(sky_json error)" = RecordNotFound ] || return 1; rec=null ;;
        *) return 1 ;;
    esac
    if ( cd / && runuser -u "$LB_USER" -- test -f "$LB_DATA/definitionen.json" ); then
        defs=$(cd / && runuser -u "$LB_USER" -- cat "$LB_DATA/definitionen.json") || return 1
    fi
    LB_HAT_RECORD=1; [ "$rec" != null ] || LB_HAT_RECORD=0
    LB_PLAN=$(printf '{"record":%s,"definitionen":%s,"jetzt":"%s"}' "$rec" "$defs" "$(date -u +%Y-%m-%dT%H:%M:%S.000Z)" | lb_tool record) || return 1
}
lb_record_put() {   # lb_record_put DID – mit offener Sitzung
    # der Datensatz kann über 128 KiB groß werden – über stdin, nie als Argument oder Umgebungswert
    lb_api POST com.atproto.repo.putRecord "$LB_JWT" < <(printf '%s' "$LB_PLAN" | python3 -I -c 'import json, sys
print(json.dumps({"repo": sys.argv[1], "collection": "app.bsky.labeler.service", "rkey": "self", "record": json.load(sys.stdin)["record"]}))' "$1")
    [ "$SKY_CODE" = 200 ]
}
lb_werte() {   # lb_werte [auto] – nur bei Änderung; „auto“ (Zeitschalter) veröffentlicht nie das erste Mal
    local did auto=${1:-} rc=0
    lb_installed || { [ -n "$auto" ] && return 0; die "GhostLabels ist nicht eingerichtet – zuerst: ghostnode labels install"; }
    if [ -n "$auto" ]; then lb_off && return 0; sky_health || return 0; else lb_need_sky; fi
    did=$(lb_did)
    lb_record_plan "$did" || die "Datensatz oder Definitionen nicht lesbar – nichts geändert. Details: ghostnode labels status"
    if [ -n "$auto" ] && [ "$LB_HAT_RECORD" = 0 ]; then return 0; fi
    if [ "$(printf '%s' "$LB_PLAN" | lb_json aendern)" != true ]; then [ -n "$auto" ] || ok "Alle Abzeichen sind schon veröffentlicht."; return 0; fi
    lb_login "$did" || { lb_logout "$did"; die "Anmeldung am Labeler-Konto nicht möglich ($(sky_fehler)) – nichts veröffentlicht."; }
    lb_record_put "$did" || rc=1
    local fehler; fehler=$(sky_fehler)
    lb_logout "$did"
    [ "$rc" = 0 ] || die "Veröffentlichen fehlgeschlagen ($fehler)."
    ok "Abzeichen veröffentlicht: $(printf '%s' "$LB_PLAN" | lb_json record.policies.labelValues)"
}

# ---- PLC (Namensverzeichnis)
lb_plc_data() {   # lb_plc_data DID → LB_PLCDATA
    LB_PLCDATA=$(curl -sf -m 20 --proto =https "$LB_PLC/$1/data" 2>/dev/null) || return 1
    printf '%s' "$LB_PLCDATA" | python3 -I -c 'import json, sys; d = json.load(sys.stdin); sys.exit(0 if d.get("did") == sys.argv[1] else 1)' "$1" 2>/dev/null
}
lb_plc_backup() {   # alter Stand für den Rückweg
    local f
    f=$CONF_DIR/labels.plc-vorher-$(date +%Y%m%d-%H%M%S).json
    printf '%s\n' "$LB_PLCDATA" | sky_write "$f" 0600 root:root || return 1
    echo "  Alter Stand gesichert: $f"
}
lb_need_tty() {
    { { : < "$LB_TTY"; } 2>/dev/null && { [ "$LB_TTY" != /dev/tty ] || [ -t 0 ]; }; } || die "Bitte direkt im Terminal ausführen (Bestätigung und E-Mail-Code)."
}
lb_plc_zeigen() { printf '%s' "$1" | python3 -I -c 'import json, sys
for c in json.load(sys.stdin)["changes"]:
    print("    %s\n        bisher: %s\n        neu:    %s" % (c["name"], json.dumps(c["vorher"]), json.dumps(c["nachher"])))'; }
# lb_plc_aendern DID PLAN – bestätigen, Code aus der Mail, signieren, prüfen, senden, nachsehen. LB_PLCDATA = Stand vorher.
# Rückgabe 0 = steht im Verzeichnis, 1 = nicht geändert, 2 = gesendet, aber noch nicht zu sehen (Ausgang unklar)
lb_plc_aendern() {
    local did=$1 plan=$2 ans='' code='' signed op i neu
    echo "  Änderung im Namensverzeichnis (PLC) für $did – alles andere bleibt, wie es ist:"
    lb_plc_zeigen "$plan"
    exec 9< "$LB_TTY"   # einmal öffnen: Bestätigung und Code kommen nacheinander
    read -r -p "  Ändern? (ja): " ans <&9 || true
    [ "$ans" = ja ] || { warn "Abgebrochen – nichts geändert."; return 1; }
    lb_plc_backup || return 1
    lb_login "$did" || { lb_logout "$did"; warn "Anmeldung am Labeler-Konto nicht möglich ($(sky_fehler))."; return 1; }
    lb_api POST com.atproto.identity.requestPlcOperationSignature "$LB_JWT"
    [ "$SKY_CODE" = 200 ] || { warn "Der Code ließ sich nicht verschicken ($(sky_fehler))."; lb_logout "$did"; return 1; }
    read -r -p "  Code aus der E-Mail an das Labeler-Konto: " code <&9 || true
    exec 9<&-
    code=$(printf '%s' "$code" | tr -d ' \r')
    [[ "$code" =~ ^[A-Za-z0-9-]{5,40}$ ]] || { warn "Kein gültiger Code – nichts geändert."; lb_logout "$did"; return 1; }
    lb_api POST com.atproto.identity.signPlcOperation "$LB_JWT" < <(GN_LB_PLAN=$plan GN_LB_CODE=$code python3 -I -c 'import json, os
b = json.loads(os.environ["GN_LB_PLAN"])["body"]; b["token"] = os.environ["GN_LB_CODE"]; print(json.dumps(b))')
    code=''
    [ "$SKY_CODE" = 200 ] || { warn "Signieren abgelehnt ($(sky_fehler)) – Code falsch oder abgelaufen? Nichts geändert."; lb_logout "$did"; return 1; }
    signed=$SKY_BODY
    op=$(printf '%s' "$signed" | lb_json operation)
    printf '{"vorher":%s,"plan":%s,"operation":%s}' "$LB_PLCDATA" "$plan" "$op" | lb_tool plc-signiert >/dev/null \
        || { warn "Die signierte Änderung passt nicht zum Plan – NICHT gesendet."; lb_logout "$did"; return 1; }
    lb_api POST com.atproto.identity.submitPlcOperation "$LB_JWT" < <(printf '{"operation":%s}' "$op")
    local rc=$SKY_CODE
    lb_logout "$did"
    for i in 1 2 3 4 5 6; do   # auch bei verlorener Antwort: nachsehen, nie raten
        if lb_plc_data "$did"; then
            neu=$(printf '{"a":%s,"b":%s}' "$LB_PLCDATA" "$plan" | python3 -I -c 'import json, sys
x = json.load(sys.stdin); a = x["a"]; b = x["b"]["body"]
print("ja" if a["verificationMethods"] == b["verificationMethods"] and a["services"] == b["services"] else "nein")')
            [ "$neu" != ja ] || { ok "Namensverzeichnis geändert und geprüft"; return 0; }
        fi
        case "$rc" in 4??) warn "Der Dienst hat die Änderung abgelehnt (HTTP $rc)."; return 1 ;; esac
        sleep 3
    done
    warn "Das Verzeichnis zeigt die Änderung (noch) nicht (Antwort HTTP $rc) – später prüfen: ghostnode labels check"
    return 2
}
lb_einrichten() {
    local did didkey host n plan
    lb_installed || die "GhostLabels ist nicht eingerichtet – zuerst: ghostnode labels install"
    lb_off && die "GhostLabels ist abgeschaltet – zuerst: ghostnode labels an"
    lb_need_sky
    step "🏷 GhostLabels einrichten"
    host=$(lb_host); did=$(lb_did)
    [ "$(lb_konto_did "$host")" = "$did" ] || die "Das GhostSky-Konto mit dem Handle $host passt nicht zur DID $did – ghostnode sky konto liste"
    lb_wechsel_offen && die "Ein Schlüsselwechsel ist offen – zuerst: ghostnode labels schluessel-wechsel"
    didkey=$(lb_didkey "$LB_KEY") || die "Signierschlüssel nicht lesbar."
    lb_plc_data "$did" || die "plc.directory nicht erreichbar oder Antwort unbrauchbar – nichts geändert."
    plan=$(printf '%s' "$LB_PLCDATA" | lb_tool plc-plan "$didkey" "https://$host") || die "PLC-Plan nicht möglich – nichts geändert."
    if [ "$(printf '%s' "$plan" | lb_json aendern)" = true ]; then
        lb_need_tty
        n=$(lb_mail_problem "$did"); [ -z "$n" ] || die "$n"
        lb_plc_aendern "$did" "$plan" || die "Namensverzeichnis nicht geändert."
    else ok "Namensverzeichnis ist schon richtig"; fi
    lb_werte
    echo "  Weiter: ghostnode labels check · ghostnode backup · in Bluesky @$host öffnen und abonnieren."
    echo "  Rückweg: ghostnode labels remove --eintrag"
}
lb_schluessel_wechsel() {   # der Dienst läuft weiter: was er bis zum Tausch noch mit dem alten Schlüssel signiert, signiert er danach neu
    local did host didkey plan neu=$LB_KEY.neu k rc=0
    lb_installed || die "GhostLabels ist nicht eingerichtet."
    lb_off && die "GhostLabels ist abgeschaltet – zuerst: ghostnode labels an"
    lb_need_sky; lb_need_tty
    step "🏷 GhostLabels: neuer Signierschlüssel"
    did=$(lb_did); host=$(lb_host)
    lb_plc_data "$did" || die "plc.directory nicht erreichbar – nichts geändert."
    if [ -s "$neu" ]; then   # ein früherer Wechsel brach ab: steht der neue Schlüssel schon im Verzeichnis?
        if [ "$(printf '%s' "$LB_PLCDATA" | lb_json verificationMethods.atproto_label)" = "$(lb_didkey "$neu")" ]; then
            lb_key_tausch "$neu"; return 0
        fi   # sonst denselben weiterverwenden: eine späte Anzeige im Verzeichnis passt dann trotzdem
    else
        k=$(lb_new_key) || die "Schlüssel ließ sich nicht erzeugen – nichts geändert."
        printf '%s\n' "$k" | sky_write "$neu" 0600 root:root; k=''
    fi
    didkey=$(lb_didkey "$neu") || { rm -f "${neu:?}"; die "Schlüssel nicht lesbar – nichts geändert."; }
    plan=$(printf '%s' "$LB_PLCDATA" | lb_tool plc-plan "$didkey" "https://$host") || { rm -f "${neu:?}"; die "PLC-Plan nicht möglich – nichts geändert."; }
    lb_plc_aendern "$did" "$plan" || rc=$?
    [ "$rc" != 1 ] || { rm -f "${neu:?}"; die "Alter Schlüssel bleibt."; }
    # nie löschen, solange der neue Schlüssel schon im Verzeichnis stehen könnte
    [ "$rc" = 0 ] || die "Ausgang unklar – der neue Schlüssel bleibt unter $neu. In einigen Minuten denselben Befehl noch einmal ausführen."
    lb_key_tausch "$neu"
}
lb_key_tausch() {   # der neue Schlüssel steht im Verzeichnis: einsetzen, Dienst signiert beim Start alles neu
    cp -p "$LB_KEY" "$LB_KEY.alt" 2>/dev/null || true
    mv -f "$1" "$LB_KEY" || die "Neuen Schlüssel nicht eingesetzt – $1 nach $LB_KEY verschieben."
    svc restart "$LB_UNIT" || warn "Dienst nicht gestartet."
    lb_wait && ok "Neuer Schlüssel aktiv, alle Labels neu signiert" || warn "Dienst antwortet nicht – journalctl -u $LB_UNIT -n 30"
}

# ---- Zustand, Prüfung, an/aus, entfernen
lb_state() {   # lb_state FELD – aus dem letzten Abgleich (gelesen als Dienst-Benutzer)
    ( cd / && runuser -u "$LB_USER" -- cat "$LB_DATA/abgleich.json" 2>/dev/null ) | lb_json "$1" | LC_ALL=C tr -d '\000-\037\177' | head -c 300   # Inhalt vom Dienst: ohne Steuerzeichen
}
lb_status() {
    local host did n
    step "🏷 GhostLabels"
    lb_installed || { warn "nicht eingerichtet – ghostnode labels install --domain=labels.<kurz>"; return 0; }
    host=$(lb_host); did=$(lb_did)
    ok "Adresse: $host · $did"
    lb_wechsel_offen && warn "Ein Schlüsselwechsel ist offen – ghostnode labels schluessel-wechsel"
    if lb_off; then warn "abgeschaltet – ghostnode labels an (gesetzte Abzeichen bleiben sichtbar)"; return 0; fi
    is_active "$LB_UNIT" && ok "Dienst aktiv" || warn "Dienst nicht aktiv – ghostnode labels install"
    lb_health && ok "antwortet auf 127.0.0.1:$LB_PORT" || warn "antwortet nicht – journalctl -u $LB_UNIT -n 30"
    [ -s "$LB_LE_LIVE/$host/fullchain.pem" ] && ok "Zertifikat vorhanden" || warn "kein Zertifikat für $host – ghostnode labels install"
    [ -f "$LB_NGINX_DIR/sites-enabled/$LB_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode labels install"
    case "$(lb_state ok)" in
        true) ok "Abgleich mit der Webseite: in Ordnung (zurückgehalten: $(lb_state held), Tagesdeckel: $(lb_state capped), veraltet abgelehnt: $(lb_state stale), offen: $(lb_state pending))" ;;
        false) warn "Abgleich mit der Webseite fehlgeschlagen: $(lb_state fehler)" ;;
        *) warn "noch kein Abgleich" ;;
    esac
    if sky_health && lb_record_plan "$did"; then
        if [ "$LB_HAT_RECORD" = 0 ]; then warn "Abzeichen noch nicht veröffentlicht – ghostnode labels einrichten"
        elif [ "$(printf '%s' "$LB_PLAN" | lb_json aendern)" = true ]; then warn "Neue Abzeichen warten auf Veröffentlichung – ghostnode labels werte"
        else ok "Abzeichen veröffentlicht"; fi
    else warn "Datensatz nicht prüfbar (GhostSky läuft?)"; fi
    echo "  Gesetzte Label-Zeilen: $( (cd / && runuser -u "$LB_USER" -- cat "$LB_DATA/labels.jsonl" 2>/dev/null) | wc -l | tr -d ' ')"
}
lb_code() { curl -s -o /dev/null -m 8 -w '%{http_code}' "$@" 2>/dev/null || true; }
lb_check() {   # alles, was von außen sichtbar ist, dazu eine Probe-Signatur
    local host did didkey url rec q n ep
    lb_installed || die "GhostLabels ist nicht eingerichtet."
    lb_off && { warn "GhostLabels ist abgeschaltet."; return 0; }
    step "🏷 GhostLabels prüfen"
    host=$(lb_host); did=$(lb_did); url=https://$host
    lb_health && ok "Dienst antwortet (127.0.0.1)" || fail "Dienst antwortet nicht – journalctl -u $LB_UNIT -n 30"
    dns_ok "$host" && ok "DNS $host zeigt hierher" || fail "DNS: $host zeigt nicht auf diesen Server"
    [ "$(lb_code "$url/xrpc/_health")" = 200 ] && ok "$url/xrpc/_health: 200 (Zertifikat gültig)" || fail "$url/xrpc/_health nicht erreichbar"
    q=$(curl -s -m 10 "$url/xrpc/com.atproto.label.queryLabels?uriPatterns=%2A&limit=250" 2>/dev/null || true)
    [ "$(lb_code "$url/")" = 404 ] && [ "$(lb_code -X POST "$url/xrpc/com.atproto.label.queryLabels")" = 403 ] \
        && ok "andere Wege: 404, Schreiben: 403" || fail "nginx lässt mehr durch als die Lese-Wege – ghostnode labels install"
    lb_tool ws "$url" >/dev/null 2>&1 && ok "Datenstrom (WebSocket) antwortet" || fail "subscribeLabels: kein Datenstrom"
    didkey=$(lb_didkey "$LB_KEY" 2>/dev/null || true)
    if lb_plc_data "$did"; then
        [ "$(printf '%s' "$LB_PLCDATA" | lb_json verificationMethods.atproto_label)" = "$didkey" ] \
            && ok "Namensverzeichnis: Schlüssel passt" || fail "Namensverzeichnis: atproto_label passt nicht zum Schlüssel – ghostnode labels einrichten"
        ep=$(printf '%s' "$LB_PLCDATA" | lb_json services.atproto_labeler.endpoint)
        [ "$ep" = "$url" ] && ok "Namensverzeichnis: Endpunkt $url" || fail "Namensverzeichnis: Endpunkt fehlt oder ist falsch"
        [ "$(printf '%s' "$LB_PLCDATA" | python3 -I -c 'import json, sys; print(json.load(sys.stdin).get("alsoKnownAs", [""])[0])')" = "at://$host" ] \
            && ok "Handle @$host" || fail "Handle im Namensverzeichnis ist nicht $host"
    else fail "plc.directory nicht erreichbar"; fi
    n=$(sky_txt "_atproto.$host" 2>/dev/null | grep -c "^did=$did\$" || true)
    [ "$n" -ge 1 ] || [ "$(curl -s -m 10 "$url/.well-known/atproto-did" 2>/dev/null || true)" = "$did" ] \
        && ok "Handle-Nachweis zeigt auf die DID" || fail "Handle-Nachweis fehlt (TXT _atproto.$host)"
    if [ -n "$didkey" ] && lb_tool probe "$didkey" "$did" < "$LB_KEY" >/dev/null 2>&1; then ok "Probe-Signatur gültig"; else fail "Probe-Signatur fehlgeschlagen"; fi
    if [ -n "$q" ] && n=$(printf '%s' "$q" | lb_tool verify "$didkey" 2>/dev/null); then ok "veröffentlichte Labels: $n geprüft"; else fail "veröffentlichte Labels nicht prüfbar (Signatur?)"; fi
    if lb_record_plan "$did"; then
        if [ "$LB_HAT_RECORD" = 0 ]; then fail "Datensatz app.bsky.labeler.service fehlt – ghostnode labels einrichten"
        elif [ "$(printf '%s' "$LB_PLAN" | lb_json aendern)" = true ]; then warn "Neue Abzeichen noch nicht veröffentlicht – ghostnode labels werte"
        else ok "Datensatz mit allen Abzeichen veröffentlicht"; fi
    else fail "Datensatz nicht lesbar"; fi
    case "$(lb_code "https://${DOMAIN}/labelsync.php")" in
        403) ok "Webseite: labelsync.php nimmt nur signierte Anfragen an" ;;
        404) warn "Webseite: labelsync.php fehlt noch – bis dahin werden keine Abzeichen vergeben" ;;
        *) fail "Webseite: labelsync.php antwortet unerwartet" ;;
    esac
}
lb_check_kurz() {   # für „ghostnode check“ (nur lesen, ohne Netz)
    lb_installed || return 0
    lb_off && return 0
    lb_health && ok "GhostLabels: antwortet" || fail "GhostLabels: antwortet nicht – ghostnode labels status"
    [ -f "$LB_NGINX_DIR/sites-enabled/$LB_NAME.conf" ] || fail "GhostLabels: nginx-Block fehlt – ghostnode labels install"
}
lb_aus() {
    lb_installed || die "GhostLabels ist nicht eingerichtet."
    step "🏷 GhostLabels abschalten"
    : > "$LB_DIR/aus"
    systemctl disable --now "$LB_UNIT-werte.timer" >/dev/null 2>&1 || true
    systemctl disable --now "$LB_UNIT" >/dev/null 2>&1 || true
    lb_nginx aus || warn "nginx nicht aktualisiert."
    ok "abgeschaltet (nur 503). Gesetzte Abzeichen bleiben bei Bluesky sichtbar; Abwahlen kommen erst nach „labels an“ an."
}
lb_remove() {
    local a ans='' eintrag=0 daten=0 ja=0 host did plan
    lb_installed || [ -f "$LB_ENV" ] || die "GhostLabels ist nicht eingerichtet."
    lb_flag eintrag && eintrag=1; lb_flag daten-loeschen && daten=1; lb_flag ja && ja=1
    host=$(lb_host); did=$(lb_did)
    echo "  GhostLabels ($host) entfernen. Gesetzte Abzeichen können bei Bluesky sichtbar bleiben – vorher alle auf „aus“ stellen und einige Tage laufen lassen."
    [ "$eintrag" = 1 ] && echo "  --eintrag: Datensatz und beide PLC-Einträge werden entfernt (Bestätigung + E-Mail-Code)."
    [ "$daten" = 1 ] && echo "  --daten-loeschen: Label-Protokoll, Definitionen, Signierschlüssel und Geheimnisse gehen ENDGÜLTIG verloren."
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „--ja“."
        read -r -p "  Entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    if [ "$eintrag" = 1 ]; then   # zuerst, solange der Dienst noch läuft
        lb_need_sky; lb_need_tty
        lb_plc_data "$did" || die "plc.directory nicht erreichbar – nichts geändert."
        plan=$(printf '%s' "$LB_PLCDATA" | lb_tool plc-weg) || die "PLC-Plan nicht möglich – nichts geändert."
        if [ "$(printf '%s' "$plan" | lb_json aendern)" = true ]; then lb_plc_aendern "$did" "$plan" || die "Einträge nicht entfernt – nichts weiter geändert."; fi
        lb_login "$did" || { lb_logout "$did"; die "Datensatz nicht gelöscht (Anmeldung) – erneut versuchen."; }
        lb_api POST com.atproto.repo.deleteRecord "$LB_JWT" < <(printf '{"repo":"%s","collection":"app.bsky.labeler.service","rkey":"self"}' "$did")
        [ "$SKY_CODE" = 200 ] || warn "Datensatz nicht gelöscht ($(sky_fehler))."
        lb_logout "$did"
    fi
    step "🏷 GhostLabels entfernen"
    systemctl disable --now "$LB_UNIT-werte.timer" >/dev/null 2>&1 || true
    systemctl disable --now "$LB_UNIT" >/dev/null 2>&1 || true
    lb_web_env aus
    rm -f "${LB_UNIT_DIR:?}/${LB_UNIT:?}.service" "${LB_UNIT_DIR:?}/$LB_UNIT-werte.service" "${LB_UNIT_DIR:?}/$LB_UNIT-werte.timer" "${LB_PUBLIC:?}"
    systemctl daemon-reload 2>/dev/null || true
    rm -f "${LB_NGINX_DIR:?}/sites-enabled/${LB_NAME:?}.conf" "${LB_NGINX_DIR:?}/sites-available/${LB_NAME:?}.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    [ -z "$host" ] || SKY_LE_LIVE=$LB_LE_LIVE SKY_NGINX_DIR=$LB_NGINX_DIR sky_cert_remove "$host"
    rm -rf "${LB_DIR:?}" "${LB_DIR:?}.neu" "${LB_DIR:?}.alt"
    if [ "$daten" = 1 ]; then
        rm -f "${LB_HOOK:?}" "${LB_ENV:?}" "${LB_KEY:?}" "${LB_KEY:?}.alt" "${LB_KEY:?}.neu"
        [ "$(basename "$LB_DATA")" != ghostnode-labels ] || rm -rf "${LB_DATA:?}"
        ok "GhostLabels samt Daten entfernt."
    else ok "GhostLabels entfernt – Protokoll, Schlüssel und Geheimnisse bleiben (und im Backup). Wieder an: ghostnode labels install --domain=$host"; fi
}
cmd_labels() {
    local pos=() a use="Aufruf: ghostnode labels [status|install --domain=labels.NAME|einrichten|check|werte|an|aus|schluessel-wechsel|remove [--eintrag] [--daten-loeschen] [--ja]]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --domain=*|--ja|--eintrag|--daten-loeschen) ;;
            -*) die "Unbekannte Option: $a ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    [ ${#pos[@]} -le 1 ] || { [ "${pos[0]}" = werte ] && [ "${pos[1]}" = auto ] && [ ${#pos[@]} = 2 ]; } || die "$use"
    case "${pos[0]:-status}" in
        status) lb_status ;;
        install) lb_install || exit 1 ;;
        einrichten) lb_einrichten ;;
        check) lb_check; [ "$FAILS" = 0 ] || exit 1 ;;
        werte) lb_werte "${pos[1]:-}" ;;
        an) lb_installed || die "GhostLabels ist nicht eingerichtet – zuerst: ghostnode labels install"; LB_AN=1; lb_install || exit 1 ;;
        aus) lb_aus ;;
        schluessel-wechsel) lb_schluessel_wechsel ;;
        remove|entfernen) lb_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-labels
