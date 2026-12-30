# Provider-Einrichtung für echte Konten

Diese Anleitung beschreibt, wie Betreiber echte Postfächer mit MailHub verbindet.
Zugangsdaten und OAuth-Client-Secrets gehören ausschließlich in `.env.local`
(lokal) bzw. die Server-Umgebung auf dem Server – nie ins Repository.
Hintergrund zu Presets/Eigenheiten: `docs/adr/0010-provider-presets-eigenheiten.md`.

## Überblick

| Anbieter | Anmeldung in MailHub | Was du brauchst |
|---|---|---|
| GMX | Passwort/App-Passwort | IMAP in GMX-Einstellungen aktivieren; bei 2FA App-Passwort |
| Gmail | OAuth2 (empfohlen) oder App-Passwort | OAuth-Client in Google Cloud **oder** Google-App-Passwort mit 2FA |
| Outlook/Microsoft 365 | nur OAuth2 | App-Registrierung in Microsoft Entra ID |
| Eigene Domain | Passwort/App-Passwort | IMAP/SMTP-Zugangsdaten des Anbieters |

Der Verbindungstest in der Kontenliste zeigt technische Fehler als deutsche
Meldungen (keine Server-/Provider-Rohdaten).

## GMX (Passwort/App-Passwort)

1. In der GMX-Weboberfläche einloggen: E-Mail-Einstellungen → „POP3/IMAP“ →
   „POP3- und IMAP-Zugriff erlauben“ aktivieren. GMX schaltet den Zugriff bei
   langer Nichtnutzung ggf. wieder ab.
2. Ist die Zwei-Faktor-Anmeldung aktiv: Account verwalten → Login & Sicherheit
   → App-Passwörter → neues App-Passwort erstellen. Das App-Passwort nur
   einmal sichtbar; sofort notieren.
3. In MailHub unter „Konten“ → „Konto hinzufügen“: Anbieter **GMX**,
   Anmeldeart **Passwort**, als Passwort das GMX-App-Passwort (bzw. ohne 2FA
   das Kontopasswort) eintragen. Server/Ports sind vorbelegt
   (`imap.gmx.net:993`, `mail.gmx.net:587`).
4. „Konto speichern“, danach in der Kontenliste „Verbindung testen“ und
   „Sync jetzt“.

## Gmail

### Variante A: OAuth2 (empfohlen)

1. In der Google Cloud Console ein Projekt anlegen bzw. auswählen.
2. OAuth-Zustimmungsbildschirm (Google Auth Platform) einrichten:
   - **Branding/Zustimmungsbildschirm:** falls abgefragt, App-Name und
     Kontaktdaten ausfüllen.
   - **Personal-Modus** (nur das eigene Google-Konto; kein Verifizierungsprozess
     und kein 7-Tage-Ablauf) ist für die private Nutzung am einfachsten. Der
     Personal-Modus wird bei der **Neuanlage** des Projekts über die
     Personal-Mode-Onboarding-Seite gewählt (`https://console.cloud.google.com/auth/overview/personal`);
     ein bestehendes External-Projekt lässt sich nicht nachträglich umstellen.
   - Alternativ **Extern**: Im Testing-Modus musst du dein Google-Konto als
     Testnutzer hinzufügen; Refresh-Tokens laufen dort nach **7 Tagen** ab.
     „In Produktion“ veröffentlicht die App (bei restriktivem Scope
     `https://mail.google.com/` ggf. mit Verifizierungs-/Unverified-Hinweis).
3. Unter **Data Access** (Datenzugriff) den von MailHub benötigten Scope
   `https://mail.google.com/` ergänzen („Add or remove scopes“ →
   „Manually add scopes“, falls er nicht in der Liste erscheint). Ohne diesen
   Eintrag kann Google die Autorisierung mit `invalid_scope` ablehnen.
4. Unter „Clients“ → „OAuth-Client-ID erstellen“ → Anwendungstyp
   **Webanwendung**; autorisierte Redirect-URI exakt eintragen, z. B. für den
   Zugriff über SSH-Tunnel/lokal:
   `http://localhost:8081/oauth/callback/google`
   (Google akzeptiert auch `http://127.0.0.1:8081/oauth/callback/google`;
   Schema, Host, Port und Pfad müssen exakt zur Env-Variable passen).
5. Die Werte in der **lokalen** `.env.local` auf dem Haupt-PC eintragen (siehe
   Hinweis unten „Wo trage ich die Werte ein?“), syncen und danach den
   Container-Cache leeren:
   ```dotenv
   OAUTH_GOOGLE_CLIENT_ID=<client-id>
   OAUTH_GOOGLE_CLIENT_SECRET=<client-secret>
   OAUTH_GOOGLE_REDIRECT_URI=http://localhost:8081/oauth/callback/google
   ```
   Danach in MailHub: Konto mit Anbieter **Gmail**, Anmeldeart **OAuth2**
   anlegen, in der Kontenliste **Verbinden** klicken, bei Google zustimmen.
   Der Callback muss die Session des Browsers treffen (gleiche URL wie in der
   Redirect-URI, z. B. `http://localhost:8081`). Mit erneutem Verbinden wird
   die Zustimmung erneuert, „Trennen“ löscht die gespeicherten Token.

### Variante B: Google-App-Passwort

1. Im Google-Konto die 2-Faktor-Anmeldung aktivieren. App-Passwörter sind nicht
   an die frühere Einstellung „Weniger sichere Apps“ gekoppelt; diese Option
   wurde von Google für private Konten entfernt.
2. Google-Konto → Sicherheit → App-Passwörter: neues App-Passwort für MailHub
   erzeugen. Bei Workspace-Konten kann der Admin App-Passwörter sperren; bei
   reiner Security-Key-2FA oder Advanced Protection ist die Option ggf. nicht
   sichtbar.
3. In MailHub Anbieter **Gmail**, Anmeldeart **Passwort**, App-Passwort
   eintragen (`imap.gmail.com:993`, `smtp.gmail.com:587` sind vorbelegt).

## Outlook / Microsoft 365 (nur OAuth2)

Microsoft hat Basic Auth für Outlook.com sowie IMAP/POP abgeschaltet; bei
Exchange Online SMTP AUTH wird Basic Auth für bestehende Tenants laut
Microsoft-Ankündigung (Stand Dezember 2026) Ende Januar 2027 standardmäßig
deaktiviert. MailHub verlangt für Outlook daher ausschließlich OAuth2; ein
Passwort/App-Passwort funktioniert dort nicht. Benötigt wird eine eigene
App-Registrierung:

1. Im Microsoft Entra Admin Center (bzw. Azure-Portal) → „App-Registrierungen“
   → „Neue Registrierung“:
   - Kontotypen passend zum Konto: für private Outlook.com-Konten z. B.
     „Konten in einem beliebigen Organisationsverzeichnis und persönliche
     Microsoft-Konten“ (oder „Nur persönliche Microsoft-Konten“); für einen
     einzelnen Tenant ggf. „Nur Konten in diesem Organisationsverzeichnis“.
   - Redirect-URI: Plattform **Web**,
     `http://localhost:8081/oauth/callback/microsoft`
     (bzw. die exakte URL, unter der du MailHub im Browser erreichst).
2. Unter „Zertifikate & Geheimnisse“ ein neues Client-Geheimnis erstellen
   (Wert sofort kopieren; er wird nur einmal angezeigt).
3. Unter „API-Berechtigungen“ → „Berechtigung hinzufügen“ → **„APIs, die
   meine Organisation verwendet“** → **Office 365 Exchange Online** →
   „Delegierte Berechtigungen“ die Mail-Protokoll-Scopes ergänzen:
   - `IMAP.AccessAsUser.All`
   - `SMTP.Send`
   (Das sind **keine** Microsoft-Graph-Berechtigungen. `offline_access` gehört
   zu OpenID Connect und wird von MailHub automatisch angefordert, nicht über
   die Exchange-API-Berechtigungen. MailHub fordert die Scopes zur Laufzeit an;
   die Eintragung dient v. a. Admin-Zustimmung/Tenant-Richtlinien. Bei
   Microsoft 365 kann die Admin-Zustimmung nötig sein; Kontotypen siehe
   Schritt 1.)
4. Bei Outlook.com zusätzlich in den Outlook-Einstellungen (Einstellungen →
   Mail → Weiterleitung und IMAP) den IMAP-Zugriff aktivieren.
5. Bei **Microsoft 365** müssen IMAP und authentifiziertes SMTP für das Postfach
   freigegeben sein. In der Admin-Oberfläche: **Microsoft 365 admin center →
   Users → Active users → Benutzer → Mail → Manage email apps** → „IMAP“ und
   „Authenticated SMTP“ aktivieren. Per PowerShell (postfachbezogen, hat
   Vorrang vor der Organisations-Einstellung):
   ```powershell
   Set-CASMailbox -Identity user@domain.tld -ImapEnabled $true -SmtpClientAuthenticationDisabled $false
   ```
   Falls SMTP AUTH tenantweit deaktiviert ist, kann ein Admin zusätzlich
   `Set-TransportConfig -SmtpClientAuthenticationDisabled $false` setzen; eine
   abweichende Postfach-Einstellung (`$true`) bleibt dabei wirksam und muss
   separat pro Postfach korrigiert werden.
6. Die Werte in der **lokalen** `.env.local` auf dem Haupt-PC eintragen (siehe
   „Wo trage ich die Werte ein?“), syncen und danach den Container-Cache leeren:
   ```dotenv
   OAUTH_MICROSOFT_CLIENT_ID=<application-client-id>
   OAUTH_MICROSOFT_CLIENT_SECRET=<client-secret>
   OAUTH_MICROSOFT_REDIRECT_URI=http://localhost:8081/oauth/callback/microsoft
   OAUTH_MICROSOFT_TENANT=common
   ```
   `OAUTH_MICROSOFT_TENANT` kann `common`, `organizations`, `consumers` oder
   eine konkrete Tenant-ID/Domain sein.
   **Redirect-URI bei Entra:** Das Portal akzeptiert für HTTP nur
   `http://localhost:...` (nicht `http://127.0.0.1`; 127.0.0.1 nur per
   App-Manifest). Daher bei Microsoft `localhost` verwenden und MailHub im
   Browser ebenfalls über `http://localhost:8081` öffnen.
7. In MailHub Konto mit Anbieter **Outlook**, Anmeldeart **OAuth2** anlegen
   (SMTP-Host wird bei Outlook.com/Hotmail/Live/MSN automatisch
   `smtp-mail.outlook.com`, sonst `smtp.office365.com`), in der Kontenliste
   **Verbinden** klicken und bei Microsoft anmelden/zustimmen. Das
   CLI-Kommando `app:account:add` lehnt Outlook ab, weil es nur
   Passwort-Konten anlegen kann – bitte die Web-Oberfläche nutzen.

## Eigene Domain

Anbieter **Eigene Domain**, Anmeldeart **Passwort** (bzw. OAuth2 nur für
Gmail/Outlook): IMAP-/SMTP-Host, Port und TLS-Modus (meist IMAP `993` mit
SSL/TLS, SMTP `587` mit STARTTLS) passend zum Mailanbieter eintragen. TLS-
Zertifikatsprüfung ist immer aktiv; selbstsignierte Zertifikate werden
abgelehnt.

## Zugriff auf MailHub auf dem Server (HTTP/HTTPS-Hinweis)

Die Web-Oberfläche läuft im Heimnetz unter `http://192.0.2.10:8081`
(VPN `http://100.64.0.1:8081`). OAuth-Provider verlangen für
Redirect-URIs HTTPS; Ausnahmen sind lokale Loopback-Adressen (Google akzeptiert
`localhost` und `127.0.0.1`, Microsoft Entra im Portal nur `localhost`).
Deshalb für OAuth-Tests entweder:

- MailHub über einen SSH-Tunnel lokal öffnen (dann `http://localhost:8081`
  als Redirect-URI registrieren):
  ```powershell
  ssh -i <ssh-key> -L 8081:127.0.0.1:8081 server@192.0.2.10
  ```
  und im Browser <http://localhost:8081> verwenden, oder
- HTTPS vor MailHub schalten (Deployment/Themen in Block 20/21).

**Wo trage ich die Werte ein?** Die Werte gehören in die **lokale**
`.env.local` unter `<projekte-ordner>\MailHub\` (gitignored). `lokales Sync-Skript`
überträgt auch `.env*`-Dateien auf dem Server und überschreibt dabei eine
dort direkt bearbeitete `.env.local`; die lokale Kopie ist also die
Source of Truth. Nach dem Eintragen syncen:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File <lokales Sync-Skript> -Project MailHub
```
Danach (bzw. nach manuellen Änderungen auf dem Server) Symfony-Cache leeren
und Worker/Scheduler neu starten:
```bash
docker compose exec -T php php bin/console cache:clear
docker compose restart worker scheduler
```

## Nach dem Verbinden prüfen

1. Kontenliste: Status „Verbunden“, keine Fehlermeldung.
2. „Sync jetzt“ (oder warten, bis der Scheduler läuft) → Ordner erscheinen,
   Unified Inbox zeigt Nachrichten.
3. Nachricht öffnen, „Verbindung testen“, Verfassen/Antworten mit Anhang an
   die eigene Adresse senden, Verschieben/Löschen ausprobieren.
4. Bei Fehlern: Fehlercode/übersetzte Meldung notieren (z. B.
   `IMAP_AUTHENTICATION_FAILED` = Zugangsdaten/App-Passwort/IMAP-Schalter
   prüfen; `OAUTH_RECONNECT_REQUIRED` = Konto erneut verbinden).
