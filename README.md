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

## Vorgeschlagener Stack

- PHP 8.3+ / **Symfony 7.4 LTS**, Twig, Symfony UX (Turbo/Stimulus), Tailwind CSS
- Doctrine ORM, MariaDB oder PostgreSQL
- Symfony Messenger (Sync-Worker)
- IMAP/SMTP: `ddeboer/imap` oder `webklex/php-imap`; Symfony Mailer für SMTP
- OAuth2 für Gmail/Outlook (Google-/Azure-App), App-Passwörter für GMX/eigene Domain
- Lokal Docker (PHP-FPM, nginx, DB), später kleiner VPS
- GitHub-Repo: `Errenge/MailHub` (privat, noch nicht angelegt)

## Architektur (grob)

1. **Konten**: Provider, Host/Port, Auth-Typ (OAuth2/Passwort), verschlüsselte Tokens
2. **Sync-Worker**: holt Ordner + Nachrichten pro Konto (IMAP IDLE/Polling), speichert Metadaten/Bodies in lokaler DB
3. **Lokale DB**: Cache für Unified Inbox, Suche, Offline; Mapping Konto/Ordner/UID
4. **Aktionen**: Lesen, Verschieben (IMAP `MOVE` bzw. `COPY`+`DELETE`+`EXPUNGE`), Löschen, Senden (SMTP)
5. **Web-UI**: Unified Inbox, Konto-/Ordnerbaum, Lesen, Verfassen, Suche, responsiv
6. **Auth**: Login für MailHub selbst (2FA), Tokens verschlüsselt, keine Mail-Inhalte loggen

## MVP-Meilensteine

1. Projekt-Setup (Docker, Symfony, DB, CI)
2. Konten-Modell + IMAP-Verbindung + Sync-Worker (erst ein Konto)
3. Unified Inbox + Lesen + Ordner
4. Verschieben/Löschen
5. Senden (SMTP)
6. OAuth2 für Gmail/Outlook, App-Passwörter GMX/eigene Domain
7. Deployment auf kleinem Server + Handy-Zugriff (HTTPS, Auth, 2FA)

## Stolpersteine

- **OAuth**: Google-App im Testing-Modus → Refresh-Token läuft nach 7 Tagen ab; für privat ggf. App-Passwort. Microsoft: Basic Auth abgeschaltet, OAuth2 nötig.
- **Gmail**: Labels ≠ klassische Ordner, „All Mail“, Trash-Semantik
- **Rate-Limits / große Postfächer**: erst Header, Bodies/Anhänge bei Bedarf
- **Sicherheit**: Tokens/Passwörter verschlüsselt, TLS, CSRF, kein Logging von Mail-Inhalten, Backups

## Status

- Projekt angelegt (2026-12-19), Planung offen. Nächster Schritt: Stack/Architektur bestätigen und MVP-Plan konkretisieren.
