# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-mail: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-mail (9.7: Phase 2 des Postfachs – öffentlicher Mailserver; Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/mail_root_test.sh)
# „ghostnode mail an“: jedes Konto bekommt <name>@<domain> (u<ID>@post.<domain> bleibt), Postfix nimmt öffentlich auf Port 25 an
# (postscreen + strenge smtpd-Regeln, gültige Empfänger nur aus der Liste der Webseite), rspamd (Debian-Paket, Apache-2.0) filtert
# Spam als Milter und signiert ausgehende Mails mit DKIM (Selektor gn2026, 2048 Bit, Schlüssel nur für rspamd lesbar, 0600).
# Nie ein offenes Relay: weiterleiten dürfen nur Loopback + das Docker-Netz der Dienste (pf_in_networks) – keine SMTP-Anmeldung (Phase 3).
# Ausgang direkt über Port 25 (braucht PTR beim Server-Anbieter) oder über das SMTP-Konto (MAIL_RELAY=1, Standard wenn Port 25 nach außen zu ist).
# „ghostnode mail aus“ stellt Phase 1 wieder her (nur lokal, Port 25 zu). Vorbild für Abläufe waren die Postfix-Doku (postscreen, SMTPD_ACCESS,
# ADDRESS_VERIFICATION/relay_recipient_maps) und die rspamd-Doku (milter, dkim_signing) – kein fremder Code.
MAIL_CONF_VARS=(MAIL_ON MAIL_DOMAIN MAIL_RELAY MAIL_RBL MAIL_VIRUS MAIL_IPV6)
MAIL_STATE=/var/lib/ghostnode/mail.json            # für den Agent (Admin-Karte „📧 Mailserver“) – ohne Schlüssel
MAIL_DNS_CACHE=/var/lib/ghostnode/mail-dns.state   # Ergebnis von „ghostnode mail check“
MAIL_RCPT_MAP=$PF_POSTFIX_DIR/gn_recipients         # gültige Empfänger (texthash, aus der Webseite: inbox-deliver.php --export-addresses)
MAIL_SENDER_MAP=$PF_POSTFIX_DIR/gn_own_sender       # eigene Domains als Absender nur von hier (Schutz gegen Fälschung von außen)
MAIL_MAX_BYTES=10485760                             # 10 MB (wie INBOX_MAX_BYTES der Webseite)
MAIL_DKIM_SELECTOR=gn2026
MAIL_DKIM_DIR=/var/lib/rspamd/dkim
MAIL_RSPAMD_DIR=/etc/rspamd
MAIL_RSPAMD_USER=_rspamd
MAIL_MILTER=inet:127.0.0.1:11332
MAIL_CRON=/etc/cron.d/ghostnode-mail
MAIL_F2B=/etc/fail2ban/jail.d/ghostnode-mail.conf
MAIL_CERT_DIR=/etc/letsencrypt/live/ghostnode       # gemeinsames Zertifikat (setup_tls nimmt mail.<domain> dazu, solange der Mailserver an ist)
MAIL_PROBE_HOST=gmail-smtp-in.l.google.com          # nur Verbindungstest Port 25 (nichts wird gesendet)

mail_domain_ok() { [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] && [ "${#1}" -le 200 ]; }
mail_load() {
    pf_load   # PF_DOMAIN (u<ID>@post.…) wird in DKIM/DNS/Status mitbenutzt – ohne das „PF_DOMAIN: unbound variable“
    if [ -f "$MAIL_CONF" ] && conf_source_ok "$MAIL_CONF"; then . "$MAIL_CONF"; fi
    MAIL_ON=${MAIL_ON:-0}; MAIL_DOMAIN=${MAIL_DOMAIN:-${DOMAIN:-example.org}}; MAIL_RELAY=${MAIL_RELAY:-auto}
    MAIL_RBL=${MAIL_RBL:-0}; MAIL_VIRUS=${MAIL_VIRUS:-0}; MAIL_IPV6=${MAIL_IPV6:-0}
    MAIL_HOST=mail.$MAIL_DOMAIN; MAIL_DKIM_KEY=$MAIL_DKIM_DIR/$MAIL_DOMAIN.$MAIL_DKIM_SELECTOR.key
    return 0
}
mail_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$MAIL_CONF" "${MAIL_CONF_VARS[@]}"; chmod 640 "$MAIL_CONF"; }
mail_tls_ok() { [ -s "$MAIL_CERT_DIR/fullchain.pem" ] && [ -s "$MAIL_CERT_DIR/privkey.pem" ]; }

mail_main_cf() {   # mail_main_cf MIT_BRIDGE(0|1) RELAY(0|1) → main.cf für den öffentlichen Mailserver (enthält keine Geheimnisse)
    local br=${1:-0} relay=${2:-0} protos=ipv4
    mail_load; [ "$MAIL_IPV6" = 1 ] && protos=all
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode mail) – nicht von Hand ändern, wird bei install/update/„ghostnode mail …“ neu geschrieben
# Öffentlicher Mailserver: <name>@$MAIL_DOMAIN + u<ID>@$PF_DOMAIN → Webseite (Pipe), kein offenes Relay, keine SMTP-Anmeldung
compatibility_level = 3.6
myhostname = $MAIL_HOST
mydomain = $MAIL_DOMAIN
myorigin = \$mydomain
mydestination =
local_recipient_maps =
local_transport = error:5.1.1 keine lokalen Postfaecher auf diesem Server
alias_maps =
alias_database =
biff = no
append_dot_mydomain = no
readme_directory = no
smtputf8_enable = no
recipient_delimiter = +
authorized_submit_users = root, $APP_USER$(if declare -F mp_submit_users >/dev/null; then mp_submit_users; fi)

# ---- Eingang (öffentlich). Weiterleiten nur für mynetworks (Loopback + Docker-Netz der Dienste) – reject_unauth_destination vor allem anderen
inet_interfaces = $(pf_in_interfaces "$br")
inet_protocols = $protos
mynetworks = $(pf_in_networks "$br")
smtpd_relay_restrictions = $(pf_in_restrictions)
smtpd_recipient_restrictions = permit_mynetworks, reject_unauth_destination, reject_non_fqdn_recipient, reject_unlisted_recipient
smtpd_helo_required = yes
smtpd_helo_restrictions = permit_mynetworks, reject_invalid_helo_hostname, reject_non_fqdn_helo_hostname
smtpd_sender_restrictions = permit_mynetworks, reject_non_fqdn_sender, reject_unknown_sender_domain, check_sender_access texthash:$MAIL_SENDER_MAP
smtpd_data_restrictions = reject_unauth_pipelining, reject_multi_recipient_bounce
smtpd_reject_unlisted_recipient = yes
relay_recipient_maps = texthash:$MAIL_RCPT_MAP
disable_vrfy_command = yes
strict_rfc821_envelopes = yes
smtpd_banner = \$myhostname ESMTP
message_size_limit = $MAIL_MAX_BYTES
mailbox_size_limit = 0

# ---- Grenzen je Absender-Adresse (anvil) – lokale Dienste ausgenommen
anvil_rate_time_unit = 60s
smtpd_client_connection_count_limit = 10
smtpd_client_connection_rate_limit = 30
smtpd_client_message_rate_limit = 60
smtpd_client_recipient_rate_limit = 120
smtpd_client_event_limit_exceptions = \$mynetworks
smtpd_recipient_limit = 50
smtpd_soft_error_limit = 5
smtpd_hard_error_limit = 10
smtpd_error_sleep_time = 1s

# ---- postscreen (vor smtpd, master.cf): Bots, die zu früh senden, fliegen raus; Sperrlisten nur mit „ghostnode mail sperrlisten an“
postscreen_access_list = permit_mynetworks
postscreen_denylist_action = drop
postscreen_greet_action = enforce
EOF
    if [ "$MAIL_RBL" = 1 ]; then
        printf 'postscreen_dnsbl_sites = zen.spamhaus.org*3\npostscreen_dnsbl_threshold = 3\npostscreen_dnsbl_action = enforce\n'
    else
        printf 'postscreen_dnsbl_sites =\n'
    fi
    if mail_tls_ok; then
        cat <<EOF

# ---- TLS (Let's-Encrypt-Zertifikat „ghostnode“ mit $MAIL_HOST, erneuert über das Webroot-Verfahren von „ghostnode certs“)
smtpd_tls_cert_file = $MAIL_CERT_DIR/fullchain.pem
smtpd_tls_key_file = $MAIL_CERT_DIR/privkey.pem
smtpd_tls_security_level = may
smtpd_tls_protocols = !SSLv2, !SSLv3
smtpd_tls_mandatory_protocols = !SSLv2, !SSLv3, !TLSv1, !TLSv1.1
smtpd_tls_loglevel = 1
smtpd_tls_received_header = yes
EOF
    else
        printf '\n# ---- TLS: noch kein Zertifikat (ghostnode certs) – Annahme ohne Verschlüsselung\nsmtpd_tls_security_level = none\n'
    fi
    cat <<EOF

# ---- Spamfilter + DKIM-Signatur: rspamd als Milter (ein Ausfall hält Mails an, statt sie ungeprüft/unsigniert durchzulassen)
smtpd_milters = $MAIL_MILTER
non_smtpd_milters = \$smtpd_milters
milter_default_action = tempfail
milter_protocol = 6
milter_mail_macros = i {mail_addr} {client_addr} {client_name} {auth_authen}

# ---- Zustellung ins Postfach der Webseite
relay_domains = $(pf_in_domains)
transport_maps = texthash:$PF_TRANSPORT_MAP
${PF_TRANSPORT}_destination_recipient_limit = 1
EOF
    if [ "$relay" = 1 ]; then pf_relay_cf
    else
        cat <<EOF

# ---- Nach außen: direkt (Port 25, TLS wenn möglich) – braucht PTR $MAIL_HOST beim Server-Anbieter
smtp_tls_security_level = may
smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt
smtp_tls_loglevel = 1
smtp_helo_name = \$myhostname
smtp_address_preference = ipv4
EOF
    fi
    if declare -F mp_main_cf_extra >/dev/null; then mp_main_cf_extra; fi   # 9.6: Mail-Programme (Kopie nach Dovecot) – nur wenn an
}
mail_master_block() {   # postscreen vor smtpd (master.cf)
    cat <<'EOF'
# >>> ghostnode-mail (erzeugt von ghostnode-root.sh – öffentlicher Mailserver: postscreen vor smtpd)
smtp      inet  n       -       y       -       1       postscreen
smtpd     pass  -       -       y       -       -       smtpd
dnsblog   unix  -       -       y       -       0       dnsblog
tlsproxy  unix  -       -       y       -       0       tlsproxy
# <<< ghostnode-mail
EOF
}
mail_master_cf_merge() {   # mail_master_cf_merge DATEI AN(0|1) → master.cf: an = eigene smtp/smtpd/dnsblog/tlsproxy-Zeilen (alte auskommentiert), aus = Originale zurück
    awk -v on="${2:-0}" '
        /^# >>> ghostnode-mail/ { skip = 1; next }
        /^# <<< ghostnode-mail/ { skip = 0; next }
        skip { next }
        { line = $0; if (substr(line, 1, 10) == "#gn-mail# ") line = substr(line, 11) }
        on == 1 && line ~ /^(smtp[ \t]+inet|smtpd[ \t]+pass|dnsblog[ \t]+unix|tlsproxy[ \t]+unix)[ \t]/ { print "#gn-mail# " line; cont = 1; next }
        on == 1 && cont && line ~ /^[ \t]+[^ \t]/ { print "#gn-mail# " line; next }
        { cont = 0; print line }' "$1"
    if [ "${2:-0}" = 1 ]; then mail_master_block; fi
}
mail_ufw_rule() { echo "allow 25/tcp"; }   # die einzige öffentliche Port-25-Regel – nur, solange der Mailserver an ist

mail_sender_map() {   # eigene Domains als Absender (MAIL FROM) von außen ablehnen – lokale Dienste/Webseite sind vorher per permit_mynetworks durch
    printf '# erzeugt von ghostnode-root.sh (ghostnode mail)\n%s REJECT Absender dieser Domain nur ueber diesen Server\n%s REJECT Absender dieser Domain nur ueber diesen Server\n' "$MAIL_DOMAIN" "$PF_DOMAIN"
}
mail_sync() {   # Empfänger-Liste aus der Webseite (als Web-Benutzer, ohne DB-Zugang für Postfix) → texthash; nur bei Änderung neu laden
    mail_load
    local out tmp
    out=$(runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --export-addresses 2>/dev/null) || { warn "Empfänger-Liste nicht gelesen – die alte bleibt."; return 1; }
    out=$(printf '%s\n' "$out" | grep -E '^[a-z0-9._-]{1,64}@[a-z0-9.-]{4,200} OK$' || true)
    [ -n "$out" ] || { warn "Empfänger-Liste leer – die alte bleibt."; return 1; }
    if [ -f "$MAIL_RCPT_MAP" ] && [ "$(grep -v '^#' "$MAIL_RCPT_MAP")" = "$out" ]; then return 0; fi
    tmp=$(mktemp "$MAIL_RCPT_MAP.XXXXXX")
    { echo "# erzeugt von ghostnode-root.sh (ghostnode mail sync, alle 2 min) – gültige Empfänger aus der Webseite, nicht von Hand ändern"; printf '%s\n' "$out"; } > "$tmp"
    chmod 644 "$tmp"; mv -f "$tmp" "$MAIL_RCPT_MAP"
    if is_active postfix; then postfix reload >/dev/null 2>&1 || true; fi
    return 0
}
mail_dkim_key() {   # 2048-Bit-RSA, nur für rspamd lesbar (0600) – wird nie ausgegeben; vorhandener Schlüssel bleibt (DNS bleibt gültig)
    mail_load
    install -d -m 0750 "$MAIL_DKIM_DIR"; chown "$MAIL_RSPAMD_USER:$MAIL_RSPAMD_USER" "$MAIL_DKIM_DIR" 2>/dev/null || true
    if [ ! -s "$MAIL_DKIM_KEY" ]; then
        local tmp; tmp=$(umask 077; mktemp "$MAIL_DKIM_KEY.XXXXXX")
        openssl genrsa -out "$tmp" 2048 >/dev/null 2>&1 || { rm -f "$tmp"; warn "DKIM-Schlüssel ließ sich nicht erzeugen (openssl)."; return 1; }
        mv -f "$tmp" "$MAIL_DKIM_KEY"
        ok "DKIM-Schlüssel erzeugt (Selektor $MAIL_DKIM_SELECTOR, 2048 Bit) – DNS-Eintrag: ghostnode mail dns"
    fi
    chown "$MAIL_RSPAMD_USER:$MAIL_RSPAMD_USER" "$MAIL_DKIM_KEY" 2>/dev/null || true; chmod 600 "$MAIL_DKIM_KEY"
}
mail_dkim_pub() {   # öffentlicher Teil (Base64, eine Zeile) – der private Schlüssel verlässt die Datei nie
    openssl rsa -in "$MAIL_DKIM_KEY" -pubout 2>/dev/null | grep -v '^-----' | tr -d '\n'
}
mail_rspamd_files() {   # mail_rspamd_files ZIEL – eigene Einstellungen in local.d (Rest bleibt die Paket-Vorgabe)
    local d=$1/local.d
    install -d -m 0755 "$d"
    printf '# erzeugt von ghostnode-root.sh – Milter nur auf 127.0.0.1\nbind_socket = "127.0.0.1:11332";\nmilter = yes;\ntimeout = 120s;\nupstream "local" {\n  default = yes;\n  self_scan = yes;\n}\n' > "$d/worker-proxy.inc"
    printf '# erzeugt von ghostnode-root.sh – Steuerung nur über einen Unix-Socket (root/_rspamd), nie im Netz\nbind_socket = "/run/rspamd/controller.sock mode=0600";\n' > "$d/worker-controller.inc"
    printf '# erzeugt von ghostnode-root.sh – ab 15 Punkten abgelehnt, ab 6 als Spam markiert (Postfach: Ordner „Spam“); Greylisting aus (braucht Redis)\nreject = 15;\nadd_header = 6;\ngreylist = null;\n' > "$d/actions.conf"
    printf '# erzeugt von ghostnode-root.sh – X-Spam-Status setzen und fremde gleichnamige Kopfzeilen entfernen\nuse = ["x-spam-status", "authentication-results"];\nskip_local = false;\nskip_authenticated = true;\nextended_spam_headers = false;\nroutines {\n  x-spam-status { remove = 1; }\n  authentication-results { remove = 1; }\n}\n' > "$d/milter_headers.conf"
    printf '# erzeugt von ghostnode-root.sh – nur diese Netze gelten als „lokal“ (DKIM-Signatur): Loopback + Docker-Netz der Dienste\nlocal_addrs = ["127.0.0.0/8", "::1", "%s"];\n' "$PF_NET_SUBNET" > "$d/options.inc"
    cat > "$d/dkim_signing.conf" <<EOF
# erzeugt von ghostnode-root.sh – ausgehende Mails von $MAIL_DOMAIN (und Unterdomains wie $PF_DOMAIN) mit Selektor $MAIL_DKIM_SELECTOR signieren
enabled = true;
sign_local = true;
sign_authenticated = true;
use_domain = "header";
use_esld = true;
allow_username_mismatch = true;
allow_hdrfrom_mismatch = false;
selector = "$MAIL_DKIM_SELECTOR";
domain {
  "$MAIL_DOMAIN" {
    selector = "$MAIL_DKIM_SELECTOR";
    path = "$MAIL_DKIM_KEY";
  }
}
EOF
    printf '# erzeugt von ghostnode-root.sh – Greylisting braucht Redis (nicht eingerichtet)\nenabled = false;\n' > "$d/greylist.conf"
    if [ "$MAIL_RBL" = 1 ]; then rm -f "$d/rbl.conf"
    else printf '# erzeugt von ghostnode-root.sh – DNS-Sperrlisten aus (Nutzungsbedingungen der Listen prüfen; an: ghostnode mail sperrlisten an)\nenabled = false;\n' > "$d/rbl.conf"; fi
    if [ "$MAIL_VIRUS" = 1 ]; then
        printf '# erzeugt von ghostnode-root.sh – ClamAV (ghostnode mail virenscan an): Viren werden abgelehnt\nclamav {\n  type = "clamav";\n  action = "reject";\n  scan_mime_parts = true;\n  symbol = "CLAM_VIRUS";\n  servers = "/run/clamav/clamd.ctl";\n  log_clean = false;\n}\n' > "$d/antivirus.conf"
    else rm -f "$d/antivirus.conf"; fi
}
mail_init() {   # rspamd (Debian-Paket) + DKIM-Schlüssel + eigene Einstellungen; ClamAV nur mit MAIL_VIRUS=1
    mail_load
    mail_domain_ok "$MAIL_DOMAIN" || { warn "Ungültige Mail-Domain „$MAIL_DOMAIN“ (MAIL_DOMAIN in $MAIL_CONF)."; return 1; }
    if ! dpkg -s rspamd >/dev/null 2>&1; then
        apt-get install -y -qq rspamd >/dev/null || { warn "rspamd ließ sich nicht installieren."; return 1; }
        ok "rspamd installiert (Debian-Paket, Apache-2.0)"
    fi
    if [ "$MAIL_VIRUS" = 1 ] && ! dpkg -s clamav-daemon >/dev/null 2>&1; then
        apt-get install -y -qq clamav-daemon clamav-freshclam >/dev/null || { warn "ClamAV ließ sich nicht installieren – Virenscan bleibt aus."; MAIL_VIRUS=0; mail_save; }
    fi
    mail_dkim_key || return 1
    mail_rspamd_files "$MAIL_RSPAMD_DIR"
    if command -v rspamadm >/dev/null 2>&1 && ! rspamadm configtest >/dev/null 2>&1; then warn "rspamd-Einstellungen ungültig (rspamadm configtest)."; return 1; fi
    if [ "$MAIL_VIRUS" = 1 ]; then svc enable clamav-freshclam || true; svc enable clamav-daemon || true
    else svc stop clamav-daemon >/dev/null 2>&1 || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable clamav-daemon >/dev/null 2>&1 || true; fi
    svc enable rspamd; svc restart rspamd
    return 0
}
mail_prepare() {   # aus setup_postbox (nur Phase 2): Karten + rspamd bereit, bevor main.cf sie nennt
    mail_load
    mail_sender_map > "$MAIL_SENDER_MAP"; chmod 644 "$MAIL_SENDER_MAP"
    mail_sync || [ -s "$MAIL_RCPT_MAP" ] || return 1   # ohne Liste lieber gar nicht öffentlich annehmen
    [ -s "$MAIL_DKIM_KEY" ] && [ -f "$MAIL_RSPAMD_DIR/local.d/dkim_signing.conf" ] || mail_init || return 1
    local before after
    before=$(cat "$MAIL_RSPAMD_DIR"/local.d/* 2>/dev/null | md5sum)
    mail_rspamd_files "$MAIL_RSPAMD_DIR"
    after=$(cat "$MAIL_RSPAMD_DIR"/local.d/* 2>/dev/null | md5sum)
    if [ "$before" != "$after" ]; then svc restart rspamd || true; fi   # nur bei Änderung (z. B. nach einem Update)
    return 0
}
mail_cron_text() {
    local self; self=$(readlink -f "$0")
    printf '# erzeugt von ghostnode-root.sh (ghostnode mail) – Empfänger-Liste aus der Webseite, DNS-Prüfung stündlich\nSHELL=/bin/sh\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n*/2 * * * * root bash %s mail sync >/dev/null 2>&1\n23 * * * * root bash %s mail check --leise >/dev/null 2>&1\n' "$self" "$self"
}
mail_f2b_text() { printf '# erzeugt von ghostnode-root.sh (ghostnode mail) – wiederholte SMTP-Angriffe sperren\n[postfix]\nenabled = true\nbackend = systemd\nmode = aggressive\n'; }
mail_apply_host() {   # mail_apply_host AN(0|1) – Firewall, Cron, fail2ban passend zum Zustand (idempotent)
    # shellcheck disable=SC2046
    if [ "${1:-0}" = 1 ]; then
        if command -v ufw >/dev/null 2>&1; then ufw $(mail_ufw_rule) comment 'Mailserver (SMTP)' >/dev/null 2>&1 || warn "ufw-Regel für Port 25 nicht gesetzt."; fi
        mail_cron_text > "$MAIL_CRON"; chmod 644 "$MAIL_CRON"
        if [ -d "$(dirname "$MAIL_F2B")" ]; then mail_f2b_text > "$MAIL_F2B"; svc restart fail2ban >/dev/null 2>&1 || true; fi
    else
        if command -v ufw >/dev/null 2>&1; then ufw delete $(mail_ufw_rule) >/dev/null 2>&1 || true; fi
        rm -f "$MAIL_CRON"
        if [ -f "$MAIL_F2B" ]; then rm -f "$MAIL_F2B"; svc restart fail2ban >/dev/null 2>&1 || true; fi
    fi
}
mail_tcp_probe() {   # mail_tcp_probe HOST PORT → 0, wenn ein SMTP-Gruß (220) kommt; sendet nur QUIT
    timeout 10 bash -c 'exec 3<>"/dev/tcp/$1/$2" || exit 1; IFS= read -r -t 8 l <&3 || exit 1; printf "QUIT\r\n" >&3; case "$l" in 220*) exit 0 ;; *) exit 1 ;; esac' _ "$1" "$2" 2>/dev/null
}
mail_test_out() {   # Port 25 nach außen erreichbar? (nur Verbindung + Gruß, es wird nichts gesendet)
    if mail_tcp_probe "$MAIL_PROBE_HOST" 25; then ok "Port 25 nach außen offen ($MAIL_PROBE_HOST antwortet) – direkter Versand möglich (PTR $MAIL_HOST beim Server-Anbieter setzen)."; return 0; fi
    warn "Port 25 nach außen gesperrt oder gefiltert ($MAIL_PROBE_HOST antwortet nicht) – Versand über das SMTP-Konto nötig (MAIL_RELAY=1) oder beim Anbieter freischalten lassen."
    return 1
}
mail_public_ip6() { ip -6 route get 2001:4860:4860::8888 2>/dev/null | awk '/src/ {for (i=1;i<=NF;i++) if ($i=="src") print $(i+1)}' | head -1; }
mail_dns() {   # DNS-Einträge zum Anlegen ausgeben (öffentlicher DKIM-Schlüssel, nie der private)
    mail_load
    local ip ip6 pub spf="v=spf1 mx -all"
    ip=$(public_ip); ip6=""; [ "$MAIL_IPV6" = 1 ] && ip6=$(mail_public_ip6)
    [ "$MAIL_RELAY" = 1 ] && spf="v=spf1 mx include:<SPF-Eintrag des SMTP-Anbieters ${SMTP_HOST:-?}> -all"
    pub=$( [ -s "$MAIL_DKIM_KEY" ] && mail_dkim_pub )
    echo "  DNS-Einträge für $MAIL_DOMAIN (beim DNS-Anbieter anlegen, TTL z. B. 3600):"
    printf '    %-34s %-5s %s\n' "$MAIL_HOST." A "${ip:-<öffentliche IPv4>}"
    [ -n "$ip6" ] && printf '    %-34s %-5s %s\n' "$MAIL_HOST." AAAA "$ip6"
    printf '    %-34s %-5s %s\n' "$MAIL_DOMAIN." MX "10 $MAIL_HOST."
    printf '    %-34s %-5s %s\n' "$PF_DOMAIN." MX "10 $MAIL_HOST."
    printf '    %-34s %-5s "%s"\n' "$MAIL_DOMAIN." TXT "$spf"
    printf '    %-34s %-5s "%s"\n' "$PF_DOMAIN." TXT "$spf"
    printf '    %-34s %-5s "%s"\n' "$MAIL_HOST." TXT "v=spf1 a -all"   # SPF für den HELO-Namen (sonst SPF_HELO_NONE)
    if [ -n "$pub" ]; then
        local v="v=DKIM1; k=rsa; p=$pub"
        printf '    %-34s %-5s "%s"\n' "$MAIL_DKIM_SELECTOR._domainkey.$MAIL_DOMAIN." TXT "$v"
        echo "      (viele Anbieter brauchen lange TXT-Werte in Stücken: $(printf '%s' "$v" | fold -w 250 | sed 's/.*/"&"/' | paste -sd ' ' -))"
    else echo "    DKIM: noch kein Schlüssel – zuerst: ghostnode mail init"; fi
    printf '    %-34s %-5s "%s"\n' "_dmarc.$MAIL_DOMAIN." TXT "v=DMARC1; p=quarantine; rua=mailto:postmaster@$MAIL_DOMAIN"
    echo "  PTR (Rückwärtsauflösung) – beim Server-Anbieter, nicht im DNS der Domain: ${ip:-<IPv4>} → $MAIL_HOST${ip6:+ und $ip6 → $MAIL_HOST}"
    echo "  ⚠ Der MX-Eintrag leitet ALLE Mails für $MAIL_DOMAIN hierher – Postfächer bei einem anderen Anbieter bekommen danach nichts mehr."
    [ "$MAIL_RELAY" = 1 ] && echo "  Versand läuft über das SMTP-Konto (${SMTP_HOST:-?}): dort muss $MAIL_DOMAIN als Absender-Domain erlaubt sein; den genauen SPF-include nennt der Anbieter."
    return 0
}
mail_txt() { dig +short TXT "$1" 2>/dev/null | sed 's/" "//g; s/^"//; s/"$//'; }
mail_check() {   # DNS prüfen (MX, A, SPF, DKIM = eigener Schlüssel, DMARC, PTR) → Ausgabe + Stand für die Admin-Karte
    mail_load
    local quiet=0 ip r k v pub; [ "${1:-}" = --leise ] && quiet=1
    command -v dig >/dev/null 2>&1 || apt-get install -y -qq bind9-dnsutils >/dev/null 2>&1 || apt-get install -y -qq dnsutils >/dev/null 2>&1 || true
    ip=$(public_ip)
    declare -A R
    r=$(dig +short MX "$MAIL_DOMAIN" 2>/dev/null); if [ -z "$r" ]; then R[mx]=fehlt; elif grep -qiE "(^| )$MAIL_HOST\.?$" <<<"$r"; then R[mx]=ok; else R[mx]=falsch; fi
    r=$(dig +short A "$MAIL_HOST" 2>/dev/null); if [ -z "$r" ]; then R[a]=fehlt; elif [ -n "$ip" ] && grep -qx "$ip" <<<"$r"; then R[a]=ok; else R[a]=falsch; fi
    r=$(mail_txt "$MAIL_DOMAIN" | grep -i '^v=spf1' || true); if [ -z "$r" ]; then R[spf]=fehlt; elif grep -qiE '(^| )(mx|a:'"$MAIL_HOST"'|ip4:'"${ip:-x}"')( |$)|include:' <<<"$r"; then R[spf]=ok; else R[spf]=falsch; fi
    r=$(mail_txt "$MAIL_DKIM_SELECTOR._domainkey.$MAIL_DOMAIN"); pub=$( [ -s "$MAIL_DKIM_KEY" ] && mail_dkim_pub )
    if [ -z "$r" ]; then R[dkim]=fehlt; elif [ -n "$pub" ] && [ "$(sed -n 's/.*p=\([A-Za-z0-9+\/=]*\).*/\1/p' <<<"${r// /}")" = "$pub" ]; then R[dkim]=ok; else R[dkim]=falsch; fi
    r=$(mail_txt "_dmarc.$MAIL_DOMAIN" | grep -i '^v=DMARC1' || true); if [ -z "$r" ]; then R[dmarc]=fehlt; else R[dmarc]=ok; fi
    r=$( [ -n "$ip" ] && dig +short -x "$ip" 2>/dev/null ); if [ -z "$r" ]; then R[ptr]=fehlt; elif grep -qix "$MAIL_HOST\.\?" <<<"$r"; then R[ptr]=ok; else R[ptr]=falsch; fi
    { for k in mx a spf dkim dmarc ptr; do echo "$k=${R[$k]}"; done; echo "time=$(date +%s)"; } > "$MAIL_DNS_CACHE.tmp" && mv -f "$MAIL_DNS_CACHE.tmp" "$MAIL_DNS_CACHE"
    mail_state_write
    if [ "$quiet" = 0 ]; then
        for k in mx a spf dkim dmarc ptr; do v=${R[$k]}; if [ "$v" = ok ]; then ok "$k: passt"; else warn "$k: $v"; fi; done
        echo "  Port 25 von außen lässt sich vom Server selbst nicht prüfen – mit einem externen SMTP-Test (z. B. Telnet von einem anderen Rechner) nachsehen."
    fi
    for k in mx a spf dkim dmarc ptr; do [ "${R[$k]}" = ok ] || return 1; done
    return 0
}
mail_state_write() {   # Stand für den Agent (Admin-Karte) – nur Ja/Nein-Werte, Domain und DNS-Ergebnisse, nie Schlüssel
    mail_load
    local d="" t=0 k v tls=false dkim=false
    if [ -f "$MAIL_DNS_CACHE" ]; then
        while IFS='=' read -r k v; do
            case "$k" in mx|a|spf|dkim|dmarc|ptr) [[ "$v" =~ ^(ok|fehlt|falsch)$ ]] && d+="${d:+,}\"$k\":\"$v\"" ;; time) [[ "$v" =~ ^[0-9]{1,12}$ ]] && t=$v ;; esac
        done < "$MAIL_DNS_CACHE"
    fi
    mail_tls_ok && tls=true; [ -s "$MAIL_DKIM_KEY" ] && dkim=true
    mail_domain_ok "$MAIL_DOMAIN" || return 0
    install -d -m 0750 "$(dirname "$MAIL_STATE")"
    printf '{"on":%s,"domain":"%s","relay":%s,"rbl":%s,"virus":%s,"tls":%s,"dkim":%s,"dkim_selector":"%s","dns":{%s},"dns_time":%s,"updated":%s}\n' \
        "$([ "$MAIL_ON" = 1 ] && echo true || echo false)" "$MAIL_DOMAIN" "$([ "$MAIL_RELAY" = 1 ] && echo true || echo false)" \
        "$([ "$MAIL_RBL" = 1 ] && echo true || echo false)" "$([ "$MAIL_VIRUS" = 1 ] && echo true || echo false)" "$tls" "$dkim" "$MAIL_DKIM_SELECTOR" "$d" "$t" "$(date +%s)" > "$MAIL_STATE.tmp"
    chmod 640 "$MAIL_STATE.tmp"; mv -f "$MAIL_STATE.tmp" "$MAIL_STATE"
}
mail_status() {
    mail_load
    echo "  Mailserver:    $([ "$MAIL_ON" = 1 ] && echo an || echo aus) – Adressen <name>@$MAIL_DOMAIN (+ u<ID>@$PF_DOMAIN)"
    echo "  Postfix:       $(is_active postfix && echo läuft || echo 'läuft nicht') · rspamd: $(is_active rspamd && echo läuft || echo 'läuft nicht')"
    echo "  Ausgang:       $(case "$MAIL_RELAY" in 1) echo "über das SMTP-Konto (${SMTP_HOST:-fehlt})" ;; 0) echo 'direkt (Port 25)' ;; *) echo 'automatisch (wird bei „mail an“ getestet)' ;; esac)"
    echo "  DKIM:          $([ -s "$MAIL_DKIM_KEY" ] && echo "Selektor $MAIL_DKIM_SELECTOR (Schlüssel vorhanden, 0$(stat -c '%a' "$MAIL_DKIM_KEY" 2>/dev/null))" || echo 'kein Schlüssel (ghostnode mail init)')"
    echo "  TLS:           $(mail_tls_ok && echo "$MAIL_CERT_DIR" || echo 'kein Zertifikat (ghostnode certs)')"
    echo "  Sperrlisten:   $([ "$MAIL_RBL" = 1 ] && echo an || echo aus) · Virenscan: $([ "$MAIL_VIRUS" = 1 ] && echo an || echo aus)"
    echo "  Empfänger:     $(grep -vc '^#' "$MAIL_RCPT_MAP" 2>/dev/null || echo 0) Adressen in der Liste"
    echo "  Warteschlange: $(postqueue -p 2>/dev/null | tail -1 || true)"
}
mail_on_cmd() {   # ghostnode mail an
    mail_load
    mail_domain_ok "$MAIL_DOMAIN" && [ "$MAIL_DOMAIN" != "$PF_DOMAIN" ] || die "Ungültige Mail-Domain „$MAIL_DOMAIN“ (MAIL_DOMAIN in $MAIL_CONF)."
    if [ "${YES:-0}" != 1 ] && [ -t 0 ]; then
        echo "  ⚠ Danach nimmt dieser Server Mails für $MAIL_DOMAIN an (Port 25 öffentlich). Der MX-Eintrag leitet ALLE Mails der Domain hierher –"
        echo "    Postfächer bei einem anderen Anbieter bekommen dann nichts mehr. DNS-Einträge: ghostnode mail dns"
        local a; read -r -p "  Mailserver einschalten? (ja/nein) " a; [ "$a" = ja ] || die "Abgebrochen – nichts geändert."
    fi
    pf_load; PF_ON=1; pf_save
    step "Öffentlicher Mailserver – <name>@$MAIL_DOMAIN"
    mail_init || die "Spamfilter/DKIM nicht eingerichtet – Mailserver bleibt aus."
    if [ "$MAIL_RELAY" != 0 ] && [ "$MAIL_RELAY" != 1 ]; then   # automatisch: direkt, wenn Port 25 nach außen offen ist
        if mail_test_out; then MAIL_RELAY=0; elif pf_relay_ok; then MAIL_RELAY=1; ok "Versand nach außen über das SMTP-Konto ($SMTP_HOST)."
        else MAIL_RELAY=0; warn "Kein SMTP-Konto für den Versand (ghostnode secrets) – Mails nach außen bleiben in der Warteschlange, bis Port 25 frei ist."; fi
    fi
    MAIL_ON=1; mail_save
    ( mail_cert ) || warn "Kein Zertifikat für $MAIL_HOST – Mails kommen zunächst ohne TLS an (später: ghostnode certs)."
    if ! ( setup_postbox ); then
        MAIL_ON=0; mail_save; ( setup_postbox ) || true
        die "Mailserver nicht eingeschaltet – zurück auf das interne Postfach (Details oben)."
    fi
    mail_check --leise || warn "DNS noch nicht vollständig – Einträge: ghostnode mail dns · prüfen: ghostnode mail check"
    ok "Mailserver an – Adressen <name>@$MAIL_DOMAIN. Admin-Karte: 🖥 Server → 📧 Mailserver"
}
mail_off() {   # ghostnode mail aus – zurück auf Phase 1 (nur lokal, Port 25 zu); DKIM-Schlüssel bleibt (DNS bleibt gültig)
    if declare -F mp_on >/dev/null && mp_on; then mp_off_cmd; fi   # 9.6: ohne Mailserver keine Mail-Programme / kein Webmailer
    mail_load; MAIL_ON=0; mail_save
    if pf_enabled; then ( setup_postbox ) || warn "Postfix nicht neu eingerichtet – ghostnode postfach status"; fi
    mail_apply_host 0
    svc stop rspamd >/dev/null 2>&1 || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable rspamd >/dev/null 2>&1 || true
    svc stop clamav-daemon >/dev/null 2>&1 || true
    runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-mail-domain= >/dev/null 2>&1 || true
    mail_state_write
    ok "Mailserver aus – Postfix nimmt nur noch lokal an, Port 25 ist zu. Mails in den Postfächern bleiben. Wieder an: ghostnode mail an"
}
mail_cert() {   # mail.<domain> ins gemeinsame Zertifikat „ghostnode“ aufnehmen (gleiches Webroot-Verfahren wie „ghostnode certs“)
    mail_load
    if [ -s "$MAIL_CERT_DIR/fullchain.pem" ] && openssl x509 -in "$MAIL_CERT_DIR/fullchain.pem" -noout -text 2>/dev/null | grep "DNS:$MAIL_HOST\b" >/dev/null; then return 0; fi
    declare -F setup_tls >/dev/null || return 1
    setup_tls
}
mail_toggle() {   # mail_toggle VAR an|aus TEXT
    local var=$1 val
    case "${2:-}" in an|on|1) val=1 ;; aus|off|0) val=0 ;; *) die "Aufruf: ghostnode mail $3 an|aus" ;; esac
    mail_load; printf -v "$var" '%s' "$val"; mail_save
    if [ "$MAIL_ON" = 1 ]; then mail_init || warn "rspamd nicht neu eingerichtet."; ( setup_postbox ) || warn "Postfix nicht neu eingerichtet."; fi
    ok "$3: $([ "$val" = 1 ] && echo an || echo aus)"
}
cmd_mail() {   # ghostnode mail [status|an|aus|init|dns|check|test-ausgang|sync|relay an|aus|auto|virenscan an|aus|sperrlisten an|aus|programme …|webmail …]
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "Die Webseite läuft nicht auf diesem Server – der Mailserver gehört zum Postfach der Webseite."
    mail_load
    local sub=${ARGS[0]:-status}
    case "$sub" in status|dns|check|pruefen|prüfen|test-ausgang|ausgang) ;; *) if pf_mcow_live; then [ "$sub" = sync ] && exit 0; die "Mailcow hält die Mail-Ports – der eigene Mail-Stack ruht. Zuerst: ghostnode mailcow zurueck"; fi ;; esac
    case "$sub" in
        status) mail_status
            if declare -F mp_on >/dev/null; then echo "  Mail-Programme: $(mp_on && echo an || echo aus) · Webmail: $(rcw_on && echo an || echo aus) – Details: ghostnode mail programme status"; fi ;;
        programme|programm|mailprogramme) cmd_mailprog ;;
        webmail) cmd_webmail ;;
        an|ein|on) mail_on_cmd ;;
        aus|off) mail_off ;;
        init) mail_init || die "rspamd/DKIM nicht eingerichtet."; mail_state_write; mail_dns ;;
        dns) mail_dns; if declare -F mp_dns >/dev/null; then mp_dns; fi ;;
        check|pruefen|prüfen)
            local crc=0; mail_check "${ARGS[1]:-}" || crc=1
            if [ "${ARGS[1]:-}" != --leise ] && declare -F mp_check >/dev/null; then mp_check || crc=1; fi   # 9.6: nur Dienste/Ports/Zertifikat
            [ "$crc" = 0 ] || exit 1 ;;
        test-ausgang|ausgang) mail_test_out || exit 1 ;;
        sync) [ "$MAIL_ON" = 1 ] || exit 0; mail_sync || exit 1
            if declare -F mp_sync >/dev/null; then mp_sync || exit 1; fi ;;
        relay)
            case "${ARGS[1]:-}" in an|1) MAIL_RELAY=1 ;; aus|0) MAIL_RELAY=0 ;; auto) MAIL_RELAY=auto ;; *) die "Aufruf: ghostnode mail relay an|aus|auto" ;; esac
            [ "$MAIL_RELAY" = 1 ] && ! pf_relay_ok && warn "Kein brauchbares SMTP-Konto (ghostnode secrets) – Versand bleibt direkt."
            mail_save; if [ "$MAIL_ON" = 1 ]; then ( setup_postbox ) || warn "Postfix nicht neu eingerichtet."; fi; ok "Versand nach außen: MAIL_RELAY=$MAIL_RELAY" ;;
        virenscan|clamav) mail_toggle MAIL_VIRUS "${ARGS[1]:-}" Virenscan ;;
        sperrlisten|rbl) mail_toggle MAIL_RBL "${ARGS[1]:-}" Sperrlisten
            [ "$MAIL_RBL" = 1 ] && echo "  Hinweis: Spamhaus ist nur für kleine, nicht-kommerzielle Nutzung frei und blockt Anfragen über öffentliche Resolver (8.8.8.8 …) – Bedingungen prüfen." ;;
        *) die "Aufruf: ghostnode mail [status|an|aus|init|dns|check|test-ausgang|sync|relay an|aus|auto|virenscan an|aus|sperrlisten an|aus|programme [status|an|aus]|webmail [status|an|aus|update]]" ;;
    esac
}
# <<< gn-mail
