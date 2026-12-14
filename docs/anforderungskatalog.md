# Anforderungskatalog: Neue Homepage Sportförderverein (SFV) TSV Hungen

**Projektziel:** Komplett neuer, eigenständiger Webauftritt für den **Sportförderverein (SFV) des TSV 1848 Hungen** (unabhängig von der bestehenden TSV-Homepage, ohne Übernahme von Alt-Inhalten).

**Design-Basis:** Moderne, dynamische Optik angelehnt an den ausgewählten *Entwurf 3 „Bauteil-Shop“* (Füllstand-Visualisierung, Bauteil-Karten, Plaketten-Vorschau, transparente Spendenfortschritte).

---

## A. Identität, Rechtsform & Branding des SFV
- [ ] **Offizielle Bezeichnung & Rechtsform:** Ist der SFV ein eigener eingetragener Verein (e.V.) mit eigenem Freistellungsbescheid vom Finanzamt, oder eine unselbstständige Abteilung/Sparte unter dem Dach des TSV 1848 Hungen e.V.? *(Entscheidend für Impressum, Bankkonto und Anmeldung bei betterplace/twingle!)*
- [ ] **Domain-Wunsch:** Welche neue `.de`-Domain soll registriert werden (z. B. `sfv-tsv-hungen.de`, `foerderverein-tsv-hungen.de`)?
- [ ] **Farbwelt & Logo:** Soll das frische **Klubgrün & Orange** aus dem gewählten Entwurf 3 übernommen werden oder eine Anpassung an das TSV-Blau erfolgen? Existiert bereits ein eigenes SFV-Logo (Vektor/PNG)?
- [ ] **Verlinkung zum TSV:** Soll ein dezenter Hinweis/Link zur Hauptseite `tsv-1848-hungen.de` in Header oder Footer erscheinen?

---

## B. Spendenaktionen & Externe Plattform (betterplace / twingle)
- [ ] **Anbieter-Entscheidung:** Festlegung auf **twingle.de** (empfohlen für volle Kontrolle über Bauteil-/Abteilungsfelder, Spenderlisten & eigenes Branding) oder **betterplace.org** (empfohlen bei minimalem Aufwand für Spendenquittungen).
- [ ] **Mehrere & wiederkehrende Aktionen:** System muss flexibel verschiedene Projekte abbilden können – aktuell das **Vereinsheim** als Hauptkampagne, später jederzeit neue Aktionen (z. B. **Trikotspenden, Trainingsgeräte, Jugendförderung**) inkl. Archiv abgeschlossener Erfolge.
- [ ] **Bauteil-Shop & Visualisierung:**
  - Welche konkreten Bauteile/Spendenpakete (Preise & Stückzahlen) starten für das Vereinsheim?
  - Soll die **animierte Haus-Silhouette** (füllt sich mit dem echten Spendenstand) und die **Abteilungstabelle** für die Vereinsheim-Aktion genutzt werden?
  - Wie sollen spätere Projekte (z. B. Trikots) visualisiert werden (universeller Fortschrittsbalken + Wunschliste/Bedarfe)?
- [ ] **Datenabruf (API / Schnittstelle):**
  - Automatischer Abruf der aktuellen Spendenzahlen (Gesamtsumme, Spenderanzahl, ggf. Bedarf-Fortschritt) über die API des Spendenanbieters (mit serverseitigem Caching auf Hostinger).
  - Festlegen, ob **Offline-Spenden** (Barspenden bei Festen, direkte Überweisungen ohne Plattform) im Admin-Bereich manuell zum Gesamtstand addiert werden können sollen.
- [ ] **Spenderwand & Plakette:** Ab welchem Betrag gibt es Bronze / Silber / Gold? Dürfen Spender beim Spenden wählen: *„Öffentlich auf Website & Plakette“*, *„Nur intern / auf Plakette“* oder *„Komplett anonym“*?

---

## C. Öffentlicher Bereich (Seitenstruktur)
- [ ] **Startseite:** Aktuelle Haupt-Spendenaktion im Fokus (Live-Spendenstand + Visualisierung), Kurz-Teaser zu aktuellen News/Förderveranstaltungen, Mission des SFV & Schnellzugriff „Jetzt spenden“ / „Mitmachen“.
- [ ] **Spendenaktionen:** Detailseite für die aktive Aktion (Bauteil-Shop / Fortschritt / Weiterleitung bzw. Einbettung des externen Spendenformulars) + Übersicht vergangener geförderter Projekte.
- [ ] **News & Förderveranstaltungen:** Redaktionelle Beiträge mit Foto, Datum und Kategorie (z. B. Baufortschritt, Feste, Spendenübergaben, Termine).
- [ ] **Über den SFV & Kontakt:** Vorstellung der Menschen hinter dem Förderverein (Vorstand/Team mit Fotos & Rollen), Satzung/Ziele, Kontaktformular, ggf. Beitrittserklärung für Fördermitglieder.
- [ ] **Pflichtseiten:** Rechtssicheres Impressum (DDG) & Datenschutzerklärung (DSGVO inkl. Hinweis auf externen Spendenanbieter & Benutzerkonten).

---

## D. Interner Mitgliederbereich (Registrierung & Login)
- [ ] **Registrierung & Freischaltung:** Wie gelangen Nutzer in den internen Bereich?
  - *Empfohlen (DSGVO-sicher):* Nutzer registriert sich mit Name & E-Mail → **Vorstand/Admin prüft und schaltet den Zugang manuell frei** (verhindert, dass Außenstehende interne Spenderlisten mit Klarnamen einsehen können!).
- [ ] **Benutzerrollen:**
  - *Mitglied / Helfer:* Sieht interne Spenderlisten (mit Namen), kann sich für Arbeitseinsätze an-/abmelden, eigenes Profil/Passwort verwalten.
  - *Admin / SFV-Vorstand:* Schaltet Nutzer frei, verwaltet News, Spendenprojekte (API-IDs / Offline-Spenden), Arbeitseinsätze & Schichten.
- [ ] **Interne Spenderlisten:** Welche Daten sollen eingeloggte Mitglieder sehen (z. B. Name, Betrag, Datum, gewählte Abteilung/Bauteil – *ohne* sensible Adress-/Kontodaten)?
- [ ] **Datenschutz-Einwilligung:** Klare Checkbox im Spendenprozess bzw. Datenschutzerklärung, dass der Name im geschützten internen SFV-Bereich angezeigt werden darf.

---

## E. Arbeitseinsätze planen (Internes Helfer-Modul)
- [ ] **Event- & Schichtplanung:** Vorstand legt Events an (z. B. *Brunnenfest*, *Vereinsheim-Entrümpelung*, *Oktoberfest-Stand*) mit mehreren **Schichten/Aufgaben** (z. B. *Aufbau 08–10 Uhr: 4 Helfer*, *Theke 14–17 Uhr: 3 Helfer*).
- [ ] **An- und Abmeldung:** Eingeloggte Mitglieder sehen sofort, wo noch Helfer fehlen, und wer sich bereits eingetragen hat (mit Klarnamen) – Eintragung & Absage per 1 Klick.
- [ ] **Zusatzfunktionen (Nice-to-have vs. Pflicht):**
  - [ ] Automatische E-Mail-Bestätigung / Erinnerung 2 Tage vor dem Einsatz?
  - [ ] Kommentarfeld bei Anmeldung (z. B. *„Kann erst ab 14:30“* oder *„Bringe Anhänger mit“*)?
  - [ ] Druck-/CSV-Export der Helferliste für den Einsatzleiter vor Ort?

---

## F. Technik, Hosting (Hostinger) & Betrieb
- [ ] **Hosting-Architektur:** Normales **Hostinger Webhosting (Premium/Business mit PHP 8.x & MySQL)** statt KI-Baukasten (zwingend nötig für serverseitig geschützten Login-Bereich, Arbeitseinsatz-Datenbank & API-Integration).
- [ ] **Technischer Ansatz festlegen:**
  - *Option 1:* Maßgeschneiderte, schlanke Web-App (PHP + MySQL + genau das Entwurf-3-Design) – minimaler Wartungsaufwand, extrem schnell, exakt auf SFV zugeschnitten.
  - *Option 2:* WordPress auf Hostinger mit eigenem Theme (Entwurf 3) + Mitglieder-/Helfer-Funktionen – vertraute Oberfläche für News-Redakteure, erfordert laufende Plugin-/WP-Updates.
- [ ] **E-Mail-Postfächer:** Welche Adressen sollen bei Hostinger eingerichtet werden (z. B. `info@...`, `vorstand@...`, `spenden@...`)?
- [ ] **Sicherheit & Backups:** SSL-Zertifikat (inklusive), Passwort-Hashing, serverseitige Zugriffskontrolle für alle internen Daten, regelmäßige Backups & AV-Vertrag mit Hostinger.

---

## G. Zeitplan, Budget & Zusammenarbeit
- [ ] **Zieltermin Go-Live:** Wann soll die SFV-Website spätestens online sein (ggf. zuerst Startseite + Spendenaktion + News, kurz darauf interner Bereich & Arbeitseinsätze)?
- [ ] **Budget-Rahmen:** Einmaliges Entwicklungsbudget + Akzeptanz der laufenden Fixkosten (Hostinger + Domain ca. 50–170 €/Jahr je nach Laufzeit + transaktionsabhängige Gebühren beim Spendenanbieter).
- [ ] **Ansprechpartner & Zulieferung:** Wer liefert SFV-Logo, Texte & Fotos der Vorstandsmitglieder, Zugangsdaten zum Hostinger-Konto sowie die finale Liste der Vereinsheim-Bauteile?
