# MailHub

Persönlicher, selbst gehosteter E-Mail-Aggregator: mehrere Postfächer an einem Ort – im Web und auf dem Handy.

## Ziel

- Mehrere E-Mail-Konten zentral verwalten (**Unified Inbox**)
- Konten: **Gmail**, **Outlook/Microsoft 365**, **GMX**; später eigene Domain (IMAP/SMTP)
- Lesen, Suchen, **Verschieben**, **Löschen**, **Senden/Antworten**, Anhänge
- Web-App, responsive/mobile-first, self-hosted auf kleinem Server
- Stabil gegen „Konten ständig entkoppelt“: eigene OAuth-Clients, sauberes Token-Refresh, App-Passwörter wo sinnvoll

## Nicht-Ziele (MVP)

- Kein eigener Mailserver (Mails bleiben bei den Providern)
- Kein Kalender/Kontakte (später)
- Kein Spamfilter-Eigenbau
- Kein Mehrbenutzer-Betrieb (Single-User: ein Admin-Konto, keine Registrierung)

## Stack (beschlossen 2026-12-19)

- PHP 8.4 / **Symfony 7.4 LTS**, Twig, Symfony UX (Turbo/Stimulus), Tailwind CSS
  (via `symfonycasts/tailwind-bundle`, kein Node-Build)
- Doctrine ORM, **PostgreSQL 17**
- Symfony Messenger (Sync-Worker)
- IMAP: `directorytree/imapengine` (pure PHP, MIT, ADR 0007); SMTP: Symfony Mailer
- OAuth2 für Gmail/Outlook (Google-/Azure-App), App-Passwörter für GMX/eigene Domain
- Lokal Docker (PHP-FPM, nginx, PostgreSQL, Worker), später kleiner VPS
- GitHub-Repo: `Errenge/MailHub` (öffentlich; CI aktiv)

## Architektur (grob)

1. **Konten**: Provider, Host/Port, Auth-Typ (OAuth2/Passwort), verschlüsselte Tokens
2. **Sync-Worker**: holt Ordner + Nachrichten pro Konto (Messenger-Jobs, Polling), speichert Metadaten/Bodies in lokaler DB
3. **Lokale DB**: Cache für Unified Inbox, Suche, Offline; Mapping Konto/Ordner/UID
4. **Aktionen**: Lesen, Verschieben (IMAP `UID MOVE`, Fallback nur mit UIDPLUS `UID COPY` + `\Deleted` + `UID EXPUNGE`, nie globales `EXPUNGE`), Löschen, Senden (SMTP)
5. **Web-UI**: Unified Inbox, Konto-/Ordnerbaum, Lesen, Verfassen, Suche, responsiv
6. **Auth**: Login für MailHub selbst (2FA), Tokens verschlüsselt, keine Mail-Inhalte loggen

## MVP-Meilensteine

1. Projekt-Setup (Docker, Symfony, DB, CI)
2. Konten-Modell + IMAP-Verbindung + Sync-Worker (erst ein Konto)
3. Basis-Login + UI + Unified Inbox + Lesen + Suche
4. Verschieben/Löschen
5. Senden (SMTP)
6. OAuth2 für Gmail/Outlook, App-Passwörter GMX/eigene Domain
7. 2FA + Deployment auf kleinem Server + Hardening + Handy-Zugriff (HTTPS)

Detaillierter Block-für-Block-Plan: `docs/04-umsetzungsplan.md`.

## Lokale Entwicklung

Voraussetzungen: Docker Desktop (inkl. WSL2) und Git – PHP, Composer und PostgreSQL laufen im Container.

1. `.env.docker` (gitignored) aus `.env.docker.example` anlegen und ein lokales DB-Passwort setzen.
2. `docker compose up -d --build`
3. Werte für `.env.local` erzeugen – im Container:
   - `APP_SECRET`: `docker compose exec -T php php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`
   - `APP_ENCRYPTION_KEY`: `docker compose exec -T php php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"`
4. `.env.local` (gitignored) anlegen – `DATABASE_URL` mit demselben Passwort wie in `.env.docker` (Host `db:5432`):
   ```dotenv
   APP_SECRET=<zufälliger-hex-wert>
   APP_ENCRYPTION_KEY=<base64-kodierte-32-bytes>
   DATABASE_URL="postgresql://mailhub:<lokales-passwort>@db:5432/mailhub?serverVersion=17&charset=utf8"
   # Optional OAuth2 (nur für Gmail-/Outlook-Konten; Redirect-URIs exakt beim Anbieter registrieren):
   OAUTH_GOOGLE_CLIENT_ID=<google-client-id>
   OAUTH_GOOGLE_CLIENT_SECRET=<google-client-secret>
   OAUTH_GOOGLE_REDIRECT_URI=http://127.0.0.1:8081/oauth/callback/google
   OAUTH_MICROSOFT_CLIENT_ID=<microsoft-client-id>
   OAUTH_MICROSOFT_CLIENT_SECRET=<microsoft-client-secret>
   # Microsoft Entra akzeptiert im Portal für HTTP nur localhost (Google auch 127.0.0.1):
   OAUTH_MICROSOFT_REDIRECT_URI=http://localhost:8081/oauth/callback/microsoft
   OAUTH_MICROSOFT_TENANT=common
   ```
5. `docker compose exec -T php composer install` (Abhängigkeiten, falls `vendor/` noch fehlt)
6. Datenbank-Migrationen ausführen: `docker compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction`
7. `.env.test.local` (gitignored) für Tests anlegen – gleiche DB-Zugangsdaten wie `.env.docker`, Host `db:5432`, DB-Name bleibt `mailhub` (Doctrine hängt im Test automatisch `_test` an):
   ```dotenv
   DATABASE_URL="postgresql://mailhub:<lokales-passwort>@db:5432/mailhub?serverVersion=17&charset=utf8"
   ```
8. `docker compose exec -T php php bin/console tailwind:build` (bei CSS-Änderungen `--watch`).
9. App öffnen: <http://127.0.0.1:8081>, Health-Check: <http://127.0.0.1:8081/health>.

## Konten verwalten

Im Web-UI unter <http://127.0.0.1:8081/accounts> lassen sich Konten anlegen,
bearbeiten, testen und entfernen sowie synchronisierte Ordner mit Ungelesen-Zählern
ansehen. Aktionen („Verbindung testen“, „Sync jetzt“, „Entfernen“) sind per POST +
CSRF geschützt; „Entfernen“ nutzt den Bestätigungsdialog und räumt lokale Daten
inklusive Anhangsdateien auf. Passwörter werden nie angezeigt.

**Gmail/Outlook per OAuth2:** Im Kontoformular die Anmeldeart „OAuth2“ wählen
(kein Passwort nötig) und speichern; anschließend in der Kontenliste
„Verbinden“ anklicken und beim Anbieter zustimmen. Voraussetzung sind
Client-ID, Secret und Redirect-URI in `.env.local` bzw. der Server-Umgebung
(siehe „Lokale Entwicklung“; Redirect-URIs müssen exakt beim Anbieter
registriert sein). „Erneut verbinden“ erneuert die Zustimmung, „Trennen“ löscht
die gespeicherten Token; lokale E-Mails bleiben erhalten. Schritt-für-Schritt-
Anleitung für Google Cloud, Microsoft Entra ID, GMX-App-Passwörter und den
SSH-Tunnel für OAuth-Tests auf einem Remote-Server: `docs/05-provider-einrichtung.md`.

Alternativ per Kommandozeile im Container:

- `docker compose exec php php bin/console app:account:add` – fragt interaktiv Name, E-Mail-Adresse, Provider und Passwort (verdeckte Eingabe; ohne `-T` ausführen, damit die Eingabe nicht echoet wird). `gmx` nutzt die Presets `imap.gmx.net:993` (implicit TLS) und `mail.gmx.net:587` (STARTTLS), `gmail` `imap.gmail.com:993` / `smtp.gmail.com:587` (App-Passwort); `custom` fragt IMAP-/SMTP-Host, Port und TLS-Modus ab. **Outlook/Microsoft 365** benötigt zwingend OAuth2 und wird daher in der Web-Oberfläche angelegt und verbunden (`app:account:add` lehnt Outlook ab). Das Passwort wird vor dem Speichern verschlüsselt.
- `docker compose exec -T php php bin/console app:account:list` – listet die Konten ohne Zugangsdaten auf.
- `docker compose exec -T php php bin/console app:account:test <uuid>` – prüft die IMAP-Verbindung (TLS mit Zertifikatsprüfung), listet die Ordner und aktualisiert den Konto-Status (`connected`/`error`, Fehlercode in `lastSyncError`); Zugangsdaten werden nie ausgegeben.
- `docker compose exec -T php php bin/console app:account:remove <uuid> --confirm` – entfernt ein Konto (ohne `--confirm` passiert nichts).
- `docker compose exec -T php php bin/console app:sync:account <uuid>` – synchronisiert Ordner und Nachrichten-Header eines Kontos sofort (synchron).
- `docker compose exec -T php php bin/console app:sync:run` – synchronisiert alle Konten nacheinander.
- `docker compose exec -T php php bin/console app:mail:send <uuid> --to=empfaenger@example.com --subject="Betreff" --text="Text"` – sendet eine E-Mail über den SMTP-Server des Kontos (alternativ `--text-file=<datei>`, `--cc`, `--bcc`, `--reply-to`, `--attach=<datei>` mehrfach, `--in-reply-to`, `--reference`); Anhänge werden geprüft und die temporären Kopien nach dem Versand bzw. Fehler gelöscht (Originaldateien bleiben unverändert), die gesendete Nachricht wird per IMAP `APPEND` im Gesendet-Ordner gespeichert. Limits: `MAIL_SEND_MAX_ATTACHMENT_BYTES` (Standard 10 MiB) und `MAIL_SEND_MAX_MESSAGE_BYTES` (Standard 25 MiB).
- Neue Migrationen immer mit `docker compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction` einspielen; `composer test` migriert die Test-Datenbank automatisch.
- Nachrichteninhalt/Anhänge werden beim Öffnen einer Nachricht einmalig per IMAP geladen und lokal gecacht; Anhänge liegen unter `var/attachments/`. Aufräumen: `docker compose exec -T php php bin/console app:cache:cleanup` (entfernt verwaiste Dateien – inkl. veralteter temporärer Sende-Anhänge unter `var/mail-attachments/` – und alte/überzählige Cache-Inhalte; Grenzen über `ATTACHMENT_CACHE_MAX_BYTES` und `ATTACHMENT_RETENTION_DAYS` in `.env` konfigurierbar).

### Hintergrund-Sync

- Der Compose-Dienst `worker` konsumiert die `async`-Warteschlange (Doctrine-Transport, Tabelle `messenger_messages`).
- Der Dienst `scheduler` stößt alle `SYNC_INTERVAL_SECONDS` (Standard: 300 s, in `.env`) einen Sync aller Konten an.
- Pro Konto verhindert ein PostgreSQL-Advisory-Lock (`symfony/lock`, geteilt zwischen Web, Worker und Scheduler) parallele Sync-Läufe; ein zweiter Lauf wird übersprungen.
- Der Sync ist idempotent: neue Header werden ergänzt, verschwundene UIDs entfernt, Flag-Änderungen übernommen; bei geänderter `UIDVALIDITY` wird der lokale Ordnerinhalt neu aufgebaut. Bei Fehlern wird nur der technische Fehlercode in `lastSyncError` gespeichert.

- Alle PHP-/Composer-/Symfony-Befehle im Container: `docker compose exec -T php …`.
- Datenbank-Port lokal: `127.0.0.1:5433`; die Test-DB `mailhub_test` legt das Init-Skript beim ersten Start an.
- `APP_ENV` nie in `docker-compose.yml` setzen (überschreibt sonst PHPUnit `APP_ENV=test`).

## Qualitätsprüfungen

- `docker compose exec -T php composer check` führt nacheinander aus:
  - **PHP-CS-Fixer** (Code-Stil, `@Symfony` + strikte Typen),
  - **PHPStan** (Level max),
  - **PHPUnit** (Tests gegen die Datenbank `mailhub_test`).
- Einzelbefehle: `composer cs`, `composer cs:fix`, `composer stan`, `composer test`.
- Der CI-Workflow (`.github/workflows/ci.yml`) führt diese Prüfungen plus Tailwind-Build und `composer audit` bei jedem Push/PR aus – aktiv, sobald das GitHub-Repo existiert (Block 21).

## Sicherheit & Produktion

- **2FA-Pflicht:** Jeder Login ohne eingerichtete 2FA führt in `/2fa/setup` (TOTP-QR-Code lokal erzeugt, Backup-Codes einmalig); bis dahin sind Maildaten gesperrt. TOTP-Secret verschlüsselt, Backup-Codes nur gehasht; Details in ADR 0011.
- **Security-Header:** CSP mit Nonce (streng, ohne `unsafe-inline`/`unsafe-eval`), `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP. In `APP_ENV=prod` zusätzlich HTTP→HTTPS-Redirect (308) und HSTS nur über HTTPS.
- **Prod-Konfiguration:** `Secure`-Session-Cookies (`APP_COOKIE_SECURE`, Standard `1`), persistente Datei-Sessions unter `var/share/sessions`, `APP_DEBUG=0` (keine Stacktraces), Logs ohne Secrets. Getrennte Session-Cookie-Namen pro Umgebung (`mailhub_dev_session` in Dev/Test, `mailhub_prod_session` in Prod), damit Dev und Prod auf demselben Hostnamen (unterschiedliche Ports, z. B. `http://<server>:8081/login` und `http://<server>:8082/login`) getrennte Sitzungen behalten. `TRUSTED_HOSTS` (Standard nur `localhost`/`127.0.0.1`/`[::1]`, für Produktion mit der echten Domain als kommagetrennte Regex-Liste überschreiben) und `TRUSTED_PROXIES` (Proxy-IPs/CIDRs, leer = kein Proxy) kommen aus der Server-Umgebung. **Achtung:** Hinter einem TLS-terminierenden Reverse Proxy muss `TRUSTED_PROXIES` die Proxy-IP enthalten, sonst entsteht durch den HTTP→HTTPS-Redirect (`APP_HTTPS_REDIRECT`, Standard `1`) eine Schleife; fehlt die echte Domain in `TRUSTED_HOSTS`, antwortet der Trusted-Hosts-Schutz mit 400. Für eine reine Tailnet-HTTP-Instanz (nur WireGuard, kein öffentliches TLS) können `APP_HTTPS_REDIRECT=0` und `APP_COOKIE_SECURE=0` gesetzt werden; Details und Risiken in `docs/06-betrieb.md`.

## Stolpersteine

- **OAuth**: Google-App im Testing-Modus → Refresh-Token läuft nach 7 Tagen ab; für privat ggf. App-Passwort. Microsoft: Basic Auth abgeschaltet, OAuth2 nötig.
- **Gmail**: Labels ≠ klassische Ordner, „All Mail“, Trash-Semantik
- **Rate-Limits / große Postfächer**: erst Header, Bodies/Anhänge bei Bedarf
- **Sicherheit**: Tokens/Passwörter verschlüsselt, TLS, CSRF, kein Logging von Mail-Inhalten, Backups

## Status

- Stack/Architektur entschieden, Regeln + Doku in `AGENTS.md` und `docs/` (Block 0).
- Block 1 abgeschlossen: Docker-Stack, Symfony-7.4-Skeleton, Tailwind, Startseite und `/health` (siehe „Lokale Entwicklung“).
- Block 2 abgeschlossen: Qualitätswerkzeuge (PHPStan, PHP-CS-Fixer, PHPUnit, `composer check`) + vorbereiteter CI-Workflow.
- Block 3 abgeschlossen: Verschlüsselungsservice (libsodium) für Zugangsdaten/Tokens.
- Block 4 abgeschlossen: Konto-Domäne, Migration und CLI (`app:account:add/list/remove`).
- Block 5 abgeschlossen: IMAP-Bibliothek DirectoryTree ImapEngine (ADR 0007), gekapselter Adapter/Factory, Verbindungstest `app:account:test`.
- Block 6 abgeschlossen: Ordner-/Nachrichten-/Anhang-Schema, Sync-Service mit inkrementellem Abgleich, Messenger-Worker, Scheduler und Konto-Lock (`app:sync:account`, `app:sync:run`).
- Block 7 abgeschlossen: Basis-Login (Admin-Konto per `app:user:create`, Passwort-Reset `app:user:reset-password`, Login/Logout mit CSRF, Login-Throttling, sichere Session-Cookies, Security-Header-Grundlage).
- Block 8 abgeschlossen: UI-Shell mit Basis-Layout, Navigation, Flash-Meldungen, wiederverwendbaren Partials und i18n-Dateien.
- Block 9 abgeschlossen: Konten- & Ordnerverwaltung im UI (Anlegen/Bearbeiten mit Validierung, Verbindungstest mit Rate-Limit, „Sync jetzt“, Entfernen mit Bestätigung und Dateiaufräumen, Ordnerbaum mit Ungelesen-Zählern).
- Zwischenschritt abgeschlossen: Darkmode für die bestehende UI (Systempräferenz + Umschalter im Header/Login, gespeichert in `localStorage`).
- Block 10 abgeschlossen: Unified Inbox als Startseite, Ordneransicht, Konto-/Ungelesen-Filter, Ordner-/Konto-Navigation mit Ungelesen-Zählern, paginierte Nachrichtenliste mit Markern und Indizes.
- Block 11 abgeschlossen: Nachrichtendetail mit sicherem HTML-Sanitizer, Lazy-Load von Body/Anhängen per IMAP, geschütztem Anhang-Download, Aufräumlogik, Cache-Cleanup-Command und Dev-Demo-Datensatz (`app:demo:seed`).
- Block 12 abgeschlossen: Volltextsuche über PostgreSQL (`tsvector`/GIN, `german`-Konfiguration, Trigger), Such-UI mit Konto-/Ordner-Filter, Pagination und sicherer Trefferhervorhebung.
- Block 13 abgeschlossen: Mail-Aktions-Service (IMAP: Gelesen/Ungelesen, Markiert, Verschieben/Löschen mit `UID MOVE` bzw. UIDPLUS-Fallback und gezieltem `UID EXPUNGE`, Cache-/Datei-Nachführung, Konto-Lock).
- Block 14 abgeschlossen: Aktions-UI in Liste/Suche/Detail (Gelesen/Ungelesen, Markiert mit Stern-Marker und Filter „Nur markierte“, Verschieben, Löschen mit Papierkorb-/Endgültig-Bestätigung, POST + CSRF + Rate-Limit, Flash-Meldungen, Demo-Aktionssimulation nur in `dev`/`test`).
- Block 15 abgeschlossen: Senden-Kern + Anhang-Validierung (SMTP mit TLS-Prüfung, Text-/HTML-Alternative, Header/Threading, Anhangs-Allowlist/Größenlimits/Temp-Cleanup, Rate-Limit pro Konto, IMAP-`APPEND` in „Gesendet“ mit separatem Fehlerpfad, CLI `app:mail:send`).
- Block 16 abgeschlossen: Verfassen-/Antworten-/Weiterleiten-UI inkl. Anhang-Upload/Entfernen, Validierung, CSRF, Demo-SMTP-Simulation und angepassten Upload-Limits.
- Block 17 abgeschlossen: OAuth2-Kern für Google/Microsoft (Provider-Konfiguration, PKCE/State-Flow, verschlüsselte Tokens, Cross-Process-Refresh-Lock, Backoff, `invalid_grant`-Behandlung, ADR 0009).
- Block 18 abgeschlossen: OAuth2-UI (Anmeldeart, Verbinden/Reconnect/Trennen, Callback mit State/CSRF/Rate-Limit) und XOAUTH2 für IMAP/SMTP.
- Block 19 abgeschlossen: Provider-Presets (GMX, Gmail, Outlook, eigene Domain), App-Passwort-/Anmeldehinweise, Einrichtungshilfe (`docs/05-provider-einrichtung.md`), klare Fehlermeldungen und ADR 0010.
- Block 20 umgesetzt (zur Prüfung): 2FA-Pflicht (TOTP, lokaler QR-Code, Backup-Codes, Setup-Gate, CLI-Reset `app:user:2fa:reset`), CSP/Nonce + Security-Header, Prod-Härtung (`Secure`-Cookies, persistente Sessions, `TRUSTED_HOSTS`/`TRUSTED_PROXIES`, HTTPS-Redirect/HSTS nur in `prod`), Dev-Schnellzugang standardmäßig aus und ohne 2FA-Bypass (ADR 0011).
- Block 21 abgeschlossen: Tailnet-only Prod-Stack auf Port `8082` (`docker-compose.prod.yml`, `deploy/prod.env.example`), verschlüsselte Backups (PostgreSQL + Anhänge, separater Schlüssel) mit täglichem Server-Cron und Abholung/Prüfung auf dem Haupt-PC (`scripts/backup.sh`, `scripts/restore.sh`, `scripts/pull-backups.ps1`), Deploy-/Rollback-/Restore-Runbook und Security-Checkliste (`docs/06-betrieb.md`); Backup/Restore in temporäre Test-DB geprüft.
- Nächster Schritt: echtes GMX-Konto im UI verbinden und Verbindung/Sync testen; danach Gmail/Outlook (OAuth) sowie Handy-Test/Feinschliff (Block 22).

## Anmeldung

- Admin-Konto einmalig anlegen: `docker compose exec php php bin/console app:user:create` (ohne `-T`, damit die Passworteingabe wirklich verdeckt bleibt; E-Mail + Passwort, mind. 12 Zeichen; nur ein Admin-Konto, keine Registrierung).
- Passwort lokal zurücksetzen (falls vergessen): `docker compose exec php php bin/console app:user:reset-password <email>` (neues Passwort verdeckt eingeben).
- Danach ist die App unter <http://127.0.0.1:8081> nur nach Login unter `/login` erreichbar; `/health` und Assets bleiben öffentlich. Abmelden per POST-Formular mit CSRF-Token.
- **2FA ist Pflicht:** Beim ersten Login ohne eingerichtete 2FA führt MailHub in `/2fa/setup` (QR-Code/Secret für eine Authenticator-App, Bestätigungscode, danach einmalig 10 Backup-Codes). Ohne abgeschlossene Einrichtung bleiben alle Mailseiten gesperrt. Backup-Codes sind Einmal-Codes (nur gehasht gespeichert); 2FA-Seite und Setup nutzen CSRF, Rate-Limits, 5-Minuten-Zeitlimit und Schutz gegen wiederverwendete TOTP-Codes.
- 2FA zurücksetzen (Gerät verloren, nur Shell-Zugang): `docker compose exec -T php php bin/console app:user:2fa:reset <email>`; der nächste Login führt wieder in den Setup. Alternativ mit einem Backup-Code anmelden.
- Login-Throttling: nach 5 Fehlversuchen innerhalb einer Minute wird der Login (auch die 2FA-Prüfung) kurzzeitig gesperrt; die Setup-Bestätigung hat ein eigenes Limit (5/Minute).
- **Nur private Dev-Umgebung (`APP_ENV=dev`/`test`):** Der Button „Als Dev-Admin anmelden“ ist über `DEV_QUICK_LOGIN_ENABLED` gesteuert und standardmäßig **aus** (`0`; Tests setzen `1` in `.env.test`). Für eine netzseitig beschränkte Dev-Instanz (nur Tailnet/SSH-Tunnel, kein LAN/Internet) kann er in `.env.local` aktiviert werden; die Schnellzugangs-Sitzung überspringt dann das 2FA-Setup-Gate, während normaler Passwort-Login 2FA-pflichtig bleibt. In Prod sind Button/Route immer 404; für öffentliche/echte Konten ausgeschaltet lassen.

## Demo-Daten (nur dev/test)

Für Browser-Tests gibt es `app:demo:seed` (nur `APP_ENV=dev`/`test`, in Prod abgelehnt):

- `docker compose exec -T php php bin/console app:demo:seed` legt bzw. ersetzt die Demo-Konten `demo.gmx@mailhub.test`, `demo.firma@mailhub.test` und `demo.fehler@mailhub.test` mit Ordnern, 11 Nachrichten (gelesen/ungelesen, mit/ohne Anhang), gecachten Bodies und zwei Demo-Anhängen an. Echte Konten bleiben unberührt; die Demo-Konten nutzen `.invalid`-Hosts und Dummy-Zugangsdaten, damit keine echten Mailserver kontaktiert werden.
- Danach auf `/login` anmelden. Für den Dev-Schnellzugang in `.env.local` `DEV_QUICK_LOGIN_ENABLED=1` setzen (Standard `0`, nur `dev`/`test`; in Prod immer aus); dabei wird beim ersten Login die 2FA-Einrichtung verlangt. Alternativ Admin-Passwort per `app:user:reset-password` setzen und normal mit 2FA anmelden. Startseite `/` zeigt die Unified Inbox, `/accounts` die Kontenverwaltung.
- Aktionen (Gelesen/Ungelesen, Markiert, Verschieben, Löschen) sind für Demo-Konten in `dev`/`test` lokal testbar: die simulierte Demo-Session aktualisiert den lokalen Cache, ohne einen echten Mailserver zu kontaktieren; der Hintergrund-Sync bleibt für die `.invalid`-Hosts wirkungslos. Markierte Nachrichten erscheinen mit Stern-Marker und lassen sich über „Nur markierte“ filtern; eine Demo-Nachricht ist bereits markiert.
- Verfassen, Antworten und Weiterleiten (inkl. Anhänge) sind über `/compose`, die Detailansicht bzw. die Hauptnavigation erreichbar; bei Demo-Konten in `dev`/`test` wird der SMTP-Versand simuliert und der lokale Formularzustand nach Erfolg verworfen. Automatisierte Tests nutzen den SMTP-Transport-Mock; für manuelle Tests steht optional der Mailpit-Container aus dem Symfony-Rezept zur Verfügung (STARTTLS benötigt dort eine eigene Zertifikatskonfiguration).
