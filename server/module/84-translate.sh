# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-translate: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-translate (🌍 GhostTranslate: eigener LibreTranslate nur auf 127.0.0.1 – Tests: tools/tests/translate_root_test.sh)
# Eigene Umsetzung (Einbindung). Gelesen, nichts übernommen: LibreTranslate 1.11.0 (app.py, main.py, default_values.py, init.py,
# api_keys.py, language.py), argos-translate-lt 1.12.1 (settings.py, translate.py, sbd.py, package.py), MiniSBD models.py,
# systemd-Doku zu systemd.socket(5) und systemd-socket-proxyd(8). LibreTranslate (AGPL-3.0) läuft unverändert aus PyPI.
#   Dienste  Start bei Bedarf: ghostnode-translate.socket (127.0.0.1:$GTR_PORT) → ghostnode-translate.service (systemd-socket-proxyd,
#            Ende nach $GTR_IDLE s Leerlauf) → ghostnode-translate-engine.service (127.0.0.1:$GTR_PORT_INT, StopWhenUnneeded).
#            Ohne proxyd oder mit --dauerhaft: nur die Engine, direkt auf $GTR_PORT. Nie öffentlich, kein nginx, keine Domain.
#   Texte    stehen in KEINEM Protokoll: Protokollierung im Starter aus (server/libretranslate/start.py), Ausgaben nach null, kein Core-Dump.
#   Netz     im Betrieb keins (IPAddressDeny=any, nur localhost); die Telemetrie von onnxruntime (an Microsoft) ist abgeschaltet
#            (ORT_DISABLE_TELEMETRY=1 + disable_telemetry_events im Starter); Pakete und Modelle nur bei Einrichtung/Update, alles mit SHA-256.
#   Zugang   API-Schlüssel (andere lokale Benutzer): $CONF_DIR/translate.env (0640 root:<Web-Benutzer>) für die Webseite,
#            $GTR_CONF_DIR/apikey (0600 root) → systemd LoadCredential für den Dienst.
#   Befehl   ghostnode translate [status|install [--dauerhaft|--bei-bedarf]|update|check|test|sprachen …|deepl [entfernen]|logs|remove [--ja]]
# Neue Version: requirements-<v>.txt und build-<v>.txt neu erzeugen (Kopf der Dateien), modelle.txt prüfen, Summen hier eintragen.
GTR_VERSION=1.11.0
GTR_REQ_SHA256=ad9d4632c8418f1c9d5711b315e38153415492dd8462fc8f26574f234a10c1f2
GTR_BUILD_SHA256=708d89a7bf84c525b9d23d9ecc212cd43ca75889027b5b33d27d5a4555a71255
GTR_MODELS_SHA256=9387a2f9ec633d38c5def5d7864c9e6a84b36fe20c041214a0d90084e9b26342
GTR_PORT=18170                                    # nur 127.0.0.1; diese Adresse kennt die Webseite
GTR_PORT_INT=18171                                # Engine hinter dem proxyd (nur beim Start bei Bedarf)
GTR_IDLE=900                                      # Sekunden Leerlauf bis zum Abschalten
GTR_DEFAULT_LANGS="de en fr"
GTR_CHAR_LIMIT=5000
GTR_USER=gn-libre
GTR_UNIT=ghostnode-translate
GTR_DIR=${GTR_DIR:-/opt/ghostnode/translate}
GTR_DATA=${GTR_DATA:-/var/lib/ghostnode-translate}
GTR_CONF_DIR=${GTR_CONF_DIR:-/etc/gn-translate}
GTR_CONF=${GTR_CONF:-$CONF_DIR/translate.conf}
GTR_ENV=${GTR_ENV:-$CONF_DIR/translate.env}
GTR_UNIT_DIR=${GTR_UNIT_DIR:-/etc/systemd/system}
GTR_PROXYD=${GTR_PROXYD:-/lib/systemd/systemd-socket-proxyd}
GTR_PROXYD_ALT=${GTR_PROXYD_ALT:-/usr/lib/systemd/systemd-socket-proxyd}
GTR_PROTO=${GTR_PROTO:-=https}
GTR_RESERVE_KB=5242880                            # 5 GB müssen nach der Einrichtung frei bleiben
GTR_VENV_KB=786432                                # venv samt pip-Arbeit
GTR_WAIT=${GTR_WAIT:-90}                          # Sekunden bis die Engine antworten muss

gtr_src() { echo "${GTR_SRC_DIR:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/libretranslate}"; }
gtr_conf_val() { [ -f "$GTR_CONF" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GTR_CONF" | tail -n 1; }   # nur lesen, nie ausführen
gtr_env_val() { [ -f "$GTR_ENV" ] || return 0; sed -n "s/^$1='\(.*\)'\$/\1/p" "$GTR_ENV" | tail -n 1; }
gtr_installed() { [ -f "$GTR_CONF" ] && [ -x "$GTR_DIR/venv/bin/python" ]; }
gtr_mode() { local m; m=$(gtr_conf_val GTR_MODE); printf '%s' "${m:-bedarf}"; }
gtr_langs() { local l; l=$(gtr_conf_val GTR_LANGS); printf '%s' "${l:-$GTR_DEFAULT_LANGS}"; }
gtr_models() { cat "$(gtr_src)/modelle.txt"; }
gtr_all_langs() { gtr_models | awk '$1=="satz" {print $2}' | sort -u | tr '\n' ' '; }
gtr_lines() {   # gtr_lines modell|satz SPRACHE… → Zeilen der Liste
    local art=$1 l; shift
    for l in "$@"; do gtr_models | awk -v a="$art" -v l="$l" '$1==a && $2==l'; done
}
gtr_norm_langs() {   # gtr_norm_langs SPRACHE… → geprüft, ohne Doppelte, sortiert, immer mit „en“; unbekannt → Abbruch
    local l all out=''
    all=" $(gtr_all_langs) "
    for l in "$@" en; do
        l=${l,,}
        [[ "$l" =~ ^[a-z]{2}$ ]] && [[ "$all" == *" $l "* ]] || die "Sprache „$l“ gibt es hier nicht. Möglich:$all"
        [[ " $out " == *" $l "* ]] || out="$out $l"
    done
    out=$(tr ' ' '\n' <<<"$out" | sed '/^$/d' | sort | tr '\n' ' ')
    printf '%s' "${out% }"
}
gtr_pins_ok() {   # Sperrlisten und Modell-Liste unverändert?
    local d f s; d=$(gtr_src)
    for f in "requirements-$GTR_VERSION.txt:$GTR_REQ_SHA256" "build-$GTR_VERSION.txt:$GTR_BUILD_SHA256" "modelle.txt:$GTR_MODELS_SHA256"; do
        s=${f##*:}; f=$d/${f%%:*}
        [ -s "$f" ] && [ "$(sha256sum < "$f" | cut -d' ' -f1)" = "$s" ] || return 1
    done
    [ -s "$d/start.py" ]
}
gtr_venv_name() {   # Version, Sperrliste + Starter, Python-Version: jede Änderung ergibt ein neues venv, das alte bleibt für den Rückweg
    local sum py
    sum=$({ echo "$GTR_REQ_SHA256"; cat "$(gtr_src)/start.py"; } | sha256sum | cut -c1-8)
    py=$(python3 -c 'import sys; print("%d%d" % sys.version_info[:2])')
    printf 'venv-%s-%s-py%s' "$GTR_VERSION" "$sum" "$py"
}
# MemoryMax in MB: Grundbedarf + Anteil der Modelle, die nach der Nutzung im Speicher bleiben (gemessen, siehe ROOTSERVER.md)
gtr_mem_mb() {   # gtr_mem_mb SPRACHE… → Grenze
    gtr_lines modell "$@" | awk '{s += $7} END {m = int(768 + s / 1048576 * 2); if (m < 1536) m = 1536; print int((m + 255) / 256) * 256}'
}
gtr_mem_use() { gtr_lines modell "$@" | awk '{s += $7} END {print int((270 + s / 1048576 * 1.7) / 50 + 1) * 50}'; }   # ungefähr belegt, alle geladen
gtr_free_kb() { df -Pk "${1}" 2>/dev/null | awk 'NR==2 {print $4}'; }
gtr_have_model() { [ -f "$GTR_DATA/packages/$1_$2-${3:0:8}/metadata.json" ]; }   # VON NACH SHA256
# shellcheck disable=SC2034
gtr_need_kb() {   # gtr_need_kb SPRACHE… → zusätzlich nötiger Platz in KB (Archiv + entpackt je fehlendem Modell, venv falls neu)
    local art lang from to ver size unp sha url kb=0
    [ -x "$GTR_DIR/$(gtr_venv_name)/bin/python" ] || kb=$GTR_VENV_KB
    while read -r art lang from to ver size unp sha url; do
        [ "$art" = modell ] || continue
        gtr_have_model "$from" "$to" "$sha" || kb=$((kb + (size + unp) / 1024))
    done < <(gtr_lines modell "$@")
    echo "$kb"
}
gtr_space_check() {   # gtr_space_check SPRACHE…
    local need free dir=$GTR_DATA
    while [ ! -d "$dir" ]; do dir=$(dirname "$dir"); done
    need=$(gtr_need_kb "$@"); free=$(gtr_free_kb "$dir")
    [[ "$free" =~ ^[0-9]+$ ]] && [ "$free" -ge $((need + GTR_RESERVE_KB)) ] \
        || die "Zu wenig freier Platz für GhostTranslate: nötig $((need / 1024)) MB und $((GTR_RESERVE_KB / 1048576)) GB Reserve, frei $(( ${free:-0} / 1024 )) MB."
}
gtr_ram_warn() {   # gtr_ram_warn SPRACHE…
    local mem total; mem=$(gtr_mem_mb "$@")
    total=$(awk '$1=="MemTotal:" {print int($2/1024)}' "${GTR_MEMINFO:-/proc/meminfo}" 2>/dev/null)
    if [ -n "$total" ] && [ "$mem" -gt $((total / 2)) ]; then warn "Der Übersetzer darf bis zu $mem MB nutzen – der Server hat nur $total MB."; fi
}
gtr_preflight() {
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "GhostTranslate braucht die Webseite auf diesem Server (Rolle / --skip=web)."
    [ "$HAS_SYSTEMD" = 1 ] || die "GhostTranslate braucht systemd."
    case "$(uname -m)" in x86_64|aarch64) ;; *) die "GhostTranslate gibt es nur für x86_64/aarch64." ;; esac
    gtr_pins_ok || die "Sperrliste oder Modell-Liste fehlt oder wurde verändert ($(gtr_src)) – nichts geändert. Zuerst: ghostnode update"
    local minor; minor=$(python3 -c 'import sys; print(sys.version_info[0] * 100 + sys.version_info[1])' 2>/dev/null)
    [[ "$minor" =~ ^31[1-4]$ ]] || die "GhostTranslate braucht Python 3.11 bis 3.14 (hier: $(python3 -V 2>/dev/null || echo keins))."
    python3 -c 'import ensurepip, venv' 2>/dev/null || install_quiet python3-venv || die "python3-venv fehlt."
}

gtr_venv() {   # venv je Version+Sperrliste; fertig erst mit Marke – eine laufende Version bleibt unberührt
    local d src; d=$GTR_DIR/$(gtr_venv_name); src=$(gtr_src)
    if [ ! -f "$d/.fertig" ]; then
        rm -rf "${d:?}"
        install -d -m 0755 "$GTR_DIR"
        echo "  … Python-Pakete werden geladen und geprüft (einige Minuten)"
        python3 -I -m venv "$d" || die "GhostTranslate: venv ließ sich nicht anlegen."
        "$d/bin/python" -I -m pip install -q --no-cache-dir --disable-pip-version-check --no-input --require-hashes --only-binary=:all: --no-deps \
            -r "$src/build-$GTR_VERSION.txt" || { rm -rf "${d:?}"; die "GhostTranslate: Bauwerkzeuge ließen sich nicht installieren – nichts geändert."; }
        "$d/bin/python" -I -m pip install -q --no-cache-dir --disable-pip-version-check --no-input --require-hashes --only-binary=:all: --no-binary=flask-swagger,langdetect,pysrt --no-build-isolation --no-deps \
            -r "$src/requirements-$GTR_VERSION.txt" || { rm -rf "${d:?}"; die "GhostTranslate: Pakete ließen sich nicht installieren (Prüfsumme/Netz) – nichts geändert."; }
        "$d/bin/python" -I -m compileall -q "$d/lib" >/dev/null 2>&1 || true   # später ist der Ordner schreibgeschützt
        install -m 0644 "$src/start.py" "$d/start.py" || die "GhostTranslate: Starter ließ sich nicht ablegen."
        sync -f "$d" 2>/dev/null || true   # erst alles auf der Platte, dann die Marke
        : > "$d/.fertig"
        ok "LibreTranslate $GTR_VERSION installiert (Pakete mit SHA-256 geprüft)"
    fi
}
gtr_fetch() {   # gtr_fetch ADRESSE SHA256 ZIEL – erst nach passender Prüfsumme an den Platz
    local tmp
    [ -f "$3" ] && printf '%s  %s\n' "$2" "$3" | sha256sum -c --quiet - >/dev/null 2>&1 && return 0   # schon geladen (abgebrochener Lauf)
    tmp=$(mktemp "$(dirname "$3")/.laden.XXXXXX") || return 1
    curl -fsSL --proto "$GTR_PROTO" -m 1800 --retry 2 -o "$tmp" "$1" || { rm -f "$tmp"; warn "GhostTranslate: $1 ließ sich nicht laden."; return 1; }
    printf '%s  %s\n' "$2" "$tmp" | sha256sum -c --quiet - >/dev/null 2>&1 || { rm -f "$tmp"; warn "GhostTranslate: Prüfsumme stimmt NICHT: $1 – nichts übernommen."; return 1; }
    chmod 644 "$tmp"; mv -f "$tmp" "$3"
}
GTR_UNZIP='import sys, zipfile, shutil, os
src, dst = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(src) as z:
    names = z.namelist()
    tops = {n.split("/", 1)[0] for n in names}
    if len(tops) != 1 or any(n.startswith("/") or ".." in n.split("/") for n in names): sys.exit("unerwarteter Inhalt")
    top = tops.pop()
    z.extractall(dst + ".neu")
os.rename(os.path.join(dst + ".neu", top), dst)
shutil.rmtree(dst + ".neu")
for root, dirs, files in os.walk(dst):
    os.chmod(root, 0o755)
    for f in files: os.chmod(os.path.join(root, f), 0o644)'
gtr_set_name() { gtr_lines modell "$@" | awk '{print $8}' | sha256sum | cut -c1-12; }
# shellcheck disable=SC2034   # nicht alle Felder der Liste werden gebraucht
gtr_models_set() {   # gtr_models_set SPRACHE… → Ordner $GTR_DATA/sets/<name> vollständig und geprüft (vorhandene Modelle verlinkt)
    local set tmp art lang from to ver size unp sha url m
    set=$GTR_DATA/sets/$(gtr_set_name "$@")
    install -d -m 0755 "$GTR_DATA" "$GTR_DATA/sets" "$GTR_DATA/laden"
    [ -f "$set/.fertig" ] && return 0
    rm -rf "${set:?}"; install -d -m 0755 "$set"
    rm -f "${GTR_DATA:?}"/laden/.laden.* 2>/dev/null || true   # halbe Downloads; geprüfte, fertige Dateien bleiben
    while read -r art lang from to ver size unp sha url; do
        [ "$art" = modell ] || continue
        m=${from}_$to-${sha:0:8}
        if gtr_have_model "$from" "$to" "$sha"; then
            cp -al "$GTR_DATA/packages/$m" "$set/$m" 2>/dev/null || cp -a "$GTR_DATA/packages/$m" "$set/$m" || return 1
            continue
        fi
        echo "  … Sprachmodell $from→$to ($((size / 1048576)) MB)"
        tmp=$GTR_DATA/laden/$m.argosmodel
        gtr_fetch "$url" "$sha" "$tmp" || return 1
        python3 -I -c "$GTR_UNZIP" "$tmp" "$set/$m" || { warn "GhostTranslate: Modell $from→$to ließ sich nicht entpacken."; return 1; }
    done < <(gtr_lines modell "$@")
    sync -f "$set" 2>/dev/null || true
    : > "$set/.fertig"
    rm -rf "${GTR_DATA:?}/laden"
}
# shellcheck disable=SC2034
gtr_sbd() {   # Satzgrenzen-Modelle dorthin, wo argostranslate sie sucht (XDG_DATA_HOME/argos-translate/minisbd) – sonst lädt es zur Laufzeit
    local art lang from to ver size unp sha url dst base=$GTR_DATA/home/.local/share/argos-translate/minisbd
    install -d -m 0755 "$base" "$GTR_DATA/home/.config/argos-translate" "$GTR_DATA/home/.local/cache/argos-translate/downloads"
    while read -r art lang from to ver size unp sha url; do
        [ "$art" = satz ] || continue
        dst=$base/${url##*/}
        [ -f "$dst" ] && printf '%s  %s\n' "$sha" "$dst" | sha256sum -c --quiet - >/dev/null 2>&1 && continue
        gtr_fetch "$url" "$sha" "$dst" || return 1
    done < <(gtr_lines satz "$@")
}
gtr_link() {   # gtr_link ZIEL VERWEIS – atomar
    ln -sfn "$1" "$2.neu" && mv -T "$2.neu" "$2"
}
gtr_prune() {   # alte venvs und Modell-Sätze weg (nur nach erfolgreichem Start)
    local d keep
    keep=$(readlink "$GTR_DIR/venv" 2>/dev/null); for d in "$GTR_DIR"/venv-*; do [ -d "$d" ] && [ "${d##*/}" != "$keep" ] && rm -rf "${d:?}"; done
    keep=$(readlink "$GTR_DATA/packages" 2>/dev/null); for d in "$GTR_DATA"/sets/*; do [ -d "$d" ] && [ "sets/${d##*/}" != "$keep" ] && rm -rf "${d:?}"; done
    rm -rf "${GTR_DATA:?}/laden"
    return 0
}
gtr_key_ensure() {   # vorhandenen Schlüssel behalten (translate.env oder Anmeldedatei), sonst neu; nie auf dem Bildschirm
    local k; k=$(gtr_env_val GN_LIBRETRANSLATE_KEY)
    [ -n "$k" ] || k=$(cat "$GTR_CONF_DIR/apikey" 2>/dev/null || true)
    [[ "$k" =~ ^[A-Za-z0-9]{40}$ ]] || k=$(rand 40)
    [ "${#k}" = 40 ] || die "GhostTranslate: kein Schlüssel erzeugbar."
    install -d -m 0700 "$GTR_CONF_DIR"
    ( umask 077; printf '%s\n' "$k" > "$GTR_CONF_DIR/apikey" )
}
gtr_env_set() {   # gtr_env_set NAME WERT – nur diese Zeile der translate.env ersetzen (leer = löschen), andere bleiben; 0640 root:<Web>
    local name=$1 val=$2 tmp rc=0 andere
    case "$val" in *"'"*|*$'\n'*) die "Ungültiger Wert für $name." ;; esac
    install -d -m 0750 "$CONF_DIR"; chown "root:$APP_USER" "$CONF_DIR" 2>/dev/null || true; chmod 750 "$CONF_DIR"
    tmp=$(mktemp "${GTR_ENV:?}.XXXXXX") || die "Kann $CONF_DIR nicht beschreiben – $GTR_ENV bleibt unverändert."
    chmod 600 "$tmp"
    if [ -f "$GTR_ENV" ]; then
        grep -a -v "^$name=" "$GTR_ENV" > "$tmp" || rc=$?   # 1 = keine andere Zeile; ab 2 Lese-/Schreibfehler (Platte voll)
        [ "$rc" -le 1 ] || { rm -f "${tmp:?}"; die "$GTR_ENV ließ sich nicht umschreiben (Platte voll?) – unverändert."; }
    fi
    if [ -n "$val" ]; then
        printf "%s='%s'\n" "$name" "$val" >> "$tmp" || { rm -f "${tmp:?}"; die "$GTR_ENV ließ sich nicht schreiben (Platte voll?) – unverändert."; }
    fi
    if [ ! -s "$tmp" ]; then   # löschen nur, wenn das Original nachweislich keine andere Zeile hat
        rm -f "${tmp:?}"
        [ -f "$GTR_ENV" ] || return 0
        rc=0; andere=$(grep -a -c -v "^$name=" "$GTR_ENV") || rc=$?
        { [ "$rc" -le 1 ] && [ "$andere" = 0 ]; } || die "$GTR_ENV ließ sich nicht umschreiben – unverändert."
        rm -f "${GTR_ENV:?}"; return 0
    fi
    chown "root:$APP_USER" "$tmp" 2>/dev/null || true; chmod 640 "$tmp"
    mv -f "$tmp" "$GTR_ENV" || { rm -f "${tmp:?}"; die "$GTR_ENV ließ sich nicht ersetzen – unverändert."; }
}

gtr_hardening() {
    cat <<EOF
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
PrivateDevices=true
ProtectProc=invisible
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectKernelLogs=true
ProtectControlGroups=true
ProtectClock=true
ProtectHostname=true
RestrictSUIDSGID=true
RestrictNamespaces=true
RestrictRealtime=true
LockPersonality=true
RemoveIPC=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
IPAddressDeny=any
IPAddressAllow=localhost
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
LimitCORE=0
MemorySwapMax=0
UMask=0077
EOF
}
gtr_engine_unit_text() {   # gtr_engine_unit_text MODE MEM_MB
    local port=$GTR_PORT; [ "$1" = bedarf ] && port=$GTR_PORT_INT
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostTranslate (LibreTranslate), nur 127.0.0.1:$port
[Unit]
Description=GhostTranslate (eigener LibreTranslate)
After=network.target
$([ "$1" = bedarf ] && echo "StopWhenUnneeded=yes")

[Service]
User=$GTR_USER
Group=$GTR_USER
Environment=HOME=$GTR_DATA/home XDG_DATA_HOME=$GTR_DATA/home/.local/share XDG_CONFIG_HOME=$GTR_DATA/home/.config XDG_CACHE_HOME=$GTR_DATA/home/.local/cache
Environment=ARGOS_PACKAGES_DIR=$GTR_DATA/packages ARGOS_DEVICE_TYPE=cpu ARGOS_CHUNK_TYPE=MINISBD ARGOS_INTRA_THREADS=2 ARGOS_DEBUG=0
Environment=ORT_DISABLE_TELEMETRY=1
Environment=LT_DISABLE_WEB_UI=true LT_DISABLE_FILES_TRANSLATION=true LT_SUGGESTIONS=false LT_METRICS=false LT_UPDATE_MODELS=false
Environment=LT_API_KEYS=true LT_UNDER_ATTACK=true LT_CHAR_LIMIT=$GTR_CHAR_LIMIT LT_BATCH_LIMIT=1 LT_ALTERNATIVES_LIMIT=0 LT_THREADS=2
Environment=OMP_NUM_THREADS=2 PYTHONDONTWRITEBYTECODE=1 GN_TRANSLATE_PORT=$port
LoadCredential=apikey:$GTR_CONF_DIR/apikey
ExecStart=$GTR_DIR/venv/bin/python -I $GTR_DIR/venv/start.py
ExecStartPost=/bin/sh -c 'i=0; while [ \$\$i -lt $((GTR_WAIT * 4)) ]; do kill -0 \$\$MAINPID 2>/dev/null || exit 1; curl -sf -m 2 -o /dev/null http://127.0.0.1:$port/health && exit 0; sleep 0.25; i=\$\$((i+1)); done; exit 1'
TimeoutStartSec=$((GTR_WAIT + 15))
Restart=on-failure
RestartSec=5
StandardOutput=null
StandardError=journal
$(gtr_hardening)
# bewusst OHNE MemoryDenyWriteExecute: oneDNN (Rechenkern von ctranslate2 auf AMD/ARM) erzeugt Code zur Laufzeit; mit dem Verbot rechnet
# ctranslate2 ohne Fehlermeldung weiter und liefert Unsinn (nachgestellt mit CT2_USE_MKL=0)
MemoryMax=${2}M
CPUQuota=200%
TasksMax=128
LimitNOFILE=1024
$([ "$1" = dauerhaft ] && printf '\n[Install]\nWantedBy=multi-user.target\n')
EOF
}
gtr_socket_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostTranslate: Start bei Bedarf, nur 127.0.0.1:$GTR_PORT
[Unit]
Description=GhostTranslate (Anschluss)

[Socket]
ListenStream=127.0.0.1:$GTR_PORT
Service=$GTR_UNIT.service
Backlog=32
TriggerLimitIntervalSec=30
TriggerLimitBurst=10

[Install]
WantedBy=sockets.target
EOF
}
gtr_proxy_unit_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – GhostTranslate: reicht an die Engine weiter und endet nach $GTR_IDLE s Leerlauf
[Unit]
Description=GhostTranslate (Weiterleitung)
Requires=$GTR_UNIT-engine.service
After=$GTR_UNIT-engine.service

[Service]
DynamicUser=true
ExecStart=$GTR_PROXYD --exit-idle-time=$GTR_IDLE 127.0.0.1:$GTR_PORT_INT
StandardOutput=null
StandardError=journal
$(gtr_hardening)
MemoryDenyWriteExecute=true
MemoryMax=64M
TasksMax=16
EOF
}
gtr_units() {   # gtr_units MODE MEM_MB
    if [ "$1" = bedarf ]; then
        gtr_engine_unit_text bedarf "$2" > "$GTR_UNIT_DIR/$GTR_UNIT-engine.service"
        gtr_socket_unit_text > "$GTR_UNIT_DIR/$GTR_UNIT.socket"
        gtr_proxy_unit_text > "$GTR_UNIT_DIR/$GTR_UNIT.service"
    else
        gtr_engine_unit_text dauerhaft "$2" > "$GTR_UNIT_DIR/$GTR_UNIT-engine.service"
        rm -f "${GTR_UNIT_DIR:?}/${GTR_UNIT:?}.socket" "${GTR_UNIT_DIR:?}/${GTR_UNIT:?}.service"
    fi
}
gtr_stop_units() { systemctl disable --now "$GTR_UNIT.socket" >/dev/null 2>&1 || true; systemctl stop "$GTR_UNIT.service" >/dev/null 2>&1 || true; systemctl disable --now "$GTR_UNIT-engine.service" >/dev/null 2>&1 || true; }
gtr_start_units() {   # gtr_start_units MODE
    systemctl daemon-reload
    systemctl reset-failed "$GTR_UNIT.socket" "$GTR_UNIT.service" "$GTR_UNIT-engine.service" >/dev/null 2>&1 || true
    if [ "$1" = bedarf ]; then systemctl enable --now "$GTR_UNIT.socket" >/dev/null 2>&1
    else systemctl enable "$GTR_UNIT-engine.service" >/dev/null 2>&1; systemctl restart "$GTR_UNIT-engine.service"; fi
}
gtr_api() {   # gtr_api PFAD [JSON-TEIL ohne Klammern] → HTTP-Code, Antwort in $GTR_BODY; Schlüssel nur über die Standardeingabe
    local path=$1 data=${2:-} key
    key=$(gtr_env_val GN_LIBRETRANSLATE_KEY)
    if [ -z "$data" ]; then curl -s -o "${GTR_BODY:-/dev/null}" -m "$GTR_WAIT" -w '%{http_code}' "http://127.0.0.1:$GTR_PORT$path" 2>/dev/null || true
    else printf '{%s,"api_key":"%s"}' "$data" "$key" | curl -s -o "${GTR_BODY:-/dev/null}" -m "$GTR_WAIT" -w '%{http_code}' -H 'Content-Type: application/json' --data-binary @- "http://127.0.0.1:$GTR_PORT$path" 2>/dev/null || true; fi
}
GTR_PLAUSIBEL='import json, re, sys
d = json.load(open(sys.argv[1], encoding="utf-8"))
t = d["translatedText"].strip()
if not t: sys.exit("leer")
w = re.findall(r"\w+", t.lower())
if any(w[i] == w[i + 1] == w[i + 2] for i in range(len(w) - 2)) or re.search(r"(.{1,8}?)\1{4,}", t): sys.exit("Wiederholung")
if sys.argv[2] and sys.argv[2] not in t.lower(): sys.exit("unerwartet")
print(t)'
gtr_probe() {   # gtr_probe VON NACH TEXT [muss-enthalten] → 0 nur bei brauchbarem INHALT; Ergebnis in GTR_OUT, Grund in GTR_WHY (nur Probesätze)
    local code json body rc=0
    GTR_OUT=''; GTR_WHY=''
    json=$(printf '%s' "$3" | python3 -I -c 'import json,sys; print(json.dumps(sys.stdin.read()))') || return 1
    body=$(mktemp) || return 1
    code=$(GTR_BODY=$body gtr_api /translate "\"q\":$json,\"source\":\"$1\",\"target\":\"$2\"")
    if [ "$code" != 200 ]; then GTR_WHY="Code ${code:-000}"; rc=1
    elif ! GTR_OUT=$(python3 -I -c "$GTR_PLAUSIBEL" "$body" "${4:-}" 2>/dev/null); then GTR_WHY="Ergebnis unbrauchbar (leer, Wiederholungen oder nicht erwartet)"; rc=1; fi
    rm -f "${body:?}"
    return "$rc"
}
gtr_lang_code() { if [ "$1" = zh ]; then echo zh-Hans; else echo "$1"; fi; }
gtr_smoke() {   # echte Probe-Übersetzung mit Inhaltsprüfung (weckt den Dienst): mit Deutsch en→de, sonst jedes Paar en→…
    local l n=0
    if [[ " $(gtr_langs) " == *" de "* ]]; then gtr_probe en de "Good morning" morgen; return; fi
    for l in $(gtr_langs); do
        [ "$l" = en ] && continue
        gtr_probe en "$(gtr_lang_code "$l")" "Good morning, how are you today?" || return 1
        n=$((n + 1))
    done
    [ "$n" -gt 0 ]
}

gtr_units_copy() {   # gtr_units_copy VON NACH – unsere drei Units, soweit vorhanden
    local u
    for u in "$GTR_UNIT.socket" "$GTR_UNIT.service" "$GTR_UNIT-engine.service"; do
        [ ! -f "$1/$u" ] || cp -p "$1/$u" "$2/$u"
    done
}
gtr_units_remove() { rm -f "${GTR_UNIT_DIR:?}/${GTR_UNIT:?}.socket" "${GTR_UNIT_DIR:?}/${GTR_UNIT:?}.service" "${GTR_UNIT_DIR:?}/${GTR_UNIT:?}-engine.service"; }
gtr_user() {   # Dienst-Benutzer; merken, ob WIR ihn angelegt haben (nur dann entfernt „remove“ ihn wieder)
    if ! id -u "$GTR_USER" >/dev/null 2>&1; then
        install -d -m 0700 "$GTR_CONF_DIR"; : > "$GTR_CONF_DIR/benutzer-angelegt"
    fi
    svc_user "$GTR_USER"
}
gtr_apply() {   # gtr_apply MODE SPRACHE… – Pakete, Modelle, Dienste; bei Fehler Stand davor
    local mode=$1 oldvenv oldset oldconf='' oldunits mem GTR_MODE GTR_LANGS; shift
    gtr_space_check "$@"
    gtr_ram_warn "$@"
    gtr_user
    gtr_venv
    gtr_models_set "$@" || die "GhostTranslate: Modelle unvollständig – nichts geändert."
    gtr_sbd "$@" || die "GhostTranslate: Satzgrenzen-Modelle unvollständig – nichts geändert."
    gtr_key_ensure
    oldvenv=$(readlink "$GTR_DIR/venv" 2>/dev/null || true); oldset=$(readlink "$GTR_DATA/packages" 2>/dev/null || true)
    [ -f "$GTR_CONF" ] && oldconf=$(cat "$GTR_CONF")
    # zuerst schreiben: scheitert das (volle Platte), laufen die bisherigen Dienste unberührt weiter
    gtr_env_set GN_LIBRETRANSLATE_URL "http://127.0.0.1:$GTR_PORT"
    gtr_env_set GN_LIBRETRANSLATE_KEY "$(cat "$GTR_CONF_DIR/apikey")"
    gtr_env_set GN_LIBRETRANSLATE_LANGS "$*"   # die Webseite bietet nur diese Zielsprachen an (liest die Datei, fragt den Dienst nicht)
    mem=$(gtr_mem_mb "$@")
    oldunits=$(mktemp -d) || die "Kein temporärer Ordner."
    gtr_units_copy "$GTR_UNIT_DIR" "$oldunits"
    gtr_stop_units
    gtr_link "$(gtr_venv_name)" "$GTR_DIR/venv" || die "GhostTranslate: Verweis auf das Programm ließ sich nicht setzen."
    gtr_link "sets/$(gtr_set_name "$@")" "$GTR_DATA/packages" || die "GhostTranslate: Verweis auf die Modelle ließ sich nicht setzen."
    # shellcheck disable=SC2034   # save_kv liest die Werte über den Namen
    GTR_MODE=$mode
    # shellcheck disable=SC2034
    GTR_LANGS="$*"
    install -d -m 0750 "$CONF_DIR"; ( umask 077; save_kv "$GTR_CONF" GTR_MODE GTR_LANGS )
    gtr_units "$mode" "$mem"
    if ! gtr_start_units "$mode" || ! gtr_smoke; then
        gtr_stop_units
        gtr_units_remove
        if [ -n "$oldvenv" ] && [ -n "$oldset" ] && [ -n "$oldconf" ]; then
            gtr_link "$oldvenv" "$GTR_DIR/venv"; gtr_link "$oldset" "$GTR_DATA/packages"; printf '%s\n' "$oldconf" > "$GTR_CONF"
            gtr_env_set GN_LIBRETRANSLATE_LANGS "$(gtr_langs)"
            gtr_units_copy "$oldunits" "$GTR_UNIT_DIR"; rm -rf "${oldunits:?}"
            local grund=${GTR_WHY:-Dienst startet nicht}
            if gtr_start_units "$(gtr_mode)" && gtr_smoke; then die "GhostTranslate: der neue Stand übersetzt nicht brauchbar ($grund) – zurück auf den Stand davor, er übersetzt wieder (journalctl -u $GTR_UNIT-engine)."; fi
            die "GhostTranslate: der neue Stand übersetzt nicht brauchbar ($grund), und auch der zurückgeholte alte Stand nicht – journalctl -u $GTR_UNIT-engine"
        fi
        # Ersteinrichtung: nichts zurücklassen, was nach „eingerichtet“ aussieht; die Webseite zeigt nicht auf einen Dienst, der nicht geht
        rm -rf "${oldunits:?}"; rm -f "${GTR_CONF:?}" "${GTR_DIR:?}/venv" "${GTR_DATA:?}/packages"
        systemctl daemon-reload 2>/dev/null || true
        gtr_env_set GN_LIBRETRANSLATE_URL ''; gtr_env_set GN_LIBRETRANSLATE_KEY ''; gtr_env_set GN_LIBRETRANSLATE_LANGS ''
        die "GhostTranslate übersetzt nicht brauchbar (${GTR_WHY:-Dienst startet nicht}) – journalctl -u $GTR_UNIT-engine; danach erneut: ghostnode translate install"
    fi
    rm -rf "${oldunits:?}"
    gtr_prune
    declare -F gtts_bot_refresh >/dev/null && gtts_bot_refresh   # 🔊 der GhostBot nutzt den Übersetzer zum Vorlesen (Block „gn-tts“)
    ok "läuft auf 127.0.0.1:$GTR_PORT ($([ "$mode" = bedarf ] && echo "Start bei Bedarf, Ende nach $((GTR_IDLE / 60)) Minuten Leerlauf" || echo "dauerhaft")) – Sprachen: $*, höchstens $mem MB"
}
gtr_install() {   # „install“ und „update“ (auch aus „ghostnode update“, nur wenn eingerichtet) – wiederholbar, Sprachen bleiben
    local mode a
    mode=$(gtr_mode)
    for a in "${ARGS[@]}"; do [ "$a" = --dauerhaft ] && mode=dauerhaft; [ "$a" = --bei-bedarf ] && mode=bedarf; done
    step "🌍 GhostTranslate – eigener Übersetzer (LibreTranslate $GTR_VERSION)"
    gtr_preflight
    if [ "$mode" = bedarf ] && [ ! -x "$GTR_PROXYD" ]; then
        [ -x "$GTR_PROXYD_ALT" ] && GTR_PROXYD=$GTR_PROXYD_ALT \
            || { mode=dauerhaft; warn "systemd-socket-proxyd fehlt – der Übersetzer läuft dauerhaft (belegt auch ohne Nutzung Speicher)."; }
    fi
    if ! gtr_installed; then need_port "$GTR_PORT" systemd; [ "$mode" = bedarf ] && need_port "$GTR_PORT_INT"; fi
    # shellcheck disable=SC2046
    gtr_apply "$mode" $(gtr_norm_langs $(gtr_langs))
}
gtr_mb() { gtr_lines modell "$1" | awk -v f="$2" '{s += $f} END {printf "%d", s / 1048576}'; }   # Feld 6 = Download, 7 = entpackt
gtr_lang_list() {
    local l have; have=" $(gtr_installed && gtr_langs || true) "
    echo "  Sprache  eingerichtet  Download  auf der Platte   (immer beide Richtungen über Englisch)"
    for l in $(gtr_all_langs); do
        [ "$l" = en ] && continue
        printf '  %-8s %-13s %5s MB  %8s MB\n' "$l" "$([[ "$have" == *" $l "* ]] && echo ja || echo -)" "$(gtr_mb "$l" 6)" "$(gtr_mb "$l" 7)"
    done
}
gtr_lang_cmd() {   # ghostnode translate sprachen [liste | add XX… | entfernen XX… ] [--ja]
    local sub=${1:-liste} a ja=0 ans='' l cur want_l=() new add=()
    [ $# -gt 0 ] && shift
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    case "$sub" in
        liste|list) gtr_lang_list; return 0 ;;
        add|dazu|remove|entfernen|weg) ;;
        *) die "Aufruf: ghostnode translate sprachen [liste|add XX…|entfernen XX…] [--ja]" ;;
    esac
    gtr_installed || die "GhostTranslate ist nicht eingerichtet – zuerst: ghostnode translate install"
    [ $# -gt 0 ] || die "Welche Sprache? Möglich: $(gtr_all_langs)"
    cur=$(gtr_langs)
    case "$sub" in
        add|dazu) # shellcheck disable=SC2046,SC2086
            new=$(gtr_norm_langs $cur "$@") || exit 1 ;;
        *)  gtr_norm_langs "$@" >/dev/null || exit 1
            for l in "$@"; do [ "${l,,}" = en ] && die "Englisch ist die Brücke aller Übersetzungen und bleibt."; done
            for l in $cur; do [[ " ${*,,} " == *" $l "* ]] || want_l+=("$l"); done
            # shellcheck disable=SC2046
            new=$(gtr_norm_langs "${want_l[@]}") || exit 1
            [ "$new" != en ] || die "Mindestens eine Sprache neben Englisch muss bleiben (ganz weg: ghostnode translate remove)." ;;
    esac
    [ "$new" != "$cur" ] || { ok "Nichts zu ändern (eingerichtet: $cur)."; return 0; }
    gtr_preflight
    for l in $new; do [[ " $cur " == *" $l "* ]] || add+=("$l"); done
    step "🌍 GhostTranslate: Sprachen $cur → $new"
    # shellcheck disable=SC2086
    echo "  Zusätzlicher Platz (Laden + Entpacken): $(( $(gtr_need_kb $new) / 1024 )) MB · es müssen $((GTR_RESERVE_KB / 1048576)) GB frei bleiben"
    for l in "${add[@]}"; do echo "    $l: $(gtr_mb "$l" 6) MB Download, $(gtr_mb "$l" 7) MB auf der Platte"; done
    # shellcheck disable=SC2086
    echo "  Arbeitsspeicher: Grenze $(gtr_mem_mb $cur) MB → $(gtr_mem_mb $new) MB · belegt mit allen Modellen etwa $(gtr_mem_use $new) MB (Schätzung)"
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „… --ja“."
        read -r -p "  Übernehmen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    # shellcheck disable=SC2086
    gtr_apply "$(gtr_mode)" $new
}
gtr_deepl() {   # ghostnode translate deepl [entfernen] – Schlüssel nur unsichtbar im Terminal; nie argv, Ausgabe oder Protokoll
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "Die Webseite läuft nicht auf diesem Server."
    case "${1:-}" in
        entfernen|remove) gtr_env_set GN_DEEPL_KEY ''; ok "DeepL-Schlüssel entfernt." ;;
        '') local k=''
            gtr_has_tty || die "Der Schlüssel wird nur im Terminal abgefragt – bitte selbst in einer SSH-Sitzung ausführen."
            echo "  DeepL SE (Deutschland; nutzt auch Amazon Web Services, US) – beim kostenlosen Tarif keine personenbezogenen Daten."
            IFS= read -r -s -p "  DeepL-API-Schlüssel (Eingabe unsichtbar): " k < "${GTR_TTY:-/dev/tty}" || k=''; echo
            [[ "$k" =~ ^[A-Za-z0-9_:.-]{20,120}$ ]] || die "Das sieht nicht wie ein DeepL-Schlüssel aus – nichts geändert."
            gtr_env_set GN_DEEPL_KEY "$k"; k=''
            ok "DeepL-Schlüssel gespeichert ($GTR_ENV, nur root und die Webseite)." ;;
        *) die "Aufruf: ghostnode translate deepl [entfernen] – den Schlüssel nie auf der Befehlszeile angeben." ;;
    esac
}
gtr_has_tty() { [ -t 0 ]; }
gtr_status() {
    step "🌍 GhostTranslate"
    [ -n "$(gtr_env_val GN_DEEPL_KEY)" ] && ok "DeepL-Schlüssel hinterlegt" || echo "  DeepL-Schlüssel: keiner (ghostnode translate deepl)"
    gtr_installed || { warn "eigener Übersetzer nicht eingerichtet – ghostnode translate install"; return 0; }
    local mode; mode=$(gtr_mode)
    ok "LibreTranslate $GTR_VERSION · Sprachen: $(gtr_langs) · $([ "$mode" = bedarf ] && echo "Start bei Bedarf" || echo dauerhaft)"
    if [ "$mode" = bedarf ]; then
        is_active "$GTR_UNIT.socket" && ok "Anschluss 127.0.0.1:$GTR_PORT bereit" || warn "Anschluss aus – ghostnode translate update"
        is_active "$GTR_UNIT-engine.service" && ok "Übersetzer läuft gerade" || echo "  Übersetzer schläft (startet bei der nächsten Anfrage)"
    else
        is_active "$GTR_UNIT-engine.service" && ok "Übersetzer läuft" || warn "Übersetzer läuft nicht – journalctl -u $GTR_UNIT-engine"
    fi
    [ "$(gtr_env_val GN_LIBRETRANSLATE_URL)" = "http://127.0.0.1:$GTR_PORT" ] && ok "Webseite kennt die Adresse" || warn "Adresse fehlt in $GTR_ENV – ghostnode translate update"
}
gtr_listen_public() { ss -ltnH "( sport = :$GTR_PORT or sport = :$GTR_PORT_INT )" 2>/dev/null | awk '$4 !~ /^127\.0\.0\.1:/ {f=1} END {exit !f}'; }
gtr_log_has() {   # gtr_log_has WORT → 0 = steht in einem Protokoll, 1 = nirgends, 2 = Journal nicht lesbar
    local n rc=0 hits j
    j=$(journalctl --since "-5 min" --no-pager 2>/dev/null) || rc=2
    n=$(grep -a -c -F -- "$1" <<<"$j") || true   # -c liest alles: kein SIGPIPE, kein übersehener Treffer
    [ "${n:-0}" = 0 ] || return 0
    hits=$(find "${GTR_LOG_DIR:-/var/log}" -type f -mmin -5 -exec grep -lsF -- "$1" {} + 2>/dev/null) || true   # nur gerade beschriebene Dateien
    [ -z "$hits" ] || return 0
    [ "$rc" = 0 ] || return 2
    return 1
}
gtr_check() {   # Selbsttest
    gtr_installed || return 0
    local code canary rc
    gtr_listen_public && fail "GhostTranslate: lauscht NICHT nur auf 127.0.0.1 – ghostnode translate update" || ok "GhostTranslate: nur auf 127.0.0.1"
    [ "$(stat -c %a "$GTR_ENV" 2>/dev/null)" = 640 ] && [ "$(stat -c %a "$GTR_CONF_DIR/apikey" 2>/dev/null)" = 600 ] \
        && ok "GhostTranslate: Schlüssel nur für root, Dienst und Webseite" || fail "GhostTranslate: Rechte der Schlüsseldateien falsch – ghostnode translate update"
    grep -qx 'IPAddressDeny=any' "$GTR_UNIT_DIR/$GTR_UNIT-engine.service" 2>/dev/null && grep -qx 'StandardOutput=null' "$GTR_UNIT_DIR/$GTR_UNIT-engine.service" 2>/dev/null \
        && ok "GhostTranslate: kein Netz nach außen, Ausgaben verworfen" || fail "GhostTranslate: Dienst-Härtung fehlt – ghostnode translate update"
    if gtr_smoke; then ok "GhostTranslate: übersetzt richtig"
    else fail "GhostTranslate: übersetzt nicht brauchbar (${GTR_WHY:-keine Sprache}) – ghostnode translate test"; return 0; fi
    canary=gnkanarie$(rand 16)
    gtr_probe en "$(gtr_first_lang)" "$canary house" || true
    code=$(printf '{"q":"x","source":"en","target":"de"}' | curl -s -o /dev/null -m "$GTR_WAIT" -w '%{http_code}' -H 'Content-Type: application/json' --data-binary @- "http://127.0.0.1:$GTR_PORT/translate" 2>/dev/null || true)
    [ "$code" = 400 ] || [ "$code" = 403 ] && ok "GhostTranslate: ohne Schlüssel keine Übersetzung" || fail "GhostTranslate: ohne Schlüssel nutzbar (Code $code) – ghostnode translate update"
    sleep "${GTR_LOG_DELAY:-1}"
    rc=0; gtr_log_has "$canary" || rc=$?
    case "$rc" in
        0) fail "GhostTranslate: der übersetzte Text steht in einem Protokoll – sofort: ghostnode translate remove" ;;
        1) ok "GhostTranslate: Probetext in keinem Protokoll" ;;
        *) warn "GhostTranslate: Journal nicht lesbar – Protokolle nicht vollständig geprüft." ;;
    esac
}
gtr_first_lang() { local l; for l in $(gtr_langs); do [ "$l" != en ] && { gtr_lang_code "$l"; return 0; }; done; echo en; }
gtr_test() {   # Probeübersetzung je Sprache hin und zurück, mit Inhaltsprüfung und Zeit (die erste enthält den Kaltstart)
    gtr_installed || die "GhostTranslate ist nicht eingerichtet – zuerst: ghostnode translate install"
    local l t must bad=0
    for l in $(gtr_langs); do
        [ "$l" = en ] && continue
        t=$(gtr_lang_code "$l"); must=''; [ "$l" != de ] || must=morgen
        if gtr_show en "$t" "Good morning, how are you today?" "$must"; then gtr_show "$t" en "$GTR_OUT" "" || bad=1
        else bad=1; fi
    done
    [ "$bad" = 0 ]
}
gtr_show() {   # gtr_show VON NACH TEXT MUSS → eine Zeile mit Ergebnis und Zeit
    local s
    s=$(date +%s%N)
    if gtr_probe "$1" "$2" "$3" "$4"; then s=$(( ($(date +%s%N) - s) / 1000000 )); ok "$1→$2: „$3“ → „$GTR_OUT“ ($s ms)"
    else s=$(( ($(date +%s%N) - s) / 1000000 )); warn "$1→$2: $GTR_WHY ($s ms)"; return 1; fi
}
gtr_remove() {   # Dienste, Programm, Modelle, Schlüssel und die Einträge der Webseite weg; der DeepL-Schlüssel bleibt
    local a ja=0 ans=''
    [ -f "$GTR_CONF" ] || [ -d "$GTR_DIR" ] || [ -d "$GTR_DATA" ] || [ -d "$GTR_CONF_DIR" ] || die "GhostTranslate ist nicht eingerichtet."   # auch nach abgebrochenem Lauf
    for a in "${ARGS[@]}"; do [ "$a" = --ja ] && ja=1; done
    if [ "$ja" != 1 ]; then
        [ -t 0 ] || die "Bitte im Terminal bestätigen oder „ghostnode translate remove --ja“."
        read -r -p "  Eigenen Übersetzer samt Modellen entfernen? (ja): " ans; [ "$ans" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    step "🌍 GhostTranslate entfernen"
    gtr_env_set GN_LIBRETRANSLATE_URL ''; gtr_env_set GN_LIBRETRANSLATE_KEY ''; gtr_env_set GN_LIBRETRANSLATE_LANGS ''   # zuerst: die Webseite fragt nicht mehr
    declare -F gtts_bot_refresh >/dev/null && gtts_bot_refresh
    gtr_stop_units
    gtr_units_remove; rm -f "${GTR_CONF:?}"
    systemctl daemon-reload 2>/dev/null || true
    [ "$(basename "$GTR_DIR")" = translate ] && rm -rf "${GTR_DIR:?}"
    [ "$(basename "$GTR_DATA")" = ghostnode-translate ] && rm -rf "${GTR_DATA:?}"
    if [ -f "$GTR_CONF_DIR/benutzer-angelegt" ] && id -u "$GTR_USER" >/dev/null 2>&1; then userdel "$GTR_USER" >/dev/null 2>&1 || warn "Benutzer $GTR_USER ließ sich nicht entfernen."; fi
    [ "$(basename "$GTR_CONF_DIR")" = gn-translate ] && rm -rf "${GTR_CONF_DIR:?}"
    ok "GhostTranslate entfernt – „ghostnode update“ richtet es nicht wieder ein."
}
cmd_translate() {   # ghostnode translate …
    local pos=() a lines=80 use="Aufruf: ghostnode translate [status|install [--dauerhaft|--bei-bedarf]|update|check|test|sprachen [liste|add XX…|entfernen XX…]|deepl [entfernen]|logs|remove] [--ja]"
    for a in "${ARGS[@]}"; do
        case "$a" in
            --zeilen=*) lines=${a#--zeilen=}; [[ "$lines" =~ ^[1-9][0-9]{0,3}$ ]] || die "--zeilen=ZAHL" ;;
            --ja|--dauerhaft|--bei-bedarf|--yes|-y) ;;
            -*) die "Unbekannte Option ($use)" ;;   # nie wiederholen: hier könnte ein Schlüssel stehen
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) gtr_status ;;
        install|an) gtr_install || exit 1 ;;
        update) gtr_installed || die "GhostTranslate ist nicht eingerichtet – zuerst: ghostnode translate install"; gtr_install || exit 1 ;;
        check) gtr_installed || die "GhostTranslate ist nicht eingerichtet."; gtr_check; [ "$FAILS" = 0 ] || exit 1 ;;
        test) gtr_test || exit 1 ;;
        sprachen|languages) gtr_lang_cmd "${pos[@]:1}" ;;
        deepl) [ "${#pos[@]}" -le 2 ] || die "$use"; gtr_deepl "${pos[1]:-}" ;;
        logs) journalctl -u "$GTR_UNIT-engine" -u "$GTR_UNIT" -n "$lines" --no-pager ;;
        remove|entfernen) gtr_remove ;;
        *) die "$use" ;;
    esac
}
# <<< gn-translate
