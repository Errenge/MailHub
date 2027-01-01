# ADR 0010 – Provider-Presets und Eigenheiten (GMX, Gmail, Outlook, eigene Domain)

## Kontext

Damit der Betreiber eigene Postfächer zuverlässig verbinden und MailHub testen kann,
braucht die Kontoanlage sinnvolle Server-/Port-/TLS-Voreinstellungen und klare
Hinweise zu Anmeldung, App-Passwörtern und Provider-Eigenheiten. Gleichzeitig
sollen keine Zugangsdaten oder Provider-Details in Fehlermeldungen gelangen.
Die Provider unterscheiden sich deutlich bei Authentifizierung, SMTP-Hosts und
IMAP-Ordnern.

Recherchestand: 2026-12-30 (Quellen unten).

## Entscheidung

### Presets (Server, Port, Verschlüsselung)

| Provider | IMAP | SMTP | Anmeldung |
|---|---|---|---|
| GMX | `imap.gmx.net:993`, SSL/TLS (implizit) | `mail.gmx.net:587`, STARTTLS | Passwort bzw. App-Passwort |
| Gmail | `imap.gmail.com:993`, SSL/TLS (implizit) | `smtp.gmail.com:587`, STARTTLS | OAuth2 empfohlen; alternativ Google-App-Passwort (nur mit 2FA) |
| Outlook | `outlook.office365.com:993`, SSL/TLS (implizit) | `smtp.office365.com:587`, STARTTLS (Microsoft 365); `smtp-mail.outlook.com:587`, STARTTLS (Outlook.com/Hotmail/Live/MSN) | ausschließlich OAuth2 (Modern Auth) über die Web-Oberfläche; `app:account:add` lehnt Outlook ab (nur Passwort-Konten) |
| Eigene Domain | frei (Standardvorschlag `993`/implizit) | frei (Standardvorschlag `587`/STARTTLS) | Passwort/App-Passwort je Anbieter |

- Die Presets liegen zentral in `MailProvider` (Server/ENV-Tests, CLI) und
  werden im Kontoformular per Stimulus (`provider-preset`) auf Host, Port und
  TLS-Modus angewendet; die Anmeldeart bleibt separat wählbar.
- Bei Outlook wird der SMTP-Host anhand der E-Mail-Domain gewählt: Für die in
  `MailProvider::MICROSOFT_CONSUMER_DOMAINS` gepflegte Liste der
  Microsoft-Consumer-Domains (u. a. `outlook.com`/`outlook.de`/`outlook.fr`/
  `outlook.es`/`outlook.it`, `hotmail.com`/`hotmail.de`/`hotmail.it`/
  `hotmail.es`, `live.com`/`live.de`/`live.fr`/`live.es`/`live.it`/`live.ca`,
  `msn.com`) wird `smtp-mail.outlook.com` gesetzt, sonst `smtp.office365.com`;
  das Kontoformular erhält diese Liste als JSON aus PHP (keine doppelte
  Pflege in JS). Ein manuell eingetragener abweichender Host wird beim Ändern
  der E-Mail nicht überschrieben.
- Das Formular zeigt pro Anbieter einen übersetzten Hinweistext
  (`account.form.provider_hint.*`) und blendet das Passwortfeld bei OAuth2 aus.
- **GMX:** Der POP3/IMAP-Zugriff muss in den GMX-E-Mail-Einstellungen aktiviert
  sein und kann sich nach längerer Nichtnutzung wieder abschalten. Mit
  Zwei-Faktor-Anmeldung ist ein App-Passwort nötig (GMX: Account verwalten →
  Login & Sicherheit → App-Passwörter); laut GMX wird das App-Passwort auch für
  Zugriffe von außerhalb Europas, der USA und Kanadas benötigt.
- **Gmail:** OAuth2 mit Scope `https://mail.google.com/` (ADR 0009) ist
  empfohlen; der Scope muss im Google-Cloud-Projekt unter Data Access
  hinterlegt sein. App-Passwörter erfordern aktivierte Zwei-Faktor-Anmeldung;
  bei Workspace-Konten kann der Admin sie sperren, bei reiner
  Security-Key-2FA/Advanced Protection ist die Option ggf. nicht sichtbar (die
  frühere Einstellung „Weniger sichere Apps“ ist dafür nicht relevant).
  Google-Cloud-Projekte mit OAuth-Zustand
  „Extern“ + „Testing“ stellen Refresh-Tokens nur 7 Tage aus; „Personal“-Modus
  (nur das eigene Google-Konto, keine Verifizierung, kein 7-Tage-Ablauf) oder
  Veröffentlichung („In Produktion“, ggf. Verifizierung für Restricted Scope)
  vermeiden das. Hinweis darauf steht im Formular und in `README.md`.
- **Outlook/Microsoft 365:** Microsoft hat Basic Auth für Outlook.com sowie
  IMAP/POP abgeschaltet; Exchange Online SMTP AUTH Basic wird laut
  Microsoft-Ankündigung (Stand Dezember 2026) für bestehende Tenants Ende
  Januar 2027 standardmäßig deaktiviert. MailHub verlangt für Outlook daher
  ausschließlich OAuth2 mit `offline_access`,
  `https://outlook.office.com/IMAP.AccessAsUser.All` und
  `https://outlook.office.com/SMTP.Send`. Die Mail-Protokoll-Scopes gehören in
  Entra ID zu **Office 365 Exchange Online** (nicht Microsoft Graph);
  `offline_access` ist OpenID Connect und wird von MailHub automatisch
  angefordert. Bei Outlook.com muss IMAP in den Outlook-Einstellungen
  (Einstellungen → Mail → Weiterleitung und IMAP) aktiviert werden; bei
  Microsoft 365 müssen IMAP und authentifiziertes SMTP pro Postfach
  freigeschaltet sein (Microsoft 365 admin center → Users → Active users →
  Mail → Manage email apps bzw. `Set-CASMailbox -Identity user@domain.tld
  -ImapEnabled $true -SmtpClientAuthenticationDisabled $false`; die
  Postfach-Einstellung hat Vorrang vor einem tenantweiten
  `Set-TransportConfig -SmtpClientAuthenticationDisabled $false`). Outlook.com
  kann bei mehreren IMAP-Clients Verbindungsfehler melden. Als Tenant ist
  standardmäßig `common` konfiguriert (`OAUTH_MICROSOFT_TENANT`);
  Outlook-Passwortkonten werden in Formular und Service abgelehnt (UI
  schaltet bei Outlook automatisch auf OAuth2 und bei Wechsel zu
  GMX/eigener Domain zurück auf Passwort).
- **Fehlermeldungen:** Verbindungstest/Sync/Login liefern nur technische Codes,
  die `AccountErrorMessageResolver` in verständliche deutsche Texte übersetzt
  (inkl. Hinweis auf App-Passwort/IMAP-Aktivierung bei
  `IMAP_AUTHENTICATION_FAILED` und eigener OAuth-Codes). Rohe Server- oder
  Provider-Antworten werden weder geloggt noch angezeigt.

### Provider-Eigenheiten und offene Punkte

- **Gmail-Labels/„All Mail“:** Gmail bildet Labels als IMAP-Ordner ab; jede
  Nachricht kann mit unterschiedlichen UIDs in mehreren Ordnern erscheinen.
  Gmail kennzeichnet Sonderordner per RFC-6154-Special-Use (`\All`, `\Trash`,
  `\Sent`, `\Drafts`, `\Junk`, `\Flagged`, `\Important`); die Namen sind
  lokalisiert (`[Gmail]/…` bzw. `[GoogleMail]/…`). Unsere Ordnererkennung nutzt
  Special-Use + Namens-Fallback; `\All`, `\Flagged` (Starred) und `\Important`
  sind derzeit nicht als Sonderrollen gemappt und werden als normale Ordner
  synchronisiert (angezeigt mit ihrem Ordnernamen bzw. Rolle „Ordner“).
  **Offener Punkt:** Gmail-spezifische Deduplizierung über
  `X-GM-MSGID`/Label-Mitgliedschaften (statt jede Label-Ordner-Kopie einzeln zu
  speichern), Archivieren per Label-Entfernung und „All Mail“-Semantik sind
  nicht umgesetzt; derzeit können Nachrichten in mehreren Gmail-Ordnern als
  separate lokale Einträge erscheinen. Löschen verschiebt in den `\Trash`-Ordner
  (Gmail-Papierkorb, automatische Löschung nach ca. 30 Tagen); endgültiges
  Löschen nur im Papierkorb per UIDPLUS/gezieltem `UID EXPUNGE`.
- **Microsoft:** OAuth2-Token-Refresh kann Refresh-Tokens rotieren (wird
  übernommen); Graph-API, IDLE/Push und Focused/Other-Inbox werden nicht
  genutzt. Outlook.com vs. Microsoft 365 können unterschiedliche SMTP-Hosts
  erfordern (siehe Tabelle).
- **GMX/IMAP:** IMAP-Zugriff kann inaktiv werden; ein erneuter Login/Test zeigt
  `IMAP_AUTHENTICATION_FAILED` mit Hinweis auf Zugangsdaten/App-Passwort. GMX
  nutzt `mail.gmx.net` als SMTP-Host (nicht `smtp.gmx.net`).
- **Redirect-URIs:** Google akzeptiert lokale Redirect-URIs mit `localhost`
  und `127.0.0.1`; Microsoft Entra akzeptiert im Portal für HTTP nur
  `http://localhost` (127.0.0.1 nur per App-Manifest). Für echte OAuth-Tests
  auf einem Remote-Server daher MailHub über SSH-Tunnel unter
  `http://localhost:8081` öffnen (siehe `docs/05-provider-einrichtung.md`);
  öffentlich/HTTPS folgt in Meilenstein 7.
- **Sync allgemein:** Polling über den Scheduler, keine IDLE-Verbindungen;
  Anhänge/Bodies werden lazy geladen (ADR 0007, Block 11).

## Konsequenzen

- **Positiv:** Eigene Konten lassen sich mit korrekten Standardwerten anlegen;
  Anmeldehinweise (App-Passwort, 7-Tage-Risiko, OAuth-Pflicht, IMAP-Aktivierung)
  stehen direkt im Formular; Tests decken Presets, Validierung und den
  Anlegen-und-Verbinden-Ablauf (gegen Mocks) ab.
- **Negativ / offen:** Gmail-Label-Semantik ist nur generisch abgebildet
  (Deduplizierung/Archivieren offen); echte Provider-Freigaben (Google Cloud,
  Entra-ID-App, GMX-IMAP-Schalter/App-Passwort) bleiben Nutzeraufgaben in
  `.env.local`/Server-Env; Outlook-Presets müssen bei abweichenden
  Unternehmens-SMTP-Hosts manuell angepasst werden.

## Quellen (abgerufen 2026-12-30)

- GMX Hilfe – App-Passwort einrichten:
  <https://hilfe.gmx.net/sicherheit/2fa/anwendungsspezifisches-passwort.html>
- GMX Hilfe – E-Mail-Anwendungen (IMAP und POP3) / POP3/IMAP einschalten:
  <https://hilfe.gmx.net/pop-imap/index.html>
- GMX Hilfe – Kein Versand im externen Mailprogramm (IMAP-Abschaltung,
  App-Passwort, `mail.gmx.net`):
  <https://hilfe.gmx.net/pop-imap/kein-versand-mailprogramm.html>
- GMX Serverdaten (IMAP `imap.gmx.net:993`, SMTP `mail.gmx.net:587`):
  <https://www.mailratgeber.de/gmx/imap-smtp>
- Microsoft Support – POP-, IMAP- und SMTP-Einstellungen für Outlook.com
  (`outlook.office365.com`, `smtp-mail.outlook.com`, Modern Auth/IMAP
  aktivieren):
  <https://support.microsoft.com/en-us/office/pop-imap-and-smtp-settings-for-outlook-com-d088b986-291d-42b8-9564-9c414e2aa040>
- Microsoft Learn – IMAP/POP/SMTP mit OAuth authentifizieren:
  <https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth>
- Google Workspace – Gmail IMAP-Extensions (Special-Use inkl. `\All`, Labels,
  `X-GM-MSGID`):
  <https://developers.google.com/workspace/gmail/imap/imap-extensions>
- Google Identity – OAuth 2.0 Refresh-Token-Ablauf (7 Tage bei External/Testing):
  <https://developers.google.com/identity/protocols/oauth2>
- Google Cloud Help – Manage App Audience (Personal-Modus, Testing/Production):
  <https://support.google.com/cloud/answer/15549945>
- RFC 6154 – IMAP LIST Extension for Special-Use Mailboxes:
  <https://www.rfc-editor.org/rfc/rfc6154>
