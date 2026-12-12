# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-gamehub: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-gamehub (🎮 Game Hub: Spiele-Datenbank aus Wikidata (CC0), News-Feeds, Gratis-Spiele – Tests: tools/tests/gamehub_root_test.sh, tools/tests/gamehub_test.php)
# Eigene Umsetzung (Besitzerin 2026-12-12). Gelesen, nichts übernommen: Wikidata-Query-Service-Richtlinien (User-Agent mit Kontakt-Angabe, Anfragen nicht
# parallel, Pausen), cron(8)/crontab(5) für /etc/cron.d. Die Abrufe selbst macht PHP (tools/gamehub-import.php → inc/modules/gamehub_data.php): nur serverseitig,
# mit SSRF-Schutz, Größen-/Zeitgrenzen und Wiederholung bei 429/5xx – die Besucher kontaktieren nie Wikidata, GamerPower, Steam oder die Feeds.
#   Befehl  ghostnode gamehub [status|import [--limit=N] [--force]|news|an|aus]
#     status  Zahlen, letzter Import, News-Feeds, Schalter der Zentrale, Cron
#     import  Spieldaten bei Wikidata abgleichen (Voll-Import beim ersten Mal ≈ 20 Minuten, danach nur Neues/Geändertes; --limit=N = Probelauf, --force = alles neu)
#     news    News-Feeds und Gratis-Spiele jetzt abrufen
#     an|aus  Zeitplan einrichten bzw. entfernen (Daten bleiben; „aus“ bleibt bei „ghostnode update“ aus)
#   Cron    /etc/cron.d/ghostnode-gamehub: stündlich News (Minute 17), wöchentlich Voll-Import (Sonntag 03:40), alle 5 Minuten „pending“ (nur wenn in der Zentrale
#           „Import starten“ gedrückt wurde; sonst ohne Ausgabe und ohne Netz). Läuft als Web-Benutzer (runuser), nie als root. „ghostnode update“/„install“
#           richten es ein und fordern beim allerersten Mal automatisch einen ersten Import an (der 5-Minuten-Lauf startet ihn – update wartet nicht darauf).
GH_CRON_FILE=${GH_CRON_FILE:-/etc/cron.d/ghostnode-gamehub}
GH_LOG=${GH_LOG:-/var/log/ghostnode-gamehub.log}
GH_LOGROTATE=${GH_LOGROTATE:-/etc/logrotate.d/ghostnode-gamehub}
GH_OFF=${GH_OFF:-$CONF_DIR/gamehub.off}
GH_PHP=${GH_PHP:-/usr/bin/php}
GH_STATE=${GH_STATE:-/var/lib/ghostnode}

gh_tool() { printf '%s' "${WEB_DIR:?}/tools/gamehub-import.php"; }
gh_enabled() { [ ! -e "$GH_OFF" ]; }
gh_have_tool() { [ -f "$(gh_tool)" ]; }
gh_cli() {   # gh_cli ARGS… → tools/gamehub-import.php als Web-Benutzer (Daten und Datenbank gehören ihm; root schreibt nie in data/)
    gh_have_tool || { warn "Game Hub: $(gh_tool) fehlt – erst „ghostnode update“."; return 1; }
    ( cd "$WEB_DIR" && runuser -u "${APP_USER:?}" -- "$GH_PHP" "$(gh_tool)" "$@" )
}
gh_cron_write() {   # Zeitplan (atomar); Benutzer und Pfade nur aus der Server-Einstellung, nie aus Eingaben
    local tool; tool=$(gh_tool)
    [[ "$APP_USER" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] && [[ "$tool" =~ ^/[A-Za-z0-9._/-]+$ ]] || { warn "Game Hub: Benutzer/Pfad für den Zeitplan ungültig – nichts geschrieben."; return 1; }
    {
        echo "# GhostNode – Game Hub: News stündlich, Spieldaten (Wikidata) wöchentlich, Import-Wunsch aus der Zentrale alle 5 Minuten"
        echo "# erzeugt von ghostnode-root.sh (ghostnode gamehub an) – „ghostnode gamehub aus“ entfernt es"
        echo "SHELL=/bin/sh"
        echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
        echo "*/5 * * * * root runuser -u $APP_USER -- $GH_PHP $tool pending >> $GH_LOG 2>&1"
        echo "17 * * * * root ghostnode-run gamehub-news runuser -u $APP_USER -- $GH_PHP $tool news"
        echo "40 3 * * 0 root ghostnode-run gamehub-import runuser -u $APP_USER -- $GH_PHP $tool import"
    } > "$GH_CRON_FILE.tmp" && chmod 644 "$GH_CRON_FILE.tmp" && mv -f "$GH_CRON_FILE.tmp" "$GH_CRON_FILE"
    printf '%s {\n    weekly\n    rotate 8\n    compress\n    missingok\n    notifempty\n}\n' "$GH_LOG" > "$GH_LOGROTATE.tmp" && chmod 644 "$GH_LOGROTATE.tmp" && mv -f "$GH_LOGROTATE.tmp" "$GH_LOGROTATE"
}
gh_cron_off() { rm -f "$GH_CRON_FILE" "$GH_LOGROTATE"; }
gh_auto() {   # aus „install“ und „update“: Zeitplan einrichten; beim allerersten Mal einen ersten Import anfordern (läuft über den 5-Minuten-Lauf, nicht hier)
    step "Game Hub (Spiele-Datenbank)"
    gh_have_tool || { warn "Game Hub: tools/gamehub-import.php fehlt im Webseiten-Ordner – Zeitplan nicht eingerichtet."; return 0; }
    if ! gh_enabled; then gh_cron_off; ok "Game Hub: abgewählt (wieder an: ghostnode gamehub an)"; return 0; fi
    gh_cron_write || return 0
    ok "Game Hub: Zeitplan eingerichtet ($GH_CRON_FILE) – News stündlich, Spieldaten wöchentlich"
    gh_cli request --wenn-leer >/dev/null 2>&1 && ok "Game Hub: erster Import wird (falls noch nie gelaufen) in den nächsten 5 Minuten gestartet" \
        || warn "Game Hub: Import ließ sich nicht anfordern – von Hand: ghostnode gamehub import"
}
gh_last() {   # gh_last NAME → "Uhrzeit rc" des letzten Cron-Laufs (leer = noch nie)
    local st="$GH_STATE/cron-$1.status" t rc
    [ -f "$st" ] || return 0
    read -r t rc < "$st" || return 0
    [[ "$t" =~ ^[0-9]+$ && "$rc" =~ ^[0-9]+$ ]] || return 0
    printf '%s %s' "$t" "$rc"
}
gh_status() {
    step "Game Hub"
    gh_cli status || return 1
    local n t rc l
    if [ -f "$GH_CRON_FILE" ]; then ok "Zeitplan: $GH_CRON_FILE"; else gh_enabled && warn "Zeitplan fehlt – ghostnode gamehub an" || ok "Zeitplan: abgewählt (ghostnode gamehub an)"; fi
    for n in gamehub-news gamehub-import; do
        l=$(gh_last "$n"); [ -n "$l" ] || { ok "$n – noch nicht gelaufen"; continue; }
        read -r t rc <<<"$l"
        [ "$rc" = 0 ] && ok "$n – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') ✔" || warn "$n – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') mit Fehler $rc (Protokoll: ghostnode crons / $GH_LOG)"
    done
}
gh_check() {   # für „ghostnode check“ (nur lesen, kein Netz)
    gh_have_tool && gh_enabled || return 0
    local l t rc
    [ -f "$GH_CRON_FILE" ] && ok "Game Hub: Zeitplan eingerichtet" || warn "Game Hub: Zeitplan fehlt – ghostnode gamehub an"
    l=$(gh_last gamehub-news)
    if [ -n "$l" ]; then
        read -r t rc <<<"$l"
        if [ "$rc" != 0 ]; then warn "Game Hub: letzter News-Abruf mit Fehler $rc ($(date -d "@$t" '+%d.%m. %H:%M')) – ghostnode gamehub status"
        elif [ $(( $(date +%s) - t )) -gt 172800 ]; then warn "Game Hub: News seit über 2 Tagen nicht abgerufen"
        else ok "Game Hub: News aktuell ($(date -d "@$t" '+%d.%m. %H:%M'))"; fi
    fi
}
cmd_gamehub() {   # ghostnode gamehub [status|import [--limit=N] [--force]|news|an|aus]
    local pos=() opts=() a
    for a in "${ARGS[@]}"; do
        case "$a" in
            --limit=*) [[ "$a" =~ ^--limit=[0-9]{1,6}$ ]] || die "Ungültig: $a (--limit=ZAHL, höchstens 6 Stellen)"; opts+=("$a") ;;
            --force) opts+=("$a") ;;
            -*) die "Unbekannte Option: $a (Aufruf: ghostnode gamehub [status|import [--limit=N] [--force]|news|an|aus])" ;;
            *) pos+=("$a") ;;
        esac
    done
    case "${pos[0]:-status}" in
        status) gh_status ;;
        import) [ ${#opts[@]} -eq 0 ] || [ "${pos[0]}" = import ] || die "Optionen gelten nur für import."
            step "Game Hub: Import"; gh_cli import "${opts[@]}" || die "Import nicht (vollständig) gelungen – Einzelheiten oben, später erneut: ghostnode gamehub import" ;;
        news) [ ${#opts[@]} -eq 0 ] || die "news hat keine Optionen."
            step "Game Hub: News und Gratis-Spiele"; gh_cli news || warn "Nicht alle Quellen haben geantwortet (Einzelheiten oben) – der Zeitplan versucht es stündlich erneut." ;;
        an|on) rm -f "$GH_OFF"; gh_auto ;;
        aus|off) install -d -m 0750 "$CONF_DIR"; : > "$GH_OFF"; chmod 644 "$GH_OFF"; gh_cron_off; ok "Game Hub: Zeitplan entfernt (Daten bleiben; „ghostnode update“ richtet ihn nicht wieder ein – wieder an: ghostnode gamehub an)" ;;
        *) die "Aufruf: ghostnode gamehub [status|import [--limit=N] [--force]|news|an|aus]" ;;
    esac
}
# <<< gn-gamehub
