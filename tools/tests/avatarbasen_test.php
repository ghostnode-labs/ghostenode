<?php
/**
 * Tests für 🧩 Avatar-Basen & ⭐ Meine Favoriten (avatarbasen.php, inc/modules/avatarbasen.php) – nur Testdaten,
 * alle Shop-Abrufe über einen Fake-Transport ($GLOBALS['__net_http'] / '__net_resolve' aus inc/core/netguard.php), nie echte Shops.
 *   php tools/tests/avatarbasen_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/avatarbasen_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnab-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/core/tasks.php';
require $root . '/inc/modules/avatarbasen.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
ab_schema();
if (db_is_mysql()) foreach (['ab_products', 'ab_lists', 'ab_favs', 'ab_bases', 'ab_reports', 'ab_imports', 'ab_rate'] as $tb) $db->exec('DELETE FROM ' . $tb);   // Test-MySQL bleibt zwischen Läufen bestehen
foreach (['discord_nsfw_off', 'maintenance', 'ab_features_extra'] as $k) set_setting($k, '');
$tag = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['AB' . $tag . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rPlain = $mkrole([]); $rMod = $mkrole(['avatarbases.moderate']);
$U = [];
foreach (['ann' => $rPlain, 'ben' => $rPlain, 'cat' => $rPlain, 'dan' => $rPlain, 'mod' => $rMod] as $k => $r) $U[$k] = auth_create($k . $tag, 'Test-Passwort-123!', $r, ucfirst($k) . ' Test');

// ---------- Fake-Shops ----------
function png(int $w, int $h): string { $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 40)); ob_start(); imagepng($im); imagedestroy($im); return (string)ob_get_clean(); }
$ld = fn(array $d) => '<script type="application/ld+json">' . json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
$PAGES = [];
$jinxxy = function (string $name, string $price, string $desc = 'A cute fox base with Phys Bones and toggles.') use ($ld) {
    return '<!doctype html><html><head><meta property="og:title" content="' . htmlspecialchars($name) . ' by Foxy on Jinxxy"/><meta property="og:description" content="' . $price . ' USD - ' . htmlspecialchars($desc) . '"/>'
        . '<meta property="og:image" content="https://jinxxy-c.jinxxy-cdn.com/cdn-cgi/image/format=auto/abc/' . md5($name) . '.png"/>'
        . $ld(['@context' => 'https://schema.org', '@graph' => [['@type' => 'ItemPage', 'url' => 'x'], ['@type' => 'Product', 'name' => $name, 'description' => $desc . ' <b>Fett</b> &amp; mehr',
            'image' => ['https://jinxxy-c.jinxxy-cdn.com/cdn-cgi/image/format=auto/abc/' . md5($name) . '.png'],
            'offers' => ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => 'USD', 'seller' => ['@type' => 'Person', 'name' => 'Foxy', 'url' => 'https://jinxxy.com/Foxy']]]]]) . '</head><body>Shop</body></html>';
};
$PAGES['https://jinxxy.com/Foxy/fox'] = [200, $jinxxy('Fennec Fox Base', '35.00')];
$PAGES['https://jinxxy.com/Foxy/wolf'] = [200, $jinxxy('Wolf Base', '20.00')];
$PAGES['https://jinxxy.com/Foxy/robo'] = [200, $jinxxy('Robo Base', '15.00')];
$PAGES['https://sahil.gumroad.com/l/pencil'] = [200, '<html><head><meta property="og:image" content="https://public-files.gumroad.com/hkgm5g2q0x"><meta property="og:title" content="Pencil Kemono">'
    . '<meta property="product:price:amount" content="1.0"><meta property="product:price:currency" content="usd">'
    . $ld(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Pencil Kemono', 'description' => 'Kemono base for VRChat.', 'image' => 'https://public-files.gumroad.com/hkgm5g2q0x',
        'brand' => ['@type' => 'Brand', 'name' => 'Sahil'], 'offers' => ['@type' => 'Offer', 'priceCurrency' => 'USD', 'price' => 1.0]]) . '</head></html>'];
$PAGES['https://booth.pm/ja/items/1000000'] = [200, '<html><head><meta property="og:title" content="ハナカク - Shop - BOOTH"><meta property="og:image" content="https://booth.pximg.net/c/620x620/x/i/1000000/a.jpg">'
    . $ld(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'ハナカク Base', 'description' => "無料\nダウンロード", 'url' => 'https://booth.pm/ja/items/1000000',
        'offers' => ['priceCurrency' => 'JPY', '@type' => 'Offer', 'price' => '0'], 'brand' => ['@type' => 'Brand', 'name' => 'ハナカク素材', 'url' => 'https://matsukaku.booth.pm/'],
        'image' => 'https://booth.pximg.net/x/i/1000000/a.jpg']) . '</head></html>'];
$PAGES['https://booth.pm/ja/items/2000000'] = [200, '<html><head><meta property="og:title" content="Kitsune NSFW Base - BOOTH">' . $ld(['@type' => 'Product', 'name' => 'Kitsune NSFW Base', 'offers' => ['price' => '3000', 'priceCurrency' => 'JPY']]) . '</head></html>'];
$PAGES['https://booth.pm/ja/items/2000001'] = [200, '<html><head>' . $ld(['@type' => 'Product', 'name' => 'Cat Base', 'description' => 'Includes SPS and lewd toggles', 'offers' => ['price' => '3000', 'priceCurrency' => 'JPY']]) . '</head></html>'];
$PAGES['https://booth.pm/ja/items/2000002'] = [200, '<html><head>' . $ld(['@type' => 'Product', 'name' => 'Clean Name', 'offers' => ['price' => '1']]) . '<script>var x={"is_adult":true}</script></head></html>'];
$PAGES['https://gumroad.com/l/agegate'] = [200, '<html><head><title>Gumroad</title></head><body><h1>Age verification</h1><p>This product contains adult content. Are you 18 or older?</p></body></html>'];
$PAGES['https://jinxxy.com/Foxy/gate'] = [302, '', ['location' => 'https://jinxxy.com/age-gate?next=/Foxy/gate']];
$PAGES['https://jinxxy.com/age-gate?next=/Foxy/gate'] = [200, '<html><body>Please confirm</body></html>'];
$PAGES['https://jinxxy.com/Foxy/evil'] = [302, '', ['location' => 'https://evil.example/steal']];
$PAGES['https://jinxxy.com/Foxy/local'] = [302, '', ['location' => 'https://intern.jinxxy.com/x']];
$PAGES['https://jinxxy.com/Foxy/big'] = [200, '<html>' . str_repeat('A', AB_FETCH_MAX + 10) . '</html>'];
$PAGES['https://jinxxy.com/Foxy/gone'] = [404, 'nope'];
$PAGES['https://jinxxy.com/Foxy/nodata'] = [200, '<html><head><title>Hi</title></head></html>'];
$PAGES['https://jinxxy.com/Foxy/badimg'] = [200, str_replace('https://jinxxy-c.jinxxy-cdn.com/cdn-cgi/image/format=auto/abc/', 'https://evil-cdn.example/', $jinxxy('Bad Image Base', '5.00'))];
$PAGES['https://jinxxy.com/Foxy/bigimg'] = [200, str_replace('/abc/', '/big/', $jinxxy('Big Image Base', '5.00'))];
$PAGES['https://jinxxy.com/Foxy/textimg'] = [200, str_replace('/abc/', '/txt/', $jinxxy('Text Image Base', '5.00'))];
$PAGES['https://jinxxy.com/Foxy/widimg'] = [200, str_replace('/abc/', '/wide/', $jinxxy('Wide Image Base', '5.00'))];
$PAGES['https://jinxxy.com/Foxy/longdesc'] = [200, $jinxxy('Long Base', '9.00', str_repeat('Harmloser Text über Fell und Ohren. ', 60) . 'Am Ende: NSFW-Version enthalten.')];
// Struktur nach echten Seiten (2026-12-12), ohne Inhalte nachgebaut: Booth-Altersabfrage (Knopf „js-approve-adult“), Jinxxy-Next.js-Daten mit escapetem JSON
$PAGES['https://booth.pm/ja/items/3000000'] = [200, '<html><head><meta property="og:title" content="[R-18] Shop - BOOTH"></head><body><div class="modal">あなたは18歳以上ですか？ <a class="js-approve-adult">はい</a> <a>いいえ</a></div></body></html>'];
$PAGES['https://booth.pm/ja/items/3000001'] = [200, '<html><head><meta property="og:title" content="Neutral - BOOTH">' . $ld(['@type' => 'Product', 'name' => 'Neutral', 'offers' => ['price' => '1']]) . '</head><body><div>Bitte bestätigen: Age verification required</div></body></html>'];
$PAGES['https://jinxxy.com/Foxy/restricted'] = [200, $jinxxy('Plain Base', '5.00') . '<script>self.__next_f.push([1,"{\\"product\\":{\\"restrictions\\":[\\"x\\"]}}"])</script>'];
$PAGES['https://jinxxy.com/Foxy/sellernsfw'] = [200, $jinxxy('Plain Base 2', '5.00') . '<script>self.__next_f.push([1,"{\\"seller_nsfw\\":true}"])</script>'];
$PAGES['https://sahil.gumroad.com/l/adultflag'] = [200, '<html><head>' . $ld(['@type' => 'Product', 'name' => 'Plain Gum', 'offers' => ['price' => 1]]) . '</head><body><div data-page="{&quot;product&quot;:{&quot;is_adult&quot;:true}}"></div></body></html>'];
$PAGES['https://jinxxy.com/Foxy/clean'] = [200, $jinxxy('Clean Base', '5.00') . '<script>self.__next_f.push([1,"{\\"restrictions\\":[],\\"seller_nsfw\\":false}"])</script>'];
$REQ = [];
$GLOBALS['__net_resolve'] = function (string $host) { return str_starts_with($host, 'intern.') ? ['10.0.0.7'] : ['203.0.114.10']; };
$GLOBALS['__net_http'] = function ($method, $url, $ip, $headers, $body) use (&$PAGES, &$REQ) {
    $REQ[] = ['url' => $url, 'headers' => $headers];
    if (preg_match('#^https://(jinxxy-c\.jinxxy-cdn\.com|public-files\.gumroad\.com|booth\.pximg\.net)/#', $url)) {
        if (str_contains($url, '/big/')) return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => str_repeat('x', AB_IMG_MAX + 5)];
        if (str_contains($url, '/wide/')) return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => png(5000, 60)];
        if (str_contains($url, '/txt/')) return ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>kein Bild</html>'];
        return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => png(1200, 900)];
    }
    if (!isset($PAGES[$url])) return ['code' => 404, 'headers' => [], 'body' => ''];
    $p = $PAGES[$url];
    return ['code' => $p[0], 'headers' => ($p[2] ?? []) + ['content-type' => 'text/html; charset=utf-8'], 'body' => $p[1]];
};
$hosts = function () use (&$REQ) { return array_values(array_unique(array_map(fn($r) => parse_url($r['url'], PHP_URL_HOST), $REQ))); };

// ---------- Grundlagen ----------
t(isset(PERMISSIONS['avatarbases.moderate']), 'neues Recht avatarbases.moderate (' . $engine . ')');
t(isset(PAGE_DEFAULTS['avatarbasen.php']) && PAGE_DEFAULTS['avatarbasen.php'][4] === 'public', 'Seitenregister: avatarbasen.php öffentlich');
t(isset(TASKS['avatarbasen']), 'Aufgabe „avatarbasen“');
t(in_array('avatarbasen.php', SITENAV_GROUPS['community'][3], true) && isset(SITENAV_SHORT['avatarbasen.php']), 'Menü: Community → Avatar-Basen');
t(str_contains((string)file_get_contents($root . '/furhub.php'), 'avatarbasen.php?cat=furry'), 'Furry Hub verlinkt mit Filter Furry');
t(str_contains((string)file_get_contents($root . '/search.php'), 'ab_db_list('), 'Suche findet freigegebene Avatar-Basen');
foreach (['ab_products', 'ab_lists', 'ab_favs', 'ab_bases', 'ab_reports', 'ab_imports', 'ab_rate'] as $tb) $ok[] = in_array($tb, db_tables($db), true);
t(!in_array(false, $ok, true), 'Tabellen angelegt');
$src = (string)file_get_contents($root . '/inc/modules/avatarbasen.php') . file_get_contents($root . '/avatarbasen.php');
t(!preg_match('/x-api-key|access_token|sync_key|api\.creators\.jinxxy|api\.gumroad/i', $src), 'keine Shop-API, keine fremden Schlüssel im Code');
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', (string)file_get_contents($root . '/avatarbasen.php')) && !preg_match('/\son(click|submit|change|load)\s*=/i', (string)file_get_contents($root . '/avatarbasen.php')), 'keine Inline-Skripte/-Handler');
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $src, $m);
t(!$m[0], 'keine fest eingetragene E-Mail-Adresse');
t(!str_contains($src, 'nsfw.php') && !str_contains($src, 'adult.php'), 'nichts aus den 18+-Modulen');

// ---------- Adressen ----------
t(ab_norm_url('https://de.jinxxy.com/Foxy/fox/?ref=1#x')[1] === 'https://jinxxy.com/Foxy/fox', 'Jinxxy: Sprach-Subdomain, Query, Anker normalisiert');
t(ab_norm_url('https://matsukaku.booth.pm/items/1000000')[1] === 'https://booth.pm/ja/items/1000000' && ab_norm_url('booth.pm/en/items/1000000')[1] === 'https://booth.pm/ja/items/1000000', 'Booth: Shop-Subdomain/Sprache → eine URL');
t(ab_norm_url('https://sahil.gumroad.com/l/pencil?wanted=true')[1] === 'https://sahil.gumroad.com/l/pencil', 'Gumroad: …/l/name');
t(throws(fn() => ab_norm_url('http://jinxxy.com/Foxy/fox'), '/https/') && throws(fn() => ab_norm_url('https://evil.example/Foxy/fox'), '/jinxxy/')
    && throws(fn() => ab_norm_url('https://jinxxy.com.evil.example/a/b')) && throws(fn() => ab_norm_url('https://user:pw@jinxxy.com/a/b')) && throws(fn() => ab_norm_url('https://jinxxy.com:8443/a/b'))
    && throws(fn() => ab_norm_url('https://gumroad.com/discover')) && throws(fn() => ab_norm_url('https://jinxxy.com/market/browse')), 'fremde Domain, http, Zugangsdaten, Port, keine Produktseite → abgelehnt');

// ---------- Auslesen (OG + JSON-LD) ----------
$p = ab_parse_page($PAGES['https://jinxxy.com/Foxy/fox'][1], 'jinxxy');
t($p['name'] === 'Fennec Fox Base' && $p['price_cents'] === 3500 && $p['currency'] === 'USD' && $p['creator'] === 'Foxy' && str_contains($p['description'], 'Fett & mehr') && !str_contains($p['description'], '<b>') && !$p['adult'], 'Jinxxy: JSON-LD @graph (Name, Preis, Verkäufer), Beschreibung als Klartext');
$p = ab_parse_page($PAGES['https://booth.pm/ja/items/1000000'][1], 'booth');
t($p['name'] === 'ハナカク Base' && $p['price_cents'] === 0 && $p['currency'] === 'JPY' && $p['creator'] === 'ハナカク素材', 'Booth: kostenlos, JPY, Marke als Shop');
$og = ab_parse_page('<meta property="og:title" content="Nur OG &amp; mehr by X on Jinxxy"><meta property="og:description" content="12.50 USD - Text"><meta property="og:image" content="https://jinxxy-c.jinxxy-cdn.com/a.png"><meta content="12.50" property="product:price:amount"><meta property="product:price:currency" content="eur">', 'jinxxy');
t($og['name'] === 'Nur OG & mehr' && $og['description'] === 'Text' && $og['price_cents'] === 1250 && $og['currency'] === 'EUR' && $og['image'] === 'https://jinxxy-c.jinxxy-cdn.com/a.png', 'nur OpenGraph: Titel bereinigt, Preis-Präfix entfernt, Attribut-Reihenfolge egal');
t(mb_strlen(ab_parse_page($ld(['@type' => 'Product', 'name' => 'L', 'description' => str_repeat('Wort ', 600)]), 'gumroad')['description']) <= AB_DESC_MAX, 'Beschreibung auf 1000 Zeichen gekürzt');
t(ab_is_adult('Fox NSFW Base') && ab_is_adult('x', 'with SPS') && ab_is_adult('R-18 Kitsune') && ab_is_adult('18+ only') && !ab_is_adult('Fox Base with GoGo Loco') && !ab_is_adult('Adultlike Robot', 'spsx', 'Gumdrops'), '18+-Begriffe als ganze Wörter (keine Teilwort-Treffer)');

// ---------- Favoriten ----------
$lA = ab_lists($U['ann']);
t(count($lA) === 1 && $lA[0]['name'] === 'Wunschliste' && $lA[0]['share_id'] === null, 'erste Liste „Wunschliste“ automatisch, privat');
$L = $lA[0]['id'];
$REQ = [];
$f1 = ab_fav_add($U['ann'], $L, 'https://de.jinxxy.com/Foxy/fox?x=1', ['note' => 'Mein Traum-Fuchs', 'categories' => ['furry', 'quatsch'], 'platform' => 'beide', 'features' => ['physbones', 'nope'], 'tags' => 'Fuchs, Toggles, <b>', 'state' => 'wish', 'rating' => 9]);
$it = ab_list_items($L)[0];
t($it['name'] === 'Fennec Fox Base' && $it['price_cents'] === 3500 && $it['categories'] === 'furry' && $it['features'] === 'physbones' && $it['tags'] === 'fuchs,toggles,b' && $it['rating'] === 5 && $it['platform'] === 'beide', 'Favorit gespeichert: Produktdaten + eigene Angaben (geprüft)');
t(ab_img_id_ok((string)$it['image']) && ($fi = ab_img_file((string)$it['image'])) && max(getimagesize($fi[0])[0], getimagesize($fi[0])[1]) <= AB_IMG_SIDE, 'Bild serverseitig geladen und auf max. 800 px neu kodiert');
$h = $hosts();
t($h === ['jinxxy.com', 'jinxxy-c.jinxxy-cdn.com'], 'Abrufe nur Shop-Seite + Bild-CDN ' . json_encode($h));
t(!array_filter($REQ, fn($r) => (bool)preg_grep('/^(cookie|authorization):/i', $r['headers'])), 'ohne Cookies/Anmeldung');
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/fox'), '/schon/'), 'gleicher Link in derselben Liste → abgelehnt');
$REQ = [];
$L2 = ab_list_create($U['ann'], 'Gekauft');
ab_fav_add($U['ann'], $L2, 'https://jinxxy.com/Foxy/fox', ['state' => 'bought']);
t($REQ === [] && (int)$db->query('SELECT COUNT(*) FROM ab_products')->fetchColumn() === 1, 'gleiches Produkt in zweiter Liste: kein neuer Abruf, Produktdaten nur einmal');
$fB = ab_fav_add($U['ben'], ab_lists($U['ben'])[0]['id'], 'https://jinxxy.com/Foxy/fox');
t((int)$db->query('SELECT COUNT(*) FROM ab_products')->fetchColumn() === 1, 'zwei Konten teilen sich die Produktzeile');
ab_fav_add($U['ann'], $L, 'https://sahil.gumroad.com/l/pencil', ['categories' => ['kemono'], 'platform' => 'pc', 'rating' => 2]);
ab_fav_add($U['ann'], $L, 'https://booth.pm/en/items/1000000', ['categories' => ['mensch'], 'platform' => 'quest', 'rating' => 4]);
$items = ab_list_items($L);
$tot = ab_totals($items);
t(count($items) === 3 && $tot['sums'] === ['JPY' => 0, 'USD' => 3600], 'Summe je Währung ' . json_encode($tot['sums']));
t(array_column(ab_list_items($L, ['sort' => 'price']), 'name') === ['ハナカク Base', 'Pencil Kemono', 'Fennec Fox Base'] && array_column(ab_list_items($L, ['sort' => 'rating']), 'rating') === [5, 4, 2], 'Sortieren nach Preis und Sternen');
t(count(ab_list_items($L, ['cat' => 'kemono'])) === 1 && count(ab_list_items($L, ['platform' => 'pc'])) === 2 && count(ab_list_items($L, ['q' => 'traum'])) === 1 && ab_list_items($L, ['q' => '100%']) === [], 'Filtern: Kategorie, Plattform (beide zählt mit), Suche in Notiz');
t(ab_money(3500, 'USD') === '35,00 USD' && ab_money(50000, 'JPY') === '500 JPY' && ab_money(0, 'USD') === 'kostenlos' && ab_money(null, '') === 'Preis unbekannt', 'Preisanzeige je Währung');

// Rechte: fremde Favoriten/Listen
t(throws(fn() => ab_fav_update($U['ben'], $f1, ['note' => 'x']), '/nicht gefunden/') && throws(fn() => ab_fav_delete($U['ben'], $f1)) && throws(fn() => ab_list_rename($U['ben'], $L, 'x'))
    && throws(fn() => ab_fav_add($U['ben'], $L, 'https://jinxxy.com/Foxy/wolf')) && throws(fn() => ab_list_share($U['ben'], $L, true)) && throws(fn() => ab_fav_update($U['ann'], $f1, ['list_id' => ab_lists($U['ben'])[0]['id']])), 'fremde Konten: weder bearbeiten, löschen, hinzufügen noch teilen');
t(throws(fn() => ab_fav_add(0, $L, 'https://jinxxy.com/Foxy/wolf'), '/anmelden/'), 'ohne Konto keine Favoriten');

// Ablehnungen
$cnt = fn() => (int)$db->query('SELECT COUNT(*) FROM ab_products')->fetchColumn();
$c0 = $cnt();
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://booth.pm/ja/items/2000000'), '/18\+/') && throws(fn() => ab_fav_add($U['ann'], $L, 'https://booth.pm/ja/items/2000001'), '/18\+/')
    && throws(fn() => ab_fav_add($U['ann'], $L, 'https://booth.pm/ja/items/2000002'), '/18\+/'), '18+: Titel, Beschreibung (SPS/lewd) und Adult-Kennzeichen → nicht übernommen');
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://gumroad.com/l/agegate'), '/Altersabfrage/') && throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/gate'), '/Altersabfrage/'), 'Altersabfrage-Seite (auch nach Weiterleitung) → abgelehnt mit Hinweis');
$REQ = [];
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/evil'), '/nicht erlaubt/') && !in_array('evil.example', $hosts(), true), 'Weiterleitung auf fremde Domain: gestoppt, nie abgerufen');
$REQ = [];
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/local'), '/Interne Adressen/') && !in_array('intern.jinxxy.com', $hosts(), true), 'Weiterleitung auf interne IP (auch innerhalb der Shop-Domain): gestoppt');
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/big'), '/zu groß/'), 'Seite > 1 MB → abgelehnt');
t(throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/gone'), '/nicht .*gefunden.*404/') && throws(fn() => ab_fav_add($U['ann'], $L, 'https://jinxxy.com/Foxy/nodata'), '/keine Produktdaten/'), '404 und Seite ohne Produktdaten → verständlicher Fehler');
t($cnt() === $c0, 'nichts davon gespeichert');
// Bilder
$fb = ab_fav_add($U['cat'], ab_lists($U['cat'])[0]['id'], 'https://jinxxy.com/Foxy/badimg');
$fg = ab_fav_add($U['cat'], ab_lists($U['cat'])[0]['id'], 'https://jinxxy.com/Foxy/bigimg');
$ft = ab_fav_add($U['cat'], ab_lists($U['cat'])[0]['id'], 'https://jinxxy.com/Foxy/textimg');
$ci = array_column(ab_list_items(ab_lists($U['cat'])[0]['id']), 'image', 'name');
t($ci === ['Text Image Base' => '', 'Big Image Base' => '', 'Bad Image Base' => ''], 'Bild: fremder Host / zu groß / kein Bild → kein Bild, Favorit trotzdem gespeichert');
t(ab_img_cache('http://booth.pximg.net/a.jpg', 'booth') === '' && ab_img_cache('https://booth.pximg.net.evil.example/a.jpg', 'booth') === '' && ab_img_cache('https://booth.pximg.net/a.jpg', 'jinxxy') === '', 'Bild nur https und nur vom CDN des jeweiligen Shops');

// ---------- Preis aktualisieren ----------
$PAGES['https://jinxxy.com/Foxy/fox'] = [200, $jinxxy('Fennec Fox Base', '25.00')];
$REQ = [];
t(str_contains(ab_fav_refresh($U['ann'], $f1), 'höchstens einmal') && $REQ === [], 'Preis aktualisieren: frischer Stand → kein Abruf (1×/Tag)');
$db->exec('UPDATE ab_products SET fetched = fetched - 90000');
$r = ab_fav_refresh($U['ann'], $f1);
$it = array_values(array_filter(ab_list_items($L), fn($x) => $x['id'] === $f1))[0];
t(str_contains($r, '35,00 USD → 25,00 USD') && $it['price_cents'] === 2500 && $it['prev_price_cents'] === 3500 && $it['cheaper'] && $it['seen_price_cents'] === 3500, 'Preisänderung erkannt: alt → neu, „günstiger geworden“');
ab_fav_seen($U['ann'], $f1);
t(!array_values(array_filter(ab_list_items($L), fn($x) => $x['id'] === $f1))[0]['cheaper'], 'Hinweis als gesehen markiert');
// Aufgabe
$PAGES['https://sahil.gumroad.com/l/pencil'][1] = str_replace(['"price":1}', 'content="1.0"'], ['"price":2}', 'content="2.0"'], $PAGES['https://sahil.gumroad.com/l/pencil'][1]);
$db->exec('UPDATE ab_products SET fetched = fetched - 90000');
$out = ab_task();
t((bool)preg_match('/^(\d+) aktualisiert · 1 Preisänderungen · 0 Fehler/', $out, $mm) && (int)$mm[1] >= 3 && ab_product_by_url('https://sahil.gumroad.com/l/pencil')['price_cents'] === 200, 'Aufgabe: Preise aller gespeicherten Produkte neu geholt (' . $out . ')');
$REQ = [];
t(str_starts_with(ab_task(), '0 aktualisiert') && $REQ === [], 'Aufgabe: höchstens 1× am Tag je Produkt');
$PAGES['https://jinxxy.com/Foxy/wolf'] = [200, $jinxxy('Wolf Base', '20.00')];

// ---------- Teilen ----------
t(ab_shared(str_repeat('0', 24)) === null && ab_shared('abc') === null, 'privat: kein Zugriff ohne gültigen Link');
$sid = ab_list_share($U['ann'], $L, true);
$sh = ab_shared($sid);
$shj = json_encode($sh, JSON_UNESCAPED_UNICODE);
t($sh && count($sh['items']) === 3 && $sh['name'] === 'Wunschliste' && str_contains($shj, 'Mein Traum-Fuchs') && !str_contains($shj, 'ann' . $tag) && !str_contains($shj, 'Ann Test') && !preg_match('/"(user_id|list_id|id)"/', $shj), 'geteilt: nur Einträge, keine Kontodaten/IDs');
$sid2 = ab_list_share($U['ann'], $L, true);
t($sid2 !== $sid && ab_shared($sid) === null && ab_shared($sid2) !== null, 'neu teilen → neue zufällige ID, alter Link ungültig');
ab_list_share($U['ann'], $L, false);
t(ab_shared($sid2) === null, 'wieder privat → Link ungültig');

// ---------- Sammel-Links ----------
$LB = ab_lists($U['dan'])[0]['id'];
t(throws(fn() => ab_bulk_add($U['dan'], $LB, implode("\n", array_map(fn($i) => 'https://jinxxy.com/x/p' . $i, range(1, 51)))), '/Höchstens 50/'), 'Sammel-Links: höchstens 50');
$res = ab_bulk_add($U['dan'], $LB, "https://jinxxy.com/Foxy/wolf\n\nhttps://jinxxy.com/Foxy/robo\nhttps://evil.example/a/b\nhttps://booth.pm/ja/items/2000000\nhttps://jinxxy.com/Foxy/wolf");
t($res['ok'] === 2 && count($res['results']) === 4 && !$res['results'][2][1] && str_contains($res['results'][3][2], '18+'), 'Sammel-Links: 2 gespeichert, fremde Domain + 18+ einzeln gemeldet, Dublette entfernt');
t(ab_fav_import_undo($U['dan'], $res['import_id']) === 2 && count(ab_list_items($LB)) === 0 && throws(fn() => ab_fav_import_undo($U['dan'], $res['import_id'])), 'Sammel-Import rückgängig (einmal)');

// ---------- JSON der eigenen Listen ----------
$ex = ab_fav_export($U['ann']);
t($ex['format'] === 'ghostnode-favorites-v1' && count($ex['lists']) === 2 && $ex['lists'][0]['items'][0]['url'] !== '' && !str_contains(json_encode($ex), 'user_id'), 'Export der eigenen Listen');
$json = json_encode(['format' => 'ghostnode-favorites-v1', 'lists' => [
    ['name' => 'wunschliste', 'items' => [['url' => 'https://jinxxy.com/Foxy/fox'], ['url' => 'https://jinxxy.com/Foxy/wolf', 'note' => 'neu', 'categories' => ['furry'], 'rating' => 3]]],
    ['name' => 'Ideen', 'items' => [['url' => 'https://jinxxy.com/Foxy/robo', 'categories' => ['roboter']], ['url' => 'javascript:alert(1)'], ['url' => 'https://booth.pm/ja/items/1', 'name' => 'Lewd Fox']]]]]);
$REQ = [];
$pv = ab_fav_import($U['ann'], $json, true);
t($REQ === [] && $pv['dups'] === 1 && $pv['lists'][0]['items'] === 1 && !$pv['lists'][0]['new_list'] && $pv['lists'][1]['new_list'] && count($pv['invalid']) === 2 && $pv['added'] === 0, 'JSON-Vorschau: ohne Abruf, Dubletten/ungültig/18+ erkannt, bestehende Liste per Name');
$nb = count(ab_lists($U['ann']));
$r = ab_fav_import($U['ann'], $json, false);
$names = array_column(ab_lists($U['ann']), 'name');
t($r['added'] === 2 && in_array('Ideen', $names, true) && count($names) === $nb + 1, 'JSON-Import: 2 neu, Liste „Ideen“ angelegt');
t(ab_fav_import_undo($U['ann'], $r['import_id']) === 2 && !in_array('Ideen', array_column(ab_lists($U['ann']), 'name'), true) && count(ab_list_items($L)) === 3, 'JSON-Import rückgängig: Einträge und neue leere Liste weg');
t(throws(fn() => ab_fav_import($U['ann'], '{"format":"anders"}', true), '/Format/') && throws(fn() => ab_fav_import($U['ann'], json_encode(['format' => 'ghostnode-favorites-v1', 'lists' => [['name' => 'x', 'items' => array_map(fn($i) => ['url' => 'https://jinxxy.com/a/p' . $i], range(1, 51))]]]), true), '/50/'), 'falsches Format / zu viele Einträge → abgelehnt');

// ---------- Ratenlimits ----------
$db->prepare('DELETE FROM ab_rate WHERE user_id = ?')->execute([$U['ben']]);
for ($i = 0; $i < AB_IMPORT_PER_HOUR; $i++) $db->prepare("INSERT INTO ab_rate (user_id, kind, ts) VALUES (?, 'import', ?)")->execute([$U['ben'], time()]);
t(throws(fn() => ab_bulk_add($U['ben'], ab_lists($U['ben'])[0]['id'], 'https://jinxxy.com/Foxy/wolf'), '/Importe/'), 'Importe: höchstens 10 pro Stunde');
for ($i = 0; $i < AB_FETCH_PER_HOUR; $i++) $db->prepare("INSERT INTO ab_rate (user_id, kind, ts) VALUES (?, 'fetch', ?)")->execute([$U['ben'], time()]);
t(throws(fn() => ab_fav_add($U['ben'], ab_lists($U['ben'])[0]['id'], 'https://jinxxy.com/Foxy/robo2'), '/Seitenabrufe/'), 'Seitenabrufe: Obergrenze je Stunde');
t(ab_fav_add($U['ben'], ab_lists($U['ben'])[0]['id'], 'https://jinxxy.com/Foxy/robo') > 0, 'schon bekanntes, frisches Produkt zählt nicht als Abruf');

// ---------- Not-Aus / Wartung ----------
set_setting('discord_nsfw_off', '1');
t(throws(fn() => ab_fav_add($U['cat'], ab_lists($U['cat'])[0]['id'], 'https://jinxxy.com/Foxy/wolf2'), '/Not-Aus/') && str_starts_with(ab_task(), 'pausiert'), 'Not-Aus: keine Abrufe, Aufgabe pausiert');
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '1');
t(throws(fn() => ab_suggest($U['ann'], $f1), '/Wartung/'), 'Wartung: keine Vorschläge');
set_setting('maintenance', '');

// ---------- Community-Datenbank ----------
$b1 = ab_suggest($U['ann'], $f1);
t(ab_base($b1)['status'] === 'pending' && ab_base($b1)['categories'] === 'furry' && ab_base_view($b1, 0) === null && ab_base_view($b1, 0, true) !== null, 'Vorschlag: pending, öffentlich unsichtbar, Moderation sieht ihn');
t(throws(fn() => ab_suggest($U['ben'], $fB), '/schon vorgeschlagen/'), 'gleiches Produkt nur einmal vorschlagbar');
t(throws(fn() => ab_suggest($U['ben'], $f1), '/nicht gefunden/'), 'nur eigene Favoriten vorschlagen');
ab_mod($b1, 'approve', 'passt');
ab_mod_edit($b1, ['categories' => ['furry'], 'platform' => 'beide', 'features' => ['physbones', 'gogoloco'], 'tags' => 'fuchs', 'perf_pc' => 'good', 'perf_quest' => 'quatsch', 'license_note' => 'nur persönlich, kein Reupload']);
$bv = ab_base_view($b1, 0);
t($bv && $bv['status'] === 'approved' && $bv['perf_pc'] === 'good' && $bv['perf_quest'] === '' && !isset($bv['submitted_by']) && !isset($bv['mod_note']), 'Freigabe + Bearbeitung; öffentlich ohne Einreicher/Moderationsnotiz');
$au = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Avatar-Basen:%'")->fetchColumn();
t($au >= 2, 'Moderation im Protokoll');
$fGum = array_values(array_filter(ab_list_items($L), fn($x) => $x['store'] === 'gumroad'))[0]['id'];
$fBoo = array_values(array_filter(ab_list_items($L), fn($x) => $x['store'] === 'booth'))[0]['id'];
$b2 = ab_suggest($U['ann'], $fGum); ab_mod($b2, 'approve');
$b3 = ab_suggest($U['ann'], $fBoo); ab_mod($b3, 'reject');
$ids = fn(array $l) => array_column($l, 'id');
t($ids(ab_db_list([])) === [$b2, $b1], 'Liste: nur freigegebene (abgelehnte nicht)');
t($ids(ab_db_list(['cat' => 'furry'])) === [$b1] && $ids(ab_db_list(['cat' => 'kemono'])) === [$b2] && $ids(ab_db_list(['platform' => 'quest'])) === [$b1] && $ids(ab_db_list(['store' => 'gumroad'])) === [$b2], 'Filter Kategorie, Plattform, Shop');
t($ids(ab_db_list(['price' => '10'])) === [$b2] && $ids(ab_db_list(['features' => ['gogoloco']])) === [$b1] && $ids(ab_db_list(['q' => 'fennec'])) === [$b1] && $ids(ab_db_list(['creator' => 'Foxy'])) === [$b1] && ab_db_list(['q' => "x' OR 1=1 --"]) === [], 'Filter Preis, Features, Suche, Creator; SQL-Zeichen harmlos');
// Melden
t(throws(fn() => ab_report(0, $b1, 'wrong', '')), 'melden nur angemeldet');
ab_report($U['ben'], $b1, 'wrong', 'Preis falsch'); ab_report($U['cat'], $b1, 'dead', '');
t(str_contains(ab_report($U['ben'], $b1, 'wrong', ''), 'schon') && ab_base($b1)['status'] === 'approved' && ab_base($b1)['reports'] === 2, 'doppelt melden zählt nicht; 2 Meldungen → bleibt sichtbar');
ab_report($U['dan'], $b1, 'nsfw', '');
t(ab_base($b1)['status'] === 'pending' && ab_base_view($b1, 0) === null && count(array_filter(ab_mod_queue(), fn($b) => $b['id'] === $b1 && count($b['report_list']) === 3)) === 1, 'ab 3 Meldungen zurück in die Prüfung (Warteschlange mit Gründen)');
ab_mod($b1, 'approve');
t(ab_base($b1)['status'] === 'approved' && ab_base($b1)['reports'] === 0, 'erneut freigegeben, Meldungen erledigt');
// 18+ nachträglich erkannt → ausgeblendet
$PAGES['https://sahil.gumroad.com/l/pencil'][1] = str_replace('Kemono base for VRChat.', 'Kemono base with NSFW toggle.', $PAGES['https://sahil.gumroad.com/l/pencil'][1]);
$db->exec('UPDATE ab_products SET fetched = fetched - 90000');
ab_task();
t(ab_base($b2)['status'] === 'hidden' && ab_base($b2)['blocked'] === 1 && !in_array($b2, $ids(ab_db_list([])), true) && throws(fn() => ab_mod($b2, 'approve'), '/18\+/'), 'nachträglich 18+: automatisch ausgeblendet, nicht freigebbar');
$pb = ab_product_by_url('https://sahil.gumroad.com/l/pencil');
t($pb['image'] === '' && !glob(DATA_DIR . '/uploads/avatarbasen/' . substr(hash('sha256', 'img|https://public-files.gumroad.com/hkgm5g2q0x'), 0, 24) . '.*'), 'M2: gesperrtes Produkt – Bilddatei gelöscht, image leer');

// ---------- JSON der Community-Datenbank ----------
$ex = ab_db_export();
t($ex['format'] === 'ghostnode-avatarbases-v1' && count($ex['bases']) === 1 && $ex['bases'][0]['license_note'] === 'nur persönlich, kein Reupload', 'Export der freigegebenen Einträge');
$dj = json_encode(['format' => 'ghostnode-avatarbases-v1', 'bases' => [
    ['name' => 'Import Drache', 'creator' => 'Drako', 'url' => 'https://jinxxy.com/Drako/drache', 'price_cents' => 4000, 'currency' => 'usd', 'categories' => ['fantasy'], 'platform' => 'pc', 'perf_pc' => 'poor'],
    ['name' => 'Eigenes Modell', 'url' => 'https://example.org/shop/model', 'price_cents' => 0],
    ['name' => 'Fennec doppelt', 'url' => 'https://jinxxy.com/Foxy/fox'],
    ['name' => 'Fox Lewd Edition', 'url' => 'https://jinxxy.com/x/lewd'],
    ['name' => 'Intern', 'url' => 'https://intern.example.org/x'],
    ['name' => 'http', 'url' => 'http://example.org/x'],
    ['name' => 'Import Drache 2', 'url' => 'https://jinxxy.com/Drako/drache']]]);
$REQ = [];
$pv = ab_db_import($U['mod'], $dj, true);
t($pv['new'] === 2 && count($pv['skipped']) === 5 && $REQ === [] && (int)$db->query("SELECT COUNT(*) FROM ab_bases WHERE source = 'json'")->fetchColumn() === 0, 'DB-Trockenlauf: 2 neu, 5 übersprungen (Dublette, 18+, intern, http, doppelt in Datei), nichts gespeichert, kein Abruf');
$r = ab_db_import($U['mod'], $dj, false);
$names = array_column(ab_db_list([]), 'name');
t(in_array('Import Drache', $names, true) && in_array('Eigenes Modell', $names, true) && ab_db_list(['store' => 'other'])[0]['name'] === 'Eigenes Modell', 'DB-Import: freigegeben, „other“-Shop nur hier');
t(ab_db_import_undo($r['import_id']) === 2 && !in_array('Import Drache', array_column(ab_db_list([]), 'name'), true) && !ab_product_by_url('https://jinxxy.com/Drako/drache'), 'DB-Import rückgängig (Produktdaten ohne Favoriten mit entfernt)');

// ---------- Datenschutz ----------
$exu = ab_export_user($U['ann']);
t(isset($exu['favorites']['lists'], $exu['suggestions'], $exu['reports']) && count($exu['suggestions']) >= 3, 'Datenexport (Mein Bereich)');
ab_delete_user($U['cat']);
t((int)$db->query('SELECT COUNT(*) FROM ab_favs WHERE user_id = ' . (int)$U['cat'])->fetchColumn() === 0 && (int)$db->query('SELECT COUNT(*) FROM ab_reports WHERE user_id = ' . (int)$U['cat'])->fetchColumn() === 0, 'Konto gelöscht → Favoriten, Listen, Meldungen weg');

// ---------- Sicherheits-Review (H1/H2/M1/M2/M3/L2–L5/L9) ----------
$miss = [];
foreach (['NSFW-Version', '18+-Toggle', '#nsfw', 'ＮＳＦＷ', "ns\u{200B}fw", "n\u{202E}sfw", "ns\u{2060}fw", 'lewd~', 'R18+', 'R-18G', 'nsfw&sfw', 'N S F W', 'n.s.f.w', '(NSFW)', 'nsfw✨', 'Explicit', 'sexy body', 'nude.', 'NSFW版', '18禁アバター', '成人向け', 'アダルト向け', 'Mature content', "\u{1F51E} Base", 'n5fw toggle', 'p0rn', 'Hentai Edition'] as $x) if (!ab_is_adult($x)) $miss[] = $x;
t($miss === [], 'H1: 18+-Umgehungen erkannt (Vollbreite, Nullbreite, Bidi, Satzzeichen, Leerzeichen, CJK) ' . json_encode($miss, JSON_UNESCAPED_UNICODE));
$fp = [];
foreach (['Gumdrops', 'Fennec Fox Base', 'Wolf | VRC | FT', 'Sussex Fox', 'Adulthood Robot', 'spsx', 'Physbones', 'Version 1.8+', 'Kemono base for VRChat.'] as $x) if (ab_is_adult($x)) $fp[] = $x;
t($fp === [], 'H1: Gegenproben bleiben erlaubt (Teilwörter in normalen Wörtern) ' . json_encode($fp));
t(ab_is_adult('DPS Meter') && ab_is_adult('Mature?'), 'H1: bewusst streng – „DPS“ und „Mature“ als ganzes Wort blockieren');
t(throws(fn() => ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://jinxxy.com/Foxy/longdesc'), '/18\+/'), 'H1: 18+-Begriff erst hinter Zeichen 1000 der Beschreibung → trotzdem erkannt (Prüfung vor dem Kürzen)');
t(throws(fn() => ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://booth.pm/ja/items/3000000'), '/Altersabfrage|18\+/') && throws(fn() => ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://booth.pm/ja/items/3000001'), '/Altersabfrage/'), 'H2: Altersabfrage auch mit og:title / Produktdaten (Booth-Knopf, Text) → abgelehnt');
t(throws(fn() => ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://jinxxy.com/Foxy/restricted'), '/18\+/') && throws(fn() => ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://jinxxy.com/Foxy/sellernsfw'), '/18\+/')
    && throws(fn() => ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://sahil.gumroad.com/l/adultflag'), '/18\+/'), 'H2: Shop-Kennzeichen in escapetem/HTML-kodiertem JSON (Jinxxy restrictions/seller_nsfw, Gumroad is_adult)');
t(ab_fav_add($U['dan'], ab_lists($U['dan'])[0]['id'], 'https://jinxxy.com/Foxy/clean') > 0, 'H2: leere restrictions / seller_nsfw:false → erlaubt');
t(throws(fn() => ab_norm_url('https://a.b.gumroad.com/l/x')) && throws(fn() => ab_norm_url('https://evil.com\\.gumroad.com/l/a')) && throws(fn() => ab_norm_url('https://-x.gumroad.com/l/a')) && ab_norm_url('https://Shop.Booth.PM/items/12')[1] === 'https://booth.pm/ja/items/12', 'M1/L1: Shop-Hosts nur mit einer Subdomain-Ebene');
// M1: Zeitbudget, Sperre, Bildabrufe im Ratenlimit
$LD = ab_lists($U['dan'])[0]['id'];
$db->prepare('DELETE FROM ab_rate WHERE user_id = ?')->execute([$U['dan']]);
$GLOBALS['__ab_budget'] = -1;
$res = ab_bulk_add($U['dan'], $LD, "https://jinxxy.com/Foxy/a1\nhttps://jinxxy.com/Foxy/a2");
unset($GLOBALS['__ab_budget']);
t($res['ok'] === 0 && count($res['later']) === 2 && str_contains($res['results'][0][2], 'später erneut'), 'M1: Zeitbudget abgelaufen → Rest „später erneut“');
$hold = [];
for ($i = 0; $i < AB_IMPORT_SLOTS; $i++) { $h = fopen(DATA_DIR . '/avatarbasen/import_' . $i . '.lock', 'c'); flock($h, LOCK_EX); $hold[] = $h; }
t(throws(fn() => ab_bulk_add($U['dan'], $LD, 'https://jinxxy.com/Foxy/wolf'), '/schon 2 Importe/'), 'M1: höchstens 2 Importe gleichzeitig (server-weite Sperre)');
foreach ($hold as $h) { flock($h, LOCK_UN); fclose($h); }
$rc = fn() => (int)$db->query("SELECT COUNT(*) FROM ab_rate WHERE kind = 'fetch' AND user_id = " . (int)$U['dan'])->fetchColumn();
$PAGES['https://jinxxy.com/Foxy/a3'] = [200, $jinxxy('A3 Base', '3.00')];
$r0 = $rc(); ab_fav_add($U['dan'], $LD, 'https://jinxxy.com/Foxy/a3');
t($rc() - $r0 === 2, 'M1: Bildabruf zählt im Ratenlimit mit (Seite + Bild = 2)');
$src = (string)file_get_contents($root . '/avatarbasen.php');
t(substr_count($src, '$release();') >= 2, 'M1: Sitzung vor langen Importen freigegeben');
// L2
$fw = ab_fav_add($U['dan'], $LD, 'https://jinxxy.com/Foxy/widimg');
t(array_values(array_filter(ab_list_items($LD), fn($x) => $x['id'] === $fw))[0]['image'] === '', 'L2: Bild über 4096 px → kein Bild');
// M3
t(throws(fn() => ab_fav_add($U['dan'], $LD, 'https://jinxxy.com/Foxy/wolf', ['note' => 'hat eine NSFW-Version']), '/18\+/') && throws(fn() => ab_fav_update($U['dan'], $fw, ['tags' => 'fuchs, lewd']), '/18\+/')
    && throws(fn() => ab_list_create($U['dan'], 'Meine 18+ Liste'), '/18\+/'), 'M3: 18+ in Notiz, Tags oder Listenname → abgelehnt');
$db->prepare("UPDATE ab_favs SET note = 'ns fw' WHERE id = ?")->execute([$fw]);
$db->prepare("UPDATE ab_favs SET note = 'n s f w' WHERE id = ?")->execute([$fw]);
t(throws(fn() => ab_list_share($U['dan'], $LD, true), '/geteilt/') && throws(fn() => ab_suggest($U['dan'], $fw), '/18\+/'), 'M3: Altbestand mit 18+-Notiz → weder teilen noch vorschlagen');
$db->prepare("UPDATE ab_favs SET note = '' WHERE id = ?")->execute([$fw]);
// L3
$weird = json_encode(['format' => 'ghostnode-favorites-v1', 'lists' => [['name' => ['x'], 'items' => [['url' => ['a'], 'tags' => [['x']]], ['url' => 'https://jinxxy.com/Foxy/wolf', 'note' => ['a' => 1], 'rating' => ['5'], 'categories' => 'furry', 'features' => [['x']], 'platform' => [1], 'state' => null]]], ['name' => 'y', 'items' => 'kaputt'], 'nope']]);
t(!throws(fn() => ab_fav_import($U['dan'], $weird, true)) && ab_fav_import($U['dan'], $weird, true)['lists'][0]['items'] === 1, 'L3: falsche Typen im JSON → kein Absturz, Werte verworfen');
$deep = '{"format":"ghostnode-favorites-v1","lists":' . str_repeat('[', 40) . str_repeat(']', 40) . '}';
t(throws(fn() => ab_fav_import($U['dan'], $deep, true), '/Format/'), 'L3: JSON-Tiefe begrenzt (16)');
$wdb = json_encode(['format' => 'ghostnode-avatarbases-v1', 'bases' => [['name' => ['x'], 'url' => 'https://jinxxy.com/Q/q'], ['name' => 'Typtest', 'url' => 'https://jinxxy.com/Q/typ', 'perf_pc' => ['good'], 'perf_quest' => 5, 'price_cents' => 'abc', 'currency' => ['usd'], 'tags' => 'x', 'creator' => ['y'], 'description' => ['z']]]]);
$pv = ab_db_import($U['mod'], $wdb, true);
t($pv['new'] === 1 && count($pv['skipped']) === 1, 'L3: DB-Import mit falschen Typen → kein Absturz');
// L4
$tok = ab_pending_put($U['dan'], 'fav', '{"x":1}', ['n' => 1]);
t(ab_pending_get($U['dan'], 'fav', $tok)[0] === '{"x":1}' && ab_pending_get($U['ben'], 'fav', $tok) === null && ab_pending_get($U['dan'], 'db', $tok) === null && ab_pending_get($U['dan'], 'fav', $tok, time() + AB_PENDING_TTL + 1) === null && ab_pending_get($U['dan'], 'fav', 'x') === null, 'L4: Vorschau in der Datenbank – nur eigene, passende Art, mit Ablauf');
t(!str_contains($src, "\$_SESSION['ab_json") && str_contains($src, 'ab_pending_put('), 'L4: kein Import-JSON in der Sitzung');
// L5
set_setting('discord_nsfw_off', '1');
t(throws(fn() => ab_db_import($U['mod'], $wdb, false), '/Not-Aus/') && ab_db_import($U['mod'], $wdb, true)['new'] === 1, 'L5: Moderations-Import bei Not-Aus gesperrt (Vorschau geht)');
set_setting('discord_nsfw_off', '');
// L9
t(ab_line("Fuchs\u{202E}esaB\u{200B} X", 80) === 'FuchsesaB X', 'L9: Bidi- und Nullbreite-Zeichen aus Texten entfernt');

// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank; dort ohne Fake-Transport → keine Abrufe) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__net_resolve"] = function ($h) { return ["10.0.0.1"]; };'   // Sicherheitsnetz: echte Shops nie erreichbar
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["avatarbasen.php", "search.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    $r = req('/avatarbasen.php');
    preg_match_all('/class="ab-card sz-(s|m|l|xl)/', $r['body'], $cm);
    t($r['code'] === 200 && str_contains($r['body'], 'class="ab-grid nx-masonry"') && str_contains($r['body'], 'Fennec Fox Base') && $cm[1] && str_contains($r['body'], 'CLOUD Act') && str_contains($r['body'], 'ohne Gewähr'), 'Liste für Gäste: 4er-Raster, Einträge, Quellen-/Anbieter-Hinweis');
    t(str_contains(req('/avatarbasen.php?cat=furry')['body'], 'Fennec') && !str_contains(req('/avatarbasen.php?cat=kemono')['body'], 'Fennec Fox Base</a>'), 'Filter über die Adresse (Furry Hub → ?cat=furry)');
    $r = req('/avatarbasen.php?id=' . $b1);
    t($r['code'] === 200 && str_contains($r['body'], 'rel="noopener noreferrer nofollow"') && str_contains($r['body'], 'Externer Shop') && str_contains($r['body'], 'nur persönlich, kein Reupload') && str_contains($r['body'], 'Phys Bones'), 'Detailseite: Fakten, Features, Lizenz, externer Link mit nofollow');
    t(req('/avatarbasen.php?id=' . $b3)['code'] === 404, 'abgelehnter Eintrag: 404');
    $imgId = (string)ab_product_by_url('https://jinxxy.com/Foxy/fox')['image'];
    $r = req('/avatarbasen.php?img=' . $imgId);
    t($r['code'] === 200 && preg_match('#Content-Type: image/(webp|jpeg)#i', $r['head']) && str_contains($r['head'], 'nosniff') && req('/avatarbasen.php?img=../../etc')['code'] === 404, 'Bild vom eigenen Server (nosniff), ungültige ID → 404');
    $r = req('/avatarbasen.php?fav=1');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next='), 'Favoriten ohne Anmeldung → Anmeldung');
    $ja = $login('ann');
    $r = req('/avatarbasen.php?fav=1', $ja);
    t($r['code'] === 200 && str_contains($r['body'], 'Meine Favoriten') && str_contains($r['body'], 'Summe:') && str_contains($r['body'], 'Mein Traum-Fuchs') && str_contains($r['head'], 'no-store'), 'Meine Favoriten: Liste mit Summe und Notiz');
    t(!str_contains($r['body'], 'Pencil Kemono') && str_contains($r['body'], 'nicht mehr verfügbar'), 'M2: gesperrter Favorit ohne Name/Bild, nur Hinweis');
    $nl = count(ab_lists($U['ann']));
    $r = req('/avatarbasen.php', $ja, ['action' => 'list_create', 'name' => 'Ohne Token'], array_merge($same, ['X-CSRF-Token: falsch']));
    t($r['code'] === 403 && count(ab_lists($U['ann'])) === $nl, 'falsches CSRF-Token: 403');
    $r = req('/avatarbasen.php', $ja, ['action' => 'list_create', 'name' => 'Fremd'], ['Origin: https://boese.example']);
    t($r['code'] === 403 && count(ab_lists($U['ann'])) === $nl, 'fremde Herkunft: 403');
    $r = req('/avatarbasen.php', $ja, ['action' => 'list_create', 'name' => 'HTTP-Liste <script>'], $same);
    t($r['code'] === 302 && count(ab_lists($U['ann'])) === $nl + 1, 'mit Token: Liste angelegt');
    $r = req('/avatarbasen.php?fav=1', $ja);
    t(str_contains($r['body'], 'HTTP-Liste &lt;script&gt;') && !str_contains($r['body'], 'HTTP-Liste <script>'), 'Ausgabe maskiert');
    $sid = ab_list_share($U['ann'], $L, true);
    $r = req('/avatarbasen.php?s=' . $sid);
    t($r['code'] === 200 && str_contains($r['body'], 'Mein Traum-Fuchs') && !str_contains($r['body'], 'Ann Test') && !str_contains($r['body'], 'ann' . $tag) && str_contains($r['body'], 'noindex'), 'geteilte Liste für Gäste: Einträge, kein Name, noindex');
    ab_list_share($U['ann'], $L, false);
    t(req('/avatarbasen.php?s=' . $sid)['code'] === 404, 'nach „privat“: 404');
    $r = req('/avatarbasen.php?export=fav', $ja);
    t($r['code'] === 200 && str_contains($r['body'], '"ghostnode-favorites-v1"') && str_contains($r['head'], 'attachment'), 'Export eigener Listen als Datei');
    t(req('/avatarbasen.php?export=db', $ja)['code'] === 403 && req('/avatarbasen.php?export=fav')['code'] === 401, 'DB-Export nur Moderation, Favoriten-Export nur angemeldet');
    $jb = $login('ben');
    $r = req('/avatarbasen.php', $jb, ['action' => 'fav_delete', 'fid' => $f1], $same);
    t(ab_fav_own($U['ann'], $f1) !== null && str_contains(req('/avatarbasen.php?fav=1', $jb)['body'], 'Favorit nicht gefunden'), 'fremder Favorit über HTTP: nicht löschbar');
    t(req('/avatarbasen.php?mod=1', $jb)['code'] === 403, 'Moderation ohne Recht: 403');
    $r = req('/avatarbasen.php', $jb, ['action' => 'mod', 'bid' => $b1, 'do' => 'delete'], $same);
    t($r['code'] === 403 && ab_base($b1) !== null, 'Moderations-Aktion ohne Recht: 403');
    $jm = $login('mod');
    t(str_contains(req('/avatarbasen.php?mod=1', $jm)['body'], 'Moderation'), 'Moderation mit Recht');
    $r = req('/avatarbasen.php', $jm, ['action' => 'mod', 'bid' => $b1, 'do' => 'hide', 'note' => 'Test'], $same);
    t($r['code'] === 302 && ab_base($b1)['status'] === 'hidden', 'Moderation mit Recht: ausgeblendet');
    ab_mod($b1, 'approve');
    $r = req('/search.php?q=Fennec&json=1');
    t(str_contains($r['body'], 'avatarbasen.php?id=' . $b1), 'globale Suche findet die Avatar-Basis');
} finally {
    proc_terminate($proc);
    foreach (['discord_nsfw_off', 'maintenance'] as $k) set_setting($k, '');
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
