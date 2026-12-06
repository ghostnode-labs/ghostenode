# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-cred: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-cred (Zugangsdaten-Datei schreiben/migrieren (write_credentials, cred_migrate))
write_credentials() {   # nur in die Datei (0600 von Anfang an), auf dem Bildschirm steht nur der Pfad
    install -d -m 0750 "$(dirname "$CRED")"
    ( umask 077; {
        echo "# GhostNode – erzeugte Zugänge ($(date '+%d.%m.%Y %H:%M')). Nur für root. Nicht weitergeben."
        [ "$DB_ENGINE" = mariadb ] && echo "Datenbank:   MariaDB, Name $DB_NAME, Benutzer $DB_USER, Passwort $DB_PASS (nur localhost)"
        want ftp && echo "Poster-FTPS: Server $DOMAIN, Port 21, explizites TLS, Benutzer $FTP_USER, Passwort $FTP_PASS"
        want turn && echo "TURN:        $TURN_HOST, Geheimnis steht in $SECRETS (wird nie direkt an Nutzer gegeben)$(want web || echo "; für Plesk: $CONF_DIR/turn-fuer-plesk.json → data/keys/turn.json")"
        if want voice && [ "$PTERO" = 0 ]; then echo "Mumble:      $VOICE_HOST:64738, SuperUser-Passwort $MUMBLE_SUPW$([ -n "${MUMBLE_PASS:-}" ] && echo ", Serverpasswort $MUMBLE_PASS")"; fi
        if want voice && [ "$PTERO" = 0 ]; then echo "Voice 2.0:   Anmeldung nur mit GhostNode-Konto (Dienst $MA_UNIT); Ice-Geheimnis, Token-/Abgleich-Schlüssel und das unbekannte Serverpasswort stehen nur in $SECRETS bzw. $MA_ENV$(want web || echo "; für Plesk: $CONF_DIR/voice-fuer-plesk.json → data/keys/voice.json")"; fi
        echo "Schlüssel:   $SECRETS (ändern mit: $0 secrets)"
        echo "Backups:     /var/backups/ghostnode"
    } > "$CRED.tmp" ) && chown root:root "$CRED.tmp" 2>/dev/null; chmod 600 "$CRED.tmp" && mv -f "$CRED.tmp" "$CRED"
    cred_migrate
}
cred_migrate() {   # alte /root/ghostnode-zugaenge.txt → $CRED (auch bei update), danach nur noch ein Verweis
    [ -n "${CRED_OLD:-}" ] && [ "$CRED_OLD" != "$CRED" ] || return 0
    if [ -f "$CRED_OLD" ] && [ ! -L "$CRED_OLD" ]; then
        [ -s "$CRED" ] || { ( umask 077; cp "$CRED_OLD" "$CRED" ) && chmod 600 "$CRED"; }
        rm -f "$CRED_OLD"
    fi
    [ -e "$CRED_OLD" ] || ln -s "$CRED" "$CRED_OLD" 2>/dev/null || true
    return 0
}
# <<< gn-cred
