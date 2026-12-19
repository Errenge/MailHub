# AGENTS.md – Regeln für KI-Sessions (MailHub)

Du arbeitest an **MailHub**, einem persönlichen, selbst gehosteten E-Mail-Aggregator für den Betreiber
(Web + Handy, mehrere Konten, Senden, Verschieben, Löschen).

## Lies zuerst

- `README.md` – Ziel, Stack-Vorschlag, Architektur, MVP-Meilensteine

## Zusammenarbeit

1. **Erst planen, dann coden.** Vor jedem Feature kurzes Konzept (Ziel, Ansatz, betroffene Teile, Risiken); keine Code-Änderungen ohne Freigabe.
2. **Block-Freigabe:** Code nur blockweise vorlegen; nach dem Block warten, bis Betreiber freigibt.
3. **Kompakt kommunizieren:** kurze Antworten, Stichpunkte/Tabellen, kein Drumherum.
4. **Aussagen prüfen:** Bei abweichender Einschätzung recherchieren und mit Quelle begründen.
5. **Widersprechen statt nicken:** Fehler, Risiken und bessere Alternativen klar benennen.
6. **Sprache:** Code/Bezeichner/Kommentare/Commits auf Englisch; UI/Texte auf Deutsch (i18n-fähig).

## Sicherheit (E-Mail-Daten!)

- OAuth2-Tokens und Passwörter **verschlüsselt** speichern; niemals im Klartext oder im Repo.
- TLS für IMAP/SMTP; keine Mail-Inhalte/Passwörter/Tokens loggen.
- Login für MailHub selbst absichern (starke Passwörter, 2FA, Rate-Limits, CSRF).
- Keine Secrets in `.env`; `.env.local` ist gitignored.
- Anhänge validieren (Größe/Typ), nicht öffentlich ausliefern.
- DSGVO/Datensparsamkeit: nur speichern, was für Sync/Anzeige nötig ist; Löschkonzept.

## Qualität

- `declare(strict_types=1);` in jeder PHP-Datei.
- PHPStan Level max, PHP-CS-Fixer (@Symfony), PHPUnit für Sync-/Parsing-/Auth-Logik.
- `composer check` muss grün sein; CI bei jedem Push/PR.
- Neue Dependencies nur mit Begründung; Lockfiles committen.

## Git

- `main` immer lauffähig; Features auf Branches; kleine Commits (`feat:`/`fix:`/`docs:`/`refactor:`/`test:`/`chore:`).
- Commits auf Englisch. Kein Force-Push auf `main`.

## Arbeitsumgebung

- Lokal Docker (PHP 8.3+/8.4, nginx, MariaDB/PostgreSQL); PHP/Composer/Symfony im Container.
- Local-first, live-ready: Env-Konfiguration, Migrationen, keine Local-only-Abkürzungen.
- Deployment später auf kleinem Server (HTTPS, Reverse Proxy, 2FA).
