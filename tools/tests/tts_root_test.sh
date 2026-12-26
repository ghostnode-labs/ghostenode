#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2016,SC1111,SC2329,SC2015
# Tests für GhostTTS (Block „gn-tts“, server/module/87-tts.sh) und den Sprach-Dienst server/tts/start.py – nur mit Attrappen: venv/pip,
# systemctl, curl gegen den Dienst, ss und df sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc.
#   bash tools/tests/tts_root_test.sh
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
M=$GN_MOD_DIR/87-tts.sh
REAL=$SRV/tts
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(root_func save_kv)"
eval "$(grep -E '^rand\(\)' "$SRV/lib/40-konfig.sh")"
eval "$(root_func gtr_hardening)"
eval "$(root_block tts)"
declare -F cmd_tts gtts_install gtts_apply gtts_units gtts_remove gtts_check gtts_bot_values gtts_bot_refresh >/dev/null; ok_ "gn-tts-Block gefunden"

# ---- Festlegungen der echten Dateien
[[ "$GTTS_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && [ "$GTTS_PORT" = 18172 ] && [ "$GTTS_PORT_INT" = 18173 ]; ok_ "Version und Ports"
[ "$(grep -rhE '^[A-Z_]*PORT[A-Z_]*=1817[23]\b' "$GN_MOD_DIR" | wc -l)" = 2 ]; ok_ "Ports sonst nirgends vergeben"
GTTS_SRC_DIR=$REAL; gtts_pins_ok; ok_ "Sperrliste und Stimmen-Liste passen zu den Summen im Script"
awk '/^[A-Za-z0-9]/ {if (p != "" && !h) bad = p; p = $1; h = 0} /--hash=sha256:[0-9a-f]{64}/ {h = 1} END {if (!h) bad = p; if (bad != "") {print bad; exit 1}}' "$REAL/requirements-$GTTS_VERSION.txt" >/dev/null
ok_ "jedes Paket mit SHA-256"
grep -q "^piper-tts==$GTTS_VERSION " "$REAL/requirements-$GTTS_VERSION.txt"; ok_ "piper-tts in der Sperrliste"
awk '/^#/ || /^$/ {next}
     NF != 6 || $1 !~ /^[a-z][a-z]$/ || $3 !~ /^[A-Za-z_-]+-medium\.onnx(\.json)?$/ || $4 !~ /^[0-9]+$/ || $5 !~ /^[0-9a-f]+$/ || length($5) != 64 ||
     $6 !~ /^https:\/\/huggingface\.co\/rhasspy\/piper-voices\/resolve\/[0-9a-f]+\// {exit 1}
     {split($6, p, "/resolve/"); split(p[2], q, "/"); if (length(q[1]) != 40) exit 1; c[q[1]] = 1; n[$1]++}
     END {k = 0; for (x in c) k++; if (k != 1) exit 1; for (l in n) if (n[l] != 2) exit 1}' "$REAL/stimmen.txt"; ok_ "Stimmen-Liste: Form, ein fester Commit, je Sprache Modell und Beschreibung"
! grep -v '^#' "$REAL/stimmen.txt" | grep -qiE 'ryan|hfc|lessac|irina|ruslan|dfki'; ok_ "keine ausgeschlossenen Stimmen"
[ "$GTTS_DEFAULT_LANGS" = "de en fr" ] && [ "$(gtts_norm_langs fr DE en de)" = "de en fr" ]; ok_ "Standard: de, en, fr"
S=$REAL/start.py
"$PY" -I -c 'import ast, sys; ast.parse(open(sys.argv[1]).read())' "$S"; ok_ "start.py gültiges Python"
has "$S" 'logging.disable\(logging.CRITICAL\)' && has "$S" 'os.dup2\(null, 1\)' && has "$S" 'os.dup2\(null, 2\)' && hasf "$S" 'onnxruntime.disable_telemetry_events()' \
    && hasf "$S" '("127.0.0.1", port)' && ! grep -qE '^ +say[(].*(key|text)\b' "$S" && ! grep -v "wave.open(buf" "$S" | grep -qE "open\([^)]*['\"]w"; ok_ "Starter: Protokoll aus, Telemetrie aus, nur 127.0.0.1, schreibt keine Datei"

# ---- der Dienst selbst (echter HTTP-Server, Stimmen als Attrappe – ohne piper)
cat > "$T/dienst.py" <<'PY'
import importlib.util, json, os, sys, threading, urllib.request, urllib.error, io, wave
spec = importlib.util.spec_from_file_location("s", sys.argv[1]); s = importlib.util.module_from_spec(spec); spec.loader.exec_module(s)
folder = sys.argv[2]
for n in ("de.onnx", "de.onnx.json", "en.onnx", "fr.onnx.json", "xxx.onnx", "../x"):
    if "/" not in n: open(os.path.join(folder, n), "w").close()
assert sorted(s.installed(folder)) == ["de"], s.installed(folder)
assert s.clean("a [[ h @ ]] b\x00\x07\nc") == "a h @ b c"
assert "[[" not in s.clean("[[[[x]]]]")
seen = []
class V:
    folder = sys.argv[2]
    def speak(self, lang, text, gone=None):
        if lang not in s.installed(self.folder): return None
        if text == "boom": raise RuntimeError("geheimer Text")
        seen.append((lang, text))
        b = io.BytesIO()
        with wave.open(b, "wb") as w: w.setnchannels(1); w.setsampwidth(2); w.setframerate(8000); w.writeframes(b"\0\0" * 100)
        return b.getvalue()
said = []
s.say = said.append
srv = s.Server(("127.0.0.1", 0), "k" * 40, V())
threading.Thread(target=srv.serve_forever, daemon=True).start()
base = "http://127.0.0.1:%d" % srv.server_address[1]
def call(path, data=None, key="k" * 40):
    r = urllib.request.Request(base + path, data=None if data is None else (data if isinstance(data, bytes) else json.dumps(data).encode()), headers={"X-Api-Key": key})
    try:
        with urllib.request.urlopen(r, timeout=10) as x: return x.status, x.read(), x.headers.get("Content-Type")
    except urllib.error.HTTPError as e: return e.code, e.read(), ""
assert call("/health", key="")[0] == 200
assert call("/stimmen", key="")[0] == 403 and call("/sprechen", {"lang": "de", "text": "x"}, key="falsch")[0] == 403
assert json.loads(call("/stimmen")[1]) == {"sprachen": ["de"]}
c, b, k = call("/sprechen", {"lang": "de", "text": "Hallo [[x]] du"})
assert c == 200 and b[:4] == b"RIFF" and k == "audio/wav" and seen[-1] == ("de", "Hallo x du"), (c, seen)
assert call("/sprechen", {"lang": "ja", "text": "x"})[0] == 404
assert call("/sprechen", {"lang": "../de", "text": "x"})[0] == 400
assert call("/sprechen", {"lang": "de", "text": "a" * 601})[0] == 400
assert call("/sprechen", {"lang": "de", "text": "  "})[0] == 400
assert call("/sprechen", {"lang": "de", "text": 5})[0] == 400
assert call("/sprechen", b"{kaputt")[0] == 400
try: assert call("/sprechen", b"x" * 9000)[0] == 413
except (ConnectionError, urllib.error.URLError): pass
c, b, _ = call("/sprechen", {"lang": "de", "text": "boom"})
assert c == 500 and b"geheim" not in b and said[-1] == "Synthese-Fehler RuntimeError", (c, b, said)
assert not any("geheim" in x or "Hallo" in x for x in said)
srv.shutdown()
# Client schließt die Verbindung → die Synthese merkt es
import socket, time
state = {"gone": None}
class W(V):
    def speak(self, lang, text, gone=None):
        for _ in range(100):
            if gone(): state["gone"] = True; return None
            time.sleep(0.02)
        state["gone"] = False
        return V.speak(self, lang, text)
srv = s.Server(("127.0.0.1", 0), "k" * 40, W())
threading.Thread(target=srv.serve_forever, daemon=True).start()
body = json.dumps({"lang": "de", "text": "weg"}).encode()
c = socket.create_connection(("127.0.0.1", srv.server_address[1]))
c.sendall(b"POST /sprechen HTTP/1.1\r\nHost: x\r\nX-Api-Key: " + b"k" * 40 + b"\r\nContent-Length: %d\r\n\r\n" % len(body) + body)
time.sleep(0.2); c.close()
for _ in range(150):
    if state["gone"] is not None: break
    time.sleep(0.02)
assert state["gone"] is True, state
srv.shutdown()

# Stückelung und Grenzen mit einer Stimmen-Attrappe (ohne piper): je Rechenschritt höchstens MAX_PIECE Lautschrift-Zeichen
class Cfg: sample_rate = 1000
class P:
    config = Cfg()
    def __init__(self, sentences): self.sentences, self.sizes, self.text = sentences, [], None
    def phonemize(self, text): self.text = text; return self.sentences
    def phonemes_to_ids(self, ph): return list(ph)
    def phoneme_ids_to_audio(self, ids): self.sizes.append(len(ids)); return len(ids) * 10   # Anzahl Abtastwerte
def voices(p):
    v = s.Voices(folder, 1, 1); v.get = lambda lang: p; v.pcm = lambda audio: b"\1\0" * audio; return v
def seconds(b):
    with wave.open(io.BytesIO(b)) as w: return w.getnframes() / w.getframerate()
p = P([list("abcd " * 100), list("x" * 400)])
b = voices(p).speak("de", "hallo")
assert max(p.sizes) <= s.MAX_PIECE and len(p.sizes) > 3 and sum(p.sizes) >= 850, p.sizes
p = P([list("abcd " * 2000)]); b = voices(p).speak("de", "lang")
assert seconds(b) <= s.MAX_SECONDS and sum(p.sizes) < 4200, (seconds(b), sum(p.sizes))
p = P([list("abcd " * 2000)]); v = voices(p); s.MAX_COMPUTE, keep = 0, s.MAX_COMPUTE
assert len(p.sizes) <= 1 and v.speak("de", "x") is not None and len(p.sizes) <= 1, p.sizes
s.MAX_COMPUTE = keep
p = P([list("abcd " * 100)])
try: voices(p).speak("de", "x", lambda: len(p.sizes) >= 1); raise AssertionError("lief weiter")
except s.Gone: assert len(p.sizes) == 1
p = P([["a"]]); voices(p).speak("de", "Nummer 1234567890123456789, Jahr 2026, §§§§§§§§ Ende")
assert p.text == "Nummer 1 2 3 4 5 6 7 8 9 0 1 2, Jahr 2026, §§ Ende", p.text
print("ok")
PY
mkdir -p "$T/stimmen"; [ "$("$PY" -I "$T/dienst.py" "$S" "$T/stimmen" 2>"$T/dienst.err")" = ok ]; t $(( $? == 0 )) "Sprach-Dienst: Schlüssel, Grenzen, Abbruch, Stückelung, keine Texte in Meldungen ($(tail -n 3 "$T/dienst.err"))"
[ ! -s "$T/dienst.err" ]; ok_ "… nichts auf der Fehlerausgabe"

# ---- Attrappen
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"; BODIES=$T/bodies; : > "$BODIES"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; FAILS=$((FAILS + 1)); }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
is_active() { true; }
need_port() { echo "need_port $*" >> "$LOG"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }
FREE_KB=99999999
df() { echo "Filesystem 1024-blocks Used Available Capacity Mounted"; echo "/dev/vda 100000000 1 $FREE_KB 1% /"; }
python3() {
    if [ "${1:-} ${2:-} ${3:-}" = "-I -m venv" ]; then
        mkdir -p "$4/bin" "$4/lib"
        printf '#!/bin/sh\necho "venv-python $*" >> "%s"\n[ -f "%s/pip-fail" ] && case "$*" in *requirements*) exit 1 ;; esac\nexit 0\n' "$LOG" "$T" > "$4/bin/python"; chmod +x "$4/bin/python"
    else command python3 "$@"; fi
}
SMOKE=200; NOKEY=403; AUDIO=1
curl() {   # Downloads echt (file://), der Sprach-Dienst ist eine Attrappe
    local a url='' o=/dev/null prev='' data='' hdr=''
    for a in "$@"; do
        case "$prev" in -o) o=$a ;; --data-binary) data=$a ;; -H) [ "$a" = @- ] && hdr=$(cat) ;; esac
        case "$a" in file://*|http://*) url=$a ;; esac
        prev=$a
    done
    [[ "$url" == file://* ]] && { command curl "$@"; return; }
    echo "curl $*" >> "$LOG"; printf '%s|%s\n' "$hdr" "$data" >> "$BODIES"
    local code=$SMOKE
    [ -n "$hdr" ] || code=$NOKEY
    if [ "$o" != /dev/null ]; then
        if [ "$AUDIO" = 1 ]; then { printf 'RIFF'; head -c 9000 /dev/zero; } > "$o"; else echo '{"error":"x"}' > "$o"; fi
    fi
    printf '%s' "$code"
}
SS_ADDR=127.0.0.1; ss() { echo "LISTEN 0 32 $SS_ADDR:18172 0.0.0.0:*"; }

# Stimmen-Liste für den Test: echte Zeilen-Form, winzige Dateien über file://
SRCD=$T/src; mkdir -p "$SRCD" "$T/rel"; cp "$REAL"/requirements-*.txt "$REAL/start.py" "$SRCD/"
: > "$SRCD/stimmen.txt"
for l in de en fr uk; do
    for e in onnx onnx.json; do
        echo "stimme $l $e" > "$T/rel/${l}_XX-test-medium.$e"
        echo "$l ${l}_XX-test-medium ${l}_XX-test-medium.$e 104857600 $(sha256sum "$T/rel/${l}_XX-test-medium.$e" | cut -d' ' -f1) file://$T/rel/${l}_XX-test-medium.$e" >> "$SRCD/stimmen.txt"
    done
done
GTTS_SRC_DIR=$SRCD; GTTS_PROTO='=file'; GTTS_VOICES_SHA256=$(sha256sum "$SRCD/stimmen.txt" | cut -d' ' -f1)
GTTS_DIR=$T/opt/tts; GTTS_DATA=$T/var/ghostnode-tts; GTTS_CONF_DIR=$T/x/gn-tts; GTTS_UNIT_DIR=$T/systemd
GTTS_CONF=$CONF_DIR/tts.conf; GTTS_ENV=$CONF_DIR/tts.env; GTTS_PROXYD=/bin/true; GTTS_WAIT=5
GTR_ENV=$CONF_DIR/translate.env
mkdir -p "$GTTS_UNIT_DIR" "$T/x"
APP_USER=www-data; HAS_SYSTEMD=1; ARGS=(); FAILS=0
gtr_installed() { [ -f "$GTR_ENV" ]; }
run() { : > "$OUT"; ( set -Eeuo pipefail; "$@" ) > "$T/stdout" 2>&1; }
id() { if [ "${1:-}" = -u ] && [ "${2:-}" = gn-tts ]; then [ -e "$T/user-da" ]; else command id "$@"; fi; }
svc_user() { echo "svc_user $*" >> "$LOG"; : > "$T/user-da"; }
userdel() { echo "userdel $*" >> "$LOG"; rm -f "$T/user-da"; }

run cmd_tts; t $(( $? == 0 )) "status ohne Einrichtung"
run gtts_voice_cmd liste; t $(( $? == 0 )) "Stimmenliste ohne Einrichtung"

# ---- bot.env ohne Dienste: nichts wird hinzugefügt
printf "DISCORD_TOKEN='t'\nNEXUS_BASE='x'\n" > "$CONF_DIR/bot.env"; VORHER=$(cat "$CONF_DIR/bot.env"); run gtts_bot_refresh; [ "$(cat "$CONF_DIR/bot.env")" = "$VORHER" ]; ok_ "bot.env ohne Dienste unverändert"

# ---- Fehlerfälle: nichts bleibt
FREE_KB=4000000; run gtts_install; t $(( $? != 0 )) "Plattenmangel: Abbruch"; [ ! -e "$GTTS_DIR" ] && [ ! -e "$GTTS_ENV" ]; ok_ "… ohne Änderung"; FREE_KB=99999999
echo x >> "$SRCD/requirements-$GTTS_VERSION.txt"; run gtts_install; t $(( $? != 0 )) "veränderte Sperrliste: Abbruch"; has "$OUT" 'Sperrliste oder Stimmen-Liste' && [ ! -e "$GTTS_DIR" ]; ok_ "… nichts installiert"
cp "$REAL/requirements-$GTTS_VERSION.txt" "$SRCD/"
: > "$T/pip-fail"; run gtts_install; t $(( $? != 0 )) "pip scheitert: Abbruch"; [ -z "$(ls "$GTTS_DIR" 2>/dev/null)" ] && [ ! -e "$GTTS_ENV" ]; ok_ "… halbes venv entfernt"; rm -f "$T/pip-fail"
cp "$T/rel/fr_XX-test-medium.onnx" "$T/orig"; echo kaputt >> "$T/rel/fr_XX-test-medium.onnx"
run gtts_install; t $(( $? != 0 )) "falsche Stimmen-Summe: Abbruch"; has "$OUT" 'Prüfsumme stimmt NICHT' && [ ! -e "$GTTS_DATA/voices" ] && [ ! -e "$GTTS_ENV" ]; ok_ "… nichts aktiviert"
cp "$T/orig" "$T/rel/fr_XX-test-medium.onnx"
AUDIO=0; run gtts_install; t $(( $? != 0 )) "Dienst spricht nicht: Abbruch"
[ ! -e "$GTTS_CONF" ] && [ ! -e "$GTTS_ENV" ] && [ ! -e "$GTTS_DIR/venv" ] && [ -z "$(ls -A "$GTTS_UNIT_DIR")" ]; ok_ "… Ersteinrichtung lässt nichts zurück"; AUDIO=1

# ---- Einrichten
rm -rf "$GTTS_DIR"; rm -f "$T/user-da"; : > "$LOG"; : > "$BODIES"; run gtts_install; t $(( $? == 0 )) "install läuft durch ($(tail -n 3 "$OUT"))"
has "$OUT" 'ghostnode translate install'; ok_ "Hinweis auf den fehlenden Übersetzer"
has "$LOG" 'pip install .*--require-hashes .*--only-binary=:all: .*--no-deps -r .*/requirements-'; ok_ "pip nur mit Hashes"
has "$LOG" 'svc_user gn-tts' && has "$LOG" 'need_port 18172 systemd' && has "$LOG" 'need_port 18173'; ok_ "eigener Benutzer, Ports geprüft"
[ -f "$GTTS_DIR/venv/start.py" ] && [ "$(ls "$GTTS_DATA/voices" | wc -l)" = 6 ] && cmp -s "$GTTS_DATA/voices/de.onnx" "$T/rel/de_XX-test-medium.onnx"; ok_ "de, en, fr als <xx>.onnx + .json"
E=$GTTS_UNIT_DIR/ghostnode-tts-engine.service; P=$GTTS_UNIT_DIR/ghostnode-tts.service; K=$GTTS_UNIT_DIR/ghostnode-tts.socket
grep -qxF 'ListenStream=127.0.0.1:18172' "$K" && has "$P" 'exit-idle-time=900 127.0.0.1:18173' && grep -qxF 'StopWhenUnneeded=yes' "$E"; ok_ "Start bei Bedarf"
! grep -rq '0\.0\.0\.0' "$GTTS_UNIT_DIR" && ! grep -vE '^[[:space:]]*#' "$M" | grep -qE 'nginx|certbot|ufw|0\.0\.0\.0'; ok_ "nie öffentlich"
for l in 'StandardOutput=null' 'StandardError=journal' 'LimitCORE=0' 'IPAddressDeny=any' 'IPAddressAllow=localhost' 'NoNewPrivileges=true' 'ProtectSystem=strict' \
    'MemorySwapMax=0' 'CapabilityBoundingSet=' 'MemoryMax=1024M' 'CPUQuota=200%' 'CPUWeight=50' 'User=gn-tts' "LoadCredential=apikey:$GTTS_CONF_DIR/apikey"; do
    grep -qxF "$l" "$E" || t 0 "Unit: $l"
done; t 1 ""
hasf "$E" 'ORT_DISABLE_TELEMETRY=1' && ! grep -q ReadWritePaths "$E"; ok_ "keine Telemetrie, Dienst schreibt nichts"
KEY=$(cat "$GTTS_CONF_DIR/apikey"); [[ "$KEY" =~ ^[A-Za-z0-9]{40}$ ]] && [ "$(stat -c %a "$GTTS_CONF_DIR/apikey")" = 600 ] && [ "$(stat -c %a "$GTTS_ENV")" = 600 ]; ok_ "Schlüssel 0600"
! grep -qF "$KEY" "$OUT" "$T/stdout" "$LOG" "$GTTS_UNIT_DIR"/*; ok_ "Schlüssel nie in Ausgabe, Argumenten oder Units"
hasf "$BODIES" "X-Api-Key: $KEY|"; ok_ "Probe schickt den Schlüssel über stdin"
hasf "$CONF_DIR/bot.env" "TTS_URL='http://127.0.0.1:18172'" && hasf "$CONF_DIR/bot.env" "TTS_KEY='$KEY'" && hasf "$CONF_DIR/bot.env" "DISCORD_TOKEN='t'" && ! grep -q LIBRETRANSLATE "$CONF_DIR/bot.env" \
    && [ "$(stat -c %a "$CONF_DIR/bot.env")" = 600 ] && has "$LOG" 'try-restart ghostnode-bot'; ok_ "bot.env: nur eingerichtete Dienste, Rest bleibt, Bot neu gestartet"
printf "GN_LIBRETRANSLATE_URL='http://127.0.0.1:18170'\nGN_LIBRETRANSLATE_KEY='lkey'\nGN_DEEPL_KEY='geheim-deepl'\n" > "$GTR_ENV"; : > "$LOG"; run gtts_bot_refresh
hasf "$CONF_DIR/bot.env" "LIBRETRANSLATE_KEY='lkey'" && ! grep -q DEEPL "$CONF_DIR/bot.env" && [ "$(grep -c TTS_KEY "$CONF_DIR/bot.env")" = 1 ]; ok_ "… Übersetzer dazu, ohne DeepL, ohne Doppelte"
: > "$LOG"; run gtts_bot_refresh; ! has "$LOG" try-restart; ok_ "… unverändert: kein Neustart"
# volle Platte / Lesefehler: bot.env wird nie geleert oder gekürzt
cp "$CONF_DIR/bot.env" "$T/bot.voll"
for art in fehler kurz; do
    if [ "$art" = fehler ]; then grep() { case "$*" in *'LIBRETRANSLATE_URL|'*) return 2 ;; esac; command grep "$@"; }
    else grep() { case "$*" in *'-v -E ^(LIBRETRANSLATE_URL|'*) command grep "$@" | head -n 1; return 0 ;; esac; command grep "$@"; }; fi
    : > "$LOG"; run gtts_bot_refresh; unset -f grep
    cmp -s "$CONF_DIR/bot.env" "$T/bot.voll" && ! has "$LOG" try-restart && [ -z "$(find "$CONF_DIR" -name 'bot.env.*')" ]; ok_ "bot.env bleibt ganz bei Schreibfehler ($art)"
done
grep -q 'gtts_bot_values' "$GN_MOD_DIR/10-bot.sh" && grep -qF 'save_kv "$CONF_DIR/bot.env" "${GTTS_BOT_VARS[@]}"' "$GN_MOD_DIR/10-bot.sh"; ok_ "ghostnode bot schreibt die Werte mit"
[ "$(grep -c 'gtts_bot_refresh' "$GN_MOD_DIR/84-translate.sh")" = 2 ]; ok_ "Übersetzer ein/aus aktualisiert den Bot"

# ---- erneut: nichts neu laden
: > "$LOG"; mv "$T/rel" "$T/rel.weg"; run gtts_install; t $(( $? == 0 )) "update ohne erneutes Laden"
[ "$(cat "$GTTS_CONF_DIR/apikey")" = "$KEY" ] && ! has "$LOG" 'pip install'; ok_ "… Schlüssel und venv unverändert"; mv "$T/rel.weg" "$T/rel"

# ---- Stimmen
run gtts_voice_cmd add uk; t $(( $? == 0 )) "stimmen add uk"; [ "$(gtts_langs)" = "de en fr uk" ] && [ -e "$GTTS_DATA/voices/uk.onnx" ] && [ "$(ls "$GTTS_DATA/sets" | wc -l)" = 1 ]; ok_ "… dazu, alter Satz weg"
run gtts_voice_cmd add ja; t $(( $? != 0 )) "nicht angebotene Stimme abgelehnt"
run gtts_voice_cmd add '../x'; t $(( $? != 0 )) "Pfad abgelehnt"
run gtts_voice_cmd entfernen uk fr; t $(( $? == 0 )) "stimmen entfernen"
[ "$(gtts_langs)" = "de en" ] && [ "$(ls "$GTTS_DATA/dateien" | wc -l)" = 4 ]; ok_ "… Dateien der entfernten Stimmen gelöscht"
run gtts_voice_cmd entfernen de en; t $(( $? != 0 )) "nicht alle Stimmen entfernbar"
OLD=$(readlink "$GTTS_DATA/voices"); SMOKE=500; run gtts_voice_cmd add fr; t $(( $? != 0 )) "neuer Stand spricht nicht: Abbruch"
[ "$(readlink "$GTTS_DATA/voices")" = "$OLD" ] && [ "$(gtts_langs)" = "de en" ] && [ -e "$K" ]; ok_ "… alter Stand gilt wieder"; SMOKE=200

# ---- Schreibfehler brechen ab, auch auf dem Weg wie im Betrieb (cmd_tts ruft „gtts_install || exit 1“, das schaltet set -e ab)
eval "orig_$(declare -f save_kv)"
for f in tts.env tts.conf; do
    save_kv() { case "$1" in *"$FEHLT") return 1 ;; esac; orig_save_kv "$@"; }
    : > "$LOG"; OLD=$(readlink "$GTTS_DATA/voices"); FEHLT=$f; ARGS=(update); run cmd_tts; t $(( $? != 0 )) "$f nicht schreibbar: Abbruch"
    ! has "$LOG" 'systemctl (disable|stop|enable|restart)' && [ "$(readlink "$GTTS_DATA/voices")" = "$OLD" ]; ok_ "… die laufenden Dienste bleiben unberührt"
done
save_kv() { : > "$1"; }; ARGS=(update); run cmd_tts; t $(( $? != 0 )) "nur halb geschrieben (volle Platte): Abbruch"
save_kv() { orig_save_kv "$@"; }; run cmd_tts; t $(( $? == 0 )) "danach wieder in Ordnung"
eval "orig_$(declare -f gtts_units)"; : > "$T/n"
gtts_units() { echo x >> "$T/n"; [ "$(wc -l < "$T/n")" -gt 1 ] && orig_gtts_units "$@"; }
run cmd_tts; t $(( $? != 0 )) "Dienst-Dateien nicht schreibbar: Abbruch"; has "$OUT" 'DIE .*Stand davor'; ok_ "… zurück auf den alten Stand"
gtts_units() { orig_gtts_units "$@"; }
mv "$GTTS_CONF_DIR/apikey" "$T/apikey"; mkdir "$GTTS_CONF_DIR/apikey"; run cmd_tts; t $(( $? != 0 )) "Schlüsseldatei nicht schreibbar: Abbruch"
has "$OUT" 'DIE GhostTTS: .*[Ss]chlüssel'; ok_ "… mit Meldung"; rmdir "$GTTS_CONF_DIR/apikey"; mv "$T/apikey" "$GTTS_CONF_DIR/apikey"
eval "orig_$(declare -f gtts_norm_langs)"; gtts_norm_langs() { die "kaputte Liste"; }; run cmd_tts; t $(( $? != 0 )) "kaputte Stimmen-Auswahl: Abbruch"
gtts_norm_langs() { orig_gtts_norm_langs "$@"; }; ARGS=()

# ---- Selbsttest
( FAILS=0; : > "$OUT"; gtts_check; [ "$FAILS" = 0 ] ) >/dev/null 2>&1; ok_ "check: alles grün"
: > "$OUT"; ( SS_ADDR=0.0.0.0; gtts_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*NICHT nur auf 127.0.0.1'; ok_ "check: öffentlicher Anschluss fällt auf"
: > "$OUT"; ( NOKEY=200; gtts_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*ohne Schlüssel nutzbar'; ok_ "check: ohne Schlüssel nutzbar fällt auf"
: > "$OUT"; ( AUDIO=0; gtts_check ) >/dev/null 2>&1; has "$OUT" 'FAIL .*spricht nicht'; ok_ "check: stumme Antwort fällt auf"
run cmd_tts; t $(( $? == 0 )) "status unter set -e"
ARGS=(test); run cmd_tts; t $(( $? == 0 )) "test unter set -e"; ARGS=()
ARGS=(--dauerhaft); run gtts_install; [ ! -e "$K" ] && [ ! -e "$P" ] && grep -qxF 'WantedBy=multi-user.target' "$E" && hasf "$E" 'GN_TTS_PORT=18172'; ok_ "--dauerhaft: nur die Engine"
ARGS=(--bei-bedarf); run gtts_install; [ -e "$K" ]; ok_ "zurück auf Start bei Bedarf"; ARGS=()

# ---- Entfernen
run gtts_remove </dev/null; t $(( $? != 0 )) "remove ohne --ja: Abbruch"; [ -e "$GTTS_DIR/venv" ]; ok_ "… nichts gelöscht"
ARGS=(--ja); run gtts_remove; t $(( $? == 0 )) "remove --ja"
[ ! -e "$GTTS_DIR" ] && [ ! -e "$GTTS_DATA" ] && [ ! -e "$GTTS_CONF_DIR" ] && [ ! -e "$GTTS_CONF" ] && [ ! -e "$GTTS_ENV" ] && [ -z "$(ls -A "$GTTS_UNIT_DIR")" ]; ok_ "… alles weg"
! grep -q '^TTS_' "$CONF_DIR/bot.env" && hasf "$CONF_DIR/bot.env" "LIBRETRANSLATE_KEY='lkey'" && hasf "$CONF_DIR/bot.env" "DISCORD_TOKEN='t'"; ok_ "… aus der bot.env genommen"
has "$LOG" 'userdel gn-tts'; ok_ "… von uns angelegter Benutzer entfernt"

# ---- Einbindung
ROOT=$SRV/ghostnode-root.sh
grep -qF '"$CMD" = tts ] && continue' "$ROOT" && grep -qE '^    tts\) .*cmd_tts' "$ROOT" && grep -qF 'if gtts_installed; then ( gtts_install ) || warn' "$ROOT"; ok_ "Befehl, Argumente, ghostnode update"
grep -qF 'compgen -W "status install update check test stimmen logs remove"' "$ROOT"; ok_ "Vervollständigung"
grep -qF 'gtts_check' "$GN_MOD_DIR/28-check.sh"; ok_ "Teil von ghostnode check"
grep -qF 'tts|ghosttts|piper|vorlesen) echo tts' "$GN_MOD_DIR/73-update.sh"; ok_ "update-Namen"
CMD=tts; eval "$(root_func gn_lock_readonly)"
ARGS=(status); gn_lock_readonly && ARGS=(check) && gn_lock_readonly && ARGS=(stimmen) && gn_lock_readonly; ok_ "Lesendes ohne globale Sperre"
ARGS=(install); ! gn_lock_readonly && ARGS=(stimmen add) && ! gn_lock_readonly; ok_ "Änderungen mit Sperre"

# Python-Version: 3.11 bis 3.14 (Ubuntu 26.04 bringt 3.14 mit), andere mit klarer Meldung
eval "echt_$(declare -f python3)"
python3() { case "$*" in *'version_info[0] * 100'*) echo "$PYV" ;; *) echt_python3 "$@" ;; esac; }
for PYV in 311 312 313 314; do run gtts_preflight; t $(( $? == 0 )) "Python $PYV geht"; done
for PYV in 310 315 ''; do run gtts_preflight; t $(( $? != 0 )) "Python „$PYV“ abgelehnt"; has "$OUT" 'DIE .*braucht Python 3.11 bis 3.14'; ok_ "… mit Meldung"; done
eval "$(declare -f echt_python3 | sed '1s/echt_//')"

echo "GhostTTS (Root): $PASS bestanden, $FAILN fehlgeschlagen"
[ "$FAILN" = 0 ]
