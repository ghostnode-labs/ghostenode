<?php
/**
 * 9.3 Newsletter für Creator-Neuigkeiten (newsletter.php, Admin → 📰 Newsletter) – nur mit Opt-in.
 *
 *  - Doppeltes Opt-in: Anmeldung (angemeldet mit der Konto-E-Mail oder einer anderen Adresse; Gäste nur, wenn im Admin erlaubt)
 *    → Bestätigungs-Mail mit Link → erst nach Klick auf „Bestätigen“ (POST, damit Link-Vorschauen von Mail-Programmen nichts
 *    bestätigen) wird die Adresse aktiv. Unbestätigte Anmeldungen verfallen nach 48 Std.
 *  - Abmelden mit einem Klick: Link in jeder Mail (Token = HMAC mit eigenem Server-Schlüssel, nicht erratbar) + Kopfzeilen
 *    List-Unsubscribe / List-Unsubscribe-Post (RFC 8058); angemeldet zusätzlich in „Mein Bereich“. Abmelden LÖSCHT die Adresse.
 *  - Ausgaben schreiben Konten mit dem Recht „newsletter.manage“: Betreff + Text in Markdown-lite (# Überschrift, **fett**,
 *    *kursiv*, [Text](https://…), - Liste), Vorschau, Testmail an sich selbst, Versand in Teilen über die Aufgabe „newsletter“
 *    (cron.php) mit Obergrenze je Lauf und je Stunde; jeder Schritt steht im Versand-Protokoll.
 *  - Datensparsam: gespeichert werden nur E-Mail-Adresse, ggf. Konto-ID, Status und Zeitpunkte (Anmeldung, Bestätigung) –
 *    keine IP-Adresse, kein Öffnungs- oder Klick-Tracking. Export/Löschen über das Datenschutz-Center (me.php).
 *  - Versand über PHP mail() wie die Status-Meldungen (inc/modules/status.php); Absender aus der Einstellung „news_from“, sonst
 *    noreply@<Adresse der Webseite>. Nie eine fest eingetragene Adresse. Tests ersetzen mail() über $GLOBALS['__news_mail'].
 */
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over

const NEWS_SCHEMA = '2';   // 2: Konto-Verknüpfung erst nach Bestätigung (link_uid/link_hash)
const NEWS_CONFIRM_TTL = 172800;   // 48 Std.
const NEWS_BATCH = 50;             // Standard: Mails je Aufgabenlauf
const NEWS_PER_HOUR = 300;         // Standard: Mails je Stunde

class NewsError extends RuntimeException {}

function news_db(): PDO { news_schema(); return site_db(); }

function news_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('news_schema', '0') === NEWS_SCHEMA && in_array('news_subs', db_tables($db), true)) return;
    // Migration 1
    $db->exec("CREATE TABLE IF NOT EXISTS news_subs (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, user_id INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending',
        salt TEXT NOT NULL DEFAULT '', confirm_hash TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, confirmed INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_news_subs_user ON news_subs (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS news_issues (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'draft',
        created_by INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, queued INTEGER NOT NULL DEFAULT 0, finished INTEGER NOT NULL DEFAULT 0,
        total INTEGER NOT NULL DEFAULT 0, sent INTEGER NOT NULL DEFAULT 0, failed INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE TABLE IF NOT EXISTS news_queue (issue_id INTEGER NOT NULL, sub_id INTEGER NOT NULL, tries INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (issue_id, sub_id))');
    // Migration 2 (Sicherheitsprüfung 2026-12-11): eine vorhandene Adresse wird erst nach neuer Bestätigung an ein Konto gehängt
    $have = db_columns($db, 'news_subs');
    foreach (['link_uid' => 'INTEGER NOT NULL DEFAULT 0', 'link_hash' => "TEXT NOT NULL DEFAULT ''", 'link_created' => 'INTEGER NOT NULL DEFAULT 0'] as $c => $def)
        if (!in_array($c, $have, true)) $db->exec("ALTER TABLE news_subs ADD COLUMN $c $def");
    $db->exec("CREATE TABLE IF NOT EXISTS news_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL DEFAULT 0, issue_id INTEGER NOT NULL DEFAULT 0, actor TEXT NOT NULL DEFAULT '',
        action TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '')");
    set_setting('news_schema', NEWS_SCHEMA);
}

// ---------- Einstellungen & Hilfen ----------
function news_cfg(): array {
    return ['guests' => setting('news_guests', '1') === '1', 'from' => trim(setting('news_from', '')), 'from_name' => trim(setting('news_from_name', '')) ?: 'GhostNode',
        'batch' => max(1, min(500, (int)setting('news_batch', (string)NEWS_BATCH))), 'per_hour' => max(1, min(5000, (int)setting('news_per_hour', (string)NEWS_PER_HOUR)))];
}
function news_cfg_save(array $in): void {
    $from = trim((string)($in['news_from'] ?? ''));
    if ($from !== '' && (!filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from))) throw new NewsError('Absender: bitte eine gültige E-Mail-Adresse (oder leer lassen).');
    set_setting('news_from', $from);
    set_setting('news_from_name', mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F"<>]/u', '', (string)($in['news_from_name'] ?? ''))), 0, 60));
    set_setting('news_guests', !empty($in['news_guests']) ? '1' : '0');
    set_setting('news_batch', (string)max(1, min(500, (int)($in['news_batch'] ?? NEWS_BATCH))));
    set_setting('news_per_hour', (string)max(1, min(5000, (int)($in['news_per_hour'] ?? NEWS_PER_HOUR))));
}
function news_site(): string { require_once APP_ROOT . '/inc/modules/me.php'; return me_site(); }
function news_from(): string {
    $c = news_cfg();
    if ($c['from'] !== '') return $c['from'];
    $host = preg_replace('/[^a-z0-9.\-]/', '', strtolower((string)(parse_url(news_site(), PHP_URL_HOST) ?: 'localhost')));
    return 'noreply@' . $host;
}
function news_email_ok(string $m): bool { return strlen($m) <= 190 && filter_var($m, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n\s,;<>"]/', $m); }
function news_norm(string $m): string { return strtolower(trim($m)); }
/** Abmelde-Token: HMAC über ID + Zufallswert der Anmeldung (Schlüssel data/keys, nie im Code) */
function news_unsub_token(array $s): string { return (int)$s['id'] . '.' . substr(hash_hmac('sha256', 'nl-unsub|' . (int)$s['id'] . '|' . $s['salt'], crypto_key('newsletter')), 0, 32); }
function news_unsub_url(array $s): string { return news_site() . '/newsletter.php?u=' . rawurlencode(news_unsub_token($s)); }
function news_log(int $issue, string $actor, string $action, string $detail = ''): void {
    news_db()->prepare('INSERT INTO news_log (ts, issue_id, actor, action, detail) VALUES (?, ?, ?, ?, ?)')->execute([time(), $issue, mb_substr($actor, 0, 60), mb_substr($action, 0, 80), mb_substr($detail, 0, 300)]);
}
function news_sub(int $id): ?array { $st = news_db()->prepare('SELECT * FROM news_subs WHERE id = ?'); $st->execute([$id]); return $st->fetch() ?: null; }
function news_sub_by_email(string $m): ?array { $st = news_db()->prepare('SELECT * FROM news_subs WHERE email = ?'); $st->execute([news_norm($m)]); return $st->fetch() ?: null; }
function news_sub_of_user(int $uid): ?array {
    if ($uid <= 0) return null;
    $st = news_db()->prepare('SELECT * FROM news_subs WHERE user_id = ? ORDER BY id DESC'); $st->execute([$uid]); return $st->fetch() ?: null;
}

/** Mail senden (text + HTML); Tests: $GLOBALS['__news_mail'] = fn($to, $subject, $body, $headers) => bool */
function news_mail(string $to, string $subject, string $text, string $html, array $extra = []): bool {
    if (!news_email_ok($to)) return false;
    $b = 'gn' . bin2hex(random_bytes(12));
    $subj = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $subject)) . '?=';
    $name = '=?UTF-8?B?' . base64_encode(news_cfg()['from_name']) . '?=';
    $hdr = ['From: ' . $name . ' <' . news_from() . '>', 'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="' . $b . '"', 'Auto-Submitted: auto-generated'];
    foreach ($extra as $k => $v) $hdr[] = $k . ': ' . str_replace(["\r", "\n"], '', (string)$v);
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
        . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
    $send = $GLOBALS['__news_mail'] ?? null;
    return is_callable($send) ? (bool)$send($to, $subj, $body, implode("\r\n", $hdr)) : @mail($to, $subj, $body, implode("\r\n", $hdr));
}

// ---------- Markdown-lite ----------
/** sichere Links: nur https (und mailto) */
function news_md_url(string $u): string { return preg_match('#^(https://[^\s<>"\']{3,400}|mailto:[^\s<>"\']{3,200})$#', $u) ? $u : ''; }
function news_md_inline(string $s): string {
    $h = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $h = (string)preg_replace_callback('/\[([^\]\n]{1,200})\]\(([^)\s]{1,400})\)/u', function ($m) {
        $u = news_md_url(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
        return $u === '' ? $m[1] : '<a href="' . htmlspecialchars($u, ENT_QUOTES, 'UTF-8') . '" style="color:#0b7285">' . $m[1] . '</a>';
    }, $h);
    $h = (string)preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $h);
    return (string)preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/u', '<em>$1</em>', $h);
}
/** Markdown-lite → HTML (nur eigene Tags, alles andere maskiert) */
function news_md_html(string $md): string {
    $out = []; $list = false; $para = [];
    $flush = function () use (&$out, &$para) { if ($para) { $out[] = '<p style="margin:0 0 14px;line-height:1.55">' . implode('<br>', array_map('news_md_inline', $para)) . '</p>'; $para = []; } };
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $md)) as $line) {
        $t = rtrim($line);
        if (preg_match('/^\s*[-*]\s+(.+)$/u', $t, $m)) { $flush(); if (!$list) { $out[] = '<ul style="margin:0 0 14px;padding-left:22px">'; $list = true; } $out[] = '<li>' . news_md_inline($m[1]) . '</li>'; continue; }
        if ($list) { $out[] = '</ul>'; $list = false; }
        if (trim($t) === '') { $flush(); continue; }
        if (preg_match('/^(#{1,3})\s+(.+)$/u', $t, $m)) { $flush(); $lv = strlen($m[1]) + 1; $out[] = '<h' . $lv . ' style="margin:18px 0 8px">' . news_md_inline($m[2]) . '</h' . $lv . '>'; continue; }
        if (preg_match('/^-{3,}$/', trim($t))) { $flush(); $out[] = '<hr style="border:0;border-top:1px solid #ccd">'; continue; }
        $para[] = $t;
    }
    if ($list) $out[] = '</ul>';
    $flush();
    return implode("\n", $out);
}
/** Markdown-lite → reiner Text ([Text](url) → „Text (url)“) */
function news_md_text(string $md): string {
    $t = (string)preg_replace_callback('/\[([^\]\n]{1,200})\]\(([^)\s]{1,400})\)/u', fn($m) => news_md_url($m[2]) !== '' ? $m[1] . ' (' . $m[2] . ')' : $m[1], str_replace(["\r\n", "\r"], "\n", $md));
    $t = (string)preg_replace('/\*\*(.+?)\*\*/u', '$1', $t);
    $t = (string)preg_replace('/^(#{1,3})\s+(.+)$/mu', '$2', $t);
    return (string)preg_replace('/^\s*[-*]\s+/mu', '• ', $t);
}
/** fertige Mail einer Ausgabe für einen Empfänger [text, html] */
function news_render(array $issue, string $unsubUrl): array {
    $site = news_site();
    $foot = "Du bekommst diese Mail, weil du den Creator-Newsletter von GhostNode bestätigt hast.\nAbmelden mit einem Klick: " . $unsubUrl . "\nArchiv: " . $site . '/newsletter.php';
    $text = trim((string)$issue['subject']) . "\n\n" . trim(news_md_text((string)$issue['body'])) . "\n\n-- \n" . $foot . "\n";
    $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head><body style="margin:0;background:#f4f6f8;color:#1a1f24;font-family:Arial,Helvetica,sans-serif;font-size:16px">'
        . '<div style="max-width:620px;margin:0 auto;padding:24px 18px"><div style="background:#ffffff;border-radius:10px;padding:24px 22px">'
        . '<h1 style="margin:0 0 16px;font-size:22px">' . htmlspecialchars((string)$issue['subject'], ENT_QUOTES, 'UTF-8') . '</h1>' . news_md_html((string)$issue['body']) . '</div>'
        . '<p style="font-size:13px;color:#4a5560;line-height:1.5;margin:16px 4px">Du bekommst diese Mail, weil du den Creator-Newsletter von GhostNode bestätigt hast.<br>'
        . '<a href="' . htmlspecialchars($unsubUrl, ENT_QUOTES, 'UTF-8') . '" style="color:#0b7285">Mit einem Klick abmelden</a> · <a href="' . htmlspecialchars($site . '/newsletter.php', ENT_QUOTES, 'UTF-8') . '" style="color:#0b7285">Archiv</a></p></div></body></html>';
    return [$text, $html];
}

/** höchstens $max Bestätigungs-Mails je Adresse und Tag (gegen Mail-Flut als Belästigung) */
function news_daily_over(string $email, int $max = 3): bool {
    $dir = DATA_DIR . '/newsletter';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $f = $dir . '/day_' . substr(hash('sha256', 'nld|' . $email), 0, 20) . '.json';
    $h = @fopen($f, 'c+');
    if (!$h) return false;
    flock($h, LOCK_EX);
    $d = json_decode((string)stream_get_contents($h), true) ?: [];
    $day = gmdate('Ymd');
    if (($d['d'] ?? '') !== $day) $d = ['d' => $day, 'n' => 0];
    $over = ++$d['n'] > $max;
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d)); flock($h, LOCK_UN); fclose($h);
    if (mt_rand(1, 200) === 1) foreach (glob($dir . '/day_*.json') ?: [] as $x) if (time() - (int)@filemtime($x) > 2 * 86400) @unlink($x);
    return $over;
}

// ---------- Anmelden / Bestätigen / Abmelden ----------
/**
 * Anmeldung anstoßen: legt (oder erneuert) eine unbestätigte Anmeldung an und schickt die Bestätigungs-Mail.
 * Antwort ist immer gleich (verrät nicht, ob eine Adresse schon eingetragen ist).
 */
function news_subscribe(string $email, int $uid = 0, ?int $now = null): string {
    $now = $now ?? time();
    $email = news_norm($email);
    $generic = 'Fast geschafft: Wir haben dir eine Mail mit einem Bestätigungslink geschickt. Erst nach dem Bestätigen bekommst du den Newsletter.';
    if (!news_email_ok($email)) throw new NewsError('Bitte eine gültige E-Mail-Adresse angeben.');
    if ($uid <= 0 && !news_cfg()['guests']) throw new NewsError('Der Newsletter ist gerade nur für angemeldete Konten offen.');
    if (nw_rate_over('nl|' . ($uid > 0 ? 'u' . $uid : client_ip()), 5) || nw_rate_over('nlm|' . hash('sha256', $email), 2)) throw new NewsError('Zu viele Versuche – bitte kurz warten.');
    $db = news_db();
    $s = news_sub_by_email($email);
    if ($s && $s['status'] === 'active') {
        // Konto verknüpfen nur nach neuer Bestätigung durch die Adresse selbst (sonst könnte jemand eine fremde, bestätigte Adresse übernehmen)
        if ($uid > 0 && (int)$s['user_id'] !== $uid && (int)$s['link_created'] <= $now - 600
            && !((int)$s['link_uid'] > 0 && (int)$s['link_uid'] !== $uid && (int)$s['link_created'] > $now - 48 * 3600)   // fremden offenen Verknüpfungswunsch nicht überschreiben
            && !news_daily_over($email)) {
            $tok = bin2hex(random_bytes(24));
            $db->prepare('UPDATE news_subs SET link_uid = ?, link_hash = ?, link_created = ? WHERE id = ?')->execute([$uid, hash('sha256', $tok), $now, $s['id']]);
            news_confirm_mail($email, $tok, $uid);
        }
        return $generic;
    }
    if ($s && (int)$s['created'] > $now - 600) return $generic;   // höchstens eine Bestätigungs-Mail je 10 Minuten
    // offene Anmeldung eines ANDEREN Kontos (oder Gast-Anmeldung, die ein Konto übernehmen will) nicht umbiegen, solange sie gilt (48 h)
    if ($s && $s['status'] !== 'active' && (int)$s['created'] > $now - 48 * 3600) {
        $owner = (int)$s['link_uid'] > 0 ? (int)$s['link_uid'] : (int)$s['user_id'];
        if ($owner > 0 && $owner !== max(0, $uid)) return $generic;
    }
    if (news_daily_over($email)) return $generic;   // höchstens 3 Bestätigungs-Mails je Adresse und Tag
    if ($uid > 0) { $old = news_sub_of_user($uid); if ($old && $old['email'] !== $email) $db->prepare('DELETE FROM news_subs WHERE id = ?')->execute([$old['id']]); }   // eine Adresse je Konto
    $tok = bin2hex(random_bytes(24));
    // offene Anmeldung einer fremden Adresse: user_id bleibt, das anfragende Konto wird erst mit der Bestätigung übernommen (link_uid)
    if ($s) $db->prepare("UPDATE news_subs SET status = 'pending', confirm_hash = ?, created = ?, link_uid = ? WHERE id = ?")->execute([hash('sha256', $tok), $now, $uid > 0 && $uid !== (int)$s['user_id'] ? $uid : 0, $s['id']]);
    else $db->prepare("INSERT INTO news_subs (email, user_id, status, salt, confirm_hash, created) VALUES (?, ?, 'pending', ?, ?, ?)")->execute([$email, max(0, $uid), bin2hex(random_bytes(16)), hash('sha256', $tok), $now]);
    news_confirm_mail($email, $tok, $uid > 0 && (!$s || $uid !== (int)$s['user_id']) ? $uid : 0);
    return $generic;
}
/** Bestätigungs-Mail (Anmeldung bzw. Verknüpfung mit einem Konto – dann nennt die Mail das Konto) */
function news_confirm_mail(string $email, string $tok, int $link_uid = 0): void {
    $url = news_site() . '/newsletter.php?c=' . rawurlencode($tok);
    $acct = '';
    if ($link_uid > 0 && ($u = user_load($link_uid))) $acct = 'Die Anmeldung wird mit dem GhostNode-Konto @' . $u['username'] . ' verknüpft. ';
    $text = "Hallo!\n\nBitte bestätige deine Anmeldung zum Creator-Newsletter von GhostNode:\n" . $url . "\n\n" . $acct . "Der Link gilt 48 Stunden. Warst du das nicht? Dann ignoriere diese Mail einfach – ohne Bestätigung wird nichts verschickt bzw. nichts verknüpft.\n";
    $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"></head><body style="font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#1a1f24;background:#ffffff"><p>Hallo!</p><p>Bitte bestätige deine Anmeldung zum Creator-Newsletter von GhostNode:</p>'
        . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;padding:10px 18px;background:#0b7285;color:#ffffff;text-decoration:none;border-radius:6px">Anmeldung bestätigen</a></p>'
        . ($acct !== '' ? '<p>' . htmlspecialchars($acct, ENT_QUOTES, 'UTF-8') . '</p>' : '')
        . '<p style="font-size:13px;color:#4a5560">Der Link gilt 48 Stunden. Warst du das nicht? Dann ignoriere diese Mail einfach – ohne Bestätigung wird nichts verschickt bzw. nichts verknüpft.</p></body></html>';
    if (!news_mail($email, 'Bitte bestätigen: Creator-Newsletter von GhostNode', $text, $html)) error_log('newsletter: Bestätigungs-Mail nicht versendet');
}
/** Bestätigungs-Token prüfen (ohne es einzulösen) – Anmeldung oder Konto-Verknüpfung */
function news_confirm_find(string $tok, ?int $now = null): ?array {
    $now = $now ?? time();
    if (!preg_match('/^[0-9a-f]{48}$/', $tok)) return null;
    $st = news_db()->prepare("SELECT * FROM news_subs WHERE confirm_hash = ? AND status = 'pending'"); $st->execute([hash('sha256', $tok)]);
    $s = $st->fetch();
    if ($s && (int)$s['created'] > $now - NEWS_CONFIRM_TTL) return $s;
    $st = news_db()->prepare("SELECT * FROM news_subs WHERE link_hash = ? AND link_uid > 0 AND status = 'active'"); $st->execute([hash('sha256', $tok)]);
    $s = $st->fetch();
    return $s && (int)$s['link_created'] > $now - NEWS_CONFIRM_TTL ? $s + ['_link' => true] : null;
}
function news_confirm(string $tok, ?int $now = null): bool {
    $s = news_confirm_find($tok, $now);
    if (!$s) return false;
    $db = news_db();
    $uid = (int)$s['link_uid'];
    if ($uid > 0) $db->prepare('DELETE FROM news_subs WHERE user_id = ? AND id <> ?')->execute([$uid, $s['id']]);   // eine Adresse je Konto
    if (!empty($s['_link'])) $db->prepare("UPDATE news_subs SET user_id = ?, link_uid = 0, link_hash = '', link_created = 0 WHERE id = ?")->execute([$uid, $s['id']]);
    else $db->prepare("UPDATE news_subs SET status = 'active', confirm_hash = '', confirmed = ?, user_id = CASE WHEN link_uid > 0 THEN link_uid ELSE user_id END, link_uid = 0 WHERE id = ?")->execute([$now ?? time(), $s['id']]);
    return true;
}
/** Abmelden per Token (ein Klick) – löscht die Adresse */
function news_unsubscribe_token(string $tok): bool {
    if (!preg_match('/^(\d{1,10})\.([0-9a-f]{32})$/', $tok, $m)) return false;
    $s = news_sub((int)$m[1]);
    if (!$s || !hash_equals(news_unsub_token($s), $tok)) return false;
    news_db()->prepare('DELETE FROM news_subs WHERE id = ?')->execute([$s['id']]);
    news_db()->prepare('DELETE FROM news_queue WHERE sub_id = ?')->execute([$s['id']]);
    return true;
}
function news_unsubscribe_user(int $uid): bool {
    $s = news_sub_of_user($uid);
    if (!$s) return false;
    news_db()->prepare('DELETE FROM news_subs WHERE user_id = ?')->execute([$uid]);
    news_db()->prepare('DELETE FROM news_queue WHERE sub_id = ?')->execute([$s['id']]);
    return true;
}
function news_counts(): array {
    $r = news_db()->query('SELECT status, COUNT(*) AS n FROM news_subs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['active' => (int)($r['active'] ?? 0), 'pending' => (int)($r['pending'] ?? 0)];
}

// ---------- Ausgaben ----------
function news_issue(int $id): ?array { $st = news_db()->prepare('SELECT * FROM news_issues WHERE id = ?'); $st->execute([$id]); return $st->fetch() ?: null; }
function news_issues(int $limit = 50): array { return news_db()->query('SELECT * FROM news_issues ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)))->fetchAll(); }
function news_issue_save(array $in, array $actor): int {
    $subject = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)($in['subject'] ?? '')));
    $subject = mb_substr($subject, 0, 150);
    $body = mb_substr(str_replace(["\r\n", "\r"], "\n", (string)($in['body'] ?? '')), 0, 20000);
    if (mb_strlen($subject) < 3) throw new NewsError('Betreff: mindestens 3 Zeichen.');
    if (mb_strlen(trim($body)) < 10) throw new NewsError('Text: mindestens 10 Zeichen.');
    $id = (int)($in['id'] ?? 0); $db = news_db();
    if ($id > 0) {
        $i = news_issue($id);
        if (!$i) throw new NewsError('Ausgabe nicht gefunden.');
        if ($i['status'] !== 'draft') throw new NewsError('Diese Ausgabe ist schon im Versand und kann nicht mehr geändert werden.');
        $db->prepare('UPDATE news_issues SET subject = ?, body = ?, updated = ? WHERE id = ?')->execute([$subject, $body, time(), $id]);
    } else {
        $db->prepare("INSERT INTO news_issues (subject, body, status, created_by, created, updated) VALUES (?, ?, 'draft', ?, ?, ?)")->execute([$subject, $body, (int)($actor['id'] ?? 0), time(), time()]);
        $id = (int)$db->lastInsertId();
        news_log($id, (string)($actor['username'] ?? ''), 'Entwurf angelegt', $subject);
    }
    return $id;
}
function news_issue_delete(int $id, array $actor): void {
    $i = news_issue($id);
    if (!$i || $i['status'] !== 'draft') throw new NewsError('Nur Entwürfe können gelöscht werden.');
    news_db()->prepare('DELETE FROM news_issues WHERE id = ?')->execute([$id]);
    news_log($id, (string)($actor['username'] ?? ''), 'Entwurf gelöscht', (string)$i['subject']);
}
/** Testmail an die eigene Konto-Adresse (ohne Warteschlange) */
function news_issue_test(int $id, array $actor): string {
    $i = news_issue($id);
    if (!$i) throw new NewsError('Ausgabe nicht gefunden.');
    $to = trim((string)($actor['email'] ?? ''));
    if (!news_email_ok($to)) throw new NewsError('Für eine Testmail braucht dein Konto eine E-Mail-Adresse (Admin → Benutzer).');
    if (nw_rate_over('nlt|' . (int)($actor['id'] ?? 0), 3)) throw new NewsError('Zu viele Testmails – kurz warten.');
    [$text, $html] = news_render($i, news_site() . '/newsletter.php');
    $ok = news_mail($to, '[Test] ' . $i['subject'], $text, $html);
    news_log($id, (string)($actor['username'] ?? ''), $ok ? 'Testmail gesendet' : 'Testmail fehlgeschlagen');
    if (!$ok) throw new NewsError('Testmail konnte nicht gesendet werden (mail() auf dem Server prüfen).');
    return 'Testmail an deine Konto-Adresse gesendet.';
}
/** Versand starten: alle bestätigten Adressen in die Warteschlange (die Aufgabe „newsletter“ schickt in Teilen) */
function news_issue_queue(int $id, array $actor): int {
    $i = news_issue($id);
    if (!$i) throw new NewsError('Ausgabe nicht gefunden.');
    if ($i['status'] !== 'draft') throw new NewsError('Diese Ausgabe ist schon im Versand.');
    $db = news_db();
    $db->beginTransaction();
    try {
        $db->prepare("INSERT OR IGNORE INTO news_queue (issue_id, sub_id, tries) SELECT ?, id, 0 FROM news_subs WHERE status = 'active'")->execute([$id]);
        $n = $db->prepare('SELECT COUNT(*) FROM news_queue WHERE issue_id = ?'); $n->execute([$id]); $total = (int)$n->fetchColumn();
        $db->prepare("UPDATE news_issues SET status = 'sending', queued = ?, total = ? WHERE id = ? AND status = 'draft'")->execute([time(), $total, $id]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    news_log($id, (string)($actor['username'] ?? ''), 'Versand gestartet', $total . ' Empfänger');
    audit('Newsletter: Versand gestartet', '#' . $id . ' „' . mb_substr((string)$i['subject'], 0, 80) . '“ · ' . $total . ' Empfänger', 'info', $actor);
    return $total;
}
/** Versand anhalten (Rest bleibt in der Warteschlange) bzw. fortsetzen */
function news_issue_pause(int $id, bool $pause, array $actor): void {
    $i = news_issue($id);
    if (!$i || !in_array($i['status'], ['sending', 'paused'], true)) throw new NewsError('Diese Ausgabe ist nicht im Versand.');
    news_db()->prepare('UPDATE news_issues SET status = ? WHERE id = ?')->execute([$pause ? 'paused' : 'sending', $id]);
    news_log($id, (string)($actor['username'] ?? ''), $pause ? 'Versand angehalten' : 'Versand fortgesetzt');
}

/** Aufgabe „newsletter“: einen Teil verschicken (Obergrenze je Lauf und je Stunde), unbestätigte Anmeldungen aufräumen */
function news_task(?int $now = null): string {
    $now = $now ?? time();
    $db = news_db(); $c = news_cfg();
    $st = $db->prepare("DELETE FROM news_subs WHERE status = 'pending' AND created < ?"); $st->execute([$now - NEWS_CONFIRM_TTL]);
    $gone = $st->rowCount();
    $hour = (int)floor($now / 3600);
    $used = setting('news_hour', '') === (string)$hour ? (int)setting('news_hour_n', '0') : 0;
    $budget = min($c['batch'], max(0, $c['per_hour'] - $used));
    $sent = 0; $failed = 0;
    foreach ($db->query("SELECT * FROM news_issues WHERE status = 'sending' ORDER BY id")->fetchAll() as $i) {
        if ($budget <= 0) break;
        $q = $db->prepare('SELECT q.sub_id, q.tries, s.* FROM news_queue q LEFT JOIN news_subs s ON s.id = q.sub_id WHERE q.issue_id = ? ORDER BY q.sub_id LIMIT ' . (int)$budget);
        $q->execute([$i['id']]);
        foreach ($q->fetchAll() as $r) {
            $budget--;
            if (empty($r['email']) || $r['status'] !== 'active') { $db->prepare('DELETE FROM news_queue WHERE issue_id = ? AND sub_id = ?')->execute([$i['id'], $r['sub_id']]); continue; }   // inzwischen abgemeldet
            $unsub = news_unsub_url($r);
            [$text, $html] = news_render($i, $unsub);
            $ok = news_mail((string)$r['email'], (string)$i['subject'], $text, $html, ['List-Unsubscribe' => '<' . $unsub . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'Precedence' => 'bulk']);
            if ($ok || (int)$r['tries'] >= 2) {
                $db->prepare('DELETE FROM news_queue WHERE issue_id = ? AND sub_id = ?')->execute([$i['id'], $r['sub_id']]);
                $db->prepare('UPDATE news_issues SET ' . ($ok ? 'sent = sent + 1' : 'failed = failed + 1') . ' WHERE id = ?')->execute([$i['id']]);
                $ok ? $sent++ : $failed++;
            } else $db->prepare('UPDATE news_queue SET tries = tries + 1 WHERE issue_id = ? AND sub_id = ?')->execute([$i['id'], $r['sub_id']]);
        }
        $left = $db->prepare('SELECT COUNT(*) FROM news_queue WHERE issue_id = ?'); $left->execute([$i['id']]);
        if ((int)$left->fetchColumn() === 0) {
            $db->prepare("UPDATE news_issues SET status = 'sent', finished = ? WHERE id = ?")->execute([$now, $i['id']]);
            $f = news_issue((int)$i['id']);
            news_log((int)$i['id'], 'Aufgabe', 'Versand fertig', (int)$f['sent'] . ' gesendet, ' . (int)$f['failed'] . ' fehlgeschlagen');
        }
    }
    if ($sent || $failed) {
        set_setting('news_hour', (string)$hour); set_setting('news_hour_n', (string)($used + $sent + $failed));
        news_log(0, 'Aufgabe', 'Teilversand', $sent . ' gesendet, ' . $failed . ' fehlgeschlagen');
    }
    return $sent . ' gesendet' . ($failed ? ', ' . $failed . ' fehlgeschlagen' : '') . ($gone ? ' · ' . $gone . ' unbestätigte Anmeldungen gelöscht' : '');
}
function news_log_list(int $limit = 100): array { return news_db()->query('SELECT * FROM news_log ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(); }
/** öffentliches Archiv: fertig versendete Ausgaben */
function news_archive(int $limit = 30): array { return news_db()->query("SELECT id, subject, body, finished FROM news_issues WHERE status = 'sent' ORDER BY finished DESC LIMIT " . max(1, min(100, $limit)))->fetchAll(); }

// ---------- Datenschutz ----------
function news_export(int $uid): array {
    $s = news_sub_of_user($uid);
    return $s ? ['email' => $s['email'], 'status' => $s['status'], 'subscribed' => (int)$s['created'], 'confirmed' => (int)$s['confirmed']] : [];
}
function news_delete_user(int $uid): void { news_unsubscribe_user($uid); }
