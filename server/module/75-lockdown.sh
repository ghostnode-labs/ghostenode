# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-lockdown: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-lockdown (🚨 Lockdown bei Angriff/DDoS: SSH auf neuen Port, Firewall zu, Webseite 503 – Tests: tools/tests/lockdown_root_test.sh)
# Eigene Umsetzung (Besitzerin 2026-12-19). Gelesen, nichts übernommen: iptables(8), iptables-extensions(8) (conntrack --ctstate DNAT,
# REDIRECT, multiport, limit, comment), sshd_config(5) („Port“ mehrfach erlaubt), Ubuntu-Doku „OpenSSH: socket-based activation“
# (ssh.socket: daemon-reload + restart ssh.socket), systemd.timer(5) (OnCalendar + Persistent), nginx-Doku error_page/return.
#   Wozu   Angriff (Einbruchsversuch, Überlast/DDoS auf Dienste): mit EINEM Befehl alles dicht, nur noch SSH (neuer Port) und GhostVPN offen.
#   SSH    sshd lauscht ZUSÄTZLICH auf einem neuen Port (zufällig 20000–60999 oder --port=N; Drop-in $LD_SSHD, „sshd -t“ vor dem Neuladen,
#          bei ssh.socket: daemon-reload + restart ssh.socket). Laufende Sitzungen bleiben (conntrack established).
#   Firewall  eigene Kette GN-LOCKDOWN in der Tabelle „mangle“ (iptables + ip6tables), angesprungen ganz oben aus PREROUTING für jede äußere
#          Schnittstelle (Standard-Route v4/v6). „mangle“ liegt VOR nat/filter: Regeln von ufw, Docker (DOCKER-USER, DNAT veröffentlichter
#          Container-Ports), „ghostnode firewall“, Login-IP und GhostVPN können sie nie überholen. Durch kommen nur: bestehende Verbindungen,
#          neuer SSH-Port, alter SSH-Port (nur bis zur Bestätigung), WireGuard-UDP, ICMP (Ping begrenzt, IPv6-Nachbarerkennung), DHCP-Antworten,
#          80/443 (werden per REDIRECT auf die 503-Seite umgelenkt – nie an die echten Dienste). Alles andere eingehend: DROP. Ausgehend frei
#          (Updates, Backups). Loopback und gn0 (GhostVPN) sind keine äußeren Schnittstellen → über das VPN bleibt die Zentrale erreichbar.
#   Web    80/443 von außen → nat REDIRECT auf $LD_HTTP_PORT/$LD_HTTPS_PORT: eigener nginx-Block ($LD_NGINX_NAME) liefert für JEDEN Host nur
#          eine statische 503-Seite (Retry-After, Cache-Control: no-store; Datei $WEB_DIR/errors/503.html, sonst $LD_503_FALLBACK), ohne PHP,
#          ohne Weiterleitung an Backends (Webseite, Synapse, Mastodon, Nextcloud, Pelican …). Let's-Encrypt-Prüfungen (HTTP-01) bleiben.
#          Zusätzlich der Wartungsmodus der Webseite (Einstellung „maintenance“) – „aus“ stellt den vorherigen Wert genau wieder her.
#   Totmann  „an“ zeigt den neuen Port groß an. Die Besitzerin meldet sich in einer ZWEITEN Sitzung über den neuen Port an und führt
#          „ghostnode lockdown bestaetigen“ aus; ohne Bestätigung nach $LD_TOTMANN_MIN Minuten automatisch „aus“ (systemd-Timer mit
#          OnCalendar + Persistent: überlebt das Schließen der Sitzung und einen Neustart). Erst nach der Bestätigung wird der alte Port zu.
#   Webseite  /var/lib/ghostnode/lockdown.json (root:<Web-Gruppe> 0640): {"v":1,"aktiv":…,"seit":…,"bestaetigt":…,"vpn_wand":…}. Die
#          Webseite soll daraus im Lockdown die VPN-Wand für alle ab Admin erzwingen (Schalter baut die Webseite; hier nur der Zustand).
#   Grenzen  Gegen große volumetrische DDoS (Leitung voll) hilft nur der Schutz des Hosters (Hetzner) – der Lockdown schützt vor Einbruch
#          und Last auf den Diensten. Auslösen nur im Terminal (die Webseite ist im Lockdown von außen nicht erreichbar).
LD_STATE=${LD_STATE:-$CONF_DIR/lockdown.state}
LD_JSON=${LD_JSON:-/var/lib/ghostnode/lockdown.json}
LD_FW=${LD_FW:-/usr/local/sbin/ghostnode-lockdown-fw}
LD_SSHD=${LD_SSHD:-/etc/ssh/sshd_config.d/01-ghostnode-lockdown.conf}
LD_UNIT_DIR=${LD_UNIT_DIR:-/etc/systemd/system}
LD_LOCK=${LD_LOCK:-/run/ghostnode-lockdown.lock}
LD_LOG=${LD_LOG:-/var/log/ghostnode-lockdown.log}
LD_503_FALLBACK=${LD_503_FALLBACK:-/var/www/ghostnode-lockdown/503.html}   # für den nginx-Arbeiter lesbar (nicht /var/lib/ghostnode: 0750)
LD_LE_LIVE=${LD_LE_LIVE:-/etc/letsencrypt/live}
LD_NGINX_NAME=ghostnode-lockdown.conf
LD_HTTP_PORT=18503    # nur über REDIRECT erreichbar (direkt von außen verwirft GN-LOCKDOWN alles außer den freien Ports)
LD_HTTPS_PORT=18504
LD_TOTMANN_MIN=${LD_TOTMANN_MIN:-10}
LD_F2B=${LD_F2B:-/etc/fail2ban/jail.d/zz-ghostnode-lockdown.conf}   # „zz-“: nach ghostnode.conf geladen (setzt nur port, sonst nichts)
LD_MARK=gn-lockdown
LD_CHAIN=GN-LOCKDOWN

ld_now() { date +%s; }   # Tests ersetzen die Uhr
ld_log() {   # Protokoll: eigene Datei + Systemprotokoll (logger -t ghostnode)
    local m="$*"
    { [ -e "$LD_LOG" ] || ( umask 077; : > "$LD_LOG" ); printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$m" >> "$LD_LOG"; } 2>/dev/null || true   # 0600: enthält Ports
    command -v logger >/dev/null 2>&1 && logger -t ghostnode -p auth.notice "Lockdown: $m" 2>/dev/null || true
}
ld_get() {   # ld_get KEY → Wert aus $LD_STATE (nur geprüfte Formen; die Datei wird nie ausgeführt)
    [ -f "$LD_STATE" ] || return 0
    local v; v=$(sed -n "s/^$1='\([^'\\\\]*\)'\$/\1/p" "$LD_STATE" | tail -n 1)
    case "$1" in
        AKTIV|BESTAETIGT|WEB|WARTUNG_VORHER_GESETZT) [[ "$v" =~ ^[01]$ ]] && printf '%s' "$v" ;;
        WEBMODUS) [[ "$v" =~ ^[013]$ ]] && printf '%s' "$v" ;;
        SEIT|FRIST|NEU_PORT|WG_PORT) [[ "$v" =~ ^[0-9]{1,11}$ ]] && printf '%s' "$v" ;;
        ALT_PORTS) [[ "$v" =~ ^[0-9]{1,5}(\ [0-9]{1,5}){0,7}$ ]] && printf '%s' "$v" ;;
        EXT) [[ "$v" =~ ^[A-Za-z0-9._@-]{1,15}(\ [A-Za-z0-9._@-]{1,15}){0,3}$ ]] && printf '%s' "$v" ;;
        WARTUNG_VORHER|WARTUNG_VON|WARTUNG_BIS) [[ "$v" =~ ^[0-9T:\ .+-]{0,40}$ ]] && printf '%s' "$v" ;;
    esac
    return 0   # leer/ungültig = leer – nie 1: „x=$(ld_get FRIST)“ bräche unter set -e das ganze Script ab (z. B. status nach der Bestätigung)
}
ld_set() {   # ld_set KEY=WERT … (atomar, 0600 root; Werte vorher geprüft – keine ' oder \)
    install -d -m 0750 "$CONF_DIR"
    local kv k old=''; [ -f "$LD_STATE" ] && old=$(cat "$LD_STATE")
    for kv in "$@"; do
        k=${kv%%=*}; old=$(printf '%s\n' "$old" | grep -v "^$k=" || true)
        old+=$'\n'"$k='${kv#*=}'"
    done
    { echo "# erzeugt von ghostnode-root.sh (ghostnode lockdown) – Zustand des Lockdowns, kein Geheimnis; nicht von Hand ändern"
      printf '%s\n' "$old" | grep -E "^[A-Z_]+='" ; } > "$LD_STATE.tmp"
    chmod 0600 "$LD_STATE.tmp"; mv -f "$LD_STATE.tmp" "$LD_STATE"
}
ld_active() { [ "$(ld_get AKTIV)" = 1 ]; }
ld_ext_ifs() {   # äußere Schnittstellen (Standard-Route IPv4 + IPv6), ohne gn0/lo
    { ip -4 route show default 2>/dev/null || true; ip -6 route show default 2>/dev/null || true; } \
        | awk '{for (i=1;i<NF;i++) if ($i=="dev") print $(i+1)}' | grep -vxE 'lo|gn0' | grep -E '^[A-Za-z0-9._@-]{1,15}$' | awk '!s[$0]++' | head -4 | paste -sd ' ' - || true
}
ld_ssh_ports() { { sshd -T 2>/dev/null || true; } | awk '$1=="port"{print $2}' | grep -E '^[0-9]{1,5}$' | awk '!s[$0]++' | paste -sd ' ' - || true; }
ld_wg_port() { if declare -F vpn_installed >/dev/null && vpn_installed; then vpn_conf_get VPN_PORT; fi; }
ld_port_used() {   # ld_port_used PORT → 0 = belegt (TCP oder UDP lauscht schon)
    { ss -ltnuH 2>/dev/null || true; } | awk '{print $5}' | sed 's/.*://' | grep -x "$1" >/dev/null   # kein -q: mit pipefail sonst SIGPIPE-Rennen → „frei“
}
ld_pick_port() {   # ld_pick_port [WUNSCH] → freier Port oder leer
    local want=${1:-} p n alt wg; alt=" $(ld_ssh_ports) "; wg=$(ld_wg_port)
    if [ -n "$want" ]; then
        [[ "$want" =~ ^[0-9]{4,5}$ ]] && (( want >= 1024 && want <= 65535 )) || return 1
        case " 80 443 $LD_HTTP_PORT $LD_HTTPS_PORT ${wg:-} " in *" $want "*) return 1 ;; esac
        [[ "$alt" == *" $want "* ]] && return 1
        ld_port_used "$want" && return 1
        echo "$want"; return 0
    fi
    for ((n = 0; n < 60; n++)); do
        p=$(( 20000 + ( (RANDOM << 15) | RANDOM ) % 41000 ))
        [[ "$alt" == *" $p "* ]] && continue
        [ "$p" = "${wg:-}" ] && continue
        ld_port_used "$p" && continue
        echo "$p"; return 0
    done
    return 1
}

# ---------------------------------------------------------------- sshd
ld_ssh_reload() {   # 1 = Konfiguration ungültig, 2 = Dienst ließ sich nicht neu laden
    mkdir -p /run/sshd 2>/dev/null || true
    local err; err=$(sshd -t 2>&1) || { warn "Lockdown: sshd -t meldet einen Fehler: $(printf '%s' "$err" | tail -2 | tr '\n' ' ' | cut -c1-200)"; return 1; }
    if [ "${HAS_SYSTEMD:-0}" = 1 ] && systemctl is-active --quiet ssh.socket 2>/dev/null; then
        # Ubuntu ≥ 22.10: Ports kommen über den Generator in ssh.socket – laufende Sitzungen bleiben
        systemctl daemon-reload && systemctl restart ssh.socket || return 2
        return 0
    fi
    if declare -F ssh_reload >/dev/null; then ssh_reload >/dev/null 2>&1 || return 2; return 0; fi
    systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || return 2
}
ld_ssh_listening() {   # ld_ssh_listening PORT → 0 = sshd lauscht (bis zu 6 s warten)
    local i
    for ((i = 0; i < 6; i++)); do
        { ss -ltnH "( sport = :$1 )" 2>/dev/null || true; } | grep . >/dev/null && return 0
        sleep 1
    done
    return 1
}
ld_ssh_apply() {   # ld_ssh_apply NEU ALT… → Drop-in schreiben (alte Ports bleiben), prüfen, neu laden; Fehler → zurück
    local neu=$1 p eff; shift
    install -d -m 0755 "$(dirname "$LD_SSHD")"
    if [ -f /etc/ssh/sshd_config ] && ! grep -qE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config.d/' /etc/ssh/sshd_config; then
        sed -i '1i Include /etc/ssh/sshd_config.d/*.conf' /etc/ssh/sshd_config
    fi
    # erst nur den neuen Port: steht „Port“ ausdrücklich in sshd_config, bleibt er erhalten (Port ist kumulativ) …
    { echo "# erzeugt von ghostnode-root.sh (ghostnode lockdown) – zusätzlicher SSH-Port im Lockdown; „ghostnode lockdown aus“ entfernt die Datei"
      echo "Port $neu"; } > "$LD_SSHD"; chmod 0644 "$LD_SSHD"
    eff=" $(ld_ssh_ports) "
    # … sonst (nur der eingebaute Standard 22) würde sshd NUR noch den neuen Port nehmen → alte Ports ausdrücklich dazu
    local fehlt=0; for p in "$@"; do [[ "$eff" == *" $p "* ]] || fehlt=1; done
    if [ "$fehlt" = 1 ]; then
        { echo "# erzeugt von ghostnode-root.sh (ghostnode lockdown) – zusätzlicher SSH-Port im Lockdown; „ghostnode lockdown aus“ entfernt die Datei"
          printf 'Port %s\n' "$@" "$neu"; } > "$LD_SSHD"
    fi
    eff=" $(ld_ssh_ports) "
    for p in "$@" "$neu"; do [[ "$eff" == *" $p "* ]] || { warn "Lockdown: sshd würde Port $p nicht nehmen (sshd -T) – zurückgenommen."; rm -f "$LD_SSHD"; ld_ssh_reload || true; return 1; }; done
    ld_ssh_reload || { rm -f "$LD_SSHD"; ld_ssh_reload || true; return 1; }
    ld_ssh_listening "$neu" || { warn "Lockdown: sshd lauscht nicht auf Port $neu – zurückgenommen."; rm -f "$LD_SSHD"; ld_ssh_reload || true; return 1; }
    ok "sshd lauscht zusätzlich auf Port $neu (alte Ports: $*)"
}
ld_ssh_remove() { [ -e "$LD_SSHD" ] || return 0; rm -f "$LD_SSHD"; ld_ssh_reload || warn "Lockdown: sshd nach dem Entfernen des Drop-ins nicht neu geladen – bitte prüfen: sshd -t"; }

# ---------------------------------------------------------------- 503-Seite (nginx)
ld_503_page() {   # Pfad der 503-Seite: eigene Fehlerseite der Webseite, sonst minimale eingebaute
    if [ -n "${WEB_DIR:-}" ] && [ -s "$WEB_DIR/errors/503.html" ]; then printf '%s' "$WEB_DIR/errors/503.html"; return 0; fi
    [ -d "$(dirname "$LD_503_FALLBACK")" ] || install -d -m 0755 "$(dirname "$LD_503_FALLBACK")"
    printf '%s\n' '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">' \
        '<meta name="robots" content="noindex,nofollow"><title>503 · Wartung · GhostNode</title>' \
        '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#040609;color:#e6edf5;font:16px/1.6 system-ui,Arial,sans-serif}main{max-width:40rem;padding:24px;text-align:center}h1{font-size:2.5rem;margin:0 0 8px;color:#f3c262}p{color:#8da0b6}</style>' \
        '</head><body><main><h1>503</h1><p><strong>Wartungsarbeiten</strong></p><p>GhostNode ist gerade im Wartungsmodus. Bitte versuche es später noch einmal.</p></main></body></html>' > "$LD_503_FALLBACK.tmp"
    chmod 0644 "$LD_503_FALLBACK.tmp"; mv -f "$LD_503_FALLBACK.tmp" "$LD_503_FALLBACK"
    printf '%s' "$LD_503_FALLBACK"
}
ld_certs() {   # „VERZEICHNIS<TAB>NAMEN“ je Zertifikat unter $LD_LE_LIVE (Hauptzertifikat „ghostnode“ zuerst)
    local d names
    for d in "$LD_LE_LIVE/ghostnode" "$LD_LE_LIVE"/*; do
        [ -s "$d/fullchain.pem" ] && [ -s "$d/privkey.pem" ] || continue
        names=$(openssl x509 -noout -ext subjectAltName -in "$d/fullchain.pem" 2>/dev/null | grep -oE 'DNS:[A-Za-z0-9*.-]+' | sed 's/^DNS://' \
            | grep -E '^(\*\.)?[A-Za-z0-9.-]{1,253}$' | paste -sd ' ' - || true)
        [ -n "$names" ] || continue
        printf '%s\t%s\n' "$d" "$names"
    done | awk -F'\t' '!s[$1]++'
}
ld_nginx_common() {   # ld_nginx_common VERZEICHNIS DATEI
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    root $1;"
    echo "    error_page 503 /__gn_lockdown_503.html;"
    echo "    location = /__gn_lockdown_503.html {"
    echo "        internal;"
    echo "        alias $1/$2;"
    echo "        default_type text/html;"
    echo "        add_header Retry-After 600 always;"
    echo "        add_header Cache-Control \"no-store\" always;"
    echo "        add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "    }"
    echo "    location / { return 503; }"
}
ld_nginx_neutral() {   # 503 ohne Seite der Webseite (Name, Aussehen)
    echo "    server_tokens off;"
    echo "    access_log off;"
    echo "    error_page 503 /__aus;"
    echo "    location = /__aus { internal; types { } default_type \"text/html; charset=utf-8\"; return 503 '${LO_LEER:-Gerade nicht erreichbar.}'; }"
    echo "    location / { return 503; }"
}
ld_nginx_text() {   # nginx-Blöcke: jeder Host → 503 (statisch), nur ACME-Prüfungen auf Port 80
    local page dir file d names first=1
    page=$(ld_503_page); dir=$(dirname "$page"); file=$(basename "$page")
    echo "# erzeugt von ghostnode-root.sh (Block gn-lockdown) – im Lockdown kommt JEDER Aufruf von außen auf 80/443 per REDIRECT hierher:"
    echo "# nur eine statische 503-Seite, kein PHP, keine Weiterleitung. „ghostnode lockdown aus“ entfernt die Datei."
    echo "server {"
    echo "    listen $LD_HTTP_PORT default_server;"
    echo "    listen [::]:$LD_HTTP_PORT default_server;"
    echo "    server_name _;"
    echo "    location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    ld_nginx_common "$dir" "$file"
    echo "}"
    while IFS=$'\t' read -r d names; do
        [ -n "$d" ] || continue
        echo "server {"
        if [ "$first" = 1 ]; then echo "    listen $LD_HTTPS_PORT ssl default_server;"; echo "    listen [::]:$LD_HTTPS_PORT ssl default_server;"; first=0
        else echo "    listen $LD_HTTPS_PORT ssl;"; echo "    listen [::]:$LD_HTTPS_PORT ssl;"; fi
        echo "    server_name $names;"
        echo "    ssl_certificate $d/fullchain.pem;"
        echo "    ssl_certificate_key $d/privkey.pem;"
        echo "    ssl_protocols TLSv1.2 TLSv1.3;"
        case "${d##*/}" in gn-loona-*) ld_nginx_neutral ;; *) ld_nginx_common "$dir" "$file" ;; esac
        echo "}"
        # eigene Domain der persönlichen Seite (Block gn-loona): auch auf Port 80 nie die 503-Seite der Webseite
        case "${d##*/}" in gn-loona-*)
            echo "server {"; echo "    listen $LD_HTTP_PORT;"; echo "    listen [::]:$LD_HTTP_PORT;"; echo "    server_name $names;"
            echo "    location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"; ld_nginx_neutral; echo "}" ;;
        esac
    done < <(ld_certs)
    # eigene Domain noch ohne Zertifikat: auf Port 80 ebenfalls neutral, nie die 503-Seite der Webseite
    if declare -F lo_domain >/dev/null; then
        d=$(lo_domain)
        if [ -n "$d" ] && ! ld_certs | grep "/gn-loona-$d$(printf '\t')" >/dev/null; then
            echo "server {"; echo "    listen $LD_HTTP_PORT;"; echo "    listen [::]:$LD_HTTP_PORT;"; echo "    server_name $d www.$d;"
            echo "    location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"; ld_nginx_neutral; echo "}"
        fi
    fi
    [ "$first" = 0 ]   # ohne Zertifikat: nur HTTP (443 wird dann verworfen, siehe ld_fw_text)
}
ld_nginx_avail() { printf '%s' "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/$LD_NGINX_NAME"; }
ld_nginx_enabled() { printf '%s' "${NGINX_ENABLED_DIR:-/etc/nginx/sites-enabled}/$LD_NGINX_NAME"; }
ld_nginx_apply() {   # 0 = 503-Seite steht (80 + 443), 3 = nur 80 (kein Zertifikat), 1 = Fehler (nichts geändert)
    local f en text tls=0 why
    command -v nginx >/dev/null 2>&1 || { warn "Lockdown: nginx fehlt – 80/443 werden ganz verworfen (keine 503-Seite)."; return 1; }
    f=$(ld_nginx_avail); en=$(ld_nginx_enabled)
    text=$(ld_nginx_text) && tls=1
    printf '%s\n' "$text" > "$f.tmp" && chmod 0644 "$f.tmp" && mv -f "$f.tmp" "$f"
    ln -sfn "$f" "$en"
    if ! why=$(nginx -t 2>&1); then
        rm -f "$en" "$f"
        warn "Lockdown: nginx-Konfiguration der 503-Seite fehlerhaft – 80/443 werden ganz verworfen: $(printf '%s' "$why" | tail -2 | tr '\n' ' ' | cut -c1-200)"
        return 1
    fi
    NGINX_RELOAD_OK=1
    svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || { rm -f "$en" "$f"; warn "Lockdown: nginx ließ sich nicht neu laden – 80/443 werden ganz verworfen."; return 1; }
    # nginx meldet ein wirkungsloses Neuladen nicht selbst: dann stünde die 503-Seite nur auf dem Papier
    [ "$NGINX_RELOAD_OK" = 1 ] || { rm -f "$en" "$f"; warn "Lockdown: nginx hat die 503-Seite nicht übernommen – 80/443 werden ganz verworfen."; return 1; }
    if [ "$tls" = 1 ]; then ok "nginx: 503-Seite für jeden Host (80 + 443, $(basename "$(ld_503_page)"))"; return 0; fi
    warn "Lockdown: kein Zertifikat unter $LD_LE_LIVE – nur 80 zeigt die 503-Seite, 443 wird verworfen."; return 3
}
ld_nginx_remove() {
    local f en; f=$(ld_nginx_avail); en=$(ld_nginx_enabled)
    [ -e "$f" ] || [ -L "$en" ] || return 0
    rm -f "$en" "$f"
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || svc restart nginx 2>/dev/null || true; fi
    ok "nginx: 503-Seite des Lockdowns entfernt"
}

# ---------------------------------------------------------------- fail2ban: sshd-Jail auch für den neuen Port
ld_f2b_apply() {   # ld_f2b_apply NEU "ALT…" – nur wenn fail2ban eingerichtet ist (setup_firewall); Neustart nur bei Änderung
    [ -d "$(dirname "$LD_F2B")" ] || return 0
    local want; want=$(printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-lockdown) – sshd-Jail im Lockdown auch für den neuen Port; „ghostnode lockdown aus“ entfernt die Datei" \
        "[sshd]" "port = $(printf '%s\n' $2 "$1" | awk '!s[$0]++' | paste -sd, -)")
    [ -f "$LD_F2B" ] && [ "$(cat "$LD_F2B")" = "$want" ] && return 0
    printf '%s\n' "$want" > "$LD_F2B.tmp" && chmod 0644 "$LD_F2B.tmp" && mv -f "$LD_F2B.tmp" "$LD_F2B" || return 0
    svc restart fail2ban >/dev/null 2>&1 || warn "Lockdown: fail2ban ließ sich nicht neu starten – sshd-Jail kennt Port $1 erst nach: systemctl restart fail2ban"
}
ld_f2b_remove() {
    [ -e "$LD_F2B" ] || return 0
    rm -f "$LD_F2B"; svc restart fail2ban >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------- Wartungsmodus der Webseite
ld_web() {   # ld_web get|set KEY [WERT] – Einstellung der Webseite (Tests ersetzen die Funktion)
    [ -n "${WEB_DIR:-}" ] && [ -f "$WEB_DIR/inc/core/common.php" ] && command -v php >/dev/null 2>&1 || return 1
    # shellcheck disable=SC2016   # PHP-Code, keine Shell-Variablen
    GN_LD_WEB=$WEB_DIR GN_LD_A=$1 GN_LD_K=$2 GN_LD_V=${3:-} runuser -u "${APP_USER:-ghostnode}" -- timeout 20 php -d display_errors=0 -r '
        chdir(getenv("GN_LD_WEB")); $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        require_once "inc/core/common.php"; require_once "inc/core/site.php";
        $k = (string)getenv("GN_LD_K"); if (!in_array($k, ["maintenance", "maintenance_from", "maintenance_until"], true)) exit(2);
        if (getenv("GN_LD_A") === "set") { set_setting($k, (string)getenv("GN_LD_V")); echo "ok"; } else { echo setting($k, ""); }' 2>/dev/null
}
ld_maint_on() {   # vorherigen Stand merken, dann Wartung an (ohne Zeitfenster)
    declare -F want >/dev/null && ! want web && return 0
    local m f u
    m=$(ld_web get maintenance) || { warn "Lockdown: Wartungsmodus der Webseite nicht lesbar – nur die 503-Seite gilt."; return 0; }
    f=$(ld_web get maintenance_from || true); u=$(ld_web get maintenance_until || true)
    [[ "$m" =~ ^[01]?$ ]] || m=0; [[ "$f" =~ ^[0-9T:\ .+-]{0,40}$ ]] || f=''; [[ "$u" =~ ^[0-9T:\ .+-]{0,40}$ ]] || u=''
    ld_set WARTUNG_VORHER_GESETZT=1 "WARTUNG_VORHER=${m:-0}" "WARTUNG_VON=$f" "WARTUNG_BIS=$u"
    { ld_web set maintenance_from '' && ld_web set maintenance_until '' && ld_web set maintenance 1; } >/dev/null \
        && ok "Webseite: Wartungsmodus an (vorher: $([ "${m:-0}" = 1 ] && echo an || echo aus))" \
        || warn "Lockdown: Wartungsmodus der Webseite ließ sich nicht setzen – nur die 503-Seite gilt."
}
ld_maint_restore() {
    [ "$(ld_get WARTUNG_VORHER_GESETZT)" = 1 ] || return 0
    local m; m=$(ld_get WARTUNG_VORHER); m=${m:-0}
    { ld_web set maintenance_from "$(ld_get WARTUNG_VON)" && ld_web set maintenance_until "$(ld_get WARTUNG_BIS)" && ld_web set maintenance "$m"; } >/dev/null \
        && ok "Webseite: Wartungsmodus wie vorher ($([ "$m" = 1 ] && echo an || echo aus))" \
        || warn "Lockdown: Wartungsmodus der Webseite nicht zurückgestellt – in der Zentrale prüfen (Einstellungen → Wartung)."
}

# ---------------------------------------------------------------- Firewall (eigene Kette, iptables + ip6tables)
ld_dns_on() { declare -F dns_installed >/dev/null && dns_installed; }   # eigener autoritativer Nameserver (Knot, „ghostnode dns“, primär/sekundär)
ld_fw_text() {   # ld_fw_text EXT NEU "ALT…" ALT_OFFEN(0|1) WG_PORT WEB(0|1|3) [DNS(0|1)] → Skript (sh) mit up|down|check
    local ext=$1 neu=$2 alt=$3 altoffen=$4 wg=$5 web=$6 dns=${7:-0} p webports=''
    case "$web" in 1) webports="80,443" ;; 3) webports="80" ;; esac
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (Block gn-lockdown) – Lockdown-Firewall. Aufruf: up | down | check (ghostnode-lockdown-fw.service, ghostnode lockdown).
# Erlaubt von außen ($ext): bestehende Verbindungen, SSH $neu$( [ "$altoffen" = 1 ] && echo " + alt $alt (bis zur Bestätigung)"), WireGuard ${wg:-–}/udp,
# ICMP (Ping begrenzt), DHCP-Antworten${webports:+, $webports → 503-Seite (REDIRECT $LD_HTTP_PORT/$LD_HTTPS_PORT)}$( [ "$dns" = 1 ] && echo ", DNS 53 (eigener Nameserver, begrenzt)"). Alles andere eingehend: DROP.
set -u
M=$LD_MARK; C=$LD_CHAIN; EXT="$ext"
del() { for t in iptables ip6tables; do command -v \$t >/dev/null 2>&1 || continue
          for tb in mangle nat filter; do
            \$t -t \$tb -S 2>/dev/null | grep -- "--comment \$M" | sed 's/^-A /-D /' | while read -r r; do eval "\$t -t \$tb \$r" 2>/dev/null; done
          done
          \$t -t mangle -F \$C 2>/dev/null; \$t -t mangle -X \$C 2>/dev/null; done; return 0; }
fam() {   # fam iptables|ip6tables → 0 ok, 1 Fehler
  t=\$1; web=""
  if [ -n "$webports" ]; then
    web=1
    for i in \$EXT; do
      \$t -t nat -I PREROUTING 1 -i \$i -p tcp --dport 80 -m comment --comment \$M -j REDIRECT --to-ports $LD_HTTP_PORT || web=""
EOF
    if [ "$web" = 1 ]; then echo "      \$t -t nat -I PREROUTING 1 -i \$i -p tcp --dport 443 -m comment --comment \$M -j REDIRECT --to-ports $LD_HTTPS_PORT || web=\"\""; fi
    cat <<EOF
    done
    if [ -z "\$web" ]; then \$t -t nat -S PREROUTING 2>/dev/null | grep -- "--comment \$M" | sed 's/^-A /-D /' | while read -r r; do eval "\$t -t nat \$r" 2>/dev/null; done; fi
    [ -n "\$web" ] && { \$t -I INPUT 1 -p tcp -m multiport --dports $LD_HTTP_PORT,$LD_HTTPS_PORT -m conntrack --ctstate DNAT -m comment --comment \$M -j ACCEPT || return 1; }
  fi
  \$t -t mangle -N \$C || return 1
  \$t -t mangle -A \$C -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN || return 1
  \$t -t mangle -A \$C -p tcp --dport $neu -j RETURN || return 1
EOF
    if [ "$dns" = 1 ]; then
        # eigener Nameserver (Lead 2026-12-19): 53 udp+tcp bleibt offen – sonst lösen Domain, 503-Seite und VPN-Name nicht mehr auf.
        # Gegen Missbrauch als Verstärker: je Quelladresse höchstens 20/s (Spitze 40) neue Anfragen, darüber verworfen (Knot hat zusätzlich mod-rrl).
        cat <<EOF
  for pr in udp tcp; do
    \$t -t mangle -A \$C -p \$pr --dport 53 -m hashlimit --hashlimit-above 20/second --hashlimit-burst 40 --hashlimit-mode srcip --hashlimit-name gnld53\$pr\${t%tables} -j DROP || return 1
    \$t -t mangle -A \$C -p \$pr --dport 53 -j RETURN || return 1
  done
EOF
    fi
    if [ "$altoffen" = 1 ]; then for p in $alt; do echo "  \$t -t mangle -A \$C -p tcp --dport $p -j RETURN || return 1"; done; fi
    [ -n "$wg" ] && echo "  \$t -t mangle -A \$C -p udp --dport $wg -j RETURN || return 1"
    cat <<EOF
  if [ "\$t" = iptables ]; then
    \$t -t mangle -A \$C -p icmp --icmp-type echo-request -m limit --limit 5/second --limit-burst 20 -j RETURN || return 1
    \$t -t mangle -A \$C -p udp --sport 67 --dport 68 -j RETURN || return 1
  else
    \$t -t mangle -A \$C -p ipv6-icmp --icmpv6-type echo-request -m limit --limit 5/second --limit-burst 20 -j RETURN || return 1
    \$t -t mangle -A \$C -p ipv6-icmp --icmpv6-type echo-request -j DROP || return 1
    \$t -t mangle -A \$C -p ipv6-icmp -j RETURN || return 1
    \$t -t mangle -A \$C -p udp --sport 547 --dport 546 -j RETURN || return 1
  fi
  [ -n "\$web" ] && { \$t -t mangle -A \$C -p tcp -m multiport --dports $webports -j RETURN || return 1; }
  \$t -t mangle -A \$C -j DROP || return 1
  # neuer SSH-Port: ufw kennt ihn nicht → in filter/INPUT erlauben (nur dieser Port), aber HINTER den fail2ban-Sprüngen (f2b-*),
  # sonst kämen gesperrte Adressen über den neuen Port doch durch (iptables-Aktionen von fail2ban; nftables-Aktionen greifen ohnehin vorher)
  pos=\$(\$t -S INPUT 2>/dev/null | grep -- '^-A INPUT ' | grep -n -- '-j f2b-' | tail -n 1 | cut -d: -f1); pos=\$(( \${pos:-0} + 1 ))
  \$t -I INPUT \$pos -p tcp --dport $neu -m conntrack --ctstate NEW -m comment --comment \$M -j ACCEPT || return 1
  for i in \$EXT; do \$t -t mangle -I PREROUTING 1 -i \$i -m comment --comment \$M -j \$C || return 1; done
  return 0
}
check() { for t in iptables ip6tables; do command -v \$t >/dev/null 2>&1 || continue
            \$t -C INPUT -p tcp --dport $neu -m conntrack --ctstate NEW -m comment --comment \$M -j ACCEPT 2>/dev/null || return 1
            for i in \$EXT; do \$t -t mangle -C PREROUTING -i \$i -m comment --comment \$M -j \$C 2>/dev/null || return 1; done; done; return 0; }
case "\${1:-}" in
  up) del; rc=0
      fam iptables || rc=1
      if command -v ip6tables >/dev/null 2>&1; then fam ip6tables || rc=1; fi
      [ "\$rc" = 0 ] && check || { echo "Lockdown-Firewall: Regeln ließen sich nicht vollständig setzen" >&2; exit 1; } ;;
  down) del ;;
  check) check ;;
  *) echo "Aufruf: \$0 up|down|check" >&2; exit 2 ;;
esac
EOF
}
ld_fw_write() {   # Firewall-Skript aus dem Zustand (WEBMODUS 1 = 80+443 → 503, 3 = nur 80, 0 = beide verworfen)
    local web; web=$(ld_get WEBMODUS); web=${web:-0}
    [ -e "$(ld_nginx_avail)" ] || web=0
    install -d -m 0755 "$(dirname "$LD_FW")"
    ld_fw_text "$(ld_get EXT)" "$(ld_get NEU_PORT)" "$(ld_get ALT_PORTS)" "$([ "$(ld_get BESTAETIGT)" = 1 ] && echo 0 || echo 1)" "$(ld_get WG_PORT)" "$web" "$(ld_dns_on && echo 1 || echo 0)" > "$LD_FW.tmp"
    chmod 0700 "$LD_FW.tmp"; mv -f "$LD_FW.tmp" "$LD_FW"
}
ld_fw_left() {   # 0 = noch Regeln mit dem Lockdown-Kommentar da (auch ohne Skript/Zustand) – kein grep -q (pipefail)
    local t tb
    for t in iptables ip6tables; do
        command -v "$t" >/dev/null 2>&1 || continue
        for tb in mangle nat filter; do { "$t" -t "$tb" -S 2>/dev/null || true; } | grep -- "--comment $LD_MARK" >/dev/null && return 0; done
    done
    return 1
}
ld_units_write() {   # Firewall nach jedem Neustart (vor dem Netz, nach ufw); Totmann-Timer nur bis zur Bestätigung
    [ "${HAS_SYSTEMD:-0}" = 1 ] || return 0
    install -d -m 0755 "$LD_UNIT_DIR"
    printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-lockdown)" "[Unit]" "Description=GhostNode: Lockdown-Firewall (nur SSH + GhostVPN, Web = 503)" \
        "DefaultDependencies=no" "After=ufw.service" "Before=network-pre.target" "Wants=network-pre.target" "" \
        "[Service]" "Type=oneshot" "RemainAfterExit=yes" "ExecStart=$LD_FW up" "" "[Install]" "WantedBy=multi-user.target" > "$LD_UNIT_DIR/ghostnode-lockdown-fw.service"
    systemctl daemon-reload >/dev/null 2>&1 || true
    systemctl enable ghostnode-lockdown-fw.service >/dev/null 2>&1 || true
}
ld_totmann_start() {   # ld_totmann_start FRIST(Unix-Zeit)
    local frist=$1 when
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then
        when=$(date -u -d "@$frist" '+%Y-%m-%d %H:%M:%S UTC')
        printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-lockdown) – Totmann: ohne „ghostnode lockdown bestaetigen“ wird der Lockdown aufgehoben" \
            "[Unit]" "Description=GhostNode: Lockdown-Totmann" "" "[Service]" "Type=oneshot" "ExecStart=/usr/local/bin/ghostnode lockdown totmann" > "$LD_UNIT_DIR/ghostnode-lockdown-totmann.service"
        printf '%s\n' "# erzeugt von ghostnode-root.sh (Block gn-lockdown)" "[Unit]" "Description=GhostNode: Lockdown-Totmann ($LD_TOTMANN_MIN min)" "" \
            "[Timer]" "OnCalendar=$when" "Persistent=true" "AccuracySec=1s" "" "[Install]" "WantedBy=timers.target" > "$LD_UNIT_DIR/ghostnode-lockdown-totmann.timer"
        systemctl daemon-reload >/dev/null 2>&1 || true
        systemctl enable --now ghostnode-lockdown-totmann.timer >/dev/null 2>&1 || { warn "Lockdown: Totmann-Timer startet nicht"; return 1; }
    else
        command -v setsid >/dev/null 2>&1 || return 1
        setsid sh -c "sleep $(( frist - $(ld_now) + 1 )); /usr/local/bin/ghostnode lockdown totmann" </dev/null >/dev/null 2>&1 207>&- 200>&- &   # Sperren nicht erben
    fi
}
ld_totmann_stop() {
    [ "${HAS_SYSTEMD:-0}" = 1 ] || return 0
    systemctl disable --now ghostnode-lockdown-totmann.timer >/dev/null 2>&1 || true
    rm -f "$LD_UNIT_DIR/ghostnode-lockdown-totmann.timer" "$LD_UNIT_DIR/ghostnode-lockdown-totmann.service"
    systemctl daemon-reload >/dev/null 2>&1 || true
}
ld_json_write() {   # /var/lib/ghostnode/lockdown.json – root:<Web-Gruppe> 0640, atomar; ohne Ports (nur für die Webseite)
    local d a=false b=false s=0; d=$(dirname "$LD_JSON")
    [ -d "$d" ] || install -d -m 0750 -o root -g "${APP_USER:-root}" "$d" 2>/dev/null || install -d -m 0750 "$d"
    ld_active && a=true; [ "$(ld_get BESTAETIGT)" = 1 ] && b=true; s=$(ld_get SEIT); s=${s:-0}
    printf '{"v":1,"aktiv":%s,"seit":%s,"bestaetigt":%s,"vpn_wand":%s,"time":%s}\n' "$a" "$s" "$b" "$a" "$(ld_now)" > "$LD_JSON.tmp"
    chown "root:${APP_USER:-root}" "$LD_JSON.tmp" 2>/dev/null || true
    chmod 0640 "$LD_JSON.tmp"; mv -f "$LD_JSON.tmp" "$LD_JSON"
    if declare -F dsk_lockdown_sync >/dev/null; then dsk_lockdown_sync || true; fi   # 🖥 GhostDesktop (Block gn-desktop): im Lockdown RDP aus, danach nur zurück, wenn er an war
}

# ---------------------------------------------------------------- an / aus / bestätigen / Totmann
LD_ON_RUN=0
ld_on_guard() {   # Strg+C, Sitzungsabbruch (HUP), kill oder ein Fehler (set -e) mitten in „an“ → alles zurück, nie ein halber Lockdown
    local rc=${1:-1}
    [ "$LD_ON_RUN" = 1 ] || return 0
    LD_ON_RUN=0; trap '' INT TERM HUP PIPE
    ld_log "an abgebrochen (Code $rc) – zurückgerollt"
    ld_off rollback >/dev/null 2>&1 || true
    { echo "  ✖ Lockdown: abgebrochen – alles zurückgerollt (Firewall, sshd, nginx, Wartung wie vorher)." >&2; } 2>/dev/null || true
}
ld_on_arm() {   # ab der ersten Änderung: jeder Abbruch rollt zurück (auch ein toter Terminal-Ausgang → echo scheitert → set -e → EXIT)
    # EXIT-Trap: „ghostnode lockdown“ läuft nie unter zs_start (install/update) – sonst gäbe es dort schon einen EXIT-Trap
    LD_ON_RUN=1
    trap 'ld_on_guard 130; exit 130' INT
    trap 'ld_on_guard 143; exit 143' TERM
    trap 'ld_on_guard 129; exit 129' HUP
    trap 'ld_on_guard $?' EXIT
}
ld_on_end() { LD_ON_RUN=0; trap - INT TERM HUP EXIT; }   # fertig (oder schon selbst zurückgerollt): Wächter ab
ld_on() {   # ld_on [PORT] → 0 = Lockdown aktiv
    local want=${1:-} neu alt ext wg web=0 frist rc
    if ld_active; then ok "Lockdown ist schon an (seit $(date -d "@$(ld_get SEIT)" '+%d.%m. %H:%M' 2>/dev/null)) – Regeln werden erneuert."; ld_reapply; return $?; fi
    command -v iptables >/dev/null 2>&1 || { warn "Lockdown: iptables fehlt – nichts geändert."; return 1; }
    command -v sshd >/dev/null 2>&1 || { warn "Lockdown: sshd fehlt – nichts geändert."; return 1; }
    alt=$(ld_ssh_ports); [ -n "$alt" ] || { warn "Lockdown: aktuelle SSH-Ports unbekannt (sshd -T) – nichts geändert."; return 1; }
    ext=$(ld_ext_ifs); [ -n "$ext" ] || { warn "Lockdown: äußere Schnittstelle nicht gefunden (ip route) – nichts geändert."; return 1; }
    wg=$(ld_wg_port)
    neu=$(ld_pick_port "$want") || { warn "Lockdown: Port ${want:-?} ist ungültig oder belegt (1024–65535, nicht 80/443/WireGuard/alter SSH-Port) – nichts geändert."; return 1; }
    [ -n "$neu" ] || { warn "Lockdown: kein freier Port gefunden – nichts geändert."; return 1; }
    step "🚨 Lockdown an"
    ld_on_arm
    ld_log "an: neuer SSH-Port $neu, alt $alt, außen $ext, WireGuard ${wg:-–}"
    ld_set AKTIV=0 BESTAETIGT=0 "SEIT=$(ld_now)" "NEU_PORT=$neu" "ALT_PORTS=$alt" "EXT=$ext" "WG_PORT=${wg:-}" WEB=0 WEBMODUS=0 WARTUNG_VORHER_GESETZT=0
    ld_ssh_apply "$neu" $alt || { ld_log "an fehlgeschlagen (sshd) – zurückgerollt"; ld_off rollback; ld_on_end; return 1; }
    rc=0; ld_nginx_apply || rc=$?
    case "$rc" in 0) web=1 ;; 3) web=3 ;; *) web=0 ;; esac
    ld_set "WEB=$([ "$web" = 0 ] && echo 0 || echo 1)" "WEBMODUS=$web"
    ld_fw_write
    if ! "$LD_FW" up; then ld_log "an fehlgeschlagen (Firewall) – zurückgerollt"; warn "Lockdown: Firewall-Regeln ließen sich nicht setzen – alles zurückgerollt."; ld_off rollback; ld_on_end; return 1; fi
    ld_f2b_apply "$neu" "$alt"
    ok "Firewall: nur noch SSH $neu (+ alt $alt bis zur Bestätigung), WireGuard ${wg:-–}, $([ "$web" = 0 ] && echo '80/443 verworfen' || echo '80/443 → 503-Seite'); alles andere eingehend verworfen"
    ld_units_write
    frist=$(( $(ld_now) + LD_TOTMANN_MIN * 60 ))
    ld_set AKTIV=1 "FRIST=$frist"
    if ! ld_totmann_start "$frist"; then ld_log "an fehlgeschlagen (Totmann) – zurückgerollt"; warn "Lockdown: ohne Totmann zu riskant – alles zurückgerollt."; ld_off rollback; ld_on_end; return 1; fi
    ld_maint_on
    ld_json_write
    ld_log "an: aktiv, Totmann bis $(date -d "@$frist" '+%H:%M:%S')"
    echo
    echo "  ╔══════════════════════════════════════════════════════════╗"
    printf '  ║   NEUER SSH-PORT:  %-38s║\n' "$neu"
    echo "  ╚══════════════════════════════════════════════════════════╝"
    echo "  JETZT in einer ZWEITEN Sitzung testen (diese hier offen lassen):"
    echo "      ssh -p $neu root@<server>"
    echo "  und dort ausführen:   ghostnode lockdown bestaetigen"
    echo "  Ohne Bestätigung wird der Lockdown in $LD_TOTMANN_MIN Minuten ($(date -d "@$frist" '+%H:%M:%S')) automatisch AUFGEHOBEN."
    echo "  Erst nach der Bestätigung wird der alte Port ($alt) geschlossen. Hetzner-Cloud-Firewall? Dort Port $neu/tcp freigeben!"
    ld_on_end   # erst wenn der Port sichtbar ausgegeben ist – bricht die Sitzung vorher ab, wird zurückgerollt
}
ld_reapply() {   # Regeln/Dateien aus dem Zustand erneuern (idempotent) – „an“ bei aktivem Lockdown, „update“, Neustart
    ld_active || return 0
    local alt neu rc=0; neu=$(ld_get NEU_PORT); alt=$(ld_get ALT_PORTS)
    [ -n "$neu" ] && [ -n "$alt" ] && [ -n "$(ld_get EXT)" ] || { warn "Lockdown: Zustand unvollständig ($LD_STATE) – bitte: ghostnode lockdown aus"; return 1; }
    # sshd muss den neuen Port weiter nehmen (Update, Hand-Änderung an sshd_config, gelöschter Drop-in) – sonst wäre nach der Bestätigung
    # nur ein Port offen, auf dem niemand lauscht → ausgesperrt. Erst neu anlegen; klappt das nicht, den alten Port wieder öffnen.
    if [ ! -f "$LD_SSHD" ] || [[ " $(ld_ssh_ports) " != *" $neu "* ]]; then rm -f "$LD_SSHD"; ld_ssh_apply "$neu" $alt || rc=1; fi
    if [ "$(ld_get BESTAETIGT)" = 1 ] && ! ld_ssh_listening "$neu"; then
        ld_set BESTAETIGT=0
        ld_log "sshd lauscht nicht auf Port $neu – alter Port $alt wieder offen (Schutz vor Aussperren)"
        warn "Lockdown: sshd lauscht nicht mehr auf Port $neu – alter SSH-Port ($alt) ist zum Schutz vor dem Aussperren wieder offen. Prüfen (sshd -t), dann über Port $neu: ghostnode lockdown bestaetigen"
        rc=1
    fi
    # immer neu versuchen: ist nginx inzwischen wieder heil, kommt auch eine vorher verworfene 503-Seite zurück
    local w=0; ld_nginx_apply || w=$?; case "$w" in 0) ld_set WEB=1 WEBMODUS=1 ;; 3) ld_set WEB=1 WEBMODUS=3 ;; *) ld_set WEB=0 WEBMODUS=0 ;; esac
    ld_fw_write
    "$LD_FW" up || { warn "Lockdown: Firewall-Regeln ließen sich nicht erneuern – ghostnode lockdown status"; rc=1; }
    ld_f2b_apply "$neu" "$alt"
    ld_units_write
    if [ "$(ld_get BESTAETIGT)" != 1 ] && [ -n "$(ld_get FRIST)" ] && [ "$(ld_get FRIST)" -le "$(ld_now)" ]; then ld_totmann; return $?; fi
    ld_json_write
    [ "$rc" = 0 ] && ok "Lockdown aktiv: Regeln erneuert (SSH $neu, WireGuard $(ld_get WG_PORT), $([ "$(ld_get WEB)" = 1 ] && echo '80/443 → 503' || echo '80/443 verworfen'))"
    return "$rc"
}
ld_off() {   # ld_off [GRUND] – alles exakt zurück; läuft auch bei halbem Zustand (Rückrollen)
    local why=${1:-aus}
    [ -f "$LD_STATE" ] || [ -e "$LD_FW" ] || [ -e "$LD_SSHD" ] || [ -e "$(ld_nginx_avail)" ] || [ -e "$LD_F2B" ] || ld_fw_left || { ok "Lockdown ist aus – nichts zu tun."; ld_json_write; return 0; }
    step "Lockdown aus ($why)"
    ld_totmann_stop
    # Skript fehlt, Regeln aber nicht (Hand-Löschung, halber Lauf): Aufräum-Skript neu erzeugen – „down“ findet alles über den Kommentar
    if [ ! -x "$LD_FW" ] && ld_fw_left; then install -d -m 0755 "$(dirname "$LD_FW")"; ld_fw_text "" 0 "" 0 "" 0 > "$LD_FW"; chmod 0700 "$LD_FW"; fi
    if [ -x "$LD_FW" ]; then "$LD_FW" down || warn "Lockdown: Firewall-Regeln nicht vollständig entfernt – iptables -t mangle -S | grep $LD_MARK"; fi
    if [ "${HAS_SYSTEMD:-0}" = 1 ]; then systemctl disable ghostnode-lockdown-fw.service >/dev/null 2>&1 || true; rm -f "$LD_UNIT_DIR/ghostnode-lockdown-fw.service"; systemctl daemon-reload >/dev/null 2>&1 || true; fi
    rm -f "$LD_FW"
    ld_nginx_remove
    ld_f2b_remove
    ld_ssh_remove
    ld_maint_restore
    rm -f "$LD_STATE"
    ld_json_write
    ld_log "aus ($why)"
    ok "Lockdown aufgehoben: Firewall, sshd und Webserver wie vorher"
}
ld_ssh_port_of_session() { [ -n "${SSH_CONNECTION:-}" ] && awk '{print $4}' <<<"$SSH_CONNECTION"; }
ld_vpn_ip() {   # ld_vpn_ip ADRESSE → 0 = Adresse im GhostVPN (gn0) – eine Anmeldung darüber beweist nicht, dass der Port VON AUSSEN erreichbar ist
    case "$1" in "${VPN_NET4_P:-10.77.0}".*|"${VPN_NET6_P:-fd47:6e76:706e:}":*|::ffff:"${VPN_NET4_P:-10.77.0}".*) return 0 ;; esac; return 1
}
ld_proc_cmd() { tr '\0' ' ' < "/proc/$1/cmdline" 2>/dev/null || true; }   # Tests ersetzen die Funktion
ld_ssh_authed_on() {   # ld_ssh_authed_on PORT → 0 = eine ANGEMELDETE SSH-Sitzung von außen läuft über PORT (nicht nur eine offene TCP-Verbindung)
    local _q1 _q2 loc _peer procs pid
    while read -r _q1 _q2 loc _peer procs; do
        ld_vpn_ip "${loc%:*}" && continue; ld_vpn_ip "$(tr -d '[]' <<<"${loc%:*}")" && continue
        for pid in $(grep -oE 'pid=[0-9]+' <<<"$procs" | cut -d= -f2); do
            # angemeldet: „sshd: BENUTZER@pts/N“ bzw. „…@notty“ (OpenSSH ≥ 9.8: „sshd-session: …“); vorher nur „[priv]“, „[net]“, „[preauth]“
            [[ "$(ld_proc_cmd "$pid")" =~ ^sshd(-session)?:\ [^\ ]+@(pts/[0-9]+|notty) ]] && return 0
        done
    done < <({ ss -tnpH state established "( sport = :$1 )" 2>/dev/null || true; })
    return 1
}
ld_confirm() {
    ld_active || { warn "Lockdown ist nicht an."; return 1; }
    local neu p; neu=$(ld_get NEU_PORT)
    if [ "$(ld_get BESTAETIGT)" = 1 ]; then ok "Schon bestätigt – alter SSH-Port ist zu."; return 0; fi
    p=$(ld_ssh_port_of_session || true)
    if [ -n "$p" ] && [ "$p" != "$neu" ]; then
        warn "Diese Sitzung läuft über Port $p. Bitte über den NEUEN Port anmelden (ssh -p $neu …) und dort bestätigen."; return 1
    fi
    if [ -n "$p" ] && ld_vpn_ip "$(awk '{print $3}' <<<"$SSH_CONNECTION")"; then
        warn "Diese Sitzung kommt über GhostVPN – das zeigt nicht, dass Port $neu von außen erreichbar ist. Bitte über die öffentliche Adresse anmelden (ssh -p $neu …) und dort bestätigen."; return 1
    fi
    # ohne SSH_CONNECTION (z. B. nach sudo): nur eine ANGEMELDETE Sitzung von außen zählt – eine bloße TCP-Verbindung kann auch ein Angreifer öffnen
    if [ -z "$p" ] && ! ld_ssh_authed_on "$neu"; then
        warn "Keine angemeldete Sitzung über Port $neu gefunden. Bitte über den NEUEN Port anmelden (ssh -p $neu …) und dort bestätigen."; return 1
    fi
    ld_totmann_stop
    ld_set BESTAETIGT=1 FRIST=
    ld_fw_write
    "$LD_FW" up || { warn "Lockdown: alter Port ließ sich nicht schließen – ghostnode lockdown status"; return 1; }
    ld_json_write
    ld_log "bestaetigt über Port $neu – alter Port $(ld_get ALT_PORTS) zu"
    ok "Bestätigt: alter SSH-Port ($(ld_get ALT_PORTS)) ist jetzt zu. SSH nur noch über Port $neu."
}
ld_totmann() {   # vom Timer: nur wenn aktiv, unbestätigt und die Frist abgelaufen ist
    ld_active || return 0
    [ "$(ld_get BESTAETIGT)" = 1 ] && return 0
    local f; f=$(ld_get FRIST); [ -n "$f" ] || return 0
    [ "$(ld_now)" -ge "$f" ] || return 0
    ld_log "Totmann: keine Bestätigung bis $(date -d "@$f" '+%H:%M:%S') – hebe auf"
    ld_off totmann
}
ld_status() {
    if ! ld_active; then
        if [ -f "$LD_STATE" ] || ld_fw_left; then echo "  Lockdown: ⚠ HALB (abgebrochener Lauf?) – aufräumen: ghostnode lockdown aus"; else echo "  Lockdown: aus"; fi
        return 0
    fi
    local f b r; f=$(ld_get FRIST); b=$(ld_get BESTAETIGT)
    echo "  Lockdown:       AN seit $(date -d "@$(ld_get SEIT)" '+%d.%m.%Y %H:%M:%S' 2>/dev/null)"
    echo "  SSH-Port neu:   $(ld_get NEU_PORT)   (alt: $(ld_get ALT_PORTS) – $([ "$b" = 1 ] && echo zu || echo 'noch offen'))"
    echo "  WireGuard:      $(ld_get WG_PORT | sed 's/^$/–/')/udp offen · äußere Schnittstelle(n): $(ld_get EXT)"
    echo "  Web 80/443:     $([ "$(ld_get WEB)" = 1 ] && echo '503-Seite für jeden Host' || echo 'verworfen')"
    if [ "$b" = 1 ]; then echo "  Totmann:        bestätigt"
    elif [ -n "$f" ]; then r=$(( f - $(ld_now) )); (( r < 0 )) && r=0; printf '  Totmann:        %d:%02d min bis zur automatischen Aufhebung – „ghostnode lockdown bestaetigen“ über Port %s\n' $((r / 60)) $((r % 60)) "$(ld_get NEU_PORT)"; fi
    if [ -x "$LD_FW" ] && "$LD_FW" check; then echo "  Firewall:       Regeln stehen"; else echo "  Firewall:       ⚠ Regeln FEHLEN – ghostnode lockdown an (erneuert)"; fi
}
ld_auto() {   # install/update: aktiven Lockdown nie still aufheben – Regeln wieder ganz nach oben, nichts öffnen
    ld_active || return 0
    # eigene Sperre auch hier: update hält die globale Sperre, „lockdown an/bestaetigen“ nicht – ohne sie liefen zwei „fw up“ ineinander
    ( ld_lock weich || { warn "Lockdown: ein anderer Lockdown-Befehl läuft – Regeln nicht erneuert (danach: ghostnode lockdown an)"; exit 0; }
      ld_reapply ) || warn "Lockdown: Regeln nach dem Update nicht vollständig erneuert – ghostnode lockdown status"
}
ld_lock() {   # ld_lock [weich] – eigene Sperre (nie hinter einem langen Update warten – Notfall); weich = 1 statt Abbruch
    command -v flock >/dev/null 2>&1 || return 0
    exec 207>"$LD_LOCK" || return 0
    flock -w 30 207 && return 0
    [ "${1:-}" = weich ] && return 1
    die "Lockdown: ein anderer Lockdown-Befehl läuft noch ($LD_LOCK)."
}
cmd_lockdown() {
    local sub=${ARGS[0]:-status} a port='' ja=${YES:-0} x
    for a in "${ARGS[@]:1}"; do
        case "$a" in
            --port=*) port=${a#--port=} ;;
            --ja|--yes|-y) ja=1 ;;
            *) die "Unbekannte Option für lockdown: $a (Hilfe: ghostnode hilfe)" ;;
        esac
    done
    case "$sub" in
        status|'') ld_status ;;
        an|on|ein)
            if [ "$ja" != 1 ]; then
                [ -t 0 ] || die "Ohne Terminal nur mit --ja."
                echo "  Lockdown: SSH bekommt einen neuen Port, die Firewall lässt nur noch SSH + GhostVPN durch, die Webseite zeigt 503."
                read -r -p "  Zum Auslösen LOCKDOWN tippen: " x
                [ "$x" = LOCKDOWN ] || die "Abgebrochen."
            fi
            ld_lock; ld_on "$port" ;;
        aus|off) ld_lock
            if [ "$ja" != 1 ] && ld_active; then
                [ -t 0 ] || die "Ohne Terminal nur mit --ja."
                read -r -p "  Lockdown aufheben? (ja/nein) " x; [ "$x" = ja ] || die "Abgebrochen."
            fi
            ld_off aus ;;
        bestaetigen|bestätigen|confirm) ld_lock; ld_confirm ;;
        totmann) ld_lock; ld_totmann ;;
        *) die "Aufruf: ghostnode lockdown an|aus|status|bestaetigen [--port=N] [--ja]" ;;
    esac
}
# <<< gn-lockdown
