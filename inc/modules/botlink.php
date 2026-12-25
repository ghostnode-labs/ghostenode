<?php
/**
 * 10.x „ein Bot“: Die Webseite fragt den GhostNode-Bot (node_discord ≥ 2.8) statt eines eigenen Website-Bots.
 * Richtung Webseite → Bot (POST <Bot-Adresse>/siteapi). Kein neues Geheimnis: Schlüssel = HMAC-SHA256(gemeinsamer SSO-Schlüssel,
 * "siteapi-v1") – taugt weder als Anmelde-Ticket noch als botapi-Aufruf (Gegenrichtung, "botapi-v1"). Jede Anfrage: Signatur über
 * den rohen JSON-Text (X-GN-Sig, base64url), Zeitstempel und Einmal-Nummer. Ist der Bot nicht erreichbar, gibt es eine deutsche
 * Meldung – nie Schlüssel, Tokens oder Interna.
 *
 * Außerdem hier: der 18+-Not-Aus der Webseite für den Bot (Einstellung discord_nsfw_off) und die einmalige, wiederholbare
 * Übernahme der Website-Bot-Einstellungen (mit Sicherung in discord_websitebot_backup, nichts wird gelöscht).
 */
require_once __DIR__ . '/botsso.php';
require_once __DIR__ . '/discord.php';

final class BotLinkError extends RuntimeException {}

function botlink_key(?string $secret = null): string {
    return hash_hmac('sha256', 'siteapi-v1', $secret ?? botsso_secret(), true);
}
function botlink_sign(string $body, ?string $secret = null): string {
    return botsso_b64(hash_hmac('sha256', $body, botlink_key($secret), true));
}
function botlink_ready(): bool { return botsso_ready(); }

/**
 * Aufruf beim Bot. Rückgabe: Antwort-Array. Fehler: BotLinkError mit deutscher Meldung.
 * Für Tests: $GLOBALS['botlink_transport'] = function (string $url, string $body, array $headers): array { return [code, rawBody]; }
 */
function botlink_call(string $action, array $data = []): array {
    if (!botlink_ready()) throw new BotLinkError('Der GhostNode-Bot ist noch nicht mit der Webseite verbunden (Admin: Bot-Adresse und gemeinsamer Schlüssel unter „Discord“).');
    $body = json_encode($data + ['a' => $action, 'ts' => time(), 'n' => bin2hex(random_bytes(16))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $headers = ['Content-Type: application/json', 'X-GN-Sig: ' . botlink_sign($body), 'User-Agent: GhostNode-Webseite'];
    $url = botsso_url() . '/siteapi';
    $t = $GLOBALS['botlink_transport'] ?? null;
    if (is_callable($t)) [$code, $raw] = $t($url, $body, $headers);
    else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
                                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }
    if ($raw === false || $raw === null || (int)$code === 0) throw new BotLinkError('Der GhostNode-Bot ist gerade nicht erreichbar – bitte später nochmal versuchen.');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new BotLinkError('Der GhostNode-Bot antwortet gerade nicht richtig (HTTP ' . (int)$code . ') – bitte später nochmal versuchen.');
    if ((int)$code >= 400 || isset($j['error'])) {
        $msg = mb_substr(trim((string)($j['error'] ?? 'Fehler ' . (int)$code)), 0, 300);
        if ((int)$code === 403 || (int)$code === 404) $msg = 'Der GhostNode-Bot hat die Anfrage abgelehnt (' . $msg . ') – Bot-Adresse und gemeinsamen Schlüssel prüfen.';
        throw new BotLinkError($msg);
    }
    return $j;
}

/** Nachricht in Discord über den Bot – Standard-Kanal der Webseite oder ein Kanal ihres Servers; 18+ prüft der Bot zusätzlich */
function botlink_send(array $payload, bool $nsfw = false, string $channel = ''): array {
    if (isset($payload['embeds'])) $payload['embeds'] = array_map(function ($e) { return array_filter($e, function ($v) { return $v !== null; }); }, $payload['embeds']);
    if (($payload['content'] ?? '') === '') unset($payload['content']);
    $d = ['payload' => $payload, 'nsfw' => $nsfw];
    if ($channel !== '') $d['channel'] = discord_valid_id($channel);
    $g = setting('discord_guild', '');
    if (preg_match('/^\d{15,22}$/', $g)) $d['guild'] = $g;
    return botlink_call('send', $d);
}

// ---------- 18+-Not-Aus der Webseite (für den Bot) ----------
function botlink_nsfw_on(): bool { return setting('discord_nsfw_off', '') !== '1'; }
/** Not-Aus setzen: sofort an den Bot melden (er nimmt 18+-Rollen weg und pausiert 18+-Auto-Posts); er fragt zusätzlich regelmäßig nach */
function botlink_nsfw_set(bool $on, array $who): array {
    set_setting('discord_nsfw_off', $on ? '' : '1');
    if (!$on) { try { require_once __DIR__ . '/medien_webhook.php'; mwh_stop_all(); } catch (Throwable $e) { error_log('medien-webhook: Warteschlange beim Not-Aus nicht geleert – ' . get_class($e)); } }   // GhostMedia-Webhooks: Wartendes verwerfen
    if (!$on) set_setting('g18v_panic_epoch', bin2hex(random_bytes(8)));   // 🔞 Ghost18-Tresor: jeder im Browser gespeicherte Schlüssel wird verworfen (G18V_PANIC_EPOCH)
    audit($on ? '18+: Panik aufgehoben (18+ wieder erlaubt)' : '18+: Panik – 18+ überall aus (Webseite, Apps, Bot)', '', $on ? 'info' : 'security', $who);
    try { require_once __DIR__ . '/sozapi.php'; sozapi_state_changed('panic'); } catch (Throwable $e) { /* GhostSocials-Meldung optional – state.get liefert den Stand ohnehin live */ }
    try { if (!function_exists('sa_panic')) require_once __DIR__ . '/socialapi.php'; sa_panic(!$on); } catch (Throwable $e) { /* GhostSocial API ist optional – das Tor des Bots gilt unabhängig davon */ }
    if (!$on) { try { require_once __DIR__ . '/../core/logs.php'; log_drop_nsfw('Not-Aus'); } catch (Throwable $e) { /* log_send_due verwirft sie ohnehin */ } }   // 🔞 Log-Versand: wartende 18+-Einträge sofort verwerfen
    if (!$on) {   // 🔞 GhostStrip Chat: Sperre SOFORT (bleibt bis zur Freigabe der Besitzerin – auch wenn der Not-Aus vor dem nächsten Abgleich wieder aus ist)
        try { if (setting('chat18_schema', '0') === '1') { require_once __DIR__ . '/chat18.php'; ch18_lock_set('Not-Aus der Webseite', $who); } } catch (Throwable $e) { error_log('chat18: Sperre beim Not-Aus nicht gesetzt – ' . $e->getMessage()); }
    }
    if ($on) return ['pushed' => false];
    try { botlink_call('nsfw_off', []); return ['pushed' => true]; } catch (Throwable $e) { return ['pushed' => false, 'error' => $e->getMessage()]; }
}

// ---------- Übernahme der Website-Bot-Einstellungen ----------
const BOTLINK_KEYS = ['discord_guild', 'discord_channel', 'discord_bot_id', 'discord_app_id', 'discord_welcome', 'discord_panels', 'discord_autoposts', 'discord_cmds', 'discord_scheduled', 'discord_nexus', 'discord_cron', 'discord_endpoint_ok'];

/** alles, was der Bot übernehmen soll (Werte aus den bisherigen Einstellungen des Website-Bots) */
function botlink_export(): array {
    $j = function (string $k) { $v = json_decode(setting($k, ''), true); return is_array($v) ? $v : []; };
    $w = $j('discord_welcome');
    unset($w['known']);
    return ['guild' => setting('discord_guild', ''), 'channel' => setting('discord_channel', ''), 'old_bot' => setting('discord_bot_id', ''),
            'welcome' => $w, 'panels' => array_values($j('discord_panels')), 'autoposts' => array_values($j('discord_autoposts')), 'cmds' => $j('discord_cmds'), 'scheduled' => discord_scheduled()];
}
/** Sicherung aller Website-Bot-Einstellungen (nur beim ersten Mal; der Token wird NICHT mitgesichert) */
function botlink_backup(): bool {
    if (setting('discord_websitebot_backup', '') !== '') return false;
    $b = ['at' => time()];
    foreach (BOTLINK_KEYS as $k) $b[$k] = setting($k, '');
    set_setting('discord_websitebot_backup', json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return true;
}
/** Übernahme ausführen (wiederholbar, ohne Doppelte – der Bot erkennt schon übernommene Einträge) */
function botlink_migrate(array $who): array {
    botlink_backup();
    $r = botlink_call('import', ['data' => botlink_export(), 'by' => mb_substr((string)($who['display_name'] ?? $who['username'] ?? ''), 0, 64)]);
    // geplante Nachrichten, die der Bot hat, hier nicht mehr führen – sie bleiben als Sicherung in discord_scheduled_moved
    $ids = array_map('strval', (array)($r['scheduled_ids'] ?? []));
    if ($ids) {
        $keep = []; $moved = json_decode(setting('discord_scheduled_moved', '[]'), true);
        if (!is_array($moved)) $moved = [];
        foreach (discord_scheduled() as $s) {
            if (in_array((string)$s['id'], $ids, true)) $moved[] = $s + ['moved_at' => time(), 'moved_to' => (string)($r['guild'] ?? ''), 'moved_by' => (int)($who['id'] ?? 0)];
            else $keep[] = $s;
        }
        discord_scheduled_save($keep);
        set_setting('discord_scheduled_moved', json_encode(array_slice($moved, -500), JSON_UNESCAPED_UNICODE));
    }
    $sum = ['at' => time(), 'guild' => (string)($r['guild'] ?? ''), 'panels' => (int)($r['panels'] ?? 0), 'autoposts' => (int)($r['autoposts'] ?? 0), 'commands' => (int)($r['commands'] ?? 0),
            'scheduled' => (int)($r['scheduled'] ?? 0), 'welcome' => !empty($r['welcome']), 'skipped' => array_slice(array_map('strval', (array)($r['skipped'] ?? [])), 0, 50)];
    $prev = json_decode(setting('discord_merged', ''), true);
    if (!is_array($prev)) $prev = [];
    $sum['first'] = (int)($prev['first'] ?? $sum['at']);
    set_setting('discord_merged', json_encode($sum, JSON_UNESCAPED_UNICODE));
    audit('Discord: Website-Bot in den GhostNode-Bot übernommen', $sum['panels'] . ' Rollen-Knöpfe, ' . $sum['autoposts'] . ' Auto-Posts, ' . $sum['commands'] . ' Befehle', 'info', $who);
    return $sum;
}
function botlink_merged(): ?array { $v = json_decode(setting('discord_merged', ''), true); return is_array($v) ? $v : null; }
