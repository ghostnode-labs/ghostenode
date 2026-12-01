<?php
// Sandbox-Client: IMAP/POP3/SMTP/LMTP gegen die Test-Dienste (nur 127.0.0.1, Test-Konten). Aufruf: php client.php <aktion> <args…>
// Ausgabe: eine Zeile „OK …“ oder „NO …“.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'mail.example.org', 'cafile' => '/srv/ca.pem']]);
function rd($f) { $l = fgets($f, 8192); return $l === false ? '' : rtrim($l, "\r\n"); }
function smtp_rd($f) { $out = ''; do { $l = rd($f); $out .= $l . "\n"; } while ($l !== '' && isset($l[3]) && $l[3] === '-'); return trim($out); }
function tls_open(string $addr, $ctx) { $f = @stream_socket_client($addr, $en, $es, 8, STREAM_CLIENT_CONNECT, $ctx); if (!$f) { echo "NO connect $addr: $es\n"; exit(0); } stream_set_timeout($f, 10); return $f; }
$H = getenv('GN_HOST') ?: '127.0.0.1';
$a = $argv[1] ?? '';
if ($a === 'imap') {   // imap USER PASS [BEFEHL…]
    $f = tls_open('ssl://' . $H . ':993', $ctx); rd($f);
    fwrite($f, 'a1 LOGIN "' . addcslashes($argv[2], '"\\') . '" "' . addcslashes($argv[3], '"\\') . "\"\r\n");
    do { $l = rd($f); } while ($l !== '' && strpos($l, 'a1 ') !== 0);
    if (strpos($l, 'a1 OK') !== 0) { echo "NO $l\n"; exit(0); }
    $res = [];
    foreach (array_slice($argv, 4) as $i => $cmd) {
        fwrite($f, "b$i $cmd\r\n");
        do { $l = rd($f); $res[] = $l; } while ($l !== '' && strpos($l, "b$i ") !== 0);
    }
    fwrite($f, "z LOGOUT\r\n");
    echo 'OK ' . implode(' | ', $res) . "\n"; exit(0);
}
if ($a === 'imap-plain') {   // unverschlüsselt darf es IMAP gar nicht geben
    $f = @stream_socket_client('tcp://' . $H . ':143', $en, $es, 3); echo $f ? "OK offen\n" : "NO zu\n"; exit(0);
}
if ($a === 'pop3') {
    $f = tls_open('ssl://' . $H . ':995', $ctx); rd($f);
    fwrite($f, 'USER ' . $argv[2] . "\r\n"); rd($f); fwrite($f, 'PASS ' . $argv[3] . "\r\n"); $l = rd($f);
    if (strpos($l, '+OK') !== 0) { echo "NO $l\n"; exit(0); }
    fwrite($f, "STAT\r\n"); $s = rd($f); fwrite($f, "QUIT\r\n"); echo "OK $s\n"; exit(0);
}
if ($a === 'sieve') {   // ManageSieve nur auf 127.0.0.1 mit STARTTLS
    $f = @stream_socket_client('tcp://' . $H . ':4190', $en, $es, 5); if (!$f) { echo "NO connect\n"; exit(0); }
    stream_set_timeout($f, 10);
    do { $l = rd($f); } while ($l !== '' && strpos($l, 'OK') !== 0);
    fwrite($f, "STARTTLS\r\n"); $l = rd($f);
    stream_context_set_option($f, ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'mail.example.org', 'cafile' => '/srv/ca.pem']]);
    if (!@stream_socket_enable_crypto($f, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { echo "NO starttls\n"; exit(0); }
    do { $l = rd($f); } while ($l !== '' && strpos($l, 'OK') !== 0);
    fwrite($f, 'AUTHENTICATE "PLAIN" "' . base64_encode("\0" . $argv[2] . "\0" . $argv[3]) . "\"\r\n"); $l = rd($f);
    if (strpos($l, 'OK') !== 0) { echo "NO $l\n"; exit(0); }
    $out = "OK $l";
    if (isset($argv[4])) {   // Skript hochladen und einschalten
        $sc = $argv[4];
        fwrite($f, 'PUTSCRIPT "test" {' . strlen($sc) . "+}\r\n" . $sc . "\r\n"); $out .= ' | ' . rd($f);
        fwrite($f, "SETACTIVE \"test\"\r\n"); $out .= ' | ' . rd($f);
    }
    fwrite($f, "LOGOUT\r\n"); echo $out . "\n"; exit(0);
}
if ($a === 'smtp') {   // smtp PORT USER PASS FROM RCPT[,RCPT] [HEADERFROM]  (USER leer = ohne Anmeldung)
    [$port, $user, $pass, $from, $rcpts] = [(int)$argv[2], $argv[3], $argv[4], $argv[5], explode(',', $argv[6])];
    if ($port === 465) { $f = tls_open('ssl://' . $H . ':465', $ctx); smtp_rd($f); }
    else {
        $f = @stream_socket_client("tcp://$H:$port", $en, $es, 8); if (!$f) { echo "NO connect\n"; exit(0); }
        stream_set_timeout($f, 15); $g = smtp_rd($f);
        fwrite($f, "EHLO client.test\r\n"); $e = smtp_rd($f);
        if ($port === 25) { echo (stripos($e, 'AUTH') !== false ? 'OK' : 'NO') . ' ehlo25-auth ' . (stripos($e, 'STARTTLS') !== false ? 'starttls' : 'kein-starttls') . "\n"; fwrite($f, "QUIT\r\n"); exit(0); }
        if ($user !== '' && ($argv[8] ?? '') === 'vor-tls') { fwrite($f, 'AUTH PLAIN ' . base64_encode("\0$user\0$pass") . "\r\n"); echo 'NO-TLS ' . smtp_rd($f) . "\n"; exit(0); }
        fwrite($f, "STARTTLS\r\n"); smtp_rd($f);
        stream_context_set_option($f, ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'mail.example.org', 'cafile' => '/srv/ca.pem']]);
        if (!@stream_socket_enable_crypto($f, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { echo "NO starttls\n"; exit(0); }
    }
    fwrite($f, "EHLO client.test\r\n"); smtp_rd($f);
    if ($user !== '') {
        fwrite($f, 'AUTH PLAIN ' . base64_encode("\0$user\0$pass") . "\r\n"); $l = smtp_rd($f);
        if (strpos($l, '235') !== 0) { echo "NO auth $l\n"; exit(0); }
    }
    fwrite($f, "MAIL FROM:<$from>\r\n"); $l = smtp_rd($f);
    if ($l[0] !== '2') { echo "NO mail $l\n"; exit(0); }
    $acc = 0; $last = '';
    foreach ($rcpts as $r) { fwrite($f, "RCPT TO:<$r>\r\n"); $last = smtp_rd($f); if ($last[0] === '2') $acc++; }
    if (!$acc) { echo "NO rcpt $last\n"; exit(0); }
    fwrite($f, "DATA\r\n"); smtp_rd($f);
    $hf = $argv[7] ?? $from;
    fwrite($f, "From: <$hf>\r\nTo: <{$rcpts[0]}>\r\nSubject: Sandbox " . bin2hex(random_bytes(3)) . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@client.test>\r\nDate: " . date('r') . "\r\n\r\nHallo aus der Sandbox.\r\n.\r\n");
    $l = smtp_rd($f); fwrite($f, "QUIT\r\n");
    echo ($l[0] === '2' ? 'OK' : 'NO data') . " angenommen=$acc letzte=$last | $l\n"; exit(0);
}
echo "NO unbekannt\n";
