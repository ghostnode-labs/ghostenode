<?php
/**
 * Nexus-Privat-Chat – Briefkasten für Ende-zu-Ende-verschlüsselte Nachrichten (X3DH + Double Ratchet in der App).
 * <title>Nexus-Chat</title>
 *
 * Der Server sieht NIE Klartext oder private Schlüssel: nur öffentliche Geräte-Schlüssel und Chiffretexte.
 * Jede Anfrage braucht das Konto-Token (nexusacct). Geräte gehören fest zu einem Konto.
 *   publish  {token, ik_dh, ik_sig, spk:{id,pub,sig}, opks:[{id,pub}], protos?, sig?, reset?}   → {device, opks, protos, reset?}
 *            reset = 1: die bisher gespeicherten Einmal-Schlüssel DIESES Geräts vorher löschen (App nach eingespielter Sicherung)
 *   devices  {token, uid}                     → Geräte (öffentliche Identitäten, spk:{id,pub,sig}, protos, sig_ik, sig_bind) – für Sicherheitsnummern
 *            und Geräteprüfung in der App (die Signatur in spk verbindet ik_dh mit ik_sig)
 *   bundles  {token, uid, skip:[device…], sig?} → je Gerät ein Paket inkl. EINEM Einmal-Pre-Key (wird verbraucht)
 *   send     {token, device, msgs:[{to, dev, body}]}
 *   fetch    {token, device}                  → {msgs:[{id, from, from_dev, body, at}], opks, sig_opks, sig_kybers}
 * 8.3 Protokoll-Aushandlung: jedes Gerät nennt in „protos“, was es kann – „nexus-v1“ (eigene X3DH/Double-Ratchet-Umsetzung, alle Clients)
 *   und „signal-v1“ (offizielle Signal-Bibliothek libsignal mit PQXDH/Kyber, nur Desktop). publish.sig = {reg, ik, bind, spk:{id,pub,sig},
 *   kyber:{id,pub,sig} (Last-Resort), opks:[{id,pub}], kybers:[{id,pub,sig}]}; bind = Ed25519-Signatur von ik_sig über „nexus-signal-v1“‖ik.
 *   bundles mit sig=1 (Abfragender kann signal-v1): für signal-fähige Geräte nur die libsignal-Einmal-Schlüssel verbrauchen.
 *   Alte Clients schicken/lesen diese Felder nicht und arbeiten unverändert mit nexus-v1.
 *   „nexus-ses2“ = nexus-v1-Gerät, das mehrere Sitzungen je Gerätepaar führt (nur ein Hinweis, kein eigenes Verfahren).
 *   ack      {token, device, ids:[…]}
 *   remove   {token, device}
 *   blob_put {token, data(b64, Chiffretext ≤ 7 MB), allow:[uid…]}  → {id}     (3.4: verschlüsselte Bilder; Schlüssel steckt nur in der E2E-Nachricht)
 *   blob_get {token, id}                       → Chiffretext (nur Absender und erlaubte Empfänger)
 *   turn     {token}                          → {ice:[…]} (3.7 Sprachanrufe: eigener STUN/TURN-Server, kurzlebige Zugangsdaten nach coturn „use-auth-secret“)
 *   blob_del {token, id}                       → löscht eigenen Chiffretext sofort (9.9: Bild/Sprachnachricht gelöscht)
 * 9.9 Warte-Nachrichten an VRChat-Nutzer ohne Nexus (inc/modules/chatwait.php – der Server speichert nur „A wartet auf B“, nie Inhalt):
 *   wait_put {token, device, to} → {ok, expires} | {ready}   wait_status {token} → {items:[{to, state: wait|ready, expires}]}
 *   wait_inbox {token} → Anfragen an mich (nur über GhostID verbunden)   wait_answer {token, from, answer: accept|decline|block|report, note?}
 *   wait_cancel / wait_done {token, to}   blocks {token}   block {token, uid, on}
 *   Blockierte Absender: ihre Nachrichten an mich werden in „send“ still verworfen.
 * Chat-Paket 1 (inc/modules/chatevents.php, Format docs/chat-events.md): Antworten, Weiterleiten, Reaktionen, Bearbeiten, Löschen und Lesebestätigungen
 *   sind verschlüsselte Ereignisse in ganz normalen Nachrichten – der Server sieht davon nichts. Zusätzlich je Eintrag in „send“:
 *   eph = 1     → flüchtig („schreibt gerade …“): nur an gerade aktive Geräte, höchstens 20 s, kommt bei fetch als „eph“ und wird sofort gelöscht
 *   mention = 1 → Erwähnung: Benachrichtigung ohne Inhalt an genau diesen Empfänger (nur wenn er die Nachricht auch bekommt, nicht bei Blockierung)
 *   Alte Clients schicken/lesen diese Felder nicht und arbeiten unverändert.
 * Nachrichten liegen höchstens 30 Tage und werden nach dem Abholen gelöscht; Bilder höchstens 30 Tage.
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexuschat_core.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');
$out = function (array $o, int $code = 200) { json_guard_clean(); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(['error' => 'Nur POST.'], 405);
$a = (string)($_GET['a'] ?? '');
if (nw_rate_over('ch|' . client_ip(), 240)) $out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, $a === 'blob_put' ? 10 * 1048576 : 1048576), true);
if (!is_array($in)) $out(['error' => 'JSON erwartet.'], 400);

try {
    $acc = nx_auth((string)($in['token'] ?? ''));
    $db = ch_db();
    if (mt_rand(1, 100) === 1) { $db->prepare('DELETE FROM chat_inbox WHERE created < ?')->execute([time() - 30 * 86400]); ch_blob_cleanup($db); cw_cleanup($db); ch_events_cleanup($db); require_once __DIR__ . '/inc/modules/gcchat.php'; gcc_cron(); }
    $r = ch_action($acc, $a, $in);
    if (isset($r['__blob'])) { header('Content-Type: application/octet-stream'); header('Content-Length: ' . strlen($r['__blob'])); echo $r['__blob']; exit; }
    $out($r);
} catch (CcError $e) {
    // Code und Zusatzfelder nur bei neuen Fehlerarten: die bisherigen 400er bleiben Byte für Byte gleich
    $out(['error' => $e->getMessage()] + ($e->status !== 400 && $e->key !== '' ? ['code' => $e->key] + $e->extra : []), $e->status);
} catch (NxError $e) {
    $out(['error' => $e->getMessage()], $e->getMessage() === 'Nicht angemeldet.' ? 401 : 400);
} catch (Throwable $e) {
    error_log('nexuschat: ' . $e->getMessage());
    $out(['error' => 'Serverfehler.'], 500);
}
