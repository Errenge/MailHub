# 03 – Architektur & Werkzeuge

## Stack (beschlossen 2026-12-19)

| Bereich | Technologie | Begründung |
|---|---|---|
| Sprache | PHP 8.4 (`declare(strict_types=1)`) | Stabile, gewartete Version; von Symfony 7.4 LTS unterstützt |
| Framework | Symfony 7.4 LTS | Sicherheits-Features, LTS-Support, vorhandene Erfahrung |
| ORM/DB | Doctrine ORM + PostgreSQL 17 | Robuste Volltextsuche für spätere Mailsuche, Migrationen |
| Templates | Twig (Autoescaping) | Server-Rendering, sicher by default |
| Interaktivität | Symfony UX (Turbo + Stimulus) | Reaktive UI ohne SPA-Framework |
| CSS | Tailwind CSS v4 über `symfonycasts/tailwind-bundle` | Kein Node-Build nötig, mobile-first |
| Assets | Symfony AssetMapper | Kein Frontend-Bundler |
| Queue/Worker | Symfony Messenger | Hintergrund-Sync pro Konto |
| IMAP | `directorytree/imapengine` ^1.29 (pure PHP, MIT) | Aktiv gepflegt, kein `ext-imap` nötig, XOAUTH2/IDLE/SPECIAL-USE; ADR 0007 |
| SMTP | Symfony Mailer | Versand in Meilenstein 5 |
| Tests | PHPUnit | Pflicht für Kernlogik |
| Statische Analyse | PHPStan Level max | Fehler vor Laufzeit finden |
| Code-Stil | PHP-CS-Fixer (@Symfony) | Einheitlicher Stil |
| CI | GitHub Actions | Lint/Analyse/Tests/Audit bei jedem Push/PR (aktiv, sobald Remote existiert) |
| Deployment | noch offen (kleiner VPS, HTTPS/Reverse Proxy) | Meilenstein 7 |

## Lokale Entwicklung: Docker

**Ziel:** Vollständige Trennung vom Host-System. Auf Windows werden nur Docker
Desktop (inkl. WSL2) und Git benötigt – kein PHP, Composer oder PostgreSQL auf dem Host.

| Dienst | Image/Build | Zweck | Port (nur 127.0.0.1) |
|---|---|---|---|
| php | `docker/php/Dockerfile` – php:8.4-fpm-alpine + intl, pdo_pgsql, pgsql, zip, mbstring, sodium, opcache, Composer | Symfony, Composer, PHPUnit, PHPStan, Messenger-Worker | – (intern 9000) |
| nginx | nginx:stable-alpine | Webserver, DocumentRoot `public/` | 8081 |
| db | postgres:17-alpine | Datenbank, eigenes Volume `db-data` | 5433 |
| worker | gleiches Image wie php; Platzhalter bis Block 6, dann `php bin/console messenger:consume async` | Hintergrund-Sync (ab Block 6) | – |
| scheduler | gleiches Image wie php, Command `php bin/console messenger:consume scheduler_default` | periodischer Sync-Anstoß (ab Block 6) | – |

- Projektverzeichnis als Bind-Mount nach `/app`; `vendor/` und `var/` liegen im Projekt
  und sind gitignored. Zwischengespeicherte Anhänge liegen außerhalb des Webroots unter
  `var/attachments/` (in Prod eigenes Volume `attachments-data`), Nachrichten-Bodies
  in PostgreSQL. Beides wird gesichert (Block 21).
- **Alle** PHP-/Composer-Befehle laufen im Container:
  `docker compose exec -T php …` bzw. `docker compose run --rm php …`.
- Datenbanken: `mailhub` (dev) und `mailhub_test` (test – PHPUnit nutzt
  `dbname_suffix: _test`). `mailhub_test` wird in Block 1 per Postgres-Init-Skript
  (`docker/postgres/init/`) samt Rechten für die App-Rolle angelegt. Zugangsdaten in
  `.env.docker` (gitignored, Vorlage `.env.docker.example`).
- **Wichtig:** `APP_ENV` nicht als echte Umgebungsvariable im Compose-File setzen –
  sie überschreibt sonst PHPUnits `APP_ENV=test` und funktionale Tests scheitern.
- Tailwind v4 über `symfonycasts/tailwind-bundle`: CLI-Binary nach `var/tailwind/`,
  Build via `php bin/console tailwind:build` (bzw. `--watch`), AssetMapper liefert das
  kompilierte CSS über `asset('styles/app.css')` aus.
- Vorschau: <http://127.0.0.1:8081>
- Qualitäts-Check: `docker compose exec -T php composer check`
  (PHP-CS-Fixer → PHPStan max → PHPUnit).

## Projektstruktur (Symfony-Standard, geplant)

```
MailHub/
├─ AGENTS.md, README.md
├─ docs/                  # Planung, Regeln, Architektur, ADRs
├─ docker/                # php/Dockerfile, nginx/default.conf
├─ src/
│  ├─ Entity/             # Account, Folder, Message, Attachment, User, …
│  ├─ Repository/
│  ├─ Controller/
│  ├─ Form/
│  ├─ Security/           # Auth, 2FA (Voter erst ab Mehrbenutzer-Betrieb, ADR 0006)
│  ├─ Service/            # Imap (Session/Adapter), Sync, Crypto, MailAction, SmtpSender
│  ├─ Message/            # Messenger-Nachrichten (nur IDs, keine Inhalte/Secrets)
│  ├─ MessageHandler/     # Messenger-Handler (Sync-Jobs)
│  ├─ Schedule.php        # Symfony Scheduler (periodischer Sync-Anstoß)
│  └─ Command/
├─ templates/             # Twig
├─ assets/                # Stimulus-Controller, Tailwind-Einstieg
├─ migrations/
├─ translations/          # messages.de.yaml, validators.de.yaml
├─ tests/                 # Unit + Integration (KernelTestCase)
├─ .github/workflows/ci.yml
└─ docker-compose.yml
```

## Sicherheitsarchitektur (Kurzfassung)

- **Verschlüsselung:** libsodium (`sodium_crypto_secretbox`) für OAuth2-Tokens,
  Refresh-Tokens und Postfach-Passwörter. Schlüssel per Env (`APP_ENCRYPTION_KEY`),
  exakt 32 Byte base64-kodiert, ohne Default/Fallback (fail-fast bei Instanziierung/
  erstem Zugriff);
  zufällige Nonce (`SODIUM_CRYPTO_SECRETBOX_NONCEBYTES`) pro Wert. DB speichert Nonce
  + Ciphertext (z. B. als `BYTEA` oder base64). Details:
  `adr/0004-verschluesselung.md`.
- **Auth MailHub:** Symfony Security (Form-Login, PasswordHasher), Login-Throttling,
  Rate-Limits, 2FA-Pflicht seit Block 20 (TOTP + Backup-Codes, Setup-Gate, CLI-Reset;
  ADR 0011). **Single-User-MVP** (ADR 0006): ein
  Admin-Konto per CLI, keine Registrierung, `access_control` schützt alle App-Routen;
  Voters/Objekt-Rechte erst bei Mehrbenutzer-Betrieb.
- **Token-Refresh/OAuth:** PKCE + session-gebundenes einmaliges `state`, Codes nur im
  Speicher, Cross-Process-Lock (DB-basiert, geteilt zwischen FPM und Worker) für
  Refresh, `invalid_grant` → Konto `disconnected` ohne Endlos-Retry.
- **IMAP/SMTP:** TLS mit Zertifikatsprüfung, Zugangsdaten nur entschlüsselt im
  Speicher während der Verbindung.
- **E-Mail-Darstellung:** kein automatisches Laden von Remote-Inhalten (Tracking-Pixel),
  HTML über Symfony HTML-Sanitizer mit strikter Allowlist (keine Skripte, Formulare,
  iframes, `<style>`, `url()`, Remote-`src`/`srcset`, Event-Handler); Anhänge nur über
  geschützten Endpunkt mit sicheren Headern (`Content-Disposition: attachment`,
  RFC-5987-Dateiname, `nosniff`), Ablage außerhalb Webroot mit Zufallsnamen.
- **CSRF:** Symfony-Formulare; bei Betrieb hinter Reverse Proxy `trusted_proxies` und
  `trusted_hosts` korrekt setzen.
- **Header Prod:** CSP (inkl. `frame-ancestors 'none'`), HSTS, X-Content-Type-Options,
  Referrer-Policy, `X-Frame-Options: DENY`.
- **Logging:** keine Mail-Inhalte/Tokens/Passwörter; technische IDs und Fehlercodes.

## Sync & Datenfluss (grob, Meilenstein 2+)

1. Konto wird angelegt; Zugangsdaten verschlüsselt gespeichert; Verbindungstest.
2. Periodischer Sync über Symfony Scheduler (Env-konfigurierbares Intervall) plus
   „Sync jetzt“-Aktion. Pro Konto ein DB-basierter Cross-Process-Lock verhindert
   parallele Läufe; `SyncAccountMessage` trägt nur die Account-ID.
3. Ordnerliste holen (Spezialrollen per RFC 6154 SPECIAL-USE, Namens-Fallback),
   UIDVALIDITY prüfen, UID-Bestand abgleichen (neue Header, verschwundene/verschobene
   UIDs, Flag-Änderungen; CONDSTORE/`HIGHESTMODSEQ` wenn verfügbar, sonst
   `UID SEARCH ALL`-Diff in Batches), idempotent in die DB schreiben. Bei
   UIDVALIDITY-Wechsel lokalen Ordner-Inhalt inkl. Dateien neu aufbauen.
4. Bodies/Anhänge bei Bedarf (Öffnen der Nachricht) einmalig nachladen: Body-Text/HTML
   in der DB cachen (Text durchsuchbar), Anhänge als Dateien außerhalb des Webroots;
   Löschen/Aufräumen entfernt DB-Zeilen (Cascade) und Dateien.
5. Aktionen (Verschieben, Löschen, Flags, Senden) laufen als explizite Nutzeraktion
   per POST/DELETE + CSRF über IMAP/SMTP und aktualisieren danach den lokalen Cache.
   Verschieben per `UID MOVE`; Fallback nur `UID COPY` + `\Deleted` + `UID EXPUNGE`
   (UIDPLUS) – niemals globales `EXPUNGE`.

**Umsetzung Auth (Block 7):** Single-Admin-Konto per `app:user:create` (Passwort
via Symfony PasswordHasher, keine Registrierung); Form-Login unter `/login`
(`_username`/`_password`, CSRF-Token `authenticate`), Logout nur per POST mit
CSRF-Token `logout`; `access_control` schützt alles außer `/login`, `/health` und
`/assets/`; Login-Throttling 5 Versuche/Minute; `UserChecker` lehnt inaktive
Konten ab (nach außen generische Fehlermeldung); Session-Cookies
`HttpOnly`/`SameSite=Lax`/`Secure=auto`; Security-Header-Listener setzt
`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` (CSP folgt in
Block 20). In `dev`/`test` gibt es zusätzlich einen Dev-Schnellzugang
(`/dev/quick-login`, POST + CSRF, legt bei Bedarf `dev@mailhub.local` an); in
Prod ist die Route 404 und der Button ausgeblendet.

**Umsetzung UI-Shell (Block 8):** `templates/base.html.twig` liefert Skip-Link,
Header/Navigation (Inbox, Konten und Suche verlinkt; Suche ist seit Block 12
aktiv), Flash-Meldungen und genau ein `<main id="main">`.
Wiederverwendbare Partials: `_flash_messages`, `_empty_state`, `_pagination`,
`_confirm_dialog` (+ Stimulus-Controller `confirm_controller.js` für
barrierefreie Bestätigungsdialoge). UI-Texte liegen in `translations/messages.de.yaml`
und `translations/validators.de.yaml` (Deutsch als Standard, i18n-fähig).

**Umsetzung Darkmode (Zwischenschritt):** Tailwind v4 mit klassenbasiertem
`dark:`-Variant (`@custom-variant dark` in `assets/styles/app.css`, `html.dark`).
Standard ist die Systempräferenz (`prefers-color-scheme`); ein Umschalter
(`_theme_toggle.html.twig` + `theme_controller.js`) wechselt das Farbschema und
merkt es lokal (`localStorage`-Key `mailhub.theme`). Ein kleines Inline-Script im
`<head>` setzt die Klasse vor dem ersten Paint (kein Aufblitzen), `color-scheme`
wird für Formularelemente/Scrollbars mitgeschaltet. Alle Templates, Partials und
das Formular-Theme enthalten Dark-Varianten.

**Umsetzung Suche (Block 12):** `/search` mit Suchfeld in der Navigation
(Sidebar) und Filterformular (Konto, Ordner), Pagination 25. Die Suche nutzt
`message.search_vector` (Trigger aus Betreff, Absender, Snippet und `body_text`,
GIN-Index, Migration `Version20261229140000`, Konfiguration `german` – Details
in ADR 0008). `MessageSearchService` führt feste parametrisierte
DBAL-SQL-Abfragen mit `websearch_to_tsquery`, `ts_rank` und `ts_headline` aus
(keine Nutzereingaben in SQL). Leere Begriffe zeigen einen Start-Hinweis,
Begriffe über 200 Zeichen eine Meldung; Sonderzeichen/Injection-Versuche werden
als Parameter behandelt und liefern 0 Treffer. `ts_headline`-Marker werden erst
nach HTML-Escaping durch den Twig-Filter `search_highlight` in `<mark>`
umgewandelt (kein `|raw`). Die UI weist darauf hin, dass noch nicht geöffnete
Nachrichteninhalte erst nach dem Öffnen gefunden werden.

**Umsetzung Provider-Presets & App-Passwort-Feinschliff (Block 19):**
`MailProvider` liefert offizielle Presets (GMX `imap.gmx.net:993` /
`mail.gmx.net:587`, Gmail `imap.gmail.com:993` / `smtp.gmail.com:587`, Outlook
`outlook.office365.com:993` / `smtp.office365.com:587` bzw.
`smtp-mail.outlook.com:587` für Outlook.com/Hotmail/Live/MSN, eigene Domain
frei); das Kontoformular belegt sie per Stimulus `provider-preset` vor und
zeigt pro Anbieter übersetzte Hinweise zu App-Passwort, 2FA, IMAP-Aktivierung,
Google-Testing-/Personal-Modus und Outlook Modern Auth (ADR 0010). Die
E-Mail-Domain steuert bei Outlook den Consumer-SMTP-Host, ohne manuell
gesetzte Hosts zu überschreiben. `AccountErrorMessageResolver` übersetzt alle
OAuth-/IMAP-Fehlercodes in verständliche deutsche Meldungen (inkl.
App-Passwort-Hinweis); Tests prüfen Presets, Validierung, Fehlertexte und den
Ablauf „OAuth-Konto per Formular anlegen und verbinden“ gegen Mocks.

**Umsetzung OAuth2-UI & IMAP/SMTP-Integration (Block 18):** Das Kontoformular
hat die Anmeldeart (`password`/`oauth2`); OAuth2 ist nur für Gmail/Outlook
gültig, das Passwortfeld wird per Stimulus `provider-preset` ausgeblendet.
`AccountService` verlangt ein Passwort nur bei Passwort-Konten, löscht
Zugangsdaten/Token beim Wechsel von Anmeldeart (oder OAuth-Provider) und setzt
das Konto auf `disconnected`; `disconnect` entfernt die Token. Die Kontenliste
zeigt „Verbinden“/„Erneut verbinden“ (POST + CSRF + Rate-Limit) sowie „Trennen“
(POST + CSRF + Bestätigungsdialog) für OAuth2-Konten; fehlt die Provider-
Konfiguration, erscheint ein Hinweis. `OAuthController::callback`
(`GET /oauth/callback/{provider}`) prüft `limiter.oauth_callback` (20/min),
validiert State/PKCE über `OAuthFlowService`, prüft die Kontozuordnung und
speichert die Token über `OAuthTokenService::storeInitialTokens` (unter
Refresh-Lock); Fehler werden als verständliche technische Codes angezeigt.
Der Flow prüft die vom Anbieter gelieferten Scopes (falls vorhanden; ohne
`offline_access`, das Microsoft nicht im `scope` zurückliefert) und meldet
fehlende Berechtigungen als `OAUTH_SCOPE_MISSING`. IMAP nutzt bei
OAuth2 die ImapEngine-Authentifizierung `oauth` (XOAUTH2) mit dem gültigen
Access-Token aus `OAuthAccessTokenProviderInterface`; SMTP verwendet für
OAuth2 ausschließlich `XOAuth2Authenticator`. Vor jedem Verbindungsaufbau wird
das Token bei Bedarf erneuert; OAuth-Fehler werden auf technische Fehlercodes
gemappt, `SyncService` und `AccountConnectionTester` erhalten bei
`OAUTH_RECONNECT_REQUIRED` den Status `disconnected`. Demo-Simulationen gelten
weiterhin nur für Passwort-Demo-Konten. Tests nutzen gemockte HTTP-/Token-Fakes.

**Umsetzung Verfassen/Antworten-UI (Block 16):** `ComposeController` bietet
`/compose` (neue Mail), `/messages/{id}/reply` und `/messages/{id}/forward`
(GET zeigt das Formular, POST sendet; Symfony Form `compose` mit CSRF).
Felder: Kontoauswahl, An/CC/BCC (Adresslisten-Parser beachtet Anzeigenamen in
Anführungszeichen), Betreff, Text und mehrere Anhänge (`FileType`). Anhänge
werden clientseitig über den Stimulus-Controller `compose-attachments`
aufgelistet und können vor dem Senden entfernt werden; serverseitig prüft
`MailAttachmentValidator`/`MailSendService` Typ, Größe und Gesamtlimit.
Antworten übernimmt Reply-To (falls vorhanden, sonst Absender) als Empfänger,
setzt Betreff-Präfix `Re:`/`AW:` ohne Doppelung, zitiert die Originalnachricht
und übergibt `In-Reply-To`/`References`; Weiterleiten erzeugt Betreff-Präfix
`Fwd:`/`WG:` und einen Kopfblock mit Originaltext. Entwürfe bleiben nur im
Formularzustand (keine IMAP-Draft-Persistenz); Constraint-Fehler kommen aus
`translations/validators.de.yaml`, Versand-/APPEND-Fehler werden über
`AccountErrorMessageResolver` in deutsche Formularfehler bzw. Flash-Meldungen
übersetzt; nach Erfolg Redirect zur Inbox, APPEND-Fehler als separate Warnung.
Detailansicht enthält „Antworten“/„Weiterleiten“-Links, die Hauptnavigation
„Verfassen“. In `dev`/`test` liefert `SmtpTransportFactory` für
`@mailhub.test`-Konten `DemoSmtpTransport`, damit die Demo-Vorschau ohne echten
SMTP-Server testbar ist (Produktion unverändert). Automatisierte Tests nutzen
den SMTP-Transport-Mock; der lokale Mailpit-Container (aus dem
Symfony-Mailer-Rezept, `docker-compose.override.yml` ist nicht im Repo) kann
optional für manuelle Tests mit eigener STARTTLS-Zertifikatskonfiguration
genutzt werden – die Produktions-TLS-Prüfung wird dafür nicht abgeschwächt.

**Umsetzung OAuth2-Kern (Block 17):** `OAuthProviderConfigProvider` baut die
Provider-Konfiguration für Google (`https://mail.google.com/`, `access_type=offline`,
`prompt=consent`) und Microsoft (`offline_access`,
`https://outlook.office.com/IMAP.AccessAsUser.All`,
`https://outlook.office.com/SMTP.Send`, Tenant über `OAUTH_MICROSOFT_TENANT`)
aus Env-Werten; Client-IDs/Secrets/Redirect-URIs liegen nur in `.env.local` bzw.
Server-Env (ADR 0009). `league/oauth2-client` `^2.10` übernimmt den
Authorization-Code-Flow mit PKCE `S256` und Refresh-Grant; die HTTP-Aufrufe
laufen über `OAuthHttpClientAdapter` auf `symfony/http-client` (Timeout 15 s,
keine Redirects, TLS-Prüfung bleibt aktiv) und sind in Tests gemockt.
`OAuthFlowService` + `SessionOAuthStateStorage` erzeugen eine zufällige
Autorisierungs-URL mit session-gebundenem, einmaligem `state` (TTL 10 min) und
PKCE-Verifier; Callback-Fehler werden generisch gemappt (Zugriff verweigert,
ungültiger/abgelaufener State, ungültiger/abgelaufener Code). `OAuthTokenService`
speichert Access-/Refresh-Token verschlüsselt über `EncryptionService`,
refresht ablaufende Tokens unter dem cross-process PostgreSQL-Advisory-Lock
`OAuthTokenRefreshLock` (Double-Check nach Lock-Erwerb), persistiert
exponentielles Backoff (`token_refresh_failure_count`, `token_refresh_retry_at`,
30 s bis 900 s) für transiente Fehler und markiert das Konto bei `invalid_grant`
als `disconnected` mit `OAUTH_RECONNECT_REQUIRED` (Token-Spalten gelöscht, kein
Endlos-Retry). Logs/Queue enthalten keine Tokens, Codes oder Provider-Fehlertexte;
`limiter.oauth_callback` (20/min) ist für Block 18 vorbereitet. `AuthType` kennt
`oauth2`, `MailProvider` `gmail`/`outlook` (Defaults für IMAP/SMTP); die
IMAP-/SMTP-Nutzung per XOAUTH2 folgt in Block 18.

**Umsetzung Senden-Kern (Block 15):** `SmtpTransportFactory` erstellt pro
Konto einen `EsmtpTransport` (implizites TLS oder STARTTLS mit
`requireTls`, Zertifikatsprüfung `verify_peer`/`verify_peer_name`, Timeout
15 s, Zugangsdaten entschlüsselt über `EncryptionService`). `MailSendService`
prüft Empfänger/Adressen, Betreff, Text-/HTML-Alternative (HTML aus eigenem
escaped Template bzw. über `MessageHtmlSanitizer` bereinigt), setzt `From`,
`Reply-To`, `Message-ID`, `Date` sowie `In-Reply-To`/`References` (References
enthält automatisch die In-Reply-To-ID), baut die MIME-Nachricht inklusive
Anhängen und prüft das Gesamtgrößenlimit vor dem Versand. Anhänge werden über
eine Allowlist aus Dateiendung **und** per `finfo` erkanntem MIME-Typ geprüft
(kein SVG/HTML/JS, keine ausführbaren/aktiven Typen; leere Dateien abgelehnt;
OOXML-/ODF-Container werden bei generischem ZIP-MIME zusätzlich über ihre
Container-Struktur geprüft), auf Einzel- und Gesamtgröße begrenzt (dafür sind
PHP `upload_max_filesize`/`post_max_size`/`memory_limit` in
`docker/php/mailhub.ini` und nginx `client_max_body_size` auf 16/32 MB/256 MB
bzw. 32 MB angepasst), unter
`var/mail-attachments/` mit Zufallsnamen zwischengespeichert und im `finally`
nach Versand/Fehler wieder gelöscht. `app:cache:cleanup` entfernt zusätzlich
verwaiste Dateien aus `var/mail-attachments/`, die älter als eine Stunde sind
(z. B. nach einem abgebrochenen Prozess).
Pro Konto gilt ein Rate-Limit (`limiter.mail_send`, 10/Minute). Nach
erfolgreichem SMTP-Versand wird die exakt gesendete Roh-Nachricht per IMAP
`APPEND` (Flags `\Seen`) in den aktiven `Sent`-Ordner kopiert; ein Fehler
dabei (fehlender Ordner, IMAP-Fehler) wird separat als `appendErrorCode` im
`MailSendResult` gemeldet und löst keinen erneuten Versand aus. Der Command
`app:mail:send` nutzt denselben Service (Optionen u. a. `--to`, `--cc`,
`--bcc`, `--reply-to`, `--subject`, `--text`/`--text-file`, `--attach`,
`--in-reply-to`, `--reference`). Grenzen über
`MAIL_SEND_MAX_ATTACHMENT_BYTES` (Standard 10 MiB) und
`MAIL_SEND_MAX_MESSAGE_BYTES` (Standard 25 MiB) konfigurierbar. Passwörter,
Mail-Inhalte und Serverantworten werden nicht geloggt oder in Fehlermeldungen
ausgegeben.

**Umsetzung Aktions-UI (Block 14):** Die Aktionen sind als POST-Formulare in
der Nachrichtenliste (Unified Inbox, Ordneransicht, Suche) und der
Detailansicht eingebunden (`message/_actions.html.twig`): Gelesen/Ungelesen,
Markiert/Unmarkiert, Verschieben mit Zielordner-Auswahl aus den aktiven lokalen
Ordnern desselben Kontos (ohne aktuellen Ordner und ohne Papierkorb) und
Löschen. Löschen verschiebt aus normalen Ordnern mit Bestätigungsdialog in den
Papierkorb; in der Papierkorb-Ansicht heißt die Aktion „Endgültig löschen“ mit
deutlicher Bestätigung (wiederverwendbarer `_confirm_dialog`, Tastaturbedienung)
und eigenem CSRF-Token; endgültiges Löschen außerhalb des Papierkorbs lehnt der
Controller serverseitig ab. Jede Aktion ist nur per POST erreichbar (GET liefert
405), mit eigenem CSRF-Token (`message_<aktion>_<uuid>`) und Rate-Limit
`limiter.mail_actions` (30/Minute pro Nutzer). Barrierefreie Namen enthalten
den Betreff der Nachricht, damit gleichnamige Buttons in Listen unterscheidbar
bleiben. Alle Aktions-Buttons und -Selects nutzen dieselbe kompakte Größe
(`h-8`, `text-xs`, `px-2`) und stehen in einer nicht umbrechenden Zeile
(horizontal scrollbar auf sehr schmalen Bildschirmen). Markierte Nachrichten zeigen
einen amberfarbenen Stern-Marker in Liste/Suche und einen „Markiert“-Badge im
Detail; Unified Inbox und Ordneransicht bieten den Filter „Nur markierte“
(`?flagged=1`, kombinierbar mit ungelesen) über `MessageListFilter::flaggedOnly`. Erfolg/Fehler erscheinen als Flash-Meldung über Translation-Keys;
Fehler werden nur als technischer Fehlercode über `AccountErrorMessageResolver`
übersetzt, nie als Serverantwort. Redirects akzeptieren nur interne Pfade
(kein externer/Protokoll-relativer Redirect; Fallback ist die Ordneransicht;
endgültiges Löschen von der Detailansicht leitet auf den Ordner statt auf die
gelöschte Nachricht um). In `dev`/`test` werden Demo-Konten mit Endung
`@mailhub.test` in `DemoMailboxSession` gehüllt: Lese-/Sync-Aufrufe gehen
weiter an die echte Session (die `.invalid`-Hosts schlagen fehl), die
Aktionsmethoden simulieren Erfolg, damit die UI mit den Demo-Daten testbar ist
(Produktion ist nicht betroffen).

**Umsetzung 2FA & Security-Hardening (Block 20):** Der MailHub-Login ist
verpflichtend mit TOTP-2FA gesichert (`scheb/2fa-bundle`/`-totp`/`-backup-code`,
ADR 0011). Nach Passwort-Login ohne eingerichtete 2FA blockiert das
Setup-Gate alle Maildaten und führt in `/2fa/setup` (lokaler SVG-QR-Code via
`bacon/bacon-qr-code`, manuelles Secret, Bestätigung, einmalige Backup-Codes).
Das TOTP-Secret liegt verschlüsselt (`EncryptionService`) in der DB und wird
per `postLoad`-Listener transient entschlüsselt; Backup-Codes liegen nur als
Bcrypt-Hashes vor und werden beim Einlösen invalidiert. Das Setup-Gate prüft
den persistierten 2FA-Zustand (kein Session-Flag), `User::__serialize()` hält
Klartext-Secret/Backup-Hashes aus dem Session-Token, Backup-Codes werden in
der Session verschlüsselt gehalten, und `EquatableInterface` deauthentifiziert
Sitzungen nach einem CLI-Reset. Schutz: CSRF,
Setup-Rate-Limit, Login-Throttling für 2FA, TOTP-Leeway 5 s, 60-s-Code-Reuse-
Cache (`cache.two_factor_code_reuse`, auch für den Setup-Bestätigungscode),
5-Minuten-Zeitlimit; Recovery per
`app:user:2fa:reset <email>` (ohne Secret-Ausgabe). Der Dev-Schnellzugang ist
standardmäßig aus (`DEV_QUICK_LOGIN_ENABLED=0`, in Tests `1`); in einer
netzseitig beschränkten Dev-Instanz (nur Tailnet/SSH-Tunnel) kann er aktiviert
werden und markiert die Schnellzugangs-Sitzung am Token, sodass nur diese das
Setup-Gate überspringt – normaler Login bleibt 2FA-pflichtig.
`SecurityHeadersListener` setzt CSP mit Per-Request-Nonce (Inline-
Theme-Script und Importmap), `X-Content-Type-Options`, `X-Frame-Options`,
`Referrer-Policy`, `Permissions-Policy`, COOP/CORP; in `prod` zusätzlich
HTTP→HTTPS-Redirect (308) und HSTS nur über HTTPS. `when@prod` aktiviert
`Secure`-Cookies, persistente Datei-Sessions unter `var/share/sessions`,
`trusted_hosts` (`TRUSTED_HOSTS`, Fail-safe lokale Hosts) und
`trusted_proxies` (`TRUSTED_PROXIES`). Prod-Fehler bleiben durch
`APP_DEBUG=0` detailarm; Logging enthält keine Secrets.

**Umsetzung Mail-Aktionen (Block 13):** `MailActionService` führt explizite
Aktionen für eine einzelne Nachricht aus und hält den lokalen Cache danach
transaktional aktuell. Lesen/Ungelesen/Markiert ändern `\Seen`/`\Flagged` per
`UID STORE` (`+FLAGS.SILENT`/`-FLAGS.SILENT`). Verschieben nutzt bevorzugt
`UID MOVE` (RFC 6851); ohne MOVE wird nur bei UIDPLUS (RFC 4315) auf `UID COPY` +
`UID STORE +FLAGS \Deleted` + gezieltes `UID EXPUNGE` zurückgefallen. Dafür
ersetzen `MailboxWithUidExpunge`/`SafeImapConnection` die Standardverbindung um
das Kommando `UID EXPUNGE`; ein globales `EXPUNGE` wird nie gesendet. Unterstützt
der Server weder MOVE noch UIDPLUS, wird vor jeder Änderung mit
`MAIL_ACTION_MOVE_UNSUPPORTED` abgelehnt (dokumentierte Einschränkung). Löschen
verschiebt standardmäßig in den aktiven Ordner mit Spezialrolle `trash` (fehlt
er oder liegt die Nachricht schon im Papierkorb, wird abgelehnt); endgültiges
Löschen prüft zuerst UIDPLUS, setzt dann `\Deleted` und führt ein gezieltes
`UID EXPUNGE` aus. Nach Erfolg aktualisiert der Service Flags bzw. Ordner/UID
(`Message::moveTo`) in einer Transaktion; meldet der Server keine neue UID
(COPYUID fehlt), wird die lokale Zeile samt Anhangsdateien entfernt und beim
nächsten Sync im Zielordner neu angelegt. Kollidiert eine neue UID mit einer
veralteten lokalen Zeile im Zielordner, wird diese in derselben Transaktion
entfernt; Anhangsdateien werden erst nach dem Commit gelöscht. Schlägt eine
Aktion fehl, bleiben lokaler Nachrichten-Cache und Dateien unverändert und der
technische Fehlercode wird gemeldet (Texte in `translations/messages.de.yaml`).
Schlägt ein Zwischenschritt des UIDPLUS-Fallbacks fehl, kann der Server
teilweise geändert sein; der lokale Cache bleibt unverändert und der nächste
Sync gleicht den Stand ab. Aktionen nutzen denselben Konto-Lock wie der
Hintergrund-Sync (`AccountSyncLock`) und lehnen bei laufendem Vorgang mit
`MAIL_ACTION_ACCOUNT_BUSY` ab, damit sich Sync und Aktions-Cache nicht
überholen. Beim Ordner-Lookup werden gespeicherte IMAP-Pfade (Modified UTF-7)
vor dem Bibliotheksaufruf dekodiert, damit auch Ordner mit Umlauten/`&`
funktionieren. Die Aktions-UI (POST/DELETE + CSRF + Rate-Limit) folgt in
Block 14.

**Umsetzung Nachrichtendetail & Anhänge (Block 11):** `/messages/{id}` zeigt
Header, Text- und HTML-Body sowie Anhänge; fehlende Inhalte werden einmalig per
IMAP geladen (`MailboxSessionInterface::fetchMessage` → `RemoteMessage`/
`RemoteAttachment`) und in `message.body_text`/`body_html`/`body_fetched_at`
gecacht (Migration). HTML wird über `MessageHtmlSanitizer` (Symfony
HtmlSanitizer, explizite Allowlist, `defaultAction: block`, `script`/`style`/
`iframe`/`object`/`embed`/`form`/`img`/SVG u. a. gedroppt, Link-Schemes nur
`http`/`https`/`mailto`, `rel="noopener noreferrer nofollow"`,
`target="_blank"`, keine Remote-Medien/Event-Handler) bereinigt gespeichert und
gerendert. Anhangsdateien liegen mit Zufallsnamen unter `var/attachments/`
(`AttachmentStorage`, relative Pfade, kein Pfad-Ausbruch); Download über
`/attachments/{id}` (Login) streamt mit `Content-Disposition: attachment`
(RFC 5987 via `HeaderUtils`, bereinigter Dateiname), sicherem Content-Type
(HTML/SVG/XML/Script → `application/octet-stream`), `X-Content-Type-Options:
nosniff` und `Cache-Control: private, no-store`. Beim Entfernen von Nachrichten
(Sync: verschwunden/UIDVALIDITY/Account) werden DB-Zeilen kaskadiert und Dateien
gelöscht (`MessageCleanupService`). `app:cache:cleanup` entfernt verwaiste
Dateien und räumt alte/überzählige Cache-Inhalte auf (`ATTACHMENT_CACHE_MAX_BYTES`
Standard 500 MB, `ATTACHMENT_RETENTION_DAYS` Standard 30 Tage, 0 = aus).

**Umsetzung Unified Inbox (Block 10):** Die Startseite `/` zeigt Nachrichten aus
aktiven Ordnern mit Spezialrolle `inbox` aller Konten, undatiert zuletzt sortiert
(`CASE WHEN date IS NULL`, danach `date DESC`, `created_at DESC`, `id DESC`;
25 pro Seite). Sent/Drafts/Trash/Spam/
Archive/Other und inaktive Ordner sind ausgeschlossen; Gmail-„All Mail“/Labels
werden nicht als zusätzliche Inbox gewertet (Details in Block 19). Die
Ordneransicht `/folders/{id}` zeigt die Nachrichten eines Ordners. Filter:
`unread=1` (nur ungelesen) in beiden Ansichten, `account=<uuid>` auf der Unified
Inbox; die Navigation enthält Unified Inbox, Konten-Filter und Ordnerbäume mit
Ungelesen-Zählern aus der DB. Abfragen laufen über `MessageListFilter` +
`MessageRepository::findPage/countMatching` (Fetch-Join auf Konto/Ordner); die
Migration ergänzt Indizes auf `folder(role, active)`, `message(folder_id, date)`
sowie Ausdrucks-Indizes passend zur Sortierung (`CASE`-Null-Prüfung, `date`,
`created_at`, `id`, inkl. Partial-Index für ungelesene Nachrichten). Die Liste
zeigt Absender, Betreff, Snippet, Datum,
Konto-Kennzeichnung sowie Ungelesen-/Anhang-Marker mit Pagination und leeren
Zuständen; die Detailansicht folgt in Block 11.

**Umsetzung Konten- & Ordnerverwaltung (Block 9):** Routen `/accounts` (Liste),
`/accounts/new`, `/accounts/{id}/edit` (Symfony Form `AccountFormType` mit
`AccountFormData`-Validierung, CSRF, deutschen Fehlermeldungen über
`translations/validators.de.yaml`), `/accounts/{id}/test`, `/accounts/{id}/sync`
und `/accounts/{id}/delete` (jeweils nur POST mit CSRF-Token). Passwörter werden
verdeckt eingehalten, nie vorbelegt und verschlüsselt gespeichert; beim Bearbeiten
bleiben die Zugangsdaten standardmäßig unverändert. „Sync jetzt“ dispatcht
`SyncAccountMessage` (Lock verhindert Doppel-Läufe), „Verbindung testen“ nutzt
den gemeinsamen `AccountConnectionTester` (Rate-Limit 5/Minute), Fehler werden
nur als nutzerfreundlicher Text aus technischen Fehlercodes angezeigt.
Konto-Entfernen löscht lokale DB-Daten per Cascade und räumt Anhangsdateien
unterhalb von `var/attachments/` sicher auf (`storagePath` relativ, kein
Pfad-Ausbruch). Der Ordnerbaum wird pro Konto aus der lokalen DB gebaut
(`FolderTreeBuilder`, aktive Ordner, Spezialrollen, Ungelesen-Zähler) und
verlinkt auf `/folders/{id}` (Ordneransicht aus Block 10).

**Umsetzung Sync (Block 6):** `ImapEngineMailboxSession` kapselt UID-/Header-/Flag-
Abrufe und Ordnerstatus (UIDVALIDITY/UIDNEXT/HIGHESTMODSEQ) je Verbindung.
`SyncService` gleicht Ordner (SPECIAL-USE-Rollen, inaktive Ordner), UID-Bestände,
Flags und neue Header ab; `app:sync:account`/`app:sync:run` synchronisieren manuell,
`RunScheduledSyncMessage` stößt über den Scheduler `SyncAccountMessage`-Jobs an.
Der Doctrine-Messenger-Transport nutzt `messenger_messages` (Migration), der
Konto-Lock nutzt `DoctrineDbalPostgreSqlStore` (Advisory Locks, geteilt zwischen
Web, Worker und Scheduler).

## Entscheidungen

- `adr/0001-stack-symfony-postgresql.md`
- `adr/0002-tailwind-assetmapper.md`
- `adr/0003-docker-local-first.md`
- `adr/0004-verschluesselung.md`
- `adr/0005-git-workflow-bis-remote.md`
- `adr/0006-single-user.md`
- `adr/0007-imap-library.md`
- `adr/0008-volltextsuche.md`
- `adr/0009-oauth2-lib-scopes-tenant.md`
- `adr/0010-provider-presets-eigenheiten.md`
- `adr/0011-2fa-und-security-hardening.md`
