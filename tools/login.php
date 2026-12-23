<?php
/**
 * Notfall-Zugang über SSH (nur Kommandozeile, nicht über den Browser erreichbar).
 * Gedacht für den Server-Besitzer, wenn die Anmeldung auf der Webseite nicht mehr geht – wer root auf dem Server ist,
 * hat ohnehin vollen Zugriff; dieses Werkzeug macht es nur einfach und protokolliert jede Änderung.
 *
 *   php tools/login.php liste                     Konten mit Rolle, Status, Zwei-Faktor, letzter Anmeldung
 *   php tools/login.php entsperren                Sperre „Zu viele Fehlversuche“ für alle aufheben
 *   php tools/login.php passwort BENUTZER         neues Einmal-Passwort (muss beim nächsten Login geändert werden)
 *   php tools/login.php 2fa-aus BENUTZER          Zwei-Faktor-Anmeldung abschalten (z. B. Handy verloren)
 *   php tools/login.php wiederherstellen BENUTZER  Konto auf den Stand vor den Änderungen der letzten 72 h („Das war ich nicht“)
 *   php tools/login.php aktivieren BENUTZER       gesperrtes/abgelaufenes Konto wieder freischalten
 *   php tools/login.php 2fa-hebel-zuruecksetzen   🔐 2FA-Hebel der Besitzerin zurück: „nur Passkey“ und „Anmeldung ohne 2FA“ aus, ihre Rollen mit
 *                                                 „nur Passkey“ → „2FA beim Anmelden“ (Passkey verloren – nie über das Web)
 * Auf dem Root-Server bequemer:  bash /root/ghostenode/server/ghostnode-root.sh login …
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/core/auth.php';

$args = array_slice($argv, 1);
$cmd = (string)(array_shift($args) ?? 'liste');
$user = (string)(array_shift($args) ?? '');
$say = function (string $s) { fwrite(STDOUT, $s . "\n"); };
$fail = function (string $s) { fwrite(STDERR, "✖ $s\n"); exit(1); };
$log = function (string $what, string $who) { try { if (function_exists('audit')) audit('Notfall-Zugang (SSH)', $what . ' ' . $who, 'security'); } catch (Throwable $e) { /* Protokoll optional */ } };

$db = site_db();
$find = function (string $name) use ($db, $fail): array {
    if ($name === '') $fail('Benutzername fehlt – „liste“ zeigt alle Konten.');
    $st = $db->prepare('SELECT * FROM users WHERE LOWER(username) = LOWER(?)');
    $st->execute([$name]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) $fail("Kein Konto „{$name}“ – „liste“ zeigt alle Konten.");
    return $u;
};

try {
    switch ($cmd) {
        case 'liste': case 'list':
            $rows = $db->query('SELECT u.*, r.name AS role_name, r.is_system FROM users u LEFT JOIN roles r ON r.id = u.role_id ORDER BY r.is_system DESC, u.username')->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) { $say('Noch kein Konto – auf der Webseite /admin.php das Besitzer-Konto anlegen.'); break; }
            $say(sprintf('%-24s %-22s %-8s %-4s %-6s %s', 'BENUTZER', 'ROLLE', 'STATUS', '2FA', 'PW-NEU', 'LETZTE ANMELDUNG'));
            foreach ($rows as $u) $say(sprintf('%-24s %-22s %-8s %-4s %-6s %s', mb_substr($u['username'], 0, 24), mb_substr(($u['is_system'] ? '★ ' : '') . ($u['role_name'] ?? '?'), 0, 22),
                $u['active'] ? 'aktiv' : 'GESPERRT', ($u['totp_secret'] ?? '') !== '' ? 'an' : '–', !empty($u['must_change_pw']) ? 'ja' : '–', $u['last_login'] ?: 'nie'));
            $n = (int)$db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
            $say($n ? "\n$n Adresse(n) mit Fehlversuchen – aufheben mit: entsperren" : "\nKeine Sperren wegen Fehlversuchen.");
            break;
        case 'entsperren': case 'unlock':
            $n = $db->exec('DELETE FROM login_attempts');
            $log('Sperren aufgehoben', '');
            $say('✔ Sperre wegen Fehlversuchen aufgehoben (' . (int)$n . ' Einträge). Du kannst dich sofort wieder anmelden.');
            break;
        case 'passwort': case 'password':
            $u = $find($user);
            $alpha = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $pw = ''; for ($i = 0; $i < 16; $i++) $pw .= $alpha[random_int(0, strlen($alpha) - 1)];
            $rescue = ks_rescue((int)$u['id']);
            $db->prepare('UPDATE users SET password_hash = ?, must_change_pw = 1, session_version = session_version + 1, password_changed = ? WHERE id = ?')
               ->execute([password_hash($pw, PASSWORD_DEFAULT), date('Y-m-d H:i:s'), (int)$u['id']]);
            $db->exec('DELETE FROM login_attempts');
            ks_close((int)$u['id']);   // ein älterer „Das war ich nicht“-Link darf die Rettung nicht zurücknehmen
            require_once __DIR__ . '/../inc/modules/ghostpush.php'; gpush_revoke_user((int)$u['id']);   // wie „alle Sitzungen beenden“
            $log('Passwort zurückgesetzt', $u['username']);
            $say("✔ Neues Einmal-Passwort für „{$u['username']}“ (wird nur jetzt angezeigt):\n\n    $pw\n");
            $say('Damit auf /admin.php anmelden – die Webseite verlangt danach sofort ein eigenes neues Passwort. Alle alten Sitzungen sind abgemeldet.');
            if (($u['totp_secret'] ?? '') !== '') $say('Hinweis: Zwei-Faktor ist an – Code aus der App nötig. Handy weg? Dann zusätzlich: 2fa-aus ' . $u['username']);
            if (!$u['active']) $say('Hinweis: Das Konto ist gesperrt – freischalten mit: aktivieren ' . $u['username']);
            if ($rescue !== '') $say($rescue);
            break;
        case '2fa-aus': case '2fa-off':
            $u = $find($user);
            $rescue = ks_rescue((int)$u['id']);
            $db->prepare("UPDATE users SET totp_secret = '', totp_recovery = '[]', sec_level = '', session_version = session_version + 1 WHERE id = ?")->execute([(int)$u['id']]);
            $db->prepare('DELETE FROM webauthn_credentials WHERE user_id = ?')->execute([(int)$u['id']]);   // 9.7: auch Passkeys/Sicherheitsschlüssel, Stufe auf Standard
            ks_close((int)$u['id']);
            require_once __DIR__ . '/../inc/modules/ghostpush.php'; gpush_revoke_user((int)$u['id']);
            $log('Zwei-Faktor abgeschaltet', $u['username']);
            $say("✔ Zwei-Faktor-Anmeldung für „{$u['username']}“ ist aus (App-Code, Passkeys, Sicherheitsschlüssel; Stufe = Standard). Nach dem Login unter „Mein Konto“ neu einrichten (Admins müssen das wieder tun).");
            if ($rescue !== '') $say($rescue);
            break;
        case 'wiederherstellen': case 'restore':
            $u = $find($user);
            $note = '';
            if (!ks_restore((int)$u['id'], 'Server (ghostnode login)', $note)) $fail("Für „{$u['username']}“ gibt es keine offene Änderung der letzten 72 Stunden.");
            $log('Konto auf den Stand vor den letzten Änderungen zurückgestellt', $u['username']);
            $say("✔ „{$u['username']}“ ist wieder auf dem Stand vor der ersten offenen Änderung (E-Mail, Faktoren, Codes, Passwort, Verknüpfungen). Alle Geräte sind abgemeldet." . ($note !== '' ? "\n" . $note : ''));
            break;
        case 'aktivieren': case 'activate':
            $u = $find($user);
            $db->prepare('UPDATE users SET active = 1, expires_at = NULL WHERE id = ?')->execute([(int)$u['id']]);
            $db->exec('DELETE FROM login_attempts');
            ks_close((int)$u['id']);
            $log('Konto freigeschaltet', $u['username']);
            $say("✔ Konto „{$u['username']}“ ist wieder aktiv.");
            break;
        case '2fa-hebel-zuruecksetzen': case '2fa-lever-reset':
            $done = twofa_root_reset();   // inc/core/twofa.php – protokolliert (security, „root (Server)“)
            $say($done ? "✔ 2FA-Hebel zurückgesetzt:\n  - " . implode("\n  - ", $done) . "\nAnmelden mit Passwort + Code aus der App (oder Passkey), dann unter „Rollen & Rechte → 🔐 2FA-Hebel“ neu einstellen."
                : '✔ Nichts zu ändern – kein Passkey-Hebel und keine Anmeldung ohne 2FA für die Besitzerin.');
            break;
        default:
            $say("Notfall-Zugang:\n  liste · entsperren · passwort BENUTZER · 2fa-aus BENUTZER · wiederherstellen BENUTZER · aktivieren BENUTZER · 2fa-hebel-zuruecksetzen");
            exit($cmd === 'hilfe' || $cmd === 'help' ? 0 : 1);
    }
} catch (Throwable $e) { $fail($e->getMessage()); }
