<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Storagebox-Galerie im Hintergrund (systemd-Timer ghostnode-medien-box, als Webseiten-Benutzer):
 *   php tools/medien-box.php lauf      einlesen, wenn fällig (alle 15 Minuten) oder verlangt; Vorschauen vorab erzeugen
 *   php tools/medien-box.php status    Zustand ohne Geheimnisse
 *   php tools/medien-box.php konto     nur der eingetragene Sub-Account oder „-“ (Vergleich im Root-Script)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
@set_time_limit(0);
@ini_set('memory_limit', '768M');
require __DIR__ . '/../inc/core/pages.php';
require __DIR__ . '/../inc/modules/vrchat.php';
require __DIR__ . '/../inc/modules/nexusacct.php';
require __DIR__ . '/../inc/modules/medien_box_bild.php';

$cmd = $argv[1] ?? '';
if ($cmd === 'lauf') {
    $line = mbx_run();
    if ($line !== '') echo $line . "\n";
    exit(0);
}
if ($cmd === 'konto') {
    $k = (string)(mbx_cfg()['user'] ?? '');
    echo $k !== '' ? $k : '-', "\n";
    exit(0);
}
if ($cmd === 'status') {
    $c = mbx_card_state();
    echo 'Zugang:      ' . ($c['verbunden'] ? 'verbunden (nur lesen)' : ($c['has_pw'] ? 'eingetragen, nicht aktiv' : 'keiner')) . "\n";
    echo 'Stand:       ' . $c['info'] . "\n";
    echo 'Cache:       ' . (int)round((int)@file_get_contents(mbx_dir() . '/size') / 1048576) . ' MB von ' . $c['cap_mb'] . " MB\n";
    exit(0);
}
fwrite(STDERR, "Aufruf: php tools/medien-box.php lauf|status|konto\n");
exit(2);
