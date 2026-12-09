# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-motd: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-motd (GhostNode-Anmeldebild statt Ubuntu-Werbung – Tests: tools/tests/motd_root_test.sh)
# Eigene Umsetzung. Gelesen (nur Verhalten, kein fremder Code): Handbuchseiten pam_motd(8) und run-parts(8), Ubuntu-Skripte in
# /etc/update-motd.d (Namen/Aufgaben), /etc/default/motd-news.
#   Was      „ghostnode motd [status|an|aus|vorschau]“ – /etc/update-motd.d/05-ghostnode (root:root 0755, Quelle server/libexec/ghostnode-motd.py)
#            zeigt bei jeder SSH-Anmeldung Zustand, Warnungen und Schnellbefehle. Das Programm liest nur Dateien und „systemctl is-active“
#            (kein Netz, kein PHP, keine Datenbank, keine Geheimnisse) und endet immer mit Code 0.
#   Ubuntu   Werbe-/Hinweis-Skripte (10-help-text, 50-motd-news, 50-landscape-sysinfo, *esm*, 91-contract-ux-info, 80-livepatch, 00-header …)
#            werden nie gelöscht, nur ausführbar-Bit weg (chmod a-x); die ursprünglichen Rechte stehen in /etc/ghostnode/motd.state,
#            /etc/default/motd-news wird ENABLED=0 (Kopie der Datei in /etc/ghostnode/motd-news.orig). „aus“ stellt alles wie vorher her
#            (Rechte, Datei) und entfernt das GhostNode-Bild. 98-reboot-required bleibt unberührt (90-updates-available ist abgeschaltet: das GhostNode-Bild zeigt die Updates selbst).
#   Farben   standardmäßig an (auch bei der Anmeldung über pam_motd), aus mit NO_COLOR oder „ghostnode motd farbe aus“ (MOTD_FARBE='0' in motd.conf).
#   Standard „install“ und „update“ schalten es ein (idempotent); wer „ghostnode motd aus“ gewählt hat (MOTD_AUS=1 in motd.conf), behält Ubuntus Bild.
MOTD_DIR=${MOTD_DIR:-/etc/update-motd.d}
MOTD_FILE=${MOTD_FILE:-$MOTD_DIR/05-ghostnode}
MOTD_NEWS=${MOTD_NEWS:-/etc/default/motd-news}
MOTD_STATE=${MOTD_STATE:-$CONF_DIR/motd.state}
MOTD_NEWS_ORIG=${MOTD_NEWS_ORIG:-$CONF_DIR/motd-news.orig}
MOTD_CONF=${MOTD_CONF:-$CONF_DIR/motd.conf}
# Namen (Muster) der Ubuntu-Skripte, die abgeschaltet werden – nur wenn vorhanden und ausführbar
MOTD_NOISE=(00-header 10-help-text 90-updates-available 50-motd-news 50-landscape-sysinfo '*esm*' '*ubuntu-pro*' '*ubuntu-advantage*' 80-livepatch 91-contract-ux-info '*workshop*')

motd_src() { printf '%s' "${GN_MOD_DIR%/module}/libexec/ghostnode-motd.py"; }
motd_noise_files() {   # abzuschaltende Skripte (ausführbar, nicht unseres), ein Pfad je Zeile
    local f n p
    for f in "$MOTD_DIR"/*; do
        [ -e "$f" ] || continue; n=${f##*/}
        [ "$f" = "$MOTD_FILE" ] && continue
        [ -f "$f" ] && [ -x "$f" ] || continue
        for p in "${MOTD_NOISE[@]}"; do
            # shellcheck disable=SC2053
            [[ $n == $p ]] && { printf '%s\n' "$f"; break; }
        done
    done
    return 0   # nie mit Fehlercode enden (läuft in <( ), sonst meldet die Fehlerfalle „Abbruch“)
}
motd_state_has() { [ -f "$MOTD_STATE" ] && grep -qxF "mode	$2	$1" "$MOTD_STATE" 2>/dev/null; }
motd_aus_flag() { [ -f "$MOTD_CONF" ] && grep -q "^MOTD_AUS='1'$" "$MOTD_CONF" 2>/dev/null; }
motd_install_file() {   # Programm nach 05-ghostnode (root:root 0755), nur bei Änderung neu schreiben
    local src; src=$(motd_src)
    [ -f "$src" ] || die "Programm fehlt: $src – Checkout unvollständig"
    mkdir -p "$MOTD_DIR"
    if [ -f "$MOTD_FILE" ] && [ ! -L "$MOTD_FILE" ] && cmp -s "$src" "$MOTD_FILE" && [ "$(stat -c '%a %u %g' "$MOTD_FILE")" = "755 0 0" ]; then return 0; fi
    gn_libexec_install ghostnode-motd.py "$MOTD_FILE" 0755
}
motd_an() {
    local f m n news_changed=0
    step "Anmeldebild (MOTD)"
    motd_install_file
    install -d -m 0755 "$CONF_DIR" 2>/dev/null || true
    [ -f "$MOTD_STATE" ] || : > "$MOTD_STATE"; chmod 600 "$MOTD_STATE"
    while IFS= read -r f; do
        [ -n "$f" ] || continue
        m=$(stat -L -c '%a' -- "$f") || continue
        motd_state_has "$f" "$m" || printf 'mode\t%s\t%s\n' "$m" "$f" >> "$MOTD_STATE"
        chmod a-x -- "$f" && n=${f##*/} && ok "Ubuntu-Hinweis abgeschaltet: $n"
    done < <(motd_noise_files)
    # motd-news: Wert merken, ENABLED=0 setzen
    if ! grep -q '^news	' "$MOTD_STATE" 2>/dev/null; then
        if [ -f "$MOTD_NEWS" ]; then cp -p -- "$MOTD_NEWS" "$MOTD_NEWS_ORIG" && printf 'news\tfile\n' >> "$MOTD_STATE"
        else printf 'news\tnone\n' >> "$MOTD_STATE"; fi
        news_changed=1
    fi
    if [ -f "$MOTD_NEWS" ]; then
        if grep -q '^ENABLED=' "$MOTD_NEWS"; then grep -qx 'ENABLED=0' "$MOTD_NEWS" || { sed -i 's/^ENABLED=.*/ENABLED=0/' "$MOTD_NEWS"; news_changed=1; }
        else printf 'ENABLED=0\n' >> "$MOTD_NEWS"; news_changed=1; fi
    elif [ -d "${MOTD_NEWS%/*}" ]; then printf 'ENABLED=0\n' > "$MOTD_NEWS"; chmod 644 "$MOTD_NEWS"; news_changed=1; fi
    [ "$news_changed" = 1 ] && ok "motd-news aus (ENABLED=0)"
    if [ -f "$MOTD_CONF" ]; then sed -i "/^MOTD_AUS=/d" "$MOTD_CONF"; [ -s "$MOTD_CONF" ] || rm -f "$MOTD_CONF"; fi
    ok "Anmeldebild an: $MOTD_FILE (Vorschau: ghostnode motd vorschau)"
}
motd_aus() {
    local k a b f
    step "Anmeldebild (MOTD) aus"
    if [ -f "$MOTD_STATE" ]; then
        while IFS=$'\t' read -r k a b; do
            case "$k" in
                mode) [[ $a =~ ^[0-7]{3,4}$ ]] && [[ $b == "$MOTD_DIR"/* ]] && [[ ${b##*/} =~ ^[0-9A-Za-z._-]+$ ]] && [ -f "$b" ] && chmod "$a" -- "$b" && ok "wiederhergestellt: ${b##*/} ($a)" ;;
                news) if [ "$a" = file ] && [ -f "$MOTD_NEWS_ORIG" ]; then cp -p -- "$MOTD_NEWS_ORIG" "$MOTD_NEWS"; ok "motd-news wie vorher"
                      elif [ "$a" = none ]; then rm -f -- "$MOTD_NEWS"; fi ;;
            esac
        done < "$MOTD_STATE"
        rm -f -- "$MOTD_STATE" "$MOTD_NEWS_ORIG"
    fi
    f=$MOTD_FILE; [ -e "$f" ] || [ -L "$f" ] && rm -f -- "$f"
    mkdir -p "$(dirname "$MOTD_CONF")"; touch "$MOTD_CONF"; chmod 600 "$MOTD_CONF"
    grep -q "^MOTD_AUS=" "$MOTD_CONF" || printf "MOTD_AUS='1'\n" >> "$MOTD_CONF"
    ok "Ubuntus Anmeldebild ist wie vorher (install/update schalten es nicht wieder ein; „ghostnode motd an“ tut es)."
}
motd_auto() {   # von install/update: einschalten, außer es wurde mit „aus“ bewusst abgeschaltet; Fehler brechen nie ab
    motd_aus_flag && return 0
    ( motd_an ) || { warn "Anmeldebild nicht eingerichtet – erneut: ghostnode motd an"; return 0; }
}
motd_status() {
    local n=0 f any=0 k a
    if [ -f "$MOTD_FILE" ] && [ -x "$MOTD_FILE" ]; then ok "Anmeldebild: an ($MOTD_FILE)"; any=1
    else echo "  – Anmeldebild: aus (Ubuntu-Standard)"; fi
    if [ -f "$MOTD_STATE" ]; then
        while IFS=$'\t' read -r k a f; do [ "$k" = mode ] && { n=$((n + 1)); echo "    abgeschaltet: ${f##*/} (war $a)"; }; done < "$MOTD_STATE"
        [ "$n" -gt 0 ] || echo "    keine Ubuntu-Skripte abgeschaltet"
    fi
    [ -f "$MOTD_NEWS" ] && echo "  motd-news: $(grep -m1 '^ENABLED=' "$MOTD_NEWS" 2>/dev/null || echo 'ENABLED nicht gesetzt')"
    if [ -f "$MOTD_CONF" ] && grep -q "^MOTD_FARBE='0'" "$MOTD_CONF"; then echo "  Farben: aus (ghostnode motd farbe an)"; else echo "  Farben: an (ghostnode motd farbe aus; NO_COLOR schaltet sie aus)"; fi
    motd_aus_flag && echo "  Hinweis: mit „ghostnode motd aus“ abgeschaltet – install/update lassen es aus."
    [ "$any" = 1 ] || return 0
}
motd_farbe_set() {   # an|aus → MOTD_FARBE in motd.conf (1/0)
    local v=1 f=$MOTD_CONF
    [ "$1" = aus ] && v=0
    mkdir -p "$(dirname "$f")"; touch "$f"; chmod 600 "$f"
    sed -i '/^MOTD_FARBE=/d' "$f"; printf "MOTD_FARBE='%s'\n" "$v" >> "$f"
    ok "Farben im Anmeldebild: $1 (NO_COLOR schaltet sie immer aus)"
}
motd_vorschau() {   # folgt der Farb-Einstellung; ist die Ausgabe kein Terminal, ohne Farben
    local p=$MOTD_FILE f=()
    [ -f "$p" ] || { p=$(motd_src); [ -f "$p" ] || die "Programm fehlt"; }
    [ -t 1 ] || f=(--farbe aus)
    if [ "$p" = "$MOTD_FILE" ]; then "$p" "${f[@]}" || true; else python3 "$p" "${f[@]}" || true; fi
}
cmd_motd() {   # ghostnode motd [status|an|aus|vorschau|farbe an|aus]
    local pos=() a
    for a in "${ARGS[@]}"; do case "$a" in -*) ;; *) pos+=("$a") ;; esac; done
    case "${pos[0]:-status}" in
        status) motd_status ;;
        an|on|ein) motd_an ;;
        aus|off) motd_aus ;;
        vorschau|preview|test) motd_vorschau ;;
        farbe|color) case "${pos[1]:-}" in an|aus) motd_farbe_set "${pos[1]}" ;; *) die "Aufruf: ghostnode motd farbe an|aus" ;; esac ;;
        *) die "Aufruf: ghostnode motd [status|an|aus|vorschau|farbe an|aus]" ;;
    esac
}
# <<< gn-motd
