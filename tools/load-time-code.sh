#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# Listet alle Zeilen der Root-Skript-Datei, die BEIM LADEN ausgeführt werden
# (Zuweisungen, Befehle, case-Verteiler, trap/set/umask …), also nicht im Rumpf
# einer Funktion stehen und keine Kommentare, Leerzeilen, Heredoc-Inhalte oder
# Fortsetzungszeilen mehrzeiliger '…'- / "…"-Strings sind.
#
# Aufruf:  tools/load-time-code.sh [Datei]
#          Standard: server/ghostnode-root.sh
# Ausgabe: Zeilen  NR<TAB>BLOCK<TAB>ART<TAB>Text
#          danach Zusammenfassung mit Zeilen, die mit „#“ beginnen.
#
# Erkennung (bewusst einfach, keine vollständige Bash-Grammatik):
#  - Funktionsbeginn: Zeile beginnt mit name() {  – endet, wenn die Klammertiefe
#    wieder 0 ist. Klammern in '…', "…" und Kommentaren zählen nicht; Quotes
#    können über mehrere Zeilen gehen (Zustand wird mitgeführt).
#  - Heredoc: <<WORT, <<-WORT, <<'WORT', <<"WORT" (nicht <<<). Der Körper bis zur
#    Zeile WORT (bei <<- mit führenden Tabs) wird übersprungen.
#  - Block: „# >>> gn-NAME“ startet, „# <<< gn-NAME“ beendet; außerhalb: KERN.
set -euo pipefail

here="$(cd "$(dirname "$0")/.." && pwd)"
file="${1:-$here/server/ghostnode-root.sh}"
[ -r "$file" ] || { echo "Datei nicht lesbar: $file" >&2; exit 2; }

prog=$(cat <<'AWK'
# scan(s): zählt { und } außerhalb von Quotes/Kommentaren in ob/cb und führt
# den Quote-Zustand qst (""|"sq"|"dq") über Zeilen hinweg fort.
function scan(s,   i, n, ch) {
    ob = 0; cb = 0; n = length(s); i = 1
    while (i <= n) {
        ch = substr(s, i, 1)
        if (qst == "sq") { if (ch == "'") qst = ""; i++; continue }
        if (qst == "dq") {
            if (ch == "\\") i++
            else if (ch == "\"") qst = ""
            i++; continue
        }
        if (ch == "\\") { i += 2; continue }
        if (ch == "'") qst = "sq"
        else if (ch == "\"") qst = "dq"
        else if (ch == "#" && (i == 1 || substr(s, i - 1, 1) ~ /[ \t]/)) break
        else if (ch == "{") ob++
        else if (ch == "}") cb++
        i++
    }
}
BEGIN { depth = 0; infn = 0; hd = ""; hdtab = 0; block = "KERN"; total = 0; qst = ""; cont = 0 }
{
    line = $0

    # 1) Im Heredoc-Körper: nur auf das Abschluss-Wort achten.
    if (hd != "") {
        t = line
        if (hdtab) sub(/^\t+/, "", t)
        if (t == hd) hd = ""
        next
    }

    # 2) Fortsetzung eines mehrzeiligen Strings: Argument, kein eigener Befehl.
    if (qst != "") {
        scan(line); cont++
        next
    }

    # 3) Block-Marker (Kommentare, steuern aber den Blocknamen).
    if (line ~ /^# >>> gn-/) {
        b = line; sub(/^# >>> /, "", b); sub(/[ (:].*$/, "", b)
        block = b
        next
    }
    if (line ~ /^# <<< gn-/) { block = "KERN"; next }

    # 4) Kommentar- und Leerzeilen.
    if (line ~ /^[ \t]*#/ || line ~ /^[ \t]*$/) next

    # 5) Klammern und Quote-Zustand dieser Zeile.
    scan(line)
    o = ob; k = cb
    c = line
    gsub(/'[^']*'/, "", c); gsub(/"[^"]*"/, "", c)
    sub(/[ \t]#.*$/, "", c)

    if (infn == 1) {
        # 6) Funktionsrumpf: nichts ausgeben, nur die Tiefe mitzählen.
        depth += o - k
        if (depth <= 0) { infn = 0; depth = 0 }
    } else if (depth == 0 && line ~ /^[A-Za-z_][A-Za-z0-9_]*\(\) *\{/) {
        # 7) Funktionsbeginn (auch Einzeiler wie f() { …; }).
        infn = 1
        depth = o - k
        if (depth <= 0) { infn = 0; depth = 0 }
    } else {
        # 8) Ladezeit-Code ausgeben. Gruppen { … } außerhalb von Funktionen zählen mit.
        depth += o - k
        if (depth < 0) depth = 0

        kind = "befehl"
        if (c ~ /^[ \t]*(if|elif|then|else|fi|for|while|until|do|done)([ \t;]|$)/) kind = "ablauf"
        else if (c ~ /^[ \t]*case[ \t]/) kind = "case"
        else if (c ~ /^[ \t]*trap[ \t]/) kind = "trap"
        else if (c ~ /^[ \t]*(set|umask|shopt|export|readonly|declare|typeset|local|eval|source|unset|alias)([ \t]|$)/) kind = "setzt-um"
        else if (c ~ /^[ \t]*\.[ \t]/) kind = "source"
        else if (c ~ /^[ \t]*[A-Za-z_][A-Za-z0-9_]*(\[[^]]*\])?\+?=/) kind = "zuweisung"
        else if (c ~ /^[ \t]*\{/ || c ~ /^[ \t]*\(/) kind = "gruppe"
        else if (c ~ /^[ \t]*[A-Za-z_][A-Za-z0-9_.-]*([ \t]|$)/) kind = "befehl"

        text = line
        sub(/^[ \t]+/, "", text)
        printf "%d\t%s\t%s\t%s\n", NR, block, kind, text
        cnt[block]++
        total++
    }

    # 9) Heredoc-Start in dieser Zeile (nicht <<<, nur das erste Vorkommen).
    if (match(line, /<<-?['"]?[A-Za-z_][A-Za-z0-9_]*['"]?/)) {
        if (!(RSTART > 1 && substr(line, RSTART - 1, 1) == "<")) {
            s = substr(line, RSTART, RLENGTH)
            hdtab = (s ~ /^<<-/)
            w = s; sub(/^<<-?/, "", w); gsub(/['"]/, "", w)
            hd = w
        }
    }
}
END {
    printf "# Zeilen mit Ladezeit-Code: %d\n", total
    printf "# Fortsetzungszeilen mehrzeiliger Strings (nicht ausgegeben): %d\n", cont
    printf "# Klammertiefe am Dateiende: %d (0 = Funktionen sauber geschlossen)\n", depth
    printf "# Anzahl je Block (Blockname, Zeilen):\n"
    fflush()
    for (b in cnt) printf "#   %-28s %d\n", b, cnt[b] | "sort -k3,3nr"
    close("sort -k3,3nr")
}
AWK
)

awk "$prog" "$file"
