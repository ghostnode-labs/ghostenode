<?php
declare(strict_types=1);
/**
 * 📬 Internes Postfach (9.6): Jedes Konto hat die feste Adresse u<ID>@post.<domain>. Dienste auf demselben Server
 * (Gameserver-Panel, Mastodon, später weitere) schicken ihre Mails über das lokale Postfix; Postfix übergibt Mails
 * an post.<domain> per Pipe an tools/inbox-deliver.php → inbox_deliver(). Die Webseite zeigt sie unter postfach.php.
 *
 *   • Adresse    ID-basiert (bleibt bei Namensänderung gleich); Domain aus der Einstellung „inbox_domain“ (setzt das Root-Script),
 *                sonst post.<Host der Webseite>.
 *   • Speicher   Tabelle inbox_mail (Site-Datenbank, Migration 4 in inc/core/site.php) – Text immer, HTML nur nach strenger
 *                Bereinigung (eigene Allowlist, keine Skripte/Styles/fremden Bilder). Anhänge werden nie gespeichert.
 *   • Grenzen    5 MB je Mail, 500 Mails / 50 MB je Konto (älteste fallen weg), 90 Tage Aufbewahrung (Aufgabe „postfach“).
 *   • Zustellung unabhängig davon, wie die Mail ankam (lokal oder später über einen öffentlichen MX) – nur Rohtext + Empfänger.
 * Eigener MIME-Parser (RFC 2045–2047, 2231 nur für Dateinamen-Erkennung); Vorbild für Ablauf und Randfälle waren die RFCs selbst,
 * kein fremder Code.
 */
require_once APP_ROOT . '/inc/core/common.php';

const INBOX_MAX_BYTES = 5 * 1024 * 1024;
const INBOX_CAP_COUNT = 500;
const INBOX_CAP_BYTES = 50 * 1024 * 1024;
const INBOX_RETENTION_DAYS = 90;
const INBOX_PURGE_DELETED_SEC = 86400;   // gelöschte Mails (Inhalt schon leer) nach einem Tag ganz entfernen
const INBOX_MAX_PARTS = 100;
const INBOX_MAX_DEPTH = 10;
// Rückgabewerte für Postfix (sysexits.h)
const INBOX_EX_OK = 0;
const INBOX_EX_DATAERR = 65;
const INBOX_EX_NOUSER = 67;
const INBOX_EX_TEMPFAIL = 75;

class InboxError extends RuntimeException {}

// ------------------------------------------------------------------ Adresse
/** Domain für interne Zustellung (z. B. post.ghostnode-labs.dev) */
function inbox_domain(): string {
    $ok = fn(string $d) => (bool)preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d);
    $d = strtolower(trim(setting('inbox_domain', '')));
    if ($ok($d)) return $d;
    $host = strtolower((string)parse_url(setting('site_url', ''), PHP_URL_HOST));
    if ($host === '') $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/^www\./', '', $host);
    return $ok('post.' . $host) ? 'post.' . $host : 'post.ghostnode.invalid';
}
function inbox_address(int $uid): string { return 'u' . $uid . '@' . inbox_domain(); }

/** Empfänger „u<ID>[+zusatz]@post.<domain>“ → Konto-ID oder 0 */
function inbox_recipient_uid(string $rcpt): int {
    $rcpt = strtolower(trim($rcpt, " \t\r\n<>"));
    if (!preg_match('/^u([1-9]\d{0,9})(?:\+[a-z0-9._=-]{0,64})?(?:@([a-z0-9.-]+))?$/', $rcpt, $m)) return 0;
    if (isset($m[2]) && $m[2] !== '' && $m[2] !== inbox_domain()) return 0;
    return (int)$m[1];
}

// ------------------------------------------------------------------ MIME
/** Kopf und Inhalt trennen, Kopfzeilen entfalten → [[name => [werte…]], body] */
function inbox_split(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);
    $pos = strpos($raw, "\n\n");
    if (strncmp($raw, "\n", 1) === 0) { $head = ''; $body = substr($raw, 1); }
    elseif ($pos === false) { $head = $raw; $body = ''; }
    else { $head = substr($raw, 0, $pos); $body = substr($raw, $pos + 2); }
    $h = [];
    $head = preg_replace("/\n[ \t]+/", ' ', $head);   // RFC 5322: Faltung
    foreach (explode("\n", $head) as $line) {
        if (!preg_match('/^([!-9;-~]+):[ \t]*(.*)$/', $line, $m)) continue;
        $h[strtolower($m[1])][] = rtrim($m[2]);
    }
    return [$h, $body];
}
function inbox_h(array $h, string $name): string { return (string)($h[$name][0] ?? ''); }

/** „text/plain; charset="utf-8"; format=flowed“ → ['text/plain', ['charset' => 'utf-8', …]] */
function inbox_params(string $v): array {
    $parts = [];
    $cur = ''; $q = false;
    for ($i = 0, $n = strlen($v); $i < $n; $i++) {
        $c = $v[$i];
        if ($c === '"' && ($i === 0 || $v[$i - 1] !== '\\')) $q = !$q;
        if ($c === ';' && !$q) { $parts[] = $cur; $cur = ''; continue; }
        $cur .= $c;
    }
    $parts[] = $cur;
    $type = strtolower(trim((string)array_shift($parts)));
    $p = [];
    foreach ($parts as $x) {
        if (!preg_match('/^\s*([A-Za-z0-9_.*-]+)\s*=\s*(.*?)\s*$/s', $x, $m)) continue;
        $val = $m[2];
        if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') $val = stripcslashes(substr($val, 1, -1));
        $k = strtolower($m[1]);
        if (substr($k, -1) === '*') {   // RFC 2231: charset'lang'%XX
            $k = rtrim(preg_replace('/\*\d+\*?$/', '', $k), '*');
            if (preg_match("/^([^']*)'[^']*'(.*)$/", $val, $e)) $val = inbox_utf8(rawurldecode($e[2]), $e[1]);
            $p[$k] = ($p[$k] ?? '') . $val;
        } else $p[$k] = $val;
    }
    return [$type, $p];
}

/** beliebigen Zeichensatz nach UTF-8 (unbekannt/kaputt → Windows-1252 als Annahme, ungültige Bytes entfernt) */
function inbox_utf8(string $s, string $charset): string {
    $cs = strtolower(trim($charset, " \t\"'"));
    if ($cs === '' || $cs === 'us-ascii' || $cs === 'ascii') $cs = 'utf-8';
    if ($cs === 'utf8') $cs = 'utf-8';
    if ($cs === 'utf-8') return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    if ($cs === 'iso-8859-1' || $cs === 'latin1') $cs = 'windows-1252';   // in der Praxis fast immer gemeint (WHATWG)
    static $mb = null;
    if ($mb === null) { $mb = []; foreach (mb_list_encodings() as $e) { $mb[strtolower($e)] = $e; foreach (mb_encoding_aliases($e) as $a) $mb[strtolower($a)] = $e; } }
    $out = null;
    if (isset($mb[$cs])) { try { $out = mb_convert_encoding($s, 'UTF-8', $mb[$cs]); } catch (Throwable $e) { $out = null; } }
    if ($out === null && function_exists('iconv') && preg_match('/^[a-z0-9_.:-]{1,40}$/', $cs)) { $r = @iconv($cs, 'UTF-8//IGNORE', $s); if ($r !== false) $out = $r; }
    if ($out === null) $out = mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    return mb_scrub($out, 'UTF-8');
}

/** RFC 2047: „=?utf-8?Q?Gr=C3=BC=C3=9Fe?= =?utf-8?B?…?=“ → UTF-8 (Leerraum zwischen zwei kodierten Wörtern fällt weg) */
function inbox_hdr_decode(string $v): string {
    $v = preg_replace('/(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?[^?\s]+\?[BbQq]\?)/', '$1', $v);
    $out = preg_replace_callback('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', function ($m) {
        $cs = preg_replace('/\*.*$/', '', $m[1]);   // RFC 2231: Sprache abtrennen
        $d = strtoupper($m[2]) === 'B' ? (string)base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
        return inbox_utf8($d, $cs);
    }, $v);
    $out = (string)$out;
    if (!mb_check_encoding($out, 'UTF-8')) $out = mb_convert_encoding($out, 'UTF-8', 'Windows-1252');   // rohes 8-Bit im Kopf
    return trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]+/', ' ', $out));
}

/** „Name <a@b>“, „a@b (Name)“, „a@b“ → [adresse, name] */
function inbox_addr(string $v): array {
    $v = inbox_hdr_decode($v);
    $addr = ''; $name = '';
    if (preg_match('/^(.*)<([^<>\s]+@[^<>\s]+)>/', $v, $m)) { $addr = $m[2]; $name = trim($m[1], " \t\"'"); }
    elseif (preg_match('/([^\s<>()"]+@[^\s<>()"]+)\s*(?:\((.*)\))?/', $v, $m)) { $addr = $m[1]; $name = trim((string)($m[2] ?? '')); }
    $addr = strtolower(mb_substr($addr, 0, 250));
    if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) $addr = '';
    return [$addr, mb_substr(str_replace(['\\"', '\\\\'], ['"', '\\'], $name), 0, 120)];
}

function inbox_decode_body(string $body, string $cte): string {
    $cte = strtolower(trim($cte));
    if ($cte === 'base64') return (string)base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
    if ($cte === 'quoted-printable') return quoted_printable_decode(preg_replace("/=[ \t]*\n/", "=\n", $body));
    return $body;
}

/**
 * Rohe Mail → ['from_addr', 'from_name', 'subject', 'message_id', 'text', 'html' (roh, unbereinigt), 'attachments']
 * multipart/alternative: text/plain und text/html werden gemerkt; multipart/mixed/related: Textteile gesammelt, Rest = Anhang.
 */
function inbox_parse(string $raw): array {
    [$h, $body] = inbox_split($raw);
    [$fa, $fn] = inbox_addr(inbox_h($h, 'from'));
    $out = ['from_addr' => $fa, 'from_name' => $fn, 'subject' => mb_substr(inbox_hdr_decode(inbox_h($h, 'subject')), 0, 300),
        'message_id' => mb_substr(trim(inbox_h($h, 'message-id'), " <>\t"), 0, 250), 'text' => '', 'html' => '', 'attachments' => 0];
    $st = ['text' => [], 'html' => [], 'att' => 0, 'parts' => 0];
    inbox_walk($h, $body, $st, 0);
    $out['text'] = implode("\n\n", $st['text']);
    $out['html'] = implode("\n<hr>\n", $st['html']);
    $out['attachments'] = $st['att'];
    return $out;
}
function inbox_walk(array $h, string $body, array &$st, int $depth): void {
    if (++$st['parts'] > INBOX_MAX_PARTS || $depth > INBOX_MAX_DEPTH) { $st['att']++; return; }
    [$type, $p] = inbox_params(inbox_h($h, 'content-type') ?: 'text/plain; charset=us-ascii');
    [$disp, $dp] = inbox_params(inbox_h($h, 'content-disposition'));
    if (strpos($type, 'multipart/') === 0 && ($p['boundary'] ?? '') !== '') {
        $kids = inbox_multipart($body, (string)$p['boundary']);
        if ($type === 'multipart/alternative') {
            // nur die beste Fassung je Art: letzte text/plain bzw. text/html (RFC 2046: aufsteigend „besser“)
            $alt = ['text' => [], 'html' => [], 'att' => 0, 'parts' => $st['parts']];
            foreach ($kids as $k) { [$kh, $kb] = inbox_split($k); $one = ['text' => [], 'html' => [], 'att' => 0, 'parts' => $alt['parts']]; inbox_walk($kh, $kb, $one, $depth + 1);
                $alt['parts'] = $one['parts']; if ($one['text']) $alt['text'] = $one['text']; if ($one['html']) $alt['html'] = $one['html']; $alt['att'] += $one['att']; }
            $st['parts'] = $alt['parts']; array_push($st['text'], ...$alt['text']); array_push($st['html'], ...$alt['html']); $st['att'] += $alt['att'];
            return;
        }
        foreach ($kids as $k) { [$kh, $kb] = inbox_split($k); inbox_walk($kh, $kb, $st, $depth + 1); }
        return;
    }
    $isAtt = $disp === 'attachment' || isset($dp['filename']) || isset($p['name']);
    if (!$isAtt && ($type === 'text/plain' || $type === 'text/html' || $type === '')) {
        $txt = inbox_utf8(inbox_decode_body($body, inbox_h($h, 'content-transfer-encoding')), (string)($p['charset'] ?? 'us-ascii'));
        if ($type === 'text/html') $st['html'][] = $txt; else $st['text'][] = rtrim($txt);
        return;
    }
    $st['att']++;
}
/** Teile eines multipart-Inhalts (ohne Vorspann/Nachspann) */
function inbox_multipart(string $body, string $boundary): array {
    $b = '--' . $boundary;
    $parts = []; $cur = null;
    foreach (explode("\n", str_replace("\r\n", "\n", $body)) as $l) {
        $t = rtrim($l, " \t\r");
        if ($t === $b . '--') { if ($cur !== null) $parts[] = implode("\n", $cur); $cur = null; break; }   // Schluss-Trenner
        if ($t === $b) { if ($cur !== null) $parts[] = implode("\n", $cur); $cur = []; if (count($parts) >= INBOX_MAX_PARTS) { $cur = null; break; } continue; }
        if ($cur !== null) $cur[] = $l;   // Vorspann (vor dem ersten Trenner) fällt weg
    }
    if ($cur !== null) $parts[] = implode("\n", $cur);   // ohne Schluss-Trenner: Rest gehört zum letzten Teil
    return $parts;
}

// ------------------------------------------------------------------ HTML bereinigen
const INBOX_HTML_TAGS = ['p', 'br', 'div', 'span', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'ins', 'small', 'sub', 'sup', 'blockquote', 'pre', 'code',
    'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'a', 'center', 'font', 'abbr', 'q', 'cite', 'mark'];
/** samt Inhalt entfernen */
const INBOX_HTML_DROP = ['script', 'style', 'head', 'title', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'textarea', 'select', 'option',
    'svg', 'math', 'link', 'meta', 'base', 'noscript', 'template', 'audio', 'video', 'source', 'track', 'canvas', 'map', 'xml', 'portal', 'dialog'];
const INBOX_HTML_VOID = ['br', 'hr'];

/** Strenge Allowlist: eigene Ausgabe aus dem DOM (nichts geht ungeprüft durch). Leerer Text = HTML nicht zeigen. */
function inbox_html_sanitize(string $html): string {
    if (trim($html) === '' || !class_exists('DOMDocument')) return '';
    if (strlen($html) > 2 * 1024 * 1024) $html = substr($html, 0, 2 * 1024 * 1024);
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $doc->loadHTML('<?xml encoding="UTF-8"?><!doctype html><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    if (!$ok) return '';
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) return '';
    $budget = 20000;   // Knoten-Obergrenze
    return trim(inbox_html_node($body, $budget, 0));
}
function inbox_html_node(DOMNode $n, int &$budget, int $depth): string {
    $out = '';
    foreach ($n->childNodes as $c) {
        if (--$budget < 0) break;
        if ($c instanceof DOMText) { $out .= htmlspecialchars($c->nodeValue ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'); continue; }
        if (!$c instanceof DOMElement) continue;   // Kommentare, CDATA, Verarbeitungsanweisungen fallen weg
        $tag = strtolower($c->tagName);
        if (in_array($tag, INBOX_HTML_DROP, true)) continue;
        if ($tag === 'img') {   // fremde Bilder nie laden (Tracking-Pixel) → Platzhalter
            $alt = trim((string)$c->getAttribute('alt'));
            $out .= '<span class="pf-img">[Bild entfernt' . ($alt !== '' ? ': ' . htmlspecialchars(mb_substr($alt, 0, 80), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '') . ']</span>';
            continue;
        }
        $inner = $depth < 60 ? inbox_html_node($c, $budget, $depth + 1) : '';
        if (!in_array($tag, INBOX_HTML_TAGS, true)) { $out .= $inner; continue; }   // unbekannt: nur den Inhalt behalten
        if ($tag === 'center' || $tag === 'font') { $out .= '<span>' . $inner . '</span>'; continue; }
        $attr = '';
        if ($tag === 'a') {
            $href = trim(preg_replace('/[\x00-\x20\x7f]+/', '', (string)$c->getAttribute('href')));
            if (preg_match('~^(https?://|mailto:)~i', $href) && strlen($href) <= 2000) $attr = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '" target="_blank" rel="noopener noreferrer nofollow"';
            else { $out .= $inner; continue; }   // javascript:, data:, relative Links → nur Text
        }
        if (($tag === 'td' || $tag === 'th')) foreach (['colspan', 'rowspan'] as $a) { $v = (int)$c->getAttribute($a); if ($v > 1 && $v <= 50) $attr .= ' ' . $a . '="' . $v . '"'; }
        if (in_array($tag, ['abbr', 'a'], true) && ($t = trim((string)$c->getAttribute('title'))) !== '') $attr .= ' title="' . htmlspecialchars(mb_substr($t, 0, 200), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
        $out .= in_array($tag, INBOX_HTML_VOID, true) ? '<' . $tag . '>' : '<' . $tag . $attr . '>' . $inner . '</' . $tag . '>';
    }
    return $out;
}
/** Text aus HTML (für Mails ohne Textteil) */
function inbox_html_text(string $html): string {
    if (!class_exists('DOMDocument')) return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $h = preg_replace('~<(br|/p|/div|/tr|/h[1-6]|/li|hr)\b[^>]*>~i', "$0\n", $html);
    $doc = new DOMDocument(); $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $h . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    foreach (['script', 'style', 'head', 'title'] as $t) foreach (iterator_to_array($doc->getElementsByTagName($t)) as $x) $x->parentNode->removeChild($x);
    $t = (string)($doc->getElementsByTagName('body')->item(0)->textContent ?? '');
    return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace("/[ \t]+\n/", "\n", $t)));
}

// ------------------------------------------------------------------ Zustellen (Postfix-Pipe → tools/inbox-deliver.php)
/**
 * Rohe Mail für einen Empfänger speichern → sysexits-Code: 0 ok, 67 unbekanntes Konto, 65 zu groß/kaputt, 75 später nochmal.
 * Unabhängig davon, wie die Mail ankam (heute nur lokale Dienste, später ggf. ein öffentlicher MX mit eigenem Filter davor).
 */
function inbox_deliver(string $raw, string $rcpt, ?int $now = null): int {
    $now = $now ?? time();
    $uid = inbox_recipient_uid($rcpt);
    if ($uid <= 0) return INBOX_EX_NOUSER;
    if (strlen($raw) > INBOX_MAX_BYTES) return INBOX_EX_DATAERR;
    try {
        $db = site_db();
        $st = $db->prepare('SELECT id, active FROM users WHERE id = ?'); $st->execute([$uid]);
        $u = $st->fetch(); $st->closeCursor();
        if (!$u || (int)$u['active'] !== 1) return INBOX_EX_NOUSER;
    } catch (Throwable $e) { error_log('inbox: ' . $e->getMessage()); return INBOX_EX_TEMPFAIL; }
    $m = inbox_parse($raw);
    $html = inbox_html_sanitize($m['html']);
    $text = $m['text'] !== '' ? $m['text'] : ($m['html'] !== '' ? inbox_html_text($m['html']) : '');
    $text = mb_substr(str_replace("\r", '', $text), 0, 1000000);
    if ($m['attachments'] > 0) $text = rtrim($text) . "\n\n[" . $m['attachments'] . ' Anhang/Anhänge entfernt – das Postfach speichert keine Anhänge]';
    try {
        if ($m['message_id'] !== '') {   // dieselbe Mail nicht doppelt (z. B. nach einer Wiederholung durch Postfix)
            $st = $db->prepare('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND message_id = ? AND received >= ?');
            $st->execute([$uid, $m['message_id'], $now - 7 * 86400]);
            $dup = (int)$st->fetchColumn(); $st->closeCursor();
            if ($dup > 0) return INBOX_EX_OK;
        }
        $db->prepare('INSERT INTO inbox_mail (user_id, from_addr, from_name, subject, body_text, body_html_sanitized, received, size, message_id, attachments) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$uid, $m['from_addr'], $m['from_name'], $m['subject'], $text, $html, $now, strlen($raw), $m['message_id'], $m['attachments']]);
        inbox_enforce_cap($uid);
    } catch (Throwable $e) { error_log('inbox: ' . $e->getMessage()); return INBOX_EX_TEMPFAIL; }
    inbox_push($uid, $m, $now);
    return INBOX_EX_OK;
}
/** höchstens INBOX_CAP_COUNT Mails bzw. INBOX_CAP_BYTES je Konto – die ältesten fallen weg */
function inbox_enforce_cap(int $uid): int {
    $db = site_db();
    $st = $db->prepare('SELECT id, size FROM inbox_mail WHERE user_id = ? ORDER BY received DESC, id DESC'); $st->execute([$uid]);
    $n = 0; $bytes = 0; $drop = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $n++; $bytes += (int)$r['size']; if ($n > INBOX_CAP_COUNT || $bytes > INBOX_CAP_BYTES) $drop[] = (int)$r['id']; }
    foreach (array_chunk($drop, 200) as $ch) $db->prepare('DELETE FROM inbox_mail WHERE user_id = ? AND id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')')->execute(array_merge([$uid], $ch));
    return count($drop);
}
/** Web-Push an die Geräte des Kontos (falls welche angemeldet sind), höchstens alle 5 Minuten – Inhalt bleibt im Postfach */
function inbox_push(int $uid, array $m, int $now): void {
    try {
        if ((int)setting('inbox_push_' . $uid, '0') > $now - 300) return;
        require_once APP_ROOT . '/inc/core/webpush.php';
        if (!webpush_list($uid)) return;
        set_setting('inbox_push_' . $uid, (string)$now);
        webpush_send_user($uid, ['title' => '📬 Neue Nachricht im Postfach', 'body' => mb_substr(($m['from_name'] !== '' ? $m['from_name'] : ($m['from_addr'] ?: 'Dienst')) . ': ' . $m['subject'], 0, 120), 'tag' => 'postfach', 'url' => 'postfach.php']);
    } catch (Throwable $e) { /* Push ist optional */ }
}

// ------------------------------------------------------------------ Lesen (immer nur die eigenen Mails)
function inbox_list(int $uid, int $limit = 50, int $offset = 0): array {
    $st = site_db()->prepare('SELECT id, from_addr, from_name, subject, received, read_at, size, attachments FROM inbox_mail WHERE user_id = ? AND deleted_at IS NULL ORDER BY received DESC, id DESC LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset));
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function inbox_get(int $uid, int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM inbox_mail WHERE id = ? AND user_id = ? AND deleted_at IS NULL');
    $st->execute([$id, $uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
function inbox_counts(int $uid): array {
    $st = site_db()->prepare('SELECT COUNT(*) AS n, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) AS unread, SUM(size) AS bytes, MAX(received) AS last FROM inbox_mail WHERE user_id = ? AND deleted_at IS NULL');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: []; $st->closeCursor();
    return ['n' => (int)($r['n'] ?? 0), 'unread' => (int)($r['unread'] ?? 0), 'bytes' => (int)($r['bytes'] ?? 0), 'last' => (int)($r['last'] ?? 0)];
}
/** Zahl ungelesener Mails – für Menü und Dashboard; nie ein Fehler nach außen */
function inbox_unread(int $uid): int {
    if ($uid <= 0) return 0;
    try { return inbox_counts($uid)['unread']; } catch (Throwable $e) { return 0; }
}
function inbox_mark(int $uid, int $id, bool $read = true, ?int $now = null): bool {
    $st = site_db()->prepare('UPDATE inbox_mail SET read_at = ? WHERE id = ? AND user_id = ? AND deleted_at IS NULL');
    $st->execute([$read ? ($now ?? time()) : null, $id, $uid]);
    return $st->rowCount() > 0;
}
function inbox_mark_all(int $uid, ?int $now = null): int {
    $st = site_db()->prepare('UPDATE inbox_mail SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND deleted_at IS NULL');
    $st->execute([$now ?? time(), $uid]);
    return $st->rowCount();
}
/** löschen = Inhalt sofort leeren, Zeile verschwindet mit der nächsten Aufräum-Runde ganz */
function inbox_delete(int $uid, int $id, ?int $now = null): bool {
    $st = site_db()->prepare("UPDATE inbox_mail SET deleted_at = ?, body_text = '', body_html_sanitized = '', subject = '', from_name = '' WHERE id = ? AND user_id = ? AND deleted_at IS NULL");
    $st->execute([$now ?? time(), $id, $uid]);
    return $st->rowCount() > 0;
}
function inbox_empty(int $uid): int {
    $st = site_db()->prepare('DELETE FROM inbox_mail WHERE user_id = ?');
    $st->execute([$uid]);
    return $st->rowCount();
}

/** Aufgabe „postfach“: älter als 90 Tage + gelöschte endgültig entfernen */
function inbox_cleanup(?int $now = null): string {
    $now = $now ?? time();
    $db = site_db();
    $a = $db->prepare('DELETE FROM inbox_mail WHERE received < ?'); $a->execute([$now - INBOX_RETENTION_DAYS * 86400]);
    $b = $db->prepare('DELETE FROM inbox_mail WHERE deleted_at IS NOT NULL AND deleted_at < ?'); $b->execute([$now - INBOX_PURGE_DELETED_SEC]);
    return $a->rowCount() . ' alte, ' . $b->rowCount() . ' gelöschte Mail(s) entfernt';
}

/** für „Mein Bereich → Benachrichtigungen“ (me_notes): ein Eintrag, wenn Ungelesenes da ist */
function inbox_note(int $uid): ?array {
    $c = inbox_counts($uid);
    if ($c['unread'] < 1) return null;
    $st = site_db()->prepare('SELECT from_name, from_addr, subject, received FROM inbox_mail WHERE user_id = ? AND read_at IS NULL AND deleted_at IS NULL ORDER BY received DESC, id DESC LIMIT 1');
    $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC) ?: []; $st->closeCursor();
    return ['t' => (int)($r['received'] ?? $c['last']), 'icon' => '📬', 'title' => $c['unread'] === 1 ? '1 neue Nachricht im Postfach' : $c['unread'] . ' neue Nachrichten im Postfach',
        'sub' => mb_substr((($r['from_name'] ?? '') !== '' ? $r['from_name'] : ($r['from_addr'] ?? '')) . ': ' . ($r['subject'] ?? ''), 0, 90), 'href' => 'postfach.php'];
}
