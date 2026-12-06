<?php
// 📝 Dokumente (CryptPad auf docs.<domain>): neue Dokumente mit einem Klick (öffnet CryptPad in einem neuen Tab) + „Meine Dokumente“.
// Inhalte sind Ende-zu-Ende-verschlüsselt – das Widget zeigt nur Verweise, es liest und speichert nichts. Logik: inc/modules/docs.php
require_once APP_ROOT . '/inc/modules/docs.php';
return [
    'name' => 'Dokumente',
    'icon' => '📝',
    'description' => 'Neue Texte, Tabellen, Whiteboards, Formulare und mehr in CryptPad anlegen – Ende-zu-Ende-verschlüsselt, GhostNode kann sie nicht lesen.',
    'version' => '1.0',
    'author' => 'GHOST NODE',
    'size' => 'm',
    'login' => true,
    'permission' => 'docs.access',
    'group' => 'projects',
    'refresh' => 0,
    'settings' => [],
    'render' => fn(WidgetCtx $w): string => docs_widget_html(current_user()),
];
