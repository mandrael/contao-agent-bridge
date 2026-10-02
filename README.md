**Deutsch** · [English](README.en.md)

# Contao Agent CLI

Konsolenbefehle für Contao, über die KI-Agenten (Claude Code, Codex per SSH) Inhalte **sicher lesen und
schreiben**: über Contao selbst statt per rohem SQL, mit Versionierung, Backend-Protokoll,
DCA-Prüfungen und Callbacks. Jede Antwort ist JSON.

**Status: Frühe Entwicklung.** Ein Lese- und ein Schreibbefehl vorhanden, weitere folgen (Plan: `docs/plan.md`).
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
| `contao:agent:inventory` | Bausteine der Installation als JSON: Inhaltselemente, Module, Formularfelder, Backend-Module, Seitentypen, Hooks, DCA aller Tabellen mit Callbacks (nur lesend) |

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
