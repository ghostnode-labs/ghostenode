# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-vpn: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-vpn (🛡 GhostVPN: WireGuard auf diesem Server – Tests: tools/tests/vpn_root_test.sh, tools/tests/ghostvpn_test.php)
# Eigene Umsetzung (Besitzerin 2026-12-18, #89). Gelesen, nichts übernommen: wg(8), wg-quick(8), WireGuard-Whitepaper („Cryptokey Routing“),
# ufw(8), iptables-extensions(8) (comment, conntrack), systemd.path(5). Programme: wireguard-tools (GPL-2.0, Debian/Ubuntu-Paket, nur
# aufgerufen), qrencode (LGPL-2.1+, Paket, nur aufgerufen) – siehe docs/third-party.md. Keine fremden Panels.
#   Netz   Schnittstelle gn0, IPv4 10.77.0.0/24 (Server .1, Profil „split“ .2–.127, „voll“ .128–.254), IPv6 fd47:6e76:706e::/64 (Server ::1,
#          Peer ::<letztes Oktett hex>) – fest, gleich in inc/modules/ghostvpn.php. Port UDP (Standard 51820, „install --port=N“).
#   Peer   je Gerät einer (eigener Schlüssel + vorab geteilter Schlüssel), gebunden an EIN Webseiten-Konto (Besitzerin, RootAdmin, SuperAdmin –
#          geprüft über tools/vpn.php konto). Profil split: nur das GhostNode-Netz + die öffentliche Adresse dieses Servers (Zentrale über das
#          VPN); voll: gesamter Verkehr (NAT nur für .128/25 bzw. ::80/121 – split-Geräte werden nie weitergeleitet).
#   Schlüssel  privat nur in /etc/wireguard/gn0.conf und $VPN_DIR (0700/0600 root); erzeugt mit „wg genkey“ über eine Pipe – nie in argv,
#          nie in Protokollen. Konfiguration/QR nur auf der Konsole (nur im Terminal: „peer add“, „peer qr“).
#   Webseite  /var/lib/ghostnode/vpn.json (root:<Web-Gruppe> 0640) OHNE Schlüssel: Name, Konto, Adressen, Profil, letzter Handshake. Entzug in
#          der Zentrale wirkt dort sofort; die Webseite legt eine Datei in $VPN_SPOOL ab → systemd-Pfad-Einheit → „ghostnode vpn sync“ (eigene
#          Sperre) holt die entzogenen Schlüssel aus der Datenbank (tools/vpn.php entzogen) und trennt sie (wg set … remove). Alle 2 min zusätzlich.
#   Konsole  „vpn wand aus|an“, „vpn notfallcode“, „vpn schutz …“ – root genügt (Besitzerin 2026-12-18, Nachtrag 2): ohne Rückfrage, mit Audit
#          und Mail an die Besitzerin (tools/vpn.php).
VPN_IF=gn0
VPN_NET4_P=10.77.0
VPN_NET6_P=fd47:6e76:706e:
VPN_CONF=${VPN_CONF:-$CONF_DIR/vpn.conf}
VPN_DIR=${VPN_DIR:-$CONF_DIR/vpn}
VPN_WG_DIR=${VPN_WG_DIR:-/etc/wireguard}
VPN_JSON=${VPN_JSON:-/var/lib/ghostnode/vpn.json}
VPN_SPOOL=${VPN_SPOOL:-/var/lib/ghostnode/vpn-entzug}
VPN_FW=${VPN_FW:-/usr/local/sbin/ghostnode-vpn-fw}
VPN_UNIT_DIR=${VPN_UNIT_DIR:-/etc/systemd/system}
VPN_SYSCTL=${VPN_SYSCTL:-/etc/sysctl.d/90-ghostnode-vpn.conf}
VPN_LOCK=${VPN_LOCK:-/run/ghostnode-vpn.lock}
VPN_MARK=gn-vpn
VPN_NAME_RX='^[a-z0-9][a-z0-9-]{0,31}$'

vpn_wg_conf() { printf '%s' "$VPN_WG_DIR/$VPN_IF.conf"; }
vpn_installed() { [ -f "$(vpn_wg_conf)" ] && [ -f "$VPN_CONF" ]; }
vpn_web() { (cd /tmp && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/vpn.php" "$@"); }   # Tests ersetzen die Funktion
vpn_conf_get() {   # vpn_conf_get KEY → Wert (nur geprüfte Formen; die Datei wird nie ausgeführt)
    [ -f "$VPN_CONF" ] || return 0
    local v; v=$(sed -n "s/^$1='\([^'\\\\]*\)'\$/\1/p" "$VPN_CONF" | tail -n 1)
    case "$1" in
        VPN_PORT) [[ "$v" =~ ^[0-9]{2,5}$ ]] && (( v >= 1024 && v <= 65535 )) && printf '%s' "$v" ;;
        VPN_EXT_IF) [[ "$v" =~ ^[A-Za-z0-9._-]{1,15}$ ]] && printf '%s' "$v" ;;
        VPN_ENDPOINT) [[ "$v" =~ ^[A-Za-z0-9.:-]{1,253}$ ]] && printf '%s' "$v" ;;
        VPN_DNS) [[ "$v" =~ ^[0-9A-Fa-f.:,\ ]{0,120}$ ]] && printf '%s' "$v" ;;
    esac
}
vpn_conf_write() {   # vpn_conf_write PORT EXT_IF ENDPOINT DNS
    install -d -m 0750 "$CONF_DIR"
    { echo "# erzeugt von ghostnode-root.sh (ghostnode vpn install) – GhostVPN, kein Geheimnis; ändern: ghostnode vpn install --port=… --dns=… --endpoint=…"
      printf "VPN_PORT='%s'\nVPN_EXT_IF='%s'\nVPN_ENDPOINT='%s'\nVPN_DNS='%s'\n" "$1" "$2" "$3" "$4"; } > "$VPN_CONF.tmp"
    chmod 0640 "$VPN_CONF.tmp"; mv -f "$VPN_CONF.tmp" "$VPN_CONF"
}
vpn_ext_if() { ip -4 route show default 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="dev") {print $(i+1); exit}}'; }
vpn_public_ip6() { { ip -6 route get 2001:4860:4860::8888 2>/dev/null || true; } | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -1 || true; }   # Server ohne IPv6-Route: leer statt Abbruch (set -e/pipefail)
vpn_name_ok() { [[ "${1:-}" =~ $VPN_NAME_RX ]]; }
vpn_key_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw048]=$ ]]; }

# ---------------------------------------------------------------- Peers (Dateien in $VPN_DIR/peers, 0600 root)
vpn_peer_file() { printf '%s' "$VPN_DIR/peers/$1.peer"; }
vpn_peer_get() {   # vpn_peer_get NAME KEY → Wert (geprüft)
    local f; f=$(vpn_peer_file "$1"); [ -f "$f" ] || return 0
    local v; v=$(sed -n "s/^$2='\([^'\\\\]*\)'\$/\1/p" "$f" | tail -n 1)
    case "$2" in
        PUB) vpn_key_ok "$v" && printf '%s' "$v" ;;
        IP4) [[ "$v" =~ ^10\.77\.0\.([0-9]{1,3})$ ]] && (( BASH_REMATCH[1] >= 2 && BASH_REMATCH[1] <= 254 )) && printf '%s' "$v" ;;
        IP6) [[ "$v" =~ ^fd47:6e76:706e::[0-9a-f]{1,2}$ ]] && printf '%s' "$v" ;;
        PROFIL) [[ "$v" =~ ^(split|voll)$ ]] && printf '%s' "$v" ;;
        KONTO_ID|CREATED) [[ "$v" =~ ^[0-9]{1,11}$ ]] && printf '%s' "$v" ;;
        KONTO) [[ "$v" =~ ^[^\'[:cntrl:]]{1,40}$ ]] && printf '%s' "$v" ;;
        NETZ) vpn_netz_ok "$v" && printf '%s' "$v" ;;
    esac
}
vpn_netz_ok() {   # privates IPv4-Heimnetz hinter einem Gerät (z. B. Telefon-Relay, „ghostnode telefon“): 10/8, 172.16/12 oder 192.168/16, Länge 16–30, nie das GhostVPN-Netz
    local a b c d l
    [[ "${1:-}" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})/([0-9]{1,2})$ ]] || return 1
    a=$((10#${BASH_REMATCH[1]})); b=$((10#${BASH_REMATCH[2]})); c=$((10#${BASH_REMATCH[3]})); d=$((10#${BASH_REMATCH[4]})); l=$((10#${BASH_REMATCH[5]}))
    (( a <= 255 && b <= 255 && c <= 255 && d <= 255 && l >= 16 && l <= 30 )) || return 1
    [ "$a.$b.$c" = "$VPN_NET4_P" ] && return 1
    (( a == 10 || (a == 172 && b >= 16 && b <= 31) || (a == 192 && b == 168) )) || return 1
    # Netzadresse (Host-Bits 0) und keine Überschneidung mit dem GhostVPN-Netz 10.77.0.0/24
    local ip=$(( (a << 24) | (b << 16) | (c << 8) | d )) mask=$(( (0xFFFFFFFF << (32 - l)) & 0xFFFFFFFF ))
    (( (ip & mask) == ip )) || return 1
    local v=$(( (10 << 24) | (77 << 16) ))
    (( (v & mask) != (ip & mask) )) || return 1
    return 0
}
vpn_peer_names() { local f; for f in "$VPN_DIR"/peers/*.peer; do [ -f "$f" ] || continue; f=${f##*/}; f=${f%.peer}; vpn_name_ok "$f" && echo "$f"; done; }
vpn_ip_alloc() {   # vpn_ip_alloc PROFIL → freie letzte Zahl (split 2–127, voll 128–254) oder leer
    local lo=2 hi=127 n x used=" "
    [ "$1" = voll ] && { lo=128; hi=254; }
    for n in $(vpn_peer_names); do x=$(vpn_peer_get "$n" IP4); [ -n "$x" ] && used+="${x##*.} "; done
    for ((n = lo; n <= hi; n++)); do [[ "$used" == *" $n "* ]] || { echo "$n"; return 0; }; done
}

# ---------------------------------------------------------------- Server-Konfiguration
vpn_wg_text() {   # Server-Konfiguration (enthält private Schlüssel → nur 0600 root)
    local port=$1 n pub psk ip4 ip6 netz
    echo "# erzeugt von ghostnode-root.sh (Block gn-vpn) – nicht von Hand ändern: ghostnode vpn peer add|remove"
    echo "[Interface]"
    echo "Address = $VPN_NET4_P.1/24, ${VPN_NET6_P}:1/64"
    echo "ListenPort = $port"
    echo "PrivateKey = $(cat "$VPN_DIR/server.key")"
    # Firewall-Regeln nicht per PostUp/PostDown: Ubuntus AppArmor-Profil „wg-quick“ (ab 26.04) verbietet das Ausführen eigener Skripte.
    # Stattdessen eigene Einheit ghostnode-vpn-fw.service, die wg-quick@gn0 VOR dem Start verlangt (Requires/After) – fail closed wie vorher.
    for n in $(vpn_peer_names); do
        pub=$(vpn_peer_get "$n" PUB); ip4=$(vpn_peer_get "$n" IP4); ip6=$(vpn_peer_get "$n" IP6)
        [ -n "$pub" ] && [ -n "$ip4" ] || continue
        psk=$(cat "$VPN_DIR/peers/$n.psk" 2>/dev/null || true)
        echo; echo "[Peer]"; echo "# $n"
        echo "PublicKey = $pub"
        vpn_key_ok "$psk" && echo "PresharedKey = $psk"
        netz=$(vpn_peer_get "$n" NETZ)
        echo "AllowedIPs = $ip4/32${ip6:+, $ip6/128}${netz:+, $netz}"
    done
}
vpn_wg_write() {   # Server-Konfiguration neu schreiben (atomar, 0600) – nur bei Änderung; 0 = geschrieben/aktuell
    local f new port; f=$(vpn_wg_conf); port=$(vpn_conf_get VPN_PORT); port=${port:-51820}
    install -d -m 0700 "$VPN_WG_DIR"
    new=$(umask 077; vpn_wg_text "$port")
    if [ -f "$f" ] && [ "$(cat "$f")" = "$new" ]; then return 0; fi
    (umask 077; printf '%s\n' "$new" > "$f.tmp") && chmod 0600 "$f.tmp" && mv -f "$f.tmp" "$f"
}
vpn_wg_up() { ip link show "$VPN_IF" >/dev/null 2>&1; }
vpn_wg_apply() {   # laufende Schnittstelle an die Datei angleichen (Peers ohne Neustart) – ohne Schnittstelle: starten
    if vpn_wg_up; then wg syncconf "$VPN_IF" <(wg-quick strip "$VPN_IF") || { warn "GhostVPN: wg syncconf fehlgeschlagen – ghostnode vpn status"; return 1; }
    else svc enable "wg-quick@$VPN_IF" >/dev/null 2>&1 || true; svc restart "wg-quick@$VPN_IF" || { warn "GhostVPN: wg-quick@$VPN_IF startet nicht – journalctl -u wg-quick@$VPN_IF"; return 1; }; fi
}
vpn_fw_text() {   # Weiterleitung/NAT nur für „voll“ (.128/25 bzw. ::80/121), alles andere aus gn0 wird nie weitergeleitet
    local ext=$1
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (Block gn-vpn) – GhostVPN: Weiterleitung nur für Geräte mit Profil „voll“ (NAT über $ext). Aufruf: ghostnode-vpn-fw.service (up/down).
set -u
V4=$VPN_NET4_P.128/25; V6=${VPN_NET6_P}:80/121; EXT=$ext; M=$VPN_MARK
del() { for t in iptables ip6tables; do command -v \$t >/dev/null 2>&1 || continue; for tb in filter nat; do
          \$t -t \$tb -S 2>/dev/null | grep -- "--comment \$M" | sed 's/^-A /-D /' | while read -r r; do eval "\$t -t \$tb \$r" 2>/dev/null; done; done; done; }
case "\${1:-}" in
  up) del
      # nie NEUE Verbindungen über den Server INS VPN (z. B. aus Docker-Containern zu den Geräten) – nur Antworten (RELATED,ESTABLISHED)
      iptables -I FORWARD 1 -o $VPN_IF -m conntrack ! --ctstate RELATED,ESTABLISHED -m comment --comment \$M -j DROP
      iptables -S DOCKER-USER >/dev/null 2>&1 && iptables -I DOCKER-USER 1 -o $VPN_IF -m conntrack ! --ctstate RELATED,ESTABLISHED -m comment --comment \$M -j DROP
      iptables -I FORWARD 1 -i $VPN_IF -m comment --comment \$M -j DROP
      iptables -I FORWARD 1 -i $VPN_IF -s \$V4 -o \$EXT -m comment --comment \$M -j ACCEPT
      iptables -I FORWARD 1 -o $VPN_IF -m conntrack --ctstate RELATED,ESTABLISHED -m comment --comment \$M -j ACCEPT
      iptables -t nat -A POSTROUTING -s \$V4 -o \$EXT -m comment --comment \$M -j MASQUERADE
      if command -v ip6tables >/dev/null 2>&1; then
        ip6tables -I FORWARD 1 -o $VPN_IF -m conntrack ! --ctstate RELATED,ESTABLISHED -m comment --comment \$M -j DROP
        ip6tables -S DOCKER-USER >/dev/null 2>&1 && ip6tables -I DOCKER-USER 1 -o $VPN_IF -m conntrack ! --ctstate RELATED,ESTABLISHED -m comment --comment \$M -j DROP
        ip6tables -I FORWARD 1 -i $VPN_IF -m comment --comment \$M -j DROP
        ip6tables -I FORWARD 1 -i $VPN_IF -s \$V6 -o \$EXT -m comment --comment \$M -j ACCEPT
        ip6tables -I FORWARD 1 -o $VPN_IF -m conntrack --ctstate RELATED,ESTABLISHED -m comment --comment \$M -j ACCEPT
        ip6tables -t nat -A POSTROUTING -s \$V6 -o \$EXT -m comment --comment \$M -j MASQUERADE 2>/dev/null || true
      fi ;;
  down) del ;;
  *) echo "Aufruf: \$0 up|down" >&2; exit 2 ;;
esac
exit 0
EOF
}
vpn_sysctl_text() {   # Weiterleitung an; accept_ra=2 auf der äußeren Schnittstelle, damit IPv6-Router-Anzeigen trotz Weiterleitung gelten
    echo "# erzeugt von ghostnode-root.sh (Block gn-vpn) – GhostVPN Profil „voll“"
    echo "net.ipv4.ip_forward = 1"
    echo "net.ipv6.conf.all.forwarding = 1"
    echo "net.ipv6.conf.$1.accept_ra = 2"
}
vpn_units_text() {   # vpn_units_text NAME → Inhalt der systemd-Einheit
    case "$1" in
        service) printf '%s\n' '[Unit]' 'Description=GhostVPN: Abgleich (entzogene Geräte trennen, Stand für die Webseite)' '' '[Service]' 'Type=oneshot' "ExecStart=/usr/local/bin/ghostnode vpn sync" ;;
        path) printf '%s\n' '[Unit]' 'Description=GhostVPN: Entzug aus der Zentrale sofort abgleichen' '' '[Path]' "PathExistsGlob=$VPN_SPOOL/*.entzug" 'Unit=ghostnode-vpn-sync.service' '' '[Install]' 'WantedBy=multi-user.target' ;;
        timer) printf '%s\n' '[Unit]' 'Description=GhostVPN: Abgleich alle 2 Minuten' '' '[Timer]' 'OnBootSec=2min' 'OnUnitActiveSec=2min' 'Unit=ghostnode-vpn-sync.service' '' '[Install]' 'WantedBy=timers.target' ;;
        fw) printf '%s\n' '[Unit]' 'Description=GhostVPN: Weiterleitung/NAT nur für Profil „voll“ (Regeln vor dem Tunnel)' "Before=wg-quick@$VPN_IF.service" "PartOf=wg-quick@$VPN_IF.service" '' '[Service]' 'Type=oneshot' 'RemainAfterExit=yes' "ExecStart=$VPN_FW up" "ExecStop=$VPN_FW down" '' '[Install]' "WantedBy=wg-quick@$VPN_IF.service" ;;
        dropin) printf '%s\n' '# erzeugt von ghostnode-root.sh (Block gn-vpn) – Tunnel startet nur, wenn die Firewall-Regeln stehen' '[Unit]' 'Requires=ghostnode-vpn-fw.service' 'After=ghostnode-vpn-fw.service' ;;
    esac
}
vpn_fw_units_write() {   # Einheit ghostnode-vpn-fw.service + Drop-in für wg-quick@gn0 schreiben (idempotent)
    vpn_units_text fw > "$VPN_UNIT_DIR/ghostnode-vpn-fw.service"
    install -d -m 0755 "$VPN_UNIT_DIR/wg-quick@$VPN_IF.service.d"
    vpn_units_text dropin > "$VPN_UNIT_DIR/wg-quick@$VPN_IF.service.d/ghostnode-vpn-fw.conf"
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then systemctl daemon-reload >/dev/null 2>&1 || true; systemctl enable ghostnode-vpn-fw.service >/dev/null 2>&1 || true; fi
}
vpn_ufw_apply() {   # vpn_ufw_apply PORT – UDP-Port frei (Kommentar gn-vpn); ufw fehlt → Hinweis
    local -a w
    command -v ufw >/dev/null 2>&1 || { warn "GhostVPN: ufw fehlt – UDP $1 bitte selbst freigeben (ghostnode update --only=fw richtet ufw ein)."; return 0; }
    ufw show added 2>/dev/null | grep -qF -- "comment '$VPN_MARK WireGuard'" && ufw show added 2>/dev/null | grep -qF -- "allow $1/udp" && return 0
    local l; while IFS= read -r l; do [ -n "$l" ] || continue; read -ra w <<<"${l% comment *}"; ufw delete "${w[@]}" >/dev/null 2>&1 || true; done < <(ufw show added 2>/dev/null | sed -n 's/^ufw //p' | grep -F -- "$VPN_MARK WireGuard" || true)
    ufw allow "$1/udp" comment "$VPN_MARK WireGuard" >/dev/null 2>&1 || { warn "GhostVPN: ufw-Regel für UDP $1 ließ sich nicht setzen"; return 1; }
    ok "ufw: UDP $1 frei (WireGuard)"
}
vpn_ufw_remove() {
    local -a w
    command -v ufw >/dev/null 2>&1 || return 0
    local l; while IFS= read -r l; do [ -n "$l" ] || continue; read -ra w <<<"${l% comment *}"; ufw delete "${w[@]}" >/dev/null 2>&1 || true; done < <(ufw show added 2>/dev/null | sed -n 's/^ufw //p' | grep -F -- "$VPN_MARK WireGuard" || true)
}

# ---------------------------------------------------------------- Stand für die Webseite (ohne Schlüssel)
vpn_json_write() {   # /var/lib/ghostnode/vpn.json – root:<Web-Gruppe> 0640, atomar
    local n hs="" inst=false port d; port=$(vpn_conf_get VPN_PORT); d=$(dirname "$VPN_JSON")
    vpn_installed && inst=true
    if vpn_wg_up; then hs=$(wg show "$VPN_IF" latest-handshakes 2>/dev/null || true); fi
    # Ordner nur anlegen, nie umstellen: „install -d -m“ setzt auch bei vorhandenem Ordner die Rechte – /var/lib/ghostnode ist root:<Web> 0750
    [ -d "$d" ] || install -d -m 0750 -o root -g "${APP_USER:-root}" "$d" 2>/dev/null || install -d -m 0750 "$d"
    {
        printf '{"v":1,"installed":%s,"time":%s,"port":%s,"endpoint":"%s","peers":[' "$inst" "$(date +%s)" "${port:-0}" "$(vpn_conf_get VPN_ENDPOINT)"
        local first=1 pub t
        for n in $(vpn_peer_names); do
            pub=$(vpn_peer_get "$n" PUB); [ -n "$pub" ] || continue
            t=$(awk -v k="$pub" '$1 == k {print $2}' <<<"$hs"); [[ "$t" =~ ^[0-9]+$ ]] || t=0
            [ "$first" = 1 ] || printf ','; first=0
            printf '{"name":"%s","konto_id":%s,"konto":"%s","ip4":"%s","ip6":"%s","profil":"%s","pub":"%s","created":%s,"handshake":%s}' \
                "$n" "$(vpn_peer_get "$n" KONTO_ID)" "$(vpn_peer_get "$n" KONTO | sed 's/[\\"]//g')" "$(vpn_peer_get "$n" IP4)" "$(vpn_peer_get "$n" IP6)" \
                "$(vpn_peer_get "$n" PROFIL)" "$pub" "$(vpn_peer_get "$n" CREATED)" "$t"
        done
        printf ']}\n'
    } > "$VPN_JSON.tmp"
    chown "root:${APP_USER:-root}" "$VPN_JSON.tmp" 2>/dev/null || true
    chmod 0640 "$VPN_JSON.tmp"; mv -f "$VPN_JSON.tmp" "$VPN_JSON"
}

# ---------------------------------------------------------------- Befehle
vpn_install() {   # ghostnode vpn install [--port=N] [--dns=IP[,IP]] [--endpoint=NAME]
    local port dns endpoint ext a
    port=$(vpn_conf_get VPN_PORT); dns=$(vpn_conf_get VPN_DNS); endpoint=$(vpn_conf_get VPN_ENDPOINT)
    for a in "${ARGS[@]}"; do case "$a" in
        --port=*) port=${a#--port=} ;; --dns=*) dns=${a#--dns=} ;; --endpoint=*) endpoint=${a#--endpoint=} ;; esac; done
    port=${port:-51820}; endpoint=${endpoint:-${DOMAIN:-}}
    [[ "$port" =~ ^[0-9]{4,5}$ ]] && (( port >= 1024 && port <= 65535 )) || { die "Port: 1024–65535 (UDP)"; return 1; }
    [[ "$dns" =~ ^[0-9A-Fa-f.:,]{0,120}$ ]] || { die "DNS: IP-Adressen mit Komma getrennt (z. B. --dns=9.9.9.9) oder leer"; return 1; }
    [[ "$endpoint" =~ ^[A-Za-z0-9.:-]{1,253}$ ]] || { die "Endpunkt fehlt – ghostnode vpn install --endpoint=vpn.example.org"; return 1; }
    ext=$(vpn_ext_if); [ -n "$ext" ] || { die "Keine Standard-Route gefunden (äußere Schnittstelle unbekannt)."; return 1; }
    step "GhostVPN einrichten (WireGuard, UDP $port)"
    if ! command -v wg >/dev/null 2>&1 || ! command -v qrencode >/dev/null 2>&1; then
        apt-get install -y -qq wireguard-tools qrencode >/dev/null || { die "Pakete wireguard-tools/qrencode ließen sich nicht installieren."; return 1; }
    fi
    install -d -m 0700 "$VPN_DIR" "$VPN_DIR/peers" "$VPN_DIR/clients"
    if [ ! -s "$VPN_DIR/server.key" ]; then (umask 077; wg genkey > "$VPN_DIR/server.key"); ok "Server-Schlüssel erzeugt ($VPN_DIR/server.key, 0600)"; fi
    chmod 0600 "$VPN_DIR/server.key"
    vpn_conf_write "$port" "$ext" "$endpoint" "$dns"
    vpn_fw_text "$ext" > "$VPN_FW.tmp" && chmod 0700 "$VPN_FW.tmp" && mv -f "$VPN_FW.tmp" "$VPN_FW"
    vpn_sysctl_text "$ext" > "$VPN_SYSCTL"; sysctl -q -p "$VPN_SYSCTL" >/dev/null 2>&1 || warn "GhostVPN: sysctl (Weiterleitung) nicht übernommen – Profil „voll“ geht erst nach Neustart"
    install -d -m 0770 -o root -g "${APP_USER:-root}" "$VPN_SPOOL" 2>/dev/null || install -d -m 0770 "$VPN_SPOOL"
    local u; for u in service path timer; do vpn_units_text "$u" > "$VPN_UNIT_DIR/ghostnode-vpn-sync.$u"; done
    vpn_fw_units_write
    vpn_wg_write
    vpn_ufw_apply "$port"
    if [ "${HAS_SYSTEMD:-1}" = 1 ]; then
        systemctl daemon-reload >/dev/null 2>&1 || true
        systemctl enable --now ghostnode-vpn-sync.path ghostnode-vpn-sync.timer >/dev/null 2>&1 || warn "GhostVPN: Abgleich-Einheiten nicht gestartet"
    fi
    vpn_wg_apply || return 1
    vpn_json_write
    ok "GhostVPN läuft: $VPN_IF, $VPN_NET4_P.0/24 + ${VPN_NET6_P}:/64, Endpunkt $endpoint:$port"
    echo "  Nächster Schritt (je Gerät): ghostnode vpn peer add NAME --konto=BENUTZER --profil=split|voll"
}
vpn_peer_add() {   # ghostnode vpn peer add NAME --konto=BENUTZER [--profil=split|voll] [--netz=192.168.2.0/24]
    local name=$1 konto='' profil=split netz='' a out kid kname art last ip4 ip6 priv pub psk srv port endpoint dns allowed f pub6
    for a in "${ARGS[@]}"; do case "$a" in --konto=*) konto=${a#--konto=} ;; --profil=*) profil=${a#--profil=} ;; --netz=*) netz=${a#--netz=} ;; esac; done
    [ -z "$netz" ] || vpn_netz_ok "$netz" || { die "--netz: privates Heimnetz wie 192.168.2.0/24 (Länge 16–30, Netzadresse, nicht das GhostVPN-Netz)"; return 1; }
    vpn_installed || { die "GhostVPN ist nicht eingerichtet – zuerst: ghostnode vpn install"; return 1; }
    vpn_name_ok "$name" || { die "Name: 1–32 Zeichen a-z, 0-9, „-“ (z. B. handy-anna)"; return 1; }
    [ ! -e "$(vpn_peer_file "$name")" ] || { die "Gerät „$name“ gibt es schon (ghostnode vpn peer list)."; return 1; }
    [[ "$profil" =~ ^(split|voll)$ ]] || { die "Profil: split (nur GhostNode) oder voll (gesamter Verkehr)"; return 1; }
    [[ "$konto" =~ ^@?[^[:space:][:cntrl:]\'\"]{1,40}$ ]] || { die "Aufruf: ghostnode vpn peer add NAME --konto=BENUTZER [--profil=split|voll]"; return 1; }
    out=$(vpn_web konto "${konto#@}") || { die "Konto nicht geeignet (siehe oben) – nur Besitzerin, RootAdmin, SuperAdmin mit 2FA."; return 1; }
    IFS=$'\t' read -r kid kname art <<<"$out"
    [[ "$kid" =~ ^[0-9]{1,11}$ ]] && [[ "$art" =~ ^(besitzerin|rootadmin|superadmin)$ ]] || { die "Antwort der Webseite unerwartet."; return 1; }
    last=$(vpn_ip_alloc "$profil"); [ -n "$last" ] || { die "Keine freie Adresse mehr im Profil „$profil“."; return 1; }
    ip4="$VPN_NET4_P.$last"; ip6="${VPN_NET6_P}:$(printf '%x' "$last")"
    priv=$(wg genkey); pub=$(printf '%s' "$priv" | wg pubkey); psk=$(wg genpsk)
    vpn_key_ok "$pub" && vpn_key_ok "$psk" || { unset priv psk; die "Schlüssel ließen sich nicht erzeugen."; return 1; }
    srv=$(wg pubkey < "$VPN_DIR/server.key"); port=$(vpn_conf_get VPN_PORT); endpoint=$(vpn_conf_get VPN_ENDPOINT); dns=$(vpn_conf_get VPN_DNS)
    if [ "$profil" = voll ]; then allowed="0.0.0.0/0, ::/0"
    else
        allowed="$VPN_NET4_P.0/24, ${VPN_NET6_P}:/64"
        a=$(public_ip 2>/dev/null || true); [ -n "$a" ] && allowed+=", $a/32"
        pub6=$(vpn_public_ip6); [ -n "$pub6" ] && allowed+=", $pub6/128"
    fi
    f=$(vpn_peer_file "$name")
    (
        umask 077
        printf "# GhostVPN-Gerät (ghostnode vpn peer add) – kein privater Schlüssel\nPUB='%s'\nIP4='%s'\nIP6='%s'\nPROFIL='%s'\nKONTO_ID='%s'\nKONTO='%s'\nCREATED='%s'\n" \
            "$pub" "$ip4" "$ip6" "$profil" "$kid" "$kname" "$(date +%s)" > "$f"
        [ -z "$netz" ] || printf "NETZ='%s'\n" "$netz" >> "$f"
        printf '%s\n' "$psk" > "$VPN_DIR/peers/$name.psk"
        { echo "# GhostVPN – Gerät „$name“ (Konto $kname, Profil $profil) – enthält den privaten Schlüssel: nur auf dieses Gerät, nie weitergeben"
          echo "[Interface]"; echo "PrivateKey = $priv"; echo "Address = $ip4/32, $ip6/128"; [ -n "$dns" ] && echo "DNS = $dns"
          echo; echo "[Peer]"; echo "PublicKey = $srv"; echo "PresharedKey = $psk"; echo "Endpoint = $endpoint:$port"; echo "AllowedIPs = $allowed"; echo "PersistentKeepalive = 25"
        } > "$VPN_DIR/clients/$name.conf"
    )
    unset priv psk
    chmod 0600 "$f" "$VPN_DIR/peers/$name.psk" "$VPN_DIR/clients/$name.conf"
    vpn_wg_write && vpn_wg_apply || warn "GhostVPN: Gerät gespeichert, aber noch nicht aktiv – ghostnode vpn status"
    vpn_json_write
    vpn_web protokoll "Gerät angelegt" "$name · Konto #$kid ($art) · $profil · $ip4" >/dev/null 2>&1 || true
    ok "Gerät „$name“ für $kname ($art): $ip4, Profil $profil"
    if [ -t 1 ]; then echo "  QR-Code für die WireGuard-App (Handy: „+“ → „QR-Code scannen“):"; qrencode -t ansiutf8 < "$VPN_DIR/clients/$name.conf"
    else echo "  QR-Code/Konfiguration nur im Terminal: ghostnode vpn peer qr $name"; fi
    echo "  PC: Datei $VPN_DIR/clients/$name.conf sicher übertragen (z. B. scp) und in der WireGuard-App „Tunnel aus Datei importieren“ – danach dort löschen."
}
vpn_peer_remove() {   # ghostnode vpn peer remove NAME [via]
    local name=$1 via=${2:-Konsole} pub
    vpn_name_ok "$name" && [ -f "$(vpn_peer_file "$name")" ] || { die "Gerät „$name“ gibt es nicht (ghostnode vpn peer list)."; return 1; }
    pub=$(vpn_peer_get "$name" PUB)
    if [ -n "$pub" ] && vpn_wg_up; then wg set "$VPN_IF" peer "$pub" remove || warn "GhostVPN: wg set … remove fehlgeschlagen"; fi
    rm -f "$(vpn_peer_file "$name")" "$VPN_DIR/peers/$name.psk" "$VPN_DIR/clients/$name.conf"
    vpn_wg_write
    vpn_json_write
    vpn_web protokoll "Gerät entfernt" "$name ($via)" >/dev/null 2>&1 || true
    ok "Gerät „$name“ entfernt ($via) – sofort getrennt"
}
vpn_peer_list() {
    local n hs t
    vpn_wg_up && hs=$(wg show "$VPN_IF" latest-handshakes 2>/dev/null || true)
    printf '  %-20s %-20s %-6s %-14s %s\n' GERÄT KONTO PROFIL IPv4 'LETZTER HANDSHAKE'
    for n in $(vpn_peer_names); do
        t=$(awk -v k="$(vpn_peer_get "$n" PUB)" '$1 == k {print $2}' <<<"${hs:-}")
        printf '  %-20s %-20s %-6s %-14s %s\n' "$n" "$(vpn_peer_get "$n" KONTO)" "$(vpn_peer_get "$n" PROFIL)" "$(vpn_peer_get "$n" IP4)" \
            "$([[ "$t" =~ ^[1-9][0-9]*$ ]] && date -d "@$t" '+%d.%m. %H:%M' || echo –)"
    done
}
vpn_peer_qr() {   # nur im Terminal (enthält den privaten Schlüssel)
    local name=$1
    vpn_name_ok "$name" && [ -f "$VPN_DIR/clients/$name.conf" ] || { die "Keine Konfiguration für „$name“."; return 1; }
    [ -t 1 ] || { die "Nur im Terminal (enthält den privaten Schlüssel)."; return 1; }
    qrencode -t ansiutf8 < "$VPN_DIR/clients/$name.conf"
}
vpn_sync() {   # entzogene Geräte trennen + Stand schreiben (eigene Sperre, von der Pfad-Einheit/dem Timer)
    vpn_installed || return 0
    exec 9>"$VPN_LOCK"; flock -w 60 9 || { warn "GhostVPN: Abgleich läuft schon"; return 0; }
    local f revoked n pub
    for f in "$VPN_SPOOL"/*.entzug; do [ -f "$f" ] || [ -L "$f" ] || continue; rm -f -- "$f"; done
    revoked=$(vpn_web entzogen 2>/dev/null) || { warn "GhostVPN: Liste entzogener Geräte nicht lesbar (Webseite)"; vpn_json_write; return 1; }
    for n in $(vpn_peer_names); do
        pub=$(vpn_peer_get "$n" PUB)
        [ -n "$pub" ] && grep -qxF -- "$pub" <<<"$revoked" && vpn_peer_remove "$n" "Entzug in der Zentrale"
    done
    vpn_json_write
    return 0
}
vpn_auto() {   # von install/update: nur wenn eingerichtet – Firewall-Regel, Skripte, Einheiten, Stand (idempotent); Fehler brechen nie ab
    vpn_installed || return 0
    (
        step "GhostVPN"
        local port ext u; port=$(vpn_conf_get VPN_PORT); ext=$(vpn_conf_get VPN_EXT_IF)
        [ -n "$port" ] && [ -n "$ext" ] || { warn "GhostVPN: $VPN_CONF unvollständig – ghostnode vpn install"; exit 1; }
        vpn_fw_text "$ext" > "$VPN_FW.tmp" && chmod 0700 "$VPN_FW.tmp" && mv -f "$VPN_FW.tmp" "$VPN_FW"
        for u in service path timer; do vpn_units_text "$u" > "$VPN_UNIT_DIR/ghostnode-vpn-sync.$u"; done
        vpn_fw_units_write
        vpn_ufw_apply "$port"
        vpn_wg_write && { vpn_wg_up || vpn_wg_apply; }
        if [ "${HAS_SYSTEMD:-1}" = 1 ] && vpn_wg_up; then svc restart ghostnode-vpn-fw >/dev/null 2>&1 || warn "GhostVPN: Firewall-Regeln (ghostnode-vpn-fw) nicht gesetzt – journalctl -u ghostnode-vpn-fw"; fi   # alte Einrichtungen mit PostUp: Regeln jetzt über die Einheit
        vpn_json_write
    ) || warn "GhostVPN: nicht vollständig aktualisiert – ghostnode vpn status"
    return 0
}
vpn_status() {
    if ! vpn_installed; then echo "  GhostVPN: nicht eingerichtet (ghostnode vpn install)"; return 0; fi
    local port; port=$(vpn_conf_get VPN_PORT)
    local dns; dns=$(vpn_conf_get VPN_DNS)
    echo "  GhostVPN: $VPN_IF, UDP $port, Endpunkt $(vpn_conf_get VPN_ENDPOINT), DNS für die Geräte: ${dns:-keiner (Gerät nutzt seinen eigenen)}"
    if vpn_wg_up; then echo "    ✔ Schnittstelle $VPN_IF läuft"; else echo "    ✖ Schnittstelle $VPN_IF läuft nicht – systemctl restart wg-quick@$VPN_IF"; fi
    [ "$(stat -c %a "$(vpn_wg_conf)" 2>/dev/null)" = 600 ] && echo "    ✔ $(vpn_wg_conf) 0600" || echo "    ✖ $(vpn_wg_conf) hat falsche Rechte (chmod 600)"
    if command -v ufw >/dev/null 2>&1 && ufw show added 2>/dev/null | grep -qF -- "$VPN_MARK WireGuard"; then echo "    ✔ ufw: UDP $port frei"; else echo "    ✖ ufw-Regel fehlt – ghostnode vpn install"; fi
    if [ -s "${GN_FRONT_KEY:-$CONF_DIR/front.key}" ] && grep -qsF 'front-nginx.conf;' "${NGINX_SITES_DIR:-/etc/nginx/sites-available}/ghostnode.conf"; then echo "    ✔ Nachweis „über nginx“ eingerichtet (Apache direkt zählt nie als VPN)"
    else echo "    ✖ Nachweis „über nginx“ fehlt – ghostnode update ausführen (bis dahin zählt kein Gerät)"; fi
    echo "  Geräte:"; vpn_peer_list
    echo "  Webseite:"; vpn_web status 2>/dev/null | sed 's/^/    /' || echo "    (nicht lesbar)"
}
vpn_remove() {   # ghostnode vpn remove --ja – Dienst aus, Regeln weg; Schlüssel bleiben in $VPN_DIR (Sicherung), Webseite sieht „nicht eingerichtet“
    [[ " ${ARGS[*]} " == *" --ja "* ]] || { die "GhostVPN abschalten? Alle Geräte werden getrennt. Bestätigen: ghostnode vpn remove --ja"; return 1; }
    step "GhostVPN abschalten"
    svc stop "wg-quick@$VPN_IF" >/dev/null 2>&1 || true; systemctl disable "wg-quick@$VPN_IF" >/dev/null 2>&1 || true
    systemctl disable --now ghostnode-vpn-sync.path ghostnode-vpn-sync.timer >/dev/null 2>&1 || true
    svc stop ghostnode-vpn-fw >/dev/null 2>&1 || true; systemctl disable ghostnode-vpn-fw.service >/dev/null 2>&1 || true
    rm -f "$VPN_UNIT_DIR"/ghostnode-vpn-sync.{service,path,timer} "$VPN_UNIT_DIR/ghostnode-vpn-fw.service" "$VPN_UNIT_DIR/wg-quick@$VPN_IF.service.d/ghostnode-vpn-fw.conf" "$(vpn_wg_conf)" "$VPN_FW" "$VPN_SYSCTL" "$VPN_CONF"
    rmdir "$VPN_UNIT_DIR/wg-quick@$VPN_IF.service.d" 2>/dev/null || true
    vpn_ufw_remove
    vpn_json_write
    ok "GhostVPN aus – Schlüssel und Geräte-Dateien bleiben in $VPN_DIR (löschen von Hand: rm -r $VPN_DIR)"
}
cmd_vpn() {   # ghostnode vpn [status|install|peer add|list|remove|qr|sync|remove|wand aus|an|notfallcode|schutz …]
    local pos=() a h=''
    for a in "${ARGS[@]}"; do case "$a" in --stunden=*) h=${a#--stunden=} ;; -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) vpn_status ;;
        install|einrichten) vpn_install ;;
        peer|geraet|gerät) case "${pos[1]:-list}" in
                add|neu) vpn_peer_add "${pos[2]:-}" ;;
                list|liste) vpn_peer_list ;;
                remove|entfernen) vpn_peer_remove "${pos[2]:-}" ;;
                qr) vpn_peer_qr "${pos[2]:-}" ;;
                *) die "Aufruf: ghostnode vpn peer add NAME --konto=BENUTZER --profil=split|voll | peer list | peer remove NAME | peer qr NAME" ;; esac ;;
        sync|abgleich) vpn_sync ;;
        remove|entfernen) vpn_remove ;;
        wand) case "${pos[1]:-}" in
                aus) [[ -z "$h" || "$h" =~ ^[0-9]{1,3}$ ]] || { die "--stunden=1…168"; return 1; }; vpn_web wand aus ${h:+"$h"} ;;
                an) vpn_web wand an ;;
                *) die "Aufruf: ghostnode vpn wand aus [--stunden=N] | wand an" ;; esac ;;
        notfallcode) [ -t 1 ] || { die "Nur im Terminal (der Code wird nur hier einmal angezeigt)."; return 1; }
            echo "  Einmal-Notfallcode für „🛡 VPN-Wand ausschalten (3FA)“ – sicher aufbewahren (nicht digital neben dem Passwort), gilt genau einmal:"
            vpn_web notfallcode | sed 's/^/    /' ;;
        schutz|modus) case "${pos[1]:-status}" in
                status) vpn_web status ;;
                aus|hinweis|pflicht) vpn_web schutz "${pos[1]}" ;;
                *) die "Aufruf: ghostnode vpn schutz [status|aus|hinweis|pflicht]" ;; esac ;;
        *) die "Aufruf: ghostnode vpn [status|install [--port=N] [--dns=IP] [--endpoint=NAME]|peer add NAME --konto=BENUTZER --profil=split|voll|peer list|peer remove NAME|peer qr NAME|sync|remove --ja|wand aus [--stunden=N]|wand an|notfallcode|schutz aus|hinweis|pflicht]" ;;
    esac
}
# <<< gn-vpn
