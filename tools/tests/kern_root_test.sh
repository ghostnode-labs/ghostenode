#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen/Funktionen werden vom eval-geladenen Quelltext benutzt
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Sicherheits-Kernfunktionen von server/ghostnode-root.sh (siehe server/ARCHITEKTUR.md, Abschnitt 5):
#   S5 ERR-Trap ohne Befehlstext · S2 Konfiguration nur aus sicheren Dateien · S3 Geheimnisse nicht exportiert
#   S1 globale Sperre · S4 NodeSource-Schlüssel mit festem Fingerabdruck · S6 Zustand von install/update
# Keine echten Dienste: alles unter einem Temp-Ordner, Funktionen aus dem Quelltext (root_func), externe Befehle als Platzhalter.
# Aufruf: bash tools/tests/kern_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
tz() { t $(( $1 == 0 )) "$2"; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { if grep -qF -- "$2" "$1"; then t 1 "$3"; else t 0 "$3 (fehlt: „$2“ in $(head -c 400 "$1"))"; fi; }
hasnt() { if grep -qF -- "$2" "$1"; then t 0 "$3 (unerwartet: „$2“)"; else t 1 "$3"; fi; }

# ---- S5: ERR-Trap zeigt Datei:Zeile + Funktion, nie den Befehl (der könnte ein Passwort enthalten)
hasnt "$RSRC" 'BASH_COMMAND' "S5: \$BASH_COMMAND kommt im Root-Script nicht mehr vor"
grep -q "^trap 'gn_err_trap \"\$LINENO\"' ERR\$" "$RSRC"; tz $? "S5: ERR-Trap ruft gn_err_trap mit der Zeile auf"
mkdir -p "$T/s5"
printf '%s\n' 'modfn() { local pw=GEHEIM-s5-123; false "--password=$pw"; }' > "$T/s5/99-test.sh"
{ echo 'set -Eeuo pipefail'; echo 'c_err=; c_0='; root_func gn_err_trap; echo "trap 'gn_err_trap \"\$LINENO\"' ERR"
  echo ". \"$T/s5/99-test.sh\""; echo 'aussen() { modfn; }'; echo 'aussen'; } > "$T/s5/main.sh"
bash "$T/s5/main.sh" > "$T/s5/out" 2>&1; t $(( $? != 0 )) "S5: Fehler bricht weiter ab"
hasnt "$T/s5/out" "GEHEIM-s5-123" "S5: Geheimnis aus dem Befehl erscheint nicht"
has "$T/s5/out" "Abbruch in 99-test.sh:1" "S5: Modul-Datei und Zeile genannt"
has "$T/s5/out" "Funktion modfn ← aussen" "S5: Funktion und Aufrufer genannt"
{ echo 'set -Eeuo pipefail'; echo 'c_err=; c_0='; root_func gn_err_trap; echo "trap 'gn_err_trap \"\$LINENO\"' ERR"; echo 'x=1'; echo 'false "GEHEIM-oben"'; } > "$T/s5/top.sh"
bash "$T/s5/top.sh" > "$T/s5/out2" 2>&1; L=$(grep -n '^false "GEHEIM-oben"$' "$T/s5/top.sh" | cut -d: -f1)
has "$T/s5/out2" "Abbruch in top.sh:$L (Funktion main)" "S5: Fehler außerhalb einer Funktion → Einstieg:Zeile (main)"
hasnt "$T/s5/out2" "GEHEIM-oben" "S5: auch dort kein Befehlstext"

# ---- S2: Einstellungsdateien werden nur geladen, wenn nur root (bzw. der ausführende Benutzer) sie ändern kann
eval "$(root_func conf_source_ok)"
die() { echo "DIE $*"; exit 1; }
S2=$T/s2; mkdir -p "$S2/etc"; chmod 700 "$S2/etc"
printf "A='1'\n" > "$S2/etc/gut.conf"; chmod 600 "$S2/etc/gut.conf"
( conf_source_ok "$S2/etc/gut.conf" ) > "$S2/out" 2>&1; tz $? "S2: eigene Datei 0600 in 0700-Ordner wird geladen"
( conf_source_ok "$S2/etc/fehlt.conf" ) > "$S2/out" 2>&1; is "$?" "1" "S2: fehlende Datei → 1 (nichts laden)"
cp "$S2/etc/gut.conf" "$S2/etc/alle.conf"; chmod 666 "$S2/etc/alle.conf"
( conf_source_ok "$S2/etc/alle.conf" ) > "$S2/out" 2>&1; t $(( $? != 0 )) "S2: für Andere beschreibbar → Abbruch"
has "$S2/out" "Unsichere Einstellungsdatei" "S2: klare Meldung"
cp "$S2/etc/gut.conf" "$S2/etc/gruppe.conf"; chmod 620 "$S2/etc/gruppe.conf"
( conf_source_ok "$S2/etc/gruppe.conf" ) > /dev/null 2>&1; t $(( $? != 0 )) "S2: für die Gruppe beschreibbar → Abbruch"
mkdir -p "$S2/offen"; chmod 777 "$S2/offen"; cp "$S2/etc/gut.conf" "$S2/offen/x.conf"; chmod 600 "$S2/offen/x.conf"
( conf_source_ok "$S2/offen/x.conf" ) > /dev/null 2>&1; t $(( $? != 0 )) "S2: Ordner für Andere beschreibbar (Datei austauschbar) → Abbruch"
ln -s "$S2/etc/alle.conf" "$S2/etc/link.conf"
( conf_source_ok "$S2/etc/link.conf" ) > /dev/null 2>&1; t $(( $? != 0 )) "S2: Verknüpfung auf unsichere Datei → Abbruch"
ln -s "$S2/offen/x.conf" "$S2/etc/link2.conf"
( conf_source_ok "$S2/etc/link2.conf" ) > /dev/null 2>&1; t $(( $? != 0 )) "S2: Verknüpfung in unsicheren Ordner → Abbruch"
if [ "$(id -u)" = 0 ] && id nobody >/dev/null 2>&1; then
    cp "$S2/etc/gut.conf" "$S2/etc/fremd.conf"; chown nobody "$S2/etc/fremd.conf"; chmod 600 "$S2/etc/fremd.conf"
    ( conf_source_ok "$S2/etc/fremd.conf" ) > /dev/null 2>&1; t $(( $? != 0 )) "S2: Datei gehört einem anderen Benutzer → Abbruch"
fi
# load_conf: unsichere setup.conf wird NICHT ausgeführt
eval "$(root_func load_conf)"
CONF_DIR=$S2/cd; CONF=$CONF_DIR/setup.conf; SECRETS=$CONF_DIR/secrets.env; mkdir -p "$CONF_DIR"; chmod 750 "$CONF_DIR"
printf "DOMAIN='example.org'\ntouch %s\n" "$S2/ausgefuehrt" > "$CONF"; chmod 666 "$CONF"
( load_conf ) > "$S2/out" 2>&1; t $(( $? != 0 )) "S2: load_conf bricht bei unsicherer setup.conf ab"
[ ! -e "$S2/ausgefuehrt" ]; tz $? "S2: Inhalt der unsicheren setup.conf wurde nicht ausgeführt"
chmod 600 "$CONF"; printf "DOMAIN='example.org'\n" > "$CONF"; printf "DB_PASS='x'\n" > "$SECRETS"; chmod 600 "$SECRETS"
( load_conf; [ "$DOMAIN" = example.org ] && [ "$DB_PASS" = x ] ) > /dev/null 2>&1; tz $? "S2: sichere Dateien werden wie bisher geladen"
# jede Stelle, die eine Einstellungsdatei als Bash lädt, prüft sie vorher (Ausnahme: die erzeugten Programme in gn-cron – lesen selbst, laufen ohne diese Funktionen)
grep -nE '(^|[;{(&|]\s*|then\s+|&&\s*)(\.|source)\s+"?\$' "$HERE/../../server/ghostnode-root.sh" "$HERE"/../../server/lib/*.sh "$HERE"/../../server/module/*.sh \
    | grep -v 'GN_MOD_DIR' | grep -v 'GN_LIB_DIR' | grep -v 'conf_source_ok' | grep -vE '/(23-cron)\.sh:' | sed 's#^.*/server/##' > "$S2/ungeprueft" || true
[ ! -s "$S2/ungeprueft" ]; tz $? "S2: keine ungeprüfte Einstellungsdatei mehr: $(head -c 400 "$S2/ungeprueft")"

# ---- S3: Geheimnisse aus secrets.env sind nach load_conf Shell-Variablen, aber NICHT in der Umgebung von Kindprozessen
eval "$(awk '/^SECRET_VARS=\(/ {f=1} f {print} f && /\)$/ {exit}' "$RSRC")"
t $(( ${#SECRET_VARS[@]} > 30 )) "S3: Liste der Geheimnisse gelesen (${#SECRET_VARS[@]})"
eval "$(root_func gn_secrets_unexport)"
S3=$T/s3; CONF_DIR=$S3/etc; CONF=$CONF_DIR/setup.conf; SECRETS=$CONF_DIR/secrets.env; mkdir -p "$CONF_DIR"; chmod 750 "$CONF_DIR"
printf "DOMAIN='example.org'\n" > "$CONF"; chmod 600 "$CONF"
: > "$SECRETS"; chmod 600 "$SECRETS"
for v in "${SECRET_VARS[@]}"; do printf "%s='GEHEIM-%s-s3'\n" "$v" "$v" >> "$SECRETS"; done
cat > "$S3/kind.sh" <<'EOK'
#!/bin/sh
env
EOK
chmod 755 "$S3/kind.sh"
# DISCORD_TOKEN kommt zusätzlich schon exportiert aus der Umgebung des Aufrufers (z. B. „DISCORD_TOKEN=… ghostnode install --yes“)
( export DISCORD_TOKEN=aus-der-umgebung; load_conf; [ "$DB_PASS" = GEHEIM-DB_PASS-s3 ] || echo "FEHLT DB_PASS"; [ "$DISCORD_TOKEN" = GEHEIM-DISCORD_TOKEN-s3 ] || echo "FEHLT DISCORD_TOKEN"
  "$S3/kind.sh"; bash -c 'env'; runuser() { shift 3; "$@"; }; runuser -u x -- "$S3/kind.sh" ) > "$S3/env.txt" 2>&1
hasnt "$S3/env.txt" "FEHLT" "S3: Werte stehen dem Script weiter als Variablen zur Verfügung"
hasnt "$S3/env.txt" "GEHEIM-" "S3: kein Geheimnis in der Umgebung eines Kindprozesses (sh, bash, runuser)"
hasnt "$S3/env.txt" "aus-der-umgebung" "S3: auch ein schon exportierter Wert aus der Umgebung wird nicht weitergegeben"
n=0; for v in "${SECRET_VARS[@]}"; do grep -q "^$v=" "$S3/env.txt" && n=$((n + 1)); done; is "$n" "0" "S3: keiner der ${#SECRET_VARS[@]} Namen in env"
# ausdrückliche Übergabe für genau einen Aufruf geht weiter (so bekommen Kinder Werte, die sie brauchen)
( load_conf; DB_PASS="$DB_PASS" "$S3/kind.sh" ) | grep -qx 'DB_PASS=GEHEIM-DB_PASS-s3'; tz $? "S3: ausdrücklich übergebener Wert kommt beim Kind an"
grep -q 'set -a; \. "\$SECRETS"' "$RSRC"; t $(( $? != 0 )) "S3: secrets.env wird nirgends mehr mit „set -a“ geladen"

# ---- S1: globale Sperre (flock auf GN_LOCK_FILE, fd 200) – zweiter Lauf wartet bzw. bricht mit 75 ab, Lesebefehle/Ticks nicht
S1=$T/s1; mkdir -p "$S1"; LOCK=$S1/ghostnode.lock
{   echo 'set -Eeuo pipefail'
    echo 'c_err=; c_ok=; c_0=; die() { echo "DIE $*" >&2; exit 1; }'
    echo "GN_LOCK_FILE=$LOCK"
    for f in gn_lock_readonly gn_lock_tick gn_lock_info gn_lock; do root_func "$f"; done
    echo 'GN_LOCK_FD=200'
    cat <<'EOH'
CMD=$1; shift; MODE=$1; shift; ARGS=("$@")
gn_lock
case "$MODE" in
    halten) : > "$S1/bereit.$$"; echo "$$" > "$S1/halter.pid"; for _ in $(seq 1 200); do [ -e "$S1/stop" ] && break; sleep 0.05; done ;;
    reexec) if [ -z "${GN_RE:-}" ]; then GN_RE=1 exec bash "$0" "$CMD" reexec "${ARGS[@]}"; fi
            echo "NACH-EXEC $$"; : > "$S1/reexec.bereit"; for _ in $(seq 1 200); do [ -e "$S1/stop2" ] && break; sleep 0.05; done ;;
    kind) bash "$0" "$CMD" fertig "${ARGS[@]}"; echo "KIND-RC $?" ;;
    fertig) echo "FERTIG $$" ;;
esac
EOH
} > "$S1/h.sh"
sed -i "s#\$S1#$S1#g" "$S1/h.sh"
H() { bash "$S1/h.sh" "$@"; }
warte() { local i; for i in $(seq 1 100); do [ -e "$1" ] && return 0; sleep 0.05; done; return 1; }
rm -f "$S1"/bereit.* "$S1/stop"; H update halten & HP=$!
warte "$S1/halter.pid"; tz $? "S1: erster Lauf hält die Sperre"
[ "$(stat -c %a "$LOCK")" = 600 ]; tz $? "S1: Sperrdatei nur für root (0600)"
grep -q "^$(cat "$S1/halter.pid") update " "$LOCK"; tz $? "S1: Sperrdatei nennt PID und Befehl"
s0=$(date +%s); GN_LOCK_WAIT=1 H update fertig > "$S1/o2" 2>&1; rc=$?; s1=$(date +%s)
is "$rc" "75" "S1: zweiter verändernder Lauf → nach der Wartezeit Code 75"
has "$S1/o2" "läuft schon (PID $(cat "$S1/halter.pid"): update" "S1: Meldung nennt den laufenden Lauf"
has "$S1/o2" "warte bis zu 1 s" "S1: Hinweis auf das Warten"
hasnt "$S1/o2" "FERTIG" "S1: zweiter Lauf hat nichts ausgeführt"
t $(( s1 - s0 >= 1 && s1 - s0 <= 5 )) "S1: Wartezeit eingehalten ($((s1 - s0)) s)"
GN_LOCK_WAIT=0 H certs fertig > "$S1/o3" 2>&1; is "$?" "75" "S1: --warten=0 → sofort Code 75"
for c in "check" "bericht" "crons" "cloud status" "pelican status" "versionen pruefen" "dns pruefen" "backup pruefen" "mail check" "waechter" "waechter pruefen" "logs"; do
    set -- $c; cmd=$1; shift
    timeout 5 env GN_LOCK_WAIT=30 bash "$S1/h.sh" "$cmd" fertig "$@" > "$S1/o4" 2>&1; rc=$?
    { [ "$rc" = 0 ] && grep -q FERTIG "$S1/o4"; }; tz $? "S1: Lesebefehl „$c“ läuft ohne Sperre sofort"
done
for c in "avatare auto" "bann auto" "mastodon auto" "pelican grenzen auto" "firewall tick" "sso admin-sync" "speicher waechter" "dns export"; do
    set -- $c; cmd=$1; shift
    timeout 5 bash "$S1/h.sh" "$cmd" fertig "$@" > "$S1/o5" 2>&1; rc=$?
    { [ "$rc" = 0 ] && grep -q "Übersprungen" "$S1/o5" && ! grep -q FERTIG "$S1/o5"; }; tz $? "S1: Hintergrund-Lauf „$c“ wird still übersprungen (Code 0)"
done
for c in "update" "install" "backup" "secrets" "migrate" "cloud jetzt" "waechter einrichten" "waechter check add x" "pelican install" "mastodon install"; do
    set -- $c; cmd=$1; shift
    GN_LOCK_WAIT=0 bash "$S1/h.sh" "$cmd" fertig "$@" > "$S1/o6" 2>&1; is "$?" "75" "S1: verändernder Befehl „$c“ braucht die Sperre"
done
GN_LOCK_WAIT=abc H update fertig > "$S1/o7" 2>&1; t $(( $? != 0 )) "S1: ungültige Wartezeit abgelehnt"; has "$S1/o7" "Sekunden als Zahl" "S1: klare Meldung bei ungültiger Wartezeit"
# zweiter Lauf wartet und läuft weiter, sobald der erste fertig ist
( sleep 1; : > "$S1/stop" ) & GN_LOCK_WAIT=20 H update fertig > "$S1/o8" 2>&1; rc=$?
is "$rc" "0" "S1: wartender Lauf kommt nach dem Ende des ersten dran"; has "$S1/o8" "Sperre frei – weiter." "S1: Meldung beim Weitermachen"; has "$S1/o8" "FERTIG" "S1: wartender Lauf ausgeführt"
wait "$HP" 2>/dev/null
# Sperre endet mit dem Prozess (auch bei Abbruch)
( H update fertig; exit 3 ) > /dev/null 2>&1; GN_LOCK_WAIT=0 H update fertig > "$S1/o9" 2>&1; is "$?" "0" "S1: Sperre nach Ende des Laufs wieder frei"
# Selbst-Update: exec erbt fd 200 – der neue Prozess wartet nicht auf sich selbst, und die Sperre bleibt durchgehend gehalten
rm -f "$S1/reexec.bereit" "$S1/stop2"; GN_LOCK_WAIT=3 bash "$S1/h.sh" update reexec > "$S1/o10" 2>&1 & RP=$!
warte "$S1/reexec.bereit"; tz $? "S1: nach exec (Selbst-Update) weiter ohne Warten/Abbruch"
has "$S1/o10" "NACH-EXEC $RP" "S1: exec im selben Prozess"
hasnt "$S1/o10" "warte bis" "S1: kein Warten auf die eigene Sperre"
GN_LOCK_WAIT=0 H update fertig > "$S1/o11" 2>&1; is "$?" "75" "S1: Sperre bleibt nach exec gehalten"
: > "$S1/stop2"; wait "$RP"; is "$?" "0" "S1: Lauf nach exec endet normal"
# Aufruf aus einem gesperrten Lauf (z. B. migrate → install): Kind erbt die Sperre, kein Selbst-Blockieren
GN_LOCK_WAIT=2 timeout 10 bash "$S1/h.sh" migrate kind > "$S1/o12" 2>&1; is "$?" "0" "S1: verschachtelter Aufruf läuft durch"; has "$S1/o12" "KIND-RC 0" "S1: Kind bekam die Sperre (geerbt)"
# Verknüpfung als Sperrdatei wird abgelehnt
mv "$LOCK" "$S1/echt.lock"; ln -s "$S1/echt.lock" "$LOCK"; H update fertig > "$S1/o13" 2>&1; t $(( $? != 0 )) "S1: Sperrdatei als Verknüpfung → Abbruch"; rm -f "$LOCK"
# Quelltext: Aufruf vor load_conf, --warten=SEK wird aus den Argumenten genommen, Dienste erben fd 200 nicht, Agent wartet statt zu scheitern
awk '/^gn_lock   # S1/ {a=NR} /^load_conf$/ {b=NR} END {exit !(a && b && a < b)}' "$SCRIPT"; tz $? "S1: Sperre vor load_conf (vor dem ersten verändernden Schritt)"
awk '/^gn_lock   # S1/ {a=NR} /^case "\$CMD" in waechter\|watchdog\)/ {b=NR} END {exit !(a && b && a < b)}' "$SCRIPT"; tz $? "S1: Sperre auch vor dem Wächter-Ausstieg"
( set -- update --warten=7 --yes; eval "$(grep -E '^(_gn_a=\(\); for _a in|set -- \$\{_gn_a)' "$SCRIPT")"; ARGS=("$@"); [ "$GN_LOCK_WAIT" = 7 ] && [ "${ARGS[*]}" = "update --yes" ] ); tz $? "S1: --warten=SEK gesetzt und aus den Argumenten entfernt"
root_func nosd_restart | grep -q '200>&- &'; tz $? "S1: Node-Dienste ohne systemd erben die Sperre nicht"
root_func svc | grep -q 'service "\$name" "\$act" >/dev/null 2>&1 200>&-'; tz $? "S1: init.d-Dienste erben die Sperre nicht"
grep -q "os.environ\['GN_LOCK_WAIT'\] = str(max(30, t // 2))" "$RSRC" && grep -q "finally: os.environ.pop('GN_LOCK_WAIT', None)" "$RSRC"; tz $? "S1: Agent-Aufträge warten auf die Sperre (halbe Auftragszeit)"
grep -q '41 4 \* \* \* root ghostnode-run update bash' "$RSRC"; tz $? "S1: Auto-Update per Cron (wartet mit Standardzeit)"
# echter Einstieg (nur root auf Debian/Ubuntu): bei gehaltener Sperre Code 75, bevor irgendetwas geladen/angelegt wird
. /etc/os-release 2>/dev/null || true
if [ "$(id -u)" = 0 ] && [[ "${ID:-}" =~ ^(debian|ubuntu)$ ]] && command -v flock >/dev/null; then
    exec 9> "$LOCK"; flock -n 9
    GN_LOCK_FILE=$LOCK GN_LOCK_WAIT=1 bash "$SCRIPT" update --yes > "$S1/o14" 2>&1; rc=$?
    exec 9>&-
    is "$rc" "75" "S1: echter Aufruf „ghostnode update“ bei gehaltener Sperre → Code 75"
    has "$S1/o14" "ghostnode läuft schon" "S1: echter Aufruf meldet „läuft schon“"
    GN_LOCK_FILE=$LOCK GN_LOCK_WAIT=1 bash "$SCRIPT" update --warten=abc > "$S1/o15" 2>&1; t $(( $? != 0 )) "S1: echter Aufruf mit --warten=abc abgelehnt"
fi

# ---- S4: NodeSource-Schlüssel nur mit festem Fingerabdruck (gpg --show-keys vor dem Einbauen; Abweichung → nichts geschrieben)
S4=$T/s4; mkdir -p "$S4/g"; chmod 700 "$S4/g"
[[ "$(grep -m1 '^NODESOURCE_FPR=' "$RSRC" | cut -d= -f2)" =~ ^[0-9A-F]{40}$ ]]; tz $? "S4: NODESOURCE_FPR ist ein Fingerabdruck (40 Hex)"
grep -q '^NODESOURCE_FPR=6F71F525282841EEDAF851B42F59B5F99B1BE0B4$' "$RSRC"; tz $? "S4: Fingerabdruck des NodeSource-Hauptschlüssels eingetragen"
hasnt "$RSRC" 'nodesource-repo.gpg.key | gpg' "S4: Schlüssel wird nicht mehr ungeprüft per Pipe eingebaut"
if command -v gpg >/dev/null; then
    gk() { GNUPGHOME=$S4/g gpg --batch --no-tty --pinentry-mode loopback --passphrase '' "$@" >/dev/null 2>&1; }
    gk --quick-gen-key "Test A <a@example.org>" ed25519 sign never; gk --quick-gen-key "Test B <b@example.org>" ed25519 sign never
    FA=$(GNUPGHOME=$S4/g gpg --batch --with-colons --list-keys a@example.org 2>/dev/null | awk -F: '/^fpr/{print $10; exit}')
    GNUPGHOME=$S4/g gpg --batch --armor --export a@example.org > "$S4/a.asc"; GNUPGHOME=$S4/g gpg --batch --armor --export > "$S4/ab.asc"
    eval "$(root_func nodesource_key_ok)"; eval "$(root_func install_node)"
    ( NODESOURCE_FPR=$FA; nodesource_key_ok "$S4/a.asc" ); tz $? "S4: Schlüssel mit erwartetem Fingerabdruck angenommen"
    ( NODESOURCE_FPR=6F71F525282841EEDAF851B42F59B5F99B1BE0B4; nodesource_key_ok "$S4/a.asc" ); t $(( $? != 0 )) "S4: fremder Schlüssel abgelehnt"
    ( NODESOURCE_FPR=$FA; nodesource_key_ok "$S4/ab.asc" ); t $(( $? != 0 )) "S4: Datei mit zusätzlichem Schlüssel abgelehnt"
    printf 'kein schluessel\n' > "$S4/kaputt.asc"; ( NODESOURCE_FPR=$FA; nodesource_key_ok "$S4/kaputt.asc" ); t $(( $? != 0 )) "S4: kaputte Datei abgelehnt"
    # install_node mit Platzhaltern (kein Netz, kein apt): Schlüssel-Datei je Lauf, Ziele im Temp-Ordner
    inode() {   # inode SCHLÜSSELDATEI FPR → Ausgabe in $S4/run.out, Rückgabe = Code
        ( node() { return 1; }; step() { echo "STEP $*"; }; ok() { echo "OK $*"; }; die() { echo "DIE $*"; exit 1; }
          curl() { local o=""; while [ $# -gt 0 ]; do [ "$1" = -o ] && o=$2; shift; done; cp "$KEYSRC" "$o"; }
          apt-get() { echo "APT $*"; }
          KEYSRC=$1 NODESOURCE_FPR=$2 NODESOURCE_KEY_URL=https://example.invalid/key NODESOURCE_KEYRING=$S4/kr/nodesource.gpg NODESOURCE_LIST=$S4/nodesource.list
          install_node ) > "$S4/run.out" 2>&1
    }
    rm -rf "$S4/kr" "$S4/nodesource.list"; inode "$S4/a.asc" 6F71F525282841EEDAF851B42F59B5F99B1BE0B4; rc=$?
    t $(( rc != 0 )) "S4: install_node bricht bei falschem Fingerabdruck ab"; has "$S4/run.out" "nicht den erwarteten Fingerabdruck" "S4: klare Meldung"
    [ ! -e "$S4/kr/nodesource.gpg" ] && [ ! -e "$S4/nodesource.list" ]; tz $? "S4: bei Abweichung weder Schlüsselbund noch Paketquelle geschrieben"
    hasnt "$S4/run.out" "APT" "S4: bei Abweichung kein apt-get"
    inode "$S4/a.asc" "$FA"; tz $? "S4: install_node mit passendem Schlüssel läuft durch $(head -c 300 "$S4/run.out")"
    [ -s "$S4/kr/nodesource.gpg" ] && grep -q "signed-by=$S4/kr/nodesource.gpg" "$S4/nodesource.list"; tz $? "S4: Schlüsselbund + Paketquelle (signed-by) geschrieben"
    GNUPGHOME=$S4/g gpg --batch --show-keys --with-colons "$S4/kr/nodesource.gpg" 2>/dev/null | grep -q "^fpr:::::::::$FA:"; tz $? "S4: eingebauter Schlüsselbund enthält genau den geprüften Schlüssel"
fi

# ---- S6: Zustand von install/update je Schritt; abgebrochener Lauf wird bei check/bericht gemeldet, erfolgreicher Lauf räumt auf
S6=$T/s6; mkdir -p "$S6"
{   echo 'set -Eeuo pipefail'
    echo 'c_b=; c_0=; c_warn=; WARNINGS=(); warn() { echo "WARN $*"; }; die() { echo "DIE $*" >&2; exit 1; }'
    echo "GN_ZS_DIR=$S6/zustand; GN_ZS_RUN=''"
    grep -m1 '^step() {' "$RSRC"
    for f in zs_open zs_start zs_step zs_ok zs_exit zs_text zs_hinweis; do root_func "$f"; done
    cat <<'EOH'
LAUF=$1; MODE=$2
zs_start "$LAUF"
step "System & Pakete"; step "Webseite"
case "$MODE" in
    abbruch) false ;;
    die) die "kaputt" ;;
    reexec) if [ -z "${GN_RE:-}" ]; then GN_RE=1 exec bash "$0" "$LAUF" reexec; fi; step "Bot"; zs_ok ;;
    ok) step "Bot"; zs_ok ;;
    hinweis) zs_hinweis ;;
esac
EOH
} > "$S6/h.sh"
Z() { bash "$S6/h.sh" "$@" > "$S6/out" 2>&1; }
Z update abbruch; t $(( $? != 0 )) "S6: Lauf bricht ab"
F=$S6/zustand/update.laufend
[ -f "$F" ]; tz $? "S6: Vermerk bleibt nach Abbruch stehen"
[ "$(stat -c %a "$S6/zustand")" = 700 ]; tz $? "S6: Zustandsordner nur root (0700)"
grep -qP '^S\t[0-9]+\tSystem & Pakete$' "$F" && grep -qP '^E\t[0-9]+\t0\tSystem & Pakete$' "$F"; tz $? "S6: Schritt mit Start, Ende und Code vermerkt"
grep -qP '^E\t[0-9]+\t1\tWebseite$' "$F" && grep -qP '^ende\t[0-9]+\t1$' "$F"; tz $? "S6: abgebrochener Schritt mit Code 1 geschlossen"
( . <(for f in zs_open zs_text zs_hinweis; do root_func "$f"; done); c_warn=; c_0=; GN_ZS_DIR=$S6/zustand; zs_hinweis ) > "$S6/hinweis"
has "$S6/hinweis" "Letzter Lauf „update“" "S6: check/bericht nennen den abgebrochenen Lauf"
has "$S6/hinweis" "abgebrochen bei Schritt „Webseite“ (Code 1)" "S6: … und den Schritt"
has "$S6/hinweis" "erneut: ghostnode update" "S6: … und wie es weitergeht"
Z update ok; tz $? "S6: nächster Lauf erfolgreich"
has "$S6/out" "WARN Letzter Lauf „update“" "S6: neuer Lauf weist auf den abgebrochenen hin"
[ ! -e "$F" ] && [ -f "$S6/zustand/update.letzter" ]; tz $? "S6: erfolgreicher Lauf räumt den Vermerk weg (update.letzter bleibt)"
grep -qP '^ende\t[0-9]+\t0$' "$S6/zustand/update.letzter"; tz $? "S6: letzter Lauf mit Code 0"
( . <(for f in zs_open zs_text zs_hinweis; do root_func "$f"; done); c_warn=; c_0=; GN_ZS_DIR=$S6/zustand; zs_hinweis ) > "$S6/hinweis2"
[ ! -s "$S6/hinweis2" ]; tz $? "S6: danach kein Hinweis mehr"
Z install die; [ -f "$S6/zustand/install.laufend" ] && grep -qP '^E\t[0-9]+\t1\tWebseite$' "$S6/zustand/install.laufend"; tz $? "S6: Abbruch per die (install) vermerkt"
Z update reexec; tz $? "S6: Lauf mit Selbst-Update (exec) erfolgreich"
hasnt "$S6/out" "WARN Letzter Lauf" "S6: nach exec kein falscher Hinweis auf eigenen Lauf"
grep -c '^S	[0-9]*	Webseite$' "$S6/zustand/update.letzter" | grep -qx 2; tz $? "S6: Schritte vor und nach exec in derselben Datei"
# Läuft gerade (anderer, lebender Prozess) → kein Abbruch-Hinweis
sleep 30 & SLP=$!
printf 'lauf\tupdate\npid\t%s\nstart\t%s\nS\t%s\tWebseite\n' "$SLP" "$(date +%s)" "$(date +%s)" > "$S6/zustand/update.laufend"
( . <(for f in zs_open zs_text zs_hinweis; do root_func "$f"; done); c_warn=; c_0=; GN_ZS_DIR=$S6/zustand; zs_hinweis ) > "$S6/hinweis3"
hasnt "$S6/hinweis3" "update" "S6: laufender Lauf wird nicht als abgebrochen gemeldet"
kill "$SLP" 2>/dev/null; wait "$SLP" 2>/dev/null
# Verdrahtung im Einstieg
grep -q '^        zs_start install' "$SCRIPT" && grep -q '^        zs_start update' "$SCRIPT"; tz $? "S6: install und update vermerken ihren Zustand"
[ "$(grep -c '^        zs_ok$' "$SCRIPT")" = 2 ]; tz $? "S6: install und update räumen bei Erfolg auf"
grep -q 'check)  .*zs_hinweis; check_all' "$SCRIPT" && grep -q 'bericht|report) .*zs_hinweis; cmd_bericht' "$SCRIPT"; tz $? "S6: check und bericht zeigen abgebrochene Läufe"

echo "kern_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
