# ADR 0001 – Symfony 7.4 LTS + PostgreSQL 17

## Kontext

MailHub braucht ein robustes Backend mit Auth/Security, ORM/Migrationen, Queue-Worker
und später Volltextsuche über viele Nachrichten. PHP/Symfony ist im Umfeld bereits
eingesetzt (in früheren Projekten), Docker ist lokal vorhanden.

## Entscheidung

- **PHP 8.4** mit `declare(strict_types=1);` in jeder Datei.
- **Symfony 7.4 LTS** (Twig, Security, Messenger, Form, Validator, Translation).
- **Doctrine ORM** + **PostgreSQL 17** als Datenbank.
- **MariaDB** wird verworfen; PostgreSQL bietet native Volltextsuche (`tsvector`/GIN)
  für die spätere Mailsuche ohne zusätzlichen Suchdienst.

## Konsequenzen

- Positive: LTS-Support, bekannte Konventionen, starke DB-Suche, saubere Migrationen.
- Negative: PostgreSQL-spezifische Features müssen in Tests (CI-Service-Container)
  mitlaufen; lokal Port 5433, um Kollisionen mit anderen Projekten zu vermeiden.
- Alle Schema-Änderungen laufen über Doctrine-Migrationen.
