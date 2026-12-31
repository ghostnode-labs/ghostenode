<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks (Besitzerin): eigene Liste von Zielen, an die man Bilder aus GhostMedia schicken kann. Eigene Umsetzung.
 * Zielarten (je ein Adapter, medien_webhook_ziel.php): Discord-Webhook, GhostChat-Raum (nur Besitzerin), Telegram-Bot, eigene HTTPS-Adresse.
 * 18+-Ziele gibt es nur bei Discord (prüfbare Altersbeschränkung); alle anderen Arten sind ausschließlich SFW. Alle Regeln gelten je Ziel.
 *
 * Recht „media.webhook“: nur als Einzelfreigabe der Besitzerin je Konto (nie Rolle, nie RootAdmin von selbst, nie „Ansicht als Rolle“);
 * die Besitzerin (echtes Konto) hat es immer. Ohne Recht antwortet jede Aktion wie eine unbekannte und im HTML steht nichts davon.
 * Zwei Bereiche: „sfw“ und „nsfw“. Einträge des zweiten gibt es nur bei offenem 18+-Tor (in der Seite: NSFW-Modus; im Hintergrund:
 * medien_gate nsfw_ok + Altersbestätigung). Ein Bild gilt nur als „sfw“, wenn es die SFW-Prüfung besteht (medien_sfw_ok) – alles andere,
 * auch Unbekanntes, geht nur an 18+-Webhooks. Ausnahme waifu.im und waifu.pics: ihre Beiträge lassen sich beim Senden nicht frisch abfragen und
 * tragen keine verlässlichen Schlagwörter – sie gehen NUR an SFW-Webhooks (mit frisch ausgestelltem Beleg), nie in den 18+-Bereich.
 * Ohne lesbare Schlagwörter gilt ein Bild als nicht prüfbar und wird nicht verschickt. Dateien aus der eigenen Ablage haben keine
 * Schlagwörter; dort werden Datei- und Ordnernamen geprüft. Bilder der Kanal-Quelle (medien_tg.php) haben ebenfalls keine: nur die
 * Besitzerin, mit derselben Bestätigung je Auftrag, Kanalstufe und Text frisch vom eigenen Dienst; „18“ nur an 18+-Webhooks.
 *
 * Ablauf: Die Seite bekommt je Bild einen signierten Beleg (HMAC über Konto, Zeit, Quelle, Kennung – der Browser schickt nie eine Bild-Adresse).
 * Senden reiht nur ein (mwh_jobs/mwh_items). mwh_run() arbeitet ab (beim Fortschritts-Abruf und in der Aufgabe
 * „medienversand“) und prüft vor JEDER Nachricht frisch: Recht, Not-Aus, Tor, Ziel an, Alterskennzeichnung, Beitrag (Minderjährigenschutz
 * ohne Ausnahme, auch für die Besitzerin). Die Bilder holt der Server selbst, entfernt Metadaten und lädt sie als Datei hoch (keine Hotlinks).
 *
 * Test-Haken: $GLOBALS['__mwh_now'] (Zeit), __net_http/__net_resolve (netguard), botlink_transport.
 */
require_once __DIR__ . '/medien.php';
require_once __DIR__ . '/medien_ablage.php';
require_once __DIR__ . '/medien_webhook_ziel.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/logs.php';

const MWH_PERM = 'media.webhook';
const MWH_WAIT = 86400;             // so lange darf etwas höchstens warten
const MWH_PROBES = 10;              // Speichern und Testen je Konto in 10 Minuten
const MWH_AUDIT_PAGE = 100;         // Protokoll der Besitzerin je Seite
const MWH_BOX_MAX = 10;             // Dateien aus der eigenen Ablage je Auftrag (mit Bestätigung)
const MWH_CONFIRM_TTL = 600;        // so lange bleibt eine offene Bestätigung gültig
const MWH_MAX = 50;                 // Webhooks je Konto
const MWH_TEXT = 1500;              // Zeichen Zusatztext
const MWH_FILE = 10485760;          // je Datei
const MWH_UPLOAD = 25165824;        // je Nachricht zusammen (sonst wird aufgeteilt)
const MWH_SOURCE_MAX = 41943040;    // größtes Original, das geholt wird
const MWH_PER_MSG = 10;
const MWH_SELECT = 100;             // Bilder je Auftrag
const MWH_DAY = 300;                // Bild-Sendungen je Konto in 24 Stunden
const MWH_RATE = [[5, 5], [60, 30]];   // je Webhook: [Sekunden, Nachrichten]
const MWH_HIST = 50;
const MWH_KEEP = 2592000;           // 30 Tage
const MWH_TOKEN_TTL = 86400;
const MWH_TRIES = 4;
const MWH_BRAKES = 12;              // so oft darf Discord denselben Eintrag bremsen
/** Quellen, deren Bilder verschickt werden dürfen. „booru“: der Beitrag wird beim Senden frisch bei der Quelle abgefragt (id:…) */
const MWH_SOURCES = ['e621' => 'booru', 'e926' => 'booru', 'danbooru' => 'booru', 'gelbooru' => 'booru', 'rule34' => 'booru', 'yandere' => 'booru',
    'konachan' => 'booru', 'konachannet' => 'booru', 'waifuim' => 'beleg', 'waifupics' => 'beleg', 'eigen' => 'box', 'tg' => 'kanal'];
const MWH_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
const MWH_SINGLE = 'Zusammen zu groß – einzeln.';
const MWH_NOT_AGE = 'Der Kanal ist nicht altersbeschränkt – nicht gesendet.';
const MWH_NEED_OK = 'Bitte den Webhook bearbeiten und bestätigen: Der Kanal ist altersbeschränkt und nur für Erwachsene.';
const MWH_NEW_CHANNEL = 'Der Kanal dieses Webhooks hat sich geändert – bitte den Webhook bearbeiten und neu bestätigen.';
const MWH_NO_TAGS = 'Ohne lesbare Schlagwörter nicht prüfbar – nicht gesendet.';
const MWH_BAD_TEXT = 'Der Text enthält gesperrte Begriffe.';
const MWH_BAD_SENDER = 'Dieser Absendername ist gesperrt.';
const MWH_CHANGED = 'Webhook geändert.';
const MWH_UNSURE = 'Unklar, ob es angekommen ist – bitte im Kanal nachsehen.';
const MWH_CONFIRM = 'Ich bestätige: Alle abgebildeten Personen sind erwachsen, sie sind mit der Weitergabe einverstanden und es sind keine heimlichen Aufnahmen.';
/** Bilder der Kanal-Quelle: fremde Inhalte – SFW-Auftrag, 18+-Auftrag, gemischt mit eigenen Dateien */
const MWH_CONFIRM_KANAL = 'Ich bestätige: Ich darf diese Bilder weitergeben und bin dafür verantwortlich.';
const MWH_CONFIRM_KANAL18 = 'Ich bestätige: Ich darf diese Bilder weitergeben, bin dafür verantwortlich, und darauf sind ausschließlich Erwachsene zu sehen.';
const MWH_CONFIRM_MIX = 'Ich bestätige: Ich darf diese Bilder weitergeben und bin dafür verantwortlich. Alle abgebildeten Personen sind erwachsen, sie sind mit der Weitergabe einverstanden und es sind keine heimlichen Aufnahmen.';
const MWH_FILE_CHANGED = 'Die Datei wurde inzwischen geändert – bitte neu auswählen.';
const MWH_NO_PREVIEW = 'Die Vorschau ist nicht mehr vorhanden – bitte neu auswählen.';
const MWH_GONE = 'Der Beitrag ist nicht (mehr) verfügbar oder gesperrt.';

/** Fehler eines einzelnen Bildes; $spaeter = liegt nicht am Bild */
final /** eigene Datei passt nicht mehr zur bestätigten Fassung: der ganze Auftrag endet */
class MwhChanged extends RuntimeException {}
class MwhSkip extends RuntimeException {
    public function __construct(string $msg, public bool $spaeter = false) { parent::__construct($msg); }
}

function mwh_now(): int { return (int)($GLOBALS['__mwh_now'] ?? time()); }

// ---------------------------------------------------------------- Recht und Tor

/** Darf dieses Konto JETZT? Direkt aus dem Einzelrecht (nie Rolle, nie RootAdmin-Status, nie „Ansicht als Rolle“) */
function mwh_may(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview']) || empty($u['active']) || (function_exists('user_expired') && user_expired($u))) return false;
    if (ma_allowed($u)) return true;   // das echte Konto der Besitzerin
    return in_array(MWH_PERM, uperm_active((int)$u['id']), true);
}

/**
 * 18+-Tor ohne Sitzungs-Modus (Hintergrund): Recht nsfw.browse, Verified 18+, NSFW an, kein Not-Aus/Privat, Altersbestätigung. Die
 * 18+-Auszeit hängt an der angemeldeten Sitzung: Sie greift, wenn die Person selbst gerade abruft, NICHT in der Hintergrund-Aufgabe.
 */
function mwh_gate18(array $u): bool {
    try { $G = medien_gate($u); return !empty($G['nsfw_ok']) && !empty($G['age']); } catch (Throwable $e) { return false; }
}

/** Protokoll wie bei den unsichtbaren Einzelrechten: allgemein nur eine neutrale Zeile (kein Konto, kein Name, keine IP, nichts nach Discord),
 *  die Einzelheiten nur in der eigenen Liste der Besitzerin. Nie Titel oder Adresse. */
function mwh_protocol(array $u, string $what, string $detail, bool $adult): void {
    $keep = [$_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null, $GLOBALS['__log_no_mirror'] ?? false];
    $_SERVER['REMOTE_ADDR'] = ''; $_SERVER['HTTP_USER_AGENT'] = ''; $GLOBALS['__log_no_mirror'] = true;
    try { audit('GhostMedia: Aktion', '', 'info', ['id' => null, 'username' => '']); }
    finally {
        foreach (['REMOTE_ADDR' => $keep[0], 'HTTP_USER_AGENT' => $keep[1]] as $k => $v) { if ($v === null) unset($_SERVER[$k]); else $_SERVER[$k] = $v; }
        $GLOBALS['__log_no_mirror'] = $keep[2];
    }
    site_db()->prepare('INSERT INTO mwh_audit (user_id, wer, was, detail, nsfw, at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int)$u['id'], (string)($u['username'] ?? ''), $what, mb_substr($detail, 0, 600), $adult ? 1 : 0, mwh_now()]);
}
/** Liste der Besitzerin: eine Zeile je Vorgang, 30 Tage, 100 je Seite (Seite ab 1) */
function mwh_grau(bool $open = true, int $page = 1): array {
    $q = site_db()->prepare('SELECT user_id, wer, was, detail, nsfw, at FROM mwh_audit WHERE at >= ?' . ($open ? '' : ' AND nsfw = 0') . ' ORDER BY id DESC LIMIT ' . MWH_AUDIT_PAGE . ' OFFSET ' . (max(0, min(100000, $page - 1)) * MWH_AUDIT_PAGE));
    $q->execute([mwh_now() - MWH_KEEP]);
    return array_map(fn($r) => ['uid' => (int)$r['user_id'], 'wer' => (string)$r['wer'], 'was' => (string)$r['was'], 'detail' => (string)$r['detail'], 'n' => (int)$r['nsfw'], 'at' => (int)$r['at']], $q->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------- Texte, Ziele, Bremsen

/**
 * Freitext/Absender/Namen: Minderjährigenschutz für alle, auch Besitzerin und RootAdmin – die Listen der Galerie und dieselbe mehrsprachige
 * Erkennung wie GhostSearch (Wörter, Schreibweisen, Altersangaben). Nicht prüfbar ⇒ gesperrt. Hier zählen auch „js/jc/jk“ streng.
 */
function mwh_text_ok(string $s): bool {
    $s = (string)preg_replace('/\p{Cf}+/u', '', mb_scrub($s, 'UTF-8'));
    $s = nsfw_without_exceptions($s);
    if (trim($s) === '') return true;
    if (nsfw_minor_defr($s) || nsfw_minor_term($s)) return false;
    try {
        require_once __DIR__ . '/searchblock.php';
        foreach (mb_str_split($s, 4000) as $part) { [$a, $minor] = sb_scan($part); if ($a || $minor) return false; }
    } catch (Throwable $e) { error_log('medien-webhook: Text nicht prüfbar – ' . get_class($e)); return false; }
    return true;
}
/** Prüfsumme eines Ziels (ohne Rechnername: discord.com und discordapp.com sind derselbe Webhook) */
function mwh_ziel_hash(array $z): string {
    $art = (string)($z['art'] ?? 'discord');
    $was = $art === 'discord' ? basename(dirname($z['url'])) . '|' . basename($z['url']) . '|' . $z['thread'] : $art . '|' . mwh_adapter($art)::kennung($z);
    return hash_hmac('sha256', 'medien-webhook-ziel|' . $was, nsfw_proxy_secret());
}

function mwh_rate(string $k): array {
    $q = site_db()->prepare('SELECT takte, sperre FROM mwh_rate WHERE k = ?');
    $q->execute([$k]);
    $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    return ['t' => $r ? array_values(array_filter(array_map('intval', explode(',', (string)$r['takte'])))) : [], 'sperre' => (int)($r['sperre'] ?? 0)];
}
function mwh_rate_set(string $k, array $t, int $sperre): void {
    // ein Schritt (Upsert): nie ein Augenblick ohne Zeile, parallele Anfragen scheitern nicht am Schlüssel
    site_db()->prepare('INSERT INTO mwh_rate (k, takte, sperre, at) VALUES (?, ?, ?, ?) ON CONFLICT(k) DO UPDATE SET takte = excluded.takte, sperre = excluded.sperre, at = excluded.at')
        ->execute([$k, implode(',', array_slice($t, -60)), $sperre, mwh_now()]);
}
/** Speichern und Testen begrenzen (jede Anfrage kann Discord und den Bot fragen) */
function mwh_probe(int $uid): void {
    $r = mwh_rate('p' . $uid);
    $t = array_values(array_filter($r['t'], fn($x) => $x > mwh_now() - 600));
    if (count($t) >= MWH_PROBES) throw new NsfwError('Zu viele Änderungen – bitte kurz warten.');
    $t[] = mwh_now();
    mwh_rate_set('p' . $uid, $t, 0);
}

// ---------------------------------------------------------------- Liste

function mwh_rows(int $uid): array {
    $q = site_db()->prepare('SELECT * FROM mwh_hooks WHERE user_id = ? ORDER BY pos, id');
    $q->execute([$uid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
/** eigener Eintrag (fremde Nummer oder 18+ bei geschlossenem Tor: wie nicht vorhanden) */
function mwh_row(int $uid, int $id, bool $open): ?array {
    $q = site_db()->prepare('SELECT * FROM mwh_hooks WHERE id = ? AND user_id = ?');
    $q->execute([$id, $uid]);
    $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    return $r && ($open || $r['bereich'] === 'sfw') ? $r : null;
}
function mwh_need(int $uid, int $id, bool $open): array {
    return mwh_row($uid, $id, $open) ?? throw new NsfwError('Unbekannter Webhook.');
}
/** Anzeige – ohne Adresse */
function mwh_view(array $r): array {
    return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'n' => $r['bereich'] === 'nsfw', 'aktiv' => (int)$r['aktiv'] === 1, 'absender' => (string)$r['absender'],
        'maske' => ($r['art'] === 'discord' ? '…' : '') . (string)$r['ende'], 'used' => (int)$r['used'], 'fehler' => (string)$r['fehler'], 'art' => (string)$r['art']];
}
function mwh_list(int $uid, bool $open): array {
    return array_values(array_map('mwh_view', array_filter(mwh_rows($uid), fn($r) => $open || $r['bereich'] === 'sfw')));
}
/** Adresse entschlüsseln → zerlegt oder null */
function mwh_target(array $r): ?array {
    $plain = crypto_decrypt('medien_webhook', (string)$r['adresse']);
    return is_string($plain) ? mwh_adapter((string)$r['art'])?->laden($plain) : null;
}

function mwh_clean(string $s, int $max): string {
    return mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f\p{Cf}]+/u', ' ', mb_scrub($s, 'UTF-8'))), 0, $max);
}

/** Anlegen (id leer) oder bearbeiten. Adresse leer beim Bearbeiten = behalten. */
function mwh_save(array $u, array $in, bool $open): array {
    $uid = (int)$u['id'];
    $id = (int)($in['id'] ?? 0);
    $old = $id > 0 ? mwh_need($uid, $id, $open) : null;
    $name = mwh_clean((string)($in['name'] ?? ''), 60);
    if ($name === '') throw new NsfwError('Bitte einen Namen eintragen.');
    $art = $old !== null ? (string)$old['art'] : (string)($in['art'] ?? 'discord');   // die Art eines Eintrags ändert sich nie
    $ad = mwh_adapter($art);
    if ($ad === null || ($art === 'chat' && !ma_allowed($u))) throw new NsfwError('Unbekannte Zielart.');
    $area = (string)($in['bereich'] ?? 'sfw');
    if ($area !== 'sfw' && !($area === 'nsfw' && $open && $art === 'discord')) throw new NsfwError('Unbekannter Bereich.');
    $sender = $art === 'discord' || $art === 'web' ? mwh_clean((string)($in['absender'] ?? ''), 80) : '';
    if ($art === 'discord' && $sender !== '' && preg_match('/discord|clyde|```|^(everyone|here)$|[@#:]/iu', $sender)) throw new NsfwError('Diesen Absendernamen lässt Discord nicht zu.');
    if (!mwh_text_ok($sender)) throw new NsfwError(MWH_BAD_SENDER);
    mwh_probe($uid);
    $active = !empty($in['aktiv']) ? 1 : 0;
    $z = $ad->eingabe($in, $old !== null ? mwh_target($old) : null);
    if ($old === null && $z === null) throw new NsfwError($art === 'discord' ? 'Bitte die Webhook-Adresse eintragen.' : 'Bitte das Ziel vollständig eintragen.');
    // einmalige ausdrückliche Bestätigung je neuem Ziel im 18+-Bereich (mit Zeitpunkt gespeichert)
    $confirm = $area === 'nsfw' && ($old === null || $z !== null || $old['bereich'] !== 'nsfw' || (int)$old['alter_ok'] === 0);
    if ($confirm && empty($in['alter_ok'])) throw new NsfwError('Bitte bestätigen: Der Kanal ist altersbeschränkt und nur geprüfte Erwachsene haben Zugriff.');
    $set = ['name' => $name, 'bereich' => $area, 'absender' => $sender, 'aktiv' => $active, 'updated' => mwh_now()];
    if ($confirm) $set += ['alter_ok' => mwh_now(), 'fehler' => '']; elseif ($area !== 'nsfw') $set['alter_ok'] = 0;
    if ($z !== null) {
        foreach (mwh_rows($uid) as $r) if ((int)$r['id'] !== $id && hash_equals((string)$r['ziel'], mwh_ziel_hash($z))) throw new NsfwError('Diese Adresse lässt sich nicht eintragen.');
    } elseif ($active && $old !== null && (int)$old['aktiv'] === 0) $set['fehler'] = '';
    if ($art !== 'discord' && $z !== null) {
        $info = $ad->info($z);
        if ($info['st'] === 'weg') throw new NsfwError($ad->name() . ' kennt dieses Ziel nicht (bitte Angaben prüfen).');
        $set += ['ende' => $info['maske']];
    }
    if ($art === 'discord' && ($z !== null || $confirm)) {
        $check = $z ?? mwh_target($old);
        if ($check !== null) {
            $info = $ad->info($check);
            if ($info['st'] === 'weg') throw new NsfwError('Discord kennt diesen Webhook nicht.');
            // prüfbar und nicht altersbeschränkt: schon beim Speichern ablehnen
            if ($area === 'nsfw' && mwh_age_check($check, ['channel_id' => '', 'guild_id' => ''], $info) === 'nein') throw new NsfwError('Der Kanal ist nicht altersbeschränkt.');
            // 18+-Ziel nur, wenn Discord den Kanal nennt – sonst ließen sich Alter und Kanalwechsel nie prüfen
            if ($area === 'nsfw' && $info['channel'] === '') throw new NsfwError('Discord nennt den Kanal gerade nicht – bitte später noch einmal speichern.');
            $ref = $info['channel'] !== '' ? $info['channel'] : $check['id'];
            if ($z !== null) $set += ['channel_id' => $info['channel'], 'guild_id' => $info['guild'], 'ende' => substr($ref, -4)];
            elseif ($info['channel'] !== '') $set += ['channel_id' => $info['channel'], 'guild_id' => $info['guild'], 'ende' => substr($ref, -4)];
        }
    }
    if ($z !== null) {
        $hash = mwh_ziel_hash($z);
        $set += ['adresse' => crypto_encrypt('medien_webhook', $ad->speichern($z)), 'wid' => $art === 'discord' ? $z['id'] : $art[0] . substr($hash, 0, 30), 'ziel' => $hash, 'fehler' => ''];
    }
    if ($old === null) $set['art'] = $art;
    $moved = $old !== null && ($old['bereich'] !== $area || ($z !== null && !hash_equals((string)$old['ziel'], mwh_ziel_hash($z))));
    if ($moved) $set['fehler'] = '';   // Hinweise aus dem alten Bereich nie weiter anzeigen
    $db = site_db();
    if ($old === null) {
        $rows = mwh_rows($uid);
        if (count($rows) >= MWH_MAX) throw new NsfwError('Die Liste ist voll – bitte erst einen Eintrag löschen.');
        $set += ['user_id' => $uid, 'created' => mwh_now(), 'pos' => $rows ? max(array_map(fn($r) => (int)$r['pos'], $rows)) + 1 : 1];
        $db->prepare('INSERT INTO mwh_hooks (' . implode(', ', array_keys($set)) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')')->execute(array_values($set));
    } else {
        $db->prepare('UPDATE mwh_hooks SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($set))) . ' WHERE id = ? AND user_id = ?')->execute([...array_values($set), $id, $uid]);
    }
    if ($moved) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$id, $uid], MWH_CHANGED); mwh_close_jobs(); }
    mwh_protocol($u, $old === null ? 'Webhook angelegt' : 'Webhook geändert', $name, $area === 'nsfw' || ($old !== null && $old['bereich'] === 'nsfw'));
    return ['msg' => 'Gespeichert.', 'hooks' => mwh_list($uid, $open)];
}

function mwh_delete(array $u, int $id, bool $open): array {
    $uid = (int)$u['id'];
    $r = mwh_need($uid, $id, $open);
    mwh_cancel_items('hook_id = ? AND user_id = ?', [$id, $uid], 'Webhook gelöscht.');
    site_db()->prepare('DELETE FROM mwh_hooks WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    mwh_protocol($u, 'Webhook gelöscht', (string)$r['name'], $r['bereich'] === 'nsfw');
    return ['msg' => 'Gelöscht.', 'hooks' => mwh_list($uid, $open)];
}

/** eine Stelle nach oben/unten (nur unter den sichtbaren Einträgen) */
function mwh_move(int $uid, int $id, int $dir, bool $open): array {
    mwh_need($uid, $id, $open);
    $all = mwh_rows($uid);
    $vis = array_values(array_filter($all, fn($r) => $open || $r['bereich'] === 'sfw'));
    $i = array_search($id, array_map(fn($r) => (int)$r['id'], $vis), true);
    $j = $i + ($dir < 0 ? -1 : 1);
    if ($i !== false && isset($vis[$j])) {
        $ids = array_map(fn($r) => (int)$r['id'], $all);
        $a = array_search($id, $ids, true); $b = array_search((int)$vis[$j]['id'], $ids, true);
        [$ids[$a], $ids[$b]] = [$ids[$b], $ids[$a]];
        $q = site_db()->prepare('UPDATE mwh_hooks SET pos = ? WHERE id = ? AND user_id = ?');
        foreach ($ids as $p => $x) $q->execute([$p + 1, $x, $uid]);
    }
    return ['hooks' => mwh_list($uid, $open)];
}

// ---------------------------------------------------------------- Belege

function mwh_sign(array $pl): string {
    $b = ma_b64((string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $b . '.' . substr(hash_hmac('sha256', 'medien-webhook-v1|' . $b, nsfw_proxy_secret()), 0, 40);
}
/** → Inhalt eines gültigen, frischen Belegs DIESES Kontos oder null */
function mwh_verify(string $token, int $uid): ?array {
    [$b, $s] = explode('.', $token, 2) + [1 => ''];
    if (strlen($token) > 12000 || !hash_equals(substr(hash_hmac('sha256', 'medien-webhook-v1|' . $b, nsfw_proxy_secret()), 0, 40), $s)) return null;
    $pl = json_decode((string)base64_decode(strtr($b, '-_', '+/')), true);
    if (!is_array($pl) || $uid <= 0 || ($pl['b'] ?? 0) !== $uid || !isset(MWH_SOURCES[$pl['q'] ?? '']) || !is_string($pl['i'] ?? null) || !is_int($pl['s'] ?? null) || !is_int($pl['z'] ?? null)) return null;
    if ($pl['q'] === 'tg' && !preg_match('/^[cg][0-9]{1,19}_[1-9][0-9]{0,9}$/D', $pl['i'])) return null;
    return mwh_now() - $pl['z'] <= MWH_TOKEN_TTL && $pl['z'] <= mwh_now() + 300 ? $pl : null;
}

/**
 * Beleg für einen Beitrag, den der Server gerade selbst ausgegeben hat. $fresh = frisch von der Quelle durch den Filter; sonst stammen die
 * Angaben aus gespeicherten Daten des Browsers (Favoriten): dann nur Quellen, die beim Senden frisch abgefragt werden – „sfw“ höchstens bei
 * gültiger Server-Signatur (die Schlagwörter sind davon nicht gedeckt, darum nie ohne neue Abfrage).
 */
function mwh_issue(array $p, int $uid, bool $fresh): ?array {
    $q = (string)($p['provider'] ?? '');
    $id = (string)($p['id'] ?? '');
    $kind = MWH_SOURCES[$q] ?? null;
    if ($kind === null || $kind === 'kanal' || $id === '' || !empty($p['video'])) return null;   // Kanal-Quelle: nur mwh_issue_tg
    $ext = strtolower((string)($p['ext'] ?? ''));
    if ($ext === '') $ext = ma_ext_of((string)($p['url'] ?? ''), '');
    if (!in_array($ext, MWH_EXT, true) || ($kind === 'booru' && !preg_match('/^\d{1,12}$/D', $id)) || (!$fresh && $kind !== 'booru')) return null;
    if ($kind === 'box' && !mwh_box_owner($uid)) return null;   // eigene Dateien: nur die Besitzerin
    $signed = is_string($p['sig'] ?? null) && $p['sig'] !== '' && hash_equals(medien_sfw_sig($p), $p['sig']);
    $sfw = 0;
    if (($fresh || $signed) && $kind !== 'box') {
        $old = $GLOBALS['__nsfw_owner_free'] ?? null;
        $GLOBALS['__nsfw_owner_free'] = false;
        $sfw = medien_sfw_ok($p) ? 1 : 0;
        $GLOBALS['__nsfw_owner_free'] = $old;
    }
    // waifu.im/waifu.pics: nur als frisch geprüftes SFW-Bild (waifu.pics zusätzlich nur aus den SFW-Kategorien)
    if ($kind === 'beleg' && ($sfw !== 1 || !mwh_beleg_ok($q, (array)($p['tags'] ?? [])))) return null;
    $pl = ['b' => $uid, 'z' => mwh_now(), 'q' => $q, 'i' => $id, 's' => $sfw];
    if ($kind === 'beleg') $pl += ['u' => (string)($p['url'] ?? ''), 'g' => array_slice(array_values(array_map('strval', (array)($p['tags'] ?? []))), 0, 80), 't' => mb_substr((string)($p['title'] ?? ''), 0, 200),
        'r' => (string)($p['rating'] ?? 'e'), 'a' => array_slice(array_values(array_map('strval', (array)($p['artists'] ?? []))), 0, 5), 'p' => (string)($p['page'] ?? '')];
    return ['wh' => mwh_sign($pl), 'whs' => $sfw] + ($kind === 'beleg' ? ['whx' => 1] : []);
}
/** Beleg für ein Bild der Kanal-Quelle (nur für die Besitzerin aufrufen): Verweis, Konto, Zeit, Stufe ($sfw = Kanal ist „sfw“) */
function mwh_issue_tg(string $ref, bool $sfw, int $uid): array {
    $s = $sfw ? 1 : 0;
    return ['wh' => mwh_sign(['b' => $uid, 'z' => mwh_now(), 'q' => 'tg', 'i' => $ref, 's' => $s]), 'whs' => $s];
}
/** Filter für einen Beitrag der Kanal-Quelle beim Verschicken: alle Texte streng, Sperrliste ohne Ausnahme für die Besitzerin */
function mwh_kanal_ok(array $b, string $titel): bool {
    $texte = array_merge([$titel, (string)($b['kanal'] ?? ''), (string)($b['name'] ?? ''), (string)($b['text'] ?? '')], array_values(array_filter((array)($b['pruef'] ?? []), 'is_string')));
    foreach (array_unique($texte) as $s) if (!mwh_text_ok($s)) return false;
    preg_match_all('/#([\p{L}\p{M}\p{N}_]+)/u', implode(' ', $texte), $m);
    $old = $GLOBALS['__nsfw_owner_free'] ?? null;
    $GLOBALS['__nsfw_owner_free'] = false;
    $tags = array_map('nsfw_norm_tag', $m[1]);
    $ok = nsfw_allowed(['tags' => $tags, 'title' => (string)($b['text'] ?? '') . ' ' . (string)($b['name'] ?? ''), 'rating' => 'e'], 'all')
        && !array_intersect($tags, array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST));
    $GLOBALS['__nsfw_owner_free'] = $old;
    return $ok;
}
/** Kanal-Bild JETZT prüfen (Konto, Tor, Kanalstufe, Beitrag, Filter, unveränderte Fassung) → Angaben · wirft MtgSkip bzw. MwhChanged */
function mwh_kanal_check(int $uid, bool $adult, array $pl, bool $frisch = false): array {
    require_once __DIR__ . '/medien_tg.php';
    $cur = mtg_current($uid, $adult, (string)($pl['i'] ?? ''), $frisch);
    if (!str_starts_with((string)$cur['info']['mime'], 'image/')) throw new MtgSkip('Keine Bilddatei – nur Bilder, GIF und WebP.');
    if (!mwh_kanal_ok($cur['info'], $cur['titel'])) throw new MtgSkip(MWH_GONE);
    if (isset($pl['v']) && $pl['v'] !== mtg_version($cur['info'])) throw new MwhChanged(MWH_FILE_CHANGED);
    return $cur['info'];
}
function mwh_box_owner(int $uid): bool {
    $u = user_load($uid);
    return $u !== null && ma_allowed($u);
}
function mwh_beleg_ok(string $q, array $tags): bool {
    $tags = array_values(array_filter($tags, 'is_string'));
    if (!$tags) return false;
    return $q !== 'waifupics' || !array_diff($tags, MEDIEN_SFW_CATS['waifupics']);
}

/** Antwort einer Suche ($fresh) bzw. der Favoriten um die Belege ergänzen (nur mit Recht aufgerufen) */
function mwh_annotate(array $posts, int $uid, bool $fresh): array {
    foreach ($posts as &$p) {
        if (!is_array($p)) continue;
        unset($p['wh'], $p['whs'], $p['whx']);
        if ($x = mwh_issue($p, $uid, $fresh)) $p += $x;
    }
    unset($p);
    return $posts;
}

// ---------------------------------------------------------------- Einreihen

function mwh_lock(string $name, bool $wait) {
    $d = DATA_DIR . '/medien-webhook';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    $h = fopen($d . '/' . $name . '.lock', 'c');
    if ($h && flock($h, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) return $h;
    if ($h) fclose($h);
    return null;
}

/** verbrauchte Bild-Sendungen in 24 Stunden: jeder Versuch zählt, Wartendes ist vorgemerkt ($waiting = false: nur die Versuche) */
function mwh_sent_today(int $uid, bool $waiting = true): int {
    $since = mwh_now() - 86400;
    $q = site_db()->prepare('SELECT COALESCE(SUM(anlauf' . ($waiting ? " + CASE WHEN status IN ('neu', 'warten') THEN 1 ELSE 0 END" : '') . '), 0) FROM mwh_items WHERE user_id = ? AND (created > ? OR zuletzt > ?)');
    $q->execute([$uid, $since, $since]);
    return (int)$q->fetchColumn();
}

/** $in: tokens (JSON), hooks (JSON [id]), text, quelle, spoiler, einmal (Wert je Dialog) → ['job' => id, 'msg'] */
function mwh_enqueue(array $u, array $in, bool $open): array {
    $uid = (int)$u['id'];
    if (nx_panic_on()) throw new NsfwError('Gerade ist der Versand gesperrt.');
    $once = preg_match('/^[a-f0-9]{32}$/D', (string)($in['einmal'] ?? '')) ? (string)$in['einmal'] : '';
    $tokens = json_decode((string)($in['tokens'] ?? '[]'), true);
    $ids = json_decode((string)($in['hooks'] ?? '[]'), true);
    if (!is_array($tokens) || !$tokens || !is_array($ids) || !$ids) throw new NsfwError('Bitte Bilder und mindestens einen Webhook auswählen.');
    if (count($tokens) > MWH_SELECT) throw new NsfwError('Höchstens ' . MWH_SELECT . ' Bilder auf einmal.');
    $imgs = [];
    foreach ($tokens as $t) {
        $pl = is_string($t) ? mwh_verify($t, $uid) : null;
        if ($pl === null) throw new NsfwError('Ein Bild ist veraltet oder ungültig – bitte die Liste neu laden.');
        $imgs[$pl['q'] . ':' . $pl['i']] = $pl;
    }
    $hooks = [];
    foreach (array_unique(array_map('intval', array_filter($ids, 'is_scalar'))) as $id) {
        $h = mwh_need($uid, $id, $open);
        if ((int)$h['aktiv'] !== 1) throw new NsfwError('„' . $h['name'] . '“ ist ausgeschaltet.');
        if (mwh_adapter((string)$h['art']) === null || !mwh_art_ok($h, $u)) throw new NsfwError('Unbekannter Webhook.');
        if (!mwh_text_ok((string)$h['absender'])) throw new NsfwError(MWH_BAD_SENDER);
        $hooks[] = $h;
    }
    if (!$hooks) throw new NsfwError('Unbekannter Webhook.');
    $restricted = array_filter($imgs, fn($p) => $p['s'] !== 1);
    $adultHook = (bool)array_filter($hooks, fn($h) => $h['bereich'] === 'nsfw');
    if ($restricted && array_filter($hooks, fn($h) => $h['bereich'] !== 'nsfw')) throw new NsfwError('Nicht für SFW-Webhooks geeignete Bilder: ' . count($restricted));
    if ($adultHook && array_filter($imgs, fn($p) => MWH_SOURCES[$p['q']] === 'beleg')) throw new NsfwError('Bilder von waifu.im und waifu.pics gehen nur an SFW-Webhooks.');
    $own = array_filter($imgs, fn($p) => MWH_SOURCES[$p['q']] === 'box');
    if ($own && !ma_allowed($u)) throw new NsfwError('Dateien aus dem eigenen Speicher kann nur die Besitzerin senden.');
    if (count($own) > MWH_BOX_MAX) throw new NsfwError('Höchstens ' . MWH_BOX_MAX . ' Dateien aus dem eigenen Speicher auf einmal.');
    $kanal = array_filter($imgs, fn($p) => MWH_SOURCES[$p['q']] === 'kanal');
    if ($kanal && !ma_allowed($u)) throw new NsfwError('Unbekannte Aktion.');
    if (count($own) + count($kanal) > MWH_BOX_MAX) throw new NsfwError('Höchstens ' . MWH_BOX_MAX . ' Bilder mit Bestätigung auf einmal.');
    $pics = [];   // Vorschauen für die Bestätigung
    foreach ($kanal as $k => $p) {
        require_once __DIR__ . '/medien_tg.php';
        try { $info = mwh_kanal_check($uid, $p['s'] !== 1, $p); }
        catch (MtgSkip $e) { throw new NsfwError($e->getMessage()); }
        $imgs[$k]['v'] = mtg_version($info);
        $pics[] = ['id' => (string)$p['i'], 'name' => 'Bild ' . (count($pics) + 1), 'bild' => 'medien.php?tg=' . rawurlencode((string)$p['i']) . '&k=' . (!empty($info['vorschau']) ? 't' : 'v')];
    }
    $ask = $own || $kanal;
    if ($own) {   // Fassung der Datei am Eintrag festhalten; fehlt sie, wird nichts eingereiht
        require_once __DIR__ . '/medien_box.php';
        require_once __DIR__ . '/medien_box_bild.php';
        foreach ($own as $k => $p) {
            $r = mbx_item((string)$p['i']);
            if (!$r || $r['kind'] === 'video') throw new NsfwError(MWH_FILE_CHANGED);
            $imgs[$k]['v'] = $own[$k]['v'] = mbx_ver($r);
            $t = mbx_cache_file($r, 't');
            if (!is_file($t . '.sha')) @unlink($t);   // alte Vorschau ohne Prüfsumme: neu erzeugen lassen
        }
    }
    $text = mb_substr(trim(str_replace("\r", '', mb_scrub((string)($in['text'] ?? ''), 'UTF-8'))), 0, MWH_TEXT + 1);
    if (mb_strlen($text) > MWH_TEXT) throw new NsfwError('Der Text ist zu lang (höchstens ' . MWH_TEXT . ' Zeichen).');
    if (!mwh_text_ok($text)) throw new NsfwError(MWH_BAD_TEXT);
    foreach ($hooks as $h) {
        $g = mwh_adapter((string)$h['art'])->grenzen();
        if (mb_strlen($text) > $g['text']) throw new NsfwError('Der Text ist für „' . $h['name'] . '“ zu lang (höchstens ' . $g['text'] . ' Zeichen).');
        if (!empty($in['spoiler']) && !$g['spoiler']) throw new NsfwError('Als Spoiler geht bei GhostChat nicht – bitte den Haken entfernen oder GhostChat abwählen.');
        if ($h['art'] === 'chat' && $text !== '' && ca_text_adult($text)) throw new NsfwError(MWH_BAD_TEXT);
    }
    $lock = mwh_lock('u' . $uid, true);
    try {
        $db = site_db();
        if ($once !== '') {   // Doppelklick / wiederholte Anfrage desselben Dialogs
            $q = $db->prepare('SELECT id FROM mwh_jobs WHERE user_id = ? AND einmal = ?');
            $q->execute([$uid, $once]);
            $had = (int)$q->fetchColumn(); $q->closeCursor();
            if ($had) return ['job' => $had, 'msg' => 'Schon eingereiht.'];
        }
        $n = count($imgs) * count($hooks);
        if (mwh_sent_today($uid) + $n > MWH_DAY) throw new NsfwError('Höchstens ' . MWH_DAY . ' Bilder am Tag.');
        $adult = (bool)$restricted || $adultHook;
        $code = $ask ? bin2hex(random_bytes(16)) : '';   // eigene Dateien und Kanal-Bilder: erst nach der Bestätigung für genau diesen Auftrag
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO mwh_jobs (user_id, nsfw, nachricht, quelle, spoiler, hinweis, einmal, bestaetig, status, created) VALUES (?, ?, ?, ?, ?, '', ?, ?, 'offen', ?)")
                ->execute([$uid, $adult ? 1 : 0, $text, !empty($in['quelle']) ? 1 : 0, !empty($in['spoiler']) ? 1 : 0, $once, $code === '' ? '' : hash('sha256', $code), mwh_now()]);
            $job = (int)$db->lastInsertId();
            $ins = $db->prepare("INSERT INTO mwh_items (job_id, user_id, hook_id, nsfw, bereich, ziel, daten, status, fehler, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', ?)");
            foreach ($hooks as $h) foreach ($imgs as $pl)
                $ins->execute([$job, $uid, (int)$h['id'], $h['bereich'] === 'nsfw' || $pl['s'] !== 1 ? 1 : 0, (string)$h['bereich'], (string)$h['ziel'],
                    (string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $ask ? 'warten' : 'neu', mwh_now()]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    } finally { if ($lock) fclose($lock); }
    if (!$ask) return ['job' => $job, 'msg' => 'Eingereiht: ' . $n];
    $files = [];
    if ($own) require_once __DIR__ . '/medien_box.php';
    foreach ($own as $p) { $r = mbx_item((string)$p['i']); $files[] = ['id' => (string)$p['i'], 'name' => $r ? (string)$r['name'] : '', 'bild' => 'medien.php?box=' . rawurlencode((string)$p['i']) . '&k=t']; }
    $text = !$kanal ? MWH_CONFIRM : ($own ? MWH_CONFIRM_MIX : ($adult ? MWH_CONFIRM_KANAL18 : MWH_CONFIRM_KANAL));
    return ['job' => $job, 'msg' => 'Bitte bestätigen.', 'bestaetigen' => ['job' => $job, 'code' => $code, 'text' => $text, 'dateien' => array_merge($files, $pics)]];
}

/** Bestätigung der Besitzerin für genau diesen Auftrag und seine Dateien: einmalig, serverseitig gebunden, im Protokoll */
function mwh_confirm(array $u, int $job, string $code, bool $ticked, bool $open): array {
    $uid = (int)$u['id'];
    $db = site_db();
    // nur ein reiner SFW-Auftrag (Kanal-Bilder) lässt sich ohne offenes 18+-Tor bestätigen
    $q = $db->prepare('SELECT nsfw FROM mwh_jobs WHERE id = ? AND user_id = ?');
    $q->execute([$job, $uid]);
    $x = $q->fetchColumn(); $q->closeCursor();
    $adult = $x === false || (int)$x === 1;
    if (!ma_allowed($u) || ($adult && (!$open || !mwh_gate18($u)))) throw new NsfwError('Unbekannte Aktion.');
    if (nx_panic_on()) throw new NsfwError('Gerade ist der Versand gesperrt.');
    if (!$ticked) throw new NsfwError('Bitte zuerst den Haken setzen.');
    $q = $db->prepare("UPDATE mwh_jobs SET bestaetig = '' WHERE id = ? AND user_id = ? AND status = 'offen' AND bestaetig = ? AND created > ?");
    $q->execute([$job, $uid, hash('sha256', $code), mwh_now() - MWH_CONFIRM_TTL]);
    if ($code === '' || $q->rowCount() !== 1) throw new NsfwError('Diese Bestätigung ist nicht mehr gültig – bitte neu auswählen.');
    // jede Datei muss noch die eingereihte Fassung sein; die Prüfsumme stammt aus der Datei, aus der die Vorschau entstand
    require_once __DIR__ . '/medien_box.php';
    require_once __DIR__ . '/medien_box_bild.php';
    $q = $db->prepare("SELECT id, daten FROM mwh_items WHERE job_id = ? AND user_id = ? AND status = 'warten'");
    $q->execute([$job, $uid]);
    $ids = []; $ok = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pl = json_decode((string)$row['daten'], true);
        if (!is_array($pl)) $pl = [];
        if (($pl['q'] ?? '') === 'eigen') {
            $r = mbx_item((string)($pl['i'] ?? ''));
            $same = $r && mbx_ver($r) === ($pl['v'] ?? '');
            $sha = $same ? (string)@file_get_contents(mbx_cache_file($r, 't') . '.sha') : '';
            if (strlen($sha) !== 64) {
                $why = $same ? MWH_NO_PREVIEW : MWH_FILE_CHANGED;
                mwh_cancel_items('job_id = ? AND user_id = ?', [$job, $uid], $why);
                mwh_close_jobs();
                throw new NsfwError($why);
            }
            $pl['h'] = $sha;
            $ids[(string)$pl['i']] = true;
        } elseif (($pl['q'] ?? '') === 'tg') {
            require_once __DIR__ . '/medien_tg.php';
            try { mwh_kanal_check($uid, (int)($pl['s'] ?? 0) !== 1, $pl); }
            catch (MtgSkip | MwhChanged $e) {
                mwh_cancel_items('job_id = ? AND user_id = ?', [$job, $uid], $e->getMessage());
                mwh_close_jobs();
                throw new NsfwError($e->getMessage());
            }
            $kanal = ($kanal ?? 0) + 1;
        }
        $ok[(int)$row['id']] = (string)json_encode($pl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $set = $db->prepare("UPDATE mwh_items SET status = 'neu', frei = 1, daten = ? WHERE id = ? AND status = 'warten'");
    foreach ($ok as $id => $d) $set->execute([$d, $id]);
    mwh_protocol($u, $ids ? 'Dateien aus der Ablage bestätigt' : 'Bilder bestätigt',
        'Auftrag ' . $job . ($ids ? ' · Kennungen: ' . implode(', ', array_keys($ids)) : '') . (empty($kanal) ? '' : ' · weitere Bilder: ' . $kanal), $adult);
    return ['msg' => 'Eingereiht: ' . (count($ids) + ($kanal ?? 0))];
}

/** „Noch einmal senden“: nur ausdrücklich, nur Einträge mit unklarem Ausgang eines eigenen Auftrags */
function mwh_retry(int $uid, int $job, bool $open): array {
    if (nx_panic_on()) throw new NsfwError('Gerade ist der Versand gesperrt.');
    $db = site_db();
    $q = $db->prepare('SELECT nsfw FROM mwh_jobs WHERE id = ? AND user_id = ?');
    $q->execute([$job, $uid]);
    $adult = $q->fetchColumn(); $q->closeCursor();
    if ($adult === false || ((int)$adult === 1 && !$open)) throw new NsfwError('Unbekannter Auftrag.');
    $lock = mwh_lock('u' . $uid, true);
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM mwh_items WHERE job_id = ? AND user_id = ? AND status = 'unklar' AND daten <> '' AND created > ?");
        $q->execute([$job, $uid, mwh_now() - MWH_WAIT]);
        $n = (int)$q->fetchColumn(); $q->closeCursor();
        if (!$n) throw new NsfwError('Nichts zum erneuten Senden (nach 24 Stunden bitte neu auswählen).');
        if (mwh_sent_today($uid) + $n > MWH_DAY) throw new NsfwError('Höchstens ' . MWH_DAY . ' Bilder am Tag.');
        $db->prepare("UPDATE mwh_items SET status = 'neu', versuche = 0, ab = 0, fehler = '' WHERE job_id = ? AND user_id = ? AND status = 'unklar' AND daten <> '' AND created > ?")->execute([$job, $uid, mwh_now() - MWH_WAIT]);
        $db->prepare("UPDATE mwh_jobs SET status = 'offen', done = 0 WHERE id = ? AND user_id = ?")->execute([$job, $uid]);
    } finally { if ($lock) fclose($lock); }
    return ['msg' => 'Eingereiht: ' . $n];
}

// ---------------------------------------------------------------- Abbrechen

/** wartende Einträge beenden */
function mwh_cancel_items(string $where, array $args, string $why): void {
    // an GhostChat Abgegebenes zurückholen, solange der Server es noch nicht genommen hat (sonst folgt sein Ergebnis)
    $q = site_db()->prepare("SELECT DISTINCT ref FROM mwh_items WHERE status = 'abgegeben' AND " . $where);
    $q->execute($args);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ref) {
        $auftrag = explode(':', (string)$ref)[0];
        if (mwh_chat_zurueck($auftrag))
            site_db()->prepare("UPDATE mwh_items SET status = 'abbruch', fehler = ?, done = ?, daten = '', frei = 0, anlauf = anlauf - 1 WHERE status = 'abgegeben' AND ref LIKE ?")->execute([$why, mwh_now(), $auftrag . ':%']);
    }
    site_db()->prepare("UPDATE mwh_items SET status = 'abbruch', fehler = ?, done = ?, daten = '', frei = 0 WHERE status IN ('neu', 'warten') AND " . $where)->execute([$why, mwh_now(), ...$args]);
}
/** alles Wartende eines Kontos (Recht entzogen) */
function mwh_stop_user(int $uid, string $why = 'Recht entzogen.'): void {
    mwh_cancel_items('user_id = ?', [$uid], $why);
    mwh_close_jobs();
}
/** Kontolöschung: nur die eigenen Einträge beenden (und Abgelegtes zurückholen) – die Zeilen löscht danach der Tabellen-Schritt */
function mwh_delete_user(int $uid): void { mwh_cancel_items('user_id = ?', [$uid], 'Konto gelöscht.'); }
/** Not-Aus: alles Wartende aller Konten */
function mwh_stop_all(string $why = 'Not-Aus.'): void {
    mwh_cancel_items('1 = 1', [], $why);
    mwh_close_jobs();
}
function mwh_cancel(int $uid, int $job): array {
    // Grund für die Anzeige: offene Bestätigung geschlossen oder selbst abgebrochen
    $w = site_db()->prepare("SELECT COUNT(*) FROM mwh_items WHERE job_id = ? AND user_id = ? AND status = 'warten'");
    $w->execute([$job, $uid]);
    $why = (int)$w->fetchColumn() > 0 ? 'Bestätigung geschlossen – nichts gesendet.' : 'Von dir abgebrochen.';
    $w->closeCursor();
    $q = site_db()->prepare("UPDATE mwh_jobs SET status = 'abgebrochen', done = ?, nachricht = '' WHERE id = ? AND user_id = ? AND status = 'offen'");
    $q->execute([mwh_now(), $job, $uid]);
    mwh_cancel_items('job_id = ? AND user_id = ?', [$job, $uid], $why);
    return ['msg' => 'Abgebrochen.'];
}
/** fertige Aufträge schließen; der Text bleibt nur, solange „Noch einmal senden“ möglich ist */
function mwh_close_jobs(): void {
    $db = site_db();
    $db->prepare("UPDATE mwh_jobs SET status = 'fertig', done = ? WHERE status = 'offen' AND NOT EXISTS (SELECT 1 FROM mwh_items i WHERE i.job_id = mwh_jobs.id AND i.status IN ('neu', 'sendet', 'warten', 'abgegeben'))")->execute([mwh_now()]);
    $db->exec("UPDATE mwh_jobs SET nachricht = '' WHERE status <> 'offen' AND nachricht <> '' AND NOT EXISTS (SELECT 1 FROM mwh_items i WHERE i.job_id = mwh_jobs.id AND i.status = 'unklar' AND i.daten <> '')");
}

// ---------------------------------------------------------------- Bild holen und vorbereiten

/** Beitrag frisch bei der Quelle abfragen oder null. Alle Filter der Quelle gelten, auch die Blacklist (auch für die Besitzerin). */
function mwh_refetch(string $q, string $id): ?array {
    $r = nsfw_search($q, 'id:' . $id, 'all', 'new', 1, 5);
    foreach ($r['posts'] as $p) if ((string)$p['id'] === $id && $p['provider'] === $q) return $p;
    return null;
}

/** Schlagwörter vorhanden und lesbar? Sonst ist der Beitrag nicht prüfbar. */
function mwh_tags_ok(array $p): bool {
    $t = $p['tags'] ?? null;
    if (!is_array($t) || !$t || !empty($p['tx'])) return false;
    foreach ($t as $x) if (!is_string($x) || trim($x, " _\t") === '' || strcasecmp($x, 'array') === 0) return false;
    return true;
}
/** Minderjährigenschutz + Sperrliste – nie abschaltbar, auch nicht für die Besitzerin */
function mwh_clean_post(array $p): bool {
    if (!mwh_tags_ok($p)) return false;
    $tags = array_map('nsfw_norm_tag', $p['tags']);
    $post = ['tags' => $tags, 'title' => (string)($p['title'] ?? ''), 'rating' => (string)($p['rating'] ?? 'e')];
    if (!nsfw_allowed($post, 'all') || array_intersect($tags, array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST))) return false;
    foreach ($tags as $t) if (nsfw_minor_tag($t)) return false;
    return mwh_text_ok($post['title']) && mwh_text_ok(implode(' | ', array_filter((array)($p['artists'] ?? []), 'is_string')));
}

/** Bild vom Server der Quelle (nur feste Rechner, auch bei Weiterleitungen) */
function mwh_download(string $url, string $q, bool $sfw): string {
    if (!ma_url_ok($url, $sfw ? 'sfw' : 'nsfw', $q)) throw new MwhSkip('Diese Bild-Adresse ist nicht erlaubt.');
    [$referer] = nsfw_image_rules($url, MWH_SOURCE_MAX);
    $r = net_fetch($url, ['schemes' => ['https'], 'ports' => [443], 'redirects' => 2, 'connect' => 8, 'timeout' => 40, 'max' => MWH_SOURCE_MAX, 'agent' => nsfw_user_agent(),
        'host_ok' => fn(string $h): bool => ma_host_ok($h, $sfw ? 'sfw' : 'nsfw', $q),
        'headers' => array_values(array_filter(['Accept: image/*', $referer !== '' ? 'Referer: ' . $referer : '']))]);
    if ((string)$r['error'] === 'Antwort zu groß.') throw new MwhSkip('Das Original ist zu groß.');
    if ((int)$r['code'] === 404 || (int)$r['code'] === 410) throw new MwhSkip(MWH_GONE);
    if ((int)$r['code'] !== 200 || (string)$r['body'] === '') throw new MwhSkip('Das Bild ließ sich gerade nicht laden.', true);
    return (string)$r['body'];
}

/** bewegt? nur laut Kopf (VP8X-Merker „Animation“) – nicht irgendwo im Inhalt */
function mwh_webp_anim(string $d): bool {
    return strlen($d) > 21 && substr($d, 0, 4) === 'RIFF' && substr($d, 8, 8) === 'WEBPVP8X' && (ord($d[20]) & 0x02) !== 0;
}
/** RIFF-Abschnitte lesen und nur bekannte behalten (ANMF-Rahmen auch innen) oder null */
function mwh_riff_keep(string $d, array $keep): ?string {
    $out = ''; $i = 0; $n = strlen($d);
    while ($i + 8 <= $n) {
        $type = substr($d, $i, 4);
        $len = unpack('V', substr($d, $i + 4, 4))[1];
        if ($i + 8 + $len > $n) return null;
        if (in_array($type, $keep, true)) {
            $body = substr($d, $i + 8, $len);
            if ($type === 'VP8X' && $len >= 1) $body[0] = chr(ord($body[0]) & ~0x0c);   // Merker EXIF/XMP aus
            if ($type === 'ANMF') {
                $inner = $len >= 16 ? mwh_riff_keep(substr($body, 16), ['ALPH', 'VP8 ', 'VP8L']) : null;
                if ($inner === null) return null;
                $body = substr($body, 0, 16) . $inner;
            }
            $out .= $type . pack('V', strlen($body)) . $body . (strlen($body) & 1 ? "\0" : '');
        }
        $i += 8 + $len + ($len & 1);
    }
    return $out;
}
/** bewegtes WebP ohne Metadaten und fremde Abschnitte (https://developers.google.com/speed/webp/docs/riff_container) */
function mwh_webp_strip(string $d): ?string {
    if (strlen($d) < 12 || substr($d, 0, 4) !== 'RIFF' || substr($d, 8, 4) !== 'WEBP') return null;
    $out = mwh_riff_keep(substr($d, 12), ['VP8X', 'VP8 ', 'VP8L', 'ALPH', 'ANIM', 'ANMF', 'ICCP']);
    return $out === null ? null : 'RIFF' . pack('V', strlen($out) + 4) . 'WEBP' . $out;
}

/** echter Typ, ohne Metadaten (EXIF/Ort), höchstens 10 MB (Standbilder werden dafür verkleinert) → ['data', 'mime', 'ext'] */
function mwh_image(string $data): array {
    require_once __DIR__ . '/medien_box_bild.php';
    $mime = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($data) : '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true)) throw new MwhSkip('Keine Bilddatei – nur Bilder, GIF und WebP.');
    $in = tempnam(sys_get_temp_dir(), 'gnmw'); $out = $in . '.o';
    try {
        if ($in === false || file_put_contents($in, $data) !== strlen($data)) throw new MwhSkip('Auf dem Server ist gerade zu wenig Platz.', true);
        if ($mime === 'image/gif') {
            if (!mbx_dim_ok($in) || !mbx_gif_clean($in, $out)) throw new MwhSkip('Dieses GIF lässt sich nicht lesen.');
            $d = (string)file_get_contents($out);
            if (strlen($d) > MWH_FILE) throw new MwhSkip('Größer als 10 MB – GIFs werden nicht verkleinert.');
            return ['data' => $d, 'mime' => $mime, 'ext' => 'gif'];
        }
        if ($mime === 'image/webp' && mwh_webp_anim($data)) {
            $d = mwh_webp_strip($data);
            if ($d === null || !mbx_dim_ok($in)) throw new MwhSkip('Dieses WebP lässt sich nicht lesen.');
            if (strlen($d) > MWH_FILE) throw new MwhSkip('Größer als 10 MB – bewegte Bilder werden nicht verkleinert.');
            return ['data' => $d, 'mime' => $mime, 'ext' => 'webp'];
        }
        foreach ([[4096, 90], [2560, 85], [1600, 80]] as [$px, $quality]) {
            if (!mbx_render($in, $mime, $px, $out, $quality)) throw new MwhSkip('Dieses Bild lässt sich nicht verarbeiten (zu groß oder unlesbar).');
            $d = (string)file_get_contents($out);
            if (strlen($d) <= MWH_FILE) return ['data' => $d, 'mime' => 'image/webp', 'ext' => 'webp'];
        }
        throw new MwhSkip('Auch verkleinert noch größer als 10 MB.');
    } finally { if ($in !== false) { @unlink($in); @unlink($out); } }
}

/** ein Bild für EIN Ziel: frisch prüfen und holen → ['file' => [...], 'source' => Zeile]. $target18 = Ziel ist im 18+-Bereich. */
function mwh_prepare(array $pl, array $u, bool $target18, bool $confirmed = false): array {
    $uid = (int)$u['id'];
    $q = (string)($pl['q'] ?? '');
    $kind = MWH_SOURCES[$q] ?? null;
    if ($kind === null) throw new MwhSkip(MWH_GONE);
    $old = $GLOBALS['__nsfw_owner_free'] ?? null;
    $GLOBALS['__nsfw_owner_free'] = false;   // beim Verschicken gelten alle Filter
    try {
        if ($kind === 'kanal') {
            if (!ma_allowed($u) || !$confirmed || !is_string($pl['v'] ?? null)) throw new MwhSkip('Ohne Bestätigung nicht gesendet.');
            if (!$target18 && ($pl['s'] ?? 0) !== 1) throw new MwhSkip('Dieses Bild darf nicht an einen SFW-Webhook.');
            require_once __DIR__ . '/medien_tg.php';
            $fh = null;
            try {
                $info = mwh_kanal_check($uid, $target18, $pl);
                if (($fh = tmpfile()) === false) throw new MwhSkip('Auf dem Server ist gerade zu wenig Platz.', true);
                mtg_fetch($target18, (string)$pl['i'], $info, $fh, MWH_SOURCE_MAX);
                $data = (string)stream_get_contents($fh);
            } catch (MtgSkip $e) { throw new MwhSkip($e->getMessage(), $e->spaeter); }
            finally { if (is_resource($fh)) fclose($fh); }
            $img = mwh_image($data);
            return ['file' => ['name' => 'bild-' . bin2hex(random_bytes(4)) . '.' . $img['ext'], 'mime' => $img['mime'], 'data' => $img['data']], 'source' => ''];
        }
        if ($kind === 'box') {
            if (!$target18) throw new MwhSkip('Dieses Bild darf nicht an einen SFW-Webhook.');
            // eigene Dateien: nur die Besitzerin, und nur mit ihrer Bestätigung für genau diesen Auftrag
            if (!ma_allowed($u) || !$confirmed) throw new MwhSkip('Ohne Bestätigung nicht gesendet.');
            require_once __DIR__ . '/medien_box.php';
            require_once __DIR__ . '/medien_box_bild.php';
            $G = medien_gate($u);
            if (!empty($G['nsfw_ok']) && !empty($G['age'])) $G['mode'] = 'nsfw';
            $r = mbx_may($u, $G) && mbx_connected() ? mbx_item((string)$pl['i']) : null;
            if (!$r || $r['kind'] === 'video') throw new MwhSkip(MWH_GONE);
            if (mbx_ver($r) !== ($pl['v'] ?? '')) throw new MwhChanged(MWH_FILE_CHANGED);
            if (!mwh_text_ok(str_replace('/', ' | ', (string)$r['path']))) throw new MwhSkip(MWH_GONE);
            // „<Quelle>_<Nummer>“ (aus der Ablage): den Beitrag zusätzlich frisch bei der Quelle prüfen
            if (preg_match('/^(e621|e926|danbooru|gelbooru|rule34|yandere|konachan|konachannet)_(\d{1,12})(?:_\d{1,2})?\.[a-z0-9]{2,5}$/Di', basename((string)$r['path']), $m)) {
                try { $post = mwh_refetch(strtolower($m[1]), $m[2]); }
                catch (NsfwError $e) { throw new MwhSkip('Die Quelle ist gerade nicht erreichbar.', true); }
                if ($post === null || !mwh_clean_post($post)) throw new MwhSkip(MWH_GONE);
            }
            $slot = mbx_slot(5);
            if ($slot === null) throw new MwhSkip('Der Speicher ist gerade beschäftigt.', true);
            try {
                $got = mbx_fetch([$r], 120);
                if (!isset($got[$r['id']])) throw new MwhSkip('Die Datei ließ sich gerade nicht holen.', true);
                $data = (string)file_get_contents($got[$r['id']]);
                @unlink($got[$r['id']]);
            } finally { fclose($slot); }
            if (!hash_equals((string)($pl['h'] ?? ''), hash('sha256', $data))) throw new MwhChanged(MWH_FILE_CHANGED);
            $img = mwh_image($data);
            return ['file' => ['name' => 'bild-' . bin2hex(random_bytes(4)) . '.' . $img['ext'], 'mime' => $img['mime'], 'data' => $img['data']], 'source' => ''];
        }
        if ($kind === 'booru') {
            try { $p = mwh_refetch($q, (string)$pl['i']); }
            catch (NsfwError $e) { throw new MwhSkip('Die Quelle ist gerade nicht erreichbar.', true); }
            if ($p === null) throw new MwhSkip(MWH_GONE);
            $sfw = medien_sfw_ok($p);
        } else {
            if ($target18) throw new MwhSkip('Bilder von waifu.im und waifu.pics gehen nur an SFW-Webhooks.');
            if (!mwh_beleg_ok($q, (array)($pl['g'] ?? []))) throw new MwhSkip(MWH_NO_TAGS);
            $p = ['provider' => $q, 'id' => (string)$pl['i'], 'url' => (string)($pl['u'] ?? ''), 'tags' => (array)($pl['g'] ?? []), 'title' => (string)($pl['t'] ?? ''),
                'rating' => (string)($pl['r'] ?? 'e'), 'artists' => (array)($pl['a'] ?? []), 'page' => (string)($pl['p'] ?? '')];
            $sfw = ($pl['s'] ?? 0) === 1 && $p['rating'] === 's' && medien_sfw_url_ok($p['url']);
        }
        if (!mwh_tags_ok($p)) throw new MwhSkip(MWH_NO_TAGS);
        if (!mwh_clean_post($p)) throw new MwhSkip(MWH_GONE);
        if (!$target18 && !$sfw) throw new MwhSkip('Dieses Bild darf nicht an einen SFW-Webhook.');
        if (!in_array(ma_ext_of((string)$p['url'], strtolower((string)($p['ext'] ?? ''))), MWH_EXT, true)) throw new MwhSkip('Keine Bilddatei – nur Bilder, GIF und WebP.');
        $img = mwh_image(mwh_download((string)$p['url'], $q, !$target18));
        $page = (string)($p['page'] ?? '');
        // an SFW-Ziele nur Quellen-Links auf den festen SFW-Rechnern
        $src = preg_match('#^https://[^\s<>"\'|]{1,300}$#D', $page) && ($target18 || medien_sfw_url_ok($page)) ? '<' . $page . '>' : '';
        $by = mwh_clean(str_replace(['@', '`', '*', '_', '~', '|', '<', '>', '[', ']'], ' ', implode(', ', array_slice(array_map('strval', (array)($p['artists'] ?? [])), 0, 3))), 100);
        if ($by !== '') $src = trim($src . ' · Urheber: ' . $by, ' ·');
        return ['file' => ['name' => preg_replace('/[^A-Za-z0-9_-]+/', '_', $q . '_' . $pl['i']) . '.' . $img['ext'], 'mime' => $img['mime'], 'data' => $img['data']], 'source' => $src];
    } finally { $GLOBALS['__nsfw_owner_free'] = $old; }
}

// ---------------------------------------------------------------- Bremse, Alterskennzeichnung

/** Wie lange muss dieses Ziel noch warten? (Sperre von Discord, eigene Grenzen) – je Discord-Webhook-Nummer. → Zeitpunkt, 0 = frei */
function mwh_wait_until(array $h): int {
    $now = mwh_now();
    $r = mwh_rate('w' . $h['wid']);
    $until = $r['sperre'] > $now ? $r['sperre'] : 0;
    $t = array_values(array_filter($r['t'], fn($x) => $x > $now - 60));
    foreach (mwh_adapter((string)($h['art'] ?? 'discord'))?->grenzen()['takte'] ?? MWH_RATE as [$sec, $max]) {
        $in = array_values(array_filter($t, fn($x) => $x > $now - $sec));
        if (count($in) >= $max) $until = max($until, $in[count($in) - $max] + $sec);
    }
    return $until;
}
function mwh_hit(array $h): void {
    $now = mwh_now();
    $r = mwh_rate('w' . $h['wid']);
    $t = array_values(array_filter($r['t'], fn($x) => $x > $now - 60));
    $t[] = $now;
    mwh_rate_set('w' . $h['wid'], $t, $r['sperre']);
}
/** Discord bremst: Sperre merken ($all = alle Webhooks dieses Kontos) */
function mwh_brake(array $h, int $seconds, bool $all, int $uid): void {
    foreach ($all ? array_filter(mwh_rows($uid), fn($x) => $x['art'] === $h['art']) : [$h] as $x) {
        $r = mwh_rate('w' . $x['wid']);
        mwh_rate_set('w' . $x['wid'], $r['t'], max($r['sperre'], mwh_now() + $seconds));
    }
}

/**
 * Vor jedem 18+-Versand (und beim Speichern): Ziel noch da, derselbe Kanal? Meldet der GhostBot den Kanal als nicht altersbeschränkt, wird
 * abgelehnt. Der Bot kennt nur Text- und Ankündigungskanäle seiner Server (siteapi „channels“). → 'ok'|'weg'|'neu' (anderer Kanal)|'nein'|'unklar'
 */
function mwh_age_check(array $z, array $h, ?array $info = null): string {
    $info = $info ?? mwh_ziel()->info($z);
    if ($info['st'] === 'weg') return 'weg';
    if ((string)$h['channel_id'] !== '' && $info['channel'] !== '' && $info['channel'] !== (string)$h['channel_id']) return 'neu';
    $channel = $info['channel'] !== '' ? $info['channel'] : (string)$h['channel_id'];
    $guild = $info['guild'] !== '' ? $info['guild'] : (string)$h['guild_id'];
    if ($channel === '' || $guild === '') return 'unklar';
    require_once __DIR__ . '/botlink.php';
    try {
        if (!botlink_ready()) return 'unklar';
        foreach ((array)(botlink_call('channels', ['guild' => $guild])['channels'] ?? []) as $c)
            if (is_array($c) && (string)($c['id'] ?? '') === $channel) return !empty($c['nsfw']) ? 'ok' : 'nein';
    } catch (Throwable $e) { return 'unklar'; }
    return 'unklar';
}
/**
 * Entscheidung für ein 18+-Ziel → ['' | fester Grund, Hinweis]. „nicht altersbeschränkt“ und ein anderer Kanal löschen die gespeicherte
 * Bestätigung; ohne gültige Bestätigung wird nie gesendet.
 */
function mwh_age_gate(array $z, array $h): array {
    $age = mwh_age_check($z, $h);
    if ($age === 'weg') return ['weg', ''];
    if ($age === 'nein' || $age === 'neu') {
        site_db()->prepare('UPDATE mwh_hooks SET alter_ok = 0 WHERE id = ?')->execute([(int)$h['id']]);
        return [$age === 'nein' ? MWH_NOT_AGE : MWH_NEW_CHANNEL, ''];
    }
    if ((int)$h['alter_ok'] === 0) return [MWH_NEED_OK, ''];
    return ['', $age === 'unklar' ? 'Altersbeschränkung des Kanals nicht prüfbar.' : ''];
}

// ---------------------------------------------------------------- Abarbeiten

/** Zielart für Konto und Bereich erlaubt? (18+ nur Discord; GhostChat postet als Systemkonto: nur die Besitzerin) */
function mwh_art_ok(array $h, array $u): bool {
    $art = (string)$h['art'];
    return ($art === 'discord' || $h['bereich'] === 'sfw') && ($art !== 'chat' || ma_allowed($u));
}

/** Darf an dieses Ziel JETZT gesendet werden? Frisch gelesen. → Konto und Eintrag oder null (Wartendes wird dann beendet) */
function mwh_still(int $uid, int $hook, int $job): ?array {
    ma_refresh();
    if (nx_panic_on()) { mwh_stop_all(); return null; }
    $u = user_load($uid);
    if (!mwh_may($u)) { mwh_stop_user($uid); return null; }
    $q = site_db()->prepare('SELECT status FROM mwh_jobs WHERE id = ?');
    $q->execute([$job]);
    $st = (string)$q->fetchColumn(); $q->closeCursor();
    if ($st !== 'offen') { mwh_cancel_items('job_id = ?', [$job], 'Abgebrochen.'); return null; }
    $h = mwh_row($uid, $hook, true);
    if ($h === null || (int)$h['aktiv'] !== 1 || !mwh_art_ok($h, $u)) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$hook, $uid], 'Webhook ausgeschaltet.'); return null; }
    return ['u' => $u, 'h' => $h];
}

function mwh_note(int $job, string $text): void {
    site_db()->prepare('UPDATE mwh_jobs SET hinweis = ? WHERE id = ?')->execute([$text, $job]);
}
function mwh_history(array $u, array $h, int $count, bool $ok, string $note, bool $adult): void {
    site_db()->prepare('INSERT INTO mwh_log (user_id, hook_id, hook_name, nsfw, bilder, ok, hinweis, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$u['id'], (int)$h['id'], (string)$h['name'], $adult ? 1 : 0, $count, $ok ? 1 : 0, $note, mwh_now()]);
    mwh_protocol($u, $ok ? 'Bilder an Webhook gesendet' : 'Versand an Webhook fehlgeschlagen', $h['name'] . ' · Bilder: ' . $count . ' · ' . ($adult ? 'NSFW' : 'SFW'), $adult);
}
function mwh_disable(array $u, array $h, string $why): void {
    site_db()->prepare('UPDATE mwh_hooks SET aktiv = 0, fehler = ? WHERE id = ?')->execute([$why, (int)$h['id']]);
    mwh_cancel_items('hook_id = ? AND user_id = ?', [(int)$h['id'], (int)$u['id']], $why);
}

/** gehört der wartende Eintrag noch zu Bereich und Adresse dieses Webhooks? */
function mwh_same(array $row, array $h, array $z): bool {
    return $row['bereich'] === $h['bereich'] && hash_equals((string)$row['ziel'], mwh_ziel_hash($z));
}

/** eine Nachricht (höchstens 10 Bilder) für [Auftrag, Ziel] bearbeiten */
function mwh_step(int $job, int $hookId, int $uid): void {
    $x = mwh_still($uid, $hookId, $job);
    if ($x === null) return;
    ['u' => $u, 'h' => $h] = $x;
    $db = site_db();
    $target18 = $h['bereich'] === 'nsfw';
    if ($target18 && !mwh_gate18($u)) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$hookId, $uid], 'Der Bereich dafür ist geschlossen.'); return; }
    $set = function (int $id, string $status, string $why = '') use ($db) {
        $db->prepare("UPDATE mwh_items SET status = ?, fehler = ?, done = ?, daten = '' WHERE id = ? AND status IN ('neu', 'sendet')")->execute([$status, $why, mwh_now(), $id]);
    };
    $later = function (array $row, string $why, int $sec, int $max) use ($db, $set) {
        if ((int)$row['versuche'] + 1 >= $max) { $set((int)$row['id'], 'fehler', $why); return; }
        $db->prepare("UPDATE mwh_items SET status = 'neu', versuche = versuche + 1, ab = ?, fehler = ? WHERE id = ? AND status IN ('neu', 'sendet')")->execute([mwh_now() + $sec, $why, (int)$row['id']]);
    };
    $ad = mwh_adapter((string)$h['art']);
    $z = mwh_target($h);
    if ($ad === null || $z === null) { mwh_disable($u, $h, 'Adresse nicht mehr lesbar – bitte neu eintragen.'); return; }
    $q = $db->prepare("SELECT * FROM mwh_items WHERE job_id = ? AND hook_id = ? AND status = 'neu' AND ab <= ? ORDER BY id LIMIT " . MWH_PER_MSG);
    $q->execute([$job, $hookId, mwh_now()]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return;
    // Bereich oder Adresse seit dem Einreihen geändert: alles Wartende dieses Webhooks endet
    foreach ($rows as $row) if (!mwh_same($row, $h, $z)) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$hookId, $uid], MWH_CHANGED); return; }
    $fail = function (string $why) use (&$u, &$h, $db, $hookId, $uid, $target18) {
        $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([$why, $hookId]);
        mwh_history($u, $h, 0, false, $why, $target18);
        mwh_cancel_items('hook_id = ? AND user_id = ?', [$hookId, $uid], $why);
    };
    if ($target18) {
        [$why, $hint] = mwh_age_gate($z, $h);
        if ($why === 'weg') { mwh_disable($u, $h, 'Discord kennt diesen Webhook nicht mehr – er ist jetzt ausgeschaltet.'); return; }
        if ($why !== '') { $fail($why); return; }
        if ($hint !== '') mwh_note($job, $hint);
    }
    $files = []; $used = []; $sources = []; $sum = 0;
    foreach ($rows as $row) {
        if ($files && ($row['fehler'] === MWH_SINGLE || $used[0]['fehler'] === MWH_SINGLE)) break;   // nach „zu groß“ einzeln
        $pl = json_decode((string)$row['daten'], true);
        try {
            if (!is_array($pl)) throw new MwhSkip(MWH_GONE);
            $p = mwh_prepare($pl, $u, $target18, (int)$row['frei'] === 1);
        } catch (MwhChanged $e) {
            mwh_cancel_items('job_id = ? AND user_id = ?', [$job, $uid], $e->getMessage());
            return;
        } catch (MwhSkip $e) {
            if ($e->spaeter) $later($row, $e->getMessage(), 30, MWH_TRIES); else $set((int)$row['id'], 'fehler', $e->getMessage());
            continue;
        } catch (Throwable $e) {
            error_log('medien-webhook: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            $set((int)$row['id'], 'fehler', 'Vorbereiten fehlgeschlagen.');
            continue;
        }
        if ($files && ($sum + strlen($p['file']['data']) > MWH_UPLOAD || !$ad->passt($files, $p['file']))) break;   // Rest kommt in der nächsten Nachricht
        $sum += strlen($p['file']['data']);
        $files[] = $p['file']; $used[] = $row;
        if ($p['source'] !== '') $sources[] = $p['source'];
    }
    if (!$files) return;
    // Kanal-Bilder: Stufe, Auswahl und Beitrag direkt vor dem Senden noch einmal und frisch bei Telegram
    foreach ($used as $i => $row) {
        $pl = json_decode((string)$row['daten'], true);
        if (!is_array($pl) || ($pl['q'] ?? '') !== 'tg') continue;
        try { mwh_kanal_check($uid, $target18, $pl, true); continue; }
        catch (MtgSkip $e) { if ($e->spaeter) $later($row, $e->getMessage(), 30, MWH_TRIES); else $set((int)$row['id'], 'fehler', $e->getMessage()); }
        catch (MwhChanged $e) { mwh_cancel_items('job_id = ? AND user_id = ?', [$job, $uid], $e->getMessage()); return; }
        unset($used[$i], $files[$i]);
    }
    if (!$files) return;
    $used = array_values($used); $files = array_values($files);
    // Holen dauert: direkt vor dem Senden alles noch einmal frisch
    if (($x = mwh_still($uid, $hookId, $job)) === null) return;
    ['u' => $u, 'h' => $h] = $x;
    $z = mwh_target($h);
    if ($z === null) return;
    foreach ($used as $row) if (!mwh_same($row, $h, $z)) { mwh_cancel_items('hook_id = ? AND user_id = ?', [$hookId, $uid], MWH_CHANGED); return; }
    if ($target18 && !mwh_gate18($u)) return;
    if (!mwh_text_ok((string)$h['absender'])) { $fail(MWH_BAD_SENDER); return; }
    $q = $db->prepare('SELECT * FROM mwh_jobs WHERE id = ?');
    $q->execute([$job]);
    $j = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!mwh_text_ok((string)$j['nachricht'])) { foreach ($used as $row) $set((int)$row['id'], 'fehler', MWH_BAD_TEXT); return; }
    if (mwh_sent_today($uid, false) + count($used) > MWH_DAY) { foreach ($used as $row) $set((int)$row['id'], 'fehler', 'Höchstens ' . MWH_DAY . ' Bilder am Tag.'); return; }
    $q = $db->prepare("SELECT COUNT(*) FROM mwh_items WHERE job_id = ? AND hook_id = ? AND status IN ('gesendet', 'abgegeben')");
    $q->execute([$job, $hookId]);
    $text = (int)$q->fetchColumn() === 0 ? (string)$j['nachricht'] : '';
    $payload = $ad->nachricht($text, (int)$j['quelle'] === 1 ? $sources : [], (string)$h['absender'], (int)$j['spoiler'] === 1, $files);
    // vor dem Senden vermerken: bricht es danach ab, ist der Ausgang unklar und es wird nie von selbst wiederholt
    $mark = $db->prepare("UPDATE mwh_items SET status = 'sendet', anlauf = anlauf + 1, zuletzt = ? WHERE id = ? AND status = 'neu'");
    foreach ($used as $row) { $mark->execute([mwh_now(), (int)$row['id']]); if (!$mark->rowCount()) { mwh_unmark($job, $hookId); return; } }
    mwh_hit($h);
    $r = $ad->send($z, $payload, $files);
    if ($r['warten'] > 0) mwh_brake($h, (int)$r['warten'], (bool)$r['global'], $uid);
    if ($r['st'] === 'abgegeben') {   // GhostChat: der Server holt es ab, das Ergebnis liest mwh_chat_ergebnisse()
        foreach ($used as $i => $row) $db->prepare("UPDATE mwh_items SET status = 'abgegeben', ref = ?, zuletzt = ?, fehler = '' WHERE id = ? AND status = 'sendet'")->execute([$r['ref'] . ':' . $i, mwh_now(), (int)$row['id']]);
    } elseif ($r['st'] === 'ok') {
        foreach ($used as $row) $db->prepare("UPDATE mwh_items SET status = 'gesendet', fehler = '', done = ?, daten = '' WHERE id = ?")->execute([mwh_now(), (int)$row['id']]);
        $db->prepare("UPDATE mwh_hooks SET used = ?, fehler = '' WHERE id = ?")->execute([mwh_now(), $hookId]);
        mwh_history($u, $h, count($used), true, '', $target18);
    } elseif ($r['st'] === 'bremse') {   // sicher nicht angekommen
        foreach ($used as $row) $later($row, $r['text'], max(1, $r['warten']), MWH_BRAKES);
        mwh_still($uid, $hookId, $job);
    } elseif ($r['st'] === 'nicht') {   // Fehler VOR dem Absenden (Name, Verbindung, TLS): zählt nicht, Ziel 60 s Pause
        foreach ($used as $row) $db->prepare("UPDATE mwh_items SET status = 'neu', anlauf = anlauf - 1, ab = ?, fehler = ? WHERE id = ? AND status = 'sendet'")->execute([mwh_now() + 60, $r['text'], (int)$row['id']]);
        mwh_brake($h, 60, false, $uid);
        mwh_still($uid, $hookId, $job);
    } elseif ($r['st'] === 'weg') {
        foreach ($used as $row) $set((int)$row['id'], 'abbruch', $r['text']);
        mwh_history($u, $h, count($used), false, $r['text'], $target18);
        mwh_disable($u, $h, $r['text']);
    } elseif ($r['st'] === 'spaeter') {   // Zeitüberschreitung, Abbruch oder Serverfehler: unklar
        foreach ($used as $row) $db->prepare("UPDATE mwh_items SET status = 'unklar', fehler = ?, done = ?, daten = CASE WHEN frei = 1 THEN '' ELSE daten END, frei = 0 WHERE id = ? AND status = 'sendet'")->execute([MWH_UNSURE, mwh_now(), (int)$row['id']]);
        $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([MWH_UNSURE, $hookId]);
        mwh_history($u, $h, count($used), false, MWH_UNSURE, $target18);
    } elseif ($r['st'] === 'gross' && count($used) > 1) {
        foreach ($used as $row) $db->prepare("UPDATE mwh_items SET status = 'neu', fehler = ? WHERE id = ? AND status = 'sendet'")->execute([MWH_SINGLE, (int)$row['id']]);
        mwh_still($uid, $hookId, $job);
    } else {
        $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([$r['text'], $hookId]);
        foreach ($used as $row) $set((int)$row['id'], 'fehler', $r['text']);
        mwh_history($u, $h, count($used), false, $r['text'], $target18);
    }
}
/** Vormerkung zurücknehmen, wenn gar nicht gesendet wurde */
function mwh_unmark(int $job, int $hookId): void {
    site_db()->prepare("UPDATE mwh_items SET status = 'neu', anlauf = anlauf - 1 WHERE job_id = ? AND hook_id = ? AND status = 'sendet'")->execute([$job, $hookId]);
}

/** Ergebnisse der an GhostChat abgegebenen Aufträge übernehmen (und Recht/Not-Aus auch für sie frisch prüfen) */
function mwh_chat_ergebnisse(): void {
    $db = site_db();
    $rows = $db->query("SELECT id, job_id, user_id, hook_id, ref, zuletzt, versuche, frei FROM mwh_items WHERE status = 'abgegeben' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $by = [];
    foreach ($rows as $r) $by[explode(':', (string)$r['ref'])[0]][] = $r;
    foreach ($by as $auftrag => $items) {
        $first = $items[0];
        $s = mwh_chat_stand($auftrag, (int)$first['zuletzt']);
        if ($s['st'] === 'wartet') { mwh_still((int)$first['user_id'], (int)$first['hook_id'], (int)$first['job_id']); continue; }   // holt Verbotenes zurück
        $ok = 0; $grund = '';
        foreach ($items as $row) {
            $id = (int)$row['id'];
            $e = $s['st'] === 'fertig' ? (string)($s['bilder'][(int)(explode(':', (string)$row['ref'])[1] ?? 0)] ?? 'unklar') : ($s['st'] === 'liegt' ? 'liegt' : 'unklar');
            if ($e === 'ok') { $db->prepare("UPDATE mwh_items SET status = 'gesendet', fehler = '', done = ?, daten = '' WHERE id = ? AND status = 'abgegeben'")->execute([mwh_now(), $id]); $ok++; }
            elseif ($e === 'nicht' && (int)$row['versuche'] + 1 < MWH_TRIES) {   // sicher nicht angekommen
                $db->prepare("UPDATE mwh_items SET status = 'neu', versuche = versuche + 1, anlauf = anlauf - 1, ab = ?, ref = '' WHERE id = ? AND status = 'abgegeben'")->execute([mwh_now() + 60, $id]);
            } elseif ($e === 'unklar') {
                $grund = MWH_UNSURE;
                $db->prepare("UPDATE mwh_items SET status = 'unklar', fehler = ?, done = ?, daten = CASE WHEN frei = 1 THEN '' ELSE daten END, frei = 0 WHERE id = ? AND status = 'abgegeben'")->execute([MWH_UNSURE, mwh_now(), $id]);
            } else {
                $grund = $e === 'liegt' ? 'Der Server hat den Auftrag nicht abgeholt – nicht gesendet.' : 'GhostChat hat das Bild nicht angenommen – nicht gesendet.';
                $db->prepare("UPDATE mwh_items SET status = 'fehler', fehler = ?, done = ?, daten = '' WHERE id = ? AND status = 'abgegeben'")->execute([$grund, mwh_now(), $id]);
            }
        }
        mwh_chat_weg($auftrag);
        $h = mwh_row((int)$first['user_id'], (int)$first['hook_id'], true);
        $u = user_load((int)$first['user_id']);
        if ($h === null || $u === null) continue;
        if ($ok) { $db->prepare("UPDATE mwh_hooks SET used = ?, fehler = '' WHERE id = ?")->execute([mwh_now(), (int)$h['id']]); mwh_history($u, $h, $ok, true, '', false); }
        if ($grund !== '') { $db->prepare('UPDATE mwh_hooks SET fehler = ? WHERE id = ?')->execute([$grund, (int)$h['id']]); mwh_history($u, $h, count($items) - $ok, false, $grund, false); }
    }
}

/** Ein Lauf. $uid = null: alle Konten (Aufgabe). → Zahl bearbeiteter Nachrichten */
function mwh_run(?int $uid = null, int $budget = 20): int {
    $lock = mwh_lock('lauf', false);
    if (!$lock) return 0;
    $n = 0;
    try {
        @set_time_limit($budget + 300);
        $db = site_db();
        // wir halten die Sperre: alles, was noch „sendet“, stammt aus einem abgebrochenen Lauf
        $db->prepare("UPDATE mwh_items SET status = 'unklar', fehler = ?, done = ?, daten = CASE WHEN frei = 1 THEN '' ELSE daten END, frei = 0 WHERE status = 'sendet'")->execute([MWH_UNSURE, mwh_now()]);
        mwh_chat_ergebnisse();   // vor dem Aufräumen: dort werden alte Dateien der Ablage gelöscht
        mwh_cleanup();
        $end = time() + $budget; $skip = [];
        do {
            ma_refresh();
            $q = $db->prepare("SELECT i.job_id, i.hook_id, i.user_id FROM mwh_items i WHERE i.status = 'neu' AND i.ab <= ?" . ($uid !== null ? ' AND i.user_id = ?' : '') . ' ORDER BY i.id');
            $q->execute($uid !== null ? [mwh_now(), $uid] : [mwh_now()]);
            $next = null;
            while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                if (isset($skip[$r['job_id'] . ':' . $r['hook_id']])) continue;
                $h = mwh_row((int)$r['user_id'], (int)$r['hook_id'], true);
                if ($h !== null && mwh_wait_until($h) > 0) { $skip[$r['job_id'] . ':' . $r['hook_id']] = true; continue; }
                $next = $r;
                break;
            }
            $q->closeCursor();
            if ($next === null) break;
            mwh_step((int)$next['job_id'], (int)$next['hook_id'], (int)$next['user_id']);
            $n++;
        } while (time() < $end && $n < 200);
        mwh_close_jobs();
    } finally { fclose($lock); }
    return $n;
}

function mwh_cleanup(): void {
    $db = site_db();
    $old = mwh_now() - MWH_KEEP;
    // nach 24 Stunden endet alles Wartende
    $db->prepare("UPDATE mwh_items SET status = 'abbruch', fehler = 'Nach 24 Stunden beendet.', done = ?, daten = '' WHERE status = 'neu' AND created < ?")->execute([mwh_now(), mwh_now() - MWH_WAIT]);
    $db->prepare("UPDATE mwh_items SET daten = '' WHERE status = 'unklar' AND daten <> '' AND created < ?")->execute([mwh_now() - MWH_WAIT]);
    // unbestätigt liegen gebliebene Aufträge verfallen
    $db->prepare("UPDATE mwh_items SET status = 'abbruch', fehler = 'Nicht bestätigt.', done = ?, daten = '' WHERE status = 'warten' AND created < ?")->execute([mwh_now(), mwh_now() - MWH_CONFIRM_TTL]);
    mwh_close_jobs();
    // liegen gebliebene Dateien der GhostChat-Ablage (z. B. von Testnachrichten oder gelöschten Konten)
    foreach (glob(mwh_chat_dir() . '/{*.json,*.res,*.work,*.bin,.*.part}', GLOB_BRACE) ?: [] as $f) if ((int)@filemtime($f) < time() - 7200) @unlink($f);
    $db->prepare('DELETE FROM mwh_rate WHERE at < ? AND sperre < ?')->execute([mwh_now() - 3600, mwh_now()]);
    $db->prepare('DELETE FROM mwh_items WHERE created < ?')->execute([$old]);
    $db->prepare('DELETE FROM mwh_jobs WHERE created < ?')->execute([$old]);
    $db->prepare('DELETE FROM mwh_log WHERE at < ?')->execute([$old]);
    $db->prepare('DELETE FROM mwh_audit WHERE at < ?')->execute([$old]);
}

// ---------------------------------------------------------------- Stand, Verlauf, Test, Aktionen

/** eigene Aufträge: laufende und die letzten fertigen (18+ nur bei offenem Tor) */
function mwh_jobs(int $uid, bool $open): array {
    $q = site_db()->prepare('SELECT * FROM mwh_jobs WHERE user_id = ?' . ($open ? '' : ' AND nsfw = 0') . ' ORDER BY id DESC LIMIT 5');
    $q->execute([$uid]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $c = site_db()->prepare('SELECT status, COUNT(*) AS n FROM mwh_items WHERE job_id = ? GROUP BY status');
        $c->execute([$j['id']]);
        $by = array_column($c->fetchAll(PDO::FETCH_ASSOC), 'n', 'status') + ['neu' => 0, 'sendet' => 0, 'gesendet' => 0, 'fehler' => 0, 'abbruch' => 0, 'unklar' => 0];
        $a = site_db()->prepare("SELECT COUNT(*) FROM mwh_items WHERE job_id = ? AND status = 'unklar' AND daten <> ''");
        $a->execute([$j['id']]);
        $again = (int)$a->fetchColumn(); $a->closeCursor();
        $e = site_db()->prepare("SELECT fehler FROM mwh_items WHERE job_id = ? AND fehler <> '' ORDER BY done DESC, id DESC LIMIT 1");
        $e->execute([$j['id']]);
        $err = (string)$e->fetchColumn(); $e->closeCursor();
        // Namen der Ziele (im SFW-Teil nie die des zweiten Bereichs)
        $z = site_db()->prepare('SELECT DISTINCT h.id, h.name FROM mwh_items i JOIN mwh_hooks h ON h.id = i.hook_id WHERE i.job_id = ?' . ($open ? '' : " AND h.bereich = 'sfw'") . ' ORDER BY h.id');
        $z->execute([$j['id']]);
        $ziele = array_map('strval', array_column($z->fetchAll(PDO::FETCH_ASSOC), 'name'));
        $n = site_db()->prepare('SELECT COUNT(*) FROM mwh_items WHERE job_id = ? GROUP BY hook_id');
        $n->execute([$j['id']]);
        $bilder = (int)max($n->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
        $am = (int)($j['done'] ?: $j['created']);
        $out[] = ['ziele' => $ziele, 'bilder' => $bilder, 'am' => $am, 'alter' => max(0, mwh_now() - $am), 'id' => (int)$j['id'], 'status' => (string)$j['status'], 'gesamt' => array_sum(array_map('intval', $by)), 'gesendet' => (int)$by['gesendet'], 'fehler' => (int)$by['fehler'],
            'abbruch' => (int)$by['abbruch'], 'offen' => (int)$by['neu'] + (int)$by['sendet'] + (int)($by['warten'] ?? 0) + (int)($by['abgegeben'] ?? 0), 'unklar' => (int)$by['unklar'], 'nochmal' => $again, 'hinweis' => (string)$j['hinweis'], 'grund' => $err, 'at' => (int)$j['created']];
    }
    return $out;
}

function mwh_log_view(int $uid, bool $open): array {
    $q = site_db()->prepare('SELECT hook_name, nsfw, bilder, ok, hinweis, at FROM mwh_log WHERE user_id = ? AND at >= ?' . ($open ? '' : ' AND nsfw = 0') . ' ORDER BY id DESC LIMIT ' . MWH_HIST);
    $q->execute([$uid, mwh_now() - MWH_KEEP]);
    return array_map(fn($r) => ['name' => (string)$r['hook_name'], 'n' => (int)$r['nsfw'] === 1, 'bilder' => (int)$r['bilder'], 'ok' => (int)$r['ok'] === 1, 'hinweis' => (string)$r['hinweis'], 'at' => (int)$r['at']],
        $q->fetchAll(PDO::FETCH_ASSOC));
}

/** Testnachricht (nur Text) */
function mwh_test(array $u, int $id, bool $open): array {
    $h = mwh_need((int)$u['id'], $id, $open);
    if (nx_panic_on()) throw new NsfwError('Gerade ist der Versand gesperrt.');
    if (!mwh_text_ok((string)$h['absender'])) throw new NsfwError(MWH_BAD_SENDER);
    mwh_probe((int)$u['id']);
    if (mwh_wait_until($h) > 0) throw new NsfwError('Kurz warten – zu viele Nachrichten an diesen Webhook.');
    $ad = mwh_adapter((string)$h['art']);
    if ($ad === null || !mwh_art_ok($h, $u)) throw new NsfwError('Unbekannter Webhook.');
    $z = mwh_target($h) ?? throw new NsfwError('Adresse nicht mehr lesbar – bitte neu eintragen.');
    $adult = $h['bereich'] === 'nsfw';
    $note = '';
    if ($adult) {
        if (!mwh_gate18($u)) throw new NsfwError('Unbekannter Webhook.');
        [$why, $hint] = mwh_age_gate($z, $h);
        if ($why === 'weg') $why = 'Discord kennt diesen Webhook nicht.';
        if ($why !== '') throw new NsfwError($why);
        if ($hint !== '') $note = ' ' . $hint;
    }
    mwh_hit($h);
    $r = $ad->test($z, (string)$h['absender']);
    if ($r['st'] === 'abgegeben') { $r['st'] = 'ok'; $ok = 'Testnachricht abgelegt – der Server sendet sie innerhalb einer Minute.'; }
    $db = site_db();
    if ($r['warten'] > 0) mwh_brake($h, (int)$r['warten'], (bool)$r['global'], (int)$u['id']);
    elseif ($r['st'] === 'nicht') mwh_brake($h, 60, false, (int)$u['id']);
    if ($r['st'] === 'weg') { mwh_disable($u, $h, $r['text']); return ['msg' => $r['text'], 'bad' => true, 'hooks' => mwh_list((int)$u['id'], $open)]; }
    $db->prepare('UPDATE mwh_hooks SET fehler = ?, used = ? WHERE id = ?')->execute([$r['st'] === 'ok' ? '' : $r['text'], $r['st'] === 'ok' ? mwh_now() : (int)$h['used'], $id]);
    mwh_protocol($u, 'Testnachricht an Webhook', (string)$h['name'], $adult);
    return ['msg' => $r['st'] === 'ok' ? ($ok ?? 'Testnachricht gesendet.' . $note) : $r['text'], 'bad' => $r['st'] !== 'ok', 'hooks' => mwh_list((int)$u['id'], $open)];
}

/** Aktionen wh_* – nur aufrufen, wenn mwh_may() gilt. $open = die Seite ist im NSFW-Modus (volles Tor). */
function mwh_api(array $u, string $act, array $in, bool $open): array {
    $uid = (int)$u['id'];
    $id = (int)($in['id'] ?? 0);
    switch ($act) {
        case 'wh_list': return ['hooks' => mwh_list($uid, $open)];
        case 'wh_save': return mwh_save($u, $in, $open);
        case 'wh_delete': return mwh_delete($u, $id, $open);
        case 'wh_move': return mwh_move($uid, $id, (int)($in['dir'] ?? 1), $open);
        case 'wh_test':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            return mwh_test($u, $id, $open);
        case 'wh_send':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            if (!preg_match('/^[a-f0-9]{32}$/D', (string)($in['einmal'] ?? ''))) throw new NsfwError('Bitte die Seite neu laden.');
            return mwh_enqueue($u, $in, $open) + ['jobs' => mwh_jobs($uid, $open)];   // nur einreihen – gesendet wird beim Fortschritts-Abruf bzw. von der Aufgabe
        case 'wh_confirm':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // die Kanal-Prüfung kann dauern
            return mwh_confirm($u, (int)($in['job'] ?? 0), (string)($in['code'] ?? ''), ($in['ok'] ?? '') === '1', $open) + ['jobs' => mwh_jobs($uid, $open)];
        case 'wh_retry': return mwh_retry($uid, (int)($in['job'] ?? 0), $open) + ['jobs' => mwh_jobs($uid, $open)];
        case 'wh_audit':
            if (!ma_allowed($u)) throw new NsfwError('Unbekannte Aktion.');
            $page = max(1, (int)($in['seite'] ?? 1));
            return ['protokoll' => mwh_grau($open, $page), 'seite' => $page, 'mehr' => mwh_grau($open, $page + 1) !== []];
        case 'wh_status':
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            mwh_run($uid, 10);
            return ['jobs' => mwh_jobs($uid, $open), 'hooks' => mwh_list($uid, $open)];
        case 'wh_cancel': return mwh_cancel($uid, (int)($in['job'] ?? 0)) + ['jobs' => mwh_jobs($uid, $open)];
        case 'wh_log': return ['verlauf' => mwh_log_view($uid, $open)];
    }
    throw new NsfwError('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Export

/** liegen noch Einträge dieses Kontos vor? (Datenschutzseite) */
function mwh_has_data(int $uid): bool {
    foreach (['mwh_hooks', 'mwh_jobs', 'mwh_log'] as $t) {
        $q = site_db()->prepare('SELECT 1 FROM ' . $t . ' WHERE user_id = ? LIMIT 1');
        $q->execute([$uid]);
        $x = $q->fetchColumn(); $q->closeCursor();
        if ($x) return true;
    }
    return false;
}

/** Datenexport (Mein Bereich): nur der SFW-Teil, nie Adressen – der Rest steht im Export hinter dem Tor (a94_g18_sources) */
function mwh_export(int $uid): array {
    $q = site_db()->prepare("SELECT name, art, absender, aktiv, ende, channel_id, guild_id, created, used FROM mwh_hooks WHERE user_id = ? AND bereich = 'sfw' ORDER BY pos, id");
    $q->execute([$uid]);
    $h = $q->fetchAll(PDO::FETCH_ASSOC);
    $q = site_db()->prepare("SELECT nachricht, status, created FROM mwh_jobs WHERE user_id = ? AND nsfw = 0 AND nachricht <> '' ORDER BY id");
    $q->execute([$uid]);
    $w = $q->fetchAll(PDO::FETCH_ASSOC);
    $log = mwh_log_view($uid, false);
    return $h || $w || $log ? ['webhooks' => $h, 'wartende_texte' => $w, 'verlauf' => $log] : [];
}

// ---------------------------------------------------------------- Oberfläche (nur ausgeben, wenn mwh_may())

/** Übersetzungen (inc/data/medien_webhook.tsv) – nur im Datenblock freigeschalteter Konten; nach „//18+“ nur bei offenem Tor, nach „//besitzerin“ nur für sie */
function mwh_i18n(bool $open, bool $owner = false): array {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    $only18 = false; $onlyOwner = false;
    foreach (@file(APP_ROOT . '/inc/data/medien_webhook.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '//18+') $only18 = true;
        if ($line === '//besitzerin') { $onlyOwner = true; $only18 = false; }
        if ($line === '' || str_starts_with($line, '//') || ($only18 && !$open) || ($onlyOwner && !$owner)) continue;
        $c = array_map('trim', explode("\t", $line));
        if (count($c) === 4) { $out['en'][$c[0]] = $c[1]; $out['fr'][$c[0]] = $c[2]; $out['ja'][$c[0]] = $c[3]; }
    }
    return $out;
}

/** Karte in den Einstellungen. $open: 18+-Bereich wählbar (nur im NSFW-Modus, nur Discord). GhostChat nur für die Besitzerin ($owner) */
function mwh_card_html(string $class, bool $open, bool $owner = false): string {
    $area = $open ? '<div class="mwh-f" data-art="discord"><label>Bereich<select name="bereich"><option value="sfw">SFW</option><option value="nsfw">NSFW</option></select></label>'
        . '<label class="mwh-check mwh-age" hidden><input type="checkbox" name="alter_ok" value="1"> Der Kanal ist altersbeschränkt und nur geprüfte Erwachsene haben Zugriff.</label></div>'
        : '<input type="hidden" name="bereich" value="sfw">';
    $arten = '';
    foreach (MWH_ARTEN as $k => $name) if ($k !== 'chat' || $owner) $arten .= '<option value="' . $k . '">' . e($name) . '</option>';
    $chat = '';
    if ($owner) {
        $info = ca_paused_reason() === '' ? ca_rooms_info() : ['rooms' => [], 'why' => ca_paused_reason()];
        $opts = '<option value="">Bitte wählen</option>';
        foreach ($info['rooms'] as $rid => $name) $opts .= '<option value="' . e($rid) . '" data-no-i18n>' . e($name) . '</option>';
        $chat = '<div class="mwh-f" data-art="chat" hidden><label>Raum<select name="raum">' . $opts . '</select></label>'
            . ($info['why'] !== '' ? '<p class="mwh-note">' . e($info['why']) . '</p>' : '') . '</div>';
    }
    return '<section class="' . e($class) . ' mwh-card" id="mwhCard" aria-labelledby="mwhCardT"><h2 id="mwhCardT">Meine Webhooks</h2>'
        . '<p class="mwh-note">Bilder gehen nur dorthin, wenn du sie selbst sendest.</p>'
        . '<ul class="mwh-list" id="mwhList"></ul>'
        . '<form id="mwhForm" autocomplete="off"><h3 id="mwhFormT">Neuer Webhook</h3><input type="hidden" name="id" value="">'
        . '<label>Zielart<select name="art">' . $arten . '</select></label>'
        . '<p class="mwh-note" data-art="discord">Discord ist ein US-Anbieter: Nach dem US CLOUD Act und FISA können US-Behörden auf Daten dieser Firma zugreifen.</p>'
        . '<p class="mwh-note" data-art="telegram web chat" hidden>Diese Zielart ist nur für SFW-Bilder.</p>'
        . '<label>Name<input type="text" name="name" maxlength="60" required></label>'
        . '<div class="mwh-f" data-art="discord web"><label>Webhook-Adresse<input type="password" name="url" maxlength="500" autocomplete="off" spellcheck="false"></label></div>'
        . '<div class="mwh-f" data-art="telegram" hidden><label>Bot-Token<input type="password" name="token" maxlength="90" autocomplete="off" spellcheck="false"></label>'
        . '<label>Chat-ID oder @Kanalname<input type="text" name="chat" maxlength="40" spellcheck="false"></label>'
        . '<label>Themen-Nummer (freiwillig)<input type="text" name="thema" maxlength="12" inputmode="numeric"></label></div>'
        . '<div class="mwh-f" data-art="web" hidden><label>Signatur-Schlüssel (freiwillig, ab 16 Zeichen)<input type="password" name="geheim" maxlength="200" autocomplete="new-password" spellcheck="false"></label>'
        . '<label class="mwh-check"><input type="checkbox" name="ohne_sig" value="1"> Ohne Signatur senden</label></div>'
        . $chat
        . '<div class="mwh-f" data-art="discord web"><label>Absendername (freiwillig)<input type="text" name="absender" maxlength="80"></label></div>' . $area
        . '<label class="mwh-check"><input type="checkbox" name="aktiv" value="1" checked> Eingeschaltet</label>'
        . '<div class="mwh-acts"><button type="submit" class="btn btn-sm btn-gold">Speichern</button><button type="button" class="btn btn-sm" id="mwhReset" hidden>Neuen Eintrag anlegen</button></div></form>'
        . '<p class="mwh-msg" id="mwhCardMsg" role="status" aria-live="polite"></p>'
        . '<details><summary>So geht es</summary>'
        . '<ol data-art="discord"><li>In Discord: Kanal bearbeiten, „Integrationen“, „Webhooks“, neuen Webhook anlegen und die Adresse kopieren.</li>'
        . '<li>Hier einfügen. Die Adresse wird verschlüsselt gespeichert und nie wieder angezeigt.</li></ol>'
        . '<ol data-art="telegram" hidden><li>Bei @BotFather einen Bot anlegen und den Token kopieren.</li>'
        . '<li>Den Bot in die Gruppe holen oder als Admin in den Kanal setzen.</li>'
        . '<li>Token und Chat-ID hier eintragen. Der Token wird verschlüsselt gespeichert und nie wieder angezeigt.</li></ol>'
        . '<ol data-art="web" hidden><li>Die Adresse bekommt je Nachricht einen POST (multipart): die Bilddateien „files[…]“ und den Teil „payload_json“.</li>'
        . '<li>Mit Schlüssel: Kopfzeile „X-GhostNode-Signatur: v1=…“ ist HMAC-SHA256 über Zeit aus „X-GhostNode-Zeit“, Punkt und Rumpf.</li></ol>'
        . ($owner ? '<ol data-art="chat" hidden><li>Das Systemkonto von GhostChat in den Raum einladen. Nur normale, unverschlüsselte Räume ohne Brücke erscheinen in der Liste.</li>'
            . '<li>Der Server holt die Sendung ab und postet sie innerhalb einer Minute.</li></ol>' : '')
        . '<p>Bilder anhaken und rechts „An Webhook senden“ wählen (oder an einem Bild in der Großansicht). Eine Nachricht fasst höchstens 10 Bilder; mehr oder sehr große Bilder gehen in weiteren Nachrichten. Höchstens 100 Bilder je Sendung, 10 MB je Bild und 300 Bilder am Tag.</p></details>'
        . '<details id="mwhLogBox"><summary>Verlauf (letzte 50, 30 Tage)</summary><ul class="mwh-jobs" id="mwhLog"></ul></details>'
        . ($owner ? '<details id="mwhAuditBox"><summary>Protokoll aller Konten (nur für dich)</summary><ul class="mwh-jobs" id="mwhAudit"></ul><div class="mwh-acts" id="mwhAuditNav"></div></details>' : '') . '</section>';
}

function mwh_assets_html(array $u, bool $open): string {
    $uid = (int)$u['id'];
    $data = ['hooks' => mwh_list($uid, $open), 'jobs' => mwh_jobs($uid, $open), 'open' => $open, 'textMax' => MWH_TEXT, 'selMax' => MWH_SELECT, 'proMsg' => MWH_PER_MSG, 'boxMax' => MWH_BOX_MAX, 'i18n' => mwh_i18n($open, ma_allowed($u))] + ($open ? ['tag' => 'NSFW'] : []);
    return '<link rel="stylesheet" href="assets/css/medien-webhook.css"><script type="application/json" id="mwhData">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script><script src="assets/js/medien-webhook.js"></script>';
}
