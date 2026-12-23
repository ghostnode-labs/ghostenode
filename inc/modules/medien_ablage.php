<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Ablage (Besitzerin 2026-12-23): Medien von medien.php direkt in den eigenen Ordner auf der Storage Box (Sub-Account, Basisordner
 * z. B. Bilder/Download) legen – NUR für das echte Konto der Besitzerin (nie „Ansicht als Rolle“, nie RootAdmin allein).
 *
 * Ablauf: Die Seite stellt für bereits gefilterte Beiträge je Datei einen signierten Beleg aus (HMAC über Modus, Quelle, ID, Original-URL,
 * Dateityp, Tags, Titel). Der Browser reiht nur diese Belege ein (Tabelle medien_ablage). tools/medien-ablage.php (Minuten-Timer, als
 * Webseiten-Benutzer) prüft Konto, Tor, Minderjährigenschutz und Rechner erneut, lädt in eine Wegwerfdatei und legt sie per SFTP ab
 * (erst .gnma-N.teil, dann Umbenennen ohne Überschreiben). Zugangsdaten verschlüsselt (crypto_encrypt, Schlüssel data/keys/).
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
    $GLOBALS['__nsfw_owner_free'] = $old;
    return $ok;
}

// ---------------------------------------------------------------- Belege

function ma_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function ma_sign(array $pl): string {
    $b = ma_b64((string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $b . '.' . substr(hash_hmac('sha256', 'medien-ablage-v1|' . $b, nsfw_proxy_secret()), 0, 40);
}
/** → Inhalt eines gültigen Belegs oder null */
function ma_verify(string $token): ?array {
    [$b, $s] = explode('.', $token, 2) + [1 => ''];
    if (strlen($token) > 12000 || !hash_equals(substr(hash_hmac('sha256', 'medien-ablage-v1|' . $b, nsfw_proxy_secret()), 0, 40), $s)) return null;
    $pl = json_decode((string)base64_decode(strtr($b, '-_', '+/')), true);
    if (!is_array($pl) || !in_array($pl['m'] ?? '', ['sfw', 'nsfw'], true)) return null;
    foreach (['q', 'i', 'u', 'e', 't', 'r'] as $k) if (!is_string($pl[$k] ?? null)) return null;
    return is_array($pl['g'] ?? null) && is_int($pl['n'] ?? null) ? $pl : null;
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
        $pl = ['m' => $mode, 'q' => $src, 'i' => $id, 'n' => $i + 1, 'u' => $url, 'e' => $ext, 'r' => (string)($p['rating'] ?? 'e'),
            't' => mb_substr((string)($p['title'] ?? ''), 0, 200), 'g' => array_slice(array_values(array_map('strval', (array)($p['tags'] ?? []))), 0, 120)];
        if (!ma_minor_ok($pl, $uid)) return null;
        $out[] = ['t' => ma_sign($pl), 'n' => ma_name($src, $id, $ext, $i + 1)];
    }
    return $out ? ['f' => $out] : null;
}

/** Belege, die ein Beitrag aus dem Browser mitbringt, für den Favoriten merken (nur gültige zum selben Beitrag) */
function ma_fav_tokens(string $rawJson): array {
    $p = json_decode($rawJson, true);
    if (!is_array($p)) return [];
    $out = [];
    foreach (array_slice((array)($p['dl']['f'] ?? []), 0, 20) as $f) {
        $t = (string)($f['t'] ?? '');
        $pl = ma_verify($t);
        if ($pl !== null && $pl['q'] === (string)($p['provider'] ?? '') && $pl['i'] === (string)($p['id'] ?? '')) $out[] = $t;
    }
    return $out;
}

/**
 * Antwort einer Suche bzw. der Favoriten um „dl“ ergänzen (nur für die Besitzerin aufgerufen). $fresh = true: Beiträge kommen gerade von der
 * Quelle durch den Filter ⇒ neue Belege. Sonst (Favoriten aus dem Browser) nur, was beim Merken als gültiger Beleg dabei war.
 */
function ma_annotate(array $posts, string $mode, int $uid, bool $fresh): array {
    $saved = [];
    $st = site_db()->prepare("SELECT quelle, post_id FROM medien_ablage WHERE user_id = ? AND status IN ('fertig', 'da')");
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $saved[$r['quelle'] . ':' . $r['post_id']] = true;
    foreach ($posts as &$p) {
        $stored = (array)($p['dlt'] ?? []);
        unset($p['dlt'], $p['dl']);
        $dl = null;
        if ($fresh) $dl = ma_issue($p, $mode, $uid);
        else {
            $files = [];
            foreach ($stored as $t) {
                $pl = ma_verify((string)$t);
                if ($pl !== null && $pl['m'] === $mode && $pl['q'] === ($p['provider'] ?? '') && $pl['i'] === (string)($p['id'] ?? '') && ma_url_ok($pl['u'], $mode, $pl['q']) && ma_minor_ok($pl, $uid))
                    $files[] = ['t' => (string)$t, 'n' => ma_name($pl['q'], $pl['i'], $pl['e'], $pl['n'])];
            }
            if ($files) $dl = ['f' => $files];
        }
        if ($dl) $p['dl'] = $dl + ['s' => isset($saved[($p['provider'] ?? '') . ':' . ($p['id'] ?? '')])];
    }
    unset($p);
    return $posts;
}

// ---------------------------------------------------------------- Warteschlange

/** Einreihen: nur gültige Belege. → ['neu', 'schon', 'abgelehnt'] */
function ma_add(array $u, array $G, array $tokens): array {
    $uid = (int)$u['id'];
    if (!$tokens) throw new NsfwError('Nichts ausgewählt.');
    if (count($tokens) > MA_MAX_ADD) throw new NsfwError('Höchstens ' . MA_MAX_ADD . ' Dateien auf einmal.');
    $db = site_db();
    $q = $db->prepare("SELECT COUNT(*) FROM medien_ablage WHERE user_id = ? AND status IN ('neu', 'laedt')");
    $q->execute([$uid]);
    $open = (int)$q->fetchColumn();
    $dup = $db->prepare("SELECT 1 FROM medien_ablage WHERE user_id = ? AND quelle = ? AND post_id = ? AND url = ? AND status <> 'fehler' LIMIT 1");
    $ins = $db->prepare("INSERT INTO medien_ablage (user_id, modus, quelle, post_id, url, name, beleg, status, created) VALUES (?, ?, ?, ?, ?, ?, ?, 'neu', ?)");
    $res = ['neu' => 0, 'schon' => 0, 'abgelehnt' => 0];
    foreach ($tokens as $t) {
        $pl = is_string($t) ? ma_verify($t) : null;
        // 18+-Beleg nur, solange der 18+-Modus JETZT offen ist (Verified 18+, NSFW an, Not-Aus, Auszeit)
        if ($pl === null || ($pl['m'] === 'nsfw' && !ma_nsfw_now($u, $G)) || !ma_url_ok($pl['u'], $pl['m'], $pl['q']) || !ma_minor_ok($pl, $uid)) { $res['abgelehnt']++; continue; }
        $dup->execute([$uid, $pl['q'], $pl['i'], $pl['u']]);
        if ($dup->fetchColumn()) { $res['schon']++; continue; }
        if ($open >= MA_MAX_OPEN) throw new NsfwError('Die Warteschlange ist voll (' . MA_MAX_OPEN . ' offene Aufträge) – bitte warten.');
        $ins->execute([$uid, $pl['m'], mb_substr($pl['q'], 0, 30), mb_substr($pl['i'], 0, 80), $pl['u'], ma_name($pl['q'], $pl['i'], $pl['e'], $pl['n']), $t, time()]);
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

/** Stand der letzten 24 Stunden und aller offenen Aufträge */
function ma_status(int $uid): array {
    $db = site_db();
    $q = $db->prepare("SELECT status, COUNT(*) AS n FROM medien_ablage WHERE user_id = ? AND (created >= ? OR status IN ('neu', 'laedt')) GROUP BY status");
    $q->execute([$uid, time() - 86400]);
    $n = ['neu' => 0, 'laedt' => 0, 'fertig' => 0, 'da' => 0, 'fehler' => 0];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $n[$r['status']] = (int)$r['n'];
    $e = $db->prepare("SELECT id, name, fehler FROM medien_ablage WHERE user_id = ? AND status = 'fehler' AND created >= ? ORDER BY id DESC LIMIT 50");
    $e->execute([$uid, time() - 86400]);
    $c = ma_cfg();
    return ['offen' => $n['neu'] + $n['laedt'], 'gespeichert' => $n['fertig'] + $n['da'], 'gesamt' => array_sum($n), 'fehler' => $n['fehler'],
        'liste' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'grund' => (string)$r['fehler']], $e->fetchAll(PDO::FETCH_ASSOC)),
        'hinweis' => $n['neu'] + $n['laedt'] > 0 ? (string)($c['wait'] ?? '') : '', 'verbunden' => ma_connected($c)];
}
function ma_retry(int $uid, array $ids): int {
    $q = site_db()->prepare("UPDATE medien_ablage SET status = 'neu', versuche = 0, fehler = '' WHERE id = ? AND user_id = ? AND status = 'fehler'");
    $n = 0;
    foreach (array_slice($ids, 0, MA_MAX_ADD) as $id) { $q->execute([(int)$id, $uid]); $n += $q->rowCount(); }
    return $n;
}

// ---------------------------------------------------------------- Einstellungen (Storage Box)

function ma_cfg(): array { $c = json_decode((string)setting(MA_SETTING, ''), true); return is_array($c) ? $c : []; }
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
    if ((string)(json_decode((string)setting('medien_box_cfg', ''), true)['user'] ?? '') === $user) throw new NsfwError('Diesen Sub-Account benutzt schon eine andere Funktion der Medien – bitte einen eigenen anlegen.');
    $used = ma_used();
    if ($used !== null && isset($used[$user])) throw new NsfwError('Dieser Sub-Account ist schon vergeben (' . mb_substr((string)$used[$user], 0, 80) . ') – bitte einen eigenen anlegen.');
    $c = ma_cfg();
    $same = ($c['host'] ?? '') === $host && ($c['user'] ?? '') === $user;
    if ($pw === '' && (!$same || empty($c['pw']))) throw new NsfwError('Bitte das Passwort des Sub-Accounts eingeben.');
    if (strlen($pw) > 200 || preg_match('/[\x00\r\n]/', $pw)) throw new NsfwError('Dieses Passwort geht nicht.');
    if ($pw !== '' && !function_exists('openssl_encrypt')) throw new NsfwError('Verschlüsselung fehlt (PHP-Erweiterung openssl) – nicht gespeichert.');
    $new = ['host' => $host, 'user' => $user, 'pw' => $pw !== '' ? crypto_encrypt('medien_ablage', $pw) : $c['pw'], 'known' => $same ? (string)($c['known'] ?? '') : '',
        'ok' => 0, 'msg' => '', 'wait' => '', 'at' => time()];
    ma_cfg_store($new);
    audit('Medien-Speicher: Zugang geändert');
    return 'Gespeichert. Jetzt „Verbindung testen“.' . ($used === null ? ' Hinweis: Ob der Sub-Account schon für Backup oder GhostCloud benutzt wird, ließ sich nicht prüfen.' : '');
}
function ma_cfg_remove(): void { ma_cfg_store([]); audit('Medien-Speicher: Zugang entfernt'); }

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
        ma_cfg_store($c);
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
    $c['ok'] = $good ? 1 : 0;
    $c['msg'] = $good ? '' : (MA_SFTP_MSG[$why ?: 'fehler']);
    $c['at'] = time();
    ma_cfg_store($c);
    return ['ok' => $good, 'msg' => $good ? 'Verbunden – Schreiben, Lesen und Löschen gehen.' : $c['msg']];
}

// ---------------------------------------------------------------- Aktionen der Seite (nur nach ma_allowed aufrufen)

function ma_api(array $u, array $G, string $act, array $in): array {
    $uid = (int)$u['id'];
    switch ($act) {
        case 'ablage_add':
            $tok = json_decode((string)($in['tokens'] ?? ''), true);
            return ma_add($u, $G, is_array($tok) ? array_values($tok) : []) + ['stand' => ma_status($uid)];
        case 'ablage_status':
            return ['stand' => ma_status($uid)];
        case 'ablage_retry':
            $ids = json_decode((string)($in['ids'] ?? ''), true);
            return ['neu' => ma_retry($uid, is_array($ids) ? $ids : []), 'stand' => ma_status($uid)];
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

/** Original in die offene Datei $fh laden (nur erlaubte Rechner, jeder Sprung neu geprüft, ≤ 500 MB) → Endung nach echtem Inhalt */
function ma_fetch(string $url, string $mode, string $source, $fh): string {
    $n = 0; $big = false;
    $pix = $source === 'pixiv';
    $head = ['Accept: image/*,video/*'];
    if ($pix) $head[] = 'Referer: https://www.pixiv.net/';
    $test = (array)($GLOBALS['__ma_net'] ?? []);   // Test-Haken: lokaler Test-Webserver und kleinere Grenze
    $max = (int)($test['max'] ?? ($pix ? 15728640 : MA_MAX_BYTES));
    $write = function ($c, $d) use (&$n, &$big, $fh, $max) {
        if ((int)curl_getinfo($c, CURLINFO_RESPONSE_CODE) !== 200) return strlen($d);   // Weiterleitungen/Fehlerseiten nie in die Datei
        $n += strlen($d);
        if ($n > $max) { $big = true; return 0; }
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
    $c = ma_cfg();
    $login = ma_login($c);
    if ($login === null) return '';   // ohne Zugang sofort fertig
    $db = site_db();
    $work = ma_workdir();
    $lock = fopen($work . '/lauf.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'läuft schon';
    $db->prepare("DELETE FROM medien_ablage WHERE status IN ('fertig', 'da', 'fehler') AND created < ?")->execute([time() - MA_KEEP]);
    $db->exec("UPDATE medien_ablage SET status = 'neu' WHERE status = 'laedt'");   // abgebrochener Lauf (die Sperre ist unsere)
    if (!(int)$db->query("SELECT COUNT(*) FROM medien_ablage WHERE status = 'neu'")->fetchColumn()) return '';
    $why = null;
    $names = ma_box_list($login, $why);
    if ($names === null) return ma_wait($c, MA_SFTP_MSG[$why ?: 'fehler'], in_array($why, ['auth', 'hostkey'], true));
    $have = [];
    foreach ($names as $n) {
        if (preg_match('/^\.gnma-\d+\.teil$/D', $n)) { ma_sftp(['-rm ' . ma_q($n)], $login, 30); continue; }   // nur eigene Reste
        $have[mb_strtolower($n)] = true;
    }
    $end = time() + $budget; $last = ''; $skip = []; $done = 0; $fail = 0; $wait = '';
    $sleep = $GLOBALS['__ma_sleep'] ?? 'sleep';
    while (time() < $end) {
        $rows = $db->query("SELECT * FROM medien_ablage WHERE status = 'neu' ORDER BY id LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        $row = null;
        foreach ($rows as $x) if (!isset($skip[$x['id']])) { $row = $x; break; }
        if ($row === null) break;
        $id = (int)$row['id']; $uid = (int)$row['user_id'];
        $set = function (string $status, string $err = '', int $tries = 0, int $bytes = 0, ?string $name = null) use ($db, $id, $row) {
            $db->prepare('UPDATE medien_ablage SET status = ?, fehler = ?, versuche = versuche + ?, bytes = ?, name = ?, done = ? WHERE id = ?')
                ->execute([$status, mb_substr($err, 0, 200), $tries, $bytes, $name ?? $row['name'], in_array($status, ['fertig', 'da', 'fehler'], true) ? time() : 0, $id]);
        };
        $u = user_load($uid);
        if (!ma_allowed($u)) { $set('fehler', 'Nur das Konto der Besitzerin.'); $fail++; continue; }
        $pl = ma_verify((string)$row['beleg']);
        if ($pl === null || $pl['u'] !== $row['url'] || $pl['q'] !== $row['quelle'] || $pl['m'] !== $row['modus']) { $set('fehler', 'Beleg ungültig.'); $fail++; continue; }
        if ($pl['m'] === 'nsfw' && !medien_nsfw_allowed($u)) { $skip[$id] = true; $wait = 'Ein Teil wartet: Der Bereich dafür ist gerade geschlossen.'; continue; }   // bleibt stehen
        if (!ma_url_ok($pl['u'], $pl['m'], $pl['q']) || !ma_minor_ok($pl, $uid)) { $set('fehler', 'Gesperrt (Filter).'); $fail++; continue; }
        if (isset($have[mb_strtolower($row['name'])])) { $set('da'); $done++; continue; }
        $free = ma_box_free($login);
        if ($free !== null && $free < MA_MARGIN) { $wait = 'Der Speicher ist voll – die Aufträge warten.'; break; }
        if ($last === $pl['q']) $sleep(2);   // Pause je Quelle
        $last = $pl['q'];
        $set('laedt');
        $fh = tmpfile();
        $teil = '.gnma-' . $id . '.teil';
        try {
            if ($fh === false) throw new RuntimeException('Kein Platz für die Zwischendatei.');
            $ext = ma_fetch($pl['u'], $pl['m'], $pl['q'], $fh);
            fstat($fh); clearstatcache();
            $size = (int)fstat($fh)['size'];
            $name = ma_name($pl['q'], $pl['i'], $ext, $pl['n']);
            if (isset($have[mb_strtolower($name)])) { $set('da', '', 0, 0, $name); $done++; continue; }
            if ($free !== null && $free < $size + MA_MARGIN) { $set('neu'); $wait = 'Der Speicher ist voll – die Aufträge warten.'; break; }
            $path = stream_get_meta_data($fh)['uri'];
            $r = ma_sftp(['put ' . ma_q($path) . ' ' . ma_q($teil)], $login, 900);
            if (($e = ma_sftp_error($r)) !== '') throw new MaBoxError($e);
            if (ma_box_size($login, $teil) !== $size) throw new RuntimeException('Übertragung unvollständig.');
            $r = ma_sftp(['rename -l ' . ma_q($teil) . ' ' . ma_q($name)], $login, 30);   // überschreibt nie
            if ($r['rc'] !== 0) {
                if (ma_box_size($login, $name) === null) throw new RuntimeException('Umbenennen auf der Storage Box fehlgeschlagen.');
                ma_sftp(['-rm ' . ma_q($teil)], $login, 30);
                $have[mb_strtolower($name)] = true; $set('da', '', 0, 0, $name); $done++; continue;
            }
            $have[mb_strtolower($name)] = true;
            $set('fertig', '', 0, $size, $name); $done++;
        } catch (MaBoxError $e) {
            $set('neu');
            $wait = MA_SFTP_MSG[$e->getMessage()] ?? MA_SFTP_MSG['fehler'];
            ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            if (in_array($e->getMessage(), ['auth', 'hostkey'], true)) ma_wait($c, $wait, true);
            break;
        } catch (RuntimeException $e) {
            ma_sftp(['-rm ' . ma_q($teil)], $login, 20);
            $set((int)$row['versuche'] + 1 >= MA_TRIES ? 'fehler' : 'neu', $e->getMessage(), 1);
            $skip[$id] = true; $fail++;
        } finally {
            if (is_resource($fh)) fclose($fh);   // tmpfile() wird damit gelöscht
        }
    }
    ma_wait($c, $wait, false);
    return $done + $fail > 0 || $wait !== '' ? 'gespeichert ' . $done . ', Fehler ' . $fail . ($wait !== '' ? ' – ' . $wait : '') : '';
}

/** Fehler der Box beim Lauf (Grund als Schlüssel von MA_SFTP_MSG) – zählt nie als Versuch des Auftrags */
final class MaBoxError extends RuntimeException {}

/** Wartegrund merken (nur wenn der Zugang inzwischen nicht geändert wurde) */
function ma_wait(array $c, string $why, bool $broken): string {
    $now = ma_cfg();
    if (($now['pw'] ?? null) === ($c['pw'] ?? null)) {
        $now['wait'] = $why;
        if ($broken) { $now['ok'] = 0; $now['msg'] = $why; }
        ma_cfg_store($now);
    }
    return $why;
}

/** Datenexport: eigene Aufträge ohne Belege */
function ma_export(int $uid): array {
    $q = site_db()->prepare('SELECT modus, quelle, post_id, url, name, status, fehler, bytes, created, done FROM medien_ablage WHERE user_id = ? ORDER BY id');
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

/** Kopfleiste, Datenblock, Stylesheet und Skript – nur für die Besitzerin */
function ma_assets_html(array $G, int $uid): string {
    $s = ma_status($uid);
    $data = ['mode' => $G['mode'] ?? 'sfw', 'uid' => $uid, 'verbunden' => $s['verbunden'], 'stand' => $s, 'max' => MA_MAX_ADD];
    return '<link rel="stylesheet" href="assets/css/medien-ablage.css"><script type="application/json" id="mdaData">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script><script src="assets/js/medien-ablage.js"></script>';
}
