# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-search: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-search (🔍 GhostSearch: eigene Suche auf SearXNG unter search.<domain> – Tests: tools/tests/search_root_test.sh, ghostsearch_test.php)
# Eigene Umsetzung (Einbindung). Gelesen, nichts übernommen: docs.searxng.org (installation, settings, engines) und der Quelltext des
# festgeschriebenen Commits (webapp, webadapter, query, preferences, search, results, network). SearXNG selbst (AGPL-3.0-or-later,
# github.com/searxng/searxng) läuft UNVERÄNDERT; eigene Zusätze liegen daneben (server/searxng/gn_search.py, settings.yml, gs.css).
#   Zugang   nur Besitzerin und einzeln Freigeschaltete („search.use“): Tor der Webseite (nginx auth_request, inc/modules/ghostsearch.php)
#   Dienst   ghostnode-search.service, eigener Benutzer, NUR 127.0.0.1:$SEARCH_PORT, KEINE Protokolle (stdout/stderr verworfen, nginx ohne
#            Zugriffsprotokoll, Fehlerprotokoll aus) – Fehlertexte von Quellen enthalten die Suchanfrage
#   Netz     nft-Regel: der Dienst erreicht weder diesen Server (Loopback/eigene Adressen) noch private Netze, nur DNS (Schutz vor SSRF,
#            auch über den Bilder-Proxy); ausgehend sonst offen (Suchquellen)
#   Befehl   ghostnode search [status|install|check|update|logs|remove [--ja]] [--host=search.DOMAIN]
# Neue SearXNG-Version: Commit ein paar Tage abhängen lassen, „uv pip compile --generate-hashes --universal --python-version 3.11“ über
# requirements.txt + requirements-server.txt, requirements.txt hier ersetzen, SEARCH_COMMIT + SEARCH_REQ_SHA256 ändern, katalog.py neu
# laufen lassen, tools/tests/search_root_test.sh + Probesuche.
SEARCH_COMMIT=83df62b08fba75f8bc54de31e44a105291cbd125          # 2026-12-23
SEARCH_REQ_SHA256=0f25bc13956936d83285ca2b3a6f2a9f72b321dbe7baacd32bd5505bc39460a2
SEARCH_REPO=${SEARCH_REPO:-https://github.com/searxng/searxng}
SEARCH_PORT=18190                                              # nur 127.0.0.1
SEARCH_USER=gn-search
SEARCH_UNIT=ghostnode-search
SEARCH_BASE=${SEARCH_BASE:-/opt/ghostnode/searxng}             # root-eigen: <commit12>/{src,venv,gn_search.py,gs.css}, current → aktive
SEARCH_CONF_DIR=${SEARCH_CONF_DIR:-/etc/gn-search}             # 0750 root:gn-search: settings.yml, secret, search.nft
SEARCH_STATE=${SEARCH_STATE:-/var/lib/ghostnode-search}        # nur Zustand je Quelle (state.json)
SEARCH_ENV=${SEARCH_ENV:-$CONF_DIR/search-tor.env}             # Tor-Schlüssel für die Webseite (0640 root:<Web>)
SEARCH_UNIT_DIR=${SEARCH_UNIT_DIR:-/etc/systemd/system}
SEARCH_NGINX_DIR=${SEARCH_NGINX_DIR:-/etc/nginx}
SEARCH_LE_LIVE=${SEARCH_LE_LIVE:-/etc/letsencrypt/live}
SEARCH_ACME=${SEARCH_ACME:-/var/www/letsencrypt}
SEARCH_WEB_SOCK=${SEARCH_WEB_SOCK:-/run/php/ghostnode.sock}    # PHP-Pool der Webseite (gn-web) – dort läuft das Tor
SEARCH_NAME=ghostnode-search
SEARCH_NFT_TABLE=ghostnode_search
SEARCH_WATCH=ghostnode-search-wacht                            # Wächter: Netz-Sperre weg → neu laden oder Dienst stoppen

search_src() { printf '%s' "${GN_MOD_DIR%/module}/searxng"; }
search_ver_dir() { printf '%s/%s' "$SEARCH_BASE" "${SEARCH_COMMIT:0:12}"; }
search_installed() { [ -f "$SEARCH_ENV" ] && [ -L "$SEARCH_BASE/current" ]; }
search_env_val() { [ -f "$SEARCH_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$SEARCH_ENV" | tail -n 1; }   # nur lesen, nie ausführen
search_host() {   # --host= > gespeichert > search.<domain>; nie die Adresse der Webseite selbst
    local h='' a
    for a in "${ARGS[@]}"; do [[ "$a" == --host=* ]] && h=${a#--host=}; done
    [ -n "$h" ] || h=$(search_env_val GS_HOST)
    [ -n "$h" ] || h="search.${DOMAIN:-}"
    h=$(printf '%s' "$h" | tr 'A-Z' 'a-z')
    [[ "$h" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "Ungültige Adresse für GhostSearch: $h"
    [ "$h" != "${DOMAIN:-}" ] && [ "$h" != "www.${DOMAIN:-}" ] || die "GhostSearch braucht eine EIGENE Adresse, nicht die der Webseite."
    printf '%s' "$h"
}
search_health() { curl -s -m 5 "http://127.0.0.1:$SEARCH_PORT/healthz" 2>/dev/null | grep -qx OK; }
search_wait() { local i=0; while [ $i -lt 40 ] && ! search_health; do sleep 1; i=$((i + 1)); done; search_health; }

search_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "GhostSearch braucht die Webseite auf diesem Server (das Tor läuft in ihrem PHP-Pool)."
    [ "${FRONT:-nginx}" = nginx ] || die "GhostSearch braucht nginx vorne."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostSearch braucht systemd."
    local f; for f in search-gate.php tools/suche-tor.php inc/modules/ghostsearch.php; do
        [ -f "$WEB_DIR/$f" ] || die "Webseite zu alt für GhostSearch ($f fehlt) – zuerst: ghostnode update"
    done
    [ -e "$SEARCH_WEB_SOCK" ] || die "PHP-Pool der Webseite ($SEARCH_WEB_SOCK) fehlt – zuerst: ghostnode update"
    nginx -V 2>&1 | grep -- '--with-http_auth_request_module' >/dev/null || die "nginx ohne auth_request-Modul – ohne Tor wird GhostSearch nicht eingerichtet."
    nginx -V 2>&1 | grep -- '--with-http_sub_module' >/dev/null || die "nginx ohne sub_filter-Modul."
    python3 -c 'import sys; sys.exit(0 if sys.version_info >= (3, 11) else 1)' 2>/dev/null || die "GhostSearch braucht Python ≥ 3.11 (Debian 12 / Ubuntu 24.04 oder neuer)."
    command -v git >/dev/null || install_quiet git || die "git fehlt."
    python3 -c 'import ensurepip, venv' 2>/dev/null || install_quiet python3-venv || die "python3-venv fehlt."
    command -v nft >/dev/null || install_quiet nftables || die "nftables fehlt – ohne die Netz-Sperre wird GhostSearch nicht eingerichtet."
    [ "$(sha256sum < "$(search_src)/requirements.txt" | cut -d' ' -f1)" = "$SEARCH_REQ_SHA256" ] || die "server/searxng/requirements.txt passt nicht zur festen Prüfsumme – nichts installiert."
    local free; free=$(df -Pk "${SEARCH_FREE_DIR:-/opt}" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge 1048576 ] || die "Zu wenig freier Platz für GhostSearch (mindestens 1 GB)."
}
search_build() {   # fester Commit + geprüfte Abhängigkeiten in <commit12>.neu, erst fertig umbenennen (nie halbe Stände)
    local dir new head; dir=$(search_ver_dir); new=$dir.neu
    if [ -f "$dir/.fertig" ]; then return 0; fi
    rm -rf "${new:?}" "${dir:?}"; install -d -m 0755 "$SEARCH_BASE" "$new" "$new/src"
    git -C "$new/src" init -q || die "git init fehlgeschlagen."
    git -C "$new/src" fetch -q --depth 1 "$SEARCH_REPO" "$SEARCH_COMMIT" || { rm -rf "${new:?}"; die "SearXNG $SEARCH_COMMIT ließ sich nicht laden – nichts geändert."; }
    git -C "$new/src" checkout -q FETCH_HEAD || { rm -rf "${new:?}"; die "git checkout fehlgeschlagen."; }
    head=$(git -C "$new/src" rev-parse HEAD 2>/dev/null || true)
    [ "$head" = "$SEARCH_COMMIT" ] || { rm -rf "${new:?}"; die "Geladener Stand ($head) ist nicht der feste Commit – nichts installiert."; }
    python3 -m venv "$new/venv" || { rm -rf "${new:?}"; die "venv fehlgeschlagen."; }
    "$new/venv/bin/pip" install -q --disable-pip-version-check --require-hashes --only-binary=:all: -r "$(search_src)/requirements.txt" </dev/null \
        || { rm -rf "${new:?}"; die "Abhängigkeiten ließen sich nicht mit den festen Prüfsummen installieren – nichts geändert."; }
    ( cd "$new/src" && "$new/venv/bin/python" -m searx.version freeze >/dev/null ) || { rm -rf "${new:?}"; die "Versionsdatei nicht erzeugt."; }
    rm -rf "${new:?}/src/.git"
    mv "$new" "$dir" || die "Umbenennen fehlgeschlagen."
    : > "$dir/.fertig"
    ok "SearXNG ${SEARCH_COMMIT:0:9} geladen (Commit + Abhängigkeiten geprüft)"
}
search_files() {   # eigene Zusätze in die Version legen (root-eigen, nur lesbar)
    local dir; dir=$(search_ver_dir)
    install -m 0644 "$(search_src)/gn_search.py" "$dir/gn_search.py"
    install -m 0644 "$(search_src)/sperre.py" "$dir/sperre.py"               # feste Suchsperre (ohne die Dateien startet der Dienst nicht)
    install -m 0644 "$(search_src)/sperrliste.json" "$dir/sperrliste.json"
    install -m 0644 "$(search_src)/gs.css" "$dir/gs.css"
    search_source_offer "$dir/quellcode"
    chmod -R go+rX "$dir"
}
search_source_offer() {   # AGPL § 13: alle eigenen Zusätze (settings.yml als Vorlage – ohne Schlüssel)
    local q=$1 f list=''
    install -d -m 0755 "$q"
    for f in gn_search.py sperre.py sperrliste.json settings.yml gs.css katalog.py requirements.txt; do
        install -m 0644 "$(search_src)/$f" "$q/$f"
        list="$list<li><a href=\"/_gn/quellcode/$f\">$f</a></li>"
    done
    printf '%s\n' '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Quellcode</title></head><body><h1>Unsere Anpassungen (AGPL-3.0)</h1>' \
        "<p>SearXNG selbst läuft unverändert: <a href=\"https://github.com/searxng/searxng/tree/$SEARCH_COMMIT\" rel=\"noreferrer\">Commit ${SEARCH_COMMIT:0:9}</a>. Eigene Zusätze:</p><ul>$list</ul></body></html>" > "$q/index.html"
}
search_settings() {   # search_settings HOST → settings.yml (0640 root:gn-search); Schlüssel bleibt
    local secret tmp
    install -d -m 0750 "$SEARCH_CONF_DIR"; chown "root:$SEARCH_USER" "$SEARCH_CONF_DIR" 2>/dev/null || true
    secret=$(cat "$SEARCH_CONF_DIR/secret" 2>/dev/null || true)
    [[ "$secret" =~ ^[A-Za-z0-9]{48,128}$ ]] || secret=$(rand 64)
    [[ "$secret" =~ ^[A-Za-z0-9]{48,128}$ ]] || die "Schlüssel ließ sich nicht erzeugen."
    ( umask 077; printf '%s\n' "$secret" > "$SEARCH_CONF_DIR/secret" )
    tmp=$(mktemp "$SEARCH_CONF_DIR/.yml.XXXXXX") || die "Kann $SEARCH_CONF_DIR nicht beschreiben."
    # Schlüssel nur über die Datei, nie als Argument
    SEC="$secret" awk -v host="$1" -v site="${DOMAIN:?}" '{gsub(/@HOST@/, host); gsub(/@SITE@/, site); i = index($0, "@SECRET@"); if (i) $0 = substr($0, 1, i - 1) ENVIRON["SEC"] substr($0, i + 8); print}' \
        "$(search_src)/settings.yml" > "$tmp"
    chmod 640 "$tmp"; chown "root:$SEARCH_USER" "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$SEARCH_CONF_DIR/settings.yml"
}
search_nft_text() {   # Netz-Sperre für den Dienst-Benutzer: nur DNS nach innen, sonst weder dieser Server noch private Netze
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostSearch: der Dienst (SSRF über Quellen oder Bilder-Proxy) erreicht weder diesen Server noch private Netze
table inet $SEARCH_NFT_TABLE {}
delete table inet $SEARCH_NFT_TABLE
table inet $SEARCH_NFT_TABLE {
    chain out {
        type filter hook output priority 0; policy accept;
        ct state established,related accept
        meta skuid "$SEARCH_USER" udp dport 53 accept
        meta skuid "$SEARCH_USER" tcp dport 53 accept
        meta skuid "$SEARCH_USER" oifname "lo" reject
        meta skuid "$SEARCH_USER" ip daddr { 0.0.0.0/8, 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.0.0.0/24, 192.168.0.0/16, 198.18.0.0/15, 224.0.0.0/4, 240.0.0.0/4 } reject
        meta skuid "$SEARCH_USER" ip6 daddr { ::/128, ::1/128, ::ffff:0:0/96, 64:ff9b::/96, fc00::/7, fe80::/10, ff00::/8 } reject
    }
}
EOF
}
search_unit_text() {
    local cur=$SEARCH_BASE/current
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostSearch (SearXNG ${SEARCH_COMMIT:0:9}), nur 127.0.0.1:$SEARCH_PORT, keine Protokolle
[Unit]
Description=GhostSearch (eigene Suche, SearXNG)
After=network-online.target nftables.service
Wants=network-online.target $SEARCH_WATCH.service
PartOf=nftables.service

[Service]
User=$SEARCH_USER
Group=$SEARCH_USER
Environment=PYTHONPATH=$cur/src:$cur SEARXNG_SETTINGS_PATH=$SEARCH_CONF_DIR/settings.yml SEARXNG_DISABLE_ETC_SETTINGS=1 GN_SEARCH_STATE=$SEARCH_STATE/state.json PYTHONDONTWRITEBYTECODE=1
ExecStartPre=+$(command -v nft || echo /usr/sbin/nft) -f $SEARCH_CONF_DIR/search.nft
ExecStart=$cur/venv/bin/python -m granian --interface wsgi --host 127.0.0.1 --port $SEARCH_PORT --workers 1 --blocking-threads 8 --no-access-log --no-log gn_search:application
WorkingDirectory=$cur
StandardOutput=null
StandardError=null
Restart=on-failure
RestartSec=5
UMask=0077
StateDirectory=${SEARCH_STATE##*/}
StateDirectoryMode=0750
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$SEARCH_STATE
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
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
LimitCORE=0
MemoryMax=400M
CPUQuota=100%
TasksMax=128
LimitNOFILE=4096

[Install]
WantedBy=multi-user.target
EOF
}
search_watch_script() {   # Skript statt Zeile in der Unit (systemd würde Anführungszeichen und $ selbst auswerten)
    local nft; nft=$(command -v nft || true); [ "${nft:0:1}" = / ] || nft=/usr/sbin/nft
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh – GhostSearch: Regel noch da? sonst neu laden; geht das nicht, Dienst stoppen (zu statt offen)
$nft list table inet $SEARCH_NFT_TABLE 2>/dev/null | grep 'oifname "lo" reject' >/dev/null && exit 0
$nft -f $SEARCH_CONF_DIR/search.nft 2>/dev/null || systemctl stop --no-block $SEARCH_UNIT.service
EOF
}
search_watch_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostSearch: Wächter über die Netz-Sperre („nft flush ruleset“, anderer Regelsatz)
[Unit]
Description=GhostSearch Netz-Sperre (Wächter)
BindsTo=$SEARCH_UNIT.service
After=$SEARCH_UNIT.service

[Service]
ExecStart=/bin/sh -c 'while sleep 5; do /bin/sh $SEARCH_CONF_DIR/wacht.sh; done'
StandardOutput=null
Restart=always
RestartSec=5
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
EOF
}
# ---- Rückweg: Unit, Einstellungen und (bei gleicher Version) die eigenen Dateien
search_backup() {   # search_backup VERSIONSORDNER – Stand vor dem Update merken
    local b=$SEARCH_BASE/.vorher f
    rm -rf "${b:?}"; install -d -m 0700 "$b"
    for f in gn_search.py gs.css; do [ -f "$1/$f" ] && cp -p "$1/$f" "$b/$f"; done
    [ -f "$SEARCH_UNIT_DIR/$SEARCH_UNIT.service" ] && cp -p "$SEARCH_UNIT_DIR/$SEARCH_UNIT.service" "$b/unit"
    [ -f "$SEARCH_CONF_DIR/settings.yml" ] && cp -p "$SEARCH_CONF_DIR/settings.yml" "$b/settings.yml"
    return 0
}
search_rollback() {   # search_rollback VERSIONSORDNER – die Suchsperre (sperre.py, Liste) wird nie zurückgedreht
    local b=$SEARCH_BASE/.vorher f
    for f in gn_search.py gs.css; do [ -f "$b/$f" ] && cp -p "$b/$f" "$1/$f"; done
    [ "$1" = "$(search_ver_dir)" ] || { install -m 0644 "$(search_src)/sperre.py" "$1/sperre.py"; install -m 0644 "$(search_src)/sperrliste.json" "$1/sperrliste.json"; }
    [ -f "$b/unit" ] && cp -p "$b/unit" "$SEARCH_UNIT_DIR/$SEARCH_UNIT.service"
    [ -f "$b/settings.yml" ] && cp -p "$b/settings.yml" "$SEARCH_CONF_DIR/settings.yml"
    search_switch "$1"
    systemctl daemon-reload
    svc restart "$SEARCH_UNIT" || true
}
# ---- Tor-Schlüssel für die Webseite; bleibt, solange er gültig ist
search_tor_env() {
    # shellcheck disable=SC2034   # über save_kv geschrieben
    local GS_HOST=$1 GS_SITE="https://${DOMAIN:?}" GS_KEY
    GS_KEY=$(sed -n "s/^GS_KEY='\\([A-Za-z0-9]*\\)'\$/\\1/p" "$SEARCH_ENV" 2>/dev/null | tail -n 1) || GS_KEY=""
    [[ "$GS_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || GS_KEY=$(rand 64)
    [[ "$GS_KEY" =~ ^[A-Za-z0-9]{64,256}$ ]] || die "Tor-Schlüssel ließ sich nicht erzeugen."
    install -d -m 0750 "$CONF_DIR"
    ( umask 077; save_kv "$SEARCH_ENV.neu" GS_HOST GS_SITE GS_KEY ) || die "Tor-Einstellung nicht geschrieben."
    chown root:"${APP_USER:-root}" "$SEARCH_ENV.neu" 2>/dev/null || true; chmod 640 "$SEARCH_ENV.neu"; mv -f "$SEARCH_ENV.neu" "$SEARCH_ENV"
}
search_nginx_tor() {   # search_nginx_tor AKTION – Aufruf des Tors OHNE Adresse/Abfrage und ohne Inhalt der Anfrage
    echo "        fastcgi_pass unix:$SEARCH_WEB_SOCK;"
    echo "        fastcgi_pass_request_body off;"
    echo "        fastcgi_param SCRIPT_FILENAME $WEB_DIR/tools/suche-tor.php;"
    echo "        fastcgi_param SCRIPT_NAME /_gn_tor;"
    echo "        fastcgi_param REQUEST_URI /_gn_tor;"
    if [ "$1" = einlass ]; then echo "        fastcgi_param QUERY_STRING \$args;"; else echo "        fastcgi_param QUERY_STRING \"\";"; fi
    echo "        fastcgi_param REQUEST_METHOD \$request_method;"
    echo "        fastcgi_param CONTENT_LENGTH \"\";"
    echo "        fastcgi_param CONTENT_TYPE \"\";"
    echo "        fastcgi_param REMOTE_ADDR \$remote_addr;"
    echo "        fastcgi_param SERVER_NAME \$server_name;"
    echo "        fastcgi_param SERVER_PROTOCOL \$server_protocol;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_param GN_SEARCH_TOR $1;"
    echo "        fastcgi_param GN_SEARCH_PATH \$uri;"
}
search_nginx_proxy() {
    echo "        proxy_pass http://127.0.0.1:$SEARCH_PORT;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-Proto https;"
    echo "        proxy_set_header X-Forwarded-For 127.0.0.1;"   # SearXNG bekommt nie die Adresse der Person
    echo "        proxy_set_header X-Real-IP 127.0.0.1;"
    echo "        proxy_set_header Referer \"\";"
    echo "        proxy_set_header X-GN-Voll \$gn_voll;"          # ersetzt jeden Kopf des Besuchers (leer = gar kein Kopf)
    echo "        proxy_set_header Accept-Encoding \"\";"
    echo "        proxy_set_header Connection \"\";"
    echo "        proxy_hide_header Server-Timing;"
    echo "        proxy_max_temp_file_size 0;"
    echo "        proxy_read_timeout 30s;"
}
search_nginx_conf() {   # search_nginx_conf HOST TLS(0|1)
    local host=$1 v6='' cert="$SEARCH_LE_LIVE/$1" hsts
    [ -s /proc/net/if_inet6 ] && v6=1
    hsts="max-age=31536000$([ "${HSTS_SUBDOMAINS:-1}" = 1 ] && echo '; includeSubDomains')"
    echo "# erzeugt von ghostnode-root.sh – 🔍 GhostSearch für $host (nicht von Hand ändern, „ghostnode search update“ schreibt neu)"
    [ "$2" = 1 ] && echo "limit_req_zone \$binary_remote_addr zone=gn_search:1m rate=2r/s;"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_log /dev/null crit;"
    echo "    location /.well-known/acme-challenge/ { root $SEARCH_ACME; }"
    if [ "$2" = 1 ]; then echo "    location / { return 301 https://\$host/; }"; else echo "    location / { return 503; }"; fi   # nie mit Abfrage-Teil weiterleiten
    echo "}"
    [ "$2" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $host;"
    echo "    server_tokens off;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"
    echo "    add_header Strict-Transport-Security \"$hsts\" always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow, noarchive\" always;"
    echo "    add_header X-Frame-Options DENY always;"
    # nur eigene Skripte/Bilder; keine fremden Inhalte (Video-Rahmen, Karten-Kacheln) im Browser der Person
    echo "    add_header Content-Security-Policy \"default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; manifest-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'\" always;"
    echo "    access_log off;"                                  # keine Protokolle: weder Zugriffe noch Fehler (Fehlertexte nennen die Adresse)
    echo "    error_log /dev/null crit;"
    echo "    client_max_body_size 8k;"
    echo "    client_body_buffer_size 8k;"                      # Suchbegriffe landen nie in einer Zwischendatei
    echo "    auth_request /_gn_tor/pruefen;"
    echo "    auth_request_set \$gn_voll \$upstream_http_x_gn_voll;"
    echo "    error_page 401 = @gn_tor_anmelden;"
    echo "    error_page 403 = @gn_grenze;"
    echo "    location = /_gn_tor/pruefen {"; echo "        internal;"; search_nginx_tor pruefen; echo "    }"
    echo "    location = /_gn_tor/suche {"; echo "        internal;"; search_nginx_tor suche; echo "    }"
    echo "    location = /_gn_tor/einlass {"; echo "        auth_request off;"; search_nginx_tor einlass; echo "    }"
    echo "    location @gn_tor_anmelden {"; echo "        auth_request off;"; search_nginx_tor start; echo "    }"
    echo "    location @gn_grenze {"; echo "        auth_request off;"; search_nginx_tor grenze; echo "    }"
    echo "    location = /_gn/gs.css { alias $SEARCH_BASE/current/gs.css; default_type text/css; }"
    echo "    location = /_gn/quellcode { alias $SEARCH_BASE/current/quellcode/index.html; default_type text/html; charset utf-8; }"   # AGPL § 13
    echo "    location /_gn/quellcode/ { alias $SEARCH_BASE/current/quellcode/; default_type text/plain; charset utf-8; }"
    echo "    location = /search {"                             # jede Suche zählt (Tages- und Minutengrenze)
    echo "        limit_req zone=gn_search burst=6 nodelay;"
    echo "        auth_request /_gn_tor/suche;"
    echo "        auth_request_set \$gn_voll \$upstream_http_x_gn_voll;"
    echo "        sub_filter '</head>' '<link rel=\"stylesheet\" href=\"/_gn/gs.css\"></head>';"
    search_nginx_proxy
    echo "    }"
    echo "    location = /preferences {"
    echo "        sub_filter '</head>' '<link rel=\"stylesheet\" href=\"/_gn/gs.css\"></head>';"
    echo "        sub_filter '</body>' '<p style=\"max-width:60rem;margin:1rem auto;padding:0 1rem\">Quellen mit (us) sind US-Anbieter: Anfragen dorthin unterliegen dem US CLOUD Act. (sitz unbekannt) heißt: nicht sicher geklärt.</p></body>';"
    search_nginx_proxy
    echo "    }"
    echo "    location / {"
    echo "        sub_filter '</head>' '<link rel=\"stylesheet\" href=\"/_gn/gs.css\"></head>';"
    search_nginx_proxy
    echo "    }"
    echo "}"
}
search_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen → 0 ok
    local host=$1 f="$SEARCH_NGINX_DIR/sites-available/$SEARCH_NAME.conf" l="$SEARCH_NGINX_DIR/sites-enabled/$SEARCH_NAME.conf" bak='' tls=0 why
    command -v nginx >/dev/null || { warn "GhostSearch: nginx fehlt – zuerst: ghostnode install"; return 1; }
    [ -s "$SEARCH_LE_LIVE/$host/fullchain.pem" ] && [ -s "$SEARCH_LE_LIVE/$host/privkey.pem" ] && tls=1
    install -d -m 0755 "$SEARCH_NGINX_DIR/sites-available" "$SEARCH_NGINX_DIR/sites-enabled" "$SEARCH_ACME" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    search_nginx_conf "$host" "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        warn "GhostSearch: nginx-Konfiguration fehlerhaft – zurückgenommen: $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { warn "GhostSearch: nginx ließ sich nicht neu laden."; return 1; }
    [ "$tls" = 1 ] && ok "nginx: https://$host/ hinter dem Tor" || warn "nginx: $host noch ohne Zertifikat – nur 503 (DNS prüfen, dann: ghostnode search update)"
}
search_cert() {
    local host=$1 out
    [ -s "$SEARCH_LE_LIVE/$host/fullchain.pem" ] && [ -s "$SEARCH_LE_LIVE/$host/privkey.pem" ] && return 0
    [ "${NO_TLS:-0}" = 1 ] && { warn "--no-tls: kein Zertifikat für $host – später: ghostnode search update"; return 1; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $host."; return 1; }
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    out=$(certbot certonly --webroot -w "$SEARCH_ACME" --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$host" -d "$host" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $host nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode search update"; return 1; }
    ok "Zertifikat für $host (Verlängerung automatisch)"
}
search_switch() { ln -sfn "$1" "$SEARCH_BASE/current.neu" && mv -T "$SEARCH_BASE/current.neu" "$SEARCH_BASE/current"; }
search_prune() {   # laufende und vorige Version behalten
    local d keep=" $(basename "$(readlink "$SEARCH_BASE/current" 2>/dev/null || echo x)") ${1##*/} "
    for d in "$SEARCH_BASE"/*/; do
        d=${d%/}
        [ -d "$d" ] && [ ! -L "$d" ] && [[ "${d##*/}" =~ ^[0-9a-f]{12}(\.neu)?$ ]] && [[ "$keep" != *" ${d##*/} "* ]] && rm -rf "${d:?}"
    done
    return 0
}
search_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar
    local host old=''
    host=$(search_host) || return 1
    step "🔍 GhostSearch – $host"
    search_preflight
    if ! search_installed; then need_port "$SEARCH_PORT" ghostsearch; fi
    # merken, ob WIR den Benutzer anlegen (nur dann entfernt „remove“ ihn wieder)
    id -u "$SEARCH_USER" >/dev/null 2>&1 || { install -d -m 0750 "$SEARCH_CONF_DIR"; : > "$SEARCH_CONF_DIR/benutzer-angelegt"; }
    svc_user "$SEARCH_USER"
    old=$(readlink "$SEARCH_BASE/current" 2>/dev/null || true)
    search_build
    [ -z "$old" ] || search_backup "$old"
    search_files
    gn_path_traverse "$SEARCH_BASE"
    search_settings "$host"
    ( umask 077; search_nft_text > "$SEARCH_CONF_DIR/search.nft" ); chmod 600 "$SEARCH_CONF_DIR/search.nft"
    nft -c -f "$SEARCH_CONF_DIR/search.nft" >/dev/null 2>&1 || die "GhostSearch: die Netz-Sperre (nft) lässt sich nicht laden – ohne sie startet der Dienst nicht."
    search_unit_text > "$SEARCH_UNIT_DIR/$SEARCH_UNIT.service"; chmod 644 "$SEARCH_UNIT_DIR/$SEARCH_UNIT.service"
    search_watch_script > "$SEARCH_CONF_DIR/wacht.sh"; chmod 600 "$SEARCH_CONF_DIR/wacht.sh"
    search_watch_text > "$SEARCH_UNIT_DIR/$SEARCH_WATCH.service"; chmod 644 "$SEARCH_UNIT_DIR/$SEARCH_WATCH.service"
    search_switch "$(search_ver_dir)"
    systemctl daemon-reload
    svc enable "$SEARCH_UNIT"
    svc restart "$SEARCH_UNIT" || true
    if ! search_wait; then
        if [ -n "$old" ] && [ -f "$old/.fertig" ]; then
            search_rollback "$old"
            search_wait && die "GhostSearch: der neue Stand startet nicht – zurück auf den vorigen (${old##*/}). Prüfen: ghostnode search check"
        fi
        die "GhostSearch antwortet nicht auf 127.0.0.1:$SEARCH_PORT – ghostnode search check"
    fi
    rm -rf "${SEARCH_BASE:?}/.vorher"
    svc restart "$SEARCH_WATCH" || true
    search_prune "$old"
    ok "läuft auf 127.0.0.1:$SEARCH_PORT (von außen nur durch das Tor)"
    search_tor_env "$host"
    if dns_ok "$host"; then search_cert "$host" || true
    else warn "GhostSearch: $host zeigt (noch) nicht auf diesen Server – DNS-Eintrag anlegen, dann: ghostnode search update"; fi
    search_nginx "$host" || return 1
    echo "  Zugang: nur du (Besitzerin) bzw. einzeln freigeschaltete Konten (Zentrale → Benutzer → Einzelne Rechte → GhostSearch)."
}
search_states() {   # je eingeschalteter Quelle der letzte Zustand – nur Namen, Zeit und Fehlerart
    local py=$SEARCH_BASE/current/venv/bin/python
    [ -x "$py" ] || return 0
    "$py" -I - "$SEARCH_CONF_DIR/settings.yml" "$SEARCH_STATE/state.json" <<'PY' 2>/dev/null || echo "  Zustand nicht lesbar"
import json, sys, time, yaml
cfg = yaml.safe_load(open(sys.argv[1], encoding="utf-8"))
try:
    state = json.load(open(sys.argv[2], encoding="utf-8"))
except (OSError, ValueError):
    state = {}
def when(t):
    return time.strftime("%d.%m. %H:%M", time.localtime(t)) if t else "nie"
for e in cfg.get("engines", []):
    if e.get("disabled") and e["name"] not in state:
        continue
    s = state.get(e["name"], {})
    ok, bad = s.get("ok", 0), s.get("fehler", 0)
    if not ok and not bad:
        text = "noch nicht abgefragt"
    elif bad > ok:
        text = "gestört seit %s (%s), zuletzt gut: %s" % (when(bad), str(s.get("grund", "?")).rsplit(".", 1)[-1], when(ok))
    else:
        text = "gut (%s)" % when(ok)
    print("  %-34s %s" % (e["name"], text))
PY
}
search_status() {
    step "🔍 GhostSearch"
    search_installed || { warn "nicht eingerichtet – ghostnode search install"; return 0; }
    local host; host=$(search_host) || return 1
    ok "Adresse: $host · SearXNG ${SEARCH_COMMIT:0:9} (aktiv: $(basename "$(readlink "$SEARCH_BASE/current")"))"
    is_active "$SEARCH_UNIT" && ok "Dienst läuft" || warn "Dienst läuft nicht – ghostnode search logs"
    is_active "$SEARCH_WATCH" && ok "Wächter der Netz-Sperre läuft" || warn "Wächter der Netz-Sperre läuft nicht – ghostnode search update"
    search_health && ok "antwortet auf 127.0.0.1:$SEARCH_PORT" || warn "antwortet nicht auf 127.0.0.1:$SEARCH_PORT"
    nft list table inet "$SEARCH_NFT_TABLE" >/dev/null 2>&1 && ok "Netz-Sperre aktiv" || warn "Netz-Sperre fehlt – ghostnode search update"
    [ -s "$SEARCH_LE_LIVE/$host/fullchain.pem" ] && ok "Zertifikat vorhanden" || warn "kein Zertifikat für $host – ghostnode search update"
    [ -f "$SEARCH_NGINX_DIR/sites-enabled/$SEARCH_NAME.conf" ] && ok "nginx-Block aktiv" || warn "nginx-Block fehlt – ghostnode search update"
}
search_code() { curl -s -o /dev/null -m 8 -w '%{http_code}' "$@" 2>/dev/null || true; }
search_check() {   # Selbsttest (nur lesen, ohne Suchanfragen)
    search_installed || return 0
    local host r p
    host=$(search_host) || return 0
    search_health && ok "GhostSearch: antwortet" || { fail "GhostSearch: antwortet nicht – ghostnode search status"; return 0; }
    nft list table inet "$SEARCH_NFT_TABLE" >/dev/null 2>&1 && ok "GhostSearch: Netz-Sperre aktiv" || fail "GhostSearch: Netz-Sperre fehlt (ghostnode search update)"
    [ "$(search_code "http://127.0.0.1:$SEARCH_PORT/config")" = 404 ] && ok "GhostSearch: Verwaltungs-Adressen gesperrt" || fail "GhostSearch: /config erreichbar (Hülle fehlt)"
    if [ -s "$SEARCH_LE_LIVE/$host/fullchain.pem" ]; then
        for p in / /search /preferences /image /opensearch.xml /static/themes/simple/sxng-core.min.js; do
            r=$(curl --noproxy '*' -sk -m 10 -o /dev/null -w '%{http_code} %{redirect_url}' --resolve "$host:443:127.0.0.1" "https://$host$p" 2>/dev/null) || r=000
            case "$r" in "302 https://${DOMAIN:-x}/search-gate.php?"*) ;; *) fail "GhostSearch-Tor: $p ohne Anmeldung → $r (erwartet: 302 zur Webseite)" ;; esac
        done
        ok "GhostSearch: Tor geprüft (ohne Anmeldung nur Weiterleitung)"
    fi
    echo "  Quellen (Zustand aus den letzten Suchen):"
    search_states
}
search_logs() {
    echo "GhostSearch protokolliert keine Anfragen und keine Fehlertexte. Hier nur Start/Stopp des Dienstes:"
    journalctl -u "$SEARCH_UNIT" -n 40 --no-pager 2>/dev/null || true
}
search_cert_remove() {
    local host=$1 pem="$SEARCH_LE_LIVE/$1/fullchain.pem" names used
    [ -e "$pem" ] || return 0
    names=$(openssl x509 -in "$pem" -noout -ext subjectAltName 2>/dev/null | grep -oE 'DNS:[^, ]+' | sort -u)
    used=$(grep -RlF "/live/$host/" "$SEARCH_NGINX_DIR/sites-enabled" "$SEARCH_NGINX_DIR/conf.d" 2>/dev/null | head -n 1)
    if [ "$host" != ghostnode ] && [ "$names" = "DNS:$host" ] && [ -z "$used" ] && certbot delete --non-interactive --cert-name "$host" >/dev/null 2>&1; then ok "Zertifikat für $host gelöscht"
    else warn "Zertifikat für $host bleibt (geteilt oder nicht eindeutig)"; fi
}
search_remove() {
    local host a ja=0 ans=''
    search_installed || [ -f "$SEARCH_ENV" ] || [ -d "$SEARCH_BASE" ] || die "GhostSearch ist nicht eingerichtet."
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „ghostnode search remove --ja“."
        read -r -p "  GhostSearch entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    host=$(search_env_val GS_HOST)
    step "🔍 GhostSearch entfernen"
    systemctl stop "$SEARCH_WATCH" >/dev/null 2>&1 || true
    systemctl disable --now "$SEARCH_UNIT" >/dev/null 2>&1 || true
    rm -f "$SEARCH_UNIT_DIR/$SEARCH_UNIT.service" "$SEARCH_UNIT_DIR/$SEARCH_WATCH.service"
    systemctl daemon-reload 2>/dev/null || true
    rm -f "$SEARCH_NGINX_DIR/sites-enabled/$SEARCH_NAME.conf" "$SEARCH_NGINX_DIR/sites-available/$SEARCH_NAME.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    nft delete table inet "$SEARCH_NFT_TABLE" >/dev/null 2>&1 || true
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] && search_cert_remove "$host"
    rm -f "$SEARCH_ENV"   # ab hier lässt das Tor niemanden mehr durch
    if [ -f "$SEARCH_CONF_DIR/benutzer-angelegt" ] && id -u "$SEARCH_USER" >/dev/null 2>&1; then userdel "$SEARCH_USER" >/dev/null 2>&1 || warn "Benutzer $SEARCH_USER ließ sich nicht entfernen."; fi
    [ "$(basename "$SEARCH_CONF_DIR")" = gn-search ] && rm -rf "${SEARCH_CONF_DIR:?}"
    [ "$(basename "$SEARCH_STATE")" = ghostnode-search ] && rm -rf "${SEARCH_STATE:?}"
    [ "$(basename "$SEARCH_BASE")" = searxng ] && rm -rf "${SEARCH_BASE:?}"
    ok "GhostSearch entfernt (Freigaben an Konten bleiben)"
}
cmd_search() {
    local sub='status' a
    for a in "${ARGS[@]}"; do [[ "$a" == -* ]] || { sub=$a; break; }; done
    case "$sub" in
        status) search_status ;;
        install|update) search_install ;;
        check) search_installed || die "GhostSearch ist nicht eingerichtet."; search_check ;;
        logs) search_logs ;;
        remove) search_remove ;;
        *) die "Aufruf: ghostnode search [status|install|check|update|logs|remove [--ja]] [--host=search.DOMAIN]" ;;
    esac
}
# <<< gn-search
