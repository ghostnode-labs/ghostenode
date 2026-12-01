<?php
/**
 * 📱 Anmeldung der Mail-Programme – wird NUR vom Server selbst aufgerufen (Dovecot → Helfer /usr/local/lib/ghostnode/gn-mail-auth bzw. unter Dovecot 2.4 gn-mail-auth.lua,
 * eingerichtet von „ghostnode mail programme an“), nie aus dem Browser:
 *   POST mailauth.php   user=<Adresse>  pass=<App-Passwort>  service=imap|pop3|smtp|sieve  ip=<Adresse des Mail-Programms>
 *   Kopf X-GN-Mail-Auth: gemeinsames Geheimnis aus /etc/ghostnode/mailprog.env (der Helfer liest seine Kopie /etc/ghostnode/mail-auth.secret)
 * Antwort: 200 „OK u<ID>@mailbox.ghostnode.invalid“ · 403 „NO“ (falsch, gesperrt, gebremst – ohne Grund) · 404 für alles andere
 * (nicht vom Server selbst, falsches Geheimnis, GET). Fehler → 500: Dovecot meldet dann „vorübergehend nicht möglich“ statt „falsch“.
 * Über nginx kommt nie 127.0.0.1 an (mod_remoteip setzt die echte Adresse des Besuchers) – von außen ist diese Datei daher immer 404.
 * Logik und Rechte: inc/modules/mailprog.php (mp_auth).
 */
$deny = function (): void { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); echo "Not Found\n"; exit; };
if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $deny();
if (!in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) $deny();
try {
    require_once __DIR__ . '/inc/core/auth.php';
    require_once __DIR__ . '/inc/modules/mailprog.php';
    if (!mp_helper_ok((string)$_SERVER['REMOTE_ADDR'], (string)($_SERVER['HTTP_X_GN_MAIL_AUTH'] ?? ''))) $deny();
    $ip = mp_ip_clean((string)($_POST['ip'] ?? ''));   // Adresse des Mail-Programms (von Dovecot) – ohne sie keine Anmeldung (Herkunfts-Regel, Bremse)
    $r = $ip === '' ? ['ok' => false] : mp_auth((string)($_POST['user'] ?? ''), (string)($_POST['pass'] ?? ''), (string)($_POST['service'] ?? ''), $ip);
} catch (Throwable $e) {
    error_log('mailauth: ' . $e->getMessage());
    http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); echo "ERR\n"; exit;
}
header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
if ($r['ok']) { echo 'OK ', $r['user'], "\n"; exit; }
http_response_code(403); echo "NO\n";
