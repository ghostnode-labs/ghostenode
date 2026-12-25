<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Alte Adresse des Con-Rechners: dauerhaft zum GhostPlaner (Abfrage bleibt erhalten). */
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: planer.php' . ($qs !== '' && !preg_match('/[\r\n]/', $qs) ? '?' . $qs : ''), true, 301);
exit;
