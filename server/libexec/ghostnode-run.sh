#!/bin/sh
# ghostnode-run NAME BEFEHL… – führt einen geplanten Job aus und protokolliert Dauer, Ergebnis und bei Fehlern die letzten Zeilen
n=$1; shift; S=/var/lib/ghostnode; L=/var/log/ghostnode-cron.log; mkdir -p "$S"
t0=$(date +%s); out=$("$@" 2>&1); rc=$?
echo "$(date '+%F %T') $n rc=$rc $(( $(date +%s) - t0 ))s" >> "$L"
# Passwörter/Schlüssel in Ausgaben unkenntlich machen (z. B. „Password for 'SuperUser' set to '…'“ aus einem Dienst-Protokoll)
mask() { sed -E "s/(pass(wor[dt])?|passwd|supw|secret|geheimnis|token|api[-_]?key)([^=:]{0,40}( set to |[=:] *))(['\"]?)[^ '\",;]{6,}/\1\3\5•••/Ig"; }
[ "$rc" -ne 0 ] && printf '%s\n' "$out" | tail -5 | mask | sed 's/^/    /' >> "$L"
echo "$(date +%s) $rc" > "$S/cron-$n.status"
[ -n "$GN_ECHO" ] && printf '%s\n' "$out" | mask   # Aufträge aus dem Admin-Panel zeigen die Ausgabe an
exit "$rc"
