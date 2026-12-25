<?php
/**
 * Verschlüsselung von Geheimnissen (Sitzungs-Cookies, Bot-Tokens) mit AES-256-GCM.
 * Der Schlüssel liegt je Zweck in data/.<name>_key_<zufall>.php – data/ ist per .htaccess gesperrt,
 * die Datei beginnt zusätzlich mit einem PHP-Abbruch.
 */
require_once __DIR__ . '/auth.php';

function crypto_key(string $name): string {
    static $cache = [];
    if (isset($cache[$name])) return $cache[$name];
    $dir = DATA_DIR . '/keys';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $file = (glob($dir . '/.' . $name . '_key_*.php') ?: [])[0] ?? null;
    if ($file) {
        $k = base64_decode(secure_load($file, [])['key'] ?? '');
        if (strlen($k) === 32) return $cache[$name] = $k;
    }
    // Anlegen unter Sperre: gleichzeitige Erstzugriffe (mehrere Worker/Prozesse) dürfen nicht je einen eigenen Schlüssel erzeugen
    $lock = @fopen($dir . '/.keys.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    try {
        $file = (glob($dir . '/.' . $name . '_key_*.php') ?: [])[0] ?? null;
        if ($file) {
            $k = base64_decode(secure_load($file, [])['key'] ?? '');
            if (strlen($k) === 32) return $cache[$name] = $k;
        }
        $key = random_bytes(32);
        secure_save($dir . '/.' . $name . '_key_' . bin2hex(random_bytes(6)) . '.php', ['key' => base64_encode($key)]);
        return $cache[$name] = $key;
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

/** Verschlüsselung nicht möglich – es wird dann NICHTS gespeichert (nie Klartext oder nur Base64) */
final class CryptoUnavailable extends RuntimeException {}

/**
 * Immer AES-256-GCM, sonst Ausnahme. Alte „plain:“-Werte (frühere Ausweichform ohne OpenSSL) bleiben lesbar (crypto_decrypt) und
 * werden beim nächsten Schreiben verschlüsselt.
 */
function crypto_encrypt(string $name, $data): string {
    $plain = json_encode($data);
    if (!function_exists('openssl_encrypt') || !empty($GLOBALS['__crypto_no_openssl']))
        throw new CryptoUnavailable('Verschlüsselung nicht möglich: Auf dem Server fehlt die PHP-Erweiterung openssl – es wurde nichts gespeichert. Bitte dem Betreiber melden (ghostnode check).');
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', crypto_key($name), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new CryptoUnavailable('Verschlüsselung fehlgeschlagen – es wurde nichts gespeichert.');
    return 'gcm:' . base64_encode($iv . $tag . $ct);
}

function crypto_decrypt(string $name, string $s) {
    if (strpos($s, 'plain:') === 0) return json_decode(base64_decode(substr($s, 6)), true);
    if (strpos($s, 'gcm:') !== 0 || !function_exists('openssl_decrypt')) return null;
    $raw = base64_decode(substr($s, 4));
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', crypto_key($name), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : json_decode($plain, true);
}
