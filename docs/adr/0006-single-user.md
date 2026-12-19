# ADR 0006 – Single-User-Modell (ein Admin-Konto)

## Kontext

MailHub ist ein persönlicher, selbst gehosteter E-Mail-Aggregator für den Betreiber – kein
Mehrbenutzer-Dienst. Die UI zeigt echte Maildaten und muss deshalb trotzdem geschützt
sein (Login, später 2FA). Die Entities `Account`, `Folder`, `Message`, `Attachment`
entstehen in Meilenstein 2, der Login in Block 7.

## Entscheidung

- **Single-User-MVP:** genau ein Admin-Konto (`User`), keine Registrierung, keine
  Einladungen, keine Rollen-Hierarchie über `ROLE_USER`/Admin hinaus.
- Das Konto wird lokal per CLI angelegt (`app:user:create` in Block 7); öffentliche
  Registrierung gibt es nicht.
- `Account`, `Folder`, `Message`, `Attachment` bekommen **keinen** `owner`-Fremdschlüssel.
  Alle App-Routen sind per `access_control` nur für eingeloggte Nutzer erreichbar
  (Login/Health ausgenommen); destruktive Aktionen zusätzlich per POST/DELETE + CSRF.
- Voters/Objektrechte und Owner-Fremdschlüssel werden erst eingeführt, wenn
  Mehrbenutzer-Betrieb eine Anforderung wird (nicht im MVP; würde Migrationen und
  Rechteprüfungen in allen Blöcken nachziehen).
- 2FA (Block 20) und Login-Throttling/Rate-Limits gelten für das Admin-Konto.

## Konsequenzen

- Positive: einfaches, sicheres Modell für den persönlichen Einsatz; keine
  Cross-User-Lecks durch vergessene Voter-Checks; weniger Schema-Komplexität.
- Negative: Eine spätere Mehrbenutzer-Erweiterung erfordert Owner-Spalten, Voters und
  Datenzuordnung (bewusst verschoben). Bis dahin schützt nur Login + 2FA + lokale
  Bindung (bis Block 21) bzw. HTTPS in Prod.
- Tests: Zugriffsschutz (Redirect ohne Login), keine Registrierung; ab Block 20
  2FA-Pflicht. Die frühere Formulierung „Sichtbarkeit nur eigener Konten“ in
  Block 10 entfällt – alle Daten gehören dem einen Admin-Konto.
