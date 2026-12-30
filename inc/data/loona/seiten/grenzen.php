<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$einleitung = loona_absatz('grenzen.einleitung', 'Ich bin grundsätzlich eine entspannte Person. Diese Sachen sind mir trotzdem wichtig, und ich bitte dich, sie zu respektieren. Wenn etwas aus Versehen passiert, ist das kein Drama: kurz entschuldigen, Abstand nehmen, weiter geht’s.', 'lo-einleitung');
$karten = '';
foreach ([
    'nase'     => ['sz-l lo-haupt', 'Nase', 'Bitte meine Nase in VRChat nicht boopen, drücken oder anderweitig berühren.', 'Meine Nase ist sehr empfindlich. Das kann Niesen auslösen und im schlimmsten Fall Nasenbluten verursachen. Ja, wirklich. Der Boop sieht süß aus, bleibt aber bitte in der Luft.'],
    'fuesse'   => ['sz-s', 'Füße', 'Bitte meine Füße nicht kitzeln oder absichtlich damit herumspielen.', 'Auch nicht „nur kurz“.'],
    'name'     => ['sz-xl lo-haupt', 'Name und Anrede', 'Nenn mich bitte Sylvie und sprich mich weiblich an.', 'Ich bin eine Frau. Wenn jemand das nicht macht, kränkt mich das sehr schnell, auch wenn ich es vielleicht nicht sofort sage.'],
    'avatar'   => ['sz-m', 'Avatar', 'Bitte nicht absichtlich durch meinen Avatar laufen.', 'Für dich ist da nur ein Modell. Für mich fühlt es sich an, als läuft jemand durch mich durch.'],
    'abstand'  => ['sz-m', 'Abstand', 'Bitte nicht extrem dicht vor oder an meinem Avatar stehen.', 'Ich kann mich in VRChat schnell eingeengt bzw. klaustrophobisch fühlen.'],
    'umarmung' => ['sz-m', 'Umarmungen', 'Grundsätzlich okay, wenn ich damit einverstanden bin.', 'Lass beim Umarmen bitte etwas Abstand, damit ich weiterhin mein Sichtfeld habe.'],
    'phantom'  => ['sz-m', 'Phantom Sense', 'Bitte geh nicht einfach davon aus, dass etwas „nur VR“ ist.', 'Ich habe Phantom Sense und teilweise Phantom Pain. Berührungen in VR können sich deshalb für mich teilweise real anfühlen.'],
    'leben'    => ['sz-xl lo-haupt', 'Im echten Leben', 'Auch außerhalb von VR gilt: Bitte frag vorher, bevor du mich anfasst oder umarmst.', 'Ein „Nein“ muss respektiert werden. Ein „Vielleicht“ oder gar keine Antwort ist übrigens auch kein Ja.'],
] as $k => [$klasse, $t, $regel, $text]) {
    $t = loona_text("grenzen.{$k}_titel", $t);
    $regel = loona_text("grenzen.{$k}_regel", $regel);
    $text = loona_absatz("grenzen.{$k}_text", $text);
    if ($t . $regel . $text !== '') $karten .= '    <li class="' . $klasse . '">' . loona_h2($t) . ($regel !== '' ? '<p class="lo-regel">' . $regel . '</p>' : '') . $text . "</li>\n";
}
$ende = loona_absatz('grenzen.ende', "Alles gelesen? Danke, wirklich.\n\nWer sich daran hält, hat mit mir einen sehr entspannten Abend. Und wenn du dir bei etwas unsicher bist: einfach fragen.", 'lo-gross');
?>
<?php echo $einleitung !== '' ? $einleitung . "\n" : ''; ?>
<ul class="lo-raster lo-grenzen">
<?php echo $karten; ?>
    <li class="lo-stickerplatz sz-s"><?php echo loona_bild('daumen'); ?></li>
<?php if ($ende !== ''): ?>    <li class="lo-frei sz-l lo-mitte"><?php echo $ende; ?></li>
<?php endif; ?>
</ul>
