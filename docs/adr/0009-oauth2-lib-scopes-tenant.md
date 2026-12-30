# ADR 0009 – OAuth2-Client-Bibliothek, Scopes und Tenant-Konfiguration

## Kontext

MailHub soll Gmail- und Outlook-/Microsoft-365-Konten per OAuth2 anbinden
(Meilenstein 6). Dafür braucht es einen Authorization-Code-Flow mit PKCE,
session-gebundenem einmaligem `state`, verschlüsselte Token-Speicherung und
einen robusten Refresh-Mechanismus über Prozessgrenzen. Gleichzeitig gilt:
möglichst wenige Abhängigkeiten, keine eigene Krypto, keine Secrets in Logs,
Scopes so knapp wie möglich.

Recherchestand: 2026-12-30 (Quellen unten).

| Kandidat | Stand | Bewertung |
|---|---|---|
| `league/oauth2-client` 2.10.1 | 2026-12-29 | **gewählt**: gepflegt, Authorization-Code- und Refresh-Token-Grant, PKCE `S256` eingebaut (`pkceMethod`), `GenericProvider` für eigene Endpoints, MIT; zieht `guzzlehttp/guzzle`/`psr7` als PSR-7/HTTP-Abhängigkeit |
| `league/oauth2-google` / `stevenmaguire/oauth2-microsoft` | Provider-Add-ons | nicht nötig: Google-/Microsoft-Endpoints sind überschaubar und über `GenericProvider` konfigurierbar; weniger Abhängigkeiten und ein einheitlicher Pfad für beide Anbieter |
| `knpu/oauth2-client-bundle` | Bundle-Wrapper um League | zusätzliche Bundle-Ebene ohne Mehrwert im aktuellen Umfang |
| Eigene Implementierung | – | verworfen: Fehler- und Sicherheitsrisiko bei Token-/PKCE-/Grant-Handling, widerspricht „keine eigene Krypto“/etablierte Bibliothek nutzen |

## Entscheidung

- **Bibliothek und HTTP-Transport:**
  - `league/oauth2-client` `^2.10` übernimmt Protokollfluss (Authorization URL,
    PKCE `S256`, Code-Tausch, Refresh-Token-Grant, Token-/Fehler-Parsing).
  - `symfony/http-client` (`^7.4`) führt die tatsächlichen HTTP-Aufrufe aus.
    Ein schmaler Adapter (`OAuthHttpClientAdapter`) setzt den von League
    erwarteten Guzzle-Client-Vertrag auf Symfony `HttpClientInterface` um.
    Vorteile: zentrale Timeout-/Redirect-Konfiguration, TLS-Prüfung bleibt bei
    den sicheren Symfony-Defaults (`verify_peer`/`verify_peer_name` an), Tests
    nutzen einen gemockten `HttpClientInterface`-Fake.
  - Token-Endpunkte laufen mit 15 s Timeout und ohne Redirects
    (`max_redirects: 0`); OAuth-Antworten werden nicht geloggt.
- **Provider und Scopes:**
  - **Google:** Authorization `https://accounts.google.com/o/oauth2/v2/auth`,
    Token `https://oauth2.googleapis.com/token`; Scope ausschließlich
    `https://mail.google.com/` (laut Google der Scope für IMAP/SMTP und POP).
    Zusätzlich `access_type=offline` und `prompt=consent`, damit beim Verbinden
    ein Refresh-Token ausgestellt wird (Google liefert es sonst nur bei der
    ersten Zustimmung). Keine OpenID-/E-Mail-Scopes, weil die Kontoadresse in
    MailHub gespeichert wird.
  - **Microsoft/Azure:** Authorization/Token unter
    `https://login.microsoftonline.com/{tenant}/oauth2/v2.0/...`; Scopes
    `offline_access`, `https://outlook.office.com/IMAP.AccessAsUser.All`,
    `https://outlook.office.com/SMTP.Send` (volle Outlook-Ressourcen-URLs laut
    Microsoft-Doku, keine Graph-Scopes als Ersatz für Mail-Protokolle). Tenant
    kommt aus `OAUTH_MICROSOFT_TENANT`, Standard `common`, erlaubt `common`,
    `organizations`, `consumers`, Tenant-ID/-Domain; Wert wird validiert
    (keine Pfade/Steuerzeichen).
- **Konfiguration:** Client-ID/Secret/Redirect-URI je Provider nur per Env
  (`OAUTH_GOOGLE_*`, `OAUTH_MICROSOFT_*`), Platzhalter in `.env`; Redirect-URIs
  müssen exakt den beim Anbieter registrierten Werten entsprechen (HTTPS, lokal
  `http://localhost`/`http://127.0.0.1` erlaubt). Fehlende Konfiguration
  blockiert nur OAuth2-Aktionen, nicht den Start oder Passwort-Konten.
  Rate-Limit `limiter.oauth_callback` (20/Minute) ist für die Callback-Route
  in Block 18 vorbereitet.
- **Flow:** Autorisierungscode + PKCE `S256` für beide Provider; `state` ist
  zufällig (256 Bit), einmalig und an die Server-Session gebunden
  (`SessionOAuthStateStorage`, TTL 10 Minuten); beim Callback wird der Eintrag
  vor der Prüfung entfernt. Fehler werden nur generisch gemappt
  (`OAUTH_ACCESS_DENIED`, `OAUTH_STATE_INVALID`, `OAUTH_STATE_EXPIRED`,
  `OAUTH_CODE_INVALID`, `OAUTH_CODE_EXCHANGE_FAILED`), ohne Code/Tokens oder
  Provider-Beschreibungen in Meldungen/Logs.
- **Tokens und Refresh:**
  - Access-/Refresh-Token werden mit `EncryptionService` (libsodium) ver-
    schlüsselt in den bestehenden `account`-Spalten gespeichert; Ablaufdatum
    in `token_expires_at`.
  - Refresh pro Konto cross-process serialisiert über PostgreSQL-Advisory-Lock
    (`OAuthTokenRefreshLock`, `DoctrineDbalPostgreSqlStore`, geteilt zwischen
    Web, Worker und Scheduler; begrenzte Wartezeit, Lock bleibt bis `release()`
    oder Verbindungsende bestehen). Nach Erwerb des Locks wird das Konto per
    `EntityManager::refresh()` neu geladen und Ablaufdatum/Retry-Zeitfenster
    erneut geprüft (Double-Check); `storeInitialTokens()` nutzt denselben Lock,
    damit Reconnect und laufender Refresh sich nicht überschreiben.
  - Transiente Fehler (Netzwerk, 5xx, unerwartete Antworten) werden mit
    exponentiellem Backoff persistiert
    (`token_refresh_failure_count`, `token_refresh_retry_at`, Basis 30 s,
    Maximum 900 s); während des Backoffs erfolgt kein HTTP-Aufruf.
  - `invalid_grant` führt zum Konto-Status `disconnected`, Löschen der
    Token-Spalten und Fehlercode `OAUTH_RECONNECT_REQUIRED` statt Endlos-Retry.
  - Logs enthalten nur Konto-ID, technischen Fehlercode und ggf.
    Retry-Sekunden; Queue-Payloads (`SyncAccountMessage`) enthalten weiterhin
    nur die Konto-ID.

## Konsequenzen

- **Positiv:** Erprobter OAuth2-Flow inkl. PKCE, austauschbarer HTTP-Transport
  mit gemockten Tests, einheitliche Provider-Konfiguration, klare Scopes,
  keine eigenen Token-Refresh-Races durch DB-Lock und Backoff.
- **Negativ:** `guzzlehttp/guzzle`/`guzzlehttp/psr7` kommen als transitive
  Abhängigkeiten von `league/oauth2-client` hinzu; `composer audit` und
  Version-Pflege bleiben Pflicht. Refresh-Tokens von Microsoft können rotieren
  (werden übernommen); Google liefert bei erneutem Verbinden ggf. kein neues
  Refresh-Token (vorhandenes bleibt erhalten). Google-Apps im Testing-Modus
  haben das bekannte 7-Tage-Refresh-Token-Risiko (Hinweis folgt in Block 19).
- **Block 18:** Controller/Callback-Route mit CSRF-/State-/Rate-Limit-Schutz,
  Kontenformular mit Auth-Typ-Umschaltung, XOAUTH2 in ImapEngine/`SmtpTransportFactory`
  sowie Reconnect/Trennen bauen auf `OAuthFlowService`/`OAuthTokenService` auf.

## Quellen (abgerufen 2026-12-30)

- League OAuth2 Client – Usage/PKCE und GenericProvider:
  <https://oauth2-client.thephpleague.com/usage/>,
  <https://github.com/thephpleague/oauth2-client/releases/tag/2.7.0>
- Google Workspace – Gmail IMAP/POP/SMTP mit OAuth2 (Scope
  `https://mail.google.com/`):
  <https://developers.google.com/workspace/gmail/imap/xoauth2-protocol>
- Google Identity – OAuth 2.0 für Web-Server-Apps (`access_type=offline`,
  `prompt=consent`, Redirect-URI exakt registriert, `invalid_grant`):
  <https://developers.google.com/identity/protocols/oauth2/web-server>
- Microsoft identity platform – Authorization Code Flow mit PKCE:
  <https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow>
- Microsoft – IMAP/POP/SMTP per OAuth authentifizieren (Scopes, Tenant,
  `offline_access`):
  <https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth>
- RFC 7636 – Proof Key for Code Exchange (PKCE):
  <https://datatracker.ietf.org/doc/html/rfc7636>
- Symfony HttpClient und Lock (PostgreSQL-Store):
  <https://symfony.com/doc/current/http_client.html>,
  <https://symfony.com/doc/current/components/lock.html>
