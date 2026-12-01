# shellcheck shell=bash disable=SC2034,SC2154,SC1090,SC2016,SC2317
# wird von run.sh eingebunden (gleiche Shell) – Ablauf mit echtem Dovecot/Postfix in der Sandbox
L="timeout 25 php $SBX/client.php"   # vom Server selbst (127.0.0.1 = Webmailer)
C="env GN_HOST=10.99.0.1 timeout 40 php $SBX/client.php"   # „von außen“ (zweite Adresse, nicht in mynetworks)
ip addr add 10.99.0.1/24 dev lo
P=0; F=0
chk() { if eval "$2"; then P=$((P+1)); echo "  ok   $1"; else F=$((F+1)); echo "  FAIL $1   [$3]"; fi; }
A=anna@example.org; B=bert@example.org

# Postfix für die Sandbox: ohne chroot, ohne rspamd-Milter (den gibt es hier nicht) – sonst unverändert
awk '!/^[ \t#]/ && NF >= 8 { $5 = "n" } { print }' /etc/postfix/master.cf > /etc/postfix/master.cf.sbx && cat /etc/postfix/master.cf.sbx > /etc/postfix/master.cf
postconf -e 'smtpd_milters=' 'non_smtpd_milters=' 'maillog_file=/var/log/postfix.log' 'smtpd_tls_loglevel=0'
chgrp postdrop /usr/sbin/postdrop /usr/sbin/postqueue; chmod 2555 /usr/sbin/postdrop /usr/sbin/postqueue
mkdir -p /var/lib/postfix; chown postfix /var/lib/postfix
command postfix start > /srv/log/postfix-start.log 2>&1 || { echo "postfix start fehlgeschlagen:"; grep -v "warning: not owned\|symlink leaves" /srv/log/postfix-start.log | head -12; tail -8 /var/log/postfix.log 2>/dev/null; }
sleep 2
# Dovecot neu starten, damit die Sockets in /var/spool/postfix/private liegen (Ordner gibt es erst jetzt)
echo "log_path = /var/log/dovecot.log" >> /etc/dovecot/dovecot.conf; dovecot stop 2>/dev/null; sleep 1; dovecot -c /etc/dovecot/dovecot.conf; sleep 1
sievec /var/lib/ghostnode/sieve/spam.sieve 2>&1 | head -3
echo "== lauscht: $(ss -ltnH | awk '{print $4}' | grep -E ':(25|465|587|993|995|4190|143|110)$' | sort -u | paste -sd' ' -)"
ls -la /var/spool/postfix/private/auth /var/spool/postfix/private/dovecot-lmtp 2>&1 | awk '{print "   ", $1, $3, $4, $NF}'

echo "== Anmeldung"
r=$($C imap "$A" "$PA" 'LIST "" "*"' 'STATUS INBOX (MESSAGES)'); chk "IMAP 993 mit App-Passwort" '[[ "$r" == OK* ]]' "$r"
chk "Ordner Drafts/Sent/Junk/Trash/Archive automatisch (Sondernutzung)" '[[ "$r" == *"\\Junk"* && "$r" == *"\\Sent"* && "$r" == *"\\Trash"* && "$r" == *"\\Drafts"* && "$r" == *"\\Archive"* ]]' "$r"
r=$($C imap "$A" 'Webseiten-Passwort-1!'); chk "IMAP: Webseiten-Passwort abgelehnt" '[[ "$r" == NO* ]]' "$r"
r=$($C imap "$A" "$PB"); chk "IMAP: fremdes App-Passwort abgelehnt" '[[ "$r" == NO* ]]' "$r"
r=$($C imap "u$UA@post.example.org" "$PA"); chk "IMAP: feste Adresse u<ID>@post geht auch" '[[ "$r" == OK* ]]' "$r"
r=$($C imap "u$UA@mailbox.ghostnode.invalid" "$PA"); chk "IMAP: interner Postfach-Name ist kein Anmeldename" '[[ "$r" == NO* ]]' "$r"
r=$($C imap "root" "x"); chk "IMAP: System-Konto (root) abgelehnt – kein PAM" '[[ "$r" == NO* ]]' "$r"
r=$($C pop3 "$B" "$PB"); chk "POP3 995 mit App-Passwort" '[[ "$r" == OK* ]]' "$r"
r=$($C imap-plain); chk "IMAP unverschlüsselt (143) gibt es nicht" '[[ "$r" == NO* ]]' "$r"
r=$($L imap "$A" "$WP"); chk "IMAP von 127.0.0.1 mit Webmail-Sitzungspasswort (Roundcube-Weg)" '[[ "$r" == OK* ]]' "$r"
r=$($L sieve "$A" "$WP"); chk "ManageSieve 127.0.0.1:4190 (STARTTLS) mit Sitzungspasswort" '[[ "$r" == OK* ]]' "$r"
r=$($L imap "$A" "$PA"); chk "App-Passwort von 127.0.0.1 (Anmeldeformular des Webmailers) abgelehnt" '[[ "$r" == NO* ]]' "$r"
r=$($C imap "$A" "$WP"); chk "Webmail-Sitzungspasswort von außen abgelehnt" '[[ "$r" == NO* ]]' "$r"
r=$($C sieve "$A" "$PA"); chk "ManageSieve von außen nicht erreichbar" '[[ "$r" == NO* ]]' "$r"
chk "ManageSieve lauscht nur lokal" '! ss -ltnH | awk "{print \$4}" | grep -E ":4190$" | grep -vq "^127.0.0.1:"' "$(ss -ltnH | grep 4190)"

echo "== Senden (Submission)"
r=$($C smtp 25 '' '' x x); chk "Port 25 bietet keine Anmeldung an" '[[ "$r" == NO* ]]' "$r"
r=$($C smtp 587 "$A" "$PA" "$A" "$B" x vor-tls); chk "587: Anmeldung vor STARTTLS abgelehnt" '[[ "$r" != *" 235 "* && "$r" == NO-TLS* ]]' "$r"
r=$($C smtp 587 "$A" "$PA" "$A" "$B"); chk "587 STARTTLS: anna sendet an bert" '[[ "$r" == OK* ]]' "$r"
r=$($C smtp 465 "$A" "$PA" "$A" "u$UB@post.example.org"); chk "465 TLS: anna sendet an u<ID>@post" '[[ "$r" == OK* ]]' "$r"
r=$($C smtp 465 '' '' "$A" "$B"); chk "465 ohne Anmeldung abgelehnt" '[[ "$r" == NO* ]]' "$r"
r=$($C smtp 465 "$A" "$PA" "$B" "$B"); chk "fremder Absender (bert) als anna abgelehnt" '[[ "$r" == NO*mail* || "$r" == NO*rcpt* ]] && [[ "$r" == *"not owned"* ]]' "$r"
r=$($C smtp 465 "$A" "$PA" "irgendwer@gmail.example" "$B"); chk "fremde Domain als Absender abgelehnt" '[[ "$r" == NO* && "$r" == *"not owned"* ]]' "$r"
r=$($C smtp 465 "$A" "$PA" "u$UA@post.example.org" "$B"); chk "eigene feste Adresse als Absender erlaubt" '[[ "$r" == OK* ]]' "$r"
r=$($C smtp 465 "$B" "$PB" "$B" "$A"); chk "bert (ohne mail.send): SMTP-Anmeldung abgelehnt" '[[ "$r" == NO*auth* ]]' "$r"
r=$($C smtp 465 "$A" 'Webseiten-Passwort-1!' "$A" "$B"); chk "SMTP: Webseiten-Passwort abgelehnt" '[[ "$r" == NO*auth* ]]' "$r"
r=$($L smtp 465 "$A" "$WP" "$A" "$B"); chk "465 mit Webmail-Sitzungspasswort (Roundcube-Weg, mail.send vorhanden)" '[[ "$r" == OK* ]]' "$r"
r=$($C smtp 465 "$A" "$PA" "$A" "a1@x.example,a2@x.example,a3@x.example,a4@x.example,a5@x.example,a6@x.example,a7@x.example,a8@x.example,a9@x.example,a10@x.example,a11@x.example"); chk "höchstens 10 Empfänger je Mail" '[[ "$r" == *"angenommen=10"* ]]' "$r"

echo "== Zustellung (doppelt) + Spam"
printf 'From: Spammer <spam@elsewhere.example>\nTo: <%s>\nSubject: Billig\nX-Spam-Status: Yes, score=9.1\nMessage-ID: <spam1@x>\n\nSpam\n' "$A" | /usr/sbin/sendmail -f spam@elsewhere.example "$A"
printf 'From: Dienst <panel@example.org>\nTo: <postmaster@example.org>\nSubject: An die Rolle\nMessage-ID: <role1@x>\n\nRolle\n' | /usr/sbin/sendmail -f panel@example.org postmaster@example.org
sleep 6
r=$($C imap "$B" "$PB" 'STATUS INBOX (MESSAGES)'); chk "bert hat die Mails im IMAP-Posteingang" '[[ "$r" == *"MESSAGES 4"* ]]' "$r"
n=$(runuser -u ghostnode -- php -r 'require "/srv/web/inc/core/auth.php"; require "/srv/web/inc/modules/inbox.php"; echo count(inbox_list('"$UB"'));'); chk "…und dieselben im Postfach der Webseite (Pipe)" '[ "$n" = 4 ]' "$n"
r=$($C imap "$A" "$PA" 'STATUS Junk (MESSAGES)' 'STATUS INBOX (MESSAGES)'); chk "Spam (X-Spam-Status: Yes) liegt im Ordner Junk, nicht im Posteingang" '[[ "$r" == *"Junk (MESSAGES 1)"* && "$r" == *"INBOX (MESSAGES 0)"* ]]' "$r"
ls /var/vmail | sort | paste -sd' ' - | sed 's/^/   Maildir: /'
chk "Maildir je Konto unter /var/vmail/u<ID>, 0700 vmail" '[ -d /var/vmail/u'"$UA"'/Maildir ] && [ "$(stat -c %U:%a /var/vmail/u'"$UA"')" = vmail:700 ]' "$(stat -c %U:%a /var/vmail/u$UA 2>&1)"
chk "Sammeladresse postmaster@ → Postfach der Superuserin (u3) in IMAP" '[ -n "$(ls /var/vmail/u3/Maildir/new 2>/dev/null)" ]' "$(ls /var/vmail 2>&1)"
chk "Received-Kopf nennt die Anmeldung (Nachvollziehbarkeit)" 'grep -rqs "Authenticated sender: u'"$UA"'@mailbox.ghostnode.invalid" /var/vmail/u'"$UB"'/Maildir' "-"

echo "== Tagesgrenze (Policy)"
runuser -u ghostnode -- php -r 'require "/srv/web/inc/core/auth.php"; require "/srv/web/inc/modules/mailprog.php"; site_db()->prepare("INSERT INTO mail_submit_log (user_id, sent_at, rcpt_count) VALUES (?, ?, ?)")->execute(['"$UA"', time(), MAIL_DAILY_CAP]);'
r=$($C smtp 465 "$A" "$PA" "$A" "$B"); chk "Tagesgrenze erreicht → abgelehnt (5.7.1)" '[[ "$r" == NO*rcpt* && "$r" == *"Tagesgrenze"* ]]' "$r"

echo "== Filter über ManageSieve (Abwesenheit erlaubt, Weiterleiten nicht)"
r=$($L sieve "$A" "$WP" 'require ["fileinto"]; if header :contains "subject" "Sandbox" { fileinto "Archive"; }'); chk "eigenes Filter-Skript hochladen + einschalten" '[[ "$r" == OK*"OK"*"OK"* ]]' "$r"
r=$($L sieve "$A" "$WP" 'redirect "extern@elsewhere.example";'); echo "   redirect-Skript: $r"

echo "== Widerruf wirkt sofort"
runuser -u ghostnode -- php -r 'require "/srv/web/inc/core/pages.php"; require "/srv/web/inc/modules/mailprog.php"; mp_pw_revoke_all('"$UB"');' >/dev/null 2>&1
r=$($C pop3 "$B" "$PB"); chk "nach Widerruf: Anmeldung abgelehnt" '[[ "$r" == NO* ]]' "$r"

echo "== Helfer von außen"
r=$(curl -s -o /dev/null -w '%{http_code}' -X POST -d "user=$A&pass=$PA&service=imap" http://127.0.0.1:18080/mailauth.php); chk "mailauth.php ohne Geheimnis → 404" '[ "$r" = 404 ]' "$r"
echo "== Protokoll (Auszug, keine Passwörter)"
chk "kein Passwort in den Protokollen" '! grep -rqsF -e "$PA" -e "$PB" -e "$WP" /var/log /srv/log' "-"
grep -h 'auth' /var/log/dovecot*.log /var/log/syslog 2>/dev/null | tail -3
tail -4 /var/log/postfix.log 2>/dev/null | cut -c1-220
if command -v fail2ban-regex >/dev/null 2>&1; then   # eigener fail2ban-Filter gegen die ECHTEN Zeilen dieses Dovecot
    mp_f2b_filter_text > /srv/f2b-filter.conf
    grep -E -- '-login: .*auth failed' /var/log/dovecot.log > /srv/f2b-bad.log; grep -E -- '-login: .*(Login|Logged in): user=' /var/log/dovecot.log > /srv/f2b-good.log
    rb=$(fail2ban-regex /srv/f2b-bad.log /srv/f2b-filter.conf 2>&1 | grep '^Lines:'); rg=$(fail2ban-regex /srv/f2b-good.log /srv/f2b-filter.conf 2>&1 | grep '^Lines:')
    nb=$(wc -l < /srv/f2b-bad.log)
    chk "fail2ban-Filter: alle $nb Fehlanmeldungen dieses Dovecot erkannt, keine erfolgreiche" '[ "$nb" -ge 3 ] && [[ "$rb" == *"$nb matched, 0 missed"* ]] && [[ "$rg" == *" 0 matched"* ]]' "$rb | $rg"
fi
echo "== Ergebnis: $P ok, $F Fehler"
