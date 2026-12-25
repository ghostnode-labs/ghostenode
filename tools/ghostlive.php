<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLive für den root-Wächter (Kommandozeile, als Benutzer der Webseite):
 *   php tools/ghostlive.php pruefen <Fenster-ID>   Rückgabe 0 = Fenster darf offen sein, 3 = nein, alles andere = Fehler
 *   php tools/ghostlive.php stopp                  Rückgabe 0 = frei, 3 = Not-Stopp der Zentrale, alles andere = Fehler
 * Bei 0 steht zusätzlich „GLIVE-OK“ in der Ausgabe; ohne dieses Wort wertet der Wächter 0 als Fehler.
 * „pruefen“ meldet „GLIVE-OK UNBEGRENZT“, wenn das Fenster ohne Zeitbegrenzung sein darf (nur echtes Konto der Besitzerin).
 * Endet PHP unterwegs von selbst (z. B. site_db() ohne Datenbank mit exit('…') = Rückgabe 0), zählt das als Fehler.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$answered = false;
register_shutdown_function(function () use (&$answered) { if (!$answered) exit(1); });
require_once __DIR__ . '/../inc/modules/ghostlive.php';

$cmd = (string)($argv[1] ?? '');
$id = (string)($argv[2] ?? '');
if (!($cmd === 'stopp' && $id === '') && !($cmd === 'pruefen' && preg_match('/^[0-9a-f]{16}$/D', $id))) {
    fwrite(STDERR, "Aufruf: php tools/ghostlive.php pruefen <Fenster-ID> | stopp\n");
    $answered = true; exit(2);
}
try { $rc = $cmd === 'stopp' ? (glive_web_stop() ? 3 : 0) : glive_server_check($id); }
catch (Throwable $e) { error_log('ghostlive ' . $cmd . ': ' . get_class($e)); $rc = 1; }
$line = 'GLIVE-OK';
try { if ($rc === 0 && $cmd === 'pruefen' && glive_server_unlimited($id)) $line .= ' UNBEGRENZT'; }
catch (Throwable $e) { error_log('ghostlive unbegrenzt: ' . get_class($e)); $rc = 1; }
if ($rc === 0) echo $line . "\n";   // nur diese Zeile zusammen mit Rückgabe 0 gilt als Ja – eine leere oder abgeschnittene Datei nicht
$answered = true;
exit($rc);
