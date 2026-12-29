# ADR 0008 – PostgreSQL-Volltextkonfiguration und Suchumsetzung

## Kontext

Die Suche (Block 12) soll lokal gespeicherte Nachrichten (Betreff, Absender,
Snippet und bereits geladene Body-Texte) schnell und sicher durchsuchen.
PostgreSQL bringt `tsvector`, GIN-Indizes und `websearch_to_tsquery` mit;
Doctrine ORM kann diese PostgreSQL-Funktionen nicht als DQL abbilden.

## Entscheidung

- **Konfiguration `german`:** Der Suchvektor nutzt die PostgreSQL-Konfiguration
  `german` (Snowball-Stemming für deutsche Begriffe, z. B. „Rechnungen“ →
  „rechn“). Die Oberfläche und Dokumentation sind deutschsprachig; englische
  Begriffe und Eigennamen werden von derselben Konfiguration weiterhin als
  Tokens indexiert. `simple` (kein Stemming) wurde verworfen, weil deutsche
  Flexionen dann nicht zuverlässig treffen.
- **Gewichtung:** `subject` (A), Absender (B), `snippet` (C), `body_text` (D)
  fließen per `setweight` in `message.search_vector` ein. Ein Trigger
  aktualisiert den Vektor bei Insert/Update dieser Felder; das Nachladen des
  Bodys (`body_text`) aktualisiert ihn automatisch.
- **GIN-Index:** `idx_message_search_vector` auf `message.search_vector`.
- **Repository-Zugriff:** Die Suchabfragen laufen als feste, parametrisierte
  SQL-Abfragen über Doctrine DBAL (`websearch_to_tsquery`, `ts_rank`,
  `ts_headline`), weil diese Funktionen in DQL nicht verfügbar sind. Es werden
  keine Nutzereingaben in SQL konkateniert.
- **Hervorhebung:** `ts_headline` liefert Marker, die erst nach dem Escaping
  durch den Twig-Filter `search_highlight` in `<mark>` umgewandelt werden; es
  gibt kein `|raw` auf `ts_headline`-Ausgaben.

## Konsequenzen

- Suche funktioniert nur auf dem lokal gespeicherten Stand; noch nicht
  geöffnete Bodies werden erst nach dem Lazy-Load gefunden (Hinweis in der UI).
- Voraussetzung ist PostgreSQL mit der Konfiguration `german` (in den
  eingesetzten PostgreSQL-Images enthalten).
- `search_vector` ist nicht im Doctrine-Mapping, sondern wird ausschließlich
  per Trigger/Migration verwaltet.
