#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2317   # Variablen/Attrappen werden von eval-geladenen Funktionen gelesen bzw. aufgerufen
# Tests für 🛡 GhostVPN (Block „gn-vpn“, Modul 73) – nur Attrappen in einem Wegwerf-Ordner: kein echtes wg/wg-quick/ip/ufw/iptables/systemctl, nichts unter /etc.
#  1. Syntax, shellcheck, Block gefunden
#  2. install: Port/DNS/Endpunkt geprüft, Server-Schlüssel 0600, wg-Konfiguration 0600, ufw UDP-Port (gn-vpn), Weiterleitung nur „voll“, Einheiten, Stand ohne Schlüssel
#  3. peer add: Konto über die Webseite geprüft, feste Adressen (split .2–.127, voll .128–.254), Dateien 0600, Client-Konfiguration (split/voll),
#     privater Schlüssel NIE in argv/Protokoll/Ausgabe (ohne Terminal kein QR), Fehlerfälle ändern nichts
#  4. sync: entzogene Geräte (Liste der Webseite) → wg set … remove, Anstoß-Dateien weg; peer remove; peer qr nur im Terminal
#  5. Konsole: wand aus/an, notfallcode (nur Terminal), schutz → tools/vpn.php ohne Rückfrage; remove nur mit --ja
#  6. Einbindung: Modul, install/update (vpn_auto nach der Firewall), Hilfe, Vervollständigung, Sperre, UI-Katalog
#  7. Nachweis „über nginx“ (gn-web): Geheimnis 0640/Include 0600, nie in Ausgaben, Nachziehen der Blöcke (idempotent, nginx -t + Rückbau), echtes nginx
# Aufruf: bash tools/tests/vpn_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/73-vpn.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 73)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 73"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 73 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log; : > "$OUT"; ARGV=$T/argv.log; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; DOMAIN=gn.example.test; APP_USER=ghostnode; WEB_DIR=$T/web; ARGS=(); HAS_SYSTEMD=1
VPN_WG_DIR=$T/etc/wireguard; VPN_JSON=$T/var/vpn.json; VPN_SPOOL=$T/var/vpn-entzug; VPN_FW=$T/sbin/ghostnode-vpn-fw; VPN_UNIT_DIR=$T/systemd; VPN_SYSCTL=$T/sysctl.conf; VPN_LOCK=$T/vpn.lock
mkdir -p "$T/sbin" "$VPN_UNIT_DIR" "$T/var"
eval "$(root_block vpn)"
declare -F cmd_vpn vpn_install vpn_peer_add vpn_peer_remove vpn_sync vpn_auto vpn_status vpn_json_write vpn_wg_text vpn_fw_text >/dev/null; t $(( $? == 0 )) "gn-vpn-Block gefunden"
[ "$VPN_CONF" = "$CONF_DIR/vpn.conf" ] && [ "$VPN_DIR" = "$CONF_DIR/vpn" ]; t $(( $? == 0 )) "Einstellung /etc/ghostnode/vpn.conf, Schlüssel unter /etc/ghostnode/vpn"

# ---- Attrappen (jeder Aufruf mit argv ins Protokoll – dort darf nie ein privater Schlüssel stehen)
echo 0 > "$T/keyn"
fakekey() { local n; n=$(( $(cat "$T/keyn") + 1 )); echo "$n" > "$T/keyn"; printf '%s' "$(printf '%s%041d' "$1" "$n" | head -c 42)A="; }   # Zähler in einer Datei: wg genkey läuft in $(…)
wg() {
    echo "wg $*" >> "$ARGV"
    case "$1" in
        genkey) fakekey P; echo ;;
        genpsk) fakekey S; echo ;;
        pubkey) local k; k=$(cat); printf '%s' "$(printf 'pub%039s' "${k:22:20}" | tr ' ' 'x' | head -c 42)A="; echo ;;
        show) [ "${3:-}" = latest-handshakes ] && printf '%s\t%s\n' "$(sed -n "s/^PUB='\(.*\)'$/\1/p" "$CONF_DIR/vpn/peers/anna-handy.peer" 2>/dev/null)" 1766000000 ;;
        set|syncconf) return 0 ;;
    esac
}
wg-quick() { echo "wg-quick $*" >> "$ARGV"; [ "$1" = strip ] && grep -v '^Post' "$VPN_WG_DIR/$2.conf"; return 0; }
WG_UP=1; ip() { echo "ip $*" >> "$ARGV"; case "$*" in "link show gn0") [ "$WG_UP" = 1 ] ;; "-4 route show default") echo "default via 192.0.2.1 dev eth0" ;; *) return 0 ;; esac; }
public_ip() { echo 198.51.100.7; }
# echte vpn_public_ip6 (Server ohne IPv6-Route, MC-HOST24 2026-12-19): leer statt Abbruch unter set -e + pipefail
eval "$(declare -f vpn_public_ip6 | sed '1s/vpn_public_ip6/vpn_public_ip6_echt/')"
r=$( set -e -o pipefail; ip() { return 2; }; v=$(vpn_public_ip6_echt); echo "ok:$v" ) ; t $([ "$r" = "ok:" ] && echo 1 || echo 0) "vpn_public_ip6 ohne IPv6-Route: leer, kein Abbruch (set -e/pipefail)"
r=$( set -e -o pipefail; ip() { echo "2001:4860:4860::8888 from :: via fe80::1 dev eth0 src 2a01:db8::5 metric 1024 pref medium"; }; v=$(vpn_public_ip6_echt); echo "ok:$v" ); t $([ "$r" = "ok:2a01:db8::5" ] && echo 1 || echo 0) "vpn_public_ip6 mit IPv6: Quelladresse"
vpn_public_ip6() { echo 2001:db8::7; }
UFW_DB=$T/ufw.db; : > "$UFW_DB"
ufw() { echo "ufw $*" >> "$ARGV"
    case "$1" in
        show) sed 's/^/ufw /' "$UFW_DB" ;;
        allow) local c=''; [ "${3:-}" = comment ] && c=" comment '$4'"; echo "allow $2$c" >> "$UFW_DB" ;;
        delete) shift; grep -vF -- "$* comment" "$UFW_DB" > "$UFW_DB.n"; mv "$UFW_DB.n" "$UFW_DB" ;;
    esac; }
apt-get() { echo "apt-get $*" >> "$ARGV"; }
sysctl() { echo "sysctl $*" >> "$ARGV"; }
systemctl() { echo "systemctl $*" >> "$ARGV"; }
svc() { echo "svc $*" >> "$ARGV"; return 0; }
qrencode() { echo "qrencode $*" >> "$ARGV"; cat > /dev/null; echo "QR"; }
chown() { :; }
install() { command install "$@" 2>/dev/null || { local a=() x skip=0; for x in "$@"; do if [ $skip = 1 ]; then skip=0; continue; fi; case "$x" in -o|-g) skip=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }; }
WEBLOG=$T/web.log; : > "$WEBLOG"; WEB_KONTO="5	anna	superadmin"; WEB_KONTO_RC=0; WEB_REVOKED=''
vpn_web() { echo "web $*" >> "$WEBLOG"
    case "$1" in
        konto) [ "$WEB_KONTO_RC" = 0 ] || { echo "✖ nicht geeignet" >&2; return 1; }; printf '%s\n' "$WEB_KONTO" ;;
        entzogen) printf '%s' "$WEB_REVOKED" ;;
        status) echo "MODUS=hinweis" ;;
        notfallcode) echo "ABCDE-FGHJK-LMNPQ-RSTUV" ;;
        *) echo ok ;;
    esac; }

# ---- 2. install
ARGS=(install --port=80); : > "$OUT"; vpn_install; t $(( $? != 0 )) "Port unter 1024 → abgelehnt"
ARGS=(install --dns='1.1.1.1;id'); vpn_install; t $(( $? != 0 )) "DNS mit Sonderzeichen → abgelehnt"
[ ! -e "$CONF_DIR/vpn.conf" ]; t $(( $? == 0 )) "Fehler: nichts angelegt"
ARGS=(install --port=51999 --dns=9.9.9.9 --endpoint=vpn.example.test); : > "$OUT"
vpn_install > "$T/inst.out"; rc=$?
t $(( rc == 0 )) "install läuft ($(grep -E 'DIE|WARN' "$OUT" | head -2 | tr '\n' ' '))"
W=$VPN_WG_DIR/gn0.conf
[ "$(stat -c %a "$CONF_DIR/vpn/server.key")" = 600 ] && [ "$(stat -c %a "$W")" = 600 ] && [ "$(stat -c %a "$CONF_DIR/vpn")" = 700 ]; t $(( $? == 0 )) "Server-Schlüssel und wg-Konfiguration 0600, Ordner 0700"
grep -q '^ListenPort = 51999$' "$W" && grep -q '^Address = 10.77.0.1/24, fd47:6e76:706e::1/64$' "$W" && grep -q "^PrivateKey = $(cat "$CONF_DIR/vpn/server.key")$" "$W" && ! grep -q "^Post" "$W"; t $(( $? == 0 )) "wg-Konfiguration: Port, feste Adressen, Schlüssel, kein PostUp/PostDown (AppArmor wg-quick)"
F=$VPN_UNIT_DIR/ghostnode-vpn-fw.service; D=$VPN_UNIT_DIR/wg-quick@gn0.service.d/ghostnode-vpn-fw.conf
grep -q "^ExecStart=$VPN_FW up$" "$F" && grep -q "^ExecStop=$VPN_FW down$" "$F" && grep -q '^Before=wg-quick@gn0.service$' "$F" && grep -q '^PartOf=wg-quick@gn0.service$' "$F" && grep -q '^RemainAfterExit=yes$' "$F" \
  && grep -q '^Requires=ghostnode-vpn-fw.service$' "$D" && grep -q '^After=ghostnode-vpn-fw.service$' "$D"
t $(( $? == 0 )) "Firewall über eigene Einheit: vor dem Tunnel, Tunnel verlangt sie (fail closed), stoppt mit ihm"
grep -q "^allow 51999/udp comment 'gn-vpn WireGuard'$" "$UFW_DB"; t $(( $? == 0 )) "ufw: UDP 51999 frei (Kommentar gn-vpn)"
[ "$(sed -n "s/^VPN_PORT='\(.*\)'$/\1/p" "$CONF_DIR/vpn.conf")" = 51999 ] && [ "$(vpn_conf_get VPN_DNS)" = 9.9.9.9 ] && [ "$(vpn_conf_get VPN_ENDPOINT)" = vpn.example.test ] && [ "$(vpn_conf_get VPN_EXT_IF)" = eth0 ]; t $(( $? == 0 )) "vpn.conf: Port, DNS, Endpunkt, äußere Schnittstelle"
printf "VPN_PORT='\$(id)'\nVPN_ENDPOINT='a;b'\n" > "$T/bad.conf"; [ -z "$(VPN_CONF=$T/bad.conf vpn_conf_get VPN_PORT)" ] && [ -z "$(VPN_CONF=$T/bad.conf vpn_conf_get VPN_ENDPOINT)" ]; t $(( $? == 0 )) "vpn.conf: fremde Werte werden nie übernommen/ausgeführt"
sh -n "$VPN_FW"; t $(( $? == 0 )) "Firewall-Skript: sh -n"
grep -q 'V4=10.77.0.128/25' "$VPN_FW" && grep -q -- "-i gn0 -s \$V4 -o \$EXT -m comment --comment \$M -j ACCEPT" "$VPN_FW" && grep -q -- '-I FORWARD 1 -i gn0 -m comment --comment $M -j DROP' "$VPN_FW" && grep -q -- '-t nat -A POSTROUTING -s $V4 -o $EXT' "$VPN_FW" && grep -q 'EXT=eth0' "$VPN_FW"
t $(( $? == 0 )) "Weiterleitung/NAT nur für „voll“ (.128/25), alles andere aus gn0 verworfen"
grep -q '^net.ipv4.ip_forward = 1$' "$VPN_SYSCTL" && grep -q '^net.ipv6.conf.eth0.accept_ra = 2$' "$VPN_SYSCTL"; t $(( $? == 0 )) "sysctl: Weiterleitung, accept_ra=2 auf der äußeren Schnittstelle"
grep -q "^PathExistsGlob=$VPN_SPOOL/\*.entzug$" "$VPN_UNIT_DIR/ghostnode-vpn-sync.path" && grep -q '^ExecStart=/usr/local/bin/ghostnode vpn sync$' "$VPN_UNIT_DIR/ghostnode-vpn-sync.service" && grep -q '^OnUnitActiveSec=2min$' "$VPN_UNIT_DIR/ghostnode-vpn-sync.timer"
t $(( $? == 0 )) "Einheiten: Pfad (Entzug sofort), Dienst (ghostnode vpn sync), Timer 2 min"
[ -d "$VPN_SPOOL" ] && [ "$(stat -c %a "$VPN_SPOOL")" = 770 ]; t $(( $? == 0 )) "Anstoß-Ordner 0770 (Webseite schreibt nur dorthin)"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["v"]==1 and d["installed"] is True and d["port"]==51999 and d["peers"]==[]' "$VPN_JSON"; t $(( $? == 0 )) "vpn.json: gültig, eingerichtet, noch keine Geräte"
[ "$(stat -c %a "$VPN_JSON")" = 640 ]; t $(( $? == 0 )) "vpn.json 0640"
chmod 0750 "$(dirname "$VPN_JSON")"; vpn_json_write; [ "$(stat -c %a "$(dirname "$VPN_JSON")")" = 750 ]; t $(( $? == 0 )) "vpn.json schreiben stellt den vorhandenen Ordner nie auf (0750 bleibt, nicht 0755)"
grep -q -- '-I FORWARD 1 -o gn0 -m conntrack ! --ctstate RELATED,ESTABLISHED -m comment --comment $M -j DROP' "$VPN_FW" && grep -q -- '-I DOCKER-USER 1 -o gn0 -m conntrack ! --ctstate RELATED,ESTABLISHED' "$VPN_FW" \
  && [ "$(grep -n -- '-o gn0 -m conntrack ! --ctstate' "$VPN_FW" | head -1 | cut -d: -f1)" -lt "$(grep -n -- '-I FORWARD 1 -i gn0 -m comment' "$VPN_FW" | head -1 | cut -d: -f1)" ]
t $(( $? == 0 )) "keine neuen Verbindungen über den Server ins VPN (auch nicht aus Docker), nur Antworten"

# ---- 3. peer add
: > "$OUT"; ARGS=(peer add 'Anna Handy' --konto=anna); vpn_peer_add 'Anna Handy'; t $(( $? != 0 )) "ungültiger Name → abgelehnt"
ARGS=(peer add x --konto=anna --profil=alles); vpn_peer_add x; t $(( $? != 0 )) "ungültiges Profil → abgelehnt"
ARGS=(peer add x); vpn_peer_add x; t $(( $? != 0 )) "ohne --konto → abgelehnt"
WEB_KONTO_RC=1; ARGS=(peer add x --konto=mitglied); vpn_peer_add x 2>/dev/null; t $(( $? != 0 )) "Konto von der Webseite abgelehnt → abgelehnt"
WEB_KONTO_RC=0; WEB_KONTO="7	bob	admin"; ARGS=(peer add x --konto=bob); vpn_peer_add x; t $(( $? != 0 )) "Art „admin“ (kein RootAdmin/SuperAdmin) → abgelehnt"
[ -z "$(ls "$CONF_DIR/vpn/peers")" ] && [ -z "$(ls "$CONF_DIR/vpn/clients")" ]; t $(( $? == 0 )) "Fehler: keine Dateien angelegt"
WEB_KONTO="5	anna	superadmin"; : > "$OUT"; : > "$ARGV"
ARGS=(peer add anna-handy --konto=@anna --profil=split); vpn_peer_add anna-handy > "$T/add.out" 2>&1; rc=$?
t $(( rc == 0 )) "peer add (split) läuft $(grep -E 'DIE|WARN' "$OUT" | head -2 | tr '\n' ' ')"
grep -q '^web konto anna$' "$WEBLOG"; t $(( $? == 0 )) "Konto über tools/vpn.php konto geprüft (ohne „@“)"
P=$CONF_DIR/vpn/peers/anna-handy.peer; C=$CONF_DIR/vpn/clients/anna-handy.conf
[ "$(stat -c %a "$P")" = 600 ] && [ "$(stat -c %a "$CONF_DIR/vpn/peers/anna-handy.psk")" = 600 ] && [ "$(stat -c %a "$C")" = 600 ]; t $(( $? == 0 )) "Geräte-Dateien 0600"
[ "$(vpn_peer_get anna-handy IP4)" = 10.77.0.2 ] && [ "$(vpn_peer_get anna-handy IP6)" = fd47:6e76:706e::2 ] && [ "$(vpn_peer_get anna-handy KONTO_ID)" = 5 ] && [ "$(vpn_peer_get anna-handy PROFIL)" = split ]; t $(( $? == 0 )) "split: 10.77.0.2 + fd47:6e76:706e::2, Konto #5"
! grep -q PrivateKey "$P"; t $(( $? == 0 )) "Geräte-Datei ohne privaten Schlüssel"
PRIV=$(sed -n 's/^PrivateKey = //p' "$C"); PSK=$(cat "$CONF_DIR/vpn/peers/anna-handy.psk")
[ -n "$PRIV" ] && grep -q '^AllowedIPs = 10.77.0.0/24, fd47:6e76:706e::/64, 198.51.100.7/32, 2001:db8::7/128$' "$C" && grep -q '^Endpoint = vpn.example.test:51999$' "$C" && grep -q '^DNS = 9.9.9.9$' "$C" && grep -q '^PersistentKeepalive = 25$' "$C" && grep -q "^PresharedKey = $PSK$" "$C"
t $(( $? == 0 )) "Client (split): nur GhostNode-Netz + öffentliche Adresse des Servers, Endpunkt, DNS, PSK"
! grep -qF -- "$PRIV" "$ARGV" "$OUT" "$WEBLOG" "$T/add.out" "$VPN_JSON" && ! grep -qF -- "$PSK" "$ARGV" "$OUT" "$WEBLOG" "$T/add.out" "$VPN_JSON"; t $(( $? == 0 )) "privater/geteilter Schlüssel nie in argv, Protokoll, Ausgabe oder vpn.json"
! grep -q '^qrencode' "$ARGV" && grep -q 'nur im Terminal' "$T/add.out"; t $(( $? == 0 )) "ohne Terminal: kein QR-Code, nur Hinweis"
grep -q "^PublicKey = $(vpn_peer_get anna-handy PUB)$" "$W" && grep -q '^AllowedIPs = 10.77.0.2/32, fd47:6e76:706e::2/128$' "$W" && grep -q "^PresharedKey = $PSK$" "$W" && [ "$(stat -c %a "$W")" = 600 ]; t $(( $? == 0 )) "Server: [Peer] mit fester Adresse, PSK, weiter 0600"
grep -q '^wg syncconf gn0' "$ARGV"; t $(( $? == 0 )) "laufende Schnittstelle ohne Neustart angeglichen (wg syncconf)"
grep -q '^web protokoll Gerät angelegt anna-handy · Konto #5 (superadmin) · split · 10.77.0.2$' "$WEBLOG"; t $(( $? == 0 )) "Audit + Mail über die Webseite (ohne Schlüssel)"
ARGS=(peer add anna-handy --konto=anna); vpn_peer_add anna-handy >/dev/null 2>&1; t $(( $? != 0 )) "doppelter Name → abgelehnt"
WEB_KONTO="9	root	rootadmin"; ARGS=(peer add root-pc --konto=root --profil=voll); vpn_peer_add root-pc >/dev/null 2>&1
[ "$(vpn_peer_get root-pc IP4)" = 10.77.0.128 ] && [ "$(vpn_peer_get root-pc IP6)" = fd47:6e76:706e::80 ] && grep -q '^AllowedIPs = 0.0.0.0/0, ::/0$' "$CONF_DIR/vpn/clients/root-pc.conf"; t $(( $? == 0 )) "voll: 10.77.0.128 + ::80, gesamter Verkehr"
WEB_KONTO="1	besitzerin	besitzerin"; ARGS=(peer add owner --konto=besitzerin); vpn_peer_add owner >/dev/null 2>&1; [ "$(vpn_peer_get owner IP4)" = 10.77.0.3 ]; t $(( $? == 0 )) "nächste freie split-Adresse (10.77.0.3)"
python3 -c '
import json,sys; d=json.load(open(sys.argv[1])); p={x["name"]:x for x in d["peers"]}
assert set(p)=={"anna-handy","root-pc","owner"}, p.keys()
assert p["anna-handy"]["konto_id"]==5 and p["anna-handy"]["ip4"]=="10.77.0.2" and p["root-pc"]["profil"]=="voll" and p["anna-handy"]["handshake"]==1766000000
assert all(set(x)=={"name","konto_id","konto","ip4","ip6","profil","pub","created","handshake"} for x in d["peers"])' "$VPN_JSON"
t $(( $? == 0 )) "vpn.json: alle Geräte mit Konto, Adressen, Profil, Handshake – nur diese Felder"
! grep -q -i 'private\|preshared' "$VPN_JSON"; t $(( $? == 0 )) "vpn.json ohne Schlüssel"
vpn_peer_qr anna-handy > /dev/null 2>&1; t $(( $? != 0 )) "peer qr ohne Terminal → abgelehnt"
vpn_peer_list > "$T/list" 2>&1; grep -q 'anna-handy  *anna  *split  *10.77.0.2' "$T/list"; t $(( $? == 0 )) "peer list: Gerät, Konto, Profil, Adresse"

# ---- 4. sync (Entzug aus der Zentrale) + remove
touch "$VPN_SPOOL/anna-handy.entzug" "$VPN_SPOOL/x.entzug"; ln -s /etc/passwd "$VPN_SPOOL/link.entzug"
: > "$ARGV"; WEB_REVOKED="$(vpn_peer_get anna-handy PUB)
unbekannterSchluessel"
vpn_sync; rc=$?
t $(( rc == 0 )) "sync läuft"
[ ! -e "$P" ] && [ ! -e "$C" ] && [ -f "$CONF_DIR/vpn/peers/root-pc.peer" ]; t $(( $? == 0 )) "entzogenes Gerät entfernt, andere bleiben"
grep -q "^wg set gn0 peer .* remove$" "$ARGV" && ! grep -q 'anna-handy' "$W"; t $(( $? == 0 )) "wg set … remove + Server-Konfiguration ohne das Gerät"
[ -z "$(ls -A "$VPN_SPOOL")" ] && [ -f /etc/passwd ]; t $(( $? == 0 )) "Anstoß-Dateien (auch Links) entfernt, Link-Ziel unberührt"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert [x["name"] for x in d["peers"]]==["owner","root-pc"]' "$VPN_JSON"; t $(( $? == 0 )) "vpn.json nach dem Abgleich aktuell"
grep -q '^web protokoll Gerät entfernt anna-handy (Entzug in der Zentrale)$' "$WEBLOG"; t $(( $? == 0 )) "Entfernen protokolliert"
vpn_web() { echo "web $*" >> "$WEBLOG"; return 1; }; : > "$OUT"; vpn_sync; t $(( $? != 0 )) && grep -q 'nicht lesbar' "$OUT"; t $(( $? == 0 )) "Webseite nicht erreichbar → Warnung, nichts entfernt"
vpn_web() { echo "web $*" >> "$WEBLOG"; case "$1" in notfallcode) echo "ABCDE-FGHJK-LMNPQ-RSTUV" ;; status) echo MODUS=hinweis ;; *) echo ok ;; esac; }
vpn_peer_remove owner > /dev/null; [ ! -e "$CONF_DIR/vpn/peers/owner.peer" ]; t $(( $? == 0 )) "peer remove"
vpn_peer_remove gibtsnicht > /dev/null 2>&1; t $(( $? != 0 )) "peer remove: unbekannt → abgelehnt"

# ---- 5. Konsole
: > "$WEBLOG"
ARGS=(wand aus --stunden=5); cmd_vpn > /dev/null; grep -q '^web wand aus 5$' "$WEBLOG"; t $(( $? == 0 )) "wand aus --stunden=5 → tools/vpn.php ohne Rückfrage"
ARGS=(wand an); cmd_vpn > /dev/null; grep -q '^web wand an$' "$WEBLOG"; t $(( $? == 0 )) "wand an"
ARGS=(wand aus --stunden=abc); : > "$OUT"; ( cmd_vpn ) > /dev/null 2>&1; grep -q 'DIE --stunden' "$OUT"; t $(( $? == 0 )) "wand aus --stunden=abc → abgelehnt"
ARGS=(schutz pflicht); cmd_vpn > /dev/null; grep -q '^web schutz pflicht$' "$WEBLOG"; t $(( $? == 0 )) "schutz pflicht → tools/vpn.php"
ARGS=(notfallcode); : > "$OUT"; ( cmd_vpn ) > "$T/nf" 2>&1; grep -q 'DIE Nur im Terminal' "$OUT" && ! grep -q ABCDE "$T/nf"; t $(( $? == 0 )) "notfallcode nur im Terminal (sonst kein Code)"
ARGS=(remove); : > "$OUT"; vpn_remove; t $(( $? != 0 )) "remove ohne --ja → abgelehnt"
[ -f "$W" ]; t $(( $? == 0 )) "… nichts entfernt"
ARGS=(remove --ja); vpn_remove > /dev/null
[ ! -e "$W" ] && [ ! -e "$VPN_FW" ] && [ ! -e "$F" ] && [ ! -e "$D" ] && [ ! -e "$VPN_CONF" ] && [ -s "$CONF_DIR/vpn/server.key" ] && ! grep -q gn-vpn "$UFW_DB"; t $(( $? == 0 )) "remove --ja: Dienst-Dateien + ufw-Regel weg, Schlüssel bleiben als Sicherung"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["installed"] is False' "$VPN_JSON"; t $(( $? == 0 )) "vpn.json: nicht mehr eingerichtet"
vpn_auto; t $(( $? == 0 )) "vpn_auto ohne Einrichtung: nichts zu tun"

# ---- 6. Einbindung
E=$REPO/server/ghostnode-root.sh
grep -q '^gn_modul_ok 73-vpn.sh && \. "\$GN_MOD_DIR/73-vpn.sh"' "$E"; t $(( $? == 0 )) "Modul geladen"
grep -q 'vpn|ghostvpn) \[ -f "\$CONF" \] || die .*cmd_vpn' "$E"; t $(( $? == 0 )) "Befehl ghostnode vpn"
[ "$(grep -c '^        vpn_auto ' "$E")" = 2 ]; t $(( $? == 0 )) "install + update: vpn_auto (nach Firewall/Login-IP)"
awk '/want web && lip_auto/ {l=NR} /^        vpn_auto / && l && NR == l + 1 {n++} END {exit !(n == 2)}' "$E"; t $(( $? == 0 )) "vpn_auto direkt nach lip_auto"
grep -q '  vpn \[status|install' "$E" && grep -q ' loginip vpn zweitdomain ' "$E"; t $(( $? == 0 )) "Hilfe + Vervollständigung"
. "$REPO/server/lib/30-sperre.sh" 2>/dev/null
ro() { CMD=vpn; ARGS=("$@"); gn_lock_readonly; }
ro && ro status && ro peer list && ro sync && ro wand aus && ro notfallcode && ro schutz pflicht; t $(( $? == 0 )) "Sperre: lesen, sync (eigene Sperre), Notweg (wand/notfallcode/schutz) warten nie"
! ro install && ! ro peer add x && ! ro peer remove x && ! ro remove --ja; t $(( $? == 0 )) "Sperre: install/peer add/remove nehmen die globale Sperre"
grep -q "C('vpn-status', 'system', 'GhostVPN'" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: vpn status"

# ---- 7. Nachweis „über nginx“ (Härtung 2026-12-18): Apache auf 127.0.0.1:BACKEND_PORT direkt angesprochen zählt nie als GhostVPN
for f in front_secret_ensure front_nginx_line nginx_front_migrate; do eval "$(root_func $f)"; done
declare -F front_secret_ensure front_nginx_line nginx_front_migrate >/dev/null; t $(( $? == 0 )) "Nachweis-Funktionen (gn-web) gefunden"
FK=$CONF_DIR/front.key; FI=$CONF_DIR/front-nginx.conf; : > "$OUT"; : > "$ARGV"
APP_USER=$(id -gn)   # Attrappe: Gruppe muss existieren
front_secret_ensure; t $(( $? == 0 )) "front_secret_ensure läuft"
SEC=$(cat "$FK" 2>/dev/null)
[[ "$SEC" =~ ^[0-9a-f]{64}$ ]]; t $(( $? == 0 )) "Geheimnis: 64 Hex-Zeichen (32 Byte)"
[ "$(stat -c %a "$FK")" = 640 ] && [ "$(stat -c %a "$FI")" = 600 ]; t $(( $? == 0 )) "Rechte: front.key 0640 (root:Web-Benutzer), front-nginx.conf 0600 (nur root)"
[ "$(grep -c "^proxy_set_header X-GN-Front \"$SEC\";\$" "$FI")" = 1 ]; t $(( $? == 0 )) "nginx-Include setzt genau den Kopf X-GN-Front mit dem Geheimnis"
! grep -qF "$SEC" "$OUT" "$ARGV"; t $(( $? == 0 )) "Geheimnis nie in Ausgabe/argv"
[ "${FRONT_CHANGED:-}" = 1 ]; t $(( $? == 0 )) "neu → FRONT_CHANGED=1 (nginx wird neu geladen)"
front_secret_ensure; [ "$(cat "$FK")" = "$SEC" ] && [ "$FRONT_CHANGED" = 0 ]; t $(( $? == 0 )) "zweimal: Geheimnis bleibt, Include unverändert (idempotent, kein Ausfall)"
chmod 644 "$FK"; chmod 644 "$FI"; front_secret_ensure; [ "$(stat -c %a "$FK")/$(stat -c %a "$FI")" = 640/600 ] && [ "$(cat "$FK")" = "$SEC" ]; t $(( $? == 0 )) "falsche Rechte werden jedes Mal korrigiert (Geheimnis bleibt)"
echo kaputt > "$FK"; : > "$OUT"; front_secret_ensure; S2=$(cat "$FK"); [[ "$S2" =~ ^[0-9a-f]{64}$ ]] && [ "$S2" != "$SEC" ] && grep -q 'WARN .*unbrauchbar' "$OUT" && grep -qF "\"$S2\"" "$FI"; t $(( $? == 0 )) "kaputtes Geheimnis → neu erzeugt (Warnung), Include folgt"
rm -f "$FK"; ln -s /etc/hostname "$FK"; front_secret_ensure; [ ! -L "$FK" ] && [[ "$(cat "$FK")" =~ ^[0-9a-f]{64}$ ]] && [ -f /etc/hostname ]; t $(( $? == 0 )) "Link statt Datei → durch eigene Datei ersetzt, Link-Ziel unberührt"
SEC=$(cat "$FK")
[ "$(front_nginx_line)" = "        include $FI;" ]; t $(( $? == 0 )) "front_nginx_line: Include, wenn eingerichtet"
mv "$FI" "$FI.weg"; [ "$(front_nginx_line)" = '        proxy_set_header X-GN-Front "";' ]; t $(( $? == 0 )) "front_nginx_line ohne Include: Kopf vom Browser wird geleert"; mv "$FI.weg" "$FI"

# Nachziehen vorhandener Blöcke (ghostnode update): nur location mit proxy_pass auf Apache, direkt nach X-Real-IP; Live-Dienst, Bot, HypeRate, fremde Dateien nie
NGINX_SITES_DIR=$T/nginx/sites; mkdir -p "$NGINX_SITES_DIR"; BACKEND_PORT=18080; NLOG=$T/nginx.log; : > "$NLOG"
nginx() { echo "nginx $*" >> "$NLOG"; [ ! -e "$T/nginx_fail" ]; }; svc() { echo "svc $*" >> "$NLOG"; }
printf '%s\n' '# erzeugt von ghostnode-root.sh – web' 'server {' '    location /live/ {' '        proxy_pass http://127.0.0.1:18090;' '        proxy_set_header X-Real-IP $remote_addr;' '    }' \
  '    location / {' '        proxy_pass http://127.0.0.1:18080;' '        proxy_set_header X-Real-IP $remote_addr;' '        proxy_set_header X-GN-Front "";' '        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;' '    }' '}' \
  'server {' '    location / {' '        proxy_pass http://127.0.0.1:18080;' '        proxy_set_header X-Real-IP $remote_addr;' '    }' '}' > "$NGINX_SITES_DIR/ghostnode.conf"
printf '%s\n' '# erzeugt von ghostnode-root.sh – bot' 'server {' '    location / {' '        proxy_pass http://127.0.0.1:3000;' '        proxy_set_header X-Real-IP $remote_addr;' '    }' '}' > "$NGINX_SITES_DIR/ghostnode-bot.conf"
printf '%s\n' 'server {' '    location / {' '        proxy_pass http://127.0.0.1:18080;' '        proxy_set_header X-Real-IP $remote_addr;' '    }' '}' > "$NGINX_SITES_DIR/fremd.conf"
cp -a "$NGINX_SITES_DIR" "$T/nginx.orig"; : > "$OUT"
nginx_front_migrate
[ "$(grep -c "^        include $FI;\$" "$NGINX_SITES_DIR/ghostnode.conf")" = 2 ] && ! grep -q 'X-GN-Front ""' "$NGINX_SITES_DIR/ghostnode.conf"; t $(( $? == 0 )) "Nachziehen: beide Wege zur Webseite bekommen das Include (alte Leer-Zeile ersetzt)"
awk '/X-Real-IP/ {r=NR} /include .*front-nginx.conf;/ {exit !(NR == r + 1)}' "$NGINX_SITES_DIR/ghostnode.conf"; t $(( $? == 0 )) "Include steht direkt nach X-Real-IP"
awk '/location \/live\// {l=1} l && /^    }/ {exit} l && /front-nginx/ {exit 1}' "$NGINX_SITES_DIR/ghostnode.conf"; t $(( $? == 0 )) "Live-Dienst (/live/) bekommt das Geheimnis nie"
cmp -s "$NGINX_SITES_DIR/ghostnode-bot.conf" "$T/nginx.orig/ghostnode-bot.conf" && cmp -s "$NGINX_SITES_DIR/fremd.conf" "$T/nginx.orig/fremd.conf"; t $(( $? == 0 )) "Bot (anderer Port) und fremde Dateien bleiben unverändert"
grep -q '^nginx -t$' "$NLOG" && grep -q '^svc reload nginx$' "$NLOG"; t $(( $? == 0 )) "nginx -t, dann Reload (kein Neustart, kein Ausfall)"
! grep -rqF "$SEC" "$NGINX_SITES_DIR" "$OUT" "$NLOG"; t $(( $? == 0 )) "Geheimnis steht nie in den Server-Blöcken/Protokollen (nur im Include)"
: > "$NLOG"; S1=$(cat "$NGINX_SITES_DIR"/*.conf | md5sum); nginx_front_migrate; [ "$(cat "$NGINX_SITES_DIR"/*.conf | md5sum)" = "$S1" ] && ! grep -q '^svc reload' "$NLOG"; t $(( $? == 0 )) "zweimal: unverändert, kein Reload"
rm -rf "$NGINX_SITES_DIR"; cp -a "$T/nginx.orig" "$NGINX_SITES_DIR"; touch "$T/nginx_fail"; : > "$NLOG"; : > "$OUT"; nginx_front_migrate; rm -f "$T/nginx_fail"
cmp -s "$NGINX_SITES_DIR/ghostnode.conf" "$T/nginx.orig/ghostnode.conf" && grep -q 'WARN nginx: Nachweis' "$OUT" && ! grep -q '^svc reload' "$NLOG"; t $(( $? == 0 )) "nginx -t schlägt fehl → alter Stand, Warnung, kein Reload"
unset -f nginx svc

# Erzeuger: jeder Weg zur Webseite schreibt die Zeile, andere Dienste nie
src=$(root_func nginx_site)
grep -q '\[ "\$kind" = web \] && front_nginx_line' <<<"$src"; t $(( $? == 0 )) "nginx_site: Nachweis nur bei Art „web“ (nie Bot/HypeRate/Panel)"
src=$(root_func setup_web); grep -q 'front_secret_ensure || true; nginx_site ghostnode ' <<<"$src"; t $(( $? == 0 )) "install: Geheimnis vor dem Web-Block"
src=$(root_func upd_run_webseite); grep -q 'nginx_front_migrate ||' <<<"$src"; t $(( $? == 0 )) "update (auch „update webseite“): Nachweis nachziehen, Fehler brechen nie ab"
for m in 46-sylvan 64-loginip 65-zweitdomain; do
    awk '/proxy_pass http:\/\/127\.0\.0\.1:\$\{?BACKEND_PORT/ {p=1} p && /X-Real-IP/ {getline n; if (n ~ /front_nginx_line/) ok=1; p=0} END {exit !ok}' "$REPO/server/module/$m.sh"; t $(( $? == 0 )) "$m: Weg zur Webseite mit Nachweis"
done
rm -f "$FK"; : > "$OUT"; front_secret_ensure > "$T/so" 2>&1; SEC=$(cat "$FK"); [ -n "$SEC" ] && ! grep -qF "$SEC" "$T/so" "$OUT" && grep -q 'OK Nachweis' "$OUT"; t $(( $? == 0 )) "neu erzeugt: Geheimnis nie auf dem Bildschirm (stdout/stderr/Meldungen)"
src=$(root_func vpn_status); grep -q 'Nachweis „über nginx“ fehlt – ghostnode update' <<<"$src"; t $(( $? == 0 )) "vpn status: Hinweis „ghostnode update“, wenn der Nachweis fehlt"
grep -q 'Nachweis „über nginx“ fehlt – ghostnode update ausführen' "$REPO/server/module/28-check.sh"; t $(( $? == 0 )) "check: Hinweis „ghostnode update“"
# echtes nginx (wenn vorhanden): Konfiguration mit Include gültig, Kopf vom Browser wird überschrieben
if command -v nginx >/dev/null 2>&1 && command -v curl >/dev/null 2>&1 && command -v python3 >/dev/null 2>&1; then
    NX=$T/nx; mkdir -p "$NX/logs"; NP=$(( 20000 + RANDOM % 20000 )); BP=$(( NP + 1 ))
    printf 'pid %s/nginx.pid; error_log %s/logs/err.log; daemon on;\nevents {}\nhttp { access_log off; server { listen 127.0.0.1:%s; location / { proxy_pass http://127.0.0.1:%s;\n        proxy_set_header X-Real-IP $remote_addr;\n%s\n    } } }\n' "$NX" "$NX" "$NP" "$BP" "$(front_nginx_line)" > "$NX/nginx.conf"
    printf '%s\n' 'import http.server,sys' 'class H(http.server.BaseHTTPRequestHandler):' '    def do_GET(self):' "        b=repr([v for k,v in self.headers.items() if k.lower().replace('_','-')=='x-gn-front']).encode(); self.send_response(200); self.end_headers(); self.wfile.write(b)" '    def log_message(self,*a): pass' "http.server.HTTPServer(('127.0.0.1',int(sys.argv[1])),H).serve_forever()" > "$NX/echo.py"
    python3 -I "$NX/echo.py" "$BP" & EPID=$!
    if nginx -t -q -c "$NX/nginx.conf" -p "$NX" 2>/dev/null && nginx -c "$NX/nginx.conf" -p "$NX" 2>/dev/null; then
        sleep 1; R=$(curl -s --max-time 5 -H 'X-GN-Front: falsch' -H 'X-Real-IP: 10.77.0.2' "http://127.0.0.1:$NP/")
        [ "$R" = "['$SEC']" ]; t $(( $? == 0 )) "echtes nginx: vom Browser gesendeter X-GN-Front wird durch genau einen richtigen Kopf ersetzt"
        # Einschleus-Varianten: zwei gleichnamige Köpfe, andere Schreibweise, Unterstrich (PHP machte daraus HTTP_X_GN_FRONT) – nginx reicht nie einen davon durch
        R=$(curl -s --max-time 5 -H 'X-GN-Front: a' -H 'x-gn-front: b' -H 'X-Gn-FrOnT: c' -H 'X_GN_Front: d' -H 'x_gn_front: e' "http://127.0.0.1:$NP/")
        [ "$R" = "['$SEC']" ]; t $(( $? == 0 )) "echtes nginx: doppelte Köpfe, Groß/Klein und Unterstrich-Varianten kommen nie an (nur der echte Kopf) – $R"
        kill "$(cat "$NX/nginx.pid")" 2>/dev/null; sleep 1
        # alter Stand ohne Include: die Leer-Zeile entfernt jeden vom Browser gesendeten Kopf (auch doppelt/anders geschrieben)
        mv "$FI" "$FI.weg"; sed -i "s#^        include $FI;\$#$(front_nginx_line)#" "$NX/nginx.conf"; mv "$FI.weg" "$FI"
        if nginx -t -q -c "$NX/nginx.conf" -p "$NX" 2>/dev/null && nginx -c "$NX/nginx.conf" -p "$NX" 2>/dev/null; then
            sleep 1; R=$(curl -s --max-time 5 -H 'X-GN-Front: a' -H 'x-gn-front: b' -H 'X_GN_Front: d' "http://127.0.0.1:$NP/")
            [ "$R" = "[]" ]; t $(( $? == 0 )) "echtes nginx ohne Include: Browser-Kopf X-GN-Front wird geleert (kommt gar nicht an) – $R"
            kill "$(cat "$NX/nginx.pid")" 2>/dev/null
        else t 0 "echtes nginx: Konfiguration mit Leer-Zeile ungültig"; fi
    else t 1 "echtes nginx nicht startbar – übersprungen"; fi
    kill "$EPID" 2>/dev/null; wait "$EPID" 2>/dev/null
fi

echo "vpn_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
