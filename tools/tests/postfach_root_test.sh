#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht
# Tests für das interne Postfach in server/ghostnode-root.sh (Block „gn-postfach“) – nur mit Mocks:
# kein echtes Postfix, kein Docker, keine Firewall, kein Netz; alle Pfade zeigen in einen Wegwerf-Ordner.
# Aufruf: bash tools/tests/postfach_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Blöcke herauslösen (Postfach + Mastodon für die Compose-/env-Funktionen), Umgebung nachbilden
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(sed -n '/^MSTDN_VERSION=/p; /^MSTDN_IMAGE=/p; /^MSTDN_STREAMING_IMAGE=/p; /^MSTDN_PG_IMAGE=/p; /^MSTDN_KV_IMAGE=/p; /^rand() {/p; /^save_kv() {/,/^}/p' "$RSRC")"
eval "$(root_block mastodon)"
eval "$(root_block postfach)"
declare -F setup_postbox pf_main_cf pf_master_cf_merge pf_pelican_mail pf_mastodon_mail pf_mstdn_vars cmd_postfach pf_in_interfaces pf_in_networks >/dev/null; t $(( $? == 0 )) "gn-postfach-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "svc $*" >> "$LOG"; }; is_active() { return 0; }
ufw() { echo "ufw $*" >> "$LOG"; }; docker() { echo "docker $*" >> "$LOG"; [ "$1 $2" = "network inspect" ] && [ -f "$T/net" ] && return 0; [ "$1 $2" = "network create" ] && touch "$T/net"; [ "$1 $2" != "network inspect" ]; }
apt-get() { echo "apt-get $*" >> "$LOG"; }; dpkg() { [ -f "$T/postfix-installed" ]; }; debconf-set-selections() { cat >> "$LOG"; }
postfix() { echo "postfix $*" >> "$LOG"; [ ! -f "$T/postfix-bad" ]; }
runuser() { echo "runuser $*" >> "$LOG"; }; systemctl() { echo "systemctl $*" >> "$LOG"; }
PORT25=""; port_owner() { echo "$PORT25"; }
DOMAIN=example.org; APP_USER=ghostnode; WEB_DIR=$T/web; HAS_SYSTEMD=1; c_b=; c_0=
mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/inbox-deliver.php"
PF_POSTFIX_DIR=$T/postfix; PF_SASL=$PF_POSTFIX_DIR/gn_sasl_passwd; PF_TRANSPORT_MAP=$PF_POSTFIX_DIR/gn_transport; PF_DROPIN_DIR=$T/systemd/postfix@-.service.d; PF_CONF=$CONF_DIR/postfach.conf
mkdir -p "$PF_POSTFIX_DIR"; printf 'smtp      inet  n       -       y       -       -       smtpd\npickup    unix  n       -       y       60      1       pickup\n' > "$PF_POSTFIX_DIR/master.cf"
mstdn_installed() { [ -f "$T/mstdn" ]; }
SMTP_HOST=smtp.mail.example; SMTP_PORT=587; SMTP_USER=konto@example.org; SMTP_PASS='Geheim-Pass_123!x'; SMTP_FROM=noreply@example.org
pf_load

# ---- main.cf: Eingang nur lokal, kein offenes Relay
pf_main_cf 1 1 > "$T/main1.cf"; pf_main_cf 0 0 > "$T/main0.cf"
has "$T/main1.cf" '^inet_interfaces = 127\.0\.0\.1, 10\.95\.25\.1$'; t $(( $? == 0 )) "main.cf: inet_interfaces = Loopback + Gateway des Docker-Netzes"
has "$T/main0.cf" '^inet_interfaces = 127\.0\.0\.1$'; t $(( $? == 0 )) "main.cf ohne Docker-Netz: nur 127.0.0.1"
! grep -hE '^inet_interfaces.*(0\.0\.0\.0|\ball\b|::)' "$T/main1.cf" "$T/main0.cf" >/dev/null; t $(( $? == 0 )) "main.cf: nie 0.0.0.0 / all / IPv6-Joker"
[ "$(sed -n 's/^mynetworks = //p' "$T/main1.cf")" = "127.0.0.0/8 10.95.25.0/28" ] && [ "$(sed -n 's/^mynetworks = //p' "$T/main0.cf")" = "127.0.0.0/8" ]; t $(( $? == 0 )) "main.cf: mynetworks nur Loopback (+ Bridge-Netz)"
has "$T/main1.cf" '^smtpd_relay_restrictions = permit_mynetworks, reject_unauth_destination$' && has "$T/main1.cf" '^smtpd_recipient_restrictions = permit_mynetworks, reject_unauth_destination$'; t $(( $? == 0 )) "main.cf: Weiterleitung nur für mynetworks (kein offenes Relay)"
has "$T/main1.cf" '^relay_domains = post\.example\.org$' && has "$T/main1.cf" '^mydestination =$' && has "$T/main1.cf" '^message_size_limit = 5242880$' && has "$T/main1.cf" '^gnpostfach_destination_recipient_limit = 1$'; t $(( $? == 0 )) "main.cf: nur post.<domain> wird angenommen, 5 MB, ein Empfänger je Zustellung"
has "$T/main1.cf" '^relayhost = \[smtp\.mail\.example\]:587$' && has "$T/main1.cf" '^smtp_tls_security_level = encrypt$' && has "$T/main1.cf" "^smtp_sasl_password_maps = texthash:$PF_SASL\$"; t $(( $? == 0 )) "main.cf mit SMTP-Konto: Weitergabe nach außen nur verschlüsselt über das Konto"
! grep -q "$SMTP_PASS" "$T/main1.cf" && ! grep -q "$SMTP_USER" "$T/main1.cf"; t $(( $? == 0 )) "main.cf enthält keinen Zugang"
has "$T/main0.cf" '^default_transport = error:' && has "$T/main0.cf" '^relay_transport = error:' && ! has "$T/main0.cf" '^relayhost'; t $(( $? == 0 )) "ohne SMTP-Konto: Mails nach außen klar abgelehnt"
SMTP_PORT=465 pf_main_cf 1 1 | grep -q '^smtp_tls_wrappermode = yes$'; t $(( $? == 0 )) "Port 465: TLS-Wrapper"

# ---- master.cf: eigener Pipe-Transport als Web-Benutzer, idempotent
pf_master_cf_merge "$PF_POSTFIX_DIR/master.cf" > "$T/m1"; pf_master_cf_merge "$T/m1" > "$T/m2"
cmp -s "$T/m1" "$T/m2" && [ "$(grep -c '^gnpostfach unix' "$T/m2")" = 1 ] && grep -q '^smtp      inet' "$T/m2"; t $(( $? == 0 )) "master.cf: Block einmal, zweiter Lauf ändert nichts, Rest bleibt"
grep -q "flags=Rq user=ghostnode argv=.*php $WEB_DIR/tools/inbox-deliver.php \${recipient}" "$T/m2" && ! grep -q 'user=root' "$T/m2"; t $(( $? == 0 )) "master.cf: Pipe an tools/inbox-deliver.php als Web-App-Benutzer (nie root)"

# ---- setup_postbox (alles gemockt)
touch "$T/postfix-installed" "$T/mstdn"
( setup_postbox ) >> "$OUT" 2>&1; rc=$?
t $(( rc == 0 )) "setup_postbox läuft durch $(tail -3 "$OUT" | tr '\n' ' ')"
[ "$(stat -c '%a' "$PF_SASL" 2>/dev/null)" = 600 ] && [ "$(cat "$PF_SASL")" = "[smtp.mail.example]:587 konto@example.org:$SMTP_PASS" ]; t $(( $? == 0 )) "SASL-Datei 0600 mit dem Zugang (texthash)"
! grep -q -- "$SMTP_PASS" "$OUT" "$LOG"; t $(( $? == 0 )) "Passwort nie in Ausgabe/Befehlen"
grep -q 'inet_interfaces = 127.0.0.1, 10.95.25.1' "$PF_POSTFIX_DIR/main.cf" && grep -q 'docker network create --driver bridge --subnet 10.95.25.0/28 --gateway 10.95.25.1 -o com.docker.network.bridge.name=gn-mail0' "$LOG"; t $(( $? == 0 )) "Docker-Netz mit festem Bereich + Bridge-Name, Postfix lauscht dort"
[ "$(cat "$PF_TRANSPORT_MAP" | tail -1)" = "post.example.org gnpostfach:" ]; t $(( $? == 0 )) "Transport: post.<domain> → Pipe"
grep -q '^After=docker.service' "$PF_DROPIN_DIR/ghostnode.conf" && grep -q '^Restart=on-failure' "$PF_DROPIN_DIR/ghostnode.conf"; t $(( $? == 0 )) "systemd: Postfix nach Docker, Neustart bei Fehler (Bridge-Adresse)"
grep -q "runuser -u ghostnode -- php $WEB_DIR/tools/inbox-deliver.php --set-domain=post.example.org" "$LOG"; t $(( $? == 0 )) "Domain an die Webseite (inbox_domain)"
[ "$(grep '^ufw' "$LOG")" = "ufw allow in on gn-mail0 to 10.95.25.1 port 25 proto tcp comment Postfach (nur Docker-Netz)" ]; t $(( $? == 0 )) "ufw: Port 25 nur über die Docker-Bridge an die Gateway-Adresse – nichts Öffentliches"
grep -q '^PF_ON=.1.' "$PF_CONF" && grep -q '^PF_MSTDN_NET=.1.' "$PF_CONF"; t $(( $? == 0 )) "Zustand gespeichert"
cp "$PF_POSTFIX_DIR/main.cf" "$T/main.before"; : > "$LOG"; ( setup_postbox ) >> "$OUT" 2>&1
cmp -s "$T/main.before" "$PF_POSTFIX_DIR/main.cf" && ! grep -q 'network create' "$LOG"; t $(( $? == 0 )) "zweiter Lauf: gleiche Konfiguration, Netz nicht neu angelegt"
touch "$T/postfix-bad"; echo "# alt" > "$PF_POSTFIX_DIR/main.cf"; ( setup_postbox ) >> "$OUT" 2>&1; rc=$?; rm -f "$T/postfix-bad"
[ "$rc" != 0 ] && [ "$(cat "$PF_POSTFIX_DIR/main.cf")" = "# alt" ]; t $(( $? == 0 )) "ungültige Konfiguration (postfix check) → alter Stand zurück"
( SMTP_PASS='mit leerzeichen'; setup_postbox ) >> "$OUT" 2>&1
[ ! -f "$PF_SASL" ] && grep -q '^default_transport = error:' "$PF_POSTFIX_DIR/main.cf"; t $(( $? == 0 )) "unbrauchbarer Zugang: keine SASL-Datei, Ablehnung nach außen"
( setup_postbox ) >> "$OUT" 2>&1
PORT25=nginx; ( setup_postbox ) >> "$OUT" 2>&1; rc=$?; PORT25=""
[ "$rc" != 0 ] && grep -q 'Port 25 ist von „nginx“ belegt' "$OUT"; t $(( $? == 0 )) "fremdes Programm auf Port 25 → nichts eingerichtet"
( PF_ON=0; pf_save; : > "$LOG"; setup_postbox; ! grep -q postfix "$LOG" ) >> "$OUT" 2>&1; t $(( $? == 0 )) "„postfach aus“ bleibt aus (update richtet nichts ein)"
PF_ON=1; PF_MSTDN_NET=1; pf_save

# ---- Firewall: Port 25 nie allgemein offen (ganzes Script)
! grep -nE "ufw (allow|insert [0-9]+ allow) +(25|smtp)(/tcp)?( |\"|'|$)" "$RSRC" >/dev/null && ! root_grep -nE 'known=".* 25 ' >/dev/null; t $(( $? == 0 )) "Script: nirgends „ufw allow 25/smtp“, 25 nicht in den bekannten öffentlichen Ports"
[ "$(pf_ufw_rule)" = "allow in on gn-mail0 to 10.95.25.1 port 25 proto tcp" ]; t $(( $? == 0 )) "einzige Port-25-Regel: Schnittstelle + Ziel festgelegt"

# ---- Gameserver-Panel: Mail-Einstellungen (nur Vorgaben ersetzen)
PEL_DIR=$T/pelican; mkdir -p "$PEL_DIR"; PEL_USER=$(id -un)
eval "$(sed -n '/^pel_env_set() {/,/^}/p; /^pel_env_get() {/p' "$RSRC")"
pel_artisan() { echo "artisan $*" >> "$LOG"; }
printf 'APP_URL=https://panel.example.org\nMAIL_MAILER=log\n' > "$PEL_DIR/.env"
pf_pelican_mail
[ "$(pel_env_get MAIL_MAILER)/$(pel_env_get MAIL_HOST)/$(pel_env_get MAIL_PORT)/$(pel_env_get MAIL_SCHEME)/$(pel_env_get MAIL_FROM_ADDRESS)" = "smtp/127.0.0.1/25/smtp/panel@example.org" ] && [ "$(pel_env_get MAIL_FROM_NAME)" = '"GhostNode Gameserver"' ] && [ "$(stat -c '%a' "$PEL_DIR/.env")" = 600 ]; t $(( $? == 0 )) "Panel: MAIL_* auf 127.0.0.1:25 ohne Anmeldung, Absender panel@<domain>, .env bleibt 0600"
printf 'MAIL_MAILER=smtp\nMAIL_HOST=smtp.eigen.example\n' > "$PEL_DIR/.env"; pf_pelican_mail
[ "$(pel_env_get MAIL_HOST)" = smtp.eigen.example ] && ! grep -q MAIL_FROM "$PEL_DIR/.env"; t $(( $? == 0 )) "Panel: eigene Mail-Einstellung bleibt unverändert"

# ---- Mastodon: SMTP-Zeilen + Compose-Netz
MSTDN_COMPOSE_DIR=$T/opt/mastodon; MSTDN_DATA=$T/mdata; MSTDN_ENV=$CONF_DIR/mastodon.env; mstdn_load
printf '# test\nLOCAL_DOMAIN=social.example.org\nSMTP_SERVER=smtp.mail.example\nSMTP_PORT=587\nSMTP_LOGIN=konto@example.org\nSMTP_PASSWORD=x\nSMTP_AUTH_METHOD=plain\nSMTP_ENABLE_STARTTLS=auto\n' > "$MSTDN_ENV"
pf_mastodon_mail
[ "$(mstdn_env_get SMTP_SERVER)/$(mstdn_env_get SMTP_PORT)/$(mstdn_env_get SMTP_AUTH_METHOD)/$(mstdn_env_get SMTP_ENABLE_STARTTLS)/$(mstdn_env_get SMTP_OPENSSL_VERIFY_MODE)/$(mstdn_env_get SMTP_FROM_ADDRESS)" = "10.95.25.1/25/none/never/none/social@example.org" ] \
    && ! grep -qE '^SMTP_(LOGIN|PASSWORD)=' "$MSTDN_ENV" && grep -q '^LOCAL_DOMAIN=social.example.org' "$MSTDN_ENV"; t $(( $? == 0 )) "Mastodon: Vorgabe-SMTP → Postfix am Gateway, ohne Anmeldung/STARTTLS, Absender social@<domain>"
printf 'SMTP_SERVER=smtp.eigen.example\nSMTP_PORT=2525\n' > "$MSTDN_ENV"; pf_mastodon_mail
[ "$(mstdn_env_get SMTP_SERVER)/$(mstdn_env_get SMTP_PORT)" = "smtp.eigen.example/2525" ]; t $(( $? == 0 )) "Mastodon: eigener SMTP-Server bleibt"
MSTDN_MAIL_NETS=""; MSTDN_MAIL_NETDEF=""; mstdn_compose_yml > "$T/c0.yml"
pf_mstdn_vars; mstdn_compose_yml > "$T/c1.yml"
grep -q '^  ghostnode_mail:$' "$T/c1.yml" && grep -q '^    external: true$' "$T/c1.yml" && grep -q '^    name: ghostnode-mail$' "$T/c1.yml" && [ "$(grep -c 'networks: \[external_network, internal_network, ghostnode_mail\]' "$T/c1.yml")" = 2 ]; t $(( $? == 0 )) "Compose: web + sidekiq im externen Netz ghostnode-mail"
! grep -q ghostnode_mail "$T/c0.yml" && [ "$(grep -c 'networks: \[external_network, internal_network\]' "$T/c0.yml")" = 3 ]; t $(( $? == 0 )) "Compose ohne Postfach: unverändert"
( PF_ON=0; pf_save; pf_mstdn_vars; [ -z "$MSTDN_MAIL_NETS" ] ); t $(( $? == 0 )) "Postfach aus → kein Netz in Compose"

echo "postfach_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
