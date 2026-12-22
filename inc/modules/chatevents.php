<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Chat-Paket 1 – Server-Teil für nexuschat.php: flüchtige Ereignisse („schreibt gerade …“) und Erwähnungs-Hinweise ohne Inhalt.
 * <title>Nexus-Chat: flüchtige Ereignisse und Erwähnungen</title>
 *
 * Format der Ereignisse (Antworten, Weiterleiten, Reaktionen, Bearbeiten, Löschen, Lesebestätigung, Tippen, Erwähnungen): docs/chat-events.md.
 * Alles Inhaltliche ist Ende-zu-Ende verschlüsselt; die Webseite sieht wie bisher nur Chiffretext und Metadaten (Absender, Empfänger-Gerät, Zeit).
 *   - Flüchtig (send mit eph = 1): kommt NICHT in den 30-Tage-Briefkasten, sondern in chat_eph – höchstens CH_EPH_TTL Sekunden, nur an Geräte,
 *     die in den letzten CH_EPH_ONLINE Sekunden abgeholt haben („online“), einmal ausgeliefert (fetch → „eph“) und dann gelöscht.
 *     Nicht zustellbar = still verworfen (wie bei einer Blockierung – der Absender erfährt nichts).
 *   - Erwähnung (send mit mention = 1 an einem normalen Eintrag): die Webseite merkt sich nur „A hat B erwähnt“ (kein Text, keine Gruppe),
 *     nur wenn B dieselbe Nachricht auch bekommt (Gesprächsteilnehmer) und A nicht blockiert hat; je Paar höchstens ein Hinweis in CH_MENTION_GAP
 *     Sekunden. Zugestellt wird über das vorhandene Benachrichtigungssystem (Aufgabe „vrcpush“, inc/modules/nexus_push.php, abschaltbar).
 *   - Echtzeit: die Webseite stupst den Live-Dienst an (apps/nexus-live, POST /live/notify {box, kind}) – nur die Art, nie Inhalt.
 * Ideen: Telegram Desktop (telegramdesktop/tdesktop, GPL-3.0), nur Konzept – kein Code übernommen. Eigene Umsetzung für GhostNode.
 */
require_once __DIR__ . '/toybox.php';   // tb_hash: gleicher Briefkasten wie beim Live-Dienst

const CH_EPH_TTL = 20;          // Sekunden, die ein flüchtiges Ereignis höchstens wartet
const CH_EPH_ONLINE = 120;      // „online“ = Gerät hat in den letzten 120 s abgeholt
const CH_EPH_MAX_BODY = 4096;   // Chiffretext eines flüchtigen Ereignisses (Tippen ist winzig)
const CH_EPH_RATE = 30;         // Aufrufe mit flüchtigen Ereignissen je Minute und Konto (Tippen: höchstens alle 4 s je Unterhaltung; je Aufruf ohnehin ≤ 50 Einträge)
const CH_MENTION_GAP = 600;     // je Absender → Empfänger höchstens ein Hinweis in 10 min
const CH_MENTION_KEEP = 7 * 86400;

/** Live-Dienst anstupsen (nur Art, nie Inhalt). Fehler stören nie. Tests sammeln die Aufrufe in $GLOBALS['__ch_live_log']. */
function ch_live_notify(string $uid, string $kind): void {
    if (!preg_match('/^[a-z_]{1,30}$/', $kind)) return;
    $msg = ['box' => tb_hash($uid), 'kind' => $kind];
    if (isset($GLOBALS['__ch_live_log'])) { $GLOBALS['__ch_live_log'][] = $msg + ['uid' => strtolower($uid)]; return; }
    $secret = (string)getenv('GN_LIVE_SECRET');
    if (strlen($secret) < 32) return;
    $url = rtrim((string)(getenv('GN_LIVE_URL') ?: 'http://127.0.0.1:18093'), '/') . '/live/notify';
    if (!preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?/#', $url)) return;   // nur der lokale Dienst
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 0.8, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-GhostNode-Live: " . $secret . "\r\n", 'content' => json_encode($msg)]]);
    @file_get_contents($url, false, $ctx);
}

/** Abgelaufenes wegräumen (flüchtige Ereignisse sofort, Erwähnungs-Hinweise nach 7 Tagen) */
function ch_events_cleanup(PDO $db): void {
    $db->prepare('DELETE FROM chat_eph WHERE expires < ?')->execute([time()]);
    $db->prepare('DELETE FROM chat_mentions WHERE created < ?')->execute([time() - CH_MENTION_KEEP]);
}

/**
 * Flüchtiges Ereignis an ein Empfänger-Gerät ablegen. $dev = chat_devices-Zeile des Empfängers (schon geprüft, gehört zu $to).
 * → true, wenn abgelegt (Gerät online), false = still verworfen.
 */
function ch_eph_put(PDO $db, array $acc, array $from, array $dev, string $body): bool {
    if ($body === '' || strlen($body) > CH_EPH_MAX_BODY) return false;
    if ((int)$dev['last_seen'] < time() - CH_EPH_ONLINE) return false;   // nur an Online-Teilnehmer
    $db->prepare('INSERT INTO chat_eph (to_device, from_uid, from_device, body, created, expires) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$dev['device_id'], (string)$acc['vrc_id'], $from['device_id'], $body, time(), time() + CH_EPH_TTL]);
    return true;
}

/** Flüchtige Ereignisse für dieses Gerät abholen und sofort löschen (einmalige Zustellung, kein ack nötig) */
function ch_eph_take(PDO $db, string $device): array {
    $st = $db->prepare('SELECT id, from_uid, from_device, body, created FROM chat_eph WHERE to_device = ? AND expires >= ? ORDER BY id LIMIT 100');
    $st->execute([$device, time()]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $del = $db->prepare('DELETE FROM chat_eph WHERE id = ? AND to_device = ?');
    foreach ($rows as $r) $del->execute([(int)$r['id'], $device]);
    return array_map(fn($r) => ['from' => $r['from_uid'], 'from_dev' => $r['from_device'], 'body' => $r['body'], 'at' => (int)$r['created']], $rows);
}

/** Erwähnung vormerken (ohne Inhalt). Gleiche Paare innerhalb von CH_MENTION_GAP zählen einmal. → true, wenn neu vorgemerkt. */
function ch_mention_note(PDO $db, string $from, string $to): bool {
    $from = strtolower($from); $to = strtolower($to);
    if ($from === $to || !nx_uid_ok($to)) return false;
    $st = $db->prepare('SELECT COUNT(*) FROM chat_mentions WHERE to_uid = ? AND from_uid = ? AND created > ?');
    $st->execute([$to, $from, time() - CH_MENTION_GAP]);
    $dup = (int)$st->fetchColumn() > 0; $st->closeCursor();
    if ($dup) return false;
    $db->prepare('INSERT INTO chat_mentions (to_uid, from_uid, created, sent) VALUES (?, ?, ?, 0)')->execute([$to, $from, time()]);
    return true;
}

/**
 * Für die Aufgabe „vrcpush“: offene Erwähnungen an $vrc_id als Meldungen (ohne Inhalt, ohne Gruppe) und als gesendet markieren.
 * Name des Absenders nur, wenn er ein Nexus-Konto hat (Anzeigename ist ohnehin öffentlich im Nexus-Profil).
 */
function ch_mention_push(PDO $db, string $vrc_id): array {
    $vrc_id = strtolower($vrc_id);
    $st = $db->prepare('SELECT m.id, m.from_uid, a.display_name FROM chat_mentions m LEFT JOIN nexus_accounts a ON a.vrc_id = m.from_uid WHERE m.to_uid = ? AND m.sent = 0 ORDER BY m.id LIMIT 20');
    $st->execute([$vrc_id]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $up = $db->prepare('UPDATE chat_mentions SET sent = 1 WHERE id = ?');
    $out = [];
    foreach ($rows as $r) {
        $up->execute([(int)$r['id']]);
        if (cw_blocked($vrc_id, (string)$r['from_uid'])) continue;   // inzwischen blockiert → still
        $name = trim((string)($r['display_name'] ?? ''));
        $out[] = ['title' => '📣 Erwähnung im Nexus-Chat', 'body' => ($name !== '' ? $name : 'Jemand') . ' hat dich in einem Gruppenchat erwähnt.', 'tag' => 'chatmention-' . substr(hash('sha256', (string)$r['from_uid']), 0, 12), 'url' => 'nexus.php'];
    }
    return $out;
}
