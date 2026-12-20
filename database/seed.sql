-- Initiale Beispiel-/Startdaten für den SFV TSV 1848 Hungen e.V.
-- Idempotent über src/migrate.php (läuft nur, wenn campaigns leer ist)

INSERT INTO campaigns (slug, title, subtitle, goal_cents, offline_cents, provider, external_project_id, external_form_url, visual_type, is_featured, status) VALUES
  ('vereinsheim', 'Neues Vereinsheim Am Grassee', 'Unser großes Leuchtturmprojekt mit Bauteil-Shop, Spenderwand und Abteilungstabelle.', 18000000, 4120000, 'twingle', NULL, NULL, 'clubhouse', 1, 'active'),
  ('trikotspenden-2027', 'Trikotspenden Jugendteams', 'Neue einheitliche Trikotsätze für unsere Nachwuchsmannschaften in Fußball, Handball & Volleyball.', 450000, 0, 'twingle', NULL, NULL, 'progress', 0, 'upcoming'),
  ('turnmatten-kiosk', 'Neue Turnmatten & Kiosk-Ausstattung', 'Dank Fördermitgliedern und Fest-Erlösen vollständig finanziert und bereits im Einsatz.', 680000, 680000, 'manual', NULL, NULL, 'progress', 0, 'archived');

INSERT INTO campaign_items (campaign_id, name, price_cents, total_qty, sold_offset, icon_key, sort_order) VALUES
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Ziegelstein', 5000, 1200, 612, 'brick', 1),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Dachziegel', 2500, 900, 402, 'roof', 2),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Fenster', 75000, 14, 6, 'window', 3),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Kabinenbank', 40000, 8, 3, 'bench', 4),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Dusche', 120000, 10, 4, 'shower', 5),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Stuhl Vereinsraum', 12000, 60, 22, 'chair', 6),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Pokalvitrine', 200000, 1, 0, 'trophy', 7),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'Vereinstheke', 500000, 1, 0, 'bar', 8);

INSERT INTO donations_cache (campaign_id, external_tx_id, donor_name, amount_cents, department, item_summary, item_count, visibility, source, donated_at) VALUES
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-001', 'Autohaus Weil', 500000, 'Fußball', '1× Vereinstheke (Anteil)', 1, 'public', 'api', '2026-12-14 14:20:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-002', 'Bäckerei Ruppel', 240000, 'Fußball', '2× Dusche', 2, 'public', 'api', '2026-12-13 11:05:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-003', 'Dr. Markus Hartmann', 150000, 'Handball', '2× Fenster', 2, 'internal', 'api', '2026-12-12 18:40:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-004', 'Elektro Hahn', 150000, 'Handball', '2× Fenster', 2, 'public', 'offline', '2026-12-11 09:15:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-005', 'Familie Becker', 125000, 'Handball', '1× Dusche + 1× Ziegelstein', 2, 'public', 'api', '2026-12-10 16:30:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-006', 'Die Alten Herren', 80000, 'Fußball', '2× Kabinenbank', 2, 'public', 'offline', '2026-12-09 20:00:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-007', 'Lauftreff Dienstag', 45000, 'Leichtathletik', '9× Ziegelstein', 9, 'public', 'api', '2026-12-08 19:10:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-008', 'Karin & Peter Schmitt', 36000, 'Fitness & Gesundheit', '3× Stuhl Vereinsraum', 3, 'internal', 'api', '2026-12-07 13:45:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-009', 'Anonym', 30000, 'Volleyball', '6× Ziegelstein', 6, 'anonymous', 'api', '2026-12-06 10:20:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-010', 'Sabine und Tom', 30000, 'Volleyball', '6× Ziegelstein', 6, 'public', 'api', '2026-12-05 17:00:00'),
  ((SELECT id FROM campaigns WHERE slug = 'vereinsheim'), 'seed-011', 'Kinderturnen Mittwoch', 20000, 'Turnen & Kids', '8× Dachziegel', 8, 'public', 'api', '2026-12-04 15:30:00');

INSERT INTO news_posts (title, category, excerpt, body, icon_key, published_at) VALUES
  ('Bauteil-Shop für das neue Vereinsheim gestartet', 'Vereinsheim', 'Ab sofort können Mitglieder, Freunde und Unternehmen online Bauteile stiften – der Live-Stand wächst automatisch mit.', 'Ab sofort können Mitglieder, Freunde und Unternehmen online Bauteile für unser neues Vereinsheim Am Grassee stiften. Die sichere Abwicklung erfolgt über twingle.de inklusive Spendenquittung.', 'home', '2026-12-14 09:00:00'),
  ('Helferaufruf: Bauplatz-Vorbereitung Am Grassee', 'Arbeitseinsatz', 'Für den kommenden Samstag suchen wir noch 6 helfende Hände. Eintragung ab sofort im internen Bereich möglich.', 'Zum Aufräumen, Zaun freischneiden und Vorbereiten der Baustellenzufahrt suchen wir noch Unterstützung. Für Verpflegung ist gesorgt.', 'event', '2026-12-02 10:00:00'),
  ('Nächste Aktion in Planung: Jugend-Trikotsätze 2027', 'Förderung', 'Nach dem ersten großen Meilenstein fürs Vereinsheim plant der SFV eine gezielte Trikot-Förderaktion für unsere Jugendteams.', 'Alle Nachwuchsmannschaften in Fußball, Handball und Volleyball sollen 2027 neue einheitliche Trikotsätze erhalten.', 'jersey', '2026-11-18 12:00:00'),
  ('Starker Erlös beim Oktoberfest-Stand am Backhaus', 'Veranstaltung', 'Dank zahlreicher ehrenamtlicher Helfer fließen 2.450 € direkt in den Fördertopf des Sportfördervereins.', 'Ein großer Dank an alle Helferinnen und Helfer in den Schichten am Backhaus!', 'event', '2026-10-04 16:00:00'),
  ('SFV-Getränkestand beim Hessischen Schäferfest', 'Veranstaltung', 'Toller Zusammenhalt über alle Abteilungen hinweg – alle 18 Schichten waren vollständig besetzt.', 'Beim Hessischen Schäferfest in Hungen haben alle Abteilungen gemeinsam angepackt.', 'event', '2026-08-19 18:00:00'),
  ('Sanierung Sportplatz-Kiosk erfolgreich gefördert', 'Erfolg', 'Mit Unterstützung des SFV erstrahlt der Kiosk am Sportgelände Am Grassee in neuem Glanz.', 'Ein weiteres Projekt erfolgreich abgeschlossen – gemeinsam für den TSV 1848 Hungen.', 'home', '2026-06-10 14:00:00');

INSERT INTO work_events (title, event_date, location, description) VALUES
  ('Arbeitseinsatz Bauplatz Am Grassee', '2026-12-27', 'Sportgelände Am Grassee 10', 'Aufräumen, Zaun freischneiden und Baustellenzufahrt vorbereiten. Verpflegung stellt der SFV!'),
  ('SFV-Förderstand beim Brunnenfest', '2027-05-16', 'Marktplatz Hungen', 'Getränke- und Infostand zugunsten unseres neuen Vereinsheims.');

INSERT INTO work_shifts (event_id, title, time_range, slots_needed) VALUES
  ((SELECT id FROM work_events WHERE title = 'Arbeitseinsatz Bauplatz Am Grassee' LIMIT 1), 'Frühschicht · Freischneiden & Anhänger', '08:30 – 11:30 Uhr', 4),
  ((SELECT id FROM work_events WHERE title = 'Arbeitseinsatz Bauplatz Am Grassee' LIMIT 1), 'Mittagsschicht · Abtransport & Werkzeug', '11:30 – 14:30 Uhr', 4),
  ((SELECT id FROM work_events WHERE title = 'SFV-Förderstand beim Brunnenfest' LIMIT 1), 'Aufbau & Kühlwagen einräumen', '09:00 – 11:00 Uhr', 3),
  ((SELECT id FROM work_events WHERE title = 'SFV-Förderstand beim Brunnenfest' LIMIT 1), 'Thekendienst Nachmittag', '13:00 – 16:00 Uhr', 4),
  ((SELECT id FROM work_events WHERE title = 'SFV-Förderstand beim Brunnenfest' LIMIT 1), 'Spätschicht & Abbau', '16:00 – 19:30 Uhr', 4);
