# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 20-ausgabe: Ausgabe (Farben, step/ok/warn/fail/die), ERR-Trap ohne Befehlstext (S5), Zustand von install/update (S6, zs_*).
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

# ---------------------------------------------------------------- Ausgabe
c_ok=$'\e[32m'; c_warn=$'\e[33m'; c_err=$'\e[31m'; c_dim=$'\e[2m'; c_b=$'\e[1m'; c_0=$'\e[0m'
[ -t 1 ] || { c_ok=; c_warn=; c_err=; c_dim=; c_b=; c_0=; }
step() { echo; echo "${c_b}▶ $*${c_0}"; [ -z "${GN_ZS_RUN:-}" ] || zs_step "$*"; }   # bei install/update: Schritt im Zustand vermerken (S6)
ok()   { echo "  ${c_ok}✔${c_0} $*"; }
warn() { echo "  ${c_warn}⚠${c_0} $*"; WARNINGS+=("$*"); }
fail() { echo "  ${c_err}✖${c_0} $*"; FAILS=$((FAILS+1)); }
die()  { echo "${c_err}✖ $*${c_0}" >&2; exit 1; }
WARNINGS=(); FAILS=0
# ERR-Trap: nur Datei:Zeile und Funktion – nie den Befehlstext (der kann Passwörter/Schlüssel aus Argumenten enthalten)
gn_err_trap() {   # gn_err_trap ZEILE – Ort des Fehlers (Modul-Datei bzw. Einstieg) + Funktionskette, ohne Befehl
    local src=${BASH_SOURCE[1]:-?} fn=${FUNCNAME[1]:-main} chain="" i
    for (( i = 2; i < ${#FUNCNAME[@]}; i++ )); do chain+="${chain:+ ← }${FUNCNAME[i]}"; done
    echo "${c_err}✖ Abbruch in ${src##*/}:${1:-?} (Funktion ${fn}${chain:+ ← $chain})${c_0}" >&2
}
trap 'gn_err_trap "$LINENO"' ERR

# Zustand von install/update (S6): je Lauf $GN_ZS_DIR/LAUF.laufend mit PID, Start und jedem Schritt (S Zeit Name / E Zeit Code Name).
# Bleibt die Datei nach dem Ende stehen, ist der Lauf abgebrochen – „ghostnode check“ und „bericht“ zeigen den Schritt; der nächste
# erfolgreiche Lauf räumt sie weg (LAUF.letzter = letzter erfolgreicher Lauf).
GN_ZS_DIR=${GN_ZS_DIR:-/var/lib/ghostnode/zustand}
GN_ZS_RUN=""
zs_open() { awk -F'\t' '$1 == "S" {n = $3} $1 == "E" {n = ""} END {print n}' "$1" 2>/dev/null; }   # offener Schritt (leer = keiner)
zs_start() {   # zs_start LAUF – Vermerk anlegen; nach dem Selbst-Update (exec, gleiche PID) weiter in derselben Datei
    local f="$GN_ZS_DIR/$1.laufend"
    ( umask 077; install -d -m 0700 "$GN_ZS_DIR" ) 2>/dev/null || return 0
    if [ -f "$f" ] && grep -qx "pid	$$" "$f"; then GN_ZS_RUN=$1; return 0; fi
    local t; if [ -f "$f" ]; then t=$(zs_text "$f"); [ -z "$t" ] || warn "$t – wird jetzt neu ausgeführt."; fi
    printf 'lauf\t%s\npid\t%s\nstart\t%s\n' "$1" "$$" "$(date +%s)" > "$f.tmp" && mv -f "$f.tmp" "$f" || return 0
    GN_ZS_RUN=$1
    trap 'zs_exit $?' EXIT
}
zs_step() {   # zs_step NAME – vorigen Schritt als fertig (0) schließen, neuen öffnen
    local f="$GN_ZS_DIR/$GN_ZS_RUN.laufend" o now; now=$(date +%s)
    [ -f "$f" ] || return 0
    o=$(zs_open "$f"); [ -z "$o" ] || printf 'E\t%s\t0\t%s\n' "$now" "$o" >> "$f"
    printf 'S\t%s\t%s\n' "$now" "${1//$'\t'/ }" >> "$f"
}
zs_ok() {   # erfolgreich fertig: Vermerk weg, nur „letzter erfolgreicher Lauf“ bleibt
    local f="$GN_ZS_DIR/$GN_ZS_RUN.laufend" o now; now=$(date +%s)
    [ -n "$GN_ZS_RUN" ] && [ -f "$f" ] || return 0
    o=$(zs_open "$f"); [ -z "$o" ] || printf 'E\t%s\t0\t%s\n' "$now" "$o" >> "$f"
    printf 'ende\t%s\t0\n' "$now" >> "$f"; mv -f "$f" "$GN_ZS_DIR/$GN_ZS_RUN.letzter" 2>/dev/null || true
    GN_ZS_RUN=""
}
zs_exit() {   # EXIT-Trap: Lauf endet ohne zs_ok → offenen Schritt mit dem Code schließen, Vermerk bleibt stehen
    local rc=$1 f="$GN_ZS_DIR/${GN_ZS_RUN:-}.laufend" o now; now=$(date +%s)
    [ -n "${GN_ZS_RUN:-}" ] && [ -f "$f" ] && grep -qx "pid	$$" "$f" || return 0
    o=$(zs_open "$f"); [ -z "$o" ] || printf 'E\t%s\t%s\t%s\n' "$now" "$rc" "$o" >> "$f"
    printf 'ende\t%s\t%s\n' "$now" "$rc" >> "$f"
}
zs_text() {   # zs_text DATEI – „Letzter Lauf „update“ (… ) abgebrochen bei Schritt „X“ (Code N)“ bzw. leer, wenn er gerade läuft
    local f=$1 lauf pid start last rc
    lauf=$(awk -F'\t' '$1 == "lauf" {print $2; exit}' "$f"); pid=$(awk -F'\t' '$1 == "pid" {print $2; exit}' "$f")
    start=$(awk -F'\t' '$1 == "start" {print $2; exit}' "$f")
    if ! grep -q '^ende	' "$f" && [[ "$pid" =~ ^[0-9]+$ ]] && [ "$pid" != "$$" ] && kill -0 "$pid" 2>/dev/null; then return 0; fi   # läuft gerade
    last=$(awk -F'\t' '$1 == "S" {n = $3} END {print n}' "$f"); rc=$(awk -F'\t' '$1 == "ende" {r = $3} END {print r}' "$f")
    printf 'Letzter Lauf „%s“ (gestartet %s) abgebrochen bei Schritt „%s“ (Code %s)' "${lauf:-?}" \
        "$( [[ "$start" =~ ^[0-9]+$ ]] && date -d "@$start" '+%d.%m.%Y %H:%M' 2>/dev/null || echo '?')" "${last:-vor dem ersten Schritt}" "${rc:-unbekannt}"
}
zs_hinweis() {   # für check/bericht: abgebrochene install/update-Läufe melden
    local f t
    for f in "$GN_ZS_DIR"/*.laufend; do
        [ -f "$f" ] || continue
        t=$(zs_text "$f"); [ -n "$t" ] || continue
        echo "  ${c_warn}⚠${c_0} $t – erneut: ghostnode $(awk -F'\t' '$1 == "lauf" {print $2; exit}' "$f")"
    done
    return 0
}
