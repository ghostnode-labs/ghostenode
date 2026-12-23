<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPush für das Root-Script und den Server-Timer (Kommandozeile, als Benutzer der Webseite):
 *   php tools/ghostpush.php lauf               Abgleich der Zugänge, Warteschlange zustellen, Aufräumen
 *   php tools/ghostpush.php melden ART [REF]   eine Meldung (nur Arten aus GPUSH_ARTEN, REF = Dienst-Kennung)
 *   php tools/ghostpush.php test               Testmeldung an alle Geräte der Berechtigten
 *   php tools/ghostpush.php status             Zahlen ohne Geheimnisse
 *   php tools/ghostpush.php entfernt           nach „ghostnode push remove“: alle Geräte-Einträge löschen
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/modules/ghostpush.php';

$cmd = $argv[1] ?? '';
try {
    switch ($cmd) {
        case 'melden':
            $art = (string)($argv[2] ?? '');
            if (!isset(GPUSH_ARTEN[$art])) { fwrite(STDERR, "Unbekannte Art.\n"); exit(2); }
            gpush_melden($art, (string)($argv[3] ?? ''));
            if (gpush_db_ok()) gpush_flush(50);
            exit(0);
        case 'lauf':
            if (!gpush_db_ok()) exit(0);   // Meldungen ohne Datenbank gehen über „melden“
            gpush_tick();
            exit(0);
        case 'test':
            if (!gpush_installed()) { echo "GhostPush ist nicht eingerichtet (/etc/ghostnode/ntfy.env).\n"; exit(1); }
            $n = gpush_melden('test');
            if ($n === 0) { echo "Kein Gerät angelegt (oder gerade eben schon getestet) – Webseite: Mein Bereich → GhostPush → Gerät hinzufügen.\n"; exit(0); }
            $s = gpush_flush(50);
            echo "Testmeldung: $s von $n zugestellt.\n";
            exit($s === $n ? 0 : 1);
        case 'status':
            $db = site_db();
            echo 'Geräte:            ' . (int)$db->query("SELECT COUNT(*) FROM gp_devices WHERE state = 'ok'")->fetchColumn() . "\n";
            echo 'Wartende Meldungen: ' . (int)$db->query('SELECT COUNT(*) FROM gp_queue')->fetchColumn() . "\n";
            $st = $db->prepare('SELECT gesendet, fehler, gedrosselt FROM gp_daily WHERE day = ?');
            $st->execute([date('Y-m-d')]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['gesendet' => 0, 'fehler' => 0, 'gedrosselt' => 0];
            echo 'Heute:             ' . (int)$r['gesendet'] . ' zugestellt, ' . (int)$r['fehler'] . ' aufgegeben, ' . (int)$r['gedrosselt'] . " gedrosselt\n";
            exit(0);
        case 'entfernt':
            $db = site_db();
            $db->exec('DELETE FROM gp_queue');
            $db->exec('DELETE FROM gp_devices');
            @unlink(gpush_cache_file());
            echo "Geräte-Einträge entfernt.\n";
            exit(0);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'GhostPush: ' . get_class($e) . "\n");
    exit(1);
}
fwrite(STDERR, "Aufruf: php tools/ghostpush.php lauf|melden ART [REF]|test|status|entfernt\n");
exit(2);
