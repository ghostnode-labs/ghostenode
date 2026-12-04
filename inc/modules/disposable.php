<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6: Wegwerf-E-Mail-Adressen sperren – bei der Registrierung und beim Ändern der E-Mail-Adresse (bestehende Konten bleiben unberührt).
 *
 *   • Liste        inc/data/disposable-domains.txt (im Repo, eine Domain pro Zeile). Quelle: disposable-email-domains/disposable-email-domains
 *                  (GitHub), Datei disposable_email_blocklist.conf – Lizenz CC0 1.0 (gemeinfrei), geprüft 2026-12-04; Herkunft und Lizenz
 *                  stehen auch in docs/third-party.md. Auffrischen: Datei neu holen, Kopfzeilen behalten, sortiert ablegen.
 *   • Ergänzungen  Zentrale → Benutzer & Rechte → „Wegwerf-Mails“: eigene Sperrliste (dsp_deny) und Ausnahmen (dsp_allow) – je Domain eine Zeile.
 *                  Ausnahmen gewinnen immer (auch gegen die mitgelieferte Liste und gegen die MX-Prüfung).
 *   • Prüfung      Domain der Adresse samt allen übergeordneten Domains (a.b.mailinator.com → b.mailinator.com → mailinator.com) und die
 *                  MX-Rechner der Domain (viele Wegwerf-Dienste nutzen eigene Domains, aber gemeinsame Mail-Server). Schlägt die MX-Abfrage
 *                  fehl, wird NICHT gesperrt (kein Fehlalarm bei kurzer DNS-Störung). Schalter: dsp_on (Standard an), dsp_mx (Standard an).
 *
 * Eigene Umsetzung; von der Liste wird nur die Datenreihe übernommen (Lizenz CC0).
 */
require_once __DIR__ . '/../core/common.php';

const DSP_MSG = 'Wegwerf-E-Mail-Adressen sind hier nicht erlaubt – bitte nimm eine dauerhafte Adresse.';
const DSP_MAX_CUSTOM = 2000;

function dsp_list_file(): string { return defined('DSP_LIST_FILE') ? (string)DSP_LIST_FILE : __DIR__ . '/../data/disposable-domains.txt'; }

/** gültige Domain (klein, ohne Punkt am Ende, Punycode) oder '' */
function dsp_norm_domain(string $d): string {
    $d = strtolower(trim($d));
    $d = rtrim(ltrim($d, '@.'), '.');
    if ($d === '' || strlen($d) > 253 || preg_match('/[\s\/\\\\:@]/', $d)) return '';
    if (preg_match('/[^\x20-\x7e]/', $d) && function_exists('idn_to_ascii')) { $a = @idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46); if (is_string($a)) $d = $a; }
    return preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $d) ? $d : '';
}
/** Domain der E-Mail-Adresse (nach dem letzten @) oder '' */
function dsp_email_domain(string $email): string {
    $at = strrpos($email, '@');
    return $at === false ? '' : dsp_norm_domain(substr($email, $at + 1));
}
/** mitgelieferte Liste als Menge [domain => 1] */
function dsp_builtin(bool $reset = false): array {
    static $set = null;
    if ($reset) $set = null;
    if ($set !== null) return $set;
    $set = [];
    $f = dsp_list_file();
    if (!is_file($f) || !is_readable($f)) return $set;
    foreach ((array)file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#') continue;
        $d = dsp_norm_domain($l);
        if ($d !== '') $set[$d] = 1;
    }
    return $set;
}
/** Zeilen einer Einstellung → Menge gültiger Domains */
function dsp_parse(string $text): array {
    $out = [];
    foreach (preg_split('/[\r\n,;\s]+/', $text) as $l) { $d = dsp_norm_domain((string)$l); if ($d !== '') $out[$d] = 1; if (count($out) >= DSP_MAX_CUSTOM) break; }
    return $out;
}
function dsp_custom(): array { return ['deny' => dsp_parse(setting('dsp_deny', '')), 'allow' => dsp_parse(setting('dsp_allow', ''))]; }
function dsp_enabled(): bool { return setting('dsp_on', '1') !== '0'; }
function dsp_mx_enabled(): bool { return setting('dsp_mx', '1') !== '0'; }

/** Domain und alle übergeordneten (ohne reine TLD) */
function dsp_chain(string $domain): array {
    $p = explode('.', $domain); $out = [];
    for ($i = 0; $i < count($p) - 1; $i++) $out[] = implode('.', array_slice($p, $i));
    return $out;
}
/** Domain (oder eine übergeordnete) steht auf der Ausnahmeliste? */
function dsp_allowed(string $domain, ?array $custom = null): bool {
    $c = $custom ?? dsp_custom();
    foreach (dsp_chain($domain) as $d) if (isset($c['allow'][$d])) return true;
    return false;
}
/** Domain steht (selbst oder übergeordnet) auf der Sperrliste – ohne MX, ohne Ausnahmen → gefundener Eintrag oder '' */
function dsp_listed(string $domain, ?array $custom = null): string {
    $c = $custom ?? dsp_custom(); $b = dsp_builtin();
    foreach (dsp_chain($domain) as $d) if (isset($b[$d]) || isset($c['deny'][$d])) return $d;
    return '';
}
/** MX-Rechner einer Domain (klein); [] bei Fehler/keinen. $mx(domain) → [host, …] zum Austauschen in Tests */
function dsp_mx_hosts(string $domain, ?callable $mx = null): array {
    try {
        if ($mx) $hosts = (array)$mx($domain);
        else { $hosts = []; $w = []; if (!@getmxrr($domain, $hosts, $w)) return []; }
    } catch (Throwable $e) { return []; }
    $out = [];
    foreach (array_slice($hosts, 0, 6) as $h) { $h = dsp_norm_domain((string)$h); if ($h !== '') $out[] = $h; }
    return $out;
}
/** Domain gesperrt? → '' (ok) oder Grund-Text (für das Protokoll, nicht für die Person). $mx = null → echte DNS-Abfrage, false → ohne MX */
function dsp_domain_reason(string $domain, $mx = null): string {
    if (!dsp_enabled()) return '';
    $domain = dsp_norm_domain($domain);
    if ($domain === '') return '';
    $c = dsp_custom();
    if (dsp_allowed($domain, $c)) return '';
    if (($hit = dsp_listed($domain, $c)) !== '') return 'Domain ' . $hit;
    if ($mx !== false && dsp_mx_enabled()) {
        foreach (dsp_mx_hosts($domain, is_callable($mx) ? $mx : null) as $h) {
            if (dsp_allowed($h, $c)) continue;
            if (($hit = dsp_listed($h, $c)) !== '') return 'MX ' . $hit;
        }
    }
    return '';
}
/** E-Mail prüfen → '' (ok) oder deutsche Fehlermeldung. Leere Adresse ist hier ok (Pflicht prüft der Aufrufer). */
function dsp_check_email(string $email, $mx = null): string {
    $email = trim($email);
    if ($email === '') return '';
    $dom = dsp_email_domain($email);
    if ($dom === '') return '';
    return dsp_domain_reason($dom, $mx) !== '' ? DSP_MSG : '';
}
/** schnelle Prüfung ohne DNS (für Listen im Admin) */
function dsp_email_listed(string $email): bool {
    if (!dsp_enabled()) return false;
    $dom = dsp_email_domain($email);
    return $dom !== '' && dsp_domain_reason($dom, false) !== '';
}
function dsp_save_custom(string $deny, string $allow, bool $on, bool $mx): void {
    set_setting('dsp_deny', implode("\n", array_keys(dsp_parse($deny))));
    set_setting('dsp_allow', implode("\n", array_keys(dsp_parse($allow))));
    set_setting('dsp_on', $on ? '1' : '0');
    set_setting('dsp_mx', $mx ? '1' : '0');
}
