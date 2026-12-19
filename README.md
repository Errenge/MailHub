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
- IMAP: noch offen (`ddeboer/imap` oder `webklex/php-imap`, Entscheidung Meilenstein 2); SMTP: Symfony Mailer
- OAuth2 für Gmail/Outlook (Google-/Azure-App), App-Passwörter für GMX/eigene Domain
- Lokal Docker (PHP-FPM, nginx, PostgreSQL, Worker), später kleiner VPS
- GitHub-Repo: `Errenge/MailHub` (privat, wird in Block 21 vor dem Deployment angelegt; bis dahin lokal)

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

## Stolpersteine

- **OAuth**: Google-App im Testing-Modus → Refresh-Token läuft nach 7 Tagen ab; für privat ggf. App-Passwort. Microsoft: Basic Auth abgeschaltet, OAuth2 nötig.
- **Gmail**: Labels ≠ klassische Ordner, „All Mail“, Trash-Semantik
- **Rate-Limits / große Postfächer**: erst Header, Bodies/Anhänge bei Bedarf
- **Sicherheit**: Tokens/Passwörter verschlüsselt, TLS, CSRF, kein Logging von Mail-Inhalten, Backups

## Status

- Projekt angelegt (2026-12-19). Stack/Architektur entschieden, Regeln + Doku in `AGENTS.md` und `docs/` (Block 0).
- Nächster Schritt: Block 1 – Docker-Grundgerüst + Symfony-Skeleton + Tailwind + `/health`.
