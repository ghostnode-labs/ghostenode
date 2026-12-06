#!/usr/bin/env bash
# Fingerabdruck des Root-Scripts (server/ghostnode-root.sh, auch aufgeteilt in server/lib + server/module):
# lädt alle Definitionen, OHNE Befehle auszuführen, und gibt Prüfsummen über Funktionen, Variablen und Traps aus.
# So lässt sich beim Aufteilen des Scripts beweisen, dass sich nichts verändert hat.
#
# Aufruf:  tools/root-fingerprint.sh          → Prüfsummen (functions / variables / traps / combined)
#          tools/root-fingerprint.sh --full   → zusätzlich der gesamte Abzug (zum Vergleichen mit diff)
#
# Methode (alles in einem Wegwerf-Ordner, nichts außerhalb wird angelegt oder verändert):
#  1. Der Einstieg wird in einen Wegwerf-Ordner kopiert; daneben liegen Verknüpfungen auf alle anderen Einträge von server/
#     (lib/, module/ …), damit ein späteres „source "$DIR/lib/…"“ weiter funktioniert.
#  2. Die Kopie wird am Ende gekürzt: Schnitt VOR der letzten Zeile „# ------…------ Befehle“ (Spalte 0, ≥ 20 Striche).
#     Danach folgen nur noch der frühe Wächter-Ausstieg, load_conf/detect_env/apply_role und der große Verteiler „case "$CMD" in“.
#     Gibt es die Marke nicht genau so, bricht das Werkzeug ab (nie raten).
#  3. Drei Zeilen des Kopfes werden ersetzt/entfernt, weil sie sonst ausführen würden: „CMD=${1:-help}; … shift“ → „CMD=__fingerprint__“,
#     der Hilfe-Ausstieg „case "$CMD" in -h|--help|help|hilfe…“ sowie die Root-/Betriebssystem-Prüfung (id -u, /etc/os-release).
#     Jede dieser Regeln muss genau einmal greifen, sonst Abbruch.
#  4. Die Kopie wird in „env -i bash --norc“ (HOME/TMPDIR im Wegwerf-Ordner, stdout kein Terminal → keine Farben) geladen; danach
#     „declare -f“ (nach Namen sortiert), „declare -p“ (ohne flüchtige Variablen, Wegwerf-Pfad zu <TMP> maskiert) und „trap -p“.
set -euo pipefail
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
SRV=${ROOT_SERVER_DIR:-$HERE/../server}
SRV=$(cd "$SRV" && pwd)
ENTRY=$SRV/ghostnode-root.sh
FULL=0
case "${1:-}" in --full) FULL=1 ;; '') ;; *) echo "Aufruf: $0 [--full]" >&2; exit 2 ;; esac
[ -f "$ENTRY" ] || { echo "Nicht gefunden: $ENTRY" >&2; exit 2; }

W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
mkdir -p "$W/server" "$W/home" "$W/tmp"
for e in "$SRV"/* "$SRV"/.[!.]*; do [ -e "$e" ] || continue; [ "$(basename "$e")" = ghostnode-root.sh ] || ln -s "$e" "$W/server/$(basename "$e")"; done

# 2. Schnitt
M=$(grep -n -E '^# -{20,} Befehle$' "$ENTRY" | tail -1 | cut -d: -f1 || true)
[ -n "$M" ] || { echo "Schnittmarke „# ---… Befehle“ nicht gefunden – Regel in $0 anpassen." >&2; exit 3; }
head -n $((M - 1)) "$ENTRY" > "$W/cut.sh"

# 3. Kopfzeilen (jede genau einmal)
rule() {   # rule 'regex' ['ersatz']   – ersetzt oder (ohne Ersatz) löscht genau eine Zeile
    local n; n=$(grep -c -E -- "$1" "$W/cut.sh" || true)
    [ "$n" = 1 ] || { echo "Regel $1 greift $n× (erwartet 1×) – $0 anpassen." >&2; exit 3; }
    local d=$'\001'
    if [ $# -ge 2 ]; then sed -i -E "s${d}$1${d}$2${d}" "$W/cut.sh"; else sed -i -E "\\${d}$1${d}d" "$W/cut.sh"; fi
}
rule '^CMD=\$\{1:-help\}; \[ \$# -gt 0 \] && shift$' 'CMD=__fingerprint__'
rule '^case "\$CMD" in -h\|--help\|help\|hilfe\|.\?.\) show_help; exit 0 ;; esac$'
rule '^\[ "\$\(id -u\)" = 0 \] \|\| die "Bitte als root'
rule '^\. /etc/os-release 2>/dev/null \|\| die'
rule '^case "\$\{ID:-\}" in debian\|ubuntu\) ;;'
cp "$W/cut.sh" "$W/server/ghostnode-root.sh"

# 4. Laden + Abzug (Innenskript)
cat > "$W/inner.sh" <<'EOT'
trap -p > "$W/pre.traps"   # geerbte Signal-Einstellungen (z. B. SIGPIPE ignoriert unter sudo/CI) gehören nicht zum Fingerabdruck
. "$W/server/ghostnode-root.sh"
set +eEu; trap - ERR
mask() { sed -e "s|$W|<TMP>|g"; }
{ declare -F | awk '{print $3}' | LC_ALL=C sort | while IFS= read -r f; do declare -f "$f"; done; } | mask > "$W/out.functions"
declare -p | LC_ALL=C sed -E '/^declare -[A-Za-z-]+ (BASH[A-Z_]*|RANDOM|SRANDOM|SECONDS|PWD|OLDPWD|PPID|SHLVL|_|LINENO|EPOCH[A-Z]*|FUNCNAME|HOSTNAME|UID|EUID|GROUPS|SHELLOPTS|PIPESTATUS|COMP_[A-Z]*|DIRSTACK|HISTCMD|OPTIND|OPTERR|IFS|MACHTYPE|OSTYPE|HOSTTYPE|TMPDIR|HOME|PATH|TERM|SHELL|PS4|W|T|f|HAS_SYSTEMD|GN_ALLOW_UNSIGNED|GN_LADER_UID|GN_LADER)=/d' | LC_ALL=C sort | mask > "$W/out.variables"
{ trap -p | grep -vxF -f "$W/pre.traps" || true; } | mask > "$W/out.traps"
EOT
( cd "$W" && env -i PATH=/usr/bin:/bin HOME="$W/home" TMPDIR="$W/tmp" LC_ALL=C.UTF-8 W="$W" bash --norc "$W/inner.sh" < /dev/null > "$W/inner.log" 2>&1 ) || { echo "Laden fehlgeschlagen:" >&2; cat "$W/inner.log" >&2; exit 4; }
[ ! -s "$W/inner.log" ] || { echo "Unerwartete Ausgabe beim Laden (Befehle ausgeführt?):" >&2; cat "$W/inner.log" >&2; exit 4; }
# nichts außer dem Erwarteten im Wegwerf-Ordner angelegt (home/ und tmp/ bleiben leer)
[ -z "$(find "$W/home" "$W/tmp" -mindepth 1)" ] || { echo "Schreibzugriff beim Laden entdeckt:" >&2; find "$W/home" "$W/tmp" -mindepth 1 >&2; exit 4; }

h() { sha256sum < "$1" | cut -d' ' -f1; }
for s in functions variables traps; do
    printf '%-10s %6d Zeilen  %s\n' "$s" "$(wc -l < "$W/out.$s")" "$(h "$W/out.$s")"
done
printf '%-10s %6s         %s\n' combined "" "$(cat "$W/out.functions" "$W/out.variables" "$W/out.traps" | sha256sum | cut -d' ' -f1)"
if [ "$FULL" = 1 ]; then
    for s in functions variables traps; do printf '\n===== %s =====\n' "$s"; cat "$W/out.$s"; done
fi
