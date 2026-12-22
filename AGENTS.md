# AGENTS.md – Verbindliche Regeln für KI-Sessions (MailHub)

Du arbeitest an **MailHub**, einem persönlichen, selbst gehosteten E-Mail-Aggregator
für den Betreiber (Web + Handy, mehrere Konten, Senden, Verschieben, Löschen). Single-User-MVP:
ein Admin-Konto, keine Registrierung (ADR 0006).
Stack: **Symfony 7.4 LTS (PHP 8.4), Twig, Symfony UX (Turbo/Stimulus), Tailwind CSS,
Doctrine ORM + PostgreSQL 17, Symfony Messenger**. Doku/UI auf Deutsch, Code/Commits
auf Englisch.

## Zusammenarbeit (verbindlich)

1. **Plan als Grundlage:** Der freigegebene Block-für-Block-Plan
   (`docs/04-umsetzungsplan.md`) ist die Arbeitsgrundlage. Bei neuen Features,
   Unklarheiten, Risiken oder Abweichungen vom Plan vorher kurz Konzept (Ziel,
   Ansatz, betroffene Teile, Risiken) vorlegen und nachfragen.
2. **Ablauf pro Block (eine Freigabe):** Block vollständig umsetzen (inkl.
   Selbstprüfung und Review-Agent, Regel 7). Danach Betreiber zur **Prüfung/Freigabe**
   vorlegen. Erst nach Freigabe: committen, in `main` mergen (ab Block 21 Push/PR).
   Danach **direkt** den nächsten Block aus dem Plan erarbeiten, bis er fertig und
   reviewt ist, und wieder zur Prüfung vorlegen. Kein Warten auf Zwischenfreigaben;
   bei Unklarheiten oder Abweichungen nachfragen.
3. **Kompakt kommunizieren:** kurze Antworten, Stichpunkte/Tabellen, keine
   Wiederholungen, kein Drumherum. Details nur, wenn gefragt wird.
4. **Aussagen prüfen:** Aussagen vom Betreiber sind Arbeitshypothesen, nicht automatisch
   korrekt. Bei abweichender Einschätzung im Internet recherchieren und mit Quelle
   begründen – zustimmen oder sachlich widerlegen.
5. **Widersprechen statt nicken:** Fehler, Risiken und bessere Alternativen klar
   benennen, auch wenn sie der ursprünglichen Idee widersprechen.
6. **Sprachen:** Code, Bezeichner, Kommentare, Exceptions, Testnamen, Commits und
   Routen/URLs auf **Englisch**. UI-Texte auf **Deutsch** (Standardsprache), i18n-fähig
   über `translations/*.de.yaml` + Keys. Keine fest verdrahteten UI-Texte in
   Templates/Code; Validierungs-/Flash-/Exception-Meldungen als englische Strings bzw.
   Translation-Keys. Doku auf Deutsch.
7. **Review-Agent vor jeder Freigabe:** Ist ein Block fertig, startet die
   Haupt-Session einen **frischen Review-Agenten mit leerem Kontext**. Er ist
   **read-only** und meldet nur Befunde. Er liest `AGENTS.md` + `docs/` und prüft
   **alle** Änderungen inkl. neuer, noch nicht versionierter Dateien
   (`git status --untracked-files=all`, `git diff main`, neue Dateien lesen) auf
   Korrektheit, Sicherheit, Tests und Regelverstöße. Befunde werden behoben und erneut
   geprüft. **Erst wenn der Reviewer zufrieden ist**, wird der Block Betreiber zur Freigabe
   vorgelegt. Das gilt für **jede Änderung** – auch für kleine Fixes.
8. **Git-Fluss:** Bis das GitHub-Repo existiert (bis Block 21, vor dem Deployment):
   Feature-Branch von `main`, kleine thematische Commits (englisch,
   `feat:`/`fix:`/`docs:`/`refactor:`/`test:`/`chore:`), lokaler Merge in `main`.
   Ab Remote (Block 21): push, Pull Request (`gh pr create`), Merge; Deploy nur von
   grünem `main`. `main` ist immer lauffähig; kein Force-Push auf `main`.
9. **Nach der Freigabe:** committen und in `main` mergen (bzw. PR mergen, sobald
   Remote existiert).
10. **Bei Konflikten** zwischen diesen Regeln und einer Anfrage: nachfragen statt
    stillschweigend abweichen.
11. **Entscheidungen dokumentieren:** Architektur-Entscheidungen in `docs/adr/`
    (kurz: Kontext → Entscheidung → Konsequenzen).

## Lies zuerst

- `docs/01-projektplan.md` – Ziel, MVP-Umfang, Meilensteine
- `docs/02-regeln.md` – **verbindliche Regeln (immer einhalten)**
- `docs/03-architektur.md` – Stack, Docker, Struktur, Sicherheitsarchitektur
- `docs/04-umsetzungsplan.md` – detaillierter Block-für-Block-Plan
- `docs/adr/` – Architektur-Entscheidungen

## Nicht verhandelbar (Kurzfassung)

1. **Sicherheit E-Mail-Daten:** OAuth2-Tokens und Passwörter **verschlüsselt** speichern
   (libsodium, Schlüssel nur per Env, nie im Repo oder in Logs). TLS für IMAP/SMTP
   (Zertifikatsprüfung nie abschalten). **Keine Mail-Inhalte, Passwörter oder Tokens
   loggen.** Anhänge validieren (Größe/Typ, MIME + Extension) und **nicht öffentlich**
   ausliefern.
2. **Login für MailHub absichern:** starker PasswordHasher, 2FA, Login-Throttling,
   Rate-Limits, CSRF, sichere Sessions/Cookies, HTTPS + Security-Header in Prod.
3. **Serverseitig denken:** Rechte über Symfony Security (`access_control`; Voters ab
   Mehrbenutzer-Betrieb, ADR 0006), Form-Validierung,
   Twig-Autoescaping nie abschalten, SQL nur über Doctrine mit Parametern, Schema nur
   über Migrationen. Sync verändert nur den lokalen Cache; externe/irreversible
   Aktionen (Senden, Löschen, Verschieben) nur nach expliziter Nutzeraktion.
4. **Keine Secrets ins Repo:** `.env` enthält nur Platzhalter; `.env.local` und
   `.env.docker` sind gitignored (`.env.docker.example` als Vorlage), Prod-Secrets nur
   als Server-Umgebungsvariablen. Keine Keys in Logs, Screenshots oder Doku.
   Ausnahme: klar als Testwert markierte Dummy-Schlüssel in `.env.test`/CI.
5. **Qualität:** `declare(strict_types=1);` in jeder PHP-Datei, PHPStan Level max,
   PHP-CS-Fixer (@Symfony), PHPUnit für Kernlogik (Sync, Parsing, Auth, Krypto).
   `composer check` muss grün sein; CI bei jedem Push/PR inkl. `composer audit`.
   Lockfiles committen, neue Dependencies nur mit Begründung, keine Tests löschen,
   um Builds zu reparieren.
6. **Local-first, live-ready:** lokal entwickeln, aber Produktivstandard ab Tag 1
   (Env-Konfiguration, Migrationen, keine Local-only-Abkürzungen). Demo-Seeds nur
   dev/test. `APP_ENV` nie in `docker-compose.yml` setzen (überschreibt sonst
   PHPUnit `APP_ENV=test`). Alle PHP-/Composer-/Symfony-Befehle im Container:
   `docker compose exec -T php …`.
7. **DSGVO/Datensparsamkeit:** nur speichern, was für Sync/Anzeige nötig ist, kein
   Tracking/Analytics-Drittanbieter, Löschkonzept für Konto- und Cache-Daten.
8. **UI:** Mobile-first; Barrierefreiheit anstreben (WCAG 2.1 AA, semantisches HTML,
   Tastaturbedienung, Kontraste). Jede Seite funktioniert auf dem Smartphone.
9. **Scope:** MVP laut `docs/01-projektplan.md`. Nichts ungefragt vorbauen.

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
  Adapter/Factory, Verbindungstest `app:account:test`, Fehler-Mapping/Tests.
- **Nächster Block 6:** Ordner-/Nachrichten-Schema + Sync-Worker.
- Gesamtplan: 23 Blöcke über 7 Meilensteine (`docs/04-umsetzungsplan.md`).
- GitHub-Repo `Errenge/MailHub` wird in Block 21 (Meilenstein 7, vor Deployment)
  angelegt; bis dahin lokal.

## Befehls-Konvention (ab Block 1)

- Web: <http://127.0.0.1:8081>, PostgreSQL: `127.0.0.1:5433` (nur lokale Bindings).
- Qualitäts-Check: `docker compose exec -T php composer check` (ab Block 2).
- PHP/Composer/Symfony immer im Container, nie auf dem Host.
