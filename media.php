<?php
/**
 * 9.3 Bilder aus Wettbewerben, Showcase und Tutorials (inc/modules/gnmedia.php): GET media.php?i=<24 hex>.
 * Nur geprüfte, neu kodierte Bilder; eigene Sicherheits-Kopfzeilen (nosniff, Sandbox-CSP). Keine Seite – nicht im Menü/Register.
 */
require_once __DIR__ . '/inc/modules/gnmedia.php';
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) { http_response_code(405); exit; }
ip_block_check();
if (nw_rate_over('gm-img|' . client_ip(), 600)) { http_response_code(429); header('Retry-After: 30'); exit; }
gm_img_serve((string)($_GET['i'] ?? ''));
