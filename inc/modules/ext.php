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
 */
require_once __DIR__ . '/../core/common.php';

const EXT_API = 1;
/** id => [Icon, Name, Recht für Admin-Bereich und alle Aktionen, Präfix der Admin-Aktionen] */
const EXT_MODULES = ['instagram' => ['📸', 'Instagram', 'instagram.manage', 'ig_']];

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
