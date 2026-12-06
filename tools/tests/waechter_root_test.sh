#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für den externen Wächter in server/ghostnode-root.sh (Block „gn-waechter“, Befehl „ghostnode waechter“) – nur mit Mocks:
# curl, openssl, kdig, systemctl, apt-get, ip, getent, hostname sind Platzhalter im PATH; Verbindungsaufbau (/dev/tcp) wird durch
# Test-Funktionen ersetzt. Kein Netz, keine echten Konten. Adressen aus den Dokumentationsbereichen (example.org, 203.0.113.0/24).
# Aufruf: bash tools/tests/waechter_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qF -- "$2" "$1" && t 1 "$3" || { t 0 "$3 (fehlt: „$2“)"; }; }
hasnt() { if grep -qF -- "$2" "$1"; then t 0 "$3 (unerwartet: „$2“)"; else t 1 "$3"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Geheimnisse (Platzhalter, nur für diesen Test) – dürfen nie in argv, conf, Ausgabe, Protokoll oder Zustand auftauchen
DISCORD="https://discord.com/api/webhooks/123456789012345678/GeheimerWebhookSchluessel_abc-XYZ987"
NTFY="https://ntfy.example.net/GeheimesTopic_q7Zr9x"
NTOKEN="tk_GeheimesNtfyToken12345"
SECRET_PARTS=(GeheimerWebhookSchluessel GeheimesTopic GeheimesNtfyToken)

# ---- Umgebung + Mocks (PATH zuerst)
export MOCK_T=$T
mkdir -p "$T/bin" "$T/sent" "$T/etc"
: > "$T/argv.log"; : > "$T/send.log"; : > "$T/mock.log"; : > "$T/web.map"; : > "$T/tls.map"; : > "$T/dns.map"; : > "$T/banner.map"; : > "$T/tcp.ok"
cat > "$T/bin/curl" <<'MOCK'
#!/bin/bash
{ printf 'curl'; for a in "$@"; do printf ' %q' "$a"; done; echo; } >> "$MOCK_T/argv.log"
out=/dev/null cfg='' url='' hdrs=()
while [ $# -gt 0 ]; do
  case "$1" in
    -o) out=$2; shift 2 ;; -w|-A|--max-time|--connect-timeout|--max-filesize|--proto|--data-binary) shift 2 ;;
    -H) hdrs+=("$2"); shift 2 ;; --config) cfg=$2; shift 2 ;; https://*) url=$1; shift ;; *) shift ;;
  esac
done
if [ -n "$cfg" ]; then   # Meldung: Ziel steht nur in der Datei – hier wird nur festgehalten, WOHIN (nie die Adresse)
  u=$(sed -n 's/^url = "\(.*\)"$/\1/p' "$cfg")
  case "$u" in https://discord.com/api/webhooks/*) k=discord ;; https://ntfy.example.net/*) k=ntfy ;; *) k=unbekannt ;; esac
  grep -q '^header = "Authorization: Bearer ' "$cfg" && auth=ja || auth=nein
  n=$(find "$MOCK_T/sent" -type f | wc -l); cat > "$MOCK_T/sent/$((n + 1)).$k"
  printf 'ziel=%s cfgmode=%s auth=%s hdr=%s\n' "$k" "$(stat -c %a "$cfg")" "$auth" "${hdrs[*]}" >> "$MOCK_T/send.log"
  printf '%s' "${MOCK_SEND_CODE:-204}"; exit 0
fi
[ -z "${MOCK_SLEEP:-}" ] || sleep "$MOCK_SLEEP"
line=$(grep -F -- "$url " "$MOCK_T/web.map" | tail -n 1)
[ -n "$line" ] || { printf '000'; exit 7; }
read -r _ code rc body <<<"$line"
[ "$rc" = 0 ] || { printf '000'; exit "$rc"; }
if [ -n "${body:-}" ] && [ "$out" != /dev/null ]; then cp "$body" "$out"; fi
printf '%s' "$code"
MOCK
cat > "$T/bin/openssl" <<'MOCK'
#!/bin/bash
case "$1" in
  s_client) hp=''; while [ $# -gt 0 ]; do [ "$1" = -connect ] && hp=$2; shift; done
            echo "openssl s_client $hp" >> "$MOCK_T/argv.log"
            line=$(grep -F -- "$hp " "$MOCK_T/tls.map" | tail -n 1); [ -n "$line" ] || exit 1
            v=${line#* }; [ "$v" = fail ] && exit 1
            echo "MOCKEND=$v" ;;
  x509) l=$(grep '^MOCKEND=' | head -n 1); [ -n "$l" ] || exit 1; echo "notAfter=${l#MOCKEND=}" ;;
  *) exit 1 ;;
esac
MOCK
cat > "$T/bin/kdig" <<'MOCK'
#!/bin/bash
echo "kdig $*" >> "$MOCK_T/argv.log"
ip=''; for a in "$@"; do case "$a" in @*) ip=${a#@} ;; esac; done
line=$(grep "^$ip " "$MOCK_T/dns.map" | tail -n 1); v=${line#* }
if [ -z "$line" ] || [ "$v" = fail ]; then exit 0; fi
echo "ns1.example.org. hostmaster.example.org. $v 10800 3600 1209600 300"
MOCK
cat > "$T/bin/systemctl" <<'MOCK'
#!/bin/bash
echo "systemctl $*" >> "$MOCK_T/mock.log"
if [ "$1" = is-active ]; then [ -f "$MOCK_T/timer.active" ]; exit; fi
case "$*" in *"enable --now ghostnode-waechter.timer"*) touch "$MOCK_T/timer.active" ;; *"disable --now ghostnode-waechter.timer"*) rm -f "$MOCK_T/timer.active" ;; esac
exit 0
MOCK
printf '#!/bin/sh\necho "apt-get $*" >> "$MOCK_T/mock.log"\nexit 0\n' > "$T/bin/apt-get"
printf '#!/bin/sh\necho "1.1.1.1 via 172.31.1.1 dev eth0 src 198.51.100.7 uid 0"\n' > "$T/bin/ip"
printf '#!/bin/sh\n[ "$2" = ns1.example.org ] && echo "203.0.113.10    STREAM ns1.example.org" && exit 0\nexit 2\n' > "$T/bin/getent"
printf '#!/bin/sh\necho waechter-test\n' > "$T/bin/hostname"
chmod 755 "$T/bin/"*
export PATH="$T/bin:$PATH"

# ---- Block laden (ohne set -e – geprüft wird zusätzlich der echte Aufruf unten)
CONF_DIR=$T/etc
export WA_CONF=$T/etc/waechter.conf WA_ENV=$T/etc/waechter.env WA_STATE=$T/state WA_UNIT_DIR=$T/units WA_TZ=UTC WA_CMD=/usr/local/bin/ghostnode
WARNINGS=(); FAILS=0
ok()   { echo "  ✔ $*"; }
warn() { echo "  ⚠ $*"; WARNINGS+=("$*"); }
fail() { echo "  ✖ $*"; FAILS=$((FAILS + 1)); }
die()  { echo "✖ $*" >&2; exit 1; }
step() { echo "▶ $*"; }
eval "$(root_func save_kv)"
eval "$(root_block waechter)"
declare -F cmd_waechter >/dev/null; t $(( $? == 0 )) "Block gn-waechter geladen"
# Verbindungsaufbau ohne Netz: tcp.ok = erreichbare host:port, banner.map = erste Zeile des Servers
wa_connect() { grep -qxF "$1:$2" "$T/tcp.ok"; }
wa_banner() { local l; l=$(grep -F "$1:$2 " "$T/banner.map" | tail -n 1); [ -n "$l" ] || return 1; printf '%s\r\n' "${l#* }"; }

run() { ( ARGS=("$@"); cmd_waechter ) > "$T/out" 2>&1; }
T0=$(date -u -d '2026-12-06 12:00:00' +%s)
gmt() { date -u -d "@$1" '+%b %e %H:%M:%S %Y GMT'; }
web() { grep -vF -- "$1 " "$T/web.map" > "$T/web.tmp"; echo "$1 $2 ${3:-0} ${4:-}" >> "$T/web.tmp"; mv "$T/web.tmp" "$T/web.map"; }
tls() { grep -vF -- "$1 " "$T/tls.map" > "$T/tls.tmp"; echo "$1 $2" >> "$T/tls.tmp"; mv "$T/tls.tmp" "$T/tls.map"; }
dns() { grep -v "^$1 " "$T/dns.map" > "$T/dns.tmp"; echo "$1 $2" >> "$T/dns.tmp"; mv "$T/dns.tmp" "$T/dns.map"; }
pr() { WA_NOW=$1; shift; run pruefen "$@"; }
sent_count() { find "$T/sent" -type f | wc -l; }
last_sent() { find "$T/sent" -type f -name "*.${1:-discord}" | sort -V | tail -n 1; }
cat > "$T/status_ok.json" <<'J'
{"ok":true,"down":0,"stale":false,"services":[{"id":"bot","name":"Discord-Bot","state":"up"},{"id":"voice","name":"Mumble","state":"up"}]}
J
cat > "$T/status_down.json" <<'J'
{"ok":false,"down":1,"stale":false,"services":[{"id":"bot","name":"Discord-Bot","state":"down"},{"id":"voice","name":"Mumble","state":"up"}]}
J
echo 'kein json <html>' > "$T/status_bad.json"
all_ok() {
    web https://example.org/ 200; web "https://example.org/status.php?format=json" 200 0 "$T/status_ok.json"; web https://hr.example.org/ 404
    tls example.org:443 "$(gmt $((T0 + 60 * 86400)))"; tls hr.example.org:443 "$(gmt $((T0 + 60 * 86400)))"; tls mail.example.org:993 "$(gmt $((T0 + 60 * 86400)))"
    dns 203.0.113.10 2026120601; dns 213.239.242.238 2026120601
    echo "mail.example.org:25 220 mail.example.org ESMTP" > "$T/banner.map"
    printf '1.1.1.1:443\n9.9.9.9:443\n' > "$T/tcp.ok"
}

# ---- Prüfung der Eingaben
wa_discord_ok "$DISCORD"; t $(( $? == 0 )) "Discord-Webhook gültig"
wa_discord_ok "https://discordapp.com/api/webhooks/1/abc_DEF-9"; t $(( $? == 0 )) "discordapp.com gültig"
for bad in "http://discord.com/api/webhooks/1/abc" "https://discord.com.evil.example/api/webhooks/1/abc" "https://discord.com/api/webhooks/x/abc" \
           "https://discord.com/api/webhooks/1/abc def" "https://discord.com/api/webhooks/1/abc\"x" "https://evil.example/?https://discord.com/api/webhooks/1/a" \
           "https://discord.com/api/webhooks/1/abc/../../x"; do
    wa_discord_ok "$bad"; t $(( $? != 0 )) "Discord-Webhook abgelehnt: $bad"
done
wa_ntfy_ok "$NTFY"; t $(( $? == 0 )) "ntfy-Adresse gültig"
for bad in "http://ntfy.sh/abcdefg" "https://ntfy.sh/abc" "https://ntfy.sh/abcdefg/x" "https://NTFY.sh/abcdefg" "https://ntfy.sh/abc defg" "https://ntfy.sh/abcdefg\"" "https://ntfy.sh:8080/abcdefg"; do
    wa_ntfy_ok "$bad"; t $(( $? != 0 )) "ntfy-Adresse abgelehnt: $bad"
done
wa_token_ok "$NTOKEN"; t $(( $? == 0 )) "ntfy-Token gültig"
wa_token_ok 'tk_abc"; rm'; t $(( $? != 0 )) "ntfy-Token mit Sonderzeichen abgelehnt"
wa_target_ok https "https://example.org/status.php?format=json"; t $(( $? == 0 )) "Ziel https mit Abfrage gültig"
wa_target_ok https "https://example.org/ x"; t $(( $? != 0 )) "Ziel https mit Leerzeichen abgelehnt"
wa_target_ok tcp "mail.example.org:70000"; t $(( $? != 0 )) "Ziel tcp mit Port > 65535 abgelehnt"
wa_target_ok smtp "mail.example.org:25"; t $(( $? == 0 )) "Ziel smtp host:port gültig"
wa_target_ok dns "203.0.113.10"; t $(( $? == 0 )) "Ziel dns IPv4 gültig"
wa_target_ok dns "example.org"; t $(( $? != 0 )) "Ziel dns ohne IP abgelehnt"

# ---- Regeln (reine Funktion)
WA_NOW=$T0
r=$(wa_decide ok 0 0 0 0 0 fail "$T0"); is "$r" "ok 1 0 $T0 $T0 0 none 0" "1. Fehlschlag: noch kein Ausfall"
r=$(wa_decide ok 1 0 "$T0" "$T0" 0 fail $((T0 + 60))); is "$r" "down 2 0 $T0 $T0 $((T0 + 60)) down 60" "2. Fehlschlag: Ausfall, seit dem 1. Fehlschlag"
r=$(wa_decide ok 1 0 "$T0" "$T0" 0 ok $((T0 + 60))); is "$(echo "$r" | awk '{print $1, $7}')" "ok none" "1 Fehlschlag, dann ok: keine Meldung (kein Flattern)"
r=$(wa_decide down 30 0 "$T0" "$T0" $((T0 + 60)) fail $((T0 + 1800))); is "$(echo "$r" | awk '{print $7}')" "none" "nach 30 min: keine Erinnerung"
r=$(wa_decide down 61 0 "$T0" "$T0" $((T0 + 60)) fail $((T0 + 3660))); is "$(echo "$r" | awk '{print $1, $6, $7}')" "down $((T0 + 3660)) erinnerung" "nach 60 min: Erinnerung"
r=$(wa_decide down 5 0 "$T0" "$T0" $((T0 + 60)) ok $((T0 + 420))); is "$(echo "$r" | awk '{print $1, $7, $8}')" "ok zurueck 420" "Rückkehr mit Dauer"
is "$(wa_text zurueck web "$T0" 420 "HTTP 200")" "🟢 GhostNode: web wieder erreichbar nach 7 min" "Text Rückkehr"
is "$(wa_text down web "$T0" 60 "HTTP 502")" "🔴 GhostNode: web ausgefallen (seit 12:00) – HTTP 502" "Text Ausfall"
is "$(wa_dauer 7500)" "2 h 5 min" "Dauer in Stunden"
r=$(wa_decide ok 0 0 "$T0" 0 0 warn "$T0"); is "$(echo "$r" | awk '{print $1, $7}')" "ok none" "1. Warnung: noch keine Meldung"
r=$(wa_decide ok 0 1 "$T0" 0 0 warn $((T0 + 60))); is "$(echo "$r" | awk '{print $1, $7}')" "warn warnung" "2. Warnung: Meldung"
r=$(wa_decide warn 0 5 "$T0" 0 "$T0" warn $((T0 + 3600))); is "$(echo "$r" | awk '{print $7}')" "none" "Warnung: keine stündliche Erinnerung"
r=$(wa_decide warn 0 2 "$T0" 0 "$T0" ok $((T0 + 60))); is "$(echo "$r" | awk '{print $1, $7}')" "ok warnung-weg" "Warnung vorbei: Meldung"

# ---- einrichten (Meldewege über stdin, unsichtbar)
run einrichten --ziel=example.org --ip=203.0.113.10 <<<"$(printf '%s\n%s\n%s\n' "$DISCORD" "$NTFY" "$NTOKEN")"; RC=$?
t $(( RC == 0 )) "einrichten klappt"; [ "$RC" = 0 ] || cat "$T/out"
has "$WA_CONF" "ziel=example.org" "conf: Ziel"
for l in "check web https https://example.org/" "check status status https://example.org/status.php?format=json" "check dns-ns1 dns 203.0.113.10" \
         "check dns-hetzner dns 213.239.242.238" "check mail-smtp smtp mail.example.org:25" "check mail-imap tls mail.example.org:993" "check hr antwort https://hr.example.org/"; do
    grep -qxF "$l" "$WA_CONF"; t $(( $? == 0 )) "Standard-Prüfung: $l"
done
is "$(grep -c '^check ' "$WA_CONF")" 7 "genau 7 Standard-Prüfungen"
is "$(stat -c %a "$WA_CONF")" 640 "waechter.conf 0640"
is "$(stat -c %a "$WA_ENV")" 600 "waechter.env 0600"
is "$(stat -c %a "$WA_STATE")" 700 "Zustand 0700"
has "$WA_ENV" "WA_DISCORD_URL='$DISCORD'" "env: Discord-Webhook gespeichert"
has "$WA_ENV" "WA_NTFY_URL='$NTFY'" "env: ntfy gespeichert"
has "$WA_ENV" "WA_NTFY_TOKEN='$NTOKEN'" "env: ntfy-Token gespeichert"
for p in "${SECRET_PARTS[@]}"; do hasnt "$WA_CONF" "$p" "Geheimnis nicht in waechter.conf ($p)"; hasnt "$T/out" "$p" "Geheimnis nicht auf dem Bildschirm beim Einrichten ($p)"; done
U=$T/units/ghostnode-waechter.service
for l in "Type=oneshot" "NoNewPrivileges=yes" "ProtectSystem=strict" "ReadWritePaths=$T/state" "PrivateTmp=yes" "ProtectHome=yes" "ExecStart=/usr/local/bin/ghostnode waechter pruefen --leise" "TimeoutStartSec=55"; do
    grep -qxF "$l" "$U"; t $(( $? == 0 )) "Dienst gehärtet: $l"
done
is "$(grep -c '^ReadWritePaths=' "$U")" 1 "nur ein beschreibbarer Pfad"
has "$T/units/ghostnode-waechter.timer" "OnCalendar=*-*-* *:*:00" "Timer jede Minute"
has "$T/mock.log" "systemctl enable --now ghostnode-waechter.timer" "Timer eingeschaltet"
hasnt "$T/mock.log" "apt-get install" "Werkzeuge vorhanden → kein apt-get install"
cp "$WA_CONF" "$T/conf.1"; cp "$WA_ENV" "$T/env.1"; cp "$U" "$T/unit.1"
run einrichten --ziel=example.org --ip=203.0.113.10 < /dev/null; RC=$?
t $(( RC == 0 )) "einrichten zweimal klappt (idempotent)"
cmp -s "$WA_CONF" "$T/conf.1"; t $(( $? == 0 )) "idempotent: conf unverändert"
cmp -s "$WA_ENV" "$T/env.1"; t $(( $? == 0 )) "idempotent: Meldewege bleiben"
cmp -s "$U" "$T/unit.1"; t $(( $? == 0 )) "idempotent: Dienst unverändert"
has "$T/out" "Discord: eingerichtet" "zweiter Lauf fragt Discord nicht neu"
run einrichten --ziel=example.org --ip=198.51.100.7 < /dev/null; t $(( $? != 0 )) "auf dem Hauptserver selbst: Abbruch"
has "$T/out" "ZWEITEN Server" "Hinweis: gehört auf einen zweiten Server"
run einrichten --ziel='example.org;rm' --ip=203.0.113.10 < /dev/null; t $(( $? != 0 )) "ungültiges Ziel: Abbruch"
# ohne --ip: ns1.<domain> wird aufgelöst (eigene Zusatz-Prüfung bleibt bei --standard)
( ARGS=(check add extra tcp mail.example.org:587); cmd_waechter ) > /dev/null 2>&1
run einrichten --ziel=example.org --standard < /dev/null; RC=$?
t $(( RC == 0 )) "einrichten ohne --ip (ns1 aufgelöst)"
grep -qxF "check dns-ns1 dns 203.0.113.10" "$WA_CONF"; t $(( $? == 0 )) "ohne --ip: dns-ns1 aus ns1.example.org"
grep -qxF "check extra tcp mail.example.org:587" "$WA_CONF"; t $(( $? == 0 )) "--standard: eigene Prüfung bleibt"
( ARGS=(check entfernen extra); cmd_waechter ) > /dev/null 2>&1
# Werkzeuge fehlen → apt-get (nur dann)
( PATH="$T/nobin:/usr/bin:/bin"; mkdir -p "$T/nobin"; for c in getent ip; do ln -sf "$T/bin/$c" "$T/nobin/$c"; done; printf '#!/bin/sh\necho "apt-get $*" >> "$MOCK_T/mock.log"\n' > "$T/nobin/apt-get"; chmod 755 "$T/nobin/apt-get"
  command() { if [ "$1" = -v ] && [[ " curl jq openssl kdig dig " == *" $2 "* ]]; then return 1; fi; builtin command "$@"; }
  wa_deps ) > "$T/out" 2>&1
has "$T/mock.log" "apt-get install -y -qq curl jq openssl" "fehlende Werkzeuge über apt-get"; has "$T/mock.log" "knot-dnsutils" "kdig aus knot-dnsutils"

# ---- Kanal: ungültige Eingabe wird abgelehnt, nichts gespeichert, Eingabe nie angezeigt
cp "$WA_ENV" "$T/env.2"
run kanal discord <<<"https://evil.example/api/webhooks/1/BoeseEingabe123"; t $(( $? != 0 )) "kanal discord: falsche Adresse abgelehnt"
cmp -s "$WA_ENV" "$T/env.2"; t $(( $? == 0 )) "kanal discord: nichts gespeichert"
hasnt "$T/out" "BoeseEingabe123" "kanal discord: Eingabe nicht auf dem Bildschirm"
run kanal ntfy <<<"$(printf 'http://ntfy.sh/zukurz\n')"; t $(( $? != 0 )) "kanal ntfy: falsche Adresse abgelehnt"
cmp -s "$WA_ENV" "$T/env.2"; t $(( $? == 0 )) "kanal ntfy: nichts gespeichert"

# ---- check add / entfernen / liste
run check add x1 ftp host:21; t $(( $? != 0 )) "check add: unbekannter Typ abgelehnt"
run check add 'X Y' tcp host:21; t $(( $? != 0 )) "check add: ungültiger Name abgelehnt"
run check add web tcp host:21; t $(( $? != 0 )) "check add: doppelter Name abgelehnt"
run check add ssh tcp 'host:22;reboot'; t $(( $? != 0 )) "check add: ungültiges Ziel abgelehnt"
run check add submission smtp mail.example.org:587; t $(( $? == 0 )) "check add: smtp 587"
grep -qxF "check submission smtp mail.example.org:587" "$WA_CONF"; t $(( $? == 0 )) "check add: in der conf"
run check entfernen submission; t $(( $? == 0 )) "check entfernen"
hasnt "$WA_CONF" "submission" "check entfernen: weg"
run check entfernen gibtsnicht; t $(( $? != 0 )) "check entfernen: unbekannt → Fehler"
run check liste; has "$T/out" "dns-hetzner" "check liste zeigt Prüfungen"

# ---- Läufe: alles in Ordnung
all_ok
pr "$T0"; RC=$?
t $(( RC == 0 )) "Lauf: alles ok"; [ "$RC" = 0 ] || cat "$T/out"
is "$(sent_count)" 0 "alles ok: keine Meldung"
is "$(grep -c '✔' "$T/out")" 7 "alles ok: 7 × ✔"
has "$T/argv.log" "kdig +norec" "DNS: ohne Rekursion gefragt"
has "$T/argv.log" "@213.239.242.238 example.org SOA" "DNS: SOA direkt am Hetzner-Nameserver"
ls "$WA_STATE"/check-*.state > /dev/null 2>&1; t $(( $? == 0 )) "Zustand je Prüfung als Datei"
is "$(find "$WA_STATE" -name '.check-*' | wc -l)" 0 "keine Reste von tmp-Dateien"
is "$(stat -c %a "$WA_STATE/check-web.state")" 600 "Zustandsdatei 0600"

# ---- Zeitlimits und parallele Prüfungen (der ganze Lauf muss < 50 s bleiben)
has "$T/argv.log" "--max-time 10" "curl: höchstens 10 s je Prüfung"
root_grep -c 'timeout 1[02] ' > /dev/null; t $(( $? == 0 )) "Werkzeuge mit timeout aufgerufen"
grep -qx 'TimeoutStartSec=55' "$T/units/ghostnode-waechter.service"; t $(( $? == 0 )) "Dienst: harte Grenze 55 s"
s0=$(date +%s%N); MOCK_SLEEP=2 pr $((T0 + 30)); el=$(( ($(date +%s%N) - s0) / 1000000 ))
t $(( el < 5000 )) "3 langsame Web-Prüfungen (je 2 s) laufen parallel (${el} ms)"
rm -f "$WA_STATE"/check-*.state; pr "$T0"

# ---- Ausfall erst nach 2 Fehlschlägen, Erinnerung nach 60 min, Rückkehr mit Dauer
web https://example.org/ 502
pr $((T0 + 60)); has "$T/out" "1. Fehlschlag" "1. Fehlschlag angezeigt"
is "$(sent_count)" 0 "1. Fehlschlag: keine Meldung"
pr $((T0 + 120))
is "$(sent_count)" 2 "2. Fehlschlag: Meldung an Discord + ntfy"
D=$(last_sent discord); N=$(last_sent ntfy)
jq -e '.allowed_mentions.parse == []' "$D" > /dev/null; t $(( $? == 0 )) "Discord: allowed_mentions parse []"
is "$(jq -r '.embeds[0].description' "$D")" "🔴 GhostNode: web ausgefallen (seit 12:01) – HTTP 502" "Discord: Ausfall-Text"
is "$(cat "$N")" "🔴 GhostNode: web ausgefallen (seit 12:01) – HTTP 502" "ntfy: Ausfall-Text"
has "$T/send.log" "ziel=ntfy cfgmode=600 auth=ja hdr=X-Title: GhostNode Waechter X-Priority: 4" "ntfy: Priorität hoch beim Ausfall, Token als Kopfzeile"
is "$(grep -c 'cfgmode=600' "$T/send.log")" "$(wc -l < "$T/send.log")" "curl-Konfiguration immer 0600"
is "$(find "$WA_STATE" -name '.curl.*' | wc -l)" 0 "curl-Konfiguration danach gelöscht"
pr $((T0 + 1800)); is "$(sent_count)" 2 "nach 30 min: keine neue Meldung"
pr $((T0 + 120 + 3600)); is "$(sent_count)" 4 "nach 60 min: Erinnerung"
has "$(last_sent discord)" "weiterhin ausgefallen" "Erinnerungstext"
web https://example.org/ 200
pr $((T0 + 120 + 3660)); is "$(sent_count)" 6 "Rückkehr: Meldung"
is "$(jq -r '.embeds[0].description' "$(last_sent discord)")" "🟢 GhostNode: web wieder erreichbar nach 1 h 2 min" "Rückkehr mit Dauer"
has "$T/send.log" "X-Priority: 3" "ntfy: normale Priorität bei Rückkehr"
pr $((T0 + 120 + 3720)); is "$(sent_count)" 6 "danach ruhig"

# ---- Zertifikat < 14 Tage → ⚠ (Zertifikat wird nur alle 6 h neu gelesen)
rm -f "$WA_STATE"/check-*.state; : > "$T/send.log"; rm -f "$T/sent/"*
B=$((T0 + 86400))
tls example.org:443 "$(gmt $((B + 9 * 86400 + 3600)))"
pr "$B"; pr $((B + 60))
has "$T/out" "Zertifikat für example.org läuft in 9 Tagen ab" "Zertifikat < 14 Tage: Warnung"
has "$(last_sent discord)" "⚠ GhostNode: Zertifikat für example.org läuft in 9 Tagen ab (web)" "Zertifikats-Warnung gemeldet"
is "$(sent_count)" 2 "Warnung einmal (Discord + ntfy)"
pr $((B + 120)); is "$(sent_count)" 2 "Warnung nicht jede Minute"

# ---- Status-Seite meldet einen Dienst gestört → ⚠; keine gültige JSON → ✖
all_ok; rm -f "$WA_STATE"/check-*.state "$T/sent/"*
web "https://example.org/status.php?format=json" 200 0 "$T/status_down.json"
pr "$B"; pr $((B + 60))
has "$T/out" "laut Status-Seite: Discord-Bot (down)" "Status-Seite: gestörter Dienst als ⚠"
has "$(last_sent discord)" "⚠ GhostNode: laut Status-Seite: Discord-Bot (down) (status)" "Status-Seite: Warnung gemeldet"
web "https://example.org/status.php?format=json" 200 0 "$T/status_bad.json"
pr $((B + 120)); has "$T/out" "keine gültige JSON-Antwort" "Status-Seite ohne JSON: Fehler"
web "https://example.org/status.php?format=json" 200 0 "$T/status_ok.json"

# ---- DNS: Serial > 30 min verschieden → ⚠
all_ok; rm -f "$WA_STATE"/check-*.state "$WA_STATE/_dns" "$T/sent/"*
dns 203.0.113.10 2026120602
pr "$B"; has "$T/out" "Serial 2026120601" "verschiedene Serial: erst ok"
[ -f "$WA_STATE/_dns" ]; t $(( $? == 0 )) "Beginn des Unterschieds gemerkt"
pr $((B + 1200)); hasnt "$T/out" "statt" "nach 20 min: noch keine Warnung"
pr $((B + 1860)); pr $((B + 1920))
has "$T/out" "Serial 2026120601 statt 2026120602" "nach > 30 min: ⚠ für den älteren Nameserver"
has "$(last_sent discord)" "(dns-hetzner)" "Serial-Warnung gemeldet"
dns 213.239.242.238 2026120602
pr $((B + 1980)); [ ! -f "$WA_STATE/_dns" ]; t $(( $? == 0 )) "gleiche Serial: Merker weg"

# ---- eigenes Netz gestört: mehr als die Hälfte fehlgeschlagen + Anker weg → nichts melden, Zustände bleiben
all_ok; rm -f "$WA_STATE"/check-*.state "$T/sent/"*
pr "$B"; pr $((B + 60))
for u in https://example.org/ "https://example.org/status.php?format=json" https://hr.example.org/; do web "$u" 000 7; done
dns 203.0.113.10 fail; dns 213.239.242.238 fail; : > "$T/tcp.ok"
cat "$WA_STATE"/check-*.state | md5sum > "$T/st.1"
pr $((B + 120)); pr $((B + 180))
is "$(sent_count)" 0 "eigenes Netz gestört: keine Meldung"
cat "$WA_STATE"/check-*.state | md5sum | cmp -s - "$T/st.1"; t $(( $? == 0 )) "eigenes Netz gestört: Zustände unverändert"
has "$WA_STATE/waechter.log" "eigenes Netz gestört" "eigenes Netz gestört: lokal protokolliert"
run status; has "$T/out" "Eigenes Netz gestört" "status zeigt gestörtes eigenes Netz"
printf '9.9.9.9:443\n' > "$T/tcp.ok"
pr $((B + 240)); pr $((B + 300))
t $(( $(sent_count) > 0 )) "Anker erreichbar: echter Ausfall wird gemeldet"
has "$(last_sent discord)" "🔴 GhostNode: web ausgefallen" "Ausfall nach Netz-Rückkehr korrekt"
[ ! -f "$WA_STATE/_netz" ]; t $(( $? == 0 )) "Netz-Merker weg"

# ---- Zustellung scheitert → im nächsten Lauf nachgeschickt
all_ok; rm -f "$WA_STATE"/check-*.state "$WA_STATE/offen" "$T/sent/"*
pr "$B"; web https://example.org/ 503
pr $((B + 60)); MOCK_SEND_CODE=500 pr $((B + 120))
grep -q 'web ausgefallen' "$WA_STATE/offen"; t $(( $? == 0 )) "nicht zugestellt: gemerkt"
has "$T/out" "nicht zugestellt" "nicht zugestellt: Hinweis"
hasnt "$WA_STATE/offen" "GeheimerWebhook" "Warteschlange ohne Geheimnis"
pr $((B + 180))
[ ! -f "$WA_STATE/offen" ]; t $(( $? == 0 )) "nächster Lauf: nachgeschickt"
has "$(last_sent discord)" "gemeldet verspätet" "nachgeschickte Meldung gekennzeichnet"

# ---- atomare Zustandsdateien: scheitert mv, bleibt die alte Datei unversehrt
all_ok; pr $((B + 240)); cp "$WA_STATE/check-web.state" "$T/web.state.1"
mkdir -p "$T/mvbin"; cat > "$T/mvbin/mv" <<'MOCK'
#!/bin/bash
case "${@: -1}" in */check-web.state) exit 1 ;; esac
exec /bin/mv "$@"
MOCK
chmod 755 "$T/mvbin/mv"
web https://example.org/ 500
PATH="$T/mvbin:$PATH" pr $((B + 300))
cmp -s "$WA_STATE/check-web.state" "$T/web.state.1"; t $(( $? == 0 )) "mv scheitert: alter Zustand unversehrt"
is "$(find "$WA_STATE" -name '.check-*' | wc -l)" 0 "mv scheitert: keine halben Dateien"
has "$WA_STATE/waechter.log" "Zustand für web nicht geschrieben" "mv scheitert: protokolliert"
root_grep -A3 '^wa_state_write() {' | grep -q 'mktemp "$WA_STATE/.check-$1.XXXXXX"'; t $(( $? == 0 )) "Zustand über tmp-Datei im selben Ordner"
web https://example.org/ 200; pr $((B + 360))

# ---- --leise: nur Meldungen
rm -f "$WA_STATE"/check-*.state; pr $((B + 420)) --leise
is "$(wc -c < "$T/out")" 0 "--leise ohne Ereignis: keine Ausgabe"

# ---- status, test, kanal entfernen
run status; RC=$?
t $(( RC == 0 )) "status klappt"
has "$T/out" "Meldewege: Discord ja · ntfy ja (mit Token)" "status: Meldewege ja/nein"
has "$T/out" "Zeitplan: an" "status: Zeitplan an"
has "$T/out" "mail-imap" "status: Tabelle"
rm -f "$T/sent/"*; : > "$T/send.log"
run test; t $(( $? == 0 )) "test: an beide Meldewege"
is "$(sent_count)" 2 "test: zwei Testmeldungen"
has "$(last_sent discord)" "Testmeldung" "test: Text"
MOCK_SEND_CODE=401 run test; t $(( $? != 0 )) "test: abgelehnte Zustellung → Fehler"
has "$T/out" "nicht angenommen (HTTP 401)" "test: Grund"
run kanal entfernen ntfy; t $(( $? == 0 )) "kanal entfernen ntfy"
hasnt "$WA_ENV" "NTFY_URL='http" "ntfy aus env entfernt"
run status; has "$T/out" "ntfy nein" "status: ntfy nein"
is "$(stat -c %a "$WA_ENV")" 600 "env bleibt 0600"
printf '%s\n%s\n' "$NTFY" "$NTOKEN" | ( ARGS=(kanal ntfy); cmd_waechter ) > "$T/out" 2>&1; t $(( $? == 0 )) "kanal ntfy neu eingetragen"

# ---- Geheimnisse nirgends sonst (argv aller Platzhalter, Ausgaben, Protokoll, Zustand, Meldungen)
for p in "${SECRET_PARTS[@]}"; do
    hasnt "$T/argv.log" "$p" "Geheimnis nie in argv ($p)"
    hasnt "$T/send.log" "$p" "Geheimnis nicht in den Kopfzeilen ($p)"
    grep -rqF -- "$p" "$WA_STATE" "$WA_CONF" "$T/units" "$T/sent" "$T/out" 2>/dev/null; t $(( $? != 0 )) "Geheimnis nicht in Zustand/conf/Units/Meldungen ($p)"
done

# ---- an / aus
run aus; t $(( $? == 0 )) "aus"
has "$T/mock.log" "systemctl disable --now ghostnode-waechter.timer" "aus: Timer gestoppt"
grep -qx 'an=0' "$WA_CONF"; t $(( $? == 0 )) "aus: in der conf"
rm -f "$T/sent/"*; web https://example.org/ 500; pr $((B + 480)) --leise; pr $((B + 540)) --leise
is "$(sent_count)" 0 "aus: Timer-Lauf meldet nichts"
web https://example.org/ 200
run an; t $(( $? == 0 )) "an"
grep -qx 'an=1' "$WA_CONF"; t $(( $? == 0 )) "an: in der conf"

# ---- echter Aufruf des Scripts (set -Eeuo pipefail, vor load_conf) – nur als root, nur gestubbte Prüfungen (kein /dev/tcp)
if [ "$(id -u)" = 0 ]; then
    mkdir -p "$T/int"
    grep -v -e '^check mail-smtp' "$WA_CONF" > "$T/int/waechter.conf"; cp "$WA_ENV" "$T/int/waechter.env"; chmod 600 "$T/int/waechter.env"
    rm -f "$T/sent/"*
    for c in "pruefen" "pruefen --leise" "status" "check liste" "hilfe"; do
        # shellcheck disable=SC2086
        GN_LOCK_FILE=$T/int/ghostnode.lock WA_CONF=$T/int/waechter.conf WA_ENV=$T/int/waechter.env WA_STATE=$T/int/state WA_UNIT_DIR=$T/int/units WA_NOW=$B WA_ANKER="203.0.113.250:443" \
            bash "$SCRIPT" waechter $c > "$T/out" 2>&1; RC=$?
        t $(( RC == 0 )) "echter Aufruf: ghostnode waechter $c"; [ "$RC" = 0 ] || cat "$T/out"
        hasnt "$T/out" "Abbruch in " "echter Aufruf ohne Abbruch: $c"
    done
    web https://example.org/ 502
    for s in 60 120; do WA_CONF=$T/int/waechter.conf WA_ENV=$T/int/waechter.env WA_STATE=$T/int/state WA_NOW=$((B + s)) WA_ANKER="203.0.113.250:443" \
        bash "$SCRIPT" waechter pruefen --leise > "$T/out" 2>&1; done
    has "$T/out" "🔴 GhostNode: web ausgefallen" "echter Aufruf: Ausfall erkannt (--leise zeigt nur die Meldung)"
    is "$(sent_count)" 2 "echter Aufruf: Meldung verschickt"
    web https://example.org/ 200
else
    echo "  (echter Aufruf übersprungen – nicht root)"
fi

# ---- entfernen: nur mit --ja ohne Terminal, Kopie der conf (0600) bleibt
run entfernen < /dev/null; t $(( $? != 0 )) "entfernen ohne --ja und ohne Terminal: Abbruch"
[ -f "$WA_CONF" ]; t $(( $? == 0 )) "entfernen abgebrochen: conf bleibt"
run entfernen --ja; t $(( $? == 0 )) "entfernen --ja"
[ ! -f "$WA_CONF" ] && [ ! -f "$WA_ENV" ] && [ ! -e "$T/units/ghostnode-waechter.timer" ] && [ ! -e "$T/units/ghostnode-waechter.service" ]; t $(( $? == 0 )) "entfernen: conf, env, Units weg"
BAK=$(find "$T/etc" -name 'waechter.conf.bak-*' | head -n 1)
[ -n "$BAK" ] && [ "$(stat -c %a "$BAK")" = 600 ]; t $(( $? == 0 )) "entfernen: Kopie der conf mit Zeitstempel (0600)"
grep -qxF "ziel=example.org" "$BAK"; t $(( $? == 0 )) "entfernen: Kopie vollständig"
[ ! -d "$WA_STATE" ]; t $(( $? == 0 )) "entfernen: Zustand weg"
run status; has "$T/out" "nicht eingerichtet" "status nach entfernen"

# ---- Hilfe + Tab-Vervollständigung
grep -q '  waechter \[status|einrichten' "$RSRC"; t $(( $? == 0 )) "Hilfe nennt waechter"
root_grep -q ' crons waechter backup '; t $(( $? == 0 )) "Tab-Vervollständigung: waechter"
grep -q 'case "\$CMD" in waechter|watchdog) continue' "$RSRC"; t $(( $? == 0 )) "Optionen von waechter werden durchgereicht"

echo; [ "$FAILN" = 0 ] && echo "waechter_root_test: $PASS ok, 0 Fehler" || { echo "waechter_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
