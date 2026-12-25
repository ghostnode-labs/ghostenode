<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner: Speichern und Übernahme.
 *  - Tabellen (Migration 42): planer_accounts (je Konto: aktiver Plan, Vorlagen, Papierkorb, Zähler), planer_plans (ein Plan je Zeile als JSON),
 *    planer_feeds (Prüfsumme der geheimen Kalender-Adresse). Je Zeile ein Plan, damit später gemeinsame Pläne eine Mitglieder-Tabelle
 *    bekommen können, ohne die Daten umzubauen. Konto löschen nimmt die Zeilen mit (Fremdschlüssel und inc/modules/konto_loeschen.php).
 *  - Alles gehört zu genau einem Konto: jede Funktion bekommt die Konto-Nummer ($uid) ausdrücklich.
 *  - Bestand von früher (Datei je Konto conplan_u<uid>.json bzw. con_data.json + archive/con_*.json der Besitzerin) wird nur gelesen und beim
 *    ersten Speichern in die Tabellen übernommen; die Dateien bleiben unverändert liegen, dazu entsteht eine Sicherungskopie.
 *  - con_load() liest NUR. con_transaction() liest, ändert und schreibt unter einer Sperre je Konto; so gehen bei zwei Geräten/Tabs
 *    keine Einträge verloren.
 */

class ConStoreError extends RuntimeException {}

function con_id(string $p = 'c'): string { return $p . bin2hex(random_bytes(5)); }

function con_blank(array $over = []): array {
    return $over + [
        'id' => con_id(), 'name' => 'Neue Con', 'icon' => '🎪', 'start' => '', 'end' => '', 'city' => '', 'venue' => '', 'website' => '', 'hotel' => '',
        'budget' => 0.0, 'currency' => 'EUR', 'fx_rate' => 1.0, 'status' => 'planned', 'notes' => '',
        'people' => [['id' => 'me', 'name' => 'Ich', 'me' => true]],
        'expenses' => [], 'cat_budgets' => [], 'schedule' => [], 'packing' => [], 'wishlist' => [], 'created' => time(),
        'art' => 'con', 'archived' => false, 'rates' => [], 'buffer_pct' => 0,
        'tasks' => [], 'segments' => [], 'settlements' => [], 'trash' => [],
    ];
}

/** Eine Ausgabe auf alle Felder bringen (alte Felder bleiben unangetastet) */
function con_exp_fill(array $e): array {
    $e += ['id' => '', 'title' => '', 'amount' => 0, 'currency' => 'EUR', 'status' => 'paid', 'due' => '', 'method' => '', 'payer' => 'me', 'split' => [], 'docs' => '',
           'date' => '', 'category' => 'other', 'rate' => '', 'rate_auto' => false, 'payments' => [], 'cancel_until' => '', 'deposit' => false, 'returned' => '',
           'split_mode' => 'equal', 'split_values' => [], 'per' => '', 'qty' => 0, 'unit_cents' => 0, 'plan_cents' => 0];
    if (!isset($e['cents'])) $e['cents'] = (int)round((float)$e['amount'] * 100);
    if (!isset(CON_CATS[$e['category']])) $e['category'] = CON_LEGACY_CATS[$e['category']] ?? 'other';
    if (!isset(CON_EXP_STATUS[$e['status']])) $e['status'] = 'paid';
    if ($e['id'] === '') $e['id'] = 'e' . substr(md5(json_encode($e)), 0, 10);
    return $e;
}

/** Eine Con auf alle Felder bringen (für ältere Daten) */
function con_fill(array $c): array {
    $c = $c + con_blank(['id' => $c['id'] ?? con_id()]);
    if (!array_filter($c['people'], function ($p) { return !empty($p['me']); })) array_unshift($c['people'], ['id' => 'me', 'name' => 'Ich', 'me' => true]);
    $c['expenses'] = array_map('con_exp_fill', array_values($c['expenses']));
    if (!isset(CON_ARTS[$c['art']])) $c['art'] = 'con';
    foreach ($c['segments'] as &$x) $x += ['id' => 'g' . substr(md5(json_encode($x)), 0, 10), 'mode' => '', 'from' => '', 'to' => '', 'dep' => '', 'arr' => '', 'ref' => '', 'note' => ''];
    unset($x);
    foreach ($c['schedule'] as &$x) $x += ['address' => '', 'ref' => '', 'link' => ''];
    unset($x);
    foreach ($c['tasks'] as &$x) $x += ['id' => 't' . substr(md5(json_encode($x)), 0, 10), 'title' => '', 'due' => '', 'who' => '', 'repeat' => '', 'done' => false, 'done_at' => '', 'note' => ''];
    unset($x);
    foreach ($c['packing'] as &$p) $p += ['id' => 'p' . substr(md5(json_encode($p)), 0, 10), 'group' => 'Sonstiges', 'text' => '', 'done' => false, 'done_back' => false, 'qty' => 1];
    unset($p);
    return $c;
}

/** Version 1 (eine Con im Wurzelobjekt) → Liste; feste IDs, damit auch ein reines Lesen immer dieselben liefert */
function con_migrate_v1(array $old, string $seed = 'v1'): array {
    $data = ['version' => 2, 'active' => '', 'cons' => [], 'imported' => []];
    if (!$old || (!isset($old['con_name']) && empty($old['expenses']))) return $data;
    $c = con_blank(['id' => 'c' . substr(md5($seed . json_encode($old)), 0, 10), 'name' => trim($old['con_name'] ?? '') ?: 'Unbenannte Con', 'budget' => (float)($old['total_budget'] ?? 0),
                    'notes' => (string)($old['con_docs'] ?? ''), 'status' => 'planned', 'created' => 0]);
    if (trim($c['notes']) === 'Reisepläne, Orga-Infos und wichtige Notizen hier hinterlegen...') $c['notes'] = '';
    foreach (array_values($old['expenses'] ?? []) as $n => $e) {
        $d = DateTime::createFromFormat('d.m.Y H:i', (string)($e['date'] ?? ''));
        $c['expenses'][] = ['id' => (string)($e['id'] ?? ('e' . substr(md5($seed . $n . json_encode($e)), 0, 10))), 'title' => (string)($e['title'] ?? ''), 'amount' => (float)($e['amount'] ?? 0),
                            'category' => CON_LEGACY_CATS[$e['category'] ?? ''] ?? 'other', 'status' => ($e['status'] ?? 'Bezahlt') === 'Offen' ? 'open' : 'paid',
                            'docs' => (string)($e['docs'] ?? ''), 'date' => $d ? $d->format('Y-m-d') : '', 'currency' => 'EUR', 'payer' => 'me', 'split' => [], 'due' => '', 'method' => ''];
    }
    $data['cons'][] = $c;
    $data['active'] = $c['id'];
    return $data;
}

/** Archivierte Cons (archive/con_*.json) einmalig als „vorbei“ übernehmen (nur beim Bestand der Besitzerin) */
function con_import_archives(array &$data): bool {
    $changed = false;
    foreach (json_glob(CON_ARCHIVE_DIR . 'con_*.json') as $f) {
        $base = basename($f);
        if (in_array($base, $data['imported'], true)) continue;
        $o = load_json($f, null);
        $data['imported'][] = $base;
        $changed = true;
        if (!is_array($o) || !isset($o['con_name'])) continue;
        $c = con_migrate_v1($o, $base)['cons'][0] ?? null;
        if (!$c) continue;
        $c['status'] = 'done';
        if (preg_match('/_(\d{4}-\d{2}-\d{2})_\d{6}\.json$/', $base, $m)) { $c['end'] = $m[1]; $c['created'] = strtotime($m[1]); }
        $c['archived_from'] = $base;
        $data['plans'][] = con_upgrade_con($c);
    }
    return $changed;
}

/** Version 2 → 3 (je Con): Kurse je Währung, Cent-Beträge, Kurs bezahlter Ausgaben festschreiben */
function con_upgrade_con(array $c): array {
    $c = con_fill($c);
    $cur = (string)$c['currency'];
    if ($cur !== 'EUR' && !isset($c['rates'][$cur]) && (float)$c['fx_rate'] > 0) $c['rates'][$cur] = con_rate_str((float)$c['fx_rate']);
    foreach ($c['expenses'] as &$e) {
        // Bisher galt der Con-Kurs: er bleibt nur für die bisherige Währung der Con. Andere Währungen bekommen keinen (Warnung „Kurs fehlt“).
        if ($e['status'] === 'paid' && $e['currency'] !== 'EUR' && $e['rate'] === '' && $e['currency'] === $cur && isset($c['rates'][$cur])) { $e['rate'] = $c['rates'][$cur]; $e['rate_auto'] = true; }
        if ($e['status'] !== 'paid' && !$e['plan_cents']) $e['plan_cents'] = $e['cents'];
    }
    unset($e);
    return $c;
}

/** Beliebigen gespeicherten Stand auf Version 3 bringen (rein bis auf die Archiv-Übernahme, ohne Schreiben) */
function con_upgrade(array $raw, bool $archives = false): array {
    $v = (int)($raw['version'] ?? 1);
    if ($v > CON_VERSION) throw new ConStoreError('Die Con-Daten stammen von einer neueren Version der Webseite.');
    $data = $v < 2 ? con_migrate_v1($raw) : $raw;
    if (!isset($data['plans'])) $data['plans'] = $data['cons'] ?? [];
    unset($data['cons']);
    $data += ['active' => '', 'imported' => [], 'pack_templates' => [], 'trash_plans' => []];
    $data['plans'] = array_map($v < 3 ? 'con_upgrade_con' : 'con_fill', $data['plans']);
    $data['version'] = CON_VERSION;
    con_prune_trash($data);
    if ($archives) con_import_archives($data);
    if (con_index($data, (string)$data['active']) === null) $data['active'] = $data['plans'][0]['id'] ?? '';
    return $data;
}

/** Papierkorb-Frist: Gelöschtes verschwindet nach CON_TRASH_DAYS endgültig */
function con_prune_trash(array &$data): bool {
    $old = time() - CON_TRASH_DAYS * 86400;
    $keep = function (array $list) use ($old) { return array_values(array_filter($list, function ($t) use ($old) { return (int)($t['at'] ?? time()) >= $old; })); };
    $changed = false;
    if (isset($data['trash_plans'])) { $n = $keep($data['trash_plans']); if (count($n) !== count($data['trash_plans'])) { $data['trash_plans'] = $n; $changed = true; } }
    foreach ($data['plans'] ?? [] as $i => $p) {
        $n = $keep($p['trash'] ?? []);
        if (count($n) !== count($p['trash'] ?? [])) { $data['plans'][$i]['trash'] = $n; $changed = true; }
    }
    return $changed;
}

/** Tägliches Aufräumen (inc/core/tasks.php): abgelaufene Papierkorb-Einträge auch ohne neue Änderung entfernen */
function con_purge_trash(): int {
    $n = 0;
    foreach (site_db()->query('SELECT user_id FROM planer_accounts')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        try {
            [$arr] = con_read((int)$uid);
            if (!con_prune_trash($arr)) continue;
            con_transaction((int)$uid, function (array &$d) {});
            $n++;
        } catch (Throwable $e) { error_log('GhostPlaner Aufräumen: ' . get_class($e)); }
    }
    return $n;
}

/** Datei je Konto aus der Zeit vor den Tabellen (wird nur noch gelesen) */
function con_file(int $uid): string {
    con_need_uid($uid);
    return DATA_DIR . '/json/conplan_u' . $uid . '.json';
}

function con_need_uid(int $uid): void {
    if ($uid <= 0) throw new ConStoreError('Kein Konto angegeben.');
}

/** ein Wert frisch aus der Datenbank (ohne Zwischenspeicher des Prozesses) */
function con_db_value(string $sql, array $p) {
    $st = site_db()->prepare($sql);
    $st->execute($p);
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v;
}

/** Gehört der Bestand der Besitzerin (con_data.json, Archive) diesem Konto und ist er noch nicht übernommen? */
function con_legacy_claim(int $uid): bool {
    if (con_db_value('SELECT value FROM settings WHERE key = ?', ['planer_legacy_uid']) !== false) return false;
    if (con_read_raw(DATA_DIR . '/json/conplan_legacy.json') !== null) return false;
    $o = auth_account();
    return $o !== null && (int)$o['id'] === $uid;
}

/** Gespeicherter Rohtext (Datei oder – im MySQL-Betrieb – Dokument); null = noch nichts gespeichert */
function con_read_raw(string $path): ?string {
    $key = doc_key($path);
    if ($key !== null) return doc_read($key);
    clearstatcache(true, $path);
    if (!is_file($path)) return null;
    $s = @file_get_contents($path);
    if ($s === false) throw new ConStoreError('Die Planer-Daten sind nicht lesbar.');
    return $s;
}

/** JSON lesen; Kaputtes wird nie stillschweigend durch Leeres ersetzt */
function con_json(string $raw): array {
    $arr = json_decode($raw, true);
    if (!is_array($arr)) throw new ConStoreError('Die Planer-Daten sind beschädigt – es wird nichts überschrieben. Bitte aus einer Sicherung wiederherstellen.');
    return $arr;
}

/**
 * Stand eines Kontos lesen.
 * @return array [Daten, Herkunft: ['db'=>bool, 'raw'=>?string, 'path'=>string, 'legacy'=>bool, 'version'=>int, 'rows'=>[id=>JSON], 'acc'=>?array]]
 */
function con_read(int $uid): array {
    con_need_uid($uid);
    $st = site_db()->prepare('SELECT data, minute, hits FROM planer_accounts WHERE user_id = ?');
    $st->execute([$uid]);
    $acc = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st->closeCursor();
    if ($acc) {
        $data = con_json((string)$acc['data']);
        $st = site_db()->prepare('SELECT id, data FROM planer_plans WHERE user_id = ? ORDER BY pos, id');
        $st->execute([$uid]);
        $rows = []; $data['plans'] = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $rows[(string)$r['id']] = (string)$r['data']; $data['plans'][] = con_json((string)$r['data']); }
        return [$data, ['db' => true, 'raw' => null, 'path' => '', 'legacy' => false, 'version' => CON_VERSION, 'rows' => $rows, 'acc' => $acc]];
    }
    $path = con_file($uid);
    $raw = con_read_raw($path);
    $legacy = false;
    if ($raw === null && con_legacy_claim($uid)) { $legacy = true; $path = CON_FILE; $raw = con_read_raw($path); }
    $data = $raw === null || trim($raw) === '' ? [] : con_json($raw);
    return [$data, ['db' => false, 'raw' => $raw, 'path' => $path, 'legacy' => $legacy, 'version' => max(1, (int)($data['version'] ?? 1)), 'rows' => [], 'acc' => null]];
}

function con_load(int $uid): array {
    [$arr, $from] = con_read($uid);
    if ($from['db']) $arr['version'] = CON_VERSION;
    elseif (!$arr && !$from['legacy']) $arr = ['version' => CON_VERSION];
    return con_upgrade($arr, $from['legacy']);
}

/** Sicherung des alten Formats (einmalig je Version) */
function con_backup(string $source, string $raw, int $version): void {
    $path = $source . '.v' . $version . '-backup';
    if (con_read_raw($path) !== null) return;
    $key = doc_key($path);
    $ok = $key !== null ? doc_write($key, $raw) : (file_put_contents($path, $raw, LOCK_EX) !== false);
    if (!$ok) throw new ConStoreError('Sicherungskopie konnte nicht angelegt werden – nichts geändert.');
}

/** Konto löschen: Dateien aus der Zeit vor den Tabellen samt Sicherungen (die Zeilen nimmt der Tabellen-Durchlauf) */
function con_delete_user(int $uid): void {
    foreach (json_glob(DATA_DIR . '/json/conplan_u' . $uid . '.json*') as $f) json_delete($f);
    @unlink(data_path('json/.planer_u' . $uid . '.lock'));
}

/** Datenauskunft: alles, was der Planer zu diesem Konto gespeichert hat (nichts, wenn nie etwas gespeichert wurde) */
function con_export_user(int $uid): array {
    [$data, $from] = con_read($uid);
    if (!$from['db'] && !$data) return [];
    con_prune_trash($data);
    $st = site_db()->prepare('SELECT created FROM planer_feeds WHERE user_id = ?'); $st->execute([$uid]);
    $feed = $st->fetchColumn(); $st->closeCursor();
    return $data + ['kalender_abo_seit' => $feed === false ? null : date('c', (int)$feed)];
}

/** Zählwerte für die Obergrenzen je Konto */
function con_counts(array $data): array {
    $c = ['plans' => count($data['plans']), 'pack_templates' => count($data['pack_templates'] ?? [])];
    foreach (CON_LIMITS as $k => $_) if (!isset($c[$k])) { $c[$k] = 0; foreach ($data['plans'] as $p) $c[$k] = max($c[$k], count($p[$k] ?? [])); }
    return $c;
}

/** Obergrenzen je Konto. Alter, schon größerer Bestand bleibt nutzbar – nur weiteres Wachsen wird abgelehnt. */
function con_check_limits(array $before, array $after, int $sizeBefore, int $sizeAfter): void {
    $a = con_counts($before); $b = con_counts($after);
    foreach (CON_LIMITS as $k => $max) if ($b[$k] > $max && $b[$k] > $a[$k]) throw new InvalidArgumentException('Obergrenze erreicht – bitte zuerst etwas löschen.');
    if ($sizeAfter > CON_MAX_ACCOUNT_BYTES && $sizeAfter > $sizeBefore) throw new InvalidArgumentException('Der Speicherplatz im GhostPlaner ist voll – bitte zuerst etwas löschen.');
}

/**
 * Laden–Ändern–Speichern eines Kontos unter dessen Sperre. $fn(array &$data) darf beliebig ändern; wirft sie, wird nichts gespeichert.
 * @return mixed Rückgabe von $fn
 */
function con_transaction(int $uid, callable $fn) {
    con_need_uid($uid);
    $h = @fopen(data_path('json/.planer_u' . $uid . '.lock'), 'c');
    if (!$h || !flock($h, LOCK_EX)) throw new ConStoreError('Speichern gerade nicht möglich – bitte noch einmal versuchen.');
    try {
        [$arr, $from] = con_read($uid);
        if (!$from['db'] && !$arr && !$from['legacy']) $arr = ['version' => CON_VERSION];
        if ($from['db']) $arr['version'] = CON_VERSION;
        $minute = intdiv(time(), 60);
        $hits = $from['acc'] && (int)$from['acc']['minute'] === $minute ? (int)$from['acc']['hits'] : 0;
        if ($hits >= CON_RATE_PER_MIN) throw new InvalidArgumentException('Zu viele Änderungen in kurzer Zeit – bitte eine Minute warten.');
        $data = con_upgrade($arr, $from['legacy']);
        $before = $data;
        $ret = $fn($data);
        con_check_limits($before, $data, strlen((string)json_encode($before)), strlen((string)json_encode($data)));
        if (!$from['db'] && $from['raw'] !== null && $from['version'] < CON_VERSION) con_backup($from['path'], $from['raw'], $from['version']);
        con_write($uid, $data, $from, $minute, $hits + 1);
        return $ret;
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

/** Nur Geändertes schreiben, alles in einer Datenbank-Transaktion */
function con_write(int $uid, array $data, array $from, int $minute, int $hits): void {
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $plans = $data['plans'];
    unset($data['plans']);
    $acc = json_encode($data, $flags);
    $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM planer_accounts WHERE user_id = ?')->execute([$uid]);
        $db->prepare('INSERT INTO planer_accounts (user_id, data, minute, hits, updated) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $acc, $minute, $hits, time()]);
        $keep = [];
        $del = $db->prepare('DELETE FROM planer_plans WHERE user_id = ? AND id = ?');
        $ins = $db->prepare('INSERT INTO planer_plans (user_id, id, pos, art, data, updated) VALUES (?, ?, ?, ?, ?, ?)');
        $pos = $db->prepare('UPDATE planer_plans SET pos = ? WHERE user_id = ? AND id = ?');
        foreach ($plans as $i => $p) {
            $id = (string)$p['id'];
            if (isset($keep[$id])) throw new ConStoreError('Zwei Pläne haben dieselbe Nummer – nichts geändert.');
            $json = json_encode($p, $flags);
            if ($json === false) throw new ConStoreError('Die Planer-Daten konnten nicht gespeichert werden.');
            $keep[$id] = true;
            if (($from['rows'][$id] ?? null) === $json) { $pos->execute([$i, $uid, $id]); continue; }
            $del->execute([$uid, $id]);
            $ins->execute([$uid, $id, $i, (string)$p['art'], $json, time()]);
        }
        foreach (array_keys($from['rows']) as $id) if (!isset($keep[$id])) $del->execute([$uid, (string)$id]);
        if ($from['legacy']) set_setting('planer_legacy_uid', (string)$uid);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** Index eines Plans (oder null) – 0 ist gültig, daher === null prüfen */
function con_index(array $data, string $id): ?int {
    foreach ($data['plans'] as $i => $c) if (($c['id'] ?? '') === $id) return $i;
    return null;
}

function con_item_index(array $list, string $id): ?int {
    foreach ($list as $i => $x) if (($x['id'] ?? '') === $id) return $i;
    return null;
}

/** Kurzinfo eines Kontos für die Kachel im Index (liest nur) */
function con_live_info(int $uid): string {
    try {
        $data = con_load($uid);
        $i = con_index($data, (string)$data['active']);
        $c = $i === null ? null : $data['plans'][$i];
        if (!$c) return '';
        $r = con_calc($c);
        $h = con_headline($c, $r);
        return $c['name'] . ' · ' . $h['label'] . ($h['value'] !== null ? ' ' . con_money($h['value']) : '');
    } catch (Throwable $e) {
        return '';
    }
}
