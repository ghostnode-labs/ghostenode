# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-voice: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-voice (Voice 2.0: Ice-Authenticator; Tests lösen diesen Block heraus – tools/tests/server_root_test.sh)
kv_upsert() {   # kv_upsert DATEI pool|env VAR… – nur diese Zeilen ersetzen/anhängen (leer = entfernen); Werte über die Umgebung, nie auf der Kommandozeile
    local f=$1 fmt=$2; shift 2
    [ -f "$f" ] || return 1
    # shellcheck disable=SC2163   # Absicht: die genannten Variablen (nicht „$@“ selbst) für awk exportieren
    ( export "$@"; umask 077
      KV_NAMES="$*" KV_FMT="$fmt" awk '
        function line(n) { return ENVIRON["KV_FMT"] == "pool" ? "env[" n "] = \"" ENVIRON[n] "\"" : n "='"'"'" ENVIRON[n] "'"'"'" }
        function key(l,   m) { if (ENVIRON["KV_FMT"] == "pool") { if (match(l, /^env\[[A-Z_0-9]+\] = /)) return substr(l, 5, index(l, "]") - 5) }
                               else if (match(l, /^[A-Z_0-9]+=/)) return substr(l, 1, RLENGTH - 1)
                               return "" }
        BEGIN { n = split(ENVIRON["KV_NAMES"], names, " "); for (i = 1; i <= n; i++) want[names[i]] = 1 }
        { k = key($0); if (k in want) { if (!(k in done) && ENVIRON[k] != "") print line(k); done[k] = 1; next } print }
        END { for (i = 1; i <= n; i++) if (!(names[i] in done) && ENVIRON[names[i]] != "") print line(names[i]) }' "$f" > "$f.kvtmp" )
    if cmp -s "$f" "$f.kvtmp"; then rm -f "$f.kvtmp"; return 1; fi
    cat "$f.kvtmp" > "$f"; rm -f "$f.kvtmp"   # cat > behält Besitzer und Rechte der Datei
    return 0
}
voice_web_env() {   # bei „update“: Voice-Werte in den PHP-FPM-Pool und web.env der Webseite (ohne setup_web komplett neu zu schreiben)
    local GN_VOICE_HOST="${VOICE_HOST:-}" GN_VOICE_AUTH_SECRET="${GN_VOICE_AUTH_SECRET:-}" GN_VOICE_SYNC_SECRET="${GN_VOICE_SYNC_SECRET:-}" pv pool ch=0
    [ "${PTERO:-0}" = 0 ] || { GN_VOICE_HOST=; GN_VOICE_AUTH_SECRET=; GN_VOICE_SYNC_SECRET=; }
    pv=$(php_ver 2>/dev/null) || return 0
    pool=${VOICE_POOL:-/etc/php/$pv/fpm/pool.d/ghostnode.conf}
    if [ -f "$pool" ]; then
        if kv_upsert "$pool" pool "${VOICE_WEB_VARS[@]}"; then ch=1; fi
    fi
    kv_upsert "$CONF_DIR/web.env" env "${VOICE_WEB_VARS[@]}" || true
    if [ "$ch" = 1 ]; then svc reload "php$pv-fpm" 2>/dev/null || svc restart "php$pv-fpm"; ok "Webseite kennt den Sprachserver ($VOICE_HOST)"; fi
    return 0
}
mumble_ini_set() {   # mumble_ini_set DATEI SCHLÜSSEL VARIABLE – Wert aus der Variablen (nie in der Prozessliste) → 0 geändert, 1 gleich
    local f=$1 k=$2
    [ -f "$f" ] || return 1
    ( umask 077; MI_K="$k" MI_V="${!3:-}" awk '
        BEGIN { k = ENVIRON["MI_K"]; v = ENVIRON["MI_V"] }
        index($0, k "=") == 1 || index($0, ";" k "=") == 1 { if (!d) print k "=" v; d = 1; next }
        { print } END { if (!d) print k "=" v }' "$f" > "$f.mitmp" )
    if cmp -s "$f" "$f.mitmp"; then rm -f "$f.mitmp"; return 1; fi
    cat "$f.mitmp" > "$f"; rm -f "$f.mitmp"
    return 0
}
voice_ice_config() {   # Ice nur an 127.0.0.1 mit Geheimnis, Serverpasswort als zweite Sperre (unbekannt, falls keins gewählt) → 0 geändert
    local ini=${1:-$(mumble_ini_path)} ch=1
    # shellcheck disable=SC2034   # Werte werden über den Namen gelesen (mumble_ini_set … VARIABLE)
    local MI_ICE="\"$MA_ICE\"" MI_SRVPW="${MUMBLE_PASS:-${MUMBLE_LOCK_PASS:-}}" MI_EMPTY=""
    # MUMBLE_LOCK_PASS='aus' in secrets.env schaltet die zweite Sperre ab (falls ein Server angenommene Konten trotzdem nach dem Serverpasswort fragt)
    if [ -z "${MUMBLE_PASS:-}" ] && [ "$MI_SRVPW" = aus ]; then MI_SRVPW=""; elif [ -z "$MI_SRVPW" ]; then MI_SRVPW=$(rand 40); fi
    mumble_ini_set "$ini" ice MI_ICE && ch=0
    mumble_ini_set "$ini" icesecretwrite MUMBLE_ICE_SECRET && ch=0
    mumble_ini_set "$ini" icesecretread MUMBLE_ICE_SECRET && ch=0
    mumble_ini_set "$ini" serverpassword MI_SRVPW && ch=0
    mumble_ini_set "$ini" dbus MI_EMPTY && ch=0   # D-Bus-Steuerung aus (nur Ice, nur lokal)
    chown root:mumble-server "$ini" 2>/dev/null || true; chmod 640 "$ini"
    return "$ch"
}
mumble_ini_path() {   # 1.5 (Debian 13, Ubuntu 24.04): /etc/mumble/mumble-server.ini; bis 1.4 (Debian 12): /etc/mumble-server.ini
    if [ -n "${MUMBLE_INI:-}" ]; then echo "$MUMBLE_INI"; return; fi
    local f; for f in /etc/mumble/mumble-server.ini /etc/mumble-server.ini; do [ -f "$f" ] && { echo "$f"; return; }; done
    echo /etc/mumble-server.ini
}
mumble_auth_src() { echo "$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/mumble-auth"; }
mumble_auth_install() {   # mumble_auth_install QUELLE ZIEL – Code root-eigen und nur lesbar ablegen (der Dienst kann nichts daran ändern) → 0 geändert
    local src=$1 dst=$2 new="$2.new"
    rm -rf "$new"; install -d -m 0755 "$new"
    cp -R "$src/gnauth" "$src/ghostnode-mumble-auth.py" "$src/COPYING" "$new/"
    find "$new" -name '__pycache__' -prune -exec rm -rf {} +
    if [ -d "$dst" ] && diff -rq -x __pycache__ "$new" "$dst" >/dev/null 2>&1; then rm -rf "$new"; return 1; fi
    python3 -m compileall -q "$new" >/dev/null 2>&1 || true
    chown -R root:root "$new"; chmod -R u=rwX,go=rX "$new"
    rm -rf "$dst.old"; if [ -d "$dst" ]; then mv "$dst" "$dst.old"; fi
    mv "$new" "$dst"; rm -rf "$dst.old"
    return 0
}
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
mumble_auth_env() {   # /etc/ghostnode/mumble-auth.env (0600 root) – auf dem Bildschirm steht nie ein Wert → 0 geändert
    local GN_VOICE_HOST="${VOICE_HOST:-}" GN_MUMBLE_ICE="$MA_ICE" GN_MUMBLE_ICE_SECRET="${MUMBLE_ICE_SECRET:-}" GN_VOICE_SYNC_URL GN_VOICE_SYNC_CONNECT=""
    local old=""
    if [ -f "${WEB_DIR:-/nonexistent}/api.php" ] || want web; then   # Webseite auf diesem Server: lokal verbinden (Absender 127.0.0.1, erlaubt in voice/sync)
        if [ -d /etc/letsencrypt/live/ghostnode ]; then GN_VOICE_SYNC_URL="https://$DOMAIN/api.php?r=voice/sync"; GN_VOICE_SYNC_CONNECT="127.0.0.1:443"
        else GN_VOICE_SYNC_URL="http://$DOMAIN/api.php?r=voice/sync"; GN_VOICE_SYNC_CONNECT="127.0.0.1:80"; fi
    else GN_VOICE_SYNC_URL="https://$DOMAIN/api.php?r=voice/sync"; fi   # Webseite woanders (Plesk): öffentlich, IP dieses Servers in Admin → Sprachräume freigeben
    [ -f "$MA_ENV" ] && old=$(cat "$MA_ENV")
    ( umask 077; save_kv "$MA_ENV" GN_VOICE_AUTH_SECRET GN_VOICE_SYNC_SECRET GN_VOICE_HOST GN_VOICE_SYNC_URL GN_VOICE_SYNC_CONNECT GN_MUMBLE_ICE GN_MUMBLE_ICE_SECRET )
    chown root:root "$MA_ENV" 2>/dev/null || true; chmod 600 "$MA_ENV"
    [ "$old" != "$(cat "$MA_ENV")" ]
}
mumble_auth_unit() {   # Inhalt der systemd-Unit (auf stdout; ohne Geheimnisse)
    cat <<EOF
# erzeugt von ghostnode-root.sh – Schlüssel stehen in $MA_ENV (chmod 600, root), nie hier
[Unit]
Description=GhostNode Voice-Authenticator für mumble-server (Ice, nur 127.0.0.1)
After=network-online.target mumble-server.service
Wants=network-online.target

[Service]
Type=simple
User=$MA_USER
Group=$MA_USER
EnvironmentFile=$MA_ENV
ExecStart=/usr/bin/python3 -I -B $MA_DIR/ghostnode-mumble-auth.py
Restart=on-failure
RestartSec=5
RestartPreventExitStatus=78
StateDirectory=$MA_UNIT
StateDirectoryMode=0700
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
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
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
CapabilityBoundingSet=
AmbientCapabilities=
SystemCallArchitectures=native

[Install]
WantedBy=multi-user.target
EOF
}
voice_plesk_json() {   # nur in die Datei (0600): Schlüssel für data/keys/voice.json einer Webseite auf Plesk
    ( umask 077; printf '{"auth_secret":"%s","sync_secret":"%s"}\n' "$GN_VOICE_AUTH_SECRET" "$GN_VOICE_SYNC_SECRET" > "$CONF_DIR/voice-fuer-plesk.json" )
    chmod 600 "$CONF_DIR/voice-fuer-plesk.json"
}
setup_mumble_auth() {   # idempotent (install, update, certs): Paket, Benutzer, Code, Schlüssel, Dienst
    local src ch=0 unit=/etc/systemd/system/$MA_UNIT.service
    if ! python3 -c 'import Ice' >/dev/null 2>&1; then apt-get install -y -qq python3-zeroc-ice >/dev/null 2>&1 || true; fi
    [ -f /usr/share/ice/slice/Ice/SliceChecksumDict.ice ] || apt-get install -y -qq zeroc-ice-slice >/dev/null 2>&1 || true   # sonst eigener Ausweg im Dienst
    if ! python3 -c 'import Ice' >/dev/null 2>&1; then
        warn "Paket python3-zeroc-ice nicht verfügbar – der Voice-Authenticator läuft nicht. Mumble bleibt gesperrt (unbekanntes Serverpasswort, nur SuperUser). Paket nachinstallieren (Debian/Ubuntu: apt install python3-zeroc-ice), dann: $0 update"
        return 0
    fi
    src=$(mumble_auth_src)
    [ -f "$src/ghostnode-mumble-auth.py" ] || { warn "Voice-Authenticator: $src fehlt (Checkout unvollständig?)"; return 0; }
    id -u "$MA_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$MA_USER"
    mumble_auth_install "$src" "$MA_DIR" && ch=1
    mumble_auth_env && ch=1
    if [ "${PTERO:-0}" = 0 ] && ! { [ -f "${WEB_DIR:-/nonexistent}/api.php" ] || want web; }; then   # Webseite auf Plesk: Schlüssel als data/keys/voice.json hochladen
        voice_plesk_json
    fi
    if [ "$HAS_SYSTEMD" != 1 ]; then warn "ohne systemd: Voice-Authenticator nicht gestartet (nur Testbetrieb)"; return 0; fi
    mumble_auth_unit > "$unit.tmp"
    if cmp -s "$unit.tmp" "$unit"; then rm -f "$unit.tmp"; else mv "$unit.tmp" "$unit"; systemctl daemon-reload; ch=1; fi
    systemctl enable "$MA_UNIT" >/dev/null 2>&1 || true
    if [ "$ch" = 1 ] || ! is_active "$MA_UNIT"; then systemctl restart "$MA_UNIT"; fi
    ok "Voice-Authenticator ($MA_UNIT): nur GhostNode-Konten mit Einmal-Token, Ice nur 127.0.0.1; Schlüssel in $MA_ENV"
}
MUMBLE_TLS=${MUMBLE_TLS:-/etc/mumble/tls}   # eigene Zertifikatskopie: /etc/ghostnode ist für mumble-server nicht betretbar (root:Webbenutzer 0750)
mumble_tls() {   # mumble_tls INI – Let's-Encrypt-Kopie für Mumble bereitstellen und sslCert/sslKey darauf zeigen lassen → 0 geändert
    local ini=$1 src=${MUMBLE_TLS_SRC:-/etc/letsencrypt/live/ghostnode} ch=1
    [ -f "$ini" ] || return 1
    # shellcheck disable=SC2034   # Werte werden über den Namen gelesen (mumble_ini_set … VARIABLE)
    local MT_CERT="$MUMBLE_TLS/fullchain.pem" MT_KEY="$MUMBLE_TLS/privkey.pem" MT_EMPTY=""
    if [ -s "$src/fullchain.pem" ] && [ -s "$src/privkey.pem" ]; then
        install -d -m 0750 "$MUMBLE_TLS"
        if ! cmp -s "$src/fullchain.pem" "$MT_CERT" || ! cmp -s "$src/privkey.pem" "$MT_KEY"; then
            install -m 0640 "$src/fullchain.pem" "$src/privkey.pem" "$MUMBLE_TLS/"; ch=0
        fi
        chgrp mumble-server "$MUMBLE_TLS" "$MT_CERT" "$MT_KEY" 2>/dev/null || true
        mumble_ini_set "$ini" sslCert MT_CERT && ch=0
        mumble_ini_set "$ini" sslKey MT_KEY && ch=0
    elif grep -qE '^sslCert=/etc/ghostnode/' "$ini"; then
        # alter, für Mumble unlesbarer Pfad ohne Zertifikat zum Kopieren → leer (Mumble erzeugt ein eigenes), statt dass der Dienst nicht startet
        mumble_ini_set "$ini" sslCert MT_EMPTY && ch=0
        mumble_ini_set "$ini" sslKey MT_EMPTY && ch=0
    fi
    return $ch
}
voice_update() {   # „update“: Ice-Einstellungen + Authenticator; mumble-server nur neu starten, wenn sich die Konfiguration geändert hat
    [ "${PTERO:-0}" = 0 ] || return 0
    local ini; ini=$(mumble_ini_path)
    [ -f "$ini" ] || return 0
    step "Mumble-Sprachserver: Voice-Authenticator"
    local re=""
    voice_ice_config "$ini" && re=1
    # bestehende Server: Verlängerungs-Hook neu schreiben, damit er die Mumble-Kopie mit erneuert
    [ -f /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh ] && ! grep -q /etc/mumble/tls /etc/letsencrypt/renewal-hooks/deploy/ghostnode.sh && tls_deploy_hook
    mumble_tls "$ini" && re=1
    if [ -n "$re" ] || ! is_active mumble-server; then svc restart mumble-server; ok "Mumble: Einstellungen/Zertifikat aktualisiert (neu gestartet)"; fi
    setup_mumble_auth
}
voice_check() {   # für „check“: Authenticator läuft, ist angemeldet, Ice nur lokal
    local st=/var/lib/$MA_UNIT/status.json ice_bad
    if [ ! -f "/etc/systemd/system/$MA_UNIT.service" ]; then warn "Voice-Authenticator nicht eingerichtet (python3-zeroc-ice?) – Mumble ist gesperrt (nur SuperUser)"; return 0; fi
    is_active "$MA_UNIT" && ok "Voice-Authenticator läuft" || fail "Voice-Authenticator ($MA_UNIT) läuft nicht – journalctl -u $MA_UNIT"
    if [ -f "$st" ] && python3 -c 'import json,sys,time; d=json.load(open(sys.argv[1])); sys.exit(0 if d.get("ok") and d.get("attached") and time.time()-d.get("time",0) < 120 else 1)' "$st" 2>/dev/null; then
        ok "Authenticator an mumble-server angemeldet (Ice)"
        python3 -c 'import json,sys,time; d=json.load(open(sys.argv[1])); sys.exit(0 if time.time()-d.get("synced",0) < 600 else 1)' "$st" 2>/dev/null \
            && ok "Abgleich mit der Webseite läuft (Kanäle/ACL)" || warn "Kein Abgleich mit der Webseite seit über 10 min – journalctl -u $MA_UNIT"
    else fail "Authenticator nicht mit mumble-server verbunden – Anmeldungen sind gesperrt (journalctl -u $MA_UNIT)"; fi
    ice_bad=$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -E ':6502$' | grep -vE '^(127\.0\.0\.1|\[::1\]):6502$' || true)
    [ -z "$ice_bad" ] && ok "Ice nur auf 127.0.0.1" || fail "Ice (6502) lauscht nicht nur lokal: $ice_bad"
    grep -qE '^icesecretwrite=.+' "$(mumble_ini_path)" 2>/dev/null && ok "Ice mit Geheimnis (icesecretwrite)" || fail "Ice ohne Geheimnis – $0 update"
}
# <<< gn-voice
