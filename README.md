**Deutsch** · [English](README.en.md)

# Contao Agent CLI

Konsolenbefehle für Contao, über die KI-Agenten (Claude Code, Codex per SSH) Inhalte **sicher lesen und
schreiben**: über Contao selbst statt per rohem SQL, mit Versionierung, Backend-Protokoll,
DCA-Prüfungen und Callbacks. Jede Antwort ist JSON.

**Status: Frühe Entwicklung.** Lesen, Ändern, Anlegen, Verschieben, Löschen mit Rücknahme und Versionen vorhanden,
weitere Befehle folgen (Plan: `docs/plan.md`).
Privates Repository (`mandrael/contao-agent-cli`); keine Veröffentlichung und keine Packagist-Anmeldung
ohne ausdrücklichen Auftrag.

---

## Ziele

- **Zielversionen:** Contao 5.3 und 5.7 (LTS); 4.13 nur, falls es ohne nennenswerten Aufwand mitläuft.
- **Lesen:** Termine nach Ort/Kalender/Zeitraum, Inhaltselemente einer Seite mit Textauszug, Ankerziele.
- **Schreiben über Contao:** Inhaltselemente ein-/ausblenden, serialisierte Felder (`headline`, `cssID`)
  korrekt schreiben, Elemente an einer Position einsortieren, Datensätze in Bundle-Tabellen pflegen.
- **Sicherheitsnetz:** Sicherung mit `ROLLBACK.md` vor dem Schreiben, HTTP-Cache nach dem Schreiben leeren,
  Seite nach dem Schreiben prüfen.
- **Kein SQL-/Shell-/PHP-Endpunkt** und kein ungeprüftes Mass-Assignment der DCA-Felder.

## Verhältnis zu anderen Projekten

- **`contao-mcp`** (privat, `mandrael/contao-mcp`): Vorläufer mit Recherche, Roadmap und Staging-Infrastruktur
  für einen MCP-Server. Es gibt dort keinen Contao-Code. `contao-agent-cli` übernimmt die Grundsätze
  (Schreibvertrag, Rücknahme) und ersetzt den
  MCP-Server durch Konsolenbefehle über SSH. `contao-mcp` bleibt unverändert.

## Befehle

| Befehl | Zweck |
|---|---|
| `contao:agent:content:list --page=<id\|alias> [--excerpt=200]` | Inhaltselemente einer Seite je Artikel mit Textauszug (nur lesend) |
| `contao:agent:record:update <table> <id> --operator=<label> [--dry-run]` | Datensatz über den Speicherweg des Backends ändern, Werte als JSON über stdin |
| `contao:agent:record:create <table> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] --operator=<label> [--dry-run]` | Datensatz anlegen und sofort speichern (wie „Neu“ und „Speichern“ im Backend), Werte als JSON über stdin |
| `contao:agent:record:move <table> <id> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] --operator=<label>` | Datensatz verschieben (wie „Ausschneiden“ und „Einfügen“) |
| `contao:agent:record:visibility <table> <id> --show\|--hide --operator=<label> [--dry-run]` | Datensatz ein- oder ausblenden, mit Version |
| `contao:agent:record:delete <table> <id> --operator=<label>` | Datensatz löschen, wiederherstellbar über `undo_id` |
| `contao:agent:undo <undo-id> --operator=<label>` | Gelöschten Datensatz mit Original-ID wiederherstellen (wie „Wiederherstellen“) |
| `contao:agent:version:list <table> <id>` | Gespeicherte Versionen eines Datensatzes (nur lesend) |
| `contao:agent:version:restore <table> <id> <version> --operator=<label>` | Version wiederherstellen (wie das Versionsmenü im Backend) |
| `contao:agent:describe --types --operator=<label>` | Inhaltselement-, Modul- und Formularfeldtypen, die der Benutzer verwenden darf (nur lesend) |
| `contao:agent:describe <table> [--type=<palette>] [--ptable=] --operator=<label>` | Paletten einer Tabelle bzw. Felder einer Palette mit JSON-Format, Pflicht, Optionen und Subpaletten (nur lesend) |
| `contao:agent:record:get <table> <id> [--palette --operator=<label>]` | Datensatz mit Fingerabdruck im Format, das create/update annehmen; `--palette` nur die bearbeitbaren Felder der aktiven Palette (nur lesend) |
| `contao:agent:record:list <table> [--where=feld=wert]… [--fields=a,b] [--limit=100]` | Datensätze mit Gleichheitsfiltern (nur lesend) |
| `contao:agent:event:search [--calendar=<ids>] [--place=<text>] [--from=JJJJ-MM-TT] [--to=JJJJ-MM-TT] [--published] [--with-content]` | Veranstaltungen nach Kalender, Ort (Ort oder Adresse) und Zeitraum, wiederkehrende Termine aufgelöst wie im Frontend (nur lesend) |
| `contao:agent:page:anchors <id\|alias>` | Sprungmarken einer Seite (Artikel, Inhaltselemente mit CSS-ID) mit fertigem Link `{{link_url::<id>}}#<anker>`, doppelte IDs gemeldet (nur lesend) |
| `contao:agent:log:list [--operator=] [--action=] [--source=BE\|FE] [--since=JJJJ-MM-TT] [--search=] [--limit=50]` | Systemprotokoll, neueste zuerst, Tokens in URLs sowie E-Mail- und IP-Adressen geschwärzt (nur lesend) |
| `contao:agent:inventory` | Bausteine der Installation als JSON: Inhaltselemente, Module, Formularfelder, Backend-Module, Seitentypen, Hooks, DCA aller Tabellen mit Callbacks (nur lesend) |

Positionen: `--into` hängt ans Ende der Kinder von `<pid>` an, `--after` setzt hinter, `--before` vor das Geschwister.
Tabellen ohne Elterndatensatz (z. B. `tl_member`, `tl_theme`, `tl_form`) legen ohne Positionsangabe an.
`--ptable` nennt die Elterntabelle bei dynamischen Eltern (`tl_content`: Standard `tl_article`, sonst z. B. `tl_news`).
`--if-match=<fingerprint>` (update, visibility, move, delete) bricht mit Konflikt ab, wenn der Datensatz seit dem
Lesen geändert wurde; den Fingerabdruck liefert jede Schreibantwort. Schreibbefehle laufen je Aufruf in einer Transaktion.

Lesebefehle und Schreibantworten geben nie Passwörter, vom Backend verborgene Felder (z. B. 2FA-Geheimnis) oder interne
Spalten ohne Eingabefeld (Tokens, Protokoll-URLs) aus; `tl_user`, `tl_user_group`, `tl_undo`, `tl_version`, `tl_opt_in` und
`tl_preview_link` (Vorschau-Links) sind für Agenten gesperrt. Abdeckung und Grenzen: [docs/abdeckung.tsv](docs/abdeckung.tsv), [docs/grenzen.md](docs/grenzen.md).

Antwort immer JSON in einer Zeile: `{"status":"ok",...}` oder `{"status":"error","code":"...","error":"...","fields":{...}}`.
Exit-Codes: 0 ok, 1 intern, 2 Eingabe oder Validierung, 3 verweigert, 4 Konflikt (wiederholen).

Beispiel: `echo '{"headline":{"value":"Neu","unit":"h2"}}' | vendor/bin/contao-console contao:agent:record:update tl_content 42 --operator=claude`

Schreibbefehle brauchen in der Contao-Installation eine Zuordnung Operator → Backend-Benutzer (`config/config.yaml`):

```yaml
parameters:
    contao_agent_cli.operators:
        claude: redaktion-agent
```

## Dokumentation

- [Inventar](docs/inventar/): Stand von Contao 5.3 und 5.7 als JSON je Tabelle, Callback-Risiken (`callback-risiken.tsv`),
  Vergleich `diff-5.3-5.7.txt`; erzeugt mit `tools/inventar.sh <DDEV-Instanz>` bzw. `tools/inventar.sh --diff 5.3 5.7`.
- [Bestand und Plan](docs/bestand-und-plan.md): Bestand von `contao-mcp` (lokal und auf dem Server),
  Anforderungsliste mit abgeleiteten Befehlen, offene Entscheidungen,
  Quellen.

## Lizenz

MIT, siehe [LICENSE](LICENSE).
