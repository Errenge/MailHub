# ADR 0003 – Lokales Docker-Setup, local-first/live-ready

## Kontext

Entwicklung läuft lokal auf Windows (Docker Desktop). Später folgt Deployment auf
einem kleinen Server (Meilenstein 7). Schon jetzt sollen keine Local-only-Abkürzungen
entstehen.

## Entscheidung

- Jetzt nur eine **lokale Dev-Compose-Umgebung**: php (8.4-fpm-alpine), nginx, db
  (postgres:17-alpine), worker (gleiches PHP-Image, Messenger-Consume).
- Gebundene Ports nur an `127.0.0.1`: Web **8081**, DB **5433** (kollisionsfrei zu
  anderen lokalen Projekten: z. B. 8080/3307).
- **Kein** Produktions-/VPS-Setup in diesem Meilenstein; das kommt mit HTTPS,
  Reverse Proxy, Backups und Deploy in Meilenstein 7.
- Live-ready durch: Env-Konfiguration (`.env` nur Platzhalter; `.env.local` und
  `.env.docker` gitignored, `.env.docker.example` als Vorlage; Secrets nie im Repo),
  Migrationen, keine Dev-Abkürzungen im Anwendungscode, Demo-Seeds nur dev/test.
- **`APP_ENV` wird nicht im Compose-File gesetzt**, damit PHPUnit `APP_ENV=test`
  nicht überschreibt.

## Konsequenzen

- Positive: einfacher Einstieg, identische Toolchain im Container, späterer Umzug
  ohne Code-Umbau.
- Negative: Prod-Konfiguration (nginx TLS, PHP-FPM-Tuning, Backup-Cron) muss später
  separat gepflegt werden.
- Alle PHP-/Composer-/Symfony-Befehle laufen im Container.
