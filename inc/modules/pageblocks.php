<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.9 Seiten-Baukasten: eigene Seiten aus Blöcken (eigene Umsetzung).
 *
 *  • Aktuell für öffentliche Profilseiten (owner_kind „profile“, owner_ref = Konto-ID). Das Speicherformat ist für weitere Arten
 *    (z. B. Club-Seiten) vorbereitet, ihre Rechteprüfung gehört dann zur jeweiligen Art.
 *  • Blöcke: Text, Bild, Links, Events, Galerie. Gespeichert wird nur sauber geprüftes JSON – nie HTML, nie Skripte, nie Stile:
 *    Der Renderer baut die Ausgabe aus festen Vorlagen und maskiert jeden Wert (e()). Links nur https (wie Shop-Links der Creator),
 *    Bilder nur aus dem eigenen Konto im Upload-Dienst (inc/modules/upload.php, aktiv und nicht gesperrt) – nie freie Bild-Adressen.
 *  • Auto-Moderation: geänderte Texte laufen durch die Regeln der Webseite (Art „pageblocks“); „zurückhalten/ausblenden“ nimmt die
 *    ganze Seite bis zur Prüfung aus der Anzeige (nie löschen).
 *  • Keine 18+-Inhalte, keine IP-Adressen, nichts verlässt die Webseite.
 */
require_once __DIR__ . '/creator.php';   // cr_text(), cr_link_ok(), CrError – gleiche Text-/Link-Regeln wie im Creator-Bereich
require_once __DIR__ . '/upload.php';

const PB_SCHEMA = '1';
const PB_KINDS = ['text' => ['📝', 'Text'], 'image' => ['🖼', 'Bild'], 'links' => ['🔗', 'Links'], 'events' => ['📅', 'Events'], 'gallery' => ['🗂', 'Galerie']];
const PB_SIZES = ['s' => 'S – 1 Spalte', 'm' => 'M – 2 Spalten', 'l' => 'L – 3 Spalten', 'xl' => 'XL – volle Breite'];
const PB_MAX_BLOCKS = 12;
const PB_MAX_JSON = 60000;   // passt in eine TEXT-Spalte von MySQL (64 KB)
const PB_MAX_LINKS = 8;
const PB_MAX_EVENTS = 8;
const PB_MAX_GALLERY = 12;
const PB_OWNERS = ['profile'];

class PbError extends RuntimeException {}

function pb_db(): PDO { return site_db(); }

function pb_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = pb_db();
    if (setting('pageblocks_schema', '0') === PB_SCHEMA && in_array('gn_page_blocks', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS gn_page_blocks (owner_kind TEXT NOT NULL, owner_ref TEXT NOT NULL, data TEXT NOT NULL, published INTEGER NOT NULL DEFAULT 0,
        updated INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (owner_kind, owner_ref))");
    set_setting('pageblocks_schema', PB_SCHEMA);
}

/** gespeicherte Seite: ['blocks' => [...], 'published' => bool, 'hold' => Hash|'', 'texthash' => Hash|'', 'updated' => int] */
function pb_get(string $kind, string $ref): array {
    pb_schema();
    $st = pb_db()->prepare('SELECT * FROM gn_page_blocks WHERE owner_kind = ? AND owner_ref = ?');
    $st->execute([$kind, $ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $d = $r ? (json_decode((string)$r['data'], true) ?: []) : [];
    $blocks = [];
    foreach ((array)($d['blocks'] ?? []) as $b) if (is_array($b) && isset(PB_KINDS[$b['t'] ?? ''])) $blocks[] = $b;
    return ['blocks' => $blocks, 'published' => $r && (int)$r['published'] === 1, 'hold' => (string)($d['hold'] ?? ''), 'texthash' => (string)($d['texthash'] ?? ''), 'updated' => $r ? (int)$r['updated'] : 0];
}
function pb_put(string $kind, string $ref, array $page): void {
    pb_schema();
    $json = json_encode(['blocks' => array_values($page['blocks']), 'hold' => (string)$page['hold'], 'texthash' => (string)$page['texthash']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen((string)$json) > PB_MAX_JSON) throw new PbError('Die Seite ist zu groß – bitte Texte kürzen oder Blöcke entfernen.');
    $db = pb_db();
    $st = $db->prepare('SELECT COUNT(*) FROM gn_page_blocks WHERE owner_kind = ? AND owner_ref = ?');
    $st->execute([$kind, $ref]);
    if ((int)$st->fetchColumn()) $db->prepare('UPDATE gn_page_blocks SET data = ?, published = ?, updated = ? WHERE owner_kind = ? AND owner_ref = ?')->execute([$json, $page['published'] ? 1 : 0, time(), $kind, $ref]);
    else $db->prepare('INSERT INTO gn_page_blocks (owner_kind, owner_ref, data, published, updated) VALUES (?, ?, ?, ?, ?)')->execute([$kind, $ref, $json, $page['published'] ? 1 : 0, time()]);
}

// ---------------------------------------------------------------- Blöcke prüfen

/** eigener, aktiver Upload (Bild) – sonst null */
function pb_own_upload(int $uid, string $id): ?array {
    $r = upl_valid_id($id) ? upl_row($id) : null;
    return $r && $r['user_id'] === $uid && $r['status'] === 'active' && isset(UPL_TYPES[$r['ext']]) ? $r : null;
}
/** Zeilen „A | B | C“ → Listen (leere Zeilen übersprungen) */
function pb_lines(string $s): array {
    $out = [];
    foreach (preg_split('/\R/u', $s) ?: [] as $line) { $line = trim($line); if ($line !== '') $out[] = array_map('trim', explode('|', $line)); }
    return $out;
}
/** Block aus Formulardaten prüfen und in das feste Speicherformat bringen. Wirft PbError bei Fehlern (kein stilles Abschneiden von Struktur). */
function pb_clean_block(int $uid, array $in): array {
    $t = (string)($in['t'] ?? '');
    if (!isset(PB_KINDS[$t])) throw new PbError('Unbekannte Block-Art.');
    $sz = (string)($in['sz'] ?? 'm');
    $b = ['t' => $t, 'sz' => isset(PB_SIZES[$sz]) ? $sz : 'm', 'title' => cr_text($in['title'] ?? '', 80)];
    switch ($t) {
        case 'text':
            $b['text'] = cr_text($in['text'] ?? '', 1500, true);
            if ($b['text'] === '' && $b['title'] === '') throw new PbError('Der Text-Block ist leer.');
            break;
        case 'image':
            $id = trim((string)($in['upload'] ?? ''));
            if (!pb_own_upload($uid, $id)) throw new PbError('Bitte ein eigenes Bild aus deinen Uploads wählen.');
            $b['upload'] = $id;
            $b['alt'] = cr_text($in['alt'] ?? '', 120);
            if ($b['alt'] === '') throw new PbError('Bitte eine kurze Bildbeschreibung (Alt-Text) angeben – sie wird vorgelesen, wenn das Bild nicht zu sehen ist.');
            $b['caption'] = cr_text($in['caption'] ?? '', 160);
            break;
        case 'links':
            $items = [];
            foreach (pb_lines((string)($in['items'] ?? '')) as $i => $c) {
                if (count($items) >= PB_MAX_LINKS) throw new PbError('Höchstens ' . PB_MAX_LINKS . ' Links je Block.');
                if (count($c) < 2 || $c[0] === '') throw new PbError('Zeile ' . ($i + 1) . ': Form „Beschriftung | https://…“.');
                $url = $c[1];
                if (!cr_link_ok($url)) throw new PbError('Zeile ' . ($i + 1) . ': Nur https-Adressen von öffentlichen Webseiten sind erlaubt.');
                $items[] = ['label' => cr_text($c[0], 60), 'url' => $url];
            }
            if (!$items) throw new PbError('Bitte mindestens einen Link eintragen („Beschriftung | https://…“, eine je Zeile).');
            $b['items'] = $items;
            break;
        case 'events':
            $items = [];
            foreach (pb_lines((string)($in['items'] ?? '')) as $i => $c) {
                if (count($items) >= PB_MAX_EVENTS) throw new PbError('Höchstens ' . PB_MAX_EVENTS . ' Events je Block.');
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $c[0] ?? '');
                if (!$d || $d->format('Y-m-d') !== ($c[0] ?? '')) throw new PbError('Zeile ' . ($i + 1) . ': Form „JJJJ-MM-TT | Titel | Ort | https://… (optional)“.');
                $title = cr_text($c[1] ?? '', 80);
                if ($title === '') throw new PbError('Zeile ' . ($i + 1) . ': Titel fehlt.');
                $url = $c[3] ?? '';
                if ($url !== '' && !cr_link_ok($url)) throw new PbError('Zeile ' . ($i + 1) . ': Die Adresse muss mit https:// beginnen.');
                $items[] = ['date' => $c[0], 'title' => $title, 'place' => cr_text($c[2] ?? '', 60), 'url' => $url];
            }
            if (!$items) throw new PbError('Bitte mindestens ein Event eintragen.');
            $b['items'] = $items;
            break;
        case 'gallery':
            $ids = [];
            foreach ((array)($in['uploads'] ?? []) as $id) {
                $id = trim((string)$id);
                if (!pb_own_upload($uid, $id)) throw new PbError('Mindestens ein gewähltes Bild gehört nicht zu deinen aktiven Uploads.');
                if (!in_array($id, $ids, true)) $ids[] = $id;
            }
            if (!$ids) throw new PbError('Bitte mindestens ein Bild wählen.');
            if (count($ids) > PB_MAX_GALLERY) throw new PbError('Höchstens ' . PB_MAX_GALLERY . ' Bilder je Galerie.');
            $b['uploads'] = $ids;
            break;
    }
    return $b;
}

// ---------------------------------------------------------------- Speichern (Besitzer = $uid, nur Art „profile“)

function pb_text_of(array $blocks): string {
    $o = [];
    foreach ($blocks as $b) {
        $o[] = (string)($b['title'] ?? '');
        foreach (['text', 'caption', 'alt'] as $k) if (isset($b[$k])) $o[] = (string)$b[$k];
        foreach ((array)($b['items'] ?? []) as $i) $o[] = implode(' ', array_map('strval', array_values((array)$i)));
    }
    return trim(implode("\n", array_filter($o, fn($s) => $s !== '')));
}
/** Texte durch die Auto-Moderation; zurückhalten/ausblenden → ganze Seite bleibt bis zur Prüfung verborgen */
function pb_automod(int $uid, array &$page): void {
    $text = pb_text_of($page['blocks']);
    $h = $text === '' ? '' : hash('sha256', $text);
    if ($h === $page['texthash']) return;
    $page['texthash'] = $h;
    $page['hold'] = '';
    try {
        require_once __DIR__ . '/automod.php';
        am_content_gone('pageblocks', $uid);
        if ($text === '') return;
        $v = am_evaluate(0, 'pageblocks', $uid, $text, false);   // ohne Zählung: Blöcke nacheinander anlegen löst nie die Beitrags-Rate-Regel aus
        if (in_array($v['action'], ['hold', 'hide'], true)) $page['hold'] = $h;
        am_enqueue(0, 'pageblocks', $uid, $uid, $v, $text);
    } catch (Throwable $e) { error_log('pb_automod: ' . $e->getMessage()); }
}
/** Zustand aus der Auto-Moderation übernehmen (am_apply): visible hebt die Zurückhaltung auf, sonst bleibt die Seite verborgen */
function pb_state(int $uid, string $state): void {
    $page = pb_get('profile', (string)$uid);
    $page['hold'] = $state === 'visible' ? '' : $page['texthash'];
    pb_put('profile', (string)$uid, $page);
}
function pb_held(array $page): bool { return $page['hold'] !== '' && hash_equals($page['hold'], $page['texthash']); }

/** Block hinzufügen ($idx = null) oder ändern */
function pb_save(int $uid, ?int $idx, array $in): array {
    $page = pb_get('profile', (string)$uid);
    $b = pb_clean_block($uid, $in);
    if ($idx === null) {
        if (count($page['blocks']) >= PB_MAX_BLOCKS) throw new PbError('Höchstens ' . PB_MAX_BLOCKS . ' Blöcke je Seite.');
        $page['blocks'][] = $b;
    } else {
        if (!isset($page['blocks'][$idx])) throw new PbError('Block nicht gefunden.');
        if ($page['blocks'][$idx]['t'] !== $b['t']) throw new PbError('Die Art eines Blocks lässt sich nicht ändern.');
        $page['blocks'][$idx] = $b;
    }
    pb_automod($uid, $page);
    pb_put('profile', (string)$uid, $page);
    return $page;
}
function pb_move(int $uid, int $idx, int $dir): void {
    $page = pb_get('profile', (string)$uid);
    $j = $idx + ($dir < 0 ? -1 : 1);
    if (!isset($page['blocks'][$idx], $page['blocks'][$j])) return;
    [$page['blocks'][$idx], $page['blocks'][$j]] = [$page['blocks'][$j], $page['blocks'][$idx]];
    pb_put('profile', (string)$uid, $page);
}
function pb_delete(int $uid, int $idx): void {
    $page = pb_get('profile', (string)$uid);
    if (!isset($page['blocks'][$idx])) return;
    array_splice($page['blocks'], $idx, 1);
    pb_automod($uid, $page);
    pb_put('profile', (string)$uid, $page);
}
function pb_publish(int $uid, bool $on): void {
    $page = pb_get('profile', (string)$uid);
    if ($on && !$page['blocks']) throw new PbError('Lege zuerst mindestens einen Block an.');
    $page['published'] = $on;
    pb_put('profile', (string)$uid, $page);
}

// ---------------------------------------------------------------- Anzeige

/** Karten für die öffentliche Seite: [['sz' => 's|m|l|xl', 'html' => '…'], …] – leer, wenn nicht veröffentlicht, zurückgehalten oder ohne Upload-Dienst nichts zu zeigen ist */
function pb_cards(int $uid): array {
    $page = pb_get('profile', (string)$uid);
    if (!$page['published'] || pb_held($page)) return [];
    $out = [];
    foreach ($page['blocks'] as $b) {
        $html = pb_block_html($uid, $b);
        if ($html !== '') $out[] = ['sz' => isset(PB_SIZES[$b['sz'] ?? '']) ? $b['sz'] : 'm', 'html' => $html];
    }
    return $out;
}
/** ein Block → HTML (nur feste Vorlagen, jeder Wert maskiert); '' = nichts zu zeigen */
function pb_block_html(int $uid, array $b): string {
    $h = ($b['title'] ?? '') !== '' ? '<h2 class="user-content">' . e((string)$b['title']) . '</h2>' : '';
    switch ($b['t'] ?? '') {
        case 'text':
            return ($b['text'] ?? '') === '' && $h === '' ? '' : $h . ($b['text'] !== '' ? '<p class="up-bio user-content">' . e((string)$b['text']) . '</p>' : '');
        case 'image':
            $r = pb_own_upload($uid, (string)($b['upload'] ?? ''));
            if (!$r || !upl_configured()) return '';
            $l = upl_links($r);
            return $h . '<figure class="pb-fig"><img src="' . e($l['direct']) . '" width="' . (int)$r['width'] . '" height="' . (int)$r['height'] . '" alt="' . e((string)$b['alt']) . '" loading="lazy" referrerpolicy="no-referrer">'
                . (($b['caption'] ?? '') !== '' ? '<figcaption class="muted user-content">' . e((string)$b['caption']) . '</figcaption>' : '') . '</figure>';
        case 'links':
            $o = '';
            foreach ((array)$b['items'] as $i) if (cr_link_ok((string)$i['url'])) $o .= '<a href="' . e((string)$i['url']) . '" target="_blank" rel="noopener noreferrer nofollow ugc"><span class="user-content">' . e((string)$i['label']) . '</span></a>';
            return $o === '' ? '' : $h . '<div class="up-links">' . $o . '</div>';
        case 'events':
            $today = date('Y-m-d', time() - 86400);
            $items = array_values(array_filter((array)$b['items'], fn($i) => (string)$i['date'] >= $today));
            usort($items, fn($a, $c) => strcmp((string)$a['date'], (string)$c['date']));
            if (!$items) return '';
            $o = '<ul class="pb-events">';
            foreach ($items as $i) {
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$i['date']);
                $t = '<span class="user-content">' . e((string)$i['title']) . '</span>';
                if ((string)$i['url'] !== '' && cr_link_ok((string)$i['url'])) $t = '<a href="' . e((string)$i['url']) . '" target="_blank" rel="noopener noreferrer nofollow ugc">' . $t . '</a>';
                $o .= '<li><time datetime="' . e((string)$i['date']) . '">' . e($d ? $d->format('d.m.Y') : (string)$i['date']) . '</time> ' . $t . ((string)$i['place'] !== '' ? ' <span class="muted user-content">· ' . e((string)$i['place']) . '</span>' : '') . '</li>';
            }
            return $h . $o . '</ul>';
        case 'gallery':
            if (!upl_configured()) return '';
            $o = '';
            foreach ((array)$b['uploads'] as $n => $id) {
                $r = pb_own_upload($uid, (string)$id);
                if (!$r) continue;
                $l = upl_links($r);
                $alt = trim((string)($b['title'] ?? '')) !== '' ? $b['title'] . ' – Bild ' . ($n + 1) : 'Galerie-Bild ' . ($n + 1);
                $o .= '<a href="' . e($l['direct']) . '" target="_blank" rel="noopener noreferrer"><img src="' . e($l['thumb'] !== '' ? $l['thumb'] : $l['direct']) . '" alt="' . e($alt) . '" loading="lazy" width="160" height="120" referrerpolicy="no-referrer"></a>';
            }
            return $o === '' ? '' : $h . '<div class="pb-gal">' . $o . '</div>';
    }
    return '';
}

// ---------------------------------------------------------------- Datenschutz

function pb_export(int $uid): array {
    if (setting('pageblocks_schema', '0') === '0') return [];
    $p = pb_get('profile', (string)$uid);
    return $p['blocks'] || $p['updated'] ? ['page_blocks' => ['published' => $p['published'], 'blocks' => $p['blocks']]] : [];
}
function pb_user_deleted(int $uid): void {
    if (setting('pageblocks_schema', '0') === '0') return;
    pb_schema();
    pb_db()->prepare("DELETE FROM gn_page_blocks WHERE owner_kind = 'profile' AND owner_ref = ?")->execute([(string)$uid]);
}

// ---------------------------------------------------------------- Editor (Mein Bereich → 🧱 Seiten-Baukasten; me.php ruft das auf)

/** POST aus dem Editor: do = add | save | up | down | del | publish | unpublish */
function pb_editor_post(int $uid, array $in): string {
    $do = (string)($in['do'] ?? '');
    $idx = isset($in['idx']) && ctype_digit((string)$in['idx']) ? (int)$in['idx'] : null;
    switch ($do) {
        case 'add': pb_save($uid, null, $in); return 'Block hinzugefügt.';
        case 'save': if ($idx === null) throw new PbError('Block nicht gefunden.'); pb_save($uid, $idx, $in); return 'Block gespeichert.';
        case 'up': case 'down': if ($idx !== null) pb_move($uid, $idx, $do === 'up' ? -1 : 1); return 'Reihenfolge geändert.';
        case 'del': if ($idx !== null) pb_delete($uid, $idx); return 'Block gelöscht.';
        case 'publish': pb_publish($uid, true); return 'Seite veröffentlicht – sie erscheint auf deinem öffentlichen Profil.';
        case 'unpublish': pb_publish($uid, false); return 'Seite nicht mehr öffentlich.';
    }
    throw new PbError('Unbekannte Aktion.');
}
/** Formularfelder eines Blocks (ohne <form>) */
function pb_fields_html(int $uid, array $b, string $pfx): string {
    $t = (string)$b['t'];
    $f = fn(string $label, string $field) => '<label class="me-f" style="display:block;margin:8px 0"><span class="muted" style="display:block;font-size:.85rem">' . e($label) . '</span>' . $field . '</label>';
    $in = fn(string $n, string $v, int $max, string $extra = '') => '<input type="text" name="' . $n . '" value="' . e($v) . '" maxlength="' . $max . '" style="width:100%;box-sizing:border-box;min-height:32px"' . $extra . '>';
    $ta = fn(string $n, string $v, int $max, int $rows = 4) => '<textarea name="' . $n . '" rows="' . $rows . '" maxlength="' . $max . '" style="width:100%;box-sizing:border-box">' . e($v) . '</textarea>';
    $h = $f('Überschrift (optional)', $in('title', (string)($b['title'] ?? ''), 80));
    $uploads = in_array($t, ['image', 'gallery'], true) ? upl_list_user($uid, 200, 0, 'active') : [];
    $uploads = array_values(array_filter($uploads, fn($r) => isset(UPL_TYPES[$r['ext']])));
    switch ($t) {
        case 'text': $h .= $f('Text (höchstens 1500 Zeichen, nur Text – kein HTML)', $ta('text', (string)($b['text'] ?? ''), 1500)); break;
        case 'image':
            $o = '<option value="">– Bild wählen –</option>';
            foreach ($uploads as $r) $o .= '<option value="' . e($r['id']) . '"' . (($b['upload'] ?? '') === $r['id'] ? ' selected' : '') . '>' . e(mb_substr((string)$r['orig_name'], 0, 40) . ' (' . (int)$r['width'] . '×' . (int)$r['height'] . ')') . '</option>';
            $h .= $f('Bild aus deinen Uploads', '<select name="upload" required style="width:100%;min-height:32px">' . $o . '</select>' . ($uploads ? '' : '<small class="muted">Noch keine Uploads – <a href="upload.php">erst ein Bild hochladen</a>.</small>'))
                . $f('Bildbeschreibung (Alt-Text, Pflicht)', $in('alt', (string)($b['alt'] ?? ''), 120, ' required')) . $f('Bildunterschrift (optional)', $in('caption', (string)($b['caption'] ?? ''), 160));
            break;
        case 'links':
            $v = implode("\n", array_map(fn($i) => $i['label'] . ' | ' . $i['url'], (array)($b['items'] ?? [])));
            $h .= $f('Links – eine Zeile je Link: Beschriftung | https://… (höchstens ' . PB_MAX_LINKS . ')', $ta('items', $v, 1200));
            break;
        case 'events':
            $v = implode("\n", array_map(fn($i) => rtrim($i['date'] . ' | ' . $i['title'] . ' | ' . $i['place'] . ' | ' . $i['url'], ' |'), (array)($b['items'] ?? [])));
            $h .= $f('Events – eine Zeile je Termin: JJJJ-MM-TT | Titel | Ort | https://… (Ort und Link optional, höchstens ' . PB_MAX_EVENTS . '; vergangene Termine blendet die Seite aus)', $ta('items', $v, 1500));
            break;
        case 'gallery':
            $c = '';
            foreach ($uploads as $r) $c .= '<label style="display:flex;gap:8px;align-items:center;min-height:28px"><input type="checkbox" name="uploads[]" value="' . e($r['id']) . '"' . (in_array($r['id'], (array)($b['uploads'] ?? []), true) ? ' checked' : '') . '> <span>' . e(mb_substr((string)$r['orig_name'], 0, 40)) . '</span></label>';
            $h .= '<fieldset style="border:0;padding:0;margin:8px 0"><legend class="muted" style="font-size:.85rem">Bilder aus deinen Uploads (höchstens ' . PB_MAX_GALLERY . ')</legend>' . ($c !== '' ? $c : '<p class="muted">Noch keine Uploads – <a href="upload.php">erst Bilder hochladen</a>.</p>') . '</fieldset>';
            break;
    }
    $o = ''; foreach (PB_SIZES as $k => $l) $o .= '<option value="' . $k . '"' . (($b['sz'] ?? 'm') === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h . $f('Größe im 4-Spalten-Raster', '<select name="sz" style="min-height:32px">' . $o . '</select>');
}
function pb_editor_html(int $uid, string $slug, bool $public): string {
    $page = pb_get('profile', (string)$uid);
    $hid = fn(array $kv) => implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">', array_keys($kv), $kv));
    $h = '<div class="me-card"><h3>' . gn_img('baukasten', 22) . ' Seiten-Baukasten</h3><p class="muted">Baue unter deinem öffentlichen Profil eigene Karten aus Blöcken: Text, Bild, Links, Events und Galerie. Es gibt kein freies HTML und keine Skripte – nur diese festen Bausteine. Bilder kommen aus deinen <a href="upload.php">Uploads</a>. Texte laufen durch die Auto-Moderation.</p>';
    if (!$public || $slug === '') $h .= '<p class="bad">Dein Profil ist noch nicht öffentlich. Schalte es unter <a href="me.php?tab=profile">Öffentliches Profil</a> ein und lege eine Adresse fest – dann erscheint die Seite dort.</p>';
    elseif ($page['published']) $h .= '<p class="ok">✓ Veröffentlicht auf <a href="u.php?n=' . e(rawurlencode($slug)) . '">deiner Profilseite</a>.</p>';
    if (pb_held($page)) $h .= '<p class="bad">Ein Text wartet auf die Prüfung durch die Moderation – bis dahin ist die Seite nicht zu sehen.</p>';
    $h .= '<form method="POST" class="me-row">' . $hid(['tab' => 'blocks', 'action' => 'pb']) . ($page['published'] ? '<button class="btn" name="do" value="unpublish">Seite verbergen</button>' : '<button class="btn btn-gold" name="do" value="publish">Seite veröffentlichen</button>') . '</form></div>';
    $last = count($page['blocks']) - 1;
    foreach ($page['blocks'] as $i => $b) {
        [$ic, $nm] = PB_KINDS[$b['t']];
        $h .= '<form method="POST" class="me-card">' . $hid(['tab' => 'blocks', 'action' => 'pb', 'idx' => $i, 't' => $b['t']]) . '<h3>' . gn_sym((string)$ic) . ' ' . e($nm) . ' <span class="muted" style="font-weight:400">· Block ' . ($i + 1) . ' von ' . count($page['blocks']) . '</span></h3>'
            . pb_fields_html($uid, $b, '') . '<div class="me-row"><button class="btn btn-gold" name="do" value="save">Speichern</button>'
            . ($i > 0 ? '<button class="btn" name="do" value="up" aria-label="Block nach oben" formnovalidate>▲</button>' : '') . ($i < $last ? '<button class="btn" name="do" value="down" aria-label="Block nach unten" formnovalidate>▼</button>' : '') . '</div></form>'
            . '<form method="POST" data-confirm="Diesen Block wirklich löschen?" style="margin:-8px 0 14px">' . $hid(['tab' => 'blocks', 'action' => 'pb', 'idx' => $i]) . '<button class="btn btn-sm" name="do" value="del">Block ' . ($i + 1) . ' löschen</button></form>';
    }
    if (count($page['blocks']) < PB_MAX_BLOCKS) {
        $h .= '<div class="me-card"><h3>＋ Neuer Block</h3><div class="me-row">';
        foreach (PB_KINDS as $k => [$ic, $nm]) $h .= '<form method="POST" style="display:inline">' . $hid(['tab' => 'blocks', 'action' => 'pb_new', 't' => $k]) . '<button class="btn">' . gn_sym((string)$ic) . ' ' . e($nm) . '</button></form>';
        $h .= '</div></div>';
    }
    return $h . '<script src="assets/js/creator.js" defer></script>';
}
/** Formular für einen neuen Block dieser Art (leere Felder; „Speichern“ legt ihn an) */
function pb_new_html(int $uid, string $t): string {
    if (!isset(PB_KINDS[$t])) return '';
    [$ic, $nm] = PB_KINDS[$t];
    return '<form method="POST" class="me-card"><input type="hidden" name="tab" value="blocks"><input type="hidden" name="action" value="pb"><input type="hidden" name="t" value="' . e($t) . '">'
        . '<h3>' . gn_sym((string)$ic) . ' Neuer Block: ' . e($nm) . '</h3>' . pb_fields_html($uid, ['t' => $t, 'sz' => 'm'], '') . '<div class="me-row"><button class="btn btn-gold" name="do" value="add">Block anlegen</button> <a class="btn" href="me.php?tab=blocks">Abbrechen</a></div></form>';
}
