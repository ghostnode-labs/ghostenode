# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-freigabe: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-freigabe
# 🔐 Freigabe-Anfragen (Besitzerin, 2026-12-05): root legt fest, welche Admin-App-Geräte Server-Aufträge freigeben dürfen. Der Root-Agent prüft
# jede Freigabe selbst (openssl, ECDSA P-256) gegen die öffentlichen Schlüssel in FG_DIR – die Webseite kann dort nie etwas eintragen; Aufträge
# des Agents gibt es dafür bewusst nicht (nur hier im Terminal). Eintragen per Fingerabdruck (SHA-256 des SPKI, wie in der Zentrale und in der
# App angezeigt): die Webseite liefert nur den öffentlichen Schlüssel dazu, root prüft den SHA-256 selbst und bestätigt am Terminal.
FG_DIR=${GN_FG_DIR:-/etc/ghostnode/approvers}
fg_norm() { local x=${1//[[:space:]:]/}; x=${x,,}; [[ $x =~ ^[0-9a-f]{64}$ ]] && echo "$x"; }
fg_show() { sed 's/.\{4\}/& /g;s/ $//' <<<"$1"; }   # in Vierergruppen
fg_dir_ok() {   # Ordner nur root (0700), sonst Grund auf stdout
    local st; [ -e "$FG_DIR" ] || return 0
    [ -L "$FG_DIR" ] && { echo "$FG_DIR ist ein Link"; return 1; }
    st=$(stat -c '%u %a' "$FG_DIR")
    [ "$st" = "0 700" ] || { echo "$FG_DIR hat falsche Rechte ($st, erwartet: root 700)"; return 1; }
}
fg_keys() { [ -d "$FG_DIR" ] && find "$FG_DIR" -maxdepth 1 -type f -regextype posix-extended -regex '.*/[0-9a-f]{64}\.pem' -printf '%f\n' 2>/dev/null | sed 's/\.pem$//' | sort; }
fg_list() {
    local n=0 fp
    while read -r fp; do
        [ -n "$fp" ] || continue; n=$((n + 1))
        echo "  $(fg_show "$fp")"; echo "      $(head -c 300 "$FG_DIR/$fp.txt" 2>/dev/null | tr -d '\000-\037')"
    done < <(fg_keys)
    [ "$n" -gt 0 ] || echo "  (keine Freigabe-Geräte – eintragen: ghostnode freigabe geraet add <fingerabdruck>)"
}
fg_add() {   # fg_add FINGERABDRUCK – öffentlichen Schlüssel von der Webseite holen, selbst prüfen, nach Bestätigung eintragen
    local fp out err pub tmp sup state appr name kind owner yn why
    fp=$(fg_norm "${1:-}") || die "Aufruf: ghostnode freigabe geraet add <fingerabdruck> (64 Hex-Zeichen, Leerzeichen/Doppelpunkte egal – steht in der Zentrale → 🖥 Server → 🔐 Freigaben und in der App)"
    want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
    [ -f "${WEB_DIR:-/nonexistent}/tools/admin-devices.php" ] || die "tools/admin-devices.php fehlt – zuerst: ghostnode update"
    why=$(fg_dir_ok) || die "Freigabe-Ordner: $why – bitte prüfen (chmod 700, chown root:root)."
    out=$(admdev_web_tool freigabe-schluessel "$fp" 2>/dev/null) || true
    err=$(admdev_get error <<<"$out"); [ -n "$err" ] && die "Freigabe-Gerät: $err"
    pub=$(admdev_get pubkey <<<"$out"); sup=$(admdev_get superuser <<<"$out"); state=$(admdev_get state <<<"$out"); appr=$(admdev_get approve <<<"$out")
    name=$(admdev_get name <<<"$out" | tr -d '\000-\037' | head -c 60); kind=$(admdev_get kind <<<"$out"); owner=$(admdev_get owner <<<"$out" | tr -cd '[:alnum:]._-' | head -c 40)
    [[ $pub =~ ^[A-Za-z0-9+/]{80,400}={0,2}$ ]] || die "Freigabe-Gerät: Webseite nicht erreichbar oder unerwartete Antwort."
    [ "$state" = aktiv ] || die "Das Gerät ist nicht aktiv (Zustand: ${state:-?}) – nur gekoppelte, nicht gesperrte Geräte."
    [ "$sup" = True ] || die "Das Gerät gehört @$owner – kein Superuser. Freigaben geben nur Superuser (ghostnode superuser @name)."
    [ "$appr" = True ] || warn "Dem Gerät fehlt auf der Webseite die Freigabe „approve“ – es sieht keine Anfragen, bis es neu ausgestellt wird (📱 Admin-Geräte)."
    tmp=$(mktemp -d); chmod 700 "${tmp:?}"
    if ! base64 -d <<<"$pub" > "${tmp:?}/k.der" 2>/dev/null; then rm -rf -- "${tmp:?}"; die "Schlüssel nicht lesbar."; fi
    if [ "$(sha256sum "${tmp:?}/k.der" | cut -d' ' -f1)" != "$fp" ]; then rm -rf -- "${tmp:?}"; die "Der Schlüssel der Webseite passt NICHT zum Fingerabdruck – nichts eingetragen (Webseite prüfen!)."; fi
    if ! openssl pkey -pubin -inform DER -in "${tmp:?}/k.der" -outform PEM -out "${tmp:?}/k.pem" 2>/dev/null || ! openssl pkey -pubin -in "${tmp:?}/k.pem" -text -noout 2>/dev/null | grep -Eq 'prime256v1|P-256'; then
        rm -rf -- "${tmp:?}"; die "Kein ECDSA-P-256-Schlüssel – nichts eingetragen."
    fi
    echo "  Gerät:          ${name:-?} ($([ "$kind" = watch ] && echo Uhr || echo Handy)) von @$owner"
    echo "  Fingerabdruck:  $(fg_show "$fp")"
    if [ "${YES:-0}" != 1 ]; then
        if ! [ -t 0 ]; then rm -rf -- "${tmp:?}"; die "Ohne Terminal nur mit --yes (bitte vorher den Fingerabdruck in der App vergleichen)."; fi
        read -r -p "Stimmt der Fingerabdruck mit der Anzeige in der App überein (Handy: Einstellungen, Uhr: Gerät)? [j/N] " yn
        case "$yn" in j|J|ja|y|yes) ;; *) rm -rf -- "${tmp:?}"; die "Abgebrochen – nichts eingetragen." ;; esac
    fi
    install -d -m 0700 -o root -g root "$FG_DIR"; chmod 0700 "$FG_DIR"
    install -m 0600 -o root -g root "${tmp:?}/k.pem" "$FG_DIR/$fp.pem"
    printf '%s (%s) von @%s – eingetragen %s\n' "${name:-?}" "$([ "$kind" = watch ] && echo Uhr || echo Handy)" "$owner" "$(date '+%d.%m.%Y %H:%M')" > "${tmp:?}/k.txt"
    install -m 0600 -o root -g root "${tmp:?}/k.txt" "$FG_DIR/$fp.txt"
    rm -rf -- "${tmp:?}"
    logger -t ghostnode "Freigabe-Gerät eingetragen: ${fp:0:16}… (@$owner)" 2>/dev/null || true
    ok "Freigabe-Gerät eingetragen ($(fg_keys | wc -l) insgesamt). Ab jetzt: normale Admins können „🔐 Freigabe anfragen“, und Superuser-Aufträge brauchen die Bestätigung auf einem eingetragenen Gerät."
}
fg_del() {   # fg_del FINGERABDRUCK|Anfang (mind. 12 Hex-Zeichen, eindeutig)
    local p=${1//[[:space:]:]/} hits yn fp; p=${p,,}
    [[ $p =~ ^[0-9a-f]{12,64}$ ]] || die "Aufruf: ghostnode freigabe geraet entfernen <fingerabdruck> (mind. die ersten 12 Hex-Zeichen)"
    hits=$(fg_keys | grep "^$p" || true)
    [ -n "$hits" ] || die "Kein eingetragenes Freigabe-Gerät mit diesem Fingerabdruck (Liste: ghostnode freigabe geraete)."
    [ "$(wc -l <<<"$hits")" = 1 ] || die "Nicht eindeutig – bitte mehr Zeichen angeben."
    fp=$hits
    [[ $fp =~ ^[0-9a-f]{64}$ ]] || die "Ungültiger Eintrag."
    if [ "$(fg_keys | wc -l)" = 1 ] && [ "${YES:-0}" != 1 ]; then
        [ -t 0 ] || die "Das ist das letzte Freigabe-Gerät – danach brauchen Superuser-Aufträge keine Geräte-Freigabe mehr. Ohne Terminal nur mit --yes."
        read -r -p "Letztes Freigabe-Gerät entfernen? Danach gelten wieder die Regeln ohne Geräte-Freigabe. [j/N] " yn
        case "$yn" in j|J|ja|y|yes) ;; *) die "Abgebrochen." ;; esac
    fi
    rm -f -- "${FG_DIR:?}/${fp:?}.pem" "${FG_DIR:?}/${fp:?}.txt"
    logger -t ghostnode "Freigabe-Gerät entfernt: ${fp:0:16}…" 2>/dev/null || true
    ok "Freigabe-Gerät $(fg_show "${fp:0:16}")… entfernt – seine Freigaben nimmt der Server ab sofort nicht mehr an."
}
cmd_freigabe() {   # ghostnode freigabe [status] | geraete [liste] | geraet add <fp> | geraet entfernen <fp>   (--yes: ohne Rückfrage)
    local sub=${ARGS[0]:-status} why n
    case "$sub" in
        status|--yes|-y)
            why=$(fg_dir_ok) || warn "Freigabe-Ordner: $why – Superuser-Aufträge nimmt der Agent so nicht an. Reparieren: chown -R root:root $FG_DIR; chmod 700 $FG_DIR; chmod 600 $FG_DIR/*"
            n=$(fg_keys | wc -l)
            if [ "$n" -gt 0 ]; then ok "$n Freigabe-Gerät(e) eingetragen ($FG_DIR) – normale Admins können „🔐 Freigabe anfragen“, Superuser-Aufträge brauchen eine Geräte-Freigabe."
            else ok "Keine Freigabe-Geräte – Superuser-Aufträge laufen ohne Geräte-Freigabe. Empfohlen: ghostnode freigabe geraet add <fingerabdruck>"; fi
            fg_list ;;
        geraete|geräte|liste|list) fg_list ;;
        geraet|gerät|device)
            case "${ARGS[1]:-liste}" in
                liste|list) fg_list ;;
                add|hinzufuegen|hinzufügen) fg_add "${ARGS[2]:-}" ;;
                entfernen|remove|del|rm) fg_del "${ARGS[2]:-}" ;;
                *) die "Aufruf: ghostnode freigabe geraet add|entfernen <fingerabdruck>" ;;
            esac ;;
        *) die "Aufruf: ghostnode freigabe [status] | geraete | geraet add <fingerabdruck> | geraet entfernen <fingerabdruck>" ;;
    esac
}
# <<< gn-freigabe
