#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034   # Variablen werden von eval-geladenen Funktionen gelesen
# Tests für 🎬 GhostMovie auf dem Root-Server (Block „gn-movie“, Modul 73) – nur Attrappen in einem Wegwerf-Ordner: kein echtes runuser/php, nichts unter /etc oder /var, nie ein echter Schlüssel:
#  1. Befehle: status, test, aufraeumen, an, aus, falsche Aufrufe → die richtigen PHP-Aufrufe als Web-Benutzer
#  2. Zugang: Eingabe nur über --stdin/Terminal, Format geprüft, Datei 0640 root:Web-Benutzer, atomar, Schlüssel nie in Ausgabe/Prozessliste/Protokoll/Aufrufen, entfernen
#  3. Zeitplan (Cron-Datei), install/update (mv_auto: nie Abbruch, ohne Zugang nur Hinweis), ghostnode check
#  4. Einbindung: Hilfe, Vervollständigung, Verteilung, Sperre, UI-Katalog, ROOTSERVER.md, Datenquellen-Doku
# Aufruf: bash tools/tests/movie_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/73-movie.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 73)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 73"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 73 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; WEB_DIR=$T/web; APP_USER=gnweb; ARGS=()
mkdir -p "$WEB_DIR/tools" "$T/cron.d" "$T/logrotate.d" "$T/state"
MV_ENV_FILE=$CONF_DIR/tmdb.env; MV_CRON_FILE=$T/cron.d/ghostnode-movie; MV_LOGROTATE=$T/logrotate.d/ghostnode-movie; MV_LOG=$T/log/ghostnode-movie.log; MV_STATE=$T/state
MV_PHP=$T/fakephp
eval "$(root_block movie)"
declare -F mv_cli mv_cron_write mv_cron_off mv_auto mv_status mv_check cmd_movie mv_last mv_enabled mv_zugang >/dev/null; t $(( $? == 0 )) "gn-movie-Block gefunden (Funktionen vorhanden)"
( unset MV_ENV_FILE MV_CRON_FILE MV_LOG MV_OFF MV_PHP MV_STATE MV_LOGROTATE; CONF_DIR=/etc/ghostnode; eval "$(root_block movie)"
  [ "$MV_ENV_FILE" = /etc/ghostnode/tmdb.env ] && [ "$MV_CRON_FILE" = /etc/cron.d/ghostnode-movie ] && [ "$MV_LOG" = /var/log/ghostnode-movie.log ] && [ "$MV_OFF" = /etc/ghostnode/movie.off ] && [ "$MV_PHP" = /usr/bin/php ] && [ "$MV_STATE" = /var/lib/ghostnode ] ); t $(( $? == 0 )) "Vorgabewerte (tmdb.env unter /etc/ghostnode, Zeitplan unter /etc/cron.d)"
MV_OFF=$CONF_DIR/movie.off

# Attrappen: runuser (nur -u BENUTZER -- BEFEHL…) und ein „php“, das seine Aufrufe protokolliert
CALLS=$T/calls.log; : > "$CALLS"
cat > "$MV_PHP" <<FEOF
#!/bin/sh
echo "php \$*" >> "$CALLS"
exec >> "$CALLS.out" 2>&1
case "\$2" in
  status) echo "Schlüssel vorhanden: nein"; echo "Zwischenspeicher: 0 Einträge" ;;
  check) [ -n "\${FAKE_CHECK_FAIL:-}" ] && { echo "TMDB-Schlüssel: ungültig (HTTP 401)"; exit 1; }; echo "TMDB-Schlüssel: gültig" ;;
  purge) [ -n "\${FAKE_PURGE_FAIL:-}" ] && exit 1; echo "Bereinigt: 0 Einträge" ;;
esac
exit 0
FEOF
chmod +x "$MV_PHP"
runuser() { { [ "$1" = -u ] && [ "$3" = -- ]; } || { echo "runuser: falscher Aufruf: $*" >> "$OUT"; return 9; }; echo "runuser $2" >> "$CALLS"; shift 3; "$@"; }
printf '<?php // Attrappe\n' > "$WEB_DIR/tools/movie-sync.php"
TOOL="$WEB_DIR/tools/movie-sync.php"
last() { tail -n 1 "$CALLS"; }
count() { grep -c "$1" "$CALLS" || true; }
# ein Schlüssel nur für diesen Test (nie ein echter)
TOK="eyJhbGciOiJIUzI1NiJ9.GNTESTTOKEN$(printf 'x%.0s' $(seq 1 45)).sig-_ATTRAPPE"

# ---- 1. Befehle
: > "$OUT"; : > "$CALLS"; ARGS=(); cmd_movie
t $(( $? == 0 )) "ohne Unterbefehl = status"; grep -q "^php $TOOL status\$" "$CALLS" && grep -q '^runuser gnweb$' "$CALLS"; t $(( $? == 0 )) "status: PHP-Skript als Web-Benutzer (nicht als root)"
grep -q 'STEP GhostMovie' "$OUT" && grep -q 'OK Zeitplan fehlt\|WARN Zeitplan fehlt' "$OUT"; t $(( $? == 0 )) "status: meldet fehlenden Zeitplan"
: > "$CALLS"; : > "$OUT"; ARGS=(test); cmd_movie; t $(( $? == 0 )) "test läuft"; [ "$(last)" = "php $TOOL check" ]; t $(( $? == 0 )) "test: PHP-Aufruf check"
: > "$OUT"; ( export FAKE_CHECK_FAIL=1; ARGS=(test); cmd_movie ) 2>/dev/null; grep -q '^DIE Schlüssel nicht gültig' "$OUT"; t $(( $? == 0 )) "test mit ungültigem Schlüssel: Meldung"
: > "$CALLS"; : > "$OUT"; ARGS=(aufraeumen); cmd_movie; [ "$(last)" = "php $TOOL purge" ] && grep -q '^STEP GhostMovie: Zwischenspeicher bereinigen' "$OUT"; t $(( $? == 0 )) "aufraeumen: PHP-Aufruf purge"
: > "$OUT"; ( export FAKE_PURGE_FAIL=1; ARGS=(aufraeumen); cmd_movie ) 2>/dev/null; grep -q '^DIE Bereinigung nicht gelungen' "$OUT"; t $(( $? == 0 )) "aufraeumen mit Fehler: Meldung"
: > "$OUT"; ARGS=(quatsch); ( cmd_movie ) 2>/dev/null; grep -q '^DIE Aufruf: ghostnode movie' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl: Aufruf-Hinweis"
mv "$TOOL" "$TOOL.weg"; : > "$OUT"; ARGS=(test); ( cmd_movie ) 2>/dev/null; grep -q '^WARN GhostMovie: .*fehlt' "$OUT"; t $(( $? == 0 )) "Werkzeug fehlt: klare Meldung statt Absturz"; mv "$TOOL.weg" "$TOOL"

# ---- 2. Zugang
rm -f "$MV_ENV_FILE"; : > "$CALLS"; : > "$OUT"; ARGS=(zugang --stdin)
printf '%s\n' "$TOK" | cmd_movie; t $(( $? == 0 )) "zugang --stdin läuft"
[ -f "$MV_ENV_FILE" ] && [ "$(stat -c %a "$MV_ENV_FILE")" = 640 ]; t $(( $? == 0 )) "Datei tmdb.env mit Rechten 0640"
[ "$(cat "$MV_ENV_FILE")" = "TMDB_READ_TOKEN='$TOK'" ]; t $(( $? == 0 )) "Inhalt: genau eine Zeile TMDB_READ_TOKEN='…'"
[ "$(ls -A "$CONF_DIR" | grep -c '^\.tmdb\.')" = 0 ]; t $(( $? == 0 )) "keine Temp-Reste (atomar abgelegt)"
! grep -q "$TOK" "$OUT" && ! grep -q "$TOK" "$CALLS" && { [ ! -f "$CALLS.out" ] || ! grep -q "$TOK" "$CALLS.out"; }; t $(( $? == 0 )) "Schlüssel steht nicht in der Ausgabe und in keinem Aufruf (argv)"
grep -q '^OK Gespeichert' "$OUT" && grep -q "^php $TOOL check\$" "$CALLS"; t $(( $? == 0 )) "danach automatische Prüfung (nur „gültig“/„ungültig“)"
: > "$OUT"; ARGS=(zugang --stdin); printf '%s\n' "$TOK" | ( FAKE_CHECK_FAIL=1 cmd_movie ); grep -q '^WARN Der Schlüssel wurde gespeichert, aber die Prüfung' "$OUT"; t $(( $? == 0 )) "gespeichert, Prüfung fehlgeschlagen: Warnung, kein Abbruch"
# ungültige Eingaben ändern nichts
cp "$MV_ENV_FILE" "$T/env.keep"
for bad in 'kurz' '' "$TOK'; id; '" 'a b c' "$(printf 'x%.0s' $(seq 1 39))" "$(printf 'x%.0s' $(seq 1 2001))" 'abc$(id)abcabcabcabcabcabcabcabcabcabcabcabcabc' '"quote"abcabcabcabcabcabcabcabcabcabcabcabcabcabc'; do
    : > "$OUT"; ARGS=(zugang --stdin); printf '%s\n' "$bad" | ( cmd_movie ) 2>/dev/null; rc=$?
    cmp -s "$T/env.keep" "$MV_ENV_FILE" && [ $rc -ne 0 ] && grep -q '^DIE Das sieht nicht wie ein' "$OUT" && ! grep -qF -- "$bad" <(grep -v '^DIE' "$OUT") ; t $(( $? == 0 )) "ungültiger Schlüssel abgelehnt, Datei unverändert (${#bad} Zeichen)"
done
: > "$OUT"; ARGS=(zugang "$TOK"); ( cmd_movie ) 2>/dev/null; grep -q '^DIE Der Schlüssel wird nie als Argument' "$OUT" && ! grep -qF "$TOK" "$OUT"; t $(( $? == 0 )) "Schlüssel als Argument abgelehnt (und nicht wiederholt)"
: > "$OUT"; ARGS=(zugang --stdin extra); ( cmd_movie ) 2>/dev/null; grep -q '^DIE Aufruf' "$OUT"; t $(( $? == 0 )) "überzählige Argumente abgelehnt"
: > "$OUT"; ARGS=(zugang); ( cmd_movie < /dev/null ) 2>/dev/null; grep -q '^DIE Bitte direkt im Terminal' "$OUT"; t $(( $? == 0 )) "ohne Terminal und ohne --stdin: keine stille Eingabe"
printf '  %s \r\n' "$TOK" | ( ARGS=(zugang --stdin); cmd_movie ) >/dev/null 2>&1; [ "$(cat "$MV_ENV_FILE")" = "TMDB_READ_TOKEN='$TOK'" ]; t $(( $? == 0 )) "Leerzeichen/CR um den Schlüssel werden entfernt"
# Prozessliste: der Befehl liest per read (eingebaut) – nie eine Datei/ein Argument mit dem Schlüssel
! grep -nE 'printf .*(\$tok|\$TOK)|echo .*\$tok|ps |/proc/' "$MOD" | grep -v '^[0-9]*:#' | grep -q 'echo'; t $(( $? == 0 )) "Quelltext: der Schlüssel wird nirgends per echo ausgegeben"
grep -q "read -r -s -p" "$MOD" && grep -q 'IFS= read -r tok' "$MOD"; t $(( $? == 0 )) "Eingabe per read -s (unsichtbar) bzw. --stdin"
grep -q 'chown root:"\$APP_USER"' "$MOD" && grep -q 'chmod 640' "$MOD" && grep -q 'umask 077' "$MOD" && grep -q 'mv -f "\$tmp" "\$MV_ENV_FILE"' "$MOD"; t $(( $? == 0 )) "Quelltext: atomar (Temp + mv), 0640, root:Web-Benutzer, umask 077"
# entfernen
: > "$OUT"; ARGS=(zugang entfernen); cmd_movie; [ ! -e "$MV_ENV_FILE" ] && grep -q '^OK GhostMovie: Zugang entfernt' "$OUT"; t $(( $? == 0 )) "zugang entfernen löscht die Datei"
: > "$OUT"; cmd_movie; [ ! -e "$MV_ENV_FILE" ]; t $(( $? == 0 )) "zugang entfernen ohne Datei: kein Fehler"

# ---- 3. Zeitplan
rm -f "$MV_CRON_FILE"; mv_cron_write; t $(( $? == 0 )) "mv_cron_write läuft"
[ -f "$MV_CRON_FILE" ] && [ "$(stat -c %a "$MV_CRON_FILE")" = 644 ] && [ ! -e "$MV_CRON_FILE.tmp" ]; t $(( $? == 0 )) "Zeitplan: Datei 0644, keine Reste (atomar)"
grep -q '^SHELL=/bin/sh$' "$MV_CRON_FILE" && grep -q '^PATH=/usr/local/sbin' "$MV_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: SHELL und PATH gesetzt"
grep -q "^10 5 \* \* \* root ghostnode-run movie-purge runuser -u gnweb -- $MV_PHP $TOOL purge\$" "$MV_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: täglich 05:10 Bereinigung als Web-Benutzer"
[ "$(grep -vc '^#\|^SHELL\|^PATH' "$MV_CRON_FILE")" = 4 ]; t $(( $? == 0 )) "Zeitplan: vier Aufgaben (Bereinigung, Kalender schnell, Kalender Fenster, Anfrage aus der Admin-Karte)"
grep -q "^\*/5 \* \* \* \* root ghostnode-run movie-anfrage runuser -u gnweb -- $MV_PHP $TOOL anfrage\$" "$MV_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: alle 5 Minuten „anfrage“ (Wunsch aus der Admin-Karte) als Web-Benutzer"
grep -q "^37 \* \* \* \* root ghostnode-run movie-cal-schnell runuser -u gnweb -- $MV_PHP $TOOL kalender schnell\$" "$MV_CRON_FILE" && grep -q "^20 4 \* \* \* root ghostnode-run movie-cal-fenster runuser -u gnweb -- $MV_PHP $TOOL kalender fenster\$" "$MV_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: Kalender stündlich :37 (schnell) und täglich 04:20 (Fenster) als Web-Benutzer"
! grep -v '^#' "$MV_CRON_FILE" | grep -Ei 'runuser -u root|tmdb|token' >/dev/null; t $(( $? == 0 )) "Zeitplan: nie als root, nie mit Schlüssel"
grep -q "^$MV_LOG {" "$MV_LOGROTATE" && grep -q 'weekly' "$MV_LOGROTATE" && grep -q 'rotate 8' "$MV_LOGROTATE"; t $(( $? == 0 )) "Protokoll wird wöchentlich rotiert"
cp "$MV_CRON_FILE" "$T/cron.1"; mv_cron_write; cmp -s "$T/cron.1" "$MV_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: zweimal schreiben = gleiche Datei (idempotent)"
for bad in 'Root' 'a b' 'x;id' '' 'a$(id)' '../x'; do : > "$OUT"; cp "$MV_CRON_FILE" "$T/cron.2"; ( APP_USER=$bad; mv_cron_write ) 2>/dev/null; rc=$?; cmp -s "$T/cron.2" "$MV_CRON_FILE" && [ $rc -ne 0 ]; t $(( $? == 0 )) "Zeitplan: Benutzer „$bad“ abgelehnt"; done
( WEB_DIR='/web dir/x'; mv_cron_write ) 2>/dev/null; rc=$?; cmp -s "$T/cron.2" "$MV_CRON_FILE" && [ $rc -ne 0 ]; t $(( $? == 0 )) "Zeitplan: Pfad mit Leerzeichen abgelehnt"
( WEB_DIR='/web/$(id)'; mv_cron_write ) 2>/dev/null; rc=$?; cmp -s "$T/cron.2" "$MV_CRON_FILE" && [ $rc -ne 0 ]; t $(( $? == 0 )) "Zeitplan: Pfad mit Shell-Zeichen abgelehnt"
: > "$OUT"; ARGS=(aus); cmd_movie; [ ! -e "$MV_CRON_FILE" ] && [ ! -e "$MV_LOGROTATE" ] && [ -e "$MV_OFF" ]; t $(( $? == 0 )) "aus: Zeitplan weg, Marker gesetzt"
grep -q '^OK GhostMovie: Zeitplan entfernt' "$OUT"; t $(( $? == 0 )) "aus: Meldung nennt „wieder an“"
: > "$CALLS"; : > "$OUT"; mv_auto; [ ! -e "$MV_CRON_FILE" ] && grep -q '^OK GhostMovie: abgewählt' "$OUT" && [ ! -s "$CALLS" ]; t $(( $? == 0 )) "update nach „aus“: bleibt aus (kein Zeitplan, kein PHP-Aufruf)"
: > "$OUT"; ARGS=(an); cmd_movie; [ -f "$MV_CRON_FILE" ] && [ ! -e "$MV_OFF" ]; t $(( $? == 0 )) "an: Marker weg, Zeitplan wieder da"
# install/update (mv_auto)
rm -f "$MV_CRON_FILE" "$MV_ENV_FILE"; : > "$CALLS"; : > "$OUT"; mv_auto; rc=$?; t $(( rc == 0 )) "mv_auto läuft ohne Abbruch"
[ -f "$MV_CRON_FILE" ] && grep -q '^STEP GhostMovie' "$OUT" && grep -q '^OK GhostMovie: Zeitplan eingerichtet' "$OUT"; t $(( $? == 0 )) "mv_auto: Zeitplan eingerichtet"
grep -q '^WARN GhostMovie: Zugang fehlt' "$OUT" && grep -q 'ghostnode movie zugang' "$OUT"; t $(( $? == 0 )) "mv_auto ohne Schlüssel: nur ein Hinweis, nie ein Abbruch"
[ ! -s "$CALLS" ]; t $(( $? == 0 )) "mv_auto ruft PHP nicht auf (kein Netz bei update)"
printf "TMDB_READ_TOKEN='%s'\n" "$TOK" > "$MV_ENV_FILE"; : > "$OUT"; mv_auto; ! grep -q '^WARN' "$OUT"; t $(( $? == 0 )) "mv_auto mit Schlüssel: keine Warnung"
mv "$TOOL" "$TOOL.weg"; rm -f "$MV_CRON_FILE"; : > "$OUT"; mv_auto; rc=$?; t $(( rc == 0 )) "mv_auto ohne Werkzeug: kein Abbruch"; [ ! -e "$MV_CRON_FILE" ] && grep -q '^WARN GhostMovie: tools/movie-sync.php fehlt' "$OUT"; t $(( $? == 0 )) "mv_auto ohne Werkzeug: Warnung"; mv "$TOOL.weg" "$TOOL"
# ghostnode check
rm -f "$MV_CRON_FILE" "$MV_ENV_FILE"; : > "$OUT"; mv_check; grep -q '^WARN GhostMovie: Zeitplan fehlt' "$OUT" && grep -q '^WARN GhostMovie: TMDB-Zugang fehlt' "$OUT"; t $(( $? == 0 )) "check: fehlender Zeitplan/Zugang → Warnungen"
mv_cron_write; printf "TMDB_READ_TOKEN='%s'\n" "$TOK" > "$MV_ENV_FILE"; : > "$OUT"; mv_check; grep -q '^OK GhostMovie: Zeitplan eingerichtet' "$OUT" && grep -q '^OK GhostMovie: TMDB-Zugang eingetragen' "$OUT" && ! grep -q '^WARN' "$OUT"; t $(( $? == 0 )) "check: alles da → in Ordnung"
! grep -qF "$TOK" "$OUT"; t $(( $? == 0 )) "check gibt den Schlüssel nie aus"
touch "$MV_OFF"; : > "$OUT"; mv_check; [ ! -s "$OUT" ]; t $(( $? == 0 )) "check: abgewählt → keine Ausgabe"; rm -f "$MV_OFF"
: > "$OUT"; ARGS=(); echo "$(date +%s) 0" > "$T/state/cron-movie-purge.status"; cmd_movie; grep -q '^OK movie-purge – zuletzt' "$OUT"; t $(( $? == 0 )) "status: letzter Lauf aus der Statusdatei"
echo "$(date +%s) 3" > "$T/state/cron-movie-purge.status"; : > "$OUT"; cmd_movie; grep -q '^WARN movie-purge – zuletzt .* mit Fehler 3' "$OUT"; t $(( $? == 0 )) "status: Fehlerlauf wird gemeldet"
echo "kaputt" > "$T/state/cron-movie-purge.status"; : > "$OUT"; cmd_movie; grep -q '^OK movie-purge – noch nicht gelaufen' "$OUT"; t $(( $? == 0 )) "status: kaputte Statusdatei wird ignoriert"

# ---- 4. Einbindung
E="$REPO/server/ghostnode-root.sh"
grep -q '^gn_modul_ok 73-movie.sh && \. "\$GN_MOD_DIR/73-movie.sh"   # gn-movie' "$E"; t $(( $? == 0 )) "Modul 73 wird geladen"
[ "$(grep -c '^        want web && \[ "\$RUN_MODE" = systemd \] && { mv_auto || true; }' "$E")" = 2 ]; t $(( $? == 0 )) "install UND update rufen mv_auto (bricht nie ab)"
grep -q '^  movie \[status|zugang \[--stdin\]|zugang entfernen|test|aufraeumen|an|aus\]' "$E"; t $(( $? == 0 )) "Hilfe nennt movie"
grep -q ' nextcloud movie darkroom ' "$E" && grep -q '\[ "\$prev" = movie \] && \[ "\$COMP_CWORD" -eq 2 \]' "$E" && grep -q 'compgen -W "status zugang test aufraeumen an aus"' "$E" && grep -q 'compgen -W "--stdin entfernen"' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung kennt movie, die Unterbefehle und --stdin"
grep -q 'case "\$CMD" in movie|film) continue ;; esac' "$E"; t $(( $? == 0 )) "Optionen (--stdin) werden durchgereicht"
grep -q '^    movie|film) \[ -f "\$CONF" \] || die "Noch nicht eingerichtet' "$E" && grep -q 'want web || die "Die Webseite läuft nicht auf diesem Server' <(grep '^    movie|film)' "$E") && grep -q 'cmd_movie ;;' "$E"; t $(( $? == 0 )) "Verteilung: nur mit Webseite, nur nach install"
grep -q 'movie|film) case "\$sub" in .*status|test' "$REPO/server/lib/30-sperre.sh"; t $(( $? == 0 )) "Sperre: status/test ohne globale Sperre, zugang/aufraeumen/an/aus sperren"
grep -q 'want web && mv_check' "$REPO/server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check ruft mv_check"
for id in movie-status movie-test movie-aufraeumen; do grep -q "^C('$id', 'module'" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: $id"; done
grep -q "^C('movie-zugang'.*geheim=True" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: Zugang nur verdeckt im Terminal (geheim)"
grep -q "^C('movie-status'.*nur_lesen=True" "$REPO/server/module/54-uikatalog.sh" && ! grep -qE "^C\('movie-[a-z]+'.*movie (an|aus)" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: Status nur lesen, kein an/aus aus der Zentrale"
grep -q 'ghostnode movie' "$REPO/server/ROOTSERVER.md" && grep -q 'ghostnode-movie' "$REPO/server/ROOTSERVER.md" && grep -q 'tmdb.env' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md beschreibt GhostMovie"
grep -q 'api.themoviedb.org' "$REPO/docs/third-party.md" && grep -q '150 Tage' "$REPO/docs/third-party.md" && grep -q 'TMDB-Logo' "$REPO/docs/third-party.md"; t $(( $? == 0 )) "docs/third-party.md nennt TMDB (Quelle, 150 Tage, Logo offen)"
grep -q 'GhostMovie' "$REPO/datenschutz.php" && grep -q 'nie an TMDB' "$REPO/datenschutz.php"; t $(( $? == 0 )) "Datenschutzerklärung: Zeile für GhostMovie"
# Hilfe über den echten Einstieg (auf einer Kopie): läuft und nennt movie
C="$T/repo"; mkdir -p "$C/server"; cp -r "$REPO/server/." "$C/server/"; chmod -R go-w "$C/server"
out=$(bash "$C/server/ghostnode-root.sh" help 2>&1); echo "$out" | grep -q 'movie \[status'; t $(( $? == 0 )) "ghostnode help zeigt movie"

echo "movie_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
