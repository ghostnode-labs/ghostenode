<?php
/**
 * 9.4 Marktplatz-Startseite „⭐ Start / Hauptdownloads“: alle GhostNode-Downloads auf einen Blick.
 *
 * Quelle: die bereits zwischengespeicherten GitHub-Releases (rel_fetch() in releases.php, 30 min) – es gibt keine neuen
 * Abrufe. Dateien werden am Namen erkannt, nicht fest eingetragen: neue Dateien (z. B. weitere *.unitypackage) erscheinen
 * von selbst. Eine passende „<Datei>.sig“ am Release zeigt das Abzeichen „.sig vorhanden“ (die App prüft sie).
 * Admin (Recht market.manage): Karten anpinnen/ausblenden und eigene Download-Einträge ergänzen – Tabelle mkt_start (additiv).
 * 18+-Inhalte gibt es hier nicht (Texte werden mit mkt_adult_hit() geprüft, Marktplatz-Treffer gefiltert).
 */
require_once __DIR__ . '/market2.php';
require_once __DIR__ . '/releases.php';
require_once __DIR__ . '/fdroid.php';
require_once __DIR__ . '/siglist.php';

const MKS_OWN_HOSTS = ['ghostnode-labs.dev', 'www.ghostnode-labs.dev'];
const MKS_MAX_ROWS = 200;

function mks_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    $db->exec("CREATE TABLE IF NOT EXISTS mkt_start (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, ref TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, by_user INTEGER NOT NULL DEFAULT 0, UNIQUE (kind, ref))");
}

/** Dateiname → [Gruppe, Beschriftung] oder null (Meta-Dateien). Gruppe: vrc | watch | deck | twitch | pet | woltlab | unity:<Name> | other */
function mks_classify(string $n): ?array {
    if (preg_match('/\.(sig|blockmap|yml|yaml|sha256|sha256sum|txt)$/i', $n) || sigl_is_list_name($n)) return null;   // Begleitdateien (.sig, -signaturen.json) sind keine Downloads
    if (preg_match('/\.unitypackage$/i', $n)) return ['unity:' . substr($n, 0, -13), '📦 Unity-Paket'];
    if (preg_match('/WatchFace/i', $n) && preg_match('/\.apk$/i', $n)) return ['watch', '🕒 Zifferblatt (Wear OS)'];
    if (preg_match('/Watch/i', $n) && preg_match('/\.apk$/i', $n)) return ['watch', '⌚ Uhr-App (Wear OS)'];
    if (preg_match('/^Nexus-Pet.*\.apk$/i', $n)) return ['pet', '🐾 Android'];
    if (preg_match('/Twitch-Extension.*\.zip$/i', $n)) return ['twitch', '🟣 Erweiterung (ZIP)'];
    if (preg_match('/^GhostNode-WoltLab-Style-.*\.tar$/i', $n)) return ['woltlab', '🎨 Style ' . trim(preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string)preg_replace('/^GhostNode-WoltLab-Style-|\.tar$/i', '', $n)))];
    if (preg_match('/^GhostNode-WoltLab-.*\.tar$/i', $n)) return ['woltlab', '🧩 Plugin ' . str_replace('-', ' ', (string)preg_replace('/^GhostNode-WoltLab-|\.tar$/i', '', $n))];
    if (preg_match('/\.streamDeckPlugin$/i', $n)) return ['deck', '🎛 Stream-Deck-Plugin'];
    if (preg_match('/-Setup\.exe$/i', $n)) return ['vrc', '🪟 Windows – Installer'];
    if (preg_match('/-portable\.exe$/i', $n)) return ['vrc', '🧳 Windows – portable'];
    if (preg_match('/\.AppImage$/i', $n)) return ['vrc', '🐧 Linux – AppImage'];
    if (preg_match('/linux.*\.tar\.gz$/i', $n)) return ['vrc', '🐧 Linux – tar.gz'];
    if (preg_match('/\.dmg$/i', $n)) return ['vrc', preg_match('/arm64/i', $n) ? '🍎 macOS – Apple Silicon' : '🍎 macOS – Intel'];
    if (preg_match('/android\.apk$/i', $n)) return ['vrc', '📱 Android'];
    return ['other', '📄 Datei'];
}

function mks_unity_title(string $base): string { return trim(preg_replace('/[-_]+/', ' ', preg_replace('/^GhostNode[-_]/i', '', $base)) ?? $base); }

/** Dateiliste eines Release-Eintrags → files[] mit sig-Abzeichen */
function mks_file(array $a, array $names, ?array $list = null): array {
    $inList = sigl_covers($list, $a);   // signiert = eigene .sig ODER in der gültig signierten Prüfliste
    return ['name' => $a['name'], 'url' => $a['url'], 'size' => (int)$a['size'], 'sig' => $inList || isset($names[$a['name'] . '.sig']), 'sig_url' => $names[$a['name'] . '.sig'] ?? '', 'in_list' => $inList];
}

/** Karten aus den (zwischengespeicherten) Release-Daten. $status = rel_status()-Ergebnis (für Tests ersetzbar). */
function mks_auto_cards(array $status, ?callable $listFor = null): array {
    $listFor = $listFor ?? fn(array $r) => sigl_for_release($r['assets'], (string)$r['v']);   // r → [geprüfte Liste|null, Datei-URL|'']
    $cards = [];
    $card = function (string $key, string $icon, string $title, string $desc, array $r) use (&$cards) {
        $cards[$key] = ['list_url' => '', 'key' => $key, 'icon' => $icon, 'title' => $title, 'desc' => $desc, 'version' => $r['v'], 'date' => (int)$r['date'], 'rel_url' => $r['url'], 'files' => [], 'manual' => false, 'id' => 0];
    };
    $vrc = $status['vrc'] ?? null;
    if ($vrc && $vrc['v'] !== '') {
        $names = []; foreach ($vrc['assets'] as $a) $names[$a['name']] = $a['url'];
        [$list, $listUrl] = $listFor($vrc);
        $META = [
            'vrc'    => ['🥽', 'VRC Nexus', 'Der Begleiter für VRChat: Windows (Installer, portable), Linux, macOS und Android.'],
            'watch'  => ['⌚', 'VRC Nexus Watch + Zifferblatt', 'Wear-OS-App (Puls, Panic, Schnellaktionen) und das Zifferblatt „VRC Nexus“.'],
            'deck'   => ['🎛', 'Stream-Deck-Plugin', 'Doppelklicken – die Stream-Deck-App installiert das Plugin.'],
            'twitch' => ['🟣', 'Twitch-Panel', 'Erweiterung für Streamer: in der Twitch-Entwicklerkonsole hochladen.'],
            'pet'    => ['🐾', 'Nexus Pet', 'Eigene Android-App: ein virtuelles Haustier (Geistling).'],
            'woltlab' => ['🧩', 'WoltLab Suite', 'Pakete für Foren mit WoltLab Suite 6: im ACP unter Pakete → Paket hochladen installieren.'],
            'other'  => ['🗂', 'Weitere Dateien', 'Weitere Dateien am aktuellen VRC-Nexus-Release.'],
        ];
        foreach ($vrc['assets'] as $a) {
            $c = mks_classify($a['name']);
            if (!$c) continue;
            [$g, $label] = $c;
            if (!isset($cards[$g])) {
                if (str_starts_with($g, 'unity:')) $card($g, '📦', mks_unity_title(substr($g, 6)), 'Unity-Paket für Welt- und Avatar-Ersteller (in Unity: Assets → Import Package → Custom Package).', $vrc);
                else $card($g, $META[$g][0], $META[$g][1], $META[$g][2], $vrc);
            }
            $cards[$g]['files'][] = ['label' => $label] + mks_file($a, $names, $list);
            if ($list && $listUrl !== '') $cards[$g]['list_url'] = $listUrl;
        }
    }
    foreach (['d2' => ['💠', 'D2 Nexus', 'Destiny-2-Begleiter für Windows: Inventar, Loadouts, Wochen-Reset, Clan-Chat.'],
              'bot' => ['🤖', 'Discord-Bot', 'Der GhostNode-Discord-Bot als ZIP zum Selbst-Hosten (Node.js ≥ 22).']] as $id => [$ic, $title, $desc]) {
        $r = $status[$id] ?? null;
        if (!$r || $r['v'] === '') continue;
        $names = []; foreach ($r['assets'] as $a) $names[$a['name']] = $a['url'];
        [$list, $listUrl] = $listFor($r);
        $card($id, $ic, $title, $desc, $r);
        foreach ($r['assets'] as $a) {
            if (!mks_classify($a['name'])) continue;
            $cards[$id]['files'][] = ['label' => '⬇ ' . preg_replace('/^.*\./', '.', $a['name'])] + mks_file($a, $names, $list);
            if ($list && $listUrl !== '') $cards[$id]['list_url'] = $listUrl;
        }
    }
    return array_values(array_filter($cards, fn($c) => $c['files']));
}

/** 9.6: Karte „F-Droid-Paketquelle“ – nur, wenn der Server sie veröffentlicht hat (fdroid/status.json + index-v2.json) */
function mks_fdroid_card(?array $fd = null): ?array {
    $fd = $fd ?? fd_info();
    if (empty($fd['published'])) return null;
    $n = count($fd['apps']);
    return ['key' => 'fdroid', 'icon' => '📦', 'title' => 'F-Droid-Paketquelle', 'desc' => 'Alle GhostNode-Android-Apps über die F-Droid-App: einmal hinzufügen (QR-Code), Updates kommen automatisch'
        . ($n ? ' – ' . $n . ' App' . ($n === 1 ? '' : 's') . '.' : '.'), 'version' => '', 'date' => (int)$fd['updated'], 'rel_url' => '', 'manual' => false, 'id' => 0,
        'files' => [['label' => '📦 F-Droid', 'name' => 'Paketquelle hinzufügen', 'url' => 'fdroid.php', 'size' => 0, 'sig' => false, 'sig_url' => '']]];
}

function mks_rows(string $kind = ''): array {
    mks_schema();
    $st = site_db()->prepare('SELECT * FROM mkt_start' . ($kind !== '' ? ' WHERE kind = ?' : '') . ' ORDER BY id');
    $st->execute($kind !== '' ? [$kind] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** erlaubte Download-Adresse: https, github.com/ghostnode-labs/… oder /uploads/ der eigenen Seite; keine Zugangsdaten, Ports, Umwege */
function mks_url_ok(string $u): bool {
    if ($u === '' || strlen($u) > 500 || !preg_match('#^https://[a-z0-9.-]+(/[A-Za-z0-9._~%/+@-]*)?(\?[A-Za-z0-9._~%/+=&-]*)?$#D', $u)) return false;
    $p = parse_url($u);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['port'])) return false;
    $host = $p['host'] ?? ''; $path = (string)($p['path'] ?? '');
    if (preg_match('#(^|/)\.\.?(/|$)|%2e|%2f|%5c|//#i', $path)) return false;
    if ($host === 'github.com') return (bool)preg_match('#^/ghostnode-labs/[^/]+#', $path);
    if (in_array($host, MKS_OWN_HOSTS, true)) return (bool)preg_match('#^/uploads/[^/]+#', $path);
    return false;
}

function mks_require_manage(?array $by = null): array {
    $by = $by ?? current_user();
    if (!$by || !in_array('market.manage', (array)($by['permissions'] ?? []), true)) throw new InvalidArgumentException('Keine Berechtigung.');
    return $by;
}
function mks_ref_ok(string $ref): bool { return (bool)preg_match('/^[A-Za-z0-9:._ -]{1,120}$/D', $ref); }

/** Karte anpinnen / ausblenden (on = false hebt auf) */
function mks_flag(string $kind, string $ref, bool $on, array $by): void {
    mks_require_manage($by);
    if (!in_array($kind, ['pin', 'hide', 'official'], true) || !mks_ref_ok($ref) || ($kind === 'official' && !str_starts_with($ref, 'discord-layout:'))) throw new InvalidArgumentException('Ungültige Angabe.');
    mks_schema();
    $db = site_db();
    if (!$on) { $db->prepare('DELETE FROM mkt_start WHERE kind = ? AND ref = ?')->execute([$kind, $ref]); return; }
    if (count(mks_rows()) >= MKS_MAX_ROWS) throw new InvalidArgumentException('Zu viele Einträge.');
    $db->prepare('DELETE FROM mkt_start WHERE kind = ? AND ref = ?')->execute([$kind, $ref]);
    $db->prepare('INSERT INTO mkt_start (kind, ref, created, by_user) VALUES (?, ?, ?, ?)')->execute([$kind, $ref, time(), (int)$by['id']]);
}

/** eigener Download-Eintrag */
function mks_add(string $title, string $desc, string $url, array $by): int {
    mks_require_manage($by);
    $title = mkt_text($title, 80); $desc = mkt_text($desc, 300); $url = trim($url);
    if ($title === '') throw new InvalidArgumentException('Titel fehlt.');
    if (!mks_url_ok($url)) throw new InvalidArgumentException('Adresse nicht erlaubt: nur https://github.com/ghostnode-labs/… oder eigene Uploads.');
    if (mkt_adult_hit($title, $desc, $url) || mkt_code_hit($title . ' ' . $desc)) throw new InvalidArgumentException('Inhalt nicht zulässig (18+ hat hier keinen Platz).');
    mks_schema();
    if (count(mks_rows()) >= MKS_MAX_ROWS) throw new InvalidArgumentException('Zu viele Einträge.');
    $db = site_db();
    $db->prepare('INSERT INTO mkt_start (kind, ref, title, description, url, created, by_user) VALUES (?, ?, ?, ?, ?, ?, ?)')
       ->execute(['manual', 'm' . bin2hex(random_bytes(6)), $title, $desc, $url, time(), (int)$by['id']]);
    return (int)$db->lastInsertId();
}
function mks_del(int $id, array $by): void {
    mks_require_manage($by);
    mks_schema();
    $st = site_db()->prepare("SELECT ref FROM mkt_start WHERE id = ? AND kind = 'manual'"); $st->execute([$id]);
    $ref = $st->fetchColumn();
    if ($ref === false) throw new InvalidArgumentException('Nicht gefunden.');
    $db = site_db();
    $db->prepare('DELETE FROM mkt_start WHERE id = ?')->execute([$id]);
    $db->prepare("DELETE FROM mkt_start WHERE kind IN ('pin','hide') AND ref = ?")->execute([$ref]);
}

/** alle Karten (automatisch + manuell) mit Flags pinned/hidden; pinned zuerst. $admin = false blendet ausgeblendete Karten aus. */
function mks_cards(bool $admin = false, ?array $status = null): array {
    $cards = mks_auto_cards($status ?? rel_status(['vrc', 'd2', 'bot']));
    if ($fc = mks_fdroid_card()) $cards[] = $fc;   // 9.6: eigene F-Droid-Paketquelle (nur wenn veröffentlicht)
    foreach (mks_rows('manual') as $m) {
        if (!mks_url_ok((string)$m['url']) || mkt_adult_hit($m['title'], $m['description'])) continue;
        $cards[] = ['key' => $m['ref'], 'icon' => '⬇', 'title' => $m['title'], 'desc' => $m['description'], 'version' => '', 'date' => (int)$m['created'], 'rel_url' => '', 'manual' => true, 'id' => (int)$m['id'],
            'files' => [['label' => '⬇ Download', 'name' => $m['title'], 'url' => $m['url'], 'size' => 0, 'sig' => false, 'sig_url' => '']]];
    }
    $pin = array_column(mks_rows('pin'), 'ref'); $hide = array_column(mks_rows('hide'), 'ref');
    foreach ($cards as &$c) { $c['pinned'] = in_array($c['key'], $pin, true); $c['hidden'] = in_array($c['key'], $hide, true); }
    unset($c);
    if (!$admin) $cards = array_values(array_filter($cards, fn($c) => !$c['hidden']));
    usort($cards, fn($a, $b) => (int)$b['pinned'] <=> (int)$a['pinned']);   // usort ist seit PHP 8 stabil
    return $cards;
}

/** Highlights aus dem Marktplatz (ohne 18+): neueste, beliebteste, Assets, Zähler je Typ */
function mks_highlights(?array $viewer, ?array $items = null, ?array $assets = null): array {
    $clean = fn(array $i) => empty($i['extra']['layout']['adult']) && !mkt_adult_hit((string)$i['name'], (string)$i['description'], (string)$i['category'], implode(' ', (array)$i['tags']), (string)$i['ref']);
    $items = array_values(array_filter($items ?? mkt_catalog($viewer), $clean));
    $counts = array_fill_keys(array_keys(MKT_TYPES), 0);
    foreach ($items as $i) $counts[$i['type']] = ($counts[$i['type']] ?? 0) + 1;
    $new = $items; usort($new, fn($a, $b) => $b['updated'] <=> $a['updated'] ?: strcasecmp($a['name'], $b['name']));
    $pop = array_values(array_filter($items, fn($i) => $i['downloads'] > 0)); usort($pop, fn($a, $b) => $b['downloads'] <=> $a['downloads'] ?: strcasecmp($a['name'], $b['name']));
    $as = array_values(array_filter($assets ?? mkt_assets(), fn($a) => !mkt_adult_hit((string)$a['title'], (string)$a['description'], (string)$a['category'], implode(' ', (array)$a['tags']))));
    return ['new' => array_slice($new, 0, 4), 'popular' => array_slice($pop, 0, 4), 'assets' => array_slice($as, 0, 4), 'counts' => $counts];
}
