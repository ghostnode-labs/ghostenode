<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Admin → 🖥 Server: Karte „🔄 Updates“ (inc/admin/versionen_card.php) + Ereignis „Sicherheitsupdate verfügbar“
 * (tools/versionen.php → ver_log_security). Nur Mock-Werte (status.json → „available_updates“ wie vom Root-Agent) – kein Server, kein Netz.
 *   php tools/tests/versionen_card_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/versionen_card_test.php     (gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/server_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$closed = fn(string $h) => substr_count($h, '<div') === substr_count($h, '</div>') && substr_count($h, '<table') === substr_count($h, '</table>');
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$now = 1796000000;

t(sv_versionen_card(null, null, $now) === '', 'alter Agent (ohne Versionsprüfung) → keine Karte');
$h = sv_versionen_card([], $now - 3600, $now);
t(str_contains($h, 'aktuell') && str_contains($h, 'neuesten stabilen Version') && str_contains($h, 'sz-m') && $closed($h), 'nichts zu tun → „aktuell“, Größe M, Tags geschlossen');
t(!str_contains($h, 'role="alert"'), 'frische Prüfung → keine Warnung');
t(str_contains(sv_versionen_card([], $now - 4 * 86400, $now), 'älter als 3 Tage'), 'Prüfung älter als 3 Tage → Hinweis');

$items = [
    ['tool' => 'rclone', 'installed' => '', 'pinned' => 'v1.76.0', 'newest' => 'v1.77.0', 'security' => 'nein', 'major' => false, 'present' => false],
    ['tool' => 'mastodon', 'installed' => 'v4.7.7', 'pinned' => 'v4.7.7', 'newest' => 'v4.7.8', 'security' => 'ja', 'major' => false, 'present' => true],
    ['tool' => 'phpmyadmin', 'installed' => '5.2.3', 'pinned' => '5.2.3', 'newest' => '6.0.0', 'security' => 'unbekannt', 'major' => true, 'present' => true],
    ['tool' => 'evil', 'installed' => '1', 'pinned' => '1', 'newest' => '2', 'present' => true],
    ['tool' => 'mailcow', 'installed' => '<script>alert(1)</script>', 'pinned' => '2026-11b', 'newest' => '"><img src=x>', 'present' => true],
    'kein Array',
];
$h = preg_replace('#<img class="gn-pi"[^>]*>#', '', sv_versionen_card($items, $now - 600, $now));   // Kartenbilder gehören zur Seite
t(substr_count($h, '<tr><td><b>') === 3 && !str_contains($h, 'evil') && !str_contains($h, '<script>') && !str_contains($h, '<img'), 'nur bekannte Werkzeuge mit gültigen Versionen, nichts Fremdes im HTML');
t(strpos($h, 'Mastodon') < strpos($h, 'phpMyAdmin') && strpos($h, 'phpMyAdmin') < strpos($h, 'rclone'), 'Sortierung: Sicherheitsupdate zuerst, nicht eingerichtete zuletzt');
t(str_contains($h, '1 Sicherheitsupdate</span>') && str_contains($h, '<span class="sv-bad">Sicherheitsupdate</span>'), 'Kopf + Zeile: Sicherheitsupdate');
t(str_contains($h, '<code class="small">ghostnode versionen update mastodon</code>') && str_contains($h, 'ghostnode versionen update alle'), 'Befehl je Werkzeug + „alle“ als Hinweis');
t(str_contains($h, 'href="https://github.com/mastodon/mastodon/releases/tag/v4.7.8"') && str_contains($h, 'href="https://www.phpmyadmin.net/files/6.0.0/"') && str_contains($h, 'rel="noopener noreferrer"'), 'Link zu den Release-Hinweisen (von der Karte gebaut)');
t(str_contains($h, 'Hauptversion – Upgrade-Hinweise lesen') && str_contains($h, 'Sicherheit: unbekannt') && str_contains($h, 'hier nicht eingerichtet'), 'Hinweise: Hauptversion, Sicherheit unbekannt, nicht eingerichtet');
t(str_contains($h, '<th scope="col">Werkzeug</th>') && str_contains($h, 'sv-p-scroll') && $closed($h) && !str_contains($h, '<form') && !str_contains($h, '<button'), 'Tabelle mit Spaltenköpfen, scrollbar, nur Anzeige (keine Aktion im Browser)');
$h2 = sv_versionen_card([$items[0]], $now, $now);
t(str_contains($h2, '1 verfügbar') && !str_contains($h2, 'sv-bad'), 'ohne Sicherheitsupdate → „verfügbar“ ohne Alarmfarbe');
t(sv_ver_item(['tool' => 'mastodon', 'newest' => 'v4.7.8', 'security' => 'vielleicht', 'major' => 'ja'])['security'] === 'unbekannt'
  && sv_ver_item(['tool' => 'mastodon', 'newest' => 'v4.7.8', 'major' => 'ja'])['major'] === false, 'Sicherheit/Hauptversion streng (nur bekannte Werte, nur echtes true)');

// Ereignis-Log (beide Datenbanken)
$db = site_db();
$cnt = fn() => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE area = 'system' AND level = 'warn' AND action LIKE 'Sicherheitsupdate verfügbar%'")->fetchColumn();
$before = $cnt();
$id = ver_log_security('mastodon', 'v4.7.8', 'v4.7.7');
t($id > 0 && $cnt() === $before + 1, 'Sicherheitsupdate → Ereignis-Log, Bereich System, Stufe warn');
$row = $db->query('SELECT * FROM event_log WHERE id = ' . (int)$id)->fetch(PDO::FETCH_ASSOC);
t(($row['action'] ?? '') === 'Sicherheitsupdate verfügbar: Mastodon v4.7.8' && ($row['target'] ?? '') === 'mastodon' && ($row['actor'] ?? '') === 'ghostnode-root'
  && str_contains((string)$row['detail'], 'ghostnode versionen update mastodon') && str_contains((string)$row['detail'], 'v4.7.7 → v4.7.8'), 'Eintrag: Werkzeug, Versionen, Befehl');
t(ver_log_security('evil', 'v1.0.0') === 0 && ver_log_security('mastodon', 'v4.7.8;rm') === 0 && ver_log_security('mastodon', 'v4.7.8', '$(id)') === 0 && $cnt() === $before + 1, 'unbekanntes Werkzeug / ungültige Version → abgelehnt, kein Eintrag');

echo "$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
