# GhostNode – Mastodon-Rollen einrichten (wiederholbar). Ändert NUR Farbe + „Abzeichen anzeigen“ bestehender Rollen;
# Rechte bestehender Rollen bleiben unverändert. Neue Rollen (Creator, VIP, Bot) bekommen KEINE Verwaltungsrechte.
# Aufruf: bin/rails runner /tmp/rollen.rb   (Mastodon 4.x, Modell UserRole: name, color, position, permissions, highlighted)
PLAN = [
  # name,        farbe,     position (nur für neue), suchen nach (bestehende Namen, Groß/klein egal)
  ['Owner',     '#dc2626', nil, %w[owner besitzerin inhaberin]],
  ['Admin',     '#dc2626', nil, %w[admin administrator]],
  ['Moderator', '#16a34a', nil, %w[moderator mod]],
  ['Creator',   '#2563eb', 30,  %w[creator]],
  ['VIP',       '#eab308', 20,  %w[vip supporter]],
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
