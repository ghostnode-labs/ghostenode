# GhostNode – Mastodon-Rollen einrichten (wiederholbar). Ändert NUR Farbe + „Abzeichen anzeigen“ bestehender Rollen;
# Rechte bestehender Rollen bleiben unverändert. Neue Rollen (Creator, VIP, Bot) bekommen KEINE Verwaltungsrechte.
# Aufruf: bin/rails runner /tmp/rollen.rb   (Mastodon 4.x, Modell UserRole: name, color, position, permissions, highlighted)
PLAN = [
  # name,        farbe,     position (nur für neue), suchen nach (bestehende Namen, Groß/klein egal)
  ['Owner',     '#7c3aed', nil, %w[owner besitzerin inhaberin]],
  ['Admin',     '#dc2626', nil, %w[admin administrator]],
  ['Security',  '#991b1b', 40,  %w[security sicherheit]],
  ['Moderator', '#16a34a', nil, %w[moderator mod]],
  ['Creator',   '#2563eb', 30,  %w[creator]],
  ['Partner',   '#db2777', 25,  %w[partner]],
  ['DJ',        '#ea580c', 22,  %w[dj]],
  ['VIP',       '#eab308', 20,  %w[vip]],
  ['Supporter', '#059669', 15,  %w[supporter unterstützer]],
  ['Bot',       '#64748b', 10,  %w[bot]],
]
PLAN.each do |name, color, pos, aliases|
  role = UserRole.where.not(id: UserRole::EVERYONE_ROLE_ID).detect { |r| aliases.include?(r.name.to_s.downcase) }
  if role.nil?
    next if pos.nil?   # Owner/Admin/Moderator nicht neu anlegen, wenn es sie nicht gibt
    role = UserRole.new(name: name, position: pos, permissions: 0)
    neu = true
  end
  role.color = color
  role.highlighted = true
  role.save!
  printf("%-10s %-8s Abzeichen an  %s\n", role.name, color, neu ? '(neu angelegt, ohne Rechte)' : '(Farbe/Abzeichen geändert, Rechte unverändert)')
end
puts
puts 'Alle Rollen:'
UserRole.where.not(id: UserRole::EVERYONE_ROLE_ID).order(position: :desc).each do |r|
  printf("  %-12s Pos %-5d Farbe %-8s Abzeichen %-4s Personen %d\n", r.name, r.position, r.color.presence || '-', r.highlighted ? 'an' : 'aus', r.users.count)
end

# ---- Abzeichen sichtbar machen (eigener, markierter Abschnitt im „Eigenen CSS“; alles außerhalb von „ghostnode-rollen“ bleibt unverändert).
# Mastodon 5 färbt Rollen-Schilder nicht selbst und zeigt Rollen nicht an Beiträgen. Stabile Merkmale im HTML (live geprüft 2026-12-07):
#   Rollen-Schild:   [data-account-role-id="<Rollen-ID>"]   (Profilkopf)
#   Name im Beitrag: [data-hover-card-account="<Konto-ID>"] .display-name__html
# Daraus: Rollen-Schild in der Rollenfarbe mit dem passenden Abzeichen-Emoji statt Männchen, und das Abzeichen hinter dem Namen –
# im Profil und an jedem Beitrag. Hängt an der ROLLE (nicht am Anzeigenamen) → nicht fälschbar. Nur auf dieser Instanz sichtbar.
A = '/* >>> ghostnode-rollen */'
Z = '/* <<< ghostnode-rollen */'
EMO = { 'owner' => 'gn_owner', 'admin' => 'gn_admin', 'security' => 'gn_security', 'moderator' => 'gn_moderator', 'creator' => 'gn_creator',
        'partner' => 'gn_partner', 'dj' => 'gn_dj', 'vip' => 'gn_vip', 'supporter' => 'gn_supporter', 'bot' => 'gn_bot' }
def gn_emoji_url(code)
  e = CustomEmoji.local.find_by(shortcode: code)
  return nil unless e
  u = (e.image.url(:static) rescue e.image.url).to_s
  u.match?(%r{\A(https://|/)[^"'()\\\s]+\z}) ? u : nil
end
def gn_badge(url, side)
  "content:\"\";display:inline-block;width:1.1em;height:1.1em;margin-inline-#{side}:.3em;vertical-align:-.18em;background:url(\"#{url}\") center/contain no-repeat"
end
if ENV['GN_ROLLEN_CSS'] == '0'
  # GhostNode-Build (ghostnode-labs/mastodon, Zweig ghostnode): Rollen-Abzeichen sind eingebaut – kein CSS-Abschnitt, ein alter wird entfernt
  css = Setting.custom_css.to_s
  if css.include?(A) && css.include?(Z)
    neu = css.sub(/\s*#{Regexp.escape(A)}.*?#{Regexp.escape(Z)}/m, '').strip
    Setting.custom_css = (neu.empty? ? nil : neu + "\n"); Rails.cache.delete(:setting_digest_custom_css)
    puts; puts 'Eigenes CSS: Abschnitt ghostnode-rollen entfernt – der GhostNode-Build zeigt die Rollen-Abzeichen selbst.'
  else
    puts; puts 'Eigenes CSS: nichts zu tun – der GhostNode-Build zeigt die Rollen-Abzeichen selbst.'
  end
  exit
end
rules = []; mit_bild = 0; konten = 0
UserRole.where.not(id: UserRole::EVERYONE_ROLE_ID).select { |r| r.highlighted && r.color.present? }.each do |r|
  c = r.color; sel = "[data-account-role-id=\"#{r.id}\"]"
  rules << "#{sel}{color:#{c}!important;border-color:#{c}!important;background:color-mix(in srgb,#{c} 14%,transparent)!important}"
  url = (k = EMO[r.name.to_s.downcase]) && gn_emoji_url(k)
  if url
    mit_bild += 1
    rules << "#{sel} svg{display:none!important}"
    rules << "#{sel}::before{#{gn_badge(url, 'end')}}"
    rules << "[class*=\"account_header__barWrapper\"]:has(#{sel}) h1 bdi > span::after{#{gn_badge(url, 'start')}}"
    ids = r.users.pluck(:account_id).compact.uniq
    konten += ids.size
    ids.each_slice(40) { |sl| rules << sl.map { |i| "[data-hover-card-account=\"#{i.to_i}\"] .display-name__html::after" }.join(',') + "{#{gn_badge(url, 'start')}}" }
  else
    rules << "#{sel} svg{fill:#{c}!important;color:#{c}!important}"
  end
end
block = "#{A}\n/* erzeugt von „ghostnode mastodon farben“ – Rollen-Abzeichen; bei Rollenänderungen läuft es mit „ghostnode mastodon rollen“ und beim Update neu */\n#{rules.join("\n")}\n#{Z}"
css = Setting.custom_css.to_s
css = css.include?(A) && css.include?(Z) ? css.sub(/#{Regexp.escape(A)}.*?#{Regexp.escape(Z)}/m, block) : [css.rstrip, block].reject(&:empty?).join("\n\n")
Setting.custom_css = css
puts
puts "Eigenes CSS: #{rules.empty? ? 0 : rules.size} Regeln – #{mit_bild} Rollen mit Abzeichen-Bild, Abzeichen hinter dem Namen bei #{konten} Konto/Konten (Abschnitt ghostnode-rollen)."
puts 'Fehlt ein Bild: zuerst „ghostnode mastodon abzeichen“. Browser einmal hart neu laden (Strg+F5).'
