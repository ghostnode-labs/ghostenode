<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostTranslate (uebersetzer.php): übersetzt nur, was jemand bewusst abschickt. Eigene Umsetzung; gelesen, nichts übernommen:
 * DeepL-Doku (developers.deepl.com: getting-started/auth, translate/request-translation, usage-and-quota, resources/usage-limits) und
 * LibreTranslate (docs.libretranslate.com/guides/api_usage, libretranslate/app.py + language.py, AGPL-3.0, läuft als eigener Dienst).
 *
 * Anbieter: 'libre' = LibreTranslate auf dem eigenen Server (GN_LIBRETRANSLATE_URL, nur http://127.0.0.1:<Port>), 'deepl' = zentraler
 * Schlüssel (GN_DEEPL_KEY), 'own' = eigener DeepL-Schlüssel der Person (translate.php). Adresse und zentraler Schlüssel kommen nur aus der
 * Server-Umgebung bzw. /etc/ghostnode/translate.env – nie aus Datenbank oder Formular, nie in HTML oder Protokoll.
 * Kostenbremse: Zeichen werden VOR dem Aufruf mit einer bedingten UPDATE-Anweisung reserviert (sicher bei gleichzeitigen Anfragen) und bei
 * Fehlern zurückgebucht. Der eigene Schlüssel zählt nicht mit. Zwischenspeicher: HMAC der Anfrage → verschlüsseltes Ergebnis, 7 Tage.
 * Keine Texte in Protokollen, kein Verlauf. Test-Haken: $GLOBALS['__tr_http'], $GLOBALS['__gt_env'], $GLOBALS['__gt_now'].
 */
require_once __DIR__ . '/translate.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';

const GT_ENV_FILE = '/etc/ghostnode/translate.env';
const GT_MAX_TEXT = 5000;
const GT_MONTH_DEFAULT = 400000;
const GT_DAY_DEFAULT = 10000;
const GT_CACHE_DAYS = 7;
const GT_TZ = 'Europe/Berlin';
/** Zielsprachen mit Anrede-Stufen bei DeepL (für den Hinweis in der Oberfläche; gesendet wird immer prefer_*, also nie ein Fehler) */
const GT_FORMAL = ['DE', 'FR', 'IT', 'ES', 'NL', 'PL', 'PT-BR', 'RU', 'JA'];

class GtError extends RuntimeException {}

function gt_now(): int { return (int)($GLOBALS['__gt_now'] ?? time()); }
function gt_period(string $kind): string {
    return (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone(GT_TZ))->format($kind === 'month' ? 'Y-m' : 'Y-m-d');
}

/** → ['libre' => 'http://127.0.0.1:Port' | '', 'deepl' => Schlüssel | ''] */
function gt_env(): array {
    $v = ['GN_LIBRETRANSLATE_URL' => '', 'GN_DEEPL_KEY' => ''];
    if (isset($GLOBALS['__gt_env'])) $v = array_merge($v, $GLOBALS['__gt_env']);
    else {
        foreach ($v as $k => $_) $v[$k] = (string)($_SERVER[$k] ?? '') ?: (string)getenv($k);
        $f = (string)(getenv('GN_TRANSLATE_ENV') ?: GT_ENV_FILE);
        if (@is_file($f) && @is_readable($f)) foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line)   // Format NAME='wert' – gelesen, nie ausgeführt
            if (preg_match("/^(GN_LIBRETRANSLATE_URL|GN_DEEPL_KEY)='([^']*)'$/", $line, $m) && $v[$m[1]] === '') $v[$m[1]] = $m[2];
    }
    $url = trim((string)$v['GN_LIBRETRANSLATE_URL']);
    $key = trim((string)$v['GN_DEEPL_KEY']);
    return ['libre' => preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{1,4})/?$~D', $url, $m) && (int)$m[1] <= 65535 ? rtrim($url, '/') : '',
            'deepl' => preg_match('/^[\w:.\-]{20,120}$/D', $key) ? $key : ''];
}

// ---------------------------------------------------------------- Einstellungen und Rechte

function gt_enabled(): bool { return setting('ghosttranslate_on', '1') === '1'; }
function gt_cache_on(): bool { return setting('ghosttranslate_cache', '1') === '1' && function_exists('openssl_encrypt'); }
function gt_limit(string $kind): int {
    $v = setting('ghosttranslate_' . $kind, '');
    return preg_match('/^\d{1,9}$/', $v) ? (int)$v : ($kind === 'month' ? GT_MONTH_DEFAULT : GT_DAY_DEFAULT);
}
/** darf übersetzen: eigenes Konto mit ghosttranslate.use – nie Gäste, nie „Ansicht als Rolle“ */
function gt_may(?array $u): bool {
    return $u && !empty($u['id']) && empty($u['preview']) && in_array('ghosttranslate.use', (array)($u['permissions'] ?? []), true);
}

/** Einstellungen der Zentrale (Recht und 2FA prüft der Aufrufer, inc/admin/ghosttranslate_tab.php) */
function gt_settings_save(array $in): string {
    foreach (['month' => [0, 100000000], 'day' => [0, 10000000]] as $k => [$min, $max]) {
        $v = trim((string)($in[$k] ?? ''));
        if (!preg_match('/^\d{1,9}$/', $v) || (int)$v < $min || (int)$v > $max) throw new GtError(($k === 'month' ? 'Monatsgrenze' : 'Tagesgrenze') . ': Zahl von ' . $min . ' bis ' . $max . '.');
    }
    set_setting('ghosttranslate_month', (string)(int)$in['month']);
    set_setting('ghosttranslate_day', (string)(int)$in['day']);
    set_setting('ghosttranslate_on', !empty($in['on']) ? '1' : '0');
    set_setting('ghosttranslate_cache', !empty($in['cache']) ? '1' : '0');
    if (empty($in['cache'])) site_db()->exec('DELETE FROM gt_cache');
    audit('GhostTranslate: Einstellungen', 'an: ' . (gt_enabled() ? 'ja' : 'nein') . ', Monat ' . gt_limit('month') . ', Tag ' . gt_limit('day') . ', Zwischenspeicher: ' . (gt_cache_on() ? 'ja' : 'nein'));
    return 'Einstellungen gespeichert.';
}

// ---------------------------------------------------------------- Anbieter und Sprachen

/** eigener DeepL-Schlüssel der Person ('' = keiner) */
function gt_own_key(int $uid): string {
    try { return (string)(tr_keys($uid)['deepl'] ?? ''); } catch (Throwable $e) { return ''; }
}
/** Anbieter in der Reihenfolge der Vorauswahl → [Schlüssel => Name] */
function gt_providers(int $uid): array {
    $env = gt_env(); $out = [];
    if ($env['libre'] !== '') $out['libre'] = 'GhostNode-Server (LibreTranslate)';
    if ($env['deepl'] !== '') $out['deepl'] = 'DeepL (GhostNode)';
    if (gt_own_key($uid) !== '') $out['own'] = 'DeepL (dein Schlüssel)';
    return $out;
}
/** geht der Text bei diesem Anbieter an den kostenlosen DeepL-Tarif? (dessen Bedingungen: keine personenbezogenen Daten) */
function gt_free_tier(string $provider, int $uid): bool {
    $key = $provider === 'deepl' ? gt_env()['deepl'] : ($provider === 'own' ? gt_own_key($uid) : '');
    return $key !== '' && tr_deepl_free($key);
}
/** Zielsprachen wie im VRC-Nexus-Übersetzer (TR_LANGS) → [Code => Name] */
function gt_targets(): array { return array_map(fn($l) => $l[1], TR_LANGS); }
/** Quellsprachen: die Grundsprachen davon (ohne Varianten) → [Code => Name] */
function gt_sources(): array {
    $out = [];
    foreach (TR_LANGS as $code => [, $name]) {
        $base = explode('-', $code)[0];
        if (!isset($out[$base])) $out[$base] = trim((string)preg_replace('/\s*\(.*\)$/', '', $name));
    }
    return $out;
}
/** Sprachkennung für LibreTranslate (libretranslate/language.py: zh-Hans, zh-Hant, pt-BR, nb) */
function gt_libre_code(string $code): string {
    return ['ZH' => 'zh-Hans', 'ZH-HANS' => 'zh-Hans', 'ZH-HANT' => 'zh-Hant', 'PT-BR' => 'pt-BR', 'EN-US' => 'en', 'EN-GB' => 'en'][$code] ?? strtolower($code);
}

function gt_libre(string $base, string $text, string $target, string $source): array {
    $body = ['q' => $text, 'source' => $source === '' ? 'auto' : gt_libre_code($source), 'target' => gt_libre_code($target), 'format' => 'text'];
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    $json = json_encode($body, JSON_UNESCAPED_UNICODE);
    if (isset($GLOBALS['__tr_http'])) [$code, $raw] = $GLOBALS['__tr_http']($base . '/translate', $headers, $json);
    else {
        $ch = curl_init($base . '/translate');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $json]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }
    if ($raw === false) throw new RuntimeException('LibreTranslate nicht erreichbar', 0);
    $d = json_decode((string)$raw, true);
    if ($code !== 200 || !is_array($d) || !is_string($d['translatedText'] ?? null)) throw new RuntimeException('LibreTranslate: Fehler', $code);
    return ['text' => $d['translatedText'], 'detected' => strtoupper((string)($d['detectedLanguage']['language'] ?? ''))];
}

// ---------------------------------------------------------------- Kontingent

/** bucht $n Zeichen, wenn sie noch unter $max passen – eine bedingte Anweisung, daher auch bei gleichzeitigen Anfragen dicht */
function gt_take(string $scope, string $period, int $n, int $max): bool {
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO gt_usage (scope, period, chars) VALUES (?, ?, 0)')->execute([$scope, $period]);
    // „chars <= ? - ?“ statt „chars + ? <= ?“: gebundene Werte sind für SQLite Text, und eine Zahl ist dort immer kleiner als Text
    $st = $db->prepare('UPDATE gt_usage SET chars = chars + ? WHERE scope = ? AND period = ? AND chars <= ? - ?');
    $st->execute([$n, $scope, $period, $max, $n]);
    return $st->rowCount() === 1;
}
function gt_give(string $scope, string $period, int $n): void {
    site_db()->prepare('UPDATE gt_usage SET chars = CASE WHEN chars >= ? THEN chars - ? ELSE 0 END WHERE scope = ? AND period = ?')->execute([$n, $n, $scope, $period]);
}
function gt_used(string $scope, string $period): int {
    $st = site_db()->prepare('SELECT chars FROM gt_usage WHERE scope = ? AND period = ?'); $st->execute([$scope, $period]);
    $v = (int)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** → ['day_left', 'month_left', 'left'] für diese Person (gemeinsames Kontingent) */
function gt_quota(int $uid): array {
    $d = max(0, gt_limit('day') - gt_used('u' . $uid, gt_period('day')));
    $m = max(0, gt_limit('month') - gt_used('all', gt_period('month')));
    return ['day_left' => $d, 'month_left' => $m, 'left' => min($d, $m)];
}
/** Reserviert Tag (Person) und Monat (alle) → Rückbuch-Funktion; wirft GtError, wenn eine Grenze erreicht ist */
function gt_reserve(int $uid, int $n): callable {
    $day = gt_period('day'); $month = gt_period('month'); $u = 'u' . $uid;
    if (!gt_take($u, $day, $n, gt_limit('day'))) throw new GtError('Dein Tageskontingent reicht dafür nicht mehr. Morgen geht es weiter.');
    if (!gt_take('all', $month, $n, gt_limit('month'))) { gt_give($u, $day, $n); throw new GtError('Das gemeinsame Monatskontingent ist aufgebraucht.'); }
    return function () use ($u, $day, $month, $n) { gt_give($u, $day, $n); gt_give('all', $month, $n); };
}

// ---------------------------------------------------------------- Zwischenspeicher und Aufräumen

/** Schlüssel des Zwischenspeichers: je Person und Anfrage, ohne Rückschluss auf den Text */
function gt_cache_key(int $uid, string $provider, string $source, string $target, string $formality, string $text): string {
    return hash_hmac('sha256', implode("\0", [(string)$uid, $provider, $source, $target, $formality, $text]), crypto_key('ghosttranslate_mac'));
}
function gt_cache_get(string $h): ?array {
    $st = site_db()->prepare('SELECT data FROM gt_cache WHERE h = ? AND expires > ?'); $st->execute([$h, gt_now()]);
    $v = $st->fetchColumn(); $st->closeCursor();
    if ($v === false) return null;
    $d = crypto_decrypt('ghosttranslate', (string)$v);
    return is_array($d) && isset($d['text']) ? $d : null;
}
function gt_cache_put(string $h, array $r): void {
    $enc = crypto_encrypt('ghosttranslate', ['text' => $r['text'], 'detected' => $r['detected']]);
    if (strpos($enc, 'gcm:') !== 0) return;
    site_db()->prepare('INSERT OR REPLACE INTO gt_cache (h, data, expires) VALUES (?, ?, ?)')->execute([$h, $enc, gt_now() + GT_CACHE_DAYS * 86400]);
}
/** abgelaufene Einträge und alte Zähler entfernen */
function gt_purge(): void {
    $db = site_db();
    $db->prepare('DELETE FROM gt_cache WHERE expires <= ?')->execute([gt_now()]);
    $old = fn(string $mod, string $fmt) => (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone(GT_TZ))->modify($mod)->format($fmt);
    $db->prepare("DELETE FROM gt_usage WHERE scope <> 'all' AND period < ?")->execute([$old('-40 days', 'Y-m-d')]);
    $db->prepare("DELETE FROM gt_usage WHERE scope = 'all' AND period < ?")->execute([$old('-13 months', 'Y-m')]);
}
function gt_delete_user(int $uid): void {
    site_db()->prepare('DELETE FROM gt_usage WHERE scope = ?')->execute(['u' . $uid]);
}
function gt_export_user(int $uid): array {
    $st = site_db()->prepare('SELECT period, chars FROM gt_usage WHERE scope = ? ORDER BY period'); $st->execute(['u' . $uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Übersetzen

/**
 * $in: text, source ('' = erkennen), target, formality ('', 'more', 'less'), provider ('' = Vorauswahl)
 * → ['text', 'detected', 'target', 'provider', 'cached']. Wirft GtError mit einer Meldung für die Person (ohne Text und Schlüssel).
 */
function gt_translate(?array $u, array $in): array {
    if (!gt_may($u)) throw new GtError('Dafür fehlt deinem Konto das Recht „GhostTranslate“.');
    if (!gt_enabled()) throw new GtError('GhostTranslate ist gerade ausgeschaltet.');
    $uid = (int)$u['id'];
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $text = str_replace("\r\n", "\n", $s('text'));
    if (!mb_check_encoding($text, 'UTF-8') || trim($text) === '') throw new GtError('Bitte einen Text eingeben.');
    $n = mb_strlen($text);
    if ($n > GT_MAX_TEXT) throw new GtError('Der Text ist zu lang (höchstens ' . GT_MAX_TEXT . ' Zeichen).');
    $source = $s('source'); $target = $s('target'); $formality = $s('formality');
    if ($source !== '' && !isset(gt_sources()[$source])) throw new GtError('Unbekannte Ausgangssprache.');
    if (!isset(TR_LANGS[$target])) throw new GtError('Bitte eine Zielsprache wählen.');
    if (!in_array($formality, ['', 'more', 'less'], true)) $formality = '';
    $list = gt_providers($uid);
    if (!$list) throw new GtError('Noch ist kein Übersetzer eingerichtet. Du kannst deinen eigenen DeepL-Schlüssel eintragen.');
    $provider = $s('provider') !== '' ? $s('provider') : (string)array_key_first($list);
    if (!isset($list[$provider])) throw new GtError('Dieser Anbieter steht gerade nicht zur Verfügung.');
    if ($provider === 'libre') $formality = '';   // LibreTranslate kennt keine Anrede

    ignore_user_abort(true);
    if (random_int(1, 50) === 1) gt_purge();
    $h = gt_cache_on() ? gt_cache_key($uid, $provider, $source, $target, $formality, $text) : '';
    if ($h !== '' && ($c = gt_cache_get($h))) return ['text' => (string)$c['text'], 'detected' => (string)$c['detected'], 'target' => $target, 'provider' => $provider, 'cached' => true];

    $refund = $provider === 'own' ? null : gt_reserve($uid, $n);
    try {
        $env = gt_env();
        $r = $provider === 'libre' ? gt_libre($env['libre'], $text, $target, $source)
            : tr_deepl($provider === 'own' ? gt_own_key($uid) : $env['deepl'], $text, $target, $source, $formality);
        if ($r['text'] === '') throw new RuntimeException('leere Antwort', 0);
    } catch (Throwable $e) {
        if ($refund) $refund();
        // nur Anbieter und Status protokollieren – nie Text, Schlüssel oder Antwort
        error_log('ghosttranslate: ' . $provider . ' Fehler ' . (int)$e->getCode() . ' (' . get_class($e) . ')');
        throw new GtError(gt_error_text($provider, (int)$e->getCode()));
    }
    if ($h !== '') gt_cache_put($h, $r);
    return ['text' => $r['text'], 'detected' => $r['detected'], 'target' => $target, 'provider' => $provider, 'cached' => false];
}

function gt_error_text(string $provider, int $code): string {
    if ($code === 429) return 'Der Übersetzer bekommt gerade zu viele Anfragen – bitte kurz warten.';
    if ($code === 456) return $provider === 'own' ? 'Das Kontingent deines DeepL-Schlüssels ist aufgebraucht.' : 'Das DeepL-Kontingent von GhostNode ist aufgebraucht.';
    if ($code === 401 || $code === 403) return $provider === 'own' ? 'DeepL lehnt deinen Schlüssel ab.' : 'Der Übersetzer ist falsch eingerichtet – bitte sag dem Team Bescheid.';
    if ($code === 400 && $provider === 'libre') return 'Diese Sprachkombination kann der GhostNode-Server nicht übersetzen.';
    return 'Die Übersetzung hat nicht geklappt. Bitte versuch es später noch einmal.';
}

/** DeepL-Nutzung des Schlüssels (GET /v2/usage) → ['count', 'limit'] oder null. Nur für die Zentrale bzw. den eigenen Schlüssel. */
function gt_deepl_usage(string $key): ?array {
    if ($key === '') return null;
    $url = tr_deepl_base($key) . '/v2/usage';
    $headers = ['Authorization: DeepL-Auth-Key ' . $key, 'Accept: application/json'];
    if (isset($GLOBALS['__tr_http'])) [$code, $raw] = $GLOBALS['__tr_http']($url, $headers, '');
    else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (getenv('NEXUS_TR_TEST') ? CURLPROTO_HTTP : 0), CURLOPT_FOLLOWLOCATION => false]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }
    $d = $raw === false ? null : json_decode((string)$raw, true);
    return $code === 200 && is_array($d) && isset($d['character_count'], $d['character_limit']) ? ['count' => (int)$d['character_count'], 'limit' => (int)$d['character_limit']] : null;
}
