<?php
/**
 * 🎨 Themes-Marktplatz für VRC Nexus (8.0.5) – Schnittstellen: Katalog (öffentlich), Einreichen (angemeldet), Prüfen (market.manage).
 * Die App lädt den signierten Katalog über themes.php?api=index und meldet Übernahmen über themes.php?api=got&id=…
 * 9.3: Die Seite selbst ist im gemeinsamen Marktplatz aufgegangen (market.php?type=themes) – alte Links leiten dorthin weiter.
 */
require_once __DIR__ . '/inc/modules/themes_market.php';
require_once __DIR__ . '/inc/core/format.php';
auth_require_setup();

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = function ($d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
    try {
        $act = (string)$_GET['api'];
        if ($act === 'index') { header('Access-Control-Allow-Origin: *'); $out(tm_index()); }
        if ($act === 'got') { tm_count(preg_replace('/[^a-z0-9-]/', '', (string)($_GET['id'] ?? ''))); $out(['ok' => true]); }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new InvalidArgumentException('Nur per POST.');
        if (!is_logged_in()) throw new InvalidArgumentException('Bitte anmelden.');
        if (!same_origin_request()) throw new InvalidArgumentException('Anfrage abgelehnt (fremde Herkunft).');
        $me = current_user();
        if (($tfw = twofa_no2fa_reason($me)) !== '') { audit('Aktion verweigert (2FA-Hebel)', basename(__FILE__) . ' – Anmeldung ohne zweiten Faktor', 'security'); throw new InvalidArgumentException($tfw); }   // 🔐 Anmeldung ohne 2FA (Schalter der Besitzerin)
        switch ($act) {
            case 'submit':
                $json = (string)($_POST['theme'] ?? '');
                if ($json === '' && !empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name']) && filesize($_FILES['file']['tmp_name']) < 20000) $json = (string)file_get_contents($_FILES['file']['tmp_name']);
                if (strlen($json) > 20000) throw new InvalidArgumentException('Theme zu groß.');
                $r = tm_submit($me, $json);
                $out(['msg' => '🎨 ' . $r['theme']['name'] . ($r['status'] === 'approved' ? ' ist veröffentlicht.' : ' ist eingereicht und wartet auf Prüfung.')]);
            case 'review': tm_review((string)($_POST['id'] ?? ''), (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? '')); $out(['msg' => 'Gespeichert.']);
            case 'delete': tm_delete($me, (string)($_POST['id'] ?? '')); $out(['msg' => 'Gelöscht.']);
        }
        throw new InvalidArgumentException('Unbekannte Aktion.');
    } catch (Throwable $e) {
        if (!($e instanceof InvalidArgumentException)) error_log('Themes: ' . $e->getMessage());
        $out(['error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.'], $e instanceof InvalidArgumentException ? 400 : 500);
    }
}

// 9.3: Themes stehen im gemeinsamen Marktplatz (Einreichen, Bewerten, Melden dort; Prüfen im Admin-Bereich → 🧩 Marktplatz)
header('Location: market.php?type=themes', true, 302);
exit;
