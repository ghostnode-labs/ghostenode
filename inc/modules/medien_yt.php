<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia – YouTube-Zusätze (nur Mitglieder, nur SFW-Modus, nur bei eingeschalteter Quelle „YouTube“ – US-Anbieter, Vorgabe aus):
 * Abos ohne Google-Konto (samt Import/Export), Abo-Ansicht, Sperrliste, „Shorts ausblenden“, SponsorBlock und die Einstellungskarten.
 * Eigene Umsetzung. Ideengeber für den Funktionsumfang: NouTube (https://github.com/nonbili/NouTube, AGPL-3.0) – kein Code übernommen.
 * SponsorBlock-Daten von https://sponsor.ajay.app/ (CC BY-NC-SA 4.0), siehe docs/third-party.md.
 *
 * Datenwege: Kanal-Listen holt nur der Server über die GhostSocial API; SponsorBlock fragt nur der Server, mit den ersten 5 Zeichen der
 * SHA-256-Prüfsumme der Video-Nummer (keine Video-Nummer, keine Nutzer-Angabe). Nichts wird an YouTube gemeldet, kein Google-Login.
 * Verlauf, Schlaftimer und Überspringen laufen im Browser (assets/js/medien-yt.js).
 *
 * Jugendschutz: Die Kanal-Listen liegen für alle gemeinsam im Zwischenspeicher – mit der Altersfreigabe je Eintrag. Geprüft wird beim
 * Ausgeben je Betrachter: unbekannte Freigabe ⇒ verworfen (einzige Ausnahme: echtes Besitzerinnen-Konto, yt_unknown_ok()), 18+ ⇒ immer
 * verworfen, Sperrwörter (medien_video_title_ok) gelten immer.
 */
require_once __DIR__ . '/medien.php';

const YT_SUBS_MAX = 200;
const YT_BLOCKS_MAX = 200;
const YT_IMPORT_MAX = 1048576;
const YT_FRISCH = 3 * 3600;      // Kanal-Liste gültig (200 Abos × 3 Durchgänge am Tag = Grenze je Konto)
const YT_PAUSE = 600;            // Pause je defektem Kanal
const YT_ALT = 86400;            // ältere Listen werden nicht mehr ausgegeben
const YT_LOESCHEN = 30 * 86400;  // so alte Listen werden immer gelöscht
const YT_LADEN_KONTO = 600;      // ausgelöste Nachladungen je Konto und Tag
const YT_LADEN_GESAMT = 4000;    // … und für alle zusammen
const YT_LIMIT = 15;             // Videos je Kanal (so viele nennt der kostenlose Kanal-Feed)
const YT_IMPORT_JE_MINUTE = 5;
const YT_JE_ANFRAGE = 6;         // so viele veraltete Kanäle lädt eine Anfrage höchstens nach
const YT_VERWAIST = 7 * 86400;   // Kanal-Listen ohne Abo
const YT_SB_HOST = 'https://sponsor.ajay.app';
/** SponsorBlock-Kategorien (wiki.sponsor.ajay.app/w/Types) => Name */
const YT_SB_CATS = ['sponsor' => 'Sponsor', 'selfpromo' => 'Eigenwerbung', 'interaction' => 'Bitte abonnieren/bewerten', 'intro' => 'Intro', 'outro' => 'Abspann',
    'preview' => 'Vorschau/Rückblick', 'filler' => 'Füllszenen'];

function yt_may(array $G): bool { return !empty($G['member']) && ($G['mode'] ?? '') === 'sfw' && medien_video_on('youtube'); }

/** Nur das echte Besitzerinnen-Konto (kein RootAdmin, nie „Ansicht als Rolle“), ihr Filter aus, kein Not-Aus. */
function yt_unknown_ok(?array $me): bool {
    require_once __DIR__ . '/age18acc.php';
    if ($me === null || !acc18_is_real_owner($me) || medien_owner_filter_on((int)$me['id'])) return false;
    require_once __DIR__ . '/nexusacct.php';
    return !nx_panic_on();
}

/** Name eines Kanals für die Anzeige: ohne Steuerzeichen, nie mit Sperrwörtern (geprüft wird der ungekürzte Name) */
function yt_name(string $s): string {
    $s = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($s)));
    return medien_video_title_ok($s) ? mb_substr($s, 0, 80) : '';
}

// ---------------------------------------------------------------- Einstellungen je Konto

function yt_prefs(int $uid): array {
    $j = json_decode(setting('yt_prefs_' . $uid, ''), true);
    $j = is_array($j) ? $j : [];
    $cats = is_array($j['cats'] ?? null) ? array_values(array_intersect(array_keys(YT_SB_CATS), $j['cats'])) : ['sponsor', 'selfpromo'];
    return ['shorts' => !array_key_exists('shorts', $j) || !empty($j['shorts']), 'sponsor' => !empty($j['sponsor']), 'cats' => $cats, 'autonext' => !empty($j['autonext'])];
}
function yt_prefs_save(int $uid, array $in): array {
    $p = yt_prefs($uid);
    foreach (['shorts', 'sponsor', 'autonext'] as $k) if (isset($in[$k])) $p[$k] = (string)$in[$k] === '1';
    if (isset($in['cats']) && is_string($in['cats'])) $p['cats'] = array_values(array_intersect(array_keys(YT_SB_CATS), explode(',', $in['cats'])));
    set_setting('yt_prefs_' . $uid, json_encode($p));
    return $p;
}

// ---------------------------------------------------------------- Abos

/** @return list<array{id:string,name:string}> */
function yt_subs_list(int $uid): array {
    $st = site_db()->prepare('SELECT s.channel_id, s.name, c.name AS cname FROM yt_subs s LEFT JOIN yt_channels c ON c.channel_id = s.channel_id WHERE s.user_id = ? ORDER BY s.id');
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['id' => (string)$r['channel_id'], 'name' => yt_name((string)$r['name']) ?: yt_name((string)($r['cname'] ?? '')) ?: (yt_name((string)$r['channel_id']) ?: 'Kanal ohne Namen')];
    usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $out;
}
function yt_count(string $table, int $uid): int {
    $st = site_db()->prepare('SELECT COUNT(*) FROM ' . ($table === 'yt_blocks' ? 'yt_blocks' : 'yt_subs') . ' WHERE user_id = ?'); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
/** @return string 'neu' | 'da' | 'voll' */
function yt_sub_add(int $uid, string $channel, string $name = ''): string {
    if ($uid <= 0 || !preg_match(MEDIEN_YT_CH, $channel)) throw new NsfwError('Ungültige Kanal-Kennung.');
    $st = site_db()->prepare('SELECT COUNT(*) FROM yt_subs WHERE user_id = ? AND channel_id = ?'); $st->execute([$uid, $channel]);
    $da = (int)$st->fetchColumn() > 0; $st->closeCursor();
    if ($da) return 'da';
    if (yt_count('yt_subs', $uid) >= YT_SUBS_MAX) return 'voll';
    site_db()->prepare('INSERT OR IGNORE INTO yt_subs (user_id, channel_id, name, created) VALUES (?, ?, ?, ?)')->execute([$uid, $channel, yt_name($name), time()]);
    return 'neu';
}
function yt_sub_del(int $uid, string $channel): void { site_db()->prepare('DELETE FROM yt_subs WHERE user_id = ? AND channel_id = ?')->execute([$uid, $channel]); }
function yt_sub_clear(int $uid): void { site_db()->prepare('DELETE FROM yt_subs WHERE user_id = ?')->execute([$uid]); }

/** Eingabe (UC-Kennung, @handle oder Kanal-Adresse) → [Kennung, Name]. @handle geht nur mit API-Schlüssel im Dienst. */
function yt_resolve(string $in): array {
    $in = trim($in);
    if (preg_match('#^(?:https?://)?(?:(?:www|m)\.)?youtube\.com/(channel/|(?=@))([^/?\#\s]+)(?:[/?\#]\S*)?\z#i', $in, $m)) $in = rawurldecode($m[2]);
    if (preg_match(MEDIEN_YT_CH, $in)) return [$in, ''];
    if (!preg_match('/^@[A-Za-z0-9._-]{3,30}\z/', $in)) throw new NsfwError('Bitte eine Kanal-Kennung (UC…), ein @handle oder eine Kanal-Adresse (youtube.com/channel/UC… bzw. youtube.com/@name) eingeben.');
    if (!medien_video_title_ok($in)) throw new NsfwError('Dieser Kanal ist gesperrt.');
    require_once __DIR__ . '/socialapi.php';
    [$code, $j] = sa_call('/v1/youtube/user/' . rawurlencode($in), [], ['timeout' => 10]);
    if ($code === 501) throw new NsfwError('Für @handle fehlt ein YouTube-Schlüssel – bitte die Kanal-Kennung (UC…) eingeben. Du findest sie auf der Kanalseite unter „Teilen“ → „Kanal-ID kopieren“.');
    if ($code === 404) throw new NsfwError('Diesen Kanal gibt es nicht.');
    $id = (string)($j['item']['id'] ?? '');
    if ($code !== 200 || !preg_match(MEDIEN_YT_CH, $id)) throw new NsfwError('YouTube ist gerade nicht erreichbar – oder die Kanal-Kennung (UC…) eingeben.');
    return [$id, (string)($j['item']['name'] ?? '')];
}

/**
 * Import: Google-Takeout subscriptions.csv (Spalte 1 Kanal-ID, 3 Titel; Kopfzeile in jeder Sprache) oder OPML.
 * OPML wird nur als Zeichenkette gelesen (kein XML-Parser, keine DTD/Entitäten, kein Netz); mit <!DOCTYPE/<!ENTITY wird abgelehnt.
 */
function yt_import(int $uid, string $text): array {
    if (strlen($text) > YT_IMPORT_MAX) throw new NsfwError('Die Datei ist zu groß (höchstens 1 MB).');
    if (str_starts_with($text, "\xEF\xBB\xBF")) $text = substr($text, 3);
    if (trim($text) === '' || strpos($text, "\0") !== false || !mb_check_encoding($text, 'UTF-8')) throw new NsfwError('Die Datei ist leer oder kein UTF-8-Text.');
    $list = []; $bad = 0;
    if (ltrim($text)[0] === '<') {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $text) || !preg_match('/<opml[\s>]/i', $text)) throw new NsfwError('Das ist keine gültige OPML-Datei (DTD und Entitäten sind nicht erlaubt).');
        // ohne „<“ in beiden Teilen: jeder Versuch endet spätestens am nächsten Tag (sonst quadratisch bei kaputten Dateien)
        preg_match_all('/<outline\b((?:[^<>"\']++|"[^<"]*+"|\'[^<\']*+\')*+)>/i', $text, $m);
        foreach ($m[1] as $attrs) {
            $a = [];
            if (strlen($attrs) > 8192) { $bad++; continue; }
            preg_match_all('/(?<![A-Za-z])([A-Za-z]++)\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/', $attrs, $am, PREG_SET_ORDER);
            foreach ($am as $x) $a[strtolower($x[1])] = html_entity_decode($x[2] !== '' ? $x[2] : ($x[3] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
            if (!isset($a['xmlurl'])) continue;   // Ordner
            if (preg_match('#^https?://(?:www\.)?youtube\.com/feeds/videos\.xml\?channel_id=(UC[A-Za-z0-9_-]{22})\z#', $a['xmlurl'], $u)) $list[] = [$u[1], $a['title'] ?? $a['text'] ?? ''];
            else $bad++;
        }
    } else {
        $first = true;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (trim($line) === '') continue;
            $c = str_getcsv($line, ',', '"', '');
            $id = trim((string)($c[0] ?? ''));
            if (preg_match(MEDIEN_YT_CH, $id)) $list[] = [$id, (string)($c[2] ?? '')];
            elseif (!$first) $bad++;
            $first = false;
        }
    }
    if (!$list && !$bad) throw new NsfwError('Keine Kanäle gefunden – erwartet wird subscriptions.csv (Google Takeout) oder OPML.');
    if ($uid <= 0) throw new NsfwError('Unbekanntes Konto.');
    $want = [];
    foreach ($list as [$id, $name]) $want += [$id => $name];   // erst eindeutige Kennungen sammeln
    $db = site_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT channel_id FROM yt_subs WHERE user_id = ?'); $st->execute([$uid]);
        $have = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
        $new = array_diff_key($want, $have);
        $take = array_slice($new, 0, max(0, YT_SUBS_MAX - count($have)), true);   // voll ⇒ Schluss, kein Weiterprobieren
        $ins = $db->prepare('INSERT OR IGNORE INTO yt_subs (user_id, channel_id, name, created) VALUES (?, ?, ?, ?)');
        foreach ($take as $id => $name) $ins->execute([$uid, (string)$id, yt_name($name), time()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return ['neu' => count($take), 'da' => count($list) - count($new), 'ungueltig' => $bad, 'voll' => count($new) - count($take)];
}
function yt_opml(int $uid): string {
    $x = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<opml version="2.0">' . "\n" . '<head><title>GhostMedia – YouTube-Abos</title></head>' . "\n<body>\n";
    foreach (yt_subs_list($uid) as $s) $o .= '<outline type="rss" text="' . $x($s['name']) . '" title="' . $x($s['name']) . '" xmlUrl="https://www.youtube.com/feeds/videos.xml?channel_id=' . $x($s['id']) . '"/>' . "\n";
    return $o . "</body>\n</opml>\n";
}

// ---------------------------------------------------------------- Sperrliste

function yt_blocks(int $uid): array {
    $st = site_db()->prepare('SELECT id, kind, value, label FROM yt_blocks WHERE user_id = ? ORDER BY id'); $st->execute([$uid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'value' => (string)$r['value'], 'label' => (string)$r['label']], $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Text → „ wort wort “ (ohne Groß/Klein), für den Vergleich ganzer Wörter und Wortfolgen */
function yt_words(string $s): string {
    $s = mb_convert_case(mb_scrub($s), MB_CASE_FOLD, 'UTF-8');
    return ' ' . trim((string)preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $s)) . ' ';
}
function yt_block_add(int $uid, string $kind, string $value, string $label = ''): void {
    if ($kind === 'channel') {
        if (!preg_match(MEDIEN_YT_CH, $value)) throw new NsfwError('Ungültige Kanal-Kennung.');
        $label = yt_name($label);
    } elseif ($kind === 'word') {
        $value = trim((string)preg_replace('/\s+/u', ' ', mb_scrub($value)));
        if (mb_strlen($value) < 2 || mb_strlen($value) > 60 || trim(yt_words($value)) === '') throw new NsfwError('Stichwörter haben 2 bis 60 Zeichen und mindestens einen Buchstaben oder eine Ziffer.');
        $value = mb_strtolower($value); $label = '';
    } else throw new NsfwError('Unbekannte Art.');
    if ($uid <= 0) return;
    foreach (yt_blocks($uid) as $b) if ($b['kind'] === $kind && $b['value'] === $value) return;
    if (yt_count('yt_blocks', $uid) >= YT_BLOCKS_MAX) throw new NsfwError('Die Sperrliste ist voll (höchstens ' . YT_BLOCKS_MAX . ').');
    site_db()->prepare('INSERT OR IGNORE INTO yt_blocks (user_id, kind, value, label, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $kind, $value, $label, time()]);
}
function yt_block_del(int $uid, int $id): void { site_db()->prepare('DELETE FROM yt_blocks WHERE user_id = ? AND id = ?')->execute([$uid, $id]); }

/** Filter eines Kontos: fn(channel, title, author, short) → ausblenden? */
function yt_hider(int $uid): Closure {
    $ch = []; $words = [];
    foreach (yt_blocks($uid) as $b) if ($b['kind'] === 'channel') $ch[$b['value']] = true; else $words[] = yt_words($b['value']);
    $shorts = yt_prefs($uid)['shorts'];
    return function (string $channel, string $title, string $author, ?bool $short) use ($ch, $words, $shorts): bool {
        if ($shorts && $short === true) return true;
        if ($channel !== '' && isset($ch[$channel])) return true;
        if (!$words) return false;
        $t = yt_words($title); $a = yt_words($author);
        foreach ($words as $w) if (str_contains($t, $w) || str_contains($a, $w)) return true;
        return false;
    };
}
/** Sperrliste und Shorts auf fertige Beiträge anwenden → [Beiträge, Zahl der Ausgeblendeten] */
function yt_hide(array $posts, int $uid): array {
    $hide = yt_hider($uid);
    $out = array_values(array_filter($posts, fn($p) => !$hide((string)($p['channel'] ?? ''), (string)($p['title'] ?? ''), (string)(((array)($p['artists'] ?? []))[0] ?? ''), $p['short'] ?? null)));
    return [$out, count($posts) - count($out)];
}

// ---------------------------------------------------------------- Kanal-Zwischenspeicher + Abo-Ansicht

/** @return array<string,array> Kennung => Zeile aus yt_channels */
function yt_channel_rows(array $ids): array {
    if (!$ids) return [];
    $st = site_db()->prepare('SELECT * FROM yt_channels WHERE channel_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
    $st->execute(array_values($ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['channel_id']] = $r;
    return $out;
}
function yt_stale(?array $r): bool {
    return $r === null || ((int)$r['fetched_at'] <= time() - YT_FRISCH && (int)$r['fail_at'] <= time() - YT_PAUSE);
}
/**
 * Tageszähler der ausgelösten Nachladungen und Kanal-Abrufe über das Suchfeld (je Konto – alle Gäste zusammen als Konto 0 – und gesamt; data/medien, gesperrt – zählt auch bei gleichzeitigen Anfragen).
 * $n = 1 verbucht (nur wenn beide Grenzen es zulassen), $n = -1 bucht zurück. → '' | 'konto' | 'gesamt'
 */
function yt_quota(int $uid, int $n): string {
    $h = @fopen(medien_cache_dir() . '/yt_quota.json', 'c+');
    if (!$h) return 'gesamt';   // nicht zählbar ⇒ nicht nachladen
    flock($h, LOCK_EX);
    $d = json_decode((string)stream_get_contents($h), true);
    if (!is_array($d) || ($d['d'] ?? '') !== date('Y-m-d')) $d = ['d' => date('Y-m-d'), 'all' => 0, 'u' => []];
    $mine = (int)($d['u'][$uid] ?? 0);
    $over = $n <= 0 ? '' : ($mine >= YT_LADEN_KONTO ? 'konto' : ((int)$d['all'] >= YT_LADEN_GESAMT ? 'gesamt' : ''));
    if ($over === '') {
        $d['u'][$uid] = max(0, $mine + $n);
        $d['all'] = max(0, (int)$d['all'] + $n);
        ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d));
    }
    flock($h, LOCK_UN); fclose($h);
    return $over;
}
/**
 * Veraltete Kanäle nachladen (höchstens YT_JE_ANFRAGE und rund 20 s).
 * → ['offen' => noch veraltet, 'bremse' => '' | 'kurz' | 'tag' (YouTube-Tageskontingent) | 'dienst' (eigener Dienst gestört), 'limit' => '' | 'konto' | 'gesamt']
 */
function yt_refresh(array $ids, int $uid): array {
    require_once __DIR__ . '/socialapi.php';
    $rows = yt_channel_rows($ids);
    $stale = array_values(array_filter($ids, fn($i) => yt_stale($rows[$i] ?? null)));
    // zuletzt an einer Störung hängen geblieben ⇒ ans Ende (nicht als defekt markiert, blockiert aber die anderen nicht)
    $hing = fn(string $i): int => medien_cache_get('yt-hing|' . $i, 120) !== null ? 1 : 0;
    usort($stale, fn($a, $b) => [$hing($a), (int)($rows[$a]['fetched_at'] ?? 0)] <=> [$hing($b), (int)($rows[$b]['fetched_at'] ?? 0)]);
    $done = 0; $bremse = ''; $limit = ''; $t0 = time();
    foreach ($stale as $id) {
        if ($done >= YT_JE_ANFRAGE || time() - $t0 >= 20) break;
        if (!preg_match(MEDIEN_YT_CH, $id)) continue;
        if (($limit = yt_quota($uid, 1)) !== '') break;
        [$code, $j] = sa_call('/v1/youtube/feed/' . $id, ['limit' => YT_LIMIT], ['timeout' => 8]);
        // Bremse, Kontingent oder Störung des eigenen Dienstes: Schleife abbrechen und nichts dem Kanal anlasten
        if (in_array($code, [0, 429, 502, 503, 504], true)) {
            yt_quota($uid, -1);
            $bremse = $code === 429 ? (($j['error']['code'] ?? '') === 'budget_exhausted' ? 'tag' : 'kurz') : ($code === 503 ? 'kurz' : 'dienst');
            if ($bremse === 'dienst') medien_cache_set('yt-hing|' . $id, ['t' => time()]);
            break;
        }
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) {
            site_db()->prepare('INSERT INTO yt_channels (channel_id, fail_at) VALUES (?, ?) ON CONFLICT(channel_id) DO UPDATE SET fail_at = excluded.fail_at')->execute([$id, time()]);
        } else {
            $items = []; $name = '';
            foreach (array_slice($j['items'], 0, YT_LIMIT) as $it) {
                if (($r = medien_youtube_raw($it)) === null || $r['nsfw'] === true) continue;
                $r['channel'] = $id;   // Kennung des abgefragten Kanals, nicht die Angabe im Beitrag
                $items[] = $r; $name = $name ?: $r['author'];
            }
            site_db()->prepare('INSERT INTO yt_channels (channel_id, name, items, fetched_at, fail_at) VALUES (?, ?, ?, ?, 0) ON CONFLICT(channel_id) DO UPDATE SET name = excluded.name, items = excluded.items, fetched_at = excluded.fetched_at, fail_at = 0')
                ->execute([$id, yt_name($name), json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), time()]);
        }
        $done++;
    }
    return ['offen' => max(0, count($stale) - $done), 'bremse' => $bremse, 'limit' => $limit];
}
/** Aufräumen (Aufgabe „cleanup“, cron.php – auch bei abgeschalteter Quelle): verwaiste Listen nach 7 Tagen, alle Listen nach 30 Tagen */
function yt_sweep(): int {
    $now = time();
    $st = site_db()->prepare('DELETE FROM yt_channels WHERE (fetched_at > 0 AND fetched_at < ?) OR (fetched_at < ? AND fail_at < ? AND channel_id NOT IN (SELECT channel_id FROM yt_subs))');
    $st->execute([$now - YT_LOESCHEN, $now - YT_VERWAIST, $now - YT_VERWAIST]);
    return $st->rowCount();
}
/** Klartext, warum nicht (weiter) nachgeladen wird – '' wenn nichts zu sagen ist */
function yt_hinweis(array $st): string {
    if ($st['limit'] === 'konto') return 'Für heute sind deine Nachladungen aufgebraucht (' . YT_LADEN_KONTO . ') – du siehst den letzten Stand.';
    if ($st['limit'] === 'gesamt') return 'Für heute ist die gemeinsame Grenze für Nachladungen erreicht – du siehst den letzten Stand.';
    if ($st['bremse'] === 'tag') return 'Das YouTube-Tageskontingent ist aufgebraucht – du siehst den letzten Stand.';
    if ($st['bremse'] === 'kurz') return 'YouTube bremst gerade kurz – es geht gleich weiter.';
    if ($st['bremse'] === 'dienst') return 'Der Dienst für YouTube antwortet gerade nicht – du siehst den letzten Stand.';
    return '';
}
/** Abo-Ansicht: neueste Videos aller (oder eines eigenen) Kanals, nach Datum gemischt. $refresh = false: nur Zwischenspeicher (Vorschau). */
function yt_feed(?array $me, string $channel, int $limit, bool $refresh = true, bool $kurz = false): array {
    $uid = (int)($me['id'] ?? 0);
    $subs = yt_subs_list($uid);
    $ids = array_column($subs, 'id');
    if ($channel !== '' && !in_array($channel, $ids, true)) throw new NsfwError('Diesen Kanal hast du nicht abonniert.');
    $want = $channel !== '' ? [$channel] : $ids;
    $st = ['offen' => 0, 'bremse' => '', 'limit' => ''];
    if ($refresh && !$kurz) $st = yt_refresh($want, $uid);
    elseif ($refresh) { $r = yt_channel_rows($want); $st = ['offen' => count(array_filter($want, fn($i) => yt_stale($r[$i] ?? null))), 'bremse' => 'kurz', 'limit' => '']; }   // eigene Bremse je IP
    $rows = yt_channel_rows($want);
    $unknown = yt_unknown_ok($me);
    $hide = yt_hider($uid);
    $all = []; $hidden = 0; $seen = []; $old = [];
    foreach ($want as $id) {
        $at = (int)($rows[$id]['fetched_at'] ?? 0);
        if ($at > 0 && $at < time() - YT_ALT) { $old[$id] = true; continue; }   // nicht aktuell ⇒ nichts davon zeigen
        foreach ((array)json_decode((string)($rows[$id]['items'] ?? ''), true) as $r) {
            if (!is_array($r) || isset($seen[$r['id'] ?? '']) || !medien_youtube_age_ok($r, $unknown) || !medien_video_title_ok((string)$r['title']) || !medien_video_title_ok((string)$r['author'])) continue;
            if ($hide($id, (string)$r['title'], (string)$r['author'], $r['short'] ?? null)) { $hidden++; continue; }
            $seen[$r['id']] = true;
            $all[] = $r + ['ts' => (int)strtotime((string)$r['created'])];
        }
    }
    usort($all, fn($a, $b) => [$b['ts'], $b['id']] <=> [$a['ts'], $a['id']]);
    $limit = max(1, min(600, $limit));
    $favs = array_flip(array_column(medien_sfw_favs($uid, $me), 'key'));
    $page = [];
    foreach (array_slice($all, 0, $limit) as $r) $page[] = medien_youtube_post($r) + (medien_youtube_age_ok($r) ? [] : ['unrated' => true]);
    $names = array_column($subs, 'name', 'id');
    return ['posts' => medien_sfw_filter($page, $favs), 'more' => count($all) > $limit, 'hidden' => $hidden, 'offen' => $st['offen'], 'bremse' => $st['bremse'], 'limit' => $st['limit'],
        'hinweis' => yt_hinweis($st), 'total' => count($want),
        'channels' => array_map(fn($s) => ['id' => $s['id'], 'name' => $names[$s['id']], 'fail' => (int)($rows[$s['id']]['fail_at'] ?? 0) > time() - YT_PAUSE, 'alt' => isset($old[$s['id']])], $subs)];
}

// ---------------------------------------------------------------- SponsorBlock

/**
 * Überspring-Stellen eines Videos (alle Kategorien). Der Dienst bekommt nur die ersten 5 Zeichen der SHA-256-Prüfsumme und antwortet mit
 * allen passenden Videos; zwischengespeichert (6 h, auch leer) wird nach genau diesem Anfang, ausgegeben nur die exakt passende videoID.
 * $fetch = false: nur Zwischenspeicher („Ansicht als Rolle“). Höchstens 30 Abrufe je Minute und Konto; 429/5xx/Ausfall ⇒ 5 Minuten Pause
 * für alle. In jedem dieser Fälle []: das Video läuft normal.
 * @return list<array{0:float,1:float,2:string}>
 */
function yt_segments(string $vid, int $uid = 0, bool $fetch = true): array {
    if (!preg_match(MEDIEN_YT_VID, $vid)) return [];
    $pre = substr(hash('sha256', $vid), 0, 5);
    $pick = fn(array $all) => array_map(fn($x) => [(float)$x[0], (float)$x[1], (string)$x[2]], (array)($all[$vid] ?? []));
    if (($c = medien_cache_get('sbp|' . $pre, 21600)) !== null && is_array($c['v'] ?? null)) return $pick($c['v']);
    if (!$fetch || medien_cache_get('sb-pause', 300) !== null) return [];
    require_once __DIR__ . '/nexuswarn.php';
    if (nw_rate_over('yt-sb|' . $uid, 30)) return [];
    require_once __DIR__ . '/../core/netguard.php';
    $url = YT_SB_HOST . '/api/skipSegments/' . $pre . '?categories=' . rawurlencode(json_encode(array_keys(YT_SB_CATS))) . '&actionTypes=' . rawurlencode('["skip"]');
    $r = net_fetch($url, ['headers' => ['Accept: application/json'], 'timeout' => 6, 'connect' => 4, 'redirects' => 0, 'max' => 2 * 1048576]);
    $j = (int)$r['code'] === 200 ? json_decode((string)$r['body'], true) : null;
    if ((int)$r['code'] !== 404 && !is_array($j)) { medien_cache_set('sb-pause', ['t' => time()]); return []; }
    $all = [];
    foreach (is_array($j) ? $j : [] as $v) {
        $id = is_array($v) ? ($v['videoID'] ?? null) : null;
        if (!is_string($id) || !preg_match(MEDIEN_YT_VID, $id)) continue;
        foreach ((array)($v['segments'] ?? []) as $s) {
            $g = is_array($s) ? ($s['segment'] ?? null) : null;
            if (!is_array($g) || count($g) !== 2 || !isset($g[0], $g[1]) || !(is_int($g[0]) || is_float($g[0])) || !(is_int($g[1]) || is_float($g[1]))) continue;
            if (!is_finite((float)$g[0]) || !is_finite((float)$g[1]) || $g[0] < 0 || $g[1] <= $g[0] || $g[1] > 86400) continue;
            $cat = $s['category'] ?? null;
            if (!is_string($cat) || !isset(YT_SB_CATS[$cat]) || ($s['actionType'] ?? 'skip') !== 'skip') continue;
            if (count($all[$id] ?? []) >= 100) break;
            $all[$id][] = [(float)$g[0], (float)$g[1], $cat];
        }
        if (isset($all[$id])) usort($all[$id], fn($a, $b) => $a[0] <=> $b[0]);
    }
    medien_cache_set('sbp|' . $pre, ['v' => $all]);
    return $pick($all);
}
/** Überlappende und aneinanderstoßende Stellen zu einem Bereich zusammenfassen („Rückgängig“ gilt dann für das Ganze); $s nach Anfang sortiert */
function yt_segments_merge(array $s): array {
    $out = [];
    foreach ($s as $x) {
        $n = count($out) - 1;
        if ($n >= 0 && $x[0] <= $out[$n][1] + 0.1) $out[$n][1] = max($out[$n][1], $x[1]);
        else $out[] = $x;
    }
    return $out;
}

// ---------------------------------------------------------------- Aktionen (aus medien.php: angemeldet, CSRF, SFW-Modus)

/** null = keine Aktion von hier (oder Quelle aus) – dann wie jede unbekannte Aktion */
function yt_api(?array $me, array $G, string $act, array $in): ?array {
    if (!medien_video_on('youtube') || ($G['mode'] ?? '') !== 'sfw') return null;
    if (empty($G['member'])) throw new NsfwError('Dafür fehlt deiner Rolle das Recht „Medien“.');
    $uid = (int)$G['uid'];
    $str = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $kurz = in_array($act, ['yt_feed', 'yt_segmente', 'yt_sub_add', 'yt_export', 'yt_block_add'], true) && medien_rate_over('yt', false);
    if ($kurz && !in_array($act, ['yt_feed', 'yt_segmente'], true)) throw new NsfwError('Zu viele Anfragen – bitte kurz warten.');
    $lists = fn() => ['subs' => yt_subs_list($uid), 'blocks' => yt_blocks($uid)];
    switch ($act) {
        case 'yt_list': return $lists() + ['prefs' => yt_prefs($uid)];
        case 'yt_feed': return yt_feed($me, $str('channel'), (int)($str('limit') ?: 40), empty($me['preview']), $kurz);   // gebremst: letzter Stand, der Browser fragt später nach
        case 'yt_sub_add':
            [$id, $name] = $str('channel') !== '' ? [$str('channel'), $str('name')] : yt_resolve($str('input'));
            $r = yt_sub_add($uid, $id, $name);
            if ($r === 'voll') throw new NsfwError('Höchstens ' . YT_SUBS_MAX . ' Abos je Konto.');
            return $lists() + ['msg' => $r === 'neu' ? 'Kanal abonniert.' : 'Diesen Kanal hast du schon abonniert.'];
        case 'yt_sub_del': yt_sub_del($uid, $str('channel')); return $lists() + ['msg' => 'Abo entfernt.'];
        case 'yt_sub_clear':
            if ($str('confirm') !== '1') throw new NsfwError('Bitte bestätigen.');
            yt_sub_clear($uid);
            return $lists() + ['msg' => 'Alle Abos gelöscht.'];
        case 'yt_import':
            require_once __DIR__ . '/nexuswarn.php';
            if (nw_rate_over('yt-import|' . $uid, YT_IMPORT_JE_MINUTE)) throw new NsfwError('Höchstens ' . YT_IMPORT_JE_MINUTE . ' Importe je Minute – bitte kurz warten.');
            $r = yt_import($uid, $str('text'));
            return $lists() + ['msg' => $r['neu'] . ' neu, ' . $r['da'] . ' schon da, ' . $r['ungueltig'] . ' ungültig' . ($r['voll'] ? ', ' . $r['voll'] . ' über der Grenze von ' . YT_SUBS_MAX : '') . '.', 'result' => $r];
        case 'yt_export': return ['opml' => yt_opml($uid)];
        case 'yt_block_add':
            yt_block_add($uid, $str('kind'), $str('value'), $str('label'));
            return $lists() + ['msg' => $str('kind') === 'channel' ? 'Kanal ausgeblendet.' : 'Stichwort gesperrt.'];
        case 'yt_block_del': yt_block_del($uid, (int)$str('id')); return $lists() + ['msg' => 'Aus der Sperrliste entfernt.'];
        case 'yt_prefs': return ['prefs' => yt_prefs_save($uid, $in), 'msg' => 'Gespeichert.'];
        case 'yt_segmente':
            $p = yt_prefs($uid);
            if (!$p['sponsor'] || !$p['cats']) return ['segments' => []];
            $s = yt_segments($str('id'), $uid, empty($me['preview']) && !$kurz);
            return ['segments' => yt_segments_merge(array_values(array_filter($s, fn($x) => in_array($x[2], $p['cats'], true))))];
    }
    return null;
}

/** Datenauskunft */
function yt_export_user(int $uid): array {
    $st = site_db()->prepare('SELECT channel_id, name, created FROM yt_subs WHERE user_id = ? ORDER BY id'); $st->execute([$uid]);
    $subs = array_map(fn($r) => ['kanal' => $r['channel_id'], 'name' => $r['name'], 'seit' => date('c', (int)$r['created'])], $st->fetchAll(PDO::FETCH_ASSOC));
    $blocks = array_map(fn($b) => ['art' => $b['kind'] === 'channel' ? 'Kanal' : 'Stichwort', 'wert' => $b['value'], 'name' => $b['label']], yt_blocks($uid));
    $prefs = setting('yt_prefs_' . $uid, '') !== '' ? yt_prefs($uid) : null;
    return array_filter(['abos' => $subs, 'sperrliste' => $blocks, 'einstellungen' => $prefs]);
}

// ---------------------------------------------------------------- Seite

/** Daten für assets/js/medien-yt.js (nur für Mitglieder ausgeben) */
function yt_page_data(int $uid): array {
    return ['prefs' => yt_prefs($uid), 'subs' => array_column(yt_subs_list($uid), 'id'), 'cats' => YT_SB_CATS];
}
function yt_panes_html(): string {
    return '<div data-pane="ytsubs" class="cm-grid" hidden><section class="cm-card sz-xl" aria-labelledby="ytSubsT"><h2 id="ytSubsT">Neues aus deinen Abos</h2>'
        . '<div class="md-search"><label class="md-f md-q"><span>Kanal</span><select id="ytChan"><option value="">Alle Kanäle</option></select></label>'
        . '<button type="button" class="btn btn-gold" id="ytReload">Aktualisieren</button></div>'
        . '<div class="yt-load" id="ytLoad" hidden><progress id="ytProg" max="1" value="0" aria-label="Kanäle werden geladen"></progress><span class="muted small" id="ytProgT"></span></div>'
        . '<p class="muted small" id="ytInfo" aria-live="polite"></p><div id="mdSubs" class="md-grid"></div>'
        . '<div class="md-more"><button type="button" class="btn" id="ytMore" hidden>Mehr laden</button></div></section></div>'
        . '<div data-pane="ythist" class="cm-grid" hidden><section class="cm-card sz-xl" aria-labelledby="ytHistT"><h2 id="ytHistT">Verlauf auf diesem Gerät</h2>'
        . '<p class="muted small" id="ytHistInfo"></p><div id="mdHist" class="md-grid"></div>'
        . '<div class="md-more"><button type="button" class="btn btn-sm" id="ytHistClear" hidden>Verlauf löschen</button></div></section></div>';
}
function yt_settings_html(int $uid): string {
    $p = yt_prefs($uid);
    $cb = fn(string $id, string $label, bool $on, string $attr = '') => '<label class="cm-check"><input type="checkbox" id="' . $id . '"' . $attr . ($on ? ' checked' : '') . '> ' . e($label) . '</label>';
    $cats = '';
    foreach (YT_SB_CATS as $k => $n) $cats .= $cb('ytCat_' . $k, $n, in_array($k, $p['cats'], true), ' data-ytcat="' . $k . '"');
    return '<section class="cm-card sz-m yt-card" aria-labelledby="ytSetT"><h2 id="ytSetT">YouTube</h2>'
        . '<p class="muted small">YouTube ist ein US-Anbieter (Google, US CLOUD Act). Abos und Sperrliste liegen nur auf unserem Server; es gibt kein Google-Login und nichts wird an YouTube gemeldet. Vorschaubilder kommen über unseren Server. Erst wenn du ein Video einbettest, verbindet sich dein Browser mit Google.</p>'
        . $cb('ytShorts', 'Shorts ausblenden', $p['shorts'], ' data-ytpref="shorts"')
        . $cb('ytNext', 'Am Ende das nächste Video abspielen', $p['autonext'], ' data-ytpref="autonext"')
        . '<label class="cm-check"><input type="checkbox" id="ytHist"> Verlauf auf diesem Gerät merken</label>'
        . '<p class="muted small">Der Verlauf bleibt nur in diesem Browser und wird beim Ausschalten gelöscht.</p>'
        . $cb('ytSb', 'Sponsoren-Stellen überspringen (SponsorBlock)', $p['sponsor'], ' data-ytpref="sponsor"')
        . '<fieldset class="yt-cats" id="ytCats"' . ($p['sponsor'] ? '' : ' disabled') . '><legend class="small">Was überspringen?</legend>' . $cats . '</fieldset>'
        . '<p class="muted small">Unser Server fragt SponsorBlock nur mit einem kurzen Prüfsummen-Anfang – der Dienst erfährt weder das Video noch dich.<br>'
        . 'Nutzt SponsorBlock-Daten von <a href="https://sponsor.ajay.app/" target="_blank" rel="noopener noreferrer">https://sponsor.ajay.app/</a> (<a href="https://creativecommons.org/licenses/by-nc-sa/4.0/" target="_blank" rel="noopener noreferrer">CC BY-NC-SA 4.0</a>)<br>'
        . 'Der Dienst läuft hinter Cloudflare (US-Anbieter, US CLOUD Act). Darum ist die Funktion zu Beginn aus.</p></section>'
        . '<section class="cm-card sz-m yt-card" aria-labelledby="ytAboT"><h2 id="ytAboT">YouTube-Abos</h2>'
        . '<form class="yt-row" id="ytAdd"><label class="md-f md-q"><span>Kanal-Kennung (UC…), @handle oder Adresse</span><input type="text" name="input" maxlength="200" autocomplete="off" required></label><button type="submit" class="btn btn-sm btn-gold">Abonnieren</button></form>'
        . '<div class="yt-row"><label class="md-f md-q"><span>Importieren: subscriptions.csv (Google Takeout) oder OPML, höchstens 1 MB</span><input type="file" id="ytFile" accept=".csv,.opml,.xml,text/csv,text/xml"></label></div>'
        . '<div class="yt-row"><button type="button" class="btn btn-sm" id="ytExport">Als OPML exportieren</button><button type="button" class="btn btn-sm" id="ytClear">Alle Abos löschen</button></div>'
        . '<ul class="yt-list" id="ytSubList" aria-label="Abonnierte Kanäle"></ul></section>'
        . '<section class="cm-card sz-m yt-card" aria-labelledby="ytBlockT"><h2 id="ytBlockT">YouTube-Sperrliste</h2>'
        . '<p class="muted small">Gesperrte Kanäle und Stichwörter verschwinden aus Suche, empfohlenen Kanälen und Abos. Stichwörter zählen als ganze Wörter, Groß und klein ist egal.</p>'
        . '<form class="yt-row" id="ytWord"><label class="md-f md-q"><span>Stichwort sperren</span><input type="text" name="value" minlength="2" maxlength="60" autocomplete="off" required></label><button type="submit" class="btn btn-sm">Sperren</button></form>'
        . '<ul class="yt-list" id="ytBlockList" aria-label="Sperrliste"></ul></section>';
}
