# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-ssh: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-ssh (SSH-Schlüssel für root, Passwort-Anmeldung sperren/entsperren, Agent-2FA – ghostnode sshkey / agent-2fa)
# ---------------------------------------------------------------- SSH-Schlüssel (Anmeldung ohne Passwort)
# ghostnode sshkey [status|add|list|remove N|lock|unlock] – Schlüssel für root verwalten, Passwort-Anmeldung sicher abschalten.
# „lock“ schreibt /etc/ssh/sshd_config.d/00-ghostnode.conf (gewinnt vor 50-cloud-init.conf), prüft mit sshd -t und
# stellt nach 120 s automatisch wieder auf Passwort zurück, wenn die Schlüssel-Anmeldung nicht bestätigt wird.
SSH_DROPIN=/etc/ssh/sshd_config.d/00-ghostnode.conf
SSH_AK=/root/.ssh/authorized_keys
ssh_valid_key() { [[ "$1" =~ ^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com)\ [A-Za-z0-9+/=]{40,}(\ .{0,200})?$ ]]; }
ssh_keys() { [ -f "$SSH_AK" ] && grep -E '^(ssh-|ecdsa-|sk-)' "$SSH_AK" || true; }
ssh_reload() {   # 1 = Konfiguration ungültig, 2 = Dienst ließ sich nicht neu laden
    mkdir -p /run/sshd
    local err; err=$(sshd -t 2>&1) || { printf '%s\n' "$err" >&2; return 1; }   # nie eine feste Datei in /tmp (Link-Angriff anderer Benutzer)
    systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || service ssh reload >/dev/null 2>&1 || service sshd reload >/dev/null 2>&1 \
        || { local p; p=$(pgrep -o -x sshd || true); [ -n "$p" ] && kill -HUP "$p"; } || return 2
}
ssh_opt() { { sshd -T 2>/dev/null || true; } | awk -v k="$1" '$1==k{print $2}' || true; }
ssh_pw_state() { local v; v=$(ssh_opt passwordauthentication); echo "${v:-unbekannt}"; }
cmd_sshkey() {
    command -v sshd >/dev/null || die "OpenSSH-Server (sshd) nicht gefunden."
    local sub=${ARGS[0]:-status} n k line
    case "$sub" in
        status|"")
            step "SSH-Anmeldung"
            n=$(ssh_keys | wc -l)
            echo "  Schlüssel für root:        $n  (ghostnode sshkey list)"
            echo "  Passwort-Anmeldung:        $(ssh_pw_state)"
            echo "  Root-Anmeldung:            $(ssh_opt permitrootlogin)"
            if [ -f "$SSH_DROPIN" ]; then echo "  Einstellung von ghostnode: $SSH_DROPIN"; fi
            if [ "$n" -eq 0 ]; then echo "  → zuerst einen Schlüssel hinzufügen: ghostnode sshkey add"
            elif [ "$(ssh_pw_state)" != no ]; then echo "  → Passwort abschalten: ghostnode sshkey lock"; fi
            ;;
        add)
            mkdir -p /root/.ssh && chmod 700 /root/.ssh; touch "$SSH_AK"; chmod 600 "$SSH_AK"
            k=${ARGS[1]:-}
            if [ -z "$k" ]; then
                [ -t 0 ] || die "Aufruf: ghostnode sshkey add 'ssh-ed25519 AAAA… name'"
                echo "  Öffentlichen Schlüssel einfügen (PuTTYgen: Feld „Public key for pasting into OpenSSH authorized_keys file“, beginnt mit ssh-ed25519 …)."
                echo "  ${c_warn:-}Niemals den privaten Schlüssel (.ppk) einfügen!${c_0:-}"
                read -r -p "  Schlüssel: " k
            else k="${ARGS[*]:1}"; fi
            k=$(printf '%s' "$k" | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')
            case "$k" in *"PRIVATE KEY"*|PuTTY-User-Key-File*) die "Das ist ein PRIVATER Schlüssel – der bleibt auf deinem PC. Bitte den öffentlichen (ssh-ed25519 …) einfügen." ;; esac
            ssh_valid_key "$k" || die "Das sieht nicht nach einem öffentlichen SSH-Schlüssel aus (erwartet: ssh-ed25519 AAAA… [Name])."
            if grep -qF "$(printf '%s' "$k" | awk '{print $2}')" "$SSH_AK" 2>/dev/null; then ok "Schlüssel ist schon eingetragen."; return 0; fi
            printf '%s\n' "$k" >> "$SSH_AK"
            ok "Schlüssel hinzugefügt ($(printf '%s' "$k" | awk '{print $1, $3}')). Jetzt in PuTTY: Connection → SSH → Auth → Credentials → .ppk wählen, Sitzung speichern, in einem NEUEN Fenster testen."
            echo "  Klappt es: ghostnode sshkey lock"
            ;;
        list)
            n=0
            while IFS= read -r line; do n=$((n+1)); echo "  $n) $(printf '%s' "$line" | awk '{print $1}') …$(printf '%s' "$line" | awk '{print substr($2, length($2)-11)}')  $(printf '%s' "$line" | cut -d' ' -f3-)"; done < <(ssh_keys)
            if [ "$n" -eq 0 ]; then echo "  (keine Schlüssel – ghostnode sshkey add)"; fi
            ;;
        remove|rm)
            n=${ARGS[1]:-}; [[ "$n" =~ ^[0-9]+$ ]] || die "Aufruf: ghostnode sshkey remove NUMMER (siehe ghostnode sshkey list)"
            line=$(ssh_keys | sed -n "${n}p"); [ -n "$line" ] || die "Kein Schlüssel Nr. $n."
            if [ "$(ssh_keys | wc -l)" -le 1 ] && [ "$(ssh_pw_state)" = no ]; then die "Das ist der letzte Schlüssel und die Passwort-Anmeldung ist aus – du würdest dich aussperren. Erst: ghostnode sshkey unlock"; fi
            cp -a "$SSH_AK" "$SSH_AK.bak-$(date +%Y%m%d-%H%M%S)"
            grep -vxF "$line" "$SSH_AK" > "$SSH_AK.tmp" || true; mv "$SSH_AK.tmp" "$SSH_AK"; chmod 600 "$SSH_AK"
            ok "Schlüssel Nr. $n entfernt (Sicherung: $SSH_AK.bak-…)."
            ;;
        lock)
            [ "$(ssh_keys | wc -l)" -gt 0 ] || die "Noch kein Schlüssel eingetragen – erst: ghostnode sshkey add"
            step "Passwort-Anmeldung abschalten"
            echo "  ${c_warn:-}Lass DIESES Fenster offen!${c_0:-} Teste gleich in einem NEUEN PuTTY-Fenster die Anmeldung mit Schlüssel."
            mkdir -p /etc/ssh/sshd_config.d
            grep -qE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config.d/' /etc/ssh/sshd_config || sed -i '1i Include /etc/ssh/sshd_config.d/*.conf' /etc/ssh/sshd_config
            local had=0; [ -f "$SSH_DROPIN" ] && { cp -a "$SSH_DROPIN" "$SSH_DROPIN.prev"; had=1; }
            cat > "$SSH_DROPIN" <<'CONF'
# von „ghostnode sshkey lock“ – Anmeldung nur mit Schlüssel (rückgängig: ghostnode sshkey unlock)
PubkeyAuthentication yes
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
CONF
            chmod 644 "$SSH_DROPIN"
            local rc=0; ssh_reload || rc=$?
            if [ "$rc" != 0 ]; then rm -f "$SSH_DROPIN"; if [ "$had" = 1 ]; then mv "$SSH_DROPIN.prev" "$SSH_DROPIN"; fi; ssh_reload || true
                if [ "$rc" = 1 ]; then die "sshd-Konfiguration ungültig – nichts geändert."; else die "Der SSH-Dienst ließ sich nicht neu laden – nichts geändert."; fi; fi
            if [ "$(ssh_pw_state)" != no ]; then warn "sshd meldet weiterhin Passwort-Anmeldung = $(ssh_pw_state) – eine andere Datei überschreibt die Einstellung (grep -ri PasswordAuthentication /etc/ssh)."; fi
            ok "Passwort-Anmeldung ist aus."
            if [ "$YES" != 1 ] && [ -t 0 ]; then
                local a=''
                echo "  Jetzt in einem NEUEN Fenster mit Schlüssel anmelden. Klappt es, hier „ok“ eintippen (120 s Zeit, sonst wird zurückgestellt)."
                read -r -t 120 -p "  Anmeldung mit Schlüssel klappt? " a || true
                if [ "$a" != ok ]; then
                    rm -f "$SSH_DROPIN"; [ "$had" = 1 ] && mv "$SSH_DROPIN.prev" "$SSH_DROPIN"; ssh_reload || true
                    warn "Nicht bestätigt – Passwort-Anmeldung ist WIEDER AN. Schlüssel in PuTTY prüfen und erneut: ghostnode sshkey lock"; return 1
                fi
            fi
            rm -f "$SSH_DROPIN.prev"
            ok "Fertig: Anmeldung nur noch mit Schlüssel. Sicherheitskopie der .ppk aufheben! Notfall: Konsole beim Hoster → ghostnode sshkey unlock"
            ;;
        unlock)
            rm -f "$SSH_DROPIN" "$SSH_DROPIN.prev"; ssh_reload || die "SSH-Dienst ließ sich nicht neu laden (systemctl reload ssh)."
            ok "Passwort-Anmeldung ist wieder erlaubt (sofern keine andere Datei sie verbietet): $(ssh_pw_state)"
            ;;
        *) die "Aufruf: ghostnode sshkey [status|add|list|remove N|lock|unlock]" ;;
    esac
}
cmd_agent_2fa() {   # ghostnode agent-2fa [status|neu|reset|aus] – Server-Code (TOTP) für normale Admins; Superuser brauchen keinen (Besitzerin, 2026-12-05)
    local key=$CONF_DIR/agent-otp.key sub=${ARGS[0]:-} secret uri code
    [ -n "$sub" ] || { [ -f "$key" ] && sub=status || sub=neu; }
    case "$sub" in
        status)
            if [ -f "$key" ]; then ok "Server-Code ist eingerichtet ($key, nur root). Neu: ghostnode agent-2fa reset"
            else ok "Server-Code ist aus – normale Admins (kein Superuser) können keine Server-Aufträge geben. Einschalten: ghostnode agent-2fa neu"; fi ;;
        neu|new|einrichten|reset)
            [ -t 0 ] || die "Bitte direkt im Terminal ausführen (Eingabe nötig)."
            [ -f "$key" ] && [ "$sub" != reset ] && die "Schon eingerichtet – einen neuen Schlüssel gibt es mit: ghostnode agent-2fa reset"
            secret=$(python3 -c 'import base64,os; print(base64.b32encode(os.urandom(20)).decode().rstrip("="))')
            uri="otpauth://totp/GhostNode%20Server:$(hostname -s 2>/dev/null || echo server)?secret=$secret&issuer=GhostNode%20Server&digits=6&period=30"
            echo "In der Authenticator-App einen NEUEN Eintrag „GhostNode Server“ anlegen (nicht derselbe wie für die Webseite):"
            # Geheimnis nie auf der Kommandozeile (für alle Benutzer in /proc/*/cmdline lesbar) – qrencode liest stdin, Python die Umgebung
            if command -v qrencode >/dev/null 2>&1; then printf '%s' "$uri" | qrencode -t ANSIUTF8; else echo "  Schlüssel (von Hand eintippen): $secret"; echo "  (QR-Code: apt-get install qrencode, dann erneut)"; fi
            read -r -p "  6-stelligen Code aus der App zur Probe: " code
            if ! GN_OTP_SECRET=$secret GN_OTP_CODE=$code python3 - <<'PY'
import base64, hmac, hashlib, os, struct, sys, time
k = os.environ['GN_OTP_SECRET']; s = base64.b32decode(k + '=' * (-len(k) % 8)); c = os.environ.get('GN_OTP_CODE', '').strip(); now = int(time.time()) // 30
def t(step):
    h = hmac.new(s, struct.pack('>Q', step), hashlib.sha1).digest(); o = h[19] & 15
    return '%06d' % ((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000)
sys.exit(0 if any(hmac.compare_digest(t(now + d), c) for d in (-1, 0, 1)) else 1)
PY
            then die "Code stimmt nicht – nichts gespeichert. Uhrzeit von Handy und Server prüfen und erneut versuchen."; fi
            ( umask 077; printf '%s\n' "$secret" > "$key.tmp" ); chown root:root "$key.tmp"; chmod 600 "$key.tmp"; mv -f "$key.tmp" "$key"
            rm -f "$CONF_DIR/.agent-otp-last"
            ok "Server-Code eingerichtet. Normale Admins (kein Superuser) geben im Admin-Bereich → 🖥 Server je Auftrag den Code aus „GhostNode Server“ ein; Superuser brauchen keinen." ;;
        aus|off|entfernen)
            rm -f "$key" "$CONF_DIR/.agent-otp-last"
            ok "Server-Code ausgeschaltet – Server-Aufträge aus dem Admin-Bereich geben jetzt nur noch Superuser (ghostnode superuser @name)." ;;
        *) die "Aufruf: ghostnode agent-2fa [status|neu|reset|aus]" ;;
    esac
}
# <<< gn-ssh
