# AGENTS.md – MailHub (projektspezifische Regeln)

Dies ist die einzige projekt-spezifische Agent-Regeldatei für MailHub.
Die globalen Standard-Regeln (`~/.config/opencode/AGENTS.md`) gelten zusätzlich
als Default; bei Widerspruch gelten diese projektspezifischen Regeln.

## Projekt

- **MailHub** – persönlicher, selbst gehosteter E-Mail-Aggregator für den
  Betreiber (Web + Handy, mehrere Konten, Senden, Verschieben, Löschen).
  Single-User-MVP: ein Admin-Konto, keine Registrierung (ADR 0006).
- Stack: **Symfony 7.4 LTS (PHP 8.4), Twig, Symfony UX (Turbo/Stimulus),
  Tailwind CSS, Doctrine ORM + PostgreSQL 17, Symfony Messenger**.
- Sprachen: Code/Commits Englisch; UI Deutsch (i18n-fähig über
  `translations/*.de.yaml` + Keys, keine fest verdrahteten UI-Texte);
  Projekt-Doku Deutsch.
- **Öffentliches Repository:** Keine persönlichen Daten, privaten IP-Adressen/
  Hostnamen, Serverpfade, SSH-Keys, Zugangsdaten oder lokalen Sync-/Server-
  Skripte in Code, Tests, Doku, Commit-Messages oder Historie. Für Beispiele
  nur generische Werte (`example.com`, `192.0.2.x`, `<server>`, `user@gmx.de`
  o. ä.) verwenden; echte Betriebsdetails bleiben in lokaler, nicht
  versionierter Doku.

## Lies zuerst

- `docs/01-projektplan.md` – Ziel, MVP-Umfang, Meilensteine
- `docs/02-regeln.md` – verbindliche Projektregeln (Details)
- `docs/03-architektur.md` – Stack, Docker, Struktur, Sicherheitsarchitektur
- `docs/04-umsetzungsplan.md` – detaillierter Block-für-Block-Plan
- `docs/decisions.md` – Entscheidungsprotokoll (append-only)
- `docs/adr/` – Architektur-Entscheidungen

## Projektspezifische Regeln

1. **E-Mail-Daten-Schutz:** OAuth2-Tokens und Passwörter verschlüsselt speichern
   (libsodium, Schlüssel nur per Env, nie im Repo oder in Logs). TLS für IMAP/SMTP
   (Zertifikatsprüfung nie abschalten). Keine Mail-Inhalte, Passwörter oder Tokens
   loggen. Anhänge validieren (Größe/Typ, MIME + Extension) und nicht öffentlich
   ausliefern.
2. **Login/Auth (projektspezifisch):** starker PasswordHasher, 2FA verpflichtend
   vor Go-Live (Block 20), Login-Throttling, Rate-Limits, CSRF, sichere
   Sessions/Cookies, HTTPS + Security-Header in Prod.
3. **Sync & irreversible Aktionen:** Sync verändert nur den lokalen Cache;
   Senden, Löschen und Verschieben nur nach expliziter Nutzeraktion.
4. **Single-User-MVP:** ein Admin-Konto, keine Registrierung (ADR 0006); Voters
   erst ab Mehrbenutzer-Betrieb.
5. **Arbeitsgrundlage:** Der freigegebene Block-für-Block-Plan
   (`docs/04-umsetzungsplan.md`) ist die Arbeitsgrundlage. Bei neuen Features,
   Unklarheiten, Risiken oder Abweichungen vom Plan vorher kurz Konzept (Ziel,
   Ansatz, betroffene Teile, Risiken) vorlegen und nachfragen.
6. **Git bis Remote:** Das GitHub-Repo `Errenge/MailHub` wird in Block 21
   (Meilenstein 7, vor Deployment) angelegt; bis dahin lokaler Workflow
   (Feature-Branch von `main`, kleine Commits, lokaler Merge in `main`). Ab Remote:
   Push, Pull Request, Merge; Deploy nur von grünem `main`.
7. **Entscheidungen dokumentieren:** Nutzerentscheidungen in `docs/decisions.md`
   (append-only: Datum, Entscheidung, Kontext, Alternativen, Konsequenzen);
   Architektur-Entscheidungen zusätzlich in `docs/adr/` (kurz: Kontext →
   Entscheidung → Konsequenzen).
8. **Datenschutz/Löschkonzept:** nur speichern, was für Sync/Anzeige nötig ist;
   kein Tracking/Analytics von Drittanbietern; Löschkonzept für Konto- und
   Cache-Daten.
9. **Scope:** MVP laut `docs/01-projektplan.md`; nichts ungefragt vorbauen.

## Aktueller Status

- **Block 0 (2026-12-19):** Regeln + Doku + Detailplan (`AGENTS.md`, `docs/` inkl.
  `docs/04-umsetzungsplan.md`) freigegeben und in `main`.
- **Block 1 (2026-12-19):** Docker-Grundgerüst (PHP 8.4, nginx, PostgreSQL 17,
  Worker-Platzhalter), Symfony-7.4-Skeleton, Tailwind, `/health`, Startseite;
  freigegeben und in `main`.
- **Block 2 (2026-12-21):** Qualitätswerkzeuge (PHPStan max, PHP-CS-Fixer, PHPUnit,
  `composer check`) + vorbereiteter CI-Workflow; freigegeben und in `main`.
- **Block 3 (2026-12-21):** Verschlüsselungsservice (libsodium, fail-fast, Tests);
  freigegeben und in `main`.
- **Block 4 (2026-12-21):** Konto-Domäne (Enum, Entity, Repository, Migration) +
  CLI (`app:account:add`, `app:account:list`, `app:account:remove`) + Tests;
  freigegeben und in `main`.
- **Block 5 (2026-12-21):** IMAP-Bibliothek DirectoryTree ImapEngine (ADR 0007),
  Adapter/Factory, Verbindungstest `app:account:test`, Fehler-Mapping/Tests;
  freigegeben und in `main`.
- **Block 6 (2026-12-22):** Folder-/Message-/Attachment-Schema + Migration (inkl.
  `messenger_messages`), IMAP-Session (UIDs/Header/Flags/Status), SyncService
  (UID-Abgleich, Flags, UIDVALIDITY-Neuaufbau, verschwundene Ordner), Messenger-
  Transport/Handler, Konto-Lock (PostgreSQL Advisory), Scheduler,
  `app:sync:account`/`app:sync:run` + Tests; freigegeben und in `main`.
- **Block 7 (2026-12-22/28):** Basis-Login (User-Entity, Form-Login/Logout, CSRF,
  Login-Throttling, Session-Cookies, Security-Header-Grundlage, `app:user:create`,
  `app:user:reset-password`) + Dev-Schnellzugang (nur dev/test) + Tests;
  freigegeben und in `main`.
- **Block 8 (2026-12-23/28):** UI-Shell (Basis-Layout, Skip-Link, Navigation,
  Flash-Meldungen, Partials für Pagination/Empty-State/Bestätigungsdialog,
  Confirm-Stimulus-Controller, i18n-Dateien inkl. `validators.de.yaml`) + Tests;
  freigegeben und in `main`.
- **Block 9 (2026-12-28):** Konten- & Ordnerverwaltung im UI (`symfony/form`,
  `symfony/validator`, Liste, Anlegen/Bearbeiten mit Validierung & CSRF,
  Verbindungstest mit Rate-Limit, „Sync jetzt“, Entfernen mit Bestätigung und
  Anhangs-Aufräumen, Ordnerbaum mit Ungelesen-Zählern); Tests; freigegeben und
  in `main`.
- **Zwischenschritt (2026-12-28/29):** Darkmode für die bestehende UI
  (Systempräferenz + Umschalter, `localStorage`); freigegeben und in `main`.
- **Block 10 (2026-12-29):** Unified Inbox als Startseite, Ordneransicht
  `/folders/{id}`, Konto-/Ungelesen-Filter, Navigation mit Ungelesen-Zählern,
  paginierte Nachrichtenliste mit Markern, `MessageListFilter`/Repository +
  Indizes-Migration; Tests; freigegeben und in `main`.
- **Block 11 (2026-12-29):** Nachrichtendetail (`/messages/{id}`), Lazy-Load von
  Body/Anhängen per IMAP, HTML-Sanitizer mit Allowlist, Body-Cache-Spalten,
  Anhang-Download (`/attachments/{id}`) mit sicheren Headern, Datei-Aufräumen
  bei Nachricht/UIDVALIDITY/Account, `app:cache:cleanup` mit Limits + Dev-Demo-
  Datensatz (`app:demo:seed`, nur dev/test); Tests; freigegeben und in `main`.
- **Block 12 (2026-12-29):** Volltextsuche über PostgreSQL (`search_vector`
  Trigger + GIN, `german`, ADR 0008), `MessageSearchService` mit
  `websearch_to_tsquery`/`ts_rank`/`ts_headline`, Such-UI `/search` mit
  Konto-/Ordner-Filter, Pagination und sicherer Hervorhebung; Tests;
  freigegeben und in `main`.
- **Block 13 (2026-12-29):** Mail-Aktions-Service (IMAP: `MailActionService`
  für Gelesen/Ungelesen, Markiert, Verschieben/Löschen; `UID MOVE` bevorzugt,
  UIDPLUS-Fallback mit `UID COPY` + `\Deleted` + gezieltem `UID EXPUNGE`,
  niemals globales `EXPUNGE`; Papierkorb-/Zielordner-Validierung;
  transaktionale Cache-/Datei-Nachführung; Konto-Lock gegen Sync-Rennen;
  Modified-UTF-7-Ordnerpfade); Tests; freigegeben und in `main`.
- **Block 14 (2026-12-30):** Aktions-UI (Gelesen/Ungelesen, Markiert,
  Verschieben, Löschen mit Papierkorb-/Endgültig-Bestätigung, POST + CSRF +
  Rate-Limit, Flash-Meldungen, kompakte einzeilige Aktionsleiste, Stern-Marker
  und Filter „Nur markierte“, Demo-Aktionssimulation nur in `dev`/`test`);
  Tests; freigegeben und in `main`.
- **Block 15 (2026-12-30):** Senden-Kern + Anhang-Validierung (SMTP-Transport
  mit TLS-Prüfung, `MailSendService` Text/HTML, Header/Threading, Anhangs-
  Allowlist/Größenlimits/Temp-Cleanup, Rate-Limit pro Konto, IMAP-`APPEND`
  mit separatem Fehlerpfad, CLI `app:mail:send`, `symfony/mailer`/`symfony/mime`);
  Tests; freigegeben und in `main`.
- **Block 16 (2026-12-30):** Verfassen-/Antworten-/Weiterleiten-UI
  (`/compose`, `/messages/{id}/reply|forward`, Anhang-Upload mit Entfernen und
  Validierung, CSRF, Fehler-/Erfolgs-Flash, APPEND-Warnung, Demo-SMTP-
  Simulation in `dev`/`test`, PHP/nginx-Upload-Limits); Tests; freigegeben und
  in `main`. End-to-End-Test mit echten Konten folgt nach OAuth2-Anbindung.
- **Block 17 (2026-12-30):** OAuth2-Kern (Google/Microsoft): Provider-
  Konfiguration (Scopes, Tenant, Env, Redirect-Validierung, ADR 0009), Flow mit
  PKCE `S256` und session-gebundenem einmaligem `state`, verschlüsselte Tokens,
  Cross-Process-Refresh-Lock (PostgreSQL) mit Double-Check, persistiertes
  exponentielles Backoff, `invalid_grant` → `disconnected`,
  `storeInitialTokens` unter Lock, Tests mit gemocktem HTTP-Client; freigegeben
  und in `main`.
- **Block 18 (2026-12-30):** OAuth2-UI + Integration in IMAP/SMTP (Anmeldeart
  im Kontoformular, Verbinden/Reconnect/Trennen mit CSRF/State/Rate-Limit,
  Callback-Route, verschlüsselte Token, XOAUTH2 für IMAP/SMTP, Fehler-Mapping,
  Scope-Prüfung, Scheduler-Skip für getrennte OAuth-Konten ohne Token); Tests;
  freigegeben und in `main`.
- **Block 19 (2026-12-31):** Provider-Presets (GMX `mail.gmx.net`, Outlook-
  Consumer-SMTP, Gmail), App-Passwort-/Anmeldehinweise im Kontoformular,
  Provider-Doku/Einrichtungshilfe (`docs/05-provider-einrichtung.md`, ADR 0010),
  klare Fehlermeldungen, Outlook nur OAuth2 (CLI abgelehnt), Tests; im Rahmen
  des Auftrags „bis zum testbaren Stand“ in `main`. **Kontotest-Bereitschaft
  erreicht** – Nächster Schritt: echte Konten durch den Betreiber verbinden/
  testen; danach Block 20 (2FA + Security-Header/Prod-Härtung).
- **Block 20 (2027-01-01):** 2FA-Pflicht (TOTP, lokaler QR-Code, Backup-Codes,
  Setup-Gate, CLI-Reset), CSP/Security-Header, Prod-Defaults (Secure-Cookies,
  persistente Sessions, `TRUSTED_HOSTS`/`TRUSTED_PROXIES`, HTTPS-Redirect/HSTS
  nur in `prod`), Dev-Schnellzugang standardmäßig aus und ohne 2FA-Bypass
  (ADR 0011); freigegeben und in `main`.
- **Block 21 (2027-01-01):** Tailnet-only Prod-Stack (`docker-compose.prod.yml`,
  Port `8082`, getrennte DB/Volumes, `APP_ENV=prod`, kein Schnellzugang),
  verschlüsselte Backups (PostgreSQL + Anhänge) mit getrenntem Backup-Schlüssel,
  täglichem Cron auf dem Server und Abholung/Prüfung auf dem Haupt-PC,
  `docs/06-betrieb.md` (Deploy-/Rollback-Runbook, Restore, Security-Checkliste);
  Backup/Restore in temporäre Test-DB geprüft, Live-Prod auf Tailnet-Port
  `8082` erreichbar; freigegeben und in `main`.
- Gesamtplan: 23 Blöcke über 7 Meilensteine (`docs/04-umsetzungsplan.md`).
- GitHub-Repo `Errenge/MailHub` ist öffentlich; Änderungen ab Block 21 über
  Push/PR und grüner CI (ADR 0005).

## Befehls-Konvention (ab Block 1)

- Web: <http://127.0.0.1:8081>, PostgreSQL: `127.0.0.1:5433` (nur lokale Bindings).
- Qualitäts-Check: `docker compose exec -T php composer check` (ab Block 2).
- PHP/Composer/Symfony immer im Container, nie auf dem Host.
- `APP_ENV` nie in `docker-compose.yml` setzen (überschreibt PHPUnit `APP_ENV=test`).
- Prod-Secrets nur als Server-Umgebungsvariablen; `.env.docker.example` ist die Vorlage (`.env.local`/`.env.docker` gitignored).


## Laufzeitumgebung (allgemein)

- Die Laufzeit (Docker: `php`, `nginx`, `db`, `worker`, `scheduler`) kann lokal
  oder auf einem separaten Server laufen. Konkrete Hostnamen, IP-Adressen,
  SSH-Zugänge, Schlüsselpfade, Serverordner und lokale Sync-Skripte gehören
  nicht ins Repository, sondern in eine lokale, nicht versionierte Doku.
- Vor Tests/Deploys auf einem Remote-Server: Code synchronisieren (ohne
  `vendor/`, `var/`, `.phpunit.cache/`, `assets/vendor/`), `composer install`,
  Migrationen und `tailwind:build` ausführen; Checks/Tests im Container mit
  `docker compose exec -T php composer check`.
- Demo-Daten für die Browser-Prüfung (nur `dev`/`test`, idempotent, ersetzt nur
  `@mailhub.test`-Konten): `docker compose exec -T php php bin/console
  app:demo:seed` (Details in README).
- Keine Commits/Pushes/Branchwechsel ohne Freigabe des Users.
