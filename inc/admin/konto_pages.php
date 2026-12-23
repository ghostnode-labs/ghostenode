<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → „Mein Konto“ und „System & Wartung“: eigene Unterseiten statt einer langen Seite (Besitzerin, 2026-12-20) – gleiches Muster wie
 * inc/admin/system_pages.php (Pillen-Untermenü, Rücksprung nach dem Speichern über back_q, alte Anker → neue Unterseite).
 * Reine Darstellung: Jede Karte behält ihre eigenen Rechte-/Besitzerin-/RootAdmin-/2FA-Prüfungen, jede POST-Aktion ihren Handler (admin.php).
 * Unterseite per ?k=…; ohne oder mit unbekanntem Wert gilt die erste sichtbare Seite.
 */
require_once __DIR__ . '/system_pages.php';   // zs_css(), zs_legacy_script() … (Untermenü-Stil, Weiterleitungs-Skript)

/** Mein Konto: Unterseite => [Symbol, Name]. Jede Karte steht auf genau einer (Zuordnung: KP_CARDS). */
const KP_KONTO = [
    'anmeldung'      => ['🔐', 'Anmeldung'],
    'profil'         => ['👤', 'Profil'],
    'verknuepfungen' => ['🔌', 'Verknüpfungen'],
    'geraete'        => ['🖥️', 'Geräte & Aktivität'],
];
/** System & Wartung: Unterseite => [Symbol, Name] */
const KP_SYSTEM = [
    'wartung'        => ['🛠', 'Wartung & Aufgaben'],
    'einstellungen'  => ['⚙️', 'Einstellungen'],
    'domains'        => ['🌐', 'Domains & Weiterleitungen'],
    'foederation'    => ['🔗', 'Föderation'],
];
/** Welche Karte auf welcher Unterseite steht: Reiter => Unterseite => Kartenkennungen (Test: tools/tests/zkonto_test.php prüft das gegen admin.php) */
const KP_CARDS = [
    'account' => [
        'anmeldung'      => ['kc-profil', 'passwort-setzen', 'tfa', 'tfa-session', 'tfa-owner', 'passkeys', 'notfallcodes', 'aenderungen', 'seclevel'],
        'profil'         => ['kc-email', 'kc-konto', 'kc-rechte'],
        'verknuepfungen' => ['mailcow', 'dlink', 'uhr'],
        'geraete'        => ['kc-geraete', 'kc-aktivitaeten'],
    ],
    'system' => [
        'wartung'        => ['kc-webseite', 'kc-systemstatus', 'kc-speicher', 'kc-werkzeuge', 'kc-aufgaben', 'kc-backups'],
        'einstellungen'  => ['privacy', 'support', 'kc-registrierung'],
        'domains'        => ['domains'],
        'foederation'    => ['federation', 'activitypub'],
    ],
];
/** Alte Adresse (Anker nach #) → [Reiter, Unterseite]. Anker bleiben gleich; zsys-legacy.js springt von der alten Standardseite dorthin. */
const KP_LEGACY_ANCHORS = [
    // Mein Konto (Standardseite: Anmeldung)
    'dlink' => ['account', 'verknuepfungen'], 'tglink' => ['account', 'verknuepfungen'], 'uhr' => ['account', 'verknuepfungen'], 'mailcow' => ['account', 'verknuepfungen'],
    // System & Wartung (Standardseite: Wartung & Aufgaben)
    'privacy' => ['system', 'einstellungen'], 'support' => ['system', 'einstellungen'], 'domains' => ['system', 'domains'],
    'federation' => ['system', 'foederation'], 'activitypub' => ['system', 'foederation'],
];

function kp_ctx(?string $tab = null, string $sub = ''): array {
    static $c = ['', ''];
    if ($tab !== null) $c = [$tab, $sub];
    return $c;
}
/** Adresse einer Unterseite */
function kp_url(string $tab, string $sub): string { return 'admin.php?tab=' . $tab . '&k=' . $sub; }
/** Gültige Unterseite aus ?k= (sonst die erste); $visible = Schlüssel der Seiten mit mindestens einer sichtbaren Karte */
function kp_pick(array $visible, string $want, string $force = ''): string {
    if ($force !== '' && in_array($force, $visible, true)) return $force;
    return in_array($want, $visible, true) ? $want : (string)($visible[0] ?? '');
}
/** Verstecktes Feld für Formulare der aktuellen Unterseite: nach dem Speichern zurück auf genau diese Seite (admin.php liest back_q) */
function kp_back(): string {
    [, $s] = kp_ctx();
    return $s !== '' ? '<input type="hidden" name="back_q" value="k=' . htmlspecialchars($s, ENT_QUOTES) . '">' : '';
}
/** Kompakte Linkleiste der Unterseiten (nur Seiten mit sichtbarer Karte), aktuelle Seite mit aria-current */
function kp_submenu_html(string $tab, array $pages, array $visible, string $cur, string $label): string {
    $h = zs_css() . '<nav class="zs-sub" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '"><ul>';
    foreach ($visible as $k) {
        [$ic, $n] = $pages[$k];
        $h .= '<li><a href="' . htmlspecialchars(kp_url($tab, $k)) . '"' . ($k === $cur ? ' class="on" aria-current="page"' : '') . '><span aria-hidden="true">' . gn_icon_html($ic, 'kp:' . $k, 18) . '</span> ' . htmlspecialchars($n) . '</a></li>';
    }
    return $h . '</ul></nav>';
}
/** Weiterleitungs-Skript für alte Anker (admin.php?tab=account#uhr …): Zuordnung als data-Attribut (kein Inline-Skript) */
function kp_legacy_script(string $tab): string {
    $map = [];
    foreach (KP_LEGACY_ANCHORS as $a => [$t, $s]) if ($t === $tab) $map[$a] = kp_url($t, $s);
    return '<script src="assets/js/zsys-legacy.js?v=' . (int)@filemtime(APP_ROOT . '/assets/js/zsys-legacy.js') . '" data-map="' . htmlspecialchars((string)json_encode($map), ENT_QUOTES) . '"></script>';
}
