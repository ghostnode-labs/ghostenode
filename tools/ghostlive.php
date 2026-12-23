<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLive für den root-Wächter (Kommandozeile, als Benutzer der Webseite):
 *   php tools/ghostlive.php pruefen <Fenster-ID>   Rückgabe 0 = Fenster darf offen sein, 3 = nein, alles andere = Fehler
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/modules/ghostlive.php';

$cmd = (string)($argv[1] ?? '');
$id = (string)($argv[2] ?? '');
if ($cmd !== 'pruefen' || !preg_match('/^[0-9a-f]{16}$/D', $id)) { fwrite(STDERR, "Aufruf: php tools/ghostlive.php pruefen <Fenster-ID>\n"); exit(2); }
try { exit(glive_server_check($id)); }
catch (Throwable $e) { error_log('ghostlive pruefen: ' . get_class($e)); exit(1); }
