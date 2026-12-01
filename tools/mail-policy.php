<?php
/**
 * 📱 Tagesgrenze für das Senden über SMTP (Mail-Programme, Webmail) – Postfix ruft dieses Programm als Policy-Dienst auf
 * (master.cf: „gnpolicy … spawn user=<Web-Benutzer> argv=php tools/mail-policy.php“, eingerichtet von „ghostnode mail programme an“).
 * Protokoll (Postfix SMTPD_POLICY_README): Zeilen „name=wert“, Leerzeile → Antwort „action=…“ + Leerzeile. Mehrere Anfragen je Verbindung.
 * Logik: mp_policy() in inc/modules/mailprog.php (Recht mail.send, gemeinsame Grenze MAIL_DAILY_CAP). Fehler → 451 (später nochmal),
 * nie stillschweigend durchlassen. Nur Kommandozeile.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$fatal = "action=451 4.3.0 Dienst voruebergehend nicht erreichbar\n\n";
register_shutdown_function(function () use ($fatal) {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) fwrite(STDOUT, $fatal);
});
try {
    require_once __DIR__ . '/../inc/core/auth.php';
    require_once __DIR__ . '/../inc/modules/mailprog.php';
} catch (Throwable $e) { error_log('mail-policy: ' . $e->getMessage()); fwrite(STDOUT, $fatal); exit(1); }

$req = []; $n = 0;
while (($l = fgets(STDIN, 4096)) !== false) {
    $l = rtrim($l, "\r\n");
    if ($l !== '') {
        if (++$n <= 200 && ($p = strpos($l, '=')) !== false) $req[substr($l, 0, $p)] = substr($l, $p + 1);
        continue;
    }
    try { $a = mp_policy($req); } catch (Throwable $e) { error_log('mail-policy: ' . $e->getMessage()); $a = '451 4.3.0 Dienst voruebergehend nicht erreichbar'; }
    fwrite(STDOUT, 'action=' . preg_replace('/[^\x20-\x7e]/', '?', $a) . "\n\n"); fflush(STDOUT);
    $req = []; $n = 0;
}
