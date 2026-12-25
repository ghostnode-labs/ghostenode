<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Lösch-Protokoll gegen das Wiederauftauchen gelöschter Konten nach einer Rückspielung (Art. 17 DSGVO) – nur Kommandozeile.
 * Aufgerufen vom Root-Skript als Web-Benutzer (server/module/38-backupcfg.sh, server/libexec/ghostnode-backup.sh).
 *
 *   php tools/loeschprotokoll.php abgleich --tage=N   Zeilen „Nummer<TAB>Zeitpunkt<TAB>Konto angelegt“ von stdin (Kopie außerhalb der Webseite)
 *                                                     übernehmen, Abgelaufenes entfernen, alle Einträge ausgeben
 *   php tools/loeschprotokoll.php anwenden            wieder aufgetauchte Konten erneut löschen
 *   php tools/loeschprotokoll.php pruefen             nur melden, ändert nichts
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/core/auth.php';
require_once __DIR__ . '/../inc/modules/konto_loeschen.php';

$cmd = (string)($argv[1] ?? '');
try {
    if ($cmd === 'abgleich') {
        $tage = KL_PROTOKOLL_TAGE;
        foreach (array_slice($argv, 2) as $a) if (preg_match('/^--tage=([1-9][0-9]{0,3})$/', $a, $m)) $tage = (int)$m[1];
        for ($i = 0; $i < 100000 && ($line = fgets(STDIN, 200)) !== false; $i++) {
            $p = explode("\t", rtrim($line, "\r\n"));
            if (count($p) === 3 && kl_protokoll_ok($p[0], $p[1], $p[2])) kl_protokoll_schreiben((int)$p[0], $p[2], (int)$p[1]);
        }
        kl_protokoll_aufraeumen($tage);
        foreach (kl_protokoll_lesen() as $e) fwrite(STDOUT, $e['uid'] . "\t" . $e['zeit'] . "\t" . $e['seit'] . "\n");
    } elseif ($cmd === 'anwenden' || $cmd === 'pruefen') {
        $r = kl_nachloeschen($cmd === 'pruefen');
        $liste = fn(array $a) => $a ? ' (#' . implode(', #', $a) . ')' : '';
        fwrite(STDOUT, 'Lösch-Protokoll: ' . $r['eintraege'] . ' Einträge, wieder aufgetaucht: ' . count($r['gefunden']) . $liste($r['gefunden'])
            . ($cmd === 'anwenden' ? ' · erneut gelöscht: ' . count($r['geloescht']) . ($r['offen'] ? ' · noch offen: ' . count($r['offen']) . $liste($r['offen']) : '') : '') . "\n");
        exit($cmd === 'anwenden' && $r['offen'] ? 1 : 0);
    } else { fwrite(STDERR, "Aufruf: php tools/loeschprotokoll.php abgleich --tage=N | anwenden | pruefen\n"); exit(2); }
} catch (Throwable $e) { fwrite(STDERR, '✖ ' . $e->getMessage() . "\n"); exit(1); }
