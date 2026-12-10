# Changelog

Alle nennenswerten Änderungen an diesem Projekt werden hier dokumentiert.
Das Format orientiert sich an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
die Versionierung folgt [Semantic Versioning](https://semver.org/lang/de/).

## [0.2.0] - 2026-12-09

Erste öffentliche Version. Behebt die Befunde eines Code-Reviews vom 22.10.2026. Getestet mit Contao 5.3.54 und 5.7.17.

### Hinzugefügt
- `agent_bridge.hidden_file_fields`: Datei-Felder ohne Eingabefeld (kein `inputType`, Spalte `binary(16)`, z. B.
  `tl_member_location.photo`), die `record:update` setzen darf, je Tabelle freigeschaltet. Geschrieben wird wie ein
  Dateiauswahl-Feld (Datei in `tl_files`, Filemounts, Probelauf, Version) und nur von Benutzern, die die Tabelle auch ohne
  Freischaltung bearbeiten dürfen; `file:usages` und der Löschschutz zählen das Feld. Standard leer.
  Der Löschschutz zählt eingetragene Felder auch nach einem Widgetwechsel (binäre Altwerte, bei `fileTree` mit
  `eval.binary: false` zusätzlich UUID-Text) und nach dem Entfernen aus der DCA, solange die Spalte besteht.

### Geändert
- Der Konsolenhinweis auf stderr erscheint standardmäßig nur in den ersten sieben Tagen nach der Installation
  (`agent_bridge.console_hint: auto`, Marke unter `var/agent-bridge/`); `true` zeigt ihn immer, `false` nie.
- `version:restore` prüft die Bearbeitungsrechte am wiederhergestellten Stand (z. B. Elementtyp), nicht nur am heutigen Datensatz.
- `undo` prüft jede wiederhergestellte Zeile, nicht nur die Hauptzeile. Bei Verweigerung wird alles zurückgerollt (Exit 3), der
  Undo-Eintrag bleibt.
- Dateifelder (`record:create`/`update`, `version:restore`): jede neu gewählte Datei muss im Filemount des Benutzers liegen.
- `version:restore` verlangt das Feldrecht für jedes Feld, das die Version ändert oder leert, und prüft Dateien auch in
  `rsce_data` und virtuellen Feldern gegen die Filemounts; `undo` stellt nur eigene Undo-Einträge her (Administratoren alle).
- Abhängigkeit `mcp/sdk` jetzt `~0.9.0`: Composer installiert 0.8.x wegen einer Sicherheitsmeldung zur OAuth-Middleware des SDK
  nicht mehr (GHSA-f4rf-6ghj-mhr6); die Bridge nutzt diese Middleware nicht.
- `form_data` von Anmeldungen schwärzt Werte von Formularfeldern vom Typ `password` und unter Namen wie `apiKey`, `pin`, `secret`.
- MCP: `template_restore` ist kein Werkzeug mehr (Templates nur über die CLI); die OAuth-Metadaten unter `/.well-known/`
  verlangen HTTPS wie die übrigen Endpunkte; die Freigabeseite prüft den Administrator, bevor sie die Client-Beschreibung abruft.
- `var/agent-bridge/` entsteht mit Rechten 0700; Template-Sicherungen nur in echten Ordnern des PHP-Benutzers (kein Symlink).
- Hilfetext von `agent:mcp:token` und `agent:mcp:oauth`: `list` und `revoke` brauchen keinen Administrator-Operator; in `docs/grenzen.md`
  zusätzlich die Cache-Tags im Probelauf von `record:delete`.
- Abdeckungsmatrix um `vimeo`, `quicklink`, `quicknav` und `rssReader` erweitert (`rssReader` ohne Netzabruf).
- `composer.json`: Paketangaben ergänzt (`homepage`, `support`, Konflikt mit `contao/manager-plugin` außerhalb von 2.x); `SECURITY.md` neu.
- MCP-Zugangsschlüssel sind an den Backend-Benutzer gebunden (ID und Name beim Ausstellen): ein umgehängtes Operator-Etikett
  oder ein gelöschter und gleichnamig neu angelegter Benutzer macht den Schlüssel ungültig, wie bei OAuth-Freigaben.
  **Update:** `contao:migrate` legt zwei Spalten in `tl_agent_bridge_token` an; vorher ausgestellte Schlüssel werden abgelehnt und
  müssen neu ausgestellt werden. `agent:mcp:token list` zeigt den Benutzer.
- OAuth: ein zweites Einlösen desselben Autorisierungscodes widerruft die ganze Freigabe (wie schon bei Refresh-Tokens), auch wenn
  der Code inzwischen abgelaufen ist; eingelöste Codes bleiben dafür gespeichert, solange ihre Freigabe gilt.
- `version:restore` schreibt Passwörter, 2FA-Daten, Felder auf `token` und Spalten ohne Felddefinition nicht mehr zurück (`skipped_fields`), bei virtuellen Token-Feldern mit anderem Wert Exit 3: eine alte Version aktiviert kein altes Passwort. `undo` stellt einen gelöschten Datensatz weiter unverändert her.
- Newsletter, Kommentare, Hintergrundaufträge gemessen und abgedeckt: `tl_newsletter_recipients` und `tl_job` sind nur lesbar
  (Exit 3), `tl_newsletter_deny_list` und `tl_comments_notify` weder lesbar noch schreibbar; ein Verteiler mit Abonnenten lässt sich
  nicht löschen. Der Versandstatus eines Newsletters (`sent`, `date`) und die Benachrichtigungsmarken eines Kommentars (`notified`,
  `notifiedReply`) bleiben bei `version:restore` stehen (`skipped_fields`). Kein Befehl und kein MCP-Werkzeug versendet einen Newsletter.
- Kommentare freigeben oder beantworten benachrichtigt die Abonnenten: `record:update` und `record:visibility` an `tl_comments` enden
  ohne `--force` mit Exit 4 `conflict` (`fields.mails` nennt die Anzahl), auch mit `--dry-run`, der dafür vollständig bis zum
  `onsubmit_callback` läuft und die Mails zählt und verwirft. `tl_job` (Contao 5.7) zeigt Art, Status und Zeitpunkt, nicht `jobData`.

### Behoben
- Löschschutz und `file:usages`: UUID-Text in Dateifeldern wird ohne Rücksicht auf Groß-/Kleinschreibung gefunden; virtuelle
  Mehrfach-Dateifelder (Contao 5.7, Liste serialisiert im JSON) zählen; Felder mit `sql` und `targetColumn` werden wie in
  Contao in ihrer eigenen Spalte gesucht.
- Schreibbefehle und Probeläufe lehnen Tabellen ohne Transaktionen (MyISAM, Aria) vor dem ersten Schreiben ab (Exit 3 `denied`);
  ein Probelauf von `record:delete` hätte dort wirklich gelöscht.
- OAuth: der Token-Endpunkt ruft die Client-Beschreibung nur noch für Clients ab, denen ein Administrator schon eine Freigabe
  erteilt hat; andere erhalten 401 `invalid_client` ohne Abruf nach außen.
- `event:search` scheitert nicht mehr, wenn eine Installation `location`, `address` oder `teaser` der Termine entfernt hat; die
  Werte sind dann leer, `--place` sucht im verbliebenen Feld.
- `log:list --search` sucht im geschwärzten Text: geschwärzte Werte lassen sich weder finden noch über Trefferzahl oder `more` erraten; kein Vorfilter mehr auf dem Rohtext.
- Ein abgelehnter `file:upload --overwrite` lässt `tl_files.lastModified` unverändert (vorher NULL).
- `file:move` benannte Dateien und Ordner in Namen mit aktivem Segment um (`bild.php.jpg`), die `file:upload` sperrt. Jetzt Exit 2.
- Eine Liste in einem Einzelwert-Feld (`text`, `textarea`, `select`, `radio`, `checkbox` ohne `eval.multiple`, `radioTable`) wurde serialisiert
  gespeichert (`{"title":[]}` → `a:0:{}`, Pflichtprüfung umgangen). Jetzt Exit 2.
- RSCE-Unterfelder mit `inputType=password`, `eval.hideInput` oder `eval.doNotShow` und Passwort-Hashes in
  `tl_event_registration.form_data` wurden im Klartext ausgegeben. Jetzt `[redacted]`, auch in `describe` (Standardwerte, auch unter
  einer geheimen Liste); solche Unterfelder schreibt die Bridge wie Token-Unterfelder nicht.
- `version:list` las Versionen gesperrter Tabellen (`tl_user`, `tl_user_group`, `tl_undo` u. a.). Jetzt Exit 3.
- `agent:undo` eines Standorts (Mitgliederverzeichnis) ohne gespeicherten Wert `published` brauchte kein `--publish`, obwohl die
  Spalte standardmäßig veröffentlicht. Jetzt nötig.
- autolink: das Veröffentlichen eines vorhandenen Regex-Begriffs (`record:visibility --show`, `published`, `stop`, auch mit
  zukünftigem `start`) lief ohne Musterprüfung und ohne `--force`. Jetzt wie beim Ändern des Musters; Zurücknehmen (ausblenden,
  `stop` in der Vergangenheit) bleibt frei.
- MCP-Werkzeug `file_list`: `folder` ist im Schema Pflicht (der Befehl verlangte ihn schon).

## [0.1.0] - 2026-10-18

Erste Version (erste Installation auf einer produktiven Seite). Lizenz LGPL-3.0-or-later wie Contao; der private
Entwicklungsstand davor stand unter MIT.

### Geändert
- PHP-Mindestversion der Bridge jetzt `^8.2` (vorher `^8.1`; `symfony/psr-http-message-bridge` 7.4 verlangt 8.2, produktive Installationen 8.3);
  getestet mit 8.3 und 8.4, Unit-Tests und PHPStan zusätzlich mit 8.2 (CI). Neue Pflichtabhängigkeiten für MCP: `mcp/sdk` `~0.8.1`, `nyholm/psr7` `^1.8`,
  `symfony/psr-http-message-bridge` `^7.4`, `symfony/rate-limiter` und `symfony/lock` (je `^6.4 || ^7.0`). Vor dem Update auf einer
  Installation `composer update mandrael/contao-agent-bridge --with-dependencies` die Liste der mitgehobenen Pakete ansehen.
- Formulareinsendungen (`terminal42/contao-leads`): `tl_lead_data.name` (Feldname) und `field_id`, `tl_lead.created` und
  `language` sind lesbar (vorher verborgen, weil ohne Eingabefeld); Werte bleiben geschwärzt wie bisher, `post_data` verborgen.

### Behoben
- Mehrfachauswahl, die Contao als Komma-Text speichert (`eval.csv`, z. B. `countryselect_exclude` aus
  `codefog/contao-countryselect`, `tl_node.languages`): `record:get` lieferte `"FR,IT"`, `record:create` mit derselben Payload
  endete mit Exit 2 („Ungültige Auswahl“). Jetzt liefert `record:get` eine Liste. Gefunden in der Abdeckungsmatrix (Formular-Erweiterungen).
- Vorschau-Links, Undo-, Versions- und Opt-in-Daten (`tl_preview_link`, `tl_undo`, `tl_version`, `tl_opt_in`,
  `tl_opt_in_related`) waren nur beim Lesen gesperrt: `record:update`/`delete` auf `tl_preview_link` liefen, `version:restore`
  endete mit Exit 4. Jetzt jeder Schreibweg einschließlich `agent:undo` Exit 3; ebenso `record:delete`, dessen Kaskade Zeilen
  einer gesperrten Tabelle mitlöschen würde (vor jedem Schreiben). Gefunden in der Abdeckungsmatrix.
- `rootPageDependentSelect` (Modul „seitenabhängige Module“, Contao 5.3): ein leerer Wert (`null`/`""`, wie `record:get` ihn
  liefert) endete mit Exit 1 (TypeError im `save_callback`); die Bridge postet jetzt eine leere Liste wie das Backend.
  Gefunden in der Abdeckungsmatrix (Fixtures für bisher fehlende Typen).
  `record:get` liefert das Feld als Zuordnung Startseite → Modul (Rundlauf byte-gleich); ein leerer Wert auf einer nie
  gefüllten Spalte bleibt `NULL` statt `a:0:{}`.
- `rowWizard` (Contao 5.7, Zielbild courseDates): strenge Vorprüfung vor Contao. Unbekannte Spalten verwarf das Widget still,
  ein Objekt statt einer Liste wurde umgedeutet, ein String oder `null` endete mit Exit 1 (TypeError). Jetzt Exit 2
  `invalid_input` mit Pfad (`data[0].foo`); `null` heißt keine Zeile. `describe` nennt je Spalte Format (Datum/Zeit als Text),
  Optionen und Pflicht. `RowWizardTest` mit Rundlauf byte-gleich und Gegenprobe.
  Nachgeschärft: jede Zeile muss jede Spalte nennen (das Widget setzte fehlende still auf null), Zellen nur
  Einzelwerte (Listen nur bei Mehrfachauswahl), `min`/`max` und `enable` geprüft, Prüfung schon vor dem Anlegen; Felder mit
  anderen als Text-, Auswahl- und Checkbox-Spalten (Datei, Seite, Picker, verschachtelt, nur Callback) sind gesperrt
  (`unsupported_widget`), weil Pfad- und Mount-Prüfung an ihnen vorbeiliefe. `describe` mit gruppierten Optionen, `"1"` für
  Checkboxen, Zeilengrenzen.
  Außerdem: Mehrfachspalten nur als Liste (auch Text mit `size`), leere Pflicht-Mehrfachzelle abgelehnt, ausgeschaltete
  Checkbox und `enable` werden wie im Backend nicht gepostet (gespeichert `null` statt `""`), Spalten auch aus `eval.fields`,
  Datei-UUIDs in gesperrten Zeilenfeldern beim Lesen als Text.

### Geändert
- Testinstanzen auf neuere Paketstände (05.10.2026): `mandrael/contao-autolink` 0.5.4,
  `mandrael/contao-member-directory` 0.10.2, `numero2/contao-opengraph3` 4.3.10 (c53) / 5.0.0 (c57), `terminal42/contao-leads`
  3.2.1 (c53) / 3.3.0 (c57). Ab autolink 0.5.4 lehnt das Bundle ein ungültiges Regex-Muster selbst ab: anderer Fehlertext, Exit 2
  `validation` und `--force`-Pflicht der Bridge bleiben; `EigeneBundlesTest::testAutolinkRegexMustCompileAndNeedsForce` prüft
  beide Meldungen (Bridge-Text bis 0.5.3, Bundle-Text ab 0.5.4).

### Hinzugefügt
- OAuth am MCP-Endpunkt, nur mit `agent_bridge.mcp.oauth.enabled: true` neben `agent_bridge.mcp.enabled` (Standard aus,
  wirkt nach `cache:clear`): Autorisierungsserver mit Authorization Code und PKCE (S256), Client-Beschreibung per CIMD nur von
  `agent_bridge.mcp.oauth.client_hosts` (Standard `claude.ai`), Metadaten (RFC 9728, RFC 8414), Freigabeseite im Contao-Backend (Login
  samt Zwei-Faktor, nur Administratoren mit Operator, CSRF, `iss`) und Token-Endpunkt `/_agent-bridge/oauth/token`. Access-Token
  (`abo_`, 1 Stunde) und Refresh-Token (30 Tage, rollierend, Wiederverwendung widerruft die Freigabe) liegen nur als SHA-256 in der
  Datenbank; der MCP-Endpunkt nimmt sie neben den festen Schlüsseln (`abm_`) an (401 mit `WWW-Authenticate`, 403 `insufficient_scope`).
  Pflichtparameter `agent_bridge.mcp.oauth.issuer` (`https://<host>[:port]`), `grant_days` 1 bis 1826 (Standard 90). Neuer Befehl
  `agent:mcp:oauth list|revoke <grant_id>` (nie als MCP-Werkzeug). Mit Claude Code 2.1.290 belegt; claude.ai, Handy und Cowork
  stehen aus. Neue Pflichtabhängigkeit `league/oauth2-server` `^9.4` (zieht `league/event`, `defuse/php-encryption`,
  `paragonie/random_compat`) und zwei neue Tabellen `tl_agent_bridge_oauth`, `tl_agent_bridge_oauth_token` (`contao:migrate`).
  Dokumentiert in README (Abschnitt „MCP über HTTPS“), SKILL und `docs/grenzen.md`.
- MCP über HTTPS im Kern: Route
  `/_agent-bridge/mcp` nur mit `agent_bridge.mcp.enabled: true` (Standard aus, wirkt nach `cache:clear`), 29 Werkzeuge aus fester
  Positivliste (`booking_list`, `nc_show`, `nc_check` nur mit der jeweiligen Erweiterung), argv baut nur der Server, Ausführung
  als Unterprozess mit bereinigter Umgebung, Zeitlimit 120 s und Schreibsperre im Kind (`flock`, `timeout`), Ausgabe höchstens
  8 MB. Zugangsschlüssel in der Tabelle `tl_agent_bridge_token` (nur SHA-256), verwaltet mit `agent:mcp:token create|list|revoke`,
  nur für Operatoren mit Administrator-Benutzer, bei jeder Anfrage erneut geprüft. Grenzen: nur HTTPS (`require_https`), Host- und
  Origin-Liste, Körper höchstens 1 MB, keine Cookies, `Cache-Control: no-store`, Ratenbegrenzung (20 Fehlversuche je IP in
  15 Minuten, 120 Aufrufe je Schlüssel und Minute), `--force`/`--publish` nur mit `allow_force`/`allow_publish`. Nicht als
  Werkzeug: `file:upload`, `template:put`, `template:create`. Mit Claude Code und dem MCP-Client von Codex belegt (README,
  Abschnitt „MCP über HTTPS“; SKILL und `docs/grenzen.md` ergänzt).
- Eigene Bundles, Kern-Code, je aktiv nur mit dem Bundle:
  `mandrael/contao-autolink`: Schreiben in `tl_autolink`, nach dem der Begriff `regex=1` hat und sich `regex` oder `tag` ändern
  (auch `create` und `--dry-run`), braucht ein kompilierbares Muster (sonst Exit 2 `validation` am Feld `tag`) und `--force`
  (sonst Exit 3 `denied`); ebenso `agent:undo` mit Begriffen `regex=1` (vor dem Undo, Eintrag bleibt); ein Muster, das schon an
  leerem Text scheitert (Backtracking/JIT), → Exit 2 mit eigener Meldung; geprüft gegen die Zeile unter Sperre;
  `src/Service/AutolinkGuard.php`. `mandrael/contao-maplibre`: nach jedem wirksamen Schreiben in `tl_maplibre_location` (update,
  visibility, create, move, version:restore mit Änderung; delete, undo) werden nach dem Commit die Cache-Tags aller
  Kartenelemente (`tl_content.type = maplibre_map`) invalidiert; `src/Service/MaplibreCache.php`.
  `mandrael/contao-confirm-member-email-change`: E-Mail-Änderung an `tl_member` (update, version:restore) bei offenem
  Bestätigungslink oder gültigem Widerrufsanker → Exit 4 (`confirmation_links`, `revoke_anchor`), `--force` schreibt; ändert der
  `onsubmit_callback` des Bundles (Schalter „E-Mail als Benutzername“) den Anmeldenamen beim Bearbeiten → Exit 4 ohne `--force`,
  sonst `side_effects.username_changed: true` (beim Anlegen nur die Meldung; nur mit eingeschaltetem Schalter; der neue Name nur in
  `changed`, nicht in `values`), der Probelauf nennt `side_effects.username_may_change: true`; `version:restore` meldet einen
  zurückgesetzten Anmeldenamen ebenso; Gültigkeit offener Links wie das Bundle (`strtotime('-24 hours')`);
  `src/Service/MemberEmailGuard.php`. Allgemein: Schreibantworten nennen
  `warnings.contao_messages` (Fehlermeldungen aus `Message::addError()` beim Speichern, z. B. fehlgeschlagenes Geocoding) und
  `warnings.emptied_fields` (gesendete, nicht leere Felder, die danach leer sind). `DcAgent::$beforeSubmit` erhält die zu
  speichernden Werte. Integrationstest `EigeneBundlesTest` (c53, c57, Gegenproben); Matrix `eigeneMatrix()` nachgezogen (Regex
  `gesperrt`, Seitencache maplibre `ok`, neue Zeile `rundlauf-leere-liste`). SKILL DE/EN, README DE/EN, `docs/grenzen.md`
  (auch Dateifelder, autolink-Cache, Waisen, Wurzel, Inline-Marker, form-csrf-fix).
- Lücken bei verbreiteten Erweiterungen (gemessen im dritten Instanzpaar mit opengraph3 4.3.10/Leads 3.2.1 unter 5.3 und opengraph3 5.0.0/Leads 3.3.0 unter 5.7).
  `og_properties` (`numero2/contao-opengraph3`): Lesen als Liste `{property, value}`, Schreiben in die POST-Form des Widgets
  (`src/Service/OpenGraphProperties.php`), strenge Vorprüfung gegen den Katalog des `og_type` (Exit 2), `og_type`-Wechsel, der
  gespeicherte Zeilen außerhalb des neuen Typs ließe, Exit 4 `outside_og_type`; `describe` mit Format und `properties` je Typ; nur
  die beiden gemessenen Widget-Klassen, jede andere `unsupported_widget`. Vorher speicherte ein Rundlauf unter 5.7 still `NULL`.
  Leads (`terminal42/contao-leads`): `tl_lead`, `tl_lead_data`, `tl_lead_export` nur lesbar (`READ_ONLY_TABLES` jetzt mit Grund je
  Tabelle), `value`/`label` von Passwortfeldern und Feldern auf `token` geschwärzt, als Filter Exit 3; `main_id`, `form_id`,
  `member_id` lesbar; Upload-UUIDs in `tl_lead_data.value` zählen in `file:usages` und im Löschschutz; `tl_form.leadEnabled`,
  `leadMain`, `leadPeriod`, `leadPurgeUploads` ändern (auch `version:restore`) nur mit `--force` (Exit 4 `lead_purge`).
  Kommentar zum MultiColumnWizard korrigiert. Testdaten `tests/live/prod-testdaten.sh`, Integrationstest
  `ProdLueckenTest` mit Gegenproben, Unit-Test `OpenGraphPropertiesTest`, Matrixzeilen `prodMatrix()` in `tests/live/coverage.php`.
  SKILL DE/EN, README DE/EN, `docs/grenzen.md` (auch `group`-Widget, Leads-Grenzen, Fehler von opengraph3 4.3.10 mit
  Datums-Properties unter Contao 5). `tests/live/settings-switch/aufbauen.sh` lässt auch weitere Testinstanzen zu
  (`TemplateSwitchTest` scheiterte dort sonst mit Exit 2). Nachgeschärft: Schwärzung von Einsendungen
  fail-closed auch nach gelöschtem oder umgestelltem Formularfeld, gelöschtem Formular und bei Passwort-Hashes (eine Abfrage je
  Liste); `file:usages` nennt geschwärzte Einsendungszeilen nicht; `create` (auch Kopie) und `agent:undo` von Formularen mit
  aktiver Lead-Frist nur mit `--force`; `{}` als `og_properties` Exit 2 (`readJson()` markiert leere Objekte); numerische
  Entities im 5.0.0-Unterfeld `og_description` byte-gleich; Widget-Klasse mit führendem Backslash einheitlich erkannt;
  `ProdLueckenTest` räumt `tl_version` auf und schlägt bei fehlenden Testdaten fehl statt zu überspringen.
- Token-Felder und MultiColumnWizard: Felder, deren Name auf `token` endet (Groß-/Kleinschreibung
  egal, auch virtuelle Felder und Spalten ohne DCA): nie lesbar (`record:get/list`, als Filter Exit 3, `--palette`, Schreibantworten
  nur als Name, `file:usages` ohne Zeile und Anzahl, Löschschutz zählt weiter), nie schreibbar (Exit 3, `fields`: `secret`, bei
  `create` vor INSERT); Schlüssel auf `token` in `form_data` und `rsce_data` als `[redacted]`, RSCE-Unterfelder auf `token` in der
  Eingabe Exit 3; `describe` und `agent:inventory` ohne Standardwert und Optionen verborgener Felder, `describe` mit `reason`.
  Unique-Verletzungen melden keinen Datenbanktext; `Duplicate entry '…'` wird in jeder Fehlerausgabe und in `log:list` geschwärzt.
  Sofortsperre MultiColumnWizard: `inputType` `multiColumnWizard`/`multiColumnEditor`, `eval.columnFields` oder ein `inputType` ohne
  Widget-Klasse → Schreiben Exit 3 (`unsupported_widget`), auch `create` vor INSERT und `--dry-run`; `describe` `writable: false`;
  `record:get --palette` neu mit `locked_fields`; RSCE-Typen mit mehrspaltigem Unterfeld sperren `rsce_data` und das Anlegen.
  Lesen unverändert (Text), `undo`/`version:restore` roh erlaubt. Unit-Test `tests/Service/TokenAndWidgetLockTest.php`,
  Integrationstest `TokenAndWidgetLockTest` (Test-DCA `tests/live/tok-dca-tl_news.php`, RSCE-Typen `tests/live/tok-rsce/`).
  SKILL DE/EN, README DE/EN, `docs/grenzen.md`. Nachgeschärft: `rsce_data` ohne Konfiguration und nicht
  dekodierbarer Text schwärzen Token-Schlüssel; `file:usages` übergeht Verweise nur unter Token-Schlüsseln in `rsce_data`;
  `agent:inventory` ohne `default`, `options` und SQL-Standard aller verborgenen Felder; Unique-Verletzung ohne Index (kein
  Teilstring des Datenbanktexts); Widget-Prüfung zusätzlich nach den `onload_callback`s (bei `create` vor INSERT); RSCE-Unterfelder
  mit Widget ohne Klasse sperren den Typ; RSCE-Listen mit gespeicherten Tokens nur unverändert schreibbar (Änderung Exit 3, keine Übernahme nach Position).
  Integrationstest mit Gegenproben je Erkennung, `onload`-Umbau, virtuellen Feldern (5.7), `inventory`, robustem Aufräumen.
- Feldverschiebung durch Erweiterungen: `agent:undo` mit Spalten,
  die es nicht mehr gibt (auch in Kindzeilen) → Exit 4 vor dem Core-Aufruf, Undo-Eintrag bleibt; `--force` (neu an `undo`) stellt her
  und nennt `dropped_fields`; fehlt eine Tabelle des Eintrags ganz, immer Exit 4 (`missing_table`). `agent:version:restore` neu mit `--dry-run` und `--force`: `dropped_fields`, `reset_fields`,
  `skipped_fields` vorab ermittelt wie `Versions::restore()` (nach den `onload_callback`s, mit Datensatzrecht auch im Probelauf;
  eindeutige Felder, deren heutiger Wert geleert würde, zählen zu `reset_fields`); nicht leere `reset_fields` → Exit 4. Undo mit
  ganz entfernter Tabelle → ebenfalls Exit 4. Contao 5.7: Speichern in Tabellen
  mit virtuellen Feldern, deren JSON-Zielspalte Schlüssel ohne virtuelle Felddefinition enthält (Feldmenge wie `DcaExtractor`) → Exit 4, `--force` (an `update`,
  `visibility`, `create` jetzt auch außerhalb von `tl_member`) speichert und nennt `dropped_fields`; die Fehlermeldungen nennen,
  wofür `--force` jeweils gilt. `record:get --palette` nennt `not_in_payload` (gespeicherte Felder und Spalten ohne DCA außerhalb der
  Nutzlast, Wert nicht NULL und nicht leer), `not_in_payload_empty` (leerer Text), `not_in_payload_count`, ohne verborgene Felder,
  und `do_not_copy` (`doNotCopy` und `fallback`). Keine Pflichtfeld-Warnung bei `update` (wäre Nachbau der Widget-Validierung; Grenze dokumentiert).
  SKILL DE/EN (nach Erweiterungsinstallation `describe` neu lesen, Kopie-Listen, Verlust bei Rücknahme), README DE/EN,
  `docs/grenzen.md` (auch hängende Symlinks nach `composer remove`). Test `FieldShiftTest` (Test-DCA `tests/live/fs-dca-tl_news.php`).
- Mitglieder und Member Directory (`mandrael/contao-member-directory`, optional; Kern-Code):
  `--publish` an `record:update`, `create`, `visibility`, `move`, `agent:undo`, `version:restore`: Änderungen an `dirPublish`,
  `disable`, `start`, `stop`, `groups`, `dirAccessSetup`, `login`, neue Standorte ohne `published` oder mit wahrem Wert, Verschieben
  eines Standorts und Wiederherstellen veröffentlichter Stände ohne die Option → Exit 2 (Zurücknehmen geht immer). Verglichen wird
  der Wert, den das Widget speichert (Schalter nur `true`/`false`/`1`/`0`, `groups` nur IDs), gegen den Stand unter `FOR UPDATE`.
  Anträge (`dirApplication`): Standorte, `undo` und Versionen mit anderem Antragsstatus → Exit 3; `dirApplication` lesbar.
  `tl_member` immer unter dem Modul `member` (auch `undo`). Newsletter-Schutz (auch ohne Bundle): Würde das Speichern eines
  Mitglieds Abos anlegen, löschen, umschreiben, aktivieren oder deaktivieren → Exit 4 vor dem Speichern (neu `DcAgent::beforeSubmit`),
  `--force` an `update`/`visibility` führt aus und meldet `newsletter_changes`; `disable` wird nur für `onload` mit dem gespeicherten
  Wert gepostet. `record:delete tl_member` mit Mitgliederordner oder Abos → Exit 4 mit `files`, `bytes`, `folder`,
  `newsletter_recipients`, mit `--force` `files_lost`/`newsletter_lost`; Fehler nach dem Ordner-Callback → Exit 1 `inconsistent`
  mit Stand vorher/nachher. `HttpRequestCounter` (Dekorator um `http_client`): `http_requests` je Host in jeder Antwort, im
  Probelauf gesperrt (`http_blocked`, Exit 2 `dry_run_network`, auch wenn ein Callback die Anfrage abfängt; ohne Zähler scheitert
  der Probelauf); Probelauf meldet `geocoding`. Nachgeschärft: `agent:undo` eines Mitglieds ohne `--publish` nur, wenn es
  ganz zurückgenommen ist; Datumswerte gleicher Formatgenauigkeit werden nicht gepostet (keine gekürzten Sekunden);
  `record:create --force` für `tl_member`; Standort-Löschen liest die Zeile mit `FOR UPDATE`. Abhängigkeiten
  `symfony/http-client`, `symfony/http-client-contracts`. Tests: `MemberDirectoryTest` (5.3 und 5.7), `HttpRequestCounterTest`,
  Abdeckungsmatrix `member-directory`; Testdaten `tests/live/md-testdaten.sh`, `md-reset.sh`. Doku: SKILL, README, `docs/grenzen.md`.
- Auffindbarkeit für fremde Agenten: `ConsoleHintListener` (`ConsoleEvents::TERMINATE`) gibt nach `cache:clear`, `cache:warmup`,
  `fos:httpcache:clear`, `contao:automator`, `about` und nach schreibendem SQL (`dbal:run-sql`, `doctrine:query:sql`, Heuristik auf
  `tl_`-Tabellen) eine Zeile auf stderr aus (nur Exit 0, nie unter `-q`, nicht in Composer-Skripten, stdout und Exit-Code unverändert);
  abschaltbar mit `agent_bridge.console_hint: false` (wirkt nach dem nächsten Container-Neubau). `agent:skill` beginnt in `list` mit
  „START HERE“; `agent:skill --snippet [--lang] [--format=json]` gibt einen Absatz für `CLAUDE.md`/`AGENTS.md` aus (Projektpfad,
  PHP-Binary, nur Operator-Etiketten). composer.json: englische Beschreibung, `keywords`. Cron-Aufrufe mit `>/dev/null` erhalten eine
  stderr-Zeile: `-q` anhängen. Tests: `ConsoleHintListenerTest`, `SkillCommandTest`, Integrationstest `ConsoleHintTest` (5.3 und 5.7).
- Templates, Doku: SKILL DE/EN Abschnitt „Templates“ (Schalter, Ändern mit Probelauf und Prüfsumme, Neuanlage, Rückweg,
  Syntaxprüfung ist kein Sicherheitsfilter, Code-Felder nur auf ausdrücklichen Auftrag).
- Templates anlegen: `agent:template:create <pfad> --from=<name> [--dry-run]` legt eine neue Datei an (Inhalt roh über stdin,
  sonst Kopie der Kern-Vorlage, die über Contaos Hierarchie gefunden wird, nie über einen Pfad). Bedingungen wie bei `put` (Admin,
  Schalter frisch, Muster, kein Symlink), dazu: nur in vorhandenen Ordnern (kein `mkdir`); `.html5` nur in `templates/` oder einem
  Theme-Ordner aus `tl_theme.templates`, Name `<from>.html5` oder `<from>_<name>.html5`; `.html.twig` nur als
  `templates/<from>.html.twig` oder Variante `templates/<from>/<name>.html.twig`; vor Contao 5.7 nur ohne aktives APCu (sonst Exit 2). Datei
  vorhanden → Exit 2 (`put` benutzen), unbekanntes `--from` → Exit 2. Exklusiv per `link()` (Wettlauf → Exit 4), Manifest ohne
  Vorgänger; `template:restore` einer Neuanlage entfernt die Datei. Danach Template-Hierarchie neu (`warmUp(true)` wie das Template
  Studio), Twig- und HTTP-Cache wie bei `put`. Twig-Lint neuer Dateien über den nächsten bekannten Namen der Kennung.
  Integrationstest `TemplateCreateTest` (5.3 und 5.7).
  Nachgeschärft: `restore` einer Neuanlage verschiebt die Datei atomar in die Sicherung und prüft dort (fremde Fassung → zurück,
  Exit 4); `--from` und `template:get` nehmen die aktive Kern-Fassung (erste der Kette), Quelle per `realpath` in `vendor/`, nicht
  lesbar → Exit 1; gespeicherte Hierarchie wird nach `warmUp(true)` frisch geprüft (sonst `inconsistent`); Wettlauf beim Anlegen
  einheitlich Exit 4.
- Templates schreiben (nur vorhandene Dateien): `agent:template:put <pfad> --expect-sha256=<sha> [--dry-run]` ersetzt ein
  Template unter `templates/` (Inhalt roh über stdin wie bei `file:upload`), `agent:template:restore <kennung>` stellt den Stand
  davor byte-gleich her. Beide nur für Admin-Operatoren bei offenem Schalter (sonst Exit 3); nur `.html5` und `.html.twig`
  (Kleinbuchstaben, Ziffern, `_`, `-`), nicht `templates/bundles/`, `be_*`, `backend/`, kein Symlink (auch nicht `templates/`
  selbst), jedes Segment genau so vorhanden ohne zweite Schreibweise, Datei vorhanden (sonst Exit 2). Ablauf unter `flock`:
  Prüfsumme (`--expect-sha256` Pflicht außer im Probelauf, falsch → Exit 4), Teildatei im Zielordner mit Modus, Gruppe und
  Eigentümer der alten Datei, Lint (`php -l` mit `PHP_BINARY`, Twig-Parser in Contaos Umgebung samt dynamischem `extends`;
  Fehler → Exit 2, Datei unverändert), Schalter erneut, Sicherung mit Manifest unter `var/agent-bridge/template-backups/<kennung>/`,
  `rename()`, dann ganzer Twig-Cache, OPcache der Datei (nur CLI), 3 s Wartezeit (FPM `revalidate_freq`), gemeinsamer
  HTTP-Cache ganz geleert; Protokoll in `tl_log` (Kanal FILES) mit Operator. `restore` nur per Kennung aus dem Manifest, nie per
  Pfad, nur wenn die Datei noch den von der Bridge geschriebenen Stand hat (sonst Exit 4), ohne Lint-Abbruch, mit eigener
  Sicherung. `--dry-run` liefert Diff (`diff -u`) und Lint-Ergebnis. Upload-Sperre: `html5`, `twig`, `tpl` gelten in
  `file:upload` als aktive Inhalte. Integrationstest `TemplateWriteTest` (5.3 und 5.7): Frontend vorher gewärmt (`fresh`), danach
  `miss` mit neuem Inhalt für `.html5` und Twig; Hilfen für den Schalter in `SwitchFormTrait` (auch für `TemplateSwitchTest`).
  Nachgeschärft: Sicherung vor den Schlussprüfungen, danach unmittelbar vor `rename()` Pfad, Prüfsumme und Schalter (frisch aus
  `localconfig.php`, `TemplateSwitch::isOpenNow()`), bei Abweichung Sicherung entfernt; Twig-Lint kompiliert wie `lint:twig`;
  Fehler beim Leeren von Twig- oder HTTP-Cache nach dem Austausch → Exit 1 `inconsistent` mit Kennung und sha256; `writable` in
  `template:list/get` folgt demselben Muster wie `put` (`TemplateReader::WRITABLE_PATTERN`).
- Template-Schalter: Systemeinstellungen, Abschnitt „Agent Bridge“, Feld „Templates schreiben erlaubt bis“ (`agentBridgeTemplatesUntil`,
  Datum und Uhrzeit, leer = aus, Übersetzungen DE/EN). Ein `save_callback` lehnt Änderungen durch Nicht-Admins ab (andere Einstellungen
  speichern sie weiter) und Zeitpunkte mehr als 7 Tage im Voraus für alle. Die Bridge liest den Wert nur: `agent:template:list` zeigt
  `writeSwitch` mit `enabled`, `until` (ISO 8601), `source` (`settings`, `config` oder `null`) und `note`; aus `contao.localconfig`
  gilt er als aus. `TemplateSwitch::isOpen()` für die Schreibbefehle. Integrationstest `TemplateSwitchTest` über das echte
  Backend (Admin, Nicht-Admin mit nur dem Modul „Einstellungen“, angelegt von `tests/live/settings-switch/aufbauen.sh`); `be.py`
  wählt die Zugangsdatei über `BE_CREDS` und gibt mit `page` eine Backend-Seite aus.
- Templates lesen (nur lesend, nur Admin-Operatoren): `agent:template:list` (Dateien unter `templates/` mit Endung `.html5` oder
  `.html.twig`, je Pfad, Typ, SHA-256, Größe, `overridesCore`, `writable` samt Grund; Schalterstand „nicht eingerichtet“) und
  `agent:template:get <pfad> [--with-core]` (Inhalt, SHA-256, Kern-Vorlage aus Contaos Template-Hierarchie als Pfad und Herkunft).
  `FilePath::forBase()` prüft Pfade für eine andere Basis (`templates`) mit denselben Regeln (kein `..`, kein Symlink); für `files`
  unverändert. Redakteur und Benutzer ohne Rechte Exit 3, Pfad außerhalb, Symlink, andere Endung Exit 2. Integrationstest
  `TemplateReadTest` (SHA-256 gegen `sha256sum` im Container). Matrix: neue Zeilen für `templates` (list/get, Rollen, Pfadfehler),
  `tl_image_size`, `tl_image_size_item` und in 5.7 `tl_layout` Typ `modern`.
- Behoben: `record:create`/`update` mit leerer Bildgröße (`record:get` liefert `''`, z. B. `tl_layout.lightboxSize` eines ohne Wert
  angelegten Layouts) endete mit Exit 1 „Cannot assign an empty string to a string offset“; jetzt wie im Formular (drei leere Felder).
- RockSolid Custom Elements, Erkundung und Abdeckung: `describe tl_content|tl_module --type=rsce_<name>` (Formularfelder im Code vorgesehen, ohne Testtyp ungeprüft) erklärt
  Typen mit RSCE-Konfiguration (vorher „Unknown palette“): die Palette mit den Standardfeldern, die RSCE für den Typ baut
  (`generatePalette`), und für `rsce_data` ein `schema` (Feldart, `json`-Format, Pflicht, Standard, Optionen, `dependsOn`,
  Listen mit Unterfeldern, `maxItems`, `minItems` nur als Hinweis, Dateifelder mit Pfad oder UUID) samt `example` im Format von
  `record:get`; Typ nur für die Tabellen, die die Konfiguration unter `types` nennt; Rechte wie im Backend (Typrecht, Feldrecht
  `rsce_data`). Integrationstests für die sechs Testtypen und, wenn `templates/tao` in der Instanz liegt, für alle TAO-Typen. Matrix: die RSCE-Zeilen von „gesperrt“ auf das heutige Verhalten (`describe`, `rsce-lesen`, `rsce-bytes`,
  `rsce-feld`, `rsce-liste`, `rsce-maxitems`, `rsce-eintrag-unvollstaendig`, `rsce-dropped`), Nachweis per SQL gegen die
  Backend-Referenz; gesperrt bleiben rohes `rsce_data` als Text und der Typwechsel. Matrix 5.3: 1065 Zeilen, 5.7: 1058, ohne `fehler` und `offen`. SKILL (DE/EN) mit RSCE als Ablauf, README
  und `docs/grenzen.md` nachgezogen.
- RockSolid Custom Elements, Lesen und Schreiben: `record:get` (auch `--palette` und `record:list`) gibt `rsce_data` eines
  `rsce_*`-Typs mit Konfiguration als Objekt aus (alle Felder der Konfiguration, ohne Wert `null`; Listen als Arrays, Dateien als
  `{uuid, path}`, Mehrfachwerte und Bildgröße als Arrays, Checkbox bool; Altschlüssel roh). `record:update` und `record:create`
  nehmen dieses Objekt: Zusammenführen Schlüssel für Schlüssel mit dem Stand unter `FOR UPDATE`, Listen ganz ersetzen (jeder Eintrag
  vollständig, sonst Exit 2 mit Pfad), unbekannte Schlüssel und Listen über `maxItems` (auch 0) → Exit 2, `minItems` ungeprüft
  wie in RSCE. Neu zugewiesene Dateien nur aus den Filemounts des Benutzers (Exit 3), unveränderte Dateien desselben
  Feldpfads ungeprüft; Typ, Basis und `dependsOn`-Spalten aus der Zeile unter `FOR UPDATE`; `dependsOn` an Gruppen → Exit 2.
  `dependsOn` wie das Backend-JavaScript (einziger Nachbau, `CustomElementData`); was nicht gespeichert wird bzw. würde, steht
  in `dropped`, auch mit `--dry-run`. Zweistufig ohne Nachbau der Feldarten: erst Struktur (`FORM_FIELDS[]`), dann Werte über
  `toPost()` mit der von RSCE gebauten DCA; das Ergebnis ist byte-gleich zur Backend-Speicherung. Ohne Feldrecht `rsce_data` Exit 3. Integrationstests auf 5.3 und 5.7
  gegen die Backend-Referenz, dazu ein TAO-Rundlauf (übersprungen ohne `templates/tao`) und ein Unit-Test für `dependsOn`.
  Testinstanzen mit Begleitpaketen (icon-picker 2.1.3, columns 2.1.3, frontend-helper 2.3.4).

- Abdeckung Notification Center und RSCE (Testwerkzeug und Doku, kein Bundle-Code): Die Matrix (`tests/live/run.sh`,
  `docs/abdeckung.tsv`) führt `tl_nc_gateway` als `gesperrt` (Exit 3, Tabellen und AUTO_INCREMENT unverändert) statt im
  Lebenszyklus, `agent:nc:show`/`nc:check` (Admin ok; Redakteur und Benutzer ohne Modul `nc_notifications` `verweigert`;
  Redakteur mit Modul sieht Details nur sichtbarer Tabellen), den Löschschutz (Exit 4 ohne `--force`, mit `--force` und
  `agent:undo`, hängender Verweis) und je `rsce_*`-Typ der Instanz `lesen` ok, `create` und `update-rsce-data` `gesperrt`.
  Ohne `fehler` und ohne `offen`. `docs/grenzen.md`, SKILL und README (DE/EN) nachgezogen.
- RockSolid Custom Elements, Schreibsperre: `record:update`, `record:create` und `record:visibility` lehnen in jeder Tabelle
  `rsce_data` und `rsce_field_*` in der Nutzlast, einen Typwechsel auf, weg von oder zwischen `rsce_*` und das Anlegen eines
  `rsce_*`-Typs mit Exit 2 `invalid_input` ab (RSCE 2.5.1 hätte `rsce_data` als `{}` gespeichert). Der Typ wird so verglichen,
  wie Contao ihn speichert (getrimmt, `null` als leer, nicht skalar → Exit 2); `create` wird vor dem INSERT abgelehnt. Lesen bleibt erlaubt; andere
  Felder, Sichtbarkeit, Verschieben, Löschen mit Undo und `version:restore` lassen `rsce_data` byte-gleich (Integrationstest
  `RsceTest`). Testvorlagen `tests/live/rsce-templates/` (sechs Typen, darunter ein Modul) samt Backend-Referenz `referenz-rsce_data.json`.
- Notification Center (nur mit `terminal42/notification_center` registriert): `agent:nc:show <id> --operator=` zeigt
  Benachrichtigung, Nachrichten (Gateway, `published`, Zeitraum, aktiv), Sprachen (ohne `--with-text` nur Sprache, Fallback,
  Modus und ob Empfänger gesetzt sind; Gateway-Details nur mit Modul `nc_gateways`), Verwender (Formulare, Module, Termine,
  markocupic-Kalender, fail-safe jedes Auswahlfeld auf `…notification`; aus Modulen ohne Recht nur `counts`) und Tokens je Feldkontext, bei Formularen mit
  `form_<feld>`. `agent:nc:check [<id>] --operator=` prüft ohne Versand: `unknown_token`/`unverified_token`, ausgeblendete oder
  abgelaufene Nachricht, keine aktive Nachricht, Nachricht ohne Sprache, Fallback oder Gateway, Sprache ohne Empfänger,
  unbekannter Typ, Typ passt nicht zum Verwender, hängende Verweise; Exit 0 auch mit Befunden. Beide verlangen das Modul
  `nc_notifications`.
  Löschschutz: `record:delete tl_nc_notification` einer verwendeten Benachrichtigung endet mit Exit 4 `conflict` (Anzahl je
  Tabelle, auch im Probelauf, gezählt ohne Rechtefilter nach Contaos Löschrecht); neue Option `--force` (nur dort, sonst
  Exit 2), Antwort mit `usages`. Schreibantworten an `tl_nc_language` melden `side_effects` (Fallback einer anderen Sprache
  per SQL zurückgesetzt). `tl_nc_gateway` ist für Agenten nur lesbar (Schreiben, Löschen, Undo: Exit 3).
- Describe-Korrekturen und Lösch-Probelauf: `agent:record:delete --dry-run` führt `delete()` samt Kaskade über `ctable` in der
  Transaktion aus, meldet je Tabelle die Zahl der mitgelöschten Zeilen (`cascade`, z. B. `{"tl_event_registration":3}`) und rollt
  zurück (Rechte wie echtes Löschen, Mail-Zähler wie bei anderen Probeläufen); das echte Löschen meldet dieselbe `cascade`.
  `describe` erkennt Legenden mit jedem Suffix (`{expert_legend:collapsed}`, nicht nur `:hide`) und meldet `writable: false`
  für Widgets, die nichts übermitteln (`dcaWizard`, ermittelt an der Widget-Klasse); `record:get --palette` lässt solche
  Felder weg statt `null` auszugeben. `tl_node.tags` und 5.7-Felder mit `targetColumn` bleiben schreibbar.
- Dateien lesen: `agent:file:list`, `agent:file:get` und `agent:file:usages` (direkte und indirekte Verwendung über
  alle `fileTree`-Felder und `rsce_data`, Freitext-Treffer getrennt) mit zentraler Pfadprüfung (`files/` mit Schrägstrich-
  Grenze, kein `..`, kein Symlink); optional `--operator` (Modul `files`, Filemounts). `record:create/update` nehmen für
  Datei-Felder UUID oder Pfad `files/…` und lehnen unbekannte Dateien mit Feldnamen ab; `record:list --where` filtert
  UUID-Spalten (`binary(16)`). Die Auflösung der Datei-Verweise läuft vor Contaos Palettenprüfung: eine unbekannte Datei
  in einem Feld außerhalb der Palette meldet `invalid_input` statt `not_in_palette` (beides Exit 2).
- Dateien schreiben über `DC_Folder` (fop, Filemounts, Feldrechte, Callbacks, Versionen, Protokoll, Symlinks):
  `agent:file:mkdir` (verschachtelt, `--public`), `agent:file:meta` (je Sprache mit dem gespeicherten Wert
  zusammengeführt, Bildausschnitt, `--if-match`), `agent:file:move` (erst Ordner, dann Name; UUID bleibt auch für alle
  Nachfahren; in Contao 5.7 lehnt die Bridge vorher ab, wenn `tl_files` für Quelle oder Ziel nicht zur Platte passt,
  ein Dateiinhalt vom gespeicherten Hash abweicht oder gleiche Dateien gleichen Namens im Ordner liegen; nicht aus oder in
  `.nosync`-Ordner; keine Namensänderung nur in der Schreibweise und kein Ziel, das sich nur darin von einem vorhandenen
  Eintrag unterscheidet, weil Contao dabei ungeprüft überschreibt; der Typ Datei/Ordner kommt immer von der Platte) und
  `agent:file:delete` (verweigert ohne `--force`, solange die Datei, ihr Inhalt oder ein Ordner mit ihr verwendet wird,
  der seinen Inhalt ausliefert, etwa Galerie oder Downloads; Filemounts und andere Ordner-Behälter zählen nicht; Ordner
  mit Inhalt, auch versteckten Dateien, nur mit `--recursive` und dem Recht zum rekursiven Löschen). Upload-Ordner und Mount-Wurzeln sind nie Quelle; Ordner werden immer mit
  ihrem aktuellen Wert für öffentlich und Abgleich gesendet. Keine Transaktion um Dateioperationen: Platte und
  `tl_files` werden nachgelesen, Abweichung = Exit 1 (`inconsistent`) mit dem vorgefundenen Zustand. `--dry-run` prüft
  bis zur letzten Rechteprüfung von Contao (fop, Pfad, Mount). Nach `meta`, `move` und `delete` invalidiert die Bridge
  die Cache-Tags aller Verwender ohne Trefferlimit (über das Backend hinaus, das bei Dateien nichts invalidiert).
  Metadaten werden unter Zeilensperre mit dem gespeicherten Wert zusammengeführt; ein Ordner auf der Platte nimmt nie
  Metadaten an. Scheitert das Umbenennen auf der Platte, laufen keine weiteren Feld-Callbacks (kein `.public` auf
  `__new__`).
- Upload: `agent:file:upload <ordner> <name>` liest die Datei roh von stdin (kein Host-Pfad) und lädt über
  `DC_Folder::move()` mit eigenem Uploader hoch (`FileUpload` scheitert in der Konsole an `is_uploaded_file`): fop f1,
  Filemount, DBAFS, `postUpload`-Hooks (z. B. Bildkompression), Ordner-Hash und Protokoll wie im Backend. Übernimmt
  Contaos Prüfungen (Namensbereinigung, `uploadTypes`, `maxFileSize` ohne `upload_max_filesize`, SVG-Bereinigung,
  Ablehnung bzw. Verkleinerung großer Bilder) und ist strenger: aktive Inhalte (`html`, `htm`, `js`, `exe`, `dmg`, `swf`,
  `php`-Varianten, `phtml`, `phar`) sind immer gesperrt, auch als innere Endung; ein vorhandenes Ziel (auf der Platte
  geprüft, nach der Bereinigung, ohne Beachtung der Schreibweise) nur mit `--overwrite`, dann mit gleicher UUID und
  Cache-Invalidierung der Verwender; geschrieben wird erst nach allen Prüfungen, über eine Nachbardatei mit Umbenennen.
  Die Antwort meldet Pfad nach allen Hooks, Größe vorher/nachher, Maße, SHA-256, `resized`, `compressed` und die
  Meldungen der Hooks als `warnings`; Ordner unter `.nosync` werden abgelehnt. Ist `numero2/contao-proper-filenames`
  aktiv (`checkFilenames`) und würde dessen Bereinigung den Namen ändern, lehnt die Bridge mit dem bereinigten Namen als
  Vorschlag ab (Exit 2, `fields.name`), weil der Hook beim Umbenennen eine vorhandene Datei ungeprüft überschreibt;
  weicht der Pfad nach den Hooks trotzdem ab, Exit 1 (`inconsistent`).
  Nachgeschärft: neue Dateien legt `link()` atomar exklusiv an (gleichzeitige Uploads: genau einer gewinnt, der andere
  Exit 4); `--overwrite` ersetzt nur eine Datei genau dieses Namens; Namensvergleich ohne Beachtung von Schreibweise und
  Unicode-Form (NFC, `mb_strtolower`); die Verkleinerung läuft auf einer Teildatei (Punktdatei im Zielordner, die der
  Abgleich übergeht) vor dem Ersetzen; beim Überschreiben erzwingt die Bridge in 5.7 ein neues Hashen
  (`lastModified` geleert) und prüft danach `tl_files.hash` gegen die Platte; auch neue Dateien invalidieren die
  Verwender ihrer Ordner (Galerie, Downloads); aktive Endungen werden ohne Rand-Leerzeichen verglichen und jede mit
  `php` beginnende gesperrt; Rechte (f1, Mount) vor dem Lesen von stdin.
  `--overwrite` sichert die alte Datei vor dem Ersetzen (harter Link als Punktdatei im Zielordner) und spielt sie samt
  DBAFS-Zeile zurück, wenn danach ein Hook scheitert, die Datei leert oder die Nachprüfung abweicht; ein Ziel, das
  `tl_files` mit anderem Typ führt als die Platte, wird vorab abgelehnt (Exit 2).
- Abdeckung und Doku für Dateien: Abdeckungsmatrix (`tests/live/coverage.php`) um `agent:file:*` erweitert (Admin,
  Redakteur mit Mount `files/acli-test` und ohne f4, Benutzer ohne Rechte; je Befehl ein Nachweis aus Platte, `tl_files`,
  `tl_version`, `tl_log`, `tl_content` und HTTP, Verweigerungen mit Rechtebeleg aus der Datenbank); tote `singleSRC`-UUIDs der
  Demo (`tl_content` ids 174, 177, 179) als `grenze` mit SQL-Beleg. `docs/grenzen.md` mit Dateien aufgeteilt (was geht, was
  gesperrt bleibt, Ursache mit Fundstelle), `SKILL.md`/`SKILL.en.md` mit Abschnitt Dateien und der Regel „Bridge oder Befehl
  fehlt: nicht per SQL, PHP-Skript oder Dateimanipulation ausweichen“, README.
- `agent:skill [--lang=de|en] [--format=text|json]`: gibt die Anleitung (`SKILL.md`/`SKILL.en.md`) des installierten Bundles aus
  dem Paketverzeichnis aus (kein Pfad-Argument), als Klartext mit Kopfzeile aus Bundle- und Contao-Version; `--format=json` im
  üblichen Umschlag. Klartext statt JSON-Umschlag als Standard, weil Agenten den Text als Anleitung lesen.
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
  E-Mail- und IP-Adressen); `SKILL.md`/`SKILL.en.md` für Agenten; Tests
  gleichen die Befehle beider READMEs mit dem Code und mit `list agent` der Instanz ab.
- Abdeckungsmatrix mit unabhängigen Nachweisen: lesbare Felder laut DCA, Rohspalten und virtuelle Felder der Kopie,
  Sollwerte beim Ein- und Ausblenden, unveränderter Datenbestand nach jedem Fehlschlag; `grenze` und `verweigert` nur
  mit Beleg (Pflichtfeld im Original leer bzw. Rechte des Redakteurs).
- Booking (`inspiredminds/contao-event-registration`): `agent:booking:list <termin-id> [--with-data] [--limit=]` mit den
  Zahlen der Erweiterung (belegt, wartend, storniert, frei, voll, Anmeldung möglich, Fristen; Haupttermin bei changelanguage)
  und `pending_advancement` (die Anmeldungen, die der `WaitingListChecker` beim jetzigen Stand nachrücken ließe, sofort beim
  Speichern einer Anmeldung oder beim stündlichen Cronjob) und `reg_waitingListAdvancementNotification` (gesetzt ja/nein);
  Zeilen ohne `uuid`, Formulardaten nur mit `--with-data`. In jeder Ausgabe von `form_data` (`booking:list --with-data`,
  `record:get/list`, Schreibantworten) entfallen die Schlüssel `event_registration_uuid(s)`, und jeder Wert mit der uuid einer
  Anmeldung (Storno-Schlüssel) wird geschwärzt (`RecordReader::redactFormData()`).
  Registriert nur, wenn die Erweiterung installiert ist (`suggest`, für PHPStan/CI in `require-dev`).
- Schreibantworten (auch Fehler) melden `mails_triggered`, `mails_queued` und `mails_sent` (Listener auf Symfony-Mailer
  `MessageEvent`, nur Anzahlen; ausgelöste Versuche vor dem Versand, nicht der Zustellerfolg). Im Probelauf verwirft der Listener jede Mail, eingereiht oder sofort; für `tl_event_registration` führt
  `--dry-run` das Speichern samt `onsubmit_callback` aus und rollt danach zurück, meldet also die Nachrück-Mail eines Stornos.
- `agent:describe` kennzeichnet `readonly`- und `disabled`-Felder (`writable: false`).
- `record:create` legt in Bäumen (`tl_node`, `tl_page`) ohne Position eine Wurzel am Ende an, nur wo das Backend „Einfügen in
  die Wurzel“ anbietet (`rootPaste` nach den onload_callbacks); sonst Exit 3. `record:move` in die Wurzel prüft dasselbe.
- Booking, Abdeckung und Doku: Abdeckungsmatrix um `tl_event_registration` (Lesen, Anlegen als `gesperrt` wegen `closed`,
  Bestätigen, Stornieren mit Probelauf und Mail-Zähler, Löschen und `undo`, `waiting`/`form_data`/`uuid` gesperrt, Redakteur und
  Benutzer ohne Rechte), `tl_calendar_events` (`reg_*`, auch Löschen des Termins mit seinen Anmeldungen samt `undo`), `tl_calendar`
  (`reg_*`) und `tl_nc_gateway`/`tl_nc_notification`/`tl_nc_message`/`tl_nc_language` erweitert, je Version mit unabhängigem
  Nachweis (SQL, `CHECKSUM TABLE`, `tl_message_queue`, Mailpit, Rechte aus der Datenbank). `docs/grenzen.md`: Anlegen, `waiting`/
  `form_data`, Warteliste und Cronjob, Export, Kaskade beim Löschen eines Termins, Löschen von Anmeldungen ohne Kalenderrecht;
  `SKILL.md`/`SKILL.en.md` mit Ablauf für Einrichten, Bestätigen, Stornieren, Löschen und `booking:list` nach Änderungen.
  Die Matrix vergleicht Zuordnungen ohne Rücksicht auf die Schlüsselreihenfolge (`headline`: `unit` vor `value` oder umgekehrt) und
  führt `dcaWizard`-Felder ohne Wert als `grenze` (`create-dcawizard`).

### Geändert
- Sperre für RockSolid Custom Elements gelockert: Anlegen eines `rsce_*`-Typs und `rsce_data` als Objekt sind für Typen mit Konfiguration erlaubt;
  gesperrt bleiben `rsce_data` als Text, `rsce_field_*`, Typwechsel bei `update` und Typen ohne Konfiguration
  (`RecordWriter::assertCustomElementWrite()`, vorher `assertNoCustomElementData()`).
- Name vor der ersten Version festgelegt: Paket `mandrael/contao-agent-bridge` („Agent Bridge for Contao“), Namespace
  `Mandrael\ContaoAgentBridgeBundle`, Befehle `agent:*` (vorher `contao:agent:*`), Parameter `agent_bridge.operators`,
  Browserkennung im Protokoll `contao-agent-bridge/<etikett>`.

### Behoben
- Rundlauf `record:get --palette` → `update`/`create` einer Karte ohne Kategoriefarben endete mit Exit 1 (`TypeError` in
  `KeyValueWizard::validate()`): `null` bzw. `''` an `keyValueWizard` und `optionWizard` wird jetzt als leere Liste gepostet (wie das
  Backend, gespeichert `a:0:{}`).
- `record:update` mit einem Array für ein `cfgTags`-Feld (codefog/tags-bundle, z. B. `tl_node.tags` aus terminal42/contao-node) endete mit
  Exit 1 `internal` (`TypeError: explode()`): das Widget liest einen Komma-String. `cfgTags` gehört jetzt zu den Widgets, deren Array
  wie vom Browser kommagetrennt gepostet wird (`RecordWriter::LIST_AS_STRING_WIDGETS`). Integrationstest `CfgTagsTest` (Array, String, `[]`,
  Update ohne `tags` lässt die Zuordnung, SQL-Nachweis in `tl_cfg_tag` und der Relationstabelle). `docs/grenzen.md`: Tags sind
  schreibbar, aber nicht lesbar (Relationsfeld), eine Kopie verliert sie.
- Rundlauf `record:get` → `record:update`/`create` verfälschte Nicht-HTML-Textfelder in allen Tabellen: Contao speichert
  `"`, `'`, `<`, `>`, `#`, `(`, `)`, `=`, `\` als Entitäten, und erneutes Posten kodierte sie noch einmal (`&#34;` → `&&#35;34;`,
  z. B. `tl_content.headline`/`cssID`, `tl_page.title`, `tl_news.headline`). `toPost()` bildet jetzt nach, was der Browser
  für den gespeicherten Wert zurückschickt (`Widget::specialcharsValue()`, dann einmal dekodieren): nur diese neun `&#NN;`
  werden aufgelöst, `&amp;`, `&copy;`, `&nbsp;`, `&lt;b&gt;` bleiben wörtlich; Felder mit `useRawRequestData` (z. B.
  `tl_content.html`) unverändert. Ein Null-Rundlauf ergibt dieselben Bytes wie Speichern im Backend ohne Änderung
  (Integrationstest gegen `be.py`). Grenze: wörtlich `&#34;` (und die anderen acht) speichern geht nicht.
- Picker-Widgets von Erweiterungen mit `eval.fieldType` (z. B. `nodePicker` aus `terminal42/contao-node`) nehmen eine
  JSON-Liste (vorher Exit 1, TypeError im Widget); `describe` nennt dafür „list of IDs“.
- Schreibbefehle laden wie das Backend die Sprachdatei der Tabelle vor der DCA (in Contao 5.3 fehlten sonst Labels:
  PHP-Warnungen auf stderr, z. B. `tl_content.editalias`, Labels in `tl_nc_message`).
- `record:create` prüft ausgelassene Pflichtfelder (auch Verweise mit 0) wie das Backend-Formular.
- Zeilen-Assistent (Contao 5.7, z. B. Beschreibungsliste) behält beim Schreiben seine Zeilen.
- `agent:undo` invalidiert die Cache-Tags der wiederhergestellten Datensätze über Contao (Sitemap, 5.7-Backend-Suche).
- Anlegen: DCA-Änderungen aus der Anlegephase wirken nicht mehr in die Bearbeitung (FAQ-Metafelder), die ID kommt als Text
  wie aus der Backend-URL (neue Seiten erhalten wieder ihren Artikel).
- `record:list --fields` akzeptiert Spalten mit Großbuchstaben (`singleSRC`).
- Schreibantworten (z. B. `version:restore`) geben verborgene Felder nur als Namen aus.

### Sicherheit
- Der Fingerabdruck (`fingerprint`, `--if-match`) ist jetzt ein HMAC-SHA1 über die Rohzeile mit dem Kernel-Schlüssel
  (`kernel.secret`) statt `sha1(serialize($row))` (`Service/RowFingerprint`). Er deckt weiter jede Änderung ab, auch verborgener
  Spalten (Passwort-Hash, Token, 2FA), lässt sich aber ohne den Schlüssel nicht nachrechnen; vorher war er bei kurzen oder
  erratbaren verborgenen Werten ein Orakel. Format unverändert (40 Hex-Zeichen). Alte Fingerabdrücke gelten nicht mehr: neu lesen.
  `RecordReader::fingerprint()` ist nicht mehr statisch. Unit-Test `tests/Service/RowFingerprintTest.php`.
