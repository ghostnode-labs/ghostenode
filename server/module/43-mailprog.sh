# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mailprog: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# ---------------------------------------------------------------- Roundcube (Webmailer, „ghostnode mail webmail an“ – Block gn-mailprog)
# Feste Version + Prüfsumme + Fingerabdruck des Release-Schlüssels stehen HIER (Lizenz: GPL-3.0-or-later, eigenständiges Programm, unverändert).
# Quelle: das „complete“-Archiv der neuesten stabilen Veröffentlichung auf https://github.com/roundcube/roundcubemail/releases (mit .asc-Signatur).
# Neue Version: RC_VERSION und RC_SHA256 ändern (Prüfsumme von roundcube.net/download bzw. der Release-Seite; Signatur mit gpg geprüft).
RC_VERSION=1.7.7
RC_SHA256=cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb
RC_GPG_FPR=F3E4C04BB3DB5D4215C45F7F5AB2BAA141C4F7D5    # „Roundcube Developers <devs@roundcube.net>“ – Hauptschlüssel (signiert wird mit einem Unterschlüssel davon)
RC_URL=${RC_URL:-https://github.com/roundcube/roundcubemail/releases/download}
RC_KEY_URL=${RC_KEY_URL:-https://roundcube.net/download/pubkey.asc}
RC_KEY_URL2=${RC_KEY_URL2:-https://keys.openpgp.org/vks/v1/by-fingerprint/$RC_GPG_FPR}   # Ausweich-Quelle; es zählt allein der Fingerabdruck oben

# >>> gn-mailprog (9.6: Mail-Programme IMAP/POP3/SMTP + Webmailer Roundcube – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mailprog_root_test.sh)
# „ghostnode mail programme an“ (braucht „ghostnode mail an“ + Zertifikat für mail.<domain>):
#   • Dovecot (Debian-Pakete, MIT/LGPL-2.1): IMAP 993 + POP3 995 nur mit TLS, Maildir unter /var/vmail/u<ID> (Benutzer vmail), Filter (Sieve,
#     nur 127.0.0.1:4190 für den Webmailer). Die EIGENE dovecot.conf ersetzt die des Pakets ganz (keine System-Konten, kein PAM).
#   • Anmeldung nur mit App-Passwörtern der Webseite: passdb „checkpassword“ → Helfer gn-mail-auth → http://127.0.0.1:<Apache>/mailauth.php
#     (gemeinsames Geheimnis, nie das Webseiten-Passwort; Rechte, Bremse und Protokoll macht die Webseite – inc/modules/mailprog.php).
#   • Zustellung doppelt: jede Mail geht wie bisher ins Postfach der Webseite (Pipe) UND als Kopie per LMTP nach Dovecot –
#     über virtual_alias_maps „adresse → adresse, u<ID>@mailbox.ghostnode.invalid“ (Liste aus der Webseite, alle 2 min). Spam → Ordner „Junk“ (Sieve).
#   • Senden: Postfix 587 (STARTTLS) + 465 (TLS) mit Anmeldung über Dovecot, Absender nur die eigenen Adressen (smtpd_sender_login_maps),
#     höchstens 10 Empfänger je Mail, Tagesgrenze der Webseite (Policy-Dienst tools/mail-policy.php), DKIM über den vorhandenen rspamd-Milter.
#     Port 25 bleibt ohne Anmeldung (kein Relay) – alle SASL-Einstellungen stehen nur an den beiden Submission-Diensten in master.cf.
# „ghostnode mail webmail an“: Roundcube (GPL-3.0-or-later, feste Version + SHA-256 + Signatur des Release-Schlüssels) unter https://mail.<domain>/,
#   eigener PHP-FPM-Pool/Benutzer „roundcube“, SQLite in /var/lib/roundcube (0700), Anmeldung über „Mit GhostNode anmelden“ (Recht mail.webmail):
#   Roundcube bekommt von der Webseite ein 12-h-Sitzungspasswort (oauth_password_claim) – kein Master-Passwort, kein XOAUTH2.
# Nichts davon wird ohne den Befehl eingeschaltet; „ghostnode update“ hält nur, was an ist.
# Dovecot 2.3 (Debian 12, Ubuntu 22.04/24.04) UND 2.4 (Debian 13, Ubuntu 26.04) – erkannt über „dovecot --version“:
#   2.3: alte Konfigurations-Sprache, Anmeldung über passdb „checkpassword“ (Helfer gn-mail-auth: Shell + PHP).
#   2.4: neue Konfigurations-Sprache (dovecot_config_version, mail_driver/mail_path, ssl_server_cert_file, benannte Blöcke); „checkpassword“ gibt es
#        dort nicht mehr → passdb „lua“ (Paket dovecot-auth-lua) mit gn-mail-auth.lua: dieselbe Anfrage an mailauth.php über den eingebauten
#        HTTP-Client von Dovecot – kein fremdes Programm, nichts über Argumente, Geheimnis aus derselben Datei, auth-worker läuft als „dovecot“.
#   Andere Versionen werden abgelehnt statt halb eingerichtet. Vorbild für Abläufe: Dovecot-/Postfix-/Roundcube-Doku (siehe inc/modules/mailprog.php) – kein fremder Code.
MP_CONF=$CONF_DIR/mailprog.conf
MP_CONF_VARS=(MP_ON MP_QUOTA_MB RCW_ON RCW_INSTALLED RCW_PREV RCW_UPDATED)
MP_ENV=$CONF_DIR/mailprog.env                      # MP_AUTH_SECRET für die Webseite (0640 root:$APP_USER) – Hauptkopie, im Backup der Einstellungen
MP_RUN_DIR=/etc/ghostnode-mail                     # Arbeitskopien für dovecot/roundcube – die dürfen $CONF_DIR (0750 root:$APP_USER) nicht betreten; Ordner 0755, Dateien 0640 root:<Dienst>
MP_HELPER_SECRET=$MP_RUN_DIR/mail-auth.secret      # dieselbe Zeichenfolge für den Helfer (0640 root:dovecot) – nie auf dem Bildschirm
MP_LMTP_DOMAIN=mailbox.ghostnode.invalid           # interne Zustell-Domain (= MP_LMTP_DOMAIN der Webseite)
MP_VMAIL_USER=vmail
MP_VMAIL_DIR=/var/vmail
MP_DOVECOT_DIR=/etc/dovecot
MP_DOVECOT_USERS=$MP_DOVECOT_DIR/gn-users           # Postfach-Liste (passwd-file, ohne Passwörter; Zusatz: Hauptadresse für die Abwesenheitsnotiz)
MP_DOVECOT_GROUP=dovecot
MP_SIEVE_DIR=/var/lib/ghostnode/sieve
MP_LIB=/usr/local/lib/ghostnode
MP_HELPER=$MP_LIB/gn-mail-auth
MP_HELPER_LUA=$MP_LIB/gn-mail-auth.lua             # Dovecot 2.4: passdb lua
MP_ALIAS_MAP=$PF_POSTFIX_DIR/gn_mailprog_alias      # adresse → adresse, u<ID>@mailbox… (Kopie nach Dovecot)
MP_SENDER_MAP=$PF_POSTFIX_DIR/gn_mailprog_senders   # adresse → u<ID>@mailbox… (wer darf mit welchem Absender senden)
MP_F2B=/etc/fail2ban/jail.d/ghostnode-mailprog.conf
MP_F2B_FILTER=/etc/fail2ban/filter.d/ghostnode-dovecot.conf   # eigener Filter: der mitgelieferte „dovecot“-Filter (fail2ban 1.1) erkennt die Zeilen von Dovecot 2.4 nicht
MP_BACKUP_HOOK=$CONF_DIR/backup.d/mailprog.sh
MP_PORTS=(993 995 587 465)
MP_SIEVE_PORT=4190
MP_POLICY_RC=/usr/sbin/policy-rc.d                  # nur während der Installation von Dovecot (kein Start mit der Paket-Vorgabe)
MP_AUTO_SITE=/etc/nginx/sites-available/ghostnode-mailauto.conf   # autoconfig.<domain> / autodiscover.<domain> → Webseite (.htaccess → mailconfig.php)

RCW_DIR=/var/www/roundcube
RCW_STATE=/var/lib/roundcube                        # db/ (SQLite), temp/ – gehört dem Benutzer roundcube, 0700
RCW_LOG=/var/log/roundcube
RCW_USER=roundcube
RCW_ENV=$CONF_DIR/roundcube.env                     # RC_DES_KEY, RC_OIDC_CLIENT, RC_OIDC_SECRET – Hauptkopie (0600 root, im Backup der Einstellungen)
RCW_ENV_RUN=$MP_RUN_DIR/roundcube.env               # Arbeitskopie, die Roundcube zur Laufzeit liest (0640 root:roundcube)
RCW_SITE=/etc/nginx/sites-available/ghostnode-webmail.conf
RCW_SOCK=/run/php/roundcube.sock
RCW_PLUGINS=(archive zipdownload markasjunk managesieve)

mp_load() {
    mail_load
    if [ -f "$MP_CONF" ] && conf_source_ok "$MP_CONF"; then . "$MP_CONF"; fi
    MP_ON=${MP_ON:-0}; MP_QUOTA_MB=${MP_QUOTA_MB:-1024}; RCW_ON=${RCW_ON:-0}; RCW_INSTALLED=${RCW_INSTALLED:-}; RCW_PREV=${RCW_PREV:-}; RCW_UPDATED=${RCW_UPDATED:-}
    [[ "$MP_QUOTA_MB" =~ ^[1-9][0-9]{1,5}$ ]] || MP_QUOTA_MB=1024
    return 0
}
mp_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MP_CONF" "${MP_CONF_VARS[@]}"; chmod 640 "$MP_CONF"; }
mp_on() { [ -f "$MP_CONF" ] && grep -qx "MP_ON='1'" "$MP_CONF" && pf_mail_on; }   # Mail-Programme nur zusammen mit dem öffentlichen Mailserver
rcw_on() { mp_on && grep -qx "RCW_ON='1'" "$MP_CONF"; }
mp_submit_users() { if mp_on; then printf ', %s' "$MP_VMAIL_USER"; fi; }   # Sieve (Abwesenheitsnotiz) übergibt als vmail an sendmail
mp_dovecot_major() { dovecot --version 2>/dev/null | sed -n 's/^\([0-9][0-9]*\.[0-9][0-9]*\).*/\1/p'; }
mp_site() { runuser -u "$APP_USER" -- php "$WEB_DIR/tools/mailprog.php" "$@"; }
mp_secret_new() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 48; }

mp_secret() {   # gemeinsames Geheimnis Helfer ↔ Webseite: einmal erzeugen, in zwei Dateien (je eine Gruppe) – Wert nie auf einer Befehlszeile
    local s=""
    if [ -s "$MP_ENV" ]; then s=$(sed -n "s/^MP_AUTH_SECRET='\([A-Za-z0-9]\{32,128\}\)'$/\1/p" "$MP_ENV" | head -1); fi
    if [ -z "$s" ]; then s=$(mp_secret_new); fi
    [ "${#s}" -ge 32 ] || { warn "Geheimnis für die Anmeldung der Mail-Programme ließ sich nicht erzeugen."; return 1; }
    install -d -m 0755 "$MP_RUN_DIR"
    ( umask 077; printf "MP_AUTH_SECRET='%s'\n" "$s" > "$MP_ENV.tmp"; printf '%s\n' "$s" > "$MP_HELPER_SECRET.tmp" )
    chown root:"$APP_USER" "$MP_ENV.tmp" 2>/dev/null || true; chmod 640 "$MP_ENV.tmp"; mv -f "$MP_ENV.tmp" "$MP_ENV"
    chown root:"$MP_DOVECOT_GROUP" "$MP_HELPER_SECRET.tmp" 2>/dev/null || true; chmod 640 "$MP_HELPER_SECRET.tmp"; mv -f "$MP_HELPER_SECRET.tmp" "$MP_HELPER_SECRET"
}
mp_helper_sh() {   # Dovecot (checkpassword) ruft dies als Benutzer „dovecot“ auf: Name+Passwort kommen auf Dateinummer 3, nie über Argumente
    cat <<EOF
#!/bin/sh
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – Anmeldung der Mail-Programme: fragt die Webseite (nur 127.0.0.1).
# Rückgabe nach dem checkpassword-Protokoll von Dovecot: 0 = weiter mit dem Antwort-Programm (\$@), 1 = abgelehnt, 111 = später nochmal.
[ "\${AUTHORIZED:-}" = 1 ] && exit 1          # Nachschlagen ohne Passwort gibt es hier nicht
[ -n "\${CREDENTIALS_LOOKUP:-}" ] && exit 1   # Passwörter werden nie herausgegeben
# pcre.jit=0: läuft auch, wenn der Dienst kein ausführbares Speicher-Mapping erlaubt (systemd: MemoryDenyWriteExecute) – sonst schlüge jede Anmeldung fehl
u=\$(/usr/bin/php -d pcre.jit=0 -d display_errors=0 -d log_errors=0 $MP_LIB/gn-mail-auth.php 2>/dev/null); rc=\$?
[ "\$rc" = 0 ] || { [ "\$rc" = 1 ] && exit 1; exit 111; }
case "\$u" in u[1-9]*@$MP_LMTP_DOMAIN) ;; *) exit 111 ;; esac
case "\$u" in *[!a-z0-9@.]*) exit 111 ;; esac
USER=\$u; export USER
exec "\$@"
EOF
}
mp_helper_php() {   # liest Name\0Passwort\0 von Dateinummer 3 und fragt mailauth.php direkt am internen Apache (nicht über nginx)
    cat <<EOF
<?php
// erzeugt von ghostnode-root.sh (ghostnode mail programme) – Teil von gn-mail-auth. Ausgabe: Postfach-Name. Rückgabe 0 ok, 1 abgelehnt, 111 Fehler.
\$in = @file_get_contents('php://fd/3', false, null, 0, 1024);
\$p = is_string(\$in) ? explode("\\0", \$in) : [];
if (count(\$p) < 2 || \$p[0] === '' || \$p[1] === '' || strlen(\$p[0]) > 254 || strlen(\$p[1]) > 128) exit(1);
\$secret = trim((string)@file_get_contents('$MP_HELPER_SECRET'));
if (strlen(\$secret) < 32) exit(111);
\$body = http_build_query(['user' => \$p[0], 'pass' => \$p[1], 'service' => (string)getenv('SERVICE'), 'ip' => (string)getenv('TCPREMOTEIP')]);
\$ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0,
    'header' => "Host: $DOMAIN\\r\\nX-GN-Mail-Auth: \$secret\\r\\nContent-Type: application/x-www-form-urlencoded\\r\\nConnection: close\\r\\n", 'content' => \$body]]);
\$r = @file_get_contents('http://127.0.0.1:$BACKEND_PORT/mailauth.php', false, \$ctx);
\$code = isset(\$http_response_header[0]) && preg_match('#^HTTP/\\S+ (\\d{3})#', \$http_response_header[0], \$m) ? (int)\$m[1] : 0;
if (\$code === 200 && is_string(\$r) && preg_match('/^OK (u[1-9][0-9]{0,9}@' . preg_quote('$MP_LMTP_DOMAIN', '/') . ')\\n?\$/', \$r, \$m)) { echo \$m[1]; exit(0); }
exit(\$code === 403 ? 1 : 111);
EOF
}
mp_sieve_text() {   # vor den eigenen Filtern: von rspamd markierter Spam → Ordner „Junk“
    printf '# erzeugt von ghostnode-root.sh – Spam (X-Spam-Status: Yes, gesetzt vom rspamd-Milter) in den Ordner Junk\nrequire ["fileinto", "mailbox"];\nif header :matches "X-Spam-Status" "Yes*" {\n    fileinto :create "Junk";\n    stop;\n}\n'
}
mp_helper_lua() {   # Dovecot 2.4 (passdb lua): fragt mailauth.php direkt am internen Apache – läuft im auth-worker (Benutzer dovecot)
    cat <<EOF
-- erzeugt von ghostnode-root.sh (ghostnode mail programme) – Anmeldung der Mail-Programme unter Dovecot 2.4 (passdb lua).
-- Fragt die Webseite (nur 127.0.0.1, gemeinsames Geheimnis aus $MP_HELPER_SECRET); das Passwort steht nie in einer Befehlszeile oder im Protokoll.
-- Antworten: 200 „OK <Postfach>“ = angenommen · 403 = abgelehnt · alles andere = vorübergehender Fehler (nie „falsches Passwort“).
-- Eigener Code für GhostNode Labs; gelesen wurde die Dovecot-Doku (Lua-Authentifizierung, dovecot.http.client).
local SECRET_FILE = "$MP_HELPER_SECRET"
local URL = "http://127.0.0.1:$BACKEND_PORT/mailauth.php"
local HOST = "$DOMAIN"
local MAILBOX = "^OK (u[1-9][0-9]*@${MP_LMTP_DOMAIN//./%.})\n?\$"
local client = nil

local function urlencode(s)
  return (tostring(s):gsub("[^%w%-%._~]", function(c) return string.format("%%%02X", string.byte(c)) end))
end
local function secret()
  local f = io.open(SECRET_FILE, "r")
  if not f then return nil end
  local s = f:read("*l")
  f:close()
  if not s or #s < 32 or s:find("[^%w]") then return nil end
  return s
end
local function field(req, name)
  local ok, v = pcall(function() return req[name] end)
  if ok and type(v) == "string" and v ~= "" then return v end
  return nil
end

function auth_password_verify(req, password)
  local user = field(req, "user") or ""
  if user == "" or #user > 254 or password == nil or password == "" or #password > 128 then
    return dovecot.auth.PASSDB_RESULT_PASSWORD_MISMATCH, ""
  end
  local s = secret()
  if not s then return dovecot.auth.PASSDB_RESULT_INTERNAL_FAILURE, "Geheimnis fehlt" end
  if not client then client = dovecot.http.client { request_timeout = "8s", request_max_attempts = 1, request_max_redirects = 0 } end
  local r = client:request { url = URL, method = "POST" }
  r:add_header("Host", HOST)
  r:add_header("X-GN-Mail-Auth", s)
  r:add_header("Content-Type", "application/x-www-form-urlencoded")
  r:set_payload("user=" .. urlencode(user) .. "&pass=" .. urlencode(password)
    .. "&service=" .. urlencode(field(req, "protocol") or field(req, "service") or "")
    .. "&ip=" .. urlencode(field(req, "remote_ip") or field(req, "rip") or ""))
  local resp = r:submit()
  local code = resp:status()
  if code == 200 then
    local u = string.match(resp:payload() or "", MAILBOX)
    if u then return dovecot.auth.PASSDB_RESULT_OK, { user = u } end
    return dovecot.auth.PASSDB_RESULT_INTERNAL_FAILURE, "unerwartete Antwort der Webseite"
  elseif code == 403 then
    return dovecot.auth.PASSDB_RESULT_PASSWORD_MISMATCH, ""
  end
  return dovecot.auth.PASSDB_RESULT_INTERNAL_FAILURE, "Webseite antwortet mit " .. tostring(code)
end

-- Nachschlagen ohne Passwort gibt es nicht (keine Passwörter herausgeben, keine anderen Anmelde-Verfahren)
function auth_passdb_lookup(req)
  return dovecot.auth.PASSDB_RESULT_USER_UNKNOWN, ""
end
EOF
}
mp_dovecot_conf24() {   # vollständige dovecot.conf in der Sprache von Dovecot 2.4 – enthält keine Geheimnisse
    mp_load
    local listen="*"; [ "$MAIL_IPV6" = 1 ] && listen="*, ::"
    local vuid; vuid=$(id -u "$MP_VMAIL_USER" 2>/dev/null || echo 5000)
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – nicht von Hand ändern, wird bei install/update neu geschrieben.
# Vollständige Konfiguration für Dovecot 2.4: conf.d/ des Pakets wird NICHT eingebunden (keine System-Konten, kein PAM). Original: dovecot.conf.gn-orig
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
protocols = imap pop3 lmtp sieve
listen = $listen
login_greeting = $MAIL_HOST bereit.

# ---- Anmeldung: nur mit TLS, nur App-Passwörter der Webseite (Lua fragt mailauth.php), keine Passwörter im Protokoll, kein Zwischenspeicher
ssl = required
ssl_server_cert_file = $MAIL_CERT_DIR/fullchain.pem
ssl_server_key_file = $MAIL_CERT_DIR/privkey.pem
ssl_min_protocol = TLSv1.2
auth_allow_cleartext = no
auth_mechanisms = plain login
auth_username_format = %{user | lower}
auth_failure_delay = 2 secs
auth_verbose = yes
auth_verbose_passwords = no
auth_cache_size = 0
passdb lua {
  lua_file = $MP_HELPER_LUA
}
userdb passwd-file {
  auth_username_format = %{user}
  passwd_file_path = $MP_DOVECOT_USERS
  fields {
    uid:default = $MP_VMAIL_USER
    gid:default = $MP_VMAIL_USER
    home:default = $MP_VMAIL_DIR/%{user | username}
  }
}

# ---- Postfächer: Maildir je Konto (u<ID>), nur der Benutzer $MP_VMAIL_USER
mail_driver = maildir
mail_path = ~/Maildir
mail_privileged_group =
first_valid_uid = $vuid
last_valid_uid = $vuid
recipient_delimiter = +
mail_plugins {
  quota = yes
}
quota "User quota" {
  storage_size = ${MP_QUOTA_MB}M
  storage_grace = $(( MP_QUOTA_MB / 10 ))M
}
namespace inbox {
  inbox = yes
  separator = /
  mailbox Drafts {
    special_use = \Drafts
    auto = subscribe
  }
  mailbox Sent {
    special_use = \Sent
    auto = subscribe
  }
  mailbox Junk {
    special_use = \Junk
    auto = subscribe
    autoexpunge = 30d
  }
  mailbox Trash {
    special_use = \Trash
    auto = subscribe
    autoexpunge = 30d
    quota_storage_extra = $(( MP_QUOTA_MB / 10 ))M
  }
  mailbox Archive {
    special_use = \Archive
    auto = subscribe
  }
}

# ---- Dienste: IMAP/POP3 nur verschlüsselt (993/995), Filter nur für den Webmailer (127.0.0.1), LMTP + Anmeldung für Postfix
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}
service pop3-login {
  inet_listener pop3 {
    port = 0
  }
  inet_listener pop3s {
    port = 995
    ssl = yes
  }
}
service managesieve-login {
  inet_listener sieve {
    listen = 127.0.0.1
    port = $MP_SIEVE_PORT
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
  unix_listener auth-userdb {
    mode = 0600
    user = $MP_VMAIL_USER
  }
}
service auth-worker {
  user = $MP_DOVECOT_GROUP
}
protocol imap {
  mail_plugins {
    imap_quota = yes
  }
  mail_max_userip_connections = 20
}
protocol pop3 {
  mail_max_userip_connections = 5
}
protocol lmtp {
  mail_plugins {
    sieve = yes
  }
  postmaster_address = postmaster@$MAIL_DOMAIN
}
protocol sieve {
  managesieve_max_line_length = 65536
}

# ---- Filter (Spam → Junk vor den eigenen Regeln; kein Weiterleiten nach außen)
sieve_script personal {
  driver = file
  path = ~/sieve
  active_path = ~/.dovecot.sieve
}
sieve_script spam {
  type = before
  driver = file
  path = $MP_SIEVE_DIR/spam.sieve
}
sieve_max_redirects = 0
sieve_max_script_size = 1M
sieve_quota_script_count = 20
sieve_quota_storage_size = 1M
sieve_vacation_min_period = 1d
sieve_vacation_send_from_recipient = yes
EOF
}
mp_dovecot_conf() {   # mp_dovecot_conf [VERSION] – dovecot.conf passend zur installierten Version (2.3 oder 2.4)
    case "${1:-$(mp_dovecot_major)}" in 2.4) mp_dovecot_conf24 ;; *) mp_dovecot_conf23 ;; esac
}
mp_dovecot_conf23() {   # vollständige dovecot.conf (Dovecot 2.3) – enthält keine Geheimnisse
    mp_load
    local listen="*"; [ "$MAIL_IPV6" = 1 ] && listen="*, ::"
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – nicht von Hand ändern, wird bei install/update neu geschrieben.
# Vollständige Konfiguration: conf.d/ des Pakets wird NICHT eingebunden (keine System-Konten, kein PAM). Original: dovecot.conf.gn-orig
protocols = imap pop3 lmtp sieve
listen = $listen
login_greeting = $MAIL_HOST bereit.

# ---- Anmeldung: nur mit TLS, nur App-Passwörter der Webseite (Helfer fragt mailauth.php), keine Passwörter im Protokoll
ssl = required
ssl_cert = <$MAIL_CERT_DIR/fullchain.pem
ssl_key = <$MAIL_CERT_DIR/privkey.pem
ssl_min_protocol = TLSv1.2
disable_plaintext_auth = yes
auth_mechanisms = plain login
auth_username_format = %Lu
auth_failure_delay = 2 secs
auth_verbose = yes
auth_verbose_passwords = no
auth_cache_size = 0
passdb {
  driver = checkpassword
  args = $MP_HELPER
}
userdb {
  driver = passwd-file
  args = username_format=%u $MP_DOVECOT_USERS
  default_fields = uid=$MP_VMAIL_USER gid=$MP_VMAIL_USER home=$MP_VMAIL_DIR/%n
}

# ---- Postfächer: Maildir je Konto (u<ID>), nur der Benutzer $MP_VMAIL_USER
mail_location = maildir:~/Maildir
mail_privileged_group =
first_valid_uid = $(id -u "$MP_VMAIL_USER" 2>/dev/null || echo 5000)
last_valid_uid = $(id -u "$MP_VMAIL_USER" 2>/dev/null || echo 5000)
recipient_delimiter = +
mail_plugins = \$mail_plugins quota
namespace inbox {
  inbox = yes
  separator = /
  mailbox Drafts {
    special_use = \\Drafts
    auto = subscribe
  }
  mailbox Sent {
    special_use = \\Sent
    auto = subscribe
  }
  mailbox Junk {
    special_use = \\Junk
    auto = subscribe
    autoexpunge = 30d
  }
  mailbox Trash {
    special_use = \\Trash
    auto = subscribe
    autoexpunge = 30d
  }
  mailbox Archive {
    special_use = \\Archive
    auto = subscribe
  }
}

# ---- Dienste: IMAP/POP3 nur verschlüsselt (993/995), Filter nur für den Webmailer (127.0.0.1), LMTP + Anmeldung für Postfix
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}
service pop3-login {
  inet_listener pop3 {
    port = 0
  }
  inet_listener pop3s {
    port = 995
    ssl = yes
  }
}
service managesieve-login {
  inet_listener sieve {
    address = 127.0.0.1
    port = $MP_SIEVE_PORT
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
  unix_listener auth-userdb {
    mode = 0600
    user = $MP_VMAIL_USER
  }
}
protocol imap {
  mail_plugins = \$mail_plugins imap_quota
  mail_max_userip_connections = 20
}
protocol pop3 {
  pop3_uidl_format = %08Xu%08Xv
  mail_max_userip_connections = 5
}
protocol lmtp {
  mail_plugins = \$mail_plugins sieve
  postmaster_address = postmaster@$MAIL_DOMAIN
}
protocol sieve {
  managesieve_max_line_length = 65536
}

# ---- Speichergrenze, Filter (Spam → Junk vor den eigenen Regeln; kein Weiterleiten nach außen)
plugin {
  quota = count:User quota
  quota_vsizes = yes
  quota_rule = *:storage=${MP_QUOTA_MB}M
  quota_rule2 = Trash:storage=+10%%
  quota_grace = 10%%
  sieve = file:~/sieve;active=~/.dovecot.sieve
  sieve_before = $MP_SIEVE_DIR/spam.sieve
  sieve_max_redirects = 0
  sieve_max_script_size = 1M
  sieve_quota_max_scripts = 20
  sieve_vacation_min_period = 1d
  sieve_vacation_send_from_recipient = yes
}
EOF
}
mp_master_block() {   # Submission 587 (STARTTLS) + 465 (TLS) mit Anmeldung über Dovecot; Policy-Dienst (Tagesgrenze der Webseite)
    local php o; php=$(command -v php 2>/dev/null || echo /usr/bin/php)
    o=$(cat <<EOF
  -o smtpd_tls_auth_only=yes
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_sasl_type=dovecot
  -o smtpd_sasl_path=private/auth
  -o smtpd_sasl_security_options=noanonymous
  -o smtpd_sasl_authenticated_header=yes
  -o smtpd_sender_login_maps=texthash:$MP_SENDER_MAP
  -o smtpd_client_restrictions=permit_sasl_authenticated,reject
  -o smtpd_helo_restrictions=
  -o smtpd_sender_restrictions=reject_non_fqdn_sender,reject_sender_login_mismatch
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o { smtpd_recipient_restrictions = reject_non_fqdn_recipient, check_policy_service unix:private/gnpolicy, permit_sasl_authenticated, reject }
  -o smtpd_reject_unlisted_recipient=no
  -o smtpd_recipient_limit=10
  -o smtpd_client_connection_count_limit=10
  -o milter_macro_daemon_name=ORIGINATING
EOF
)
    cat <<EOF
# >>> ghostnode-mailprog (erzeugt von ghostnode-root.sh – Mail-Programme: Senden nur angemeldet, nur mit TLS, nur eigene Absender)
587       inet  n       -       y       -       -       smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
$o
465       inet  n       -       y       -       -       smtpd
  -o syslog_name=postfix/submissions
  -o smtpd_tls_wrappermode=yes
$o
gnpolicy  unix  -       n       n       -       0       spawn
  user=$APP_USER argv=$php $WEB_DIR/tools/mail-policy.php
# <<< ghostnode-mailprog
EOF
}
mp_master_cf_merge() {   # mp_master_cf_merge DATEI AN(0|1) → master.cf: an = eigener Block (vorhandene submission/smtps-Zeilen auskommentiert), aus = Originale zurück
    awk -v on="${2:-0}" '
        /^# >>> ghostnode-mailprog/ { skip = 1; next }
        /^# <<< ghostnode-mailprog/ { skip = 0; next }
        skip { next }
        { line = $0; if (substr(line, 1, 14) == "#gn-mailprog# ") line = substr(line, 15) }
        on == 1 && line ~ /^(submission|submissions|smtps|587|465)[ \t]+inet[ \t]/ { print "#gn-mailprog# " line; cont = 1; next }
        on == 1 && cont && line ~ /^[ \t]+[^ \t]/ { print "#gn-mailprog# " line; next }
        { cont = 0; print line }' "$1"
    if [ "${2:-0}" = 1 ]; then mp_master_block; fi
}
mp_main_cf_extra() {   # Zusatz für main.cf (aus mail_main_cf): Kopie nach Dovecot, Laufzeit des Policy-Dienstes – keine SASL-Zeile (Port 25 bleibt ohne Anmeldung)
    mp_on || return 0
    cat <<EOF

# ---- Mail-Programme (ghostnode mail programme): jede Mail zusätzlich per LMTP nach Dovecot (IMAP/POP3)
virtual_alias_maps = texthash:$MP_ALIAS_MAP
gnpolicy_time_limit = 3600s
lmtp_destination_recipient_limit = 1
EOF
}
mp_transport_line() { if mp_on; then printf '%s lmtp:unix:private/dovecot-lmtp\n' "$MP_LMTP_DOMAIN"; fi; }

mp_sync() {   # Listen aus der Webseite → Zustell-Karte, Absender-Karte, Postfach-Liste; nur bei Änderung neu laden. Fehler → die alten bleiben.
    mp_on || return 0
    local out tmp alias senders users ch=0 a ids kind id t f new mains
    out=$(mp_site export 2>/dev/null) || { warn "Mail-Programme: Listen der Webseite nicht gelesen – die alten bleiben."; return 1; }
    out=$(printf '%s\n' "$out" | grep -E '^[a-z0-9._-]{1,64}@[a-z0-9.-]{4,200} [1-9][0-9]{0,9}(,[1-9][0-9]{0,9})* [mpr]$' || true)
    [ -n "$out" ] || { warn "Mail-Programme: Listen der Webseite leer – die alten bleiben."; return 1; }
    alias="# erzeugt von ghostnode-root.sh (ghostnode mail sync) – Kopie jeder Mail nach Dovecot, nicht von Hand ändern"
    senders="# erzeugt von ghostnode-root.sh (ghostnode mail sync) – erlaubte Absender je Anmeldung, nicht von Hand ändern"
    users=""; mains=$(awk '$3 == "m" && $2 !~ /,/ && !s[$2]++ { print $2, $1 }' <<<"$out")   # Konto-ID → Hauptadresse (für die Abwesenheitsnotiz)
    while read -r a ids kind; do
        t=""
        for id in ${ids//,/ }; do
            t+=", u$id@$MP_LMTP_DOMAIN"
            f=$(awk -v id="$id" '$1 == id { print $2; exit }' <<<"$mains")
            users+="u$id@$MP_LMTP_DOMAIN:::::::${f:+userdb_sieve_user_email=$f}"$'\n'   # passwd-file: 7 Doppelpunkte, dann Zusatzfelder
        done
        alias+=$'\n'"$a $a$t"
        if [ "$kind" != r ] && [[ "$ids" != *,* ]]; then senders+=$'\n'"$a u$ids@$MP_LMTP_DOMAIN"; fi
    done <<<"$out"
    users=$(printf '%s' "$users" | sort -u)
    for f in "$MP_ALIAS_MAP" "$MP_SENDER_MAP" "$MP_DOVECOT_USERS"; do
        case "$f" in "$MP_ALIAS_MAP") new=$alias ;; "$MP_SENDER_MAP") new=$senders ;; *) new=$users ;; esac
        if [ -f "$f" ] && [ "$(cat "$f")" = "$new" ]; then continue; fi
        install -d -m 0755 "$(dirname "$f")"
        tmp=$(mktemp "$f.XXXXXX"); printf '%s\n' "$new" > "$tmp"
        if [ "$f" = "$MP_DOVECOT_USERS" ]; then chown root:"$MP_DOVECOT_GROUP" "$tmp" 2>/dev/null || true; chmod 640 "$tmp"; else chmod 644 "$tmp"; ch=1; fi
        mv -f "$tmp" "$f"
    done
    if [ "$ch" = 1 ] && is_active postfix; then postfix reload >/dev/null 2>&1 || true; fi
    return 0
}
mp_ufw() {   # mp_ufw AN(0|1) – Ports der Mail-Programme (nur, solange sie an sind)
    command -v ufw >/dev/null 2>&1 || return 0
    local p
    for p in "${MP_PORTS[@]}"; do
        if [ "${1:-0}" = 1 ]; then ufw allow "$p/tcp" comment 'Mail-Programme' >/dev/null 2>&1 || warn "ufw-Regel für Port $p nicht gesetzt."
        else ufw delete allow "$p/tcp" >/dev/null 2>&1 || true; fi
    done
}
mp_f2b_text() { printf '# erzeugt von ghostnode-root.sh (ghostnode mail programme) – wiederholte falsche Anmeldungen an IMAP/POP3 sperren (SMTP: Jail „postfix“, aggressiv)\n[ghostnode-dovecot]\nenabled = true\nfilter = ghostnode-dovecot\nbackend = systemd\nport = 993,995\nmaxretry = 5\nfindtime = 10m\nbantime = 1h\n'; }
mp_f2b_filter_text() {   # Fehlanmeldungen von Dovecot 2.3 („Disconnected/Aborted login … (auth failed …)“) und 2.4 („Login aborted … (auth_failed)“).
    # Am Zeilenanfang verankert (nur Zeilen der Anmelde-Prozesse): Text aus Mails oder Benutzernamen kann keine fremde IP sperren lassen.
    cat <<'EOF'
# erzeugt von ghostnode-root.sh (ghostnode mail programme) – eigener Filter für Dovecot 2.3 und 2.4
[Definition]
failregex = ^\s*(?:\S+\s+dovecot(?:\[\d+\])?:\s+)?(?:imap|pop3|managesieve)-login: (?:Info: )?(?:Login aborted|Aborted login|Disconnected)[^(]*\(auth failed, \d+ attempts[^)]*\)(?: \(auth_failed\))?: user=<[^>]*>, (?:method=[A-Za-z0-9_-]+, )?rip=<HOST>, lip=\S+
ignoreregex =
journalmatch = _SYSTEMD_UNIT=dovecot.service
EOF
}
mp_backup_hook_text() {   # eingebunden von ghostnode-backup ($W = Arbeitsordner): Postfächer (Maildir) + Roundcube-Datenbank
    cat <<EOF
# erzeugt von ghostnode-root.sh – Teil von ghostnode-backup (\$W = Arbeitsordner). Wiederherstellen: server/ROOTSERVER.md → Mail-Programme.
if [ -d $MP_VMAIL_DIR ]; then
    tar -czf "\$W/mail-postfaecher.tar.gz" -C "$(dirname "$MP_VMAIL_DIR")" "$(basename "$MP_VMAIL_DIR")" || { echo "Backup der Postfächer ($MP_VMAIL_DIR) fehlgeschlagen" >&2; MAILPROG_BACKUP_FEHLER=1; }
fi
if [ -d $RCW_STATE/db ]; then
    tar -czf "\$W/webmail-datenbank.tar.gz" -C $RCW_STATE db || { echo "Backup der Webmail-Datenbank fehlgeschlagen" >&2; MAILPROG_BACKUP_FEHLER=1; }
fi
EOF
}
mp_auto_hosts() { echo "autoconfig.$MAIL_DOMAIN autodiscover.$MAIL_DOMAIN"; }
mp_auto_site() {   # mp_auto_site AN(0|1) – nginx-Block: autoconfig./autodiscover.<domain> → nur die zwei festen Pfade von mailconfig.php
    command -v nginx >/dev/null 2>&1 || return 0
    local f=$MP_AUTO_SITE en; en=/etc/nginx/sites-enabled/$(basename "$f")
    if [ "${1:-0}" != 1 ]; then
        if [ -e "$f" ] || [ -e "$en" ]; then rm -f "$f" "$en"; nginx -t >/dev/null 2>&1 && { svc reload nginx 2>/dev/null || true; }; fi
        return 0
    fi
    local cert=$MAIL_CERT_DIR v6="" tls="" h names="" bak=""
    [ -s /proc/net/if_inet6 ] && v6=1
    for h in $(mp_auto_hosts); do   # HTTPS nur für Namen, die im Zertifikat stehen
        if [ -s "$cert/fullchain.pem" ] && openssl x509 -in "$cert/fullchain.pem" -noout -text 2>/dev/null | grep "DNS:$h\b" >/dev/null; then names+="${names:+ }$h"; fi
    done
    [ -n "$names" ] && tls=1
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    loc() {   # beide Pfade unverändert an den internen Apache – dort leitet die .htaccess der Webseite auf mailconfig.php (kein proxy_pass mit Pfad in einer Muster-Location)
        local px="proxy_pass http://127.0.0.1:$BACKEND_PORT; proxy_set_header Host $DOMAIN; proxy_set_header X-Forwarded-For \$remote_addr; proxy_set_header X-Forwarded-Proto \$scheme; proxy_set_header X-GN-Front \"\";"   # 🛡 Kopf vom Browser leeren (Nachweis „über nginx“ nur im Weg zur Webseite)
        echo "    location = /mail/config-v1.1.xml { $px }"
        echo "    location ~* ^/autodiscover/autodiscover\\.xml\$ { $px client_max_body_size 16k; }"
        echo "    location / { return 404; }"
    }
    {
        echo "# erzeugt von ghostnode-root.sh – automatische Einrichtung der Mail-Programme (Thunderbird: autoconfig, Outlook: autodiscover); nicht von Hand ändern"
        echo "server {"
        echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
        echo "    server_name $(mp_auto_hosts);"
        echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
        loc
        echo "}"
        if [ -n "$tls" ]; then
            echo "server {"
            echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
            echo "    server_name $names;"
            echo "    ssl_certificate $cert/fullchain.pem;"; echo "    ssl_certificate_key $cert/privkey.pem;"
            echo "    ssl_protocols TLSv1.2 TLSv1.3;"
            loc
            echo "}"
        fi
    } > "$f"
    unset -f loc
    ln -sf "$f" "$en"
    if ! nginx -t >/dev/null 2>&1; then
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$en" "$f"; fi
        warn "nginx-Block für autoconfig/autodiscover fehlerhaft – zurückgenommen (die Einrichtung über https://$DOMAIN/.well-known/autoconfig/… geht trotzdem)."; return 0
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || true
}
mp_prepare() {   # aus setup_postbox (nur wenn an): Pakete, Benutzer, Helfer, Dovecot-Konfiguration, Listen – bevor main.cf/master.cf sie nennen
    mp_load
    mail_tls_ok || { warn "Mail-Programme: kein Zertifikat für $MAIL_HOST ($MAIL_CERT_DIR) – zuerst: ghostnode certs"; return 1; }
    [ -f "$WEB_DIR/tools/mailprog.php" ] && [ -f "$WEB_DIR/mailauth.php" ] || { warn "Mail-Programme: tools/mailprog.php fehlt – zuerst die Webseite aktualisieren."; return 1; }
    local p need=()
    for p in dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve dovecot-managesieved; do dpkg -s "$p" >/dev/null 2>&1 || need+=("$p"); done
    if [ ${#need[@]} -gt 0 ]; then
        # Dovecot soll NICHT mit der Paket-Vorgabe (PAM, System-Konten, Port 143) anlaufen: Start während der Installation unterbinden
        # (policy-rc.d, Debian-Verfahren) – gestartet wird erst mit der eigenen Konfiguration (mp_apply_host).
        local prc=$MP_POLICY_RC made=0 irc=0
        if [ ! -e "$prc" ]; then printf '#!/bin/sh\n# vorübergehend von ghostnode-root.sh (Installation von Dovecot)\nexit 101\n' > "$prc" && chmod 755 "$prc" && made=1; fi
        apt-get install -y -qq "${need[@]}" >/dev/null || irc=1
        if [ "$made" = 1 ]; then rm -f "$prc"; fi
        [ "$irc" = 0 ] || { warn "Dovecot ließ sich nicht installieren (${need[*]})."; return 1; }
        MP_DOVECOT_CHANGED=1
        ok "Dovecot installiert (Debian-Pakete, MIT/LGPL-2.1): ${need[*]}"
    fi
    local v; v=$(mp_dovecot_major)
    case "$v" in
        2.3) ;;
        2.4)   # 2.4 kennt „checkpassword“ nicht mehr → Lua-Anbindung (eigenes Paket)
            if ! dpkg -s dovecot-auth-lua >/dev/null 2>&1; then
                apt-get install -y -qq dovecot-auth-lua >/dev/null || { warn "Paket dovecot-auth-lua ließ sich nicht installieren (Ubuntu: Paketquelle „universe“ nötig) – ohne es können sich Mail-Programme unter Dovecot 2.4 nicht anmelden. Mail-Programme bleiben aus."; return 1; }
                MP_DOVECOT_CHANGED=1; ok "dovecot-auth-lua installiert (Anmeldung der Mail-Programme unter Dovecot 2.4)"
            fi ;;
        *) warn "Dovecot ${v:-?} wird nicht unterstützt (nur 2.3 und 2.4). Mail-Programme bleiben aus."; return 1 ;;
    esac
    id -u "$MP_VMAIL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$MP_VMAIL_DIR" --no-create-home --shell /usr/sbin/nologin --user-group "$MP_VMAIL_USER" \
        || { warn "Benutzer $MP_VMAIL_USER ließ sich nicht anlegen."; return 1; }
    install -d -m 0700 -o "$MP_VMAIL_USER" -g "$MP_VMAIL_USER" "$MP_VMAIL_DIR"
    mp_secret || return 1
    install -d -m 0755 "$MP_LIB"
    if [ "$v" = 2.4 ]; then   # Lua-Datei wird beim Start von Dovecot geladen → bei Änderung neu starten
        if [ ! -f "$MP_HELPER_LUA" ] || [ "$(cat "$MP_HELPER_LUA")" != "$(mp_helper_lua)" ]; then
            mp_helper_lua > "$MP_HELPER_LUA.tmp" && chmod 644 "$MP_HELPER_LUA.tmp" && mv -f "$MP_HELPER_LUA.tmp" "$MP_HELPER_LUA"; MP_DOVECOT_CHANGED=1
        fi
        rm -f "$MP_HELPER" "$MP_LIB/gn-mail-auth.php"   # Helfer der 2.3-Fassung (nach einem Upgrade der Distribution)
    else
        mp_helper_php > "$MP_LIB/gn-mail-auth.php.tmp" && chmod 644 "$MP_LIB/gn-mail-auth.php.tmp" && mv -f "$MP_LIB/gn-mail-auth.php.tmp" "$MP_LIB/gn-mail-auth.php"
        mp_helper_sh > "$MP_HELPER.tmp" && chmod 755 "$MP_HELPER.tmp" && mv -f "$MP_HELPER.tmp" "$MP_HELPER"
        rm -f "$MP_HELPER_LUA"
    fi
    [ -f "$MP_DOVECOT_USERS" ] || { : > "$MP_DOVECOT_USERS"; chown root:"$MP_DOVECOT_GROUP" "$MP_DOVECOT_USERS" 2>/dev/null || true; chmod 640 "$MP_DOVECOT_USERS"; }
    mp_sync || [ -s "$MP_ALIAS_MAP" ] || return 1   # ohne Listen lieber gar nicht einschalten
    [ -f "$MP_SENDER_MAP" ] || : > "$MP_SENDER_MAP"
    local c=$MP_DOVECOT_DIR/dovecot.conf new before=""
    if [ -f "$c" ] && ! grep -q '^# erzeugt von ghostnode-root.sh' "$c" && [ ! -f "$c.gn-orig" ]; then cp -p "$c" "$c.gn-orig"; fi
    [ -f "$c" ] && before=$(cat "$c")
    new=$(mp_dovecot_conf "$v")
    if [ "$before" != "$new" ]; then
        printf '%s\n' "$new" > "$c.gn"; chmod 644 "$c.gn"
        if ! doveconf -c "$c.gn" -n >/dev/null 2>&1; then
            rm -f "$c.gn"; warn "Dovecot-Konfiguration ungültig – alter Stand bleibt (Details: doveconf -n)."; return 1
        fi
        mv -f "$c.gn" "$c"; MP_DOVECOT_CHANGED=1
    fi
    # Spam-Filter erst jetzt übersetzen (sievec liest die eben geschriebene dovecot.conf); root übersetzt, vmail liest nur
    install -d -m 0755 "$MP_SIEVE_DIR"
    if [ ! -f "$MP_SIEVE_DIR/spam.sieve" ] || [ "$(cat "$MP_SIEVE_DIR/spam.sieve")" != "$(mp_sieve_text)" ] || [ ! -f "$MP_SIEVE_DIR/spam.svbin" ]; then
        mp_sieve_text > "$MP_SIEVE_DIR/spam.sieve"; chmod 644 "$MP_SIEVE_DIR/spam.sieve"
        sievec "$MP_SIEVE_DIR/spam.sieve" >/dev/null 2>&1 || warn "Spam-Filter (Sieve) nicht übersetzt – Spam landet vorerst im Posteingang der Mail-Programme (sievec $MP_SIEVE_DIR/spam.sieve)."
    fi
    return 0
}
mp_apply_host() {   # mp_apply_host AN(0|1) – nach dem Postfix-Neustart: Dovecot, Firewall, fail2ban, Backup, Autoconfig, Webseite (idempotent)
    if [ "${1:-0}" = 1 ]; then
        svc enable dovecot
        if [ "${MP_DOVECOT_CHANGED:-0}" = 1 ]; then svc restart dovecot; MP_DOVECOT_CHANGED=0; fi
        mp_ufw 1
        if [ -d "$(dirname "$MP_F2B")" ] && [ -d "$(dirname "$MP_F2B_FILTER")" ] && { [ ! -f "$MP_F2B" ] || [ "$(cat "$MP_F2B")" != "$(mp_f2b_text)" ] || [ ! -f "$MP_F2B_FILTER" ] || [ "$(cat "$MP_F2B_FILTER")" != "$(mp_f2b_filter_text)" ]; }; then
            mp_f2b_filter_text > "$MP_F2B_FILTER"; mp_f2b_text > "$MP_F2B"; svc restart fail2ban >/dev/null 2>&1 || true
        fi
        install -d -m 0750 "$(dirname "$MP_BACKUP_HOOK")"; mp_backup_hook_text > "$MP_BACKUP_HOOK"; chmod 640 "$MP_BACKUP_HOOK"
        mp_auto_site 1
        mp_site set --programme=1 >/dev/null 2>&1 || warn "Mail-Programme nicht in der Webseite eingeschaltet (Einstellung mailprog_on)."
    else
        [ -f "$MP_CONF" ] || return 0   # nie eingerichtet → nichts anfassen
        mp_site set --programme=0 --webmail= >/dev/null 2>&1 || true
        mp_ufw 0
        if [ -f "$MP_F2B" ]; then rm -f "$MP_F2B" "$MP_F2B_FILTER"; svc restart fail2ban >/dev/null 2>&1 || true; fi
        mp_auto_site 0
        if dpkg -s dovecot-core >/dev/null 2>&1; then svc stop dovecot >/dev/null 2>&1 || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable dovecot >/dev/null 2>&1 || true; fi
    fi
    return 0
}
mp_port_open() { ss -ltnH "sport = :$1" 2>/dev/null | grep . >/dev/null; }
mp_status() {
    mp_load
    echo "  Mail-Programme: $(mp_on && echo an || echo aus) – Server $MAIL_HOST, Anmeldung: volle Adresse + App-Passwort aus dem Postfach der Webseite"
    echo "  Dovecot:        $(is_active dovecot && echo läuft || echo 'läuft nicht') ($(mp_dovecot_major || true)) · Speicher je Postfach: ${MP_QUOTA_MB} MB · Postfächer: $(grep -c . "$MP_DOVECOT_USERS" 2>/dev/null || echo 0)"
    local p; for p in "${MP_PORTS[@]}"; do printf '  Port %-5s      %s\n' "$p" "$(mp_port_open "$p" && echo offen || echo zu)"; done
    echo "  Zertifikat:     $(mail_tls_ok && echo "$MAIL_CERT_DIR" || echo 'fehlt (ghostnode certs)')"
    echo "  Webmail:        $(rcw_on && echo "an – https://$MAIL_HOST/ (Roundcube ${RCW_INSTALLED:-?})" || echo 'aus – einschalten: ghostnode mail webmail an')"
    [ -f "$WEB_DIR/tools/mailprog.php" ] && mp_site status 2>/dev/null | sed 's/^/  Webseite:       /' || true
}
mp_check() {   # nur Dienste, Ports und Zertifikat – nie eine Anmeldung mit echten Konten
    mp_on || return 0
    mp_load
    local p rc=0 end
    is_active dovecot && ok "Dovecot läuft" || { warn "Dovecot läuft nicht – journalctl -u dovecot -n 30"; rc=1; }
    for p in "${MP_PORTS[@]}"; do if mp_port_open "$p"; then ok "Port $p offen"; else warn "Port $p lauscht nicht"; rc=1; fi; done
    if mail_tls_ok && openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -text 2>/dev/null | grep "DNS:$MAIL_HOST\b" >/dev/null; then
        end=$(openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -enddate 2>/dev/null | cut -d= -f2)
        if openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -checkend 604800 >/dev/null 2>&1; then ok "Zertifikat für $MAIL_HOST gültig bis $end"; else warn "Zertifikat für $MAIL_HOST läuft in weniger als 7 Tagen ab ($end) – ghostnode certs"; rc=1; fi
    else warn "Zertifikat enthält $MAIL_HOST nicht – ghostnode certs"; rc=1; fi
    [ -S /var/spool/postfix/private/auth ] && [ -S /var/spool/postfix/private/dovecot-lmtp ] && ok "Postfix ↔ Dovecot (Anmeldung, Zustellung) verbunden" || { warn "Sockets für Postfix fehlen (private/auth, private/dovecot-lmtp)"; rc=1; }
    if rcw_on; then
        [ -S "$RCW_SOCK" ] && ok "Webmail: PHP-Pool läuft" || { warn "Webmail: PHP-Pool „roundcube“ läuft nicht"; rc=1; }
        [ "${RCW_INSTALLED:-}" = "$RC_VERSION" ] && ok "Webmail: Roundcube $RC_VERSION" || warn "Webmail: Roundcube ${RCW_INSTALLED:-?} – feste Version ist $RC_VERSION (ghostnode mail webmail update)"
    fi
    echo "  Anmeldung wird hier nicht getestet (keine echten Konten) – im Postfach ein App-Passwort erstellen und mit einem Mail-Programm prüfen."
    return $rc
}
mp_on_cmd() {   # ghostnode mail programme an
    mp_load
    [ "$MAIL_ON" = 1 ] || die "Zuerst den Mailserver einschalten: ghostnode mail an"
    ( mail_cert ) || true
    mail_tls_ok || die "Kein Zertifikat für $MAIL_HOST – Mail-Programme gibt es nur mit TLS. Zuerst: ghostnode certs"
    step "Mail-Programme – IMAP 993, POP3 995, SMTP 587/465 auf $MAIL_HOST"
    MP_ON=1; mp_save
    if ! ( setup_postbox ); then
        MP_ON=0; mp_save; ( setup_postbox ) || true; mp_apply_host 0
        die "Mail-Programme nicht eingeschaltet – der Mailserver läuft wie vorher (Details oben)."
    fi
    # autoconfig./autodiscover.<domain> ins Zertifikat aufnehmen – nur, wenn ein Name hierher zeigt und noch fehlt (sonst bleibt alles, wie es ist)
    local h ext=0
    for h in $(mp_auto_hosts); do
        if declare -F dns_ok >/dev/null && dns_ok "$h" && ! openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -text 2>/dev/null | grep "DNS:$h\b" >/dev/null; then ext=1; fi
    done
    if [ "$ext" = 1 ] && declare -F setup_tls >/dev/null && [ "${NO_TLS:-0}" != 1 ]; then ( setup_tls ) || warn "Zertifikat nicht um autoconfig/autodiscover erweitert – später: ghostnode certs"; fi
    ok "Mail-Programme an – Server $MAIL_HOST: IMAP 993 (SSL/TLS), POP3 995 (SSL/TLS), SMTP 465 (SSL/TLS) / 587 (STARTTLS)."
    echo "  Anmeldung: volle Adresse + App-Passwort (Webseite → 📬 Postfach → 📱 Mail-Programm). DNS für die automatische Einrichtung: ghostnode mail dns"
}
mp_off_cmd() {   # ghostnode mail programme aus – Postfächer (Maildir) bleiben liegen, nichts wird gelöscht
    mp_load
    if rcw_on; then rcw_off; fi
    MP_ON=0; mp_save
    if pf_enabled; then ( setup_postbox ) || warn "Postfix nicht neu eingerichtet – ghostnode postfach status"; fi
    mp_apply_host 0
    ok "Mail-Programme aus – Ports 993/995/587/465 zu, Dovecot gestoppt. Mails in $MP_VMAIL_DIR und im Postfach der Webseite bleiben. Wieder an: ghostnode mail programme an"
}
mp_dns() {   # zusätzliche (freiwillige) DNS-Einträge für die automatische Einrichtung
    mp_on || return 0
    local ip; ip=$(public_ip)
    echo "  Für die automatische Einrichtung der Mail-Programme (freiwillig – ohne sie trägt man Server und Ports von Hand ein):"
    printf '    %-34s %-5s %s\n' "autoconfig.$MAIL_DOMAIN." A "${ip:-<öffentliche IPv4>}   (Thunderbird; danach: ghostnode certs)"
    printf '    %-34s %-5s %s\n' "autodiscover.$MAIL_DOMAIN." A "${ip:-<öffentliche IPv4>}   (Outlook; danach: ghostnode certs)"
    printf '    %-34s %-5s %s\n' "_imaps._tcp.$MAIL_DOMAIN." SRV "0 1 993 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_pop3s._tcp.$MAIL_DOMAIN." SRV "10 1 995 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_submissions._tcp.$MAIL_DOMAIN." SRV "0 1 465 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_submission._tcp.$MAIL_DOMAIN." SRV "10 1 587 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "_autodiscover._tcp.$MAIL_DOMAIN." SRV "0 1 443 autodiscover.$MAIL_DOMAIN."
    return 0
}

# ---------------------------------------------------------------- Webmailer (Roundcube) – feste Version, Prüfsumme + Signatur stehen oben im Script (RC_*)
rcw_fetch() {   # rcw_fetch ZIEL – Release-Archiv „complete“ von GitHub laden, SHA-256 (fest) + GPG-Signatur (fester Fingerabdruck) prüfen, entpacken
    local dst=$1 w f sum gh st
    w=$(mktemp -d /var/tmp/ghostnode-rc.XXXXXX)
    f="roundcubemail-$RC_VERSION-complete.tar.gz"
    curl -fsSL --proto '=https' --tlsv1.2 -m 300 -o "$w/$f" "$RC_URL/$RC_VERSION/$f" \
        && curl -fsSL --proto '=https' --tlsv1.2 -m 60 -o "$w/$f.asc" "$RC_URL/$RC_VERSION/$f.asc" \
        || { rm -rf "$w"; warn "Roundcube $RC_VERSION: Download von GitHub fehlgeschlagen (Netz/Firewall?) – nichts geändert."; return 1; }
    sum=$(sha256sum "$w/$f" | awk '{print $1}')
    if [ "$sum" != "$RC_SHA256" ]; then rm -rf "$w"; fail "Roundcube $RC_VERSION: Prüfsumme passt NICHT zur im Script festgelegten – abgebrochen."; return 1; fi
    ok "Prüfsumme SHA-256 stimmt ($sum)"
    command -v gpg >/dev/null || apt-get install -y -qq gnupg >/dev/null 2>&1 || true
    command -v gpg >/dev/null || { rm -rf "$w"; fail "Roundcube $RC_VERSION: gpg fehlt – abgebrochen (keine Installation ohne Signaturprüfung)."; return 1; }
    curl -fsSL --proto '=https' -m 60 -o "$w/rc.asc" "$RC_KEY_URL" || curl -fsSL --proto '=https' -m 60 -o "$w/rc.asc" "$RC_KEY_URL2" \
        || { rm -rf "$w"; fail "Roundcube $RC_VERSION: Release-Schlüssel nicht abrufbar – abgebrochen (keine Installation ohne Prüfung)."; return 1; }
    gh=$(mktemp -d "$w/gnupg.XXXX"); chmod 700 "$gh"
    GNUPGHOME=$gh gpg -q --batch --import "$w/rc.asc" >/dev/null 2>&1 || true
    st=$(GNUPGHOME=$gh gpg --batch --status-fd 1 --verify "$w/$f.asc" "$w/$f" 2>/dev/null || true)
    if grep -qE '^\[GNUPG:\] (BADSIG|ERRSIG|EXPKEYSIG|REVKEYSIG)' <<<"$st" \
       || ! awk -v fpr="$RC_GPG_FPR" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==fpr || $NF==fpr) {f=1} END {exit !f}' <<<"$st"; then
        rm -rf "$w"; fail "Roundcube $RC_VERSION: Signatur ungültig oder nicht vom festgelegten Release-Schlüssel ($RC_GPG_FPR) – abgebrochen."; return 1
    fi
    ok "Signatur gültig (Roundcube-Release-Schlüssel $RC_GPG_FPR)"
    # entpacken: nur der eine Ordner, keine absoluten Pfade/„..“; Code gehört root (der Webmail-Dienst kann ihn nicht ändern)
    tar -tzf "$w/$f" > "$w/list" || { rm -rf "$w"; fail "Roundcube $RC_VERSION: Archiv unlesbar – abgebrochen."; return 1; }
    if grep -qvE "^roundcubemail-$RC_VERSION(/|$)" "$w/list" || grep -qE '(^|/)\.\.(/|$)' "$w/list"; then rm -rf "$w"; fail "Roundcube $RC_VERSION: Archiv enthält unerwartete Pfade – abgebrochen."; return 1; fi
    rm -rf "$dst.tmp"; mkdir -p "$dst.tmp"
    tar -xzf "$w/$f" -C "$dst.tmp" --strip-components=1 --no-same-owner --no-same-permissions || { rm -rf "$w" "$dst.tmp"; fail "Roundcube $RC_VERSION: Entpacken fehlgeschlagen."; return 1; }
    chown -R root:root "$dst.tmp"; find "$dst.tmp" -type d -exec chmod 755 {} +; find "$dst.tmp" -type f -exec chmod 644 {} +
    chmod 755 "$dst.tmp"/bin/*.sh 2>/dev/null || true
    rm -rf "$dst.tmp/installer" "$dst.tmp/public_html/installer.php" "$dst.tmp/temp" "$dst.tmp/logs"   # Einrichtungs-Assistent nie; temp/logs liegen außerhalb des Codes
    rm -rf "$dst"; mv "$dst.tmp" "$dst"; rm -rf "$w"
    ok "Roundcube $RC_VERSION entpackt"
}
rcw_env_get() { [ -f "$RCW_ENV" ] && sed -n "s/^$1='\(.*\)'$/\1/p" "$RCW_ENV" | head -1; return 0; }
rcw_env_write() {   # rcw_env_write DES CLIENT SECRET – nur in Dateien (Hauptkopie 0600 root, Arbeitskopie 0640 root:roundcube), nie auf dem Bildschirm
    install -d -m 0750 "$CONF_DIR"; install -d -m 0755 "$MP_RUN_DIR"
    ( umask 077; printf "RC_DES_KEY='%s'\nRC_OIDC_CLIENT='%s'\nRC_OIDC_SECRET='%s'\n" "$1" "$2" "$3" > "$RCW_ENV.tmp"; cat "$RCW_ENV.tmp" > "$RCW_ENV_RUN.tmp" )
    chmod 600 "$RCW_ENV.tmp"; mv -f "$RCW_ENV.tmp" "$RCW_ENV"
    chown root:"$RCW_USER" "$RCW_ENV_RUN.tmp" 2>/dev/null || true; chmod 640 "$RCW_ENV_RUN.tmp"; mv -f "$RCW_ENV_RUN.tmp" "$RCW_ENV_RUN"
}
rcw_oidc() {   # OIDC-App „🌐 GhostNode-Webmail“ auf der Webseite (Recht mail.webmail); Geheimnis nur in $RCW_ENV
    local des cid sec out rot=()
    des=$(rcw_env_get RC_DES_KEY); cid=$(rcw_env_get RC_OIDC_CLIENT); sec=$(rcw_env_get RC_OIDC_SECRET)
    [[ "$des" =~ ^[A-Za-z0-9]{24}$ ]] || des=$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)
    [ "${#des}" = 24 ] || { warn "Webmail: Schlüssel (des_key) ließ sich nicht erzeugen."; return 1; }
    [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || rot=(--rotate)   # Geheimnis fehlt hier → neu ausstellen lassen
    out=$(mp_site oidc ensure --url="https://$MAIL_HOST" "${rot[@]}" 2>/dev/null) || { warn "Webmail: OIDC-App auf der Webseite nicht angelegt (php tools/mailprog.php oidc ensure)."; return 1; }
    local ncid nsec
    ncid=$(sed -n 's/.*"client_id":"\(gnc_[0-9a-f]\{24\}\)".*/\1/p' <<<"$out"); nsec=$(sed -n 's/.*"secret":"\(gns_[0-9a-f]\{48\}\)".*/\1/p' <<<"$out")
    [ -n "$ncid" ] || { warn "Webmail: Antwort der Webseite unlesbar (client_id fehlt)."; return 1; }
    [ -n "$nsec" ] && sec=$nsec
    [[ "$sec" =~ ^gns_[0-9a-f]{48}$ ]] || { warn "Webmail: kein Geheimnis für die OIDC-App erhalten."; return 1; }
    cid=$ncid
    rcw_env_write "$des" "$cid" "$sec"
}
rcw_config() {   # rcw_config ORDNER → config/config.inc.php (enthält keine Geheimnisse: die liest Roundcube zur Laufzeit aus $RCW_ENV_RUN)
    local d=$1 pl
    pl=$(printf "'%s', " "${RCW_PLUGINS[@]}")
    cat > "$d/config/config.inc.php.tmp" <<EOF
<?php
// erzeugt von ghostnode-root.sh (ghostnode mail webmail) – nicht von Hand ändern, wird bei install/update neu geschrieben.
// Geheimnisse (des_key, OIDC-Geheimnis) stehen NICHT hier, sondern in $RCW_ENV_RUN (0640 root:$RCW_USER).
\$gn = [];
foreach ((array)@file('$RCW_ENV_RUN', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as \$l) if (preg_match("/^(RC_[A-Z_]+)='([A-Za-z0-9_]*)'\$/", \$l, \$m)) \$gn[\$m[1]] = \$m[2];
\$tls = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => '$MAIL_HOST', 'cafile' => '/etc/ssl/certs/ca-certificates.crt']];
\$config = [];
\$config['db_dsnw'] = 'sqlite:///$RCW_STATE/db/roundcube.sqlite?mode=0600';
\$config['des_key'] = \$gn['RC_DES_KEY'] ?? '';
\$config['product_name'] = 'GhostNode Webmail';
\$config['support_url'] = 'https://$DOMAIN/postfach.php';
\$config['temp_dir'] = '$RCW_STATE/temp';
\$config['log_driver'] = 'file';
\$config['log_dir'] = '$RCW_LOG';
\$config['enable_installer'] = false;
\$config['language'] = 'de_DE';
\$config['timezone'] = 'auto';
\$config['skin'] = 'elastic';
\$config['plugins'] = [${pl}'ghostnode_look'];
\$config['use_https'] = true;
\$config['session_lifetime'] = 60;
\$config['login_autocomplete'] = 0;
\$config['x_frame_options'] = 'sameorigin';
\$config['identities_level'] = 3;
\$config['max_message_size'] = '10M';
\$config['max_recipients'] = 10;
// Dovecot und Postfix auf diesem Server – immer mit TLS, Zertifikat wird gegen $MAIL_HOST geprüft
\$config['imap_host'] = 'ssl://127.0.0.1:993';
\$config['imap_conn_options'] = \$tls;
\$config['smtp_host'] = 'ssl://127.0.0.1:465';
\$config['smtp_conn_options'] = \$tls;
\$config['smtp_user'] = '%u';
\$config['smtp_pass'] = '%p';
\$config['managesieve_host'] = 'tls://127.0.0.1:$MP_SIEVE_PORT';
\$config['managesieve_conn_options'] = \$tls;
\$config['managesieve_vacation'] = 1;
\$config['drafts_mbox'] = 'Drafts';
\$config['sent_mbox'] = 'Sent';
\$config['junk_mbox'] = 'Junk';
\$config['trash_mbox'] = 'Trash';
\$config['archive_mbox'] = 'Archive';
\$config['create_default_folders'] = true;
// Anmeldung nur über „Mit GhostID anmelden“ (OIDC). Die Webseite liefert im userinfo die Mail-Adresse (gn_mail_address) und ein
// 12-h-Sitzungspasswort (gn_mail_pw) – damit meldet sich Roundcube ganz normal bei Dovecot an (kein XOAUTH2, kein Master-Passwort).
\$config['oauth_provider'] = 'generic';
\$config['oauth_provider_name'] = 'GhostID';
\$config['oauth_client_id'] = \$gn['RC_OIDC_CLIENT'] ?? '';
\$config['oauth_client_secret'] = \$gn['RC_OIDC_SECRET'] ?? '';
\$config['oauth_config_uri'] = 'https://$DOMAIN/.well-known/openid-configuration';
\$config['oauth_issuer'] = 'https://$DOMAIN';
\$config['oauth_scope'] = 'openid profile';
\$config['oauth_pkce'] = 'S256';
\$config['oauth_identity_fields'] = ['gn_mail_address'];
\$config['oauth_password_claim'] = 'gn_mail_pw';
\$config['oauth_user_create_map'] = ['user_name' => ['name'], 'user_email' => ['gn_mail_address'], 'language' => ['locale']];
\$config['oauth_login_redirect'] = true;
\$config['oauth_cache'] = 'db';
\$config['oauth_verify_peer'] = true;
EOF
    chown root:"$RCW_USER" "$d/config/config.inc.php.tmp" 2>/dev/null || true; chmod 640 "$d/config/config.inc.php.tmp"
    mv -f "$d/config/config.inc.php.tmp" "$d/config/config.inc.php"
}
rcw_look_src() { echo "${RCW_LOOK_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/themes/roundcube-ghostnode}"; }
rcw_look() {   # rcw_look ORDNER – eigenes Plugin „ghostnode_look“ (Zusatz-CSS über Elastic) einspielen
    local src d=$1/plugins/ghostnode_look; src=$(rcw_look_src)
    [ -f "$src/ghostnode_look.php" ] && [ -f "$src/ghostnode.css" ] && [ -f "$src/ghostnode.js" ] || { warn "Webmail: GhostNode-Look fehlt ($src) – Roundcube läuft mit dem Standard-Aussehen."; return 1; }
    rm -rf "$d"; install -d -m 0755 "$d"
    install -m 0644 -o root -g root "$src/ghostnode_look.php" "$src/ghostnode.css" "$src/ghostnode.js" "$d/"
}
rcw_php() {   # PHP der Webseite + eigener FPM-Pool „roundcube“ (eigener Benutzer, eigener Socket)
    local v; v=$(php_ver)
    dpkg --compare-versions "$v" ge 8.1 || { warn "Webmail: Roundcube $RC_VERSION braucht PHP ≥ 8.1 (hier: $v)."; return 1; }
    local p=php$v
    # shellcheck disable=SC2086
    install_quiet $p-fpm $p-sqlite3 $p-mbstring $p-xml $p-intl $p-curl $p-zip $p-gd curl tar gnupg || { warn "Webmail: PHP-Pakete ($p-fpm …) ließen sich nicht installieren."; return 1; }
    id -u "$RCW_USER" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir "$RCW_STATE" --shell /usr/sbin/nologin --user-group "$RCW_USER" || { warn "Benutzer $RCW_USER ließ sich nicht anlegen."; return 1; }
    install -d -m 0700 -o "$RCW_USER" -g "$RCW_USER" "$RCW_STATE" "$RCW_STATE/db" "$RCW_STATE/temp"
    install -d -m 0750 -o "$RCW_USER" -g adm "$RCW_LOG" 2>/dev/null || install -d -m 0750 -o "$RCW_USER" "$RCW_LOG"
    local pool=/etc/php/$v/fpm/pool.d/roundcube.conf new
    new=$(printf '%s\n' "; erzeugt von ghostnode-root.sh – Webmailer (Roundcube), eigener Benutzer und Socket" "[roundcube]" "user = $RCW_USER" "group = $RCW_USER" \
        "listen = $RCW_SOCK" "listen.owner = www-data" "listen.group = www-data" "listen.mode = 0660" \
        "pm = ondemand" "pm.max_children = 8" "pm.process_idle_timeout = 60s" "pm.max_requests = 500" \
        "php_admin_value[open_basedir] = $RCW_DIR:$RCW_STATE:$RCW_LOG:$RCW_ENV_RUN:/etc/ssl/certs:/usr/share/zoneinfo:/tmp" \
        "php_admin_value[upload_max_filesize] = 12M" "php_admin_value[post_max_size] = 14M" "php_admin_value[memory_limit] = 128M" \
        "php_admin_value[upload_tmp_dir] = $RCW_STATE/temp" "php_admin_value[session.save_path] = $RCW_STATE/temp" \
        "php_admin_value[date.timezone] = ${TZ_NAME:-Europe/Berlin}" "php_admin_flag[expose_php] = off" "php_admin_flag[display_errors] = off" "php_admin_value[session.cookie_secure] = 1")
    if [ ! -f "$pool" ] || [ "$(cat "$pool")" != "$new" ]; then printf '%s\n' "$new" > "$pool"; chmod 644 "$pool"
        if is_active "$p-fpm"; then svc reload "$p-fpm" 2>/dev/null || svc restart "$p-fpm"; fi
    fi
    svc enable "$p-fpm"
    RCW_PHP=$v
}
rcw_nginx_text() {   # rcw_nginx_text MIT_TLS(0|1) → eigener Block für mail.<domain>: nur public_html, nur index.php/static.php
    local v6=""; [ -s /proc/net/if_inet6 ] && v6=1
    echo "# erzeugt von ghostnode-root.sh – Webmailer (Roundcube) $MAIL_HOST (nicht von Hand ändern)"
    echo "server {"
    echo "    listen 80;"; [ -n "$v6" ] && echo "    listen [::]:80;"
    echo "    server_name $MAIL_HOST;"
    echo "    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }"
    if [ "${1:-0}" = 1 ]; then echo "    location / { return 301 https://\$host\$request_uri; }"
    else echo "    location / { default_type text/plain; return 503 \"Webmail: HTTPS-Zertifikat fehlt noch (ghostnode certs).\"; }"; fi
    echo "}"
    [ "${1:-0}" = 1 ] || return 0
    echo "server {"
    echo "    listen 443 ssl$(nginx_h2_listen);"; [ -n "$v6" ] && echo "    listen [::]:443 ssl$(nginx_h2_listen);"; nginx_h2_on
    echo "    server_name $MAIL_HOST;"
    echo "    root $RCW_DIR/public_html;"
    echo "    index index.php;"
    echo "    ssl_certificate $MAIL_CERT_DIR/fullchain.pem;"; echo "    ssl_certificate_key $MAIL_CERT_DIR/privkey.pem;"
    echo "    ssl_protocols TLSv1.2 TLSv1.3;"; echo "    ssl_session_timeout 1d;"
    echo "    add_header Strict-Transport-Security \"max-age=31536000\" always;"
    echo "    add_header X-Content-Type-Options nosniff always;"
    echo "    add_header Referrer-Policy same-origin always;"
    echo "    add_header X-Robots-Tag \"noindex, nofollow\" always;"
    echo "    access_log /var/log/nginx/ghostnode-webmail.access.log;"; echo "    error_log /var/log/nginx/ghostnode-webmail.error.log error;"
    echo "    client_max_body_size 14m;"
    echo "    location = /favicon.ico { rewrite ^ /static.php/skins/elastic/images/favicon.ico last; }"
    echo "    location / { try_files \$uri /index.php\$is_args\$args; }"
    echo "    location ~ ^/(index|static)\\.php(/|\$) {"
    echo "        fastcgi_split_path_info ^(.+\\.php)(/.*)\$;"
    echo "        include fastcgi_params;"
    echo "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;"
    echo "        fastcgi_param PATH_INFO \$fastcgi_path_info;"
    echo "        fastcgi_param HTTPS on;"
    echo "        fastcgi_param HTTP_PROXY \"\";"
    echo "        fastcgi_pass unix:$RCW_SOCK;"
    echo "        fastcgi_read_timeout 120;"
    echo "    }"
    echo "    location ~ \\.php(/|\$) { return 404; }"
    echo "    location ~ /\\.(?!well-known) { deny all; }"
    echo "}"
}
rcw_front() {   # rcw_front AN(0|1) – der Name mail.<domain> gehört entweder dem Webmailer oder (aus) der Umleitung im Block „ghostnode-turn“
    [ -f "$CONF_DIR/nginx-sites" ] || return 0
    local l n h p k new
    l=$(grep '^ghostnode-turn|' "$CONF_DIR/nginx-sites" | head -1) || true
    [ -n "$l" ] || return 0
    IFS='|' read -r n h p k <<<"$l"
    # shellcheck disable=SC2086
    new=$(printf '%s\n' $h | grep -vx "$MAIL_HOST" | paste -sd' ' -)
    if [ "${1:-0}" != 1 ]; then new="$new $MAIL_HOST"; fi
    [ "$new" = "$h" ] && return 0
    nginx_site "$n" "$new" "$p" "$k"
}
rcw_nginx() {   # nginx-Block schreiben, prüfen, bei Fehler zurücknehmen
    local f=$RCW_SITE en tls=0 bak=""; en=/etc/nginx/sites-enabled/$(basename "$f")
    mail_tls_ok && tls=1
    rcw_front 1
    [ -f "$f" ] && { bak=$(mktemp); cp -a "$f" "$bak"; }
    install -d -m 0755 /var/www/letsencrypt
    rcw_nginx_text "$tls" > "$f"
    ln -sf "$f" "$en"
    if ! nginx -t >/dev/null 2>&1; then
        local why; why=$(nginx -t 2>&1 | tail -2 || true)
        if [ -n "$bak" ]; then mv "$bak" "$f"; else rm -f "$en" "$f"; fi
        warn "nginx-Konfiguration für den Webmailer fehlerhaft – zurückgenommen (nginx läuft unverändert weiter): $why"; return 1
    fi
    rm -f "$bak"
    svc reload nginx 2>/dev/null || svc restart nginx
}
rcw_run() { ( cd "$RCW_DIR" && runuser -u "$RCW_USER" -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$RCW_STATE" LANG=C.UTF-8 "$@" ); }
rcw_install() {   # einrichten oder auf die feste Version bringen (idempotent); alte Fassung bleibt als $RCW_DIR.alt für „zurück“
    mp_load
    mp_on || { warn "Webmail braucht die Mail-Programme (Dovecot): zuerst ghostnode mail programme an"; return 1; }
    command -v nginx >/dev/null 2>&1 || { warn "Webmail braucht nginx vorn (Rolle der Webseite)."; return 1; }
    step "Webmailer – Roundcube $RC_VERSION unter https://$MAIL_HOST/"
    rcw_php || return 1
    if [ "${RCW_INSTALLED:-}" != "$RC_VERSION" ] || [ ! -f "$RCW_DIR/public_html/index.php" ]; then
        rcw_fetch "$RCW_DIR.neu" || return 1
        rcw_config "$RCW_DIR.neu" || { rm -rf "$RCW_DIR.neu"; return 1; }
        rcw_look "$RCW_DIR.neu" || true
        if [ -d "$RCW_DIR" ]; then rm -rf "$RCW_DIR.alt"; mv "$RCW_DIR" "$RCW_DIR.alt"; RCW_PREV=${RCW_INSTALLED:-}; fi
        mv "$RCW_DIR.neu" "$RCW_DIR"
        RCW_INSTALLED=$RC_VERSION; RCW_UPDATED=$(date +%s)
    else
        rcw_config "$RCW_DIR" || return 1
        rcw_look "$RCW_DIR" || true
    fi
    rcw_oidc || return 1
    # Datenbank: Roundcube legt die SQLite-Datei beim ersten Zugriff selbst an; nach einem Versionswechsel das Schema nachziehen
    if [ -s "$RCW_STATE/db/roundcube.sqlite" ] && [ -x "$RCW_DIR/bin/updatedb.sh" ]; then
        rcw_run "/usr/bin/php$RCW_PHP" bin/updatedb.sh --dir=SQL --package=roundcube >/dev/null 2>&1 || warn "Webmail: Datenbank-Schema nicht nachgezogen (bin/updatedb.sh) – Details: $RCW_LOG/errors.log"
    fi
    rcw_nginx || return 1
    RCW_ON=1; mp_save
    mp_site set --webmail="https://$MAIL_HOST" >/dev/null 2>&1 || warn "Webmail-Adresse nicht in der Webseite gespeichert (Einstellung webmail_url)."
    ok "Webmail an – https://$MAIL_HOST/ (Anmeldung über „Mit GhostID anmelden“, Recht „mail.webmail“ in Admin → Rollen vergeben)."
}
rcw_off() {   # Webmailer abschalten: nginx-Block weg, OIDC-App weg (alle Anmeldungen enden) – Daten in $RCW_STATE bleiben
    mp_load
    rm -f "$RCW_SITE" "/etc/nginx/sites-enabled/$(basename "$RCW_SITE")"
    if command -v nginx >/dev/null 2>&1 && nginx -t >/dev/null 2>&1; then svc reload nginx 2>/dev/null || true; fi
    rcw_front 0 || true
    mp_site oidc remove >/dev/null 2>&1 || true
    mp_site set --webmail= >/dev/null 2>&1 || true
    local v; v=$(php_ver 2>/dev/null || true)
    if [ -n "$v" ] && [ -f "/etc/php/$v/fpm/pool.d/roundcube.conf" ]; then rm -f "/etc/php/$v/fpm/pool.d/roundcube.conf"; svc reload "php$v-fpm" 2>/dev/null || true; fi
    RCW_ON=0; mp_save
    ok "Webmail aus – https://$MAIL_HOST/ ist abgeschaltet. Einstellungen/Adressbücher in $RCW_STATE bleiben. Wieder an: ghostnode mail webmail an"
}
rcw_status() {
    mp_load
    echo "  Webmail:     $(rcw_on && echo an || echo aus) – https://$MAIL_HOST/"
    echo "  Roundcube:   ${RCW_INSTALLED:-nicht installiert} (feste Version im Script: $RC_VERSION$([ -n "${RCW_PREV:-}" ] && echo ", vorher $RCW_PREV"))"
    echo "  Code:        $RCW_DIR (root, nur lesbar) · Daten: $RCW_STATE (0700 $RCW_USER) · Protokoll: $RCW_LOG"
    echo "  Anmeldung:   „Mit GhostID anmelden“ (OIDC-App $( [ -n "$(rcw_env_get RC_OIDC_CLIENT)" ] && echo vorhanden || echo fehlt)), Recht mail.webmail"
    echo "  PHP-Pool:    $([ -S "$RCW_SOCK" ] && echo läuft || echo 'läuft nicht')"
}
mp_update() {   # aus „ghostnode update“: nur was an ist, auf den Stand des Scripts bringen (nie von selbst einschalten)
    mp_on || return 0
    pf_mcow_live && return 0   # 9.6: Mailcow aktiv – Roundcube/Dovecot ruhen
    if rcw_on; then ( rcw_install ) || warn "Webmail: Update übersprungen/fehlgeschlagen – Details: ghostnode mail webmail status"; fi
    return 0
}
cmd_mailprog() {   # ghostnode mail programme [status|an|aus]
    case "${ARGS[1]:-status}" in
        status) mp_status ;;
        an|ein|on) mp_on_cmd ;;
        aus|off) mp_off_cmd ;;
        *) die "Aufruf: ghostnode mail programme [status|an|aus]" ;;
    esac
}
cmd_webmail() {   # ghostnode mail webmail [status|an|aus|update]
    case "${ARGS[1]:-status}" in
        status) rcw_status ;;
        an|ein|on|update) rcw_install || die "Webmail nicht eingerichtet (Details oben) – nichts Halbes bleibt aktiv." ;;
        aus|off) rcw_off ;;
        *) die "Aufruf: ghostnode mail webmail [status|an|aus|update]" ;;
    esac
}
# <<< gn-mailprog
