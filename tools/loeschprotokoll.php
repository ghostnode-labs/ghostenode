<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Lösch-Protokoll gegen das Wiederauftauchen gelöschter Konten nach einer Rückspielung (Art. 17 DSGVO) – nur Kommandozeile.
 * Aufgerufen vom Root-Skript als Web-Benutzer (server/module/38-backupcfg.sh, server/libexec/ghostnode-backup.sh).
 *
 *   php tools/loeschprotokoll.php abgleich --tage=N   Zeilen „Nummer<TAB>Zeitpunkt<TAB>Konto angelegt“ von stdin (Kopie außerhalb der Webseite)
 *                                                     übernehmen, Abgelaufenes entfernen, alle Einträge ausgeben
 *   php tools/loeschprotokoll.php anwenden            wieder aufgetauchte Konten erneut löschen (Zeilen von stdin zählen mit) und
 *                                                     die angeschlossenen Dienste noch einmal beauftragen (konto_dienste.php)
 *   php tools/loeschprotokoll.php pruefen             nur melden, ändert nichts
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/core/auth.php';
require_once __DIR__ . '/../inc/modules/konto_loeschen.php';

$cmd = (string)($argv[1] ?? '');
/** Zeilen „Nummer<TAB>Zeitpunkt<TAB>Konto angelegt“ von stdin, nur plausible */
$lesen = function (): array {
    $out = [];
    for ($i = 0; $i < 100000 && ($line = fgets(STDIN, 200)) !== false; $i++) {
        $p = explode("\t", rtrim($line, "\r\n"));
        if (count($p) === 3 && kl_protokoll_ok($p[0], $p[1], $p[2])) $out[] = ['uid' => (int)$p[0], 'zeit' => (int)$p[1], 'seit' => $p[2]];
    }
    return $out;
};
try {
    if ($cmd === 'abgleich') {
        $tage = 0;
        foreach (array_slice($argv, 2) as $a) if (preg_match('/^--tage=([1-9][0-9]{0,3})$/', $a, $m)) $tage = (int)$m[1];
        $frist = kl_protokoll_frist($tage); $grenze = time() - $frist * 86400; $alle = []; $fehler = false;
        foreach ($lesen() as $e) {
            if ($e['zeit'] < $grenze) continue;
            $alle[$e['uid'] . '-' . $e['zeit']] = $e;
            if (!kl_protokoll_schreiben($e['uid'], $e['seit'], $e['zeit'])) $fehler = true;
        }
        kl_protokoll_aufraeumen($frist);
        foreach (kl_protokoll_lesen() as $e) if ($e['zeit'] >= $grenze) $alle[$e['uid'] . '-' . $e['zeit']] = $e;
        if (file_exists(kl_protokoll_dir()) && !(is_dir(kl_protokoll_dir()) && is_writable(kl_protokoll_dir()))) $fehler = true;
        // immer die Vereinigung ausgeben – auch wenn data/ nicht schreibbar ist, verliert die Kopie nichts
        foreach ($alle as $e) fwrite(STDOUT, $e['uid'] . "\t" . $e['zeit'] . "\t" . $e['seit'] . "\n");
        if ($fehler) { fwrite(STDERR, "✖ data/loeschprotokoll ist nicht beschreibbar.\n"); exit(1); }
    } elseif ($cmd === 'anwenden' || $cmd === 'pruefen') {
        $mehr = stream_isatty(STDIN) ? [] : $lesen();
        $r = kl_nachloeschen($cmd === 'pruefen', $mehr);
        $n = 0;
        if ($cmd === 'anwenden') {   // auch die Dienste: ein zurückgespielter Dienst kann das Konto noch oder wieder haben
            require_once __DIR__ . '/../inc/modules/konto_dienste.php';
            $n = kdl_nachlegen(array_column(array_merge(kl_protokoll_lesen(), $mehr), 'uid'), KDL_ROOT, $mehr);
            kdl_frueher_erfassen($mehr);
        }
        $liste = fn(array $a) => $a ? ' (#' . implode(', #', $a) . ')' : '';
        fwrite(STDOUT, 'Lösch-Protokoll: ' . $r['eintraege'] . ' Einträge, wieder aufgetaucht: ' . count($r['gefunden']) . $liste($r['gefunden'])
            . ($cmd === 'anwenden' ? ' · erneut gelöscht: ' . count($r['geloescht']) . ($r['offen'] ? ' · noch offen: ' . count($r['offen']) . $liste($r['offen']) : '') . ($n ? ' · Lösch-Aufträge an die Dienste: ' . $n : '') : '') . "\n");
        exit($cmd === 'anwenden' && $r['offen'] ? 1 : 0);
    } else { fwrite(STDERR, "Aufruf: php tools/loeschprotokoll.php abgleich --tage=N | anwenden | pruefen\n"); exit(2); }
} catch (Throwable $e) { fwrite(STDERR, '✖ ' . $e->getMessage() . "\n"); exit(1); }
