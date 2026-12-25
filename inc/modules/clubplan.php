<?php
declare(strict_types=1);
/**
 * 📋 Planungs-Board an Clubs und Club-Events: ein Link auf ein CryptPad-Dokument (Kanban, Text, Tabelle …) auf GhostPad (cdocs.<domain>; alte docs.-Links gehen weiter).
 *
 * SICHERHEIT: Ein CryptPad-Link trägt den Zugangsschlüssel im Fragment (#…). Wer den Link kennt, kann das Dokument öffnen. Deshalb:
 *  - gespeichert wird nur ein Link, der genau https://<docs-host>/<app>/ (+ optional #Fragment) ist (auch die frühere Adresse – wird auf die neue umgeschrieben) – keine fremden Hosts, kein http, kein javascript:;
 *  - sichtbar NUR für echte Mitglieder des Clubs (Besitzer:in, Moderation, Mitglied) MIT dem Recht docs.access ($who['_docs'], von nexusweb gesetzt;
 *    die App-Schnittstelle setzt es nie) – nie in Club-Liste, Kalender, iCal, Discord-Feed, Föderation, Statistik, Gäste-Ansichten;
 *  - setzen darf, wer den Club bzw. das Event bearbeiten darf (Club-Leitung), zusätzlich Mitglied + docs.access; entfernen darf jede Club-Leitung
 *    (auch die Seiten-Moderation – ein schlechter Link muss weg können);
 *  - im Protokoll/Audit steht nur „Planungs-Board gesetzt/entfernt“, nie die Adresse.
 * Speicherung: additive Spalte plan_board (Club und Club-Event), idempotent beim ersten Zugriff; nichts wird gelöscht.
 * Nie 18+-Lockerung: 18+-Clubs/-Events bleiben hinter den bestehenden Toren (cl_get/ad_ok) – dieses Modul öffnet nichts.
 */
const PLAN_MAX_LEN = 600;
const PLAN_FRAGMENT_RX = '[A-Za-z0-9\/_+=%.,~-]{1,400}';

/** Spalten anlegen (SQLite + MySQL/MariaDB; „gibt es schon“ wird übergangen) */
function plan_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('clubs_plan_schema', '0') === '1') return;
    foreach (["ALTER TABLE clubs ADD COLUMN plan_board TEXT NOT NULL DEFAULT ''", "ALTER TABLE club_events ADD COLUMN plan_board TEXT NOT NULL DEFAULT ''"] as $sql) {
        try { $db->exec($sql); } catch (Throwable $e) { /* Spalte gibt es schon */ }
    }
    set_setting('clubs_plan_schema', '1');
}

/** https://<docs-host>/ oder '' (nicht eingerichtet) */
function plan_docs_base(?string $base = null): string {
    if ($base !== null) return $base;
    if (!function_exists('docs_url')) { try { require_once __DIR__ . '/docs.php'; } catch (Throwable $e) { return ''; } }
    return function_exists('docs_url') ? docs_url() : '';
}

/** Link prüfen → bereinigter Link ('' = kein Board). Wirft NcError bei allem anderen. */
function plan_clean(string $url, ?string $base = null, ?string $altHost = null): string {
    $url = trim($url);
    if ($url === '') return '';
    $own = $base === null;
    $base = plan_docs_base($base);
    if (!preg_match('#^https://([a-z0-9.-]+)/$#', $base, $m)) throw new NcError('Die GhostPad (CryptPad) sind hier nicht eingerichtet.');
    if (strlen($url) > PLAN_MAX_LEN) throw new NcError('Planungs-Board: Link zu lang (höchstens ' . PLAN_MAX_LEN . ' Zeichen).');
    $apps = implode('|', array_map('preg_quote', array_keys(DOCS_TYPES)));
    $alt = $altHost ?? ($own && function_exists('docs_alt_host') ? docs_alt_host() : '');
    if ($alt !== '' && str_starts_with($url, 'https://' . $alt . '/')) $url = $base . substr($url, strlen('https://' . $alt . '/'));   // Adresse vor dem Umzug
    if (!preg_match('#^https://' . preg_quote($m[1], '#') . '/(' . $apps . ')/(\#' . PLAN_FRAGMENT_RX . ')?$#D', $url))
        throw new NcError('Planungs-Board: nur ein Link auf unsere Dokumente (' . $base . '<Art>/…) – kein fremder Server, kein http.');
    return $url;
}

/** Darf diese Person das Board dieses Clubs sehen? (echtes Mitglied + docs.access + Dokumente eingerichtet) */
function plan_can_see(array $club, array $who, ?string $base = null): bool {
    if (empty($who['_docs']) || empty($who['vrc_id'])) return false;
    if (plan_docs_base($base) === '') return false;
    $m = cl_member((int)$club['id'], (string)$who['vrc_id']);
    return $m && $m['status'] === 'active' && in_array($m['role'], ['owner', 'mod', 'member'], true);
}
/** für die Oberfläche: darf Boards sehen/setzen (Dokumente eingerichtet + Recht + Mitglied)? */
function plan_ui(array $club, array $who): array { return ['ok' => plan_can_see($club, $who)]; }

/**
 * Wert aus der Eingabe übernehmen: null = Feld fehlt (nichts ändern), sonst der geprüfte Link ('' = entfernen).
 * Setzen braucht Mitglied + docs.access, Entfernen nicht. Wirft vor jeder Änderung.
 */
function plan_prepare(array $club, array $who, array $in): ?string {
    if (!array_key_exists('plan_board', $in)) return null;
    $url = plan_clean(is_string($in['plan_board']) ? $in['plan_board'] : '');
    if ($url !== '' && !plan_can_see($club, $who)) throw new NcError('Ein Planungs-Board setzen können nur Club-Mitglieder mit dem Recht „Dokumente“.');
    return $url;
}
function plan_log(array $club, array $who, string $before, string $after, string $what): void {
    if ($before === $after) return;
    $act = $after === '' ? 'entfernt' : ($before === '' ? 'gesetzt' : 'geändert');
    cl3_log($club, $who, 'Planungs-Board', '', $what . $act);   // nur die Tatsache, nie die Adresse
}
function plan_store_club(array $club, array $who, ?string $url): void {
    if ($url === null) return;
    $old = (string)($club['plan_board'] ?? '');
    if ($old === $url) return;
    cl_db()->prepare('UPDATE clubs SET plan_board = ? WHERE id = ?')->execute([$url, (int)$club['id']]);
    plan_log($club, $who, $old, $url, '');
}
function plan_store_event(array $club, array $who, int $eventId, ?string $url): void {
    if ($url === null) return;
    $st = cl_db()->prepare('SELECT plan_board FROM club_events WHERE id = ? AND club_id = ?'); $st->execute([$eventId, (int)$club['id']]);
    $old = $st->fetchColumn(); if ($old === false) return;
    if ((string)$old === $url) return;
    cl_db()->prepare('UPDATE club_events SET plan_board = ? WHERE id = ?')->execute([$url, $eventId]);
    plan_log($club, $who, (string)$old, $url, 'Event #' . $eventId . ': ');
}

/** Boards in die Ansicht „Club“ legen – nur wenn sichtbar; sonst bleibt alles unverändert */
function plan_decorate(array $out, array $club, array $who): array {
    if (!plan_can_see($club, $who)) return $out;
    $out['plan'] = ['ok' => true, 'board' => (string)($club['plan_board'] ?? '')];
    $ids = [];
    foreach (['events', 'archive'] as $k) foreach ((array)($out[$k] ?? []) as $e) $ids[] = (int)$e['id'];
    $boards = [];
    if ($ids) {
        $st = cl_db()->prepare('SELECT id, plan_board FROM club_events WHERE club_id = ? AND id IN (' . implode(',', array_map('intval', $ids)) . ')'); $st->execute([(int)$club['id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $boards[(int)$r['id']] = (string)$r['plan_board'];
    }
    foreach (['events', 'archive'] as $k) if (isset($out[$k])) foreach ($out[$k] as $i => $e) $out[$k][$i]['plan_board'] = $boards[(int)$e['id']] ?? '';
    return $out;
}

/** Aktion „event_plan“: nur das Planungs-Board eines bestehenden Events setzen/ändern/entfernen (Club-Leitung) */
function cl_event_plan(array $who, int $id, array $in): array {
    cl_need_ok($who); $ev = cl_event_row($id); $c = cl_get((string)$ev['club_id']); cl_need_staff($c, $who);
    $plan = plan_prepare($c, $who, $in);
    if ($plan === null) throw new NcError('Kein Link angegeben.');
    plan_store_event($c, $who, $id, $plan);
    return ['msg' => $plan === '' ? 'Planungs-Board entfernt.' : 'Planungs-Board gespeichert.'];
}
