<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Supporter-Speicher für CryptPad – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite), Block „gn-docs“.
 *   php tools/docs-quota.php export   → JSON: {"v":1,"ok":true,"limit_mb":5000,"supporters":N,"with_key":M,"duplicates":0,
 *                                          "entries":[{"key":"<44 Zeichen>","limit_mb":5000,"plan":"supporter","note":"GhostNode-Supporter"}, …]}
 * Aufgenommen werden aktive, nicht gesperrte Konten mit Rolle „Supporter“ (auch eine von mehreren), Zugang zu den Dokumenten und eingetragenem
 * CryptPad-Schlüssel (Mein Bereich → Dokumente). Wer die Rolle verliert, fällt beim nächsten Abgleich heraus. Nur öffentliche Schlüssel, keine Geheimnisse.
 * Fehler → Ausgabe auf stderr, Exit 1 (das Root-Script behält dann die letzte gültige Liste).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/docs.php';

if (realpath($argv[0] ?? '') === __FILE__) {
    $cmd = $argv[1] ?? '';
    try {
        if ($cmd === 'export') { echo json_encode(docs_supporters_export(), JSON_UNESCAPED_SLASHES), "\n"; exit(0); }
        fwrite(STDERR, "Aufruf: php tools/docs-quota.php export\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
        exit(1);
    }
}
