<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Neutraler Dateiname: die Befehlszeile erscheint in der Prozessanzeige der Zentrale.
 * Bluesky-Sicherung im Hintergrund (systemd-Timer, als Webseiten-Benutzer; ohne Datenbank):
 *   php tools/zusatz93.php taeglich   der tägliche Lauf
 *   php tools/zusatz93.php auftrag    nur wenn ein Auftrag vorliegt (Knopf „Jetzt sichern“ bzw. Fortsetzen)
 *   php tools/zusatz93.php alter      „-“ (aus) oder Sekunden seit der letzten guten Sicherung (für „ghostnode check“)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../inc/modules/sky_sicherung.php';

$cmd = $argv[1] ?? '';
if ($cmd === 'taeglich' || $cmd === 'auftrag') {
    set_time_limit(0);
    ini_set('memory_limit', '768M');
    umask(0077);
    $line = skys_run($cmd === 'taeglich');
    if ($line !== '') echo $line, "\n";
    exit(0);
}
if ($cmd === 'alter') {
    $c = skys_cfg();
    echo !$c['an'] ? '-' : max(0, skys_now() - ((int)skys_stand()['letzter_ok'] ?: (int)$c['an_seit'])), "\n";
    exit(0);
}
fwrite(STDERR, "Aufruf: php tools/zusatz93.php taeglich|auftrag|alter\n");
exit(2);
