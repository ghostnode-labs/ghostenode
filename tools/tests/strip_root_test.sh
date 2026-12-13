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
GNSTRIP=""
pxf_php_boot() { local code=$1; shift; echo "php_boot $*" >> "$ARGV"; printf '%s\n' "$@" > "$T/boot-env"; echo "noise"; echo "GNSTRIP=$GNSTRIP"; }

# Umgebung einer Darkroom-Instanz (dr_ctx + feste Werte statt pxf_load)
strip_ctx() { dr_ctx; PXF_HOME=$DR_HOMEDIR; PXF_DIR=$DR_DIR; PXF_USER=darkroom; PXF_LOG=$DR_LOG; PXF_TOOL=tools/darkroom-oidc.php; pxf_load() { :; }; }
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
grep -q '^GN_SUBS=5,7$' "$T/boot-env" && grep -q 'strip-liste' "$ARGV" && ! grep -qF -e "$W" -e "$B" "$ARGV" "$OUT"; t $(( $? == 0 )) "Darkroom-Abfrage nur für die Konten der Liste; Schlüssel nie in argv"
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
! grep -rqiE 'ghoststrip|darkroom|stripapi|strip\.php|strip_' "$HERE/../../server/socialapi/app.js" "$HERE/../../server/socialapi/lib"; t $(( $? == 0 )) "GhostStrip ist kein Teil der GhostSocial-API (server/socialapi)"

echo "strip_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
