#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111,SC2329   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für GhostTranslate (Block „gn-translate“, server/module/84-translate.sh) – nur mit Attrappen: venv/pip, systemctl, die Übersetzungs-API,
# ss, journalctl und df sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc.   bash tools/tests/translate_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
PY=$(command -v python3)
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
ok_() { t $(( $? == 0 )) "$1"; }
has() { grep -qE -- "$2" "$1"; }
hasf() { grep -qF -- "$2" "$1"; }
bash -n "$RSRC"; ok_ "bash -n ghostnode-root.sh"

SRV=$HERE/../../server
GN_MOD_DIR=$SRV/module
M=$GN_MOD_DIR/84-translate.sh
REAL=$SRV/libretranslate
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(root_func save_kv)"
eval "$(grep -E '^rand\(\)' "$SRV/lib/40-konfig.sh")"
eval "$(root_block translate)"
declare -F cmd_translate gtr_install gtr_apply gtr_units gtr_remove gtr_check gtr_deepl >/dev/null; ok_ "gn-translate-Block gefunden"

# ---- Festlegungen der echten Dateien
[[ "$GTR_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && [ "$GTR_PORT" = 18170 ] && [ "$GTR_PORT_INT" = 18171 ]; ok_ "Version und Ports"
[ "$(grep -rhE '^[A-Z_]*PORT[A-Z_]*=1817[01]\b' "$GN_MOD_DIR" | wc -l)" = 2 ]; ok_ "Ports sonst nirgends vergeben"
GTR_SRC_DIR=$REAL; gtr_pins_ok; ok_ "Sperrlisten und Modell-Liste passen zu den Summen im Script"
awk '/^[A-Za-z0-9]/ {if (p != "" && !h) bad = p; p = $1; h = 0} /--hash=sha256:[0-9a-f]{64}/ {h = 1} END {if (!h) bad = p; if (bad != "") {print bad; exit 1}}' "$REAL/requirements-$GTR_VERSION.txt" >/dev/null
ok_ "jedes Paket mit SHA-256"
grep -q "^libretranslate==$GTR_VERSION " "$REAL/requirements-$GTR_VERSION.txt" && grep -q '^setuptools==' "$REAL/build-$GTR_VERSION.txt"; ok_ "LibreTranslate in der Sperrliste, setuptools bei den Bauwerkzeugen"
awk '/^#/ || /^$/ {next}
     !($1 == "modell" || $1 == "satz") || $8 !~ /^[0-9a-f]+$/ || length($8) != 64 || $6 !~ /^[0-9]+$/ || $7 !~ /^[0-9]+$/ {exit 1}
     $1 == "modell" && ($9 !~ /^https:\/\/argos-net\.com\/v1\/[A-Za-z0-9_.-]+\.argosmodel$/ || ($3 != "en" && $4 != "en") || ($2 != $3 && $2 != $4)) {exit 1}
     $1 == "satz" && $9 !~ /^https:\/\/github\.com\/LibreTranslate\/MiniSBD\/releases\/download\/v[0-9.]+\/[a-z-]+\.onnx$/ {exit 1}' "$REAL/modelle.txt"; ok_ "Modell-Liste: Form, feste Summen, nur die zwei Quellen"
for l in $(gtr_all_langs); do
    [ "$l" = en ] && continue
    [ "$(gtr_lines modell "$l" | wc -l)" = 2 ] && [ "$(gtr_lines satz "$l" | wc -l)" = 1 ] || t 0 "Sprache $l: zwei Modelle und ein Satzgrenzen-Modell"
done
[ "$GTR_DEFAULT_LANGS" = "de en fr" ] && [ "$(gtr_norm_langs de en fr)" = "de en fr" ]; ok_ "Standard: de, en, fr"
[ "$(gtr_mem_mb de en fr)" = 1792 ] && [ "$(gtr_mem_mb de en)" = 1536 ] && [ "$(gtr_mem_mb $(gtr_all_langs))" -gt 4000 ] && [ "$(gtr_mem_use de en)" -ge 800 ] && [ "$(gtr_mem_use de en)" -le 1000 ]; ok_ "Speichergrenze wächst mit den Sprachen"
S=$REAL/start.py
"$PY" -I -c 'import ast, sys; ast.parse(open(sys.argv[1]).read())' "$S"; ok_ "start.py gültiges Python"
has "$S" '^logging.disable\(logging.CRITICAL\)' && has "$S" '^os.dup2\(_null, 1\)' && has "$S" '^os.dup2\(_null, 2\)' && hasf "$S" 'libretranslate.init.boot = lambda' \
    && hasf "$S" 'onnxruntime.disable_telemetry_events()' && hasf "$S" 'host="127.0.0.1"' && ! grep -q 'say(.*key' "$S"; ok_ "Starter: Protokoll aus, kein Abgleich im Netz, Telemetrie aus, nur 127.0.0.1"

# ---- Attrappen
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"; BODIES=$T/bodies; : > "$BODIES"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
want() { true; }
chown() { echo "chown $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
is_active() { true; }
need_port() { echo "need_port $*" >> "$LOG"; }
svc_user() { echo "svc_user $*" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }
FREE_KB=99999999
df() { echo "Filesystem 1024-blocks Used Available Capacity Mounted"; echo "/dev/vda 100000000 1 $FREE_KB 1% /"; }
PIP_FAIL=''
python3() {
    if [ "${1:-} ${2:-} ${3:-}" = "-I -m venv" ]; then
        set -- "$1" "$2" "$4"
        mkdir -p "$3/bin" "$3/lib"
        printf '#!/bin/sh\necho "venv-python $*" >> "%s"\n[ -f "%s/pip-fail" ] && case "$*" in *requirements*) exit 1 ;; esac\nexit 0\n' "$LOG" "$T" > "$3/bin/python"; chmod +x "$3/bin/python"
    else command python3 "$@"; fi
}
SMOKE=200; NOKEY=400; TRANS='Guten Morgen'
curl() {   # Downloads echt (file://), die Übersetzungs-API ist eine Attrappe
    local a url='' o=/dev/null w=0 prev='' data=''
    for a in "$@"; do
        case "$prev" in -o) o=$a ;; --data-binary) [ "$a" = @- ] && data=$(cat) ;; -w) w=1 ;; esac
        case "$a" in file://*|http://*) url=$a ;; esac
        prev=$a
    done
    [[ "$url" == file://* ]] && { command curl "$@"; return; }
    echo "curl $*" >> "$LOG"; printf '%s\n' "$data" >> "$BODIES"
    local code=$SMOKE
    [[ "$data" == *api_key* ]] || code=$NOKEY
    local txt=$TRANS
    [ "$o" = /dev/null ] || printf '{"translatedText":"%s"}' "$txt" > "$o"
    [ "$w" = 1 ] && printf '%s' "$code"
    return 0
}
SS_ADDR=127.0.0.1; ss() { echo "LISTEN 0 32 $SS_ADDR:18170 0.0.0.0:*"; }
LEAK=0; journalctl() { echo "journalctl $*" >> "$LOG"; [ "$LEAK" = 1 ] && tail -n 3 "$BODIES"; return 0; }

# Modell-Liste für den Test: echte Zeilen-Form, winzige Archive über file://
SRCD=$T/src; mkdir -p "$SRCD" "$T/rel"; cp "$REAL"/requirements-*.txt "$REAL"/build-*.txt "$REAL/start.py" "$SRCD/"
python3 -I - "$T/rel" "$SRCD/modelle.txt" <<'PY'
import hashlib, json, sys, zipfile
rel, out = sys.argv[1], sys.argv[2]
lines = []
for l in ("de", "fr", "ja"):
    for a, b in ((l, "en"), ("en", l)):
        p = f"{rel}/translate-{a}_{b}.argosmodel"
        with zipfile.ZipFile(p, "w") as z: z.writestr(f"{a}_{b}/metadata.json", json.dumps({"from_code": a, "to_code": b}))
        h = hashlib.sha256(open(p, "rb").read()).hexdigest()
        lines.append(f"modell {l} {a} {b} 1.0 104857600 157286400 {h} file://{p}")
for l in ("de", "en", "fr", "ja"):
    p = f"{rel}/{l}.onnx"; open(p, "wb").write(b"sbd-" + l.encode())
    lines.append(f"satz {l} - - v0.0.1 6 6 {hashlib.sha256(open(p, 'rb').read()).hexdigest()} file://{p}")
open(out, "w").write("\n".join(lines) + "\n")
PY
GTR_SRC_DIR=$SRCD; GTR_PROTO='=file'; GTR_MODELS_SHA256=$(sha256sum "$SRCD/modelle.txt" | cut -d' ' -f1)
GTR_DIR=$T/opt/translate; GTR_DATA=$T/var/ghostnode-translate; GTR_CONF_DIR=$T/x/gn-translate; GTR_UNIT_DIR=$T/systemd
GTR_CONF=$CONF_DIR/translate.conf; GTR_ENV=$CONF_DIR/translate.env; GTR_PROXYD=/bin/true; GTR_MEMINFO=$T/meminfo; GTR_LOG_DIR=$T/log; GTR_LOG_DELAY=0; GTR_WAIT=5
mkdir -p "$GTR_UNIT_DIR" "$T/x" "$T/log"; echo "MemTotal:       16000000 kB" > "$GTR_MEMINFO"
DOMAIN=example.org; APP_USER=www-data; HAS_SYSTEMD=1; ARGS=(); FAILS=0
run() { : > "$OUT"; ( set -Eeuo pipefail; "$@" ) > "$T/stdout" 2>&1; }   # wie im Script: set -Eeuo pipefail
# Benutzer-Attrappen: gibt es gn-libre?
id() { if [ "${1:-}" = -u ] && [ "${2:-}" = gn-libre ]; then [ -e "$T/user-da" ]; else command id "$@"; fi; }
svc_user() { echo "svc_user $*" >> "$LOG"; : > "$T/user-da"; }
userdel() { echo "userdel $*" >> "$LOG"; rm -f "$T/user-da"; }

# ---- Liste vor der Einrichtung (früher Abbruch unter set -e)
run gtr_lang_cmd liste; t $(( $? == 0 )) "sprachen liste ohne Einrichtung"; has "$T/stdout" '^  ja +-'; ok_ "… zeigt die Sprachen"
run cmd_translate; t $(( $? == 0 )) "status ohne Einrichtung"

# ---- Erste Einrichtung übersetzt Unsinn: nichts bleibt, was nach „eingerichtet“ aussieht
printf "FREMD='x'\n" > "$GTR_ENV"
for TRANS in 'Die die die' '' 'Hallo'; do
    run gtr_install; t $(( $? != 0 )) "Ergebnis „$TRANS“: Einrichtung scheitert"
    [ ! -e "$GTR_CONF" ] && [ ! -e "$GTR_DIR/venv" ] && [ -z "$(ls -A "$GTR_UNIT_DIR")" ] && [ "$(cat "$GTR_ENV")" = "FREMD='x'" ] && has "$OUT" 'übersetzt nicht brauchbar'; ok_ "… Konfiguration, Units und eigene Einträge zurückgenommen, fremde bleiben"
done
TRANS='Guten Morgen'; rm -rf "$GTR_DIR" "$GTR_DATA" "$GTR_CONF_DIR"; rm -f "$GTR_ENV" "$T/user-da"

# ---- translate.env: Schreibfehler verlieren nie den DeepL-Schlüssel
printf "GN_DEEPL_KEY='abc-behalten-0123456789'\nGN_LIBRETRANSLATE_URL='http://127.0.0.1:18170'\n" > "$GTR_ENV"; VORHER=$(cat "$GTR_ENV")
for w in '' neu; do
    ( trap '' XFSZ; ulimit -f 0; set -Eeuo pipefail; die() { exit 7; }; gtr_env_set GN_LIBRETRANSLATE_URL "$w" ) >/dev/null 2>&1; t $(( $? != 0 )) "volle Platte (Wert „$w“): Abbruch"
    [ "$(cat "$GTR_ENV")" = "$VORHER" ]; ok_ "… translate.env unverändert"
done
( set -Eeuo pipefail; die() { exit 7; }; grep() { return 2; }; gtr_env_set GN_LIBRETRANSLATE_URL '' ) >/dev/null 2>&1; t $(( $? == 7 )) "Lesefehler: Abbruch"
[ "$(cat "$GTR_ENV")" = "$VORHER" ]; ok_ "… unverändert"
[ -z "$(ls "$CONF_DIR"/translate.env.* 2>/dev/null)" ]; ok_ "… keine Reste"
printf "GN_LIBRETRANSLATE_URL='x'\n" > "$GTR_ENV"; run gtr_env_set GN_LIBRETRANSLATE_URL ''; t $(( $? == 0 )) "letzte eigene Zeile: Datei weg"; [ ! -e "$GTR_ENV" ]; ok_ "… gelöscht"

# ---- Voraussetzungen: nichts wird geändert
FREE_KB=4000000; run gtr_install; t $(( $? != 0 )) "Plattenmangel: Abbruch"
has "$OUT" 'DIE Zu wenig freier Platz' && [ ! -e "$GTR_DIR" ] && [ ! -e "$GTR_DATA" ] && [ ! -e "$GTR_ENV" ]; ok_ "… mit Meldung, ohne Änderung"
FREE_KB=99999999
echo "x" >> "$SRCD/requirements-$GTR_VERSION.txt"; run gtr_install; t $(( $? != 0 )) "veränderte Sperrliste: Abbruch"
has "$OUT" 'Sperrliste oder Modell-Liste' && [ ! -e "$GTR_DIR" ]; ok_ "… nichts installiert"
cp "$REAL/requirements-$GTR_VERSION.txt" "$SRCD/"
: > "$T/pip-fail"; run gtr_install; t $(( $? != 0 )) "pip scheitert (Prüfsumme): Abbruch"
[ ! -e "$GTR_DIR/venv" ] && [ -z "$(ls "$GTR_DIR" 2>/dev/null)" ] && [ ! -e "$GTR_ENV" ]; ok_ "… halbes venv entfernt, Webseite unberührt"
rm -f "$T/pip-fail"
cp "$T/rel/translate-fr_en.argosmodel" "$T/orig"; echo kaputt >> "$T/rel/translate-fr_en.argosmodel"
run gtr_install; t $(( $? != 0 )) "falsche Modell-Summe: Abbruch"
has "$OUT" 'Prüfsumme stimmt NICHT' && [ ! -e "$GTR_DATA/packages" ] && [ ! -e "$GTR_ENV" ] && [ ! -e "$GTR_UNIT_DIR/ghostnode-translate.socket" ]; ok_ "… nichts aktiviert"
[ -z "$(find "$GTR_DATA" -name '.laden.*' -o -name 'fr_en-*.argosmodel')" ]; ok_ "… keine halben oder falschen Dateien (geprüfte bleiben für den nächsten Versuch)"
cp "$T/orig" "$T/rel/translate-fr_en.argosmodel"

# ---- Einrichten (vorher ein DeepL-Schlüssel und eine fremde Zeile)
DK=deepl-test-0123456789abcdef:fx
printf "GN_DEEPL_KEY='%s'\nFREMD='bleibt'\n" "$DK" > "$GTR_ENV"
rm -rf "$GTR_DIR"; rm -f "$T/user-da"; : > "$LOG"; run gtr_install; t $(( $? == 0 )) "install läuft durch ($(tail -n 3 "$OUT"))"
has "$LOG" 'pip install .*--require-hashes .*--no-deps -r .*/build-' && has "$LOG" 'pip install .*--require-hashes .*--only-binary=:all: .*--no-deps -r .*/requirements-'; ok_ "pip nur mit Hashes, ohne Nachziehen von Abhängigkeiten"
has "$LOG" 'svc_user gn-libre' && has "$LOG" 'need_port 18170 systemd' && has "$LOG" 'need_port 18171'; ok_ "eigener Benutzer, Ports geprüft"
[ -f "$GTR_DIR/venv/start.py" ] && [ "$(ls "$GTR_DATA/packages" | wc -l)" = 4 ] && [ -f "$GTR_DATA/home/.local/share/argos-translate/minisbd/fr.onnx" ]; ok_ "de, en, fr: vier Modelle und Satzgrenzen am erwarteten Ort"
[ ! -e "$GTR_DATA/laden" ] && ! find "$GTR_DATA" -name '*.argosmodel' | grep -q .; ok_ "Archive wieder gelöscht"
E=$GTR_UNIT_DIR/ghostnode-translate-engine.service; P=$GTR_UNIT_DIR/ghostnode-translate.service; K=$GTR_UNIT_DIR/ghostnode-translate.socket
grep -qxF 'ListenStream=127.0.0.1:18170' "$K" && has "$P" 'systemd-socket-proxyd|/bin/true --exit-idle-time=900 127.0.0.1:18171' && grep -qxF 'StopWhenUnneeded=yes' "$E"; ok_ "Start bei Bedarf: Socket, Weiterleitung, Ende im Leerlauf"
! grep -rq '0\.0\.0\.0\|ListenStream=\[' "$GTR_UNIT_DIR" && ! grep -vE '^[[:space:]]*#' "$M" | grep -qE 'nginx|certbot|ufw|0\.0\.0\.0'; ok_ "nie öffentlich: kein nginx, keine Firewall, kein 0.0.0.0"
for l in 'StandardOutput=null' 'StandardError=journal' 'LimitCORE=0' 'IPAddressDeny=any' 'IPAddressAllow=localhost' 'NoNewPrivileges=true' 'ProtectSystem=strict' \
    'MemorySwapMax=0' 'CapabilityBoundingSet=' 'MemoryMax=2048M' 'CPUQuota=200%' 'User=gn-libre' "LoadCredential=apikey:$GTR_CONF_DIR/apikey"; do
    grep -qxF "$l" "$E" || t 0 "Unit: $l"
done; t 1 ""
for v in LT_DISABLE_WEB_UI=true LT_DISABLE_FILES_TRANSLATION=true LT_SUGGESTIONS=false LT_METRICS=false LT_UPDATE_MODELS=false LT_API_KEYS=true LT_UNDER_ATTACK=true \
    LT_CHAR_LIMIT=5000 LT_BATCH_LIMIT=1 LT_THREADS=2 ORT_DISABLE_TELEMETRY=1 GN_TRANSLATE_PORT=18171 ARGOS_CHUNK_TYPE=MINISBD; do
    hasf "$E" "$v" || t 0 "Unit: $v"
done; t 1 ""
! grep -qE 'LT_LOAD_ONLY|ReadWritePaths' "$E"; ok_ "Dienst schreibt nichts; geladen wird nur, was da ist"
! grep -q '^MemoryDenyWriteExecute' "$E" && grep -qxF 'MemoryDenyWriteExecute=true' "$P"; ok_ "W+X-Verbot nur beim Weiterleiter, nicht bei der Engine (oneDNN)"
# ExecStartPost: tote Engine sofort
POST=$(sed -n "s/^ExecStartPost=\/bin\/sh -c '\(.*\)'$/\1/p" "$E" | sed 's/\$\$/$/g; s/18171/1/')
sleep 0 & TOT=$!; wait "$TOT"; s0=$(date +%s); MAINPID=$TOT sh -c "$POST"; rc=$?; t $(( rc != 0 && $(date +%s) - s0 < 4 )) "ExecStartPost bricht bei toter Engine sofort ab"
[[ "$(readlink "$GTR_DIR/venv")" =~ ^venv-[0-9.]+-[0-9a-f]{8}-py3[0-9]+$ ]]; ok_ "venv-Name mit Version, Summe und Python-Version"
KEY=$(cat "$GTR_CONF_DIR/apikey"); [[ "$KEY" =~ ^[A-Za-z0-9]{40}$ ]] && [ "$(stat -c %a "$GTR_CONF_DIR/apikey")" = 600 ] && [ "$(stat -c %a "$GTR_CONF_DIR")" = 700 ]; ok_ "API-Schlüssel 0600 root"
[ "$(stat -c %a "$GTR_ENV")" = 640 ] && has "$LOG" 'chown root:www-data .*translate.env' && hasf "$GTR_ENV" "GN_LIBRETRANSLATE_URL='http://127.0.0.1:18170'" \
    && hasf "$GTR_ENV" "GN_LIBRETRANSLATE_KEY='$KEY'"; ok_ "translate.env 0640 root:Web-Benutzer mit Adresse und Schlüssel"
hasf "$GTR_ENV" "GN_DEEPL_KEY='$DK'" && hasf "$GTR_ENV" "FREMD='bleibt'"; ok_ "DeepL-Schlüssel und andere Zeilen bleiben"
! grep -qF "$KEY" "$OUT" "$T/stdout" "$LOG" "$GTR_UNIT_DIR"/*; ok_ "Schlüssel nie in Ausgabe, Argumenten oder Units"
hasf "$BODIES" "\"api_key\":\"$KEY\""; ok_ "Probe-Übersetzung schickt den Schlüssel nur im Inhalt (stdin)"
has "$LOG" 'systemctl enable --now ghostnode-translate.socket'; ok_ "Socket eingeschaltet"

# ---- erneut (update): Schlüssel und Modelle bleiben
: > "$LOG"; mv "$T/rel" "$T/rel.weg"; run gtr_install; t $(( $? == 0 )) "update ohne erneutes Laden"
[ "$(cat "$GTR_CONF_DIR/apikey")" = "$KEY" ] && ! has "$LOG" 'pip install' && [ "$(ls "$GTR_DATA/packages" | wc -l)" = 4 ]; ok_ "… Schlüssel, venv und Modelle unverändert"
mv "$T/rel.weg" "$T/rel"

# ---- Sprachen
ARGS=(); run gtr_lang_cmd add ja </dev/null; t $(( $? != 0 )) "neue Sprache ohne Terminal und ohne --ja: Abbruch"
has "$T/stdout" 'Zusätzlicher Platz .*: 500 MB' && has "$T/stdout" 'ja: 200 MB Download, 300 MB auf der Platte' && has "$T/stdout" 'Arbeitsspeicher: Grenze 2048 MB → [0-9]+ MB'; ok_ "… Platz und Speicher vorher angezeigt"
[ "$(gtr_langs)" = "de en fr" ]; ok_ "… nichts geändert"
ARGS=(--ja); run gtr_lang_cmd add ja; t $(( $? == 0 )) "sprachen add ja --ja ($(tail -n 3 "$OUT"))"
[ "$(gtr_langs)" = "de en fr ja" ] && [ "$(ls "$GTR_DATA/packages" | wc -l)" = 6 ] && [ "$(ls "$GTR_DATA/sets" | wc -l)" = 1 ]; ok_ "… sechs Modelle, alter Satz entfernt"
run gtr_lang_cmd entfernen en; t $(( $? != 0 )) "Englisch bleibt"
run gtr_lang_cmd add xx; t $(( $? != 0 )) "unbekannte Sprache abgelehnt"
run gtr_lang_cmd add '../etc'; t $(( $? != 0 )) "Pfad als Sprache abgelehnt"
run gtr_lang_cmd entfernen ja fr; t $(( $? == 0 )) "sprachen entfernen"
[ "$(gtr_langs)" = "de en" ] && [ "$(ls "$GTR_DATA/packages" | wc -l)" = 2 ]; ok_ "… nur noch de und en"
run gtr_lang_cmd entfernen de; t $(( $? != 0 )) "die letzte Sprache neben Englisch bleibt"
ARGS=()

# ---- Rückweg: neuer Stand übersetzt nicht
OLD_SET=$(readlink "$GTR_DATA/packages"); OLD_UNIT=$(cat "$E"); SMOKE=500; ARGS=(--ja); run gtr_lang_cmd add fr; t $(( $? != 0 )) "übersetzt nicht: Abbruch"
[ "$(readlink "$GTR_DATA/packages")" = "$OLD_SET" ] && [ "$(gtr_langs)" = "de en" ] && has "$OUT" 'zurückgeholte alte Stand' && hasf "$GTR_ENV" 'GN_LIBRETRANSLATE_URL' && hasf "$GTR_ENV" "GN_LIBRETRANSLATE_LANGS='de en'"; ok_ "… alter Satz und alte Sprachen gelten wieder"
[ "$(cat "$E")" = "$OLD_UNIT" ] && has "$OUT" 'auch der zurückgeholte alte Stand nicht'; ok_ "… alte Units zurück, Ergebnis der erneuten Prüfung ehrlich gemeldet"
SMOKE=200
# nur der neue Stand ist kaputt → zurück, und das wird bestätigt
eval "$(declare -f gtr_smoke | sed '1s/gtr_smoke/gtr_smoke_echt/')"; : > "$T/n"
gtr_smoke() { echo x >> "$T/n"; [ "$(wc -l < "$T/n")" -gt 1 ] && gtr_smoke_echt; }
run gtr_lang_cmd add fr; t $(( $? != 0 )) "neuer Stand kaputt, alter heil"
has "$OUT" 'er übersetzt wieder' && [ "$(gtr_langs)" = "de en" ] && [ "$(cat "$E")" = "$OLD_UNIT" ]; ok_ "… zurück auf den alten Stand, bestätigt"
eval "$(declare -f gtr_smoke_echt | sed '1s/gtr_smoke_echt/gtr_smoke/')"; ARGS=()

# ---- abgebrochener Download: geprüfte Dateien werden wiederverwendet
rm -rf "${GTR_DATA:?}"/sets/"$(gtr_set_name de en fr)"   # der fertige Satz von oben
cp "$T/rel/translate-en_fr.argosmodel" "$T/orig"; echo kaputt >> "$T/rel/translate-en_fr.argosmodel"
ARGS=(--ja); run gtr_lang_cmd add fr; t $(( $? != 0 )) "zweites Modell kaputt: Abbruch"
[ "$(ls "$GTR_DATA/laden" | grep -c '^fr_en-')" = 1 ]; ok_ "… das geprüfte erste bleibt liegen"
mv "$T/orig" "$T/rel/translate-en_fr.argosmodel"; mv "$T/rel/translate-fr_en.argosmodel" "$T/weg.argosmodel"
run gtr_lang_cmd add fr; t $(( $? == 0 )) "erneut: ohne das erste noch einmal zu laden ($(tail -n 2 "$OUT"))"
[ ! -e "$GTR_DATA/laden" ]; ok_ "… danach aufgeräumt"
mv "$T/weg.argosmodel" "$T/rel/translate-fr_en.argosmodel"; run gtr_lang_cmd entfernen fr; ARGS=()

# ---- Selbsttest
FAILS=0; : > "$OUT"; ( FAILS=0; gtr_check; [ "$FAILS" = 0 ] ) >/dev/null 2>&1; ok_ "check: alles grün"
: > "$OUT"; ( SS_ADDR=0.0.0.0; gtr_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*NICHT nur auf 127.0.0.1'; ok_ "check: öffentlicher Anschluss fällt auf"
: > "$OUT"; ( LEAK=1; gtr_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*steht in einem Protokoll'; ok_ "check: Probetext im Journal fällt auf"
: > "$OUT"; ( NOKEY=200; gtr_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*ohne Schlüssel nutzbar'; ok_ "check: Übersetzung ohne Schlüssel fällt auf"
: > "$OUT"; ( set -Eeuo pipefail; TRANS='Die die die'; gtr_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*übersetzt nicht brauchbar'; ok_ "check: unsinniger Inhalt fällt auf"
run cmd_translate; t $(( $? == 0 )) "status unter set -e"
ARGS=(test); run cmd_translate; t $(( $? == 0 )) "test unter set -e ($(tail -n 2 "$OUT"))"; ARGS=()
TRANS='Die die die'; ARGS=(test); run cmd_translate; t $(( $? != 0 )) "test: unsinniger Inhalt fällt auf"; ARGS=(); TRANS='Guten Morgen'
: > "$OUT"; ( set -Eeuo pipefail; journalctl() { local i=0; printf '%s\n' "$(tail -n 3 "$BODIES")"; while [ $i -lt 20000 ]; do echo "Füllzeile $i ................................"; i=$((i+1)); done; }; gtr_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*steht in einem Protokoll'; ok_ "check: Treffer am Anfang eines langen Journals wird nicht übersehen"
: > "$OUT"; ( set -Eeuo pipefail; journalctl() { return 1; }; gtr_check ) >/dev/null 2>&1; has "$OUT" 'WARN .*Journal nicht lesbar'; ok_ "check: unlesbares Journal gilt nicht als sauber"
! grep -qF "$KEY" "$OUT" "$LOG"; ok_ "check zeigt den Schlüssel nie"

# ---- dauerhaft (ohne proxyd bzw. auf Wunsch)
ARGS=(--dauerhaft); run gtr_install; t $(( $? == 0 )) "install --dauerhaft"
[ ! -e "$K" ] && [ ! -e "$P" ] && grep -qxF 'WantedBy=multi-user.target' "$E" && hasf "$E" 'GN_TRANSLATE_PORT=18170' && ! grep -q StopWhenUnneeded "$E"; ok_ "… nur die Engine, direkt auf 18170"
ARGS=(--bei-bedarf); GTR_PROXYD=$T/fehlt; GTR_PROXYD_ALT=$T/fehlt2; run gtr_install; has "$OUT" 'WARN systemd-socket-proxyd fehlt' && [ ! -e "$K" ]; ok_ "ohne proxyd: dauerhaft mit klarer Meldung"
GTR_PROXYD=/bin/true; ARGS=(--bei-bedarf); run gtr_install; [ -e "$K" ]; ok_ "zurück auf Start bei Bedarf"
ARGS=()

# ---- DeepL
gtr_has_tty() { true; }; GTR_TTY=$T/tty
NK=neu-0123456789-abcdefghij:fx
printf '%s\n' "$NK" > "$GTR_TTY"; : > "$LOG"; run gtr_deepl; t $(( $? == 0 )) "deepl: Schlüssel aus dem Terminal"
hasf "$GTR_ENV" "GN_DEEPL_KEY='$NK'" && ! grep -qF "$NK" "$OUT" "$T/stdout" "$LOG" && hasf "$GTR_ENV" 'GN_LIBRETRANSLATE_KEY' && [ "$(stat -c %a "$GTR_ENV")" = 640 ]; ok_ "… gespeichert, nie ausgegeben, Rest bleibt"
echo "zu'kurz" > "$GTR_TTY"; run gtr_deepl; t $(( $? != 0 )) "ungültiger Schlüssel abgelehnt"; hasf "$GTR_ENV" "$NK"; ok_ "… alter bleibt"
ARGS=(deepl "$NK"); run cmd_translate; t $(( $? != 0 )) "Schlüssel als Argument abgelehnt"; ! grep -qF "$NK" "$OUT" "$T/stdout"; ok_ "… ohne ihn zu wiederholen"
ARGS=(deepl "--key=$NK"); run cmd_translate; t $(( $? != 0 )) "Schlüssel als Option abgelehnt"; ! grep -qF "$NK" "$OUT" "$T/stdout"; ok_ "… ohne ihn zu wiederholen (Option)"
ARGS=(deepl entfernen); run cmd_translate; t $(( $? == 0 )) "deepl entfernen"; ! grep -q DEEPL "$GTR_ENV" && hasf "$GTR_ENV" 'GN_LIBRETRANSLATE_URL'; ok_ "… nur dieser Eintrag weg"
printf '%s\n' "$NK" > "$GTR_TTY"; run gtr_deepl

# ---- Entfernen
ARGS=(); run gtr_remove </dev/null; t $(( $? != 0 )) "remove ohne Terminal und --ja: Abbruch"; [ -e "$GTR_DIR/venv" ]; ok_ "… nichts gelöscht"
ARGS=(--ja); run gtr_remove; t $(( $? == 0 )) "remove --ja"
[ ! -e "$GTR_DIR" ] && [ ! -e "$GTR_DATA" ] && [ ! -e "$GTR_CONF_DIR" ] && [ ! -e "$GTR_CONF" ] && [ -z "$(ls -A "$GTR_UNIT_DIR")" ]; ok_ "… alles weg"
! grep -q LIBRETRANSLATE "$GTR_ENV" && hasf "$GTR_ENV" "GN_DEEPL_KEY='$NK'"; ok_ "… Einträge der Webseite zurückgenommen, DeepL bleibt"
! gtr_installed; ok_ "… gilt als nicht eingerichtet"
has "$LOG" 'userdel gn-libre'; ok_ "… von uns angelegter Benutzer entfernt"
# ein vorhandener Benutzer bleibt
: > "$T/user-da"; ARGS=(); run gtr_install; : > "$LOG"; ARGS=(--ja); run gtr_remove; t $(( $? == 0 )) "remove mit fremdem Benutzer"; ! has "$LOG" userdel; ok_ "… er bleibt"

# ---- Einbindung
ROOT=$SRV/ghostnode-root.sh
grep -qE 'compgen -W "[^"]*nitter bot ghostlive translate matrix push sky code links ' "$ROOT" && grep -qF 'fdroid sylvan zugang install cli help admin-geraet' "$ROOT"; ok_ "Tab-Vervollständigung: translate, Folge bleibt"
grep -qF '"$CMD" = translate ] && continue' "$ROOT" && grep -qE '^    translate\) .*cmd_translate' "$ROOT" && grep -qF 'if gtr_installed; then ( gtr_install ) || warn' "$ROOT"; ok_ "Befehl, Argumente, ghostnode update (nur eingerichtet, Fehler stoppt nichts)"
grep -qF 'gtr_check' "$GN_MOD_DIR/28-check.sh"; ok_ "Teil von ghostnode check"
grep -qF 'translate|ghosttranslate|libretranslate) echo translate' "$GN_MOD_DIR/73-update.sh"; ok_ "update-Namen"
CMD=translate; eval "$(root_func gn_lock_readonly)"
ARGS=(status); gn_lock_readonly && ARGS=(check) && gn_lock_readonly && ARGS=(sprachen) && gn_lock_readonly; ok_ "status/check/Liste ohne globale Sperre"
ARGS=(install); ! gn_lock_readonly && ARGS=(sprachen add) && ! gn_lock_readonly && ARGS=(deepl) && ! gn_lock_readonly; ok_ "Änderungen mit Sperre"

# Python-Version: 3.11 bis 3.14 (Ubuntu 26.04 bringt 3.14 mit), andere mit klarer Meldung
eval "echt_$(declare -f python3)"
python3() { case "$*" in *'version_info[0] * 100'*) echo "$PYV" ;; *) echt_python3 "$@" ;; esac; }
for PYV in 311 312 313 314; do run gtr_preflight; t $(( $? == 0 )) "Python $PYV geht"; done
for PYV in 310 315 ''; do run gtr_preflight; t $(( $? != 0 )) "Python „$PYV“ abgelehnt"; has "$OUT" 'DIE .*braucht Python 3.11 bis 3.14'; ok_ "… mit Meldung"; done
eval "$(declare -f echt_python3 | sed '1s/echt_//')"

echo "GhostTranslate (Root): $PASS bestanden, $FAILN fehlgeschlagen"
[ "$FAILN" = 0 ]
