<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Mastodon-Abgleich – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite), Block „gn-mastodon“.
 *   php tools/mastodon-roles.php export          → Soll-Stand der Rollen {"v":1,"map":{…},"roles":{"<sub>":"<Rolle>"}}
 *   php tools/mastodon-roles.php iftas-config    → {"on":true,"url":"https://…"}
 *   php tools/mastodon-roles.php iftas-set an|aus → Sperrliste ein-/ausschalten (protokolliert)
 *   php tools/mastodon-roles.php autoup-config   → {"on":true} (automatische Updates, Schalter der Zentrale)
 *   php tools/mastodon-roles.php autoup-set an|aus → Schalter setzen (protokolliert; Befehl ghostnode mastodon autoupdate an|aus)
 *   php tools/mastodon-roles.php log < {"events":[{"a":"roles|iftas|suspend|unsuspend","d":"…"}]}   → Protokoll (Admin → Protokoll)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';
require_once __DIR__ . '/../inc/modules/mstdn.php';

if (realpath($argv[0] ?? '') === __FILE__) {
    $cmd = $argv[1] ?? '';
    try {
        if ($cmd === 'export') { echo json_encode(mstdn_roles_export(), JSON_UNESCAPED_SLASHES), "\n"; exit(0); }
        if ($cmd === 'iftas-config') { echo json_encode(mstdn_iftas_config(), JSON_UNESCAPED_SLASHES), "\n"; exit(0); }
        if ($cmd === 'iftas-set') {
            $on = in_array($argv[2] ?? '', ['an', 'on'], true);
            if (!$on && !in_array($argv[2] ?? '', ['aus', 'off'], true)) throw new InvalidArgumentException('an oder aus');
            set_setting('mstdn_iftas_on', $on ? '1' : '0');
            audit('Mastodon: Sperrliste', $on ? 'an (Befehl ghostnode mastodon sperrliste)' : 'aus (Befehl ghostnode mastodon sperrliste)', 'security', MSTDN_ROOT);
            echo json_encode(['on' => $on]), "\n"; exit(0);
        }
        if ($cmd === 'autoup-config') { echo json_encode(mstdn_autoup_config()), "\n"; exit(0); }
        if ($cmd === 'autoup-set') {
            $on = in_array($argv[2] ?? '', ['an', 'on'], true);
            if (!$on && !in_array($argv[2] ?? '', ['aus', 'off'], true)) throw new InvalidArgumentException('an oder aus');
            mstdn_autoup_set($on, MSTDN_ROOT, 'Befehl ghostnode mastodon autoupdate');
            echo json_encode(['on' => $on]), "\n"; exit(0);
        }
        if ($cmd === 'log') { echo json_encode(['logged' => mstdn_log(json_decode((string)stream_get_contents(STDIN), true) ?: [])]), "\n"; exit(0); }
        fwrite(STDERR, "Aufruf: php tools/mastodon-roles.php export|iftas-config|iftas-set|autoup-config|autoup-set|log\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
        exit(1);
    }
}
