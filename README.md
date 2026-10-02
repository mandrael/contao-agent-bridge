**Deutsch** · [English](README.en.md)

# Contao Agent CLI

Konsolenbefehle für Contao, über die KI-Agenten (Claude Code, Codex per SSH) Inhalte **sicher lesen und
schreiben**: über Contao selbst statt per rohem SQL, mit Versionierung, Backend-Protokoll,
DCA-Prüfungen und Callbacks. Jede Antwort ist JSON.

**Status: Frühe Entwicklung.** Erster Lesebefehl vorhanden, Schreibbefehle folgen.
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

Antwort immer JSON: `{"status":"ok",...}` oder `{"status":"error","error":"..."}` mit Exit-Code 1.

## Dokumentation

- [Bestand und Plan](docs/bestand-und-plan.md): Bestand von `contao-mcp` (lokal und auf dem Server),
  Anforderungsliste mit abgeleiteten Befehlen, offene Entscheidungen,
  Quellen.

## Lizenz

MIT, siehe [LICENSE](LICENSE).
