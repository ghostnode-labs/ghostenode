<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 Profilbilder im Webmail (SOGo): GET avatar-mail.php?h=<md5 der Adresse>&s=<px>&d=<404|…> → Profilbild des GhostNode-Kontos.
 * Nur über den nginx-Block vor Mailcow gedacht (/gn-avatar/<md5>); lesend, ohne Anmeldung, Einzelheiten in inc/modules/mailavatar.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/mailavatar.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') { http_response_code(405); exit; }
mav_serve($_GET, $_SERVER);
