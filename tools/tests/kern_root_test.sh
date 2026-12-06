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
grep -q "^trap 'gn_err_trap \"\$LINENO\"' ERR\$" "$SCRIPT"; tz $? "S5: ERR-Trap ruft gn_err_trap mit der Zeile auf"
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
# jede Stelle, die eine Einstellungsdatei als Bash lädt, prüft sie vorher (Ausnahmen: siehe Liste – erzeugte Programme in gn-cron, Pelican)
grep -nE '(^|[;{(&|]\s*|then\s+|&&\s*)(\.|source)\s+"?\$' "$HERE/../../server/ghostnode-root.sh" "$HERE"/../../server/module/*.sh \
    | grep -v 'GN_MOD_DIR' | grep -v 'conf_source_ok' | grep -vE '/(23-cron)\.sh:' | sed 's#^.*/server/##' > "$S2/ungeprueft" || true
grep -v '^module/30-pelican.sh:' "$S2/ungeprueft" > "$S2/ungeprueft2" || true
[ ! -s "$S2/ungeprueft2" ]; tz $? "S2: keine ungeprüfte Einstellungsdatei mehr: $(head -c 400 "$S2/ungeprueft2")"

echo "kern_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
