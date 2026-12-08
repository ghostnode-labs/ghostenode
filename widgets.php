<?php
/**
 * JSON-Schnittstelle der Startseiten-Widgets:
 *   render  – Widget neu zeichnen (Auto-Aktualisierung)
 *   action  – Aktion eines Widgets ausführen (z. B. Aufgabe abhaken), danach neu zeichnen
 *   add / remove / size / settings / reorder – Anordnung ändern (Recht „widgets.manage“)
 *   prefs / prefs_reset / prefs_export / prefs_import – 9.0: persönliche Ansicht je Konto (Reihenfolge, ausgeblendet, eingeklappt)
 *   layout_export / layout_import – 9.4: gemeinsames Widget-Layout mit VRC Nexus (docs/widget-layout-format.md, nur Anordnung, keine Inhalte);
 *                                   prefs_import erkennt diese Dateien ebenfalls
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/widgets.php';
require_once __DIR__ . '/inc/core/widgetlayout.php';

auth_require_setup();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$in = $_POST + $_GET;
$act = (string)($in['act'] ?? '');
$out = ['ok' => true];
try {
    $manage = ['add', 'remove', 'size', 'settings', 'reorder'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') guard_post(null);
    if (in_array($act, $manage, true) && !widgets_can_arrange()) throw new RuntimeException('Dafür fehlt das Recht „Startseiten-Widgets anordnen“ – oder schalte „Mein Dashboard“ ein.');
    if ($act === 'mine') {   // Baukasten: eigenes Dashboard an/aus
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Nur per POST.');
        widgets_mine_set(!empty($in['on']) && $in['on'] !== '0');
        echo json_encode(['ok' => true, 'mine' => widgets_mine()]); exit;
    }
    if ($act === 'layout_export') {   // 9.4: Anordnung für VRC Nexus (oder ein anderes Konto) – nur Kennungen, Größen, ausgeblendet
        if (!is_logged_in()) throw new RuntimeException('Bitte anmelden.');
        $pr = widgets_prefs();
        $lay = array_values(array_filter(widgets_apply_prefs(widgets_layout(), $pr), 'widget_visible'));
        header('Content-Disposition: attachment; filename="ghostnode-widget-layout_' . date('Y-m-d') . '.json"');
        echo json_encode(wl_from_web($lay, $pr['hidden']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); exit;
    }
    if ($act === 'prefs_import' && is_string($in['data'] ?? null) && str_contains((string)$in['data'], '"' . WL_FORMAT . '"')) $act = 'layout_import';
    if ($act === 'layout_import') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Nur per POST.');
        if (!is_logged_in()) throw new RuntimeException('Bitte anmelden – das eigene Dashboard wird im Konto gespeichert.');
        $r = wl_to_web(wl_parse((string)($in['data'] ?? '')), widgets_available());
        if (!$r['layout']) throw new RuntimeException('Kein Widget der Datei gibt es auf der Webseite (' . $r['skipped'] . ' übersprungen).');
        widgets_mine_set(true);
        widgets_layout_save($r['layout']);
        widgets_prefs_save(['order' => array_column($r['layout'], 'uid'), 'hidden' => $r['hidden'], 'min' => [], 'group' => '']);
        audit('Widget-Layout importiert', count($r['layout']) . ' Widgets, ' . $r['skipped'] . ' übersprungen');
        echo json_encode(['ok' => true, 'widgets' => count($r['layout']), 'skipped' => $r['skipped']]); exit;
    }
    if (in_array($act, ['prefs', 'prefs_reset', 'prefs_import'], true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Nur per POST.');
        if (!is_logged_in()) throw new RuntimeException('Bitte anmelden – die persönliche Anordnung wird im Konto gespeichert.');
        if ($act === 'prefs') {
            $cur = widgets_prefs();
            foreach (['order', 'hidden', 'min'] as $k) if (isset($in[$k])) $cur[$k] = (array)json_decode((string)$in[$k], true);
            if (isset($in['group'])) $cur['group'] = (string)$in['group'];
            echo json_encode(['ok' => true, 'prefs' => widgets_prefs_save($cur)]); exit;
        }
        if ($act === 'prefs_reset') { user_pref_delete((int)current_user()['id'], 'dash'); echo json_encode(['ok' => true]); exit; }
        // Import: Datei aus „Exportieren“
        $j = json_decode((string)($in['data'] ?? ''), true);
        if (!is_array($j) || ($j['format'] ?? '') !== 'ghostnode-dashboard') throw new RuntimeException('Keine gültige Dashboard-Datei.');
        $n = 0;
        $prefs = (array)($j['prefs'] ?? []);
        if (!empty($j['layout']) && is_array($j['layout'])) {   // Widgets der Datei ins eigene Dashboard (Baukasten) übernehmen
            $avail = widgets_available();
            $lay = []; $map = [];
            foreach (array_slice($j['layout'], 0, 40) as $w) {
                $t = (string)($w['type'] ?? '');
                $t = WIDGET_TYPE_RENAMES[$t] ?? $t;   // Dateien aus älteren Versionen
                if (!isset($avail[$t]) || !empty($avail[$t]['error'])) continue;
                $new = substr(bin2hex(random_bytes(6)), 0, 10);   // immer neue IDs: nie fremde Inhalte übernehmen
                $map[(string)($w['uid'] ?? '')] = $new;
                $lay[] = ['uid' => $new, 'type' => $t,
                          'size' => isset(WIDGET_SIZES[$w['size'] ?? '']) ? $w['size'] : $avail[$t]['size'], 'cfg' => widget_clean_cfg($avail[$t], (array)($w['cfg'] ?? []))];
            }
            if ($lay) { widgets_mine_set(true); widgets_layout_save($lay); $n = count($lay);
                foreach (['order', 'hidden', 'min'] as $k) $prefs[$k] = array_values(array_filter(array_map(function ($x) use ($map) { return $map[(string)$x] ?? ''; }, (array)($prefs[$k] ?? []))));
            }
        }
        widgets_prefs_save($prefs);
        audit('Dashboard importiert', $n ? $n . ' Widgets' : 'nur Ansicht');
        echo json_encode(['ok' => true, 'widgets' => $n]); exit;
    }
    if ($act === 'prefs_export') {
        if (!is_logged_in()) throw new RuntimeException('Bitte anmelden.');
        header('Content-Disposition: attachment; filename="ghostnode-dashboard_' . date('Y-m-d') . '.json"');
        $exp = ['format' => 'ghostnode-dashboard', 'version' => 1, 'exported' => date('c'), 'prefs' => widgets_prefs()];
        if (widgets_mine()) $exp['layout'] = widgets_layout();   // nur das eigene Dashboard – die gemeinsame Anordnung gehört allen
        echo json_encode($exp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
    }
    $uid = preg_replace('/\W/', '', (string)($in['uid'] ?? ''));
    $layout = widgets_layout();
    $avail = widgets_available();

    switch ($act) {
        case 'render':
        case 'action':
            $inst = widget_find($uid);
            if (!$inst) throw new RuntimeException('Widget nicht gefunden.');
            $m = $avail[$inst['type']] ?? null;
            if (!$m || !widget_allowed($m) || (!widget_visible($inst) && !widgets_can_arrange())) throw new RuntimeException('Kein Zugriff.');
            if ($act === 'action') {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('Nur per POST.');
                if (!is_callable($m['action'] ?? null)) throw new RuntimeException('Dieses Widget hat keine Aktionen.');
                $out['msg'] = ($m['action'])(widget_ctx($inst), (string)($in['op'] ?? ''), $in);
            }
            $out['html'] = widget_body($inst);
            break;
        case 'add':
            $type = (string)($in['type'] ?? '');
            if (!isset($avail[$type]) || !empty($avail[$type]['error'])) throw new RuntimeException('Unbekanntes Widget.');
            if (count($layout) >= 40) throw new RuntimeException('Maximal 40 Widgets.');
            $inst = ['uid' => substr(bin2hex(random_bytes(6)), 0, 10), 'type' => $type, 'size' => $avail[$type]['size'] ?? 's', 'cfg' => []];
            $layout[] = $inst;
            widgets_layout_save($layout);
            audit('Widget hinzugefügt', $avail[$type]['name']);
            $out['html'] = widget_card($inst, true);
            $m = $avail[$type];
            $out['assets'] = ['css' => $m['has_css'] ? 'widgets/' . $type . '/widget.css?v=' . $m['mtime'] : '', 'js' => $m['has_js'] ? 'widgets/' . $type . '/widget.js?v=' . $m['mtime'] : ''];
            break;
        case 'remove':
            $layout = array_values(array_filter($layout, function ($w) use ($uid) { return $w['uid'] !== $uid; }));
            widgets_layout_save($layout);
            set_setting('widget_state_' . $uid, '');
            if ($uid !== '') site_db()->prepare('DELETE FROM user_kv WHERE pkey = ?')->execute(['ws:' . $uid]);   // private Inhalte aller Konten
            break;
        case 'size':
            $keys = array_keys(WIDGET_SIZES);
            foreach ($layout as &$w) if ($w['uid'] === $uid) {
                $w['size'] = isset(WIDGET_SIZES[$in['size'] ?? '']) ? $in['size'] : $keys[(array_search($w['size'] ?? 's', $keys, true) + 1) % count($keys)];
                $out['size'] = $w['size'];
                $out['label'] = WIDGET_SIZES[$w['size']];
            }
            unset($w);
            widgets_layout_save($layout);
            break;
        case 'settings':
            foreach ($layout as &$w) if ($w['uid'] === $uid) {
                $m = $avail[$w['type']] ?? null;
                if (!$m) throw new RuntimeException('Widget nicht installiert.');
                if (isset($in['cfg'])) {
                    $w['cfg'] = widget_clean_cfg($m, (array)json_decode((string)$in['cfg'], true));
                    $out['card'] = widget_card($w, true);
                } else {
                    $out['schema'] = widget_settings_schema($m);
                    $out['values'] = widget_ctx($w)->cfg + ['_title' => $w['cfg']['_title'] ?? ''];
                    $out['name'] = $m['name'];
                }
            }
            unset($w);
            widgets_layout_save($layout);
            break;
        case 'reorder':
            $order = array_flip(array_map('strval', (array)json_decode((string)($in['order'] ?? '[]'), true)));
            usort($layout, function ($a, $b) use ($order) { return ($order[$a['uid']] ?? 999) <=> ($order[$b['uid']] ?? 999); });
            widgets_layout_save($layout);
            break;
        case 'catalog':
            if (!widgets_can_arrange()) throw new RuntimeException('Kein Zugriff.');
            $used = array_count_values(array_column($layout, 'type'));
            $out['widgets'] = array_values(array_map(function ($t, $m) use ($used) {
                return ['type' => $t, 'name' => $m['name'], 'icon' => $m['icon'], 'description' => $m['description'], 'version' => $m['version'], 'author' => $m['author'],
                        'error' => $m['error'] ?? '', 'used' => $used[$t] ?? 0, 'permission' => $m['permission'] ? (PERMISSIONS[$m['permission']][0] ?? $m['permission']) : '', 'login' => !empty($m['login'])];
            }, array_keys($avail), $avail));
            break;
        default:
            throw new RuntimeException('Unbekannte Aktion.');
    }
} catch (Throwable $e) {
    http_response_code(400);
    $out = ['error' => $e->getMessage()];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
