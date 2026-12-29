#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-only
# shellcheck disable=SC2034,SC2015   # Variablen werden von eval-geladenen Funktionen gelesen; t-Kurzform
# Tests für „ghostnode bot heimserver“ (Block „gn-bot“) – nur Attrappen in einem Wegwerf-Ordner: kein Dienst, nichts unter /etc,
# nur erfundene IDs. Aufruf: bash tools/tests/bot_heim_root_test.sh < /dev/null   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
MOD="$REPO/server/module/10-bot.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
yes_if() { if "$@"; then echo 1; else echo 0; fi; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"
if command -v shellcheck >/dev/null 2>&1; then shellcheck -S warning -e SC2034 "$MOD" > "$T/sc" 2>&1; t $(( $? == 0 )) "shellcheck Modul 10 $(head -c 300 "$T/sc")"; fi

OUT=$T/out.log
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; die() { echo "DIE $*" >> "$OUT"; return 1; }
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; SECRETS=$CONF_DIR/secrets.env; RUN_MODE=systemd; ARGS=()
eval "$(sed -n '/^save_kv()/,/^}/p' "$REPO/server/lib/40-konfig.sh")"
eval "$(sed -n '/^SECRET_VARS=(/,/)$/p' "$REPO/server/lib/40-konfig.sh")"
eval "$(sed -n '/^gn_lock_readonly()/,/^}/p' "$REPO/server/lib/30-sperre.sh")"
eval "$(root_block bot)"
declare -F cmd_bot_heim bot_heim_values bot_heim_apply bot_heim_status >/dev/null; t $(( $? == 0 )) "Funktionen im gn-bot-Block"
# Attrappen
CALLS=$T/calls
svc() { echo "svc $*" >> "$CALLS"; }
bot_check() { echo "check" >> "$CALLS"; }
ACTIVE=1; is_active() { [ "$ACTIVE" = 1 ]; }

GUILD=111111111111111111; OWNER=222222222222222222; OTHER=333333333333333333
reset() { : > "$OUT"; : > "$CALLS"; }
run() { reset; ARGS=(heimserver "$@"); cmd_bot_heim >> "$OUT"; }
val() { sed -n "s/^$2='\(.*\)'\$/\1/p" "$1"; }
printf "DISCORD_TOKEN='attrappe'\nPORT='18092'\n" > "$CONF_DIR/bot.env"
printf "DISCORD_TOKEN='attrappe'\n" > "$SECRETS"; DISCORD_TOKEN=attrappe
save_kv "$SECRETS" "${SECRET_VARS[@]}"; chmod 600 "$SECRETS"
cp "$SECRETS" "$T/secrets.vorher"; cp "$CONF_DIR/bot.env" "$T/bot.vorher"
unchanged() { cmp -s "$SECRETS" "$T/secrets.vorher" && cmp -s "$CONF_DIR/bot.env" "$T/bot.vorher" && [ ! -s "$CALLS" ]; }

# ---- ungültige Eingaben ändern nichts
for bad in abc 0111111111111111111 1234567890123456 111111111111111111111 '111111111111111111;id' '-5'; do
    run "$bad" 2>/dev/null; t "$(yes_if test $? -ne 0)" "Server-ID „$bad“ abgelehnt"; t "$(yes_if unchanged)" "„$bad“: nichts geändert"
done
run "$GUILD" --besitzerin=abc; t "$(yes_if unchanged)" "schlechte Discord-ID: nichts geändert"; t "$(yes_if grep -q '^DIE --besitzerin' "$OUT")" "… mit Meldung"
run "$GUILD" --besitzerin=; t "$(yes_if unchanged)" "leere Discord-ID: nichts geändert"
run "$GUILD" "$OTHER"; t "$(yes_if unchanged)" "zwei Server-IDs: nichts geändert"
run "$GUILD" --quatsch; t "$(yes_if unchanged)" "unbekannte Option: nichts geändert"

# ---- ohne Besitzerin
run "$GUILD"; t $(( $? == 0 )) "Heim-Server setzen"
t "$(yes_if test "$(val "$SECRETS" GN_BOT_HOME_GUILD)" = "$GUILD")" "secrets.env: GN_BOT_HOME_GUILD"
t "$(yes_if test "$(val "$CONF_DIR/bot.env" HOME_GUILD_ID)" = "$GUILD")" "bot.env: HOME_GUILD_ID"
t "$(yes_if test "$(grep -c '^OWNER_ID=' "$CONF_DIR/bot.env")" = 0)" "bot.env: kein leeres OWNER_ID"
t "$(yes_if test "$(val "$CONF_DIR/bot.env" DISCORD_TOKEN)$(val "$CONF_DIR/bot.env" PORT)$(val "$SECRETS" DISCORD_TOKEN)" = attrappe18092attrappe)" "übrige Werte bleiben"
t "$(yes_if test "$(stat -c %a "$CONF_DIR/bot.env")$(stat -c %a "$SECRETS")" = 600600)" "Rechte 0600"
t "$(yes_if test "$(tr '\n' ' ' < "$CALLS")" = "svc restart ghostnode-bot check ")" "Neustart und Prüfung"
t "$(yes_if grep -q 'nichts freigeschaltet' "$OUT")" "Hinweis: ohne Besitzerin nichts"; t "$(yes_if grep -q 'Benutzer-ID kopieren' "$OUT")" "Hinweis: wie man die ID findet"

# ---- Vervollständigung
eval "$(sed -n '/^_ghostnode() {/,/^}/p' "$REPO/server/ghostnode-root.sh")"
komp() { COMP_WORDS=(ghostnode "$@"); COMP_CWORD=$(($# )); COMPREPLY=(); _ghostnode 2>/dev/null; echo "${COMPREPLY[*]}"; }
t "$(yes_if test "$(komp bot '')" = 'heimserver raeume')" "Vervollständigung: bot"
t "$(yes_if test "$(komp bot raeume '')" = 'status an aus')" "Vervollständigung: raeume"
t "$(yes_if test "$(komp bot heimserver '')" = 'status aus')" "Vervollständigung: heimserver"
t "$(yes_if test "$(komp bot heimserver "$GUILD" --b)" = '--besitzerin=')" "Vervollständigung: --besitzerin="

# ---- mit Besitzerin
run "$GUILD" --besitzerin="$OWNER"; t $(( $? == 0 )) "mit Besitzerin"
t "$(yes_if test "$(val "$SECRETS" GN_BOT_OWNER_ID)$(val "$CONF_DIR/bot.env" OWNER_ID)" = "$OWNER$OWNER")" "gespeichert und in bot.env"
run "$OTHER"; t "$(yes_if test "$(val "$CONF_DIR/bot.env" OWNER_ID)$(val "$CONF_DIR/bot.env" HOME_GUILD_ID)" = "$OWNER$OTHER")" "Server wechseln: Besitzerin bleibt"
t "$(yes_if test "$(grep -c '_ID=' "$CONF_DIR/bot.env")" = 2)" "keine doppelten Zeilen"

# ---- übersteht „update“: setup_bot liest aus secrets.env
( HOME_GUILD_ID=; OWNER_ID=; unset GN_BOT_HOME_GUILD GN_BOT_OWNER_ID; . "$SECRETS"; declare -a BOT_HEIM_VARS; bot_heim_values; [ "$HOME_GUILD_ID $OWNER_ID ${BOT_HEIM_VARS[*]}" = "$OTHER $OWNER HOME_GUILD_ID OWNER_ID" ] ); t $(( $? == 0 )) "Werte nach neuem Laden"
grep -q 'save_kv "$CONF_DIR/bot.env" "${GTTS_BOT_VARS\[@\]}" "${BOT_HEIM_VARS\[@\]}"' "$MOD" && grep -q '^    bot_heim_values$' "$MOD"; t $(( $? == 0 )) "setup_bot schreibt sie mit"

# ---- status
run status; t $(( $? == 0 )) "status"; t "$(yes_if grep -q "Heim-Server: $OTHER" "$OUT")" "status: Server"; t "$(yes_if grep -q "Besitzerin: $OWNER" "$OUT")" "status: Besitzerin"
t "$(yes_if grep -q 'OK Bot läuft' "$OUT")" "status: läuft"; t "$(yes_if test ! -s "$CALLS")" "status startet nichts neu"
ACTIVE=0; run status; t "$(yes_if grep -q 'WARN Bot läuft nicht' "$OUT")" "status: läuft nicht"; ACTIVE=1

# ---- Besitzerin aus der GhostSocial API
printf "SOCIALAPI_URL='x'\nOWNER_ID='%s'\n" "$OTHER" > "$CONF_DIR/socialapi-bot.env"
cp "$SECRETS" "$T/secrets.vorher"; cp "$CONF_DIR/bot.env" "$T/bot.vorher"; cp "$CONF_DIR/socialapi-bot.env" "$T/sa.vorher"
run "$GUILD" --besitzerin="$OWNER"; t "$(yes_if test $? -ne 0)" "Widerspruch: abgelehnt"; t "$(yes_if unchanged)" "Widerspruch: nichts geändert"
t "$(yes_if grep -q "DIE Widerspruch.*$OTHER.*$OWNER" "$OUT")" "Widerspruch: deutlich gemeldet"
run status; t "$(yes_if grep -q "Besitzerin: $OTHER (aus der GhostSocial API" "$OUT")" "status: deren Wert gilt"; t "$(yes_if grep -q 'widerspricht' "$OUT")" "status: Widerspruch sichtbar"
reset; ( declare -a BOT_HEIM_VARS; HOME_GUILD_ID=; OWNER_ID=; bot_heim_values ); t "$(yes_if grep -q 'zwei verschiedene Besitzerin-IDs' "$OUT")" "update: Widerspruch gemeldet"
run "$GUILD"; t $(( $? == 0 )) "ohne --besitzerin: deren Wert als Vorgabe"
t "$(yes_if test -z "$(val "$SECRETS" GN_BOT_OWNER_ID)")" "keine zweite ID gespeichert"
t "$(yes_if test "$(grep -c '^OWNER_ID=' "$CONF_DIR/bot.env")" = 0)" "bot.env ohne zweite ID (socialapi-bot.env gilt)"
t "$(yes_if test "$(val "$CONF_DIR/bot.env" HOME_GUILD_ID)" = "$GUILD")" "Heim-Server gesetzt"
t "$(yes_if cmp -s "$CONF_DIR/socialapi-bot.env" "$T/sa.vorher")" "socialapi-bot.env unberührt"
run "$GUILD" --besitzerin="$OTHER"; t $(( $? == 0 )) "gleiche ID angegeben: in Ordnung"

# ---- aus
run aus; t $(( $? == 0 )) "aus"
t "$(yes_if test -z "$(val "$SECRETS" GN_BOT_HOME_GUILD)$(val "$SECRETS" GN_BOT_OWNER_ID)$(val "$CONF_DIR/bot.env" HOME_GUILD_ID)")" "alles geleert"
t "$(yes_if grep -q 'svc restart' "$CALLS")" "aus: Neustart"; t "$(yes_if cmp -s "$CONF_DIR/socialapi-bot.env" "$T/sa.vorher")" "aus: socialapi bleibt"
run status; t "$(yes_if grep -q 'nicht gesetzt (Telegram' "$OUT")" "status nach aus"

# ---- Bot noch nicht eingerichtet / Pterodactyl
rm -f "$CONF_DIR/bot.env" "$CONF_DIR/socialapi-bot.env"
run "$GUILD"; t $(( $? == 0 )) "ohne bot.env"; t "$(yes_if test ! -e "$CONF_DIR/bot.env" -a ! -s "$CALLS")" "keine bot.env angelegt, kein Neustart"
RUN_MODE=egg; run "$GUILD"; t "$(yes_if grep -q 'Pterodactyl' "$OUT")" "egg: Hinweis"; RUN_MODE=systemd

# ---- volle Platte / Lesefehler: bot.env wird nie geleert oder gekürzt
printf "DISCORD_TOKEN='attrappe'\nPORT='18092'\nBOT_DATA='/x'\n" > "$CONF_DIR/bot.env"; cp "$CONF_DIR/bot.env" "$T/bot.vorher"
reste() { find "$CONF_DIR" -name 'bot.env.*' | wc -l; }
for art in 2 kurz; do
    if [ "$art" = 2 ]; then grep() { case "$*" in *'HOME_GUILD_ID|OWNER_ID'*) return 2 ;; esac; command grep "$@"; }
    else grep() { case "$*" in *'-v -E ^(HOME_GUILD_ID|OWNER_ID)='*) command grep "$@" | head -n 1; return 0 ;; esac; command grep "$@"; }; fi   # Ausgabe abgeschnitten
    run "$GUILD"; t "$(yes_if test $? -ne 0)" "Schreibfehler ($art): Abbruch"
    unset -f grep
    t "$(yes_if cmp -s "$CONF_DIR/bot.env" "$T/bot.vorher")" "Schreibfehler ($art): bot.env unverändert"
    t "$(yes_if test ! -s "$CALLS" -a "$(reste)" = 0)" "Schreibfehler ($art): kein Neustart, keine Reste"
done
printf "HOME_GUILD_ID='%s'\n" "$GUILD" > "$CONF_DIR/bot.env"
run "$OTHER"; t $(( $? == 0 )) "bot.env nur mit den ersetzten Zeilen (grep findet nichts) ist in Ordnung"

# ---- status vergleicht auch OWNER_ID
printf "DISCORD_TOKEN='attrappe'\n" > "$CONF_DIR/bot.env"
run "$GUILD" --besitzerin="$OWNER"; run status; t "$(yes_if test "$(grep -c 'nicht auf diesem Stand' "$OUT")" = 0)" "status: bot.env passt"
sed -i '/^OWNER_ID=/d' "$CONF_DIR/bot.env"; run status; t "$(yes_if grep -q 'nicht auf diesem Stand' "$OUT")" "status: OWNER_ID fehlt in bot.env"
printf "OWNER_ID='%s'\n" "$OTHER" >> "$CONF_DIR/bot.env"; run status; t "$(yes_if grep -q 'nicht auf diesem Stand' "$OUT")" "status: fremde OWNER_ID in bot.env"

# ---- Server-ID und Besitzerin-ID nie gleich
cp "$SECRETS" "$T/secrets.vorher"; cp "$CONF_DIR/bot.env" "$T/bot.vorher"
run "$GUILD" --besitzerin="$GUILD"; t "$(yes_if test $? -ne 0)" "gleiche ID: abgelehnt"; t "$(yes_if unchanged)" "gleiche ID: nichts geändert"; t "$(yes_if grep -q '^DIE .*dieselbe' "$OUT")" "gleiche ID: Meldung"
run "$OWNER"; t "$(yes_if test $? -ne 0)" "Server-ID = gespeicherte Besitzerin: abgelehnt"; t "$(yes_if unchanged)" "… nichts geändert"

# ---- Sperre, Einbindung, Options-Parser
CMD=bot; ARGS=(heimserver status); gn_lock_readonly; t $(( $? == 0 )) "status ohne Sperre"
ARGS=(heimserver); gn_lock_readonly; t $(( $? == 0 )) "ohne Ziel = status, ohne Sperre"
for a in "heimserver $GUILD" "heimserver aus" ""; do read -ra ARGS <<<"$a"; gn_lock_readonly; t $(( $? != 0 )) "„bot $a“ mit Sperre"; done
grep -q '"${ARGS\[0\]:-}" = heimserver \] && continue' "$RSRC"; t $(( $? == 0 )) "Parser lässt heimserver durch"
grep -q 'cmd_bot_heim; \[ "${FAILS:-0}" -eq 0 \] || exit 1' "$RSRC"; t $(( $? == 0 )) "Befehl eingehängt"
grep -q 'ghostnode bot heimserver' "$REPO/server/ROOTSERVER.md"; t $(( $? == 0 )) "ROOTSERVER.md"
t "$(yes_if test "$(grep -c 'sudo' <(sed -n '/Heim-Server: nur dort/,/# <<< gn-bot/p' "$MOD"))" = 0)" "Texte ohne sudo"
# echter Lauf des Einstiegs bis zum Options-Parser: kein „Unbekannte Option“
if [ "$(id -u)" != 0 ]; then
    bash "$REPO/server/ghostnode-root.sh" bot heimserver "$GUILD" --besitzerin="$OWNER" > "$T/real" 2>&1
    t "$(yes_if test "$(grep -c 'Unbekannte Option' "$T/real")" = 0)" "Einstieg nimmt die Argumente"
elif command -v runuser >/dev/null 2>&1 && id nobody >/dev/null 2>&1; then
    cp -r "$REPO/server" "$T/server"; chmod -R a+rX "$T"
    runuser -u nobody -- bash "$T/server/ghostnode-root.sh" bot heimserver "$GUILD" --besitzerin="$OWNER" > "$T/real" 2>&1
    t "$(yes_if grep -q 'als root ausführen' "$T/real")" "Einstieg nimmt die Argumente: $(head -c 200 "$T/real")"
    runuser -u nobody -- bash "$T/server/ghostnode-root.sh" bot quatsch > "$T/real" 2>&1
    t "$(yes_if grep -q 'Unbekannte Option' "$T/real")" "andere Argumente weiter abgelehnt"
fi

# ---- save_kv: Schreibfehler (Dateigröße 0 wie bei voller Platte) lässt die alte Datei stehen, auch wenn der Aufrufer Fehler abfängt
printf "ALT='1'\n" > "$T/kv"; KVA=neu; : > "$OUT"
( trap '' XFSZ; ulimit -f 0; save_kv "$T/kv" KVA ) 2>/dev/null || true
t "$(yes_if test "$(cat "$T/kv")" = "ALT='1'")" "save_kv: Schreibfehler → alte Datei unverändert"
t "$(yes_if test ! -e "$T/kv.tmp")" "save_kv: Schreibfehler → keine Zwischendatei"
save_kv "$T/kv" KVA; t "$(yes_if test "$(cat "$T/kv")" = "KVA='neu'")" "save_kv: ohne Fehler neu geschrieben"

echo "bot_heim_root_test: $PASS bestanden, $FAILN fehlgeschlagen"
[ "$FAILN" = 0 ]
