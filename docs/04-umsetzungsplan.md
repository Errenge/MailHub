# 04 – Detaillierter Umsetzungsplan (Block für Block)

Dieser Plan konkretisiert die MVP-Meilensteine aus `01-projektplan.md` in kleine,
einzeln freigebbare Blöcke. Jeder Block ist so geschnitten, dass er für sich
lauffähig, testbar und reviewbar ist. Reihenfolge und Zuschnitt können wir vor
Beginn eines Meilensteins gemeinsam anpassen.

**Leitplanken für alle Blöcke:**
- Single-User-MVP (ADR 0006): ein Admin-Konto, keine Registrierung; alle App-Routen
  nur eingeloggt erreichbar (ab Block 7), davor ausschließlich lokale Bindung an
  `127.0.0.1`.
- Neue Composer-Pakete werden erst im Block eingeführt, der sie braucht – jeweils mit
  kurzer Begründung (Regel 10 aus `02-regeln.md`), nicht auf Vorrat.
- Keine echten Zugangsdaten oder Provider-Aufrufe in Tests/CI; IMAP/SMTP/OAuth werden
  dort gefälscht bzw. gemockt.

## Arbeitsweise pro Block

1. **Plan als Grundlage:** Der freigegebene Block-für-Block-Plan ist die Grundlage;
   keine zusätzliche Start-Freigabe pro Block. Bei Unklarheiten, Risiken oder
   Abweichungen vom Plan vorher kurz nachfragen.
2. **Umsetzung:** Im Container (`docker compose exec -T php …`), nur der Umfang des
   Blocks – keine Vorgriffe auf spätere Blöcke.
3. **Selbstprüfung:** `composer check` (ab Block 2) grün, manuelle Smoke-Tests,
   Doku/ADRs aktualisiert.
4. **Review:** Frischer, read-only Review-Agent mit leerem Kontext prüft **alle**
   Änderungen inkl. neuer Dateien (`git status --untracked-files=all`,
   `git diff main`, neue Dateien lesen). Befunde beheben, erneut prüfen.
5. **Prüfung/Freigabe durch den Betreiber:** Fertigen Block vorlegen (Ziel, Dateien, Tests,
   Entscheidungen, offene Punkte). Erst nach Freigabe: englische Commits auf dem
   Feature-Branch, Merge in `main` (bis Block 20 lokal; ab Block 21 Push + PR).
   Deploy nur von grünem `main`.
6. **Direkt weiter:** Nach dem Merge direkt den nächsten Block aus dem Plan
   erarbeiten, bis er fertig und reviewt ist, dann wieder zur Prüfung vorlegen.
   `main` bleibt nach jedem Block lauffähig.

---

## Meilenstein 1 – Projekt-Setup

### Block 0 – Regeln, Doku, Detailplan (aktuell in Arbeit)

- `AGENTS.md`, `docs/01`–`04`, ADRs 0001–0006, README-Update, `.gitignore`.
- Ergebnis: verbindliche Arbeitsregeln und Planungsgrundlage, noch kein Code.

### Block 1 – Docker-Grundgerüst + Symfony-Skeleton

**Ziel:** Die App läuft lokal im Container unter <http://127.0.0.1:8081>, Tailwind
baut, der Worker-Container startet (Platzhalter), `/health` bestätigt die
DB-Verbindung.

**Schritte:**
1. `docker/php/Dockerfile` (php:8.4-fpm-alpine + intl, pdo_pgsql, pgsql, sodium, zip,
   mbstring, opcache, Composer), `docker/nginx/default.conf`; `.gitattributes` mit
   `eol=lf` für Skripte/Dockerfile (Windows-Checkout darf Init-Skripte nicht in CRLF
   umwandeln).
2. `docker-compose.yml` mit php, nginx (127.0.0.1:8081), db (postgres:17-alpine,
   127.0.0.1:5433, Volume `db-data`, Healthcheck, `env_file: .env.docker`) und worker
   (gleiches PHP-Image, in Block 1 Platzhalter-Command `tail -f /dev/null`; wird in
   Block 6 auf `messenger:consume async` umgestellt); `APP_ENV` nicht im Compose-File
   setzen. `.env.docker.example` als Vorlage, `.env.docker` lokal gitignored.
3. `docker/postgres/init/`-Skript: legt DB `mailhub_test` inkl. Rechten für die
   App-Rolle an (Dev-DB `mailhub` über `POSTGRES_DB`).
4. `.env` mit Platzhaltern (`DATABASE_URL`, `APP_ENV=dev`, `APP_SECRET`-Platzhalter,
   `APP_ENCRYPTION_KEY`-Platzhalter **ungültig/leer**, damit kein versehentlich
   gültiger Key eingecheckt wird); lokale Werte in `.env.local` (gitignored).
5. Symfony-7.4-Skeleton im Container in einem temporären Verzeichnis erzeugen und in
   den Repo-Root mergen, ohne bestehende Dateien (`AGENTS.md`, `docs/`, `README.md`,
   `.gitignore`) zu überschreiben. Benötigte Pakete für diesen Block (jeweils mit
   Begründung): framework-bundle, twig-bundle, asset-mapper, console, dotenv, runtime,
   yaml, translation, doctrine-bundle, doctrine-migrations-bundle, stimulus-bundle,
   ux-turbo, tailwind-bundle.
6. Tailwind v4 einbinden (`assets/styles/app.css`, `importmap.php`,
   `templates/base.html.twig`), Startseite mit deutscher Übersetzung über
   `translations/messages.de.yaml`.
7. `GET /health` (Controller + Route): prüft DB-Verbindung (`SELECT 1`) und liefert
   JSON `{"status":"ok"}` bzw. 503 bei Fehler; keine internen Details im Body.
8. Worker-Service als Platzhalter starten (noch kein Messenger; Umstellung auf
   `messenger:consume async` in Block 6).

**Fertig, wenn:** `docker compose up -d` startet alle Dienste; Startseite lädt;
`/health` liefert 200; Tailwind-Build funktioniert und das kompilierte CSS wird über
nginx/AssetMapper tatsächlich ausgeliefert (Smoke-Test der Asset-URL); Worker-Container
läuft im Platzhalter; README notiert die Container-Befehle; Review-Agent hat geprüft.

**Risiken:** Port-/Volume-Konflikte, PHP-Extension-Builds auf Alpine, Tailwind-Binary-
Download. Bei Problemen im Block lösen, nicht per Host-Abhängigkeit umgehen.

### Block 2 – Qualitätswerkzeuge + CI

**Ziel:** Automatische Qualitätssicherung ab dem ersten Code; `composer check` ist
lokal und in CI grün.

**Schritte:**
1. Dev-Packages (Begründung: Qualitätsregeln): `phpstan/phpstan` (Level max),
   `phpstan/phpstan-symfony`, `phpstan/extension-installer`,
   `friendsofphp/php-cs-fixer` (@Symfony), `phpunit/phpunit`,
   `symfony/browser-kit`, `symfony/css-selector`.
2. Konfigurationen: `phpstan.neon`, `.php-cs-fixer.dist.php`, `phpunit.dist.xml`
   (Test-DB `mailhub_test` via Env); von Symfony generierte Dateien wie
   `config/reference.php` von CS/PHPStan ausnehmen, nicht handändern/nicht committen
   (gitignored; wird je Umgebung neu generiert).
3. `composer`-Skripte: `cs`, `cs:fix`, `stan`, `test`, `check` (cs → stan → test);
   Tests führen Migrationen gegen `mailhub_test` aus.
4. Erste Tests: Unit-Test für `/health` bzw. Smoketest der Route + Kernel-Boot.
5. GitHub-Actions-Workflow `.github/workflows/ci.yml`: Service-Container PostgreSQL
   17, PHP 8.4 mit Extensions, Tailwind-Binary-Cache + Build, Cache-Warmup dev,
   CS, PHPStan, PHPUnit, `composer audit`; Test-DB `mailhub_test` anlegen,
   Test-Env (`APP_ENV=test`, Dummy-`APP_SECRET`, Test-`DATABASE_URL`) setzen (wird
   mit den späteren Blöcken ergänzt, z. B. Test-Krypto-Key in Block 3). Workflow
   wird ab Block 21 aktiv, wenn das Remote existiert.
6. README um Qualitäts-Check und Test-DB ergänzen.

**Fertig, wenn:** `docker compose exec -T php composer check` grün; CI-Datei
syntaktisch korrekt und lokal nachvollziehbar; Review ok.

---

## Meilenstein 2 – Konten-Modell + IMAP-Sync

Leitplanken: Zugangsdaten nur verschlüsselt; TLS mit Zertifikatsprüfung; keine
Mail-Inhalte in Logs; Sync idempotent und verändert nur den lokalen Cache.
Bis Meilenstein 7 läuft die App ausschließlich lokal.

### Block 3 – Verschlüsselungsservice

**Ziel:** Zentrale, getestete Krypto-Komponente für Postfach-Passwörter und Tokens.

**Schritte:**
1. `App\Service\Crypto\EncryptionService` (libsodium `sodium_crypto_secretbox`):
   Schlüssel aus `APP_ENCRYPTION_KEY` (streng base64, exakt 32 Byte), zufällige Nonce
   (`SODIUM_CRYPTO_SECRETBOX_NONCEBYTES`) pro Wert, `encrypt`/`decrypt`, Format
   `nonce || ciphertext` (base64).
2. Fail-fast: Validierung im Konstruktor (Service wird nicht lazy injiziert), sodass
   ein fehlender/ungültiger Schlüssel sofort mit klarer Fehlermeldung abbricht; kein
   Default/Fallback. Gleichzeitig Test-/CI-Betrieb sicherstellen: `.env.test` (committed)
   enthält einen klar als Testwert markierten Dummy-Schlüssel und Dummy-`APP_SECRET`
   (nie produktiv), CI-Workflow bekommt denselben Testwert; lokale gültige Keys werden
   in `.env.local` erzeugt und der Erzeugungsbefehl in README/`.env`-Kommentar
   dokumentiert (ohne echten Key).
3. Unit-Tests: Roundtrip, unterschiedliche Nonces, Tamper-Erkennung, falscher
   Schlüssel, fehlender/ungültiger Schlüssel (fail-fast).
4. ADR 0004 mit tatsächlicher Implementierung abgleichen/ergänzen.

**Fertig, wenn:** Tests grün (inkl. Fehlerfälle), Service ohne UI/DB nutzbar,
`.env` enthält nur ungültige Platzhalter und keine echten Secrets, Review ok.

### Block 4 – Konto-Domäne + CLI

**Ziel:** Konten können lokal per CLI angelegt, angezeigt und entfernt werden;
Zugangsdaten liegen verschlüsselt in der DB.

**Neues Paket (Begründung):** `symfony/uid` (UUID-Entity-IDs für `Account` und
spätere Entities).

**Schritte:**
1. Enums: `MailProvider` zunächst `gmx`, `custom` (Gmail/Outlook-Presets folgen in
   Block 18/19), `AuthType` zunächst `password` (`oauth2` folgt in Block 17/18),
   `AccountStatus` (connected, disconnected, error), `TlsMode` (`implicit`,
   `starttls`; Pflichtfeld, kein Klartext-Modus).
2. Entities + Repositories + Migration:
   - `Account`: Name, E-Mail-Adresse, Provider, IMAP-Host/Port/TLS-Modus,
     SMTP-Host/Port/TLS-Modus, Auth-Typ, verschlüsselte Zugangsdaten (Passwort bzw.
     später Access-/Refresh-Token + Ablaufdatum; Secret-Spalten als `TEXT`/`BYTEA`
     ausreichend groß für Ciphertext), Status, `lastSyncedAt`, `lastSyncError`
     (technisch, ohne Inhalte), Zeitstempel. Kein `owner`-Feld (Single-User, ADR 0006).
   - Secrets nie in `__toString`, Serialisierung, Debug-Dumps oder Ausgaben; beim
     späteren Wechsel des Auth-Typs werden alte Credentials/Token gelöscht.
3. CLI-Commands: `app:account:add` (interaktiv, Presets, Passwort-Eingabe verdeckt,
   Verschlüsselung), `app:account:list` (ohne Secrets), `app:account:remove --confirm`
   (löscht lokale Daten inkl. späterer Anhangsdateien mit).
4. Tests: Entity-/Repository-Tests, Command-Tests (Verschlüsselung persistiert, keine
   Klartextwerte in DB/Ausgabe/Log, Validierung von Host/Port/Adresse/TLS-Modus).

**Fertig, wenn:** Migration sauber läuft, CLI-Roundtrip getestet, keine Secrets in
Logs/Ausgaben/DB-Klartext, Review ok.

### Block 5 – IMAP-Bibliothek + Verbindungstest

**Ziel:** Belastbare Entscheidung für die IMAP-Bibliothek und eine gekapselte
Verbindungsschicht mit TLS.

**Schritte:**
1. **Recherche + ADR:** `webklex/php-imap` vs. `ddeboer/imap` (Stand PHP 8.4,
   Wartung, OAuth2/XOAUTH2-Unterstützung, MOVE/UIDPLUS/CONDSTORE/IDLE, Lizenz,
   Testbarkeit). Tendenz: pure-PHP-Bibliothek prüfen, da `ext-imap` in PHP 8.4
   deprecated/ausgelagert ist – im Block anhand aktueller Quellen verifizieren;
   gewählte Bibliothek mit Begründung als Dependency aufnehmen.
2. Interface `MailboxClientInterface` (Ordner listen inkl. SPECIAL-USE-Attribute,
   Nachrichten-Header holen, Body/Anhang holen, Flags, spätere Aktionen) + konkrete
   Implementierung; TLS mit Zertifikatsprüfung, niemals deaktivieren; Timeouts;
   Fehler in eigene Exception-Typen mit technischem Code (ohne Inhalte/Secrets).
3. Verbindungstest via `app:account:test {id}`: Login, Ordnerliste abrufen, Ergebnis
   ausgeben; Fehler verständlich, ohne sensible Daten.
4. Fake-/Stub-Client für Tests (Grundlage für Block 6); Unit-Tests der Fehlerabbildung;
   optional Integrationstest gegen lokalen Test-IMAP-Container (z. B. GreenMail/
   Dovecot), falls ohne großen Aufwand machbar.

**Fertig, wenn:** ADR beschlossen, Login gegen Testkonto/Testserver funktioniert
(oder mit Fake-Client abgedeckt ist), keine Secrets in Logs, Tests + Review ok.

### Block 6 – Ordner/Nachrichten-Schema + Sync-Worker

**Ziel:** Periodischer und manueller, inkrementeller Sync holt Ordner und
Nachrichten(-Header) ins lokale PostgreSQL – idempotent, gegen parallele Läufe
geschützt, über Messenger-Worker.

**Neue Pakete (Begründung):** `symfony/messenger`, `symfony/doctrine-messenger`
(async Transport über DB), `symfony/scheduler` (periodischer Sync-Trigger),
`symfony/lock` + Doctrine-DB-Store (Cross-Process-Lock pro Konto, geteilt zwischen
FPM und Worker).

**Schritte:**
1. Entities + Migration:
   - `Folder`: Account, Name, Delimiter, Spezialrolle (inbox, sent, drafts, trash,
     archive, spam, other) per RFC 6154 SPECIAL-USE mit Namens-Fallback, `uidValidity`,
     `uidNext`, `highestModseq` (optional), `lastSyncedAt`, eindeutig pro
     (Account, Name).
   - `Message`: Account, Folder, UID, Message-ID, Betreff, Absender/Empfänger
     (From/To/Cc/Reply-To, strukturiert bzw. JSON), `inReplyTo`, `references`
     (für Antworten/Threading, Block 15/16), Datum, Snippet, Flags (gelesen,
     markiert), Größe, `hasAttachments`, Zeitstempel; eindeutig pro (Folder, UID),
     UIDVALIDITY-abhängig neu aufbauen. Body-Cache-Spalten folgen in Block 11.
   - `Attachment`: Metadaten (Dateiname, MIME-Typ, Größe, Content-ID, Inline-Flag,
     späterer Storage-Pfad in Block 11).
2. Messenger + Scheduler: Doctrine-Transport inkl. `messenger_messages`-Migration und
   Failed-Transport; `SyncAccountMessage` trägt **nur die Account-ID** (keine Inhalte/
   Secrets im Queue-Payload); Handler nutzt DB-basierten Cross-Process-Lock pro Konto
   (`symfony/lock`, DoctrineDbalStore oder PostgreSQL-Advisory-Lock) und überspringt
   den Lauf, wenn bereits ein Sync läuft („Sync jetzt“ + Scheduler + manueller Lauf
   dürfen sich nicht überlappen). Scheduler (`symfony/scheduler`) stößt den Sync in
   einem per Env konfigurierbaren Intervall an (Default z. B. 5 Minuten);
   Compose-Service `scheduler` konsumiert `scheduler_default`; Retry-Limit/
   Fehlerbehandlung (Account-Status `error`, technische Fehlermeldung ohne Inhalte).
3. Sync-Service (nutzt `MailboxClientInterface`):
   - Ordnerliste holen (anlegen/aktualisieren, Spezialrollen aktualisieren,
     verschwundene Ordner markieren), UIDVALIDITY prüfen; bei Wechsel lokalen
     Ordner- oder Inhaltsstand inkl. späterer Anhangsdateien verwerfen und neu aufbauen.
   - Abgleich pro Ordner: UID-Bestand ermitteln (`UID SEARCH ALL` in Batches; bei
     CONDSTORE-Unterstützung `CHANGEDSINCE`/`HIGHESTMODSEQ`, sonst Header-Diff),
     neue Header laden, verschwundene/verschobene UIDs lokal entfernen (inkl.
     späterer Dateien), Flag-Änderungen aktualisieren, UID-Grenzen/Batches begrenzen,
     Nachrichten idempotent upserten.
   - Commands: `app:sync:account {id}` und `app:sync:run` (alle Konten, vom Scheduler
     bzw. manuell nutzbar).
4. Tests mit Fake-Client: Erstsync, Zweitsync ohne Dubletten, neue Mail, verschwundene
   und verschobene UID, Flag-Änderung, UIDVALIDITY-Wechsel, Ordner verschwindet,
   Lock-Contention (zwei parallele Läufe → einer übersprungen), Fehlerfall/Retry,
   Queue-Payload enthält keine Secrets/Inhalte.

**Fertig, wenn:** Ein Testkonto (GMX/eigene Domain per App-Passwort oder lokaler
Test-IMAP) synchronisiert; zweiter Lauf erzeugt keine Dubletten; Scheduler stößt
Sync an; Lock verhindert parallele Läufe; Tests + Review ok.

**Hinweis:** Bodies/Anhänge folgen erst bei Bedarf (Block 11). OAuth2-Konten folgen
in Meilenstein 6.

---

## Meilenstein 3 – Basis-Login, UI, Unified Inbox, Lesen, Suche

Ab hier enthält die UI echte Maildaten – deshalb Basis-Login vor der ersten
Mail-Ansicht (lokal gebunden). 2FA folgt in Meilenstein 7.

### Block 7 – Basis-Login (User, Session, CSRF, Throttling)

**Ziel:** MailHub ist mit dem einen Admin-Konto geschützt; Form-Login/Logout sicher.

**Neue Pakete (Begründung):** `symfony/security-bundle` (Login/Session/
`access_control`), `symfony/rate-limiter` (Login-Throttling).

**Schritte:**
1. `User`-Entity (Benutzername/E-Mail, Passwort-Hash, `ROLE_USER`/Admin, aktiv,
   Zeitstempel), Repository, Migration; PasswordHasher (Symfony `auto`). Kein
   Registrierungs-Flow, keine Einladungen (ADR 0006).
2. Login-Formular als Twig-Formular mit `csrf_token()` (Symfony-Form/Validator folgen
   in Block 9) + Logout mit CSRF, Session-Cookie-Konfiguration (`HttpOnly`,
   `SameSite=Lax`, `Secure` auto), Login-Throttling über RateLimiter, `access_control`
   (alles außer Login/Health erfordert Login).
3. Command `app:user:create` (Passwort verdeckt eingeben, Hash speichern);
   optional Passwort-Änderung per Command für lokale Verwaltung.
4. Security-Header-Grundlage (X-Content-Type-Options, Referrer-Policy,
   X-Frame-Options/CSP-Vorbereitung), Fehler-Views ohne Stacktraces in Prod.
5. Tests: Login/Logout, falsches Passwort + Throttling, geschützte Route redirected
   zu Login, CSRF-Schutz, keine offene Registrierung.

**Fertig, wenn:** Ohne Login kein Zugriff auf App-Routen; Login/Logout/Throttling
getestet; Review ok.

### Block 8 – UI-Shell + i18n

**Ziel:** Gemeinsames, responsives Layout und Übersetzungsstruktur für alle Seiten.

**Schritte:**
1. `templates/base.html.twig` mit semantischem Layout, Navigation (Inbox, Konten,
   Suche, Logout), Flash-Meldungen, Skip-Link, Tailwind/Mobile-first.
2. `translations/messages.de.yaml` + `validators.de.yaml` einrichten, Locale
   Deutsch als Standard, alle sichtbaren Texte über Keys.
3. Twig-Helfer/Partials (Pagination, leere Zustände, Fehlermeldungen, Bestätigungs-
   dialoge), Stimulus/Turbo-Grundsetup, Fokus-/Tastaturfreundlichkeit.
4. Tests: Smoketest der Shell-Route (eingeloggt), Übersetzungs-Keys vorhanden.

**Fertig, wenn:** Layout auf schmalem und breitem Viewport nutzbar, keine
hartkodierten UI-Texte, Review ok.

### Block 9 – Konten- & Ordnerverwaltung im UI

**Ziel:** Konten lassen sich im UI anlegen, bearbeiten, testen und entfernen;
Ordnerbaum pro Konto sichtbar.

**Neue Pakete (Begründung):** `symfony/form`, `symfony/validator`
(Formulare/serverseitige Validierung).

**Schritte:**
1. Kontenliste (Status, letzter Sync, Fehlerhinweis ohne sensible Details),
   Formular zum Anlegen (Presets GMX/eigene Domain; Auth-Typ zunächst nur Passwort –
   OAuth2/weitere Presets folgen in Block 18/19; Host/Port/TLS-Modus; Passwortfelder
   verdeckt und nie vorbelegt), Bearbeiten mit Option „Zugangsdaten unverändert
   lassen“.
2. Test-Verbindung (POST + CSRF, Rate-Limit), Konto entfernen mit Bestätigung inkl.
   Aufräumen lokaler Daten/Anhangsdateien, „Sync jetzt“ explizit als POST + CSRF
   (dispatcht `SyncAccountMessage`, Lock verhindert Doppel-Läufe).
3. Ordnerbaum-Partial pro Konto aus lokaler DB (Spezialrollen, Zähler), Link zur
   gefilterten Nachrichtenliste.
4. Form-Validierung, CSRF, Fehler per Translation-Keys; Tests (Formulare, Auth-Schutz,
   POST+CSRF für Test/Sync/Löschen, Secrets nicht in Antwort/Logs).

**Fertig, wenn:** Konto-CRUD + Verbindungstest + Sync-Anstoß im UI funktionieren,
Ordnerbaum aus DB gerendert wird, Tests + Review ok.

### Block 10 – Unified Inbox + Nachrichtenliste

**Ziel:** Alle Konten/Ordner an einem Ort lesbar; Unified Inbox als Startseite.

**Schritte:**
1. **Semantik festlegen und dokumentieren:** Unified Inbox zeigt Nachrichten aus
   Ordnern mit Spezialrolle `inbox` aller Konten; Sent/Drafts/Trash/Spam/Archive
   sind ausgeschlossen; eigene Ordner sind über die Navigation erreichbar. Gmail-
   „All Mail“/Labels werden nicht als zusätzliche Inbox gewertet (Duplikate
   vermeiden; Details in Block 19 dokumentieren).
2. Query-/Repository-Schicht: paginierte Nachrichtenliste, Filter nach Konto,
   Ordner, ungelesen, Sortierung Datum absteigend; effiziente Indizes in einer
   Migration.
3. Startseite/Unified Inbox (`/`) und Ordneransicht (`/folders/{id}` o. ä.):
   Absender, Betreff, Snippet, Datum, Konto-Kennzeichnung, Ungelesen-/Anhang-
   Marker, Pagination, leere Zustände, responsives Layout (Liste → Detail).
4. Ordner-/Konto-Filter in der Navigation, Zähler (ungelesen) aus DB.
5. Controller-/Repository-Tests inkl. Pagination, Filter und Login-Schutz
   (Single-User: alle Daten gehören dem eingeloggten Admin-Konto).

**Fertig, wenn:** Gesyncte Nachrichten erscheinen in Unified Inbox und Ordner-
ansichten, Filter/Pagination funktionieren, Tests + Review ok.

### Block 11 – Nachrichtendetail + Anhänge

**Ziel:** Nachricht öffnen, Body und Anhänge sicher anzeigen/herunterladen.

**Neue Pakete (Begründung):** `symfony/html-sanitizer` (sicheres Bereinigen von
E-Mail-HTML mit strikter Allowlist).

**Schritte:**
1. Body-/Anhang-Lazy-Load: fehlende Inhalte einmalig per IMAP holen (Timeout,
   verständliche Fehlermeldung, keine Inhalte in Logs), Migration ergänzt Body-Cache
   (`body_text`, `body_html`, `body_fetched_at`). `body_text` wird in der DB gehalten
   und ist durchsuchbar (Block 12); `body_html` wird bereinigt gespeichert/gerendert.
   Anhänge werden als Dateien außerhalb des Webroots (`var/attachments/`, zufällige
   Namen, keine nutzerkontrollierten Pfade) abgelegt.
2. Detailansicht: Header (Von/An/CC, Datum, Betreff), Text- und HTML-Body; HTML über
   Symfony HTML-Sanitizer mit expliziter Allowlist bereinigen: keine `<script>`,
   Event-Handler, Formulare, `<iframe>`/`<object>`/`<embed>`, `<style>`, CSS-`url()`,
   `javascript:`-URLs, Remote-`src`/`srcset`; Remote-Bilder/Tracking-Pixel werden
   nicht geladen (entfernt bzw. Platzhalter), Links mit sicheren `rel`-Attributen.
3. Anhang-Download: geschützter Endpoint (Login), Stream mit
   `Content-Disposition: attachment` (RFC-5987-Dateiname, Header-Injection-Schutz
   durch Bereinigung von CR/LF/Quotes), sicherem Content-Type,
   `X-Content-Type-Options: nosniff`; SVG/HTML/JS nie inline rendern.
4. Aufräumen & Limits (DSGVO/Plattenplatz): Kaskadierendes Löschen von DB-Zeilen und
   Dateien bei Nachricht löschen, UIDVALIDITY-Neuaufbau, Konto-Entfernung und
   verschwundenen Nachrichten; konfigurierbares Cache-Limit/Retention (z. B. max.
   Attachment-Cachegröße, Aufräum-Command) und Tests auf keine verwaisten Dateien.
5. Tests: Sanitizer mit bösartigem HTML (`<script>`, `<img onerror>`, CSS `url()`,
   Remote-Bild), Download-Header/Filename-Bereinigung, Zugriffsschutz, Lazy-Load mit
   Fake-Client, Cleanup/Tests.

**Fertig, wenn:** HTML-Mails sicher dargestellt, Tracking blockiert, Downloads
geschützt, Cleanup nachweisbar, Tests grün, Review ok.

### Block 12 – Suche

**Ziel:** Volltextsuche über lokal vorhandene Nachrichten (Betreff, Absender,
Snippet und bereits geladene Body-Texte).

**Schritte:**
1. PostgreSQL-Volltext: `tsvector`-Spalte/Pfad + GIN-Index per Migration
   (Konfiguration `simple`/`german` kurz evaluieren und im Code/ADR festhalten),
   Trigger oder Aktualisierung beim Speichern/Nachladen des Bodys. Suchbar ist der
   lokal gecachte Text; nicht geladene Bodies werden erst nach dem Öffnen gefunden
   (UI-Hinweis darauf).
2. Such-Service/Repository mit `websearch_to_tsquery`/Parametern, Filter nach
   Konto/Ordner, Pagination, leere/ungültige Suchbegriffe sauber behandeln.
3. Such-UI (Suchfeld in Navigation/Inbox, Ergebnisliste mit sicherer Hervorhebung –
   Escape der Treffer, kein `|raw` auf `ts_headline`-Ausgabe), Zurück zur Suche,
   deutsche Texte über Keys.
4. Tests: Treffer/Nicht-Treffer, Sonderzeichen/Injection-Versuch, XSS-Payloads in
   Betreff/Snippet/Body bei der Hervorhebung, Filter, Pagination, Body wird nach
   Lazy-Load gefunden.

**Fertig, wenn:** Suche schnell und korrekt auf gesyncten/lokal gecachten Daten,
Tests + Review ok.

---

## Meilenstein 4 – Verschieben/Löschen

### Block 13 – Mail-Aktions-Service (IMAP)

**Ziel:** Getestete, sichere Aktionslogik für Verschieben, Löschen und Flags –
ohne versehentlichen Datenverlust an anderer Stelle.

**Schritte:**
1. `MailActionService` (nutzt `MailboxClientInterface`):
   - Verschieben: bevorzugt `UID MOVE` (RFC 6851). Fallback nur mit UIDPLUS
     (RFC 4315): `UID COPY` + `UID STORE +FLAGS \Deleted` + `UID EXPUNGE` (gezielt
     auf die UID(s)). **Niemals globales `EXPUNGE`** (würde von anderen Clients
     markierte Nachrichten mitlöschen). Unterstützt der Server weder MOVE noch
     UIDPLUS, wird der Fallback sicher abgelehnt und die Einschränkung gemeldet/
     dokumentiert.
   - Löschen: Standard = in Papierkorb verschieben (Spezialrolle `trash` des Kontos);
     endgültiges Löschen = `UID STORE +FLAGS \Deleted` + `UID EXPUNGE` (UIDPLUS),
     sonst abgelehnt; explizite Bestätigung.
   - Flags: gelesen/ungelesen, markiert (STAR). Archivieren ist nicht Teil des MVP
     (später).
2. Lokaler Cache wird nach Erfolg transaktional nachgeführt (Ordner/UID/Flags),
   inkl. Datei-Cleanup bei Löschen/Verschieben; bei Fehler bleibt der DB-Stand
   unverändert und der Fehler wird technisch gemeldet.
3. Nur POST/DELETE mit CSRF, nie per GET; Account-Status/Fehlerbehandlung;
   Rate-Limit für Aktionen.
4. Tests mit Fake-Client: Erfolg, MOVE-Fallback mit UID EXPUNGE, kein globales
   EXPUNGE, Fehler, fehlende UIDPLUS-Unterstützung, Zielordner ungültig,
   Cache-/Datei-Konsistenz.

**Fertig, wenn:** Aktionslogik per Service getestet (inkl. Sicherheits-Fallbacks),
Tests + Review ok.

### Block 14 – Aktions-UI (Verschieben, Löschen, Flags)

**Ziel:** Nutzer kann Nachrichten aus Liste/Detail verschieben, löschen und
markieren – mit klarer Bestätigung und Feedback.

**Schritte:**
1. Einzel-Nachrichten-Aktionen (Mehrfachauswahl ist nicht MVP, später): Verschieben-
   Zielordner-Auswahl (aus lokalen Ordnern), Löschen mit Bestätigungsdialog
   (Papierkorb vs. endgültig), Gelesen/Ungelesen/Markiert umschalten.
2. Fehler-/Erfolgs-Flash-Meldungen über Translation-Keys, UI-Zustand aktualisiert
   (Turbo/Reload), Barrierefreiheit (Fokus, Dialoge per Tastatur).
3. Controller-/Funktionstests: CSRF-Pflicht, Methode POST/DELETE, Login-Schutz,
   Flash/Redirect, kein GET-Trigger.

**Fertig, wenn:** Aktionen im UI zuverlässig funktionieren, Bestätigungen
vorhanden, Tests + Review ok.

---

## Meilenstein 5 – Senden (SMTP)

### Block 15 – Senden-Kern + Anhang-Validierung

**Ziel:** Nachrichten sicher per SMTP des Kontos versenden, inkl. Antworten und
Anhängen; ohne UI sendbar (Service/Command).

**Neue Pakete (Begründung):** `symfony/mailer`, `symfony/mime`
(SMTP-Versand/MIME-Aufbau inkl. Anhänge).

**Schritte:**
1. SMTP-Transport pro Konto (TLS mit Zertifikatsprüfung, Zugangsdaten aus
   `EncryptionService`), From/Reply-To/Message-ID/Headers korrekt.
2. `MailSendService`: Text- und HTML-Alternative (HTML nur aus sicheren Quellen bzw.
   eigenem Template), Anhänge als MIME, Gesamtgrößenlimit, Rate-Limit pro Konto.
   Antworten/Weiterleiten nutzt `In-Reply-To`/`References`/`Reply-To` aus Block 6.
3. Anhang-Upload-Validierung: erlaubte Typen (MIME **und** Extension, kein
   SVG/HTML/JS), Größenlimit, temporäre Ablage außerhalb Webroot mit zufälligen
   Namen, Löschen nach Versand/Fehler.
4. Speichern in „Gesendet“ via IMAP `APPEND`; Fehler beim APPEND separat melden,
   Versand nicht doppelt auslösen.
5. Tests: Transport-Mock (keine echten Mails), Header/Threading, Anhänge,
   Validierungsfehler, Rate-Limit, keine Secrets/Inhalte in Logs.

**Fertig, wenn:** Versand-Service/Command mit Transport-Mock getestet ist (Header,
Anhänge, Threading, Validierung, Sent-APPEND-Fehlerpfad) und keine Secrets/Inhalte
in Logs landen; Review ok.

### Block 16 – Verfassen/Antworten-UI

**Ziel:** Mails im UI schreiben, antworten, weiterleiten und senden.

**Schritte:**
1. Verfassen-Formular (An, CC/BCC optional, Betreff, Text; Kontoauswahl),
   Antworten/Weiterleiten aus Detailansicht mit vorbelegten Feldern und Zitat.
2. Anhang-Upload über Formular, Entfernen vor Versand, Größen-/Typfehler als
   deutsche Meldungen; CSRF, Rate-Limit, Validierung.
3. Bestätigung/Erfolgsmeldung, Entwurf nur im Session-/Formularzustand (kein
   IMAP-Draft-Sync im MVP – später), mobile-first Layout, Tastaturbedienung.
4. Controller-/Funktionstests: CSRF, Validierung, Versand-Mock, Fehlerpfade.

**Fertig, wenn:** Senden/Antworten/Weiterleiten mit Anhängen im UI funktioniert
(mindestens gegen lokalen SMTP-Testdienst), Tests + Review ok.

---

## Meilenstein 6 – OAuth2 + App-Passwörter

### Block 17 – OAuth2-Kern (Google/Microsoft)

**Ziel:** OAuth2-Autorisierung und Token-Handling stabil, verschlüsselt, über
Prozessgrenzen sicher und ohne Refresh-Races.

**Neue Pakete (Begründung):** `symfony/http-client` (OAuth-/Token-Requests) und eine
gepflegte OAuth2-Client-Bibliothek (z. B. `league/oauth2-client` bzw. Providers,
Auswahl im Block recherchieren und per ADR begründen).

**Schritte:**
1. Provider-Konfiguration (Google + Microsoft/Azure): Endpoints, minimale Scopes
   (Google: `https://mail.google.com/` für IMAP/SMTP; Microsoft: `offline_access`,
   `IMAP.AccessAsUser.All`, `SMTP.Send`, Tenant konfigurierbar – im Block gegen
   aktuelle Provider-Doku prüfen), Client-ID/Secret nur per Env, Redirect-URIs exakt
   registriert, Rate-Limit auf Callback/Token-Endpunkten.
2. OAuth-Flow: Autorisierungscode + PKCE für alle Provider, session-gebundenes
   einmaliges `state`, Code-Tausch, Fehlerbehandlung (Zugriff verweigert, ungültiger
   State, abgelaufener Code).
3. Token-Service: Access-/Refresh-Token verschlüsselt speichern (Block 3, Spalten
   groß genug), Ablaufdatum; Refresh-Lock **cross-process** (DB-basierter
   `symfony/lock`, geteilt zwischen PHP-FPM und Worker; kein lokaler In-Memory-Lock),
   nach Erwerb Ablaufdatum erneut prüfen (Double-Check); transiente Fehler mit
   Backoff/Retry, `invalid_grant` → Konto `disconnected` mit Reconnect-Hinweis, kein
   Endlos-Retry. Queue-Payloads/Logs ohne Token/Inhalte.
4. Tests mit gemocktem HTTP-Client: Flow, State/PKCE, Token-Refresh,
   abgelaufenes/ungültiges Token, Verschlüsselung, paralleler Refresh (Lock),
   Double-Check, Backoff vs. `invalid_grant`, keine Secrets in Logs/Queue.

**Fertig, wenn:** Alle OAuth-Kern-Tests (Flow, State/PKCE, Cross-Process-Lock,
Refresh, invalid_grant, Backoff) mit gemocktem HTTP-Client grün sind, ADR für
Bibliothek/Scopes/Tenant steht, keine Secrets in Logs/DB-Klartext; Review ok.

### Block 18 – OAuth2-UI + Integration in IMAP/SMTP

**Ziel:** Gmail-/Outlook-Konten lassen sich im UI verbinden, synchronisieren und
zum Senden nutzen; Reconnect funktioniert.

**Schritte:**
1. Verbinden-Button/Redirect + Callback-Route (CSRF/State, Rate-Limit), Statusanzeige,
   Reconnect und Trennen; Auth-Typ im Kontoformular (OAuth2 vs. Passwort), `AuthType`
   um `oauth2` erweitern, Provider `gmail`/`outlook` ergänzen; beim Wechsel des
   Auth-Typs alte Credentials/Token löschen.
2. IMAP/SMTP-Authentifizierung per XOAUTH2 mit gültigem Access-Token (Bibliothek
   aus Block 5 entsprechend prüfen bzw. Adapter ergänzen), Token-Refresh vor
   Verbindungsaufbau; fehlende Scopes verständlich melden.
3. Sync, Aktionen und Senden funktionieren für beide Auth-Typen; Tests mit
   Fakes/Mocks (keine echten Provider-Calls in CI).

**Fertig, wenn:** OAuth2-Konto lässt sich (gegen Mocks/Testserver) verbinden,
trennen und reconnecten; XOAUTH2-Pfad für IMAP/SMTP sowie Auth-Typ-Wechsel
(inkl. Credential-Löschung) sind getestet; Review ok.

### Block 19 – Provider-Presets + App-Passwort-Feinschliff

**Ziel:** GMX/eigene Domain/Gmail/Outlook sind mit sinnvollen Voreinstellungen
und klaren Hinweisen nutzbar.

**Schritte:**
1. Presets für Host/Port/TLS-Modus, Hinweis auf App-Passwörter bei GMX bzw. Google
   (Testing-Modus/7-Tage-Refresh-Token-Risiko dokumentieren), Test-Verbindung mit
   klaren Fehlermeldungen.
2. Doku/ADR zu Provider-Eigenheiten (Gmail Labels/„All Mail“/Trash-Semantik,
   Microsoft OAuth2, SPECIAL-USE-Abweichungen) und offene Punkte
   festhalten.
3. Tests der Presets/Validierung; Regressionstest Konto anlegen/verbinden.

**Fertig (Meilenstein 6), wenn:** Mindestens ein Gmail- oder Outlook-Konto per
OAuth2 und ein GMX/eigene-Domain-Konto per App-Passwort vollständig funktionieren
(verbinden, syncen, lesen, verschieben/löschen, senden) und die Presets/Tests grün
sind; Review ok.

---

## Meilenstein 7 – 2FA, Deployment, Hardening

### Block 20 – 2FA + Security-Header/Prod-Härtung

**Ziel:** Login mit zweitem Faktor; HTTP-Sicherheitsheader und Prod-Defaults.

**Neue Pakete (Begründung):** 2FA-Bundle (z. B. `scheb/2fa-bundle`, im Block
aktuell prüfen/ADR) und lokale QR-Code-Erzeugung (z. B. `endroid/qr-code` oder
lokale JS-Bibliothek; kein externer QR-Dienst).

**Schritte:**
1. 2FA (TOTP): Setup mit lokal erzeugtem QR-Code, Bestätigung, Backup-Codes (nur
   gehasht), Recovery, Rate-Limit, Pflicht für Login. Das TOTP-Secret wird mit dem
   `EncryptionService` verschlüsselt gespeichert. Erst-Login-Gate: solange 2FA nicht
   eingerichtet ist, führt der Login in den Einrichtungs-Flow (kein Zugriff auf
   Maildaten). Verlorenes Gerät: CLI-Reset `app:user:2fa:reset` (nur mit Shell-
   Zugang) + Backup-Code-Recovery. Tests für Login mit/ohne 2FA, Setup-Gate,
   Backup-Code, falsche Codes, CLI-Reset, Rate-Limit.
2. Security-Header-Middleware/Config: CSP (ohne unsicheres Inline-JS außer
   notwendigem Nonce), HSTS (nur HTTPS/Prod), X-Content-Type-Options,
   Referrer-Policy, X-Frame-Options/CSP `frame-ancestors 'none'`.
3. Prod-Konfiguration: `APP_ENV=prod`, Fehler-Views ohne Details, Logging ohne
   PII/Mailinhalte, Cookies `Secure`, Sessions persistent/konfiguriert,
   `trusted_proxies`/`trusted_hosts` vorbereitet.
4. Tests: Header-Prüfung, Redirect/HTTPS-Verhalten, 2FA-Flow, Logs ohne Secrets.

**Fertig, wenn:** Login ohne abgeschlossene 2FA-Einrichtung keinen Mailzugriff hat,
TOTP-/Backup-Code-/Reset-Tests grün sind, Security-Header und Prod-Defaults getestet
sind, Logs keine Secrets enthalten; Review ok.

### Block 21 – Remote/CI + Produktions-Deployment + Backup

**Ziel:** MailHub läuft auf kleinem Server mit HTTPS, CI ist aktiv und Backups sind
getestet.

**Schritte:**
1. **Remote + CI zuerst:** GitHub-Repo `Errenge/MailHub` (privat) anlegen, Remote
   verbinden, Branch pushen, Pull Request stellen, CI aktivieren (Block-2-Workflow
   inkl. `composer audit` und Test-Env); ab hier gilt PR-Flow, Deploy nur von grünem
   `main` (ADR 0005).
2. Prod-Docker-Setup (z. B. `docker-compose.prod.yml` + gehärtete nginx-/PHP-
   Konfiguration, Reverse Proxy/TLS z. B. Caddy/nginx auf dem Host), nur 80/443
   öffentlich (DB-Port 5433 und PHP-FPM nicht nach außen), Env-Secrets nur auf dem
   Server, Volumes für DB und Anhangsdateien (`attachments-data`), Ressourcen-Limits,
   tatsächliche `trusted_proxies`/`trusted_hosts`-Werte, Prod-Sessions persistent.
3. Build/Deploy-Runbook: Tailwind-Build, `asset-map:compile`, Cache-Warmup/-Clear,
   Migrationen mit **vorherigem verschlüsselten Backup**, Worker- und Scheduler-
   Neustart, Healthcheck; Rollback = Code-Rollback + Restore des Dumps (Doctrine
   `down` ist keine Garantie).
4. Backups: nächtlicher verschlüsselter PostgreSQL-Dump **plus** Anhangs-Volume
   (EU-Speicherort), Scheduler (cron/systemd-Timer), Restore-Anleitung + einmal
   getesteter Restore. **Getrennt und sicher verwahrt:** `APP_ENCRYPTION_KEY` (ohne
   ihn sind gespeicherte Konto-Zugangsdaten nach einem Restore unbrauchbar) und der
   Backup-Verschlüsselungsschlüssel – beide nicht im selben Backup/Repo wie die Dumps.
5. Sicherheits-Checkliste: Firewall/SSH-Härtung, HTTPS-Zwang, CSP mit
   AssetMapper/importmap/Turbo verifizieren, Rate-Limits, Logging, DSGVO-
   Löschkonzept (Konto-Entfernung löscht lokale Daten, Anhangsdateien und
   verschlüsselte Zugangsdaten; Backup-Aufbewahrung dokumentiert), OAuth-Redirect-URIs
   für Prod registrieren.
6. Handy-Test: Zugriff über HTTPS, responsive UI, Login + 2FA.

**Fertig, wenn:** Repo auf GitHub, CI grün; App per HTTPS erreichbar; Deploy inkl.
Migration und Rollback/Restore einmal nachweislich getestet; Worker + Scheduler
laufen; nur 80/443 öffentlich; Backup-Restore geklappt; Handy-Zugriff mit 2FA
funktioniert; Review ok.

### Block 22 – MVP-Abnahme + Feinschliff

**Ziel:** MVP vollständig, dokumentiert und abgenommen.

**Schritte:**
1. End-to-End-Smoke-Test über alle Kernflüsse mit Testkonten (verbinden, syncen,
   Unified Inbox, lesen, suchen, verschieben, löschen, senden, reconnect).
2. Offene TODOs/Risiken aus ADRs prüfen, Doku (README, Betrieb, Backup/Restore,
   bekannte Einschränkungen) finalisieren, ggf. ADRs nachziehen.
3. Barrierefreiheits-/Mobile-Pass über die Hauptseiten, Fehlermeldungen und
   Übersetzungen prüfen.
4. Git-Tag `v0.1.0` auf grünem `main` (per PR), Status in AGENTS/README aktualisieren.

**Fertig, wenn:** Alle MVP-Flüsse auf dem Server funktionieren, Backups getestet,
Doku aktuell, Review-Agent und Betreiber abgenommen haben.

---

## Querschnitt: Tests, Doku, Entscheidungen, Datenhaltung

- **Teststrategie:** Unit-Tests für Krypto, Sync-Logik, Parsing, Suchlogik,
  Aktionslogik, OAuth-Token/Refresh; Funktionstests für Auth, Formulare, CSRF,
  Login-Schutz, UI-Flüsse; externe Provider (IMAP/SMTP/OAuth) in Tests immer
  gefälscht/gemockt, optional Integrationstests gegen lokale Testdienste. Keine
  echten Zugangsdaten in Tests, Fixtures oder Seeds; Demo-Daten nur dev/test.
- **Datenhaltung & Aufräumen:** Bodies (Text/HTML) in PostgreSQL, Anhänge als Dateien
  außerhalb des Webroots (`var/attachments/`, Prod-Volume). Kaskadierendes Löschen
  von Zeilen + Dateien bei Nachricht/Ordner/Konto/UIDVALIDITY; Größenlimits und
  Retention für den Anhangs-/Body-Cache; beides in Backup/Restore (Block 21) und
  DSGVO-Löschkonzept einbezogen.
- **ADRs:** IMAP-Bibliothek (Block 5), Suchkonfiguration (Block 12), OAuth-
  Bibliotheken/Provider/Scopes/Tenant (Block 17), 2FA-Paket/QR (Block 20), Deployment/
  Reverse Proxy (Block 21). Bestehende ADRs bei Bedarf aktualisieren.
- **Doku pro Block:** README/Betriebshinweise und `docs/` aktuell halten, neue
  Befehle/Routen dort nennen.
- **Scope-Disziplin (bewusst nicht im MVP, spätere Freigabe):** Entwurfs-Sync,
  Kalender/Kontakte, Labels-UI, IMAP IDLE/Push, PWA/Offline, Mehrbenutzer-Betrieb,
  Archivieren-Aktion, Mehrfachauswahl, Filterregeln. Zuerst MVP.
