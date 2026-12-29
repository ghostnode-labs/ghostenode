<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Sperrfrist für Namen gelöschter Konten (12 Monate): Benutzername und Mail-Adressen (Postfächer, Aliasse) bekommt so lange niemand neu – sonst
 * landeten Nachrichten an die gelöschte Person beim neuen Konto, oder jemand gäbe sich für sie aus.
 * Gespeichert wird nur eine Prüfsumme (HMAC mit Server-Schlüssel, crypto_key) mit Ablauf – kein Name, keine Adresse, keine Konto-Nummer.
 * Angelegt beim Löschen (konto_loeschen.php, Schritt „namenssperre“), geprüft bei Registrierung, Umbenennen, Postfach-Antrag/-Anlage und Alias.
 */
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/inbox.php';

const NS_TAGE = 365;

function ns_now(): int { return (int)($GLOBALS['__ns_now'] ?? time()); }   // Tests: $GLOBALS['__ns_now']
function ns_norm(string $s): string {
    $s = trim($s);
    if (class_exists('Normalizer') && ($n = Normalizer::normalize($s, Normalizer::FORM_KC)) !== false) $s = $n;
    return mb_strtolower($s);
}
/** $art: name | mail */
function ns_hash(string $art, string $wert): string { return hash_hmac('sha256', 'namenssperre-v1|' . $art . '|' . ns_norm($wert), crypto_key('namenssperre')); }

function ns_sperren(string $art, string $wert, ?int $bis = null): void {
    if (ns_norm($wert) === '') return;
    $h = ns_hash($art, $wert); $bis = $bis ?? ns_now() + NS_TAGE * 86400;
    site_db()->prepare('INSERT OR IGNORE INTO namens_sperre (h, art, bis) VALUES (?, ?, ?)')->execute([$h, $art, $bis]);
    site_db()->prepare('UPDATE namens_sperre SET bis = ? WHERE h = ? AND bis < ?')->execute([$bis, $h, $bis]);
}
function ns_treffer(array $hashes): bool {
    if (!$hashes) return false;
    $st = site_db()->prepare('SELECT COUNT(*) FROM namens_sperre WHERE bis > ? AND h IN (' . implode(', ', array_fill(0, count($hashes), '?')) . ')');
    $st->execute(array_merge([ns_now()], array_values($hashes)));
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/** Benutzername gesperrt – auch, wenn nur <name>@<Hauptdomain> die Adresse eines gelöschten Kontos war */
function ns_name_gesperrt(string $name): bool {
    if (ns_norm($name) === '') return false;
    $h = [ns_hash('name', $name)]; $main = mail_domain();
    if ($main !== '') $h[] = ns_hash('mail', $name . '@' . $main);
    return ns_treffer($h);
}
/** Mail-Adresse gesperrt – auch, wenn der Teil vor dem @ der Name eines gelöschten Kontos war (gleich auf welcher Domain) */
function ns_adresse_gesperrt(string $adr): bool {
    $l = explode('@', $adr, 2)[0];
    return $l !== '' && ns_treffer([ns_hash('mail', $adr), ns_hash('name', $l)]);
}
/** Beim Löschen: Benutzername, noch gültige Aliasse und Postfach-Adressen des Kontos. Was heute ein anderes Konto als Benutzernamen trägt, bleibt frei. */
function ns_konto_sperren(int $uid): void {
    require_once __DIR__ . '/konto_dienste.php';
    $u = user_load($uid); $main = mail_domain();
    $anderer = site_db()->prepare('SELECT COUNT(*) FROM users WHERE username = ? COLLATE NOCASE AND id <> ?');
    $frei = function (string $n) use ($anderer, $uid): bool { $anderer->execute([$n, $uid]); $c = (int)$anderer->fetchColumn(); $anderer->closeCursor(); return $c === 0; };
    if ($u && $frei((string)$u['username'])) ns_sperren('name', (string)$u['username']);
    $adr = kdl_postfaecher($uid);
    if ($main !== '') foreach (inbox_aliases($uid) as $a) $adr[] = $a['local'] . '@' . $main;
    // zweite Adressen (Zusatz-Domains): bestätigte plus die, die es nach der Einstellung geben müsste – genauso lange gesperrt wie auf der Hauptdomain
    $zusatz = mcow_all_domains();
    $st = site_db()->prepare('SELECT address FROM mailcow_zweit WHERE user_id = ?'); $st->execute([$uid]);
    $zw = $st->fetchAll(PDO::FETCH_COLUMN);
    $namen = array_merge($u ? [inbox_username_local((string)$u['username'])] : [], array_column(inbox_aliases($uid), 'local'));
    foreach ($zusatz as $d) foreach (array_filter($namen) as $l) $zw[] = $l . '@' . $d;
    foreach (array_unique($adr) as $a) if (!str_ends_with($a, '@' . $main) || $frei(explode('@', $a, 2)[0])) ns_sperren('mail', $a);
    foreach (array_unique($zw) as $a) if ($frei(explode('@', (string)$a, 2)[0])) ns_sperren('mail', (string)$a);
}
function ns_zahl(): int { $st = site_db()->prepare('SELECT COUNT(*) FROM namens_sperre WHERE bis > ?'); $st->execute([ns_now()]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; }
function ns_aufraeumen(): int { $st = site_db()->prepare('DELETE FROM namens_sperre WHERE bis <= ?'); $st->execute([ns_now()]); return $st->rowCount(); }
/** Einzeln freigeben: Name oder Adresse muss eingegeben werden (gespeichert ist nur die Prüfsumme). Rechte prüft kdl_admin(). → gab es eine Sperre? */
function ns_freigeben(string $wert): bool {
    require_once __DIR__ . '/mailcow.php';
    if (ns_norm($wert) === '') return false;
    $h = [ns_hash('name', $wert), ns_hash('mail', $wert)]; $main = mail_domain();
    if (!str_contains($wert, '@')) { foreach (array_filter(array_merge([$main], mcow_all_domains())) as $d) $h[] = ns_hash('mail', $wert . '@' . $d); }
    else $h[] = ns_hash('name', explode('@', $wert, 2)[0]);
    $st = site_db()->prepare('DELETE FROM namens_sperre WHERE h IN (' . implode(', ', array_fill(0, count($h), '?')) . ')'); $st->execute($h);
    return $st->rowCount() > 0;
}
