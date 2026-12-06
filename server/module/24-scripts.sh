# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-scripts: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-scripts (Eigene Skripte server/scripts → Server (scripts_sync, cmd_scripts) + ghostnode crons)
# ---------------------------------------------------------------- eigene Skripte (server/scripts → Server)
SCRIPTS_DST=${GN_SCRIPTS_DST:-/opt/ghostnode/scripts}; SCRIPTS_BIN=${GN_SCRIPTS_BIN:-/usr/local/bin}; SCRIPTS_CRON=${GN_SCRIPTS_CRON:-/etc/cron.d/ghostnode-scripts}; SCRIPTS_STATE=${GN_SCRIPTS_STATE:-/var/lib/ghostnode}
scripts_src() { echo "$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/scripts"; }
script_meta() { sed -n "s/^#[[:space:]]*gn-$2:[[:space:]]*//p" "$1" | head -1; }   # script_meta DATEI schlüssel → Wert aus „# gn-schlüssel: …“
scripts_sync() {   # Skripte aus dem Git-Ordner server/scripts installieren, Befehle gn-NAME, Cron und Einmal-Ausführung
    local src; src=$(scripts_src)
    step "Eigene Skripte (server/scripts)"
    [ -d "$src" ] || { ok "kein Ordner $src – nichts zu tun"; return 0; }
    install -d -m 0755 "$SCRIPTS_DST" "$SCRIPTS_STATE"
    local f name n=0 bad=0 cron="" state=$SCRIPTS_STATE/scripts.done keep=" "
    touch "$state"; chmod 600 "$state"
    for f in "$src"/*; do
        [ -f "$f" ] || continue
        name=$(basename "$f")
        case "$name" in _*|*.md|*.txt|README*) continue ;; esac          # _name = ausgeschaltet, Doku wird übersprungen
        [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || { warn "übersprungen (Name): $name"; bad=$((bad+1)); continue; }
        [ -L "$f" ] && { warn "übersprungen (symbolischer Link): $name"; bad=$((bad+1)); continue; }
        case "$name" in
            *.sh) bash -n "$f" 2>/dev/null || { warn "Syntaxfehler – nicht installiert: $name (bash -n $f)"; bad=$((bad+1)); continue; } ;;
            *.py) python3 -m py_compile "$f" 2>/dev/null || { warn "Syntaxfehler – nicht installiert: $name"; bad=$((bad+1)); continue; } ;;
        esac
        head -1 "$f" | grep -q '^#!' || { warn "übersprungen (erste Zeile braucht #!/bin/bash o. ä.): $name"; bad=$((bad+1)); continue; }
        install -m 0755 "$f" "$SCRIPTS_DST/$name"
        local cmd="gn-${name%.*}"
        ln -sfn "$SCRIPTS_DST/$name" "$SCRIPTS_BIN/$cmd"
        keep+="$name "
        local c r h; c=$(script_meta "$f" cron); r=$(script_meta "$f" run)
        if [ -n "$c" ]; then
            if [[ "$c" =~ ^(@(hourly|daily|weekly|monthly|reboot)|[0-9*/,-]+[[:space:]]+[0-9*/,-]+[[:space:]]+[0-9*/,-]+[[:space:]]+[0-9*/,-]+[[:space:]]+[0-9*/,-]+)$ ]]; then
                cron+="$c root $SCRIPTS_DST/$name >> /var/log/ghostnode-scripts.log 2>&1"$'\n'
            else warn "$name: ungültige Zeitangabe „gn-cron: $c“ – kein Cron"; fi
        fi
        h=$(sha256sum "$f" | cut -c1-16)
        if [ "$r" = always ] || { [ "$r" = once ] && ! grep -qx "$name $h" "$state"; }; then
            if "$SCRIPTS_DST/$name" >> "${GN_SCRIPTS_LOG:-/var/log/ghostnode-scripts.log}" 2>&1; then ok "$name ausgeführt ($r)"; else warn "$name ($r) endete mit Fehler – /var/log/ghostnode-scripts.log"; fi
            [ "$r" = once ] && { grep -v "^$name " "$state" > "$state.tmp" || true; echo "$name $h" >> "$state.tmp"; mv "$state.tmp" "$state"; }
        fi
        n=$((n+1)); ok "$cmd${c:+  · Cron: $c}${r:+  · Ausführen: $r}"
    done
    # entfernte Skripte aufräumen (nur, was wir selbst installiert haben)
    for f in "$SCRIPTS_DST"/*; do
        [ -f "$f" ] || continue; name=$(basename "$f")
        [[ "$keep" == *" $name "* ]] && continue
        rm -f "$f" "$SCRIPTS_BIN/gn-${name%.*}"; ok "entfernt: $name"
    done
    if [ -n "$cron" ]; then { echo "# erzeugt von ghostnode-root.sh (ghostnode scriptload) – Quelle: server/scripts im Git"; echo "SHELL=/bin/bash"; echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"; printf '%s' "$cron"; } > "$SCRIPTS_CRON"; chmod 644 "$SCRIPTS_CRON"
    else rm -f "$SCRIPTS_CRON"; fi
    ok "$n Skript(e) installiert$([ $bad -gt 0 ] && echo ", $bad übersprungen")"
}
cmd_scripts() {   # Liste der installierten eigenen Skripte
    local f
    [ -d "$SCRIPTS_DST" ] && ls "$SCRIPTS_DST" >/dev/null 2>&1 || { echo "Noch keine eigenen Skripte (Ordner server/scripts, dann: ghostnode scriptload)."; return 0; }
    for f in "$SCRIPTS_DST"/*; do [ -f "$f" ] || continue
        printf '  %-22s %s%s%s\n' "gn-$(basename "${f%.*}")" "$(script_meta "$f" desc)" "$(c=$(script_meta "$f" cron); [ -n "$c" ] && echo "  [Cron: $c]")" "$(r=$(script_meta "$f" run); [ -n "$r" ] && echo "  [$r]")"
    done
}

cmd_crons() {
    step "Geplante Aufgaben"
    local n st t rc
    for n in aufgaben waechter backup update; do
        grep -q "ghostnode-run $n " /etc/cron.d/ghostnode 2>/dev/null || continue
        st=/var/lib/ghostnode/cron-$n.status
        if [ -f "$st" ]; then read -r t rc < "$st"; [ "$rc" = 0 ] && ok "$n – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') ✔" || fail "$n – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') mit Fehler $rc"
        else ok "$n – noch nicht gelaufen"; fi
    done
    echo; echo "  Zeitplan (/etc/cron.d/ghostnode):"; grep -v '^#\|^SHELL\|^PATH' /etc/cron.d/ghostnode | sed 's/^/    /'
    echo; echo "  Letzte Einträge (/var/log/ghostnode-cron.log):"; tail -8 /var/log/ghostnode-cron.log 2>/dev/null | sed 's/^/    /' || true
}
# <<< gn-scripts
