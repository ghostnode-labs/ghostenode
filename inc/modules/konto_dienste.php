<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Konto löschen in den angeschlossenen Diensten (Art. 17 DSGVO) – Webseiten-Seite. Bestandsaufnahme: docs/konto-loeschen-dienste.md.
 *
 *  1. konto_loeschen() legt im Schritt „dienste“ je Dienst EINEN dauerhaften Auftrag an (Tabelle konto_dienste) und arbeitet sofort weiter – die
 *     Löschung auf der Webseite wartet nie auf einen Dienst.
 *     Vorgabe: Der Schalter „kdl_an“ ist AUS – Aufträge werden nur gesammelt. Dazu eine Bedenkzeit (kdl_bedenkzeit, 0–72 h, Vorgabe 24): vorher läuft
 *     nichts, und Besitzerin/RootAdmin können die Dienste-Löschung zurücknehmen; „Anhalten“ geht je Konto jederzeit.
 *  2. Das Root-Script (Block „gn-kontodienste“, jede Minute über den Agent) holt fällige Aufträge ab: tools/konto-dienste.php export → löscht → ack.
 *     Ein Auftrag geht erst hinaus, wenn das Konto auf der Webseite wirklich weg ist; steht unter der Nummer (wieder) ein Konto, wird nie gelöscht.
 *     Vor JEDEM Auftrag fragt es noch einmal (kdl_darf) und hat eine eigene Bremse: höchstens 10 Konten je 24 Stunden.
 *  3. GhostMail (Mailcow): das Löschen selbst macht die Webseite über ihre lokale Mailcow-API, aber nur auf Zuruf des Root-Scripts (tools/konto-dienste.php
 *     mail ID) – so gelten Schalter, Bedenkzeit und Bremse auch für Postfächer.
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
const KDL_LAUF = ['mailcow', ...KDL_ROOT];   // was das Root-Script abholt bzw. anstößt
const KDL_BEDENKZEIT_H = 24;               // Vorgabe (0–72, Einstellung kdl_bedenkzeit)
const KDL_INTERN = ['strip', 'vpn'];      // nie in der allgemeinen Ansicht nennen (Zentrale: nur Berechtigte)
const KDL_AUFGEBEN = 14 * 86400;          // so lange wird wiederholt, danach „von Hand prüfen“
const KDL_WARTEN_MAX = 3 * 86400;         // „läuft noch“ (z. B. große Löschung im Hintergrund) höchstens so lange, danach zählt es als Fehler
const KDL_LIEGT_MAX = 14 * 86400;         // so lange nach der Bedenkzeit noch nie ausgeführt → „Offene Aufgaben“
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

/** Schalter der Zentrale: nur „1“ heißt an. Aus (Vorgabe) = Aufträge werden gesammelt, nichts wird ausgeführt. */
function kdl_an(): bool { return kdl_frisch('kdl_an') === '1'; }
/** Freigabe auf dem Server (/etc/ghostnode/konto-dienste.an, nur per Konsole). Die Webseite liest nur den gemeldeten Stand; entscheiden tut allein das Root-Script. */
function kdl_server(): array {
    $f = (defined('SV_DIR') ? (string)SV_DIR : '/var/lib/ghostnode') . '/konto-dienste.json';
    $d = is_file($f) ? json_decode((string)@file_get_contents($f, false, null, 0, 2000), true) : null;
    $o = ['an' => false, 'grund' => '', 'ts' => 0, 'nur' => [], 'bis' => 0];   // nur + bis: Probelauf für einzelne Konten
    if (!is_array($d) || ($d['v'] ?? 0) !== 1) return $o;
    $o = ['an' => ($d['an'] ?? null) === true, 'grund' => is_string($d['grund'] ?? null) ? $d['grund'] : '', 'ts' => (int)($d['ts'] ?? 0), 'nur' => array_values(array_filter((array)($d['nur'] ?? []), 'is_int')), 'bis' => (int)($d['bis'] ?? 0)] + $o;
    if ($o['an'] && $o['nur'] && $o['bis'] <= kdl_now()) { $o['an'] = false; $o['grund'] = 'probelauf'; $o['nur'] = []; }   // abgelaufen, der Server hat es nur noch nicht gemeldet
    return $o;
}
/** Laufen neue Löschungen wirklich von selbst durch? Schalter an, Freigabe erteilt und kein Probelauf für einzelne Konten. */
function kdl_automatisch(): bool { $s = kdl_server(); return kdl_an() && $s['an'] && !$s['nur']; }
function kdl_bedenkzeit(): int { $v = setting('kdl_bedenkzeit', (string)KDL_BEDENKZEIT_H); return ctype_digit($v) && (int)$v <= 72 ? (int)$v : KDL_BEDENKZEIT_H; }
/** direkt aus der Datenbank (setting() ist je Anfrage zwischengespeichert) */
function kdl_frisch(string $k): string {
    $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]); $v = (string)($st->fetchColumn() ?: ''); $st->closeCursor(); return $v;
}

// ---------------------------------------------------------------- Aufträge anlegen

/** Auftrag anlegen (gibt es ihn schon, bleibt er unverändert) → true = neu */
function kdl_neu(int $uid, string $dienst, string $kennung = '', string $grund = 'loeschung', ?int $ab = null, string $stand = 'offen'): bool {
    if ($uid <= 0 || (!isset(KDL_DIENSTE[$dienst]) && $dienst !== 'alle')) return false;
    $db = site_db();
    $st = $db->prepare('SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = ? AND kennung = ?'); $st->execute([$uid, $dienst, $kennung]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n > 0) return false;
    $h = $db->prepare('SELECT COALESCE(MAX(halt), 0) FROM konto_dienste WHERE uid = ?'); $h->execute([$uid]); $halt = (int)$h->fetchColumn(); $h->closeCursor();   // angehaltenes Konto: auch neue Aufträge ruhen
    try { $db->prepare('INSERT INTO konto_dienste (uid, dienst, kennung, stand, grund, created, ab, halt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$uid, $dienst, $kennung, $stand, $grund, kdl_now(), $ab ?? kdl_now() + kdl_bedenkzeit() * 3600, $halt]); }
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
/** Steht das Konto als frühere bzw. zurückgenommene Löschung in der Zentrale? Dann nie automatisch – auch wenn sein Eintrag im Lösch-Protokoll abgelaufen ist. */
function kdl_vorgemerkt(int $uid): bool {
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = 'alle' AND stand = 'frueher'"); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0;
}
/** nie ohne Entscheidung der Zentrale beauftragen? */
function kdl_nur_von_hand(int $uid, array $fruehere): bool { return kdl_vorgemerkt($uid) || (isset($fruehere[$uid]) && !kdl_entschieden($uid)); }
function kdl_entschieden(int $uid): bool {
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = 'alle' AND stand = 'entschieden'"); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0;
}
/**
 * Was gilt, entscheidet der Schalter in dem Moment, in dem das Konto gelöscht wird – nicht ein späterer:
 *   an  → Aufträge „offen“, und das Konto steht in konto_dienste_frei („darf von selbst laufen“)
 *   aus → Aufträge „entscheiden“: sie laufen nie von selbst, auch nicht nach Einschalten und Freigabe, erst nach „vormerken“ in der Zentrale
 * Fehlt der Vermerk (z. B. weil eine ältere Datenbank eingespielt wurde), gilt immer „entscheiden“.
 */
function kdl_frei_da(int $uid): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM konto_dienste_frei WHERE uid = ?'); $st->execute([$uid]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0;
}
function kdl_frei_merken(int $uid): void { site_db()->prepare('INSERT OR IGNORE INTO konto_dienste_frei (uid, ts) VALUES (?, ?)')->execute([$uid, kdl_now()]); }
/** wartet mindestens ein Auftrag dieses Kontos auf die Entscheidung? $grund = nur solche */
function kdl_wartet_entscheidung(int $uid, string $grund = ''): bool {
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND stand = 'entscheiden'" . ($grund !== '' ? ' AND grund = ?' : '')); $st->execute($grund !== '' ? [$uid, $grund] : [$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0;
}
/**
 * Was sagt das Lösch-Protokoll zum laufenden Lösch-Auftrag? 'erste' = nur dieser Auftrag · 'wieder' = dasselbe Konto (gleicher Anlage-Zeitpunkt) wurde
 * schon früher gelöscht und kam durch eine Rückspielung zurück · 'unklar' = nicht einmal dieser Auftrag steht darin (nicht schreib- oder lesbar)
 */
function kdl_protokoll_stand(int $uid, array $job): string {
    $jetzt = false;
    foreach (kl_protokoll_lesen() as $e) {
        if ((int)$e['uid'] !== $uid || $e['seit'] !== (string)($job['seit'] ?? '')) continue;
        if ((int)$e['zeit'] < (int)$job['beginn']) return 'wieder';
        $jetzt = true;
    }
    return $jetzt ? 'erste' : 'unklar';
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
    $db->prepare("DELETE FROM konto_dienste_sozial WHERE art = 'geloescht' AND ts < ?")->execute([kdl_now() - (KDL_SOZIAL_TAGE + 15) * 86400]);
    // Entscheidungen nur so lange merken, wie das Lösch-Protokoll das Konto kennt (danach kann nichts mehr zurückkommen)
    $kennt = array_flip(array_map(fn($e) => (int)$e['uid'], array_merge(kl_protokoll_lesen(), $mehr)));
    foreach ($db->query('SELECT uid FROM konto_dienste_frei')->fetchAll(PDO::FETCH_COLUMN) as $u)
        if (!isset($kennt[(int)$u]) && !kdl_konto_da((int)$u) && !kdl_loeschung_laeuft((int)$u)) $db->prepare('DELETE FROM konto_dienste_frei WHERE uid = ?')->execute([(int)$u]);
    foreach ($db->query("SELECT id, uid FROM konto_dienste WHERE dienst = 'alle' AND stand = 'entschieden'")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (!isset($prot[(int)$r['uid']])) $db->prepare('DELETE FROM konto_dienste WHERE id = ?')->execute([(int)$r['id']]);
    return $n;
}
/** Schritt „dienste“ der Kontolöschung (konto_loeschen.php) – das Konto steht noch in der Datenbank, sperren ist schon erledigt. Wiederholbar. */
function kdl_anlegen(int $uid): void {
    if (kdl_nur_von_hand($uid, kdl_fruehere())) {   // Rückspielung eines vor der Einführung gelöschten Kontos: Dienste weiter nur stillgelegt, Entscheidung in der Zentrale
        if (kdl_neu($uid, 'alle', '', 'frueher')) site_db()->prepare("UPDATE konto_dienste SET stand = 'frueher' WHERE uid = ? AND dienst = 'alle'")->execute([$uid]);
        return;
    }
    require_once __DIR__ . '/konto_loeschen.php';
    $job = kl_auftrag($uid); $grund = 'loeschung';
    if ($job && isset($job['beginn'], $job['kdl_an'])) {   // nur der laufende Auftrag zählt – nie, was von früher unter dieser Nummer liegt
        $p = kdl_protokoll_stand($uid, $job);
        if ($p === 'wieder') $grund = 'rueckspielung';
        $auto = $job['kdl_an'] === true && !kdl_wartet_entscheidung($uid) && ($p === 'erste' || ($p === 'wieder' && kdl_frei_da($uid)));
    } else $auto = !kdl_wartet_entscheidung($uid) && (kdl_frei_da($uid) || kdl_an());   // Auftrag aus der Zeit vor dieser Erweiterung
    if ($auto) kdl_frei_merken($uid);
    else {   // alte Zeilen und Vermerke dieser Nummer dürfen die Entscheidung nicht umgehen
        site_db()->prepare('DELETE FROM konto_dienste_frei WHERE uid = ?')->execute([$uid]);
        site_db()->prepare("UPDATE konto_dienste SET stand = 'entscheiden', grund = ?, err = '' WHERE uid = ? AND dienst <> 'alle' AND stand IN ('offen', 'pruefen')")->execute([$grund, $uid]);
    }
    kdl_auftraege($uid, null, $auto ? 'offen' : 'entscheiden', $grund);
}
function kdl_auftraege(int $uid, ?int $ab = null, string $stand = 'offen', string $grund = 'loeschung'): void {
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
        kdl_neu($uid, $d, $adr, $grund, $ab, $stand);
    }
    foreach (kdl_postfaecher($uid) as $a) kdl_neu($uid, 'mailcow', $a, $grund, $ab, $stand);
    // Anträge ohne Postfach (offen, abgelehnt, zurückgezogen, fehlgeschlagen): nur noch personenbezogene Zeilen
    mrg_db()->prepare('DELETE FROM mailreg_requests WHERE user_id = ? AND mc_state = 0')->execute([$uid]);
}
/**
 * Nach einer Rückspielung (tools/loeschprotokoll.php anwenden) bzw. wenn ein Dienst mit alten Daten wieder eingerichtet wurde: für alle Konten im
 * Lösch-Protokoll die Dienste noch einmal beauftragen. Nur Dienste, die das Konto über die Nummer kennen; ein Konto ohne Treffer ist sofort erledigt.
 * Früher Gelöschte nur, wenn die Zentrale schon „jetzt löschen“ entschieden hat.
 * Fehlt der Vermerk „darf von selbst laufen“ (bei „aus“ gelöscht oder ältere Datenbank), stehen die Aufträge zur Entscheidung.
 * GhostMail kennt keine Konto-Nummer (Adresse steht nicht im Protokoll) → docs/konto-loeschen-dienste.md. → Zahl neuer Aufträge
 */
function kdl_nachlegen(array $uids, array $dienste = KDL_ROOT, array $mehr = []): int {
    $n = 0; $server = kdl_agent_da(); $frueher = kdl_fruehere($mehr);
    $q = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
    foreach (array_unique(array_map('intval', $uids)) as $uid) {
        if ($uid <= 0 || kdl_nur_von_hand($uid, $frueher)) continue;   // vor der Einführung gelöscht: nie von selbst
        $q->execute([$uid]); $da = (int)$q->fetchColumn(); $q->closeCursor();
        if ($da) continue;   // Konto (wieder) da: das löscht kl_nachloeschen – oder es ist ein anderes
        $stand = kdl_frei_da($uid) || kdl_entschieden($uid) ? 'offen' : 'entscheiden';
        foreach (array_intersect(KDL_ROOT, $dienste) as $d) {
            if (!$server && !kdl_eingerichtet($d)) continue;
            $st = site_db()->prepare('SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst = ?'); $st->execute([$uid, $d]);
            $schon = (int)$st->fetchColumn(); $st->closeCursor();
            if (!$schon && kdl_neu($uid, $d, '', 'rueckspielung', null, $stand)) $n++;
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
function kdl_faellig(array $dienste, int $limit = KDL_EXPORT, array $nur = []): array {
    if (!kdl_an()) return [];
    $in = implode(', ', array_fill(0, count($dienste), '?'));
    $st = site_db()->prepare("SELECT * FROM konto_dienste WHERE stand = 'offen' AND halt = 0 AND ab <= ? AND next_try <= ? AND dienst IN (" . $in . ')' . ($nur ? ' AND uid IN (' . implode(', ', array_map('intval', $nur)) . ')' : '') . ' ORDER BY next_try, id LIMIT ' . max(1, min(200, $limit)));
    $st->execute(array_merge([kdl_now(), kdl_now()], array_values($dienste)));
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
/** „12,13“ → [12, 13]; höchstens 5 verschiedene Konto-Nummern, sonst KdlError */
function kdl_nur_lesen(string $s): array {
    if (!preg_match('/^[1-9][0-9]{0,11}(,[1-9][0-9]{0,11}){0,4}$/D', $s)) throw new KdlError('Probelauf: 1 bis 5 Konto-Nummern, mit Komma getrennt');
    return array_values(array_unique(array_map('intval', explode(',', $s))));
}
/** Vor dem Probelauf auf der Konsole: was ist mit diesen Konten? → [Nummer => [Stand, Text]]; Stand „ok“ = es gibt Aufträge, die laufen dürfen; dann als drittes das späteste Ende der Bedenkzeit (die Uhrzeit schreibt die Konsole, in der Zeitzone des Servers) */
function kdl_nur_pruefen(array $nur): array {
    $out = [];
    foreach ($nur as $uid) {
        $st = site_db()->prepare("SELECT dienst, stand, ab, halt FROM konto_dienste WHERE uid = ?"); $st->execute([$uid]); $z = $st->fetchAll(PDO::FETCH_ASSOC);
        $offen = array_filter($z, fn($j) => $j['stand'] === 'offen' && in_array($j['dienst'], KDL_LAUF, true)); $ab = $offen ? max(array_map(fn($j) => (int)$j['ab'], $offen)) : 0;
        if (kdl_konto_da($uid)) $out[$uid] = ['besteht', 'gibt es auf der Webseite noch – dort wird nichts gelöscht'];
        elseif (kdl_vorgemerkt($uid)) $out[$uid] = ['entscheiden', 'steht unter „Frühere Löschungen“ – zuerst in der Zentrale entscheiden'];
        elseif (array_filter($z, fn($j) => $j['stand'] === 'entscheiden')) $out[$uid] = ['entscheiden', 'ist noch nicht entschieden – zuerst in der Zentrale zur Löschung vormerken'];
        elseif (!$offen) $out[$uid] = $z ? ['fertig', 'hat keinen offenen Auftrag (von Hand zu prüfen oder schon entschieden)'] : ['unbekannt', 'unbekannt: kein Auftrag zu dieser Nummer'];
        elseif (max(array_map(fn($j) => (int)$j['halt'], $offen))) $out[$uid] = ['angehalten', 'ist angehalten – zuerst in der Zentrale fortsetzen'];
        else $out[$uid] = ['ok', count($offen) . (count($offen) === 1 ? ' offener Auftrag' : ' offene Aufträge'), $ab];
    }
    return $out;
}
/** So viele Aufträge dürften laufen, sobald alles freigegeben ist (Bedenkzeit vorbei, nicht angehalten) – unabhängig vom Schalter */
function kdl_faellig_zahl(): int {
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste WHERE stand = 'offen' AND halt = 0 AND ab <= ? AND dienst <> 'alle'"); $st->execute([kdl_now()]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n;
}
/** Liste für das Root-Script: nur geprüfte Werte. $nur = Probelauf: ausschließlich diese Konten (das Root-Script prüft es noch einmal selbst) */
function kdl_export(array $nur = []): array {
    require_once __DIR__ . '/mailcow.php';
    $out = [];
    foreach (kdl_faellig(KDL_LAUF, KDL_EXPORT, $nur) as $j) {
        $adr = $j['dienst'] === 'postfach' ? (string)$j['kennung'] : '';   // Mailcow: die Adresse bleibt hier (tools/konto-dienste.php mail ID)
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
/** Unmittelbar vor der Ausführung: Schalter an, Auftrag offen und fällig, nicht angehalten, Bedenkzeit vorbei, kein Konto unter der Nummer? */
function kdl_darf(int $id): bool {
    if (!kdl_an()) return false;
    $j = kdl_auftrag($id);
    return $j && $j['stand'] === 'offen' && (int)$j['halt'] === 0 && (int)$j['ab'] <= kdl_now() && in_array($j['dienst'], KDL_LAUF, true) && !kdl_konto_da((int)$j['uid']) && !kdl_vorgemerkt((int)$j['uid']);
}
/**
 * Lebenszeichen der Datenbank gegen Rückspielungen: Das Root-Script schreibt bei jedem Lauf einen neuen Zufallswert hierher und merkt ihn sich selbst.
 * Steht hier beim nächsten Lauf etwas anderes, ist es eine andere (ältere) Datenbank → es nimmt seine Freigabe zurück.
 */
function kdl_puls(?string $neu = null): string {
    if ($neu !== null) { if (!preg_match('/^[0-9a-f]{32}$/D', $neu)) throw new KdlError('Puls ungültig'); set_setting('kdl_puls', $neu); }
    return kdl_frisch('kdl_puls');
}
/** Das Root-Script meldet: Freigabe erteilt bzw. weggenommen. Bei „an“ beginnen die Fristen für „läuft zu lange“/„aufgeben“ neu. */
function kdl_freigabe_melden(bool $an, string $grund = ''): void {
    if ($an) { kdl_fristen_neu(); set_setting('kdl_bremse', '0'); }
    $t = ['rueckspielung' => 'Datenbank wurde zurückgespielt', 'konsole' => 'auf der Konsole ausgeschaltet',
        'pause' => 'der Server hat länger als 3 Stunden nicht nachgesehen (Ausfall oder altes Abbild)', 'probelauf' => $an ? 'Probelauf für einzelne Konten, 24 Stunden' : 'Probelauf nach 24 Stunden beendet'][$grund] ?? '';
    log_event('system', 'Kontolöschung in den Diensten: Freigabe auf dem Server ' . ($an ? 'erteilt' : 'weggenommen'), ['actor' => 'System', 'level' => 'warn', 'result' => 'ok', 'detail' => $t]);
}
function kdl_auftrag(int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM konto_dienste WHERE id = ?'); $st->execute([$id]); $j = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $j ?: null;
}
const KDL_BREMSE_TEXT = ['voll' => 'mehr als 10 Konten in 24 Stunden', 'uhr' => 'die Uhr des Servers ist gesprungen', 'unlesbar' => 'der Zähler auf dem Server ist nicht lesbar'];
/** Das Root-Script hat seine Bremse gezogen → Zentrale + höchstens ein Eintrag am Tag (bei neuem Grund sofort) */
function kdl_bremse_melden(string $grund = 'voll'): void {
    if (!isset(KDL_BREMSE_TEXT[$grund])) $grund = 'voll';
    $alt = kdl_frisch('kdl_bremse_grund') === $grund ? (int)kdl_frisch('kdl_bremse') : 0; set_setting('kdl_bremse', (string)kdl_now()); set_setting('kdl_bremse_grund', $grund);
    if ($alt < kdl_now() - 86400) log_event('system', 'Kontolöschung in den Diensten angehalten', ['actor' => 'System', 'level' => 'warn', 'result' => 'fehler', 'detail' => KDL_BREMSE_TEXT[$grund] . ' – bitte prüfen (ghostnode konto-dienste status)']);
}
function kdl_erledigt(array $j): void {
    if ($j['dienst'] === 'mastodon') site_db()->prepare('DELETE FROM konto_dienste_sozial WHERE uid = ?')->execute([(int)$j['uid']]);   // dort weg: nichts mehr zu merken
    site_db()->prepare('DELETE FROM konto_dienste WHERE id = ?')->execute([(int)$j['id']]);
    kdl_log($j, 'Kontolöschung in einem Dienst erledigt', 'info');
}
function kdl_text(string $s): string { return mb_substr(trim((string)preg_replace('/[^\p{L}\p{N} .,:()#„“–\/_-]+/u', ' ', log_scrub($s, 300))), 0, 200); }
/** Wiederholen hilft nicht oder darf nicht sein → Zentrale */
function kdl_pruefen(array $j, string $why): void {
    site_db()->prepare("UPDATE konto_dienste SET stand = 'pruefen', err = ? WHERE id = ? AND stand = 'offen'")->execute([kdl_text($why), (int)$j['id']]);
    kdl_log($j, 'Kontolöschung in einem Dienst: bitte prüfen', 'warn', kdl_text($why));
}
/** Beginn der ersten Ausführung: Fristen zählen ab hier, nicht ab dem Anlegen – Schalter aus, Bedenkzeit und Anhalten verbrauchen nichts */
function kdl_erst(array $j): int {
    site_db()->prepare('UPDATE konto_dienste SET lief = ? WHERE id = ?')->execute([kdl_now(), (int)$j['id']]);   // bleibt auch nach einer Pause stehen (kdl_ueberfaellig)
    if ((int)$j['erst'] > 0) return (int)$j['erst'];
    site_db()->prepare('UPDATE konto_dienste SET erst = ? WHERE id = ? AND erst = 0')->execute([kdl_now(), (int)$j['id']]);
    return kdl_now();
}
/** nach einer Pause (Schalter, Freigabe, Anhalten): Fristen beginnen mit der nächsten Ausführung neu */
function kdl_fristen_neu(int $uid = 0): void {
    site_db()->prepare("UPDATE konto_dienste SET erst = 0 WHERE stand = 'offen'" . ($uid ? ' AND uid = ?' : ''))->execute($uid ? [$uid] : []);
}
/** Fehler: wachsender Abstand (2 min … 6 h), nach KDL_AUFGEBEN zur Prüfung */
function kdl_fehler(array $j, string $why): void {
    $now = kdl_now(); $v = (int)$j['versuche'] + 1;
    if ($now - kdl_erst($j) > KDL_AUFGEBEN) { kdl_pruefen($j, 'seit ' . (int)(KDL_AUFGEBEN / 86400) . ' Tagen erfolglos: ' . $why); return; }
    site_db()->prepare('UPDATE konto_dienste SET versuche = ?, next_try = ?, err = ? WHERE id = ?')->execute([$v, $now + min(21600, 60 * (2 ** min(9, $v))), kdl_text($why), (int)$j['id']]);
}
/** „läuft noch“: bald wieder nachsehen, zählt nicht als Fehler (höchstens KDL_WARTEN_MAX) */
function kdl_wartet(array $j, string $why): void {
    if (kdl_now() - kdl_erst($j) > KDL_WARTEN_MAX) { kdl_fehler($j, $why !== '' ? $why : 'läuft zu lange'); return; }
    site_db()->prepare('UPDATE konto_dienste SET next_try = ?, err = ? WHERE id = ?')->execute([kdl_now() + 110, kdl_text($why), (int)$j['id']]);
}
/** Rückmeldung des Root-Scripts: {"done":[id…],"wait":{id:Text},"failed":{id:Text},"manual":{id:Text}} */
function kdl_ack(array $in): array {
    $n = ['done' => 0, 'wait' => 0, 'failed' => 0, 'manual' => 0];
    $in4 = implode(', ', array_fill(0, count(KDL_LAUF), '?'));
    $q = site_db()->prepare("SELECT * FROM konto_dienste WHERE id = ? AND stand = 'offen' AND dienst IN (" . $in4 . ')');
    $job = function ($id) use ($q): ?array { $q->execute(array_merge([(int)$id], KDL_LAUF)); $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor(); return $r ?: null; };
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
/** Postfach in Mailcow oder null. Nur ein leeres Objekt „{}“ heißt „gibt es nicht“ – jede andere Antwort ohne Postfach (Liste, Meldung, Text) ist ein Fehler. */
function kdl_mailcow_box(string $addr, ?callable $transport = null): ?array {
    $e = mcow_env();
    if (!mcow_installed() || !mcow_addr_ok($addr)) throw new McowError('Mailcow ist nicht eingerichtet.');
    [$st, $txt] = ($transport ?? 'mcow_http')('GET', $e['MCOW_API_URL'] . '/api/v1/get/mailbox/' . $addr, ['Host: ' . $e['MCOW_HOST'], 'X-API-Key: ' . $e['MCOW_API_KEY'], 'Accept: application/json'], null);
    if ($st < 200 || $st >= 300) throw new McowError('Mailcow-API: HTTP ' . $st . ' beim Nachsehen');
    $o = json_decode($txt);
    if (!$o instanceof stdClass) throw new McowError('Mailcow-API: unerwartete Antwort beim Nachsehen');
    $r = (array)$o;
    if ($r === []) return null;
    if (!is_string($r['username'] ?? null) || $r['username'] === '') throw new McowError('Mailcow-API: Antwort ohne Postfach');
    return $r;
}
/** Zuordnung Konto → Postfach entfernen (nach dem Löschen bzw. wenn die Zentrale den Auftrag von Hand abschließt) */
function kdl_mail_zuordnung_weg(int $uid, string $addr): void {
    $db = mrg_db();
    $db->prepare('DELETE FROM mailcow_box WHERE user_id = ? AND LOWER(address) = ?')->execute([$uid, $addr]);
    $db->prepare('DELETE FROM mailcow_imap WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM mailreg_requests WHERE user_id = ? AND LOWER(address) = ?')->execute([$uid, $addr]);
}
/** Ein Postfach endgültig löschen. → ['done'|'manual', Text]; wirft bei Fehlern (Wiederholung) */
function kdl_mail_loeschen(int $uid, string $addr, ?callable $transport = null): array {
    require_once __DIR__ . '/mailreg.php';
    $weg = fn() => kdl_mail_zuordnung_weg($uid, $addr);
    if (!mcow_installed()) {
        if (is_file(MCOW_ENV_FILE)) throw new McowError('Zugang zur Mailcow-Schnittstelle nicht lesbar');   // eingerichtet, aber gerade nicht nutzbar → nicht als erledigt werten
        $weg(); return ['done', ''];
    }
    if (!mcow_addr_ok($addr)) return ['manual', 'Adresse ungültig'];
    if (kdl_mail_reserviert($addr)) return ['manual', 'Team- oder System-Postfach – wird nie automatisch gelöscht'];
    $hat = function () use ($addr, $transport): ?array {   // Mailcow antwortet ohne Treffer mit {}
        return kdl_mailcow_box($addr, $transport);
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
/** Ein Postfach-Auftrag, angestoßen vom Root-Script → [Code wie im Root-Script (0 erledigt, 1 Fehler, 3 von Hand), Text]. Ausgeführt nur, was kdl_darf erlaubt. */
function kdl_mail_auftrag(int $id, ?callable $transport = null): array {
    $j = kdl_auftrag($id);
    if (!$j || $j['dienst'] !== 'mailcow' || !kdl_darf($id)) return [1, 'gerade nicht freigegeben'];
    try { [$r, $why] = kdl_mail_loeschen((int)$j['uid'], (string)$j['kennung'], $transport); return [$r === 'done' ? 0 : 3, $why]; }
    catch (McowError $e) { return [1, $e->getMessage()]; }
    catch (Throwable $e) { error_log('kdl_mail_auftrag #' . (int)$j['uid'] . ': ' . get_class($e) . ' ' . $e->getMessage()); return [1, 'interner Fehler']; }
}

// ---------------------------------------------------------------- Zentrale (Benutzer → Löschungen in den Diensten)

const KDL_ADMIN_ACTIONS = ['kdl_retry' => 'users.manage', 'kdl_done' => 'users.manage', 'kdl_alt' => 'users.manage', 'kdl_name_frei' => 'users.manage',
    'kdl_vormerken' => 'users.manage', 'kdl_schalter' => 'users.manage', 'kdl_halt' => 'users.manage', 'kdl_weiter' => 'users.manage', 'kdl_zurueck' => 'users.manage'];
const KDL_NUR_ROOT = ['kdl_alt', 'kdl_vormerken', 'kdl_name_frei', 'kdl_schalter', 'kdl_halt', 'kdl_weiter', 'kdl_zurueck'];   // nur Besitzerin/RootAdmin (kdl_admin)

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
    return kdl_intern_ok($me) ? site_db()->query("SELECT id, uid, grund FROM konto_dienste WHERE dienst = 'alle' AND stand = 'frueher' ORDER BY uid LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) : [];
}
/** Bei ausgeschaltetem Schalter gelöschte Konten, über deren Dienste noch niemand entschieden hat (nur Besitzerin/RootAdmin) → [['uid', 'n', 'seit', 'grund', 'halt'], …] */
function kdl_entscheiden_liste(?array $me, int $limit = 500): array {
    return kdl_intern_ok($me) ? site_db()->query("SELECT uid, COUNT(*) AS n, MIN(created) AS seit, MIN(ab) AS ab, MAX(grund) AS grund FROM konto_dienste WHERE stand = 'entscheiden' GROUP BY uid ORDER BY uid LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC) : [];
}
function kdl_entscheiden_zahl(): int { return (int)site_db()->query("SELECT COUNT(DISTINCT uid) FROM konto_dienste WHERE stand = 'entscheiden'")->fetchColumn(); }
/** Entscheidung der Zentrale: diese Konten sollen auch in den Diensten gelöscht werden. Die Bedenkzeit beginnt jetzt. → die wirklich vorgemerkten Nummern */
function kdl_vormerken(array $uids): array {
    $db = site_db(); $n = [];
    foreach (array_unique(array_map('intval', $uids)) as $uid) {
        if ($uid <= 0 || kdl_konto_da($uid)) continue;
        $db->beginTransaction();
        try {
            $st = $db->prepare("UPDATE konto_dienste SET stand = 'offen', ab = ?, halt = 0, versuche = 0, next_try = 0, erst = 0, lief = 0, err = '' WHERE uid = ? AND stand = 'entscheiden'");
            $st->execute([kdl_now() + kdl_bedenkzeit() * 3600, $uid]);
            if ($st->rowCount() > 0) kdl_frei_merken($uid);
            $db->commit();
            if ($st->rowCount() > 0) $n[] = $uid;
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
    return $n;
}
/** Seit so vielen Tagen fällig und noch nie ausgeführt (egal warum: Schalter aus, keine Freigabe, angehalten, Probelauf); 0 = im Rahmen. Art. 17: ein Monat. */
function kdl_ueberfaellig(array $j): int {
    $s = kdl_now() - (int)$j['ab'];
    return $j['stand'] === 'offen' && (int)$j['lief'] === 0 && $s > KDL_LIEGT_MAX ? intdiv($s, 86400) : 0;
}
/** Zahl für „Offene Aufgaben“: was von Hand geprüft werden muss und was zu lange liegt – auch bei ausgeschaltetem Schalter */
function kdl_pruef_zahl(?array $me): int {
    return count(array_filter(kdl_liste($me, 5000), fn($j) => $j['stand'] === 'pruefen' || kdl_ueberfaellig($j) > 0))
        + count(array_filter(kdl_entscheiden_liste($me, 5000), fn($r) => $r['grund'] === 'fehlt' || kdl_now() - (int)$r['ab'] > KDL_LIEGT_MAX));   // zu entscheiden: je Konto einmal; fehlt ein Konto unerklärt, sofort
}
/** Rücknahme in der Bedenkzeit: alle Aufträge des Kontos weg, danach nur noch von Hand (wie frühere Löschungen). → false, wenn die Bedenkzeit schon vorbei ist */
function kdl_zurueck(int $uid): bool {
    $db = site_db(); $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst <> 'alle' AND ab <= ?"); $st->execute([$uid, kdl_now()]); $spaet = (int)$st->fetchColumn(); $st->closeCursor();
        if ($spaet) { $db->rollBack(); return false; }
        $db->prepare('DELETE FROM konto_dienste WHERE uid = ?')->execute([$uid]); $db->prepare('DELETE FROM konto_dienste_frei WHERE uid = ?')->execute([$uid]);
        $db->prepare("INSERT INTO konto_dienste (uid, dienst, kennung, stand, grund, created) VALUES (?, 'alle', '', 'frueher', 'zurueckgenommen', ?)")->execute([$uid, kdl_now()]);
        $db->commit(); return true;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
function kdl_admin(array $me, string $act, int $id, string $wert = ''): string {
    if (!empty($me['preview'])) throw new KdlError('Nicht während „Ansicht als Rolle“.');
    if (in_array($act, KDL_NUR_ROOT, true) && !kdl_intern_ok($me)) throw new KdlError('Das dürfen nur die Besitzerin und RootAdmins.');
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
        kdl_auftraege((int)$j['uid'], kdl_now());   // bewusste Entscheidung: ohne weitere Bedenkzeit
        site_db()->prepare("UPDATE konto_dienste SET stand = 'entschieden' WHERE id = ?")->execute([$id]);
        log_record('system', 'Frühere Löschung: Dienste jetzt löschen', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => 'geloeschte-' . (int)$j['uid'], 'level' => 'warn'], true);
        return 'Konto #' . (int)$j['uid'] . ': ' . (kdl_automatisch() ? 'Die Dienste werden jetzt gelöscht.' : 'vorgemerkt. Ausgeführt wird erst, wenn das Löschen in den Diensten eingeschaltet ist.');
    }
    if ($act === 'kdl_vormerken') {   // $wert = Konto-Nummern mit Komma, $id = bestätigte Anzahl
        $uids = preg_match('/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9})*$/D', $wert) ? array_values(array_unique(array_map('intval', explode(',', $wert)))) : [];
        if (!$uids) throw new KdlError('Bitte mindestens ein Konto auswählen.');
        if ($id !== count($uids)) throw new KdlError('Die bestätigte Anzahl passt nicht zur Auswahl – nichts vorgemerkt.');
        $ok = kdl_vormerken($uids); $n = count($ok); if (!$n) throw new KdlError('Zu diesen Konten gibt es nichts mehr zu entscheiden.');
        $teile = [[]];   // je Eintrag höchstens 40 Nummern und 220 Zeichen: Protokolle und Discord kürzen längere Texte
        foreach ($ok as $u) { $t = end($teile); if (count($t) >= 40 || strlen(implode(', #', $t)) > 208) $teile[] = []; $teile[array_key_last($teile)][] = $u; }
        foreach ($teile as $t) log_record('system', 'Dienste-Löschung vorgemerkt', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'level' => 'warn', 'detail' => count($t) . ' von ' . $n . ': #' . implode(', #', $t) . ' · Bedenkzeit ' . kdl_bedenkzeit() . ' h'], true);
        return $n . ($n === 1 ? ' Konto' : ' Konten') . ' zur Löschung vorgemerkt. ' . (kdl_bedenkzeit() ? 'Die Bedenkzeit von ' . kdl_bedenkzeit() . ' Stunden beginnt jetzt.' : 'Es gibt keine Bedenkzeit.') . (kdl_automatisch() ? '' : ' Gelöscht wird erst, wenn Schalter und Server-Freigabe an sind.');
    }
    if (!in_array('users.manage', (array)($me['permissions'] ?? []), true) && !kdl_intern_ok($me)) throw new KdlError('Dafür fehlt das Recht „Benutzer verwalten“.');
    if ($act === 'kdl_schalter') {   // $id = Bedenkzeit in Stunden, $wert = an|aus
        if (!in_array($wert, ['an', 'aus'], true) || $id < 0 || $id > 72) throw new KdlError('Bedenkzeit: 0 bis 72 Stunden.');
        if ($wert === 'an' && !kdl_an()) kdl_fristen_neu();
        set_setting('kdl_an', $wert === 'an' ? '1' : '0'); set_setting('kdl_bedenkzeit', (string)$id);
        log_record('system', 'Kontolöschung in den Diensten: ' . ($wert === 'an' ? 'eingeschaltet' : 'ausgeschaltet'), ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'level' => 'warn', 'detail' => 'Bedenkzeit ' . $id . ' h'], true);
        return $wert === 'an' ? 'Eingeschaltet – ' . (kdl_automatisch() ? 'fällige Aufträge werden jetzt ausgeführt.' : (kdl_server()['an'] ? 'auf dem Server läuft gerade nur ein Probelauf für einzelne Konten.' : 'gelöscht wird erst nach der Freigabe auf dem Server: ghostnode konto-dienste an')) : 'Ausgeschaltet – es wird nichts gelöscht. Wer ab jetzt sein Konto löscht, steht in den Diensten zur Entscheidung.';
    }
    $j = kdl_auftrag($id);
    if (in_array($act, ['kdl_halt', 'kdl_weiter', 'kdl_zurueck'], true)) {   // gilt für das ganze Konto, $id = einer seiner Aufträge
        if (!$j || !isset(KDL_DIENSTE[$j['dienst']]) || $j['stand'] === 'entscheiden') throw new KdlError('Diesen Auftrag gibt es nicht mehr.');
        $uid = (int)$j['uid']; $o = ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => 'geloeschte-' . $uid, 'level' => 'warn'];
        if ($act === 'kdl_zurueck') {
            if (!kdl_zurueck($uid)) throw new KdlError('Die Bedenkzeit ist vorbei – anhalten geht weiterhin.');
            log_record('system', 'Dienste-Löschung zurückgenommen', $o, true);
            return 'Konto #' . $uid . ': Die Konten in den Diensten bleiben. Das Konto auf der Webseite ist und bleibt gelöscht.' . (($s = kdl_sozial_text($uid)) !== '' ? ' ' . $s : '');
        }
        site_db()->prepare('UPDATE konto_dienste SET halt = ? WHERE uid = ?')->execute([$act === 'kdl_halt' ? 1 : 0, $uid]);
        if ($act === 'kdl_weiter') kdl_fristen_neu($uid);
        log_record('system', $act === 'kdl_halt' ? 'Dienste-Löschung angehalten' : 'Dienste-Löschung fortgesetzt', $o, true);
        return 'Konto #' . $uid . ($act === 'kdl_halt' ? ': angehalten. Ein Dienst, der gerade löscht, führt das noch zu Ende.' . (kdl_sozial_frist($uid) ? ' ' . kdl_sozial_text($uid) : '') : ': läuft weiter.');
    }
    if ($j && (!isset(KDL_DIENSTE[$j['dienst']]) || !in_array($j['stand'], ['offen', 'pruefen'], true))) $j = null;   // Sammelzeilen („alle“) sind keine Aufträge
    if (!$j || (in_array($j['dienst'], KDL_INTERN, true) && !kdl_intern_ok($me))) throw new KdlError('Diesen Auftrag gibt es nicht mehr.');
    $name = KDL_DIENSTE[$j['dienst']][0] ?? '?';
    if ($act === 'kdl_retry') {
        site_db()->prepare("UPDATE konto_dienste SET stand = 'offen', versuche = 0, next_try = 0, err = '', erst = 0 WHERE id = ?")->execute([$id]);
        kdl_log($j, 'Dienst-Löschung erneut versucht', 'warn', '', $me);
        return $name . ': Löschung wird erneut versucht (innerhalb weniger Minuten).';
    }
    if ($act === 'kdl_done') {
        if ($j['stand'] !== 'pruefen') throw new KdlError('Nur Aufträge, die von Hand zu prüfen sind, lassen sich abschließen.');
        if ($j['dienst'] === 'mailcow') { require_once __DIR__ . '/mailreg.php'; kdl_mail_zuordnung_weg((int)$j['uid'], (string)$j['kennung']); }
        if ($j['dienst'] === 'mastodon') site_db()->prepare("DELETE FROM konto_dienste_sozial WHERE uid = ? AND art = 'sperre'")->execute([(int)$j['uid']]);
        site_db()->prepare('DELETE FROM konto_dienste WHERE id = ?')->execute([$id]);
        kdl_log($j, 'Dienst-Löschung von Hand abgeschlossen', 'warn', '', $me);
        return $name . ': als von Hand erledigt abgeschlossen.';
    }
    throw new KdlError('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- GhostSocials: gelöscht melden oder nur sperren?
//
// GhostSocials fragt nach jeder Änderung den Stand ab (sozapi user.get). „deleted“ heißt dort: sperren und nach 30 Tagen endgültig löschen. Nur
// „nicht aktiv“ heißt: sperren wie bei einem Bann, ohne Frist (im Fork gelesen: account_state_worker.rb, purge_guard.rb – dort ist nichts zu ändern).
// Es zählt der Schalter beim Löschen des Kontos.
//   Schalter aus: wie bisher „deleted“ → GhostSocials löscht selbst nach 30 Tagen. Anhalten und Zurücknehmen wirken darauf NICHT.
//   Schalter an:  nur Sperre; gelöscht wird allein über den Auftrag (Bedenkzeit, Anhalten, Rücknahme, Bremse, Freigabe auf dem Server).
// Was einmal gemeldet ist, bleibt: GhostSocials nimmt ein „deleted“ nie zurück. Darum steht je Konto fest, was gemeldet wurde (konto_dienste_sozial).

const KDL_SOZIAL_TAGE = 30;
function kdl_sozial_zeile(int $uid): ?array {
    $st = site_db()->prepare('SELECT * FROM konto_dienste_sozial WHERE uid = ?'); $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $r ?: null;
}
/** Antwort für ein Konto, das es nicht (mehr) gibt: „sperre“ oder „geloescht“ */
function kdl_sozial_art(int $uid): string {
    if ($r = kdl_sozial_zeile($uid)) return (string)$r['art'];
    if (kdl_wartet_entscheidung($uid, 'loeschung')) return 'geloescht';   // bei „aus“ gelöscht, der Schalter kann inzwischen anders stehen
    return kdl_frei_da($uid) || kdl_an() ? 'sperre' : 'geloescht';
}
/**
 * Unmittelbar vor der Meldung: Art festhalten → Feld für user.changed. Bei „sperre“ muss es einen Auftrag (oder eine Entscheidung der Zentrale) geben,
 * sonst bliebe das Konto dort für immer gesperrt liegen. $gewollt = echte Kontolöschung; sonst (Konto fehlt ohne Löschung) nur zur Entscheidung in der Zentrale.
 */
function kdl_sozial_feld(int $uid, bool $gewollt = false): string {
    $art = kdl_sozial_art($uid);
    try { if (!kdl_sozial_zeile($uid)) site_db()->prepare('INSERT INTO konto_dienste_sozial (uid, art, ts) VALUES (?, ?, ?)')->execute([$uid, $art, kdl_now()]); }
    catch (PDOException $e) { $art = kdl_sozial_art($uid); }   // zwei Läufe zugleich: der erste gilt
    if ($art !== 'sperre') return 'deleted';
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste WHERE uid = ? AND dienst IN ('mastodon', 'alle')"); $st->execute([$uid]); $n = (int)$st->fetchColumn(); $st->closeCursor();
    // ohne den Vermerk „darf von selbst laufen“ immer zur Entscheidung; „fehlt“ = das Konto ist weg, ohne dass es jemand gelöscht hat
    if (!$n && kdl_neu($uid, 'mastodon', '', $gewollt ? 'loeschung' : 'fehlt', null, kdl_frei_da($uid) ? 'offen' : 'entscheiden') && !$gewollt)
        kdl_log(['uid' => $uid, 'dienst' => 'mastodon'], 'Konto fehlt auf der Webseite, ohne dass es gelöscht wurde', 'warn', 'bitte in der Zentrale entscheiden');
    return 'active';
}
/** Zeitpunkt, ab dem GhostSocials selbst löscht (gemeldet, als der Schalter aus war); 0 = nein oder schon vorbei */
function kdl_sozial_frist(int $uid): int {
    $r = kdl_sozial_zeile($uid); $bis = $r && $r['art'] === 'geloescht' ? (int)$r['ts'] + KDL_SOZIAL_TAGE * 86400 : 0;
    return $bis > kdl_now() ? $bis : 0;
}
function kdl_sozial_text(int $uid): string {
    if ($bis = kdl_sozial_frist($uid)) return 'Ausnahme GhostSocials: Dort ist das Konto schon als gelöscht gemeldet. GhostSocials löscht es selbst um den ' . date('d.m.Y', $bis) . '. Verhindern lässt sich das nur dort (Moderation → Konten → Sperre aufheben).';
    $r = kdl_sozial_zeile($uid);
    if ($r) return $r['art'] === 'sperre' ? 'In GhostSocials bleibt es gesperrt.' : 'GhostSocials hat es 30 Tage nach der Meldung selbst gelöscht, außer die Sperre wurde dort aufgehoben.';
    require_once __DIR__ . '/sozapi.php';
    return sozapi_enabled() ? 'GhostSocials: Hier ist keine Meldung vermerkt. Wurde das Konto früher schon als gelöscht gemeldet, löscht GhostSocials es 30 Tage danach selbst.' : '';
}
/** Zahl der Konten, die GhostSocials noch selbst löscht */
function kdl_sozial_zahl(): int {
    $st = site_db()->prepare("SELECT COUNT(*) FROM konto_dienste_sozial WHERE art = 'geloescht' AND ts > ?"); $st->execute([kdl_now() - KDL_SOZIAL_TAGE * 86400]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n;
}
/** Zahl der Konten, die dort nur gesperrt sind und erst über Auftrag oder Entscheidung gelöscht werden */
function kdl_sozial_gesperrt(): int { return (int)site_db()->query("SELECT COUNT(*) FROM konto_dienste_sozial WHERE art = 'sperre'")->fetchColumn(); }
/**
 * GhostSocials fragt nach einem Konto, das es hier nicht mehr gibt und zu dem nichts vermerkt ist (gelöscht vor Migration 43): Bei „an“ lautet die Antwort
 * „nur Sperre“ – ohne Eintrag bliebe es dort für immer gesperrt liegen. Darum kommt es zur Entscheidung in die Zentrale. Nichts wird von selbst gelöscht.
 */
function kdl_sozial_nachtragen(int $uid): void {
    try {
        if ($uid <= 0 || !kdl_an() || kdl_sozial_zeile($uid) || kdl_loeschung_laeuft($uid) || kdl_frei_da($uid)) return;
        $st = site_db()->prepare('SELECT COUNT(*) FROM konto_dienste WHERE uid = ?'); $st->execute([$uid]); $n = (int)$st->fetchColumn(); $st->closeCursor(); if ($n) return;
        require_once __DIR__ . '/konto_loeschen.php'; $prot = array_filter(kl_protokoll_lesen(), fn($e) => (int)$e['uid'] === $uid);
        if (array_filter($prot, fn($e) => (int)$e['zeit'] >= kdl_seit())) return;   // nach der Einführung gelöscht: hatte seinen Auftrag, der ist fertig
        if (!$prot && $uid > (int)site_db()->query('SELECT COALESCE(MAX(id), 0) FROM users')->fetchColumn()) return;   // Nummer gab es nie
        if (!kdl_neu($uid, 'alle', '', 'sozial')) return;
        site_db()->prepare("UPDATE konto_dienste SET stand = 'frueher' WHERE uid = ? AND dienst = 'alle'")->execute([$uid]);
        site_db()->prepare("INSERT INTO konto_dienste_sozial (uid, art, ts) VALUES (?, 'sperre', ?)")->execute([$uid, kdl_now()]);
    } catch (Throwable $e) { error_log('kdl_sozial_nachtragen: ' . get_class($e)); }   // die Antwort an GhostSocials hängt nicht daran
}
/** Löscht GhostSocials Konten, die JETZT gelöscht werden, selbst nach 30 Tagen? (Texte für Mitglieder) */
function kdl_sozial_selbst(): bool { require_once __DIR__ . '/sozapi.php'; return !kdl_an() && sozapi_enabled(); }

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
            if ($d === 'mailcow') {   // zweite Adressen desselben Postfachs nur nennen (gelöscht werden sie mit dem Postfach)
                $z = site_db()->prepare('SELECT address FROM mailcow_zweit WHERE user_id = ? ORDER BY address'); $z->execute([$uid]);
                $adr = array_values(array_unique(array_merge($adr, $z->fetchAll(PDO::FETCH_COLUMN))));
            }
            $out[] = ['name' => $name, 'text' => $text, 'genutzt' => $genutzt, 'adressen' => $adr];
        } catch (Throwable $e) { error_log('kdl_vorschau ' . $d . ': ' . get_class($e)); $out[] = ['name' => $name, 'text' => $text, 'genutzt' => false, 'adressen' => []]; }
    }
    return $out;
}
