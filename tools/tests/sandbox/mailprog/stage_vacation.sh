# shellcheck shell=bash disable=SC2034,SC2154,SC1090,SC2016,SC2317
# Abwesenheitsnotiz: welche Absender-Adresse nimmt Sieve? (nur Sandbox)
L="timeout 25 php $SBX/client.php"
awk '!/^[ \t#]/ && NF >= 8 { $5 = "n" } { print }' /etc/postfix/master.cf > /etc/postfix/master.cf.sbx && cat /etc/postfix/master.cf.sbx > /etc/postfix/master.cf
postconf -e 'smtpd_milters=' 'non_smtpd_milters=' 'maillog_file=/var/log/postfix.log' 'smtpd_tls_loglevel=0'
chgrp postdrop /usr/sbin/postdrop /usr/sbin/postqueue; chmod 2555 /usr/sbin/postdrop /usr/sbin/postqueue
mkdir -p /var/lib/postfix; chown postfix /var/lib/postfix
command postfix start > /srv/log/postfix-start.log 2>&1; sleep 2
echo "log_path = /var/log/dovecot.log" >> /etc/dovecot/dovecot.conf; dovecot stop 2>/dev/null; sleep 1; dovecot -c /etc/dovecot/dovecot.conf; sleep 1
sievec /var/lib/ghostnode/sieve/spam.sieve
r=$($L sieve anna@example.org "$WP" 'require ["vacation"]; vacation :days 1 :subject "Abwesend" "Bin nicht da.";'); echo "Skript: $r"
printf 'From: Freund <freund@elsewhere.example>\nTo: <anna@example.org>\nSubject: Hallo\nMessage-ID: <v1@x>\n\nHi\n' | /usr/sbin/sendmail -f freund@elsewhere.example anna@example.org
sleep 6
echo "-- Postfix-Protokoll (Antwort)"; grep -E 'from=<|to=<' /var/log/postfix.log | grep -v 'to=<anna@example.org>\|orig_to' | tail -6 | cut -c1-420
grep -E 'orig_to|lmtp' /var/log/postfix.log | tail -3 | cut -c1-420
echo "-- Warteschlange"; postqueue -p 2>/dev/null | tail -8
for q in $(postqueue -p 2>/dev/null | awk '/^[0-9A-F]{6,}/{print $1}' | tr -d '*!'); do echo "--- $q"; postcat -hq "$q" 2>/dev/null | grep -iE '^(From|To|Subject|Auto-Submitted|X-Sieve):' ; done
echo "-- dovecot.log"; grep -i 'sieve\|vacation' /var/log/dovecot.log | tail -5 | cut -c1-420
