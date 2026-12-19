# ADR 0004 – Verschlüsselung von Zugangsdaten und Tokens

## Kontext

MailHub muss Postfach-Passwörter, App-Passwörter sowie OAuth2-Access- und
Refresh-Tokens speichern. Diese Daten sind hochsensibel und dürfen weder im Klartext
in der DB noch in Logs oder im Repo landen.

## Entscheidung

- **libsodium** (`sodium_crypto_secretbox` mit XSalsa20-Poly1305) als authentifizierte
  Verschlüsselung; keine Eigenbau-Krypto.
- Schlüssel: 32 zufällige Bytes, base64-kodiert in der Env-Variable
  `APP_ENCRYPTION_KEY` (lokal in `.env.local`, live als Server-Env). Nicht im Repo,
  nicht in Fixtures, nicht in Logs. Streng base64-dekodieren und exakt 32 Bytes
  prüfen; **kein Default/Fallback** – fehlt der Schlüssel oder ist er ungültig, bricht
  der Start mit Fehler ab (fail-fast). Ausnahmen nur für Tests/CI: ein klar als
  Testwert markierter Dummy-Schlüssel in `.env.test` bzw. CI-Env, niemals produktiv.
  `.env` enthält nur einen ungültigen Platzhalter (kein versehentlich gültiger Key).
- Pro verschlüsseltem Wert wird eine zufällige **Nonce** der Länge
  `SODIUM_CRYPTO_SECRETBOX_NONCEBYTES` erzeugt und zusammen mit dem Ciphertext
  gespeichert (Format z. B. `nonce || ciphertext`, base64 oder `BYTEA`).
- Ein zentraler Symfony-Service kapselt `encrypt`/`decrypt`; Entschlüsselung nur
  unmittelbar vor Verbindungsaufbau, keine Ausgabe an UI/Logs.
- Schlüsselrotation ist nicht Teil des MVP; ein Austausch würde Re-Encryption aller
  Werte erfordern (dokumentiertes Risiko, Backup des Schlüssels nötig).

## Konsequenzen

- Positive: Standard-Primitive, in PHP-Extension `sodium` verfügbar, Integritätsprüfung
  inklusive.
- Negative: Verlust des Schlüssels macht gespeicherte Konten unbrauchbar → Konten
  müssten neu verbunden werden. Backup-Konzept muss den Schlüssel sicher einschließen
  (getrennt von DB-Dumps).
- Tests: Unit-Tests für Encrypt/Decrypt-Roundtrip, zufällige Nonces, Tamper-Erkennung,
  falschen Schlüssel (Decrypt schlägt fehl) und fehlenden/ungültigen Schlüssel
  (fail-fast).
