<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6: Lader für optionale Zusatzmodule aus eigenen (privaten) Repos – z. B. die Instagram-Brücke (ghostnode-labs/instagramm-bridge).
 *
 * Ein Modul liegt in ext/<id>/module.php (Ordner einstellbar über die Umgebung GN_EXT_DIR – setzt nur root bzw. ein Test).
 * Fehlt die Datei, passiert nichts: die Webseite läuft unverändert, die Admin-Karte zeigt „Modul nicht installiert“.
 * Nur bekannte Module (EXT_MODULES) werden geladen; ein Modul meldet sich mit ext_register() und der passenden API-Version an.
 * Ein fehlerhaftes Modul legt die Seite nie lahm (Fehler wird gemerkt und in der Admin-Karte gezeigt).
 * Auf dem Server legt „ghostnode instagram update“ den Ordner root-eigen und für den Web-Benutzer nur lesbar an.
 * Datenbank: Module legen eigene Tabellen beim ersten Gebrauch idempotent an (die Webseite vergibt ihre Migrationsnummern selbst).
 *
 * 9.8: eigene Seite eines Moduls („Dashboard“, z. B. socialbot.php für den Social-Bot) – nur OPTIONALE Einträge, die API bleibt 1:
 * ältere Module ohne diese Einträge laufen unverändert, ein neueres Modul läuft auch auf einer älteren Webseite (dort ohne eigene Seite).
 *   dashboard_view(?array $user, string $tab)               gibt die Seite aus (Seitenleiste + Inhalt); die Webseite liefert Kopf, Anmeldung, Rechte, CSRF
 *   dashboard_post(string $act, array $in, ?array $user)    → Meldung; wirft InvalidArgumentException mit Text für den Benutzer
 *   dashboard_actions                                       Namen der Aktionen (gleiches Präfix wie die Admin-Aktionen, sonst ignoriert)
 *   dashboard_file(string $name, ?array $user)              optional: privates Vorschaubild → ['mime' => image/jpeg|image/png, 'bytes' => …] oder null
 *   dashboard_title                                         optional: Seitentitel
 * Die Seite verlangt immer das Recht aus EXT_MODULES (nie eins, das das Modul selbst nennt).
 */
require_once __DIR__ . '/../core/common.php';

const EXT_API = 1;
/** id => [Icon, Name, Recht für Admin-Bereich und alle Aktionen, Präfix der Admin-Aktionen] */
const EXT_MODULES = ['instagram' => ['📸', 'Instagram', 'instagram.manage', 'ig_']];
/** 9.8: Modul => eigene Seite (Dashboard) auf der Webseite */
const EXT_DASHBOARDS = ['instagram' => 'socialbot.php'];

function ext_dir(): string {
    $d = getenv('GN_EXT_DIR');
    return is_string($d) && $d !== '' ? rtrim($d, '/') : APP_ROOT . '/ext';
}
function ext_file(string $id): string { return ext_dir() . '/' . $id . '/module.php'; }
function ext_present(string $id): bool { return isset(EXT_MODULES[$id]) && is_file(ext_file($id)); }

/** Anmeldung eines Moduls (aus seinem module.php) */
function ext_register(string $id, array $info): void {
    if (!isset(EXT_MODULES[$id])) return;
    if ((int)($info['api'] ?? 0) !== EXT_API) { $GLOBALS['__ext_err'][$id] = 'Modul passt nicht zu dieser Webseite (API ' . (int)($info['api'] ?? 0) . ', erwartet ' . EXT_API . ').'; return; }
    $GLOBALS['__ext'][$id] = $info + ['version' => '?', 'actions' => []];
}

/** Modul laden (einmal) → true, wenn vorhanden und angemeldet */
function ext_load(string $id): bool {
    static $tried = [];
    if (isset($GLOBALS['__ext'][$id])) return true;
    if (isset($tried[$id]) || !ext_present($id)) return false;
    $tried[$id] = true;
    try { require_once ext_file($id); }
    catch (Throwable $e) { $GLOBALS['__ext_err'][$id] = 'Modul ließ sich nicht laden: ' . mb_substr($e->getMessage(), 0, 200); unset($GLOBALS['__ext'][$id]); return false; }
    if (!isset($GLOBALS['__ext'][$id]) && !isset($GLOBALS['__ext_err'][$id])) $GLOBALS['__ext_err'][$id] = 'Modul hat sich nicht angemeldet.';
    return isset($GLOBALS['__ext'][$id]);
}
function ext_info(string $id): ?array { return ext_load($id) ? $GLOBALS['__ext'][$id] : null; }

/** Zustand für die Admin-Karte: missing | error | ready (+ Version, Hinweis bei beschreibbaren Moduldateien) */
function ext_state(string $id): array {
    if (!ext_present($id)) return ['state' => 'missing'];
    if (!ext_load($id)) return ['state' => 'error', 'error' => (string)($GLOBALS['__ext_err'][$id] ?? 'unbekannter Fehler')];
    $info = $GLOBALS['__ext'][$id];
    return ['state' => 'ready', 'version' => (string)$info['version'], 'writable' => @is_writable(ext_file($id))];
}

/** Admin-Aktionen aller geladenen Module → Recht (immer das Recht aus EXT_MODULES, nie eins, das das Modul selbst nennt) */
function ext_admin_actions(): array {
    $out = [];
    foreach (EXT_MODULES as $id => [, , $perm, $prefix]) {
        if (!ext_load($id)) continue;
        foreach ((array)$GLOBALS['__ext'][$id]['actions'] as $a) if (is_string($a) && strpos($a, $prefix) === 0 && preg_match('/^[a-z0-9_]{3,40}$/', $a)) $out[$a] = $perm;
    }
    return $out;
}
function ext_module_for_action(string $act): ?string {
    foreach (EXT_MODULES as $id => [, , , $prefix]) if (strpos($act, $prefix) === 0 && isset(ext_admin_actions()[$act])) return $id;
    return null;
}

/** Hintergrund-Aufgabe „🧩 Zusatzmodule“: Aufgaben aller geladenen Module → Ergebnistext */
function ext_tasks_run(): string {
    $out = [];
    foreach (array_keys(EXT_MODULES) as $id) {
        if (!ext_load($id)) continue;
        $fn = $GLOBALS['__ext'][$id]['task'] ?? null;
        if (!is_string($fn) || !function_exists($fn)) continue;
        try { $out[] = (string)$fn(); } catch (Throwable $e) { $out[] = EXT_MODULES[$id][1] . ': Fehler – ' . mb_substr($e->getMessage(), 0, 160); }
    }
    return $out ? implode(' · ', $out) : 'keine Zusatzmodule installiert';
}

/**
 * 🔌 Claude-Konnektor eines Moduls (optionale Einträge, API bleibt 1): mcp_tools() → [Werkzeug-Beschreibung …], mcp_call(name, args, user, ctx) → Ergebnis.
 * → ['tools' => fn, 'call' => fn] oder null. Recht, Anmeldung, Scope, Not-Aus und Protokoll prüft die Webseite (mcpconn.php); das Modul prüft seine Regeln selbst.
 */
function ext_mcp(string $id): ?array {
    if (!isset(EXT_MODULES[$id]) || !ext_load($id)) return null;
    $info = $GLOBALS['__ext'][$id];
    $t = $info['mcp_tools'] ?? null; $c = $info['mcp_call'] ?? null;
    if (!is_string($t) || !function_exists($t) || !is_string($c) || !function_exists($c)) return null;
    return ['tools' => $t, 'call' => $c];
}

/**
 * 9.8: Dashboard eines geladenen Moduls → ['view' => fn, 'post' => fn, 'file' => fn|null, 'actions' => [Name => true], 'title' => …, 'perm' => …, 'page' => …]
 * oder null (Modul fehlt, Fehler, oder Modul ohne Dashboard – dann bleibt nur der Admin-Bereich).
 */
function ext_dashboard(string $id): ?array {
    if (!isset(EXT_DASHBOARDS[$id], EXT_MODULES[$id]) || !ext_load($id)) return null;
    $info = $GLOBALS['__ext'][$id];
    $view = $info['dashboard_view'] ?? null; $post = $info['dashboard_post'] ?? null; $file = $info['dashboard_file'] ?? null;
    if (!is_string($view) || !function_exists($view) || !is_string($post) || !function_exists($post)) return null;
    $prefix = EXT_MODULES[$id][3];
    $acts = [];
    foreach ((array)($info['dashboard_actions'] ?? []) as $a) if (is_string($a) && strpos($a, $prefix) === 0 && preg_match('/^[a-z0-9_]{3,40}$/', $a)) $acts[$a] = true;
    $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($info['dashboard_title'] ?? ''))) ?: EXT_MODULES[$id][1];
    return ['view' => $view, 'post' => $post, 'file' => is_string($file) && function_exists($file) ? $file : null, 'actions' => $acts,
            'title' => mb_substr($title, 0, 60), 'perm' => EXT_MODULES[$id][2], 'page' => EXT_DASHBOARDS[$id]];
}
