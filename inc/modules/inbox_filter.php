<?php
declare(strict_types=1);
/**
 * 📬 Mail-Filter im Postfach (9.7, Wunsch der Besitzerin): eigene Ordner, Papierkorb, Stern, Regeln, Absender sperren/erlauben und
 * Abwesenheitsnotiz. Regeln wirken bei der Zustellung (tools/inbox-deliver.php → inbox_deliver → inbox_filter_apply), der Reihe nach;
 * nach dem ersten Treffer ist Schluss, außer die Regel sagt „weiter prüfen“.
 *   • Bedingungen: Von / An / Betreff / Text enthält | ist gleich | endet auf (ohne Groß/klein, KEINE regulären Ausdrücke – kein ReDoS),
 *     Spam-Punkte über X (von rspamd), Anhang entfernt (ja). Wert höchstens 200 Zeichen.
 *   • Aktionen: in Ordner verschieben, als gelesen markieren, Stern, löschen (= Papierkorb, nie endgültig), Absender sperren.
 *   • Sperrliste → Papierkorb; Erlaubt-Liste → nie im Spam-Ordner. Beides wirkt NACH Postfix/rspamd: was dort abgewiesen wird, bleibt abgewiesen.
 *   • Abwesenheitsnotiz (RFC 3834): höchstens eine Antwort je Absender in 7 Tagen, nie an Spam, Listen, automatische Mails, noreply-/System-
 *     Adressen oder eigene Adressen; mit „Auto-Submitted: auto-replied“. Weiterleiten nach außen gibt es bewusst (noch) nicht.
 * Grenzen: 50 Regeln, 30 Ordner, 200 Einträge je Liste und Konto. Vorbild waren Sieve (RFC 5228) und RFC 3834 als Beschreibung – kein fremder Code.
 */

const INBOX_MAX_RULES = 50;
const INBOX_MAX_FOLDERS = 30;
const INBOX_MAX_SENDERS = 200;
const INBOX_VAC_DAYS = 7;          // eine Abwesenheitsantwort je Absender in 7 Tagen
const INBOX_VAC_DAILY = 50;        // höchstens 50 Abwesenheitsantworten am Tag
const INBOX_RULE_FIELDS = ['from' => 'Von', 'to' => 'An', 'subject' => 'Betreff', 'body' => 'Text', 'score' => 'Spam-Punkte', 'attachment' => 'Anhang entfernt'];
const INBOX_RULE_OPS = ['contains' => 'enthält', 'equals' => 'ist gleich', 'ends' => 'endet auf', 'gt' => 'über', 'yes' => 'ja'];
const INBOX_RULE_ACTIONS = ['move' => 'in Ordner verschieben', 'read' => 'als gelesen markieren', 'star' => 'mit Stern markieren', 'trash' => 'löschen (Papierkorb)', 'block' => 'Absender sperren'];
/** Absender, denen nie automatisch geantwortet wird (lokaler Teil) */
const INBOX_VAC_NEVER = ['noreply', 'no-reply', 'donotreply', 'do-not-reply', 'mailer-daemon', 'postmaster', 'listserv', 'majordomo', 'bounce', 'bounces', 'root', 'daemon'];

// ------------------------------------------------------------------ Ordner
function inbox_folders(int $uid): array {
    if ($uid <= 0) return [];   // 📮 Team-Postfächer haben keine eigenen Ordner
    $st = site_db()->prepare('SELECT f.id, f.name, f.sort, (SELECT COUNT(*) FROM inbox_mail m WHERE m.folder_id = f.id AND m.user_id = f.user_id AND m.deleted_at IS NULL AND m.trashed_at IS NULL AND m.spam = 0) AS n,
        (SELECT COUNT(*) FROM inbox_mail m WHERE m.folder_id = f.id AND m.user_id = f.user_id AND m.deleted_at IS NULL AND m.trashed_at IS NULL AND m.spam = 0 AND m.read_at IS NULL) AS unread
        FROM inbox_folder f WHERE f.user_id = ? ORDER BY f.sort, f.id');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function inbox_folder_owned(int $uid, int $fid): bool {
    if ($fid <= 0 || $uid <= 0) return false;
    $st = site_db()->prepare('SELECT COUNT(*) FROM inbox_folder WHERE id = ? AND user_id = ?'); $st->execute([$fid, $uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
function inbox_folder_name(string $name): string {
    $n = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub($name, 'UTF-8'))));
    if ($n === '' || mb_strlen($n) > 40) throw new InboxError('Ordnername: 1–40 Zeichen.');
    if (in_array(mb_strtolower($n), ['posteingang', 'gesendet', 'spam', 'papierkorb', 'filter'], true)) throw new InboxError('Diesen Namen hat schon ein fester Ordner.');
    return $n;
}
function inbox_folder_add(int $uid, string $name, ?int $now = null): int {
    $n = inbox_folder_name($name);
    if (count(inbox_folders($uid)) >= INBOX_MAX_FOLDERS) throw new InboxError('Höchstens ' . INBOX_MAX_FOLDERS . ' eigene Ordner.');
    foreach (inbox_folders($uid) as $f) if (mb_strtolower((string)$f['name']) === mb_strtolower($n)) throw new InboxError('Diesen Ordner gibt es schon.');
    $db = site_db();
    $db->prepare('INSERT INTO inbox_folder (user_id, name, sort, created) VALUES (?, ?, ?, ?)')->execute([$uid, $n, count(inbox_folders($uid)), $now ?? time()]);
    return (int)$db->lastInsertId();
}
function inbox_folder_rename(int $uid, int $fid, string $name): bool {
    $n = inbox_folder_name($name);
    $st = site_db()->prepare('UPDATE inbox_folder SET name = ? WHERE id = ? AND user_id = ?'); $st->execute([$n, $fid, $uid]);
    return $st->rowCount() > 0;
}
/** Ordner löschen: Mails zurück in den Posteingang, Regeln, die dorthin verschieben, werden ausgeschaltet */
function inbox_folder_delete(int $uid, int $fid): bool {
    if (!inbox_folder_owned($uid, $fid)) return false;
    $db = site_db();
    $db->prepare('UPDATE inbox_mail SET folder_id = NULL WHERE user_id = ? AND folder_id = ?')->execute([$uid, $fid]);
    $db->prepare("UPDATE inbox_rule SET enabled = 0, arg = 0 WHERE user_id = ? AND action = 'move' AND arg = ?")->execute([$uid, $fid]);
    $db->prepare('DELETE FROM inbox_folder WHERE id = ? AND user_id = ?')->execute([$fid, $uid]);
    return true;
}
/** Mail verschieben: 0 = Posteingang, sonst eigener Ordner (holt sie auch aus Spam/Papierkorb) */
function inbox_move(int $uid, int $id, int $fid): bool {
    if ($fid !== 0 && !inbox_folder_owned($uid, $fid)) return false;
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET folder_id = ?, spam = 0, trashed_at = NULL WHERE id = ? AND $C = ? AND deleted_at IS NULL");
    $st->execute([$fid ?: null, $id, $V]);
    return $st->rowCount() > 0;
}
function inbox_trash(int $uid, int $id, ?int $now = null): bool {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET trashed_at = ? WHERE id = ? AND $C = ? AND deleted_at IS NULL AND trashed_at IS NULL");
    $st->execute([$now ?? time(), $id, $V]);
    return $st->rowCount() > 0;
}
function inbox_star(int $uid, int $id, bool $on): bool {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET starred = ? WHERE id = ? AND $C = ? AND deleted_at IS NULL");
    $st->execute([$on ? 1 : 0, $id, $V]);
    return $st->rowCount() > 0;
}
/** Papierkorb leeren (endgültig: Inhalt sofort weg, Zeile verschwindet mit dem Aufräumen) */
function inbox_trash_empty(int $uid, ?int $now = null): int {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET deleted_at = ?, body_text = '', body_html_sanitized = '', subject = '', from_name = '' WHERE $C = ? AND trashed_at IS NOT NULL AND deleted_at IS NULL" . inbox_lock_sql($T));
    $st->execute([$now ?? time(), $V]);
    return $st->rowCount();
}

// ------------------------------------------------------------------ Absender sperren / erlauben
/** „name@domain.tld“, „domain.tld“ oder „@domain.tld“ → normalisiert ('' = ungültig) */
function inbox_sender_pattern(string $p): string {
    $p = strtolower(trim($p));
    if (strpos($p, '@') === 0) $p = substr($p, 1);
    if (strlen($p) > 200 || preg_match('/[^\x21-\x7e]/', $p)) return '';
    if (strpos($p, '@') !== false) return filter_var($p, FILTER_VALIDATE_EMAIL) && !preg_match('/[<>()"\\\\,;:\s]/', $p) ? $p : '';
    return preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $p) ? $p : '';
}
function inbox_senders(int $uid, string $kind): array {
    $st = site_db()->prepare('SELECT id, pattern, created FROM inbox_sender WHERE user_id = ? AND kind = ? ORDER BY pattern');
    $st->execute([$uid, $kind === 'allow' ? 'allow' : 'block']);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function inbox_sender_add(int $uid, string $kind, string $pattern, ?int $now = null): bool {
    $kind = $kind === 'allow' ? 'allow' : 'block';
    $p = inbox_sender_pattern($pattern);
    if ($p === '') throw new InboxError('Bitte eine Adresse (name@domain.de) oder eine Domain (domain.de) angeben.');
    $have = array_column(inbox_senders($uid, $kind), 'pattern');
    if (in_array($p, $have, true)) return false;
    if (count($have) >= INBOX_MAX_SENDERS) throw new InboxError('Höchstens ' . INBOX_MAX_SENDERS . ' Einträge je Liste.');
    $db = site_db();
    $db->prepare('DELETE FROM inbox_sender WHERE user_id = ? AND kind = ? AND pattern = ?')->execute([$uid, $kind === 'allow' ? 'block' : 'allow', $p]);   // nie gleichzeitig gesperrt und erlaubt
    $db->prepare('INSERT INTO inbox_sender (user_id, pattern, kind, created) VALUES (?, ?, ?, ?)')->execute([$uid, $p, $kind, $now ?? time()]);
    return true;
}
function inbox_sender_del(int $uid, int $id): bool {
    $st = site_db()->prepare('DELETE FROM inbox_sender WHERE id = ? AND user_id = ?'); $st->execute([$id, $uid]);
    return $st->rowCount() > 0;
}
/** passt die Absender-Adresse auf einen Eintrag? (Adresse genau, Domain genau oder als Unterdomain) */
function inbox_sender_match(string $addr, array $patterns): bool {
    $addr = strtolower($addr);
    if ($addr === '' || strpos($addr, '@') === false) return false;
    $dom = substr(strrchr($addr, '@'), 1);
    foreach ($patterns as $p) {
        if (strpos($p, '@') !== false) { if ($p === $addr) return true; continue; }
        if ($dom === $p || substr($dom, -strlen($p) - 1) === '.' . $p) return true;
    }
    return false;
}

// ------------------------------------------------------------------ Regeln
/** Regel prüfen + normalisieren → Datensatz für die Tabelle (wirft InboxError mit Grund) */
function inbox_rule_clean(int $uid, array $r): array {
    $field = (string)($r['field'] ?? ''); $op = (string)($r['op'] ?? ''); $action = (string)($r['action'] ?? '');
    if (!isset(INBOX_RULE_FIELDS[$field])) throw new InboxError('Unbekanntes Feld.');
    if (!isset(INBOX_RULE_ACTIONS[$action])) throw new InboxError('Unbekannte Aktion.');
    $value = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub((string)($r['value'] ?? ''), 'UTF-8')));
    if ($field === 'score') {
        $op = 'gt';
        if (!preg_match('/^-?\d{1,3}(?:[.,]\d{1,2})?$/', $value)) throw new InboxError('Spam-Punkte: bitte eine Zahl (z. B. 4 oder 4,5).');
        $value = str_replace(',', '.', $value);
    } elseif ($field === 'attachment') { $op = 'yes'; $value = ''; }
    else {
        if (!in_array($op, ['contains', 'equals', 'ends'], true)) throw new InboxError('Unbekannter Vergleich.');
        if ($value === '' || mb_strlen($value) > 200) throw new InboxError('Suchtext: 1–200 Zeichen.');
    }
    $arg = 0;
    if ($action === 'move') { $arg = (int)($r['arg'] ?? 0); if (!inbox_folder_owned($uid, $arg)) throw new InboxError('Bitte einen eigenen Ordner wählen (zuerst unter „Ordner“ anlegen).'); }
    return ['field' => $field, 'op' => $op, 'value' => $value, 'action' => $action, 'arg' => $arg, 'stop' => empty($r['continue']) ? 1 : 0, 'enabled' => array_key_exists('enabled', $r) ? (empty($r['enabled']) ? 0 : 1) : 1];
}
function inbox_rules(int $uid, bool $onlyOn = false): array {
    $st = site_db()->prepare('SELECT * FROM inbox_rule WHERE user_id = ?' . ($onlyOn ? ' AND enabled = 1' : '') . ' ORDER BY sort, id');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function inbox_rule_save(int $uid, array $r, int $id = 0): int {
    $c = inbox_rule_clean($uid, $r);
    $db = site_db();
    if ($id > 0) {
        $st = $db->prepare('UPDATE inbox_rule SET field = ?, op = ?, value = ?, action = ?, arg = ?, stop = ?, enabled = ? WHERE id = ? AND user_id = ?');
        $st->execute([$c['field'], $c['op'], $c['value'], $c['action'], $c['arg'], $c['stop'], $c['enabled'], $id, $uid]);
        if ($st->rowCount() === 0 && !array_filter(inbox_rules($uid), fn($x) => (int)$x['id'] === $id)) throw new InboxError('Regel nicht gefunden.');
        return $id;
    }
    $n = count(inbox_rules($uid));
    if ($n >= INBOX_MAX_RULES) throw new InboxError('Höchstens ' . INBOX_MAX_RULES . ' Regeln.');
    $max = (int)(function () use ($db, $uid) { $s = $db->prepare('SELECT COALESCE(MAX(sort), 0) FROM inbox_rule WHERE user_id = ?'); $s->execute([$uid]); $v = $s->fetchColumn(); $s->closeCursor(); return $v; })();
    $db->prepare('INSERT INTO inbox_rule (user_id, sort, field, op, value, action, arg, stop, enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $max + 1, $c['field'], $c['op'], $c['value'], $c['action'], $c['arg'], $c['stop'], $c['enabled']]);
    return (int)$db->lastInsertId();
}
function inbox_rule_delete(int $uid, int $id): bool {
    $st = site_db()->prepare('DELETE FROM inbox_rule WHERE id = ? AND user_id = ?'); $st->execute([$id, $uid]);
    return $st->rowCount() > 0;
}
/** Regel eine Stelle nach oben (-1) oder unten (+1) – Reihenfolge wird dabei lückenlos neu durchnummeriert */
function inbox_rule_move(int $uid, int $id, int $dir): bool {
    $ids = array_map(fn($r) => (int)$r['id'], inbox_rules($uid));
    $i = array_search($id, $ids, true);
    if ($i === false) return false;
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($j < 0 || $j >= count($ids)) return false;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $st = site_db()->prepare('UPDATE inbox_rule SET sort = ? WHERE id = ? AND user_id = ?');
    foreach ($ids as $k => $rid) $st->execute([$k + 1, $rid, $uid]);
    return true;
}
/** Text-Vergleich ohne Groß/klein, ohne Muster (keine Laufzeit-Fallen); $hay wird auf 200 000 Zeichen begrenzt */
function inbox_rule_text(string $hay, string $op, string $needle): bool {
    $h = mb_strtolower(mb_substr($hay, 0, 200000)); $n = mb_strtolower($needle);
    if ($n === '') return false;
    if ($op === 'equals') return trim($h) === $n;
    if ($op === 'ends') return $h !== '' && mb_substr(rtrim($h), -mb_strlen($n)) === $n;
    return mb_strpos($h, $n) !== false;
}
/** passt die Regel auf die Mail? $mail: from_addr, from_name, to (Empfänger + To/Cc), subject, text, score (Punkte), attachments */
function inbox_rule_match(array $rule, array $mail): bool {
    switch ((string)$rule['field']) {
        case 'from':
            if ($rule['op'] === 'contains') return inbox_rule_text(($mail['from_name'] ?? '') . ' <' . ($mail['from_addr'] ?? '') . '>', 'contains', (string)$rule['value']);
            return inbox_rule_text((string)($mail['from_addr'] ?? ''), (string)$rule['op'], (string)$rule['value']);
        case 'to':
            if ($rule['op'] === 'contains') return inbox_rule_text((string)($mail['to'] ?? ''), 'contains', (string)$rule['value']);
            foreach (preg_split('/[\s,;<>"]+/', strtolower((string)($mail['to'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $a) if (strpos($a, '@') !== false && inbox_rule_text($a, (string)$rule['op'], (string)$rule['value'])) return true;
            return false;
        case 'subject': return inbox_rule_text((string)($mail['subject'] ?? ''), (string)$rule['op'], (string)$rule['value']);
        case 'body': return inbox_rule_text((string)($mail['text'] ?? ''), (string)$rule['op'], (string)$rule['value']);
        case 'score': return (float)($mail['score'] ?? 0) > (float)$rule['value'];
        case 'attachment': return (int)($mail['attachments'] ?? 0) > 0;
    }
    return false;
}
/**
 * Bei der Zustellung: Sperrliste → Papierkorb, Erlaubt-Liste → nie Spam, dann die Regeln der Reihe nach (erster Treffer beendet, außer „weiter“).
 * → ['spam' => 0|1, 'folder_id' => ?int, 'read_at' => ?int, 'starred' => 0|1, 'trashed_at' => ?int, 'rules' => [IDs]]
 */
function inbox_filter_apply(int $uid, array $m, string $rcpt, string $text, int $now): array {
    $out = ['spam' => !empty($m['spam']) ? 1 : 0, 'folder_id' => null, 'read_at' => null, 'starred' => 0, 'trashed_at' => null, 'rules' => []];
    $from = (string)($m['from_addr'] ?? '');
    if (inbox_sender_match($from, array_column(inbox_senders($uid, 'allow'), 'pattern'))) $out['spam'] = 0;
    if (inbox_sender_match($from, array_column(inbox_senders($uid, 'block'), 'pattern'))) { $out['trashed_at'] = $now; return $out; }
    $mail = ['from_addr' => $from, 'from_name' => (string)($m['from_name'] ?? ''), 'to' => trim($rcpt . ', ' . (string)($m['to_hdr'] ?? ''), ', '), 'subject' => (string)($m['subject'] ?? ''),
        'text' => $text, 'score' => (float)($m['score'] ?? 0), 'attachments' => (int)($m['attachments'] ?? 0)];
    $db = site_db();
    foreach (inbox_rules($uid, true) as $r) {
        if (!inbox_rule_match($r, $mail)) continue;
        $out['rules'][] = (int)$r['id'];
        switch ((string)$r['action']) {
            case 'move': if (inbox_folder_owned($uid, (int)$r['arg'])) $out['folder_id'] = (int)$r['arg']; break;
            case 'read': $out['read_at'] = $now; break;
            case 'star': $out['starred'] = 1; break;
            case 'trash': $out['trashed_at'] = $now; break;   // nie endgültig – Papierkorb
            case 'block': if ($from !== '') { try { inbox_sender_add($uid, 'block', $from, $now); } catch (InboxError $e) { /* Liste voll */ } } $out['trashed_at'] = $now; break;
        }
        $db->prepare('UPDATE inbox_rule SET hits = hits + 1 WHERE id = ?')->execute([(int)$r['id']]);
        if ((int)$r['stop'] === 1) break;
    }
    return $out;
}
/** Regel gegen die letzten 20 Mails prüfen (alle Ordner, ohne endgültig gelöschte) → Treffer (nur Anzeige, ändert nichts) */
function inbox_rule_test(int $uid, array $rule): array {
    $st = site_db()->prepare('SELECT id, from_addr, from_name, rcpt, subject, body_text, score, attachments, received FROM inbox_mail WHERE user_id = ? AND deleted_at IS NULL ORDER BY received DESC, id DESC LIMIT 20');
    $st->execute([$uid]);
    $hits = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $mail = ['from_addr' => $r['from_addr'], 'from_name' => $r['from_name'], 'to' => $r['rcpt'], 'subject' => $r['subject'], 'text' => $r['body_text'], 'score' => (int)$r['score'] / 10, 'attachments' => (int)$r['attachments']];
        if (inbox_rule_match($rule, $mail)) $hits[] = $r;
    }
    return $hits;
}
function inbox_rule_label(array $r, array $folders = []): string {
    $names = []; foreach ($folders as $f) $names[(int)$f['id']] = (string)$f['name'];
    $cond = INBOX_RULE_FIELDS[$r['field']] ?? '?';
    if ($r['field'] === 'score') $cond .= ' über ' . str_replace('.', ',', (string)$r['value']);
    elseif ($r['field'] !== 'attachment') $cond .= ' ' . (INBOX_RULE_OPS[$r['op']] ?? '?') . ' „' . $r['value'] . '“';
    $act = INBOX_RULE_ACTIONS[$r['action']] ?? '?';
    if ($r['action'] === 'move') $act = 'in „' . ($names[(int)$r['arg']] ?? '?') . '“ verschieben';
    return 'Wenn ' . $cond . ' → ' . $act . ((int)$r['stop'] === 1 ? '' : ' · weiter prüfen');
}

// ------------------------------------------------------------------ Abwesenheitsnotiz
function inbox_vacation(int $uid): array {
    $st = site_db()->prepare('SELECT * FROM inbox_vacation WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: ['user_id' => $uid, 'enabled' => 0, 'subject' => '', 'body' => '', 'date_from' => '', 'date_to' => '', 'updated' => 0];
}
function inbox_vacation_save(int $uid, bool $on, string $subject, string $body, string $from, string $to, ?int $now = null): void {
    $subject = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub($subject, 'UTF-8'))), 0, 150);
    $body = mb_substr(str_replace("\r", '', mb_scrub($body, 'UTF-8')), 0, 5000);
    foreach ([$from, $to] as $d) if ($d !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)))) throw new InboxError('Datum bitte als JJJJ-MM-TT.');
    if ($from !== '' && $to !== '' && $to < $from) throw new InboxError('Das Ende liegt vor dem Anfang.');
    if ($on && trim($body) === '') throw new InboxError('Bitte einen Text für die Abwesenheitsnotiz angeben.');
    $db = site_db();
    $db->prepare('DELETE FROM inbox_vacation WHERE user_id = ?')->execute([$uid]);
    $db->prepare('INSERT INTO inbox_vacation (user_id, enabled, subject, body, date_from, date_to, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$uid, $on ? 1 : 0, $subject, $body, $from, $to, $now ?? time()]);
}
function inbox_vacation_active(array $v, int $now): bool {
    if ((int)$v['enabled'] !== 1 || trim((string)$v['body']) === '') return false;
    $d = date('Y-m-d', $now);
    return ($v['date_from'] === '' || $d >= $v['date_from']) && ($v['date_to'] === '' || $d <= $v['date_to']);
}
/** Warum keine Abwesenheitsantwort? '' = antworten. (Spam, Bounce, Listen, automatische Mails, noreply/System, eigene Adresse, schon in 7 Tagen) */
function inbox_vacation_skip(int $uid, array $m, int $now): string {
    $from = strtolower((string)($m['from_addr'] ?? ''));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) return 'kein Absender';
    if (!empty($m['spam'])) return 'Spam';
    if (!empty($m['bounce'])) return 'Unzustellbar-Meldung';
    if (!empty($m['list'])) return 'Mailingliste';
    if (in_array((string)($m['precedence'] ?? ''), ['bulk', 'list', 'junk'], true)) return 'Massenmail';
    if (($m['auto'] ?? '') !== '' && $m['auto'] !== 'no') return 'automatische Mail';
    $local = substr($from, 0, strpos($from, '@'));
    $base = preg_replace('/\+.*$/', '', $local);
    if (in_array($base, INBOX_VAC_NEVER, true) || strpos($base, 'owner-') === 0 || substr($base, -8) === '-request' || strpos($base, 'noreply') !== false || strpos($base, 'no-reply') !== false) return 'System-Adresse';
    if (in_array($uid, inbox_resolve($from, $now), true)) return 'eigene Adresse';
    if (inbox_sender_match($from, array_column(inbox_senders($uid, 'block'), 'pattern'))) return 'gesperrt';
    $db = site_db();
    $st = $db->prepare('SELECT COUNT(*) FROM inbox_vacation_log WHERE user_id = ? AND sender = ? AND sent_at > ?'); $st->execute([$uid, $from, $now - INBOX_VAC_DAYS * 86400]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n > 0) return 'schon geantwortet';
    $st = $db->prepare('SELECT COUNT(*) FROM inbox_vacation_log WHERE user_id = ? AND sent_at > ?'); $st->execute([$uid, $now - 86400]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n >= INBOX_VAC_DAILY) return 'Tagesgrenze';
    return '';
}
/** nach der Zustellung: Abwesenheitsnotiz schicken, wenn eingeschaltet und erlaubt → true = gesendet */
function inbox_vacation_maybe(int $uid, array $m, int $now, ?callable $transport = null): bool {
    if (!mail_enabled()) return false;
    $v = inbox_vacation($uid);
    if (!inbox_vacation_active($v, $now)) return false;
    $u = user_load($uid);
    if (!$u || mail_send_denied($u, $now) !== '') return false;   // gleiche Regeln wie Schreiben (Recht mail.send, aktiv …)
    if (inbox_vacation_skip($uid, $m, $now) !== '') return false;
    $from = inbox_user_address($u, $now);
    $to = strtolower((string)$m['from_addr']);
    try { $rc = mail_parse_rcpts($to); } catch (InboxError $e) { return false; }
    $subj = trim((string)$v['subject']) !== '' ? (string)$v['subject'] : 'Automatische Antwort: ' . mb_substr((string)$m['subject'], 0, 120);
    [, $raw] = mail_build($from, user_label($u), $rc, $subj, (string)$v['body'], (string)($m['message_id'] ?? ''), $now, true);
    site_db()->prepare('INSERT INTO inbox_vacation_log (user_id, sender, sent_at) VALUES (?, ?, ?)')->execute([$uid, $to, $now]);   // vorher eintragen: nie doppelt
    try { [$ok] = ($transport ?? mail_default_transport())($from, $rc, $raw); } catch (Throwable $e) { $ok = false; }
    audit($ok ? 'Postfach: Abwesenheitsnotiz gesendet' : 'Postfach: Abwesenheitsnotiz fehlgeschlagen', '1 Empfänger (' . substr(strrchr($to, '@'), 1) . ')', $ok ? 'info' : 'warn', $u);
    return (bool)$ok;
}
