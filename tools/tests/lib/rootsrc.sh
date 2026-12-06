#!/usr/bin/env bash
# Gemeinsamer Helfer für die Root-Script-Tests: liefert den Quelltext von server/ghostnode-root.sh
# – egal ob als eine Datei oder aufgeteilt in server/lib/*.sh + server/module/**/*.sh (Ladereihenfolge: Einstieg, lib, module).
# Aufruf: source "$HERE/lib/rootsrc.sh"   (bash ≥ 5, nur coreutils/sed/grep/awk)
#   root_src            – gesamter Quelltext in Ladereihenfolge
#   root_block NAME     – Block „# >>> gn-NAME“ … „# <<< gn-NAME“
#   root_func NAME      – Funktion „NAME() {“ … „}“ (Spalte 0)
#   root_grep ARGS…     – grep über den gesamten Quelltext
#   root_src_file       – Pfad einer (je Prozess einmal erzeugten) Datei mit dem gesamten Quelltext, für Aufrufe mit Dateiargument
_RS_HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
ROOT_SERVER_DIR=${ROOT_SERVER_DIR:-$(cd "$_RS_HERE/../../../server" && pwd)}
ROOT_ENTRY=$ROOT_SERVER_DIR/ghostnode-root.sh

root_src() {
    cat "$ROOT_ENTRY"
    if [ -d "$ROOT_SERVER_DIR/lib" ]; then
        find "$ROOT_SERVER_DIR/lib" -type f -name '*.sh' -print0 | sort -z | xargs -0 -r cat
    fi
    if [ -d "$ROOT_SERVER_DIR/module" ]; then
        find "$ROOT_SERVER_DIR/module" -type f -name '*.sh' -print0 | sort -z | xargs -0 -r cat
    fi
}
root_block() {
    root_src | awk -v n="$1" '
        BEGIN { s = "# >>> gn-" n; e = "# <<< gn-" n }
        function hit(line, m,   r) { if (index(line, m) != 1) return 0; r = substr(line, length(m) + 1, 1); return (r == "" || r == " " || r == "(") }
        !on && hit($0, s) { on = 1 }
        on { print }
        on && hit($0, e) { on = 0 }'
}
root_func() {
    root_src | awk -v n="$1" 'index($0, n "() {") == 1 { on = 1 } on { print } on && $0 == "}" { on = 0 }'
}
root_grep() { grep "$@" <(root_src); }   # kein Pipe: „grep -q“ hört früh auf, „cat“ bekäme SIGPIPE und „pipefail“ meldete einen Fehler
root_src_file() {
    if [ -z "${_RS_FILE:-}" ] || [ ! -f "$_RS_FILE" ]; then
        if [ -n "${T:-}" ] && [ -d "$T" ]; then _RS_FILE=$T/.rootsrc.all   # Wegwerf-Ordner des Tests räumt auf
        else _RS_FILE=$(mktemp "${TMPDIR:-/tmp}/gn-rootsrc.XXXXXX"); trap 'rm -f "$_RS_FILE"' EXIT; fi
        root_src > "$_RS_FILE"
    fi
    printf '%s\n' "$_RS_FILE"
}
