# 01 – Projektplan

Persönlicher, selbst gehosteter E-Mail-Aggregator: mehrere Postfächer an einem Ort –
im Web und auf dem Handy. Projektinhaber: der Betreiber.

## Ziel

- Mehrere E-Mail-Konten zentral verwalten (**Unified Inbox**)
- Konten: **Gmail**, **Outlook/Microsoft 365**, **GMX**; später eigene Domain (IMAP/SMTP)
- Lesen, Suchen, **Verschieben**, **Löschen**, **Senden/Antworten**, Anhänge
- Web-App, responsive/mobile-first, self-hosted auf kleinem Server
- Stabil gegen „Konten ständig entkoppelt“: eigene OAuth-Clients, sauberes
  Token-Refresh, App-Passwörter wo sinnvoll

## Nicht-Ziele (MVP)

- Kein eigener Mailserver (Mails bleiben bei den Providern)
- Kein Kalender/Kontakte (später)
- Kein Spamfilter-Eigenbau
- Kein Mehrbenutzer-Betrieb (Single-User-MVP: ein Admin-Konto für den Betreiber, keine
  Registrierung, ADR 0006)

## MVP-Meilensteine

| # | Meilenstein | Umfang |
|---|---|---|
| 1 | Projekt-Setup | Docker (PHP 8.4, nginx, PostgreSQL 17, Worker), Symfony 7.4, Tailwind, `/health`, Qualitätswerkzeuge, CI |
| 2 | Konten-Modell + IMAP-Sync | `Account`-Entity, verschlüsselte Zugangsdaten, IMAP-Verbindung, Sync-Worker, erst ein Konto |
| 3 | Basis-Login + UI + Inbox + Lesen + Suche | Basis-Login (ohne 2FA), UI-Shell/i18n, Konten-/Ordner-UI, Unified Inbox, Detailansicht inkl. Anhänge, Suche, mobile-first UI |
| 4 | Verschieben/Löschen | IMAP `UID MOVE`, Fallback nur mit UIDPLUS (`UID COPY` + `\Deleted` + `UID EXPUNGE`, nie globales `EXPUNGE`), Bestätigung, lokale Synchronisation |
| 5 | Senden (SMTP) | Verfassen, Antworten, Anhänge, Versand über Symfony Mailer |
| 6 | OAuth2 + App-Passwörter | Gmail/Outlook OAuth2, GMX/eigene Domain per App-Passwort |
| 7 | 2FA + Deployment + Hardening | 2FA für den MailHub-Login, Security-Header, kleiner Server, HTTPS/Reverse Proxy, Backups, Handy-Zugriff |

**Reihenfolge-Hinweis:** Bis Meilenstein 7 läuft MailHub ausschließlich lokal (Bindung
an `127.0.0.1`) und wird nicht extern erreichbar gemacht; 2FA ist Pflicht vor jedem
externen Zugriff. Basis-Login gibt es ab Block 7 (Meilenstein 3), also bevor die erste
Mail-Ansicht gebaut wird. OAuth2 kommt in Meilenstein 6 – bis dahin wird der Sync mit
einem passwortfähigen Konto (GMX/eigene Domain per App-Passwort) entwickelt. Das
GitHub-Repo `Errenge/MailHub` wird zu Beginn von Block 21 (vor dem Deployment) angelegt,
damit CI und Deploy von grünem `main` laufen.

**Detaillierter Block-für-Block-Plan:** `04-umsetzungsplan.md`.

## Architektur (grob)

1. **Konten:** Provider, Host/Port, Auth-Typ (OAuth2/Passwort), verschlüsselte Tokens
2. **Sync-Worker:** holt Ordner + Nachrichten pro Konto, speichert Metadaten/Bodies
   in lokaler DB; idempotent über Konto/Ordner/UID (+ `UIDVALIDITY`)
3. **Lokale DB:** Cache für Unified Inbox, Suche, Offline; Mapping Konto/Ordner/UID
4. **Aktionen:** Lesen, Verschieben, Löschen, Senden (SMTP) – nur nach Nutzeraktion
5. **Web-UI:** Unified Inbox, Konto-/Ordnerbaum, Lesen, Verfassen, Suche, responsiv
6. **Auth:** Login für MailHub selbst (2FA), Rate-Limits, Tokens verschlüsselt,
   keine Mail-Inhalte loggen

Details: `03-architektur.md`, Entscheidungen: `adr/`.

## Stolpersteine

- **OAuth:** Google-App im Testing-Modus → Refresh-Token läuft nach 7 Tagen ab; für
  privat ggf. App-Passwort. Microsoft: Basic Auth abgeschaltet, OAuth2 nötig.
- **Gmail:** Labels ≠ klassische Ordner, „All Mail“, Trash-Semantik.
- **Rate-Limits / große Postfächer:** erst Header, Bodies/Anhänge bei Bedarf.
- **Sicherheit:** Tokens/Passwörter verschlüsselt, TLS, CSRF, kein Logging von
  Mail-Inhalten, Backups.
- **Große Postfächer:** Sync muss inkrementell und abbrechbar sein.

## Status

- **2026-12-19:** Projekt angelegt, Stack entschieden (Symfony 7.4, PostgreSQL 17,
  Tailwind, lokales Docker). Regeln + Doku (Block 0). Nächster Schritt: Block 1 –
  Docker-Grundgerüst + Symfony-Skeleton.
