<?php
/**
 * Marktplatz-Typ „Discord-Layouts“ (Format „ghostnode-discord-layout“ v1, docs/discord-layout-v1.md): Aufbau eines Discord-Servers
 * (Rollen, Kategorien, Kanäle, Rechte) als reines JSON-Paket – Grundlage für den Layout-Import des GhostNode-Bots.
 *
 *  - Prüfung genau nach der Vorgabe: Größe, Grenzen, Rechte-Whitelist (PermissionFlags der Discord-API-Doku), unbekannte Felder werden
 *    abgelehnt, keine IDs/Adressen/Einladungen/Geheimnisse; „adult“ muss zu den „nsfw“-Kanälen passen. Gespeichert wird die normalisierte Fassung.
 *  - „Gefährliche Rechte“ (siehe MKL_DANGEROUS) werden als Abzeichen gezeigt; angewendet werden sie vom Bot nur nach Bestätigung des Inhabers.
 *  - 18+: Layouts mit adult = true sehen und laden nur Konten mit Verified 18+ (botsso_nsfw18) und nur solange der Not-Aus der Webseite
 *    (botlink_nsfw_on) nicht gesetzt ist – dieselbe Prüfung wie im 18+-Bereich, nichts Neues. Der Bot bekommt sie nur mit adult_ok (botapi.php).
 *  - „Offiziell“: Markierung durch Prüfer (market.manage) in der Tabelle mkt_start (kind „official“, ref „discord-layout:<Kurzname>“).
 * Eigene Umsetzung; die Berechtigungsnamen stammen aus der öffentlichen Discord-API-Dokumentation (nur Namen, kein Code).
 */
const MKL_KIND = 'discord-layout';
const MKL_MAX_ROLES = 50;
const MKL_MAX_CATEGORIES = 50;
const MKL_MAX_TOP_CHANNELS = 50;
const MKL_MAX_CHANNELS = 500;
const MKL_MAX_PER_CATEGORY = 50;
const MKL_MAX_OVERWRITES = 25;
const MKL_MAX_ALIASES = 10;
const MKL_CHANNEL_TYPES = ['text' => '💬', 'voice' => '🔊', 'announcement' => '📢', 'forum' => '🗂', 'stage' => '🎙'];
/** Berechtigungsnamen (PermissionFlags) – alles andere wird abgelehnt */
const MKL_PERMS = ['CreateInstantInvite', 'KickMembers', 'BanMembers', 'Administrator', 'ManageChannels', 'ManageGuild', 'AddReactions', 'ViewAuditLog', 'PrioritySpeaker', 'Stream',
    'ViewChannel', 'SendMessages', 'SendTTSMessages', 'ManageMessages', 'EmbedLinks', 'AttachFiles', 'ReadMessageHistory', 'MentionEveryone', 'UseExternalEmojis', 'ViewGuildInsights',
    'Connect', 'Speak', 'MuteMembers', 'DeafenMembers', 'MoveMembers', 'UseVAD', 'ChangeNickname', 'ManageNicknames', 'ManageRoles', 'ManageWebhooks', 'ManageGuildExpressions',
    'UseApplicationCommands', 'RequestToSpeak', 'ManageEvents', 'ManageThreads', 'CreatePublicThreads', 'CreatePrivateThreads', 'UseExternalStickers', 'SendMessagesInThreads',
    'UseEmbeddedActivities', 'ModerateMembers', 'ViewCreatorMonetizationAnalytics', 'UseSoundboard', 'CreateGuildExpressions', 'CreateEvents', 'UseExternalSounds', 'SendVoiceMessages',
    'SendPolls', 'UseExternalApps'];
const MKL_DANGEROUS = ['Administrator', 'ManageGuild', 'ManageRoles', 'ManageChannels', 'ManageWebhooks', 'BanMembers', 'KickMembers', 'ModerateMembers', 'MentionEveryone',
    'ManageGuildExpressions', 'ManageEvents', 'ViewAuditLog', 'ManageThreads', 'MuteMembers', 'DeafenMembers', 'MoveMembers'];

function mkl_bad(string $m): void { throw new InvalidArgumentException('Discord-Layout abgelehnt: ' . $m); }

/** Text prüfen (nicht still ändern): String, Länge, keine Steuerzeichen/<>, keine Adressen, Einladungen, IDs, Geheimnisse, Code */
function mkl_str($v, string $where, int $min, int $max, bool $multiline = false): string {
    if (!is_string($v)) mkl_bad($where . ' muss Text sein.');
    $len = mb_strlen($v);
    if ($len < $min || $len > $max) mkl_bad($where . ': ' . ($min > 0 ? $min . '–' : 'höchstens ') . $max . ' Zeichen.');
    if (preg_match($multiline ? '/[\x00-\x09\x0B-\x1F\x7F<>]/u' : '/[\x00-\x1F\x7F<>]/u', $v) || !preg_match('//u', $v)) mkl_bad($where . ': Steuerzeichen oder „<“/„>“ sind nicht erlaubt.');
    if (preg_match('~(?:https?|ftp|wss?)\s*:|//|www\.|discord(?:app)?\.(?:gg|com|io)|\bdiscord\.me\b|\bdsc\.gg\b|\.(?:gg|com|net|org|dev|io)/~iu', $v)) mkl_bad($where . ': keine Adressen, Webhooks oder Einladungen.');
    if (preg_match('/\d{15,22}/', $v)) mkl_bad($where . ': keine Discord-IDs (Layouts sind teilbar).');
    if (preg_match('/[\w-]{23,28}\.[\w-]{6,7}\.[\w-]{27,}|\b(?:token|secret|passwort|password)\s*[:=]/iu', $v)) mkl_bad($where . ': sieht nach einem Geheimnis aus.');
    if (preg_match('/@(?:everyone|here)\b/iu', $v)) mkl_bad($where . ': keine @everyone-/@here-Erwähnung.');
    if (mkt_code_hit($v)) mkl_bad($where . ': Code ist nicht erlaubt.');
    return $v;
}
function mkl_obj($o, array $allowed, string $where): array {
    if (!is_array($o) || ($o && array_is_list($o))) mkl_bad($where . ': Objekt erwartet.');
    foreach (array_keys($o) as $k) if (!in_array((string)$k, $allowed, true)) mkl_bad($where . ': unbekanntes Feld „' . mb_substr((string)$k, 0, 30) . '“.');
    return $o;
}
function mkl_list($v, string $where, int $max): array {
    if (!is_array($v) || ($v && !array_is_list($v))) mkl_bad($where . ' muss eine Liste sein.');
    if (count($v) > $max) mkl_bad($where . ': höchstens ' . $max . ' Einträge.');
    return $v;
}
function mkl_bool(array $a, string $k, string $where, bool $def = false): bool {
    if (!array_key_exists($k, $a)) return $def;
    if (!is_bool($a[$k])) mkl_bad($where . ': „' . $k . '“ muss true oder false sein.');
    return $a[$k];
}
function mkl_int(array $a, string $k, string $where, int $min, int $max, int $def): int {
    if (!array_key_exists($k, $a)) return $def;
    if (!is_int($a[$k]) || $a[$k] < $min || $a[$k] > $max) mkl_bad($where . ': „' . $k . '“ muss eine ganze Zahl von ' . $min . ' bis ' . $max . ' sein.');
    return $a[$k];
}
function mkl_perms($v, string $where): array {
    $out = [];
    foreach (mkl_list($v, $where, count(MKL_PERMS)) as $p) {
        if (!is_string($p) || !in_array($p, MKL_PERMS, true)) mkl_bad($where . ': unbekanntes Recht „' . mb_substr(is_string($p) ? $p : gettype($p), 0, 40) . '“.');
        if (!in_array($p, $out, true)) $out[] = $p;
    }
    return $out;
}
function mkl_aliases(array $a, string $where): array {
    $out = [];
    foreach (mkl_list($a['aliases'] ?? [], $where . ' „aliases“', MKL_MAX_ALIASES) as $i => $al) $out[] = mkl_str($al, $where . ' Alias ' . ($i + 1), 1, 100);
    return array_values(array_unique($out));
}
/** @return array{0: array, 1: bool} normalisierte Überschreibungen, ob ein gefährliches Recht erlaubt wird */
function mkl_overwrites($v, string $where, array $roleRefs): array {
    $out = [];
    foreach (mkl_list($v, $where . ' „overwrites“', MKL_MAX_OVERWRITES) as $i => $o) {
        $w = $where . ' Überschreibung ' . ($i + 1);
        $o = mkl_obj($o, ['role', 'allow', 'deny'], $w);
        $role = ($o['role'] ?? null) === '@everyone' ? '@everyone' : mkl_str($o['role'] ?? null, $w . ' „role“', 1, 100);
        $allow = mkl_perms($o['allow'] ?? [], $w . ' „allow“'); $deny = mkl_perms($o['deny'] ?? [], $w . ' „deny“');
        if (array_intersect($allow, $deny)) mkl_bad($w . ': ein Recht steht in „allow“ und „deny“.');
        $out[] = ['role' => $role, 'allow' => $allow, 'deny' => $deny];
    }
    $refs = array_column($out, 'role');
    if (count($refs) !== count(array_unique(array_map('mb_strtolower', $refs)))) mkl_bad($where . ': dieselbe Rolle zweimal in „overwrites“.');
    return $out;
}
function mkl_channel($c, string $where, array $roleRefs, bool $inCategory): array {
    $c = mkl_obj($c, ['name', 'type', 'aliases', 'topic', 'slowmode', 'nsfw', 'sync', 'overwrites', 'user_limit', 'bitrate'], $where);
    $name = mkl_str($c['name'] ?? null, $where . ' „name“', 1, 100);
    $type = $c['type'] ?? null;
    if (!is_string($type) || !isset(MKL_CHANNEL_TYPES[$type])) mkl_bad($where . ': „type“ muss text, voice, announcement, forum oder stage sein.');
    $voice = in_array($type, ['voice', 'stage'], true);
    $out = ['name' => $name, 'type' => $type, 'aliases' => mkl_aliases($c, $where), 'topic' => array_key_exists('topic', $c) ? mkl_str($c['topic'], $where . ' „topic“', 0, 1024, true) : '',
        'slowmode' => mkl_int($c, 'slowmode', $where, 0, 21600, 0), 'nsfw' => mkl_bool($c, 'nsfw', $where), 'sync' => mkl_bool($c, 'sync', $where),
        'overwrites' => mkl_overwrites($c['overwrites'] ?? [], $where, $roleRefs)];
    if ($voice) { $out['user_limit'] = mkl_int($c, 'user_limit', $where, 0, 99, 0); if (array_key_exists('bitrate', $c)) $out['bitrate'] = mkl_int($c, 'bitrate', $where, 8000, 384000, 64000); }
    elseif (isset($c['user_limit']) || isset($c['bitrate'])) mkl_bad($where . ': „user_limit“ und „bitrate“ gibt es nur bei Sprach- und Bühnenkanälen.');
    if ($out['sync'] && $out['overwrites']) mkl_bad($where . ': mit „sync“ keine eigenen „overwrites“.');
    if ($out['sync'] && !$inCategory) mkl_bad($where . ': „sync“ braucht eine Kategorie.');
    return $out;
}

/** geparstes JSON → normalisiertes Layout (wirft InvalidArgumentException) */
function mkl_validate(array $j): array {
    $j = mkl_obj($j, ['format', 'version', 'name', 'description', 'author', 'adult', 'roles', 'categories', 'channels'], 'Layout');
    if (($j['format'] ?? '') !== 'ghostnode-discord-layout' || ($j['version'] ?? null) !== 1) mkl_bad('„format“ muss "ghostnode-discord-layout" und „version“ muss 1 sein.');
    $name = mkl_str($j['name'] ?? null, '„name“', 1, 60);
    $desc = array_key_exists('description', $j) ? mkl_str($j['description'], '„description“', 0, 300, true) : '';
    $author = array_key_exists('author', $j) ? mkl_str($j['author'], '„author“', 0, 60) : '';
    if (str_contains($author, '@')) mkl_bad('„author“ ist ein Anzeigename, keine E-Mail-Adresse.');
    if (!array_key_exists('adult', $j) || !is_bool($j['adult'])) mkl_bad('„adult“ (true oder false) ist Pflicht.');
    // Rollen
    $roles = []; $keys = []; $names = [];
    foreach (mkl_list($j['roles'] ?? [], '„roles“', MKL_MAX_ROLES) as $i => $r) {
        $w = 'Rolle ' . ($i + 1);
        $r = mkl_obj($r, ['key', 'name', 'color', 'hoist', 'mentionable', 'permissions'], $w);
        $key = $r['key'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-z0-9_-]{1,32}$/D', $key)) mkl_bad($w . ': „key“ (a–z, 0–9, _ und -, höchstens 32 Zeichen) fehlt oder ist ungültig.');
        $rn = mkl_str($r['name'] ?? null, $w . ' „name“', 1, 100);
        if (mb_strtolower($rn) === '@everyone' || mb_strtolower($rn) === 'everyone') mkl_bad($w . ': „@everyone“ ist keine neue Rolle.');
        if (isset($keys[$key]) || isset($names[mb_strtolower($rn)])) mkl_bad($w . ': „key“ und „name“ müssen einmalig sein.');
        $keys[$key] = true; $names[mb_strtolower($rn)] = true;
        $color = $r['color'] ?? null;
        if ($color !== null && (!is_string($color) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $color))) mkl_bad($w . ': „color“ als #rrggbb angeben.');
        $roles[] = ['key' => $key, 'name' => $rn, 'color' => $color === null ? '' : strtolower($color), 'hoist' => mkl_bool($r, 'hoist', $w), 'mentionable' => mkl_bool($r, 'mentionable', $w),
            'permissions' => mkl_perms($r['permissions'] ?? [], $w . ' „permissions“')];
    }
    $refs = array_merge(array_keys($keys), array_keys($names));
    // Kategorien und Kanäle
    $cats = []; $total = 0; $anyNsfw = false;
    foreach (mkl_list($j['categories'] ?? [], '„categories“', MKL_MAX_CATEGORIES) as $i => $c) {
        $w = 'Kategorie ' . ($i + 1);
        $c = mkl_obj($c, ['name', 'aliases', 'overwrites', 'channels'], $w);
        $cn = mkl_str($c['name'] ?? null, $w . ' „name“', 1, 100);
        $chs = [];
        foreach (mkl_list($c['channels'] ?? [], $w . ' „channels“', MKL_MAX_PER_CATEGORY) as $k => $ch) { $chs[] = mkl_channel($ch, $w . ', Kanal ' . ($k + 1), $refs, true); $total++; }
        $cats[] = ['name' => $cn, 'aliases' => mkl_aliases($c, $w), 'overwrites' => mkl_overwrites($c['overwrites'] ?? [], $w, $refs), 'channels' => $chs];
    }
    $top = [];
    foreach (mkl_list($j['channels'] ?? [], '„channels“', MKL_MAX_TOP_CHANNELS) as $k => $ch) { $top[] = mkl_channel($ch, 'Kanal ' . ($k + 1), $refs, false); $total++; }
    if ($total > MKL_MAX_CHANNELS) mkl_bad('höchstens ' . MKL_MAX_CHANNELS . ' Kanäle insgesamt.');
    if (!$cats && !$top && !$roles) mkl_bad('das Layout ist leer.');
    foreach (array_merge($top, ...array_column($cats, 'channels')) as $ch) if ($ch['nsfw']) $anyNsfw = true;
    if ($j['adult'] !== $anyNsfw) mkl_bad($anyNsfw ? '„adult“ muss true sein, weil ein Kanal „nsfw“ ist.' : '„adult“ ist true, aber kein Kanal ist „nsfw“.');
    // 18+-Wörter: ohne „adult“ nirgends; mit „adult“ nur in Kanälen, die selbst nsfw sind (keine 18+-Namen in jugendfreien Kanälen)
    $hit = fn(string ...$t) => mkt_adult_hit(...$t);
    if (!$anyNsfw && $hit($name, $desc, $author, ...mkl_texts($roles, $cats, $top))) mkl_bad('Namen oder Texte mit 18+-Bezug nur in einem Layout mit „adult“: true und „nsfw“-Kanälen.');
    if ($anyNsfw) {
        if ($hit($desc, $author, ...array_column($roles, 'name'))) mkl_bad('18+-Bezug in Beschreibung, Autor oder Rollennamen ist nicht erlaubt – nur Kanäle dürfen „nsfw“ sein.');
        foreach ($cats as $c) {
            $catHit = $hit($c['name'], ...$c['aliases']);
            foreach ($c['channels'] as $ch) if (!$ch['nsfw'] && ($catHit || $hit($ch['name'], $ch['topic'], ...$ch['aliases']))) mkl_bad('Kanal „' . $ch['name'] . '“ hat 18+-Bezug, ist aber nicht „nsfw“.');
        }
        foreach ($top as $ch) if (!$ch['nsfw'] && $hit($ch['name'], $ch['topic'], ...$ch['aliases'])) mkl_bad('Kanal „' . $ch['name'] . '“ hat 18+-Bezug, ist aber nicht „nsfw“.');
    }
    return ['format' => 'ghostnode-discord-layout', 'version' => 1, 'name' => $name, 'description' => $desc, 'author' => $author, 'adult' => $anyNsfw,
        'roles' => $roles, 'categories' => $cats, 'channels' => $top];
}
/** alle Namen/Themen/Aliase eines Layouts (für die 18+-Wortprüfung) */
function mkl_texts(array $roles, array $cats, array $top): array {
    $t = array_column($roles, 'name');
    foreach ($cats as $c) { $t[] = $c['name']; array_push($t, ...$c['aliases']); foreach ($c['channels'] as $ch) { $t[] = $ch['name']; $t[] = $ch['topic']; array_push($t, ...$ch['aliases']); } }
    foreach ($top as $ch) { $t[] = $ch['name']; $t[] = $ch['topic']; array_push($t, ...$ch['aliases']); }
    return array_values(array_filter($t, fn($x) => $x !== ''));
}

/** Rohtext → ['data', 'json', …] wie mkt_validate_package */
function mkl_validate_raw(string $raw): array {
    try { $j = json_decode($raw, true, 12, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); } catch (JsonException $e) { throw new InvalidArgumentException('Kein gültiges JSON (' . $e->getMessage() . ').'); }
    if (!is_array($j) || array_is_list($j)) throw new InvalidArgumentException('JSON-Objekt erwartet.');
    $data = mkl_validate($j);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if (strlen($json) > MKT_MAX_BYTES) throw new InvalidArgumentException('Paket zu groß (max. 256 KB).');
    return ['data' => $data, 'json' => $json, 'sha256' => hash('sha256', $json), 'size' => strlen($json), 'signed' => false, 'fp' => ''];
}

// ---------------------------------------------------------------- Kennzahlen, Vorschau

/** gefährliche Rechte, die das Layout erlaubt (Rollenrechte + „allow“ in Überschreibungen), in Reihenfolge von MKL_DANGEROUS */
function mkl_dangerous(array $d): array {
    $found = [];
    foreach ($d['roles'] ?? [] as $r) foreach ($r['permissions'] ?? [] as $p) $found[$p] = true;
    $ow = function (?array $list) use (&$found) { foreach ($list ?? [] as $o) foreach ($o['allow'] ?? [] as $p) $found[$p] = true; };
    foreach ($d['categories'] ?? [] as $c) { $ow($c['overwrites'] ?? null); foreach ($c['channels'] ?? [] as $ch) $ow($ch['overwrites'] ?? null); }
    foreach ($d['channels'] ?? [] as $ch) $ow($ch['overwrites'] ?? null);
    return array_values(array_filter(MKL_DANGEROUS, fn($p) => isset($found[$p])));
}
function mkl_counts(array $d): array {
    $ch = count($d['channels'] ?? []);
    foreach ($d['categories'] ?? [] as $c) $ch += count($c['channels']);
    return ['categories' => count($d['categories'] ?? []), 'channels' => $ch, 'roles' => count($d['roles'] ?? [])];
}
/** Abzeichen/Zahlen für Katalog und Bot */
function mkl_info(array $d): array {
    return mkl_counts($d) + ['adult' => !empty($d['adult']), 'dangerous' => mkl_dangerous($d)];
}
const MKL_TYPE_TEXT = ['text' => '#', 'voice' => 'Sprache:', 'announcement' => 'Ankündigung:', 'forum' => 'Forum:', 'stage' => 'Bühne:'];
function mkl_line(array $ch): string { return (MKL_TYPE_TEXT[$ch['type']] ?? '#') . ' ' . $ch['name'] . (!empty($ch['nsfw']) ? ' (18+)' : ''); }
/** Vorschau-Zeilen (Text, beim Ausgeben e() verwenden): Zahlen, Rollen, dann Kategorie → Kanal */
function mkl_describe(array $d, int $max = 40): array {
    if (!$d) return ['Layout konnte nicht gelesen werden.'];
    $c = mkl_counts($d);
    $l = [$c['categories'] . ' Kategorien, ' . $c['channels'] . ' Kanäle, ' . $c['roles'] . ' Rollen.'];
    if ($d['roles']) $l[] = 'Rollen: ' . implode(', ', array_map(fn($r) => $r['name'], array_slice($d['roles'], 0, 12))) . (count($d['roles']) > 12 ? ' …' : '');
    if ($dg = mkl_dangerous($d)) $l[] = 'Verwaltungsrechte: ' . implode(', ', $dg) . ' – wendet der Bot nur nach ausdrücklicher Bestätigung des Server-Inhabers an.';
    if (!empty($d['adult'])) $l[] = 'Enthält altersbeschränkte Kanäle – nur mit freigeschaltetem 18+-Bereich des Servers.';
    foreach (array_merge($d['categories'], $d['channels'] ? [['name' => '(ohne Kategorie)', 'channels' => $d['channels']]] : []) as $cat) {
        if (count($l) >= $max) { $l[] = '…'; break; }
        $l[] = $cat['name'];
        foreach ($cat['channels'] as $ch) { if (count($l) >= $max) { $l[] = '…'; break 2; } $l[] = '└ ' . mkl_line($ch); }
    }
    return $l;
}
/** Baum als HTML (alles escaped): Kategorie → Kanäle mit Typ-Symbol, höchstens $max Zeilen */
function mkl_tree_html(array $d, int $max = 80): string {
    if (!$d) return '';
    $n = 0; $h = '<ul class="mk-tree" aria-label="Aufbau des Servers">';
    foreach (array_merge($d['categories'], $d['channels'] ? [['name' => 'ohne Kategorie', 'channels' => $d['channels']]] : []) as $cat) {
        if ($n >= $max) { $h .= '<li class="mk-tree-more">… weitere Kategorien</li>'; break; }
        $h .= '<li><b>' . gn_ui('ordner') . ' ' . e($cat['name']) . '</b><ul>'; $n++;
        foreach ($cat['channels'] as $ch) {
            if ($n >= $max) { $h .= '<li class="mk-tree-more">…</li>'; break; }
            $h .= '<li><span title="' . MKL_TYPE_TEXT[$ch['type']] . '">' . gn_sym(MKL_CHANNEL_TYPES[$ch['type']]) . '</span> ' . e($ch['name']) . (!empty($ch['nsfw']) ? ' <span title="Altersbeschränkt">18+</span>' : '') . '</li>'; $n++;
        }
        $h .= '</ul></li>';
    }
    return $h . '</ul>';
}

// ---------------------------------------------------------------- 18+-Tor, „Offiziell“

/** darf diese Person 18+-Layouts sehen? Verified 18+ und NSFW-Recht (botsso_nsfw18) und kein Not-Aus der Webseite – wie überall im 18+-Bereich */
function mkl_viewer_adult(?array $u): bool {
    if (!$u) return false;
    require_once __DIR__ . '/botsso.php';
    require_once __DIR__ . '/botlink.php';
    try { return botlink_nsfw_on() && botsso_nsfw18($u); } catch (Throwable $e) { return false; }
}
/** 🔞-Layout, das diese Person nicht sehen darf (auch Prüfer ohne Verified 18+ nicht: Warteschlange, Vorschau, JSON, Entscheidung) */
function mkl_hidden_from(array $p, ?array $viewer): bool {
    if (($p['kind'] ?? '') !== MKL_KIND) return false;
    $d = json_decode((string)($p['data'] ?? ''), true);
    return (!is_array($d) || !empty($d['adult'])) && !mkl_viewer_adult($viewer);
}
function mkl_official_set(): array {
    require_once __DIR__ . '/mkstart.php';
    $o = [];
    foreach (mks_rows('official') as $r) $o[(string)$r['ref']] = true;
    return $o;
}
function mkl_set_official(string $slug, bool $on, array $by): void {
    if (!mkt_pkg(MKL_KIND, $slug)) throw new InvalidArgumentException('Layout nicht gefunden.');
    require_once __DIR__ . '/mkstart.php';
    mks_flag('official', MKL_KIND . ':' . $slug, $on, $by);
    audit('Marktplatz: Layout ' . ($on ? 'als offiziell markiert' : 'Markierung „offiziell“ entfernt'), $slug, 'info', $by);
}

// ---------------------------------------------------------------- Bot-Schnittstelle (botapi.php: layouts.get / layouts.list)

/** Eintrag für den Bot; null, wenn nicht freigegeben. $adultOk = 18+-Bereich des Servers ist freigeschaltet. */
function mkl_for_bot(string $slug, bool $adultOk): array {
    require_once __DIR__ . '/botlink.php';
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/', $slug)) return ['ok' => false, 'error' => 'not_found'];
    $p = mkt_pkg(MKL_KIND, $slug);
    if (!$p || $p['status'] !== 'approved') return ['ok' => false, 'error' => 'not_found'];
    $d = json_decode((string)$p['data'], true);
    if (!is_array($d)) return ['ok' => false, 'error' => 'not_found'];
    if (!empty($d['adult']) && (!$adultOk || !botlink_nsfw_on())) return ['ok' => false, 'error' => 'adult'];
    return ['ok' => true, 'layout' => $d, 'adult' => !empty($d['adult']), 'dangerous' => mkl_dangerous($d), 'name' => $p['name'], 'version' => (int)$d['version'], 'id' => $p['slug'], 'rev' => $p['rev'], 'sha256' => $p['sha256']];
}
/** freigegebene Layouts (ohne 18+, außer adult_ok), neueste oder beste zuerst, höchstens 50 */
function mkl_list_for_bot(bool $adultOk, string $sort = 'new', int $limit = 50): array {
    require_once __DIR__ . '/botlink.php';
    $limit = max(1, min(50, $limit));
    $rat = mkt_ratings_all();
    $official = mkl_official_set();
    $adultOk = $adultOk && botlink_nsfw_on();
    $rows = [];
    foreach (mkt_pkgs('approved', MKL_KIND) as $p) {
        $d = json_decode((string)$p['data'], true);
        if (!is_array($d) || (!empty($d['adult']) && !$adultOk)) continue;
        $r = $rat[MKL_KIND][$p['slug']] ?? [0, 0];
        $rows[] = ['id' => $p['slug'], 'name' => $p['name'], 'description' => $p['description'], 'author' => $p['author'], 'version' => (int)$d['version'], 'updated' => $p['updated'], 'rev' => $p['rev'],
            'rating' => $r[0], 'votes' => $r[1], 'downloads' => $p['downloads'], 'official' => isset($official[MKL_KIND . ':' . $p['slug']])] + mkl_info($d);
    }
    if ($sort === 'top') usort($rows, fn($a, $b) => $b['rating'] <=> $a['rating'] ?: $b['votes'] <=> $a['votes'] ?: $b['updated'] <=> $a['updated']);
    else usort($rows, fn($a, $b) => $b['updated'] <=> $a['updated'] ?: strcmp($a['id'], $b['id']));
    return array_slice($rows, 0, $limit);
}
