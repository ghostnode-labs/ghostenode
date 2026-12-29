<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostBuild (pcbau.php): Setups prüfen, je Konto speichern und per Zufallslink zum Ansehen teilen.
 * Tabellen (Migration 45): pcbau_setups (ein Setup je Zeile als JSON, Teilen-Adresse nur als Prüfsumme), pcbau_bremse.
 * Alles gehört zu genau einem Konto: jede Funktion bekommt die Konto-Nummer ($uid) ausdrücklich.
 * Teile-Namen kommen aus fremden Daten und von Nutzern: Ausgaben immer maskieren.
 */
require_once __DIR__ . '/../core/common.php';
require_once __DIR__ . '/pcbau_daten.php';

const PB_MAX_SETUPS = 30;
const PB_MAX_TEILE = 60;
const PB_MAX_BYTES = 30000;
const PB_MAX_CENTS = 100000000;   // 1.000.000,00
const PB_PRO_MINUTE = 40;

/**
 * Felder selbst eingetragener Teile (alle freiwillig): [Schlüssel, Beschriftung, Art, Zusatz].
 * Arten: zahl [min, max] · text [Länge] · wahl [Werte] · mehr [Werte] · janein. Dieselbe Liste baut das Formular und prüft auf dem Server.
 */
function pb_eigen_felder(string $kat): array {
    $sockel = ['AM5', 'AM4', 'LGA 1851', 'LGA 1700', 'LGA 1200', 'LGA 1151', 'sTR5', 'sTRX4'];
    $ff = ['Mini-ITX', 'Micro ATX', 'ATX', 'EATX'];
    $ddr = ['DDR5', 'DDR4', 'DDR3'];
    $ntf = ['ATX', 'SFX', 'SFX-L', 'TFX', 'Flex ATX'];
    $aus = ['hdmi' => 'HDMI', 'dp' => 'DisplayPort', 'usbc' => 'USB-C', 'dvi' => 'DVI', 'vga' => 'VGA'];
    return match ($kat) {
        'cpu' => [['s', 'Sockel', 'wahl', $sockel], ['tdp', 'TDP (W)', 'zahl', [5, 500]], ['rt', 'Speichertypen', 'mehr', $ddr], ['igj', 'Grafikeinheit eingebaut', 'janein', null], ['k', 'Kühler liegt bei', 'janein', null]],
        'mb' => [['s', 'Sockel', 'wahl', $sockel], ['ff', 'Formfaktor', 'wahl', $ff], ['rt', 'RAM-Typ', 'wahl', $ddr], ['sl', 'RAM-Steckplätze', 'zahl', [1, 16]], ['rm', 'RAM höchstens (GB)', 'zahl', [1, 8192]], ['m2n', 'M.2-Steckplätze', 'zahl', [0, 8]], ['sa', 'SATA-Anschlüsse', 'zahl', [0, 24]]],
        'ram' => [['rt', 'RAM-Typ', 'wahl', $ddr], ['q', 'Riegel im Satz', 'zahl', [1, 16]], ['gb', 'Größe gesamt (GB)', 'zahl', [1, 1024]], ['so', 'Notebook-Speicher (SO-DIMM)', 'janein', null]],
        'gpu' => [['len', 'Länge (mm)', 'zahl', [50, 500]], ['sw', 'Slot-Breite', 'zahl', [1, 6]], ['tdp', 'Verbrauch (W)', 'zahl', [5, 900]], ['p8', 'PCIe-Stecker 6/8-Pin', 'zahl', [0, 6]], ['x6', '12V-2x6-Stecker', 'zahl', [0, 2]], ['o', 'Ausgänge', 'mehr', array_keys($aus)]],
        'ssd' => [['ff', 'Bauform', 'wahl', ['M.2-2280', 'M.2-2230', 'M.2-2242', 'M.2-22110', '2.5"', '3.5"', 'PCIe']], ['if', 'Schnittstelle', 'wahl', ['M.2 PCIe 5.0 x4', 'M.2 PCIe 4.0 x4', 'M.2 PCIe 3.0 x4', 'M.2 SATA', 'SATA 6.0 Gb/s']], ['gb', 'Größe (GB)', 'zahl', [1, 100000]]],
        'psu' => [['w', 'Leistung (W)', 'zahl', [50, 3000]], ['ff', 'Formfaktor', 'wahl', $ntf], ['len', 'Länge (mm)', 'zahl', [50, 300]], ['eps', 'CPU-Stecker (EPS)', 'zahl', [0, 8]], ['p8', 'PCIe-Stecker 6+2', 'zahl', [0, 24]], ['hp', '12V-2x6 / 12VHPWR', 'zahl', [0, 8]]],
        'case' => [['mb', 'Passende Mainboards', 'mehr', $ff], ['gl', 'Grafikkarte höchstens (mm)', 'zahl', [100, 700]], ['ch', 'Kühlerhöhe höchstens (mm)', 'zahl', [30, 250]], ['sl', 'Erweiterungs-Slots', 'zahl', [1, 12]], ['pf', 'Netzteil-Formfaktoren', 'mehr', $ntf], ['pl', 'Netzteil höchstens (mm)', 'zahl', [80, 450]], ['b2', '2,5″-Plätze', 'zahl', [0, 24]], ['b3', '3,5″-Plätze', 'zahl', [0, 24]]],
        'cooler' => [['s', 'Sockel', 'mehr', $sockel], ['w', 'Wasserkühlung', 'janein', null], ['ht', 'Höhe (mm)', 'zahl', [20, 200]], ['rad', 'Radiator (mm)', 'zahl', [80, 480]]],
        'fan' => [['sz', 'Größe (mm)', 'zahl', [40, 420]], ['q', 'Lüfter je Packung', 'zahl', [1, 12]]],
        'monitor' => [['in', 'Größe (Zoll)', 'zahl', [5, 100]], ['o', 'Anschlüsse', 'mehr', array_keys($aus)]],
        default => [],
    };
}

/** Text ohne Steuerzeichen, gekürzt */
function pb_text($v, int $len): string {
    if (!is_string($v)) return '';
    return mb_substr(trim((string)preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($v))), 0, $len);
}
/** Ganzzahl (auch als Zeichenkette aus JSON) im Bereich, sonst null */
function pb_cents($v): ?int { return is_int($v) && $v >= 0 && $v <= PB_MAX_CENTS ? $v : null; }

/** Kennungen einer Kategorie aus den Daten: id => Teil */
function pb_teile(string $kat): array {
    static $c = [];
    if (!isset(PCT_KATS[$kat])) return [];
    if (!isset($c[$kat])) {
        $c[$kat] = [];
        $d = json_decode((string)@file_get_contents(PCT_DIR . '/' . $kat . '.json'), true);
        foreach ((array)($d['teile'] ?? []) as $t) $c[$kat][(string)$t['i']] = $t;
    }
    return $c[$kat];
}

/** Werte eines selbst eingetragenen Teils: nur bekannte Felder, nur passende Werte */
function pb_eigen(string $kat, $raw): array {
    if (!is_array($raw)) throw new InvalidArgumentException('Eigenes Teil: Angaben fehlen.');
    $o = ['n' => pb_text($raw['n'] ?? '', 120)];
    if ($o['n'] === '') throw new InvalidArgumentException('Eigenes Teil: Der Name fehlt.');
    if (($h = pb_text($raw['h'] ?? '', 60)) !== '') $o['h'] = $h;
    foreach (pb_eigen_felder($kat) as [$k, , $art, $zu]) {
        $v = $raw[$k] ?? null;
        if ($v === null || $v === '') continue;
        if ($art === 'zahl' && (is_int($v) || is_float($v)) && $v >= $zu[0] && $v <= $zu[1]) $o[$k] = $v;
        elseif ($art === 'janein' && ($v === 0 || $v === 1)) $o[$k] = $v;
        elseif ($art === 'wahl' && is_string($v) && in_array($v, $zu, true)) $o[$k] = $v;
        elseif ($art === 'mehr' && is_array($v)) { $l = array_values(array_unique(array_filter($v, fn($x) => is_string($x) && in_array($x, $zu, true)))); if ($l) $o[$k] = $l; }
        else throw new InvalidArgumentException('Eigenes Teil: ungültiger Wert bei „' . $k . '“.');
    }
    return $o;
}

/** Setup streng prüfen und auf die bekannten Felder bringen. Kennungen müssen in den Daten stehen. */
function pb_pruefe_setup($raw): array {
    if (is_string($raw)) {
        if (strlen($raw) > PB_MAX_BYTES) throw new InvalidArgumentException('Das Setup ist zu groß.');
        $raw = json_decode($raw, true, 8);
    }
    if (!is_array($raw) || ($raw['v'] ?? null) !== 1 || !is_array($raw['teile'] ?? null)) throw new InvalidArgumentException('Das ist kein gültiges Setup.');
    if (count($raw['teile']) > PB_MAX_TEILE) throw new InvalidArgumentException('Zu viele Teile (höchstens ' . PB_MAX_TEILE . ').');
    $out = ['v' => 1, 'name' => pb_text($raw['name'] ?? '', 80) ?: 'Mein Setup', 'budget' => pb_cents($raw['budget'] ?? null), 'marke' => pb_text($raw['marke'] ?? '', 60), 'teile' => []];
    $einzeln = [];
    foreach ($raw['teile'] as $e) {
        $kat = is_array($e) && is_string($e['k'] ?? null) ? $e['k'] : '';
        if (!isset(PCT_KATS[$kat])) throw new InvalidArgumentException('Unbekannte Kategorie.');
        if (!PCT_KATS[$kat][2]) { if (isset($einzeln[$kat])) throw new InvalidArgumentException(PCT_KATS[$kat][1] . ' kann nur einmal gewählt werden.'); $einzeln[$kat] = true; }
        $q = $e['q'] ?? 1;
        if (!is_int($q) || $q < 1 || $q > 16 || (!PCT_KATS[$kat][2] && $q !== 1)) throw new InvalidArgumentException('Ungültige Menge.');
        $z = ['k' => $kat, 'q' => $q, 'p' => pb_cents($e['p'] ?? null)];
        if (isset($e['own'])) $z['own'] = pb_eigen($kat, $e['own']);
        else {
            $i = is_string($e['i'] ?? null) ? $e['i'] : '';
            if ($i === '' || !isset(pb_teile($kat)[$i])) throw new InvalidArgumentException('Ein Teil gibt es in den Daten nicht (' . PCT_KATS[$kat][1] . ').');
            $z['i'] = $i;
        }
        $out['teile'][] = $z;
    }
    if (strlen((string)json_encode($out, JSON_UNESCAPED_UNICODE)) > PB_MAX_BYTES) throw new InvalidArgumentException('Das Setup ist zu groß.');
    return $out;
}

// ---------- Speichern ----------

/** Änderungen je Konto und Minute begrenzen */
function pb_bremse(int $uid): void {
    if ($uid <= 0) throw new InvalidArgumentException('Bitte anmelden.');
    $db = site_db(); $minute = intdiv(time(), 60);
    $db->prepare('INSERT OR IGNORE INTO pcbau_bremse (user_id, minute, hits) VALUES (?, ?, 0)')->execute([$uid, $minute]);
    $db->prepare('UPDATE pcbau_bremse SET hits = 0, minute = ? WHERE user_id = ? AND minute <> ?')->execute([$minute, $uid, $minute]);
    $st = $db->prepare('UPDATE pcbau_bremse SET hits = hits + 1 WHERE user_id = ? AND hits < ?');
    $st->execute([$uid, PB_PRO_MINUTE]);
    if ($st->rowCount() < 1) throw new InvalidArgumentException('Zu viele Änderungen – bitte eine Minute warten.');
}

function pb_row(int $uid, int $id): array {
    $st = site_db()->prepare('SELECT * FROM pcbau_setups WHERE id = ? AND user_id = ?'); $st->execute([$id, $uid]);
    $r = $st->fetch(); $st->closeCursor();
    if (!$r) throw new InvalidArgumentException('Dieses Setup gibt es nicht.');
    return $r;
}

function pb_count(int $uid): int {
    $st = site_db()->prepare('SELECT COUNT(*) FROM pcbau_setups WHERE user_id = ?'); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}

/** Liste eines Kontos, neueste zuerst: [{id, name, updated, geteilt, setup}] */
function pb_liste(int $uid): array {
    $st = site_db()->prepare('SELECT id, name, data, share, updated FROM pcbau_setups WHERE user_id = ? ORDER BY updated DESC, id DESC'); $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $s = json_decode((string)$r['data'], true);
        $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'updated' => (int)$r['updated'], 'geteilt' => $r['share'] !== null, 'setup' => is_array($s) ? $s : null];
    }
    return $out;
}

/** Neu anlegen ($id = 0) oder überschreiben; Rückgabe: Nummer */
function pb_speichern(int $uid, int $id, $raw): int {
    pb_bremse($uid);
    $s = pb_pruefe_setup($raw);
    $data = json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $db = site_db();
    if ($id > 0) {
        pb_row($uid, $id);
        $db->prepare('UPDATE pcbau_setups SET name = ?, data = ?, updated = ? WHERE id = ? AND user_id = ?')->execute([$s['name'], $data, time(), $id, $uid]);
        return $id;
    }
    if (pb_count($uid) >= PB_MAX_SETUPS) throw new InvalidArgumentException('Höchstens ' . PB_MAX_SETUPS . ' Setups je Konto – bitte erst eines löschen.');
    $db->prepare('INSERT INTO pcbau_setups (user_id, name, data, created, updated) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $s['name'], $data, time(), time()]);
    return (int)$db->lastInsertId();
}

function pb_umbenennen(int $uid, int $id, string $name): void {
    pb_bremse($uid);
    $name = pb_text($name, 80);
    if ($name === '') throw new InvalidArgumentException('Bitte einen Namen eingeben.');
    $s = json_decode((string)pb_row($uid, $id)['data'], true) ?: [];
    $s['name'] = $name;
    site_db()->prepare('UPDATE pcbau_setups SET name = ?, data = ?, updated = ? WHERE id = ? AND user_id = ?')
        ->execute([$name, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time(), $id, $uid]);
}

function pb_kopieren(int $uid, int $id): int {
    pb_bremse($uid);
    $r = pb_row($uid, $id);
    if (pb_count($uid) >= PB_MAX_SETUPS) throw new InvalidArgumentException('Höchstens ' . PB_MAX_SETUPS . ' Setups je Konto – bitte erst eines löschen.');
    $s = json_decode((string)$r['data'], true) ?: [];
    $s['name'] = mb_substr($r['name'], 0, 72) . ' (Kopie)';
    site_db()->prepare('INSERT INTO pcbau_setups (user_id, name, data, created, updated) VALUES (?, ?, ?, ?, ?)')
        ->execute([$uid, $s['name'], json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time(), time()]);
    return (int)site_db()->lastInsertId();
}

function pb_loeschen(int $uid, int $id): void {
    pb_bremse($uid);
    pb_row($uid, $id);
    site_db()->prepare('DELETE FROM pcbau_setups WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
}

/** Neue Teilen-Adresse (ersetzt eine frühere). Gespeichert wird nur die Prüfsumme. */
function pb_teilen(int $uid, int $id): string {
    pb_bremse($uid);
    pb_row($uid, $id);
    $token = bin2hex(random_bytes(16));
    site_db()->prepare('UPDATE pcbau_setups SET share = ? WHERE id = ? AND user_id = ?')->execute([hash('sha256', $token), $id, $uid]);
    return $token;
}
function pb_teilen_aus(int $uid, int $id): void {
    pb_bremse($uid);
    pb_row($uid, $id);
    site_db()->prepare('UPDATE pcbau_setups SET share = NULL WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
}

/** Geteiltes Setup zu einer Adresse; null = unbekannt, widerrufen oder das Konto ist gesperrt */
function pb_geteilt(string $token): ?array {
    if (!preg_match('/^[0-9a-f]{32}$/D', $token)) return null;
    $st = site_db()->prepare('SELECT s.user_id, s.data FROM pcbau_setups s JOIN users u ON u.id = s.user_id WHERE s.share = ? AND u.active = 1'); $st->execute([hash('sha256', $token)]);
    $r = $st->fetch(); $st->closeCursor();
    if (!$r) return null;
    require_once __DIR__ . '/bans.php';
    if (ban_user_banned((int)$r['user_id'])) return null;
    $s = json_decode((string)$r['data'], true);
    return is_array($s) ? $s : null;
}

// ---------- Auskunft und Konto löschen ----------

function pb_export_user(int $uid): array {
    $out = [];
    foreach (pb_liste($uid) as $r) $out[] = ['name' => $r['name'], 'geaendert' => date('c', $r['updated']), 'per_link_geteilt' => $r['geteilt'], 'setup' => $r['setup']];
    return $out;
}
function pb_delete_user(int $uid): void {
    foreach (['pcbau_setups', 'pcbau_bremse'] as $t) site_db()->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$uid]);
}

/** Zeilen für die Ansicht eines geteilten Setups: [[Kategorie, Name, Menge, Preis je Stück in Cent|null]] in Seitenreihenfolge */
function pb_zeilen(array $s): array {
    $out = [];
    foreach (PCT_KATS as $kat => $k) {
        foreach ((array)($s['teile'] ?? []) as $e) {
            if (($e['k'] ?? '') !== $kat) continue;
            $name = isset($e['own']) ? (string)($e['own']['n'] ?? '') . ' (selbst eingetragen)' : (string)(pb_teile($kat)[(string)($e['i'] ?? '')]['n'] ?? 'Teil nicht mehr in den Daten');
            $out[] = [$k[1], $name, (int)($e['q'] ?? 1), isset($e['p']) ? (int)$e['p'] : null];
        }
    }
    return $out;
}
function pb_euro(int $cents): string { return number_format($cents / 100, 2, ',', '.') . ' €'; }
