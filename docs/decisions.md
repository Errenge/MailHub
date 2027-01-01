# Entscheidungsprotokoll (Decision Log)

Append-only: getroffene Entscheidungen werden nicht rückwirkend umgeschrieben;
spätere Änderungen/Korrekturen werden als neuer Eintrag ergänzt und verweisen auf
den früheren Eintrag. Architekturdetails stehen zusätzlich in `docs/adr/`.

## 2026-12-19 – Stack, Architektur und Projektrahmen (Block 0)

- **Entscheidung:** Symfony 7.4 LTS (PHP 8.4), Twig, Symfony UX (Turbo/Stimulus),
  Tailwind CSS (AssetMapper, kein Node-Build), Doctrine ORM + PostgreSQL 17,
  Symfony Messenger; lokale Docker-Umgebung (Web `127.0.0.1:8081`, DB
  `127.0.0.1:5433`); Single-User-MVP (ADR 0006); GitHub-Repo erst in Block 21
  (vor Deployment), bis dahin lokal.
- **Kontext/Grund:** Persönlicher E-Mail-Aggregator, vorhandene Docker-Umgebung,
  PostgreSQL für spätere Volltextsuche; Tailwind ab Projektstart gewünscht;
  keine Registrierung/Mehrbenutzer nötig.
- **Alternativen:** MariaDB statt PostgreSQL (verworfen: schwächere native
  Volltextsuche); Tailwind erst in Meilenstein 3 (verworfen: sofortige
  Einbindung gewünscht); GitHub-Repo sofort (verworfen: lokal bis MVP).
- **Konsequenzen:** Alle Schemaänderungen über Doctrine-Migrationen; Host hat nur
  Docker/Git; Single-User-Schutz über Login + `access_control` statt Voters.

## 2026-12-19 – Verschlüsselung (ADR 0004)

- **Entscheidung:** libsodium `sodium_crypto_secretbox` (XSalsa20-Poly1305),
  zufällige Nonce pro Wert, Format `base64(nonce || ciphertext)`, Schlüssel
  `APP_ENCRYPTION_KEY` (32 Byte base64) nur per Env, fail-fast ohne Fallback;
  `\SensitiveParameterValue` und `__debugInfo()` gegen Dumps.
- **Kontext/Grund:** Postfach-Passwörter/Tokens müssen verschlüsselt und
  manipulationsgeschützt gespeichert werden; keine Eigenbau-Krypto.
- **Alternativen:** OpenSSL/AES-GCM (verworfen: libsodium ist moderner Standard
  und in PHP integriert); Schlüssel in DB (verworfen: schützt bei DB-Dump nicht).
- **Konsequenzen:** Schlüsselverlust = Zugangsdaten unlesbar; Backup des
  Schlüssels muss getrennt von DB-Dumps erfolgen (Block 21).

## 2026-12-21 – Arbeitsablauf: eine Freigabe pro Block

- **Entscheidung:** Jeder Block wird vollständig umgesetzt (inkl. Selbstprüfung
  und frischem Review-Agenten) und dann zur Prüfung/Freigabe vorgelegt. Nach
  Freigabe: commit/merge; direkt danach wird der nächste Block aus dem Plan
  erarbeitet und wieder vorgelegt. Keine zusätzliche Start-Freigabe pro Block;
  bei Unklarheiten/Abweichungen wird vorher gefragt.
- **Kontext/Grund:** Nach Block 2 war eine zweite Freigabe pro Block verwirrend;
  Der Betreiber hat den Ablauf am 2026-12-21 ausdrücklich so festgelegt.
- **Alternativen:** Freigabe am Blockanfang + erneut nach Umsetzung (verworfen:
  doppelte Freigabe); Freigabe nur am Anfang (verworfen: Prüfung des Ergebnisses
  bleibt gewünscht).
- **Konsequenzen:** `AGENTS.md`, `docs/02-regeln.md` und `docs/04-umsetzungsplan.md`
  wurden entsprechend angepasst.

## 2026-12-21 – IMAP-Bibliothek: DirectoryTree ImapEngine (ADR 0007)

- **Entscheidung:** `directorytree/imapengine` (`^1.29`, installiert 1.29.3)
  hinter eigenen Schnittstellen/Adapter; Alternative `webklex/php-imap` und
  `ddeboer/imap` verworfen.
- **Kontext/Grund:** PHP 8.4 hat `ext-imap` aus dem Kern entfernt und nach PECL
  ausgelagert; `ddeboer/imap` verlangt `ext-imap` (und in 1.24 PHP 8.5+), ist
  laut Projekt-Issue #597 ungepflegt und ohne XOAUTH2. ImapEngine ist reines PHP,
  aktiv gepflegt (Release 2026-12-18), unterstützt OAuth/XOAUTH2, IDLE,
  SPECIAL-USE und hat Test-Fakes.
- **Alternativen:** `ddeboer/imap` (verworfen, s. o.); `webklex/php-imap`
  (verworfen: Release 2025-04, größerer Laravel-Anteil im Abhängigkeitsbaum);
  eigene IMAP-Implementierung (verworfen: zu großes Risiko/Wartungsaufwand).
- **Konsequenzen:** 23 zusätzliche Pakete; Sicherheitshistorie der Bibliothek
  (Command-Injection in alten Versionen, behoben) erfordert `composer audit` in
  CI und keine ungeprüften Rohwerte; TLS-Zertifikatsprüfung fest aktiv,
  Verbindungs-Timeout 15 s (Lese-Timeout = PHP `default_socket_timeout`).

## 2026-12-22 – Sync-Modell, Zeitplanung und Konto-Lock (Block 6)

- **Entscheidung:** Sync ist inkrementell/idempotent (UID-Abgleich, Flag-Update,
  UIDVALIDITY-Neuaufbau, `\Noselect`/verschwundene Ordner inaktiv),
  `SyncAccountMessage` enthält nur die Konto-UUID, Doctrine-Messenger-Transport
  mit Migration (`messenger_messages`), periodischer Anstoß per Symfony
  Scheduler (Intervall `SYNC_INTERVAL_SECONDS`, Default 300 s), Lock über
  PostgreSQL-Advisory-Lock (`DoctrineDbalPostgreSqlStore`), gemeinsamer
  `AccountSyncRunner` für CLI, Handler und Scheduler.
- **Kontext/Grund:** Parallele Sync-Läufe (Scheduler, Worker, manueller Befehl)
  dürfen sich nicht überlappen; keine Mail-Inhalte/Secrets in Queue oder Logs;
  Plan aus `docs/04-umsetzungsplan.md` (Block 6).
- **Alternativen:** Flock-Datei-Lock (verworfen: nicht zuverlässig über
  Container/Prozesse auf Windows-Bind-Mounts); Lock nur im Worker (verworfen:
  CLI-Läufe würden nicht geschützt); Konto-Objekt in Queue (verworfen:
  Secrets/Inhalte im Payload).
- **Konsequenzen:** Lock-TTL 15 min, Freigabe im `finally`; Advisory-Lock wird
  beim Verbindungsende automatisch freigegeben; Intervalle unter 10 s werden
  abgelehnt; fehlgeschlagene Syncs setzen Konto-Status `error` + technischen
  Code (`IMAP_*`/`SYNC_FAILED`).

## 2026-12-22 – Globale Standardregeln & Entscheidungsprotokoll

- **Entscheidung:** Globale OpenCode-Standardregeln gelten zusätzlich zu den
  projektspezifischen Regeln; `.gitignore` folgt der Standard-Baseline (inkl.
  Secret-/Key-Muster); Projekt-Doku bleibt Deutsch (laut Projekt-AGENTS);
  Entscheidungen werden zusätzlich in `docs/decisions.md` protokolliert.
- **Kontext/Grund:** Neue globale Vorgaben (u. a. Decision Log, `.gitignore`-
  Baseline, einheitlicher Block-Workflow) wurden am 2026-12-22 aktiv.
- **Alternativen:** Nur ADRs nutzen (verworfen: Decision Log verlangt auch
  nicht-architektonische Nutzerentscheidungen); Doku zweisprachig (verworfen:
  Projekt-AGENTS legt Deutsch fest).
- **Konsequenzen:** Jede künftige Nutzerentscheidung wird hier angehängt;
  frühere Einträge bleiben unverändert.

## 2026-12-22 – Freigabe Block 6

- **Entscheidung:** Block 6 (Ordner-/Nachrichten-/Anhang-Schema, Sync-Service,
  Messenger-Worker, Scheduler, Konto-Lock) wurde nach Review-Nachbesserungen
  vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review-Blocker (Handler-Registrierung, Lock-Umgehung in
  CLI, fehlende Session-Tests) wurden behoben und nachgeprüft.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 7 (Basis-Login) laut Plan.

## 2026-12-23 – Freigabe Block 7

- **Entscheidung:** Block 7 (Basis-Login: Admin-Konto, Form-Login/Logout mit
  CSRF, Login-Throttling, sichere Session-Cookies, Security-Header-Grundlage,
  `app:user:create`/`app:user:reset-password`) wurde nach Review-Nachbesserungen
  vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review ohne Blocker/Majors; kleinere Punkte
  (E-Mail-Normalisierung beim Login, Rate-Limiter-Testisolation, Übersetzungen,
  Passwort-Reset, `-T` bei verdeckter Eingabe) wurden behoben und nachgeprüft.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 8 (UI-Shell + i18n) laut Plan.

## 2026-12-28 – Dev-Schnellzugang (nur dev/test)

- **Entscheidung:** Auf der Login-Seite erscheint nur in `APP_ENV=dev`/`test` ein
  Button „Als Dev-Admin anmelden“ (`POST /dev/quick-login` mit CSRF-Token). Er
  legt bei Bedarf das lokale Konto `dev@mailhub.local` mit zufälligem Passwort-Hash
  an und meldet direkt an. In Prod/anderen Umgebungen ist der Button ausgeblendet
  und die Route liefert 404.
- **Kontext/Grund:** Der Betreiber möchte die App lokal ohne manuelles Anlegen von
  Zugangsdaten testen können (Wunsch vom 2026-12-28); passt zum Login-Block 7.
- **Alternativen:** Festes Demo-Passwort in Doku/Seeds (verworfen: zusätzlicher
  Schritt, unnötiger Klartext); nur `app:user:create` (verworfen: Hürde beim
  Testen). Auto-Anlage nur im Dev-Modus gewählt.
- **Konsequenzen:** Kein Prod-Risiko (Umgebungsprüfung + CSRF + Test für 404 in
  Prod); Dev-Konto bleibt rein lokal; im Dev-Modus kann jeder mit Zugriff auf
  `127.0.0.1:8081` den Button nutzen (Bindung nur lokal, akzeptiert).

## 2026-12-28 – Dev-Schnellzugang als eigener Login-Block-Commit

- **Entscheidung:** Der Dev-Schnellzugang wird als eigener Commit
  (`feat: add dev-only quick login for local development`) zum Login-Block
  (Block 7) eingeordnet und nicht mit der UI-Shell (Block 8) vermischt.
- **Kontext/Grund:** Wunsch vom Betreiber bei der Block-8-Freigabe (2026-12-28),
  damit die Block-Historie sauber getrennt bleibt.
- **Alternativen:** Gemeinsamer Commit mit Block 8 (verworfen: vermischt Login-
  und UI-Themen).
- **Konsequenzen:** Block 8 enthält nur UI-Shell/i18n; das Carbon-Sicherheitsupdate
  liegt als eigener `chore`-Commit davor, der Dev-Schnellzugang als eigener
  `feat`-Commit.

## 2026-12-28 – Freigabe Block 8

- **Entscheidung:** Block 8 (UI-Shell + i18n: Basis-Layout, Skip-Link, Navigation,
  Flash-Meldungen, Partials für Pagination/Empty-State/Bestätigungsdialog,
  Confirm-Stimulus-Controller, `translations/validators.de.yaml`) wurde nach
  Review-Nachbesserungen vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review ohne offene Blocker; der Dev-Schnellzugang wurde
  separat als Login-Block-Commit übernommen.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 9 (Konten- & Ordnerverwaltung im UI) laut Plan.

## 2026-12-28 – Freigabe Block 9 & Darkmode-Zwischenschritt

- **Entscheidung:** Block 9 (Konten- & Ordnerverwaltung im UI) wurde vom Betreiber
  freigegeben und in `main` übernommen. Vor Block 10 (Unified Inbox) wird als
  Zwischenschritt ein Darkmode für die bestehende UI ergänzt.
- **Kontext/Grund:** Review ohne offene Blocker; der Betreiber wünscht kurzfristig einen
  Darkmode als Zwischenschritt (Wunsch vom 2026-12-28).
- **Alternativen:** Darkmode erst später als eigener Block (verworfen: Wunsch
  jetzt); direkt mit Block 10 weitermachen (verworfen: ausdrücklicher Wunsch).
- **Konsequenzen:** Block 9 ist in `main`; der Darkmode wird auf einem eigenen
  Branch umgesetzt, reviewt und zur Freigabe vorgelegt; Block 10 folgt danach.


## 2026-12-28 - Laufzeitumgebung auf separaten Server umgezogen

- **Entscheidung:** Die Docker-Laufzeit (`php`, `nginx`, `db`, `worker`, `scheduler`) läuft ab sofort auf einem separaten Linux-Server (Docker, VPN) statt auf dem Windows-Haupt-PC. Die lokale Arbeits-/Quellkopie bleibt auf dem Haupt-PC; die Server-Kopie wird per lokalem Sync-Skript aktualisiert. DB-Daten liegen nur noch auf dem Server; Docker Desktop auf dem Haupt-PC wurde entfernt.
- **Kontext/Grund:** Ein Mini-PC wurde als Server für Docker und VPN eingerichtet; die Projekte sollen dort laufen und Platz auf dem Haupt-PC sparen.
- **Alternativen:** Weiter lokal auf dem Haupt-PC entwickeln und betreiben (verworfen: Speicherplatz, Server soll genutzt werden); Projekte direkt auf dem Server bearbeiten (verworfen: Agents arbeiten lokal).
- **Konsequenzen:** Web im Heimnetz/VPN erreichbar (Bindings nur lokal); Codeänderungen vor Server-Tests synchronisieren. Konkrete Hostnamen, IP-Adressen, Pfade und Zugänge stehen nur in lokaler, nicht versionierter Server-Doku. Commits/Pushes weiter nur nach Freigabe.

## 2026-12-28 - Nachtrag: Lokale Ordner und VPN-Client

- **Nachtrag (spätere Ergänzung):** Die lokalen Arbeitskopien liegen auf einem eigenen Projekte-Laufwerk; der Client hat einen VPN-Client installiert, über den die Web-App zusätzlich erreichbar ist. Das lokale Sync-Skript nutzt dieses Laufwerk. Konkrete Geräte-/Netzangaben stehen nur in lokaler Doku.

## 2026-12-29 – Freigabe Darkmode

- **Entscheidung:** Der Darkmode-Zwischenschritt (Systempräferenz + Umschalter,
  `localStorage`, Tailwind-Dark-Varianten in allen Templates/Partials/Formularen)
  wurde vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review ohne offene Blocker nach Kontrast-Korrektur der
  Primär- und Löschen-Buttons; Tests auf dem Server grün (222 Tests, 1226
  Prüfungen).
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 10 (Unified Inbox + Nachrichtenliste) laut Plan.

## 2026-12-29 – Freigabe Block 10

- **Entscheidung:** Block 10 (Unified Inbox + Nachrichtenliste: Inbox-Semantik,
  Ordneransicht `/folders/{id}`, Konto-/Ungelesen-Filter, Sidebar mit
  Ungelesen-Zählern, paginierte Liste mit Markern, `MessageListFilter`/
  Repository und Indizes-Migration) wurde vom Betreiber freigegeben und in `main`
  übernommen.
- **Kontext/Grund:** Review ohne offene Blocker; Tests auf dem Server grün
  (233 Tests, 1417 Prüfungen).
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 11 (Nachrichtendetail + Anhänge) laut Plan.

## 2026-12-29 – Demo-Daten für jede Block-Vorschau

- **Entscheidung:** Für jede zur Prüfung vorgelegte Version werden in der
  Dev-Datenbank auf dem Server Demo-Konten, -Ordner, -Nachrichten inkl.
  gecachter Bodies und Demo-Anhängen bereitgestellt. Dafür gibt es den
  idempotenten Command `app:demo:seed` (nur `dev`/`test`); er ersetzt nur die
  Demo-Konten mit `@mailhub.test` und lässt echte Konten unangetastet. Login
  erfolgt weiter über den Dev-Schnellzugang auf `/login`.
- **Kontext/Grund:** Der Betreiber möchte die App vor der Freigabe eines Blocks direkt
  im Browser ausprobieren können, ohne Daten manuell anzulegen (Wunsch vom
  2026-12-29).
- **Alternativen:** Daten jedes Mal manuell über die UI anlegen (verworfen:
  Hürde vor jedem Test); Doctrine-Fixtures-Paket einführen (verworfen:
  zusätzliche Abhängigkeit, eigener Command reicht).
- **Konsequenzen:** Demo-Daten existieren nur in `dev`/`test`, nie in Prod
  (Command und Seeder lehnen andere Umgebungen ab); Demo-Konten nutzen
  ungültige `.invalid`-Hosts und Dummy-Passwörter, damit keine echten Server
  kontaktiert werden; vor jeder Block-Vorschau wird `app:demo:seed` auf dem
  Server ausgeführt.

## 2026-12-29 – Freigabe Block 11

- **Entscheidung:** Block 11 (Nachrichtendetail + Anhänge: Lazy-Load von
  Body/Anhängen, HTML-Sanitizer, Body-Cache-Migration, geschützter
  Anhang-Download, Aufräumen/Cache-Limits, Dev-Demo-Datensatz) wurde vom Betreiber
  freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review ohne offene Blocker; Tests auf dem Server grün
  (264 Tests, 1752 Prüfungen); Demo-Daten für die Browser-Prüfung waren
  eingerichtet.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 12 (Suche) laut Plan; Nachrichten-Aktionen
  (gelesen/ungelesen, verschieben, löschen) folgen in Block 13/14.

## 2026-12-29 – Volltextsuche (ADR 0008)

- **Entscheidung:** Die Suche (Block 12) nutzt PostgreSQL-Volltext mit der
  Konfiguration `german` und einem gewichteten `search_vector` (Betreff A,
  Absender B, Snippet C, `body_text` D), aktualisiert per Trigger und indexiert
  per GIN-Index. Die Suchabfragen (`websearch_to_tsquery`, `ts_rank`,
  `ts_headline`) laufen als feste, parametrisierte DBAL-SQL-Abfragen, weil DQL
  diese PostgreSQL-Funktionen nicht abbilden kann. Details in
  `docs/adr/0008-volltextsuche.md`.
- **Kontext/Grund:** Der Block-12-Plan verlangt lokale Volltextsuche über
  bereits gespeicherte Texte sowie `websearch_to_tsquery`/Parameter; deutsche
  UI und Wortformen sprechen für `german` statt `simple`.
- **Alternativen:** `simple`-Konfiguration (verworfen: kein deutsches Stemming);
  DQL/Custom-DQL-Funktionen (verworfen: mehr Eigencode für gleiches Ergebnis);
  LIKE-Suche (verworfen: langsam, kein Relevanz-Ranking/Highlighting).
- **Konsequenzen:** Nur lokal gecachte Inhalte sind findbar (Bodies erst nach
  dem Öffnen); `search_vector` wird per Trigger/Migration verwaltet (nicht im
  Doctrine-Mapping); ADR 0008 dokumentiert die Entscheidung.

## 2026-12-29 – Freigabe Block 12

- **Entscheidung:** Block 12 (Suche: PostgreSQL-Volltext mit `german`,
  Trigger/GIN-Index, `MessageSearchService`, Such-UI `/search` mit Filtern,
  Pagination und sicherer Hervorhebung, ADR 0008) wurde vom Betreiber freigegeben
  und in `main` übernommen.
- **Kontext/Grund:** Review ohne offene Blocker nach Ergänzung des
  Decision-Log-Eintrags; Tests auf dem Server grün (277 Tests, 1905
  Prüfungen).
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 13 (Mail-Aktions-Service IMAP) laut Plan.

## 2026-12-29 – Freigabe Block 13

- **Entscheidung:** Block 13 (Mail-Aktions-Service IMAP: `MailActionService` für
  Gelesen/Ungelesen, Markiert, Verschieben und Löschen; `UID MOVE` bevorzugt,
  UIDPLUS-Fallback mit `UID COPY` + `\Deleted` + gezieltem `UID EXPUNGE`,
  niemals globales `EXPUNGE`; Papierkorb-/Zielordner-Validierung; transaktionale
  Cache- und Datei-Nachführung; Konto-Lock gegen Sync-Rennen; Modified-UTF-7-
  Ordnerpfad-Dekodierung) wurde vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review ohne Blocker/Majors; Befunde (CAPABILITY-/COPYUID-
  Fehler-Mapping, Konto-Lock, UTF-7-Lookup, Tests für Verbindung/COPYUID,
  Konto-Invariante in `Message::moveTo`, Logger-Auswahl) behoben und
  nachgeprüft; Tests auf dem Server grün (312 Tests, 2042 Prüfungen).
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 14 (Aktions-UI: POST/DELETE + CSRF,
  Rate-Limit, Bestätigungsdialog, Flash-Meldungen) laut Plan.

## 2026-12-30 – Freigabe Block 14

- **Entscheidung:** Block 14 (Aktions-UI: Gelesen/Ungelesen, Markiert,
  Verschieben mit Zielordner-Auswahl, Löschen in Papierkorb bzw. endgültig nur
  im Papierkorb mit Bestätigungsdialog; POST + CSRF + Rate-Limit; Flash-
  Meldungen; interne Redirects; kompakte einzeilige Aktionsleiste; Stern-Marker
  und Filter „Nur markierte“; Demo-Aktionssimulation nur in `dev`/`test` für
  `@mailhub.test`) wurde nach Preview-Feedback (einheitliche/kompakte Buttons,
  sichtbare Markierung inkl. Filter) vom Betreiber freigegeben und in `main`
  übernommen.
- **Kontext/Grund:** Review ohne offene Befunde nach Nachbesserungen (u. a.
  endgültiges Löschen nur im Papierkorb mit eigenem CSRF-Token, Demo-Papierkorb
  für „Demo Firma“, Query/Path-Redirect-Validierung, accessible Namen mit
  Betreff, Filter-Reset/Leerzustände); Tests auf dem Server grün (329 Tests,
  2507 Prüfungen); Demo-Daten mit markierter Beispielnachricht neu eingespielt.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 15 (Senden-Kern + Anhang-Validierung)
  laut Plan.

## 2026-12-30 – Freigabe Block 15

- **Entscheidung:** Block 15 (Senden-Kern + Anhang-Validierung: SMTP-Transport
  pro Konto mit TLS-Zertifikatsprüfung, `MailSendService` mit Text-/HTML-
  Alternative, Header/Threading, geprüfte Anhänge mit Größenlimits und
  temporärer Ablage/Cleanup, Rate-Limit pro Konto, IMAP-`APPEND` in „Gesendet“
  mit separatem Fehlerpfad, CLI `app:mail:send`) wurde vom Betreiber freigegeben
  und in `main` übernommen.
- **Kontext/Grund:** Review ohne offene Blocker/Majors; Befunde (Sent-Lookup-
  Fehlerpfad, Cleanup veralteter Sende-Temp-Dateien, Komma-Parsing bei
  Anzeigenamen, OOXML/ODF-Containerprüfung, leere Anhänge, APPEND-/Rate-Limit-
  Tests) behoben und nachgeprüft; Tests auf dem Server grün (363 Tests,
  2768 Prüfungen); `composer audit` sauber.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 16 (Verfassen-/Antworten-UI inkl.
  Anhang-Upload, Bestätigung, Tests) laut Plan.

## 2026-12-30 – Freigabe Block 16 und Weiterbau vor End-to-End-Test

- **Entscheidung:** Block 16 (Verfassen-/Antworten-/Weiterleiten-UI,
  Anhang-Upload mit Entfernen und Validierung, CSRF, Demo-SMTP-Simulation,
  Antworten/Weiterleiten-Links, angepasste Upload-Limits) wurde vom Betreiber
  freigegeben und in `main` übernommen. Nach Rücksprache bauen wir zunächst
  die nächsten Bausteine (u. a. OAuth2-Anbindung für Gmail/Outlook) weiter auf;
  der vollständige Ende-zu-Ende-Test mit echten Konten, Postfächern und echtem
  Mailversand erfolgt, sobald die Kontoanbindung grob vollständig steht.
- **Kontext/Grund:** Review ohne offene Blocker/Majors; Befunde (u. a.
  DataTransfer-Fallback, APPEND-Warnung, HTML-only-Zitate, Upload-Limits in
  PHP/nginx) behoben und nachgeprüft; Tests auf dem Server grün (383 Tests,
  3095 Prüfungen); bis zum echten Kontotest werden SMTP-Transport-Mock und
  `DemoSmtpTransport` (nur `dev`/`test`) genutzt.
- **Alternativen:** Jetzt mit Demo-/Testkonten gegen echte Provider testen
  (verworfen: OAuth2/App-Passwörter und Kontoanbindung noch nicht vollständig,
  hoher manueller Aufwand); sofort OAuth2 vorziehen und Zwischenblöcke
  überspringen (verworfen: Planreihenfolge und Abhängigkeiten bleiben).
- **Konsequenzen:** Weiter mit Block 17 (OAuth2-Kern) laut Plan; echter
  Ende-zu-Ende-Test mit den Konten vom Betreiber folgt nach den OAuth2-Blöcken
  bzw. sobald die Anbindung nutzbar ist.

## 2026-12-30 – Freigabe Block 17

- **Entscheidung:** Block 17 (OAuth2-Kern für Google/Microsoft:
  Provider-Konfiguration inkl. Scopes/Tenant/Env/Redirect-Validierung, ADR 0009;
  Authorization-Code-Flow mit PKCE `S256` und session-gebundenem einmaligem
  `state`; verschlüsselte Token-Speicherung; Cross-Process-Refresh-Lock auf
  PostgreSQL-Advisory-Locks mit Double-Check; persistiertes exponentielles
  Backoff; `invalid_grant` → Konto `disconnected` ohne Endlos-Retry;
  `storeInitialTokens` unter demselben Lock; Tests mit gemocktem HTTP-Client)
  wurde vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Review-Agent ohne Blocker/Majors/Minors/Nits nach
  Nachbesserungen (u. a. Locking von `storeInitialTokens`, Cross-Connection-
  Lock-Test, leere Redirect-URI-Platzhalter in `.env`, IPv6-localhost,
  `__debugInfo` ohne Secrets, explizite TLS-Optionen, zusätzliche Fehlerpfad-
  Tests); Tests auf dem Server grün (449 Tests, 3398 Prüfungen); `composer
  audit` sauber; Demo-Daten neu eingespielt.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Weiter mit Block 18 (OAuth2-UI + Integration in IMAP/SMTP
  per XOAUTH2) laut Plan; echte OAuth-Client-Werte folgen in `.env.local` bzw.
  Server-Env, wenn Gmail-/Outlook-Konten verbunden werden.

## 2026-12-30 – Freigabe Block 18 und Weiterbau bis zum Kontotest

- **Entscheidung:** Block 18 (OAuth2-UI: Anmeldeart im Kontoformular,
  Verbinden/Erneut verbinden/Trennen in der Kontenliste, Callback-Route mit
  State/PKCE, CSRF und Rate-Limit, Kontozuordnung; XOAUTH2 für IMAP und SMTP
  inkl. Token-Refresh und Fehler-Mapping; Scheduler-Skip für getrennte
  OAuth-Konten ohne Token; Tests mit gemocktem HTTP-Client/Token-Fakes) wurde
  vom Betreiber freigegeben und in `main` übernommen. Der Betreiber möchte ohne
  Zwischenfreigaben bis zu dem Stand weiterbauen, an dem eigene Konten
  verbunden und das Programm getestet werden können.
- **Kontext/Grund:** Review-Agent nach Nachbesserungen ohne offene Befunde
  (u. a. `offline_access`-Sonderfall bei Microsoft-Scopes, Pflichtfeld/Disabled-
  Verhalten im OAuth2-Formular, `keepCredentials` beim Wechsel OAuth2 →
  Passwort, Trennen auch ohne Provider-Konfiguration, idempotentes
  `reconnectRequired`, Wire-Level-XOAUTH2-Tests); Tests auf dem Server grün
  (485 Tests, 3882 Prüfungen); `composer audit` sauber; Demo-Daten neu
  eingespielt.
- **Alternativen:** Nach jedem weiteren Block einzeln freigeben (verworfen:
  Der Betreiber möchte zügig zum testbaren Stand mit echten Konten); direkt ohne
  Block 19 weiter (verworfen: Presets/Hinweise/Provider-Doku erleichtern das
  Verbinden echter Konten).
- **Konsequenzen:** Weiter mit Block 19 (Provider-Presets + App-Passwort-
  Feinschliff) bis zur Kontotest-Bereitschaft; echte Zugangsdaten/OAuth-Client-
  werte bleiben beim Nutzer bzw. in `.env.local`/Server-Env.

## 2026-12-31 – Freigabe Block 19 und Kontotest-Bereitschaft

- **Entscheidung:** Block 19 (Provider-Presets, App-Passwort-/Anmeldehinweise,
  Provider-Einrichtungsanleitung, klare Fehlermeldungen und Tests) wurde im
  Rahmen des Auftrags „weiter bis zum testbaren Stand mit echten Konten“ in
  `main` übernommen. Damit ist Meilenstein 6 code-seitig abgeschlossen
  (Gmail/Outlook OAuth2, GMX/Gmail/eigene Domain per Passwort/App-Passwort,
  Provider-Hinweise und Einrichtungshilfe). Nächster Schritt ist der Kontotest
  durch den Betreiber; danach folgen Block 20 (2FA + Security-Header/Prod-Härtung) und
  Block 21 (Remote/CI/Deployment/Backup).
- **Kontext/Grund:** Review-Agent nach Nachbesserungen ohne offene Befunde
  (u. a. Google-Scope/Personal-Modus und Exchange-Online-Berechtigungen in der
  Anleitung, Outlook im CLI abgelehnt und im Formular nur mit OAuth2, korrekte
  Microsoft-365-SMTP-Freigabe, zentrale Outlook-Consumer-Domain-Liste,
  `.env.local`-Sync-Hinweis, Redirect-URI-Unterschiede Google/Entra,
  Provider-Wechsel setzt Anmeldeart zurück); Tests auf dem Server grün
  (493 Tests, 4031 Prüfungen); `composer audit` sauber; Demo-Daten neu
  eingespielt.
- **Alternativen:** Sofort mit Block 20/21 (2FA/Härtung/Deployment) weitermachen
  (verworfen: Der Betreiber möchte zuerst echte Konten verbinden und das Programm
  testen); ohne Einrichtungshilfe übergeben (verworfen: OAuth-/App-Passwort-
  Schritte wären unnötig fehleranfällig).
- **Konsequenzen:** Kontotest auf dem Server (Dev-Umgebung, Heimnetz/
  VPN; OAuth-Tests über SSH-Tunnel/localhost oder später HTTPS); echte
  Zugangsdaten/OAuth-Client-Werte trägt Betreiber in die lokale `.env.local` bzw.
  Server-Env ein (nie ins Repo). 2FA/Prod-Härtung folgen vor Go-Live in
  Block 20/21.

## 2027-01-01 – Block 20 vor echten Konten: 2FA-Pflicht und Sicherheits-Härtung

- **Entscheidung:** Vor dem Verbinden echter Konten wird Block 20 (2FA-Pflicht
  mit TOTP + Backup-Codes + CLI-Reset, Security-Header/CSP/HSTS,
  Prod-Defaults) umgesetzt. Der Dev-Schnellzugang wird über
  `DEV_QUICK_LOGIN_ENABLED` standardmäßig deaktiviert (`0`, nur `dev`/`test`),
  führt neue Konten in den Pflicht-Setup und lehnt Konten mit aktivierter 2FA
  ab. Pakete: `scheb/2fa-bundle`, `scheb/2fa-totp`, `scheb/2fa-backup-code`,
  `bacon/bacon-qr-code` (ADR 0011).
- **Kontext/Grund:** Die Sicherheitsprüfung vor dem Kontotest zeigte, dass der
  Server in `APP_ENV=dev` lief, `/dev/quick-login` einen direkten Admin-Zugang
  ohne zweiten Faktor bot, 2FA/CSP/HSTS/Secure-Cookies/Prod-Defaults fehlten.
  Mit echten Postfach-Zugangsdaten wäre das Risiko zu hoch; die
  Sicherheitsanforderungen der Projektregeln verlangen 2FA vor Go-Live.
- **Alternativen:** Zuerst echte Konten im Dev-Betrieb verbinden (verworfen:
  Dev-Schnellzugang/fehlende 2FA und Header wären zu riskant); sofort
  öffentliches GitHub-Repo anlegen (zurückgestellt: Bereinigung privater
  Angaben/History noch offen); 2FA optional lassen (verworfen: Pflicht laut
  Plan/Regeln).
- **Konsequenzen:** Beim nächsten Login ist die 2FA-Einrichtung Pflicht
  (Authenticator-App + Backup-Codes); für das bestehende Dev-Konto muss vorher
  ein Passwort gesetzt werden (`app:user:reset-password`). Verlorene Geräte
  werden per `app:user:2fa:reset <email>` und Backup-Codes behandelt.
  Produktionswerte für `TRUSTED_HOSTS`/`TRUSTED_PROXIES` und HTTPS/Deployment
  folgen in Block 21; die Repo-Veröffentlichung wartet auf eine Entscheidung
  zur Bereinigung.

## 2027-01-01 – Freigabe Block 20

- **Entscheidung:** Block 20 (2FA-Pflicht mit TOTP + Backup-Codes + Setup-Gate
  + CLI-Reset, CSP/Security-Header, Prod-Defaults, Dev-Schnellzugang standardmäßig
  aus) wurde vom Betreiber freigegeben und in `main` übernommen.
- **Kontext/Grund:** Frischer Read-only-Review-Agent nach Befundbehebungen ohne
  verbleibende Findings (u. a. zustandsbasiertes Setup-Gate,
  Session-Invalidierung nach CLI-Reset, Legacy-Session-Kompatibilität, kein
  TOTP-Klartext/Backup-Codes in Session, Code-Reuse beim Setup, eingeschränkte
  Setup-Routen). Tests auf dem Server grün (530 Tests, 4643 Prüfungen);
  `composer audit` sauber; Prod-Cache-Warmup grün.
- **Alternativen:** keine (Freigabeentscheidung).
- **Konsequenzen:** Block 20 ist in `main`; Block 21 (Deployment/Backups/CI)
  folgt. Für echte Konten muss beim ersten Login zuerst die 2FA eingerichtet
  werden.

## 2027-01-01 – Öffentliches Repository nach Bereinigung

- **Entscheidung:** Das GitHub-Repo `Errenge/MailHub` wird öffentlich gestellt.
  Vorher werden persönliche Daten und private Infrastrukturangaben (Name,
  private IP-Adressen, VPN-/Serverdetails, lokale Pfade, SSH-/Sync-Hinweise,
  persönliche Test-E-Mail) aus den Dateien und der gesamten Git-Historie
  entfernt. Künftig dürfen solche Daten nicht mehr in Code, Tests, Doku,
  Commit-Messages oder Historie gelangen (Regel in `AGENTS.md`/`docs/02`).
- **Kontext/Grund:** Ausdrücklicher Wunsch des Betreibers; die bisherige Doku
  enthielt konkrete lokale/Server-Betriebsdetails, die nicht für die
  Öffentlichkeit bestimmt sind. Die älteren Einträge in diesem Decision Log
  wurden zur Bereinigung anonymisiert, der Inhalt der Entscheidungen bleibt
  erhalten.
- **Alternativen:** Repo privat lassen (verworfen: Wunsch nach öffentlichem
  Repo); unbereinigt veröffentlichen (verworfen: Privatsphäre/Infrastruktur);
  komplett neue Einzel-Commit-Historie (verworfen: gewachsene Historie soll
  erhalten bleiben, daher bereinigte Historie).
- **Konsequenzen:** Repo öffentlich mit bereinigter History und aktiver CI;
  echte Betriebsdetails (Server, VPN, Pfade, Zugänge) stehen nur in lokaler,
  nicht versionierter Doku. Neue Commits folgen dem PR-/CI-Workflow ab
  Block 21.

## 2027-01-01 – Private Dev-Umgebung mit Dev-Schnellzugang

- **Entscheidung:** Die Dev-Umgebung von MailHub ist netzseitig beschränkt:
  Der Web-Port wird auf dem Server nur noch an `127.0.0.1` (SSH-Tunnel) und die
  Tailscale-IP gebunden, nicht mehr an die LAN-IP; Mailpit ist nur auf
  `127.0.0.1` erreichbar. Kein Port-Forwarding, kein Tailscale Funnel. In
  dieser privaten Dev-Umgebung wird `DEV_QUICK_LOGIN_ENABLED=1` gesetzt; die
  Schnellzugangs-Sitzung überspringt das 2FA-Setup-Gate (Token-Markierung),
  normaler Passwort-Login bleibt 2FA-pflichtig. In `prod` bleiben Button/Route
  404 und 2FA Pflicht; die spätere Prod-Instanz wird separat mit HTTPS/
  Reverse Proxy betrieben (Block 21).
- **Kontext/Grund:** Der Betreiber möchte in der Entwicklungsumgebung weiter
  per Button einloggen können, ohne dass die Dev-Instanz von außen oder für
  jedes LAN-Gerät erreichbar ist. Docker-Ports umgehen UFW; deshalb muss die
  Einschränkung über die Port-Bindings bzw. das Tailnet erfolgen.
- **Alternativen:** Dev öffentlich/LAN-weit mit deaktiviertem Schnellzugang
  (verworfen: unpraktisch für Entwicklung, LAN zu breit); Schnellzugang
  ungeschützt in Prod (verworfen: 2FA-Pflicht).
- **Konsequenzen:** Dev ist nur über Tailnet oder SSH-Key-Tunnel erreichbar;
  wer dort Zugriff hat, kann den Dev-Admin per Button übernehmen (gewollt für
  diese Instanz, keine echten Prod-Daten). Prod folgt getrennt in Block 21.

## 2027-01-01 – Kurze Tailscale-URLs und getrennte Session-Cookies

- **Entscheidung:** Die Umgebungen werden über den kurzen Tailscale-Hostnamen
  (Gerätename, z. B. `http://<server>:8081/login` für Dev und
  `http://<server>:8082/login` für Prod) und unterschiedliche Ports getrennt.
  Dev/Test nutzen den Session-Cookie-Namen `mailhub_dev_session`, Prod
  `mailhub_prod_session`, damit Cookies sich trotz gleichem Hostnamen nicht
  überschreiben (Cookies sind nicht an Ports gebunden). Für HTTPS mit kurzem
  Hostnamen wäre eine lokale CA/Installation oder eine eigene Domain nötig;
  ohne Zusatzinstallation bleiben kurze Tailscale-URLs HTTP innerhalb des
  Tailnets (WireGuard-verschlüsselt). OAuth-Provider mit HTTPS-Pflicht nutzen
  bei Bedarf den vollständigen `*.ts.net`-Namen oder später eine Domain.
- **Kontext/Grund:** Wunsch nach kurzen, merkbaren URLs ohne zusätzliche
  Zertifikate/Downloads; Tailscale liefert MagicDNS-Kurznamen pro Gerät, aber
  HTTPS-Zertifikate nur für `*.ts.net`.
- **Alternativen:** Eigene Domain mit öffentlichem HTTPS (später möglich);
  interne CA mit Root-Zertifikat auf allen Geräten (verworfen: Zusatzaufwand);
  lange `*.ts.net`-URLs (weniger merklich).
- **Konsequenzen:** Getrennte Cookies sind vorbereitet; der Gerätename des
  Servers ist pro Gerät (nicht pro Projekt) und sollte neutral gewählt werden
  (z. B. `server`), wenn mehrere Projekte auf demselben Server laufen.

## 2027-01-01 – Block 21 vorbereitet: Tailnet-Prod und Backups auf Haupt-PC

- **Entscheidung:** Die Prod-Instanz bleibt wie Dev ausschließlich im Tailnet
  erreichbar (kein öffentliches Deployment); kurze URLs über den
  Tailscale-Gerätenamen (`http://<server>:8081` Dev, `http://<server>:8082`
  Prod). Prod wird als eigener Compose-Stack mit separatem Laufzeitverzeichnis,
  eigener DB/Volumes und ohne Mailpit vorbereitet; die Live-Inbetriebnahme
  folgt später. Für Tailnet-HTTP werden `APP_HTTPS_REDIRECT=0` und
  `APP_COOKIE_SECURE=0` in der Prod-`.env.local` gesetzt (WireGuard schützt
  den Transport; Abweichung von der HTTPS-Regel bewusst dokumentiert, bei
  späterem HTTPS/Domain wieder `1/1`). Verschlüsselte Backups (PostgreSQL +
  Anhänge, OpenSSL, separater Backup-Schlüssel) werden zusätzlich auf den
  Haupt-PC kopiert.
- **Kontext/Grund:** Wunsch des Betreibers, keine öffentliche Prod-Instanz zu
  betreiben und Backups zusätzlich lokal auf dem Haupt-PC zu haben; Dev/Prod
  über denselben Tailscale-Host mit unterschiedlichen Ports und getrennten
  Cookies.
- **Alternativen:** Öffentliche Prod-Instanz mit Domain/HTTPS (zurückgestellt);
  Backups nur auf dem Server (verworfen: Serverausfall würde Backups
  mitnehmen); HTTPS über `*.ts.net` oder interne CA (zurückgestellt, da lange
  URL bzw. Zusatzinstallation).
- **Konsequenzen:** `docker-compose.prod.yml`, `deploy/prod.env.example`,
  `scripts/backup.sh`, `scripts/restore.sh`, `scripts/pull-backups.ps1` und
  `docs/06-betrieb.md` liegen vor; Backup und Restore in eine temporäre
  Test-DB wurden auf dem Server erfolgreich geprüft. Live-Prod, automatischer
  Backup-Timer und Handy-Test folgen als nächste Schritte.

## 2027-01-01 – Block 21 live: Tailnet-Prod und Backups aktiv

- **Entscheidung:** Block 21 wurde freigegeben und umgesetzt: separate
  Prod-Instanz im Tailnet auf Port `8082` (getrennte DB/Volumes, `APP_ENV=prod`,
  kein Schnellzugang, HTTP über WireGuard gemäß dokumentierter Ausnahme),
  verschlüsselte Backups mit täglichem Server-Cron und täglicher Abholung +
  Prüfsummenprüfung auf dem Haupt-PC. Backup/Restore in temporäre Test-DB
  erfolgreich geprüft.
- **Kontext/Grund:** Der Betreiber hat Block 21 genehmigt und wollte Prod
  parallel zum GMX-Test fertigstellen; keine öffentliche Freigabe, keine
  zusätzlichen Zertifikate/Downloads.
- **Alternativen:** Prod später (verworfen: jetzt freigegeben und umgesetzt);
  Backups nur auf dem Server (verworfen: zusätzliche Kopie auf Haupt-PC
  gewünscht).
- **Konsequenzen:** Prod-Login und Dev stehen getrennt bereit (getrennte
  Cookie-Namen/DB); in Prod muss einmalig ein Admin-Konto + 2FA eingerichtet
  werden; GMX-Konto wird im Dev-UI verbunden und geprüft; Handy-/Block-22-Test
  folgt.
