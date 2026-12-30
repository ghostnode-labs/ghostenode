# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-tts: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-tts (🔊 GhostTTS: eigener Sprach-Dienst mit piper-tts für den Vorlese-Übersetzer des Bots – Tests: tools/tests/tts_root_test.sh)
# Eigene Umsetzung (Einbindung). Gelesen, nichts übernommen: piper_tts/voice.py + http_server.py (piper-tts 1.9.2), MODEL_CARD-Dateien
# von rhasspy/piper-voices, systemd.socket(5) und systemd-socket-proxyd(8). piper-tts (GPL-3.0-or-later) läuft unverändert aus PyPI als
# eigenes Programm. Aufbau wie gn-translate (Modul 84); dessen Härtung (gtr_hardening) wird mitbenutzt.
#   Dienste  Start bei Bedarf: ghostnode-tts.socket (127.0.0.1:$GTTS_PORT) → ghostnode-tts.service (systemd-socket-proxyd, Ende nach
#            $GTTS_IDLE s Leerlauf) → ghostnode-tts-engine.service (127.0.0.1:$GTTS_PORT_INT, StopWhenUnneeded). Mit --dauerhaft oder ohne
#            proxyd: nur die Engine. Nie öffentlich, kein nginx. Geringe CPU-Priorität, damit Webseite und GhostLive nicht leiden.
#   Texte    stehen in KEINEM Protokoll und in keiner Datei (server/tts/start.py); Audio nur im Arbeitsspeicher; kein Core-Dump.
#   Netz     im Betrieb keins (IPAddressDeny=any, nur localhost); Telemetrie von onnxruntime abgeschaltet; Pakete und Stimmen nur bei
#            Einrichtung/Update, alles mit SHA-256.
#   Zugang   Schlüssel: $CONF_DIR/tts.env (0600 root) → bot.env des GhostBot, $GTTS_CONF_DIR/apikey (0600 root) → LoadCredential.
#   Befehl   ghostnode tts [status|install [--dauerhaft|--bei-bedarf]|update|check|test|stimmen [liste|add XX…|entfernen XX…]|logs|remove]
# Neue Version: requirements-<v>.txt neu erzeugen (Kopf der Datei), stimmen.txt prüfen (MODEL_CARD samt Basismodell), Summen hier eintragen.
GTTS_VERSION=1.9.2
GTTS_REQ_SHA256=7b55b079c680ccb89217e2d536dba6a7381283dbb89a42344dc7237d3c95f8b7
GTTS_VOICES_SHA256=535aa9ee8e4a06f2d18811fbb9e55587b125b0dd87380dc7eed05356b4b49dd3
GTTS_PORT=18172                                   # nur 127.0.0.1; diese Adresse steht in bot.env
GTTS_PORT_INT=18173                               # Engine hinter dem proxyd (nur beim Start bei Bedarf)
GTTS_IDLE=900
GTTS_DEFAULT_LANGS="de en fr"
GTTS_MEM_MB=1024                                  # gemessen: höchstens ~540 MB mit zwei Stimmen und den ungünstigsten Texten (ROOTSERVER.md)
GTTS_USER=gn-tts
GTTS_UNIT=ghostnode-tts
GTTS_DIR=${GTTS_DIR:-/opt/ghostnode/tts}
GTTS_DATA=${GTTS_DATA:-/var/lib/ghostnode-tts}
GTTS_CONF_DIR=${GTTS_CONF_DIR:-/etc/gn-tts}
GTTS_CONF=${GTTS_CONF:-$CONF_DIR/tts.conf}
GTTS_ENV=${GTTS_ENV:-$CONF_DIR/tts.env}
GTTS_UNIT_DIR=${GTTS_UNIT_DIR:-/etc/systemd/system}
GTTS_PROXYD=${GTTS_PROXYD:-/lib/systemd/systemd-socket-proxyd}
GTTS_PROXYD_ALT=${GTTS_PROXYD_ALT:-/usr/lib/systemd/systemd-socket-proxyd}
GTTS_PROTO=${GTTS_PROTO:-=https}
GTTS_RESERVE_KB=5242880                           # 5 GB müssen nach der Einrichtung frei bleiben
GTTS_VENV_KB=524288                               # venv samt pip-Arbeit
GTTS_WAIT=${GTTS_WAIT:-60}

gtts_src() { echo "${GTTS_SRC_DIR:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/tts}"; }
gtts_conf_val() { [ -f "$GTTS_CONF" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GTTS_CONF" | tail -n 1; }   # nur lesen, nie ausführen
gtts_env_val() { [ -f "$GTTS_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GTTS_ENV" | tail -n 1; }
gtts_installed() { [ -f "$GTTS_CONF" ] && [ -x "$GTTS_DIR/venv/bin/python" ]; }
gtts_mode() { local m; m=$(gtts_conf_val GTTS_MODE); printf '%s' "${m:-bedarf}"; }
gtts_langs() { local l; l=$(gtts_conf_val GTTS_LANGS); printf '%s' "${l:-$GTTS_DEFAULT_LANGS}"; }
gtts_list() { grep -v '^#' "$(gtts_src)/stimmen.txt"; }   # SPRACHE NAME DATEI BYTES SHA256 ADRESSE
gtts_all_langs() { gtts_list | awk '{print $1}' | sort -u | tr '\n' ' '; }
gtts_lines() { local l; for l in "$@"; do gtts_list | awk -v l="$l" '$1==l'; done; }
gtts_voice_name() { gtts_lines "$1" | awk 'NR==1 {print $2}'; }
gtts_norm_langs() {   # geprüft, ohne Doppelte, sortiert; unbekannt → Abbruch
    local l all out=''
    all=" $(gtts_all_langs) "
    for l in "$@"; do
        l=${l,,}
        [[ "$l" =~ ^[a-z]{2}$ ]] && [[ "$all" == *" $l "* ]] || die "Stimme „$l“ gibt es hier nicht. Möglich:$all"
        [[ " $out " == *" $l "* ]] || out="$out $l"
    done
    [ -n "$out" ] || die "Mindestens eine Stimme (ganz weg: ghostnode tts remove)."
    out=$(tr ' ' '\n' <<<"$out" | sed '/^$/d' | sort | tr '\n' ' ')
    printf '%s' "${out% }"
}
gtts_pins_ok() {
    local d f s; d=$(gtts_src)
    for f in "requirements-$GTTS_VERSION.txt:$GTTS_REQ_SHA256" "stimmen.txt:$GTTS_VOICES_SHA256"; do
        s=${f##*:}; f=$d/${f%%:*}
        [ -s "$f" ] && [ "$(sha256sum < "$f" | cut -d' ' -f1)" = "$s" ] || return 1
    done
    [ -s "$d/start.py" ]
}
gtts_venv_name() {   # Version, Sperrliste + Starter, Python-Version: jede Änderung ergibt ein neues venv
    local sum py
    sum=$({ echo "$GTTS_REQ_SHA256"; cat "$(gtts_src)/start.py"; } | sha256sum | cut -c1-8)
    py=$(python3 -c 'import sys; print("%d%d" % sys.version_info[:2])')
    printf 'venv-%s-%s-py%s' "$GTTS_VERSION" "$sum" "$py"
}
gtts_have_file() { [ -f "$GTTS_DATA/dateien/${2:0:12}-$1" ]; }   # DATEI SHA256
gtts_need_kb() {   # gtts_need_kb SPRACHE… → zusätzlich nötiger Platz in KB
    local lang name file size sha url kb=0
    [ -x "$GTTS_DIR/$(gtts_venv_name)/bin/python" ] || kb=$GTTS_VENV_KB
    while read -r lang name file size sha url; do
        gtts_have_file "$file" "$sha" || kb=$((kb + size / 1024))
    done < <(gtts_lines "$@")
    echo "$kb"
}
gtts_space_check() {
    local need free dir=$GTTS_DATA
    while [ ! -d "$dir" ]; do dir=$(dirname "$dir"); done
    need=$(gtts_need_kb "$@"); free=$(df -Pk "$dir" 2>/dev/null | awk 'NR==2 {print $4}')
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge $((need + GTTS_RESERVE_KB)) ] \
        || die "Zu wenig freier Platz für GhostTTS: nötig $((need / 1024)) MB und $((GTTS_RESERVE_KB / 1048576)) GB Reserve, frei $(( ${free:-0} / 1024 )) MB."
}
gtts_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostTTS braucht systemd."
    case "$(uname -m)" in x86_64|aarch64) ;; *) die "GhostTTS gibt es nur für x86_64/aarch64." ;; esac
    gtts_pins_ok || die "Sperrliste oder Stimmen-Liste fehlt oder wurde verändert ($(gtts_src)) – nichts geändert. Zuerst: ghostnode update"
    local minor; minor=$(python3 -c 'import sys; print(sys.version_info[0] * 100 + sys.version_info[1])' 2>/dev/null)
    [[ "$minor" =~ ^31[1-4]$ ]] || die "GhostTTS braucht Python 3.11 bis 3.14 (hier: $(python3 -V 2>/dev/null || echo keins))."
    python3 -c 'import ensurepip, venv' 2>/dev/null || install_quiet python3-venv || die "python3-venv fehlt."
}
gtts_venv() {
    local d src; d=$GTTS_DIR/$(gtts_venv_name); src=$(gtts_src)
    if [ ! -f "$d/.fertig" ]; then
        rm -rf "${d:?}"
        install -d -m 0755 "$GTTS_DIR"
        echo "  … Python-Pakete werden geladen und geprüft"
        python3 -I -m venv "$d" || die "GhostTTS: venv ließ sich nicht anlegen."
        "$d/bin/python" -I -m pip install -q --no-cache-dir --disable-pip-version-check --no-input --require-hashes --only-binary=:all: --no-deps \
            -r "$src/requirements-$GTTS_VERSION.txt" || { rm -rf "${d:?}"; die "GhostTTS: Pakete ließen sich nicht installieren (Prüfsumme/Netz) – nichts geändert."; }
        "$d/bin/python" -I -m compileall -q "$d/lib" >/dev/null 2>&1 || true
        install -m 0644 "$src/start.py" "$d/start.py" || die "GhostTTS: Starter ließ sich nicht ablegen."
        sync -f "$d" 2>/dev/null || true
        : > "$d/.fertig"
        ok "piper-tts $GTTS_VERSION installiert (Pakete mit SHA-256 geprüft)"
    fi
}
gtts_fetch() {   # gtts_fetch ADRESSE SHA256 ZIEL – erst nach passender Prüfsumme an den Platz
    local tmp
    [ -f "$3" ] && printf '%s  %s\n' "$2" "$3" | sha256sum -c --quiet - >/dev/null 2>&1 && return 0
    tmp=$(mktemp "$(dirname "$3")/.laden.XXXXXX") || return 1
    curl -fsSL --proto "$GTTS_PROTO" -m 1800 --retry 2 -o "$tmp" "$1" || { rm -f "$tmp"; warn "GhostTTS: $1 ließ sich nicht laden."; return 1; }
    printf '%s  %s\n' "$2" "$tmp" | sha256sum -c --quiet - >/dev/null 2>&1 || { rm -f "$tmp"; warn "GhostTTS: Prüfsumme stimmt NICHT: $1 – nichts übernommen."; return 1; }
    chmod 644 "$tmp"; mv -f "$tmp" "$3"
}
gtts_set_name() { gtts_lines "$@" | awk '{print $5}' | sha256sum | cut -c1-12; }
gtts_voice_set() {   # gtts_voice_set SPRACHE… → Ordner $GTTS_DATA/sets/<name> mit <xx>.onnx(.json) als Verweise auf geprüfte Dateien
    local set lang name file size sha url dst ext
    set=$GTTS_DATA/sets/$(gtts_set_name "$@")
    install -d -m 0755 "$GTTS_DATA" "$GTTS_DATA/sets" "$GTTS_DATA/dateien"
    rm -f "${GTTS_DATA:?}"/dateien/.laden.* 2>/dev/null || true
    rm -rf "${set:?}.neu"; install -d -m 0755 "$set.neu"
    while read -r lang name file size sha url; do
        dst=$GTTS_DATA/dateien/${sha:0:12}-$file
        [ -f "$dst" ] || echo "  … Stimme $name ($((size / 1048576)) MB)"
        gtts_fetch "$url" "$sha" "$dst" || { rm -rf "${set:?}.neu"; return 1; }
        case "$file" in *.onnx.json) ext=onnx.json ;; *) ext=onnx ;; esac
        ln -s "../../dateien/${dst##*/}" "$set.neu/$lang.$ext" || return 1
    done < <(gtts_lines "$@")
    sync -f "$set.neu" 2>/dev/null || true
    rm -rf "${set:?}"; mv -T "$set.neu" "$set"
}
gtts_link() { ln -sfn "$1" "$2.neu" && mv -T "$2.neu" "$2"; }   # ZIEL VERWEIS – atomar
gtts_prune() {   # alte venvs, Sätze und nicht mehr verlinkte Stimmen weg (nur nach erfolgreichem Start)
    local d keep f
    keep=$(readlink "$GTTS_DIR/venv" 2>/dev/null); for d in "$GTTS_DIR"/venv-*; do [ -d "$d" ] && [ "${d##*/}" != "$keep" ] && rm -rf "${d:?}"; done
    keep=$(readlink "$GTTS_DATA/voices" 2>/dev/null); for d in "$GTTS_DATA"/sets/*; do [ -d "$d" ] && [ "sets/${d##*/}" != "$keep" ] && rm -rf "${d:?}"; done
    for f in "$GTTS_DATA"/dateien/*; do
        [ -f "$f" ] || continue
        find "$GTTS_DATA/sets" -type l -lname "*/${f##*/}" 2>/dev/null | grep . >/dev/null || rm -f "${f:?}"
    done
    return 0
}
gtts_key_ensure() {   # vorhandenen Schlüssel behalten, sonst neu; nie auf dem Bildschirm
    local k; k=$(gtts_env_val GN_TTS_KEY)
    [ -n "$k" ] || k=$(cat "$GTTS_CONF_DIR/apikey" 2>/dev/null || true)
    [[ "$k" =~ ^[A-Za-z0-9]{40}$ ]] || k=$(rand 40)
    [ "${#k}" = 40 ] || die "GhostTTS: kein Schlüssel erzeugbar."
    install -d -m 0700 "$GTTS_CONF_DIR" || return 1
    ( umask 077; printf '%s\n' "$k" > "$GTTS_CONF_DIR/apikey" ) || return 1
    [ "$(cat "$GTTS_CONF_DIR/apikey" 2>/dev/null)" = "$k" ]
}
# shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
gtts_env_write() {
    local GN_TTS_URL="http://127.0.0.1:$GTTS_PORT" GN_TTS_KEY
    GN_TTS_KEY=$(cat "$GTTS_CONF_DIR/apikey") && [ -n "$GN_TTS_KEY" ] || return 1
    install -d -m 0750 "$CONF_DIR" && ( umask 077; save_kv "$GTTS_ENV" GN_TTS_URL GN_TTS_KEY ) || return 1
    [ "$(gtts_env_val GN_TTS_KEY)" = "$GN_TTS_KEY" ] && [ "$(gtts_env_val GN_TTS_URL)" = "$GN_TTS_URL" ]   # volle Platte: halb geschrieben
}

# ---- Werte für den GhostBot (bot.env): nur, was eingerichtet ist
gtts_bot_values() {   # setzt LIBRETRANSLATE_URL/KEY und TTS_URL/KEY (leer = Dienst fehlt); Namen der gesetzten in GTTS_BOT_VARS
    LIBRETRANSLATE_URL=""; LIBRETRANSLATE_KEY=""; TTS_URL=""; TTS_KEY=""; GTTS_BOT_VARS=()
    local f=${GTR_ENV:-$CONF_DIR/translate.env}
    if [ -f "$f" ]; then
        LIBRETRANSLATE_URL=$(sed -n "s/^GN_LIBRETRANSLATE_URL='\(.*\)'\$/\1/p" "$f" | tail -n 1)
        LIBRETRANSLATE_KEY=$(sed -n "s/^GN_LIBRETRANSLATE_KEY='\(.*\)'\$/\1/p" "$f" | tail -n 1)
    fi
    TTS_URL=$(gtts_env_val GN_TTS_URL); TTS_KEY=$(gtts_env_val GN_TTS_KEY)
    [ -n "$LIBRETRANSLATE_URL" ] && [ -n "$LIBRETRANSLATE_KEY" ] && GTTS_BOT_VARS+=(LIBRETRANSLATE_URL LIBRETRANSLATE_KEY)
    [ -n "$TTS_URL" ] && [ -n "$TTS_KEY" ] && GTTS_BOT_VARS+=(TTS_URL TTS_KEY)
    return 0
}
gtts_bot_refresh() {   # nur diese vier Zeilen der bot.env ersetzen (Rest bleibt), Bot nur bei Änderung neu starten; Werte nie ausgeben
    local f=$CONF_DIR/bot.env tmp v
    [ -f "$f" ] || return 0
    local LIBRETRANSLATE_URL LIBRETRANSLATE_KEY TTS_URL TTS_KEY; local -a GTTS_BOT_VARS
    gtts_bot_values
    tmp=$(mktemp "$f.XXXXXX") || { warn "bot.env ließ sich nicht schreiben – ghostnode bot"; return 0; }
    chmod 600 "$tmp"
    local rc=0 ganz=1
    grep -a -v -E '^(LIBRETRANSLATE_URL|LIBRETRANSLATE_KEY|TTS_URL|TTS_KEY)=' "$f" > "$tmp" || rc=$?   # 1 = nichts übrig; alles darüber ist ein Fehler (volle Platte)
    [ "$rc" -le 1 ] || ganz=0
    for v in "${GTTS_BOT_VARS[@]}"; do printf "%s='%s'\n" "$v" "${!v}" >> "$tmp" || ganz=0; done
    # vor dem Ersetzen: alle übrigen Zeilen und die neuen wirklich da?
    cmp -s <(awk '!/^(LIBRETRANSLATE_URL|LIBRETRANSLATE_KEY|TTS_URL|TTS_KEY)=/' "$f") <(awk '!/^(LIBRETRANSLATE_URL|LIBRETRANSLATE_KEY|TTS_URL|TTS_KEY)=/' "$tmp") || ganz=0
    for v in "${GTTS_BOT_VARS[@]}"; do grep -qxF "$v='${!v}'" "$tmp" || ganz=0; done
    [ "$ganz" = 1 ] || { rm -f "${tmp:?}"; warn "bot.env ließ sich nicht vollständig schreiben (Platte voll?) – sie bleibt unverändert. Danach: ghostnode bot"; return 0; }
    if cmp -s "$tmp" "$f"; then rm -f "${tmp:?}"; return 0; fi
    mv -f "$tmp" "$f"
    systemctl try-restart ghostnode-bot >/dev/null 2>&1 || true
    ok "GhostBot: Adressen der eigenen Dienste aktualisiert"
}

gtts_engine_unit_text() {   # gtts_engine_unit_text MODE
    local port=$GTTS_PORT; [ "$1" = bedarf ] && port=$GTTS_PORT_INT
    cat <<UNIT
# erzeugt von ghostnode-root.sh – GhostTTS (piper-tts), nur 127.0.0.1:$port
[Unit]
Description=GhostTTS (eigener Sprach-Dienst)
After=network.target
$([ "$1" = bedarf ] && echo "StopWhenUnneeded=yes")

[Service]
User=$GTTS_USER
Group=$GTTS_USER
Environment=ORT_DISABLE_TELEMETRY=1 OMP_NUM_THREADS=2 PYTHONDONTWRITEBYTECODE=1
Environment=GN_TTS_PORT=$port GN_TTS_VOICES=$GTTS_DATA/voices GN_TTS_CACHE=2 GN_TTS_THREADS=2
LoadCredential=apikey:$GTTS_CONF_DIR/apikey
ExecStart=$GTTS_DIR/venv/bin/python -I $GTTS_DIR/venv/start.py
ExecStartPost=/bin/sh -c 'i=0; while [ \$\$i -lt $((GTTS_WAIT * 4)) ]; do kill -0 \$\$MAINPID 2>/dev/null || exit 1; curl -sf -m 2 -o /dev/null http://127.0.0.1:$port/health && exit 0; sleep 0.25; i=\$\$((i+1)); done; exit 1'
TimeoutStartSec=$((GTTS_WAIT + 15))
Restart=on-failure
RestartSec=5
StandardOutput=null
StandardError=journal
$(gtr_hardening)
# wie bei GhostTranslate ohne MemoryDenyWriteExecute: die Rechenbibliothek von onnxruntime darf zur Laufzeit Code erzeugen
MemoryMax=${GTTS_MEM_MB}M
CPUQuota=200%
CPUWeight=50
Nice=5
TasksMax=64
LimitNOFILE=1024
$([ "$1" = dauerhaft ] && printf '\n[Install]\nWantedBy=multi-user.target\n')
UNIT
}
gtts_socket_unit_text() {
    cat <<UNIT
# erzeugt von ghostnode-root.sh – GhostTTS: Start bei Bedarf, nur 127.0.0.1:$GTTS_PORT
[Unit]
Description=GhostTTS (Anschluss)

[Socket]
ListenStream=127.0.0.1:$GTTS_PORT
Service=$GTTS_UNIT.service
Backlog=16
TriggerLimitIntervalSec=30
TriggerLimitBurst=10

[Install]
WantedBy=sockets.target
UNIT
}
gtts_proxy_unit_text() {
    cat <<UNIT
# erzeugt von ghostnode-root.sh – GhostTTS: reicht an die Engine weiter und endet nach $GTTS_IDLE s Leerlauf
[Unit]
Description=GhostTTS (Weiterleitung)
Requires=$GTTS_UNIT-engine.service
After=$GTTS_UNIT-engine.service

[Service]
DynamicUser=true
ExecStart=$GTTS_PROXYD --exit-idle-time=$GTTS_IDLE 127.0.0.1:$GTTS_PORT_INT
StandardOutput=null
StandardError=journal
$(gtr_hardening)
MemoryDenyWriteExecute=true
MemoryMax=64M
TasksMax=16
UNIT
}
gtts_units() {
    gtts_engine_unit_text "$1" > "$GTTS_UNIT_DIR/$GTTS_UNIT-engine.service" || return 1
    if [ "$1" = bedarf ]; then
        gtts_socket_unit_text > "$GTTS_UNIT_DIR/$GTTS_UNIT.socket" || return 1
        gtts_proxy_unit_text > "$GTTS_UNIT_DIR/$GTTS_UNIT.service" || return 1
    else rm -f "${GTTS_UNIT_DIR:?}/${GTTS_UNIT:?}.socket" "${GTTS_UNIT_DIR:?}/${GTTS_UNIT:?}.service"; fi
}
gtts_stop_units() { systemctl disable --now "$GTTS_UNIT.socket" >/dev/null 2>&1 || true; systemctl stop "$GTTS_UNIT.service" >/dev/null 2>&1 || true; systemctl disable --now "$GTTS_UNIT-engine.service" >/dev/null 2>&1 || true; }
gtts_start_units() {
    systemctl daemon-reload
    systemctl reset-failed "$GTTS_UNIT.socket" "$GTTS_UNIT.service" "$GTTS_UNIT-engine.service" >/dev/null 2>&1 || true
    if [ "$1" = bedarf ]; then systemctl enable --now "$GTTS_UNIT.socket" >/dev/null 2>&1
    else systemctl enable "$GTTS_UNIT-engine.service" >/dev/null 2>&1; systemctl restart "$GTTS_UNIT-engine.service"; fi
}
gtts_units_remove() { rm -f "${GTTS_UNIT_DIR:?}/${GTTS_UNIT:?}.socket" "${GTTS_UNIT_DIR:?}/${GTTS_UNIT:?}.service" "${GTTS_UNIT_DIR:?}/${GTTS_UNIT:?}-engine.service"; }

gtts_say() {   # gtts_say SPRACHE TEXT ZIEL → HTTP-Code; der Schlüssel geht nur über die Standardeingabe
    printf 'X-Api-Key: %s\n' "$(gtts_env_val GN_TTS_KEY)" | curl -s -o "$3" -m "$GTTS_WAIT" -w '%{http_code}' -H @- -H 'Content-Type: application/json' \
        --data-binary "{\"lang\":\"$1\",\"text\":\"$2\"}" "http://127.0.0.1:$GTTS_PORT/sprechen" 2>/dev/null || true
}
gtts_probe() {   # gtts_probe SPRACHE → 0 nur bei echtem WAV mit Ton; Grund in GTTS_WHY (nur feste Probesätze)
    local body code rc=0
    GTTS_WHY=''; body=$(mktemp) || return 1
    code=$(gtts_say "$1" "GhostNode 1 2 3" "$body")
    if [ "$code" != 200 ]; then GTTS_WHY="Code ${code:-000}"; rc=1
    elif [ "$(head -c 4 "$body")" != RIFF ] || [ "$(stat -c %s "$body")" -lt 8000 ]; then GTTS_WHY="Antwort ist keine brauchbare Audiodatei"; rc=1; fi
    rm -f "${body:?}"
    return "$rc"
}
gtts_smoke() { local l; for l in $(gtts_langs); do gtts_probe "$l" || return 1; done; }

gtts_user() {
    if ! id -u "$GTTS_USER" >/dev/null 2>&1; then
        install -d -m 0700 "$GTTS_CONF_DIR"; : > "$GTTS_CONF_DIR/benutzer-angelegt"
    fi
    svc_user "$GTTS_USER"
}
# Jeder Schritt prüft selbst: über „gtts_install || exit 1“ bzw. „( gtts_install ) || warn“ ist set -e hier abgeschaltet.
gtts_apply() {   # gtts_apply MODE SPRACHE… – Pakete, Stimmen, Dienste; bei Fehler Stand davor
    local mode=$1 oldvenv oldset oldconf='' GTTS_MODE GTTS_LANGS; shift
    gtts_space_check "$@"
    gtts_user
    gtts_venv
    gtts_voice_set "$@" || die "GhostTTS: Stimmen unvollständig – nichts geändert."
    gtts_key_ensure || die "GhostTTS: Schlüssel ließ sich nicht schreiben ($GTTS_CONF_DIR) – nichts geändert."
    oldvenv=$(readlink "$GTTS_DIR/venv" 2>/dev/null || true); oldset=$(readlink "$GTTS_DATA/voices" 2>/dev/null || true)
    [ -f "$GTTS_CONF" ] && oldconf=$(cat "$GTTS_CONF")
    # zuerst schreiben: scheitert das (volle Platte), laufen die bisherigen Dienste unberührt weiter
    gtts_env_write || die "GhostTTS: $GTTS_ENV ließ sich nicht schreiben – die Dienste bleiben unverändert."
    # shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
    GTTS_MODE=$mode
    # shellcheck disable=SC2034
    GTTS_LANGS="$*"
    if ! { install -d -m 0750 "$CONF_DIR" && ( umask 077; save_kv "$GTTS_CONF" GTTS_MODE GTTS_LANGS ) \
        && [ "$(gtts_conf_val GTTS_MODE)" = "$mode" ] && [ "$(gtts_conf_val GTTS_LANGS)" = "$*" ]; }; then
        [ -z "$oldconf" ] || printf '%s\n' "$oldconf" > "$GTTS_CONF"
        die "GhostTTS: $GTTS_CONF ließ sich nicht schreiben – die Dienste bleiben unverändert."
    fi
    gtts_stop_units
    if ! gtts_link "$(gtts_venv_name)" "$GTTS_DIR/venv" || ! gtts_link "sets/$(gtts_set_name "$@")" "$GTTS_DATA/voices" \
        || ! gtts_units "$mode" || ! gtts_start_units "$mode" || ! gtts_smoke; then
        gtts_stop_units
        if [ -n "$oldvenv" ] && [ -n "$oldset" ] && [ -n "$oldconf" ]; then
            gtts_link "$oldvenv" "$GTTS_DIR/venv"; gtts_link "$oldset" "$GTTS_DATA/voices"; printf '%s\n' "$oldconf" > "$GTTS_CONF"
            gtts_units "$(gtts_mode)" || die "GhostTTS: auch die alten Dienst-Dateien ließen sich nicht schreiben (Platte voll?) – danach: ghostnode tts update"
            local grund=${GTTS_WHY:-Dienst startet nicht}
            if gtts_start_units "$(gtts_mode)" && gtts_smoke; then die "GhostTTS: der neue Stand spricht nicht ($grund) – zurück auf den Stand davor, er läuft wieder (journalctl -u $GTTS_UNIT-engine)."; fi
            die "GhostTTS: der neue Stand spricht nicht ($grund), und auch der alte nicht – journalctl -u $GTTS_UNIT-engine"
        fi
        gtts_units_remove
        rm -f "${GTTS_CONF:?}" "${GTTS_ENV:?}" "${GTTS_DIR:?}/venv" "${GTTS_DATA:?}/voices"
        systemctl daemon-reload 2>/dev/null || true
        die "GhostTTS spricht nicht (${GTTS_WHY:-Dienst startet nicht}) – journalctl -u $GTTS_UNIT-engine; danach erneut: ghostnode tts install"
    fi
    gtts_prune
    ok "läuft auf 127.0.0.1:$GTTS_PORT ($([ "$mode" = bedarf ] && echo "Start bei Bedarf, Ende nach $((GTTS_IDLE / 60)) Minuten Leerlauf" || echo "dauerhaft")) – Stimmen: $*, höchstens $GTTS_MEM_MB MB"
    gtts_bot_refresh
}
gtts_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar, Stimmen bleiben
    local mode a
    mode=$(gtts_mode)
    for a in "${ARGS[@]}"; do [ "$a" = --dauerhaft ] && mode=dauerhaft; [ "$a" = --bei-bedarf ] && mode=bedarf; done
    step "🔊 GhostTTS – eigener Sprach-Dienst (piper-tts $GTTS_VERSION)"
    gtts_preflight
    if [ "$mode" = bedarf ] && [ ! -x "$GTTS_PROXYD" ]; then
        [ -x "$GTTS_PROXYD_ALT" ] && GTTS_PROXYD=$GTTS_PROXYD_ALT \
            || { mode=dauerhaft; warn "systemd-socket-proxyd fehlt – der Sprach-Dienst läuft dauerhaft."; }
    fi
    if ! gtts_installed; then need_port "$GTTS_PORT" systemd; [ "$mode" = bedarf ] && need_port "$GTTS_PORT_INT"; fi
    local langs
    # shellcheck disable=SC2046
    langs=$(gtts_norm_langs $(gtts_langs)) || die "GhostTTS: die gespeicherte Stimmen-Auswahl passt nicht zur Stimmen-Liste ($GTTS_CONF)."
    # shellcheck disable=SC2086
    gtts_apply "$mode" $langs
    declare -F gtr_installed >/dev/null && ! gtr_installed && warn "Zum Übersetzen fehlt noch: ghostnode translate install (ohne ihn geht nur Vorlesen ohne Übersetzung, z. B. de-de)."
    return 0
}
gtts_mb() { gtts_lines "$1" | awk '{s += $4} END {printf "%d", s / 1048576}'; }
gtts_voice_list() {
    local l have; have=" $(gtts_installed && gtts_langs || true) "
    echo "  Sprache  eingerichtet  Stimme                     Größe"
    for l in $(gtts_all_langs); do
        printf '  %-8s %-13s %-26s %4s MB\n' "$l" "$([[ "$have" == *" $l "* ]] && echo ja || echo -)" "$(gtts_voice_name "$l")" "$(gtts_mb "$l")"
    done
}
gtts_voice_cmd() {   # ghostnode tts stimmen [liste | add XX… | entfernen XX…]
    local sub=${1:-liste} l cur new want=()
    [ $# -gt 0 ] && shift
    case "$sub" in
        liste|list) gtts_voice_list; return 0 ;;
        add|dazu|remove|entfernen|weg) ;;
        *) die "Aufruf: ghostnode tts stimmen [liste|add XX…|entfernen XX…]" ;;
    esac
    gtts_installed || die "GhostTTS ist nicht eingerichtet – zuerst: ghostnode tts install"
    [ $# -gt 0 ] || die "Welche Sprache? Möglich: $(gtts_all_langs)"
    cur=$(gtts_langs)
    case "$sub" in
        add|dazu) # shellcheck disable=SC2046,SC2086
            new=$(gtts_norm_langs $cur "$@") || exit 1 ;;
        *)  gtts_norm_langs "$@" >/dev/null || exit 1
            for l in $cur; do [[ " ${*,,} " == *" $l "* ]] || want+=("$l"); done
            # shellcheck disable=SC2046
            new=$(gtts_norm_langs "${want[@]}") || exit 1 ;;
    esac
    [ "$new" != "$cur" ] || { ok "Nichts zu ändern (eingerichtet: $cur)."; return 0; }
    gtts_preflight
    step "🔊 GhostTTS: Stimmen $cur → $new"
    # shellcheck disable=SC2086
    gtts_apply "$(gtts_mode)" $new
}
gtts_status() {
    step "🔊 GhostTTS"
    gtts_installed || { warn "nicht eingerichtet – ghostnode tts install"; return 0; }
    local mode; mode=$(gtts_mode)
    ok "piper-tts $GTTS_VERSION · Stimmen: $(gtts_langs) · $([ "$mode" = bedarf ] && echo "Start bei Bedarf" || echo dauerhaft)"
    if [ "$mode" = bedarf ]; then
        is_active "$GTTS_UNIT.socket" && ok "Anschluss 127.0.0.1:$GTTS_PORT bereit" || warn "Anschluss aus – ghostnode tts update"
        is_active "$GTTS_UNIT-engine.service" && ok "Sprach-Dienst läuft gerade" || echo "  Sprach-Dienst schläft (startet bei der nächsten Anfrage)"
    else
        is_active "$GTTS_UNIT-engine.service" && ok "Sprach-Dienst läuft" || warn "Sprach-Dienst läuft nicht – journalctl -u $GTTS_UNIT-engine"
    fi
    declare -F gtr_installed >/dev/null && { gtr_installed && ok "Übersetzer (GhostTranslate) eingerichtet" || warn "Übersetzer fehlt – ghostnode translate install"; }
    return 0
}
gtts_listen_public() { ss -ltnH "( sport = :$GTTS_PORT or sport = :$GTTS_PORT_INT )" 2>/dev/null | awk '$4 !~ /^127\.0\.0\.1:/ {f=1} END {exit !f}'; }
gtts_check() {   # Selbsttest
    gtts_installed || return 0
    local code
    gtts_listen_public && fail "GhostTTS: lauscht NICHT nur auf 127.0.0.1 – ghostnode tts update" || ok "GhostTTS: nur auf 127.0.0.1"
    [ "$(stat -c %a "$GTTS_ENV" 2>/dev/null)" = 600 ] && [ "$(stat -c %a "$GTTS_CONF_DIR/apikey" 2>/dev/null)" = 600 ] \
        && ok "GhostTTS: Schlüssel nur für root und Dienst" || fail "GhostTTS: Rechte der Schlüsseldateien falsch – ghostnode tts update"
    grep -qx 'IPAddressDeny=any' "$GTTS_UNIT_DIR/$GTTS_UNIT-engine.service" 2>/dev/null && grep -qx 'StandardOutput=null' "$GTTS_UNIT_DIR/$GTTS_UNIT-engine.service" 2>/dev/null \
        && ok "GhostTTS: kein Netz nach außen, Ausgaben verworfen" || fail "GhostTTS: Dienst-Härtung fehlt – ghostnode tts update"
    if gtts_smoke; then ok "GhostTTS: spricht"; else fail "GhostTTS: spricht nicht (${GTTS_WHY:-keine Stimme}) – ghostnode tts test"; return 0; fi
    code=$(curl -s -o /dev/null -m "$GTTS_WAIT" -w '%{http_code}' -H 'Content-Type: application/json' --data-binary '{"lang":"de","text":"x"}' "http://127.0.0.1:$GTTS_PORT/sprechen" 2>/dev/null || true)
    [ "$code" = 403 ] && ok "GhostTTS: ohne Schlüssel keine Sprache" || fail "GhostTTS: ohne Schlüssel nutzbar (Code $code) – ghostnode tts update"
}
gtts_test() {   # Probeansage je Stimme mit Zeit (die erste enthält den Kaltstart)
    gtts_installed || die "GhostTTS ist nicht eingerichtet – zuerst: ghostnode tts install"
    local l s bad=0
    for l in $(gtts_langs); do
        s=$(date +%s%N)
        if gtts_probe "$l"; then ok "$l ($(gtts_voice_name "$l")): $(( ($(date +%s%N) - s) / 1000000 )) ms"
        else warn "$l: $GTTS_WHY"; bad=1; fi
    done
    [ "$bad" = 0 ]
}
gtts_remove() {
    local a ja=0 ans=''
    [ -f "$GTTS_CONF" ] || [ -d "$GTTS_DIR" ] || [ -d "$GTTS_DATA" ] || [ -d "$GTTS_CONF_DIR" ] || die "GhostTTS ist nicht eingerichtet."
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „ghostnode tts remove --ja“."
        read -r -p "  Sprach-Dienst samt Stimmen entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    step "🔊 GhostTTS entfernen"
    rm -f "${GTTS_ENV:?}"; gtts_bot_refresh   # zuerst: der Bot fragt nicht mehr
    gtts_stop_units
    gtts_units_remove; rm -f "${GTTS_CONF:?}"
    systemctl daemon-reload 2>/dev/null || true
    [ "$(basename "$GTTS_DIR")" = tts ] && rm -rf "${GTTS_DIR:?}"
    [ "$(basename "$GTTS_DATA")" = ghostnode-tts ] && rm -rf "${GTTS_DATA:?}"
    if [ -f "$GTTS_CONF_DIR/benutzer-angelegt" ] && id -u "$GTTS_USER" >/dev/null 2>&1; then userdel "$GTTS_USER" >/dev/null 2>&1 || warn "Benutzer $GTTS_USER ließ sich nicht entfernen."; fi
    [ "$(basename "$GTTS_CONF_DIR")" = gn-tts ] && rm -rf "${GTTS_CONF_DIR:?}"
    ok "GhostTTS entfernt – „ghostnode update“ richtet es nicht wieder ein."
}
cmd_tts() {   # ghostnode tts …
    local pos=() a lines=80 use="Aufruf: ghostnode tts [status|install [--dauerhaft|--bei-bedarf]|update|check|test|stimmen [liste|add XX…|entfernen XX…]|logs|remove] [--ja]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --zeilen=*) lines=${a#--zeilen=}; [[ "$lines" =~ ^[1-9][0-9]{0,3}$ ]] || die "--zeilen=ZAHL" ;;
            --ja|--dauerhaft|--bei-bedarf|--yes|-y) ;;
            -*) die "Unbekannte Option ($use)" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) gtts_status ;;
        install|an) gtts_install || exit 1 ;;
        update) gtts_installed || die "GhostTTS ist nicht eingerichtet – zuerst: ghostnode tts install"; gtts_install || exit 1 ;;
        check) gtts_installed || die "GhostTTS ist nicht eingerichtet."; gtts_check; [ "$FAILS" = 0 ] || exit 1 ;;
        test) gtts_test || exit 1 ;;
        stimmen|voices) gtts_voice_cmd "${pos[@]:1}" ;;
        logs) journalctl -u "$GTTS_UNIT-engine" -u "$GTTS_UNIT" -n "$lines" --no-pager ;;
        remove|entfernen) gtts_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-tts
