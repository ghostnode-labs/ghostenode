<?php
/**
 * 🧩 Avatar-Basen & ⭐ Meine Favoriten (avatarbasen.php)
 *
 *  - Favoriten (angemeldet): Produkt-Link von Jinxxy, Gumroad oder Booth einfügen → UNSER Server lädt die öffentliche Produktseite
 *    (nur diese Shop-Domains, jede Weiterleitung neu geprüft, keine internen Adressen, höchstens 1 MB, Zeitlimit, ohne Cookies)
 *    und liest nur OpenGraph-Meta und schema.org-JSON-LD (Product/Offer): Name, Beschreibung, Bild, Preis, Währung, Shop/Creator.
 *    Nutzereigene Angaben (Notiz, Kategorie, Plattform, Features, Tags, Wunschliste/gekauft, Sterne) liegen getrennt in ab_favs.
 *    Mehrere Listen je Konto, standardmäßig privat; optional per zufälligem Link teilen (nur die Einträge, keine Kontodaten).
 *  - Produktdaten je URL nur einmal (ab_products, normalisierte URL); Preis-Aktualisierung per Knopf oder Aufgabe „avatarbasen“
 *    (höchstens 1× am Tag je Produkt), Preisänderung wird angezeigt (alt → neu).
 *  - Community-Datenbank (ab_bases): aus Favoriten vorschlagen → pending → Moderation (Recht avatarbases.moderate);
 *    ab 3 Meldungen zurück in die Prüfung. Moderatoren: JSON-Import/-Export (ghostnode-avatarbases-v1), rückgängig machbar.
 *  - Jugendfrei: 18+-Begriffe in Titel/Beschreibung/Tags, Adult-Kennzeichen oder eine Altersabfrage-Seite → nicht übernommen.
 *  - Keine fremden API-Schlüssel: es gibt keinen Shop-API-Zugang, nur öffentliche Seiten.
 * Ansatz für das Auslesen: OpenGraph-Protokoll (ogp.me) und schema.org/Product – eigene Umsetzung, keine fremde Bibliothek.
 * Tabellen in der Site-Datenbank (SQLite oder MySQL über die Db-Übersetzung), angelegt/migriert über ab_schema() (additiv).
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/netguard.php';

const AB_SCHEMA = '2';
/** Shops: Seiten-Domains (Domain selbst + Subdomains) und erlaubte Bild-Hosts (aus echten Produktseiten abgelesen, 2026-12-12) */
const AB_STORES = [
    'jinxxy'  => ['label' => 'Jinxxy',  'pages' => ['jinxxy.com'],  'img' => ['jinxxy-cdn.com', 'jinxxy.com']],
    'gumroad' => ['label' => 'Gumroad', 'pages' => ['gumroad.com'], 'img' => ['public-files.gumroad.com', 'static-2.gumroad.com', 'assets.gumroad.com']],
    'booth'   => ['label' => 'Booth',   'pages' => ['booth.pm'],    'img' => ['booth.pximg.net']],
];
const AB_STORE_OTHER = 'other';   // nur über den JSON-Import der Moderation (beliebige https-Adresse, keine Abrufe)
const AB_CATS = ['furry' => '🦊 Furry', 'kemono' => '🐾 Kemono', 'mensch' => '🧑 Mensch', 'roboter' => '🤖 Roboter', 'fantasy' => '🧚 Fantasy', 'sonstiges' => '✨ Sonstiges'];
const AB_PLATFORMS = ['pc' => 'PC', 'quest' => 'Quest', 'beide' => 'PC + Quest', 'unbekannt' => 'unbekannt'];
const AB_PERF = ['excellent' => 'Excellent', 'good' => 'Good', 'medium' => 'Medium', 'poor' => 'Poor', 'verypoor' => 'Very Poor'];
const AB_FEATURES = ['physbones' => 'Phys Bones', 'facetracking' => 'Face Tracking', 'eyetracking' => 'Eye Tracking', 'toggles' => 'Toggles',
    'customizer' => 'Customizer / Swaycraft-frei', 'questversion' => 'Quest-Version', 'contacts' => 'Avatar-Dynamics-Contacts', 'digits' => 'Zehen / Finger', 'gogoloco' => 'GoGo Loco kompatibel'];
const AB_STATES = ['wish' => '💭 Wunschliste', 'bought' => '✅ gekauft'];
const AB_STATUS = ['pending' => 'wird geprüft', 'approved' => 'freigegeben', 'rejected' => 'abgelehnt', 'hidden' => 'ausgeblendet'];
const AB_REPORT = ['wrong' => 'Falsche Angaben', 'dead' => 'Link geht nicht', 'nsfw' => '18+-Inhalt', 'spam' => 'Spam / Werbung', 'other' => 'Sonstiges'];
/** feste 18+-Begriffe (ganze Wörter, Kleinbuchstaben) – Treffer → nicht übernommen */
const AB_NSFW_TERMS = ['nsfw', 'nsfl', '18+', 'r18', 'r18+', 'r 18', 'r 18+', '18 only', 'adult', 'adults', 'sps', 'dps', 'lewd', 'lewds', 'nude', 'nudes', 'nudity', 'naked', 'porn', 'porno',
    'hentai', 'xxx', 'explicit', 'erp', 'sex', 'sexy', 'sexual', 'genitals', 'genital', 'penis', 'vagina', 'pussy', 'futa', 'futanari', 'uncensored', 'ecchi', 'fetish', 'kink', 'kinky', 'mature content', 'mature'];
/** Teilwort-Suche (CJK schreibt ohne Leerzeichen; zusammengezogene Schreibweisen wie „N S F W“) */
const AB_NSFW_SUBSTR = ['nsfw', 'porn', 'hentai', 'r18', '18禁', '成人向け', '成人向', 'アダルト', 'エロ', '18歳以上', '成年向け', 'r指定'];
const AB_FETCH_MAX = 1048576;   // Produktseite höchstens 1 MB
const AB_IMG_MAX = 3145728;     // Bild höchstens 3 MB
const AB_IMG_SIDE = 800;
const AB_DESC_MAX = 1000;
const AB_BULK_MAX = 50;
const AB_FETCH_PER_HOUR = 120;  // echte Seitenabrufe je Konto und Stunde
const AB_SUGGEST_PER_DAY = 20;
const AB_IMPORT_PER_HOUR = 10;  // Sammel-/JSON-Importe je Konto und Stunde
const AB_AUTOPENDING = 3;
const AB_REFRESH_AFTER = 86400; // Preis höchstens 1× am Tag neu holen
const AB_TASK_BATCH = 40;
const AB_MAX_LISTS = 20;
const AB_MAX_FAVS = 1000;
const AB_IMPORT_BUDGET = 75;    // Sekunden je Sammel-/JSON-Import, Rest „später erneut“
const AB_IMPORT_SLOTS = 2;      // gleichzeitige Importe auf dem ganzen Server
const AB_IMG_MAXPX = 12000000;  // 12 Megapixel
const AB_PENDING_TTL = 3600;    // Vorschau-JSON gilt 1 Stunde

class AbError extends RuntimeException {}

function ab_db(): PDO { ab_schema(); return site_db(); }

function ab_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('avatarbasen_schema', '0') === AB_SCHEMA && in_array('ab_products', db_tables($db), true)) return;
    // Migration 1 (additiv, idempotent)
    $db->exec("CREATE TABLE IF NOT EXISTS ab_products (id INTEGER PRIMARY KEY AUTOINCREMENT, url TEXT NOT NULL DEFAULT '', url_hash TEXT NOT NULL UNIQUE, store TEXT NOT NULL DEFAULT '',
        store_product_id TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', creator_name TEXT NOT NULL DEFAULT '', creator_url TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '',
        price_cents INTEGER, currency TEXT NOT NULL DEFAULT '', prev_price_cents INTEGER, price_changed INTEGER NOT NULL DEFAULT 0, image TEXT NOT NULL DEFAULT '',
        blocked INTEGER NOT NULL DEFAULT 0, fetch_ok INTEGER NOT NULL DEFAULT 1, fetch_error TEXT NOT NULL DEFAULT '', fetched INTEGER NOT NULL DEFAULT 0,
        created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS ab_lists (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', share_id TEXT UNIQUE,
        sort INTEGER NOT NULL DEFAULT 0, import_id INTEGER, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ab_lists_user ON ab_lists (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS ab_favs (id INTEGER PRIMARY KEY AUTOINCREMENT, list_id INTEGER NOT NULL, user_id INTEGER NOT NULL, product_id INTEGER NOT NULL,
        note TEXT NOT NULL DEFAULT '', categories TEXT NOT NULL DEFAULT '', platform TEXT NOT NULL DEFAULT 'unbekannt', features TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '',
        state TEXT NOT NULL DEFAULT 'wish', rating INTEGER NOT NULL DEFAULT 0, seen_price_cents INTEGER, import_id INTEGER,
        created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, UNIQUE (list_id, product_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ab_favs_user ON ab_favs (user_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ab_favs_prod ON ab_favs (product_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS ab_bases (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'pending',
        categories TEXT NOT NULL DEFAULT '', platform TEXT NOT NULL DEFAULT 'unbekannt', perf_pc TEXT NOT NULL DEFAULT '', perf_quest TEXT NOT NULL DEFAULT '', sdk TEXT NOT NULL DEFAULT 'vrc3',
        features TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '', license_note TEXT NOT NULL DEFAULT '', submitted_by INTEGER, reports INTEGER NOT NULL DEFAULT 0,
        mod_note TEXT NOT NULL DEFAULT '', source TEXT NOT NULL DEFAULT 'fav', import_id INTEGER, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ab_bases_status ON ab_bases (status)');
    $db->exec("CREATE TABLE IF NOT EXISTS ab_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, base_id INTEGER NOT NULL, user_id INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT 'other',
        note TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0, UNIQUE (base_id, user_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS ab_imports (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL DEFAULT 0,
        n_new INTEGER NOT NULL DEFAULT 0, n_skipped INTEGER NOT NULL DEFAULT 0, undone INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS ab_rate (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ab_rate_user ON ab_rate (user_id, ts)');
    // Migration 2: Import-Vorschau in der Datenbank statt in der Sitzung
    $db->exec("CREATE TABLE IF NOT EXISTS ab_pending (id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT NOT NULL UNIQUE, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT '',
        body TEXT NOT NULL DEFAULT '', preview TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL DEFAULT 0)");
    set_setting('avatarbasen_schema', AB_SCHEMA);
}

// ---------------------------------------------------------------- Hilfen

function ab_cut(string $s, int $n): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $s);   // Steuer-, Nullbreite- und Bidi-Zeichen
    $s = trim((string)preg_replace("/\n{3,}/", "\n\n", $s));
    return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s;
}
/** nur Skalare als Text (Eingaben aus JSON/Formularen können Listen sein) */
function ab_s($v): string { return is_scalar($v) ? (string)$v : ''; }
/** nur Liste von Skalaren */
function ab_strs($v): array { return is_array($v) ? array_values(array_map('strval', array_filter($v, 'is_scalar'))) : []; }
function ab_line(string $s, int $n): string { return ab_cut((string)preg_replace('/\s+/u', ' ', $s), $n); }
/** HTML → Klartext (Entities auflösen, Tags weg, Leerraum zusammenfassen) */
function ab_plain(string $s, int $n): string {
    $s = (string)preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $s);
    $s = (string)preg_replace('#<br\s*/?>|</p>|</li>|</div>#i', "\n", $s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    $s = (string)preg_replace('/[ \t\x{00A0}]+/u', ' ', $s);
    return ab_cut((string)preg_replace('/ *\n */', "\n", $s), $n);
}
function ab_user_ok(int $uid): array {
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u || empty($u['active'])) throw new AbError('Bitte anmelden.');
    return $u;
}
/** Not-Aus oder Wartung: keine neuen Abrufe, Vorschläge, Importe */
function ab_frozen(): string {
    if (setting('discord_nsfw_off', '') === '1') return 'Not-Aus ist an – Abrufe, Vorschläge und Importe sind gerade gesperrt.';
    if (setting('maintenance', '0') === '1' && maintenance_window_active()) return 'Wartung – Abrufe, Vorschläge und Importe sind gerade gesperrt.';
    return '';
}
function ab_check_frozen(): void { $m = ab_frozen(); if ($m !== '') throw new AbError($m); }
/** Ratenlimit je Konto: $kind zählt in einem Fenster; wirft bei Überschreitung, sonst zählt mit */
function ab_rate(int $uid, string $kind, int $max, int $window, ?int $now = null): void {
    $now = $now ?? time();
    $db = ab_db();
    $q = $db->prepare('SELECT COUNT(*) FROM ab_rate WHERE user_id = ? AND kind = ? AND ts > ?'); $q->execute([$uid, $kind, $now - $window]);
    if ((int)$q->fetchColumn() >= $max) {
        $what = ['fetch' => 'Seitenabrufe', 'suggest' => 'Vorschläge', 'import' => 'Importe'][$kind] ?? 'Aktionen';
        throw new AbError('Zu viele ' . $what . ' – höchstens ' . $max . ($window >= 86400 ? ' am Tag' : ' pro Stunde') . '. Bitte später weiter.');
    }
    $db->prepare('INSERT INTO ab_rate (user_id, kind, ts) VALUES (?, ?, ?)')->execute([$uid, $kind, $now]);
    if (mt_rand(1, 50) === 1) $db->prepare('DELETE FROM ab_rate WHERE ts < ?')->execute([$now - 2 * 86400]);
}
function ab_list_of(string $csv, array $allowed): array { return array_values(array_intersect(array_keys($allowed), explode(',', $csv))); }
function ab_features_all(): array {
    $f = AB_FEATURES;
    foreach (preg_split('/\R/', (string)setting('ab_features_extra', '')) ?: [] as $l) {
        $l = ab_line($l, 40);
        $k = trim((string)preg_replace('/[^a-z0-9]+/', '', strtolower($l)));
        if ($k !== '' && !isset($f[$k])) $f[$k] = $l;
    }
    return $f;
}
function ab_tags_clean($in): string {
    $parts = is_array($in) ? ab_strs($in) : preg_split('/[,;\n]/', ab_s($in));
    $out = [];
    foreach ((array)$parts as $t) {
        $t = mb_strtolower(ab_line((string)$t, 30));
        $t = trim((string)preg_replace('/[^\p{L}\p{N} _+\-]/u', '', $t));
        if ($t !== '' && !in_array($t, $out, true)) $out[] = $t;
        if (count($out) >= 12) break;
    }
    return implode(',', $out);
}
/** Geldbetrag: Hundertstel je Währung (JPY/KRW ohne Nachkommastellen) */
function ab_money(?int $cents, string $cur): string {
    if ($cents === null) return 'Preis unbekannt';
    if ($cents === 0) return 'kostenlos';
    $cur = strtoupper($cur);
    $dec = in_array($cur, ['JPY', 'KRW'], true) ? 0 : 2;
    return number_format($cents / 100, $dec, ',', '.') . ($cur !== '' ? ' ' . $cur : '');
}
function ab_price_parse($v): ?int {
    if (is_int($v) || is_float($v)) return $v < 0 ? null : (int)round($v * 100);
    $s = trim((string)$v);
    if ($s === '' || !preg_match('/^\d{1,9}([.,]\d{1,2})?$/', str_replace([' ', "\u{00A0}"], '', $s))) return null;
    return (int)round((float)str_replace(',', '.', str_replace([' ', "\u{00A0}"], '', $s)) * 100);
}
function ab_currency(string $c): string { $c = strtoupper(trim($c)); return preg_match('/^[A-Z]{3}$/', $c) ? $c : ''; }

// ---------------------------------------------------------------- Jugendschutz

/** Text für die 18+-Prüfung vereinheitlichen: NFKC (Vollbreite → normal), Format-/Bidi-/Nullbreite-Zeichen weg, Kleinschrift, Satzzeichen → Leerzeichen */
function ab_adult_norm(string $t): string {
    if (class_exists('Normalizer')) $t = (string)Normalizer::normalize($t, Normalizer::FORM_KC);
    $t = (string)preg_replace('/[\p{Cf}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}]/u', '', $t);
    $t = mb_strtolower($t, 'UTF-8');
    return trim((string)preg_replace('/[^\p{L}\p{N}+]+/u', ' ', $t));
}
/** Enthält der Text einen festen 18+-Begriff? (ganze Wörter, zusätzlich ohne Leerzeichen zusammengezogen und Teilwörter für CJK) – lieber zu streng */
function ab_is_adult(string ...$texts): bool {
    $raw = implode(' ', $texts);
    if (str_contains($raw, "\u{1F51E}")) return true;   // 🔞
    $t = ab_adult_norm($raw);
    if ($t === '') return false;
    $w = ' ' . $t . ' ';
    foreach (AB_NSFW_TERMS as $term) if (str_contains($w, ' ' . ab_adult_norm($term) . ' ')) return true;
    $solid = str_replace(' ', '', $t);
    $leet = strtr($solid, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '$' => 's', '@' => 'a']);   // Leetspeak (n5fw, p0rn)
    foreach (AB_NSFW_SUBSTR as $sub) { $n = ab_adult_norm($sub); if (str_contains($solid, $n) || str_contains($leet, $n)) return true; }
    return false;
}
/** Liefert die Seite eine Altersabfrage statt Produktdaten? (Pfad der letzten Weiterleitung, Booth-Knopf, typische Texte – auch wenn og:title da ist) */
function ab_age_gate(string $html, string $finalUrl): bool {
    if (preg_match('#age[_-]?(confirm|confirmation|gate|verification|check)|adult[_-]?(confirm|check|gate)#i', (string)parse_url($finalUrl, PHP_URL_PATH) . '?' . (string)parse_url($finalUrl, PHP_URL_QUERY))) return true;
    $head = mb_substr($html, 0, 300000);
    if (preg_match('/js-approve-adult|data-age-gate|id="age-?gate"/i', $head)) return true;   // Booth: „あなたは18歳以上ですか？ [はい] [いいえ]“ (Struktur 2026-12-12)
    return (bool)preg_match('/(age[ _-]?(gate|verification|confirmation)|are you (over |at least )?18|confirm (that )?you are (over|at least) 18|you must be (over |at least )?18|18歳以上ですか|年齢確認)/iu', strip_tags($head));
}
/** Adult-Kennzeichen des Shops im Seiten-HTML (auch in escapetem JSON, z. B. Next.js-Daten bei Jinxxy) */
function ab_adult_flag(string $html): bool {
    $h = str_replace(['\\"', '&quot;', '&#34;'], '"', mb_substr($html, 0, 1048576));
    $h = html_entity_decode($h, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (preg_match('/"(is_?adult|is_?nsfw|nsfw|adult(_content)?|seller_nsfw|is_?mature|mature(_content)?)"\s*:\s*true/i', $h)) return true;
    if (preg_match('/"(restrictions|seller_restrictions)"\s*:\s*\[\s*"/i', $h)) return true;   // Jinxxy: nicht leere Einschränkungen → wie 18+ behandeln
    return false;
}

// ---------------------------------------------------------------- Adressen

function ab_host_in(string $host, array $domains): bool {
    $host = strtolower(rtrim($host, '.'));
    foreach ($domains as $d) if ($host === $d || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.' . preg_quote($d, '/') . '$/', $host)) return true;   // höchstens eine Subdomain-Ebene
    return false;
}
function ab_store_of_host(string $host): ?string {
    foreach (AB_STORES as $k => $s) if (ab_host_in($host, $s['pages'])) return $k;
    return null;
}
/** Produkt-URL prüfen und normalisieren → [store, url, product_id]; wirft AbError */
function ab_norm_url(string $url): array {
    $url = trim($url);
    if ($url === '' || strlen($url) > 500) throw new AbError('Bitte einen Produkt-Link einfügen.');
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) $url = 'https://' . $url;
    $p = parse_url($url);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) throw new AbError('Nur https-Links von Jinxxy, Gumroad oder Booth.');
    if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) throw new AbError('Dieser Link ist nicht erlaubt.');
    $host = strtolower(rtrim((string)$p['host'], '.'));
    $store = ab_store_of_host($host);
    if ($store === null) throw new AbError('Nur Produkt-Links von jinxxy.com, gumroad.com oder booth.pm.');
    $path = (string)preg_replace('#/+#', '/', (string)($p['path'] ?? '/'));
    $path = rtrim($path, '/');
    $pid = '';
    if ($store === 'booth') {
        if (!preg_match('#/items/(\d{1,12})$#', $path, $m)) throw new AbError('Booth: bitte den Link zu einem Artikel (…/items/123456).');
        $pid = $m[1];
        $url = 'https://booth.pm/ja/items/' . $pid;
    } elseif ($store === 'gumroad') {
        if (!preg_match('#^/l/([A-Za-z0-9_-]{1,80})$#', $path, $m)) throw new AbError('Gumroad: bitte den Link zu einem Produkt (…/l/name).');
        $pid = $m[1];
        $url = 'https://' . $host . '/l/' . $pid;
    } else {
        if (!preg_match('#^/([A-Za-z0-9_.-]{1,60})/([A-Za-z0-9_.-]{1,80})$#', $path, $m) || in_array(strtolower($m[1]), ['market', 'api', 'auth', 'legal', 'search'], true)) throw new AbError('Jinxxy: bitte den Link zu einem Produkt (jinxxy.com/creator/produkt).');
        $pid = $m[1] . '/' . $m[2];
        $url = 'https://jinxxy.com/' . $pid;   // Sprach-Subdomains (de.jinxxy.com …) zeigen dasselbe Produkt
    }
    return [$store, $url, $pid];
}
function ab_url_hash(string $normUrl): string { return hash('sha256', strtolower($normUrl)); }

// ---------------------------------------------------------------- Abruf (sicher)

/**
 * Öffentliche Seite eines Shops laden (net_fetch: Ziel je Sprung geprüft, IP festgenagelt, keine internen Netze).
 * Zusätzlich muss JEDER Sprung auf einer erlaubten Domain liegen ($domains), nur https, ohne Cookies und ohne Zugangsdaten.
 */
function ab_get(string $url, array $domains, int $max, string $accept): array {
    return net_fetch($url, ['max' => $max, 'timeout' => 15, 'connect' => 6, 'redirects' => 4, 'schemes' => ['https'], 'ports' => [443],
        'host_ok' => fn(string $h) => ab_host_in($h, $domains), 'headers' => ['Accept: ' . $accept, 'Accept-Language: de,en;q=0.8,ja;q=0.5'],
        'agent' => 'GhostNode-Favoriten/1 (+https://ghostnode-labs.dev/avatarbasen.php)']);
}

/** Meta-Tags (property/name → content) einer HTML-Seite */
function ab_meta(string $html): array {
    $out = [];
    if (!preg_match_all('/<meta\b[^>]*>/i', $html, $m)) return $out;
    foreach ($m[0] as $tag) {
        $a = [];
        if (!preg_match_all('/([a-zA-Z:_-]+)\s*=\s*("([^"]*)"|\'([^\']*)\')/', $tag, $am, PREG_SET_ORDER)) continue;
        foreach ($am as $x) $a[strtolower($x[1])] = html_entity_decode($x[3] !== '' || !isset($x[4]) ? $x[3] : $x[4], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $k = strtolower((string)($a['property'] ?? $a['name'] ?? ''));
        if ($k !== '' && isset($a['content']) && !isset($out[$k])) $out[$k] = (string)$a['content'];
    }
    return $out;
}
/** schema.org-Product aus JSON-LD (auch in @graph oder Listen) */
function ab_jsonld_product(string $html): ?array {
    if (!preg_match_all('#<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m)) return null;
    foreach ($m[1] as $raw) {
        if (strlen($raw) > 500000) continue;
        $d = json_decode(trim($raw), true);
        if (!is_array($d)) continue;
        $stack = [$d]; $seen = 0;
        while ($stack && $seen++ < 200) {
            $n = array_shift($stack);
            if (!is_array($n)) continue;
            $t = $n['@type'] ?? null;
            if ((is_string($t) && strcasecmp($t, 'Product') === 0) || (is_array($t) && in_array('Product', $t, true))) {
                if (isset($n['name'])) return $n;
            }
            if (isset($n['@graph']) && is_array($n['@graph'])) foreach ($n['@graph'] as $g) $stack[] = $g;
            elseif (array_is_list($n)) foreach ($n as $g) $stack[] = $g;
        }
    }
    return null;
}
function ab_first_str($v): string {
    if (is_string($v)) return $v;
    if (is_array($v)) {
        if (isset($v['url']) && is_string($v['url'])) return $v['url'];
        if (isset($v['name']) && is_string($v['name'])) return $v['name'];
        if (array_is_list($v)) foreach ($v as $x) { $s = ab_first_str($x); if ($s !== '') return $s; }
    }
    return '';
}
/**
 * Produktseite auslesen → [name, description, image, price_cents, currency, creator, creator_url, adult]
 * Vorrang: JSON-LD (genauer), dann OpenGraph (og:title, og:description, og:image, product:price:amount/currency).
 */
function ab_parse_page(string $html, string $store): array {
    $meta = ab_meta($html);
    $ld = ab_jsonld_product($html) ?? [];
    $offer = $ld['offers'] ?? [];
    if (is_array($offer) && array_is_list($offer)) $offer = $offer[0] ?? [];
    if (!is_array($offer)) $offer = [];
    if (isset($offer['lowPrice']) && !isset($offer['price'])) $offer['price'] = $offer['lowPrice'];
    $name = ab_line(html_entity_decode(ab_first_str($ld['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 160);
    if ($name === '') {
        $name = (string)($meta['og:title'] ?? '');
        $name = (string)preg_replace(['/\s+by\s+[^|]+\s+on\s+Jinxxy$/i', '/\s+-\s+[^-]+-\s+BOOTH$/u', '/\s+[|–-]\s+(Gumroad|BOOTH|Jinxxy)$/i'], '', $name);
        $name = ab_line($name, 160);
    }
    $desc = ab_first_str($ld['description'] ?? '');
    if ($desc === '') $desc = (string)preg_replace('/^\d+(?:[.,]\d+)?\s+[A-Z]{3}\s+-\s+/', '', (string)($meta['og:description'] ?? $meta['description'] ?? ''));   // Jinxxy: „35.00 USD - …“
    $image = ab_first_str($ld['image'] ?? '');
    if ($image === '') $image = (string)($meta['og:image'] ?? $meta['og:image:url'] ?? '');
    $price = ab_price_parse($offer['price'] ?? ($meta['product:price:amount'] ?? $meta['og:price:amount'] ?? ''));
    $cur = ab_currency((string)($offer['priceCurrency'] ?? $meta['product:price:currency'] ?? $meta['og:price:currency'] ?? ''));
    $nameOf = function ($v): string { if (is_string($v)) return $v; if (is_array($v)) { if (isset($v['name']) && is_string($v['name'])) return $v['name']; if (array_is_list($v)) foreach ($v as $x) if (is_array($x) && isset($x['name']) && is_string($x['name'])) return $x['name']; } return ''; };
    $creator = $nameOf($offer['seller'] ?? null) ?: $nameOf($ld['brand'] ?? null) ?: $nameOf($ld['author'] ?? null);
    $creatorUrl = '';
    foreach ([$offer['seller'] ?? null, $ld['brand'] ?? null, $ld['author'] ?? null] as $c) if (is_array($c) && isset($c['url']) && is_string($c['url'])) { $creatorUrl = $c['url']; break; }
    $kw = $ld['keywords'] ?? ''; $kw = is_array($kw) ? implode(' ', array_filter($kw, 'is_string')) : (string)$kw;
    $adultFlag = ab_adult_flag($html) || (bool)preg_match('/data-adult="(true|1)"/i', mb_substr($html, 0, 600000))
        || (isset($ld['isFamilyFriendly']) && in_array(strtolower((string)json_encode($ld['isFamilyFriendly'])), ['false', '"false"'], true))
        || in_array(strtolower((string)($meta['rating'] ?? '')), ['adult', 'mature', 'rta-5042-1996-1400-1577-rta'], true);
    $descFull = ab_plain($desc, 200000);   // 18+-Prüfung auf der vollen Beschreibung, erst danach kürzen
    $descPlain = ab_cut($descFull, AB_DESC_MAX);
    return ['name' => $name, 'description' => $descPlain, 'image' => trim($image), 'price_cents' => $price, 'currency' => $cur,
        'creator' => ab_line(html_entity_decode($creator, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 80), 'creator_url' => $creatorUrl,
        'adult' => $adultFlag || ab_is_adult($name, $descFull, (string)($meta['og:title'] ?? ''), (string)($meta['og:description'] ?? ''), $kw, $creator)];
}

/** Bild einmal serverseitig laden, prüfen, mit GD neu kodieren (WebP, sonst JPEG; max. 800 px) → Bild-ID oder '' */
function ab_img_dir(): string {
    $d = DATA_DIR . '/uploads/avatarbasen';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
    return $d;
}
function ab_img_id_ok(string $id): bool { return (bool)preg_match('/^[0-9a-f]{24}$/', $id); }
function ab_img_file(string $id): ?array {
    if (!ab_img_id_ok($id)) return null;
    foreach (['webp' => 'image/webp', 'jpg' => 'image/jpeg'] as $ext => $mime) { $f = ab_img_dir() . '/' . $id . '.' . $ext; if (is_file($f)) return [$f, $mime]; }
    return null;
}
function ab_img_cache(string $url, string $store, int $uid = 0): string {
    if (!isset(AB_STORES[$store]) || $url === '' || strlen($url) > 1000) return '';
    $p = parse_url($url);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || !ab_host_in((string)$p['host'], AB_STORES[$store]['img'])) return '';
    $id = substr(hash('sha256', 'img|' . $url), 0, 24);
    if (ab_img_file($id)) return $id;
    if ($uid > 0) { try { ab_rate($uid, 'fetch', AB_FETCH_PER_HOUR, 3600); } catch (AbError $e) { return ''; } }   // Bildabrufe zählen mit
    $r = ab_get($url, AB_STORES[$store]['img'], AB_IMG_MAX, 'image/webp,image/png,image/jpeg,image/gif');
    if ((int)$r['code'] !== 200 || $r['body'] === '' || strlen($r['body']) > AB_IMG_MAX) return '';
    if ($r['type'] !== '' && !str_starts_with($r['type'], 'image/')) return '';
    $info = @getimagesizefromstring($r['body']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) return '';
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 16 || $h < 16 || $w > 4096 || $h > 4096 || $w * $h > AB_IMG_MAXPX || !function_exists('imagecreatefromstring') || !ab_mem_ok($w * $h * 5 + 8 * 1048576)) return '';
    $im = @imagecreatefromstring($r['body']);
    if (!$im) return '';
    $f = min(1, AB_IMG_SIDE / max($w, $h));
    $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 16, 20, 28));
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($im);
    $dir = ab_img_dir(); $ok = false;
    if (function_exists('imagewebp')) $ok = @imagewebp($dst, $dir . '/' . $id . '.webp', 82);
    if (!$ok) $ok = @imagejpeg($dst, $dir . '/' . $id . '.jpg', 85);
    imagedestroy($dst);
    return $ok ? $id : '';
}
/** Reicht der Speicher (memory_limit) für das Dekodieren? */
function ab_mem_ok(int $need): bool {
    $l = trim((string)ini_get('memory_limit'));
    if ($l === '' || $l === '-1') return true;
    $n = (int)$l; $u = strtolower(substr($l, -1));
    $n *= $u === 'g' ? 1073741824 : ($u === 'm' ? 1048576 : ($u === 'k' ? 1024 : 1));
    return memory_get_usage(true) + $need < $n;
}
function ab_img_serve(string $id): void {
    $f = ab_img_file($id);
    if (!$f) { http_response_code(404); exit; }
    header('Content-Type: ' . $f[1]);
    header('Content-Length: ' . filesize($f[0]));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: public, max-age=604800');
    readfile($f[0]);
    exit;
}

// ---------------------------------------------------------------- Produkte

function ab_product(int $id): ?array {
    $st = ab_db()->prepare('SELECT * FROM ab_products WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch();
    return $r ? ab_product_cast($r) : null;
}
function ab_product_by_url(string $normUrl): ?array {
    $st = ab_db()->prepare('SELECT * FROM ab_products WHERE url_hash = ?'); $st->execute([ab_url_hash($normUrl)]);
    $r = $st->fetch();
    return $r ? ab_product_cast($r) : null;
}
function ab_product_cast(array $r): array {
    foreach (['id', 'price_changed', 'blocked', 'fetch_ok', 'fetched', 'created', 'updated'] as $k) $r[$k] = (int)$r[$k];
    foreach (['price_cents', 'prev_price_cents'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    return $r;
}
/**
 * Produktdaten zu einem Link holen (gespeichert je URL nur einmal). Frische Daten (< 1 Tag) werden ohne Abruf genutzt,
 * außer $force. $uid > 0 zählt echte Abrufe fürs Ratenlimit (0 = Aufgabe/Server).
 */
function ab_fetch_product(string $url, int $uid = 0, bool $force = false, ?int $now = null): array {
    $now = $now ?? time();
    [$store, $norm, $pid] = ab_norm_url($url);
    $old = ab_product_by_url($norm);
    if ($old && !$force && $old['fetch_ok'] && $now - $old['fetched'] < AB_REFRESH_AFTER) {
        if ($old['blocked']) throw new AbError('Dieses Produkt ist als 18+ gekennzeichnet und wird hier nicht übernommen.');
        return $old;
    }
    ab_check_frozen();
    if ($uid > 0) ab_rate($uid, 'fetch', AB_FETCH_PER_HOUR, 3600, $now);
    $r = ab_get($norm, AB_STORES[$store]['pages'], AB_FETCH_MAX, 'text/html,application/xhtml+xml');
    $code = (int)$r['code'];
    if ($code === 0) $err = 'Shop-Seite nicht abrufbar: ' . ab_line((string)$r['error'], 120);
    elseif ($code === 404 || $code === 410) $err = 'Produkt nicht (mehr) gefunden (' . $code . ').';
    elseif ($code !== 200) $err = 'Shop-Seite antwortet mit ' . $code . '.';
    elseif ($r['type'] !== '' && !in_array($r['type'], ['text/html', 'application/xhtml+xml'], true)) $err = 'Der Link zeigt nicht auf eine Produktseite.';
    else $err = '';
    if ($err !== '') {
        if ($old) ab_db()->prepare('UPDATE ab_products SET fetch_ok = 0, fetch_error = ?, fetched = ?, updated = ? WHERE id = ?')->execute([$err, $now, $now, $old['id']]);
        throw new AbError($err);
    }
    $html = (string)$r['body'];
    $d = ab_parse_page($html, $store);
    if ($d['adult'] || ab_age_gate($html, (string)$r['url'])) {
        if ($old) ab_block_product($old['id'], $now);
        throw new AbError($d['adult'] ? 'Dieses Produkt ist 18+ (Begriffe oder Kennzeichen des Shops) und wird hier nicht übernommen – die Favoriten und die Datenbank sind jugendfrei.'
            : 'Der Shop zeigt statt der Produktdaten eine Altersabfrage – solche Produkte werden hier nicht übernommen.');
    }
    if ($d['name'] === '') throw new AbError('Auf der Seite stehen keine Produktdaten (OpenGraph/JSON-LD) – bitte den direkten Produkt-Link nehmen.');
    $img = $d['image'] !== '' ? ab_img_cache($d['image'], $store, $uid) : '';
    $db = ab_db();
    if ($old) {
        $img = $img !== '' ? $img : (string)$old['image'];
        $changed = $old['price_cents'] !== $d['price_cents'] && $d['price_cents'] !== null && $old['price_cents'] !== null;
        $db->prepare('UPDATE ab_products SET name = ?, creator_name = ?, creator_url = ?, description = ?, price_cents = ?, currency = ?, image = ?, fetch_ok = 1, fetch_error = \'\', fetched = ?, updated = ?'
            . ($changed ? ', prev_price_cents = ?, price_changed = ?' : '') . ' WHERE id = ?')
            ->execute(array_merge([$d['name'], $d['creator'], ab_safe_link($d['creator_url'], $store), $d['description'], $d['price_cents'], $d['currency'] ?: (string)$old['currency'], $img, $now, $now],
                $changed ? [$old['price_cents'], $now] : [], [$old['id']]));
        return ab_product($old['id']);
    }
    $db->prepare('INSERT INTO ab_products (url, url_hash, store, store_product_id, name, creator_name, creator_url, description, price_cents, currency, image, fetched, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$norm, ab_url_hash($norm), $store, $pid, $d['name'], $d['creator'], ab_safe_link($d['creator_url'], $store), $d['description'], $d['price_cents'], $d['currency'], $img, $now, $now, $now]);
    return ab_product((int)$db->lastInsertId());
}
/** Creator-Link nur, wenn er auf denselben Shop zeigt (https) */
function ab_safe_link(string $u, string $store): string {
    $p = parse_url($u);
    return $p && strtolower((string)($p['scheme'] ?? '')) === 'https' && !empty($p['host']) && isset(AB_STORES[$store]) && ab_host_in((string)$p['host'], AB_STORES[$store]['pages']) && strlen($u) <= 300 ? $u : '';
}
function ab_block_product(int $pid, int $now): void {
    $db = ab_db();
    $p = ab_product($pid);
    if ($p && ($f = ab_img_file((string)$p['image']))) @unlink($f[0]);
    $db->prepare("UPDATE ab_products SET blocked = 1, image = '', updated = ? WHERE id = ?")->execute([$now, $pid]);
    $db->prepare("UPDATE ab_bases SET status = 'hidden', mod_note = '18+ erkannt (automatisch)', updated = ? WHERE product_id = ?")->execute([$now, $pid]);
}

// ---------------------------------------------------------------- Listen

function ab_lists(int $uid): array {
    $db = ab_db();
    $st = $db->prepare('SELECT * FROM ab_lists WHERE user_id = ? ORDER BY sort, id'); $st->execute([$uid]);
    $rows = $st->fetchAll();
    if (!$rows && $uid > 0) {
        $db->prepare('INSERT INTO ab_lists (user_id, name, sort, created) VALUES (?, ?, 0, ?)')->execute([$uid, 'Wunschliste', time()]);
        $st->execute([$uid]); $rows = $st->fetchAll();
    }
    $c = $db->prepare('SELECT COUNT(*) FROM ab_favs WHERE list_id = ?');
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $c->execute([$r['id']]); $r['count'] = (int)$c->fetchColumn(); }
    return $rows;
}
function ab_list_own(int $uid, int $lid): array {
    $st = ab_db()->prepare('SELECT * FROM ab_lists WHERE id = ? AND user_id = ?'); $st->execute([$lid, $uid]);
    $r = $st->fetch();
    if (!$r) throw new AbError('Liste nicht gefunden.');
    $r['id'] = (int)$r['id'];
    return $r;
}
function ab_list_create(int $uid, string $name, ?int $importId = null): int {
    ab_user_ok($uid);
    $name = ab_line($name, 40);
    if (mb_strlen($name) < 1) throw new AbError('Bitte einen Namen für die Liste.');
    if (ab_is_adult($name)) throw new AbError('Der Listenname enthält 18+-Begriffe.');
    $db = ab_db();
    $q = $db->prepare('SELECT COUNT(*) FROM ab_lists WHERE user_id = ?'); $q->execute([$uid]);
    if ((int)$q->fetchColumn() >= AB_MAX_LISTS) throw new AbError('Höchstens ' . AB_MAX_LISTS . ' Listen.');
    $db->prepare('INSERT INTO ab_lists (user_id, name, sort, import_id, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $name, time(), $importId, time()]);
    return (int)$db->lastInsertId();
}
function ab_list_rename(int $uid, int $lid, string $name): void {
    ab_list_own($uid, $lid);
    $name = ab_line($name, 40);
    if ($name === '') throw new AbError('Bitte einen Namen für die Liste.');
    if (ab_is_adult($name)) throw new AbError('Der Listenname enthält 18+-Begriffe.');
    ab_db()->prepare('UPDATE ab_lists SET name = ? WHERE id = ?')->execute([$name, $lid]);
}
function ab_list_delete(int $uid, int $lid): void {
    ab_list_own($uid, $lid);
    $db = ab_db();
    $db->prepare('DELETE FROM ab_favs WHERE list_id = ? AND user_id = ?')->execute([$lid, $uid]);
    $db->prepare('DELETE FROM ab_lists WHERE id = ?')->execute([$lid]);
}
/** Teilen an/aus: neue zufällige ID beim Einschalten (alter Link wird ungültig) */
function ab_list_share(int $uid, int $lid, bool $on): string {
    $l = ab_list_own($uid, $lid);
    if ($on) {
        if (ab_is_adult((string)$l['name'])) throw new AbError('Der Listenname enthält 18+-Begriffe – so kann die Liste nicht geteilt werden.');
        foreach (ab_list_items($lid) as $i) if (ab_is_adult((string)$i['note'], str_replace(',', ' ', (string)$i['tags']))) throw new AbError('Ein Eintrag hat 18+-Begriffe in Notiz oder Tags („' . ab_line((string)$i['name'], 40) . '“) – so kann die Liste nicht geteilt werden.');
    }
    $sid = $on ? bin2hex(random_bytes(12)) : null;
    ab_db()->prepare('UPDATE ab_lists SET share_id = ? WHERE id = ?')->execute([$sid, $lid]);
    return (string)$sid;
}

// ---------------------------------------------------------------- Favoriten

function ab_fav_fields(array $in): array {
    $cats = array_values(array_intersect(array_keys(AB_CATS), ab_strs($in['categories'] ?? [])));
    $feat = array_values(array_intersect(array_keys(ab_features_all()), ab_strs($in['features'] ?? [])));
    $pf = ab_s($in['platform'] ?? 'unbekannt'); $st = ab_s($in['state'] ?? 'wish');
    $note = ab_cut(ab_s($in['note'] ?? ''), 1000); $tags = ab_tags_clean($in['tags'] ?? '');
    if (ab_is_adult($note, str_replace(',', ' ', $tags))) throw new AbError('Notiz oder Tags enthalten 18+-Begriffe – die Favoriten sind jugendfrei.');
    $rating = $in['rating'] ?? 0;
    return ['note' => $note, 'categories' => implode(',', $cats), 'platform' => isset(AB_PLATFORMS[$pf]) ? $pf : 'unbekannt',
        'features' => implode(',', $feat), 'tags' => $tags, 'state' => isset(AB_STATES[$st]) ? $st : 'wish', 'rating' => is_numeric($rating) ? max(0, min(5, (int)$rating)) : 0];
}
function ab_fav_count(int $uid): int { $q = ab_db()->prepare('SELECT COUNT(*) FROM ab_favs WHERE user_id = ?'); $q->execute([$uid]); return (int)$q->fetchColumn(); }
/** Link als Favorit speichern → Favoriten-ID */
function ab_fav_add(int $uid, int $lid, string $url, array $in = [], ?int $importId = null, ?int $now = null): int {
    $now = $now ?? time();
    ab_user_ok($uid);
    ab_list_own($uid, $lid);
    if (ab_fav_count($uid) >= AB_MAX_FAVS) throw new AbError('Höchstens ' . AB_MAX_FAVS . ' Favoriten.');
    [, $norm] = ab_norm_url($url);
    $db = ab_db();
    $p = ab_product_by_url($norm);
    if ($p) { $q = $db->prepare('SELECT 1 FROM ab_favs WHERE list_id = ? AND product_id = ?'); $q->execute([$lid, $p['id']]); if ($q->fetchColumn()) throw new AbError('Steht schon in dieser Liste.'); }
    $p = ab_fetch_product($norm, $uid, false, $now);
    $f = ab_fav_fields($in);
    try {
        $db->prepare('INSERT INTO ab_favs (list_id, user_id, product_id, note, categories, platform, features, tags, state, rating, seen_price_cents, import_id, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$lid, $uid, $p['id'], $f['note'], $f['categories'], $f['platform'], $f['features'], $f['tags'], $f['state'], $f['rating'], $p['price_cents'], $importId, $now, $now]);
    } catch (PDOException $e) { throw new AbError('Steht schon in dieser Liste.'); }
    return (int)$db->lastInsertId();
}
function ab_fav_own(int $uid, int $fid): array {
    $st = ab_db()->prepare('SELECT * FROM ab_favs WHERE id = ? AND user_id = ?'); $st->execute([$fid, $uid]);
    $r = $st->fetch();
    if (!$r) throw new AbError('Favorit nicht gefunden.');
    return $r;
}
function ab_fav_update(int $uid, int $fid, array $in): void {
    $fav = ab_fav_own($uid, $fid);
    $f = ab_fav_fields($in);
    $lid = is_numeric($in['list_id'] ?? null) ? (int)$in['list_id'] : (int)$fav['list_id'];
    if ($lid !== (int)$fav['list_id']) {
        ab_list_own($uid, $lid);
        $q = ab_db()->prepare('SELECT 1 FROM ab_favs WHERE list_id = ? AND product_id = ?'); $q->execute([$lid, $fav['product_id']]);
        if ($q->fetchColumn()) throw new AbError('Steht in der Ziel-Liste schon.');
    }
    ab_db()->prepare('UPDATE ab_favs SET list_id = ?, note = ?, categories = ?, platform = ?, features = ?, tags = ?, state = ?, rating = ?, updated = ? WHERE id = ?')
        ->execute([$lid, $f['note'], $f['categories'], $f['platform'], $f['features'], $f['tags'], $f['state'], $f['rating'], time(), $fid]);
}
function ab_fav_delete(int $uid, int $fid): void { ab_fav_own($uid, $fid); ab_db()->prepare('DELETE FROM ab_favs WHERE id = ?')->execute([$fid]); }
/** „Preis aktualisieren“ (höchstens 1× am Tag je Produkt; sonst gilt der gespeicherte Stand) */
function ab_fav_refresh(int $uid, int $fid, ?int $now = null): string {
    $now = $now ?? time();
    $fav = ab_fav_own($uid, $fid);
    $p = ab_product((int)$fav['product_id']);
    if (!$p) throw new AbError('Produkt nicht gefunden.');
    if ($now - $p['fetched'] < AB_REFRESH_AFTER && $p['fetch_ok']) return 'Schon aktuell (Stand ' . date('d.m.Y H:i', $p['fetched']) . ') – höchstens einmal am Tag.';
    $n = ab_fetch_product($p['url'], $uid, true, $now);
    return $n['price_cents'] === $p['price_cents'] ? 'Aktualisiert – Preis unverändert.' : 'Aktualisiert: ' . ab_money($p['price_cents'], (string)$p['currency']) . ' → ' . ab_money($n['price_cents'], (string)$n['currency']) . '.';
}
/** Preisänderung als gesehen markieren */
function ab_fav_seen(int $uid, int $fid): void {
    $fav = ab_fav_own($uid, $fid);
    $p = ab_product((int)$fav['product_id']);
    ab_db()->prepare('UPDATE ab_favs SET seen_price_cents = ? WHERE id = ?')->execute([$p['price_cents'] ?? null, $fid]);
}
/** Einträge einer Liste mit Produktdaten; Filter: q, state, cat, platform; sort: new|name|price|price_desc|rating */
function ab_list_items(int $lid, array $f = []): array {
    $sql = 'SELECT f.*, p.url, p.store, p.name, p.creator_name, p.description, p.price_cents, p.currency, p.prev_price_cents, p.price_changed, p.image, p.blocked, p.fetch_ok, p.fetch_error, p.fetched
            FROM ab_favs f JOIN ab_products p ON p.id = f.product_id WHERE f.list_id = ?';
    $a = [$lid];
    $state = (string)($f['state'] ?? '');
    if (isset(AB_STATES[$state])) { $sql .= ' AND f.state = ?'; $a[] = $state; }
    $cat = (string)($f['cat'] ?? '');
    if (isset(AB_CATS[$cat])) { $sql .= ' AND (f.categories = ? OR f.categories LIKE ? OR f.categories LIKE ? OR f.categories LIKE ?)'; array_push($a, $cat, $cat . ',%', '%,' . $cat, '%,' . $cat . ',%'); }
    $pf = (string)($f['platform'] ?? '');
    if (isset(AB_PLATFORMS[$pf])) { $sql .= ' AND (f.platform = ?' . (in_array($pf, ['pc', 'quest'], true) ? " OR f.platform = 'beide'" : '') . ')'; $a[] = $pf; }
    $q = ab_line((string)($f['q'] ?? ''), 60);
    if ($q !== '') { $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; $sql .= " AND (p.name LIKE ? ESCAPE '!' OR p.creator_name LIKE ? ESCAPE '!' OR f.note LIKE ? ESCAPE '!' OR f.tags LIKE ? ESCAPE '!')"; array_push($a, $like, $like, $like, $like); }
    $sql .= ['name' => ' ORDER BY p.name, f.id', 'price' => ' ORDER BY CASE WHEN p.price_cents IS NULL THEN 1 ELSE 0 END, p.price_cents, f.id', 'price_desc' => ' ORDER BY CASE WHEN p.price_cents IS NULL THEN 1 ELSE 0 END, p.price_cents DESC, f.id',
        'rating' => ' ORDER BY f.rating DESC, f.id DESC'][(string)($f['sort'] ?? '')] ?? ' ORDER BY f.id DESC';
    $st = ab_db()->prepare($sql); $st->execute($a);
    return array_map(function ($r) {
        foreach (['id', 'list_id', 'user_id', 'product_id', 'rating', 'blocked', 'fetch_ok', 'fetched', 'price_changed'] as $k) $r[$k] = (int)$r[$k];
        foreach (['price_cents', 'prev_price_cents', 'seen_price_cents'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
        $r['cheaper'] = $r['seen_price_cents'] !== null && $r['price_cents'] !== null && $r['price_cents'] < $r['seen_price_cents'];
        $r['pricier'] = $r['seen_price_cents'] !== null && $r['price_cents'] !== null && $r['price_cents'] > $r['seen_price_cents'];
        return $r;
    }, $st->fetchAll());
}
/** Summe der Preise je Währung (Produkte ohne Preis zählen extra) */
function ab_totals(array $items): array {
    $t = []; $unknown = 0;
    foreach ($items as $i) {
        if ($i['blocked']) continue;
        if ($i['price_cents'] === null) { $unknown++; continue; }
        $c = (string)$i['currency'] ?: '?';
        $t[$c] = ($t[$c] ?? 0) + $i['price_cents'];
    }
    ksort($t);
    return ['sums' => $t, 'unknown' => $unknown];
}
/** Öffentlich geteilte Liste: nur Listenname + Einträge, keine Kontodaten */
function ab_shared(string $sid): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/', $sid)) return null;
    $st = ab_db()->prepare('SELECT * FROM ab_lists WHERE share_id = ?'); $st->execute([$sid]);
    $l = $st->fetch();
    if (!$l) return null;
    $items = array_values(array_filter(ab_list_items((int)$l['id']), fn($i) => !$i['blocked']));
    $pub = array_map(fn($i) => array_intersect_key($i, array_flip(['url', 'store', 'name', 'creator_name', 'description', 'price_cents', 'currency', 'image', 'note', 'categories', 'platform', 'features', 'tags', 'state', 'rating'])), $items);
    return ['name' => (string)$l['name'], 'items' => $pub, 'totals' => ab_totals($items)];
}

/** Server-weite Sperre: höchstens AB_IMPORT_SLOTS Importe gleichzeitig → Datei-Handle (beim Ende freigeben) */
function ab_import_lock() {
    $dir = DATA_DIR . '/avatarbasen';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); @file_put_contents($dir . '/.htaccess', "Require all denied\n"); }
    for ($i = 0; $i < AB_IMPORT_SLOTS; $i++) {
        $h = @fopen($dir . '/import_' . $i . '.lock', 'c');
        if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
        if ($h) fclose($h);
    }
    throw new AbError('Gerade laufen schon ' . AB_IMPORT_SLOTS . ' Importe – bitte gleich noch einmal versuchen.');
}
function ab_import_unlock($h): void { if ($h) { flock($h, LOCK_UN); fclose($h); } }
/** Zeitbudget je Import (Test-Haken: $GLOBALS['__ab_budget']) */
function ab_budget(): float { return (float)($GLOBALS['__ab_budget'] ?? AB_IMPORT_BUDGET); }

/** Mehrere Links (einer pro Zeile, höchstens 50) → [ok => n, results => [[url, ok, msg]], import_id] */
function ab_bulk_add(int $uid, int $lid, string $text, array $in = [], ?int $now = null): array {
    $now = $now ?? time();
    ab_user_ok($uid); ab_list_own($uid, $lid); ab_check_frozen();
    $lines = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), fn($l) => $l !== '')));
    if (!$lines) throw new AbError('Bitte mindestens einen Link einfügen (einer pro Zeile).');
    if (count($lines) > AB_BULK_MAX) throw new AbError('Höchstens ' . AB_BULK_MAX . ' Links auf einmal.');
    ab_fav_fields($in);   // Angaben vorab prüfen (18+ in Notiz/Tags)
    $lock = ab_import_lock();
    try {
        ab_rate($uid, 'import', AB_IMPORT_PER_HOUR, 3600, $now);
        @set_time_limit((int)ab_budget() + 60);
        $db = ab_db();
        $db->prepare("INSERT INTO ab_imports (user_id, kind, ts) VALUES (?, 'bulk', ?)")->execute([$uid, $now]);
        $iid = (int)$db->lastInsertId();
        $res = []; $ok = 0; $later = []; $t0 = microtime(true);
        foreach ($lines as $l) {
            if (microtime(true) - $t0 > ab_budget()) { $later[] = $l; continue; }
            try { ab_fav_add($uid, $lid, $l, $in, $iid, $now); $res[] = [$l, true, 'gespeichert']; $ok++; }
            catch (AbError $e) { $res[] = [$l, false, $e->getMessage()]; }
        }
        foreach ($later as $l) $res[] = [$l, false, 'Zeit abgelaufen – bitte später erneut einfügen'];
        $db->prepare('UPDATE ab_imports SET n_new = ?, n_skipped = ? WHERE id = ?')->execute([$ok, count($lines) - $ok, $iid]);
        return ['ok' => $ok, 'results' => $res, 'import_id' => $iid, 'later' => $later];
    } finally { ab_import_unlock($lock); }
}

// ---------------------------------------------------------------- Import-Vorschau (Datenbank statt Sitzung; Sitzung kennt nur das Token)

function ab_pending_put(int $uid, string $kind, string $body, array $preview, ?int $now = null): string {
    $now = $now ?? time();
    $db = ab_db();
    $db->prepare('DELETE FROM ab_pending WHERE expires < ? OR (user_id = ? AND kind = ?)')->execute([$now, $uid, $kind]);
    $tok = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO ab_pending (token, user_id, kind, body, preview, expires) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$tok, $uid, $kind, $body, (string)json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $now + AB_PENDING_TTL]);
    return $tok;
}
/** → [body, preview] oder null (fremd, abgelaufen, unbekannt) */
function ab_pending_get(int $uid, string $kind, string $tok, ?int $now = null): ?array {
    if (!preg_match('/^[0-9a-f]{32}$/', $tok)) return null;
    $st = ab_db()->prepare('SELECT body, preview FROM ab_pending WHERE token = ? AND user_id = ? AND kind = ? AND expires >= ?');
    $st->execute([$tok, $uid, $kind, $now ?? time()]);
    $r = $st->fetch();
    return $r ? [(string)$r['body'], json_decode((string)$r['preview'], true) ?: []] : null;
}
function ab_pending_drop(string $tok): void { ab_db()->prepare('DELETE FROM ab_pending WHERE token = ?')->execute([$tok]); }

// ---------------------------------------------------------------- JSON der eigenen Listen

const AB_FAV_FORMAT = 'ghostnode-favorites-v1';
function ab_fav_export(int $uid): array {
    $out = ['format' => AB_FAV_FORMAT, 'exported' => date('c'), 'lists' => []];
    foreach (ab_lists($uid) as $l) {
        $items = array_map(fn($i) => ['url' => (string)$i['url'], 'name' => (string)$i['name'], 'note' => (string)$i['note'], 'categories' => array_values(array_filter(explode(',', (string)$i['categories']))),
            'platform' => (string)$i['platform'], 'features' => array_values(array_filter(explode(',', (string)$i['features']))), 'tags' => array_values(array_filter(explode(',', (string)$i['tags']))),
            'state' => (string)$i['state'], 'rating' => (int)$i['rating']], ab_list_items($l['id']));
        $out['lists'][] = ['name' => (string)$l['name'], 'items' => $items];
    }
    return $out;
}
/** JSON prüfen → [lists => [[name, items => [[url(norm), fields]]]], invalid => [msg], count] (ohne Abruf) */
function ab_fav_json_parse(string $json): array {
    if (strlen($json) > 1048576) throw new AbError('Datei zu groß (max. 1 MB).');
    $d = json_decode($json, true, 16);
    if (!is_array($d) || ($d['format'] ?? '') !== AB_FAV_FORMAT || !is_array($d['lists'] ?? null)) throw new AbError('Kein gültiges Format „' . AB_FAV_FORMAT . '“.');
    $lists = []; $invalid = []; $n = 0;
    foreach (array_slice($d['lists'], 0, AB_MAX_LISTS) as $l) {
        if (!is_array($l)) continue;
        $name = ab_line(ab_s($l['name'] ?? ''), 40) ?: 'Import';
        $items = [];
        foreach (is_array($l['items'] ?? null) ? $l['items'] : [] as $it) {
            if (!is_array($it)) continue;
            $u = ab_s($it['url'] ?? '');
            try { [, $norm] = ab_norm_url($u); }
            catch (AbError $e) { $invalid[] = ab_line($u ?: '?', 80) . ': ' . $e->getMessage(); continue; }
            if (ab_is_adult(ab_s($it['name'] ?? ''), implode(' ', ab_strs($it['tags'] ?? [])))) { $invalid[] = ab_line($u, 80) . ': 18+ – nicht übernommen'; continue; }
            try { $fields = ab_fav_fields($it); } catch (AbError $e) { $invalid[] = ab_line($u, 80) . ': ' . $e->getMessage(); continue; }
            $items[$norm] = ['url' => $norm, 'fields' => $fields];
            $n++;
        }
        $lists[] = ['name' => $name, 'items' => array_values($items)];
    }
    if ($n > AB_BULK_MAX) throw new AbError('Höchstens ' . AB_BULK_MAX . ' Einträge je Import – bitte aufteilen.');
    return ['lists' => $lists, 'invalid' => $invalid, 'count' => $n];
}
/** Import der eigenen Listen; $dry = nur Vorschau (kein Abruf, nichts gespeichert) */
function ab_fav_import(int $uid, string $json, bool $dry, ?int $now = null): array {
    $now = $now ?? time();
    ab_user_ok($uid);
    $p = ab_fav_json_parse($json);
    $mine = []; foreach (ab_lists($uid) as $l) $mine[mb_strtolower($l['name'])] = $l['id'];
    $plan = []; $dups = 0;
    foreach ($p['lists'] as $l) {
        $lid = $mine[mb_strtolower($l['name'])] ?? 0;
        $new = [];
        foreach ($l['items'] as $it) {
            $prod = ab_product_by_url($it['url']);
            if ($lid && $prod) { $q = ab_db()->prepare('SELECT 1 FROM ab_favs WHERE list_id = ? AND product_id = ?'); $q->execute([$lid, $prod['id']]); if ($q->fetchColumn()) { $dups++; continue; } }
            $new[] = $it;
        }
        $plan[] = ['name' => $l['name'], 'list_id' => $lid, 'items' => $new];
    }
    $summary = ['lists' => array_map(fn($x) => ['name' => $x['name'], 'new_list' => $x['list_id'] === 0, 'items' => count($x['items'])], $plan), 'dups' => $dups, 'invalid' => $p['invalid'], 'added' => 0, 'failed' => [], 'import_id' => 0];
    if ($dry) return $summary;
    ab_check_frozen();
    $lock = ab_import_lock();
    try {
        ab_rate($uid, 'import', AB_IMPORT_PER_HOUR, 3600, $now);
        @set_time_limit((int)ab_budget() + 60);
        $db = ab_db();
        $db->prepare("INSERT INTO ab_imports (user_id, kind, ts) VALUES (?, 'json', ?)")->execute([$uid, $now]);
        $iid = (int)$db->lastInsertId();
        $t0 = microtime(true); $summary['later'] = 0;
        foreach ($plan as $x) {
            if (!$x['items']) continue;
            $lid = $x['list_id'] ?: ab_list_create($uid, $x['name'], $iid);
            foreach ($x['items'] as $it) {
                if (microtime(true) - $t0 > ab_budget()) { $summary['later']++; continue; }
                try { ab_fav_add($uid, $lid, $it['url'], $it['fields'], $iid, $now); $summary['added']++; }
                catch (AbError $e) { $summary['failed'][] = $it['url'] . ': ' . $e->getMessage(); }
            }
        }
        $db->prepare('UPDATE ab_imports SET n_new = ?, n_skipped = ? WHERE id = ?')->execute([$summary['added'], $dups + count($summary['failed']) + count($p['invalid']) + $summary['later'], $iid]);
        $summary['import_id'] = $iid;
        return $summary;
    } finally { ab_import_unlock($lock); }
}
/** Import der eigenen Favoriten (Sammel-Links oder JSON) rückgängig: neu angelegte Einträge und leere neue Listen weg */
function ab_fav_import_undo(int $uid, int $iid): int {
    $db = ab_db();
    $st = $db->prepare("SELECT * FROM ab_imports WHERE id = ? AND user_id = ? AND kind IN ('bulk', 'json') AND undone = 0"); $st->execute([$iid, $uid]);
    if (!$st->fetch()) throw new AbError('Import nicht gefunden oder schon rückgängig gemacht.');
    $d = $db->prepare('DELETE FROM ab_favs WHERE user_id = ? AND import_id = ?'); $d->execute([$uid, $iid]);
    $n = $d->rowCount();
    $db->prepare('DELETE FROM ab_lists WHERE user_id = ? AND import_id = ? AND id NOT IN (SELECT list_id FROM ab_favs)')->execute([$uid, $iid]);
    $db->prepare('UPDATE ab_imports SET undone = 1 WHERE id = ?')->execute([$iid]);
    return $n;
}
function ab_imports_of(int $uid, int $limit = 5): array {
    $st = ab_db()->prepare('SELECT * FROM ab_imports WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(20, $limit))); $st->execute([$uid]);
    return $st->fetchAll();
}

// ---------------------------------------------------------------- Community-Datenbank

function ab_base(int $id): ?array {
    $st = ab_db()->prepare('SELECT b.*, p.url, p.store, p.name, p.creator_name, p.creator_url, p.description, p.price_cents, p.currency, p.prev_price_cents, p.price_changed, p.image, p.blocked, p.fetched
        FROM ab_bases b JOIN ab_products p ON p.id = b.product_id WHERE b.id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ? ab_base_cast($r) : null;
}
function ab_base_cast(array $r): array {
    foreach (['id', 'product_id', 'reports', 'created', 'updated', 'blocked', 'fetched', 'price_changed'] as $k) if (isset($r[$k])) $r[$k] = (int)$r[$k];
    foreach (['price_cents', 'prev_price_cents', 'submitted_by'] as $k) if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    return $r;
}
/** Favorit für die Community-Datenbank vorschlagen → Basis-ID (pending) */
function ab_suggest(int $uid, int $fid, ?int $now = null): int {
    $now = $now ?? time();
    ab_user_ok($uid); ab_check_frozen();
    $fav = ab_fav_own($uid, $fid);
    $p = ab_product((int)$fav['product_id']);
    if (!$p || $p['blocked']) throw new AbError('Dieses Produkt kann nicht vorgeschlagen werden.');
    if (ab_is_adult((string)$fav['note'], str_replace(',', ' ', (string)$fav['tags']))) throw new AbError('Notiz oder Tags enthalten 18+-Begriffe – bitte erst ändern.');
    $db = ab_db();
    $q = $db->prepare('SELECT status FROM ab_bases WHERE product_id = ?'); $q->execute([$p['id']]);
    $st = $q->fetchColumn();
    if ($st !== false) throw new AbError($st === 'approved' ? 'Steht schon in der Community-Datenbank.' : 'Wurde schon vorgeschlagen (Status: ' . (AB_STATUS[$st] ?? $st) . ').');
    ab_rate($uid, 'suggest', AB_SUGGEST_PER_DAY, 86400, $now);
    $db->prepare("INSERT INTO ab_bases (product_id, status, categories, platform, features, tags, submitted_by, source, created, updated) VALUES (?, 'pending', ?, ?, ?, ?, ?, 'fav', ?, ?)")
        ->execute([$p['id'], (string)$fav['categories'], (string)$fav['platform'], (string)$fav['features'], (string)$fav['tags'], $uid, $now, $now]);
    return (int)$db->lastInsertId();
}
/** Freigegebene Basen mit Filtern: q, cat, platform, store, price (free|max in ganzen Einheiten), features[], creator, sort */
function ab_db_list(array $f, int $limit = 120): array {
    $sql = "SELECT b.*, p.url, p.store, p.name, p.creator_name, p.description, p.price_cents, p.currency, p.image, p.blocked FROM ab_bases b JOIN ab_products p ON p.id = b.product_id
            WHERE b.status = 'approved' AND p.blocked = 0";
    $a = [];
    $cat = (string)($f['cat'] ?? '');
    if (isset(AB_CATS[$cat])) { $sql .= ' AND (b.categories = ? OR b.categories LIKE ? OR b.categories LIKE ? OR b.categories LIKE ?)'; array_push($a, $cat, $cat . ',%', '%,' . $cat, '%,' . $cat . ',%'); }
    $pf = (string)($f['platform'] ?? '');
    if (isset(AB_PLATFORMS[$pf])) { $sql .= ' AND (b.platform = ?' . (in_array($pf, ['pc', 'quest'], true) ? " OR b.platform = 'beide'" : '') . ')'; $a[] = $pf; }
    $store = (string)($f['store'] ?? '');
    if (isset(AB_STORES[$store]) || $store === AB_STORE_OTHER) { $sql .= ' AND p.store = ?'; $a[] = $store; }
    $price = (string)($f['price'] ?? '');
    if ($price === 'free') $sql .= ' AND p.price_cents = 0';
    elseif (ctype_digit($price) && (int)$price > 0) { $sql .= ' AND p.price_cents IS NOT NULL AND p.price_cents <= ?'; $a[] = (int)$price * 100; }
    foreach (array_slice(array_intersect(array_keys(ab_features_all()), array_map('strval', (array)($f['features'] ?? []))), 0, 6) as $ft) { $sql .= ' AND (b.features = ? OR b.features LIKE ? OR b.features LIKE ? OR b.features LIKE ?)'; array_push($a, $ft, $ft . ',%', '%,' . $ft, '%,' . $ft . ',%'); }
    $cr = ab_line((string)($f['creator'] ?? ''), 80);
    if ($cr !== '') { $sql .= ' AND p.creator_name = ?'; $a[] = $cr; }
    $q = ab_line((string)($f['q'] ?? ''), 60);
    if ($q !== '') { $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; $sql .= " AND (p.name LIKE ? ESCAPE '!' OR p.creator_name LIKE ? ESCAPE '!' OR b.tags LIKE ? ESCAPE '!' OR p.description LIKE ? ESCAPE '!')"; array_push($a, $like, $like, $like, $like); }
    $sql .= ['name' => ' ORDER BY p.name, b.id', 'price' => ' ORDER BY CASE WHEN p.price_cents IS NULL THEN 1 ELSE 0 END, p.price_cents, b.id'][(string)($f['sort'] ?? '')] ?? ' ORDER BY b.id DESC';
    $st = ab_db()->prepare($sql . ' LIMIT ' . max(1, min(500, $limit))); $st->execute($a);
    return array_map('ab_base_cast', $st->fetchAll());
}
/** Einzelansicht: öffentlich nur freigegeben; Moderation sieht alles */
function ab_base_view(int $id, int $viewer = 0, bool $mod = false): ?array {
    $b = ab_base($id);
    if (!$b) return null;
    if (!$mod && ($b['status'] !== 'approved' || $b['blocked'])) return null;
    if ($viewer > 0) { $q = ab_db()->prepare('SELECT 1 FROM ab_reports WHERE base_id = ? AND user_id = ?'); $q->execute([$id, $viewer]); $b['reported'] = (bool)$q->fetchColumn(); }
    if (!$mod) unset($b['mod_note'], $b['submitted_by']);
    return $b;
}
function ab_report(int $uid, int $bid, string $reason, string $note, ?int $now = null): string {
    $now = $now ?? time();
    ab_user_ok($uid);
    $b = ab_base($bid);
    if (!$b || $b['status'] !== 'approved') throw new AbError('Eintrag nicht gefunden.');
    if (!isset(AB_REPORT[$reason])) $reason = 'other';
    $db = ab_db();
    $q = $db->prepare('SELECT 1 FROM ab_reports WHERE base_id = ? AND user_id = ?'); $q->execute([$bid, $uid]);
    if ($q->fetchColumn()) return 'Du hast diesen Eintrag schon gemeldet – danke.';
    $db->prepare("INSERT INTO ab_reports (base_id, user_id, reason, note, status, created) VALUES (?, ?, ?, ?, 'open', ?)")->execute([$bid, $uid, $reason, ab_line($note, 300), $now]);
    $q = $db->prepare("SELECT COUNT(*) FROM ab_reports WHERE base_id = ? AND status = 'open'"); $q->execute([$bid]);
    $open = (int)$q->fetchColumn();
    $db->prepare('UPDATE ab_bases SET reports = ? WHERE id = ?')->execute([$open, $bid]);
    if ($open >= AB_AUTOPENDING) $db->prepare("UPDATE ab_bases SET status = 'pending', updated = ? WHERE id = ? AND status = 'approved'")->execute([$now, $bid]);
    return 'Danke – die Moderation sieht sich das an.';
}
function ab_mod_queue(): array {
    $db = ab_db();
    $st = $db->query("SELECT b.*, p.url, p.store, p.name, p.creator_name, p.description, p.price_cents, p.currency, p.image, p.blocked FROM ab_bases b JOIN ab_products p ON p.id = b.product_id
        WHERE b.status = 'pending' OR b.id IN (SELECT base_id FROM ab_reports WHERE status = 'open') ORDER BY b.id LIMIT 200");
    $out = [];
    $r = $db->prepare("SELECT reason, note, created FROM ab_reports WHERE base_id = ? AND status = 'open' ORDER BY id");
    foreach ($st->fetchAll() as $b) { $b = ab_base_cast($b); $r->execute([$b['id']]); $b['report_list'] = $r->fetchAll(); $out[] = $b; }
    return $out;
}
/** Moderation (Rechteprüfung avatarbases.moderate macht der Aufrufer): approve | reject | hide | dismiss | delete */
function ab_mod(int $bid, string $do, string $note = ''): string {
    $b = ab_base($bid);
    if (!$b) throw new AbError('Eintrag nicht gefunden.');
    $db = ab_db(); $note = ab_line($note, 300); $now = time();
    switch ($do) {
        case 'approve':
            if ($b['blocked']) throw new AbError('18+-Produkte können nicht freigegeben werden.');
            $db->prepare("UPDATE ab_bases SET status = 'approved', mod_note = ?, reports = 0, updated = ? WHERE id = ?")->execute([$note, $now, $bid]);
            $db->prepare("UPDATE ab_reports SET status = 'done' WHERE base_id = ?")->execute([$bid]);
            $msg = 'Freigegeben.'; break;
        case 'reject': case 'hide':
            $db->prepare('UPDATE ab_bases SET status = ?, mod_note = ?, updated = ? WHERE id = ?')->execute([$do === 'reject' ? 'rejected' : 'hidden', $note, $now, $bid]);
            $db->prepare("UPDATE ab_reports SET status = 'done' WHERE base_id = ?")->execute([$bid]);
            $msg = $do === 'reject' ? 'Abgelehnt.' : 'Ausgeblendet.'; break;
        case 'dismiss':
            $db->prepare("UPDATE ab_reports SET status = 'done' WHERE base_id = ?")->execute([$bid]);
            $db->prepare('UPDATE ab_bases SET reports = 0 WHERE id = ?')->execute([$bid]);
            $msg = 'Meldungen erledigt.'; break;
        case 'delete':
            $db->prepare('DELETE FROM ab_reports WHERE base_id = ?')->execute([$bid]);
            $db->prepare('DELETE FROM ab_bases WHERE id = ?')->execute([$bid]);
            $msg = 'Gelöscht.'; break;
        default: throw new AbError('Unbekannte Aktion.');
    }
    audit('Avatar-Basen: ' . $do, '#' . $bid . ' „' . mb_substr((string)$b['name'], 0, 60) . '“' . ($note !== '' ? ' – ' . $note : ''), $do === 'delete' ? 'warn' : 'info');
    return $msg;
}
/** Angaben eines Eintrags bearbeiten (Moderation) */
function ab_mod_edit(int $bid, array $in): void {
    $b = ab_base($bid);
    if (!$b) throw new AbError('Eintrag nicht gefunden.');
    $f = ab_fav_fields($in);
    $pc = ab_s($in['perf_pc'] ?? ''); $pq = ab_s($in['perf_quest'] ?? '');
    if (ab_is_adult(ab_s($in['license_note'] ?? ''))) throw new AbError('Der Lizenzhinweis enthält 18+-Begriffe.');
    ab_db()->prepare('UPDATE ab_bases SET categories = ?, platform = ?, features = ?, tags = ?, perf_pc = ?, perf_quest = ?, license_note = ?, updated = ? WHERE id = ?')
        ->execute([$f['categories'], $f['platform'], $f['features'], $f['tags'], isset(AB_PERF[$pc]) ? $pc : '', isset(AB_PERF[$pq]) ? $pq : '', ab_line(ab_s($in['license_note'] ?? ''), 200), time(), $bid]);
    audit('Avatar-Basen: bearbeitet', '#' . $bid . ' „' . mb_substr((string)$b['name'], 0, 60) . '“');
}

// ---------------------------------------------------------------- JSON der Community-Datenbank (Moderation)

const AB_DB_FORMAT = 'ghostnode-avatarbases-v1';
function ab_db_export(): array {
    $out = ['format' => AB_DB_FORMAT, 'exported' => date('c'), 'bases' => []];
    foreach (ab_db_list([], 500) as $b) $out['bases'][] = ['name' => (string)$b['name'], 'creator' => (string)$b['creator_name'], 'store' => (string)$b['store'], 'url' => (string)$b['url'],
        'price_cents' => $b['price_cents'], 'currency' => (string)$b['currency'], 'description' => (string)$b['description'],
        'categories' => array_values(array_filter(explode(',', (string)$b['categories']))), 'platform' => (string)$b['platform'], 'perf_pc' => (string)$b['perf_pc'], 'perf_quest' => (string)$b['perf_quest'],
        'features' => array_values(array_filter(explode(',', (string)$b['features']))), 'tags' => array_values(array_filter(explode(',', (string)$b['tags']))), 'license_note' => (string)$b['license_note']];
    return $out;
}
/** Adresse für den Datenbank-Import: Shop-Link (normalisiert) oder – nur hier – beliebige https-Adresse als „other“ */
function ab_db_import_url(string $u): array {
    try { return ab_norm_url($u); } catch (AbError $e) {
        $p = parse_url(trim($u));
        if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass']) || strlen($u) > 500 || !net_url_ok(trim($u), ['schemes' => ['https']])) throw new AbError('Nur https-Adressen.');
        return [AB_STORE_OTHER, trim($u), ''];
    }
}
function ab_db_import(int $uid, string $json, bool $dry, ?int $now = null): array {
    $now = $now ?? time();
    if (strlen($json) > 2097152) throw new AbError('Datei zu groß (max. 2 MB).');
    if (!$dry) ab_check_frozen();
    $d = json_decode($json, true, 16);
    if (!is_array($d) || ($d['format'] ?? '') !== AB_DB_FORMAT || !is_array($d['bases'] ?? null)) throw new AbError('Kein gültiges Format „' . AB_DB_FORMAT . '“.');
    $rows = []; $skip = []; $seen = [];
    foreach (array_slice($d['bases'], 0, 500) as $b) {
        if (!is_array($b)) continue;
        $name = ab_line(ab_s($b['name'] ?? ''), 160);
        try { [$store, $url, $pid] = ab_db_import_url(ab_s($b['url'] ?? '')); } catch (AbError $e) { $skip[] = ($name ?: '?') . ': ' . $e->getMessage(); continue; }
        if ($name === '') { $skip[] = $url . ': Name fehlt'; continue; }
        $descFull = ab_plain(ab_s($b['description'] ?? ''), 200000);
        $creator = ab_line(ab_s($b['creator'] ?? ''), 80); $license = ab_line(ab_s($b['license_note'] ?? ''), 200);
        if (ab_is_adult($name, $descFull, $creator, $license, implode(' ', ab_strs($b['tags'] ?? [])))) { $skip[] = $name . ': 18+ – nicht übernommen'; continue; }
        try { $fields = ab_fav_fields($b); } catch (AbError $e) { $skip[] = $name . ': ' . $e->getMessage(); continue; }
        $h = ab_url_hash($url);
        if (isset($seen[$h])) { $skip[] = $name . ': doppelt in der Datei'; continue; }
        $seen[$h] = 1;
        $p = ab_product_by_url($url);
        if ($p) { $q = ab_db()->prepare('SELECT 1 FROM ab_bases WHERE product_id = ?'); $q->execute([$p['id']]); if ($q->fetchColumn()) { $skip[] = $name . ': schon vorhanden'; continue; } }
        $pcRaw = $b['price_cents'] ?? null;
        $pc = (is_int($pcRaw) || (is_string($pcRaw) && ctype_digit($pcRaw))) && (int)$pcRaw >= 0 && (int)$pcRaw < 100000000 ? (int)$pcRaw : null;
        $ppc = ab_s($b['perf_pc'] ?? ''); $ppq = ab_s($b['perf_quest'] ?? '');
        $rows[] = ['store' => $store, 'url' => $url, 'pid' => $pid, 'name' => $name, 'creator' => $creator, 'desc' => ab_cut($descFull, AB_DESC_MAX), 'price' => $pc,
            'cur' => ab_currency(ab_s($b['currency'] ?? '')), 'fields' => $fields, 'perf_pc' => isset(AB_PERF[$ppc]) ? $ppc : '',
            'perf_quest' => isset(AB_PERF[$ppq]) ? $ppq : '', 'license' => $license, 'product' => $p];
    }
    $res = ['new' => count($rows), 'skipped' => $skip, 'names' => array_slice(array_column($rows, 'name'), 0, 50), 'import_id' => 0];
    if ($dry || !$rows) return $res;
    $db = ab_db();
    $db->prepare("INSERT INTO ab_imports (user_id, kind, ts, n_new, n_skipped) VALUES (?, 'db', ?, ?, ?)")->execute([$uid, $now, count($rows), count($skip)]);
    $iid = (int)$db->lastInsertId();
    foreach ($rows as $r) {
        $pid = $r['product']['id'] ?? 0;
        if (!$pid) {
            $db->prepare('INSERT INTO ab_products (url, url_hash, store, store_product_id, name, creator_name, description, price_cents, currency, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$r['url'], ab_url_hash($r['url']), $r['store'], $r['pid'], $r['name'], $r['creator'], $r['desc'], $r['price'], $r['cur'], $now, $now]);
            $pid = (int)$db->lastInsertId();
        }
        $f = $r['fields'];
        $db->prepare("INSERT INTO ab_bases (product_id, status, categories, platform, features, tags, perf_pc, perf_quest, license_note, submitted_by, source, import_id, created, updated) VALUES (?, 'approved', ?, ?, ?, ?, ?, ?, ?, ?, 'json', ?, ?, ?)")
            ->execute([$pid, $f['categories'], $f['platform'], $f['features'], $f['tags'], $r['perf_pc'], $r['perf_quest'], $r['license'], $uid, $iid, $now, $now]);
    }
    audit('Avatar-Basen: JSON-Import', count($rows) . ' neu, ' . count($skip) . ' übersprungen (Import #' . $iid . ')');
    $res['import_id'] = $iid;
    return $res;
}
function ab_db_import_undo(int $iid): int {
    $db = ab_db();
    $st = $db->prepare("SELECT * FROM ab_imports WHERE id = ? AND kind = 'db' AND undone = 0"); $st->execute([$iid]);
    if (!$st->fetch()) throw new AbError('Import nicht gefunden oder schon rückgängig gemacht.');
    $ids = $db->prepare('SELECT id, product_id FROM ab_bases WHERE import_id = ?'); $ids->execute([$iid]);
    $rows = $ids->fetchAll(); $n = 0;
    foreach ($rows as $r) {
        $db->prepare('DELETE FROM ab_reports WHERE base_id = ?')->execute([(int)$r['id']]);
        $db->prepare('DELETE FROM ab_bases WHERE id = ?')->execute([(int)$r['id']]); $n++;
        $q = $db->prepare('SELECT COUNT(*) FROM ab_favs WHERE product_id = ?'); $q->execute([(int)$r['product_id']]);
        if ((int)$q->fetchColumn() === 0) $db->prepare('DELETE FROM ab_products WHERE id = ?')->execute([(int)$r['product_id']]);
    }
    $db->prepare('UPDATE ab_imports SET undone = 1 WHERE id = ?')->execute([$iid]);
    audit('Avatar-Basen: JSON-Import rückgängig', 'Import #' . $iid . ' – ' . $n . ' Einträge entfernt', 'warn');
    return $n;
}

// ---------------------------------------------------------------- Aufgabe, Datenschutz

/** Aufgabe „avatarbasen“: Preise gespeicherter Favoriten/freigegebener Basen höchstens 1×/Tag neu holen */
function ab_task(?int $now = null): string {
    $now = $now ?? time();
    if (ab_frozen() !== '') return 'pausiert (Not-Aus/Wartung)';
    $db = ab_db();
    $st = $db->prepare("SELECT id, url FROM ab_products WHERE blocked = 0 AND store IN ('jinxxy', 'gumroad', 'booth') AND fetched < ?
        AND (id IN (SELECT product_id FROM ab_favs) OR id IN (SELECT product_id FROM ab_bases WHERE status = 'approved')) ORDER BY fetched LIMIT " . AB_TASK_BATCH);
    $st->execute([$now - AB_REFRESH_AFTER]);
    $ok = 0; $err = 0; $chg = 0;
    foreach ($st->fetchAll() as $r) {
        $old = ab_product((int)$r['id']);
        try { $p = ab_fetch_product((string)$r['url'], 0, true, $now); $ok++; if ($old && $p['price_cents'] !== $old['price_cents']) $chg++; }
        catch (AbError $e) { $err++; }
    }
    $db->prepare('DELETE FROM ab_rate WHERE ts < ?')->execute([$now - 2 * 86400]);
    $db->prepare('DELETE FROM ab_pending WHERE expires < ?')->execute([$now]);
    return $ok . ' aktualisiert · ' . $chg . ' Preisänderungen · ' . $err . ' Fehler';
}
function ab_export_user(int $uid): array {
    $db = ab_db();
    $r = $db->prepare('SELECT base_id, reason, note, status, created FROM ab_reports WHERE user_id = ?'); $r->execute([$uid]);
    $s = $db->prepare('SELECT b.id, p.url, b.status, b.created FROM ab_bases b JOIN ab_products p ON p.id = b.product_id WHERE b.submitted_by = ?'); $s->execute([$uid]);
    return ['favorites' => ab_fav_export($uid), 'suggestions' => $s->fetchAll(), 'reports' => $r->fetchAll()];
}
function ab_delete_user(int $uid): void {
    $db = ab_db();
    $db->prepare('DELETE FROM ab_favs WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ab_lists WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ab_reports WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ab_rate WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ab_imports WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM ab_pending WHERE user_id = ?')->execute([$uid]);
    $db->prepare('UPDATE ab_bases SET submitted_by = NULL WHERE submitted_by = ?')->execute([$uid]);
}
