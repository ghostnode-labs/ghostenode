#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2319,SC2010   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# SPDX-License-Identifier: AGPL-3.0-only
# Tests für das eigene Panel-Plugin „GhostNode Subuser Picker“ (Block „gn-pelsub“ in server/ghostnode-root.sh) – nur Mocks:
# kein Panel, keine Datenbank, keine echten Konten. Panel-Start (pel_boot_ok), artisan und die PHP-Prüfung im Panel sind
# Platzhalter, die mitschreiben. Aufruf: bash tools/tests/pelsub_root_test.sh (läuft in server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
SRC="$HERE/../../server/pelican-plugins/ghostnode-subusers"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
PHPBIN=$(command -pv php || true)

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Block
OUT=$T/out.log; : > "$OUT"
ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; exit 1; }
eval "$(root_block pelsub)"
declare -F pelsub_apply pelsub_off pelsub_cmd pelsub_loaded pelsub_json >/dev/null; t $(( $? == 0 )) "gn-pelsub-Block gefunden"
PEL_DIR=$T/pelican; PEL_HOME=$T/home; PEL_USER=pelican; mkdir -p "$PEL_DIR" "$PEL_HOME"
D=$PEL_DIR/plugins/ghostnode-subusers
install() { local a=() m; while [ $# -gt 0 ]; do case "$1" in -d) shift ;; -m|-o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done; for m in "${a[@]}"; do mkdir -p "$m"; done; }
chown() { :; }
pel_boot_ok() { echo "boot" >> "$T/act.log"; [ ! -e "$D/BREAK" ] && [ ! -e "$T/panel-kaputt" ]; }
pel_artisan() { echo "artisan $*" >> "$T/act.log"; return 0; }
pel_php_boot() { printf '%s\n' "$1" > "$T/boot.code"; if [ -e "$T/nicht-geladen" ]; then echo; echo GNSUB=fehlt; else echo "Warnung: irgendwas"; echo GNSUB=ok; fi; }

# ---- an: kopiert, aktiviert, prüft Start + Laden
: > "$OUT"; : > "$T/act.log"; PELSUB_SRC=$SRC pelsub_apply an; rc=$?
is "$rc" 0 "an: eingespielt"
[ -f "$D/src/Providers/GhostNodeSubusersPluginProvider.php" ] && [ -f "$D/src/Support/SubuserCandidateSearch.php" ] && [ -f "$D/lang/de/picker.php" ] && [ -f "$D/lang/en/picker.php" ]
t $(( $? == 0 )) "an: Plugin-Dateien (inkl. de/en) liegen in plugins/ghostnode-subusers"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["meta"]["status"]=="enabled" and d["meta"]["status_message"] is None and d["id"]=="ghostnode-subusers"' "$D/plugin.json"
t $(( $? == 0 )) "an: plugin.json mit meta.status=enabled"
! grep -q '"meta"' "$SRC/plugin.json"; t $(( $? == 0 )) "an: Quelle bleibt unverändert (meta nur im Panel)"
grep -q '^artisan optimize:clear' "$T/act.log" && grep -q '^artisan filament:optimize' "$T/act.log"; t $(( $? == 0 )) "an: Caches geleert, Filament neu zwischengespeichert"
! grep -q 'p:plugin:install\|composer\|yarn' "$T/act.log"; t $(( $? == 0 )) "an: kein p:plugin:install, kein Composer/yarn"
grep -q '^OK Panel: Konto-Auswahl für Unterbenutzer aktiv' "$OUT"; t $(( $? == 0 )) "an: Meldung"
ls "$PEL_HOME" | grep -q 'ghostnode-subusers\.'; t $(( $? != 0 )) "an: kein Wegwerf-Ordner bleibt liegen"

# PHP-Prüfung im Panel: richtiger Klassenname nach dem Quoting (gegen ein Platzhalter-$app)
if [ -n "$PHPBIN" ]; then
    R=$("$PHPBIN" -r '$app = new class { public function providerIsLoaded(string $p): bool { return $p === "GhostNode\\Subusers\\Providers\\GhostNodeSubusersPluginProvider"; } }; '"$(cat "$T/boot.code")")
    grep -q '^GNSUB=ok$' <<<"$R"; t $(( $? == 0 )) "Lade-Prüfung: fragt genau den ServiceProvider des Plugins ab ($R)"
fi

# ---- erneut: unverändert → nichts anfassen; vorhandene meta-Werte (load_order) bleiben
: > "$OUT"; : > "$T/act.log"; PELSUB_SRC=$SRC pelsub_apply an; rc=$?
is "$rc" 0 "an (2×): läuft"
grep -q '^OK Panel: Konto-Auswahl für Unterbenutzer aktuell' "$OUT" && ! grep -q '^artisan' "$T/act.log"; t $(( $? == 0 )) "an (2×): aktuell, ohne Caches zu leeren"
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["meta"]["load_order"]=9; json.dump(d,open(p,"w"))' "$D/plugin.json"
cp -a "$SRC" "$T/neu"; echo "// neu" >> "$T/neu/src/GhostNodeSubusersPlugin.php"
: > "$OUT"; PELSUB_SRC=$T/neu pelsub_apply an >/dev/null
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["meta"]["load_order"]==9 and d["meta"]["status"]=="enabled"' "$D/plugin.json" && grep -q '// neu' "$D/src/GhostNodeSubusersPlugin.php"
t $(( $? == 0 )) "Update: neue Fassung eingespielt, load_order bleibt"

# ---- Panel startet mit dem Plugin nicht → wieder weg
cp -a "$SRC" "$T/kaputt"; : > "$T/kaputt/BREAK"
: > "$OUT"; PELSUB_SRC=$T/kaputt pelsub_apply an; rc=$?
t $(( rc != 0 )) "kaputte Fassung: Rückgabe ≠ 0"
[ ! -d "$D" ]; t $(( $? == 0 )) "kaputte Fassung: Plugin wieder entfernt"
grep -q '^WARN Panel startete mit der Konto-Auswahl nicht' "$OUT"; t $(( $? == 0 )) "kaputte Fassung: Warnung"

# alte kaputte Fassung liegt schon im Panel → erst entfernen, dann neue prüfen
mkdir -p "$D"; cp -a "$T/kaputt/." "$D/"
: > "$OUT"; PELSUB_SRC=$SRC pelsub_apply an; rc=$?
is "$rc" 0 "alte kaputte Fassung: ersetzt"
grep -q '^WARN Panel startete mit der alten Fassung der Konto-Auswahl nicht' "$OUT" && [ ! -e "$D/BREAK" ]; t $(( $? == 0 )) "alte kaputte Fassung: Warnung + entfernt"

# Panel startet schon ohne Plugin nicht → nichts anfassen
: > "$T/panel-kaputt"; rm -rf "$D"; : > "$OUT"; PELSUB_SRC=$SRC pelsub_apply an; rc=$?
[ "$rc" != 0 ] && [ ! -d "$D" ]; t $(( $? == 0 )) "Panel kaputt: Rückgabe ≠ 0, Plugin nicht eingespielt"
grep -q '^WARN Panel startet schon ohne Konto-Auswahl nicht' "$OUT"; t $(( $? == 0 )) "Panel kaputt: Warnung"
rm -f "$T/panel-kaputt"

# Plugin eingespielt, aber vom Panel nicht geladen
: > "$T/nicht-geladen"; : > "$OUT"; PELSUB_SRC=$SRC pelsub_apply an; rc=$?
t $(( rc != 0 )) "nicht geladen: Rückgabe ≠ 0"
grep -q '^WARN Konto-Auswahl eingespielt, aber vom Panel nicht geladen' "$OUT"; t $(( $? == 0 )) "nicht geladen: Warnung"
rm -f "$T/nicht-geladen"

# fehlende Quelle / falsche plugin.json
( PELSUB_SRC=$T/gibtsnicht; pelsub_apply an ) >/dev/null 2>&1; t $(( $? != 0 )) "fehlende Quelle → Rückgabe ≠ 0"
cp -a "$SRC" "$T/fremd"; python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["id"]="anderes"; json.dump(d,open(p,"w"))' "$T/fremd/plugin.json"
PELSUB_SRC=$SRC pelsub_apply an >/dev/null; cp "$D/plugin.json" "$T/vorher.json"
: > "$OUT"; PELSUB_SRC=$T/fremd pelsub_apply an; rc=$?
[ "$rc" != 0 ] && cmp -s "$T/vorher.json" "$D/plugin.json"; t $(( $? == 0 )) "fremde plugin.json → abgelehnt, eingespieltes Plugin bleibt"
cp -a "$SRC" "$T/composer"; python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["composer_packages"]={"x/y":"1"}; json.dump(d,open(p,"w"))' "$T/composer/plugin.json"
( PELSUB_SRC=$T/composer; pelsub_apply an ) >/dev/null 2>&1; t $(( $? != 0 )) "plugin.json mit Composer-Paketen → abgelehnt"

# ---- aus
: > "$OUT"; pelsub_apply aus; rc=$?
is "$rc" 0 "aus: läuft"
[ ! -d "$D" ] && grep -q '^OK Panel: Konto-Auswahl für Unterbenutzer aus' "$OUT"; t $(( $? == 0 )) "aus: Plugin-Ordner weg, Meldung"
[ -d "$PEL_DIR/plugins" ]; t $(( $? == 0 )) "aus: andere Plugins (plugins/) bleiben"

# ---- Befehl ghostnode pelican subuser-picker [an|aus]
PEL_CONF=$T/pelican.conf; PEL_SECRETS=$T/pelican.secrets; : > "$PEL_CONF"
pel_installed() { [ -f "$PEL_CONF" ]; }
eval "$(root_func pel_load)"
pel_save() { echo "PEL_SUBPICK=$PEL_SUBPICK" > "$PEL_CONF"; }
( unset PEL_SUBPICK; pel_load; echo "$PEL_SUBPICK" ) > "$T/def"; is "$(cat "$T/def")" 1 "Vorgabe: an"
( PELSUB_SRC=$SRC; pelsub_cmd aus ) >/dev/null; is "$(cat "$PEL_CONF")" "PEL_SUBPICK=0" "subuser-picker aus: gespeichert"
R=$(pelsub_cmd); [[ "$R" == *"Unterbenutzer im Panel: aus"* ]]; t $(( $? == 0 )) "subuser-picker: Status aus"
( PELSUB_SRC=$SRC; pelsub_cmd an ) >/dev/null; is "$(cat "$PEL_CONF")" "PEL_SUBPICK=1" "subuser-picker an: gespeichert"
[ -f "$D/plugin.json" ]; t $(( $? == 0 )) "subuser-picker an: eingespielt"
: > "$OUT"; ( pelsub_cmd vielleicht ) >/dev/null 2>&1; t $(( $? != 0 )) "subuser-picker vielleicht → Abbruch"
grep -q '^DIE Aufruf: ghostnode pelican subuser-picker \[an|aus\]' "$OUT"; t $(( $? == 0 )) "… mit Aufruf-Hinweis"
rm -f "$PEL_CONF"; : > "$OUT"; ( pelsub_cmd an ) >/dev/null 2>&1; t $(( $? != 0 )) "ohne Panel → Abbruch"

# ---- Einbindung im Root-Script
root_grep -q '^PEL_CONF_VARS=(.* PEL_SUBPICK .*)'; t $(( $? == 0 )) "PEL_SUBPICK wird gespeichert"
L_THEME=$(grep -n 'pel_theme an || true; fi' "$RSRC" | cut -d: -f1); L_SUB=$(grep -n 'if \[ "\$PEL_SUBPICK" = 1 \]; then pelsub_apply an || true; fi' "$RSRC" | cut -d: -f1)
[ -n "$L_SUB" ] && [ "$L_SUB" -gt "$L_THEME" ]; t $(( $? == 0 )) "pel_install (install + update): Plugin nach dem Look, Fehler halten das Panel nicht auf"
grep -q 'subuser-picker|kontowahl) pelsub_cmd "${ARGS\[1\]:-}" ;;' "$RSRC"; t $(( $? == 0 )) "cmd_pelican: subuser-picker"
grep -q '^           subuser-picker \[an|aus\] ' "$RSRC"; t $(( $? == 0 )) "Hilfe-Text"
root_grep -q 'compgen -W "status install update remove logs theme sso grenzen subuser-picker wartung"'; t $(( $? == 0 )) "Vervollständigung: subuser-picker"
grep -q '\[ "\$prev" = subuser-picker \] && \[ "${COMP_WORDS\[1\]:-}" = pelican \]' "$RSRC"; t $(( $? == 0 )) "Vervollständigung: an|aus"
root_grep -q 'echo "  Unterbenutzer: Konto-Auswahl'; t $(( $? == 0 )) "pelican status: Zeile Konto-Auswahl"
root_grep -q 'pel_panel_files() {.*plugins/ bleiben'; t $(( $? == 0 )) "Panel-Update lässt plugins/ stehen"

# ---- PHP-Dateien des Plugins + Logik-Test
if [ -n "$PHPBIN" ]; then
    bad=0; while IFS= read -r f; do "$PHPBIN" -l "$f" >/dev/null 2>&1 || { bad=$((bad + 1)); echo "  php -l: $f"; }; done < <(find "$SRC" -name '*.php')
    is "$bad" 0 "php -l: alle Plugin-Dateien"
    "$PHPBIN" "$HERE/pelsubusers_test.php" > "$T/php.log" 2>&1; rc=$?
    t $(( rc == 0 )) "pelsubusers_test.php ($(tail -n1 "$T/php.log"))"
fi

echo "pelsub_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
