#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034   # Variablen werden von eval-geladenen Funktionen gelesen
# Tests für den 🎮 Game Hub auf dem Root-Server (Block „gn-gamehub“, Modul 66) – nur Attrappen in einem Wegwerf-Ordner: kein echtes runuser/php, nichts unter /etc oder /var:
#  1. Befehle: status, import (mit --limit/--force), news, an, aus, falsche Aufrufe → die richtigen PHP-Aufrufe als Web-Benutzer
#  2. Zeitplan (Cron-Datei): stündlich News, wöchentlich Import, alle 5 Minuten „pending“, Benutzer/Pfade geprüft, atomar, idempotent, „aus“ bleibt aus
#  3. install/update: gh_auto richtet den Zeitplan ein, fordert beim ersten Mal einen Import an, bricht nie ab (fehlendes Werkzeug, Fehler)
#  4. ghostnode check, Sperre (Import ohne globale Sperre), Einbindung: Hilfe, Vervollständigung, Optionen, Verteilung, UI-Katalog, ROOTSERVER.md, Datenquellen-Doku
# Aufruf: bash tools/tests/gamehub_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/66-gamehub.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh (mit Modul 66)"
bash -n "$MOD"; t $(( $? == 0 )) "bash -n Modul 66"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck -S warning Modul 66 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
CONF_DIR=$T/etc/ghostnode; mkdir -p "$CONF_DIR"; WEB_DIR=$T/web; APP_USER=gnweb; ARGS=()
mkdir -p "$WEB_DIR/tools" "$T/cron.d" "$T/logrotate.d" "$T/state"
GH_CRON_FILE=$T/cron.d/ghostnode-gamehub; GH_LOGROTATE=$T/logrotate.d/ghostnode-gamehub; GH_LOG=$T/log/ghostnode-gamehub.log; GH_STATE=$T/state
GH_PHP=$T/fakephp
eval "$(root_block gamehub)"
declare -F gh_cli gh_cron_write gh_cron_off gh_auto gh_status gh_check cmd_gamehub gh_last gh_enabled >/dev/null; t $(( $? == 0 )) "gn-gamehub-Block gefunden (Funktionen vorhanden)"
# Der Block setzt die Vorgaben nur, wenn die Variable leer ist (${VAR:-…}) → die Test-Werte oben bleiben; Vorgabewerte prüfen:
( unset GH_CRON_FILE GH_LOG GH_OFF GH_PHP GH_STATE GH_LOGROTATE; CONF_DIR=/etc/ghostnode; eval "$(root_block gamehub)"
  [ "$GH_CRON_FILE" = /etc/cron.d/ghostnode-gamehub ] && [ "$GH_LOG" = /var/log/ghostnode-gamehub.log ] && [ "$GH_OFF" = /etc/ghostnode/gamehub.off ] && [ "$GH_PHP" = /usr/bin/php ] && [ "$GH_STATE" = /var/lib/ghostnode ] ); t $(( $? == 0 )) "Vorgaben: /etc/cron.d/ghostnode-gamehub, /etc/ghostnode/gamehub.off, /usr/bin/php"
GH_OFF=$CONF_DIR/gamehub.off

# Attrappen: runuser (nur -u BENUTZER -- BEFEHL…) und ein „php“, das seine Aufrufe protokolliert
CALLS=$T/calls.log; : > "$CALLS"
cat > "$GH_PHP" <<EOF
#!/bin/sh
echo "php \$*" >> "$CALLS"
exec >> "$CALLS.out" 2>&1
case "\$2" in
  status) echo "Spiele: 12 (entfernt markiert: 0), Begriffe: 3"; echo "Letzter Lauf: noch keiner" ;;
  import) [ -n "\${FAKE_IMPORT_FAIL:-}" ] && { echo "Import: partial"; exit 1; }; echo "Import: ok" ;;
  news) [ -n "\${FAKE_NEWS_FAIL:-}" ] && { echo "FEHLER: HTTP 403"; exit 1; }; echo "News: 3 neue Einträge" ;;
  request) [ -n "\${FAKE_REQUEST_FAIL:-}" ] && exit 1; echo "angefordert" ;;
esac
exit 0
EOF
chmod +x "$GH_PHP"
runuser() { { [ "$1" = -u ] && [ "$3" = -- ]; } || { echo "runuser: falscher Aufruf: $*" >> "$OUT"; return 9; }; echo "runuser $2" >> "$CALLS"; shift 3; "$@"; }
printf '<?php // Attrappe\n' > "$WEB_DIR/tools/gamehub-import.php"
TOOL="$WEB_DIR/tools/gamehub-import.php"
last() { tail -n 1 "$CALLS"; }
count() { grep -c "$1" "$CALLS" || true; }

# ---- 1. Befehle
: > "$OUT"; : > "$CALLS"; ARGS=(); cmd_gamehub
t $(( $? == 0 )) "ohne Unterbefehl = status" ; grep -q "^php $TOOL status\$" "$CALLS" && grep -q '^runuser gnweb$' "$CALLS"; t $(( $? == 0 )) "status: PHP-Skript als Web-Benutzer (nicht als root)"
grep -q 'STEP Game Hub' "$OUT" && grep -q 'OK Zeitplan fehlt\|WARN Zeitplan fehlt' "$OUT"; t $(( $? == 0 )) "status: meldet fehlenden Zeitplan"
: > "$CALLS"; ARGS=(import); cmd_gamehub; t $(( $? == 0 )) "import läuft"; [ "$(last)" = "php $TOOL import" ]; t $(( $? == 0 )) "import: ohne Optionen"
: > "$CALLS"; ARGS=(import --limit=500 --force); cmd_gamehub; [ "$(last)" = "php $TOOL import --limit=500 --force" ]; t $(( $? == 0 )) "import --limit=500 --force reicht beides durch"
: > "$OUT"; ARGS=(import --limit=abc); ( cmd_gamehub ) 2>/dev/null; grep -q '^DIE Ungültig: --limit=abc' "$OUT"; t $(( $? == 0 )) "--limit=abc abgelehnt"
: > "$OUT"; ARGS=(import '--limit=1234567'); ( cmd_gamehub ) 2>/dev/null; grep -q '^DIE Ungültig' "$OUT"; t $(( $? == 0 )) "--limit mit mehr als 6 Stellen abgelehnt"
: > "$OUT"; ARGS=(import '--limit=5;id'); ( cmd_gamehub ) 2>/dev/null; grep -q '^DIE' "$OUT"; t $(( $? == 0 )) "Einschleusen über --limit abgelehnt"
: > "$OUT"; ARGS=(import --quatsch); ( cmd_gamehub ) 2>/dev/null; grep -q '^DIE Unbekannte Option' "$OUT"; t $(( $? == 0 )) "unbekannte Option abgelehnt"
: > "$OUT"; ARGS=(news --force); ( cmd_gamehub ) 2>/dev/null; grep -q '^DIE news hat keine Optionen' "$OUT"; t $(( $? == 0 )) "news hat keine Optionen"
: > "$OUT"; ARGS=(quatsch); ( cmd_gamehub ) 2>/dev/null; grep -q '^DIE Aufruf: ghostnode gamehub' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl: Aufruf-Hinweis"
: > "$CALLS"; : > "$OUT"; ARGS=(news); cmd_gamehub; [ "$(last)" = "php $TOOL news" ] && grep -q '^STEP Game Hub: News' "$OUT"; t $(( $? == 0 )) "news: PHP-Aufruf news"
: > "$OUT"; ( export FAKE_NEWS_FAIL=1; ARGS=(news); cmd_gamehub ); t $(( $? == 0 )) "news mit Feed-Fehler: Befehl bricht nicht ab"; grep -q '^WARN Nicht alle Quellen' "$OUT"; t $(( $? == 0 )) "news mit Feed-Fehler: Hinweis"
: > "$OUT"; ( export FAKE_IMPORT_FAIL=1; ARGS=(import); cmd_gamehub ) 2>/dev/null; grep -q '^DIE Import nicht (vollständig) gelungen' "$OUT"; t $(( $? == 0 )) "import mit Fehler: Meldung"
mv "$TOOL" "$TOOL.weg"; : > "$OUT"; ARGS=(import); ( cmd_gamehub ) 2>/dev/null; grep -q '^WARN Game Hub: .*fehlt' "$OUT"; t $(( $? == 0 )) "Werkzeug fehlt: klare Meldung statt Absturz"; mv "$TOOL.weg" "$TOOL"

# ---- 2. Zeitplan
rm -f "$GH_CRON_FILE"; gh_cron_write; t $(( $? == 0 )) "gh_cron_write läuft"
[ -f "$GH_CRON_FILE" ] && [ "$(stat -c %a "$GH_CRON_FILE")" = 644 ] && [ ! -e "$GH_CRON_FILE.tmp" ]; t $(( $? == 0 )) "Zeitplan: Datei 0644, keine Reste (atomar)"
grep -q '^SHELL=/bin/sh$' "$GH_CRON_FILE" && grep -q '^PATH=/usr/local/sbin' "$GH_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: SHELL und PATH gesetzt"
grep -q "^\*/5 \* \* \* \* root runuser -u gnweb -- $GH_PHP $TOOL pending >> $GH_LOG 2>&1\$" "$GH_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: alle 5 Minuten „pending“ (Web-Benutzer, nur Ausgabe ins Protokoll)"
grep -q "^17 \* \* \* \* root ghostnode-run gamehub-news runuser -u gnweb -- $GH_PHP $TOOL news\$" "$GH_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: stündlich News (Minute 17)"
grep -q "^40 3 \* \* 0 root ghostnode-run gamehub-import runuser -u gnweb -- $GH_PHP $TOOL import\$" "$GH_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: sonntags 03:40 Import"
[ "$(grep -vc '^#\|^SHELL\|^PATH' "$GH_CRON_FILE")" = 3 ]; t $(( $? == 0 )) "Zeitplan: genau drei Aufgaben"
! grep -E 'runuser -u root|--force|--limit' "$GH_CRON_FILE" >/dev/null; t $(( $? == 0 )) "Zeitplan: nie als root, nie mit --force/--limit"
grep -q "^$GH_LOG {" "$GH_LOGROTATE" && grep -q 'weekly' "$GH_LOGROTATE" && grep -q 'rotate 8' "$GH_LOGROTATE"; t $(( $? == 0 )) "Protokoll wird wöchentlich rotiert"
cp "$GH_CRON_FILE" "$T/cron.1"; gh_cron_write; cmp -s "$T/cron.1" "$GH_CRON_FILE"; t $(( $? == 0 )) "Zeitplan: zweimal schreiben = gleiche Datei (idempotent)"
for bad in 'Root' 'a b' 'x;id' '' 'a$(id)' '../x'; do : > "$OUT"; cp "$GH_CRON_FILE" "$T/cron.2"; ( APP_USER=$bad; gh_cron_write ) 2>/dev/null; rc=$?; cmp -s "$T/cron.2" "$GH_CRON_FILE" && [ $rc -ne 0 ]; t $(( $? == 0 )) "Zeitplan: Benutzer „$bad“ abgelehnt, Datei unverändert"; done
( WEB_DIR='/web dir/x'; gh_cron_write ) 2>/dev/null; rc=$?; cmp -s "$T/cron.2" "$GH_CRON_FILE" && [ $rc -ne 0 ]; t $(( $? == 0 )) "Zeitplan: Pfad mit Leerzeichen abgelehnt"
( WEB_DIR='/web/$(id)'; gh_cron_write ) 2>/dev/null; rc=$?; cmp -s "$T/cron.2" "$GH_CRON_FILE" && [ $rc -ne 0 ]; t $(( $? == 0 )) "Zeitplan: Pfad mit Shell-Zeichen abgelehnt"
# an / aus
: > "$OUT"; ARGS=(aus); cmd_gamehub; [ ! -e "$GH_CRON_FILE" ] && [ ! -e "$GH_LOGROTATE" ] && [ -e "$GH_OFF" ]; t $(( $? == 0 )) "aus: Zeitplan weg, Marker gesetzt"
grep -q '^OK Game Hub: Zeitplan entfernt' "$OUT"; t $(( $? == 0 )) "aus: Meldung nennt „wieder an“"
: > "$CALLS"; : > "$OUT"; gh_auto; [ ! -e "$GH_CRON_FILE" ] && grep -q '^OK Game Hub: abgewählt' "$OUT" && [ ! -s "$CALLS" ]; t $(( $? == 0 )) "update nach „aus“: bleibt aus (kein Zeitplan, kein PHP-Aufruf)"
: > "$CALLS"; : > "$OUT"; ARGS=(an); cmd_gamehub; [ -f "$GH_CRON_FILE" ] && [ ! -e "$GH_OFF" ]; t $(( $? == 0 )) "an: Marker weg, Zeitplan wieder da"

# ---- 3. install/update (gh_auto)
rm -f "$GH_CRON_FILE"; : > "$CALLS"; : > "$OUT"; gh_auto; t $(( $? == 0 )) "gh_auto läuft"
[ -f "$GH_CRON_FILE" ] && grep -q '^STEP Game Hub' "$OUT" && grep -q '^OK Game Hub: Zeitplan eingerichtet' "$OUT"; t $(( $? == 0 )) "gh_auto: Zeitplan eingerichtet"
grep -q "^php $TOOL request --wenn-leer\$" "$CALLS"; t $(( $? == 0 )) "gh_auto: fordert den ersten Import nur „wenn leer“ an (nie bei jedem Update einen neuen)"
grep -q '^OK Game Hub: erster Import' "$OUT"; t $(( $? == 0 )) "gh_auto: Hinweis auf den ersten Import"
[ "$(count ' import')" = 0 ]; t $(( $? == 0 )) "gh_auto startet den Import nicht selbst (update wartet nicht ~20 Minuten)"
: > "$OUT"; ( export FAKE_REQUEST_FAIL=1; gh_auto ); rc=$?; t $(( rc == 0 )) "gh_auto: Fehler beim Anfordern bricht nie ab"; grep -q '^WARN Game Hub: Import ließ sich nicht anfordern' "$OUT"; t $(( $? == 0 )) "gh_auto: Warnung mit Hand-Befehl"
mv "$TOOL" "$TOOL.weg"; rm -f "$GH_CRON_FILE"; : > "$OUT"; gh_auto; rc=$?; t $(( rc == 0 )) "gh_auto ohne Werkzeug: kein Abbruch"; [ ! -e "$GH_CRON_FILE" ] && grep -q '^WARN Game Hub: tools/gamehub-import.php fehlt' "$OUT"; t $(( $? == 0 )) "gh_auto ohne Werkzeug: kein Zeitplan, Warnung"; mv "$TOOL.weg" "$TOOL"

# ---- 4. ghostnode check
rm -f "$GH_CRON_FILE" "$T/state"/cron-gamehub-*; : > "$OUT"; gh_check; grep -q '^WARN Game Hub: Zeitplan fehlt' "$OUT"; t $(( $? == 0 )) "check: fehlender Zeitplan → Warnung"
gh_cron_write; : > "$OUT"; gh_check; grep -q '^OK Game Hub: Zeitplan eingerichtet' "$OUT" && ! grep -q '^WARN' "$OUT"; t $(( $? == 0 )) "check: Zeitplan da, noch kein Lauf → in Ordnung"
echo "$(date +%s) 0" > "$T/state/cron-gamehub-news.status"; : > "$OUT"; gh_check; grep -q '^OK Game Hub: News aktuell' "$OUT"; t $(( $? == 0 )) "check: frischer News-Lauf → aktuell"
echo "$(date +%s) 3" > "$T/state/cron-gamehub-news.status"; : > "$OUT"; gh_check; grep -q '^WARN Game Hub: letzter News-Abruf mit Fehler 3' "$OUT"; t $(( $? == 0 )) "check: Fehlerlauf → Warnung"
echo "$(( $(date +%s) - 300000 )) 0" > "$T/state/cron-gamehub-news.status"; : > "$OUT"; gh_check; grep -q '^WARN Game Hub: News seit über 2 Tagen' "$OUT"; t $(( $? == 0 )) "check: seit über 2 Tagen nichts → Warnung"
echo "kaputt" > "$T/state/cron-gamehub-news.status"; : > "$OUT"; gh_check; ! grep -q '^WARN Game Hub: letzter' "$OUT"; t $(( $? == 0 )) "check: kaputte Statusdatei wird ignoriert"
touch "$GH_OFF"; : > "$OUT"; gh_check; [ ! -s "$OUT" ]; t $(( $? == 0 )) "check: abgewählt → keine Ausgabe"; rm -f "$GH_OFF"
: > "$OUT"; ARGS=(); echo "$(date +%s) 0" > "$T/state/cron-gamehub-news.status"; cmd_gamehub; grep -q '^OK gamehub-news – zuletzt' "$OUT" && grep -q '^OK gamehub-import – noch nicht gelaufen' "$OUT"; t $(( $? == 0 )) "status: letzte Cron-Läufe (News/Import) werden gezeigt"

# ---- 5. Einbindung
E="$REPO/server/ghostnode-root.sh"
grep -q '^gn_modul_ok 66-gamehub.sh && \. "\$GN_MOD_DIR/66-gamehub.sh"   # gn-gamehub$' "$E"; t $(( $? == 0 )) "Modul 66 wird geladen"
[ "$(grep -c '^        want web && \[ "\$RUN_MODE" = systemd \] && { gh_auto || true; }' "$E")" = 2 ]; t $(( $? == 0 )) "install UND update rufen gh_auto (bricht nie ab)"
grep -q '^  gamehub \[status|import \[--limit=N\] \[--force\]|news|an|aus\]' "$E"; t $(( $? == 0 )) "Hilfe nennt gamehub"
grep -q ' zweitdomain gamehub agent-2fa ' "$E" && grep -q '\[ "\$prev" = gamehub \] && \[ "\$COMP_CWORD" -eq 2 \]' "$E" && grep -q 'compgen -W "status import news an aus"' "$E" && grep -q 'compgen -W "--limit= --force"' "$E"; t $(( $? == 0 )) "Tab-Vervollständigung (Befehl, Unterbefehle, Optionen)"
grep -q 'case "\$CMD" in gamehub|spiele) continue ;; esac' "$E"; t $(( $? == 0 )) "Optionen (--limit=, --force) werden durchgereicht"
grep -q '^    gamehub|spiele) \[ -f "\$CONF" \] || die "Noch nicht eingerichtet' "$E" && grep -q 'want web || die "Die Webseite läuft nicht auf diesem Server' <(grep '^    gamehub|spiele)' "$E") && grep -q 'cmd_gamehub ;;' "$E"; t $(( $? == 0 )) "Befehls-Verteilung: nur eingerichtet und mit Webseite"
grep -q 'gamehub|spiele) case "\$sub" in .*status|import|news) return 0' "$REPO/server/lib/30-sperre.sh"; t $(( $? == 0 )) "Sperre: status/import/news ohne globale Sperre (Import dauert Minuten), an/aus sperren"
grep -q 'want web && gh_check' "$REPO/server/module/28-check.sh"; t $(( $? == 0 )) "ghostnode check ruft gh_check"
for id in gamehub-status gamehub-news gamehub-import; do grep -q "^C('$id', 'module'" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: $id"; done
grep -q "^C('gamehub-status'.*nur_lesen=True" "$REPO/server/module/54-uikatalog.sh" && ! grep -qE "^C\('gamehub-[a-z]+'.*gamehub (an|aus)" "$REPO/server/module/54-uikatalog.sh"; t $(( $? == 0 )) "UI-Katalog: Status nur lesen, kein an/aus aus der Admin-App"
grep -q 'ghostnode gamehub' "$REPO/server/ROOTSERVER.md" && grep -q 'ghostnode-gamehub' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md beschreibt den Game Hub"
grep -q 'query.wikidata.org' "$REPO/docs/third-party.md" && grep -q 'gamerpower.com' "$REPO/docs/third-party.md" && grep -q 'steamstatic.com' "$REPO/docs/third-party.md" && grep -q 'CC0' "$REPO/docs/third-party.md"; t $(( $? == 0 )) "docs/third-party.md: Wikidata (CC0), GamerPower, Steam-CDN (optional, US), Feeds"
grep -q 'CLOUD Act' <(grep 'steamstatic' "$REPO/docs/third-party.md"); t $(( $? == 0 )) "Steam-CDN: als US-Anbieter (CLOUD Act) und optional gekennzeichnet"
# Hilfe über den echten Einstieg (auf einer Kopie): läuft und nennt gamehub
C="$T/repo"; mkdir -p "$C/server"; cp -r "$REPO/server/." "$C/server/"; chmod -R go-w "$C/server"
out=$(bash "$C/server/ghostnode-root.sh" help 2>&1); echo "$out" | grep -q 'gamehub \[status'; t $(( $? == 0 )) "ghostnode help zeigt gamehub"

echo "gamehub_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
