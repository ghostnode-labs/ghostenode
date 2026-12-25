#!/usr/bin/env bash
# shellcheck disable=SC2034,SC2016
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für den Block „gn-videodl“ (server/module/86-video-dl.sh) – nur Attrappen: systemctl/runuser/setup_ytdlp sind Platzhalter,
# alle Pfade in einem Wegwerf-Ordner (kein systemd, kein Netz). Aufruf: bash tools/tests/video_dl_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$HERE/../../server/module/86-video-dl.sh"; t $(( $? == 0 )) "bash -n 86-video-dl.sh"
has "$RSRC" '^gn_modul_ok 86-video-dl\.sh && \. "\$GN_MOD_DIR/86-video-dl\.sh"' && has "$RSRC" '^    video-dl\) \[ -f "\$CONF" \].*cmd_video_dl ;;'; t $(( $? == 0 )) "Modul geladen, Befehl verdrahtet"
[ "$(grep -cE '^        vdl_auto ' "$RSRC")" = 2 ]; t $(( $? == 0 )) "install und update legen den Timer an"
has "$HERE/../../server/libexec/ghostnode-backup.sh" '--exclude=data/video-dl '; t $(( $? == 0 )) "heruntergeladene Videos kommen nie ins Backup"

CONF_DIR=$T/etc; WEB_DIR=$T/web; APP_USER=www-test; HAS_SYSTEMD=1; VDL_UNIT_DIR=$T/systemd
mkdir -p "$WEB_DIR/tools" "$VDL_UNIT_DIR"; : > "$WEB_DIR/tools/video-dl.php"
eval "$(root_block videodl)"
declare -F vdl_auto vdl_service_text vdl_timer_text cmd_video_dl >/dev/null; t $(( $? == 0 )) "Block gefunden"
LOG=$T/log; : > "$LOG"
want() { [ "$1" = web ] && [ "${WEB:-1}" = 1 ]; }; systemctl() { echo "systemctl $*" >> "$LOG"; }; setup_ytdlp() { echo setup_ytdlp >> "$LOG"; return "${YRC:-0}"; }
warn() { echo "WARN $*" >> "$LOG"; }; die() { echo "DIE $*" >> "$LOG"; exit 1; }; is_active() { return 0; }; c_b=; c_0=

WEB=0 vdl_auto; t $(( $? == 0 )) "ohne Webseiten-Rolle: ok"
[ ! -e "$VDL_UNIT_DIR/ghostnode-video-dl.timer" ] && ! has "$LOG" setup_ytdlp; t $(( $? == 0 )) "ohne Webseiten-Rolle: kein Timer, kein yt-dlp"
vdl_auto; t $(( $? == 0 )) "vdl_auto"
has "$LOG" '^setup_ytdlp$'; t $(( $? == 0 )) "yt-dlp wird ohne Bot eingerichtet"
S=$VDL_UNIT_DIR/ghostnode-video-dl.service; TI=$VDL_UNIT_DIR/ghostnode-video-dl.timer
has "$S" "^User=www-test$" && has "$S" "^ExecStart=.*php $WEB_DIR/tools/video-dl\.php lauf$"; t $(( $? == 0 )) "Dienst läuft als Webseiten-Benutzer"
for k in NoNewPrivileges=true ProtectSystem=strict ProtectHome=true PrivateTmp=true PrivateDevices=true CapabilityBoundingSet= "ReadWritePaths=$WEB_DIR/data"; do has "$S" "^$k\$"; t $(( $? == 0 )) "Härtung $k"; done
! grep -qiE 'password|passwort|EnvironmentFile|cookie' "$S"; t $(( $? == 0 )) "keine Zugangsdaten in der Dienst-Datei"
has "$TI" '^OnUnitInactiveSec=1min$' && has "$LOG" 'systemctl enable --now ghostnode-video-dl.timer'; t $(( $? == 0 )) "Minuten-Timer eingeschaltet"
: > "$LOG"; YRC=1 vdl_auto; t $(( $? == 0 )) "yt-dlp nicht ladbar: bricht nicht ab"; has "$LOG" '^WARN .*yt-dlp' && [ -e "$TI" ]; t $(( $? == 0 )) "… Warnung, Timer bleibt"

# Netz: private Netze gesperrt, localhost frei, private DNS-Server erlaubt
has "$S" '^IPAddressDeny=10\.0\.0\.0/8 172\.16\.0\.0/12 192\.168\.0\.0/16 100\.64\.0\.0/10 169\.254\.0\.0/16 ' && ! grep -E '^IPAddressDeny=.*(127\.|::1| localhost| any)' "$S"; t $(( $? == 0 )) "private Netze gesperrt, localhost frei"
printf 'nameserver 127.0.0.53\nnameserver 192.168.1.1\nnameserver 172.20.0.2\nnameserver 172.200.0.1\nnameserver 9.9.9.9\nnameserver fd00::53\nnameserver 10.0.0.1;rm\n' > "$T/resolv"
out=$(VDL_RESOLV=$T/resolv vdl_netz_text | grep '^IPAddressAllow=' | cut -d= -f2 | tr '\n' ' ')
[ "$out" = "192.168.1.1 172.20.0.2 fd00::53 " ]; t $(( $? == 0 )) "private DNS-Server erlaubt, sonst nichts ($out)"

# yt-dlp und Deno (Block „gn-musik“): nur mit passender Prüfsumme, kein Selbst-Update, Fehler lassen die alte Version
(
    eval "$(root_block musik)"; eval "$(root_func sha256_ok)"
    B=$T/bin; mkdir -p "$B" "$T/web-dl"; YTDLP_BIN=$B/yt-dlp; DENO_BIN=$B/deno
    printf '#!/bin/sh\n[ "$1" = -U ] && touch %s/selbstupdate\necho 2026.12.12\n' "$T" > "$T/web-dl/yt-dlp"
    printf '#!/bin/sh\necho "deno 2.9.10"\n' > "$T/web-dl/deno"
    python3 -I -c 'import sys,zipfile; zipfile.ZipFile(sys.argv[1],"w").write(sys.argv[2],"deno")' "$T/web-dl/deno.zip" "$T/web-dl/deno"
    SUM=$(sha256sum "$T/web-dl/yt-dlp" | cut -d' ' -f1); DSUM=$(sha256sum "$T/web-dl/deno.zip" | cut -d' ' -f1)
    gh_latest() { echo 2026.12.12; }; step() { :; }; ok() { :; }; uname() { echo x86_64; }; chown() { :; }; ffmpeg() { :; }
    curl() { local o= u=; while [ $# -gt 0 ]; do case "$1" in -o) o=$2; shift ;; -m) shift ;; http*) u=$1 ;; esac; shift; done
        echo "curl $u" >> "$LOG"; [ "${NETZ:-1}" = 1 ] || return 22
        case "$u" in */SHA2-256SUMS) printf '%s  yt-dlp.exe\n%s  yt-dlp\n' 0000 "$SUM" ;; */yt-dlp) cp "$T/web-dl/yt-dlp" "$o" ;; *.zip) cp "$T/web-dl/deno.zip" "$o" ;; esac; }
    fail=0; c() { [ "$1" = 0 ] || { echo "✖ $2"; fail=$((fail + 1)); }; n=$((n + 1)); }; n=0
    DENO_SHA256_X86_64=$DSUM
    : > "$LOG"; setup_ytdlp; c $? "Erstinstallation"
    cmp -s "$T/web-dl/yt-dlp" "$YTDLP_BIN" && [ "$(stat -c %a "$YTDLP_BIN")" = 755 ] && [ "$(deno_version)" = 2.9.10 ] && [ "$(stat -c %a "$DENO_BIN")" = 755 ]; c $? "yt-dlp und Deno liegen geprüft da"
    has "$LOG" 'releases/download/2026\.12\.12/SHA2-256SUMS' && has "$LOG" 'deno/releases/download/v2\.9\.10/deno-x86_64-unknown-linux-gnu\.zip'; c $? "feste Ausgabe samt Prüfsummen-Liste"
    : > "$LOG"; setup_ytdlp; ! has "$LOG" '/yt-dlp$' && ! has "$LOG" '\.zip' && [ ! -e "$T/selbstupdate" ]; c $? "schon aktuell: nichts geladen, nie Selbst-Update"
    cp "$YTDLP_BIN" "$T/alt"; printf 'boese\n' > "$T/web-dl/yt-dlp"; SUM=$(printf '%064d' 1); : > "$LOG"; setup_ytdlp >/dev/null
    cmp -s "$T/alt" "$YTDLP_BIN" && has "$LOG" 'WARN yt-dlp: Prüfsumme falsch' && [ ! -e "$YTDLP_BIN.new" ]; c $? "falsche Prüfsumme: alte Version bleibt"
    NETZ=0 setup_ytdlp >/dev/null; c $? "ohne Netz: vorhandene Version wird weiter genutzt"
    rm -f "$YTDLP_BIN"; : > "$LOG"; ! setup_ytdlp >/dev/null 2>&1 && [ ! -e "$YTDLP_BIN" ]; c $? "Erstinstallation mit falscher Prüfsumme: nichts abgelegt, nichts ausgeführt"
    printf '#!/bin/sh\necho "deno 1.0.0"\n' > "$DENO_BIN"; DENO_SHA256_X86_64=$SUM; : > "$LOG"; ! setup_deno && [ "$(deno_version)" = 1.0.0 ] && has "$LOG" 'WARN Deno: Prüfsumme falsch'; c $? "Deno mit falscher Prüfsumme: alte Version bleibt"
    # Python-Fälle: ≥ 3.11 → Paket „yt-dlp“, älter (Ubuntu 22.04) → eigenständige Datei derselben Ausgabe mit derselben Prüfsummen-Liste
    printf '#!/bin/sh\necho 2026.12.12\n' > "$T/web-dl/yt-dlp"; printf '#!/bin/sh\necho 2026.12.12-linux\n' > "$T/web-dl/yt-dlp_linux"; printf '#!/bin/sh\necho 2026.12.12-arm\n' > "$T/web-dl/yt-dlp_linux_aarch64"
    S1=$(sha256sum "$T/web-dl/yt-dlp" | cut -d' ' -f1); S2=$(sha256sum "$T/web-dl/yt-dlp_linux" | cut -d' ' -f1); S3=$(sha256sum "$T/web-dl/yt-dlp_linux_aarch64" | cut -d' ' -f1)
    curl() { local o= u=; while [ $# -gt 0 ]; do case "$1" in -o) o=$2; shift ;; -m) shift ;; http*) u=$1 ;; esac; shift; done
        echo "curl $u" >> "$LOG"; case "$u" in */SHA2-256SUMS) printf '%s  yt-dlp\n%s  yt-dlp_linux\n%s  yt-dlp_linux_aarch64\n' "$S1" "$S2" "$S3" ;; *) cp "$T/web-dl/${u##*/}" "$o" ;; esac; }
    python3() { if [ "$1" = -c ]; then return "${PYALT:-0}"; fi; command python3 "$@"; }
    rm -f "$YTDLP_BIN"; : > "$LOG"; PYALT=0 ytdlp_holen; c $? "Python ≥ 3.11: holen"
    cmp -s "$T/web-dl/yt-dlp" "$YTDLP_BIN" && has "$LOG" '/yt-dlp$' && ! has "$LOG" 'yt-dlp_linux'; c $? "… das Python-Paket"
    : > "$LOG"; PYALT=1 ytdlp_holen; cmp -s "$T/web-dl/yt-dlp_linux" "$YTDLP_BIN" && has "$LOG" '/yt-dlp_linux$'; c $? "Python älter: eigenständige Datei derselben Ausgabe"
    uname() { echo aarch64; }; PYALT=1 ytdlp_holen; cmp -s "$T/web-dl/yt-dlp_linux_aarch64" "$YTDLP_BIN"; c $? "… auch für aarch64"
    uname() { echo x86_64; }
    cp "$YTDLP_BIN" "$T/alt"; printf '#!/bin/sh\nexit 1\n' > "$T/web-dl/yt-dlp"; S1=$(sha256sum "$T/web-dl/yt-dlp" | cut -d' ' -f1); : > "$LOG"; PYALT=0 ytdlp_holen
    cmp -s "$T/alt" "$YTDLP_BIN" && has "$LOG" 'WARN yt-dlp: die neue Fassung startet hier nicht' && [ ! -e "$YTDLP_BIN.new" ]; c $? "neue Datei startet nicht: die alte bleibt, Warnung"
    rm -f "$YTDLP_BIN"; ! PYALT=0 ytdlp_holen >/dev/null 2>&1 && [ ! -e "$YTDLP_BIN" ]; c $? "Erstinstallation, die nicht startet: nichts abgelegt"
    echo "UNTER $n $fail"
) > "$T/dl.out" 2>&1
read -r _ un uf < <(grep '^UNTER' "$T/dl.out" || echo "UNTER 0 1")
grep '^✖' "$T/dl.out"; PASS=$((PASS + un - uf)); FAILN=$((FAILN + uf))
t $(( un >= 14 )) "yt-dlp/Deno-Prüfungen gelaufen"

runuser() { echo "runuser $*" >> "$LOG"; }
ARGS=(); out=$(cmd_video_dl 2>&1); t $(( $? == 0 )) "status läuft"
has "$LOG" "runuser -u www-test -- php $WEB_DIR/tools/video-dl.php status"; t $(( $? == 0 )) "Stand wird als Webseiten-Benutzer gelesen"
( ARGS=(einrichten); cmd_video_dl ) >/dev/null 2>&1; t $(( $? != 0 )) "unbekannter Unterbefehl abgelehnt"

WEB=0 vdl_auto; [ ! -e "$TI" ] && [ ! -e "$S" ] && has "$LOG" 'systemctl disable --now ghostnode-video-dl.timer'; t $(( $? == 0 )) "Webseiten-Rolle weg: Timer wird entfernt"

echo "Video-Downloader (Root): $PASS ok, $FAILN Fehler"; [ "$FAILN" = 0 ]
