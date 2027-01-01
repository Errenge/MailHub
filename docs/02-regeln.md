# 02 – Verbindliche Regeln

Diese Regeln gelten **immer** – für menschliche und KI-Beiträge gleichermaßen.
Änderungen nur nach ausdrücklicher Absprache mit dem Betreiber. Orientiert an
bewährten Projektregeln.

**Öffentliches Repository:** Keine persönlichen Daten, privaten IP-Adressen/
Hostnamen, Serverpfade, SSH-Keys, Zugangsdaten oder lokalen Sync-/Server-Skripte
in Code, Tests, Doku, Commit-Messages oder Historie. Beispiele nur mit
generischen Werten (`example.com`, `192.0.2.x`, `<server>`, `user@gmx.de`);
echte Betriebsdetails bleiben in lokaler, nicht versionierter Doku.

## A. Arbeitsweise

1. **Plan als Grundlage & Ablauf pro Block (eine Freigabe).** Der freigegebene
   Block-für-Block-Plan (`docs/04-umsetzungsplan.md`) ist die Arbeitsgrundlage; bei
   neuen Features, Unklarheiten, Risiken oder Abweichungen vom Plan vorher kurz
   Konzept (Ziel, Ansatz, betroffene Teile, Risiken) vorlegen und nachfragen. Jeder
   Block wird vollständig umgesetzt (inkl. Selbstprüfung und Review-Agent, Regel 2),
   dann dem Betreiber zur Prüfung/Freigabe vorgelegt. Erst nach Freigabe: committen und in
   `main` mergen (ab Block 21 Push/PR). Danach direkt den nächsten Block aus dem Plan
   erarbeiten, bis er fertig und reviewt ist – keine Zwischenfreigaben.
2. **Review-Agent vor jeder Freigabe.** Jeder fertige Block wird von einem frischen,
   **read-only** Agenten mit leerem Kontext geprüft (`AGENTS.md` + `docs/` lesen,
   **alle** Änderungen inkl. neuer, noch nicht versionierter Dateien prüfen:
   `git status --untracked-files=all`, `git diff main`, neue Dateien lesen; Fokus
   Korrektheit, Sicherheit, Tests, Regelverstöße). Der Reviewer meldet nur Befunde.
   Befunde beheben, erneut prüfen; erst bei zufriedenem Reviewer an den Betreiber. Gilt auch
   für kleine Fixes.
3. **Git ab Tag 1.** Kleine, thematisch geschlossene Commits mit englischer Message
   (`feat:`, `fix:`, `docs:`, `refactor:`, `test:`, `chore:`). `main` ist jederzeit
   lauffähig; Features auf Branches; kein Force-Push auf `main`. Bis das GitHub-Repo
   existiert (bis Block 21, vor dem Deployment): lokaler Merge in `main`. Danach:
   Push + Pull Request; Deploy nur von grünem `main`.
4. **Entscheidungen dokumentieren.** Nutzerentscheidungen in `docs/decisions.md`
   (append-only: Datum, Entscheidung, Kontext, Alternativen, Konsequenzen);
   Architektur-Entscheidungen zusätzlich in `docs/adr/` (Kontext → Entscheidung →
   Konsequenzen).
5. **Sprachen:** Doku/UI auf **Deutsch**; Code, Bezeichner, Kommentare, Exceptions,
   Testnamen, Commits und Routen/URLs auf **Englisch**. Angezeigte UI-Texte liegen in
   `translations/*.de.yaml` (i18n-fähig, Standardsprache Deutsch) und werden über Keys
   geladen – keine fest verdrahteten UI-Texte in Templates/Code;
   Validierungs-/Flash-/Exception-Meldungen als englische Strings bzw.
   Translation-Keys.
6. **Bei Konflikten** zwischen Regeln und Anfrage: nachfragen statt stillschweigend
   abweichen.

## B. Code-Qualität

7. PHP 8.4, `declare(strict_types=1);` in jeder PHP-Datei (Ausnahme: von Symfony
   generierte Dateien wie `config/reference.php` – nicht handändern, nicht committen,
   gitignored und von Tools ausnehmen).
8. **PHPStan Level max** und **PHP-CS-Fixer** (@Symfony) müssen grün sein.
9. **Tests sind Pflicht** für Kernlogik: Sync-/Parsing-/Auth-/Krypto-Logik,
   Token-Refresh, Ordner-/UID-Mapping. PHPUnit; keine Tests löschen, um Builds zu
   reparieren.
10. **Minimal-Dependencies:** Jede neue Composer-/npm-Abhängigkeit braucht eine
    Begründung. Lockfiles (`composer.lock`) committen. `composer audit` läuft in CI.
11. Datenbank-Zugriff ausschließlich über Doctrine ORM/Query Builder mit Parametern –
    **niemals** String-konkateniertes SQL. Schema-Änderungen nur über Migrationen.
12. Keine Secrets, Tokens oder echten Zugangsdaten in Tests, Fixtures oder Seeds.

## C. Sicherheit (E-Mail-Daten)

13. **Verschlüsselung:** OAuth2-Tokens, Refresh-Tokens und E-Mail-Passwörter werden vor
    dem Speichern verschlüsselt (libsodium, z. B. `sodium_crypto_secretbox`; zufällige
    Nonce pro Wert, Schlüssel per Env-Variable). Schlüssel niemals im Repo, in Logs
    oder in Dumps. Ausnahme: ein klar als Testwert markierter Dummy-Schlüssel in
    `.env.test`/CI (nie produktiv, kein echtes Secret). Keine eigene Krypto.
14. **TLS:** IMAP/SMTP nur über TLS mit aktiver Zertifikatsprüfung; Zertifikatsprüfung
    niemals abschalten. Kein Fallback auf unverschlüsselte Verbindungen.
15. **Keine sensiblen Logs:** Mail-Inhalte, Betreffzeilen, Anhänge, Passwörter, Tokens
    und OAuth-Codes werden **nicht** geloggt. Logs enthalten höchstens technische IDs
    und Fehlercodes.
16. **Rechte-Checks serverseitig** (Symfony Security + Voters). UI-Ausblenden ist kein
    Schutz. MVP ist Single-User (ADR 0006): Login-Schutz per `access_control`, keine
    Registrierung; Voters/Objekt-Rechte, sobald Mehrbenutzer eingeführt wird.
17. **CSRF-Schutz** auf jedem Formular; Symfony-Formulare nutzen (Login ggf.
    Twig-Formular mit `csrf_token()`), keine handgebauten POST-Endpunkte ohne Token.
18. **Login für MailHub:** starker PasswordHasher (Symfony), 2FA (Meilenstein 7),
    Login-Throttling und Rate-Limits (Login, Aktionen, OAuth-Callbacks).
19. **OAuth2 sauber:** Autorisierungscode-Flow mit PKCE für alle Provider,
    session-gebundenes, einmaliges `state`, exakt registrierte Redirect-URIs,
    Client-Secrets nur per Env, minimale Scopes, Tokens verschlüsselt gespeichert.
    Token-Refresh pro Konto serialisieren (Lock, kein paralleler Refresh-Race im
    Worker); `invalid_grant` → Konto als „getrennt“ markieren statt Endlos-Retry.
20. **Ausgaben:** Twig-Autoescaping niemals abschalten. HTML aus E-Mails wird nie
    ungefiltert gerendert (sanitizen bzw. nur Text/gefahrlose Darstellung). Keine
    Remote-Inhalte aus Mails automatisch nachladen (Tracking-Pixel).
21. **Anhänge:** Größe und Typ validieren (MIME **und** Extension), Ablage außerhalb
    des Webroots mit zufälligen Dateinamen (keine nutzerkontrollierten Pfade), nicht
    öffentlich ausliefern, nur über berechtigten Endpunkt mit sicheren Headern
    (`Content-Disposition: attachment` inkl. RFC-5987-Dateiname, sicherer
    Content-Type, `X-Content-Type-Options: nosniff`); SVG/HTML/JS niemals inline
    rendern oder ausführen.
22. **Sessions/Cookies:** `HttpOnly`, `SameSite=Lax`, `Secure` in Prod (Symfony
    `cookie_secure: auto`; Symfony-Standard nicht abschwächen).
23. **Fehlerausgabe:** Prod zeigt niemals Stacktraces/Details (`APP_ENV=prod`,
    Error-Pages). **HTTPS überall** in Prod, Security-Header (CSP inkl.
    `frame-ancestors 'none'`, HSTS, X-Content-Type-Options, Referrer-Policy,
    `X-Frame-Options: DENY`).
24. **Sync verändert nur den lokalen Cache.** Löschen, Verschieben und Senden erfolgen
    nur nach expliziter Nutzeraktion (mit Bestätigung bei destruktiven Aktionen) und
    nur per POST/DELETE mit CSRF-Token, nie per GET.

## D. Datenschutz & DSGVO

25. **Datensparsamkeit:** Nur speichern, was für Sync/Anzeige nötig ist. Erst Header,
    Bodies/Anhänge bei Bedarf. Kein Tracking, keine Analytics-Drittanbieter.
26. **Löschkonzept:** Lokale Kopien (Nachrichten, Anhänge) folgen dem Provider-Stand;
    Konto-Entfernung löscht lokale Daten und verschlüsselte Zugangsdaten.
    Papierkorb-/Aufbewahrungslogik dokumentieren.
27. **Backups:** verschlüsselt, EU-Speicherort, Restore wird einmal pro Phase getestet.
28. **Zugangsdaten des Nutzers** (Postfach-Passwörter, App-Passwörter) nur
    verschlüsselt speichern, niemals im Klartext anzeigen oder loggen.

## E. UI & Inhalt

29. **Deutsch als Standard**, i18n-fähig über `translations/*.de.yaml`; englische Keys.
30. **Mobile-first:** Jede Seite funktioniert auf dem Smartphone (Web + Handy).
31. **Barrierefreiheit:** semantisches HTML, Tastaturbedienung, ausreichende Kontraste,
    Alt-Texte, sinnvolle Überschriften-Hierarchie. Ziel: WCAG 2.1 AA.
32. **Verständliche Fehlermeldungen** für Nutzer (deutsch, über Keys), technische
    Details nur ins Log (ohne sensible Daten).

## F. Betrieb & Umgebung

33. **Local-first, live-ready:** Entwicklung vorerst komplett lokal, aber von Tag 1
    Produktivstandard (Sicherheit, Migrationen, Env-Konfiguration, keine
    Local-only-Abkürzungen). Live-Switch jederzeit ohne Code-Umbau möglich.
    Demo-Seeds/Demo-Accounts nur in dev/test, niemals in Prod.
34. **Konfiguration über Env:** `.env` enthält nur Platzhalter, niemals echte Secrets.
    `.env.local` und `.env.docker` (DB-Zugangsdaten für Compose) sind gitignored;
    `.env.docker.example` ist die committed Vorlage. Produktiv-Secrets nur als
    Server-Umgebungsvariablen.
35. **Docker:** Alle PHP-/Composer-/Symfony-Befehle laufen im Container
    (`docker compose exec -T php …`). `APP_ENV` nie in `docker-compose.yml` setzen –
    sonst wird PHPUnit `APP_ENV=test` überschrieben.
36. **CI bei jedem Push/PR:** PHP-CS-Fixer (check), PHPStan, PHPUnit,
    `composer audit`, Tailwind-Build. Rote CI = kein Merge/Deploy.
37. **Deploys nur von grünem `main`**, reproduzierbar, mit Migrationsschritt und
    Rollback-Möglichkeit (Meilenstein 7).
