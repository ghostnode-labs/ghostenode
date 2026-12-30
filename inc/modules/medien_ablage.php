<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Ablage (Besitzerin 2026-12-23): Medien von medien.php direkt in den eigenen Ordner auf der Storage Box (Sub-Account, Basisordner
 * z. B. Bilder/Download) legen – NUR für das echte Konto der Besitzerin (nie „Ansicht als Rolle“, nie RootAdmin allein).
 *
 * Ablauf: Die Seite stellt für bereits gefilterte Beiträge je Datei einen signierten Beleg aus (HMAC über Konto, Zeit, Modus, Quelle, ID,
 * Original-URL, Dateityp, Tags, Titel). Der Browser reiht nur diese Belege ein (Tabelle medien_ablage). tools/medien-ablage.php (Minuten-Timer, als
 * Webseiten-Benutzer) prüft Konto, Tor, Minderjährigenschutz und Rechner erneut, lädt in eine Wegwerfdatei und legt sie per SFTP ab
 * (erst .gnma-N.teil, dann Umbenennen ohne Überschreiben). Zugangsdaten verschlüsselt (crypto_encrypt, Schlüssel data/keys/).
 * Sonderfall Kanal-Quelle (medien_tg.php, Quelle „tg“): der Beleg trägt statt einer Adresse nur den Verweis „tg:Kanal_Nummer“ und geht nie in
 * den HTTP-Weg (ma_url_ok/ma_fetch); geholt wird nur über den eigenen Lese-Dienst (mtg_current/mtg_fetch).
 */
require_once __DIR__ . '/medien.php';
require_once __DIR__ . '/medien_sftp.php';
require_once __DIR__ . '/age18acc.php';
require_once __DIR__ . '/nsfwsocial.php';
require_once __DIR__ . '/../core/netguard.php';

const MA_MAX_ADD = 200;
const MA_MAX_OPEN = 2000;
const MA_MAX_BYTES = 524288000;   // 500 MB je Datei
const MA_TRIES = 3;
const MA_KEEP = 2592000;          // fertige Einträge 30 Tage
const MA_MARGIN = 104857600;      // so viel Platz muss auf der Box übrig bleiben
const MA_BELEG_TTL = 86400;       // so lange nimmt das Einreihen einen Beleg an (Favoriten bekommen beim Anzeigen einen neuen)
const MA_LOCAL_RESERVE = 1073741824;   // so viel bleibt auf dem Server frei (zusätzlich zur größten erlaubten Datei)
const MA_WAIT_TOR = 'Ein Teil wartet: Der Bereich dafür ist gerade geschlossen.';
const MA_SETTING = 'medien_ablage_cfg';
const MA_NO_DOWNLOAD = ['youtube', 'twitch', 'iwara', 'strip'];   // nur eingebettet bzw. eigener Dienst
const MA_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'webm', 'mov'];
const MA_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif',
    'video/mp4' => 'mp4', 'video/x-m4v' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];
/** Rechner je Quelle (samt Unterdomains); GhostSocial-Quellen: die festen Listen aus nsfwsocial.php */
const MA_HOSTS = ['e621' => ['e621.net'], 'e926' => ['e926.net', 'e621.net'], 'danbooru' => ['donmai.us'], 'gelbooru' => ['gelbooru.com'], 'rule34' => ['rule34.xxx'],
    'yandere' => ['yande.re'], 'konachan' => ['konachan.com'], 'konachannet' => ['konachan.net'], 'waifuim' => ['waifu.im'], 'waifupics' => ['waifu.pics']];

/** Nur das echte Konto der Besitzerin – weder „Ansicht als Rolle“ noch RootAdmin (der Speicher gehört ihr) */
function ma_allowed(?array $u): bool { return acc18_is_real_owner($u); }

// ---------------------------------------------------------------- Namen, Rechner, Minderjährigenschutz

/** Windows-tauglicher Name <Quelle>_<ID>[_n].<Endung> – nur A–Z, 0–9, _ und - */
function ma_name(string $source, string $id, string $ext, int $n = 1): string {
    $c = fn(string $s) => trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', $s), '_');
    $base = substr(($c($source) ?: 'quelle') . '_' . ($c($id) ?: substr(hash('sha256', $id), 0, 12)), 0, 110);
    if ($n > 1) $base .= '_' . $n;
    if (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $base)) $base = 'x_' . $base;
    $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext));
    return $base . '.' . (in_array($ext, MA_EXT, true) ? $ext : 'bin');
}

/**
 * Unterordner im eigenen Speicher: genau eine Ebene, Windows-tauglich. „Main“ oder leer = Hauptordner ('').
 * Wirft NsfwError, wenn der Name nicht geht.
 */
function ma_folder(string $s): string {
    if (class_exists('Normalizer')) { $n = Normalizer::normalize($s, Normalizer::FORM_C); $s = $n === false ? '' : $n; }
    $s = trim((string)preg_replace('/ {2,}/', ' ', $s), ' ');
    if ($s === '' || mb_strtolower($s) === 'main') return '';
    if (mb_strlen($s) > 60 || strlen($s) > 180 || !preg_match('/^[\p{L}\p{N}_(][\p{L}\p{M}\p{N} _.()-]*$/Du', $s) || str_ends_with($s, '.') || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i', $s))
        throw new NsfwError('Dieser Ordnername geht nicht – erlaubt sind Buchstaben, Zahlen, Leerzeichen und _ - . ( ), höchstens 60 Zeichen.');
    return $s;
}
/** Merkzettel der Ordner (Datei im Arbeitsordner): box = Ordner auf der Storage Box, sfw = in SFW benutzt, letzter = zuletzt gewählt je Modus, zeit = Stand von box */
function ma_folder_store(?array $set = null): array {
    $f = ma_workdir() . '/ordner.json';
    $j = json_decode((string)@file_get_contents($f), true);
    $j = (is_array($j) ? $j : []) + ['box' => [], 'sfw' => [], 'letzter' => [], 'zeit' => 0];
    if ($set !== null) {
        $j = $set + $j;
        $n = $f . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($n, (string)json_encode($j, JSON_UNESCAPED_UNICODE)) === false || !@rename($n, $f)) @unlink($n);
    }
    return $j;
}
/** Merkzettel löschen (anderer oder kein Zugang, Konto gelöscht); $only18 = nur, was nicht aus SFW stammt */
function ma_folder_forget(bool $only18 = false): void {
    if (!$only18) { @unlink(ma_workdir() . '/ordner.json'); return; }
    $s = ma_folder_store();
    unset($s['letzter']['nsfw']);
    ma_folder_store(['box' => [], 'zeit' => 0, 'letzter' => $s['letzter']]);
}
/** Vergleichsform eines Ordnernamens: Groß-/Kleinschreibung, doppelte Leerzeichen und zerlegte Umlaute zählen nicht als Unterschied */
function ma_folder_key(string $s): string {
    try { return mb_strtolower(ma_folder($s)); } catch (NsfwError $e) { return mb_strtolower($s); }
}
/** Name aus der Liste, der in der Vergleichsform gleich ist, sonst der Name selbst */
function ma_folder_match(string $name, array $list): string {
    foreach ($list as $x) if (ma_folder_key((string)$x) === ma_folder_key($name)) return (string)$x;
    return $name;
}
/** Von der Seite gewählter Ordner, geprüft und wie vorhanden geschrieben. $all = false (SFW-Seite): nie verraten, wie ein anderer Ordner geschrieben ist */
function ma_folder_pick($wish, bool $all): string {
    $folder = ma_folder(is_string($wish) ? $wish : '');
    if ($folder === '') return '';
    $s = ma_folder_store();
    return ma_folder_match($folder, array_merge($all ? $s['box'] : [], $s['sfw']));
}
/** Zuletzt gewählten Ordner merken (je Modus) */
function ma_folder_remember(string $folder, bool $all): void {
    $s = ma_folder_store();
    ma_folder_store(['letzter' => [$all ? 'nsfw' : 'sfw' => $folder] + $s['letzter']]
        + ($folder !== '' && !$all && !in_array($folder, $s['sfw'], true) ? ['sfw' => array_slice(array_merge([$folder], $s['sfw']), 0, 200)] : []));
}
/** Auswahl für die Seite. SFW-Seite: nur Ordner, die schon für SFW benutzt wurden – sonst alle auf der Box (höchstens alle 10 Minuten neu gelesen; $quick = nie warten). */
function ma_folders(bool $all, bool $quick = false): array {
    $s = ma_folder_store();
    if ($all && !$quick && time() - (int)$s['zeit'] > 600 && ma_connected($c = ma_cfg()) && ($login = ma_login($c)) !== null && ($d = ma_box_dirs($login, $why, 15)) !== null) $s = ma_folder_store(['box' => $d, 'zeit' => time()]);
    $out = [];
    foreach ($all ? array_merge($s['box'], $s['sfw'], [(string)($s['letzter']['nsfw'] ?? '')]) : $s['sfw'] as $n) {
        try { if (($n = ma_folder((string)$n)) !== '') $out[mb_strtolower($n)] ??= $n; } catch (NsfwError $e) { /* Name, den wir nicht anlegen würden: nicht anbieten */ }
    }
    ksort($out, SORT_STRING);
    return ['ordner' => array_values($out), 'letzter' => (string)($s['letzter'][$all ? 'nsfw' : 'sfw'] ?? '')];
}

function ma_host_ok(string $host, string $mode, string $source): bool {
    $host = strtolower($host);
    if (!preg_match('/^[a-z0-9.-]+$/', $host)) return false;
    if ($mode === 'sfw' && !medien_sfw_host_ok($host)) return false;
    if (in_array($source, NSFW_SOCIAL_SOURCES, true)) return in_array($host, array_merge(NSFW_SOCIAL_IMG_HOSTS[$source] ?? [], NSFW_SOCIAL_VIDEO_HOSTS[$source] ?? []), true);
    foreach (MA_HOSTS[$source] ?? [] as $h) if ($host === $h || substr($host, -strlen($h) - 1) === '.' . $h) return true;
    $b = strtolower((string)parse_url(setting('nsfw_base_' . $source, ''), PHP_URL_HOST));   // Spiegel-/Test-Basis wie beim Bild-Proxy
    return $b !== '' && $b === $host;
}
function ma_url_ok(string $u, string $mode, string $source): bool {
    return strlen($u) <= 2000 && preg_match('#^https://#i', $u) === 1 && preg_match('/["\'<>\s\\\\]/', $u) === 0 && ma_host_ok((string)parse_url($u, PHP_URL_HOST), $mode, $source);
}

/** Minderjährigenschutz (immer, auch bei „Filter: aus“) und Blacklist wie in der Ansicht dieser Person */
function ma_minor_ok(array $pl, int $uid): bool {
    $old = $GLOBALS['__nsfw_owner_free'] ?? null;
    $GLOBALS['__nsfw_owner_free'] = $pl['m'] === 'nsfw' && !medien_owner_filter_on($uid);
    $tags = array_map(fn($t) => nsfw_norm_tag((string)$t), (array)$pl['g']);
    $ok = nsfw_allowed(['tags' => $tags, 'title' => (string)$pl['t'], 'rating' => (string)$pl['r']], $pl['m'] === 'sfw' ? 'safe' : 'all')
        && !array_intersect($tags, array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST));
    if ($ok && $pl['q'] === 'pixiv') { require_once __DIR__ . '/nsfwpixiv.php'; $ok = !nsfw_pixiv_blocked([(string)$pl['t']], array_map('strval', (array)$pl['g'])); }   // dort zusätzlich japanische Begriffe
    $GLOBALS['__nsfw_owner_free'] = $old;
    return $ok;
}

// ---------------------------------------------------------------- Belege

function ma_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function ma_sign(array $pl): string {
    $b = ma_b64((string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $b . '.' . substr(hash_hmac('sha256', 'medien-ablage-v1|' . $b, nsfw_proxy_secret()), 0, 40);
}
/** → Inhalt eines gültigen Belegs dieses Kontos oder null. $fresh = true: höchstens MA_BELEG_TTL alt (Einreihen, Merken); sonst zählt nur die Unterschrift. */
function ma_verify(string $token, int $uid, bool $fresh = false): ?array {
    [$b, $s] = explode('.', $token, 2) + [1 => ''];
    if (strlen($token) > 12000 || !hash_equals(substr(hash_hmac('sha256', 'medien-ablage-v1|' . $b, nsfw_proxy_secret()), 0, 40), $s)) return null;
    $pl = json_decode((string)base64_decode(strtr($b, '-_', '+/')), true);
    if (!is_array($pl) || !in_array($pl['m'] ?? '', ['sfw', 'nsfw'], true)) return null;
    foreach (['q', 'i', 'u', 'e', 't', 'r'] as $k) if (!is_string($pl[$k] ?? null)) return null;
    if (!is_array($pl['g'] ?? null) || !is_int($pl['n'] ?? null) || !is_int($pl['b'] ?? null) || !is_int($pl['z'] ?? null)) return null;
    if ($pl['q'] === 'tg' && ($pl['u'] !== 'tg:' . $pl['i'] || !preg_match('/^[cg][0-9]{1,19}_[1-9][0-9]{0,9}$/D', $pl['i']))) return null;
    if ($uid <= 0 || $pl['b'] !== $uid || ($fresh && (time() - $pl['z'] > MA_BELEG_TTL || $pl['z'] > time() + 300))) return null;
    return $pl;
}

function ma_ext_of(string $url, string $fallback): string {
    $e = strtolower(pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
    if (in_array($e, MA_EXT, true)) return $e;
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    return in_array($q['format'] ?? '', MA_EXT, true) ? $q['format'] : $fallback;
}

/** Originaldateien eines Beitrags → [[url, endung], …] (höchstens 20) */
function ma_files(array $p): array {
    $src = (string)($p['provider'] ?? '');
    if (in_array($src, MA_NO_DOWNLOAD, true)) return [];
    $media = in_array($src, NSFW_SOCIAL_SOURCES, true) ? array_values(array_filter((array)($p['media'] ?? []), fn($m) => is_array($m) && ($m['src'] ?? '') !== '')) : [];
    $url = (string)($p['url'] ?? '');
    if (count($media) > 1 || ($media && ($src !== 'pixiv') && in_array($src, NSFW_SOCIAL_SOURCES, true))) {
        return array_map(fn($m) => [(string)$m['src'], ma_ext_of((string)$m['src'], ($m['t'] ?? '') === 'image' ? 'jpg' : 'mp4')], array_slice($media, 0, 20));
    }
    $ext = ma_ext_of($url, strtolower((string)($p['ext'] ?? '')));
    return in_array($ext, MA_EXT, true) ? [[$url, $ext]] : [];
}

/** Belege für einen frisch gefilterten Beitrag → ['f' => [['t' => Beleg, 'n' => Name]]] oder null */
function ma_issue(array $p, string $mode, int $uid): ?array {
    $src = (string)($p['provider'] ?? '');
    $id = (string)($p['id'] ?? '');
    $out = [];
    foreach (ma_files($p) as $i => [$url, $ext]) {
        if (!ma_url_ok($url, $mode, $src)) continue;
        $pl = ['b' => $uid, 'z' => time(), 'm' => $mode, 'q' => $src, 'i' => $id, 'n' => $i + 1, 'u' => $url, 'e' => $ext, 'r' => (string)($p['rating'] ?? 'e'),
            't' => mb_substr((string)($p['title'] ?? ''), 0, 200), 'g' => array_slice(array_values(array_map('strval', (array)($p['tags'] ?? []))), 0, 120)];
        if (!ma_minor_ok($pl, $uid)) return null;
        $out[] = ['t' => ma_sign($pl), 'n' => ma_name($src, $id, $ext, $i + 1)];
    }
    return $out ? ['f' => $out] : null;
}

/** Beleg für einen Beitrag der Kanal-Quelle: nur Verweis, Konto, Zeit, Stufe. $adult = Kanal ist „18“, $mode = Modus der Seite. */
function ma_issue_tg(string $ref, string $mime, bool $adult, string $mode, int $uid): ?array {
    $ext = MA_MIME[$mime] ?? '';
    if ($ext === '') return null;
    $pl = ['b' => $uid, 'z' => time(), 'm' => $adult || $mode === 'nsfw' ? 'nsfw' : 'sfw', 'q' => 'tg', 'i' => $ref, 'n' => 1, 'u' => 'tg:' . $ref, 'e' => $ext,
        'r' => $adult ? 'e' : 's', 't' => '', 'g' => []];
    return ['t' => ma_sign($pl), 'n' => ma_tg_name($ref, $ext)];
}

/** Neutraler Dateiname ohne Quelle und Kanalnummer, je Beitrag immer derselbe (Doppelte werden erkannt) */
function ma_tg_name(string $ref, string $ext): string {
    return (in_array($ext, ['mp4', 'webm', 'mov'], true) ? 'video_' : 'bild_') . substr(hash_hmac('sha256', 'medien-ablage-kanal|' . $ref, nsfw_proxy_secret()), 0, 16)
        . '.' . (in_array($ext, MA_EXT, true) ? $ext : 'bin');
}

/** Einreihen: darf die Kanal-Quelle JETZT für diese Seite? („18“ nur mit vollem Tor; der Kanal selbst wird beim Lauf frisch geprüft) */
function ma_tg_add_ok(array $u, array $G, array $pl): bool {
    require_once __DIR__ . '/medien_tg.php';
    $scope = mtg_scope($u, $G);
    return $scope !== '' && ($pl['r'] === 's' || ($pl['m'] === 'nsfw' && $scope === 'all'));
}

/** schon gespeicherte Beiträge: ['quelle:id' => true] */
function ma_saved_map(int $uid): array {
    $saved = [];
    $st = site_db()->prepare("SELECT quelle, post_id FROM medien_ablage WHERE user_id = ? AND status IN ('fertig', 'da')");
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $saved[$r['quelle'] . ':' . $r['post_id']] = true;
    return $saved;
}

/** Belege, die ein Beitrag aus dem Browser mitbringt, für den Favoriten merken (nur gültige zum selben Beitrag) */
function ma_fav_tokens(string $rawJson, int $uid): array {
    $p = json_decode($rawJson, true);
    if (!is_array($p)) return [];
    $out = [];
    foreach (array_slice((array)($p['dl']['f'] ?? []), 0, 20) as $f) {
        $t = (string)($f['t'] ?? '');
        $pl = ma_verify($t, $uid, true);
        if ($pl !== null && $pl['q'] === (string)($p['provider'] ?? '') && $pl['i'] === (string)($p['id'] ?? '')) $out[] = $t;
    }
    return $out;
}

/**
 * Antwort einer Suche bzw. der Favoriten um „dl“ ergänzen (nur für die Besitzerin aufgerufen). $fresh = true: Beiträge kommen gerade von der
 * Quelle durch den Filter ⇒ neue Belege. Sonst (Favoriten aus dem Browser) nur, was beim Merken als gültiger Beleg dabei war.
 */
function ma_annotate(array $posts, string $mode, int $uid, bool $fresh): array {
    $saved = ma_saved_map($uid);
    foreach ($posts as &$p) {
        $stored = (array)($p['dlt'] ?? []);
        unset($p['dlt'], $p['dl']);
        $dl = null;
        if ($fresh) $dl = ma_issue($p, $mode, $uid);
        else {
            $files = [];
            foreach ($stored as $t) {
                $pl = ma_verify((string)$t, $uid);
                if ($pl !== null && $pl['m'] === $mode && $pl['q'] === ($p['provider'] ?? '') && $pl['i'] === (string)($p['id'] ?? '') && ma_url_ok($pl['u'], $mode, $pl['q']) && ma_minor_ok($pl, $uid))
                    $files[] = ['t' => ma_sign(['z' => time()] + $pl), 'n' => ma_name($pl['q'], $pl['i'], $pl['e'], $pl['n'])];
            }
            if ($files) $dl = ['f' => $files];
        }
        if ($dl) $p['dl'] = $dl + ['s' => isset($saved[($p['provider'] ?? '') . ':' . ($p['id'] ?? '')])];
    }
    unset($p);
    return $posts;
}

/** Gemerkte Belege nie ausgeben, wenn die Ablage für diese Sitzung nicht gilt („Ansicht als Rolle“, früheres Besitz-Konto) */
function ma_strip(array $posts): array {
    foreach ($posts as &$p) if (is_array($p)) unset($p['dl'], $p['dlt']);
    unset($p);
    return $posts;
}

// ---------------------------------------------------------------- Warteschlange

/** Einreihen: nur gültige Belege; $folder = Unterordner ('' = Hauptordner). → ['neu', 'schon', 'abgelehnt'] */
function ma_add(array $u, array $G, array $tokens, string $folder = ''): array {
    $uid = (int)$u['id'];
    if (!$tokens) throw new NsfwError('Nichts ausgewählt.');
    if (count($tokens) > MA_MAX_ADD) throw new NsfwError('Höchstens ' . MA_MAX_ADD . ' Dateien auf einmal.');
    $db = site_db();
    $q = $db->prepare("SELECT COUNT(*) FROM medien_ablage WHERE user_id = ? AND status IN ('neu', 'laedt')");
    $q->execute([$uid]);
    $open = (int)$q->fetchColumn();
    $dup = $db->prepare("SELECT ordner FROM medien_ablage WHERE user_id = ? AND quelle = ? AND post_id = ? AND url = ? AND status <> 'fehler'");
    $ins = $db->prepare("INSERT INTO medien_ablage (user_id, modus, quelle, post_id, url, name, beleg, ordner, status, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'neu', ?)");
    $res = ['neu' => 0, 'schon' => 0, 'abgelehnt' => 0];
    foreach ($tokens as $t) {
        $pl = is_string($t) ? ma_verify($t, $uid, true) : null;
        // 18+-Beleg nur, solange der 18+-Modus JETZT offen ist (Verified 18+, NSFW an, Not-Aus, Auszeit)
        if ($pl === null || ($pl['m'] === 'nsfw' && !ma_nsfw_now($u, $G))
            || !($pl['q'] === 'tg' ? ma_tg_add_ok($u, $G, $pl) : ma_url_ok($pl['u'], $pl['m'], $pl['q']) && ma_minor_ok($pl, $uid))) { $res['abgelehnt']++; continue; }
        $dup->execute([$uid, $pl['q'], $pl['i'], $pl['u']]);
        if (in_array(ma_folder_key($folder), array_map('ma_folder_key', $dup->fetchAll(PDO::FETCH_COLUMN)), true)) {   // Vergleich hier, nicht in der Datenbank: MariaDB hielte „Füchse“ und „Fuchse“ für gleich
            $res['schon']++; continue;
        }
        if ($open >= MA_MAX_OPEN) throw new NsfwError('Die Warteschlange ist voll (' . MA_MAX_OPEN . ' offene Aufträge) – bitte warten.');
        $ins->execute([$uid, $pl['m'], mb_substr($pl['q'], 0, 30), mb_substr($pl['i'], 0, 80), $pl['u'], $pl['q'] === 'tg' ? ma_tg_name($pl['i'], $pl['e']) : ma_name($pl['q'], $pl['i'], $pl['e'], $pl['n']), $t, $folder, time()]);
        $open++; $res['neu']++;
    }
    return $res;
}

/** Ist der 18+-Teil jetzt offen (Seite: Modus + Auszeit)? */
function ma_nsfw_now(array $u, array $G): bool {
    if (($G['mode'] ?? '') !== 'nsfw' || !medien_nsfw_allowed($u)) return false;
    require_once __DIR__ . '/auszeit18.php';
    return empty(az18_eval($u)['locked']);
}

/**
 * Fortschritt des laufenden Auftrags (kleine Datei im Arbeitsordner, nie Namen oder Adressen): $phase = holen (von der Quelle) | ablegen (in den
 * Speicher), $total 0 = unbekannt. Höchstens zweimal je Sekunde geschrieben, erst daneben und dann umbenannt. $id 0 = nichts läuft.
 */
function ma_progress(int $id, string $phase = '', int $bytes = 0, int $total = 0, bool $force = false): void {
    static $last = 0.0;
    $f = ma_workdir() . '/fortschritt.json';
    if ($id <= 0) { @unlink($f); $last = 0.0; return; }
    if (!$force && microtime(true) - $last < 0.5) return;
    $last = microtime(true);
    if (@file_put_contents($f . '.neu', (string)json_encode(['id' => $id, 'phase' => $phase, 'bytes' => $bytes, 'gesamt' => $total, 'zeit' => round($last, 2)])) !== false) @rename($f . '.neu', $f);
}
/** → ['phase', 'bytes', 'gesamt', 'zeit'] zu genau diesem Auftrag oder null (nichts da oder älter als 90 s) */
function ma_progress_read(int $id): ?array {
    $j = json_decode((string)@file_get_contents(ma_workdir() . '/fortschritt.json'), true);
    if (!is_array($j) || (int)($j['id'] ?? 0) !== $id || time() - (int)($j['zeit'] ?? 0) > 90) return null;
    $total = max(0, (int)($j['gesamt'] ?? 0));
    $bytes = max(0, (int)($j['bytes'] ?? 0));
    return ['phase' => ($j['phase'] ?? '') === 'ablegen' ? 'ablegen' : 'holen', 'bytes' => $total ? min($bytes, $total) : $bytes, 'gesamt' => $total, 'zeit' => (float)$j['zeit']];
}
/** Rechte Leiste live: der laufende Auftrag (mit „lauf“ = Fortschritt), die nächsten zwei wartenden, dann die zuletzt fertigen – zusammen höchstens sechs */
function ma_live(int $uid, bool $all): array {
    $out = [];
    foreach (["status = 'laedt' ORDER BY id LIMIT 1", "status = 'neu' ORDER BY id LIMIT 2", "status IN ('fertig', 'da', 'fehler') ORDER BY done DESC, id DESC LIMIT 6"] as $w) {
        $q = site_db()->prepare('SELECT id, name, ordner, status, bytes FROM medien_ablage WHERE user_id = ?' . ($all ? '' : " AND modus = 'sfw'") . ' AND ' . $w);
        $q->execute([$uid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $x = ['id' => (int)$r['id'], 'name' => ($r['ordner'] !== '' ? $r['ordner'] . '/' : '') . $r['name'], 'status' => (string)$r['status'], 'bytes' => (int)$r['bytes']];
            if ($r['status'] === 'laedt') $x['lauf'] = ma_progress_read((int)$r['id']);
            $out[] = $x;
        }
    }
    return array_slice($out, 0, 6);
}

/** Stand der letzten 24 Stunden und aller offenen Aufträge. $all = false (Seite nicht im zweiten Modus): nur SFW-Aufträge – Zahlen, Namen und Hinweise. */
function ma_status(int $uid, bool $all): array {
    $db = site_db();
    $only = $all ? '' : " AND modus = 'sfw'";
    $q = $db->prepare("SELECT status, COUNT(*) AS n FROM medien_ablage WHERE user_id = ? AND (created >= ? OR status IN ('neu', 'laedt'))$only GROUP BY status");
    $q->execute([$uid, time() - 86400]);
    $n = ['neu' => 0, 'laedt' => 0, 'fertig' => 0, 'da' => 0, 'fehler' => 0];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $n[$r['status']] = (int)$r['n'];
    $e = $db->prepare("SELECT id, name, fehler FROM medien_ablage WHERE user_id = ? AND status = 'fehler' AND created >= ?$only ORDER BY id DESC LIMIT 50");
    $e->execute([$uid, time() - 86400]);
    $c = ma_cfg();
    return ['offen' => $n['neu'] + $n['laedt'], 'gespeichert' => $n['fertig'] + $n['da'], 'gesamt' => array_sum($n), 'fehler' => $n['fehler'],
        'liste' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'grund' => (string)$r['fehler']], $e->fetchAll(PDO::FETCH_ASSOC)),
        'hinweis' => $n['neu'] + $n['laedt'] > 0 && ($all || ($c['wait'] ?? '') !== MA_WAIT_TOR) ? (string)($c['wait'] ?? '') : '', 'verbunden' => ma_connected($c)];
}
function ma_retry(int $uid, array $ids, bool $all): int {
    $q = site_db()->prepare("UPDATE medien_ablage SET status = 'neu', versuche = 0, fehler = '' WHERE id = ? AND user_id = ? AND status = 'fehler'" . ($all ? '' : " AND modus = 'sfw'"));
    $n = 0;
    foreach (array_slice($ids, 0, MA_MAX_ADD) as $id) { $q->execute([(int)$id, $uid]); $n += $q->rowCount(); }
    return $n;
}

const MA_LOG_PAGE = 50;
/** Download-Verlauf: neueste zuerst, seitenweise ab $before (Nummer), $what = alle|fehler|offen. $all = false: nur SFW-Aufträge (wie ma_status) */
function ma_log(int $uid, bool $all, string $what, int $before): array {
    $w = ['fehler' => " AND status = 'fehler'", 'offen' => " AND status IN ('neu', 'laedt')"][$what] ?? '';
    $q = site_db()->prepare('SELECT id, quelle, name, ordner, status, fehler, bytes, created, done FROM medien_ablage WHERE user_id = ?' . ($all ? '' : " AND modus = 'sfw'") . $w
        . ($before > 0 ? ' AND id < ' . $before : '') . ' ORDER BY id DESC LIMIT ' . (MA_LOG_PAGE + 1));
    $q->execute([$uid]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > MA_LOG_PAGE;
    return ['mehr' => $more, 'liste' => array_map(fn($r) => ['id' => (int)$r['id'], 'quelle' => $r['quelle'] === 'tg' ? 'Telegram' : (string)(NSFW_PROVIDERS[$r['quelle']][0] ?? $r['quelle']), 'name' => ($r['ordner'] !== '' ? $r['ordner'] . '/' : '') . $r['name'], 'status' => (string)$r['status'],
        'grund' => (string)$r['fehler'], 'bytes' => (int)$r['bytes'], 'am' => (int)($r['done'] ?: $r['created'])], array_slice($rows, 0, MA_LOG_PAGE))];
}

// ---------------------------------------------------------------- Einstellungen (Storage Box)

/** Rohtext aus der Datenbank (nie der Zwischenspeicher: der Hintergrund-Lauf dauert Minuten, währenddessen kann sich alles ändern) */
function ma_cfg_raw(): string {
    $q = site_db()->prepare('SELECT value FROM settings WHERE key = ?');
    $q->execute([MA_SETTING]);
    $v = $q->fetchColumn(); $q->closeCursor();
    return $v === false ? '' : (string)$v;
}
/** Zugang – gilt nur für das Konto, das ihn eingetragen hat, solange es das der Besitzerin ist (sonst leer) */
function ma_cfg(?string $raw = null): array {
    $c = json_decode($raw ?? ma_cfg_raw(), true);
    return is_array($c) && (int)($c['uid'] ?? 0) > 0 && (int)$c['uid'] === roles_owner_id() ? $c : [];
}
/** Einzelne Felder ändern, NUR wenn noch derselbe Zugang gespeichert ist ($c) – ein inzwischen entfernter oder neuer Zugang bleibt, wie er ist */
function ma_cfg_patch(array $c, array $set): bool {
    for ($i = 0; $i < 3; $i++) {
        $raw = ma_cfg_raw(); $now = ma_cfg($raw);
        if (!$now || ($now['pw'] ?? null) !== ($c['pw'] ?? null) || ($now['host'] ?? '') !== ($c['host'] ?? '')) return false;
        $new = (string)json_encode($set + $now, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($new === $raw) return true;
        $q = site_db()->prepare('UPDATE settings SET value = ? WHERE key = ? AND value = ?');
        $q->execute([$new, MA_SETTING, $raw]);
        if ($q->rowCount() > 0) { $s = &setting_cache(); $s[MA_SETTING] = $new; return true; }
    }
    return false;
}
function ma_cfg_store(array $c): void { set_setting(MA_SETTING, $c ? (string)json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''); }
function ma_connected(?array $c = null): bool { $c = $c ?? ma_cfg(); return !empty($c['user']) && !empty($c['pw']) && !empty($c['known']) && !empty($c['ok']); }

/** belegte Sub-Accounts (vom Root-Script geschrieben, ohne Geheimnisse) → [Benutzer => Zweck] oder null, wenn die Liste fehlt */
function ma_used(): ?array {
    $f = (string)($GLOBALS['__ma_belegt'] ?? '/var/lib/ghostnode/medien-ablage-belegt.json');
    $j = @is_readable($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($j) && is_array($j['users'] ?? null) ? $j['users'] : null;
}

/** Speichern (Passwort leer = behalten). → Hinweistext */
function ma_cfg_save(array $in): string {
    $host = strtolower(trim((string)($in['host'] ?? '')));
    $user = strtolower(trim((string)($in['user'] ?? '')));
    $pw = (string)($in['password'] ?? '');
    if (!preg_match('/^u\d{1,12}-sub\d{1,4}$/D', $user)) throw new NsfwError('Benutzer: bitte einen Sub-Account der Form uNNNNN-subN (nie das Hauptkonto).');
    if (!preg_match('/^u\d{1,12}-sub\d{1,4}\.your-storagebox\.de$/D', $host) || $host !== $user . '.your-storagebox.de') throw new NsfwError('Rechnername: bitte ' . $user . '.your-storagebox.de (muss zum Benutzer passen).');
    // Die Storagebox-Galerie (nur lesen) hat ihren eigenen Sub-Account – nie derselbe
    if ((string)(json_decode((string)setting('medien_box_cfg', ''), true)['user'] ?? '') === $user) throw new NsfwError('Dieser Sub-Account ist schon vergeben – bitte einen eigenen anlegen.');   // ohne Zweck: diese Karte gibt es auch ohne 18+
    $used = ma_used();
    if ($used !== null && isset($used[$user])) throw new NsfwError('Dieser Sub-Account ist schon vergeben (' . mb_substr((string)$used[$user], 0, 80) . ') – bitte einen eigenen anlegen.');
    $c = ma_cfg();
    $same = ($c['host'] ?? '') === $host && ($c['user'] ?? '') === $user;
    if ($pw === '' && (!$same || empty($c['pw']))) throw new NsfwError('Bitte das Passwort des Sub-Accounts eingeben.');
    if (strlen($pw) > 200 || preg_match('/[\x00\r\n]/', $pw)) throw new NsfwError('Dieses Passwort geht nicht.');
    if ($pw !== '' && !function_exists('openssl_encrypt')) throw new NsfwError('Verschlüsselung fehlt (PHP-Erweiterung openssl) – nicht gespeichert.');
    $new = ['uid' => roles_owner_id(), 'host' => $host, 'user' => $user, 'pw' => $pw !== '' ? crypto_encrypt('medien_ablage', $pw) : $c['pw'], 'known' => $same ? (string)($c['known'] ?? '') : '',
        'ok' => 0, 'msg' => '', 'wait' => '', 'at' => time()];
    ma_cfg_store($new);
    if (!$same) ma_folder_forget();   // anderer Speicher: seine Ordner sind andere
    audit('Medien-Speicher: Zugang geändert');
    return 'Gespeichert. Jetzt „Verbindung testen“.' . ($used === null ? ' Hinweis: Ob der Sub-Account schon für Backup oder GhostCloud benutzt wird, ließ sich nicht prüfen.' : '');
}
function ma_cfg_remove(): void { ma_cfg_store([]); ma_folder_forget(); audit('Medien-Speicher: Zugang entfernt'); }

/** Zugang mit entschlüsseltem Passwort oder null */
function ma_login(array $c): ?array {
    $pw = isset($c['pw']) ? crypto_decrypt('medien_ablage', (string)$c['pw']) : null;
    return is_string($pw) && !empty($c['known']) && !empty($c['host']) && !empty($c['user']) ? ['host' => $c['host'], 'user' => $c['user'], 'pass' => $pw, 'known' => $c['known']] : null;
}

/** Verbindung testen (≤ 15 s): Hostschlüssel (beim ersten Mal bestätigen), Schreiben, Lesen, Löschen. → Antwort für die Seite */
function ma_test(string $confirm = ''): array {
    $c = ma_cfg();
    if (empty($c['user']) || empty($c['pw'])) throw new NsfwError('Zuerst Rechnername, Benutzer und Passwort speichern.');
    $start = microtime(true);
    if (empty($c['known'])) {
        $k = ma_keyscan($c['host'], 6);
        if ($k === null) return ['ok' => false, 'msg' => MA_SFTP_MSG['netz']];
        if (!in_array($k['fp'], MA_HOSTKEYS, true)) return ['ok' => false, 'msg' => 'Fingerabdruck ' . $k['fp'] . ' stimmt nicht mit dem von Hetzner veröffentlichten überein – abgebrochen.'];
        if ($confirm !== $k['fp']) return ['ok' => false, 'confirm' => $k['fp'], 'msg' => 'Erste Verbindung: Fingerabdruck ' . $k['fp'] . ' (ED25519) – er stimmt mit dem von Hetzner veröffentlichten überein.'];
        $c['known'] = $k['line'];
        if (!ma_cfg_patch($c, ['known' => $k['line']])) throw new NsfwError('Der Zugang wurde gerade geändert – bitte noch einmal testen.');
    }
    $login = ma_login($c);
    if ($login === null) throw new NsfwError('Das gespeicherte Passwort ist nicht lesbar – bitte neu eingeben.');
    $work = ma_workdir();
    $name = '.gnma-pruef-' . bin2hex(random_bytes(5));
    $a = $work . '/' . $name; $b = $a . '.zurueck';
    $body = 'GhostNode Medien-Ablage ' . bin2hex(random_bytes(8)) . "\n";
    file_put_contents($a, $body);
    $left = max(4, (int)(15 - (microtime(true) - $start)));
    $r = ma_sftp(['put ' . ma_q($a) . ' ' . ma_q($name), 'get ' . ma_q($name) . ' ' . ma_q($b), 'rm ' . ma_q($name)], $login, $left);
    $why = ma_sftp_error($r);
    $good = $why === '' && is_file($b) && file_get_contents($b) === $body;
    @unlink($a); @unlink($b);
    $msg = $good ? '' : (MA_SFTP_MSG[$why ?: 'fehler']);
    if (!ma_cfg_patch($c, ['ok' => $good ? 1 : 0, 'msg' => $msg, 'at' => time()])) throw new NsfwError('Der Zugang wurde gerade geändert – bitte noch einmal testen.');
    return ['ok' => $good, 'msg' => $good ? 'Verbunden – Schreiben, Lesen und Löschen gehen.' : $msg];
}

// ---------------------------------------------------------------- Aktionen der Seite (nur nach ma_allowed aufrufen)

function ma_api(array $u, array $G, string $act, array $in): array {
    $uid = (int)$u['id'];
    // „seite“ = Modus der anfragenden Seite: eine SFW-Seite bekommt nur SFW-Einträge, auch wenn inzwischen umgeschaltet wurde. Der Wert kann nur einschränken.
    $all = ma_nsfw_now($u, $G) && (!isset($in['seite']) || $in['seite'] === 'nsfw');
    switch ($act) {
        case 'ablage_add':
            $tok = json_decode((string)($in['tokens'] ?? ''), true);
            $folder = ma_folder_pick($in['ordner'] ?? '', $all);
            $r = ma_add($u, $G, is_array($tok) ? array_values($tok) : [], $folder);
            if ($r['neu'] + $r['schon'] > 0) ma_folder_remember($folder, $all);
            return $r + ['ordner' => $folder, 'stand' => ma_status($uid, $all) + ['live' => ma_live($uid, $all)]];
        case 'ablage_ordner':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // der Blick auf die Box kann ein paar Sekunden dauern
            return ma_folders($all, !empty($in['schnell']));
        case 'ablage_status':
            return ['stand' => ma_status($uid, $all) + ['live' => ma_live($uid, $all)]];
        case 'ablage_verlauf':
            return ma_log($uid, $all, (string)($in['was'] ?? 'alle'), max(0, (int)($in['vor'] ?? 0)));
        case 'ablage_retry':
            $ids = json_decode((string)($in['ids'] ?? ''), true);
            return ['neu' => ma_retry($uid, is_array($ids) ? $ids : [], $all), 'stand' => ma_status($uid, $all)];
        case 'ablage_cfg':
            if (!empty($in['remove'])) { ma_cfg_remove(); return ['ok' => true, 'msg' => 'Zugang entfernt.', 'card' => ma_card_state()]; }
            $msg = ma_cfg_save($in);
            return ['ok' => true, 'msg' => $msg, 'card' => ma_card_state()];
        case 'ablage_test':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            @set_time_limit(40);
            return ma_test((string)($in['confirm'] ?? '')) + ['card' => ma_card_state()];
    }
    throw new NsfwError('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Holen & Ablegen (Kommandozeile)

/** Original in die offene Datei $fh laden (nur erlaubte Rechner, jeder Sprung neu geprüft, ≤ 500 MB) → Endung nach echtem Inhalt. $tick(Bytes, Gesamt oder 0) bei jedem Stück. */
function ma_fetch(string $url, string $mode, string $source, $fh, ?callable $tick = null): string {
    $n = 0; $big = false;
    $pix = $source === 'pixiv';
    $head = ['Accept: image/*,video/*'];
    if ($pix) $head[] = 'Referer: https://www.pixiv.net/';
    $test = (array)($GLOBALS['__ma_net'] ?? []);   // Test-Haken: lokaler Test-Webserver und kleinere Grenze
    $max = (int)($test['max'] ?? ($pix ? 15728640 : MA_MAX_BYTES));
    $write = function ($c, $d) use (&$n, &$big, $fh, $max, $tick) {
        if ((int)curl_getinfo($c, CURLINFO_RESPONSE_CODE) !== 200) return strlen($d);   // Weiterleitungen/Fehlerseiten nie in die Datei
        $n += strlen($d);
        if ($n > $max) { $big = true; return 0; }
        if ($tick) $tick($n, max(0, (int)curl_getinfo($c, CURLINFO_CONTENT_LENGTH_DOWNLOAD)));
        return (int)fwrite($fh, $d);
    };
    $r = net_fetch($url, $test + ['schemes' => ['https'], 'ports' => [443], 'connect' => 10, 'timeout' => 480, 'redirects' => $pix ? 0 : 3, 'max' => $max, 'headers' => $head,
        'agent' => nsfw_user_agent(), 'host_ok' => fn(string $h) => ma_host_ok($h, $mode, $source),
        'curl' => [CURLOPT_WRITEFUNCTION => $write, CURLOPT_ENCODING => 'identity', CURLOPT_LOW_SPEED_LIMIT => 2048, CURLOPT_LOW_SPEED_TIME => 60]]);
    if ($big) throw new RuntimeException('Datei größer als ' . ($max >> 20) . ' MB.');
    if ((int)$r['code'] !== 200 || $r['error'] !== '') throw new RuntimeException($r['error'] === 'Antwort zu groß.' ? 'Datei größer als ' . ($max >> 20) . ' MB.' : 'Laden fehlgeschlagen (' . ((int)$r['code'] ? 'HTTP ' . (int)$r['code'] : mb_substr((string)$r['error'], 0, 100)) . ').');
    fflush($fh);
    if (ftell($fh) === 0 && (string)$r['body'] !== '') fwrite($fh, (string)$r['body']);   // Test-Haken net_fetch liefert den Inhalt direkt
    $size = ftell($fh);
    $len = $r['headers']['content-length'] ?? null;
    if ($len !== null && empty($r['headers']['content-encoding']) && (int)$len !== $size) throw new RuntimeException('Datei unvollständig geladen.');
    if ($size < 1 || $size > $max) throw new RuntimeException($size < 1 ? 'Die Quelle hat nichts geliefert.' : 'Datei größer als ' . ($max >> 20) . ' MB.');
    rewind($fh);
    $start = (string)fread($fh, 65536);
    $mime = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($start) : '';
    if (!isset(MA_MIME[$mime])) throw new RuntimeException('Keine Bild-, GIF- oder Videodatei.');
    return MA_MIME[$mime];
}

/** Ein Lauf (Minuten-Timer). → Textzeile für das Protokoll (ohne Geheimnisse, ohne Adressen) */
function ma_run(int $budget = 540): string {
    $db = site_db();
    $db->prepare("DELETE FROM medien_ablage WHERE status IN ('fertig', 'da', 'fehler') AND created < ?")->execute([time() - MA_KEEP]);   // auch ohne Zugang
    $c = ma_cfg();
    $login = ma_login($c);
    if ($login === null) return '';   // ohne Zugang sofort fertig
    $login['mux'] = true;
    $work = ma_workdir();
    $lock = fopen($work . '/lauf.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'läuft schon';
    // abgebrochener Lauf (die Sperre ist unsere): zählt als Versuch, sonst käme eine Datei, die jeden Lauf sprengt, ewig wieder als erste dran
    $db->exec("UPDATE medien_ablage SET status = CASE WHEN versuche + 1 >= " . MA_TRIES . " THEN 'fehler' ELSE 'neu' END, fehler = 'Der Lauf wurde unterbrochen.', versuche = versuche + 1 WHERE status = 'laedt'");
    if (!(int)$db->query("SELECT COUNT(*) FROM medien_ablage WHERE status = 'neu'")->fetchColumn()) return '';
    $why = null;
    $names = ma_box_list($login, $why);
    if ($names === null) return ma_wait($c, MA_SFTP_MSG[$why ?: 'fehler'], in_array($why, ['auth', 'hostkey'], true));
    $haves = ['' => []];   // je Ordner die vorhandenen Dateinamen (klein geschrieben)
    $dirs = null; $dirOf = [];   // Unterordner auf der Box; gewünschter Name (klein) -> wirklicher Name
    foreach ($names as $n) {
        if (preg_match('/^\.gnma-\d+\.teil$/D', $n)) { ma_sftp(['-rm ' . ma_q($n)], $login, 30); continue; }   // nur eigene Reste
        $haves[''][mb_strtolower($n)] = true;
    }
    $end = time() + $budget; $last = ''; $cur = 0; $done = 0; $fail = 0; $wait = '';
    $tgPause = '';   // Kanal-Quelle gerade nicht bereit: ihre übrigen Aufträge erst im nächsten Lauf
    $sleep = $GLOBALS['__ma_sleep'] ?? 'sleep';
    $next = $db->prepare("SELECT * FROM medien_ablage WHERE status = 'neu' AND id > ? ORDER BY id LIMIT 1");   // jeder Auftrag höchstens einmal je Lauf
    while (time() < $end) {
        $next->execute([$cur]);
        $row = $next->fetch(PDO::FETCH_ASSOC); $next->closeCursor();
        if (!$row) break;
        $cur = $id = (int)$row['id']; $uid = (int)$row['user_id'];
        $set = function (string $status, string $err = '', int $tries = 0, int $bytes = 0, ?string $name = null) use ($db, $id, $row) {
            $db->prepare('UPDATE medien_ablage SET status = ?, fehler = ?, versuche = versuche + ?, bytes = ?, name = ?, done = ? WHERE id = ?')
                ->execute([$status, mb_substr($err, 0, 200), $tries, $bytes, $name ?? $row['name'], in_array($status, ['fertig', 'da', 'fehler'], true) ? time() : 0, $id]);
        };
        $again = fn(string $err) => $set((int)$row['versuche'] + 1 >= MA_TRIES ? 'fehler' : 'neu', $err, 1);
        $open = ma_open($uid, (string)$row['modus'] === 'sfw' ? 'sfw' : 'nsfw', $c);
        if ($open === 'zugang') break;   // entfernt oder geändert: sofort aufhören
        if ($open === 'konto') { $set('fehler', 'Nur das Konto der Besitzerin.'); $fail++; continue; }
        $pl = ma_verify((string)$row['beleg'], $uid);
        if ($pl === null || $pl['u'] !== $row['url'] || $pl['q'] !== $row['quelle'] || $pl['m'] !== $row['modus']) { $set('fehler', 'Beleg ungültig.'); $fail++; continue; }
        if ($open === 'tor') { $wait = MA_WAIT_TOR; continue; }   // bleibt stehen
        $tg = $pl['q'] === 'tg';
        $info = [];
        if ($tg) {   // kein HTTP-Weg: Konto, Tor, Kanal, Beitrag und Minderjährigenschutz beim Dienst frisch
            if ($tgPause !== '') { $wait = $tgPause; continue; }
            require_once __DIR__ . '/medien_tg.php';
            try { $info = mtg_current($uid, $pl['m'] === 'nsfw', $pl['i'])['info']; }
            catch (MtgSkip $e) {
                if (!$e->spaeter) { $set('fehler', $e->getMessage()); $fail++; }
                else { $wait = $e->getMessage(); if ($wait !== MA_WAIT_TOR) $tgPause = $wait; }   // Tor zu betrifft nur den 18+-Teil
                continue;
            }
        } elseif (!ma_url_ok($pl['u'], $pl['m'], $pl['q']) || !ma_minor_ok($pl, $uid)) { $set('fehler', 'Gesperrt (Filter).'); $fail++; continue; }
        // '' = weiter; sonst Grund, warum jetzt nicht (mehr). $frisch = letzte Prüfung vor dem Umbenennen (Beitrag neu bei Telegram nachsehen)
        $still = function (bool $frisch = false) use ($uid, $pl, $c, $tg): string {
            if (($no = ma_open($uid, $pl['m'], $c)) !== '' || !$tg) return $no;
            try { mtg_current($uid, $pl['m'] === 'nsfw', $pl['i'], $frisch, $frisch ? 65 : 0); }
            catch (MtgSkip $e) { return !$e->spaeter ? 'weg:' . $e->getMessage() : ($e->getMessage() === MA_WAIT_TOR ? 'tor' : 'spaeter:' . $e->getMessage()); }
            return ma_open($uid, $pl['m'], $c);   // Konto, Tor, Zugang bleiben die letzte Prüfung
        };
        // Unterordner: vorhandenen nehmen (Groß-/Kleinschreibung egal, wie unter Windows), sonst anlegen
        $dir = '';
        if ((string)$row['ordner'] !== '') {
            try { $dir = ma_folder((string)$row['ordner']); } catch (NsfwError $e) { $set('fehler', 'Ordnername ungültig.'); $fail++; continue; }
        }
        if ($dir !== '') {
            $k = ma_folder_key($dir);
            if (!isset($dirOf[$k])) {
                $o = ma_box_folder($login, $dir, $dirs);
                if (isset($o['warten'])) { $wait = $o['warten']; if (!empty($o['zaehlt'])) { $again($wait); $fail++; } break; }
                if (isset($o['fehler'])) { $again($o['fehler']); $fail++; continue; }
                $dirOf[$k] = $o['name'];
                $haves[$k] = $o['have'];
            }
            $dir = $dirOf[$k] . '/';
        }
        $have = &$haves[$dir === '' ? '' : $k];
        if (isset($have[mb_strtolower($row['name'])])) { $set('da'); $done++; continue; }
        if (ma_local_free() < MA_MAX_BYTES + MA_LOCAL_RESERVE) { $wait = 'Auf dem Server ist gerade zu wenig Platz für die Zwischendatei – die Aufträge warten.'; break; }
        $free = ma_box_free($login);
        if ($free !== null && $free < MA_MARGIN) { $wait = 'Der Speicher ist voll – die Aufträge warten.'; break; }
        if ($last === $pl['q']) $sleep(2);   // Pause je Quelle
        $last = $pl['q'];
        $set('laedt');
        ma_progress($id, 'holen', 0, 0, true);
        $fh = tmpfile();
        $teil = '.gnma-' . $id . '.teil';
        try {
            if ($fh === false) throw new RuntimeException('Kein Platz für die Zwischendatei.');
            $tick = fn(int $b, int $g) => ma_progress($id, 'holen', $b, $g);
            $ext = $tg ? MA_MIME[mtg_fetch($pl['m'] === 'nsfw', $pl['i'], $info, $fh, (int)(((array)($GLOBALS['__ma_net'] ?? []))['max'] ?? MA_MAX_BYTES), $tick)]
                : ma_fetch($pl['u'], $pl['m'], $pl['q'], $fh, $tick);
            fstat($fh); clearstatcache();
            $size = (int)fstat($fh)['size'];
            $name = $tg ? ma_tg_name($pl['i'], $ext) : ma_name($pl['q'], $pl['i'], $ext, $pl['n']);
            if (isset($have[mb_strtolower($name)])) { $set('da', '', 0, 0, $name); $done++; continue; }
            if ($free !== null && $free < $size + MA_MARGIN) { $set('neu'); $wait = 'Der Speicher ist voll – die Aufträge warten.'; break; }
            // Laden und Übertragen dauern: vor jedem Schritt noch einmal prüfen, ob es noch erlaubt ist (Not-Aus, Privat, Konto, Zugang)
            if (($open = $still()) !== '') {
                if (str_starts_with($open, 'weg:')) { $set('fehler', substr($open, 4)); $fail++; continue; }
                // Bremse nach dem Laden zählt als Versuch, sonst würde dieselbe Datei endlos neu geladen
                if (str_starts_with($open, 'spaeter:')) { $again($wait = $tgPause = substr($open, 8)); $fail++; continue; }
                $set('neu');
                if ($open === 'tor') { $wait = MA_WAIT_TOR; continue; }
                break;
            }
            $path = stream_get_meta_data($fh)['uri'];
            ma_progress($id, 'ablegen', 0, $size, true);
            $put = ma_box_put($login, $path, $size, $teil, $dir . $name,
                function (int $pid) use ($id, $path, $size) { if (($pos = ma_read_pos($pid, $path)) !== null) ma_progress($id, 'ablegen', $pos, $size); },
                fn() => $still(true));
            if (str_starts_with($put, 'weg:')) { $set('fehler', substr($put, 4)); $fail++; continue; }
            if (str_starts_with($put, 'spaeter:')) { $again($wait = $tgPause = substr($put, 8)); $fail++; continue; }
            if ($put === 'tor') { $set('neu'); $wait = MA_WAIT_TOR; continue; }
            if ($put !== 'fertig' && $put !== 'da') { $set('neu'); break; }
            $have[mb_strtolower($name)] = true;
            $set($put, '', 0, $put === 'fertig' ? $size : 0, $name); $done++;
        } catch (MaBoxError $e) {
            $k = $e->getMessage();
            $wait = MA_SFTP_MSG[$k] ?? MA_SFTP_MSG['fehler'];
            // Anmeldung/Netz: liegt nie an der Datei. Zeit/unklarer Fehler kann an ihr liegen → zählt, sonst blockiert sie die Schlange für immer
            if (in_array($k, ['zeit', 'fehler'], true)) { $again($wait); $fail++; } else $set('neu');
            ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            if (in_array($k, ['auth', 'hostkey'], true)) ma_wait($c, $wait, true);
            break;
        } catch (MtgSkip $e) {   // Kanal-Quelle: nichts wurde hochgeladen
            if (!$e->spaeter) { $set('fehler', $e->getMessage()); $fail++; }
            elseif ($e->zaehlt) { $again($e->getMessage()); $fail++; }
            else { $set('neu'); $wait = $tgPause = $e->getMessage(); }
        } catch (RuntimeException $e) {
            ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            $again($e->getMessage());
            $fail++;
        } finally {
            if (is_resource($fh)) fclose($fh);   // tmpfile() wird damit gelöscht
            ma_progress(0);
        }
    }
    ma_wait($c, $wait, false);
    return $done + $fail > 0 || $wait !== '' ? 'gespeichert ' . $done . ', Fehler ' . $fail . ($wait !== '' ? ' – ' . $wait : '') : '';
}

/**
 * Unterordner im Basisordner sicherstellen (vorhandenen nehmen, sonst anlegen). $dirs: bekannte Ordner der Box (null = noch nicht gelesen).
 * → ['name' => wirklicher Name, 'have' => [Datei klein => true]] | ['warten' => Grund, liegt nicht am Auftrag; 'zaehlt' = Zeitüberschreitung, zählt als Versuch] | ['fehler' => Grund]
 */
function ma_box_folder(array $login, string $dir, ?array &$dirs): array {
    $hard = ['auth', 'hostkey', 'netz', 'zeit'];
    $why = null;
    if ($dirs === null) {
        if (($dirs = ma_box_dirs($login, $why)) === null) return ['warten' => MA_SFTP_MSG[$why ?: 'fehler']];
        ma_folder_store(['box' => $dirs, 'zeit' => time()]);
    }
    $real = ma_folder_match($dir, $dirs);
    if (!in_array($real, $dirs, true)) {
        $e = ma_sftp_error(ma_sftp(['mkdir ' . ma_q($real)], $login, 30));
        if (in_array($e, $hard, true)) return ['warten' => MA_SFTP_MSG[$e], 'zaehlt' => $e === 'zeit'];
        if ($e !== '') return ['fehler' => 'Der Ordner lässt sich nicht anlegen.'];
        $dirs[] = $real;
        ma_folder_store(['box' => $dirs, 'zeit' => time()]);
    }
    $in = ma_box_list_in($login, $real, $why);
    if ($in === null) return in_array($why, $hard, true) ? ['warten' => MA_SFTP_MSG[$why], 'zaehlt' => $why === 'zeit'] : ['fehler' => 'Der Ordner lässt sich nicht öffnen.'];
    return ['name' => $real, 'have' => array_fill_keys(array_map('mb_strtolower', $in), true)];
}

/**
 * Datei auf die Box legen: erst $teil, Größe prüfen, dann nach $target umbenennen (überschreibt nie). $still() nach dem Übertragen: '' = weiter,
 * sonst Abbruchgrund (Rest wird entfernt). → 'fertig' | 'da' | Grund aus $still · wirft MaBoxError / RuntimeException
 */
function ma_box_put(array $login, string $path, int $size, string $teil, string $target, callable $tick, callable $still, int $timeout = 900): string {
    $r = ma_sftp(['put ' . ma_q($path) . ' ' . ma_q($teil), '-chmod 644 ' . ma_q($teil)], $login, $timeout, ['tick' => $tick]);   // Zwischendatei ist 0600 – auf dem Laufwerk soll sie normal lesbar sein
    if (($e = ma_sftp_error($r)) !== '') throw new MaBoxError($e);
    if (ma_box_size($login, $teil) !== $size) throw new RuntimeException('Übertragung unvollständig.');
    if (($no = $still()) !== '') { ma_sftp(['-rm ' . ma_q($teil)], $login, 30); return $no; }
    $r = ma_sftp(['rename -l ' . ma_q($teil) . ' ' . ma_q($target)], $login, 30);
    if ($r['rc'] !== 0) {
        if (ma_box_size($login, $target) === null) throw new RuntimeException('Umbenennen auf der Storage Box fehlgeschlagen.');
        ma_sftp(['-rm ' . ma_q($teil)], $login, 30);
        return 'da';
    }
    return 'fertig';
}

/** Fehler der Box beim Lauf (Grund als Schlüssel von MA_SFTP_MSG) */
final class MaBoxError extends RuntimeException {}

/** Wartegrund merken (nur wenn der Zugang inzwischen nicht geändert oder entfernt wurde) */
function ma_wait(array $c, string $why, bool $broken): string {
    ma_cfg_patch($c, ['wait' => $why] + ($broken ? ['ok' => 0, 'msg' => $why] : []));
    return $why;
}

/** Einstellungen der Seite neu lesen (Not-Aus, Schalter, Sperrlisten): der Zwischenspeicher gilt sonst für den ganzen Prozess */
function ma_refresh(): void { $s = &setting_cache(); $s = null; }

/** Darf dieser Auftrag JETZT laufen? Konto, Zugang und Tor frisch gelesen. → '' | 'zugang' | 'konto' | 'tor' */
function ma_open(int $uid, string $mode, array $c): string {
    ma_refresh();
    if ((ma_cfg()['pw'] ?? null) !== ($c['pw'] ?? null)) return 'zugang';
    $u = user_load($uid);
    if (!ma_allowed($u)) return 'konto';
    return $mode === 'nsfw' && !medien_nsfw_allowed($u) ? 'tor' : '';
}
/** freier Platz für die Zwischendatei auf dem Server */
function ma_local_free(): float { return (float)($GLOBALS['__ma_local_free'] ?? (@disk_free_space(sys_get_temp_dir()) ?: 0)); }

/** Datenexport (Mein Bereich): eigene SFW-Aufträge ohne Belege – die übrigen stehen im eigenen Export hinter dem Tor (a94_g18_sources) */
function ma_export(int $uid): array {
    $q = site_db()->prepare("SELECT modus, quelle, post_id, url, name, ordner, status, fehler, bytes, created, done FROM medien_ablage WHERE user_id = ? AND modus = 'sfw' ORDER BY id");
    $q->execute([$uid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Oberfläche (nur für die Besitzerin ausgeben)

/** Zustand der Karte – ohne Passwort */
function ma_card_state(): array {
    $c = ma_cfg();
    return ['host' => (string)($c['host'] ?? ''), 'user' => (string)($c['user'] ?? ''), 'has_pw' => !empty($c['pw']), 'verbunden' => ma_connected($c),
        'msg' => (string)($c['msg'] ?? ''), 'at' => (int)($c['at'] ?? 0)];
}

/** Karte „Mein Speicher (Storage Box)“ – gleich in beiden Modi, $class = Karten-Klasse der Seite */
function ma_card_html(string $class): string {
    $s = ma_card_state();
    $state = $s['verbunden'] ? 'Verbunden' : ($s['msg'] !== '' ? $s['msg'] : ($s['has_pw'] ? 'Noch nicht getestet' : 'Noch nicht verbunden'));
    return '<section class="' . e($class) . ' mda-card" id="mdaCard" aria-labelledby="mdaCardT"><h2 id="mdaCardT">Mein Speicher (Storage Box)</h2>'
        . '<p class="mda-state' . ($s['verbunden'] ? ' ok' : '') . '" id="mdaState" role="status">' . e($state) . '</p>'
        . '<form id="mdaForm" autocomplete="off">'
        . '<label>Rechnername<input type="text" name="host" value="' . e($s['host']) . '" placeholder="u000000-sub1.your-storagebox.de" spellcheck="false" autocapitalize="none" required></label>'
        . '<label>Benutzer<input type="text" name="user" value="' . e($s['user']) . '" placeholder="u000000-sub1" spellcheck="false" autocapitalize="none" required></label>'
        . '<label>Passwort<input type="password" name="password" autocomplete="new-password" placeholder="' . ($s['has_pw'] ? 'leer lassen = behalten' : 'Passwort des Sub-Accounts') . '"></label>'
        . '<div class="mda-row"><button type="submit" class="btn btn-sm">Speichern</button><button type="button" class="btn btn-sm" id="mdaTest">Verbindung testen</button>'
        . '<button type="button" class="btn btn-sm" id="mdaRemove">entfernen</button></div></form>'
        . '<details><summary>So legst du den Sub-Account an</summary><ol>'
        . '<li>Hetzner Console → deine Storage Box → „Sub-accounts“ → neuer Sub-Account.</li>'
        . '<li>Basisordner: genau dein Download-Ordner, z. B. <code>Bilder/Download</code> (liegt der Ordner tiefer, entsprechend länger).</li>'
        . '<li>Einschalten: „SSH-Unterstützung“ und „Externe Erreichbarkeit“; Samba/WebDAV nicht nötig; nicht „nur lesen“.</li>'
        . '<li>Passwort setzen, hier Rechnername, Benutzer und Passwort eintragen, speichern, testen.</li></ol></details></section>';
}

/** Karte „Download-Verlauf“ – Inhalt lädt medien-ablage.js erst beim Öffnen des Reiters */
function ma_log_html(string $class): string {
    return '<section class="' . e($class) . ' mda-card mda-log" id="mdaLog" aria-labelledby="mdaLogT"><h2 id="mdaLogT">Download-Verlauf</h2>'
        . '<div class="mda-logbar"><label>Anzeigen<select id="mdaLogWhat"><option value="alle">Alle</option><option value="offen">Offen</option><option value="fehler">Fehler</option></select></label>'
        . '<button type="button" class="btn btn-sm" id="mdaLogLoad">Aktualisieren</button></div>'
        . '<ul class="mda-loglist" id="mdaLogList" aria-live="polite"></ul><button type="button" class="btn btn-sm" id="mdaLogMore" hidden>Ältere Einträge laden</button>'
        . '<p class="mda-lognote">Fertige Einträge bleiben 30 Tage. Die Dateien selbst bleiben in deinem Speicher.</p></section>';
}

/** Rechte Leiste: Auswahl-Leiste und Downloads live (lädt erst, wenn sichtbar; Namen nie im HTML der Seite) – nur für die Besitzerin */
function ma_side_html(): string {
    return '<section class="mdl-box" aria-labelledby="mdaSideT"><h2 id="mdaSideT">Speichern</h2><div class="mda-bar" id="mdaBar"></div></section>'
        . '<section class="mdl-box mda-recent" id="mdaRecent" aria-labelledby="mdaRecentT"><h2 id="mdaRecentT">Letzte Downloads</h2>'
        . '<div class="mda-total" id="mdaTotal" hidden><span></span></div><ul id="mdaRecentList"></ul><button type="button" class="btn btn-sm" id="mdaRecentAll">Ganzen Verlauf ansehen</button></section>';
}

/** Datenblock, Stylesheet und Skript – nur für die Besitzerin */
function ma_assets_html(array $G, int $uid): string {
    $s = ma_status($uid, ($G['mode'] ?? '') === 'nsfw');
    $data = ['mode' => $G['mode'] ?? 'sfw', 'uid' => $uid, 'verbunden' => $s['verbunden'], 'stand' => $s, 'max' => MA_MAX_ADD];
    return '<link rel="stylesheet" href="assets/css/medien-ablage.css"><script type="application/json" id="mdaData">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script><script src="assets/js/medien-ablage.js"></script>';
}
