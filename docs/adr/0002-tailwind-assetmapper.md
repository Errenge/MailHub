# ADR 0002 – Tailwind CSS + AssetMapper (ohne Node-Build)

## Kontext

Die UI soll mobile-first und schnell entwickelt werden. Auf dem Host sind nur Docker
und Git vorhanden; ein zusätzlicher Node-/npm-Build soll vermieden werden.

## Entscheidung

- **Tailwind CSS v4** über `symfonycasts/tailwind-bundle`. Das CLI-Binary wird nach
  `var/tailwind/` geladen und über `php bin/console tailwind:build` (bzw. `--watch`)
  aufgerufen.
- **Symfony AssetMapper** liefert CSS/JS ohne Bundler aus; **Symfony UX**
  (Turbo/Stimulus) für Interaktivität.
- Tailwind wird bereits in Block 1 eingebunden.

## Konsequenzen

- Positive: kein npm/Node, ein Toolchain-Stack (PHP), schneller Einstieg.
- Negative: Tailwind-Build muss in CI und Build-Skripten mitlaufen; Binary wird
  gecacht (`var/tailwind`).
- UI-Texte bleiben in `translations/*.de.yaml`, nicht in Tailwind-Klassen.
