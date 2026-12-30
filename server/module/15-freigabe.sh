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
fg_keys() { [ -d "$FG_DIR" ] || return 0; find "$FG_DIR" -maxdepth 1 -type f -regextype posix-extended -regex '.*/[0-9a-f]{64}\.pem' -printf '%f\n' 2>/dev/null | sed 's/\.pem$//' | sort; }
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
    [ "$sup" = True ] || die "Das Gerät gehört @$owner – kein RootAdmin. Freigaben geben nur RootAdmins (ghostnode rootadmin @name)."
    [ "$appr" = True ] || warn "Dem Gerät fehlt auf der Webseite die Freigabe „approve“ – es sieht keine Anfragen, bis es neu ausgestellt wird (📱 Admin-Geräte)."
    tmp=$(mktemp -d); chmod 700 "${tmp:?}"
    if ! base64 -d <<<"$pub" > "${tmp:?}/k.der" 2>/dev/null; then rm -rf -- "${tmp:?}"; die "Schlüssel nicht lesbar."; fi
    if [ "$(sha256sum "${tmp:?}/k.der" | cut -d' ' -f1)" != "$fp" ]; then rm -rf -- "${tmp:?}"; die "Der Schlüssel der Webseite passt NICHT zum Fingerabdruck – nichts eingetragen (Webseite prüfen!)."; fi
    if ! openssl pkey -pubin -inform DER -in "${tmp:?}/k.der" -outform PEM -out "${tmp:?}/k.pem" 2>/dev/null || ! openssl pkey -pubin -in "${tmp:?}/k.pem" -text -noout 2>/dev/null | grep -E 'prime256v1|P-256' >/dev/null; then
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
    ok "Freigabe-Gerät eingetragen ($(fg_keys | wc -l) insgesamt). Ab jetzt: normale Admins können „🔐 Freigabe anfragen“, und RootAdmin-Aufträge brauchen die Bestätigung auf einem eingetragenen Gerät."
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
        [ -t 0 ] || die "Das ist das letzte Freigabe-Gerät – danach brauchen RootAdmin-Aufträge keine Geräte-Freigabe mehr. Ohne Terminal nur mit --yes."
        read -r -p "Letztes Freigabe-Gerät entfernen? Danach gelten wieder die Regeln ohne Geräte-Freigabe. [j/N] " yn
        case "$yn" in j|J|ja|y|yes) ;; *) die "Abgebrochen." ;; esac
    fi
    rm -f -- "${FG_DIR:?}/${fp:?}.pem" "${FG_DIR:?}/${fp:?}.txt"
    logger -t ghostnode "Freigabe-Gerät entfernt: ${fp:0:16}…" 2>/dev/null || true
    ok "Freigabe-Gerät $(fg_show "${fp:0:16}")… entfernt – seine Freigaben nimmt der Server ab sofort nicht mehr an."
}
# ⬆️ Update-Freigabe per Passkey (Besitzerin, 2026-12-08; Überarbeitung nach Sicherheits-Prüfung H1/H2): eigene Herkunft https://freigabe.<DOMAIN>
# (nginx, NUR statische Dateien von root – kein PHP, kein Proxy) und eigene Update-Passkeys mit rpId = freigabe.<DOMAIN>, die die Hauptseite nie
# benutzen kann. Passkeys entstehen nur über „ghostnode freigabe passkey neu“: der Agent legt eine Einmal-Registrierung (Nonce, 15 min) auf die
# statische Seite, die Seite zeigt den im Browser berechneten Fingerabdruck (SHA-256 des SPKI), die Webseite legt die Antwort nur ab, der Agent prüft
# sie (Herkunft, Nonce, rpIdHash, UP+UV, COSE-Schlüssel) und rechnet den Fingerabdruck selbst nach – root vergleicht am Terminal mit der Anzeige der
# Seite. Keine Passkeys der Hauptseite (Anmeldung), kein Schlüssel von der Webseite, nie ein Agent-Auftrag zum Eintragen.
UPK_DIR=${GN_UPK_DIR:-/etc/ghostnode/update-passkeys}
UPK_WEB=${GN_UPK_WEB:-/var/www/ghostnode-freigabe}
UPK_LOCK=${GN_UPK_LOCK:-/etc/ghostnode/update-sperre}
UPK_ANSWERS=${GN_UPK_ANSWERS:-/var/lib/ghostnode/upd-antworten}
UPK_FILES="index.html freigabe.js freigabe.css"
upk_src() { echo "${GN_UPK_SRC:-$(cd "$(dirname "$(readlink -f "$0")")" && pwd)/freigabe-web}"; }   # server/freigabe-web im Checkout
upk_host() { echo "freigabe.${DOMAIN,,}"; }
upk_agent() { "${GN_AGENT_BIN:-/usr/local/sbin/ghostnode-agent}" "$@"; }   # Prüfung (CBOR/COSE/WebAuthn) im Python-Teil des Agents
upk_tty() { [ -t 0 ]; }
upk_ask() { local a; read -r -p "$1 " a; printf '%s' "$a"; }   # Eingabe im Terminal (Tests ersetzen die Funktion)
upk_dir_ok() {   # Ordner nur root (0700), sonst Grund auf stdout
    local st; [ -e "$UPK_DIR" ] || [ -L "$UPK_DIR" ] || return 0
    [ -L "$UPK_DIR" ] && { echo "$UPK_DIR ist ein Link"; return 1; }
    st=$(stat -c '%u %a' "$UPK_DIR")
    [ "$st" = "0 700" ] || { echo "$UPK_DIR hat falsche Rechte ($st, erwartet: root 700)"; return 1; }
}
upk_keys() { [ -d "$UPK_DIR" ] || return 0; find "$UPK_DIR" -maxdepth 1 -type f -regextype posix-extended -regex '.*/[0-9a-f]{64}\.pem' -printf '%f\n' 2>/dev/null | sed 's/\.pem$//' | sort; }   # ohne Ordner: leer, aber Erfolg (sonst bricht set -e/pipefail ab)
upk_list() {
    local n=0 fp
    while read -r fp; do
        [ -n "$fp" ] || continue; n=$((n + 1))
        echo "  $(fg_show "$fp")"; echo "      $(head -c 300 "$UPK_DIR/$fp.txt" 2>/dev/null | tr -d '\000-\037')"
    done < <(upk_keys)
    [ "$n" -gt 0 ] || echo "  (kein Update-Passkey – anlegen: ghostnode freigabe passkey neu)"
}
upk_web_setup() {   # statische Freigabe-Seite (root-eigen) + nginx-Block + Zertifikatsname; aus install/update
    want web || return 0
    local src f host; src=$(upk_src); host=$(upk_host)
    [ "$FRONT" = nginx ] || { warn "Freigabe-Seite ($host) gibt es nur mit nginx vorne – Updates gehen weiter über signierte Tags."; return 0; }
    for f in $UPK_FILES; do [ -f "$src/$f" ] || { warn "Freigabe-Seite: $src/$f fehlt – nicht eingerichtet."; return 1; }; done
    install -d -m 0755 -o root -g root "$UPK_WEB"; install -d -m 0711 -o root -g root "$UPK_WEB/a" "$UPK_WEB/r"
    for f in $UPK_FILES; do install -m 0644 -o root -g root "$src/$f" "$UPK_WEB/$f"; done
    chown root:root "$UPK_WEB" "$UPK_WEB/a" "$UPK_WEB/r"; chmod 0755 "$UPK_WEB"; chmod 0711 "$UPK_WEB/a" "$UPK_WEB/r"   # L-D: a/ und r/ nicht auflistbar
    install -d -m 1770 -o root -g "$APP_USER" "$UPK_ANSWERS"
    ( nginx_site ghostnode-freigabe "$host" "$UPK_WEB" static ) || { warn "Freigabe-Seite: nginx-Block nicht übernommen (nginx -t) – die übrige Konfiguration läuft weiter."; return 0; }   # L-C
    if ! dns_ok "$host"; then warn "$host zeigt (noch) nicht auf diesen Server – DNS-Eintrag (A/AAAA) anlegen, dann ghostnode update. Bis dahin keine Update-Freigabe per Passkey."; return 0; fi
    local cert=/etc/letsencrypt/live/ghostnode/fullchain.pem stamp=${CONF_DIR:-/etc/ghostnode}/.freigabe-zertifikat
    if [ -s "$cert" ] && ! openssl x509 -in "$cert" -noout -text 2>/dev/null | grep -o 'DNS:[^, ]*' | cut -d: -f2 | grep -xF "$host" >/dev/null && [ -n "${LE_EMAIL:-}" ]; then
        if [ -z "$(find "$stamp" -mmin -1440 2>/dev/null)" ]; then   # L-C: höchstens einmal am Tag neu anfragen (Let's-Encrypt-Grenzen)
            touch "$stamp"; ( setup_tls ) || warn "Zertifikat für $host nicht geholt – später: ghostnode certs"
        else warn "Zertifikat enthält $host noch nicht – nächster Versuch frühestens morgen (oder: ghostnode certs)."; fi
    fi
    ok "Freigabe-Seite: https://$host (nur statische Dateien, strenge CSP)"
}
upk_wait() {   # upk_wait ID → 0, sobald die Antwort der Freigabe-Seite abgelegt ist (höchstens GN_UPK_WAIT Sekunden, Standard 15 min)
    local i max=${GN_UPK_WAIT:-900}
    for ((i = 0; i <= max; i += 2)); do
        [ -e "$UPK_ANSWERS/r-$1.json" ] && return 0
        [ "$i" -lt "$max" ] && sleep 2
    done
    return 1
}
upk_neu() {   # ghostnode freigabe passkey neu – Update-Passkey auf der Freigabe-Seite anlegen, Fingerabdruck am Terminal vergleichen
    local out id url res fp alg cred rp pem typ tmp why host txt be p1 p2 want got ex
    want web || die "Die Webseite läuft nicht auf diesem Server (Rolle „dienste“)."
    upk_tty || die "Nur im Terminal – der Fingerabdruck muss mit der Anzeige der Freigabe-Seite verglichen werden (kein --yes)."
    [[ ${DOMAIN:-} =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || die "DOMAIN fehlt in $CONF."
    why=$(upk_dir_ok) || die "Passkey-Ordner: $why – bitte prüfen (chmod 700, chown root:root)."
    host=$(upk_host)
    out=$(upk_agent --upk-reg-neu 2>/dev/null) || die "Registrierung nicht angelegt: $(admdev_get why <<<"$out")"
    id=$(admdev_get id <<<"$out"); url=$(admdev_get url <<<"$out")
    [[ $id =~ ^[0-9a-f]{16}$ ]] && [ "$url" = "https://$host/#r=$id" ] || die "Registrierung nicht angelegt (unerwartete Antwort)."
    # shellcheck disable=SC2064   # id jetzt einsetzen
    trap "upk_agent --upk-reg-abbrechen '$id' >/dev/null 2>&1; trap - INT TERM; echo; echo '  Abgebrochen – Registrierung verworfen.'; exit 130" INT TERM   # Strg+C: nichts bleibt liegen
    echo "  1. Öffne auf dem Gerät mit deinem Passkey-Speicher (Handy/PC, Sicherheitsschlüssel):"
    echo "       $url"
    echo "  2. „Update-Passkey erstellen“ – die Seite zeigt danach einen Fingerabdruck."
    echo "  Warte bis zu $(( ${GN_UPK_WAIT:-900} / 60 )) Minuten auf die Antwort … (Abbrechen: Strg+C)"
    upk_wait "$id" || { upk_agent --upk-reg-pruefen "$id" >/dev/null 2>&1 || true; die "Keine Antwort von der Freigabe-Seite – nichts eingetragen (neu: ghostnode freigabe passkey neu)."; }
    res=$(upk_agent --upk-reg-pruefen "$id" 2>/dev/null) || true
    trap - INT TERM
    [ "$(admdev_get ok <<<"$res")" = True ] || die "Update-Passkey abgelehnt: $(admdev_get why <<<"$res" | tr -d '\000-\037' | head -c 300)"
    fp=$(admdev_get fp <<<"$res"); alg=$(admdev_get alg <<<"$res"); cred=$(admdev_get cred <<<"$res"); rp=$(admdev_get rp <<<"$res"); pem=$(admdev_get pem <<<"$res")
    [[ $fp =~ ^[0-9a-f]{64}$ ]] && [[ $cred =~ ^[A-Za-z0-9_-]{2,1400}$ ]] && [ "$rp" = "$host" ] || die "Antwort des Agents unvollständig – nichts eingetragen."
    case "$alg" in -7) typ=ES256 ;; -8) typ=EdDSA ;; -257) typ=RS256 ;; *) die "Algorithmus $alg wird nicht unterstützt." ;; esac
    tmp=$(mktemp -d); chmod 700 "${tmp:?}"
    printf '%s\n' "$pem" > "${tmp:?}/k.pem"
    if ! openssl pkey -pubin -in "${tmp:?}/k.pem" -outform DER -out "${tmp:?}/k.der" 2>/dev/null || [ "$(sha256sum "${tmp:?}/k.der" | cut -d' ' -f1)" != "$fp" ]; then
        rm -rf -- "${tmp:?}"; die "Schlüssel und Fingerabdruck passen nicht zusammen – nichts eingetragen."
    fi
    txt=$(openssl pkey -pubin -in "${tmp:?}/k.pem" -text -noout 2>/dev/null)
    case "$typ" in
        ES256) grep -Eq 'prime256v1|P-256' <<<"$txt" ;;
        EdDSA) grep -q 'ED25519' <<<"$txt" ;;
        RS256) grep -Eq 'Public-Key: \((2048|3072|4096) bit\)' <<<"$txt" && ex=$(sed -n 's/^Exponent: \([0-9]\{1,20\}\) .*/\1/p' <<<"$txt" | head -n1) && [ -n "$ex" ] && [ "$ex" -ge 3 ] && [ $(( ex % 2 )) = 1 ] ;;   # Exponent ungerade, ≥ 3
    esac || { rm -rf -- "${tmp:?}"; die "Schlüssel-Typ passt nicht zu $typ – nichts eingetragen."; }
    if [ -e "$UPK_DIR/$fp.pem" ]; then rm -rf -- "${tmp:?}"; die "Dieser Update-Passkey ist schon eingetragen."; fi
    be=$(admdev_get be <<<"$res")
    echo "  Update-Passkey: $typ, rpId $rp, Schlüssel-ID (Anfang): ${cred:0:12} – muss auf der Freigabe-Seite gleich lauten."
    if [ "$be" = True ]; then   # L-F: synchronisierter Passkey (BE=1) nur mit ausdrücklicher Bestätigung
        echo "  ⚠ Synchronisierter Passkey – liegt bei Apple/Google/Microsoft, US-Anbieter (CLOUD Act). Empfohlen: Gerät/Sicherheitsschlüssel wie YubiKey oder Windows Hello."
        got=$(upk_ask "Trotzdem verwenden? Dann „synchronisiert“ eintippen:")
        [ "$got" = synchronisiert ] || { rm -rf -- "${tmp:?}"; die "Abgebrochen – synchronisierter Passkey nicht bestätigt, nichts eingetragen."; }
    fi
    # L-A: Vergleich mit der Seite durch Abtippen an zufälligen Stellen (der volle Fingerabdruck steht hier erst danach)
    p1=$(( RANDOM % 27 + 1 )); p2=$(( RANDOM % 27 + 33 ))
    want="${fp:p1-1:5}${fp:p2-1:5}"
    got=$(upk_ask "Tippe von der Freigabe-Seite die Zeichen $p1–$((p1 + 4)) und $p2–$((p2 + 4)) des Fingerabdrucks ab (10 Zeichen):")
    got=${got//[[:space:]]/}; got=${got,,}
    if [ "$got" != "$want" ]; then rm -rf -- "${tmp:?}"; die "Die Zeichen stimmen nicht mit dem Fingerabdruck überein – nichts eingetragen. Die Antwort war unterwegs verändert oder vertippt (Webseite prüfen, neu: ghostnode freigabe passkey neu)."; fi
    echo "  ✔ Fingerabdruck stimmt: $(fg_show "$fp")"
    printf 'alg=%s\ncred=%s\nrp=%s\nbe=%s\n' "$alg" "$cred" "$rp" "$([ "$be" = True ] && echo 1 || echo 0)" > "${tmp:?}/k.conf"
    printf 'Update-Passkey (%s) – eingetragen %s\n' "$typ" "$(date '+%d.%m.%Y %H:%M')" > "${tmp:?}/k.txt"
    install -d -m 0700 -o root -g root "$UPK_DIR"; chmod 0700 "$UPK_DIR"
    install -m 0600 -o root -g root "${tmp:?}/k.pem" "$UPK_DIR/$fp.pem"
    install -m 0600 -o root -g root "${tmp:?}/k.conf" "$UPK_DIR/$fp.conf"
    install -m 0600 -o root -g root "${tmp:?}/k.txt" "$UPK_DIR/$fp.txt"
    rm -rf -- "${tmp:?}"
    logger -t ghostnode "Update-Passkey eingetragen: ${fp:0:16}…" 2>/dev/null || true
    ok "Update-Passkey eingetragen ($(upk_keys | wc -l) insgesamt). Freigaben ab jetzt auf https://$host (signierte Tags vom PC gehen weiter)."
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
upk_sperre() {   # ghostnode freigabe sperre [status|an|aus] – Update-Sperre (setzt der Agent bei Not-Aus selbst; nur root hebt sie auf)
    case "${1:-status}" in
        status) if [ -e "$UPK_LOCK" ]; then warn "Update-Sperre ist an: $(head -c 200 "$UPK_LOCK" | tr -d '\000-\037') – aufheben: ghostnode freigabe sperre aus"; else ok "Update-Sperre ist aus."; fi ;;
        an) install -d -m 0755 "$(dirname "$UPK_LOCK")"; printf '%s root\n' "$(date +%s)" > "$UPK_LOCK"; chmod 600 "$UPK_LOCK"; ok "Update-Sperre an – Update-Freigaben per Passkey sind gesperrt." ;;
        aus) rm -f -- "$UPK_LOCK"; logger -t ghostnode "Update-Sperre aufgehoben" 2>/dev/null || true; ok "Update-Sperre aus (solange die Webseite Not-Aus meldet, bleibt die Freigabe trotzdem gesperrt)." ;;
        *) die "Aufruf: ghostnode freigabe sperre [status|an|aus]" ;;
    esac
}
cmd_freigabe() {   # ghostnode freigabe [status] | geraete [liste] | geraet add <fp> | geraet entfernen <fp> | passkey [liste|neu|entfernen <fp>] | sperre [status|an|aus]   (--yes: ohne Rückfrage; passkey neu nie ohne Terminal)
    local sub=${ARGS[0]:-status} why n
    case "$sub" in
        status|--yes|-y)
            why=$(fg_dir_ok) || warn "Freigabe-Ordner: $why – RootAdmin-Aufträge nimmt der Agent so nicht an. Reparieren: chown -R root:root $FG_DIR; chmod 700 $FG_DIR; chmod 600 $FG_DIR/*"
            n=$(fg_keys | wc -l)
            if [ "$n" -gt 0 ]; then ok "$n Freigabe-Gerät(e) eingetragen ($FG_DIR) – normale Admins können „🔐 Freigabe anfragen“, RootAdmin-Aufträge brauchen eine Geräte-Freigabe."
            else ok "Keine Freigabe-Geräte – RootAdmin-Aufträge laufen ohne Geräte-Freigabe. Empfohlen: ghostnode freigabe geraet add <fingerabdruck>"; fi
            fg_list
            why=$(upk_dir_ok) || warn "Passkey-Ordner: $why – Update-Freigaben nimmt der Agent so nicht an."
            n=$(upk_keys | wc -l)
            if [ "$n" -gt 0 ]; then ok "$n Update-Passkey(s) eingetragen ($UPK_DIR) – Updates gehen zusätzlich per Passkey der Besitzerin (Zentrale → ⬆️ Update freigeben)."
            else ok "Kein Update-Passkey – Updates nur über signierte Tags/Commits (update-signers). Zweiter Weg: ghostnode freigabe passkey neu"; fi
            upk_list; upk_sperre status ;;
        geraete|geräte|liste|list) fg_list ;;
        passkey|passkeys)   # ⬆️ Update-Freigabe per Passkey der Besitzerin
            case "${ARGS[1]:-liste}" in
                liste|list) upk_list ;;
                neu|new) upk_neu ;;
                add|hinzufuegen|hinzufügen) die "Entfällt: Update-Passkeys entstehen nur noch auf der Freigabe-Seite – ghostnode freigabe passkey neu (Anmelde-Passkeys der Webseite zählen nie)." ;;
                entfernen|remove|del|rm) upk_del "${ARGS[2]:-}" ;;
                *) die "Aufruf: ghostnode freigabe passkey [liste] | neu | entfernen <fingerabdruck>" ;;
            esac ;;
        sperre) upk_sperre "${ARGS[1]:-status}" ;;   # ⬆️ Update-Sperre (Not-Aus gesehen) ansehen/aufheben
        geraet|gerät|device)
            case "${ARGS[1]:-liste}" in
                liste|list) fg_list ;;
                add|hinzufuegen|hinzufügen) fg_add "${ARGS[2]:-}" ;;
                entfernen|remove|del|rm) fg_del "${ARGS[2]:-}" ;;
                *) die "Aufruf: ghostnode freigabe geraet add|entfernen <fingerabdruck>" ;;
            esac ;;
        *) die "Aufruf: ghostnode freigabe [status] | geraete | geraet add <fingerabdruck> | geraet entfernen <fingerabdruck> | passkey [liste|neu|entfernen <fingerabdruck>] | sperre [status|an|aus]" ;;
    esac
}
# <<< gn-freigabe
