<?php
/**
 * 9.4 Gemeinsames Widget-Layout (Format „ghostnode-widget-layout“, Version 1) – Webseite ↔ VRC Nexus.
 * Beschreibung: docs/widget-layout-format.md (gleiche Datei im App-Repo). Nur die Anordnung: Widget-Kennung, Größe S/M/L/XL, ausgeblendet.
 * Nie persönliche Daten (keine Einstellungen, Texte, Titel, Konten). Strenge Prüfung: ein Fehler → die ganze Datei wird abgelehnt.
 * Gegenstück in der App: apps/vrc-nexus/renderer/js/nexus-widgetlayout.js (gleiche Regeln, gleiche Beispiel-Dateien in den Tests).
 */

const WL_FORMAT = 'ghostnode-widget-layout';
const WL_MAX_ITEMS = 60;
const WL_MAX_BYTES = 16384;
const WL_SIZES = ['s', 'm', 'l', 'xl'];
/** gemeinsame Kennung → Widget der Webseite (widgets/<typ>) */
const WL_SHARED_WEB = ['clock' => 'clock', 'notes' => 'notes', 'market' => 'market', 'links' => 'quicklinks', 'friends' => 'vrchat',
    'events' => 'calendar', 'notifs' => 'notify', 'today' => 'today', 'news' => 'feed'];

/** Rohtext prüfen und normalisiert zurückgeben: ['format','version','columns','page'?, 'items' => [[id,size,hidden]…]] */
function wl_parse(string $raw): array {
    if (strlen($raw) > WL_MAX_BYTES) throw new RuntimeException('Layout-Datei zu groß (höchstens 16 KB).');
    $o = json_decode($raw, false);   // erst als Objekte lesen: nur so sind {} und [] unterscheidbar (strenge Prüfung)
    if ($o === null && json_last_error() !== JSON_ERROR_NONE) throw new RuntimeException('Keine gültige Layout-Datei (JSON).');
    if (!$o instanceof stdClass) throw new RuntimeException('Layout-Datei abgelehnt: kein Objekt');
    if (isset($o->items) && !is_array($o->items)) throw new RuntimeException('Layout-Datei abgelehnt: items muss eine Liste sein');
    foreach ((array)($o->items ?? []) as $i => $it) if (!$it instanceof stdClass) throw new RuntimeException('Layout-Datei abgelehnt: Eintrag ' . ($i + 1) . ': kein Objekt');
    return wl_validate(json_decode($raw, true));
}

function wl_validate($j): array {
    $bad = static function (string $m) { throw new RuntimeException('Layout-Datei abgelehnt: ' . $m); };
    if (!is_array($j) || array_is_list($j) && $j !== []) $bad('kein Objekt');
    foreach (array_keys($j) as $k) if (!in_array($k, ['format', 'version', 'columns', 'page', 'items'], true)) $bad('unbekanntes Feld „' . mb_substr((string)$k, 0, 30) . '“');
    if (($j['format'] ?? null) !== WL_FORMAT) $bad('falsches Format');
    if (($j['version'] ?? null) !== 1) $bad('nur Version 1 wird unterstützt');
    if (($j['columns'] ?? null) !== 4) $bad('columns muss 4 sein');
    $out = ['format' => WL_FORMAT, 'version' => 1, 'columns' => 4];
    if (array_key_exists('page', $j)) {
        if (!is_string($j['page']) || !preg_match('/^[a-z0-9][a-z0-9:_-]{0,39}$/', $j['page'])) $bad('page ungültig');
        $out['page'] = $j['page'];
    }
    if (!isset($j['items']) || !is_array($j['items']) || !array_is_list($j['items'])) $bad('items fehlt');
    if (count($j['items']) > WL_MAX_ITEMS) $bad('höchstens ' . WL_MAX_ITEMS . ' Einträge');
    $seen = []; $items = [];
    foreach ($j['items'] as $i => $it) {
        $n = 'Eintrag ' . ($i + 1) . ': ';
        if (!is_array($it) || (array_is_list($it) && $it !== [])) $bad($n . 'kein Objekt');
        foreach (array_keys($it) as $k) if (!in_array($k, ['id', 'size', 'hidden'], true)) $bad($n . 'unbekanntes Feld');
        $id = $it['id'] ?? null; $sz = $it['size'] ?? null; $hd = $it['hidden'] ?? false;
        if (!is_string($id) || !preg_match('/^(?:(?:web|app):)?[a-z][a-z0-9_-]{0,31}$/', $id)) $bad($n . 'id ungültig');
        if (isset($seen[$id])) $bad($n . 'id doppelt');
        if (!is_string($sz) || !in_array($sz, WL_SIZES, true)) $bad($n . 'size muss s, m, l oder xl sein');
        if (!is_bool($hd)) $bad($n . 'hidden muss true/false sein');
        $seen[$id] = true;
        $items[] = ['id' => $id, 'size' => $sz, 'hidden' => $hd];
    }
    $out['items'] = $items;
    return $out;
}

/** Website-Widgettyp → gemeinsame Kennung (oder „web:<typ>“) */
function wl_web_id(string $type): string {
    $k = array_search($type, WL_SHARED_WEB, true);
    return $k !== false ? (string)$k : 'web:' . $type;
}
/** gemeinsame Kennung → Website-Widgettyp (null = gehört der App / unbekannt) */
function wl_web_type(string $id): ?string {
    if (isset(WL_SHARED_WEB[$id])) return WL_SHARED_WEB[$id];
    if (str_starts_with($id, 'web:')) return substr($id, 4);
    return null;
}

/** Anordnung der Webseite → Layout-Datei. $layout = Widget-Instanzen (in Anzeige-Reihenfolge), $hidden = ausgeblendete uids */
function wl_from_web(array $layout, array $hidden = [], string $page = 'dashboard'): array {
    $items = []; $seen = [];
    foreach ($layout as $w) {
        $type = (string)($w['type'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $type)) continue;
        $id = wl_web_id($type);
        if (isset($seen[$id])) continue;   // dasselbe Widget zweimal (z. B. zwei RSS-Quellen): nur das erste – Inhalte reisen nie mit
        $seen[$id] = true;
        $sz = (string)($w['size'] ?? 'm');
        $items[] = ['id' => $id, 'size' => in_array($sz, WL_SIZES, true) ? $sz : 'm', 'hidden' => in_array((string)($w['uid'] ?? ''), $hidden, true)];
        if (count($items) >= WL_MAX_ITEMS) break;
    }
    return wl_validate(['format' => WL_FORMAT, 'version' => 1, 'columns' => 4, 'page' => $page, 'items' => $items]);
}

/**
 * Layout-Datei → neue Anordnung der Webseite (frische Instanzen, Standard-Einstellungen).
 * $avail = widgets_available(). Liefert ['layout' => […], 'hidden' => [uid…], 'skipped' => n]
 */
function wl_to_web(array $doc, array $avail, int $max = 40): array {
    $doc = wl_validate($doc);
    $layout = []; $hidden = []; $skipped = 0; $used = [];
    foreach ($doc['items'] as $it) {
        $type = wl_web_type($it['id']);
        if ($type === null || !isset($avail[$type]) || !empty($avail[$type]['error']) || isset($used[$type]) || count($layout) >= $max) { $skipped++; continue; }
        $used[$type] = true;
        $uid = substr(bin2hex(random_bytes(6)), 0, 10);
        $layout[] = ['uid' => $uid, 'type' => $type, 'size' => $it['size'], 'cfg' => []];
        if ($it['hidden']) $hidden[] = $uid;
    }
    return ['layout' => $layout, 'hidden' => $hidden, 'skipped' => $skipped];
}
