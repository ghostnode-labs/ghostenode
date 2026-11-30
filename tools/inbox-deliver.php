<?php
/**
 * 📬 Zustellung ins interne Postfach – wird von Postfix aufgerufen (Transport „gnpostfach“, Benutzer = Web-App-Benutzer):
 *   php tools/inbox-deliver.php EMPFÄNGER  < mail          Mail von stdin für u<ID>@post.<domain> bzw. <name>@<domain> speichern
 * Rückgabe (sysexits): 0 gespeichert · 67 unbekanntes Konto (Postfix schickt eine Unzustellbar-Meldung) ·
 *                      65 zu groß/kaputt · 75 vorübergehender Fehler (Postfix versucht es später nochmal).
 * Verwaltung (Root-Script „ghostnode postfach“):
 *   php tools/inbox-deliver.php --set-domain=post.example.org   Domain der internen Adressen speichern
 *   php tools/inbox-deliver.php --status                        Domain + Zahl der Mails (keine Inhalte)
 *   php tools/inbox-deliver.php --set-mail-domain=example.org   9.7: öffentliche Adressen <name>@<domain> an („ghostnode mail an“; leer = aus)
 *   php tools/inbox-deliver.php --export-addresses              9.7: gültige Empfänger für Postfix („adresse OK“ je Zeile, keine Namen/Inhalte)
 * Nur Kommandozeile – über den Browser nicht erreichbar.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
// Absturz (z. B. Datenbank weg, Programmfehler) → 75: Postfix behält die Mail und versucht es später – nie stillschweigend verlieren
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { fwrite(STDOUT, "4.3.0 Postfach vorübergehend nicht erreichbar.\n"); exit(75); }
});
require_once __DIR__ . '/../inc/core/auth.php';
require_once __DIR__ . '/../inc/modules/inbox.php';

$arg = (string)($argv[1] ?? '');
if (strpos($arg, '--set-domain=') === 0) {
    $d = strtolower(substr($arg, 13));
    if (!preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d)) { fwrite(STDERR, "✖ Ungültige Domain.\n"); exit(64); }
    set_setting('inbox_domain', $d);
    echo "inbox_domain=$d\n"; exit(0);
}
if (strpos($arg, '--set-mail-domain=') === 0) {
    $d = strtolower(substr($arg, 18));
    if ($d !== '' && (!preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) || $d === inbox_domain())) { fwrite(STDERR, "✖ Ungültige Domain.\n"); exit(64); }
    set_setting('mail_domain', $d);
    echo 'mail_domain=' . $d . "\n"; exit(0);
}
if ($arg === '--export-addresses') {
    foreach (inbox_export_addresses() as $a) echo $a, " OK\n";
    exit(0);
}
if ($arg === '--status') {
    $n = (int)site_db()->query('SELECT COUNT(*) FROM inbox_mail WHERE deleted_at IS NULL')->fetchColumn();
    echo 'domain=' . inbox_domain() . "\nmail_domain=" . (mail_domain() ?: '-') . "\nmails=$n\n"; exit(0);
}
if ($arg === '' || $arg[0] === '-') { fwrite(STDERR, "Aufruf: inbox-deliver.php EMPFÄNGER < mail\n"); exit(64); }

$raw = stream_get_contents(STDIN, INBOX_MAX_BYTES + 1);
if ($raw === false) exit(INBOX_EX_TEMPFAIL);
try { $code = inbox_deliver($raw, $arg); } catch (Throwable $e) { error_log('inbox-deliver: ' . $e->getMessage()); $code = INBOX_EX_TEMPFAIL; }
if ($code === INBOX_EX_NOUSER) fwrite(STDOUT, "5.1.1 Kein GhostNode-Konto zu dieser Adresse.\n");
elseif ($code === INBOX_EX_DATAERR) fwrite(STDOUT, "5.3.4 Nachricht zu groß für das Postfach (höchstens 10 MB).\n");
exit($code);
