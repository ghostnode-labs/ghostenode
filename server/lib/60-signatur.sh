# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Kern 60-signatur: Signaturpflicht für Updates (nach Modul 02-sec94): GN_ALLOW_UNSIGNED, ssh_key_only_session.
# Geladen von server/ghostnode-root.sh an fester Stelle (gn_lib_ok, gleiche Prüfung wie Module); Inhalt 1:1 aus dem Einstieg.

# von Hand (nicht --auto) und ohne eingerichtete Schlüssel: wie bisher ohne Signaturprüfung (mit Hinweis); Cron-Läufe nie
if [ "$AUTO_RUN" != 1 ] && ! signing_configured; then GN_ALLOW_UNSIGNED=1; fi
# 9.6 (Besitzerin, 2026-12-04): root, von Hand im Terminal über SSH, und der SSH-Server erlaubt NUR Schlüssel (keine Passwörter) →
# „ghostnode update“ ohne --unsigned. Cron/Agent (--auto, kein Terminal) prüfen weiter immer die Signatur.
ssh_key_only_session() {
    [ "$(id -u)" = 0 ] && [ -t 0 ] && [ "$AUTO_RUN" != 1 ] || return 1
    [ -n "${SSH_CONNECTION:-}${SSH_CLIENT:-}" ] || return 1
    local t; t=$(sshd -T 2>/dev/null | tr 'A-Z' 'a-z') || return 1
    grep -qx 'passwordauthentication no' <<<"$t" && grep -qx 'kbdinteractiveauthentication no' <<<"$t"
}
if [ "$GN_ALLOW_UNSIGNED" != 1 ] && [ "$CMD" = update ] && ssh_key_only_session; then
    GN_ALLOW_UNSIGNED=1; GN_UNSIGNED_WHY="Anmeldung als root per SSH-Schlüssel erkannt (Passwörter am SSH-Server aus) – ohne Signaturprüfung"
fi
