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
# ⬆️ Update-Freigabe per Passkey (Besitzerin, 2026-12-08): root legt fest, welche Passkeys der Besitzerin Updates freigeben dürfen (Auftrag
# update_commit, Prüfung im Root-Agent: Block gn-update-agent). Wie bei den Geräten: die Webseite liefert nur den öffentlichen Schlüssel eines
# Passkeys der Besitzerin (tools/admin-devices.php passkey-schluessel), root rechnet den Fingerabdruck selbst nach, prüft Typ (ES256/EdDSA/RS256)
# und rpId (= DOMAIN oder eine übergeordnete Domain davon) und bestätigt am Terminal. Ordner 0700, Dateien 0600, nur root; nie ein Agent-Auftrag.
UPK_DIR=${GN_UPK_DIR:-/etc/ghostnode/update-passkeys}
upk_dir_ok() {   # Ordner nur root (0700), sonst Grund auf stdout
    local st; [ -e "$UPK_DIR" ] || [ -L "$UPK_DIR" ] || return 0
    [ -L "$UPK_DIR" ] && { echo "$UPK_DIR ist ein Link"; return 1; }
    st=$(stat -c '%u %a' "$UPK_DIR")
    [ "$st" = "0 700" ] || { echo "$UPK_DIR hat falsche Rechte ($st, erwartet: root 700)"; return 1; }
}
upk_keys() { [ -d "$UPK_DIR" ] && find "$UPK_DIR" -maxdepth 1 -type f -regextype posix-extended -regex '.*/[0-9a-f]{64}\.pem' -printf '%f\n' 2>/dev/null | sed 's/\.pem$//' | sort; }
upk_list() {
    local n=0 fp
    while read -r fp; do
        [ -n "$fp" ] || continue; n=$((n + 1))
        echo "  $(fg_show "$fp")"; echo "      $(head -c 300 "$UPK_DIR/$fp.txt" 2>/dev/null | tr -d '\000-\037')"
    done < <(upk_keys)
    [ "$n" -gt 0 ] || echo "  (kein Update-Passkey – eintragen: ghostnode freigabe passkey add <fingerabdruck>; Fingerabdruck steht in der Zentrale → 🖥 Server → ⬆️ Update freigeben)"
}
upk_rp_ok() {   # upk_rp_ok RPID DOMAIN → 0, wenn RPID = DOMAIN oder eine übergeordnete Domain davon
    local rp=$1 dom=${2,,}
    [[ $rp =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || return 1
    [ "$dom" = "$rp" ] || [[ $dom == *".$rp" ]]
}
upk_add() {   # upk_add FINGERABDRUCK
    local fp out err pub alg cred name kind owner isown rp yn why tmp typ
    fp=$(fg_norm "${1:-}") || die "Aufruf: ghostnode freigabe passkey add <fingerabdruck> (64 Hex-Zeichen – steht in der Zentrale → 🖥 Server → ⬆️ Update freigeben)"
    want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
    [ -f "${WEB_DIR:-/nonexistent}/tools/admin-devices.php" ] || die "tools/admin-devices.php fehlt – zuerst: ghostnode update"
    [[ ${DOMAIN:-} =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || die "DOMAIN fehlt in $CONF – ohne Domain ist die Herkunft nicht prüfbar."
    why=$(upk_dir_ok) || die "Passkey-Ordner: $why – bitte prüfen (chmod 700, chown root:root)."
    out=$(admdev_web_tool passkey-schluessel "$fp" 2>/dev/null) || true
    err=$(admdev_get error <<<"$out"); [ -n "$err" ] && die "Update-Passkey: $err"
    pub=$(admdev_get pubkey <<<"$out"); alg=$(admdev_get alg <<<"$out"); cred=$(admdev_get cred <<<"$out"); isown=$(admdev_get is_owner <<<"$out")
    rp=$(admdev_get rp <<<"$out" | tr 'A-Z' 'a-z'); rp=${rp:-${DOMAIN,,}}
    name=$(admdev_get name <<<"$out" | tr -d '\000-\037' | head -c 60); kind=$(admdev_get kind <<<"$out" | tr -cd 'a-z'); owner=$(admdev_get owner <<<"$out" | tr -cd '[:alnum:]._-' | head -c 40)
    [[ $pub =~ ^[A-Za-z0-9+/]{40,800}={0,2}$ ]] && [[ $cred =~ ^[A-Za-z0-9_-]{2,1400}$ ]] || die "Update-Passkey: Webseite nicht erreichbar oder unerwartete Antwort."
    [ "$isown" = True ] || die "Nur Passkeys der Besitzerin können Updates freigeben."
    case "$alg" in -7) typ=ES256 ;; -8) typ=EdDSA ;; -257) typ=RS256 ;; *) die "Algorithmus $alg wird nicht unterstützt (nur ES256, EdDSA, RS256)." ;; esac
    upk_rp_ok "$rp" "$DOMAIN" || die "rpId „$rp“ passt nicht zur Domain $DOMAIN – nichts eingetragen."
    tmp=$(mktemp -d); chmod 700 "${tmp:?}"
    if ! base64 -d <<<"$pub" > "${tmp:?}/k.der" 2>/dev/null; then rm -rf -- "${tmp:?}"; die "Schlüssel nicht lesbar."; fi
    if [ "$(sha256sum "${tmp:?}/k.der" | cut -d' ' -f1)" != "$fp" ]; then rm -rf -- "${tmp:?}"; die "Der Schlüssel der Webseite passt NICHT zum Fingerabdruck – nichts eingetragen (Webseite prüfen!)."; fi
    if ! openssl pkey -pubin -inform DER -in "${tmp:?}/k.der" -outform PEM -out "${tmp:?}/k.pem" 2>/dev/null; then rm -rf -- "${tmp:?}"; die "Kein gültiger öffentlicher Schlüssel – nichts eingetragen."; fi
    local txt; txt=$(openssl pkey -pubin -in "${tmp:?}/k.pem" -text -noout 2>/dev/null)
    case "$typ" in
        ES256) grep -Eq 'prime256v1|P-256' <<<"$txt" ;;
        EdDSA) grep -q 'ED25519' <<<"$txt" ;;
        RS256) grep -Eq 'Public-Key: \((2048|3072|4096) bit\)' <<<"$txt" ;;
    esac || { rm -rf -- "${tmp:?}"; die "Schlüssel-Typ passt nicht zu $typ – nichts eingetragen."; }
    echo "  Passkey:        ${name:-?} ($typ, ${kind:-passkey}) von @$owner (Besitzerin)"
    echo "  Fingerabdruck:  $(fg_show "$fp")"
    echo "  Webseite:       https://${DOMAIN,,} (rpId $rp)"
    if [ "${YES:-0}" != 1 ]; then
        if ! [ -t 0 ]; then rm -rf -- "${tmp:?}"; die "Ohne Terminal nur mit --yes (bitte vorher den Fingerabdruck in der Zentrale vergleichen)."; fi
        read -r -p "Stimmt der Fingerabdruck mit der Anzeige in der Zentrale überein, und soll dieser Passkey Updates freigeben dürfen? [j/N] " yn
        case "$yn" in j|J|ja|y|yes) ;; *) rm -rf -- "${tmp:?}"; die "Abgebrochen – nichts eingetragen." ;; esac
    fi
    printf 'alg=%s\ncred=%s\nrp=%s\n' "$alg" "$cred" "$rp" > "${tmp:?}/k.conf"
    printf '%s (%s) von @%s – eingetragen %s\n' "${name:-?}" "$typ" "$owner" "$(date '+%d.%m.%Y %H:%M')" > "${tmp:?}/k.txt"
    install -d -m 0700 -o root -g root "$UPK_DIR"; chmod 0700 "$UPK_DIR"
    install -m 0600 -o root -g root "${tmp:?}/k.pem" "$UPK_DIR/$fp.pem"
    install -m 0600 -o root -g root "${tmp:?}/k.conf" "$UPK_DIR/$fp.conf"
    install -m 0600 -o root -g root "${tmp:?}/k.txt" "$UPK_DIR/$fp.txt"
    rm -rf -- "${tmp:?}"
    logger -t ghostnode "Update-Passkey eingetragen: ${fp:0:16}… (@$owner)" 2>/dev/null || true
    ok "Update-Passkey eingetragen ($(upk_keys | wc -l) insgesamt). Ab jetzt: Zentrale → 🖥 Server → ⬆️ Update freigeben (signierte Tags vom PC gehen weiter)."
}
upk_del() {   # upk_del FINGERABDRUCK|Anfang (mind. 12 Hex-Zeichen, eindeutig)
    local p=${1//[[:space:]:]/} hits fp; p=${p,,}
    [[ $p =~ ^[0-9a-f]{12,64}$ ]] || die "Aufruf: ghostnode freigabe passkey entfernen <fingerabdruck> (mind. die ersten 12 Hex-Zeichen)"
    hits=$(upk_keys | grep "^$p" || true)
    [ -n "$hits" ] || die "Kein eingetragener Update-Passkey mit diesem Fingerabdruck (Liste: ghostnode freigabe passkey liste)."
    [ "$(wc -l <<<"$hits")" = 1 ] || die "Nicht eindeutig – bitte mehr Zeichen angeben."
    fp=$hits
    [[ $fp =~ ^[0-9a-f]{64}$ ]] || die "Ungültiger Eintrag."
    rm -f -- "${UPK_DIR:?}/${fp:?}.pem" "${UPK_DIR:?}/${fp:?}.conf" "${UPK_DIR:?}/${fp:?}.txt"
    logger -t ghostnode "Update-Passkey entfernt: ${fp:0:16}…" 2>/dev/null || true
    ok "Update-Passkey $(fg_show "${fp:0:16}")… entfernt – Update-Freigaben mit ihm nimmt der Server ab sofort nicht mehr an."
}
cmd_freigabe() {   # ghostnode freigabe [status] | geraete [liste] | geraet add <fp> | geraet entfernen <fp> | passkey [liste|add <fp>|entfernen <fp>]   (--yes: ohne Rückfrage)
    local sub=${ARGS[0]:-status} why n
    case "$sub" in
        status|--yes|-y)
            why=$(fg_dir_ok) || warn "Freigabe-Ordner: $why – Superuser-Aufträge nimmt der Agent so nicht an. Reparieren: chown -R root:root $FG_DIR; chmod 700 $FG_DIR; chmod 600 $FG_DIR/*"
            n=$(fg_keys | wc -l)
            if [ "$n" -gt 0 ]; then ok "$n Freigabe-Gerät(e) eingetragen ($FG_DIR) – normale Admins können „🔐 Freigabe anfragen“, Superuser-Aufträge brauchen eine Geräte-Freigabe."
            else ok "Keine Freigabe-Geräte – Superuser-Aufträge laufen ohne Geräte-Freigabe. Empfohlen: ghostnode freigabe geraet add <fingerabdruck>"; fi
            fg_list
            why=$(upk_dir_ok) || warn "Passkey-Ordner: $why – Update-Freigaben nimmt der Agent so nicht an."
            n=$(upk_keys | wc -l)
            if [ "$n" -gt 0 ]; then ok "$n Update-Passkey(s) eingetragen ($UPK_DIR) – Updates gehen zusätzlich per Passkey der Besitzerin (Zentrale → ⬆️ Update freigeben)."
            else ok "Kein Update-Passkey – Updates nur über signierte Tags/Commits (update-signers). Zweiter Weg: ghostnode freigabe passkey add <fingerabdruck>"; fi
            upk_list ;;
        geraete|geräte|liste|list) fg_list ;;
        passkey|passkeys)   # ⬆️ Update-Freigabe per Passkey der Besitzerin
            case "${ARGS[1]:-liste}" in
                liste|list) upk_list ;;
                add|hinzufuegen|hinzufügen) upk_add "${ARGS[2]:-}" ;;
                entfernen|remove|del|rm) upk_del "${ARGS[2]:-}" ;;
                *) die "Aufruf: ghostnode freigabe passkey [liste] | add <fingerabdruck> | entfernen <fingerabdruck>" ;;
            esac ;;
        geraet|gerät|device)
            case "${ARGS[1]:-liste}" in
                liste|list) fg_list ;;
                add|hinzufuegen|hinzufügen) fg_add "${ARGS[2]:-}" ;;
                entfernen|remove|del|rm) fg_del "${ARGS[2]:-}" ;;
                *) die "Aufruf: ghostnode freigabe geraet add|entfernen <fingerabdruck>" ;;
            esac ;;
        *) die "Aufruf: ghostnode freigabe [status] | geraete | geraet add <fingerabdruck> | geraet entfernen <fingerabdruck> | passkey [liste|add <fingerabdruck>|entfernen <fingerabdruck>]" ;;
    esac
}
# <<< gn-freigabe
