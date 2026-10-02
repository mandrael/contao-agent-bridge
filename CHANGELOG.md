# Changelog

Alle nennenswerten Änderungen an diesem Projekt werden hier dokumentiert.
Das Format orientiert sich an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
die Versionierung folgt [Semantic Versioning](https://semver.org/lang/de/).

## [Unreleased]

### Hinzugefügt
- M8a Dateien lesen: `agent:file:list`, `agent:file:get` und `agent:file:usages` (direkte und indirekte Verwendung über
  alle `fileTree`-Felder und `rsce_data`, Freitext-Treffer getrennt) mit zentraler Pfadprüfung (`files/` mit Schrägstrich-
  Grenze, kein `..`, kein Symlink); optional `--operator` (Modul `files`, Filemounts). `record:create/update` nehmen für
  Datei-Felder UUID oder Pfad `files/…` und lehnen unbekannte Dateien mit Feldnamen ab; `record:list --where` filtert
  UUID-Spalten (`binary(16)`). Die Auflösung der Datei-Verweise läuft vor Contaos Palettenprüfung: eine unbekannte Datei
  in einem Feld außerhalb der Palette meldet `invalid_input` statt `not_in_palette` (beides Exit 2).
- Bundle-Gerüst für Contao 5.3 und 5.7 (MIT-Lizenz, CI mit PHPUnit und PHPStan).
- `agent:content:list --page=<id|alias> [--excerpt=200]`: Inhaltselemente einer Seite je Artikel
  mit Textauszug als JSON, nur lesend.
- `agent:record:update <table> <id> --operator=<label> [--dry-run]`: ändert einen Datensatz über den
  Speicherweg des Backends (Validierung, Callbacks, Versionen, Protokoll, Cache-Tags); Werte als JSON über stdin,
  Rechte des Backend-Benutzers, der dem Operator serverseitig zugeordnet ist (`agent_bridge.operators`).
- `agent:inventory` und `tools/inventar.sh`: Inventar der Contao-Bausteine (Typen, Module, Hooks, DCA, Callbacks
  mit Fundstelle) für 5.3 und 5.7 unter `docs/inventar/`, Versionsvergleich und Callback-Risiken.
- `agent:record:create`, `record:move`, `record:visibility`, `record:delete`, `agent:undo`,
  `version:list` und `version:restore`: Lebenszyklus eines Datensatzes über den Backend-Speicherweg (`DC_Table`),
  mit Versionen, Wiederherstellung über `tl_undo` und gezielter Cache-Invalidierung; Positionen `--into|--after|--before`.
- `--if-match=<fingerprint>`: Schutz vor verlorenen Änderungen (Exit 4 bei geändertem Datensatz).
- `agent:describe` (Typen je Benutzerrechten, Felder einer Palette mit JSON-Format, Pflicht, Optionen, Subpaletten),
  `record:get` (mit Fingerabdruck, `--palette` als Nutzlast für create/update) und `record:list` (Gleichheitsfilter);
  Passwörter, vom Backend verborgene Felder und Spalten ohne Eingabefeld werden nie ausgegeben, Undo-, Versions-,
  Opt-in-Daten und Vorschau-Links sind gesperrt, virtuelle Felder (Contao 5.7) aufgelöst; `--palette` nutzt Contaos
  eigene Palettenberechnung.
- Abdeckungsmatrix der Contao-Demo (`tests/live/run.sh`, Ergebnis `docs/abdeckung.tsv`, Grenzen `docs/grenzen.md`);
  `record:create` legt in Tabellen ohne Elterndatensatz (z. B. `tl_member`, `tl_theme`) ohne Positionsangabe an.
- `agent:event:search` (Termine nach Kalender, Ort und Zeitraum in Contaos Zeitzone, Wiederholungen aufgelöst),
  `page:anchors` (Sprungmarken einer Seite wie gerendert, auch Teaser, verschachtelte Elemente und von Alias/Modul
  übernommene IDs, mit fertigem Link und Dubletten) und `log:list` (Systemprotokoll; Text, URL und Benutzername vor und
  nach jeder Dekodierstufe geschwärzt: geheime Parameter und Schlüssel, Kopfzeilen, Bearer-Tokens, Zugangsdaten in URLs,
  E-Mail- und IP-Adressen); `SKILL.md`/`SKILL.en.md` für Agenten, `docs/erkundung.md`; Tests
  gleichen die Befehle beider READMEs mit dem Code und mit `list agent` der Instanz ab.
- Abdeckungsmatrix mit unabhängigen Nachweisen: lesbare Felder laut DCA, Rohspalten und virtuelle Felder der Kopie,
  Sollwerte beim Ein- und Ausblenden, unveränderter Datenbestand nach jedem Fehlschlag; `grenze` und `verweigert` nur
  mit Beleg (Pflichtfeld im Original leer bzw. Rechte des Redakteurs).

### Geändert
- Name vor der ersten Version festgelegt: Paket `mandrael/contao-agent-bridge` („Agent Bridge for Contao“), Namespace
  `Mandrael\ContaoAgentBridgeBundle`, Befehle `agent:*` (vorher `contao:agent:*`), Parameter `agent_bridge.operators`,
  Browserkennung im Protokoll `contao-agent-bridge/<etikett>`.

### Behoben
- `record:create` prüft ausgelassene Pflichtfelder (auch Verweise mit 0) wie das Backend-Formular.
- Zeilen-Assistent (Contao 5.7, z. B. Beschreibungsliste) behält beim Schreiben seine Zeilen.
- `agent:undo` invalidiert die Cache-Tags der wiederhergestellten Datensätze über Contao (Sitemap, 5.7-Backend-Suche).
- Anlegen: DCA-Änderungen aus der Anlegephase wirken nicht mehr in die Bearbeitung (FAQ-Metafelder), die ID kommt als Text
  wie aus der Backend-URL (neue Seiten erhalten wieder ihren Artikel).
- `record:list --fields` akzeptiert Spalten mit Großbuchstaben (`singleSRC`).
- Schreibantworten (z. B. `version:restore`) geben verborgene Felder nur als Namen aus.
