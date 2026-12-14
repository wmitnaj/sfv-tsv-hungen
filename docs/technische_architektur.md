# Technische Architektur: Homepage Sportförderverein (SFV) TSV Hungen

Dieses Dokument beschreibt die schlanke, wartungsarme und DSGVO-konforme Zielarchitektur für den eigenständigen Webauftritt des **Sportfördervereins (SFV) TSV Hungen** auf **Hostinger Premium Webhosting**.

---

## 1. Architekturentscheidung & Tech-Stack

Da der Verein bereits Erfahrung mit **Hostinger** hat und die Fixkosten dauerhaft niedrig bleiben sollen (~52–55 €/Jahr in den ersten 4 Jahren), setzen wir bewusst auf einen **klassischen, extrem robusten LAMP/LEMP-Stack** ohne schwere Frameworks oder fragiles Plugin-Ökosystem:

| Schicht | Technologie | Begründung |
| :--- | :--- | :--- |
| **Frontend** | **HTML5, CSS3, Vanilla JS** (Basis: *Entwurf 3 „Bauteil-Shop“*) | Keine Build-Abhängigkeiten, extrem schnell auf Mobilgeräten, 100 % gestalterische Freiheit (SVG-Hausfüllung, Plaketten-Vorschau, Arbeitseinsätze). |
| **Backend & API** | **PHP 8.2 / 8.3** (schlanke eigene Struktur, PDO) | Läuft nativ auf jedem Hostinger Shared-Hosting-Tarif, keine laufenden Server-/VPS-Kosten, jahrelang stabil. |
| **Datenbank** | **MySQL / MariaDB** (im Hostinger-Tarif inklusive) | Speichert Benutzerkonten, Freischaltungen, Kampagnen, gecachte Spenden, News und Arbeitseinsätze/Schichten. |
| **Spenden-Abwicklung** | **twingle.de** *(Empfehlung)* oder **betterplace.org** | Keine PCI-DSS-/Zahlungsrisiken auf dem eigenen Server; volle Rechtssicherheit bei Zahlarten & Spendenquittungen. |
| **Sync / Live-Daten** | **Hostinger Cronjob** (alle 5–10 Min.) + optional **Webhook** | Verhindert CORS-Probleme, schützt API-Schlüssel serverseitig und hält die Website blitzschnell. |
| **E-Mail** | Hostinger SMTP (`info@sfv-tsv-hungen.de`) via PHPMailer | Registrierungs-Bestätigungen, Vorstand-Freischaltmails, Passwort-Reset und Helfer-Erinnerungen. |

---

## 2. System-Architektur (Datenfluss)

```mermaid
flowchart TD
    User["Besucher / Mitglied (Smartphone & Desktop)"] -->|"HTTPS (SSL)"| Frontend["SFV Frontend (Entwurf 3 Design)"]
    Frontend -->|"Öffentliche Seiten & Live-Stand"| PublicAPI["PHP Public Endpoints (/api/public/*)"]
    Frontend -->|"Login & Interner Bereich (Session-Cookie)"| AuthAPI["PHP Auth & Internal Endpoints (/api/internal/*)"]
    Frontend -->|"Checkout: Betrag, Bauteil & Abteilung"| Provider["Externer Spendenanbieter (twingle.de / betterplace.org)"]

    PublicAPI --> DB[("MySQL Datenbank (Hostinger)")]
    AuthAPI -->|"Prüft Session + Rolle + Status=active"| DB

    Cron["Hostinger Cronjob (alle 10 Min.) / Webhook"] -->|"Server-zu-Server API-Abruf"| Provider
    Cron -->|"Aktualisiert Cache & Summen"| DB

    AuthAPI -->|"Benachrichtigungen"| Mail["Hostinger SMTP (E-Mail)"]
```

---

## 3. Datenmodell (MySQL / MariaDB)

Das Datenmodell ist bewusst modular aufgebaut, sodass nach dem **Vereinsheim** jederzeit neue Spendenaktionen (z. B. *Trikotspenden*, *Trainingsgeräte*) angelegt werden können – ohne Code-Änderungen.

```mermaid
erDiagram
    USERS ||--o{ WORK_SIGNUPS : "meldet sich an"
    USERS ||--o{ NEWS_POSTS : "verfasst"
    CAMPAIGNS ||--o{ CAMPAIGN_ITEMS : "hat Bauteile/Pakete"
    CAMPAIGNS ||--o{ DONATIONS_CACHE : "empfaengt Spenden"
    WORK_EVENTS ||--o{ WORK_SHIFTS : "besteht aus Schichten"
    WORK_SHIFTS ||--o{ WORK_SIGNUPS : "belegt Plaetze"

    USERS {
        int id PK
        string name
        string email UK
        string password_hash
        enum role "member | admin"
        enum status "pending | active | blocked"
        datetime created_at
    }

    CAMPAIGNS {
        int id PK
        string slug UK
        string title
        int goal_cents
        int offline_cents
        enum provider "twingle | betterplace | manual"
        string external_project_id
        string external_form_url
        enum visual_type "clubhouse | progress"
        enum status "active | upcoming | archived"
    }

    CAMPAIGN_ITEMS {
        int id PK
        int campaign_id FK
        string name
        int price_cents
        int total_qty
        int sold_offset
        int sort_order
    }

    DONATIONS_CACHE {
        int id PK
        int campaign_id FK
        string external_tx_id UK
        string donor_name
        int amount_cents
        string department
        string item_summary
        enum visibility "public | internal | anonymous"
        enum source "api | offline"
        datetime donated_at
    }

    NEWS_POSTS {
        int id PK
        string title
        string category
        text excerpt
        text body
        string image_path
        datetime published_at
        int author_id FK
    }

    WORK_EVENTS {
        int id PK
        string title
        date event_date
        string location
        text description
    }

    WORK_SHIFTS {
        int id PK
        int event_id FK
        string title
        string time_range
        int slots_needed
    }

    WORK_SIGNUPS {
        int id PK
        int shift_id FK
        int user_id FK
        string note
        datetime created_at
    }
```

---

## 4. Spenden-Anbindung: Bauteil-Shop ↔ Externer Anbieter

### Ablauf beim Spenden (am Beispiel *twingle.de* – analog bei *betterplace.org*)
1. **Auswahl auf der SFV-Website:** Der Besucher legt im Bauteil-Shop seine gewünschten Teile in den Korb (z. B. `2 × Ziegelstein + 1 × Stuhl = 220 €`), wählt seine Abteilung (`Handball`), gibt seinen Wunschnamen für die Plakette ein und wählt die **Sichtbarkeit** (*Öffentlich*, *Nur intern*, *Anonym*).
2. **Übergabe an das externe Spendenformular:** Beim Klick auf **„Jetzt sicher spenden“** wird der Spender direkt zum eingebetteten oder verlinkten **twingle-Formular** (oder betterplace-Formular) geleitet – mit **vorbelegtem Betrag** und vorbefüllten Zusatzfeldern (`Verwendungszweck / Abteilung / Bauteile / Sichtbarkeit`).
3. **Sichere Zahlung & Beleg:** PayPal, SEPA-Lastschrift, Kreditkarte oder Überweisung laufen vollständig über den externen Anbieter.
4. **Automatische Rück-Synchronisierung (`cron/sync_donations.php`):**
   - **Bei `twingle.de`:** Abruf über die kostenlose `twingleAPI` (`TransactionApi` / `ProjectApi`) oder sofort per **Webhook** nach Zahlungseingang. Dabei werden Betrag, Name, Abteilung, Bauteil-Notiz und Sichtbarkeits-Flag direkt in `donations_cache` gespeichert.
   - **Bei `betterplace.org`:** Abruf über `GET https://api.betterplace.org/de/api_v4/projects/{id}.json` sowie `/needs.json` und `/opinions.json` für Gesamtbetrag, Spenderzahl und Bedarfs-Fortschritt.
5. **Kombination mit Offline-Spenden:** Barspenden bei Vereinsfesten oder direkte Banküberweisungen außerhalb der Plattform trägt der SFV-Vorstand einfach im Admin-Bereich als `source = 'offline'` ein – Haus-Füllstand, Abteilungstabelle und Spenderlisten bleiben immer 100 % aktuell.

---

## 5. Sicherheits- & DSGVO-Konzept (Interner Bereich)

Gerade weil im internen Bereich **Klarnamen von Spendern und Helfern** sichtbar sind, greifen strenge serverseitige Schutzmechanismen:

> [!IMPORTANT]
> **Kein „Client-Side-Hide“!** Interne Spenderlisten und Helfer-Namen dürfen niemals schon im HTML/JS der öffentlichen Seite stecken und nur per CSS versteckt werden. Sie werden ausschließlich nach erfolgreicher **serverseitiger Session-Prüfung** über `/api/internal/*` ausgeliefert.

- **Zweistufige Registrierung:** Neue Nutzer registrieren sich mit Name, E-Mail & Passwort → Konto startet im Status `pending` → Vorstand erhält eine E-Mail und schaltet das Mitglied im Admin-Bereich frei (`active`). Erst danach ist der Login möglich.
- **Passwörter & Sessions:** Hashing mit `password_hash(..., PASSWORD_ARGON2ID)` (Fallback `PASSWORD_BCRYPT`), Session-Cookies mit `HttpOnly`, `Secure` (HTTPS-only) und `SameSite=Lax`.
- **SQL-Injection & XSS:** 100 % PDO Prepared Statements; striktes Output-Escaping (`htmlspecialchars`) und CSRF-Token für alle schreibenden Aktionen (Anmeldung zu Schichten, Freischaltungen, News, Offline-Spenden).
- **DSGVO-Sichtbarkeitsstufen bei Spenden:**
  - `public`: Name erscheint auf der öffentlichen Spenderwand **und** in der internen Spenderliste.
  - `internal`: Name erscheint **nicht** öffentlich (zählt aber zur Gesamtsumme & Abteilung), sichtbar nur für eingeloggte SFV-Mitglieder.
  - `anonymous`: Erscheint überall als *„Anonym“* (kein Klarname im Frontend).

---

## 6. Ordnerstruktur auf Hostinger

Bei Hostinger liegt die Domain im Verzeichnis `public_html/`. Sensible Konfigurationen (DB-Passwort, API-Keys) und der Sync-Cronjob liegen sicher **eine Ebene darüber** (nicht über den Browser aufrufbar):

```text
/home/<hostinger-user>/domains/sfv-tsv-hungen.de/
├── config/
│   └── config.php              # DB-Zugang, twingle/betterplace API-Key, SMTP (nicht öffentlich!)
├── cron/
│   └── sync_donations.php      # Hostinger Cronjob alle 10 Min.
├── src/
│   ├── db.php                  # PDO-Verbindung
│   ├── auth.php                # Session, Login, Rollen- & Statusprüfung
│   └── providers/
│       ├── twingle.php         # twingle REST-API Client
│       └── betterplace.php     # betterplace API v4 Client
└── public_html/                # Öffentlich erreichbares Webroot
    ├── index.php               # Einstiegspunkt / Router
    ├── assets/
    │   ├── css/sfv.css         # Entwurf-3-Designsystem
    │   ├── js/app.js           # Frontend-Interaktionen (Shop, Arbeitseinsätze, Login)
    │   └── img/                # SFV-Logo, News- & Vorstandsfotos
    └── api/
        ├── public.php          # Öffentliche Endpunkte (Kampagnen, News, Team, öffentl. Wand)
        ├── auth.php            # Login, Logout, Registrierung
        ├── internal.php        # Geschützte Endpunkte (Spenderliste, Arbeitseinsätze)
        └── admin.php           # Nur Rolle 'admin' (Freischaltungen, News, Schichten, Offline-Spenden)
```

---

## 7. Empfohlener Umsetzungsplan (3 überschaubare Phasen)

1. **Phase 1 – Fundament & Spendenstart (Woche 1–2):**
   - Hostinger-Account + `.de`-Domain + SSL + E-Mail einrichten.
   - Öffentlichen SFV-Auftritt (Startseite, Bauteil-Shop, News, Über uns/Kontakt, Impressum/DSGVO) live stellen.
   - Externen Spendenanbieter (`twingle.de` oder `betterplace.org`) anbinden & Cronjob testen → **Spendenaktion fürs Vereinsheim kann sofort starten!**
2. **Phase 2 – Interner Bereich & Arbeitseinsätze (Woche 3):**
   - Registrierung, Vorstands-Freischaltung und Login aktivieren.
   - Interne Spenderliste (inkl. Sichtbarkeits-Filter & CSV-Export) und Arbeitseinsatz-/Schichtplanung freischalten.
3. **Phase 3 – Admin-Komfort & Übergabe (Woche 4):**
   - Einfache Admin-Oberfläche zum Anlegen neuer News, künftiger Spendenaktionen (z. B. Trikotspenden), Offline-Spenden und neuer Events.
   - Kurze gemeinsame Einweisung für den SFV-Vorstand (30 Min.) + Backup-Check.
