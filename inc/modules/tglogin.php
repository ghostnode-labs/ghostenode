<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Anmeldung mit Telegram für die GhostID (Besitzerin 2026-12-19) – eigene Umsetzung.
 * Studiert (nur Doku, kein fremder Code): Telegram „Login Widget“, https://core.telegram.org/widgets/login
 * („Checking authorization“: data_check_string, secret_key = SHA256(bot_token), HMAC-SHA256, auth_date).
 *
 * Ablauf (ohne fremdes Skript – telegram-widget.js wird NICHT geladen):
 *   1. auth-telegram.php?go=login|link|register → Zustand (Einmal-Kennung) in die Sitzung → Weiterleitung zu
 *      https://oauth.telegram.org/auth?bot_id=…&origin=…&request_access=write&return_to=…/auth-telegram.php?s=<Kennung>
 *   2. Telegram schickt zurück an return_to – als Fragment „#tgAuthResult=<base64 JSON>“ (oder, wie beim Widget mit data-auth-url, als
 *      Parameter). Das Fragment sieht nur der Browser: assets/js/tglogin.js (eigenes Skript) schickt es per POST mit CSRF-Token zurück.
 *   3. Serverseitig: Kennung = Sitzung (gegen Login-/Verknüpfungs-CSRF), nur erwartete Felder, HMAC mit hash_equals, auth_date höchstens
 *      5 Minuten alt und nicht in der Zukunft, derselbe Datensatz nur einmal (tg_replay).
 *
 * Token: NUR Umgebungsvariable GN_TELEGRAM_LOGIN_TOKEN (Root-Script `ghostnode secrets` → PHP-FPM-Pool + /etc/ghostnode/web.env, 0640
 * root:Web-Benutzer) – nie in DB, HTML, Log. Leer → Telegram-Anmeldung unsichtbar. Die bot_id ist der Teil vor dem „:“ (nicht geheim).
 * Telegram ist KEIN zweiter Faktor: Konten mit 2FA müssen danach den zweiten Faktor eingeben (wie bei Discord). Login nur für verknüpfte
 * Konten; neue Konten nur bei offener Registrierung (gleiches Verhalten wie „Mit Discord anmelden“). Gesperrte/abgelaufene Konten nie.
 * Gespeichert: Telegram-ID, Benutzername, Anzeigename (tg_links, Migration 26). Das Profilbild (photo_url) wird nie gespeichert.
 */
require_once __DIR__ . '/../core/accounts.php';

const TGL_FIELDS = ['id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date', 'hash'];   // laut Doku – sonst nichts
const TGL_MAX_AGE = 300;     // auth_date höchstens 5 Minuten alt
const TGL_SKEW = 30;         // erlaubte Uhren-Abweichung in die Zukunft (Sekunden)
const TGL_STATE_TTL = 600;   // Zustand in der Sitzung: 10 Minuten
const TGL_OAUTH = 'https://oauth.telegram.org/auth';

/** Token aus der Umgebung ('' = nicht eingerichtet). Format laut BotFather: <bot_id>:<geheimer Teil> */
function tgl_token(): string {
    $t = trim((string)getenv('GN_TELEGRAM_LOGIN_TOKEN'));
    return preg_match('/^\d{5,15}:[A-Za-z0-9_\-]{30,64}$/', $t) ? $t : '';
}
function tgl_ready(): bool { return tgl_token() !== ''; }
/** öffentliche bot_id (Teil vor dem Doppelpunkt) */
function tgl_bot_id(): string { $t = tgl_token(); return $t === '' ? '' : substr($t, 0, (int)strpos($t, ':')); }
/** Bot-Name nur zur Anzeige im Admin (nicht geheim) */
function tgl_bot_name(): string { $b = ltrim(trim((string)getenv('GN_TELEGRAM_LOGIN_BOT')), '@'); return preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $b) ? $b : ''; }

/** Rücksprung-Adresse (https, ohne www., wie bei Discord aus site_url bzw. der Anfrage) */
function tgl_return_base(): string {
    $site = rtrim(trim((string)setting('site_url', '')), '/');
    if (preg_match('#^https://[\w.\-]+(:\d+)?(/\S*)?$#', $site . '/')) return $site . '/auth-telegram.php';
    $base = acc_base_url();
    $host = (string)parse_url($base, PHP_URL_HOST);
    if ($host !== '' && !preg_match('/^(localhost|127\.|\[?::1)/', $host)) $base = preg_replace('#^http://#', 'https://', preg_replace('#^(https?://)www\.#', '$1', $base));
    return $base . '/auth-telegram.php';
}
function tgl_origin(): string {
    $p = parse_url(tgl_return_base());
    return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? 'localhost') . (isset($p['port']) ? ':' . $p['port'] : '');
}

/** Startet die Anmeldung: intent login | link | register → Adresse bei Telegram */
function tgl_start(string $intent, string $next = ''): string {
    auth_session();
    $state = bin2hex(random_bytes(16));
    $_SESSION['tglogin'] = ['state' => $state, 'intent' => in_array($intent, ['login', 'link', 'register'], true) ? $intent : 'login', 'next' => $next, 't' => time()];
    return TGL_OAUTH . '?' . http_build_query(['bot_id' => tgl_bot_id(), 'origin' => tgl_origin(), 'request_access' => 'write',
        'return_to' => tgl_return_base() . '?s=' . $state]);
}
/** Zustand aus der Sitzung holen und verbrauchen; null = keiner, abgelaufen oder Kennung passt nicht */
function tgl_take_state(string $s): ?array {
    auth_session();
    $st = $_SESSION['tglogin'] ?? null;
    unset($_SESSION['tglogin']);
    if (!is_array($st) || $s === '' || !hash_equals((string)($st['state'] ?? ''), $s) || time() - (int)($st['t'] ?? 0) > TGL_STATE_TTL) return null;
    return $st;
}

/** „#tgAuthResult=…“ (base64/base64url-JSON) → Felder; null = unlesbar */
function tgl_decode_result(string $raw): ?array {
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 4096 || !preg_match('/^[A-Za-z0-9+\/_\-=]+$/', $raw)) return null;
    $b = base64_decode(strtr($raw, '-_', '+/') . str_repeat('=', (4 - strlen($raw) % 4) % 4), true);
    $j = $b !== false ? json_decode($b, true) : null;
    if (!is_array($j)) return null;
    $out = [];
    foreach ($j as $k => $v) {
        if (!is_string($k) || !(is_string($v) || is_int($v))) return null;   // nur flache Werte (keine Zahlen mit Komma, keine Listen)
        $out[$k] = (string)$v;
    }
    return $out;
}

/**
 * Prüft einen Datensatz von Telegram. Liefert die geprüften Felder oder wirft InvalidArgumentException (deutscher Text).
 * $now/$token nur für Tests.
 */
function tgl_verify(array $data, ?int $now = null, ?string $token = null): array {
    $token = $token ?? tgl_token();
    if ($token === '') throw new InvalidArgumentException('Die Anmeldung mit Telegram ist nicht eingerichtet.');
    foreach ($data as $k => $v) if (!is_string($k) || !in_array($k, TGL_FIELDS, true) || !is_string($v) || strlen($v) > 512) throw new InvalidArgumentException('Ungültige Antwort von Telegram.');
    if (!isset($data['id'], $data['auth_date'], $data['hash'])) throw new InvalidArgumentException('Ungültige Antwort von Telegram.');
    if (!preg_match('/^[1-9]\d{0,15}$/', $data['id']) || !preg_match('/^\d{1,12}$/', $data['auth_date']) || !preg_match('/^[a-f0-9]{64}$/', $data['hash']))
        throw new InvalidArgumentException('Ungültige Antwort von Telegram.');
    // data_check_string: alle Felder außer hash, alphabetisch, „key=value“, mit \n getrennt (core.telegram.org/widgets/login)
    $chk = $data; unset($chk['hash']); ksort($chk, SORT_STRING);
    $lines = []; foreach ($chk as $k => $v) $lines[] = $k . '=' . $v;
    $calc = hash_hmac('sha256', implode("\n", $lines), hash('sha256', $token, true));
    if (!hash_equals($calc, $data['hash'])) throw new InvalidArgumentException('Die Antwort von Telegram ist nicht echt.');
    $now = $now ?? time(); $at = (int)$data['auth_date'];
    if ($at > $now + TGL_SKEW) throw new InvalidArgumentException('Die Antwort von Telegram hat eine ungültige Zeit.');
    if ($now - $at > TGL_MAX_AGE) throw new InvalidArgumentException('Die Anmeldung ist abgelaufen – bitte noch einmal versuchen.');
    return $data;
}

/** Derselbe Datensatz nur einmal (Replay): hash + id werden 1 Tag gemerkt. true = neu, false = schon gesehen */
function tgl_replay_mark(array $data): bool {
    $db = site_db();
    $k = hash('sha256', $data['hash'] . '|' . $data['id']);
    if (random_int(1, 20) === 1) $db->prepare('DELETE FROM tg_replay WHERE seen < ?')->execute([time() - 86400]);
    $st = $db->prepare('SELECT 1 FROM tg_replay WHERE h = ?'); $st->execute([$k]);
    if ($st->fetchColumn()) return false;
    try { $db->prepare('INSERT INTO tg_replay (h, seen) VALUES (?, ?)')->execute([$k, time()]); }
    catch (Throwable $e) { return false; }   // gleichzeitig schon eingetragen
    return true;
}

function tgl_label(array $d): string {
    $n = trim(trim((string)($d['first_name'] ?? '')) . ' ' . trim((string)($d['last_name'] ?? '')));
    if ($n === '') $n = (string)($d['username'] ?? 'Telegram');
    return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $n), 0, 60);
}
function tgl_username(array $d): string { $u = (string)($d['username'] ?? ''); return preg_match('/^[A-Za-z0-9_]{3,32}$/', $u) ? $u : ''; }

/** Verknüpfung eines Kontos (oder null) */
function tgl_link_of(int $uid): ?array {
    $st = site_db()->prepare('SELECT tg_id, username, name, linked FROM tg_links WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch();
    return $r ?: null;
}
function tgl_uid_by_tg(string $tgId): int {
    $st = site_db()->prepare('SELECT user_id FROM tg_links WHERE tg_id = ?'); $st->execute([$tgId]);
    return (int)$st->fetchColumn();
}
/** Telegram ↔ GhostID verknüpfen (eindeutig in beide Richtungen; Name/Benutzername werden aufgefrischt, das Foto nie gespeichert) */
function tgl_link(int $uid, array $d): void {
    $tg = (string)$d['id'];
    $other = tgl_uid_by_tg($tg);
    if ($other && $other !== $uid) throw new InvalidArgumentException('Dieses Telegram-Konto ist schon mit einer anderen GhostID verknüpft.');
    $mine = tgl_link_of($uid);
    if ($mine && (string)$mine['tg_id'] !== $tg) throw new InvalidArgumentException('Deine GhostID ist schon mit einem anderen Telegram-Konto verknüpft – erst trennen.');
    $db = site_db();
    if ($mine) $db->prepare('UPDATE tg_links SET username = ?, name = ? WHERE user_id = ?')->execute([tgl_username($d), tgl_label($d), $uid]);
    else $db->prepare('INSERT INTO tg_links (tg_id, user_id, username, name, linked) VALUES (?, ?, ?, ?, ?)')->execute([$tg, $uid, tgl_username($d), tgl_label($d), time()]);
}
/** Verknüpfung trennen – nicht, wenn das Konto sonst keinen Weg zur Anmeldung mehr hat */
function tgl_unlink(array $u): void {
    if (!(int)($u['pw_set'] ?? 1) && (string)($u['discord_id'] ?? '') === '') throw new InvalidArgumentException('Setze erst ein Passwort – sonst kannst du dich nicht mehr anmelden.');
    site_db()->prepare('DELETE FROM tg_links WHERE user_id = ?')->execute([(int)$u['id']]);
}

/**
 * Für den GhostBot (18+-Befehle in Telegram fragen über siteapi): zu welcher GhostID gehört diese Telegram-ID?
 * null = keine Verknüpfung oder Konto gesperrt/abgelaufen. Liefert das Konto (user_load); die 18+-Prüfung macht der Aufrufer selbst
 * (Verified 18+, Panik usw. über die vorhandenen Tore) – hier wird bewusst nichts 18+ entschieden.
 */
function ghostid_by_telegram($tgId): ?array {
    $tg = (string)$tgId;
    if (!preg_match('/^[1-9]\d{0,15}$/', $tg)) return null;
    $uid = tgl_uid_by_tg($tg);
    $u = $uid ? user_load($uid) : null;
    if (!$u || !(int)$u['active'] || user_expired($u)) return null;
    return $u;
}

/** Konto über Telegram anlegen – nur bei offener Registrierung (wie Discord), höchstens 3 neue Konten je IP und Tag */
function tgl_create_account(array $d): array {
    acc_schema();
    $role = acc_reg_role();
    if (!acc_open() || !$role) throw new InvalidArgumentException('Neue Konten sind gerade nur mit Einladung möglich.');
    $k = 'reg_ip_' . hash('sha256', client_ip() . date('Y-m-d'));
    $n = (int)setting($k, '0');
    if ($n >= 3) throw new InvalidArgumentException('Heute wurden von hier schon genug Konten erstellt.');
    set_setting($k, (string)($n + 1));
    $user = acc_free_username(tgl_username($d) !== '' ? tgl_username($d) : 'telegram');
    $id = auth_create($user, bin2hex(random_bytes(24)), (int)$role['id'], tgl_label($d));
    site_db()->prepare("UPDATE users SET pw_set = 0, registered_via = 'telegram', note = ? WHERE id = ?")->execute(['Registriert mit Telegram', $id]);
    tgl_link($id, $d);
    $u = user_load($id);
    audit('Registriert mit Telegram', $user . ' · Rolle ' . $role['name'], 'security', $u);
    return $u;
}

/**
 * Rückkehr verarbeiten (nach tgl_take_state). Liefert [Ziel, Meldung, Fehler?]. Meldet an (oder startet den 2FA-Schritt), verknüpft
 * oder lehnt ab. Fehlversuche zählen für die Login-Bremse (IP; bei bekanntem Konto auch das Konto).
 */
function tgl_finish(array $state, array $data): array {
    $cur = current_user();
    $home = $cur ? 'admin.php?tab=account' : 'admin.php';
    if (auth_locked_seconds()) return [$home, 'Zu viele Fehlversuche – bitte warten.', true];
    try {
        $d = tgl_verify($data);
        if (!tgl_replay_mark($d)) throw new InvalidArgumentException('Diese Anmeldung wurde schon benutzt – bitte noch einmal versuchen.');
    } catch (InvalidArgumentException $e) {
        auth_register_fail();
        audit('Telegram-Anmeldung abgelehnt', $e->getMessage(), 'security', $cur);
        return [$home, $e->getMessage(), true];
    }
    $next = (string)($state['next'] ?? '');
    try {
        if ($state['intent'] === 'link' || $cur) {
            if (!$cur) return ['admin.php', 'Bitte zuerst anmelden.', true];
            tgl_link((int)$cur['id'], $d);
            audit('Telegram verknüpft', tgl_label($d) . ' · ID ' . $d['id'], 'security', $cur);
            return ['admin.php?tab=account#tglink', '🔗 Telegram „' . tgl_label($d) . '“ verknüpft.', false];
        }
        $uid = tgl_uid_by_tg((string)$d['id']);
        $u = $uid ? user_load($uid) : null;
        $new = false;
        if (!$u) {
            if (!acc_open()) {
                auth_register_fail();
                return ['admin.php', 'Mit diesem Telegram-Konto ist noch keine GhostID verknüpft. Melde dich an und verknüpfe Telegram unter „Mein Konto“.', true];
            }
            $u = tgl_create_account($d);
            $new = true;
        }
        if (auth_account_wait((string)$u['username']) > 0) {   // Bremse je Konto wie beim Passwort-Login
            auth_register_fail();
            audit('Telegram-Login abgelehnt (Konto gebremst)', '', 'security', $u);
            return ['admin.php', 'Zu viele Fehlversuche für dieses Konto – bitte später noch einmal.', true];
        }
        if (!(int)$u['active']) {   // gebannt/gesperrt? Abgelaufene Sperre wie beim Passwort-Login aufheben
            try { require_once APP_ROOT . '/inc/modules/bans.php'; if (ban_login_check((int)$u['id'])) $u = user_load((int)$u['id']); } catch (Throwable $e) { /* ohne Bann-Tabellen wie bisher */ }
        }
        if (!$u || !(int)$u['active'] || user_expired($u)) {
            auth_register_fail();
            audit('Telegram-Login abgelehnt (Konto gesperrt/abgelaufen)', tgl_label($d), 'security', $u);
            return ['admin.php', 'Dieses Konto ist gesperrt oder abgelaufen.', true];
        }
        // 2FA-Pflicht ohne eingerichteten Faktor: Telegram ersetzt keinen zweiten Faktor → nur mit Passwort anmelden und 2FA einrichten
        if (twofa_must_have($u) && !user_has_2fa($u)) {
            audit('Telegram-Login abgelehnt (2FA-Pflicht ohne Faktor)', '', 'security', $u);
            return ['admin.php', 'Dieses Konto braucht Zwei-Faktor. Bitte mit Passwort anmelden und 2FA einrichten.', true];
        }
        tgl_link((int)$u['id'], $d);   // Name/Benutzername auffrischen
        if (twofa_login_factors($u, 'telegram') > 0) {   // Telegram ist KEIN Faktor – Code/Passkey/Schlüssel wie bei Discord
            auth_pending_begin($u, false, ['telegram']);
            return ['admin.php?next=' . rawurlencode($next ?: 'admin.php'), '', false];
        }
        auth_finish_login($u, false, 'Telegram', ['telegram']);
        auth_account_clear((string)$u['username']);
        if ($new) return ['admin.php?tab=account&welcome=1', '👋 Willkommen! Dein Konto ist angelegt – du kannst hier ein Passwort setzen.', false];
        return [$next !== '' ? $next : (can('admin.access') ? 'admin.php' : 'dashboard.php'), '', false];
    } catch (InvalidArgumentException $e) {
        return [$home, $e->getMessage(), true];
    }
}
