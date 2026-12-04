<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔄 Updates – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block „gn-versionen“).
 *   php tools/versionen.php ereignis WERKZEUG NEU [FESTGELEGT]   → Sicherheitsupdate ins Ereignis-Log (Bereich System, Stufe warn)
 * Das Root-Script ruft das nur einmal je Werkzeug + Version auf; Werkzeug und Versionen werden hier noch einmal streng geprüft.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/admin/versionen_card.php';

if (($argv[1] ?? '') === 'ereignis') {
    try { $id = ver_log_security((string)($argv[2] ?? ''), (string)($argv[3] ?? ''), (string)($argv[4] ?? '')); }
    catch (Throwable $e) { fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n"); exit(1); }
    if ($id > 0) { echo json_encode(['id' => $id]), "\n"; exit(0); }
    fwrite(STDERR, "abgelehnt (Werkzeug/Version ungültig) oder Ereignis-Log fehlt\n"); exit(2);
}
fwrite(STDERR, "Aufruf: php tools/versionen.php ereignis WERKZEUG NEU [FESTGELEGT]\n");
exit(2);
