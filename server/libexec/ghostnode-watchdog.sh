#!/bin/bash
# erzeugt von ghostnode-root.sh – prüft nginx, Webseite, Datenbank, Bot, HypeRate, TURN; Neustart nach 2 Fehlschlägen in Folge
S=/var/lib/ghostnode; mkdir -p "$S"; rc=0
# S2: setup.conf wird als root geladen – nur, wenn sie, ihr Ordner, das Link-Ziel und dessen Ordner root gehören und weder Gruppe noch
# Andere sie ändern können (gleiche Regel wie conf_source_ok in ghostnode-root.sh). Sonst NICHT laden, laut melden und mit Vorgaben
# weiterwachen (nginx, vorhandene Dienste, TURN, Zusatzspeicher) – Rückgabe 1, damit ghostnode-run die Meldung protokolliert und das
# Admin-Panel den Wächter rot zeigt. Ein Abbruch ließe alle Dienste unbewacht; still weiterlaufen verschwiege den Angriff.
W_UNSICHER=
gn_vertraut() {   # gn_vertraut DATEI → 0 = darf geladen werden; sonst Meldung in W_UNSICHER, Rückgabe 1
    local f=$1 me x o m r why=
    me=$(id -u); r=$(readlink -f -- "$f" 2>/dev/null) || r=
    [ -n "$r" ] || why="Ziel nicht auflösbar"
    for x in "$f" "$(dirname -- "$f")" ${r:+"$r" "$(dirname -- "$r")"}; do
        [ -z "$why" ] || break
        if ! o=$(stat -L -c '%u' -- "$x" 2>/dev/null) || ! m=$(stat -L -c '%a' -- "$x" 2>/dev/null) || [[ ! $m =~ ^[0-7]{3,4}$ ]]; then why="$x nicht prüfbar"
        elif { [ "$o" != 0 ] && [ "$o" != "$me" ]; } || (( 8#$m & 8#022 )); then why="$x gehört uid $o, Rechte $m – nur root darf ändern: chown root:root \"$x\"; chmod go-w \"$x\""; fi
    done
    [ -n "$why" ] || [ -f "$r" ] || why="keine normale Datei"
    [ -n "$why" ] || return 0
    W_UNSICHER="WARNUNG: Unsichere Einstellungsdatei $f – nicht geladen, Wächter läuft mit Vorgaben (ohne Webseiten-/Datenbank-Prüfung): $why"
    return 1
}
if [ -r /etc/ghostnode/setup.conf ]; then
    if gn_vertraut /etc/ghostnode/setup.conf; then . /etc/ghostnode/setup.conf; else echo "$W_UNSICHER" >&2; rc=1; fi
fi
unit() { [ -f "/etc/systemd/system/$1.service" ] || [ -x "/etc/init.d/$1" ] || [ -f "/run/$1.pid" ]; }
restart() {
    for x in "$@"; do
        if [ -d /run/systemd/system ]; then systemctl restart "$x"
        elif [ -x "/etc/init.d/$x" ]; then service "$x" restart >/dev/null 2>&1
        else echo "  (ohne systemd: $x bitte von Hand starten)"; fi   # nur Testumgebung
    done
}
code() { local c; c=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "$@" 2>/dev/null) || true; echo "${c:-000}"; }
probe() {   # probe NAME 1|0 DIENSTE…
    local n=$1 ok=$2 c; shift 2
    if [ "$ok" = 1 ]; then rm -f "$S/wd-$n"; return; fi
    c=$(( $(cat "$S/wd-$n" 2>/dev/null || echo 0) + 1 )); echo "$c" > "$S/wd-$n"
    if [ "$c" -ge 2 ]; then echo "$n antwortet nicht – Neustart: $*"; restart "$@"; rm -f "$S/wd-$n"; rc=1; else echo "$n antwortet nicht (1. Mal)"; fi
}
yes_if() { "$@" >/dev/null 2>&1 && echo 1 || echo 0; }
probe nginx "$(yes_if pgrep -x nginx)" nginx
if [ "${ROLE:-}" = alles ]; then
    c=$(code -H "Host: ${DOMAIN:-localhost}" http://127.0.0.1:18080/)
    fpm=$(ls /etc/init.d 2>/dev/null | grep -m1 '^php.*-fpm$' || systemctl list-unit-files 'php*-fpm.service' 2>/dev/null | grep -om1 '^php[0-9.]*-fpm')
    probe webseite "$([[ "$c" =~ ^[234] ]] && echo 1 || echo 0)" ${fpm:-} apache2
    [ "${DB_ENGINE:-}" = mariadb ] && probe datenbank "$(yes_if mysqladmin ping)" mariadb
fi
if [ "${RUN_MODE:-systemd}" = systemd ]; then
    unit ghostnode-hr  && probe hyperate "$([ "$(code http://127.0.0.1:18091/health)" != 000 ] && echo 1 || echo 0)" ghostnode-hr
    unit ghostnode-bot && probe bot "$([ "$(code http://127.0.0.1:18092/health)" != 000 ] && echo 1 || echo 0)" ghostnode-bot
    unit ghostnode-live && probe live "$([ "$(code http://127.0.0.1:18093/live/health)" = 200 ] && echo 1 || echo 0)" ghostnode-live
fi
command -v turnserver >/dev/null && probe turn "$(yes_if pgrep -x turnserver)" coturn
# 🗄 Zusatzspeicher (ghostnode speicher): Box + Bereiche eingehängt? sonst neu einhängen und abhängige Dienste neu starten
if [ -f /etc/ghostnode/speicher/speicher.conf ] && [ -x /usr/local/bin/ghostnode ]; then /usr/local/bin/ghostnode speicher waechter || rc=1; fi
[ -z "$W_UNSICHER" ] || echo "$W_UNSICHER" >&2   # am Ende noch einmal: ghostnode-run protokolliert nur die letzten Zeilen
exit $rc
