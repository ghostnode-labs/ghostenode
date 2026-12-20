<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Frühere 18+-Galerie – seit „Medien“ (Besitzerin 2026-12-07) nur noch eine Weiterleitung nach medien.php, damit Lesezeichen und
 * Links aus App/Bot weiter gehen. Keine Torlockerung: welcher Modus gilt, entscheidet medien.php bei jeder Anfrage selbst.
 *   nsfw.php                → medien.php?modus=nsfw, wenn JETZT alle Tore erfüllt sind (nsfw.browse + Verified 18+ + Panik aus); sonst medien.php (SFW)
 *   nsfw.php?img=…&s=…      → medien.php?img=…&s=… (307; die alte Signatur gilt dort nur im NSFW-Modus)
 *   POST                    → 307 nach medien.php (Anfrage bleibt gleich, CSRF prüft medien.php)
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/medien.php';
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { header('Location: medien.php', true, 307); exit; }
if (isset($_GET['img'])) {
    $q = ['img' => (string)$_GET['img'], 's' => (string)($_GET['s'] ?? '')] + (($_GET['m'] ?? '') === 'sfw' ? ['m' => 'sfw'] : []);
    header('Location: medien.php?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), true, 307);
    exit;
}
auth_require_setup();
require_once __DIR__ . '/inc/modules/hebel18.php';
hb18_warn_exit(current_user(), 'nsfw.php');   // 🔞 18+-Sperre Stufe 3: Gäste und Unverifizierte bekommen die Warnseite (kein Inhalt)
$G = medien_gate(current_user());
header('Location: medien.php' . ($G['nsfw_ok'] ? '?modus=nsfw' : ''), true, 302);
exit;
