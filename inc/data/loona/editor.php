<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite: Texte im Browser ändern. Wird nur von loona_run() geladen (Hauptadresse, echtes Besitzerinnen-Konto, POST nach
 * guard_post). Unter der eigenen Domain gibt es nichts davon. Funktioniert ohne JavaScript.
 */

/** Felder einer Unterseite in Seitenreihenfolge: Schlüssel => [Art, Vorgabe]. Dafür wird die Seite einmal unsichtbar ausgegeben. */
function loona_felder(string $seite): array {
    loona_texte_sammeln(true);
    ob_start();
    if ($seite !== 'start') loona_titel($seite);
    loona_inhalt($seite, false);
    ob_end_clean();
    return loona_texte_sammeln(false);
}

/** Aktuelle Texte der Felder (ungesäubert für das Formular: gespeichert, sonst Vorgabe) */
function loona_editor_werte(array $felder): array {
    $g = loona_texte_gespeichert();
    $aus = [];
    foreach ($felder as $k => [$art, $vorgabe]) $aus[$k] = $g[$k] ?? $vorgabe;
    return $aus;
}

/**
 * Eingaben prüfen. Rückgabe [Texte, Fehlermeldung]: Texte = Schlüssel => gesäuberter Text (nur Felder dieser Seite, fehlende Felder
 * behalten ihren Stand). Bei einem Fehler wird nichts gespeichert, die Eingaben bleiben im Formular.
 */
function loona_editor_pruefen(array $felder, mixed $t): array {
    $werte = loona_editor_werte($felder);
    if (!is_array($t)) return [$werte, 'Es kamen keine Texte an. Bitte die Seite neu laden.'];
    $fehler = '';
    foreach ($t as $k => $v) {
        if (!isset($felder[$k])) { $fehler = 'Ein Feld gehört nicht zu dieser Seite. Gespeichert wurde nichts.'; continue; }
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) { $fehler = 'Ein Text ist nicht lesbar (Kodierung). Gespeichert wurde nichts.'; continue; }
        $werte[$k] = loona_text_sauber($v, $felder[$k][0] !== 'text');
        if (mb_strlen($werte[$k]) > LOONA_TEXT_FELD)
            $fehler = '„' . (LOONA_TEXT_NAMEN[$k] ?? $k) . '“ ist zu lang (höchstens 4.000 Zeichen). Gespeichert wurde nichts.';
    }
    return [$werte, $fehler];
}

function loona_texte_summe(array $texte): int { return array_sum(array_map(static fn($v) => mb_strlen($v), $texte)); }

/** Die Abweichungen einer Seite */
function loona_texte_der_seite(array $alle, string $seite): array {
    return array_filter($alle, static fn($k) => str_starts_with((string)$k, "$seite."), ARRAY_FILTER_USE_KEY);
}

/** Prüfsumme des gespeicherten Stands einer Seite: so fällt auf, wenn inzwischen woanders gespeichert wurde */
function loona_texte_stand(string $seite, ?array $alle = null): string {
    $t = loona_texte_der_seite($alle ?? loona_texte_gespeichert(), $seite);
    ksort($t);
    return substr(hash('sha256', (string)json_encode($t)), 0, 20);
}

function loona_texte_alt(): array {
    $alt = json_decode(setting('loona_texte_alt', ''), true);
    return is_array($alt) ? $alt : [];
}

/**
 * Neuen Stand einer Seite schreiben, den bisherigen als „vorige Fassung“ merken.
 * $stand = Prüfsumme beim Öffnen des Formulars (null = „trotzdem“); passt sie nicht, wird nichts geschrieben.
 */
function loona_texte_schreiben(string $seite, array $neuSeite, ?string $stand): string {
    $alle = loona_texte_gespeichert();
    $vorher = loona_texte_der_seite($alle, $seite);
    ksort($vorher); ksort($neuSeite);
    if ($vorher === $neuSeite) return 'texte_gleich';
    if ($stand !== null && !hash_equals(loona_texte_stand($seite, $alle), $stand)) return 'texte_konflikt';
    $neu = array_merge(array_diff_key($alle, $vorher), $neuSeite);
    if (loona_texte_summe($neu) > LOONA_TEXT_GESAMT) return 'texte_voll';
    $alt = loona_texte_alt();
    $alt[$seite] = $vorher;
    set_setting('loona_texte_alt', (string)json_encode($alt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    set_setting('loona_texte', (string)json_encode((object)$neu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    audit('Persönliche Seite', 'Texte geändert');
    return 'texte';
}

function loona_texte_speichern(string $seite, array $felder, array $werte, ?string $stand): string {
    $neu = [];
    foreach ($felder as $k => [$art, $vorgabe]) {
        $v = loona_text_sauber($werte[$k], $art !== 'text');
        if ($k === "$seite.titel" && $v === '') continue;   // Überschrift der Seite: leer = wieder die Vorgabe
        if ($v !== loona_text_sauber($vorgabe, $art !== 'text')) $neu[$k] = $v;
    }
    return loona_texte_schreiben($seite, $neu, $stand);
}

function loona_texte_zuruecknehmen(string $seite, ?string $stand): string {
    $alt = loona_texte_alt();
    if (!isset($alt[$seite]) || !is_array($alt[$seite])) return 'texte_nichts';
    $vorige = array_filter(loona_texte_der_seite($alt[$seite], $seite), 'is_string');
    $m = loona_texte_schreiben($seite, $vorige, $stand);   // der jetzige Stand wird zur vorigen Fassung: nochmal drücken holt ihn wieder
    return $m === 'texte' ? 'texte_zurueck' : $m;
}

function loona_editor_post(string $seite, string $aktion, array $in): void {
    header('Cache-Control: private, no-store'); header('X-Robots-Tag: noindex, nofollow');
    $stand = loona_feld($in, 'stand', 40);
    if ($aktion === 'texte_zurueck') {
        $m = loona_texte_zuruecknehmen($seite, ($in['trotzdem'] ?? '') === '1' ? null : $stand);
        if ($m === 'texte_konflikt') { loona_editor($seite, null, '', false, null, 'zurueck'); return; }
        loona_weiter($seite, $m);
    }
    $felder = loona_felder($seite);
    [$werte, $fehler] = loona_editor_pruefen($felder, $in['t'] ?? null);
    $knopf = loona_feld($in, 'knopf', 20);
    $anders = !hash_equals(loona_texte_stand($seite), $stand);
    $konflikt = $anders ? 'speichern' : '';
    if (isset($in['vorgabe'])) {
        $k = loona_feld($in, 'vorgabe', 60);
        if (isset($felder[$k])) $werte[$k] = $felder[$k][1];
        loona_editor($seite, $werte, 'Vorgabe eingesetzt. Noch nicht gespeichert.', true, $stand, $konflikt);
        return;
    }
    if ($fehler !== '') { loona_editor($seite, $werte, $fehler, true, $stand, $konflikt); return; }
    if ($knopf === 'vorschau') { loona_editor_vorschau($seite, $werte, $stand); return; }
    if ($knopf === 'speichern' || $knopf === 'trotzdem') {
        $m = loona_texte_speichern($seite, $felder, $werte, $knopf === 'trotzdem' ? null : $stand);
        if ($m === 'texte_konflikt') { loona_editor($seite, $werte, '', true, $stand, 'speichern'); return; }
        if ($m === 'texte_voll') { loona_editor($seite, $werte, LOONA_MELDUNGEN[$m], true, $stand, $konflikt); return; }
        loona_weiter($seite, $m);
    }
    loona_editor($seite, $werte, '', true, $stand, $konflikt);   // „Zurück zum Bearbeiten“
}

/** Seite mit den ungespeicherten Texten; die Eingaben reisen als versteckte Felder mit */
function loona_editor_vorschau(string $seite, array $werte, string $stand): void {
    $felder = '';
    foreach ($werte as $k => $v) $felder .= '<input type="hidden" name="t[' . e($k) . ']" value="' . e($v) . '">';
    $leiste = '<aside class="lo-vorschau" aria-label="Vorschau"><p role="status"><strong>Vorschau.</strong> Noch nichts gespeichert.</p>'
        . '<form method="post" action="' . e(loona_href($seite)) . '" data-ungespeichert>' . csrf_field() . '<input type="hidden" name="aktion" value="texte">'
        . '<input type="hidden" name="stand" value="' . e($stand) . '">' . $felder
        . '<button type="submit" name="knopf" value="zurueck" class="lo-btn">Zurück zum Bearbeiten</button>'
        . '<button type="submit" name="knopf" value="speichern" class="lo-btn lo-btn-voll">Speichern</button></form></aside>';
    loona_texte_vorschau($werte);
    loona_rahmen($seite, true, 'vorschau', $leiste);
}

/**
 * Das Formular. $werte = Stand im Formular (null = gespeichert), $offen = enthält Ungespeichertes, $stand = Prüfsumme beim ersten
 * Öffnen (bleibt über Vorschau und Zurück erhalten), $konflikt = '' | 'speichern' | 'zurueck' (inzwischen woanders geändert)
 */
function loona_editor(string $seite, ?array $werte = null, string $meldung = '', bool $offen = false, ?string $stand = null, string $konflikt = ''): void {
    $felder = loona_felder($seite);
    $werte ??= loona_editor_werte($felder);
    $stand ??= loona_texte_stand($seite);
    $neuLaden = 'loona.php?seite=' . e($seite) . '&amp;bearbeiten=1';
    $ziel = e(loona_href($seite));

    // Kurze Felder stehen zu zweit nebeneinander, alles andere über die ganze Breite (ohne Lücken, in Seitenreihenfolge)
    $schluessel = array_keys($felder);
    $breite = [];
    for ($i = 0; $i < count($schluessel); $i++) {
        $a = $schluessel[$i]; $b = $schluessel[$i + 1] ?? null;
        if ($felder[$a][0] === 'text' && $b !== null && $felder[$b][0] === 'text') { $breite[$a] = $breite[$b] = 'sz-m'; $i++; }
        else $breite[$a] = 'sz-xl';
    }

    ob_start(); ?>
<div class="lo-kopf"><?php echo loona_kralle(); ?><h1>Texte: <?php echo e(LOONA_SEITEN[$seite][0]); ?></h1></div>
<div class="lo-hilfe">
    <p><strong>**fett**</strong> macht fett, Emojis tippst du einfach mit. Ein leeres Feld blendet den Text aus.</p>
    <p>Link auf eine eigene Seite: [Linktext](seitenname), zum Beispiel [meine Grenzen](grenzen). Seitennamen: <?php echo e(implode(', ', array_keys(LOONA_SEITEN))); ?>.</p>
    <p>Externe Links gehören zu <?php echo loona_a('kontakt', 'Kontakt'); ?>. Hier werden sie nur als Text gezeigt.</p>
</div>
<?php if ($meldung !== ''): ?><p class="lo-zettel lo-neon lo-hinweis" role="alert"><?php echo e($meldung); ?></p><?php endif; ?>
<?php if ($konflikt === 'zurueck'): ?>
<form method="post" action="<?php echo $ziel; ?>" class="lo-zettel lo-konflikt" role="alert">
    <p>Diese Seite wurde inzwischen woanders geändert. Zurückgenommen wurde nichts.</p>
    <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="texte_zurueck"><input type="hidden" name="trotzdem" value="1">
    <p class="lo-knoepfe"><button type="submit" class="lo-btn lo-btn-weg">Trotzdem zurücknehmen</button><a class="lo-btn" href="<?php echo $neuLaden; ?>">Neu laden</a></p>
</form>
<?php endif; ?>
<form method="post" action="<?php echo $ziel; ?>" class="lo-editor" data-seite="<?php echo e($seite); ?>"<?php echo $offen ? ' data-ungespeichert' : ''; ?> data-max="<?php echo LOONA_TEXT_FELD; ?>">
    <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="texte"><input type="hidden" name="stand" value="<?php echo e($stand); ?>">
<?php if ($konflikt === 'speichern'): ?>
    <div class="lo-zettel lo-konflikt" role="alert">
        <p>Diese Seite wurde inzwischen woanders geändert. Gespeichert wurde nichts, deine Eingaben stehen noch hier.</p>
        <p class="lo-knoepfe"><button type="submit" name="knopf" value="trotzdem" class="lo-btn lo-btn-weg">Trotzdem speichern</button><a class="lo-btn" href="<?php echo $neuLaden; ?>">Neu laden</a></p>
    </div>
<?php endif; ?>
    <div class="lo-raster">
<?php $nr = 0; foreach ($felder as $k => [$art, $vorgabe]): $nr++;
    $mehr = $art !== 'text';
    $wert = (string)$werte[$k];
    $geaendert = loona_text_sauber($wert, $mehr) !== loona_text_sauber($vorgabe, $mehr);
    $zeilen = $art === 'text' ? 1 : 0;
    foreach (explode("\n", $wert) as $z) if ($mehr) $zeilen += max(1, (int)ceil(mb_strlen($z) / 70));
    $zeilen = max($mehr ? 3 : 2, min(30, $zeilen));
?>
        <div class="lo-feld lo-zettel <?php echo $breite[$k]; ?><?php echo $geaendert ? ' lo-geaendert' : ''; ?>">
            <p class="lo-feldkopf"><label for="lo-t<?php echo $nr; ?>"><?php echo e(LOONA_TEXT_NAMEN[$k] ?? $k); ?></label><span class="lo-marke-neu"<?php echo $geaendert ? '' : ' hidden'; ?>>geändert</span></p>
            <textarea id="lo-t<?php echo $nr; ?>" name="t[<?php echo e($k); ?>]" rows="<?php echo $zeilen; ?>" aria-describedby="lo-h<?php echo $nr; ?>" data-vorgabe="<?php echo e($vorgabe); ?>"<?php echo $mehr ? '' : ' data-einzeilig'; ?>>
<?php echo e($wert); ?></textarea>
            <p class="lo-feldhilfe"><span id="lo-h<?php echo $nr; ?>"><?php echo e(LOONA_TEXT_ARTEN[$art]), loona_ohne_links($k) ? ' Hier ohne Links.' : '', str_ends_with($k, '.titel') && substr_count($k, '_') === 0 ? ' Leer = Vorgabe.' : ''; ?></span><span class="lo-zaehler" hidden></span></p>
            <p class="lo-zurueck"<?php echo $geaendert ? '' : ' hidden'; ?>><button type="submit" name="vorgabe" value="<?php echo e($k); ?>" class="lo-btn">Vorgabe wiederherstellen<span class="lo-nur-leser">: <?php echo e(LOONA_TEXT_NAMEN[$k] ?? $k); ?></span></button></p>
        </div>
<?php endforeach; ?>
    </div>
    <div class="lo-leiste">
        <button type="submit" name="knopf" value="speichern" class="lo-btn lo-btn-voll">Speichern</button>
        <button type="submit" name="knopf" value="vorschau" class="lo-btn">Vorschau</button>
        <a class="lo-btn" href="<?php echo $ziel; ?>">Abbrechen</a>
    </div>
</form>
<?php if (isset(loona_texte_alt()[$seite])): ?>
<form method="post" action="<?php echo $ziel; ?>" class="lo-ruecknahme" data-frage="Die letzte gespeicherte Änderung dieser Seite zurücknehmen?">
    <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="texte_zurueck"><input type="hidden" name="stand" value="<?php echo e(loona_texte_stand($seite)); ?>">
    <button type="submit" class="lo-btn lo-btn-weg">Letzte Änderung zurücknehmen</button>
</form>
<?php endif;
    loona_rahmen($seite, true, 'editor', (string)ob_get_clean());
}
