#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für FediFetcher in server/ghostnode-root.sh (Block „gn-fedifetcher“, Modul 59) – nur mit Mocks:
# git/pip/venv/systemctl/Rails sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc, keine echten Konten.
# Aufruf: bash tools/tests/fedifetcher_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd); SCRIPT="$REPO/server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
bash -n "$REPO/server/module/59-fedifetcher.sh"; t $(( $? == 0 )) "bash -n Modul 59"

# ---- Umgebung + Blöcke
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
FF_BASE=$T/opt/fedifetcher; FF_STATE_BASE=$T/var/ghostnode-fedifetcher; FF_UNIT_DIR=$T/systemd; FF_DARF=$T/sbin/ghostnode-fedifetcher-darf
FF_LOG=$T/fedifetcher.log; FF_REQ_DIR=$REPO/server/fedifetcher
mkdir -p "$FF_UNIT_DIR" "$T/sbin" "$T/opt"
eval "$(root_func conf_source_ok)"; eval "$(root_func save_kv)"
eval "$(sed -n '/^MSTDN_VERSION=/p; /^MSTDN_IMAGE=/p' "$RSRC")"
eval "$(root_block mastodon)"
eval "$(sed -n '/^FF_VERSION=/p; /^FF_COMMIT=/p; /^FF_REQ_SHA256=/p' "$REPO/server/module/59-fedifetcher.sh")"
eval "$(root_block fedifetcher)"
declare -F ff_install ff_an ff_aus ff_status ff_update ff_check ff_cmd ff_remove_all >/dev/null; t $(( $? == 0 )) "gn-fedifetcher-Block gefunden"
MSTDN_LOG=$T/mastodon.log; : > "$MSTDN_LOG"
OUT=$T/out.log; LOG=$T/cmd.log; ARGV=$T/argv.log; : > "$OUT"; : > "$LOG"; : > "$ARGV"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }
install() { local a=(); while [ $# -gt 0 ]; do case "$1" in -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done; command install "${a[@]}"; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; case "$*" in *NextElapseUSecRealtime*) echo "Mon 2026-12-07 23:45:00 UTC" ;; esac; return 0; }
is_active() { return 0; }; dpkg() { echo amd64; }
mstdn_web_running() { return 0; }; mstdn_web_ok() { return 0; }
mstdn_web_tool() { echo '{"v":1,"map":{"moderator":"Moderator","admin":"Admin","owner":"Owner"},"roles":{"7":"Admin","42":"Owner"}}'; }
mstdn_web_log() { echo "WEBLOG $*" >> "$LOG"; }
HAS_SYSTEMD=1; APP_USER=ghostnode; DOMAIN=example.org; WANT="web"; want() { [[ " $WANT " == *" $1 "* ]]; }
printf "MSTDN_HOST='social.example.org'\nMSTDN_INSTALLED='v4.7.7'\nMSTDN_SSO='1'\n" > "$CONF_DIR/mastodon.conf"; chmod 600 "$CONF_DIR/mastodon.conf"
mstdn_load

# python3: echte Python für die Helfer; „-m venv“ legt eine Attrappe an (bin/python protokolliert pip-Aufrufe)
PIP_RC=0; export LOG PIP_RC
python3() {
    echo "python3 $*" >> "$ARGV"
    if [ "${1:-}" = -m ] && [ "${2:-}" = venv ]; then
        mkdir -p "$3/bin"; printf '#!/bin/bash\necho "venv-python $*" >> "$LOG"\ncase "$*" in *" pip "*) exit "${PIP_RC:-0}" ;; esac\nexit 0\n' > "$3/bin/python"; chmod 755 "$3/bin/python"; return 0
    fi
    command python3 "$@"
}
# git: clone legt einen Checkout mit requirements.txt (wie im Commit) an; rev-parse liefert GIT_HEAD
GIT_HEAD=$FF_COMMIT; UP_REQ=$T/upstream-req.txt
printf '%s\n' certifi==2026.11.20 charset-normalizer==3.5.3 defusedxml==0.7.1 idna==3.20 python-dateutil==4.0.0 requests==2.34.2 six==1.17.0 urllib3==2.8.0 xxhash==4.1.0 > "$UP_REQ"
git() {
    echo "git $*" >> "$LOG"
    case "$*" in
        *" clone "*|clone*) local d=${*: -1}; mkdir -p "$d/fedifetcher" "$d/.git"; cp "$UP_REQ" "$d/requirements.txt"; echo 'print(1)' > "$d/find_posts.py"; return 0 ;;
        *rev-parse*) echo "$GIT_HEAD" ;;
    esac
}
# Rails im web-Container: Antwort je Schritt; Argumente werden mitgeschrieben (dürfen nie das Token enthalten)
TOKEN=AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-tOkEn; RAILS_STATUS=ok; RAILS_DOWN=0; RAILS_ACCT=''
mstdn_rails_in() {
    echo "rails $*" >> "$ARGV"
    local st='' acct='' sub='' a
    for a in "$@"; do case "$a" in GN_STEP=*) st=${a#*=} ;; GN_ACCT=*) acct=${a#*=} ;; GN_SUB=*) sub=${a#*=} ;; esac; done
    echo "RAILS $st ${acct}${sub}" >> "$LOG"
    [ "$RAILS_DOWN" = 1 ] && return 1
    case "$st" in
        owner) [ "$sub" = 42 ] && echo 'GNFF={"status":"ok","acct":"Besitzerin"}' || echo 'GNFF={"status":"nouser"}' ;;
        create) if [ "$RAILS_STATUS" = ok ]; then echo "Rails-Warnung auf stdout"; echo "GNFF={\"status\":\"ok\",\"acct\":\"${RAILS_ACCT:-$acct}\",\"app\":7,\"token\":\"$TOKEN\",\"backfill\":true}"
                else echo "GNFF={\"status\":\"$RAILS_STATUS\"}"; fi ;;
        revoke) echo "GNFF={\"status\":\"ok\",\"acct\":\"$acct\",\"app\":7,\"revoked\":1}" ;;
    esac
}
reset() { : > "$OUT"; : > "$LOG"; }

# ---- Pins
ff_pins_ok; t $(( $? == 0 )) "eingetragen: Tag, voller Commit, Hash der Abhängigkeits-Datei"
[[ "$FF_COMMIT" =~ ^[0-9a-f]{40}$ ]] && [ "$FF_VERSION" = v8.2.5 ]; t $(( $? == 0 )) "FediFetcher v8.2.5 mit vollem Commit"
( FF_COMMIT=TODO; ff_pins_ok ); t $(( $? != 0 )) "Commit „TODO“ → abgelehnt"
( FF_REQ_SHA256=$(printf '0%.0s' {1..64}); ff_pins_ok ); t $(( $? != 0 )) "veränderte Abhängigkeits-Datei (Hash) → abgelehnt"
reset; ( FF_COMMIT=TODO; ff_install ) >/dev/null 2>&1; has "$OUT" '^DIE FediFetcher ist nicht fest eingetragen' && [ ! -e "$FF_BASE" ] && [ ! -e "$FF_UNIT_DIR/ghostnode-fedifetcher@.service" ]; t $(( $? == 0 )) "install verweigert ohne Pins und legt nichts an"
R=$(ff_req_file); n=$(grep -c '==' "$R"); h=$(grep -c -- '--hash=sha256:[0-9a-f]\{64\}' "$R")
[ "$n" = 9 ] && [ "$h" -ge 9 ]; t $(( $? == 0 )) "Abhängigkeits-Datei: 9 Pakete, jedes mit SHA-256 ($h Hashes)"

# ---- Bau: falscher Commit → Abbruch; Abhängigkeiten passen nicht → Abbruch; pip nur mit --require-hashes
reset; ( GIT_HEAD=$(printf 'a%.0s' {1..40}); ff_install ) >/dev/null 2>&1; rc=$?
t $(( rc != 0 )) "install bricht bei falschem Commit ab"
has "$OUT" 'WARN FediFetcher v8.2.5: Commit a+ passt NICHT' && [ ! -d "$FF_BASE/v8.2.5" ] && [ ! -d "$FF_BASE/v8.2.5.neu" ]; t $(( $? == 0 )) "… mit Hinweis, ohne Code-Ordner"
reset; cp "$UP_REQ" "$T/req.bak"; sed -i 's/^requests==.*/requests==2.99.0/' "$UP_REQ"; ( ff_install ) >/dev/null 2>&1; rc=$?; cp "$T/req.bak" "$UP_REQ"
t $(( rc != 0 )) "Abhängigkeiten des Commits ≠ feste Liste → Abbruch"; ! grep -q 'venv-python' "$LOG"; t $(( $? == 0 )) "… bevor pip läuft"
reset; ( PIP_RC=1; ff_install ) >/dev/null 2>&1; t $(( $? != 0 )) "pip-Fehler (z. B. Hash falsch) → Abbruch"; [ ! -d "$FF_BASE/v8.2.5" ]; t $(( $? == 0 )) "… ohne Code-Ordner"
reset; ( ff_install ) > "$T/screen.txt" 2>&1; is "$?" 0 "install läuft durch $(grep DIE "$OUT")"
D=$FF_BASE/v8.2.5
grep -q "venv-python -I -m pip install .*--require-hashes --only-binary=:all: --no-deps -r $R" "$LOG"; t $(( $? == 0 )) "pip nur mit --require-hashes, nur Wheels, feste Datei"
[ -x "$D/ghostnode-lauf" ] && [ -f "$D/.ghostnode-build" ] && [ ! -e "$D/src/.git" ] && [ ! -e "$D.neu" ]; t $(( $? == 0 )) "Code unter /opt/…/v8.2.5, ohne .git, Bau-Marke gesetzt"
has "$LOG" "^chown -R root:root -- $D.neu" && has "$LOG" '^svc_user gn-fetcher$'; t $(( $? == 0 )) "Code gehört root; eigener Benutzer gn-fetcher"
grep -q "git clone -q --depth 1 --branch v8.2.5 .* https://github.com/nanos/FediFetcher" "$LOG"; t $(( $? == 0 )) "Quelle: offizielles Repository, fester Tag"
reset; ( ff_install ) >/dev/null 2>&1; ! grep -q 'git clone' "$LOG"; t $(( $? == 0 )) "zweites install: kein neuer Bau (Marke gleich)"

# ---- Units: Härtung, Credential, Not-Aus-Prüfung, Timer
S=$FF_UNIT_DIR/ghostnode-fedifetcher@.service; TM=$FF_UNIT_DIR/ghostnode-fedifetcher@.timer
for l in 'User=gn-fetcher' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'ProtectHome=true' 'PrivateTmp=true' 'PrivateDevices=true' 'CapabilityBoundingSet=' \
         'RestrictSUIDSGID=true' 'SystemCallFilter=@system-service' 'UMask=0077' "ReadWritePaths=$FF_STATE_BASE/%i" "LoadCredential=config:$CONF_DIR/fedifetcher/%i.json" \
         "ExecCondition=\+$FF_DARF %i" "ExecStart=$D/ghostnode-lauf %i" 'Type=oneshot'; do
    grep -qx -- "$l" "$S" || grep -qxE -- "$l" "$S"; t $(( $? == 0 )) "Unit: $l"
done
is "$(grep -c '^ReadWritePaths=' "$S")" 1 "Unit: genau ein beschreibbarer Pfad"
! grep -qiE '^Environment|token' <(grep -v '^#' "$S"); t $(( $? == 0 )) "Unit: kein Token, keine Umgebung"
grep -qx 'OnCalendar=\*:0/15' "$TM" && grep -qx 'RandomizedDelaySec=300' "$TM"; t $(( $? == 0 )) "Timer: alle 15 Minuten, zufällig bis 5 Minuten später"
is "$(stat -c %a "$FF_DARF")/$(stat -c %a "$CONF_DIR/fedifetcher")/$(stat -c %a "$FF_STATE_BASE")" "755/700/711" "Rechte: Prüfprogramm 0755, Zugangsordner 0700, Zustand 0711"

# ---- an: Zugang nur lesen, Datei 0600, nie in argv/Ausgabe
reset; : > "$ARGV"; ( ARGS=(); ff_cmd an @alice ) > "$T/an.txt" 2>&1; is "$?" 0 "fetcher an @alice $(grep DIE "$OUT")"
C=$CONF_DIR/fedifetcher/alice.json
is "$(stat -c %a "$C")" 600 "Zugangsdatei 0600"
command python3 -I - "$C" "$TOKEN" "$FF_STATE_BASE" <<'PY'; t $(( $? == 0 )) "Konfiguration: Token, Instanz, Vorgaben (200/80/80/80/1/40/1/24), eigener Zustand"
import json, sys
c = json.load(open(sys.argv[1])); s = sys.argv[3] + "/alice"
want = {"server": "social.example.org", "access-token": sys.argv[2], "home-timeline-length": 200, "max-followings": 80, "max-followers": 80, "max-follow-requests": 80,
        "from-notifications": 1, "max-posts-per-account": 40, "backfill-with-context": 1, "lock-hours": 24, "state-dir": s, "lock-file": s + "/lock.lock", "reply-interval-in-hours": 0}
sys.exit(0 if all(c.get(k) == v for k, v in want.items()) else 1)
PY
! grep -rqF "$TOKEN" "$ARGV" "$OUT" "$LOG" "$T/an.txt" "$MSTDN_LOG" "$FF_CONF" "$FF_LOG" "$FF_UNIT_DIR"; t $(( $? == 0 )) "Token nie in argv, Ausgabe, Protokoll, fedifetcher.conf oder Units"
is "$(grep -rlF "$TOKEN" "$T" | grep -v '\.rootsrc' | sort | tr '\n' ' ')" "$C " "Token steht nur in alice.json"
grep -q 'GN_SCOPES=read:search read:statuses read:accounts read:follows read:lists read:notifications' "$ARGV" && ! grep -qE 'write|admin:' <<<"$FF_SCOPES"; t $(( $? == 0 )) "genau die Lese-Rechte, kein write/admin"
has "$LOG" '^systemctl enable --now ghostnode-fedifetcher@alice\.timer$'; t $(( $? == 0 )) "Timer für @alice an"
ff_load; is "$FF_KONTEN/$FF_APP/$FF_FORK_BACKFILL" "alice/7/an" "fedifetcher.conf: Konto, App-ID, Fork-Backfill"
is "$(stat -c %a "$FF_CONF")" 600 "fedifetcher.conf 0600"
reset; ( ff_cmd an @alice ) >/dev/null 2>&1; ! grep -q 'RAILS create' "$LOG" && has "$OUT" 'schon an'; t $(( $? == 0 )) "an ohne --neu: Token bleibt (kein neues)"
reset; ( ff_cmd an @alice --neu ) >/dev/null 2>&1; grep -q 'RAILS create alice' "$LOG"; t $(( $? == 0 )) "an --neu: neues Token"

# ---- an ohne Konto → Besitzerin über den Rollen-Export; abgelehnt: fremde Domain, gesperrt, Bot, ungültig
reset; ( ff_cmd an ) >/dev/null 2>&1; grep -q 'RAILS owner 42' "$LOG" && grep -q 'RAILS create Besitzerin' "$LOG" && [ -s "$CONF_DIR/fedifetcher/Besitzerin.json" ]; t $(( $? == 0 )) "ohne @konto: Konto der Besitzerin (sub 42 → @Besitzerin)"
reset; ( mstdn_web_tool() { echo '{"v":1,"map":{"moderator":"M","admin":"A","owner":"O"},"roles":{"7":"A"}}'; }; ff_cmd an ) >/dev/null 2>&1; has "$OUT" '^DIE Konto der Besitzerin nicht bestimmbar'; t $(( $? == 0 )) "Besitzerin nicht bestimmbar → @konto verlangt"
reset; ( ff_cmd an @bob@mastodon.social ) >/dev/null 2>&1; has "$OUT" '^DIE @bob@mastodon\.social ist kein Konto dieser Instanz' && ! grep -q RAILS "$LOG"; t $(( $? == 0 )) "fremde Domain abgelehnt (ohne Mastodon zu fragen)"
reset; ( ff_cmd an @bob@social.example.org ) >/dev/null 2>&1; grep -q 'RAILS create bob' "$LOG"; t $(( $? == 0 )) "@konto@eigene-instanz erlaubt"
for st in suspended bot disabled nouser; do
    reset; ( RAILS_STATUS=$st; ff_cmd an @carol ) >/dev/null 2>&1; rc=$?
    t $(( rc != 0 )) "Konto „$st“ abgelehnt"; [ ! -e "$CONF_DIR/fedifetcher/carol.json" ] && ! grep -q carol "$FF_CONF"; t $(( $? == 0 )) "… keine Datei, nicht eingetragen ($st)"
done
reset; ( ff_cmd an '@x;rm' ) >/dev/null 2>&1; has "$OUT" '^DIE Ungültiger Kontoname'; t $(( $? == 0 )) "ungültiger Name abgelehnt"
reset; ( RAILS_DOWN=1; ff_cmd an @dave ) >/dev/null 2>&1; has "$OUT" '^DIE Mastodon antwortet nicht' && [ ! -e "$CONF_DIR/fedifetcher/dave.json" ]; t $(( $? == 0 )) "Mastodon antwortet nicht → nichts gespeichert"

# ---- status: Konten, letzter/nächster Lauf, übersprungen – nie das Token
mkdir -p "$FF_STATE_BASE/alice"; echo "1765150000 1765150042 0" > "$FF_STATE_BASE/alice/.letzter-lauf"; echo "1765150500 Not-Aus der Webseite" > "$FF_STATE_BASE/.uebersprungen-alice"
reset; ( ff_cmd status ) > "$T/st.txt" 2>&1
grep -q '@alice .*letzter Lauf: .*(ok, 42 s) · nächster: Mon 2026-12-07 23:45:00 UTC' "$T/st.txt" && grep -q 'zuletzt übersprungen: .* – Not-Aus der Webseite' "$T/st.txt"; t $(( $? == 0 )) "status: letzter + nächster Lauf, übersprungen"
grep -q 'Backfill des Mastodon-Forks.*: an' "$T/st.txt" && grep -q 'nur lesen (read:search' "$T/st.txt" && ! grep -qF "$TOKEN" "$T/st.txt"; t $(( $? == 0 )) "status: Fork-Backfill und Rechte, kein Token"
CMD=mastodon; eval "$(root_func gn_lock_readonly)"
ARGS=(fetcher status); gn_lock_readonly; t $(( $? == 0 )) "fetcher status braucht keine globale Sperre"
ARGS=(fetcher); gn_lock_readonly; t $(( $? == 0 )) "fetcher (= status) braucht keine globale Sperre"
ARGS=(fetcher an); gn_lock_readonly; t $(( $? != 0 )) "fetcher an sperrt"
ARGS=(rollen); gn_lock_readonly; t $(( $? != 0 )) "mastodon rollen sperrt weiter"
ARGS=(status); gn_lock_readonly; t $(( $? == 0 )) "mastodon status bleibt lesend"

# ---- check
chmod 600 "$CONF_DIR/fedifetcher/"*.json
reset; ff_check; has "$OUT" '^OK FediFetcher \(v8\.2\.5\) für'; t $(( $? == 0 )) "check: Zeile, wenn an"
chmod 640 "$C"; reset; ff_check; has "$OUT" '^FAIL FediFetcher @alice: Zugangsdatei fehlt oder ist nicht 0600'; t $(( $? == 0 )) "check: falsche Rechte gemeldet"; chmod 600 "$C"
echo "1 2 1" > "$FF_STATE_BASE/alice/.letzter-lauf"; reset; ff_check; has "$OUT" '^WARN FediFetcher @alice: letzter Lauf mit Fehler 1'; t $(( $? == 0 )) "check: Fehler im letzten Lauf"

# ---- Not-Aus/Wartung: ExecCondition-Programm (als root) überspringt
W=$T/web; mkdir -p "$W/inc/core" "$T/bin"; : > "$W/inc/core/common.php"
printf '#!/bin/bash\nprintf "%%s" "$FAKE_FLAGS"\n' > "$T/bin/runuser"; chmod 755 "$T/bin/runuser"
( WEB_DIR=$W; ff_darf_text ) > "$T/darf"; chmod 755 "$T/darf"
for c in 'false false 0 -' 'true false 1 Not-Aus der Webseite' 'false true 1 Wartungsmodus der Webseite' 'x x 1 Zustand der Webseite unklar'; do
    read -r p w want why <<<"$c"
    if [ "$p" = x ]; then fl='<b>Fatal</b>'; else fl="{\"panik\":$p,\"wartung\":$w}"; fi
    rm -f "$FF_STATE_BASE/.uebersprungen-alice"
    PATH=$T/bin:$PATH FAKE_FLAGS=$fl bash "$T/darf" alice > "$T/darf.out" 2>&1; rc=$?
    is "$rc" "$want" "Prüfung vor dem Lauf: panik=$p wartung=$w → $([ "$want" = 0 ] && echo laufen || echo überspringen)"
    if [ "$want" = 1 ]; then grep -q "$why" "$FF_STATE_BASE/.uebersprungen-alice" 2>/dev/null; t $(( $? == 0 )) "… Grund gemerkt: $why"; fi
done
bash "$T/darf" '../x' >/dev/null 2>&1; t $(( $? == 1 )) "Prüfung: ungültiger Kontoname → nicht laufen"
( WANT=""; ff_darf_text ) | grep -q "^web=''$"; t $(( $? == 0 )) "ohne Webseite auf diesem Server: keine Abfrage (nur Timer)"

# ---- ein Lauf: Token aus LoadCredential, Ausgabe geschwärzt, Ergebnis gemerkt
FD=$T/lauf; mkdir -p "$FD/venv/bin" "$FD/src" "$T/cred" "$FF_STATE_BASE/alice"; cp "$C" "$T/cred/config"
printf '#!/bin/bash\necho "args $*"\necho "Error getting user ID for user with token AbCdE*****tOkEn. Status code: 401"\necho "Authorization: Bearer %s"\nexit 3\n' "$TOKEN" > "$FD/venv/bin/python"; chmod 755 "$FD/venv/bin/python"
ff_lauf_text "$FD" > "$FD/ghostnode-lauf"; chmod 755 "$FD/ghostnode-lauf"
CREDENTIALS_DIRECTORY=$T/cred bash "$FD/ghostnode-lauf" alice > "$T/lauf.out" 2>&1; rc=$?
is "$rc" 3 "Lauf: Rückgabe von FediFetcher wird weitergegeben"
grep -q "args -E -s $FD/src/find_posts.py -c $T/cred/config" "$T/lauf.out"; t $(( $? == 0 )) "Lauf: nur der Pfad der Zugangsdatei in argv"
! grep -qF -e "$TOKEN" -e 'AbCdE*****tOkEn' "$T/lauf.out" && grep -q 'with token •••' "$T/lauf.out" && grep -q 'Bearer •••' "$T/lauf.out"; t $(( $? == 0 )) "Lauf: Token (auch gekürzt) im Protokoll geschwärzt"
read -r _ _ lrc < "$FF_STATE_BASE/alice/.letzter-lauf"; is "$lrc" 3 "Lauf: Ergebnis in .letzter-lauf"
bash "$FD/ghostnode-lauf" alice > /dev/null 2>&1; t $(( $? == 1 )) "Lauf ohne LoadCredential bricht ab"

# ---- update: Version wechselt → neu gebaut, Vorgaben aufgefrischt, Token bleibt, kein neues Token
echo '{"server":"social.example.org","access-token":"'"$TOKEN"'","max-followings":5}' > "$C"; chmod 600 "$C"
echo "alt" > "$D/.ghostnode-build"
reset; ( ff_update ) >/dev/null 2>&1; is "$?" 0 "update läuft durch $(grep -E 'DIE|WARN' "$OUT")"
grep -q 'git clone' "$LOG" && ! grep -q 'RAILS create' "$LOG"; t $(( $? == 0 )) "update: neu gebaut (Marke geändert), kein neues Token"
command python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); sys.exit(0 if c["max-followings"]==80 and c["access-token"]==sys.argv[2] else 1)' "$C" "$TOKEN"; t $(( $? == 0 )) "update: Vorgaben aufgefrischt, Token bleibt"
is "$(stat -c %a "$C")" 600 "update: Datei bleibt 0600"
mkdir -p "$FF_BASE/v8.0.0"; reset; echo alt > "$D/.ghostnode-build"; ( ff_update ) >/dev/null 2>&1; [ ! -d "$FF_BASE/v8.0.0" ]; t $(( $? == 0 )) "update: alte Fassungen weg"
reset; ( FF_KONTEN=''; ff_save; ff_update ) >/dev/null 2>&1; ! grep -q 'git clone' "$LOG"; t $(( $? == 0 )) "update ohne aktive Konten: nichts installiert"
grep -q 'if declare -F ff_update >/dev/null; then ff_update || true; fi' "$REPO/server/module/37-mastodon.sh"; t $(( $? == 0 )) "ghostnode update (mstdn_install) ruft ff_update"
ff_load; FF_KONTEN="alice Besitzerin bob"; ff_save

# ---- aus: Widerruf in Mastodon, Dateien + Timer weg; Mastodon down → Widerruf offen, update holt nach
reset; ( ff_cmd aus @alice ) >/dev/null 2>&1
grep -q 'RAILS revoke alice' "$LOG" && [ ! -e "$C" ] && [ ! -e "$FF_STATE_BASE/alice" ] && has "$LOG" '^systemctl disable --now ghostnode-fedifetcher@alice\.timer$'; t $(( $? == 0 )) "aus @alice: widerrufen, Datei/Zustand/Timer weg"
ff_load; is "$FF_KONTEN" "Besitzerin bob" "aus: nur dieses Konto ausgetragen"; [ -e "$S" ]; t $(( $? == 0 )) "andere Konten: Units bleiben"
reset; ( RAILS_DOWN=1; ff_cmd aus @bob ) >/dev/null 2>&1; rc=$?
ff_load; t $(( rc != 0 )) "aus bei nicht erreichbarem Mastodon: Rückgabe 1"; is "$FF_WIDERRUF" "bob" "… Widerruf offen gemerkt"; [ ! -e "$CONF_DIR/fedifetcher/bob.json" ]; t $(( $? == 0 )) "… Datei trotzdem gelöscht"
reset; ( ff_update ) >/dev/null 2>&1; ff_load; grep -q 'RAILS revoke bob' "$LOG" && [ -z "$FF_WIDERRUF" ]; t $(( $? == 0 )) "update holt den Widerruf nach"
reset; ( ff_cmd aus ) >/dev/null 2>&1; ff_load
grep -q 'RAILS revoke Besitzerin' "$LOG" && [ -z "$FF_KONTEN" ] && [ ! -e "$S" ] && [ ! -e "$TM" ] && [ ! -e "$FF_DARF" ] && [ ! -e "$FF_BASE" ] && [ "$FF_APP" = 7 ]; t $(( $? == 0 )) "aus (alle): Units, Prüfprogramm, Code weg; App-ID bleibt"
reset; ( ff_cmd status ) > "$T/st2.txt" 2>&1; grep -q '^FediFetcher: aus' "$T/st2.txt"; t $(( $? == 0 )) "status: aus"

# ---- mastodon remove: alles weg (Widerruf vorher)
reset; ( ff_cmd an @erin ) >/dev/null 2>&1; reset; ( ff_remove_all ) >/dev/null 2>&1
grep -q 'RAILS revoke erin' "$LOG" && [ ! -e "$FF_CONF" ] && [ ! -e "$CONF_DIR/fedifetcher" ] && [ ! -e "$FF_STATE_BASE" ] && [ ! -e "$S" ]; t $(( $? == 0 )) "remove: Widerruf, Zugänge, Zustand, Units weg"
awk '/^mstdn_remove\(\) \{/,/^}/' "$REPO/server/module/37-mastodon.sh" | awk '/ff_remove_all/{a=NR} /mstdn_dc down/{b=NR} END{exit !(a && b && a < b)}'; t $(( $? == 0 )) "mastodon remove: FediFetcher-Widerruf VOR dem Abschalten der Container"
grep -q 'if declare -F ff_check >/dev/null; then ff_check; fi' "$REPO/server/module/37-mastodon.sh"; t $(( $? == 0 )) "ghostnode check (mstdn_check) meldet FediFetcher"

# ---- Befehle: keine Überdeckung (Regression „rollen“), Hilfe, Vervollständigung, Katalog, Modul, Doku
root_func cmd_mastodon > "$T/cm.sh"
command python3 -I - "$T/cm.sh" <<'PY' > "$T/dup.txt"; t $(( $? == 0 )) "cmd_mastodon: jeder Unterbefehl genau einmal ($(cat "$T/dup.txt"))"
import re, sys
src = open(sys.argv[1]).read()
body = src[src.index('case "$sub" in'):]
labs = []
for line in body.splitlines():
    m = re.match(r'\s{8}([A-Za-z0-9|_*-]+)\)', line)
    if m: labs += [x for x in m.group(1).split('|') if x != '*']
d = sorted({x for x in labs if labs.count(x) > 1})
print(", ".join(d) if d else "keine doppelt"); sys.exit(1 if d else 0)
PY
grep -qE '^        fetcher\|fedifetcher\) ff_cmd ' "$T/cm.sh" && grep -qE '^        rollen\|roles\) mstdn_roles_sync full' "$T/cm.sh" && grep -qE '^        farben\|rollenfarben\) ' "$T/cm.sh"; t $(( $? == 0 )) "fetcher → ff_cmd; rollen bleibt Abgleich, farben bleibt Farben"
! grep -qE '^    (fetcher|fedifetcher)[|)]' "$SCRIPT"; t $(( $? == 0 )) "kein gleichnamiger Hauptbefehl"
out=$(bash "$SCRIPT" hilfe 2>/dev/null); grep -q 'fetcher \[status|an \[@konto …\] \[--neu\]|aus \[@konto …\]\]' <<<"$out"; t $(( $? == 0 )) "Hilfe: mastodon fetcher"
grep -q 'abzeichen farben rollen quelle bauen fetcher" -- "\$cur"' "$SCRIPT" && grep -q '\[ "\$prev" = fetcher \] && \[ "\$COMP_CWORD" -eq 3 \]' "$SCRIPT"; t $(( $? == 0 )) "Tab-Vervollständigung: fetcher + status/an/aus"
grep -q '^gn_modul_ok 59-fedifetcher\.sh && \. "\$GN_MOD_DIR/59-fedifetcher\.sh"' "$SCRIPT"; t $(( $? == 0 )) "Modul 59 wird geladen"
kat=$(bash "$SCRIPT" ui-katalog 2>/dev/null)
command python3 -I -c 'import json,sys; d={e["id"]:e for e in json.loads(sys.argv[1])["befehle"]}
s,a,o=d["mastodon-fetcher-status"],d["mastodon-fetcher-an"],d["mastodon-fetcher-aus"]
assert s["nur_lesen"] and s["argv"]==["mastodon","fetcher","status"]
assert a["argv"]==["mastodon","fetcher","an","{konto}"] and not a["nur_lesen"] and a["params"][0]["pflicht"] is False
assert o["gefahr"] and o["argv"]==["mastodon","fetcher","aus","{konto}"]' "$kat"; t $(( $? == 0 )) "UI-Katalog: status nur lesen, an, aus (Bestätigung)"
grep -q 'nanos/FediFetcher' "$REPO/docs/third-party.md" && grep -q 'Copyright (c) Michael Thomas' "$REPO/docs/third-party.md" && grep -q 'v8\.2\.5' "$REPO/server/ROOTSERVER.md" && grep -q 'MIT' "$REPO/server/module/59-fedifetcher.sh"; t $(( $? == 0 )) "Lizenz/Quelle dokumentiert (third-party.md, ROOTSERVER.md, Modul)"
echo "fedifetcher_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
