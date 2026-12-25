#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2317   # Variablen/Attrappen werden von eval-geladenen Funktionen gelesen bzw. aufgerufen
# Tests für 🚨 Lockdown (Block „gn-lockdown“, Modul 75) – nur Attrappen in einem Wegwerf-Ordner: kein echtes iptables/sshd/systemctl, nichts unter /etc.
#  1. Syntax, shellcheck, Block gefunden
#  2. an: Rückfrage/--ja, Portwahl (zufällig 20000–60999, --port geprüft), sshd-Drop-in (alter Port bleibt), Regelinhalt (nur erwartete Ports),
#     nat-REDIRECT 80/443 → 503-Seite, nginx-Block (nur 503, kein PHP/Proxy), Totmann-Timer, Wartungsmodus, Zustand für die Webseite
#  3. bestaetigen: nur über den neuen Port, schließt den alten Port, Timer weg
#  4. Totmann (Zeit simuliert), aus: alles exakt zurück (Regeln, Ketten, Drop-in, nginx, Wartung wie vorher)
#  5. Rückrollen bei Fehlern (sshd -t, iptables), Idempotenz, update respektiert den Zustand (ld_auto), Einbindung
#  6. echtes nginx (wenn vorhanden): 503 mit Retry-After + no-store für jeden Host
# Aufruf: bash tools/tests/lockdown_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/75-lockdown.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 75)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 75"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 75 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log; : > "$OUT"; ARGV=$T/argv.log; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; APP_USER=ghostnode; WEB_DIR=$T/web; ARGS=(); HAS_SYSTEMD=1; YES=0
LD_JSON=$T/var/lockdown.json; LD_FW=$T/sbin/ghostnode-lockdown-fw; LD_SSHD=$T/ssh/sshd_config.d/01-ghostnode-lockdown.conf; LD_UNIT_DIR=$T/systemd
LD_F2B=$T/f2b/jail.d/zz-ghostnode-lockdown.conf; LD_LOCK=$T/ld.lock; LD_LOG=$T/ld.log; LD_503_FALLBACK=$T/var/lockdown-503.html; LD_LE_LIVE=$T/le
NGINX_SITES_DIR=$T/nginx/avail; NGINX_ENABLED_DIR=$T/nginx/enabled
mkdir -p "$T/sbin" "$LD_UNIT_DIR" "$T/var" "$NGINX_SITES_DIR" "$NGINX_ENABLED_DIR" "$WEB_DIR/errors" "$LD_LE_LIVE/ghostnode" "$LD_LE_LIVE/pixel" "$T/bin"
echo '<html>eigene 503</html>' > "$WEB_DIR/errors/503.html"
for d in ghostnode pixel; do echo x > "$LD_LE_LIVE/$d/fullchain.pem"; echo x > "$LD_LE_LIVE/$d/privkey.pem"; done
eval "$(root_block lockdown)"
declare -F cmd_lockdown ld_on ld_off ld_confirm ld_totmann ld_status ld_auto ld_reapply ld_fw_text ld_nginx_text >/dev/null; t $(( $? == 0 )) "gn-lockdown-Block gefunden"
[ "$LD_STATE" = "$CONF_DIR/lockdown.state" ]; t $(( $? == 0 )) "Zustand in /etc/ghostnode/lockdown.state"

# ---- Attrappen
# iptables/ip6tables als echte Programme (das Firewall-Skript läuft als eigener Prozess): Regeln je Familie/Tabelle in Dateien
cat > "$T/bin/iptables" <<'EOF'
#!/bin/bash
fam=$(basename "$0"); db=$FAKE_IPT/$fam; mkdir -p "$db"; echo "$fam $*" >> "$FAKE_IPT/argv"
if [ -n "${FAKE_IPT_FAIL:-}" ] && [[ "$fam $*" == *"$FAKE_IPT_FAIL"* ]]; then exit 1; fi
tb=filter; if [ "$1" = -t ]; then tb=$2; shift 2; fi
f=$db/$tb; c=$db/$tb.chains; touch "$f" "$c"
op=$1; shift
case "$op" in
  -N) grep -qx "$1" "$c" && exit 1; echo "$1" >> "$c" ;;
  -X) grep -q "^-A $1 " "$f" && exit 1; grep -vx "$1" "$c" > "$c.n"; mv "$c.n" "$c" ;;
  -F) grep -v "^-A $1 " "$f" > "$f.n"; mv "$f.n" "$f" ;;
  -A) echo "-A $*" >> "$f" ;;
  -I) ch=$1; shift; pos=1; [[ "${1:-}" =~ ^[0-9]+$ ]] && { pos=$1; shift; }; r="-A $ch $*"
      awk -v r="$r" -v p="-A $ch " -v pos="$pos" '!d && index($0, p) == 1 && ++n == pos { print r; d = 1 } { print } END { if (!d) print r }' "$f" > "$f.n"; mv "$f.n" "$f" ;;
  -D) r="-A $*"; awk -v r="$r" '!d && $0 == r { d = 1; next } { print } END { exit !d }' "$f" > "$f.n" || { rm -f "$f.n"; exit 1; }; mv "$f.n" "$f" ;;
  -C) grep -qxF -- "-A $*" "$f" ;;
  -S) if [ -n "${1:-}" ]; then grep "^-A $1 " "$f"; else cat "$f"; fi; exit 0 ;;
esac
EOF
chmod +x "$T/bin/iptables"; ln -s iptables "$T/bin/ip6tables"
export FAKE_IPT=$T/ipt; mkdir -p "$FAKE_IPT"; export PATH="$T/bin:$PATH"
ipt_reset() { rm -rf "$FAKE_IPT"; mkdir -p "$FAKE_IPT"; }
ipt_all() { cat "$FAKE_IPT"/*/* 2>/dev/null || true; }
SSHD_MAIN=""; SSHD_T_RC=0
sshd() { echo "sshd $*" >> "$ARGV"
    case "$1" in
        -t) return "$SSHD_T_RC" ;;
        -T) local p; p=$( { printf '%s\n' $SSHD_MAIN; [ -f "$LD_SSHD" ] && sed -n 's/^Port //p' "$LD_SSHD"; } | grep . || true)
            [ -n "$p" ] || p=22   # wie sshd: ohne jede Port-Zeile der Standard 22, sonst nur die genannten
            printf 'port %s\n' $p; echo "passwordauthentication no" ;;
    esac; }
LISTEN=" 22 80 443 51820 "
ss() { echo "ss $*" >> "$ARGV"
    case "$1" in
        -ltnuH) local p; for p in $LISTEN; do echo "tcp LISTEN 0 128 0.0.0.0:$p 0.0.0.0:*"; done ;;
        -ltnH) local port=${2#*:}; port=${port% )}; [ -f "$LD_SSHD" ] && grep -qx "Port $port" "$LD_SSHD" && echo "LISTEN 0 128 0.0.0.0:$port" ;;
        -tnpH) [ "${SS_EST:-0}" = 1 ] && echo "0 0 ${SS_LOCAL:-198.51.100.7}:$(ld_get NEU_PORT) 203.0.113.5:50000 users:((\"sshd\",pid=4711,fd=4),(\"sshd\",pid=4700,fd=4))" ;;
    esac; return 0; }
ip() { echo "ip $*" >> "$ARGV"; case "$*" in "-4 route show default") echo "default via 192.0.2.1 dev eth0" ;; "-6 route show default") echo "default via fe80::1 dev eth0 metric 1024" ;; esac; return 0; }
systemctl() { echo "systemctl $*" >> "$ARGV"; case "$*" in "is-active --quiet ssh.socket") return "${SSH_SOCKET:-1}" ;; esac; return 0; }
svc() { echo "svc $*" >> "$ARGV"; return 0; }
NGINX_T_RC=0; nginx() { echo "nginx $*" >> "$ARGV"; [ "$1" = -t ] && return "$NGINX_T_RC"; return 0; }
openssl() { case "$*" in *"$LD_LE_LIVE/ghostnode/"*) echo "X509v3 Subject Alternative Name:"; echo "    DNS:gn.example.test, DNS:matrix.gn.example.test, DNS:www.gn.example.test" ;;
                         *"$LD_LE_LIVE/pixel/"*) echo "    DNS:pixel.example.test" ;; esac; }
logger() { :; }; sleep() { :; }; chown() { :; }
vpn_installed() { [ "${VPN_ON:-1}" = 1 ]; }; vpn_conf_get() { [ "$1" = VPN_PORT ] && echo 51820; }
want() { return 0; }
install() { command install "$@" 2>/dev/null || { local a=() x skip=0; for x in "$@"; do if [ $skip = 1 ]; then skip=0; continue; fi; case "$x" in -o|-g) skip=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }; }
NOW=1766000000; ld_now() { echo "$NOW"; }
declare -A WEBSET=([maintenance]=0 [maintenance_from]="" [maintenance_until]="")
WEBDB=$T/web.db
web_save() { printf '%s|%s|%s\n' "${WEBSET[maintenance]}" "${WEBSET[maintenance_from]}" "${WEBSET[maintenance_until]}" > "$WEBDB"; }
web_load() { IFS='|' read -r WEBSET[maintenance] WEBSET[maintenance_from] WEBSET[maintenance_until] < "$WEBDB"; }
web_save
ld_web() { web_load; case "$1" in get) printf '%s' "${WEBSET[$2]}" ;; set) WEBSET[$2]=$3; web_save; echo ok ;; esac; }
sed_dports() { grep -oE -- '--dports? [0-9,]+' | awk '{print $2}' | tr ',' '\n' | sort -n | paste -sd ' ' -; }

# ---- 2. Rückfrage, Portprüfung
r=$( ARGS=(an); cmd_lockdown < /dev/null; echo "rc=$?" ); grep -q 'DIE Ohne Terminal nur mit --ja' "$OUT"; t $(( $? == 0 )) "an ohne Terminal und ohne --ja → abgelehnt"
[ ! -e "$LD_STATE" ] && [ -z "$(ipt_all)" ]; t $(( $? == 0 )) "… nichts geändert"
for bad in 80 22 51820 443 999 70000 abc; do
    : > "$OUT"; ( ARGS=(an --port=$bad --ja); cmd_lockdown ) > /dev/null 2>&1
    grep -q 'WARN Lockdown: Port' "$OUT" && [ ! -e "$LD_STATE" ] && [ ! -e "$LD_SSHD" ]; t $(( $? == 0 )) "--port=$bad → abgelehnt, nichts geändert"
done
LISTEN=" 22 80 443 30000 "; : > "$OUT"; ( ARGS=(an --port=30000 --ja); cmd_lockdown ) > /dev/null 2>&1; grep -q 'WARN Lockdown: Port 30000' "$OUT"; t $(( $? == 0 )) "--port belegt → abgelehnt"
LISTEN=" 22 80 443 51820 "
ok_rand=1; for _ in 1 2 3 4 5 6 7 8; do p=$(ld_pick_port); [[ "$p" =~ ^[0-9]+$ ]] && (( p >= 20000 && p <= 60999 )) || ok_rand=0; done; t "$ok_rand" "zufälliger Port im Bereich 20000–60999"
( ARGS=(an --unsinn); cmd_lockdown ) > /dev/null 2>&1; grep -q 'DIE Unbekannte Option für lockdown' "$OUT"; t $(( $? == 0 )) "unbekannte Option → abgelehnt"

# ---- 2. an
: > "$OUT"; : > "$ARGV"; ipt_reset
ARGS=(an --port=40404 --ja); ( cmd_lockdown ) > "$T/an.out" 2>&1; rc=$?
t $(( rc == 0 )) "an --port=40404 --ja läuft ($(grep -E 'DIE|WARN' "$OUT" | head -2 | tr '\n' ' '))"
grep -q 'NEUER SSH-PORT:  40404' "$T/an.out" && grep -q 'ghostnode lockdown bestaetigen' "$T/an.out" && grep -q '10 Minuten' "$T/an.out"; t $(( $? == 0 )) "neuer Port groß angezeigt, Anleitung zweite Sitzung + Totmann"
[ "$(stat -c %a "$LD_STATE")" = 600 ] && [ "$(ld_get AKTIV)" = 1 ] && [ "$(ld_get NEU_PORT)" = 40404 ] && [ "$(ld_get ALT_PORTS)" = 22 ] && [ "$(ld_get EXT)" = eth0 ] && [ "$(ld_get WG_PORT)" = 51820 ] && [ "$(ld_get FRIST)" = $((NOW + 600)) ]
t $(( $? == 0 )) "Zustand 0600: aktiv, Ports, Schnittstelle, Frist +10 min"
printf 'Port 22\nPort 40404\n' | diff -q - <(grep '^Port' "$LD_SSHD") >/dev/null; t $(( $? == 0 )) "sshd-Drop-in: alter Port 22 ausdrücklich + neuer Port (ohne Port in sshd_config)"
grep -q 'sshd -t' "$ARGV"; t $(( $? == 0 )) "sshd -t vor dem Neuladen"
M=$FAKE_IPT/iptables/mangle; M6=$FAKE_IPT/ip6tables/mangle
[ "$(grep "^-A PREROUTING" "$M" | head -1)" = "-A PREROUTING -i eth0 -m comment --comment gn-lockdown -j GN-LOCKDOWN" ] && [ "$(grep "^-A PREROUTING" "$M6" | head -1)" = "-A PREROUTING -i eth0 -m comment --comment gn-lockdown -j GN-LOCKDOWN" ]
t $(( $? == 0 )) "mangle PREROUTING: Sprung in GN-LOCKDOWN ganz oben (IPv4 + IPv6)"
[ "$(grep '^-A GN-LOCKDOWN' "$M" | sed_dports)" = "22 68 80 443 40404 51820" ]; t $(( $? == 0 )) "IPv4: nur erwartete Ports (SSH alt+neu, DHCP, 80/443, WireGuard) – $(grep '^-A GN-LOCKDOWN' "$M" | sed_dports)"
[ "$(grep '^-A GN-LOCKDOWN' "$M6" | sed_dports)" = "22 80 443 546 40404 51820" ]; t $(( $? == 0 )) "IPv6: nur erwartete Ports – $(grep '^-A GN-LOCKDOWN' "$M6" | sed_dports)"
[ "$(grep '^-A GN-LOCKDOWN' "$M" | tail -1)" = "-A GN-LOCKDOWN -j DROP" ] && [ "$(grep '^-A GN-LOCKDOWN' "$M" | head -1)" = "-A GN-LOCKDOWN -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN" ]
t $(( $? == 0 )) "Kette: zuerst bestehende Verbindungen (laufende Sitzung bleibt), zuletzt DROP"
grep -q -- '-p udp --dport 51820 -j RETURN' "$M" && grep -q -- '-p tcp -m multiport --dports 80,443 -j RETURN' "$M" && grep -q -- '--icmp-type echo-request -m limit' "$M" && grep -q -- '-p ipv6-icmp -j RETURN' "$M6"
t $(( $? == 0 )) "WireGuard UDP, 80/443, Ping begrenzt, IPv6-Nachbarerkennung"
N=$FAKE_IPT/iptables/nat
grep -qx -- '-A PREROUTING -i eth0 -p tcp --dport 80 -m comment --comment gn-lockdown -j REDIRECT --to-ports 18503' "$N" && grep -qx -- '-A PREROUTING -i eth0 -p tcp --dport 443 -m comment --comment gn-lockdown -j REDIRECT --to-ports 18504' "$N"
t $(( $? == 0 )) "nat: 80/443 von außen → 503-Seite (REDIRECT 18503/18504)"
F=$FAKE_IPT/iptables/filter
grep -qx -- '-A INPUT -p tcp --dport 40404 -m conntrack --ctstate NEW -m comment --comment gn-lockdown -j ACCEPT' "$F" && grep -qx -- '-A INPUT -p tcp -m multiport --dports 18503,18504 -m conntrack --ctstate DNAT -m comment --comment gn-lockdown -j ACCEPT' "$F" && [ "$(wc -l < "$F")" = 2 ]
t $(( $? == 0 )) "filter INPUT: nur neuer SSH-Port + umgelenkte 503-Ports (nur DNAT)"
! grep -q -- '-o ' "$M" "$F" "$N"; t $(( $? == 0 )) "ausgehend wird nichts blockiert"
sh -n "$LD_FW" && [ "$(stat -c %a "$LD_FW")" = 700 ]; t $(( $? == 0 )) "Firewall-Skript: sh -n, 0700"
NG=$NGINX_SITES_DIR/ghostnode-lockdown.conf
[ -L "$NGINX_ENABLED_DIR/ghostnode-lockdown.conf" ] && grep -q 'listen 18503 default_server;' "$NG" && grep -q 'listen 18504 ssl default_server;' "$NG" && grep -q 'server_name gn.example.test matrix.gn.example.test www.gn.example.test;' "$NG" && grep -q 'server_name pixel.example.test;' "$NG"
t $(( $? == 0 )) "nginx: 503-Block für 80 + 443, je Zertifikat seine Namen"
! grep -qE 'proxy_pass|fastcgi|php|upstream|uwsgi' "$NG" && grep -q 'return 503;' "$NG" && grep -q 'add_header Retry-After 600 always;' "$NG" && grep -q 'add_header Cache-Control "no-store" always;' "$NG" && grep -q "alias $WEB_DIR/errors/503.html;" "$NG"
t $(( $? == 0 )) "nginx: nur statische 503 (kein PHP/Proxy), Retry-After, no-store, eigene Fehlerseite errors/503.html"
grep -q 'nginx -t' "$ARGV" && grep -q 'svc reload nginx' "$ARGV"; t $(( $? == 0 )) "nginx -t vor dem Neuladen"
TM=$LD_UNIT_DIR/ghostnode-lockdown-totmann.timer
grep -qx "OnCalendar=$(date -u -d "@$((NOW + 600))" '+%Y-%m-%d %H:%M:%S UTC')" "$TM" && grep -qx 'Persistent=true' "$TM" && grep -qx 'ExecStart=/usr/local/bin/ghostnode lockdown totmann' "$LD_UNIT_DIR/ghostnode-lockdown-totmann.service" && grep -q 'systemctl enable --now ghostnode-lockdown-totmann.timer' "$ARGV"
t $(( $? == 0 )) "Totmann: Timer mit fester Uhrzeit (+10 min), Persistent (überlebt Sitzungsende/Neustart)"
grep -qx "ExecStart=$LD_FW up" "$LD_UNIT_DIR/ghostnode-lockdown-fw.service" && grep -qx 'Before=network-pre.target' "$LD_UNIT_DIR/ghostnode-lockdown-fw.service" && grep -q 'systemctl enable ghostnode-lockdown-fw.service' "$ARGV"
t $(( $? == 0 )) "Firewall nach Neustart: eigene Einheit vor dem Netz"
web_load; [ "${WEBSET[maintenance]}" = 1 ] && [ "$(ld_get WARTUNG_VORHER)" = 0 ]; t $(( $? == 0 )) "Webseite: Wartungsmodus an, vorheriger Wert gemerkt"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["v"]==1 and d["aktiv"] is True and d["bestaetigt"] is False and d["vpn_wand"] is True and "port" not in json.dumps(d)' "$LD_JSON" && [ "$(stat -c %a "$LD_JSON")" = 640 ]
t $(( $? == 0 )) "lockdown.json für die Webseite: aktiv, VPN-Wand, ohne Ports, 0640"
grep -q 'an: neuer SSH-Port 40404' "$LD_LOG" && grep -q 'an: aktiv' "$LD_LOG" && [ "$(stat -c %a "$LD_LOG")" = 600 ]; t $(( $? == 0 )) "Protokoll geschrieben (0600, enthält Ports)"
ARGS=(status); cmd_lockdown > "$T/st.out" 2>&1
grep -q 'AN seit' "$T/st.out" && grep -q 'SSH-Port neu:   40404' "$T/st.out" && grep -q 'noch offen' "$T/st.out" && grep -q '10:00 min' "$T/st.out" && grep -q 'Regeln stehen' "$T/st.out"
t $(( $? == 0 )) "status: an, Port, alter Port offen, Totmann-Restzeit, Regeln stehen"

# ---- Idempotenz
B=$(ipt_all | sort); : > "$OUT"; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1
[ "$(ipt_all | sort)" = "$B" ] && [ "$(ld_get NEU_PORT)" = 40404 ] && grep -q 'OK Lockdown ist schon an' "$OUT"; t $(( $? == 0 )) "an zweimal: gleicher Port, keine doppelten Regeln"
"$LD_FW" up; [ "$(ipt_all | sort)" = "$B" ]; t $(( $? == 0 )) "Firewall-Skript up zweimal: gleiche Regeln"

# ---- update respektiert den Zustand: ufw/Docker räumen auf, „firewall auf“ öffnet etwas → ld_auto stellt die Kette wieder ganz oben her
"$LD_FW" down; iptables -A INPUT -p tcp --dport 8080 -j ACCEPT; iptables -t mangle -A PREROUTING -j MARK --set-mark 1
: > "$OUT"; ld_auto
[ "$(grep "^-A PREROUTING" "$M" | head -1)" = "-A PREROUTING -i eth0 -m comment --comment gn-lockdown -j GN-LOCKDOWN" ] && ld_active && "$LD_FW" check; t $(( $? == 0 )) "update (ld_auto): Regeln wieder ganz oben, Lockdown bleibt an"
grep -qx -- '-A GN-LOCKDOWN -j DROP' "$M" && ! grep -q 'dport 8080' "$M"; t $(( $? == 0 )) "… fremde ACCEPT-Regel in INPUT überholt die Kette nicht (mangle vor filter)"
src=$(awk '/^    update\)$/,/^        check_all ;;$/' "$RSRC")
grep -q '^        ld_auto' <<<"$src" && [ "$(grep -n 'ld_auto' <<<"$src" | cut -d: -f1)" -gt "$(grep -n 'fw_sync' <<<"$src" | tail -1 | cut -d: -f1)" ] && [ "$(grep -n 'ld_auto' <<<"$src" | cut -d: -f1)" -gt "$(grep -n 'setup_firewall' <<<"$src" | tail -1 | cut -d: -f1)" ]
t $(( $? == 0 )) "update: ld_auto nach setup_firewall/fw_sync/vpn_auto"
awk '/^# >>> gn-lockdown/ {s=1} /^# <<< gn-lockdown/ {s=0; next} !s' "$RSRC" | grep -v '^[[:space:]]*#' > "$T/ohne_ld"; grep -c 'ld_auto' "$T/ohne_ld" > /dev/null && ! grep -qE '(^|[^_a-z])ld_(off|totmann|confirm)\b' "$T/ohne_ld"
t $(( $? == 0 )) "nur lockdown aus/Totmann/Rückrollen heben auf (nie update)"

# ---- 3. bestätigen
: > "$OUT"; SSH_CONNECTION="203.0.113.5 50000 198.51.100.7 22"; ld_confirm; t $(( $? != 0 )) "bestaetigen aus der alten Sitzung (Port 22) → abgelehnt"
[ "$(ld_get BESTAETIGT)" = 0 ] && grep -q -- '--dport 22 -j RETURN' "$M"; t $(( $? == 0 )) "… alter Port bleibt offen"
unset SSH_CONNECTION; SS_EST=0; ld_confirm; t $(( $? != 0 )) "ohne SSH_CONNECTION und ohne Verbindung über den neuen Port → abgelehnt"
PROC_CMD="sshd: unknown [priv]"; ld_proc_cmd() { case "$1" in 4711) echo "$PROC_CMD" ;; 4700) echo "sshd: /usr/sbin/sshd -D [listener]" ;; esac; }
SS_EST=1; ld_confirm; t $(( $? != 0 )) "ohne SSH_CONNECTION: bloße TCP-Verbindung (noch nicht angemeldet, z. B. Angreifer) zählt nicht"
PROC_CMD="sshd-session: root@pts/3"; SS_LOCAL=10.77.0.1; ld_confirm; t $(( $? != 0 )) "ohne SSH_CONNECTION: angemeldete Sitzung nur über GhostVPN zählt nicht"
SSH_CONNECTION="10.77.0.2 50000 10.77.0.1 40404"; ld_confirm; t $(( $? != 0 )) "bestaetigen über GhostVPN (gn0) → abgelehnt (beweist nicht, dass der Port von außen offen ist)"
[ "$(ld_get BESTAETIGT)" = 0 ] && grep -q -- '--dport 22 -j RETURN' "$M"; t $(( $? == 0 )) "… alter Port bleibt offen"
unset SSH_CONNECTION SS_LOCAL; SS_EST=1; ld_authed_ok=0; ld_ssh_authed_on 40404 && ld_authed_ok=1; t "$ld_authed_ok" "ohne SSH_CONNECTION (sudo): angemeldete Sitzung von außen über den neuen Port wird erkannt"
PROC_CMD="sshd: root@notty"; ld_authed_ok=0; ld_ssh_authed_on 40404 && ld_authed_ok=1; t "$ld_authed_ok" "… auch „root@notty“ (alte OpenSSH-Schreibweise)"
SS_EST=0
SSH_CONNECTION="203.0.113.5 50000 198.51.100.7 40404"; : > "$ARGV"; ARGS=(bestaetigen); ( cmd_lockdown ) > /dev/null 2>&1; t $(( $? == 0 )) "bestaetigen über Port 40404"
[ "$(ld_get BESTAETIGT)" = 1 ] && ! grep -q -- '--dport 22 ' "$M" && ! grep -q -- '--dport 22 ' "$M6" && grep -q -- '--dport 40404 -j RETURN' "$M"; t $(( $? == 0 )) "alter Port 22 jetzt zu (IPv4 + IPv6), neuer offen"
[ ! -e "$TM" ] && grep -q 'systemctl disable --now ghostnode-lockdown-totmann.timer' "$ARGV"; t $(( $? == 0 )) "Totmann-Timer entfernt"
NOW=$((NOW + 3600)); ld_totmann; ld_active; t $(( $? == 0 )) "Totmann nach Bestätigung: bleibt an"
python3 -c 'import json,sys; assert json.load(open(sys.argv[1]))["bestaetigt"] is True' "$LD_JSON"; t $(( $? == 0 )) "lockdown.json: bestätigt"
# das echte Script läuft mit „set -Eeuo pipefail“: leere Werte (FRIST nach der Bestätigung) dürfen nichts abbrechen
( set -Eeuo pipefail; ARGS=(status); cmd_lockdown ) > "$T/st2.out" 2>&1; rc=$?
(( rc == 0 )) && grep -q 'Totmann:        bestätigt' "$T/st2.out" && grep -q 'Regeln stehen' "$T/st2.out"; t $(( $? == 0 )) "status nach der Bestätigung unter set -e (rc=$rc)"
# nach der Bestätigung verliert sshd den neuen Port (Drop-in weg) → update legt ihn wieder an; geht das nicht → alter Port wieder offen
rm -f "$LD_SSHD"; : > "$OUT"; ld_auto
grep -qx 'Port 40404' "$LD_SSHD" && [ "$(ld_get BESTAETIGT)" = 1 ] && ! grep -q -- '--dport 22 ' "$M"; t $(( $? == 0 )) "update nach Bestätigung, Drop-in fehlte: neuer Port wieder da, alter bleibt zu"
rm -f "$LD_SSHD"; SSHD_T_RC=1; : > "$OUT"; ld_auto; SSHD_T_RC=0
[ "$(ld_get BESTAETIGT)" = 0 ] && grep -q -- '--dport 22 -j RETURN' "$M" && grep -q 'WARN Lockdown: sshd lauscht nicht mehr auf Port 40404' "$OUT"; t $(( $? == 0 )) "… sshd nimmt den neuen Port nicht → alter Port wieder offen (nie ausgesperrt)"
ld_auto; SSH_CONNECTION="203.0.113.5 50000 198.51.100.7 40404"; ld_confirm > /dev/null; unset SSH_CONNECTION
[ "$(ld_get BESTAETIGT)" = 1 ] && grep -qx 'Port 40404' "$LD_SSHD" && ! grep -q -- '--dport 22 ' "$M"; t $(( $? == 0 )) "… danach erneut bestätigt: alter Port wieder zu"
unset SSH_CONNECTION

# ---- aus: alles exakt zurück
WEBSET[maintenance]=1; web_save
: > "$OUT"; ( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; t $(( $? == 0 )) "aus --ja"
[ -z "$(ipt_all | grep -v -e 'dport 8080' -e 'set-mark')" ] && ! grep -q GN-LOCKDOWN "$FAKE_IPT"/*/*.chains; t $(( $? == 0 )) "aus: alle Lockdown-Regeln + Kette weg (fremde Regeln bleiben)"
[ ! -e "$LD_SSHD" ] && [ ! -e "$NG" ] && [ ! -L "$NGINX_ENABLED_DIR/ghostnode-lockdown.conf" ] && [ ! -e "$LD_FW" ] && [ ! -e "$LD_STATE" ] && [ ! -e "$LD_UNIT_DIR/ghostnode-lockdown-fw.service" ]
t $(( $? == 0 )) "aus: Drop-in, nginx-Block, Skript, Einheit, Zustand entfernt"
web_load; [ "${WEBSET[maintenance]}" = 0 ]; t $(( $? == 0 )) "aus: Wartungsmodus wie vorher (aus)"
python3 -c 'import json,sys; assert json.load(open(sys.argv[1]))["aktiv"] is False' "$LD_JSON"; t $(( $? == 0 )) "lockdown.json: aus"
: > "$OUT"; ( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; grep -q 'OK Lockdown ist aus – nichts zu tun' "$OUT"; t $(( $? == 0 )) "aus zweimal: nichts zu tun"
ARGS=(status); cmd_lockdown | grep -q 'Lockdown: aus'; t $(( $? == 0 )) "status: aus"

# ---- Wartung war vorher schon an (mit Zeitfenster) → bleibt so; sshd mit ausdrücklichem Port in sshd_config
ipt_reset; WEBSET=([maintenance]=1 [maintenance_from]="2026-12-19T10:00" [maintenance_until]="2026-12-20T10:00"); web_save
SSHD_MAIN="2222"; LISTEN=" 2222 80 443 "
( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; t $(( $? == 0 )) "an (zufälliger Port, sshd_config mit Port 2222)"
NP=$(ld_get NEU_PORT); [ "$(grep -c '^Port' "$LD_SSHD")" = 1 ] && grep -qx "Port $NP" "$LD_SSHD" && [ "$(ld_get ALT_PORTS)" = 2222 ]; t $(( $? == 0 )) "Drop-in nur mit neuem Port (Port 2222 aus sshd_config bleibt)"
web_load; [ "${WEBSET[maintenance]}" = 1 ] && [ -z "${WEBSET[maintenance_from]}" ] && [ -z "${WEBSET[maintenance_until]}" ]; t $(( $? == 0 )) "Wartung im Lockdown ohne Zeitfenster (gilt sofort und dauerhaft)"
# ---- Totmann (Zeit simuliert)
NOW=$((NOW + 300)); ld_totmann; ld_active; t $(( $? == 0 )) "Totmann vor Ablauf: nichts"
NOW=$((NOW + 301)); : > "$OUT"; ARGS=(totmann); ( cmd_lockdown ) > /dev/null 2>&1
! ld_active && [ -z "$(ipt_all)" ] && [ ! -e "$LD_SSHD" ] && grep -q 'Totmann: keine Bestätigung' "$LD_LOG"; t $(( $? == 0 )) "Totmann nach 10 min ohne Bestätigung: automatisch aus, alles zurück"
web_load; [ "${WEBSET[maintenance]}" = 1 ] && [ "${WEBSET[maintenance_from]}" = "2026-12-19T10:00" ] && [ "${WEBSET[maintenance_until]}" = "2026-12-20T10:00" ]; t $(( $? == 0 )) "Wartung war vorher an → bleibt an, Zeitfenster wiederhergestellt"
# Neustart nach Ablauf (Timer verpasst): Firewall-Einheit/update erkennt die abgelaufene Frist
ipt_reset; SSHD_MAIN=""; LISTEN=" 22 80 443 "; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; NOW=$((NOW + 700)); ld_auto; ! ld_active; t $(( $? == 0 )) "update nach abgelaufener Frist ohne Bestätigung: Totmann greift"

# ---- 5. Rückrollen
ipt_reset; SSHD_T_RC=1; : > "$OUT"; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; rc=$?
(( rc != 0 )) && [ ! -e "$LD_SSHD" ] && [ ! -e "$LD_STATE" ] && [ -z "$(ipt_all)" ] && [ ! -e "$NG" ]; t $(( $? == 0 )) "sshd -t schlägt fehl → zurückgerollt, nichts bleibt"
SSHD_T_RC=0; export FAKE_IPT_FAIL="ip6tables -t mangle -N"; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; rc=$?; unset FAKE_IPT_FAIL
(( rc != 0 )) && [ ! -e "$LD_SSHD" ] && [ ! -e "$LD_STATE" ] && [ -z "$(ipt_all)" ] && [ ! -e "$NG" ] && [ ! -e "$LD_UNIT_DIR/ghostnode-lockdown-totmann.timer" ]; t $(( $? == 0 )) "IPv6-Regeln schlagen fehl → alles zurückgerollt (auch IPv4, nginx, sshd)"
web_load; [ "${WEBSET[maintenance]}" = 1 ]; t $(( $? == 0 )) "… Wartungsmodus nie angefasst"
# Abbruch mitten in „an“: Sitzung bricht ab (HUP), Strg+C (INT), unerwarteter Fehler unter set -e → nie ein halber Lockdown
ignored() {   # ignored SIGNALNUMMER → 0, wenn diese Shell das Signal schon beim Start ignoriert bekam (nohup, „&“) – dann greift kein trap
    local mask; mask=$(awk '/^SigIgn:/ {print $2}' "/proc/$$/status" 2>/dev/null); [ -n "$mask" ] && (( (16#$mask >> ($1 - 1)) & 1 ))
}
for sig in HUP INT; do
    num=1; [ "$sig" = INT ] && num=2
    if ignored "$num"; then echo "ÜBERSPRUNGEN: Abbruch ($sig) – das Signal ist beim Start schon ignoriert (nohup/Hintergrund); im Vordergrund prüfen"; continue; fi
    ipt_reset; ( ARGS=(an --ja); ld_units_write() { kill -"$sig" "$BASHPID"; }; cmd_lockdown ) > /dev/null 2>&1; rc=$?
    (( rc != 0 )) && [ ! -e "$LD_SSHD" ] && [ ! -e "$LD_STATE" ] && [ -z "$(ipt_all)" ] && [ ! -e "$NG" ] && [ ! -e "$LD_FW" ] && grep -q 'an abgebrochen' "$LD_LOG"
    t $(( $? == 0 )) "Abbruch ($sig) nach den Firewall-Regeln → alles zurückgerollt (rc=$rc)"
done
ipt_reset; ( set -Eeuo pipefail; ARGS=(an --ja); ld_json_write() { false; }; cmd_lockdown ) > /dev/null 2>&1; rc=$?
(( rc != 0 )) && [ ! -e "$LD_SSHD" ] && [ ! -e "$LD_STATE" ] && [ -z "$(ipt_all)" ] && [ ! -e "$LD_UNIT_DIR/ghostnode-lockdown-totmann.timer" ]; t $(( $? == 0 )) "Fehler unter set -e mitten in an → alles zurückgerollt"
ipt_reset; ( set -Eeuo pipefail; ARGS=(an --ja); cmd_lockdown; trap -p EXIT | grep -q . && exit 9; exit 0 ) > /dev/null 2>&1; rc=$?
(( rc == 0 )) && ld_active; t $(( $? == 0 )) "an unter set -e erfolgreich: Wächter wieder ab (kein EXIT-Trap bleibt, rc=$rc)"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1
SSH_SOCKET=0; : > "$ARGV"; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; grep -q 'systemctl restart ssh.socket' "$ARGV"; t $(( $? == 0 )) "ssh.socket (Ubuntu ≥ 22.10): daemon-reload + restart ssh.socket"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; SSH_SOCKET=1
NGINX_T_RC=1; ipt_reset; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1
ld_active && [ ! -e "$NG" ] && ! grep -q -- 'dports 80' "$M" && [ ! -s "$N" ] && grep -qx -- '-A GN-LOCKDOWN -j DROP' "$M"; t $(( $? == 0 )) "nginx -t schlägt fehl → Lockdown trotzdem an, 80/443 ganz verworfen (nie an die echten Dienste)"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; NGINX_T_RC=0
# IPv6 ohne nat-REDIRECT: 80/443 über IPv6 verworfen statt an die echte Webseite
ipt_reset; export FAKE_IPT_FAIL="ip6tables -t nat -I PREROUTING"; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; unset FAKE_IPT_FAIL
ld_active && ! grep -q -- 'dports 80' "$M6" && grep -q -- 'dports 80,443' "$M"; t $(( $? == 0 )) "IPv6 ohne REDIRECT: 80/443 dort verworfen, IPv4 → 503"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1
# Fallback-503-Seite
mv "$WEB_DIR/errors/503.html" "$T/503.bak"; ld_nginx_text > "$T/ng2" 2>/dev/null; grep -q "alias $LD_503_FALLBACK;" "$T/ng2" && grep -q '503' "$LD_503_FALLBACK"; t $(( $? == 0 )) "ohne errors/503.html: minimale eingebaute 503-Seite"
# nginx lädt neu, übernimmt aber nichts: keine Erfolgsmeldung, 80/443 werden verworfen (Rückgabe 1)
( OUT=$T/ng3; svc() { NGINX_RELOAD_OK=0; }; ld_nginx_apply ) >/dev/null 2>&1; rc=$?; [ "$rc" = 1 ] && grep -q 'nicht übernommen' "$T/ng3" && ! grep -q '503-Seite für jeden' "$T/ng3" && [ ! -e "$(ld_nginx_avail)" ] && [ ! -L "$(ld_nginx_enabled)" ]; t $(( $? == 0 )) "Neuladen ohne Wirkung: 503-Seite zurückgenommen, 80/443 werden verworfen ($rc)"
mv "$T/503.bak" "$WEB_DIR/errors/503.html"
# … bei aktivem Lockdown: erst verworfen, nach der Reparatur bringt „an“ die 503-Seite zurück
ipt_reset; ( svc() { echo "svc $*" >> "$ARGV"; [ "$1 $2" != "reload nginx" ] || NGINX_RELOAD_OK=0; }; ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; w0=$(ld_get WEB); a0=$(ld_active && echo 1)
( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; [ "$a0" = 1 ] && [ "$w0" = 0 ] && [ "$(ld_get WEB)" = 1 ] && [ -e "$(ld_nginx_avail)" ] && ! grep -qx -- '-A GN-LOCKDOWN .*dports 80,443.*DROP' "$M"; t $(( $? == 0 )) "nginx wieder heil: Erneuern bringt die 503-Seite zurück ($w0 → $(ld_get WEB))"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1
# ohne GhostVPN: kein UDP-Port
VPN_ON=0; ipt_reset; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; ! grep -q -- '-p udp --dport 51820' "$M"; t $(( $? == 0 )) "ohne GhostVPN: kein WireGuard-Port"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; VPN_ON=1

# ---- aus räumt auch ohne Firewall-Skript/Zustand alle Regeln weg; status meldet einen halben Zustand
ipt_reset; ( ARGS=(an --ja); cmd_lockdown ) > /dev/null 2>&1; rm -f "$LD_FW" "$LD_STATE"
ARGS=(status); cmd_lockdown | grep -q 'HALB'; t $(( $? == 0 )) "status: Regeln ohne Zustand → „HALB“ mit Hinweis auf aus"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; [ -z "$(ipt_all)" ] && ! grep -q GN-LOCKDOWN "$FAKE_IPT"/*/*.chains && [ ! -e "$LD_FW" ] && [ ! -e "$LD_SSHD" ] && [ ! -e "$NG" ]
t $(( $? == 0 )) "aus ohne Firewall-Skript und ohne Zustand: alle Regeln, Kette, Drop-in, nginx weg"
ARGS=(status); cmd_lockdown | grep -qx '  Lockdown: aus'; t $(( $? == 0 )) "… danach status: aus"
# check erkennt eine fehlende filter-Regel für den neuen Port (z. B. nach „ufw reset“)
( ARGS=(an --port=40404 --ja); cmd_lockdown ) > /dev/null 2>&1; iptables -D INPUT -p tcp --dport 40404 -m conntrack --ctstate NEW -m comment --comment gn-lockdown -j ACCEPT
! "$LD_FW" check; t $(( $? == 0 )) "check: fehlende ACCEPT-Regel für den neuen SSH-Port wird erkannt"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1

# ---- eigener Nameserver (ghostnode dns): 53 udp+tcp bleibt offen, je Quelle begrenzt; ohne Nameserver bleibt 53 zu
! grep -q -- '--dport 53' "$FAKE_IPT"/*/mangle 2>/dev/null; t $(( $? == 0 )) "ohne eigenen Nameserver: Port 53 zu"
ipt_reset; dns_installed() { return 0; }; ( ARGS=(an --port=40404 --ja); cmd_lockdown ) > /dev/null 2>&1
for MM in "$M" "$M6"; do
    ch=$(grep '^-A GN-LOCKDOWN' "$MM"); fam=${MM%/mangle}; fam=${fam##*/}; sfx=${fam%tables}
    i_est=$(grep -n -- 'ctstate RELATED,ESTABLISHED' <<<"$ch" | cut -d: -f1); i_drop=$(grep -n -- '-p udp --dport 53 -m hashlimit' <<<"$ch" | cut -d: -f1); i_ret=$(grep -n -- '-p udp --dport 53 -j RETURN' <<<"$ch" | cut -d: -f1)
    grep -qx -- "-A GN-LOCKDOWN -p udp --dport 53 -m hashlimit --hashlimit-above 20/second --hashlimit-burst 40 --hashlimit-mode srcip --hashlimit-name gnld53udp$sfx -j DROP" <<<"$ch" \
      && grep -qx -- "-A GN-LOCKDOWN -p tcp --dport 53 -m hashlimit --hashlimit-above 20/second --hashlimit-burst 40 --hashlimit-mode srcip --hashlimit-name gnld53tcp$sfx -j DROP" <<<"$ch" \
      && grep -qx -- '-A GN-LOCKDOWN -p tcp --dport 53 -j RETURN' <<<"$ch" && (( i_est < i_drop && i_drop < i_ret )) && [ "$(tail -1 <<<"$ch")" = "-A GN-LOCKDOWN -j DROP" ]
    t $(( $? == 0 )) "eigener Nameserver ($fam): 53 udp+tcp offen nach ESTABLISHED, je Quelle begrenzt (Name ≤ 15 Zeichen), Rest DROP"
done
grep -q 'DNS 53 (eigener Nameserver' "$LD_FW"; t $(( $? == 0 )) "Firewall-Skript nennt DNS im Kopf"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; unset -f dns_installed; [ -z "$(ipt_all)" ]; t $(( $? == 0 )) "aus: DNS-Regeln weg"
ipt_reset

# ---- fail2ban: sshd-Jail deckt den neuen Port ab, ACCEPT steht hinter den fail2ban-Sprüngen (gesperrte Adressen bleiben gesperrt)
ipt_reset; mkdir -p "$(dirname "$LD_F2B")"; LISTEN=" 22 80 443 "; SSHD_MAIN=""
iptables -A INPUT -p tcp -m multiport --dports 22 -j f2b-sshd; iptables -A INPUT -j ufw-before-input
: > "$ARGV"; ( ARGS=(an --port=40404 --ja); cmd_lockdown ) > /dev/null 2>&1
grep -qx 'port = 22,40404' "$LD_F2B" && grep -q 'svc restart fail2ban' "$ARGV"; t $(( $? == 0 )) "fail2ban: sshd-Jail im Lockdown für alten + neuen Port, fail2ban neu gestartet"
i_f2b=$(grep '^-A INPUT' "$F" | grep -n -- '-j f2b-sshd' | cut -d: -f1); i_acc=$(grep '^-A INPUT' "$F" | grep -n -- '--dport 40404 ' | cut -d: -f1); i_ufw=$(grep '^-A INPUT' "$F" | grep -n -- 'ufw-before-input' | cut -d: -f1)
[ -n "$i_f2b" ] && [ -n "$i_acc" ] && (( i_acc == i_f2b + 1 && i_acc < i_ufw )); t $(( $? == 0 )) "filter INPUT: ACCEPT für den neuen Port direkt hinter dem fail2ban-Sprung, vor ufw ($i_f2b/$i_acc/$i_ufw)"
: > "$ARGV"; ld_auto; ! grep -q 'svc restart fail2ban' "$ARGV"; t $(( $? == 0 )) "update: Jail unverändert → fail2ban nicht neu gestartet"
( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1; [ ! -e "$LD_F2B" ] && grep -q 'svc restart fail2ban' "$ARGV"; t $(( $? == 0 )) "aus: fail2ban-Jail wie vorher"
rm -rf "$(dirname "$LD_F2B")"; ipt_reset

# ---- update (ld_auto) wartet auf die eigene Sperre – nie zwei „fw up“ gleichzeitig
if command -v flock >/dev/null 2>&1; then
    ipt_reset; ( ARGS=(an --port=40404 --ja); cmd_lockdown ) > /dev/null 2>&1
    flock() { echo "flock $*" >> "$ARGV"; [ "${FLOCK_BUSY:-0}" = 1 ] && return 1; command flock "$@"; }
    : > "$ARGV"; : > "$OUT"; ld_auto; grep -q 'flock -w 30 207' "$ARGV"; t $(( $? == 0 )) "update: ld_auto nimmt die Lockdown-Sperre"
    "$LD_FW" down; FLOCK_BUSY=1; : > "$OUT"; ld_auto; FLOCK_BUSY=0
    grep -q 'WARN Lockdown: ein anderer Lockdown-Befehl läuft' "$OUT" && ! grep -q DIE "$OUT"; t $(( $? == 0 )) "… Sperre belegt: Hinweis, update bricht nicht ab"
    unset -f flock; ( ARGS=(aus --ja); cmd_lockdown ) > /dev/null 2>&1
fi

# ---- Einbindung
fws=$(root_func cmd_firewall); grep -q 'declare -F ld_active >/dev/null && ld_active' <<<"$fws" && grep -q 'erst nach dem Aufheben (ghostnode lockdown aus)' <<<"$fws"; t $(( $? == 0 )) "firewall auf im Lockdown: Hinweis, dass die Freigabe erst nach aus wirkt"
grep -q '^gn_modul_ok 75-lockdown.sh && \. "\$GN_MOD_DIR/75-lockdown.sh"' "$RSRC"; t $(( $? == 0 )) "Modul wird geladen"
grep -q '^    lockdown) \[ -f "\$CONF" \] .*cmd_lockdown ;;' "$RSRC"; t $(( $? == 0 )) "Befehl ghostnode lockdown"
grep -q '  lockdown \[status|an \[--port=N\] \[--ja\]|aus \[--ja\]|bestaetigen\]' "$RSRC"; t $(( $? == 0 )) "Hilfe-Text"
grep -q 'COMPREPLY=(\$(compgen -W "status an aus bestaetigen"' "$RSRC"; t $(( $? == 0 )) "Vervollständigung"
grep -q '^        lockdown) return 0 ;;' "$RSRC"; t $(( $? == 0 )) "eigene Sperre: wartet nie hinter einem Update (globale Sperre ausgenommen)"
src=$(awk '/^    install\)$/,/^        summary ;;$/' "$RSRC"); grep -q '^        ld_auto' <<<"$src"; t $(( $? == 0 )) "install: ld_auto"
grep -q 'ghostnode lockdown' "$REPO/server/ROOTSERVER.md" && grep -qi 'hetzner' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md: Abschnitt mit Hinweis auf Hoster-DDoS-Schutz"

# ---- 6. echtes nginx: 503 mit Retry-After + no-store für jeden Host (nur HTTP-Block, umgeschrieben auf einen freien Port)
if command -v nginx >/dev/null 2>&1 && command -v curl >/dev/null 2>&1; then
    unset -f nginx
    chmod 0755 "$T" "$WEB_DIR" "$WEB_DIR/errors"; chmod 0644 "$WEB_DIR/errors/503.html"   # nginx-Arbeiter (anderer Benutzer) muss lesen
    NX=$T/nx; mkdir -p "$NX/logs"; NP=$(( 20000 + RANDOM % 20000 ))
    blk=$(ld_nginx_text 2>/dev/null | awk '/^server \{/ {n++} n == 1' | sed -e "s/listen 18503 default_server;/listen 127.0.0.1:$NP default_server;/" -e '/listen \[::\]/d')
    printf 'pid %s/nginx.pid; error_log %s/logs/err.log; daemon on;\nevents {}\nhttp { %s\n}\n' "$NX" "$NX" "$blk" > "$NX/nginx.conf"
    if nginx -t -q -c "$NX/nginx.conf" -p "$NX" 2>/dev/null && nginx -c "$NX/nginx.conf" -p "$NX" 2>/dev/null; then
        R=$(curl -s -D "$T/h" -o "$T/b" -w '%{http_code}' --max-time 5 -H 'Host: matrix.gn.example.test' "http://127.0.0.1:$NP/_matrix/federation/v1/version")
        [ "$R" = 503 ] && grep -qi '^Retry-After: 600' "$T/h" && grep -qi '^Cache-Control: no-store' "$T/h" && grep -q 'eigene 503' "$T/b"; t $(( $? == 0 )) "echtes nginx: jeder Host/Pfad → 503, Retry-After, no-store, eigene Seite"
        R=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$NP/index.php"); [ "$R" = 503 ]; t $(( $? == 0 )) "echtes nginx: PHP-Pfad → 503 (kein PHP)"
        kill "$(cat "$NX/nginx.pid")" 2>/dev/null
    else t 1 "echtes nginx nicht startbar – übersprungen"; fi
fi

echo "lockdown_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
