<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 🗂️ Seiten: Karte „Startseite: Bilder der Dienste“ – je Dienst ein Bild hochladen oder entfernen (Recht pages.manage).
 * Bild-Prüfung und Neukodierung (GD, Metadaten weg) in gm_img_store(); Auslieferung über media.php. Jede Änderung steht im Audit-Log.
 */
require_once __DIR__ . '/../modules/landing.php';

const LANDING_ADMIN_ACTIONS = ['landing_shot' => 'pages.manage'];

function admin_landing_post(string $act, array $in): string {
    if (!isset(LANDING_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $u = current_user();
    if (!$u || !empty($u['preview']) || !can(LANDING_ADMIN_ACTIONS[$act])) {
        audit('Aktion verweigert', 'Fehlendes Recht: pages.manage für ' . $act, 'warn');
        throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „Seiten verwalten“.');
    }
    $key = (string)($in['svc'] ?? '');
    $remove = !empty($in['remove']);
    $msg = landing_shot_save((int)$u['id'], $key, $_FILES['shot'] ?? null, $remove);
    audit($remove ? 'Startseite: Dienst-Bild entfernt' : 'Startseite: Dienst-Bild geändert', $key);
    return $msg;
}

function admin_landing_view(): void {
    if (!can('pages.manage')) return;
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('medien', 22) . ' Startseite: Bilder der Dienste</span><a class="btn btn-sm" href="index.php#dienste">Startseite ansehen</a></div>'
        . '<p class="muted small">Ein Bild pro Dienst-Karte (PNG, JPEG oder WebP, höchstens 3 MB; Seitenverhältnis 16:9 passt am besten). Ohne Bild steht ein Platzhalter. Zeige keine echten Konten oder privaten Daten.</p>'
        . '<div class="table-wrap"><table class="tbl"><thead><tr><th>Dienst</th><th>Bild</th><th>Neues Bild</th></tr></thead><tbody>';
    foreach (array_merge(array_map(fn($x) => [$x[0], $x[1]], LANDING_SERVICES), LANDING_APP_SLOTS) as $k => $s) {
        $id = landing_shot_id($k);
        $state = $id !== '' ? 'hochgeladen' : (landing_static_shot($k) !== '' ? 'mitgeliefert' : 'Platzhalter');
        echo '<tr><td>' . gn_sym((string)$s[1]) . ' ' . e($s[0]) . '</td><td>' . e($state) . '</td><td>'
            . '<form method="POST" enctype="multipart/form-data" class="inline"><input type="hidden" name="tab" value="pages"><input type="hidden" name="action" value="landing_shot"><input type="hidden" name="svc" value="' . e($k) . '">'
            . '<label class="sr-only" for="ls-' . e($k) . '">Bild für ' . e($s[0]) . '</label><input type="file" id="ls-' . e($k) . '" name="shot" accept="image/png,image/jpeg,image/webp"> '
            . '<button class="btn btn-sm btn-gold">Hochladen</button>'
            . ($id !== '' ? ' <button class="btn btn-sm" name="remove" value="1" formnovalidate>Entfernen</button>' : '') . '</form></td></tr>';
    }
    echo '</tbody></table></div></div>';
}
