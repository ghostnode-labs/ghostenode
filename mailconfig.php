<?php
/**
 * 📱 Automatische Einrichtung der Mail-Programme (9.6) – ohne Passwörter:
 *   mailconfig.php?t=thunderbird   Mozilla-Autoconfig (config-v1.1.xml) – auch unter /.well-known/autoconfig/mail/config-v1.1.xml und
 *                                  https://autoconfig.<domain>/mail/config-v1.1.xml (nginx-Block des Root-Scripts)
 *   mailconfig.php?t=outlook       Outlook-Autodiscover (POX) – auch unter /autodiscover/autodiscover.xml und autodiscover.<domain>
 *   mailconfig.php?t=apple         Apple-Konfigurationsprofil (.mobileconfig) für das eigene Konto – nur angemeldet
 * Solange die Mail-Programme auf dem Server aus sind („ghostnode mail programme an“), antwortet alles mit 404.
 * <title>Mail-Einrichtung</title>
 */
$t = (string)($_GET['t'] ?? '');
if ($t === 'apple') { require_once __DIR__ . '/inc/core/common.php'; require_once __DIR__ . '/inc/core/pages.php'; }
else require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/market.php';   // mk_base_url
require_once __DIR__ . '/inc/modules/mailprog.php';

header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
if (!mp_enabled() || !in_array($t, ['thunderbird', 'outlook', 'apple'], true)) {
    http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Not Found\n"; exit;
}
if ($t === 'thunderbird') {
    header('Content-Type: text/xml; charset=utf-8'); header('Cache-Control: public, max-age=3600');
    echo mp_autoconfig_xml(rtrim(mk_base_url(), '/') . '/postfach.php?ordner=programme'); exit;
}
if ($t === 'outlook') {
    header('Content-Type: text/xml; charset=utf-8'); header('Cache-Control: no-store');
    echo mp_autodiscover_xml(mp_autodiscover_email((string)file_get_contents('php://input', false, null, 0, 8193))); exit;
}
auth_require_setup();
$me = current_user();
if (!$me) { header('Location: admin.php?next=' . urlencode('postfach.php?ordner=programme')); exit; }
if (vo_active()) render_notice_page(403, '⛔', 'Nur ansehen', VO_MSG);   // Einrichtungs-Profil des echten Kontos
header('Content-Type: application/x-apple-aspen-config; charset=utf-8');
header('Content-Disposition: attachment; filename="ghostnode-mail.mobileconfig"');
header('Cache-Control: private, no-store');
echo mp_mobileconfig($me);
