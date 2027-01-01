# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-docs: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# Dokumente (optional – „ghostnode docs install“): CryptPad (AGPL-3.0-or-later) aus dem offiziellen Git-Repository github.com/cryptpad/cryptpad,
# fest mit Tag UND vollem Commit (Stand 2026-12-06: neueste stabile 2026.10.2 vom 2026-11-30, Sicherheitsupdate; npm-Abhängigkeiten über
# „npm ci“ mit den Prüfsummen aus package-lock.json). Dazu das offizielle SSO-Plugin github.com/cryptpad/sso (AGPL-3.0-or-later) 1.0.0 –
# laut Upgrade-Hinweisen von CryptPad 2026.10.0 die Version für den neuen Server. Neue Version: Tag aus
# „git ls-remote --tags https://github.com/cryptpad/cryptpad“ (Form JJJJ.M.N), CHANGELOG.md lesen (Upgrade-Hinweise, Plugin-Version),
# Commit des Tags hier eintragen, dann „ghostnode update“ (Backup vorher). Ohne gültige Werte (z. B. „TODO“) verweigert das Script die Installation.
DOCS_VERSION=2026.10.2
DOCS_COMMIT=f48b74b81d5b43aa396c6a0d6bee008e0985fb2a
DOCS_SSO_VERSION=1.0.0
DOCS_SSO_COMMIT=c149256066f6684dfc0fef701d4096d6ef7bbd9c

# >>> gn-docs (📝 Dokumente: CryptPad auf docs.<domain> mit „Mit GhostNode anmelden“ – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/docs_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung, nichts übernommen): docs.cryptpad.org (admin_guide/installation) sowie im offiziellen Repository
# github.com/cryptpad/cryptpad, Tag 2026.10.2: config/README.md, config/config.example.js, config/infra.example.js, lib/load-config.js,
# docs/example.nginx.conf, docs/cryptpad.service, install-office.sh, CHANGELOG.md (Upgrade-Hinweise 2026.10.0), dazu das npm-Paket cryptpad-server
# 1.0.8 (Plugin-Ordner lib/plugins, nodes_key) und das SSO-Plugin github.com/cryptpad/sso 1.0.0 (README, protocols/oidc.js, sso-utils.js).
# Installiert nur mit „ghostnode docs install“; danach hält „ghostnode update“ es auf der festen Version (DOCS_* oben im Script), Backup vor jedem
# Versionswechsel. Für Server ohne Dokumente ändert sich nichts.
#   Adressen    cdocs.<domain> (Hauptadresse) + cdocs-sandbox.<domain> (Sandbox – CryptPad braucht zwei Namen, die Oberfläche läuft in der Sandbox).
#               Ältere Installationen bleiben auf docs./docs-sandbox., bis „ghostnode docs umziehen“ läuft – NIE von selbst bei „update“.
#   Umzug       DOCS_ALT_HOST/DOCS_ALT_SANDBOX = die alten Namen. Sie sind danach NUR Weiterleitung (302, feste Ziele): kein HTML, kein Skript, auf
#               jeder Antwort „default-src 'none'“. Einzige Ausnahme /blob/<id> (nur lesen, immer als Binärdaten), weil Bilder in Dokumenten als
#               vollständige Adresse im verschlüsselten Inhalt stehen (www/pad/inner.js, CryptPad 2026.10.2) – dafür erlaubt nginx an den neuen Namen
#               zusätzlich „https://<alt>/blob/“ in „connect-src“. Collabora läuft NIE auf einem Namen, der je CryptPad war: im Browser liegen dort
#               weiter Anmeldedaten (Block_hash, User_hash …), die eine Lücke in einer anderen Anwendung lesen könnte.
#   Betrieb     Node.js als eigener Systembenutzer gn-docs, nur 127.0.0.1 (Ports $DOCS_PORT…$((DOCS_PORT + 9))), gehärtete systemd-Unit;
#               nginx auf dem Host ist der einzige Weg nach außen (HTTPS). Keine fremden CDNs – alles kommt von diesem Server.
#   Code        $DOCS_DIR (gehört root, für den Dienst nur lesbar), gebaut als gn-docs in $DOCS_DIR.neu, Commit geprüft, npm ci (Prüfsummen aus
#               package-lock.json), dann umgeschaltet; die vorige Fassung bleibt bis zum nächsten Bau als $DOCS_DIR.alt
#   Daten       $DOCS_DATA (verschlüsselte Dokumente, Dateien, Konten-Blöcke) – 0700 gn-docs, bleibt bei update/remove
#   Anmeldung   offizielles SSO-Plugin (OIDC) gegen die Webseite: App „docs“, Recht docs.access, Weiterleitung https://docs.<domain>/ssoauth.
#               Zusätzlich verlangt CryptPad ein eigenes CryptPad-Passwort (cpPassword + forceCpPassword): ohne es leitet CryptPad die Schlüssel nur
#               aus einem Wert ab, den der Server speichert – mit ihm bleiben die Schlüssel allein bei der Person (echte Ende-zu-Ende-Verschlüsselung).
#   Geheimnisse $DOCS_ENV (0600 root) + $DOCS_CFG/sso.js (0600 gn-docs) – nie auf dem Bildschirm, nie in argv, nie im Protokoll
#   GhostNode-Look  ghostnode docs theme [an|aus|status] (Standard: an; install/update setzen ihn von selbst): eigene Dateien aus server/docs-theme/
#               (Farben dunkel + hell, Zeichen, Favicon, Startseitentexte, Standard „dunkel“) werden in <cryptpad>/customize/ gelegt – das ist der von
#               CryptPad dafür vorgesehene Ordner (docs.cryptpad.org → Admin-Handbuch „Customization“; Dateien dort ersetzen die aus customize.dist/).
#               Beim Bau kommen sie in die neue Fassung, bevor umgeschaltet wird; „aus“ entfernt genau die Dateien, die wir gelegt haben (Liste in
#               customize/.ghostnode-theme). Der Programmcode von CryptPad bleibt unverändert.
#   Nie 18+     CryptPad ist ein normaler Bereich: keine NSFW-Verknüpfung, kein 18+-Schalter.
DOCS_UNIT=ghostnode-docs
DOCS_USER=gn-docs
DOCS_DIR=${DOCS_DIR:-/opt/ghostnode/cryptpad}
DOCS_DATA=${DOCS_DATA:-/var/lib/ghostnode-docs}
DOCS_BUILD=${DOCS_BUILD:-/var/cache/ghostnode-docs}          # npm-Zwischenspeicher + HOME des Baus (gehört gn-docs)
DOCS_CFG=${DOCS_CFG:-/etc/ghostnode-docs}                    # config.js, infra.js, sso.js für CryptPad – 0700 gn-docs, Dateien 0600
DOCS_CONF=${DOCS_CONF:-$CONF_DIR/docs.conf}
DOCS_ENV=${DOCS_ENV:-$CONF_DIR/docs.env}                     # OIDC client_id + Geheimnis (0600 root)
DOCS_ADMINS=${DOCS_ADMINS:-$CONF_DIR/docs-admins.txt}        # öffentliche Signaturschlüssel der CryptPad-Admins (ghostnode docs admin add)
DOCS_STATE=${DOCS_STATE:-/var/lib/ghostnode/docs.json}
DOCS_LOG=${DOCS_LOG:-/var/log/ghostnode-docs-build.log}
DOCS_UNIT_DIR=${DOCS_UNIT_DIR:-/etc/systemd/system}
DOCS_NGINX_DIR=${DOCS_NGINX_DIR:-/etc/nginx}
DOCS_LE_LIVE=${DOCS_LE_LIVE:-/etc/letsencrypt/live}
DOCS_BACKUP_BIN=${DOCS_BACKUP_BIN:-/usr/local/sbin/ghostnode-backup}
DOCS_REPO=${DOCS_REPO:-https://github.com/cryptpad/cryptpad.git}
DOCS_SSO_REPO=${DOCS_SSO_REPO:-https://github.com/cryptpad/sso.git}
DOCS_PORT=${DOCS_PORT:-18110}   # http-Knoten (nginx → hier); +1 Sandbox-Port, +2/+3 front, +4/+5 core, +6/+7 storage, +8/+9 storage-ws – alle nur 127.0.0.1
DOCS_CONF_VARS=(DOCS_HOST DOCS_SANDBOX DOCS_ALT_HOST DOCS_ALT_SANDBOX DOCS_INSTALLED DOCS_SSO DOCS_SSO_ENFORCED DOCS_OFFICE DOCS_QUOTA_MB DOCS_UPLOAD_MB DOCS_THEME DOCS_APPS_OFF)

docs_installed() { [ -f "$DOCS_CONF" ]; }
docs_load() {
    DOCS_ALT_HOST=''; DOCS_ALT_SANDBOX=''   # nie aus einem früheren Laden übrig lassen
    # shellcheck source=/dev/null
    if [ -f "$DOCS_CONF" ] && conf_source_ok "$DOCS_CONF"; then . "$DOCS_CONF"; fi
    if [ ! -f "$DOCS_CONF" ]; then
        # nach „docs remove“: die bisherigen Adressen behalten (Konten, Daten und Bild-Adressen hängen daran); sonst neu: cdocs./cdocs-sandbox.
        local weg=$DOCS_CONF.entfernt
        DOCS_HOST=${DOCS_WANT_HOST:-${DOCS_HOST:-$(docs_val "$weg" DOCS_HOST)}}; DOCS_SANDBOX=${DOCS_WANT_SANDBOX:-${DOCS_SANDBOX:-$(docs_val "$weg" DOCS_SANDBOX)}}   # --domain=/--sandbox= nur beim ersten Einrichten
        DOCS_ALT_HOST=$(docs_val "$weg" DOCS_ALT_HOST); DOCS_ALT_SANDBOX=$(docs_val "$weg" DOCS_ALT_SANDBOX)
        DOCS_HOST=${DOCS_HOST:-cdocs.${DOMAIN:-example.org}}; DOCS_SANDBOX=${DOCS_SANDBOX:-cdocs-sandbox.${DOMAIN:-example.org}}
    fi
    DOCS_HOST=${DOCS_HOST:-docs.${DOMAIN:-example.org}}; DOCS_SANDBOX=${DOCS_SANDBOX:-docs-sandbox.${DOMAIN:-example.org}}   # alte Einrichtung ohne Eintrag
    docs_host_ok "${DOCS_ALT_HOST:-}" && docs_host_ok "${DOCS_ALT_SANDBOX:-}" && [ "$DOCS_ALT_HOST" != "$DOCS_HOST" ] || { DOCS_ALT_HOST=''; DOCS_ALT_SANDBOX=''; }
    DOCS_SSO=${DOCS_SSO:-0}; DOCS_SSO_ENFORCED=${DOCS_SSO_ENFORCED:-1}; DOCS_OFFICE=${DOCS_OFFICE:-0}
    DOCS_QUOTA_MB=${DOCS_QUOTA_MB:-500}; DOCS_UPLOAD_MB=${DOCS_UPLOAD_MB:-50}; DOCS_THEME=${DOCS_THEME:-1}
    DOCS_APPS_OFF=$(docs_apps_norm "${DOCS_APPS_OFF:-}" 2>/dev/null) || DOCS_APPS_OFF=''   # beschädigte/fremde Liste → keine Apps ausgeblendet
    return 0
}
# Ausgeblendete Apps: nur feste Namen (CryptPad-Apps der Erstellen-Liste), kommagetrennt; „drive“ nie. docs_apps_norm LISTE → kanonische Liste (sortiert, ohne Doppelte), Fehler bei Fremdem.
DOCS_APPS_KNOWN="sheet doc presentation pad kanban code form poll whiteboard slide diagram"
docs_apps_norm() {
    local in=${1:-} a out='' k
    case "$in" in ''|keine|none|-) return 0 ;; esac
    [[ "$in" =~ ^[a-z]+(,[a-z]+)*$ ]] || return 1
    for k in $DOCS_APPS_KNOWN; do
        for a in ${in//,/ }; do [ "$a" = "$k" ] && { out=${out:+$out,}$k; break; }; done
    done
    for a in ${in//,/ }; do [[ " $DOCS_APPS_KNOWN " == *" $a "* ]] || return 1; done
    printf '%s\n' "$out"
}
docs_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$DOCS_CONF" "${DOCS_CONF_VARS[@]}"; chmod 640 "$DOCS_CONF"; docs_history_add; }
# Jeder Name, unter dem CryptPad je eingerichtet war (nur anhängen, nie löschen) – Collabora lehnt diese Adressen ab (61-nextcloud.sh)
DOCS_HISTORY=${DOCS_HISTORY:-$CONF_DIR/docs-adressen.txt}
docs_history_add() {
    local h
    for h in "${DOCS_HOST:-}" "${DOCS_SANDBOX:-}" "${DOCS_ALT_HOST:-}" "${DOCS_ALT_SANDBOX:-}"; do
        [ -n "$h" ] || continue
        grep -qxF -- "$h" "$DOCS_HISTORY" 2>/dev/null || { printf '%s\n' "$h" >> "$DOCS_HISTORY" && chmod 640 "$DOCS_HISTORY"; }
    done
    return 0
}
docs_pins_ok() {   # feste Version + voller Commit (CryptPad und SSO-Plugin) – sonst (z. B. „TODO“) wird nichts installiert
    local bad=0
    [[ "${DOCS_VERSION:-}" =~ ^20[0-9]{2}\.(1[0-2]|[1-9])\.[0-9]{1,3}$ ]] || { echo "  ✖ DOCS_VERSION ungültig: ${DOCS_VERSION:-leer}" >&2; bad=1; }
    [[ "${DOCS_COMMIT:-}" =~ ^[0-9a-f]{40}$ ]] || { echo "  ✖ DOCS_COMMIT ungültig (voller Commit nötig): ${DOCS_COMMIT:-leer}" >&2; bad=1; }
    [[ "${DOCS_SSO_VERSION:-}" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "  ✖ DOCS_SSO_VERSION ungültig: ${DOCS_SSO_VERSION:-leer}" >&2; bad=1; }
    [[ "${DOCS_SSO_COMMIT:-}" =~ ^[0-9a-f]{40}$ ]] || { echo "  ✖ DOCS_SSO_COMMIT ungültig (voller Commit nötig): ${DOCS_SSO_COMMIT:-leer}" >&2; bad=1; }
    return $bad
}
docs_host_ok() {   # gültige Subdomain, nicht die Hauptdomain
    [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ] && [ "$1" != "${DOMAIN:-}" ] && [ "$1" != "www.${DOMAIN:-}" ]
}
docs_num_ok() { [[ "${1:-}" =~ ^[1-9][0-9]{0,6}$ ]] && [ "$1" -le "$2" ]; }   # docs_num_ok WERT MAX
docs_val() { [ -f "$1" ] || return 0; sed -n "s/^$2='\(.*\)'\$/\1/p" "$1" | tail -n 1; }   # Wert aus einer save_kv-Datei lesen, ohne sie auszuführen
# CryptPads öffentlicher Signaturschlüssel (Einstellungen → Konto): „[name@docs.<domain>/<44 Zeichen Base64>]“. Streng geprüft, weil er als
# Zeichenkette in config.js landet: keine Anführungszeichen, kein Backslash, kein $, keine Steuerzeichen.
docs_admin_ok() {
    local k=${1:-}
    [ "${#k}" -le 400 ] || return 1
    [[ "$k" =~ ^\[([^]]{1,120})@([a-z0-9.-]{1,200})/([A-Za-z0-9+/_-]{43}=)\]$ ]] || return 1
    case "$k" in *'"'*|*"'"*|*'\'*|*'`'*|*'$'*) return 1 ;; esac
    ! LC_ALL=C grep -q '[[:cntrl:]]' <<<"$k"
}
docs_admin_list() { [ -f "$DOCS_ADMINS" ] || return 0; local k; while IFS= read -r k; do docs_admin_ok "$k" && printf '%s\n' "$k"; done < "$DOCS_ADMINS"; return 0; }

# ---- Dateien für CryptPad (Text auf stdout – so prüfbar). Alle Werte sind vorher geprüft (Namen, Zahlen, gnc_/gns_-Hex, Schlüssel).
docs_config_js() {
    local k
    echo "// erzeugt von ghostnode-root.sh – CryptPad $DOCS_VERSION für $DOCS_HOST (nicht von Hand ändern; „ghostnode docs …“ schreibt neu)"
    echo "// Schlüssel wie in config/config.example.js von CryptPad; Daten unter $DOCS_DATA."
    echo "module.exports = {"
    echo "    adminKeys: ["
    while IFS= read -r k; do [ -n "$k" ] && echo "        \"$k\","; done < <(docs_admin_list)
    echo "    ],"
    echo "    logIP: false,"
    echo "    inactiveTime: 90,                // Tage: nicht angeheftete Dokumente (ohne Konto) verfallen danach"
    echo "    archiveRetentionTime: 15,        // Tage: Gelöschtes liegt so lange im Archiv"
    echo "    disableIntegratedEviction: false,"
    echo "    maxUploadSize: $((DOCS_UPLOAD_MB * 1024 * 1024)),"
    echo "    defaultStorageLimit: $((DOCS_QUOTA_MB * 1024 * 1024)),   // Speicher je Konto (ghostnode docs quota MB)"
    echo "    blockDailyCheck: true,           // keine tägliche Meldung an den CryptPad-Server (Datensparsamkeit)"
    echo "    filePath: '$DOCS_DATA/datastore/',"
    echo "    archivePath: '$DOCS_DATA/data/archive',"
    echo "    pinPath: '$DOCS_DATA/data/pins',"
    echo "    taskPath: '$DOCS_DATA/data/tasks',"
    echo "    blockPath: '$DOCS_DATA/block',"
    echo "    blobPath: '$DOCS_DATA/blob',"
    echo "    blobStagingPath: '$DOCS_DATA/data/blobstage',"
    echo "    decreePath: '$DOCS_DATA/data/decrees',"
    echo "    logoPath: '$DOCS_DATA/data/logo',"
    echo "    challengePath: '$DOCS_DATA/data/challenges',   // Anmelde-Challenges (sonst relativ ./data/… im schreibgeschützten Code-Ordner → Anmeldung scheitert)"
    echo "    basePath: '$DOCS_DATA/data/',"
    echo "    logPath: '$DOCS_DATA/data/logs',"
    echo "    logToStdout: false,"
    echo "    logLevel: 'info',"
    echo "    logFeedback: false,"
    echo "    clientRoot: '$DOCS_DIR',"
    echo "    installMethod: 'ghostnode',"
    echo "};"
}
docs_infra_js() {   # Knoten nur auf 127.0.0.1 (infra.example.js: public, front, core, storage)
    local p=$DOCS_PORT
    echo "// erzeugt von ghostnode-root.sh – Aufbau der CryptPad-Knoten (nur 127.0.0.1; nach außen nur über nginx mit HTTPS)"
    echo "module.exports = {"
    echo "    public: { origin: 'https://$DOCS_HOST', sandboxOrigin: 'https://$DOCS_SANDBOX', httpHost: '127.0.0.1', httpPort: $p, httpSafePort: $((p + 1)), httpServerId: '' },"
    echo "    front: [ { host: '127.0.0.1', port: $((p + 2)) }, { host: '127.0.0.1', port: $((p + 3)) } ],"
    echo "    core: [ { host: '127.0.0.1', port: $((p + 4)) }, { host: '127.0.0.1', port: $((p + 5)) } ],"
    echo "    storage: [ { host: '127.0.0.1', port: $((p + 6)), wsPort: $((p + 8)) }, { host: '127.0.0.1', port: $((p + 7)), wsPort: $((p + 9)) } ],"
    echo "};"
}
docs_sso_js() {   # SSO-Plugin (README „sso.js sample configurations“) – Geheimnis nur hier (Datei 0600) und in $DOCS_ENV
    local cid sec
    cid=$(docs_val "$DOCS_ENV" DOCS_OIDC_CLIENT_ID); sec=$(docs_val "$DOCS_ENV" DOCS_OIDC_SECRET)
    echo "// erzeugt von ghostnode-root.sh – „Mit GhostID anmelden“ (OIDC der Webseite, Recht docs.access). Enthält ein Geheimnis: nur gn-docs (0600)."
    echo "module.exports = {"
    if [ "${DOCS_SSO:-0}" = 1 ] && [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] && [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]]; then
        echo "    enabled: true,"
        echo "    enforced: $([ "${DOCS_SSO_ENFORCED:-1}" = 1 ] && echo true || echo false),   // true = neue Konten nur über GhostID (ghostnode docs sso nur|offen)"
        echo "    cpPassword: true,        // eigenes CryptPad-Passwort: daraus entstehen die Schlüssel – nur die Person kennt es"
        echo "    forceCpPassword: true,   // Pflicht: ohne Passwort könnte, wer Server + Anmeldung kontrolliert, die Schlüssel nachbilden"
        echo "    list: [ {"
        echo "        name: 'GhostID',"
        echo "        type: 'oidc',"
        echo "        url: 'https://${DOMAIN}',"
        echo "        client_id: '$cid',"
        echo "        client_secret: '$sec',"
        echo "        id_token_alg: 'RS256',"
        echo "        username_scope: 'profile',"
        echo "        username_claim: 'name',"
        echo "        use_pkce: true,"
        echo "        use_nonce: true,"
        echo "    } ],"
    else
        echo "    enabled: false,"
        echo "    list: [],"
    fi
    echo "};"
}
docs_unit_text() {   # gehärtet wie write_unit + Hinweise aus docs/cryptpad.service (LimitNOFILE: CryptPad speichert je Dokument eine Datei)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Dokumente (CryptPad $DOCS_VERSION, $DOCS_HOST). Geheimnisse stehen nur in $DOCS_CFG/sso.js (0600), nie hier.
[Unit]
Description=GhostNode Dokumente (CryptPad $DOCS_VERSION)
After=network-online.target
Wants=network-online.target

[Service]
User=$DOCS_USER
Group=$DOCS_USER
WorkingDirectory=$DOCS_DIR
Environment=NODE_ENV=production
Environment=CRYPTPAD_CONFIG=$DOCS_CFG/config.js
Environment=CRYPTPAD_CONFIG_INFRA=$DOCS_CFG/infra.js
Environment=CRYPTPAD_SSO_CONFIG=$DOCS_CFG/sso.js
ExecStart=/usr/bin/node $DOCS_DIR/server.js
Restart=always
RestartSec=5
LimitNOFILE=1000000
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$DOCS_DATA
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectKernelTunables=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
LockPersonality=true
RemoveIPC=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
CapabilityBoundingSet=
AmbientCapabilities=
SystemCallArchitectures=native
SystemCallFilter=@system-service
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
EOF
}
docs_body_mb() { local m=$((DOCS_UPLOAD_MB + 20)); [ "$m" -lt 150 ] && m=150; echo "$m"; }   # Beispiel von CryptPad: 150m
# nginx: eigene Fassung nach docs/example.nginx.conf (CryptPad 2026.10.2) – beide Namen in einem server-Block mit einem Zertifikat, alles an den
# http-Knoten (Websocket auf demselben Port). Content-Security-Policy, X-Content-Type-Options, Referrer-Policy und Cross-Origin-* setzt
# CryptPad selbst – je nach Name verschieden (Haupt- vs. Sandbox-Adresse) –, nginx überschreibt sie nicht und ergänzt nur HSTS.
docs_nginx_conf() {   # docs_nginx_conf TLS(0|1) – ohne Zertifikat nur ACME + 503 (keine Anmeldung über http)
    local tls=$1 cert=$DOCS_LE_LIVE/$DOCS_HOST v6=""
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – GhostPad (CryptPad) $DOCS_HOST + $DOCS_SANDBOX (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $DOCS_HOST $DOCS_SANDBOX;"
    echo "    access_log off;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "$tls" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Dokumente: HTTPS-Zertifikat fehlt noch (ghostnode docs install).\"; }"; fi
    echo "}"
    [ "$tls" = 1 ] || return 0
    if [ -n "${DOCS_ALT_HOST:-}" ]; then   # Bilder in Dokumenten aus der Zeit vor dem Umzug liegen unter der alten Adresse (/blob/)
        echo "# Content-Security-Policy von CryptPad, nur in connect-src um die Bild-Adresse (/blob/) der früheren Adresse ergänzt (leer bleibt leer)"
        echo "map \$upstream_http_content_security_policy \$gn_docs_csp {"
        echo "    default \$upstream_http_content_security_policy;"
        echo "    \"~^(?<gn_a>.*connect-src )(?<gn_b>.*)\$\" \"\${gn_a}https://$DOCS_ALT_HOST/blob/ \${gn_b}\";"
        echo "}"
    fi
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $DOCS_HOST $DOCS_SANDBOX;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"; echo "    ssl_session_tickets off;"
    echo "    add_header Strict-Transport-Security \"max-age=63072000; includeSubDomains\" always;"
    echo "    access_log off;   # Ende-zu-Ende-verschlüsselter Dienst: keine Zugriffsprotokolle"
    echo "    error_log /var/log/nginx/ghostnode-docs.error.log error;"
    echo "    location / {"
    echo "        proxy_pass http://127.0.0.1:$DOCS_PORT;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header Host \$host;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        client_max_body_size $(docs_body_mb)m;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Upgrade \$http_upgrade;"
    echo "        proxy_set_header Connection upgrade;"
    echo "        proxy_read_timeout 3600s;"
    if [ -n "${DOCS_ALT_HOST:-}" ]; then   # add_header in der location ersetzt die vom server-Block → HSTS hier wiederholen
        echo "        proxy_hide_header Content-Security-Policy;"
        echo "        add_header Content-Security-Policy \$gn_docs_csp always;"
        echo "        add_header Strict-Transport-Security \"max-age=63072000; includeSubDomains\" always;"
    fi
    echo "    }"
    echo "}"
}
# ---- frühere Adressen nach einem Umzug: NUR Weiterleitung. Feste Ziele (aus der Anfrage kommen nur Pfad + Abfrage hinter dem festen Namen) → kein
# offener Redirect. 302 statt 301: ein gemerktes 301 ergäbe nach „docs umziehen zurueck“ eine Endlosschleife. Den Teil hinter „#“ behält der Browser.
# Kein HTML, kein Skript, nichts Aktives: jede Antwort trägt „default-src 'none'“; Fehler sind eine Zeile Text; /blob/ liefert nur Binärdaten.
# Pfade = Seiten und Ordner von CryptPad 2026.10.2 (www/*, dazu customize, components, api …).
DOCS_PATHS="admin api assert auth bounce calendar checkup code common components contacts contact\\.html convert cryptpad-api\\.js customize customize\\.dist datastore debug diagram doc drive extensions\\.js features\\.html file form index\\.html install integration kanban lib login logout main\\.js maintenance moderation nextcloud notifications pad poll presentation profile recovery register report secureiframe settings sheet slide ssoauth support teams todo unsafeiframe web-apps whiteboard worker"
# Belegt Collabora (GhostDocs) diese Adresse? Aus nextcloud.conf gelesen (nicht ausgeführt).
docs_office_at() { local c=${NC_CONF:-$CONF_DIR/nextcloud.conf}; [ -n "${1:-}" ] && [ "$(docs_val "$c" NC_OFFICE)" = 1 ] && [ "$(docs_val "$c" NC_OFFICE_HOST)" = "$1" ]; }
docs_alt_headers() {   # docs_alt_headers EINZUG tls|klar
    echo "$1add_header Content-Security-Policy \"default-src 'none'\" always;"
    echo "$1add_header X-Content-Type-Options nosniff always;"
    [ "$2" != tls ] || echo "$1add_header Strict-Transport-Security \"max-age=63072000; includeSubDomains\" always;"
}
docs_alt_errors() {   # Fehlerantworten ohne HTML
    local c
    for c in 403 404 405 502; do echo "    error_page $c = @gn$c;"; done
    echo "    error_page 500 503 504 = @gn502;"
    for c in 403 404 405 502; do echo "    location @gn$c { default_type text/plain; return $c \"Fehler $c\"; }"; done   # nie leer: sonst schickt nginx seine HTML-Seite
}
docs_blob_location() {   # alte Bild-Adressen: nur /blob/<2>/<hex>, nur lesen, immer Binärdaten – der Pfad geht bereinigt ($uri) an CryptPad
    echo "    location ~ \"^/blob/[0-9a-f]{2}/[0-9a-f]{32,128}\$\" {"
    echo "        limit_except GET OPTIONS { deny all; }"
    echo "        proxy_pass http://127.0.0.1:$DOCS_PORT\$uri;"
    echo "        proxy_http_version 1.1;"
    echo "        proxy_set_header Host $DOCS_HOST;"
    echo "        proxy_set_header X-Real-IP \$remote_addr;"
    echo "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;"
    echo "        proxy_intercept_errors on;"
    echo "        error_page 301 302 303 307 308 400 401 403 404 405 416 500 502 503 504 = @gn404;"
    for c in Content-Type Content-Security-Policy X-Content-Type-Options Set-Cookie Link Refresh Location; do echo "        proxy_hide_header $c;"; done
    echo "        add_header Content-Type application/octet-stream always;"
    docs_alt_headers "        " tls
    echo "    }"
}
docs_alt_root_target() {   # Ziel von „/“ der alten Hauptadresse: mit Office GhostDocs in GhostCloud, sonst GhostPad
    local c=${NC_CONF:-$CONF_DIR/nextcloud.conf} h
    h=$(docs_val "$c" NC_HOST)
    if [ "$(docs_val "$c" NC_OFFICE)" = 1 ] && docs_host_ok "$h"; then echo "https://$h/apps/files/"; else echo "https://$DOCS_HOST/"; fi
}
docs_alt_server() {   # docs_alt_server NAME ZIEL haupt|sandbox
    local n=$1 to=$2 cert=$DOCS_LE_LIVE/$DOCS_ALT_HOST v6="" re=${DOCS_PATHS// /|}
    [ -s /proc/net/if_inet6 ] && v6=1
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $n;"
    echo "    access_log off;"
    docs_alt_headers "    " klar
    docs_alt_errors
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; types { } default_type text/plain; }"
    echo "    location / { return 302 https://$n\$request_uri; }"
    echo "}"
    [ -s "$cert/fullchain.pem" ] && [ -s "$cert/privkey.pem" ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $n;"
    echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"; echo "    ssl_session_tickets off;"
    echo "    access_log off;"
    docs_alt_headers "    " tls
    docs_alt_errors
    if [ "$3" = haupt ]; then
        docs_blob_location
        echo "    location ~ \"^/($re)(/|\$)\" { return 302 https://$to\$request_uri; }"
        echo "    location = / { return 302 $(docs_alt_root_target); }"
        echo "    location / { default_type text/plain; return 404 \"Fehler 404\"; }"
    else echo "    location / { return 302 https://$to\$request_uri; }"; fi
    echo "}"
}
docs_alt_nginx_conf() {
    echo "# erzeugt von ghostnode-root.sh – frühere GhostPad-Adressen: nur Weiterleitung nach $DOCS_HOST (nicht von Hand ändern)"
    docs_alt_server "$DOCS_ALT_HOST" "$DOCS_HOST" haupt
    docs_alt_server "$DOCS_ALT_SANDBOX" "$DOCS_SANDBOX" sandbox
}
docs_alt_nginx() {   # Block für die alten Namen schreiben bzw. entfernen (ohne Umzug); bei fehlerhafter Konfiguration zurücknehmen
    local f="$DOCS_NGINX_DIR/sites-available/ghostnode-docs-alt.conf" l="$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-alt.conf" bak=''
    if [ -z "${DOCS_ALT_HOST:-}" ] || ! docs_installed; then
        [ -e "$f" ] || [ -L "$l" ] || return 0
        rm -f "$l" "$f"; nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
        return 0
    fi
    install -d -m 0755 "$DOCS_NGINX_DIR/sites-available" "$DOCS_NGINX_DIR/sites-enabled" 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    docs_alt_nginx_conf > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für die früheren Adressen fehlerhaft – zurückgenommen: $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
}
docs_alt_cert_ok() { [ -z "${DOCS_ALT_HOST:-}" ] || { [ -s "$DOCS_LE_LIVE/$DOCS_ALT_HOST/fullchain.pem" ] && [ -s "$DOCS_LE_LIVE/$DOCS_ALT_HOST/privkey.pem" ]; }; }
docs_alt_cert_warn() { docs_alt_cert_ok || warn "Frühere Adresse $DOCS_ALT_HOST ohne Zertifikat – alte Links und Bilder gehen nicht (DNS $DOCS_ALT_HOST + $DOCS_ALT_SANDBOX auf diesen Server, dann: ghostnode docs install)"; }
docs_alt_refresh() {   # docs install/update: Block für die alten Namen; fehlt ihr Zertifikat (z. B. nach einer Rückspielung), neu holen
    docs_alt_nginx
    [ -n "${DOCS_ALT_HOST:-}" ] || return 0
    if ! docs_alt_cert_ok && [ "$NO_TLS" != 1 ] && [ -n "${LE_EMAIL:-}" ] && dns_ok "$DOCS_ALT_HOST" && dns_ok "$DOCS_ALT_SANDBOX"; then
        if docs_certbot "$DOCS_ALT_HOST" "$DOCS_ALT_HOST" "$DOCS_ALT_SANDBOX"; then docs_alt_nginx; ok "Zertifikat für die frühere Adresse $DOCS_ALT_HOST geholt"; fi
    fi
    docs_alt_cert_warn
    return 0
}
docs_certbot() {   # docs_certbot CERT-NAME NAME… – genau diese Namen (auch größer/kleiner als bisher); unverändert = nichts
    local cn=$1 n a=(); shift
    for n in "$@"; do a+=(-d "$n"); done
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    : >> "$DOCS_LOG"
    certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --renew-with-new-domains --cert-name "$cn" "${a[@]}" >>"$DOCS_LOG" 2>&1
}
docs_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): verschlüsselte Daten + CryptPad-Einstellungen (ohne Protokolle)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Dokumente (CryptPad): nur verschlüsselte Daten – Inhalte kann
# auch das Backup nicht lesen. Wiederherstellen: Dienst stoppen, $DOCS_DATA aus docs-daten.tar.gz zurückspielen, ghostnode docs install.
if [ -f $DOCS_CONF ] && [ -d $DOCS_DATA ]; then
    { tar --warning=no-file-changed --exclude=$(basename "$DOCS_DATA")/data/logs -czf "\$W/docs-daten.tar.gz" -C $(dirname "$DOCS_DATA") $(basename "$DOCS_DATA"); [ \$? -le 1 ]; } \\
      && tar -czf "\$W/docs-einstellungen.tar.gz" -C $(dirname "$DOCS_CFG") $(basename "$DOCS_CFG") \\
      || { echo "Dokumente-Backup (CryptPad) fehlgeschlagen" >&2; DOCS_BACKUP_FEHLER=1; }
fi
EOF
}

# ---- Schritte der Einrichtung
docs_as() { runuser -u "$DOCS_USER" -- env HOME="$DOCS_BUILD/home" npm_config_cache="$DOCS_BUILD/npm" npm_config_update_notifier=false PATH="$PATH" "$@"; }   # Bau ohne root-Rechte
docs_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    docs_pins_ok || die "CryptPad ist nicht fest eingetragen (DOCS_* oben im Script: Version + voller Commit) – nichts installiert."
    docs_host_ok "$DOCS_HOST" || die "Ungültige Adresse für die Dokumente: $DOCS_HOST (eigene Subdomain, z. B. docs.${DOMAIN:-example.org})."
    docs_host_ok "$DOCS_SANDBOX" || die "Ungültige Sandbox-Adresse: $DOCS_SANDBOX (eigene Subdomain, z. B. docs-sandbox.${DOMAIN:-example.org})."
    [ "$DOCS_HOST" != "$DOCS_SANDBOX" ] || die "Haupt- und Sandbox-Adresse müssen verschieden sein (CryptPad trennt damit Schlüssel und Oberfläche)."
    ! docs_office_at "$DOCS_HOST" && ! docs_office_at "$DOCS_SANDBOX" || die "Auf $DOCS_HOST / $DOCS_SANDBOX läuft Collabora (GhostCloud Office) – eigene Adresse wählen (--domain=cdocs.${DOMAIN:-example.org})."
    docs_num_ok "$DOCS_QUOTA_MB" 1000000 || die "DOCS_QUOTA_MB ungültig (1–1000000 MB): $DOCS_QUOTA_MB"
    docs_num_ok "$DOCS_UPLOAD_MB" 2048 || die "DOCS_UPLOAD_MB ungültig (1–2048 MB): $DOCS_UPLOAD_MB"
    [ "$HAS_SYSTEMD" = 1 ] || die "Die Dokumente brauchen systemd."
    [ "${FRONT:-nginx}" = nginx ] || die "Die Dokumente brauchen nginx vorne (Rolle mit nginx)."
    command -v nginx >/dev/null || die "nginx fehlt – zuerst: $0 install"
    return 0
}
docs_dirs() {
    svc_user "$DOCS_USER"
    install -d -m 0755 "$(dirname "$DOCS_DIR")"
    install -d -m 0700 -o "$DOCS_USER" -g "$DOCS_USER" "$DOCS_DATA" "$DOCS_DATA/data" "$DOCS_BUILD" "$DOCS_BUILD/home" "$DOCS_BUILD/npm"
    install -d -m 0700 -o "$DOCS_USER" -g "$DOCS_USER" "$DOCS_CFG"
}
# ---- GhostNode-Look (eigene Dateien nach <cryptpad>/customize/). Quellen und Aufbau: server/docs-theme/*, Kopfkommentar oben.
docs_theme_src() { echo "${DOCS_THEME_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/docs-theme}"; }
docs_theme_content() {   # docs_theme_content CRYPTPAD-ORDNER LOOK-ORDNER DATEI → Inhalt, der nach customize/ gehört
    # Farbdateien (colortheme*.less) = CryptPads eigene Vorgabe aus customize.dist/ (feste Version) + unsere Werte dahinter – OHNE @import:
    # die Admin-Seite lädt die Farbdatei verschachtelt („?force“ in einem Selektor); dort sieht LESS 3 Variablen aus einem weiteren Import
    # nicht („variable @cp_shadow-color is undefined“). Zusammengesetzt wird nur hier auf dem Server; im Repo liegen nur unsere Werte.
    local dir=$1 src=$2 rel=$3
    case "$rel" in
        src/less2/include/colortheme.less|src/less2/include/colortheme-dark.less)
            if ! [ -s "$dir/customize.dist/$rel" ]; then cat "$src/$rel"; return 0; fi   # ohne Vorgabe (sollte nie sein): unsere Datei mit Import
            cat "$dir/customize.dist/$rel"; printf '\n// ---- GhostNode-Look (server/docs-theme/%s) – letzte Definition gewinnt\n' "$rel"
            grep -v '^@import (reference) "/customize.dist/' "$src/$rel" ;;
        application_config.js|translations/messages.js|translations/messages.de.js)   # Platzhalter @GN_SITE@ = https://<Hauptdomain> (nur gültige Namen, sonst bleibt der Platzhalter → kein Link), @GN_APPS_OFF@ = geprüfte Liste ausgeblendeter Apps (nur feste Namen, sonst bleibt der Platzhalter → nichts ausgeblendet)
            local site=@GN_SITE@ off=@GN_APPS_OFF@
            if [[ "${DOMAIN:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then site=https://$DOMAIN; fi
            [ -n "${DOCS_APPS_OFF:-}" ] && off=$(docs_apps_norm "$DOCS_APPS_OFF" 2>/dev/null || echo @GN_APPS_OFF@); [ -n "$off" ] || off=@GN_APPS_OFF@
            sed -e "s#@GN_SITE@#$site#" -e "s#@GN_APPS_OFF@#$off#" "$src/$rel" ;;
        src/less2/include/markdown.less)   # Ergänzung (Kanban-Bilder klein): Vorgabe + unser Zusatz-Mixin; ohne Vorgabe nichts schreiben
            [ -s "$dir/customize.dist/$rel" ] || return 1
            cat "$dir/customize.dist/$rel"; printf '\n// ---- GhostNode-Look (server/docs-theme/%s) – ergänzt die Mixins oben\n' "$rel"
            cat "$src/$rel" ;;
        *) cat "$src/$rel" ;;
    esac
}
docs_theme_apply() {   # docs_theme_apply CRYPTPAD-ORDNER an|aus → 0 geändert, 1 unverändert, 2 Fehler; fasst nur Dateien an, die wir selbst gelegt haben
    local dir=$1 mode=$2 c src mark rel dest d ch=1 new old
    c=$dir/customize; mark=$c/.ghostnode-theme
    old=$([ -f "$mark" ] && cat "$mark" || true)
    if [ "$mode" = an ]; then
        src=$(docs_theme_src)
        if ! [ -s "$src/src/less2/include/colortheme.less" ] || ! [ -s "$src/src/less2/include/colortheme-dark.less" ]; then warn "GhostNode-Look für CryptPad fehlt ($src) – übersprungen."; return 2; fi
        new=$(cd "$src" && find . -type f | sed 's#^\./##' | LC_ALL=C sort)
        # Ergänzungsdateien (markdown.less) nur, wenn CryptPad die Vorgabe dazu mitbringt – sonst würde eine halbe Datei die Mixins ersetzen
        [ -s "$dir/customize.dist/src/less2/include/markdown.less" ] || new=$(grep -vxF 'src/less2/include/markdown.less' <<< "$new" || true)
        while IFS= read -r rel; do
            [ -n "$rel" ] || continue
            dest=$c/$rel
            install -d -m 0755 "$(dirname "$dest")" && docs_theme_content "$dir" "$src" "$rel" > "$dest.gn-tmp" && chmod 0644 "$dest.gn-tmp" \
                || { rm -f "$dest.gn-tmp"; warn "GhostNode-Look: $rel nicht geschrieben."; return 2; }
            if [ -f "$dest" ] && cmp -s "$dest.gn-tmp" "$dest"; then rm -f "$dest.gn-tmp"; continue; fi
            mv -f "$dest.gn-tmp" "$dest" || { rm -f "$dest.gn-tmp"; return 2; }
            ch=0
        done <<< "$new"
        while IFS= read -r rel; do   # Dateien, die eine frühere Fassung des Looks gelegt hat und die es nicht mehr gibt
            [ -n "$rel" ] && ! grep -qxF -- "$rel" <<< "$new" && [ -f "$c/$rel" ] && { rm -f "$c/$rel"; ch=0; }
        done <<< "$old"
        if [ "$new" != "$old" ]; then printf '%s\n' "$new" > "$mark.gn-tmp" && chmod 644 "$mark.gn-tmp" && mv -f "$mark.gn-tmp" "$mark"; ch=0; fi
        return $ch
    fi
    [ -f "$mark" ] || return 1
    while IFS= read -r rel; do
        [ -n "$rel" ] || continue
        rm -f "$c/$rel"
        d=$(dirname "$c/$rel"); while [ "$d" != "$c" ] && [ "${#d}" -gt "${#c}" ]; do rmdir "$d" 2>/dev/null || break; d=$(dirname "$d"); done
    done <<< "$old"
    rm -f "$mark"
    return 0
}
docs_build_id() { echo "cryptpad=$DOCS_VERSION@$DOCS_COMMIT sso=$DOCS_SSO_VERSION@$DOCS_SSO_COMMIT office=${DOCS_OFFICE:-0} og=1"; }   # og=1: Vorschau-Seiten gebaut
docs_build() {   # → 0 neu gebaut + umgeschaltet, 1 unverändert, 2 Fehler (die laufende Fassung bleibt)
    local want new=$DOCS_DIR.neu head p
    want=$(docs_build_id)
    if [ -f "$DOCS_DIR/.ghostnode-build" ] && [ "$(cat "$DOCS_DIR/.ghostnode-build")" = "$want" ]; then return 1; fi
    command -v git >/dev/null || install_quiet git || { warn "git fehlt."; return 2; }
    rm -rf "$new"; install -d -m 0755 -o "$DOCS_USER" -g "$DOCS_USER" "$new"
    : >> "$DOCS_LOG"; chmod 600 "$DOCS_LOG"
    echo "== $(date '+%F %T') Bau $want" >> "$DOCS_LOG"
    if ! docs_as git clone -q --depth 1 --branch "$DOCS_VERSION" -c advice.detachedHead=false "$DOCS_REPO" "$new" >>"$DOCS_LOG" 2>&1; then
        rm -rf "$new"; warn "CryptPad $DOCS_VERSION ließ sich nicht holen (github.com erreichbar?) – Protokoll: $DOCS_LOG"; return 2; fi
    head=$(docs_as git -C "$new" rev-parse HEAD 2>/dev/null || true)
    if [ "$head" != "$DOCS_COMMIT" ]; then rm -rf "$new"; warn "CryptPad $DOCS_VERSION: Commit ${head:-?} passt NICHT zum festen Wert $DOCS_COMMIT – abgebrochen."; return 2; fi
    if ! ( cd "$new" && docs_as npm ci --omit=dev --no-audit --no-fund && docs_as npm run install:components ) >>"$DOCS_LOG" 2>&1; then
        rm -rf "$new"; warn "CryptPad: npm ci / install:components fehlgeschlagen – Protokoll: $DOCS_LOG"; return 2; fi
    docs_as mkdir -p "$new/lib/plugins"
    if ! docs_as git clone -q --depth 1 --branch "$DOCS_SSO_VERSION" -c advice.detachedHead=false "$DOCS_SSO_REPO" "$new/lib/plugins/sso" >>"$DOCS_LOG" 2>&1; then
        rm -rf "$new"; warn "SSO-Plugin $DOCS_SSO_VERSION ließ sich nicht holen – Protokoll: $DOCS_LOG"; return 2; fi
    head=$(docs_as git -C "$new/lib/plugins/sso" rev-parse HEAD 2>/dev/null || true)
    if [ "$head" != "$DOCS_SSO_COMMIT" ]; then rm -rf "$new"; warn "SSO-Plugin $DOCS_SSO_VERSION: Commit ${head:-?} passt NICHT zum festen Wert $DOCS_SSO_COMMIT – abgebrochen."; return 2; fi
    if ! ( cd "$new/lib/plugins/sso" && docs_as npm ci --omit=dev --no-audit --no-fund ) >>"$DOCS_LOG" 2>&1; then
        rm -rf "$new"; warn "SSO-Plugin: npm ci fehlgeschlagen – Protokoll: $DOCS_LOG"; return 2; fi
    if [ "${DOCS_OFFICE:-0}" = 1 ]; then   # Office-Teil (Euro-Office/ONLYOFFICE, AGPL-3.0): install-office.sh prüft jede Datei mit SHA-512
        for p in curl unzip; do command -v "$p" >/dev/null || install_quiet "$p" || true; done
        if ! ( cd "$new" && docs_as ./install-office.sh --accept-license --no-rdfind ) >>"$DOCS_LOG" 2>&1; then
            rm -rf "$new"; warn "Office-Teil (install-office.sh) fehlgeschlagen – Protokoll: $DOCS_LOG"; return 2; fi
    fi
    # Vorschau-Angaben (og:/twitter:) für Links in Messengern: CryptPads eigenes „npm run build“ schreibt die Seiten nach customize/ –
    # mit unserer Konfiguration (Adresse), eigenem Temp-Ordner (kein fester Pfad in /tmp). Fehlschlag = nur Hinweis, CryptPad läuft trotzdem.
    if [ -r "$DOCS_CFG/config.js" ]; then
        docs_as mkdir -p "$new/.gn-build-tmp"
        if ! ( cd "$new" && docs_as env TMPDIR="$new/.gn-build-tmp" CRYPTPAD_CONFIG="$DOCS_CFG/config.js" CRYPTPAD_CONFIG_INFRA="$DOCS_CFG/infra.js" npm run build ) >>"$DOCS_LOG" 2>&1; then
            warn "CryptPad: Vorschau-Seiten (npm run build) nicht erzeugt – Links zeigen keine Vorschau. Protokoll: $DOCS_LOG"; fi
        rm -rf "$new/.gn-build-tmp"
    fi
    rm -rf "$new/.git" "$new/lib/plugins/sso/.git" "$new/onlyoffice-conf/onlyoffice-builds.git"
    if [ "${DOCS_THEME:-1}" = 1 ]; then docs_theme_apply "$new" an || [ $? = 1 ] || warn "GhostNode-Look nicht eingespielt – CryptPad läuft mit der Vorgabe."; fi   # vor dem Umschalten, damit nie eine halbe Fassung läuft
    printf '%s\n' "$want" > "$new/.ghostnode-build"
    chown -R root:root "$new"; chmod -R u=rwX,go=rX "$new"
    rm -rf "$DOCS_DIR.alt"
    if [ -d "$DOCS_DIR" ]; then mv "$DOCS_DIR" "$DOCS_DIR.alt"; fi
    mv "$new" "$DOCS_DIR"
    return 0
}
docs_put() {   # docs_put DATEI (Inhalt auf stdin) → 0 geändert, 1 gleich; 0600, gehört gn-docs, atomar
    local f=$1 tmp
    tmp=$(umask 077; mktemp "$f.XXXXXX")
    cat > "$tmp"
    if [ -f "$f" ] && cmp -s "$tmp" "$f"; then rm -f "$tmp"; chmod 600 "$f"; chown "$DOCS_USER:$DOCS_USER" "$f"; return 1; fi
    chmod 600 "$tmp"; chown "$DOCS_USER:$DOCS_USER" "$tmp"; mv -f "$tmp" "$f"
    return 0
}
docs_write_cfg() {   # → 0 etwas geändert (Neustart nötig), 1 unverändert
    local ch=1
    docs_config_js | docs_put "$DOCS_CFG/config.js" && ch=0
    docs_infra_js | docs_put "$DOCS_CFG/infra.js" && ch=0
    docs_sso_js | docs_put "$DOCS_CFG/sso.js" && ch=0
    return $ch
}
docs_unit() {   # → 0 geändert, 1 gleich
    local f="$DOCS_UNIT_DIR/$DOCS_UNIT.service"
    if [ -f "$f" ] && cmp -s <(docs_unit_text) "$f"; then return 1; fi
    docs_unit_text > "$f"; chmod 644 "$f"
    systemctl daemon-reload
    return 0
}
docs_health() {   # http-Knoten antwortet? (nur 127.0.0.1)
    local c
    c=$(curl --noproxy '*' -s -o /dev/null -m 5 -w '%{http_code}' -H "Host: $DOCS_HOST" "http://127.0.0.1:$DOCS_PORT/api/config" 2>/dev/null) || c=000
    [ "${c:-000}" = 200 ]
}
docs_dns() {   # A/AAAA für beide Namen – nur wenn dieser Server primärer Nameserver der Zone ist (eigene Zonen, Block „gn-dns“); sonst Hinweis
    local h z rel best rr hint=()
    if declare -F dns_installed >/dev/null && dns_installed; then dns_load; fi
    for h in "$DOCS_HOST" "$DOCS_SANDBOX"; do
        best=""
        if [ "${DNS_ROLE:-}" = primaer ]; then
            while read -r z; do [ -n "$z" ] || continue; case "$h" in *."$z") [ "${#z}" -gt "${#best}" ] && best=$z ;; esac; done < <(dns_zones)
        fi
        if [ -z "$best" ]; then dns_ok "$h" 2>/dev/null || hint+=("$h"); continue; fi
        rel=$(dns_rel_of "$h" "$best"); rr=$(dns_rr_file "$best")
        if [ -f "$rr" ] && awk -F'\t' -v n="$rel" '$1==n && ($3=="A" || $3=="CNAME") {f=1} END{exit !f}' "$rr"; then continue; fi
        if ( dns_rr_change add "$best" "$rel" A "$DNS_IP4" ) >/dev/null 2>&1; then
            ok "DNS: $rel.$best A $DNS_IP4"
            if [ -n "${DNS_IP6:-}" ]; then ( dns_rr_change add "$best" "$rel" AAAA "$DNS_IP6" ) >/dev/null 2>&1 && ok "DNS: $rel.$best AAAA $DNS_IP6" || warn "DNS: AAAA für $h nicht angelegt – ghostnode dns eintrag add $best $rel AAAA $DNS_IP6"; fi
        else warn "DNS: Eintrag für $h nicht angelegt – von Hand: ghostnode dns eintrag add $best $rel A $DNS_IP4"; fi
    done
    if [ "${#hint[@]}" -gt 0 ]; then
        echo "  DNS beim Anbieter eintragen (dieser Server ist dafür nicht der Nameserver):"
        for h in "${hint[@]}"; do echo "   • $h  A  $(public_ip 2>/dev/null)   (oder CNAME auf ${DOMAIN:-die Hauptdomain}; Wildcard „*“ genügt auch)"; done
    fi
    return 0
}
docs_cert() {   # ein Zertifikat für beide Namen (Webroot wie Panel/Mastodon); Verlängerung lädt nginx über den vorhandenen Deploy-Hook neu
    [ -s "$DOCS_LE_LIVE/$DOCS_HOST/fullchain.pem" ] && return 0
    [ "$NO_TLS" = 1 ] && { warn "--no-tls: kein Zertifikat für $DOCS_HOST – später: ghostnode docs install"; return 0; }
    [ -n "${LE_EMAIL:-}" ] || { warn "Keine E-Mail für Let's Encrypt (setup.conf) – kein Zertifikat für $DOCS_HOST. Später: ghostnode certs, dann ghostnode docs install"; return 0; }
    if ! dns_ok "$DOCS_HOST" || ! dns_ok "$DOCS_SANDBOX"; then warn "$DOCS_HOST / $DOCS_SANDBOX zeigen (noch) nicht auf diesen Server – DNS prüfen, dann: ghostnode docs install"; return 0; fi
    command -v certbot >/dev/null || apt-get install -y -qq certbot >/dev/null
    local out; out=$(certbot certonly --webroot -w /var/www/letsencrypt --non-interactive --agree-tos -m "$LE_EMAIL" --keep-until-expiring --cert-name "$DOCS_HOST" -d "$DOCS_HOST" -d "$DOCS_SANDBOX" 2>&1) \
        || { echo "$out" | tail -6 | sed 's/^/    /'; warn "Zertifikat für $DOCS_HOST nicht erhalten – Port 80 offen, DNS richtig? Später: ghostnode docs install"; return 0; }
    ok "Zertifikat für $DOCS_HOST + $DOCS_SANDBOX (Verlängerung automatisch)"
}
docs_nginx() {   # vhost schreiben, prüfen, bei Fehler zurücknehmen (nginx läuft dann unverändert weiter)
    local f="$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" l="$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs.conf" bak='' tls=0
    [ -s "$DOCS_LE_LIVE/$DOCS_HOST/fullchain.pem" ] && [ -s "$DOCS_LE_LIVE/$DOCS_HOST/privkey.pem" ] && tls=1
    install -d -m 0755 "$DOCS_NGINX_DIR/sites-available" "$DOCS_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    [ -f "$f" ] && { bak="$f.bak"; cp -p "$f" "$bak"; }
    docs_nginx_conf "$tls" > "$f"; ln -sf "$f" "$l"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$l" "$f"; fi
        die "nginx-Konfiguration für $DOCS_HOST fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
    if [ "$tls" = 1 ]; then ok "nginx: https://$DOCS_HOST + https://$DOCS_SANDBOX → 127.0.0.1:$DOCS_PORT (HSTS)"
    else warn "nginx: $DOCS_HOST noch ohne Zertifikat – die Dokumente sind erst mit HTTPS erreichbar (DNS prüfen, dann: ghostnode docs install)"; fi
}
docs_sso() {   # „Mit GhostID anmelden“: OIDC-App „docs“ auf der Webseite (Recht docs.access); Geheimnis nur über stdout → Dateien 0600
    local was=${DOCS_SSO:-0} out="" cid="" sec="" rot=() DOCS_OIDC_CLIENT_ID DOCS_OIDC_SECRET
    DOCS_SSO=0
    if ! want web || [ ! -f "${WEB_DIR:-/nonexistent}/tools/docs-oidc.php" ]; then
        warn "Anmeldung mit GhostID bleibt aus (Webseite nicht auf diesem Server oder zu alt). CryptPad-Verwaltung → „Registrierung schließen“, sonst kann sich jede Person ein Konto anlegen."
    elif [ ! -s "$DOCS_LE_LIVE/$DOCS_HOST/fullchain.pem" ]; then
        warn "Anmeldung mit GhostID erst mit HTTPS für $DOCS_HOST."
    else
        [ -n "$(docs_val "$DOCS_ENV" DOCS_OIDC_SECRET)" ] || rot=(--rotate)
        if out=$(cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/docs-oidc.php" ensure "--url=https://$DOCS_HOST" "--office=${DOCS_OFFICE:-0}" "--quota-mb=$DOCS_QUOTA_MB" "--alt-host=${DOCS_ALT_HOST:-}" "${rot[@]}" 2>/dev/null); then
            cid=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["client_id"])' 2>/dev/null) || cid=""
            sec=$(printf '%s' "$out" | python3 -c 'import sys,json; print(json.load(sys.stdin)["secret"])' 2>/dev/null) || sec=""
        fi
        if [[ "$cid" =~ ^gnc_[0-9a-f]{24}$ ]] && { [ -z "$sec" ] || [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]]; }; then
            DOCS_OIDC_CLIENT_ID=$cid
            DOCS_OIDC_SECRET=${sec:-$(docs_val "$DOCS_ENV" DOCS_OIDC_SECRET)}
            install -d -m 0750 "$CONF_DIR"
            save_kv "$DOCS_ENV" DOCS_OIDC_CLIENT_ID DOCS_OIDC_SECRET; chmod 600 "$DOCS_ENV"; chown root:root "$DOCS_ENV" 2>/dev/null || true
            DOCS_SSO=1
            ok "„Mit GhostID anmelden“ in CryptPad (nur Konten mit Recht „docs.access“; eigenes CryptPad-Passwort Pflicht)"
        else
            warn "OIDC-App auf der Webseite nicht angelegt – Anmeldung mit GhostID bleibt aus."
        fi
    fi
    [ "$DOCS_SSO" = 0 ] && [ "$was" = 1 ] && warn "Anmeldung mit GhostID war an und ist jetzt aus – Details oben."
    return 0
}
docs_backup_hook() {
    install -d -m 0750 "$CONF_DIR/backup.d"
    docs_backup_hook_text > "$CONF_DIR/backup.d/docs.sh"; chmod 640 "$CONF_DIR/backup.d/docs.sh"
    if [ -f "$DOCS_BACKUP_BIN" ] && ! grep -q 'backup.d' "$DOCS_BACKUP_BIN"; then want cron && setup_cron; fi
    ok "tägliches Backup enthält die Dokumente (nur verschlüsselte Daten) + CryptPad-Einstellungen"
}
docs_state() {   # Stand für Admin → Server (der Agent ergänzt den Dienststatus) – ohne Geheimnisse
    install -d -m 0750 -o root -g "$APP_USER" "$(dirname "$DOCS_STATE")" 2>/dev/null || install -d -m 0750 "$(dirname "$DOCS_STATE")"
    printf '{"installed":true,"url":"https://%s","alt_host":"%s","sandbox":"https://%s","version":"%s","sso":%s,"enforced":%s,"office":%s,"quota_mb":%s,"upload_mb":%s,"admins":%s,"updated":%s}\n' \
        "$DOCS_HOST" "${DOCS_ALT_HOST:-}" "$DOCS_SANDBOX" "${DOCS_INSTALLED:-?}" "$([ "$DOCS_SSO" = 1 ] && echo true || echo false)" "$([ "$DOCS_SSO_ENFORCED" = 1 ] && echo true || echo false)" \
        "$([ "$DOCS_OFFICE" = 1 ] && echo true || echo false)" "$DOCS_QUOTA_MB" "$DOCS_UPLOAD_MB" "$(docs_admin_list | wc -l | tr -d ' ')" "$(date +%s)" > "$DOCS_STATE.tmp"
    chown root:"$APP_USER" "$DOCS_STATE.tmp" 2>/dev/null || true; chmod 640 "$DOCS_STATE.tmp"; mv "$DOCS_STATE.tmp" "$DOCS_STATE"
}
docs_code_perms() {   # customize/ (Look, Vorlagen, Vorschau-Seiten aus „npm run build“) muss für den Dienst lesbar sein → 0 korrigiert, 1 war ok
    local c=$DOCS_DIR/customize
    [ -d "$c" ] || return 1
    [ -n "$(find "$c" \( ! -user root -o ! -perm -o=r -o \( -type d ! -perm -o=x \) \) -print -quit 2>/dev/null)" ] || return 1
    chown -R root:root "$c" && chmod -R u=rwX,go=rX "$c"
    warn "Dokumente: Rechte in $c korrigiert (für den Dienst nicht lesbar – führte zu „EACCES“ und langsamem Laden)"
    return 0
}
docs_restart() {   # Dienst an + neu starten, kurz auf Antwort warten
    docs_code_perms || true
    svc enable "$DOCS_UNIT"; svc restart "$DOCS_UNIT"
    local i=0; while [ $i -lt 30 ] && ! docs_health; do sleep 2; i=$((i + 1)); done
    if docs_health; then ok "Dienst $DOCS_UNIT läuft (127.0.0.1:$DOCS_PORT)"; else warn "CryptPad antwortet noch nicht – journalctl -u $DOCS_UNIT -n 40 (erster Start kann dauern)"; fi
}

docs_install() {   # einrichten oder (wenn schon da) auf die feste Version bringen – wiederholbar
    docs_move_heal   # abgebrochener Umzug: zuerst zurückdrehen (nie fertigstellen)
    docs_load
    local fresh=0 brc=0 rc=0 p changed=0
    docs_installed || fresh=1
    local moved=0
    [ -n "${DOCS_WANT_HOST:-}" ] && [ "$DOCS_WANT_HOST" != "$DOCS_HOST" ] && moved=1
    [ -n "${DOCS_WANT_SANDBOX:-}" ] && [ "$DOCS_WANT_SANDBOX" != "$DOCS_SANDBOX" ] && moved=1
    if [ "$fresh" = 0 ] && [ "$moved" = 1 ]; then
        die "Die Dokumente laufen schon unter $DOCS_HOST / $DOCS_SANDBOX – install/update ändern die Adressen nicht. Umziehen (mit Backup und Weiterleitung): $0 docs umziehen --domain=…"
    fi
    docs_preflight
    step "Dokumente (CryptPad $DOCS_VERSION) – $DOCS_HOST + $DOCS_SANDBOX"
    if [ "$fresh" = 0 ] && [ "${DOCS_INSTALLED:-}" != "$DOCS_VERSION" ] && [ -x "$DOCS_BACKUP_BIN" ]; then
        run_backup "$DOCS_BACKUP_BIN" || brc=$?
        case $brc in
            0) ok "Backup vor dem CryptPad-Update" ;;
            3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt. Update läuft weiter." ;;
            *) printf '%s\n' "$GN_BACKUP_OUT" | sed 's/^/    /' >&2
               die "Backup fehlgeschlagen (Code $brc, Grund oben) – CryptPad-Update abgebrochen (nichts verändert)." ;;
        esac
    fi
    install_node
    for p in 0 1 2 3 4 5 6 7 8 9; do need_port $((DOCS_PORT + p)) node; done
    docs_save   # ab hier gilt die Rolle als eingerichtet (Wiederholung mit „ghostnode docs install“ setzt fort)
    docs_dirs
    docs_build || rc=$?
    case $rc in
        0) ok "CryptPad $DOCS_VERSION + SSO-Plugin $DOCS_SSO_VERSION eingespielt (Commits geprüft$([ "$DOCS_OFFICE" = 1 ] && echo ', mit Office-Teil'))"; changed=1 ;;
        1) ok "CryptPad $DOCS_VERSION ist aktuell" ;;
        *) [ -f "$DOCS_DIR/server.js" ] || die "CryptPad ließ sich nicht einspielen – Protokoll: $DOCS_LOG"
           warn "CryptPad bleibt auf der bisherigen Fassung (${DOCS_INSTALLED:-?})." ;;
    esac
    local trc=0
    docs_theme_apply "$DOCS_DIR" "$([ "$DOCS_THEME" = 1 ] && echo an || echo aus)" || trc=$?   # bei „unverändert“ (1) nichts tun; frisch gebaute Fassung hat ihn schon
    [ "$trc" = 0 ] && { changed=1; ok "GhostNode-Look $([ "$DOCS_THEME" = 1 ] && echo 'eingespielt' || echo 'entfernt')"; }
    docs_dns
    docs_nginx; docs_cert; docs_nginx
    docs_alt_refresh
    docs_sso
    docs_write_cfg && changed=1
    docs_unit && changed=1
    [ "$rc" = 0 ] && DOCS_INSTALLED=$DOCS_VERSION
    docs_save
    docs_code_perms && changed=1   # falsche Rechte (z. B. nach einem abgebrochenen Bau) → korrigieren + neu starten
    if [ "$changed" = 1 ] || ! is_active "$DOCS_UNIT"; then docs_restart; else ok "Dienst $DOCS_UNIT unverändert"; fi
    [ "$rc" = 0 ] && [ -d "$DOCS_DIR.alt" ] && docs_health && rm -rf "$DOCS_DIR.alt"
    docs_backup_hook
    docs_state
    docs_sup_sync auto || true   # Supporter-Speicher gleich mit abgleichen (Fehler stoppen die Einrichtung nie)
    if [ "$fresh" = 1 ]; then
        echo
        echo "  ${c_b}Dokumente:${c_0} https://$DOCS_HOST   (Sandbox https://$DOCS_SANDBOX)"
        echo "   1. Anmelden: https://$DOCS_HOST → „GhostNode“ → eigenes CryptPad-Passwort festlegen (nötig für die Verschlüsselung, nicht vergessen)."
        echo "   2. Eigenen Signaturschlüssel kopieren (CryptPad → Einstellungen → Konto) und Admin werden: ghostnode docs admin add '[name@$DOCS_HOST/…]'"
        echo "   3. Speicher je Konto (jetzt $DOCS_QUOTA_MB MB): ghostnode docs quota MB · Tabellen/Word/Präsentationen: ghostnode docs office an"
        echo "   4. Zugang: Webseite → Zentrale → Rollen → Recht „docs.access“ (Mitglieder haben es zu Beginn)."
    fi
}
docs_status() {
    if ! docs_installed; then echo "Dokumente: nicht eingerichtet – ghostnode docs install (optional, cdocs.<domain> + cdocs-sandbox.<domain>)"; return 0; fi
    docs_load
    echo "${c_b}GhostPad (CryptPad)${c_0}  https://$DOCS_HOST   Sandbox https://$DOCS_SANDBOX"
    ! docs_move_open || echo "  ⚠ Umzug UNTERBROCHEN – der nächste ändernde Befehl (z. B. ghostnode update oder ghostnode docs install) dreht ihn zurück"
    if [ -n "$DOCS_ALT_HOST" ]; then echo "  Früher:      $DOCS_ALT_HOST + $DOCS_ALT_SANDBOX (nur Weiterleitung; Rückweg: ghostnode docs umziehen zurueck)"
        docs_alt_cert_ok || echo "  ⚠ $DOCS_ALT_HOST ohne Zertifikat – alte Links und Bilder gehen nicht (ghostnode docs install)"
    elif [[ "$DOCS_HOST" == docs.* ]]; then echo "  Umzug:       möglich, nie von selbst – ghostnode docs umziehen (nach cdocs.${DOMAIN:-example.org}; docs. leitet danach weiter)"; fi
    echo "  Version:     ${DOCS_INSTALLED:-?} (fest: $DOCS_VERSION, SSO-Plugin $DOCS_SSO_VERSION)"
    echo "  Dienst:      $(is_active "$DOCS_UNIT" && echo läuft || echo aus) · $(docs_health && echo 'antwortet' || echo 'antwortet nicht') auf 127.0.0.1:$DOCS_PORT"
    echo "  Anmeldung:   $([ "$DOCS_SSO" = 1 ] && { [ "$DOCS_SSO_ENFORCED" = 1 ] && echo 'nur GhostID (Recht docs.access)' || echo 'GhostID + eigene CryptPad-Konten'; } || echo 'nur eigene CryptPad-Konten') · eigenes CryptPad-Passwort Pflicht"
    echo "  Office:      $([ "$DOCS_OFFICE" = 1 ] && echo an || echo 'aus (ghostnode docs office an)') · Speicher je Konto: $DOCS_QUOTA_MB MB · größte Datei: $DOCS_UPLOAD_MB MB"
    echo "  Vorgaben:    Apps ausgeblendet: ${DOCS_APPS_OFF:-keine} · Sprache: Browser-Sprache (Englisch, wenn Deutsch fehlt – CryptPad hat dafür keine Instanz-Vorgabe) · ändern: ghostnode docs einstellungen"
    echo "  Vorlagen:    https://$DOCS_HOST/customize/vorlagen/index.html $([ \"$DOCS_THEME\" = 1 ] && echo '(mit dem Look)' || echo '(nur mit Look an)')"
    echo "  Supporter:   mehr Speicher für Supporter mit eingetragenem CryptPad-Schlüssel, stündlich abgeglichen (ghostnode docs supporter status)"
    echo "  Admins:      $(docs_admin_list | wc -l | tr -d ' ') (ghostnode docs admin liste)"
    echo "  Look:        GhostNode $([ "$DOCS_THEME" = 1 ] && echo an || echo 'aus (ghostnode docs theme an)') (dunkel + hell, Standard dunkel)"
    echo "  Daten:       $DOCS_DATA ($(du -sh "$DOCS_DATA" 2>/dev/null | cut -f1 || echo ?)) – im täglichen Backup"
    [ -s "$DOCS_LE_LIVE/$DOCS_HOST/fullchain.pem" ] || echo "  ⚠ noch ohne Zertifikat – DNS prüfen, dann: ghostnode docs install"
    return 0
}
docs_check() {   # ghostnode check
    docs_load
    ! docs_move_open || warn "Dokumente: Umzug unterbrochen – ghostnode docs install dreht ihn zurück"
    docs_alt_cert_warn
    return 0
}
docs_admin_cmd() {   # ghostnode docs admin add|entfernen SCHLÜSSEL | liste
    local sub=${1:-liste} key=${2:-} tmp
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    case "$sub" in
        liste|list|'') if [ -z "$(docs_admin_list)" ]; then echo "  Noch keine CryptPad-Admins – ghostnode docs admin add '[name@$DOCS_HOST/…]'"; else docs_admin_list | sed 's/^/  /'; fi; return 0 ;;
        add|hinzufuegen)
            docs_admin_ok "$key" || die "Ungültiger Schlüssel. Form: [name@$DOCS_HOST/<44 Zeichen>] – in CryptPad unter Einstellungen → Konto („Öffentlicher Signaturschlüssel“). In einfache Anführungszeichen setzen."
            if docs_admin_list | grep -xF -- "$key" >/dev/null; then ok "Schon Admin."; return 0; fi
            install -d -m 0750 "$CONF_DIR"; ( umask 027; printf '%s\n' "$key" >> "$DOCS_ADMINS" ); chmod 640 "$DOCS_ADMINS"
            ok "CryptPad-Admin eingetragen" ;;
        entfernen|remove|del)
            docs_admin_list | grep -xF -- "$key" >/dev/null || die "Diesen Schlüssel gibt es nicht (ghostnode docs admin liste)."
            tmp=$(mktemp "$DOCS_ADMINS.XXXXXX"); docs_admin_list | grep -vxF -- "$key" > "$tmp" || true; chmod 640 "$tmp"; mv -f "$tmp" "$DOCS_ADMINS"
            ok "CryptPad-Admin entfernt" ;;
        *) die "Aufruf: ghostnode docs admin add|entfernen '[name@$DOCS_HOST/…]' | liste" ;;
    esac
    docs_write_cfg && { is_active "$DOCS_UNIT" && docs_restart; }
    docs_state
}
docs_quota_cmd() {   # ghostnode docs quota [MB] [--upload=MB]
    local mb=${1:-} a up=''
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    for a in "${ARGS[@]}"; do case "$a" in --upload=*) up=${a#--upload=} ;; esac; done
    if [ -z "$mb" ] && [ -z "$up" ]; then echo "  Speicher je Konto: $DOCS_QUOTA_MB MB · größte Datei: $DOCS_UPLOAD_MB MB   (ändern: ghostnode docs quota MB [--upload=MB])"; return 0; fi
    if [ -n "$mb" ]; then docs_num_ok "$mb" 1000000 || die "Speicher je Konto: 1–1000000 MB"; DOCS_QUOTA_MB=$mb; fi
    if [ -n "$up" ]; then docs_num_ok "$up" 2048 || die "Größte Datei: 1–2048 MB"; DOCS_UPLOAD_MB=$up; fi
    docs_save
    docs_write_cfg && { is_active "$DOCS_UNIT" && docs_restart; }
    [ -f "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf" ] && docs_nginx
    if want web && [ -f "${WEB_DIR:-/nonexistent}/tools/docs-oidc.php" ] && [ "$DOCS_SSO" = 1 ]; then docs_sso >/dev/null; fi   # Anzeige auf der Webseite
    docs_state
    ok "Speicher je Konto: $DOCS_QUOTA_MB MB · größte Datei: $DOCS_UPLOAD_MB MB (gilt für Konten ohne eigene Grenze aus der CryptPad-Verwaltung)"
}
docs_settings_cmd() {   # ghostnode docs einstellungen [speicher=MB] [apps-aus=a,b|keine] – Vorgaben der Instanz (docs.conf), streng geprüft
    local a mb='' apps='' setapps=0 norm old_q old_a
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            speicher=*) mb=${a#speicher=} ;;
            apps-aus=*) apps=${a#apps-aus=}; setapps=1 ;;
            --*) ;;
            *) die "Aufruf: ghostnode docs einstellungen [speicher=MB] [apps-aus=${DOCS_APPS_KNOWN// /,}|keine]" ;;
        esac
    done
    if [ -z "$mb" ] && [ "$setapps" = 0 ]; then
        echo "  Speicher je Konto: $DOCS_QUOTA_MB MB · ausgeblendete Apps: ${DOCS_APPS_OFF:-keine}"
        echo "  Ändern: ghostnode docs einstellungen speicher=MB apps-aus=${DOCS_APPS_KNOWN// /,}|keine   (Apps: ${DOCS_APPS_KNOWN// /, })"
        echo "  Sprache: CryptPad nimmt die Sprache des Browsers (Deutsch, wenn vorhanden); eine Vorgabe für die ganze Instanz gibt es nicht."
        return 0
    fi
    old_q=$DOCS_QUOTA_MB; old_a=$DOCS_APPS_OFF
    if [ -n "$mb" ]; then docs_num_ok "$mb" 1000000 || die "Speicher je Konto: 1–1000000 MB"; fi
    if [ "$setapps" = 1 ]; then norm=$(docs_apps_norm "$apps") || die "Apps ausblenden: nur ${DOCS_APPS_KNOWN// /, } (mit Komma getrennt) oder „keine“"; fi
    [ -n "$mb" ] && DOCS_QUOTA_MB=$mb
    [ "$setapps" = 1 ] && DOCS_APPS_OFF=$norm
    docs_save
    if [ "$DOCS_QUOTA_MB" != "$old_q" ]; then docs_write_cfg && { is_active "$DOCS_UNIT" && docs_restart; }; fi
    if [ "$DOCS_APPS_OFF" != "$old_a" ] && [ "$DOCS_THEME" = 1 ] && [ -d "$DOCS_DIR" ]; then
        docs_theme_apply "$DOCS_DIR" an || [ $? = 1 ] || die "GhostNode-Look nicht eingespielt – Apps-Liste nicht umgesetzt."
        echo "  Hinweis: Browser merken sich die Einstellungen – einmal hart neu laden (Strg+F5)."
    elif [ "$DOCS_APPS_OFF" != "$old_a" ]; then warn "Ausgeblendete Apps wirken nur mit dem GhostNode-Look (ghostnode docs theme an)."; fi
    if want web && [ -f "${WEB_DIR:-/nonexistent}/tools/docs-oidc.php" ] && [ "$DOCS_SSO" = 1 ]; then docs_sso >/dev/null; fi
    docs_state
    ok "Speicher je Konto: $DOCS_QUOTA_MB MB · ausgeblendete Apps: ${DOCS_APPS_OFF:-keine}"
}
docs_office_cmd() {   # ghostnode docs office an|aus|status – Office-Teil (Euro-Office auf Basis von ONLYOFFICE, AGPL-3.0) nur nach Zustimmung zur Lizenz
    local a
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    case "${1:-status}" in
        status) echo "  Office-Teil (Tabellen, Word, Präsentationen): $([ "$DOCS_OFFICE" = 1 ] && echo an || echo aus)"; return 0 ;;
        an|on)
            [ "$DOCS_OFFICE" = 1 ] && { ok "Office-Teil ist schon an."; return 0; }
            if [[ " ${ARGS[*]} " != *" --lizenz-ok "* ]]; then
                [ -t 0 ] || die "Lizenz bestätigen: im Terminal ausführen oder --lizenz-ok angeben."
                echo "  Der Office-Teil kommt aus Euro-Office und ONLYOFFICE (AGPL-3.0) und wird von CryptPads install-office.sh mit SHA-512 geprüft geladen."
                echo "  Lizenzen: https://github.com/Euro-Office/web-apps/blob/main/LICENSE.txt · https://github.com/ONLYOFFICE/web-apps/blob/master/LICENSE"
                read -r -p "  Lizenzen gelesen und einverstanden? Tippe ja: " a; [ "$a" = ja ] || die "Abgebrochen – Office bleibt aus."
            fi
            DOCS_OFFICE=1 ;;
        aus|off) DOCS_OFFICE=0 ;;
        *) die "Aufruf: ghostnode docs office an|aus|status" ;;
    esac
    docs_save
    docs_install
}
docs_theme_cmd() {   # ghostnode docs theme [an|aus|status]
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    case "${1:-status}" in
        status|"") echo "  GhostNode-Look für CryptPad: $([ "$DOCS_THEME" = 1 ] && echo an || echo aus) (Dateien in $DOCS_DIR/customize/, Liste: .ghostnode-theme)"; return 0 ;;
        an|aus) DOCS_THEME=$([ "$1" = an ] && echo 1 || echo 0) ;;
        *) die "Aufruf: ghostnode docs theme [an|aus|status]" ;;
    esac
    docs_save
    local rc=0
    [ -d "$DOCS_DIR" ] || die "CryptPad ist noch nicht gebaut – ghostnode docs install"
    docs_theme_apply "$DOCS_DIR" "$1" || rc=$?
    case $rc in
        0) is_active "$DOCS_UNIT" && docs_restart; ok "GhostNode-Look $([ "$DOCS_THEME" = 1 ] && echo 'an' || echo 'aus – CryptPad zeigt die Vorgabe')"
           echo "  Hinweis: Browser merken sich das übersetzte Design – einmal hart neu laden (Strg+F5) oder in CryptPad Admin → Allgemein „HTTP-Cache leeren“." ;;
        1) ok "GhostNode-Look war schon $([ "$DOCS_THEME" = 1 ] && echo an || echo aus)" ;;
        *) return 1 ;;
    esac
    docs_state
}
docs_sso_cmd() {   # ghostnode docs sso nur|offen|status
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    case "${1:-status}" in
        status) echo "  Anmeldung: $([ "$DOCS_SSO" = 1 ] && { [ "$DOCS_SSO_ENFORCED" = 1 ] && echo 'nur GhostID' || echo 'GhostID + eigene CryptPad-Konten'; } || echo 'GhostID aus')"; return 0 ;;
        nur|only) DOCS_SSO_ENFORCED=1 ;;
        offen|open) DOCS_SSO_ENFORCED=0 ;;
        *) die "Aufruf: ghostnode docs sso nur|offen|status" ;;
    esac
    docs_save
    docs_write_cfg && { is_active "$DOCS_UNIT" && docs_restart; }
    docs_state
    ok "Anmeldung: $([ "$DOCS_SSO_ENFORCED" = 1 ] && echo 'neue Konten nur über GhostID' || echo 'auch eigene CryptPad-Konten erlaubt')"
}
# ---- Supporter-Speicher (Rolle „Supporter“ auf der Webseite → mehr Speicher in CryptPad) – ghostnode docs supporter [status|sync|auto]
# Wie es in CryptPad ankommt (cryptpad-server 1.0.8 = CryptPad 2026.10.2, build/core.js gelesen, nichts übernommen): Einzelregeln je Konto sind
# „Decrees“ in $DOCS_DATA/data/decrees/decree.ndjson (eine JSON-Zeile je Befehl: ["SET_QUOTA",[<Schlüssel>,{limit,plan,note}],<wer>,<Zeit>] bzw.
# ["RM_QUOTA",[<Schlüssel>],…]), die CryptPad beim Start der Reihe nach einliest – die letzte Zeile je Schlüssel gilt. Die Besitzerin setzt ihre Regeln
# in der CryptPad-Verwaltung (Admin-Seite → Speicher) – dort entstehen genau solche Zeilen. Der Eintrag „customLimits“ der config.js wird von dieser
# Version NICHT mehr gelesen (Env.customLimits startet leer und füllt sich nur aus Decrees) – darum schreiben wir Decrees, keine config.js-Zeilen.
# Vorrang: Einzelregeln der Besitzerin gewinnen immer. Wir erkennen UNSERE Regeln an plan="supporter" + note="GhostNode-Supporter"; hat ein Schlüssel
# eine andere (fremde) wirksame Regel, schreiben wir nichts für ihn und entfernen nie etwas Fremdes. Entfällt ein Supporter, setzen wir nur dann
# RM_QUOTA, wenn die wirksame Regel noch unsere ist. Änderungen werden nur angehängt (nie umgeschrieben); CryptPad liest sie beim nächsten Start,
# darum wird der Dienst nur bei einer Änderung neu gestartet. Der Soll-Stand kommt von der Webseite (tools/docs-quota.php export).
DOCS_DECREE_FILE=${DOCS_DECREE_FILE:-$DOCS_DATA/data/decrees/decree.ndjson}
DOCS_SUP_STATE=${DOCS_SUP_STATE:-$CONF_DIR/docs-supporter.json}   # 0600 root: letzte gültige Liste + Zähler + letzter Fehler
DOCS_SUP_LOCK=${DOCS_SUP_LOCK:-/run/ghostnode-docs-supporter.lock}
DOCS_SUP_LOG=${DOCS_SUP_LOG:-/var/log/ghostnode-docs-supporter.log}
DOCS_SUP_MAX_IN=${DOCS_SUP_MAX_IN:-4000000}                       # Obergrenze für die Antwort der Webseite (Zeichen)
DOCS_SUP_MAX_LINES=${DOCS_SUP_MAX_LINES:-20000}                   # mehr Änderungen auf einmal sind verdächtig → nichts schreiben
# Python-Helfer (streng: was nicht passt, wird verworfen – nie halb übernommen; ohne einfache Anführungszeichen, steht in '…').
#   plan             stdin = Antwort der Webseite → {"want": {Schlüssel: MB}, "supporters": N, "with_key": N, "skipped": N}
#   diff DECR WANT NOW  Decree-Datei einlesen (wie CryptPad) → {"lines": [...], "set": N, "update": N, "rm": N, "keep": N, "foreign": [Schlüssel]}
#   state PLAN DIFF NOW | err STATE MSG NOW | show STATE | get JSON KEY
DOCS_QPY='import sys, json, re
PLAN = "supporter"; NOTE = "GhostNode-Supporter"; MAXMB = 1000000
KEYRE = re.compile(r"^[A-Za-z0-9+/]{43}=$")
def load(s):
    d = json.loads(s); assert isinstance(d, dict); return d
def out(d): print(json.dumps(d, sort_keys=True, separators=(",", ":"), ensure_ascii=True))
def isint(x): return type(x) is int
def keyok(k):
    import base64
    if not (isinstance(k, str) and KEYRE.match(k)): return False
    try: return base64.b64encode(base64.b64decode(k, validate=True)).decode() == k and len(base64.b64decode(k)) == 32
    except Exception: return False
def canon(x):
    if not isinstance(x, str): return None
    if len(x) == 44: return x.replace("-", "/")
    if not re.match(r"^\[.*?@.*\]$", x, re.S): return None
    t = x[1:-1]; m = re.search(r"/([a-zA-Z0-9+-]{43}=)$", t)
    if not m: return None
    t = t[:m.start()]
    if t.rfind("@") < 1: return None
    return m.group(1).replace("-", "/")
def validlimit(o):
    if not isinstance(o, dict): return False
    if type(o.get("limit")) not in (int, float) or not isinstance(o.get("plan"), str) or not isinstance(o.get("note"), str): return False
    if "users" in o and not isinstance(o["users"], list): return False
    return all(k in ("limit", "plan", "note", "users", "origin") for k in o)
def ours(o): return o.get("plan") == PLAN and o.get("note") == NOTE
cmd = sys.argv[1]; a = [open(x[1:], encoding="utf-8").read() if x.startswith("@") else x for x in sys.argv[2:]]
if cmd == "plan":
    d = load(sys.stdin.read())
    assert d.get("v") == 1 and d.get("ok") is True and isinstance(d.get("entries"), list) and len(d["entries"]) <= 200000
    want = {}; skipped = 0
    for e in d["entries"]:
        if not isinstance(e, dict): skipped += 1; continue
        k = e.get("key"); mb = e.get("limit_mb")
        if not keyok(k) or not isint(mb) or not (1 <= mb <= MAXMB) or e.get("plan") != PLAN or e.get("note") != NOTE or k in want: skipped += 1; continue
        want[k] = mb
    sup = d.get("supporters"); wk = d.get("with_key")
    out({"want": want, "supporters": sup if isint(sup) and 0 <= sup <= 10000000 else len(want), "with_key": len(want), "skipped": skipped})
elif cmd == "diff":
    want = load(a[1])["want"]; now = int(a[2]); eff = {}
    try: raw = open(a[0], encoding="utf-8").read().split("\n")
    except FileNotFoundError: raw = []
    for ln in raw:
        if not ln.strip(): continue
        try: line = json.loads(ln)
        except Exception: continue
        if not isinstance(line, list) or len(line) < 2 or not isinstance(line[1], list): continue
        if line[0] == "SET_QUOTA" and len(line[1]) == 2:
            k = canon(line[1][0])
            if k and validlimit(line[1][1]): eff[k] = line[1][1]
        elif line[0] == "RM_QUOTA" and len(line[1]) == 1:
            k = canon(line[1][0])
            if k: eff.pop(k, None)
    lines = []; n = {"set": 0, "update": 0, "rm": 0, "keep": 0}; foreign = []
    for k in sorted(want):
        b = want[k] * 1048576; cur = eff.get(k)
        if cur is None: lines.append(json.dumps(["SET_QUOTA", [k, {"limit": b, "plan": PLAN, "note": NOTE}], "ghostnode-root", now], separators=(",", ":"))); n["set"] += 1
        elif ours(cur):
            if cur["limit"] == b: n["keep"] += 1
            else: lines.append(json.dumps(["SET_QUOTA", [k, {"limit": b, "plan": PLAN, "note": NOTE}], "ghostnode-root", now], separators=(",", ":"))); n["update"] += 1
        else: foreign.append(k)
    for k in sorted(eff):
        if ours(eff[k]) and k not in want: lines.append(json.dumps(["RM_QUOTA", [k], "ghostnode-root", now], separators=(",", ":"))); n["rm"] += 1
    n["lines"] = lines; n["foreign"] = foreign; out(n)
elif cmd == "state":
    p = load(a[0]); d = load(a[1])
    out({"at": int(a[2]), "want": p["want"], "supporters": p["supporters"], "with_key": p["with_key"], "skipped": p["skipped"], "set": d["set"] + d["update"], "rm": d["rm"], "keep": d["keep"], "foreign": len(d["foreign"]), "error": ""})
elif cmd == "err":
    try: s = load(a[0])
    except Exception: s = {}
    s["error"] = a[1][:200]; s["error_at"] = int(a[2]); out(s)
elif cmd == "show":
    s = load(a[0]); print(json.dumps(s, sort_keys=True))
elif cmd == "get":
    v = load(a[0]).get(a[1], "")
    print(json.dumps(v) if isinstance(v, (dict, list)) else v)
else: sys.exit(2)'
docs_qpy() { python3 -I -c "$DOCS_QPY" "$@" 2>/dev/null; }
docs_sup_log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$DOCS_SUP_LOG" 2>/dev/null || true; }
docs_sup_web_ok() { want web && [ -f "${WEB_DIR:-/nonexistent}/tools/docs-quota.php" ]; }
docs_sup_state_put() { ( umask 077; printf '%s\n' "$1" > "$DOCS_SUP_STATE.tmp" ); chmod 600 "$DOCS_SUP_STATE.tmp"; chown root:root "$DOCS_SUP_STATE.tmp" 2>/dev/null || true; mv -f "$DOCS_SUP_STATE.tmp" "$DOCS_SUP_STATE"; }
docs_sup_fail() {   # docs_sup_fail MELDUNG [auto] → Fehler merken (letzte gültige Liste bleibt im Zustand), 1
    local cur='{}'; [ -s "$DOCS_SUP_STATE" ] && cur=$(cat "$DOCS_SUP_STATE")
    docs_qpy err "$cur" "$1" "$(date +%s)" > "$DOCS_SUP_STATE.neu" && [ -s "$DOCS_SUP_STATE.neu" ] && docs_sup_state_put "$(cat "$DOCS_SUP_STATE.neu")"
    rm -f "$DOCS_SUP_STATE.neu"
    docs_sup_log "FEHLER $1"
    [ "${2:-}" = auto ] || warn "Supporter-Speicher: $1 – nichts geändert."
    return 1
}
docs_sup_sync() {   # docs_sup_sync [auto|full] → 0 abgeglichen/nichts zu tun, 1 Fehler (CryptPad unverändert, letzte gültige Liste bleibt)
    local mode=${1:-full} tmp exp now nl added=0 ch=0 f stopped=0
    docs_installed || return 0
    if docs_move_open; then docs_sup_log "übersprungen: Umzug läuft oder wurde unterbrochen"; [ "$mode" = auto ] || warn "Umzug läuft oder wurde unterbrochen – Abgleich übersprungen."; return 0; fi
    docs_load
    if ! docs_sup_web_ok; then [ "$mode" = auto ] || warn "Supporter-Speicher: Webseite nicht auf diesem Server – übersprungen."; return 0; fi
    exec 5>"$DOCS_SUP_LOCK" 2>/dev/null || exec 5>"$CONF_DIR/.docs-supporter.lock"
    flock -n 5 || { [ "$mode" = auto ] || ok "Abgleich des Supporter-Speichers läuft schon."; return 0; }
    tmp=$(mktemp -d) || return 1; chmod 700 "$tmp"
    exp=$( (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/docs-quota.php" export) 2>/dev/null ) || { rm -rf "$tmp"; docs_sup_fail "Webseite nicht erreichbar" "$mode"; return 1; }
    if [ "${#exp}" -gt "$DOCS_SUP_MAX_IN" ]; then rm -rf "$tmp"; docs_sup_fail "Antwort der Webseite zu groß" "$mode"; return 1; fi
    if ! printf '%s' "$exp" | docs_qpy plan > "$tmp/plan" || [ ! -s "$tmp/plan" ]; then rm -rf "$tmp"; docs_sup_fail "Antwort der Webseite ungültig" "$mode"; return 1; fi
    now=$(date +%s)
    if ! docs_qpy diff "$DOCS_DECREE_FILE" "@$tmp/plan" "${now}000" > "$tmp/diff" || [ ! -s "$tmp/diff" ]; then rm -rf "$tmp"; docs_sup_fail "Regeln von CryptPad nicht lesbar" "$mode"; return 1; fi
    docs_qpy get "@$tmp/diff" lines > "$tmp/lines" || { rm -rf "$tmp"; docs_sup_fail "Regeln von CryptPad nicht lesbar" "$mode"; return 1; }
    nl=$(python3 -I -c 'import sys, json; print(len(json.load(open(sys.argv[1]))))' "$tmp/lines" 2>/dev/null) || nl=-1
    if ! [[ "$nl" =~ ^[0-9]+$ ]] || [ "$nl" -gt "$DOCS_SUP_MAX_LINES" ]; then rm -rf "$tmp"; docs_sup_fail "zu viele Änderungen auf einmal ($nl) – nichts geschrieben" "$mode"; return 1; fi
    if [ "$nl" -gt 0 ] && is_active "$DOCS_UNIT"; then
        # Nie schreiben, während CryptPad selbst Regeln anhängen kann (Admin-Seite): Dienst kurz stoppen, Stand NEU lesen, dann schreiben
        svc stop "$DOCS_UNIT" 2>/dev/null || true; stopped=1
        if ! docs_qpy diff "$DOCS_DECREE_FILE" "@$tmp/plan" "${now}000" > "$tmp/diff" || [ ! -s "$tmp/diff" ] \
           || ! docs_qpy get "@$tmp/diff" lines > "$tmp/lines"; then
            docs_restart; rm -rf "$tmp"; docs_sup_fail "Regeln von CryptPad nicht lesbar" "$mode"; return 1; fi
        nl=$(python3 -I -c 'import sys, json; print(len(json.load(open(sys.argv[1]))))' "$tmp/lines" 2>/dev/null) || nl=-1
        if ! [[ "$nl" =~ ^[0-9]+$ ]] || [ "$nl" -gt "$DOCS_SUP_MAX_LINES" ]; then docs_restart; rm -rf "$tmp"; docs_sup_fail "zu viele Änderungen auf einmal ($nl) – nichts geschrieben" "$mode"; return 1; fi
    fi
    if [ "$nl" -gt 0 ]; then
        python3 -I -c 'import sys, json
for l in json.load(open(sys.argv[1])): print(l)' "$tmp/lines" > "$tmp/append" 2>/dev/null || { rm -rf "$tmp"; docs_sup_fail "Regeln nicht schreibbar" "$mode"; return 1; }
        if [ ! -d "$(dirname "$DOCS_DECREE_FILE")" ]; then install -d -m 0700 -o "$DOCS_USER" -g "$DOCS_USER" "$(dirname "$DOCS_DECREE_FILE")" || { rm -rf "$tmp"; docs_sup_fail "Ordner für CryptPad-Regeln fehlt" "$mode"; return 1; }; fi
        if [ ! -f "$DOCS_DECREE_FILE" ]; then ( umask 077; : > "$DOCS_DECREE_FILE" ); chmod 600 "$DOCS_DECREE_FILE"; chown "$DOCS_USER:$DOCS_USER" "$DOCS_DECREE_FILE" 2>/dev/null || true; fi
        # eine Zeile endet immer mit Zeilenumbruch (sonst klebt unsere erste Zeile an eine unvollständige letzte)
        if [ -s "$DOCS_DECREE_FILE" ] && [ -n "$(tail -c 1 "$DOCS_DECREE_FILE" 2>/dev/null)" ]; then printf '\n' >> "$DOCS_DECREE_FILE"; fi
        cat "$tmp/append" >> "$DOCS_DECREE_FILE" || { rm -rf "$tmp"; docs_sup_fail "Regeln nicht schreibbar" "$mode"; return 1; }
        added=$nl; ch=1
    fi
    docs_qpy state "@$tmp/plan" "@$tmp/diff" "$now" > "$tmp/state" && [ -s "$tmp/state" ] && docs_sup_state_put "$(cat "$tmp/state")"
    f=$(docs_qpy get "@$tmp/diff" foreign)
    docs_sup_log "OK Supporter $(docs_qpy get "@$tmp/plan" with_key)/$(docs_qpy get "@$tmp/plan" supporters) mit Schlüssel · neu $(docs_qpy get "@$tmp/diff" set) · geändert $(docs_qpy get "@$tmp/diff" update) · entfernt $(docs_qpy get "@$tmp/diff" rm) · unverändert $(docs_qpy get "@$tmp/diff" keep) · eigene Regel der Besitzerin (nicht angefasst) $(python3 -I -c 'import sys, json; print(len(json.loads(sys.argv[1])))' "${f:-[]}" 2>/dev/null || echo ?)"
    if [ "$ch" = 1 ]; then
        ok "Supporter-Speicher: $added Änderung(en) in die CryptPad-Regeln geschrieben"
        if [ "${stopped:-0}" = 1 ] || is_active "$DOCS_UNIT"; then docs_restart; else ok "Dienst läuft nicht – CryptPad liest die Regeln beim nächsten Start."; fi
    elif [ "${stopped:-0}" = 1 ]; then docs_restart   # nach dem Stopp doch nichts zu tun → wieder starten
    elif [ "$mode" != auto ]; then ok "Supporter-Speicher: nichts zu ändern"; fi
    rm -rf "$tmp"
    return 0
}
docs_supporter_cmd() {   # ghostnode docs supporter [status|sync|auto]
    docs_installed || die "Dokumente nicht eingerichtet – zuerst: ghostnode docs install"
    docs_load
    case "${1:-status}" in
        sync|abgleich) docs_sup_sync full ;;
        auto) docs_sup_sync auto ;;
        status)
            local st='{}' at err
            [ -s "$DOCS_SUP_STATE" ] && st=$(cat "$DOCS_SUP_STATE")
            docs_qpy get "$st" at >/dev/null || st='{}'
            at=$(docs_qpy get "$st" at); err=$(docs_qpy get "$st" error)
            echo "Supporter-Speicher (Rolle „Supporter“ auf der Webseite → mehr Speicher in CryptPad) – Größe einstellen: Webseite → Admin → Server → 📝 Dokumente"
            if [[ "$at" =~ ^[0-9]+$ ]]; then
                echo "  Letzter Abgleich: $(date -d "@$at" '+%d.%m.%Y %H:%M' 2>/dev/null || echo "$at") · Supporter mit Schlüssel: $(docs_qpy get "$st" with_key) von $(docs_qpy get "$st" supporters) · ungültig verworfen: $(docs_qpy get "$st" skipped)"
                echo "  Zuletzt geschrieben: $(docs_qpy get "$st" set) neu/geändert, $(docs_qpy get "$st" rm) entfernt · Schlüssel mit eigener Regel der Besitzerin (nicht angefasst): $(docs_qpy get "$st" foreign)"
            else echo "  Noch kein Abgleich – jetzt: ghostnode docs supporter sync"; fi
            [ -n "$err" ] && echo "  ⚠ Letzter Fehler: $err (die zuletzt gültige Liste bleibt in CryptPad)"
            echo "  Regeln: $DOCS_DECREE_FILE (Zeilen mit plan „supporter“ sind unsere; alles andere gehört der CryptPad-Verwaltung und gewinnt immer)"
            echo "  Standard-Speicher je Konto: $DOCS_QUOTA_MB MB (ändern: ghostnode docs quota MB)"
            [ -f "$DOCS_SUP_LOG" ] && { echo "  Letzte Einträge ($DOCS_SUP_LOG):"; tail -n 6 "$DOCS_SUP_LOG" | sed 's/^/    /'; }
            return 0 ;;
        *) die "Aufruf: ghostnode docs supporter [status|sync]" ;;
    esac
}
docs_remove() {   # Dienst, Code, nginx, OIDC-App weg – Daten, Einstellungen und Schlüssel bleiben (Kopie), vorher ein Backup
    local a brc=0
    docs_installed || die "Die Dokumente sind hier nicht eingerichtet."
    docs_load
    if [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Entfernen bitte im Terminal ausführen oder --yes angeben."
        read -r -p "  GhostPad (CryptPad) abschalten und entfernen? Daten und Einstellungen bleiben. Tippe ENTFERNEN: " a; [ "$a" = ENTFERNEN ] || die "Abgebrochen."
    fi
    step "GhostPad (CryptPad) entfernen"
    if [ -x "$DOCS_BACKUP_BIN" ]; then
        run_backup "$DOCS_BACKUP_BIN" || brc=$?
        if [ "$brc" = 0 ] || [ "$brc" = 3 ]; then ok "Backup vorher (/var/backups/ghostnode)"; else warn "Backup fehlgeschlagen – weiter, Daten bleiben ohnehin."; fi
    fi
    systemctl disable --now "$DOCS_UNIT" >/dev/null 2>&1 || true
    rm -f "$DOCS_UNIT_DIR/$DOCS_UNIT.service"; systemctl daemon-reload 2>/dev/null || true
    rm -f "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs.conf" "$DOCS_NGINX_DIR/sites-available/ghostnode-docs.conf"
    rm -f "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-alt.conf" "$DOCS_NGINX_DIR/sites-available/ghostnode-docs-alt.conf"
    nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }
    if want web && [ -f "${WEB_DIR:-/nonexistent}/tools/docs-oidc.php" ]; then (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/docs-oidc.php" remove >/dev/null 2>&1) && ok "OIDC-App auf der Webseite entfernt (Anmeldungen widerrufen)"; fi
    [ "$(basename "$DOCS_DIR")" = cryptpad ] || die "Ordner unklar ($DOCS_DIR) – Code nicht gelöscht."
    rm -rf "${DOCS_DIR:?}" "$DOCS_DIR.neu" "$DOCS_DIR.alt"
    rm -f "$DOCS_STATE" "$CONF_DIR/backup.d/docs.sh"
    mv -f "$DOCS_CONF" "$DOCS_CONF.entfernt"
    ok "Entfernt. Behalten: Daten $DOCS_DATA, Einstellungen $DOCS_CFG, Zugang $DOCS_ENV, Admins $DOCS_ADMINS, Zertifikat $DOCS_HOST."
    echo "  Wieder einschalten: ghostnode docs install (nutzt Daten und Einstellungen weiter)."
}
# ---- Umzug auf andere Adressen („ghostnode docs umziehen [zurueck]“) – nur auf ausdrücklichen Befehl. Reihenfolge: Plan → DNS → Backup → Zertifikat
# (bis hier ist nichts umgestellt) → umschalten (config.js, SSO, nginx, State, Webseite) → prüfen; jeder Fehler und ein Abbruch drehen alles zurück.
# Was am Namen hängt und was nicht: Konten-Blöcke und Schlüssel entstehen aus Passwort + Zufallswert, nie aus der Adresse; Admin-Schlüssel wertet
# CryptPad ohne den Namen aus (common-signing-keys.js, canonicalize). Die Anmeldung im Browser ist je Adresse gespeichert → einmal neu anmelden.
DOCS_MOVE_DIR=${DOCS_MOVE_DIR:-$CONF_DIR/docs-umzug}   # 0700: Stand vor dem Umschalten; gibt es ihn noch, brach ein Umzug ab
DOCS_MOVE_LOCK=${DOCS_MOVE_LOCK:-/run/ghostnode-docs-umzug.lock}
docs_move_files() {   # „Kurzname Pfad“ je Zeile: alles, was das Umschalten ändert
    local n=$DOCS_NGINX_DIR/sites-available
    printf '%s %s\n' conf "$DOCS_CONF" env "$DOCS_ENV" config "$DOCS_CFG/config.js" infra "$DOCS_CFG/infra.js" sso "$DOCS_CFG/sso.js" \
        unit "$DOCS_UNIT_DIR/$DOCS_UNIT.service" state "$DOCS_STATE" vhost "$n/ghostnode-docs.conf" vhostalt "$n/ghostnode-docs-alt.conf"
}
docs_move_open() { [ -f "$DOCS_MOVE_DIR/offen" ]; }
# Sperre: solange ein Umzug läuft, fasst kein anderer Lauf (auch nicht der stündliche Agent) seinen Stand an
docs_move_lock() { exec 6>"$DOCS_MOVE_LOCK" || return 1; flock -n 6; }
docs_move_unlock() { exec 6>&-; }
docs_move_snapshot() {   # erst alle Kopien auf die Platte (sync), DANN die Marke „offen“
    local k f
    rm -rf "${DOCS_MOVE_DIR:?}"; ( umask 077; mkdir -p "$DOCS_MOVE_DIR" ) || return 1
    while read -r k f; do if [ -f "$f" ]; then cp -p "$f" "$DOCS_MOVE_DIR/$k" || return 1; fi; done < <(docs_move_files)
    sync || return 1
    : > "$DOCS_MOVE_DIR/offen.neu" && mv -f "$DOCS_MOVE_DIR/offen.neu" "$DOCS_MOVE_DIR/offen" && sync
}
docs_move_tmp_vhost() {   # docs_move_tmp_vhost [NAME …] – nur Port 80 für die Zertifikats-Prüfung der neuen Namen; ohne Namen: entfernen
    local f="$DOCS_NGINX_DIR/sites-available/ghostnode-docs-umzug.conf" l="$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-umzug.conf" v6=""
    if [ $# = 0 ]; then rm -f "$l" "$f"; return 0; fi
    [ -s /proc/net/if_inet6 ] && v6=1
    install -d -m 0755 "$DOCS_NGINX_DIR/sites-available" "$DOCS_NGINX_DIR/sites-enabled" /var/www/letsencrypt 2>/dev/null || true
    { echo "server {"; echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"; echo "    server_name $*;"
      echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"; echo "    location / { return 503; }"; echo "}"; } > "$f"
    ln -sf "$f" "$l"
    nginx -t >/dev/null 2>&1 || { rm -f "$l" "$f"; return 1; }
    svc reload nginx 2>/dev/null || svc restart nginx
}
docs_move_restore() {   # Stand vor dem Umschalten zurückholen (auch nach Abbruch/Neustart mitten im Umzug) – wiederholbar
    local k f
    docs_move_tmp_vhost
    docs_move_open || return 0
    warn "Umzug wird zurückgedreht …"
    while read -r k f; do
        if [ -f "$DOCS_MOVE_DIR/$k" ]; then   # über eine Nachbardatei + mv: nie eine halbe Datei
            cp -p "$DOCS_MOVE_DIR/$k" "$f.gn-zurueck" && mv -f "$f.gn-zurueck" "$f" || { warn "Nicht zurückgeholt: $f (Kopie: $DOCS_MOVE_DIR/$k)"; return 1; }
        else rm -f "$f"; fi
        case "$k" in config|infra|sso) [ -f "$f" ] && chown "$DOCS_USER:$DOCS_USER" "$f" ;; vhost|vhostalt) if [ -f "$f" ]; then ln -sf "$f" "$DOCS_NGINX_DIR/sites-enabled/${f##*/}"; else rm -f "$DOCS_NGINX_DIR/sites-enabled/${f##*/}"; fi ;; esac
    done < <(docs_move_files)
    sync || true
    docs_load
    if nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; else warn "nginx -t meldet Fehler – bitte prüfen (Kopien in $DOCS_MOVE_DIR)."; return 1; fi
    if [ "$DOCS_SSO" = 1 ]; then ( docs_sso; [ "$DOCS_SSO" = 1 ] ) >/dev/null 2>&1 || warn "Weiterleitungsadresse der Anmeldung auf der Webseite nicht zurückgesetzt – nach der Korrektur: ghostnode docs install"; fi
    systemctl daemon-reload 2>/dev/null || true
    docs_restart
    rm -f "$DOCS_MOVE_DIR/offen"; sync || true
    rm -rf "${DOCS_MOVE_DIR:?}"
    ok "Zurückgedreht: die Dokumente laufen wieder unter https://$DOCS_HOST."
}
docs_move_heal() {   # vor JEDEM ändernden Befehl: einen abgebrochenen Umzug zurückdrehen (nie fertigstellen), bevor etwas Neues geschrieben wird
    docs_move_open || [ -e "$DOCS_NGINX_DIR/sites-enabled/ghostnode-docs-umzug.conf" ] || return 0
    docs_move_lock || die "Gerade läuft ein Umzug der Dokumente – bitte danach wiederholen."
    ! docs_move_open || warn "Ein Umzug der Dokumente wurde unterbrochen – er wird zuerst zurückgedreht."
    docs_move_restore || { docs_move_unlock; die "Zurückdrehen unvollständig – Hinweise oben, Kopien in $DOCS_MOVE_DIR."; }
    docs_move_unlock
}
docs_move_quiet_output() {   # Terminal/Leitung weg (SSH getrennt)? Dann ins Protokoll schreiben, damit der Rückbau nicht an der Ausgabe scheitert
    case "${1:-}" in HUP|PIPE) ;; *) if printf '\n' 2>/dev/null; then return 0; fi ;; esac   # Schreibprobe: tote Leitung → Fehler
    : >> "$DOCS_LOG" 2>/dev/null; exec >>"$DOCS_LOG" 2>&1 || exec >/dev/null 2>&1
    echo "== $(date '+%F %T') Umzug: Ausgabe ab hier ins Protokoll (${1:-Leitung weg})"
}
docs_move_abort() {   # docs_move_abort SIGNAL – zuerst weitere Signale sperren, dann vollständig zurückbauen
    trap '' INT TERM HUP PIPE
    set +e; trap - ERR
    docs_move_quiet_output "$1"
    docs_move_restore || warn "Zurückdrehen unvollständig – Kopien in $DOCS_MOVE_DIR; ghostnode docs install wiederholt es."
    exit 130
}
docs_move_check() {   # antwortet die neue Adresse über nginx mit HTTPS (Zertifikat geprüft), und leitet die alte dorthin?
    local b c
    b=$(curl --noproxy '*' -s -m 15 --resolve "$DOCS_HOST:443:127.0.0.1" "https://$DOCS_HOST/api/config" 2>/dev/null) || { warn "https://$DOCS_HOST/api/config antwortet nicht."; return 1; }
    [[ "$b" == *"https://$DOCS_SANDBOX"* ]] || { warn "https://$DOCS_HOST/api/config nennt die neue Sandbox nicht."; return 1; }
    c=$(curl --noproxy '*' -s -o /dev/null -m 15 -w '%{http_code} %{redirect_url}' --resolve "$DOCS_ALT_HOST:443:127.0.0.1" "https://$DOCS_ALT_HOST/pad/" 2>/dev/null) || c=''
    [ "$c" = "302 https://$DOCS_HOST/pad/" ] || { warn "https://$DOCS_ALT_HOST/pad/ leitet nicht auf die neue Adresse (${c:-keine Antwort})."; return 1; }
}
docs_move_switch() {   # docs_move_switch HOST SANDBOX – läuft in einer Subshell; jeder Schritt ausdrücklich geprüft (set -e gilt dort nicht)
    local sso=$DOCS_SSO
    DOCS_ALT_HOST=$DOCS_HOST; DOCS_ALT_SANDBOX=$DOCS_SANDBOX; DOCS_HOST=$1; DOCS_SANDBOX=$2
    docs_save || return 1
    if [ "$sso" = 1 ]; then docs_sso; [ "$DOCS_SSO" = 1 ] || { warn "Anmeldung mit GhostID ließ sich nicht auf die neue Adresse umstellen."; return 1; }; fi
    docs_write_cfg || true   # 1 = unverändert
    grep -qF "https://$DOCS_HOST'" "$DOCS_CFG/infra.js" || { warn "infra.js nicht geschrieben."; return 1; }
    docs_move_tmp_vhost
    docs_nginx || return 1
    docs_alt_nginx || return 1
    docs_unit || true
    docs_restart
    docs_health || { warn "CryptPad antwortet nach dem Umschalten nicht."; return 1; }
    docs_move_check || return 1
    docs_state || return 1
}
docs_move_cmd() {   # ghostnode docs umziehen [zurueck] [--domain=cdocs.D] [--sandbox=cdocs-sandbox.D] [--yes]
    local back=0 new newsb old oldsb a h brc=0 rc=0
    case "${1:-}" in zurueck|zurück) back=1 ;; '') ;; *) die "Aufruf: ghostnode docs umziehen [zurueck] [--domain=cdocs.${DOMAIN:-example.org}] [--sandbox=…]" ;; esac
    docs_installed || die "Dokumente nicht eingerichtet – eine neue Einrichtung nimmt gleich cdocs.: ghostnode docs install"
    docs_move_heal
    docs_load
    old=$DOCS_HOST; oldsb=$DOCS_SANDBOX
    if [ "$back" = 1 ]; then
        [ -n "$DOCS_ALT_HOST" ] || die "Es gab keinen Umzug – nichts zurückzudrehen."
        new=$DOCS_ALT_HOST; newsb=$DOCS_ALT_SANDBOX
    else new=${DOCS_WANT_HOST:-cdocs.${DOMAIN:-example.org}}; newsb=${DOCS_WANT_SANDBOX:-cdocs-sandbox.${DOMAIN:-example.org}}; fi
    if [ "$new" = "$old" ] && [ "$newsb" = "$oldsb" ]; then ok "Die Dokumente laufen schon unter https://$old."; return 0; fi
    docs_preflight
    docs_host_ok "$new" && docs_host_ok "$newsb" || die "Ungültige Adresse: $new / $newsb (eigene Subdomains)."
    [ "$new" != "$newsb" ] && [ "$new" != "$oldsb" ] && [ "$newsb" != "$old" ] && [ "$new" != "$old" ] && [ "$newsb" != "$oldsb" ] || die "Beide Namen müssen sich ändern und dürfen sich nicht überschneiden: $old/$oldsb → $new/$newsb."
    if [ -n "$DOCS_ALT_HOST" ] && { [ "$new" != "$DOCS_ALT_HOST" ] || [ "$newsb" != "$DOCS_ALT_SANDBOX" ]; }; then
        die "Es gibt schon eine frühere Adresse ($DOCS_ALT_HOST). Weitergeleitet wird nur von EINER – zuerst: ghostnode docs umziehen zurueck"; fi
    for h in "$new" "$newsb"; do
        ! docs_office_at "$h" || die "Auf $h läuft Collabora (GhostDocs) – zuerst: ghostnode nextcloud office aus, dann ghostnode nextcloud office an --domain=office.${DOMAIN:-example.org}"
        [ "$h" != "$(docs_val "${NC_CONF:-$CONF_DIR/nextcloud.conf}" NC_HOST)" ] || die "$h gehört GhostCloud."
    done
    [ "$NO_TLS" != 1 ] && [ -n "${LE_EMAIL:-}" ] || die "Der Umzug braucht HTTPS (Let's Encrypt, E-Mail in setup.conf)."
    [ -x "$DOCS_BACKUP_BIN" ] || die "Kein Backup-Programm ($DOCS_BACKUP_BIN) – ohne Backup kein Umzug (ghostnode update richtet es ein)."
    is_active "$DOCS_UNIT" && docs_health || die "CryptPad läuft gerade nicht gesund – zuerst beheben (ghostnode docs status), dann umziehen."

    step "GhostPad umziehen: Plan"
    echo "  Von:  https://$old   (Sandbox $oldsb)"
    echo "  Nach: https://$new   (Sandbox $newsb)"
    for h in "$new" "$newsb"; do echo "   • DNS $h: $(dns_ok "$h" 2>/dev/null && echo 'zeigt auf diesen Server' || echo "fehlt – A $(public_ip 2>/dev/null || echo '<Server-IP>')")"; done
    echo "  Schritte: 1. DNS prüfen  2. Backup  3. Zertifikat für die neuen Namen  4. config.js, Anmeldung (SSO), nginx, Webseite umstellen  5. prüfen"
    echo "  Bei einem Fehler wird alles zurückgedreht. Daten, Konten, Dokumente und Admins bleiben."
    echo "  Danach: $old ist nur noch Weiterleitung. GhostDocs (Collabora) bleibt auf office.${DOMAIN:-example.org} (eigener DNS-Eintrag)."
    echo "  Alte Links ($old/…) leiten weiter. Mitglieder müssen sich einmal neu anmelden (GhostID + CryptPad-Passwort)."
    echo "  ⚠ Ohne Konto angelegte Dokumente merkt sich nur der Browser unter der alten Adresse – vorher anmelden bzw. Links sichern."
    if [ "$YES" != 1 ]; then
        [ -t 0 ] || die "Zum Umziehen bitte im Terminal ausführen oder --yes angeben (nichts verändert)."
        read -r -p "  Jetzt umziehen? Tippe UMZIEHEN: " a; [ "$a" = UMZIEHEN ] || die "Abgebrochen – nichts verändert."
    fi
    ( DOCS_HOST=$new; DOCS_SANDBOX=$newsb; docs_dns )   # eigener ns1: Einträge anlegen; sonst sagen, welche nötig sind
    for h in "$new" "$newsb"; do dns_ok "$h" || die "DNS: $h zeigt noch nicht auf diesen Server – nichts verändert. Eintrag setzen, ein paar Minuten warten, Befehl wiederholen."; done
    docs_backup_hook
    run_backup "$DOCS_BACKUP_BIN" || brc=$?
    case $brc in
        0) ok "Backup (Daten + Einstellungen)" ;;
        3) warn "Backup gespeichert – nur die SQLite-Kopie der Webseiten-Datenbank fehlt." ;;
        *) printf '%s\n' "${GN_BACKUP_OUT:-}" | sed 's/^/    /' >&2; die "Backup fehlgeschlagen (Code $brc) – nichts verändert." ;;
    esac
    : >> "$DOCS_LOG"; chmod 600 "$DOCS_LOG"
    docs_move_lock || die "Ein anderer Umzug läuft schon."
    # ab hier: Abbruch (auch getrennte SSH-Verbindung) räumt auf; ein fehlgeschlagener Befehl oder eine tote Ausgabe beendet das Script nicht mittendrin
    set +e
    trap - ERR
    trap 'docs_move_abort INT' INT; trap 'docs_move_abort TERM' TERM; trap 'docs_move_abort HUP' HUP; trap 'docs_move_abort PIPE' PIPE
    docs_move_tmp_vhost "$new" "$newsb" || die "nginx lehnt den Zertifikats-Block ab – nichts verändert."
    if ! docs_certbot "$new" "$new" "$newsb"; then docs_move_tmp_vhost; svc reload nginx 2>/dev/null; die "Zertifikat für $new nicht erhalten (Port 80, DNS; Protokoll: $DOCS_LOG) – nichts umgestellt."; fi
    ok "Zertifikat für $new + $newsb"
    docs_move_snapshot || { docs_move_tmp_vhost; die "Stand vor dem Umzug nicht sicherbar – nichts umgestellt."; }
    ( docs_move_switch "$new" "$newsb" ) || rc=$?
    if [ "$rc" != 0 ]; then
        trap '' INT TERM HUP PIPE
        docs_move_quiet_output "$([ "$rc" -gt 128 ] && echo PIPE || echo FEHLER)"
        docs_move_restore || die "Umzug fehlgeschlagen und Zurückdrehen unvollständig – Hinweise oben, Kopien in $DOCS_MOVE_DIR."
        die "Umzug fehlgeschlagen – alles ist wieder wie vorher (Grund oben)."
    fi
    trap '' INT TERM HUP PIPE   # umgeschaltet und geprüft: die letzten Handgriffe nicht mehr unterbrechen
    sync; rm -f "$DOCS_MOVE_DIR/offen"; sync   # erst alles Neue auf die Platte, dann die Marke weg
    rm -rf "${DOCS_MOVE_DIR:?}"
    docs_move_quiet_output
    docs_load
    docs_move_unlock
    ok "Umgezogen: https://$DOCS_HOST (Sandbox $DOCS_SANDBOX). $DOCS_ALT_HOST und $DOCS_ALT_SANDBOX leiten weiter."
    echo "  Mitglieder: einmal neu anmelden. Admins bleiben (alte Schlüssel gelten weiter)."
    if [ "$back" = 0 ] && declare -F nc_installed >/dev/null && nc_installed && [ "$(docs_val "${NC_CONF:-$CONF_DIR/nextcloud.conf}" NC_OFFICE)" != 1 ]; then
        echo "  GhostDocs (Collabora) einschalten: ghostnode nextcloud office an (office.${DOMAIN:-example.org})"
    fi
    trap - INT TERM HUP PIPE
}
cmd_docs() {   # ghostnode docs [status|install|update|remove|admin …|quota …|supporter …|einstellungen …|office …|sso …|theme …|logs]
    local pos=() a
    for a in "${ARGS[@]}"; do
        case "$a" in
            --domain=*) DOCS_WANT_HOST=${a#--domain=} ;;
            --sandbox=*) DOCS_WANT_SANDBOX=${a#--sandbox=} ;;
            -*) ;;
            *) pos+=("$a") ;;
        esac
    done
    if [ -n "${DOCS_WANT_HOST:-}" ] && [ -z "${DOCS_WANT_SANDBOX:-}" ]; then   # Vorgabe zur eigenen Adresse: (c)docs.X → (c)docs-sandbox.X, sonst sandbox.<adresse>
        case "$DOCS_WANT_HOST" in docs.*|cdocs.*) DOCS_WANT_SANDBOX=${DOCS_WANT_HOST%%.*}-sandbox.${DOCS_WANT_HOST#*.} ;; *) DOCS_WANT_SANDBOX=sandbox.$DOCS_WANT_HOST ;; esac
    fi
    case "${pos[0]:-status}:${pos[1]:-}" in   # ändernde Befehle: zuerst einen abgebrochenen Umzug zurückdrehen
        remove:*|entfernen:*|admin:add|admin:hinzufuegen|admin:entfernen|admin:remove|admin:del|quota:?*|speicher:?*|supporter:sync|supporter:abgleich|office:an|office:on|office:aus|office:off|theme:an|theme:aus|look:an|look:aus|sso:nur|sso:only|sso:offen|sso:open|anmeldung:nur|anmeldung:offen) docs_move_heal ;;
        quota:|speicher:|einstellungen:*|vorgaben:*) [[ " ${ARGS[*]} " =~ (\ --upload=|\ speicher=|\ apps-aus=) ]] && docs_move_heal ;;
    esac
    case "${pos[0]:-status}" in
        status) docs_status ;;
        install|an) docs_install ;;
        update) docs_installed || die "Nicht eingerichtet – zuerst: ghostnode docs install"; docs_install ;;
        remove|entfernen) docs_remove ;;
        umziehen|umzug) docs_move_cmd "${pos[1]:-}" ;;
        admin|admins) docs_admin_cmd "${pos[1]:-liste}" "${pos[2]:-}" ;;
        quota|speicher) docs_quota_cmd "${pos[1]:-}" ;;
        supporter) docs_supporter_cmd "${pos[1]:-status}" ;;
        einstellungen|vorgaben) docs_settings_cmd ;;
        office) docs_office_cmd "${pos[1]:-status}" ;;
        theme|look) docs_theme_cmd "${pos[1]:-status}" ;;
        sso|anmeldung) docs_sso_cmd "${pos[1]:-status}" ;;
        logs|log) docs_installed || die "Nicht eingerichtet."; journalctl -u "$DOCS_UNIT" -n 60 --no-pager 2>/dev/null | sed -E "s/(gns_)[0-9a-f]{6,}/\1•••/g" || true
            if [ -d "$DOCS_DATA/data/logs" ]; then   # CryptPads eigenes Protokoll: nur Fehler/Warnungen, Geheimnisse (lange Base64-Werte) geschwärzt
                echo "── CryptPad: Fehler und Warnungen ($DOCS_DATA/data/logs)"
                find "$DOCS_DATA/data/logs" -type f -mtime -2 -print0 2>/dev/null | xargs -0 -r cat 2>/dev/null | grep -E '^\["(ERROR|WARN)' | sort -t'"' -k4 | tail -n 30 \
                    | sed -E 's/[A-Za-z0-9+\/_-]{32,}={0,2}/•••/g' || true
            fi
            [ -f "$DOCS_LOG" ] && { echo "── $DOCS_LOG"; tail -n 30 "$DOCS_LOG"; } ;;
        *) die "Aufruf: ghostnode docs [status|install [--domain=cdocs.D] [--sandbox=cdocs-sandbox.D]|umziehen [zurueck]|update|remove|admin add|entfernen SCHLÜSSEL|admin liste|quota [MB] [--upload=MB]|supporter [status|sync]|einstellungen [speicher=MB] [apps-aus=a,b|keine]|office an|aus|sso nur|offen|theme an|aus|status|logs]" ;;
    esac
}
# <<< gn-docs
