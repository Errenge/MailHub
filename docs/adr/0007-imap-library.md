# ADR 0007 – IMAP-Bibliothek: DirectoryTree ImapEngine

## Kontext

MailHub muss IMAP-Postfächer (GMX, eigene Domain, später Gmail/Outlook) lesen und
Aktionen ausführen können, ohne dass Passwörter/Tokens geloggt oder unsicher
übertragen werden. PHP 8.4 hat die bisher übliche Erweiterung `ext-imap` aus dem
PHP-Kern entfernt und nach PECL ausgelagert; die zugrunde liegende C-Bibliothek
`c-client` wird seit Jahren nicht mehr gepflegt. Eine Bibliothek, die auf
`ext-imap` aufsetzt, ist damit keine zukunftssichere Grundlage.

Recherchestand: 2026-12-21 (Quellen unten).

| Kandidat | Stand | PHP / Abhängigkeiten | Bewertung |
|---|---|---|---|
| `ddeboer/imap` 1.24.0 | 2026-11-03 | verlangt PHP `~8.5`/`~8.6` **und** `ext-imap`; 1.23.0 (PHP 8.4) ebenfalls `ext-imap` | ungeeignet: `ext-imap` deprecated/unbundled, laut Projekt-Issue #597 ungepflegt, kein XOAUTH2; aktuelle Version unterstützt PHP 8.4 nicht |
| `webklex/php-imap` 6.2.0 | 2025-04-25 | PHP `^8.0.2`, pure PHP (MIT), OAuth2/IDLE; zieht u. a. Carbon, HttpFoundation, Illuminate-Pagination | funktionsfähig, aber ältere Release-Basis und größerer Laravel-Anteil im Abhängigkeitsbaum |
| `directorytree/imapengine` 1.29.3 | 2026-12-18 | PHP `^8.1`, pure PHP (MIT); Abhängigkeiten u. a. `symfony/mime`, `zbateson/mail-mime-parser`, `egulias/email-validator`, `illuminate/collections`, `nesbot/carbon` | **gewählt**: aktiv gepflegt (letztes Release 3 Tage alt), kein `ext-imap`, OAuth (`authentication: oauth` → XOAUTH2), Ordner-Flags/SPECIAL-USE, IDLE/Polling, Move/Copy/Delete, Attachments, Test-Fakes |

Sicherheitshistorie von ImapEngine: Zwei Command-Injection-Advisories
(`GHSA-rfq9-4wcm-64gh`, `GHSA-hx93-g529-299f`) betrafen ältere Versionen
(`<1.22.3` bzw. `<=1.25.11`) und sind in 1.29.3 behoben; `composer audit` ist mit
der gewählten Version sauber. Die Historie unterstreicht, dass die Bibliothek
aktuell gehalten und nicht mit ungeprüften Rohwerten (Suche/Flags) gespeist werden
muss.

## Entscheidung

- Wir nutzen **`directorytree/imapengine`** in Version `^1.29` (installiert:
  1.29.3) für den IMAP-Zugriff.
- Die Bibliothek wird hinter eigenen Schnittstellen gekapselt:
  - `App\Service\Imap\MailboxClientInterface` (`listFolders(Account)`; wird in
    Block 6 um Sync-/Aktionsmethoden erweitert),
  - `App\Service\Imap\MailboxFactoryInterface` +
    `ImapEngineMailboxFactory` (erzeugt die konfigurierte `Mailbox`),
  - `App\Service\Imap\ImapEngineMailboxClient` (entschlüsselt das Passwort,
    verbindet, mappt Fehler und Ordner),
  - `RemoteFolder` als eigenes DTO (Pfad, Name, Delimiter, Flags inkl.
    SPECIAL-USE).
- **Sicherheitsleitplanken in der Factory:**
  - `validate_cert => true` ist fest verdrahtet und nie abschaltbar (TLS mit
    Zertifikatsprüfung, kein Klartext-Fallback),
  - `debug => false` (keine Bibliotheks-Logger mit Protokoll/Secrets),
  - Timeout 15 Sekunden für den Verbindungsaufbau (Konstruktorparameter, muss >= 1
    sein). **Bekannte Bibliotheksgrenze:** ImapEngine reicht `timeout` nur an
    `stream_socket_client()` weiter; Leseoperationen (Greeting, LOGIN, LIST) nutzen
    PHPs `default_socket_timeout` (Standard 60 s). Ein Server, der die TCP-Verbindung
    annimmt und dann hängt, kann daher bis zu 60 s blockieren – im Betrieb/CI im
    Blick behalten (z. B. `default_socket_timeout` in der PHP-Konfiguration).
  - Passwort wird erst unmittelbar vor Verbindungsaufbau entschlüsselt und nur
    an die Factory übergeben (`#[\SensitiveParameter]`), nie geloggt/ausgegeben.
  - Fehler-Mapping beim Verbindungsaufbau: `LOGIN`/`AUTHENTICATE`-Fehler →
    `IMAP_AUTHENTICATION_FAILED`; `STARTTLS`-Ablehnung → `IMAP_TLS_FAILED`;
    sonstige Verbindungs-/Protokollfehler → `IMAP_CONNECTION_FAILED`. Ordnerfehler
    → `IMAP_FOLDER_LIST_FAILED`.
  - Die angehängte `previous`-Exception kann rohe Server-Antworten enthalten
    (z. B. Loginnamen oder Servertexte). Sie wird **niemals geloggt, serialisiert
    oder ausgegeben**; sicher für Logs/CLI sind nur `getMessage()` und
    `getErrorCode()`.
- **Fehler-Mapping:** Die Bibliothek wirft eigene Exceptions; der Adapter mappt sie
  auf `ImapConnectionException`, `ImapAuthenticationException` und
  `ImapOperationException` (gemeinsame Basis `ImapException`) mit **technischem
  Fehlercode** und generischer Meldung. Server-Antworten/Secrets werden nicht an
  UI/CLI weitergegeben (die Original-Exception bleibt nur als `previous` für
  Debugging angehängt).
- Verbindungstest: `app:account:test {id}` entschlüsselt die Zugangsdaten, listet
  Ordner, setzt den Konto-Status auf `connected`/`error` und speichert bei Fehler
  nur den technischen Fehlercode in `lastSyncError`.

## Konsequenzen

- **Positiv:** Kein `ext-imap` nötig, PHP-8.4-kompatibel, OAuth/XOAUTH2 schon in
  der Bibliothek vorgesehen (Nutzung folgt in Meilenstein 6), Test-Fakes für
  Unit-Tests vorhanden; PHPUnit/Composer-Audit decken die Abhängigkeiten ab.
- **Negativ:** 23 zusätzliche Composer-Pakete (u. a. Carbon, Illuminate-Collections,
  `zbateson/mail-mime-parser`); die Bibliothek hatte in der Vergangenheit
  Sicherheitslücken in älteren Versionen → Version aktuell halten, `composer audit`
  in CI, keine ungeprüften Rohwerte in Such-/Flag-Aufrufe geben.
- **Später:** In Block 6 erweitern wir `MailboxClientInterface` um Nachrichten-/
  Sync-Methoden und nutzen dafür dieselbe Fassade; in Block 17/18 wird die
  Factory um `authentication => 'oauth'` (XOAUTH2 mit Access-Token) ergänzt.

## Quellen (abgerufen 2026-12-21)

- PHP 8.4 Release Notes (Unbundling ext/imap u. a.):
  <https://www.php.net/releases/8.4/en.php>
- PHP Manual – IMAP Installation (ab PHP 8.4 nur noch PECL):
  <https://www.php.net/manual/en/imap.installation.php>
- ddeboer/imap Issue #597 „php-imap is deprecated“:
  <https://github.com/ddeboer/imap/issues/597>
- Packagist-Metadaten `ddeboer/imap`, `webklex/php-imap`,
  `directorytree/imapengine`:
  <https://repo.packagist.org/p2/ddeboer/imap.json>,
  <https://repo.packagist.org/p2/webklex/php-imap.json>,
  <https://repo.packagist.org/p2/directorytree/imapengine.json>
- ImapEngine-Dokumentation (Konfiguration/OAuth, Ordner, Nachrichten, Monitoring):
  <https://imapengine.com/docs/usage/configuration>,
  <https://imapengine.com/docs/usage/folders>,
  <https://imapengine.com/docs/usage/messages>,
  <https://imapengine.com/docs/usage/monitoring>
- Security-Advisories ImapEngine/PHP-IMAP:
  <https://github.com/DirectoryTree/ImapEngine/security/advisories/GHSA-hx93-g529-299f>,
  <https://github.com/advisories/GHSA-rfq9-4wcm-64gh>,
  <https://github.com/Webklex/php-imap/security/advisories/GHSA-47p7-xfcc-4pv9>
