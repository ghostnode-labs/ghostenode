<?php
/**
 * ✉️ Mailcow ↔ Webseite – nur für ghostnode-root.sh und den Aufgabenplaner (Kommandozeile, als Benutzer der Webseite):
 *   php tools/mailcow.php status                 Stand (ohne Geheimnisse): eingerichtet, aktiv, Postfächer, letzter Abgleich
 *   php tools/mailcow.php export                 Soll-Stand als Zeilen (D Domain · M Postfach Konto Stand [alte Adresse] · X Admin-Postfach ·
 *                                                N no-reply · A Alias Ziel · G Mitglied der Admin-Gruppe)
 *   php tools/mailcow.php sync                   Abgleich Webseite → Mailcow jetzt (Domains, Postfächer, Aliasse, Admin-Postfach); Code 1 bei Fehlern
 *   php tools/mailcow.php boxes                  bestätigte Postfächer: „Konto-ID Adresse Stand“ (für die Übernahme alter Maildirs)
 *   php tools/mailcow.php maildir --dir=ORDNER   Mails der Webseiten-Datenbank je Postfach als Maildir schreiben (für „doveadm import“)
 *   php tools/mailcow.php oidc ensure --url=https://mail.<domain> --base=https://<domain> [--rotate]
 *       legt die OIDC-App „✉️ GhostNode-Mail (Mailcow)“ an (Rechte mail.webmail oder mail.send). Ausgabe (JSON, nur stdout – das
 *       Root-Script gibt das Geheimnis direkt an die Mailcow-API weiter, nie ins Protokoll):
 *       {"client_id","secret" | "","created","issuer","authorize_url","token_url","userinfo_url","redirect_url"}
 *   php tools/mailcow.php oidc an|aus            Postfächer auf die Anmeldung über GhostID umstellen (erst wenn Mailcow den Anbieter kennt)
 *   php tools/mailcow.php oidc remove            App löschen (alle Mailcow-Anmeldungen über GhostID enden)
 *   php tools/mailcow.php domain list            Domains in Mailcow: „domain ghostnode|zusatz an|aus Postfächer“
 *   php tools/mailcow.php domain add DOMAIN      Zusatzdomain + DKIM-Schlüssel anlegen (idempotent); Ausgabe: created=, dkim_created=,
 *                                                selector=, dkim_txt= (öffentlicher Schlüssel für den DNS-Eintrag)
 *   php tools/mailcow.php domain fueralle DOMAIN an|aus   zweite Adresse für alle Konten auf dieser Domain
 * Logik: inc/modules/mailcow.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oidc.php';
require_once __DIR__ . '/../inc/modules/mailcow.php';

/** nur https://host (ohne Pfad, Abfrage, Zugangsdaten, Port) */
function mcow_cli_url(string $u): string {
    $u = rtrim(trim($u), '/');
    if ($u === '' || strlen($u) > 200) return '';
    $p = parse_url($u);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['path']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
    return preg_match('/^[a-z0-9.-]+$/i', $p['host']) ? 'https://' . strtolower($p['host']) : '';
}

$cmd = $argv[1] ?? '';
$sub = $cmd === 'oidc' ? ($argv[2] ?? '') : '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
try {
    if ($cmd === 'status') {
        $db = site_db();
        $c = fn(int $s) => (int)$db->query('SELECT COUNT(*) FROM mailcow_box WHERE state = ' . $s)->fetchColumn();
        $l = mcow_last_sync();
        echo 'eingerichtet=' . (mcow_installed() ? 'ja' : 'nein') . "\naktiv=" . (mcow_active() ? 'ja' : 'nein') . "\ndomain=" . (mail_domain() ?: '-')
            . "\npostfaecher_an=" . $c(1) . "\npostfaecher_nur_empfang=" . $c(2) . "\npostfaecher_gesperrt=" . $c(0)
            . "\nanmeldung=" . (setting('mailcow_oidc_on', '0') === '1' && setting('mailcow_oidc_client', '') !== '' ? 'GhostNode (OIDC)' : 'Mailcow-Passwort')
            . "\nletzter_abgleich=" . ($l ? date('d.m.Y H:i', (int)$l['t']) . ' (' . (!empty($l['ok']) ? 'ok' : (int)$l['errors'] . ' Fehler') . ', ' . (int)$l['changes'] . ' Änderungen)' : '-') . "\n";
        exit(0);
    }
    if ($cmd === 'export') { foreach (mcow_export() as $l) echo $l, "\n"; exit(0); }
    if ($cmd === 'boxes') { foreach (mcow_boxes() as $id => $b) echo $id, ' ', $b['address'], ' ', (int)$b['state'], "\n"; exit(0); }
    if ($cmd === 'sync') {
        $r = mcow_sync();
        if ($r['skipped'] !== '') { echo $r['skipped'], "\n"; exit(0); }
        echo $r['created'] . ' angelegt, ' . $r['updated'] . ' geändert, ' . $r['renamed'] . ' umbenannt, ' . $r['locked'] . ' gesperrt, ' . $r['aliases'] . " Aliasse\n";
        foreach ($r['errors'] as $e) fwrite(STDERR, '✖ ' . $e . "\n");
        exit($r['ok'] ? 0 : 1);
    }
    if ($cmd === 'maildir') {
        $dir = (string)($opt['dir'] ?? '');
        if ($dir === '' || $dir[0] !== '/' || strpos($dir, '..') !== false || !is_dir($dir) || !is_writable($dir)) throw new InvalidArgumentException('--dir=ORDNER fehlt oder ist nicht beschreibbar.');
        foreach (mcow_boxes() as $id => $b) { if ((int)$b['state'] < 1) continue; echo $b['address'], ' ', mcow_export_maildir((int)$id, (string)$b['address'], $dir), "\n"; }
        exit(0);
    }
    if ($cmd === 'oidc' && $sub === 'ensure') {
        $url = mcow_cli_url((string)($opt['url'] ?? ''));
        if ($url === '') throw new InvalidArgumentException('--url=https://mail.<domain> fehlt oder ist ungültig.');
        // Adresse der Webseite: auf der Kommandozeile gibt es keinen Host – ohne --base käme „http://localhost/<Pfad>/tools“ heraus
        $base = mcow_cli_url((string)($opt['base'] ?? ''));
        if ($base === '') throw new InvalidArgumentException('--base=https://<domain der Webseite> fehlt oder ist ungültig.');
        $_SERVER['HTTP_HOST'] = (string)parse_url($base, PHP_URL_HOST); $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/index.php';
        $r = oidc_service_client('mailcow', $url, isset($opt['rotate']));
        oidc_key();   // Schlüssel jetzt erzeugen (nicht erst bei der ersten Anmeldung)
        $b = oidc_base();
        echo json_encode($r + ['issuer' => $b, 'authorize_url' => $b . '/oauth/authorize', 'token_url' => $b . '/oauth/token', 'userinfo_url' => $b . '/oauth/userinfo', 'redirect_url' => $url], JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    }
    if ($cmd === 'oidc' && in_array($sub, ['an', 'aus'], true)) { set_setting('mailcow_oidc_on', $sub === 'an' ? '1' : '0'); echo 'mailcow_oidc_on=' . setting('mailcow_oidc_on', '0') . "\n"; exit(0); }
    if ($cmd === 'oidc' && $sub === 'remove') { set_setting('mailcow_oidc_on', '0'); echo json_encode(['removed' => oidc_service_client_remove('mailcow')]), "\n"; exit(0); }
    if ($cmd === 'domain' && ($argv[2] ?? '') === 'list') {
        foreach (mcow_domains() as $d => $x) echo $d, ' ', $x['ghostnode'] ? 'ghostnode' : 'zusatz', ' ', $x['active'] ? 'an' : 'aus', ' ', $x['mailboxes'], "\n";
        exit(0);
    }
    if ($cmd === 'domain' && ($argv[2] ?? '') === 'add') {
        $r = mcow_extra_domain((string)($argv[3] ?? ''));
        echo 'domain=', $r['domain'], "\ncreated=", $r['created'] ? 1 : 0, "\ndkim_created=", $r['dkim_created'] ? 1 : 0, "\nselector=", $r['selector'], "\ndkim_txt=", $r['dkim_txt'], "\n";
        exit(0);
    }
    if ($cmd === 'domain' && ($argv[2] ?? '') === 'fueralle' && in_array($argv[4] ?? '', ['an', 'aus'], true)) {
        $l = mcow_all_domain_set((string)$argv[3], $argv[4] === 'an');
        audit('GhostMail: zusätzliche Domains für alle', $l ? implode(',', $l) : 'aus', 'security', ['id' => null, 'username' => 'ghostnode mailcow']);
        echo 'fueralle=', implode(',', $l), "\n";
        exit(0);
    }
    fwrite(STDERR, "Aufruf: php tools/mailcow.php status | export | sync | boxes | maildir --dir=ORDNER | oidc ensure --url=https://mail.<domain> --base=https://<domain> [--rotate] | oidc an|aus | oidc remove | domain list | domain add DOMAIN | domain fueralle DOMAIN an|aus\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
    exit(1);
}
