<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Erzeugt server/searxng/sperrliste.json aus inc/modules/searchblock.php (Begriffe aus den Sperrlisten der Galerie).
//   php tools/gs-sperrliste.php            schreibt die Datei
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!defined('DATA_DIR')) define('DATA_DIR', sys_get_temp_dir() . '/gn-sperrliste-' . getmypid());
require_once dirname(__DIR__) . '/inc/modules/searchblock.php';
function gs_sperrliste_json(): string { return json_encode(sb_rules(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"; }
if (realpath($argv[0] ?? '') === __FILE__) {
    file_put_contents(dirname(__DIR__) . '/server/searxng/sperrliste.json', gs_sperrliste_json());
    echo "server/searxng/sperrliste.json geschrieben\n";
}
