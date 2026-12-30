<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$einleitung = loona_absatz('gaming.einleitung', 'Ich spiele verschiedene Sachen und probiere gern was Neues aus. Am Ende soll es vor allem Spaß machen, und am meisten Spaß macht es, wenn jemand mitspielt.', 'lo-einleitung');
$kacheln = [];
foreach ([
    'zelda'     => ['lo-zettel lo-neon sz-m', 'Zelda', 'Loslaufen, irgendwo hochklettern, etwas völlig anderes finden als das, was man gesucht hat. Genau mein Tempo.'],
    'minecraft' => ['lo-zettel sz-m', 'Minecraft', 'Bauen, erkunden, verlaufen. Mich interessiert dabei auch der [Server dahinter](technik).'],
    'gta'       => ['lo-zettel sz-s', 'GTA', 'Eigentlich wollte ich nur kurz von A nach B.'],
    'hytale'    => ['lo-zettel sz-s', 'Hytale', 'Klötzchen und Fantasy in einem Spiel? Ja, bitte.'],
    'fantasy'   => ['lo-zettel sz-m', 'Fantasy allgemein', 'Magie, Fabelwesen, fremde Welten. Wenn ein Spiel so etwas hat, schaue ich es mir ziemlich sicher an.'],
    'vrchat'    => ['lo-zettel sz-m', 'Und VRChat', 'Halb Spiel, halb Wohnzimmer. Dazu gibt es eine [eigene Seite](vrchat).'],
    'nicht'     => ['lo-zettel lo-folgt sz-m', 'Nicht so meins', 'Sportspiele und Rennspiele. Die einzige Ausnahme ist Forza Horizon, das darf bleiben.'],
    'pause'     => ['lo-zettel sz-s lo-mitte', 'Pause', 'Zocken macht hungrig. Wer Pizza mitbringt, darf den Controller zuerst haben.'],
] as $k => [$klasse, $t, $text]) {
    $t = loona_text("gaming.{$k}_titel", $t);
    $x = loona_absatz("gaming.{$k}_text", $text);
    $kacheln[$k] = $t === '' && $x === '' ? '' : '    <li class="' . $klasse . '">' . loona_h2($t) . $x . "</li>\n";
}
$pause = array_pop($kacheln);
?>
<?php echo $einleitung !== '' ? $einleitung . "\n" : ''; ?>
<ul class="lo-raster lo-kacheln">
<?php echo implode('', $kacheln); ?>
    <li class="lo-stickerplatz sz-s"><?php echo loona_bild('pizza'); ?></li>
<?php echo $pause; ?>
</ul>
