<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Umzug der Webseiten-Föderation zu GhostSocials von der Kommandozeile (Etappe R6b; Logik: inc/modules/apmove.php). Nicht über den Browser erreichbar.
 *
 *   php tools/apmove.php status                  Stand: wer ist dran, wer ist umgezogen/stillgelegt, Mikroblog eingefroren?
 *   php tools/apmove.php run [N]                 bis zu N (Standard 5) Actors umziehen (Alias bei GhostSocials, dann gestaffelter Move)
 *   php tools/apmove.php one <Benutzernummer>    genau einen Actor (auch „nicht verknüpft“ sofort erneut fragen)
 *   php tools/apmove.php freeze | unfreeze       Mikroblog der Webseite einfrieren bzw. wieder öffnen
 * Der Befehl braucht eingeschaltetes ActivityPub und eine eingerichtete Server-Schnittstelle (sozapi). Vor dem ersten Lauf: `ghostnode backup`.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../inc/core/common.php';
db_load_modules();
require_once __DIR__ . '/../inc/modules/apmove.php';

$cmd = $argv[1] ?? 'status';
$say = function (string $s) { fwrite(STDOUT, $s . "\n"); };
try {
    switch ($cmd) {
        case 'status': {
            $o = apm_overview();
            $say('ActivityPub: ' . (ap_enabled() ? 'an' : 'aus') . ' · Mikroblog: ' . ($o['frozen'] ? 'eingefroren' : 'offen') . ' · Move-Zustellungen offen: ' . $o['move_queue']);
            foreach ($o['candidates'] as $c) $say(sprintf('  offen   @%-24s uid %-6d %d Follower%s %s', $c['slug'], $c['uid'], $c['followers'], $c['live'] ? '' : ' (nicht ausgeliefert)', $c['state'] !== '' ? '[' . $c['state'] . ']' : ''));
            foreach ($o['rows'] as $r) if (in_array($r['state'], ['moved', 'retired'], true)) $say(sprintf('  %-7s @%-24s uid %-6d Alt-Antwort bis %s', $r['state'], $r['slug'], $r['user_id'], $r['state'] === 'moved' ? date('Y-m-d', (int)$r['legacy_until']) : '-'));
            break;
        }
        case 'run': $say(apm_run(max(1, min(50, (int)($argv[2] ?? APM_BATCH))))); break;
        case 'one': $say(apm_run(1, max(1, (int)($argv[2] ?? 0)), true)); break;
        case 'freeze': set_setting('comm_microblog_frozen', '1'); apm_audit('ActivityPub', 'microblog_freeze – eingefroren (Befehl tools/apmove.php)'); $say('Mikroblog der Webseite eingefroren.'); break;
        case 'unfreeze': set_setting('comm_microblog_frozen', '0'); apm_audit('ActivityPub', 'microblog_freeze – wieder offen (Befehl tools/apmove.php)'); $say('Mikroblog der Webseite offen.'); break;
        default: fwrite(STDERR, "Unbekannter Befehl. status | run [N] | one <uid> | freeze | unfreeze\n"); exit(1);
    }
} catch (Throwable $e) { fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n"); exit(1); }
