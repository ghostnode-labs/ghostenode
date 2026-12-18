<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📜 Regel-Zentrale – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite), Block „gn-regeln“ (server/module/73-regeln.sh).
 *   php tools/regeln.php export ZIEL                       → {"v":1,"ziel":…,"r18":…,"ok":…,"fehler":[…],"hash":…,"stand":…,"rules":…}
 *                                                            ZIEL = mastodon | pixelfed | darkroom | matrix | matrix18 (inc/modules/regeln.php RZ_AGENT_ARGS)
 *   php tools/regeln.php gemeldet ZIEL HASH ok|same|fehler  → Stand der Verteilung (Meldung optional über stdin, höchstens 300 Zeichen)
 * Regeltext steht nie in den Argumenten – er geht als JSON über stdout an das Root-Script (und von dort über stdin weiter).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/regeln.php';

if (realpath($argv[0] ?? '') === __FILE__) {
    $cmd = $argv[1] ?? '';
    try {
        if ($cmd === 'export' && isset($argv[2]) && count($argv) === 3) {
            echo json_encode(rz_export((string)$argv[2]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n"; exit(0);
        }
        if ($cmd === 'gemeldet' && count($argv) === 5) {
            $msg = '';
            if (!stream_isatty(STDIN)) { $r = stream_get_contents(STDIN, 2000); $msg = is_string($r) ? $r : ''; }
            rz_dist_report((string)$argv[2], (string)$argv[3], (string)$argv[4], $msg);
            echo json_encode(['ok' => true]), "\n"; exit(0);
        }
        fwrite(STDERR, "Aufruf: php tools/regeln.php export ZIEL | gemeldet ZIEL HASH ok|same|fehler\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
        exit(1);
    }
}
