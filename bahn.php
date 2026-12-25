<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner – Bahn: Verbindungen, Abfahrtstafel, einzelne Fahrt, Export (Logik: inc/modules/bahn.php, Daten von Transitous).
 * Alles geht ohne JavaScript (Formulare, POST); assets/js/bahn.js ergänzt nur Haltestellen-Vorschläge und „Start/Ziel tauschen“.
 * <title>GhostPlaner – Bahn</title>
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/bahn.php';
require_once __DIR__ . '/inc/core/uiicons.php';
require_once __DIR__ . '/inc/core/jsonguard.php';
require_permission('planer.use');

$me = current_user();
$uid = (int)$me['id'];
$may = bahn_may($me);
// eigene Pläne für „In einen Plan übernehmen“ (nur lesen)
$planListe = [];
require_once __DIR__ . '/inc/modules/conplan.php';
if ($may) { try { foreach (con_load($uid)['plans'] as $pl) if (empty($pl['archived'])) $planListe[] = ['id' => $pl['id'], 'name' => $pl['name']]; } catch (Throwable $e) { error_log('bahn: ' . get_class($e)); } }
$h = fn($v) => e((string)$v);
$in = fn(string $k, string $def = '') => is_string($_POST[$k] ?? null) ? $_POST[$k] : $def;
$now = (new DateTimeImmutable('@' . bahn_now()))->setTimezone(new DateTimeZone(BAHN_TZ));
$act = '';
$error = ''; $tafelFehler = '';
$suche = null; $tafel = null; $fahrt = null; $tafelZeit = 0;
$halte = ['von' => null, 'nach' => null, 'halt' => null];
$weitere = ['von' => [], 'nach' => [], 'halt' => []];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $act = $in('act');
    $json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false && $act === 'halte';
    if ($json) json_guard();
    guard_post('planer.use');
    session_write_close();   // die Abfrage bei der Quelle kann dauern
    if ($json) {
        $out = ['halte' => []];
        try {
            if (!$may) throw new BahnError('Kein Zugang.');
            foreach (bahn_halte($uid, $in('q'), true) as $x) $out['halte'][] = ['name' => $x['name'], 'token' => bahn_token($x), 'art' => implode(', ', $x['art'])];
        } catch (BahnError $e) { $out = ['error' => $e->getMessage()]; }
        json_guard_clean();
        if (isset($out['error'])) http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    try {
        if (!$may) throw new BahnError('Kein Zugang.');
        if ($act === 'ics' || $act === 'json') {
            $r = bahn_unpack($_POST['reise'] ?? null, $_POST['sig'] ?? null);
            $name = 'reise-' . substr((string)$r['abfahrt']['soll'], 0, 10) . ($act === 'ics' ? '.ics' : '.json');
            header('Content-Type: ' . ($act === 'ics' ? 'text/calendar' : 'application/json') . '; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            echo $act === 'ics' ? bahn_ics($r) : json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($act === 'suche') {
            $von = bahn_wahl($uid, $_POST, 'von', 'einen Start');
            $nach = bahn_wahl($uid, $_POST, 'nach', 'ein Ziel');
            foreach (['von' => $von, 'nach' => $nach] as $k => $w) { $halte[$k] = $w['halt']; $weitere[$k] = $w['weitere']; }
            $o = bahn_optionen($_POST);
            $ts = bahn_zeit($in('datum'), $in('uhr'), $o['ankunft'] ? $nach['halt']['zone'] : $von['halt']['zone']);
            $suche = bahn_verbindungen($uid, $von['halt'], $nach['halt'], $ts, $o, bahn_cursor($in('zeiger')));
        } elseif ($act === 'tafel') {
            $w = bahn_wahl($uid, $_POST, 'halt', 'eine Haltestelle');
            $halte['halt'] = $w['halt']; $weitere['halt'] = $w['weitere'];
            $tafelZeit = bahn_zeit($in('t_datum'), $in('t_uhr'), $w['halt']['zone']);
            $tafel = bahn_tafel($uid, $w['halt'], $tafelZeit, $in('t_art') === 'an');
        } elseif ($act === 'fahrt') {
            $fahrt = bahn_fahrt($uid, $in('fahrt_id'));
        }
    } catch (BahnError $e) {
        if ($act === 'tafel') $tafelFehler = $e->getMessage(); else $error = $e->getMessage();
    }
}
header('Cache-Control: no-store');

// ---------------------------------------------------------------- Anzeige-Hilfen
$dt = fn(string $iso) => new DateTimeImmutable($iso);
/** Uhrzeit in der Zone des Halts; Folgetag und fremde Zone werden dazugeschrieben */
$uhr = function (string $iso, ?string $bezug = null) use ($dt, $h): string {
    $d = $dt($iso);
    $s = $d->format('H:i');
    if ($bezug !== null) {
        $diff = (int)$dt(substr($bezug, 0, 10))->diff($dt($d->format('Y-m-d')))->format('%r%a');
        if ($diff !== 0) $s .= ' (' . ($diff > 0 ? '+' : '') . $diff . ' ' . (abs($diff) === 1 ? 'Tag' : 'Tage') . ')';
    }
    if ($d->getOffset() !== $d->setTimezone(new DateTimeZone(BAHN_TZ))->getOffset()) $s .= ' Ortszeit ' . $d->format('P');
    return $h($s);
};
$tag = function (string $iso) use ($dt): string { $d = $dt($iso); return ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)$d->format('w')] . ', ' . $d->format('d.m.Y'); };
/** Verspätung als Text und Zeichen (nie nur Farbe) */
$status = function (array $p, bool $ausfall = false): string {
    if ($ausfall) return '<span class="bp-st bp-bad">' . gn_ui('fehler') . ' fällt aus</span>';
    $m = bahn_delay_min($p);
    if ($m === null) return '<span class="bp-st bp-plan">' . gn_ui('uhr') . ' nur Fahrplan</span>';
    if ($m === 0) return '<span class="bp-st bp-ok">' . gn_ui('ok') . ' pünktlich</span>';
    return $m > 0 ? '<span class="bp-st bp-warn">' . gn_ui('warnung') . ' +' . $m . ' Min. verspätet</span>' : '<span class="bp-st bp-ok">' . gn_ui('info') . ' ' . -$m . ' Min. früher</span>';
};
/** Soll-Zeit, bei Abweichung mit Ist-Zeit */
$zeit = function (array $p, ?string $bezug = null) use ($uhr): string {
    $soll = '<time datetime="' . e($p['soll']) . '">' . $uhr($p['soll'], $bezug) . '</time>';
    if ($p['ist'] === null || (bahn_delay_min($p) ?? 0) === 0) return '<b class="bp-zeit">' . $soll . '</b>';
    return '<b class="bp-zeit"><time datetime="' . e($p['ist']) . '">' . $uhr($p['ist'], $bezug) . '</time></b> <span class="bp-statt">statt ' . $soll . '</span>';
};
$gleis = function (array $p) use ($h): string {
    if ($p['gleis_ist'] === '') return '';
    if ($p['gleis_soll'] !== $p['gleis_ist']) return '<span class="bp-gleis bp-warn">' . gn_ui('warnung') . ' Gleis ' . $h($p['gleis_ist']) . ' (geändert, vorher ' . $h($p['gleis_soll']) . ')</span>';
    return '<span class="bp-gleis">Gleis ' . $h($p['gleis_ist']) . '</span>';
};
$min = fn(int $m) => $m >= 60 ? intdiv($m, 60) . ' Std. ' . ($m % 60) . ' Min.' : $m . ' Min.';
$csrf = csrf_field();
$versteckt = function (array $felder) use ($h): string {
    $o = '';
    foreach ($felder as $k => $v) $o .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
    return $o;
};
/** ein Halt-Feld mit Vorschlägen und – nach einer Suche – Auswahl der anderen Treffer */
$haltFeld = function (string $feld, string $label) use ($h, $in, $halte, $weitere): string {
    $cur = $halte[$feld];
    $text = $cur ? $cur['name'] : $in($feld);
    $tok = $cur ? bahn_token($cur) : $in($feld . '_token');
    $o = '<div class="bp-f bp-halt"><label for="bp-' . $feld . '">' . $h($label) . '</label>'
        . '<input type="text" id="bp-' . $feld . '" name="' . $feld . '" value="' . $h($text) . '" maxlength="180" required autocomplete="off" list="bp-' . $feld . '-liste" data-halt data-no-i18n>'
        . '<datalist id="bp-' . $feld . '-liste"></datalist>'
        . '<input type="hidden" name="' . $feld . '_token" value="' . $h($tok) . '">';
    if (count($weitere[$feld]) > 1) {
        $o .= '<label class="bp-note" for="bp-' . $feld . '-wahl">Anderer Treffer</label><select id="bp-' . $feld . '-wahl" name="' . $feld . '_wahl" data-no-i18n>';
        foreach ($weitere[$feld] as $w) $o .= '<option value="' . $h(bahn_token($w)) . '"' . ($cur && $w['id'] === $cur['id'] ? ' selected' : '') . '>' . $h($w['name']) . '</option>';
        $o .= '</select>';
        foreach ($weitere[$feld] as $w) $o .= '<input type="hidden" name="' . $feld . '_liste[]" value="' . $h(bahn_token($w)) . '">';
    }
    return $o . '</div>';
};
$halteText = function (array $l, ?string $bezug) use ($zeit, $status, $gleis, $h, $uhr): string {
    $o = '<li><span data-no-i18n>' . $h($l['halt']['name']) . '</span> <span class="bp-note">';
    $p = ['soll' => $l['an_soll'] ?? $l['ab_soll'], 'ist' => $l['an_ist'] ?? $l['ab_ist']];
    if ($p['soll'] !== null) $o .= $zeit($p, $bezug) . ' ';
    if ($l['ausfall']) $o .= $status($p, true);
    elseif ($p['ist'] !== null && bahn_delay_min($p)) $o .= $status($p);
    return $o . '</span> ' . ($l['gleis_ist'] !== '' ? $gleis($l) : '') . '</li>';
};
/** ein Abschnitt „Fahrt“ der Reise bzw. der neu geladenen Fahrt */
$fahrtHtml = function (array $l, ?string $bezug, bool $knopf) use ($h, $zeit, $status, $gleis, $halteText, $min, $csrf, $versteckt): string {
    $o = '<div class="bp-fahrt"><p class="bp-linie"><b data-no-i18n>' . $h($l['linie']) . '</b> <span class="bp-note">' . $h($l['verkehrsmittel'])
        . ($l['zugnummer'] !== '' && !str_contains($l['linie'], $l['zugnummer']) ? ' <span data-no-i18n>' . $h($l['zugnummer']) . '</span>' : '') . '</span>'
        . ($l['richtung'] !== '' ? ' <span>Richtung <span data-no-i18n>' . $h($l['richtung']) . '</span></span>' : '')
        . ($l['ausfall'] ? ' ' . $status($l['ab'], true) : '') . '</p>';
    foreach (['ab' => 'Ab', 'an' => 'An'] as $k => $wort) {
        $p = $l[$k];
        $o .= '<p class="bp-punkt"><span class="bp-wort">' . $wort . '</span> ' . $zeit($p, $bezug) . ' <span data-no-i18n>' . $h($p['halt']['name']) . '</span> ' . $gleis($p) . ' ' . $status($p, $l['ausfall'] || $p['ausfall']) . '</p>';
    }
    $info = ['Fahrzeit ' . $min($l['dauer_min'])];
    if ($l['betreiber'] !== '') $info[] = '<span data-no-i18n>' . $h($l['betreiber']) . '</span>';
    if ($l['fahrrad'] !== null) $info[] = $l['fahrrad'] ? 'Fahrrad erlaubt' : 'keine Fahrradmitnahme angegeben';
    if ($l['rollstuhl'] !== 'unbekannt') $info[] = 'Rollstuhl: ' . $l['rollstuhl'];
    $o .= '<p class="bp-note">' . implode(' · ', $info) . '</p>';
    if ($l['zwischenhalte']) {
        $o .= '<details class="bp-halte"><summary>Zwischenhalte (' . count($l['zwischenhalte']) . ')</summary><ol>';
        foreach ($l['zwischenhalte'] as $s) $o .= $halteText($s, $bezug);
        $o .= '</ol></details>';
    }
    foreach ($l['hinweise'] as $a) $o .= '<p class="bp-hinweis">' . gn_ui('info') . ' <span data-no-i18n translate="no"><b>' . $h($a['titel']) . '</b> ' . $h($a['text']) . '</span>'
        . ($a['url'] !== '' ? ' <a href="' . $h($a['url']) . '" rel="noopener noreferrer nofollow" target="_blank">Mehr dazu</a>' : '') . '</p>';
    $o .= '<div class="bp-aktionen">';
    if ($l['anbieter_url'] !== '') $o .= '<a class="btn" href="' . $h($l['anbieter_url']) . '" rel="noopener noreferrer nofollow" target="_blank">' . gn_ui('link') . ' <span>Zum Anbieter</span></a>';
    if ($knopf && $l['fahrt_id'] !== '') $o .= '<form method="post" action="bahn.php">' . $csrf . $versteckt(['act' => 'fahrt', 'fahrt_id' => $l['fahrt_id']])
        . '<button class="btn" type="submit">' . gn_ui('neu-laden') . ' <span>Fahrt neu laden</span></button></form>';
    return $o . '</div></div>';
};

$optionen = bahn_optionen($_POST);
$datum = $in('datum', $now->format('Y-m-d')); $zt = $in('uhr', $now->format('H:i'));
$ready = bahn_enabled();
$quelle = bahn_quelle();
$css = (int)@filemtime(__DIR__ . '/assets/css/bahn.css');
$js = (int)@filemtime(__DIR__ . '/assets/js/bahn.js');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostPlaner – Bahn</title>
<meta name="description" content="Bahn und ÖPNV auf GhostNode: Verbindungen und Abfahrten suchen.">
<?php echo emoji_favicon('roadmap'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/bahn.css?v=<?php echo $css; ?>">
<script src="assets/js/bahn.js?v=<?php echo $js; ?>" defer></script>
</head><body class="bp">
<main class="bp-wrap" id="main">
<div class="bp-head">
    <h1>GhostPlaner – Bahn</h1>
    <p class="bp-note">Verbindungen und Abfahrten für Bahn und Nahverkehr. Preise gibt es hier nicht – die nennt das Verkehrsunternehmen.</p>
</div>
<?php if (!$ready): ?>
    <div class="bp-grid"><div class="bp-card sz-xl bp-warnbox" role="status">Die Fahrplansuche ist gerade ausgeschaltet.</div></div>
<?php else: ?>
    <div class="bp-grid">
        <form class="bp-card sz-l" method="post" action="bahn.php" id="bp-suche">
            <h2>Verbindung suchen</h2>
            <?php echo $csrf; ?><input type="hidden" name="act" value="suche">
            <div class="bp-row">
                <?php echo $haltFeld('von', 'Start'); ?>
                <button type="button" class="btn bp-tausch" data-tausch hidden><?php echo gn_ui('sortieren'); ?> <span>Tauschen</span></button>
                <?php echo $haltFeld('nach', 'Ziel'); ?>
            </div>
            <div class="bp-row">
                <div class="bp-f"><label for="bp-datum">Datum</label><input type="date" id="bp-datum" name="datum" value="<?php echo $h($datum); ?>"></div>
                <div class="bp-f"><label for="bp-uhr">Uhrzeit</label><input type="time" id="bp-uhr" name="uhr" value="<?php echo $h($zt); ?>"></div>
                <div class="bp-f"><label for="bp-richtung">Zeit gilt für</label><select id="bp-richtung" name="richtung">
                    <option value="ab">Abfahrt</option><option value="an"<?php echo $optionen['ankunft'] ? ' selected' : ''; ?>>Ankunft</option></select></div>
            </div>
            <details class="bp-mehr"<?php echo $optionen['umstiege'] !== null || $optionen['verkehr'] !== 'alle' || $optionen['umsteigezeit'] || $optionen['fahrrad'] || $optionen['barrierearm'] ? ' open' : ''; ?>>
                <summary>Weitere Einstellungen</summary>
                <div class="bp-row">
                    <div class="bp-f"><label for="bp-verkehr">Verkehrsmittel</label><select id="bp-verkehr" name="verkehr">
                        <?php foreach (['alle' => 'Alle', 'nah' => 'Nur Nahverkehr', 'fern' => 'Nur Fernverkehr'] as $v => $l): ?><option value="<?php echo $v; ?>"<?php echo $optionen['verkehr'] === $v ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?>
                    </select></div>
                    <div class="bp-f"><label for="bp-umstiege">Umstiege höchstens</label><select id="bp-umstiege" name="umstiege">
                        <option value="">Beliebig</option>
                        <?php for ($i = 0; $i <= 5; $i++): ?><option value="<?php echo $i; ?>"<?php echo $optionen['umstiege'] === $i ? ' selected' : ''; ?>><?php echo $i === 0 ? 'Nur direkt' : $i; ?></option><?php endfor; ?>
                    </select></div>
                    <div class="bp-f"><label for="bp-umsteigezeit">Umsteigezeit mindestens</label><select id="bp-umsteigezeit" name="umsteigezeit">
                        <option value="">Ohne Vorgabe</option>
                        <?php foreach ([5, 10, 15, 20, 30] as $v): ?><option value="<?php echo $v; ?>"<?php echo $optionen['umsteigezeit'] === $v ? ' selected' : ''; ?>><?php echo $v; ?> Min.</option><?php endforeach; ?>
                    </select></div>
                </div>
                <label class="bp-check"><input type="checkbox" name="fahrrad" value="1"<?php echo $optionen['fahrrad'] ? ' checked' : ''; ?>> <span>Fahrrad mitnehmen</span></label>
                <label class="bp-check"><input type="checkbox" name="barrierearm" value="1"<?php echo $optionen['barrierearm'] ? ' checked' : ''; ?>> <span>Barrierearme Fußwege beim Umsteigen</span></label>
                <p class="bp-note">Diese Angaben hängen davon ab, was die Verkehrsunternehmen melden. Ohne Angaben gibt es keine Gewähr.</p>
            </details>
            <div class="bp-aktionen"><button type="submit" class="btn btn-gold"><?php echo gn_ui('suchen'); ?> <span>Verbindungen suchen</span></button></div>
        </form>

        <form class="bp-card sz-s" method="post" action="bahn.php" id="bp-tafel">
            <h2>Abfahrtstafel</h2>
            <?php echo $csrf; ?><input type="hidden" name="act" value="tafel">
            <?php echo $haltFeld('halt', 'Haltestelle'); ?>
            <div class="bp-f"><label for="bp-t-datum">Datum</label><input type="date" id="bp-t-datum" name="t_datum" value="<?php echo $h($in('t_datum', $now->format('Y-m-d'))); ?>"></div>
            <div class="bp-f"><label for="bp-t-uhr">Uhrzeit</label><input type="time" id="bp-t-uhr" name="t_uhr" value="<?php echo $h($in('t_uhr', $now->format('H:i'))); ?>"></div>
            <div class="bp-f"><label for="bp-t-art">Zeigen</label><select id="bp-t-art" name="t_art"><option value="ab">Abfahrten</option><option value="an"<?php echo $in('t_art') === 'an' ? ' selected' : ''; ?>>Ankünfte</option></select></div>
            <?php if ($tafelFehler !== ''): ?><p class="bp-error" role="alert"><?php echo gn_ui('fehler'); ?> <?php echo $h($tafelFehler); ?></p><?php endif; ?>
            <div class="bp-aktionen"><button type="submit" class="btn"><?php echo gn_ui('uhr'); ?> <span>Tafel zeigen</span></button></div>
        </form>

        <?php if ($error !== ''): ?><div class="bp-card sz-xl bp-error" role="alert" id="bp-ergebnis"><p><?php echo gn_ui('fehler'); ?> <?php echo $h($error); ?></p></div><?php endif; ?>

        <?php if ($fahrt): ?>
        <section class="bp-card sz-xl" id="bp-ergebnis" aria-label="Fahrt">
            <h2>Fahrt am <span data-no-i18n><?php echo $h($tag($fahrt['ab']['soll'])); ?></span></h2>
            <p class="bp-note"><?php echo $fahrt['echtzeit'] ? 'Mit Echtzeitdaten.' : 'Für diese Fahrt gibt es keine Echtzeitdaten – nur Fahrplan.'; ?> Stand <span data-no-i18n><?php echo $h($now->format('H:i')); ?></span> Uhr.</p>
            <?php echo $fahrtHtml($fahrt, $fahrt['ab']['soll'], true); ?>
        </section>
        <?php endif; ?>

        <?php if ($tafel): ?>
        <section class="bp-card sz-xl" id="bp-ergebnis" aria-label="Abfahrtstafel">
            <?php $bezug = bahn_iso($tafelZeit, $tafel['halt']['zone']); // angefragter Tag ?>
            <h2><?php echo $tafel['ankunft'] ? 'Ankünfte' : 'Abfahrten'; ?>: <span data-no-i18n><?php echo $h($tafel['halt']['name']); ?> · <?php echo $h($tag($bezug)); ?></span></h2>
            <?php if (!$tafel['zeilen']): ?><p>Zu dieser Zeit ist nichts eingetragen.</p><?php else: ?>
            <ul class="bp-tafel">
                <?php foreach ($tafel['zeilen'] as $z): ?>
                <li>
                    <span class="bp-t-zeit"><?php echo $zeit($z['punkt'], $bezug); ?></span>
                    <span class="bp-t-linie"><b data-no-i18n><?php echo $h($z['linie']); ?></b> <span class="bp-note"><?php echo $h($z['verkehrsmittel']); ?></span></span>
                    <span class="bp-t-ziel"><?php echo $tafel['ankunft'] ? 'von' : 'nach'; ?> <span data-no-i18n><?php echo $h($z['ziel']); ?></span></span>
                    <span class="bp-t-gleis"><?php echo $gleis($z['punkt']); ?></span>
                    <span class="bp-t-st"><?php echo $status($z['punkt'], $z['ausfall']); ?></span>
                    <span class="bp-t-knopf"><?php if ($z['fahrt_id'] !== ''): ?><form method="post" action="bahn.php"><?php echo $csrf . $versteckt(['act' => 'fahrt', 'fahrt_id' => $z['fahrt_id']]); ?><button class="btn" type="submit" title="Fahrt ansehen" aria-label="Fahrt ansehen: <?php echo $h($z['linie']); ?>"><?php echo gn_ui('weiter'); ?></button></form><?php endif; ?></span>
                    <?php foreach ($z['hinweise'] as $a): ?><span class="bp-hinweis"><?php echo gn_ui('info'); ?> <span data-no-i18n translate="no"><?php echo $h($a['titel'] ?: $a['text']); ?></span></span><?php endforeach; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($suche): ?>
        <section class="bp-card sz-xl" id="bp-ergebnis" aria-label="Ergebnisse">
            <h2><span data-no-i18n><?php echo $h($halte['von']['name']); ?></span> <?php echo gn_ui('weiter'); ?> <span data-no-i18n><?php echo $h($halte['nach']['name']); ?></span></h2>
            <?php
            $felder = ['act' => 'suche', 'von' => $halte['von']['name'], 'von_token' => bahn_token($halte['von']), 'nach' => $halte['nach']['name'], 'nach_token' => bahn_token($halte['nach']),
                'datum' => $datum, 'uhr' => $zt, 'richtung' => $optionen['ankunft'] ? 'an' : 'ab', 'verkehr' => $optionen['verkehr'], 'umstiege' => (string)($optionen['umstiege'] ?? ''),
                'umsteigezeit' => (string)($optionen['umsteigezeit'] ?: ''), 'fahrrad' => $optionen['fahrrad'] ? '1' : '', 'barrierearm' => $optionen['barrierearm'] ? '1' : ''];
            $blaettern = function (string $zeiger, string $wort, string $icon) use ($csrf, $versteckt, $felder) {
                if ($zeiger !== '') echo '<form method="post" action="bahn.php">' . $csrf . $versteckt($felder + ['zeiger' => $zeiger]) . '<button class="btn" type="submit">' . gn_ui($icon) . ' <span>' . $wort . '</span></button></form>';
            };
            ?>
            <div class="bp-aktionen"><?php $blaettern($suche['frueher'], 'Frühere', 'zurueck'); $blaettern($suche['spaeter'], 'Spätere', 'weiter'); ?></div>
            <?php if (!$suche['reisen']): ?><p>Keine Verbindung gefunden. Probier eine andere Zeit, mehr Umstiege oder alle Verkehrsmittel.</p><?php endif; ?>
            <?php if (!$suche['reisen'] && ($optionen['fahrrad'] || $optionen['barrierearm'])): ?><p class="bp-note">Viele Verkehrsunternehmen melden nichts zu Fahrrad und Barrierefreiheit. Such auch einmal ohne diese Häkchen.</p><?php endif; ?>
            <?php foreach ($suche['reisen'] as $i => $r):
                $rides = array_values(array_filter($r['abschnitte'], fn($l) => $l['art'] === 'fahrt'));
                $knapp = array_values(array_filter($rides, fn($l) => ($l['umstieg']['status'] ?? 'ok') !== 'ok'));
                $paket = bahn_pack($r);
                $bezug = $r['abfahrt']['soll'];
            ?>
            <details class="bp-reise"<?php echo $i === 0 ? ' open' : ''; ?>>
                <summary>
                    <span class="bp-r-zeit"><?php echo $zeit($r['abfahrt']); ?> <?php echo gn_ui('weiter'); ?> <?php echo $zeit($r['ankunft'], $bezug); ?></span>
                    <span class="bp-r-info"><span data-no-i18n><?php echo $h($tag($bezug)); ?></span> · <?php echo $min($r['dauer_min']); ?> · <?php echo $r['umstiege'] === 0 ? 'direkt' : $r['umstiege'] . ' Umstieg' . ($r['umstiege'] > 1 ? 'e' : ''); ?> · <b data-no-i18n><?php echo $h(implode(', ', array_map(fn($l) => $l['linie'], $rides))); ?></b></span>
                    <span class="bp-r-st">
                        <?php if ($r['ausfall']): echo $status($r['abfahrt'], true); elseif ($r['echtzeit'] === 'keine'): echo '<span class="bp-st bp-plan">' . gn_ui('uhr') . ' nur Fahrplan</span>';
                        else: echo $status($r['ankunft']); if ($r['echtzeit'] === 'teilweise') echo ' <span class="bp-st bp-plan">' . gn_ui('info') . ' teilweise nur Fahrplan</span>'; endif; ?>
                        <?php if ($knapp): ?><span class="bp-st bp-warn"><?php echo gn_ui('warnung'); ?> <?php echo array_filter($knapp, fn($l) => $l['umstieg']['status'] === 'verpasst') ? 'Anschluss gefährdet' : 'knapper Umstieg'; ?></span><?php endif; ?>
                    </span>
                </summary>
                <ol class="bp-abschnitte">
                    <?php foreach ($r['abschnitte'] as $l): ?>
                    <?php if (isset($l['umstieg'])): $u = $l['umstieg']; ?>
                        <li class="bp-umstieg"><?php echo gn_ui($u['status'] === 'ok' ? 'sanduhr' : 'warnung'); ?> Umstieg in <span data-no-i18n><?php echo $h($u['halt']); ?></span>: <?php echo (int)($u['zeit_ist_min'] ?? $u['zeit_soll_min']); ?> Min.<?php
                            if ($u['zeit_ist_min'] !== null && $u['zeit_ist_min'] !== $u['zeit_soll_min']) echo ' (geplant ' . (int)$u['zeit_soll_min'] . ' Min.)';
                            echo $u['status'] === 'knapp' ? ' – knapp' : ($u['status'] === 'verpasst' ? ' – Anschluss wird voraussichtlich nicht erreicht' : ''); ?></li>
                    <?php endif; ?>
                    <?php if ($l['art'] === 'fussweg'): ?>
                        <li class="bp-fuss"><?php echo gn_ui('person'); ?> Fußweg <?php echo $min($l['dauer_min']); ?><?php echo $l['meter'] ? ', ' . (int)$l['meter'] . ' m' : ''; ?> nach <span data-no-i18n><?php echo $h($l['an']['halt']['name']); ?></span></li>
                    <?php else: ?>
                        <li><?php echo $fahrtHtml($l, $bezug, true); ?></li>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </ol>
                <form class="bp-aktionen" method="post" action="bahn.php">
                    <?php echo $csrf . $versteckt(['reise' => $paket, 'sig' => bahn_sign($paket)]); ?>
                    <button class="btn" type="submit" name="act" value="ics"><?php echo gn_ui('kalender'); ?> <span>In den Kalender (ICS)</span></button>
                    <button class="btn" type="submit" name="act" value="json"><?php echo gn_ui('herunterladen'); ?> <span>Reise als Datei</span></button>
                </form>
                <form method="POST" action="planer.php" class="bp-plan">
                    <?php echo $csrf . $versteckt(['action' => 'segment_add', 'reise' => $paket, 'sig' => bahn_sign($paket)]); ?>
                    <label><span>In welchen Plan?</span> <select name="target"><option value="">Neuer Reiseplan</option><?php foreach ($planListe as $pl) echo '<option value="' . $h($pl['id']) . '" data-no-i18n>' . $h($pl['name']) . '</option>'; ?></select></label>
                    <button class="btn" type="submit"><?php echo gn_ui('plus'); ?> <span>In einen Plan übernehmen</span></button>
                </form>
            </details>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
    </div>
<?php endif; ?>
    <div class="bp-grid">
        <div class="bp-card sz-xl">
            <h2>Quelle</h2>
            <p>Fahrplandaten: <?php if ($quelle['nennung_url'] !== ''): ?><a href="<?php echo $h($quelle['nennung_url']); ?>" rel="noopener noreferrer" target="_blank"><?php echo $h($quelle['nennung']); ?></a><?php else: ?><span data-no-i18n><?php echo $h($quelle['nennung']); ?></span><?php endif; ?> · Karten- und Wegedaten <a href="<?php echo $h(BAHN_OSM_URL); ?>" rel="noopener noreferrer" target="_blank">© OpenStreetMap-Mitwirkende</a>. Alle Angaben ohne Gewähr.</p>
            <p class="bp-note"><?php echo $quelle['id'] === 'eigen' ? 'Unser Server fragt unseren eigenen Fahrplanserver nach Start, Ziel und Zeit' : 'An Transitous fragt unser Server nach Start, Ziel und Zeit'; ?> – ohne dein Konto und ohne deine IP-Adresse. <a href="datenschutz.php#bahn">Datenschutz</a></p>
        </div>
    </div>
</main>
</body></html>
