<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Con-Rechner: Export (JSON, CSV, ICS) und Import (JSON mit Prüfung). Importierte Daten sind nicht vertrauenswürdig:
 * nur bekannte Felder, feste Grenzen, vorhandene Cons werden nie überschrieben.
 */
const CON_IMPORT_MAX_BYTES = 6000000;   // Konto-Grenze 5 MB + Reserve; größere, absichtlich verschachtelte Dateien sprengen sonst den Speicher
const CON_EXPORT_FORMAT = 'ghostnode-conplan';   // Kennung bleibt, damit frühere Exporte importierbar sind

function con_export_json(array $data, string $only = ''): string {
    $cons = $data['plans'];
    if ($only !== '') $cons = array_values(array_filter($cons, function ($c) use ($only) { return $c['id'] === $only; }));
    return json_encode(['format' => CON_EXPORT_FORMAT, 'version' => CON_VERSION, 'exported' => date('c'), 'plans' => $cons, 'pack_templates' => $only === '' ? $data['pack_templates'] : []],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Schutz gegen Formel-Einschleusung in Tabellenprogrammen */
function con_csv_cell($v): string {
    $s = (string)$v;
    return $s !== '' && preg_match('/^[=+\-@\t\r]|^\s+[=+\-@]/u', $s) ? "'" . $s : $s;
}

function con_export_csv(array $con): string {
    $f = fopen('php://temp', 'w+');
    fwrite($f, "\xEF\xBB\xBF");
    $people = array_column($con['people'], 'name', 'id');
    $put = function (array $row) use ($f) { fputcsv($f, array_map('con_csv_cell', $row), ';', '"', ''); };
    $put(['Datum', 'Bezeichnung', 'Kategorie', 'Status', 'Betrag', 'Währung', 'Kurs', 'Betrag EUR', 'Schon bezahlt EUR', 'Fällig', 'Zahlart', 'Bezahlt von', 'Geteilt mit', 'Aufteilung', 'Pfand', 'Notiz']);
    foreach ($con['expenses'] as $e) {
        $v = con_exp_eur($con, $e);
        $d = function ($x) { return $x ? date('d.m.Y', strtotime($x)) : ''; };
        $put([$d($e['date']), $e['title'], CON_CATS[$e['category']][1], CON_EXP_STATUS[$e['status']][1], con_input($e['cents']), $e['currency'], $e['rate'],
              $v ? con_input($v['total']) : 'Kurs fehlt', $v ? con_input($v['paid']) : '', $d($e['due']), CON_METHODS[$e['method']] ?? '', $people[$e['payer']] ?? 'Ich',
              implode(', ', array_map(function ($id) use ($people) { return $people[$id] ?? $id; }, array_keys(con_weights($con, $e)))), CON_SPLIT_MODES[$e['split_mode']] ?? 'Gleich',
              $e['deposit'] ? 'ja' : '', format_plain($e['docs'])]);
    }
    rewind($f);
    $out = stream_get_contents($f);
    fclose($f);
    return $out;
}

function con_ics_esc($s): string { return str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", "\\n"], (string)$s); }

/** Lange Zeilen nach RFC 5545 umbrechen (75 Oktette), ohne Zeichen zu zerteilen */
function con_ics_fold(string $line): string {
    $out = '';
    while (strlen($line) > 73) { $part = mb_strcut($line, 0, 73, 'UTF-8'); if ($part === '') break; $out .= $part . "\r\n "; $line = substr($line, strlen($part)); }
    return $out . $line;
}

/** Termine eines Plans als VEVENT-Zeilen: Zeitraum, Programmpunkte, fällige Aufgaben und Zahlungen; $remind = Erinnerung am Vortag */
function con_ics_events(array $con, bool $remind = false): array {
    $esc = 'con_ics_esc';
    $stamp = gmdate('Ymd\THis\Z');
    $safe = function ($id) { return preg_replace('/[^a-z0-9_-]/i', '', (string)$id); };
    $out = [];
    $day = function (string $uidPart, string $date, string $title, string $desc = '', string $loc = '', bool $alarm = false, string $end = '') use (&$out, $stamp, $esc) {
        array_push($out, 'BEGIN:VEVENT', 'UID:' . $uidPart . '@ghostnode', 'DTSTAMP:' . $stamp, 'DTSTART;VALUE=DATE:' . str_replace('-', '', $date),
            'DTEND;VALUE=DATE:' . str_replace('-', '', con_add_days($end ?: $date, 1)), 'SUMMARY:' . $esc($title));
        if ($loc !== '') $out[] = 'LOCATION:' . $esc($loc);
        if ($desc !== '') $out[] = 'DESCRIPTION:' . $esc($desc);
        if ($alarm) array_push($out, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . $esc($title), 'TRIGGER:-P1D', 'END:VALARM');
        $out[] = 'END:VEVENT';
    };
    $id = $safe($con['id']);
    $start = con_date($con['start']);
    if ($start !== '') $day('plan-' . $id, $start, $con['name'], '', trim($con['venue'] . ', ' . $con['city'], ', '), false, con_date($con['end']) ?: $start);
    foreach (con_schedule($con) as $s) {
        if ($s['from'] === '') { if (!$s['date']) continue; $s['from'] = $s['date'] . ' 10:00'; $s['to'] = $s['date'] . ' 11:00'; }
        $fmt = function ($x) { return str_replace(['-', ':', ' '], ['', '', 'T'], $x) . '00'; };
        $desc = trim(format_plain($s['note']) . ($s['ref'] !== '' ? "\nBuchungsnummer: " . $s['ref'] : '') . ($s['link'] !== '' ? "\n" . $s['link'] : ''));
        array_push($out, 'BEGIN:VEVENT', 'UID:' . $safe($s['id']) . '-' . $id . '@ghostnode', 'DTSTAMP:' . $stamp, 'DTSTART;TZID=Europe/Berlin:' . $fmt($s['from']), 'DTEND;TZID=Europe/Berlin:' . $fmt($s['to']),
            'SUMMARY:' . $esc(($s['fav'] ? '★ ' : '') . $s['title']), 'LOCATION:' . $esc(trim($s['place'] . ', ' . $s['address'], ', ')), 'DESCRIPTION:' . $esc($desc), 'END:VEVENT');
    }
    foreach ($con['segments'] ?? [] as $g) {
        $from = strtotime((string)$g['dep']); $to = strtotime((string)$g['arr']);
        if (!$from || !$to) continue;
        array_push($out, 'BEGIN:VEVENT', 'UID:' . $safe($g['id']) . '-' . $id . '@ghostnode', 'DTSTAMP:' . $stamp, 'DTSTART:' . gmdate('Ymd\THis\Z', $from), 'DTEND:' . gmdate('Ymd\THis\Z', max($to, $from)),
            'SUMMARY:' . $esc(trim($g['mode'] . ': ' . $g['from'] . ' → ' . $g['to'], ': ')), 'DESCRIPTION:' . $esc(trim($g['note'] . ($g['ref'] !== '' ? "\nBuchungsnummer: " . $g['ref'] : ''))), 'END:VEVENT');
    }
    foreach ($con['tasks'] ?? [] as $t) if (empty($t['done']) && con_date($t['due']) !== '') $day('task-' . $safe($t['id']) . '-' . $id, $t['due'], 'Aufgabe: ' . $t['title'], trim($con['name'] . ($t['who'] !== '' ? "\n" . $t['who'] : '')), '', $remind);
    foreach ($con['expenses'] as $e) if ($e['status'] === 'open' && con_date($e['due']) !== '') $day('due-' . $safe($e['id']) . '-' . $id, $e['due'], 'Fällig: ' . $e['title'], $con['name'], '', $remind);
    return $out;
}

function con_ics_wrap(array $events): string {
    $out = array_merge(['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GhostNode//GhostPlaner//DE', 'CALSCALE:GREGORIAN', 'X-WR-CALNAME:GhostPlaner'], $events, ['END:VCALENDAR']);
    return implode("\r\n", array_map('con_ics_fold', $out)) . "\r\n";
}

function con_export_ics(array $con): string { return con_ics_wrap(con_ics_events($con)); }

// ---------- Kalender-Abo je Konto (nur die Prüfsumme der geheimen Adresse wird gespeichert, Standard aus) ----------

function con_feed_info(int $uid): ?array {
    $st = site_db()->prepare('SELECT created FROM planer_feeds WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}

/** neue geheime Adresse (die alte gilt sofort nicht mehr); der Klartext wird nur jetzt zurückgegeben */
function con_feed_create(int $uid): string {
    con_need_uid($uid);
    $token = bin2hex(random_bytes(24));
    con_feed_revoke($uid);
    site_db()->prepare('INSERT INTO planer_feeds (user_id, hash, created, minute, hits) VALUES (?, ?, ?, 0, 0)')->execute([$uid, hash('sha256', $token), time()]);
    return $token;
}

function con_feed_revoke(int $uid): void { site_db()->prepare('DELETE FROM planer_feeds WHERE user_id = ?')->execute([$uid]); }

/** @return array [HTTP-Status, Inhalt] – alle nicht archivierten Pläne des Kontos, dem die Adresse gehört */
function con_feed_serve(string $token): array {
    if (!preg_match('/^[0-9a-f]{48}$/', $token)) return [404, ''];
    $st = site_db()->prepare('SELECT user_id, minute, hits FROM planer_feeds WHERE hash = ?'); $st->execute([hash('sha256', $token)]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    if (!$r || !con_account_open((int)$r['user_id'])) return [404, ''];
    $minute = intdiv(time(), 60);
    $hits = (int)$r['minute'] === $minute ? (int)$r['hits'] : 0;
    if ($hits >= CON_FEED_PER_MIN) return [429, ''];
    site_db()->prepare('UPDATE planer_feeds SET minute = ?, hits = ? WHERE user_id = ?')->execute([$minute, $hits + 1, (int)$r['user_id']]);
    $events = [];
    foreach (con_load((int)$r['user_id'])['plans'] as $con) if (empty($con['archived'])) $events = array_merge($events, con_ics_events($con, true));
    return [200, con_ics_wrap($events)];
}

// ---------- Import ----------

function con_s($v, int $max, string $def = ''): string { return is_string($v) || is_int($v) || is_float($v) ? mb_substr((string)$v, 0, $max) : $def; }
function con_n($v, int $min, int $max): int { return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (int)max($min, min($max, round((float)$v))) : $min; }
function con_ident($v, string $prefix): string { return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v) ? $v : con_id($prefix); }
function con_rows($v, int $max): array {
    if (!is_array($v)) return [];
    if (count($v) > $max) throw new InvalidArgumentException('Zu viele Einträge in der Datei.');
    return array_values(array_filter($v, 'is_array'));
}

function con_sanitize(array $c): array {
    $status = function ($v, array $allowed, string $def) { return is_string($v) && isset($allowed[$v]) ? $v : $def; };
    $cur = function ($v) { return is_string($v) && isset(CON_CURRENCIES[$v]) ? $v : 'EUR'; };
    $url = function ($v) { $u = con_s($v, 500); return safe_url($u) === '#' ? '' : $u; };
    $time = function ($v) { $t = con_s($v, 5); return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : ''; };
    $people = []; $pids = [];
    foreach (con_rows($c['people'] ?? [], 50) as $p) {
        $id = con_ident($p['id'] ?? '', 'u');
        if (isset($pids[$id])) continue;
        $pids[$id] = true;
        $people[] = ['id' => $id, 'name' => con_s($p['name'] ?? '', 40) ?: '?', 'me' => !empty($p['me'])];
    }
    if (!array_filter($people, function ($p) { return $p['me']; })) { $people = array_merge([['id' => 'me', 'name' => 'Ich', 'me' => true]], array_values(array_filter($people, function ($p) { return $p['id'] !== 'me'; }))); $pids['me'] = true; }
    $pid = function ($v) use ($pids) { return is_string($v) && isset($pids[$v]) ? $v : 'me'; };
    $expenses = [];
    foreach (con_rows($c['expenses'] ?? [], 2000) as $e) {
        $cents = isset($e['cents']) ? con_n($e['cents'], 0, CON_MAX_CENTS) : (int)max(0, min(CON_MAX_CENTS, round((float)(is_numeric($e['amount'] ?? null) ? $e['amount'] : 0) * 100)));
        $pays = [];
        foreach (con_rows($e['payments'] ?? [], 100) as $z) $pays[] = ['id' => con_ident($z['id'] ?? '', 'z'), 'cents' => con_n($z['cents'] ?? 0, 0, CON_MAX_CENTS), 'date' => con_date(con_s($z['date'] ?? '', 10)), 'rate' => con_rate_str(con_s($z['rate'] ?? '', 20))];
        $values = [];
        foreach (is_array($e['split_values'] ?? null) ? $e['split_values'] : [] as $k => $v) if (isset($pids[$k]) && con_n($v, 0, CON_MAX_CENTS) > 0) $values[$k] = con_n($v, 0, CON_MAX_CENTS);
        $split = array_values(array_filter(is_array($e['split'] ?? null) ? $e['split'] : [], function ($x) use ($pids) { return is_string($x) && isset($pids[$x]); }));
        $expenses[] = con_exp_fill(['id' => con_ident($e['id'] ?? '', 'e'), 'title' => con_s($e['title'] ?? '', 120), 'amount' => $cents / 100, 'cents' => $cents, 'currency' => $cur($e['currency'] ?? ''),
            'category' => $status($e['category'] ?? '', CON_CATS, 'other'), 'status' => $status($e['status'] ?? '', CON_EXP_STATUS, 'paid'), 'date' => con_date(con_s($e['date'] ?? '', 10)), 'due' => con_date(con_s($e['due'] ?? '', 10)),
            'method' => $status($e['method'] ?? '', CON_METHODS, ''), 'payer' => $pid($e['payer'] ?? ''), 'split' => $split, 'docs' => con_s($e['docs'] ?? '', 4000), 'rate' => con_rate_str(con_s($e['rate'] ?? '', 20)),
            'rate_auto' => !empty($e['rate_auto']), 'payments' => $pays, 'cancel_until' => con_date(con_s($e['cancel_until'] ?? '', 10)), 'deposit' => !empty($e['deposit']), 'returned' => con_date(con_s($e['returned'] ?? '', 10)),
            'split_mode' => $status($e['split_mode'] ?? '', CON_SPLIT_MODES, 'equal'), 'split_values' => $values, 'per' => $status($e['per'] ?? '', CON_PER, ''), 'qty' => con_n($e['qty'] ?? 0, 0, 366),
            'unit_cents' => con_n($e['unit_cents'] ?? 0, 0, CON_MAX_CENTS), 'plan_cents' => con_n($e['plan_cents'] ?? 0, 0, CON_MAX_CENTS)]);
    }
    $rates = [];
    foreach (is_array($c['rates'] ?? null) ? $c['rates'] : [] as $k => $v) if (isset(CON_CURRENCIES[$k]) && con_rate_str(con_s($v, 20)) !== '') $rates[$k] = con_rate_str(con_s($v, 20));
    $cats = [];
    foreach (is_array($c['cat_budgets'] ?? null) ? $c['cat_budgets'] : [] as $k => $v) if (isset(CON_CATS[$k]) && is_numeric($v) && $v > 0 && $v <= CON_MAX_CENTS / 100) $cats[$k] = (float)$v;
    $sched = [];
    foreach (con_rows($c['schedule'] ?? [], 1000) as $s) $sched[] = ['id' => con_ident($s['id'] ?? '', 's'), 'date' => con_date(con_s($s['date'] ?? '', 10)), 'time' => $time($s['time'] ?? ''), 'end' => $time($s['end'] ?? ''),
        'title' => con_s($s['title'] ?? '', 120), 'place' => con_s($s['place'] ?? '', 80), 'note' => con_s($s['note'] ?? '', 1000), 'fav' => !empty($s['fav']),
        'address' => con_s($s['address'] ?? '', 200), 'ref' => con_s($s['ref'] ?? '', 60), 'link' => $url($s['link'] ?? '')];
    $tasks = [];
    foreach (con_rows($c['tasks'] ?? [], 500) as $x) $tasks[] = ['id' => con_ident($x['id'] ?? '', 't'), 'title' => con_s($x['title'] ?? '', 150), 'due' => con_date(con_s($x['due'] ?? '', 10)), 'who' => con_s($x['who'] ?? '', 60),
        'repeat' => $status($x['repeat'] ?? '', CON_REPEAT, ''), 'done' => !empty($x['done']), 'done_at' => con_date(con_s($x['done_at'] ?? '', 10)), 'note' => con_s($x['note'] ?? '', 300)];
    $segments = [];   // Reiseabschnitte (neutral; die Übergabe aus der Bahn-Suche folgt)
    foreach (con_rows($c['segments'] ?? [], 100) as $x) $segments[] = ['id' => con_ident($x['id'] ?? '', 'g'), 'mode' => con_s($x['mode'] ?? '', 60), 'from' => con_s($x['from'] ?? '', 120), 'to' => con_s($x['to'] ?? '', 120),
        'dep' => con_s($x['dep'] ?? '', 25), 'arr' => con_s($x['arr'] ?? '', 25), 'ref' => con_s($x['ref'] ?? '', 60), 'note' => con_s($x['note'] ?? '', 300)];
    $pack = [];
    foreach (con_rows($c['packing'] ?? [], 500) as $x) $pack[] = ['id' => con_ident($x['id'] ?? '', 'p'), 'group' => con_s($x['group'] ?? '', 40) ?: 'Sonstiges', 'text' => con_s($x['text'] ?? '', 150),
        'done' => !empty($x['done']), 'done_back' => !empty($x['done_back']), 'qty' => max(1, con_n($x['qty'] ?? 1, 1, 99))];
    $wish = [];
    foreach (con_rows($c['wishlist'] ?? [], 500) as $w) $wish[] = ['id' => con_ident($w['id'] ?? '', 'w'), 'title' => con_s($w['title'] ?? '', 120), 'shop' => con_s($w['shop'] ?? '', 80),
        'price' => is_numeric($w['price'] ?? null) ? max(0, min(CON_MAX_CENTS / 100, (float)$w['price'])) : 0, 'prio' => max(1, con_n($w['prio'] ?? 2, 1, 3)), 'cat' => in_array($w['cat'] ?? '', ['merch', 'art', 'suit', 'other'], true) ? $w['cat'] : 'merch',
        'link' => $url($w['link'] ?? ''), 'note' => con_s($w['note'] ?? '', 300), 'bought' => !empty($w['bought']), 'expense' => isset($w['expense']) ? con_ident($w['expense'], 'e') : ''];
    $sett = [];
    foreach (con_rows($c['settlements'] ?? [], 500) as $s) if (isset($pids[$s['from'] ?? '']) && isset($pids[$s['to'] ?? '']) && con_n($s['cents'] ?? 0, 0, CON_MAX_CENTS) > 0)
        $sett[] = ['id' => con_ident($s['id'] ?? '', 'x'), 'from' => $s['from'], 'to' => $s['to'], 'cents' => con_n($s['cents'], 0, CON_MAX_CENTS), 'date' => con_date(con_s($s['date'] ?? '', 10)), 'note' => con_s($s['note'] ?? '', 200)];
    $start = con_date(con_s($c['start'] ?? '', 10)); $end = con_date(con_s($c['end'] ?? '', 10));
    $icon = mb_substr(con_s($c['icon'] ?? '', 16), 0, 4);
    return con_blank(['id' => con_ident($c['id'] ?? '', 'c'), 'name' => con_s($c['name'] ?? '', 80) ?: 'Unbenannte Con', 'icon' => $icon ?: '🎪', 'start' => $start, 'end' => $end !== '' && $start !== '' && $end < $start ? '' : $end,
        'city' => con_s($c['city'] ?? '', 80), 'venue' => con_s($c['venue'] ?? '', 120), 'website' => $url($c['website'] ?? ''), 'hotel' => con_s($c['hotel'] ?? '', 200),
        'budget' => is_numeric($c['budget'] ?? null) ? max(0, min(CON_MAX_CENTS / 100, (float)$c['budget'])) : 0.0, 'currency' => $cur($c['currency'] ?? ''),
        'fx_rate' => (float)(con_rate_str(con_s($c['fx_rate'] ?? 1, 20)) ?: 1), 'status' => $status($c['status'] ?? '', CON_STATUS, 'planned'), 'notes' => con_s($c['notes'] ?? '', 50000),
        'people' => $people, 'expenses' => $expenses, 'cat_budgets' => $cats, 'schedule' => $sched, 'packing' => $pack, 'wishlist' => $wish, 'created' => con_n($c['created'] ?? 0, 0, 4102444800),
        'rates' => $rates, 'buffer_pct' => con_n($c['buffer_pct'] ?? 0, 0, 100), 'settlements' => $sett, 'trash' => [], 'art' => $status($c['art'] ?? '', CON_ARTS, 'con'), 'archived' => !empty($c['archived']), 'tasks' => $tasks, 'segments' => $segments]);
}

/** Inhalt der Vorschau zurück aus dem Formular (gzip + Base64, damit auch große Dateien durch das Formular passen) */
function con_payload_decode(string $payload): string {
    $raw = (string)base64_decode($payload, true);
    if (strncmp($raw, "\x1f\x8b", 2) === 0) $raw = (string)@gzdecode($raw, CON_IMPORT_MAX_BYTES + 1);
    return $raw;
}

/** Datei prüfen (auch ein Rohstand con_data.json v2/v3). Wirft InvalidArgumentException. */
function con_import_parse(string $json): array {
    if ($json === '') throw new InvalidArgumentException('Die Datei ist leer oder nicht lesbar.');
    if (strlen($json) > CON_IMPORT_MAX_BYTES) throw new InvalidArgumentException('Die Datei ist zu groß (höchstens 6 MB).');
    $j = json_decode($json, true, 32);
    if (is_array($j) && !isset($j['plans']) && isset($j['cons'])) $j['plans'] = $j['cons'];   // Rohstand con_data.json
    if (!is_array($j) || !is_array($j['plans'] ?? null) || (isset($j['format']) && $j['format'] !== CON_EXPORT_FORMAT) || (int)($j['version'] ?? 0) < 2 || (int)($j['version'] ?? 0) > CON_VERSION)
        throw new InvalidArgumentException('Das ist keine gültige Planer-Datei.');
    $rows = con_rows($j['plans'], CON_LIMITS['plans']);
    if (!$rows) throw new InvalidArgumentException('In der Datei ist kein Plan.');
    $v2 = (int)$j['version'] < 3;
    $cons = [];
    foreach ($rows as $c) {
        $clean = con_sanitize($c);   // erst prüfen, dann (bei altem Stand) wie beim Laden auf Version 3 heben
        $cons[] = $v2 ? con_upgrade_con($clean) : $clean;
    }
    $tpl = [];
    foreach (con_rows($j['pack_templates'] ?? [], 20) as $t) {
        $items = [];
        foreach (con_rows($t['items'] ?? [], 500) as $it) $items[] = ['group' => con_s($it['group'] ?? '', 40) ?: 'Sonstiges', 'text' => con_s($it['text'] ?? '', 150), 'qty' => max(1, con_n($it['qty'] ?? 1, 1, 99))];
        if ($items) $tpl[] = ['id' => con_ident($t['id'] ?? '', 't'), 'name' => con_s($t['name'] ?? '', 60) ?: '?', 'items' => $items];
    }
    return ['cons' => $cons, 'pack_templates' => $tpl];
}

/** Zusammenführen ohne zu überschreiben: doppelte IDs bekommen neue */
function con_import_merge(array &$data, array $in): int {
    $have = array_flip(array_column($data['plans'], 'id'));
    foreach ($data['trash_plans'] ?? [] as $t) $have[$t['item']['id'] ?? ''] = true;   // Rückgängig bleibt eindeutig
    foreach ($in['cons'] as $c) {
        if (isset($have[$c['id']])) $c['id'] = con_id();
        $have[$c['id']] = true;
        $data['plans'][] = $c;
    }
    $tids = array_flip(array_column($data['pack_templates'], 'id'));
    foreach ($in['pack_templates'] as $t) { if (count($data['pack_templates']) >= 20) break; if (isset($tids[$t['id']])) $t['id'] = con_id('t'); $data['pack_templates'][] = $t; }
    return count($in['cons']);
}
