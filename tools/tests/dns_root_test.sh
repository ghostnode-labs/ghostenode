#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen/Funktionen werden vom eval-geladenen Block benutzt; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-dns“ (eigene Nameserver mit Knot DNS) in server/ghostnode-root.sh – nur Platzhalter: kein echtes
# apt-get/systemctl/ssh/ufw, Antworten fremder Nameserver kommen aus einer Tabelle (erfundene Namen und Adressen aus den
# Dokumentationsbereichen 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24, 2001:db8::/32). Gibt es kzonecheck/knotc, prüfen sie die
# erzeugten Zonen und knot.conf; gibt es knotd, laufen am Ende zwei echte Server auf 127.0.0.1 (hohe Ports) mit TSIG-Übertragung.
# Aufruf: bash tools/tests/dns_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=${KEEP_T:-$(mktemp -d)}; [ -n "${KEEP_T:-}" ] || trap 'pkill -f "knotd -c $T/" 2>/dev/null; rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
REAL_KZ=$(command -v kzonecheck || true); REAL_KNOTC=$(command -v knotc || true); REAL_KNOTD=$(command -v knotd || true); REAL_KDIG=$(command -v kdig || true)

# ---- Umgebung + Block (alles unter $T statt /etc, /var/lib)
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR/backup.d"
OUT=$T/out.log; LOG=$T/act.log; : > "$OUT"; : > "$LOG"
ok() { echo "OK $*" >> "$OUT"; echo "OK $*"; }; warn() { echo "WARN $*" >> "$OUT"; echo "WARN $*"; }; fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; echo "DIE $*" >&2; exit 1; }; step() { echo "STEP $*" >> "$OUT"; }
FAILS=0; HAS_SYSTEMD=1; APP_USER=ghostnode
save_kv() { local f=$1 v; shift; : > "$f.tmp"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f.tmp"; done; mv "$f.tmp" "$f"; }
rand() { printf 'abcdefghij0123456789' | head -c "${1:-32}"; }
public_ip() { echo 203.0.113.10; }
install_quiet() { echo "apt $*" >> "$LOG"; }
KNOT_UP=1; is_active() { [ "$1" = knot ] && [ "$KNOT_UP" = 1 ]; }
svc() { echo "svc $*" >> "$LOG"; }
chgrp() { echo "chgrp $*" >> "$LOG"; }
install() { local a=() m mode=''; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m) mode=$2; shift 2 ;; -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
    for m in "${a[@]}"; do if [ "${#a[@]}" = 2 ] && [ -f "${a[0]}" ]; then cp "${a[0]}" "${a[1]}"; [ -n "$mode" ] && chmod "$mode" "${a[1]}"; return 0; fi; mkdir -p "$m"; [ -n "$mode" ] && chmod "$mode" "$m"; done; return 0; }
ss() { :; }
sleep() { :; }
ufw() { echo "ufw $*" >> "$LOG"; case "$*" in status) echo "Status: active" ;; esac; }
UFW_OFF=0
keymgr() { echo "keymgr $*" >> "$LOG"
    case "$*" in
        "-t gn-xfr hmac-sha256") printf '# hmac-sha256:gn-xfr:%s\nkey:\n  - id: gn-xfr\n    algorithm: hmac-sha256\n    secret: %s\n' "$MOCK_SECRET" "$MOCK_SECRET" ;;
        *" ds") local z=${*: -2:1}; printf '%s. DS 4242 13 2 %s\n%s. DS 4242 13 4 %s\n' "$z" "$(printf 'ab%.0s' {1..32})" "$z" "$(printf 'cd%.0s' {1..48})" ;;
    esac; }
MOCK_SECRET='UGxhdHpoYWx0ZXItVFNJRy1HaG9zdE5vZGUtVGVzdDAx'   # erfundener Platzhalter (44 Zeichen wie 32 Byte Base64)
KZ_FAIL=0
kzonecheck() { echo "kzonecheck $*" >> "$LOG"; [ "$KZ_FAIL" = 1 ] && { echo "error: [$2] semantic check failed (Platzhalter)"; return 1; }
    if [ -n "$REAL_KZ" ]; then "$REAL_KZ" "$@"; else return 0; fi; }
knotc() { echo "knotc $*" >> "$LOG"
    if [ "$1" = -c ] && [ "${3:-}" = conf-check ] && [ -n "$REAL_KNOTC" ]; then "$REAL_KNOTC" "$@"; return; fi
    return 0; }
# fremde/eigene Nameserver: Tabelle „SERVER|NAME|TYP“ → Antwortzeilen; NX-Namen → NXDOMAIN; RCODE je Server für fremde Namen
declare -A ANS NX RCODE; KDIG_LOG=$T/kdig.log; : > "$KDIG_LOG"
kdig() {
    local srv="" name="" typ="" short=0 a
    for a in "$@"; do case "$a" in @*) srv=${a#@} ;; +short) short=1 ;; +*|-*) ;; *) if [ -z "$name" ]; then name=$a; else typ=$a; fi ;; esac; done
    echo "$srv $name $typ" >> "$KDIG_LOG"
    local key="$srv|${name%.}|$typ" st=NOERROR
    [ -n "${NX[$srv|${name%.}]:-}" ] && st=NXDOMAIN
    [[ "$name" == gn-rekursionstest* ]] && st=${RCODE[$srv]:-REFUSED}
    if [ "$short" = 1 ]; then [ -n "${ANS[$key]:-}" ] && printf '%s\n' "${ANS[$key]}" | awk '{ $1=""; $2=""; $3=""; $4=""; sub(/^ +/, ""); print }'; return 0; fi
    echo ";; ->>HEADER<<- opcode: QUERY; status: $st; id: 1"
    [ -n "${ANS[$key]:-}" ] && printf '%s\n' "${ANS[$key]}"
    return 0
}
ans() { ANS["$1|$2|$3"]=$4; }   # ans SERVER NAME TYP "zeilen"
SSH_IN=$T/ssh.in; : > "$SSH_IN"
ssh() { echo "ssh $*" >> "$LOG"; cat >> "$SSH_IN"; return 0; }

DNS_DIR=$T/etc/dns; DNS_STATE=$T/state; DNS_UPLOAD_DIR=$T/requests; DNS_PAIR_FILE=$T/root/kopplung.txt; DNS_KEY=$T/knot/ghostnode-tsig.conf
KNOT_CONF=$T/knot/knot.conf; KNOT_DB=$T/knotdb; KNOT_ZDIR=$T/knotdb/zones; KNOT_RUN=$T/run; KNOT_USER=$(id -un)
mkdir -p "$T/knot" "$T/root" "$DNS_UPLOAD_DIR"
printf '# Original aus dem Paket\nserver:\n    rundir: "/run/knot"\n' > "$KNOT_CONF"
eval "$(sed -n '/^# >>> gn-dns/,/^# <<< gn-dns/p' "$SCRIPT")"
declare -F cmd_dns dns_install dns_commit dns_takeover dns_check dns_secondary_setup dns_export >/dev/null; t $(( $? == 0 )) "gn-dns-Block gefunden"
DOMAIN=gn.example; HR_HOST=hr.gn.example; BOT_HOST=discord.gn.example; TURN_HOST=turn.gn.example; VOICE_HOST=voice.gn.example
dns_ip6_public() { echo 2001:db8::10; }
run() { ARGS=("$@"); ( cmd_dns ) > "$T/screen.txt" 2>&1; }   # Unter-Shell: die() beendet nur den Aufruf

# ---- Prüfungen der Eingaben
for n in @ www _dmarc '*' '*.test' a.b-c.d _imaps._tcp WWW.GN.EXAMPLE. gn.example; do dns_name_norm "$n" gn.example >/dev/null; t $(( $? == 0 )) "Name gültig: $n"; done
is "$(dns_name_norm WWW.GN.EXAMPLE. gn.example)/$(dns_name_norm gn.example. gn.example)" "www/@" "Name: voll → relativ, klein"
for n in 'a b' 'a;b' '$(id)' '`id`' 'x.fremd.example.' '-x' 'a..b' "$(printf 'a\nb')" '../x' 'a/b' "$(printf '%0.sa' {1..70})"; do ! dns_name_norm "$n" gn.example >/dev/null; t $(( $? == 0 )) "Name abgelehnt: $(printf '%q' "$n")"; done
okv() { dns_rr_norm gn.example "$1" "$2" >/dev/null; t $(( $? == 0 )) "gültig: $1 $2"; }
badv() { ! dns_rr_norm gn.example "$1" "$2" >/dev/null; t $(( $? == 0 )) "abgelehnt: $1 $(printf '%q' "$2")"; }
okv A 192.0.2.1; okv AAAA 2001:db8::1; okv CNAME @; okv CNAME mail; okv CNAME host.fremd.example.; okv MX '10 mail.gn.example.'; okv TXT 'v=spf1 mx -all'
okv TXT 'v=DMARC1; p=quarantine; rua=mailto:postmaster@gn.example'; okv SRV '0 5 25566 gn.example.'; okv CAA '0 issue letsencrypt.org'; okv NS ns.fremd.example.
badv A 256.1.1.1; badv A 01.2.3.4; badv A '1.2.3.4; reboot'; badv AAAA '2001:db8::1 $(id)'; badv AAAA 'g::1'; badv CNAME 'a b'; badv CNAME '$(id)'
badv MX 'mail.gn.example.'; badv MX '70000 mail.'; badv MX '10 mail. extra'; badv TXT 'a"b'; badv TXT 'a\b'; badv TXT 'a|b'; badv TXT "$(printf 'a\nb')"
badv TXT '--unsigned'; badv TXT "$(printf 'x%.0s' {1..2049})"; badv SRV '0 5 25566'; badv SRV '0 5 99999 a.'; badv CAA '0 issue "a b"'; badv CAA '5 issue x'
badv PTR 'x.'; badv A ''; badv TXT "$(printf 'a\tb')"
is "$(dns_rr_norm gn.example MX '10 MAIL.GN.EXAMPLE.')" "10 mail" "MX: Ziel in der Zone wird relativ"
is "$(dns_rr_norm gn.example TXT '"v=DKIM1; k=rsa; " "p=ABC"')" "v=DKIM1; k=rsa; p=ABC" "TXT: Stücke werden zusammengefügt"
is "$(dns_rr_norm gn.example SRV '0 1 993 mail.gn.example.')" "0 1 993 mail" "SRV: Ziel relativ"
is "$(dns_serial_next 0)" "$(date +%Y%m%d)01" "Serial: erste des Tages"
is "$(dns_serial_next "$(date +%Y%m%d)07")" "$(date +%Y%m%d)08" "Serial: +1 am selben Tag"
is "$(dns_serial_next 2099010199)" "2099010200" "Serial: nie kleiner als vorher"

# ---- install (Primär)
ARGS=(install --sekundaer-ip=198.51.100.20); ( dns_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "install läuft durch $(grep DIE "$OUT")"
dns_load
is "$DNS_ROLE/$DNS_NS1/$DNS_NS2/$DNS_IP4/$DNS_IP6/$DNS_PEER_IP" "primaer/ns1.gn.example/ns2.gn.example/203.0.113.10/2001:db8::10/198.51.100.20" "Einstellungen: Rolle, Namen, Adressen"
has "$LOG" '^apt knot knot-dnsutils knot-dnssecutils$' || [ -n "$REAL_KZ" ]; t $(( $? == 0 )) "Pakete: knot knot-dnsutils knot-dnssecutils"
is "$(stat -c %a "$DNS_KEY")" "640" "TSIG-Schlüssel 0640"
has "$DNS_KEY" "^    secret: $MOCK_SECRET\$" && has "$DNS_KEY" '^    algorithm: hmac-sha256$' && has "$LOG" "chgrp $KNOT_USER .*tsig"; t $(( $? == 0 )) "TSIG: hmac-sha256, Gruppe knot"
is "$(stat -c %a "$DNS_DIR")" "750" "Zustand /etc/ghostnode/dns 0750"
[ -f "$KNOT_CONF.orig-ghostnode" ] && has "$KNOT_CONF.orig-ghostnode" 'Original aus dem Paket'; t $(( $? == 0 )) "Original-knot.conf einmal gesichert"
K=$KNOT_CONF
has "$K" 'listen: \[ 203\.0\.113\.10@53, 2001:db8::10@53 \]' && has "$K" '^    identity: ""$' && has "$K" '^    version: ""$' && has "$K" "^include: \"$DNS_KEY\"\$"
t $(( $? == 0 )) "knot.conf: nur öffentliche Adressen (systemd-resolved bleibt frei), Kennung/Version verborgen, Schlüssel per include"
has "$K" '^mod-rrl:$' && has "$K" 'global-module: mod-rrl/gn-rrl' && has "$K" 'rate-limit: 200'; t $(( $? == 0 )) "knot.conf: Antwort-Bremse (mod-rrl) für alle Zonen"
grep -A4 '^acl:' "$K" | grep -q 'address: \[ 198\.51\.100\.20 \]' && grep -A4 '^acl:' "$K" | grep -q 'key: gn-xfr' && grep -A4 '^acl:' "$K" | grep -q 'action: transfer' && has "$K" 'notify: gn-sekundaer'
t $(( $? == 0 )) "knot.conf: Übertragung nur an die IP von ns2 mit Schlüssel, NOTIFY an ns2"
! grep -q "$MOCK_SECRET" "$K" "$DNS_CONF" "$T/screen.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Schlüssel steht nicht in knot.conf, dns.conf, Ausgabe oder Befehlszeilen"
has "$LOG" "ufw allow 53 comment" && has "$CONF_DIR/backup.d/dns.sh" 'zone-backup \+backupdir' && has "$CONF_DIR/backup.d/dns.sh" 'tar -czf "\$W/dns\.tar\.gz"' || [ ! -d "$CONF_DIR/backup.d" ]
t $(( $? == 0 )) "Firewall 53 (tcp+udp), Backup-Hook (Zonen, Schlüssel, knot.conf)"
dns_backup_hook_text > "$T/hook.sh"; bash -n "$T/hook.sh"; t $(( $? == 0 )) "Backup-Hook: gültiges Shell-Skript"
has "$T/hook.sh" "${KNOT_DB#/}/keys" && has "$T/hook.sh" "${DNS_KEY#/}"; t $(( $? == 0 )) "Backup-Hook enthält DNSSEC-Schlüssel und TSIG (Archiv verschlüsselt ghostnode-backup mit age)"

# ---- domain add (Vorlage ghostnode) + Mailcow-Einträge über den vorhandenen Helfer
mcow_installed() { return 0; }; mcow_site_ok() { return 0; }; mcow_load() { MCOW_HOST=mail.gn.example; }
mcow_site() { case "$*" in "domain list") printf 'gn.example ghostnode an 3\nanders.example zusatz an 0\n' ;; "domain add gn.example") printf 'domain=gn.example\ncreated=0\ndkim_created=0\nselector=dkim\ndkim_txt=v=DKIM1;k=rsa;t=s;s=email;p=MIIBIjANPLATZHALTER%s\n' "$(printf 'Q%.0s' {1..300})" ;; esac; }
eval "$(sed -n '/^mcow_dns_records() {/,/^}/p' "$SCRIPT")"
: > "$OUT"; run domain add gn.example; is "$?" "0" "domain add läuft durch $(grep DIE "$OUT")"
Z=$KNOT_ZDIR/gn.example.zone; R=$DNS_DIR/zonen/gn.example.rr
has "$Z" "^@	3600	IN	SOA	ns1\.gn\.example\. hostmaster\.gn\.example\. $(date +%Y%m%d)01 " && has "$Z" '^@	3600	IN	NS	ns1\.gn\.example\.$' && has "$Z" '^@	3600	IN	NS	ns2\.gn\.example\.$'
t $(( $? == 0 )) "Zone: SOA mit Serial JJJJMMTT01, NS ns1/ns2"
has "$Z" '^ns1	3600	IN	A	203\.0\.113\.10$' && has "$Z" '^ns2	3600	IN	A	198\.51\.100\.20$' && has "$Z" '^ns1	3600	IN	AAAA	2001:db8::10$'; t $(( $? == 0 )) "Glue: ns1/ns2 in der eigenen Zone"
has "$Z" '^@	3600	IN	A	203\.0\.113\.10$' && has "$Z" '^www	3600	IN	CNAME	@$' && has "$Z" '^hr	3600	IN	A' && has "$Z" '^discord	3600	IN	A' && has "$Z" '^voice	3600	IN	AAAA	2001:db8::10$'
t $(( $? == 0 )) "Vorlage: Server-Adresse, www und die Dienste dieses Servers"
has "$Z" '^@	3600	IN	MX	10 mail$' && has "$Z" '^_dmarc	3600	IN	TXT	"v=DMARC1; p=quarantine; adkim=s; aspf=s"$' && has "$Z" '^_imaps\._tcp	3600	IN	SRV	0 1 993 mail$' && has "$Z" '^dkim\._domainkey	3600	IN	TXT	"v=DKIM1;'
t $(( $? == 0 )) "Mailcow-Domain: MX, DMARC, SRV, DKIM aus mcow_dns_records (nicht doppelt von Hand)"
l=$(grep '^dkim\._domainkey' "$Z"); [[ "$l" == *'" "'* ]] && ! grep -qE '"[^"]{256,}"' <<<"$l"; t $(( $? == 0 )) "langer DKIM-Wert in Stücke ≤ 255 Zeichen geteilt"
is "$(grep -c '	MX	' "$Z")" "1" "MX nicht doppelt"
has "$K" '^  - domain: gn\.example$' && has "$DNS_ZLIST" '^gn\.example$'; t $(( $? == 0 )) "Zone in knot.conf und Zonenliste"
is "$(stat -c %a "$Z")" "640" "Zonendatei 0640"
: > "$OUT"; run domain add gn.example; has "$OUT" 'DIE Zone gn.example gibt es schon'; t $(( $? == 0 )) "domain add: doppelt abgelehnt"
: > "$OUT"; run domain add 'x;reboot'; has "$OUT" 'DIE Ungültige Domain'; t $(( $? == 0 )) "domain add: ungültige Domain abgelehnt"
mcow_installed() { return 1; }
run domain add sylvan.example --vorlage=leer; is "$(wc -l < "$DNS_DIR/zonen/sylvan.example.rr" | tr -d ' ')" "0" "Vorlage „leer“: nur SOA/NS"
! has "$KNOT_ZDIR/sylvan.example.zone" '^ns1	'; t $(( $? == 0 )) "kein Glue für fremde Domain (ns1 liegt in gn.example)"

# ---- Einträge: add/del/aendern, Serial, Sicherung, Prüfung
S0=$(dns_zone_serial "$Z")
: > "$OUT"; run eintrag add gn.example atm-test A 192.0.2.55 --ttl=600; is "$?" "0" "eintrag add $(grep DIE "$OUT")"
has "$Z" '^atm-test	600	IN	A	192\.0\.2\.55$'; t $(( $? == 0 )) "Eintrag in der Zone (TTL 600)"
S1=$(dns_zone_serial "$Z"); [ "$S1" -gt "$S0" ]; t $(( $? == 0 )) "Serial erhöht ($S0 → $S1)"
ls "$DNS_DIR/sicherung/gn.example.zone."* >/dev/null 2>&1 && grep -q "$S0" "$(ls -t "$DNS_DIR/sicherung/gn.example.zone."* | head -1)"; t $(( $? == 0 )) "alte Zone als Kopie gesichert"
has "$LOG" 'knotc -c .* zone-reload gn\.example'; t $(( $? == 0 )) "Knot lädt die Zone neu"
run eintrag add gn.example _minecraft._tcp.atm-test SRV 0 5 25566 gn.example.; has "$Z" '^_minecraft\._tcp\.atm-test	3600	IN	SRV	0 5 25566 @$'; t $(( $? == 0 )) "SRV mit mehreren Wörtern als Wert"
run eintrag add gn.example @ TXT 'google-site-verification=PLATZHALTER123'; has "$Z" '^@	3600	IN	TXT	"google-site-verification=PLATZHALTER123"$'; t $(( $? == 0 )) "TXT am Hauptnamen"
run eintrag aendern gn.example atm-test A 192.0.2.55 192.0.2.56 --ttl=300; has "$Z" '^atm-test	300	IN	A	192\.0\.2\.56$' && ! has "$Z" '192\.0\.2\.55'; t $(( $? == 0 )) "Eintrag ändern (Wert + TTL)"
run eintrag del gn.example atm-test A; ! has "$Z" '^atm-test	'; t $(( $? == 0 )) "Eintrag löschen"
: > "$OUT"; run eintrag del gn.example gibtsnicht A; has "$OUT" 'DIE Kein passender Eintrag'; t $(( $? == 0 )) "Löschen ohne Treffer: Fehler"
cp "$Z" "$T/z.before"; cp "$R" "$T/r.before"
for bad in 'www;reboot|A|1.2.3.4' 'x|A|1.2.3.4;id' 'x|TXT|a"b' 'x|PTR|y.' '@|NS|ns.fremd.example.' 'x|A|$(id)' "x|TXT|$(printf 'a\nb')" "x|TXT|$(printf 'a\rb')" 'x|MX|10 `id`.'; do
    : > "$OUT"; IFS='|' read -r -d '' a b c <<<"$bad"; c=${c%$'\n'}; run eintrag add gn.example "$a" "$b" "$c"; has "$OUT" '^DIE '
    t $(( $? == 0 )) "Einschleusung/ungültig abgelehnt: $(printf '%q' "$bad")"
done
cmp -s "$Z" "$T/z.before" && cmp -s "$R" "$T/r.before"; t $(( $? == 0 )) "abgelehnte Eingaben ändern nichts"
KZ_FAIL=1; : > "$OUT"; S2=$(dns_zone_serial "$Z")
run eintrag add gn.example neu A 192.0.2.77; has "$OUT" 'DIE Zonenprüfung \(kzonecheck\) für gn\.example fehlgeschlagen'; t $(( $? == 0 )) "kzonecheck schlägt fehl → klare Meldung"
cmp -s "$Z" "$T/z.before" && cmp -s "$R" "$T/r.before" && [ "$(dns_zone_serial "$Z")" = "$S2" ] && ! ls "$DNS_DIR"/.zone.* >/dev/null 2>&1; t $(( $? == 0 )) "kzonecheck-Fehler: alte Zone bleibt aktiv, keine Reste"
KZ_FAIL=0
run eintrag add gn.example ftp CNAME @; run eintrag add gn.example ftp A 192.0.2.9
[ -n "$REAL_KZ" ] && { has "$OUT" 'DIE Zonenprüfung'; t $(( $? == 0 )) "echtes kzonecheck: CNAME neben A abgelehnt"; }
run eintrag liste gn.example; grep -q '_minecraft._tcp.atm-test' "$T/screen.txt" && grep -q 'ns1.gn.example. (automatisch)' "$T/screen.txt"; t $(( $? == 0 )) "eintrag liste"

# ---- Import (BIND, z. B. Export eines Anbieters): NS/SOA ersetzt, Klammern, $ORIGIN/$TTL, ungültige Zeilen übersprungen
cat > "$T/import.zone" <<'EOF'
$ORIGIN imp.example.
$TTL 7200
@   IN SOA ns.anbieter.example. root.anbieter.example. ( 2020010101 ; serial
        3600 900 1209600 300 )
@       IN NS  ns.anbieter.example.
@       IN NS  ns2.anbieter.example.
@   300 IN A   192.0.2.80
        IN MX  10 mail.imp.example.
mail    IN A   192.0.2.81
www     IN CNAME imp.example.
@       IN TXT "v=spf1 mx -all"
sel._domainkey IN TXT ( "v=DKIM1; k=rsa; "
        "p=PLATZHALTERSCHLUESSEL" )
_sip._tcp IN SRV 10 5 5060 sip.anbieter.example.
sub     IN NS  ns.delegiert.example.
evil    IN TXT "a\"; reboot"
weird   IN HINFO "x" "y"
$INCLUDE /etc/shadow
EOF
: > "$OUT"; run import imp.example --datei="$T/import.zone"; is "$?" "0" "import läuft durch $(grep DIE "$OUT")"
IZ=$KNOT_ZDIR/imp.example.zone
has "$IZ" '^@	3600	IN	NS	ns1\.gn\.example\.$' && ! grep -q 'IN	NS	ns\.anbieter' "$IZ" && ! grep -q '2020010101' "$IZ"; t $(( $? == 0 )) "Import: NS am Hauptnamen + SOA ersetzt"
has "$IZ" '^@	300	IN	A	192\.0\.2\.80$' && has "$IZ" '^@	7200	IN	MX	10 mail$' && has "$IZ" '^www	7200	IN	CNAME	@$' && has "$IZ" '^sel\._domainkey	7200	IN	TXT	"v=DKIM1; k=rsa; p=PLATZHALTERSCHLUESSEL"$'
t $(( $? == 0 )) "Import: TTL, Namen ohne Besitzer, Klammern, TXT-Stücke"
has "$IZ" '^sub	7200	IN	NS	ns\.delegiert\.example\.$' && has "$IZ" '^_sip\._tcp	7200	IN	SRV	10 5 5060 sip\.anbieter\.example\.$'; t $(( $? == 0 )) "Import: Unter-Delegation und SRV bleiben"
! grep -q 'evil\|HINFO\|shadow\|reboot' "$IZ" && grep -q 'INCLUDE nicht unterstützt' "$T/screen.txt" && ! grep -q 'root:' "$T/screen.txt"; t $(( $? == 0 )) "Import: Escape/unbekannte Typen/\$INCLUDE übersprungen, Inhalt fremder Dateien nie gelesen"
# aus der Zentrale hochgeladen: nur normale Dateien, Verweise abgelehnt
sed 's/imp\.example/imp2.example/g' "$T/import.zone" > "$DNS_UPLOAD_DIR/dnsimport-0123456789abcdef.zone"
: > "$OUT"; run import imp2.example --web-datei=0123456789abcdef; has "$IZ" . && [ -f "$KNOT_ZDIR/imp2.example.zone" ] && [ ! -e "$DNS_UPLOAD_DIR/dnsimport-0123456789abcdef.zone" ]; t $(( $? == 0 )) "Upload aus der Zentrale: importiert und gelöscht"
ln -s /etc/passwd "$DNS_UPLOAD_DIR/dnsimport-fedcba9876543210.zone"
: > "$OUT"; run import imp3.example --web-datei=fedcba9876543210; has "$OUT" 'DIE Hochgeladene Datei nicht gefunden' && [ ! -f "$KNOT_ZDIR/imp3.example.zone" ]; t $(( $? == 0 )) "Upload als Verweis (Symlink) abgelehnt"
: > "$OUT"; run import imp3.example '--web-datei=../../etc/x'; has "$OUT" 'DIE Ungültige Datei-Kennung'; t $(( $? == 0 )) "Upload-Kennung streng geprüft"

# ---- Übernahme der öffentlichen Einträge (fremder Nameserver als Tabelle, erfundene Werte)
P=ns.anbieter.example; D=take.example; IPX=192.0.2.200
ans "" "$D" NS "$D. 3600 IN NS $P."
for n in "" mail post atm9 '*' "gn-probe-abcdefghij"; do :; done
ans $P "$D" A "$D. 3600 IN A $IPX"
ans $P "$D" MX "$D. 3600 IN MX 10 mail.$D."
ans $P "$D" TXT "$D. 3600 IN TXT \"google-site-verification=PLATZHALTER\""$'\n'"$D. 3600 IN TXT \"v=spf1 mx -all\""
ans $P "$D" NS "$D. 3600 IN NS $P."
ans $P "gn-probe-abcdefghij.$D" A "gn-probe-abcdefghij.$D. 3600 IN A $IPX"      # Platzhalter *
ans $P "mail.$D" A "mail.$D. 3600 IN A $IPX"
ans $P "post.$D" MX "post.$D. 3600 IN MX 10 mail.$D."
ans $P "post.$D" TXT "post.$D. 3600 IN TXT \"v=spf1 mx -all\""
ans $P "_dmarc.$D" TXT "_dmarc.$D. 3600 IN TXT \"v=DMARC1; p=quarantine; rua=mailto:postmaster@$D\""
ans $P "_imaps._tcp.$D" SRV "_imaps._tcp.$D. 3600 IN SRV 0 1 993 mail.$D."
ans $P "atm9.$D" A "atm9.$D. 3600 IN A $IPX"
ans $P "_minecraft._tcp.atm9.$D" SRV "_minecraft._tcp.atm9.$D. 3600 IN SRV 0 5 25566 $D."
ans $P "spiel7.$D" A "spiel7.$D. 3600 IN A 192.0.2.201"
ans $P "gn2026._domainkey.$D" TXT "gn2026._domainkey.$D. 3600 IN TXT \"v=DKIM1; k=rsa; \" \"p=ALTERDNSWERT\""
for n in www shop; do ans $P "$n.$D" A "$n.$D. 3600 IN A $IPX"; done   # nur durch * beantwortet
MAIL_DKIM_SELECTOR=gn2026
dns_local_dkim() { [ "$1" = take.example ] && printf 'gn2026\tv=DKIM1; k=rsa; p=SERVERWERT\n'; return 0; }
: > "$OUT"; run uebernehmen $D --namen=spiel7; is "$?" "0" "uebernehmen (Vorschau) läuft durch $(grep DIE "$OUT")"
PV=$DNS_DIR/vorschau/$D.tsv
[ ! -f "$KNOT_ZDIR/$D.zone" ] && ! dns_has_zone $D; t $(( $? == 0 )) "Vorschau ändert nichts (ohne --aktivieren)"
has "$PV" "^@	3600	A	$IPX\$" && has "$PV" '^@	3600	MX	10 mail$' && has "$PV" '^@	3600	TXT	google-site-verification=PLATZHALTER$' && has "$PV" '^@	3600	TXT	v=spf1 mx -all$'
t $(( $? == 0 )) "Vorschau: Hauptname A, MX, beide TXT"
has "$PV" '^post	3600	MX	10 mail$' && has "$PV" '^post	3600	TXT	v=spf1 mx -all$' && has "$PV" '^_dmarc	3600	TXT	v=DMARC1; p=quarantine; rua=mailto:postmaster@take\.example$' && has "$PV" '^_imaps\._tcp	3600	SRV	0 1 993 mail$'
t $(( $? == 0 )) "Vorschau: post (MX/TXT), DMARC, SRV"
has "$PV" "^\*	3600	A	$IPX\$"; t $(( $? == 0 )) "Platzhalter * erkannt (zufälliger Name)"
has "$PV" "^atm9	3600	A	$IPX\$" && has "$PV" '^_minecraft\._tcp\.atm9	3600	SRV	0 5 25566 @$'; t $(( $? == 0 )) "Name mit Unter-SRV bleibt, obwohl * gleich antwortet (_minecraft._tcp.<name>)"
has "$PV" '^spiel7	3600	A	192\.0\.2\.201$'; t $(( $? == 0 )) "--namen: zusätzlicher Name gefunden"
has "$PV" '^mail	3600	A' || grep -q '^abgedeckt=.*mail' "$DNS_DIR/vorschau/$D.meta"; t $(( $? == 0 )) "mail: übernommen oder als vom * abgedeckt vermerkt"
! has "$PV" '^www	' && ! has "$PV" '^shop	' && grep -q '^abgedeckt=.*www' "$DNS_DIR/vorschau/$D.meta"; t $(( $? == 0 )) "Namen, die nur * beantwortet, nicht einzeln übernommen (vermerkt)"
has "$PV" '^gn2026\._domainkey	3600	TXT	v=DKIM1; k=rsa; p=SERVERWERT$' && ! has "$PV" 'ALTERDNSWERT'; t $(( $? == 0 )) "DKIM vom Server statt aus dem DNS"
! has "$PV" '	NS	' && ! has "$PV" 'SOA'; t $(( $? == 0 )) "NS/SOA nicht übernommen (werden ersetzt)"
grep -q 'STAND' "$T/screen.txt" && grep -q 'neu  *atm9' "$T/screen.txt"; t $(( $? == 0 )) "Vorschau-Tabelle mit Stand"
! grep -q "$IPX" "$SCRIPT"; t $(( $? == 0 )) "keine Werte fest im Script"
: > "$OUT"; run uebernehmen $D --aus-vorschau --aktivieren; is "$?" "0" "Vorschau aktivieren $(grep DIE "$OUT")"
dns_has_zone $D && has "$KNOT_ZDIR/$D.zone" '^_minecraft\._tcp\.atm9	3600	IN	SRV	0 5 25566 @$' && has "$KNOT_ZDIR/$D.zone" '^@	3600	IN	NS	ns1\.gn\.example\.$'; t $(( $? == 0 )) "aktiviert: Zone mit ns1/ns2"
# Vergleich mit aktiver Zone: geänderter Wert → „anders“, fehlender → „entfällt“
ans $P "spiel7.$D" A "spiel7.$D. 3600 IN A 192.0.2.202"; unset "ANS[$P|post.$D|TXT]"
run uebernehmen $D --namen=spiel7 --von=$P; grep -q 'anders  *spiel7' "$T/screen.txt" && grep -q 'entfällt  *post' "$T/screen.txt"; t $(( $? == 0 )) "Vorschau vergleicht: anders / entfällt"

# ---- DNSSEC
: > "$LOG"; run dnssec an gn.example; has "$K" '^    template: gn-signiert$' && has "$K" 'dnssec-policy: gn-auto' && has "$K" 'algorithm: ecdsap256sha256' && has "$K" 'zsk-lifetime: 30d'
t $(( $? == 0 )) "DNSSEC an: Zone signiert (ECDSA P-256, ZSK-Wechsel automatisch)"
grep -q 'DS 4242 13 2' "$T/screen.txt"; t $(( $? == 0 )) "DS-Eintrag (SHA-256) für den Registrar angezeigt"
: > "$OUT"; run dnssec aus gn.example < /dev/null; has "$OUT" 'WARN Erst den DS-Eintrag beim Registrar löschen' && has "$OUT" 'DIE Bestätigen mit' && dns_dnssec_on gn.example; t $(( $? == 0 )) "DNSSEC aus: Warnung, ohne Bestätigung nichts"
run dnssec aus gn.example --ja; ! dns_dnssec_on gn.example && ! has "$K" 'template: gn-signiert' && has "$LOG" 'zone-purge gn\.example \+journal'; t $(( $? == 0 )) "DNSSEC aus mit --ja: unsigniert neu geladen"
run dnssec an gn.example

# ---- Sekundär koppeln: Datei 0600 + über SSH (Schlüssel nur über stdin)
: > "$OUT"; run sekundaer kopplung; is "$(stat -c %a "$DNS_PAIR_FILE")" "600" "Kopplungsdatei 0600"
has "$DNS_PAIR_FILE" "^DNS_TSIG_SECRET='$MOCK_SECRET'\$" && has "$DNS_PAIR_FILE" "^DNS_PRIMARY_IP='203\.0\.113\.10'\$" && has "$DNS_PAIR_FILE" "^DNS_ZONES='.*gn\.example.*'\$"
t $(( $? == 0 )) "Kopplungsdatei: IP, Schlüssel, Zonen"
! grep -q "$MOCK_SECRET" "$T/screen.txt" "$OUT"; t $(( $? == 0 )) "Schlüssel nicht auf dem Bildschirm"
: > "$LOG"; : > "$SSH_IN"; : > "$OUT"; run sekundaer verbinden root@ns2.host.example; is "$?" "0" "verbinden $(grep DIE "$OUT")"
grep -q "DNS_TSIG_SECRET='$MOCK_SECRET'" "$SSH_IN" && ! grep -q "$MOCK_SECRET" "$LOG" "$T/screen.txt"; t $(( $? == 0 )) "verbinden: Schlüssel über ssh-stdin, nie in argv/Ausgabe"
has "$LOG" "^ssh -o BatchMode=yes .* root@ns2\.host\.example " && dns_load && [ "$DNS_PEER_SSH" = root@ns2.host.example ]; t $(( $? == 0 )) "verbinden: Schlüssel-Anmeldung (BatchMode), Ziel gespeichert"
for h in '-oProxyCommand=id' 'root@host;id' 'root@$(id)' 'host' ''; do : > "$OUT"; run sekundaer verbinden "$h"; has "$OUT" 'DIE Aufruf: ghostnode dns sekundaer verbinden'; t $(( $? == 0 )) "SSH-Ziel abgelehnt: $(printf '%q' "$h")"; done
: > "$LOG"; : > "$SSH_IN"; run domain add neu.example --vorlage=leer; has "$LOG" "ssh .* root@ns2\.host\.example ghostnode dns sekundaer zonen-sync --stdin --leise" && grep -qx 'neu.example' "$SSH_IN"
t $(( $? == 0 )) "domain add meldet die Zonenliste an ns2 (verbinden)"
: > "$LOG"; : > "$SSH_IN"; run domain remove neu.example; grep -qx 'gn.example' "$SSH_IN" && ! grep -qx 'neu.example' "$SSH_IN"; t $(( $? == 0 )) "domain remove meldet die Zonenliste an ns2"
ls "$DNS_DIR/sicherung/neu.example.zone.entfernt-"* >/dev/null 2>&1 && [ ! -f "$KNOT_ZDIR/neu.example.zone" ] && ! has "$K" 'domain: neu\.example'; t $(( $? == 0 )) "domain remove: Zone aus Knot, Datei als Kopie mit Zeitstempel"

# ---- Sekundär einrichten (eigene Umgebung = zweiter Server ohne GhostNode-Installation)
S=$T/sek; mkdir -p "$S/etc" "$S/knot" "$S/root"; cp "$DNS_PAIR_FILE" "$S/root/k.txt"; chmod 600 "$S/root/k.txt"
(
    CONF_DIR=$S/etc; DNS_DIR=$S/etc/dns; DNS_CONF=$DNS_DIR/dns.conf; DNS_ZLIST=$DNS_DIR/zonen.list; DNS_SECLIST=$DNS_DIR/dnssec.list; DNS_RR_DIR=$DNS_DIR/zonen; DNS_BAK=$DNS_DIR/sicherung; DNS_PREV=$DNS_DIR/vorschau
    DNS_KEY=$S/knot/ghostnode-tsig.conf; KNOT_CONF=$S/knot/knot.conf; KNOT_DB=$S/db; KNOT_ZDIR=$S/db/zones; DOMAIN=""
    public_ip() { echo 198.51.100.20; }; dns_ip6_public() { :; }
    : > "$OUT"; ARGS=(sekundaer einrichten --datei="$S/root/k.txt"); ( cmd_dns ) > "$S/screen.txt" 2>&1; echo "rc=$?" >> "$S/screen.txt"
    dns_load; echo "$DNS_ROLE/$DNS_PEER_IP/$DNS_IP4" > "$S/role"
)
grep -q 'rc=0' "$S/screen.txt"; t $(( $? == 0 )) "sekundaer einrichten läuft durch $(grep DIE "$OUT")"
is "$(cat "$S/role")" "sekundaer/203.0.113.10/198.51.100.20" "Sekundär: Rolle, Primär-IP, eigene IP"
[ ! -e "$S/root/k.txt" ]; t $(( $? == 0 )) "Kopplungsdatei nach dem Einrichten gelöscht"
is "$(stat -c %a "$S/knot/ghostnode-tsig.conf")" "640" "Sekundär: Schlüsseldatei 0640"
SK=$S/knot/knot.conf
grep -A3 '^remote:' "$SK" | grep -q 'address: \[ 203\.0\.113\.10@53, 2001:db8::10@53 \]' && has "$SK" 'master: gn-primaer' && grep -A5 '^acl:' "$SK" | grep -q 'action: notify' && grep -A5 '^acl:' "$SK" | grep -q 'address: \[ 203\.0\.113\.10, 2001:db8::10 \]' && grep -A5 '^acl:' "$SK" | grep -q 'key: gn-xfr'
t $(( $? == 0 )) "Sekundär: holt nur vom Primär, NOTIFY nur von dessen IP mit Schlüssel"
! has "$SK" 'action: transfer' && ! has "$SK" 'dnssec-signing'; t $(( $? == 0 )) "Sekundär: gibt keine Zonen weiter, signiert nicht selbst"
has "$SK" '^  - domain: gn\.example$' && has "$SK" '^  - domain: take\.example$'; t $(( $? == 0 )) "Sekundär: Zonen aus der Kopplung"
! grep -q "$MOCK_SECRET" "$S/screen.txt" "$SK" "$S/etc/dns/dns.conf"; t $(( $? == 0 )) "Sekundär: Schlüssel nur in der Schlüsseldatei"
(
    CONF_DIR=$S/etc; DNS_DIR=$S/etc/dns; DNS_CONF=$DNS_DIR/dns.conf; DNS_ZLIST=$DNS_DIR/zonen.list; DNS_KEY=$S/knot/ghostnode-tsig.conf; KNOT_CONF=$S/knot/knot.conf; KNOT_DB=$S/db; KNOT_ZDIR=$S/db/zones
    DNS_RR_DIR=$DNS_DIR/zonen; DNS_BAK=$DNS_DIR/sicherung; DNS_PREV=$DNS_DIR/vorschau
    printf 'gn.example\nneu2.example\nböse;id\n../x\n' | { ARGS=(sekundaer zonen-sync --stdin); cmd_dns; } > /dev/null 2>&1
)
has "$SK" 'domain: neu2\.example' && ! has "$SK" 'domain: take\.example' && ! has "$SK" 'id$'; t $(( $? == 0 )) "zonen-sync: Liste vom Primär übernommen, ungültige Namen verworfen"
cp "$DNS_PAIR_FILE" "$S/root/k2.txt"; chmod 600 "$S/root/k2.txt"; sed -i "s/^DNS_PRIMARY_IP=.*/DNS_PRIMARY_IP='1.2.3.4; reboot'/" "$S/root/k2.txt"
( CONF_DIR=$S/etc2; DNS_DIR=$S/etc2/dns; DNS_CONF=$DNS_DIR/dns.conf; DNS_KEY=$S/knot/x.conf; KNOT_CONF=$S/knot/k2.conf; : > "$OUT"; ARGS=(sekundaer einrichten --datei="$S/root/k2.txt"); cmd_dns ) >/dev/null 2>&1
has "$OUT" 'DIE Kopplungsdatei: IP des Primär-Servers ungültig' && [ ! -f "$S/knot/k2.conf" ]; t $(( $? == 0 )) "Kopplungsdatei mit fremden Werten abgelehnt (wird nie ausgeführt)"

# ---- Prüfen: Serial, Rekursion, Delegation, Glue, DNSSEC
ans 203.0.113.10 gn.example SOA "gn.example. 3600 IN SOA ns1.gn.example. hostmaster.gn.example. 2026120503 3600 900 1209600 300"
ans 198.51.100.20 gn.example SOA "gn.example. 3600 IN SOA ns1.gn.example. hostmaster.gn.example. 2026120503 3600 900 1209600 300"
ans "" example NS "example. 3600 IN NS a.tld-server.example."
ans a.tld-server.example gn.example NS "gn.example. 3600 IN NS ns1.gn.example."$'\n'"gn.example. 3600 IN NS ns2.gn.example."$'\n'"ns1.gn.example. 3600 IN A 203.0.113.10"$'\n'"ns2.gn.example. 3600 IN A 198.51.100.20"
ans a.tld-server.example gn.example DS "gn.example. 3600 IN DS 4242 13 2 abab"
RCODE[203.0.113.10]=REFUSED; RCODE[198.51.100.20]=REFUSED
: > "$OUT"; FAILS=0; run pruefen gn.example; is "$?" "0" "pruefen: alles in Ordnung → Rückgabe 0 $(grep -E 'FAIL|DIE' "$OUT" | head -3)"
has "$OUT" 'OK ns2 \(198\.51\.100\.20\): Serial 2026120503 – gleich' && has "$OUT" 'OK Rekursion aus auf 203\.0\.113\.10' && has "$OUT" 'OK Delegation bei example' && has "$OUT" 'OK Glue ns1\.gn\.example → 203\.0\.113\.10' && has "$OUT" 'OK DNSSEC-Kette'
t $(( $? == 0 )) "pruefen: Serial gleich, Rekursion aus, Delegation, Glue, DNSSEC-Kette"
grep -q 'Nameserver/Glue (Host-Objekt) anlegen: ns1.gn.example → 203.0.113.10 und 2001:db8::10' "$DNS_STATE/check-gn.example.tsv" && grep -q '^step	.*umstellen' "$DNS_STATE/check-gn.example.tsv"
t $(( $? == 0 )) "pruefen: Schritte beim Registrar (Glue mit IPs, dann NS umstellen) – auch für die Zentrale"
RCODE[198.51.100.20]=NOERROR; ans 198.51.100.20 gn.example SOA "gn.example. 3600 IN SOA ns1.gn.example. hostmaster.gn.example. 2026120502 3600 900 1209600 300"
: > "$OUT"; run pruefen gn.example; is "$?" "1" "pruefen: offener Resolver → Fehler"
has "$OUT" 'FAIL 198\.51\.100\.20 beantwortet fremde Namen \(NOERROR\) – offener Resolver' && has "$OUT" 'WARN ns2 .*Serial 2026120502 ≠ 2026120503'; t $(( $? == 0 )) "pruefen: Rekursion an + Serial ungleich erkannt"
unset "ANS[a.tld-server.example|gn.example|DS]"; run dnssec aus gn.example --ja; ans a.tld-server.example gn.example DS "gn.example. 3600 IN DS 999 13 2 ffff"; RCODE[198.51.100.20]=REFUSED
: > "$OUT"; run pruefen gn.example; has "$OUT" 'FAIL Bei example steht ein DS-Eintrag, die Zone hier ist aber unsigniert'; t $(( $? == 0 )) "pruefen: alter DS beim Registrar bei unsignierter Zone"
ans "" ns1.gn.example A "ns1.gn.example. 3600 IN A 203.0.113.10"; ans "" ns2.gn.example A "ns2.gn.example. 3600 IN A 192.0.2.99"
: > "$OUT"; run pruefen sylvan.example; grep -q 'A-Eintrag ns2 → 198.51.100.20 anlegen' "$DNS_STATE/check-sylvan.example.tsv" && ! grep -q 'A-Eintrag ns1 ' "$DNS_STATE/check-sylvan.example.tsv"
t $(( $? == 0 )) "pruefen (fremde Domain): Hinweis, wenn ns1/ns2 noch nicht auflösbar sind"
! grep -rq "$MOCK_SECRET" "$DNS_STATE" "$OUT"; t $(( $? == 0 )) "Prüfung/Stand ohne Schlüssel"

# ---- Export für die Zentrale
if command -v python3 >/dev/null; then
    dns_export; J=$DNS_STATE/dns.json
    python3 -c 'import json,sys; j=json.load(open(sys.argv[1])); z={x["domain"]:x for x in j["zones"]}
assert j["role"]=="primaer" and j["ns1"]=="ns1.gn.example" and j["peer_ip"]=="198.51.100.20" and j["tsig"] is True
assert any(r["name"]=="_minecraft._tcp.atm-test" for r in z["gn.example"]["records"])
assert z["gn.example"]["check"]["items"] and z["take.example"]["preview"] is not None
assert "secret" not in open(sys.argv[1]).read().lower()' "$J"
    t $(( $? == 0 )) "dns.json: Rolle, Zonen, Einträge, Prüfung, Vorschau – ohne Schlüssel"
    is "$(stat -c %a "$J")" "640" "dns.json 0640 (Gruppe der Webseite)"
fi

# ---- Agent (Zentrale → Aufträge): dns_* nur in streng geprüfter Form, Argumente einzeln, nie über eine Shell
sed -n "/^# ---- 🌐 DNS (eigene Nameserver/,/^# ---- Ende DNS/p" "$SCRIPT" > "$T/agent_dns.py"
python3 - "$T/agent_dns.py" > "$T/agent.txt" 2>&1 <<'PY2'
import re, os, sys, json, time, subprocess
S = '/nonexistent'; ROOT_SCRIPT = '/opt/gn/server/ghostnode-root.sh'
def active(n): return True
def exists(n): return True
exec(open(sys.argv[1]).read())
good = [('dns_export', ''), ('dns_sync', ''), ('dns_zone_add', 'gn.example'), ('dns_zone_add', 'gn.example leer'), ('dns_zone_del', 'gn.example'), ('dns_check', 'gn.example'),
        ('dns_takeover', 'gn.example'), ('dns_takeover', 'gn.example spiel7,_minecraft._tcp.atm9'), ('dns_takeover_on', 'gn.example'), ('dns_dnssec', 'gn.example an'),
        ('dns_dnssec', 'gn.example aus'), ('dns_import', 'gn.example 0123456789abcdef'), ('dns_rr_add', 'gn.example|www|A|3600|192.0.2.1'),
        ('dns_rr_add', 'gn.example|@|TXT|600|v=spf1 mx -all'), ('dns_rr_del', 'gn.example|www|A|'), ('dns_rr_del', 'gn.example|www|A|192.0.2.1'),
        ('dns_rr_edit', 'gn.example|www|A|192.0.2.1|300|192.0.2.2')]
bad = [('dns_export', 'x'), ('dns_zone_add', 'gn.example;id'), ('dns_zone_add', 'gn.example böse'), ('dns_zone_add', '-x.example'), ('dns_zone_del', 'a b'),
       ('dns_dnssec', 'gn.example an --ja'), ('dns_takeover', 'gn.example $(id)'), ('dns_takeover', 'gn.example @'), ('dns_import', 'gn.example ../../etc'),
       ('dns_rr_add', 'gn.example|www|PTR|3600|x.'), ('dns_rr_add', 'gn.example|www|A|30|192.0.2.1'), ('dns_rr_add', 'gn.example|w w|A|3600|1.2.3.4'),
       ('dns_rr_add', 'gn.example|www|TXT|3600|-all'), ('dns_rr_add', 'gn.example|www|TXT|3600|a"b'), ('dns_rr_add', 'gn.example|www|TXT|3600|a\\b'),
       ('dns_rr_add', 'gn.example|www|A|3600|1.2.3.4|x'), ('dns_rr_add', 'gn.example|www|TXT|3600|a\nb'), ('dns_rr_edit', 'gn.example|www|A|1.2.3.4|300'),
       ('dns_unbekannt', 'gn.example'), ('dns_rr_add', 'GN.EXAMPLE|www|A|3600|1.2.3.4')]
for a, x in good:
    c = dns_action(a, x); print('GOOD', a, json.dumps(c[0]))
print('BADALL', all(dns_action(a, x)[0][0] == 'sh' for a, x in bad), [x for a, x in bad if dns_action(a, x)[0][0] != 'sh'])
print('OTHER', dns_action('backup', '') is None and dns_action('fw_open', '1/tcp -') is None)
PY2
has "$T/agent.txt" '^GOOD dns_rr_add \["bash", "/opt/gn/server/ghostnode-root.sh", "dns", "eintrag", "add", "--ttl=600", "--", "gn.example", "@", "TXT", "v=spf1 mx -all"\]$'
t $(( $? == 0 )) "Agent: Eintrag als einzelne Argumente (Wert mit Leerzeichen bleibt eins), nach „--“ $(head -c 300 "$T/agent.txt")"
has "$T/agent.txt" '^GOOD dns_dnssec \[.*"dnssec", "aus", "--ja", "--", "gn.example"\]$' && has "$T/agent.txt" '^GOOD dns_import \[.*"import", "--web-datei=0123456789abcdef", "--", "gn.example"\]$' \
  && has "$T/agent.txt" '^GOOD dns_takeover \[.*"uebernehmen", "--namen=spiel7,_minecraft._tcp.atm9", "--", "gn.example"\]$' && has "$T/agent.txt" '^GOOD dns_rr_edit \[.*"aendern", "--ttl=300", "--", "gn.example", "www", "A", "192.0.2.1", "192.0.2.2"\]$'
t $(( $? == 0 )) "Agent: DNSSEC aus, Import, Übernahme, Ändern"
has "$T/agent.txt" '^BADALL True \[\]$' && has "$T/agent.txt" '^OTHER True$'; t $(( $? == 0 )) "Agent: ungültige/eingeschleuste DNS-Aufträge abgelehnt, andere Aufträge unberührt"
grep -q "special = dns_action(act, arg) or special_action(act, arg)" "$SCRIPT" && grep -q "out\['dns'\] = dn" "$SCRIPT" && grep -q "try: dns_tick()" "$SCRIPT"; t $(( $? == 0 )) "Agent: Aufträge, Status (dns.json) und Export alle 10 Minuten eingehängt"

# ---- Status, Hilfe, remove
ans 198.51.100.20 gn.example SOA "gn.example. 3600 IN SOA ns1.gn.example. hostmaster.gn.example. 2026120503 3600 900 1209600 300"
run status; grep -q 'Rolle: Primär (ns1)' "$T/screen.txt" && grep -q 'gn.example: Serial 2026120503 · ns2: 2026120503 ✔' "$T/screen.txt"; t $(( $? == 0 )) "status: Rolle, Serial ns1/ns2"
run hilfe; grep -q 'sekundaer einrichten --datei' "$T/screen.txt"; t $(( $? == 0 )) "hilfe"
: > "$OUT"; run remove; ls "$DNS_DIR"/entfernt-*.tar.gz >/dev/null 2>&1 && ls "$DNS_DIR"/dns.conf.entfernt-* >/dev/null 2>&1 && [ -f "$KNOT_ZDIR/gn.example.zone" ] && [ -f "$DNS_KEY" ] && ! dns_installed
t $(( $? == 0 )) "remove: Knot aus, Zonen + Schlüssel bleiben (plus Kopie)"
is "$(stat -c %a "$(ls "$DNS_DIR"/entfernt-*.tar.gz | head -1)")" "600" "Kopie beim Entfernen 0600"

# ---- Hauptskript: Befehl, Parser, Update, Vervollständigung, Firewall, Hilfe
grep -q '^    dns|nameserver) cmd_dns ;;' "$SCRIPT" && grep -q 'case "$CMD" in dns|nameserver) continue ;; esac' "$SCRIPT" && grep -q 'if dns_installed; then ( dns_update ) || warn' "$SCRIPT" \
  && grep -q 'mastodon login dns usedb' "$SCRIPT" && grep -q '"53 DNS (Knot)"' "$SCRIPT" && grep -q "ufw allow 53 comment 'DNS (Knot)'" "$SCRIPT" && grep -q '^  dns \[status|install' "$SCRIPT"
t $(( $? == 0 )) "Hauptskript: Befehl, Parser, Update, Vervollständigung, Firewall (geschützter Port), Hilfe"
[ "$(grep -c 'dns_key_secret' "$SCRIPT")" = 2 ] && grep -q '^    printf "DNS_TSIG_SECRET=.%s.\\n" "$(dns_key_secret)"$' "$SCRIPT"; t $(( $? == 0 )) "Schlüssel wird nur in dns_pair_text (Datei/ssh-stdin) gelesen"
grep -q 'mcow_dns_records "$d" "$sel" "$txt"' "$SCRIPT"; t $(( $? == 0 )) "Mailcow-Einträge aus einer Quelle (mcow_dns_records)"

# ---- Echte Knot-Server (nur wenn installiert): Primär + Sekundär auf 127.0.0.1, AXFR nur mit TSIG, Rekursion aus
if [ -n "$REAL_KNOTD" ] && [ -n "$REAL_KDIG" ] && [ "$(id -u)" = 0 ]; then
    unset -f kdig knotc kzonecheck keymgr
    RK=$T/real; mkdir -p "$RK/p" "$RK/s"; RP1=$((20000 + RANDOM % 20000)); RP2=$((RP1 + 1))
    real() {   # real ROLLE ORDNER PORT PEER-PORT
        DNS_ROLE=$1; KNOT_CONF=$2/knot.conf; KNOT_DB=$2/db; KNOT_ZDIR=$2/db/zones; KNOT_RUN=$2; KNOT_LISTEN="127.0.0.1@$3"; DNS_DIR=$2/dns
        DNS_CONF=$DNS_DIR/dns.conf; DNS_ZLIST=$DNS_DIR/zonen.list; DNS_SECLIST=$DNS_DIR/dnssec.list; DNS_RR_DIR=$DNS_DIR/zonen; DNS_BAK=$DNS_DIR/sicherung; DNS_PREV=$DNS_DIR/vorschau
        DNS_KEY=$RK/tsig.conf; DNS_PEER_IP=127.0.0.1; DNS_PEER_IP6=""; DNS_IP4=127.0.0.1; DNS_IP6=""; DNS_NS1=ns1.real.example; DNS_NS2=ns2.real.example
        mkdir -p "$KNOT_ZDIR" "$DNS_RR_DIR" "$DNS_BAK"
    }
    dns_knot_running() { return 1; }
    real primaer "$RK/p" $RP1; dns_key_gen; printf 'real.example\n' > "$DNS_ZLIST"
    printf 'www\t3600\tA\t192.0.2.1\n@\t3600\tTXT\tv=spf1 mx -all\n' > "$T/real.rr"; dns_commit real.example "$T/real.rr"; RC1=$?
    dns_knot_text | sed "s/address: \\[ 127\\.0\\.0\\.1@53 \\]/address: [ 127.0.0.1@$RP2 ]/" > "$KNOT_CONF"
    knotc -c "$KNOT_CONF" conf-check >/dev/null 2>&1; RC2=$?
    real sekundaer "$RK/s" $RP2; printf 'real.example\n' > "$DNS_ZLIST"
    dns_knot_text | sed "s/address: \\[ 127\\.0\\.0\\.1@53 \\]/address: [ 127.0.0.1@$RP1 ]/" > "$KNOT_CONF"
    knotc -c "$KNOT_CONF" conf-check >/dev/null 2>&1; RC3=$?
    t $(( RC1 + RC2 + RC3 == 0 )) "echtes Knot: Zone (kzonecheck) und beide knot.conf gültig ($RC1/$RC2/$RC3)"
    knotd -c "$RK/p/knot.conf" > "$RK/p.log" 2>&1 & knotd -c "$RK/s/knot.conf" > "$RK/s.log" 2>&1 &
    i=0; until [ "$(command kdig @127.0.0.1 -p $RP2 +short real.example SOA 2>/dev/null)" ] || [ $i -ge 40 ]; do command sleep 0.25; i=$((i + 1)); done
    is "$(command kdig @127.0.0.1 -p $RP2 +short www.real.example A 2>/dev/null)" "192.0.2.1" "echtes Knot: ns2 hat die Zone per AXFR mit TSIG geholt"
    command kdig @127.0.0.1 -p $RP1 +time=2 real.example AXFR 2>&1 | grep -qv 'IN	A	192.0.2.1'; ! command kdig @127.0.0.1 -p $RP1 +time=2 real.example AXFR 2>/dev/null | grep -q '192\.0\.2\.1'
    t $(( $? == 0 )) "echtes Knot: AXFR ohne Schlüssel verweigert"
    is "$(command kdig @127.0.0.1 -p $RP1 +time=2 example.org A 2>/dev/null | sed -n 's/.*status: \([A-Z]*\).*/\1/p')" "REFUSED" "echtes Knot: fremde Namen → REFUSED (keine Rekursion)"
    real primaer "$RK/p" $RP1; printf 'neu\t3600\tA\t192.0.2.2\n' >> "$T/real.rr"; dns_commit real.example "$T/real.rr"; knotc -c "$KNOT_CONF" zone-reload real.example >/dev/null 2>&1
    i=0; until [ "$(command kdig @127.0.0.1 -p $RP2 +short neu.real.example A 2>/dev/null)" ] || [ $i -ge 40 ]; do command sleep 0.25; i=$((i + 1)); done
    is "$(command kdig @127.0.0.1 -p $RP2 +short neu.real.example A 2>/dev/null)" "192.0.2.2" "echtes Knot: Änderung kommt per NOTIFY/IXFR auf ns2 an"
    # Übernahme-Abfrage gegen einen echten Server: Antworten richtig gelesen (TXT in Stücken, SRV, Platzhalter, NXDOMAIN)
    real primaer "$RK/p" "$RP1"
    printf '*\t3600\tA\t192.0.2.9\n@\t3600\tMX\t10 mail\nmail\t3600\tA\t192.0.2.8\n_minecraft._tcp.atm\t600\tSRV\t0 5 25566 @\natm\t3600\tA\t192.0.2.9\nsel._domainkey\t3600\tTXT\tv=DKIM1; k=rsa; p=%s\n' "$(printf 'A%.0s' {1..300})" >> "$T/real.rr"
    dns_commit real.example "$T/real.rr"; knotc -c "$KNOT_CONF" zone-reload real.example >/dev/null 2>&1; command sleep 1
    dns_kdig() { command kdig -p "$RP1" "$@"; }
    dns_take_raw real.example 127.0.0.1 @ mail gn-probe-zufall _minecraft._tcp.atm sel._domainkey | sort > "$T/take.real"
    dns_kdig() { kdig "$@"; }
    has "$T/take.real" '^@	3600	MX	10 mail\.real\.example\.$' && has "$T/take.real" '^mail	3600	A	192\.0\.2\.8$' && has "$T/take.real" '^gn-probe-zufall	3600	A	192\.0\.2\.9$' \
      && has "$T/take.real" '^_minecraft\._tcp\.atm	600	SRV	0 5 25566 real\.example\.$' && has "$T/take.real" "^sel\._domainkey	3600	TXT	v=DKIM1; k=rsa; p=$(printf 'A%.0s' {1..300})\$"
    t $(( $? == 0 )) "echtes Knot: Übernahme liest MX, A, Platzhalter, SRV und lange TXT (Stücke zusammengefügt) $(head -c 300 "$T/take.real")"
    # DNSSEC an → ns2 bekommt die signierte Zone; aus → wieder unsigniert (wie dns_dnssec: Vorlage wechseln, Journal leeren, neu laden)
    real primaer "$RK/p" $RP1; printf 'real.example\n' > "$DNS_SECLIST"
    dns_knot_text | sed "s/address: \\[ 127\\.0\\.0\\.1@53 \\]/address: [ 127.0.0.1@$RP2 ]/" > "$KNOT_CONF"; knotc -c "$KNOT_CONF" reload >/dev/null 2>&1
    i=0; until command kdig @127.0.0.1 -p $RP2 +dnssec real.example SOA 2>/dev/null | grep -q RRSIG || [ $i -ge 60 ]; do command sleep 0.25; i=$((i + 1)); done
    command kdig @127.0.0.1 -p $RP2 +dnssec real.example SOA 2>/dev/null | grep -q RRSIG; t $(( $? == 0 )) "echtes Knot: DNSSEC an – ns2 liefert signierte Antworten"
    keymgr -c "$KNOT_CONF" real.example ds 2>/dev/null | grep -qE '^real\.example\. DS [0-9]+ 13 2 [0-9a-f]+$'; t $(( $? == 0 )) "echtes Knot: DS-Eintrag (ECDSA P-256, SHA-256) für den Registrar"
    : > "$DNS_SECLIST"; dns_knot_text | sed "s/address: \\[ 127\\.0\\.0\\.1@53 \\]/address: [ 127.0.0.1@$RP2 ]/" > "$KNOT_CONF"; knotc -c "$KNOT_CONF" reload >/dev/null 2>&1
    knotc -c "$KNOT_CONF" -f zone-purge real.example +journal >/dev/null 2>&1; knotc -c "$KNOT_CONF" zone-reload real.example >/dev/null 2>&1
    i=0; while command kdig @127.0.0.1 -p $RP1 +dnssec real.example SOA 2>/dev/null | grep -q RRSIG && [ $i -lt 40 ]; do command sleep 0.25; i=$((i + 1)); done
    ! command kdig @127.0.0.1 -p $RP1 +dnssec real.example SOA 2>/dev/null | grep -q RRSIG && [ "$(command kdig @127.0.0.1 -p $RP1 +short www.real.example A)" = 192.0.2.1 ]
    t $(( $? == 0 )) "echtes Knot: DNSSEC aus – Zone wieder unsigniert, Einträge bleiben"
    pkill -f "knotd -c $RK/" 2>/dev/null
else
    echo "dns_root_test: echtes Knot übersprungen (knotd/kdig fehlen oder nicht root)"
fi

echo; [ "$FAILN" = 0 ] && echo "dns_root_test: $PASS ok, 0 Fehler" || { echo "dns_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
