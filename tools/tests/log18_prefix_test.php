<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Protokoll → Discord: 18+-Einträge bleiben erkannt, und „detail“ darf für den GhostStrip-Chat mit altem („🔞 “) wie neuem („18+ “) Vorsatz mit.
 *   php tools/tests/log18_prefix_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
require realpath(__DIR__ . '/../..') . '/inc/core/logs.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
foreach (['🔞 ', '18+ '] as $v) {
    $a = $v . 'GhostStrip Chat: Verwaltung abgelehnt';
    t(log_is_nsfw($a), "als 18+ erkannt: Vorsatz „{$v}“");
    t(log_nsfw_detail_ok($a), "Einzelheiten erlaubt: Vorsatz „{$v}“");
    $e = log_discord_entry(['ts' => 1, 'nsfw' => 1, 'action' => $a, 'actor' => 'a', 'target' => '', 'result' => '', 'level' => 'security', 'detail' => 'Geraet-Freigabe', 'area' => 'nsfw']);
    t($e['action'] === '🔞 ***' && $e['detail'] === '' && ($e['klartext']['detail'] ?? '') === 'Geraet-Freigabe', "offen nur „🔞 ***“, Klartext mit Einzelheiten: Vorsatz „{$v}“");
}
t(!log_nsfw_detail_ok('18+ Irgendwas: x') && !log_nsfw_detail_ok('🔞 Irgendwas: x'), 'andere 18+-Aktionen ohne Einzelheiten');
echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
