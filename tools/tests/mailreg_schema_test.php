<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test: Migration der Tabelle mailreg_requests von Schema 1 auf 2 (Spalten rl_applied, rl_at additiv, Daten bleiben).
 *   php tools/tests/mailreg_schema_test.php   |   php tools/ci/my.php tools/tests/mailreg_schema_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmrgs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('MCOW_ENV_FILE', $tmp . '/mailcow.env');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/mailreg.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$db = site_db();
$db->exec("CREATE TABLE IF NOT EXISTS mailreg_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, lpart TEXT NOT NULL, dom TEXT NOT NULL,
    address TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'offen', slot TEXT, quota_mb INTEGER NOT NULL DEFAULT 1024, mc_state INTEGER NOT NULL DEFAULT 0,
    tries INTEGER NOT NULL DEFAULT 0, last_err TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', decided_by INTEGER NOT NULL DEFAULT 0,
    decided_at INTEGER NOT NULL DEFAULT 0, pw_set INTEGER NOT NULL DEFAULT 0, rules_ok INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0,
    updated INTEGER NOT NULL DEFAULT 0)");
$db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_mailreg_slot ON mailreg_requests (slot)');
$db->prepare("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, slot) VALUES (1, 'alt', 'example.org', 'alt@example.org', 'aktiv', 'alt@example.org')")->execute();
set_setting('mailreg_schema', '1');
t(!in_array('rl_applied', db_columns($db, 'mailreg_requests'), true), 'Ausgangslage: Schema 1 ohne rl_applied');
mrg_schema();
t(!array_diff(['rl_applied', 'rl_at'], db_columns($db, 'mailreg_requests')) && setting('mailreg_schema') === MRG_SCHEMA && (int)$db->query('SELECT rl_applied FROM mailreg_requests')->fetchColumn() === 0
    && (string)$db->query('SELECT address FROM mailreg_requests')->fetchColumn() === 'alt@example.org', 'Migration: Spalten ergänzt, vorhandene Zeile bleibt (rl_applied 0)');
exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
