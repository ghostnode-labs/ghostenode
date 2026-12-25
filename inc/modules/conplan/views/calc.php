<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Rechner (laufen im Browser) und „Was wäre wenn“ (GET, ohne Speichern) */
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$wp = is_string($_GET['wi_p'] ?? null) ? max(-10, min(10, (int)$_GET['wi_p'])) : 0;
$wn = is_string($_GET['wi_n'] ?? null) ? max(-10, min(30, (int)$_GET['wi_n'])) : 0;
$whatif = con_whatif($con, $r, $wp, $wn);
$pc = count($con['people']);
?>
<div class="cn-grid nx-masonry">
    <div class="panel sz-xl">
        <h2 class="panel-title">Was wäre wenn?</h2>
        <form method="GET" action="conplan.php#calc" class="cn-row">
            <input type="hidden" name="c" value="<?php echo e($con['id']); ?>">
            <label class="field cn-f">Personen im Zimmer mehr oder weniger<input type="number" name="wi_p" min="-10" max="10" value="<?php echo $wp; ?>"></label>
            <label class="field cn-f">Nächte mehr oder weniger<input type="number" name="wi_n" min="-10" max="30" value="<?php echo $wn; ?>"></label>
            <button class="btn btn-sm">Durchspielen</button>
        </form>
        <?php if ($wp || $wn): ?>
            <dl class="cn-dl">
                <dt>Jetzt</dt><dd><?php echo con_money($r['my']); ?></dd>
                <dt class="sum">Danach</dt><dd class="sum" data-whatif><?php echo con_money($whatif['my']); ?></dd>
                <dt>Unterschied</dt><dd class="<?php echo $whatif['my'] > $r['my'] ? 'neg' : ''; ?>"><?php echo ($whatif['my'] >= $r['my'] ? '+' : '−') . ' ' . con_money(abs($whatif['my'] - $r['my'])); ?></dd>
            </dl>
        <?php endif; ?>
        <p class="muted small">Grob geschätzt: Hotel wird je Nacht und Zimmerbelegung umgelegt, Essen je Tag, der Rest bleibt. Es wird nichts gespeichert.</p>
    </div>
    <div class="panel sz-s cn-calc" data-calc="room">
        <h2 class="panel-title">Zimmer teilen</h2>
        <label class="field cn-f">Gesamtpreis (€)<input type="text" name="total" inputmode="decimal"></label>
        <div class="cn-row"><label class="field cn-f">Nächte<input type="number" name="nights" min="1" value="<?php echo max(1, $d['nights']); ?>"></label><label class="field cn-f">Personen<input type="number" name="persons" min="1" value="<?php echo $pc; ?>"></label></div>
        <label class="field cn-f">Kurtaxe pro Person &amp; Nacht (€)<input type="text" name="tax" inputmode="decimal" value="0"></label>
        <div class="cn-result"></div>
        <button type="button" class="btn btn-sm cn-take" data-open="expModal" data-title="Hotel als Ausgabe">Als Ausgabe übernehmen</button>
    </div>
    <div class="panel sz-s cn-calc" data-calc="car">
        <h2 class="panel-title">Anreise mit dem Auto</h2>
        <div class="cn-row"><label class="field cn-f">Strecke (km, einfach)<input type="number" name="km" min="0" value="300"></label><label class="field cn-f">Hin &amp; zurück<select name="trip"><option value="2">ja</option><option value="1">nein</option></select></label></div>
        <div class="cn-row"><label class="field cn-f">Verbrauch (l/100 km)<input type="text" name="cons" inputmode="decimal" value="6,5"></label><label class="field cn-f">Preis pro Liter (€)<input type="text" name="price" inputmode="decimal" value="1,79"></label></div>
        <div class="cn-row"><label class="field cn-f">Maut / Parken (€)<input type="text" name="extra" inputmode="decimal" value="0"></label><label class="field cn-f">Mitfahrende<input type="number" name="persons" min="1" value="<?php echo $pc; ?>"></label></div>
        <label class="cn-chk"><input type="checkbox" name="ev"> Elektroauto (kWh/100 km, Preis pro kWh)</label>
        <div class="cn-result"></div>
        <button type="button" class="btn btn-sm cn-take" data-open="expModal" data-title="Anreise als Ausgabe">Als Ausgabe übernehmen</button>
    </div>
    <div class="panel sz-s cn-calc" data-calc="train">
        <h2 class="panel-title">Bahn / Flug teilen</h2>
        <div class="cn-row"><label class="field cn-f">Preis pro Ticket (€)<input type="text" name="price" inputmode="decimal" value="49,90"></label><label class="field cn-f">Fahrten<input type="number" name="trips" min="1" value="2"></label></div>
        <div class="cn-row"><label class="field cn-f">Personen<input type="number" name="persons" min="1" value="1"></label><label class="field cn-f">Rabatt (%)<input type="number" name="discount" min="0" max="100" value="0"></label></div>
        <label class="field cn-f">Sitzplatz / Gepäck pro Fahrt (€)<input type="text" name="extra" inputmode="decimal" value="0"></label>
        <div class="cn-result"></div>
        <button type="button" class="btn btn-sm cn-take" data-open="expModal" data-title="Tickets als Ausgabe">Als Ausgabe übernehmen</button>
    </div>
    <div class="panel sz-s cn-calc" data-calc="bill">
        <h2 class="panel-title">Rechnung teilen</h2>
        <div class="cn-row"><label class="field cn-f">Rechnung (€)<input type="text" name="total" inputmode="decimal" value="84,50"></label><label class="field cn-f">Personen<input type="number" name="persons" min="1" value="<?php echo max(2, $pc); ?>"></label></div>
        <label class="field cn-f">Trinkgeld (%)<input type="range" name="tip" min="0" max="25" value="10"></label>
        <div class="cn-result"></div>
        <button type="button" class="btn btn-sm cn-take" data-open="expModal" data-title="Essen als Ausgabe">Meinen Anteil übernehmen</button>
    </div>
    <div class="panel sz-m cn-calc" data-calc="dd" data-wish="<?php echo $r['wish_open'] / 100; ?>">
        <h2 class="panel-title">Dealers-Den-Limit</h2>
        <div class="cn-row"><label class="field cn-f">Rest-Budget (€)<input type="text" name="rest" inputmode="decimal" value="<?php echo e(con_input($r['rest'])); ?>"></label><label class="field cn-f">Für Essen &amp; Sonstiges zurückhalten (€)<input type="text" name="keep" inputmode="decimal" value="<?php echo e(con_input(2500 * max(1, $d['days']))); ?>"></label></div>
        <div class="cn-result"></div>
    </div>
    <div class="panel sz-m cn-calc" data-calc="daily">
        <h2 class="panel-title">Tagesbudget vor Ort</h2>
        <div class="cn-row"><label class="field cn-f">Verfügbar (€)<input type="text" name="avail" inputmode="decimal" value="<?php echo e(con_input(max(0, $r['rest']))); ?>"></label><label class="field cn-f">Con-Tage<input type="number" name="days" min="1" value="<?php echo max(1, $d['days']); ?>"></label></div>
        <div class="cn-row"><label class="field cn-f">Essen pro Tag (€)<input type="text" name="food" inputmode="decimal" value="25"></label><label class="field cn-f">Reserve (%)<input type="number" name="reserve" min="0" max="90" value="10"></label></div>
        <div class="cn-result"></div>
    </div>
    <div class="panel sz-m cn-calc" data-calc="save">
        <h2 class="panel-title">Sparplan</h2>
        <div class="cn-row"><label class="field cn-f">Noch aufzubringen (€)<input type="text" name="need" inputmode="decimal" value="<?php echo e(con_input($r['need'] + $r['wish_open'])); ?>"></label><label class="field cn-f">Schon gespart (€)<input type="text" name="have" inputmode="decimal" value="0"></label></div>
        <label class="field cn-f">Bis zum<input type="date" name="until" value="<?php echo e($con['start'] ?: date('Y-m-d', strtotime('+3 months'))); ?>"></label>
        <div class="cn-result"></div>
    </div>
    <div class="panel sz-m cn-calc" data-calc="fx">
        <h2 class="panel-title">Währungsrechner</h2>
        <?php $fxc = $con['currency'] !== 'EUR' ? $con['currency'] : 'USD'; ?>
        <div class="cn-row"><label class="field cn-f">Betrag<input type="text" name="amount" inputmode="decimal" value="100"></label><label class="field cn-f">Währung<select name="cur" data-no-i18n><?php foreach (CON_CURRENCIES as $k => $s) if ($k !== 'EUR') echo '<option' . ($k === $fxc ? ' selected' : '') . '>' . $k . '</option>'; ?></select></label></div>
        <label class="field cn-f">Kurs: 1 Fremdwährung = … €<input type="text" name="rate" inputmode="decimal" value="<?php echo e(str_replace('.', ',', $con['rates'][$fxc] ?? '')); ?>" placeholder="z. B. 0,92"></label>
        <label class="field cn-f">Auslandsgebühr der Karte (%)<input type="number" name="fee" min="0" max="10" step="0.1" value="0"></label>
        <div class="cn-result"></div>
    </div>
</div>
