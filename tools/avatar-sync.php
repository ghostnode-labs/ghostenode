<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6 Profilbilder → Dienste (Mastodon, Gameserver-Panel) – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite).
 * GhostNode ist die einzige Quelle: das Root-Script vergleicht die Versionen und setzt geänderte Bilder in den Diensten.
 *   php tools/avatar-sync.php list [--base=https://domain]   → {"v":1,"base":"…","users":{"<sub>":{"v":"<Version>","path":"/avatar.php?…"}}}
 *        sub = Konto-Nummer (= OIDC-„sub“, inc/modules/oidc.php); nur aktive Konten; der Pfad ist der signierte Bild-Link (128 px)
 *   php tools/avatar-sync.php png --sub=N [--size=512]       → PNG-Bytes auf stdout (Exit 1, wenn das Konto fehlt/gesperrt ist)
 *   php tools/avatar-sync.php log --dienst=mastodon|pelican < {"applied":["<sub>",…]}   → ein Eintrag im Protokoll der Webseite
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/avatar.php';

$args = array_slice($argv, 1);
$cmd = (string)($args[0] ?? '');
$opt = function (string $k, string $def = '') use ($args): string {
    foreach ($args as $a) if (strpos($a, '--' . $k . '=') === 0) return substr($a, strlen($k) + 3);
    return $def;
};
$base = $opt('base');
if ($base !== '') {
    if (!preg_match('#^https://[A-Za-z0-9.\-]+(:\d+)?$#', $base)) { fwrite(STDERR, "--base: nur https://host\n"); exit(2); }
    putenv('GN_SITE_URL=' . $base);
}
try {
    switch ($cmd) {
        case 'list':
            echo json_encode(['v' => 1, 'base' => av_base(), 'users' => av_sync_list()], JSON_UNESCAPED_SLASHES), "\n";
            exit(0);
        case 'png':
            $sub = $opt('sub');
            if (!preg_match('/^[0-9]{1,12}$/', $sub)) { fwrite(STDERR, "--sub fehlt\n"); exit(2); }
            $u = user_load((int)$sub);
            if (!$u || !(int)($u['active'] ?? 1)) { fwrite(STDERR, "Konto unbekannt\n"); exit(1); }
            [$bytes] = av_bytes((int)$sub, (int)($opt('size', '512') ?: 512), 'png');
            fwrite(STDOUT, $bytes);
            exit(0);
        case 'log':
            $dienst = $opt('dienst');
            if (!in_array($dienst, ['mastodon', 'pelican'], true)) { fwrite(STDERR, "--dienst=mastodon|pelican\n"); exit(2); }
            $in = json_decode((string)stream_get_contents(STDIN, 200000), true);
            $subs = array_values(array_filter(array_map('strval', (array)($in['applied'] ?? [])), fn($s) => (bool)preg_match('/^[0-9]{1,12}$/', $s)));
            if ($subs) audit('Profilbilder abgeglichen', ($dienst === 'mastodon' ? 'Mastodon' : 'Gameserver-Panel') . ': ' . count($subs) . ' Konto/Konten (#' . implode(', #', array_slice($subs, 0, 40)) . ')', 'info', ['id' => null, 'username' => 'ghostnode-root']);
            echo json_encode(['logged' => count($subs)]), "\n";
            exit(0);
    }
} catch (Throwable $e) { fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n"); exit(1); }
fwrite(STDERR, "Aufruf: php tools/avatar-sync.php list|png|log …\n");
exit(2);
