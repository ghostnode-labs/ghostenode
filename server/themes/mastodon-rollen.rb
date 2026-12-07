# GhostNode – Mastodon-Rollen einrichten (wiederholbar). Ändert NUR Farbe + „Abzeichen anzeigen“ bestehender Rollen;
# Rechte bestehender Rollen bleiben unverändert. Neue Rollen (Creator, VIP, Bot) bekommen KEINE Verwaltungsrechte.
# Aufruf: bin/rails runner /tmp/rollen.rb   (Mastodon 4.x, Modell UserRole: name, color, position, permissions, highlighted)
PLAN = [
  # name,        farbe,     position (nur für neue), suchen nach (bestehende Namen, Groß/klein egal)
  ['Owner',     '#e8b04a', nil, %w[owner besitzerin inhaberin]],
  ['Admin',     '#dc2626', nil, %w[admin administrator]],
  ['Security',  '#991b1b', 40,  %w[security sicherheit]],
  ['Moderator', '#16a34a', nil, %w[moderator mod]],
  ['Creator',   '#2563eb', 30,  %w[creator]],
  ['Partner',   '#db2777', 25,  %w[partner]],
  ['DJ',        '#7c3aed', 22,  %w[dj]],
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

# ---- Farben der Abzeichen im Profil (Mastodon färbt Rollen-Schilder nicht selbst): eigener, markierter Abschnitt im „Eigenen CSS“.
# Alles außerhalb von „ghostnode-rollen“ (z. B. der GhostNode-Look „ghostnode-theme“) bleibt unverändert.
A = '/* >>> ghostnode-rollen */'
Z = '/* <<< ghostnode-rollen */'
rules = UserRole.where.not(id: UserRole::EVERYONE_ROLE_ID).select { |r| r.highlighted && r.color.present? }.map do |r|
  c = r.color
  ".account-role[data-account-role-id=\"#{r.id}\"]{color:#{c}!important;border-color:#{c}!important;background:color-mix(in srgb,#{c} 14%,transparent)!important}\n" \
  ".account-role[data-account-role-id=\"#{r.id}\"] svg{fill:#{c}!important;color:#{c}!important}"
end
block = "#{A}\n/* erzeugt von rollen.rb – Farben der Rollen-Abzeichen; bei Änderung einfach rollen.rb erneut ausführen */\n#{rules.join("\n")}\n#{Z}"
css = Setting.custom_css.to_s
css = css.include?(A) && css.include?(Z) ? css.sub(/#{Regexp.escape(A)}.*?#{Regexp.escape(Z)}/m, block) : [css.rstrip, block].reject(&:empty?).join("\n\n")
Setting.custom_css = css
puts
puts "Eigenes CSS: Farben für #{rules.size} Abzeichen eingetragen (Abschnitt ghostnode-rollen)."
puts 'Hinweis: Browser einmal hart neu laden (Strg+F5) – das CSS wird lange zwischengespeichert.'
