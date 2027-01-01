# ADR 0011 – 2FA-Paket, QR-Erzeugung und Security-Hardening (Block 20)

## Kontext

MailHub bekommt echte Postfach-Zugangsdaten und OAuth2-Tokens. Vor dem
Verbinden echter Konten muss der MailHub-Login selbst stark abgesichert sein
(2FA-Pflicht), und die Web-Antworten brauchen eine vollständige
Sicherheitskonfiguration für den späteren HTTPS-Betrieb. Gleichzeitig darf der
Dev-Schnellzugang aus Block 7 kein verstecktes Einfallstor bleiben, und der
QR-Code für die TOTP-Einrichtung darf das Secret nicht an einen externen Dienst
senden.

Recherchestand: 2027-01-01 (Quellen unten).

## Entscheidung

### 2FA (TOTP + Backup-Codes)

- **Pakete:** `scheb/2fa-bundle` `^8.11` (Firewall-Integration, Form-Controller,
  Login-Throttling-Anbindung, Code-Reuse-Schutz), `scheb/2fa-totp` `^8.11`
  (TOTP über `spomky-labs/otphp`), `scheb/2fa-backup-code` `^8.11` und
  `bacon/bacon-qr-code` `^3.1.1` (lokale SVG-QR-Codes). Kein externer
  QR-Dienst; das Secret verlässt den Server nicht.
- **Speicherung:** Das TOTP-Secret wird mit dem vorhandenen
  `EncryptionService` (libsodium, `APP_ENCRYPTION_KEY`) verschlüsselt in
  `app_user.encrypted_totp_secret` gespeichert und beim Laden transient
  entschlüsselt (`UserTotpSecretLoader` als Doctrine-`postLoad`-Listener).
  Backup-Codes (10 Einmal-Codes, Format `XXXXX-XXXXX`, Alphabet ohne
  verwechselbare Zeichen) werden nur als bcrypt-Hashes (`password_hash`)
  gespeichert, beim Einlösen invalidiert und danach nie wieder angezeigt.
  `__debugInfo` gibt weder Secret noch Hash preis; `User::__serialize()`
  schließt das transiente Klartext-Secret und die Backup-Hashes aus der
  Serialisierung des Security-Tokens in der Session aus (der Nutzer wird pro
  Request aus der DB nachgeladen). Die einmalig angezeigten Backup-Codes
  liegen in der Session nur verschlüsselt (`EncryptionService`), nicht im
  Klartext. Die PHP-Session-Dateien in Prod sind entsprechend frei von
  TOTP-Klartext und Backup-Codes.
- **Pflicht-Gate:** Nach Passwort-Login ohne eingerichtete 2FA leitet der
  `TwoFactorSetupSuccessHandler` direkt in `/2fa/setup` (QR-Code + manuelles
  Secret + Bestätigung). Der `TwoFactorSetupGate` prüft zustandsbasiert den
  persistierten Nutzer (`isTwoFactorEnabled()`), nicht ein Session-Flag:
  Jede authentifizierte Sitzung ohne eingerichtete 2FA wird auf allen
  Mail-Routen zum Setup umgeleitet – auch alte Sitzungen oder Sitzungen nach
  einem CLI-Reset. Erlaubt sind nur Setup, Backup-Code-Anzeige, Logout,
  `/health`, Assets und Dev-Werkzeuge. `User` implementiert `EquatableInterface`
  (u. a. `password`, `roles`, `active`, `twoFactorEnabledAt`), sodass der
  `ContextListener` Sitzungen nach einem CLI-Reset (oder Passwort-/Rollen-
  änderung) deauthentifiziert. Erst die Bestätigung eines gültigen TOTP-Codes
  aktiviert 2FA (`two_factor_enabled_at`) und zeigt einmalig die Backup-Codes.
  `/2fa` und `/2fa_check` sind über `scheb/2fa` abgesichert (CSRF,
  5-Minuten-Zeitlimit, POST-only).
- **Schutzmechanismen:** Setup-Bestätigung mit eigenem Rate-Limit
  (`limiter.two_factor_setup`, 5/Minute), 2FA-Prüfung über das
  Symfony-Login-Throttling (5 Fehlversuche/Minute auf Basis der
  Zwei-Faktor-Identität), TOTP-Leeway 5 s und 60 s Code-Reuse-Cache
  (`cache.two_factor_code_reuse`, geteilt zwischen FPM-Workern), damit ein
  abgefangener Code nicht erneut verwendet werden kann. Der bei der
  Setup-Bestätigung verwendete Code wird ebenfalls im Reuse-Cache vermerkt
  und kann nicht unmittelbar für einen Login wiederverwendet werden.
  Backup-Codes sind ebenfalls einmalig.
- **Recovery:** `app:user:2fa:reset <email>` (nur Shell-Zugang) löscht Secret,
  Zeitstempel und Backup-Codes; der nächste Login führt wieder in den
  Pflicht-Setup. Die CLI gibt keine Secrets aus.
- **Login-UI/Logout:** Die 2FA-Seite zeigt übersetzte Fehlermeldungen
  (`code_invalid`, `code_reused`, Throttling) und bietet einen Logout per POST
  + CSRF an. `/logout` ist in `access_control` für `ROLE_USER` und
  `IS_AUTHENTICATED_2FA_IN_PROGRESS` freigegeben, damit der Logout-Listener
  auch während eines laufenden 2FA-Prozesses erreichbar ist (CSRF-geschützt);
  anonyme Aufrufe werden zum Login umgeleitet.
- **Dev-Schnellzugang:** `DEV_QUICK_LOGIN_ENABLED` steuert Button/Route
  (Standard `0`; in `.env.test` `1`). Er ist auf `dev`/`test` begrenzt und
  verlangt CSRF. Für eine netzseitig beschränkte Dev-Instanz (nur
  Tailnet/SSH-Tunnel, kein LAN/Internet) kann das Flag gesetzt werden: Die
  Schnellzugangs-Sitzung erhält eine Token-Markierung, die das 2FA-Setup-Gate
  nur für diese Sitzung überspringt; normaler Passwort-Login bleibt
  2FA-pflichtig, und in `prod` sind Button/Route 404. Der Bypass wird nur
  akzeptiert, solange `APP_ENV` `dev`/`test` und das Flag aktiv ist. Für
  öffentliche/echte Konten bleibt das Flag aus.

### Security-Header, CSP und Prod-Defaults

- **Header-Listener** (`SecurityHeadersListener`) setzt für jede Antwort
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: strict-origin-when-cross-origin`,
  `Permissions-Policy` (Kamera/Mikrofon/Geo/Zahlung aus),
  `Cross-Origin-Opener-Policy`/`Cross-Origin-Resource-Policy: same-origin`
  sowie eine **Nonce-basierte CSP** ohne `unsafe-inline`/`unsafe-eval`:
  `default-src 'self'`, `script-src 'self' 'nonce-…'`, `style-src 'self'`,
  `img-src 'self' data:`, `font-src/connect-src/form-action/base-uri 'self'`,
  `frame-ancestors 'none'`, `object-src 'none'`. Die Nonce wird pro Request
  erzeugt (`CspNonceProvider`), im Inline-Theme-Script und im
  AssetMapper-Importmap-Tag verwendet. `img-src data:` ist für den lokalen
  QR-Code-SVG-Data-URI nötig.
- **HTTPS/HSTS nur in `prod`:** Bei `APP_ENV=prod` werden unverschlüsselte
  HTTP-Anfragen per 308 auf `https://` umgeleitet (erhält Methode/Query);
  HSTS (`max-age=31536000; includeSubDomains`) wird nur über HTTPS gesetzt.
  In `dev`/`test` gibt es weder Redirect noch HSTS, damit lokale HTTP-Tests
  weiter funktionieren.
- **Prod-Konfiguration (`when@prod`):** Session-Cookies standardmäßig `Secure`
  (`APP_COOKIE_SECURE=1`; zusätzlich `HttpOnly`, `SameSite=Lax`),
  Datei-Sessions persistent unter `%kernel.share_dir%/sessions` (überlebt
  Container-/Cache-Neustarts), `trusted_hosts` und `trusted_proxies` aus den
  Env-Variablen `TRUSTED_HOSTS` (Standard: lokale Hosts als Fail-safe, für
  Produktion mit der echten Domain überschreiben) und `TRUSTED_PROXIES`
  (leer = kein Proxy). HTTPS-Redirect und HSTS sind über
  `APP_HTTPS_REDIRECT=1` standardmäßig aktiv. **Dokumentierte Ausnahme:** Für
  eine ausschließlich im Tailnet (WireGuard) betriebene HTTP-Prod-Instanz mit
  kurzer Hostname-URL können `APP_HTTPS_REDIRECT=0` und `APP_COOKIE_SECURE=0`
  gesetzt werden; das ist in `docs/06-betrieb.md` festgehalten und sollte bei
  späterem HTTPS/Reverse Proxy wieder auf `1/1` gestellt werden.
  Fehlerausgabe bleibt durch `APP_ENV=prod`/`APP_DEBUG=0` ohne Stacktraces
  (Symfony-Standard); Logs enthalten nur technische IDs/Codes, keine
  Secrets/Passwörter/Tokens/Codes.
- **Bestehende HTTPS-/Proxy-Grenzen:** TLS-Terminierung, Firewall/Härtung und
  das produktive Compose-/Backup-Setup folgen in Block 21; die
  Env-Vorbereitung ist dafür bereits vorhanden. **Wichtig:** Läuft Prod hinter
  einem TLS-terminierenden Reverse Proxy, muss `TRUSTED_PROXIES` die Proxy-IP
  enthalten, sonst sieht Symfony nur HTTP und der 308-Redirect erzeugt eine
  Schleife; `TRUSTED_HOSTS` muss die echte Domain enthalten, sonst antwortet
  der Trusted-Hosts-Schutz mit 400. Beide Werte sind bewusst fail-safe
  (lokale Hosts) vorbelegt und müssen beim Deployment (Block 21) gesetzt
  werden.

## Alternativen

- `endroid/qr-code` statt `bacon/bacon-qr-code`: nicht nötig; Bacon liefert
  einen schlanken SVG-Backend ohne GD/Imagick-Abhängigkeit und ist bereits
  transitiv im Symfony-Ökosystem verbreitet.
- Eigene TOTP-/Backup-Code-Implementierung: verworfen (Krypto-/Sicherheitsrisiko,
  Standardbibliothek bevorzugt).
- 2FA optional lassen: verworfen (Pflicht vor Go-Live laut Plan/Regeln; ein
  gestohlenes Passwort darf ohne zweiten Faktor keinen Mailzugriff geben).
- CSP ohne Nonce mit Hash oder `unsafe-inline`: verworfen; Nonce ist für das
  kleine Inline-Theme-Script und die Importmap robust und bleibt streng.

## Konsequenzen

- Bestehende Konten ohne 2FA werden beim nächsten Login zur Einrichtung
  gezwungen; verlorene Geräte werden per `app:user:2fa:reset` und Backup-Codes
  abgefangen.
- Neue Env-Punkte: `DEV_QUICK_LOGIN_ENABLED` (Standard `0`; nur dev/test),
  `TRUSTED_HOSTS`/`TRUSTED_PROXIES` (prod). Bestehende `.env.local`-Dateien
  müssen nicht angepasst werden, solange Dev/Schnellzugang nicht gebraucht
  wird.
- Tests decken Setup-Gate (auch ohne Session-Flag/Alt-Sitzung), Einrichtung,
  falsche/wiederverwendete Codes (inkl. Setup-Bestätigung), Backup-Codes,
  Rate-Limits, Logout, Sitzungs-Invalidierung nach CLI-Reset, Serialisierung
  ohne Klartext-Secret, verschlüsselte Backup-Codes in der Session,
  Prod-Konfiguration, CSP/Header, HTTPS-Redirect und HSTS ab.

## Quellen

- `scheb/2fa` (Version 8.11): <https://github.com/scheb/2fa>
- `spomky-labs/otphp` (transitiv): <https://github.com/Spomky-Labs/otphp>
- `Bacon/BaconQrCode` (Version 3.1): <https://github.com/Bacon/BaconQrCode>
- Symfony Security (Firewall/2FA/Throttling): <https://symfony.com/doc/current/security.html>
- MDN Content Security Policy: <https://developer.mozilla.org/en-US/docs/Web/HTTP/CSP>
- MDN Strict-Transport-Security: <https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Strict-Transport-Security>
