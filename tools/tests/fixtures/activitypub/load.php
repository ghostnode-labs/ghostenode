<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Fixture laden (JSON → Array). %%PUBKEY%% = öffentlicher Testschlüssel (einmal je Lauf erzeugt, nie ein echter Schlüssel). */
function ap_fixture_pubkey(): string {
    static $pem = null;
    if ($pem === null) { $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); $pem = (string)openssl_pkey_get_details($k)['key']; }
    return $pem;
}
function ap_fixture(string $name): array {
    $raw = (string)file_get_contents(__DIR__ . '/' . basename($name) . '.json');
    $raw = str_replace('%%PUBKEY%%', trim(json_encode(ap_fixture_pubkey()), '"'), $raw);
    $d = json_decode($raw, true);
    if (!is_array($d)) throw new RuntimeException('Fixture ungültig: ' . $name);
    return $d;
}
