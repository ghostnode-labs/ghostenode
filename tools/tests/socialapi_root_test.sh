#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die GhostSocial-API-Rolle in server/ghostnode-root.sh (Block „gn-socialapi“) – nur mit Mocks:
# systemctl/useradd/curl sind Platzhalter, alle Pfade liegen in einem Wegwerf-Ordner; kein Netz, kein /etc, kein echter Dienst.
# Aufruf: bash tools/tests/socialapi_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen, Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"
SA_DIR=$T/opt/socialapi; SA_DATA=$T/var/socialapi; SA_SRC=$HERE/../../server/socialapi; mkdir -p "$T/opt"
eval "$(root_func save_kv)"
eval "$(root_block socialapi-quellen)"
eval "$(sed -n '/^# >>> gn-socialapi (/,/^# <<< gn-socialapi$/p' "$RSRC")"
declare -F sa_install sa_update sa_status sa_zugang sa_remove sa_env_write sa_client sa_install_code cmd_socialapi >/dev/null; t $(( $? == 0 )) "gn-socialapi-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
chown() { echo "chown $*" >> "$LOG"; }
svc() { echo "svc $*" >> "$LOG"; }; svc_user() { echo "svc_user $*" >> "$LOG"; }; install_node() { echo "install_node" >> "$LOG"; }
need_port() { echo "need_port $*" >> "$LOG"; }; is_active() { return 0; }
write_unit() { echo "write_unit $*" >> "$LOG"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }
sleep() { :; }
HEALTH=200
curl() { echo "curl $*" >> "$LOG"; local a cfg=''; for a in "$@"; do [ "$a" = - ] && cfg=$(cat); done; [ -n "$cfg" ] && echo "$cfg" > "$T/curl.cfg"
    case "$*" in *"/v1/reddit/bulk/"*) printf '%s' "$REDDIT_REPLY";; *"/v1/redgifs/"*|*"/v1/fxtwitter/"*) printf '%s' "$SRC_REPLY";; *"/health"*) printf '%s' "$HEALTH" ;; *"/v1/status"*) [ -n "${STATUS_REPLY:-}" ] && { printf '%s' "$STATUS_REPLY"; return 0; }; printf '%s' '{"ok":true,"adult":true,"panic":false,"cache":{"backend":"sqlite"},"warnings":[],"providers":[{"id":"reddit","label":"Reddit","enabled":true,"grey":true,"hint":"Open RSS – Grauzone – nur Besitzerin"},{"id":"x","label":"X","enabled":false,"grey":false,"hint":"aus","budget":{"used":0,"limit":200}}]}' ;; esac; }
REDDIT_REPLY='{"ok":true,"items":[{"title":"Hallo Welt","url":"https://www.reddit.com/r/VRChat/comments/abc/x/","author":{"handle":"u1"},"statistics":{"likes":42},"nsfw":false}]}'
HAS_SYSTEMD=1; APP_USER=ghostnode; DOMAIN=example.org; ARGS=()
REDDIT_CLIENT_ID=; REDDIT_CLIENT_SECRET=; OPENRSS_TOKEN=ORTOKEN-aus-secrets

# ---- install
( sa_install ) > "$T/screen.txt" 2>&1; is "$?" "0" "install läuft durch"
[ -f "$SA_DIR/app.js" ] && [ -f "$SA_DIR/lib/server.js" ] && [ -f "$SA_DIR/lib/providers/reddit.js" ] && [ -f "$SA_DIR/package.json" ]; t $(( $? == 0 )) "Code eingespielt"
[ ! -e "$SA_DIR/test" ]; t $(( $? == 0 )) "Tests werden nicht auf den Server kopiert"
is "$(find "$SA_DIR" -perm /022 | wc -l | tr -d ' ')" "0" "Code für Gruppe/andere nicht schreibbar"
is "$(stat -c %a "$CONF_DIR/socialapi.env")/$(stat -c %a "$CONF_DIR/socialapi-web.env")/$(stat -c %a "$CONF_DIR/socialapi-bot.env")/$(stat -c %a "$SA_DATA")" "600/640/640/700" "Rechte: Einstellungen 0600, Schlüsseldateien 0640, Daten 0700"
has "$LOG" '^chown root:ghostnode .*/socialapi-web\.env$'; t $(( $? == 0 )) "Schlüssel der Webseite gehört root:Web-Benutzer"
has "$LOG" "^write_unit ghostnode-socialapi .* $SA_DIR app.js $CONF_DIR/socialapi.env gn-social $SA_DATA $CONF_DIR/socialapi-pixiv.env\$"; t $(( $? == 0 )) "Unit: eigener Benutzer gn-social, schreibbar nur der Datenordner, Pixiv-Login als zweite (optionale) Datei"
has "$LOG" '^svc_user gn-social$' && has "$LOG" '^need_port 18094 node$' && has "$LOG" '^svc enable ghostnode-socialapi$'; t $(( $? == 0 )) "Benutzer, Port 18094, Dienst eingeschaltet"
E=$CONF_DIR/socialapi.env
has "$E" "^HOST='127\.0\.0\.1'\$" && has "$E" "^PORT='18094'\$"; t $(( $? == 0 )) "Dienst lauscht nur auf 127.0.0.1"
has "$E" "^SOCIALAPI_REDDIT_OPENRSS='besitzerin'\$"; t $(( $? == 0 )) "Grauzone: Open RSS nur für die Besitzerin (Vorgabe)"
has "$E" "^OPENRSS_TOKEN='ORTOKEN-aus-secrets'\$"; t $(( $? == 0 )) "vorhandene Zugänge aus secrets.env übernommen"
has "$E" "^SOCIALAPI_X_DAILY_READS='200'\$" && has "$E" "^X_BEARER_TOKEN=''\$"; t $(( $? == 0 )) "X ohne Token aus, Budget vorbelegt"
W=$(sed -n "s/^GN_SOCIALAPI_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-web.env"); O=$(sed -n "s/^GN_SOCIALAPI_OWNER_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-web.env"); B=$(sed -n "s/^SOCIALAPI_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-bot.env")
[ "${#W}" -ge 60 ] && [ "${#O}" -ge 60 ] && [ "${#B}" -ge 60 ] && [ "$W" != "$O" ] && [ "$W" != "$B" ] && [ "$O" != "$B" ]; t $(( $? == 0 )) "drei verschiedene, lange Schlüssel"
sha() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }
has "$E" "^SOCIALAPI_CLIENT_WEB='read,adult,panic:$(sha "$W")'\$"; t $(( $? == 0 )) "Webseite: read,adult,panic – nur der SHA-256 im Dienst"
has "$E" "^SOCIALAPI_CLIENT_BOT='read,adult:$(sha "$B")'\$"; t $(( $? == 0 )) "Bot: read,adult – kein grauzone, kein admin"
has "$E" "^SOCIALAPI_CLIENT_OWNER='read,adult,grauzone,admin:$(sha "$O")'\$"; t $(( $? == 0 )) "Besitzerin: einziger Schlüssel mit grauzone"
! grep -qF -e "$W" -e "$O" -e "$B" "$E" "$T/screen.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Klartext-Schlüssel weder im Dienst noch auf dem Bildschirm noch in Befehlszeilen"
! grep -q "grauzone" "$CONF_DIR/socialapi-bot.env" && ! grep -qF "$O" "$CONF_DIR/socialapi-bot.env"; t $(( $? == 0 )) "Bot-Datei enthält den Besitzerin-Schlüssel nicht"
has "$CONF_DIR/socialapi-web.env" "^GN_SOCIALAPI_URL='http://127\.0\.0\.1:18094'\$"; t $(( $? == 0 )) "Adresse für die Webseite"

# ---- der eingespielte Dienst nimmt genau diese Einträge an (echte Einstellungs-Leselogik, ohne Netz)
R=$(set -a; . "$E"; set +a; W=$W B=$B O=$O node -e '
const c=require(process.argv[1]+"/lib/config").load(), h=k=>require("crypto").createHash("sha256").update(k).digest("hex");
const by=k=>c.clients.find(x=>x.hash.toString("hex")===h(k));
console.log([c.host,c.port,c.reddit.openrss,c.clients.length,[...by(process.env.W).scopes].join("+"),[...by(process.env.B).scopes].join("+"),by(process.env.O).scopes.has("grauzone"),c.warnings.length].join(" "))' "$SA_DIR" 2>&1)
is "$R" "127.0.0.1 18094 besitzerin 3 read+adult+panic read+adult true 0" "Dienst liest die geschriebene Datei: 3 Aufrufer, Rechte wie vorgesehen"

# ---- wiederholen: Schlüssel bleiben, unveränderter Code startet nicht neu
: > "$LOG"; ( sa_update ) >/dev/null 2>&1; is "$?" "0" "update läuft durch"
! has "$LOG" '^svc restart'; t $(( $? == 0 )) "update ohne Änderung: kein Neustart"
is "$(sed -n "s/^GN_SOCIALAPI_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-web.env")" "$W" "update: Schlüssel unverändert"
( sa_install ) >/dev/null 2>&1
is "$(sed -n "s/^SOCIALAPI_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-bot.env")/$(sed -n "s/^GN_SOCIALAPI_OWNER_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-web.env")" "$B/$O" "erneutes install: Schlüssel bleiben"
SRC2=$T/src2; cp -R "$SA_SRC" "$SRC2"; echo "// neu" >> "$SRC2/lib/model.js"; : > "$LOG"
( SA_SRC=$SRC2; sa_update ) >/dev/null 2>&1
has "$LOG" '^svc restart ghostnode-socialapi$' && grep -q '^// neu$' "$SA_DIR/lib/model.js"; t $(( $? == 0 )) "update mit neuem Code: eingespielt und neu gestartet"
echo "das ist ( kein gültiges js" > "$SRC2/lib/model.js"; : > "$LOG"; : > "$OUT"
( SA_SRC=$SRC2; sa_update ) >/dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && grep -q '^// neu$' "$SA_DIR/lib/model.js" && ! has "$LOG" '^svc restart' && has "$OUT" 'WARN GhostSocial API: Code fehlerhaft'; t $(( $? == 0 )) "fehlerhafter Code wird nicht eingespielt, alte Version läuft weiter"

# ---- passt die Schlüsseldatei nicht mehr zum Eintrag, wird neu gewürfelt (nie ein halber Zustand)
sed -i "s/^SOCIALAPI_KEY='.*'\$/SOCIALAPI_KEY='manipuliert-manipuliert-manipuliert-manipuliert-1234'/" "$CONF_DIR/socialapi-bot.env"
( sa_env_write ) >/dev/null 2>&1
B2=$(sed -n "s/^SOCIALAPI_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-bot.env")
[ "$B2" != "$B" ] && [ "$B2" != "manipuliert-manipuliert-manipuliert-manipuliert-1234" ] && has "$E" "^SOCIALAPI_CLIENT_BOT='read,adult:$(sha "$B2")'\$"; t $(( $? == 0 )) "fremder Schlüssel in der Bot-Datei wird ersetzt"
is "$(sed -n "s/^GN_SOCIALAPI_KEY='\(.*\)'\$/\1/p" "$CONF_DIR/socialapi-web.env")" "$W" "die anderen Schlüssel bleiben dabei"

# ---- Einstellungen von Hand bleiben; ungültiger Grauzonen-Schalter fällt auf „besitzerin“ zurück; Rechte lassen sich nicht hochsetzen
sed -i "s/^SOCIALAPI_REDDIT_OPENRSS='.*'\$/SOCIALAPI_REDDIT_OPENRSS='aus'/; s/^YOUTUBE_API_KEY='.*'\$/YOUTUBE_API_KEY='YT-von-hand'/" "$E"
( sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_REDDIT_OPENRSS='aus'\$" && has "$E" "^YOUTUBE_API_KEY='YT-von-hand'\$"; t $(( $? == 0 )) "bewusst gesetzte Werte bleiben erhalten"
sed -i "s/^SOCIALAPI_REDDIT_OPENRSS='.*'\$/SOCIALAPI_REDDIT_OPENRSS='jeder'/; s/^SOCIALAPI_CLIENT_BOT='read,adult:/SOCIALAPI_CLIENT_BOT='read,adult,grauzone,admin:/" "$E"
( sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_REDDIT_OPENRSS='besitzerin'\$"; t $(( $? == 0 )) "ungültiger Wert → besitzerin (es gibt kein „alle“)"
sed -i "s/^SOCIALAPI_REDDIT_OPENRSS='.*'\$/SOCIALAPI_REDDIT_OPENRSS='alle'/" "$E"; ( sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_REDDIT_OPENRSS='besitzerin'\$"; t $(( $? == 0 )) "„alle“ wird zu besitzerin zurückgesetzt"
has "$E" "^SOCIALAPI_CLIENT_BOT='read,adult:[0-9a-f]{64}'\$"; t $(( $? == 0 )) "Rechte des Bots werden immer auf read,adult zurückgesetzt"
is "${OPENRSS_TOKEN}/${REDDIT_CLIENT_ID}" "ORTOKEN-aus-secrets/" "globale Geheimnisse (secrets.env) werden nicht verändert"

# ---- status: Schlüssel geht über stdin an curl, nie über die Befehlszeile
: > "$LOG"; : > "$OUT"; sa_status > "$T/status.txt" 2>&1
grep -q "Authorization: Bearer $O" "$T/curl.cfg" && ! grep -qF "$O" "$LOG" "$T/status.txt"; t $(( $? == 0 )) "status: Besitzerin-Schlüssel nur über stdin (curl -K -)"
grep -q 'Reddit .*Grauzone – nur Besitzerin' "$T/status.txt" && grep -q '– X .*heute 0/200' "$T/status.txt"; t $(( $? == 0 )) "status: Anbieter mit Einstufung und Budget"
has "$OUT" 'OK Dienst ghostnode-socialapi läuft' && has "$OUT" 'OK antwortet auf 127.0.0.1:18094'; t $(( $? == 0 )) "status: Dienst und Erreichbarkeit"
HEALTH=000; : > "$OUT"; sa_status >/dev/null 2>&1; has "$OUT" 'WARN antwortet nicht'; t $(( $? == 0 )) "status: warnt, wenn der Dienst nicht antwortet"; HEALTH=200

# ---- zugang nur im Terminal; Befehl, Hilfe, Update-Haken
: > "$OUT"; ( sa_zugang ) </dev/null >/dev/null 2>&1; has "$OUT" 'DIE Bitte direkt im Terminal'; t $(( $? == 0 )) "zugang: nur im Terminal (keine Geheimnisse über Pipes/Cron)"
: > "$OUT"; ( ARGS=(quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode socialapi'; t $(( $? == 0 )) "unbekannter Unterbefehl → Hilfe"
grep -q '^    socialapi|social-api|webcache) .*cmd_socialapi ;;' "$RSRC" && grep -q '^  socialapi \[status|install|update|restart|zugang|remove|reddit <subreddit> \[neu|hot|top\] \[--nsfw\]|<quelle> an|aus|besitzerin|alle|status\]' "$RSRC" && root_grep -q '^  webcache \[' && grep -q 'socialapi|social-api|webcache)' "$RSRC"; t $(( $? == 0 )) "Befehl und Hilfe eingetragen"
grep -q 'sa_installed && { sa_update || warn' "$RSRC"; t $(( $? == 0 )) "ghostnode update aktualisiert die GhostSocial API (nur wenn eingerichtet)"
! root_block socialapi | grep -v '^#' | grep -qE 'nginx|proxy_vhost|ufw|0\.0\.0\.0'; t $(( $? == 0 )) "kein nginx-Block, keine Firewall-Öffnung: der Dienst bleibt intern"

# ---- Webcache-Schalter (Grauzone, nur Besitzerin): reddit-direkt und redditapis – Vorgaben, an/aus/status, kein „alle“
has "$E" "^SOCIALAPI_REDDIT_DIREKT='aus'\$"; t $(( $? == 0 )) "reddit-direkt: Vorgabe aus"
has "$E" "^SOCIALAPI_REDDITAPIS=''\$" && has "$E" "^SOCIALAPI_REDDITAPIS_BUDGET='500'\$" && has "$E" "^REDDITAPIS_KEY=''\$"; t $(( $? == 0 )) "redditapis: Modus leer (Dienst: mit Schlüssel besitzerin, sonst aus), Budget 500/Tag, Schlüssel leer"
: > "$LOG"; : > "$OUT"; ( ARGS=(webcache-unsinn reddit-direkt an); ARGS=(reddit-direkt an); cmd_socialapi ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_REDDIT_DIREKT='besitzerin'\$" && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "reddit-direkt an → besitzerin, Dienst neu gestartet"
( ARGS=(reddit-direkt aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDIT_DIREKT='aus'\$"; t $(( $? == 0 )) "reddit-direkt aus"
: > "$OUT"; ( ARGS=(reddit-direkt alle); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE „alle“ gibt es nicht' && has "$E" "^SOCIALAPI_REDDIT_DIREKT='aus'\$"; t $(( $? == 0 )) "reddit-direkt alle: abgelehnt, Wert unverändert"
: > "$OUT"; ( ARGS=(redditapis an); cmd_socialapi ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_REDDITAPIS='besitzerin'\$" && has "$OUT" 'WARN RedditAPIs: noch kein Schlüssel'; t $(( $? == 0 )) "redditapis an → besitzerin, Warnung ohne Schlüssel"
( ARGS=(redditapis alle); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDITAPIS='besitzerin'\$"; t $(( $? == 0 )) "redditapis alle: abgelehnt"
( ARGS=(redditapis aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDITAPIS='aus'\$"; t $(( $? == 0 )) "redditapis aus"
sed -i "s/^REDDITAPIS_KEY='.*'\$/REDDITAPIS_KEY='RA-geheim-1234567890'/" "$E"; : > "$OUT"; : > "$LOG"
( ARGS=(redditapis status); cmd_socialapi ) > "$T/sw.txt" 2>&1; grep -q 'redditapis: aus' "$T/sw.txt" && ! grep -q 'RA-geheim' "$T/sw.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "status zeigt nur den Modus, nie den Schlüssel"
( ARGS=(redditapis quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDITAPIS='aus'\$"; t $(( $? == 0 )) "ungültiger Unterbefehl ändert nichts"
( sa_env_write ) >/dev/null 2>&1; has "$E" "^REDDITAPIS_KEY='RA-geheim-1234567890'\$" && [ "$(stat -c %a "$E")" = 600 ]; t $(( $? == 0 )) "RedditAPIs-Schlüssel nur in der 0600-Datei, bleibt beim Neuschreiben"
R=$(set -a; . "$E"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load();console.log([c.reddit.openrss,c.reddit.direkt,c.redditapis.mode,c.redditapis.budget].join(" "))' "$SA_DIR" 2>&1)
is "$R" "besitzerin aus aus 500" "Dienst liest die Webcache-Einstellungen (redditapis aus trotz Schlüssel)"
sed -i "s/^SOCIALAPI_REDDITAPIS='.*'\$/SOCIALAPI_REDDITAPIS=''/" "$E"
R=$(set -a; . "$E"; set +a; node -e 'console.log(require(process.argv[1]+"/lib/config").load().redditapis.mode)' "$SA_DIR" 2>&1); is "$R" "besitzerin" "redditapis: leer + Schlüssel ⇒ besitzerin (nie alle)"

# ---- Arctic Shift (Grauzone, kostenlos, nur Besitzerin): Vorgabe besitzerin, an/aus/status, kein „alle“
has "$E" "^SOCIALAPI_ARCTICSHIFT='besitzerin'\$"; t $(( $? == 0 )) "arcticshift: Vorgabe besitzerin"
: > "$LOG"; ( ARGS=(arcticshift aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_ARCTICSHIFT='aus'\$" && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "arcticshift aus → Dienst neu gestartet"
( ARGS=(arcticshift an); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_ARCTICSHIFT='besitzerin'\$"; t $(( $? == 0 )) "arcticshift an → besitzerin"
( ARGS=(arcticshift aus); cmd_socialapi ) >/dev/null 2>&1; : > "$OUT"; ( ARGS=(arcticshift alle); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_ARCTICSHIFT='alle'\$" && has "$OUT" 'OK arcticshift: alle'; t $(( $? == 0 )) "arcticshift alle: seit der einheitlichen Freigabe erlaubt (Wunsch der Besitzerin)"
( ARGS=(arcticshift aus); cmd_socialapi ) >/dev/null 2>&1
( ARGS=(arcticshift status); cmd_socialapi ) > "$T/as.txt" 2>&1; grep -q 'arcticshift: aus' "$T/as.txt"; t $(( $? == 0 )) "arcticshift status zeigt den Modus"
( ARGS=(arcticshift quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_ARCTICSHIFT='aus'\$"; t $(( $? == 0 )) "arcticshift: ungültiger Unterbefehl ändert nichts"
R=$(set -a; . "$E"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load();console.log(c.arcticshift.mode)' "$SA_DIR" 2>&1); is "$R" "aus" "Dienst liest SOCIALAPI_ARCTICSHIFT"
root_grep -q '"status install update restart zugang remove reddit @SA_QUELLEN@"' && [[ " $(sa_source_ids) " == *" arcticshift "* ]]; t $(( $? == 0 )) "arcticshift: Befehl und Vervollständigung (aus der Quellen-Tabelle)"
( ARGS=(arcticshift an); cmd_socialapi ) >/dev/null 2>&1

# ---- Reddit-App (anonymer App-Client, Grauzone, nur Besitzerin): Vorgabe aus, an/aus/status, kein „alle“, Zugänge nur in der 0600-Datei
has "$E" "^SOCIALAPI_REDDIT_APP='aus'\$"; t $(( $? == 0 )) "reddit-app: Vorgabe aus"
: > "$OUT"; : > "$LOG"; ( ARGS=(reddit-app an); cmd_socialapi ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_REDDIT_APP='besitzerin'\$" && has "$OUT" 'WARN Reddit-App: noch nicht eingerichtet' && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "reddit-app an → besitzerin, Warnung ohne Client-ID/User-Agent, Dienst neu gestartet"
: > "$OUT"; ( ARGS=(reddit-app alle); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE „alle“ gibt es nicht' && has "$E" "^SOCIALAPI_REDDIT_APP='besitzerin'\$"; t $(( $? == 0 )) "reddit-app alle: abgelehnt, Wert unverändert"
( ARGS=(reddit-app quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDIT_APP='besitzerin'\$"; t $(( $? == 0 )) "reddit-app: ungültiger Unterbefehl ändert nichts"
has "$E" "^REDDIT_APP_CLIENT_ID=''\$" && has "$E" "^REDDIT_APP_USER_AGENT=''\$" && has "$E" "^REDDIT_APP_HEADERS=''\$"; t $(( $? == 0 )) "reddit-app: Zugangsfelder leer vorbelegt (keine Werte im Code)"
SA_SET[REDDIT_APP_CLIENT_ID]='CID-geheim-123'; SA_SET[REDDIT_APP_USER_AGENT]='UA-test/1'; SA_SET[REDDIT_APP_HEADERS]='{"X-A":"kopf-geheim-9"}'
: > "$OUT"; : > "$LOG"; ( sa_env_write ) >"$T/ra.txt" 2>&1; unset 'SA_SET[REDDIT_APP_CLIENT_ID]' 'SA_SET[REDDIT_APP_USER_AGENT]' 'SA_SET[REDDIT_APP_HEADERS]'
has "$E" "^REDDIT_APP_CLIENT_ID='CID-geheim-123'\$" && has "$E" "^REDDIT_APP_HEADERS='\{\"X-A\":\"kopf-geheim-9\"\}'\$" && [ "$(stat -c %a "$E")" = 600 ]; t $(( $? == 0 )) "reddit-app: Zugänge nur in der 0600-Datei"
! grep -q -e 'CID-geheim-123' -e 'kopf-geheim-9' "$OUT" "$LOG" "$T/ra.txt"; t $(( $? == 0 )) "reddit-app: Werte weder auf dem Bildschirm noch in Befehlszeilen"
( ARGS=(reddit-app status); cmd_socialapi ) > "$T/ra.txt" 2>&1; grep -q 'reddit-app: besitzerin' "$T/ra.txt" && ! grep -q -e 'CID-geheim-123' -e 'kopf-geheim-9' "$T/ra.txt"; t $(( $? == 0 )) "reddit-app status zeigt den Modus, nie die Zugänge"
( sa_env_write ) >/dev/null 2>&1; has "$E" "^REDDIT_APP_CLIENT_ID='CID-geheim-123'\$"; t $(( $? == 0 )) "reddit-app: Zugänge bleiben beim Neuschreiben"
R=$(set -a; . "$E"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load().redditApp;console.log([c.mode,c.clientId,c.userAgent,JSON.stringify(c.headers)].join(" "))' "$SA_DIR" 2>&1); is "$R" 'besitzerin CID-geheim-123 UA-test/1 {"X-A":"kopf-geheim-9"}' "Dienst liest die Reddit-App-Einstellungen"
[[ " $(sa_source_ids) " == *" reddit-app "* ]]; t $(( $? == 0 )) "reddit-app: Befehl eingetragen (Quellen-Tabelle)"
( ARGS=(reddit-app aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDIT_APP='aus'\$"; t $(( $? == 0 )) "reddit-app aus"

# ---- reddit: erste Beiträge über den Webcache, Schlüssel nur über stdin, nie auf Bildschirm/Befehlszeile; --nsfw nur mit Absicht
: > "$LOG"; ( ARGS=(reddit VRChat neu); cmd_socialapi ) > "$T/reddit.txt" 2>&1
grep -q 'Hallo Welt' "$T/reddit.txt" && grep -q 'u/u1 · 42 Punkte · https://www.reddit.com/r/VRChat/comments/abc/x/' "$T/reddit.txt"; t $(( $? == 0 )) "reddit: Titel, Autorin, Punkte, Link"
grep -q '/v1/reddit/bulk/VRChat/new?nsfw=0&limit=10' "$LOG"; t $(( $? == 0 )) "reddit: Standard ohne 18+ (nsfw=0), neu → new"
grep -q "Authorization: Bearer $O" "$T/curl.cfg" && ! grep -qF "$O" "$LOG" "$T/reddit.txt"; t $(( $? == 0 )) "reddit: Besitzerin-Schlüssel nur über stdin (curl -K -), nicht in Befehlszeile oder Ausgabe"
: > "$LOG"; ( ARGS=(reddit r/VRChat top --nsfw); cmd_socialapi ) >/dev/null 2>&1
grep -q '/v1/reddit/bulk/VRChat/top?nsfw=1&limit=10' "$LOG"; t $(( $? == 0 )) "reddit: --nsfw → nsfw=1, r/-Vorsatz entfernt"
: > "$OUT"; ( ARGS=(reddit "a;b"); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode socialapi reddit'; t $(( $? == 0 )) "reddit: ungültiger Name abgelehnt"
REDDIT_REPLY='{"ok":false,"error":{"code":"provider_not_configured"}}'; ( ARGS=(reddit VRChat); cmd_socialapi ) > "$T/reddit.txt" 2>&1; grep -q 'keine Quelle eingerichtet' "$T/reddit.txt"; t $(( $? == 0 )) "reddit: Fehler des Dienstes auf Deutsch"
root_grep -q 'reddit @SA_QUELLEN@' && root_grep -q '"neu hot top --nsfw"'; t $(( $? == 0 )) "reddit: Vervollständigung"

# ---- einheitlicher Befehl je Quelle: ghostnode socialapi <quelle> an|aus|besitzerin|alle|status (Tabelle SA_SOURCES steuert alles)
for q in arcticshift fxtwitter x redgifs pixiv nitter openrss reddit-direkt reddit-app redditapis; do sa_source_row "$q"; t $(( $? == 0 )) "Quellen-Tabelle kennt $q"; done
sa_source_row quatsch; t $(( $? != 0 )) "unbekannte Quelle: nicht in der Tabelle"
has "$E" "^SOCIALAPI_REDGIFS='alle'\$" && has "$E" "^SOCIALAPI_FXTWITTER='besitzerin'\$" && has "$E" "^SOCIALAPI_PIXIV='aus'\$"; t $(( $? == 0 )) "Vorgaben: redgifs alle (offiziell), fxtwitter besitzerin (Grauzone), pixiv aus"
: > "$LOG"; ( ARGS=(redgifs aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDGIFS='aus'\$" && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "redgifs aus → Dienst neu gestartet"
( ARGS=(redgifs an); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDGIFS='alle'\$"; t $(( $? == 0 )) "redgifs an = Vorgabe alle"
( ARGS=(redgifs besitzerin); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDGIFS='besitzerin'\$"; t $(( $? == 0 )) "redgifs besitzerin"
( ARGS=(fxtwitter an); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_FXTWITTER='besitzerin'\$"; t $(( $? == 0 )) "fxtwitter an = besitzerin (Grauzone)"
( ARGS=(fxtwitter alle); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_FXTWITTER='alle'\$"; t $(( $? == 0 )) "fxtwitter alle (ausdrücklich)"
( ARGS=(fxtwitter aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_FXTWITTER='aus'\$"; t $(( $? == 0 )) "fxtwitter aus"
has "$E" "^SOCIALAPI_X='besitzerin'\$"; t $(( $? == 0 )) "x (offizielle API, kostet Geld): Vorgabe besitzerin"
( ARGS=(x alle); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_X='alle'\$"; t $(( $? == 0 )) "x alle (offiziell – erlaubt)"
( ARGS=(x an); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_X='besitzerin'\$"; t $(( $? == 0 )) "x an = besitzerin"
( ARGS=(pixiv an); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_PIXIV='besitzerin'\$"; t $(( $? == 0 )) "pixiv an = besitzerin"
: > "$OUT"; ( ARGS=(pixiv alle); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE „alle“ gibt es nicht für pixiv' && has "$E" "^SOCIALAPI_PIXIV='besitzerin'\$"; t $(( $? == 0 )) "pixiv alle: abgelehnt"
: > "$OUT"; ( ARGS=(openrss alle); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE „alle“ gibt es nicht'; t $(( $? == 0 )) "openrss alle: abgelehnt"
( ARGS=(openrss aus); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_REDDIT_OPENRSS='aus'\$"; t $(( $? == 0 )) "openrss aus (gleicher Befehl für die alte Variable)"
( ARGS=(redgifs status); cmd_socialapi ) > "$T/rg.txt" 2>&1; grep -q 'redgifs: besitzerin' "$T/rg.txt"; t $(( $? == 0 )) "redgifs status zeigt die Freigabe"
: > "$OUT"; ( ARGS=(redgifs quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode socialapi redgifs' && has "$E" "^SOCIALAPI_REDGIFS='besitzerin'\$"; t $(( $? == 0 )) "redgifs: ungültiger Unterbefehl ändert nichts"
# Übernahme alter Werte beim Update: SOCIALAPI_GREY_PIXIV=1 → pixiv besitzerin; „an“ von Hand → Vorgabe; „alle“ ohne Erlaubnis → Wert ohne Eintrag
sed -i "s/^SOCIALAPI_PIXIV='.*'\$/SOCIALAPI_PIXIV=''/; s/^SOCIALAPI_GREY_PIXIV='.*'\$/SOCIALAPI_GREY_PIXIV='1'/; s/^SOCIALAPI_ARCTICSHIFT='.*'\$/SOCIALAPI_ARCTICSHIFT='an'/; s/^SOCIALAPI_REDDIT_DIREKT='.*'\$/SOCIALAPI_REDDIT_DIREKT='alle'/; s/^SOCIALAPI_REDGIFS='.*'\$/SOCIALAPI_REDGIFS='irgendwas'/" "$E"
( sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_PIXIV='besitzerin'\$" && has "$E" "^SOCIALAPI_ARCTICSHIFT='besitzerin'\$" && has "$E" "^SOCIALAPI_REDDIT_DIREKT='aus'\$" && has "$E" "^SOCIALAPI_REDGIFS='alle'\$"; t $(( $? == 0 )) "Übernahme: GREY_PIXIV → pixiv besitzerin, an → Vorgabe, verbotenes alle → aus, Unsinn → Vorgabe"
sed -i "/^SOCIALAPI_ARCTICSHIFT=/d; /^SOCIALAPI_REDGIFS=/d; /^SOCIALAPI_FXTWITTER=/d" "$E"; ( sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_ARCTICSHIFT='besitzerin'\$" && has "$E" "^SOCIALAPI_REDGIFS='alle'\$" && has "$E" "^SOCIALAPI_FXTWITTER='besitzerin'\$"; t $(( $? == 0 )) "Update einer alten Datei ohne die neuen Variablen: Vorgaben werden ergänzt"
R=$(set -a; . "$E"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load();console.log([c.arcticshift.mode,c.redgifs.mode,c.fxtwitter.mode,c.pixiv.mode,c.x.mode].join(" "))' "$SA_DIR" 2>&1)
is "$R" "besitzerin alle besitzerin besitzerin besitzerin" "Dienst liest die Freigaben aller Quellen"
# Hilfe und Vervollständigung aus der Tabelle
eval "$(root_func show_help)"
show_help > "$T/help.txt" 2>&1; grep -q 'redgifs .*RedGIFs (offizielle API' "$T/help.txt" && grep -q 'pixiv .*kein „alle“' "$T/help.txt" && grep -q 'fxtwitter konto <name>' "$T/help.txt"; t $(( $? == 0 )) "Hilfe listet jede Quelle aus der Tabelle"
grep -q 'sed -i "s/@SA_QUELLEN@/$(sa_source_ids' "$RSRC" && [ "$(root_grep -c '@SA_QUELLEN@')" -ge 3 ]; t $(( $? == 0 )) "Vervollständigung: Platzhalter wird beim Anlegen aus der Tabelle gefüllt"
CF=$T/compl.sh; sed -n "/cat > \/etc\/bash_completion.d\/ghostnode <<'EOF'/,/^EOF\$/p" "$RSRC" | sed '1d;$d' | sed "s/@SA_QUELLEN@/$(sa_source_ids | sed 's/ *$//')/g" > "$CF"
( . "$CF"; COMP_WORDS=(ghostnode socialapi re); COMP_CWORD=2; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c1.txt" 2>/dev/null
( . "$CF"; COMP_WORDS=(ghostnode socialapi redgifs s); COMP_CWORD=3; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c2.txt" 2>/dev/null
( . "$CF"; COMP_WORDS=(ghostnode socialapi pixiv a); COMP_CWORD=3; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c3.txt" 2>/dev/null
( . "$CF"; COMP_WORDS=(ghostnode socialapi fxtwitter a); COMP_CWORD=3; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c4.txt" 2>/dev/null
( . "$CF"; COMP_WORDS=(ghostnode socialapi pixiv z); COMP_CWORD=3; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c5.txt" 2>/dev/null
grep -q 'redgifs' "$T/c1.txt" && grep -q 'reddit-app' "$T/c1.txt" && grep -q 'suche' "$T/c2.txt" && grep -q 'status' "$T/c2.txt" && grep -qx 'an aus' "$T/c3.txt" && grep -q 'an aus alle' "$T/c4.txt" && grep -qx 'zugang' "$T/c5.txt"; t $(( $? == 0 )) "Vervollständigung: Quellen und an|aus|besitzerin|alle|status (+ suche … bei redgifs; pixiv ohne alle, mit zugang)"

# ---- redgifs/fxtwitter: kompakte Listen über den Besitzerin-Schlüssel (nur stdin), keine Downloads
SRC_REPLY='{"ok":true,"items":[{"id":"alphabeta","url":"https://www.redgifs.com/watch/alphabeta","title":"","description":"Tanz","author":{"handle":"anna_x"},"nsfw":true,"tags":["Dance","Cute"],"media":[{"type":"video","url":"https://media.redgifs.com/a.mp4","duration":12.5}]}],"cursor":"2"}'
: > "$LOG"; ( ARGS=(redgifs suche fox dance --sort=top7 --seite=2); cmd_socialapi ) > "$T/rs.txt" 2>&1
grep -q '/v1/redgifs/search?q=fox%20dance&adult=1&limit=20&sort=top7&cursor=2' "$LOG" && grep -q 'anna_x · ▶ Video 13 s · Dance, Cute · https://www.redgifs.com/watch/alphabeta' "$T/rs.txt" && grep -q -- '--seite=2' "$T/rs.txt"; t $(( $? == 0 )) "redgifs suche: Sortierung, Seite, kompakte Zeile"
grep -q "Authorization: Bearer $O" "$T/curl.cfg" && ! grep -qF "$O" "$LOG" "$T/rs.txt"; t $(( $? == 0 )) "redgifs: Besitzerin-Schlüssel nur über stdin"
: > "$OUT"; ( ARGS=(redgifs suche x --sort=quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Sortierung'; t $(( $? == 0 )) "redgifs suche: ungültige Sortierung abgelehnt"
: > "$LOG"; ( ARGS=(redgifs gif "https://www.redgifs.com/watch/AlphaBeta?x=1"); cmd_socialapi ) >/dev/null 2>&1; grep -q '/v1/redgifs/post/alphabeta?adult=1' "$LOG"; t $(( $? == 0 )) "redgifs gif: Adresse → ID"
: > "$OUT"; ( ARGS=(redgifs gif "a;b"); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode socialapi redgifs gif'; t $(( $? == 0 )) "redgifs gif: ungültige ID abgelehnt"
: > "$LOG"; ( ARGS=(redgifs creator anna_x); cmd_socialapi ) >/dev/null 2>&1; grep -q '/v1/redgifs/user/anna_x?adult=1' "$LOG" && grep -q '/v1/redgifs/feed/anna_x?adult=1&limit=20&sort=latest' "$LOG"; t $(( $? == 0 )) "redgifs creator: Profil + Beiträge"
SRC_REPLY='{"ok":true,"items":[{"value":"Amateur","followers":10},{"value":"Ass","followers":9}]}'; ( ARGS=(redgifs tags); cmd_socialapi ) > "$T/rt.txt" 2>&1; grep -q 'Amateur (10) · Ass (9)' "$T/rt.txt"; t $(( $? == 0 )) "redgifs tags"
SRC_REPLY='{"ok":false,"error":{"code":"grauzone_only"}}'; : > "$LOG"; ( ARGS=(fxtwitter konto @NASA); cmd_socialapi ) > "$T/fx.txt" 2>&1
grep -q '/v1/fxtwitter/user/NASA?adult=0' "$LOG" && grep -q '/v1/fxtwitter/feed/NASA?adult=0&limit=20' "$LOG" && grep -q 'Zugang darf diese Quelle nicht nutzen' "$T/fx.txt"; t $(( $? == 0 )) "fxtwitter konto: ohne 18+ (Vorgabe), Fehler auf Deutsch"
: > "$LOG"; ( ARGS=(fxtwitter post "https://x.com/NASA/status/2128932216101060786?s=20" --nsfw); cmd_socialapi ) >/dev/null 2>&1; grep -q '/v1/fxtwitter/post/2128932216101060786?adult=1' "$LOG"; t $(( $? == 0 )) "fxtwitter post: Adresse → ID, --nsfw mit Absicht"
: > "$OUT"; ( ARGS=(fxtwitter konto "a b c d e f g h"); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode socialapi fxtwitter konto'; t $(( $? == 0 )) "fxtwitter konto: ungültiger Name abgelehnt"

# ---- Pixiv-Login (Grauzone, nur Besitzerin): nur unsichtbar im Terminal oder über stdin, Datei 0600 root, nie auf Bildschirm/Befehlszeile
PX=$CONF_DIR/socialapi-pixiv.env; PXV='4711_AbCdEfGhIjKlMnOpQrStUv12'
: > "$OUT"; ( ARGS=(pixiv zugang); cmd_socialapi ) </dev/null >/dev/null 2>&1; has "$OUT" 'DIE Bitte direkt im Terminal' && [ ! -e "$PX" ]; t $(( $? == 0 )) "pixiv zugang: ohne Terminal und ohne --stdin abgelehnt"
( ARGS=(pixiv aus); cmd_socialapi ) >/dev/null 2>&1
: > "$OUT"; : > "$LOG"; ( ARGS=(pixiv zugang --stdin); cmd_socialapi ) <<<"PHPSESSID=$PXV" > "$T/px.txt" 2>&1
has "$PX" "^PIXIV_PHPSESSID='$PXV'\$" && [ "$(stat -c %a "$PX")" = 600 ] && has "$LOG" "^chown root:root $PX\$" && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "pixiv zugang --stdin: gespeichert (0600 root, „PHPSESSID=“ entfernt), Dienst neu gestartet"
! grep -qF "${PXV#*_}" "$T/px.txt" "$OUT" "$LOG" "$E"; t $(( $? == 0 )) "pixiv zugang: Wert weder auf dem Bildschirm noch in Befehlszeilen noch in socialapi.env"
has "$OUT" 'WARN Pixiv ist noch aus'; t $(( $? == 0 )) "pixiv zugang: Hinweis, wenn Pixiv noch aus ist"
# Kopierfehler: ganze Cookie-Zeile mit Anführungszeichen → nur PHPSESSID daraus; falsches Cookie → genaue Erklärung, nichts gespeichert
cp "$PX" "$T/px.keep"; rm -f "$PX"; : > "$OUT"; ( ARGS=(pixiv zugang --stdin); cmd_socialapi ) <<<"Cookie: first_visit=1; \"PHPSESSID=$PXV\"; device_token=abc" >/dev/null 2>&1
has "$PX" "^PIXIV_PHPSESSID='$PXV'\$"; t $(( $? == 0 )) "pixiv zugang: ganze Cookie-Zeile → nur PHPSESSID gespeichert"
rm -f "$PX"; : > "$OUT"; ( ARGS=(pixiv zugang --stdin); cmd_socialapi ) <<<"a1b2c3d4e5f6a7b8c9d0e1f2" >/dev/null 2>&1
has "$OUT" 'DIE Das ist kein Pixiv-PHPSESSID' && has "$OUT" 'am Anfang fehlt' && has "$OUT" 'Wert kopieren' && [ ! -e "$PX" ]; t $(( $? == 0 )) "pixiv zugang: anderes Cookie → Erklärung woher, nichts gespeichert"
! grep -qF "a1b2c3d4e5f6" "$OUT"; t $(( $? == 0 )) "pixiv zugang: falscher Wert erscheint nicht in der Meldung"
cp "$T/px.keep" "$PX"
: > "$OUT"; ( ARGS=(pixiv zugang --stdin); cmd_socialapi ) <<<'kein-gueltiger-wert $(id)' >/dev/null 2>&1; has "$OUT" 'DIE Das ist kein Pixiv-PHPSESSID' && has "$PX" "^PIXIV_PHPSESSID='$PXV'\$" && ! grep -q 'kein-gueltiger' "$OUT"; t $(( $? == 0 )) "pixiv zugang: ungültiger Wert abgelehnt, alter Login bleibt, Wert nicht in der Meldung"
( sa_env_write ) >/dev/null 2>&1; has "$PX" "^PIXIV_PHPSESSID='$PXV'\$" && ! has "$E" 'PIXIV_PHPSESSID'; t $(( $? == 0 )) "pixiv: sa_env_write lässt die Login-Datei in Ruhe"

# ---- Nitter (X über Nitter-RSS fremder Instanzen – Grauzone, nur Besitzerin): Vorgabe aus, kein „alle“, Instanzliste geprüft
has "$E" "^SOCIALAPI_NITTER='aus'\$" && has "$E" "^SOCIALAPI_NITTER_INSTANCES=''\$"; t $(( $? == 0 )) "nitter: Vorgabe aus, keine Instanzen"
: > "$OUT"; ( ARGS=(nitter alle); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE „alle“ gibt es nicht für nitter' && has "$E" "^SOCIALAPI_NITTER='aus'\$"; t $(( $? == 0 )) "nitter alle: abgelehnt"
: > "$OUT"; : > "$LOG"; ( ARGS=(nitter instanzen "https://Nitter.Example.org/,b.example" c.example b.example); cmd_socialapi ) > "$T/ni.txt" 2>&1
has "$E" "^SOCIALAPI_NITTER_INSTANCES='nitter.example.org,b.example,c.example'\$" && has "$LOG" '^svc restart ghostnode-socialapi$' && has "$OUT" 'WARN Nitter ist noch aus'; t $(( $? == 0 )) "nitter instanzen: geprüft, klein, ohne https:// und /, doppelte raus, Hinweis „noch aus“"
for bad in "http://a.example" "10.0.0.1" "a.example:8443" "a.example/pfad" "localhost" "x.onion" 'a.example;id' '$(id).example' "a_b.example"; do
    : > "$OUT"; ( ARGS=(nitter instanzen "ok.example,$bad"); cmd_socialapi ) >/dev/null 2>&1
    has "$OUT" 'DIE Nichts gespeichert' && has "$E" "^SOCIALAPI_NITTER_INSTANCES='nitter.example.org,b.example,c.example'\$"; t $(( $? == 0 )) "nitter instanzen: „$bad“ abgelehnt, alte Liste bleibt"
done
: > "$OUT"; ( ARGS=(nitter instanzen "$(seq -s, -f 'n%g.example' 1 11)"); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Nichts gespeichert'; t $(( $? == 0 )) "nitter instanzen: höchstens 10"
( ARGS=(nitter an); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_NITTER='besitzerin'\$"; t $(( $? == 0 )) "nitter an = besitzerin"
( ARGS=(nitter instanzen) ; cmd_socialapi ) > "$T/nl.txt" 2>&1; grep -q 'Nitter-Instanzen: nitter.example.org,b.example,c.example' "$T/nl.txt"; t $(( $? == 0 )) "nitter instanzen ohne Wert: zeigt die Liste"
STATUS_REPLY='{"ok":true,"providers":[{"id":"nitter","label":"X (Nitter)","enabled":true,"grey":true,"access":"besitzerin","hint":"Nitter-RSS","instances":[{"host":"nitter.example.org","state":"ok","last_ok":"2026-12-07T10:00:00.000Z","error":""},{"host":"b.example","state":"zurueckgestellt","last_fail":"2026-12-07T10:01:00.000Z","error":"http_403","retry_after":540}]}]}'
( ARGS=(nitter status); cmd_socialapi ) > "$T/ns.txt" 2>&1; STATUS_REPLY=
grep -q 'nitter: besitzerin' "$T/ns.txt" && grep -q 'nitter.example.org: ok · letzter Erfolg 2026-12-07T10:00:00.000Z' "$T/ns.txt" && grep -q 'b.example: zurueckgestellt · letzter Fehler 2026-12-07T10:01:00.000Z (http_403) · wieder in 9 min' "$T/ns.txt"; t $(( $? == 0 )) "nitter status: Freigabe + je Instanz letzter Erfolg/Fehler"
R=$(set -a; . "$E"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load();console.log(c.nitter.mode+" "+c.nitter.instances.join(","))' "$SA_DIR" 2>&1)
is "$R" "besitzerin nitter.example.org,b.example,c.example" "Dienst liest Nitter-Freigabe und Instanzen"
( ARGS=(nitter instanzen loeschen); cmd_socialapi ) >/dev/null 2>&1; has "$E" "^SOCIALAPI_NITTER_INSTANCES=''\$"; t $(( $? == 0 )) "nitter instanzen loeschen"
( . "$CF"; COMP_WORDS=(ghostnode socialapi nitter i); COMP_CWORD=3; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c6.txt" 2>/dev/null; grep -qx 'instanzen' "$T/c6.txt"; t $(( $? == 0 )) "Vervollständigung: nitter instanzen"
( . "$CF"; COMP_WORDS=(ghostnode socialapi nitter a); COMP_CWORD=3; _ghostnode; echo "${COMPREPLY[*]}" ) > "$T/c7.txt" 2>/dev/null; grep -qx 'an aus' "$T/c7.txt"; t $(( $? == 0 )) "Vervollständigung: nitter ohne „alle“"
grep -q 'nitter instanzen a.example,b.example' "$T/help.txt"; t $(( $? == 0 )) "Hilfe nennt nitter instanzen"
( ARGS=(pixiv besitzerin); cmd_socialapi ) >/dev/null 2>&1
R=$(set -a; . "$E"; . "$PX"; set +a; node -e 'const c=require(process.argv[1]+"/lib/config").load().pixiv;console.log([c.mode,c.session.length>0,c.intervalMs].join(" "))' "$SA_DIR" 2>&1); is "$R" "besitzerin true 2000" "Dienst liest Pixiv-Schalter und Login (zwei Dateien)"
: > "$OUT"; ( ARGS=(pixiv alle); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE „alle“ gibt es nicht für pixiv' && has "$E" "^SOCIALAPI_PIXIV='besitzerin'\$"; t $(( $? == 0 )) "pixiv: „alle“ bleibt unmöglich"
: > "$OUT"; ( ARGS=(pixiv zugang quatsch); cmd_socialapi ) >/dev/null 2>&1; has "$OUT" 'DIE Aufruf: ghostnode socialapi pixiv zugang'; t $(( $? == 0 )) "pixiv zugang: unbekannter Zusatz → Hilfe"
grep -q 'pixiv zugang \[--stdin\] | pixiv zugang loeschen' "$RSRC"; t $(( $? == 0 )) "Hilfe nennt pixiv zugang"
: > "$LOG"; ( ARGS=(pixiv zugang loeschen); cmd_socialapi ) >/dev/null 2>&1; [ ! -e "$PX" ] && has "$LOG" '^svc restart ghostnode-socialapi$'; t $(( $? == 0 )) "pixiv zugang loeschen: Datei weg, Dienst neu gestartet"
( ARGS=(pixiv zugang --stdin); cmd_socialapi ) <<<"$PXV" >/dev/null 2>&1

# ---- GhostStrip (18+, Darkroom) nie eine Quelle: Sperrliste aus darkroom.conf + darkroom-tor.env, fail closed, GhostPictures nie auf den Darkroom
DRC=$CONF_DIR/darkroom.conf; DRT=$CONF_DIR/darkroom-tor.env; PXC=$CONF_DIR/pixelfed.conf
printf "PXF_HOST='Bilder18.Example.org'\n" > "$DRC"; printf "DR_HOST='tor18.example.org'\n" > "$DRT"
sed -i "/^SOCIALAPI_GHOSTPICTURES_HOST=/d" "$E"; printf "PXF_HOST='cdn.bilder18.example.org'\n" > "$PXC"
( DR_PXF_CONF=$DRC DR_TOR_ENV=$DRT PXF_CONF=$PXC; sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_DENY_HOSTS='bilder18\.example\.org,tor18\.example\.org'\$" && has "$E" "^SOCIALAPI_GHOSTPICTURES_HOST=''\$"; t $(( $? == 0 )) "Darkroom-Rechner (auch Tor) gesperrt; GhostPictures auf einem Unter-Rechner davon wird ausgeschaltet"
printf "PXF_INSTALLED='1'\n" > "$DRC"; printf "PXF_HOST='pixel.example.org'\n" > "$PXC"; : > "$OUT"
( DR_PXF_CONF=$DRC DR_TOR_ENV=$T/fehlt.env PXF_CONF=$PXC DOMAIN=example.org; sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_DENY_HOSTS='darkroom\.example\.org'\$" && has "$E" "^SOCIALAPI_GHOSTPICTURES_HOST=''\$" && has "$OUT" 'GhostPictures bleibt aus'; t $(( $? == 0 )) "Darkroom ohne lesbaren Rechner: fail closed (GhostPictures aus, Vorgabe-Rechner gesperrt)"
rm -f "$DRC" "$DRT"
( DR_PXF_CONF=$DRC DR_TOR_ENV=$DRT PXF_CONF=$PXC; sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_GHOSTPICTURES_HOST='pixel\.example\.org'\$" && has "$E" "^SOCIALAPI_DENY_HOSTS=''\$"; t $(( $? == 0 )) "ohne Darkroom: GhostPictures aus pixelfed.conf"
printf "SOCIALAPI_GHOSTSOCIALS_TOKEN='GS-geheim-1234567890'\nSOCIALAPI_GHOSTPICTURES='0'\n" >> "$E"; ( sa_env_write ) >/dev/null 2>&1
has "$E" "^SOCIALAPI_GHOSTSOCIALS_TOKEN='GS-geheim-1234567890'\$" && has "$E" "^SOCIALAPI_GHOSTPICTURES='0'\$" && [ "$(stat -c %a "$E")" = 600 ]; t $(( $? == 0 )) "GhostSocials-Token und Schalter bleiben beim Neuschreiben (0600)"
rm -f "$PXC"
# ---- remove: Dienst, Code, Zwischenspeicher, Schlüssel der Aufrufer weg – Zugänge bleiben
touch "$SA_DATA/cache.sqlite" "$SA_DATA/panic.json"; : > "$LOG"
( sa_remove ) >/dev/null 2>&1
[ ! -e "$SA_DIR" ] && [ ! -e "$CONF_DIR/socialapi-web.env" ] && [ ! -e "$CONF_DIR/socialapi-bot.env" ] && [ ! -e "$SA_DATA/cache.sqlite" ]; t $(( $? == 0 )) "remove: Code, Schlüssel der Aufrufer und Zwischenspeicher entfernt"
[ -f "$E" ] && [ -f "$SA_DATA/panic.json" ] && has "$E" "^YOUTUBE_API_KEY='YT-von-hand'\$" && [ -f "$PX" ]; t $(( $? == 0 )) "remove: Zugänge (auch Pixiv-Login) und Not-Aus-Merker bleiben"
has "$LOG" '^systemctl disable --now ghostnode-socialapi$'; t $(( $? == 0 )) "remove: Dienst gestoppt und abgeschaltet"
: > "$OUT"; ( SA_DIR=$T/opt/irgendwas; sa_remove ) >/dev/null 2>&1; has "$OUT" 'DIE Ordner unklar'; t $(( $? == 0 )) "remove: löscht nur den eigenen Ordner"
: > "$OUT"; ( sa_update ) >/dev/null 2>&1; has "$OUT" 'WARN GhostSocial API ist nicht eingerichtet'; t $(( $? == 0 )) "update ohne Einrichtung: Hinweis statt Fehler im Code"

# 2.11: Bot-Schlüssel für die Besitzerin nur mit gültiger Discord-ID; der Bot-Dienst lädt die GhostSocial-API-Datei
root_grep -q 'sa_client BOTOWNER read,adult,grauzone "$SA_BOT_ENV" SOCIALAPI_OWNER_KEY' && grep -qF "OWNER_ID=''; SOCIALAPI_CLIENT_BOTOWNER=''" "$RSRC"; t $(( $? == 0 )) "Bot: Besitzer-Schlüssel nur mit OWNER_ID, sonst kein Eintrag"
root_grep -q 'gn-bot "$dir/data" "$CONF_DIR/socialapi-bot.env"' && root_grep -q '^${8:+EnvironmentFile=-$8}$'; t $(( $? == 0 )) "Bot-Dienst lädt socialapi-bot.env (optional)"

echo "socialapi_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
