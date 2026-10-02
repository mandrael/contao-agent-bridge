# Changelog

Alle nennenswerten Änderungen an diesem Projekt werden hier dokumentiert.
Das Format orientiert sich an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
die Versionierung folgt [Semantic Versioning](https://semver.org/lang/de/).

## [Unreleased]

### Hinzugefügt
- Bundle-Gerüst für Contao 5.3 und 5.7 (MIT-Lizenz, CI mit PHPUnit und PHPStan).
- `contao:agent:content:list --page=<id|alias> [--excerpt=200]`: Inhaltselemente einer Seite je Artikel
  mit Textauszug als JSON, nur lesend.
- `contao:agent:record:update <table> <id> --operator=<label> [--dry-run]`: ändert einen Datensatz über den
  Speicherweg des Backends (Validierung, Callbacks, Versionen, Protokoll, Cache-Tags); Werte als JSON über stdin,
  Rechte des Backend-Benutzers, der dem Operator serverseitig zugeordnet ist (`contao_agent_cli.operators`).
- `contao:agent:inventory` und `tools/inventar.sh`: Inventar der Contao-Bausteine (Typen, Module, Hooks, DCA, Callbacks
  mit Fundstelle) für 5.3 und 5.7 unter `docs/inventar/`, Versionsvergleich und Callback-Risiken.
- `contao:agent:record:create`, `record:move`, `record:visibility`, `record:delete`, `contao:agent:undo`,
  `version:list` und `version:restore`: Lebenszyklus eines Datensatzes über den Backend-Speicherweg (`DC_Table`),
  mit Versionen, Wiederherstellung über `tl_undo` und gezielter Cache-Invalidierung; Positionen `--into|--after|--before`.
- `--if-match=<fingerprint>`: Schutz vor verlorenen Änderungen (Exit 4 bei geändertem Datensatz).
- `contao:agent:describe` (Typen je Benutzerrechten, Felder einer Palette mit JSON-Format, Pflicht, Optionen, Subpaletten),
  `record:get` (mit Fingerabdruck, `--palette` als Nutzlast für create/update) und `record:list` (Gleichheitsfilter);
  Passwörter und vom Backend verborgene Felder werden nie ausgegeben, Undo-, Versions- und Opt-in-Daten sind gesperrt,
  virtuelle Felder (Contao 5.7) aufgelöst; `--palette` nutzt Contaos eigene Palettenberechnung.

### Behoben
- `record:create` prüft ausgelassene Pflichtfelder (auch Verweise mit 0) wie das Backend-Formular.
- Zeilen-Assistent (Contao 5.7, z. B. Beschreibungsliste) behält beim Schreiben seine Zeilen.
- `contao:agent:undo` invalidiert die Cache-Tags der wiederhergestellten Datensätze über Contao (Sitemap, 5.7-Backend-Suche).

