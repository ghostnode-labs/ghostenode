<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Konto löschen in den angeschlossenen Diensten (Art. 17 DSGVO) – Webseiten-Seite. Bestandsaufnahme: docs/konto-loeschen-dienste.md.
 *
 *  1. konto_loeschen() legt im Schritt „dienste“ je Dienst EINEN dauerhaften Auftrag an (Tabelle konto_dienste) und arbeitet sofort weiter – die
 *     Löschung auf der Webseite wartet nie auf einen Dienst.
 *  2. Das Root-Script (Block „gn-kontodienste“, jede Minute über den Agent) holt fällige Aufträge ab: tools/konto-dienste.php export → löscht → ack.
 *     Ein Auftrag geht erst hinaus, wenn das Konto auf der Webseite wirklich weg ist; steht unter der Nummer (wieder) ein Konto, wird nie gelöscht.
 *  3. GhostMail (Mailcow) erledigt die Webseite selbst über die lokale Mailcow-API, die sie für den Abgleich ohnehin hat (inc/modules/mailcow.php) –
 *     kein zusätzlicher Root-Weg.
 *
 * Zuordnung NUR über die feste Kennung: OIDC-„sub“ = Konto-Nummer (Dienste) bzw. die eigene Zuordnung Konto-Nummer → Adresse (mailcow_box, mailreg_requests).
 * Nie über gleichen Namen oder gleiche Mail. Uneindeutig, Admin-/System-Konto, fremde Mitnutzer → Stand „pruefen“ (Zentrale → Benutzer), nichts gelöscht.
 *
 * Frühere Löschungen (vor Einführung, Einstellung „kdl_seit“ aus Migration 43): Damals war zugesagt, die Dienst-Konten nur stillzulegen. Dafür entsteht nie
 * von selbst ein Auftrag – sie stehen gesammelt in der Zentrale (Zeile dienst = „alle“, Stand „frueher“), Besitzerin/RootAdmin entscheidet je Konto.
 *
 * Gespeichert wird nur Konto-Nummer, Dienst und (nur beim Postfach) die Adresse; erledigt = Zeile gelöscht.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/logs.php';

/** Dienst => [Name, Einstellung mit der OIDC-App ('' = eigene Prüfung), was unwiderruflich weg ist (Text vor dem Löschen)] */
const KDL_DIENSTE = [
    'nextcloud' => ['GhostCloud', 'nextcloud_oidc_client', 'alle Dateien, Kalender, Kontakte und Freigaben'],
    'mailcow'   => ['GhostMail', '', 'das Postfach mit allen Mails, Filtern und App-Passwörtern'],
    'postfach'  => ['Mail-Programme und Webmail', '', 'Mail-Kopien, Einstellungen und Adressbuch'],
    'matrix'    => ['GhostChat', 'matrix_oidc_client', 'das Chat-Konto; deine Nachrichten werden zurückgezogen, hochgeladene Dateien gelöscht'],
    'mastodon'  => ['GhostSocials', 'mastodon_oidc_client', 'das Konto mit allen Beiträgen, Medien und Folgen'],
    'pixelfed'  => ['GhostPictures', 'pixelfed_oidc_client', 'das Konto mit allen Bildern und Beiträgen'],
    'strip'     => ['GhostStrip', 'darkroom_oidc_client', 'das Konto mit allen Inhalten'],
    'docs'      => ['GhostPad', 'docs_oidc_client', 'das Konto – die Dokumente sind Ende-zu-Ende-verschlüsselt, das Team archiviert das Konto von Hand'],
    'pelican'   => ['GhostServers', 'pelican_oidc_client', 'das Panel-Konto und deine eigenen Gameserver samt Backups; Server mit Mitnutzern werden gesperrt und vom Team geprüft'],
    'vpn'       => ['GhostVPN', '', 'alle eingerichteten Geräte'],
];
const KDL_ROOT = ['mastodon', 'pixelfed', 'strip', 'matrix', 'nextcloud', 'docs', 'pelican', 'postfach', 'vpn'];   // führt das Root-Script aus
const KDL_INTERN = ['strip', 'vpn'];      // nie in der allgemeinen Ansicht nennen (Zentrale: nur Berechtigte)
const KDL_AUFGEBEN = 14 * 86400;          // so lange wird wiederholt, danach „von Hand prüfen“
const KDL_WARTEN_MAX = 3 * 86400;         // „läuft noch“ (z. B. große Löschung im Hintergrund) höchstens so lange, danach zählt es als Fehler
const KDL_EXPORT = 20;

class KdlError extends InvalidArgumentException {}

function kdl_now(): int { return (int)($GLOBALS['__kdl_now'] ?? time()); }   // Tests: $GLOBALS['__kdl_now']
/** Läuft hier das Root-Script (Status-Datei des Agents)? Dann bekommt jeder Dienst einen Auftrag – ob er eingerichtet ist, weiß der Server genau. */
function kdl_agent_da(): bool { return is_file((defined('SV_DIR') ? (string)SV_DIR : '/var/lib/ghostnode') . '/status.json'); }
/** Laut Webseite eingerichtet? */
function kdl_eingerichtet(string $d): bool {
    if ($d === 'mailcow') { require_once __DIR__ . '/mailcow.php'; return mcow_installed(); }
    if ($d === 'postfach') return setting('mailprog_on', '0') === '1' || setting('roundcube_oidc_client', '') !== '';
    if ($d === 'vpn') return is_file(defined('VPN_JSON') ? VPN_JSON : '/var/lib/ghostnode/vpn.json');
    $k = KDL_DIENSTE[$d][1] ?? '';
    return $k !== '' && setting($k, '') !== '';
}

// ---------------------------------------------------------------- Aufträge anlegen

/** Auftrag anlegen (gibt es ihn schon, bleibt er unverändert) → true = neu */
function kdl_neu(int $uid, string $dienst, string $kennung = '', string $grund = 'loeschung'): bool {
    if ($uid <= 0 || (!isset(KDL_DIENSTE[$dienst]) && $dienst !== 'alle')) return false;
    $db = site_db();
    $st = $db->prepare('SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = ? AND kennung = ?'); $st->execute([$uid, $dienst, $kennung]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n > 0) return false;
    try { $db->prepare('INSERT INTO konto_dienste (uid, dienst, kennung, grund, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $dienst, $kennung, $grund, kdl_now()]); }
    catch (PDOException $e) {   // zwei Läufe zugleich: UNIQUE hat den zweiten abgewiesen
        $st->execute([$uid, $dienst, $kennung]); $n = (int)$st->fetchColumn(); $st->closeCursor();
        if ($n > 0) return false;
        throw $e;
    }
    return true;
}
/** Postfächer in Mailcow, die dieses Konto laut EIGENER Zuordnung hat (automatisches + beantragte, nur von uns angelegte) → Adressen */
function kdl_postfaecher(int $uid): array {
    require_once __DIR__ . '/mailreg.php';
    $out = [];
    if ($b = mcow_box($uid)) $out[] = strtolower((string)$b['address']);
    $st = mrg_db()->prepare('SELECT address FROM mailreg_requests WHERE user_id = ? AND mc_state > 0'); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $a) $out[] = strtolower((string)$a);
    return array_values(array_unique(array_filter($out, 'mcow_addr_ok')));
}
/** Seit wann die Dienste automatisch mitgelöscht werden; ohne Angabe gilt alles als früher (dann löscht nichts von selbst) */
function kdl_seit(): int { $v = (int)setting('kdl_seit', '0'); return $v > 0 ? $v : PHP_INT_MAX; }
/** Konten im Lösch-Protokoll, deren (erste) Löschung vor der Einführung lag → [Nummer => true] */
function kdl_fruehere(array $mehr = []): array {
    require_once __DIR__ . '/konto_loeschen.php';
    $out = []; $seit = kdl_seit();
    foreach (array_merge(kl_protokoll_lesen(), $mehr) as $e) if ((int)$e['zeit'] < $seit) $out[(int)$e['uid']] = true;
    return $out;
}
function kdl_entschieden(int $uid): bool {
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = 'alle' AND stand = 'entschieden'"); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0;
}
/** Frühere Löschungen für die Zentrale sammeln: aus dem Lösch-Protokoll und aus Postfächern, deren Konto es nicht mehr gibt. → neue Einträge */
function kdl_frueher_erfassen(array $mehr = []): int {
    require_once __DIR__ . '/mailreg.php';
    $db = mrg_db(); $prot = kdl_fruehere($mehr); $uids = $prot; $n = 0;
    foreach (['SELECT user_id FROM mailcow_box WHERE created < ?', 'SELECT user_id FROM mailreg_requests WHERE mc_state > 0 AND created < ?'] as $sql) {
        $st = $db->prepare($sql); $st->execute([kdl_seit()]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $uids[(int)$u] = true;
    }
    $da = $db->prepare('SELECT COUNT(*) FROM konto_dienste WHERE uid = ?');
    foreach (array_keys($uids) as $uid) {
        if ($uid <= 0 || kdl_konto_da($uid) || kdl_loeschung_laeuft($uid)) continue;
        $da->execute([$uid]); $c = (int)$da->fetchColumn(); $da->closeCursor();
        if ($c || !kdl_neu($uid, 'alle', '', 'frueher')) continue;
        $db->prepare("UPDATE konto_dienste SET stand = 'frueher' WHERE uid = ? AND dienst = 'alle'")->execute([$uid]); $n++;
    }
    // Entscheidungen nur so lange merken, wie das Lösch-Protokoll das Konto kennt (danach kann nichts mehr zurückkommen)
    foreach ($db->query("SELECT id, uid FROM konto_dienste WHERE dienst = 'alle' AND stand = 'entschieden'")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (!isset($prot[(int)$r['uid']])) $db->prepare('DELETE FROM konto_dienste WHERE id = ?')->execute([(int)$r['id']]);
    return $n;
}
/** Schritt „dienste“ der Kontolöschung (konto_loeschen.php) – das Konto steht noch in der Datenbank, sperren ist schon erledigt. Wiederholbar. */
function kdl_anlegen(int $uid): void {
    if (isset(kdl_fruehere()[$uid]) && !kdl_entschieden($uid)) {   // Rückspielung eines vor der Einführung gelöschten Kontos: Dienste weiter nur stillgelegt, Entscheidung in der Zentrale
        if (kdl_neu($uid, 'alle', '', 'frueher')) site_db()->prepare("UPDATE konto_dienste SET stand = 'frueher' WHERE uid = ? AND dienst = 'alle'")->execute([$uid]);
        return;
    }
    kdl_auftraege($uid);
}
function kdl_auftraege(int $uid): void {
    $server = kdl_agent_da();
    foreach (KDL_ROOT as $d) {
        if (!$server && !kdl_eingerichtet($d)) continue;
        $adr = '';
        if ($d === 'postfach') {   // Webmail (Roundcube) führt Konten unter der Adresse, die die Webseite dafür ausgibt
            require_once __DIR__ . '/inbox.php';
            require_once __DIR__ . '/mailcow.php';
            // nicht inbox_user_address(): das Konto ist hier schon gesperrt, die Funktion nennt dann nur noch die interne Adresse
            $u = user_load($uid); $l = $u ? inbox_username_local((string)$u['username']) : ''; $main = mail_domain();
            $adr = $l !== '' && $main !== '' ? strtolower($l . '@' . $main) : strtolower(inbox_address($uid));
            if (!mcow_addr_ok($adr) || kdl_adresse_vergeben($adr, $uid)) $adr = '';
        }
        kdl_neu($uid, $d, $adr);
    }
    foreach (kdl_postfaecher($uid) as $a) kdl_neu($uid, 'mailcow', $a);
    // Anträge ohne Postfach (offen, abgelehnt, zurückgezogen, fehlgeschlagen): nur noch personenbezogene Zeilen
    mrg_db()->prepare('DELETE FROM mailreg_requests WHERE user_id = ? AND mc_state = 0')->execute([$uid]);
}
/**
 * Nach einer Rückspielung (tools/loeschprotokoll.php anwenden) bzw. wenn ein Dienst mit alten Daten wieder eingerichtet wurde: für alle Konten im
 * Lösch-Protokoll die Dienste noch einmal beauftragen. Nur Dienste, die das Konto über die Nummer kennen; ein Konto ohne Treffer ist sofort erledigt.
 * Früher Gelöschte nur, wenn die Zentrale schon „jetzt löschen“ entschieden hat.
 * GhostMail kennt keine Konto-Nummer (Adresse steht nicht im Protokoll) → docs/konto-loeschen-dienste.md. → Zahl neuer Aufträge
 */
function kdl_nachlegen(array $uids, array $dienste = KDL_ROOT, array $mehr = []): int {
    $n = 0; $server = kdl_agent_da(); $frueher = kdl_fruehere($mehr);
    $q = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
    foreach (array_unique(array_map('intval', $uids)) as $uid) {
        if ($uid <= 0 || (isset($frueher[$uid]) && !kdl_entschieden($uid))) continue;   // vor der Einführung gelöscht: nie von selbst
        $q->execute([$uid]); $da = (int)$q->fetchColumn(); $q->closeCursor();
        if ($da) continue;   // Konto (wieder) da: das löscht kl_nachloeschen – oder es ist ein anderes
        foreach (array_intersect(KDL_ROOT, $dienste) as $d) {
            if (!$server && !kdl_eingerichtet($d)) continue;
            $st = site_db()->prepare('SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = ?'); $st->execute([$uid, $d]);
            $schon = (int)$st->fetchColumn(); $st->closeCursor();
            if (!$schon && kdl_neu($uid, $d, '', 'rueckspielung')) $n++;
        }
    }
    return $n;
}

// ---------------------------------------------------------------- Aufträge ausführen lassen

function kdl_konto_da(int $uid): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?'); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** Läuft für diese Nummer gerade noch die Löschung auf der Webseite? */
function kdl_loeschung_laeuft(int $uid): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM settings WHERE key = ?'); $st->execute(['konto_loeschung_' . $uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** fällige Aufträge dieser Dienste; steht unter der Nummer noch/wieder ein Konto, wird der Auftrag zurückgehalten bzw. zur Prüfung gestellt */
function kdl_faellig(array $dienste, int $limit = KDL_EXPORT): array {
    $in = implode(', ', array_fill(0, count($dienste), '?'));
    $st = site_db()->prepare("SELECT * FROM konto_dienste WHERE stand = 'offen' AND next_try <= ? AND dienst IN (" . $in . ') ORDER BY next_try, id LIMIT ' . max(1, min(200, $limit)));
    $st->execute(array_merge([kdl_now()], array_values($dienste)));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $uid = (int)$j['uid'];
        if (kdl_konto_da($uid)) {
            if (kdl_loeschung_laeuft($uid)) site_db()->prepare('UPDATE konto_dienste SET next_try = ? WHERE id = ?')->execute([kdl_now() + 60, (int)$j['id']]);
            else kdl_pruefen($j, 'Unter dieser Nummer gibt es ein Konto auf der Webseite – nichts gelöscht');
            continue;
        }
        $out[] = $j;
    }
    return $out;
}
/** Liste für das Root-Script: nur geprüfte Werte */
function kdl_export(): array {
    require_once __DIR__ . '/mailcow.php';
    $out = [];
    foreach (kdl_faellig(KDL_ROOT) as $j) {
        $adr = (string)$j['kennung'];
        if ($adr !== '' && (!mcow_addr_ok($adr) || kdl_adresse_vergeben($adr, (int)$j['uid']))) $adr = '';   // Adresse gehört inzwischen jemand anderem: Webmail-Daten nicht anfassen
        $out[] = ['id' => (int)$j['id'], 'dienst' => (string)$j['dienst'], 'sub' => (string)(int)$j['uid'], 'adresse' => $adr];
    }
    return $out;
}
/** Ereignis-Log ohne Namen; interne Dienste werden darin nicht genannt (Einzelheiten stehen in der Zentrale) */
function kdl_log(array $j, string $was, string $level, string $why = '', ?array $me = null): void {
    $intern = in_array($j['dienst'], KDL_INTERN, true);
    $o = ['actor' => 'System', 'target' => 'geloeschte-' . (int)$j['uid'], 'level' => $level, 'result' => $level === 'info' || $me ? 'ok' : 'fehler',
        'detail' => $intern ? 'interner Dienst' : (KDL_DIENSTE[$j['dienst']][0] ?? '') . ($why !== '' ? ': ' . $why : '')];
    if ($me) log_record('system', $was, ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username']] + $o, true); else log_event('system', $was, $o);
}
function kdl_erledigt(array $j): void {
    site_db()->prepare('DELETE FROM konto_dienste WHERE id = ?')->execute([(int)$j['id']]);
    kdl_log($j, 'Kontolöschung in einem Dienst erledigt', 'info');
}
function kdl_text(string $s): string { return mb_substr(trim((string)preg_replace('/[^\p{L}\p{N} .,:()#„“–\/_-]+/u', ' ', log_scrub($s, 300))), 0, 200); }
/** Wiederholen hilft nicht oder darf nicht sein → Zentrale */
function kdl_pruefen(array $j, string $why): void {
    site_db()->prepare("UPDATE konto_dienste SET stand = 'pruefen', err = ? WHERE id = ? AND stand = 'offen'")->execute([kdl_text($why), (int)$j['id']]);
    kdl_log($j, 'Kontolöschung in einem Dienst: bitte prüfen', 'warn', kdl_text($why));
}
/** Fehler: wachsender Abstand (2 min … 6 h), nach KDL_AUFGEBEN zur Prüfung */
function kdl_fehler(array $j, string $why): void {
    $now = kdl_now(); $v = (int)$j['versuche'] + 1;
    if ($now - (int)$j['created'] > KDL_AUFGEBEN) { kdl_pruefen($j, 'seit ' . (int)(KDL_AUFGEBEN / 86400) . ' Tagen erfolglos: ' . $why); return; }
    site_db()->prepare('UPDATE konto_dienste SET versuche = ?, next_try = ?, err = ? WHERE id = ?')->execute([$v, $now + min(21600, 60 * (2 ** min(9, $v))), kdl_text($why), (int)$j['id']]);
}
/** „läuft noch“: bald wieder nachsehen, zählt nicht als Fehler (höchstens KDL_WARTEN_MAX) */
function kdl_wartet(array $j, string $why): void {
    if (kdl_now() - (int)$j['created'] > KDL_WARTEN_MAX) { kdl_fehler($j, $why !== '' ? $why : 'läuft zu lange'); return; }
    site_db()->prepare('UPDATE konto_dienste SET next_try = ?, err = ? WHERE id = ?')->execute([kdl_now() + 110, kdl_text($why), (int)$j['id']]);
}
/** Rückmeldung des Root-Scripts: {"done":[id…],"wait":{id:Text},"failed":{id:Text},"manual":{id:Text}} */
function kdl_ack(array $in): array {
    $n = ['done' => 0, 'wait' => 0, 'failed' => 0, 'manual' => 0];
    $in4 = implode(', ', array_fill(0, count(KDL_ROOT), '?'));
    $q = site_db()->prepare("SELECT * FROM konto_dienste WHERE id = ? AND stand = 'offen' AND dienst IN (" . $in4 . ')');
    $job = function ($id) use ($q): ?array { $q->execute(array_merge([(int)$id], KDL_ROOT)); $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor(); return $r ?: null; };
    foreach ((array)($in['done'] ?? []) as $id) if ($j = $job($id)) { kdl_erledigt($j); $n['done']++; }
    foreach (['wait' => 'kdl_wartet', 'failed' => 'kdl_fehler', 'manual' => 'kdl_pruefen'] as $k => $fn)
        foreach ((array)($in[$k] ?? []) as $id => $why) if ($j = $job($id)) { $fn($j, is_string($why) ? $why : ''); $n[$k]++; }
    return $n;
}

// ---------------------------------------------------------------- GhostMail (Mailcow) – über die vorhandene lokale API

/** Gehört die Adresse (jetzt) einem anderen Konto als $uid? */
function kdl_adresse_vergeben(string $addr, int $uid): bool {
    require_once __DIR__ . '/mailreg.php';
    foreach (['SELECT COUNT(*) FROM mailcow_box WHERE LOWER(address) = ? AND user_id <> ?', 'SELECT COUNT(*) FROM mailreg_requests WHERE LOWER(address) = ? AND user_id <> ? AND (mc_state > 0 OR slot IS NOT NULL)'] as $sql) {
        $st = mrg_db()->prepare($sql); $st->execute([$addr, $uid]); $n = (int)$st->fetchColumn(); $st->closeCursor();
        if ($n > 0) return true;
    }
    foreach (inbox_resolve($addr) as $id) if ((int)$id !== $uid) return true;   // neu angemeldetes Konto mit demselben Namen, Team-Adresse
    return false;
}
function kdl_mail_reserviert(string $addr): bool {
    require_once __DIR__ . '/mailreg.php';
    [$l, $dom] = explode('@', $addr, 2);
    $sys = array_merge(MAIL_RESERVED, array_keys(TEAM_BOXES), [MCOW_ADMIN_BOX, MCOW_NOREPLY], MCOW_ADMIN_ALIASES, MCOW_NOREPLY_ALIASES, USERNAME_RESERVED);
    return in_array($l, $sys, true);
}
/**
 * Der einzige Lösch-Aufruf der Webseite an Mailcow. mcow_api() (Abgleich, GhostMail-Anträge) kennt absichtlich nur get/add/edit – so kann dort nie
 * versehentlich ein Postfach verschwinden. Form der Anfrage: API-Doku von mailcow-dockerized, POST /api/v1/delete/mailbox mit einer Liste von Adressen.
 */
function kdl_mailcow_loeschen(string $addr, ?callable $transport = null): void {
    $e = mcow_env();
    if (!mcow_installed() || !mcow_addr_ok($addr)) throw new McowError('Mailcow ist nicht eingerichtet.');
    [$st, $txt] = ($transport ?? 'mcow_http')('POST', $e['MCOW_API_URL'] . '/api/v1/delete/mailbox',
        ['Host: ' . $e['MCOW_HOST'], 'X-API-Key: ' . $e['MCOW_API_KEY'], 'Accept: application/json', 'Content-Type: application/json'], json_encode([$addr], JSON_UNESCAPED_SLASHES));
    if ($st < 200 || $st >= 300) throw new McowError('Mailcow-API: HTTP ' . $st . ' beim Löschen');
    $r = json_decode($txt, true);
    foreach (is_array($r) ? (isset($r['type']) ? [$r] : $r) : [] as $m) if (is_array($m) && in_array($m['type'] ?? '', ['danger', 'error'], true)) throw new McowError('Mailcow lehnt das Löschen ab');
}
/** Ein Postfach endgültig löschen. → ['done'|'manual', Text]; wirft bei Fehlern (Wiederholung) */
function kdl_mail_loeschen(int $uid, string $addr, ?callable $transport = null): array {
    require_once __DIR__ . '/mailreg.php';
    $weg = function () use ($uid, $addr): void {
        $db = mrg_db();
        $db->prepare('DELETE FROM mailcow_box WHERE user_id = ? AND LOWER(address) = ?')->execute([$uid, $addr]);
        $db->prepare('DELETE FROM mailcow_imap WHERE user_id = ?')->execute([$uid]);
        $db->prepare('DELETE FROM mailreg_requests WHERE user_id = ? AND LOWER(address) = ?')->execute([$uid, $addr]);
    };
    if (!mcow_installed()) {
        if (is_file(MCOW_ENV_FILE)) throw new McowError('Zugang zur Mailcow-Schnittstelle nicht lesbar');   // eingerichtet, aber gerade nicht nutzbar → nicht als erledigt werten
        $weg(); return ['done', ''];
    }
    if (!mcow_addr_ok($addr)) return ['manual', 'Adresse ungültig'];
    if (kdl_mail_reserviert($addr)) return ['manual', 'Team- oder System-Postfach – wird nie automatisch gelöscht'];
    $hat = function () use ($addr, $transport): ?array {   // Mailcow antwortet ohne Treffer mit {}
        $r = mcow_api('GET', 'get/mailbox/' . $addr, null, $transport);
        if (isset($r[0]) && is_array($r[0])) $r = $r[0];
        return isset($r['username']) ? $r : null;
    };
    $box = $hat();
    if ($box && strtolower((string)$box['username']) !== $addr) return ['manual', 'Mailcow meldet ein anderes Postfach'];
    if ($box) {
        if (!in_array($addr, kdl_postfaecher($uid), true)) return ['manual', 'Zuordnung des Postfachs zum Konto fehlt'];
        if (kdl_adresse_vergeben($addr, $uid)) return ['manual', 'Die Adresse gehört inzwischen (auch) zu einem anderen Konto'];
        if (!empty($box['shared'])) return ['manual', 'Geteiltes Postfach – bitte von Hand entscheiden'];
        kdl_mailcow_loeschen($addr, $transport);
        if ($hat()) throw new McowError('Postfach ist nach dem Löschen noch da');
    }
    $weg();
    return ['done', ''];
}
/** fällige Postfach-Löschungen (Aufgabe „mailcow“) → erledigt */
function kdl_mail_lauf(?callable $transport = null): int {
    $n = 0;
    foreach (kdl_faellig(['mailcow'], 50) as $j) {
        try {
            [$r, $why] = kdl_mail_loeschen((int)$j['uid'], (string)$j['kennung'], $transport);
            if ($r === 'done') { kdl_erledigt($j); $n++; } else kdl_pruefen($j, $why);
        } catch (Throwable $e) { kdl_fehler($j, $e instanceof McowError ? $e->getMessage() : 'interner Fehler'); if (!$e instanceof McowError) error_log('kdl_mail_lauf #' . (int)$j['uid'] . ': ' . get_class($e) . ' ' . $e->getMessage()); }
    }
    return $n;
}

// ---------------------------------------------------------------- Zentrale (Benutzer → Löschungen in den Diensten)

const KDL_ADMIN_ACTIONS = ['kdl_retry' => 'users.manage', 'kdl_done' => 'users.manage', 'kdl_alt' => 'users.manage', 'kdl_name_frei' => 'users.manage'];   // die letzten beiden: nur Besitzerin/RootAdmin (kdl_admin)

/** Darf die Person auch die internen Dienste sehen (GhostStrip, GhostVPN)? */
function kdl_intern_ok(?array $me): bool {
    if (!$me || !empty($me['preview'])) return false;
    try {
        if (roles_is_owner($me)) return true;
        if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
        return sv_is_superuser($me);
    } catch (Throwable $e) { return false; }
}
/** offene und zu prüfende Aufträge, nur was diese Person sehen darf */
function kdl_liste(?array $me, int $limit = 200): array {
    $r = site_db()->query("SELECT * FROM konto_dienste WHERE stand IN ('offen', 'pruefen') ORDER BY CASE stand WHEN 'pruefen' THEN 0 ELSE 1 END, id LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    return kdl_intern_ok($me) ? $r : array_values(array_filter($r, fn($j) => !in_array($j['dienst'], KDL_INTERN, true)));
}
/** frühere Löschungen, über deren Dienste noch niemand entschieden hat (nur Besitzerin/RootAdmin) */
function kdl_frueher_liste(?array $me): array {
    return kdl_intern_ok($me) ? site_db()->query("SELECT id, uid FROM konto_dienste WHERE dienst = 'alle' AND stand = 'frueher' ORDER BY uid LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) : [];
}
/** Zahl für „Offene Aufgaben“: nur, was von Hand geprüft werden muss */
function kdl_pruef_zahl(?array $me): int { return count(array_filter(kdl_liste($me), fn($j) => $j['stand'] === 'pruefen')); }
function kdl_admin(array $me, string $act, int $id, string $wert = ''): string {
    if (!empty($me['preview'])) throw new KdlError('Nicht während „Ansicht als Rolle“.');
    if (in_array($act, ['kdl_alt', 'kdl_name_frei'], true) && !kdl_intern_ok($me)) throw new KdlError('Das dürfen nur die Besitzerin und RootAdmins.');
    if ($act === 'kdl_name_frei') {
        require_once __DIR__ . '/namenssperre.php';
        if (!ns_freigeben(mb_substr(trim($wert), 0, 255))) throw new KdlError('Dazu gibt es keine Sperre.');
        log_record('system', 'Gesperrter Name freigegeben', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'level' => 'warn', 'detail' => 'vor Ablauf der 12 Monate'], true);
        return 'Freigegeben – der Name bzw. die Adresse ist wieder vergebbar.';
    }
    if ($act === 'kdl_alt') {
        $st = site_db()->prepare("SELECT * FROM konto_dienste WHERE id = ? AND dienst = 'alle' AND stand = 'frueher'"); $st->execute([$id]); $j = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$j) throw new KdlError('Diesen Eintrag gibt es nicht mehr.');
        if (kdl_konto_da((int)$j['uid'])) throw new KdlError('Unter dieser Nummer gibt es ein Konto auf der Webseite – nichts gelöscht.');
        kdl_auftraege((int)$j['uid']);
        site_db()->prepare("UPDATE konto_dienste SET stand = 'entschieden' WHERE id = ?")->execute([$id]);
        log_record('system', 'Frühere Löschung: Dienste jetzt löschen', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => 'geloeschte-' . (int)$j['uid'], 'level' => 'warn'], true);
        return 'Konto #' . (int)$j['uid'] . ': Die Dienste werden jetzt gelöscht.';
    }
    if (!in_array('users.manage', (array)($me['permissions'] ?? []), true) && !kdl_intern_ok($me)) throw new KdlError('Dafür fehlt das Recht „Benutzer verwalten“.');
    $st = site_db()->prepare('SELECT * FROM konto_dienste WHERE id = ?'); $st->execute([$id]); $j = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$j || (in_array($j['dienst'], KDL_INTERN, true) && !kdl_intern_ok($me))) throw new KdlError('Diesen Auftrag gibt es nicht mehr.');
    $name = KDL_DIENSTE[$j['dienst']][0] ?? '?';
    if ($act === 'kdl_retry') {
        site_db()->prepare("UPDATE konto_dienste SET stand = 'offen', versuche = 0, next_try = 0, err = '', created = ? WHERE id = ?")->execute([kdl_now(), $id]);
        kdl_log($j, 'Dienst-Löschung erneut versucht', 'warn', '', $me);
        return $name . ': Löschung wird erneut versucht (innerhalb weniger Minuten).';
    }
    if ($act === 'kdl_done') {
        if ($j['stand'] !== 'pruefen') throw new KdlError('Nur Aufträge, die von Hand zu prüfen sind, lassen sich abschließen.');
        site_db()->prepare('DELETE FROM konto_dienste WHERE id = ?')->execute([$id]);
        kdl_log($j, 'Dienst-Löschung von Hand abgeschlossen', 'warn', '', $me);
        return $name . ': als von Hand erledigt abgeschlossen.';
    }
    throw new KdlError('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Vor dem Löschen: was ist betroffen?

/**
 * Für „Konto löschen“: [['name', 'text', 'genutzt' => bool, 'adressen' => […]], …]. Interne Dienste stehen nie darin – dafür sagt die Seite allen
 * gleichermaßen, dass auch weitere Dienste mit GhostID-Anmeldung geleert werden.
 */
function kdl_vorschau(int $uid): array {
    require_once __DIR__ . '/oauth.php'; oa_schema();   // Tabellen gibt es erst ab der ersten Benutzung
    $out = [];
    $q = site_db()->prepare('SELECT COUNT(*) FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.user_id = ? AND a.client_id = ?');
    foreach (KDL_DIENSTE as $d => [$name, $app, $text]) {
        if (in_array($d, KDL_INTERN, true)) continue;
        try {
            $adr = $d === 'mailcow' ? kdl_postfaecher($uid) : [];
            if (!kdl_eingerichtet($d) && !$adr) continue;
            if ($d === 'mailcow' && !$adr) continue;   // kein Postfach
            $genutzt = (bool)$adr;
            if ($app !== '') { $q->execute([$uid, setting($app, '')]); $genutzt = (int)$q->fetchColumn() > 0; $q->closeCursor(); }
            $out[] = ['name' => $name, 'text' => $text, 'genutzt' => $genutzt, 'adressen' => $adr];
        } catch (Throwable $e) { error_log('kdl_vorschau ' . $d . ': ' . get_class($e)); $out[] = ['name' => $name, 'text' => $text, 'genutzt' => false, 'adressen' => []]; }
    }
    return $out;
}
