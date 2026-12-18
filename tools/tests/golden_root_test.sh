#!/usr/bin/env bash
# Golden-Tests für server/ghostnode-root.sh: hält Hilfe, Tab-Vervollständigung und Fingerabdruck fest (tools/tests/golden/),
# damit eine Aufteilung des Scripts in lib/ + module/ nachweislich nichts verändert.
#   bash tools/tests/golden_root_test.sh            vergleicht (bei Abweichung Diff)
#   bash tools/tests/golden_root_test.sh --update   schreibt die Golden-Dateien neu (nur bewusst, nach Prüfung des Diffs)
# Nur lesend: Hilfe ohne Terminal (keine Farben), Vervollständigung aus dem Quelltext mit Attrappen, Fingerabdruck im Wegwerf-Ordner.
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"; GOLD="$HERE/golden"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"
UPDATE=0; [ "${1:-}" = --update ] && UPDATE=1
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

# ---- 1. Hilfe (stdout ist kein Terminal → die Farben sind aus, siehe „[ -t 1 ] || { c_ok=; … }“)
env -i PATH=/usr/bin:/bin HOME="$T" bash "$SCRIPT" hilfe < /dev/null 2> "$T/help.err" | sed "s#$(readlink -f "$SCRIPT")#<SCRIPT>#g" > "$T/help.txt"
t $(( $(wc -l < "$T/help.txt") > 100 )) "Hilfe ausgegeben"
t $(( ! $(grep -c $'\e' "$T/help.txt") )) "Hilfe ohne Farbcodes"
[ ! -s "$T/help.err" ]; t $(( $? == 0 )) "Hilfe ohne Fehlerausgabe"

# ---- 2. Tab-Vervollständigung: Heredoc aus install_cli + Quellenliste der GhostSocial API, dann jeden Zweig mit leerem Wort abfragen
# (nicht root_func: die Funktion enthält ein Heredoc mit „}“ in Spalte 0)
root_src | awk '/^install_cli\(\) \{/ {f=1} f && /cat > \/etc\/bash_completion.d\/ghostnode <<.EOF.$/ {g=1; next} g && /^EOF$/ {exit} g {print}' > "$T/completion.sh"
t $(( $(wc -l < "$T/completion.sh") > 50 )) "Vervollständigungs-Funktion im Quelltext gefunden"
eval "$(root_block socialapi-quellen)"
sed -i "s/@SA_QUELLEN@/$(sa_source_ids | sed 's/ *$//')/g" "$T/completion.sh"
eval "$(root_block update)"   # Block gn-update: upd_namen (Dienstnamen für „update“)
sed -i "s/@UPD_DIENSTE@/$(upd_namen)/g" "$T/completion.sh"
cat > "$T/walk.sh" <<'EOT'
complete() { :; }
. "$1"
words() { local -a W=("$@"); COMP_WORDS=(ghostnode "${W[@]}" ""); COMP_CWORD=$((${#W[@]} + 1)); COMPREPLY=(); _ghostnode; printf '%s\n' "${COMPREPLY[@]}"; }
walk() {   # walk DEPTH WORT…   – gibt „WORT… => Vorschläge“ aus und geht je Vorschlag eine Ebene tiefer
    local d=$1; shift; local r; r=$(words "$@" | LC_ALL=C sort | tr '\n' ' '); r=${r% }
    printf '%s => %s\n' "${*:-<anfang>}" "$r"
    [ "$d" -gt 0 ] || return 0
    local w; for w in $r; do case "$w" in -*) continue ;; esac; walk $((d - 1)) "$@" "$w"; done
}
walk 4
printf -- '--- Optionen (Wort beginnt mit -) ---\n'
COMP_WORDS=(ghostnode update --); COMP_CWORD=2; COMPREPLY=(); _ghostnode; printf '%s\n' "${COMPREPLY[@]}" | LC_ALL=C sort | tr '\n' ' '; echo
EOT
bash "$T/walk.sh" "$T/completion.sh" > "$T/completion.txt" 2> "$T/walk.err"
t $(( $(wc -l < "$T/completion.txt") > 100 )) "Vervollständigung durchlaufen ($(wc -l < "$T/completion.txt") Zeilen)"
[ ! -s "$T/walk.err" ]; t $(( $? == 0 )) "Vervollständigung ohne Fehlerausgabe"

# ---- 3. Fingerabdruck (Funktionen, Variablen, Traps)
bash "$HERE/../root-fingerprint.sh" > "$T/fingerprint.txt" 2> "$T/fp.err"
t $(( $? == 0 )) "Fingerabdruck berechnet"
[ ! -s "$T/fp.err" ]; t $(( $? == 0 )) "Fingerabdruck ohne Fehlerausgabe"
bash "$HERE/../root-fingerprint.sh" > "$T/fingerprint2.txt" 2>&1; cmp -s "$T/fingerprint.txt" "$T/fingerprint2.txt"; t $(( $? == 0 )) "Fingerabdruck deterministisch (zweimal gleich)"

# ---- Vergleich bzw. Aktualisierung
for n in help completion fingerprint; do
    ext=txt
    if [ "$UPDATE" = 1 ]; then cp "$T/$n.txt" "$GOLD/$n.$ext"; echo "aktualisiert: tools/tests/golden/$n.$ext"; [ "$n" = fingerprint ] && printf '%s\n' "$BASH_VERSION" | sed 's/(.*//' > "$GOLD/fingerprint.bash-version"; continue; fi
    # Der Fingerabdruck hängt vom „declare“-Format der Bash-Version ab: nur mit der Referenz-Version vergleichen (golden/fingerprint.bash-version),
    # sonst bleibt es bei „berechnet + deterministisch“ (oben geprüft). Hilfe und Vervollständigung werden immer verglichen.
    if [ "$n" = fingerprint ] && [ -f "$GOLD/fingerprint.bash-version" ] && [ "${BASH_VERSION%%(*}" != "$(cat "$GOLD/fingerprint.bash-version")" ]; then
        echo "übersprungen: Fingerabdruck-Vergleich (Bash ${BASH_VERSION%%(*}, Referenz $(cat "$GOLD/fingerprint.bash-version"))"; continue
    fi
    if [ ! -f "$GOLD/$n.$ext" ]; then t 0 "Golden-Datei fehlt: golden/$n.$ext (bash tools/tests/golden_root_test.sh --update)"; continue; fi
    if diff -u "$GOLD/$n.$ext" "$T/$n.txt" > "$T/$n.diff"; then t 1 ""; else t 0 "$n weicht von golden/$n.$ext ab"; head -n 60 "$T/$n.diff"; fi
done
echo "golden_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
