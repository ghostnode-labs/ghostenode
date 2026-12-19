#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# Tests für die Firewall in server/ghostnode-root.sh (Block „gn-fw“ + Agent-Aufträge fw_open/fw_close/fw_pelican) – nur mit Mocks:
# ufw, iptables/ip6tables, sshd, mysql/sqlite3 und Pelican sind Attrappen; alle Dateien in einem Wegwerf-Ordner, kein echtes Netz.
# Geprüft: Eingaben (Ports, Bereiche, Netze, Kommentare, Einschleusversuche), geschützte Ports, Soll ↔ Ist fasst nur „gn-fw:“-Regeln an,
# beide Ebenen (ufw + Docker-Kette GN-FW), Pelican-Abgleich (dazu/weg, Hash, DB-Fehler, Automatik aus), Agent-Prüfung der Argumente.
# Aufruf: bash tools/tests/fw_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
fails() { "$@" >/dev/null 2>&1 && return 1 || return 0; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Block
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
c_b=; c_0=; APP_USER=ghostnode; TURN_MIN=49160; TURN_MAX=49400; FTP_PASV_MIN=40000; FTP_PASV_MAX=40050
FW_RULES=$T/etc/firewall.rules FW_CONF=$T/etc/firewall.conf FW_STATE=$T/state/firewall.json FW_HASH=$T/state/firewall-pelican.hash FW_LOCK=$T/fw.lock
FW_DOCKER_RESTORE=$T/sbin/ghostnode-fw-docker FW_DOCKER_FW=$T/sbin/ghostnode-docker-fw
mkdir -p "$T/etc" "$T/state" "$T/sbin" "$T/ipt/iptables" "$T/ipt/ip6tables"
eval "$(root_block fw)"
declare -F fw_port_norm fw_src_norm fw_comment_clean fw_conflict fw_apply fw_pelican_sync fw_tick cmd_firewall >/dev/null; t $(( $? == 0 )) "gn-fw-Block gefunden"
is "$FW_RULES" "$T/etc/firewall.rules" "Pfade lassen sich für Tests umlenken"

# ---- Attrappen
SSHD_PORT=22; sshd() { [ "${1:-}" = -T ] && printf 'port %s\naddressfamily any\n' "$SSHD_PORT"; }
id() { echo 0; }
UFW_DB=$T/ufw.rules; : > "$UFW_DB"
ufw() {   # merkt sich Regeln wie ufw (Zeilen wie „ufw show added“ ohne „ufw “); gleiche Regel = übersprungen
    echo "ufw $*" >> "$LOG"
    local c="" spec=() s
    case "$1" in
        show) echo "Added user rules (see 'ufw status' for running firewall):"; sed 's/^/ufw /' "$UFW_DB" ;;
        status) echo "Status: active" ;;
        allow) shift; while [ $# -gt 0 ]; do if [ "$1" = comment ]; then c=$2; shift 2; else spec+=("$1"); shift; fi; done
            s="allow ${spec[*]}"
            awk -v s="$s" '{x = $0; sub(/ comment .*/, "", x); if (x == s) f = 1} END {exit !f}' "$UFW_DB" && return 0
            echo "$s${c:+ comment '$c'}" >> "$UFW_DB" ;;
        delete) shift; s="$*"
            awk -v s="$s" '{x = $0; sub(/ comment .*/, "", x); if (x != s) print}' "$UFW_DB" > "$UFW_DB.n"; mv "$UFW_DB.n" "$UFW_DB" ;;
    esac
}
ipt() {   # ipt FAMILIE ARGS – Ketten als Dateien, Ausgabe wie „iptables -S“ (Kommentar mit Leerzeichen in "…")
    local fam=$1 d ch out x; shift; d=$T/ipt/$fam
    echo "$fam $*" >> "$LOG"
    case "$1" in
        -n) [ "$2" = -L ] && [ -f "$d/$3" ] ;;
        -N) [ -f "$d/$2" ] && return 1; : > "$d/$2" ;;
        -S) [ -f "$d/$2" ] || return 1; echo "-N $2"; cat "$d/$2" ;;
        -F) : > "$d/$2" ;;
        -A) ch=$2; shift 2; out="-A $ch"; for x in "$@"; do if [[ "$x" == *" "* ]]; then out+=" \"$x\""; else out+=" $x"; fi; done; echo "$out" >> "$d/$ch" ;;
        -D) ch=$2; [[ "$3" =~ ^[0-9]+$ ]] || return 1; sed -i "${3}d" "$d/$ch" ;;
    esac
}
iptables() { ipt iptables "$@"; }; ip6tables() { ipt ip6tables "$@"; }
docker_on() {   # Docker „läuft“: DOCKER-USER mit Sprung zu GN-FW (wie das erzeugte ghostnode-docker-fw)
    for f in iptables ip6tables; do printf '%s\n' "-A DOCKER-USER -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN" "-A DOCKER-USER ! -i eth0 -j RETURN" \
        "-A DOCKER-USER -i eth0 -j GN-FW" "-A DOCKER-USER -i eth0 -j DROP" > "$T/ipt/$f/DOCKER-USER"; done
    printf '#!/bin/sh\niptables -A DOCKER-USER -i eth0 -j GN-FW\n' > "$FW_DOCKER_FW"; chmod 700 "$FW_DOCKER_FW"
}
PEL=0; pel_installed() { [ "$PEL" = 1 ]; }; pel_load() { :; }
PEL_DB=mariadb; PEL_DB_NAME=pelican_panel; PEL_DIR=$T/pelican
pel_env_get() { case "$1" in DB_DATABASE) echo pelican_panel ;; DB_PREFIX) echo "" ;; esac; }
ALLOCS=$T/allocs.tsv; : > "$ALLOCS"; DBFAIL=0
mysql() { echo "mysql $*" >> "$LOG"; [ "$DBFAIL" = 0 ] || return 1; cat "$ALLOCS"; }
sqlite3() { echo "sqlite3 $*" >> "$LOG"; cat "$ALLOCS"; }
docker_on

# ---- Eingaben prüfen
for p in 25565 1 65535 2456-2458 1-1000 27015:27030; do fw_port_norm "$p" >/dev/null; t $(( $? == 0 )) "Port gültig: $p"; done
is "$(fw_port_norm 27015:27030)" "27015-27030" "Bereich mit Doppelpunkt → VON-BIS"
for p in 0 65536 99999 2458-2456 7777-7777 1-1001 025565 ' 25565' '25565 ' '25565;reboot' '$(id)' '`id`' '25565/tcp' '1-2-3' '' '-5' '25565&&id'; do
    fails fw_port_norm "$p"; t $(( $? == 0 )) "Port abgelehnt: „$p“"
done
is "$(fw_proto_norm beide)/$(fw_proto_norm tcp)/$(fw_proto_norm udp)" "both/tcp/udp" "Protokoll tcp|udp|beide"
fails fw_proto_norm 'tcp;id'; t $(( $? == 0 )) "Protokoll mit Einschleusung abgelehnt"
fails fw_proto_norm icmp; t $(( $? == 0 )) "Protokoll icmp abgelehnt"
is "$(fw_src_norm 203.0.113.7)" "203.0.113.7" "Quelle: einzelne IPv4"
is "$(fw_src_norm 203.0.113.7/24)" "203.0.113.0/24" "Quelle: Netz wird normalisiert"
is "$(fw_src_norm 203.0.113.7/32)" "203.0.113.7" "Quelle: /32 = Adresse"
is "$(fw_src_norm 2001:DB8::1/64)" "2001:db8::/64" "Quelle: IPv6-Netz"
is "$(fw_src_norm -)/$(fw_src_norm '')" "any/any" "Quelle leer/„-“ = alle"
for s in 0.0.0.0/0 ::/0 1.2.3.4/33 2001:db8::/129 300.1.1.1 '1.2.3.4;reboot' '$(id)' '1.2.3.4 5.6.7.8' 'evil.example.org' '1.2.3.4/24/1'; do
    fails fw_src_norm "$s"; t $(( $? == 0 )) "Quelle abgelehnt: „$s“"
done
is "$(fw_comment_clean 'Minecraft Java')" "Minecraft Java" "Kommentar: normaler Text bleibt"
is "$(fw_comment_clean 'Über Größe: (Test) v1.2_ab-c')" "Über Größe: (Test) v1.2_ab-c" "Kommentar: Umlaute, ß und Satzzeichen aus der Liste bleiben"
is "$(fw_comment_clean "a;b\$(id)\`x\`'\"<>|&{}\\z")" "ab(id)xz" "Kommentar: Sonderzeichen (; \$ \` ' \" < > | & { } \\) fallen weg"
is "$(fw_comment_clean $'zeile1\nzeile2\tTab')" "zeile1 zeile2 Tab" "Kommentar: Zeilenumbrüche/Tabs werden Leerzeichen"
is "$(fw_comment_clean "$(printf 'x%.0s' $(seq 1 100))" | wc -c)" "60" "Kommentar: höchstens 60 Bytes"
is "$(fw_comment_clean "$(printf 'x%.0s' $(seq 1 59))ä" | wc -c)" "59" "Kommentar: halber Umlaut am Ende fällt weg"
fw_origin_ok manual && fw_origin_ok pelican:12 && fw_origin_ok pelican:0a1b2c3d-1111-2222-3333-444455556666 && ! fw_origin_ok 'pelican:1;id' && ! fw_origin_ok other
t $(( $? == 0 )) "Herkunft nur manual oder pelican:<id/uuid>"

# ---- geschützte Ports
PEL_WINGS_API=8080; PEL_WINGS_SFTP=2022; FW_PROT_CACHE=""; FW_MUMBLE_UNIT=$T/nicht-da
fails fw_conflict 64738; t $(( $? == 0 )) "Mumble-Port frei, wenn kein eigener mumble-server läuft (z. B. für einen Mumble-Gameserver)"
FW_MUMBLE_UNIT=$T/mumble-server.service; : > "$FW_MUMBLE_UNIT"; FW_PROT_CACHE=""
for p in 22 80 443 25 64738 3478 5349 49200 21 40010 8080 2022 20-30 440-450 64000-64738; do
    fw_conflict "$p" >/dev/null; t $(( $? == 0 )) "geschützt: $p"
done
for p in 25565 2456-2458 7777 19132; do fails fw_conflict "$p"; t $(( $? == 0 )) "nicht geschützt: $p"; done
SSHD_PORT=2222; FW_PROT_CACHE=""
fw_conflict 2222 >/dev/null && ! fw_conflict 22 >/dev/null; t $(( $? == 0 )) "SSH-Port kommt aus sshd -T (2222 geschützt)"
SSHD_PORT=22; FW_PROT_CACHE=""; fw_protected >/dev/null
msg=$(fw_open 22 tcp "" x 2>&1); t $(( $? != 0 )) "Freigabe SSH abgelehnt"; [[ "$msg" == *"geschützt"* ]]; t $(( $? == 0 )) "Meldung nennt den geschützten Port ($msg)"
fails fw_open 440-450 tcp "" x; t $(( $? == 0 )) "Bereich über 443 abgelehnt"
fails fw_open "25565/tcp,443/tcp" "" "" x; t $(( $? == 0 )) "Liste mit einem geschützten Port: alles abgelehnt"
[ ! -f "$FW_RULES" ]; t $(( $? == 0 )) "abgelehnt → keine Regeldatei geschrieben"
fails fw_close 22 tcp; t $(( $? == 0 )) "Schließen von SSH abgelehnt"
fails fw_open "1/tcp,2/tcp,3/tcp,4/tcp,5/tcp,6/tcp,7/tcp" "" "" x; t $(( $? == 0 )) "höchstens 6 Angaben auf einmal"
fails fw_open '25565;reboot' tcp "" x; t $(( $? == 0 )) "Einschleusung im Port abgelehnt"
fails fw_open 25565 tcp '$(id)' x; t $(( $? == 0 )) "Einschleusung in der Quelle abgelehnt"

# ---- Fremde Regeln vorher (dürfen nie verändert werden)
printf '%s\n' "allow 22/tcp comment 'SSH'" "allow 80/tcp comment 'HTTP'" "allow 8000/tcp" "allow 7000/udp comment 'eigene Regel'" \
    "allow 22/tcp comment 'gn-fw:tcp,22,any alt'" "allow 7777/udp comment 'gn-fw:udp,7777,any alt'" > "$UFW_DB"
grep -v "gn-fw" "$UFW_DB" > "$T/ufw.foreign"
cp "$T/ipt/iptables/DOCKER-USER" "$T/du.before"
printf '%s\n' '-A GN-FW -p udp -m conntrack --ctorigdstport 7777 -m comment --comment "gn-fw:udp,7777,any alt" -j ACCEPT' > "$T/ipt/iptables/GN-FW"

# ---- Öffnen + Anwenden (beide Ebenen)
fw_open 25565 tcp "" "Minecraft Java" > "$T/o1" && fw_open "2456-2458" beide "" "Valheim" >> "$T/o1" && fw_open "7777/udp,15000/udp,15777/udp" "" 203.0.113.9/24 "Satisfactory" >> "$T/o1" \
    && fw_open 8000 tcp "" "Doppelt" >> "$T/o1" && fw_open 9000 udp 2001:db8::/48 "Nur v6" >> "$T/o1"
t $(( $? == 0 )) "Freigaben angenommen"
[ "$(stat -c %a "$FW_RULES")" = 644 ]; t $(( $? == 0 )) "Regeldatei 0644"
grep -qx "tcp 25565 any manual Minecraft Java" "$FW_RULES" && grep -qx "both 2456-2458 any manual Valheim" "$FW_RULES" && grep -qx "udp 15777 203.0.113.0/24 manual Satisfactory" "$FW_RULES"
t $(( $? == 0 )) "Regeldatei: PROTO PORT QUELLE HERKUNFT KOMMENTAR"
fw_open 25565 tcp "" "nochmal" | grep -q "schon freigegeben"; t $(( $? == 0 )) "gleiche Freigabe zweimal → schon freigegeben"
is "$(grep -c ' 25565 ' "$FW_RULES")" "1" "keine doppelte Zeile"
: > "$LOG"; fw_apply; t $(( $? == 0 )) "fw_apply erfolgreich"
grep -qx "allow 25565/tcp comment 'gn-fw:tcp,25565,any Minecraft Java'" "$UFW_DB"; t $(( $? == 0 )) "ufw: allow 25565/tcp mit gn-fw-Markierung"
grep -qx "allow 2456:2458/udp comment 'gn-fw:udp,2456-2458,any Valheim'" "$UFW_DB" && grep -qx "allow 2456:2458/tcp comment 'gn-fw:tcp,2456-2458,any Valheim'" "$UFW_DB"
t $(( $? == 0 )) "ufw: beide = tcp + udp, Bereich mit Doppelpunkt"
grep -qx "allow from 203.0.113.0/24 to any port 15000 proto udp comment 'gn-fw:udp,15000,203.0.113.0/24 Satisfactory'" "$UFW_DB"; t $(( $? == 0 )) "ufw: Quelle als „from … to any port …“"
grep -q "gn-fw:udp,7777,any alt" "$UFW_DB"; t $(( $? != 0 )) "ufw: eigene, nicht mehr gewollte Regel entfernt"
grep -q "^ufw delete allow 7777/udp$" "$LOG"; t $(( $? == 0 )) "ufw: Entfernen genau über die eigene Regel"
grep -qx "allow 22/tcp comment 'gn-fw:tcp,22,any alt'" "$UFW_DB" && grep -q "geschützten Port – bleibt" "$OUT"; t $(( $? == 0 )) "ufw: eigene Regel auf geschütztem Port wird nie entfernt"
grep -vx "allow 22/tcp comment 'gn-fw:tcp,22,any alt'" "$UFW_DB" | grep -v "gn-fw" | diff -q - "$T/ufw.foreign" >/dev/null; t $(( $? == 0 )) "ufw: fremde Regeln unverändert"
grep -c "allow 8000/tcp" "$UFW_DB" | grep -qx 1 && grep -q '"notes":\["ufw: 8000/tcp ist schon ohne gn-fw-Markierung freigegeben' "$FW_STATE"
t $(( $? == 0 )) "ufw: gleiche fremde Regel wird nicht übernommen (Hinweis im Stand)"
G4=$T/ipt/iptables/GN-FW; G6=$T/ipt/ip6tables/GN-FW
grep -qx -- '-A GN-FW -p tcp -m conntrack --ctorigdstport 25565 -m comment --comment "gn-fw:tcp,25565,any Minecraft Java" -j ACCEPT' "$G4"; t $(( $? == 0 )) "Docker: GN-FW mit --ctorigdstport + Markierung (IPv4)"
grep -q -- '--ctorigdstport 2456:2458 .*gn-fw:udp,2456-2458,any' "$G4" && grep -q -- '-s 203.0.113.0/24 -p udp -m conntrack --ctorigdstport 15777 ' "$G4"; t $(( $? == 0 )) "Docker: Bereich und Quelle"
grep -q "25565" "$G6" && ! grep -q "203.0.113" "$G6" && grep -q -- "-s 2001:db8::/48" "$G6" && ! grep -q "2001:db8" "$G4"; t $(( $? == 0 )) "Docker: IPv4-Quellen nur iptables, IPv6 nur ip6tables, ohne Quelle beide"
grep -q "gn-fw:udp,7777,any alt" "$G4"; t $(( $? != 0 )) "Docker: eigene veraltete Regel entfernt"
grep -q "^iptables -D GN-FW 1$" "$LOG"; t $(( $? == 0 )) "Docker: Entfernen über die Regelnummer"
diff -q "$T/du.before" "$T/ipt/iptables/DOCKER-USER" >/dev/null; t $(( $? == 0 )) "Docker: Kette DOCKER-USER selbst unverändert"
! grep -qE "^(iptables|ip6tables) (-F|-X|-P) " "$LOG" && ! grep -qE "^ufw (reset|disable|default)" "$LOG"; t $(( $? == 0 )) "nie leeren/zurücksetzen (kein -F/-X/-P, kein ufw reset)"
is "$(grep -c '^ufw allow' "$LOG")" "$(grep -c 'gn-fw:' "$UFW_DB" | awk '{print $1 - 1}')" "ufw allow nur für die neuen eigenen Regeln"

# ---- zweiter Lauf: nichts zu tun
: > "$LOG"; fw_apply
is "${FW_CHANGES}" "0" "zweiter Lauf: keine Änderungen"
! grep -qE "^ufw (allow|delete)|^ip6?tables -[AD] " "$LOG"; t $(( $? == 0 )) "zweiter Lauf: weder ufw noch iptables verändert"

# ---- Stand + Wiederherstellung nach Neustart
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1], encoding="utf-8")); r={x["port"]+"/"+x["proto"] for x in d["rules"]}; p={x["port"] for x in d["protected"]}; assert "25565/tcp" in r and "2456-2458/both" in r; assert "22" in p and "443" in p and "8080" in p; assert d["ufw"] is True and d["docker"] is True and d["jump"] is True and d["ok"] is True; print("ok")' "$FW_STATE" 2>&1 | grep -qx ok
t $(( $? == 0 )) "Stand (firewall.json): gültiges JSON mit Regeln, geschützten Ports, ufw/Docker"
[ "$(stat -c %a "$FW_STATE")" = 640 ]; t $(( $? == 0 )) "Stand 0640 (Webseite liest nur über den Agent)"
sh -n "$FW_DOCKER_RESTORE" && grep -q "iptables -F GN-FW" "$FW_DOCKER_RESTORE" && grep -q "iptables -A GN-FW '-p' 'tcp' '-m' 'conntrack' '--ctorigdstport' '25565' '-m' 'comment' '--comment' 'gn-fw:tcp,25565,any Minecraft Java' '-j' 'ACCEPT'" "$FW_DOCKER_RESTORE"
t $(( $? == 0 )) "Wiederherstellung (ghostnode-fw-docker): leert nur GN-FW und setzt alle Regeln neu"
[ "$(stat -c %a "$FW_DOCKER_RESTORE")" = 700 ]; t $(( $? == 0 )) "Wiederherstellung 0700"

# ---- Schließen
: > "$LOG"; fw_close 2456-2458 tcp > /dev/null && fw_apply
grep -qx "both 2456-2458 any manual Valheim" "$FW_RULES"; t $(( $? != 0 )) "beide − tcp: Zeile geändert"
grep -qx "udp 2456-2458 any manual Valheim" "$FW_RULES"; t $(( $? == 0 )) "beide − tcp → udp bleibt offen"
grep -q "^ufw delete allow 2456:2458/tcp$" "$LOG" && ! grep -q "2456:2458/udp" "$LOG" && grep -q "^iptables -D GN-FW" "$LOG"; t $(( $? == 0 )) "Schließen: nur tcp auf beiden Ebenen entfernt"
fw_close 15000 udp 198.51.100.0/24 >/dev/null 2>&1; t $(( $? != 0 )) "Schließen mit anderer Quelle trifft nichts"
fw_close 15000 udp 203.0.113.0/24 >/dev/null; t $(( $? == 0 )) "Schließen mit passender Quelle"
fw_close 30000 tcp >/dev/null 2>&1; t $(( $? != 0 )) "Schließen ohne passende Regel → Fehler"

# ---- Pelican: Zuweisungen dazu/weg, Hash, DB-Fehler, Automatik aus
PEL=1
printf '1\t25565\tMy Server; rm -rf /\n2\t27015\tCS2 $(id)\nx\t1\tkaputt\n3\t99999\tzu groß\n4\t22\tSSH-Klau\n' > "$ALLOCS"
: > "$LOG"; fw_pelican_sync; is "$?" "0" "Pelican: neue Zuweisungen → Regeldatei neu"
grep -qx "both 25565 any pelican:1 Pelican: My Server rm -rf" "$FW_RULES" && grep -qx "both 27015 any pelican:2 Pelican: CS2 (id)" "$FW_RULES"
t $(( $? == 0 )) "Pelican: Server-Name bereinigt, Herkunft pelican:<id>, tcp+udp"
! grep -qE "pelican:(3|x)" "$FW_RULES"; t $(( $? == 0 )) "Pelican: ungültige Zeilen der Datenbank verworfen"
grep -q "tcp 25565 any manual Minecraft Java" "$FW_RULES"; t $(( $? == 0 )) "Pelican: manuelle Regeln bleiben"
grep -q "^mysql --protocol=socket -uroot -N -B -D pelican_panel -e SELECT a.server_id, a.port, s.name FROM allocations a JOIN servers s ON s.id = a.server_id WHERE a.server_id IS NOT NULL" "$LOG" && ! grep -iqE "^mysql .*(insert|update|delete|drop|alter)" "$LOG"
t $(( $? == 0 )) "Pelican: nur lesende Abfrage (allocations mit server_id)"
fw_apply; fw_hash_save
grep -q "allow 27015/udp comment 'gn-fw:udp,27015,any Pelican: CS2 (id)'" "$UFW_DB" && grep -q "gn-fw:tcp,27015,any" "$G4"; t $(( $? == 0 )) "Pelican: Ports auf beiden Ebenen offen"
! grep -q "gn-fw:tcp,22,any Pelican" "$UFW_DB" && grep -q "22 überschneidet den geschützten Port" "$OUT"; t $(( $? == 0 )) "Pelican: Zuweisung auf geschütztem Port wird nicht angewendet"
msg=$(fw_close 27015 tcp 2>&1); [[ "$msg" == *"automatisch von Pelican"* ]]; t $(( $? == 0 )) "Pelican-Port lässt sich nicht von Hand schließen"
: > "$LOG"; fw_tick; t $(( $? == 0 )) "tick ohne Änderung"
! grep -qE "^ufw (allow|delete)|^ip6?tables -[AD] " "$LOG"; t $(( $? == 0 )) "tick: gleicher Hash → nichts angewendet"
M1=$(stat -c %Y "$FW_RULES"); printf '1\t25565\tMy Server\n' > "$ALLOCS"; sleep 1
: > "$LOG"; fw_tick
grep -q "pelican:2" "$FW_RULES"; t $(( $? != 0 )) "tick: Server 2 entfernt → Regel weg"
grep -q "^ufw delete allow 27015/udp$" "$LOG" && grep -q "^ufw delete allow 27015/tcp$" "$LOG" && grep -q "^iptables -D GN-FW" "$LOG"; t $(( $? == 0 )) "tick: Port des entfernten Servers auf beiden Ebenen geschlossen"
grep -q "allow 25565/udp comment 'gn-fw:udp,25565,any" "$UFW_DB"; t $(( $? == 0 )) "tick: verbleibender Server bleibt offen"
cp "$FW_RULES" "$T/rules.before"; DBFAIL=1; printf '' > "$ALLOCS"
: > "$LOG"; fw_tick; DBFAIL=0
diff -q "$T/rules.before" "$FW_RULES" >/dev/null && ! grep -qE "^ufw delete" "$LOG"; t $(( $? == 0 )) "Datenbank nicht lesbar → Pelican-Ports bleiben unverändert"
printf "FW_PELICAN='0'\n" > "$FW_CONF"; printf '1\t25565\tMy Server\n' > "$ALLOCS"
fw_sync >/dev/null 2>&1; grep -q " pelican:" "$FW_RULES"; t $(( $? != 0 )) "Automatik aus → Pelican-Regeln entfernt"
grep -q "tcp 25565 any manual Minecraft Java" "$FW_RULES" && grep -q "allow 25565/tcp comment 'gn-fw:tcp,25565,any Minecraft Java'" "$UFW_DB"
t $(( $? == 0 )) "Automatik aus → manuelle Regeln bleiben"
grep -q '"pelican_auto":false' "$FW_STATE"; t $(( $? == 0 )) "Stand: Automatik aus"
rm -f "$FW_CONF"; PEL_DB=sqlite; : > "$LOG"; fw_sync
grep -q "^sqlite3 -readonly " "$LOG" && grep -q "pelican:1" "$FW_RULES"; t $(( $? == 0 )) "Pelican mit SQLite: nur lesend (-readonly), Standard an"
PEL_DB=mariadb

# ---- ohne Docker: nur ufw, kein Fehler
rm -f "$T/ipt/iptables/DOCKER-USER" "$T/ipt/ip6tables/DOCKER-USER"; : > "$LOG"
fw_apply; t $(( $? == 0 )) "ohne Docker: anwenden klappt"
grep -q '"docker":false' "$FW_STATE" && ! grep -qE "^ip6?tables -[AD] " "$LOG"; t $(( $? == 0 )) "ohne Docker: Docker-Ebene übersprungen"
docker_on

# ---- CLI (ghostnode firewall …) – Sperre des Test-Prozesses vorher lösen (echte Läufe sind eigene Prozesse)
exec 9>&-; : > "$OUT"
( ARGS=(auf 19132 udp Minecraft Bedrock); cmd_firewall ) >/dev/null; t $(( $? == 0 )) "CLI: firewall auf 19132 udp Minecraft Bedrock"
grep -qx "udp 19132 any manual Minecraft Bedrock" "$FW_RULES"; t $(( $? == 0 )) "CLI: Kommentar aus den restlichen Wörtern"
( ARGS=(auf '9987/udp,30033/tcp' --von=- --kommentar=TeamSpeak --yes); cmd_firewall ) >/dev/null; t $(( $? == 0 )) "CLI: Liste wie vom Agent (--von, --kommentar)"
grep -qx "udp 9987 any manual TeamSpeak" "$FW_RULES" && grep -qx "tcp 30033 any manual TeamSpeak" "$FW_RULES"; t $(( $? == 0 )) "CLI: zwei Regeln aus einem Auftrag"
( ARGS=(auf 22 tcp); cmd_firewall ) >/dev/null 2>&1; t $(( $? != 0 )) "CLI: SSH abgelehnt"
( ARGS=(auf '25565;reboot' tcp); cmd_firewall ) >/dev/null 2>&1; t $(( $? != 0 )) "CLI: Einschleusung abgelehnt"
( ARGS=(zu 19132/beide --von=-); cmd_firewall ) >/dev/null; t $(( $? == 0 )) "CLI: firewall zu 19132/beide"
grep -q " 19132 " "$FW_RULES"; t $(( $? != 0 )) "CLI: Regel entfernt"
( ARGS=(pelican aus); cmd_firewall ) >/dev/null && grep -qx "FW_PELICAN='0'" "$FW_CONF" && [ "$(stat -c %a "$FW_CONF")" = 644 ]; t $(( $? == 0 )) "CLI: pelican aus → firewall.conf"
( ARGS=(pelican vielleicht); cmd_firewall ) >/dev/null 2>&1; t $(( $? != 0 )) "CLI: pelican nur an|aus"
( ARGS=(status); cmd_firewall ) | grep -q "Geschützt (nie über diesen Befehl): 22 80 443"; t $(( $? == 0 )) "CLI: status zeigt geschützte Ports"

# ---- Docker-Firewall: Sprung zu GN-FW vor dem DROP
eval "$(root_func docker_fw_rules)"
R=$(docker_fw_rules eth0 "25565" GN-FW)
[ "$(tail -n 2 <<<"$R" | head -n 1)" = "-A DOCKER-USER -i eth0 -j GN-FW" ] && [ "$(tail -n 1 <<<"$R")" = "-A DOCKER-USER -i eth0 -j DROP" ]; t $(( $? == 0 )) "DOCKER-USER: Sprung zu GN-FW direkt vor dem DROP"
! docker_fw_rules eth0 "25565" | grep -q GN-FW; t $(( $? == 0 )) "DOCKER-USER ohne Kette wie bisher"
root_func setup_docker_fw | grep -q 'docker_fw_rules "$ifc" "$ports" "$FW_CHAIN"' && root_func setup_docker_fw | grep -q 'if \[ -x $FW_DOCKER_RESTORE \]; then $FW_DOCKER_RESTORE; fi'
t $(( $? == 0 )) "ghostnode-docker-fw: Kette GN-FW + Wiederherstellung nach Docker-Neustart"

# ---- Einbindung ins Script
grep -q '    firewall|fw) cmd_firewall ;;' "$RSRC" && grep -q '\[ "\$CMD" = firewall \] && continue' "$RSRC" && root_grep -q 'superadmin avatare firewall pma pelican' \
    && root_grep -q 'compgen -W "status auf zu sync pelican"' && grep -q '^  firewall \[status|auf <port\[-port\]> <tcp|udp|beide> \[kommentar\] \[--von=CIDR\]|zu' "$RSRC"
t $(( $? == 0 )) "Befehl „ghostnode firewall“ eingehängt (Hilfe, Tab-Vervollständigung)"
[ "$(grep -c 'want fw && { ( if pel_installed; then pel_load; fi; fw_sync )' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install + update gleichen die Firewall ab"

# ---- Agent: Aufträge fw_open / fw_close / fw_pelican, Stand, Minuten-Abgleich
sed -n "/^# 9.8: Firewall (Admin → Server → 🧱 Firewall)/,/^SECRET_MASK = /p" "$RSRC" | sed '$d' > "$T/fw.py"
sed -n "/^def special_action(act, arg):/,/^    return None/p" "$RSRC" > "$T/sa.py"
mkdir -p "$T/as"
python3 -I - "$T" <<'PY' > "$T/agent.log" 2>&1
import sys, os, re, json, ipaddress, subprocess
T = sys.argv[1]
ROOT_SCRIPT = '/opt/x/ghostnode-root.sh'; S = T + '/as'; KEYRE = re.compile('x'); IPRE = re.compile('x'); SERVICES = {}
def unit(x): return x
exec(open(T + '/fw.py', encoding='utf-8').read())
exec(open(T + '/sa.py', encoding='utf-8').read())
def show(a, x): print('%s|%s|%s' % (a, x, json.dumps(special_action(a, x)[0], ensure_ascii=False)))
for a, x in [('fw_open', '25565/tcp - Minecraft Java'), ('fw_open', '7777/udp,15000/udp,15777/udp 203.0.113.0/24 Satisfactory'),
             ('fw_open', '2456-2458/beide -'), ('fw_open', '9000/udp 2001:db8::/48 Über Größe'), ('fw_close', '25565/beide -'),
             ('fw_close', '15000/udp 203.0.113.0/24'), ('fw_pelican', 'an'), ('fw_pelican', 'aus')]:
    show(a, x)
bad = [('fw_open', '25565;reboot/tcp - x'), ('fw_open', '25565/tcp - $(id)'), ('fw_open', '25565/tcp 1.2.3.4;id'), ('fw_open', '70000/tcp -'),
       ('fw_open', '2458-2456/udp -'), ('fw_open', '1-1001/tcp -'), ('fw_open', '25565/tcp -  x'), ('fw_open', '25565/tcp - x\nreboot'),
       ('fw_open', ','.join(['%d/tcp' % p for p in range(1000, 1007)]) + ' -'), ('fw_open', '25565/icmp -'), ('fw_open', '25565/tcp 0.0.0.0/0'),
       ('fw_open', '25565/tcp 1.2.3.4/33'), ('fw_open', '25565 tcp -'), ('fw_open', '25565/tcp - ' + 'x' * 61), ('fw_open', '25565/tcp - ' + 'ä' * 31),
       ('fw_open', '025565/tcp -'), ('fw_open', '25565/tcp - `id`'), ('fw_close', '25565/tcp'), ('fw_close', '25565/tcp - extra'),
       ('fw_pelican', 'an; reboot'), ('fw_pelican', ''), ('fw_open', '')]
print('bad', all(special_action(a, x)[0][0] == 'sh' for a, x in bad), [x for a, x in bad if special_action(a, x)[0][0] != 'sh'])
print('names', all(re.fullmatch(r'[a-z_]{2,20}(:[a-z0-9-]{2,40})?', a) for a in ('fw_open', 'fw_close', 'fw_pelican')))
json.dump({'rules': [{'proto': 'tcp', 'port': '25565', 'src': 'any', 'origin': 'manual', 'comment': 'Minecraft'},
                     {'proto': 'tcp', 'port': '1;id', 'src': 'any', 'origin': 'manual', 'comment': 'x'},
                     {'proto': 'both', 'port': '27015', 'src': 'any', 'origin': 'pelican:2', 'comment': 'Pelican: CS2 <script>'}],
           'protected': [{'port': '22', 'label': 'SSH'}, {'port': 'x', 'label': 'y'}], 'pelican_auto': True, 'pelican': True, 'ufw': True,
           'docker': True, 'jump': True, 'ok': True, 'changes': 2, 'notes': ['a<b>'], 'last_sync': 5, 'secret': 'nein'}, open(FW_STATE, 'w'))
fi = fw_info(['Status: active', 'x'])
print('info', len(fi['rules']), fi['rules'][0]['port'], len(fi['protected']), fi['ufw_active'], 'secret' in fi, fi['notes'][0], fi['pelican_auto'])
PY
grep -qF 'fw_open|25565/tcp - Minecraft Java|["bash", "/opt/x/ghostnode-root.sh", "firewall", "auf", "25565/tcp", "--von=-", "--kommentar=Minecraft Java", "--yes"]' "$T/agent.log"
t $(( $? == 0 )) "Agent: fw_open → ghostnode firewall auf … (Argumente einzeln, Kommentar als ein Argument)"
grep -qF '"auf", "7777/udp,15000/udp,15777/udp", "--von=203.0.113.0/24", "--kommentar=Satisfactory"' "$T/agent.log" && grep -qF '"--von=2001:db8::/48", "--kommentar=Über Größe"' "$T/agent.log"
t $(( $? == 0 )) "Agent: mehrere Ports, Quelle (v4/v6), Umlaute"
grep -qF 'fw_close|25565/beide -|["bash", "/opt/x/ghostnode-root.sh", "firewall", "zu", "25565/beide", "--von=-", "--yes"]' "$T/agent.log" && grep -qF '"firewall", "pelican", "aus", "--yes"' "$T/agent.log"
t $(( $? == 0 )) "Agent: fw_close und fw_pelican"
grep -q "^bad True \[\]" "$T/agent.log"; t $(( $? == 0 )) "Agent: Einschleusungen und ungültige Werte abgelehnt $(grep '^bad' "$T/agent.log" | head -c 300)"
grep -q "^names True" "$T/agent.log"; t $(( $? == 0 )) "Agent: Auftragsnamen passen ins Muster der Auftragsprüfung"
grep -q "^info 2 25565 1 True False ab 1 True$" "$T/agent.log" || grep -q "^info 1 25565 1 True False ab True$" "$T/agent.log"
t $(( $? == 0 )) "Agent: Stand nur mit geprüften Feldern ($(grep '^info' "$T/agent.log"))"
root_grep -q "^    try: fw_tick()$" && root_grep -q "        fw = fw_info(out\['ufw'\])" && root_grep -q "if act in ('fw_open', 'fw_close', 'fw_pelican'):"
t $(( $? == 0 )) "Agent: Stand im status.json, Abgleich jede Minute, Aufträge eingehängt"
root_grep -q "ok, why = superuser_ok(by)" && root_grep -q "PLAIN = {'backup', 'check', 'watchdog', 'logs', 'backup_verify'}"; t $(( $? == 0 )) "Agent: Firewall-Aufträge nur für RootAdmin und mit Server-Code (nicht in PLAIN)"

# ---- shellcheck (falls vorhanden)
if command -v shellcheck >/dev/null 2>&1; then
    root_block fw | { echo '#!/usr/bin/env bash'; cat; } > "$T/fw_block.sh"
    shellcheck -S warning -e SC2034,SC2154 "$T/fw_block.sh" > "$T/sc.log" 2>&1; t $(( $? == 0 )) "shellcheck -S warning (Block gn-fw) $(head -c 400 "$T/sc.log")"
fi

echo "fw_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
