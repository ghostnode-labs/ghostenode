#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2218   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die optionale Mastodon-Rolle in server/ghostnode-root.sh (Block „gn-mastodon“) – nur mit Mocks:
# kein Docker, kein Netz, keine Dienste; alle Pfade zeigen in einen Wegwerf-Ordner. Aufruf: bash tools/tests/mastodon_root_test.sh
# (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen (+ feste Abbilder, rand, save_kv), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(sed -n '/^MSTDN_VERSION=/p; /^MSTDN_IMAGE=/p; /^MSTDN_STREAMING_IMAGE=/p; /^MSTDN_PG_IMAGE=/p; /^MSTDN_KV_IMAGE=/p; /^rand() {/p; /^save_kv() {/,/^}/p' "$RSRC")"
eval "$(root_block mastodon)"
declare -F mstdn_install mstdn_compose_yml mstdn_env_ensure mstdn_nginx_conf mstdn_remove cmd_mastodon >/dev/null; t $(( $? == 0 )) "gn-mastodon-Block gefunden"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
svc() { echo "SVC $*" >> "$OUT"; }
WANT="web db"; want() { [[ " $WANT " == *" $1 "* ]]; }
DOMAIN=example.org; APP_USER=ghostnode; HAS_SYSTEMD=0; YES=0; NO_TLS=1; c_b=; c_0=
MSTDN_COMPOSE_DIR=$T/opt/mastodon; MSTDN_DATA=$T/var/lib/ghostnode-mastodon; MSTDN_STATE=$T/var/lib/ghostnode/mastodon.json; MSTDN_LOG=$T/mastodon.log
MSTDN_UNIT_DIR=$T/systemd; MSTDN_NGINX_DIR=$T/nginx; MSTDN_CRON_FILE=$T/cron.d/ghostnode-mastodon; MSTDN_PFLEGE=$T/sbin/pflege; MSTDN_BACKUP_BIN=$T/sbin/ghostnode-backup
mkdir -p "$MSTDN_UNIT_DIR" "$MSTDN_NGINX_DIR/sites-available" "$MSTDN_NGINX_DIR/sites-enabled" "$T/cron.d" "$T/sbin"
DC_LOG=$T/dc.log; : > "$DC_LOG"
mstdn_dc() { echo "DC $*" >> "$DC_LOG"; return 0; }   # Docker Compose: nur protokollieren
mstdn_load

# ---- feste Abbilder: Tag + Digest, Installation verweigert bei Platzhalter
mstdn_pins_ok 2>/dev/null; t $(( $? == 0 )) "eingetragene Abbilder: Tag + sha256-Digest, passend zu MSTDN_VERSION"
[[ "$MSTDN_VERSION" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; t $(( $? == 0 )) "MSTDN_VERSION ist eine stabile Version (kein rc/beta)"
[[ "$MSTDN_KV_IMAGE" == */valkey/valkey:* ]]; t $(( $? == 0 )) "Cache: Valkey (BSD-3-Clause), nicht Redis ≥ 7.4 (RSALv2/SSPL)"
( MSTDN_IMAGE="ghcr.io/mastodon/mastodon:v4.7.6@sha256:TODO"; mstdn_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Platzhalter „TODO“ im Digest → abgelehnt"
( MSTDN_PG_IMAGE="docker.io/library/postgres:17-alpine"; mstdn_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Abbild ohne Digest → abgelehnt"
( MSTDN_STREAMING_IMAGE="ghcr.io/mastodon/mastodon-streaming:v4.6.0@sha256:$(printf 'a%.0s' {1..64})"; mstdn_pins_ok 2>/dev/null ); t $(( $? != 0 )) "Streaming-Abbild mit anderer Version → abgelehnt"
: > "$OUT"; ( MSTDN_KV_IMAGE=TODO; mstdn_preflight ) 2>/dev/null; rc=$?
t $(( rc != 0 )) "install (preflight) bricht bei TODO-Pin ab"
grep -q '^DIE Mastodon-Abbilder sind nicht fest eingetragen' "$OUT" && [ ! -e "$MSTDN_ENV" ] && [ ! -e "$MSTDN_CONF" ]; t $(( $? == 0 )) "… mit Hinweis, ohne Dateien anzulegen"
( MSTDN_HOST=example.org; mstdn_preflight ) >/dev/null 2>&1; t $(( $? != 0 )) "Hauptdomain als Mastodon-Adresse abgelehnt (WebFinger/ap.php der Webseite)"
mstdn_host_ok social.example.org && ! mstdn_host_ok 'social.example.org;rm' && ! mstdn_host_ok 'Social..x' && ! mstdn_host_ok www.example.org; t $(( $? == 0 )) "Adresse: nur gültige Subdomain"

# ---- Docker Compose: nur 127.0.0.1, feste Abbilder, Geheimnisse getrennt
Y=$(mstdn_compose_yml)
is "$(grep -c '^ *- .*:[0-9]*:[0-9]*'"'"'*$' <<<"$Y")" "2" "Compose: genau zwei veröffentlichte Ports (Web, Streaming)"
! grep -E "^ *- '?[0-9]" <<<"$Y" | grep -vqE "^ *- '127\.0\.0\.1:"; t $(( $? == 0 )) "Compose: alle Ports nur an 127.0.0.1"
grep -qx "      - '127.0.0.1:18095:3000'" <<<"$Y" && grep -qx "      - '127.0.0.1:18096:4000'" <<<"$Y"; t $(( $? == 0 )) "Compose: Web 18095, Streaming 18096"
[ "$(grep -c '^      - "example.org:host-gateway"$' <<<"$Y")" = 2 ] && [ "$(grep -c '^    extra_hosts:$' <<<"$Y")" = 2 ]; t $(( $? == 0 )) "Compose: Web + Sidekiq erreichen die Webseite über den Host (OIDC beim Start, kein Hairpin)"
Y2=$(MSTDN_MAIL_HOSTS=$'\n    extra_hosts:\n      - "mail.example.org:172.22.1.253"' mstdn_compose_yml)
[ "$(grep -c '^    extra_hosts:$' <<<"$Y2")" = 2 ] && [ "$(grep -c 'example.org:host-gateway' <<<"$Y2")" = 2 ] && [ "$(grep -c 'mail.example.org:172' <<<"$Y2")" = 2 ]; t $(( $? == 0 )) "Compose mit Mailcow: ein extra_hosts-Block mit beiden Einträgen"
! grep -q '0\.0\.0\.0\|network_mode: *host\|privileged' <<<"$Y"; t $(( $? == 0 )) "Compose: kein 0.0.0.0, kein Host-Netz, nicht privilegiert"
is "$(grep -c '^    image: ' <<<"$Y")" "5" "Compose: fünf Dienste mit Abbild"
is "$(grep '^    image: ' <<<"$Y" | grep -cE '@sha256:[0-9a-f]{64}$')" "5" "Compose: jedes Abbild mit Digest"
grep -qx "    image: $MSTDN_IMAGE" <<<"$Y" && grep -qx "    image: $MSTDN_STREAMING_IMAGE" <<<"$Y"; t $(( $? == 0 )) "Compose: Mastodon-Abbilder aus den festen Werten"
db=$(awk '/^  db:/{f=1;next} /^  [a-z]+:/{f=0} f' <<<"$Y"); kv=$(awk '/^  redis:/{f=1;next} /^  [a-z]+:/{f=0} f' <<<"$Y")
grep -q "env_file: $MSTDN_DB_ENV" <<<"$db" && ! grep -q "$MSTDN_ENV\$" <<<"$db"; t $(( $? == 0 )) "Compose: PostgreSQL bekommt nur mastodon-db.env (nicht die übrigen Geheimnisse)"
grep -q 'aliases: \[mstdn-db\]' <<<"$db" && grep -q 'aliases: \[mstdn-redis\]' <<<"$kv" && ! grep -q 'external_network\|ports' <<<"$db$kv"; t $(( $? == 0 )) "Compose: Datenbank + Valkey nur im internen Netz (eindeutige Namen mstdn-db/mstdn-redis), ohne Ports"
grep -A1 '^  internal_network:' <<<"$Y" | grep -q 'internal: true'; t $(( $? == 0 )) "Compose: internes Netz ohne Ausgang"
is "$(grep -E '^      - /' <<<"$Y" | grep -vc "^      - $MSTDN_DATA/")" "0" "Compose: alle Volumes unter $MSTDN_DATA (bleiben bei update)"
grep -q "^      - $MSTDN_DATA/postgres17:/var/lib/postgresql/data\$" <<<"$Y"; t $(( $? == 0 )) "Compose: Datenbank-Ordner je Hauptversion (postgres17)"
grep -qx "name: $MSTDN_PROJECT" <<<"$Y"; t $(( $? == 0 )) "Compose: eigenes Projekt ghostnode-mastodon"

# ---- nginx: Streaming/WebSocket, HTTPS, kein Klartext-HTTP
N1=$(mstdn_nginx_conf 1); N0=$(mstdn_nginx_conf 0)
http1=$(awk '/^server \{/{n++} n==1' <<<"$N1"); https1=$(awk '/^server \{/{n++} n==2' <<<"$N1")
grep -q 'listen 80;' <<<"$http1" && ! grep -q 'proxy_pass' <<<"$http1" && grep -q 'return 301 https://' <<<"$http1"; t $(( $? == 0 )) "nginx: Port 80 nur ACME + Umleitung auf HTTPS (kein Proxy über http)"
! grep -q 'proxy_pass\|listen 443' <<<"$N0" && grep -q 'return 503' <<<"$N0"; t $(( $? == 0 )) "nginx ohne Zertifikat: nichts von Mastodon über http erreichbar (503)"
grep -q 'listen 443 ssl;' <<<"$https1" && grep -q 'Strict-Transport-Security "max-age=31536000"' <<<"$https1"; t $(( $? == 0 )) "nginx: HTTPS mit HSTS"
st=$(awk '/location \^~ \/api\/v1\/streaming/{f=1} f{print} f&&/^    \}/{exit}' <<<"$https1")
grep -q 'proxy_pass http://127.0.0.1:18096;' <<<"$st" && grep -q 'proxy_set_header Upgrade $http_upgrade;' <<<"$st" && grep -q 'proxy_set_header Connection $gn_mstdn_conn;' <<<"$st" && grep -q 'proxy_http_version 1.1;' <<<"$st"
t $(( $? == 0 )) "nginx: /api/v1/streaming → 127.0.0.1:18096 mit WebSocket-Upgrade"
grep -q 'proxy_pass http://127.0.0.1:18095;' <<<"$https1" && grep -q 'X-Forwarded-Proto https' <<<"$https1"; t $(( $? == 0 )) "nginx: Web → 127.0.0.1:18095, X-Forwarded-Proto https"
grep -q 'client_max_body_size 100m;' <<<"$https1"; t $(( $? == 0 )) "nginx: Uploads bis 100 MB (Medien)"
grep -q "^map \$http_upgrade \$gn_mstdn_conn" <<<"$N1"; t $(( $? == 0 )) "nginx: eigener map-Name (keine Kollision mit anderen Blöcken)"
! grep -q 'proxy_pass http://[^1]' <<<"$N1"; t $(( $? == 0 )) "nginx: Ziele nur 127.0.0.1"

# ---- Geheimnisse: 0600, idempotent, nichts auf dem Bildschirm
SMTP_HOST=smtp.example.org SMTP_PORT=587 SMTP_USER=mailer SMTP_PASS='Sm#tp Geh3im!x' SMTP_FROM=noreply@example.org
: > "$OUT"; shown=$(mstdn_env_ensure 2>&1); rc=$?
is "$rc" "0" "mastodon.env angelegt"
is "$(stat -c %a "$MSTDN_ENV")" "600" "mastodon.env chmod 600"
is "$(stat -c %a "$MSTDN_DB_ENV")" "600" "mastodon-db.env chmod 600"
DBP=$(mstdn_env_get DB_PASS); SKB=$(mstdn_env_get SECRET_KEY_BASE)
[ ${#DBP} -ge 32 ] && [[ "$SKB" =~ ^[0-9a-f]{128}$ ]]; t $(( $? == 0 )) "DB-Passwort zufällig (≥ 32), SECRET_KEY_BASE 128 Hex-Zeichen"
grep -qx "POSTGRES_PASSWORD=$DBP" "$MSTDN_DB_ENV" && ! grep -q SECRET_KEY_BASE "$MSTDN_DB_ENV"; t $(( $? == 0 )) "mastodon-db.env: gleiches DB-Passwort, sonst keine Geheimnisse"
grep -qx 'LOCAL_DOMAIN=social.example.org' "$MSTDN_ENV" && grep -qx 'WEB_DOMAIN=social.example.org' "$MSTDN_ENV"; t $(( $? == 0 )) "LOCAL_DOMAIN = WEB_DOMAIN = social.<domain>"
grep -qx 'DB_HOST=mstdn-db' "$MSTDN_ENV" && grep -qx 'REDIS_HOST=mstdn-redis' "$MSTDN_ENV" && grep -qx 'ES_ENABLED=false' "$MSTDN_ENV"; t $(( $? == 0 )) "Datenbank/Valkey über Dienstnamen, ohne Elasticsearch"
grep -qx "SMTP_PASSWORD='Sm#tp Geh3im!x'" "$MSTDN_ENV" && grep -qx 'SMTP_SERVER=smtp.example.org' "$MSTDN_ENV" && grep -qx 'SMTP_ENABLE_STARTTLS=auto' "$MSTDN_ENV"
t $(( $? == 0 )) "Mail: vorhandener SMTP-Zugang übernommen (Sonderzeichen sicher in '…')"
[ "$(mstdn_env_get SMTP_PASSWORD)" = 'Sm#tp Geh3im!x' ]; t $(( $? == 0 )) "mstdn_env_get liest Werte in Anführungszeichen zurück"
! grep -qF -e "$DBP" -e "$SKB" -e 'Geh3im' <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "mstdn_env_ensure: keine Geheimnisse auf dem Bildschirm"
# R5d: private Medien – Geheimnis für die Kurzzeit-Adressen: ≥ 32 Byte Zufall, nur in der Datei, nie angezeigt, nie überschrieben
MSEC=$(mstdn_env_get GHOSTSOZIALS_MEDIA_SECRET)
[[ "$MSEC" =~ ^[0-9a-f]{64}$ ]] && grep -qx 'GHOSTSOZIALS_PRIVATE_MEDIA_ROOT=/mastodon/private_media' "$MSTDN_ENV"; t $(( $? == 0 )) "R5d: GHOSTSOZIALS_MEDIA_SECRET (32 Byte Zufall, 64 Hex) + GHOSTSOZIALS_PRIVATE_MEDIA_ROOT in mastodon.env"
! grep -qF "$MSEC" <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "R5d: Medien-Geheimnis nie auf dem Bildschirm"
! grep -qF "$MSEC" "$MSTDN_DB_ENV"; t $(( $? == 0 )) "R5d: Medien-Geheimnis nicht in mastodon-db.env (PostgreSQL sieht es nie)"
grep -qx 'IP_RETENTION_PERIOD=7776000' "$MSTDN_ENV" && grep -qx 'SESSION_RETENTION_PERIOD=7776000' "$MSTDN_ENV"; t $(( $? == 0 )) "Datenschutz: IP-Adressen und Sitzungen 90 Tage"
cp "$MSTDN_ENV" "$T/env.0"; sed -i 's/^IP_RETENTION_PERIOD=.*/IP_RETENTION_PERIOD=1209600/' "$MSTDN_ENV"; mstdn_env_ensure >/dev/null 2>&1
grep -qx 'IP_RETENTION_PERIOD=1209600' "$MSTDN_ENV" && [ "$(grep -c '^IP_RETENTION_PERIOD=' "$MSTDN_ENV")" = 1 ]; t $(( $? == 0 )) "eigene Aufbewahrungsfrist der Besitzerin bleibt"
cp "$T/env.0" "$MSTDN_ENV"
cp "$MSTDN_ENV" "$T/env.1"; cp "$MSTDN_DB_ENV" "$T/dbenv.1"
SMTP_HOST=anders.example.org; mstdn_env_ensure >/dev/null 2>&1; rc=$?
is "$rc" "1" "zweiter Lauf: unverändert"
cmp -s "$MSTDN_ENV" "$T/env.1" && cmp -s "$MSTDN_DB_ENV" "$T/dbenv.1"; t $(( $? == 0 )) "zweiter Lauf: Geheimnisse und SMTP bleiben (nie überschrieben)"
( MSTDN_HOST=anders.example.org; mstdn_env_ensure ) >/dev/null 2>&1; t $(( $? != 0 )) "andere Adresse bei bestehender LOCAL_DOMAIN → Abbruch (Föderation)"
cmp -s "$MSTDN_ENV" "$T/env.1"; t $(( $? == 0 )) "… und mastodon.env unverändert"
( GN_V="a'b" mstdn_env_line X ) 2>/dev/null; t $(( $? != 0 )) "Wert mit ' wird abgelehnt (keine kaputte env-Datei)"

# von Mastodon erzeugte Schlüssel (Mock der Ausgabe von db:encryption:init und generate_vapid_key)
K1=$(printf 'A%.0s' {1..32}); K2=$(printf 'B%.0s' {1..32}); K3=$(printf 'C%.0s' {1..32}); VP='BPriv_Key-abcdefghijklmnopqrstuv='; VU='BPub_Key-abcdefghijklmnopqrstuvwxyz0123456789='
mstdn_dc() {
    echo "DC $*" >> "$DC_LOG"
    case "$*" in
        *db:encryption:init*) printf '\nAdd the following secret environment variables ...\n\n# Do NOT change these variables once they are set\nACTIVE_RECORD_ENCRYPTION_DETERMINISTIC_KEY=%s\nACTIVE_RECORD_ENCRYPTION_KEY_DERIVATION_SALT=%s\nACTIVE_RECORD_ENCRYPTION_PRIMARY_KEY=%s\n' "$K1" "$K2" "$K3" ;;
        *generate_vapid_key*) printf 'VAPID_PRIVATE_KEY=%s\nVAPID_PUBLIC_KEY=%s\n' "$VP" "$VU" ;;
    esac
    return 0
}
: > "$OUT"; : > "$DC_LOG"; shown=$(mstdn_env_tool_secrets 2>&1)
grep -qx "ACTIVE_RECORD_ENCRYPTION_PRIMARY_KEY=$K3" "$MSTDN_ENV" && grep -qx "ACTIVE_RECORD_ENCRYPTION_DETERMINISTIC_KEY=$K1" "$MSTDN_ENV" && grep -qx "VAPID_PUBLIC_KEY=$VU" "$MSTDN_ENV"
t $(( $? == 0 )) "Verschlüsselungs- und VAPID-Schlüssel aus der Ausgabe von Mastodon übernommen"
grep -q 'run --rm --no-deps -T web bin/rails db:encryption:init' "$DC_LOG"; t $(( $? == 0 )) "db:encryption:init im Wegwerf-Container ohne Datenbank"
! grep -qF -e "$K3" -e "$VP" <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "Schlüssel nie auf dem Bildschirm"
: > "$DC_LOG"; mstdn_env_tool_secrets >/dev/null 2>&1; [ ! -s "$DC_LOG" ]; t $(( $? == 0 )) "zweiter Lauf: keine neuen Schlüssel (kein Container-Aufruf)"
is "$(stat -c %a "$MSTDN_ENV")" "600" "mastodon.env bleibt 0600"
cp "$MSTDN_ENV" "$T/env.2"; sed -i '/^ACTIVE_RECORD_ENCRYPTION/d' "$MSTDN_ENV"
mstdn_dc() { echo "DC $*" >> "$DC_LOG"; echo "irgendwas"; return 0; }
( mstdn_env_tool_secrets ) >/dev/null 2>&1; t $(( $? != 0 )) "unerwartete Ausgabe → Abbruch statt halber Schlüssel"
! grep -q '^ACTIVE_RECORD_ENCRYPTION' "$MSTDN_ENV"; t $(( $? == 0 )) "… und nichts gespeichert"
cp "$T/env.2" "$MSTDN_ENV"; chmod 600 "$MSTDN_ENV"
mstdn_dc() { echo "DC $*" >> "$DC_LOG"; return 0; }

# OIDC-Zeilen: veränderlich, alles andere bleibt
mstdn_env_put OIDC_CLIENT_ID gnc_0123456789abcdef01234567; rc=$?
mstdn_env_put OIDC_CLIENT_ID gnc_0123456789abcdef01234567; rc2=$?
is "$rc/$rc2" "0/1" "mstdn_env_put: setzt, zweiter Lauf ohne Änderung"
mstdn_env_put OIDC_CLIENT_ID gnc_ffffffffffffffffffffffff; is "$(grep -c '^OIDC_CLIENT_ID=' "$MSTDN_ENV")" "1" "mstdn_env_put: ersetzt die Zeile (keine doppelten)"
grep -qx "SECRET_KEY_BASE=$SKB" "$MSTDN_ENV" && is "$(stat -c %a "$MSTDN_ENV")" "600" "mstdn_env_put: übrige Zeilen bleiben, 0600"
mstdn_env_put OIDC_CLIENT_ID ''; ! grep -q '^OIDC_CLIENT_ID=' "$MSTDN_ENV"; t $(( $? == 0 )) "mstdn_env_put: leerer Wert entfernt die Zeile"

# ---- Registrierung
is "$(mstdn_reg_arg zu)/$(mstdn_reg_arg antrag)/$(mstdn_reg_arg offen)" "close/approved/open" "register zu|antrag|offen → tootctl close|approved|open"
mstdn_reg_arg '' >/dev/null; r1=$?; mstdn_reg_arg 'open; rm -rf /' >/dev/null; r2=$?; mstdn_reg_arg Offen >/dev/null; r3=$?
t $(( r1 != 0 && r2 != 0 && r3 != 0 )) "register: leere/fremde Werte abgelehnt"
: > "$OUT"; ( ARGS=(register vielleicht); cmd_mastodon ) >/dev/null 2>&1; t $(( $? != 0 )) "ghostnode mastodon register vielleicht → Abbruch"
grep -q '^DIE Aufruf: ghostnode mastodon register offen|antrag|zu' "$OUT"; t $(( $? == 0 )) "… mit Aufruf-Hinweis"

# ---- Besitzer-Konto: Passwort nur in der Datei (0600)
mstdn_save
mstdn_tootctl() { echo "TOOT $*" >> "$DC_LOG"; printf 'OK\nNew password: 0123456789abcdef0123456789abcdef\n'; }
: > "$OUT"; shown=$( (ARGS=(admin @chef chef@example.org); cmd_mastodon) 2>&1 ); rc=$?
is "$rc" "0" "admin @name E-MAIL: Konto angelegt"
is "$(stat -c %a "$MSTDN_ADMIN_FILE")" "600" "Zugangsdatei chmod 600"
grep -qx 'Passwort: 0123456789abcdef0123456789abcdef' "$MSTDN_ADMIN_FILE" && grep -qx 'Konto:    @chef' "$MSTDN_ADMIN_FILE"; t $(( $? == 0 )) "Zugangsdatei enthält Konto + Passwort"
! grep -qF -e 0123456789abcdef0123456789abcdef -e chef@example.org <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "Passwort und E-Mail nicht auf dem Bildschirm"
grep -q "$MSTDN_ADMIN_FILE" "$OUT"; t $(( $? == 0 )) "CLI nennt nur den Ort der Datei"
grep -q 'TOOT accounts create chef --email chef@example.org --confirmed --approve --role Owner' "$DC_LOG"; t $(( $? == 0 )) "tootctl accounts create … --confirmed --role Owner"
( ARGS=(admin '@chef;x' a@b.de); cmd_mastodon ) >/dev/null 2>&1; r1=$?; ( ARGS=(admin @chef keine-mail); cmd_mastodon ) >/dev/null 2>&1; r2=$?
t $(( r1 != 0 && r2 != 0 )) "admin: ungültiger Name / ungültige E-Mail abgelehnt"
mstdn_tootctl() { printf 'The chosen username is currently in use\n'; return 1; }
: > "$OUT"; ( ARGS=(admin @chef chef@example.org); cmd_mastodon ) >/dev/null 2>&1; t $(( $? != 0 )) "admin: vergebener Name → Abbruch"; grep -q 'schon vergeben' "$OUT"; t $(( $? == 0 )) "… mit verständlicher Meldung"

# ---- Texte: Unit, Backup-Hook, Aufräumen
U=$(mstdn_unit_text)
grep -qx 'Requires=docker.service' <<<"$U" && grep -qx "ExecStart=/usr/bin/docker compose -p ghostnode-mastodon -f $MSTDN_COMPOSE_DIR/docker-compose.yml up -d --remove-orphans" <<<"$U" && grep -qx 'RemainAfterExit=yes' <<<"$U"
t $(( $? == 0 )) "Unit: docker compose up -d / down"
! grep -q -- 'down -v\|--volumes' <<<"$U"; t $(( $? == 0 )) "Unit: stoppt ohne Volumes zu löschen"
H=$(mstdn_backup_hook_text)
grep -q 'exec -T db pg_dump -U mastodon -Fc mastodon_production > "$W/mastodon-datenbank.dump"' <<<"$H"; t $(( $? == 0 )) "Backup-Hook: pg_dump im Custom-Format"
grep -q 'mastodon.env' <<<"$H" && grep -q "MSTDN_MEDIA_BACKUP='1'" <<<"$H"; t $(( $? == 0 )) "Backup-Hook: Schlüssel immer, Medien nur mit MSTDN_MEDIA_BACKUP=1"
( W=$T/bw; mkdir -p "$W" "$MSTDN_COMPOSE_DIR"; mstdn_compose_yml > "$MSTDN_COMPOSE_DIR/docker-compose.yml"; MSTDN_BACKUP_FEHLER=0; docker() { return 1; }; set -euo pipefail; eval "$H"; [ "$MSTDN_BACKUP_FEHLER" = 1 ] ) 2>/dev/null; t $(( $? == 0 )) "Backup-Hook: Fehler bricht ghostnode-backup (set -e) nicht ab, sondern wird gemeldet"
P=$(mstdn_pflege_text); grep -q 'tootctl media remove --days 14' <<<"$P" && grep -q 'tootctl preview_cards remove' <<<"$P"; t $(( $? == 0 )) "tägliches Aufräumen: media remove --days 14 + preview_cards remove"

# ---- R5d: private Medien (Ordner, Geheimnis, nginx, Backup, tägliches Abgleichen)
grep -q 'bin/rails runner .Ghostnode::PrivateMedia.sweep.' <<<"$P" && grep -q 'tootctl media remove --days 14' <<<"$P"; t $(( $? == 0 )) "R5d: tägliches Aufräumen ruft Ghostnode::PrivateMedia.sweep (Rails-Runner im Container, wie tootctl)"
mkdir -p "$T/fakebin"; printf '%s\n' '#!/bin/sh' 'echo "$*" >> "$FAKE_LOG"' 'case "$*" in *PrivateMedia*) exit 1 ;; esac' 'exit 0' > "$T/fakebin/docker"; chmod 755 "$T/fakebin/docker"
printf '%s\n' "$P" > "$T/pflege-test.sh"; : > "$T/fake.log"; PATH="$T/fakebin:$PATH" FAKE_LOG="$T/fake.log" bash "$T/pflege-test.sh" >/dev/null 2>&1; prc=$?
[ "$prc" = 1 ] && grep -q 'tootctl media remove --days 14' "$T/fake.log" && grep -q 'tootctl preview_cards remove --days 30' "$T/fake.log"
t $(( $? == 0 )) "R5d: schlägt der Abgleich fehl, laufen die übrigen Aufräumarbeiten weiter und der Rückgabewert ist 1"
Y=$(mstdn_compose_yml)
[ "$(grep -c "^      - $MSTDN_DATA/private_media:/mastodon/private_media\$" <<<"$Y")" = 2 ] && ! awk '/^  streaming:/{f=1;next} /^  [a-z]+:/{f=0} f' <<<"$Y" | grep -q private_media; t $(( $? == 0 )) "R5d: Compose: private Medien nur in Web + Sidekiq eingebunden (Streaming nicht)"
! grep -q 'private_media' <<<"$(awk '/^  db:/{f=1;next} /^  [a-z]+:/{f=0} f' <<<"$Y")"; t $(( $? == 0 )) "R5d: Compose: nie in der Datenbank"
mkdir -p "$T/pm" ; ( MSTDN_DATA=$T/pm/data; MSTDN_PRIVATE_GROUP=$(id -gn); mkdir -p "$MSTDN_DATA"; chmod 0777 "$MSTDN_DATA"; umask 077; mstdn_private_dir >/dev/null 2>&1; mstdn_private_dir >/dev/null 2>&1   # zweimal: idempotent
  [ "$(stat -c %a "$MSTDN_DATA/private_media")" = 2750 ] && [ "$(stat -c %G "$MSTDN_DATA/private_media")" = "$MSTDN_PRIVATE_GROUP" ] && [ -s "$MSTDN_DATA/private_media/.platzhalter" ] && [ "$(stat -c %a "$MSTDN_DATA/private_media/.platzhalter")" = 640 ] )
t $(( $? == 0 )) "R5d: Ordner private_media: Modus 2750 (setgid), Gruppe, Platzhalter 0640, wiederholbar"
[ "$(id -u)" != 0 ] || [ "$(stat -c %u "$T/pm/data/private_media")" = 991 ]; t $(( $? == 0 )) "R5d: Ordner gehört UID 991 (Mastodon im Abbild)"
( MSTDN_PRIVATE_GROUP=gibtesnicht-xyz; mstdn_private_dir ) >/dev/null 2>&1; t $(( $? != 0 )) "R5d: ohne Webserver-Gruppe Abbruch statt falscher Rechte"
priv1=$(awk '/location \^~ \/gn-private\//{f=1} f{print} f&&/^    \}/{exit}' <<<"$https1")
grep -q '^        internal;$' <<<"$priv1" && grep -qx "        alias $MSTDN_DATA/private_media/;" <<<"$priv1" && ! grep -q 'proxy_pass' <<<"$priv1"; t $(( $? == 0 )) "R5d: nginx /gn-private/: nur intern (internal), alias auf den privaten Ordner, kein Proxy"
for h in 'Cache-Control "private, no-store"' 'X-Content-Type-Options "nosniff"' "Content-Security-Policy \"sandbox; default-src 'none'\"" 'Referrer-Policy "no-referrer"' 'Content-Disposition "inline"'; do
    grep -qF "add_header $h always;" <<<"$priv1" || { echo "fehlt: $h"; false; }
done >/dev/null; t $(( $? == 0 )) "R5d: nginx /gn-private/: Kopfzeilen im Block selbst (Cache-Control private/no-store, nosniff, CSP sandbox, Referrer-Policy, inline) mit always"
media1=$(awk '/location \^~ \/gn\/m\//{f=1} f{print} f&&/^    \}/{exit}' <<<"$https1")
grep -q 'proxy_pass http://127.0.0.1:18095;' <<<"$media1" && grep -q 'proxy_no_cache 1;' <<<"$media1" && grep -q 'proxy_cache_bypass 1;' <<<"$media1" && grep -q 'limit_req zone=gn_mstdn_media burst=40 nodelay;' <<<"$media1" && grep -q 'limit_req_status 429;' <<<"$media1"
t $(( $? == 0 )) "R5d: nginx /gn/m/: an Mastodon-Web, nie zwischengespeichert, begrenzt (20/s, Spitze 40)"
awk '/^server \{/{exit} {print}' <<<"$N1" | grep -q 'limit_req_zone .*zone=gn_mstdn_media:10m rate=20r/s;'; t $(( $? == 0 )) "R5d: Zone gn_mstdn_media einmal auf http-Ebene (vor den server-Blöcken)"
! grep -q 'gn-private\|gn/m/' <<<"$N0"; t $(( $? == 0 )) "R5d: ohne Zertifikat nichts davon erreichbar"
a_priv=$(grep -n 'location ^~ /gn-private/' <<<"$https1" | cut -d: -f1); a_root=$(grep -n '^    location / {' <<<"$https1" | cut -d: -f1); [ "$a_priv" -lt "$a_root" ]; t $(( $? == 0 )) "R5d: private Orte stehen vor location / (Präfix ^~ gewinnt vor Regex-Orten)"
! grep -q 'location ^~ /system/' <<<"$priv1" && ! grep -q "alias $MSTDN_DATA/system" <<<"$https1"; t $(( $? == 0 )) "R5d: privater Ordner nie unter /system/"
grep -q 'private_media' <<<"$H" && grep -q 'mastodon-private-medien.tar.gz' <<<"$H" && grep -q "mastodon-private-medien.tar.gz\" -C $MSTDN_DATA private_media" <<<"$H"; t $(( $? == 0 )) "R5d: Backup-Hook sichert private_media immer (nicht nur mit MSTDN_MEDIA_BACKUP)"
( W=$T/bw2; mkdir -p "$W" "$MSTDN_DATA/private_media" "$MSTDN_COMPOSE_DIR"; echo geheim > "$MSTDN_DATA/private_media/x.bin"; mstdn_compose_yml > "$MSTDN_COMPOSE_DIR/docker-compose.yml"
  MSTDN_BACKUP_FEHLER=0; docker() { return 1; }; eval "$H" 2>/dev/null; [ "$MSTDN_BACKUP_FEHLER" = 1 ] && [ "$(stat -c %a "$W/mastodon-private-medien.tar.gz")" = 600 ] && grep -q '^private_media/x.bin$' <<<"$(tar -tzf "$W/mastodon-private-medien.tar.gz")" )
t $(( $? == 0 )) "R5d: Backup-Hook: private Medien im Archiv (0600), auch wenn die Datenbank-Sicherung scheitert"
( MSTDN_DATA=$T/pm2/data; MSTDN_COMPOSE_DIR=$T/pm2/opt; MSTDN_PRIVATE_GROUP=$(id -gn); mkdir -p "$T/pm2"; mstdn_files >/dev/null 2>&1; mstdn_files >/dev/null 2>&1
  [ "$(stat -c %a "$MSTDN_DATA")" = 710 ] && [ "$(stat -c %G "$MSTDN_DATA")" = "$MSTDN_PRIVATE_GROUP" ] && [ "$(stat -c %a "$MSTDN_DATA/private_media")" = 2750 ] && [ "$(stat -c %a "$MSTDN_DATA/postgres17")" = 700 ] && [ "$(stat -c %a "$MSTDN_COMPOSE_DIR")" = 750 ] )
t $(( $? == 0 )) "R5d: Datenordner 0710 root:Webserver-Gruppe (nginx kommt bis private_media; bleibt nach jedem Lauf so), postgres 0700, Compose 0750"
grep -q '^        access_log off;' <<<"$media1" && grep -q '^        access_log off;' <<<"$priv1"; t $(( $? == 0 )) "R5d: nginx: /gn/m/ und /gn-private/ ohne Zugriffsprotokoll (signierte Adresse nie im Log)"
grep -q '^        disable_symlinks on;' <<<"$priv1" && grep -qF 'add_header Cross-Origin-Resource-Policy "same-site" always;' <<<"$priv1" && [ "$(grep -c 'Cross-Origin-Resource-Policy' <<<"$https1")" = 1 ]; t $(( $? == 0 )) "R5d: nginx /gn-private/: disable_symlinks on + Cross-Origin-Resource-Policy same-site (Bilder auch auf der Hauptdomain, nur dort)"
grep -q -- '--warning=no-file-changed --warning=no-file-removed' <<<"$H"; t $(( $? == 0 )) "R5d: Backup-Hook: Änderungen beim Sichern nur Hinweis"
( W=$T/bw3; mkdir -p "$W" "$MSTDN_DATA/private_media" "$MSTDN_COMPOSE_DIR"; mstdn_compose_yml > "$MSTDN_COMPOSE_DIR/docker-compose.yml"
  mkdir -p "$T/tfake"; printf '%s\n' '#!/bin/sh' 'echo "tar: private_media/x: file changed as we read it" >&2' 'cat >/dev/null 2>&1 </dev/null; : > "$(for a in "$@"; do case $a in *.tar.gz) echo $a;; esac; done)"' 'exit 1' > "$T/tfake/tar"; chmod 755 "$T/tfake/tar"
  MSTDN_BACKUP_FEHLER=0; docker() { return 0; }; PATH="$T/tfake:$PATH"; out=$(eval "$H" 2>&1); [ "$MSTDN_BACKUP_FEHLER" = 0 ] && grep -q 'Hinweis: Mastodon private Medien' <<<"$out" )
t $(( $? == 0 )) "R5d: tar-Rückgabe 1 (Datei geändert) = nur Hinweis, kein Backup-Fehler"
( W=$T/bw4; mkdir -p "$W" "$MSTDN_DATA/private_media" "$MSTDN_COMPOSE_DIR"; mstdn_compose_yml > "$MSTDN_COMPOSE_DIR/docker-compose.yml"
  mkdir -p "$T/tfake2"; printf '%s\n' '#!/bin/sh' 'echo "tar: kaputt" >&2' 'exit 2' > "$T/tfake2/tar"; chmod 755 "$T/tfake2/tar"
  MSTDN_BACKUP_FEHLER=0; docker() { return 0; }; PATH="$T/tfake2:$PATH"; eval "$H" >/dev/null 2>&1; [ "$MSTDN_BACKUP_FEHLER" = 1 ] )
t $(( $? == 0 )) "R5d: tar-Rückgabe ≥ 2 = Backup-Fehler"
grep -q 'bin/rails runner' "$RSRC" && grep -q 'private Medien nur intern' "$RSRC" && grep -q 'GHOSTSOZIALS_MEDIA_SECRET=' "$RSRC"; t $(( $? == 0 )) "R5d: „ghostnode mastodon check“ prüft nginx, Ordner (2750) und Geheimnis"

# ---- Status-JSON für die Admin-Karte
mkdir -p "$(dirname "$MSTDN_STATE")"; MSTDN_INSTALLED=$MSTDN_VERSION; MSTDN_REG=antrag; MSTDN_SSO=1; mstdn_state
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["installed"] and d["url"]=="https://social.example.org" and d["registrations"]=="antrag" and d["sso"] is True and d["media_backup"] is False' "$MSTDN_STATE"
t $(( $? == 0 )) "mastodon.json: gültiges JSON (Adresse, Version, Registrierung, SSO)"
! grep -qF -e "$DBP" -e "$SKB" "$MSTDN_STATE"; t $(( $? == 0 )) "mastodon.json ohne Geheimnisse"

# ---- Entfernen: ohne --daten-loeschen bleiben Daten + Schlüssel
mkdir -p "$MSTDN_DATA/postgres17" "$MSTDN_DATA/system" "$MSTDN_COMPOSE_DIR"; echo daten > "$MSTDN_DATA/postgres17/PG_VERSION"; mstdn_compose_yml > "$MSTDN_COMPOSE_DIR/docker-compose.yml"
mkdir -p "$CONF_DIR/backup.d"; mstdn_backup_hook_text > "$CONF_DIR/backup.d/mastodon.sh"; : > "$MSTDN_CRON_FILE"; : > "$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf"
nginx() { return 0; }
: > "$OUT"; : > "$DC_LOG"; ( YES=1; ARGS=(remove); cmd_mastodon ) >/dev/null 2>&1; rc=$?
is "$rc" "0" "remove (--yes) läuft durch"
[ -f "$MSTDN_DATA/postgres17/PG_VERSION" ] && [ -d "$MSTDN_DATA/system" ] && [ -f "$MSTDN_ENV" ] && [ -f "$MSTDN_DB_ENV" ]; t $(( $? == 0 )) "remove: Daten und Schlüssel bleiben"
[ ! -e "$MSTDN_CONF" ] && [ -f "$MSTDN_CONF.entfernt" ] && [ ! -e "$CONF_DIR/backup.d/mastodon.sh" ] && [ ! -e "$MSTDN_CRON_FILE" ] && [ ! -e "$MSTDN_NGINX_DIR/sites-available/ghostnode-mastodon.conf" ]
t $(( $? == 0 )) "remove: Rolle, Backup-Hook, Cron und nginx-Block weg"
grep -q 'DC down --remove-orphans' "$DC_LOG" && ! grep -q -- '-v\b\|--volumes' "$DC_LOG"; t $(( $? == 0 )) "remove: docker compose down ohne Volumes"
mv "$MSTDN_CONF.entfernt" "$MSTDN_CONF"; mkdir -p "$MSTDN_COMPOSE_DIR"; mstdn_compose_yml > "$MSTDN_COMPOSE_DIR/docker-compose.yml"
: > "$OUT"; ( YES=1; ARGS=(remove --daten-loeschen); cmd_mastodon ) </dev/null >/dev/null 2>&1; t $(( $? != 0 )) "remove --daten-loeschen ohne Terminal (auch mit --yes) → Abbruch"
[ -f "$MSTDN_DATA/postgres17/PG_VERSION" ] && [ -f "$MSTDN_ENV" ] && [ -f "$MSTDN_CONF" ]; t $(( $? == 0 )) "… und nichts gelöscht"
grep -q '^DIE Daten löschen geht nur im Terminal' "$OUT"; t $(( $? == 0 )) "… mit Hinweis auf die zwei Bestätigungen"

# ---- GhostNode-Look (eigenes CSS): Datei, Kontrast, Übergabe nur über stdin, markierter Abschnitt
CSSF="$HERE/../../server/themes/mastodon-ghostnode.css"; MSTDN_THEME_CSS=$CSSF
[ -s "$CSSF" ]; t $(( $? == 0 )) "Theme: server/themes/mastodon-ghostnode.css vorhanden"
! sed -E 's#url\("data:image/webp;base64,[A-Za-z0-9+/=]+"\)##g' "$CSSF" | grep -qiE '@import|url\('; t $(( $? == 0 )) "Theme: kein @import, url() nur als eingebettetes Bild (nichts von fremden Servern)"
! grep -qiE '(pass(wor[dt])?|secret|token|api[-_]?key)[[:space:]]*[:=]|BEGIN [A-Z ]*PRIVATE KEY' "$CSSF"; t $(( $? == 0 )) "Theme: keine Geheimnisse"
! grep -qF -e '>>> ghostnode-theme */' -e '<<< ghostnode-theme */' -e '</' "$CSSF"; t $(( $? == 0 )) "Theme: enthält keine Abschnitts-Marken und kein „</“"
grep -q '#38d5e6' "$CSSF" && grep -q '#f3c262' "$CSSF" && grep -q '#8696ab' "$CSSF" && grep -q -- '--color-text-error: #ff5555' "$CSSF"; t $(( $? == 0 )) "Theme: Werte der Website-Tokens (Cyan, Gold, Muted, Rot bleibt Rot)"
grep -q 'assets/css/tokens.css' "$CSSF" && grep -q 'Mastodon v4.7.6' "$CSSF"; t $(( $? == 0 )) "Theme: Quellen (Tokens, gelesene Mastodon-Fassung) im Kommentar"
grep -q -- '--fs-3xs: 0.75rem' "$CSSF" && grep -q 'prefers-reduced-motion: reduce' "$CSSF" && grep -q ':focus-visible' "$CSSF"; t $(( $? == 0 )) "Theme: Schrift ≥ 12px, weniger Bewegung, sichtbarer Fokus"
CR=$(python3 -I "$HERE/theme_contrast.py" mastodon "$CSSF"); rc=$?
t $(( rc == 0 )) "Theme: alle Text/Hintergrund-Paare ≥ 4.5:1 (dunkel, hell, erhöhter Kontrast) $(grep -m3 '^FAIL' <<<"$CR" | tr '\n' ' ')"
grep -q '^PAARE=1[0-9][0-9] FEHLER=0$' <<<"$CR"; t $(( $? == 0 )) "Theme: Kontrast-Prüfung hat über 100 Paare gerechnet"
grep -q '^ok .*--color-text-brand auf --color-bg-brand-softest' <<<"$CR" && grep -q '^ok .*hell+Kontrast --color-text-error auf --color-bg-error-softest' <<<"$CR"; t $(( $? == 0 )) "Theme: Verwaltung (aktiver Eintrag, Meldungen, Abzeichen) im Kontrast geprüft"
ADM=$(sed -n '/==== Verwaltung/,/---- sichtbarer Fokus/p' "$CSSF")
miss=""; for sel in '.admin-wrapper .sidebar-wrapper' '.simple-navigation-active-leaf > a::before' 'li:has(> ul) > a' '.content__heading__tabs a' '.table > thead > tr > th' '.batch-table__row' '.dashboard__counters' '.flash-message'; do grep -qF -- "$sel" <<<"$ADM" || miss="$miss $sel"; done
[ -n "$ADM" ] && [ -z "$miss" ]; t $(( $? == 0 )) "Theme: Verwaltung – Seitenleiste, Gruppen, Reiter, Tabellen, Kacheln, Meldungen gestaltet$miss"
! grep -qE '#[0-9a-fA-F]{3,8}\b|rgba?\(' <<<"$ADM"; t $(( $? == 0 )) "Theme: Verwaltung nur über Variablen (hell/dunkel/Kontrast automatisch)"
! grep -oiE 'font-size:[^;]+' "$CSSF" | grep -vqE 'font-size: *(0\.75rem|0\.8125rem|0\.875rem|[1-9](\.[0-9]+)?rem|inherit)$'; t $(( $? == 0 )) "Theme: keine Schrift unter 12px"

ARGV_LOG=$T/theme.argv; STDIN_LOG=$T/theme.stdin
mstdn_dc() { printf '%s\n' "$*" >> "$ARGV_LOG"; case "$*" in ps*) echo web; return 0 ;; esac; cat > "$STDIN_LOG"; echo "GNCSS=${THEME_RESULT:-changed}"; }
: > "$ARGV_LOG"; : > "$OUT"; THEME_RESULT=changed; mstdn_theme_apply an; rc=$?
is "$rc" "0" "theme an: gesetzt"
grep -q '^exec -T -e GN_MODE=an web bin/rails runner ' "$ARGV_LOG"; t $(( $? == 0 )) "theme an: bin/rails runner im laufenden web-Container"
cmp -s "$STDIN_LOG" "$CSSF"; t $(( $? == 0 )) "theme an: CSS kommt über stdin"
! grep -qF -e '--color-text-brand' -e '#38d5e6' "$ARGV_LOG"; t $(( $? == 0 )) "theme an: CSS nie auf der Befehlszeile"
grep -q '^OK Mastodon: GhostNode-Look eingeschaltet' "$OUT"; t $(( $? == 0 )) "theme an: Meldung"
: > "$ARGV_LOG"; : > "$OUT"; THEME_RESULT=same; mstdn_theme_apply aus; rc=$?
is "$rc" "0" "theme aus: läuft"
grep -q '^exec -T -e GN_MODE=aus web bin/rails runner ' "$ARGV_LOG" && [ ! -s "$STDIN_LOG" ]; t $(( $? == 0 )) "theme aus: ohne CSS (stdin leer)"
mstdn_dc() { printf '%s\n' "$*" >> "$ARGV_LOG"; case "$*" in ps*) return 0 ;; esac; cat > /dev/null; echo "GNCSS=same"; }
: > "$ARGV_LOG"; mstdn_theme_apply an >/dev/null; grep -q '^run --rm -T -e GN_MODE=an web bin/rails runner ' "$ARGV_LOG"; t $(( $? == 0 )) "theme an: ohne laufendes web → Wegwerf-Container"
mstdn_dc() { case "$*" in ps*) echo web; return 0 ;; esac; cat > /dev/null; echo "Error: ActiveRecord::ConnectionNotEstablished" >&2; return 1; }
: > "$OUT"; mstdn_theme_apply an; rc=$?
t $(( rc != 0 )) "theme an: Fehler im Container → Rückgabe ≠ 0"; grep -q '^WARN Mastodon: GhostNode-Look nicht gesetzt' "$OUT"; t $(( $? == 0 )) "… mit Warnung (install/update laufen weiter)"
( MSTDN_THEME_CSS=$T/fehlt.css; mstdn_theme_apply an ) >/dev/null 2>&1; t $(( $? != 0 )) "theme an: fehlende CSS-Datei → kein Container-Aufruf, Rückgabe ≠ 0"
mstdn_dc() { echo "DC $*" >> "$DC_LOG"; return 0; }
: > "$OUT"; ( ARGS=(theme vielleicht); cmd_mastodon ) >/dev/null 2>&1; t $(( $? != 0 )) "ghostnode mastodon theme vielleicht → Abbruch"
grep -q '^DIE Aufruf: ghostnode mastodon theme \[an|aus\]' "$OUT"; t $(( $? == 0 )) "… mit Aufruf-Hinweis"
mstdn_theme_apply() { echo "APPLY $1" >> "$OUT"; return 0; }
: > "$OUT"; ( ARGS=(theme aus); cmd_mastodon ) >/dev/null 2>&1; mstdn_load; is "$MSTDN_THEME" "0" "theme aus: MSTDN_THEME=0 gespeichert"
( ARGS=(theme an); cmd_mastodon ) >/dev/null 2>&1; mstdn_load; is "$MSTDN_THEME" "1" "theme an: MSTDN_THEME=1 gespeichert"
grep -q '^APPLY aus' "$OUT" && grep -q '^APPLY an' "$OUT"; t $(( $? == 0 )) "theme an|aus wenden das CSS an"
unset -f mstdn_theme_apply; eval "$(root_func mstdn_theme_apply)"
( unset MSTDN_THEME; sed -i '/^MSTDN_THEME=/d' "$MSTDN_CONF"; mstdn_load; [ "$MSTDN_THEME" = 1 ] ); t $(( $? == 0 )) "MSTDN_THEME fehlt in alter mastodon.conf → Standard an"
grep -q 'if \[ "\$MSTDN_THEME" = 1 \]; then mstdn_theme_apply an || true; fi' "$RSRC"; t $(( $? == 0 )) "install/update: Look automatisch (Fehler halten nichts auf)"

# Ruby-Teil (läuft in Mastodon über bin/rails runner) mit nachgebildetem Setting + Rails.cache – nur wenn ruby da ist
if command -v ruby >/dev/null; then
    RB_STUB=$T/stub.rb
    cat > "$RB_STUB" <<'RB'
require 'json'
F = ENV['GN_STATE']
class Setting
  def self.st; JSON.parse(File.read(F)); end
  def self.custom_css; st['css']; end
  def self.custom_css=(v); File.write(F, JSON.dump(st.merge('css' => v))); end
  def self.site_title; st.key?('title') ? st['title'] : 'Mastodon'; end
  def self.site_title=(v); File.write(F, JSON.dump(st.merge('title' => v))); end
end
module Rails; class C; def delete(k); File.write(F + '.cache', k.to_s); end; end; def self.cache; C.new; end; end
eval(ENV['GN_CODE'])
RB
    rb() { GN_STATE=$T/rb.json GN_CODE=$MSTDN_THEME_RB GN_MODE=$1 ruby "$RB_STUB" < "${2:-/dev/null}" 2>&1; }
    rbcss() { ruby -rjson -e 'v = JSON.parse(File.read(ARGV[0]))["css"]; print(v.nil? ? "<nil>" : v)' "$T/rb.json"; }
    printf '%s' '{"css":".eigen { color: red; }\n"}' > "$T/rb.json"
    o1=$(rb an "$CSSF"); c1=$(rbcss)
    is "$o1" "GNCSS=changed"$'\n'"GNTITLE=changed" "Ruby: erstes „an“ ändert die Einstellung (und den Vorgabe-Namen)"
    is "$(ruby -rjson -e 'print JSON.parse(File.read(ARGV[0]))["title"]' "$T/rb.json")" "GhostNode Sozial" "Ruby: Servername „Mastodon“ → „GhostNode Sozial“"
    [[ "$c1" == ".eigen { color: red; }"*'/* >>> ghostnode-theme */'*'--color-text-brand: #38d5e6;'*'/* <<< ghostnode-theme */' ]]; t $(( $? == 0 )) "Ruby: eigenes CSS des Admins bleibt, GhostNode-Abschnitt dahinter"
    is "$(cat "$T/rb.json.cache")" "setting_digest_custom_css" "Ruby: Cache-Schlüssel des CSS-Digests gelöscht (neue Datei-Adresse)"
    o2=$(rb an "$CSSF"); is "$o2" "GNCSS=same" "Ruby: zweites „an“ ohne Änderung (idempotent)"
    o3=$(rb aus); c3=$(rbcss)
    is "$o3/$c3" "GNCSS=changed/.eigen { color: red; }" "Ruby: „aus“ entfernt nur den GhostNode-Abschnitt"
    printf '%s' '{"css":null}' > "$T/rb.json"; o4=$(rb aus); is "$o4" "GNCSS=same" "Ruby: „aus“ ohne CSS → unverändert"
    rb an "$CSSF" >/dev/null; rb aus >/dev/null; is "$(rbcss)" "<nil>" "Ruby: nur GhostNode-CSS → „aus“ leert die Einstellung"
    printf '%s' '{"css":null,"title":"Mein Server"}' > "$T/rb.json"; o6=$(rb an "$CSSF")
    is "$o6/$(ruby -rjson -e 'print JSON.parse(File.read(ARGV[0]))["title"]' "$T/rb.json")" "GNCSS=changed/Mein Server" "Ruby: eigener Servername des Admins bleibt"
    printf '%s' '{"css":null}' > "$T/rb.json"
    o5=$(rb an /dev/null); [[ "$o5" == *GNCSS=leer* ]] && [ "$(rbcss)" = "<nil>" ]; t $(( $? == 0 )) "Ruby: leeres CSS über stdin → Abbruch, nichts geschrieben"
    # Maskottchen: SiteUpload-Nachbau (Datei = Bytes in einer Zustandsdatei)
    MS=$T/mascot.state; MS_STUB=$T/mstub.rb
    cat > "$MS_STUB" <<'RB'
F = ENV['GN_MSTATE']
class FileStub; def initialize(b); @b = b; end; def present?; !@b.nil? && !@b.empty?; end; end
class SiteUpload
  attr_accessor :var
  def self.find_by(var:); File.exist?(F) ? (u = new(var: var); u.instance_variable_set(:@bytes, File.binread(F)); u) : nil; end
  def initialize(var:); @var = var; end
  def file; FileStub.new(@bytes); end
  def file=(t); @bytes = t.read; end
  def save!; File.binwrite(F, @bytes); end
  def destroy!; File.delete(F); end
end
eval(ENV['GN_CODE'])
RB
    mrb() { GN_MSTATE=$MS GN_CODE=$MSTDN_MASCOT_RB GN_MASCOT=$1 GN_FORCE=${2:-0} ruby "$MS_STUB" < "${3:-/dev/null}" 2>&1; }
    MSTDN_MASCOT_DIR=$HERE/../../server/themes; FOX=$(mstdn_mascot_png fuchs); GEIST=$(mstdn_mascot_png geist)
    [ -s "$FOX" ] && [ -s "$GEIST" ]; t $(( $? == 0 )) "Maskottchen: beide PNGs im Repo (Geisterfuchs, Geistling)"
    rm -f "$MS"; is "$(mrb fuchs 0 "$FOX")" "GNMASCOT=changed" "Maskottchen: ohne vorhandenes → gesetzt"
    cmp -s "$MS" "$FOX"; t $(( $? == 0 )) "Maskottchen: Datei unverändert übernommen"
    is "$(mrb geist 0 "$GEIST")" "GNMASCOT=kept" "Maskottchen: vorhandenes bleibt beim Update (eigenes des Admins)"
    is "$(mrb geist 1 "$GEIST")" "GNMASCOT=changed" "Maskottchen: ausdrücklich gewählt → ersetzt"
    cmp -s "$MS" "$GEIST"; t $(( $? == 0 )) "Maskottchen: jetzt Geistling"
    o=$(mrb fuchs 1 "$CSSF"); [[ "$o" == *GNMASCOT=leer* ]] && cmp -s "$MS" "$GEIST"; t $(( $? == 0 )) "Maskottchen: keine PNG über stdin → Abbruch, nichts geändert"
    is "$(mrb aus)" "GNMASCOT=removed" "Maskottchen: „aus“ entfernt"; is "$(mrb aus)" "GNMASCOT=same" "Maskottchen: „aus“ ohne → unverändert"
fi

# ---- Einbindung ins Script (Hilfe, Vervollständigung, install --rolle=social, update, check, Agent, Admin-Karte)
grep -q '^  mastodon \[status|install|update|remove|logs\]' "$RSRC" && grep -q '^           theme \[an|aus\]   *GhostNode-Look (eigenes CSS' "$RSRC"; t $(( $? == 0 )) "Hilfe: mastodon (+ theme)"
root_grep -q 'install --rolle=social'; t $(( $? == 0 )) "Hilfe: install --rolle=social"
root_grep -q 'pma pelican mastodon login' && root_grep -q 'compgen -W "zu antrag offen"'; t $(( $? == 0 )) "Tab-Vervollständigung: mastodon + register"
grep -q "case \"\$ROLLE_OPT\" in ''|panel|social)" "$RSRC"; t $(( $? == 0 )) "install --rolle=social erlaubt"
grep -q 'if mstdn_installed; then ( mstdn_install ) || warn "Mastodon: Update' "$RSRC"; t $(( $? == 0 )) "update: nur wenn eingerichtet, eigene Subshell"
grep -q 'if mstdn_installed; then mstdn_check; fi' "$RSRC"; t $(( $? == 0 )) "check: Mastodon-Prüfung nur wenn eingerichtet"
root_grep -q "out\['mastodon'\] = m"; t $(( $? == 0 )) "Agent: Status für die Admin-Karte"
! grep -nE 'ufw allow[^#]*(18095|18096|3000|4000)' "$RSRC" >/dev/null; t $(( $? == 0 )) "Firewall: Mastodon-Ports werden nie geöffnet"

# ============================================================ 9.6: Rollen, Registrierung gesperrt, IFTAS-Sperrliste, Sperr-Hooks
CONF_DIR=$T/etc9; mkdir -p "$CONF_DIR"
MSTDN_ROLES_STATE=$CONF_DIR/mastodon-roles.json; MSTDN_IFTAS_STATE=$CONF_DIR/mastodon-iftas.json; MSTDN_SUSP_STATE=$CONF_DIR/mastodon-suspend.json; MSTDN_IFTAS_LOG=$T/iftas.log
MSTDN_ENV=$T/mastodon.env; MSTDN_HOST=social.example.org; MSTDN_SSO=1; MSTDN_INSTALLED=v4.7.6; mkdir -p "$(dirname "$MSTDN_CONF")"; mstdn_save   # „eingerichtet“ mit GhostID-Anmeldung
declare -F mstdn_roles_sync mstdn_iftas_sync mstdn_account_suspend mstdn_account_unsuspend mstdn_account_delete_due mstdn_auto >/dev/null; t $(( $? == 0 )) "9.6: Funktionen für Rollen, Sperrliste und Sperr-Hooks gefunden"

# ---- nginx: keine Selbst-Registrierung, solange die Anmeldung mit GhostNode an ist
MSTDN_SSO=1; N=$(mstdn_nginx_conf 1)
grep -qF 'location ~* ^/auth/sign_up(/+|\.[^/]*)?$ { return 302 /auth/sign_in; }' <<<"$N" && grep -qF 'location ~* ^/(auth|api/v1/accounts)/*(\.[^/]*)?$ {' <<<"$N" && grep -q 'if (\$request_method = POST) { return 403; }' <<<"$N"; t $(( $? == 0 )) "nginx: Registrierung (sign_up, POST /auth, POST /api/v1/accounts) gesperrt bei GhostID-Anmeldung"
# Umgehung über Schrägstrich am Ende, Format-Endung, Groß-/Kleinschreibung (Rails nimmt /auth/ und /auth.json ebenso an)
RX_UP=$(grep -F 'location ~* ^/auth/sign_up' <<<"$N" | awk '{print $3}'); RX_REG=$(grep -F 'location ~* ^/(auth|' <<<"$N" | awk '{print $3}')
ok=1; for p in /auth /auth/ /auth// /auth.json /AUTH /api/v1/accounts /api/v1/accounts/ /api/v1/accounts.json; do grep -qiP "$RX_REG" <<<"$p" || ok=0; done
for p in /auth/sign_up /auth/sign_up/ /auth/sign_up.json /Auth/Sign_Up; do grep -qiP "$RX_UP" <<<"$p" || ok=0; done
for p in /auth/sign_in /auth/auth/openid_connect /auth/auth/openid_connect/callback /api/v1/accounts/1/follow /api/v1/accounts/verify_credentials /auth/edit; do grep -qiP "$RX_REG" <<<"$p" && ok=0; grep -qiP "$RX_UP" <<<"$p" && ok=0; done
t $ok "nginx: Sperre auch für /auth/, /auth.json, /api/v1/accounts/ und …/sign_up/ – Anmeldung, GhostNode-Rückweg und Konto-API bleiben frei"
MSTDN_SSO=0; N0=$(mstdn_nginx_conf 1); ! grep -q 'sign_up' <<<"$N0"; t $(( $? == 0 )) "nginx: ohne GhostID-Anmeldung bleibt Mastodons Registrierung wie eingestellt"
MSTDN_SSO=1
[ "$(grep -nF 'location ~* ^/(auth|' <<<"$N" | head -1 | cut -d: -f1)" -lt "$(grep -n '^    location / {$' <<<"$N" | head -1 | cut -d: -f1)" ]; t $(( $? == 0 )) "nginx: Sperren stehen vor location /"

# ---- Python-Helfer: Rollenplan
E='{"v":1,"map":{"moderator":"Moderator","admin":"Admin","owner":"Owner"},"roles":{"7":"Moderator","3":"Owner"}}'
is "$(printf '%s' "$E" | mstdn_py rplan | python3 -I -c 'import sys,json; print(",".join(json.load(sys.stdin)["roles"]))')" "3,7" "Rollenplan: gültiger Export, sortiert"
for bad in '{"v":2,"map":{},"roles":{}}' '{"v":1,"map":{"moderator":"A","admin":"A","owner":"B"},"roles":{}}' '{"v":1,"map":{"moderator":"M;x","admin":"Admin","owner":"Owner"},"roles":{}}' '{"v":1,"map":{"moderator":"M","admin":"Admin","owner":"Owner"},"roles":{"1":"Fremd"}}' '{"v":1,"map":{"moderator":"M","admin":"Admin","owner":"Owner"},"roles":{"x1":"M"}}'; do
    printf '%s' "$bad" | mstdn_py rplan >/dev/null 2>&1; t $(( $? != 0 )) "Rollenplan: ungültiger Export abgelehnt"
done

# ---- Rollen-Ruby gegen einen Nachbau (Rollen, Nutzer, Identitäten)
if command -v ruby >/dev/null 2>&1; then
    RSTUB=$T/roles_stub.rb; RDB=$T/roles_db.json
    cat > "$RSTUB" <<'RB'
require "json"
DB = ENV["GN_DB"]
def dbl; JSON.parse(File.read(DB)); end
class UserRole
  attr_reader :id, :name, :position
  def initialize(h); @id = h["id"]; @name = h["name"]; @position = h["position"]; end
  def self.find_by(name: nil); h = dbl["roles"].find { |r| r["name"] == name }; h && new(h); end
  def self.exists?(id:); dbl["roles"].any? { |r| r["id"] == id }; end
end
class User
  attr_reader :id
  def initialize(h); @id = h["id"]; end
  def role_id; dbl["users"].find { |u| u["id"] == @id }["role_id"]; end
  def role; r = dbl["roles"].find { |x| x["id"] == role_id }; r && UserRole.new(r); end
  def update!(role_id:); raise "kaputt" if dbl["users"].find { |u| u["id"] == @id }["fail"]; d = dbl; d["users"].find { |u| u["id"] == @id }["role_id"] = role_id; File.write(DB, JSON.generate(d)); end
  def self.find_by(id:); h = dbl["users"].find { |u| u["id"] == id }; h && new(h); end
  def self.where(role_id:); dbl["users"].select { |u| u["role_id"] == role_id }.map { |u| new(u) }; end
end
class Identity
  attr_reader :uid
  def initialize(h); @h = h; @uid = h["uid"]; end
  def user; User.new(@h); end
  def self.find_by(provider: nil, uid: nil, user_id: nil)
    h = dbl["users"].find { |u| (uid.nil? || u["uid"] == uid) && (user_id.nil? || u["id"] == user_id) && u["uid"] }
    h && new(h)
  end
end
eval(ENV["GN_CODE"])
RB
    rrun() { GN_DB=$RDB GN_CODE=$MSTDN_ROLES_RB GN_WANT=$1 GN_PREV=$2 GN_MAP='{"moderator":"Moderator","admin":"Admin","owner":"Owner"}' ruby "$RSTUB" 2>&1 </dev/null; }
    rres() { printf '%s\n' "$1" | sed -n 's/^GNROLES=//p'; }
    rrole() { ruby -rjson -e 'puts JSON.parse(File.read(ARGV[0]))["users"].find { |u| u["id"] == ARGV[1].to_i }["role_id"].inspect' "$RDB" "$1"; }
    cat > "$RDB" <<'J'
{"roles":[{"id":1,"name":"Moderator","position":10},{"id":2,"name":"Admin","position":100},{"id":3,"name":"Owner","position":1000},{"id":9,"name":"Eigene","position":50}],
 "users":[{"id":11,"uid":"101","role_id":null},{"id":12,"uid":"102","role_id":null},{"id":13,"uid":"103","role_id":3},{"id":14,"uid":"104","role_id":9},{"id":15,"uid":"105","role_id":2},{"id":16,"uid":"106","role_id":null,"fail":true},{"id":17,"uid":null,"role_id":null}]}
J
    o=$(rrun '{"101":"Moderator","102":"Admin","103":"Moderator","104":"Moderator","999":"Owner"}' '{}'); r=$(rres "$o")
    is "$(rrole 11)/$(rrole 12)" "1/2" "Ruby-Rollen: Moderator und Admin vergeben"
    is "$(rrole 13)" "3" "Ruby-Rollen: ein vorhandener Owner wird nie herabgestuft (nicht von uns)"
    is "$(rrole 14)" "9" "Ruby-Rollen: höhere eigene Rolle von Hand (Position 50 > 10) bleibt"
    [ "$(mstdn_py get "$r" granted)" = '["101","102"]' ]; t $(( $? == 0 )) "Ruby-Rollen: Ergebnis listet nur wirklich Vergebene (unbekanntes Konto 999 ignoriert)"
    [ "$(mstdn_py get "$r" managed)" = '{"11":0,"12":0}' ]; t $(( $? == 0 )) "Ruby-Rollen: vorherige Rolle (keine) wird gemerkt"
    # nicht mehr gewollt → nur Selbstvergebenes wird entzogen (zurück auf die vorherige)
    o=$(rrun '{"101":"Moderator"}' "$(mstdn_py get "$r" managed)"); r2=$(rres "$o")
    is "$(rrole 11)/$(rrole 12)/$(rrole 13)/$(rrole 15)" "1/nil/3/2" "Ruby-Rollen: Entzug nur beim selbst vergebenen Admin; Owner und Hand-Admin unberührt"
    [ "$(mstdn_py get "$r2" revoked)" = '["102"]' ]; t $(( $? == 0 )) "Ruby-Rollen: Entzug gemeldet"
    # Rolle wechselt (Moderator → Admin) und alte Rolle wird gemerkt
    o=$(rrun '{"101":"Admin"}' "$(mstdn_py get "$r2" managed)"); r3=$(rres "$o")
    is "$(rrole 11)" "2" "Ruby-Rollen: Wechsel Moderator → Admin"
    [ "$(mstdn_py get "$r3" managed)" = '{"11":0}' ]; t $(( $? == 0 )) "Ruby-Rollen: ursprüngliche Rolle bleibt für den Entzug erhalten"
    # letzter Owner: selbst vergeben, aber der einzige → nie entziehen
    cat > "$RDB" <<'J'
{"roles":[{"id":1,"name":"Moderator","position":10},{"id":2,"name":"Admin","position":100},{"id":3,"name":"Owner","position":1000}],"users":[{"id":21,"uid":"201","role_id":3}]}
J
    o=$(rrun '{}' '{"21":0}'); r4=$(rres "$o")
    is "$(rrole 21)" "3" "Ruby-Rollen: der letzte Owner wird nie entzogen (auch wenn vergeben)"
    [ "$(mstdn_py get "$r4" managed)" = '{"21":0}' ]; t $(( $? == 0 )) "Ruby-Rollen: … bleibt vorgemerkt"
    # von Hand geänderte Rolle: Eintrag verfällt ohne Änderung
    cat > "$RDB" <<'J'
{"roles":[{"id":1,"name":"Moderator","position":10},{"id":2,"name":"Admin","position":100},{"id":3,"name":"Owner","position":1000},{"id":9,"name":"Eigene","position":50}],"users":[{"id":31,"uid":"301","role_id":9},{"id":32,"uid":"302","role_id":null,"fail":true}]}
J
    o=$(rrun '{"302":"Moderator"}' '{"31":0}'); r5=$(rres "$o")
    is "$(rrole 31)" "9" "Ruby-Rollen: von Hand geänderte Rolle wird beim Entzug nicht überschrieben"
    [ "$(mstdn_py get "$r5" errors)" = 1 ] && [[ "$o" == *GNROLES-FEHLER=32* ]]; t $(( $? == 0 )) "Ruby-Rollen: Fehler bei einem Konto stoppt die anderen nicht und wird gezählt"
    # falsche Position in Mastodon → Rolle wird nicht vergeben
    cat > "$RDB" <<'J'
{"roles":[{"id":1,"name":"Moderator","position":10},{"id":2,"name":"Admin","position":5},{"id":3,"name":"Owner","position":1000}],"users":[{"id":41,"uid":"401","role_id":null}]}
J
    o=$(rrun '{"401":"Admin"}' '{}'); [ "$(rrole 41)" = nil ] && [[ "$o" == *'GNROLES-FEHLER=Rolle Admin'* ]]; t $(( $? == 0 )) "Ruby-Rollen: Rolle mit falscher Position (≠ 100) wird nicht vergeben"
    # nur OIDC-verknüpfte Konten: Nutzer ohne Identity bleibt unberührt
    o=$(rrun '{"999":"Moderator"}' '{}'); [ "$(rrole 41)" = nil ]; t $(( $? == 0 )) "Ruby-Rollen: Konten ohne GhostNode-Verknüpfung bleiben unberührt"
fi

# ---- Rollen-Abgleich (bash): Hash, Zustand, nur bei Änderung
WANTJ='{"v":1,"map":{"moderator":"Moderator","admin":"Admin","owner":"Owner"},"roles":{"7":"Moderator"}}'
mstdn_web_ok() { return 0; }; mstdn_web_tool() { case "$1" in export) printf '%s\n' "$WANTJ" ;; log) cat >> "$T/weblog.json"; echo '{"logged":1}' ;; iftas-config) printf '%s\n' "${IFCFG:-$DEF_IFCFG}" ;; esac; }
DEF_IFCFG='{"on":true,"url":"https://about.iftas.org/x.csv"}'; DEF_APPLY='{"add":[],"update":[],"lift":[],"failed":[]}'; DEF_ROLES='{"managed":{"5":0},"granted":["7"],"revoked":[],"errors":0}'
RCALLS=$T/rcalls; : > "$RCALLS"
mstdn_rails_in() { { printf 'CALL'; for a in "$@"; do case "$a" in GN_WANT=*|GN_PREV=*|GN_MAP=*|GN_STEP=*|GN_SUB=*) printf ' %s' "$a" ;; esac; done; echo; } >> "$RCALLS"
    case " $* " in *" GN_STEP=dump "*) printf 'GNIF=%s\n' "${CURJ:-[]}" ;; *" GN_STEP=apply "*) cat > "$T/apply.in"; printf 'GNIFAPPLY=%s\n' "${APPLYR:-$DEF_APPLY}" ;;
        *" GN_STEP=suspend "*|*" GN_STEP=unsuspend "*|*" GN_STEP=delete "*) printf 'GNSUSP=%s\n' "${SUSPR:-ok}" ;;
        *) printf 'GNROLES=%s\n' "${ROLESR:-$DEF_ROLES}" ;; esac; }
: > "$OUT"; mstdn_roles_sync full; is "$?" 0 "Rollen-Abgleich läuft"
grep -q 'GN_WANT={"7":"Moderator"}' "$RCALLS" && grep -q 'GN_MAP={"admin":"Admin","moderator":"Moderator","owner":"Owner"}' "$RCALLS" && grep -q 'GN_PREV={}' "$RCALLS"; t $(( $? == 0 )) "Rollen-Abgleich: Soll-Stand + Zuordnung an Mastodon, noch nichts vergeben gemerkt"
[ "$(stat -c %a "$MSTDN_ROLES_STATE")" = 600 ] && [ "$(mstdn_py get "$(cat "$MSTDN_ROLES_STATE")" managed)" = '{"5":0}' ]; t $(( $? == 0 )) "Rollen-Abgleich: Zustand 0600 mit selbst vergebenen Rollen"
grep -q 'OK Mastodon-Rollen: 1 vergeben' "$OUT" && grep -q 'Rollen Moderator/Admin/Owner' "$T/weblog.json"; t $(( $? == 0 )) "Rollen-Abgleich: Meldung + Protokoll der Webseite"
n1=$(wc -l < "$RCALLS"); mstdn_roles_sync auto; [ "$(wc -l < "$RCALLS")" = "$n1" ]; t $(( $? == 0 )) "Rollen-Abgleich auto: unveränderter Soll-Stand (Hash) → Mastodon wird nicht angefasst"
python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["full"]=1; json.dump(d, open(p,"w"))' "$MSTDN_ROLES_STATE"
mstdn_roles_sync auto; [ "$(wc -l < "$RCALLS")" = "$((n1 + 1))" ] && tail -1 "$RCALLS" | grep -q 'GN_PREV={"5":0}'; t $(( $? == 0 )) "Rollen-Abgleich auto: nach 5 Minuten wieder voll, mit dem gemerkten Zustand"
WANTJ='{"v":1,"map":{"moderator":"Moderator","admin":"Admin","owner":"Owner"},"roles":{"7":"Admin"}}'; mstdn_roles_sync auto; [ "$(wc -l < "$RCALLS")" = "$((n1 + 2))" ]; t $(( $? == 0 )) "Rollen-Abgleich auto: geänderter Soll-Stand → sofort"
cp "$MSTDN_ROLES_STATE" "$T/rs.bak"; ROLESR=kaputt; : > "$OUT"; mstdn_roles_sync full; rc=$?; cmp -s "$MSTDN_ROLES_STATE" "$T/rs.bak" && [ "$rc" = 1 ] && grep -q '^WARN Mastodon-Rollen: Abgleich fehlgeschlagen' "$OUT"; t $(( $? == 0 )) "Rollen-Abgleich: kaputte Antwort → Zustand unverändert, Fehler"
unset ROLESR; WANTJ='garbage'; : > "$OUT"; mstdn_roles_sync full; [ $? = 1 ] && grep -q 'Antwort der Webseite ungültig' "$OUT"; t $(( $? == 0 )) "Rollen-Abgleich: ungültige Antwort der Webseite → nichts geändert"
MSTDN_SSO=0; n2=$(wc -l < "$RCALLS"); mstdn_roles_sync full; [ "$(wc -l < "$RCALLS")" = "$n2" ]; t $(( $? == 0 )) "Rollen-Abgleich: ohne GhostID-Anmeldung nichts"; MSTDN_SSO=1

# ---- IFTAS-Sperrliste: CSV (Mastodon-Importformat) → Plan
CSV=$T/iftas.csv
printf '\xef\xbb\xbf#domain,#severity,#reject_media,#reject_reports,#public_comment,#obfuscate\nBad.example,suspend,true,true,"Spam, laut",false\nsilent.example,silence,false,false,,false\nsocial.example.org,suspend,true,true,eigene Domain,false\nnot a domain,suspend,true,true,x,false\nweird.example,explode,true,true,x,false\nbad.example,suspend,true,true,doppelt,false\nnoop.example,noop,false,false,,true\n' > "$CSV"
mstdn_py ifcsv "$CSV" "example.org,social.example.org" 100 > "$T/l.json" 2> "$T/bad"
is "$(python3 -I -c 'import json; print(",".join(e["d"] for e in json.load(open("'"$T/l.json"'"))))')" "bad.example,noop.example,silent.example" "IFTAS-CSV: gültige Zeilen, doppelt/ungültig/eigene Domain ausgelassen"
is "$(cat "$T/bad")" "3" "IFTAS-CSV: ungültige Zeilen gezählt (3: kein Domainname, falsche Wirkung, eigene Domain)"
printf 'foo,bar\nx,y\n' > "$T/nohead.csv"; mstdn_py ifcsv "$T/nohead.csv" "" 100 >/dev/null 2>&1; t $(( $? != 0 )) "IFTAS-CSV: ohne Kopfzeile #domain abgelehnt"
mstdn_py ifcsv "$CSV" "" 2 >/dev/null 2>&1; t $(( $? != 0 )) "IFTAS-CSV: mehr Einträge als erlaubt → abgelehnt"
CUR='[{"d":"bad.example","s":"suspend","m":1,"r":1,"o":0},{"d":"mein-eigener.example","s":"suspend","m":0,"r":0,"o":0},{"d":"silent.example","s":"suspend","m":0,"r":0,"o":0},{"d":"alt.example","s":"suspend","m":1,"r":1,"o":0}]'
printf '%s' "$CUR" > "$T/cur.json"
mstdn_py ifplan "$T/l.json" "$T/cur.json" - 500 > "$T/p1.json"
P1=$(cat "$T/p1.json")
is "$(mstdn_py get "$P1" adopt)" '["bad.example"]' "Plan (erster Lauf): genau übereinstimmende vorhandene Sperre wird als „von IFTAS verwaltet“ übernommen"
is "$(mstdn_py get "$P1" add | python3 -I -c 'import sys,json; print(",".join(e["d"] for e in json.load(sys.stdin)))')" "noop.example" "Plan: nur noch fehlende Einträge kommen dazu (nichts doppelt)"
[ "$(mstdn_py get "$P1" lift)" = '[]' ] && [ "$(mstdn_py get "$P1" update)" = '[]' ]; t $(( $? == 0 )) "Plan (erster Lauf): von Hand gesetzte, abweichende oder fremde Sperren (silent.example, alt.example, mein-eigener.example) bleiben unberührt"
printf '{"add":["noop.example"],"update":[],"lift":[],"failed":[]}' > "$T/r1.json"
mstdn_py ifstate "$T/p1.json" "$T/r1.json" 1700000000 > "$T/s1.json"
is "$(python3 -I -c 'import json; d=json.load(open("'"$T/s1.json"'")); print(d["adopted"], sorted(d["managed"]))')" "True ['bad.example', 'noop.example']" "Zustand: übernommene + neu gesetzte Sperren sind „von IFTAS verwaltet“ (nur eigener Zustand)"
# zweiter Lauf: IFTAS streicht bad.example, ändert noop → silence; alt.example wurde nie verwaltet
printf '#domain,#severity,#reject_media,#reject_reports,#public_comment,#obfuscate\nnoop.example,silence,false,false,,true\nneu.example,suspend,true,true,,false\n' > "$T/c2.csv"; mstdn_py ifcsv "$T/c2.csv" "" 100 > "$T/l2.json" 2>/dev/null
CUR2='[{"d":"bad.example","s":"suspend","m":1,"r":1,"o":0},{"d":"noop.example","s":"noop","m":0,"r":0,"o":1},{"d":"alt.example","s":"suspend","m":1,"r":1,"o":0}]'; printf '%s' "$CUR2" > "$T/cur2.json"
mstdn_py ifplan "$T/l2.json" "$T/cur2.json" "$T/s1.json" 500 > "$T/p2.json"; P2=$(cat "$T/p2.json")
is "$(mstdn_py get "$P2" lift)" '["bad.example"]' "Plan (später): von IFTAS gestrichene, noch unveränderte verwaltete Domain wird aufgehoben"
is "$(mstdn_py get "$P2" update | python3 -I -c 'import sys,json; print(",".join(e["d"]+":"+e["s"] for e in json.load(sys.stdin)))')" "noop.example:silence" "Plan (später): Änderung bei IFTAS folgt für unverändert verwaltete Sperren"
is "$(mstdn_py get "$P2" add | python3 -I -c 'import sys,json; print(",".join(e["d"] for e in json.load(sys.stdin)))')" "neu.example" "Plan (später): neue IFTAS-Einträge kommen dazu"
# Admin ändert eine verwaltete Sperre von Hand → freigegeben, nie mehr angefasst, auch nicht aufgehoben
CUR3='[{"d":"bad.example","s":"silence","m":0,"r":0,"o":0},{"d":"noop.example","s":"noop","m":0,"r":0,"o":1}]'; printf '%s' "$CUR3" > "$T/cur3.json"
mstdn_py ifplan "$T/l2.json" "$T/cur3.json" "$T/s1.json" 500 > "$T/p3.json"; P3=$(cat "$T/p3.json")
[ "$(mstdn_py get "$P3" release)" = '["bad.example"]' ] && [ "$(mstdn_py get "$P3" lift)" = '[]' ]; t $(( $? == 0 )) "Plan: von Hand geänderte verwaltete Sperre wird freigegeben und nicht aufgehoben"
# Schutz: zu viele Aufhebungen auf einmal werden zurückgehalten
python3 -I - "$T" <<'PY'
import json, sys
t = sys.argv[1]
m = {"d%d.example" % i: "suspend|1|1|0" for i in range(200)}
json.dump({"adopted": True, "last": 1, "managed": m}, open(t + "/s_big.json", "w"))
json.dump([{"d": d, "s": "suspend", "m": 1, "r": 1, "o": 0} for d in m], open(t + "/cur_big.json", "w"))
json.dump([], open(t + "/l_empty.json", "w"))
PY
mstdn_py ifplan "$T/l_empty.json" "$T/cur_big.json" "$T/s_big.json" 500 > "$T/p_big.json"
[ "$(mstdn_py get "$(cat "$T/p_big.json")" lift)" = '[]' ] && [ "$(mstdn_py get "$(cat "$T/p_big.json")" skipped_lift)" = 200 ]; t $(( $? == 0 )) "Plan: leere/zerstörte Liste hebt nie massenhaft Sperren auf (Schutz, 200 zurückgehalten)"
mstdn_py ifplan "$T/l.json" "$T/cur.json" - 1 > "$T/p_lim.json"; [ "$(mstdn_py get "$(cat "$T/p_lim.json")" more)" = 0 ] || [ "$(mstdn_py get "$(cat "$T/p_lim.json")" more)" -ge 0 ]; t $(( $? == 0 )) "Plan: Begrenzung neuer Sperren je Lauf"

# ---- IFTAS-Lauf (bash) mit Mocks: Abruf, Mastodon-Dump, Anwenden
mstdn_iftas_fetch() { cp "$IFSRC" "$2"; }
IFSRC=$CSV; CURJ=$CUR; : > "$OUT"; rm -f "$MSTDN_IFTAS_STATE"; : > "$RCALLS"
mstdn_iftas_sync probelauf; is "$?" 0 "Sperrliste: Probelauf"
[ ! -e "$MSTDN_IFTAS_STATE" ] && ! grep -q 'GN_STEP=apply' "$RCALLS" && grep -q 'OK Sperrliste (Probelauf, nichts geändert): 1 neu' "$OUT"; t $(( $? == 0 )) "Sperrliste Probelauf: nichts angewendet, kein Zustand geschrieben"
APPLYR='{"add":["noop.example"],"update":[],"lift":[],"failed":[]}'; : > "$OUT"
mstdn_iftas_sync auto; is "$?" 0 "Sperrliste: erster Lauf (an by default, Webseite meldet „an“)"
python3 -I -c 'import json,sys; p=json.load(open(sys.argv[1])); assert [e["d"] for e in p["add"]]==["noop.example"] and p["adopt"]==["bad.example"]' "$T/apply.in"; t $(( $? == 0 )) "Sperrliste: nur der fehlende Eintrag wird angelegt, vorhandene übernommen"
[ "$(stat -c %a "$MSTDN_IFTAS_STATE")" = 600 ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["adopted"] and sorted(d["managed"])==["bad.example","noop.example"]' "$MSTDN_IFTAS_STATE"; t $(( $? == 0 )) "Sperrliste: Zustand 0600 (verwaltete Domains nur hier vermerkt)"
grep -q '1 neu, 0 ge.u00e4ndert, 0 aufgehoben, 1 .u00fcbernommen' "$T/weblog.json" && grep -q '1 neu' "$MSTDN_IFTAS_LOG"; t $(( $? == 0 )) "Sperrliste: Protokoll (Webseite + Datei)"
: > "$RCALLS"; mstdn_iftas_sync auto; [ ! -s "$RCALLS" ]; t $(( $? == 0 )) "Sperrliste auto: höchstens einmal in 24 Stunden"
IFCFG='{"on":false,"url":"https://about.iftas.org/x.csv"}'; python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["last"]=1; json.dump(d, open(p,"w"))' "$MSTDN_IFTAS_STATE"
mstdn_iftas_sync auto; [ ! -s "$RCALLS" ]; t $(( $? == 0 )) "Sperrliste auto: in der Zentrale ausgeschaltet → nichts"
unset IFCFG
CURJ=$CUR2; IFSRC=$T/c2.csv; APPLYR='{"add":["neu.example"],"update":["noop.example"],"lift":["bad.example"],"failed":[]}'; : > "$OUT"; mstdn_iftas_sync auto
python3 -I -c 'import json,sys; p=json.load(open(sys.argv[1])); assert p["lift"]==["bad.example"] and [e["d"] for e in p["add"]]==["neu.example"] and [e["d"] for e in p["update"]]==["noop.example"]' "$T/apply.in"; t $(( $? == 0 )) "Sperrliste (später): neu, geändert, von IFTAS gestrichen und verwaltet → aufgehoben"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert sorted(d["managed"])==["neu.example","noop.example"]' "$MSTDN_IFTAS_STATE"; t $(( $? == 0 )) "Sperrliste: Zustand nach dem Lauf"
cp "$MSTDN_IFTAS_STATE" "$T/is.bak"; APPLYR=kaputt; python3 -I -c 'import json,sys; p=sys.argv[1]; d=json.load(open(p)); d["last"]=1; json.dump(d, open(p,"w"))' "$MSTDN_IFTAS_STATE"; cp "$MSTDN_IFTAS_STATE" "$T/is.bak"; : > "$OUT"; mstdn_iftas_sync auto; rc=$?
[ "$rc" = 1 ] && cmp -s "$MSTDN_IFTAS_STATE" "$T/is.bak" && grep -q '^WARN Sperrliste: Anwenden fehlgeschlagen' "$OUT"; t $(( $? == 0 )) "Sperrliste: Fehler beim Anwenden → Zustand unverändert"
APPLYR='{"add":[],"update":[],"lift":[],"failed":[]}'
mstdn_iftas_fetch() { return 1; }; : > "$OUT"; mstdn_iftas_sync jetzt; [ $? = 1 ] && grep -q '^WARN Sperrliste: Abruf' "$OUT"; t $(( $? == 0 )) "Sperrliste: Abruf scheitert → nichts geändert"
mstdn_iftas_fetch() { printf 'kaputt' > "$2"; }; : > "$OUT"; mstdn_iftas_sync jetzt; [ $? = 1 ] && grep -q '^WARN Sperrliste: Datei ungültig' "$OUT"; t $(( $? == 0 )) "Sperrliste: ungültige Datei → nichts geändert"
mstdn_iftas_url_ok https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv && ! mstdn_iftas_url_ok http://x.example/a.csv && ! mstdn_iftas_url_ok 'https://u:p@x.example/a' && ! mstdn_iftas_url_ok 'https://x.example/a;b'; t $(( $? == 0 )) "Sperrliste: Quelle nur https, ohne Zugangsdaten/Sonderzeichen"
root_grep -q '^MSTDN_IFTAS_URL_DEFAULT=https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv$' && root_grep -q 'Lizenz/Nutzungsbedingungen der Liste sind'; t $(( $? == 0 )) "Sperrliste: Quelle + offener Lizenzhinweis dokumentiert"
IFSRC=$CSV; mstdn_iftas_fetch() { cp "$IFSRC" "$2"; }
o=$( ( mstdn_iftas_cmd status ) 2>&1 ); [[ "$o" == *'IFTAS-Sperrliste (DNI): an'* ]]; t $(( $? == 0 )) "sperrliste status: an"
( mstdn_iftas_cmd quatsch ) >/dev/null 2>&1; t $(( $? != 0 )) "sperrliste: unbekannter Unterbefehl → Aufruf-Hinweis"

# ---- Sperr-Hooks
: > "$OUT"; mstdn_account_suspend 12x grund; is "$?" 2 "Hook suspend: ungültige Konto-Nummer → 2"
mstdn_account_suspend 12 grund 2026-02-30; is "$?" 2 "Hook suspend: ungültiges Datum → 2"
mstdn_account_suspend 12 grund morgen; is "$?" 2 "Hook suspend: „morgen“ → 2"
rm -f "$MSTDN_SUSP_STATE"; : > "$RCALLS"; : > "$OUT"; SUSPR=ok
mstdn_account_suspend 12 "Verstoß $(printf '\t')gegen Regeln" 2026-01-15; is "$?" 0 "Hook suspend: Konto gesperrt"
grep -q 'GN_STEP=suspend GN_SUB=12' "$RCALLS" && [ "$(stat -c %a "$MSTDN_SUSP_STATE")" = 600 ] && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["12"]["delete_after"]=="2026-01-15" and d["12"]["started"] is False' "$MSTDN_SUSP_STATE"; t $(( $? == 0 )) "Hook suspend: Zustand mit Lösch-Datum (0600), nur dieses Konto"
grep -q 'Konto #12 in Mastodon gesperrt' "$T/weblog.json"; t $(( $? == 0 )) "Hook suspend: Protokoll der Webseite"
SUSPR=nouser; : > "$RCALLS"; mstdn_account_suspend 13 grund nie; is "$?" 0 "Hook suspend: kein Mastodon-Konto → 0, kein Zustand"
python3 -I -c 'import json,sys; assert "13" not in json.load(open(sys.argv[1]))' "$MSTDN_SUSP_STATE"; t $(( $? == 0 )) "Hook suspend: ohne Konto kein Eintrag"
SUSPR=fremd; mstdn_account_suspend 14 grund nie; is "$?" 1 "Hook suspend: von Hand gesperrtes Konto → 1, unverändert"
python3 -I -c 'import json,sys; assert "14" not in json.load(open(sys.argv[1]))' "$MSTDN_SUSP_STATE"; t $(( $? == 0 )) "Hook suspend: fremde Sperre wird nicht übernommen (später auch nicht aufgehoben)"
SUSPR=fehler; mstdn_account_suspend 15 grund nie; is "$?" 1 "Hook suspend: Mastodon antwortet nicht → 1"
# Löschfrist
SUSPR=ok; : > "$RCALLS"; mstdn_account_delete_due; grep -q 'GN_STEP=delete GN_SUB=12' "$RCALLS" && python3 -I -c 'import json,sys; assert json.load(open(sys.argv[1]))["12"]["started"] is True' "$MSTDN_SUSP_STATE"; t $(( $? == 0 )) "Löschfrist erreicht: Mastodons Löschung gestartet und vermerkt"
: > "$RCALLS"; mstdn_account_delete_due; [ ! -s "$RCALLS" ]; t $(( $? == 0 )) "Löschfrist: nur einmal gestartet"
rm -f "$MSTDN_SUSP_STATE"; mstdn_account_suspend 16 g nie; mstdn_account_suspend 17 g 2999-01-01; : > "$RCALLS"; mstdn_account_delete_due; [ ! -s "$RCALLS" ]; t $(( $? == 0 )) "Löschfrist: „nie“ und Zukunft → nie gestartet"
# Freigabe
: > "$RCALLS"; mstdn_account_unsuspend 16; is "$?" 0 "Hook unsuspend: Konto freigegeben"
grep -q 'GN_STEP=unsuspend GN_SUB=16' "$RCALLS" && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert "16" not in d and "17" in d' "$MSTDN_SUSP_STATE"; t $(( $? == 0 )) "Hook unsuspend: Eintrag entfernt, andere bleiben"
: > "$RCALLS"; mstdn_account_unsuspend 99; is "$?" 0 "Hook unsuspend: nicht von uns gesperrt → nichts getan"
[ ! -s "$RCALLS" ]; t $(( $? == 0 )) "Hook unsuspend: Mastodon wird bei fremden Sperren nicht angefasst"
printf '%s' '{"18":{"since":1,"delete_after":"2020-01-01","started":true}}' > "$MSTDN_SUSP_STATE"; : > "$RCALLS"; : > "$OUT"; mstdn_account_unsuspend 18; rc=$?
[ "$rc" = 1 ] && [ ! -s "$RCALLS" ] && grep -q 'nicht wiederherstellen' "$OUT"; t $(( $? == 0 )) "Hook unsuspend: Löschung schon gestartet → keine Wiederherstellung, Hinweis"
mstdn_account_unsuspend abc; is "$?" 2 "Hook unsuspend: ungültige Nummer → 2"
( mstdn_account_cmd quatsch ) >/dev/null 2>&1; t $(( $? != 0 )) "konto: unbekannter Unterbefehl"

# ---- Ruby der Sperr-Hooks gegen einen Nachbau
if command -v ruby >/dev/null 2>&1; then
    SSTUB=$T/susp_stub.rb
    cat > "$SSTUB" <<'RB'
$log = []
class Req; def destroy; $log << "req_destroyed"; end; end
class Acc
  def initialize; @s = ENV["GN_PRE"] == "suspended"; end
  def suspended?; @s; end
  def suspend!(origin: nil); @s = true; $log << "suspend!"; end
  def unsuspend!; @s = false; $log << "unsuspend!"; end
  def deletion_request; Req.new; end
  def id; 5; end
end
class Usr; def account; ENV["GN_NOACC"] ? nil : Acc.new; end; end
class Identity; def self.find_by(provider:, uid:); uid == "12" ? Struct.new(:user).new(Usr.new) : nil; end; end
module Admin; class AccountDeletionWorker; def self.perform_async(id); $log << "delete #{id}"; end; end; end
eval(ENV["GN_CODE"])
puts "LOG=" + $log.join(",")
RB
    srun() { GN_CODE=$MSTDN_SUSP_RB GN_STEP=$1 GN_SUB=$2 GN_OURS=${3:-0} GN_PRE=${4:-} ruby "$SSTUB" 2>&1 </dev/null | tr '\n' ' '; }
    is "$(srun suspend 12)" "GNSUSP=ok LOG=suspend!,req_destroyed " "Ruby-Sperre: Konto gesperrt, Mastodons eigener Löschauftrag entfernt"
    is "$(srun suspend 12 0 suspended)" "GNSUSP=fremd " "Ruby-Sperre: schon (von Hand) gesperrt → unverändert"
    is "$(srun suspend 12 1 suspended)" "GNSUSP=ok LOG=req_destroyed " "Ruby-Sperre: erneut für ein eigenes Konto → nur Löschauftrag sicherstellen entfernt"
    is "$(srun suspend 99)" "GNSUSP=nouser " "Ruby-Sperre: Nutzer ohne GhostNode-Verknüpfung → nichts"
    is "$(srun unsuspend 12 1 suspended)" "GNSUSP=ok LOG=unsuspend! " "Ruby-Freigabe: entsperrt"
    is "$(srun unsuspend 12 1)" "GNSUSP=same LOG= " "Ruby-Freigabe: nicht gesperrt → nichts"
    is "$(srun delete 12 1 suspended)" "GNSUSP=ok LOG=delete 5 " "Ruby-Löschung: Mastodons Löschauftrag (Admin::AccountDeletionWorker) für das gesperrte Konto"
    is "$(srun delete 12 1)" "GNSUSP=same LOG= " "Ruby-Löschung: nur gesperrte Konten"
fi

# ---- IFTAS-Ruby gegen einen Nachbau (Anlegen, Ändern, Aufheben – nichts doppelt)
if command -v ruby >/dev/null 2>&1; then
    ISTUB=$T/if_stub.rb
    cat > "$ISTUB" <<'RB'
require "json"
$log = []
class DomainBlock
  attr_accessor :id, :domain, :severity, :reject_media, :reject_reports, :obfuscate, :public_comment
  def self.all; JSON.parse(ENV["GN_BLOCKS"]).map { |h| n = new; n.id = h["id"]; n.domain = h["d"]; n.severity = h["s"]; n.reject_media = h["m"] == 1; n.reject_reports = h["r"] == 1; n.obfuscate = h["o"] == 1; n }; end
  def self.find_by(domain:); all.find { |b| b.domain == domain }; end
  def self.create!(h); raise "doppelt" if ENV["GN_FAIL"] == h[:domain]; $log << "create #{h[:domain]} #{h[:severity]} #{h[:reject_media]}"; b = new; b.id = 99; b; end
  def update!(h); $log << "update #{domain} #{h[:severity]}"; end
end
class DomainBlockWorker; def self.perform_async(*a); $log << "worker #{a.join(" ")}"; end; end
class UnblockDomainService; def call(b); $log << "unblock #{b.domain}"; end; end
eval(ENV["GN_CODE"])
puts "LOG=" + $log.join(";")
RB
    BL='[{"id":1,"d":"alt.example","s":"suspend","m":1,"r":1,"o":0},{"id":2,"d":"schon.example","s":"suspend","m":1,"r":1,"o":0}]'
    irun() { GN_BLOCKS=$BL GN_FAIL=${2:-} GN_CODE=$MSTDN_IFTAS_APPLY_RB ruby "$ISTUB" 2>&1 <<<"$1" | tr '\n' ' '; }
    R=$(irun '{"add":[{"d":"neu.example","s":"suspend","m":1,"r":1,"o":0,"c":"x"},{"d":"schon.example","s":"suspend","m":1,"r":1,"o":0,"c":""}],"update":[{"d":"alt.example","s":"silence","m":0,"r":0,"o":0,"c":""}],"lift":["alt.example","fehlt.example"]}')
    [[ "$R" == *'"add":["neu.example"]'* && "$R" == *'"update":["alt.example"]'* && "$R" == *'"lift":["alt.example","fehlt.example"]'* && "$R" == *'create neu.example suspend true;worker 99;update alt.example silence;worker 1 true;unblock alt.example'* && "$R" != *'create schon.example'* ]]; t $(( $? == 0 )) "Ruby-Sperrliste: legt nur Fehlendes an (vorhandene nie doppelt), ändert, hebt auf; Worker wie in der Verwaltung"
    R=$(irun '{"add":[{"d":"a.example","s":"suspend","m":1,"r":1,"o":0,"c":""},{"d":"b.example","s":"suspend","m":1,"r":1,"o":0,"c":""}],"update":[],"lift":[]}' a.example)
    [[ "$R" == *'"add":["b.example"]'* && "$R" == *'"failed":["a.example"]'* ]]; t $(( $? == 0 )) "Ruby-Sperrliste: Fehler bei einer Domain stoppt die übrigen nicht"
    [[ "$(GN_BLOCKS=$BL GN_CODE=$MSTDN_IFTAS_DUMP_RB ruby -rjson -e 'class DomainBlock; def self.all; [Struct.new(:domain,:severity,:reject_media,:reject_reports,:obfuscate).new("Alt.Example","suspend",true,false,nil)]; end; end; eval(ENV["GN_CODE"])')" == 'GNIF=[{"d":"alt.example","s":"suspend","m":1,"r":0,"o":0}]' ]]; t $(( $? == 0 )) "Ruby-Sperrliste: Dump der vorhandenen Sperren (Domain klein, Flags 0/1)"
fi

# ---- Ko-fi-Link im Fuß (GhostNode-Fork): Patch + Konfiguration
KP="$HERE/../../server/themes/mastodon-kofi-linkfooter.patch"
[ -s "$KP" ]; t $(( $? == 0 )) "Ko-fi: Patch-Datei server/themes/mastodon-kofi-linkfooter.patch vorhanden"
grep -q "^+.*href={ghostnodeKofiUrl}" "$KP" && grep -q "^+.*target='_blank'" "$KP" && grep -q "^+.*rel='noopener noreferrer'" "$KP" && grep -q "^+.*☕ Tip Us (Ko-fi)" "$KP"; t $(( $? == 0 )) "Ko-fi: Link mit target _blank + rel noopener noreferrer, Text „☕ Tip Us (Ko-fi)“"
! grep -qiE '^\+.*(<script|src=|\.png|\.svg|ko-fi\.com/widget|storage\.ko-fi)' "$KP"; t $(( $? == 0 )) "Ko-fi: kein externes Skript, kein Logo/Bild"
grep -q '^+.*GHOSTNODE_KOFI' "$KP" && grep -q 'A-Za-z0-9_-\]{1,40}' "$KP" && grep -q '^+.*return\|^+.*: nil' "$KP"; t $(( $? == 0 )) "Ko-fi: URL nur aus GHOSTNODE_KOFI, Name geprüft, leer/ungültig = nil (kein Link)"
# Konfiguration: Vorgabe ghostnodelabs, leer = aus, ungültig = aus
( MSTDN_CONF=$T/nix.conf; unset MSTDN_KOFI; mstdn_load; [ "$MSTDN_KOFI" = ghostnodelabs ] ); t $(( $? == 0 )) "Ko-fi: Vorgabe ghostnodelabs"
( MSTDN_CONF=$T/nix.conf; MSTDN_KOFI=''; mstdn_load; [ -z "$MSTDN_KOFI" ] ); t $(( $? == 0 )) "Ko-fi: leere Konfiguration = Link aus"
( MSTDN_CONF=$T/nix.conf; MSTDN_KOFI='a/b"x'; mstdn_load; [ -z "$MSTDN_KOFI" ] ); t $(( $? == 0 )) "Ko-fi: ungültiger Name = Link aus"
MSTDN_KOFI=ghostnodelabs; [ -f "$MSTDN_ENV" ] || ( umask 077; : > "$MSTDN_ENV" ); mstdn_kofi_env; grep -qx 'GHOSTNODE_KOFI=ghostnodelabs' "$MSTDN_ENV"; t $(( $? == 0 )) "Ko-fi: Name kommt als GHOSTNODE_KOFI in mastodon.env"
MSTDN_KOFI=''; mstdn_kofi_env; ! grep -q '^GHOSTNODE_KOFI=' "$MSTDN_ENV"; t $(( $? == 0 )) "Ko-fi: leer entfernt die Zeile (kein Link)"
grep -q 'MSTDN_GN_ROLLEN_CSS MSTDN_KOFI$' "$RSRC"; t $(( $? == 0 )) "Ko-fi: MSTDN_KOFI wird in der Modul-Konfiguration gespeichert"
# Patch beim Bau: Fehler warnen nur
MSTDN_BUILD_LOG=$T/bau.log; : > "$MSTDN_BUILD_LOG"; MSTDN_THEMES_DIR="$HERE/../../server/themes"
KD=$T/kofidir; mkdir -p "$KD"; : > "$OUT"
mstdn_gn_patch_kofi "$KD"; rc=$?; is "$rc" "1" "Ko-fi: Patch passt nicht → Rückgabe 1 (Aufrufer baut weiter)"
grep -q '^WARN Ko-fi-Link: Patch passt nicht' "$OUT"; t $(( $? == 0 )) "Ko-fi: … mit Warnung statt Abbruch"
grep -q 'mstdn_gn_patch_kofi "$dir" || true' "$RSRC"; t $(( $? == 0 )) "Ko-fi: Aufruf im Bau mit „|| true“ (nie Abbruch)"
: > "$OUT"; ( MSTDN_THEMES_DIR=$T/leer; mstdn_gn_patch_kofi "$KD" ); is "$?" "1" "Ko-fi: Patch-Datei fehlt → Warnung, Rückgabe 1"
mkdir -p "$KD/app/javascript/mastodon/features/ui/components"; echo "const x = ghostnodeKofiUrl;" > "$KD/app/javascript/mastodon/features/ui/components/link_footer.tsx"
mstdn_gn_patch_kofi "$KD"; is "$?" "0" "Ko-fi: schon im Fork enthalten → nichts doppelt"
FORK=${MSTDN_FORK_SRC:-/home/user/mastodon}
if command -v git >/dev/null && git -C "$FORK" rev-parse -q --verify HEAD >/dev/null 2>&1 \
   && git -C "$FORK" cat-file -e HEAD:app/javascript/mastodon/features/ui/components/link_footer.tsx 2>/dev/null; then
    AD=$T/forkdir; mkdir -p "$AD"; git -C "$FORK" archive HEAD app lib | tar -x -C "$AD"; git -C "$AD" init -q . 2>/dev/null
    : > "$OUT"; mstdn_gn_patch_kofi "$AD"; is "$?" "0" "Ko-fi: Patch wendet sich auf den Fork-Stand an ($(git -C "$FORK" describe --tags 2>/dev/null || echo HEAD))"
    grep -q "href={ghostnodeKofiUrl}" "$AD/app/javascript/mastodon/features/ui/components/link_footer.tsx" && grep -q "ghostnode_kofi_url" "$AD/app/serializers/initial_state_serializer.rb" && grep -q "ghostnodeKofiUrl = getMeta" "$AD/app/javascript/mastodon/initial_state.ts"; t $(( $? == 0 )) "Ko-fi: Link, Serializer und initial_state nach dem Patch vorhanden"
else echo "  (Fork-Quelle nicht vorhanden – Anwendungstest übersprungen)"; fi

# ---- Einbindung
root_grep -q "msr_tick()" && root_grep -q "'mastodon', 'auto'" && root_grep -q "try: msr_tick()"; t $(( $? == 0 )) "Agent: jede Minute „mastodon auto“ (Rollen, Löschfristen, Sperrliste)"
grep -q 'sperrliste|blocklist) mstdn_iftas_cmd' "$RSRC" && grep -q 'konto|account) mstdn_installed' "$RSRC" && grep -q 'rollen|roles) mstdn_roles_sync full' "$RSRC" && grep -q '        auto) mstdn_auto ;;' "$RSRC"; t $(( $? == 0 )) "ghostnode mastodon: rollen, sperrliste, konto, auto"
grep -q 'mstdn_roles_sync full || true' "$RSRC" && grep -q 'mstdn_iftas_sync auto || true' "$RSRC"; t $(( $? == 0 )) "install/update: Rollen + Sperrliste (an) nach der Einrichtung"
ex=$(sed -n '/^MSTDN_ROLES_RB=/,/^puts "GNROLES="/p; /^MSTDN_SUSP_RB=/,/^else puts "GNSUSP=schritt" end/p; /^MSTDN_IFTAS_APPLY_RB=/,/^puts "GNIFAPPLY="/p' "$RSRC")
! grep -q "'" <<<"$(sed '/^MSTDN_[A-Z_]*_RB=/s/^[^=]*=.//; s/.$//' <<<"$ex" | sed 's/^puts "GNROLES.*//')" ; t $(( $? == 0 )) "Ruby-Skripte: keine einfachen Anführungszeichen (stecken in Bash-Strings)"

# Abzeichen: geänderte Bilder (z. B. Owner violett) ersetzen die alten Emojis; Owner-Farbe violett
root_grep -q 'bin/tootctl emoji import --unlisted --overwrite /tmp/gn-abzeichen.tar.gz'; t $(( $? == 0 )) "abzeichen: Import überschreibt geänderte Bilder"
grep -q "\['Owner',     '#7c3aed'" "$HERE/../../server/themes/mastodon-rollen.rb"; t $(( $? == 0 )) "Rolle Owner: Violett"

echo "mastodon_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
