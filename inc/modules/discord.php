<?php
/**
 * Discord – was auf der Webseite übrig bleibt (10.x „ein Bot“): Der frühere eigene Website-Bot (Token, Interactions-Endpunkt,
 * Cron) ist in den GhostNode-Bot (node_discord ≥ 2.8) zusammengelegt. Die Webseite hält KEINEN Bot-Token mehr und ruft
 * Discord nie mehr selbst auf – alles läuft über die signierte Schnittstelle zum Bot (inc/modules/botlink.php).
 * Hier bleiben nur: geplante Nachrichten der alten Zentrale (für die einmalige Übernahme und als Sicherung) und das
 * Erkennen/Löschen eines alten, noch gespeicherten Tokens (Checkliste auf discord.php?view=website).
 */
require_once __DIR__ . '/../core/auth.php';

final class DiscordError extends RuntimeException {}

function discord_valid_id(string $id): string {
    if (!preg_match('/^\d{15,22}$/', $id)) throw new DiscordError('Ungültige Discord-ID.');
    return $id;
}

/** Ist noch ein alter Website-Bot-Token gespeichert? Der Wert wird nie gelesen, entschlüsselt oder gezeigt. */
function discord_old_token_present(): bool {
    return setting('discord_token', '') !== '';
}
/** gespeicherten (verschlüsselten) Token endgültig löschen */
function discord_old_token_forget(): void {
    set_setting('discord_token', '');
}

// ---------- Geplante Nachrichten der alten Discord-Zentrale (Übernahme in den Bot, Sicherung) ----------

function discord_scheduled(): array {
    $l = json_decode(setting('discord_scheduled', '[]'), true);
    return is_array($l) ? $l : [];
}

function discord_scheduled_save(array $list): void {
    usort($list, function ($a, $b) { return $a['at'] <=> $b['at']; });
    set_setting('discord_scheduled', json_encode(array_values($list), JSON_UNESCAPED_UNICODE));
}
