<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔞 18+-Auszeit – Kinderschutz bei Inaktivität (Besitzerin 2026-12-19). Eigene Umsetzung (Muster: inc/core/twofa_lock.php).
 *
 * Für wen: angemeldete Konten, deren Anmeldung OHNE zweiten Faktor lief (dr_2fa_reason($u, true) ≠ '') – Standard AN, 30 Minuten.
 *   Mit 2FA dieser Anmeldung: Standard AUS, freiwillig einschaltbar (gleiche Einstellung). Einstellbar 30–300 Minuten oder AUS;
 *   AUS nur nach Warnung mit Bestätigung. Einstellung je Konto in settings „az18_<uid>“ (JSON {min, at}) – keine Migration nötig.
 * Uhr: läuft ab der Anmeldung ($_SESSION['auth']['since']); nur echte 18+-Aktivität hält sie offen (Seitenaufruf einer 18+-Seite oder
 *   „Ich bin aktiv“-Meldung aus assets/js/auszeit18.js bei echter Interaktion – POST + CSRF, höchstens 1/min). Hintergrund-Abfragen zählen nie.
 * Abgelaufen: Sitzungs-Flag „gesperrt“ (gilt für alle Tabs dieser Sitzung). Ab dann:
 *   - v18_allowed() (die EINE 18+-Prüfung, dahinter botsso_verified18, Ghost18, Darkroom, Strip, Medien-NSFW, Regeln 18+, 18++, …) → nein
 *     für das Konto dieser Sitzung (fail closed – nichts 18+ im HTML, auch auf gemischten Seiten),
 *   - Seiten aus AZ18_SCRIPTS (az18_enforce aus current_user) → 303 zur Startseite, fetch/XHR → 403 JSON {why: auszeit},
 *   - g18_gate_base → Grund „auszeit“; nxweb_who (Nexus Web) → kein NSFW.
 *   Ausnahme: Ein-Klick-Privat (daten18.php, schaltet nur ab) und der Not-Aus (discord.php) gehen immer.
 * Wieder öffnen: NUR mit dem Passwort (auszeit18.php) – Neuladen/Zurück öffnet nie. Fehlversuche: eigene Bremse je Sperre + die
 *   Login-Bremse (auth_register_fail je IP, auth_account_fail je Konto). Panik/Not-Aus, Ein-Klick-Privat und Tresor-Sperre wirken zusätzlich.
 * Protokoll: nur das 18+-Protokoll (log_record_nsfw) – im allgemeinen Audit steht nur „🔞 ***“.
 */

const AZ18_DEFAULT = 30;
const AZ18_MIN = 30;
const AZ18_MAX = 300;
/** Auswahl im Formular (Minuten); gespeichert wird jeder Wert 30–300 */
const AZ18_CHOICES = [30, 45, 60, 90, 120, 180, 240, 300];
const AZ18_PING_GAP = 60;          // „Ich bin aktiv“ höchstens einmal je Minute
const AZ18_MAX_TRIES = 8;          // Fehlversuche je Sperre, dann 15 Minuten Pause
const AZ18_TRY_PAUSE = 900;
/** 18+-Seiten mit Weiterleitung/403 bei Sperre (gemischte Seiten – medien.php im NSFW-Modus, antrag.php?kat=pp – über az18_is_adult_request) */
const AZ18_SCRIPTS = ['g18.php', 'g18api.php', 'strip.php', 'regeln18.php', 'daten18.php', 'chat18.php', 'darkroom-gate.php'];
const AZ18_WARN = 'Wenn du die automatische Sperre ausschaltest, bist du selbst verantwortlich, wenn ein Kind an deinen PC geht. Standard ist: an.';
const AZ18_LOCKED_TEXT = 'Dieser Bereich ist nach Inaktivität gesperrt – bitte mit deinem Passwort wieder öffnen.';

class Az18Exit extends RuntimeException {}   // nur Tests: statt exit

function az18_now(): int { return (int)($GLOBALS['__az18_now'] ?? time()); }   // Tests: $GLOBALS['__az18_now']

// ---------------------------------------------------------------- Einstellung je Konto

function az18_key(int $uid): string { return 'az18_' . $uid; }
/** gespeicherte Minuten: null = nie eingestellt (Standard gilt), 0 = aus, sonst 30–300 */
function az18_stored(int $uid): ?int {
    if ($uid <= 0) return null;
    $j = json_decode((string)setting(az18_key($uid), ''), true);
    if (!is_array($j) || !array_key_exists('min', $j) || !is_int($j['min'])) return null;
    $m = $j['min'];
    return $m === 0 || ($m >= AZ18_MIN && $m <= AZ18_MAX) ? $m : null;
}
/** lief DIESE Anmeldung mit zweitem Faktor? (wie Darkroom/Ghost18: dr_2fa_reason) – Fehler → nein (Standard AN) */
function az18_has_2fa(array $u): bool {
    try { require_once __DIR__ . '/darkroom.php'; return dr_2fa_reason($u, true) === ''; } catch (Throwable $e) { return false; }
}
/** wirksame Minuten für dieses Konto (0 = aus) */
function az18_minutes(array $u): int {
    $s = az18_stored((int)($u['id'] ?? 0));
    if ($s !== null) return $s;
    return az18_has_2fa($u) ? 0 : AZ18_DEFAULT;
}
/** Eingabe prüfen: 'aus'/'0' → 0, sonst ganze Minuten 30–300. Wirft InvalidArgumentException. */
function az18_parse($v): int {
    $v = trim((string)$v);
    if ($v === 'aus' || $v === '0') return 0;
    if (!preg_match('/^\d{1,3}$/', $v) || (int)$v < AZ18_MIN || (int)$v > AZ18_MAX) throw new InvalidArgumentException('Bitte 30 Minuten bis 5 Stunden wählen – oder „aus“.');
    return (int)$v;
}
/** speichern; AUS nur mit Bestätigung der Warnung. Protokoll: 18+-Protokoll. Die Uhr dieser Sitzung beginnt neu. */
function az18_set(array $u, $value, bool $confirmed): int {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0) throw new InvalidArgumentException('Bitte anmelden.');
    $min = az18_parse($value);
    $old = az18_minutes(user_load($uid) ?: $u);
    if ($min === 0 && !$confirmed) throw new InvalidArgumentException('Zum Ausschalten bitte die Warnung bestätigen: ' . AZ18_WARN);
    set_setting(az18_key($uid), json_encode(['min' => $min, 'at' => az18_now()]));
    if (az18_session_uid() === $uid) { $st = &az18_state($uid); if (empty($st['lock'])) $st['t'] = az18_now(); }
    az18_log($min === 0 ? 'ausgeschaltet (Warnung bestätigt)' : 'eingestellt', $u, ($old === 0 ? 'aus' : $old . ' min') . ' → ' . ($min === 0 ? 'aus' : $min . ' min'), $min === 0 ? 'warn' : 'info');
    return $min;
}

function az18_log(string $action, ?array $u, string $detail = '', string $level = 'info'): void {
    try {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('18+-Auszeit: ' . $action, ['actor_id' => isset($u['id']) ? (int)$u['id'] : null, 'actor' => (string)($u['username'] ?? 'unbekannt'), 'detail' => $detail, 'level' => $level]);
    } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}

// ---------------------------------------------------------------- Zustand der Sitzung

function az18_session_uid(): int {
    if (session_status() !== PHP_SESSION_ACTIVE) return 0;
    return (int)($_SESSION['auth']['uid'] ?? 0);
}
/** Zustand dieser Sitzung (neu bei anderem Konto / anderer Anmeldung): t = letzte 18+-Aktivität (Start: Anmeldung), lock, p = letzter Ping */
function &az18_state(int $uid): array {
    $sid = (string)($_SESSION['auth']['sid'] ?? '');
    $st = $_SESSION['az18'] ?? null;
    if (!is_array($st) || (int)($st['uid'] ?? 0) !== $uid || (string)($st['sid'] ?? '') !== $sid) {
        $since = (int)($_SESSION['auth']['since'] ?? 0);
        $_SESSION['az18'] = ['uid' => $uid, 'sid' => $sid, 't' => $since > 0 ? min($since, az18_now()) : az18_now(), 'lock' => 0, 'at' => 0, 'p' => 0, 'tries' => 0, 'try_at' => 0];
    }
    return $_SESSION['az18'];
}
/** jetzt sperren (Ablauf oder Browser-Timer) */
function az18_lock(array $u, string $why): void {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0 || az18_session_uid() !== $uid) return;
    $st = &az18_state($uid);
    if (!empty($st['lock'])) return;
    $st['lock'] = 1; $st['at'] = az18_now(); $st['tries'] = 0;
    az18_log('gesperrt', $u, $why);
}

/**
 * Stand auswerten (und bei Ablauf sperren). $activity = diese Anfrage zählt als 18+-Aktivität (nur wenn nicht gesperrt).
 * → ['applies' (Sitzung dieses Kontos), 'locked', 'min' (0 = aus), 'left' (Sekunden bis zur Sperre, 0 bei aus/gesperrt)]
 */
function az18_eval(?array $u, bool $activity = false): array {
    $out = ['applies' => false, 'locked' => false, 'min' => 0, 'left' => 0];
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0 || az18_session_uid() !== $uid) return $out;
    $full = isset($u['totp_secret']) ? $u : (user_load($uid) ?: $u);
    $min = az18_minutes($full);
    $st = &az18_state($uid);
    $now = az18_now();
    if (empty($st['lock']) && $min > 0 && $now - (int)$st['t'] > $min * 60) az18_lock($full, 'Ablauf nach ' . $min . ' min ohne Aktivität');
    if (empty($st['lock']) && $activity) $st['t'] = $now;
    $locked = !empty($st['lock']);
    return ['applies' => true, 'locked' => $locked, 'min' => $min, 'left' => !$locked && $min > 0 ? max(0, $min * 60 - ($now - (int)$st['t'])) : 0];
}
/**
 * Ist 18+ für dieses Konto in DIESER Sitzung gesperrt? – Einhängepunkt in v18_allowed / g18_gate_base / nxweb_who.
 * Nur für das Konto der laufenden Sitzung (andere Konten, Bot, App-Token, CLI ohne Sitzung: nie). Fehler → gesperrt (fail closed).
 */
function az18_blocked(int $uid): bool {
    try {
        if ($uid <= 0 || az18_session_uid() !== $uid) return false;
        $st = &az18_state($uid);
        if (!empty($st['lock'])) return true;
        if (az18_now() - (int)$st['t'] <= AZ18_MIN * 60) return false;   // schneller Weg: kürzeste Einstellung noch nicht erreicht
        return az18_eval(user_load($uid) ?: ['id' => $uid])['locked'];
    } catch (Throwable $e) {
        error_log('auszeit18: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return true;
    }
}

// ---------------------------------------------------------------- Wieder öffnen (nur mit Passwort)

function az18_throttle(array $full): string {
    $st = $_SESSION['az18'] ?? [];
    if ((int)($st['tries'] ?? 0) >= AZ18_MAX_TRIES && az18_now() - (int)($st['try_at'] ?? 0) < AZ18_TRY_PAUSE) return 'Zu viele Fehlversuche – bitte 15 Minuten warten (oder abmelden).';
    if (auth_locked_seconds() > 0 || auth_account_wait((string)$full['username']) > 0) return 'Zu viele Fehlversuche – bitte warten.';
    return '';
}
/** hat das Konto ein eigenes Passwort? (reine Discord-/Passkey-Konten nicht) */
function az18_has_password(array $full): bool {
    return (string)($full['password_hash'] ?? '') !== '' && (int)($full['pw_set'] ?? 1) !== 0;
}
/** mit dem Passwort wieder öffnen. Wirft InvalidArgumentException (Grund). */
function az18_reopen(array $u, string $pass): void {
    $uid = (int)($u['id'] ?? 0);
    $full = $uid > 0 ? user_load($uid) : null;
    if (!$full || az18_session_uid() !== $uid) throw new InvalidArgumentException('Bitte anmelden.');
    $st = &az18_state($uid);
    if (empty($st['lock'])) return;   // schon offen
    if (($t = az18_throttle($full)) !== '') throw new InvalidArgumentException($t);
    if (!az18_has_password($full)) throw new InvalidArgumentException('Dein Konto hat kein eigenes Passwort – bitte abmelden und neu anmelden.');
    if ($pass === '' || !password_verify($pass, (string)$full['password_hash'])) {
        $st['tries'] = (int)($st['tries'] ?? 0) + 1; $st['try_at'] = az18_now();
        auth_register_fail(); auth_account_fail((string)$full['username'], $full);   // zählt in die Login-Bremse (je IP und je Konto)
        az18_log('Wieder öffnen fehlgeschlagen', $full, 'Passwort falsch (Versuch ' . (int)$st['tries'] . ')', 'security');
        throw new InvalidArgumentException('Passwort falsch.');
    }
    auth_account_clear((string)$full['username']);
    $st['lock'] = 0; $st['at'] = 0; $st['tries'] = 0; $st['t'] = az18_now();
    az18_log('wieder geöffnet', $full, 'Passwort');
}

// ---------------------------------------------------------------- „Ich bin aktiv“ (nur aus echter Interaktion)

/** → [HTTP-Code, Antwort]. Gedrosselt: höchstens einmal je AZ18_PING_GAP Sekunden (sonst 429, zählt nicht). */
function az18_ping(array $u): array {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0 || az18_session_uid() !== $uid) return [403, ['ok' => false]];
    $st = &az18_state($uid);
    $now = az18_now();
    if (empty($st['lock']) && $now - (int)($st['p'] ?? 0) < AZ18_PING_GAP) {
        $e = az18_eval($u);
        return [429, ['ok' => false, 'throttled' => true, 'locked' => $e['locked'], 'left' => $e['left'], 'min' => $e['min']]];
    }
    $e = az18_eval($u, true);
    if (!$e['locked']) $st['p'] = $now;
    return [$e['locked'] ? 403 : 200, ['ok' => !$e['locked'], 'locked' => $e['locked'], 'left' => $e['left'], 'min' => $e['min']]];
}

// ---------------------------------------------------------------- Durchsetzen (aus current_user)

function az18_script(): string { return basename((string)($_SERVER['SCRIPT_NAME'] ?? '')); }
/** gehört diese Anfrage zu einer 18+-Seite? (gemischte Seiten: nur ihr 18+-Teil; medien.php meldet seinen NSFW-Modus über az18_mark) */
function az18_is_adult_request(): bool {
    $s = az18_script();
    if (in_array($s, AZ18_SCRIPTS, true)) return true;
    if ($s === 'antrag.php' && (string)($_GET['kat'] ?? $_POST['kat'] ?? '') === 'pp') return true;
    return false;
}
function az18_wants_json(): bool {
    return ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty' || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
        || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false || isset($_SERVER['HTTP_X_REQUESTED_WITH']);
}
/** echte Aktivität? Nur Seitenaufrufe und abgeschickte Formulare (Navigation) – nie fetch/XHR im Hintergrund */
function az18_is_activity(): bool {
    $mode = (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
    if ($mode !== '') return $mode === 'navigate';
    return !az18_wants_json();
}
/** darf trotz Sperre durch? Nur, was 18+ ABSCHALTET: Ein-Klick-Privat */
function az18_exempt(): bool {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return false;
    if (az18_script() === 'daten18.php') {
        require_once __DIR__ . '/adult94.php';
        return in_array((string)($_POST['action'] ?? ''), [A94_PRIVATE_ON_ACT, 'private_on'], true);
    }
    return false;
}
/** Antwort bei Sperre: Seite → 303 Startseite, Skript → 403 JSON. Nie 18+-Inhalt. */
function az18_deny(): void {
    $json = az18_wants_json() || (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate') !== 'navigate');
    $code = $json ? 403 : 303;
    $body = $json ? (string)json_encode(['ok' => false, 'why' => 'auszeit', 'locked' => true, 'error' => AZ18_LOCKED_TEXT], JSON_UNESCAPED_UNICODE) : '';
    if (!empty($GLOBALS['__az18_test'])) { $GLOBALS['__az18_out'] = ['code' => $code, 'location' => $json ? '' : 'index.php', 'body' => $body]; throw new Az18Exit('az18'); }
    while (ob_get_level() > 0 && @ob_end_clean()) { /* nichts von der Seite ausgeben */ }
    http_response_code($code);
    header('Cache-Control: no-store');
    if ($json) { header('Content-Type: application/json; charset=utf-8'); echo $body; }
    else header('Location: index.php', true, 303);
    exit;
}
/** aus current_user(): 18+-Seite + gesperrt (oder jetzt abgelaufen) → weg; sonst zählt ein Seitenaufruf als Aktivität */
function az18_enforce(?array $u): void {
    static $busy = false;
    if ($busy || !$u || empty($u['id'])) return;
    if (PHP_SAPI === 'cli' && empty($GLOBALS['__az18_test'])) return;
    if (!az18_is_adult_request()) return;
    $busy = true;
    try {
        $GLOBALS['__az18_page'] = true;
        $st = az18_eval($u, az18_is_activity());
        if ($st['locked'] && !az18_exempt()) az18_deny();
    } finally { $busy = false; }
}
/** gemischte Seite meldet: dieser Aufruf zeigt 18+ (medien.php im NSFW-Modus) → Aktivität + Browser-Timer; gesperrt → weg */
function az18_mark(?array $u): void {
    if (!$u || empty($u['id'])) return;
    $GLOBALS['__az18_page'] = true;
    $st = az18_eval($u, az18_is_activity());
    if ($st['locked']) az18_deny();
}

// ---------------------------------------------------------------- Browser-Timer (assets/js/auszeit18.js, kein Inline-Skript)

/** Script-Tag mit data-Attributen – nur auf 18+-Seiten mit eingeschalteter Auszeit, sonst '' */
function az18_script_tag(): string {
    if (empty($GLOBALS['__az18_page']) || !function_exists('current_user')) return '';
    $u = current_user();
    if (!$u) return '';
    $st = az18_eval($u);
    if (!$st['applies'] || $st['min'] <= 0) return '';
    $tok = function_exists('csrf_token') ? csrf_token() : '';
    $v = (int)@filemtime(dirname(__DIR__, 2) . '/assets/js/auszeit18.js');
    return '<script src="assets/js/auszeit18.js?v=' . $v . '" defer data-az18 data-min="' . (int)$st['min'] . '" data-left="' . (int)$st['left']
        . '" data-locked="' . ($st['locked'] ? '1' : '0') . '" data-csrf="' . htmlspecialchars($tok, ENT_QUOTES) . '"></script>';
}

// ---------------------------------------------------------------- Ansichten

/** Karte für daten18.php (4er-Raster, sz-m) */
function az18_settings_card(array $u): string {
    $uid = (int)$u['id'];
    $full = user_load($uid) ?: $u;
    $min = az18_minutes($full);
    $tfa = az18_has_2fa($full);
    $stored = az18_stored($uid) !== null;
    $opt = '';
    foreach (AZ18_CHOICES as $c) $opt .= '<option value="' . $c . '"' . ($min === $c ? ' selected' : '') . '>' . ($c < 60 ? $c . ' Minuten' : ($c % 60 ? intdiv($c, 60) . ' Std. ' . ($c % 60) . ' Min.' : intdiv($c, 60) . ($c === 60 ? ' Stunde' : ' Stunden'))) . '</option>';
    if ($min > 0 && !in_array($min, AZ18_CHOICES, true)) $opt = '<option value="' . $min . '" selected>' . $min . ' Minuten</option>' . $opt;
    $opt .= '<option value="aus"' . ($min === 0 ? ' selected' : '') . '>Aus</option>';
    $state = $min > 0 ? 'An – nach ' . $min . ' Minuten ohne Aktivität' : 'Aus';
    $hint = $tfa ? 'Deine Anmeldung lief mit Zwei-Faktor – die Auszeit ist für dich freiwillig' . ($stored ? '' : ' (Standard: aus)') . '.'
                 : 'Ohne Zwei-Faktor-Anmeldung ist die Auszeit standardmäßig an (30 Minuten).';
    return '<section class="a94-card sz-xl" id="auszeit"><h2>⏱ 18+-Auszeit (Kinderschutz)</h2>'
        . '<p class="a94-muted">Ohne Aktivität (Klicken, Tippen, Scrollen, Tastatur, Touch) auf 18+-Seiten geht es nach der eingestellten Zeit automatisch zur Startseite, und 18+ ist in dieser Anmeldung gesperrt – wieder öffnen nur mit deinem Passwort. ' . e($hint) . '</p>'
        . '<p class="a94-muted"><b>Gerade:</b> ' . e($state) . '</p>'
        . '<form method="post" action="daten18.php#auszeit"><input type="hidden" name="action" value="az18_set">'
        . '<div class="a94-row"><label for="az18-min">Sperren nach</label><select id="az18-min" name="az18_min">' . $opt . '</select></div>'
        . '<label class="a94-check"><input type="checkbox" name="az18_ok" value="1"> <span>Nur beim Ausschalten nötig: ' . e(AZ18_WARN) . '</span></label>'
        . '<div class="a94-row"><button class="btn">Speichern</button></div></form></section>';
}
/** Hinweis für „Mein Bereich“, solange gesperrt (sonst '') – neutral, nur ein Link */
function az18_me_hint(?array $u): string {
    if (!$u || empty($u['id']) || !az18_blocked((int)$u['id'])) return '';
    return '<div class="me-card">🔒 Nach Inaktivität gesperrt. <a href="auszeit18.php">Wieder öffnen</a> (mit deinem Passwort).</div>';
}
