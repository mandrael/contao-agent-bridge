---
name: contao-agent-bridge
description: Contao 5.3/5.7 über die Konsolenbefehle agent:* lesen und schreiben (Inhalte, Seiten, News, Termine, Formulare, Module, Mitglieder, Dateien) – wie im Backend, mit Versionen, Rücknahme und Cache-Invalidierung. Verwenden, wenn ein Agent Inhalte einer Contao-Installation erkunden oder ändern soll.
---

# Contao über agent:* bedienen

Englische Fassung: [SKILL.en.md](SKILL.en.md). Befehlsübersicht: [README.md](README.md). Diese Anleitung der installierten Version gibt
`vendor/bin/contao-console agent:skill [--lang=de|en]` aus (Kopfzeile mit Bundle- und Contao-Version).

## Grundregeln

- **Bridge fehlt oder Befehl fehlt: nicht ausweichen, melden.** Gibt `vendor/bin/contao-console list agent` keine `agent:*`-Befehle
  aus oder gibt es für die Aufgabe keinen Befehl, nicht per SQL, PHP-Skript, `curl` ins Backend oder durch Ändern von Dateien
  (`cp`, `mv`, `rm`, Schreiben in `files/`) umgehen. Das umgeht Rechte, Versionen, Protokoll und Cache. Melden, was fehlt, und den
  Menschen entscheiden lassen.
- Aufruf: `vendor/bin/contao-console agent:<befehl> …` im Contao-Verzeichnis (lokal oft `ddev exec contao-console …`).
- Antwort immer **eine JSON-Zeile**: `{"status":"ok",…}` oder `{"status":"error","code":"…","error":"…","fields":{…}}`.
- Werte nur als **JSON-Objekt über stdin**, nie als Argument: `echo '{"text":"<p>Neu</p>"}' | … record:update tl_content 42 --operator=claude`.
- Schreibbefehle brauchen `--operator=<etikett>`; das Etikett ordnet die Installation einem Backend-Benutzer zu, dessen
  Rechte gelten. Nie SQL schreiben: kein Versionseintrag, kein Protokoll, keine Cache-Invalidierung, keine Callbacks.
- Erst lesen, dann schreiben: `record:get` liefert einen `fingerprint`; beim Schreiben `--if-match=<fingerprint>` mitgeben.
- Unsicher? `--dry-run` validiert über den echten Speicherweg und speichert nichts.
- Nie parallel auf dieselbe Installation schreiben (Deadlocks, Exit 4). Seriell arbeiten, bei Exit 4 einmal wiederholen.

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
| 4 | `conflict` | Fingerabdruck veraltet, Eindeutigkeit verletzt, Deadlock; bei Dateien: Ziel vorhanden, Datei in Verwendung | neu lesen, dann erneut schreiben; bei Dateien siehe Abschnitt Dateien |
| 1 | `internal`, `callback_response`, `restore_failed` | Fehler in Contao oder einem Callback | Meldung weitergeben, nicht blind wiederholen |
| 1 | `inconsistent` | Dateioperation: Platte und `tl_files` weichen nach dem Schreiben ab; `fields` nennt den vorgefundenen Zustand | nicht wiederholen; mit `file:get` und `file:list` nachprüfen, Zustand melden |

Bei Exit 2, 3 und 4 ist nichts gespeichert (bei Dateien: nichts geschrieben).

## Abläufe

**Erkunden.** `describe --types --operator=…` (erlaubte Typen) → `describe tl_content --type=text --operator=…`
(Felder, JSON-Format, Pflicht, Optionen) → `record:list tl_content --where=pid=12 --where=ptable=tl_article` →
`record:get tl_content 42`. `content:list --page=<alias>` zeigt eine Seite als Artikel mit Elementen.

**Text ändern.** `record:get tl_content 42` → Wert anpassen → `record:update tl_content 42 --if-match=<fingerprint>
--operator=…` mit nur den geänderten Feldern. Die Antwort nennt `changed` und die neue `version`.

**Neues Element.** Vorlage holen: `record:get tl_content <ähnliches> --palette --operator=…` liefert genau die
Nutzlast, die `record:create` annimmt. Anpassen, dann `record:create tl_content --after=<id> --operator=…`
(oder `--into=<artikel>`, `--before=<id>`; News-Inhalte mit `--ptable=tl_news`). Schalterfelder (z. B. `addImage`)
in derselben Nutzlast setzen, sonst `not_in_palette`.

**Verschieben, ein-/ausblenden.** `record:move <table> <id> --before=<id>`; `record:visibility <table> <id> --hide`.

**Rückgängig.** Löschen liefert `undo_id` → `undo <undo_id>` stellt mit Original-ID wieder her. Ältere Stände:
`version:list <table> <id>` → `version:restore <table> <id> <version>`.

**Termine finden.** `event:search --place=Wien --from=2026-10-01 --to=2026-12-31 [--published] [--with-content]`
löst Wiederholungen auf (`occurrences`); ganztägige Termine als Datum, sonst ISO 8601 mit Zeitzone.

**Verlinken.** `page:anchors <seite>` liefert je Artikel und Element mit CSS-ID den fertigen Link
`{{link_url::<id>}}#<anker>` und meldet doppelte IDs.

**Nachprüfen.** `log:list --operator=<etikett> --limit=20` zeigt, was dieser Operator geschrieben hat (Tokens, E-Mail-
und IP-Adressen geschwärzt). Frontend prüfen: Seite abrufen; Contao invalidiert den Cache der betroffenen Seiten selbst.

**Dateien.** Pfade immer `files/…` (relativ zum Projekt, kein `..`, kein Symlink), Dateien auch per UUID. Lesen ohne
`--operator` ohne Benutzerkontext, mit Operator gelten Modul `files` und Filemounts des Backend-Benutzers.
- *Finden:* `file:list files/ordner [--deep] [--name=] [--ext=] [--type=file|folder]`, `file:get <pfad|uuid>` (UUID, Maße,
  Metadaten je Sprache, öffentlich, URL, `fingerprint`), `file:usages <pfad|uuid>` (wo verwendet: `direct`, `indirect` über Ordner,
  Freitext-Treffer getrennt als `hints`).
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
  ausdrückliche Anweisung. Ordner mit Inhalt brauchen `--recursive` (Recht f4); sonst Exit 2 bzw. 3.
- Schreibbefehle für Dateien nie parallel; nach jedem Schreiben `file:get`/`file:list` und `log:list --operator=…` zur Kontrolle.

**Anmeldungen (Booking, nur mit `inspiredminds/contao-event-registration`).** `booking:list <termin-id>` zeigt belegt, wartend,
frei und `pending_advancement` (wer von der Warteliste nachrückt). Bestätigen und Stornieren über
`record:update tl_event_registration <id>` mit `{"confirmed":true}` bzw. `{"cancelled":true}`; Anlegen geht nicht.
*Jede Schreibantwort nennt `mails_triggered` (Summe aus `mails_queued` und `mails_sent`).* Vor jedem Storno und jeder
Bestätigung erst `--dry-run`: ist `mails_triggered` größer 0, bekäme ein echter Teilnehmer eine Mail; das vorher mit dem
Menschen klären. Der Zähler sieht nur Mails über den Symfony Mailer; nutzt die Installation ein anderes Versandsystem
(eigenes Gateway, Notification Center Pro), ist 0 kein Beleg: dann den Menschen fragen. Nach Änderungen an `reg_*` eines
Termins und nach dem Löschen einer Anmeldung `booking:list` lesen: `pending_advancement` größer 0 heißt, diese Anmeldungen
rücken beim nächsten Speichern einer Anmeldung des Termins sofort nach, sonst beim stündlichen Cronjob (nur bei anstehenden
Terminen); eine Mail bekommen sie nur, wenn `reg_waitingListAdvancementNotification` `true` ist.
Formulardaten (Personendaten) nur mit `--with-data` und nur, wenn die Aufgabe sie braucht. `record:get` und `record:list`
geben `form_data` ohne Schalter aus; dort nicht nach `form_data` fragen, wenn die Aufgabe es nicht braucht.

## Grenzen

Gesperrt: `tl_user`, `tl_user_group` (lesen und schreiben); über die Lesebefehle nicht lesbar: `tl_undo`, `tl_version`,
`tl_opt_in`, `tl_opt_in_related`, `tl_preview_link`; Passwörter, 2FA-Daten und Spalten ohne Eingabefeld erscheinen nie in Ausgaben.
`record:*` nur für DC_Table-Tabellen (Dateien nur über `file:*`, keine Einstellungen `tl_settings`). Dateien: nur unter `files/`,
kein Kopieren, kein Quelltext bearbeiten, kein Abgleich (`contao:filesync` macht der Mensch). Mitglieder mit Login brauchen ein
Passwort und werden daher ohne Login angelegt. Alle belegten Grenzen: [docs/grenzen.md](docs/grenzen.md).
