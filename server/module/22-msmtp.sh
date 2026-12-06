# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-msmtp: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-msmtp (Mailversand per msmtp (setup_mail) – öffentlicher Mailserver steht in gn-mail)
setup_mail() {
    step "Mailversand"
    if [ -z "${SMTP_HOST:-}" ]; then
        [ -f /etc/msmtprc ] && mv /etc/msmtprc /etc/msmtprc.aus
        warn "Kein SMTP-Server – Status-E-Mails werden nicht verschickt (später: $0 secrets)."; return 0
    fi
    if dpkg -s postfix >/dev/null 2>&1; then apt-get install -y -qq msmtp >/dev/null   # 9.6: Postfix (Postfach) stellt /usr/sbin/sendmail – msmtp-mta würde es entfernen
    else apt-get install -y -qq msmtp msmtp-mta >/dev/null; fi
    local starttls=on; [ "${SMTP_PORT:-587}" = 465 ] && starttls=off
    cat > /etc/msmtprc <<EOF
# erzeugt von ghostnode-root.sh
defaults
auth on
tls on
tls_starttls $starttls
tls_trust_file /etc/ssl/certs/ca-certificates.crt
syslog LOG_MAIL
account default
host $SMTP_HOST
port ${SMTP_PORT:-587}
from ${SMTP_FROM:-noreply@$DOMAIN}
user $SMTP_USER
password "$(printf '%s' "$SMTP_PASS" | sed 's/\\/\\\\/g; s/"/\\"/g')"
EOF
    chown root:"$APP_USER" /etc/msmtprc; chmod 640 /etc/msmtprc
    ok "msmtp → $SMTP_HOST:${SMTP_PORT:-587} (PHP mail() nutzt es automatisch)"
}
# <<< gn-msmtp
