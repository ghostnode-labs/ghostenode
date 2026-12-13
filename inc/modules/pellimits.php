<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 Panel-Grenzen je Rolle (Gameserver-Panel Pelican, Plugin „User Creatable Servers“) – Webseiten-Teil.
 *
 * Die Webseite legt fest, wie viel jede Person im Panel selbst anlegen darf (Summe über ihre Server: Anzahl, CPU %, RAM, Festplatte),
 * abhängig von ihrer Rolle. Das Root-Script (ghostnode-root.sh, Block „gn-pellimits“) holt den Soll-Stand über tools/pel-limits.php
 * und trägt ihn in die Tabelle des Plugins ein; wer das Recht des Panels (panel.access) verliert oder gesperrt wird, dessen Server
 * werden im Panel gesperrt (suspendiert – nie gelöscht).
 *
 * Datenmodell des Plugins nur gelesen, nichts übernommen: github.com/pelican-dev/plugins, Ordner user-creatable-servers (Boy132,
 * GPL-3.0) – Tabelle user_resource_limits (user_id eindeutig, cpu, memory, disk, server_limit; 0 bzw. leer = unbegrenzt,
 * memory/disk in MiB wie bei Pelican-Servern). Fehlt ein Eintrag, kann die Person dort keine Server anlegen.
 *
 * Einstellung „pel_limits“ (JSON): {"tiers": {Stufe: {"roles": [Rollen-Namen], "unlimited": bool, "create": bool, "servers", "cpu", "ram_gb", "disk_gb"}},
 *                                   "manual": [Panel-Benutzer-Nummern, die der Abgleich nie anfasst]}
 * Rangfolge = Reihenfolge in PLIM_TIERS (oben = höchste Stufe). RootAdmin (/etc/ghostnode/superusers, vom Root-Script übergeben)
 * sind immer „admin“; „mitglied“ gilt für alle anderen mit dem Recht des Panels. Bei mehreren passenden Stufen gilt die höchste.
 *
 * Gameserver-Anträge (Besitzerin 2026-12-12, inc/modules/gsantrag.php): Panel-Nutzung und Anlegen sind getrennt. „create“ = false heißt: die
 * Person darf sich anmelden und eingeladene Server bedienen, aber keinen eigenen anlegen (der Abgleich entfernt dann unsere Grenzen-Zeile –
 * ohne Eintrag kann das Plugin nichts anlegen; vorhandene Server bleiben unberührt, es wird nie gesperrt). Das gilt für „mitglied“ (alle
 * anderen mit Panel-Recht). Stufe „genehmigt“ = genehmigter Antrag (1 Server, verringerte Leistung). Stufe „supporter“ = Bestand der bisherigen
 * Supporter (keine automatische Herabstufung). Beide hängen NICHT an Rollen-Namen, sondern am genehmigten Antrag (gsa_panel_tiers).
 */

require_once __DIR__ . '/gsantrag.php';

/** Stufen in Rangfolge (höchste zuerst) → Anzeige-Name */
const PLIM_TIERS = ['admin' => 'GhostNode Admin / RootAdmin', 'redakteure' => 'Redakteure', 'supporter' => 'Bestand: bisherige Supporter', 'genehmigt' => 'Genehmigter Antrag',
    'mitglied' => 'Mitglied (alle anderen mit Panel-Recht – kein Anlegen)'];
/** Stufen, die der genehmigte Antrag bestimmt (nicht Rollen-Namen) */
const PLIM_GRANT_TIERS = ['redakteure', 'supporter', 'genehmigt'];   // Besitzerin 2026-12-12: auch „redakteure“ nur über die Genehmigung (ausdrücklich per „Stufe setzen“)
const PLIM_DEFAULT = [
    'admin'      => ['roles' => ['GhostNode Admin', 'Administrator'], 'unlimited' => true,  'create' => true,  'servers' => 0, 'cpu' => 0,   'ram_gb' => 0,  'disk_gb' => 0],
    'redakteure' => ['roles' => ['Redakteure', 'Redakteur'], 'unlimited' => false, 'create' => true,  'servers' => 5, 'cpu' => 600, 'ram_gb' => 16, 'disk_gb' => 120],
    'supporter'  => ['roles' => [],                  'unlimited' => false, 'create' => true,  'servers' => 2, 'cpu' => 300, 'ram_gb' => 8,  'disk_gb' => 50],
    'genehmigt'  => ['roles' => [],                  'unlimited' => false, 'create' => true,  'servers' => 1, 'cpu' => 200, 'ram_gb' => 4,  'disk_gb' => 20],
    'mitglied'   => ['roles' => ['Mitglied'],        'unlimited' => false, 'create' => false, 'servers' => 0, 'cpu' => 0,   'ram_gb' => 0,  'disk_gb' => 0],
];
/** Obergrenzen der Eingaben (0 = unbegrenzt) */
const PLIM_MAX = ['servers' => 1000, 'cpu' => 100000, 'ram_gb' => 4096, 'disk_gb' => 100000];
const PLIM_MAX_ROLES = 10;
const PLIM_MAX_MANUAL = 500;
const PLIM_SETTING = 'pel_limits';
const PLIM_STATUS_FILE = '/var/lib/ghostnode/pellimits.json';   // schreibt das Root-Script (0640 root:<Web-Benutzer>)

/**
 * Eingabe prüfen und in die gespeicherte Form bringen. Wirft InvalidArgumentException mit deutscher Meldung.
 * $in: ['tiers' => [Stufe => [...]], 'manual' => [ids] | "1, 2, 3"]
 */
function plim_validate(array $in): array {
    $out = ['tiers' => [], 'manual' => []];
    $tiers = is_array($in['tiers'] ?? null) ? $in['tiers'] : [];
    foreach (PLIM_TIERS as $key => $label) {
        $t = is_array($tiers[$key] ?? null) ? $tiers[$key] : PLIM_DEFAULT[$key];
        $roles = $t['roles'] ?? [];
        if (is_string($roles)) $roles = explode(',', $roles);
        if (!is_array($roles)) throw new InvalidArgumentException($label . ': Rollen ungültig.');
        $clean = [];
        foreach ($roles as $r) {
            if (!is_string($r)) throw new InvalidArgumentException($label . ': Rollen ungültig.');
            $r = trim(preg_replace('/\s+/u', ' ', $r) ?? '');
            if ($r === '') continue;
            if (!preg_match('/^[\p{L}\p{N} ._+\-]{1,60}$/u', $r)) throw new InvalidArgumentException($label . ': Rollen-Name „' . mb_substr($r, 0, 60) . '“ enthält unerlaubte Zeichen.');
            $clean[mb_strtolower($r)] = $clean[mb_strtolower($r)] ?? $r;
        }
        if (count($clean) > PLIM_MAX_ROLES) throw new InvalidArgumentException($label . ': höchstens ' . PLIM_MAX_ROLES . ' Rollen.');
        if (in_array($key, PLIM_GRANT_TIERS, true)) $clean = [];   // hängt am genehmigten Antrag, nie an Rollen-Namen (Ko-fi/Supporter-Rolle gibt nichts)
        // „create“ fehlt in älteren Einstellungen → Standard der Stufe (mitglied: kein Anlegen); Admin kann immer anlegen
        $create = $key === 'admin' ? true : (array_key_exists('create', $t) ? (!empty($t['create']) && $t['create'] !== '0') : (bool)PLIM_DEFAULT[$key]['create']);
        $row = ['roles' => array_values($clean), 'unlimited' => !empty($t['unlimited']) && $t['unlimited'] !== '0', 'create' => $create];
        foreach (PLIM_MAX as $f => $max) {
            $v = $t[$f] ?? 0;
            if (is_string($v)) $v = trim($v) === '' ? '0' : trim($v);
            if (!(is_int($v) || (is_string($v) && preg_match('/^\d{1,7}$/', $v)))) throw new InvalidArgumentException($label . ': „' . $f . '“ muss eine ganze Zahl ≥ 0 sein.');
            $v = (int)$v;
            if ($v < 0 || $v > $max) throw new InvalidArgumentException($label . ': „' . $f . '“ höchstens ' . $max . '.');
            $row[$f] = $v;
        }
        $out['tiers'][$key] = $row;
    }
    $man = $in['manual'] ?? [];
    if (is_string($man)) $man = preg_split('/[\s,;]+/', trim($man), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($man)) throw new InvalidArgumentException('Manuelle Einträge ungültig.');
    $ids = [];
    foreach ($man as $m) {
        $m = is_int($m) ? (string)$m : (is_string($m) ? trim($m) : '');
        if (!preg_match('/^[1-9]\d{0,9}$/', $m) || (int)$m > 4294967295) throw new InvalidArgumentException('Manuelle Einträge: nur Panel-Benutzer-Nummern (ganze Zahlen).');
        $ids[(int)$m] = (int)$m;
    }
    if (count($ids) > PLIM_MAX_MANUAL) throw new InvalidArgumentException('Höchstens ' . PLIM_MAX_MANUAL . ' manuelle Einträge.');
    ksort($ids);
    $out['manual'] = array_values($ids);
    return $out;
}

/** gespeicherte Einstellung (kaputt/fehlend → Vorgabe der Besitzerin) */
function plim_config(): array {
    $j = json_decode(setting(PLIM_SETTING, ''), true);
    if (!is_array($j)) return plim_validate(['tiers' => PLIM_DEFAULT]);
    try { return plim_validate($j); } catch (InvalidArgumentException $e) { return plim_validate(['tiers' => PLIM_DEFAULT]); }
}

/** speichern (geprüft) + Protokoll; → Zusammenfassung der Änderung */
function plim_save(array $in, ?array $by = null): string {
    $old = plim_config();
    $new = plim_validate($in);
    if ($new === $old) return 'Panel-Grenzen unverändert.';
    set_setting(PLIM_SETTING, json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $parts = [];
    foreach (PLIM_TIERS as $k => $label) if ($new['tiers'][$k] !== $old['tiers'][$k]) $parts[] = $label . ': ' . plim_tier_text($new['tiers'][$k]) . ' (Rollen: ' . (implode(', ', $new['tiers'][$k]['roles']) ?: '–') . ')';
    $add = array_diff($new['manual'], $old['manual']); $del = array_diff($old['manual'], $new['manual']);
    if ($add) $parts[] = 'manuell neu: #' . implode(', #', $add);
    if ($del) $parts[] = 'manuell entfernt: #' . implode(', #', $del);
    audit('Panel-Grenzen geändert', implode(' · ', $parts), 'security', $by);
    return 'Panel-Grenzen gespeichert – der Server übernimmt sie innerhalb einer Minute.';
}

/** Kurztext einer Stufe, z. B. „5 Server · 600 % CPU · 16 GB RAM · 120 GB Platte“ */
function plim_tier_text(array $t): string {
    if (array_key_exists('create', $t) && !$t['create']) return 'kein eigenes Anlegen (nur Panel-Nutzung, eingeladene Server)';
    if (!empty($t['unlimited'])) return 'unbegrenzt';
    $f = fn(int $v, string $unit) => $v > 0 ? $v . $unit : 'unbegrenzt';
    return $f((int)$t['servers'], ' Server') . ' · ' . $f((int)$t['cpu'], ' % CPU') . ' · ' . $f((int)$t['ram_gb'], ' GB RAM') . ' · ' . $f((int)$t['disk_gb'], ' GB Platte');
}

/** Stufen, die zu einer Person passen (Rangfolge wie PLIM_TIERS); $super = steht in /etc/ghostnode/superusers; $grant = Stufe des genehmigten Antrags (genehmigt|supporter) oder '' */
function plim_candidates(array $cfg, array $roleNames, bool $super, string $grant = ''): array {
    $have = array_map(fn($r) => mb_strtolower(trim((string)$r)), $roleNames);
    $out = [];
    foreach (array_keys(PLIM_TIERS) as $k) {
        if ($k === 'admin' && $super) { $out[] = $k; continue; }
        if ($k === 'mitglied') { $out[] = $k; continue; }   // Grundstufe für alle mit dem Recht des Panels (kein Anlegen)
        if (in_array($k, PLIM_GRANT_TIERS, true)) { if ($grant === $k) $out[] = $k; continue; }   // nur über den genehmigten Antrag
        foreach ($cfg['tiers'][$k]['roles'] as $r) if (in_array(mb_strtolower($r), $have, true)) { $out[] = $k; break; }
    }
    return $out;
}
/** höchste passende Stufe */
function plim_effective(array $cfg, array $roleNames, bool $super, string $grant = ''): string { return plim_candidates($cfg, $roleNames, $super, $grant)[0]; }

/** Recht, das die Panel-App verlangt (eingestellt in der OIDC-App, Standard panel.access) */
function plim_perm(): string {
    $perm = 'panel.access';
    if (function_exists('oa_app_by_client')) {
        $cid = setting('pelican_oidc_client', '');
        $app = $cid !== '' ? oa_app_by_client($cid) : null;
        if ($app && !empty($app['req_perm']) && isset(PERMISSIONS[$app['req_perm']])) $perm = (string)$app['req_perm'];
    }
    return $perm;
}

/**
 * Soll-Stand für das Root-Script. $superusers = Text der RootAdmin-Liste (eine Zeile je Name, # = Kommentar).
 * Nur aktive, nicht abgelaufene Konten MIT dem Recht des Panels stehen in „users“ (Schlüssel = OIDC-„sub“ = Konto-Nummer);
 * jedes mit GhostNode verknüpfte Panel-Konto, das hier fehlt, gilt als „Recht entzogen/gesperrt“.
 * Werte in Pelican-Einheiten: memory/disk MiB, cpu %, 0 = unbegrenzt.
 */
function plim_export(string $superusers): array {
    $cfg = plim_config();
    $supers = [];
    foreach (preg_split('/\R/', $superusers) as $l) { $l = strtolower(ltrim(trim($l), '@')); if ($l !== '' && $l[0] !== '#') $supers[$l] = true; }
    $perm = plim_perm();
    $tiers = [];
    foreach (PLIM_TIERS as $k => $label) {
        $t = $cfg['tiers'][$k]; $u = !empty($t['unlimited']);
        $tiers[] = ['key' => $k, 'create' => (bool)$t['create'], 'servers' => $u ? 0 : $t['servers'], 'cpu' => $u ? 0 : $t['cpu'], 'memory' => $u ? 0 : $t['ram_gb'] * 1024, 'disk' => $u ? 0 : $t['disk_gb'] * 1024];
    }
    $grants = [];
    try { $grants = gsa_panel_tiers(); } catch (Throwable $e) { error_log('pellimits: ' . $e->getMessage()); throw new RuntimeException('Anträge nicht lesbar – Soll-Stand nicht erzeugt.'); }   // nichts ändern statt Stufen verlieren
    $locked = [];
    try { $locked = gsa_locked(); } catch (Throwable $e) { error_log('pellimits: ' . $e->getMessage()); throw new RuntimeException('Anträge nicht lesbar – Soll-Stand nicht erzeugt.'); }
    $permCache = [];
    $users = []; $lock = [];
    $rows = site_db()->query('SELECT u.id, u.username, u.active, u.expires_at, u.role_id FROM users u ORDER BY u.id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        if (!(int)$r['active'] || user_expired($r)) continue;
        $ban = gsa_ban_state((int)$r['id']);
        if ($ban === null) throw new RuntimeException('Bann-Liste nicht lesbar – Soll-Stand nicht erzeugt (nichts wird geändert).');   // nie „alle fehlen“ → nie alle sperren
        if ($ban) continue;   // gesperrt/gebannt → fehlt im Export → der Abgleich sperrt die Server (nie löschen); Bann vorbei → wieder drin
        // mehrere Rollen: Recht aus allen Rollen, Stufe = großzügigste passende Stufe über alle Rollennamen (plim_candidates nimmt die höchste)
        $rr = roles_user_reconcile((int)$r['id'], (int)$r['role_id']);
        [$have, $sysRole] = roles_perms_of($rr, $r);   // 👑 RootAdmin: alle Rechte (inc/core/roles.php)
        if (!in_array($perm, $have, true)) continue;
        $names = array_map(fn($x) => (string)$x['name'], $rr);
        if (in_array(1, array_map(fn($x) => (int)$x['id'], $rr), true)) { $names[] = 'Administrator'; $names[] = 'Admin'; }   // Rolle 1 heißt seit Migration 12 „Admin“
        $grant = $grants[(int)$r['id']] ?? '';
        // Sicherheitsprüfung 2026-12-12 (Besitzerin: eigener Server NUR nach Antrag + Genehmigung, dann genau 1 Server): Rollen-NAMEN geben ohne
        // Systemrolle gar keine Stufe – sonst käme, wer Rollen verwalten darf, per Rollenname („Redakteure“, „Administrator“ …) an gameserver.approve
        // vorbei. Die Stufe kommt allein aus der Genehmigung (genehmigt; höher nur ausdrücklich per „Stufe setzen“), „admin“ nur für RootAdmin
        // (Liste von root) und Systemrollen (die ohnehin alle Rechte haben, auch gameserver.approve).
        if (!$sysRole) $names = [];
        else $names[] = 'Administrator';   // jede Systemrolle (Admin, SuperAdmin …) hat alle Rechte → Stufe „admin“ (sofern so eingestellt)
        $cand = plim_candidates($cfg, array_values(array_unique($names)), isset($supers[strtolower((string)$r['username'])]), $grant);
        $users[(string)(int)$r['id']] = $cand;
        if (isset($locked[(int)$r['id']]) && $grant === '' && $cand[0] !== 'admin') $lock[] = (string)(int)$r['id'];   // Genehmigung zurückgezogen → eigene Server sperren
    }
    // v 2 (Sicherheitsprüfung 2026-12-12): Stufen tragen „create“. Ein älteres Root-Script (nur v 1) kennt „create“ nicht und läse die
    // Stufe „mitglied“ (0/0/0/0) als UNBEGRENZT – es lehnt v 2 ab und ändert dann nichts, bis „ghostnode update“ es erneuert.
    // „lock“ (v 2): Konten mit zurückgezogener Genehmigung – Panel nutzen ja (Stufe „mitglied“), ihre EIGENEN Server sperrt der Abgleich (nie löschen)
    return ['v' => 2, 'ok' => true, 'perm' => $perm, 'tiers' => $tiers, 'users' => (object)$users, 'lock' => $lock, 'manual' => $cfg['manual']];
}

/** Ergebnis eines Abgleichs (vom Root-Script) ins Protokoll – nur Änderungen; → Anzahl Einträge */
function plim_log(array $r): int {
    $who = function ($sub): string {
        if (!preg_match('/^\d{1,12}$/', (string)$sub)) return '?';
        $u = user_load((int)$sub);
        return $u ? '@' . $u['username'] : '#' . $sub;
    };
    $root = ['id' => null, 'username' => 'ghostnode-root'];
    $n = 0;
    $lists = ['suspended' => ['Panel-Server gesperrt', 'Recht „Panel“ entzogen, Gameserver-Genehmigung zurückgezogen oder Konto gesperrt'], 'unsuspended' => ['Panel-Server freigegeben', 'Recht bzw. Genehmigung wieder da'],
        'over' => ['Panel: mehr Server als erlaubt', 'nichts gelöscht – bitte selbst klären']];
    foreach ($lists as $k => [$action, $why]) {
        foreach ((array)($r[$k] ?? []) as $x) {
            if (!is_array($x)) continue;
            $detail = $who($x['sub'] ?? '') . ' (Panel-Benutzer #' . (int)($x['user'] ?? 0) . ')';
            if (isset($x['server'])) $detail .= ' · Server #' . (int)$x['server'];
            if ($k === 'over') $detail .= ' · ' . (int)($x['servers'] ?? 0) . ' Server, erlaubt ' . (int)($x['allowed'] ?? 0);
            audit($action, $detail . ' · ' . $why, $k === 'unsuspended' ? 'info' : 'security', $root);
            $n++;
        }
    }
    $set = array_values(array_filter((array)($r['limits'] ?? []), 'is_array'));
    if ($set) {
        $txt = implode(', ', array_map(fn($x) => $who($x['sub'] ?? '') . '→' . preg_replace('/[^a-z]/', '', (string)($x['tier'] ?? '')), array_slice($set, 0, 20)));
        audit('Panel-Grenzen übernommen', count($set) . ' Konto/Konten: ' . $txt, 'info', $root);
        $n++;
    }
    return $n;
}

/** Stand des letzten Abgleichs (für die Karte) oder null */
function plim_status(string $file = PLIM_STATUS_FILE): ?array {
    if (!@is_readable($file)) return null;
    $j = json_decode((string)@file_get_contents($file), true);
    return is_array($j) ? $j : null;
}
