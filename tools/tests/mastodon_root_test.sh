#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2218   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für die optionale Mastodon-Rolle in server/ghostnode-root.sh (Block „gn-mastodon“) – nur mit Mocks:
# kein Docker, kein Netz, keine Dienste; alle Pfade zeigen in einen Wegwerf-Ordner. Aufruf: bash tools/tests/mastodon_root_test.sh
# (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
is() { [ "$1" = "$2" ] && t 1 "$3" || t 0 "$3 (erwartet „$2“, bekommen „$1“)"; }

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Block herauslösen (+ feste Abbilder, rand, save_kv), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(sed -n '/^MSTDN_VERSION=/p; /^MSTDN_IMAGE=/p; /^MSTDN_STREAMING_IMAGE=/p; /^MSTDN_PG_IMAGE=/p; /^MSTDN_KV_IMAGE=/p; /^rand() {/p; /^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mastodon/,/^# <<< gn-mastodon/p' "$SCRIPT")"
declare -F mstdn_install mstdn_compose_yml mstdn_env_ensure mstdn_nginx_conf mstdn_remove cmd_mastodon >/dev/null; t $(( $? == 0 )) "gn-mastodon-Block gefunden"
OUT=$T/out.log; : > "$OUT"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }   # Aufrufe, die abbrechen sollen, laufen in einer Subshell ( … )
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
! grep -q '0\.0\.0\.0\|network_mode: *host\|privileged' <<<"$Y"; t $(( $? == 0 )) "Compose: kein 0.0.0.0, kein Host-Netz, nicht privilegiert"
is "$(grep -c '^    image: ' <<<"$Y")" "5" "Compose: fünf Dienste mit Abbild"
is "$(grep '^    image: ' <<<"$Y" | grep -cE '@sha256:[0-9a-f]{64}$')" "5" "Compose: jedes Abbild mit Digest"
grep -qx "    image: $MSTDN_IMAGE" <<<"$Y" && grep -qx "    image: $MSTDN_STREAMING_IMAGE" <<<"$Y"; t $(( $? == 0 )) "Compose: Mastodon-Abbilder aus den festen Werten"
db=$(awk '/^  db:/{f=1;next} /^  [a-z]+:/{f=0} f' <<<"$Y"); kv=$(awk '/^  redis:/{f=1;next} /^  [a-z]+:/{f=0} f' <<<"$Y")
grep -q "env_file: $MSTDN_DB_ENV" <<<"$db" && ! grep -q "$MSTDN_ENV\$" <<<"$db"; t $(( $? == 0 )) "Compose: PostgreSQL bekommt nur mastodon-db.env (nicht die übrigen Geheimnisse)"
grep -q 'networks: \[internal_network\]' <<<"$db" && grep -q 'networks: \[internal_network\]' <<<"$kv" && ! grep -q ports <<<"$db$kv"; t $(( $? == 0 )) "Compose: Datenbank + Valkey nur im internen Netz, ohne Ports"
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
grep -qx 'DB_HOST=db' "$MSTDN_ENV" && grep -qx 'REDIS_HOST=redis' "$MSTDN_ENV" && grep -qx 'ES_ENABLED=false' "$MSTDN_ENV"; t $(( $? == 0 )) "Datenbank/Valkey über Dienstnamen, ohne Elasticsearch"
grep -qx "SMTP_PASSWORD='Sm#tp Geh3im!x'" "$MSTDN_ENV" && grep -qx 'SMTP_SERVER=smtp.example.org' "$MSTDN_ENV" && grep -qx 'SMTP_ENABLE_STARTTLS=auto' "$MSTDN_ENV"
t $(( $? == 0 )) "Mail: vorhandener SMTP-Zugang übernommen (Sonderzeichen sicher in '…')"
[ "$(mstdn_env_get SMTP_PASSWORD)" = 'Sm#tp Geh3im!x' ]; t $(( $? == 0 )) "mstdn_env_get liest Werte in Anführungszeichen zurück"
! grep -qF -e "$DBP" -e "$SKB" -e 'Geh3im' <<<"$shown$(cat "$OUT")"; t $(( $? == 0 )) "mstdn_env_ensure: keine Geheimnisse auf dem Bildschirm"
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
! grep -qiE '@import|url\(' "$CSSF"; t $(( $? == 0 )) "Theme: kein @import, keine url() (nichts von fremden Servern)"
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
unset -f mstdn_theme_apply; eval "$(sed -n '/^mstdn_theme_apply() {/,/^}/p' "$SCRIPT")"
( unset MSTDN_THEME; sed -i '/^MSTDN_THEME=/d' "$MSTDN_CONF"; mstdn_load; [ "$MSTDN_THEME" = 1 ] ); t $(( $? == 0 )) "MSTDN_THEME fehlt in alter mastodon.conf → Standard an"
grep -q 'if \[ "\$MSTDN_THEME" = 1 \]; then mstdn_theme_apply an || true; fi' "$SCRIPT"; t $(( $? == 0 )) "install/update: Look automatisch (Fehler halten nichts auf)"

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
grep -q '^  mastodon \[status|install|update|remove|logs\]' "$SCRIPT" && grep -q '^           theme \[an|aus\]   *GhostNode-Look (eigenes CSS' "$SCRIPT"; t $(( $? == 0 )) "Hilfe: mastodon (+ theme)"
grep -q 'install --rolle=social' "$SCRIPT"; t $(( $? == 0 )) "Hilfe: install --rolle=social"
grep -q 'pma pelican mastodon login' "$SCRIPT" && grep -q 'compgen -W "zu antrag offen"' "$SCRIPT"; t $(( $? == 0 )) "Tab-Vervollständigung: mastodon + register"
grep -q "case \"\$ROLLE_OPT\" in ''|panel|social)" "$SCRIPT"; t $(( $? == 0 )) "install --rolle=social erlaubt"
grep -q 'if mstdn_installed; then ( mstdn_install ) || warn "Mastodon: Update' "$SCRIPT"; t $(( $? == 0 )) "update: nur wenn eingerichtet, eigene Subshell"
grep -q 'if mstdn_installed; then mstdn_check; fi' "$SCRIPT"; t $(( $? == 0 )) "check: Mastodon-Prüfung nur wenn eingerichtet"
grep -q "out\['mastodon'\] = m" "$SCRIPT"; t $(( $? == 0 )) "Agent: Status für die Admin-Karte"
! grep -nE 'ufw allow[^#]*(18095|18096|3000|4000)' "$SCRIPT" >/dev/null; t $(( $? == 0 )) "Firewall: Mastodon-Ports werden nie geöffnet"

echo "mastodon_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
