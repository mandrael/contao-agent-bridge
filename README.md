<img src="https://raw.githubusercontent.com/mandrael/contao-agent-bridge/main/logo.svg" alt="Contao Agent Bridge" width="100" align="right">

**Deutsch** | [English](README.en.md)

# Contao Agent Bridge

Mit der Agent Bridge ändern KI-Agenten wie Claude Code oder Codex Inhalte in Contao wie ein Backend-Benutzer: mit dessen
Rechten, mit Eingabeprüfung, Versionen, Wiederherstellung und aktuellem Seiten-Cache.

Ohne die Bridge ändern KI-Agenten Inhalte meist direkt per SQL in der Datenbank. Dabei entfällt alles, was Contao beim Speichern
sonst erledigt: Rechte und Eingaben werden nicht geprüft, es entsteht weder eine Version noch ein Eintrag im System-Log, Gelöschtes
lässt sich nicht wiederherstellen, und wegen des Seiten-Caches erscheint eine Änderung oft erst später auf der Website. Die Bridge
speichert stattdessen auf demselben Weg wie das Backend; deshalb schreibt Contao die Änderung ins System-Log, und auch installierte
Erweiterungen reagieren darauf wie gewohnt.

Der Agent ruft die Befehle der Bridge (`agent:*`) über die Kommandozeile (CLI, Command Line Interface) auf, meist per SSH auf dem Server;
die Lese- und Schreibbefehle antworten als JSON.

Für Contao 5.3 (ab PHP 8.2) und Contao 5.7 (ab PHP 8.3), Datenbanktabellen in InnoDB (Contao-Standard).

---

## Installation

Im Contao Manager nach `mandrael/contao-agent-bridge` suchen und installieren, oder per Composer:

```bash
composer require mandrael/contao-agent-bridge
vendor/bin/contao-console contao:migrate
```

## Einrichtung

**Ohne zugeordneten Backend-Benutzer kann der Agent nichts schreiben.** Er schreibt immer im Namen eines Backend-Benutzers, mit
dessen Rechten und zusätzlich mit den Sperren der Bridge. Meist ist das das Konto der Person, für die der Agent arbeitet. Soll der
Agent weniger dürfen, bekommt er einen eigenen Benutzer mit engeren Rechten.

**Über den Agenten:** Hat der Agent per SSH Zugriff auf die Installation, richtet er die Bridge selbst ein. Es genügt der Auftrag:

```text
Richte die Contao Agent Bridge für meinen Backend-Benutzer <benutzername> ein (vendor/bin/contao-console agent:skill).
```

Die Bridge setzt dafür eigene Hinweise, an denen ein Agent sie in der Installation von selbst erkennt (siehe
[So findet der Agent die Bridge](#so-findet-der-agent-die-bridge)); der Befehl in Klammern beschleunigt das nur.

**Von Hand:**

1. In `config/config.yaml` einen Namen für den Agenten (den Operator) dem Backend-Benutzer zuordnen:

   ```yaml
   parameters:
       agent_bridge.operators:
           claude: benutzername
   ```

   - **Links der Operator** (`claude`): frei wählbar, aber **nur Kleinbuchstaben, Ziffern und Bindestriche**, keine Leerzeichen,
     Umlaute oder Sonderzeichen. Die Bridge prüft das nicht; andere Zeichen führen auf der Kommandozeile leicht zu Fehlern.
     Diesen Namen gibt der Agent bei jedem Schreibbefehl an (`--operator=claude`).
   - **Rechts der Benutzername** des Backend-Benutzers, genau so geschrieben wie im Backend. Gibt es den Benutzer nicht oder ist er
     deaktiviert, verweigert die Bridge den Befehl.

2. Den Cache leeren: `vendor/bin/contao-console cache:clear`

Ohne diese Einstellung in `config/config.yaml` kann der Agent vieles lesen, aber nichts schreiben.

**Templates** sind ausführbarer Code. Lesen und bearbeiten kann sie der Agent nur, wenn seinem Operator ein
Administrator zugeordnet ist. Das Schreiben muss außerdem unter *System → Einstellungen → Agent Bridge* im Feld
„Templates schreiben erlaubt bis“ befristet freigegeben werden.

## So findet der Agent die Bridge

Ein Agent, der eine Contao-Installation bearbeiten soll, stößt an mehreren Stellen auf die Bridge und holt sich dann mit
`agent:skill` die Anleitung zur installierten Version:

- `vendor/bin/contao-console list` führt `agent:skill` als „START HERE“-Anleitung für KI-Agenten.
- Sieben Tage ab dem ersten Konsolenaufruf weist die Bridge mit einer Zeile auf sich hin: nach Cache-Befehlen wie `cache:clear`
  und nach SQL-Änderungen an Contao-Tabellen über die Contao-Konsole. So erreicht sie auch Agenten, die gewohnheitsmäßig per SQL
  arbeiten.
- Die Paketbeschreibung (`composer show mandrael/contao-agent-bridge`) nennt die Befehle für KI-Agenten; im Paketordner
  `vendor/mandrael/contao-agent-bridge/` liegt die Anleitung als `SKILL.md`.

Meist findet der Agent die Bridge über diese Stellen von selbst. Für einen dauerhaften Hinweis diese Zeile in die `CLAUDE.md` oder
`AGENTS.md` des Agenten eintragen:

```text
Contao: Inhalte nie per SQL ändern, sondern mit der Agent Bridge (vendor/bin/contao-console agent:skill).
```

## Funktionsumfang

- **Datensätze** wie Seiten, Artikel, Inhaltselemente, News, Events, Formulare und Module lesen, anlegen, ändern, verschieben,
  ein- und ausblenden und löschen. Die meisten Schreibbefehle zeigen mit `--dry-run` vorab, was sich ändern würde.
- **Wiederherstellen:** gelöschte Datensätze mit `agent:undo`, frühere Versionen mit `agent:version:restore`, Templates mit
  `agent:template:restore`.
- **Dateien:** Ordner anlegen, Dateien hochladen, verschieben und löschen, Metadaten bearbeiten, Verwendungen finden.
- **Templates** lesen, anlegen und ändern; **System-Log** lesen.

## Erweiterungen

Ist eine dieser Erweiterungen installiert, unterstützt die Bridge sie wie folgt:

| Erweiterung | Was die Bridge damit macht |
|---|---|
| Event Registration (`inspiredminds/contao-event-registration`) | Anmeldung an Events einrichten; Anmeldungen zählen, bestätigen und stornieren; anlegen lassen sich Anmeldungen nicht, weil die Erweiterung das auch im Backend nicht vorsieht (sie entstehen nur über das Anmeldeformular auf der Website); einzeln gelöschte Anmeldungen bringt `agent:undo` ab Contao 5.7 nicht zurück; `--dry-run` meldet vorab, ob E-Mails ausgelöst würden, etwa beim Nachrücken von der Warteliste |
| Notification Center 2 (`terminal42/notification_center`) | Benachrichtigungen, Nachrichten und Sprachen bearbeiten, Gateways nur lesen; `agent:nc:check` findet unbekannte Tokens und fehlende Angaben; versendet nichts |
| RockSolid Custom Elements (`madeyourday/contao-rocksolid-custom-elements`) | Felder eigener Elemente als JSON lesen und schreiben, geprüft gegen die Konfiguration des Elements |
| Leads (`terminal42/contao-leads`) | Formulareinsendungen nur lesen; Leads-Einstellungen am Formular, die zum Löschen von Einsendungen führen können, nur mit `--force` ändern |
| OpenGraph3 (`numero2/contao-opengraph3`) | OpenGraph-Angaben lesen und schreiben, nur mit den je Typ erlaubten Eigenschaften |
| Newsletter, Kommentare (`contao/newsletter-bundle`, `contao/comments-bundle`) | Verteiler, Newsletter und Kommentare bearbeiten; Newsletter-Abonnenten direkt nur lesen; Newsletter versendet die Bridge nie; Kommentare, deren Speichern Abonnenten benachrichtigen würde, nur mit `--force` |
| Confirm Member Email Change (`mandrael/contao-confirm-member-email-change`) | E-Mail-Adresse eines Mitglieds ändern, solange ein Bestätigungs- oder Widerrufslink offen ist, nur mit `--force`; ebenso jedes Speichern, das bei „E-Mail als Benutzername“ den Anmeldenamen ändert |
| Autolink (`mandrael/contao-autolink`) | Veröffentlichte Begriffe mit regulärem Ausdruck anlegen, ihren Ausdruck ändern, sie aktivieren oder mit `agent:undo` wiederherstellen nur mit `--force`; Änderungen werden erst nach Ablauf des Seiten-Caches sichtbar |
| MapLibre (`mandrael/contao-maplibre`) | Kartenstandorte bearbeiten; Seiten mit Karte nimmt die Bridge danach aus dem Cache |

Weitere Erweiterungen kommen nach und nach dazu, vor allem verbreitete mit stabiler Schnittstelle.
Wer für die eigene Website eine bestimmte Erweiterung braucht, kann sie als [Issue](https://github.com/mandrael/contao-agent-bridge/issues) melden.

## Wichtig zu wissen

- **Gelöschte oder überschriebene Dateien unter `files/` lassen sich nicht wiederherstellen.** Hat ein Mitglied einen
  Mitgliederordner oder Newsletter-Abos, verlangt das Löschen `--force`, weil `agent:undo` diese Daten nicht zurückbringt. Würde das
  Speichern eines Mitglieds seine Newsletter-Abos ändern (Contao tut das ohne Version), verlangt die Bridge ebenfalls `--force`.
- **E-Mails:** Änderungen können E-Mails auslösen, wie im Backend auch. Die Antwort des Befehls zählt sie, soweit sie über den
  Symfony Mailer laufen. Eine Freigabe durch den Benutzer holt die Bridge dafür nicht ein.
- **Geschützte Daten:** Passwörter, im Backend verborgene Felder und Felder, deren Name auf `token` endet, gibt die Bridge nicht
  aus. Backend-Benutzer und -Gruppen sowie interne Tabellen sind für Agenten gesperrt. Befehle für SQL-Abfragen,
  Shell oder PHP-Code bietet die Bridge nicht.
- **Datensicherung:** Die Bridge ersetzt keine Sicherung. Vor größeren Änderungen durch einen Agenten Datenbank und `files/`
  sichern. Die Nutzung erfolgt auf eigenes Risiko; die Lizenz schließt jede Gewährleistung aus.
- **Datenschutz:** Was der Agent liest, geht an den Anbieter seines KI-Modells, auch personenbezogene Daten wie Mitglieder,
  Anmeldungen oder Formulareinsendungen. Jeder Schreibbefehl steht mit dem Operator im System-Log. Über MCP merkt sich die Bridge
  die IP-Adresse eines Clients bis zu 15 Minuten für die Begrenzung von Fehlversuchen.
- **Version 0.x:** Bis Version 1.0 können sich Befehle, Optionen und Ausgaben auch in kleineren Versionssprüngen ändern; was sich
  ändert, steht im [CHANGELOG](https://github.com/mandrael/contao-agent-bridge/blob/main/CHANGELOG.md).
- Sicherheitslücken bitte nicht öffentlich melden, sondern wie in [SECURITY.md](https://github.com/mandrael/contao-agent-bridge/blob/main/SECURITY.md) beschrieben.

## Befehle

Optionen und Einzelheiten stehen in der [Referenz](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/referenz.md).

| Gruppe | Befehle |
|---|---|
| Einstieg | `agent:skill`, `agent:describe`, `agent:inventory` |
| Lesen | `agent:content:list`, `agent:page:anchors`, `agent:event:search`, `agent:record:get`, `agent:record:list`, `agent:log:list` |
| Datensätze bearbeiten | `agent:record:create`, `agent:record:update`, `agent:record:move`, `agent:record:visibility`, `agent:record:delete` |
| Wiederherstellen | `agent:undo`, `agent:version:list`, `agent:version:restore` |
| Dateien | `agent:file:list`, `agent:file:get`, `agent:file:usages`, `agent:file:mkdir`, `agent:file:upload`, `agent:file:meta`, `agent:file:move`, `agent:file:delete` |
| Templates | `agent:template:list`, `agent:template:get`, `agent:template:create`, `agent:template:put`, `agent:template:restore` |
| Erweiterungen | `agent:booking:list`, `agent:nc:show`, `agent:nc:check` |
| MCP-Verwaltung | `agent:mcp:token`, `agent:mcp:oauth` |

## MCP über HTTPS (experimentell)

Für KI-Clients ohne SSH-Zugang stellt die Bridge einen Teil der Befehle als MCP-Werkzeuge über HTTPS bereit (MCP: Model Context
Protocol). Getestet ist das mit Claude Code und Codex; Schnittstelle und Parameter können sich noch ändern.

**Einrichtung:** Der Zugang ist standardmäßig aus. Eingerichtet wird er einmal mit Datei- und Konsolenzugriff, etwa durch die
Agentur oder den Hoster: in `config/config.yaml` einschalten (`agent_bridge.mcp.enabled: true` und weitere Angaben laut Referenz),
einen Operator einem Administrator zuordnen und den Cache leeren. Der Client meldet sich dann mit einem festen Zugangsschlüssel an
(auf der Konsole mit `agent:mcp:token create` erzeugt). Alternativ geht es per OAuth, das zusätzlich eingeschaltet werden muss:
Dann meldet sich der zugeordnete Administrator über den normalen Contao-Backend-Login an und gibt den Zugang einmal frei.

**Über MCP verfügbar:** Lesen und Erkunden, Datensätze bearbeiten, Wiederherstellen, Dateien (ohne Hochladen), Templates lesen,
Event Registration und Notification Center. `--force` und `--publish` stehen nur bereit, wenn sie eigens freigeschaltet
sind.

**Derzeit nicht über MCP:** Dateien hochladen, Templates anlegen, ändern und zurücksetzen, `agent:content:list`. **Bewusst nie:** die Verwaltung
der Zugangsschlüssel und OAuth-Freigaben selbst (`agent:mcp:token`, `agent:mcp:oauth`).

Einrichtung im Detail, Schlüssel, OAuth und Sicherheitsgrenzen: [Referenz](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/referenz.md#mcp-über-https-experimentell).

## Dokumentation

- [Referenz](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/referenz.md): alle Befehle, Optionen und die Einrichtung von MCP
- [SKILL.md](https://github.com/mandrael/contao-agent-bridge/blob/main/SKILL.md): Anleitung für Agenten, auch über `agent:skill`
- [Möglichkeiten](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/abdeckung.tsv) und [Grenzen](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md) der Agent Bridge
- [CHANGELOG.md](https://github.com/mandrael/contao-agent-bridge/blob/main/CHANGELOG.md): Änderungen je Version

## Deinstallation

1. Die Einträge `agent_bridge.*` aus `config/config.yaml` entfernen.
2. Das Paket im Contao Manager oder per Composer entfernen: `composer remove mandrael/contao-agent-bridge`
3. Die Tabellen `tl_agent_bridge_token`, `tl_agent_bridge_oauth` und `tl_agent_bridge_oauth_token` entfernt
   `vendor/bin/contao-console contao:migrate --with-deletes`. Vorher mit `--dry-run` prüfen, was der Befehl sonst noch löschen würde.
4. Den Ordner `var/agent-bridge/` löschen (Template-Sicherungen und interne Marken).
5. Die Einstellung „Templates schreiben erlaubt bis“ bleibt als `agentBridgeTemplatesUntil` in `system/config/localconfig.php`
   stehen und kann dort gelöscht werden.

## Lizenz

Entwickelt von Michael Gasperl mit Unterstützung von KI-Agenten. Jede Version wird vor der Veröffentlichung gegen Contao 5.3
und 5.7 getestet (rund 340 Unit- und 250 Integrationstests sowie eine Abdeckungsmatrix mit rund 4.700 Fällen) und von mehreren
KI-Modellen auf Fehler und Sicherheitslücken geprüft.

LGPL-3.0-or-later, siehe [LICENSE](https://github.com/mandrael/contao-agent-bridge/blob/main/LICENSE). Fehler und Wünsche bitte als [Issue](https://github.com/mandrael/contao-agent-bridge/issues) melden.
