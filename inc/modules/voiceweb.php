<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostVoice Web – Etappe 3 (Prototyp, docs/ghostcommunity-plan.md Abschnitt 2): Sprachraum im Browser über die Brücke
 * server/voiceweb/ (Dienst ghostnode-voiceweb, wss://voiceweb.<domain>/ws). Ein Kanal, Push-to-Talk, kein Passwort im Browser.
 *
 * Ablauf:
 *   1. community.php (POST act=voiceweb_token, Sitzung + CSRF + Recht community.use) → vw_issue(): Einmal-Token „gnw1“,
 *      60 s gültig, gebunden an Konto (uid), Kanal (ch = voice_channels.id, mch = Mumble-Kanal) und die Brücke (aud = ihr Hostname).
 *      Gespeichert wird nur SHA-256(jti) in voiceweb_tokens – nie das Token.
 *   2. Der Browser gibt es der Brücke (erste WebSocket-Nachricht). Die Brücke prüft Signatur/Ablauf/aud selbst und löst es ein:
 *      POST api.php?r=voice/web/redeem (Server zu Server, Signatur mit GN_VOICEWEB_REDEEM_SECRET, nur erlaubte Adressen wie voice/sync).
 *      vw_redeem() markiert das Token atomar als benutzt (Wiederverwendung → abgelehnt), prüft Konto, Bann, Recht, Not-Aus,
 *      Wartung und Kanal ERNEUT und stellt mit vo_issue() ein normales Mumble-Einmal-Token (gnv1) aus – gleiche Gruppen/ACL/Panik
 *      wie in der App, kein zweites Rechtesystem. Das gnv1 geht nur an die Brücke, nie an den Browser.
 *   3. POST api.php?r=voice/web/check (alle 10 s von der Brücke; Webseite 3× nicht erreichbar → Brücke trennt alle): welche verbundenen Konten getrennt werden müssen.
 * Geheimnisse nur aus der Umgebung (PHP-FPM-Pool, vom Root-Skript aus /etc/ghostnode/voiceweb.env) oder data/keys/voiceweb.json.
 * 18+ gibt es hier nie: 18+-Kanäle sind ausgeschlossen, Not-Aus sperrt Voice-Web ganz.
 */
require_once __DIR__ . '/voice.php';

const VW_SCHEMA = '1';
const VW_TTL = 60;                       // Sekunden, die ein Browser-Token gilt
const VW_SECRET_ENV = ['token' => 'GN_VOICEWEB_TOKEN_SECRET', 'redeem' => 'GN_VOICEWEB_REDEEM_SECRET'];

class VwError extends WaError {}

function vw_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('voiceweb_schema', '0') === VW_SCHEMA && in_array('voiceweb_tokens', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS voiceweb_tokens (jti_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, channel_id INTEGER NOT NULL DEFAULT 0,
        created INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, used_at INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voiceweb_tokens_exp ON voiceweb_tokens (expires)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_voiceweb_tokens_user ON voiceweb_tokens (user_id, created)');
    set_setting('voiceweb_schema', VW_SCHEMA);
}

// ---------------------------------------------------------------- Einstellungen + Geheimnisse

function vw_keys_file(): string { return (string)(getenv('GN_VOICEWEB_KEYS_FILE') ?: DATA_DIR . '/keys/voiceweb.json'); }
function vw_keys_json(): array {
    $f = vw_keys_file();
    if (!is_readable($f)) return [];
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : [];
}
/** Schlüssel 'token' (HMAC der Browser-Tokens) bzw. 'redeem' (Aufrufe der Brücke); zu kurz (< 32) gilt als fehlend */
function vw_secret(string $which): string {
    $v = trim((string)getenv(VW_SECRET_ENV[$which] ?? ''));
    if ($v === '') $v = trim((string)(vw_keys_json()[$which . '_secret'] ?? ''));
    return strlen($v) >= 32 ? $v : '';
}
/** Adresse der Brücke für den Browser: wss://HOST[/PFAD] (Root-Skript: GN_VOICEWEB_URL) */
function vw_url(): string {
    $u = trim((string)(getenv('GN_VOICEWEB_URL') ?: (vw_keys_json()['url'] ?? '')));
    return preg_match('#^wss://[a-z0-9.\-]{1,253}(:\d{1,5})?/[a-z0-9/_\-]{0,60}$#', $u) ? $u : '';
}
/** aud der Tokens = Hostname der Brücke */
function vw_aud(): string { $u = vw_url(); return $u === '' ? '' : strtolower((string)parse_url($u, PHP_URL_HOST)); }
/** Brücke eingerichtet? (Adresse + beide Schlüssel, verschieden) */
function vw_ready(): bool {
    $t = vw_secret('token'); $r = vw_secret('redeem');
    return vw_url() !== '' && $t !== '' && $r !== '' && !hash_equals($t, $r);
}
function vw_enabled(): bool { return setting('voiceweb_enabled', '1') === '1'; }
function vw_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }   // Not-Aus der Webseite (wie upl_panic, nx_panic_on)
function vw_maintenance(): bool { return setting('maintenance', '0') === '1' && maintenance_window_active(); }

// ---------------------------------------------------------------- Token „gnw1“

function vw_token_make(array $payload, string $secret): string {
    $p = vo_b64u((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
    return 'gnw1.' . $p . '.' . vo_b64u(hash_hmac('sha256', 'gnw1.' . $p, $secret, true));
}
/** Prüfung wie in der Brücke (server/voiceweb/lib/token.js): Format, MAC (konstante Zeit), Felder, Ablauf, Empfänger → Payload oder null */
function vw_token_verify(string $tok, string $secret, string $aud, ?int $now = null): ?array {
    if (strlen($secret) < 32 || !preg_match('/^gnw1\.([A-Za-z0-9_-]{16,1000})\.([A-Za-z0-9_-]{43})$/', $tok, $m)) return null;
    if (!hash_equals(vo_b64u(hash_hmac('sha256', 'gnw1.' . $m[1], $secret, true)), $m[2])) return null;
    $p = json_decode(vo_b64u_dec($m[1]), true);
    $now = $now ?? time();
    if (!is_array($p) || ($p['v'] ?? 0) !== 1) return null;
    foreach (['uid' => 1, 'ch' => 1, 'mch' => 0, 'iat' => 0, 'exp' => 0] as $k => $min) if (!is_int($p[$k] ?? null) || $p[$k] < $min) return null;
    if (!is_string($p['jti'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $p['jti'])) return null;
    if ($p['exp'] < $now || $p['iat'] > $now + 30 || $p['exp'] - $p['iat'] > 300) return null;
    if (!is_string($p['aud'] ?? null) || $aud === '' || !hash_equals($aud, $p['aud'])) return null;
    return $p;
}

// ---------------------------------------------------------------- Wer darf?

/**
 * Grund, warum dieses Konto Voice-Web gerade NICHT nutzen darf ('' = darf). $user mit permissions (user_load / current_user).
 * $laufend = Prüfung einer BESTEHENDEN Verbindung (vw_check): Was sich gerade nicht prüfen lässt, trennt nicht; lesbare Gründe trennen immer.
 */
function vw_blocked(?array $user, bool $laufend = false): string {
    if (($why = vw_gate($user, 'community.use', $laufend)) !== '') return $why;
    return vw_enabled() ? '' : 'Der Sprachraum im Browser ist gerade ausgeschaltet.';
}
/** Die Prüfungen, die für jeden Weg in die Sprachräume von außerhalb der App gelten (Browser, Code für Mumble-Programme: voiceext.php) */
function vw_gate(?array $user, string $perm, bool $laufend = false): string {
    if (!$user || empty($user['id'])) return 'Bitte anmelden.';
    if (empty($user['active']) || (function_exists('user_expired') && user_expired($user))) return 'Dein Konto ist gesperrt.';
    $perms = (array)($user['permissions'] ?? []);
    if (!in_array($perm, $perms, true)) return $perm === 'voice.admin' ? 'Dafür fehlt dir das Recht „Sprachräume verwalten“.' : 'Dafür fehlt dir das Recht „GhostCommunity“.';
    try { require_once __DIR__ . '/bans.php'; if (ban_user_banned((int)$user['id'])) return 'Dein Konto ist gesperrt.'; }
    catch (Throwable $e) { if (!$laufend) return 'Sperrliste nicht lesbar – bitte später noch einmal.'; }   // neu: fail closed
    require_once __DIR__ . '/gcvoice.php';
    if (($lock = gv_blocking_lock((int)$user['id'])) && !($laufend && $lock['unreadable'])) return gv_lock_message($lock);
    try {
        require_once __DIR__ . '/ghostid.php';
        $w = gid_viewer($user);   // Dienst-Konten, gesperrte Nexus-Konten → Fehler
        if (!empty($w['vrc_id']) && !empty(nc_sanction((string)$w['vrc_id'])['banned'])) return 'Du bist in der Community gesperrt.';
    } catch (GidError $e) { return gid_msg($e->getMessage()); }
    catch (Throwable $e) { if (!$laufend) return function_exists('gid_msg') ? gid_msg($e->getMessage()) : 'Zugang nicht möglich.'; }
    if (vw_panic()) return 'Der Not-Aus der Webseite ist aktiv – der Sprachraum ist gerade geschlossen.';
    if (vw_maintenance() && !in_array('admin.access', $perms, true)) return 'Wartung – der Sprachraum ist gerade geschlossen.';
    if (!vo_on('enabled')) return 'Die Sprachräume sind gerade ausgeschaltet.';
    return '';
}

/**
 * Kanal für den Browser: $want = 0 → Standard (Einstellung voiceweb_channel oder „GhostNode“), sonst genau dieser Kanal (Etappe 4: Kanalbaum).
 * Immer dieselben Regeln: nicht archiviert, nie 18+ (auch geerbt), am Sprachserver angelegt, und die Kanal-Sicht (ACL) dieses Kontos.
 */
function vw_channel(array $user, int $want = 0): array {
    $all = vo_channels_all(false);
    $explicit = $want > 0;
    if (!$explicit) $want = (int)setting('voiceweb_channel', '0');
    $c = null;
    foreach ($all as $r) if ($want > 0 ? (int)$r['id'] === $want : ($r['kind'] === 'public' && $r['ref'] === 'lobby')) { $c = $r; break; }
    if (!$c || (int)$c['archived'] === 1) throw new VwError($explicit ? 'Diesen Kanal gibt es nicht (mehr).' : 'Der Sprachraum ist noch nicht eingerichtet (kein Kanal).', $explicit ? 404 : 503);
    // Sicht zuerst: für Kanäle ohne Zugang immer dieselbe Antwort – sonst verriete die Fehlermeldung bei frei gewählter ID, ob ein fremder Kanal 18+ oder noch nicht angelegt ist
    $seen = false;
    foreach (vo_channels_for($user, 'self')['channels'] as $v) if ((int)$v['id'] === (int)$c['id']) { $seen = true; break; }
    if (!$seen) throw new VwError('Für diesen Kanal fehlt dir der Zugang.', 403);
    if (vo_is_adult($c, $all)) throw new VwError('Dieser Kanal ist nicht für den Browser freigegeben.', 403);
    if ((int)$c['mumble_id'] < 0) throw new VwError('Der Kanal ist am Sprachserver noch nicht angelegt – bitte später noch einmal.', 503);
    return ['id' => (int)$c['id'], 'mumble_id' => (int)$c['mumble_id'], 'name' => (string)$c['name']];
}

/**
 * Kanalbaum für die Auswahl (Etappe 4): nur Kanäle, die die Webseite DIESER Person freigibt (eigene Sicht „self“, auch für Admins),
 * nie 18+ (auch geerbt), nicht archiviert, am Sprachserver angelegt. Keine Mumble-IDs, keine Gruppen – nur id, Name, Eltern, Sprech-Recht.
 * Die Auswahl ist nur eine Anzeige: vw_issue() prüft den gewählten Kanal beim Ausstellen und vw_redeem() beim Einlösen erneut.
 */
function vw_channels(array $user): array {
    if (!vw_ready()) throw new VwError('Der Sprachraum im Browser ist auf dieser Webseite noch nicht eingerichtet.', 503);
    if (($why = vw_blocked($user)) !== '') throw new VwError($why, 403);
    $def = 0;
    try { $def = vw_channel($user)['id']; } catch (VwError $e) { $def = 0; }
    $rows = [];
    foreach (vo_channels_for($user, 'self')['channels'] as $c) {
        if (!empty($c['adult']) || (int)$c['mumble_id'] < 0) continue;
        $rows[(int)$c['id']] = ['id' => (int)$c['id'], 'parent' => (int)$c['parent'], 'name' => (string)$c['name'], 'can_speak' => (bool)$c['can_speak'], 'default' => (int)$c['id'] === $def];
    }
    // Sammelkanal „Events“ ohne hier wählbaren Raum darunter weglassen (wie in „Wer ist da?“): leer verriete er, dass gerade ein geschützter Raum offen ist
    $all = vo_channels_all(false); $kids = array_flip(array_column($rows, 'parent'));
    foreach (array_keys($rows) as $id) if (($all[$id]['kind'] ?? '') === 'event' && ($all[$id]['ref'] ?? '') === 'root' && !isset($kids[$id])) unset($rows[$id]);
    foreach ($rows as &$r) if ($r['parent'] && !isset($rows[$r['parent']])) $r['parent'] = 0;   // Eltern ausgeblendet → oberste Ebene
    unset($r);
    return ['channels' => array_values($rows), 'default' => $def];
}

// ---------------------------------------------------------------- Ausstellen (Browser, Sitzung)

/** $channel = 0 → Standardkanal, sonst der gewählte Kanal (Etappe 4); gleiche Prüfungen wie immer */
function vw_issue(array $user, int $channel = 0): array {
    vw_schema();
    if (!vw_ready()) throw new VwError('Der Sprachraum im Browser ist auf dieser Webseite noch nicht eingerichtet.', 503);
    if (($why = vw_blocked($user)) !== '') throw new VwError($why, 403);
    $uid = (int)$user['id'];
    if (nw_rate_over('voiceweb_token|' . $uid, 10)) { vo_audit($uid, 'web_rate', 'Zu viele Web-Sprach-Anfragen'); throw new VwError('Zu viele Verbindungsversuche – bitte eine Minute warten.', 429); }
    $ch = vw_channel($user, max(0, $channel));
    $now = time();
    $jti = vo_b64u(random_bytes(16));
    $tok = vw_token_make(['v' => 1, 'uid' => $uid, 'ch' => $ch['id'], 'mch' => $ch['mumble_id'], 'iat' => $now, 'exp' => $now + VW_TTL, 'jti' => $jti, 'aud' => vw_aud()], vw_secret('token'));
    if (random_int(1, 50) === 1) vw_tokens_cleanup();
    site_db()->prepare('INSERT INTO voiceweb_tokens (jti_hash, user_id, channel_id, created, expires, used, used_at) VALUES (?, ?, ?, ?, ?, 0, 0)')
        ->execute([hash('sha256', $jti), $uid, $ch['id'], $now, $now + VW_TTL]);
    vo_audit($uid, 'web_token', 'Sprachraum im Browser: Zugang für Kanal #' . $ch['id']);
    return ['url' => vw_url(), 'token' => $tok, 'expires' => $now + VW_TTL, 'channel' => ['id' => $ch['id'], 'name' => $ch['name']]];
}

// ---------------------------------------------------------------- Brücke (Server zu Server)

/** Signatur wie vo_sync_auth, aber eigener Schlüssel; erlaubte Adressen = Voice-Einstellung „sync_ips“ (+ eigener Host) */
function vw_auth(string $path, string $raw): void {
    $sec = vw_secret('redeem');
    if ($sec === '' || !vw_ready()) throw new VwError('Sprachraum im Browser nicht eingerichtet.', 503);
    foreach (['auth', 'sync'] as $k) if (($o = vo_secret($k)) !== '' && hash_equals($o, $sec)) throw new VwError('Schlüssel der Brücke muss sich von den Voice-Schlüsseln unterscheiden.', 503);
    if (!vo_sync_ip_ok()) { vo_audit(0, 'web_denied', 'Brücke: Adresse nicht erlaubt: ' . client_ip()); throw new VwError('Von dieser Adresse nicht erlaubt.', 403); }
    $ts = (string)($_SERVER['HTTP_X_GN_VOICE_TIME'] ?? '');
    $sig = strtolower((string)($_SERVER['HTTP_X_GN_VOICE_SIGNATURE'] ?? ''));
    if (!preg_match('/^\d{9,11}$/', $ts) || abs(time() - (int)$ts) > VO_SYNC_WINDOW || !preg_match('/^[0-9a-f]{64}$/', $sig)
        || !hash_equals(vo_sync_sign($sec, $ts, 'POST', $path, $raw), $sig)) {
        vo_audit(0, 'web_denied', 'Brücke: Signatur ungültig oder abgelaufen (' . client_ip() . ')');
        throw new VwError('Signatur ungültig.', 401);
    }
}

/** Token einlösen → Mumble-Zugang für die Brücke (nie für den Browser) */
function vw_redeem(array $in): array {
    vw_schema();
    $tok = (string)($in['token'] ?? '');
    $p = vw_token_verify($tok, vw_secret('token'), vw_aud());
    if (!$p) { vo_audit(0, 'web_denied', 'Brücke: Token ungültig oder abgelaufen'); throw new VwError('Zugang ungültig oder abgelaufen – bitte neu verbinden.', 403); }
    $uid = (int)$p['uid'];
    $st = site_db()->prepare('UPDATE voiceweb_tokens SET used = 1, used_at = ? WHERE jti_hash = ? AND user_id = ? AND channel_id = ? AND used = 0 AND expires >= ?');
    $st->execute([time(), hash('sha256', (string)$p['jti']), $uid, (int)$p['ch'], time()]);
    if ($st->rowCount() !== 1) { vo_audit($uid, 'web_denied', 'Token unbekannt, abgelaufen oder schon benutzt'); throw new VwError('Zugang schon benutzt oder abgelaufen – bitte neu verbinden.', 403); }
    $user = user_load($uid);
    if (($why = vw_blocked($user)) !== '') { vo_audit($uid, 'web_denied', $why); throw new VwError($why, 403); }
    $ch = vw_channel($user, (int)$p['ch']);   // genau der Kanal aus dem Token – erneut geprüft (Sicht, 18+, angelegt)
    if ($ch['id'] !== (int)$p['ch'] || $ch['mumble_id'] !== (int)$p['mch']) { vo_audit($uid, 'web_denied', 'Kanal hat sich geändert'); throw new VwError('Der Kanal hat sich geändert – bitte neu verbinden.', 409); }
    $v = vo_issue($user, ['no_adult' => true]);   // normales gnv1 (Gruppen, ACL, Rate-Limit, Audit wie in der App) – aber nie mit gn_v18
    vo_audit($uid, 'web_connect', 'Sprachraum im Browser: Brücke verbindet zu Kanal #' . $ch['id']);
    return ['ok' => true, 'uid' => $uid, 'username' => $v['username'], 'password' => $v['password'], 'mumble_channel' => $ch['mumble_id'],
            'channel_name' => $ch['name'], 'panic_default' => $v['panic_default']];
}

/** Welche verbundenen Konten müssen getrennt werden? (Bann, Recht weg, Not-Aus, Wartung, Voice aus) */
function vw_check(array $in): array {
    require_once __DIR__ . '/nexuscomm.php';
    $kick = [];
    foreach (array_slice(array_values(array_unique(array_map('intval', (array)($in['uids'] ?? [])))), 0, 1000) as $uid) {
        if ($uid <= 0) continue;
        $why = nc_person_cached(fn() => vw_blocked(user_load($uid), true));
        if ($why !== '') { $kick[] = ['uid' => $uid, 'reason' => $why]; vo_audit($uid, 'web_kick', $why); }
    }
    return ['ok' => true, 'kick' => $kick];
}

function vw_api(string $method, string $path, string $raw): array {
    if ($method !== 'POST') throw new VwError('Nur POST.', 405);
    vw_auth($path, $raw);
    $in = json_decode($raw, true);
    if (!is_array($in)) throw new VwError('JSON erwartet.', 400);
    if ($path === 'voice/web/redeem') return vw_redeem($in);
    if ($path === 'voice/web/check') return vw_check($in);
    throw new VwError('Unbekannte Aktion.', 404);
}

/** Offene Browser-Tokens eines Kontos sofort ungültig machen (Bann) */
function vw_tokens_revoke_open(int $uid): int {
    vw_schema();
    $st = site_db()->prepare('UPDATE voiceweb_tokens SET used = 1, used_at = ? WHERE used = 0 AND expires >= ? AND user_id = ?');
    $st->execute([time(), time(), $uid]);
    return $st->rowCount();
}
/** Alte Tokens löschen (Aufgabe „voice“) */
function vw_tokens_cleanup(int $grace = 86400): int {
    vw_schema();
    $st = site_db()->prepare('DELETE FROM voiceweb_tokens WHERE expires < ?');
    $st->execute([time() - max(0, $grace)]);
    return $st->rowCount();
}
