<?php
/**
 * phpMyAdmin über die Anmeldung der Webseite (Admin → 🗄 Datenbank (phpMyAdmin), pma.php, Recht database.admin).
 *
 * Eingerichtet wird phpMyAdmin nur vom Root-Script („ghostnode pma“, auch bei install/update): feste, geprüfte Version unter
 * /opt/ghostnode/phpmyadmin, eigener MariaDB-Benutzer nur für die Datenbank der Webseite, geheimer Pfad /pma-<zufall>/.
 * Das Script schreibt /etc/ghostnode/pma.env (0640 root:ghostnode) – nur diese Datei kennt Pfad, Sitzungsname und DB-Passwort.
 *
 * Anmeldung („signon“): pma.php prüft Anmeldung, Recht, Zwei-Faktor (immer Pflicht), Herkunft und Formular-Schlüssel, schreibt dann
 * serverseitig eine eigene Sitzung (Name aus pma.env) mit den DB-Zugangsdaten und leitet auf den geheimen Pfad weiter.
 * Das Passwort steht nie im HTML, nie in einer URL und nie im Browser – nur in der Sitzungsdatei auf dem Server (0700-Ordner).
 * Abmelden der Webseite (auth_logout) löscht diese Sitzung mit; phpMyAdmin selbst löscht sie nach 24 min Leerlauf bzw. 8 h.
 */

const PMA_PERMISSION = 'database.admin';
const PMA_MAX_AGE = 8 * 3600;          // spätestens nach 8 h neu über die Webseite anmelden

/** Pfad der Einstellungsdatei (Tests: Umgebung GN_PMA_CONF – setzt nur root bzw. der Test, nie ein Besucher) */
function pma_conf_file(): string {
    $f = getenv('GN_PMA_CONF');
    return is_string($f) && $f !== '' ? $f : '/etc/ghostnode/pma.env';
}

/** Einstellungen aus pma.env (Format VAR='wert' wie save_kv im Root-Script) oder null, wenn nicht eingerichtet/ungültig */
function pma_conf(): ?array {
    static $cache = [];
    $f = pma_conf_file();
    if (array_key_exists($f, $cache)) return $cache[$f];
    if (!@is_readable($f)) return $cache[$f] = null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) {
        if (preg_match("/^(PMA_[A-Z_]+)='([^'\\n]*)'$/", trim($line), $m)) $c[$m[1]] = $m[2];
    }
    $ok = preg_match('#^/pma-[A-Za-z0-9]{24,}/$#', $c['PMA_PATH'] ?? '')
        && preg_match('/^GNPMA[A-Za-z0-9]{16,}$/', $c['PMA_SESSION'] ?? '')
        && preg_match('#^/[A-Za-z0-9_./-]+$#', $c['PMA_SAVE_PATH'] ?? '') && strpos($c['PMA_SAVE_PATH'], '..') === false
        && preg_match('/^[A-Za-z0-9_]{1,32}$/', $c['PMA_DB_USER'] ?? '')
        && ($c['PMA_DB_PASS'] ?? '') !== '';
    return $cache[$f] = $ok ? $c : null;
}

/** Zustand für die Admin-Karte: sqlite | missing | ready (+ Angaben ohne Passwort) */
function pma_status(): array {
    if (!db_is_mysql()) return ['state' => 'sqlite'];
    $c = pma_conf();
    if (!$c) return ['state' => 'missing'];
    $dir = $c['PMA_DIR'] ?? '';
    if ($dir === '' || !@is_file(rtrim($dir, '/') . '/index.php')) return ['state' => 'missing'];
    return ['state' => 'ready', 'installed' => $c['PMA_INSTALLED'] ?? '', 'pinned' => $c['PMA_PINNED'] ?? '', 'prev' => $c['PMA_PREV'] ?? '',
            'updated' => $c['PMA_UPDATED'] ?? '', 'user' => $c['PMA_DB_USER'], 'db' => $c['PMA_DB_NAME'] ?? ''];
}

function pma_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Strenger als same_origin_request(): Origin oder Referer MUSS da sein und zur eigenen Seite passen */
function pma_origin_ok(): bool {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        $v = (string)($_SERVER[$h] ?? '');
        if ($v === '' || $v === 'null') continue;
        $p = parse_url($v);
        if (!is_array($p) || empty($p['host'])) return false;
        return $host !== '' && strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : '')) === $host;
    }
    return false;
}

/** Formular-Schlüssel der Karte (in der Sitzung der Webseite) */
function pma_csrf_token(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) return '';
    if (empty($_SESSION['pma_csrf']) || !is_string($_SESSION['pma_csrf'])) $_SESSION['pma_csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['pma_csrf'];
}
function pma_csrf_ok(string $t): bool {
    $s = (string)($_SESSION['pma_csrf'] ?? '');
    return $s !== '' && $t !== '' && hash_equals($s, $t);
}

/** Darf dieses Konto phpMyAdmin öffnen? null = ja, sonst deutscher Grund */
function pma_denied_reason(?array $u): ?string {
    if (!$u) return 'Bitte zuerst anmelden.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.';
    if (!in_array(PMA_PERMISSION, $u['permissions'] ?? [], true)) return 'Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS[PMA_PERMISSION][0] ?? PMA_PERMISSION) . '“.';
    if (!empty($u['must_change_pw'])) return 'Bitte zuerst dein Passwort ändern.';
    // Immer Pflicht (unabhängig von der Passwort-Richtlinie pw_admin_2fa): direkter Datenbank-Zugriff nur mit Zwei-Faktor
    if (!user_has_2fa($u))   // 9.7: Authenticator-App oder Passkey/Sicherheitsschlüssel
        return 'phpMyAdmin geht nur mit Zwei-Faktor-Anmeldung. Richte sie unter „Mein Konto → Zwei-Faktor“ ein (Authenticator-App oder Passkey), dann lässt sich phpMyAdmin öffnen.';
    return null;
}

/** Sitzung von phpMyAdmin beenden (Datei löschen + Cookie weg). Wird auch beim Abmelden der Webseite aufgerufen. */
function pma_signon_end(): bool {
    $c = pma_conf();
    if (!$c) return false;
    $n = $c['PMA_SESSION'];
    $had = isset($_COOKIE[$n]);
    $id = (string)($_COOKIE[$n] ?? '');
    if ($id !== '' && preg_match('/^[A-Za-z0-9,-]{16,128}$/', $id)) @unlink(rtrim($c['PMA_SAVE_PATH'], '/') . '/sess_' . $id);
    if ($had && !headers_sent()) setcookie($n, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => pma_https()]);
    unset($_COOKIE[$n]);
    return $had;
}

/**
 * Sitzung für phpMyAdmin schreiben (Zugangsdaten nur serverseitig) und den geheimen Pfad zurückgeben.
 * Die Sitzung der Webseite wird vorher geschlossen; danach läuft in diesem Aufruf keine Sitzung mehr.
 */
function pma_signon(array $u, array $c): string {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    pma_signon_end();
    $dir = rtrim($c['PMA_SAVE_PATH'], '/');
    if (!@is_dir($dir) || !@is_writable($dir)) throw new RuntimeException('Sitzungsordner von phpMyAdmin fehlt – auf dem Server „ghostnode pma update“ ausführen.');
    $keep = ['name' => session_name(), 'path' => session_save_path(), 'id' => session_id()];
    $ini = [];
    foreach (['session.use_cookies' => '0', 'session.use_only_cookies' => '1', 'session.use_strict_mode' => '0', 'session.use_trans_sid' => '0', 'session.serialize_handler' => 'php'] as $k => $v) {
        $ini[$k] = ini_get($k); ini_set($k, $v);
    }
    $sid = bin2hex(random_bytes(24));
    try {
        session_save_path($dir);
        session_name($c['PMA_SESSION']);
        session_id($sid);
        if (!session_start()) throw new RuntimeException('Sitzung für phpMyAdmin konnte nicht angelegt werden.');
        $_SESSION = [
            'PMA_single_signon_user' => $c['PMA_DB_USER'],
            'PMA_single_signon_password' => $c['PMA_DB_PASS'],
            'PMA_single_signon_host' => $c['PMA_DB_HOST'] ?? 'localhost',
            'gn_uid' => (int)$u['id'],
            'gn_user' => (string)$u['username'],
            'gn_exp' => time() + PMA_MAX_AGE,
        ];
        session_write_close();
        @chmod($dir . '/sess_' . $sid, 0600);
    } finally {
        $_SESSION = [];
        foreach ($ini as $k => $v) if ($v !== false) ini_set($k, (string)$v);
        session_name($keep['name']);
        if ($keep['path'] !== '') session_save_path($keep['path']);
        if ($keep['id'] !== '') session_id($keep['id']);
    }
    setcookie($c['PMA_SESSION'], $sid, ['expires' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => pma_https()]);
    return $c['PMA_PATH'];
}
