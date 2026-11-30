#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# Tests für den öffentlichen Mailserver in server/ghostnode-root.sh (Block „gn-mail“ + Eingang im Block „gn-postfach“) – nur mit Mocks:
# kein echtes Postfix/rspamd, kein Docker, keine Firewall, kein Netz (dig/Port-25-Test sind Attrappen); alle Pfade in einem Wegwerf-Ordner.
# Geprüft: kein offenes Relay (reject_unauth_destination vor jedem permit für fremde Absender), postscreen, TLS-Pfade, Port 25 in ufw nur
# mit „mail an“, DKIM-Schlüssel 0600 (wird nie ausgegeben), rspamd als Milter, Relay-Umschaltung, „mail aus“ = Phase 1, Agent-Aufträge.
# Aufruf: bash tools/tests/mail_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
val() { sed -n "s/^$2 = //p" "$1"; }   # val DATEI PARAMETER → Wert in main.cf

bash -n "$SCRIPT"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Blöcke
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(sed -n '/^save_kv() {/,/^}/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-postfach/,/^# <<< gn-postfach/p' "$SCRIPT")"
eval "$(sed -n '/^# >>> gn-mail/,/^# <<< gn-mail/p' "$SCRIPT")"
declare -F mail_main_cf mail_master_cf_merge mail_sync mail_dkim_key mail_rspamd_files mail_on_cmd mail_off mail_check mail_dns cmd_mail >/dev/null; t $(( $? == 0 )) "gn-mail-Block gefunden"
OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "svc $*" >> "$LOG"; }; is_active() { return 0; }
ufw() { echo "ufw $*" >> "$LOG"; }; docker() { [ "$1 $2" = "network inspect" ] && [ -f "$T/net" ]; }
apt-get() { echo "apt-get $*" >> "$LOG"; }; dpkg() { [ -f "$T/pkg-$2" ]; }; debconf-set-selections() { cat >> "$LOG"; }
postfix() { echo "postfix $*" >> "$LOG"; [ ! -f "$T/postfix-bad" ]; }; postqueue() { echo "Mail queue is empty"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }; chown() { :; }
runuser() { echo "runuser $*" >> "$LOG"; case "$*" in *--export-addresses*) cat "$T/export.txt" ;; esac; }
PORT25=""; port_owner() { echo "$PORT25"; }; public_ip() { echo 203.0.113.7; }
mstdn_installed() { return 1; }; want() { [ "$1" = web ]; }
DOMAIN=example.org; APP_USER=ghostnode; WEB_DIR=$T/web; HAS_SYSTEMD=1; YES=1; c_b=; c_0=
mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/inbox-deliver.php"
PF_POSTFIX_DIR=$T/postfix; PF_SASL=$PF_POSTFIX_DIR/gn_sasl_passwd; PF_TRANSPORT_MAP=$PF_POSTFIX_DIR/gn_transport; PF_DROPIN_DIR=$T/systemd/postfix@-.service.d; PF_CONF=$CONF_DIR/postfach.conf
MAIL_RCPT_MAP=$PF_POSTFIX_DIR/gn_recipients; MAIL_SENDER_MAP=$PF_POSTFIX_DIR/gn_own_sender; MAIL_STATE=$T/state/mail.json; MAIL_DNS_CACHE=$T/state/mail-dns.state
MAIL_DKIM_DIR=$T/dkim; MAIL_RSPAMD_DIR=$T/rspamd; MAIL_CRON=$T/cron.d/ghostnode-mail; MAIL_F2B=$T/f2b/jail.d/ghostnode-mail.conf; MAIL_CERT_DIR=$T/le/ghostnode
mkdir -p "$PF_POSTFIX_DIR" "$T/state" "$T/cron.d" "$T/f2b/jail.d"
cat > "$T/master.orig" <<'EOF'
# Postfix master process configuration file (Ausschnitt wie Debian)
smtp      inet  n       -       y       -       -       smtpd
#smtp      inet  n       -       y       -       1       postscreen
#smtpd     pass  -       -       y       -       -       smtpd
#dnsblog   unix  -       -       y       -       0       dnsblog
#tlsproxy  unix  -       -       y       -       0       tlsproxy
submission inet n       -       y       -       -       smtpd
  -o syslog_name=postfix/submission
pickup    unix  n       -       y       60      1       pickup
EOF
cp "$T/master.orig" "$PF_POSTFIX_DIR/master.cf"
printf 'u1@post.example.org OK\nanna@example.org OK\npostmaster@example.org OK\nböse zeile; rm -rf / OK\nx@y OK extra\n' > "$T/export.txt"
touch "$T/pkg-postfix" "$T/pkg-rspamd" "$T/net"
SMTP_HOST=smtp.mail.example; SMTP_PORT=587; SMTP_USER=konto@example.org; SMTP_PASS='Geheim-Pass_123!x'
pf_load; PF_ON=1; PF_MSTDN_NET=1; pf_save

# ---- Mailserver aus: Phase 1 unverändert
pf_main_cf 1 1 > "$T/off.cf"
[ "$(val "$T/off.cf" inet_interfaces)" = "127.0.0.1, 10.95.25.1" ] && ! has "$T/off.cf" 'smtpd_milters|relay_recipient_maps|postscreen'; t $(( $? == 0 )) "mail aus: main.cf wie Phase 1 (nur lokal, kein Milter/postscreen)"
mail_master_cf_merge "$T/master.orig" 0 > "$T/m0"; cmp -s "$T/m0" "$T/master.orig"; t $(( $? == 0 )) "mail aus: master.cf unverändert"

# ---- Mailserver an: main.cf
MAIL_ON=1; MAIL_DOMAIN=example.org; MAIL_RELAY=0; MAIL_RBL=0; MAIL_VIRUS=0; MAIL_IPV6=0; mail_save
pf_mail_on; t $(( $? == 0 )) "mail.conf: MAIL_ON='1' erkannt"
pf_main_cf 1 0 > "$T/on.cf"
[ "$(val "$T/on.cf" inet_interfaces)" = all ] && [ "$(val "$T/on.cf" mynetworks)" = "127.0.0.0/8 10.95.25.0/28" ]; t $(( $? == 0 )) "mail an: lauscht öffentlich, mynetworks bleibt Loopback + Docker-Netz"
norelay() {   # norelay DATEI PARAM – vor reject_unauth_destination nur permit_mynetworks, danach kein bloßes „permit“
    local v tok seen=0; v=$(val "$1" "$2"); [ -n "$v" ] || return 1
    for tok in ${v//,/ }; do
        if [ "$tok" = reject_unauth_destination ]; then seen=1; continue; fi
        case "$tok" in permit|permit_auth_destination|permit_sasl_authenticated|permit_tls_*|permit_mx_backup|check_*_access) [ "$seen" = 1 ] && [ "$tok" != permit ] || return 1 ;; esac
        [ "$seen" = 0 ] && [ "$tok" != permit_mynetworks ] && return 1
    done
    [ "$seen" = 1 ]
}
norelay "$T/on.cf" smtpd_relay_restrictions && norelay "$T/on.cf" smtpd_recipient_restrictions; t $(( $? == 0 )) "kein offenes Relay: reject_unauth_destination steht vor jedem permit für fremde Absender ($(val "$T/on.cf" smtpd_recipient_restrictions))"
echo "smtpd_recipient_restrictions = permit_sasl_authenticated, permit_mynetworks, reject_unauth_destination" > "$T/bad.cf"; ! norelay "$T/bad.cf" smtpd_recipient_restrictions; t $(( $? == 0 )) "(Prüfung selbst erkennt ein permit vor reject_unauth_destination)"
! has "$T/on.cf" '^(smtpd_sasl_auth_enable|mynetworks_style|smtpd_client_restrictions = permit$)' && ! has "$T/on.cf" 'permit_auth_destination|0\.0\.0\.0/0'; t $(( $? == 0 )) "keine SMTP-Anmeldung, kein mynetworks_style, kein 0.0.0.0/0"
[ "$(val "$T/on.cf" relay_domains)" = "post.example.org example.org" ] && [ "$(val "$T/on.cf" relay_recipient_maps)" = "texthash:$MAIL_RCPT_MAP" ] && [ "$(val "$T/on.cf" recipient_delimiter)" = + ] && [ "$(val "$T/on.cf" smtpd_reject_unlisted_recipient)" = yes ]; t $(( $? == 0 )) "nur bekannte Empfänger (Liste der Webseite) für post.<domain> und <domain>"
has "$T/on.cf" '^smtpd_helo_restrictions = permit_mynetworks, reject_invalid_helo_hostname, reject_non_fqdn_helo_hostname$' && has "$T/on.cf" '^smtpd_sender_restrictions = permit_mynetworks, reject_non_fqdn_sender, reject_unknown_sender_domain, check_sender_access texthash:'; t $(( $? == 0 )) "HELO/Absender: reject_non_fqdn_*, reject_unknown_sender_domain, eigene Domain von außen gesperrt"
[ "$(val "$T/on.cf" message_size_limit)" = 10485760 ] && [ "$(val "$T/on.cf" smtpd_client_connection_rate_limit)" = 30 ] && [ "$(val "$T/on.cf" smtpd_client_event_limit_exceptions)" = '$mynetworks' ]; t $(( $? == 0 )) "10 MB, Ratenbegrenzung (anvil), lokale Dienste ausgenommen"
[ "$(val "$T/on.cf" smtpd_milters)" = inet:127.0.0.1:11332 ] && [ "$(val "$T/on.cf" non_smtpd_milters)" = '$smtpd_milters' ] && [ "$(val "$T/on.cf" milter_default_action)" = tempfail ]; t $(( $? == 0 )) "rspamd als Milter (auch für die Webseite per sendmail), Ausfall = zurückhalten"
[ "$(val "$T/on.cf" postscreen_greet_action)" = enforce ] && [ -z "$(val "$T/on.cf" postscreen_dnsbl_sites)" ]; t $(( $? == 0 )) "postscreen an, Sperrlisten standardmäßig aus"
[ "$(val "$T/on.cf" smtpd_tls_security_level)" = none ]; t $(( $? == 0 )) "ohne Zertifikat: kein TLS (statt kaputter Pfade)"
mkdir -p "$MAIL_CERT_DIR"; echo x > "$MAIL_CERT_DIR/fullchain.pem"; echo x > "$MAIL_CERT_DIR/privkey.pem"; pf_main_cf 1 0 > "$T/tls.cf"
[ "$(val "$T/tls.cf" smtpd_tls_cert_file)" = "$MAIL_CERT_DIR/fullchain.pem" ] && [ "$(val "$T/tls.cf" smtpd_tls_key_file)" = "$MAIL_CERT_DIR/privkey.pem" ] && [ "$(val "$T/tls.cf" smtpd_tls_security_level)" = may ]; t $(( $? == 0 )) "mit Zertifikat: TLS-Pfade des Let's-Encrypt-Zertifikats, opportunistisch"
[ "$(val "$T/on.cf" myhostname)" = mail.example.org ] && ! has "$T/on.cf" '^relayhost' && ! has "$T/on.cf" '^default_transport' && [ "$(val "$T/on.cf" smtp_tls_security_level)" = may ]; t $(( $? == 0 )) "Ausgang direkt: kein relayhost, keine Ablehnung, TLS wenn möglich, HELO mail.<domain>"
MAIL_RELAY=1; mail_save; pf_main_cf 1 1 > "$T/relay.cf"
[ "$(val "$T/relay.cf" relayhost)" = "[smtp.mail.example]:587" ] && [ "$(val "$T/relay.cf" smtp_tls_security_level)" = encrypt ] && ! grep -q "$SMTP_PASS" "$T/relay.cf" "$T/on.cf"; t $(( $? == 0 )) "MAIL_RELAY=1: über das SMTP-Konto (verschlüsselt), kein Zugang in main.cf"
MAIL_RELAY=0; MAIL_RBL=1; mail_save; pf_main_cf 1 0 > "$T/rbl.cf"; MAIL_RBL=0; mail_save
[ "$(val "$T/rbl.cf" postscreen_dnsbl_sites)" = 'zen.spamhaus.org*3' ]; t $(( $? == 0 )) "sperrlisten an: postscreen fragt zen.spamhaus.org"

# ---- master.cf
mail_master_cf_merge "$T/master.orig" 1 > "$T/m1"; mail_master_cf_merge "$T/m1" 1 > "$T/m2"
cmp -s "$T/m1" "$T/m2" && grep -qE '^smtp +inet +n +- +y +- +1 +postscreen$' "$T/m2" && grep -qE '^smtpd +pass ' "$T/m2" && grep -q '^#gn-mail# smtp      inet  n       -       y       -       -       smtpd$' "$T/m2" && [ "$(grep -cE '^smtp +inet' "$T/m2")" = 1 ]; t $(( $? == 0 )) "master.cf an: postscreen vor smtpd, alte smtp-Zeile auskommentiert, zweiter Lauf gleich"
grep -q '^submission inet' "$T/m2" && grep -q '^  -o syslog_name=postfix/submission' "$T/m2"; t $(( $? == 0 )) "master.cf an: andere Dienste bleiben unberührt"
mail_master_cf_merge "$T/m2" 0 > "$T/m3"; cmp -s "$T/m3" "$T/master.orig"; t $(( $? == 0 )) "master.cf aus: genau der alte Stand zurück"

# ---- setup_postbox mit Mailserver (alles gemockt, echtes openssl für den Schlüssel)
rm -rf "$MAIL_CERT_DIR"
( setup_postbox ) >> "$OUT" 2>&1; rc=$?
t $(( rc == 0 )) "setup_postbox (Mailserver an) läuft durch $(tail -3 "$OUT" | tr '\n' ' ')"
[ "$(stat -c '%a' "$MAIL_DKIM_KEY" 2>/dev/null)" = 600 ] && openssl rsa -in "$MAIL_DKIM_KEY" -noout -text 2>/dev/null | grep -q 'Private-Key: (2048 bit'; t $(( $? == 0 )) "DKIM: 2048-Bit-RSA-Schlüssel, 0600"
KEYLINE=$(sed -n 2p "$MAIL_DKIM_KEY"); ! grep -qF -- "$KEYLINE" "$OUT" "$LOG"; t $(( $? == 0 )) "privater DKIM-Schlüssel nie in Ausgabe/Befehlen"
[ "$(grep -v '^#' "$MAIL_RCPT_MAP")" = "$(printf 'u1@post.example.org OK\nanna@example.org OK\npostmaster@example.org OK')" ]; t $(( $? == 0 )) "Empfänger-Liste: nur gültige Zeilen aus der Webseite (kaputte/verdächtige verworfen)"
[ "$(grep -v '^#' "$PF_TRANSPORT_MAP")" = "$(printf 'post.example.org gnpostfach:\nexample.org gnpostfach:')" ] && grep -q '^example.org REJECT' "$MAIL_SENDER_MAP" && grep -q '^post.example.org REJECT' "$MAIL_SENDER_MAP"; t $(( $? == 0 )) "Transport für beide Domains, eigene Domains als Absender von außen gesperrt"
has "$PF_POSTFIX_DIR/main.cf" '^inet_interfaces = all$' && grep -qE '^smtp +inet .*postscreen$' "$PF_POSTFIX_DIR/master.cf" && grep -q '^gnpostfach unix' "$PF_POSTFIX_DIR/master.cf"; t $(( $? == 0 )) "Postfix: öffentliche main.cf, postscreen + Pipe in master.cf"
R=$MAIL_RSPAMD_DIR/local.d
grep -q 'bind_socket = "127.0.0.1:11332";' "$R/worker-proxy.inc" && grep -q 'milter = yes;' "$R/worker-proxy.inc" && grep -q 'controller.sock mode=0600' "$R/worker-controller.inc"; t $(( $? == 0 )) "rspamd: Milter nur auf 127.0.0.1:11332, Steuerung nur per Unix-Socket"
grep -q 'selector = "gn2026";' "$R/dkim_signing.conf" && grep -q "path = \"$MAIL_DKIM_KEY\";" "$R/dkim_signing.conf" && grep -q '"example.org" {' "$R/dkim_signing.conf" && grep -q 'reject = 15;' "$R/actions.conf" && grep -q 'add_header = 6;' "$R/actions.conf"; t $(( $? == 0 )) "rspamd: DKIM gn2026 für die Domain, Ablehnen ab 15, Spam-Markierung ab 6"
grep -q '"10.95.25.0/28"' "$R/options.inc" && ! grep -q '192.168\|172.16' "$R/options.inc" && grep -q 'enabled = false;' "$R/rbl.conf" && [ ! -f "$R/antivirus.conf" ] && grep -q 'remove = 1' "$R/milter_headers.conf"; t $(( $? == 0 )) "rspamd: nur eigene Netze lokal, Sperrlisten aus, ClamAV aus, fremde X-Spam-Köpfe entfernt"
grep -q '^ufw allow 25/tcp comment Mailserver (SMTP)$' "$LOG" && grep -q 'mail sync' "$MAIL_CRON" && grep -q 'mail check --leise' "$MAIL_CRON" && grep -q '^\[postfix\]' "$MAIL_F2B"; t $(( $? == 0 )) "an: ufw Port 25 öffentlich, Cron (Liste alle 2 min, DNS stündlich), fail2ban-Jail"
grep -q "runuser -u ghostnode -- php $WEB_DIR/tools/inbox-deliver.php --set-mail-domain=example.org" "$LOG"; t $(( $? == 0 )) "Webseite: mail_domain gesetzt"
python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["on"] is True and d["domain"]=="example.org" and d["dkim"] is True and d["dkim_selector"]=="gn2026" and d["relay"] is False else 1)' "$MAIL_STATE"; t $(( $? == 0 )) "mail.json für den Agent: gültiges JSON, ohne Schlüssel"
! grep -q 'PRIVATE\|BEGIN' "$MAIL_STATE"; t $(( $? == 0 )) "mail.json enthält keinen Schlüssel"
: > "$T/export.txt"; cp "$MAIL_RCPT_MAP" "$T/rcpt.before"; ( mail_sync ) >> "$OUT" 2>&1; rc=$?
[ "$rc" != 0 ] && cmp -s "$T/rcpt.before" "$MAIL_RCPT_MAP"; t $(( $? == 0 )) "leere Antwort der Webseite: alte Empfänger-Liste bleibt"
printf 'u1@post.example.org OK\nanna@example.org OK\npostmaster@example.org OK\n' > "$T/export.txt"; : > "$LOG"; ( mail_sync ) >> "$OUT" 2>&1
! grep -q 'postfix reload' "$LOG"; t $(( $? == 0 )) "gleiche Liste: kein Neuladen"
echo 'neu@example.org OK' >> "$T/export.txt"; ( mail_sync ) >> "$OUT" 2>&1; grep -q 'postfix reload' "$LOG" && grep -q '^neu@example.org OK$' "$MAIL_RCPT_MAP"; t $(( $? == 0 )) "geänderte Liste: neu geladen"
touch "$T/postfix-bad"; cp "$PF_POSTFIX_DIR/main.cf" "$T/main.good"; ( MAIL_IPV6=1; mail_save; setup_postbox ) >> "$OUT" 2>&1; rc=$?; rm -f "$T/postfix-bad"; MAIL_IPV6=0; mail_save
[ "$rc" != 0 ] && cmp -s "$T/main.good" "$PF_POSTFIX_DIR/main.cf"; t $(( $? == 0 )) "ungültige Konfiguration (postfix check) → alter Stand zurück"

# ---- DNS-Hilfe + Prüfung (dig ist eine Attrappe)
PUB=$(mail_dkim_pub)
mail_dns > "$T/dns.txt"
grep -q 'example.org\. *MX *10 mail.example.org\.' "$T/dns.txt" && grep -q 'mail.example.org\. *A *203.0.113.7' "$T/dns.txt" && grep -q '"v=spf1 mx -all"' "$T/dns.txt" \
    && grep -qF "gn2026._domainkey.example.org." "$T/dns.txt" && grep -qF "\"v=DKIM1; k=rsa; p=$PUB\"" "$T/dns.txt" && grep -qF '"v=DMARC1; p=quarantine; rua=mailto:postmaster@example.org"' "$T/dns.txt" && grep -q 'PTR.*203.0.113.7 → mail.example.org' "$T/dns.txt"; t $(( $? == 0 )) "mail dns: MX, A, SPF, DKIM (eigener Schlüssel), DMARC, PTR-Hinweis"
! grep -q 'PRIVATE\|BEGIN' "$T/dns.txt" && grep -q 'ALLE Mails' "$T/dns.txt"; t $(( $? == 0 )) "mail dns: nur der öffentliche Schlüssel, Warnung zum MX"
RD=$( MAIL_RELAY=1; mail_save; mail_dns ); grep -q 'include:<SPF-Eintrag des SMTP-Anbieters smtp.mail.example>' <<<"$RD"; t $(( $? == 0 )) "mail dns mit Relay: SPF-include des Anbieters"
MAIL_RELAY=0; mail_save
DKIMTXT="v=DKIM1; k=rsa; p=$PUB"
dig() {
    case "$*" in
        "+short MX example.org") echo "10 mail.example.org." ;;
        "+short A mail.example.org") echo 203.0.113.7 ;;
        "+short TXT example.org") echo '"v=spf1 mx -all"' ;;
        "+short TXT gn2026._domainkey.example.org") printf '"%s" "%s"\n' "${DKIMTXT:0:200}" "${DKIMTXT:200}" ;;
        "+short TXT _dmarc.example.org") echo '"v=DMARC1; p=quarantine; rua=mailto:postmaster@example.org"' ;;
        "+short -x 203.0.113.7") echo "mail.example.org." ;;
    esac
}
mail_check > /dev/null 2>&1; rc=$?
[ "$rc" = 0 ] && grep -q '^dkim=ok$' "$MAIL_DNS_CACHE" && grep -q '^ptr=ok$' "$MAIL_DNS_CACHE" && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d["dns"]["mx"]=="ok" and d["dns"]["dkim"]=="ok" and d["dns_time"]>0 else 1)' "$MAIL_STATE"; t $(( $? == 0 )) "mail check: alles passt (DKIM aus zwei TXT-Stücken zusammengesetzt) → Stand für die Admin-Karte"
DKIMTXT="v=DKIM1; k=rsa; p=AAAAfalsch"
mail_check --leise > /dev/null 2>&1; rc=$?
[ "$rc" != 0 ] && grep -q '^dkim=falsch$' "$MAIL_DNS_CACHE"; t $(( $? == 0 )) "mail check: fremder DKIM-Schlüssel im DNS → falsch"
dig() { :; }; mail_check --leise > /dev/null 2>&1
grep -q '^mx=fehlt$' "$MAIL_DNS_CACHE" && grep -q '^spf=fehlt$' "$MAIL_DNS_CACHE"; t $(( $? == 0 )) "mail check: fehlende Einträge → fehlt"

# ---- Ausgang testen + „mail an“ (automatische Relay-Wahl) + „mail aus“
sed -n '/^mail_tcp_probe() {/,/^}/p' "$SCRIPT" > "$T/probe"; grep -q 'QUIT' "$T/probe" && ! grep -qiE 'MAIL FROM|RCPT|DATA|EHLO' "$T/probe" && grep -q 'timeout 10' "$T/probe"; t $(( $? == 0 )) "test-ausgang: nur Verbindung + Gruß + QUIT, kurze Zeitgrenze – es wird nichts gesendet"
mail_tcp_probe() { echo "probe $*" >> "$LOG"; [ -f "$T/port25" ]; }
touch "$T/port25"; ( mail_test_out ) >> "$OUT" 2>&1; r1=$?; rm -f "$T/port25"; ( mail_test_out ) >> "$OUT" 2>&1; r2=$?
[ "$r1" = 0 ] && [ "$r2" != 0 ] && grep -q '^probe gmail-smtp-in.l.google.com 25$' "$LOG"; t $(( $? == 0 )) "test-ausgang: offen → 0, gesperrt → Fehler (Ziel gmail-smtp-in:25)"
MAIL_ON=0; MAIL_RELAY=auto; mail_save; : > "$LOG"; ARGS=(an --yes)
( cmd_mail ) >> "$OUT" 2>&1; rc=$?
[ "$rc" = 0 ] && grep -q "^MAIL_ON='1'" "$MAIL_CONF" && grep -q "^MAIL_RELAY='1'" "$MAIL_CONF" && has "$PF_POSTFIX_DIR/main.cf" '^relayhost = \[smtp.mail.example\]:587$'; t $(( $? == 0 )) "mail an: Port 25 nach außen zu + SMTP-Konto → MAIL_RELAY=1 automatisch, Versand über das Konto $(grep -E 'DIE|WARN' "$OUT" | tail -2 | tr '\n' ' ')"
: > "$LOG"; ARGS=(aus)
( cmd_mail ) >> "$OUT" 2>&1; rc=$?
[ "$rc" = 0 ] && grep -q "^MAIL_ON='0'" "$MAIL_CONF" && [ "$(val "$PF_POSTFIX_DIR/main.cf" inet_interfaces)" = "127.0.0.1, 10.95.25.1" ] && ! has "$PF_POSTFIX_DIR/main.cf" 'smtpd_milters|postscreen' && [ "$(grep -v '^#' "$PF_TRANSPORT_MAP")" = "post.example.org gnpostfach:" ]; t $(( $? == 0 )) "mail aus: Phase 1 zurück (nur lokal, kein Milter, nur post.<domain>)"
grep -q '^smtp      inet  n       -       y       -       -       smtpd$' "$PF_POSTFIX_DIR/master.cf" && ! grep -q 'postscreen$' <(grep -v '^#' "$PF_POSTFIX_DIR/master.cf") && ! grep -q '#gn-mail#' "$PF_POSTFIX_DIR/master.cf"; t $(( $? == 0 )) "mail aus: master.cf mit der alten smtp-Zeile"
grep -q '^ufw delete allow 25/tcp$' "$LOG" && [ ! -f "$MAIL_CRON" ] && [ ! -f "$MAIL_F2B" ] && grep -q 'svc stop rspamd' "$LOG" && grep -q -- '--set-mail-domain=$' "$LOG" && ! grep -q '^ufw allow 25' "$LOG"; t $(( $? == 0 )) "mail aus: Port 25 zu, Cron + Jail weg, rspamd gestoppt, Adressen in der Webseite aus"
python3 -I -c 'import json,sys; sys.exit(0 if json.load(open(sys.argv[1]))["on"] is False else 1)' "$MAIL_STATE" && [ -s "$MAIL_DKIM_KEY" ]; t $(( $? == 0 )) "mail aus: Karte zeigt aus, DKIM-Schlüssel bleibt (DNS bleibt gültig)"
MAIL_ON=1; mail_save; : > "$LOG"; ( pf_off ) >> "$OUT" 2>&1
grep -q "^MAIL_ON='0'" "$MAIL_CONF" && grep -q '^ufw delete allow 25/tcp$' "$LOG"; t $(( $? == 0 )) "postfach aus schaltet auch den Mailserver aus"
( ARGS=(relay vielleicht); cmd_mail ) >> "$OUT" 2>&1; rc=$?; [ "$rc" != 0 ]; t $(( $? == 0 )) "mail relay: nur an|aus|auto"
( MAIL_DOMAIN='evil;rm'; mail_save; ARGS=(an --yes); cmd_mail ) >> "$OUT" 2>&1; rc=$?; [ "$rc" != 0 ]; t $(( $? == 0 )) "ungültige Mail-Domain → nichts eingeschaltet"

# ---- Firewall: Port 25 öffentlich nur hier
[ "$(mail_ufw_rule)" = "allow 25/tcp" ] && [ "$(grep -c 'ufw \$(mail_ufw_rule)' "$SCRIPT")" = 1 ] && sed -n '/^mail_apply_host() {/,/^}/p' "$SCRIPT" | grep -B2 'ufw \$(mail_ufw_rule) comment' | grep -q 'if \[ "${1:-0}" = 1 \]'; t $(( $? == 0 )) "einzige öffentliche Port-25-Regel, nur im Zweig „Mailserver an“"
! grep -nE "ufw (allow|insert [0-9]+ allow) +(25|smtp)(/tcp)?( |\"|'|$)" "$SCRIPT" >/dev/null; t $(( $? == 0 )) "Script: sonst nirgends „ufw allow 25/smtp“"

# ---- Einbindung ins Script
grep -q '    mail|mailserver) cmd_mail ;;' "$SCRIPT" && grep -q '\[ "\$CMD" = mail \] && continue' "$SCRIPT" && grep -q 'migrate mail postfach instagram' "$SCRIPT"; t $(( $? == 0 )) "Befehl „ghostnode mail“ eingehängt (Hilfe, Tab-Vervollständigung)"
sed -n '/^setup_tls() {/,/^}/p' "$SCRIPT" | grep -q 'mh=mail.$(pf_mail_domain); all+=("$mh")' && grep -q 'systemctl try-reload-or-restart postfix' "$SCRIPT"; t $(( $? == 0 )) "Zertifikat: mail.<domain> im Webroot-Zertifikat, Postfix lädt nach Verlängerung neu"

# ---- Agent: Auftrag mail_server + Zahlen aus dem Protokoll
sed -n "/^def special_action(act, arg):/,/^    return None/p" "$SCRIPT" > "$T/sa.py"
sed -n "/^def kv_on(f, key):/,/^def status():/p" "$SCRIPT" | sed '$d' > "$T/mi.py"
mkdir -p "$T/etc2"; printf "PF_ON='1'\n" > "$T/etc2/postfach.conf"; printf "MAIL_ON='0'\n" > "$T/etc2/mail.conf"
python3 -I - "$T" <<'PY' > "$T/agent.log" 2>&1
import sys, os, re, json, time
T = sys.argv[1]
ROOT_SCRIPT = '/opt/x/ghostnode-root.sh'; S = T + '/state'; KEYRE = re.compile('x'); IPRE = re.compile('x'); SERVICES = {}
def unit(x): return x
exec(open(T + '/sa.py').read())
print('an', special_action('mail_server', 'an')[0])
print('aus', special_action('mail_server', 'aus')[0])
print('bad', special_action('mail_server', 'an; reboot')[0][0], special_action('mail_server', '')[0][0])
src = open(T + '/mi.py').read().replace("'/etc/ghostnode/", "T + '/etc2/")
def sh(cmd, t=20): return (0, '{"queue_id":"A"}\n{"queue_id":"B"}\n') if cmd[0] == 'postqueue' else (1, '')
def active(n): return True
def exists(n): return True
exec(src)
print('wanted', svc_wanted('postfix'), svc_wanted('rspamd'), svc_wanted('nginx'))
j = "postfix/pipe[1]: A: to=<a@example.org>, relay=gnpostfach, status=sent (delivered)\npostfix/smtp[2]: B: to=<x@gmail.com>, relay=gmail-smtp-in.l.google.com[1.2.3.4]:25, status=sent (250 ok)\npostfix/smtpd[3]: NOQUEUE: reject: RCPT from x: 550 5.1.1\npostfix/cleanup[4]: C: milter-reject: END-OF-MESSAGE from y: 5.7.1 Spam\npostfix/smtp[5]: D: to=<z@q.org>, status=bounced (host said 550)\n"
print('counts', json.dumps(mail_counts(1000, j), sort_keys=True))
json.dump({'on': True, 'domain': 'example.org', 'secret': 'nein', 'dkim': True}, open(S + '/mail.json', 'w'))
os.utime(S + '/mail-counts.json', (time.time(), time.time()))
mi = mail_info()
print('info', 'secret' in mi, mi['queue'], mi['last24']['in'], mi['postfix'])
PY
grep -q "^an \['bash', '/opt/x/ghostnode-root.sh', 'mail', 'an', '--yes'\]" "$T/agent.log" && grep -q "^aus \['bash', '/opt/x/ghostnode-root.sh', 'mail', 'aus', '--yes'\]" "$T/agent.log"; t $(( $? == 0 )) "Agent: mail_server an|aus → ghostnode mail an|aus $(head -c 300 "$T/agent.log")"
grep -q "^bad sh sh" "$T/agent.log"; t $(( $? == 0 )) "Agent: andere Argumente abgelehnt"
grep -q "^wanted True False True" "$T/agent.log"; t $(( $? == 0 )) "Agent: Postfix nur mit Postfach, rspamd nur mit Mailserver in der Dienste-Liste"
grep -q '^counts {"bounced": 1, "in": 1, "out": 1, "rejected": 2}' "$T/agent.log"; t $(( $? == 0 )) "Agent: 24-h-Zahlen aus dem Postfix-Protokoll (an, raus, abgewiesen, unzustellbar)"
grep -q '^info False 2 1 True' "$T/agent.log"; t $(( $? == 0 )) "Agent: mail.json nur mit bekannten Feldern weitergegeben, Warteschlange gezählt"
[[ "mail_server" =~ ^[a-z_]{2,20}$ ]] && grep -q "if act == 'mail_server':" "$SCRIPT" && grep -q "ok, why = superuser_ok(by)" "$SCRIPT"; t $(( $? == 0 )) "Agent: Auftragsname passt ins Muster, läuft durch die Superuser-Prüfung"

# Regression: „ghostnode mail init/dns“ lief ohne pf_load → PF_DOMAIN: unbound variable (set -u)
sed -n '/^mail_load() {/,/^}/p' "$SCRIPT" | grep -q '^    pf_load'; t $(( $? == 0 )) "mail_load lädt auch die Postfach-Einstellungen (PF_DOMAIN) – kein Abbruch unter set -u"
( set -u; unset PF_DOMAIN; eval "$(sed -n '/^pf_load() {/p' "$SCRIPT")"; eval "$(sed -n '/^mail_load() {/,/^}/p' "$SCRIPT")"; PF_CONF=/nonexistent MAIL_CONF=/nonexistent DOMAIN=example.org; mail_load >/dev/null 2>&1; [ "$PF_DOMAIN" = post.example.org ] ); t $(( $? == 0 )) "mail_load setzt PF_DOMAIN auch ohne postfach.conf"
echo "mail_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
