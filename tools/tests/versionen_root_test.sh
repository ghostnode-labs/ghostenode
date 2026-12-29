#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2016,SC2155,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Attrappen werden indirekt aufgerufen
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für „ghostnode versionen“ (Block „gn-versionen“ in server/ghostnode-root.sh) – nur Mocks: curl, git, gpg, Backup und die
# Update-Wege sind Attrappen, kein Netz, kein Docker, keine echten Downloads. Geprüft: Form der Festlegungen (Injection wie $(…),
# falsche Hash-Länge, Vorabversion im stabilen Kanal, ältere Werte, Rechte/Links), Auswahl der neuesten stabilen Version, Sicherheits-
# hinweis, Prüfdaten (Digest selbst nachgerechnet, Commit des Tags, Prüfsummendatei, GPG-Fingerabdruck), nur im Terminal, „ja“ und
# „hauptversion“, Backup vorher, Rücknahme bei Fehlern, Agent prüft nur (installiert nie).
# Aufruf: bash tools/tests/versionen_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; if [ -n "${GN_TEST_DEBUG:-}" ]; then tail -n 8 "$OUT" | sed 's/^/     out: /'; fi; fi; }
has() { grep -qF -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Block
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR" "$T/state" "$T/tmp" "$T/fx" "$T/tags"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
# Die Festlegungen stehen jetzt am Anfang ihrer Module (nicht mehr zusammen im Einstieg) – einzeln herauslösen
eval "$(grep -E '^(PEL_(PANEL_VERSION|PANEL_SHA256|WINGS_VERSION|WINGS_SHA256_AMD64|WINGS_SHA256_ARM64|COMPOSER_VERSION|COMPOSER_SHA256|PLUGINS_COMMIT|PHP|DOCKER_MAJOR|DOCKER_FPR|SURY_FPR|ONDREJ_FPR)|MSTDN_(VERSION|IMAGE|STREAMING_IMAGE|PG_IMAGE|KV_IMAGE)|MCOW_(VERSION|COMMIT)|RCLONE_(VERSION|SHA256_AMD64|SHA256_ARM64))=' "$RSRC")"
eval "$(sed -n '/^PMA_VERSION=/,/^PMA_KEYRING_URL=/p' "$RSRC")"
eval "$(sed -n '/^RC_VERSION=/,/^RC_KEY_URL2=/p' "$RSRC")"
eval "$(grep -E '^PUSH_(VERSION|SHA256_AMD64|SHA256_ARM64)=' "$RSRC")"; PUSH_DIR=$T/ntfy; push_installed() { [ -L "$PUSH_DIR/ntfy" ]; }; push_arch() { echo amd64; }
eval "$(grep -E '^GHC_(VERSION|SHA256_AMD64|SHA256_ARM64|GPG_FPR)=' "$RSRC" | sed 's/[[:space:]]*#.*$//')"; GHC_BASE_URL=https://code.forgejo.org/forgejo/forgejo/releases/download
eval "$(grep -E '^GLIVE_(VERSION|SHA256_AMD64|SHA256_ARM64)=' "$RSRC" | sed 's/[[:space:]]*#.*$//')"; GLIVE_BASE_URL=https://github.com/owncast/owncast/releases/download
glive_installed() { [ -f "$T/glive" ]; }; glive_current() { cat "$T/glive"; }
GHC_KEY_URL=https://keys.invalid/a; GHC_KEY_URL2=https://keys.invalid/b; ghc_installed() { [ -f "$T/ghc" ]; }; ghc_current() { cat "$T/ghc"; }
eval "$(grep -E '^SKY_VERSION=' "$RSRC")"; SKY_DIR=$T/sky; sky_installed() { [ -f "$T/sky-image" ]; }; sky_current_image() { cat "$T/sky-image"; }
eval "$(grep -E '^GTR_VERSION=' "$RSRC")"; GTR_DIR=$T/gtr; gtr_installed() { [ -L "$GTR_DIR/venv" ]; }
eval "$(grep -E '^GTTS_VERSION=' "$RSRC")"; GTTS_DIR=$T/gtts; gtts_installed() { [ -L "$GTTS_DIR/venv" ]; }
eval "$(root_block versionen)"
declare -F ver_overrides_load ver_overrides_write ver_scan ver_check ver_resolve ver_update_cmd ver_update_one cmd_versionen ver_events ver_table >/dev/null; t $(( $? == 0 )) "gn-versionen-Block gefunden"
VER_STATE=$T/state; VER_TMP=$T/tmp; VER_BACKUP_BIN=$T/backup-bin; printf '#!/bin/sh\nexit 0\n' > "$VER_BACKUP_BIN"; chmod +x "$VER_BACKUP_BIN"
VER_OWNER_UID=$(id -u)
MSTDN_CONF=$CONF_DIR/mastodon.conf; MCOW_CONF=$CONF_DIR/mailcow.conf; PEL_CONF=$CONF_DIR/pelican.conf; PEL_BIN=$T/pelbin
PMA_ENV=$CONF_DIR/pma.env; MP_CONF=$CONF_DIR/mailprog.conf; CLOUD_BIN=$T/rclone
APP_USER=ghostnode; WEB_DIR=$T/web; mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/versionen.php"
want() { [ "$1" = web ]; }
run_backup() { echo "run_backup $*" >> "$LOG"; if [ -f "$T/backup-bad" ]; then GN_BACKUP_OUT="kaputt"; return 1; fi; return 0; }
runuser() { echo "runuser $*" >> "$LOG"; }
ver_tty() { [ ! -f "$T/no-tty" ]; }
ver_sub() {   # Update-Weg als Attrappe: schreibt (wenn nicht „kaputt“) die neue Version als installiert – liest dafür die versions.env wie ein neuer Lauf
    echo "ver_sub $*" >> "$LOG"
    [ -f "$T/sub-bad" ] && return 1
    [ -f "$T/sub-noop" ] && return 0
    local v; v=$(sed -n "s/^MSTDN_VERSION='\(.*\)'$/\1/p" "$VER_FILE")
    case "$1" in mastodon) [ -n "$v" ] && echo "MSTDN_INSTALLED='$v'" > "$MSTDN_CONF" ;; esac
    return 0
}
cloud_rclone_install() { echo "cloud_rclone_install" >> "$LOG"; [ ! -f "$T/sub-bad" ]; }
for f in mstdn_install mcow_install pel_install setup_pma rcw_install; do eval "$f() { echo '$f' >> \"\$LOG\"; }"; done

# ---- Netz-Attrappen: curl liefert Dateien aus $T/fx (Schlüssel = URL), git ls-remote aus $T/tags, gpg prüft „SIG:<Fingerabdruck>“
fxp() { echo "$T/fx/$(printf '%s' "$1" | sha256sum | cut -c1-40)"; }
fx() { printf '%s' "$2" > "$(fxp "$1")"; }
fxf() { cp "$2" "$(fxp "$1")"; }
curl() {
    local out="" hdr="" url="" a prev=""
    for a in "$@"; do case "$prev" in -o) out=$a ;; -D) hdr=$a ;; esac; prev=$a; case "$a" in https://*) url=$a ;; esac; done
    echo "curl $url" >> "$LOG"
    [ -f "$T/offline" ] && return 6
    local f; f=$(fxp "$url"); [ -f "$f" ] || return 22
    if [ -n "$hdr" ]; then if [ -f "$f.h" ]; then cp "$f.h" "$hdr"; else : > "$hdr"; fi; fi
    if [ -n "$out" ]; then cp "$f" "$out"; else cat "$f"; fi
}
git() {
    local a url="" refs=() ls=0
    for a in "$@"; do case "$a" in ls-remote) ls=1 ;; https://*) url=$a ;; refs/*) refs+=("$a") ;; esac; done
    echo "git ${*: -3}" >> "$LOG"
    [ "$ls" = 1 ] && [ ! -f "$T/offline" ] || return 128
    local f="$T/tags/$(basename "$url")"; [ -f "$f" ] || return 128
    if [ ${#refs[@]} -gt 0 ]; then cat "$f.peeled" 2>/dev/null; else awk '{print "0000000000000000000000000000000000000000\trefs/tags/" $1}' "$f"; fi
}
gpg() {
    local a st=0 sig="" file="" outp="" dec="" prev=""
    for a in "$@"; do case "$prev" in --verify) sig=$a ;; --output) outp=$a ;; --decrypt) dec=$a ;; esac; prev=$a; done
    case "$*" in *--import*) return 0 ;; esac
    if [ -n "$dec" ]; then sig=$dec; grep -v '^SIG:' "$dec" > "$outp"; fi
    local fpr; fpr=$(sed -n 's/^SIG://p' "$sig" | head -n 1)
    [ -n "$fpr" ] && echo "[GNUPG:] VALIDSIG $fpr 2026-12-01 0 4 0 1 10 00 $fpr" || echo "[GNUPG:] BADSIG 0000"
}
tags() { printf '%s\n' "${@:2}" > "$T/tags/$1"; }
manifest() {   # REPO TAG [falscher Digest]
    local u="https://ghcr.io/v2/mastodon/$1/manifests/$2" body='{"schemaVersion":2,"manifests":[{"platform":{"architecture":"amd64"}},{"platform":{"architecture":"arm64"}}]}' d
    fx "https://ghcr.io/token?scope=repository:mastodon/$1:pull" '{"token":"anon-token"}'
    fx "$u" "$body"; d=${3:-sha256:$(printf '%s' "$body" | sha256sum | awk '{print $1}')}
    printf 'HTTP/2 200\r\ncontent-type: application/vnd.oci.image.index.v1+json\r\ndocker-content-digest: %s\r\n\r\n' "$d" > "$(fxp "$u").h"
}
reset_run() { : > "$OUT"; : > "$LOG"; rm -f "$T/sub-bad" "$T/sub-noop" "$T/backup-bad" "$T/offline" "$T/no-tty"; }
H64=$(printf 'a%.0s' {1..64}); H64B=$(printf 'b%.0s' {1..64})

# ---- 1. Formen: alle Werte im Script sind gültig; versions.env wird nie ausgeführt
for tl in "${VER_TOOLS[@]}"; do for k in $(ver_vars "$tl"); do ver_var_ok "$k" "$(ver_cur "$k")" || t 0 "Script-Festlegung $k=$(ver_cur "$k") hat keine gültige Form"; done; done; t 1 ""
ver_overrides_load; is_ok=$(( ${#VER_OVR_TOOLS[@]} == 0 )); t $is_ok "ohne versions.env gelten die Werte im Script"
VER_FILE=$CONF_DIR/versions.env
wr() { printf '%s\n' "$@" > "$VER_FILE"; chmod 600 "$VER_FILE"; }
# Testfälle unten gehen von einem festen Stand v4.7.7 aus – unabhängig vom echten Pin im Script (der wandert mit Sicherheitsupdates)
MSTDN_VERSION=v4.7.7; MSTDN_IMAGE="ghcr.io/mastodon/mastodon:v4.7.7@sha256:$(printf 'c%.0s' {1..64})"; MSTDN_STREAMING_IMAGE="ghcr.io/mastodon/mastodon-streaming:v4.7.7@sha256:$(printf 'd%.0s' {1..64})"
MV0=$MSTDN_VERSION; MI0=$MSTDN_IMAGE
wr "MSTDN_VERSION='v4.7.8'" "MSTDN_DIGEST='sha256:$H64'" "MSTDN_STREAMING_DIGEST='sha256:$H64B'"
( ver_overrides_load; [ "$MSTDN_VERSION" = v4.7.8 ] && [ "$MSTDN_IMAGE" = "ghcr.io/mastodon/mastodon:v4.7.8@sha256:$H64" ] && [ "$MSTDN_STREAMING_IMAGE" = "ghcr.io/mastodon/mastodon-streaming:v4.7.8@sha256:$H64B" ] && [ "${VER_OVR_TOOLS[*]}" = mastodon ] ); t $(( $? == 0 )) "gültige, neuere Festlegung wird übernommen (Abbild = Tag + Digest)"
for bad in "MSTDN_VERSION='\$(touch $T/pwned)'" "MSTDN_VERSION=\$(touch $T/pwned)" "MSTDN_VERSION='v4.7.8';touch $T/pwned" "MSTDN_VERSION='\`touch $T/pwned\`'" "PATH='/tmp'" "MSTDN_VERSION='v4.7.8' # x"; do
    wr "$bad" "MSTDN_DIGEST='sha256:$H64'" "MSTDN_STREAMING_DIGEST='sha256:$H64B'"
    ( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] && [ "$MSTDN_IMAGE" = "$MI0" ] && [ ${#VER_OVR_TOOLS[@]} = 0 ] ); t $(( $? == 0 )) "ungültige Zeile → ganze Datei ignoriert: $bad"
done
[ ! -e "$T/pwned" ]; t $(( $? == 0 )) "versions.env wird nie ausgeführt (kein \$(…), kein \`…\`, kein ;)"
wr "MSTDN_VERSION='v4.7.8'" "MSTDN_DIGEST='sha256:${H64:0:63}'" "MSTDN_STREAMING_DIGEST='sha256:$H64B'"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] ); t $(( $? == 0 )) "falsche Hash-Länge (63) → ignoriert"
wr "RCLONE_VERSION='v1.77.0'" "RCLONE_SHA256_AMD64='${H64}0'" "RCLONE_SHA256_ARM64='$H64'"
( ver_overrides_load 2>/dev/null; [ "$RCLONE_VERSION" = v1.76.0 ] ); t $(( $? == 0 )) "falsche Hash-Länge (65) → ignoriert"
wr "MSTDN_VERSION='v4.7.8'"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] && [ "${VER_OVR_NOTE[mastodon]}" = "unvollständig – ignoriert" ] ); t $(( $? == 0 )) "unvollständige Festlegung (nur Version) → ignoriert"
wr "MSTDN_VERSION='v4.7.6'" "MSTDN_DIGEST='sha256:$H64'" "MSTDN_STREAMING_DIGEST='sha256:$H64B'"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] && [[ "${VER_OVR_NOTE[mastodon]}" == *"nicht neuer"* ]] ); t $(( $? == 0 )) "ältere Festlegung als das Script → Script gilt"
wr "MSTDN_VERSION='v4.8.0-rc.1'" "MSTDN_DIGEST='sha256:$H64'" "MSTDN_STREAMING_DIGEST='sha256:$H64B'"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] ); t $(( $? == 0 )) "Mastodon-Vorabversion hat keine gültige Form → ignoriert"
wr "PEL_PANEL_VERSION='v1.0.1-rc.1'" "PEL_PANEL_SHA256='$H64'"
( PEL_PANEL_VERSION=v1.0.0; ver_overrides_load 2>/dev/null; [ "$PEL_PANEL_VERSION" = v1.0.0 ] && [[ "${VER_OVR_NOTE[pelican-panel]}" == *"Vorabversion"* ]] ); t $(( $? == 0 )) "Vorabversion (rc), wenn das Script stabil ist → ignoriert"
wr "PEL_PANEL_VERSION='v1.0.0-rc.5'" "PEL_PANEL_SHA256='$H64'"
( PEL_PANEL_VERSION=v1.0.0-rc.4; ver_overrides_load 2>/dev/null; [ "$PEL_PANEL_VERSION" = v1.0.0-rc.5 ] && [ "$PEL_PANEL_SHA256" = "$H64" ] ); t $(( $? == 0 )) "Pelican im rc-Kanal: neuere rc wird übernommen"   # Script steht (nachgestellt) auf einer rc
wr "PEL_PANEL_VERSION='v1.0.0'" "PEL_PANEL_SHA256='$H64'"
( PEL_PANEL_VERSION=v1.0.0-rc.4; ver_overrides_load 2>/dev/null; [ "$PEL_PANEL_VERSION" = v1.0.0 ] ); t $(( $? == 0 )) "Pelican rc → stabile 1.0.0 ist neuer und wird übernommen"
wr "MSTDN_VERSION='v4.7.8'" "MSTDN_DIGEST='sha256:$H64'" "MSTDN_STREAMING_DIGEST='sha256:$H64B'"; chmod 644 "$VER_FILE"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] ); t $(( $? == 0 )) "versions.env nicht 0600 → ignoriert"
chmod 600 "$VER_FILE"; mv "$VER_FILE" "$T/echt.env"; ln -s "$T/echt.env" "$VER_FILE"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = "$MV0" ] ); t $(( $? == 0 )) "versions.env als symbolischer Link → ignoriert"
rm -f "$VER_FILE" "$T/echt.env"
grep -qE '^\s*(\.|source) .*VER_FILE' "$RSRC"; t $(( $? != 0 )) "versions.env wird im Script nirgends mit . oder source geladen"
root_grep -q '^ver_overrides_load   #' && [ "$(root_grep -n '^ver_overrides_load   #' | cut -d: -f1)" -lt "$(root_grep -n '^case "\$CMD" in$' | tail -1 | cut -d: -f1)" ]; t $(( $? == 0 )) "Festlegungen werden vor den Befehlen geladen (gilt auch für ghostnode update)"

# ---- 2. Neueste Version im richtigen Kanal
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
is "$(printf '%s\n' v4.7.7 v4.7.8 v4.8.0-rc.1 v4.10.0-beta.1 v4.7.10 nightly | ver_pick mastodon v4.7.7)" v4.7.10 "Mastodon: neueste stabile (v4.7.10 > v4.7.8, rc/beta/nightly übersprungen)"
is "$(printf '%s\n' v1.0.0-rc.4 v1.0.0-rc.5 v1.0.0-beta19 | ver_pick pelican-panel v1.0.0-rc.4)" v1.0.0-rc.5 "Pelican im rc-Kanal: neueste rc"
is "$(printf '%s\n' v1.0.0-rc.5 v1.0.0 | ver_pick pelican-panel v1.0.0-rc.4)" v1.0.0 "Pelican: stabile 1.0.0 schlägt rc.5"
is "$(printf '%s\n' v1.0.0 v1.0.1-rc.1 | ver_pick pelican-panel v1.0.0)" v1.0.0 "stabiler Kanal: rc wird nie vorgeschlagen"
is "$(printf '%s\n' 2026-11b 2026-12 2026-12a nightly-2026-12-03 | ver_pick mailcow 2026-11b)" 2026-12a "Mailcow: Datums-Tags, nightly übersprungen"
ver_is_major mastodon v4.7.7 v5.0.0; t $(( $? == 0 )) "4 → 5 ist eine Hauptversion"
ver_is_major mastodon v4.7.7 v4.8.0; t $(( $? != 0 )) "4.7 → 4.8 ist keine Hauptversion"
ver_is_major pelican-panel v1.0.0-rc.4 v1.0.0; t $(( $? != 0 )) "Pelican rc.4 → 1.0.0 ist keine Hauptversion"
ver_is_major mailcow 2026-11b 2027-01; t $(( $? != 0 )) "Mailcow (Datum) kennt keine Hauptversionen"

# ---- 3. Prüfen (Tabelle, Zwischenspeicher, Sicherheitshinweis, offline)
tags mastodon v4.7.7 v4.7.8 v4.8.0-rc.1
fx "https://api.github.com/repos/mastodon/mastodon/releases/tags/v4.7.8" '{"tag_name":"v4.7.8","body":"Fixes GHSA-5j82-abcd-73xp (critical)"}'
tags mailcow-dockerized 2026-12a
fx "https://www.phpmyadmin.net/home_page/version.json" '{"version":"5.2.3","date":"2025-10-08"}'
tags rclone v1.76.0 v1.76.1
fx "https://api.github.com/repos/rclone/rclone/releases/tags/v1.76.1" '{"body":"Bug fixes only"}'
echo "MSTDN_INSTALLED='v4.7.7'" > "$MSTDN_CONF"
reset_run; ver_overrides_load; ver_scan; rc=$?
t $(( rc != 0 )) "ver_scan meldet nicht erreichbare Quellen (Rückgabe 1, kein Abbruch)"
st() { python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); t={x["tool"]: x for x in d["tools"]}; print(eval(sys.argv[2]))' "$T/state/versionen.json" "$1"; }
is "$(st 't["mastodon"]["newest"], t["mastodon"]["update"], t["mastodon"]["security"], t["mastodon"]["present"], t["mastodon"]["major"]')" "('v4.7.8', True, 'ja', True, False)" "Mastodon v4.7.8: Update + Sicherheitsupdate (GHSA in den Release-Hinweisen)"
is "$(st 't["rclone"]["update"], t["rclone"]["security"], t["rclone"]["present"]')" "(True, 'nein', False)" "rclone: Update ohne Sicherheitshinweis, hier nicht eingerichtet"
is "$(st 't["phpmyadmin"]["update"], t["mailcow"]["update"], t["roundcube"]["newest"]')" "(False, False, '')" "aktuelle Werkzeuge ohne Update, nicht erreichbare Quelle → leer"
is "$(st 't["mastodon"]["cmd"], t["mastodon"]["notes"]')" "('ghostnode versionen update mastodon', 'https://github.com/mastodon/mastodon/releases/tag/v4.7.8')" "Befehl + Link zu den Release-Hinweisen"
python3 -I -c 'import json,sys; json.load(open(sys.argv[1]))' "$T/state/versionen.json"; t $(( $? == 0 )) "versionen.json ist gültiges JSON"
[ ! -e "$VER_FILE" ] && ! grep -qE 'run_backup|ver_sub|cloud_rclone_install|_install|setup_pma' "$LOG"; t $(( $? == 0 )) "Prüfen installiert nichts, schreibt keine Festlegung, macht kein Backup"
ver_table > "$T/table"; has "$T/table" "Sicherheitsupdate · Update: ghostnode versionen update mastodon" && has "$T/table" "Quelle nicht erreichbar"; t $(( $? == 0 )) "Tabelle: Sicherheitsupdate + Befehl, nicht erreichbare Quelle"
reset_run; ver_check; has "$OUT" "WARN Sicherheitsupdate: Mastodon v4.7.7 → v4.7.8 – ghostnode versionen update mastodon" && ! has "$OUT" "rclone"; t $(( $? == 0 )) "check: Warnung nur für eingerichtete Werkzeuge"
# eigener GhostNode-Fork: statt „versionen update“ → Fork nachziehen; bei Sicherheitsupdate Hinweis auf „quelle original“
mstdn_installed() { return 0; }; mstdn_load() { :; }; mstdn_gn_on() { return 0; }
reset_run; ver_check; has "$OUT" "WARN Sicherheitsupdate: Mastodon v4.7.7 → v4.7.8 – GhostNode-Fork nachziehen" && has "$OUT" "bis dahin sofort sicher: ghostnode mastodon quelle original" && ! has "$OUT" "ghostnode versionen update mastodon"
t $(( $? == 0 )) "check im Fork-Modus: Fork nachziehen + Notweg „quelle original“ statt versionen update"
mstdn_gn_on() { return 1; }
reset_run; ver_check; has "$OUT" "ghostnode versionen update mastodon"; t $(( $? == 0 )) "check mit offiziellen Abbildern: wie bisher"
unset -f mstdn_installed mstdn_load mstdn_gn_on
! grep -q '^curl' "$LOG"; t $(( $? == 0 )) "check nutzt den frischen Zwischenspeicher (kein Netz)"
touch -d '7 hours ago' "$T/state/versionen.tsv"; touch "$T/offline"; reset_run; touch "$T/offline"; ver_check; rc=$?
t $(( rc == 0 )) "check offline mit altem Zwischenspeicher: kein Fehler"
has "$OUT" "OK Versionen: nicht geprüft (Quellen nicht erreichbar)" && ! grep -q '^FAIL' "$OUT"; t $(( $? == 0 )) "offline → Hinweis „nicht geprüft“, kein Fehlschlag"
rm -f "$T/offline"
# Ereignis-Log: Sicherheitsupdate einmal je Werkzeug + Version
reset_run; ver_scan >/dev/null; ver_events; ver_events
is "$(grep -c 'versionen.php ereignis mastodon v4.7.8 v4.7.7' "$LOG")" 1 "Sicherheitsupdate genau einmal ins Ereignis-Log (über tools/versionen.php als Web-Benutzer)"
! grep -q 'ereignis rclone' "$LOG"; t $(( $? == 0 )) "kein Ereignis ohne Sicherheitshinweis / für nicht eingerichtete Werkzeuge"

# ---- 4. Update: nur Terminal, Prüfdaten, ja, Backup, Festlegung, Update-Weg, Rücknahme
manifest mastodon v4.7.8; manifest mastodon-streaming v4.7.8
run_upd() { ( ver_overrides_load 2>/dev/null; ver_update_cmd "$@" ) >> "$OUT"; }
reset_run; touch "$T/no-tty"; run_upd mastodon 1 <<<"ja"; rc=$?
t $(( rc != 0 )) "update ohne Terminal (Agent/Cron/umgeleitet) → abgelehnt"
has "$OUT" "nur im Terminal" && [ ! -e "$VER_FILE" ] && ! grep -q run_backup "$LOG"; t $(( $? == 0 )) "… nichts geändert, kein Backup (auch nicht mit --ja)"
grep -qE "ACTIONS = .*versionen|'versionen', 'update'" "$RSRC"; t $(( $? != 0 )) "Agent kennt keinen Auftrag „versionen update“"
reset_run; run_upd mastodon 0 <<<"nein"
has "$OUT" "OK abgebrochen – nichts geändert." && [ ! -e "$VER_FILE" ] && ! grep -q run_backup "$LOG"; t $(( $? == 0 )) "ohne „ja“ → abgebrochen, nichts geändert"
reset_run; manifest mastodon v4.7.8 "sha256:$H64"; run_upd mastodon 1 <<<""; rc=$?
t $(( rc != 0 )) "Digest im Header passt nicht zum Manifest → Fehler"
has "$OUT" "Prüfdaten aus der offiziellen Quelle nicht bestätigt" && [ ! -e "$VER_FILE" ] && ! grep -q run_backup "$LOG"; t $(( $? == 0 )) "… nichts geschrieben, kein Backup"
manifest mastodon v4.7.8
reset_run; touch "$T/backup-bad"; run_upd mastodon 1 2>/dev/null; rc=$?
t $(( rc != 0 )) "Backup fehlgeschlagen → Update abgebrochen"
[ ! -e "$VER_FILE" ] && ! grep -q ver_sub "$LOG"; t $(( $? == 0 )) "… keine Festlegung, kein Update-Weg"
reset_run; o=$(run_upd mastodon 1; echo "RC=$?"); rc=${o##*RC=}
t $(( rc == 0 )) "Mastodon-Update mit --ja: Erfolg"
[ "$(stat -c %a "$VER_FILE")" = 600 ] && has "$VER_FILE" "MSTDN_VERSION='v4.7.8'" && has "$VER_FILE" "MSTDN_DIGEST='sha256:" && has "$VER_FILE" "MSTDN_STREAMING_DIGEST='sha256:"; t $(( $? == 0 )) "versions.env 0600 mit Version + beiden Digests"
D1=$(sed -n "s/^MSTDN_DIGEST='\(.*\)'$/\1/p" "$VER_FILE"); B1='{"schemaVersion":2,"manifests":[{"platform":{"architecture":"amd64"}},{"platform":{"architecture":"arm64"}}]}'
is "$D1" "sha256:$(printf '%s' "$B1" | sha256sum | awk '{print $1}')" "Digest = selbst nachgerechneter SHA-256 des Multi-Arch-Index"
[ "$(grep -c '^run_backup' "$LOG")" = 1 ] && [ "$(grep -n '^run_backup' "$LOG" | cut -d: -f1)" -lt "$(grep -n '^ver_sub' "$LOG" | cut -d: -f1)" ]; t $(( $? == 0 )) "genau ein Backup, vor dem Update-Weg"
has "$LOG" "ver_sub mastodon update" && has "$OUT" "OK Mastodon ist jetzt auf v4.7.8" && has "$OUT" "MSTDN_VERSION: v4.7.7 → v4.7.8" && has "$OUT" "releases/tag/v4.7.8"; t $(( $? == 0 )) "Update-Weg „mastodon update“, Unterschied + Release-Hinweise gezeigt"
! grep -q 'anon-token' "$LOG"; t $(( $? == 0 )) "ghcr-Anmeldung nie auf der Befehlszeile"
( ver_overrides_load 2>/dev/null; [ "$MSTDN_VERSION" = v4.7.8 ] && [ "$MSTDN_IMAGE" = "ghcr.io/mastodon/mastodon:v4.7.8@$D1" ] ); t $(( $? == 0 )) "nächster Lauf (z. B. ghostnode update) nutzt die neue, geprüfte Festlegung"
# Fehler im Update-Weg → alte Datei zurück
cp "$VER_FILE" "$T/env.vorher"; echo "MSTDN_INSTALLED='v4.7.8'" > "$MSTDN_CONF"
tags mastodon v4.7.7 v4.7.8 v4.7.9; manifest mastodon v4.7.9; manifest mastodon-streaming v4.7.9
reset_run; touch "$T/sub-bad"; o=$( ( ver_overrides_load 2>/dev/null; ver_update_cmd mastodon 1; echo "RC=$? V=$MSTDN_VERSION" ) ); rc=${o##*RC=}
[[ "$o" == *"RC=1 V=v4.7.8"* ]]; t $(( $? == 0 )) "Update-Weg fehlgeschlagen → Fehler, alte Festlegung gilt in diesem Lauf wieder"
cmp -s "$VER_FILE" "$T/env.vorher" && [ ! -e "$VER_FILE.vorher" ] && has "$OUT" "die alte Festlegung (v4.7.8) gilt wieder"; t $(( $? == 0 )) "… versions.env zurückgesetzt (alte Datei unverändert)"
reset_run; touch "$T/sub-noop"; run_upd mastodon 1 >/dev/null; rc=$?
t $(( rc != 0 )) "Update-Weg meldet ok, installiert ist aber nicht die neue Version → Rücknahme"
cmp -s "$VER_FILE" "$T/env.vorher"; t $(( $? == 0 )) "… versions.env zurückgesetzt"
rm -f "$VER_FILE"; echo "MSTDN_INSTALLED='v4.7.7'" > "$MSTDN_CONF"
reset_run; touch "$T/sub-bad"; run_upd mastodon 1 >/dev/null; [ ! -e "$VER_FILE" ]; t $(( $? == 0 )) "ohne vorherige Datei: nach Fehler wieder keine versions.env"
# Hauptversion
tags mastodon v4.7.7 v5.0.0; manifest mastodon v5.0.0; manifest mastodon-streaming v5.0.0
fx "https://api.github.com/repos/mastodon/mastodon/releases/tags/v5.0.0" '{"body":"Big release"}'
reset_run; run_upd mastodon 1 <<<"ja"
[ ! -e "$VER_FILE" ] && has "$OUT" "Hauptversion v4.7.7 → v5.0.0" && has "$OUT" "OK abgebrochen" && ! grep -q run_backup "$LOG"; t $(( $? == 0 )) "Hauptversion: --ja + „ja“ reicht nicht (Wort „hauptversion“ nötig), Warnung gezeigt"
reset_run; run_upd alle 1 <<<$'hauptversion\nja'
[ ! -e "$VER_FILE" ] && has "$OUT" "nie mit „alle“" && ! grep -q ver_sub "$LOG"; t $(( $? == 0 )) "„alle“ wendet nie Hauptversionen an"
reset_run; run_upd mastodon 0 <<<$'hauptversion\nja'
has "$VER_FILE" "MSTDN_VERSION='v5.0.0'" && has "$LOG" "ver_sub mastodon update"; t $(( $? == 0 )) "Hauptversion einzeln mit „hauptversion“ + „ja“ → übernommen"
rm -f "$VER_FILE"; echo "MSTDN_INSTALLED='v4.7.7'" > "$MSTDN_CONF"; tags mastodon v4.7.7 v4.7.8
# Mailcow: Commit des Tags (annotiert → ^{})
C1=$(printf 'c%.0s' {1..40}); C2=$(printf 'd%.0s' {1..40})
tags mailcow-dockerized 2026-12a 2026-12b; printf '%s\trefs/tags/2026-12b\n%s\trefs/tags/2026-12b^{}\n' "$C1" "$C2" > "$T/tags/mailcow-dockerized.peeled"
reset_run; run_upd mailcow 1 >/dev/null
has "$VER_FILE" "MCOW_VERSION='2026-12b'" && has "$VER_FILE" "MCOW_COMMIT='$C2'" && has "$OUT" "hier nicht eingerichtet, gilt bei der Einrichtung" && ! grep -q ver_sub "$LOG"; t $(( $? == 0 )) "Mailcow: Commit des Tags (^{}), nicht eingerichtet → nur Festlegung"
printf '%s\trefs/tags/2026-12b\n' "nichthex" > "$T/tags/mailcow-dockerized.peeled"; rm -f "$VER_FILE"
reset_run; run_upd mailcow 1 >/dev/null; [ ! -e "$VER_FILE" ]; t $(( $? == 0 )) "Mailcow: ungültiger Commit → nichts übernommen"
# rclone: SHA256SUMS nur mit Signatur des festen Schlüssels
tags rclone v1.76.0 v1.77.0
fx "https://api.github.com/repos/rclone/rclone/releases/tags/v1.77.0" '{"body":"x"}'
fx "$RCLONE_KEY_URL" "KEY"
fx "https://github.com/rclone/rclone/releases/download/v1.77.0/SHA256SUMS" "SIG:0123456789ABCDEF0123456789ABCDEF01234567
$H64  rclone-v1.77.0-linux-amd64.zip
$H64B  rclone-v1.77.0-linux-arm64.zip"
reset_run; run_upd rclone 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$OUT" "Prüfdaten aus der offiziellen Quelle nicht bestätigt"; t $(( $? == 0 )) "rclone: Signatur von fremdem Schlüssel → abgelehnt"
fx "https://github.com/rclone/rclone/releases/download/v1.77.0/SHA256SUMS" "SIG:$RCLONE_GPG_FPR
$H64  rclone-v1.77.0-linux-amd64.zip
$H64B  rclone-v1.77.0-linux-arm64.zip"
: > "$CLOUD_BIN"; printf '#!/bin/sh\necho "rclone v1.76.0"\n' > "$CLOUD_BIN"; chmod +x "$CLOUD_BIN"
reset_run; touch "$T/sub-bad"; run_upd rclone 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$LOG" "cloud_rclone_install"; t $(( $? == 0 )) "rclone: Installation fehlgeschlagen → Festlegung zurückgenommen"
cloud_rclone_install() { echo "cloud_rclone_install" >> "$LOG"; printf '#!/bin/sh\necho "rclone %s"\n' "$RCLONE_VERSION" > "$CLOUD_BIN"; }
reset_run; run_upd rclone 1 >/dev/null; has "$VER_FILE" "RCLONE_SHA256_AMD64='$H64'" && has "$VER_FILE" "RCLONE_SHA256_ARM64='$H64B'" && has "$OUT" "OK rclone (Cloud-Kopie) ist jetzt auf v1.77.0"; t $(( $? == 0 )) "rclone: Prüfsummen aus dem signierten Teil, installiert und bestätigt"
rm -f "$VER_FILE" "$CLOUD_BIN"
# Pelican-Panel: Archiv muss zur offiziellen checksum.txt passen
PEL_PANEL_VERSION_SCRIPT=$PEL_PANEL_VERSION; PEL_PANEL_VERSION=v1.0.0-rc.4   # rc-Kanal nachstellen (das Script selbst steht inzwischen auf 1.0.0)
tags panel v1.0.0-rc.4 v1.0.0-rc.5
fx "https://api.github.com/repos/pelican-dev/panel/releases/tags/v1.0.0-rc.5" '{"body":"x"}'
printf 'ARCHIV' > "$T/panel.tgz"; PS=$(sha256sum "$T/panel.tgz" | awk '{print $1}')
fxf "https://github.com/pelican-dev/panel/releases/download/v1.0.0-rc.5/panel.tar.gz" "$T/panel.tgz"
fx "https://github.com/pelican-dev/panel/releases/download/v1.0.0-rc.5/checksum.txt" "$H64  panel.tar.gz"
reset_run; run_upd pelican-panel 1 >/dev/null; [ ! -e "$VER_FILE" ]; t $(( $? == 0 )) "Pelican: Archiv passt nicht zur checksum.txt → abgelehnt"
fx "https://github.com/pelican-dev/panel/releases/download/v1.0.0-rc.5/checksum.txt" "$PS  panel.tar.gz"
reset_run; run_upd pelican-panel 1 >/dev/null; has "$VER_FILE" "PEL_PANEL_VERSION='v1.0.0-rc.5'" && has "$VER_FILE" "PEL_PANEL_SHA256='$PS'"; t $(( $? == 0 )) "Pelican rc-Kanal: rc.5 mit nachgerechneter Prüfsumme"
rm -f "$VER_FILE"
PEL_PANEL_VERSION=$PEL_PANEL_VERSION_SCRIPT
# ntfy (GhostPush): Tags mit „v“, Festlegung ohne; checksums.txt UND selbst nachgerechnetes Archiv
PUSH_VERSION_SCRIPT=$PUSH_VERSION; PUSH_VERSION=2.39.0
tags ntfy v2.39.0 v2.39.1 v3.0.0-beta.1
fx "https://api.github.com/repos/binwiederhier/ntfy/releases/tags/v2.39.1" '{"body":"Security fix"}'
printf 'NTFY' > "$T/n.tgz"; NS=$(sha256sum "$T/n.tgz" | awk '{print $1}')
fxf "https://github.com/binwiederhier/ntfy/releases/download/v2.39.1/ntfy_2.39.1_linux_amd64.tar.gz" "$T/n.tgz"
fx "https://github.com/binwiederhier/ntfy/releases/download/v2.39.1/checksums.txt" "$H64  ntfy_2.39.1_linux_amd64.tar.gz
$H64B  ntfy_2.39.1_linux_arm64.tar.gz"
is "$(ver_installed ntfy)" "" "ntfy: ohne GhostPush nicht eingerichtet"
mkdir -p "$PUSH_DIR"; ln -sfn ntfy-2.39.0/ntfy "$PUSH_DIR/ntfy"; is "$(ver_installed ntfy)" 2.39.0 "ntfy: installierte Version aus dem Verweis"
reset_run; run_upd ntfy 1 >/dev/null; [ ! -e "$VER_FILE" ] && ! grep -q 'ver_sub push' "$LOG"; t $(( $? == 0 )) "ntfy: Archiv passt nicht zur Prüfsumme → abgelehnt"
fx "https://github.com/binwiederhier/ntfy/releases/download/v2.39.1/checksums.txt" "$NS  ntfy_2.39.1_linux_amd64.tar.gz
$H64B  ntfy_2.39.1_linux_arm64.tar.gz"
eval "$(declare -f ver_sub | sed '1s/ver_sub/ver_sub_alt/')"; ver_sub() { ver_sub_alt "$@" || return 1; [ "$1" = push ] && ln -sfn ntfy-2.39.1/ntfy "$PUSH_DIR/ntfy"; return 0; }
reset_run; run_upd ntfy 1 >/dev/null; has "$VER_FILE" "PUSH_VERSION='2.39.1'" && has "$VER_FILE" "PUSH_SHA256_AMD64='$NS'" && has "$VER_FILE" "PUSH_SHA256_ARM64='$H64B'" && has "$LOG" "ver_sub push update" && has "$OUT" "releases/tag/v2.39.1" && has "$OUT" "Sicherheitsupdate"; t $(( $? == 0 )) "ntfy: neue Version mit nachgerechneter Prüfsumme, Update über „push update“"
eval "$(declare -f ver_sub_alt | sed '1s/ver_sub_alt/ver_sub/')"; rm -rf "$VER_FILE" "$PUSH_DIR"; PUSH_VERSION=$PUSH_VERSION_SCRIPT
# Forgejo (GhostCode): nur die LTS-Linie, Signatur mit festem Fingerabdruck, SHA-256 beider Bauarten selbst gerechnet
GHC_VERSION_SCRIPT=$GHC_VERSION; GHC_VERSION=15.0.14
tags forgejo v15.0.14 v15.0.15 v16.0.0 v17.0.4 v15.0.16-rc0
FB=https://code.forgejo.org/forgejo/forgejo/releases/download/v15.0.15
fx "https://code.forgejo.org/forgejo/forgejo/raw/branch/forgejo/release-notes-published/15.0.15.md" "- Security bug fixes"
fx "$GHC_KEY_URL" "KEY"
for a in amd64 arm64; do printf 'FJ-%s' $a > "$T/fj-$a"; fxf "$FB/forgejo-15.0.15-linux-$a" "$T/fj-$a"; fx "$FB/forgejo-15.0.15-linux-$a.asc" "SIG:FFFF"; done
is "$(ver_installed forgejo)" "" "Forgejo: ohne GhostCode nicht eingerichtet"
echo 15.0.14 > "$T/ghc"; is "$(ver_installed forgejo)" 15.0.14 "Forgejo: installierte Version"
is "$(ver_candidates forgejo | ver_pick forgejo 15.0.14)" 15.0.15 "Forgejo: nur 15.0.x (nicht 16/17, keine Vorabversion)"
reset_run; run_upd forgejo 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$OUT" "nicht bestätigt"; t $(( $? == 0 )) "Forgejo: fremde Signatur → abgelehnt"
for a in amd64 arm64; do fx "$FB/forgejo-15.0.15-linux-$a.asc" "SIG:$GHC_GPG_FPR"; done
FA=$(sha256sum "$T/fj-amd64" | awk '{print $1}'); FR=$(sha256sum "$T/fj-arm64" | awk '{print $1}')
eval "$(declare -f ver_sub | sed '1s/ver_sub/ver_sub_alt/')"; ver_sub() { ver_sub_alt "$@" || return 1; [ "$1" = code ] && echo 15.0.15 > "$T/ghc"; return 0; }
reset_run; run_upd forgejo 1 >/dev/null; has "$VER_FILE" "GHC_VERSION='15.0.15'" && has "$VER_FILE" "GHC_SHA256_AMD64='$FA'" && has "$VER_FILE" "GHC_SHA256_ARM64='$FR'" && has "$LOG" "ver_sub code update" && has "$OUT" "Sicherheitsupdate"; t $(( $? == 0 )) "Forgejo: neue Version mit eigenen Prüfsummen, Update über „code update“, Sicherheitshinweis"
eval "$(declare -f ver_sub_alt | sed '1s/ver_sub_alt/ver_sub/')"; rm -f "$VER_FILE" "$T/ghc"; GHC_VERSION=$GHC_VERSION_SCRIPT
# Owncast (GhostLive): keine Signatur – beide Archive selbst gerechnet UND gleich der Angabe der GitHub-API
GLIVE_VERSION_SCRIPT=$GLIVE_VERSION; GLIVE_VERSION=0.3.0
tags owncast v0.3.0 v0.3.1 v0.4.0-rc1
OB=https://github.com/owncast/owncast/releases/download/v0.3.1
printf 'OC-amd' > "$T/oc-a"; printf 'OC-arm' > "$T/oc-r"; OA=$(sha256sum "$T/oc-a" | awk '{print $1}'); OR=$(sha256sum "$T/oc-r" | awk '{print $1}')
fxf "$OB/owncast-0.3.1-linux-64bit.zip" "$T/oc-a"; fxf "$OB/owncast-0.3.1-linux-arm64.zip" "$T/oc-r"
ocrel() { fx "https://api.github.com/repos/owncast/owncast/releases/tags/v0.3.1" "{\"body\":\"Security fixes\",\"assets\":[{\"name\":\"owncast-0.3.1-linux-64bit.zip\",\"digest\":\"sha256:$1\"},{\"name\":\"owncast-0.3.1-linux-arm64.zip\",\"digest\":\"sha256:$OR\"}]}"; }
is "$(ver_installed owncast)" "" "Owncast: ohne GhostLive nicht eingerichtet"
echo 0.3.0 > "$T/glive"; is "$(ver_installed owncast)" 0.3.0 "Owncast: installierte Version"
is "$(ver_candidates owncast | ver_pick owncast 0.3.0)" 0.3.1 "Owncast: neueste stabile Version"
ocrel "$H64B"; reset_run; run_upd owncast 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$OUT" "nicht bestätigt"; t $(( $? == 0 )) "Owncast: Prüfsumme weicht von der API-Angabe ab → abgelehnt"
ocrel "$OA"
eval "$(declare -f ver_sub | sed '1s/ver_sub/ver_sub_alt/')"; ver_sub() { ver_sub_alt "$@" || return 1; [ "$1" = ghostlive ] && echo 0.3.1 > "$T/glive"; return 0; }
reset_run; run_upd owncast 1 >/dev/null; has "$VER_FILE" "GLIVE_VERSION='0.3.1'" && has "$VER_FILE" "GLIVE_SHA256_AMD64='$OA'" && has "$VER_FILE" "GLIVE_SHA256_ARM64='$OR'" && has "$LOG" "ver_sub ghostlive update"; t $(( $? == 0 )) "Owncast: neue Version mit eigenen Prüfsummen, Update über „ghostlive update“"
eval "$(declare -f ver_sub_alt | sed '1s/ver_sub_alt/ver_sub/')"; rm -f "${VER_FILE:?}" "${T:?}/glive"; GLIVE_VERSION=$GLIVE_VERSION_SCRIPT
# LibreTranslate (GhostTranslate): nur Anzeige – eine neue Version braucht neue Sperrlisten
tags LibreTranslate v1.11.0 v1.12.0
fx "https://api.github.com/repos/LibreTranslate/LibreTranslate/releases/tags/v1.12.0" '{"body":"fixes"}'
is "$(ver_installed libretranslate)" "" "LibreTranslate: ohne GhostTranslate nicht eingerichtet"
mkdir -p "$GTR_DIR"; ln -sfn "venv-$GTR_VERSION-0123abcd" "$GTR_DIR/venv"; is "$(ver_installed libretranslate)" "$GTR_VERSION" "LibreTranslate: installierte Version"
reset_run; run_upd libretranslate 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$OUT" "neue Sperrlisten" && ! grep -q "ver_sub" "$LOG"; t $(( $? == 0 )) "LibreTranslate: neue Version wird nur gemeldet, nichts geändert"
rm -rf "$GTR_DIR"
# Piper (GhostTTS): ebenfalls nur Anzeige
tags piper1-gpl v1.9.2 v1.10.0
fx "https://api.github.com/repos/OHF-Voice/piper1-gpl/releases/tags/v1.10.0" '{"body":"fixes"}'
is "$(ver_installed piper)" "" "Piper: ohne GhostTTS nicht eingerichtet"
mkdir -p "$GTTS_DIR"; ln -sfn "venv-$GTTS_VERSION-0123abcd" "$GTTS_DIR/venv"; is "$(ver_installed piper)" "$GTTS_VERSION" "Piper: installierte Version"
reset_run; run_upd piper 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$OUT" "neue Sperrliste" && ! grep -q "ver_sub" "$LOG"; t $(( $? == 0 )) "Piper: neue Version wird nur gemeldet, nichts geändert"
rm -rf "$GTTS_DIR"
# Bluesky-PDS (GhostSky): nur Anzeige (neues Abbild = neuer Digest)
tags pds v0.4.600 v0.4.7001 v0.4.7002
fx "https://api.github.com/repos/bluesky-social/pds/releases/tags/v0.4.7002" '{"body":"fixes"}'
is "$(ver_installed ghostsky)" "" "PDS: ohne GhostSky nicht eingerichtet"
echo "ghcr.io/bluesky-social/pds:$SKY_VERSION@sha256:$H64" > "$T/sky-image"; is "$(ver_installed ghostsky)" "$SKY_VERSION" "PDS: installierte Version aus der Compose-Zeile"
reset_run; run_upd ghostsky 1 >/dev/null; [ ! -e "$VER_FILE" ] && has "$OUT" "neuen Abbild-Digest" && ! grep -q "ver_sub" "$LOG"; t $(( $? == 0 )) "PDS: neue Version wird nur gemeldet, nichts geändert"
rm -f "${T:?}/sky-image"
# Roundcube: Signatur mit festem Fingerabdruck
tags roundcubemail 1.7.7 1.7.8 1.8-beta
fx "https://api.github.com/repos/roundcube/roundcubemail/releases/tags/1.7.8" '{"body":"This is a security update"}'
printf 'RC' > "$T/rc.tgz"; RS=$(sha256sum "$T/rc.tgz" | awk '{print $1}')
fxf "$RC_URL/1.7.8/roundcubemail-1.7.8-complete.tar.gz" "$T/rc.tgz"; fx "$RC_KEY_URL" "KEY"
fx "$RC_URL/1.7.8/roundcubemail-1.7.8-complete.tar.gz.asc" "SIG:FFFF"
reset_run; run_upd roundcube 1 >/dev/null; [ ! -e "$VER_FILE" ]; t $(( $? == 0 )) "Roundcube: falscher Signaturschlüssel → abgelehnt"
fx "$RC_URL/1.7.8/roundcubemail-1.7.8-complete.tar.gz.asc" "SIG:$RC_GPG_FPR"
reset_run; run_upd roundcube 1 >/dev/null; has "$VER_FILE" "RC_SHA256='$RS'" && has "$OUT" "Sicherheitsupdate laut Release-Hinweisen"; t $(( $? == 0 )) "Roundcube 1.7.8 (beta übersprungen): SHA-256 des signierten Archivs, Sicherheitshinweis"
rm -f "$VER_FILE"
# Unbekanntes Werkzeug / Aufruf
reset_run; ( ver_update_cmd 'mastodon;id' 1 ); has "$OUT" "Unbekanntes Werkzeug"; t $(( $? == 0 )) "unbekanntes Werkzeug → abgelehnt"

# ---- 5. Agent: täglich nur „versionen pruefen“ (installiert nie), status.json nur geprüfte Felder
reset_run; ARGS=(pruefen --leise); ( cmd_versionen ) >/dev/null 2>&1
[ ! -e "$VER_FILE" ] && ! grep -qE 'run_backup|ver_sub|cloud_rclone_install|_install|setup_pma' "$LOG" && [ -f "$T/state/versionen.json" ]; t $(( $? == 0 )) "„versionen pruefen“: Zwischenspeicher ja, Installation/Backup/Festlegung nein"
reset_run; ARGS=(pruefen --ja); ( cmd_versionen ) >/dev/null 2>&1; [ ! -e "$VER_FILE" ] && ! grep -q run_backup "$LOG"; t $(( $? == 0 )) "„pruefen --ja“ installiert trotzdem nichts"
root_agent_body > "$T/agent.py"
python3 -I - "$T/agent.py" "$T" > "$T/py.out" 2>&1 <<'PY'
import sys, types, json, os, time
src = open(sys.argv[1]).read(); T = sys.argv[2]
# nur die Teile des Agents für die Versionen laden (ohne Hauptprogramm)
start = src.index('VER_EVERY = 86400'); end = src.index('def msr_tick(')
calls = []
class P:
    DEVNULL = -3
    @staticmethod
    def Popen(argv, **kw): calls.append(argv)
g = {'os': os, 'time': time, 'json': json, 're': __import__('re'), 'subprocess': P, 'S': T + '/state', 'ROOT_SCRIPT': '/root/ghostnode-root.sh'}
exec(src[start:end], g)
ok = g['ver_tick'](1000000.0) is True and g['ver_tick'](1000000.0 + 3600) is False and g['ver_tick'](1000000.0 + 86401) is True
ok = ok and calls == [['bash', '/root/ghostnode-root.sh', 'versionen', 'pruefen', '--leise']] * 2
print('ok1' if ok else 'FAIL1 %r' % calls)
json.dump({'checked': 1796000000, 'tools': [
    {'tool': 'mastodon', 'installed': 'v4.7.7', 'pinned': 'v4.7.7', 'newest': 'v4.7.8', 'update': True, 'security': 'ja', 'major': False, 'present': True},
    {'tool': 'rclone', 'installed': '', 'pinned': 'v1.76.0', 'newest': 'v1.77.0', 'update': False},
    {'tool': 'mailcow', 'installed': '<script>', 'pinned': 'x', 'newest': 'y', 'update': True},
    {'tool': 'evil', 'installed': '', 'pinned': '', 'newest': '', 'update': True},
    {'tool': 'roundcube', 'installed': '1.7.7', 'pinned': '1.7.7', 'newest': '1.7.8', 'update': True, 'security': 'vielleicht', 'major': 'ja'}]},
    open(T + '/state/versionen.json', 'w'))
i = g['ver_info']()
ok = i['versions_checked'] == 1796000000 and [x['tool'] for x in i['available_updates']] == ['mastodon', 'roundcube']
ok = ok and i['available_updates'][1]['security'] == 'unbekannt' and i['available_updates'][1]['major'] is False and i['available_updates'][0]['security'] == 'ja'
print('ok2' if ok else 'FAIL2 %r' % i)
PY
has "$T/py.out" ok1; t $(( $? == 0 )) "Agent: höchstens einmal am Tag, Aufruf genau „versionen pruefen --leise“ ($(head -c 200 "$T/py.out"))"
has "$T/py.out" ok2; t $(( $? == 0 )) "Agent: available_updates nur bekannte Werkzeuge, nur gültige Werte, Sicherheit/Hauptversion streng"
root_grep -q "subprocess.Popen(\['bash', ROOT_SCRIPT, 'versionen', 'pruefen', '--leise'\]" && ! grep -qE "ROOT_SCRIPT, 'versionen', '(update|aktualisieren)'" "$RSRC"; t $(( $? == 0 )) "Agent ruft nie „versionen update“ auf"

echo "versionen_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
