#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für die Modul-Aufteilung von server/ghostnode-root.sh (Kern in server/lib/, Module in server/module/): jede Datei genau einmal an
# fester Stelle geladen, kein Block mehr im Einstieg, fehlendes Modul → Abbruch, für Gruppe root beschreibbare Module → als root korrigiert (ein Hinweis); fremder Besitzer, für Andere/fremde Gruppe
# beschreibbar oder Link → korrigiert + Abbruch; Aufruf über Symlink.
# Läuft auf einer Kopie unter $T – nie im Checkout selbst. Aufruf: bash tools/tests/modul_root_test.sh
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
E="$REPO/server/ghostnode-root.sh"; M="$REPO/server/module"

bash -n "$E"; t $(( $? == 0 )) "bash -n Einstieg"
bad=0; for f in "$M"/*.sh; do bash -n "$f" || { echo "  Syntax: $f"; bad=1; }; done; t $(( bad == 0 )) "bash -n alle Module"
n=$(find "$M" -maxdepth 1 -name '[0-9][0-9]-*.sh' | wc -l); t $(( n >= 50 )) "mindestens 50 Module ($n)"
! grep -qE '^# >>> gn-' "$E"; t $(( $? == 0 )) "kein gn-Block mehr im Einstieg"
miss=""; for f in "$M"/*.sh; do b=$(basename "$f"); [ "$(grep -cE "^gn_modul_ok $b && \. \"\\\$GN_MOD_DIR/$b\"" "$E")" = 1 ] || miss="$miss $b"; done
t $([ -z "$miss" ] && echo 1 || echo 0) "jedes Modul genau einmal geladen${miss:+ (fehlt/doppelt:$miss)}"
orph=""; while read -r b; do [ -f "$M/$b" ] || orph="$orph $b"; done < <(grep -oE '^gn_modul_ok [0-9]+-[a-z0-9-]+\.sh' "$E" | cut -d' ' -f2)
t $([ -z "$orph" ] && echo 1 || echo 0) "keine Ladezeile ohne Datei${orph:+ ($orph)}"
order=$(grep -oE '^gn_modul_ok [0-9]+-' "$E" | grep -oE '[0-9]+' | tr '\n' ' '); sorted=$(grep -oE '^gn_modul_ok [0-9]+-' "$E" | grep -oE '[0-9]+' | sort -n | tr '\n' ' ')
t $([ "$order" = "$sorted" ] && echo 1 || echo 0) "Ladereihenfolge = Nummern der Dateien"
for f in "$M"/*.sh; do head -1 "$f" | grep -q '^# shellcheck shell=bash$' || { bad=2; break; }; done; t $(( bad != 2 )) "Kopfzeile shellcheck shell=bash in jedem Modul"
grep -q '^GN_MOD_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE\[0\]}")")" && pwd)/module"$' "$E"; t $(( $? == 0 )) "Modulordner relativ zum echten Einstieg (Symlink /usr/local/bin/ghostnode)"
n_def=$(grep -n '^gn_modul_ok() {' "$E" | cut -d: -f1); n_first=$(grep -n '^gn_modul_ok [0-9]' "$E" | head -1 | cut -d: -f1)
t $([ -n "$n_def" ] && [ "$n_def" -lt "$n_first" ] && echo 1 || echo 0) "Lader vor dem ersten Modul definiert"

# Kern in server/lib/ (gleicher Lader-Schutz wie Module, jede Datei genau einmal an fester Stelle)
LB="$REPO/server/lib"
bad=0; for f in "$LB"/*.sh; do bash -n "$f" || { echo "  Syntax: $f"; bad=1; }; done; t $(( bad == 0 )) "bash -n alle Kern-Dateien (lib/)"
n=$(find "$LB" -maxdepth 1 -name '[0-9][0-9]-*.sh' | wc -l); t $(( n >= 5 )) "Kern in mindestens 5 Dateien ($n)"
[ "$(find "$LB" -mindepth 1 ! -name '[0-9][0-9]-*.sh' | wc -l)" = 0 ]; t $(( $? == 0 )) "lib/ enthält nur NN-name.sh"
miss=""; for f in "$LB"/*.sh; do b=$(basename "$f"); [ "$(grep -cE "^gn_lib_ok $b && \. \"\\\$GN_LIB_DIR/$b\"" "$E")" = 1 ] || miss="$miss $b"; done
t $([ -z "$miss" ] && echo 1 || echo 0) "jede Kern-Datei genau einmal geladen${miss:+ (fehlt/doppelt:$miss)}"
orph=""; while read -r b; do [ -f "$LB/$b" ] || orph="$orph $b"; done < <(grep -oE '^gn_lib_ok [0-9]+-[a-z0-9-]+\.sh' "$E" | cut -d' ' -f2)
t $([ -z "$orph" ] && echo 1 || echo 0) "keine Kern-Ladezeile ohne Datei${orph:+ ($orph)}"
order=$(grep -oE '^gn_lib_ok [0-9]+-' "$E" | grep -oE '[0-9]+' | tr '\n' ' '); sorted=$(grep -oE '^gn_lib_ok [0-9]+-' "$E" | grep -oE '[0-9]+' | sort -n | tr '\n' ' ')
t $([ "$order" = "$sorted" ] && echo 1 || echo 0) "Kern-Ladereihenfolge = Nummern der Dateien"
for f in "$LB"/*.sh; do head -1 "$f" | grep -q '^# shellcheck shell=bash$' || { bad=2; break; }; done; t $(( bad != 2 )) "Kopfzeile shellcheck shell=bash in jeder Kern-Datei"
grep -q '^GN_LIB_DIR=${GN_MOD_DIR%/module}/lib$' "$E"; t $(( $? == 0 )) "Kern-Ordner neben dem Modulordner (echter Einstieg)"
n_def=$(grep -n '^gn_lib_ok() {' "$E" | cut -d: -f1); n_first=$(grep -n '^gn_lib_ok [0-9]' "$E" | head -1 | cut -d: -f1)
t $([ -n "$n_def" ] && [ "$n_def" -lt "$n_first" ] && echo 1 || echo 0) "Lader vor der ersten Kern-Datei definiert"
grep -q '^gn_lib_ok() { gn_quelle_ok ' "$E" && grep -q '^gn_modul_ok() { gn_quelle_ok ' "$E"; t $(( $? == 0 )) "Kern und Module nutzen dieselbe Prüfung (gn_quelle_ok)"
# Einstieg schlank: außer Lader, Hilfe und Befehl „ghostnode“ (install_cli mit _ghostnode im Heredoc der Vervollständigung) keine Funktionen
fns=$(grep -oE '^[A-Za-z_][A-Za-z0-9_]*\(\) \{' "$E" | sed 's/() {//' | LC_ALL=C sort | tr '\n' ' ')
[ "$fns" = "_ghostnode gn_lib_ok gn_modul_ok gn_quelle_ok install_cli show_help " ]; t $(( $? == 0 )) "Einstieg definiert nur Lader + Hilfe ($fns)"

# Laufzeit auf einer Kopie
C="$T/repo"; mkdir -p "$C/server"; cp -r "$REPO/server/." "$C/server/"; chmod -R go-w "$C/server"; ln -s "$C/server/ghostnode-root.sh" "$T/ghostnode"
out=$(bash "$T/ghostnode" hilfe 2>&1); rc=$?; t $(( rc == 0 )) "hilfe über Symlink läuft (rc=$rc)"
grep -q 'ghostnode – GhostNode Root-Server' <<<"$out"; t $(( $? == 0 )) "hilfe zeigt den Kopf"
! grep -q '⚠ Module' <<<"$out"; t $(( $? == 0 )) "keine Rechte-Warnung bei korrekten Rechten"
out=$(bash "$T/ghostnode" ui-katalog 2>/dev/null) && python3 -c 'import json,sys; d=json.loads(sys.argv[1]); assert d["v"]==1 and len(d["befehle"])>100' "$out"; t $(( $? == 0 )) "ui-katalog über die Module: gültiges JSON"
chmod g+w "$C/server/module/10-bot.sh" "$C/server/module/20-mumble.sh"
if [ "$(id -u)" = 0 ]; then
    err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); [ "$(grep -c '⚠ Module waren für Gruppe/Andere beschreibbar' <<<"$err")" = 1 ]; t $(( $? == 0 )) "beschreibbare Module: genau ein Hinweis"
    [ "$(stat -c %a "$C/server/module/10-bot.sh")" = 644 ] && [ "$(stat -c %a "$C/server/module/20-mumble.sh")" = 644 ]; t $(( $? == 0 )) "als root auf „nur root schreibt“ korrigiert"
fi
if [ "$(id -u)" = 0 ]; then
    # Sicherheit: was jemand außer root geändert haben könnte, wird nie geladen – Rechte korrigiert, Lauf bricht ab, nächster Lauf geht
    chmod o+w "$C/server/module/10-bot.sh"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
    t $(( rc != 0 )) "für Andere beschreibbares Modul → Abbruch (rc=$rc)"; grep -q '✖ .*10-bot.sh durfte jemand außer root ändern' <<<"$err"; t $(( $? == 0 )) "für Andere beschreibbar: klare Meldung"
    [ "$(stat -c %a "$C/server/module/10-bot.sh")" = 644 ]; t $(( $? == 0 )) "für Andere beschreibbar: Rechte korrigiert"
    bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; t $(( $? == 0 )) "nach der Korrektur läuft der nächste Aufruf"
    chown 65534 "$C/server/module/20-mumble.sh"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
    t $(( rc != 0 )) "Modul mit fremdem Besitzer → Abbruch (rc=$rc)"; [ "$(stat -c %u "$C/server/module/20-mumble.sh")" = 0 ]; t $(( $? == 0 )) "fremder Besitzer → root"
    chgrp 65534 "$C/server/module/20-mumble.sh"; chmod g+w "$C/server/module/20-mumble.sh"; bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; rc=$?
    t $(( rc != 0 )) "für fremde Gruppe beschreibbar → Abbruch (rc=$rc)"; chgrp root "$C/server/module/20-mumble.sh"
    chmod o+w "$C/server/module"; bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; rc=$?
    t $(( rc != 0 )) "Modulordner für Andere beschreibbar → Abbruch (rc=$rc)"; [ "$(stat -c %a "$C/server/module")" = 755 ]; t $(( $? == 0 )) "Modulordner korrigiert"
    mv "$C/server/module/10-bot.sh" "$T/10-bot.sh"; ln -s "$T/10-bot.sh" "$C/server/module/10-bot.sh"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
    t $(( rc != 0 )) "Modul als Link → Abbruch (rc=$rc)"; grep -q '✖ Modul ist ein Link' <<<"$err"; t $(( $? == 0 )) "Link: klare Meldung"
    rm -f "$C/server/module/10-bot.sh"; mv "$T/10-bot.sh" "$C/server/module/10-bot.sh"
    bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; t $(( $? == 0 )) "danach wieder normal"
fi
mv "$C/server/module/30-pelican.sh" "$T/"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
t $(( rc != 0 )) "fehlendes Modul → Abbruch (rc=$rc)"; grep -q '✖ Modul fehlt: .*30-pelican.sh' <<<"$err"; t $(( $? == 0 )) "fehlendes Modul: klare Meldung"
mv "$T/30-pelican.sh" "$C/server/module/"
# Kern (lib/): fehlt → Abbruch; als root gleiche Regeln wie Module
CL="$C/server/lib"
mv "$CL/40-konfig.sh" "$T/"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
t $(( rc != 0 )) "fehlende Kern-Datei → Abbruch (rc=$rc)"; grep -q '✖ Kerndatei fehlt: .*lib/40-konfig.sh' <<<"$err"; t $(( $? == 0 )) "fehlende Kern-Datei: klare Meldung"
mv "$T/40-konfig.sh" "$CL/"
out=$(bash "$T/ghostnode" hilfe 2>&1); t $(( $? == 0 )) "hilfe lädt den Kern (rc=0)"
if [ "$(id -u)" = 0 ]; then
    chmod g+w "$CL/20-ausgabe.sh" "$CL/50-dienste.sh"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
    t $(( rc == 0 )) "Kern für Gruppe root beschreibbar → korrigiert, Lauf geht weiter (rc=$rc)"
    [ "$(grep -c '⚠ Kerndateien waren für Gruppe/Andere beschreibbar' <<<"$err")" = 1 ]; t $(( $? == 0 )) "Kern beschreibbar: genau ein Hinweis"
    [ "$(stat -c %a "$CL/20-ausgabe.sh")" = 644 ] && [ "$(stat -c %a "$CL/50-dienste.sh")" = 644 ]; t $(( $? == 0 )) "Kern: auf „nur root schreibt“ korrigiert"
    chmod o+w "$CL/30-sperre.sh"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
    t $(( rc != 0 )) "für Andere beschreibbare Kern-Datei → Abbruch (rc=$rc)"; grep -q '✖ .*lib/30-sperre.sh durfte jemand außer root ändern' <<<"$err"; t $(( $? == 0 )) "Kern für Andere beschreibbar: klare Meldung"
    [ "$(stat -c %a "$CL/30-sperre.sh")" = 644 ]; t $(( $? == 0 )) "Kern für Andere beschreibbar: Rechte korrigiert"
    chown 65534 "$CL/10-konstanten.sh"; out=$(bash "$T/ghostnode" hilfe 2>&1); rc=$?
    t $(( rc != 0 )) "Kern-Datei mit fremdem Besitzer → Abbruch schon vor der Hilfe (rc=$rc)"; [ "$(stat -c %u "$CL/10-konstanten.sh")" = 0 ]; t $(( $? == 0 )) "Kern: fremder Besitzer → root"
    chgrp 65534 "$CL/70-umgebung.sh"; chmod g+w "$CL/70-umgebung.sh"; bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; rc=$?
    t $(( rc != 0 )) "Kern für fremde Gruppe beschreibbar → Abbruch (rc=$rc)"; chgrp root "$CL/70-umgebung.sh"
    chmod o+w "$CL"; bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; rc=$?
    t $(( rc != 0 )) "Kern-Ordner für Andere beschreibbar → Abbruch (rc=$rc)"; [ "$(stat -c %a "$CL")" = 755 ]; t $(( $? == 0 )) "Kern-Ordner korrigiert"
    mv "$CL/60-signatur.sh" "$T/60-signatur.sh"; ln -s "$T/60-signatur.sh" "$CL/60-signatur.sh"; err=$(bash "$T/ghostnode" ui-katalog 2>&1 >/dev/null); rc=$?
    t $(( rc != 0 )) "Kern-Datei als Link → Abbruch (rc=$rc)"; grep -q '✖ Kerndatei ist ein Link' <<<"$err"; t $(( $? == 0 )) "Kern-Link: klare Meldung"
    rm -f "$CL/60-signatur.sh"; mv "$T/60-signatur.sh" "$CL/60-signatur.sh"
    bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; t $(( $? == 0 )) "Kern: danach wieder normal"
fi
# Lader: Rechte je Ordner mit EINEM stat-Aufruf (früher mehrere Prozesse je Datei – ~0,5 s je Lauf)
mkdir -p "$T/pfad"; printf '#!/bin/sh\ncase "$*" in *"/server/lib"*|*"/server/module"*) echo x >> "%s" ;; esac\nexec /usr/bin/stat "$@"\n' "$T/stat.log" > "$T/pfad/stat"; chmod 755 "$T/pfad/stat"
: > "$T/stat.log"; PATH="$T/pfad:$PATH" bash "$T/ghostnode" ui-katalog >/dev/null 2>&1; rc=$?
t $(( rc == 0 )) "ui-katalog mit gezähltem stat (rc=$rc)"; n=$(wc -l < "$T/stat.log"); t $(( n == 2 )) "Lader: genau 2 stat-Aufrufe für lib/ + module/ ($n)"

# Werkzeug: nach der Aufteilung bricht ein zweiter Lauf ab statt doppelt zu verschieben
cp -r "$REPO/tools" "$C/tools"; out=$(cd "$C" && python3 -I tools/modul-split.py 2>&1); rc=$?
t $(( rc != 0 )) "modul-split ein zweites Mal: Abbruch (rc=$rc)"

echo; [ "$FAILN" = 0 ] && echo "modul_root_test: $PASS ok, 0 Fehler" || { echo "modul_root_test: $PASS ok, $FAILN Fehler"; exit 1; }
