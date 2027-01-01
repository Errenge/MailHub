# ADR 0005 – Git-Workflow bis zum GitHub-Repo

## Kontext

Das GitHub-Repo `Errenge/MailHub` wird zu Beginn von Block 21 (Meilenstein 7, vor dem
Deployment) angelegt; bis dahin wird lokal entwickelt. Die Regeln aus früheren
Projekten sehen Branch + PR + Merge vor, was ohne Remote nicht vollständig möglich ist.

## Entscheidung

- Bis ein Remote existiert (Blöcke 0–20): Feature-Branch von `main`, kleine englische
  Commits (`feat:`/`fix:`/`docs:`/`refactor:`/`test:`/`chore:`), lokaler Merge in
  `main` nach Freigabe durch den Betreiber.
- Ab Block 21 (Remote angelegt, CI aktiv): Push, Pull Request (`gh pr create`), Merge
  nach grünem CI; `main` bleibt immer lauffähig, kein Force-Push auf `main`; Deploy
  nur von grünem `main`.
- Jeder Block wird vor der Freigabe von einem frischen Review-Agenten (leerer Kontext)
  geprüft; Befunde werden behoben und erneut geprüft.

## Konsequenzen

- Positive: gleiche Disziplin wie mit Remote, Historie bleibt sauber, späterer Umstieg
  auf PR-Flow ohne Umstellung.
- Negative: CI-Workflow kann bis Block 21 nur lokal über `composer check` geprüft
  werden; die GitHub-Actions-Datei wird in Block 2 vorbereitet und ist dann im Repo,
  bis zum Remote aber noch nicht aktiv. Der Server-Deploy in Block 21 setzt die
  Remote-/CI-Aktivierung als ersten Schritt voraus.
