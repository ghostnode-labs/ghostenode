<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Kontolöschung in den Diensten – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite; Block „gn-kontodienste“).
 *   php tools/konto-dienste.php export [NR,NR] → {"v":1,"an":true|false,"jobs":[{"id":N,"dienst":"…","sub":"<Konto-Nummer>","adresse":"…"|""}]}
 *        nur fällige Aufträge für Konten, die es auf der Webseite nicht mehr gibt; sub = OIDC-„sub“ = Konto-Nummer
 *   php tools/konto-dienste.php ack < {"done":[id…],"wait":{"id":"Text"},"failed":{…},"manual":{…}}
 *   php tools/konto-dienste.php darf ID PULS  „frei“, wenn genau dieser Auftrag jetzt laufen darf (Schalter, Bedenkzeit, Anhalten) und es noch dieselbe Datenbank ist
 *   php tools/konto-dienste.php puls [NEU]    Lebenszeichen der Datenbank lesen bzw. setzen (32 Hex) – erkennt eine Rückspielung
 *   php tools/konto-dienste.php freigabe an|aus [rueckspielung|konsole|pause|probelauf]   Meldung: Freigabe auf dem Server erteilt/weggenommen
 *   php tools/konto-dienste.php mail ID       Postfach-Auftrag über die lokale Mailcow-API ausführen (Exit 0 erledigt, 1 Fehler, 3 von Hand; Text auf stdout)
 *   php tools/konto-dienste.php nur NR,NR     Probelauf: Stand dieser Konten für die Konsole
 *   php tools/konto-dienste.php bremse [voll|uhr|unlesbar]   Root-Seite hat angehalten
 *   php tools/konto-dienste.php nachlegen DIENST   nach dem Wieder-Einrichten eines Dienstes: Konten aus dem Lösch-Protokoll noch einmal beauftragen
 *   php tools/konto-dienste.php status        → {"offen":n,"pruefen":n,"faellig":n,"entscheiden":<Konten>,"an":true|false}
 * Logik: inc/modules/konto_dienste.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/konto_dienste.php';

$cmd = (string)($argv[1] ?? '');
try {
    switch ($cmd) {
        case 'export':   // mit Nummern (Probelauf): nur Aufträge dieser Konten
            echo json_encode(['v' => 1, 'an' => kdl_an(), 'jobs' => kdl_export(isset($argv[2]) ? kdl_nur_lesen((string)$argv[2]) : [])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
            exit(0);
        case 'ack':
            $in = json_decode((string)stream_get_contents(STDIN, 200000), true);
            if (!is_array($in)) { fwrite(STDERR, "JSON erwartet\n"); exit(2); }
            echo json_encode(kdl_ack($in)), "\n";
            exit(0);
        case 'nachlegen':
            $d = (string)($argv[2] ?? '');
            if (!in_array($d, KDL_ROOT, true)) { fwrite(STDERR, "Dienst unbekannt\n"); exit(2); }
            require_once __DIR__ . '/../inc/modules/konto_loeschen.php';
            echo json_encode(['neu' => kdl_nachlegen(array_column(kl_protokoll_lesen(), 'uid'), [$d])]), "\n";
            exit(0);
        case 'darf':   // unmittelbar vor jedem Auftrag: genau „frei“ oder nichts
            if (!ctype_digit((string)($argv[2] ?? '')) || ($argv[3] ?? '') === '' || !hash_equals(kdl_puls(), (string)$argv[3]) || !kdl_darf((int)$argv[2])) { echo "nein\n"; exit(1); }
            echo "frei\n";
            exit(0);
        case 'mail':
            if (!ctype_digit((string)($argv[2] ?? ''))) exit(2);
            [$c, $t] = kdl_mail_auftrag((int)$argv[2]);
            echo str_replace(["\r", "\n"], ' ', $t), "\n";
            exit($c);
        case 'bremse':
            kdl_bremse_melden((string)($argv[2] ?? 'voll'));
            exit(0);
        case 'nur':   // Zeilen „Nummer<TAB>Stand<TAB>Text<TAB>Ende der Bedenkzeit“ für die Konsole
            foreach (kdl_nur_pruefen(kdl_nur_lesen((string)($argv[2] ?? ''))) as $u => $z) echo $u, "\t", $z[0], "\t", $z[1], "\t", $z[2] ?? 0, "\n";
            exit(0);
        case 'puls':
            echo kdl_puls(isset($argv[2]) ? (string)$argv[2] : null), "\n";
            exit(0);
        case 'freigabe':
            if (!in_array($argv[2] ?? '', ['an', 'aus'], true)) exit(2);
            kdl_freigabe_melden($argv[2] === 'an', (string)($argv[3] ?? ''));
            exit(0);
        case 'status':
            $c = fn(string $s) => (int)site_db()->query("SELECT COUNT(*) FROM konto_dienste WHERE stand = '" . $s . "'")->fetchColumn();
            echo json_encode(['offen' => $c('offen'), 'pruefen' => $c('pruefen'), 'faellig' => kdl_faellig_zahl(), 'entscheiden' => kdl_entscheiden_zahl(), 'an' => kdl_an()]), "\n";
            exit(0);
    }
} catch (Throwable $e) { fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n"); exit(1); }
fwrite(STDERR, "Aufruf: php tools/konto-dienste.php export|ack|nachlegen DIENST|status\n");
exit(2);
