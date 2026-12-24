<?php
declare(strict_types=1);
/**
 * 9.4 Automatisierte Moderation mit Mensch-Kontrolle (Regel-Werk für Community-Inhalte).
 *
 *  Grundsatz: Die Maschine entscheidet NIE endgültig. Ihre einzigen Ergebnisse sind
 *    - „flag“  markieren   – Inhalt bleibt sichtbar, landet in der Prüf-Warteschlange,
 *    - „hold“  zurückhalten – neuer Inhalt wird erst nach menschlicher Prüfung sichtbar,
 *    - „hide“  ausblenden  – bereits sichtbarer Inhalt (z. B. nach mehreren Meldungen) ist bis zur Prüfung verborgen.
 *  Es gibt bewusst keinen Weg, der automatisch löscht oder sperrt. Auch „Ablehnen“ durch einen Menschen löscht nicht,
 *  sondern lässt den Inhalt verborgen (die Person kann ihn selbst löschen oder Einspruch einlegen).
 *
 *  Bereiche (scope_id): 0 = Webseite (Rückmeldungen, Profiltexte; Recht automod.review / automod.manage),
 *                       >0 = Community-Raum (inc/modules/spaces.php; Rolle „Moderation“ oder höher IN DIESEM Raum).
 *  Rechte der Webseite geben KEINEN Zugriff auf die Warteschlange eines Raums (Datentrennung zwischen Communities).
 *
 *  Regeln je Bereich (einstellbar): Wortliste (eigene + optional die Liste der Webseite „community_wordfilter“, gleiche
 *  Erkennung wie Clubs/Kollab-Suche: auch „w.o.r.t“), Links (Anzahl, Kurz-/Einladungslinks, Links von neuen Konten),
 *  Spam-Merkmale (Großbuchstaben, Zeichen-Wiederholung, gleicher Text mehrfach), Raten-Ausreißer (viele Beiträge in kurzer
 *  Zeit), Meldeschwelle (verschiedene Meldende → ausblenden bis zur Prüfung).
 *
 *  Mensch-Kontrolle: Warteschlange mit Freigeben/Ablehnen (Grund Pflicht beim Ablehnen), Hinweis an die betroffene Person
 *  (moderation.php: was, warum, Stand), Einspruch einmal je Entscheidung innerhalb von 30 Tagen; über den Einspruch entscheidet –
 *  wenn es im Bereich mehr als eine prüfende Person gibt – jemand anderes als die Person, die abgelehnt hat (Vier-Augen-Prinzip).
 *  Jede menschliche Entscheidung steht im Protokoll der Webseite (audit_log) bzw. im Moderations-Protokoll des Raums.
 *
 *  Eigene Umsetzung für GhostNode (keine fremde Moderations-Bibliothek). Tabellen in der Site-Datenbank (SQLite/MySQL).
 */
require_once __DIR__ . '/../core/auth.php';

const AM_SCHEMA = '1';
/** Ergebnisse der Maschine – mehr gibt es nicht (kein Löschen, kein Sperren) */
const AM_ACTIONS = ['flag' => 'markieren (bleibt sichtbar, wird geprüft)', 'hold' => 'zurückhalten bis zur Prüfung', 'hide' => 'ausblenden bis zur Prüfung'];
const AM_RANK = ['none' => 0, 'flag' => 1, 'hold' => 2, 'hide' => 3];
/** Inhalts-Arten → [Bezeichnung, Bereich: site|space] */
const AM_KINDS = ['space_post' => ['Beitrag in einem Community-Raum', 'space'], 'space_comment' => ['Kommentar in einem Community-Raum', 'space'],
    'room_msg' => ['Nachricht in einem Chatraum (VRC Nexus)', 'any'],   // 9.5: inc/modules/rooms.php – Bereich 0 = GhostNode-Räume, >0 = Räume eines Community-Raums
    'feedback' => ['Rückmeldung (Idee/Fehler)', 'site'], 'profile' => ['Profiltext „Über mich“', 'site'],
    'pageblocks' => ['Seiten-Baukasten (Text-Blöcke der Profilseite)', 'site'],
    'live' => ['Meldung zum Livestream (GhostLive)', 'site']];   // 🔴 inc/modules/ghostlive.php: nur Meldungen, nichts wird ausgeblendet   // 9.9: inc/modules/pageblocks.php
/** Gründe: Code → Text für die betroffene Person (ohne Details, damit Filter nicht umgangen werden) */
const AM_REASONS = ['words' => 'enthält Wörter aus der Wortliste', 'links' => 'enthält viele Links', 'shortlink' => 'enthält Kurz- oder Einladungslinks',
    'newlinks' => 'Link von einem sehr neuen Konto', 'caps' => 'überwiegend Großbuchstaben', 'repeat' => 'viele wiederholte Zeichen', 'dupe' => 'gleicher Text mehrfach',
    'rate' => 'ungewöhnlich viele Beiträge in kurzer Zeit', 'reports' => 'mehrfach gemeldet'];
const AM_STATUS = ['open' => 'wartet auf Prüfung', 'approved' => 'freigegeben', 'rejected' => 'abgelehnt (bleibt verborgen)', 'gone' => 'von der Person selbst gelöscht'];
const AM_APPEAL_DAYS = 30;
const AM_REPORT_REASONS = ['spam' => 'Spam / Werbung', 'abuse' => 'Beleidigung / Belästigung', 'nsfw' => 'unpassender 18+-Inhalt', 'scam' => 'Betrug / Phishing', 'other' => 'Sonstiges'];
/** bekannte Kurzlink- und Einladungs-Dienste (Hinweis, kein Verbot) */
const AM_SHORTLINK = ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'is.gd', 'ow.ly', 'cutt.ly', 'rb.gy', 'shorturl.at', 'tiny.cc', 'discord.gg', 'discord.com/invite', 'discordapp.com/invite', 't.me', 'grabify.link', 'iplogger.org'];
const AM_DEFAULT = ['enabled' => true, 'site_words' => true, 'words' => '', 'words_action' => 'hold',
    'links_max' => 2, 'links_action' => 'hold', 'short_action' => 'flag', 'new_days' => 3, 'new_links_action' => 'hold',
    'spam_action' => 'flag', 'rate_n' => 8, 'rate_min' => 10, 'rate_action' => 'hold', 'reports_n' => 3, 'reports_action' => 'hide'];

class AmError extends RuntimeException {}

function am_db(): PDO { am_schema(); return site_db(); }

function am_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('automod_schema', '0') === AM_SCHEMA && in_array('am_queue', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS am_rules (scope_id INTEGER PRIMARY KEY, config TEXT NOT NULL DEFAULT '{}', updated INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS am_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, scope_id INTEGER NOT NULL DEFAULT 0, kind TEXT NOT NULL, ref INTEGER NOT NULL, user_id INTEGER NOT NULL DEFAULT 0,
        action TEXT NOT NULL DEFAULT 'flag', reasons TEXT NOT NULL DEFAULT '[]', detail TEXT NOT NULL DEFAULT '', excerpt TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open',
        created INTEGER NOT NULL DEFAULT 0, decided INTEGER NOT NULL DEFAULT 0, decided_by INTEGER NOT NULL DEFAULT 0, decision TEXT NOT NULL DEFAULT '', seen INTEGER NOT NULL DEFAULT 0,
        appeal TEXT NOT NULL DEFAULT '', appeal_status TEXT NOT NULL DEFAULT '', appeal_at INTEGER NOT NULL DEFAULT 0, appeal_by INTEGER NOT NULL DEFAULT 0, appeal_note TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_am_queue_scope ON am_queue (scope_id, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_am_queue_user ON am_queue (user_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_am_queue_ref ON am_queue (ref)');
    $db->exec("CREATE TABLE IF NOT EXISTS am_hits (id INTEGER PRIMARY KEY AUTOINCREMENT, scope_id INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL DEFAULT 0, hash TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_am_hits_user ON am_hits (scope_id, user_id, ts)');
    $db->exec("CREATE TABLE IF NOT EXISTS am_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, scope_id INTEGER NOT NULL DEFAULT 0, kind TEXT NOT NULL, ref INTEGER NOT NULL, user_id INTEGER NOT NULL,
        reason TEXT NOT NULL DEFAULT 'other', created INTEGER NOT NULL DEFAULT 0, UNIQUE (kind, ref, user_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_am_reports_scope ON am_reports (scope_id)');
    set_setting('automod_schema', AM_SCHEMA);
}

// ---------- Regeln ----------
function am_config(int $scope): array {
    $st = am_db()->prepare('SELECT config FROM am_rules WHERE scope_id = ?');
    $st->execute([$scope]);
    $raw = $st->fetchColumn(); $st->closeCursor();
    $c = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    return am_config_clean($c + AM_DEFAULT);
}
/** Eingaben prüfen: nur erlaubte Aktionen (flag/hold, bei Meldungen flag/hide), Zahlen in Grenzen */
function am_config_clean(array $in): array {
    $act = fn($v, array $ok, string $def) => in_array((string)$v, $ok, true) ? (string)$v : $def;
    $num = fn($v, int $lo, int $hi, int $def) => is_numeric($v) ? max($lo, min($hi, (int)$v)) : $def;
    $words = [];
    foreach (preg_split('/[,\n]/', (string)($in['words'] ?? '')) as $w) { $w = mb_strtolower(trim(str_replace("\r", '', $w))); if (mb_strlen($w) >= 2 && mb_strlen($w) <= 40 && !in_array($w, $words, true)) $words[] = $w; }
    $soft = ['flag', 'hold'];
    return ['enabled' => !empty($in['enabled']), 'site_words' => !empty($in['site_words']), 'words' => implode(', ', array_slice($words, 0, 300)),
        'words_action' => $act($in['words_action'] ?? '', $soft, 'hold'),
        'links_max' => $num($in['links_max'] ?? null, 0, 20, 2), 'links_action' => $act($in['links_action'] ?? '', $soft, 'hold'),
        'short_action' => $act($in['short_action'] ?? '', $soft, 'flag'),
        'new_days' => $num($in['new_days'] ?? null, 0, 90, 3), 'new_links_action' => $act($in['new_links_action'] ?? '', $soft, 'hold'),
        'spam_action' => $act($in['spam_action'] ?? '', $soft, 'flag'),
        'rate_n' => $num($in['rate_n'] ?? null, 2, 100, 8), 'rate_min' => $num($in['rate_min'] ?? null, 1, 120, 10), 'rate_action' => $act($in['rate_action'] ?? '', $soft, 'hold'),
        'reports_n' => $num($in['reports_n'] ?? null, 1, 50, 3), 'reports_action' => $act($in['reports_action'] ?? '', ['flag', 'hide'], 'hide')];
}
function am_config_save(int $scope, array $in, int $by): array {
    $c = am_config_clean($in);
    am_db()->prepare('INSERT INTO am_rules (scope_id, config, updated, updated_by) VALUES (?, ?, ?, ?) ON CONFLICT(scope_id) DO UPDATE SET config = excluded.config, updated = excluded.updated, updated_by = excluded.updated_by')
        ->execute([$scope, json_encode($c, JSON_UNESCAPED_UNICODE), time(), $by]);
    return $c;
}

// ---------- Erkennung ----------
/** Treffer der Wortliste (gleiche Erkennung wie der Wortfilter der Community: auch mit Punkten/Leerzeichen dazwischen) */
function am_word_hits(string $text, array $words): array {
    $t = mb_strtolower($text); $sq = (string)preg_replace('/[\s._*\-]+/u', '', $t); $hit = [];
    foreach ($words as $w) { $w = mb_strtolower(trim($w)); if (mb_strlen($w) < 2) continue;
        if (str_contains($t, $w) || str_contains($sq, (string)preg_replace('/\s+/u', '', $w))) $hit[] = $w; }
    return array_values(array_unique($hit));
}
function am_words_for(array $c): array {
    $w = preg_split('/,/', (string)$c['words']) ?: [];
    if ($c['site_words']) $w = array_merge($w, explode(',', (string)setting('community_wordfilter', '')));
    return array_values(array_filter(array_map('trim', $w), fn($x) => mb_strlen($x) >= 2));
}
function am_links(string $text): array {
    preg_match_all('~(?:https?://|www\.)[^\s<>"\')\]]+~iu', $text, $m);
    $bare = preg_match_all('~(?<![\w./@-])(?:discord\.gg|t\.me|bit\.ly)/[\w-]+~iu', $text, $m2);
    return array_values(array_unique(array_merge($m[0], $bare ? $m2[0] : [])));
}
function am_is_short(string $url): bool {
    $u = mb_strtolower((string)preg_replace('~^(https?://)?(www\.)?~i', '', $url));
    foreach (AM_SHORTLINK as $s) if (str_starts_with($u, $s . '/') || $u === $s) return true;
    return false;
}
function am_account_days(int $uid): float {
    $u = $uid > 0 ? user_load($uid) : null;
    $t = $u ? strtotime((string)($u['created_at'] ?? '')) : false;
    return $t ? max(0, (time() - $t) / 86400) : 0;
}
function am_norm_hash(string $text): string { return substr(hash('sha256', (string)preg_replace('/[\W_]+/u', '', mb_strtolower($text))), 0, 32); }

/**
 * Inhalt bewerten. Rückgabe: ['action' => none|flag|hold, 'reasons' => [code…], 'detail' => Text nur für Prüfende].
 * $record = true merkt sich den Beitrag für Raten- und Doppelt-Erkennung (nur Zeitpunkt + Prüfsumme, nie der Text).
 */
function am_evaluate(int $scope, string $kind, int $uid, string $text, bool $record = true): array {
    if (!isset(AM_KINDS[$kind])) throw new AmError('Unbekannte Inhalts-Art.');
    $c = am_config($scope);
    $out = ['action' => 'none', 'reasons' => [], 'detail' => []];
    if (!$c['enabled'] || trim($text) === '') return ['action' => 'none', 'reasons' => [], 'detail' => ''];
    $add = function (string $reason, string $action, string $detail = '') use (&$out) {
        $out['reasons'][] = $reason;
        if ($detail !== '') $out['detail'][] = $detail;
        if (AM_RANK[$action] > AM_RANK[$out['action']]) $out['action'] = $action;
    };
    if ($hits = am_word_hits($text, am_words_for($c))) $add('words', $c['words_action'], 'Wortliste: ' . implode(', ', array_slice($hits, 0, 5)));
    $links = am_links($text);
    if (count($links) > $c['links_max']) $add('links', $c['links_action'], count($links) . ' Links (erlaubt ' . $c['links_max'] . ')');
    $short = array_values(array_filter($links, 'am_is_short'));
    if ($short) $add('shortlink', $c['short_action'], 'Kurz-/Einladungslink: ' . mb_substr(implode(' ', array_slice($short, 0, 3)), 0, 160));
    if ($links && $c['new_days'] > 0 && $uid > 0 && am_account_days($uid) < $c['new_days']) $add('newlinks', $c['new_links_action'], 'Konto jünger als ' . $c['new_days'] . ' Tage');
    // Spam-Merkmale
    $letters = (string)preg_replace('/[^\p{L}]/u', '', $text);
    if (mb_strlen($letters) >= 20 && mb_strlen((string)preg_replace('/[^\p{Lu}]/u', '', $letters)) / mb_strlen($letters) > 0.7) $add('caps', $c['spam_action']);
    if (preg_match('/(.)\1{9,}/u', $text)) $add('repeat', $c['spam_action']);
    $db = am_db(); $now = time(); $hash = am_norm_hash($text);
    if ($uid > 0) {
        $d = $db->prepare('SELECT COUNT(*) FROM am_hits WHERE scope_id = ? AND user_id = ? AND ts > ? AND hash = ?');
        $d->execute([$scope, $uid, $now - 86400, $hash]);
        $same = (int)$d->fetchColumn();
        if ($same >= 2 && mb_strlen($text) >= 8) $add('dupe', $c['spam_action'], 'gleicher Text zum ' . ($same + 1) . '. Mal in 24 Std.');
        $r = $db->prepare('SELECT COUNT(*) FROM am_hits WHERE scope_id = ? AND user_id = ? AND ts > ?');
        $r->execute([$scope, $uid, $now - $c['rate_min'] * 60]);
        $n = (int)$r->fetchColumn();
        if ($n + 1 > $c['rate_n']) $add('rate', $c['rate_action'], ($n + 1) . ' Beiträge in ' . $c['rate_min'] . ' Minuten');
        if ($record) {
            $db->prepare('INSERT INTO am_hits (scope_id, user_id, ts, hash) VALUES (?, ?, ?, ?)')->execute([$scope, $uid, $now, $hash]);
            if (random_int(1, 50) === 1) $db->prepare('DELETE FROM am_hits WHERE ts < ?')->execute([$now - 2 * 86400]);
        }
    }
    $out['reasons'] = array_values(array_unique($out['reasons']));
    $out['detail'] = implode(' · ', $out['detail']);
    return $out;
}

/** Ergebnis in die Warteschlange stellen (nur wenn die Maschine etwas gefunden hat). Rückgabe: ID oder 0 */
function am_enqueue(int $scope, string $kind, int $ref, int $uid, array $verdict, string $text): int {
    if (($verdict['action'] ?? 'none') === 'none' || !isset(AM_RANK[$verdict['action']])) return 0;
    $db = am_db();
    // schon ein offener Eintrag für denselben Inhalt? → zusammenfassen (strengere Aktion gewinnt)
    $st = $db->prepare("SELECT * FROM am_queue WHERE kind = ? AND ref = ? AND scope_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $st->execute([$kind, $ref, $scope]);
    $old = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    $excerpt = mb_substr(trim($text), 0, 600);
    if ($old) {
        $reasons = array_values(array_unique(array_merge(json_decode((string)$old['reasons'], true) ?: [], (array)$verdict['reasons'])));
        $action = AM_RANK[$verdict['action']] > (AM_RANK[$old['action']] ?? 0) ? $verdict['action'] : $old['action'];
        $detail = trim($old['detail'] . ((string)($verdict['detail'] ?? '') !== '' ? ' · ' . $verdict['detail'] : ''), ' ·');
        $db->prepare('UPDATE am_queue SET action = ?, reasons = ?, detail = ?, excerpt = ?, seen = 0 WHERE id = ?')->execute([$action, json_encode($reasons), mb_substr($detail, 0, 600), $excerpt, (int)$old['id']]);
        return (int)$old['id'];
    }
    $db->prepare('INSERT INTO am_queue (scope_id, kind, ref, user_id, action, reasons, detail, excerpt, status, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$scope, $kind, $ref, $uid, $verdict['action'], json_encode(array_values((array)$verdict['reasons'])), mb_substr((string)($verdict['detail'] ?? ''), 0, 600), $excerpt, 'open', time()]);
    return (int)$db->lastInsertId();
}

/** Zustand eines Inhalts setzen: visible | held | hidden | rejected (nie löschen) */
function am_apply(string $kind, int $ref, string $state): void {
    if (!in_array($state, ['visible', 'held', 'hidden', 'rejected'], true)) throw new AmError('Unbekannter Zustand.');
    switch ($kind) {
        case 'space_post': case 'space_comment':
            require_once __DIR__ . '/spaces.php';
            cs_post_state($ref, $state); return;
        case 'room_msg':   // 9.5 Chaträume: zurückgehalten = „pending“, abgelehnt/ausgeblendet = „hidden“ (nie gelöscht)
            require_once __DIR__ . '/rooms.php';
            rm_msg_state($ref, $state); return;
        case 'feedback':
            require_once __DIR__ . '/feedback.php';
            fb_db()->prepare('UPDATE feedback_items SET hold = ?, updated = ? WHERE id = ?')->execute([$state === 'visible' ? 0 : ($state === 'rejected' ? 2 : 1), time(), $ref]);
            return;
        case 'profile':
            require_once __DIR__ . '/me.php';
            $p = me_get($ref); $d = $p['d'];
            if ($state === 'visible') unset($d['bio_hold']); else $d['bio_hold'] = am_norm_hash((string)($d['bio'] ?? ''));
            me_put($ref, $d);
            return;
        case 'pageblocks':   // 9.9: zurückgehalten/ausgeblendet = ganze Baukasten-Seite verborgen, nie gelöscht
            require_once __DIR__ . '/pageblocks.php';
            pb_state($ref, $state);
            return;
        case 'live':   // 🔴 eine Sendung ist vorbei, wenn sie vorbei ist: nichts auszublenden (laufend: Zentrale → GhostLive → Not-Stopp)
            return;
    }
    throw new AmError('Unbekannte Inhalts-Art.');
}

// ---------- Meldungen ----------
/** Inhalt melden; ab der Meldeschwelle (verschiedene Personen) markieren oder ausblenden bis zur Prüfung */
function am_report(int $scope, string $kind, int $ref, int $reporter, string $reason, int $author, string $text): array {
    if (!isset(AM_KINDS[$kind])) throw new AmError('Unbekannte Inhalts-Art.');
    if (!isset(AM_REPORT_REASONS[$reason])) throw new AmError('Bitte einen Grund wählen.');
    if ($reporter <= 0) throw new AmError('Bitte anmelden.');
    if ($reporter === $author) throw new AmError('Eigene Inhalte kannst du nicht melden.');
    $db = am_db();
    $day = $db->prepare('SELECT COUNT(*) FROM am_reports WHERE user_id = ? AND created > ?'); $day->execute([$reporter, time() - 86400]);
    if ((int)$day->fetchColumn() >= 30) throw new AmError('Heute schon 30 Meldungen – danke! Bitte morgen weiter.');
    $db->prepare('INSERT OR IGNORE INTO am_reports (scope_id, kind, ref, user_id, reason, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$scope, $kind, $ref, $reporter, $reason, time()]);
    $n = $db->prepare('SELECT COUNT(*) FROM am_reports WHERE kind = ? AND ref = ?'); $n->execute([$kind, $ref]);
    $count = (int)$n->fetchColumn();
    $c = am_config($scope);
    $res = ['count' => $count, 'action' => 'none'];
    if ($c['enabled'] && $count >= $c['reports_n']) {
        // schon von einem Menschen freigegeben und danach nicht neu gemeldet? Dann zählen nur Meldungen nach der Freigabe.
        $last = $db->prepare("SELECT MAX(decided) FROM am_queue WHERE kind = ? AND ref = ? AND status = 'approved'"); $last->execute([$kind, $ref]);
        $since = (int)$last->fetchColumn();
        if ($since > 0) { $n2 = $db->prepare('SELECT COUNT(*) FROM am_reports WHERE kind = ? AND ref = ? AND created > ?'); $n2->execute([$kind, $ref, $since]); if ((int)$n2->fetchColumn() < $c['reports_n']) return $res; }
        $reasons = $db->prepare('SELECT reason FROM am_reports WHERE kind = ? AND ref = ?'); $reasons->execute([$kind, $ref]);
        $why = array_count_values($reasons->fetchAll(PDO::FETCH_COLUMN));
        am_enqueue($scope, $kind, $ref, $author, ['action' => $c['reports_action'], 'reasons' => ['reports'],
            'detail' => $count . ' Meldungen (' . implode(', ', array_map(fn($k, $v) => (AM_REPORT_REASONS[$k] ?? $k) . ' ×' . $v, array_keys($why), $why)) . ')'], $text);
        if ($c['reports_action'] === 'hide') am_apply($kind, $ref, 'hidden');
        $res['action'] = $c['reports_action'];
    }
    return $res;
}

// ---------- Mensch-Kontrolle ----------
function am_user_perm(array $u, string $perm): bool { return !empty($u['active']) && in_array($perm, (array)($u['permissions'] ?? []), true); }
/** Darf $u die Warteschlange dieses Bereichs bearbeiten? Webseite: Recht automod.review. Raum: Rolle ≥ Moderation in genau diesem Raum. */
function am_can_review(array $u, int $scope): bool {
    if (empty($u['id'])) return false;
    if ($scope === 0) return am_user_perm($u, 'automod.review');
    require_once __DIR__ . '/spaces.php';
    $s = cs_space_by_id($scope);
    return $s !== null && $s['status'] === 'active' && cs_rank($s, (int)$u['id']) >= CS_RANK['mod'];
}
function am_need_review(array $u, int $scope): void {
    if (!am_can_review($u, $scope)) {
        if (function_exists('audit')) audit('Aktion verweigert', 'Auto-Moderation: keine Prüfrechte für Bereich ' . $scope, 'warn', $u ?: null);
        throw new AmError('Dafür fehlen dir die Prüfrechte in diesem Bereich.');
    }
}
/** 🔞 Darf $u 18+-Einträge prüfen? (adult_mod_ok; „Ansicht als Rolle“ der Sitzung zählt mit) */
function am_mod18(?array $u): bool {
    try {
        if (!$u || empty($u['id'])) return false;
        $c = current_user();
        if ($c && (int)$c['id'] === (int)$u['id'] && !empty($c['preview'])) return false;
        require_once __DIR__ . '/age18acc.php';
        return adult_mod_ok($u);
    } catch (Throwable $e) { return false; }
}
/** Eintrag zu einem 18+-Beitrag? (nur room_msg kann das sein; die aktuelle Einstufung zählt; Beitrag weg oder Lesefehler → ja) */
function am_is18(array $e): bool {
    if (($e['kind'] ?? '') !== 'room_msg') return false;
    try { require_once __DIR__ . '/vrchat.php'; require_once __DIR__ . '/nexuscomm.php'; $p = nc_post_row((int)$e['ref']); return $p === null || nc_post_is18($p); }
    catch (Throwable $x) { return true; }
}
/** SQL-Zusatz, der 18+-Einträge weglässt ('' für 18+-Moderatoren) */
function am_sql18(?array $u, int $scope): string {
    if (am_mod18($u)) return '';
    $st = am_db()->prepare("SELECT DISTINCT ref FROM am_queue WHERE scope_id = ? AND kind = 'room_msg'"); $st->execute([$scope]);
    $no = array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), fn($r) => am_is18(['kind' => 'room_msg', 'ref' => $r]));
    return $no ? " AND NOT (kind = 'room_msg' AND ref IN (" . implode(',', $no) . '))' : '';
}
/** Offene 18+-Einträge im Bereich? (nur für den neutralen Hinweis der Zentrale, ohne Anzahl) */
function am_wait18(int $scope): bool {
    $st = am_db()->prepare("SELECT kind, ref FROM am_queue WHERE scope_id = ? AND kind = 'room_msg' AND (status = 'open' OR appeal_status = 'open')"); $st->execute([$scope]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) if (am_is18($e)) return true;
    return false;
}
function am_can_configure(array $u, int $scope): bool {
    if ($scope === 0) return am_user_perm($u, 'automod.manage');
    require_once __DIR__ . '/spaces.php';
    $s = cs_space_by_id($scope);
    return $s !== null && $s['status'] === 'active' && cs_rank($s, (int)($u['id'] ?? 0)) >= CS_RANK['admin'];
}
function am_entry(int $id): ?array {
    $st = am_db()->prepare('SELECT * FROM am_queue WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
function am_reviewer_count(int $scope): int {
    if ($scope === 0) {
        $n = 0;
        foreach (site_db()->query('SELECT u.id FROM users u WHERE u.active = 1')->fetchAll(PDO::FETCH_ASSOC) as $u)
            if (in_array('automod.review', roles_user_permissions((int)$u['id']), true)) $n++;   // alle Rollen des Kontos
        return $n;
    }
    require_once __DIR__ . '/spaces.php';
    $st = cs_db()->prepare("SELECT COUNT(*) FROM cs_members WHERE space_id = ? AND status = 'active' AND role IN ('mod', 'admin', 'owner')"); $st->execute([$scope]);
    return (int)$st->fetchColumn();
}
function am_scope_label(int $scope): string {
    if ($scope === 0) return 'Webseite';
    require_once __DIR__ . '/spaces.php';
    $s = cs_space_by_id($scope);
    return $s ? 'Raum „' . $s['name'] . '“' : 'Raum #' . $scope;
}
function am_log(array $e, array $u, string $what): void {
    $line = '#' . (int)$e['id'] . ' ' . (AM_KINDS[$e['kind']][0] ?? $e['kind']) . ' ' . (int)$e['ref'] . ' · ' . $what;
    if ((int)$e['scope_id'] > 0) { require_once __DIR__ . '/spaces.php'; $s = cs_space_by_id((int)$e['scope_id']); if ($s) cs_log($s, (int)$u['id'], 'Auto-Moderation', (int)$e['user_id'], $line); }
    if (am_is18($e)) { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw('Auto-Moderation', ['actor_id' => (int)$u['id'], 'actor' => (string)($u['username'] ?? ''), 'detail' => $line]); return; }
    if (function_exists('audit')) audit('Auto-Moderation', am_scope_label((int)$e['scope_id']) . ' · ' . $line, 'info', $u);
}

/** Freigeben oder ablehnen (Ablehnen: Grund Pflicht, Inhalt bleibt verborgen, wird NICHT gelöscht) */
function am_decide(int $id, array $u, string $decision, string $reason): string {
    $e = am_entry($id);
    if (!$e || (am_is18($e) && !am_mod18($u))) throw new AmError('Eintrag nicht gefunden.');
    am_need_review($u, (int)$e['scope_id']);
    if ($e['status'] !== 'open') throw new AmError('Darüber wurde schon entschieden.');
    if ((int)$e['user_id'] === (int)$u['id']) throw new AmError('Über eigene Inhalte entscheidet jemand anderes.');
    $reason = trim(mb_substr(str_replace(["\r", "\n"], ' ', $reason), 0, 300));
    if (!in_array($decision, ['approve', 'reject'], true)) throw new AmError('Unbekannte Entscheidung.');
    if ($decision === 'reject' && mb_strlen($reason) < 3) throw new AmError('Bitte einen Grund angeben – die Person sieht ihn.');
    am_apply($e['kind'], (int)$e['ref'], $decision === 'approve' ? 'visible' : 'rejected');
    am_db()->prepare('UPDATE am_queue SET status = ?, decided = ?, decided_by = ?, decision = ?, seen = 0 WHERE id = ?')
        ->execute([$decision === 'approve' ? 'approved' : 'rejected', time(), (int)$u['id'], $reason, $id]);
    am_log($e, $u, ($decision === 'approve' ? 'freigegeben' : 'abgelehnt') . ($reason !== '' ? ' – ' . $reason : ''));
    return $decision === 'approve' ? 'Freigegeben – der Inhalt ist wieder sichtbar.' : 'Abgelehnt – der Inhalt bleibt verborgen; die Person sieht den Grund und kann Einspruch einlegen.';
}

/** Einspruch der betroffenen Person (einmal, nur gegen „abgelehnt“, innerhalb von 30 Tagen) */
function am_appeal(int $id, int $uid, string $text): string {
    $e = am_entry($id);
    if (!$e || (int)$e['user_id'] !== $uid || $uid <= 0) throw new AmError('Eintrag nicht gefunden.');
    if ($e['status'] !== 'rejected') throw new AmError('Einspruch geht nur gegen eine Ablehnung.');
    if ($e['appeal_status'] !== '') throw new AmError('Du hast schon Einspruch eingelegt.');
    if ((int)$e['decided'] < time() - AM_APPEAL_DAYS * 86400) throw new AmError('Die Einspruchsfrist (' . AM_APPEAL_DAYS . ' Tage) ist abgelaufen.');
    $text = trim(mb_substr(str_replace("\r", '', $text), 0, 1000));
    if (mb_strlen($text) < 10) throw new AmError('Bitte kurz begründen (mindestens 10 Zeichen).');
    am_db()->prepare("UPDATE am_queue SET appeal = ?, appeal_status = 'open', appeal_at = ? WHERE id = ?")->execute([$text, time(), $id]);
    if (am_is18($e)) { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw('Auto-Moderation', ['actor_id' => $uid, 'detail' => 'Einspruch zu #' . $id]); }
    elseif (function_exists('audit')) audit('Auto-Moderation', am_scope_label((int)$e['scope_id']) . ' · Einspruch zu #' . $id, 'info');
    return 'Einspruch eingelegt – du bekommst hier Bescheid.';
}
function am_appeal_decide(int $id, array $u, bool $accept, string $note): string {
    $e = am_entry($id);
    if (!$e || (am_is18($e) && !am_mod18($u))) throw new AmError('Eintrag nicht gefunden.');
    am_need_review($u, (int)$e['scope_id']);
    if ($e['appeal_status'] !== 'open') throw new AmError('Kein offener Einspruch.');
    if ((int)$e['user_id'] === (int)$u['id']) throw new AmError('Über den eigenen Einspruch entscheidet jemand anderes.');
    if ((int)$e['decided_by'] === (int)$u['id'] && am_reviewer_count((int)$e['scope_id']) > 1) throw new AmError('Vier-Augen-Prinzip: Über den Einspruch entscheidet jemand anderes als die Person, die abgelehnt hat.');
    $note = trim(mb_substr(str_replace(["\r", "\n"], ' ', $note), 0, 300));
    if (!$accept && mb_strlen($note) < 3) throw new AmError('Bitte die Ablehnung des Einspruchs begründen.');
    if ($accept) am_apply($e['kind'], (int)$e['ref'], 'visible');
    am_db()->prepare('UPDATE am_queue SET appeal_status = ?, appeal_by = ?, appeal_note = ?, status = ?, seen = 0 WHERE id = ?')
        ->execute([$accept ? 'accepted' : 'denied', (int)$u['id'], $note, $accept ? 'approved' : 'rejected', $id]);
    am_log($e, $u, 'Einspruch ' . ($accept ? 'angenommen' : 'abgelehnt') . ($note !== '' ? ' – ' . $note : ''));
    return $accept ? 'Einspruch angenommen – der Inhalt ist wieder sichtbar.' : 'Einspruch abgelehnt.';
}

/** Warteschlange eines Bereichs (nur nach Prüfrechte-Check aufrufen) */
function am_queue(array $u, int $scope, string $filter = 'open', int $limit = 200): array {
    am_need_review($u, $scope);
    $no18 = am_sql18($u, $scope);   // 🔞 nur für wirksame 18+-Moderatoren
    $where = ['open' => "status = 'open'", 'appeals' => "appeal_status = 'open'", 'done' => "status <> 'open'"][$filter] ?? "status = 'open'";
    $st = am_db()->prepare('SELECT * FROM am_queue WHERE scope_id = ? AND ' . $where . $no18 . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute([$scope]);
    return array_map('am_row_out', $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Zähler; 18+-Einträge zählen nur für $u = wirksamer 18+-Moderator (ohne $u nie) */
function am_counts(int $scope, ?array $u = null): array {
    $db = am_db(); $no18 = am_sql18($u, $scope);
    $q = fn(string $w) => (function () use ($db, $w, $scope, $no18) { $st = $db->prepare('SELECT COUNT(*) FROM am_queue WHERE scope_id = ? AND ' . $w . $no18); $st->execute([$scope]); return (int)$st->fetchColumn(); })();
    return ['open' => $q("status = 'open'"), 'appeals' => $q("appeal_status = 'open'"), 'done' => $q("status <> 'open'")];
}
function am_row_out(array $r): array {
    $r['id'] = (int)$r['id']; $r['scope_id'] = (int)$r['scope_id']; $r['ref'] = (int)$r['ref']; $r['user_id'] = (int)$r['user_id'];
    $r['reasons'] = json_decode((string)$r['reasons'], true) ?: [];
    $r['reason_text'] = implode(', ', array_map(fn($k) => AM_REASONS[$k] ?? $k, $r['reasons']));
    $r['kind_label'] = AM_KINDS[$r['kind']][0] ?? $r['kind'];
    foreach (['created', 'decided', 'decided_by', 'seen', 'appeal_at', 'appeal_by'] as $k) $r[$k] = (int)$r[$k];
    return $r;
}

// ---------- Transparenz für die betroffene Person ----------
/** Alle Einträge, die die Person selbst betreffen (aus allen Bereichen – aber nur ihre eigenen); ohne Prüfer-Details */
function am_notices(int $uid, int $limit = 100): array {
    if ($uid <= 0) return [];
    $st = am_db()->prepare('SELECT * FROM am_queue WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(300, $limit)));
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r = am_row_out($r);
        $out[] = ['id' => $r['id'], 'scope' => am_scope_label($r['scope_id']), 'scope_id' => $r['scope_id'], 'kind' => $r['kind_label'], 'action' => $r['action'], 'action_text' => AM_ACTIONS[$r['action']] ?? $r['action'],
            'reason_text' => $r['reason_text'], 'status' => $r['status'], 'status_text' => AM_STATUS[$r['status']] ?? $r['status'], 'decision' => $r['decision'], 'created' => $r['created'], 'decided' => $r['decided'],
            'excerpt' => mb_substr($r['excerpt'], 0, 200), 'appeal' => $r['appeal'], 'appeal_status' => $r['appeal_status'], 'appeal_note' => $r['appeal_note'], 'seen' => $r['seen'],
            'can_appeal' => $r['status'] === 'rejected' && $r['appeal_status'] === '' && $r['decided'] >= time() - AM_APPEAL_DAYS * 86400];
    }
    return $out;
}
function am_unseen(int $uid): int {
    if ($uid <= 0) return 0;
    try { $st = am_db()->prepare('SELECT COUNT(*) FROM am_queue WHERE user_id = ? AND seen = 0'); $st->execute([$uid]); return (int)$st->fetchColumn(); } catch (Throwable $e) { return 0; }
}
function am_mark_seen(int $uid): void { am_db()->prepare('UPDATE am_queue SET seen = 1 WHERE user_id = ?')->execute([$uid]); }
/** Kurzer Hinweis für die Person direkt am Inhalt (oder null) */
function am_notice_for(string $kind, int $ref, int $uid): ?array {
    $st = am_db()->prepare('SELECT * FROM am_queue WHERE kind = ? AND ref = ? AND user_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$kind, $ref, $uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r) return null;
    $r = am_row_out($r);
    return ['id' => $r['id'], 'status' => $r['status'], 'text' => (AM_STATUS[$r['status']] ?? '') . ' – Grund: ' . $r['reason_text'] . ($r['decision'] !== '' ? ' · Entscheidung: ' . $r['decision'] : '')];
}

// ---------- Daten: Export / Löschen ----------
function am_export_user(int $uid): array {
    $db = am_db();
    $a = $db->prepare('SELECT id, scope_id, kind, ref, action, reasons, status, created, decided, decision, appeal, appeal_status, appeal_note FROM am_queue WHERE user_id = ? ORDER BY id'); $a->execute([$uid]);
    $b = $db->prepare('SELECT scope_id, kind, ref, reason, created FROM am_reports WHERE user_id = ? ORDER BY id'); $b->execute([$uid]);
    return ['moderation' => $a->fetchAll(PDO::FETCH_ASSOC), 'reports_sent' => $b->fetchAll(PDO::FETCH_ASSOC)];
}
function am_delete_user(int $uid): void {
    $db = am_db();
    foreach (['DELETE FROM am_queue WHERE user_id = ?', 'DELETE FROM am_reports WHERE user_id = ?', 'DELETE FROM am_hits WHERE user_id = ?'] as $q) $db->prepare($q)->execute([$uid]);
    foreach (['UPDATE am_queue SET decided_by = 0 WHERE decided_by = ?', 'UPDATE am_queue SET appeal_by = 0 WHERE appeal_by = ?', 'UPDATE am_rules SET updated_by = 0 WHERE updated_by = ?'] as $q) $db->prepare($q)->execute([$uid]);
}
function am_scope_export(int $scope): array {
    $db = am_db();
    $q = $db->prepare('SELECT * FROM am_queue WHERE scope_id = ?' . am_sql18(null, $scope) . ' ORDER BY id'); $q->execute([$scope]);
    $r = $db->prepare('SELECT kind, ref, user_id, reason, created FROM am_reports WHERE scope_id = ? ORDER BY id'); $r->execute([$scope]);
    return ['rules' => am_config($scope), 'queue' => $q->fetchAll(PDO::FETCH_ASSOC), 'reports' => $r->fetchAll(PDO::FETCH_ASSOC)];
}
function am_scope_delete(int $scope): void {
    if ($scope <= 0) throw new AmError('Der Bereich der Webseite wird nicht gelöscht.');
    $db = am_db();
    foreach (['am_queue', 'am_reports', 'am_hits', 'am_rules'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE scope_id = ?')->execute([$scope]);
}
/** 9.5: woanders (z. B. App-Moderation der Chaträume) von einem Menschen entschieden → offenen Eintrag schließen */
function am_resolved(string $kind, int $ref, bool $approved, string $by = ''): void {
    am_db()->prepare("UPDATE am_queue SET status = ?, decided = ?, decision = ? WHERE kind = ? AND ref = ? AND status = 'open'")
        ->execute([$approved ? 'approved' : 'rejected', time(), mb_substr(($approved ? 'freigegeben' : 'abgelehnt') . ($by !== '' ? ' (App-Moderation)' : ''), 0, 300), $kind, $ref]);
}
/** Inhalt gelöscht (von der Person selbst): offene Einträge schließen, Meldungen weg */
function am_content_gone(string $kind, int $ref): void {
    $db = am_db();
    $db->prepare("UPDATE am_queue SET status = 'gone', decided = ? WHERE kind = ? AND ref = ? AND status = 'open'")->execute([time(), $kind, $ref]);
    $db->prepare('DELETE FROM am_reports WHERE kind = ? AND ref = ?')->execute([$kind, $ref]);
}

// ---------- Oberfläche (gemeinsam für Admin → Auto-Moderation und die Räume) ----------
/** Felder des Regel-Formulars (ohne <form>) */
function am_ui_config_fields(array $c, bool $site): string {
    $sel = function (string $name, array $opts, string $cur, string $label) {
        $h = '<label class="am-f"><span>' . e($label) . '</span><select name="' . e($name) . '">';
        foreach ($opts as $k) $h .= '<option value="' . e($k) . '"' . ($cur === $k ? ' selected' : '') . '>' . e(AM_ACTIONS[$k]) . '</option>';
        return $h . '</select></label>';
    };
    $num = fn(string $name, int $v, int $lo, int $hi, string $label) => '<label class="am-f"><span>' . e($label) . '</span><input type="number" name="' . e($name) . '" min="' . $lo . '" max="' . $hi . '" value="' . $v . '"></label>';
    $soft = ['flag', 'hold'];
    return '<label class="am-check"><input type="checkbox" name="enabled" value="1"' . ($c['enabled'] ? ' checked' : '') . '> Auto-Moderation eingeschaltet</label>'
        . '<p class="am-note">Die Regeln können Inhalte nur <b>markieren</b>, <b>zurückhalten</b> oder <b>ausblenden bis zur Prüfung</b>. Gelöscht oder gesperrt wird nie automatisch – das entscheidet immer ein Mensch, die Person erfährt den Grund und kann Einspruch einlegen.</p>'
        . '<div class="am-grid">'
        . '<label class="am-f am-wide"><span>Eigene Wortliste (Komma oder neue Zeile, je 2–40 Zeichen; erkennt auch „w.o.r.t“)</span><textarea name="words" rows="3" maxlength="6000">' . e(str_replace(', ', "\n", $c['words'])) . '</textarea></label>'
        . '<label class="am-check am-wide"><input type="checkbox" name="site_words" value="1"' . ($c['site_words'] ? ' checked' : '') . '> zusätzlich die Wortliste der Webseite verwenden' . ($site ? ' (Einstellung „Wortfilter der Community“)' : '') . '</label>'
        . $sel('words_action', $soft, $c['words_action'], 'Treffer in der Wortliste →')
        . $num('links_max', $c['links_max'], 0, 20, 'Links je Beitrag erlaubt') . $sel('links_action', $soft, $c['links_action'], 'mehr Links →')
        . $sel('short_action', $soft, $c['short_action'], 'Kurz-/Einladungslinks (bit.ly, discord.gg …) →')
        . $num('new_days', $c['new_days'], 0, 90, 'Konten jünger als (Tage) …') . $sel('new_links_action', $soft, $c['new_links_action'], '… mit Link →')
        . $sel('spam_action', $soft, $c['spam_action'], 'Spam-Merkmale (Großbuchstaben, Wiederholungen, gleicher Text) →')
        . $num('rate_n', $c['rate_n'], 2, 100, 'Raten-Ausreißer: mehr als so viele Beiträge …') . $num('rate_min', $c['rate_min'], 1, 120, '… in so vielen Minuten') . $sel('rate_action', $soft, $c['rate_action'], 'Raten-Ausreißer →')
        . $num('reports_n', $c['reports_n'], 1, 50, 'Meldeschwelle (verschiedene Personen)') . $sel('reports_action', ['flag', 'hide'], $c['reports_action'], 'Schwelle erreicht →')
        . '</div>';
}
/** Warteschlange als Karten; $form($act, $id) liefert den Anfang eines <form> mit den nötigen versteckten Feldern */
function am_ui_queue(array $rows, callable $form, callable $name, string $mode = 'open'): string {
    if (!$rows) return '<p class="am-note">' . ($mode === 'appeals' ? 'Keine offenen Einsprüche.' : ($mode === 'done' ? 'Noch keine Entscheidungen.' : 'Nichts zu prüfen – alles ruhig.')) . '</p>';
    $h = '';
    foreach ($rows as $r) {
        $h .= '<div class="am-item"><div class="am-head"><b>#' . $r['id'] . '</b> · ' . e($r['kind_label']) . ' · von ' . e($name($r['user_id'])) . ' · ' . e(date('d.m.Y H:i', $r['created']))
            . ' <span class="am-tag">' . e(AM_ACTIONS[$r['action']] ?? $r['action']) . '</span> <span class="am-tag">' . e(AM_STATUS[$r['status']] ?? $r['status']) . '</span></div>'
            . '<div class="am-why">Grund: ' . e($r['reason_text'] !== '' ? $r['reason_text'] : '–') . ($r['detail'] !== '' ? ' <span class="am-note">(' . e($r['detail']) . ')</span>' : '') . '</div>'
            . '<blockquote class="am-text" data-no-i18n>' . nl2br(e($r['excerpt'])) . '</blockquote>';
        if ($r['decision'] !== '') $h .= '<div class="am-why">Entscheidung: ' . e($r['decision']) . ($r['decided_by'] ? ' · ' . e($name($r['decided_by'])) : '') . '</div>';
        if ($r['appeal'] !== '') $h .= '<div class="am-appeal"><b>Einspruch</b> (' . e(date('d.m.Y', $r['appeal_at'])) . '): <span data-no-i18n>' . nl2br(e($r['appeal'])) . '</span>' . ($r['appeal_note'] !== '' ? '<br>Antwort: ' . e($r['appeal_note']) : '') . '</div>';
        if ($r['status'] === 'open') {
            $h .= '<div class="am-actions">' . $form('am_decide', $r['id']) . '<input type="hidden" name="decision" value="approve"><input type="text" name="reason" maxlength="300" placeholder="Notiz (optional)" aria-label="Notiz zur Freigabe"><button class="btn btn-sm">✓ Freigeben</button></form>'
                . $form('am_decide', $r['id']) . '<input type="hidden" name="decision" value="reject"><input type="text" name="reason" maxlength="300" minlength="3" required placeholder="Grund (sieht die Person)" aria-label="Grund der Ablehnung"><button class="btn btn-sm">✕ Ablehnen (bleibt verborgen)</button></form></div>';
        } elseif ($r['appeal_status'] === 'open') {
            $h .= '<div class="am-actions">' . $form('am_appeal_decide', $r['id']) . '<input type="hidden" name="accept" value="1"><input type="text" name="note" maxlength="300" placeholder="Notiz (optional)" aria-label="Notiz"><button class="btn btn-sm">✓ Einspruch annehmen</button></form>'
                . $form('am_appeal_decide', $r['id']) . '<input type="hidden" name="accept" value="0"><input type="text" name="note" maxlength="300" minlength="3" required placeholder="Begründung" aria-label="Begründung"><button class="btn btn-sm">✕ Einspruch ablehnen</button></form></div>';
        }
        $h .= '</div>';
    }
    return $h;
}
const AM_UI_CSS = '.am-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 14px}.am-wide{grid-column:1 / -1}@media (max-width:640px){.am-grid{grid-template-columns:minmax(0,1fr)}}'
    . '.am-f{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--text-muted);min-width:0}.am-f input,.am-f select,.am-f textarea{width:100%;box-sizing:border-box;min-height:32px}'
    . '.am-check{display:flex;gap:8px;align-items:flex-start;min-height:28px;margin:6px 0}.am-note{color:var(--text-muted);font-size:.85rem}'
    . '.am-item{border:1px solid var(--border-color);border-radius:8px;padding:10px 12px;margin:10px 0;min-width:0}.am-head{font-size:.85rem;overflow-wrap:anywhere}.am-why{font-size:.85rem;margin:4px 0;overflow-wrap:anywhere}'
    . '.am-tag{font-size:.75rem;padding:1px 7px;border:1px solid currentColor;border-radius:6px;white-space:nowrap;color:var(--accent-gold)}'
    . '.am-text{margin:8px 0;padding:6px 10px;border-left:3px solid var(--accent-cyan);white-space:normal;overflow-wrap:anywhere;max-height:220px;overflow:auto;font-size:.9rem}'
    . '.am-appeal{font-size:.85rem;border:1px dashed var(--accent-gold);padding:6px 10px;margin:6px 0;overflow-wrap:anywhere}'
    . '.am-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}.am-actions form{display:flex;flex-wrap:wrap;gap:6px;margin:0;align-items:center}.am-actions input[type=text]{min-height:32px;min-width:0;flex:1 1 160px}';
