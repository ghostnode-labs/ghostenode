# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-movie: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-movie (🎬 GhostMovie: TMDB-Zugang, Zustand, Zwischenspeicher-Pflege – Tests: tools/tests/movie_root_test.sh, tools/tests/movie_test.php)
# Eigene Umsetzung (Besitzerin 2026-12-18, Plan docs/ghostmovie-plan.md §3). Gelesen, nichts übernommen: TMDB API Reference (Authentication, Read Access Token als
# Bearer), cron(8)/crontab(5) für /etc/cron.d. Die Abrufe selbst macht PHP (inc/modules/ghostmovie_tmdb.php, tools/movie-sync.php): nur serverseitig, mit SSRF-Schutz,
# Größen-/Zeitgrenzen und Pause bei 429 – die Besucher kontaktieren nie TMDB.
#   Befehl  ghostnode movie [status|zugang [--stdin]|zugang entfernen|test|aufraeumen|an|aus]
#     status       Schlüssel vorhanden (ja/nein, nie der Wert), Zwischenspeicher, Abrufe der letzten 24 Stunden, Zeitplan
#     zugang       TMDB-Schlüssel (API Read Access Token) eintragen: Eingabe unsichtbar (read -rs), nie in der Prozessliste/Protokoll; Format wird geprüft; atomar nach
#                  /etc/ghostnode/tmdb.env (0640, root:Web-Benutzer). --stdin = eine Zeile von der Standardeingabe (Tests/Automatisierung, ebenfalls nie als Argument).
#                  „zugang entfernen“ löscht die Datei. Der Schlüssel erscheint nie auf dem Bildschirm; danach wird er automatisch geprüft (nur „gültig“/„ungültig“).
#     test         Schlüssel prüfen (GET /authentication), gibt nur „gültig“ oder „ungültig (HTTP …)“ aus
#     aufraeumen   Zwischenspeicher bereinigen (älter als 150 Tage, alte Suchanfragen)
#     an|aus       Zeitplan einrichten bzw. entfernen („aus“ bleibt bei „ghostnode update“ aus)
#   Cron    /etc/cron.d/ghostnode-movie: täglich 05:10 Bereinigung, stündlich :37 Kalender „schnell“, täglich 04:20 Kalender „fenster“, alle 5 Minuten „anfrage“ (Wunsch aus der Admin-Karte; Web-Benutzer, nie root). Katalog-Läufe kommen mit P1b dazu.
MV_ENV_FILE=${MV_ENV_FILE:-$CONF_DIR/tmdb.env}
MV_CRON_FILE=${MV_CRON_FILE:-/etc/cron.d/ghostnode-movie}
MV_LOG=${MV_LOG:-/var/log/ghostnode-movie.log}
MV_LOGROTATE=${MV_LOGROTATE:-/etc/logrotate.d/ghostnode-movie}
MV_OFF=${MV_OFF:-$CONF_DIR/movie.off}
MV_PHP=${MV_PHP:-/usr/bin/php}
MV_STATE=${MV_STATE:-/var/lib/ghostnode}
MV_TOKEN_RE='^[A-Za-z0-9._-]{40,2000}$'

mv_tool() { printf '%s' "${WEB_DIR:?}/tools/movie-sync.php"; }
mv_enabled() { [ ! -e "$MV_OFF" ]; }
mv_have_tool() { [ -f "$(mv_tool)" ]; }
mv_cli() {   # mv_cli ARGS… → tools/movie-sync.php als Web-Benutzer (Daten und Datenbank gehören ihm; root schreibt nie in data/)
    mv_have_tool || { warn "GhostMovie: $(mv_tool) fehlt – erst „ghostnode update“."; return 1; }
    ( cd "$WEB_DIR" && runuser -u "${APP_USER:?}" -- "$MV_PHP" "$(mv_tool)" "$@" )
}
mv_cron_write() {   # Zeitplan (atomar); Benutzer und Pfade nur aus der Server-Einstellung, nie aus Eingaben
    local tool; tool=$(mv_tool)
    [[ "$APP_USER" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] && [[ "$tool" =~ ^/[A-Za-z0-9._/-]+$ ]] || { warn "GhostMovie: Benutzer/Pfad für den Zeitplan ungültig – nichts geschrieben."; return 1; }
    {
        echo "# GhostNode – GhostMovie: Zwischenspeicher täglich bereinigen (TMDB-Daten höchstens 150 Tage)"
        echo "# erzeugt von ghostnode-root.sh (ghostnode movie an) – „ghostnode movie aus“ entfernt es"
        echo "SHELL=/bin/sh"
        echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
        echo "10 5 * * * root ghostnode-run movie-purge runuser -u $APP_USER -- $MV_PHP $tool purge"
        echo "37 * * * * root ghostnode-run movie-cal-schnell runuser -u $APP_USER -- $MV_PHP $tool kalender schnell"
        echo "20 4 * * * root ghostnode-run movie-cal-fenster runuser -u $APP_USER -- $MV_PHP $tool kalender fenster"
        echo "*/5 * * * * root ghostnode-run movie-anfrage runuser -u $APP_USER -- $MV_PHP $tool anfrage"
    } > "$MV_CRON_FILE.tmp" && chmod 644 "$MV_CRON_FILE.tmp" && mv -f "$MV_CRON_FILE.tmp" "$MV_CRON_FILE"
    printf '%s {\n    weekly\n    rotate 8\n    compress\n    missingok\n    notifempty\n}\n' "$MV_LOG" > "$MV_LOGROTATE.tmp" && chmod 644 "$MV_LOGROTATE.tmp" && mv -f "$MV_LOGROTATE.tmp" "$MV_LOGROTATE"
}
mv_cron_off() { rm -f "$MV_CRON_FILE" "$MV_LOGROTATE"; }
mv_auto() {   # aus „install“ und „update“: Zeitplan einrichten; ohne Schlüssel nur ein Hinweis (nie ein Abbruch)
    step "GhostMovie (Filme, Serien, Anime)"
    mv_have_tool || { warn "GhostMovie: tools/movie-sync.php fehlt im Webseiten-Ordner – Zeitplan nicht eingerichtet."; return 0; }
    if ! mv_enabled; then mv_cron_off; ok "GhostMovie: abgewählt (wieder an: ghostnode movie an)"; return 0; fi
    mv_cron_write || return 0
    ok "GhostMovie: Zeitplan eingerichtet ($MV_CRON_FILE)"
    [ -f "$MV_ENV_FILE" ] || warn "GhostMovie: Zugang fehlt – ohne TMDB-Schlüssel zeigt die Seite „Datenquelle nicht eingerichtet“. Eintragen: ghostnode movie zugang"
}
mv_zugang() {   # ghostnode movie zugang [--stdin] – Schlüssel unsichtbar einlesen und atomar ablegen (nie argv, nie Ausgabe)
    local tok="" tmp
    if [ "${ARGS[1]:-}" = entfernen ]; then
        rm -f "$MV_ENV_FILE"; ok "GhostMovie: Zugang entfernt ($MV_ENV_FILE gelöscht) – die Seite zeigt wieder „Datenquelle nicht eingerichtet“."; return 0
    fi
    if [ "${ARGS[1]:-}" = --stdin ]; then
        [ "${#ARGS[@]}" -le 2 ] || { die "Aufruf: ghostnode movie zugang [--stdin|entfernen]"; return 1; }
        IFS= read -r tok || true
    elif [ -n "${ARGS[1]:-}" ]; then
        { die "Der Schlüssel wird nie als Argument übergeben. Aufruf: ghostnode movie zugang [--stdin|entfernen]"; return 1; }
    else
        [ -t 0 ] || { die "Bitte direkt im Terminal ausführen (Eingabe nötig) – oder: ghostnode movie zugang --stdin."; return 1; }
        echo "TMDB: API Read Access Token (themoviedb.org → Einstellungen → API; NICHT der kurze „API Key“)."
        read -r -s -p "  Read Access Token (Eingabe unsichtbar): " tok; echo
    fi
    tok=$(printf '%s' "$tok" | tr -d '[:space:]')
    if ! [[ "$tok" =~ $MV_TOKEN_RE ]]; then
        tok=""; die "Das sieht nicht wie ein „API Read Access Token“ aus (40–2000 Zeichen aus A–Z a–z 0–9 . _ -) – nichts gespeichert."; return 1
    fi
    install -d -m 0750 "$CONF_DIR"
    tmp=$(umask 077; mktemp "$CONF_DIR/.tmdb.XXXXXX") || { tok=""; die "Konnte keine Temp-Datei in $CONF_DIR anlegen."; return 1; }
    if ! { printf "TMDB_READ_TOKEN='%s'\n" "$tok" > "$tmp"; }; then rm -f "$tmp"; tok=""; die "Schreiben fehlgeschlagen – nichts gespeichert."; return 1; fi
    tok=""
    chmod 640 "$tmp" && { chown root:"$APP_USER" "$tmp" 2>/dev/null || true; } && mv -f "$tmp" "$MV_ENV_FILE" || { rm -f "$tmp"; die "Ablegen fehlgeschlagen – nichts gespeichert."; return 1; }
    ok "Gespeichert: $MV_ENV_FILE (0640, root:$APP_USER) – der Schlüssel wird nirgends angezeigt."
    if mv_have_tool; then mv_cli check || warn "Der Schlüssel wurde gespeichert, aber die Prüfung war nicht erfolgreich (Einzelheiten oben) – später: ghostnode movie test"; fi
}
mv_last() {   # mv_last NAME → "Uhrzeit rc" des letzten Cron-Laufs (leer = noch nie)
    local st="$MV_STATE/cron-$1.status" t rc
    [ -f "$st" ] || return 0
    read -r t rc < "$st" || return 0
    [[ "$t" =~ ^[0-9]+$ && "$rc" =~ ^[0-9]+$ ]] || return 0
    printf '%s %s' "$t" "$rc"
}
mv_status() {
    step "GhostMovie"
    mv_cli status || true
    local l t rc
    if [ -f "$MV_CRON_FILE" ]; then ok "Zeitplan: $MV_CRON_FILE"; else mv_enabled && warn "Zeitplan fehlt – ghostnode movie an" || ok "Zeitplan: abgewählt (ghostnode movie an)"; fi
    local job
    for job in movie-purge movie-cal-schnell movie-cal-fenster movie-anfrage; do
        l=$(mv_last "$job"); [ -n "$l" ] || { ok "$job – noch nicht gelaufen"; continue; }
        read -r t rc <<<"$l"
        [ "$rc" = 0 ] && ok "$job – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') ✔" || warn "$job – zuletzt $(date -d "@$t" '+%d.%m. %H:%M') mit Fehler $rc (Protokoll: ghostnode crons / $MV_LOG)"
    done
    return 0
}
mv_check() {   # für „ghostnode check“ (nur lesen, kein Netz)
    mv_have_tool && mv_enabled || return 0
    [ -f "$MV_CRON_FILE" ] && ok "GhostMovie: Zeitplan eingerichtet" || warn "GhostMovie: Zeitplan fehlt – ghostnode movie an"
    [ -f "$MV_ENV_FILE" ] && ok "GhostMovie: TMDB-Zugang eingetragen" || warn "GhostMovie: TMDB-Zugang fehlt – ghostnode movie zugang"
}
cmd_movie() {   # ghostnode movie [status|zugang [--stdin]|zugang entfernen|test|aufraeumen|an|aus]
    case "${ARGS[0]:-status}" in
        status) mv_status ;;
        zugang|access) mv_zugang ;;
        test|pruefen|prüfen) step "GhostMovie: Schlüssel prüfen"; mv_cli check || die "Schlüssel nicht gültig oder nicht erreichbar – Einzelheiten oben." ;;
        aufraeumen|aufräumen|purge) step "GhostMovie: Zwischenspeicher bereinigen"; mv_cli purge || die "Bereinigung nicht gelungen – Einzelheiten oben." ;;
        an|on) rm -f "$MV_OFF"; mv_auto ;;
        aus|off) install -d -m 0750 "$CONF_DIR"; : > "$MV_OFF"; chmod 644 "$MV_OFF"; mv_cron_off; ok "GhostMovie: Zeitplan entfernt (Daten bleiben; „ghostnode update“ richtet ihn nicht wieder ein – wieder an: ghostnode movie an)" ;;
        *) die "Aufruf: ghostnode movie [status|zugang [--stdin]|zugang entfernen|test|aufraeumen|an|aus]" ;;
    esac
}
# <<< gn-movie
