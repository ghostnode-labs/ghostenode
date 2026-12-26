#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034   # Variablen werden von eval-geladenen Funktionen gelesen
# Tests für die 🎥 Video-Hilfe der 18+-Prüfung (Block „gn-videocheck“, Modul 63, server/libexec/ghostnode-videocheck.py,
# server/videocheck/requirements.txt) – nur Attrappen in einem Wegwerf-Ordner: kein Netz, kein apt, kein systemd, nichts unter /etc oder /opt.
#  1. feste Versionen: Commit, Modell-SHA-256 (gleich im Modul und im Programm), Paketliste mit Hash je Datei, Prüfsumme der Liste
#  2. Härtung der Units (Socket nur für den Web-Benutzer; Dienst ohne Netz, nichts beschreibbar, eigener Benutzer, Speicher-/Zeitlimit)
#  3. Einrichtung mit Attrappen: Modell mit falschem Hash wird nie installiert, venv nur bei geänderter Liste neu, Units nur bei Änderung,
#     „aus“ bleibt bei update aus, Apache-Kamera-Freigabe nur für alter18.php (idempotent, configtest-Rückbau)
#  4. Einbindung: install/update, Hilfe, Vervollständigung, Sperre, UI-Katalog, Programm (Python übersetzt, Platzhalter, kein Netz-Import)
# Aufruf: bash tools/tests/videocheck_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
PY="$REPO/server/libexec/ghostnode-videocheck.py"; MOD="$REPO/server/module/63-videocheck.sh"; REQ="$REPO/server/videocheck/requirements.txt"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qF -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 63)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 63"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S error "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S error Modul 63 $(head -c 300 "$T/sc")"; fi
python3 -I -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "$PY"; t $(( $? == 0 )) "Python übersetzt: ghostnode-videocheck.py"
head -n1 "$PY" | grep -qx '#!/usr/bin/env python3'; t $(( $? == 0 )) "Programm: Shebang"
! grep -q '@[A-Z_]*@' "$PY"; t $(( $? == 0 )) "Programm: keine Platzhalter"
n=$(grep -v '^ *#' "$PY" | grep -cE '^\s*(import|from) .*(socket|urllib|http|requests|tempfile|sqlite3)'); t $(( n == 0 )) "Programm importiert kein Netz-/Temp-/Datenbank-Modul ($n)"
grep -q '"stdin", "stdout"' "$PY" && ! grep -qE 'imwrite|open\([^)]*"w' "$PY"; t $(( $? == 0 )) "Programm schreibt keine Dateien (Tesseract über stdin/stdout)"
! grep -qi 'insightface\|arcface' "$PY" "$MOD" "$REQ"; t $(( $? == 0 )) "keine InsightFace-Modelle"
python3 -I "$HERE/videocheck_py_test.py" > "$T/py.out" 2>&1; t $(( $? == 0 )) "Python-Tests der Logik: $(tail -1 "$T/py.out")"

# ---- 1. feste Versionen
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; GN_MOD_DIR=$REPO/server/module; APP_USER=ghostnode; WEB_DIR=$T/web
eval "$(root_block videocheck)"
eval "$(root_func apache_conf_umbauen)"
declare -F vchk_setup vchk_test vchk_status cmd_videocheck vchk_apache_migrate >/dev/null; t $(( $? == 0 )) "gn-videocheck-Block gefunden"
vchk_pins_ok; t $(( $? == 0 )) "feste Werte gültig, requirements.txt passt zu VCHK_REQ_SHA256"
py_sha() { python3 -I -B -c 'import importlib.util,sys; s=importlib.util.spec_from_file_location("v", sys.argv[1]); m=importlib.util.module_from_spec(s); s.loader.exec_module(m); print(m.MODELS[sys.argv[2]][0], m.MODELS[sys.argv[2]][1])' "$PY" "$1"; }
[ "$(py_sha yunet)" = "$VCHK_YUNET $VCHK_YUNET_SHA256" ] && [ "$(py_sha sface)" = "$VCHK_SFACE $VCHK_SFACE_SHA256" ]; t $(( $? == 0 )) "Modell-Namen + SHA-256 im Modul und im Programm gleich"
python3 -I - "$REQ" > "$T/req.check" <<'PY'
import re, sys
txt = open(sys.argv[1], encoding="utf-8").read().replace("\\\n", " ")
pk = {}
for line in txt.splitlines():
    line = line.strip()
    if not line or line.startswith("#"): continue
    m = re.match(r"([A-Za-z0-9_.-]+)==([0-9][0-9A-Za-z.]*)\s+(.*)$", line)
    if not m: print("Zeile ohne feste Version: " + line[:60]); continue
    h = re.findall(r"--hash=sha256:([0-9a-f]{64})", m.group(3))
    if len(h) < 2: print("zu wenige Hashes: " + m.group(1))
    pk[m.group(1)] = (m.group(2), len(h))
if set(pk) != {"numpy", "opencv-python-headless"}: print("Pakete: %s" % sorted(pk))
print("OK" if all(x[1] >= 2 for x in pk.values()) else "")
PY
[ "$(tail -1 "$T/req.check")" = OK ] && [ "$(wc -l < "$T/req.check")" = 1 ]; t $(( $? == 0 )) "requirements: nur numpy + opencv-python-headless, feste Version, SHA-256 je Wheel $(head -2 "$T/req.check" | tr '\n' ' ')"
VCHK_REQ_SHA256=$(printf '0%.0s' {1..64}); ! vchk_pins_ok; t $(( $? == 0 )) "geänderte Paketliste → Einrichtung verweigert"
eval "$(root_block videocheck)"
VCHK_YUNET_SHA256=TODO; ! vchk_pins_ok; t $(( $? == 0 )) "Platzhalter statt Hash → verweigert"
eval "$(root_block videocheck)"

# ---- 2. Härtung
systemctl() { [ "${1:-}" = --version ] && echo "systemd ${SDV:-255} (255.4-1ubuntu8)"; return 0; }
SDV=255; vchk_service_text > "$T/svc"; vchk_socket_text > "$T/sock"
SDV=245; vchk_service_text > "$T/svc245"; unset -f systemctl
grep -qx 'RestrictAddressFamilies=none' "$T/svc" && grep -qx 'RestrictAddressFamilies=AF_UNIX' "$T/svc245"; t $(( $? == 0 )) "RestrictAddressFamilies=none ab systemd 249, sonst AF_UNIX"
diff <(grep -v RestrictAddressFamilies "$T/svc") <(grep -v RestrictAddressFamilies "$T/svc245") >/dev/null; t $(( $? == 0 )) "sonst gleiche Härtung bei altem systemd"
for k in 'User=gn-videocheck' 'StandardInput=socket' 'StandardOutput=socket' 'PrivateNetwork=yes' 'IPAddressDeny=any' 'ProtectSystem=strict' \
         'ProtectHome=yes' 'PrivateTmp=yes' 'PrivateDevices=yes' 'NoNewPrivileges=yes' 'LimitFSIZE=0' 'LimitCORE=0' 'MemoryMax=1G' 'MemorySwapMax=0' 'RuntimeMaxSec=90' \
         'TasksMax=16' 'CapabilityBoundingSet=' 'SystemCallFilter=@system-service' 'MemoryDenyWriteExecute=yes' 'RestrictNamespaces=yes' 'UMask=0077' "InaccessiblePaths=-$CONF_DIR" \
         ' -/run/mysqld -/run/php' \
         "ExecStart=/opt/ghostnode/videocheck/venv/bin/python -I -B /opt/ghostnode/videocheck/ghostnode-videocheck.py --serve --models=/opt/ghostnode/videocheck/models"; do
    grep -qxF -- "$k" "$T/svc" || grep -qF -- "$k" "$T/svc"; t $(( $? == 0 )) "Dienst: $k"
done
! grep -qE '^(ReadWritePaths|StateDirectory|CacheDirectory|LogsDirectory|RuntimeDirectory|User=root)' "$T/svc"; t $(( $? == 0 )) "Dienst: keine beschreibbaren Ordner, nicht root"
for k in 'ListenStream=/run/ghostnode-videocheck.sock' 'SocketUser=root' 'SocketGroup=ghostnode' 'SocketMode=0660' 'Accept=yes' 'MaxConnections=2' 'RemoveOnStop=yes'; do
    grep -qxF -- "$k" "$T/sock"; t $(( $? == 0 )) "Socket: $k"
done
! grep -qE 'ListenStream=[0-9]|ListenStream=.*:' "$T/sock"; t $(( $? == 0 )) "Socket: kein Netz-Port"
if command -v systemd-analyze >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
    mkdir -p "$T/u"; cp "$T/sock" "$T/u/ghostnode-videocheck.socket"; cp "$T/svc" "$T/u/ghostnode-videocheck@.service"
    systemd-analyze verify "$T/u/ghostnode-videocheck.socket" > "$T/verify" 2>&1; t $(( $? == 0 )) "systemd-analyze verify $(head -c 200 "$T/verify")"
else echo "(systemd-analyze/systemd fehlt – Prüfung der Unit-Syntax übersprungen)"; fi

# ---- 3. Einrichtung mit Attrappen
OUT=$T/out.log; : > "$OUT"; CALLS=$T/calls.log; : > "$CALLS"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
VCHK_BASE=$T/opt/videocheck; VCHK_UNIT_DIR=$T/units; VCHK_SOCK=$T/vc.sock; VCHK_CONF=$CONF_DIR/videocheck.conf; mkdir -p "$VCHK_UNIT_DIR"
RUN_MODE=systemd; HAS_SYSTEMD=1
dpkg() { echo "dpkg $*" >> "$CALLS"; return 0; }
install_quiet() { echo "apt $*" >> "$CALLS"; }
useradd() { echo "useradd $*" >> "$CALLS"; }
id() { if [ "${1:-}" = -u ] && [ "${2:-}" = gn-videocheck ]; then return 1; fi; command id "$@"; }
install() { local a=() m=''; while [ $# -gt 0 ]; do case "$1" in -o|-g) shift 2 ;; -m) m=$2; shift 2 ;; -d) a+=(-d); shift ;; *) a+=("$1"); shift ;; esac; done; command install ${m:+-m "$m"} "${a[@]}"; }
chown() { :; }
systemctl() { echo "systemctl $*" >> "$CALLS"; return 0; }
svc() { echo "svc $*" >> "$CALLS"; }
gn_libexec_install() { command install -m "$3" "${GN_MOD_DIR%/module}/libexec/$1" "$2"; }
MODEL_OK=1
curl() { local o='' a; while [ $# -gt 0 ]; do case "$1" in -o) o=$2; shift 2 ;; *) a=$1; shift ;; esac; done; echo "curl $a" >> "$CALLS"; printf 'modell-%s' "$(basename "$a")" > "$o"; }
sha256sum() { local f d; f=$(mktemp); cat > "$f"; d=$(head -c 40 "$f"); case "$d" in modell-*) if [ "$MODEL_OK" = 1 ]; then case "$d" in *yunet*) echo "$VCHK_YUNET_SHA256  -" ;; *) echo "$VCHK_SFACE_SHA256  -" ;; esac; else echo "ffff  -"; fi ;; *) command sha256sum < "$f" ;; esac; rm -f "$f"; }
python3() {   # nur venv/Version werden attrappiert; alles andere ist das echte python3
    case "$*" in
        "-m venv "*) echo "venv $3" >> "$CALLS"; mkdir -p "$3/bin"; printf '#!/bin/sh\necho "pip $*" >> "%s"\n' "$CALLS" > "$3/bin/pip"; printf '#!/bin/sh\nexit 0\n' > "$3/bin/python"; chmod 755 "$3/bin/pip" "$3/bin/python" ;;
        "-c import sys; print("*) echo 3.12 ;;
        *) command python3 "$@" ;;
    esac
}
VCHK_TEST_RC=0; vchk_test() { echo "selbsttest" >> "$CALLS"; return "$VCHK_TEST_RC"; }
VCHK_APACHE_CONF=$T/apache.conf
printf 'ServerTokens Prod\nHeader always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"\nProtocols http/1.1\n' > "$VCHK_APACHE_CONF"
APACHE_OK=1; apachectl() { echo "apachectl $*" >> "$CALLS"; [ "$APACHE_OK" = 1 ]; }

# falscher Modell-Hash → nichts installiert, Abbruch vor venv/Units
MODEL_OK=0; ( vchk_setup ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Modell mit falscher Prüfsumme → Einrichtung bricht ab (rc=$rc)"
[ ! -e "$VCHK_BASE/models/$VCHK_YUNET" ] && ! ls "$VCHK_BASE/models"/.dl.* >/dev/null 2>&1 && ! grep -q '^venv ' "$CALLS" && [ -z "$(ls "$VCHK_UNIT_DIR")" ]; t $(( $? == 0 )) "falscher Hash: keine Modelldatei, keine Reste, kein venv, keine Units"
grep -q 'falsche Prüfsumme' "$OUT"; t $(( $? == 0 )) "falscher Hash: klare Meldung"
MODEL_OK=1; : > "$CALLS"; : > "$OUT"
vchk_setup > "$T/setup.out" 2>&1; t $(( $? == 0 )) "Einrichtung läuft $(tail -3 "$T/setup.out"; tail -3 "$OUT")"
grep -q "^apt python3-venv tesseract-ocr tesseract-ocr-deu tesseract-ocr-eng$" "$CALLS" || grep -q '^dpkg -s tesseract-ocr-deu' "$CALLS"; t $(( $? == 0 )) "Pakete: python3-venv, tesseract-ocr (+ deu, eng)"
grep -q '^useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin gn-videocheck$' "$CALLS"; t $(( $? == 0 )) "eigener Systembenutzer ohne Anmeldung"
grep -q "^curl https://media.githubusercontent.com/media/opencv/opencv_zoo/$VCHK_ZOO_COMMIT/models/face_detection_yunet/$VCHK_YUNET$" "$CALLS" \
    && grep -q "^curl https://media.githubusercontent.com/media/opencv/opencv_zoo/$VCHK_ZOO_COMMIT/models/face_recognition_sface/$VCHK_SFACE$" "$CALLS"; t $(( $? == 0 )) "Modelle vom festen Commit (opencv_zoo)"
[ "$(stat -c %a "$VCHK_BASE/models/$VCHK_YUNET")" = 644 ] && [ -f "$VCHK_BASE/models/$VCHK_SFACE" ]; t $(( $? == 0 )) "Modelle installiert (0644)"
grep -q -- "^pip install -q --no-cache-dir --disable-pip-version-check --require-hashes --only-binary=:all: --no-deps -r $REPO/server/videocheck/requirements.txt$" "$CALLS"; t $(( $? == 0 )) "pip nur mit --require-hashes, nur Wheels, ohne Nachladen"
[ -f "$VCHK_BASE/venv/.gn-stempel" ] && [ ! -e "$VCHK_BASE/venv.new" ] && [ ! -e "$VCHK_BASE/venv.old" ]; t $(( $? == 0 )) "venv getauscht, Stempel gesetzt, keine Reste"
cmp -s "$PY" "$VCHK_BASE/ghostnode-videocheck.py" && [ "$(stat -c %a "$VCHK_BASE/ghostnode-videocheck.py")" = 644 ]; t $(( $? == 0 )) "Programm installiert (0644, nicht ausführbar)"
cmp -s "$VCHK_UNIT_DIR/ghostnode-videocheck.socket" <(vchk_socket_text) && cmp -s "$VCHK_UNIT_DIR/ghostnode-videocheck@.service" <(vchk_service_text) && [ "$(stat -c %a "$VCHK_UNIT_DIR/ghostnode-videocheck.socket")" = 644 ]; t $(( $? == 0 )) "Units geschrieben"
grep -q '^systemctl daemon-reload$' "$CALLS" && grep -q '^systemctl enable --now ghostnode-videocheck.socket$' "$CALLS" && grep -q '^selbsttest$' "$CALLS"; t $(( $? == 0 )) "Socket aktiviert, Selbsttest"
grep -q 'camera=(self)' "$VCHK_APACHE_CONF" && grep -q "<If \"%{REQUEST_URI} == '/alter18.php'\">" "$VCHK_APACHE_CONF" && grep -qxF 'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"' "$VCHK_APACHE_CONF" \
    && grep -q '^<Else>$' "$VCHK_APACHE_CONF" && grep -q '^ServerTokens Prod$' "$VCHK_APACHE_CONF"; t $(( $? == 0 )) "Apache: Kamera nur für alter18.php, sonst gesperrt (Rest unverändert)"
grep -q '^svc reload apache2$' "$CALLS"; t $(( $? == 0 )) "Apache neu geladen"
# idempotent
cp "$VCHK_APACHE_CONF" "$T/apache.1"; : > "$CALLS"
vchk_setup > /dev/null 2>&1
! grep -qE '^(venv|pip|curl|systemctl daemon-reload|apt |svc reload)' "$CALLS" && cmp -s "$T/apache.1" "$VCHK_APACHE_CONF"; t $(( $? == 0 )) "zweiter Lauf: kein Download, kein venv, keine Unit-/Apache-Änderung $(grep -E '^(venv|pip|curl|systemctl daemon|svc)' "$CALLS" | head -3 | tr '\n' ' ')"
grep -q '^systemctl enable --now ghostnode-videocheck.socket$' "$CALLS" && grep -q '^selbsttest$' "$CALLS"; t $(( $? == 0 )) "zweiter Lauf: Socket bleibt an, Selbsttest"
# neue Python-Version → venv neu
echo "$VCHK_REQ_SHA256 3.10" > "$VCHK_BASE/venv/.gn-stempel"; : > "$CALLS"; : > "$OUT"
! vchk_pyver_ok; t $(( $? == 0 )) "Stempel mit anderer Python-Version erkannt"
vchk_status > "$T/st.out" 2>&1; grep -q "passt nicht zur Python-Version des Systems (3.10 ≠ 3.12)" "$T/st.out"; t $(( $? == 0 )) "status meldet die Abweichung deutlich $(grep Python "$T/st.out")"
vchk_setup > /dev/null 2>&1
grep -q '^venv ' "$CALLS" && grep -q 'WARN Video-Hilfe: Python-Version geändert (3.10 → 3.12)' "$OUT"; t $(( $? == 0 )) "andere Python-Version → Hinweis + venv neu gebaut"
vchk_pyver_ok; t $(( $? == 0 )) "danach passt der Stempel"
# Apache: configtest schlägt fehl → Rückbau
printf 'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()"\n' > "$VCHK_APACHE_CONF"; cp "$VCHK_APACHE_CONF" "$T/apache.orig"
APACHE_OK=0; vchk_apache_migrate > /dev/null 2>&1; rc=$?
t $(( rc != 0 )) "Apache: configtest-Fehler gemeldet"
cmp -s "$T/apache.orig" "$VCHK_APACHE_CONF"; t $(( $? == 0 )) "Apache: configtest-Fehler → alter Stand zurück"
APACHE_OK=1
for kaputt in 'awk() { return 1; }' 'awk() { return 0; }' 'cp() { return 1; }'; do
    : > "$OUT"; ( eval "$kaputt"; vchk_apache_migrate ) >/dev/null 2>&1; rc=$?
    [ "$rc" != 0 ] && cmp -s "$T/apache.orig" "$VCHK_APACHE_CONF" && ! grep -q '^OK ' "$OUT" && grep -q '^WARN Apache' "$OUT"; t $(( $? == 0 )) "Apache: Schreibfehler ($kaputt) → alter Stand, keine OK-Meldung"
done
# Apache-Datei ganz ohne Permissions-Policy → ok statt Warnung, Datei unverändert, kein Neuladen
printf 'ServerTokens Prod\nProtocols http/1.1\n' > "$VCHK_APACHE_CONF"; cp "$VCHK_APACHE_CONF" "$T/apache.nopp"; : > "$CALLS"; : > "$OUT"
vchk_apache_migrate > "$T/nopp.out" 2>&1; rc=$?
t $(( rc == 0 )) "Apache ohne Permissions-Policy: kein Fehler (rc=$rc)"
cmp -s "$T/apache.nopp" "$VCHK_APACHE_CONF" && ! grep -q 'svc reload' "$CALLS" && ! grep -q 'WARN' "$OUT" "$T/nopp.out"; t $(( $? == 0 )) "Apache ohne Permissions-Policy: Datei unverändert, kein Neuladen, keine Warnung"
grep -q 'setzt sie selbst' "$OUT" "$T/nopp.out"; t $(( $? == 0 )) "Apache ohne Permissions-Policy: ok-Meldung"
# Selbsttest-Fehler bricht update nicht ab
VCHK_TEST_RC=1; ( vchk_auto ) > /dev/null 2>&1; t $(( $? == 0 )) "vchk_auto: Fehler brechen das Update nicht ab"; VCHK_TEST_RC=0
# aus / an
ARGS=(aus); : > "$CALLS"; cmd_videocheck > /dev/null 2>&1
grep -q "^VCHK_AUS='1'$" "$VCHK_CONF" && [ "$(stat -c %a "$VCHK_CONF")" = 600 ] && grep -q '^systemctl disable --now ghostnode-videocheck.socket$' "$CALLS"; t $(( $? == 0 )) "aus: Abwahl gemerkt (0600), Socket gestoppt"
: > "$CALLS"; vchk_setup > /dev/null 2>&1
grep -q '^systemctl disable --now ghostnode-videocheck.socket$' "$CALLS" && ! grep -q 'enable --now' "$CALLS" && ! grep -q '^curl' "$CALLS"; t $(( $? == 0 )) "update nach aus: bleibt aus"
ARGS=(an); : > "$CALLS"; cmd_videocheck > /dev/null 2>&1
! grep -q VCHK_AUS "$VCHK_CONF" && grep -q '^systemctl enable --now ghostnode-videocheck.socket$' "$CALLS"; t $(( $? == 0 )) "an: Abwahl entfernt, Socket an"
# ohne systemd
HAS_SYSTEMD=0; : > "$CALLS"; vchk_setup > /dev/null 2>&1; rc=$?
t $(( rc == 0 )) "ohne systemd: kein Abbruch"; [ ! -s "$CALLS" ]; t $(( $? == 0 )) "ohne systemd: nichts eingerichtet"; HAS_SYSTEMD=1
ARGS=(unsinn); ( cmd_videocheck ) > /dev/null 2>&1; grep -q 'DIE Aufruf: ghostnode videocheck' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
unset -f id install chown curl sha256sum python3 dpkg systemctl

# ---- 4. Einbindung
E="$REPO/server/ghostnode-root.sh"
grep -q '^gn_modul_ok 63-videocheck.sh && \. "\$GN_MOD_DIR/63-videocheck.sh"   # gn-videocheck$' "$E"; t $(( $? == 0 )) "Modul 63 wird geladen"
[ "$(grep -c 'want web && \[ "\$RUN_MODE" = systemd \] && vchk_auto' "$E")" = 2 ]; t $(( $? == 0 )) "install UND update richten die Video-Hilfe ein"
awk '/^    update\)/{u=1} u && /vchk_auto/{print; exit}' "$E" | grep -q vchk_auto; t $(( $? == 0 )) "update ruft vchk_auto"
grep -q '^  videocheck \[status|test|an|aus\]' "$E"; t $(( $? == 0 )) "Hilfe nennt videocheck"
grep -q 'motd videocheck sshkey' "$E" && grep -q 'compgen -W "status test an aus"' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung"
grep -q 'videocheck|video-hilfe) case "\$sub" in' "$REPO/server/lib/30-sperre.sh"; t $(( $? == 0 )) "Sperre: status/test nur lesen"
grep -q "C('videocheck-aus', 'system'" "$REPO/server/module/54-uikatalog.sh" && grep -q "gefahr=True, wort='AUS'" <(grep videocheck-aus "$REPO/server/module/54-uikatalog.sh"); t $(( $? == 0 )) "UI-Katalog: videocheck (aus mit Bestätigung)"
grep -q -- '--exclude=data/idcheck' "$REPO/server/libexec/ghostnode-backup.sh"; t $(( $? == 0 )) "Backup schließt data/idcheck (Kopien + Video-Bilder) aus"
grep -q "camera=(self)" "$REPO/server/module/04-web.sh"; t $(( $? == 0 )) "neue Einrichtungen (setup_web): Kamera nur für alter18.php"

[ ! -e "$REPO/server/libexec/__pycache__" ]; t $(( $? == 0 )) "kein __pycache__ in server/libexec (Root-Quelltext liest alle Dateien dort)"
echo "videocheck_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
