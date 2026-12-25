#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den 🔞 GhostStrip-Export im Block „gn-darkroom“ (server/module/68-darkroom.sh) – nur Mocks und Wegwerf-Ordner: kein echtes Pixelfed,
# keine Datenbank, kein systemd. Prüft: Schlüssel der zwei Verbraucher (0640/0600, verschieden, bleiben, nie in argv/Ausgaben), sicheres Kopieren
# (keine Symlinks auf dem Weg, nur reguläre Dateien des darkroom-Benutzers mit einem Link, Signatur = Bildtyp, nur public/…), undurchsichtige
# Namen (keine Darkroom-Pfade/-IDs im Index), Löschen entfernter Beiträge, fail closed (Not-Aus, aus, Liste/Abfrage kaputt → leer), Takt in der
# Wache, Entfernen, Bot-Einheit mit zweiter Schlüssel-Datei. Aufruf: bash tools/tests/strip_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); [ -n "${KEEP:-}" ] || trap 'rm -rf "$T"' EXIT; [ -n "${KEEP:-}" ] && echo "T=$T"
. "$HERE/lib/rootsrc.sh"
PASS=0; FAILN=0
t() { [ -n "${VERBOSE:-}" ] && echo "· $2"; if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
DR_DIR=$T/www/darkroom; DR_HOMEDIR=$T/lib/darkroom; DR_LOG=$T/darkroom.log; DR_PXF_CONF=$T/etc/darkroom.conf; DR_STRIP_DIR=$T/strip; DR_STRIP_EVERY=110
DR_TOR_ENV=$T/etc/darkroom-tor.env
OUT=$T/out.log; ARGV=$T/argv.log; : > "$OUT"; : > "$ARGV"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }; step() { :; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
eval "$(root_block pixelfed)"
root_block darkroom > "$T/dr-block.sh"; eval "$(cat "$T/dr-block.sh")"
declare -F dr_strip_env dr_strip_export dr_strip_wache dr_strip_leeren dr_strip_cmd >/dev/null; t $(( $? == 0 )) "GhostStrip-Funktionen im Block gn-darkroom"

APP_USER=$(id -gn); WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/darkroom-oidc.php"; HAS_SYSTEMD=1
WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
save_kv() { local f=$1 v; shift; : > "$f"; for v in "$@"; do printf "%s='%s'\n" "$v" "${!v:-}" >> "$f"; done; }
rand() { head -c 600 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | cut -c1-"${1:-32}"; }
chown() { :; }
systemctl() { echo "systemctl $*" >> "$T/act.log"; return 0; }
id() { case "${1:-}" in -u) if [ "${2:-}" = darkroom ]; then command id -u; elif [ -n "${2:-}" ]; then return 1; else command id -u; fi ;; *) command id "$@" ;; esac; }
LISTE='{"v":1,"ok":true,"on":true,"subs":["5","7"]}'
pxf_web() { echo "$*" >> "$ARGV"; [ "${LISTE_FAIL:-0}" = 1 ] && return 1; case "$*" in *strip-liste*) echo "$LISTE" ;; esac; }
HALTEN='{"v":1,"ok":true,"halten":[],"nie":[],"quelle":[],"loeschen":[],"beweis":[]}'
dr_web_in_mock() { echo "$*" >> "$ARGV"; tee "$T/meldungen" >> "$T/meldungen.alle"; echo >> "$T/meldungen.alle"; [ "${HALTEN_FAIL:-0}" = 1 ] && return 1; echo "$HALTEN"; }
GNSTRIP=""
ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"paths":[]}'; ACT2=''
pxf_php_boot_in() { local code=$1; shift
    case "$code" in *GNSTRIPACT*) echo "act" >> "$ARGV"; cat > "$T/auftrag.$(ls "$T" | grep -c '^auftrag')"
        if [ -n "$ACT2" ] && [ "$(ls "$T" | grep -c '^auftrag')" -ge 2 ]; then echo "GNSTRIPACT=$ACT2"; else echo "GNSTRIPACT=$ACT"; fi; return ;; esac
    echo "php_boot $*" >> "$ARGV"; printf '%s\n' "$@" > "$T/boot-env"; cat > "$T/boot-in"; echo "noise"; echo "GNSTRIP=$GNSTRIP"; }
pxf_php_boot() { pxf_php_boot_in "$@" </dev/null; }

# Umgebung einer Darkroom-Instanz (dr_ctx + feste Werte statt pxf_load)
strip_ctx() { dr_ctx; dr_web_in() { dr_web_in_mock "$@"; }; PXF_HOME=$DR_HOMEDIR; PXF_DIR=$DR_DIR; PXF_USER=darkroom; PXF_LOG=$DR_LOG; PXF_TOOL=tools/darkroom-oidc.php; pxf_load() { :; }; }
mkdir -p "$DR_HOMEDIR" "$DR_DIR/storage/app/public/m/a" ; : > "$DR_PXF_CONF"; : > "$DR_DIR/artisan"

# ---- Schlüssel
( strip_ctx; dr_strip_env ); rc=$?
t $(( rc == 0 )) "Schlüssel angelegt"
W=$(sed -n "s/^STRIP_WEB_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env"); B=$(sed -n "s/^STRIP_BOT_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env"); G=$(sed -n "s/^GN_STRIP_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip-bot.env")
[[ "$W" =~ ^[A-Za-z0-9]{64,256}$ ]] && [[ "$B" =~ ^[A-Za-z0-9]{64,256}$ ]] && [ "$W" != "$B" ] && [ "$G" = "$B" ]; t $(( $? == 0 )) "zwei verschiedene Schlüssel (Web, Bot); Bot-Datei enthält nur den Bot-Schlüssel"
[ "$(stat -c %a "$CONF_DIR/strip.env")" = 640 ] && [ "$(stat -c %a "$CONF_DIR/strip-bot.env")" = 600 ] && [ "$(grep -c . "$CONF_DIR/strip-bot.env")" = 1 ]
t $(( $? == 0 )) "strip.env 0640 (root + Webseite); strip-bot.env ohne Bot-Benutzer 0600"
! grep -qF -e "$W" -e "$B" "$OUT" "$ARGV" "$T/act.log" 2>/dev/null; t $(( $? == 0 )) "Schlüssel nie in Ausgaben/argv"
grep -q 'systemctl try-restart ghostnode-bot' "$T/act.log"; t $(( $? == 0 )) "neuer Bot-Schlüssel → Bot neu starten (liest ihn beim Start)"
: > "$T/act.log"; ( strip_ctx; dr_strip_env )
[ "$(sed -n "s/^STRIP_WEB_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env")" = "$W" ] && [ "$(sed -n "s/^GN_STRIP_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip-bot.env")" = "$B" ] && ! grep -q try-restart "$T/act.log"
t $(( $? == 0 )) "zweiter Lauf: Schlüssel bleiben, kein Neustart"
printf "STRIP_WEB_KEY='kurz'\nSTRIP_BOT_KEY='%s'\n" "$B" > "$CONF_DIR/strip.env"; ( strip_ctx; dr_strip_env )
W2=$(sed -n "s/^STRIP_WEB_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env"); [[ "$W2" =~ ^[A-Za-z0-9]{64,256}$ ]]; t $(( $? == 0 )) "ungültiger Schlüssel wird ersetzt"
printf "STRIP_WEB_KEY='%s'\nSTRIP_BOT_KEY='%s'\n" "$W2" "$W2" > "$CONF_DIR/strip.env"; ( strip_ctx; dr_strip_env )
[ "$(sed -n "s/^STRIP_WEB_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env")" != "$(sed -n "s/^STRIP_BOT_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env")" ]; t $(( $? == 0 )) "gleiche Schlüssel für beide Verbraucher → Bot-Schlüssel neu"
B=$(sed -n "s/^STRIP_BOT_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env"); W=$(sed -n "s/^STRIP_WEB_KEY='\(.*\)'$/\1/p" "$CONF_DIR/strip.env")

# ---- Bilder im Darkroom (Wegwerf-Ordner; „darkroom“ = aktueller Benutzer)
M=$DR_DIR/storage/app/public/m/a
printf '\xff\xd8\xff\xe0JFIFtest-jpeg' > "$M/gut.jpg"; printf '\x89PNG\r\n\x1a\nPNGDATA' > "$M/gut.png"; printf 'RIFF1234WEBPVP8 ' > "$M/gut.webp"
printf 'kein Bild' > "$M/falsch.jpg"
ln -s /etc/passwd "$M/link.jpg"
mkdir -p "$T/aussen"; printf '\xff\xd8\xff\xe0aussen' > "$T/aussen/x.jpg"; ln -s "$T/aussen" "$DR_DIR/storage/app/public/m/b"
printf '\xff\xd8\xff\xe0hart' > "$M/hart.jpg"; ln "$M/hart.jpg" "$T/hart2.jpg"
printf '\xff\xd8\xff\xe0' > "$M/gross.jpg"; head -c 16000000 /dev/zero >> "$M/gross.jpg"
med() { printf '{"mid":%s,"path":"%s","mime":"%s","w":100,"h":80,"alt":"%s"}' "$1" "$2" "$3" "${4:-}"; }
GNSTRIP=$(printf '{"ok":true,"posts":[%s,%s,%s,%s]}' \
  "{\"sid\":101,\"sub\":\"5\",\"user\":\"anna\",\"name\":\"Anna\",\"caption\":\"Hallo\\u0007 Welt\",\"at\":1700000300,\"email\":\"a@x\",\"ip\":\"1.2.3.4\",\"media\":[$(med 1 public/m/a/gut.jpg image/jpeg 'Alt'),$(med 2 public/m/a/gut.png image/png),$(med 3 public/m/a/falsch.jpg image/jpeg),$(med 4 public/m/a/link.jpg image/jpeg),$(med 5 public/m/b/x.jpg image/jpeg)]}" \
  "{\"sid\":102,\"sub\":\"7\",\"user\":\"bea\",\"name\":\"Bea\",\"caption\":\"\",\"at\":1700000200,\"media\":[$(med 6 public/m/a/gut.webp image/webp),$(med 7 'public/m/a/../../../../../../etc/passwd' image/jpeg),$(med 8 /etc/passwd image/jpeg),$(med 9 public/m/a/hart.jpg image/jpeg),$(med 10 public/m/a/gross.jpg image/jpeg),$(med 11 public/m/a/gut.png image/gif)]}" \
  "{\"sid\":103,\"sub\":\"7\",\"user\":\"bea\",\"name\":\"Bea\",\"caption\":\"nur kaputt\",\"at\":1700000100,\"media\":[$(med 12 public/m/a/link.jpg image/jpeg)]}" \
  "{\"sid\":104,\"sub\":\"abc\",\"user\":\"x\",\"at\":1,\"media\":[$(med 13 public/m/a/gut.jpg image/jpeg)]}")
( strip_ctx; dr_strip_export ); IX=$DR_STRIP_DIR/index.json
python3 -I - "$IX" <<'PY'; t $(( $? == 0 )) "Index: nur gültige Bilder (Signatur, keine Symlinks/Ordner-Links, kein ../, nur public/, ein Link, ≤ 15 MB), Beitrag ohne Bild fällt weg"
import json,sys
d=json.load(open(sys.argv[1]))
assert d["v"]==1 and isinstance(d["t"],int) and d["aus"]==""
p=d["posts"]; assert [x["user"] for x in p]==["anna","bea"], p
assert [m["mime"] for m in p[0]["media"]]==["image/jpeg","image/png"], p[0]
assert [m["mime"] for m in p[1]["media"]]==["image/webp"], p[1]
assert p[0]["caption"]=="Hallo Welt" and p[0]["media"][0]["alt"]=="Alt"
for x in p: assert set(x)=={"id","sub","user","name","caption","at","media"}
PY
! grep -qE 'public/m|"sid"|"mid"|a@x|1\.2\.3\.4|email|"ip"|darkroom|gut\.|"10[1-4]"|:10[1-4][,}]' "$IX"; t $(( $? == 0 )) "Index ohne Darkroom-Pfade/-IDs, ohne E-Mail/IP"
[ "$(stat -c %a "$IX")" = 640 ] && [ "$(stat -c %a "$DR_STRIP_DIR")" = 750 ] && [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 3 ] && ! ls "$DR_STRIP_DIR/m" | grep -qvE '^[0-9a-f]{32}\.(jpg|png|webp)$'
t $(( $? == 0 )) "3 Bilder kopiert, undurchsichtige Namen, Index 0640, Ordner 0750"
for f in "$DR_STRIP_DIR"/m/*; do [ "$(stat -c %a "$f")" = 640 ] || t 0 "Bild nicht 0640: $f"; done; t 1 "Bilder 0640 (root + Webseite)"
cmp -s "$M/gut.jpg" "$DR_STRIP_DIR/m/$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["posts"][0]["media"][0]["f"])' "$IX")"; t $(( $? == 0 )) "Inhalt unverändert kopiert"
[ "$(stat -c %a "$DR_HOMEDIR/strip-salt")" = 600 ]; t $(( $? == 0 )) "Salz für die Namen: 0600 root"
[ "$(cat "$T/boot-in")" = 5,7 ] && [ -z "$(tr -d "\n" < "$T/boot-env")" ] && ! grep -q 'GN_SUBS\|5,7' "$ARGV" && grep -q 'strip-liste' "$ARGV" && ! grep -qF -e "$W" -e "$B" "$ARGV" "$OUT"
t $(( $? == 0 )) "Darkroom-Abfrage nur für die Konten der Liste – über stdin (wer freigegeben hat, nie in argv); Schlüssel nie in argv"
ID1=$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["posts"][0]["id"])' "$IX")
( strip_ctx; dr_strip_export ); ID2=$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["posts"][0]["id"])' "$IX")
[ "$ID1" = "$ID2" ] && [[ "$ID1" =~ ^[0-9a-f]{24}$ ]]; t $(( $? == 0 )) "Beitrags-ID stabil und undurchsichtig"

# gelöschter Beitrag / zurückgenommene Freigabe → beim nächsten Export weg (samt Bildern)
GNSTRIP=$(printf '{"ok":true,"posts":[%s]}' "{\"sid\":102,\"sub\":\"7\",\"user\":\"bea\",\"name\":\"Bea\",\"caption\":\"\",\"at\":1700000200,\"media\":[$(med 6 public/m/a/gut.webp image/webp)]}")
( strip_ctx; dr_strip_export )
[ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 1 ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert [p["user"] for p in d["posts"]]==["bea"]' "$IX"; t $(( $? == 0 )) "entfernter Beitrag: aus dem Index, Bilder gelöscht"

# ---- fail closed
leer() { python3 -I -c 'import json,os,sys; d=json.load(open(sys.argv[1])); assert d["posts"]==[] and d["aus"]==sys.argv[3], d; assert os.listdir(sys.argv[2])==[]' "$IX" "$DR_STRIP_DIR/m" "$1"; }
LISTE='{"v":1,"ok":true,"on":false,"subs":[]}'; ( strip_ctx; dr_strip_export ); leer aus; t $(( $? == 0 )) "GhostStrip aus / Not-Aus der Webseite (Liste on=false) → leer, Bilder weg"
LISTE='{"v":1,"ok":true,"on":true,"subs":["5"]}'; ( strip_ctx; dr_strip_export ); [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 0 ] || true
GNSTRIP=$(printf '{"ok":true,"posts":[%s]}' "{\"sid\":101,\"sub\":\"5\",\"user\":\"anna\",\"name\":\"\",\"caption\":\"\",\"at\":1700000300,\"media\":[$(med 1 public/m/a/gut.jpg image/jpeg)]}")
( strip_ctx; dr_strip_export ); [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 1 ]; t $(( $? == 0 )) "wieder an → Export"
GNSTRIP0=$GNSTRIP; GNSTRIP=$(printf '{"ok":true,"posts":[%s,%s]}' "{\"sid\":101,\"sub\":\"5\",\"user\":\"anna\",\"name\":\"\",\"caption\":\"\",\"at\":1700000300,\"media\":[$(med 1 public/m/a/gut.jpg image/jpeg)]}" \
  "{\"sid\":102,\"sub\":\"7\",\"user\":\"bea\",\"name\":\"\",\"caption\":\"\",\"at\":1700000200,\"media\":[$(med 6 public/m/a/gut.webp image/webp)]}")
( strip_ctx; dr_strip_export ); python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert [p["sub"] for p in d["posts"]]==["5"], d' "$IX" && [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 1 ]
t $(( $? == 0 )) "Antwort des Darkrooms mit Konto außerhalb der Liste der Webseite → verworfen (Darkroom gilt als nicht vertrauenswürdig)"; GNSTRIP=$GNSTRIP0
LISTE='{"v":1,"ok":true,"on":true,"subs":["5x"]}'; ( strip_ctx; dr_strip_export ); leer liste; t $(( $? == 0 )) "ungültige Liste → leer"
LISTE='{"v":1,"ok":true,"on":true,"subs":["5"]}'; LISTE_FAIL=1; ( strip_ctx; dr_strip_export ); leer liste; t $(( $? == 0 )) "Webseite nicht lesbar → leer"; LISTE_FAIL=0
LISTE='{"v":1,"ok":true,"on":true,"subs":[]}'; ( strip_ctx; dr_strip_export ); leer leer; t $(( $? == 0 )) "niemand mit Freigabe → leer"
LISTE='{"v":1,"ok":true,"on":true,"subs":["5"]}'
GNSTRIP='{"ok":false,"fehlt":"statuses.scope"}'; ( strip_ctx; dr_strip_export ); leer fehler; t $(( $? == 0 )) "Darkroom-Abfrage ohne Pflicht-Spalte (ok=false) → leer"
GNSTRIP='kaputt'; ( strip_ctx; dr_strip_export ); leer fehler; t $(( $? == 0 )) "kaputte Antwort → leer"
GNSTRIP=$(printf '{"ok":true,"posts":[%s]}' "{\"sid\":101,\"sub\":\"5\",\"user\":\"anna\",\"name\":\"\",\"caption\":\"\",\"at\":1700000300,\"media\":[$(med 1 public/m/a/gut.jpg image/jpeg)]}")
( strip_ctx; dr_strip_export ); : > "$DR_HOMEDIR/panik-down"; : > "$ARGV"
( strip_ctx; dr_strip_export ); leer panik; t $(( $? == 0 )) "Not-Aus-Marke der Wache → sofort leer, Bilder weg"
! grep -q 'php_boot\|strip-liste' "$ARGV"; t $(( $? == 0 )) "bei Not-Aus keine Abfrage an Webseite/Darkroom"
rm -f "$DR_HOMEDIR/panik-down"
WANT=""; ( strip_ctx; dr_strip_export ); leer webseite; t $(( $? == 0 )) "ohne Webseite auf dem Server → leer"; WANT="web"
mv "$CONF_DIR/strip.env" "$T/strip.env.bak"; ( strip_ctx; dr_strip_export ); leer schluessel; t $(( $? == 0 )) "ohne Schlüssel → leer"; mv "$T/strip.env.bak" "$CONF_DIR/strip.env"

# ---- Takt in der Wache
( strip_ctx; dr_strip_export ); touch -d '-30 seconds' "$IX"; : > "$ARGV"
( strip_ctx; dr_strip_wache ); ! grep -q php_boot "$ARGV"; t $(( $? == 0 )) "Wache: frischer Index (< $DR_STRIP_EVERY s) → kein neuer Export"
touch -d '-200 seconds' "$IX"; ( strip_ctx; dr_strip_wache ); grep -q php_boot "$ARGV"; t $(( $? == 0 )) "Wache: alter Index → Export"
: > "$DR_HOMEDIR/panik-down"; touch "$IX"; ( strip_ctx; dr_strip_wache ); leer panik; t $(( $? == 0 )) "Wache: Not-Aus → sofort leer (ohne Takt)"; rm -f "$DR_HOMEDIR/panik-down"
grep -q 'pxf_wache() { dr__pxf_wache "$@"; dr_reg_wache; dr_strip_wache; }' "$T/dr-block.sh"; t $(( $? == 0 )) "Export hängt an der Not-Aus-Wache (jede Minute)"
grep -q 'dr_tor_env; dr_strip_env; }' "$T/dr-block.sh"; t $(( $? == 0 )) "install/update legen die Schlüssel an"
[ -d "$DR_STRIP_DIR" ] && grep -q 'rm -f "$DR_TOR_ENV" "$DR_STRIP_ENV" "$DR_STRIP_BOT_ENV"; rm -rf "${DR_STRIP_DIR:?}"' <(grep -A6 "^dr_remove()" "$T/dr-block.sh"); t $(( $? == 0 )) "remove: Schlüssel + Export (Kopien) weg"

# ---- Status ohne Geheimnisse
( strip_ctx; dr_strip_cmd status ) > "$T/st" 2>&1; grep -q 'GhostStrip:' "$T/st" && grep -q 'Index:' "$T/st" && ! grep -qF -e "$W" -e "$B" "$T/st"; t $(( $? == 0 )) "strip status: Stand ohne Schlüssel"

# ---- Bot-Einheit: zweite Schlüssel-Datei (optional, „-“)
eval "$(root_func write_unit)"
UD=$T/units; mkdir -p "$UD"; HAS_SYSTEMD=1
( unit_dir() { :; }; write_unit_dir=$UD; f() { sed "s#/etc/systemd/system#$UD#g" <(declare -f write_unit) > "$T/wu.sh"; . "$T/wu.sh"; write_unit ghostnode-bot "Bot" /opt/bot bot.js /etc/ghostnode/bot.env gn-bot /opt/bot/data /etc/ghostnode/socialapi-bot.env /etc/ghostnode/strip-bot.env; }; f )
grep -qx 'EnvironmentFile=-/etc/ghostnode/strip-bot.env' "$UD/ghostnode-bot.service" && grep -qx 'EnvironmentFile=-/etc/ghostnode/socialapi-bot.env' "$UD/ghostnode-bot.service"; t $(( $? == 0 )) "Bot-Einheit liest strip-bot.env (optional)"
grep -q '"$CONF_DIR/socialapi-bot.env" "$CONF_DIR/strip-bot.env"' "$HERE/../../server/module/10-bot.sh"; t $(( $? == 0 )) "gn-bot übergibt strip-bot.env"
# (Erwähnungen von „darkroom/ghoststrip“ in der Sperrliste der GhostSocial-API sind gewollt – geprüft wird, dass sie den Strip-Weg nie benutzt)
! grep -rqiE 'stripapi|strip\.php|ghostnode-strip|STRIP_(WEB|BOT)_KEY|GN_STRIP|strip_optin|strip\.env' "$HERE/../../server/socialapi/app.js" "$HERE/../../server/socialapi/lib"; t $(( $? == 0 )) "GhostStrip ist kein Teil der GhostSocial-API (server/socialapi)"

# ---- Meldungen aus dem Darkroom, Listen der Webseite, aufbewahrte Kopien, Handlungen an der Quelle
LISTE='{"v":1,"ok":true,"on":true,"subs":["5","7"]}'
L() { printf '{"v":1,"ok":true,"halten":[%s],"nie":[%s],"quelle":[%s],"loeschen":[%s],"beweis":[%s]}' "${1:-}" "${2:-}" "${3:-}" "${4:-}" "${5:-}"; }
P1="{\"sid\":101,\"sub\":\"5\",\"user\":\"anna\",\"name\":\"\",\"caption\":\"Fall\",\"at\":1700000300,\"media\":[$(med 1 public/m/a/gut.jpg image/jpeg)]}"
P2="{\"sid\":102,\"sub\":\"7\",\"user\":\"bea\",\"name\":\"\",\"caption\":\"\",\"at\":1700000200,\"media\":[$(med 6 public/m/a/gut.webp image/webp)]}"
HALTEN=$(L); DR_STRIP_BEWEIS=$T/beweise; rm -rf "$DR_STRIP_DIR/h"
GNSTRIP=$(printf '{"ok":true,"posts":[%s,%s],"reports":[{"rid":9,"sid":101,"type":"underage","reporter":"7"},{"rid":10,"sid":999,"type":"underage","reporter":"7"},{"rid":11,"sid":102,"type":"spam","reporter":"x"}]}' "$P1" "$P2")
( strip_ctx; dr_strip_export ); H1=$(python3 -I -c 'import json,sys; print([p for p in json.load(open(sys.argv[1]))["posts"] if p["sub"]=="5"][0]["id"])' "$IX"); Q="\"$H1\""
python3 -I -c 'import hashlib,json,sys; d=json.load(open(sys.argv[1])); assert d["reports"]==[{"rid":9,"id":sys.argv[2],"sub":"5","type":"underage","reporter":"7","gone":False}], d; f=d["files"][sys.argv[2]]; assert f==[{"sha256":hashlib.sha256(open(sys.argv[3],"rb").read()).hexdigest(),"type":"image/jpeg","size":f[0]["size"]}], f; assert d["gone"]==[]' "$T/meldungen" "$H1" "$M/gut.jpg"
t $(( $? == 0 )) "Meldungen an die Webseite: nur zu exportierten Beiträgen, undurchsichtige Nummern, vier Gründe, bei „minderjährig“ Prüfsumme statt Bild"
[ "$(stat -c %a "$DR_HOMEDIR/strip-listen")" = 600 ] && [ "$(stat -c %a "$DR_HOMEDIR/strip-ids")" = 600 ]; t $(( $? == 0 )) "Listen und Zuordnung der Nummern: nur root (0600)"
[ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 0 ]; t $(( $? == 0 )) "solange der Beitrag da ist, keine zweite Kopie"
HALTEN=$(L "$Q"); GNSTRIP=$(printf '{"ok":true,"posts":[%s],"reports":[]}' "$P2"); ( strip_ctx; dr_strip_export )
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert [p["sub"] for p in d["posts"]]==["7"]; h=json.load(open(sys.argv[2])); assert [p["id"] for p in h["posts"]]==[sys.argv[3]] and h["posts"][0]["caption"]=="Fall" and isinstance(h["posts"][0]["since"],int)' "$IX" "$DR_STRIP_DIR/h/index.json" "$H1" \
  && [ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 1 ] && [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 1 ] && [ "$(stat -c %a "$DR_STRIP_DIR/h/index.json")" = 640 ] && [ "$(stat -c %a "$DR_STRIP_DIR/h")" = 750 ]
t $(( $? == 0 )) "selbst gelöschter gemeldeter Beitrag: vorhandene Kopie wandert nach h/ (nicht mehr im Index, Rechte 0750/0640)"
: > "$DR_HOMEDIR/panik-down"; ( strip_ctx; dr_strip_export ); leer panik && [ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 1 ]; t $(( $? == 0 )) "Not-Aus: alles weg, die aufbewahrte Kopie bleibt"; rm -f "$DR_HOMEDIR/panik-down"
HALTEN_FAIL=1; ( strip_ctx; dr_strip_export ); HALTEN_FAIL=0; [ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 1 ]; t $(( $? == 0 )) "Webseite nimmt Meldungen nicht an → letzte Listen gelten, nichts Aufbewahrtes geht verloren"
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["posts"][0]["since"]-=91*86400; open(p,"w").write(json.dumps(d))' "$DR_STRIP_DIR/h/index.json"
: > "$ARGV"; ( strip_ctx; dr_strip_py putzen "$DR_STRIP_DIR" "${APP_USER:-}" ); [ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 0 ] && ! grep -q 'php_boot' "$ARGV"; t $(( $? == 0 )) "Räumen ohne Export: nach 90 Tagen weg"
# „minderjährig“ (nie): vorhandene Kopie sofort weg, keine neue
HALTEN=$(L "$Q"); GNSTRIP=$(printf '{"ok":true,"posts":[%s],"reports":[]}' "$P1"); ( strip_ctx; dr_strip_export ); GNSTRIP=$(printf '{"ok":true,"posts":[%s],"reports":[]}' "$P2"); ( strip_ctx; dr_strip_export )
[ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 1 ]; t $(( $? == 0 )) "(Ausgangslage: Kopie in h/)"
HALTEN=$(L "" "$Q"); ( strip_ctx; dr_strip_export )
[ "$(ls "$DR_STRIP_DIR/h/m" | wc -l)" = 0 ] && python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["posts"]==[]' "$DR_STRIP_DIR/h/index.json"; t $(( $? == 0 )) "„minderjährig“: aufbewahrte Kopie sofort gelöscht"
GNSTRIP=$(printf '{"ok":true,"posts":[%s,%s],"reports":[]}' "$P1" "$P2"); ( strip_ctx; dr_strip_export )
[ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 1 ] && ! ls "$DR_STRIP_DIR/m" | grep -q jpg && python3 -I -c 'import json,sys; assert [p["sub"] for p in json.load(open(sys.argv[1]))["posts"]]==["7"]' "$IX"; t $(( $? == 0 )) "„minderjährig“: nie (wieder) eine Kopie, auch wenn das Darkroom den Beitrag noch liefert"
# an der Quelle verbergen und wieder herstellen
rm -f "$T"/auftrag*; HALTEN=$(L "$Q" "" "$Q"); ACT='{"ok":true,"archived":{"101":"public"},"restored":[],"deleted":[],"paths":[]}'; ( strip_ctx; dr_strip_export )
python3 -I -c 'import json,sys; a=json.load(open(sys.argv[1])); assert a=={"archive":[101],"restore":[],"paths":[],"delete":[]}, a; g=json.load(open(sys.argv[2])); assert g=={sys.argv[3]:{"sid":101,"scope":"public"}}, g' "$T/auftrag.0" "$DR_HOMEDIR/strip-gesperrt" "$H1"; t $(( $? == 0 )) "ausgeblendet → im Darkroom archivieren, Stand gemerkt"
rm -f "$T"/auftrag*; HALTEN=$(L); ACT='{"ok":true,"archived":[],"restored":[101],"deleted":[],"paths":[]}'; ( strip_ctx; dr_strip_export )
python3 -I -c 'import json,sys; a=json.load(open(sys.argv[1])); assert a["restore"]==[{"sid":101,"scope":"public"}] and a["archive"]==[], a; assert json.load(open(sys.argv[2]))=={}' "$T/auftrag.0" "$DR_HOMEDIR/strip-gesperrt"; t $(( $? == 0 )) "„wieder zeigen“ → im Darkroom wieder herstellen"
# endgültig löschen (Frist) → Rückmeldung an die Webseite
rm -f "$T"/auftrag* "$T/meldungen.alle"; HALTEN=$(L "" "$Q" "$Q" "$Q"); ACT='{"ok":true,"archived":[],"restored":[],"deleted":[101],"paths":[]}'; HALTEN_FAIL=1; ( strip_ctx; dr_strip_export ); HALTEN_FAIL=0
printf '%s\n' "$HALTEN" > "$T/liste.json"; python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); json.dump({k:d[k] for k in ("halten","nie","quelle","loeschen","beweis")},open(sys.argv[2],"w"))' "$T/liste.json" "$DR_HOMEDIR/strip-listen"
rm -f "$T"/auftrag*; HALTEN_FAIL=1; ( strip_ctx; dr_strip_export ); HALTEN_FAIL=0
python3 -I -c 'import json,sys; a=json.load(open(sys.argv[1])); assert a["delete"]==[101] and a["archive"]==[], a; assert json.load(open(sys.argv[2]))["gone"]==[sys.argv[3]]' "$T/auftrag.0" "$DR_HOMEDIR/strip-erledigt" "$H1"; t $(( $? == 0 )) "Frist um → im Darkroom löschen"
grep -q "$H1" "$DR_HOMEDIR/strip-erledigt"; t $(( $? == 0 )) "nicht angekommen → Rückmeldung bleibt liegen"
rm -f "$T/meldungen.alle"; HALTEN=$(L "" "$Q" "$Q"); ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"paths":[]}'; ( strip_ctx; dr_strip_export ); grep -q "\"gone\": \[\"$H1\"\]" "$T/meldungen.alle" && ! grep -q "$H1" "$DR_HOMEDIR/strip-erledigt"; t $(( $? == 0 )) "nächster Lauf meldet „gelöscht“, danach vergessen"
# N8: die Person hebt das Verbergen selbst auf → erneut verbergen und gleich melden
rm -f "$T/meldungen.alle" "$DR_HOMEDIR/strip-gesperrt"; HALTEN=$(L "" "" "$Q"); ACT='{"ok":true,"archived":{"101":"public"},"restored":[],"deleted":[],"paths":[]}'; ( strip_ctx; dr_strip_export ); ( strip_ctx; dr_strip_export )
grep -q "\"reopened\": \[\"$H1\"\]" "$T/meldungen.alle"; t $(( $? == 0 )) "Verbergen in GhostStrip aufgehoben → erneut verborgen und im selben Lauf gemeldet"
ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"paths":[]}'; rm -f "$T/meldungen.alle"; ( strip_ctx; dr_strip_export )
! grep -q "\"reopened\": \[\"$H1\"\]" "$T/meldungen.alle"; t $(( $? == 0 )) "bleibt es verborgen, wird nichts mehr gemeldet"
rm -f "$DR_HOMEDIR/strip-gesperrt"
# Behörde verständigt: erst nur für root ablegen, dann im Darkroom löschen
rm -f "$T"/auftrag*; HALTEN=$(L "" "$Q" "$Q" "" "$Q"); ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"paths":{"101":[{"path":"public/m/a/gut.jpg","mime":"image/jpeg"}]}}'; ACT2='{"ok":true,"archived":[],"restored":[],"deleted":[101],"paths":[]}'
( strip_ctx; dr_strip_export ); ACT2=''
python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["paths"]==[101]; assert json.load(open(sys.argv[2]))=={"delete":[101]}' "$T/auftrag.0" "$T/auftrag.1" \
  && [ "$(stat -c %a "$DR_STRIP_BEWEIS")" = 700 ] && [ "$(stat -c %a "$DR_STRIP_BEWEIS/$H1")" = 700 ] && [ "$(stat -c %a "$DR_STRIP_BEWEIS/$H1"/0-*)" = 600 ] && cmp -s "$M/gut.jpg" "$DR_STRIP_BEWEIS/$H1"/0-*
t $(( $? == 0 )) "Behörde verständigt: Original nur für root (0700/0600), erst danach im Darkroom gelöscht"
grep -q "\"sealed\": \[\"$H1\"\]" "$T/meldungen"; t $(( $? == 0 )) "… und erst dann „versiegelt“ gemeldet"
F() { printf '{"v":1,"ok":true,"halten":[],"nie":[],"quelle":[],"loeschen":[],"beweis":[],"freigegeben":[%s]}' "$1"; }
ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"failed":[101],"paths":[]}'; rm -f "$T/meldungen.alle"; HALTEN=$(F "$Q"); ( strip_ctx; dr_strip_export )
! grep -q "\"geloescht\": \[\"$H1\"\]" "$T/meldungen.alle"; t $(( $? == 0 )) "W1: Darkroom meldet nicht „gelöscht“ → nichts bestätigen"
U=ffffffffffffffffffffffff; rm -f "$T/meldungen.alle"; HALTEN=$(F "\"$U\""); ( strip_ctx; dr_strip_export ); ( strip_ctx; dr_strip_export )
grep -q "\"unbekannt\": \[\"$U\"\]" "$T/meldungen.alle" && ! grep -q "\"geloescht\": \[\"$U\"\]" "$T/meldungen.alle"; t $(( $? == 0 )) "W1: unbekannte Nummer → „nicht auffindbar“, nie „gelöscht“"
ACT='{"ok":true,"archived":[],"restored":[],"deleted":[101],"failed":[],"paths":[]}'; rm -f "$T/meldungen.alle"; HALTEN=$(F "$Q"); ( strip_ctx; dr_strip_export ); ( strip_ctx; dr_strip_export )
[ ! -e "$DR_STRIP_BEWEIS/$H1" ] && grep -q "\"geloescht\": \[\"$H1\"\]" "$T/meldungen.alle"; t $(( $? == 0 )) "Löschung freigegeben → Ablage für root gelöscht, erst dann „gelöscht“ bestätigt"
mkdir -p "$DR_STRIP_BEWEIS/$H1"; printf x > "$DR_STRIP_BEWEIS/$H1/0-x"; chmod 500 "$DR_STRIP_BEWEIS"
rm -f "$T/meldungen.alle"; ( strip_ctx; dr_strip_export )
if [ "$(command id -u)" != 0 ]; then ! grep -q "\"geloescht\": \[\"$H1\"\]" "$T/meldungen.alle"; t $(( $? == 0 )) "nicht löschbar → nicht bestätigt"; fi
chmod 700 "$DR_STRIP_BEWEIS"; rm -rf "$DR_STRIP_BEWEIS/$H1"; mkdir -p "$DR_STRIP_BEWEIS/$H1"; printf x > "$DR_STRIP_BEWEIS/$H1/0-x"
# Ablage nicht lesbar (hier: statt des Ordners eine Datei): nichts über sie behaupten
( strip_ctx; printf '{}' | DR_STRIP_BEWEIS=$M/gut.jpg; printf '{"reports":[],"files":{}}' | dr_strip_py stand "$DR_STRIP_DIR" "${APP_USER:-}" "$M/gut.jpg" 1 ) > "$T/stand.json"
grep -q '"gone"' "$T/stand.json" && ! grep -q '"sealed"' "$T/stand.json" && grep -q '"geloescht": \[\]' "$T/stand.json"; t $(( $? == 0 )) "Lesefehler der Ablage: „sealed“ fehlt ganz, nichts wird als gelöscht bestätigt"
( strip_ctx; printf '{"reports":[],"files":{}}' | dr_strip_py stand "$DR_STRIP_DIR" "${APP_USER:-}" "$T/gibtsnicht" 0 ) | grep -q '"sealed": \[\]'; t $(( $? == 0 )) "keine Ablage vorhanden: leere Liste"
# M3: das Original ist im Darkroom schon weg (z. B. selbst gelöscht) – keine Ablage möglich, das wird gemeldet
rm -rf "$DR_STRIP_BEWEIS/$H1"; rm -f "$T/meldungen.alle"; HALTEN=$(L "" "$Q" "$Q" "" "$Q"); ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"failed":[],"paths":[],"absent":[101]}'; ( strip_ctx; dr_strip_export )
grep "\"gone\": \[\"$H1\"\]" "$T/meldungen.alle" | grep -q '"sealed": \[\]'; t $(( $? == 0 )) "Original schon weg, keine Ablage → „gone“ ohne „sealed“ an die Webseite"
rm -f "$T"/auftrag*; ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"paths":{"101":[{"path":"public/m/a/link.jpg","mime":"image/jpeg"}]}}'; ( strip_ctx; dr_strip_export )
[ ! -e "$T/auftrag.1" ]; t $(( $? == 0 )) "Ablage nicht vollständig → nichts im Darkroom löschen"
ACT='{"ok":true,"archived":[],"restored":[],"deleted":[],"paths":[]}'; HALTEN=$(L); rm -f "$DR_HOMEDIR/strip-gesperrt" "$DR_HOMEDIR/strip-erledigt"
# Not-Aus-Leeren darf nie am Aufbewahren hängen
voll() { HALTEN=$(L); GNSTRIP=$(printf '{"ok":true,"posts":[%s,%s],"reports":[]}' "$P1" "$P2"); ( strip_ctx; dr_strip_export ); [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 2 ]; }
notaus() { : > "$DR_HOMEDIR/panik-down"; ( strip_ctx; dr_strip_export ); local r=$?; rm -f "$DR_HOMEDIR/panik-down"; return $r; }
voll; python3 -I -c 'import json,sys; x=["%024x"%i for i in range(200000)]; json.dump({"halten":x,"nie":[],"quelle":[],"loeschen":[],"beweis":[]},open(sys.argv[1],"w"))' "$DR_HOMEDIR/strip-listen"
notaus; [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 0 ] && python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["posts"]==[]' "$IX"; t $(( $? == 0 )) "200 000 Einträge in der Liste: Not-Aus leert trotzdem"
voll; printf '{kaputt' > "$IX"; printf '{kaputt' > "$DR_HOMEDIR/strip-listen"; notaus; [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 0 ] && python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["posts"]==[]' "$IX"; t $(( $? == 0 )) "kaputter Index und kaputte Listen: Not-Aus leert"
voll; rm -rf "$DR_STRIP_DIR/h"; printf 'kein Ordner' > "$DR_STRIP_DIR/h"; notaus; [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 0 ]; t $(( $? == 0 )) "Aufbewahren nicht schreibbar: Bilder sind trotzdem weg"; rm -f "$DR_STRIP_DIR/h"
voll; rm -f "$IX.tmp"; mkdir "$IX.tmp"; notaus; [ "$(ls "$DR_STRIP_DIR/m" | wc -l)" = 0 ] && [ ! -f "$IX" ]; t $(( $? == 0 )) "Index nicht schreibbar: alter Index und Bilder weg"; rmdir "$IX.tmp"
voll; printf '{kaputt' > "$DR_HOMEDIR/strip-listen"; HALTEN_FAIL=1; ( strip_ctx; dr_strip_export ); HALTEN_FAIL=0; leer fehler; t $(( $? == 0 )) "Listen kaputt und Webseite weg: gar nichts exportieren (sonst gälte „nie“ nicht)"
rm -f "$DR_HOMEDIR/strip-listen"; HALTEN=$(L)
# kein Konto gibt frei / Ansicht: das Protokoll wird trotzdem gelesen und weitergegeben
( strip_ctx; dr_strip_export ); LISTE_ALT=$LISTE; LISTE='{"v":1,"ok":true,"on":true,"subs":[],"ansicht":true}'; rm -f "$T/meldungen.alle"
GNSTRIP='{"ok":true,"posts":[],"reports":[{"rid":40,"sid":555,"type":"underage","reporter":"","sub":"","gone":true}]}'; HALTEN=$(L); ( strip_ctx; dr_strip_export )
grep -q '"rid": 40, "id": "[0-9a-f]\{24\}", "sub": "0", "type": "underage"' "$T/meldungen.alle" && [ "$(cat "$DR_HOMEDIR/strip-ansicht")" = 1 ]; t $(( $? == 0 )) "W3: leere Freigabe-Liste → Protokoll trotzdem, ohne Konto als 0"
LISTE=$LISTE_ALT
# Anstoß von der Webseite
( strip_ctx; dr_strip_export ); mkdir -p "$WEB_DIR/data"; touch -d '-30 seconds' "$IX"; rm -f "$WEB_DIR/data/strip-jetzt"; : > "$ARGV"; ( strip_ctx; dr_strip_wache ); ! grep -q php_boot "$ARGV" && touch "$WEB_DIR/data/strip-jetzt" && ( strip_ctx; dr_strip_wache ) && grep -q php_boot "$ARGV"; t $(( $? == 0 )) "Webseite stößt an → nächste Wache exportiert sofort"

# ---- Backup: weder der private Schlüssel noch versiegelte Originale im Archiv (dieselben Ausschlüsse wie im Backup-Programm)
BK=$HERE/../../server/libexec/ghostnode-backup.sh
mkdir -p "$T/b/etc/ghostnode" "$T/b/web/data/community"; : > "$T/b/etc/ghostnode/beweis.key"; : > "$T/b/etc/ghostnode/beweis.pub"; : > "$T/b/web/data/community/beweis-7.sealed"; : > "$T/b/web/data/community/bleibt.bin"
read -ra EX1 <<<"$(grep -o "\-\-exclude=etc/ghostnode/[a-z./]*" "$BK" | tr '\n' ' ')"; tar -czf "$T/b/e.tgz" "${EX1[@]}" -C "$T/b" etc/ghostnode
grep -q -- "--exclude='beweis-\*\.sealed'" "$BK" && tar -czf "$T/b/w.tgz" --exclude='beweis-*.sealed' -C "$T/b/web" data && tar -tzf "$T/b/e.tgz" > "$T/b/e" && tar -tzf "$T/b/w.tgz" > "$T/b/w" && ! grep -q 'beweis\.key' "$T/b/e" && grep -q 'beweis\.pub' "$T/b/e" && ! grep -q sealed "$T/b/w" && grep -q bleibt "$T/b/w"
t $(( $? == 0 )) "Backup ohne privaten Schlüssel und ohne versiegelte Originale (Rest bleibt)"

# ---- Darkroom-Abfrage (PHP, Laravel-Attrappe über Arrays): Schema-Annahmen Pixelfed v0.15.2 (Review 2026-12-13) – nur öffentliche, lokale,
# nicht gelöschte Foto-Beiträge mit verarbeiteten Bildern von OIDC-Konten ohne Sperre/Löschung/Privat/Moderation
cat > "$T/stripstub.php" <<'PHP'
<?php
namespace Illuminate\Support\Facades {
    class GnOr { public array $alts = [];
        public function where($c, $v) { $this->alts[] = fn($r) => ($r[$c] ?? null) !== null && $r[$c] == $v; return $this; }
        public function orWhere($c, $v) { return $this->where($c, $v); }
        public function ok($r) { foreach ($this->alts as $a) if ($a($r)) return true; return false; } }
    class GnQ { public array $f = []; public array $ord = []; public ?int $lim = null;
        public function __construct(public string $t) {}
        public function where($c, $v = null, $w = null) { if ($c instanceof \Closure) { $o = new GnOr; $c($o); $this->f[] = fn($r) => $o->ok($r); return $this; }
            if ($v === '<') { $this->f[] = fn($r) => ($r[$c] ?? '') < $w; return $this; }
            $this->f[] = fn($r) => ($r[$c] ?? null) !== null && $r[$c] == $v; return $this; }
        public function whereNull($c) { $this->f[] = fn($r) => ($r[$c] ?? null) === null; return $this; }
        public function whereNotNull($c) { $this->f[] = fn($r) => ($r[$c] ?? null) !== null; return $this; }
        public function whereIn($c, array $v) { $this->f[] = fn($r) => in_array($r[$c] ?? null, $v, true); return $this; }
        public function orderBy($c) { $this->ord[] = [$c, 1]; return $this; }
        public function orderByDesc($c) { $this->ord[] = [$c, -1]; return $this; }
        public function limit($n) { $this->lim = $n; return $this; }
        public function get() { $rows = array_values(array_filter(DB::$data[$this->t] ?? [], function ($r) { foreach ($this->f as $f) if (!$f($r)) return false; return true; }));
            usort($rows, function ($a, $b) { foreach ($this->ord as [$c, $d]) { $x = ($a[$c] <=> $b[$c]) * $d; if ($x) return $x; } return 0; });
            return array_map(fn($r) => (object)$r, $this->lim === null ? $rows : array_slice($rows, 0, $this->lim)); }
        public function first() { return $this->get()[0] ?? null; }
        private function hits() { return array_keys(array_filter(DB::$data[$this->t] ?? [], function ($r) { foreach ($this->f as $f) if (!$f($r)) return false; return true; })); }
        public function insert(array $r) { DB::$data[$this->t][] = $r; return true; }
        public function update(array $v) { foreach ($this->hits() as $k) DB::$data[$this->t][$k] = $v + DB::$data[$this->t][$k]; return 1; }
        public function delete() { foreach ($this->hits() as $k) unset(DB::$data[$this->t][$k]); return 1; } }
    class DB { public static array $data = []; public static function table($t) { return new GnQ($t); } }
    class Schema { public static string $missing = '';
        public static function hasTable($t) { return isset(DB::$data[$t]); }
        public static function hasColumn($t, $c) { return "$t.$c" !== self::$missing && isset(DB::$data[$t][0]) && array_key_exists($c, DB::$data[$t][0]); } }
}
namespace {
    use Illuminate\Support\Facades\{DB, Schema};
    Schema::$missing = (string)getenv('GN_MISSING');
    $U = fn($id, $st = null, $del = null) => ['id' => $id, 'status' => $st, 'deleted_at' => $del];
    $P = fn($id, $uid, $name, $o = []) => $o + ['id' => $id, 'user_id' => $uid, 'username' => $name, 'name' => ucfirst($name), 'status' => null, 'domain' => null,
        'is_private' => false, 'unlisted' => false, 'deleted_at' => null];
    $S = fn($id, $pid, $o = []) => $o + ['id' => $id, 'profile_id' => $pid, 'caption' => 'B' . $id, 'visibility' => 'public', 'scope' => 'public', 'type' => 'photo', 'local' => true,
        'reblog_of_id' => null, 'in_reply_to_id' => null, 'deleted_at' => null, 'created_at' => '2026-12-01 10:00:' . sprintf('%02d', $id % 60)];
    $M = fn($id, $sid, $pid, $o = []) => $o + ['id' => $id, 'status_id' => $sid, 'profile_id' => $pid, 'media_path' => "public/m/_v2/x/$id.jpg", 'mime' => 'image/jpeg',
        'caption' => 'alt' . $id, 'order' => 1, 'remote_media' => false, 'processed_at' => '2026-12-01 10:01:00', 'deleted_at' => null];
    DB::$data = [
        'user_oidc_mappings' => [['oidc_id' => '5', 'user_id' => 12], ['oidc_id' => '6', 'user_id' => 13], ['oidc_id' => '7', 'user_id' => 14], ['oidc_id' => '8', 'user_id' => 15],
            ['oidc_id' => '9', 'user_id' => 16], ['oidc_id' => '10', 'user_id' => 17], ['oidc_id' => '11', 'user_id' => 18], ['oidc_id' => '12', 'user_id' => 19],
            ['oidc_id' => '13', 'user_id' => 20]],
        'users' => [$U(12), $U(13, 'deleted'), $U(14, null, '2026-12-01'), $U(15), $U(16), $U(17), $U(18), $U(19), $U(20, 'disabled'), $U(21)],
        'profiles' => [$P(100, 12, 'anna'), $P(101, 13, 'weg'), $P(102, 14, 'soft'), $P(103, 15, 'privat', ['is_private' => true]), $P(104, 16, 'versteckt', ['unlisted' => true]),
            $P(105, 17, 'mod'), $P(106, 18, 'fremd', ['domain' => 'example.org']), $P(107, 19, 'profilweg', ['deleted_at' => '2026-12-01']), $P(108, 20, 'aus'), $P(109, 21, 'ohneoidc')],
        'reports' => [['id' => 1, 'user_id' => 13, 'object_id' => 1, 'object_type' => 'App\\Status', 'type' => 'underage', 'admin_seen' => null],
            ['id' => 2, 'user_id' => 12, 'object_id' => 11, 'object_type' => 'App\\Status', 'type' => 'spam', 'admin_seen' => null],
            ['id' => 3, 'user_id' => 99, 'object_id' => 11, 'object_type' => 'App\\Models\\Status', 'type' => 'violence', 'admin_seen' => null],
            ['id' => 4, 'user_id' => 13, 'object_id' => 11, 'object_type' => 'App\\Status', 'type' => 'underage', 'admin_seen' => '2026-12-02'],
            ['id' => 5, 'user_id' => 13, 'object_id' => 2, 'object_type' => 'App\\Status', 'type' => 'underage', 'admin_seen' => null],
            ['id' => 6, 'user_id' => 13, 'object_id' => 1, 'object_type' => 'App\\Profile', 'type' => 'underage', 'admin_seen' => null]],
        'moderated_profiles' => [['profile_id' => 105, 'is_banned' => true, 'is_unlisted' => false], ['profile_id' => 100, 'is_banned' => false, 'is_unlisted' => false]],
        'statuses' => [$S(1, 100), $S(2, 100, ['scope' => 'unlisted']), $S(3, 100, ['visibility' => 'private', 'scope' => 'private']), $S(4, 100, ['deleted_at' => '2026-12-02']),
            $S(5, 100, ['in_reply_to_id' => 1]), $S(6, 100, ['reblog_of_id' => 1, 'type' => 'share']), $S(7, 100, ['type' => 'text']), $S(8, 100, ['local' => false]),
            $S(9, 100, ['scope' => 'archived', 'visibility' => 'draft']), $S(10, 100, ['visibility' => 'unlisted']), $S(11, 100, ['type' => 'photo:album']),
            $S(20, 101), $S(21, 102), $S(22, 103), $S(23, 104), $S(24, 105), $S(25, 106), $S(26, 107), $S(27, 108), $S(28, 109)],
        'media' => [$M(1, 1, 100), $M(2, 1, 100, ['processed_at' => null]), $M(3, 1, 100, ['remote_media' => true]), $M(4, 1, 999), $M(5, 1, 100, ['mime' => 'video/mp4']),
            $M(6, 1, 100, ['deleted_at' => '2026-12-02']), $M(7, 1, 100, ['order' => 0, 'mime' => 'image/png', 'media_path' => 'public/m/_v2/x/7.png']),
            $M(11, 11, 100, ['mime' => 'image/webp']), $M(12, 11, 100, ['order' => 2])],
    ];
    foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10] as $sid) DB::$data['media'][] = $M(500 + $sid, $sid, 100);
    foreach ([20, 21, 22, 23, 24, 25, 26, 27, 28] as $sid) DB::$data['media'][] = $M(500 + $sid, $sid, $sid + 81);
    if (getenv('GN_LOG')) {   // Meldeprotokoll: Beitrag 4 (gelöscht) und 99 (ganz weg), ein zu alter Eintrag, ein Konto ohne Freigabe
        $L = fn($rid, $sid, $pid, $at = null) => ['rid' => $rid, 'sid' => $sid, 'profile_id' => $pid, 'type' => 'underage', 'created_at' => $at ?? date('Y-m-d H:i:s')];
        DB::$data['gn_report_log'] = [$L(1, 1, 100), $L(20, 4, 100), $L(21, 99, 100), $L(22, 99, 100, '2000-01-01 00:00:00'), $L(23, 27, 108), $L(24, 99, 555), ['type' => 'violence'] + $L(25, 27, 108)];
    }
    eval(file_get_contents($argv[1]));
}
PHP
php -r 'preg_match("/\nDR_STRIP_PHP=\x27(.*?)\x27\n/s", file_get_contents($argv[1]), $m); file_put_contents($argv[2], $m[1]);' "$HERE/../../server/module/68-darkroom.sh" "$T/stripcode.php"
o=$(printf '5,6,7,8,9,10,11,12,13,14,x,5' | php "$T/stripstub.php" "$T/stripcode.php" 2>&1); r=$(sed -n 's/^GNSTRIP=//p' <<<"$o")
python3 -I -c '
import json,sys
d=json.loads(sys.argv[1]); assert d["ok"] is True, d
p=d["posts"]; assert [x["sid"] for x in p]==[11,1], [(x["sid"],x["user"]) for x in p]
assert {x["sub"] for x in p}=={"5"} and {x["user"] for x in p}=={"anna"}
assert [m["mid"] for m in p[1]["media"]]==[7,1], p[1]["media"]
assert [m["mid"] for m in p[0]["media"]]==[11,12] and p[0]["media"][0]["mime"]=="image/webp"
assert p[1]["media"][1]["path"]=="public/m/_v2/x/1.jpg" and p[1]["media"][1]["alt"]=="alt1" and p[1]["caption"]=="B1" and p[1]["name"]=="Anna"
assert [(x["rid"],x["sid"],x["type"],x["reporter"]) for x in d["reports"]]==[(3,11,"violence",""),(1,1,"underage","6")], d["reports"]
' "$r" 2>&1; t $(( $? == 0 )) "Abfrage: nur öffentlich (visibility+scope), Foto/Album, lokal, nicht gelöscht/Antwort/geteilt; Bilder verarbeitet, eigenes Profil, nicht entfernt/gelöscht; Konto ohne Sperre/Löschung/Privat/Moderation, nur über OIDC ($r)"
for col in statuses.deleted_at statuses.local profiles.unlisted profiles.deleted_at users.deleted_at media.processed_at media.deleted_at moderated_profiles.is_banned; do
    o=$(printf '5' | GN_MISSING=$col php "$T/stripstub.php" "$T/stripcode.php" 2>&1); grep -qx "GNSTRIP={\"ok\":false,\"fehlt\":\"$col\"}" <<<"$o" || t 0 "fehlende Spalte $col → ok=false"
done; t 1 "fail closed: fehlt eine Pflicht-Spalte (Löschmarke, lokal, Moderation, verarbeitet …) → ok=false, nichts exportiert"
o=$(printf '5' | GN_LOG=1 php "$T/stripstub.php" "$T/stripcode.php" 2>&1); r=$(sed -n 's/^GNSTRIP=//p' <<<"$o")
python3 -I -c '
import json,sys
d=json.loads(sys.argv[1]); x={r["rid"]:r for r in d["reports"]}
assert sorted(x)==[1,3,20,21,23,24], sorted(x)
assert x[23]["sub"]=="13" and x[24]["sub"]=="" and x[24]["gone"] is True, (x[23], x[24])
assert x[20]=={"rid":20,"sid":4,"type":"underage","reporter":"","sub":"5","gone":True} and x[21]["gone"] is True and "gone" not in x[1], x
' "$r" 2>&1; t $(( $? == 0 )) "Meldeprotokoll: gelöschte Beiträge trotzdem; „minderjährig“ auch ohne Freigabe und ohne Konto, anderes nur mit Freigabe, nicht doppelt, nicht nach 90 Tagen"
o=$(printf '' | GN_LOG=1 php "$T/stripstub.php" "$T/stripcode.php" 2>&1); grep -q '"posts":\[\]' <<<"$o" && grep -q '"rid":20,"sid":4,"type":"underage"' <<<"$o" && ! grep -q '"rid":25' <<<"$o"; t $(( $? == 0 )) "kein Konto gibt mehr frei: „minderjährig“ aus dem Protokoll kommt trotzdem"
o=$(printf '' | php "$T/stripstub.php" "$T/stripcode.php" 2>&1); grep -qx 'GNSTRIP={"ok":true,"posts":\[\],"reports":\[\]}' <<<"$o"; t $(( $? == 0 )) "leere Liste → keine Beiträge"

# ---- Handlungen an der Quelle (PHP, Laravel-Attrappe über Arrays)
php -r 'preg_match("/\nDR_STRIP_ACT=\x27(.*?)\x27\n/s", file_get_contents($argv[1]), $m); file_put_contents($argv[2], $m[1]);' "$HERE/../../server/module/68-darkroom.sh" "$T/actcode.php"
mkdir -p "$T/app/public/m"; echo bild > "$T/app/public/m/1.jpg"; echo klein > "$T/app/public/m/1s.jpg"; echo bleibt > "$T/app/public/m/2.jpg"
cat > "$T/actstub.php" <<'PHP'
<?php
namespace {
    $src = file_get_contents($argv[2]);   // Attrappe des Query-Builders aus dem Test oben
    eval(substr($src, strpos($src, 'namespace Illuminate'), strpos($src, "\nnamespace {") - strpos($src, 'namespace Illuminate')) . "\n");
}
PHP
python3 -I - "$T" <<'PY'
import sys,re
T=sys.argv[1]
stub=open(T+"/stripstub.php").read()
lib=stub[stub.index("namespace Illuminate"):stub.index("\nnamespace {")]
open(T+"/actstub.php","w").write("<?php\n"+lib+"""
namespace {
    use Illuminate\\Support\\Facades\\DB;
    function storage_path($p) { return getenv('GN_APP') . '/' . substr($p, 4); }
    $st = fn($id, $scope) => ['id' => $id, 'profile_id' => 100, 'scope' => $scope, 'visibility' => $scope, 'deleted_at' => null, 'caption' => 'x'];
    DB::$data = ['statuses' => [$st(1, 'public'), $st(2, 'public'), $st(3, 'archived')], 'status_archiveds' => [['status_id' => 3, 'profile_id' => 100, 'original_scope' => 'public']],
        'media' => [['id' => 1, 'status_id' => 1, 'media_path' => 'public/m/1.jpg', 'thumbnail_path' => 'public/m/1s.jpg', 'mime' => 'image/jpeg', 'deleted_at' => null],
            ['id' => 2, 'status_id' => 2, 'media_path' => 'public/m/2.jpg', 'thumbnail_path' => '../../etc/passwd', 'mime' => 'image/jpeg', 'deleted_at' => null]]];
    eval(file_get_contents($argv[1]));
    fwrite(STDERR, json_encode(DB::$data));
}
""")
PY
r=$(echo '{"archive":[2,3,9,"x"],"restore":[{"sid":3,"scope":"public"},{"sid":2,"scope":"evil"}],"paths":[1],"delete":[]}' | GN_APP=$T/app php "$T/actstub.php" "$T/actcode.php" 2>"$T/db.json" | sed -n 's/^GNSTRIPACT=//p')
python3 -I -c 'import json,sys; r=json.loads(sys.argv[1]); d=json.load(open(sys.argv[2])); S={x["id"]:x for x in d["statuses"].values()} if isinstance(d["statuses"],dict) else {x["id"]:x for x in d["statuses"]}
assert r["ok"] and r["archived"]=={"2":"public"} and r["restored"]==[3] and r["paths"]=={"1":[{"path":"public/m/1.jpg","mime":"image/jpeg"}]}, r
assert S[2]["scope"]=="archived" and S[2]["visibility"]=="draft" and S[3]["scope"]=="public" and S[1]["scope"]=="public", S' "$r" "$T/db.json"
t $(( $? == 0 )) "Quelle: archivieren (mit Stand), wieder herstellen, Pfade nennen; Unsinn wird übergangen ($r)"
r=$(echo '{"paths":[1,9]}' | GN_APP=$T/app php "$T/actstub.php" "$T/actcode.php" 2>"$T/db.json" | sed -n 's/^GNSTRIPACT=//p'); grep -q '"paths":{"1":' <<<"$r" && grep -q '"absent":\[9\]' <<<"$r"; t $(( $? == 0 )) "Ablage verlangt, aber kein Bild mehr da → „absent“ ($r)"
r=$(echo '{"delete":[1,2]}' | GN_APP=$T/app php "$T/actstub.php" "$T/actcode.php" 2>"$T/db.json" | sed -n 's/^GNSTRIPACT=//p')
[ "$r" = '{"ok":true,"archived":[],"restored":[],"deleted":[1,2],"failed":[],"paths":[],"absent":[]}' ] && [ ! -e "$T/app/public/m/1.jpg" ] && [ ! -e "$T/app/public/m/1s.jpg" ] && [ ! -e "$T/app/public/m/2.jpg" ] && [ -e /etc/passwd ] \
  && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert not d["media"] and all(x["deleted_at"] and x["caption"] is None for x in (d["statuses"].values() if isinstance(d["statuses"],dict) else d["statuses"]) if x["id"] in (1,2))' "$T/db.json"
t $(( $? == 0 )) "Quelle: endgültig löschen (Dateien, Medienzeilen, Text), nie außerhalb von public/ ($r)"
mkdir -p "$T/app/public/m/1.jpg"   # lässt sich nicht löschen (steht für: unlink schlägt fehl)
r=$(echo '{"delete":[1,9]}' | GN_APP=$T/app php "$T/actstub.php" "$T/actcode.php" 2>"$T/db.json" | sed -n 's/^GNSTRIPACT=//p')
[ "$r" = '{"ok":true,"archived":[],"restored":[],"deleted":[9],"failed":[1],"paths":[],"absent":[]}' ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); m=d["media"]; m=m.values() if isinstance(m,dict) else m; assert any(x["status_id"]==1 for x in m)' "$T/db.json"
t $(( $? == 0 )) "Datei bleibt liegen → „failed“ (nicht „gelöscht“), Medienzeile bleibt für den nächsten Lauf; nicht vorhandene Nummer gilt als weg ($r)"

echo "strip_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
