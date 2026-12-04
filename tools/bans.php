<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6 GhostNode-Bann → Mastodon – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block „gn-bann“).
 *   php tools/bans.php export            → {"v":1,"jobs":[{"id":N,"action":"suspend|unsuspend","sub":"<Konto-Nummer>","reason":"…","delete":"YYYY-MM-DD|nie"}]}
 *        nur fällige, offene Aufträge; sub = OIDC-„sub“ = Konto-Nummer der Webseite; delete = Löschdatum für Mastodon (nur dauerhafte Banne)
 *   php tools/bans.php ack < {"done":[id…],"failed":{"id":"Meldung"}}   → {"done":n,"failed":n} (Bann-Protokoll + Ereignis-Log)
 *   php tools/bans.php status            → {"active":n,"open":n,"delete_days":n}
 * Abgelaufene zeitliche Sperren hebt „export“ vorher auf (dann steht das Entsperren gleich mit in der Liste).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/bans.php';

$cmd = (string)($argv[1] ?? '');
try {
    switch ($cmd) {
        case 'export':
            ban_expire_due();
            echo json_encode(['v' => 1, 'jobs' => ban_mstdn_export()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
            exit(0);
        case 'ack':
            $in = json_decode((string)stream_get_contents(STDIN, 200000), true);
            if (!is_array($in)) { fwrite(STDERR, "JSON erwartet\n"); exit(2); }
            echo json_encode(ban_mstdn_ack($in)), "\n";
            exit(0);
        case 'status':
            $db = site_db();
            echo json_encode(['active' => (int)$db->query("SELECT COUNT(*) FROM bans WHERE state = 'active'")->fetchColumn(),
                              'open' => (int)$db->query("SELECT COUNT(*) FROM ban_jobs WHERE done = 0 AND target = 'mastodon'")->fetchColumn(),
                              'delete_days' => ban_mstdn_days()]), "\n";
            exit(0);
    }
} catch (Throwable $e) { fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n"); exit(1); }
fwrite(STDERR, "Aufruf: php tools/bans.php export|ack|status\n");
exit(2);
