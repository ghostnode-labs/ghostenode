# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Modul gn-dienste: geladen von server/ghostnode-root.sh an fester Stelle (Reihenfolge = Dateiname).

# >>> gn-dienste (🧩 Zentrale → Dienste: Verwaltung von GhostSocials/Mastodon, GhostPictures/Pixelfed und 🔞 GhostStrip/Darkroom – Tests: tools/tests/dienste_root_test.sh)
# Eigene Umsetzung. Gelesen (nur zur Orientierung): docs.joinmastodon.org admin/tootctl (accounts modify/approve, cache clear, media remove),
# Mastodon v4.7.6 app/models/{account,user,user_role,domain_block}.rb, app/services/unblock_domain_service.rb; Pixelfed v0.15.2
# app/Console/Commands (user:unsuspend, media:gc, instance:actor), config/horizon.php (Namen der Warteschlangen).
# Ausnahme – angepasst übernommen (nicht nur gelesen): Fall „freigeben“ in DST_PXF_PHP aus Pixelfed v0.15.2
# AdminCuratedRegisterController::apiHandleApprove (AGPL-3.0-only, Herkunft + Copyright direkt am Fall; docs/third-party.md).
# Aufrufe (immer root, im Terminal oder vom Agent über den Auftrag „dienst“ – Block „gn-dienste-agent“ prüft dieselbe Liste):
#   ghostnode mastodon|pixelfed|darkroom zahlen                          Konten, Anträge, Warteschlange (nur lesen)
#   ghostnode … benutzer suche TEXT | antraege                           Konten suchen (höchstens 20) · offene Anträge (nur lesen)
#   ghostnode … benutzer rolle NAME admin|moderator|keine                Rolle (moderator nur Mastodon); nie Owner, nie das Notfall-Konto
#   ghostnode … benutzer sperren|entsperren|bestaetigen|freigeben NAME   Konto sperren/entsperren, E-Mail bestätigen, Antrag freigeben
#   ghostnode mastodon|pixelfed domain liste | sperren D | freigeben D   Domain-Sperren (Föderation) – nie im Darkroom
#   ghostnode … pflege cache | medien [TAGE]                             Zwischenspeicher neu · Medien aufräumen (Mastodon: TAGE 7–90)
#   ghostnode mastodon admin-abgleich | einstellen --registrierung=…     Rollen-/Admin-Abgleich mit der Webseite · Registrierung
# Schutz (fail closed): Namen/Domains/Zahlen streng geprüft, Werte gehen als einzelne Argumente bzw. Umgebung an tootctl/rails/php – nie durch
# eine Shell, nie Passwörter. Rollen, die der Abgleich der Webseite vergibt (RootAdmin → Admin, Rollen Moderator/Admin/Owner), werden hier nie
# entzogen (Hinweis statt Änderung); Mastodon-Owner und das Pixelfed-Notfall-Konto bleiben unberührt. Konten, die der Bann-/Zugangs-Abgleich
# gesperrt hat, werden hier nie entsperrt. 🔞 Darkroom: Admin nur für ein Konto, das über GhostNode verknüpft ist UND laut Webseite gerade durchs
# Tor darf (Liste von tools/darkroom-oidc.php = dr_deny_reason inkl. Verified 18+); ohne Verknüpfung oder ohne lesbare Liste keine Rolle.
# Bei Not-Aus im Darkroom nur lesen, sperren und Zwischenspeicher. Föderation/Domain-Sperren gibt es im Darkroom nicht.
dst_name_ok() {   # dst_name_ok DIENST NAME – lokaler Kontoname (Mastodon: A–Z a–z 0–9 _; Pixelfed: auch . -, nicht am Anfang)
    case "$1" in
        mastodon) [[ "${2:-}" =~ ^[A-Za-z0-9_]{1,30}$ ]] ;;
        pixelfed|darkroom) [[ "${2:-}" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,29}$ ]] ;;
        *) return 1 ;;
    esac
}
dst_query_ok() { [[ "${1:-}" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,29}$ ]]; }
dst_domain_ok() { [ "${#1}" -le 253 ] && [[ "${1:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; }
dst_days_ok() { [[ "${1:-}" =~ ^[1-9][0-9]?$ ]] && [ "$1" -ge 7 ] && [ "$1" -le 90 ]; }
dst_out() {   # Zeilen „GN| …“ der Rails-/PHP-Läufe ausgeben (ohne Steuerzeichen), Ergebnis „GNDST=…“ → DST_RES
    DST_RES=$(printf '%s\n' "$1" | sed -n 's/^GNDST=\([a-z:-]*\)[[:space:]]*$/\1/p' | tail -1)
    printf '%s\n' "$1" | sed -n 's/^GN| //p' | LC_ALL=C tr -d '\000-\010\013-\037\177' | head -n 60
    DST_RES=${DST_RES:-fehler}
}
dst_csv_keys() {   # dst_csv_keys DATEI SCHLÜSSEL → Komma-Liste (Schlüssel eines Objekts bzw. Einträge einer Liste; nur Ziffern/Domains)
    python3 -I -c 'import json,re,sys
try: d=json.load(open(sys.argv[1]))
except Exception: d={}
v=d.get(sys.argv[2], d) if isinstance(d, dict) and sys.argv[2] else d
v=list(v.keys()) if isinstance(v, dict) else v if isinstance(v, list) else []
print(",".join(str(x) for x in v if re.fullmatch(r"[0-9]{1,12}|[a-z0-9.-]{1,253}", str(x))))' "$1" "${2:-}" 2>/dev/null || true
}
dst_why() {   # Ergebnis → Text (Rückgabe 0 = ok/unverändert)
    case "$1" in
        ok) return 0 ;;
        same) echo "  (unverändert – war schon so)"; return 0 ;;
        nouser) echo "✖ Konto nicht gefunden (nur lokale Konten, genauer Name)." ;;
        fehler:owner) echo "✖ Owner-Konten bleiben unberührt (nur im Terminal von Mastodon selbst)." ;;
        fehler:rolle) echo "✖ Rollen Moderator (Position 10) / Admin (100) nicht eindeutig vorhanden – ghostnode mastodon farben prüfen." ;;
        fehler:verwaltet) echo "✖ Diese Rolle vergibt der Abgleich der Webseite (Rollen/Recht) – bitte dort ändern, sonst setzt der nächste Abgleich sie zurück." ;;
        fehler:superuser) echo "✖ RootAdmin der Webseite sind hier automatisch Admin (ghostnode sso admin-sync) – nicht herabgestuft. RootAdmin-Status auf dem Server ändern (ghostnode rootadmin)." ;;
        fehler:notfall) echo "✖ Das Notfall-Konto bleibt immer Admin und wird nie gesperrt." ;;
        fehler:admin) echo "✖ Konten mit Rolle (Moderator/Admin) werden nicht gesperrt – zuerst die Rolle entziehen." ;;
        fehler:bann) echo "✖ Dieses Konto hat der Bann-/Zugangs-Abgleich der Webseite gesperrt – entsperren nur über die Webseite (Bann/Recht)." ;;
        fehler:gesperrt) echo "✖ Gesperrte Konten bekommen keine Rolle." ;;
        fehler:verknuepfung) echo "✖ 🔞 Konto ist nicht über GhostID verknüpft – ob es durchs Tor darf (Verified 18+), lässt sich nicht prüfen: keine Rolle." ;;
        fehler:nurroot) echo "✖ 🔞 Darkroom-Admin sind nur Besitzerin, RootAdmin und das Notfall-Konto." ;;
        fehler:tor) echo "✖ 🔞 Das verknüpfte GhostID darf gerade nicht in den Darkroom (Recht/Verified 18+/Bann) – keine Rolle." ;;
        fehler:antrag) echo "✖ Kein offener Antrag mit bestätigter E-Mail unter diesem Namen." ;;
        fehler:eigen) echo "✖ Eigene Domains werden nie gesperrt." ;;
        *) echo "✖ Fehlgeschlagen ($1) – Protokoll des Dienstes prüfen." ;;
    esac
    return 1
}

# ---- Mastodon (Rails im laufenden Container: mstdn_rails_in; Werte nur als Umgebung -e GN_*=…)
DST_MSTDN_RB='op = ENV["GN_OP"].to_s; name = ENV["GN_NAME"].to_s
out = ->(s) { puts "GN| " + s.to_s.gsub(/[\x00-\x1f\x7f]/, "") }
fin = ->(s) { puts "GNDST=" + s; exit 0 }
csv = ->(k) { ENV[k].to_s.split(",").reject(&:empty?) }
oid = ->(u) { u ? Identity.find_by(user_id: u.id, provider: "openid_connect")&.uid.to_s : "" }
line = ->(a) { u = a.user; s = oid.(u)
  "@#{a.username} · ##{a.id} · #{u ? u.role.name.to_s.presence || "Mitglied" : "–"}#{a.suspended? ? " · gesperrt" : ""}#{u && !u.confirmed? ? " · E-Mail unbestätigt" : ""}#{u && !u.approved? ? " · wartet auf Freigabe" : ""}#{s.empty? ? " · nicht verknüpft" : " · GhostNode #" + s}" }
case op
when "zahlen"
  out.("Konten (lokal): #{User.count} · gesperrt: #{Account.local.where.not(suspended_at: nil).count} · warten auf Freigabe: #{User.where(approved: false).count} · E-Mail unbestätigt: #{User.where(confirmed_at: nil).count}")
  out.("Mit Rolle Moderator/Admin/Owner: #{User.joins(:role).where("user_roles.position >= 10").count}")
  begin
    require "sidekiq/api"; s = Sidekiq::Stats.new
    out.("Sidekiq: #{s.processes_size} Prozess(e) · wartend #{s.enqueued} · Wiederholung #{s.retry_size} · tot #{s.dead_size}")
  rescue => e
    out.("Sidekiq: nicht lesbar (#{e.class})")
  end
  fin.("ok")
when "suche"
  as = Account.local.where("accounts.username ILIKE ?", "%" + ActiveRecord::Base.sanitize_sql_like(name) + "%").order(:id).limit(20).to_a
  out.("Keine Treffer.") if as.empty?
  as.each { |a| out.(line.(a)) }; fin.("ok")
when "antraege"
  us = User.where(approved: false).includes(:account).order(:id).limit(50).to_a
  out.("Keine offenen Anträge.") if us.empty?
  us.each { |u| out.("@#{u.account&.username} · seit #{u.created_at&.strftime("%d.%m.%Y")} · E-Mail #{u.confirmed? ? "bestätigt" : "unbestätigt"}") }; fin.("ok")
when "rolle"
  a = Account.find_local(name); u = a&.user; fin.("nouser") if u.nil?
  fin.("fehler:owner") if u.role.position.to_i >= 1000
  want = ENV["GN_ROLE"].to_s; target = nil
  if want != "keine"
    rs = UserRole.where(position: want == "admin" ? 100 : 10).to_a
    fin.("fehler:rolle") unless rs.size == 1
    target = rs.first
  end
  fin.("fehler:verwaltet") if csv.("GN_MANAGED").include?(u.id.to_s)
  s = oid.(u)
  fin.("fehler:superuser") if !s.empty? && (ENV["GN_SU_UNKNOWN"] == "1" || csv.("GN_SUSUBS").include?(s)) && (target.nil? || target.position < 100)
  fin.("same") if (target.nil? && u.role_id.nil?) || (target && u.role_id == target.id)
  u.update!(role_id: target&.id); out.(line.(a)); fin.("ok")
when "sperren"
  a = Account.find_local(name); u = a&.user; fin.("nouser") if u.nil?
  fin.("fehler:admin") if u.role.position.to_i >= 10
  fin.("same") if a.suspended?
  a.suspend!(origin: :local); a.deletion_request&.destroy
  out.(line.(a.reload)); fin.("ok")
when "entsperren"
  a = Account.find_local(name); u = a&.user; fin.("nouser") if u.nil?
  fin.("fehler:bann") if csv.("GN_BANNED").include?(oid.(u))
  fin.("same") unless a.suspended?
  a.unsuspend!; out.(line.(a.reload)); fin.("ok")
when "domliste"
  out.("Domain-Sperren: #{DomainBlock.count} (die ersten 100)")
  DomainBlock.order(:domain).limit(100).each { |b| out.("#{b.domain} · #{b.severity}") }; fin.("ok")
when "domsperren"
  fin.("same") if DomainBlock.find_by(domain: name)
  b = DomainBlock.create!(domain: name, severity: :suspend, reject_media: true, reject_reports: true)
  DomainBlockWorker.perform_async(b.id); out.("#{name} · gesperrt (suspend)"); fin.("ok")
when "domfreigeben"
  b = DomainBlock.find_by(domain: name); fin.("same") if b.nil?
  UnblockDomainService.new.call(b); out.("#{name} · freigegeben"); fin.("ok")
else fin.("fehler:op") end'
dst_mstdn_rb() {   # dst_mstdn_rb OP [NAME] [GN_X=… …] → Ausgabe, Ergebnis in DST_RES
    local op=$1 name=${2:-} e=() kv out; shift 2 2>/dev/null || shift $#
    for kv in "$@"; do e+=(-e "$kv"); done
    out=$(mstdn_rails_in -e "GN_OP=$op" -e "GN_NAME=$name" ${e[@]+"${e[@]}"} web bin/rails runner "$DST_MSTDN_RB" </dev/null 2>>"$MSTDN_LOG") || true
    dst_out "$out"
}
dst_mstdn_banned() { [ -s "$MSTDN_SUSP_STATE" ] && dst_csv_keys "$MSTDN_SUSP_STATE" ""; return 0; }   # Konten, die der Bann-Abgleich gesperrt hat (sub)
dst_mstdn_managed() {   # Mastodon-Nutzer (id), deren Rolle der Rollen- oder Admin-Abgleich verwaltet
    local a b
    a=$([ -s "$MSTDN_ROLES_STATE" ] && dst_csv_keys "$MSTDN_ROLES_STATE" managed)
    b=$([ -s "$CONF_DIR/sso-admin-mastodon.json" ] && dst_csv_keys "$CONF_DIR/sso-admin-mastodon.json" managed)
    printf '%s' "${a}${a:+${b:+,}}${b}"
}
dst_su_env() {   # dst_su_env DIENST → GN_SUSUBS=… (RootAdmin-„sub“ mit dem Recht des Dienstes) oder GN_SU_UNKNOWN=1 (Webseite nicht erreichbar)
    local s
    if declare -F sso_subs sso_web_ok >/dev/null && sso_web_ok && s=$(sso_subs "$1"); then echo "GN_SUSUBS=$s"; else echo "GN_SU_UNKNOWN=1"; fi
}
dst_mastodon() {   # dst_mastodon UNTERBEFEHL … (ARGS ohne „--yes“)
    mstdn_installed || die "Mastodon ist hier nicht eingerichtet."
    mstdn_load
    local sub=${1:-} a=${2:-} b=${3:-} c=${4:-}
    case "$sub" in
        zahlen) dst_mstdn_rb zahlen ""; dst_why "$DST_RES" ;;
        benutzer)
            case "$a" in
                suche) dst_query_ok "$b" || die "Suche: 1–30 Zeichen (Buchstaben, Ziffern, _ . -)."; dst_mstdn_rb suche "$b"; dst_why "$DST_RES" ;;
                antraege|anträge) dst_mstdn_rb antraege ""; dst_why "$DST_RES" ;;
                rolle)
                    dst_name_ok mastodon "$b" || die "Ungültiger Kontoname."
                    case "$c" in admin|moderator|keine) ;; *) die "Rolle: admin|moderator|keine (Owner nie)." ;; esac
                    dst_mstdn_rb rolle "$b" "GN_ROLE=$c" "GN_MANAGED=$(dst_mstdn_managed)" "$(dst_su_env mastodon)"
                    dst_why "$DST_RES" && { mstdn_log_line "rolle @$b → $c"; ok "Mastodon: @$b Rolle $c"; } ;;
                sperren|entsperren)
                    dst_name_ok mastodon "$b" || die "Ungültiger Kontoname."
                    dst_mstdn_rb "$a" "$b" "GN_BANNED=$(dst_mstdn_banned)"
                    dst_why "$DST_RES" && { mstdn_log_line "$a @$b"; ok "Mastodon: @$b $a"; } ;;
                bestaetigen|bestätigen)
                    dst_name_ok mastodon "$b" || die "Ungültiger Kontoname."
                    mstdn_tootctl accounts modify "$b" --confirm </dev/null >>"$MSTDN_LOG" 2>&1 || die "Mastodon: E-Mail von @$b nicht bestätigt (Konto vorhanden? Protokoll: $MSTDN_LOG)."
                    mstdn_log_line "bestaetigen @$b"; ok "Mastodon: E-Mail von @$b bestätigt" ;;
                freigeben)
                    dst_name_ok mastodon "$b" || die "Ungültiger Kontoname."
                    mstdn_tootctl accounts approve "$b" </dev/null >>"$MSTDN_LOG" 2>&1 || die "Mastodon: Antrag von @$b nicht freigegeben (offener Antrag? Protokoll: $MSTDN_LOG)."
                    mstdn_log_line "freigeben @$b"; ok "Mastodon: Antrag von @$b freigegeben" ;;
                *) die "Aufruf: ghostnode mastodon benutzer suche TEXT|antraege|rolle NAME admin|moderator|keine|sperren|entsperren|bestaetigen|freigeben NAME" ;;
            esac ;;
        domain)
            case "$a" in
                liste) dst_mstdn_rb domliste ""; dst_why "$DST_RES" ;;
                sperren|freigeben)
                    dst_domain_ok "$b" || die "Ungültige Domain (nur Kleinbuchstaben, z. B. beispiel.org)."
                    dst_own_domain "$b" "$MSTDN_HOST" && { dst_why fehler:eigen; return 1; }
                    if [ "$a" = freigeben ] && [ -s "$MSTDN_IFTAS_STATE" ] && [[ ",$(dst_csv_keys "$MSTDN_IFTAS_STATE" managed)," == *",$b,"* ]]; then
                        die "$b steht auf der IFTAS-Sperrliste (automatisch) – freigeben nur, wenn die Liste aus ist (ghostnode mastodon sperrliste aus)."
                    fi
                    dst_mstdn_rb "dom$a" "$b"; dst_why "$DST_RES" && { mstdn_log_line "domain $a $b"; ok "Mastodon: $b $a"; } ;;
                *) die "Aufruf: ghostnode mastodon domain liste|sperren DOMAIN|freigeben DOMAIN" ;;
            esac ;;
        pflege)
            case "$a" in
                cache) mstdn_tootctl cache clear </dev/null >>"$MSTDN_LOG" 2>&1 || die "Mastodon: Zwischenspeicher nicht geleert (Protokoll: $MSTDN_LOG)."; ok "Mastodon: Zwischenspeicher geleert" ;;
                medien)
                    dst_days_ok "$b" || die "Medien: TAGE 7–90 (fremde, zwischengespeicherte Medien älter als TAGE)."
                    mstdn_tootctl media remove --days "$b" </dev/null >>"$MSTDN_LOG" 2>&1 || die "Mastodon: Medien nicht aufgeräumt (Protokoll: $MSTDN_LOG)."
                    ok "Mastodon: fremde Medien älter als $b Tage entfernt (eigene Medien bleiben)" ;;
                *) die "Aufruf: ghostnode mastodon pflege cache|medien TAGE" ;;
            esac ;;
        admin-abgleich) local rc=0; mstdn_roles_sync full || rc=1; mstdn_admin_sync || rc=1; return $rc ;;
        einstellen)
            local x w=""
            for x in "${@:2}"; do case "$x" in
                --registrierung=aus) w=zu ;; --registrierung=pruefung|--registrierung=prüfung) w=antrag ;; --registrierung=offen) w=offen ;;
                *) die "Aufruf: ghostnode mastodon einstellen --registrierung=aus|pruefung|offen (Grenzen für Beiträge/Profiltext sind in Mastodon fest eingebaut)" ;;
            esac; done
            [ -n "$w" ] || die "Aufruf: ghostnode mastodon einstellen --registrierung=aus|pruefung|offen"
            mstdn_register "$w" ;;
        *) die "Unbekannt: ghostnode mastodon $sub" ;;
    esac
}
mstdn_log_line() { ( umask 077; printf '%s dienste: %s\n' "$(date '+%F %T')" "$1" >> "$MSTDN_LOG" ) 2>/dev/null || true; }
dst_own_domain() {   # dst_own_domain DOMAIN HOST → 0, wenn DOMAIN eine eigene ist (Hauptdomain, Zweit-Domain, Dienst-Host oder Unter-/Oberdomain davon)
    local d=$1 h=${2:-} m z=""
    if [ -r "${ZD_CONF:-$CONF_DIR/zweitdomain.conf}" ]; then   # 🌐 Zweit-Domain (Block gn-zweitdomain, Format ZD_DOMAIN='…' von save_kv) – nur gelesen, nie geladen
        z=$(sed -n "s/^ZD_DOMAIN='\([a-z0-9.-]\{1,253\}\)'$/\1/p" "${ZD_CONF:-$CONF_DIR/zweitdomain.conf}" 2>/dev/null | tail -1)
    fi
    for m in "${DOMAIN:-}" "$z"; do
        [ -n "$m" ] && { [ "$d" = "$m" ] || [[ "$d" == *".$m" ]] || [[ "$m" == *".$d" ]]; } && return 0
    done
    [ -n "$h" ] && { [ "$d" = "$h" ] || [[ "$h" == *".$d" ]]; } && return 0
    return 1
}

# ---- Pixelfed + 🔞 Darkroom (gleicher Code; im Darkroom läuft alles in dr_run, also mit dessen Pfaden, Datenbank und Benutzer)
DST_PXF_PHP='$op = (string)getenv("GN_OP"); $name = (string)getenv("GN_NAME");
$out = function ($s) { echo "GN| ", preg_replace("/[\\x00-\\x1f\\x7f]/", "", (string)$s), PHP_EOL; };
$fin = function ($s) { echo PHP_EOL, "GNDST=", $s, PHP_EOL; exit(0); };
$csv = fn($k) => array_values(array_filter(explode(",", (string)getenv($k)), "strlen"));
$sub = function ($u) { $m = App\Models\UserOidcMapping::where("user_id", $u->id)->first(); return $m ? (string)$m->oidc_id : ""; };
$line = function ($u) use ($sub) { $s = $sub($u); return "@" . $u->username . " · #" . $u->id . " · " . ($u->is_admin ? "Admin" : "Mitglied") . ($u->status ? " · gesperrt (" . $u->status . ")" : "")
    . ($u->email_verified_at ? "" : " · E-Mail unbestätigt") . ($s !== "" ? " · GhostNode #" . $s : " · nicht verknüpft"); };
$U = App\Models\User::class; $DB = Illuminate\Support\Facades\DB::class;
$user = function () use ($U, $name, $fin) { $u = $U::where("username", $name)->first(); if (!$u) $fin("nouser"); return $u; };
switch ($op) {
case "zahlen":
    $out("Konten: " . $U::count() . " · Admins: " . $U::where("is_admin", true)->count() . " · gesperrt: " . $U::whereNotNull("status")->count() . " · E-Mail unbestätigt: " . $U::whereNull("email_verified_at")->count());
    try { $out("Anträge offen: " . App\Models\CuratedRegister::where("is_closed", false)->count()); } catch (Throwable $e) {}
    $q = []; foreach (["high", "inbox", "pushnotify", "follow", "default", "shared", "feed", "story", "groups", "deliver", "mmo", "low", "delete", "adelete", "move", "intbg"] as $n) { try { $c = (int)Illuminate\Support\Facades\Queue::size($n); if ($c > 0) $q[] = $n . " " . $c; } catch (Throwable $e) {} }
    $f = 0; try { $f = $DB::table("failed_jobs")->count(); } catch (Throwable $e) {}
    $out("Warteschlange: " . ($q ? implode(", ", $q) : "leer") . " · fehlgeschlagene Jobs: " . $f);
    $fin("ok");
case "suche":
    $l = $U::where("username", "like", "%" . addcslashes($name, "%_\\") . "%")->orderBy("id")->limit(20)->get();
    if (!count($l)) $out("Keine Treffer.");
    foreach ($l as $u) $out($line($u));
    $fin("ok");
case "antraege":
    $l = App\Models\CuratedRegister::where("is_closed", false)->orderBy("id")->limit(50)->get();
    if (!count($l)) $out("Keine offenen Anträge.");
    foreach ($l as $r) $out("@" . $r->username . " · seit " . ($r->created_at ? $r->created_at->format("d.m.Y") : "?") . " · E-Mail " . ($r->email_verified_at ? "bestätigt" : "unbestätigt"));
    $fin("ok");
case "rolle":
    $u = $user(); $want = (string)getenv("GN_ROLE"); $s = $sub($u);
    if ($want === "keine") {
        if ($u->username === (string)getenv("GN_KEEP")) $fin("fehler:notfall");
        if (!$u->is_admin) $fin("same");
        if (in_array((string)$u->id, $csv("GN_MANAGED"), true)) $fin("fehler:verwaltet");
        if ($s !== "" && (getenv("GN_SU_UNKNOWN") === "1" || in_array($s, $csv("GN_SUSUBS"), true))) $fin("fehler:superuser");
        $u->is_admin = false; $u->save(); $out($line($u)); $fin("ok");
    }
    if ($u->status !== null) $fin("fehler:gesperrt");
    if (getenv("GN_STRIKT") === "1" && $u->username !== (string)getenv("GN_KEEP") && ($s === "" || !in_array($s, $csv("GN_ROOTS"), true))) $fin("fehler:nurroot");
    if (getenv("GN_GATE") === "1") {   // 🔞 nur, wer laut Webseite gerade durchs Tor darf (Verified 18+ …) – über die OIDC-Zuordnung, nie den Namen
        if ($s === "") $fin("fehler:verknuepfung");
        if (!in_array($s, $csv("GN_ALLOWED"), true) || in_array($s, $csv("GN_BLOCKED"), true)) $fin("fehler:tor");
    }
    if ($u->is_admin) $fin("same");
    $u->is_admin = true; $u->save(); $out($line($u)); $fin("ok");
case "sperren":
    $u = $user();
    if ($u->username === (string)getenv("GN_KEEP")) $fin("fehler:notfall");
    if ($u->is_admin) $fin("fehler:admin");
    if ($u->status === "suspended") $fin("same");
    $u->status = "suspended"; $u->remember_token = Illuminate\Support\Str::random(60); $u->save();
    if ($u->profile) { $u->profile->status = "suspended"; $u->profile->save(); }
    $DB::table("sessions")->where("user_id", $u->id)->delete();
    $t = $DB::table("oauth_access_tokens")->where("user_id", $u->id)->pluck("id")->all();
    $DB::table("oauth_refresh_tokens")->whereIn("access_token_id", $t)->delete(); $DB::table("oauth_access_tokens")->where("user_id", $u->id)->delete();
    $out($line($u)); $fin("ok");
case "entsperren":
    $u = $user(); $s = $sub($u);
    if (in_array((string)$u->id, $csv("GN_MINE"), true)) $fin("fehler:bann");
    if (getenv("GN_GATE") === "1" && $s !== "" && in_array($s, $csv("GN_BLOCKED"), true)) $fin("fehler:bann");
    if ($u->status !== "suspended") $fin("same");
    $u->status = null; $u->save(); if ($u->profile) { $u->profile->status = null; $u->profile->save(); }
    $out($line($u)); $fin("ok");
case "bestaetigen":
    $u = $user(); if ($u->email_verified_at) $fin("same");
    $u->email_verified_at = now(); $u->save(); $out($line($u)); $fin("ok");
case "freigeben":
    // Angepasst übernommen aus Pixelfed v0.15.2 (Commit b19607f1315b45aead25bc827c5e691a62317894),
    // app/Http/Controllers/AdminCuratedRegisterController.php, apiHandleApprove() – https://github.com/pixelfed/pixelfed
    // Copyright (C) Pixelfed-Projekt und Beitragende (die Quelldatei nennt keinen eigenen Inhaber) · SPDX-License-Identifier: AGPL-3.0-only
    // Geändert: Antrag per Kontoname statt ID, Fehler als GNDST-Rückgabe statt abort/HTTP, Mailfehler nur als Hinweis. Liste: docs/third-party.md
    $r = App\Models\CuratedRegister::where("username", $name)->where("is_closed", false)->whereNotNull("email_verified_at")->first();
    if (!$r) $fin("fehler:antrag");
    $r->is_approved = true; $r->is_closed = true; $r->action_taken_at = now(); $r->save();
    if (!$U::withTrashed()->whereEmail($r->email)->exists()) {
        $U::create(["name" => $r->username, "username" => $r->username, "email" => $r->email, "password" => $r->password, "app_register_ip" => $r->ip_address, "email_verified_at" => now(), "register_source" => "cur_onboarding"]);
        try { Illuminate\Support\Facades\Mail::to($r->email)->send(new App\Mail\CuratedRegisterAcceptUser($r)); } catch (Throwable $e) { $out("Hinweis: Bestätigungsmail nicht versendet (" . get_class($e) . ")."); }
    }
    $out("@" . $r->username . " · freigegeben"); $fin("ok");
case "domliste":
    $out("Gesperrte Domains: " . App\Models\Instance::where("banned", true)->count() . " · stumm (unlisted): " . App\Models\Instance::where("unlisted", true)->count() . " (die ersten 100)");
    foreach (App\Models\Instance::where("banned", true)->orderBy("domain")->limit(100)->get() as $i) $out($i->domain . " · gesperrt");
    $fin("ok");
case "domsperren":
    $i = App\Models\Instance::where("domain", $name)->first();
    if ($i && $i->banned) $fin("same");
    if (!$i) { $i = new App\Models\Instance; $i->domain = $name; $i->manually_added = true; }
    $i->banned = true; $i->save(); App\Services\InstanceService::refresh(); $out($name . " · gesperrt"); $fin("ok");
case "domfreigeben":
    $i = App\Models\Instance::where("domain", $name)->first();
    if (!$i || (!$i->banned && !$i->unlisted)) $fin("same");
    $i->banned = false; $i->unlisted = false; $i->save(); App\Services\InstanceService::refresh(); $out($name . " · freigegeben"); $fin("ok");
}
$fin("fehler:op");'
dst_pxf_php() {   # dst_pxf_php OP NAME [GN_X=… …] → Ausgabe, Ergebnis in DST_RES
    local op=$1 name=${2:-} out; shift 2 2>/dev/null || shift $#
    out=$(pxf_php_boot "$DST_PXF_PHP" "GN_OP=$op" "GN_NAME=$name" "$@" 2>>"$PXF_LOG") || true
    dst_out "$out"
}
dst_pxf_gate_env() {   # 🔞 Darkroom: Tor-Liste der Webseite (erlaubt/gesperrt) – ohne lesbare Liste Abbruch (fail closed)
    [ "$PXF_ID" = darkroom ] || { echo "GN_GATE=0"; return 0; }
    local l
    l=$(pxf_liste) || return 1
    printf 'GN_GATE=1\nGN_ALLOWED=%s\nGN_BLOCKED=%s\n' "$(sed -n 1p <<<"$l")" "$(sed -n 2p <<<"$l")"
}
dst_darkroom_roots() {   # 🔞 wer im Darkroom Admin sein darf: RootAdmin + Besitzerin (dazu das Notfall-Konto) – nicht ermittelbar → Rückgabe 1
    local l s
    l=$(pxf_liste) || return 1
    declare -F sso_subs sso_web_ok >/dev/null && sso_web_ok && s=$(sso_subs "$PXF_ID") || return 1
    echo "GN_STRIKT=1"; echo "GN_ROOTS=$s,$(sed -n 3p <<<"$l")"
}
dst_pxf_log() { ( umask 077; printf '%s dienste: %s\n' "$(date '+%F %T')" "$1" >> "$PXF_LOG" ) 2>/dev/null || true; }
dst_pixelfed() {   # dst_pixelfed UNTERBEFEHL … – läuft mit den Werten von Pixelfed bzw. (dr_run) des Darkrooms
    pxf_installed || die "$PXF_LABEL ist hier nicht eingerichtet."
    pxf_load
    [ -f "$PXF_DIR/artisan" ] || die "$PXF_LABEL ist nicht vollständig eingerichtet – zuerst: ghostnode $PXF_CMD install"
    local sub=${1:-} a=${2:-} b=${3:-} c=${4:-} env=() x
    if [ "$PXF_ID" = darkroom ] && [ -f "$PXF_HOME/panik-down" ]; then   # Not-Aus: nur lesen, sperren, Zwischenspeicher
        case "$sub $a" in "zahlen "|"benutzer suche"|"benutzer antraege"|"benutzer sperren"|"pflege cache") ;; *) die "🔞 Darkroom: Not-Aus ist an – nur zahlen, suche, antraege, sperren und pflege cache." ;; esac
    fi
    case "$sub" in
        zahlen) dst_pxf_php zahlen ""; dst_why "$DST_RES" ;;
        benutzer)
            case "$a" in
                suche) dst_query_ok "$b" || die "Suche: 1–30 Zeichen (Buchstaben, Ziffern, _ . -)."; dst_pxf_php suche "$b"; dst_why "$DST_RES" ;;
                antraege|anträge) dst_pxf_php antraege ""; dst_why "$DST_RES" ;;
                rolle)
                    dst_name_ok "$PXF_ID" "$b" || die "Ungültiger Kontoname."
                    case "$c" in admin|keine) ;; moderator) die "$PXF_LABEL kennt keine Moderator-Rolle – nur admin oder keine." ;; *) die "Rolle: admin|keine." ;; esac
                    if [ "$c" = admin ]; then
                        mapfile -t env < <(dst_pxf_gate_env) || true
                        [ "${#env[@]}" -gt 0 ] || die "🔞 Darkroom: Tor-Liste der Webseite nicht lesbar – keine Rolle vergeben (fail closed)."
                        [ "$PXF_ID" != darkroom ] || [[ " ${env[*]} " == *" GN_GATE=1 "* ]] || die "🔞 Darkroom: Tor-Liste der Webseite nicht lesbar – keine Rolle vergeben (fail closed)."
                        if [ "$PXF_ID" = darkroom ]; then
                            mapfile -t -O "${#env[@]}" env < <(dst_darkroom_roots) || true
                            [[ " ${env[*]} " == *" GN_STRIKT=1 "* ]] || die "🔞 Darkroom: RootAdmin-Liste nicht lesbar – keine Rolle vergeben (fail closed)."
                        fi
                    else
                        env=("GN_MANAGED=$([ -s "$CONF_DIR/sso-admin-$PXF_ID.json" ] && dst_csv_keys "$CONF_DIR/sso-admin-$PXF_ID.json" managed)" "$(dst_su_env "$PXF_ID")")
                    fi
                    dst_pxf_php rolle "$b" "GN_ROLE=$c" "GN_KEEP=$PXF_ADMIN_NAME" "${env[@]}"
                    dst_why "$DST_RES" && { dst_pxf_log "rolle @$b → $c"; ok "$PXF_LABEL: @$b Rolle $c"; } ;;
                sperren|entsperren|bestaetigen|bestätigen|freigeben)
                    x=$a; [ "$x" = bestätigen ] && x=bestaetigen
                    dst_name_ok "$PXF_ID" "$b" || die "Ungültiger Kontoname."
                    env=("GN_KEEP=$PXF_ADMIN_NAME" "GN_MINE=$( [ -s "$PXF_HOME/sync.json" ] && dst_csv_keys "$PXF_HOME/sync.json" "")")
                    if [ "$x" = entsperren ] && [ "$PXF_ID" = darkroom ]; then
                        mapfile -t -O "${#env[@]}" env < <(dst_pxf_gate_env) || true
                        [[ " ${env[*]} " == *" GN_GATE=1 "* ]] || die "🔞 Darkroom: Tor-Liste der Webseite nicht lesbar – nicht entsperrt (fail closed)."
                    fi
                    dst_pxf_php "$x" "$b" "${env[@]}"
                    dst_why "$DST_RES" && { dst_pxf_log "$x @$b"; ok "$PXF_LABEL: @$b $x"; } ;;
                *) die "Aufruf: ghostnode $PXF_CMD benutzer suche TEXT|antraege|rolle NAME admin|keine|sperren|entsperren|bestaetigen|freigeben NAME" ;;
            esac ;;
        domain)
            [ "$PXF_ID" = darkroom ] && die "🔞 Darkroom: Föderation ist immer aus – keine Domain-Sperren."
            case "$a" in
                liste) dst_pxf_php domliste ""; dst_why "$DST_RES" ;;
                sperren|freigeben)
                    dst_domain_ok "$b" || die "Ungültige Domain (nur Kleinbuchstaben, z. B. beispiel.org)."
                    dst_own_domain "$b" "${PXF_HOST:-}" && { dst_why fehler:eigen; return 1; }
                    if [ "$a" = freigeben ] && [[ ",$(dst_csv_keys "$PXF_HOME/iftas.json" managed)," == *",$b,"* ]]; then
                        die "$b steht auf der IFTAS-Sperrliste (automatisch, solange die Föderation an ist) – nicht freigegeben."
                    fi
                    dst_pxf_php "dom$a" "$b"; dst_why "$DST_RES" && { dst_pxf_log "domain $a $b"; ok "$PXF_LABEL: $b $a"; } ;;
                *) die "Aufruf: ghostnode $PXF_CMD domain liste|sperren DOMAIN|freigeben DOMAIN" ;;
            esac ;;
        pflege)
            case "$a" in
                cache)
                    pxf_caches || die "$PXF_LABEL: Zwischenspeicher nicht neu erzeugt (Protokoll: $PXF_LOG)."
                    pxf_actor   # „optimize:clear“ löscht den Instanz-Akteur – bei Föderation an sofort neu + lokal abgerufen (nie Darkroom)
                    pxf_log pxf_artisan horizon:terminate --no-interaction || true
                    ok "$PXF_LABEL: Zwischenspeicher neu erzeugt" ;;
                medien)
                    [ -z "$b" ] || die "$PXF_LABEL: pflege medien ohne Tage (räumt nicht verwendete Uploads älter als 2 Stunden auf, je Lauf höchstens 500)."
                    pxf_log pxf_artisan media:gc --no-interaction || die "$PXF_LABEL: Medien nicht aufgeräumt (Protokoll: $PXF_LOG)."
                    ok "$PXF_LABEL: nicht verwendete Uploads aufgeräumt (media:gc)" ;;
                *) die "Aufruf: ghostnode $PXF_CMD pflege cache|medien" ;;
            esac ;;
        *) die "Unbekannt: ghostnode $PXF_CMD $sub" ;;
    esac
}
dst_cmd() {   # dst_cmd DIENST UNTERBEFEHL … (aus cmd_mastodon/cmd_pixelfed/cmd_darkroom; Darkroom bereits in dr_run)
    local svc=$1 a args=(); shift
    for a in "$@"; do case "$a" in --yes|-y) ;; *) args+=("$a") ;; esac; done
    case "$svc" in
        mastodon) dst_mastodon ${args[@]+"${args[@]}"} ;;
        pixelfed) dst_pixelfed ${args[@]+"${args[@]}"} ;;
        darkroom) [ "${PXF_ID:-}" = darkroom ] || die "Darkroom nur über dr_run."; dst_pixelfed ${args[@]+"${args[@]}"} ;;
        *) die "Unbekannter Dienst." ;;
    esac
}
# <<< gn-dienste
