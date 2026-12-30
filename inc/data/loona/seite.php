<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite (loona.php): Sichtbarkeit, Rechte, Speichern von Terminen und Kontakt-Links, Seitenrahmen.
 * Gespeichert wird in der Tabelle settings (SQLite und MySQL, im Datenbank-Backup): loona_public, loona_termine, loona_links,
 * loona_texte, loona_texte_alt (änderbare Texte, texte.php).
 */
require_once __DIR__ . '/zeichen.php';
require_once __DIR__ . '/texte.php';

const LOONA_URL = 'https://ghostnode-labs.dev/loona.php';
/** Stil, Skript und Bilder liegen beim Rest der Seite in inc/ (per Webserver gesperrt), ausgeliefert werden sie nur über PHP */
const LOONA_DATEI_ORDNER = __DIR__ . '/dateien';
/** loona.php?datei=<Name> (nur Besitzerin); Bilder über b-<name> aus LOONA_BILDER */
const LOONA_HAUPT_DATEIEN = ['stil' => ['loona.css', 'text/css; charset=utf-8'], 'skript' => ['loona.js', 'text/javascript; charset=utf-8'],
    'editorstil' => ['editor.css', 'text/css; charset=utf-8'], 'editor' => ['editor.js', 'text/javascript; charset=utf-8']];
const LOONA_UNTERTITEL = 'Wichtige Infos über mich, meine Interessen und Projekte sowie Hinweise für den Umgang mit mir in VRChat und im echten Leben.';
/** Name => [Menütext, Titel, Kurzbeschreibung für „Was gibt's hier?“] */
const LOONA_SEITEN = [
    'start'         => ['Startseite', 'Hi, ich bin Sylvie', ''],
    'ueber'         => ['Über mich', 'Über mich', 'wer hier nachts noch am Basteln ist'],
    'furry'         => ['Furry', 'Furry', 'was das Fandom für mich ist'],
    'vrchat'        => ['VRChat', 'VRChat', 'ruhige Welten, Freunde und Dance-Nights'],
    'gaming'        => ['Gaming', 'Gaming', 'Zelda, Minecraft und kein Fußball'],
    'technik'       => ['Technik & Projekte', 'Technik & Projekte', 'Server, Linux und „Warum geht das jetzt nicht?“'],
    'musik'         => ['Musik', 'Musik', 'EDM, Pop und Rock'],
    'conventions'   => ['Conventions', 'Conventions & Treffen', 'wo du mich vielleicht triffst'],
    'fursona'       => ['Fursona', 'Meine Fursona: Loona', 'also ich, nur mit Säbelzähnen'],
    'fursuit'       => ['Fursuit', 'Mein Fursuit', 'noch Zukunftsmusik'],
    'sylvanclub'    => ['The Sylvan Club', 'The Sylvan Club', 'mein EDM-Club in VRChat'],
    'grenzen'       => ['Meine Grenzen', 'Meine Grenzen', 'bitte einmal lesen, bevor du mich boopst'],
    'kontakt'       => ['Kontakt', 'Kontakt', 'wo du mich findest'],
    'privatsphaere' => ['Privatsphäre', 'Privatsphäre', 'was hier mit Absicht fehlt'],
];
/** Menü in Gruppen (Privatsphäre steht in der Fußzeile und hier bei „Gut zu wissen“) */
const LOONA_MENUE = [
    'Ich'         => ['start', 'ueber', 'fursona', 'fursuit'],
    'Meine Welt'  => ['furry', 'vrchat', 'gaming', 'technik', 'musik', 'conventions'],
    'Community'   => ['sylvanclub'],
    'Wichtig'     => ['grenzen', 'privatsphaere', 'kontakt'],
];
const LOONA_FUSS = ['ueber' => 'Über mich', 'conventions' => 'Conventions', 'technik' => 'Projekte', 'sylvanclub' => 'Community', 'kontakt' => 'Kontakt', 'privatsphaere' => 'Privatsphäre'];

const LOONA_KATEGORIEN = ['con' => 'Furry Convention', 'furwalk' => 'Furwalk', 'furdance' => 'Furdance', 'treffen' => 'Community-Treffen', 'vrchat' => 'VRChat-Event', 'sonstiges' => 'Sonstiges Treffen'];
const LOONA_STATUS = ['geplant' => 'geplant', 'vorauss' => 'voraussichtlich', 'moechte' => 'ich möchte hin'];
const LOONA_PLATTFORMEN = ['telegram' => 'Telegram', 'bluesky' => 'Bluesky', 'reddit' => 'Reddit', 'discord' => 'Discord', 'web' => 'Persönliche Website'];
const LOONA_MAX_TERMINE = 40;
const LOONA_MELDUNGEN = [
    'ok'     => 'Gespeichert.',
    'titel'  => 'Der Termin braucht einen Titel.',
    'datum'  => 'Das Datum passt nicht (das Ende darf nicht vor dem Anfang liegen).',
    'voll'   => 'Mehr als 40 Termine passen nicht. Lösch erst einen alten.',
    'weg'    => 'Diesen Termin gibt es nicht mehr.',
    'link'   => 'Nur https-Adressen, ohne Leerzeichen und höchstens 200 Zeichen. Gespeichert wurde nichts.',
    'texte'        => 'Texte gespeichert.',
    'texte_gleich' => 'Es gab nichts zu speichern.',
    'texte_zurueck' => 'Letzte Änderung zurückgenommen.',
    'texte_nichts' => 'Es gibt nichts zum Zurücknehmen.',
    'texte_voll'   => 'Zusammen sind es mehr als 60.000 Zeichen. Gespeichert wurde nichts.',
];

// ---------- Eigene Domain (inc/data/loona/domain.php, server/module/91-loona.sh) ----------

function loona_domain_ok(string $d): bool { return strlen($d) <= 200 && preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$/D', $d) === 1; }

/** Domain, unter der DIESE Anfrage läuft ('' = Hauptseite). Kommt nur aus dem nginx-Block, nie aus dem Host-Kopf. */
function loona_dm(): string {
    $d = (string)($_SERVER['GN_LOONA_DOMAIN'] ?? '');
    return loona_domain_ok($d) ? $d : '';
}

/** Eingeschaltete Domain aus der Datei, die nur das Root-Script schreibt ('' = keine) */
function loona_adresse(): string {
    $d = trim((string)@file_get_contents(defined('LOONA_DOMAIN_FILE') ? LOONA_DOMAIN_FILE : '/etc/ghostnode/loona.public'));
    return loona_domain_ok($d) ? $d : '';
}

/** Adresse einer Unterseite unter der eigenen Domain */
function loona_domain_url(string $domain, string $seite): string { return 'https://' . $domain . '/' . ($seite === 'start' ? '' : $seite); }

// ---------- Sichtbarkeit und Rechte ----------

function loona_oeffentlich(): bool { return setting('loona_public', '0') === '1'; }

/** Das echte Besitzerinnen-Konto – nicht in „Ansicht als Rolle“ */
function loona_besitzerin(?array $u): bool {
    try {
        return $u !== null && empty($u['preview']) && page_is_site_owner($u);
    } catch (Throwable $e) { return false; }
}

/**
 * Die Anfrage so umschreiben, wie Apache sie bei einer fehlenden Datei an go.php weiterreicht („ErrorDocument 404 /go.php“:
 * Methode GET, keine Parameter, Pfad in REDIRECT_URL). Rückgabe: [Server, Get, Post, Request] im Original.
 */
function loona_als_fehlend(): array {
    $echt = [$_SERVER, $_GET, $_POST, $_REQUEST];
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = preg_replace('#/[^/]*$#D', '/go.php', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
    $_SERVER['REDIRECT_STATUS'] = '404';
    $_SERVER['REDIRECT_URL'] = explode('?', $uri, 2)[0];
    $_SERVER['REDIRECT_QUERY_STRING'] = (string)($_SERVER['QUERY_STRING'] ?? '');
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = $_POST = $_REQUEST = [];
    return $echt;
}

/**
 * Könnte das die Besitzerin sein? Liest die Sitzung nur (ohne Kopfzeilen, ohne etwas zu speichern) und lässt current_user() unberührt,
 * damit go.php für alle anderen genau so läuft wie bei einer fehlenden Adresse. Entschieden wird danach mit loona_besitzerin().
 */
function loona_kandidatin(): bool {
    if (!auth_has_cookie()) return false;
    $grenze = (string)session_cache_limiter();
    session_cache_limiter('');
    auth_session();
    $s = $_SESSION['auth'] ?? [];
    $gleiche = session_id() === ($_COOKIE[auth_cookie_name()] ?? null);
    session_abort();
    session_cache_limiter($grenze);
    unset($_SESSION);
    // PHP schickt beim zweiten Sitzungsstart dasselbe Cookie noch einmal, und zwar ohne Ablaufdatum: bei einer fehlenden Adresse kommt
    // keines, und bei der Besitzerin ginge „angemeldet bleiben“ verloren. Eine wirklich erneuerte Sitzungs-ID geht weiter hinaus.
    $alt = (string)($_COOKIE[auth_cookie_name()] ?? '');
    if ($gleiche) header_register_callback(static function () use ($alt): void {
        if (session_id() === '' || session_id() === $alt) header_remove('Set-Cookie');
    });
    $u = empty($s['uid']) || !empty($s['preview']) ? null : user_load((int)$s['uid']);
    return $u !== null && loona_besitzerin($u);
}

/** Dieselbe Antwort wie für eine fehlende Adresse (go.php), ohne Spur, dass es hier etwas gibt */
function loona_404(): void {
    loona_als_fehlend();
    require APP_ROOT . '/go.php';
    exit;
}

// ---------- Daten ----------

function loona_termine_start(): array {
    return [['id' => 'ef31', 'kat' => 'con', 'titel' => 'Eurofurence 31', 'von' => '2027-08-18', 'bis' => '2027-08-22', 'ort' => 'CCH Hamburg, Deutschland',
        'status' => 'geplant', 'notiz' => 'Thema: „Midnight at the Lab“. Ich plane, als Super Sponsor dabei zu sein.', 'wichtig' => true]];
}

function loona_termine(): array {
    $roh = setting('loona_termine', '');
    $liste = $roh === '' ? loona_termine_start() : json_decode($roh, true);
    if (!is_array($liste)) return [];
    $liste = array_values(array_filter($liste, fn($t) => is_array($t) && isset($t['id'], $t['titel'])));
    usort($liste, fn($a, $b) => [($a['von'] ?? '') === '', (string)($a['von'] ?? '')] <=> [($b['von'] ?? '') === '', (string)($b['von'] ?? '')]);
    return $liste;
}

function loona_links(): array {
    $l = json_decode(setting('loona_links', ''), true);
    $out = [];
    foreach (LOONA_PLATTFORMEN as $k => $_) $out[$k] = is_array($l) && is_string($l[$k] ?? null) && loona_link_ok($l[$k]) ? $l[$k] : '';
    return $out;
}

/** Nur https, keine Zugangsdaten in der Adresse, keine Leer-, Steuer- oder Anführungszeichen */
function loona_link_ok(string $u): bool {
    if (strlen($u) > 200 || !preg_match('#^https://[a-z0-9-]+(\.[a-z0-9-]+)+(:\d{2,5})?([/?\#][^\s"\'<>\\\\`\x00-\x20\x7f]*)?$#iD', $u)) return false;
    return mb_check_encoding($u, 'UTF-8');
}

/** Eingabe als einzeilige, gekürzte Zeichenkette (Arrays und kaputte Kodierung → leer) */
function loona_feld(array $in, string $k, int $max): string {
    $v = $in[$k] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = trim((string)preg_replace('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\s]+/u', ' ', $v));
    return mb_substr($v, 0, $max);
}

function loona_datum_ok(string $d): bool {
    return $d === '' || (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]));
}

/** Änderungen der Besitzerin; Rückgabe: Schlüssel aus LOONA_MELDUNGEN */
function loona_speichern(array $in): string {
    $aktion = loona_feld($in, 'aktion', 30);
    if ($aktion === 'sichtbar') {
        $an = ($in['wert'] ?? '') === '1';
        set_setting('loona_public', $an ? '1' : '0');
        audit('Persönliche Seite', $an ? 'öffentlich geschaltet' : 'versteckt', 'security');
        return 'ok';
    }
    if ($aktion === 'links') {
        $neu = [];
        foreach (LOONA_PLATTFORMEN as $k => $_) {
            $v = is_string($in[$k] ?? null) ? trim($in[$k]) : '';
            if ($v !== '' && !loona_link_ok($v)) return 'link';
            $neu[$k] = $v;
        }
        set_setting('loona_links', (string)json_encode($neu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        audit('Persönliche Seite', 'Kontakt-Links geändert');
        return 'ok';
    }
    if ($aktion !== 'termin' && $aktion !== 'termin_weg') return 'weg';
    $liste = loona_termine();
    $id = loona_feld($in, 'id', 20);
    $pos = null;
    foreach ($liste as $i => $t) if ($t['id'] === $id) $pos = $i;
    if ($id !== '' && $pos === null) return 'weg';
    if ($aktion === 'termin_weg') {
        if ($pos === null) return 'weg';
        array_splice($liste, $pos, 1);
    } else {
        $t = [
            'id' => $id !== '' ? $id : bin2hex(random_bytes(6)),
            'kat' => isset(LOONA_KATEGORIEN[$k = loona_feld($in, 'kat', 20)]) ? $k : 'sonstiges',
            'titel' => loona_feld($in, 'titel', 100),
            'von' => loona_feld($in, 'von', 10),
            'bis' => loona_feld($in, 'bis', 10),
            'ort' => loona_feld($in, 'ort', 100),
            'status' => isset(LOONA_STATUS[$s = loona_feld($in, 'status', 20)]) ? $s : 'geplant',
            'notiz' => loona_feld($in, 'notiz', 300),
            'wichtig' => !empty($in['wichtig']),
        ];
        if ($t['titel'] === '') return 'titel';
        if (!loona_datum_ok($t['von']) || !loona_datum_ok($t['bis']) || ($t['bis'] !== '' && ($t['von'] === '' || $t['bis'] < $t['von']))) return 'datum';
        if ($pos === null) {
            if (count($liste) >= LOONA_MAX_TERMINE) return 'voll';
            $liste[] = $t;
        } else $liste[$pos] = $t;
    }
    set_setting('loona_termine', (string)json_encode(array_values($liste), JSON_UNESCAPED_UNICODE));
    audit('Persönliche Seite', $aktion === 'termin_weg' ? 'Termin gelöscht' : 'Termin gespeichert');
    return 'ok';
}

// ---------- Rechnen für die Anzeige (immer deutsche Zeit) ----------

function loona_jetzt(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')); }

/** Abstand eines Termins zu heute in Worten ('' ohne Datum oder wenn vorbei) */
function loona_noch(string $von, string $bis = '', ?string $heute = null): string {
    $heute ??= loona_jetzt()->format('Y-m-d');
    if ($von === '' || ($bis ?: $von) < $heute) return '';
    if ($von <= $heute) return $bis !== '' && $bis !== $von ? 'läuft gerade' : 'heute';
    $tage = (int)(new DateTimeImmutable($heute))->diff(new DateTimeImmutable($von))->days;
    return $tage === 1 ? 'morgen' : "noch $tage Tage";
}

/** Nächster Termin, auf den $passt zutrifft */
function loona_naechster(callable $passt): ?array {
    foreach (loona_termine() as $t) if (loona_noch((string)($t['von'] ?? ''), (string)($t['bis'] ?? '')) !== '' && $passt($t)) return $t;
    return null;
}

function loona_datum(string $d): string {
    static $monate = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    [$j, $m, $t] = array_map('intval', explode('-', $d));
    return $t . '. ' . $monate[$m] . ' ' . $j;
}

/** Spruch zur Uhrzeit bei „Über mich“ */
function loona_uhrspruch(int $stunde): string {
    return match (true) {
        $stunde < 5   => 'Genau meine Zeit.',
        $stunde < 11  => 'Viel zu früh für mich.',
        $stunde < 17  => 'Ich werde langsam wach.',
        $stunde < 22  => 'So langsam komme ich in Fahrt.',
        default       => 'Jetzt fängt der gute Teil an.',
    };
}

/** Vorige und nächste Unterseite in Menüreihenfolge */
function loona_blaettern(string $seite): array {
    $alle = array_merge(...array_values(LOONA_MENUE));
    $i = (int)array_search($seite, $alle, true);
    return [$alle[$i - 1] ?? null, $alle[$i + 1] ?? null];
}

// ---------- Ablauf ----------

function loona_run(?array $u): void {
    if (!loona_besitzerin($u)) loona_404();   // loona.php prüft das schon vorher – hier als zweite Sicherung
    if (isset($_GET['datei'])) { loona_datei_ausliefern($_GET['datei']); return; }
    $seite = $_GET['seite'] ?? 'start';
    if (!is_string($seite) || !isset(LOONA_SEITEN[$seite])) loona_404();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        guard_post();   // angemeldet, eigene Herkunft, CSRF, 2FA-Hebel
        $aktion = loona_feld($_POST, 'aktion', 30);
        if ($aktion === 'texte' || $aktion === 'texte_zurueck') {
            require_once __DIR__ . '/editor.php';
            loona_editor_post($seite, $aktion, $_POST);
            return;
        }
        loona_weiter($seite, loona_speichern($_POST));
    }
    header('Cache-Control: private, no-store'); header('X-Robots-Tag: noindex, nofollow');
    if (($_GET['bearbeiten'] ?? '') === '1') {
        require_once __DIR__ . '/editor.php';
        loona_editor($seite);
        return;
    }
    loona_rahmen($seite, true);
}

/** Nach dem Speichern zurück zur Seite, mit Meldung */
function loona_weiter(string $seite, string $m): never {
    header('Location: ' . loona_href($seite) . (strpos(loona_href($seite), '?') !== false ? '&' : '?') . 'm=' . $m, true, 303);
    exit;
}

/** ?datei=stil|skript|b-<bild> – nur für die Besitzerin (vorher geprüft), nur feste Namen aus LOONA_HAUPT_DATEIEN und LOONA_BILDER */
function loona_datei_ausliefern(mixed $name): void {
    if (!is_string($name)) loona_404();
    if (isset(LOONA_HAUPT_DATEIEN[$name])) [$datei, $typ] = LOONA_HAUPT_DATEIEN[$name];
    elseif (str_starts_with($name, 'b-') && isset(LOONA_BILDER[substr($name, 2)])) [$datei, $typ] = [substr($name, 2) . '.webp', 'image/webp'];
    else loona_404();
    while (ob_get_level() > 0) ob_end_clean();   // keine Seiten-Filter (Menü, CSRF) auf Dateien
    header_remove('Expires'); header_remove('Pragma');
    header('Content-Type: ' . $typ);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    readfile(LOONA_DATEI_ORDNER . '/' . $datei);
}

function loona_href(string $seite): string {
    if (loona_dm() !== '') return $seite === 'start' ? '/' : '/' . rawurlencode($seite);
    return $seite === 'start' ? 'loona.php' : 'loona.php?seite=' . rawurlencode($seite);
}
function loona_a(string $seite, string $text, string $klasse = ''): string {
    return '<a' . ($klasse !== '' ? ' class="' . $klasse . '"' : '') . ' href="' . e(loona_href($seite)) . '">' . e($text) . '</a>';
}

/** Überschrift der Unterseite (änderbar, nie leer) */
function loona_titel(string $seite): string { return loona_wert("$seite.titel", LOONA_SEITEN[$seite][1]); }

/** Inhalt einer Unterseite ausgeben */
function loona_inhalt(string $seite, bool $ich): void {
    (static function (string $lo_datei, bool $ich): void { require $lo_datei; })(__DIR__ . '/seiten/' . $seite . '.php', $ich);
}

/** $modus: '' = Seite, 'editor' = Formular statt Seite, 'vorschau' = Seite mit ungespeicherten Texten; $oben = fertiges HTML dafür */
function loona_rahmen(string $seite, bool $ich, string $modus = '', string $oben = ''): void {
    $titel = $seite === 'start' ? LOONA_SEITEN[$seite][1] : loona_titel($seite);
    // für <title> und Vorschaubild ohne Auszeichnung
    $rein = static fn(string $t): string => html_entity_decode(strip_tags(loona_zeile($t)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $seitentitel = $seite === 'start' ? 'Sylvie / Loona' : $rein($titel) . ' · Sylvie / Loona';
    $beschreibung = $seite === 'start' ? ($rein(loona_wert('start.untertitel', LOONA_UNTERTITEL)) ?: 'Sylvie / Loona') : $rein($titel) . ' – von Sylvie / Loona. Furry • VRChat • Gaming • Technik';
    $dm = loona_dm();
    $url = $dm !== '' ? loona_domain_url($dm, $seite) : LOONA_URL . ($seite === 'start' ? '' : '?seite=' . $seite);
    $oeffentlich = $ich ? loona_adresse() : '';
    $m = $ich && is_string($_GET['m'] ?? null) ? (LOONA_MELDUNGEN[$_GET['m']] ?? '') : '';
    $v = static fn(string $f) => (int)(@filemtime(APP_ROOT . '/' . $f) ?: 1);
    $frei = loona_oeffentlich();
    ?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="dark">
<meta name="theme-color" content="#06111f">
<title><?php echo e($seitentitel); ?></title>
<meta name="description" content="<?php echo e($beschreibung); ?>">
<?php if ($ich): ?><meta name="robots" content="noindex, nofollow">
<?php else: ?><link rel="canonical" href="<?php echo e($url); ?>">
<?php endif; ?>
<meta property="og:type" content="website">
<meta property="og:locale" content="de_DE">
<meta property="og:site_name" content="Sylvie / Loona">
<meta property="og:title" content="<?php echo e($seitentitel); ?>">
<meta property="og:description" content="<?php echo e($beschreibung); ?>">
<meta property="og:url" content="<?php echo e($url); ?>">
<?php if ($dm !== ''): // eigene Domain: neutrale Pfade, bereinigte Dateien (domain.php) ?>
<link rel="icon" type="image/svg+xml" href="/a/bild.svg">
<link rel="stylesheet" href="/a/grund.css?v=<?php echo $v('assets/css/hig.css'); ?>">
<link rel="stylesheet" href="/a/stil.css?v=<?php echo $v('inc/data/loona/dateien/loona.css'); ?>">
<script src="/a/menue.js?v=<?php echo $v('inc/data/loona/dateien/loona.js'); ?>" defer></script>
<?php else: echo emoji_favicon('loona'); ?>

<link rel="stylesheet" href="assets/css/hig.css?v=<?php echo $v('assets/css/hig.css'); ?>">
<link rel="stylesheet" href="loona.php?datei=stil&amp;v=<?php echo $v('inc/data/loona/dateien/loona.css'); ?>">
<script src="loona.php?datei=skript&amp;v=<?php echo $v('inc/data/loona/dateien/loona.js'); ?>" defer></script>
<?php endif; ?>
<?php $gespeichert = $ich && in_array($_GET['m'] ?? '', ['texte', 'texte_gleich'], true); // Skript räumt dann den Entwurf weg
if ($modus !== ''): // nur Hauptadresse, nur Besitzerin ?>
<link rel="stylesheet" href="loona.php?datei=editorstil&amp;v=<?php echo $v('inc/data/loona/dateien/editor.css'); ?>">
<?php endif; ?>
<?php if ($modus !== '' || $gespeichert): ?>
<script src="loona.php?datei=editor&amp;v=<?php echo $v('inc/data/loona/dateien/editor.js'); ?>" defer></script>
<?php endif; ?>
</head>
<body class="lo lo-<?php echo e($seite); ?>" <?php echo $dm === '' ? ' data-no-sitenav' : ''; ?>>
<a class="lo-skip" href="#inhalt">Zum Inhalt springen</a>
<header class="lo-rand">
    <a class="lo-marke" href="<?php echo e(loona_href('start')); ?>"><?php echo loona_emblem('lo-marke-bild'); ?><span><b>Sylvie</b><small>/ Loona</small></span></a>
    <button type="button" class="lo-knopf-menue" aria-expanded="false" aria-controls="lo-menue"><span class="lo-striche" aria-hidden="true"></span>Menü</button>
    <nav id="lo-menue" class="lo-menue" aria-label="Seiten">
<?php foreach (LOONA_MENUE as $gruppe => $seiten): ?>
        <div class="lo-gruppe"><p><?php echo e($gruppe); ?></p><ul>
<?php foreach ($seiten as $s): ?>
            <li><a href="<?php echo e(loona_href($s)); ?>"<?php echo $s === $seite ? ' aria-current="page"' : ''; ?>><?php echo e(LOONA_SEITEN[$s][0]); ?></a></li>
<?php endforeach; ?>
        </ul></div>
<?php endforeach; ?>
    </nav>
</header>
<div class="lo-buehne">
<?php if ($modus !== ''): echo $modus === 'vorschau' ? $oben : ''; ?>
<?php elseif ($ich): ?>
<aside class="lo-chefin" aria-label="Nur für dich sichtbar">
<?php if ($frei && $oeffentlich !== ''): ?>
    <p><strong>Öffentlich unter <a href="<?php echo e(loona_domain_url($oeffentlich, $seite)); ?>"><?php echo e($oeffentlich); ?></a></strong></p>
<?php elseif ($frei): ?>
    <p><strong>Freigegeben, aber noch ohne eigene Domain:</strong> Außer dir sieht sie niemand.</p>
<?php else: ?>
    <p><strong>Gerade siehst nur du diese Seite.</strong> Alle anderen bekommen „Seite nicht gefunden“.</p>
<?php endif; ?>
    <form method="post" action="<?php echo e(loona_href($seite)); ?>"<?php echo $frei ? '' : ' data-frage="Die Seite jetzt freigeben? Sichtbar ist sie dann nur unter der eigenen Domain."'; ?>>
        <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="sichtbar"><input type="hidden" name="wert" value="<?php echo $frei ? '0' : '1'; ?>">
        <button type="submit" class="lo-btn"><?php echo $frei ? 'Wieder verstecken' : 'Öffentlich schalten'; ?></button>
    </form>
    <a class="lo-btn" href="loona.php?seite=<?php echo e($seite); ?>&amp;bearbeiten=1">Texte bearbeiten</a>
<?php if ($m !== ''): ?><p class="lo-meldung" role="status"<?php echo $gespeichert ? ' data-entwurf-weg="' . e($seite) . '"' : ''; ?>><?php echo e($m); ?></p><?php endif; ?>
</aside>
<?php endif; ?>
<main id="inhalt" tabindex="-1">
<?php if ($modus === 'editor'): echo $oben; else: ?>
<?php if ($seite !== 'start'): ?>
<div class="lo-kopf"><?php echo loona_kralle(); ?><h1><?php echo loona_zeile($titel); ?></h1></div>
<?php endif; ?>
<?php loona_inhalt($seite, $ich && $modus === ''); ?>
<?php if ($seite !== 'start' && $modus === ''): [$vor, $nach] = loona_blaettern($seite); ?>
<nav class="lo-blaettern" aria-label="Weiterlesen">
<?php if ($vor): ?>    <a href="<?php echo e(loona_href($vor)); ?>" rel="prev"><small>Zurück</small><?php echo e(LOONA_SEITEN[$vor][0]); ?></a>
<?php endif; if ($nach): ?>    <a class="lo-nach" href="<?php echo e(loona_href($nach)); ?>" rel="next"><small>Weiter</small><?php echo e(LOONA_SEITEN[$nach][0]); ?></a>
<?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
</main>
<footer class="lo-fuss">
    <?php echo loona_kralle('lo-fuss-kralle'); ?>
    <nav aria-label="Fußzeile"><ul><?php foreach (LOONA_FUSS as $s => $t) echo '<li>' . loona_a($s, $t) . '</li>'; ?></ul></nav>
    <p>© Sylvie / Loona</p>
</footer>
</div>
</body>
</html>
<?php
}
