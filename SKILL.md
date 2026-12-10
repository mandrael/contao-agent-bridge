---
name: contao-agent-bridge
description: Contao 5.3/5.7 über die Konsolenbefehle agent:* lesen und schreiben (Inhalte, Seiten, News, Termine, Formulare, Module, Mitglieder, Dateien) – wie im Backend, mit Versionen, Wiederherstellung und Cache-Invalidierung. Verwenden, wenn ein Agent Inhalte einer Contao-Installation erkunden oder ändern soll.
---

# Contao über agent:* bedienen

Englische Fassung: [SKILL.en.md](SKILL.en.md). Befehlsübersicht: [Referenz](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/referenz.md). Diese Anleitung der installierten Version gibt
`vendor/bin/contao-console agent:skill [--lang=de|en]` aus (Kopfzeile mit Bundle- und Contao-Version). `agent:skill --snippet` gibt einen Absatz mit Projektpfad, PHP-Binary und Operator-Etiketten aus, den der Mensch in `CLAUDE.md`/`AGENTS.md` des Agenten einträgt.

## Grundregeln

- **Bridge fehlt oder Befehl fehlt: nicht ausweichen, melden.** Gibt `vendor/bin/contao-console list agent` keine `agent:*`-Befehle
  aus oder gibt es für die Aufgabe keinen Befehl, nicht per SQL, PHP-Skript, `curl` ins Backend oder durch Ändern von Dateien
  (`cp`, `mv`, `rm`, Schreiben in `files/`) umgehen. Das umgeht Rechte, Versionen, Protokoll und Cache. Melden, was fehlt, und den
  Menschen entscheiden lassen.
- Aufruf: `vendor/bin/contao-console agent:<befehl> …` im Contao-Verzeichnis (lokal oft `ddev exec contao-console …`).
  Alle Optionen: [Referenz](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/referenz.md) oder `agent:<befehl> --help`.
- Antwort immer **eine JSON-Zeile**: `{"status":"ok",…}` oder `{"status":"error","code":"…","error":"…","fields":{…}}`.
- Werte nur als **JSON-Objekt über stdin**, nie als Argument: `echo '{"text":"<p>Neu</p>"}' | … record:update tl_content 42 --operator=claude`.
- Schreibbefehle brauchen `--operator=<etikett>`; das Etikett ordnet die Installation einem Backend-Benutzer zu, dessen
  Rechte gelten. Nie SQL schreiben: kein Versionseintrag, kein Protokoll, keine Cache-Invalidierung, keine Callbacks.
- Einrichten nur im Auftrag des Benutzers: Nennt `agent:skill --snippet` keinen Operator, in `config/config.yaml` unter `parameters`
  `agent_bridge.operators: { <etikett>: <benutzername> }` eintragen (Etikett nur Kleinbuchstaben, Ziffern, Bindestriche; Benutzername
  genau wie im Backend, vom Benutzer genannt), vorhandene Einträge und Parameter unverändert lassen, danach `cache:clear`.
- Erst lesen, dann schreiben: `record:get` liefert einen `fingerprint`; beim Schreiben `--if-match=<fingerprint>` mitgeben.
- Unsicher? `--dry-run` validiert über den echten Speicherweg und speichert nichts. Vor jedem `record:delete` auf Tabellen mit Kindtabellen (Termin → Anmeldungen, Artikel → Elemente) erst `--dry-run`: `cascade` zeigt, was mitgelöscht würde.
- Nie parallel auf dieselbe Installation schreiben (Deadlocks, Exit 4). Seriell arbeiten, bei Exit 4 einmal wiederholen.
- `warnings` in einer Schreibantwort (Status ok, gespeichert wie im Backend) immer lesen und dem Menschen melden:
  `contao_messages` sind Fehlermeldungen, die das Backend nach dem Speichern zeigen würde (z. B. „Geocoding fehlgeschlagen“);
  `emptied_fields` nennt gesendete, nicht leere Felder, die danach leer sind (das Widget hat den Wert verworfen, z. B. ein
  unbekannter Icon-Schlüssel). Wert korrigieren oder nachfragen, nicht als erledigt melden. Ein Probelauf zeigt Meldungen aus
  `onsubmit_callback`s (z. B. Geocoding) nicht, weil diese dort nicht laufen.

## Exit-Codes und Fehlercodes

| Exit | Code | Bedeutung | Reaktion |
|---|---|---|---|
| 0 | – | ok | Ergebnis prüfen (`changed`, `version`) |
| 2 | `invalid_input` | Argument, Option oder JSON falsch | Aufruf korrigieren |
| 2 | `unknown_field` | Feld gibt es in der Tabelle nicht | `describe <table> --type=<typ>` lesen |
| 2 | `not_in_palette` | Feld liegt nicht in der aktiven Palette oder ist schreibgeschützt | Schalterfeld (z. B. `addImage`) mitsetzen oder `record:get --palette` nutzen |
| 2 | `validation` | Contao hat den Wert abgelehnt; `fields` nennt Feld und Meldung | Wert korrigieren |
| 2 | `not_found` | Datensatz, Seite oder Tabelle fehlt | ID prüfen |
| 3 | `denied` | Rechte des Backend-Benutzers, gesperrte Tabelle oder verborgenes Feld | nicht umgehen; Mensch fragen |
| 4 | `conflict` | Fingerabdruck veraltet, Eindeutigkeit verletzt, Deadlock; bei Dateien: Ziel vorhanden, Datei in Verwendung; Benachrichtigung in Verwendung; `undo`, `version:restore` oder Speichern würde gespeicherte Werte endgültig verwerfen | neu lesen, dann erneut schreiben; bei Dateien, Benachrichtigungen und Wiederherstellen siehe dort |
| 1 | `internal`, `callback_response`, `restore_failed` | Fehler in Contao oder einem Callback | Meldung weitergeben, nicht blind wiederholen |
| 2 | `dry_run_network` | Probelauf hätte eine Anfrage ins Netz gesendet (z. B. Geocoding) | ohne `--dry-run` ausführen, wenn der Auftrag es deckt |
| 1 | `inconsistent` | Dateioperation: Platte und `tl_files` weichen nach dem Schreiben ab; Mitglied löschen: Dateien des Mitgliederordners verloren, Datenbank zurückgerollt; `fields` nennt den vorgefundenen Zustand | nicht wiederholen; mit `file:get` und `file:list` nachprüfen, Zustand melden |

Bei Exit 2, 3 und 4 ist nichts gespeichert (bei Dateien: nichts geschrieben).

## Abläufe

**Erkunden.** `describe --types --operator=…` (erlaubte Typen) → `describe tl_content --type=text --operator=…`
(Felder, JSON-Format, Pflicht, Optionen) → `record:list tl_content --where=pid=12 --where=ptable=tl_article` →
`record:get tl_content 42`. `content:list --page=<alias>` zeigt eine Seite als Artikel mit Elementen. `inventory` liefert die
Bausteine der Installation (Elemente, Module, Hooks, DCA) als JSON; nur lesend.

**Text ändern.** `record:get tl_content 42` → Wert anpassen → `record:update tl_content 42 --if-match=<fingerprint>
--operator=…` mit nur den geänderten Feldern. Die Antwort nennt `changed` und die neue `version`.
Zeilenfelder (`rowWizard`, Contao 5.7): immer die ganze Liste schicken, jede Zeile mit jeder Spalte aus `describe` (`null`
für leer, wie `record:get` sie liefert); Datum und Zeit als Text im dort genannten Format (kein Zeitstempel). Andere Formen,
fehlende oder unbekannte Spalten, zu viele oder zu wenige Zeilen → Exit 2. Felder mit Datei- oder Seitenspalten: Exit 3.

**Neues Element.** Vorlage holen: `record:get tl_content <ähnliches> --palette --operator=…` liefert genau die
Nutzlast, die `record:create` annimmt. Anpassen, dann `record:create tl_content --after=<id> --operator=…`
(oder `--into=<artikel>`, `--before=<id>`; News-Inhalte mit `--ptable=tl_news`). Schalterfelder (z. B. `addImage`)
in derselben Nutzlast setzen, sonst `not_in_palette`. Für eine **Kopie** die Listen lesen: `not_in_payload` nennt
gespeicherte Felder und Spalten außerhalb der Nutzlast (inaktive Subpalette, kein Feldrecht, Spalte ohne Felddefinition) mit
Wert, `not_in_payload_empty` solche mit leerem Text, `not_in_payload_count` die Summe; die Kopie bekommt dort den Standard, nicht
den Wert des Originals. `do_not_copy` nennt Felder, die „Duplizieren“ im Backend zurücksetzt (z. B. `published`, `alias`); die Kopie
übernimmt sie, also bewusst setzen (`"published":false`, `"alias":""`). `locked_fields` nennt Felder der Palette, die kein Agent
schreiben kann (mehrspaltige Eingabe wie MultiColumnWizard, Widget ohne Klasse); sie fehlen in der Nutzlast, die Kopie bekommt
den Standardwert. Den Wert des Originals überträgt nur ein Mensch im Backend.

**Verschieben, ein-/ausblenden.** `record:move <table> <id> --before=<id>`; `record:visibility <table> <id> --hide`.

**Rückgängig.** Löschen liefert `undo_id` → `undo <undo_id>` stellt mit Original-ID wieder her. Ältere Stände:
`version:list <table> <id>` → `version:restore <table> <id> <version> --dry-run` → ohne `--dry-run`. Was dabei verloren geht:
- `undo`: Spalten des Undo-Eintrags, die es nicht mehr gibt (Erweiterung entfernt), verwirft Contao und löscht danach den
  Undo-Eintrag. Die Bridge lehnt vorher ab: Exit 4, `fields` nennt `tabelle.spalte`, der Eintrag bleibt.
- `version:restore`: `dropped_fields` (Spalten der Version, die es nicht mehr gibt; bleiben in der Version), `reset_fields`
  (heutige Werte, die auf leer gesetzt würden: später ergänzte Spalten und eindeutige Felder, deren Versionswert inzwischen ein
  anderer Datensatz hat; der Restore sichert den heutigen Stand nicht als Version), `skipped_fields` (bleiben stehen: nicht versioniert,
  Passwörter, 2FA-Daten, Felder auf `token`, Spalten ohne Felddefinition, oder eindeutiges Feld, das schon leer ist). Sind `reset_fields` nicht leer: Exit 4, nichts geändert.
- Speichern (Contao 5.7, Tabellen mit virtuellen Feldern): gespeicherte JSON-Schlüssel ohne Felddefinition gingen verloren: Exit 4.
- In allen drei Fällen `--force` nur, wenn der Mensch den Verlust ausdrücklich annimmt; die Antwort nennt dann `dropped_fields`
  bzw. `reset_fields`. `--force` heißt hier nur „diesen Verlust annehmen“; an `record:update`/`create`/`visibility` von
  Mitgliedern nimmt es zugleich Newsletter-Änderungen, offene E-Mail-Wechsel und einen geänderten Anmeldenamen an, an
  `tl_autolink` Regex-Begriffe (siehe „Eigene Bundles“). Bei `undo` und `version:restore` ersetzt es nie `--publish`.

**Nach Installation oder Aktualisierung einer Erweiterung** `describe` neu lesen; Nutzlasten früherer Läufe nicht wiederverwenden
(Felder können verschoben, ersetzt, entfernt oder Pflicht sein). `record:update` prüft nur die gesendeten Felder: ein neues
Pflichtfeld fällt erst auf, wenn es gesendet wird. Datensätze deshalb mit `record:get --palette` prüfen und leere Pflichtfelder
(`describe`: `mandatory`) füllen.

**Termine finden.** `event:search --place=Wien --from=2026-10-01 --to=2026-12-31 [--published] [--with-content]`
löst Wiederholungen auf (`occurrences`, `more_occurrences: true`: weitere abgeschnitten); ganztägige Termine als Datum, sonst
ISO 8601 mit Zeitzone. Höchstens `--limit` Termine (1-500, Standard 100).

**Verlinken.** `page:anchors <seite>` liefert je Artikel und Element mit CSS-ID den fertigen Link
`{{link_url::<id>}}#<anker>` und meldet doppelte IDs.

**Nachprüfen.** `log:list --operator=<etikett> --limit=20` zeigt, was dieser Operator geschrieben hat (Tokens, E-Mail-
und IP-Adressen geschwärzt). Frontend prüfen: Seite abrufen; Contao invalidiert den Cache der betroffenen Seiten selbst.

**Dateien.** Pfade immer `files/…` (relativ zum Projekt, kein `..`, kein Symlink), Dateien auch per UUID. Lesen ohne
`--operator` ohne Benutzerkontext, mit Operator gelten Modul `files` und Filemounts des Backend-Benutzers.
- *Finden:* `file:list files/ordner [--deep] [--name=] [--ext=] [--type=file|folder]`, `file:get <pfad|uuid>` (UUID, Maße,
  Metadaten je Sprache, öffentlich, URL, `fingerprint`), `file:usages <pfad|uuid>` (wo verwendet: `direct`, `indirect` über Ordner,
  Freitext-Treffer getrennt als `hints`; `truncated: true`: Trefferlimit erreicht, Liste unvollständig).
- *Ordner:* `file:mkdir files/a/b [--public] --operator=…` (verschachtelt; unter einem öffentlichen Ordner ist er öffentlich).
- *Hochladen:* rohe Bytes über stdin, Zielordner und Name getrennt: `file:upload files/ordner bild.jpg --operator=… < bild.jpg`;
  vorher `--dry-run`. Das Ziel darf nicht existieren (sonst Exit 4); `--overwrite` ersetzt die Datei (UUID bleibt, der alte Inhalt
  ist weg, Verwender werden aus dem Cache genommen). Aktive Inhalte (`html`, `js`, `exe`, `php*` …) sind immer gesperrt (Exit 2).
  Würde `proper-filenames` den Namen ändern, antwortet Exit 2 mit dem Vorschlag in `fields.name`: damit erneut hochladen.
  `warnings` (z. B. Kompression bei Nicht-Bildern) sind kein Fehler; `size_before`, `size_after`, `sha256`, `compressed` nachlesen.
- *Einsetzen:* `record:create`/`record:update` nehmen in Datei-Feldern (`singleSRC`, `multiSRC` …) UUID oder Pfad:
  `{"type":"image","singleSRC":"files/ordner/bild.jpg","size":["","",""]}`; eine unbekannte Datei liefert Exit 2 mit dem Feldnamen.
- *Metadaten:* `echo '{"meta":{"de":{"alt":"…","title":"…"}}}' | file:meta files/ordner/bild.jpg --operator=…`; andere Sprachen
  bleiben, `null` entfernt eine Sprache; `--if-match=<fingerprint>` wie bei Datensätzen.
- *Verschieben und Umbenennen:* `file:move <von> <nach> --operator=…` (UUID bleibt, Verwender folgen). Exit 2 „not in sync“ (vor
  allem Contao 5.7): den Menschen `contao:filesync <pfad>` ausführen lassen, nicht selbst Dateien ändern.
- *Löschen ist endgültig, es gibt kein Undo.* Erst `file:usages`, dann `file:delete <pfad|uuid> --dry-run`, dann löschen. Exit 4:
  die Datei wird verwendet (die Antwort zählt je Tabelle): Verwender anpassen oder den Menschen fragen; `--force` nur auf dessen
  ausdrückliche Anweisung. Ordner mit Inhalt brauchen `--recursive` (Recht f4); sonst Exit 2 bzw. 3. Verweise im Freitext
  (`hints` in `file:usages`, etwa `{{file::…}}` im Text) sperren das Löschen nicht: bei Hinweisen den Menschen fragen.
- Schreibbefehle für Dateien nie parallel; nach jedem Schreiben `file:get`/`file:list` und `log:list --operator=…` zur Kontrolle.

**Anmeldungen (Booking, nur mit `inspiredminds/contao-event-registration`).** `booking:list <termin-id>` zeigt belegt,
wartend, frei und `pending_advancement` (wer von der Warteliste nachrückt). Anmeldungen anlegen oder exportieren geht nicht
(sie entstehen im Frontend-Formular).
- *Mail-Zähler.* Jede Schreibantwort nennt `mails_triggered` (Summe aus `mails_queued` und `mails_sent`). Vor jedem Storno und jeder
  Bestätigung erst `--dry-run`: für `tl_event_registration` läuft der Probelauf vollständig (auch das Nachrücken), rollt zurück und
  verwirft jede Mail. Ist `mails_triggered` größer 0, bekäme ein echter Teilnehmer eine Mail; das vorher mit dem Menschen klären.
  Der Zähler sieht nur Mails über den Symfony Mailer; nutzt die Installation ein anderes Versandsystem (eigenes Gateway,
  Notification Center Pro), ist 0 kein Beleg: dann den Menschen fragen.
- *Anmeldung an einem Termin einrichten:* alle `reg_*` in **einer** Nutzlast an `record:update tl_calendar_events <id>` (oder
  `record:create`): `{"reg_enable":true,"reg_form":<formular-id>,"reg_max":10,"reg_enableWaitingList":true,
  "reg_waitingListAdvancementNotification":<benachrichtigung-id>}`. Die Felder liegen hinter `reg_enable` (und die Nachrück-
  Benachrichtigung hinter `reg_enableWaitingList`): ohne den Schalter in derselben Nutzlast Exit 2 `not_in_palette`. `reg_form`
  ist Pflicht (ohne Formular ist keine Anmeldung möglich). Die Benachrichtigungen für Bestätigung, Storno und Nachrücken legt man vorher in
  `tl_nc_*` an (`describe`); ihre Empfänger-Token heißen `##reg_<formularfeld>##` (z. B. `##reg_email##`). Danach `booking:list` lesen.
- *Bestätigen:* `record:update tl_event_registration <id> --dry-run` mit `{"confirmed":true}`, bei `mails_triggered` 0 ohne
  `--dry-run` wiederholen. Das Backend verschickt keine Bestätigungsmail; nachrücken kann eine Wartende trotzdem.
- *Stornieren:* `{"cancelled":true}`; erst `--dry-run`. `mails_triggered` 1 heißt: eine Wartende rückt sofort nach und bekommt die
  Nachrück-Mail (wenn `reg_waitingListAdvancementNotification` gesetzt ist). Eine Stornomail geht vom Backend nie hinaus.
  Nur die Felder `confirmed`, `cancelled`, `amount` sind schreibbar; `waiting` und `form_data` liefern Exit 2 `not_in_palette`.
- *Nach Änderungen an `reg_*` (`reg_max` erhöhen, `reg_requireConfirm`, `reg_enableWaitingList`) und nach dem Löschen einer
  Anmeldung `booking:list` lesen:* `pending_advancement` größer 0 heißt, diese Anmeldungen rücken beim nächsten Speichern einer
  Anmeldung des Termins sofort nach, sonst beim stündlichen Cronjob (nur veröffentlichte, noch nicht beendete Termine, nie in
  der Vergangenheit); eine Mail bekommen sie nur, wenn `reg_waitingListAdvancementNotification` `true` ist. Die Bridge löst den Cron nicht aus; den Menschen darauf hinweisen, dass die Mail später folgt.
- *Löschen:* eine Anmeldung zu löschen löst keine Mail aus, ist aber ab Contao 5.7 nicht per `agent:undo` rücknehmbar (nur nach
  Rückfrage beim Menschen); ein Termin zu löschen löscht **alle seine Anmeldungen mit**, ohne
  Rückfrage. Vorher `record:delete <tabelle> <id> --dry-run` (meldet unter `cascade` je Tabelle die Zahl der mitgelöschten Zeilen, ändert die Datenbank nicht, ruft keine `ondelete_callback` auf) und `booking:list` lesen; sind Anmeldungen da, den Menschen
  fragen. Rückgängig mit `agent:undo <undo_id>` (stellt Termin und Anmeldungen wieder her).
- *Personendaten:* Formulardaten nur mit `--with-data` und nur, wenn die Aufgabe sie braucht. `record:get` und `record:list`
  geben `form_data` ohne Schalter aus; dort nicht nach `form_data` fragen, wenn die Aufgabe es nicht braucht. Der Storno-Schlüssel
  `uuid` erscheint nie.

### Notification Center (nur mit `terminal42/notification_center`)
- *Vor dem Ändern* `agent:nc:show <id> --operator=<label>`: Kette Benachrichtigung → Nachrichten → Sprachen mit IDs, Verwender
  (Formulare, Module, Termine) und die Tokens je Feldkontext (`email` für Empfänger und Absender, `text`, `html`, `file`).
  Gepflegt wird mit `record:*` an `tl_nc_language` (Betreff, Text, Empfänger), `tl_nc_message` und `tl_nc_notification`.
  Speichern verschickt keine Mail, wirkt aber sofort auf den nächsten echten Versand.
- *Nach jeder Textänderung* `agent:nc:check <id> --operator=<label>`: `unknown_token` ist ein Fehler (Tippfehler ergibt leeren
  Text), `unverified_token` heißt nur „nicht prüfbar“ (Platzhalter wie `reg_*`). Weitere Befunde (`code`): `message_unpublished`,
  `message_outside_period`, `no_active_message`, `message_without_language`, `message_without_fallback`, `gateway_missing`,
  `language_without_recipients`, `type_mismatch`, `unknown_type` (keine Erweiterung liefert den Typ), `dangling_reference`.
- *Fallback-Sprache:* `fallback: true` nimmt der bisherigen Fallback-Sprache den Fallback ohne Version; die Antwort nennt sie
  unter `side_effects`. Dem Menschen melden.
- *Löschen nur nach `agent:nc:show <id>`:* so steht fest, wer die Benachrichtigung verwendet. Eine verwendete endet mit Exit 4
  (Anzahl je Tabelle, auch mit `--dry-run`); `--force` nur nach Rückfrage beim Menschen (die Verweise bleiben hängen, `nc:check`
  meldet sie), Undo mit `agent:undo <undo_id>`. Gateways (`tl_nc_gateway`) nur lesen (Exit 3). Es gibt keinen Versand und keine
  Vorschau: Texte und Tokens prüft nur `nc:check`; ein Test mit echter Mail ist Sache des Menschen.

### RockSolid Custom Elements (Typen `rsce_*`)
Ablauf für Elemente und Module vom Typ `rsce_*` (Inhalte, Module, Formularfelder):
1. *Erkunden:* `describe tl_content --type=rsce_<name> --operator=…` (Module: `tl_module`). Die Palette zeigt die Standardfelder
   (Überschrift, CSS-ID, Vorlage, Schutz, Sichtbarkeit), das Feld `rsce_data` das Schema der RSCE-Konfiguration: je Feld Feldart
   (`input`), `json` (Format), `mandatory`, `default`, `options`, `dependsOn`; Listen mit `fields` (Unterfelder, auch Listen in Listen),
   `maxItems` und `minItems` (nur Hinweis, nicht geprüft); Dateifelder nehmen Pfad unter `files/`, UUID oder `{uuid, path}`.
   `example` ist ein Beispielobjekt im Format von `record:get`. Typ ohne Konfigurationsdatei oder für eine andere Tabelle → Exit 2.
   `rsce_data` mit `"writable":false, "reason":"unsupported_widget"`: der Typ enthält ein Feld, das Agenten nicht schreiben
   können (MultiColumnWizard, Widget ohne Klasse);
   `rsce_data` und neue Elemente dieses Typs nur im Backend, andere Felder (Sichtbarkeit, CSS-ID) bleiben schreibbar.
2. *Lesen:* `record:get` zeigt `rsce_data` als Objekt mit allen Feldern der Konfiguration (ohne Wert `null`), Listen als Arrays,
   Dateien als `{"uuid":…,"path":…}`, Mehrfachwerte und Bildgröße als Arrays, Checkboxen als `true`/`false`. Texte stehen so da,
   wie Contao sie speichert (`"` als `&#34;`, Insert-Tags in URL-Feldern mit `|urlattr`); unverändert zurückschicken ist sicher.
3. *Nur geänderte Felder schicken:* `{"rsce_data":{"buttonLabel":"Neu"}}`. Die Bridge führt sie mit dem gespeicherten Stand
   zusammen; alle anderen Felder bleiben byte-gleich. Dateien als Pfad, UUID oder gelesenes Objekt; neue nur aus dem eigenen Filemount (sonst Exit 3).
4. *Listen ganz:* eine Liste ersetzt die gespeicherte vollständig. Erst `record:get`, dann die ganze Liste mit der Änderung
   zurückschicken; jeder Eintrag braucht **alle** Felder (sonst Exit 2 mit Pfad wie `boxes[1].image`), unbekannte Schlüssel → Exit 2,
   mehr Einträge als `maxItems` → Exit 2 (auch bei Bestandslisten: selbst kürzen).
5. *Erst `--dry-run`:* die Antwort nennt in `dropped` jeden Pfad, der einen Wert hatte und nicht gespeichert würde (Feld hinter
   nicht erfülltem `dependsOn`, Schlüssel, den die Konfiguration nicht mehr kennt). Steht dort etwas Unerwartetes: nicht speichern.
6. *Anlegen und kopieren:* `record:create` mit `type` und `rsce_data` (fehlende Felder bekommen den Standardwert der Konfiguration);
   Kopie: `record:get --palette` → `record:create`.
- *Gesperrt (Exit 2):* `rsce_data` als Text, `rsce_field_*` direkt, Typwechsel auf, weg von oder zwischen `rsce_*`, Typen ohne
  Konfigurationsdatei. Ohne Feldrecht `rsce_data` Exit 3. Unterfelder auf `token` lesen sich als `"[redacted]"`; sie in `rsce_data`
  zu schicken → Exit 3 (`secret`), also weglassen: der gespeicherte Wert bleibt. Eine Liste mit Token-Unterfeld, in der ein
  gespeicherter Eintrag einen Token trägt, ist nur unverändert schreibbar (ohne die Token-Schlüssel zurückschicken); jede Änderung
  → Exit 3 (`rsce_data.<liste>`: `secret`), im Backend bearbeiten. Sind dort alle Tokens leer, bleiben sie leer. Nicht per SQL ausweichen.

### Templates (`templates/`)
- *Nur Admin-Operatoren* (sonst Exit 3): Templates sind ausführbarer Code (`.html5` ist PHP, Twig läuft ohne Sandbox). Es zählen
  nur `.html5` und `.html.twig` (exakt, Kleinbuchstaben) unter `templates/`; Pfade mit `..`, Symlink, außerhalb, andere Endungen,
  `templates/bundles/`, `be_*` und alles unter `backend/` → Exit 2.
- *Lesen:* `template:list` zeigt je Datei Pfad, Typ, `sha256`, Größe, `overridesCore`, `writable` (genau dann, wenn `put` sie
  annimmt) und `writeSwitch` (`enabled`, `until`, `source`, `note`: Grund, warum er zu ist). `template:get <pfad>` liefert den Inhalt, `core` das überschriebene
  Kern-Template (`--with-core` mit Inhalt, zum Vergleichen).
- *Schreiben nur mit Schalter:* Ein Admin setzt im Backend unter Systemeinstellungen → „Agent Bridge“ das Feld „Templates schreiben
  erlaubt bis“ (höchstens 7 Tage). Ist `writeSwitch.enabled` falsch, Exit 3: dann den Menschen bitten, nicht ausweichen (kein SQL,
  keine Shell, kein `file:*`). Ein Wert in der `config.yaml` zählt nicht.
- *Ändern:* `template:get` → neuen Inhalt roh über stdin → zuerst `template:put <pfad> --dry-run --operator=…` (Unterschied und
  Syntaxprüfung), dann `template:put <pfad> --expect-sha256=<sha256 aus get> --operator=…`. Syntaxfehler → Exit 2, Datei
  unverändert; inzwischen geändert → Exit 4 (neu lesen). Die Antwort nennt `backup` (Kennung der Sicherung).
- *Neu anlegen:* `template:create <pfad> --from=<kern-template> --operator=…` (ohne stdin Kopie des Kern-Templates, sonst der
  gelieferte Inhalt), nur in vorhandenen Ordnern: `.html5` als `templates/<from>.html5` oder `templates/<from>_<name>.html5` (auch
  im Template-Ordner eines Themes), Twig als `templates/<from>.html.twig` oder `templates/<from>/<name>.html.twig`. Vorhandene
  Datei → Exit 2 (dann `put`). Twig vor Contao 5.7 nur ohne aktives APCu (sonst Exit 2); dann den Menschen fragen.
- *Rückweg:* `template:restore <backup> --operator=…` stellt byte-gleich her bzw. entfernt eine Neuanlage; hat jemand die Datei
  danach geändert → Exit 4. Auch dafür muss der Schalter offen sein.
- Die Syntaxprüfung ist kein Sicherheitsfilter. Nach jedem Schreiben leert die Bridge Twig- und Seiten-Cache (dauert ein paar
  Sekunden); Exit 1 `inconsistent` heißt: Datei geschrieben, Cache nicht sicher geleert, Kennung der Sicherung in `fields`.
- *Code-Felder* (`tl_layout.head`/`script`, HTML-Element, HTML-Modul) nur auf ausdrücklichen Auftrag ändern: sie liefern
  JavaScript an alle Besucher aus.

### Mitglieder und Member Directory (`tl_member`, `tl_member_location`)
- *Personendaten:* Mitglieder sind echte Menschen. Nur lesen und schreiben, was die Aufgabe verlangt; Werte nicht in andere
  Dateien, Prompts oder Berichte kopieren.
- *Veröffentlichen nur auf ausdrücklichen Auftrag* (nur mit `mandrael/contao-member-directory`): Ändern von `dirPublish`,
  `disable`, `start`, `stop`, `groups`, `dirAccessSetup` oder `login` an `tl_member`, `record:visibility --show`, ein neuer Standort
  ohne `published` (Standard sichtbar) oder mit `published: true`, ein Standort in ein anderes Mitglied verschieben, `agent:undo`
  eines Mitglieds, das nicht ganz zurückgenommen ist (veröffentlicht, Konto aktiv, Login oder Zugang), oder veröffentlichter
  Standorte, `version:restore` mit veröffentlichendem Unterschied → Exit 2 mit `fields.<feld>: "needs --publish"`. `--publish`
  nur, wenn der Mensch die Veröffentlichung oder Freigabe ausdrücklich verlangt hat; vorher `--dry-run --publish`. Zurücknehmen
  (`dirPublish: false`, `disable: true`, `--hide`) geht ohne Option. Schalter nur als `true`/`false` (bzw. `1`/`0`) senden, `groups`
  nur als Liste von IDs; andere Schreibweisen → Exit 2.
- *Anträge* (`dirApplication`) entscheidet nur das Backend: Standorte eines Antrags anlegen, ändern, löschen, `undo` und eine
  Version mit anderem Antragsstatus → Exit 3.
- *Modulrechte:* `tl_member` braucht das Backend-Modul „Mitglieder“ (`member`), Standorte das Modul `member_directory`; `agent:undo`
  eines Mitglieds braucht ebenfalls `member`.
- *Newsletter:* Contao ändert Abos beim Speichern eines Mitglieds per SQL, ohne Version und ohne Wiederherstellung (E-Mail-Wechsel schreibt
  Abos um oder löscht sie, Kontostatus schaltet sie, Feld `newsletter` legt neue an). Würde ein Speichern Abos ändern → Exit 4
  `conflict` mit Anzahlen, nichts gespeichert. Den Menschen fragen; `--force` (an `update`, `visibility`, `create`) nur auf seinen
  Auftrag, die Antwort nennt dann `newsletter_changes`. Beim Anlegen legt Contao kein Abo an, auch wenn `newsletter` gesetzt ist.
- *Löschen:* erst `record:delete tl_member <id> --dry-run`. Hat das Mitglied einen Ordner unter `files/member-directory/<id>/` oder
  Newsletter-Abos, Exit 4 mit `files`, `bytes`, `folder`, `newsletter_recipients`: Diese Daten bringt `agent:undo` **nicht** zurück.
  Löschen nur mit `--force` und ausdrücklichem Auftrag. Exit 1 `inconsistent` mit `files_before`/`files_after`: Dateien sind
  verloren, die Datenbank wurde zurückgerollt; nicht wiederholen, Zustand melden.
- *Netz:* Eine Adressänderung an einem veröffentlichten Mitglied fragt beim Speichern einen Geocoding-Dienst (Nominatim) an; der
  Probelauf nennt dazu `geocoding: "likely"` und sendet nichts. Jede Antwort zählt externe Anfragen unter `http_requests` (Host →
  Anzahl). Ein Probelauf, der eine Anfrage senden müsste, endet mit Exit 2 `dry_run_network` (auch wenn ein Callback die verhinderte
  Anfrage abfängt; `http_blocked` nennt den Host): dann ohne `--dry-run` ausführen, wenn der Auftrag es deckt.
- *E-Mail-Wechsel* (nur mit `mandrael/contao-confirm-member-email-change`): Hat das Mitglied einen offenen Bestätigungslink oder
  einen gültigen Widerrufslink zur alten Adresse, endet eine E-Mail-Änderung mit Exit 4 (`fields`: `confirmation_links` bzw.
  `revoke_anchor`): der Link schriebe die Adresse später zurück. Den Menschen fragen; `--force` nur auf seinen Auftrag.
- *Anmeldename* (dasselbe Bundle, Schalter „E-Mail als Benutzername“): Das Bundle setzt bei jedem Speichern `username` auf die
  E-Mail-Adresse, auch bei einem Teilupdate ohne E-Mail. Ändert er sich, Exit 4 (`fields.username: "changed"`), nichts gespeichert;
  der Probelauf nennt vorab `side_effects.username_may_change: true`. Das Mitglied meldet sich danach mit der E-Mail-Adresse an:
  `--force` nur auf ausdrücklichen Auftrag, die Antwort nennt dann `side_effects.username_changed: true`, beim Anlegen auch ohne `--force` (der neue Name steht
  nur als Feldname in `changed`, nicht in `values`). `version:restore` meldet einen zurückgesetzten Anmeldenamen ebenso.

### Eigene Bundles (`mandrael/contao-autolink`, `contao-maplibre`, `contao-event-tags`)
- *autolink-Regex:* Ein Begriff (`tl_autolink`) mit `regex` läuft als regulärer Ausdruck über den Text jeder Seite; ein
  fehlerhaftes oder langsames Muster löscht Text auf allen Seiten. Ergibt ein Schreibvorgang `regex: true` und ändern sich `regex`
  oder `tag`, oder stellt `agent:undo` einen solchen Begriff her: Muster kompiliert nicht oder scheitert schon an leerem Text →
  Exit 2 am Feld `tag`; sonst Exit 3 ohne `--force`. `--force` nur, wenn ein Mensch das Muster geprüft hat. Neue Begriffe nur als Kind eines vorhandenen (`--into=<id>`); auf der Wurzel lehnt auch das Backend ab.
- *Seitencache:* Nach Änderungen an autolink-Begriffen zeigen Seiten bis zum Cache-Ablauf den alten Stand (das Bundle setzt keine
  Cache-Tags; die Bridge kann die Seiten nicht bestimmen). Dem Menschen sagen, dass er den Seiten-Cache leeren muss. Nach Änderungen
  an Kartenstandorten (`tl_maplibre_location`) nimmt die Bridge alle Seiten mit Karte aus dem Cache (nach dem Speichern, nur wenn
  sich etwas geändert hat).
- *Karten:* Ein Standort ohne Koordinaten wird beim Speichern geocodiert; schlägt das fehl, ist er ohne Koordinaten gespeichert und
  `warnings.contao_messages` nennt es (nur der echte Lauf, nicht `--dry-run`): Koordinaten (`latitude`, `longitude`) nachtragen oder den Menschen fragen. Nach einer
  Änderung von `maplibre_inline` (Inline-Marker) das Element ein zweites Mal speichern (z. B. gleiches Teilupdate), erst dann
  geocodiert das Bundle den neuen Text. Icon-Schlüssel nur aus `describe`; ein unbekannter wird leer (`warnings.emptied_fields`).
- *Löschen:* Tags (`tl_event_tags`) und Standorte bleiben an Terminen, Modulfiltern und Karten als verwaiste IDs stehen (Backend
  gleich); `agent:undo` heilt das. Vorher prüfen, wo sie verwendet werden (Felder `event_tags` an Terminen,
  `filter_event_tags` an Modulen, `maplibre_locations` an Karten, per `record:get`).
- *Nachprüfen per `curl`:* Seiten mit Formular sind mit `mandrael/contao-form-csrf-fix` nie `fresh` (privat).

### OpenGraph (`og_properties`, nur mit `numero2/contao-opengraph3`)
- `og_properties` an `tl_page`, `tl_news`, `tl_calendar_events`, `tl_faq` ist eine Liste `{property, value}`, wie `record:get` sie
  liefert. Zurückschreiben immer als ganze Liste; Reihenfolge und Wiederholungen (z. B. zwei `og_article_author`) bleiben.
- Erlaubte `property` je `og_type` nennt `agent:describe` unter `properties` (Schlüssel `''` = ohne Typ); `tl_news` kennt nur
  `article`, `tl_calendar_events` nur `website`. Unbekannte Property, falsche Form oder ein Wert, der kein Text ist → Exit 2,
  nichts gespeichert. Datums-Properties nehmen auch einen Zeitstempel (Contao 5.7 liefert sie so).
- *og_type wechseln:* `og_properties` in derselben Nutzlast mitschicken (ohne die Zeilen, die der neue Typ nicht kennt). Sonst
  Exit 4 `outside_og_type`, weil das Backend diese Zeilen beim nächsten Speichern verwirft.
- Leere Liste oder `null` leert das Feld. Exit 1 mit „specialchars()“ (Contao 5.3): Fehler der Erweiterung bei Datums-Properties;
  das Backend-Formular des Datensatzes geht dann auch nicht. Mit `og_properties` in der Nutzlast speichert die Bridge; Menschen melden.

### Formulareinsendungen (`tl_lead`, `tl_lead_data`, nur mit `terminal42/contao-leads`)
- Nur lesen (Personendaten): jeder Schreibbefehl an `tl_lead`, `tl_lead_data`, `tl_lead_export` endet mit Exit 3. Export und
  Löschen von Einsendungen nur im Backend. Fehlt das Formularfeld (gelöscht, Typ geändert), bleiben Werte vorsichtshalber
  geschwärzt.
- `record:list tl_lead_data --where=pid=<lead>` zeigt `name` (Feldname), `value`/`label` je Feld; `field_id` ist das Formularfeld, `main_id` das Feld im Hauptformular. `tl_lead` nennt `created` (Zeitpunkt) und `language`. Werte von
  Passwortfeldern und Feldern auf `token` erscheinen als `[redacted]`; als Filter sind `value`/`label` gesperrt (Exit 3). Andere
  Freitexte stehen im Klartext: nichts daraus weitergeben, was der Auftrag nicht verlangt.
- *Formular-Einstellungen:* `leadEnabled`, `leadMain`, `leadPeriod`, `leadPurgeUploads` an `tl_form` steuern das tägliche Löschen von
  Einsendungen (und Dateien). Ändern, ein Formular mit Frist anlegen oder kopieren und `agent:undo` eines solchen Formulars →
  Exit 4 `lead_purge`; `--force` nur auf ausdrücklichen Auftrag eines Menschen.
- Hochgeladene Dateien einer Einsendung zählen in `file:usages`; `file:delete` endet ohne `--force` mit Exit 4. Ein gelöschtes
  Formular lässt seine Einsendungen stehen.

### Newsletter, Kommentare, Hintergrundaufträge (`tl_newsletter*`, `tl_comments*`, `tl_job`)
- *Newsletter:* Verteiler (`tl_newsletter_channel`) und Newsletter (`tl_newsletter`, Eltern = Verteiler) anlegen, bearbeiten und löschen
  wie andere Tabellen, mit den Rechten des Operators (Modul `newsletter`, Verteiler, Feldrechte). **Versenden geht nie**: kein Befehl und
  kein Werkzeug löst den Versand aus, das bleibt im Backend; nie versprechen, einen Newsletter „abzuschicken“. `sent` und `date`
  sind nicht schreibbar (Exit 2 `not_in_palette`), nicht lesbar und bleiben bei `version:restore` stehen (`skipped_fields`).
- *Abonnenten* (`tl_newsletter_recipients`): nur lesen (`email`, `active`), jeder Schreibbefehl Exit 3. Ein Verteiler mit Abonnenten
  lässt sich nicht löschen (Exit 3, auch `--dry-run`); Abonnenten ändern, importieren oder löschen nur der Mensch im Backend. Die
  Sperrliste (`tl_newsletter_deny_list`) ist weder lesbar noch schreibbar (Exit 3). Beim Löschen eines Verteilers bleibt sie verwaist.
- *Kommentare* (`tl_comments`): lesen, bearbeiten, freigeben/sperren (`record:visibility`), löschen mit Undo. `ip`, Zeit, Quelle und die
  Benachrichtigungsmarken sind verborgen, anlegen geht nicht (Kommentare entstehen im Frontend). Freigeben und Antworten **benachrichtigt
  die Abonnenten der Seite** (`tl_comments_notify`, nicht lesbar): `record:update`/`visibility` endet ohne `--force` mit Exit 4
  `conflict`, `fields.mails` nennt die Anzahl (auch mit `--dry-run`, der keine Mail sendet). `--force` nur auf ausdrücklichen Auftrag
  des Menschen; die Mails gehen dann in die Warteschlange (`mails_triggered` und `mails_queued` in der Antwort).
- *Redakteure:* ohne Modul `newsletter` bzw. `comments` Exit 3; zusätzlich braucht der Benutzer den Verteiler bzw. das Archiv der
  Quelle und die Felder unter den erlaubten Feldern (Contao 5: nicht aufgeführte Felder sind ausgeschlossen).
- *Hintergrundaufträge* (`tl_job`, nur Contao 5.7): nur lesen (`type`, `status`, `createdAt`), `jobData` bleibt verborgen. Unter 5.3 gibt es
  die Tabelle nicht (Exit 2 `not_found`).

### Wartung (Konsolenbefehle von Contao, nicht der Bridge)
- Suchindex und Caches pflegt Contao selbst, nicht diese Bridge: `contao:crawl` (baut den Suchindex neu auf, Standard-Subscriber
  `search-index` und `broken-link-checker`), `contao:automator <Aufgabe>` (z. B. `purgeSearchTables`, `purgePageCache`,
  `purgeInternalCache`, `generateSitemap`), `cache:clear` und `cache:warmup`, `contao:cron`, `contao:filesync`, `contao:symlinks`,
  `contao:resize-images`, `contao:maintenance-mode`. Vorhanden in Contao 5.3 und 5.7 (`contao-console list`). Sie ändern die laufende
  Installation außerhalb von Rechten, Versionen und Undo: nur auf ausdrücklichen Auftrag; `purgeUndoTable`, `purgeVersionTable` und
  `purgeSystemLog` löschen Wiederherstellungs- und Protokolldaten dauerhaft. Nach `purgeSearchTables` füllt sich der Suchindex erst
  wieder mit `contao:crawl`.
- Nicht über die Bridge erreichbar: Suchindex (`tl_search`, `tl_search_index`, kein DC_Table, Exit 2 `invalid_input`). Favoriten
  (`tl_favorites`): lesbar; schreiben nur eigene Favoriten des Operators, fremde Exit 3, anlegen nur unter 5.7 (Favorit des Operators).

## MCP-Werkzeuge

Ist die Bridge als MCP-Server angebunden (HTTPS, Einrichtung in der [Referenz](https://github.com/mandrael/contao-agent-bridge/blob/main/docs/referenz.md#mcp-über-https-experimentell)), entspricht jedes Werkzeug einem
`agent:*`-Befehl (`record_get` = `record:get`, Nutzdaten im Feld `values`, `--operator` setzt der Server aus dem Schlüssel). Antwort,
Exit-Codes und Fehlercodes sind die der CLI (Tabelle oben); Exit 1 erscheint nur als allgemeiner interner Fehler, Einzelheiten stehen
im Backend-Protokoll. Nicht als Werkzeug: `file:upload`, `template:put`, `template:create` (nur CLI). `--force` und `--publish`
gibt es nur, wenn der Betreiber sie freigegeben hat; sonst nicht versuchen, Mensch fragen.

- `busy` (Exit 4): ein anderer Schreibvorgang läuft auf der Installation; **später erneut**, nicht parallel.
- „Status unbekannt“ (Zeitlimit): der Vorgang kann ausgeführt worden sein. **Nicht blind wiederholen**, zuerst mit `record_get`
  (bzw. `file_get`) den Ist-Zustand prüfen.
- 429 (zu viele Anfragen): nach `Retry-After` warten.
- OAuth (Anmeldung im Backend statt festem Schlüssel) ist Sache der Einrichtung; nichts selbst einrichten. 401 mit `WWW-Authenticate`: Anmeldung
  abgelaufen oder widerrufen, **Mensch neu anmelden lassen**, nicht wiederholen. 403 `insufficient_scope`: dem Token fehlt der Scope `mcp`, neu anmelden.
  `agent:mcp:oauth` gibt es nicht als Werkzeug.

## Grenzen

Gesperrt: `tl_user`, `tl_user_group` (lesen und schreiben); über die Lesebefehle nicht lesbar: `tl_undo`, `tl_version`,
`tl_opt_in`, `tl_opt_in_related`, `tl_preview_link`, `tl_newsletter_deny_list`, `tl_comments_notify`; Passwörter, 2FA-Daten und Spalten ohne Eingabefeld erscheinen nie in Ausgaben.
Felder, deren Name auf `token` endet (Groß-/Kleinschreibung egal, auch in Formulardaten und RSCE), sind Zugangsmerkmale: nie
lesbar (`[redacted]` oder ganz weg, auch nicht als Filter, nicht in `file:usages`), nie schreibbar (Exit 3, `fields`: `secret`);
`describe` zeigt sie mit `"writable":false, "reason":"secret"` ohne Standardwert. Felder mit mehrspaltiger Eingabe
(MultiColumnWizard, `multiColumnEditor`, `eval.columnFields`) oder einem Widget ohne Klasse: lesbar (gespeicherter Text), Schreiben
→ Exit 3 (`unsupported_widget`), auch `create` und `--dry-run`; nur im Backend ändern. `undo` stellt beide roh her wie das Backend,
`version:restore` nur die mehrspaltigen Felder; Token-Felder, Passwörter und 2FA-Daten lässt es stehen (`skipped_fields`). Meldet die Datenbank einen doppelten Wert, nennt der Fehler weder Wert noch Index.
`record:*` nur für DC_Table-Tabellen (Dateien nur über `file:*`, keine Einstellungen `tl_settings`). Dateien: nur unter `files/`,
kein Kopieren, kein Quelltext bearbeiten, kein Abgleich (`contao:filesync` macht der Mensch). Mitglieder mit Login brauchen ein
Passwort und werden daher ohne Login angelegt. Alle belegten Grenzen: https://github.com/mandrael/contao-agent-bridge/blob/main/docs/grenzen.md
