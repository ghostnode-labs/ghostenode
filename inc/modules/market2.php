<?php
/**
 * 9.3: Marktplatz 2.0 – Plugins, Widgets, Themes, Automationen und OSC-Szenen an einem Ort (market.php).
 *
 *  - Plugins (.nxp) und Themes bleiben in ihren bisherigen Katalogen (inc/modules/market.php, inc/modules/themes_market.php);
 *    deren Schnittstellen (market.php?api=index, ?dl=…, themes.php?api=index|got) bleiben unverändert.
 *  - Neu: Automationen („nexus-automation“ v1) und OSC-Szenen („nexus-scene“ v1) als reine JSON-Pakete in der Site-Datenbank
 *    (Tabelle mkt_packages, SQLite + MySQL). Beim Hochladen streng geprüft: Schema, nur bekannte Schlüssel, Größenlimit,
 *    kein ausführbarer Code, keine 18+-Inhalte. Gespeichert wird die kanonische JSON-Fassung mit SHA-256.
 *  - Gemeinsam für alle Typen: Bewertungen (mkt_ratings, 1–5 Sterne je Konto) und Meldungen (mkt_reports → Prüf-Warteschlange
 *    im Admin-Bereich, Reiter „🧩 Marktplatz“, Recht market.manage).
 *
 * ---------------------------------------------------------------------------------------------------------------------------
 * OSC-Szenen: Format der App (VRC Nexus 9.3, apps/vrc-nexus/backend/oscshare.js) – eine Textzeile
 *     NXSCENE1.<Nutzdaten base64url>.<Ed25519-Signatur base64url>        Datei „.nxscene“
 *   Nutzdaten (JSON): { format: "nexus-osc-scene", v: 1, kind: "scene"|"motion", name (≤ 40), note? (≤ 200), created (ms), adult (bool),
 *                       params: [{ n, t: bool|int|float }] (≤ 128), steps: [[ms, Parameter-Index, Wert]] (≤ 2000, ≤ 300 s, sortiert),
 *                       signer?: { name (≤ 40), key: 32-Byte-Ed25519-Schlüssel, base64 } }
 *   Signatur über "NXSCENE1\n" + Nutzdaten-Bytes. Der Marktplatz nimmt NUR signierte Szenen an, pinnt den Schlüssel beim ersten
 *   Upload an das Konto (mkt_scene_keys) und lehnt 18+-Szenen (adult: true oder 🔞-Parameter) ab. Ausgeliefert wird der Text unverändert.
 *   Prüfregeln 1:1 wie die App (mkt_scene_decode); ausführlich in docs/market-packages.md.
 *
 * Format „nexus-automation“ v1 (Automatik-Regeln der App, backend/automation.js):
 *   { "format": "nexus-automation", "v": 1, "name", "description", "author",
 *     "rules": [ { "name", "trigger", "arg", "script", "cooldown", "window", "only_game" } ] }   // 1–50 Regeln
 *   trigger = bekannter Auslöser der App; script = Makro-Zeilen (macros.js) – nur die Schritte aus MKT_MACRO_KINDS,
 *   „webhook“ ist in geteilten Paketen verboten. Der App-Export {"app":"VRC Nexus","kind":"automation","rules":[…]} wird
 *   beim Hochladen in dieses Format übernommen. Die App importiert Regeln immer ausgeschaltet.
 * ---------------------------------------------------------------------------------------------------------------------------
 */
require_once __DIR__ . '/market.php';
require_once __DIR__ . '/themes_market.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over (Bremse je Minute)

const MKT_SCHEMA = '2';
const MKT_TYPES = [   // Reiter im Marktplatz: Schlüssel => [Icon, Name, Einzahl]
    'plugin' => ['🧩', 'Plugins', 'Plugin'], 'widget' => ['🧱', 'Widgets', 'Widget'], 'theme' => ['🎨', 'Themes', 'Theme'],
    'automation' => ['⚙️', 'Automationen', 'Automation'], 'scene' => ['🎛', 'OSC-Szenen', 'OSC-Szene'],
    'discord-layout' => ['🏗', 'Discord-Layouts', 'Discord-Layout'],   // Server-Aufbau für den GhostNode-Bot (inc/modules/mklayout.php, docs/discord-layout-v1.md)
];
const MKT_PKG_KINDS = ['automation' => 'nexus-automation', 'scene' => 'nexus-osc-scene', 'discord-layout' => 'ghostnode-discord-layout'];
const MKT_MAX_BYTES = 262144;          // 256 KB je Paket
const MKT_SCENE_MAX_PARAMS = 128;
const MKT_SCENE_MAX_STEPS = 2000;
const MKT_SCENE_MAX_MS = 300000;
const MKT_PARAM_RE = '/^[A-Za-z0-9_\-.\/ ]{1,64}$/D';   // D: „$“ ohne Zeilenumbruch am Ende (wie JS)
const MKT_RESERVED = ['__proto__', 'prototype', 'constructor'];
/** Leerraum, den String.prototype.trim() in JavaScript entfernt (PHP-trim() kennt nur ASCII) */
const MKT_JS_WS = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';
/** Steuerzeichen, Richtungs-Umschalter und Null-Breite-Zeichen (wie BAD_TEXT in oscshare.js) */
const MKT_SCENE_BAD_TEXT = '/[\x{0000}-\x{001f}\x{007f}-\x{009f}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u';
const MKT_SCENE_CATS = ['emote' => '😊 Ausdruck & Emote', 'motion' => '🕺 Bewegung & Tanz', 'outfit' => '👕 Outfit & Aussehen', 'fx' => '✨ Effekte', 'tool' => '🛠 Werkzeug', 'other' => '🧩 Sonstiges'];
/** VRChat-eigene Parameter (avatarparams.js BUILTIN) – gehören in keine geteilte Szene */
const MKT_VRC_BUILTIN = ['IsLocal', 'PreviewMode', 'Viseme', 'Voice', 'GestureLeft', 'GestureRight', 'GestureLeftWeight', 'GestureRightWeight', 'AngularY', 'VelocityX', 'VelocityY',
    'VelocityZ', 'VelocityMagnitude', 'Upright', 'Grounded', 'Seated', 'AFK', 'TrackingType', 'VRMode', 'MuteSelf', 'InStation', 'Earmuffs', 'IsOnFriendsList', 'AvatarVersion',
    'ScaleModified', 'ScaleFactor', 'ScaleFactorInverse', 'EyeHeightAsMeters', 'EyeHeightAsPercent', 'IsAnimatorEnabled'];
const MKT_AUTO_MAX_RULES = 50;
const MKT_TRIGGERS = [
    'player_join' => '👋 Spieler kommt', 'player_leave' => '🚪 Spieler geht', 'world_join' => '🌐 Welt betreten', 'avatar_change' => '🎭 Avatar gewechselt',
    'afk_on' => '💤 AFK an', 'afk_off' => '☀️ AFK aus', 'param' => '🎚 Parameter = Wert', 'time' => '🕒 Uhrzeit', 'interval' => '🔁 Alle N Minuten',
    'vrc_start' => '▶️ VRChat gestartet', 'vrc_quit' => '⏹️ VRChat beendet', 'screenshot' => '📸 Screenshot', 'warn_join' => '⚠ Gewarnter Spieler kommt',
    'heart_high' => '💓 Puls über', 'heart_low' => '💙 Puls unter', 'friend_online' => '🟢 Freund kommt online', 'friend_offline' => '⚫ Freund geht offline',
    'sleep_on' => '💤 Schlafmodus an', 'sleep_off' => '⏰ Schlafmodus aus', 'music_change' => '🎵 Neuer Song', 'manual' => '🎛 Stream Deck / Knopf',
];
/** erlaubte Makro-Schritte in geteilten Automationen (macros.js kennt dazu noch „webhook“ – der bleibt lokal) */
const MKT_MACRO_KINDS = ['chatbox' => 'Chatbox', 'param' => 'Parameter setzen', 'toggle' => 'Parameter umschalten', 'wait' => 'Warten', 'input' => 'Eingabe',
    'cam' => 'Kamera', 'status' => 'Status', 'avatar' => 'Avatar wechseln', 'rotator' => 'Chatbox-Rotation', 'typing' => 'Tipp-Anzeige', 'speak' => 'Vorlesen (TTS)',
    'notify' => 'Benachrichtigung', 'preset' => 'Avatar-Preset'];
const MKT_REPORT_REASONS = ['broken' => 'Funktioniert nicht', 'malicious' => 'Schädlich oder irreführend', 'adult' => '18+-Inhalt', 'license' => 'Lizenz / Urheberrecht verletzt', 'spam' => 'Spam / Werbung', 'other' => 'Sonstiges'];
const MKT_REPORT_KINDS = ['plugin', 'widget', 'theme', 'automation', 'scene', 'discord-layout', 'asset'];
const MKT_STATUS = ['pending' => '⏳ wartet auf Prüfung', 'approved' => '✅ freigegeben', 'rejected' => '⛔ abgelehnt', 'hidden' => '🙈 gesperrt (Meldungen)'];
/** 18+ hat im Marktplatz keinen Platz (es gibt hier kein 18+-Tor) – solche Pakete werden abgelehnt */
const MKT_ADULT_RE = '/(\bnsfw\b|18\s*\+|\badult\b|\bporn|\blewd\b|\bhentai\b|\bsex(?:ual|y)?\b|\bnude\b|\blovense\b|\bbuttplug\b|\bintiface\b|oscgoesbrrr|(^|[\s\/])ogb\/|\btoy(?:s|bridge)?\b|🔞)/iu';

require_once __DIR__ . '/mklayout.php';

function mkt_db(): PDO { return site_db(); }

/** Tabellen anlegen / migrieren (Version in settings.mkt_schema; nur additiv) */
function mkt_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = mkt_db();
    if (setting('mkt_schema', '0') === MKT_SCHEMA && in_array('mkt_assets', db_tables($db), true)) return;
    // Migration 1
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_packages (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, slug TEXT NOT NULL, owner INTEGER NOT NULL DEFAULT 0,
        name TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', author TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '[]', category TEXT NOT NULL DEFAULT '',
        signer_fp TEXT NOT NULL DEFAULT '', data TEXT NOT NULL DEFAULT '',
        sha256 TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, rev INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'pending', note TEXT NOT NULL DEFAULT '',
        downloads INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, reviewed INTEGER NOT NULL DEFAULT 0, UNIQUE (kind, slug))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_packages_status ON mkt_packages (status, kind)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_packages_owner ON mkt_packages (owner)');
    // Szenen-Signaturschlüssel je Konto (beim ersten Upload gepinnt)
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_scene_keys (user_id INTEGER NOT NULL, pubkey TEXT NOT NULL, fp TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_scene_keys_pub ON mkt_scene_keys (pubkey)');
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_ratings (kind TEXT NOT NULL, ref TEXT NOT NULL, user_id INTEGER NOT NULL, stars INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (kind, ref, user_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, ref TEXT NOT NULL, user_id INTEGER NOT NULL DEFAULT 0,
        reason TEXT NOT NULL DEFAULT 'other', detail TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0,
        handled_by INTEGER NOT NULL DEFAULT 0, handled_at INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_reports_status ON mkt_reports (status, created)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_reports_ref ON mkt_reports (kind, ref)');
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, owner INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '', category TEXT NOT NULL DEFAULT 'other', licence TEXT NOT NULL DEFAULT 'view-only', licence_text TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '', author TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '[]', preview TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'pending',
        note TEXT NOT NULL DEFAULT '', clicks INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, reviewed INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_assets_status ON mkt_assets (status, licence, category)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mkt_assets_owner ON mkt_assets (owner)');
    // Migration 2 (Verkaufsrecht market.sell, inc/modules/marktverkauf.php): Verkaufs-Angebote + Erkennung des VRChat-Abzeichens – nur additiv
    if (!in_array('for_sale', db_columns($db, 'mkt_assets'), true)) $db->exec('ALTER TABLE mkt_assets ADD COLUMN for_sale INTEGER NOT NULL DEFAULT 0');
    if (!in_array('sell_hidden', db_columns($db, 'mkt_assets'), true)) $db->exec('ALTER TABLE mkt_assets ADD COLUMN sell_hidden INTEGER NOT NULL DEFAULT 0');
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_seller_badge (user_id INTEGER NOT NULL, vrc_id TEXT NOT NULL DEFAULT '', has_badge INTEGER NOT NULL DEFAULT 0, checked INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id))");
    set_setting('mkt_schema', MKT_SCHEMA);
}

// ---------------------------------------------------------------- Einstellungen (Admin → 🧩 Marktplatz)

const MKT_DEFAULTS = ['mkt_pkg_on' => '1', 'mkt_assets_on' => '1', 'mkt_assets_review' => '1', 'mkt_daily_max' => '10', 'mkt_report_hide' => '5'];
function mkt_cfg(): array {
    $c = [];
    foreach (MKT_DEFAULTS as $k => $d) $c[$k] = setting($k, $d);
    return ['pkg_on' => $c['mkt_pkg_on'] === '1', 'assets_on' => $c['mkt_assets_on'] === '1', 'assets_review' => $c['mkt_assets_review'] !== '0',
        'daily_max' => max(1, min(100, (int)$c['mkt_daily_max'])), 'report_hide' => max(0, min(50, (int)$c['mkt_report_hide']))];
}
function mkt_cfg_save(array $in): void {
    set_setting('mkt_pkg_on', !empty($in['pkg_on']) ? '1' : '0');
    set_setting('mkt_assets_on', !empty($in['assets_on']) ? '1' : '0');
    set_setting('mkt_assets_review', !empty($in['assets_review']) ? '1' : '0');
    set_setting('mkt_daily_max', (string)max(1, min(100, (int)($in['daily_max'] ?? 10))));
    set_setting('mkt_report_hide', (string)max(0, min(50, (int)($in['report_hide'] ?? 5))));
}

// ---------------------------------------------------------------- Hilfen

/** Text säubern: keine Steuerzeichen, kein < >, Leerraum zusammenfassen, kürzen */
function mkt_text($v, int $max, bool $multiline = false): string {
    $s = (string)$v;
    $s = $multiline ? str_replace("\r", '', $s) : preg_replace('/\s+/u', ' ', $s);
    $s = preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F<>]/u' : '/[\x00-\x1F\x7F<>]/u', '', (string)$s) ?? '';
    return trim(mb_substr(trim($s), 0, $max));
}
/** 18+-Prüfung über alle Texte eines Pakets/Assets */
function mkt_adult_hit(string ...$texts): bool {
    foreach ($texts as $t) if ($t !== '' && preg_match(MKT_ADULT_RE, $t)) return true;
    return false;
}
/** nichts, was nach Code aussieht (HTML-Skript, JS-Adressen) – auch nicht in Chatbox-Texten */
function mkt_code_hit(string $t): bool {
    return (bool)preg_match('/<\s*\/?\s*(script|iframe|object|embed|svg|style)\b|javascript\s*:|vbscript\s*:|data\s*:\s*text\/html|\bon[a-z]+\s*=\s*["\']/i', $t);
}
/** Kurzname (URL-tauglich) aus einem Namen */
function mkt_slugify(string $name): string {
    $s = strtr(mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    $s = substr($s, 0, 40);
    return strlen($s) >= 3 ? rtrim($s, '-') : 'paket-' . substr(bin2hex(random_bytes(3)), 0, 6);
}
/** Schlüssel eines Objekts gegen eine Liste prüfen (nur bekannte Schlüssel) */
function mkt_only_keys(array $o, array $allowed, string $where): void {
    if (array_is_list($o) && $o) throw new InvalidArgumentException($where . ': Objekt erwartet.');
    foreach (array_keys($o) as $k) if (!in_array((string)$k, $allowed, true))
        throw new InvalidArgumentException($where . ': unbekannter Schlüssel „' . mb_substr((string)$k, 0, 30) . '“ (erlaubt: ' . implode(', ', $allowed) . ').');
}
function mkt_ms(int $ms): string {
    if ($ms < 60000) return str_replace('.', ',', (string)round($ms / 1000, 1)) . ' s';
    $s = intdiv($ms, 1000);
    return intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT) . ' min';
}
function mkt_val_text($v): string { return is_bool($v) ? ($v ? 'an' : 'aus') : str_replace('.', ',', (string)$v); }

// ---------------------------------------------------------------- Prüfung: OSC-Szene „NXSCENE1“ (Format der App, backend/oscshare.js)

/** base64url → Bytes (false bei Fehler) */
function mkt_b64u_dec(string $s) {
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) return false;
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}
/** trim() wie in JavaScript */
function mkt_js_trim(string $s): string { return (string)preg_replace('/^' . MKT_JS_WS . '+|' . MKT_JS_WS . '+$/uD', '', $s); }
function mkt_scene_bad(string $m): void { throw new InvalidArgumentException('Szenen-Datei abgelehnt: ' . $m); }
/** Objekt (stdClass) mit nur erlaubten Schlüsseln → assoziatives Array */
function mkt_scene_obj($o, array $allowed, string $where): array {
    if (!($o instanceof stdClass)) mkt_scene_bad($where . ' ist kein Objekt.');
    $a = get_object_vars($o);
    foreach (array_keys($a) as $k) if (!in_array((string)$k, $allowed, true)) mkt_scene_bad('unbekanntes Feld „' . mb_substr((string)$k, 0, 30) . '“ in ' . $where . '.');
    return $a;
}
/** ganze Zahl wie Number.isInteger (auch 5.0) */
function mkt_scene_int($v): bool { return (is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v)); }
function mkt_scene_text(array $a, string $k, int $max, string $where, bool $required): string {
    if (!array_key_exists($k, $a)) { if ($required) mkt_scene_bad($where . ' fehlt.'); return ''; }
    $v = $a[$k];
    if (!is_string($v)) mkt_scene_bad($where . ' muss Text sein.');
    if (!mb_check_encoding($v, 'UTF-8')) mkt_scene_bad($where . ' enthält unerlaubte Steuerzeichen.');
    $t = mkt_js_trim($v);
    if ($required && $t === '') mkt_scene_bad($where . ' fehlt.');
    if (mb_strlen($t, 'UTF-8') > $max) mkt_scene_bad($where . ' ist zu lang (höchstens ' . $max . ' Zeichen).');
    if (preg_match(MKT_SCENE_BAD_TEXT, $t)) mkt_scene_bad($where . ' enthält unerlaubte Steuerzeichen.');
    return $t;
}
function mkt_scene_value(string $t, $v): bool {
    if ($t === 'bool') return is_bool($v);
    if (!(is_int($v) || is_float($v)) || !is_finite((float)$v)) return false;
    if ($t === 'int') return mkt_scene_int($v) && $v >= 0 && $v <= 255;
    return $v >= -1 && $v <= 1;
}
/** 18+-Parameter (gleiche Regel wie haptics.js isNsfw) */
function mkt_scene_nsfw(string $n): bool { return (bool)preg_match('/^(OGB|VFH|pcs|SPS|TPS|TPS_Internal|DPS|Nsfw)\//i', $n) || (bool)preg_match('/^NX\/(Lust|Toy|Consent)$/', $n); }
/** Fingerabdruck wie in der App (SHA-256 des 32-Byte-Schlüssels, 16 Hex-Zeichen in 4er-Gruppen) */
function mkt_scene_fp(string $keyB64): string { return implode('-', str_split(substr(strtoupper(hash('sha256', (string)base64_decode($keyB64, true))), 0, 16), 4)); }

/**
 * Szenen-Text streng prüfen (genau wie decode()/validate() in oscshare.js) → ['data', 'text', 'signed', 'fp'].
 * 18+-Szenen (adult: true) lehnt der Marktplatz ab – der 18+-Marktplatz kommt später getrennt.
 */
function mkt_scene_decode(string $input): array {
    $s = mb_check_encoding($input, 'UTF-8') ? mkt_js_trim($input) : trim($input);
    if ($s === '') mkt_scene_bad('leer.');
    if (strlen($s) > MKT_MAX_BYTES) mkt_scene_bad('zu groß (höchstens 256 KB).');
    if (!preg_match('/^NXSCENE1\.([A-Za-z0-9_-]{4,})\.([A-Za-z0-9_-]*)$/D', $s, $m)) mkt_scene_bad('das ist kein VRC-Nexus-Szenen-Text (beginnt mit „NXSCENE1.“).');
    $body = mkt_b64u_dec($m[1]);
    if ($body === false) mkt_scene_bad('beschädigt (base64url).');
    try { $raw = json_decode($body, false, 16, JSON_THROW_ON_ERROR); } catch (JsonException $e) { mkt_scene_bad('beschädigt (kein gültiges JSON).'); }
    $p = mkt_scene_obj($raw, ['format', 'v', 'kind', 'name', 'note', 'created', 'adult', 'params', 'steps', 'signer'], 'der Datei');
    if (($p['format'] ?? null) !== 'nexus-osc-scene') mkt_scene_bad('kein VRC-Nexus-Szenenformat.');
    $v = $p['v'] ?? null;
    if (!mkt_scene_int($v) || $v < 1) mkt_scene_bad('ungültige Formatversion.');
    if ($v > 1) mkt_scene_bad('die Datei stammt aus einer neueren VRC-Nexus-Version (Format ' . (int)$v . ').');
    $kind = $p['kind'] ?? null;
    if ($kind !== 'scene' && $kind !== 'motion') mkt_scene_bad('unbekannte Art.');
    $name = mkt_scene_text($p, 'name', 40, 'Der Name', true);
    $note = mkt_scene_text($p, 'note', 200, 'Die Notiz', false);
    $created = $p['created'] ?? null;
    if (!mkt_scene_int($created) || $created < 1.5e12 || $created > 4e12) mkt_scene_bad('ungültiges Datum.');
    if (!is_bool($p['adult'] ?? null)) mkt_scene_bad('18+-Kennzeichnung fehlt.');
    if ($p['adult'] === true) throw new InvalidArgumentException('18+-Szenen sind im Marktplatz nicht erlaubt.');
    $params = $p['params'] ?? null;
    if (!is_array($params) || !$params) mkt_scene_bad('keine Parameter.');
    if (count($params) > MKT_SCENE_MAX_PARAMS) mkt_scene_bad('zu viele Parameter (höchstens ' . MKT_SCENE_MAX_PARAMS . ').');
    $outP = []; $seen = [];
    foreach (array_values($params) as $i => $x) {
        $x = mkt_scene_obj($x, ['n', 't'], 'Parameter ' . ($i + 1));
        $n = $x['n'] ?? null;
        if (!is_string($n) || !preg_match(MKT_PARAM_RE, $n) || in_array($n, MKT_RESERVED, true) || array_intersect(explode('/', $n), MKT_RESERVED)) mkt_scene_bad('Parameter ' . ($i + 1) . ': ungültiger Name.');
        if (in_array($n, MKT_VRC_BUILTIN, true)) mkt_scene_bad('„' . $n . '“ ist ein VRChat-eigener Parameter.');
        if (!in_array($x['t'] ?? null, ['bool', 'int', 'float'], true)) mkt_scene_bad('Parameter „' . $n . '“: unbekannter Typ.');
        if (isset($seen[$n])) mkt_scene_bad('Parameter „' . $n . '“ kommt doppelt vor.');
        if (mkt_scene_nsfw($n)) throw new InvalidArgumentException('18+-Parameter sind im Marktplatz nicht erlaubt („' . $n . '“).');
        $seen[$n] = true;
        $outP[] = ['n' => $n, 't' => $x['t']];
    }
    $steps = $p['steps'] ?? null;
    if (!is_array($steps) || !$steps) mkt_scene_bad('keine Schritte.');
    if (count($steps) > MKT_SCENE_MAX_STEPS) mkt_scene_bad('zu viele Schritte (höchstens ' . MKT_SCENE_MAX_STEPS . ').');
    $last = 0; $used = []; $outS = [];
    foreach (array_values($steps) as $i => $st) {
        $w = 'Schritt ' . ($i + 1);
        if (!is_array($st) || count($st) !== 3 || !array_is_list($st)) mkt_scene_bad($w . ' hat das falsche Format.');
        [$at, $pi, $val] = $st;
        if (!mkt_scene_int($at) || $at < 0 || $at > MKT_SCENE_MAX_MS) mkt_scene_bad($w . ': Zeit außerhalb von 0 bis ' . (MKT_SCENE_MAX_MS / 1000) . ' s.');
        if ($at < $last) mkt_scene_bad($w . ': Schritte sind nicht nach Zeit sortiert.');
        if (!mkt_scene_int($pi) || $pi < 0 || $pi >= count($outP)) mkt_scene_bad($w . ': unbekannter Parameter.');
        $pi = (int)$pi;
        if (!mkt_scene_value($outP[$pi]['t'], $val)) mkt_scene_bad($w . ': Wert passt nicht zu „' . $outP[$pi]['n'] . '“ (' . $outP[$pi]['t'] . ').');
        if ($kind === 'scene' && $at != 0) mkt_scene_bad('eine Szene setzt alle Werte auf einmal (Zeit 0).');
        if ($kind === 'scene' && isset($used[$pi])) mkt_scene_bad('Szene setzt „' . $outP[$pi]['n'] . '“ doppelt.');
        $last = $at; $used[$pi] = true;
        $outS[] = [(int)$at, $pi, $val];
    }
    if (count($used) !== count($outP)) mkt_scene_bad('nicht benutzte Parameter angegeben.');
    $signer = null;
    if (array_key_exists('signer', $p)) {
        $sg = mkt_scene_obj($p['signer'], ['name', 'key'], 'der Signatur-Angabe');
        $sname = mkt_scene_text($sg, 'name', 40, 'Der Name der Signatur', true);
        $key = $sg['key'] ?? null;
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9+\/]{43}=$/D', $key) || strlen((string)base64_decode($key, true)) !== 32) mkt_scene_bad('ungültiger Signaturschlüssel.');
        $signer = ['name' => $sname, 'key' => $key];
    }
    $signed = false;
    if ($m[2] !== '') {
        if (!$signer) mkt_scene_bad('Signatur ohne Absender.');
        $sig = mkt_b64u_dec($m[2]);
        $ok = false;
        try { $ok = is_string($sig) && strlen($sig) === 64 && sodium_crypto_sign_verify_detached($sig, "NXSCENE1\n" . $body, (string)base64_decode($signer['key'], true)); } catch (Throwable $e) { $ok = false; }
        if (!$ok) mkt_scene_bad('die Signatur stimmt nicht – die Datei wurde nach dem Signieren verändert.');
        $signed = true;
    } elseif ($signer) mkt_scene_bad('Absender angegeben, aber keine Signatur.');
    $data = ['format' => 'nexus-osc-scene', 'v' => 1, 'kind' => $kind, 'name' => $name, 'note' => $note, 'created' => (int)$created, 'adult' => false, 'params' => $outP, 'steps' => $outS, 'signer' => $signer];
    if (mkt_adult_hit($name, $note, $signer['name'] ?? '')) throw new InvalidArgumentException('18+-Inhalte sind im Marktplatz nicht erlaubt.');
    return ['data' => $data, 'text' => $s, 'signed' => $signed, 'fp' => $signer ? mkt_scene_fp($signer['key']) : ''];
}

// ---------------------------------------------------------------- Prüfung: nexus-automation v1

/** Makro-Skript prüfen wie macros.js parse() – nur erlaubte Schritte, höchstens 200 */
function mkt_macro_check(string $script, string $where): array {
    $steps = [];
    foreach (explode("\n", str_replace("\r", '', $script)) as $raw) {
        $line = trim($raw);
        if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '//')) continue;
        if (!preg_match('/^(\w+)\s*(.*)$/u', $line, $m)) throw new InvalidArgumentException($where . ': unlesbare Zeile „' . mb_substr($line, 0, 40) . '“.');
        $t = strtolower($m[1]); $rest = trim($m[2]);
        if ($t === 'webhook') throw new InvalidArgumentException($where . ': „webhook“ ist in geteilten Automationen nicht erlaubt (Daten könnten an fremde Server gehen).');
        if (!isset(MKT_MACRO_KINDS[$t])) throw new InvalidArgumentException($where . ': unbekannter Schritt „' . mb_substr($t, 0, 20) . '“ – erlaubt: ' . implode(', ', array_keys(MKT_MACRO_KINDS)) . '.');
        if (mkt_code_hit($rest)) throw new InvalidArgumentException($where . ': Code (HTML/JavaScript) ist nicht erlaubt.');
        if ($t === 'param' && !preg_match('/^([^=\s]+)\s*=?\s*(.+)$/u', $rest)) throw new InvalidArgumentException($where . ': „param“ braucht „Name = Wert“.');
        if ($t === 'avatar' && !preg_match('/^avtr_[0-9a-f-]{36}$/i', $rest)) throw new InvalidArgumentException($where . ': „avatar“ braucht eine Avatar-ID (avtr_…).');
        if ($t === 'wait' && !is_numeric(str_replace(',', '.', $rest === '' ? '1' : $rest))) throw new InvalidArgumentException($where . ': „wait“ braucht Sekunden.');
        $steps[] = [$t, mb_substr($rest, 0, 200)];
        if (count($steps) > 200) throw new InvalidArgumentException($where . ': höchstens 200 Schritte.');
    }
    if (!$steps) throw new InvalidArgumentException($where . ': die Aktion ist leer.');
    return $steps;
}
function mkt_validate_automation(array $j, array $meta = []): array {
    if (isset($j['kind']) && ($j['kind'] ?? '') === 'automation' && !isset($j['format'])) {   // App-Export (VRC Nexus 6.3+) übernehmen
        mkt_only_keys($j, ['app', 'kind', 'version', 'rules'], 'Automation');
        $j = ['format' => 'nexus-automation', 'v' => 1, 'name' => (string)($meta['name'] ?? ''), 'description' => (string)($meta['description'] ?? ''), 'author' => (string)($meta['author'] ?? ''), 'rules' => $j['rules'] ?? null];
    }
    mkt_only_keys($j, ['format', 'v', 'name', 'description', 'author', 'rules'], 'Automation');
    if (($j['format'] ?? '') !== 'nexus-automation' || ($j['v'] ?? null) !== 1) throw new InvalidArgumentException('Automation: "format" muss "nexus-automation" und "v" muss 1 sein.');
    foreach (['name', 'description', 'author'] as $k) if (isset($j[$k]) && !is_string($j[$k])) throw new InvalidArgumentException('Automation: "' . $k . '" muss Text sein.');
    $name = mkt_text($j['name'] ?? '', 60);
    if (mb_strlen($name) < 2) throw new InvalidArgumentException('Automation: "name" (2–60 Zeichen) fehlt.');
    $rules = $j['rules'] ?? null;
    if (!is_array($rules) || !array_is_list($rules) || !$rules) throw new InvalidArgumentException('Automation: "rules" muss eine Liste mit mindestens einer Regel sein.');
    if (count($rules) > MKT_AUTO_MAX_RULES) throw new InvalidArgumentException('Automation: höchstens ' . MKT_AUTO_MAX_RULES . ' Regeln.');
    $out = []; $texts = [];
    foreach ($rules as $i => $r) {
        $w = 'Regel ' . ($i + 1);
        if (!is_array($r)) throw new InvalidArgumentException($w . ': Objekt erwartet.');
        mkt_only_keys($r, ['name', 'trigger', 'arg', 'script', 'cooldown', 'window', 'only_game', 'on'], $w);
        $tr = $r['trigger'] ?? null;
        if (!is_string($tr) || !isset(MKT_TRIGGERS[$tr])) throw new InvalidArgumentException($w . ': unbekannter Auslöser.');
        foreach (['name', 'arg', 'script', 'window'] as $k) if (isset($r[$k]) && !is_string($r[$k])) throw new InvalidArgumentException($w . ': "' . $k . '" muss Text sein.');
        if (isset($r['cooldown']) && !is_int($r['cooldown'])) throw new InvalidArgumentException($w . ': "cooldown" muss eine ganze Zahl (Sekunden) sein.');
        if (isset($r['only_game']) && !is_bool($r['only_game'])) throw new InvalidArgumentException($w . ': "only_game" muss true oder false sein.');
        $arg = mkt_text($r['arg'] ?? '', 80);
        if ($tr === 'time' && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $arg)) throw new InvalidArgumentException($w . ': Uhrzeit als HH:MM angeben.');
        if ($tr === 'interval' && !(ctype_digit($arg) && (int)$arg >= 1)) throw new InvalidArgumentException($w . ': mindestens 1 Minute.');
        if ($tr === 'param' && !preg_match('/^[\w\/\-. ]{1,64}=.+$/u', $arg)) throw new InvalidArgumentException($w . ': Parameter als Name=Wert angeben.');
        if (in_array($tr, ['heart_high', 'heart_low'], true) && !(ctype_digit($arg) && (int)$arg >= 30 && (int)$arg <= 230)) throw new InvalidArgumentException($w . ': Puls zwischen 30 und 230 BPM angeben.');
        $script = (string)($r['script'] ?? '');
        if (strlen($script) > 4000) throw new InvalidArgumentException($w . ': Aktion zu lang (max. 4000 Zeichen).');
        $script = str_replace("\r", '', preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $script) ?? '');
        mkt_macro_check($script, $w);
        $win = preg_replace('/\s/', '', (string)($r['window'] ?? ''));
        if ($win !== '' && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d-([01]?\d|2[0-3]):[0-5]\d$/', $win)) throw new InvalidArgumentException($w . ': Zeitfenster als HH:MM-HH:MM angeben.');
        $rn = mkt_text($r['name'] ?? '', 50) ?: MKT_TRIGGERS[$tr];
        $out[] = ['name' => $rn, 'trigger' => $tr, 'arg' => $arg, 'script' => $script, 'cooldown' => max(0, min(86400, (int)($r['cooldown'] ?? 0))), 'window' => $win, 'only_game' => !empty($r['only_game'])];
        array_push($texts, $rn, $arg, $script);
    }
    $res = ['format' => 'nexus-automation', 'v' => 1, 'name' => $name, 'description' => mkt_text($j['description'] ?? '', 500, true), 'author' => mkt_text($j['author'] ?? '', 60), 'rules' => $out];
    if (mkt_adult_hit($res['name'], $res['description'], $res['author'], ...$texts)) throw new InvalidArgumentException('18+-Inhalte sind im Marktplatz nicht erlaubt.');
    return $res;
}

/** Rohtext → geprüftes Paket ['data', 'json', 'sha256', 'size'] */
function mkt_validate_package(string $kind, string $raw, array $meta = []): array {
    if (!isset(MKT_PKG_KINDS[$kind])) throw new InvalidArgumentException('Unbekannter Pakettyp.');
    if (strlen($raw) > MKT_MAX_BYTES) throw new InvalidArgumentException('Paket zu groß (max. 256 KB).');
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? '';
    if (trim($raw) === '') throw new InvalidArgumentException('Paket ist leer.');
    if ($kind === 'scene') {   // Text der App, unverändert gespeichert und ausgeliefert
        $sc = mkt_scene_decode($raw);
        return ['data' => $sc['data'], 'json' => $sc['text'], 'sha256' => hash('sha256', $sc['text']), 'size' => strlen($sc['text']), 'signed' => $sc['signed'], 'fp' => $sc['fp']];
    }
    if ($kind === MKL_KIND) return mkl_validate_raw($raw);   // Discord-Layout: eigene Prüfung (inc/modules/mklayout.php)
    try { $j = json_decode($raw, true, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); } catch (JsonException $e) { throw new InvalidArgumentException('Kein gültiges JSON (' . $e->getMessage() . ').'); }
    if (!is_array($j) || array_is_list($j)) throw new InvalidArgumentException('JSON-Objekt erwartet.');
    $data = mkt_validate_automation($j, $meta);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if (strlen($json) > MKT_MAX_BYTES) throw new InvalidArgumentException('Paket zu groß (max. 256 KB).');
    return ['data' => $data, 'json' => $json, 'sha256' => hash('sha256', $json), 'size' => strlen($json), 'signed' => false, 'fp' => ''];
}
/** gespeichertes Paket → geprüfte Daten (Szenen: Text neu lesen; Signatur wurde beim Hochladen geprüft) */
function mkt_pkg_data(array $p): array {
    if ($p['kind'] === 'scene') { try { return mkt_scene_decode((string)$p['data'])['data']; } catch (Throwable $e) { return []; } }
    return json_decode((string)$p['data'], true) ?: [];
}

/** Lesbare Vorschau: was macht das Paket? (Liste kurzer Zeilen, unescaped – beim Ausgeben e() verwenden) */
function mkt_describe(string $kind, array $d, int $max = 40): array {
    $l = [];
    if ($kind === MKL_KIND) return mkl_describe($d, $max);
    if ($kind === 'scene') {
        if (!$d) return ['Szene konnte nicht gelesen werden.'];
        $end = $d['steps'] ? (int)end($d['steps'])[0] : 0;
        $motion = $d['kind'] === 'motion';
        $l[] = ($motion ? '🕺 Bewegung: ' : '🎛 Szene: ') . count($d['params']) . ' Avatar-Parameter, ' . count($d['steps']) . ' Schritte' . ($motion ? ', Dauer ' . mkt_ms($end) : ' (alle Werte auf einmal)') . '.';
        $l[] = 'Parameter: ' . implode(', ', array_map(fn($p) => $p['n'] . ' (' . $p['t'] . ')', array_slice($d['params'], 0, 10))) . (count($d['params']) > 10 ? ' …' : '');
        foreach (array_slice($d['steps'], 0, max(1, $max - 4)) as $st) $l[] = mkt_ms((int)$st[0]) . ' → ' . ($d['params'][$st[1]]['n'] ?? '?') . ' = ' . mkt_val_text($st[2]);
        if (count($d['steps']) > $max - 4) $l[] = '… und ' . (count($d['steps']) - ($max - 4)) . ' weitere Schritte.';
        $l[] = $d['signer'] ? 'Signiert von „' . $d['signer']['name'] . '“ · Fingerabdruck ' . mkt_scene_fp($d['signer']['key']) : 'Nicht signiert.';
        $l[] = 'Sendet nur OSC-Avatar-Parameter an VRChat – keine Chatbox, kein Netz, keine Dateien. Die App zeigt vor dem Anwenden, was zu deinem Avatar passt.';
        return $l;
    }
    $l[] = count($d['rules']) . ' Regel(n). Die App importiert sie ausgeschaltet – du prüfst und schaltest sie selbst ein.';
    foreach ($d['rules'] as $r) {
        if (count($l) >= $max) { $l[] = '…'; break; }
        $when = (MKT_TRIGGERS[$r['trigger']] ?? $r['trigger']) . ($r['arg'] !== '' ? ' (' . $r['arg'] . ')' : '');
        $what = array_map(function ($s) { [$t, $a] = $s; return (MKT_MACRO_KINDS[$t] ?? $t) . ($a !== '' ? ': „' . mb_substr($a, 0, 60) . '“' : ''); }, mkt_macro_check($r['script'], 'Regel'));
        $l[] = '„' . $r['name'] . '“ – Wenn ' . $when . ' → ' . implode(' · ', array_slice($what, 0, 6)) . (count($what) > 6 ? ' · …' : '')
            . ($r['cooldown'] ? ' (Pause ' . $r['cooldown'] . ' s)' : '') . ($r['window'] !== '' ? ' (nur ' . $r['window'] . ')' : '') . ($r['only_game'] ? ' (nur wenn VRChat läuft)' : '');
    }
    return $l;
}

/**
 * Kleine Zeitleiste einer OSC-Szene (HTML, alles escaped): je Parameter eine Zeile mit Markierungen zur Zeit des Schritts.
 * Szenen (alles bei 0 ms) zeigen stattdessen die gesetzten Werte. Höchstens 8 Parameter, je Zeile höchstens 60 Markierungen.
 */
function mkt_scene_timeline_html(array $d): string {
    if (!$d || !$d['params']) return '';
    $dur = $d['steps'] ? max(1, (int)end($d['steps'])[0]) : 1;
    $motion = $d['kind'] === 'motion' && $dur > 1;
    $h = '<div class="mk-tl" role="img" aria-label="' . e(($motion ? 'Zeitleiste, Dauer ' . mkt_ms($dur) : 'Gesetzte Werte') . ': ' . count($d['params']) . ' Parameter, ' . count($d['steps']) . ' Schritte') . '">';
    foreach (array_slice($d['params'], 0, 8, true) as $i => $p) {
        $marks = array_values(array_filter($d['steps'], fn($st) => $st[1] === $i));
        $h .= '<div class="mk-tl-row"><span class="mk-tl-n" title="' . e($p['n'] . ' (' . $p['t'] . ')') . '">' . e($p['n']) . '</span>';
        if ($motion) {
            $h .= '<span class="mk-tl-bar" aria-hidden="true">';
            foreach (array_slice($marks, 0, 60) as $st) $h .= '<i style="left:' . round($st[0] / $dur * 100, 2) . '%"></i>';
            $h .= '</span>';
        } else $h .= '<span class="mk-tl-v">= ' . e(mkt_val_text($marks[0][2] ?? '')) . '</span>';
        $h .= '</div>';
    }
    if (count($d['params']) > 8) $h .= '<div class="mk-tl-more">… und ' . (count($d['params']) - 8) . ' weitere Parameter</div>';
    if ($motion) $h .= '<div class="mk-tl-axis" aria-hidden="true"><span>0 s</span><span>' . e(mkt_ms($dur)) . '</span></div>';
    return $h . '</div>';
}

// ---------------------------------------------------------------- Pakete (Automationen, Szenen)

function mkt_pkg_row(array $r): array {
    $r['id'] = (int)$r['id']; $r['owner'] = (int)$r['owner']; $r['size'] = (int)$r['size']; $r['rev'] = (int)$r['rev']; $r['downloads'] = (int)$r['downloads'];
    $r['created'] = (int)$r['created']; $r['updated'] = (int)$r['updated'];
    $r['tags'] = json_decode((string)$r['tags'], true) ?: [];
    return $r;
}
function mkt_pkg(string $kind, string $slug): ?array {
    mkt_schema();
    $st = mkt_db()->prepare('SELECT * FROM mkt_packages WHERE kind = ? AND slug = ?');
    $st->execute([$kind, $slug]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? mkt_pkg_row($r) : null;
}
function mkt_pkg_by_id(int $id): ?array {
    mkt_schema();
    $st = mkt_db()->prepare('SELECT * FROM mkt_packages WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? mkt_pkg_row($r) : null;
}
/** Pakete auflisten; $status '' = alle */
function mkt_pkgs(string $status = 'approved', string $kind = '', int $owner = 0): array {
    mkt_schema();
    $w = []; $a = [];
    if ($status !== '') { $w[] = 'status = ?'; $a[] = $status; }
    if ($kind !== '') { $w[] = 'kind = ?'; $a[] = $kind; }
    if ($owner > 0) { $w[] = 'owner = ?'; $a[] = $owner; }
    $st = mkt_db()->prepare('SELECT * FROM mkt_packages' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY updated DESC, id DESC');
    $st->execute($a);
    return array_map('mkt_pkg_row', $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Einsendungen der letzten 24 h (Pakete + Assets) – Bremse gegen Spam */
function mkt_recent_count(int $uid): int {
    mkt_schema();
    $t = time() - 86400; $n = 0;
    foreach (['mkt_packages', 'mkt_assets'] as $tb) { $st = mkt_db()->prepare('SELECT COUNT(*) FROM ' . $tb . ' WHERE owner = ? AND updated > ?'); $st->execute([$uid, $t]); $n += (int)$st->fetchColumn(); }
    return $n;
}

/**
 * Paket einreichen oder eigenes aktualisieren ($update = Kurzname eines eigenen Pakets).
 * Prüfer (market.manage) veröffentlichen sofort, alle anderen warten auf Prüfung.
 */
function mkt_pkg_submit(array $user, string $kind, string $raw, array $meta = [], string $update = ''): array {
    mkt_schema();
    if (!mkt_cfg()['pkg_on']) throw new InvalidArgumentException('Automationen und Szenen sind im Marktplatz gerade ausgeschaltet.');
    $uid = (int)$user['id'];
    $manage = in_array('market.manage', (array)($user['permissions'] ?? []), true);
    if (nw_rate_over('mkt-submit|' . $uid, 6)) throw new InvalidArgumentException('Zu viele Einsendungen in kurzer Zeit – bitte kurz warten.');
    if (!$manage && mkt_recent_count($uid) >= mkt_cfg()['daily_max']) throw new InvalidArgumentException('Tageslimit erreicht – bitte morgen weiter einreichen.');
    $p = mkt_validate_package($kind, $raw, $meta);
    $d = $p['data'];
    $tags = mk_tags($meta['tags'] ?? '');
    if ($kind === MKL_KIND && !empty($d['adult']) && !mkl_viewer_adult($user)) throw new InvalidArgumentException('18+-Layouts kann nur einreichen, wer selbst Verified 18+ ist (und der 18+-Bereich nicht abgeschaltet ist).');
    if (mkt_adult_hit(implode(' ', $tags)) && !($kind === MKL_KIND && !empty($d['adult']))) throw new InvalidArgumentException('18+-Inhalte sind im Marktplatz nicht erlaubt.');
    $db = mkt_db();
    $category = '';
    if ($kind === 'scene') {
        if (!$p['signed']) throw new InvalidArgumentException('Nur signierte Szenen: in VRC Nexus beim Teilen „Signieren“ eingeschaltet lassen.');
        // Schlüssel beim ersten Upload an das Konto binden – später nur noch derselbe Schlüssel
        $st = $db->prepare('SELECT pubkey FROM mkt_scene_keys WHERE user_id = ?');
        $st->execute([$uid]);
        $pinned = $st->fetchColumn();
        if ($pinned === false) {   // ein Schlüssel gehört zu genau einem Konto – fremde signierte Szenen lassen sich nicht unter eigenem Konto einstellen
            $st = $db->prepare('SELECT user_id FROM mkt_scene_keys WHERE pubkey = ? AND user_id <> ?');
            $st->execute([$d['signer']['key'], $uid]);
            if ($st->fetchColumn() !== false) throw new InvalidArgumentException('Dieser Signaturschlüssel (' . $p['fp'] . ') ist schon mit einem anderen Konto verknüpft – nur eigene Szenen einreichen.');
        }
        if ($pinned === false) $db->prepare('INSERT INTO mkt_scene_keys (user_id, pubkey, fp, name, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $d['signer']['key'], $p['fp'], $d['signer']['name'], time()]);
        elseif ((string)$pinned !== $d['signer']['key']) throw new InvalidArgumentException('Diese Szene ist mit einem anderen Schlüssel signiert als deine bisherigen Szenen (' . $p['fp'] . '). Ein Admin kann den gespeicherten Schlüssel zurücksetzen.');
        $category = isset(MKT_SCENE_CATS[$meta['category'] ?? '']) ? (string)$meta['category'] : 'other';
        $d['description'] = $d['note'];
        $d['author'] = $d['signer']['name'];
        if ($update === '') {   // gleicher Name vom selben Konto = neue Fassung
            $st = $db->prepare("SELECT slug FROM mkt_packages WHERE kind = 'scene' AND owner = ? AND name = ?");
            $st->execute([$uid, $d['name']]);
            $update = (string)($st->fetchColumn() ?: '');
        }
    }
    $status = $manage ? 'approved' : 'pending';
    $now = time();
    $tj = json_encode($tags, JSON_UNESCAPED_UNICODE);
    if ($update !== '') {
        $old = mkt_pkg($kind, $update);
        if (!$old) throw new InvalidArgumentException('Paket zum Aktualisieren nicht gefunden.');
        if ($old['owner'] !== $uid && !$manage) throw new InvalidArgumentException('Dieses Paket gehört jemand anderem.');
        $db->prepare('UPDATE mkt_packages SET name = ?, description = ?, author = ?, tags = ?, category = ?, signer_fp = ?, data = ?, sha256 = ?, size = ?, rev = rev + 1, status = ?, note = ?, updated = ?, reviewed = 0 WHERE id = ?')
            ->execute([$d['name'], $d['description'], $d['author'], $tj, $category, $p['fp'], $p['json'], $p['sha256'], $p['size'], $status, '', $now, $old['id']]);
        $slug = $old['slug'];
    } else {
        $base = mkt_slugify($d['name']); $slug = $base; $i = 2;
        while (mkt_pkg($kind, $slug)) { $slug = substr($base, 0, 36) . '-' . $i++; if ($i > 99) { $slug = substr($base, 0, 33) . '-' . bin2hex(random_bytes(3)); break; } }
        $db->prepare('INSERT INTO mkt_packages (kind, slug, owner, name, description, author, tags, category, signer_fp, data, sha256, size, rev, status, note, downloads, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, \'\', 0, ?, ?)')
            ->execute([$kind, $slug, $uid, $d['name'], $d['description'], $d['author'], $tj, $category, $p['fp'], $p['json'], $p['sha256'], $p['size'], $status, $now, $now]);
    }
    audit('Marktplatz: ' . MKT_TYPES[$kind][2] . ' eingereicht', $slug . ' (' . substr($p['sha256'], 0, 12) . ')', 'info', $user);
    return ['slug' => $slug, 'status' => $status, 'name' => $d['name'], 'sha256' => $p['sha256']];
}
/** Szene aus der App (client.php?a=scene_submit): Text + Kategorie + Tags */
function mkt_scene_submit(array $user, string $text, string $category, $tags): array {
    return mkt_pkg_submit($user, 'scene', $text, ['category' => $category, 'tags' => is_array($tags) ? array_slice(array_map(fn($t) => is_string($t) ? $t : '', array_values($tags)), 0, 8) : (is_string($tags) ? $tags : '')]);
}
/** gespeicherten Szenen-Schlüssel eines Kontos löschen (Admin; z. B. nach Geräteverlust) */
function mkt_scene_key_reset(int $uid, array $by): bool {
    if (!in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    mkt_schema();
    $st = mkt_db()->prepare('DELETE FROM mkt_scene_keys WHERE user_id = ?');
    $st->execute([$uid]);
    audit('Marktplatz: Szenen-Schlüssel zurückgesetzt', 'Konto #' . $uid, 'warn', $by);
    return $st->rowCount() > 0;
}
function mkt_scene_keys(): array { mkt_schema(); return mkt_db()->query('SELECT k.*, u.username FROM mkt_scene_keys k LEFT JOIN users u ON u.id = k.user_id ORDER BY k.created DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC); }
/** Öffentlicher, signierter Szenen-Katalog für die App (market.php?api=scenes) – Download: market.php?scene=<id> (Text unverändert) */
function mkt_scene_index(): array {
    $out = [];
    $ratings = mkt_ratings_all();
    foreach (mkt_pkgs('approved', 'scene') as $p) {
        $d = mkt_pkg_data($p);
        if (!$d) continue;
        $r = $ratings['scene'][$p['slug']] ?? [0, 0];
        $out[] = ['id' => $p['slug'], 'name' => $p['name'], 'note' => $p['description'], 'kind' => $d['kind'], 'category' => $p['category'] ?: 'other', 'tags' => $p['tags'],
            'sender' => ['name' => $d['signer']['name'] ?? '', 'key' => $d['signer']['key'] ?? '', 'fp' => $p['signer_fp']],
            'params' => count($d['params']), 'steps' => count($d['steps']), 'dur' => $d['steps'] ? (int)end($d['steps'])[0] : 0,
            'size' => $p['size'], 'sha256' => $p['sha256'], 'rev' => $p['rev'], 'updated' => $p['updated'], 'downloads' => $p['downloads'], 'rating' => $r[0], 'votes' => $r[1],
            'url' => mk_base_url() . '/market.php?scene=' . rawurlencode($p['slug'])];
    }
    $index = json_encode(['format' => 1, 'kind' => 'scenes', 'generated' => time(), 'scenes' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $kp = mk_keypair();
    return ['index' => $index, 'sig' => base64_encode(sodium_crypto_sign_detached($index, sodium_crypto_sign_secretkey($kp))), 'key' => base64_encode(sodium_crypto_sign_publickey($kp))];
}
function mkt_pkg_review(int $id, string $decision, string $note, array $by): void {
    if (!in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    if (!isset(MKT_STATUS[$decision])) throw new InvalidArgumentException('Ungültige Entscheidung.');
    $p = mkt_pkg_by_id($id);
    if (!$p || mkl_hidden_from($p, $by)) throw new InvalidArgumentException($p ? 'Dieses Layout ist altersbeschränkt – nur Prüfer mit Verified 18+ dürfen es prüfen.' : 'Paket nicht gefunden.');
    mkt_db()->prepare('UPDATE mkt_packages SET status = ?, note = ?, reviewed = ? WHERE id = ?')->execute([$decision, mkt_text($note, 300), time(), $id]);
    audit('Marktplatz: Paket geprüft', $p['kind'] . '/' . $p['slug'] . ' → ' . $decision, 'info', $by);
}
function mkt_pkg_delete(int $id, array $by): void {
    $p = mkt_pkg_by_id($id);
    if (!$p) throw new InvalidArgumentException('Paket nicht gefunden.');
    if ($p['owner'] !== (int)$by['id'] && (!in_array('market.manage', (array)($by['permissions'] ?? []), true) || mkl_hidden_from($p, $by))) throw new InvalidArgumentException('Keine Berechtigung.');
    $db = mkt_db();
    $db->prepare('DELETE FROM mkt_packages WHERE id = ?')->execute([$id]);
    $db->prepare('DELETE FROM mkt_ratings WHERE kind = ? AND ref = ?')->execute([$p['kind'], $p['slug']]);
    audit('Marktplatz: Paket gelöscht', $p['kind'] . '/' . $p['slug'], 'info', $by);
}
/** Paket ausliefern (Inhalt exakt wie gespeichert → SHA-256 im Katalog passt). Nur freigegeben; Prüfer und Eigentümer dürfen auch andere laden. */
function mkt_pkg_fetch(string $kind, string $slug, ?array $viewer, bool $count = true): ?array {
    $p = isset(MKT_PKG_KINDS[$kind]) && preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/', $slug) ? mkt_pkg($kind, $slug) : null;
    if (!$p) return null;
    $priv = $viewer && ((int)$viewer['id'] === $p['owner'] || in_array('market.manage', (array)($viewer['permissions'] ?? []), true));
    if ($p['status'] !== 'approved' && !$priv) return null;
    if ($kind === MKL_KIND && !mkl_viewer_adult($viewer) && !empty((json_decode((string)$p['data'], true) ?: [])['adult'])) return null;   // 18+-Layouts nur für Verified 18+
    if ($count && $p['status'] === 'approved') mkt_db()->prepare('UPDATE mkt_packages SET downloads = downloads + 1 WHERE id = ?')->execute([$p['id']]);
    return $p;
}

/** Öffentlicher, signierter Katalog der Pakete (gleicher Schlüssel wie Plugins/Themes) – für die App */
function mkt_pkg_index(string $kind = ''): array {
    $out = [];
    $ratings = mkt_ratings_all();
    foreach (mkt_pkgs('approved', isset(MKT_PKG_KINDS[$kind]) ? $kind : '') as $p) {
        if ($p['kind'] === MKL_KIND && ($kind !== MKL_KIND || !empty(mkt_pkg_data($p)['adult']))) continue;   // der App-Katalog kennt keine Layouts (nur ?kind=discord-layout) und nie 18+
        $d = mkt_pkg_data($p);
        $r = $ratings[$p['kind']][$p['slug']] ?? [0, 0];
        $out[] = ['id' => $p['slug'], 'kind' => $p['kind'], 'format' => MKT_PKG_KINDS[$p['kind']], 'v' => 1, 'name' => $p['name'], 'description' => $p['description'], 'author' => $p['author'],
            'tags' => $p['tags'], 'rev' => $p['rev'], 'size' => $p['size'], 'sha256' => $p['sha256'], 'updated' => $p['updated'], 'downloads' => $p['downloads'],
            'rating' => $r[0], 'votes' => $r[1], 'summary' => array_slice(mkt_describe($p['kind'], $d, 8), 0, 8),
            'url' => mk_base_url() . '/market.php?api=pkg&kind=' . rawurlencode($p['kind']) . '&id=' . rawurlencode($p['slug'])];
    }
    $index = json_encode(['format' => 1, 'kind' => 'packages', 'generated' => time(), 'formats' => array_values(MKT_PKG_KINDS), 'packages' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $kp = mk_keypair();
    return ['index' => $index, 'sig' => base64_encode(sodium_crypto_sign_detached($index, sodium_crypto_sign_secretkey($kp))), 'key' => base64_encode(sodium_crypto_sign_publickey($kp))];
}

// ---------------------------------------------------------------- Bewertungen

/** Eigentümer eines Eintrags (0 = unbekannt/eingebaut) */
function mkt_owner_of(string $kind, string $ref): int {
    if ($kind === 'plugin') return (int)(mk_load()[$ref]['owner'] ?? 0);
    if ($kind === 'theme') return (int)(tm_load()[$ref]['owner'] ?? 0);
    if (isset(MKT_PKG_KINDS[$kind])) return (int)(mkt_pkg($kind, $ref)['owner'] ?? 0);
    if ($kind === 'asset') { $a = mkt_asset((int)$ref); return (int)($a['owner'] ?? 0); }
    return 0;
}
/** Gibt es den Eintrag öffentlich? */
function mkt_exists(string $kind, string $ref): bool {
    if ($kind === 'plugin') { $p = mk_load()[$ref] ?? null; return $p && mk_latest($p); }
    if ($kind === 'theme') return (tm_load()[$ref]['status'] ?? '') === 'approved';
    if ($kind === 'widget') { require_once __DIR__ . '/../core/widgets.php'; $w = widgets_available()[$ref] ?? null; return $w && empty($w['error']); }
    if (isset(MKT_PKG_KINDS[$kind])) return (mkt_pkg($kind, $ref)['status'] ?? '') === 'approved';
    if ($kind === 'asset') { $a = mkt_asset((int)$ref); return $a && mkt_asset_public($a); }   // ausgeblendete Verkaufs-Angebote (marktverkauf.php) gelten nicht als öffentlich – kein Bewerten/Melden
    return false;
}
function mkt_rate(array $user, string $kind, string $ref, int $stars): array {
    mkt_schema();
    if (!in_array($kind, MKT_REPORT_KINDS, true) || $ref === '' || strlen($ref) > 64) throw new InvalidArgumentException('Unbekannter Eintrag.');
    if ($stars < 0 || $stars > 5) throw new InvalidArgumentException('Bewertung: 1 bis 5 Sterne (0 = zurücknehmen).');
    if (nw_rate_over('mkt-rate|' . (int)$user['id'], 30)) throw new InvalidArgumentException('Zu viele Bewertungen in kurzer Zeit – bitte kurz warten.');
    if (!mkt_exists($kind, $ref)) throw new InvalidArgumentException('Eintrag nicht gefunden.');
    if (mkt_owner_of($kind, $ref) === (int)$user['id']) throw new InvalidArgumentException('Eigene Einträge kannst du nicht bewerten.');
    $db = mkt_db();
    $db->beginTransaction();
    $db->prepare('DELETE FROM mkt_ratings WHERE kind = ? AND ref = ? AND user_id = ?')->execute([$kind, $ref, (int)$user['id']]);
    if ($stars > 0) $db->prepare('INSERT INTO mkt_ratings (kind, ref, user_id, stars, updated) VALUES (?, ?, ?, ?, ?)')->execute([$kind, $ref, (int)$user['id'], $stars, time()]);
    $db->commit();
    return mkt_rating($kind, $ref);
}
/** [Durchschnitt (1 Nachkommastelle), Anzahl] */
function mkt_rating(string $kind, string $ref): array {
    mkt_schema();
    $st = mkt_db()->prepare('SELECT COUNT(*) AS n, AVG(stars) AS a FROM mkt_ratings WHERE kind = ? AND ref = ?');
    $st->execute([$kind, $ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return [(int)$r['n'] ? round((float)$r['a'], 1) : 0, (int)$r['n']];
}
/** alle Bewertungen: [kind][ref] => [avg, n] */
function mkt_ratings_all(): array {
    mkt_schema();
    $out = [];
    foreach (mkt_db()->query('SELECT kind, ref, COUNT(*) AS n, AVG(stars) AS a FROM mkt_ratings GROUP BY kind, ref')->fetchAll(PDO::FETCH_ASSOC) as $r)
        $out[$r['kind']][$r['ref']] = [round((float)$r['a'], 1), (int)$r['n']];
    return $out;
}
/** eigene Sterne: [kind][ref] => stars */
function mkt_my_ratings(int $uid): array {
    mkt_schema();
    $st = mkt_db()->prepare('SELECT kind, ref, stars FROM mkt_ratings WHERE user_id = ?');
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['kind']][$r['ref']] = (int)$r['stars'];
    return $out;
}

// ---------------------------------------------------------------- Meldungen (Moderation)

function mkt_report(array $user, string $kind, string $ref, string $reason, string $detail): int {
    mkt_schema();
    if (!in_array($kind, MKT_REPORT_KINDS, true) || $ref === '' || strlen($ref) > 64) throw new InvalidArgumentException('Unbekannter Eintrag.');
    if (!isset(MKT_REPORT_REASONS[$reason])) throw new InvalidArgumentException('Bitte einen Grund wählen.');
    if (!mkt_exists($kind, $ref)) throw new InvalidArgumentException('Eintrag nicht gefunden.');
    $uid = (int)$user['id'];
    if (nw_rate_over('mkt-report|' . $uid, 5)) throw new InvalidArgumentException('Zu viele Meldungen in kurzer Zeit – bitte kurz warten.');
    $db = mkt_db();
    $st = $db->prepare("SELECT COUNT(*) FROM mkt_reports WHERE user_id = ? AND created > ?");
    $st->execute([$uid, time() - 86400]);
    if ((int)$st->fetchColumn() >= 20) throw new InvalidArgumentException('Tageslimit für Meldungen erreicht.');
    $st = $db->prepare("SELECT id FROM mkt_reports WHERE kind = ? AND ref = ? AND user_id = ? AND status = 'open'");
    $st->execute([$kind, $ref, $uid]);
    if ($x = $st->fetchColumn()) return (int)$x;   // schon gemeldet
    $db->prepare("INSERT INTO mkt_reports (kind, ref, user_id, reason, detail, status, created) VALUES (?, ?, ?, ?, ?, 'open', ?)")->execute([$kind, $ref, $uid, $reason, mkt_text($detail, 1000, true), time()]);
    $id = (int)$db->lastInsertId();
    audit('Marktplatz: Meldung', $kind . '/' . $ref . ' (' . $reason . ')', 'info', $user);
    // viele offene Meldungen verschiedener Konten → Paket/Asset vorläufig sperren, bis jemand prüft (Plugins/Themes nur Warteschlange)
    $lim = mkt_cfg()['report_hide'];
    if ($lim > 0 && (isset(MKT_PKG_KINDS[$kind]) || $kind === 'asset')) {
        $st = $db->prepare("SELECT COUNT(DISTINCT user_id) FROM mkt_reports WHERE kind = ? AND ref = ? AND status = 'open'");
        $st->execute([$kind, $ref]);
        if ((int)$st->fetchColumn() >= $lim) {
            if ($kind === 'asset') $db->prepare("UPDATE mkt_assets SET status = 'hidden', reviewed = ? WHERE id = ? AND status = 'approved'")->execute([time(), (int)$ref]);
            else $db->prepare("UPDATE mkt_packages SET status = 'hidden', reviewed = ? WHERE kind = ? AND slug = ? AND status = 'approved'")->execute([time(), $kind, $ref]);
            audit('Marktplatz: automatisch gesperrt', $kind . '/' . $ref . ' (' . $lim . ' Meldungen)', 'warn');
        }
    }
    return $id;
}
function mkt_reports(string $status = 'open', int $limit = 200): array {
    mkt_schema();
    $st = mkt_db()->prepare('SELECT r.*, u.username FROM mkt_reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.status = ? ORDER BY r.created DESC LIMIT ' . max(1, min(1000, $limit)));
    $st->execute([$status]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function mkt_report_count(): int { mkt_schema(); return (int)mkt_db()->query("SELECT COUNT(*) FROM mkt_reports WHERE status = 'open'")->fetchColumn(); }
/** Meldung erledigen; $action: done (Eintrag gesperrt/geändert), dismiss (unbegründet), block (Eintrag sperren + alle Meldungen dazu erledigen) */
function mkt_report_handle(int $id, string $action, string $note, array $by): void {
    if (!in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    if (!in_array($action, ['done', 'dismiss', 'block'], true)) throw new InvalidArgumentException('Unbekannte Aktion.');
    $db = mkt_db();
    $st = $db->prepare('SELECT * FROM mkt_reports WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Meldung nicht gefunden.');
    if ((string)$r['kind'] === 'discord-layout' && function_exists('mkl_hidden_from')) {   // 🔞-Layouts: auch über die Meldungs-ID nur für Prüfer mit 18+
        $ps = $db->prepare('SELECT * FROM mkt_packages WHERE kind = ? AND slug = ?'); $ps->execute([$r['kind'], $r['ref']]);
        $pk = $ps->fetch(PDO::FETCH_ASSOC); $ps->closeCursor();
        if (!$pk || mkl_hidden_from($pk, $by)) throw new InvalidArgumentException('Meldung nicht gefunden.');
    }
    $note = mkt_text($note, 300);
    if ($action === 'block') {
        mkt_block((string)$r['kind'], (string)$r['ref'], $note !== '' ? $note : 'Gesperrt nach Meldung: ' . (MKT_REPORT_REASONS[$r['reason']] ?? $r['reason']), $by);
        $db->prepare("UPDATE mkt_reports SET status = 'done', handled_by = ?, handled_at = ?, note = ? WHERE kind = ? AND ref = ? AND status = 'open'")->execute([(int)$by['id'], time(), $note, $r['kind'], $r['ref']]);
    } else {
        $db->prepare('UPDATE mkt_reports SET status = ?, handled_by = ?, handled_at = ?, note = ? WHERE id = ?')->execute([$action === 'done' ? 'done' : 'dismissed', (int)$by['id'], time(), $note, $id]);
        // unbegründet + kein offener Rest → automatisch gesperrtes Paket/Asset wieder freigeben
        if ($action === 'dismiss') {
            $st = $db->prepare("SELECT COUNT(*) FROM mkt_reports WHERE kind = ? AND ref = ? AND status = 'open'");
            $st->execute([$r['kind'], $r['ref']]);
            if ((int)$st->fetchColumn() === 0) {
                if ($r['kind'] === 'asset') $db->prepare("UPDATE mkt_assets SET status = 'approved' WHERE id = ? AND status = 'hidden'")->execute([(int)$r['ref']]);
                elseif (isset(MKT_PKG_KINDS[$r['kind']])) $db->prepare("UPDATE mkt_packages SET status = 'approved' WHERE kind = ? AND slug = ? AND status = 'hidden'")->execute([$r['kind'], $r['ref']]);
            }
        }
    }
    audit('Marktplatz: Meldung bearbeitet', $r['kind'] . '/' . $r['ref'] . ' → ' . $action, 'info', $by);
}
/** Eintrag sperren (je Typ über die vorhandene Prüf-Funktion) */
function mkt_block(string $kind, string $ref, string $note, array $by): void {
    if ($kind === 'plugin') { $p = mk_load()[$ref] ?? null; $v = $p ? mk_latest($p) : null; if ($v) mk_review($ref, $v['version'], 'rejected', $note, $by); return; }
    if ($kind === 'theme') {
        tm_update(function (array &$all) use ($ref, $note) { if (isset($all[$ref])) { $all[$ref]['status'] = 'rejected'; $all[$ref]['note'] = mb_substr($note, 0, 300); $all[$ref]['reviewed'] = time(); } });
        audit('Theme geprüft', $ref . ' → rejected', 'info', $by);
        return;
    }
    if (isset(MKT_PKG_KINDS[$kind])) { $p = mkt_pkg($kind, $ref); if ($p) mkt_pkg_review($p['id'], 'rejected', $note, $by); return; }
    if ($kind === 'asset') { mkt_asset_review((int)$ref, 'rejected', $note, $by); return; }
    // Widgets sind eingebaut (Server-Code) – sperren geht hier nicht, Meldung landet nur in der Warteschlange
}

// ---------------------------------------------------------------- Autoren

/** Anzeigename + öffentliches Profil (nur wenn freigegeben) eines Kontos */
function mkt_author(int $uid): array {
    static $cache = [];
    if ($uid <= 0) return ['name' => '', 'profile' => ''];
    if (isset($cache[$uid])) return $cache[$uid];
    $st = site_db()->prepare('SELECT username, display_name FROM users WHERE id = ? AND active = 1');
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    $out = ['name' => $u ? (string)($u['display_name'] !== '' ? $u['display_name'] : $u['username']) : '', 'profile' => ''];
    if ($u && in_array('user_prefs', db_tables(site_db()), true)) {
        $st = site_db()->prepare('SELECT slug FROM user_prefs WHERE user_id = ? AND public = 1 AND slug <> \'\'');
        $st->execute([$uid]);
        if ($slug = (string)$st->fetchColumn()) { require_once __DIR__ . '/me.php'; $out['profile'] = me_profile_url($slug); }
    }
    return $cache[$uid] = $out;
}

// ---------------------------------------------------------------- Gemeinsame Liste für market.php

/**
 * Alle öffentlichen Einträge aller Typen in einer Form:
 *   type, ref, name, icon, description, author, owner, tags, category, updated, downloads, rating [avg, n], extra (je Typ)
 */
function mkt_catalog(?array $viewer = null): array {
    require_once __DIR__ . '/../core/widgets.php';
    $rat = mkt_ratings_all();
    $out = [];
    foreach (mk_load() as $p) {
        $v = mk_latest($p);
        if (!$v) continue;
        $out[] = ['type' => 'plugin', 'ref' => (string)$p['id'], 'name' => $v['name'], 'icon' => $v['icon'] ?: '🧩', 'description' => $v['description'], 'author' => $v['author'], 'owner' => (int)$p['owner'],
            'tags' => $v['tags'] ?? [], 'category' => MK_CATS[$p['category'] ?? 'other'] ?? '', 'updated' => (int)$v['uploaded'], 'downloads' => (int)($p['downloads'] ?? 0),
            'rating' => $rat['plugin'][$p['id']] ?? [0, 0], 'extra' => ['version' => $v['version'], 'apps' => $v['apps'] ?? ['vrc'], 'permissions' => $v['permissions'], 'size' => (int)$v['size'],
                'homepage' => $v['homepage'], 'nexus' => $v['nexus'], 'changelog' => $v['changelog'] ?? '', 'groups' => $v['groups'] ?? [],
                'format' => (int)($v['format'] ?? 1), 'settings' => (int)($v['settings'] ?? 0), 'panel' => !empty($v['panel'])]];   // 9.4 Plugins 2.0
    }
    foreach (tm_load() as $t) {
        if (($t['status'] ?? '') !== 'approved') continue;
        $out[] = ['type' => 'theme', 'ref' => (string)$t['id'], 'name' => $t['name'], 'icon' => '🎨', 'description' => ($t['scheme'] === 'light' ? 'Helles' : 'Dunkles') . ' Farbschema für VRC Nexus (PC und Handy).',
            'author' => $t['author'], 'owner' => (int)$t['owner'], 'tags' => [$t['scheme'] === 'light' ? 'hell' : 'dunkel'], 'category' => $t['scheme'] === 'light' ? '☀️ hell' : '🌙 dunkel',
            'updated' => (int)$t['uploaded'], 'downloads' => (int)($t['installs'] ?? 0), 'rating' => $rat['theme'][$t['id']] ?? [0, 0], 'extra' => ['theme' => $t]];
    }
    foreach (widgets_available() as $type => $m) {
        if (!empty($m['error']) || !widget_allowed($m) && !empty($m['permission'])) continue;   // Widgets mit Sonderrecht nur für Berechtigte
        $out[] = ['type' => 'widget', 'ref' => (string)$type, 'name' => (string)$m['name'], 'icon' => (string)$m['icon'], 'description' => (string)$m['description'], 'author' => (string)$m['author'], 'owner' => 0,
            'tags' => [], 'category' => (WIDGET_GROUPS[widget_group($type, $m)] ?? ['', ''])[1], 'updated' => (int)$m['mtime'], 'downloads' => 0, 'rating' => $rat['widget'][$type] ?? [0, 0],
            'extra' => ['login' => !empty($m['login']), 'size' => (string)$m['size'], 'version' => (string)$m['version']]];
    }
    $adultView = mkl_viewer_adult($viewer); $official = mkl_official_set();
    foreach (mkt_pkgs('approved') as $p) {
        $d = mkt_pkg_data($p);
        if ($p['kind'] === MKL_KIND && !empty($d['adult']) && !$adultView) continue;   // 18+-Layouts nur für Verified 18+
        $out[] = ['type' => $p['kind'], 'ref' => $p['slug'], 'name' => $p['name'], 'icon' => MKT_TYPES[$p['kind']][0], 'description' => $p['description'], 'author' => $p['author'], 'owner' => $p['owner'],
            'tags' => $p['tags'], 'category' => $p['kind'] === 'scene' ? (MKT_SCENE_CATS[$p['category']] ?? MKT_SCENE_CATS['other']) : '', 'updated' => $p['updated'], 'downloads' => $p['downloads'], 'rating' => $rat[$p['kind']][$p['slug']] ?? [0, 0],
            'extra' => ['summary' => mkt_describe($p['kind'], $d), 'sha256' => $p['sha256'], 'size' => $p['size'], 'rev' => $p['rev'], 'fp' => $p['signer_fp'], 'motion' => ($d['kind'] ?? '') === 'motion', 'timeline' => $p['kind'] === 'scene' ? mkt_scene_timeline_html($d) : '']
            + ($p['kind'] === MKL_KIND ? ['tree' => mkl_tree_html($d), 'layout' => mkl_info($d), 'official' => isset($official[MKL_KIND . ':' . $p['slug']])] : [])];
    }
    return $out;
}

/** eigene Einträge aller Typen (auch wartende/abgelehnte) */
function mkt_mine(int $uid): array {
    $out = [];
    foreach (mk_load() as $p) if ((int)$p['owner'] === $uid) foreach (array_reverse($p['versions']) as $v)
        $out[] = ['type' => 'plugin', 'ref' => (string)$p['id'], 'name' => $v['icon'] . ' ' . $v['name'], 'version' => $v['version'], 'status' => $v['status'], 'note' => $v['note'] ?? '', 'id' => 0];
    foreach (tm_load() as $t) if ((int)$t['owner'] === $uid)
        $out[] = ['type' => 'theme', 'ref' => (string)$t['id'], 'name' => '🎨 ' . $t['name'], 'version' => '', 'status' => $t['status'], 'note' => $t['note'] ?? '', 'id' => 0];
    foreach (mkt_pkgs('', '', $uid) as $p)
        $out[] = ['type' => $p['kind'], 'ref' => $p['slug'], 'name' => MKT_TYPES[$p['kind']][0] . ' ' . $p['name'], 'version' => 'Rev. ' . $p['rev'], 'status' => $p['status'], 'note' => $p['note'], 'id' => $p['id']];
    return $out;
}

// ---------------------------------------------------------------- Asset-Sammlung (assets.php)

const MKT_LICENCES = [   // Schlüssel => [Kurzname, Hinweis, Link zum Lizenztext]
    'cc0' => ['CC0 1.0', 'Gemeinfrei: frei nutzen, ändern und weitergeben – auch kommerziell, ohne Namensnennung.', 'https://creativecommons.org/publicdomain/zero/1.0/deed.de'],
    'cc-by-4.0' => ['CC BY 4.0', 'Frei nutzen, ändern und weitergeben – auch kommerziell –, aber nur mit Namensnennung der Urheberin/des Urhebers.', 'https://creativecommons.org/licenses/by/4.0/deed.de'],
    'cc-by-sa-4.0' => ['CC BY-SA 4.0', 'Wie CC BY, und Bearbeitungen müssen unter derselben Lizenz weitergegeben werden.', 'https://creativecommons.org/licenses/by-sa/4.0/deed.de'],
    'cc-by-nc-4.0' => ['CC BY-NC 4.0', 'Nutzen, ändern und weitergeben mit Namensnennung – aber nicht kommerziell.', 'https://creativecommons.org/licenses/by-nc/4.0/deed.de'],
    'mit' => ['MIT', 'Freie Nutzung (auch kommerziell); der Lizenz- und Urheberrechtshinweis muss beiliegen. Ohne Gewähr.', 'https://opensource.org/license/mit'],
    'own' => ['Eigene Bedingungen', 'Es gelten die Bedingungen der Urheberin/des Urhebers (Text unten). Bitte vor der Nutzung lesen.', ''],
    'view-only' => ['Nur ansehen', 'Nur zum Ansehen – keine Nutzung, Bearbeitung oder Weitergabe ohne ausdrückliche Erlaubnis.', ''],
];
const MKT_ASSET_CATS = ['avatar' => '🧍 Avatar & Avatar-Teile', 'world' => '🌐 Welt & Umgebung', 'prop' => '📦 Objekt / 3D-Modell', 'texture' => '🖌 Textur & Material',
    'shader' => '✨ Shader', 'animation' => '🕺 Animation', 'audio' => '🎵 Audio & Musik', 'font' => '🔤 Schrift', 'tool' => '🛠 Werkzeug / Skript', 'other' => '🧩 Sonstiges'];
const MKT_ASSET_IMG_MAX = 512000;   // 500 KB je Vorschaubild
const MKT_ASSET_IMG_DIM = 640;

function mkt_asset_dir(): string {
    $d = DATA_DIR . '/uploads/market-assets';
    if (!is_dir($d)) { @mkdir($d, 0755, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}
/** Öffentlich sichtbar? Freigegeben, nicht ausgeblendet; Verkaufs-Angebote nur von aktiven Konten (deaktiviert/gelöscht → weg, nach Reaktivierung zurück – nichts wird geändert) */
function mkt_asset_public(array $a): bool {
    if (($a['status'] ?? '') !== 'approved' || !empty($a['sell_hidden'])) return false;
    if (empty($a['for_sale'])) return true;
    $st = site_db()->prepare('SELECT active FROM users WHERE id = ?'); $st->execute([(int)$a['owner']]); $on = (int)$st->fetchColumn() === 1; $st->closeCursor();
    return $on;
}
function mkt_asset_row(array $r): array {
    foreach (['id', 'owner', 'clicks', 'created', 'updated', 'reviewed', 'for_sale', 'sell_hidden'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    $r['tags'] = json_decode((string)$r['tags'], true) ?: [];
    return $r;
}
function mkt_asset(int $id): ?array {
    mkt_schema();
    $st = mkt_db()->prepare('SELECT * FROM mkt_assets WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? mkt_asset_row($r) : null;
}
/** Filter: status, licence, category, owner, q */
function mkt_assets(array $f = []): array {
    mkt_schema();
    $w = []; $a = [];
    $status = $f['status'] ?? 'approved';
    if ($status !== '') { $w[] = 'status = ?'; $a[] = $status; }
    if (!empty($f['licence']) && isset(MKT_LICENCES[$f['licence']])) { $w[] = 'licence = ?'; $a[] = $f['licence']; }
    if (!empty($f['category']) && isset(MKT_ASSET_CATS[$f['category']])) { $w[] = 'category = ?'; $a[] = $f['category']; }
    if (!empty($f['owner'])) { $w[] = 'owner = ?'; $a[] = (int)$f['owner']; }
    if (empty($f['with_hidden'])) { $w[] = 'sell_hidden = 0'; $w[] = '(for_sale = 0 OR owner IN (SELECT id FROM users WHERE active = 1))'; }   // Verkaufs-Angebote ohne Verkaufsrecht oder von deaktivierten/gelöschten Konten sind ausgeblendet (nicht gelöscht) – nur die eigene Liste/Verwaltung zeigt sie
    if (($q = trim((string)($f['q'] ?? ''))) !== '') { $w[] = '(LOWER(title) LIKE ? OR LOWER(description) LIKE ? OR LOWER(author) LIKE ? OR LOWER(tags) LIKE ?)'; $l = '%' . mb_strtolower(mb_substr($q, 0, 60)) . '%'; array_push($a, $l, $l, $l, $l); }
    $st = mkt_db()->prepare('SELECT * FROM mkt_assets' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY updated DESC, id DESC LIMIT 500');
    $st->execute($a);
    return array_map('mkt_asset_row', $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Vorschaubild prüfen und neu kodieren (entfernt Metadaten, nur PNG/JPG/WebP/GIF rein, PNG/JPG raus) → [bytes, ext] */
function mkt_asset_image(string $bytes): array {
    if (strlen($bytes) > MKT_ASSET_IMG_MAX) throw new InvalidArgumentException('Vorschaubild zu groß (max. 500 KB).');
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) throw new InvalidArgumentException('Vorschaubild: nur PNG, JPG, WebP oder GIF.');
    if ($info[0] < 16 || $info[1] < 16 || $info[0] > 8192 || $info[1] > 8192) throw new InvalidArgumentException('Vorschaubild: ungültige Größe.');
    if (!function_exists('imagecreatefromstring')) throw new InvalidArgumentException('Vorschaubilder sind auf diesem Server nicht möglich (GD fehlt).');
    $im = @imagecreatefromstring($bytes);
    if (!$im) throw new InvalidArgumentException('Vorschaubild ist beschädigt.');
    [$w, $h] = [$info[0], $info[1]];
    $f = min(1, MKT_ASSET_IMG_DIM / max($w, $h));
    $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
    $dst = imagecreatetruecolor($nw, $nh);
    $png = $info[2] !== IMAGETYPE_JPEG;
    if ($png) { imagealphablending($dst, false); imagesavealpha($dst, true); imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127)); }
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($im);
    ob_start();
    if ($png) imagepng($dst, null, 7); else imagejpeg($dst, null, 85);
    $data = (string)ob_get_clean();
    imagedestroy($dst);
    return [$data, $png ? 'png' : 'jpg'];
}
/** Asset anlegen/ändern. $in: id?, title, description, category, licence, licence_text, url, author, tags; $img: Bild-Bytes oder null; remove_img */
function mkt_asset_save(array $user, array $in, ?string $img = null): array {
    mkt_schema();
    $cfg = mkt_cfg();
    if (!$cfg['assets_on']) throw new InvalidArgumentException('Die Asset-Sammlung ist gerade ausgeschaltet.');
    $uid = (int)$user['id'];
    $manage = in_array('market.manage', (array)($user['permissions'] ?? []), true);
    $id = (int)($in['id'] ?? 0);
    $old = $id ? mkt_asset($id) : null;
    if ($id && !$old) throw new InvalidArgumentException('Asset nicht gefunden.');
    if ($old && $old['owner'] !== $uid && !$manage) throw new InvalidArgumentException('Dieses Asset gehört jemand anderem.');
    if (nw_rate_over('mkt-asset|' . $uid, 6)) throw new InvalidArgumentException('Zu viele Einträge in kurzer Zeit – bitte kurz warten.');
    if (!$manage && mkt_recent_count($uid) >= $cfg['daily_max']) throw new InvalidArgumentException('Tageslimit erreicht – bitte morgen weiter eintragen.');
    $title = mkt_text($in['title'] ?? '', 80);
    if (mb_strlen($title) < 3) throw new InvalidArgumentException('Titel: 3–80 Zeichen.');
    $desc = mkt_text($in['description'] ?? '', 1000, true);
    $cat = (string)($in['category'] ?? '');
    if (!isset(MKT_ASSET_CATS[$cat])) throw new InvalidArgumentException('Bitte eine Kategorie wählen.');
    $lic = (string)($in['licence'] ?? '');
    if (!isset(MKT_LICENCES[$lic])) throw new InvalidArgumentException('Bitte eine Lizenz wählen – ohne Lizenz-Angabe geht es nicht.');
    $ltext = mkt_text($in['licence_text'] ?? '', 4000, true);
    if ($lic === 'own' && mb_strlen($ltext) < 20) throw new InvalidArgumentException('Bei „Eigene Bedingungen“ bitte den Lizenztext angeben (mind. 20 Zeichen).');
    if ($lic !== 'own') $ltext = '';
    $url = trim((string)($in['url'] ?? ''));
    if (!preg_match('#^https://[a-z0-9.-]+\.[a-z]{2,}(?::\d{2,5})?(?:[/?\#][^\s"<>\\\\]*)?$#i', $url) || strlen($url) > 300) throw new InvalidArgumentException('Link: eine https-Adresse zum Download oder Shop (max. 300 Zeichen).');
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) throw new InvalidArgumentException('Link: bitte eine öffentliche Adresse.');
    $author = mkt_text($in['author'] ?? '', 60);
    $tags = mk_tags((string)($in['tags'] ?? ''));
    if (mkt_adult_hit($title, $desc, $author, $ltext, implode(' ', $tags), $url)) throw new InvalidArgumentException('18+-Inhalte sind in der Asset-Sammlung nicht erlaubt.');
    if (mkt_code_hit($desc . ' ' . $ltext)) throw new InvalidArgumentException('Code (HTML/JavaScript) ist in Beschreibungen nicht erlaubt.');
    $preview = $old['preview'] ?? '';
    if ($img !== null && $img !== '') {
        [$bytes, $ext] = mkt_asset_image($img);
        $file = bin2hex(random_bytes(12)) . '.' . $ext;
        if (file_put_contents(mkt_asset_dir() . '/' . $file, $bytes) === false) throw new RuntimeException('Vorschaubild konnte nicht gespeichert werden.');
        if ($preview !== '') @unlink(mkt_asset_dir() . '/' . basename($preview));
        $preview = $file;
    } elseif (!empty($in['remove_img']) && $preview !== '') { @unlink(mkt_asset_dir() . '/' . basename($preview)); $preview = ''; }
    // Verkaufs-Angebot (market.sell): nur mit dem Recht (RootAdmin/Besitzerin haben es über ihren Status); ohne Recht bleibt „kein Verkauf“
    $sale = !empty($in['for_sale']) ? 1 : 0;
    $hasSell = $manage || in_array('market.sell', (array)($user['permissions'] ?? []), true);
    $keepSale = $old && !$hasSell && $old['owner'] === $uid && $old['for_sale'];   // ohne Recht bleibt ein bestehendes Verkaufs-Angebot Verkauf (und ausgeblendet) – nie still „kostenlos“; dafür gibt es mkt_asset_make_free
    if ($keepSale) $sale = 1;
    elseif ($sale && !$hasSell)
        throw new InvalidArgumentException('Verkaufs-Angebote brauchen das Recht „Im Marktplatz verkaufen“ (automatisch mit dem VRChat-Abzeichen „Verkäufer in der Creator-Economy“ auf dem verbundenen Konto, sonst vom Team).');
    $status = $manage || !$cfg['assets_review'] ? 'approved' : 'pending';
    $now = time();
    $db = mkt_db();
    $tj = json_encode($tags, JSON_UNESCAPED_UNICODE);
    if ($old) {
        $db->prepare('UPDATE mkt_assets SET title = ?, description = ?, category = ?, licence = ?, licence_text = ?, url = ?, author = ?, tags = ?, preview = ?, status = ?, note = ?, updated = ?, reviewed = 0, for_sale = ?, sell_hidden = ? WHERE id = ?')
            ->execute([$title, $desc, $cat, $lic, $ltext, $url, $author, $tj, $preview, $status, '', $now, $sale, $keepSale ? $old['sell_hidden'] : 0, $old['id']]);
        $id = $old['id'];
    } else {
        $db->prepare('INSERT INTO mkt_assets (owner, title, description, category, licence, licence_text, url, author, tags, preview, status, note, clicks, created, updated, for_sale) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'\', 0, ?, ?, ?)')
            ->execute([$uid, $title, $desc, $cat, $lic, $ltext, $url, $author, $tj, $preview, $status, $now, $now, $sale]);
        $id = (int)$db->lastInsertId();
    }
    // Bearbeitet die Verwaltung ein fremdes Verkaufs-Angebot, zählt das Recht der Eigentümerin/des Eigentümers – sonst würde sell_hidden = 0 es wieder einblenden
    if ($keepSale) { require_once __DIR__ . '/marktverkauf.php'; msl_enforce($uid); }
    elseif ($sale && $old && $old['owner'] !== $uid) { require_once __DIR__ . '/marktverkauf.php'; msl_enforce($old['owner']); }
    audit('Asset-Sammlung: gespeichert', '#' . $id . ' ' . $title . ' (' . $lic . ')' . ($sale ? ' 🛒 Verkauf' : ''), 'info', $user);
    return ['id' => $id, 'status' => $status];
}
/** „Als kostenlos weiterführen“: ein Verkaufs-Angebot ohne Verkaufsrecht wird ausdrücklich ein kostenloser Eintrag (for_sale = 0, wieder sichtbar) – nur Eigentümer/in oder Verwaltung */
function mkt_asset_make_free(array $by, int $id): void {
    $a = mkt_asset($id);
    if (!$a) throw new InvalidArgumentException('Asset nicht gefunden.');
    if ($a['owner'] !== (int)$by['id'] && !in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    if (!$a['for_sale']) throw new InvalidArgumentException('Das ist schon ein kostenloser Eintrag.');
    mkt_db()->prepare('UPDATE mkt_assets SET for_sale = 0, sell_hidden = 0, updated = ? WHERE id = ?')->execute([time(), $id]);
    audit('Asset-Sammlung: als kostenlos weitergeführt', '#' . $id . ' ' . $a['title'] . ' (Verkauf aus)', 'info', $by);
}
function mkt_asset_review(int $id, string $decision, string $note, array $by): void {
    if (!in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    if (!isset(MKT_STATUS[$decision])) throw new InvalidArgumentException('Ungültige Entscheidung.');
    if (!mkt_asset($id)) throw new InvalidArgumentException('Asset nicht gefunden.');
    mkt_db()->prepare('UPDATE mkt_assets SET status = ?, note = ?, reviewed = ? WHERE id = ?')->execute([$decision, mkt_text($note, 300), time(), $id]);
    audit('Asset-Sammlung: geprüft', '#' . $id . ' → ' . $decision, 'info', $by);
}
function mkt_asset_delete(int $id, array $by): void {
    $a = mkt_asset($id);
    if (!$a) throw new InvalidArgumentException('Asset nicht gefunden.');
    if ($a['owner'] !== (int)$by['id'] && !in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    if ($a['preview'] !== '') @unlink(mkt_asset_dir() . '/' . basename($a['preview']));
    mkt_db()->prepare('DELETE FROM mkt_assets WHERE id = ?')->execute([$id]);
    mkt_db()->prepare("DELETE FROM mkt_ratings WHERE kind = 'asset' AND ref = ?")->execute([(string)$id]);
    audit('Asset-Sammlung: gelöscht', '#' . $id . ' ' . $a['title'], 'info', $by);
}
