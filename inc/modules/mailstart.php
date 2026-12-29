<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ✉️ Startseite einer zweiten Mail-Domain (https://<Mail-Domain>/, „ghostnode mailcow domain seite <domain> an“) – eigene Umsetzung.
 *
 * Nur Verweise: Webmail (GhostMail/Mailcow), „Postfach anlegen“ (inc/modules/mailreg.php auf der Hauptseite), Mail-Programm, Impressum,
 * Datenschutz. Keine Eingaben, keine Sitzung, keine Cookies, kein JavaScript, keine fremden Server.
 * Domain und Hauptadresse kommen ausschließlich aus dem nginx-Block des Root-Scripts (FastCGI-Parameter), nie aus dem Host-Kopf.
 */
require_once __DIR__ . '/mailreg.php';
require_once __DIR__ . '/../core/accounts.php';

/** Werte aus dem nginx-Block → [Domain, Hauptadresse] oder null (Aufruf ohne diesen Block: die Seite gibt es nicht) */
function mst_request(array $server): ?array {
    $dom = (string)($server['GN_MAILSTART_DOMAIN'] ?? '');
    $site = (string)($server['GN_MAILSTART_SITE'] ?? '');
    if (!mrg_domain_ok($dom) || !preg_match('#^https://[a-z0-9.\-]+$#', $site)) return null;
    return [$dom, $site];
}

/** Ziele der Seite; '' = Knopf/Verweis gibt es nicht. Ist etwas nicht lesbar, bleibt die Seite ohne diesen Teil stehen. */
function mst_links(string $dom, string $site): array {
    $webmail = ''; $register = '';
    try { if (mcow_installed()) $webmail = mcow_urls()['sogo']; } catch (Throwable $e) { /* Webmail-Adresse nicht lesbar */ }
    $alle = false; $konto = '';
    try {
        // Zweite Adresse für alle: statt eines Antrags einfach ein Konto (nur, wenn die Registrierung offen ist)
        $alle = mcow_installed() && in_array($dom, mcow_all_domains(), true);
        if ($alle) { if (acc_open()) $konto = $site . '/admin.php?signup=1'; }
        // „Postfach anlegen“ nur, wenn die Anträge an sind und genau diese Domain freigegeben ist
        elseif (mrg_enabled() && in_array($dom, mrg_domains(), true)) $register = $site . '/me.php?tab=ghostmail&domain=' . rawurlencode($dom);
    } catch (Throwable $e) { /* Datenbank nicht erreichbar */ }
    return ['webmail' => $webmail, 'register' => $register, 'alle' => $alle, 'konto' => $konto, 'haupt' => $alle ? mail_domain() : '', 'programm' => $site . '/me.php?tab=ghostmail',
        'impressum' => $site . '/impressum.php', 'datenschutz' => $site . '/datenschutz.php'];
}

function mst_html(string $dom, string $site): string {
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $l = mst_links($dom, $site);
    $acts = ($l['webmail'] !== '' ? '<a class="btn main" href="' . $h($l['webmail']) . '">Anmelden</a>' : '')
        . ($l['register'] !== '' ? '<a class="btn" href="' . $h($l['register']) . '">Postfach anlegen</a>' : '')
        . ($l['konto'] !== '' ? '<a class="btn" href="' . $h($l['konto']) . '">Konto erstellen</a>' : '');
    return '<!doctype html><html lang="de" data-no-sitenav><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="dark"><title>' . $h($dom) . ' · E-Mail</title><link rel="icon" href="/bild.svg" type="image/svg+xml"><link rel="stylesheet" href="/start.css"></head>'
        . '<body><main id="main"><img src="/bild.svg" alt="" width="72" height="72"><h1>' . $h($dom) . '</h1>'
        . '<p>Deine E-Mail-Adresse @' . $h($dom) . ' – auf den eigenen Servern von GhostNode.</p>'
        . ($acts !== '' ? '<div class="acts">' . $acts . '</div>' : '')
        . ($l['register'] !== '' ? '<p class="muted">Zum Anlegen eines Postfachs meldest du dich auf GhostNode mit deiner GhostID an.</p>' : '')
        . ($l['alle'] ? '<p class="muted">Jedes GhostNode-Konto hat ein Postfach mit zwei Adressen: name@' . $h($l['haupt']) . ' und name@' . $h($dom) . '.'
            . ($l['webmail'] !== '' ? ' Du hast schon ein Konto? Dann nimm „Anmelden“.' : '') . '</p>' : '')
        . '<p><a class="more" href="' . $h($l['programm']) . '">Mail-Programm einrichten</a></p>'
        . '</main><footer><a href="' . $h($l['impressum']) . '">Impressum</a><a href="' . $h($l['datenschutz']) . '">Datenschutz</a></footer></body></html>';
}
