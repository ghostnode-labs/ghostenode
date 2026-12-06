# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-postfach: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-postfach (9.6: internes Postfach – Tests lösen diesen Block heraus und prüfen ihn mit Mocks: tools/tests/postfach_root_test.sh)
# Postfix nimmt NUR lokal Mails an (127.0.0.1 + Gateway des Docker-Netzes „ghostnode-mail“, über das Mastodon sendet) und
#   • stellt Mails an u<ID>@post.<domain> per Pipe an „php tools/inbox-deliver.php“ (als $APP_USER) ins 📬 Postfach der Webseite zu,
#   • gibt Mails an andere Domains über das vorhandene SMTP-Konto (SMTP_* aus secrets.env, wie msmtp) weiter – ohne SMTP-Konto: klare Ablehnung.
# Kein offenes Relay (mynetworks = Loopback + dieses Docker-Netz), Port 25 nie öffentlich in ufw, keine MX-Einträge nötig.
# msmtp bleibt für PHP mail() (sendmail_path im PHP-FPM-Pool/CLI zeigt schon auf msmtp, setup_web); Postfix ersetzt nur das Paket msmtp-mta.
# Phase 2 (9.7, Block „gn-mail“, „ghostnode mail an“): öffentlicher MX für <name>@<domain>, postscreen/rspamd, DKIM/SPF/DMARC. Ändert nur
# die „Eingang“-Funktionen (pf_in_interfaces, pf_in_domains) und schreibt main.cf/master.cf über mail_main_cf/mail_master_cf_merge –
# Zustellung (Pipe → tools/inbox-deliver.php) bleibt gleich. pf_in_networks (wer weiterleiten darf) bleibt immer lokal.
PF_CONF=$CONF_DIR/postfach.conf
PF_CONF_VARS=(PF_ON PF_DOMAIN PF_MSTDN_NET)
PF_POSTFIX_DIR=/etc/postfix
PF_SASL=$PF_POSTFIX_DIR/gn_sasl_passwd           # nur root (0600) – texthash: kein postmap nötig, nie auf dem Bildschirm
PF_TRANSPORT_MAP=$PF_POSTFIX_DIR/gn_transport
PF_TRANSPORT=gnpostfach                            # Pipe-Transport in master.cf
PF_MAX_BYTES=5242880                               # 5 MB (wie INBOX_MAX_BYTES der Webseite)
PF_NET_NAME=ghostnode-mail                         # Docker-Netz für Container, die Mails schicken (Mastodon)
PF_NET_SUBNET=10.95.25.0/28                        # außerhalb der Docker-Standardbereiche (172.17–31.x, 192.168.x)
PF_NET_GW=10.95.25.1
PF_NET_BRIDGE=gn-mail0                             # fester Name der Bridge → eindeutige Firewall-Regel
PF_DROPIN_DIR=/etc/systemd/system/postfix@-.service.d

MAIL_CONF=$CONF_DIR/mail.conf                      # Phase 2 (Block gn-mail): MAIL_ON='1' = öffentlicher Mailserver
pf_mail_on() { [ -f "$MAIL_CONF" ] && grep -qx "MAIL_ON='1'" "$MAIL_CONF"; }
pf_mail_domain() { local d; d=$(sed -n "s/^MAIL_DOMAIN='\([a-z0-9.-]*\)'$/\1/p" "$MAIL_CONF" 2>/dev/null | head -1); echo "${d:-${DOMAIN:-example.org}}"; }

pf_mcow_live() { grep -qx "MCOW_STAGE='live'" "${MCOW_CONF:-$CONF_DIR/mailcow.conf}" 2>/dev/null; }   # 9.6: Mailcow hält die Mail-Ports (ghostnode mailcow umschalten) → der eigene Stack ruht
pf_mcow_host() { local h; h=$(sed -n "s/^MCOW_HOST='\([a-z0-9.-]*\)'\$/\1/p" "${MCOW_CONF:-$CONF_DIR/mailcow.conf}" 2>/dev/null | head -1); echo "${h:-mail.$(pf_mail_domain)}"; }

pf_load() { if [ -f "$PF_CONF" ] && conf_source_ok "$PF_CONF"; then . "$PF_CONF"; fi; PF_ON=${PF_ON:-1}; PF_DOMAIN=${PF_DOMAIN:-post.${DOMAIN:-example.org}}; PF_MSTDN_NET=${PF_MSTDN_NET:-0}; return 0; }
pf_save() { install -d -m 0750 "$CONF_DIR"; save_kv "$PF_CONF" "${PF_CONF_VARS[@]}"; chmod 640 "$PF_CONF"; }
pf_enabled() { [ -f "$PF_CONF" ] && pf_load && [ "$PF_ON" = 1 ]; }
pf_net_exists() { command -v docker >/dev/null 2>&1 && docker network inspect "$PF_NET_NAME" >/dev/null 2>&1; }

# ---- Eingang (Phase 1: nur lokal) – die einzigen Stellen, die eine spätere öffentliche Annahme ändern müsste
pf_in_interfaces() {   # pf_in_interfaces MIT_BRIDGE(0|1) – Phase 1 nie 0.0.0.0/all; nur der öffentliche Mailserver (Phase 2) lauscht überall
    if pf_mail_on; then echo "all"; return; fi
    if [ "${1:-0}" = 1 ]; then echo "127.0.0.1, $PF_NET_GW"; else echo "127.0.0.1"; fi
}
pf_in_networks() {     # pf_in_networks MIT_BRIDGE(0|1) – wer weiterleiten darf: nur Loopback + Docker-Netz der Dienste
    if [ "${1:-0}" = 1 ]; then echo "127.0.0.0/8 $PF_NET_SUBNET"; else echo "127.0.0.0/8"; fi
}
pf_in_restrictions() { echo "permit_mynetworks, reject_unauth_destination"; }
pf_in_domains() { if pf_mail_on; then echo "$PF_DOMAIN $(pf_mail_domain)"; else echo "$PF_DOMAIN"; fi; }   # Domains, die Postfix annimmt und ins Postfach zustellt

pf_relay_ok() {   # SMTP-Konto für Mails nach außen brauchbar? (kein Leerzeichen/Zeilenumbruch in Benutzer/Passwort – texthash-Format)
    [ -n "${SMTP_HOST:-}" ] && [ -n "${SMTP_USER:-}" ] && [ -n "${SMTP_PASS:-}" ] || return 1
    [[ "$SMTP_HOST" =~ ^[A-Za-z0-9.-]+$ ]] && [[ "${SMTP_PORT:-587}" =~ ^[0-9]+$ ]] || return 1
    case "$SMTP_USER$SMTP_PASS" in *[[:space:]]*) return 1 ;; esac
    return 0
}

pf_main_cf() {   # pf_main_cf MIT_BRIDGE(0|1) RELAY(0|1) → main.cf auf stdout (enthält keine Geheimnisse)
    local br=${1:-0} relay=${2:-0}
    if pf_mail_on && declare -F mail_main_cf >/dev/null; then mail_main_cf "$br" "$relay"; return; fi   # Phase 2: eigener, öffentlicher Teil
    cat <<EOF
# erzeugt von ghostnode-root.sh (ghostnode postfach) – nicht von Hand ändern, wird bei install/update neu geschrieben
# Internes Postfach: nur lokale Annahme (127.0.0.1 + Docker-Netz $PF_NET_NAME), Zustellung u<ID>@$PF_DOMAIN → Webseite
compatibility_level = 3.6
myhostname = ${DOMAIN:-localhost}
mydomain = ${DOMAIN:-localhost}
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

# ---- Eingang (Phase 1: nur lokal)
inet_interfaces = $(pf_in_interfaces "$br")
inet_protocols = ipv4
mynetworks = $(pf_in_networks "$br")
smtpd_relay_restrictions = $(pf_in_restrictions)
smtpd_recipient_restrictions = $(pf_in_restrictions)
smtpd_helo_required = yes
disable_vrfy_command = yes
smtpd_banner = \$myhostname ESMTP
smtpd_tls_security_level = none
message_size_limit = $PF_MAX_BYTES
mailbox_size_limit = 0

# ---- Internes Postfach
relay_domains = $(pf_in_domains)
transport_maps = texthash:$PF_TRANSPORT_MAP
${PF_TRANSPORT}_destination_recipient_limit = 1
EOF
    if [ "$relay" = 1 ]; then
        pf_relay_cf
    else
        cat <<EOF

# ---- Nach außen: kein SMTP-Konto eingerichtet → klare Ablehnung statt Warteschlange
default_transport = error:5.7.1 Kein Mailversand nach aussen eingerichtet (ghostnode secrets: SMTP_HOST/SMTP_USER/SMTP_PASS)
relay_transport = error:5.7.1 Kein Mailversand nach aussen eingerichtet (ghostnode secrets: SMTP_HOST/SMTP_USER/SMTP_PASS)
EOF
    fi
}
pf_relay_cf() {   # Weitergabe nach außen über das SMTP-Konto (Phase 1 und Phase 2 mit MAIL_RELAY=1)
    local wrap=no lvl=encrypt; [ "${SMTP_PORT:-587}" = 465 ] && wrap=yes
    cat <<EOF

# ---- Nach außen: über das SMTP-Konto aus secrets.env (Zugang nur in $PF_SASL)
relayhost = [$SMTP_HOST]:${SMTP_PORT:-587}
smtp_sasl_auth_enable = yes
smtp_sasl_password_maps = texthash:$PF_SASL
smtp_sasl_security_options = noanonymous
smtp_sasl_tls_security_options = noanonymous
smtp_tls_security_level = $lvl
smtp_tls_wrappermode = $wrap
smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt
EOF
}
pf_master_block() {   # Pipe-Transport (master.cf) – läuft als Web-App-Benutzer, nie als root
    local php; php=$(command -v php 2>/dev/null || echo /usr/bin/php)
    cat <<EOF
# >>> ghostnode-postfach (erzeugt von ghostnode-root.sh)
$PF_TRANSPORT unix  -       n       n       -       4       pipe
  flags=Rq user=$APP_USER argv=$php $WEB_DIR/tools/inbox-deliver.php \${recipient}
# <<< ghostnode-postfach
EOF
}
pf_master_cf_merge() {   # pf_master_cf_merge DATEI → master.cf mit (erneuertem) eigenen Block auf stdout
    awk '/^# >>> ghostnode-postfach/{s=1; next} /^# <<< ghostnode-postfach/{s=0; next} !s' "$1"
    pf_master_block
}
pf_sasl_write() {   # Zugang nur in die Datei (0600 root) – Werte nie auf einer Befehlszeile
    local tmp; tmp=$(umask 077; mktemp "$PF_SASL.XXXXXX")
    printf '[%s]:%s %s:%s\n' "$SMTP_HOST" "${SMTP_PORT:-587}" "$SMTP_USER" "$SMTP_PASS" > "$tmp"
    chmod 600 "$tmp"; chown root:root "$tmp" 2>/dev/null || true; mv -f "$tmp" "$PF_SASL"
}
pf_dropin_text() {
    cat <<EOF
# erzeugt von ghostnode-root.sh – Postfix lauscht auch auf $PF_NET_GW (Bridge $PF_NET_BRIDGE): erst nach Docker starten, sonst neu versuchen
[Unit]
After=docker.service network-online.target
[Service]
Restart=on-failure
RestartSec=15
EOF
}
pf_ufw_rule() {   # einzige Regel für Port 25: nur über die Bridge des Docker-Netzes an die Gateway-Adresse
    echo "allow in on $PF_NET_BRIDGE to $PF_NET_GW port 25 proto tcp"
}
pf_docker_net() {   # Docker-Netz für Dienste anlegen (fester Bereich + Bridge-Name) → 0 vorhanden
    command -v docker >/dev/null 2>&1 || return 1
    pf_net_exists && return 0
    docker network create --driver bridge --subnet "$PF_NET_SUBNET" --gateway "$PF_NET_GW" \
        -o "com.docker.network.bridge.name=$PF_NET_BRIDGE" --label ghostnode=postfach "$PF_NET_NAME" >/dev/null 2>&1 \
        || { warn "Docker-Netz $PF_NET_NAME ($PF_NET_SUBNET) nicht angelegt – Bereich belegt? Postfach bleibt nur lokal (127.0.0.1)."; return 1; }
    ok "Docker-Netz $PF_NET_NAME ($PF_NET_SUBNET, Gateway $PF_NET_GW) für Mails aus Containern"
}
setup_postbox() {   # setup_postbox – idempotent (install/update mit Webseite); „ghostnode postfach aus“ schaltet es dauerhaft ab
    pf_load
    if pf_mcow_live; then ok "Mailcow hält die Mail-Ports – der eigene Mail-Stack (Postfix) ruht (zurück: ghostnode mailcow zurueck)"; return 0; fi
    if [ "$PF_ON" != 1 ]; then ok "Postfach ist aus (einschalten: ghostnode postfach an)"; return 0; fi
    step "Internes Postfach (Postfix, nur lokal) – u<ID>@$PF_DOMAIN"
    [ -f "$WEB_DIR/tools/inbox-deliver.php" ] || { warn "tools/inbox-deliver.php fehlt – zuerst die Webseite aktualisieren."; return 1; }
    local who; who=$(port_owner 25)
    case "$who" in ''|master|exim4|exim|sendmail|postfix) ;; *) warn "Port 25 ist von „$who“ belegt – Postfach nicht eingerichtet."; return 1 ;; esac
    if ! dpkg -s postfix >/dev/null 2>&1; then
        echo "postfix postfix/main_mailer_type select No configuration" | debconf-set-selections
        echo "postfix postfix/mailname string ${DOMAIN:-localhost}" | debconf-set-selections
        apt-get install -y -qq postfix >/dev/null || { warn "Postfix ließ sich nicht installieren."; return 1; }
        ok "Postfix installiert (msmtp-mta weicht, msmtp bleibt für PHP mail())"
    fi
    local br=0 relay=0
    if [ "${PF_MSTDN_NET:-0}" = 1 ] || mstdn_installed 2>/dev/null; then pf_docker_net && br=1; fi
    pf_net_exists && br=1
    PF_MSTDN_NET=$br
    local mon=0; pf_mail_on && declare -F mail_prepare >/dev/null && mon=1   # Phase 2: öffentlicher Mailserver
    local mpon=0; [ "$mon" = 1 ] && declare -F mp_on >/dev/null && mp_on && mpon=1   # 9.6: Mail-Programme (Block gn-mailprog) – nur mit Phase 2
    if pf_relay_ok; then relay=1; pf_sasl_write; else rm -f "$PF_SASL"; [ -n "${SMTP_HOST:-}" ] && warn "SMTP-Zugang ungeeignet (Leerzeichen?) – Mails nach außen werden abgelehnt."; fi
    if [ "$mon" = 1 ]; then mail_load; { [ "$MAIL_RELAY" = 1 ] && [ "$relay" = 1 ]; } || relay=0; fi   # Phase 2: direkt, außer MAIL_RELAY=1
    install -d -m 0755 "$PF_POSTFIX_DIR"
    { printf '# erzeugt von ghostnode-root.sh\n%s %s:\n' "$PF_DOMAIN" "$PF_TRANSPORT"; if [ "$mon" = 1 ]; then printf '%s %s:\n' "$(pf_mail_domain)" "$PF_TRANSPORT"; fi; if [ "$mpon" = 1 ]; then mp_transport_line; fi; } > "$PF_TRANSPORT_MAP"
    if [ "$mon" = 1 ]; then mail_prepare || { warn "Mailserver: Empfänger-Liste/Spamfilter nicht bereit – Postfix bleibt unverändert."; return 1; }; fi
    if [ "$mpon" = 1 ]; then mp_prepare || { warn "Mail-Programme: Dovecot/Listen nicht bereit – Postfix bleibt unverändert."; return 1; }; fi
    local bak; bak=$(mktemp -d)
    cp -p "$PF_POSTFIX_DIR/main.cf" "$PF_POSTFIX_DIR/master.cf" "$bak/" 2>/dev/null || true
    pf_main_cf "$br" "$relay" > "$PF_POSTFIX_DIR/main.cf.gn"; mv -f "$PF_POSTFIX_DIR/main.cf.gn" "$PF_POSTFIX_DIR/main.cf"
    if [ -f "$PF_POSTFIX_DIR/master.cf" ]; then
        pf_master_cf_merge "$PF_POSTFIX_DIR/master.cf" > "$PF_POSTFIX_DIR/master.cf.gn1"
        if declare -F mail_master_cf_merge >/dev/null; then mail_master_cf_merge "$PF_POSTFIX_DIR/master.cf.gn1" "$mon" > "$PF_POSTFIX_DIR/master.cf.gn"; rm -f "$PF_POSTFIX_DIR/master.cf.gn1"
        else mv -f "$PF_POSTFIX_DIR/master.cf.gn1" "$PF_POSTFIX_DIR/master.cf.gn"; fi
        if declare -F mp_master_cf_merge >/dev/null; then mp_master_cf_merge "$PF_POSTFIX_DIR/master.cf.gn" "$mpon" > "$PF_POSTFIX_DIR/master.cf.gn2"; mv -f "$PF_POSTFIX_DIR/master.cf.gn2" "$PF_POSTFIX_DIR/master.cf.gn"; fi
        mv -f "$PF_POSTFIX_DIR/master.cf.gn" "$PF_POSTFIX_DIR/master.cf"
    fi
    if ! postfix check >/dev/null 2>&1; then
        cp -p "$bak"/main.cf "$bak"/master.cf "$PF_POSTFIX_DIR/" 2>/dev/null || true; rm -rf "$bak"
        warn "Postfix-Konfiguration ungültig – alter Stand zurück (Details: postfix check)."; return 1
    fi
    rm -rf "$bak"
    if [ "$HAS_SYSTEMD" = 1 ]; then install -d "$PF_DROPIN_DIR"; pf_dropin_text > "$PF_DROPIN_DIR/ghostnode.conf"; systemctl daemon-reload; fi
    if [ "$br" = 1 ] && command -v ufw >/dev/null 2>&1; then
        # shellcheck disable=SC2046
        ufw $(pf_ufw_rule) comment 'Postfach (nur Docker-Netz)' >/dev/null 2>&1 || warn "ufw-Regel für $PF_NET_BRIDGE nicht gesetzt – Mastodon erreicht das Postfach dann nicht."
    fi
    if declare -F mail_apply_host >/dev/null; then mail_apply_host "$mon"; fi   # Phase 2: Port 25 öffentlich, Cron, fail2ban – oder alles davon wieder weg
    svc enable postfix; svc restart postfix
    if declare -F mp_apply_host >/dev/null; then mp_apply_host "$mpon"; fi   # 9.6: Dovecot, Ports 993/995/587/465, Autoconfig – oder alles davon wieder weg
    runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-domain="$PF_DOMAIN" >/dev/null 2>&1 || warn "Domain $PF_DOMAIN nicht in der Webseite gespeichert (Einstellung inbox_domain)."
    if declare -F mail_apply_host >/dev/null; then runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --set-mail-domain="$(if [ "$mon" = 1 ]; then pf_mail_domain; fi)" >/dev/null 2>&1 || warn "Mail-Domain nicht in der Webseite gespeichert (Einstellung mail_domain)."; fi
    pf_save
    if declare -F mail_state_write >/dev/null; then mail_state_write; fi
    local outw="abgelehnt (kein SMTP-Konto)"; [ "$mon" = 1 ] && outw="direkt (Port 25)"; [ "$relay" = 1 ] && outw="über $SMTP_HOST"
    if is_active postfix; then ok "Postfach: Postfix lauscht auf $(pf_in_interfaces "$br"), nach außen $outw"
    else warn "Postfix läuft nicht – journalctl -u postfix@- -n 30"; fi
}

# ---- Dienste auf das Postfach zeigen lassen (nur, wenn dort noch die Vorgaben dieses Scripts stehen)
pf_pelican_mail() {   # Gameserver-Panel (.env, Laravel-Mail: MAIL_MAILER/HOST/PORT/SCHEME/USERNAME/PASSWORD/FROM_* laut config/mail.php der festen Version)
    pf_enabled || return 0
    [ -f "$PEL_DIR/.env" ] || return 0
    local m h; m=$(pel_env_get MAIL_MAILER); h=$(pel_env_get MAIL_HOST)
    if [ -n "$m" ] && [ "$m" != log ] && ! { [ "$m" = smtp ] && [ "$h" = 127.0.0.1 ]; }; then ok "Panel-Mail: eigene Einstellung bleibt ($m)"; return 0; fi
    local kv ch=0
    for kv in MAIL_MAILER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=25 MAIL_SCHEME=smtp MAIL_USERNAME= MAIL_PASSWORD= "MAIL_FROM_ADDRESS=panel@$DOMAIN" 'MAIL_FROM_NAME="GhostNode Gameserver"'; do
        [ "$(pel_env_get "${kv%%=*}")" = "${kv#*=}" ] && continue
        pel_env_set "${kv%%=*}" "${kv#*=}"; ch=1
    done
    if [ "$ch" = 1 ]; then
        pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true
        pel_artisan queue:restart --no-interaction >/dev/null 2>&1 || true
        ok "Panel-Mail → lokales Postfix (127.0.0.1:25, Absender panel@$DOMAIN)"
    fi
}
pf_mstdn_vars() {   # Compose-Zusatz für Mastodon (web + sidekiq im Netz $PF_NET_NAME) – leer, wenn das Postfach aus ist
    MSTDN_MAIL_NETS=""; MSTDN_MAIL_NETDEF=""; MSTDN_MAIL_HOSTS=""
    if pf_mcow_live; then   # 9.6: Mailcow aktiv → web + sidekiq ins Mailcow-Netz; mail.<domain> zeigt dort direkt auf dessen Postfix (Zertifikat passt zum Namen)
        MSTDN_MAIL_NETS=", mailcow_mail"
        MSTDN_MAIL_NETDEF=$'  mailcow_mail:\n    external: true\n    name: '"${MCOW_NET:-mailcowdockerized_mailcow-network}"
        MSTDN_MAIL_HOSTS=$'\n    extra_hosts:\n      - "'"$(pf_mcow_host):${MCOW_NET_PREFIX:-172.22.1}.253"'"'
        return 0
    fi
    pf_enabled && [ "${PF_MSTDN_NET:-0}" = 1 ] || return 0
    MSTDN_MAIL_NETS=", ghostnode_mail"
    MSTDN_MAIL_NETDEF=$'  ghostnode_mail:\n    external: true\n    name: '"$PF_NET_NAME"
}
pf_mastodon_mail() {   # mastodon.env: SMTP_* auf das Postfix am Gateway – nur, wenn dort nichts Eigenes steht
    pf_enabled && [ "${PF_MSTDN_NET:-0}" = 1 ] || return 0
    [ -f "$MSTDN_ENV" ] || return 0
    local s; s=$(mstdn_env_get SMTP_SERVER)
    if [ -n "$s" ] && [ "$s" != "${SMTP_HOST:-}" ] && [ "$s" != "$PF_NET_GW" ]; then ok "Mastodon-Mail: eigene Einstellung bleibt ($s)"; return 0; fi
    local ch=1 k
    mstdn_env_put SMTP_SERVER "$PF_NET_GW" && ch=0
    for k in "SMTP_PORT 25" "SMTP_AUTH_METHOD none" "SMTP_OPENSSL_VERIFY_MODE none" "SMTP_ENABLE_STARTTLS never" "SMTP_FROM_ADDRESS social@$DOMAIN"; do
        mstdn_env_put "${k%% *}" "${k#* }" && ch=0
    done
    for k in SMTP_LOGIN SMTP_PASSWORD SMTP_TLS SMTP_SSL; do mstdn_env_put "$k" "" && ch=0; done
    [ "$ch" = 0 ] && ok "Mastodon-Mail → Postfix auf $PF_NET_GW:25 (Absender social@$DOMAIN)"
    return 0
}
pf_mastodon_prepare() {   # aus mstdn_install: Netz anlegen (Postfix lauscht dann auch dort), SMTP-Zeilen setzen, Compose-Zusatz
    if pf_enabled; then
        if [ "${PF_MSTDN_NET:-0}" != 1 ] && pf_docker_net; then PF_MSTDN_NET=1; pf_save; ( setup_postbox ) || warn "Postfach: Postfix nicht neu eingerichtet – ghostnode postfach status"; fi
        pf_mastodon_mail
    fi
    pf_mstdn_vars
}

pf_status() {
    pf_load
    echo "  Postfach:      $([ "$PF_ON" = 1 ] && [ -f "$PF_CONF" ] && echo an || echo aus) – Adressen u<ID>@$PF_DOMAIN"
    echo "  Mailserver:    $(if pf_mail_on; then echo "an – <name>@$(pf_mail_domain) (Details: ghostnode mail status)"; else echo 'aus (nur lokal) – einschalten: ghostnode mail an'; fi)"
    echo "  Postfix:       $(is_active postfix && echo läuft || echo 'läuft nicht')"
    echo "  lauscht auf:   $(ss -ltnH 'sport = :25' 2>/dev/null | awk '{print $4}' | paste -sd ' ' - || true)"
    echo "  nach außen:    $([ -s "$PF_SASL" ] && echo "über ${SMTP_HOST:-?}" || echo 'abgelehnt (kein SMTP-Konto)')"
    echo "  Docker-Netz:   $(pf_net_exists && echo "$PF_NET_NAME ($PF_NET_SUBNET)" || echo '–')"
    echo "  Warteschlange: $(postqueue -p 2>/dev/null | tail -1 || true)"
    [ -f "$WEB_DIR/tools/inbox-deliver.php" ] && runuser -u "$APP_USER" -- php "$WEB_DIR/tools/inbox-deliver.php" --status 2>/dev/null | sed 's/^/  Webseite:      /' || true
    if [ -f "${PEL_DIR:-/nonexistent}/.env" ]; then echo "  Panel:         MAIL_MAILER=$(pel_env_get MAIL_MAILER) MAIL_HOST=$(pel_env_get MAIL_HOST)"; fi
    if [ -f "${MSTDN_ENV:-/nonexistent}" ]; then echo "  Mastodon:      SMTP_SERVER=$(mstdn_env_get SMTP_SERVER)"; fi
}
pf_test() {   # Testmail an u<ID>@post.<domain> über Postfix
    local id=${1:-1}
    [[ "$id" =~ ^[1-9][0-9]{0,9}$ ]] || die "Aufruf: ghostnode postfach test [KONTO-ID]"
    pf_enabled || die "Das Postfach ist aus – zuerst: ghostnode postfach an"
    is_active postfix || die "Postfix läuft nicht – ghostnode postfach status"
    printf 'From: GhostNode Server <server@%s>\nTo: u%s@%s\nSubject: Testnachricht vom Server\nContent-Type: text/plain; charset=utf-8\n\nDiese Testnachricht kam über das lokale Postfix (%s) ins Postfach.\n' \
        "$DOMAIN" "$id" "$PF_DOMAIN" "$(date '+%d.%m.%Y %H:%M')" | /usr/sbin/sendmail -f "server@$DOMAIN" "u$id@$PF_DOMAIN" || die "sendmail hat die Testmail nicht angenommen."
    ok "Testmail an u$id@$PF_DOMAIN übergeben – Webseite → 📬 Postfach (Konto $id) prüfen; Zustellung: journalctl -u postfix@- -n 20"
}
pf_off() {   # Postfach abschalten: Postfix aus, Dienste zurück auf die Vorgaben (Mails in der Webseite bleiben)
    if pf_mail_on && declare -F mail_off >/dev/null; then mail_off; fi   # ohne Postfach kein öffentlicher Mailserver
    pf_load; PF_ON=0; pf_save
    if [ -f "${PEL_DIR:-/nonexistent}/.env" ] && [ "$(pel_env_get MAIL_HOST)" = 127.0.0.1 ]; then pel_env_set MAIL_MAILER log; pel_artisan optimize:clear --no-interaction >/dev/null 2>&1 || true; ok "Panel-Mail wieder „log“"; fi
    if [ -f "${MSTDN_ENV:-/nonexistent}" ] && [ "$(mstdn_env_get SMTP_SERVER)" = "$PF_NET_GW" ]; then
        local k; for k in SMTP_SERVER SMTP_PORT SMTP_AUTH_METHOD SMTP_OPENSSL_VERIFY_MODE SMTP_ENABLE_STARTTLS SMTP_FROM_ADDRESS; do mstdn_env_put "$k" "" || true; done
        mstdn_env_ensure || true   # trägt das SMTP-Konto aus secrets.env wieder ein (falls vorhanden)
        ( mstdn_load; pf_mstdn_vars; mstdn_files; mstdn_run_log mstdn_dc up -d --remove-orphans ) || warn "Mastodon nicht neu gestartet – ghostnode mastodon install"
        ok "Mastodon-Mail wieder wie vorher"
    fi
    if command -v ufw >/dev/null 2>&1; then
        # shellcheck disable=SC2046
        ufw delete $(pf_ufw_rule) >/dev/null 2>&1 || true
    fi
    svc stop postfix || true; [ "$HAS_SYSTEMD" = 1 ] && systemctl disable postfix >/dev/null 2>&1 || true
    ok "Postfach aus – Postfix gestoppt (Mails in der Webseite bleiben). Wieder an: ghostnode postfach an"
}
cmd_postfach() {   # ghostnode postfach [status|test [ID]|an|aus]
    [ -f "$CONF" ] || die "Noch nicht eingerichtet – zuerst: $0 install"
    want web || die "Die Webseite läuft nicht auf diesem Server – das Postfach gehört zur Webseite."
    local sub=${ARGS[0]:-status}
    if [ "$sub" != status ] && pf_mcow_live; then die "Mailcow hält die Mail-Ports – der eigene Mail-Stack ruht. Zuerst: ghostnode mailcow zurueck"; fi
    case "$sub" in
        status) pf_status ;;
        test) pf_test "${ARGS[1]:-1}" ;;
        an|ein|on) pf_load; PF_ON=1; pf_save; setup_postbox
                   if pel_installed; then ( pel_load; pf_pelican_mail ) || true; fi
                   if mstdn_installed; then ( mstdn_install ) || warn "Mastodon nicht angepasst – ghostnode mastodon install"; fi ;;
        aus|off) pf_off ;;
        *) die "Aufruf: ghostnode postfach [status|test [KONTO-ID]|an|aus]" ;;
    esac
}
# <<< gn-postfach
