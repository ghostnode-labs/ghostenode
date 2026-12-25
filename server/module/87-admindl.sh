# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-admindl: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-admindl (geschützte Downloads im Marktplatz aus dem privaten Werkzeug-Repo – Tests: tools/tests/admindl_root_test.sh)
# Das Holen macht server/libexec/ghostnode-admindl.py als root (Cron alle 4 Stunden, dazu „install“/„update“). Ablage außerhalb des Webroots:
# /var/lib/ghostnode/admindl (root schreibt, Web-Benutzer liest). Der GitHub-Schlüssel liegt nur in /etc/ghostnode/admindl.token (0600 root).
#   Befehl  ghostnode admindl [status|schluessel [--stdin]|schluessel entfernen|holen|check|remove]
ADL_TOKEN=${ADL_TOKEN:-$CONF_DIR/admindl.token}
ADL_EXTRA=${ADL_EXTRA:-$CONF_DIR/admindl-extra.conf}
ADL_DIR=${ADL_DIR:-/var/lib/ghostnode/admindl}
ADL_BIN=${ADL_BIN:-/usr/local/sbin/ghostnode-admindl}
ADL_CRON_FILE=${ADL_CRON_FILE:-/etc/cron.d/ghostnode-admindl}
ADL_TOKEN_RE='^(github_pat_[A-Za-z0-9_]{20,250}|gh[a-z]_[A-Za-z0-9]{20,250})$'

adl_have_web() { [ -f "${WEB_DIR:-/nonexistent}/inc/modules/admindl.php" ]; }
adl_src() { printf '%s' "${GN_MOD_DIR%/module}/libexec/ghostnode-admindl.py"; }
adl_run() {   # adl_run holen|status|check – direkt aus dem eigenen Checkout
    ADL_DIR="$ADL_DIR" ADL_TOKEN="$ADL_TOKEN" ADL_EXTRA="$ADL_EXTRA" python3 -I "$(adl_src)" "$1" "--gruppe=${APP_USER:-ghostnode}"
}
adl_install() {   # Programm + Zeitplan
    [[ "${APP_USER:-}" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || { warn "Admin-Downloads: Web-Benutzer ungültig – Zeitplan nicht eingerichtet."; return 1; }
    gn_libexec_install ghostnode-admindl.py "$ADL_BIN" 0700
    {
        echo "# GhostNode – geschützte Downloads holen (erzeugt von ghostnode-root.sh; „ghostnode admindl remove“ entfernt es)"
        echo "SHELL=/bin/sh"
        echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
        echo "23 */4 * * * root ghostnode-run admindl $ADL_BIN holen --gruppe=$APP_USER"
    } > "$ADL_CRON_FILE.tmp" && chmod 644 "$ADL_CRON_FILE.tmp" && mv -f "$ADL_CRON_FILE.tmp" "$ADL_CRON_FILE"
}
adl_auto() {   # aus „install“ und „update“ – bricht nie ab
    if ! want web || ! adl_have_web; then
        rm -f "$ADL_CRON_FILE"; return 0
    fi
    adl_install || return 0
    [ -f "$ADL_TOKEN" ] || return 0
    adl_run holen || warn "Admin-Downloads: Abruf nicht vollständig – Einzelheiten: ghostnode admindl status"
    return 0
}
adl_schluessel() {   # ghostnode admindl schluessel [--stdin|entfernen] – nie als Argument, nie auf dem Bildschirm
    local tok="" tmp
    if [ "${ARGS[1]:-}" = entfernen ]; then
        rm -f "$ADL_TOKEN"; ok "Schlüssel entfernt – schon geladene Dateien bleiben (alles löschen: ghostnode admindl remove)."; return 0
    fi
    if [ "${ARGS[1]:-}" = --stdin ]; then
        [ "${#ARGS[@]}" -le 2 ] || { die "Aufruf: ghostnode admindl schluessel [--stdin|entfernen]"; return 1; }
        IFS= read -r tok || true
    elif [ -n "${ARGS[1]:-}" ]; then
        { die "Der Schlüssel wird nie als Argument übergeben. Aufruf: ghostnode admindl schluessel [--stdin|entfernen]"; return 1; }
    else
        [ -t 0 ] || { die "Bitte direkt im Terminal ausführen (Eingabe nötig) – oder: ghostnode admindl schluessel --stdin."; return 1; }
        echo "GitHub → Settings → Developer settings → Fine-grained tokens: nur ghostnode-labs/admintools, „Contents: Read-only“."
        read -r -s -p "  Schlüssel (Eingabe unsichtbar): " tok; echo
    fi
    tok=$(printf '%s' "$tok" | tr -d '[:space:]')
    if ! [[ "$tok" =~ $ADL_TOKEN_RE ]]; then
        tok=""; die "Das sieht nicht wie ein GitHub-Schlüssel aus (github_pat_…) – nichts gespeichert."; return 1
    fi
    install -d -m 0750 "$CONF_DIR"
    tmp=$(umask 077; mktemp "$CONF_DIR/.admindl.XXXXXX") || { tok=""; die "Konnte keine Temp-Datei in $CONF_DIR anlegen."; return 1; }
    if ! { printf '%s\n' "$tok" > "$tmp"; }; then rm -f "$tmp"; tok=""; die "Schreiben fehlgeschlagen – nichts gespeichert."; return 1; fi
    tok=""
    chmod 600 "$tmp" && mv -f "$tmp" "$ADL_TOKEN" || { rm -f "$tmp"; die "Ablegen fehlgeschlagen – nichts gespeichert."; return 1; }
    ok "Gespeichert: $ADL_TOKEN (0600, nur root) – der Schlüssel wird nirgends angezeigt."
    adl_have_web || { warn "Die Webseite auf diesem Server ist noch ohne diese Funktion – zuerst: ghostnode update"; return 0; }
    adl_install || return 0
    adl_run holen || warn "Gespeichert, aber der Abruf war nicht erfolgreich – siehe oben (erneut: ghostnode admindl holen)."
}
adl_check() {   # für „ghostnode check“ (nur lesen, kein Netz)
    adl_have_web || return 0
    [ -f "$ADL_TOKEN" ] || return 0   # nicht eingerichtet = kein Fehler
    [ -f "$ADL_CRON_FILE" ] && ok "Admin-Downloads: Zeitplan eingerichtet" || warn "Admin-Downloads: Zeitplan fehlt – ghostnode update"
    [ "$(stat -c '%a %U' "$ADL_TOKEN" 2>/dev/null)" = "600 root" ] || warn "Admin-Downloads: $ADL_TOKEN sollte 0600 root sein"
    if adl_run check >/dev/null 2>&1; then ok "Admin-Downloads: Dateien geprüft, letzter Abruf ohne Fehler"; else warn "Admin-Downloads: Fehler – ghostnode admindl status"; fi
}
cmd_admindl() {   # ghostnode admindl [status|schluessel [--stdin]|schluessel entfernen|holen|check|remove]
    case "${ARGS[0]:-status}" in
        status) step "Admin-Downloads"; adl_run status || true
            [ -f "$ADL_CRON_FILE" ] && ok "Zeitplan: alle 4 Stunden" || warn "Zeitplan fehlt – ghostnode update" ;;
        schluessel|schlüssel|key) adl_schluessel ;;
        holen|fetch) step "Admin-Downloads holen"; adl_run holen || die "Abruf nicht vollständig – siehe oben." ;;
        check) step "Admin-Downloads prüfen"; adl_run check || die "Prüfung meldet Fehler – siehe oben." ;;
        remove|entfernen)
            rm -f "$ADL_CRON_FILE" "$ADL_BIN" "$ADL_TOKEN"
            [[ "$ADL_DIR" == */admindl ]] && [ -d "$ADL_DIR" ] && rm -rf -- "$ADL_DIR"
            ok "Entfernt: Zeitplan, Programm, Schlüssel und geladene Dateien („ghostnode update“ legt nur den Zeitplan wieder an)." ;;
        *) die "Aufruf: ghostnode admindl [status|schluessel [--stdin|entfernen]|holen|check|remove]" ;;
    esac
}
# <<< gn-admindl
