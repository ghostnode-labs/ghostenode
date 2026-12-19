#!/usr/bin/env bash
# shellcheck disable=SC2034,SC1111,SC2317,SC2319,SC2016   # Variablen werden von eval-geladenen Funktionen gelesen; „…“ ist Absicht; Mocks werden indirekt aufgerufen
# Tests für die Mail-Programme und den Webmailer in server/ghostnode-root.sh (Block „gn-mailprog“ + Einhängepunkte in gn-postfach/gn-mail/gn-fw) –
# nur mit Mocks: kein echtes Dovecot/Postfix/nginx, keine Firewall, kein Netz (Downloads sind lokale Attrappen, gpg ist eine Attrappe),
# alle Pfade in einem Wegwerf-Ordner. Geprüft: Dovecot-Konfiguration (nur TLS, kein PAM/System-Konten, Helfer, Maildir, Sieve), Postfix
# (Submission nur angemeldet + TLS, eigene Absender, Policy, Port 25 ohne Anmeldung, Kopie per LMTP), Listen aus der Webseite, Helfer
# (kein Passwort in Argumenten), Geheimnisse nie auf dem Bildschirm/in Befehlszeilen, Ports/Firewall/geschützte Ports, an/aus, idempotent,
# Roundcube: feste Version, Prüfsumme + Signatur (fail closed), Konfiguration ohne Geheimnisse, nginx-Block, OIDC-App, Backup-Hook.
# Aufruf: bash tools/tests/mailprog_root_test.sh   (läuft auch am Ende von tools/tests/server_root_test.sh mit)
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd); SCRIPT="$HERE/../../server/ghostnode-root.sh"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
. "$HERE/lib/rootsrc.sh"; RSRC=$(root_src_file)   # gesamter Quelltext (Einstieg + lib + module)
eval "$(root_func conf_source_ok)"   # S2: Einstellungsdateien nur geladen, wenn nur root (bzw. der Testbenutzer) sie ändern kann
PASS=0; FAILN=0
t() { if [ "$1" = 1 ]; then PASS=$((PASS + 1)); else FAILN=$((FAILN + 1)); echo "✖ $2"; fi; }
has() { grep -qE -- "$2" "$1"; }
hasf() { grep -qF -- "$2" "$1"; }
val() { sed -n "s/^$2 = //p" "$1"; }

bash -n "$RSRC"; t $(( $? == 0 )) "bash -n ghostnode-root.sh"

# ---- Umgebung + Blöcke
CONF_DIR=$T/etc; mkdir -p "$CONF_DIR"; CONF=$CONF_DIR/setup.conf; : > "$CONF"
eval "$(root_func save_kv)"
eval "$(sed -n '/^RC_VERSION=/,/^RC_KEY_URL2=/p' "$RSRC")"
eval "$(root_block postfach)"
eval "$(sed -n '/^# >>> gn-mail /,/^# <<< gn-mail$/p' "$RSRC")"
eval "$(root_block mailprog)"
eval "$(root_block fw)"
declare -F mp_dovecot_conf mp_master_cf_merge mp_main_cf_extra mp_sync mp_prepare mp_apply_host mp_on_cmd mp_off_cmd rcw_fetch rcw_config rcw_install rcw_off cmd_mailprog cmd_webmail >/dev/null; t $(( $? == 0 )) "gn-mailprog-Block gefunden"
[[ "$RC_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] && [[ "$RC_SHA256" =~ ^[0-9a-f]{64}$ ]] && [[ "$RC_GPG_FPR" =~ ^[0-9A-F]{40}$ ]] && [[ "$RC_URL" == https://github.com/roundcube/roundcubemail/releases/download ]]; t $(( $? == 0 )) "Roundcube: feste Version, SHA-256, Fingerabdruck, Quelle GitHub-Releases"

OUT=$T/out.log; : > "$OUT"; LOG=$T/cmd.log; : > "$LOG"
step() { echo "STEP $*" >> "$OUT"; }; ok() { echo "OK $*" >> "$OUT"; }; warn() { echo "WARN $*" >> "$OUT"; }; fail() { echo "FAIL $*" >> "$OUT"; }
die() { echo "DIE $*" >> "$OUT"; exit 1; }
svc() { echo "svc $*" >> "$LOG"; }; is_active() { return 0; }
ufw() { echo "ufw $*" >> "$LOG"; }; docker() { return 1; }
apt-get() { echo "apt-get $*" >> "$LOG"; [ -f "$T/apt-bad" ] && return 100; [ -x "$MP_POLICY_RC" ] && sh "$MP_POLICY_RC" >/dev/null 2>&1; echo "policy-rc=$?" >> "$LOG"; for a in "$@"; do case "$a" in dovecot-*) touch "$T/pkg-$a" ;; esac; done; }
install_quiet() { echo "install_quiet $*" >> "$LOG"; }
dpkg() { if [ "$1" = --compare-versions ]; then command dpkg "$@"; return; fi; [ -f "$T/pkg-$2" ]; }; debconf-set-selections() { cat >> "$LOG"; }
postfix() { echo "postfix $*" >> "$LOG"; [ ! -f "$T/postfix-bad" ]; }; postqueue() { echo "Mail queue is empty"; }
systemctl() { echo "systemctl $*" >> "$LOG"; }; chown() { echo "chown $*" >> "$LOG"; }
id() { case "$*" in "-u vmail") [ -f "$T/user-vmail" ] && echo 5000 ;; "-u roundcube") [ -f "$T/user-roundcube" ] ;; *) command id "$@" ;; esac; }
useradd() { echo "useradd $*" >> "$LOG"; touch "$T/user-${*: -1}"; }
install() { local a=() x skip=0; for x in "$@"; do if [ "$skip" = 1 ]; then skip=0; continue; fi; case "$x" in -o|-g) skip=1 ;; *) a+=("$x") ;; esac; done; command install "${a[@]}"; }   # ohne Besitzer (kein root im Test)
DOVE_VER="2.3.21 (47349e2482)"; dovecot() { [ "$1" = --version ] && echo "$DOVE_VER"; }
doveconf() { echo "doveconf $*" >> "$LOG"; [ ! -f "$T/dove-bad" ]; }; sievec() { echo "sievec $*" >> "$LOG"; : > "${1%.sieve}.svbin"; }
nginx_h2_listen() { :; }; nginx_h2_on() { :; }
nginx() { echo "nginx $*" >> "$LOG"; [ ! -f "$T/nginx-bad" ]; }; nginx_site() { echo "nginx_site $*" >> "$LOG"; grep -v "^$1|" "$CONF_DIR/nginx-sites" > "$CONF_DIR/nginx-sites.tmp" || true; printf '%s|%s|%s|%s\n' "$1" "$2" "$3" "$4" >> "$CONF_DIR/nginx-sites.tmp"; mv "$CONF_DIR/nginx-sites.tmp" "$CONF_DIR/nginx-sites"; }
openssl() { case "$*" in *"-noout -text"*) cat "$T/cert-names" 2>/dev/null ;; *-checkend*) return 0 ;; *-enddate*) echo "notAfter=Jan  1 00:00:00 2030 GMT" ;; *) command openssl "$@" ;; esac; }
ss() { case "$*" in *":993"*|*":995"*|*":587"*|*":465"*) [ -f "$T/ports-open" ] && echo LISTEN ;; esac; }
php_ver() { echo 8.3; }; dns_ok() { [ -f "$T/dns-$1" ]; }; setup_tls() { echo "setup_tls" >> "$LOG"; }
runuser() {   # Webseite als Attrappe: Listen, Einstellungen, OIDC-App (Geheimnis nur auf stdout wie im Original)
    echo "runuser $*" >> "$LOG"
    case "$*" in
        *"inbox-deliver.php --export-addresses"*) cat "$T/export-addr.txt" ;;
        *"mailprog.php export"*) [ -f "$T/export-bad" ] && return 1; cat "$T/export.txt" ;;
        *"mailprog.php oidc ensure"*) [ -f "$T/oidc-bad" ] && return 1
            case "$*" in *--rotate*) echo '{"client_id":"gnc_aaaaaaaaaaaaaaaaaaaaaaaa","secret":"gns_'"$OIDC_SECRET"'","created":true,"issuer":"https://example.org"}' ;; *) echo '{"client_id":"gnc_aaaaaaaaaaaaaaaaaaaaaaaa","secret":"","created":false,"issuer":"https://example.org"}' ;; esac ;;
        *"mailprog.php status"*) echo "programme=an" ;;
        *"env -i"*) return 0 ;;
    esac
}
OIDC_SECRET=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
PORT25=""; port_owner() { echo "$PORT25"; }; public_ip() { echo 203.0.113.7; }
mstdn_installed() { return 1; }; want() { [ "$1" = web ]; }
DOMAIN=example.org; APP_USER=ghostnode; WEB_DIR=$T/web; HAS_SYSTEMD=1; YES=1; c_b=; c_0=; BACKEND_PORT=18080; TZ_NAME=Europe/Berlin; NO_TLS=0
mkdir -p "$WEB_DIR/tools"; : > "$WEB_DIR/tools/inbox-deliver.php"; : > "$WEB_DIR/tools/mailprog.php"; : > "$WEB_DIR/mailauth.php"
PF_POSTFIX_DIR=$T/postfix; PF_SASL=$PF_POSTFIX_DIR/gn_sasl_passwd; PF_TRANSPORT_MAP=$PF_POSTFIX_DIR/gn_transport; PF_DROPIN_DIR=$T/systemd/postfix@-.service.d; PF_CONF=$CONF_DIR/postfach.conf
MAIL_CONF=$CONF_DIR/mail.conf; MAIL_RCPT_MAP=$PF_POSTFIX_DIR/gn_recipients; MAIL_SENDER_MAP=$PF_POSTFIX_DIR/gn_own_sender; MAIL_STATE=$T/state/mail.json; MAIL_DNS_CACHE=$T/state/mail-dns.state
MAIL_DKIM_DIR=$T/dkim; MAIL_RSPAMD_DIR=$T/rspamd; MAIL_CRON=$T/cron.d/ghostnode-mail; MAIL_F2B=$T/f2b/jail.d/ghostnode-mail.conf; MAIL_CERT_DIR=$T/le/ghostnode
MP_CONF=$CONF_DIR/mailprog.conf; MP_ENV=$CONF_DIR/mailprog.env; MP_RUN_DIR=$T/etc-mail; MP_HELPER_SECRET=$MP_RUN_DIR/mail-auth.secret
MP_DOVECOT_DIR=$T/dovecot; MP_DOVECOT_USERS=$MP_DOVECOT_DIR/gn-users; MP_SIEVE_DIR=$T/sieve; MP_LIB=$T/lib; MP_HELPER=$MP_LIB/gn-mail-auth; MP_VMAIL_DIR=$T/vmail
MP_ALIAS_MAP=$PF_POSTFIX_DIR/gn_mailprog_alias; MP_SENDER_MAP=$PF_POSTFIX_DIR/gn_mailprog_senders; MP_F2B=$T/f2b/jail.d/ghostnode-mailprog.conf; MP_F2B_FILTER=$T/f2b/filter.d/ghostnode-dovecot.conf; MP_HELPER_LUA=$MP_LIB/gn-mail-auth.lua; MP_BACKUP_HOOK=$CONF_DIR/backup.d/mailprog.sh
MP_AUTO_SITE=$T/nginx/ghostnode-mailauto.conf; MP_POLICY_RC=$T/policy-rc.d
RCW_DIR=$T/www/roundcube; RCW_STATE=$T/rcstate; RCW_LOG=$T/rclog; RCW_ENV=$CONF_DIR/roundcube.env; RCW_ENV_RUN=$MP_RUN_DIR/roundcube.env; RCW_SITE=$T/nginx/ghostnode-webmail.conf; RCW_SOCK=$T/run/roundcube.sock
mkdir -p "$PF_POSTFIX_DIR" "$T/state" "$T/cron.d" "$T/f2b/jail.d" "$T/f2b/filter.d" "$MP_DOVECOT_DIR" "$T/nginx" "$T/www" "$T/run" "$T/dkim" "$T/rspamd/local.d"
echo k > "$T/dkim/example.org.gn2026.key"; : > "$T/rspamd/local.d/dkim_signing.conf"
cat > "$T/master.orig" <<'EOF'
# Postfix master process configuration file (Ausschnitt wie Debian, submission von Hand eingeschaltet)
smtp      inet  n       -       y       -       -       smtpd
submission inet n       -       y       -       -       smtpd
  -o syslog_name=postfix/submission
  -o smtpd_sasl_auth_enable=yes
#submissions     inet  n       -       y       -       -       smtpd
smtps     inet  n       -       y       -       -       smtpd
  -o smtpd_tls_wrappermode=yes
pickup    unix  n       -       y       60      1       pickup
EOF
cp "$T/master.orig" "$PF_POSTFIX_DIR/master.cf"
echo "# Paket-Vorgabe" > "$MP_DOVECOT_DIR/dovecot.conf"; echo '!include conf.d/*.conf' >> "$MP_DOVECOT_DIR/dovecot.conf"
printf 'u1@post.example.org OK\nanna@example.org OK\npostmaster@example.org OK\n' > "$T/export-addr.txt"
printf 'anna@example.org 1 m\nu1@post.example.org 1 p\nbert@example.org 2 p\nu2@post.example.org 2 m\npostmaster@example.org 1,3 r\nabuse@post.example.org 3 r\nböse zeile; rm -rf / 1 p\nx@example.org 0 p\ny@example.org 1 q\nz@example.org 1 p extra\n' > "$T/export.txt"
touch "$T/pkg-postfix" "$T/pkg-rspamd"
pf_load; PF_ON=1; pf_save
MAIL_ON=1; MAIL_DOMAIN=example.org; MAIL_RELAY=0; MAIL_RBL=0; MAIL_VIRUS=0; MAIL_IPV6=0; mail_save
mkdir -p "$MAIL_CERT_DIR"; echo x > "$MAIL_CERT_DIR/fullchain.pem"; echo x > "$MAIL_CERT_DIR/privkey.pem"; echo "DNS:example.org, DNS:mail.example.org" > "$T/cert-names"

# ---- aus: nichts ändert sich (vorhandene Server werden nicht von selbst umgestellt)
! mp_on && ! rcw_on; t $(( $? == 0 )) "Vorgabe: Mail-Programme und Webmail aus"
pf_main_cf 0 0 > "$T/off.cf"
! has "$T/off.cf" 'virtual_alias_maps|gnpolicy|lmtp|sasl' && [ "$(val "$T/off.cf" authorized_submit_users)" = "root, ghostnode" ]; t $(( $? == 0 )) "aus: main.cf ohne Kopie nach Dovecot, ohne SASL, sendmail nur root + Webseite"
mp_master_cf_merge "$T/master.orig" 0 > "$T/m0"; cmp -s "$T/m0" "$T/master.orig"; t $(( $? == 0 )) "aus: master.cf unverändert"
[ -z "$(mp_transport_line)" ] && [ -z "$(mp_submit_users)" ] && [ -z "$(mp_main_cf_extra)" ]; t $(( $? == 0 )) "aus: keine Zusätze"
( setup_postbox ) >/dev/null 2>&1; rc=$?
[ $rc = 0 ] && ! grep -q 'dovecot\|ufw allow 993\|mailprog.php' "$LOG" && [ ! -e "$MP_CONF" ] && cmp -s "$MP_DOVECOT_DIR/dovecot.conf" <(printf '# Paket-Vorgabe\n!include conf.d/*.conf\n'); t $(( $? == 0 )) "aus (nie eingerichtet): setup_postbox fasst Dovecot, Firewall und Webseite nicht an"
FW_PROT_CACHE=""; ! fw_protected | grep -qE '^(993|995|587|465) '; t $(( $? == 0 )) "aus: 993/995/587/465 sind keine geschützten Ports"
( mp_load; MP_ON=1; mp_save; MAIL_ON=0; mail_save ); ! mp_on; t $(( $? == 0 )) "Mail-Programme gelten nur zusammen mit dem Mailserver (mail aus → aus)"
( mail_load; MAIL_ON=1; mail_save ); rm -f "$MP_CONF"

# ---- Dovecot-Konfiguration
touch "$T/user-vmail"; MP_ON=1; ( mp_load; MP_ON=1; mp_save ); mp_on; t $(( $? == 0 )) "mailprog.conf: MP_ON='1' erkannt"
mp_dovecot_conf > "$T/dc.conf"
has "$T/dc.conf" '^ssl = required$' && has "$T/dc.conf" '^ssl_min_protocol = TLSv1.2$' && has "$T/dc.conf" '^disable_plaintext_auth = yes$' && hasf "$T/dc.conf" "ssl_cert = <$MAIL_CERT_DIR/fullchain.pem" && hasf "$T/dc.conf" "ssl_key = <$MAIL_CERT_DIR/privkey.pem"; t $(( $? == 0 )) "Dovecot: TLS Pflicht (≥ 1.2), Zertifikat des Mailservers, kein Klartext"
[ "$(grep -c '^passdb {' "$T/dc.conf")" = 1 ] && [ "$(grep -c '^userdb {' "$T/dc.conf")" = 1 ] && has "$T/dc.conf" '^  driver = checkpassword$' && hasf "$T/dc.conf" "  args = $MP_HELPER" && ! has "$T/dc.conf" 'driver = (pam|passwd|shadow|bsdauth|static)$|^!include|auth-system'; t $(( $? == 0 )) "Dovecot: genau eine Anmelde-Quelle (Helfer der Webseite) – kein PAM, keine System-Konten, kein Include der Paket-Vorgaben"
has "$T/dc.conf" '^auth_mechanisms = plain login$' && has "$T/dc.conf" '^auth_verbose_passwords = no$' && has "$T/dc.conf" '^auth_cache_size = 0$'; t $(( $? == 0 )) "Dovecot: nur PLAIN/LOGIN (über TLS), Passwörter nie im Protokoll, kein Zwischenspeicher (Widerruf wirkt sofort)"
hasf "$T/dc.conf" "args = username_format=%u $MP_DOVECOT_USERS" && hasf "$T/dc.conf" "default_fields = uid=vmail gid=vmail home=$MP_VMAIL_DIR/%n" && has "$T/dc.conf" '^first_valid_uid = 5000$' && has "$T/dc.conf" '^last_valid_uid = 5000$' && has "$T/dc.conf" '^mail_location = maildir:~/Maildir$'; t $(( $? == 0 )) "Dovecot: Postfach-Liste (passwd-file ohne Passwörter), Maildir je Konto, nur der Benutzer vmail"
awk '/inet_listener imap \{/{f=1} f&&/port = 0/{a=1} /inet_listener imaps \{/{f=0;g=1} g&&/port = 993/{b=1} /inet_listener pop3 \{/{g=0;h=1} h&&/port = 0/{c=1} /inet_listener pop3s \{/{h=0;i=1} i&&/port = 995/{d=1} END{exit !(a&&b&&c&&d)}' "$T/dc.conf"; t $(( $? == 0 )) "Dovecot: IMAP nur 993, POP3 nur 995 (143/110 aus)"
awk '/inet_listener sieve \{/{f=1} f&&/address = 127.0.0.1/{a=1} f&&/port = 4190/{b=1} f&&/\}/{f=0} END{exit !(a&&b)}' "$T/dc.conf"; t $(( $? == 0 )) "Dovecot: Filter-Dienst (ManageSieve) nur auf 127.0.0.1"
awk '/private\/dovecot-lmtp \{/{f=1} f&&/mode = 0600/{a=1} f&&/user = postfix/{b=1} f&&/\}/{f=0} /private\/auth \{/{g=1} g&&/mode = 0660/{c=1} g&&/user = postfix/{d=1} g&&/\}/{g=0} END{exit !(a&&b&&c&&d)}' "$T/dc.conf"; t $(( $? == 0 )) "Dovecot: LMTP- und Anmelde-Socket nur für Postfix"
hasf "$T/dc.conf" "sieve_before = $MP_SIEVE_DIR/spam.sieve" && has "$T/dc.conf" '^  sieve_max_redirects = 0$' && has "$T/dc.conf" '^  quota_rule = \*:storage=1024M$' && has "$T/dc.conf" 'special_use = \\Junk'; t $(( $? == 0 )) "Dovecot: Spam-Filter vor eigenen Regeln, kein Weiterleiten nach außen, Speichergrenze 1024 MB, Sonder-Ordner"
mp_sieve_text > "$T/spam.sieve"; hasf "$T/spam.sieve" 'if header :matches "X-Spam-Status" "Yes*"' && hasf "$T/spam.sieve" 'fileinto :create "Junk";'; t $(( $? == 0 )) "Sieve: X-Spam-Status: Yes → Junk"
! grep -qiE 'secret|passwor[dt] *=' "$T/dc.conf"; t $(( $? == 0 )) "Dovecot-Konfiguration enthält keine Geheimnisse"

# ---- Helfer
mp_helper_sh > "$T/helper.sh"; mp_helper_php > "$T/helper.php"
sh -n "$T/helper.sh" && php -l "$T/helper.php" >/dev/null 2>&1; t $(( $? == 0 )) "Helfer: Shell- und PHP-Teil sind syntaktisch gültig"
hasf "$T/helper.php" "php://fd/3" && hasf "$T/helper.php" "http://127.0.0.1:18080/mailauth.php" && hasf "$T/helper.php" "Host: example.org" && hasf "$T/helper.php" "$MP_HELPER_SECRET" && ! grep -q 'argv' "$T/helper.php"; t $(( $? == 0 )) "Helfer: Name/Passwort von Dateinummer 3, fragt den internen Apache direkt, nichts über Argumente"
hasf "$T/helper.sh" 'php -d pcre.jit=0 ' && hasf "$T/helper.sh" '[ "${AUTHORIZED:-}" = 1 ] && exit 1' && hasf "$T/helper.sh" 'CREDENTIALS_LOOKUP' && hasf "$T/helper.sh" 'exec "$@"'; t $(( $? == 0 )) "Helfer: kein Nachschlagen ohne Passwort, keine Herausgabe von Passwörtern"
# Helfer mit einer Attrappe der Webseite durchspielen (php -S, keine echten Konten)
mkdir -p "$T/site"; cat > "$T/site/mailauth.php" <<'EOF'
<?php $ok = ($_SERVER['HTTP_X_GN_MAIL_AUTH'] ?? '') === trim(file_get_contents(getenv('SECRET_FILE'))) && ($_SERVER['HTTP_HOST'] ?? '') === 'example.org';
if (!$ok) { http_response_code(404); exit; }
file_put_contents(getenv('SEEN'), json_encode($_POST));
if ($_POST['pass'] === 'richtig') { echo "OK u7@mailbox.ghostnode.invalid\n"; exit; }
if ($_POST['pass'] === 'kaputt') { echo "OK root\n"; exit; }
if ($_POST['pass'] === 'fehler') { http_response_code(500); exit; }
http_response_code(403); echo "NO\n";
EOF
HP=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
mkdir -p "$MP_RUN_DIR"; printf 'TestGeheimnisTestGeheimnisTestGeheimnis12\n' > "$MP_HELPER_SECRET"
SECRET_FILE=$MP_HELPER_SECRET SEEN=$T/seen.json php -S "127.0.0.1:$HP" -t "$T/site" > "$T/site.log" 2>&1 & SRV=$!
for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$HP") 2>/dev/null && break; sleep 0.1; done
BACKEND_PORT=$HP; mp_helper_php > "$T/lib-helper.php"; BACKEND_PORT=18080
sed "s#$MP_LIB/gn-mail-auth.php#$T/lib-helper.php#" "$T/helper.sh" > "$T/helper-run.sh"
hrun() { printf '%s\0%s\0' "$1" "$2" > "$T/fd3"; SERVICE=imap TCPREMOTEIP=203.0.113.9 sh "$T/helper-run.sh" sh -c 'echo "USER=$USER"' 3< "$T/fd3"; }
o=$(hrun anna@example.org richtig); rc=$?; [ $rc = 0 ] && [ "$o" = "USER=u7@mailbox.ghostnode.invalid" ] && grep -q '"service":"imap"' "$T/seen.json" && grep -q '"ip":"203.0.113.9"' "$T/seen.json"; t $(( $? == 0 )) "Helfer: richtig → Antwort-Programm mit USER=<Postfach>, Dienst + IP gehen an die Webseite"
hrun anna@example.org falsch >/dev/null; t $(( $? == 1 )) "Helfer: abgelehnt → 1"
hrun anna@example.org fehler >/dev/null; t $(( $? == 111 )) "Helfer: Fehler der Webseite → 111 (später nochmal, nie „falsches Passwort“)"
hrun anna@example.org kaputt >/dev/null; t $(( $? == 111 )) "Helfer: unerwartete Antwort (anderer Benutzername) → 111, nie angenommen"
hrun "" richtig >/dev/null; t $(( $? == 1 )) "Helfer: leerer Name → 1"
printf 'x\n' > "$MP_HELPER_SECRET"; hrun anna@example.org richtig >/dev/null; t $(( $? == 111 )) "Helfer: Geheimnis fehlt/zu kurz → 111"
( AUTHORIZED=1 hrun anna@example.org richtig >/dev/null ); t $(( $? == 1 )) "Helfer: AUTHORIZED=1 (ohne Passwort) → 1"
kill "$SRV" 2>/dev/null; wait "$SRV" 2>/dev/null
hrun anna@example.org richtig >/dev/null 2>&1; t $(( $? == 111 )) "Helfer: Webseite nicht erreichbar → 111"
rm -f "$MP_HELPER_SECRET"

# ---- Postfix: master.cf
mp_master_cf_merge "$T/master.orig" 1 > "$T/m1"; mp_master_cf_merge "$T/m1" 1 > "$T/m2"
cmp -s "$T/m1" "$T/m2"; t $(( $? == 0 )) "master.cf: zweimal einspielen ändert nichts (idempotent)"
has "$T/m1" '^#gn-mailprog# submission inet' && has "$T/m1" '^#gn-mailprog#   -o smtpd_sasl_auth_enable=yes' && has "$T/m1" '^#gn-mailprog# smtps ' && has "$T/m1" '^#submissions ' && has "$T/m1" '^smtp      inet' && has "$T/m1" '^pickup '; t $(( $? == 0 )) "master.cf: vorhandene submission/smtps-Zeilen (samt Fortsetzung) auskommentiert, Rest bleibt"
mp_master_cf_merge "$T/m1" 0 > "$T/m3"; cmp -s "$T/m3" "$T/master.orig"; t $(( $? == 0 )) "master.cf: aus stellt das Original genau wieder her"
[ "$(grep -c '^587 \+inet' "$T/m1")" = 1 ] && [ "$(grep -c '^465 \+inet' "$T/m1")" = 1 ] && [ "$(grep -c -- '-o smtpd_tls_security_level=encrypt' "$T/m1")" = 1 ] && [ "$(grep -c -- '-o smtpd_tls_wrappermode=yes' "$T/m1")" = 2 ]; t $(( $? == 0 )) "Submission: 587 (STARTTLS Pflicht) und 465 (TLS)"
blk() { sed -n '/^# >>> ghostnode-mailprog/,/^# <<< ghostnode-mailprog/p' "$T/m1"; }
[ "$(blk | grep -c -- '-o smtpd_sasl_auth_enable=yes')" = 2 ] && [ "$(blk | grep -c -- '-o smtpd_tls_auth_only=yes')" = 2 ] && [ "$(blk | grep -c -- '-o smtpd_sasl_type=dovecot')" = 2 ] && [ "$(blk | grep -c -- '-o smtpd_sasl_path=private/auth')" = 2 ]; t $(( $? == 0 )) "Submission: Anmeldung über Dovecot, nur nach TLS"
[ "$(blk | grep -c -- '-o smtpd_client_restrictions=permit_sasl_authenticated,reject$')" = 2 ] && [ "$(blk | grep -c -- '-o smtpd_relay_restrictions=permit_sasl_authenticated,reject$')" = 2 ] && ! blk | grep -q 'permit_mynetworks\|permit$'; t $(( $? == 0 )) "Submission: nur angemeldet (kein permit_mynetworks, kein offenes permit)"
[ "$(blk | grep -cF -- "-o smtpd_sender_login_maps=texthash:$MP_SENDER_MAP")" = 2 ] && [ "$(blk | grep -c -- '-o smtpd_sender_restrictions=reject_non_fqdn_sender,reject_sender_login_mismatch$')" = 2 ]; t $(( $? == 0 )) "Submission: Absender nur die eigenen Adressen (reject_sender_login_mismatch)"
[ "$(blk | grep -cF -- '-o { smtpd_recipient_restrictions = reject_non_fqdn_recipient, check_policy_service unix:private/gnpolicy, permit_sasl_authenticated, reject }')" = 2 ] && [ "$(blk | grep -c -- '-o smtpd_recipient_limit=10$')" = 2 ]; t $(( $? == 0 )) "Submission: Tagesgrenze über den Policy-Dienst VOR dem permit, höchstens 10 Empfänger"
blk | grep -q '^gnpolicy  unix  -       n       n       -       0       spawn$' && blk | grep -qF "  user=ghostnode argv=$(command -v php) $WEB_DIR/tools/mail-policy.php"; t $(( $? == 0 )) "Policy-Dienst läuft als Web-Benutzer (nie root)"
[ "$(blk | grep -c -- '-o milter_macro_daemon_name=ORIGINATING')" = 2 ]; t $(( $? == 0 )) "Submission: DKIM über den vorhandenen rspamd-Milter (ORIGINATING)"

# ---- Postfix: main.cf mit Mail-Programmen
pf_main_cf 0 0 > "$T/on.cf"
[ "$(val "$T/on.cf" virtual_alias_maps)" = "texthash:$MP_ALIAS_MAP" ] && [ "$(val "$T/on.cf" authorized_submit_users)" = "root, ghostnode, vmail" ] && [ "$(grep -c '^authorized_submit_users' "$T/on.cf")" = 1 ]; t $(( $? == 0 )) "main.cf: Kopie nach Dovecot (virtual_alias_maps), sendmail auch für vmail (Abwesenheitsnotiz), kein doppelter Eintrag"
! has "$T/on.cf" '^smtpd_sasl|permit_sasl_authenticated' && [ "$(val "$T/on.cf" smtpd_relay_restrictions)" = "permit_mynetworks, reject_unauth_destination" ]; t $(( $? == 0 )) "main.cf: Port 25 bleibt ohne Anmeldung und ohne Relay (SASL nur an den Submission-Diensten)"
[ "$(val "$T/on.cf" relay_domains)" = "post.example.org example.org" ] && ! grep -q "$MP_LMTP_DOMAIN" "$T/on.cf"; t $(( $? == 0 )) "main.cf: die interne Zustell-Domain wird von außen nie angenommen (nicht in relay_domains)"
[ "$(mp_transport_line)" = "mailbox.ghostnode.invalid lmtp:unix:private/dovecot-lmtp" ]; t $(( $? == 0 )) "Transport: interne Domain → LMTP-Socket von Dovecot"

# ---- Listen aus der Webseite
mp_sync; t $(( $? == 0 )) "mp_sync läuft"
grep -qx 'anna@example.org anna@example.org, u1@mailbox.ghostnode.invalid' "$MP_ALIAS_MAP" && grep -qx 'postmaster@example.org postmaster@example.org, u1@mailbox.ghostnode.invalid, u3@mailbox.ghostnode.invalid' "$MP_ALIAS_MAP"; t $(( $? == 0 )) "Zustell-Karte: adresse → adresse (Postfach der Webseite) + Postfach in Dovecot; Sammeladresse an alle"
grep -qx 'anna@example.org u1@mailbox.ghostnode.invalid' "$MP_SENDER_MAP" && grep -qx 'u2@post.example.org u2@mailbox.ghostnode.invalid' "$MP_SENDER_MAP" && ! grep -q 'postmaster\|abuse' "$MP_SENDER_MAP"; t $(( $? == 0 )) "Absender-Karte: nur persönliche Adressen, keine Sammeladressen"
[ "$(cat "$MP_DOVECOT_USERS")" = "$(printf 'u1@mailbox.ghostnode.invalid:::::::userdb_sieve_user_email=anna@example.org\nu2@mailbox.ghostnode.invalid:::::::userdb_sieve_user_email=u2@post.example.org\nu3@mailbox.ghostnode.invalid:::::::')" ]; t $(( $? == 0 )) "Postfach-Liste: je Konto eine Zeile, ohne Passwort, mit der Hauptadresse (für die Abwesenheitsnotiz)"
! grep -q 'rm -rf\|böse\|x@example.org\|y@example.org\|z@example.org' "$MP_ALIAS_MAP" "$MP_SENDER_MAP" "$MP_DOVECOT_USERS"; t $(( $? == 0 )) "Listen: ungültige Zeilen der Webseite werden verworfen (kein Einschleusen)"
: > "$LOG"; mp_sync; ! grep -q 'postfix reload' "$LOG"; t $(( $? == 0 )) "mp_sync: ohne Änderung kein Neuladen"
printf 'anna@example.org 1 p\ncora@example.org 4 p\n' > "$T/export.txt"; mp_sync; grep -q 'postfix reload' "$LOG" && grep -q '^cora@example.org' "$MP_ALIAS_MAP" && grep -q '^u4@' "$MP_DOVECOT_USERS"; t $(( $? == 0 )) "mp_sync: Änderung → neue Listen + Postfix lädt neu"
cp "$MP_ALIAS_MAP" "$T/alias.keep"; touch "$T/export-bad"; ! mp_sync 2>/dev/null && cmp -s "$MP_ALIAS_MAP" "$T/alias.keep"; t $(( $? == 0 )) "mp_sync: Webseite antwortet nicht → alte Listen bleiben"
rm -f "$T/export-bad"; : > "$T/export.txt"; ! mp_sync 2>/dev/null && cmp -s "$MP_ALIAS_MAP" "$T/alias.keep"; t $(( $? == 0 )) "mp_sync: leere Liste → alte Listen bleiben"
printf 'anna@example.org 1 p\nu1@post.example.org 1 p\nbert@example.org 2 p\npostmaster@example.org 1,3 r\n' > "$T/export.txt"

# ---- Geheimnis
mp_secret; S1=$(sed -n "s/^MP_AUTH_SECRET='\(.*\)'$/\1/p" "$MP_ENV")
[ "${#S1}" -ge 32 ] && [ "$(cat "$MP_HELPER_SECRET")" = "$S1" ] && [ "$(stat -c %a "$MP_ENV")" = 640 ] && [ "$(stat -c %a "$MP_HELPER_SECRET")" = 640 ]; t $(( $? == 0 )) "Geheimnis: zwei Dateien (Webseite + Helfer), je 0640, gleicher Wert"
grep -q "chown root:ghostnode $MP_ENV.tmp" "$LOG" && grep -q "chown root:dovecot $MP_HELPER_SECRET.tmp" "$LOG"; t $(( $? == 0 )) "Geheimnis: Gruppe Webseite bzw. dovecot (jeder Dienst liest nur seine Datei)"
mp_secret; [ "$(sed -n "s/^MP_AUTH_SECRET='\(.*\)'$/\1/p" "$MP_ENV")" = "$S1" ]; t $(( $? == 0 )) "Geheimnis: bleibt bei erneutem Lauf gleich"

# ---- einschalten (ghostnode mail programme an)
: > "$LOG"; : > "$OUT"; rm -f "$MP_CONF" "$T"/pkg-dovecot-* "$T/user-vmail"; ARGS=(programme an)
( cmd_mailprog ) > "$T/screen.txt" 2>&1; rc=$?
[ $rc = 0 ] && mp_on; t $(( $? == 0 )) "programme an: läuft durch, MP_ON=1 ($(grep -m1 -E '^(DIE|WARN)' "$OUT"))"
grep -q 'apt-get install -y -qq dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved' "$LOG" && grep -q "useradd --system .* vmail$" "$LOG" && grep -qx 'policy-rc=101' "$LOG" && [ ! -e "$MP_POLICY_RC" ]; t $(( $? == 0 )) "programme an: Dovecot-Pakete (ohne Start mit der Paket-Vorgabe: policy-rc.d nur während der Installation) + Benutzer vmail"
grep -q '^# erzeugt von ghostnode-root.sh' "$MP_DOVECOT_DIR/dovecot.conf" && grep -q '^# Paket-Vorgabe' "$MP_DOVECOT_DIR/dovecot.conf.gn-orig" && grep -q "doveconf -c $MP_DOVECOT_DIR/dovecot.conf.gn -n" "$LOG"; t $(( $? == 0 )) "programme an: eigene dovecot.conf (vorher geprüft), Original gesichert"
[ -x "$MP_HELPER" ] && [ -f "$MP_LIB/gn-mail-auth.php" ] && [ -f "$MP_SIEVE_DIR/spam.svbin" ] && grep -q "sievec $MP_SIEVE_DIR/spam.sieve" "$LOG"; t $(( $? == 0 )) "programme an: Helfer installiert, Spam-Filter übersetzt"
for p in 993 995 587 465; do grep -q "ufw allow $p/tcp comment Mail-Programme" "$LOG" || { false; break; }; done; t $(( $? == 0 )) "programme an: ufw öffnet 993, 995, 587, 465"
grep -q '^587 ' "$PF_POSTFIX_DIR/master.cf" && grep -q "^$MP_LMTP_DOMAIN lmtp:unix:private/dovecot-lmtp" "$PF_TRANSPORT_MAP" && grep -q '^virtual_alias_maps' "$PF_POSTFIX_DIR/main.cf" && grep -q 'postfix check' "$LOG"; t $(( $? == 0 )) "programme an: Postfix mit Submission, LMTP-Transport, Kopie – geprüft mit postfix check"
grep -q 'svc enable dovecot' "$LOG" && grep -q 'svc restart dovecot' "$LOG" && grep -q 'mailprog.php set --programme=1' "$LOG"; t $(( $? == 0 )) "programme an: Dovecot gestartet, Webseite eingeschaltet (mailprog_on)"
[ -f "$MP_F2B" ] && grep -q '^\[ghostnode-dovecot\]' "$MP_F2B" && grep -q '^filter = ghostnode-dovecot$' "$MP_F2B" && [ -f "$MP_F2B_FILTER" ] && [ -f "$MP_BACKUP_HOOK" ] && grep -q 'mail-postfaecher.tar.gz' "$MP_BACKUP_HOOK" && grep -q 'webmail-datenbank.tar.gz' "$MP_BACKUP_HOOK" && bash -n "$MP_BACKUP_HOOK"; t $(( $? == 0 )) "programme an: fail2ban-Jail dovecot, Backup-Hook (Maildir + Webmail-Datenbank)"
[ -f "$MP_AUTO_SITE" ] && grep -q 'server_name autoconfig.example.org autodiscover.example.org;' "$MP_AUTO_SITE" && grep -qF 'location = /mail/config-v1.1.xml { proxy_pass http://127.0.0.1:18080; proxy_set_header Host example.org;' "$MP_AUTO_SITE" && grep -qF 'location ~* ^/autodiscover/autodiscover\.xml$ { proxy_pass http://127.0.0.1:18080; proxy_set_header Host example.org;' "$MP_AUTO_SITE" && ! grep -q 'proxy_pass http://[^;]*/' "$MP_AUTO_SITE" && grep -q 'location / { return 404; }' "$MP_AUTO_SITE" && ! grep -q 'listen 443' "$MP_AUTO_SITE"; t $(( $? == 0 )) "programme an: nginx-Block autoconfig/autodiscover (nur die zwei Pfade; HTTPS erst, wenn die Namen im Zertifikat stehen)"
S2=$(cat "$MP_HELPER_SECRET"); ! grep -qF "$S2" "$T/screen.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Geheimnis steht weder auf dem Bildschirm noch in einer Befehlszeile"
FW_PROT_CACHE=""; p=$(fw_protected); for x in 993 995 587 465; do grep -q "^$x " <<<"$p" || { false; break; }; done; t $(( $? == 0 )) "an: 993/995/587/465 sind geschützte System-Ports"
fw_conflict 993 >/dev/null && fw_conflict 580-590 >/dev/null; t $(( $? == 0 )) "an: eigene Firewall-Regeln dürfen die Mail-Ports nicht überschreiben"
cp "$PF_POSTFIX_DIR/master.cf" "$T/master.1"; cp "$MP_DOVECOT_DIR/dovecot.conf" "$T/dc.1"; : > "$LOG"
( setup_postbox ) >/dev/null 2>&1; cmp -s "$PF_POSTFIX_DIR/master.cf" "$T/master.1" && cmp -s "$MP_DOVECOT_DIR/dovecot.conf" "$T/dc.1" && ! grep -q 'svc restart dovecot\|apt-get install\|useradd' "$LOG" && grep -q '^# Paket-Vorgabe' "$MP_DOVECOT_DIR/dovecot.conf.gn-orig"; t $(( $? == 0 )) "zweiter Lauf (update): nichts ändert sich, Dovecot wird nicht neu gestartet, Original-Sicherung bleibt"
ARGS=(programme status); o=$(cmd_mailprog 2>&1); grep -q 'Mail-Programme: an' <<<"$o" && grep -q 'Port 993' <<<"$o" && ! grep -qF "$S2" <<<"$o"; t $(( $? == 0 )) "programme status: Zustand + Ports, kein Geheimnis"
o=$(mp_dns); grep -q '_imaps._tcp.example.org.' <<<"$o" && grep -q '0 1 993 mail.example.org.' <<<"$o" && grep -q 'autoconfig.example.org.' <<<"$o" && grep -q '_submissions._tcp.example.org.' <<<"$o"; t $(( $? == 0 )) "mail dns: Einträge für die automatische Einrichtung (A + SRV)"
touch "$T/ports-open"; mkdir -p /tmp >/dev/null; : > "$OUT"; mp_check >/dev/null 2>&1; grep -q 'OK Port 993 offen' "$OUT" && grep -q 'OK Zertifikat für mail.example.org' "$OUT" && ! grep -qi 'app-passwort.*getestet\|LOGIN' "$LOG"; t $(( $? == 0 )) "mail check: nur Dienste, Ports, Zertifikat – keine Anmeldung"
rm -f "$T/ports-open"; : > "$OUT"; ! mp_check >/dev/null 2>&1 && grep -q 'WARN Port 993 lauscht nicht' "$OUT"; t $(( $? == 0 )) "mail check: geschlossener Port wird gemeldet"

# ---- fail2ban: eigener Filter (Dovecot 2.3 + 2.4), kein Sperren fremder IPs über eingeschleuste Texte
python3 -I - "$MP_F2B_FILTER" <<'PY'; t $(( $? == 0 )) "fail2ban-Filter: Fehlanmeldungen von Dovecot 2.3 und 2.4 (Datei + Journal, IPv4/IPv6) erkannt; Erfolg, Abbruch ohne Versuch und eingeschleuster Text nicht"
import re, sys
rx = None
for l in open(sys.argv[1], encoding='utf-8'):
    if l.startswith('failregex = '): rx = l[len('failregex = '):].strip()
assert rx and rx.startswith('^'), 'Filter muss am Zeilenanfang verankert sein'
rx = re.compile(rx.replace('<HOST>', r'(?P<host>[0-9A-Fa-f:.]+)'))
hit = {
 ' pop3-login: Info: Login aborted: Connection closed (auth failed, 1 attempts in 2 secs) (auth_failed): user=<bert@example.org>, method=PLAIN, rip=198.51.100.9, lip=10.99.0.1, TLS, session=<e5>': '198.51.100.9',
 ' host dovecot[123]: imap-login: Login aborted: Connection closed (auth failed, 3 attempts in 9 secs) (auth_failed): user=<bert@example.org>, method=PLAIN, rip=2001:db8::7, lip=2001:db8::1, TLS, session=<e5>': '2001:db8::7',
 ' host dovecot[99]: pop3-login: Disconnected: Connection closed (auth failed, 1 attempts in 2 secs): user=<bert@example.org>, method=PLAIN, rip=198.51.100.9, lip=127.0.0.1, TLS, session=<w>': '198.51.100.9',
 ' host dovecot[99]: imap-login: Aborted login (auth failed, 2 attempts in 4 secs): user=<x@example.org>, method=LOGIN, rip=203.0.113.4, lip=127.0.0.1, TLS, session=<a>': '203.0.113.4',
}
miss = [
 ' host dovecot[1]: imap-login: Logged in: user=<u1@mailbox.ghostnode.invalid>, method=PLAIN, rip=198.51.100.9, lip=127.0.0.1, mpid=636, TLS, session=<T>',
 ' host dovecot[1]: imap-login: Login: user=<u1@mailbox.ghostnode.invalid>, method=PLAIN, rip=198.51.100.9, lip=127.0.0.1, mpid=1, TLS, session=<T>',
 ' host dovecot[1]: imap-login: Login aborted: Connection closed (no auth attempts in 0 secs) (no_auth_attempts): user=<>, rip=198.51.100.9, lip=127.0.0.1, TLS, session=<T>',
 ' host dovecot[1]: lmtp(u1@mailbox.ghostnode.invalid)<1><x>: sieve: msgid=<imap-login: Login aborted: x (auth failed, 1 attempts) (auth_failed): user=<a>, rip=8.8.8.8, lip=1.1.1.1>: stored mail into mailbox',
 ' host postfix/smtpd[1]: NOQUEUE: reject: RCPT from x[9.9.9.9]: imap-login: Disconnected (auth failed, 1 attempts): user=<a>, rip=8.8.8.8, lip=1.1.1.1',
]
for l, ip in hit.items():
    m = rx.search(l); assert m and m.group('host') == ip, 'nicht erkannt: ' + l
for l in miss:
    assert not rx.search(l), 'fälschlich erkannt: ' + l
PY

# ---- Dovecot 2.4 (Debian 13, Ubuntu 26.04): andere Konfigurations-Sprache, Anmeldung über passdb lua statt checkpassword
mp_dovecot_conf 2.4 > "$T/dc24.conf"
has "$T/dc24.conf" '^dovecot_config_version = 2\.4\.0$' && has "$T/dc24.conf" '^dovecot_storage_version = 2\.4\.0$' && has "$T/dc24.conf" '^mail_driver = maildir$' && has "$T/dc24.conf" '^mail_path = ~/Maildir$'; t $(( $? == 0 )) "Dovecot 2.4: Kopf (dovecot_config_version/-storage_version), mail_driver/mail_path"
has "$T/dc24.conf" '^ssl = required$' && has "$T/dc24.conf" '^ssl_min_protocol = TLSv1.2$' && has "$T/dc24.conf" '^auth_allow_cleartext = no$' && hasf "$T/dc24.conf" "ssl_server_cert_file = $MAIL_CERT_DIR/fullchain.pem" && hasf "$T/dc24.conf" "ssl_server_key_file = $MAIL_CERT_DIR/privkey.pem" && ! has "$T/dc24.conf" '^ssl_cert|^ssl_key|disable_plaintext_auth|mail_location'; t $(( $? == 0 )) "Dovecot 2.4: TLS Pflicht (≥ 1.2), Zertifikat des Mailservers, kein Klartext – keine 2.3-Schreibweisen"
[ "$(grep -c '^passdb ' "$T/dc24.conf")" = 1 ] && [ "$(grep -c '^userdb ' "$T/dc24.conf")" = 1 ] && has "$T/dc24.conf" '^passdb lua \{$' && hasf "$T/dc24.conf" "  lua_file = $MP_HELPER_LUA" && has "$T/dc24.conf" '^userdb passwd-file \{$' && hasf "$T/dc24.conf" "  passwd_file_path = $MP_DOVECOT_USERS" && ! has "$T/dc24.conf" 'passdb (pam|passwd|static|oauth2)|userdb (passwd|static) |^!include|checkpassword|auth-master|master_user|passdb .*master'; t $(( $? == 0 )) "Dovecot 2.4: genau eine Anmelde-Quelle (Lua → Webseite) – kein PAM, keine System-Konten, kein Include, kein Master-Benutzer"
has "$T/dc24.conf" '^auth_mechanisms = plain login$' && has "$T/dc24.conf" '^auth_verbose_passwords = no$' && has "$T/dc24.conf" '^auth_cache_size = 0$' && awk '/^service auth-worker \{/{f=1} f&&/user = dovecot/{a=1} f&&/^\}/{f=0} END{exit !a}' "$T/dc24.conf"; t $(( $? == 0 )) "Dovecot 2.4: nur PLAIN/LOGIN über TLS, keine Passwörter im Protokoll, kein Zwischenspeicher, auth-worker (Lua) läuft als dovecot statt root"
awk '/inet_listener imap \{/{f=1} f&&/port = 0/{a=1} /inet_listener imaps \{/{f=0;g=1} g&&/port = 993/{b=1} /inet_listener pop3 \{/{g=0;h=1} h&&/port = 0/{c=1} /inet_listener pop3s \{/{h=0;i=1} i&&/port = 995/{d=1} END{exit !(a&&b&&c&&d)}' "$T/dc24.conf" \
    && awk '/inet_listener sieve \{/{f=1} f&&/listen = 127.0.0.1/{a=1} f&&/port = 4190/{b=1} f&&/\}/{f=0} END{exit !(a&&b)}' "$T/dc24.conf" \
    && awk '/private\/dovecot-lmtp \{/{f=1} f&&/mode = 0600/{a=1} f&&/user = postfix/{b=1} f&&/\}/{f=0} /private\/auth \{/{g=1} g&&/mode = 0660/{c=1} g&&/user = postfix/{d=1} g&&/\}/{g=0} END{exit !(a&&b&&c&&d)}' "$T/dc24.conf"; t $(( $? == 0 )) "Dovecot 2.4: IMAP nur 993, POP3 nur 995, Filter nur 127.0.0.1, Sockets nur für Postfix"
has "$T/dc24.conf" '^quota "User quota" \{$' && has "$T/dc24.conf" '^  storage_size = 1024M$' && has "$T/dc24.conf" '^sieve_max_redirects = 0$' && hasf "$T/dc24.conf" "  path = $MP_SIEVE_DIR/spam.sieve" && has "$T/dc24.conf" '^  type = before$' && has "$T/dc24.conf" 'special_use = \\Junk' && has "$T/dc24.conf" '^first_valid_uid = 5000$' && has "$T/dc24.conf" '^last_valid_uid = 5000$' && hasf "$T/dc24.conf" "home:default = $MP_VMAIL_DIR/%{user | username}"; t $(( $? == 0 )) "Dovecot 2.4: Speichergrenze, Spam-Filter vor eigenen Regeln, kein Weiterleiten, Sonder-Ordner, nur der Benutzer vmail"
! grep -qiE 'secret|passwor[dt] *=' "$T/dc24.conf"; t $(( $? == 0 )) "Dovecot-2.4-Konfiguration enthält keine Geheimnisse"
mp_dovecot_conf 2.3 | cmp -s - "$T/dc.conf" && [ "$(mp_dovecot_conf | head -3)" = "$(head -3 "$T/dc.conf")" ]; t $(( $? == 0 )) "Dovecot 2.3: Konfiguration unverändert (Version aus „dovecot --version“)"
mp_helper_lua > "$T/helper.lua"
hasf "$T/helper.lua" "local SECRET_FILE = \"$MP_HELPER_SECRET\"" && hasf "$T/helper.lua" 'local URL = "http://127.0.0.1:18080/mailauth.php"' && hasf "$T/helper.lua" 'local HOST = "example.org"' && hasf "$T/helper.lua" 'r:add_header("X-GN-Mail-Auth", s)' && hasf "$T/helper.lua" 'function auth_password_verify(req, password)'; t $(( $? == 0 )) "Lua-Helfer: fragt mailauth.php am internen Apache (127.0.0.1) mit dem Geheimnis aus der Datei"
hasf "$T/helper.lua" 'local MAILBOX = "^OK (u[1-9][0-9]*@mailbox%.ghostnode%.invalid)\n?$"' && hasf "$T/helper.lua" 'elseif code == 403 then' && [ "$(grep -c 'PASSDB_RESULT_OK' "$T/helper.lua")" = 1 ] && [ "$(grep -c 'PASSDB_RESULT_INTERNAL_FAILURE' "$T/helper.lua")" = 3 ] && hasf "$T/helper.lua" 'return dovecot.auth.PASSDB_RESULT_USER_UNKNOWN'; t $(( $? == 0 )) "Lua-Helfer: angenommen nur bei 200 + erwartetem Postfach-Namen, 403 = abgelehnt, alles andere = vorübergehender Fehler; kein Nachschlagen ohne Passwort"
! grep -qE 'os\.execute|io\.popen|i_info|i_debug|print\(|loadstring|dofile' "$T/helper.lua" && ! grep -q "$S1" "$T/helper.lua"; t $(( $? == 0 )) "Lua-Helfer: startet kein Programm, schreibt nichts ins Protokoll, enthält das Geheimnis nicht"
if command -v luac >/dev/null 2>&1; then luac -p "$T/helper.lua"; t $(( $? == 0 )) "Lua-Helfer: gültiges Lua (luac -p)"; fi
# Umstieg der Distribution (2.3 → 2.4) bei eingeschalteten Mail-Programmen: „ghostnode update“ stellt alles um
ARGS=(programme an); ( cmd_mailprog ) >/dev/null 2>&1; mp_on && [ -x "$MP_HELPER" ]; t $(( $? == 0 )) "(an mit Dovecot 2.3 für den Umstieg)"
DOVE_VER="2.4.2 (0962ed2104)"; rm -f "$T/pkg-dovecot-auth-lua"; : > "$LOG"; : > "$OUT"; ( setup_postbox ) >/dev/null 2>&1; rc=$?
[ $rc = 0 ] && grep -q '^dovecot_config_version = 2.4.0$' "$MP_DOVECOT_DIR/dovecot.conf" && grep -q 'apt-get install -y -qq dovecot-auth-lua' "$LOG" && [ -f "$MP_HELPER_LUA" ] && [ ! -e "$MP_HELPER" ] && [ ! -e "$MP_LIB/gn-mail-auth.php" ] && grep -q 'svc restart dovecot' "$LOG" && grep -q "doveconf -c $MP_DOVECOT_DIR/dovecot.conf.gn -n" "$LOG"; t $(( $? == 0 )) "Dovecot 2.4: dovecot-auth-lua installiert, 2.4-Konfiguration (geprüft) + Lua-Helfer, alter Helfer entfernt, Dovecot neu gestartet ($(grep -m1 -E '^(DIE|WARN)' "$OUT"))"
[ "$(stat -c %a "$MP_HELPER_LUA")" = 644 ] && grep -q '^# Paket-Vorgabe' "$MP_DOVECOT_DIR/dovecot.conf.gn-orig" && grep -q '^587 ' "$PF_POSTFIX_DIR/master.cf"; t $(( $? == 0 )) "Dovecot 2.4: Lua-Datei 0644 (ohne Geheimnis), Original-Sicherung bleibt, Postfix-Teil unverändert"
: > "$LOG"; ( setup_postbox ) >/dev/null 2>&1; ! grep -q 'svc restart dovecot\|apt-get install' "$LOG"; t $(( $? == 0 )) "Dovecot 2.4: zweiter Lauf ändert nichts (kein Neustart, keine Installation)"
ARGS=(programme aus); ( cmd_mailprog ) >/dev/null 2>&1; ARGS=(programme an); : > "$LOG"; : > "$OUT"; ( cmd_mailprog ) > "$T/screen24.txt" 2>&1; rc=$?
[ $rc = 0 ] && mp_on && ! grep -qF "$(cat "$MP_HELPER_SECRET")" "$T/screen24.txt" "$OUT" "$LOG" "$MP_HELPER_LUA" "$MP_DOVECOT_DIR/dovecot.conf"; t $(( $? == 0 )) "Dovecot 2.4: aus und wieder an; Geheimnis weder auf dem Bildschirm noch in Befehlszeile, Lua-Datei oder Konfiguration"
touch "$T/apt-bad"; rm -f "$T/pkg-dovecot-auth-lua"; ARGS=(programme aus); ( cmd_mailprog ) >/dev/null 2>&1; ARGS=(programme an); : > "$OUT"; ( cmd_mailprog ) >/dev/null 2>&1; rc=$?; rm -f "$T/apt-bad"
[ $rc != 0 ] && ! mp_on && grep -q 'dovecot-auth-lua ließ sich nicht installieren' "$OUT"; t $(( $? == 0 )) "Dovecot 2.4 ohne dovecot-auth-lua: klare Meldung, Mail-Programme bleiben aus"
DOVE_VER="2.3.21 (47349e2482)"; ( cmd_mailprog ) >/dev/null 2>&1; mp_on && [ -x "$MP_HELPER" ] && [ ! -e "$MP_HELPER_LUA" ] && grep -q '^  driver = checkpassword$' "$MP_DOVECOT_DIR/dovecot.conf"; t $(( $? == 0 )) "(zurück auf Dovecot 2.3: checkpassword-Helfer wieder da, Lua-Datei weg)"

# ---- Fehlerfälle beim Einschalten: nichts Halbes
rm -f "$MP_CONF"; ( mp_load; MP_ON=0; mp_save ); cp "$T/master.orig" "$PF_POSTFIX_DIR/master.cf"; ( setup_postbox ) >/dev/null 2>&1
DOVE_VER="2.5.0 (abcdef)"; : > "$OUT"; : > "$LOG"; ARGS=(programme an); ( cmd_mailprog ) >/dev/null 2>&1; rc=$?
[ $rc != 0 ] && ! mp_on && grep -q 'Dovecot 2.5 wird nicht unterstützt' "$OUT" && ! grep -q '^587 ' "$PF_POSTFIX_DIR/master.cf" && ! grep -q 'ufw allow 993' "$LOG"; t $(( $? == 0 )) "unbekannte Dovecot-Version (2.5): abgelehnt statt halb eingerichtet, Mailserver läuft wie vorher, keine Ports"
DOVE_VER="2.3.21 (47349e2482)"; touch "$T/dove-bad"; cp "$MP_DOVECOT_DIR/dovecot.conf.gn-orig" "$MP_DOVECOT_DIR/dovecot.conf"; : > "$OUT"; ( cmd_mailprog ) >/dev/null 2>&1; rc=$?
[ $rc != 0 ] && ! mp_on && grep -q '^# Paket-Vorgabe' "$MP_DOVECOT_DIR/dovecot.conf" && [ ! -e "$MP_DOVECOT_DIR/dovecot.conf.gn" ]; t $(( $? == 0 )) "ungültige Dovecot-Konfiguration (doveconf): alter Stand bleibt, aus"
rm -f "$T/dove-bad"; mv "$MAIL_CERT_DIR/fullchain.pem" "$T/fc"; : > "$OUT"; ( cmd_mailprog ) >/dev/null 2>&1; rc=$?
[ $rc != 0 ] && ! mp_on && grep -q 'nur mit TLS' "$OUT"; t $(( $? == 0 )) "ohne Zertifikat: Mail-Programme lassen sich nicht einschalten"
mv "$T/fc" "$MAIL_CERT_DIR/fullchain.pem"
( mail_load; MAIL_ON=0; mail_save ); : > "$OUT"; ( cmd_mailprog ) >/dev/null 2>&1; rc=$?; [ $rc != 0 ] && grep -q 'Zuerst den Mailserver einschalten' "$OUT"; t $(( $? == 0 )) "ohne öffentlichen Mailserver: abgelehnt"
( mail_load; MAIL_ON=1; mail_save ); ( cmd_mailprog ) >/dev/null 2>&1; mp_on; t $(( $? == 0 )) "(wieder an für die Webmail-Tests)"

# ---- Webmailer: Prüfsumme + Signatur (Download und gpg sind Attrappen)
mkdir -p "$T/rel/roundcubemail-$RC_VERSION"/{config,plugins,public_html,installer,bin,SQL,temp,logs}
echo '<?php // index' > "$T/rel/roundcubemail-$RC_VERSION/public_html/index.php"; echo '<?php // installer' > "$T/rel/roundcubemail-$RC_VERSION/public_html/installer.php"
echo '<?php // x' > "$T/rel/roundcubemail-$RC_VERSION/installer/index.php"; printf '#!/usr/bin/env php\n<?php\n' > "$T/rel/roundcubemail-$RC_VERSION/bin/updatedb.sh"
tar -czf "$T/rel/rc.tar.gz" -C "$T/rel" "roundcubemail-$RC_VERSION"
REAL_SUM=$(sha256sum "$T/rel/rc.tar.gz" | awk '{print $1}'); PIN=$RC_SHA256
curl() {   # liefert die lokale Attrappe statt GitHub/roundcube.net; merkt sich die Adressen
    local o="" u="" a; while [ $# -gt 0 ]; do case "$1" in -o) o=$2; shift ;; http*) u=$1 ;; esac; shift; done
    echo "curl $u" >> "$LOG"
    case "$u" in *.tar.gz) cp "$T/rel/rc.tar.gz" "$o" ;; *.tar.gz.asc) echo sig > "$o" ;; *pubkey.asc|*by-fingerprint*) [ -f "$T/key-bad" ] && return 22; echo key > "$o" ;; *) return 22 ;; esac
}
GPG_STATUS="[GNUPG:] GOODSIG C2946A9609CD56B4 Roundcube Developers"$'\n'"[GNUPG:] VALIDSIG 8970E37A698AF775D87D590DC2946A9609CD56B4 2026-11-23 1795432830 0 4 0 1 10 00 $RC_GPG_FPR"
gpg() { case "$*" in *--verify*) printf '%s\n' "$GPG_STATUS" ;; esac; return 0; }
: > "$OUT"; ! rcw_fetch "$T/fetch1" 2>/dev/null && grep -q 'Prüfsumme passt NICHT' "$OUT" && [ ! -e "$T/fetch1" ] && [ ! -e "$T/fetch1.tmp" ]; t $(( $? == 0 )) "Roundcube: falsche Prüfsumme → abgebrochen, nichts entpackt (fail closed)"
grep -q "curl https://github.com/roundcube/roundcubemail/releases/download/$RC_VERSION/roundcubemail-$RC_VERSION-complete.tar.gz$" "$LOG" && grep -q "roundcubemail-$RC_VERSION-complete.tar.gz.asc$" "$LOG"; t $(( $? == 0 )) "Roundcube: „complete“-Archiv + .asc von den GitHub-Releases"
RC_SHA256=$REAL_SUM
GPG_KEEP=$GPG_STATUS; GPG_STATUS="[GNUPG:] BADSIG C2946A9609CD56B4 x"; : > "$OUT"; ! rcw_fetch "$T/fetch2" 2>/dev/null && grep -q 'Signatur ungültig' "$OUT" && [ ! -e "$T/fetch2" ]; t $(( $? == 0 )) "Roundcube: ungültige Signatur → abgebrochen"
GPG_STATUS="[GNUPG:] GOODSIG 1111111111111111 Fremd"$'\n'"[GNUPG:] VALIDSIG 1111111111111111111111111111111111111111 2026-11-23 1 0 4 0 1 10 00 2222222222222222222222222222222222222222"; : > "$OUT"; ! rcw_fetch "$T/fetch3" 2>/dev/null && grep -q 'nicht vom festgelegten Release-Schlüssel' "$OUT"; t $(( $? == 0 )) "Roundcube: gültige Signatur eines FREMDEN Schlüssels → abgebrochen"
GPG_STATUS=""; : > "$OUT"; ! rcw_fetch "$T/fetch4" 2>/dev/null; t $(( $? == 0 )) "Roundcube: keine Signatur-Auskunft → abgebrochen"
GPG_STATUS=$GPG_KEEP; touch "$T/key-bad"; : > "$OUT"; ! rcw_fetch "$T/fetch5" 2>/dev/null && grep -q 'Release-Schlüssel nicht abrufbar' "$OUT"; t $(( $? == 0 )) "Roundcube: Schlüssel nicht abrufbar → abgebrochen (nie ohne Prüfung)"
rm -f "$T/key-bad"; : > "$OUT"; rcw_fetch "$T/fetch6" 2>/dev/null; rc=$?
[ $rc = 0 ] && [ -f "$T/fetch6/public_html/index.php" ] && [ ! -e "$T/fetch6/installer" ] && [ ! -e "$T/fetch6/public_html/installer.php" ] && [ ! -e "$T/fetch6/temp" ] && grep -q 'OK Signatur gültig' "$OUT"; t $(( $? == 0 )) "Roundcube: Prüfsumme + Signatur stimmen → entpackt, Einrichtungs-Assistent entfernt"
mkdir -p "$T/evil/roundcubemail-$RC_VERSION" "$T/evil/anderes"; echo x > "$T/evil/anderes/x"; tar -czf "$T/rel/rc.tar.gz" -C "$T/evil" "roundcubemail-$RC_VERSION" anderes; RC_SHA256=$(sha256sum "$T/rel/rc.tar.gz" | awk '{print $1}')
: > "$OUT"; ! rcw_fetch "$T/fetch7" 2>/dev/null && grep -q 'unerwartete Pfade' "$OUT"; t $(( $? == 0 )) "Roundcube: Archiv mit fremden Pfaden → abgebrochen"
tar -czf "$T/rel/rc.tar.gz" -C "$T/rel" "roundcubemail-$RC_VERSION"; RC_SHA256=$(sha256sum "$T/rel/rc.tar.gz" | awk '{print $1}')

# ---- Webmailer: einrichten
mkdir -p "$T/look"; for f in ghostnode_look.php ghostnode.css ghostnode.js; do cp "$HERE/../../server/themes/roundcube-ghostnode/$f" "$T/look/"; done; RCW_LOOK_SRC=$T/look
mkdir -p "$T/phpfpm"; printf 'ghostnode-turn|turn.example.org voice.example.org mail.example.org|0|redirect\n' > "$CONF_DIR/nginx-sites"
rcw_php() { echo "rcw_php" >> "$LOG"; mkdir -p "$RCW_STATE/db" "$RCW_STATE/temp" "$RCW_LOG"; RCW_PHP=8.3; }   # Pakete/FPM-Pool: eigener Test unten
: > "$LOG"; : > "$OUT"; ARGS=(webmail an); ( cmd_webmail ) > "$T/screen2.txt" 2>&1; rc=$?
[ $rc = 0 ] && rcw_on && [ -f "$RCW_DIR/public_html/index.php" ]; t $(( $? == 0 )) "webmail an: Roundcube eingerichtet ($(grep -m1 -E '^(DIE|WARN|FAIL)' "$OUT"))"
C=$RCW_DIR/config/config.inc.php
php -l "$C" >/dev/null 2>&1 && grep -qF "\$config['oauth_password_claim'] = 'gn_mail_pw';" "$C" && grep -qF "\$config['oauth_identity_fields'] = ['gn_mail_address'];" "$C" && grep -qF "\$config['oauth_config_uri'] = 'https://example.org/.well-known/openid-configuration';" "$C" && grep -qF "\$config['oauth_login_redirect'] = true;" "$C" && grep -qF "\$config['oauth_pkce'] = 'S256';" "$C"; t $(( $? == 0 )) "Roundcube-Konfiguration: gültiges PHP, Anmeldung über OIDC der Webseite mit Sitzungspasswort (PKCE)"
grep -qF "\$config['imap_host'] = 'ssl://127.0.0.1:993';" "$C" && grep -qF "\$config['smtp_host'] = 'ssl://127.0.0.1:465';" "$C" && grep -qF "'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'mail.example.org'" "$C" && grep -qF "\$config['managesieve_host'] = 'tls://127.0.0.1:4190';" "$C"; t $(( $? == 0 )) "Roundcube-Konfiguration: IMAP/SMTP/Filter lokal, immer TLS mit Zertifikatsprüfung"
grep -qF "'archive', 'zipdownload', 'markasjunk', 'managesieve', 'ghostnode_look'" "$C" && grep -qF "\$config['enable_installer'] = false;" "$C" && grep -qF "sqlite:///$RCW_STATE/db/roundcube.sqlite?mode=0600" "$C" && grep -qF "\$config['skin'] = 'elastic';" "$C"; t $(( $? == 0 )) "Roundcube-Konfiguration: Plugins, SQLite außerhalb des Codes, kein Assistent, Skin Elastic + GhostNode-Look"
DES=$(sed -n "s/^RC_DES_KEY='\(.*\)'$/\1/p" "$RCW_ENV"); [ "${#DES}" = 24 ] && grep -q "^RC_OIDC_SECRET='gns_$OIDC_SECRET'$" "$RCW_ENV" && cmp -s "$RCW_ENV" "$RCW_ENV_RUN" && [ "$(stat -c %a "$RCW_ENV")" = 600 ] && [ "$(stat -c %a "$RCW_ENV_RUN")" = 640 ]; t $(( $? == 0 )) "Roundcube-Geheimnisse: des_key (24 Zeichen, zufällig) + OIDC-Geheimnis nur in den env-Dateien (0600 / 0640 root:roundcube)"
! grep -qF "$DES" "$C" "$T/screen2.txt" "$OUT" "$LOG" && ! grep -qF "$OIDC_SECRET" "$C" "$T/screen2.txt" "$OUT" "$LOG"; t $(( $? == 0 )) "Roundcube-Geheimnisse stehen nicht in der Konfiguration, nicht auf dem Bildschirm, in keiner Befehlszeile"
out=$(php -r 'include $argv[1]; echo $config["des_key"], "|", $config["oauth_client_id"], "|", strlen($config["oauth_client_secret"]);' "$C" 2>/dev/null); [ "$out" = "$DES|gnc_aaaaaaaaaaaaaaaaaaaaaaaa|52" ]; t $(( $? == 0 )) "Roundcube liest die Geheimnisse zur Laufzeit aus der env-Datei"
[ -f "$RCW_DIR/plugins/ghostnode_look/ghostnode.css" ] && php -l "$RCW_DIR/plugins/ghostnode_look/ghostnode_look.php" >/dev/null 2>&1; t $(( $? == 0 )) "GhostNode-Look als eigenes Plugin eingespielt"
N=$RCW_SITE
grep -q 'server_name mail.example.org;' "$N" && grep -qF "root $RCW_DIR/public_html;" "$N" && grep -qF 'location ~ ^/(index|static)\.php(/|$) {' "$N" && grep -qF 'location ~ \.php(/|$) { return 404; }' "$N" && grep -qF "fastcgi_pass unix:$RCW_SOCK;" "$N" && grep -qF "ssl_certificate $MAIL_CERT_DIR/fullchain.pem;" "$N" && grep -q 'return 301 https' "$N"; t $(( $? == 0 )) "nginx: mail.<domain> → nur public_html, nur index.php/static.php, HTTPS mit dem Mail-Zertifikat"
grep -q '^nginx_site ghostnode-turn turn.example.org voice.example.org 0 redirect$' "$LOG" && grep -qx 'ghostnode-turn|turn.example.org voice.example.org|0|redirect' "$CONF_DIR/nginx-sites"; t $(( $? == 0 )) "nginx: mail.<domain> aus der alten Umleitung genommen (kein doppelter Servername)"
grep -q 'mailprog.php oidc ensure --url=https://mail.example.org --rotate' "$LOG" && grep -q 'mailprog.php set --webmail=https://mail.example.org' "$LOG"; t $(( $? == 0 )) "webmail an: OIDC-App angelegt, Webmail-Adresse in der Webseite gespeichert"
grep -q "^RCW_INSTALLED='$RC_VERSION'$" "$MP_CONF"; t $(( $? == 0 )) "webmail an: installierte Version gemerkt"
: > "$LOG"; cp "$RCW_ENV" "$T/env.keep"; ( rcw_install ) >/dev/null 2>&1
! grep -q 'curl \|--rotate' "$LOG" && cmp -s "$RCW_ENV" "$T/env.keep"; t $(( $? == 0 )) "webmail zweiter Lauf (update): kein neuer Download, Geheimnisse bleiben (keine abgemeldeten Sitzungen)"
ARGS=(webmail status); o=$(cmd_webmail 2>&1); grep -q "Roundcube:   $RC_VERSION" <<<"$o" && ! grep -qF "$DES" <<<"$o" && ! grep -qF "$OIDC_SECRET" <<<"$o"; t $(( $? == 0 )) "webmail status: Version, kein Geheimnis"
touch "$T/nginx-bad"; cp "$N" "$T/n.keep"; echo "kaputt" >> "$T/look/ghostnode.css"; : > "$OUT"; ( rcw_nginx ) >/dev/null 2>&1; rc=$?; rm -f "$T/nginx-bad"
[ $rc != 0 ] && cmp -s "$N" "$T/n.keep"; t $(( $? == 0 )) "nginx-Prüfung schlägt fehl → alter Block bleibt"
# FPM-Pool (eigene Funktion, mit Attrappen)
eval "$(root_func rcw_php | sed "s#/etc/php/#$T/phpfpm/#")"; mkdir -p "$T/phpfpm/8.3/fpm/pool.d"; : > "$LOG"
rcw_php; rc=$?; P=$T/phpfpm/8.3/fpm/pool.d/roundcube.conf
[ $rc = 0 ] && grep -q '^user = roundcube$' "$P" && grep -qF "listen = $RCW_SOCK" "$P" && grep -qF "php_admin_value[open_basedir] = $RCW_DIR:$RCW_STATE:$RCW_LOG:$RCW_ENV_RUN:" "$P" && grep -q 'install_quiet php8.3-fpm php8.3-sqlite3' "$LOG" && ! grep -qF "$CONF_DIR/" "$P"; t $(( $? == 0 )) "PHP-FPM-Pool „roundcube“: eigener Benutzer/Socket, open_basedir ohne /etc/ghostnode"

# ---- Zertifikat erneuert → HTTPS für autoconfig, wenn die Namen drinstehen
echo "DNS:example.org, DNS:mail.example.org, DNS:autoconfig.example.org" > "$T/cert-names"; mp_auto_site 1
grep -q 'listen 443 ssl;' "$MP_AUTO_SITE" && grep -q '    server_name autoconfig.example.org;' "$MP_AUTO_SITE" && [ "$(grep -c 'server_name' "$MP_AUTO_SITE")" = 2 ]; t $(( $? == 0 )) "autoconfig: HTTPS nur für Namen, die im Zertifikat stehen"

# ---- ausschalten
: > "$LOG"; : > "$OUT"; ARGS=(webmail aus); ( cmd_webmail ) >/dev/null 2>&1
! rcw_on && [ ! -e "$RCW_SITE" ] && grep -q 'mailprog.php oidc remove' "$LOG" && grep -q 'mailprog.php set --webmail=$' "$LOG" && grep -q 'nginx_site ghostnode-turn turn.example.org voice.example.org mail.example.org 0 redirect' "$LOG" && [ -d "$RCW_STATE/db" ] && mp_on; t $(( $? == 0 )) "webmail aus: nginx-Block + OIDC-App weg, Umleitung zurück, Daten bleiben, Mail-Programme laufen weiter"
( rcw_install ) >/dev/null 2>&1; rcw_on; t $(( $? == 0 )) "(Webmail wieder an)"
mkdir -p "$MP_VMAIL_DIR/u1/Maildir"; echo mail > "$MP_VMAIL_DIR/u1/Maildir/x"
: > "$LOG"; : > "$OUT"; ARGS=(programme aus); ( cmd_mailprog ) >/dev/null 2>&1
! mp_on && ! rcw_on && ! grep -q '^587 \|^465 \|^gnpolicy\|gn-mailprog' "$PF_POSTFIX_DIR/master.cf" && grep -q '^submission inet' "$PF_POSTFIX_DIR/master.cf" && grep -q '^smtps ' "$PF_POSTFIX_DIR/master.cf" && ! grep -q 'virtual_alias_maps\|vmail' "$PF_POSTFIX_DIR/main.cf" && ! grep -q "$MP_LMTP_DOMAIN" "$PF_TRANSPORT_MAP"; t $(( $? == 0 )) "programme aus: Postfix wie vorher (eigener Block weg, alte submission/smtps-Zeilen zurück, keine Kopie, kein LMTP), Webmail mit aus"
for p in 993 995 587 465; do grep -q "ufw delete allow $p/tcp" "$LOG" || { false; break; }; done && grep -q 'svc stop dovecot' "$LOG" && grep -q 'mailprog.php set --programme=0 --webmail=$' "$LOG" && [ ! -e "$MP_F2B" ] && [ ! -e "$MP_F2B_FILTER" ] && [ ! -e "$MP_AUTO_SITE" ]; t $(( $? == 0 )) "programme aus: Ports zu, Dovecot gestoppt, Webseite aus, fail2ban-Jail und autoconfig-Block weg"
[ -f "$MP_VMAIL_DIR/u1/Maildir/x" ] && [ -d "$RCW_STATE/db" ]; t $(( $? == 0 )) "programme aus: Postfächer (Maildir) und Webmail-Daten bleiben – nichts wird gelöscht"
FW_PROT_CACHE=""; ! fw_protected | grep -qE '^(993|995|587|465) '; t $(( $? == 0 )) "aus: Mail-Ports nicht mehr geschützt"

# ---- „mail aus“ nimmt die Mail-Programme mit; Befehle und Hilfe
ARGS=(programme an); ( cmd_mailprog ) >/dev/null 2>&1; mp_on; t $(( $? == 0 )) "(wieder an)"
: > "$LOG"; ( mail_off ) >/dev/null 2>&1; ! pf_mail_on && ! grep -qx "MP_ON='1'" "$MP_CONF" && grep -q 'svc stop dovecot' "$LOG"; t $(( $? == 0 )) "ghostnode mail aus: Mail-Programme werden mit abgeschaltet (kein Dienst ohne Mailserver)"
ARGS=(programme unsinn); : > "$OUT"; ( cmd_mailprog ) >/dev/null 2>&1; rc=$?; [ $rc != 0 ] && grep -q 'Aufruf: ghostnode mail programme' "$OUT"; t $(( $? == 0 )) "unbekannter Unterbefehl → Aufruf-Hinweis"
grep -q 'programme|programm|mailprogramme) cmd_mailprog ;;' "$RSRC" && grep -q 'webmail) cmd_webmail ;;' "$RSRC" && grep -q 'programme \[status|an|aus\]' "$RSRC" && grep -q 'webmail \[status|an|aus|update\]' "$RSRC"; t $(( $? == 0 )) "cmd_mail kennt „programme“ und „webmail“, Hilfe nennt beide"
grep -q 'COMPREPLY=($(compgen -W "status an aus init dns check test-ausgang relay virenscan sperrlisten programme webmail"' "$RSRC" && root_grep -q '"${COMP_WORDS\[2\]:-}" = webmail'; t $(( $? == 0 )) "Tab-Vervollständigung: mail programme|webmail"
grep -q 'declare -F mp_update >/dev/null; } && { mp_update || true; }' "$RSRC" && root_grep -q 'try-reload-or-restart dovecot' && grep -q 'autoconfig.$(pf_mail_domain)' "$RSRC"; t $(( $? == 0 )) "eingehängt: ghostnode update, Zertifikats-Verlängerung (Dovecot lädt neu), Namen fürs Zertifikat"
! root_block mailprog | grep -nE 'doveadm auth (test|login)|LOGIN .*\$|curl .*imaps?://' ; t $(( $? == 0 )) "Block enthält keinen Anmelde-Test gegen Konten"

DOC="$HERE/../../server/ROOTSERVER.md"; PINV=$(sed -n 's/^RC_VERSION=//p' "$RSRC"); PINS=$(sed -n 's/^RC_SHA256=//p' "$RSRC"); PINF=$(sed -n 's/^RC_GPG_FPR=\([0-9A-F]*\).*/\1/p' "$RSRC")
grep -q "Roundcube Webmail.*\*\*$PINV\*\*.*$PINS.*$PINF.*GPL-3.0-or-later" "$DOC" && grep -q 'Dovecot.*MIT und LGPL-2.1' "$DOC" && grep -q 'ghostnode mail programme an' "$DOC" && grep -q 'ghostnode mail webmail an' "$DOC" && grep -q 'autoconfig.<domain>' "$DOC"; t $(( $? == 0 )) "ROOTSERVER.md: Roundcube (Version, Prüfsumme, Fingerabdruck wie im Script) + Lizenzen, Befehle, DNS"
echo "mailprog_root_test: $PASS ok, $FAILN Fehler"
[ "$FAILN" = 0 ]
