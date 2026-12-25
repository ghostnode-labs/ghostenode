<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🤖 GhostBot – eine Seite für Discord, GhostChat (Matrix) und Telegram (ghostbot.php) + Pflege der Telegram-Erlaubt-Liste
 * (Zentrale → „GhostBot-Plattformen“, inc/admin/ghostbot_tab.php).
 *
 * Befehle: assets/data/ghostbot-commands.json ist eine Kopie von node_discord/docs/commands.json (Stand 2026-12-18), wird zur Laufzeit
 * nie von GitHub geladen. 18+-Befehle werden nie angezeigt (ghostbot_command_ok).
 * Telegram-Erlaubt-Liste: Einstellung `ghostbot_telegram_chats` (Komma-Liste von Zahlen-IDs, leer = keine Gruppe) – genau die Einstellung,
 * die botapi.php (`telegram.chat_allowed`) liest; Namen/Notizen stehen getrennt in `ghostbot_telegram_notes` (JSON, nur zur Anzeige).
 */

const GHOSTBOT_COMMANDS_FILE = __DIR__ . '/../../assets/data/ghostbot-commands.json';
const GHOSTBOT_DISCORD_DEFAULT = 'https://discord.gg/YaktdxVr2C';
const GHOSTBOT_TG_MAX = 200;
const GHOSTBOT_PERMISSION = 'discord.manage';
/** Befehle, die es auch mit 🔞-Zweig gibt oder die nie auf der öffentlichen Seite stehen sollen */
const GHOSTBOT_HIDE = ['bild'];
/** Gruppen der Befehlsliste: Schlüssel => [Symbol, Überschrift, Befehle] (alles Übrige landet in „Weitere“) */
const GHOSTBOT_GROUPS = [
    'info'   => ['ℹ️', 'GhostNode & VRChat', ['status', 'release', 'poster', 'marktplatz', 'puls', 'welt', 'online', 'wo', 'wer-online', 'club', 'termine', 'countdown', 'checkin']],
    'fun'    => ['🎲', 'Spaß & Werkzeuge', ['wuerfel', 'muenze', '8ball', 'auswahl', 'zufall', 'rechne', 'wetter', 'waehrung', 'reddit', 'info', 'avatar', 'erinnerung', 'vorschlag', 'umfrage', 'giveaway', 'geburtstag', 'hilfe']],
    'level'  => ['🏆', 'Level & Community', ['rang', 'rangliste', 'rollenmenue', 'befehl', 'ticket-panel', 'melden']],
    'musik'  => ['🎵', 'Musik', ['play', 'musik']],
    'vorlesen' => ['🗣', 'Vorlesen & Übersetzen', ['ttts', 'vorlesen']],
    'mod'    => ['🛡️', 'Moderation (nur mit Rechten)', ['warn', 'verwarnungen', 'timeout', 'kick', 'ban', 'unban', 'loeschen', 'einstellungen', 'layout']],
];

/** Darf der Befehl öffentlich gezeigt werden? Nie 18+ (Name oder Text mit 🔞/18+/NSFW/Adult/Erotik) und nie ein Befehl aus GHOSTBOT_HIDE */
function ghostbot_command_ok(array $c): bool {
    $name = (string)($c['name'] ?? '');
    if ($name === '' || !preg_match('/^[\p{Ll}0-9_-]{1,32}$/u', $name) || in_array($name, GHOSTBOT_HIDE, true)) return false;
    $txt = $name . ' ' . ($c['description'] ?? '');
    foreach ((array)($c['options'] ?? []) as $o) $txt .= ' ' . ($o['name'] ?? '') . ' ' . ($o['description'] ?? '');
    return !preg_match('/🔞|18\s*\+|nsfw|adult|erotik|porn|hentai|lewd|explicit/iu', $txt);
}

/** Befehle (nur erlaubte) → [Name => Beschreibung] in Dateireihenfolge; fehlende/kaputte Datei → [] */
function ghostbot_commands(?string $file = null): array {
    $raw = @file_get_contents($file ?? GHOSTBOT_COMMANDS_FILE);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    $out = [];
    if (!is_array($j)) return $out;
    foreach ($j as $c) if (is_array($c) && ghostbot_command_ok($c)) $out[(string)$c['name']] = mb_substr(trim((string)($c['description'] ?? '')), 0, 200);
    return $out;
}

/** Befehle nach GHOSTBOT_GROUPS gruppiert → [Gruppe => [Symbol, Überschrift, [Name => Text]]] (leere Gruppen fallen weg) */
function ghostbot_command_groups(?string $file = null): array {
    $all = ghostbot_commands($file); $out = [];
    foreach (GHOSTBOT_GROUPS as $k => [$ic, $title, $names]) {
        $items = [];
        foreach ($names as $n) if (isset($all[$n])) { $items[$n] = $all[$n]; unset($all[$n]); }
        if ($items) $out[$k] = [$ic, $title, $items];
    }
    if ($all) $out['more'] = ['➕', 'Weitere', $all];
    return $out;
}

/** Einladungslink für Discord: Einstellung ghostbot_discord_invite, nur discord.gg/… oder discord.com/invite/… (https), sonst Standard */
function ghostbot_discord_invite(): string {
    $u = function_exists('setting') ? trim((string)setting('ghostbot_discord_invite', '')) : '';
    return preg_match('#^https://(discord\.gg|discord\.com/invite)/[A-Za-z0-9-]{2,40}$#D', $u) ? $u : GHOSTBOT_DISCORD_DEFAULT;
}

/** Telegram-Bot-Name (ohne @) aus der Einstellung ghostbot_telegram_bot oder '' (Telegram-Regeln: 5–32 Zeichen, Buchstaben/Ziffern/_) */
function ghostbot_telegram_bot(): string {
    $b = ltrim(trim((string)setting('ghostbot_telegram_bot', '')), '@');
    return preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/D', $b) ? $b : '';
}

/** Matrix-Angaben (nur lesen): Homeserver, Föderation, Bot-Konto @ghostbot:<Homeserver-Domain> */
function ghostbot_matrix_info(): array {
    require_once __DIR__ . '/matrix.php';
    $host = mx_host();
    $dom = $host !== '' ? (preg_replace('/^[^.]+\./', '', $host) ?: $host) : '';
    return ['host' => $host, 'federation' => setting('matrix_federation', '0') === '1', 'bot' => $dom !== '' ? '@ghostbot:' . $dom : '', 'configured' => $host !== ''];
}

function ghostbot_tg_id_ok(string $id): bool { return (bool)preg_match('/^-?\d{1,20}$/D', $id); }

/** Erlaubt-Liste → [ID => ['name' => , 'note' => ]] (ungültige Einträge fallen weg; Reihenfolge wie gespeichert) */
function ghostbot_tg_list(): array {
    $notes = json_decode(setting('ghostbot_telegram_notes', ''), true);
    if (!is_array($notes)) $notes = [];
    $out = [];
    foreach (explode(',', setting('ghostbot_telegram_chats', '')) as $id) {
        $id = trim($id);
        if ($id === '' || !ghostbot_tg_id_ok($id) || isset($out[$id])) continue;
        $n = is_array($notes[$id] ?? null) ? $notes[$id] : [];
        $out[$id] = ['name' => is_string($n['name'] ?? null) ? $n['name'] : '', 'note' => is_string($n['note'] ?? null) ? $n['note'] : ''];
    }
    return $out;
}

function ghostbot_tg_clean(string $s, int $max): string {
    return trim(mb_substr(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s) ?? '', 0, $max));
}

function ghostbot_tg_store(array $list): void {
    $notes = [];
    foreach ($list as $id => $m) if ($m['name'] !== '' || $m['note'] !== '') $notes[(string)$id] = ['name' => $m['name'], 'note' => $m['note']];
    set_setting('ghostbot_telegram_chats', implode(',', array_map('strval', array_keys($list))));
    set_setting('ghostbot_telegram_notes', $notes ? json_encode($notes, JSON_UNESCAPED_UNICODE) : '');
}

/** Gruppe freigeben (nur Zahlen-ID); vorhandene ID → Name/Notiz aktualisieren. Wirft InvalidArgumentException bei ungültiger Eingabe/fehlendem Recht. */
function ghostbot_tg_add(string $id, string $name, string $note): string {
    if (!can(GHOSTBOT_PERMISSION)) throw new InvalidArgumentException('Dafür fehlt das Recht.');
    $id = trim($id);
    if (!ghostbot_tg_id_ok($id)) throw new InvalidArgumentException('Die Chat-ID muss eine Zahl sein (bei Gruppen meist mit „-“ davor, z. B. -1001234567890).');
    $list = ghostbot_tg_list();
    if (!isset($list[$id]) && count($list) >= GHOSTBOT_TG_MAX) throw new InvalidArgumentException('Die Liste ist voll (höchstens ' . GHOSTBOT_TG_MAX . ' Gruppen).');
    $new = !isset($list[$id]);
    $list[$id] = ['name' => ghostbot_tg_clean($name, 60), 'note' => ghostbot_tg_clean($note, 200)];
    ghostbot_tg_store($list);
    audit('GhostBot: Telegram-Gruppe ' . ($new ? 'freigegeben' : 'aktualisiert'), $id . ($list[$id]['name'] !== '' ? ' · ' . $list[$id]['name'] : ''), 'security');
    return $new ? 'Gruppe ' . $id . ' freigegeben – GhostBot arbeitet dort jetzt.' : 'Eintrag ' . $id . ' aktualisiert.';
}

function ghostbot_tg_remove(string $id): string {
    if (!can(GHOSTBOT_PERMISSION)) throw new InvalidArgumentException('Dafür fehlt das Recht.');
    $id = trim($id);
    $list = ghostbot_tg_list();
    if (!ghostbot_tg_id_ok($id) || !isset($list[$id])) throw new InvalidArgumentException('Diese Gruppe steht nicht auf der Liste.');
    $name = $list[$id]['name'];
    unset($list[$id]);
    ghostbot_tg_store($list);
    audit('GhostBot: Telegram-Gruppe entfernt', $id . ($name !== '' ? ' · ' . $name : ''), 'security');
    return 'Gruppe ' . $id . ' entfernt – GhostBot reagiert dort nicht mehr.';
}

/** Bot-Name speichern (leer = löschen) */
function ghostbot_tg_bot_save(string $name): string {
    if (!can(GHOSTBOT_PERMISSION)) throw new InvalidArgumentException('Dafür fehlt das Recht.');
    $b = ltrim(trim($name), '@');
    if ($b !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/D', $b)) throw new InvalidArgumentException('Telegram-Bot-Namen haben 5–32 Zeichen: Buchstaben, Ziffern, Unterstrich.');
    set_setting('ghostbot_telegram_bot', $b);
    audit('GhostBot: Telegram-Bot-Name', $b ?: '–', 'info');
    return 'Bot-Name gespeichert.';
}
