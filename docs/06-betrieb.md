# Betrieb: Umgebungen, Deployment und Backups

Stand: 2027-01-01 (Block 21 vorbereitet; Live-Prod-Deployment folgt später).

## Umgebungen und URLs

| Umgebung | URL (nur Tailnet/SSH-Tunnel) | APP_ENV | Schnellzugang |
|---|---|---|---|
| Dev | `http://<server>:8081/login` | `dev` | `DEV_QUICK_LOGIN_ENABLED=1` |
| Prod | `http://<server>:8082/login` | `prod` | `DEV_QUICK_LOGIN_ENABLED=0` (Route 404) |

- Beide Instanzen bleiben ausschließlich im **Tailnet** (bzw. `127.0.0.1` für
  SSH-Tunnel) erreichbar; keine öffentliche Freigabe, kein Port-Forwarding im
  Router, kein Tailscale Funnel.
- Die kurze URL nutzt den Tailscale-Gerätenamen (MagicDNS, z. B.
  `http://<server>:8082/login`). Die Verbindung ist durch WireGuard
  transportverschlüsselt; der Browser zeigt mangels TLS-Zertifikat für den
  Kurznamen kein Schloss.
- **Ausnahme für Prod:** Standardmäßig erzwingt `APP_ENV=prod` HTTPS-Redirect
  (`APP_HTTPS_REDIRECT=1`) und `Secure`-Cookies (`APP_COOKIE_SECURE=1`). Für
  eine reine Tailnet-HTTP-Instanz werden beide in der Prod-`.env.local` auf
  `0` gesetzt (siehe `deploy/prod.env.example`). Sobald eine eigene Domain
  oder ein HTTPS-Reverse-Proxy (auch `https://<server>.<tailnet>.ts.net`)
  davorsteht, wieder auf `1/1` stellen und `TRUSTED_PROXIES`/`TRUSTED_HOSTS`
  anpassen.
- **OAuth-Hinweis:** Google/Microsoft verlangen für Redirect-URIs HTTPS
  (Ausnahme `localhost`). Für Gmail/Outlook in Prod daher entweder eine
  HTTPS-URL (`https://<server>.<tailnet>.ts.net` oder eigene Domain) nutzen
  oder die Einrichtung über einen SSH-Tunnel testen
  (`http://localhost:8081` für Dev bzw. `http://localhost:8082` für Prod;
  bei Prod `^localhost$` zusätzlich in `TRUSTED_HOSTS` aufnehmen).
  Passwort-/App-Passwort-Konten (GMX, eigene Domain) funktionieren direkt über
  die kurze Tailnet-URL.
- Getrennte Session-Cookie-Namen (`mailhub_dev_session` /
  `mailhub_prod_session`) verhindern Cookie-Kollisionen auf demselben Host.

## Produktionsverzeichnis (getrennt von Dev)

Dev und Prod dürfen sich **kein** Verzeichnis, keine Datenbank und keine
Anhänge teilen. Für Prod wird auf dem Server ein eigenes Laufzeitverzeichnis
(z. B. `<prod-dir>`, z. B. `/home/<user>/projects/MailHub-prod`) verwendet:

- gleicher Code-Stand (per Deploy kopiert/aktualisiert),
- eigene `.env.local` (Vorlage: `deploy/prod.env.example`; enthält
  `APP_ENV=prod`, Secrets, `TRUSTED_HOSTS` mit dem Tailscale-Kurznamen und
  `127.0.0.1` für lokale Health-Checks, `APP_HTTPS_REDIRECT=0`,
  `APP_COOKIE_SECURE=0`),
- eigene `.env.docker` (PostgreSQL-Zugangsdaten, nicht im Repo),
- eigene `docker-compose.override.yml` auf dem Server (nicht im Repo), die
  Nginx nur an `127.0.0.1:8082` und die Tailscale-IP bindet (keine LAN-IP):
  ```yaml
  services:
    nginx:
      ports: !override
        - "127.0.0.1:8082:80"
        - "<tailscale-ip>:8082:80"
  ```
- eigene Docker-Volumes (`mailhub-prod_prod-db-data`) und eigenes `var/`
  (Sessions, Anhänge, Backups).

Die Basis-`docker-compose.yml` bleibt unverändert für Dev/Test;
`docker-compose.prod.yml` bringt einen eigenen Compose-Projektnamen
(`mailhub-prod`), keinen Mailpit-Dienst und keinen veröffentlichten DB-Port
mit (auch keine Test-DB-Initialisierung). `APP_ENV` wird bewusst nicht in der
Compose-Datei gesetzt, sondern über die `.env.local` im
Prod-Laufzeitverzeichnis (so bleibt PHPUnit `APP_ENV=test` unberührt).

**Wichtig:** `docker-compose.override.yml` wird bei `-f docker-compose.prod.yml`
**nicht** automatisch geladen. Im Prod-Laufzeitverzeichnis daher einmalig in
der Shell (oder in der Deployment-/Backup-Umgebung) setzen:
```bash
export COMPOSE_FILE=docker-compose.prod.yml:docker-compose.override.yml
```
Alle `docker compose`-Befehle unten verwenden diese Variable; alternativ
überall explizit `docker compose -f docker-compose.prod.yml -f docker-compose.override.yml …`
schreiben. Die Backup-/Restore-Skripte rufen `docker compose` ohne eigene
`-f`-Option auf und respektieren `COMPOSE_FILE` ebenfalls – ohne die
Override-Datei wäre Prod nur auf `127.0.0.1:8082` erreichbar, nicht über den
Tailnet-Kurznamen.

## Deployment-Ablauf (Prod)

1. **Backup zuerst:** aktuelles Prod-Backup erstellen (siehe unten) und
   Schlüssel/Backup getrennt prüfen.
2. Code in `<prod-dir>` aktualisieren (ohne `.env.local`, `.env.docker`,
   `docker-compose.override.yml`, `var/`, `vendor/` zu überschreiben).
3. Im Prod-Verzeichnis mit gesetztem `COMPOSE_FILE`:
   ```bash
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml build
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml run --rm php composer install --no-dev --optimize-autoloader
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml run --rm php php bin/console tailwind:build
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml run --rm php php bin/console asset-map:compile
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml run --rm php php bin/console cache:warmup --env=prod
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml run --rm php php bin/console doctrine:migrations:migrate --no-interaction
   docker compose -f docker-compose.prod.yml -f docker-compose.override.yml up -d
   curl -fsS -H 'Host: <server>' http://127.0.0.1:8082/health
   ```
   (Alternativ mit exportiertem `COMPOSE_FILE=...` ohne die beiden `-f`-Flags;
   der Host-Header ist nötig, sofern `127.0.0.1` nicht in `TRUSTED_HOSTS`
   steht – die Vorlage enthält es bereits.)
   Prod-Admin einmalig anlegen:
   `docker compose … exec php php bin/console app:user:create` (ohne `-T`,
   verdeckte Passworteingabe; danach Login + 2FA-Einrichtung).
4. Worker/Scheduler prüfen (gleiche Compose-Dateien bzw. exportiertes `COMPOSE_FILE`):
   `docker compose -f docker-compose.prod.yml -f docker-compose.override.yml ps` (alle `Up`).
5. Bei Fehlern: Code auf vorherigen Stand zurücksetzen, ggf. DB aus dem
   Backup wiederherstellen (Restore-Skript), Container neu starten. Doctrine
   `migrations:migrate down` ist keine verlässliche Rollback-Garantie.

## Backups

- **Bestandteile:** verschlüsselter PostgreSQL-Dump (`db-*.sql.enc`) und
  verschlüsseltes Anhangsarchiv (`attachments-*.tar.gz.enc`) plus
  SHA-256-Prüfsummen (`checksums-*.sha256`, Dateinamen relativ zum
  Backup-Ordner), Ablage in `var/backups/`.
- **Verschlüsselung:** AES-256-CBC/PBKDF2 per `openssl`, Schlüssel in einer
  separaten Datei **außerhalb** des Projekt- und Backup-Verzeichnisses
  (`BACKUP_ENCRYPTION_KEY_FILE`). Der Backup-Schlüssel ist **nicht** der
  `APP_ENCRYPTION_KEY`! Beide getrennt und sicher aufbewahren (Passwortmanager
  bzw. verschlüsselter Offline-Datenträger); ohne `APP_ENCRYPTION_KEY` sind
  gespeicherte Postfach-Zugangsdaten nach einem Restore unlesbar. AES-CBC
  authentifiziert den Ciphertext nicht kryptografisch; die SHA-256-Prüfsummen
  erkennen versehentliche Korruption, liegen aber im selben Backup-Ordner und
  schützen nicht gegen gezielte Manipulation (wer `.enc` ersetzen kann, kann
  auch die Prüfsumme ersetzen). Für Tamper-Schutz die Prüfsummen separat
  aufbewahren/signieren oder ein authentifiziertes Verfahren einsetzen.
- **Erstellen (im jeweiligen Laufzeitverzeichnis):**
  ```bash
  BACKUP_ENCRYPTION_KEY_FILE=/secure/path/mailhub-backup.key \
    scripts/backup.sh
  ```
  Für Prod vorher `export COMPOSE_FILE=docker-compose.prod.yml:docker-compose.override.yml`
  setzen. Aufbewahrung standardmäßig 14 Tage (`BACKUP_RETENTION_DAYS`).
- **Automatisierung:** täglicher Cron/systemd-Timer auf dem Server, z. B.
  ```cron
  15 3 * * * cd <prod-dir> && COMPOSE_FILE=docker-compose.prod.yml:docker-compose.override.yml BACKUP_ENCRYPTION_KEY_FILE=/secure/path/mailhub-backup.key scripts/backup.sh >> var/log/backup.log 2>&1
  ```
- **Zusätzlich auf den Haupt-PC** (getrennt vom Server, verschlüsselt):
  ```powershell
  powershell -NoProfile -ExecutionPolicy Bypass -File scripts\pull-backups.ps1 `
    -Server <user>@<tailscale-host-or-ip> -RemoteProjectDir <prod-dir> `
    -LocalBackupDir D:\Backups\MailHub -SshKey C:\Users\<user>\.ssh\<key>
  ```
  Als Windows-Aufgabenplanung täglich/wöchentlich nach dem Server-Backup
  einplanen. Das Skript nutzt `ssh -o BatchMode=yes -o ConnectTimeout=15`,
  prüft `$LASTEXITCODE`, bricht bei Fehlern oder fehlenden Dateien mit
  Exit-Code ≠ 0 ab und verifiziert die SHA-256-Prüfsummen der zuletzt
  kopierten Prüfsummendatei. Auf dem PC nur `.enc`-Dateien und Prüfsummen
  ablegen – niemals den Backup-Schlüssel im selben Ordner.
- **Restore (destruktiv, `RESTORE_CONFIRM=1`):**
  ```bash
  RESTORE_CONFIRM=1 BACKUP_ENCRYPTION_KEY_FILE=/secure/path/mailhub-backup.key \
    COMPOSE_FILE=docker-compose.prod.yml:docker-compose.override.yml scripts/restore.sh \
    var/backups/db-<stamp>.sql.enc var/backups/attachments-<stamp>.tar.gz.enc
  ```
  Ablauf: exakte Datei-Prüfsummen (DB und ggf. `attachments-<stamp>.tar.gz.enc`)
  verifizieren → Anhangsarchiv entschlüsseln und per `tar -tzf` validieren
  (vor jeglicher DB-Änderung) → bei vollständigem Restore
  Nginx/Worker/Scheduler stoppen → DB in einer Transaktion (`--single-transaction`,
  `ON_ERROR_STOP=1`) wiederherstellen → Anhänge in ein temporäres Verzeichnis
  entpacken und erst nach Erfolg austauschen → Dienste per Trap wieder starten.
  Schlägt die DB-Wiederherstellung fehl, rollt die Transaktion zurück; schlägt
  erst der Anhangs-Tausch nach erfolgreicher DB-Wiederherstellung fehl, kann
  die DB bereits neu und die Anhänge noch alt sein – dann Log prüfen und den
  Restore ggf. wiederholen. Dienste notfalls mit `docker compose up -d` starten.
- **Restore-Test in eine temporäre DB (nicht destruktiv für Prod):**
  ```bash
  docker compose exec -T db psql -U mailhub -d postgres -c 'CREATE DATABASE mailhub_restore_test OWNER mailhub;'
  RESTORE_CONFIRM=1 RESTORE_DATABASE=mailhub_restore_test \
    BACKUP_ENCRYPTION_KEY_FILE=/secure/path/mailhub-backup.key \
    COMPOSE_FILE=docker-compose.prod.yml:docker-compose.override.yml \
    scripts/restore.sh var/backups/db-<stamp>.sql.enc
  docker compose exec -T db psql -U mailhub -d mailhub_restore_test -Atc 'SELECT count(*) FROM app_user;'
  docker compose exec -T db psql -U mailhub -d postgres -c 'DROP DATABASE mailhub_restore_test;'
  ```
  Mit `RESTORE_DATABASE` wird kein Anhangs-Restore akzeptiert, keine
  laufenden Dienste gestoppt und der Name muss sich von der Live-DB
  unterscheiden. Der Ablauf (Backup erstellen, Prüfsummen verifizieren, DB in
  eine temporäre Test-DB zurückspielen, Test-DB löschen) wurde am 2027-01-01
  auf dem Server erfolgreich geprüft.

## Sicherheits-Checkliste

- [ ] Nur Tailnet/`127.0.0.1`-Bindings für Nginx; keine LAN-/öffentliche
  Freigabe, kein Port-Forwarding, kein Tailscale Funnel; `COMPOSE_FILE`
  enthält `docker-compose.override.yml` mit `ports: !override`.
- [ ] Prod-`.env.local`: eigene Secrets, `APP_ENV=prod`, `APP_DEBUG=0`,
  `DEV_QUICK_LOGIN_ENABLED=0`, `TRUSTED_HOSTS` auf den Tailscale-Namen
  (und `127.0.0.1` für lokale Checks) begrenzt; keine Secrets im Repo/Logs.
- [ ] `APP_ENCRYPTION_KEY` und Backup-Schlüssel getrennt gesichert; Backup auf
  Haupt-PC kopiert und Restore getestet.
- [ ] HTTPS/TLS aktivieren (Domain oder Tailscale-HTTPS), sobald OAuth-Provider
  oder öffentlicher Zugriff ins Spiel kommen; dann `APP_HTTPS_REDIRECT=1`,
  `APP_COOKIE_SECURE=1` und `TRUSTED_PROXIES` setzen.
- [ ] Firewall/SSH-Härtung (nur Key-Login), `composer audit` und CI grün,
  Healthcheck/Worker/Scheduler laufen.
- [ ] Löschkonzept: Konto-Entfernung löscht lokale Daten/Anhänge/verschlüsselte
  Zugangsdaten; Backup-Aufbewahrung dokumentiert.
- [ ] Handy-Test: Zugriff über Tailnet, Login + 2FA/Dev-Button, Sync,
  Nachricht öffnen, Anhang herunterladen.
