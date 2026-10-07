**Deutsch** · [English](README.en.md)

# Agent Bridge for Contao

Konsolenbefehle für Contao, über die KI-Agenten (Claude Code, Codex per SSH) Inhalte **sicher lesen und
schreiben**: über Contao selbst statt per rohem SQL, mit Versionierung, Backend-Protokoll,
DCA-Prüfungen und Callbacks. Jede Antwort ist JSON.

**Status: vor der ersten Version.** Lesen, Erkunden, Ändern, Anlegen, Verschieben, Löschen mit Rücknahme und
Versionen, Dateien (finden, Verwendung, Ordner, Upload, Metadaten, verschieben, löschen) sowie Fachbefehle sind fertig und an
der Contao-Demo 5.3 und 5.7 geprüft (`docs/abdeckung.tsv`, Grenzen in `docs/grenzen.md`). Anmeldungen (`inspiredminds/contao-event-registration`), das Notification Center (Tabellen, `nc:show`, `nc:check`, Löschschutz)
und die RSCE-Schreibsperre sind in der Matrix abgedeckt; RSCE-Elemente sind erkundbar (`describe --type=rsce_*`), lesbar und schreibbar (R1/R2, Integrationstests, Matrix). Templates (`template:*`-Befehle, mit Schreibschalter), Mitglieder, eigene Bundles, OpenGraph und Formulareinsendungen sind fertig und in der Matrix abgedeckt. Als Nächstes folgen Themes, weitere Module und ein MCP-Zugang als eigenes Paket.
Privates Repository (`mandrael/contao-agent-bridge`); keine Veröffentlichung und keine Packagist-Anmeldung
ohne ausdrücklichen Auftrag.

---

## Ziele

- **Zielversionen:** Contao 5.3 und 5.7 (LTS).
- **Lesen:** Termine nach Ort/Kalender/Zeitraum, Inhaltselemente einer Seite mit Textauszug, Ankerziele.
- **Schreiben über Contao:** Inhaltselemente ein-/ausblenden, serialisierte Felder (`headline`, `cssID`)
  korrekt schreiben, Elemente an einer Position einsortieren, Datensätze in Bundle-Tabellen pflegen.
- **Sicherheitsnetz:** Versionen und Rücknahme wie im Backend, gezielte Invalidierung des HTTP-Caches,
  Probelauf (`--dry-run`) und Schutz vor verlorenen Änderungen (`--if-match`).
- **Kein SQL-/Shell-/PHP-Endpunkt** und kein ungeprüftes Mass-Assignment der DCA-Felder.

## Verhältnis zu anderen Projekten

- **`contao-mcp`** (privat, `mandrael/contao-mcp`): Vorläufer mit Recherche, Roadmap und Staging-Infrastruktur
  für einen MCP-Server. Es gibt dort keinen Contao-Code. `contao-agent-bridge` übernimmt die Grundsätze
  (Schreibvertrag, Rücknahme) und beginnt mit
  Konsolenbefehlen über SSH; ein MCP-Zugang folgt als eigenes Paket auf demselben Kern. `contao-mcp` bleibt unverändert.

## Befehle

| Befehl | Zweck |
|---|---|
| `agent:content:list --page=<id\|alias> [--excerpt=200]` | Inhaltselemente einer Seite je Artikel mit Textauszug (nur lesend) |
| `agent:record:update <table> <id> [--publish] [--force] [--if-match=<fingerprint>] --operator=<label> [--dry-run]` | Datensatz über den Speicherweg des Backends ändern, Werte als JSON über stdin |
| `agent:record:create <table> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] [--publish] [--force] --operator=<label> [--dry-run]` | Datensatz anlegen und sofort speichern (wie „Neu“ und „Speichern“ im Backend), Werte als JSON über stdin |
| `agent:record:move <table> <id> --into=<pid>\|--after=<id>\|--before=<id> [--ptable=] [--publish] [--if-match=<fingerprint>] --operator=<label>` | Datensatz verschieben (wie „Ausschneiden“ und „Einfügen“) |
| `agent:record:visibility <table> <id> --show\|--hide [--publish] [--force] [--if-match=<fingerprint>] --operator=<label> [--dry-run]` | Datensatz ein- oder ausblenden, mit Version |
| `agent:record:delete <table> <id> [--force] [--if-match=<fingerprint>] --operator=<label> [--dry-run]` | Datensatz löschen, wiederherstellbar über `undo_id`; `cascade` nennt je Tabelle die Zahl der mitgelöschten Zeilen (z. B. Anmeldungen eines Termins), `--dry-run` zeigt sie, rollt die Datenbank zurück und ruft keine `ondelete_callback` auf (Cache-Tags werden trotzdem invalidiert); eine verwendete Benachrichtigung (`tl_nc_notification`) nur mit `--force` (sonst Exit 4 mit Anzahl je Tabelle, auch im Probelauf) |
| `agent:undo <undo-id> [--publish] [--force] --operator=<label>` | Gelöschten Datensatz mit Original-ID wiederherstellen (wie „Wiederherstellen“); enthält der Undo-Eintrag Spalten, die es nicht mehr gibt, Exit 4 (Contao verwürfe ihre Werte und den Eintrag), `--force` nimmt den Verlust an und nennt `dropped_fields` |
| `agent:version:list <table> <id>` | Gespeicherte Versionen eines Datensatzes (nur lesend) |
| `agent:version:restore <table> <id> <version> [--publish] [--force] --operator=<label> [--dry-run]` | Version wiederherstellen (wie das Versionsmenü im Backend); nennt vorab `dropped_fields` (Spalten der Version, die es nicht mehr gibt), `reset_fields` (heutige Werte, die geleert würden: später ergänzte Spalten, eindeutige Felder mit inzwischen vergebenem Versionswert) und `skipped_fields` (nicht versioniert oder eindeutiges Feld schon leer); `reset_fields` nicht leer → Exit 4, `--force` stellt trotzdem her |
| `agent:describe --types --operator=<label>` | Inhaltselement-, Modul- und Formularfeldtypen, die der Benutzer verwenden darf (nur lesend) |
| `agent:describe <table> [--type=<palette>] [--ptable=] --operator=<label>` | Paletten einer Tabelle bzw. Felder einer Palette mit JSON-Format, Pflicht, Optionen und Subpaletten (nur lesend); `writable: false` bei Feldern, die Contao nicht speichert (`readonly`, `disabled`, Passwort, Widgets ohne Übermittlung wie `dcaWizard`), mit `reason` `secret` (Name auf `token`) oder `unsupported_widget` (MultiColumnWizard, Widget ohne Klasse) bei Feldern, die Agenten nie schreiben; `properties` bei `og_properties` (erlaubte Properties je `og_type`) |
| `agent:record:get <table> <id> [--palette --operator=<label>]` | Datensatz mit Fingerabdruck im Format, das create/update annehmen; `--palette` die bearbeitbaren Felder der aktiven Palette ohne Widgets, die nichts übermitteln (dcaWizard), dazu `not_in_payload`, `not_in_payload_empty` (leerer Text) und `not_in_payload_count` (gespeicherte Felder und Spalten außerhalb der Nutzlast, die eine Kopie nicht übernimmt; verborgene Felder nie), `do_not_copy` (`doNotCopy`- und `fallback`-Felder, die „Duplizieren“ zurücksetzt) und `locked_fields` (Felder der Palette, die Agenten nicht schreiben können; nicht in der Nutzlast) (nur lesend) |
| `agent:record:list <table> [--where=feld=wert]… [--fields=a,b] [--limit=100]` | Datensätze mit Gleichheitsfiltern (nur lesend) |
| `agent:file:list <ordner> [--deep] [--name=] [--ext=] [--type=file\|folder] [--limit=100] [--operator=<label>]` | Ordnerinhalt unter `files/` oder Suche in allen Unterordnern, mit UUID, Größe und Änderungszeit (nur lesend) |
| `agent:file:get <pfad\|uuid> [--operator=<label>]` | Datei oder Ordner mit UUID, Größe, Maßen, Hash, Metadaten je Sprache, öffentlich ja/nein, URL und Fingerabdruck (nur lesend) |
| `agent:file:usages <pfad\|uuid> [--operator=<label>]` | Wo die Datei verwendet wird: direkt, über Nachfahren und indirekt über Ordner; Freitext-Treffer getrennt als `hints` (nur lesend) |
| `agent:file:mkdir <pfad> [--public] --operator=<label> [--dry-run]` | Ordner unter `files/` anlegen, auch verschachtelt; `--public` macht den neuen (tiefsten) Ordner öffentlich, unter einem öffentlichen Ordner ist er es ohnehin |
| `agent:file:upload <ordner> <name> [--overwrite] --operator=<label> [--dry-run]` | Datei aus stdin (rohe Bytes, `< datei.jpg`) in einen vorhandenen Ordner hochladen wie im Backend (Name bereinigt, `uploadTypes`, `maxFileSize`, SVG bereinigt, große Bilder nach `imageWidth`/`imageHeight` verkleinert, Hooks wie Bildkompression); aktive Inhalte (`html`, `js`, `php` …, auch `x.php.jpg`) immer gesperrt; vorhandenes Ziel nur mit `--overwrite` (UUID bleibt, alter Inhalt ist weg, Verwender werden aus dem Cache genommen); Antwort mit Größe vorher/nachher, Maßen, `compressed` und Hook-Meldungen als `warnings`; mit aktivem proper-filenames nur Namen, die die Erweiterung nicht ändern würde (sonst Exit 2 mit Vorschlag in `fields.name`) |
| `agent:file:meta <pfad\|uuid> --operator=<label> [--if-match=] [--dry-run]` | Metadaten je Sprache (`{"meta": {"de": {"alt": "…"}}}`, `null` entfernt eine Sprache) und Bildausschnitt (`importantPart*`) als JSON über stdin; andere Sprachen bleiben erhalten, mit Version |
| `agent:file:move <von> <nach> --operator=<label> [--dry-run]` | Datei oder Ordner verschieben und umbenennen (wie „Ausschneiden“ und „Umbenennen“), UUID bleibt (auch aller Nachfahren); nicht aus oder in `.nosync`-Ordner, nicht nur Groß-/Kleinschreibung; lehnt ab, wenn `tl_files` nicht zur Platte passt |
| `agent:file:delete <pfad\|uuid> [--recursive] [--force] --operator=<label> [--dry-run]` | Endgültig löschen wie im Backend (kein Undo); verweigert, solange Datei oder Inhalt verwendet werden, auch über einen Ordner wie bei Galerie und Downloads (ohne `--force`); Ordner mit Inhalt nur mit `--recursive` |
| `agent:event:search [--calendar=<ids>] [--place=<text>] [--from=JJJJ-MM-TT] [--to=JJJJ-MM-TT] [--published] [--with-content] [--limit=100]` | Veranstaltungen nach Kalender, Ort (Ort oder Adresse) und Zeitraum, wiederkehrende Termine aufgelöst wie im Frontend (nur lesend) |
| `agent:page:anchors <id\|alias>` | Sprungmarken einer Seite (Artikel, Inhaltselemente mit CSS-ID) mit fertigem Link `{{link_url::<id>}}#<anker>`, doppelte IDs gemeldet (nur lesend) |
| `agent:log:list [--operator=] [--action=] [--source=BE\|FE] [--since=JJJJ-MM-TT] [--search=] [--limit=50]` | Systemprotokoll, neueste zuerst, Tokens in URLs sowie E-Mail- und IP-Adressen geschwärzt (nur lesend) |
| `agent:booking:list <termin-id> [--with-data] [--limit=100]` | Anmeldungen eines Termins (nur mit `inspiredminds/contao-event-registration`): Zahlen der Erweiterung (belegt, wartend, storniert, frei, voll), Fristen, `pending_advancement` (wer beim nächsten Speichern einer Anmeldung oder Cronlauf von der Warteliste nachrückt, mit Mail); Formulardaten nur mit `--with-data`, der Storno-Schlüssel `uuid` nie (nur lesend) |
| `agent:nc:show <id> [--with-text] --operator=<label>` | Benachrichtigung (nur mit `terminal42/notification_center`) mit Nachrichten, Gateway, Sprachen (ohne Text, mit `--with-text` alle Felder), Verwendern (Formulare, Module, Termine; aus Modulen ohne Recht nur Anzahlen) und Tokens je Feldkontext, bei Formularen mit `form_<feld>` (nur lesend) |
| `agent:nc:check [<id>] --operator=<label>` | Prüft ohne Versand: Tokens `unknown_token`/`unverified_token`, Nachricht ausgeblendet, ohne Sprache, Fallback oder Gateway, Sprache ohne Empfänger, keine aktive Nachricht, Typ passt nicht zum Verwender, hängende Verweise; Exit 0 auch mit Befunden (nur lesend) |
| `agent:template:list --operator=<label>` | Templates unter `templates/` (nur `.html5` und `.html.twig`) mit Typ, SHA-256, Größe, ob sie ein Kern-Template überschreiben, und ob sie je beschreibbar wären (nicht: `templates/bundles/`, `be_*`, `backend/`); dazu der Schalterstand; nur Admin-Operatoren (nur lesend) |
| `agent:template:get <pfad> [--with-core] --operator=<label>` | Inhalt und SHA-256 eines Templates unter `templates/` und das Kern-Template, das es überschreibt (Pfad und Herkunft, mit `--with-core` auch dessen Inhalt); nur Admin-Operatoren, kein `..`, kein Symlink (nur lesend) |
| `agent:template:create <pfad> --from=<name> [--dry-run] --operator=<label>` | Legt ein neues Template unter `templates/` an (Inhalt roh über stdin, sonst Kopie der Kern-Vorlage `--from`); nur in vorhandenen Ordnern, `.html5` in `templates/` oder einem Theme-Ordner, Twig vor Contao 5.7 nur ohne aktives APCu; danach Template-Hierarchie, Twig- und HTTP-Cache neu; Rückweg `template:restore` entfernt die Datei; nur Admin-Operatoren bei offenem Schalter |
| `agent:template:put <pfad> --expect-sha256=<sha> [--dry-run] --operator=<label>` | Ersetzt ein vorhandenes Template unter `templates/` (Inhalt roh über stdin); nur Admin-Operatoren bei offenem Schalter; Lint (kein Sicherheitsfilter), Sicherung, atomarer Austausch, Twig- und HTTP-Cache geleert; `--dry-run` zeigt Diff und Lint |
| `agent:template:restore <kennung> --operator=<label>` | Stellt den Stand vor einem `template:put` byte-gleich her (Kennung aus dessen Antwort), nur wenn die Datei noch so ist, wie die Bridge sie geschrieben hat; nur Admin-Operatoren bei offenem Schalter |
| `agent:inventory` | Bausteine der Installation als JSON: Inhaltselemente, Module, Formularfelder, Backend-Module, Seitentypen, Hooks, DCA aller Tabellen mit Callbacks (nur lesend) |
| `agent:mcp:token create --operator=<label> [--expires=JJJJ-MM-TT]`<br>`agent:mcp:token list`<br>`agent:mcp:token revoke <id>` | Zugangsschlüssel für den MCP-Endpunkt (HTTPS, Schalter `agent_bridge.mcp.enabled`): `create` gibt den Schlüssel genau einmal aus (gespeichert wird nur der Hash, Standard 90 Tage gültig, nur für Operatoren mit Administrator-Benutzer), `revoke` wirkt sofort; nie als MCP-Werkzeug |
| `agent:skill [--lang=de\|en] [--format=text\|json] [--snippet]` | „START HERE“: Anleitung für Agenten (`SKILL.md`) der installierten Version als Klartext mit Kopfzeile (Bundle- und Contao-Version); `--format=json` im üblichen Umschlag; `--snippet` gibt stattdessen einen Absatz für die `CLAUDE.md`/`AGENTS.md` des Agenten aus (Projektpfad, PHP-Binary, nur Operator-Etiketten); ohne Pfad-Argument, aus dem Paketverzeichnis (nur lesend) |

Positionen: `--into` hängt ans Ende der Kinder von `<pid>` an, `--after` setzt hinter, `--before` vor das Geschwister.
Tabellen ohne Elterndatensatz (z. B. `tl_member`, `tl_theme`, `tl_form`) legen ohne Positionsangabe an; Bäume (`tl_page`,
`tl_node`) ohne Position als neue Wurzel am Ende, nur wo das Backend „Einfügen in die Wurzel“ anbietet.
`--ptable` nennt die Elterntabelle bei dynamischen Eltern (`tl_content`: Standard `tl_article`, sonst z. B. `tl_news`).
`--if-match=<fingerprint>` (update, visibility, move, delete) bricht mit Konflikt ab, wenn der Datensatz seit dem
Lesen geändert wurde; den Fingerabdruck liefert jede Schreibantwort. Schreibbefehle laufen je Aufruf in einer Transaktion.
Contao 5.7: Speichern in Tabellen mit virtuellen Feldern verwirft gespeicherte JSON-Schlüssel ohne Felddefinition (z. B. nach
Entfernen einer Erweiterung); die Bridge lehnt das mit Exit 4 ab, `--force` (update, visibility, create) nimmt es an und nennt
`dropped_fields`. An `tl_member` nimmt `--force` zugleich Newsletter-Änderungen, offene E-Mail-Wechsel und einen geänderten
Anmeldenamen an, an `tl_autolink` Regex-Begriffe (siehe „Eigene Bundles“).

Lesebefehle und Schreibantworten geben nie Passwörter, vom Backend verborgene Felder (z. B. 2FA-Geheimnis), Felder mit Namen auf
`token` (auch in Formulardaten und RSCE als `[redacted]`) oder interne Spalten ohne Eingabefeld (Tokens, Protokoll-URLs) aus;
Token-Felder und Felder mit MultiColumnWizard schreiben Agenten nie (Exit 3); Fehler über doppelte Werte nennen nie den Wert; `tl_user`, `tl_user_group`, `tl_undo`, `tl_version`, `tl_opt_in` und
`tl_preview_link` (Vorschau-Links) sind für Agenten gesperrt. Abdeckung und Grenzen: [docs/abdeckung.tsv](docs/abdeckung.tsv), [docs/grenzen.md](docs/grenzen.md).

Dateien: Pfade sind relativ zum Projekt und liegen genau unter `files/` (kein `..`, kein Symlink, kein `filesX/`); ohne
`--operator` liest der Befehl ohne Benutzerkontext, mit Operator gelten Modul `files` und Filemounts des Backend-Benutzers.
Datei-Felder (`singleSRC`, `multiSRC` …) nehmen in `record:create` und `record:update` UUID oder Pfad `files/…`; eine
unbekannte Datei liefert Exit 2 mit dem Feldnamen. `record:list --where=singleSRC=<uuid>` filtert auf UUID-Spalten.
Schreibende Dateibefehle ändern die Platte und `tl_files` ohne gemeinsame Transaktion und lesen das Ergebnis nach (Abweichung:
Exit 1 `inconsistent`); `file:delete` ist endgültig (kein Undo) und verweigert verwendete Dateien ohne `--force`; Upload nur
über stdin, aktive Inhalte (`html`, `js`, `php` …) immer gesperrt. Grenzen: [docs/grenzen.md](docs/grenzen.md). Agenten holen sich die
zur Version passende Anleitung mit `agent:skill`.

Antwort immer JSON in einer Zeile: `{"status":"ok",...}` oder `{"status":"error","code":"...","error":"...","fields":{...}}`.
Exit-Codes: 0 ok, 1 intern, 2 Eingabe oder Validierung, 3 verweigert, 4 Konflikt (wiederholen).
Schreibantworten (`create`, `update`, `visibility`, auch `--dry-run`) nennen unter `warnings` Hinweise zu einem wie im Backend
gespeicherten Datensatz (Status ok): `contao_messages` (Fehlermeldungen, die Contao oder eine Erweiterung beim Speichern für die
Folgeseite hinterlegt, z. B. fehlgeschlagenes Geocoding) und `emptied_fields` (gesendete, nicht leere Felder, die danach leer
sind, z. B. ein unbekannter Icon-Schlüssel). Ohne Hinweise fehlt `warnings`. Meldungen aus `onsubmit_callback`s (z. B. Geocoding)
kennt nur der echte Lauf; im Probelauf laufen diese Callbacks nicht.
Schreibbefehle melden zusätzlich die Mails, die der Vorgang ausgelöst hat, etwa eine Nachrück-Benachrichtigung der
Warteliste (nur Anzahlen): `mails_triggered` (Summe), davon `mails_queued` (an den Messenger übergeben) und `mails_sent`
(direkt an den Transport übergeben). Gezählt werden Versuche vor dem Versand; ob die Zustellung gelingt, zeigt die Zahl nicht.
Maßgeblich ist `mails_triggered > 0`. Erfasst wird nur, was über den Symfony Mailer läuft (Notification Center 2 mit dem
Gateway „mailer“); eigene Gateways oder Transporte ohne Event-Dispatcher sieht der Zähler nicht. Mit `--dry-run` geht keine
über den Symfony Mailer versandte Mail hinaus; für Anmeldungen (`tl_event_registration`) läuft der Probelauf samt
`onsubmit_callback` und zeigt so die Mail, die das echte Speichern auslösen würde.

Anmeldungen (Booking, nur mit `inspiredminds/contao-event-registration`): Anmeldung am Termin einrichten (`reg_*` mit `reg_enable`
und `reg_form` in einer Nutzlast per `record:update tl_calendar_events`), Anmeldungen mit `agent:booking:list` zählen, über
`record:update tl_event_registration` bestätigen (`confirmed`) und stornieren (`cancelled`, vorher `--dry-run`: `mails_triggered`
zeigt die Nachrück-Mail). Anlegen und Export gibt es nicht; `waiting` und `form_data` sind nicht schreibbar. Wer von der Warteliste nachrückt,
bestimmt die Erweiterung: sofort beim Speichern einer Anmeldung, nach Änderungen an `reg_*` und nach dem Löschen erst der stündliche
Cronjob (nur anstehende Termine); `booking:list` zeigt es als `pending_advancement`. Einen Termin zu löschen löscht seine
Anmeldungen mit (`agent:undo` stellt sie wieder her). Details und Belege: [docs/grenzen.md](docs/grenzen.md).

Benachrichtigungen (Notification Center 2, nur mit `terminal42/notification_center`): Pflege über `record:*` (`tl_nc_notification` →
`tl_nc_message` → `tl_nc_language`), vorher `agent:nc:show`, nach jeder Textänderung `agent:nc:check <id>`. Speichern verschickt
keine Mail, wirkt aber sofort auf den nächsten echten Versand. Gateways (`tl_nc_gateway`) sind nur lesbar (Schreiben Exit 3).
Eine verwendete Benachrichtigung löscht `record:delete` nicht (Exit 4 mit den Verwendern); `--force` erst nach `agent:nc:show`,
`agent:undo` stellt sie samt Nachrichten und Sprachen wieder her.
`fallback: true` an einer Sprache nimmt der bisherigen Fallback-Sprache den Fallback ohne Version; die Antwort nennt sie in
`side_effects`. Einen Sende- oder Vorschaubefehl gibt es nicht.

RockSolid Custom Elements (`madeyourday/contao-rocksolid-custom-elements` 2.5): `describe --type=rsce_<name>` zeigt Standardfelder
und das Schema von `rsce_data` (Feldarten, Pflicht, Standard, Optionen, Listen mit `maxItems`, `dependsOn`, Dateifelder) samt
Beispielobjekt. `record:get` gibt `rsce_data` von Elementen und
Modulen vom Typ `rsce_*` als Objekt aus (alle Felder der Konfiguration, Listen als Arrays, Dateien mit UUID und Pfad).
`record:update` und `record:create` nehmen dieses Objekt an: einzelne Felder werden mit dem gespeicherten Stand zusammengeführt,
Listen ganz ersetzt (jeder Eintrag vollständig, sonst Exit 2), `maxItems` und unbekannte Schlüssel → Exit 2. Felder hinter nicht
erfülltem `dependsOn` speichert RSCE nicht; die Antwort nennt sie (auch mit `--dry-run`) unter `dropped`. Gesperrt bleiben
`rsce_data` als Text, `rsce_field_*` direkt, Typwechsel auf, weg von oder zwischen `rsce_*` und Typen ohne Konfigurationsdatei
(Exit 2). Andere Felder, Sichtbarkeit, Verschieben, Löschen mit `agent:undo` und `agent:version:restore` lassen `rsce_data` unverändert.

Beispiel: `echo '{"rsce_data":{"buttonLabel":"Jetzt buchen"}}' | vendor/bin/contao-console agent:record:update tl_content 42 --operator=claude --dry-run`

Beispiel: `echo '{"headline":{"value":"Neu","unit":"h2"}}' | vendor/bin/contao-console agent:record:update tl_content 42 --operator=claude`

**Mitglieder und Member Directory** (`mandrael/contao-member-directory`, optional): Was eine Person veröffentlicht oder einen
Zugang freigibt (`dirPublish`, `disable`, `start`, `stop`, `groups`, `dirAccessSetup`, `login`, neue oder verschobene Standorte,
`--show`, `undo` und `version:restore` veröffentlichter Stände), geht nur mit `--publish` (sonst Exit 2); Zurücknehmen geht immer.
Anträge (`dirApplication`) entscheidet nur das Backend. `record:delete tl_member` mit Mitgliederordner oder Newsletter-Abos
verlangt `--force` (sonst Exit 4 mit Dateien, Bytes und Abos), weil `agent:undo` diese Daten nicht zurückbringt. Unabhängig vom
Bundle: Würde das Speichern eines Mitglieds Newsletter-Abos ändern (Contao tut das per SQL ohne Version), Exit 4 ohne `--force`.
Jede Antwort zählt externe HTTP-Anfragen (`http_requests`); ein Probelauf sendet nie eine (sonst Exit 2 `dry_run_network`).
Mit `mandrael/contao-confirm-member-email-change`: Eine E-Mail-Änderung, solange ein Bestätigungslink oder ein Widerrufslink zur
alten Adresse offen ist, verlangt `--force` (sonst Exit 4: der Link schriebe die Adresse später zurück). Mit dem Schalter
„E-Mail als Benutzername“ setzt das Bundle bei jedem Speichern den Anmeldenamen; ändert er sich, Exit 4 ohne `--force` (die
Antwort nennt dann `side_effects.username_changed`, den neuen Namen nur in `changed`), der Probelauf vorab
`side_effects.username_may_change`.

**Eigene Bundles** (`mandrael/contao-autolink`, `contao-maplibre`, `contao-event-tags`, optional): Ein `tl_autolink`-Begriff mit
`regex` braucht ein Muster, das kompiliert und nicht schon an leerem Text scheitert (sonst Exit 2 am Feld `tag`), und `--force`
(sonst Exit 3), sobald sich `regex` oder `tag` ändern, auch beim Anlegen, im Probelauf und bei `agent:undo`. Nach jedem wirksamen Schreiben eines Kartenstandorts (`tl_maplibre_location`) nimmt die Bridge
alle Seiten mit Karte aus dem HTTP-Cache; Änderungen an autolink-Begriffen bleiben bis zum Cache-Ablauf unsichtbar (das Bundle
setzt keine Cache-Tags). Ein Schlüssel-Wert-Assistent ohne Zeilen (`null` aus `record:get --palette`) wird als leere Liste gespeichert.

**OpenGraph und Formulareinsendungen** (`numero2/contao-opengraph3` 4.3/5.0, `terminal42/contao-leads` 3.2/3.3, optional):
`og_properties` liest und schreibt die Bridge als Liste `{property, value}`; `describe` nennt unter `properties` die erlaubten
Properties je `og_type`, alles andere ist Exit 2, ein `og_type`-Wechsel ohne passende Zeilen Exit 4. Einsendungen (`tl_lead`,
`tl_lead_data`, `tl_lead_export`) sind nur lesbar (Schreiben Exit 3); Werte von Passwortfeldern und Feldern auf `token` erscheinen
als `[redacted]`. Hochgeladene Dateien einer Einsendung zählen als Verwendung; `leadEnabled`, `leadMain`, `leadPeriod` und
`leadPurgeUploads` an `tl_form` ändern verlangt `--force` (sonst Exit 4), weil die Erweiterung danach Einsendungen löscht.

Schreibbefehle brauchen in der Contao-Installation eine Zuordnung Operator → Backend-Benutzer (`config/config.yaml`):

```yaml
parameters:
    agent_bridge.operators:
        claude: redaktion-agent
```

## Für fremde Agenten auffindbar machen

Nach `cache:clear`, `cache:warmup`, `fos:httpcache:clear`, `contao:automator`, `about` und nach schreibendem SQL
(`dbal:run-sql`, `doctrine:query:sql` auf `tl_…`-Tabellen) gibt die Bridge **eine Zeile auf stderr** aus, die auf `agent:*` und
`agent:skill` verweist (nur bei Exit 0, nie unter `-q`, nicht in Composer-Skripten; stdout und Exit-Code bleiben gleich).
Abschalten in `config/config.yaml`: `parameters: { agent_bridge.console_hint: false }`; das wirkt erst nach dem nächsten
Container-Neubau (zweimal `cache:clear`). **Cron und Wrapper:** Aufrufe mit `>/dev/null` erhalten die Zeile auf stderr (Cron-Mail
möglich), deshalb `-q` anhängen oder den Hinweis abschalten.

Den Absatz für die Anleitungsdatei des Agenten liefert `vendor/bin/contao-console agent:skill --snippet` (Eintragen in
`~/.claude/CLAUDE.md` oder `~/.codex/AGENTS.md` für Agenten auf dem Server, sonst in die Projektdatei des Agenten; die Bridge
schreibt diese Dateien nie). Grenzen: [docs/grenzen.md](docs/grenzen.md).

## Dokumentation

- [Inventar](docs/inventar/): Stand von Contao 5.3 und 5.7 als JSON je Tabelle, Callback-Risiken (`callback-risiken.tsv`),
  Vergleich `diff-5.3-5.7.txt`; erzeugt mit `tools/inventar.sh <DDEV-Instanz>` bzw. `tools/inventar.sh --diff 5.3 5.7`.
- [Bestand und Plan](docs/bestand-und-plan.md): Bestand von `contao-mcp` (lokal und auf dem Server),
  Anforderungsliste mit abgeleiteten Befehlen, offene Entscheidungen,
  Quellen.

## Lizenz

MIT, siehe [LICENSE](LICENSE).
