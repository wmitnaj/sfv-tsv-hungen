# Sportförderverein (SFV) TSV Hungen – Website & Spendenplattform

Eigenständiger Webauftritt für den **Sportförderverein (SFV) des TSV 1848 Hungen** mit:
- Wiederkehrenden Spendenaktionen (aktuell: *Neues Vereinsheim* im Bauteil-Shop-Design)
- Automatischem Live-Abruf von Spendenzahlen über externen Spendenanbieter (`twingle.de` oder `betterplace.org`)
- News zu Förderveranstaltungen & Vorstellung des SFV-Teams
- Geschütztem internen Mitgliederbereich (Registrierung + Vorstands-Freischaltung) für **interne Spenderlisten** und **Arbeitseinsatz-Planung**

## Ordnerstruktur (vorbereitet für Hostinger)

```text
sfv-tsv-hungen/
├── config/
│   └── config.example.php      # Vorlage -> auf Hostinger als config/config.php anlegen
├── cron/                       # Später: sync_donations.php (Hostinger Cronjob alle 10 Min.)
├── database/
│   └── schema.sql              # MySQL/MariaDB Tabellenstruktur
├── docs/
│   ├── anforderungskatalog.md
│   └── technische_architektur.md
├── src/                        # Später: PHP Backend (Auth, DB, API-Clients)
└── public_html/                # Webroot (aktuell: klickbarer SFV-Prototyp als index.html)
    ├── index.html
    ├── assets/
    └── uploads/
```

## Aktuellen Prototyp ansehen
Öffne einfach `public_html/index.html` direkt im Browser oder veröffentliche den Ordner `public_html` kostenlos per **Cloudflare Pages / Netlify** (auch mit privatem Repo) oder **GitHub Pages** als Vorschau für den Vorstand.

## Mit eigenem Git-Repository (z. B. GitHub) verbinden

```bash
git remote add origin https://github.com/<DEIN-USER>/<DEIN-REPO>.git
git push -u origin main
```

## Späteres Deployment auf Hostinger
1. Im Hostinger hPanel unter **Erweitert → Git** dieses Repository verbinden (Branch `main`).
2. `database/schema.sql` in phpMyAdmin importieren.
3. `config/config.example.php` auf dem Server als `config/config.php` speichern und DB-/API-/SMTP-Daten eintragen.
4. Cronjob für `cron/sync_donations.php` (alle 10 Minuten) aktivieren.
