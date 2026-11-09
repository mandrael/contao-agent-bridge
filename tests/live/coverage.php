<?php

declare(strict_types=1);

/*
 * Abdeckungsmatrix (M6): je Tabelle und Typ der Contao-Demo ein Beispiel durch den ganzen Lebenszyklus:
 * record:get --palette → record:create mit derselben Nutzlast → Rundlauf → ein-/ausblenden → verschieben → löschen → undo.
 * Die Kopie wird am Ende wieder gelöscht. Nur gegen DDEV-Testinstanzen, seriell (gleichzeitige Schreibvorgänge deadlocken).
 *
 * Aufruf: php tests/live/coverage.php <DDEV-Verzeichnis> <5.3|5.7> > zeilen.tsv
 * Spalten: Tabelle, Typ, Operation, Version, Rolle, Status (ok|grenze|verweigert|gesperrt|-|fehler|fehlt), Nachweis
 * Status fehlt: Typ ist in der Instanz registriert, aber nicht gemessen (kein Beispiel). grenze: gemessen, scheitert an
 * Contao/Bundle. gesperrt: die Bridge sperrt.
 *
 * ACLI_ONLY: Liste disjunkter Segmente (Kommas, keines ein Präfix eines anderen), z. B. "tl_content,tl_files"; Beispiel-
 * Schlüssel "tabelle:typ" und Matrixnamen (tl_files, tl_nc_gateway, tl_nc_notification, tl_event_registration, rsce,
 * eigene, member-directory, templates, prod, newsletter (Newsletter, Kommentare, Jobs, Suchindex, Favoriten), gesperrt, version, fehlt; L1b: tl_page-fehlerseite, tl_page-rootkonflikt, tl_page-kaskade,
 * tl_form-kaskade, tl_form_field-upload, tl_node-nodepicker, tl_module-verweise, tl_content-elternwechsel) beginnen mit einem Segment.
 * Ohne Angabe läuft alles. ACLI_SKIP: Liste von Präfixen, die der Lauf auslässt (Rest-Lauf, siehe run.sh); ACLI_LABEL: Name des Segments
 * in den Scaffold-Zeilen (Rest-Lauf: „rest“).
 * L2: Segmente tl_content:accordionSingle, tl_content:player, tl_content:rs_col (Rocksolid Columns), tl_content:rsce_tao, tl_module:faqlist,
 * tl_module:rsce_tao, tl_form_field:altcha, tl_form_field:mp_form_pageswitch, tl_form_field:countryselect, tl_form_field:fieldsetStart (Bedingung; E2, conditionalformfields), tl_calendar_feed und die Matrix rsce-tao (Nachweise der TAO-Nutzlasten, braucht deren Fixtures).
 * tests/live/run.sh führt Segmente einzeln aus und fügt sie über tests/live/merge.php zusammen.
 * ACLI_ABORT_AFTER_CREATES=<n>: Gegenprobe, wirft nach dem n-ten Anlegen; die Registry muss alles wieder abräumen.
 *
 * Aufräumen: jede über agent:record:create angelegte Zeile (Fixtures und jede Kopie) steht sofort in der Registry; cleanup()
 * löscht Reste idempotent (nach dem Beispielteil per finally, am Ende per register_shutdown_function, auch bei Ausnahme oder
 * exit) und prüft Löschergebnis, Kinderreste und Dateireste. Nicht abgedeckt: SIGKILL; Rückweg siehe tests/live/run.sh.
 */

require __DIR__.'/../../vendor/autoload.php';

use Symfony\Component\Process\Process;

[, $dir, $version] = $argv + [null, null, null];

if (!is_dir($dir.'/.ddev') || !in_array($version, ['5.3', '5.7'], true)) {
    fwrite(STDERR, "Aufruf: php tests/live/coverage.php <DDEV-Verzeichnis> <5.3|5.7>\n");
    exit(2);
}

$marker = 'acli-'.bin2hex(random_bytes(3));
$start = microtime(true);

// Segmente aus ACLI_ONLY: Liste, keines ein Präfix eines anderen (sonst liefen Zeilen doppelt).
$only = array_values(array_filter(array_map('trim', explode(',', getenv('ACLI_ONLY') ?: ''))));

foreach ($only as $a) {
    foreach ($only as $b) {
        if ($a !== $b && str_starts_with($a, $b)) {
            fwrite(STDERR, "ACLI_ONLY: Segment \"$a\" liegt in \"$b\"; Segmente müssen disjunkt sein.\n");
            exit(2);
        }
    }
}

$only = [] === $only ? null : array_values(array_unique($only));
$segmentLabel = getenv('ACLI_LABEL') ?: (null === $only ? 'alle' : implode('+', $only));

// ACLI_SKIP: Präfixe, die dieser Lauf auslässt (der Rest-Lauf neben den Segmenten, siehe run.sh: Segment „rest“).
$skip = array_values(array_filter(array_map('trim', explode(',', getenv('ACLI_SKIP') ?: ''))));

/**
 * Läuft das Beispiel mit diesem Schlüssel („tabelle:typ“) in diesem Lauf?
 */
function wanted(string $key): bool
{
    global $only, $skip;

    return [] === array_filter($skip, static fn (string $prefix): bool => str_starts_with($key, $prefix))
        && (null === $only || [] !== array_filter($only, static fn (string $segment): bool => str_starts_with($key, $segment)));
}

/**
 * Läuft diese Matrix (Name) in diesem Lauf? Der Name beginnt mit einem Segment.
 */
function wantedMatrix(string $name): bool
{
    global $only, $skip;

    return [] === array_filter($skip, static fn (string $prefix): bool => str_starts_with($name, $prefix))
        && (null === $only || [] !== array_filter($only, static fn (string $segment): bool => str_starts_with($name, $segment)));
}

require_once __DIR__.'/ddev-name.php';

function run(array $command, string|null $input = null): array
{
    global $dir;

    if ('ddev' === $command[0]) {
        $command[0] = acli_ddev($dir);
    }

    $process = new Process($command, $dir, null, $input, 300);
    $process->run();

    return [$process->getExitCode(), $process->getOutput()];
}

/**
 * @param array<string, mixed>|string|null $stdin JSON-Werte oder rohe Bytes (agent:file:upload)
 *
 * @return array{int, array<string, mixed>}
 */
function console(array $args, array|string|null $stdin = null): array
{
    // Höchste Inhalts-ID vor dem Anlegen eines Rocksolid-Starts (siehe unten); sonst keine zusätzliche Abfrage.
    $before = 'agent:record:create' === $args[0] && 'tl_content' === ($args[1] ?? '') && is_array($stdin) && in_array($stdin['type'] ?? '', ['rs_columns_start', 'rs_column_start'], true)
        ? (int) (sql('SELECT MAX(id) FROM tl_content')[0][0] ?? 0) : null;
    [$exit, $out] = run(['ddev', 'exec', 'contao-console', ...$args], null === $stdin || is_string($stdin) ? $stdin : json_encode($stdin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $json = json_decode($out, true) ?? ['status' => 'error', 'code' => 'no_json', 'error' => trim(substr($out, 0, 200))];

    // Jede angelegte Zeile sofort in die Registry (niedrigster gemeinsamer Punkt: Fixtures, Kopien, Matrizen).
    if ('agent:record:create' === $args[0] && 0 === $exit && !in_array('--dry-run', $args, true) && isset($json['id'])) {
        register((string) $args[1], (int) $json['id']);

        // Rocksolid Columns: onsubmitCallback() des Bundles legt zu einem Start selbst die Stop-Zeile per INSERT an (nicht über die
        // Bridge). Diese Zeilen sofort registrieren; $GLOBALS['callbackRows'] hält die des letzten Starts für die Prüfung „genau ein Stop“.
        if (null !== $before) {
            $GLOBALS['callbackRows'] = array_values(array_filter(array_map('intval', array_column(sql("SELECT id FROM tl_content WHERE id > $before"), 0)), static fn (int $id): bool => $id !== (int) $json['id']));

            foreach ($GLOBALS['callbackRows'] as $id) {
                register('tl_content', $id);
            }
        }
    }

    return [$exit, $json];
}

/**
 * Registry der Zeilen, die dieser Lauf angelegt hat. $registry: noch nicht bestätigt gelöscht; $history: seit dem letzten
 * cleanup() angelegt (Kinderreste-Prüfung); $paths: Arbeitsordner auf der Platte.
 */
$emitted = [];
$registry = [];
$history = [];
$paths = [];
$created = 0;

function register(string $table, int $id): void
{
    global $registry, $history, $created;

    $registry[] = [$table, $id];
    $history[] = [$table, $id];
    ++$created;

    // Gegenprobe: absichtlicher Abbruch mitten im Lauf; cleanup() muss alles abräumen.
    if (($limit = (int) (getenv('ACLI_ABORT_AFTER_CREATES') ?: 0)) > 0 && $created === $limit) {
        throw new RuntimeException("Absichtlicher Abbruch nach $created Anlegevorgängen (ACLI_ABORT_AFTER_CREATES), zuletzt $table#$id");
    }
}

function registerPath(string $path): void
{
    global $paths;

    $paths[$path] = true;
}

function sql(string $query): array
{
    [, $out] = run(['ddev', 'mysql', '-N', '-B', '-e', $query]);

    return '' === $out ? [] : array_map(static fn (string $line) => explode("\t", $line), explode("\n", rtrim($out, "\n")));
}

/**
 * DCA einer Tabelle aus dem Inventar der Instanz selbst (agent:inventory, einmal je Lauf). Das eingecheckte Inventar unter
 * docs/inventar kennt Erweiterungen nicht, die später in die Instanz kamen (Booking, Kompression, proper-filenames); die
 * Sollwerte müssen zur laufenden Instanz passen.
 *
 * @return array<string, mixed>
 */
function inventory(): array
{
    static $inventory = null;

    if (null === $inventory) {
        $inventory = console(['agent:inventory'])[1];

        if ([] === ($inventory['dca'] ?? [])) {
            throw new RuntimeException('agent:inventory liefert kein DCA; die Matrix hätte keine Sollwerte.');
        }
    }

    return $inventory;
}

function dcaOf(string $table): array
{
    return inventory()['dca'][$table] ?? [];
}

function mails(): int
{
    [, $out] = run(['ddev', 'exec', 'curl -s "http://127.0.0.1:8025/api/v1/messages?limit=1"']);

    return (int) (json_decode($out, true)['total'] ?? -1);
}

function row(string $table, string $type, string $operation, string $role, string $status, string $evidence = '', bool $proven = false): void
{
    global $version, $emitted;

    // Jede Verweigerung braucht einen Rechtebeleg (beim Anlegen schon in lifecycle() geprüft); der Admin darf alles.
    // $proven: der Aufrufer hat den Beleg aus der Datenbank selbst geführt (Dateien, siehe fileRefused()).
    if ('verweigert' === $status && !$proven && !str_starts_with($evidence, 'Admin speichert') && ('it-editor' !== $role || !deniedProven($table, $evidence))) {
        [$status, $evidence] = ['fehler', 'Verweigerung ohne Rechtebeleg: '.$evidence];
    }

    // Typen mit Beispiel für die fehlt-Zeilen: nur echte Messzeilen, nicht die des Gerüsts.
    if ('-' !== $table && !in_array($operation, ['-', 'version-restore', 'aufraeumen', 'aufraeumen-ende', 'zustand', 'vorlauf-sweep', 'fixture'], true)) {
        $emitted[$table][baseType($table, $type)] = true;
    }

    echo implode("\t", [$table, $type, $operation, $version, $role, $status, str_replace(["\t", "\n"], ' ', mb_substr($evidence, 0, 300))]), "\n";
}

/**
 * Ergebnis eines Befehls als Matrixzelle: Exit 0 ok, 3 verweigert, sonst fehler mit Code und Meldung.
 */
/**
 * Mitglieder und Standorte mit contao-member-directory: der Lebenszyklus kopiert Gruppen, Veröffentlichung und Standorte;
 * das braucht --publish (die Sperre selbst prüft mdMatrix()).
 *
 * @return list<string>
 */
function pub(string $table): array
{
    static $installed = null;
    $installed ??= [] !== sql("SHOW TABLES LIKE 'tl_member_location'");

    return $installed && in_array($table, ['tl_member', 'tl_member_location'], true) ? ['--publish'] : [];
}

function status(int $exit, array $json): array
{
    return match ($exit) {
        0 => 'ok' === ($json['status'] ?? null) ? ['ok', ''] : ['fehler', 'Exit 0 ohne status=ok'],
        3 => ['verweigert', $json['error'] ?? ''],
        default => ['fehler', ($json['code'] ?? '?').': '.($json['error'] ?? '').(empty($json['fields']) ? '' : ' '.json_encode($json['fields'], JSON_UNESCAPED_UNICODE))],
    };
}

// Tabellen, die ein fehlgeschlagener Schritt nicht ändern darf: alle Tabellen der Matrix, Artikel und Inhalte (auch als
// Nebenwirkung, z. B. Auto-Artikel einer Seite), Versionen und Undo-Daten.
const WATCHED = ['tl_article', 'tl_content', 'tl_page', 'tl_news', 'tl_news_archive', 'tl_calendar', 'tl_calendar_events', 'tl_faq', 'tl_faq_category', 'tl_form', 'tl_form_field', 'tl_module', 'tl_layout', 'tl_theme', 'tl_member', 'tl_member_group', 'tl_newsletter_recipients', 'tl_event_registration', 'tl_nc_gateway', 'tl_nc_notification', 'tl_nc_message', 'tl_nc_language', 'tl_event_tags', 'tl_autolink', 'tl_maplibre_location', 'tl_node', 'tl_cfg_tag', 'tl_cfg_tag_node', 'tl_files', 'tl_calendar_feed', 'tl_message_queue', 'tl_version', 'tl_undo'];

/**
 * Prüfsumme über den ganzen Inhalt dieser Tabellen (CHECKSUM TABLE liest jede Zeile).
 */
function scope(bool $history = true): string
{
    return md5(serialize(scopeParts($history)));
}

/**
 * Prüfsumme je Tabelle. Nur vorhandene Tabellen (tl_node, tl_cfg_tag, Tag-Relation: je nach Instanz); $history false: ohne
 * tl_version/tl_undo, die jedes Löschen und Speichern vermehrt (Vergleich vor/nach dem Aufräumen).
 *
 * @return array<string, string>
 */
function scopeParts(bool $history = true): array
{
    static $existing = null;
    $existing ??= array_column(sql('SHOW TABLES'), 0);
    $tables = array_filter(WATCHED, static fn (string $table): bool => in_array($table, $existing, true) && ($history || !in_array($table, ['tl_version', 'tl_undo'], true)));

    // Ein Aufruf: scope() läuft tausendfach. tl_files ohne tstamp: Contao setzt den Zeitstempel der Elternordner bei jedem Anlegen und
    // Löschen darunter neu (der hash kehrt zurück).
    $withFiles = in_array('tl_files', $tables, true);

    return array_column(sqlStrict('SET SESSION group_concat_max_len = 1073741824; CHECKSUM TABLE '.implode(', ', array_diff($tables, ['tl_files'])).($withFiles ? "; SELECT 'tl_files', MD5(GROUP_CONCAT(".filesRowSql().' ORDER BY id SEPARATOR 0x23)) FROM tl_files' : '')), 1, 0);
}

/**
 * SQL-Ausdruck: eine Zeile von tl_files ohne tstamp als Text. hash nur des Ordners files/acli-test ausgenommen: er ist abgeleitet, und der Snapshot
 * acli-c5x-prod trägt für files/acli-test einen veralteten Wert (9668f959…), den Contao beim ersten Anlegen darunter auf den
 * richtigen (1195f615…) setzt (belegt 06.10.2026: Zeile 1309, nur Spalte hash).
 */
function filesRowSql(): string
{
    static $columns = null;
    $columns ??= array_column(sql("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tl_files' AND COLUMN_NAME <> 'tstamp' ORDER BY ORDINAL_POSITION"), 0);

    return 'CONCAT_WS(0x7c, '.implode(', ', array_map(static fn (string $column): string => 'hash' === $column ? "IF(path = 'files/acli-test', '', IFNULL(HEX(`hash`), '~'))" : "IFNULL(HEX(`$column`), '~')", $columns)).')';
}

/**
 * tl_files Zeile für Zeile ohne tstamp (Pfad → Prüfsumme).
 *
 * @return array<string, string>
 */
function filesRows(): array
{
    return array_column(sql('SELECT id, MD5('.filesRowSql().') FROM tl_files ORDER BY id'), 1, 0);
}

// SQL-NULL in fullRow(): mysql -B gibt NULL und den Text „NULL“ gleich aus (5.7: tl_content.title enthält „NULL“).
const SQL_NULL = "\u{2400}NULL";

/**
 * @return array<string, string> ganze Zeile als Text (mysql -B), SQL-NULL als SQL_NULL
 */
function fullRow(string $table, int $id, array $columns): array
{
    // Als Bytes, sonst scheitert IFNULL an Spalten mit ascii_bin (Illegal mix of collations).
    $select = implode(', ', array_map(static fn (string $column): string => "IF(`$column` IS NULL, '".SQL_NULL."', CAST(`$column` AS BINARY))", $columns));

    return array_combine($columns, sql("SELECT $select FROM $table WHERE id = $id")[0]);
}

const EMPTY_VALUES = ['', SQL_NULL, 'a:0:{}'];

/**
 * Spalten, die sich inhaltlich geändert haben: ohne tstamp; leer → leer in anderer Schreibweise nur bei Mehrfachfeldern
 * (tl_member.newsletter: Newsletter::updateAccount schreibt '' statt a:0:{}), nie bei Text.
 */
function realChanges(array $from, array $to, array $dca): array
{
    return array_keys(array_filter($to, static fn (string $value, string $field): bool => 'tstamp' !== $field && $value !== $from[$field]
        && !(($dca[$field]['eval']['multiple'] ?? false) && in_array($value, EMPTY_VALUES, true) && in_array($from[$field], EMPTY_VALUES, true)), ARRAY_FILTER_USE_BOTH));
}

/**
 * Fehlgeschlagener Schritt: Status wie status(), aber fehler, wenn sich trotzdem etwas verändert hat (scope()).
 */
function failed(int $exit, array $json, string $before, string $after): array
{
    return $before === $after ? status($exit, $json) : ['fehler', 'Datensatz trotz Exit '.$exit.' verändert'];
}

/**
 * Spalten, die record:get laut DCA ausgeben muss – unabhängig von RecordReader::isHidden() nachgebaut: Struktur, alle
 * Formularfelder mit Spalte oder virtuellem Ziel (5.7), ohne Passwort, doNotShow, hideInput und JSON-Zielspalte.
 *
 * @return list<string>
 */
function readableFields(array $dca, array $columns): array
{
    $hidden = static fn (array $c): bool => 'password' === ($c['inputType'] ?? null) || ($c['eval']['doNotShow'] ?? false) || ($c['eval']['hideInput'] ?? false);
    $fields = array_values(array_intersect(['id', 'pid', 'ptable', 'sorting', 'tstamp'], $columns));

    foreach ($dca as $name => $c) {
        if (!is_array($c) || !isset($c['inputType']) || $hidden($c) || ($c['virtualTarget'] ?? false) || in_array($name, $fields, true)) {
            continue;
        }

        if (isset($c['targetColumn']) ? !$hidden($dca[$c['targetColumn']] ?? []) : in_array($name, $columns, true)) {
            $fields[] = $name;
        }
    }

    return $fields;
}

/**
 * Felder der statischen Palette (Inventar) mit den Subpaletten, deren Schalter im Rohdatensatz an sind. Ohne Callbacks;
 * dient nur dazu, verlorene Felder in der Kopie zu finden.
 *
 * @return list<string>
 */
function staticPalette(array $dcaTable, array $raw): array
{
    $palettes = $dcaTable['palettes'] ?? [];
    $palette = (string) ($palettes[$raw['type'] ?? ''] ?? $palettes['default'] ?? '');
    preg_match_all('/\w+/', (string) preg_replace('/\{[^}]*\}|\[[^]]*\]/', '', $palette), $m);
    $fields = $m[0];

    foreach ($dcaTable['subpalettes'] ?? [] as $selector => $sub) {
        [$field, $value] = explode('_', (string) $selector, 2) + [1 => null];
        $active = null === $value ? !in_array($raw[$field] ?? '', [...EMPTY_VALUES, '0'], true) : ($raw[$field] ?? null) === $value;

        if ($active && in_array($field, $fields, true)) {
            preg_match_all('/\w+/', (string) $sub, $s);
            array_push($fields, ...$s[0]);
        }
    }

    return array_values(array_unique($fields));
}

/**
 * Wert für strenge Vergleiche: Skalare als Text (Contao speichert Zahlen in Arrays mal als int, mal als Text), null wie
 * '' (leere Texte in NULL-Spalten speichert Contao als NULL), Schlüssel bleiben, Listen behalten die Reihenfolge. '001' und '1'
 * bleiben verschieden.
 */
function canon(mixed $value): mixed
{
    return match (true) {
        // Zuordnungen: Schlüsselreihenfolge ohne Bedeutung (headline: der InputUnit-Baustein schreibt unit vor value, ein per
        // DCA-Standard angelegtes Modul value vor unit); Listen behalten ihre Reihenfolge.
        is_array($value) => (static function (array $mapped): array {
            if (!array_is_list($mapped)) {
                ksort($mapped);
            }

            return $mapped;
        })(array_map('canon', $value)),
        is_bool($value) => $value ? '1' : '',
        default => (string) $value,
    };
}

/**
 * Rohwerte gleich? '' und NULL immer (Contao speichert leere Texte in NULL-Spalten als NULL, z. B. tl_module listing);
 * serialisierte Arrays streng nach canon(); a:0:{} und '0' als leer nur bei Feldern ohne Texteingabe.
 */
function rawEqual(string $a, string $b, array $config): bool
{
    if ($a === $b || (in_array($a, ['', SQL_NULL], true) && in_array($b, ['', SQL_NULL], true))) {
        return true;
    }

    $x = str_starts_with($a, 'a:') ? @unserialize($a, ['allowed_classes' => false]) : false;
    $y = str_starts_with($b, 'a:') ? @unserialize($b, ['allowed_classes' => false]) : false;

    if (is_array($x) && is_array($y)) {
        return canon($x) === canon($y);
    }

    return !in_array($config['inputType'] ?? null, ['text', 'textarea'], true) && in_array($a, [...EMPTY_VALUES, '0'], true) && in_array($b, [...EMPTY_VALUES, '0'], true);
}

/**
 * Wert eines virtuellen Felds (5.7, targetColumn) aus der JSON-Spalte einer Rohzeile; mysql -B maskiert Backslashes und
 * Zeilenumbrüche. Nicht lesbares JSON bleibt als Text und wird dann exakt verglichen.
 */
function virtualValue(array $row, string $target, string $field): mixed
{
    $raw = $row[$target] ?? SQL_NULL;

    if (in_array($raw, ['', SQL_NULL], true)) {
        return null;
    }

    $data = json_decode(stripcslashes($raw), true);

    return is_array($data) ? ($data[$field] ?? null) : $raw;
}

/**
 * Virtuelle Werte gleich? Streng nach canon(); fehlend, leer und false gelten als gleich leer.
 */
function virtualEqual(mixed $a, mixed $b): bool
{
    $empty = [null, '', false, []];

    return (in_array($a, $empty, true) && in_array($b, $empty, true)) || canon($a) === canon($b);
}

/**
 * Pflichtfeld ohne Wert im Original, unabhängig vom Schreibweg des Bundles: Bildgröße nach der Regel von
 * ImageSize::validator() (5.3/5.7 :85-87, proportional/box ohne Breite und Höhe, Zuschnitt ohne Breite oder Höhe,
 * vordefinierte Größe nie), sonst eval.mandatory und leer wie Widget::validator() (trim() ergibt '', 5.3 :814; '0' ist
 * ein Wert) bzw. leere Liste; virtuelle Felder über ihre JSON-Spalte.
 */
function missingRequired(array $row, string $field, array $config): bool
{
    if ('imageSize' === ($config['inputType'] ?? null) && is_array($size = @unserialize($row[$field] ?? '', ['allowed_classes' => false]))) {
        $mode = (string) ($size[2] ?? '');
        $crop = ['crop', 'left_top', 'center_top', 'right_top', 'left_center', 'center_center', 'right_center', 'left_bottom', 'center_bottom', 'right_bottom'];

        return match (true) {
            in_array($mode, ['proportional', 'box'], true) => !($size[0] ?? '') && !($size[1] ?? ''),
            in_array($mode, $crop, true) => !($size[0] ?? '') || !($size[1] ?? ''),
            default => false,
        };
    }

    if (!($config['eval']['mandatory'] ?? false)) {
        return false;
    }

    $value = isset($config['targetColumn']) ? virtualValue($row, $config['targetColumn'], $field) : ($row[$field] ?? SQL_NULL);

    // a:0:{} ist nur bei Mehrfachfeldern eine leere Liste, sonst gewöhnlicher Text.
    return in_array($value, [null, false, [], SQL_NULL], true) || (is_string($value) && '' === trim($value))
        || ('a:0:{}' === $value && ($config['eval']['multiple'] ?? false));
}

/**
 * Ausschließbar wie DataContainer::isFieldExcluded() (Contao 5: Formularfelder ohne Angabe sind es).
 */
function excludable(array $config): bool
{
    return array_key_exists('exclude', $config) ? (bool) $config['exclude'] : !empty($config['inputType']) || !empty($config['input_field_callback']);
}

/**
 * Felder, die der Redakteur (it-editor → h.lewis) trotz Ausschluss bearbeiten darf: alexf von Benutzer und Gruppen.
 *
 * @return list<string> tabelle::feld
 */
function editorFields(): array
{
    // Contao 5 speichert Feldrechte nur an Gruppen (tl_user.inherit=extend erweitert um Module, nicht um alexf).
    return editorGroupValues('alexf');
}

/**
 * Vereinigung einer Rechte-Spalte (alexf, imageSizes, forms …) über die Gruppen des Redakteurs h.lewis.
 *
 * @return list<string>
 */
function editorGroupValues(string $column): array
{
    static $cache = [];

    if (!isset($cache[$column])) {
        $groups = sql("SELECT `groups` FROM tl_user WHERE username = 'h.lewis'")[0][0] ?? '';
        $ids = implode(',', array_map('intval', @unserialize($groups, ['allowed_classes' => false]) ?: [0]));
        $cache[$column] = [];

        foreach (sql("SELECT `$column` FROM tl_user_group WHERE id IN ($ids)") as [$values]) {
            $cache[$column] = [...$cache[$column], ...array_map('strval', @unserialize($values, ['allowed_classes' => false]) ?: [])];
        }
    }

    return $cache[$column];
}

/**
 * Ist der Wert eines Optionsfelds für den Redakteur gesperrt? Belegt über die Rechte seiner Gruppen, wie Contao die
 * Optionen filtert: Bildgrößen (imageSizes, auch Modi wie proportional) und Formulare (forms). Null: kein Rechtefeld.
 */
function editorDenies(string $field, mixed $value, array $config): bool|null
{
    [$column, $option] = match (true) {
        'imageSize' === ($config['inputType'] ?? null) && is_array($value) => ['imageSizes', (string) ($value[2] ?? '')],
        'form' === $field && is_scalar($value) => ['forms', (string) $value],
        default => [null, null],
    };

    // Keine Bildgröße ist immer erlaubt (ImageSize::isValidOption('')).
    return null === $column ? null : '' !== $option && !in_array($option, editorGroupValues($column), true);
}

/**
 * Ist die Subpalette mit dem Standardwert des Schalters aktiv (Wert gleich bzw. bei Ein/Aus eingeschaltet)?
 */
function subpaletteActive(array $dcaTable, string $table, string $selector, string|null $value): bool
{
    $default = $dcaTable['fields'][$selector]['default'] ?? null;

    if (null === $default) {
        $column = sql("SELECT IFNULL(COLUMN_DEFAULT, '') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$selector'")[0][0] ?? '';
        $default = trim($column, "'");
    }

    $default = is_bool($default) ? ($default ? '1' : '') : (string) $default;

    return null === $value ? !in_array($default, ['', '0', 'NULL'], true) : $default === $value;
}

/**
 * Verweigerung (Exit 3) mit Beleg aus den Rechten des Redakteurs, wie Contaos Voter prüfen: ausgeschlossene Felder ohne
 * alexf, Elementtyp außerhalb von elements, Modul außerhalb von modules (Benutzer und Gruppen, inherit=extend).
 */
function deniedProven(string $table, string $message): bool
{
    global $version;

    if (preg_match('/may not edit these fields: (.+?)\.?$/', $message, $m)) {
        $dca = dcaOf($table)['fields'] ?? [];

        return [] === array_filter(array_map('trim', explode(',', $m[1])), static fn (string $field): bool => !excludable($dca[$field] ?? []) || in_array("$table::$field", editorFields(), true));
    }

    // Neu gewählte Datei außerhalb des Filemounts (FileAccess::assertMounted(), seit 0.2.0 für alle Dateifelder).
    if (preg_match('/has no filemount for "([^"]+)"/', $message, $m)) {
        return !inMount('h.lewis', $m[1]);
    }

    if (preg_match('/may not edit tl_content\.id=(\d+)/', $message, $m)) {
        $type = sql('SELECT type FROM tl_content WHERE id = '.(int) $m[1])[0][0] ?? '';

        return '' !== $type && !in_array($type, editorGroupValues('elements'), true);
    }

    // Anderer Tabellenzugriff laut Bridge (Beleg aus den Rechten wie Contaos TableAccessVoter, siehe tableDenied()).
    if (preg_match('/may not edit (tl_\w+)\.id=(\d+)/', $message, $m) && 'tl_content' !== $m[1]) {
        // Kalender und Termine: der Kalender fehlt in calendars (CalendarAccessVoter, ParentAccessTrait), sonst Tabellenzugriff.
        $calendar = match ($m[1]) {
            'tl_calendar' => (int) $m[2],
            'tl_calendar_events' => (int) (sql('SELECT pid FROM tl_calendar_events WHERE id = '.(int) $m[2])[0][0] ?? 0),
            default => 0,
        };

        return $calendar > 0 ? !in_array((string) $calendar, userRights('h.lewis', 'calendars') ?? [(string) $calendar], true) : null !== tableDenied('h.lewis', $m[1], 'update');
    }

    // Kalender-Voter (calendar-bundle): Anlegen eines Kalenders braucht calendarp=create (5.7: cud), alles andere den Kalender in calendars.
    if (preg_match('/Not enough permissions to (\w+) \[Subject: Source: (tl_calendar(?:_events)?)(?:; ID: (\d+))?\]/', $message, $m)) {
        global $sampleCalendar;

        if ('tl_calendar' === $m[2] && 'create' === $m[1]) {
            // Contao 5.7 kennt calendarp nicht mehr: dort das Recht cud je Tabelle (DcaPermissionVoter).
            return [] !== sql("SHOW COLUMNS FROM tl_user_group LIKE 'calendarp'")
                ? !in_array('create', userRights('h.lewis', 'calendarp') ?? ['create'], true)
                : null !== tableDenied('h.lewis', 'tl_calendar', 'create');
        }

        $calendar = match (true) {
            'tl_calendar' === $m[2] && isset($m[3]) => (int) $m[3],
            isset($m[3]) => (int) (sql('SELECT pid FROM tl_calendar_events WHERE id = '.(int) $m[3])[0][0] ?? 0),
            default => (int) $sampleCalendar,
        };

        return $calendar > 0 && !in_array((string) $calendar, userRights('h.lewis', 'calendars') ?? [(string) $calendar], true);
    }

    // Seiten und Artikel anlegen: PagePermissionVoter verlangt am Elternteil Seite bearbeiten (1) und Hierarchie (2), bei Artikeln
    // Artikel bearbeiten (4) und Artikelhierarchie (5); Beleg ist das Seitenrecht chmod der Seite in der Datenbank (pageAllowed()).
    if (preg_match('/Not enough permissions to create \[Subject: Source: (tl_page|tl_article)\]/', $message, $m)) {
        global $denyContext;
        [$sampleTable, $sampleId] = $denyContext ?? [null, 0];

        if ($sampleTable !== $m[1]) {
            return false;
        }

        $page = 'tl_page' === $m[1] ? (int) (sql("SELECT pid FROM tl_page WHERE id = $sampleId")[0][0] ?? 0) : (int) (sql("SELECT pid FROM tl_article WHERE id = $sampleId")[0][0] ?? 0);

        return $page > 0 && ('tl_page' === $m[1] ? !pageAllowed('h.lewis', $page, 1) || !pageAllowed('h.lewis', $page, 2) : !pageAllowed('h.lewis', $page, 4) || !pageAllowed('h.lewis', $page, 5));
    }

    if (preg_match('/may not access module "([^"]+)"/', $message, $m)) {
        $own = @unserialize(sql("SELECT modules FROM tl_user WHERE username = 'h.lewis'")[0][0] ?? '', ['allowed_classes' => false]) ?: [];

        return !in_array($m[1], [...editorGroupValues('modules'), ...$own], true);
    }

    return false;
}

/**
 * Hat der Backend-Benutzer das Seitenrecht $flag (1 Seite bearbeiten, 2 Hierarchie, 3 löschen, 4 Artikel, 5 Artikelhierarchie,
 * 6 Artikel löschen) an der Seite? Wie BackendAccessVoter::isAllowed(): maßgebend ist chmod der ersten Seite mit includeChmod
 * (die Seite selbst, sonst nach oben); w = alle, g = Gruppe der Seite, u = Besitzer. Ohne eine solche Seite (Standardrechte der
 * Installation) gilt das Recht als vorhanden, damit daraus nie eine Verweigerung "belegt" wird.
 */
function pageAllowed(string $username, int $page, int $flag): bool
{
    [$userId, $groups] = sql("SELECT id, `groups` FROM tl_user WHERE username = '$username'")[0];
    $groupIds = array_map('intval', @unserialize((string) $groups, ['allowed_classes' => false]) ?: []);

    for ($current = $page; $current > 0;) {
        [$pid, $include, $owner, $group, $chmod] = sql("SELECT pid, includeChmod, cuser, cgroup, chmod FROM tl_page WHERE id = $current")[0] + [null, null, null, null, null];

        if ('1' === $include) {
            $permission = ['w'.$flag, ...(in_array((int) $group, $groupIds, true) ? ['g'.$flag] : []), ...((int) $owner === (int) $userId ? ['u'.$flag] : [])];

            return [] !== array_intersect($permission, (array) @unserialize((string) $chmod, ['allowed_classes' => false]));
        }

        $current = (int) $pid;
    }

    return true;
}

/**
 * Felder hinter Schaltern (Subpaletten), deren Schalter in $selectors stehen.
 *
 * @return list<string>
 */
function fieldsBehind(array $dcaTable, array $selectors, string $table): array
{
    $fields = [];

    foreach ($dcaTable['subpalettes'] ?? [] as $key => $sub) {
        [$selector, $value] = explode('_', (string) $key, 2) + [1 => null];

        // Der neue Datensatz erhält für einen nicht gesendeten Schalter seinen Standardwert (DCA, sonst Spalte); ist die
        // Subpalette damit aktiv, liegen ihre Felder nicht hinter dem Schalter.
        if (in_array($selector, $selectors, true) && !subpaletteActive($dcaTable, $table, $selector, $value)) {
            preg_match_all('/\w+/', (string) $sub, $m);
            array_push($fields, ...$m[0]);
        }
    }

    return $fields;
}

/**
 * Eindeutige Felder (laut DCA) für die Kopie ändern: Alias leer (Contao erzeugt ihn), E-Mail und Pflichtwerte mit Marker.
 */
function uniquePayload(string $table, array $payload): array
{
    global $version, $marker;

    $dca = dcaOf($table)['fields'] ?? [];

    // Notification Center: die Sprache ist je Nachricht eindeutig (Prüfung per Callback, nicht eval.unique): Kopie mit anderer Sprache, ohne Fallback.
    if ('tl_nc_language' === $table) {
        $payload['language'] = 'fr';
        $payload['fallback'] = false;
    }

    // Wurzelseiten: jede Kopie auf eigener Domain (ein zweiter Fallback derselben Domain wäre ein Konflikt).
    if ('tl_page' === $table && 'root' === ($payload['type'] ?? null) && '' !== (string) ($payload['dns'] ?? '')) {
        static $copies = 0;
        $payload['dns'] = $marker.'-'.++$copies.'.invalid';
    }

    foreach ($payload as $field => $value) {
        $eval = $dca[$field]['eval'] ?? [];

        if (!is_string($value) || '' === $value || (!($eval['unique'] ?? false) && 'alias' !== $field)) {
            continue;
        }

        $payload[$field] = match (true) {
            'email' === ($eval['rgxp'] ?? null) => $marker.'@example.invalid',
            !($eval['mandatory'] ?? false) => '',
            default => mb_substr($marker.'-'.$value, 0, (int) ($eval['maxlength'] ?? 255)),
        };
    }

    return $payload;
}

/**
 * Beleg für tote Datei-Verweise: Jedes beanstandete Feld ist eine Datei-Spalte (binary(16) oder serialisierte UUID-Liste), deren
 * Wert im Original gesetzt ist und mindestens eine UUID enthält, die in tl_files fehlt. Null, wenn das nicht für jedes Feld gilt.
 *
 * @param list<string> $fields
 */
function deadReferences(string $table, int $id, array $fields): string|null
{
    $evidence = [];

    foreach ($fields as $field) {
        if (!preg_match('/^\w+$/', $field)) {
            return null;
        }

        $type = (string) (sql("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$field'")[0][0] ?? '');
        $hex = (string) (sql("SELECT IFNULL(HEX(`$field`), '') FROM $table WHERE id = $id")[0][0] ?? '');

        // Einzelne Datei: binary(16); mehrere: serialisierte Liste von UUIDs (blob).
        $uuids = match (true) {
            'binary(16)' === $type && '' !== $hex => [$hex],
            str_contains($type, 'blob') && '' !== $hex => array_map(static fn ($uuid): string => strtoupper(bin2hex((string) $uuid)), (array) @unserialize((string) hex2bin($hex), ['allowed_classes' => false])),
            default => [],
        };
        $dead = array_filter($uuids, static fn (string $uuid): bool => 32 === strlen($uuid) && 0 === (int) sql("SELECT COUNT(*) FROM tl_files WHERE uuid = UNHEX('$uuid')")[0][0]);

        if ([] === $dead) {
            return null;
        }

        $evidence[] = "$field: ".count($dead).' UUID von '."$table.id=$id nicht in tl_files (SQL)".('binary(16)' === $type ? '; alle Zeilen mit toter UUID: '.(sql("SELECT GROUP_CONCAT(id ORDER BY id) FROM $table WHERE `$field` IS NOT NULL AND `$field` NOT IN (SELECT uuid FROM tl_files)")[0][0] ?? '') : '');
    }

    return 'Demo-Beispiel mit totem Datei-Verweis, die Bridge lehnt die UUID ab (invalid_input) – '.implode('; ', $evidence);
}

/**
 * Ein Beispiel durch den Lebenszyklus. Ohne Rechte endet die Kette beim ersten verweigerten Schritt.
 */
function lifecycle(string $table, string $type, int $id, string $role, array $special = []): void
{
    global $adminCreate, $version, $denyContext;

    $operator = '--operator='.$role;
    $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);
    $dcaTable = dcaOf($table);
    $dca = $dcaTable['fields'] ?? [];
    $key = "$table:$type";
    $rawOriginal = fullRow($table, $id, $columns);

    // Leseschutz gegen eine eigene Regel geprüft: record:get gibt genau die lesbaren Felder aus, nicht mehr, nicht weniger.
    if ('it-admin' === $role) {
        [$exit, $json] = console(['agent:record:get', $table, (string) $id]);
        $got = array_keys($json['record'] ?? []);
        // Einzeln freigegeben, ohne Eingabefeld: Antragsstatus von contao-member-directory (RecordReader::READABLE_WITHOUT_INPUT).
        $expected = [...readableFields($dca, $columns), ...('tl_member' === $table && in_array('dirApplication', $columns, true) ? ['dirApplication'] : [])];
        $missing = array_diff($expected, $got);
        $extra = array_diff($got, $expected);
        $evidence = trim(([] === $missing ? '' : 'fehlt: '.implode(', ', $missing)).' '.([] === $extra ? '' : 'zu viel: '.implode(', ', $extra)));
        row($table, $type, 'lesen', $role, 0 !== $exit ? status($exit, $json)[0] : ('' === $evidence ? 'ok' : 'fehler'), 0 !== $exit ? status($exit, $json)[1] : ('' === $evidence ? count($got).' Felder' : $evidence));
    }

    [$exit, $json] = console(['agent:record:get', $table, (string) $id, '--palette', $operator]);
    row($table, $type, 'get', $role, ...status($exit, $json));

    if (0 !== $exit) {
        return;
    }

    $original = $json['record'];
    $payload = uniquePayload($table, $original);

    // dcaWizard (Notification Center: Sprachen einer Nachricht) ist eine Liste der Kindsätze, kein Wert; Contao 5.7 führt sie als
    // virtuelles Feld (jsonData); das Zurückschreiben meldet „not processed“. Belegt wie bei Mitgliedern
    // ohne Login: Probelauf mit genau diesem Feld scheitert mit not_in_palette, Daten unverändert; die Kopie lässt das Feld aus.
    // Seit N0 liefert record:get --palette solche Felder gar nicht mehr; sie stammen aus den Paletten der DCA.
    $palettes = implode(';', array_filter($dcaTable['palettes'] ?? [], 'is_string'));
    $wizards = array_values(array_filter(array_keys($dca), static fn (string $field): bool => 'dcaWizard' === ($dca[$field]['inputType'] ?? null) && 1 === preg_match('/[,;}]'.preg_quote($field, '/').'(?=[,;]|$)/', $palettes) && !array_key_exists($field, $payload)));

    if ([] !== $wizards && 'it-admin' === $role) {
        $before = scope();
        $proof = [];

        foreach ($wizards as $wizard) {
            [$probeExit, $probe] = console(['agent:record:update', $table, (string) $id, '--dry-run', $operator], [$wizard => null]);
            $proof[] = $wizard.': Exit '.$probeExit.' '.($probe['code'] ?? '?').', foreignTable '.($dca[$wizard]['foreignTable'] ?? '?');
            $wizards = 2 === $probeExit && 'not_in_palette' === ($probe['code'] ?? null) && scope() === $before ? $wizards : [];
        }

        if ([] !== $wizards) {
            row($table, $type, 'create-dcawizard', $role, 'grenze', 'dcaWizard-Feld ohne Wert, nicht schreibbar (Kindsätze über die eigene Tabelle): '.implode('; ', $proof));
        }
    }

    foreach ($wizards as $wizard) {
        unset($payload[$wizard]);
    }

    // Mitglieder mit Login brauchen ein Passwort; Passwortfelder sind für Agenten gesperrt. Kopie ohne Login.
    if ('tl_member' === $table && ($payload['login'] ?? false)) {
        row($table, $type, 'create-mit-login', $role, 'grenze', 'Passwort ist Pflicht und für Agenten gesperrt');
        $payload['login'] = false;
        unset($payload['username']);
    }

    $regenerated = array_keys(array_diff_assoc(array_map('serialize', $original), array_map('serialize', $payload)));
    // contao-member-directory erzeugt beim Anlegen den Profil-Alias (leer gepostet wie im Backend-Formular), auch wenn das Original keinen hat.
    if ('tl_member' === $table && array_key_exists('dirAlias', $payload)) {
        $regenerated[] = 'dirAlias';
    }
    $position = $special['position'] ?? positionOf($columns, $rawOriginal, $id);
    $denyContext = [$table, $id];
    $mailsBefore = 'tl_member' === $table ? mails() : null;
    $maxBefore = sql("SELECT MAX(id) FROM $table")[0][0];
    $scopeBefore = scope();
    [$exit, $json] = console(['agent:record:create', $table, ...$position, $operator, ...pub($table)], $payload);
    [$status, $evidence] = status($exit, $json);
    $errors = $json['fields'] ?? [];

    $scopeAfter = 0 === $exit ? $scopeBefore : scope();

    // Ungültiges Demo-Beispiel: Contao lehnt schon das Original mit seinen eigenen Werten ab (der Demo-Import umging die
    // Validierung). Belegt nur, wenn (1) der Probelauf am Original als Admin mit validation scheitert, (2) mit genau
    // denselben Feldern und Meldungen wie die Kopie, (3) jedes dieser Felder in der Datenbank leer ist (Pflichtfeld
    // ohne Wert: roh leer und laut DCA bzw. Bildgrößen-Regel Pflicht, unabhängig vom Schreibweg des Bundles) und (4) der
    // Probelauf nichts verändert hat.
    $incomplete = false;
    $probeChanged = false;

    if (2 === $exit && 'validation' === ($json['code'] ?? null) && [] !== $errors && $scopeAfter === $scopeBefore) {
        if ('it-admin' === $role) {
            [$probeExit, $probe] = console(['agent:record:update', $table, (string) $id, '--dry-run', '--operator=it-admin'], $original);
            $probeChanged = scope() !== $scopeBefore;
            $probeFields = $probe['fields'] ?? [];
            $sorted = $errors;
            ksort($probeFields);
            ksort($sorted);
            $incomplete = !$probeChanged && 2 === $probeExit && 'validation' === ($probe['code'] ?? null) && $probeFields === $sorted
                && [] === array_filter(array_keys($errors), static fn (string $field): bool => !missingRequired($rawOriginal, $field, $dca[$field] ?? []));
        } else {
            // Wie beim Admin belegt: dieselben Felder, jedes Pflichtfeld leer im Original, keine Optionsmeldung.
            $incomplete = 'grenze' === ($adminCreate[$key]['status'] ?? null) && [] === array_diff(array_keys($errors), $adminCreate[$key]['errors'])
                && [] === array_filter($errors, static fn ($message, $field): bool => !missingRequired($rawOriginal, $field, $dca[$field] ?? []) || (bool) preg_match('/Invalid option value/i', (string) $message), ARRAY_FILTER_USE_BOTH);
        }
    }

    // Tote Datei-Verweise der Demo: die Bridge lehnt eine UUID ab, die es in tl_files nicht gibt (ein Backend-Formular
    // speicherte sie still weiter). Belegt über die Datenbank: jedes beanstandete Feld ist eine binary(16)-Spalte, deren
    // Wert im Original gesetzt ist und in tl_files fehlt.
    $dead = 2 === $exit && 'invalid_input' === ($json['code'] ?? null) && [] !== $errors && $scopeAfter === $scopeBefore
        ? deadReferences($table, $id, array_keys($errors)) : null;

    if (0 !== $exit && sql("SELECT MAX(id) FROM $table")[0][0] !== $maxBefore) {
        [$status, $evidence] = ['fehler', 'Zeile trotz Fehler angelegt: '.$evidence];
    } elseif ($scopeAfter !== $scopeBefore) {
        [$status, $evidence] = ['fehler', 'Daten trotz Exit '.$exit.' verändert: '.$evidence];
    } elseif ($probeChanged) {
        [$status, $evidence] = ['fehler', 'Probelauf am Original hat Daten verändert'];
    } elseif ($incomplete) {
        [$status, $evidence] = ['grenze', 'Beispiel ungültig, Contao lehnt schon das Original ab (Pflichtfeld leer): '.implode(', ', array_keys($errors))];
    } elseif (null !== $dead) {
        [$status, $evidence] = ['grenze', $dead];
    } elseif (3 === $exit && true === ($dcaTable['config']['closed'] ?? false)) {
        // Tabelle mit config.closed (Anmeldungen der Booking-Erweiterung): das Backend bietet kein Anlegen an; keine Zeile entstanden (oben geprüft).
        [$status, $evidence] = ['gesperrt', 'DCA config.closed=true (Inventar), Exit 3, keine Zeile angelegt, Daten unverändert; Anmeldungen entstehen im Frontend-Formular'];
    } elseif (2 === $exit && 'it-admin' !== $role && 'ok' === ($adminCreate[$key]['status'] ?? null)) {
        // Verweigert nur mit Rechte-Erklärung: Der Admin hat dieselben Werte gespeichert, der Redakteur sendet kein Feld
        // mehr, ihm fehlen nur ausgeschlossene Felder ohne Feldrecht (alexf), und der Fehler ist eine Option außerhalb
        // seiner Rechte (validation, nur „Invalid option value“) oder ein Feld hinter einem Schalter, den er nicht
        // setzen darf (not_in_palette bei fehlenden Feldern). Alles andere ist ein Fehler.
        $admin = $adminCreate[$key]['payload'];
        $differs = array_keys(array_filter($payload, static fn ($value, $field): bool => array_key_exists($field, $admin) && canon($admin[$field]) !== canon($value), ARRAY_FILTER_USE_BOTH));
        $extra = array_values(array_diff(array_keys($payload), array_keys($admin)));
        $missing = array_values(array_diff(array_keys($admin), array_keys($payload)));
        $required = array_values(array_filter($missing, static fn (string $field): bool => !excludable($dca[$field] ?? []) || in_array("$table::$field", editorFields(), true)));
        $code = $json['code'] ?? null;
        // Jedes beanstandete Feld braucht seinen eigenen Rechtebeleg: eine Option, die seine Gruppen nicht erlauben, oder
        // ein Feld hinter einem Schalter, für den ihm das Feldrecht fehlt.
        $explained = [] !== $errors && match ($code) {
            'validation' => [] === array_filter($errors, static fn ($message, $field): bool => !preg_match('/Invalid option value/i', (string) $message)
                || true !== editorDenies($field, $payload[$field] ?? null, $dca[$field] ?? []), ARRAY_FILTER_USE_BOTH),
            'not_in_palette' => [] === array_diff(array_keys($errors), fieldsBehind($dcaTable, $missing, $table)),
            default => false,
        };
        [$status, $evidence] = [] === $differs && [] === $extra && [] === $required && $explained
            ? ['verweigert', 'Admin speichert dieselben Werte'.([] === $missing ? '' : ', Redakteur ohne Feldrecht: '.implode(', ', $missing)).'; '.$evidence]
            : ['fehler', 'Redakteur ohne Rechte-Erklärung'.([] === [...$differs, ...$extra, ...$required] ? '' : ', abweichend: '.implode(', ', [...$differs, ...$extra, ...$required])).'; '.$evidence];
    }

    if ('it-admin' === $role) {
        $adminCreate[$key] = ['status' => $status, 'payload' => $payload, 'errors' => array_keys($errors)];
    }

    row($table, $type, 'create', $role, $status, 0 === $exit ? 'id '.$json['id'].', Version '.$json['version'] : $evidence);

    if (0 !== $exit) {
        return;
    }

    $copy = (int) $json['id'];

    // Rundlauf: die Kopie liefert dieselbe Nutzlast (eindeutige Felder ausgenommen) …
    [$exit, $json] = console(['agent:record:get', $table, (string) $copy, '--palette', $operator]);
    $record = $json['record'] ?? [];
    $diff = [];
    $normalized = [];

    foreach ($payload as $field => $value) {
        $copied = $record[$field] ?? null;

        if (!array_key_exists($field, $record)) {
            $diff[] = $field.' (fehlt)';
        } elseif (canon($value) === canon($copied) || in_array($field, $regenerated, true)) {
            continue;
        } elseif ('date' === ($dca[$field]['eval']['rgxp'] ?? null) && is_int($value) && localMidnight($value) === $copied) {
            $normalized[] = $field.' (Datum in Contao-Zeitzone)';
        } elseif ('url' === ($dca[$field]['eval']['rgxp'] ?? null) && is_string($value) && is_string($copied) && preg_replace('/\|(url)?attr(?=}})/', '', $copied) === $value) {
            $normalized[] = $field.' (Insert-Tag-Flag)';
        } elseif ('imageSize' === ($dca[$field]['inputType'] ?? null) && '' === implode('', (array) $value) && '' === implode('', (array) $copied)) {
            $normalized[] = $field.' (leere Bildgröße: DB-Standard oder drei leere Teile wie im Formular)';
        } else {
            $diff[] = $field;
        }
    }

    // … und ihre Rohspalten gleichen dem Original für alle Felder der statischen Palette. So fällt auch ein Feld auf,
    // das record:get --palette gar nicht erst geliefert hat. Dem Redakteur dürfen nur ausschließbare Felder fehlen.
    $rawCopy = fullRow($table, $copy, $columns);
    $skip = ['id', 'pid', 'ptable', 'sorting', 'tstamp', ...$regenerated, ...array_map(static fn (string $n): string => strtok($n, ' '), $normalized)];

    // Virtuelle Felder (5.7, z. B. serverPagination) über ihre JSON-Spalte.
    foreach (staticPalette($dcaTable, $rawOriginal) as $field) {
        $config = $dca[$field] ?? [];
        $target = $config['targetColumn'] ?? null;

        if ((null === $target && !in_array($field, $columns, true)) || in_array($field, $skip, true) || !in_array($field, readableFields($dca, $columns), true)
            || ('it-admin' !== $role && !array_key_exists($field, $payload) && excludable($config) && !in_array("$table::$field", editorFields(), true))) {
            continue;
        }

        if (null === $target ? !rawEqual($rawOriginal[$field], $rawCopy[$field], $config) : !virtualEqual(virtualValue($rawOriginal, $target, $field), virtualValue($rawCopy, $target, $field))) {
            $diff[] = $field.' (roh)';
        }
    }

    $reg = count(array_filter(array_keys($payload), static fn (string $field): bool => str_starts_with($field, 'reg_')));
    $note = count($payload).' Felder gleich'.(0 === $reg ? '' : ", davon $reg reg_*").([] === $normalized ? '' : ', von Contao normalisiert: '.implode(', ', $normalized));
    row($table, $type, 'rundlauf', $role, 0 === $exit && [] === $diff ? 'ok' : 'fehler', [] === $diff ? $note : 'abweichend: '.implode(', ', array_unique($diff)));

    if ('tl_page' === $table) {
        $articles = (int) sql("SELECT COUNT(*) FROM tl_article WHERE pid = $copy")[0][0];
        [$expected, $why] = expectedArticles($copy, $role);
        row($table, $type, 'auto-artikel', $role, $articles === $expected ? 'ok' : 'fehler', "$articles Artikel, erwartet $expected: $why");

        // Demo-Host mit der Kopie einer Wurzel: Routing, Sprachwahl und 404 unverändert (frisch abgerufen).
        in_array(baseType($table, $type), ['root', 'rootfallback'], true) && 'it-admin' === $role && frontRow($type, 'frontend-kopie', 'mit Kopie auf eigener Domain');
    }

    if (null !== $mailsBefore) {
        $mails = mails();
        $ok = $mailsBefore >= 0 && $mails === $mailsBefore;
        row($table, $type, 'keine-mail', $role, $ok ? 'ok' : 'fehler', $mailsBefore < 0 ? 'Mailpit nicht erreichbar' : "Mailpit $mailsBefore → $mails");
    }

    // Sichtbarkeit: Ausblenden und Einblenden ändern zusammen genau das Umschaltfeld, mit den richtigen Werten
    // (toggle: an = sichtbar, reverseToggle: an = verborgen). Leer → leer bei Mehrfachfeldern zählt nicht (realChanges).
    $toggles = array_keys(array_filter($dca, static fn ($config): bool => ($config['toggle'] ?? false) || ($config['reverseToggle'] ?? false)));
    $before = scope();
    $rowBefore = fullRow($table, $copy, $columns);
    [$exit, $json] = console(['agent:record:visibility', $table, (string) $copy, '--hide', $operator]);
    $hiddenState = scope();
    $rowHidden = fullRow($table, $copy, $columns);

    if (2 === $exit && str_contains($json['error'] ?? '', 'toggle') && [] === $toggles && $before === $hiddenState) {
        row($table, $type, 'sichtbarkeit', $role, '-', 'kein Umschaltfeld');
    } elseif (0 !== $exit) {
        row($table, $type, 'sichtbarkeit', $role, ...failed($exit, $json, $before, $hiddenState));
    } else {
        [$exit2, $json2] = console(['agent:record:visibility', $table, (string) $copy, '--show', $operator, ...pub($table)]);
        $rowAfter = fullRow($table, $copy, $columns);

        if (0 !== $exit2) {
            row($table, $type, 'sichtbarkeit', $role, ...failed($exit2, $json2, $hiddenState, scope()));
        } else {
            $toggled = array_values(array_unique([...realChanges($rowBefore, $rowHidden, $dca), ...realChanges($rowHidden, $rowAfter, $dca)]));
            $normalized = array_diff(array_unique([...$json['changed'] ?? [], ...$json2['changed'] ?? []]), $toggled);
            $field = $toggled[0] ?? '';
            $on = static fn (string $value): bool => !in_array($value, [...EMPTY_VALUES, '0'], true);
            $reverse = (bool) ($dca[$field]['reverseToggle'] ?? false);
            $right = 1 === count($toggled) && in_array($field, $toggles, true) && $on($rowHidden[$field]) === $reverse && $on($rowAfter[$field]) !== $reverse;
            row($table, $type, 'sichtbarkeit', $role, $right ? 'ok' : 'fehler', 'geschaltet: '.implode(', ', $toggled).($right ? '' : ' (erwartet genau ein Umschaltfeld mit verborgen/sichtbar)').([] === $normalized ? '' : '; leer normalisiert: '.implode(', ', $normalized)));
        }
    }

    // Verschieben braucht eine Elterntabelle; eine Spalte sorting allein (z. B. tl_maplibre_location, Liste nach Titel) reicht nicht.
    if (in_array('sorting', $columns, true) && in_array('pid', $columns, true)) {
        $before = scope();
        $sibling = (int) ($special['sibling'] ?? $id);
        [$exit, $json] = console(['agent:record:move', $table, (string) $copy, '--before='.$sibling, $operator]);
        [$status, $evidence] = failed($exit, $json, $before, 0 === $exit ? $before : scope());

        if ('ok' === $status) {
            [[$sortCopy, $sortSample]] = sql("SELECT (SELECT sorting FROM $table WHERE id = $copy), (SELECT sorting FROM $table WHERE id = $sibling)");
            [$status, $evidence] = (int) $sortCopy < (int) $sortSample ? ['ok', "sorting $sortCopy vor $sortSample"] : ['fehler', "sorting $sortCopy nicht vor $sortSample"];
        }

        row($table, $type, 'verschieben', $role, $status, $evidence);
    } else {
        row($table, $type, 'verschieben', $role, '-', in_array('pid', $columns, true) ? 'nicht manuell sortiert' : 'keine Elterntabelle');
    }

    $before = scope();
    [$exit, $json] = console(['agent:record:delete', $table, (string) $copy, $operator]);
    [$status, $evidence] = failed($exit, $json, $before, 0 === $exit ? $before : scope());
    $gone = 0 === (int) sql("SELECT COUNT(*) FROM $table WHERE id = $copy")[0][0];

    if ('ok' === $status && !$gone) {
        [$status, $evidence] = ['fehler', 'Exit 0, Zeile noch vorhanden'];
    }

    row($table, $type, 'loeschen', $role, $status, $evidence);

    if ('ok' === $status) {
        $before = scope();
        [$exit, $json] = console(['agent:undo', (string) $json['undo_id'], $operator, ...pub($table)]);
        [$status, $evidence] = status($exit, $json);
        $restored = 1 === (int) sql("SELECT COUNT(*) FROM $table WHERE id = $copy")[0][0];

        if ('ok' === $status) {
            [$status, $evidence] = $restored ? ['ok', 'Original-ID '.$copy] : ['fehler', 'Exit 0, Zeile nicht wiederhergestellt'];
        } elseif ($restored) {
            [$status, $evidence] = ['fehler', 'Zeile trotz Exit '.$exit.' wiederhergestellt'];
        } elseif (scope() !== $before) {
            [$status, $evidence] = ['fehler', 'Daten trotz Exit '.$exit.' verändert'];
        }

        row($table, $type, 'undo', $role, $status, $evidence);
    }

    // Aufräumen; scheitert es, bleibt die Kopie stehen und wird gemeldet.
    if (1 === (int) sql("SELECT COUNT(*) FROM $table WHERE id = $copy")[0][0]) {
        [$exit] = console(['agent:record:delete', $table, (string) $copy, '--operator=it-admin']);

        if (0 !== $exit) {
            row($table, $type, 'aufraeumen', $role, 'fehler', "Kopie $copy bleibt stehen");
        }
    }
}

/**
 * Contao speichert ein reines Datum (rgxp=date) als Mitternacht in seiner Zeitzone (die PHP-Zeitzone im Container).
 */
function localMidnight(int $timestamp): int
{
    global $timezone;

    return (new DateTimeImmutable('@'.$timestamp))->setTimezone($timezone)->setTime(0, 0)->getTimestamp();
}

/**
 * SQL, das bei Fehler wirft (sql() gäbe still eine leere Liste zurück: „nichts vorhanden“ wäre ein falscher Befund).
 *
 * @return list<list<string>>
 */
function sqlStrict(string $query): array
{
    [$exit, $out] = run(['ddev', 'mysql', '-N', '-B', '-e', $query]);

    if (0 !== $exit) {
        throw new RuntimeException('SQL scheitert: '.mb_substr($query, 0, 200));
    }

    return '' === $out ? [] : array_map(static fn (string $line) => explode("\t", $line), explode("\n", rtrim($out, "\n")));
}

/**
 * Zeilen der Liste, die noch in der Datenbank stehen (eine Abfrage).
 *
 * @param list<array{string, int}> $rows
 *
 * @return list<array{string, int}>
 */
function present(array $rows): array
{
    $byTable = [];

    foreach ($rows as [$table, $id]) {
        $byTable[$table][] = $id;
    }

    $queries = [];

    foreach ($byTable as $table => $ids) {
        if (!preg_match('/^\w+$/', $table)) {
            throw new RuntimeException("Tabellenname $table");
        }

        $queries[] = "SELECT '$table', id FROM `$table` WHERE id IN (".implode(',', array_unique($ids)).')';
    }

    return [] === $queries ? [] : array_map(static fn (array $r): array => [$r[0], (int) $r[1]], sqlStrict(implode(' UNION ALL ', $queries)));
}

/**
 * Elterntabelle und -ID einer Zeile (DCA ptable bzw. Spalte ptable), null ohne Eltern.
 *
 * @return array{string, int}|null
 */
function parentOf(string $table, int $id): array|null
{
    $columns = array_column(sql("SHOW COLUMNS FROM `$table`"), 0);

    if (!in_array('pid', $columns, true)) {
        return null;
    }

    $select = in_array('ptable', $columns, true) ? 'pid, ptable' : 'pid';
    [$pid, $ptable] = (sql("SELECT $select FROM `$table` WHERE id = $id")[0] ?? []) + [null, null];
    $ptable = is_string($ptable) && '' !== $ptable && 'NULL' !== $ptable ? $ptable : (dcaOf($table)['config']['ptable'] ?? null);

    return is_string($ptable) && (int) $pid > 0 ? [$ptable, (int) $pid] : null;
}

/**
 * Löscht Zeilen über die Bridge (zuerst ohne, dann mit --force), jede einzeln bestätigt; Eltern dürfen dabei nicht verschwinden.
 *
 * @param list<array{string, int}> $rows in Anlegereihenfolge
 *
 * @return array{list<string>, list<string>, list<string>} gelöscht, offen, Elternverluste (tabelle#id)
 */
function deleteRows(array $rows): array
{
    global $registry;

    $deleted = [];
    $open = [];
    $lostParents = [];

    foreach (array_reverse($rows) as [$table, $id]) {
        // Schon weg (Kaskade eines früher gelöschten Elternteils).
        if ([] === present([[$table, $id]])) {
            continue;
        }

        $parent = parentOf($table, $id);

        foreach ([[], ['--force']] as $force) {
            console(['agent:record:delete', $table, (string) $id, '--operator=it-admin', ...$force]);

            if ([] === present([[$table, $id]])) {
                break;
            }
        }

        if ([] !== present([[$table, $id]])) {
            $open[] = "$table#$id";
        } else {
            $deleted[] = "$table#$id";

            // Das Löschen einer Kopie darf den Elternteil nicht mitnehmen (außer er ist selbst eine Kopie dieses Laufs).
            if (null !== $parent && [] === present([$parent]) && !in_array($parent, $registry, true)) {
                $lostParents[] = $parent[0].'#'.$parent[1];
            }
        }
    }

    return [$deleted, $open, $lostParents];
}

/**
 * Kinder, die nach dem Löschen ihrer Eltern stehen geblieben sind (DCA ctable).
 *
 * @param list<array{string, int}> $rows
 *
 * @return list<string> kindtabelle:anzahl
 */
function orphanChildren(array $rows): array
{
    $gone = array_map('unserialize', array_diff(array_map('serialize', $rows), array_map('serialize', present($rows))));
    $byTable = [];

    foreach ($gone as [$table, $id]) {
        $byTable[$table][] = $id;
    }

    $queries = [];

    foreach ($byTable as $table => $ids) {
        foreach (dcaOf($table)['config']['ctable'] ?? [] as $child) {
            $columns = array_column(sql("SHOW COLUMNS FROM `$child`"), 0);

            if (in_array('pid', $columns, true)) {
                $queries[] = "SELECT '$child', COUNT(*) FROM `$child` WHERE pid IN (".implode(',', array_unique($ids)).')'.(in_array('ptable', $columns, true) ? " AND ptable = '$table'" : '');
            }
        }
    }

    return array_map(static fn (array $r): string => $r[0].':'.$r[1], array_filter([] === $queries ? [] : sqlStrict(implode(' UNION ALL ', $queries)), static fn (array $r): bool => (int) $r[1] > 0));
}

/**
 * Räumt alles ab, was dieser Lauf angelegt hat: Zeilen der Registry (Reste löschen, jedes Ergebnis bestätigt), Kinderreste,
 * Arbeitsordner auf der Platte. Idempotent: ohne Reste ein Abfragen-Durchlauf ohne Wirkung.
 *
 * @return array{status: string, evidence: string}
 */
function cleanup(): array
{
    global $registry, $history, $paths, $created;

    $problems = [];
    $notes = [];
    $open = present($registry);

    if ([] !== $open) {
        [$deleted, $left, $lost] = deleteRows($open);
        $registry = array_map(static fn (string $entry): array => [strstr($entry, '#', true), (int) substr(strstr($entry, '#'), 1)], $left);
        [] === $deleted || $notes[] = count($deleted).' Reste gelöscht ('.implode(', ', array_slice($deleted, 0, 8)).(count($deleted) > 8 ? ', …' : '').')';
        [] === $left || $problems[] = 'offen: '.implode(', ', $left);
        [] === $lost || $problems[] = 'Eltern verschwunden: '.implode(', ', $lost);
    } else {
        $registry = [];
    }

    global $probeSql;

    foreach ($probeSql as $key => $delete) {
        sql($delete);
        unset($probeSql[$key]);
        $notes[] = 'SQL-Probezeile gelöscht ('.mb_substr($delete, 12, 60).')';
    }

    $children = [] === $history ? [] : orphanChildren($history);
    $history = [];
    [] === $children || $problems[] = 'Kinderreste: '.implode(', ', $children);

    foreach (array_keys($paths) as $path) {
        if (onDisk($path) || fileRows($path) > 0) {
            console(['agent:file:delete', $path, '--recursive', '--force', '--operator=it-admin']);
            sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid NOT IN (SELECT id FROM tl_files)");
            $notes[] = "Ordner $path gelöscht";

            if (onDisk($path) || fileRows($path) > 0) {
                $problems[] = "Ordner $path bleibt stehen";
            }
        }
    }

    return ['status' => [] === $problems ? 'ok' : 'fehler', 'evidence' => "$created Zeilen registriert; ".([] === [...$notes, ...$problems] ? 'nichts übrig' : implode('; ', [...$notes, ...$problems]))];
}

/**
 * Vorlauf: Reste früherer abgebrochener Läufe mit Marker (acli- und sechs Hexzeichen in Titel, Alias, Name, dns …) und die
 * festen Namen der Fixtures löschen und melden. Zeilen ohne Marker kennt nur die Registry des eigenen Laufs; run.sh setzt
 * dafür vorher den Snapshot zurück.
 */
function sweep(): void
{
    global $segmentLabel;

    $fixed = ['tl_layout' => "`name` = 'acli-modern'", 'tl_page' => "`dns` IN ('acli-root.invalid', 'acli-fb.invalid')", 'tl_autolink' => "`tag` = 'acli-wurzel'", 'tl_maplibre_location' => "`title` = 'Acli Matrix Geocoding'"];
    // tl_files: Dateien räumen registerPath() und run.sh (files_check); Zeilen mit Marker lassen sich nicht über record:delete löschen.
    $tables = "'".implode("','", array_diff(WATCHED, ['tl_version', 'tl_undo', 'tl_files']))."'";
    $conditions = [];

    foreach (sql("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('varchar', 'char') AND TABLE_NAME IN ($tables) AND TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id')") as [$table, $column]) {
        $conditions[$table][] = "`$column` REGEXP 'acli-[0-9a-f]{6}([-@.]|$)'";
    }

    $queries = [];

    foreach ($conditions as $table => $columns) {
        $queries[] = "SELECT '$table', id FROM `$table` WHERE ".implode(' OR ', [...$columns, ...(isset($fixed[$table]) ? [$fixed[$table]] : [])]);
    }

    $found = array_map(static fn (array $r): array => [$r[0], (int) $r[1]], [] === $queries ? [] : sqlStrict(implode(' UNION ALL ', $queries)));

    if ([] === $found) {
        return;
    }

    fwrite(STDERR, 'Vorlauf-Sweep: '.count($found)." Reste mit Marker gefunden, werden gelöscht.\n");
    [$deleted, $open] = deleteRows($found);
    row('-', $segmentLabel, 'vorlauf-sweep', 'it-admin', [] === $open ? 'ok' : 'fehler', count($found).' Reste früherer Läufe: '.implode(', ', array_slice([...$deleted, ...$open], 0, 12)).([] === $open ? ', gelöscht' : ', offen: '.implode(', ', $open)));
}

/**
 * Das Typuniversum der Instanz aus agent:inventory (nicht describe --types: das ist rechtegefiltert): registrierte
 * Inhaltselemente (TL_CTE), Module (FE_MOD), Formularfelder (TL_FFL), Seitentypen (TL_PTY ∪ pages.types ∪ Paletten, auch
 * die Legacy-Palette rootfallback) und Node-Typen (Optionen des Felds type). Versionsweichen nur hierüber, nie über die
 * Contao-Version.
 *
 * @return array<string, array<string, string|null>> Tabelle → Typ → Klasse
 */
function typeUniverse(): array
{
    $globals = inventory()['globals'] ?? [];
    $flat = static function (array $groups): array {
        $all = [];

        foreach ($groups as $group) {
            foreach (is_array($group) ? $group : [] as $type => $class) {
                $all[(string) $type] = is_string($class) ? $class : null;
            }
        }

        return $all;
    };
    $pages = [];

    foreach ([...array_keys($globals['TL_PTY'] ?? []), ...(inventory()['pages']['types'] ?? []), ...array_keys(dcaOf('tl_page')['palettes'] ?? [])] as $type) {
        if (!in_array($type, ['__selector__', 'default'], true)) {
            $pages[(string) $type] = $globals['TL_PTY'][$type] ?? null;
        }
    }

    return [
        'tl_page' => $pages,
        'tl_content' => $flat($globals['TL_CTE'] ?? []),
        'tl_module' => $flat($globals['FE_MOD'] ?? []),
        'tl_form_field' => array_map(static fn ($class): string|null => is_string($class) ? $class : null, $globals['TL_FFL'] ?? []),
        'tl_node' => array_fill_keys(array_map('strval', dcaOf('tl_node')['fields']['type']['options'] ?? []), null),
    ];
}

/**
 * Typ ohne Zeilen: Grund aus der Palette der Instanz (kein Beispiel, RSCE dynamisch, braucht Datei oder Template).
 */
function missingReason(string $table, string $type, string|null $class): string
{
    // Nur ein Beleg im Text: Fixtures entstehen unabhängig davon (siehe die Fixture-Abschnitte), die Zeile bleibt `fehlt`.
    return missingBase($table, $type, $class).'; kein Fixture';
}

function missingBase(string $table, string $type, string|null $class): string
{
    $dcaTable = dcaOf($table);

    if (str_contains((string) $class, 'CustomElement') || str_starts_with($type, 'rsce_')) {
        return 'RSCE: Palette dynamisch (Templates der Instanz), kein Beispiel';
    }

    if (!isset(($dcaTable['palettes'] ?? [])[$type])) {
        return 'kein Beispiel (keine eigene Palette im DCA)';
    }

    $mandatory = array_values(array_filter(staticPalette($dcaTable, ['type' => $type]), static fn (string $field): bool => (bool) ($dcaTable['fields'][$field]['eval']['mandatory'] ?? false)));
    $files = array_values(array_filter($mandatory, static fn (string $field): bool => 'fileTree' === ($dcaTable['fields'][$field]['inputType'] ?? null)));
    $templates = array_values(array_filter($mandatory, static fn (string $field): bool => 1 === preg_match('/tpl|template/i', $field)));

    return match (true) {
        [] !== $files => 'braucht Datei (Pflichtfeld '.implode(', ', $files).')',
        [] !== $templates => 'braucht Template (Pflichtfeld '.implode(', ', $templates).')',
        default => 'kein Beispiel'.([] === $mandatory ? '' : '; Pflichtfelder: '.implode(', ', $mandatory)),
    };
}

/**
 * Grundtyp einer Matrixzeile: ohne Zusatz in Klammern; tl_page '-' ist der Typ regular.
 */
function baseType(string $table, string $type): string
{
    return 'tl_page' === $table && '-' === $type ? 'regular' : (string) strtok($type, ' ');
}

/**
 * Jeder registrierte Typ ohne Beispiel bekommt eine Zeile mit Status fehlt.
 */
function missingRows(): void
{
    global $emitted, $samples;

    $have = $emitted;

    foreach ($samples as [$table, $type]) {
        $have[$table][baseType($table, $type)] = true;
    }

    foreach (typeUniverse() as $table => $types) {
        foreach ($types as $type => $class) {
            if (!isset($have[$table][$type])) {
                row($table, $type, '-', 'it-admin', 'fehlt', missingReason($table, $type, $class));
            }
        }
    }
}

/**
 * Spalten, die der Befehl wirklich geschrieben hat, wie mysql -B sie ausgibt (Rückwärtsschrägstrich, Tab, Zeilenumbruch, NUL).
 */
function batchText(mixed $value): string
{
    return null === $value ? SQL_NULL : strtr((string) $value, ['\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\t" => '\\t']);
}

/**
 * version:restore je versionierter Tabelle (DCA enableVersioning): Kopie anlegen, Version und Rohzeile festhalten, ein
 * versioniertes Textfeld ändern (neue Version, abweichender Wert belegt), genau die festgehaltene Version wiederherstellen.
 * Versionierte Spalten (Schlüssel der Version, ohne id/pid/ptable/sorting und versionize=false; auch tstamp) müssen dem
 * Zielstand (Daten der Version in tl_version) gleichen, alle anderen dem Stand vor dem Restore (Versions::restore()).
 * reset_fields, dropped_fields und conflict werden ausgewertet.
 */
function versionMatrix(): void
{
    global $samples, $versionWhy;

    $versionWhy = [];
    $versioned = array_keys(array_filter(inventory()['dca'], static fn ($table): bool => is_array($table) && is_array($table['config'] ?? null) && true === ($table['config']['enableVersioning'] ?? false)));
    $done = [];

    foreach ($samples as [$table, $type, $id]) {
        // Taugt ein Beispiel nicht (kein Textfeld, Kopie nicht anlegbar), kommt das nächste der Tabelle dran.
        if (in_array($table, $versioned, true) && !($done[$table] ?? false)) {
            fwrite(STDERR, "version:restore $table $type #$id\n");
            $done[$table] = versionRow($table, $type, $id);
        }
    }

    foreach ($versioned as $table) {
        if (!($done[$table] ?? false) && [] !== sql("SHOW TABLES LIKE '$table'") && !versionFixed($table)) {
            row($table, '-', 'version-restore', 'it-admin', 'fehlt', isset($done[$table]) ? 'kein Beispiel: '.($versionWhy[$table] ?? '?') : 'kein Beispiel: Tabelle ohne Matrix-Beispiel');
        }
    }
}

/**
 * SQL-Proben (Zeilen mit fester ID, synthetische tl_version-Zeilen) abbruchsicher: das Löschen steht in $probeSql, bevor die Zeile
 * entsteht; cleanup() (auch per register_shutdown_function nach SIGINT/SIGTERM, wo finally nicht läuft) führt Reste aus und meldet sie.
 *
 * @var array<string, string> Schlüssel → DELETE-Anweisung
 */
$probeSql = [];

function probeAdd(string $delete): string
{
    global $probeSql;

    return $probeSql[md5($delete)] = $delete;
}

function probeDone(string $delete): void
{
    global $probeSql;

    sql($delete);
    unset($probeSql[md5($delete)]);
}

/**
 * Zeile mit fester ID für eine Probe anlegen (SQL, nur Testinstanz) und danach wieder löschen.
 */
function withRow(string $table, string $set, callable $probe): mixed
{
    $id = 987654;
    $delete = probeAdd("DELETE FROM $table WHERE id = $id");

    sql($delete);
    sqlStrict("INSERT INTO $table SET id = $id, $set");

    try {
        return $probe($id);
    } finally {
        probeDone($delete);
    }
}

/**
 * Prüfsumme der Sperr-Tabellen (nur CHECKSUM, keine Inhalte): Zustand der Tabellen, die die Sperrproben berühren könnten.
 */
function lockedScope(): string
{
    static $tables = null;
    $tables ??= array_values(array_filter(['tl_user', 'tl_user_group', 'tl_lead', 'tl_lead_data', 'tl_lead_export', 'tl_preview_link'], static fn (string $table): bool => [] !== sql("SHOW TABLES LIKE '$table'")));

    return md5(serialize(sqlStrict('CHECKSUM TABLE '.implode(', ', $tables))));
}

/**
 * L2: Versionstabellen ohne Matrix-Beispiel mit festem, gemessenem Status. gesperrt: die Bridge sperrt die Tabelle (Exit 3
 * denied, CHECKSUM der Matrix- und der Sperr-Tabellen gleich). grenze: kein DC_Table (tl_files DC_Folder, tl_cfg_tag Treiber des
 * Bundles) bzw. in dieser Version kein Backend-Modul (tl_calendar_feed 5.7). fehlt mit Grund: Backend-Hilfstabelle, in der
 * Referenzinstallation nicht vorhanden.
 *
 * @return bool true, wenn eine Zeile ausgegeben wurde
 */
function versionFixed(string $table): bool
{
    global $dir;

    $admin = '--operator=it-admin';
    $first = static fn (string $t): int => (int) (sql("SELECT MIN(id) FROM $t")[0][0] ?? 0);
    // Probe mit vorhandener Zeile und einer eigenen Versionszeile (SQL, abbruchsicher gelöscht): ohne Version käme not_found vor dem Sperrgrund.
    $restore = static function (int $id) use ($table, $admin): array {
        $delete = probeAdd("DELETE FROM tl_version WHERE fromTable = '$table' AND pid = $id AND version = 987");
        sql($delete);
        sqlStrict("INSERT INTO tl_version SET fromTable = '$table', pid = $id, version = 987, tstamp = UNIX_TIMESTAMP(), userid = 0, username = 'agent', description = 'acli', active = 0, data = 'a:0:{}'");

        try {
            $scope = scope().lockedScope();
            [$exit, $json] = console(['agent:version:restore', $table, (string) $id, '987', $admin]);

            return [$exit, $json, scope().lockedScope() === $scope];
        } finally {
            probeDone($delete);
        }
    };
    // Zeilen dieser Tabellen stehen in nlMatrix() (Segment newsletter), mit eigenen Probedaten.
    if (in_array($table, ['tl_newsletter_channel', 'tl_newsletter', 'tl_newsletter_recipients', 'tl_comments', 'tl_favorites'], true)) {
        return true;
    }

    $locked = ['tl_nc_gateway' => 'RecordWriter::READ_ONLY_TABLES', 'tl_lead' => 'RecordWriter::READ_ONLY_TABLES', 'tl_lead_export' => 'RecordWriter::READ_ONLY_TABLES',
        'tl_user' => 'RecordReader::BLOCKED_TABLES', 'tl_user_group' => 'RecordReader::BLOCKED_TABLES', 'tl_preview_link' => 'RecordReader::UNREADABLE_TABLES'];

    if (isset($locked[$table])) {
        [$exit, $json, $same] = 'tl_preview_link' === $table
            ? withRow($table, 'tstamp = UNIX_TIMESTAMP()', static fn (int $id): array => $restore($id))
            : $restore(max(1, $first($table)));
        l1bRefusal($table, '-', 'version-restore', 'it-admin', $exit, $json, 3, ['denied'], $same, 'Bridge sperrt die Tabelle: '.$locked[$table], 'gesperrt');

        return true;
    }

    if (in_array($table, ['tl_files', 'tl_cfg_tag'], true)) {
        [$exit, $json, $same] = 'tl_files' === $table ? $restore(max(1, $first($table))) : withRow($table, "tstamp = UNIX_TIMESTAMP(), name = 'acli_version_probe'", $restore);
        $grep = static fn (string $pattern, string ...$files): string => str_replace($dir.'/', '', (string) strtok((string) shell_exec('grep -n '.escapeshellarg($pattern).' '.implode(' ', array_map(static fn (string $f): string => escapeshellarg($dir.'/'.$f), $files)).' 2>/dev/null | head -1'), "\n"));
        $why = 'tl_files' === $table
            ? 'dataContainer DC_Folder ('.$grep('DC_Folder::class', 'vendor/contao/core-bundle/contao/dca/tl_files.php').' in contao/core-bundle), die Bridge verlangt genau DC_Table (RecordReader::load()); Dateimetadaten nur über agent:file:meta, Versionen der Dateien nicht wiederherstellbar (docs/grenzen.md, Zeile Dateien)'
            : 'dataContainer '.$grep('dataContainer', 'vendor/codefog/tags-bundle/contao/dca/tl_cfg_tag.php', 'vendor/codefog/tags-bundle/src/Resources/contao/dca/tl_cfg_tag.php').' (Codefog\\TagsBundle\\Driver extends DC_Table), die Bridge verlangt genau DC_Table (RecordReader::load()); möglicher späterer Ausbau';
        l1bRefusal($table, '-', 'version-restore', 'it-admin', $exit, $json, 2, ['invalid_input'], $same, $why, 'grenze');

        return true;
    }

    if ('tl_calendar_feed' === $table) {
        $tables = [];

        foreach (inventory()['globals']['BE_MOD'] ?? [] as $group) {
            foreach (is_array($group) ? $group : [] as $name => $module) {
                is_array($module) && in_array('calendar', [(string) $name], true) && array_push($tables, ...array_map('strval', (array) ($module['tables'] ?? [])));
            }
        }

        $anyModule = [] !== array_filter(inventory()['globals']['BE_MOD'] ?? [], static fn ($group): bool => is_array($group) && [] !== array_filter($group, static fn ($module): bool => is_array($module) && in_array('tl_calendar_feed', (array) ($module['tables'] ?? []), true)));

        if ($anyModule) {
            return false;
        }

        // Tatsächlicher version:restore-Aufruf an einer Probezeile mit eigener Versionszeile.
        [$exit, $json, $same] = withRow($table, "tstamp = UNIX_TIMESTAMP(), title = 'acli_probe', alias = 'acli_probe', language = 'de'", $restore);
        l1bRefusal($table, '-', 'version-restore', 'it-admin', $exit, $json, 2, ['invalid_input'], $same, 'kein Backend-Modul bearbeitet tl_calendar_feed (BE_MOD calendar im Inventar der Instanz: '.implode(', ', $tables).'); Feeds sind in dieser Contao-Version Seiten vom Typ calendar_feed; das Backend kann die Tabelle nicht bearbeiten', 'grenze');

        return true;
    }

    return false;
}

/**
 * @return bool true, wenn die Zeile ausgegeben wurde (sonst: dieses Beispiel taugt nicht, das nächste versuchen)
 */
function versionRow(string $table, string $type, int $id): bool
{
    global $versionWhy;

    $role = 'it-admin';
    $operator = '--operator='.$role;
    $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);
    $dca = dcaOf($table)['fields'] ?? [];
    [$exit, $json] = console(['agent:record:get', $table, (string) $id, '--palette', $operator]);

    if (0 !== $exit) {
        $versionWhy[$table] = "get #$id Exit $exit";

        return false;
    }

    $rawOriginal = fullRow($table, $id, $columns);
    $payload = uniquePayload($table, $json['record']);
    $field = null;

    // Ein einfaches Textfeld: Spalte, ohne Muster (rgxp), kein Alias, nicht virtuell oder gesperrt (eindeutige Felder tragen den Marker).
    foreach ($payload as $name => $value) {
        $c = $dca[$name] ?? [];
        $eval = $c['eval'] ?? [];

        if (in_array($c['inputType'] ?? null, ['text', 'textarea'], true) && in_array($name, $columns, true) && !isset($c['targetColumn']) && !isset($eval['rgxp'])
            && 'alias' !== $name && false !== ($eval['versionize'] ?? null) && !($eval['readonly'] ?? false) && !($eval['disabled'] ?? false)
            && !($eval['doNotSaveEmpty'] ?? false) && (null === $value || is_string($value)) && '' !== (string) $value) {
            $field = $name;
            $maxlength = (int) ($eval['maxlength'] ?? 0);
            break;
        }
    }

    if (null === $field) {
        $versionWhy[$table] = 'kein änderbares Textfeld in den Beispielen';

        return false;
    }

    if ('tl_member' === $table && ($payload['login'] ?? false)) {
        $payload['login'] = false;
        unset($payload['username']);
    }

    [$exit, $json] = console(['agent:record:create', $table, ...positionOf($columns, $rawOriginal, $id), $operator, ...pub($table)], $payload);

    if (0 !== $exit) {
        $versionWhy[$table] = "Kopie von $type #$id nicht anlegbar: Exit $exit ".($json['code'] ?? '?');

        return false;
    }

    $copy = (int) $json['id'];
    $held = (int) ($json['version'] ?? 0);
    $versions = static fn (): array => array_map('intval', array_column(sql("SELECT version FROM tl_version WHERE fromTable = '$table' AND pid = $copy ORDER BY version"), 0));

    if ($held < 1 || !in_array($held, $versions(), true)) {
        row($table, $type, 'version-restore', $role, 'fehler', "create ohne Version (Antwort {$json['version']}, tl_version: ".implode(',', $versions()).')');

        return true;
    }

    $row1 = fullRow($table, $copy, $columns);
    $new = mb_substr((string) $payload[$field].' acli-v', 0, $maxlength > 0 ? $maxlength : null);
    [$exit, $update] = console(['agent:record:update', $table, (string) $copy, $operator, ...pub($table)], [$field => $new]);
    $row2 = fullRow($table, $copy, $columns);

    if (0 !== $exit || max($versions()) <= $held || rawEqual($row1[$field], $row2[$field], $dca[$field] ?? [])) {
        row($table, $type, 'version-restore', $role, 'fehler', "Vorbereitung: update von $field ".(0 !== $exit ? "Exit $exit ".($update['code'] ?? '?').' '.($update['error'] ?? '') : 'ohne neue Version oder ohne abweichenden Wert'));

        return true;
    }

    $data = (array) @unserialize((string) hex2bin((string) (sql("SELECT HEX(data) FROM tl_version WHERE fromTable = '$table' AND pid = $copy AND version = $held")[0][0] ?? '')), ['allowed_classes' => false]);
    $before = scope();
    [$exit, $restore] = console(['agent:version:restore', $table, (string) $copy, (string) $held, $operator, ...pub($table)]);
    $reset = (array) ($restore['reset_fields'] ?? []);
    $dropped = (array) ($restore['dropped_fields'] ?? []);

    if (0 !== $exit) {
        // conflict mit reset_fields: Contao würde Spalten leeren, die die Version nicht kennt; die Bridge verlangt --force (Zustand unverändert belegt).
        [$status, $evidence] = 4 === $exit && 'conflict' === ($restore['code'] ?? null) && [] !== ($restore['fields'] ?? []) && scope() === $before
            ? ['grenze', 'conflict ohne --force: '.implode(', ', array_keys($restore['fields'])).'; Daten unverändert']
            : failed($exit, $restore, $before, scope());
        row($table, $type, 'version-restore', $role, $status, $evidence);
    } else {
        $row3 = fullRow($table, $copy, $columns);
        $structural = ['id', 'pid', 'ptable', 'sorting'];
        $target = [];
        $other = [];

        foreach ($columns as $column) {
            if (!in_array($column, $structural, true) && array_key_exists($column, $data) && false !== ($dca[$column]['eval']['versionize'] ?? null)) {
                $target[] = $column;
            } else {
                $other[] = $column;
            }
        }

        $wrongTarget = array_values(array_filter($target, static fn (string $column): bool => !rawEqual(batchText($data[$column]), $row3[$column], $dca[$column] ?? [])));
        $wrongOther = array_values(array_filter($other, static fn (string $column): bool => !rawEqual($row2[$column], $row3[$column], $dca[$column] ?? [])));
        $active = array_map('intval', array_column(sql("SELECT version FROM tl_version WHERE fromTable = '$table' AND pid = $copy AND active = 1"), 0));
        $problems = [
            ...(rawEqual($row1[$field], $row3[$field], $dca[$field] ?? []) ? [] : ["$field nicht auf den alten Wert"]),
            ...([] === $wrongTarget ? [] : ['versionierte Spalten ≠ Zielstand: '.implode(', ', $wrongTarget)]),
            ...([] === $wrongOther ? [] : ['übrige Spalten ≠ Stand vor Restore: '.implode(', ', $wrongOther)]),
            ...([] === $reset ? [] : ['reset_fields: '.implode(', ', $reset)]),
            ...([] === $dropped ? [] : ['dropped_fields: '.implode(', ', $dropped)]),
            ...([$held] === $active ? [] : ['aktive Version '.implode(',', $active).' statt '.$held]),
        ];
        row($table, $type, 'version-restore', $role, [] === $problems ? 'ok' : 'fehler', [] === $problems
            ? "Version $held von $field wiederhergestellt (Version ".max($versions()).' davor); '.count($target).' versionierte Spalten inkl. tstamp gleich Zielstand, '.count($other).' übrige gleich Stand vor Restore'
            : implode('; ', $problems));
    }

    console(['agent:record:delete', $table, (string) $copy, $operator]);

    return true;
}

/**
 * Position für record:create einer Kopie neben dem Beispiel.
 *
 * @param list<string>          $columns
 * @param array<string, string> $raw
 *
 * @return list<string>
 */
function positionOf(array $columns, array $raw, int $id): array
{
    $position = match (true) {
        !in_array('pid', $columns, true) => [],
        in_array('sorting', $columns, true) => ['--after='.$id],
        default => ['--into='.$raw['pid']],
    };

    if (in_array('ptable', $columns, true) && [] !== $position && str_starts_with($position[0], '--into')) {
        $position[] = '--ptable='.$raw['ptable'];
    }

    return $position;
}

/*
 * L1b: Fixtures für Typen mit Risiko (Seiten, Inhalte, Module, Formularfelder, Nodes). Alles nur über die Bridge angelegt
 * (record:create, Registry in console()), aufgeräumt von cleanup(). Pflichtfelder stammen aus agent:describe der jeweiligen
 * Instanz; ein Typ, den die Instanz nicht registriert, bekommt kein Fixture.
 */

/**
 * Erwartete Auto-Artikel einer neuen Seite, unabhängig vom Befehl aus Contaos eigenen Regeln abgeleitet: Seitentypen mit
 * contentComposition=false (PageRegistry::DISABLE_CONTENT_COMPOSITION, AsPage der Controller: root, redirect, news_feed, calendar_feed;
 * forward, logout), Fehlerseiten 401/403/404 nur ohne Autoforward (ErrorPageController), und der ContentCompositionVoter lässt
 * einen Artikel nur zu, wenn die Seitenkette ein Layout mit Artikelmodul (mod=0) liefert (PageModel::loadDetails: eigenes Layout,
 * sonst subpageLayout/Layout des ersten Elternteils mit includeLayout). Redakteur zusätzlich mit Recht auf tl_article.
 *
 * @return array{int, string} erwartete Anzahl und Begründung
 */
function expectedArticles(int $page, string $role): array
{
    [$type, $autoforward, $include, $layout] = sql("SELECT type, autoforward, includeLayout, layout FROM tl_page WHERE id = $page")[0];

    if (in_array($type, ['root', 'forward', 'logout', 'redirect', 'news_feed', 'calendar_feed'], true)) {
        return [0, "Seitentyp $type ohne Inhaltszusammenstellung (contentComposition=false)"];
    }

    if (in_array($type, ['error_401', 'error_403', 'error_404'], true) && '1' === $autoforward) {
        return [0, 'Fehlerseite mit Autoforward'];
    }

    $layoutId = '1' === $include ? (int) $layout : 0;
    [$parent] = sql("SELECT pid FROM tl_page WHERE id = $page")[0];

    for ($parent = (int) $parent; 0 === $layoutId && $parent > 0;) {
        [$pid, $parentInclude, $parentLayout, $sub] = sql("SELECT pid, includeLayout, layout, subpageLayout FROM tl_page WHERE id = $parent")[0];
        '1' === $parentInclude && $layoutId = (int) ($sub ?: $parentLayout);
        $parent = (int) $pid;
    }

    if (0 === $layoutId) {
        return [0, 'kein Layout in der Seitenkette (ContentCompositionVoter verweigert den Artikel)'];
    }

    $modules = (array) @unserialize((string) (sql("SELECT modules FROM tl_layout WHERE id = $layoutId")[0][0] ?? ''), ['allowed_classes' => false]);
    $article = [] !== array_filter($modules, static fn ($config): bool => is_array($config) && 0 === (int) ($config['mod'] ?? -1) && '' !== (string) ($config['col'] ?? ''));

    if (!$article) {
        return [0, "Layout $layoutId ohne Artikelmodul"];
    }

    if ('it-admin' !== $role && null !== tableDenied('h.lewis', 'tl_article', 'create')) {
        return [0, 'Redakteur darf keine Artikel anlegen: '.tableDenied('h.lewis', 'tl_article', 'create')];
    }

    return [1, "Layout $layoutId mit Artikelmodul"];
}

/**
 * Antwort des Demo-Hosts ohne Cache: je Abruf eine neue Abfragezeichenfolge (eigener Cache-Schlüssel), Contao-Cache muss miss
 * melden; Seitenkörper ohne Anfrage-Token, Nonce und die eigene Zeichenfolge.
 *
 * @param list<string> $headers
 *
 * @return array{int, string, string, string} Status, Location, Contao-Cache, Prüfsumme des Körpers
 */
function frontGet(string $path, array $headers = []): array
{
    global $dir;

    $x = bin2hex(random_bytes(4));
    $url = 'https://'.basename($dir).'.ddev.site'.str_replace('XID', $x, $path);
    [, $out] = run(['curl', '-sk', '-i', ...array_merge(...array_map(static fn (string $header): array => ['-H', $header], $headers)), $url]);
    [$head, $body] = explode("\r\n\r\n", $out, 2) + [1 => ''];
    preg_match('/^HTTP\/[\d.]+ (\d+)/', $head, $status);
    preg_match('/^location: (.*)$/mi', $head, $location);
    preg_match('/^contao-cache: (.*)$/mi', $head, $cache);
    $body = (string) preg_replace(['/(REQUEST_TOKEN" value=")[^"]*/', '/nonce="[^"]*"/'], ['$1', 'nonce=""'], str_replace($x, 'XID', $body));

    return [(int) ($status[1] ?? 0), trim($location[1] ?? ''), trim($cache[1] ?? ''), md5($body)];
}

/**
 * Demo-Host frisch abgerufen: Startseite ohne und mit Sprachwahl (Accept-Language it, de) und eine nicht vorhandene Seite (404).
 *
 * @return array<string, array{int, string, string, string}>
 */
function frontSnap(): array
{
    return [
        '/' => frontGet('/?acli=XID'),
        '/ it' => frontGet('/?acli=XID', ['Accept-Language: it']),
        '/ de' => frontGet('/?acli=XID', ['Accept-Language: de']),
        '404' => frontGet('/acli-404-XID'),
    ];
}

/**
 * Zeile Demo-Host gegen den Stand vor den Root-Schritten ($frontBase).
 */
function frontRow(string $type, string $operation, string $stage): void
{
    global $frontBase;

    if (null === $frontBase) {
        return;
    }

    $now = frontSnap();
    $same = array_keys(array_filter($now, static fn (array $snap, string $url): bool => array_slice($snap, 0, 2) === array_slice($frontBase[$url], 0, 2) && $snap[3] === $frontBase[$url][3], ARRAY_FILTER_USE_BOTH));
    $fresh = [] === array_filter($now, static fn (array $snap): bool => !str_starts_with($snap[2], 'miss'));
    $differs = array_diff(array_keys($now), $same);
    row('tl_page', $type, $operation, 'it-admin', [] === $differs && $fresh ? 'ok' : 'fehler', [] === $differs && $fresh
        ? "Demo-Host $stage: / ohne und mit Accept-Language it/de und 404 frisch abgerufen (Contao-Cache miss), Status ".implode('/', array_map(static fn (array $snap): int => $snap[0], $now)).', Seitenkörper gleich wie vor den Root-Schritten'
        : "Demo-Host $stage: abweichend ".implode(', ', $differs).($fresh ? '' : '; Antwort kam aus dem Cache'));
}

/**
 * Fixture über die Bridge anlegen und (wenn gewünscht) als Beispiel für den Lebenszyklus vormerken. Nur Typen, die die Instanz
 * registriert; ein Beispiel mit gleicher Bezeichnung (Demo) wird nicht doppelt gemessen. $force: auch ohne Segment als Grundlage anlegen.
 * $special: Position der Kopie ('position') und Geschwister zum Verschieben ('sibling'), wenn die Kopie nicht neben dem Original liegen kann.
 */
function l1bFixture(string $table, string $type, array $position, array $values, bool $force = false, bool $sample = true, array $special = []): int
{
    global $samples;

    $asSample = $sample && (wanted("$table:$type") || wantedMatrix('version'));
    $universe = typeUniverse();

    if ((isset($universe[$table]) && !array_key_exists(baseType($table, $type), $universe[$table])) || (!$asSample && !$force)) {
        return 0;
    }

    foreach ($samples as [$sampleTable, $sampleType]) {
        if ($sampleTable === $table && $sampleType === $type) {
            return 0;
        }
    }

    [$exit, $json] = console(['agent:record:create', $table, ...$position, '--operator=it-admin'], $values);

    if (0 !== $exit) {
        row($table, $type, 'fixture', 'it-admin', ...status($exit, $json));

        return 0;
    }

    $asSample && $samples[] = [$table, $type, (int) $json['id'], $special];

    return (int) $json['id'];
}

/**
 * Gemeinsame Grundlagen der Fixtures, je Lauf einmal angelegt: Wurzel mit Layout, Sprungziel, Mitgliedergruppe,
 * Benachrichtigungen, Formular, Node, Testdateien. 0, wenn nicht anlegbar.
 */
function l1bBase(string $name): int|string
{
    global $marker;
    static $ids = [];

    if (array_key_exists($name, $ids)) {
        return $ids[$name];
    }

    $ids[$name] = 0;

    // Stand des Demo-Hosts vor dem ersten Root-Schritt (Vergleichswert für frontRow()).
    if ('root' === $name) {
        global $frontBase;
        $frontBase ??= frontSnap();
    }

    $ids[$name] = match ($name) {
        'layout' => (int) (sql("SELECT layout FROM tl_page WHERE type = 'root' AND includeLayout = 1 AND layout > 0 ORDER BY id LIMIT 1")[0][0] ?? 0),
        'root' => l1bFixture('tl_page', 'root', [], ['title' => "$marker-root", 'alias' => "$marker-root", 'type' => 'root', 'language' => 'it', 'dns' => 'acli-root.invalid', 'disableLanguageRedirect' => true, 'published' => true, 'includeLayout' => true, 'layout' => l1bBase('layout')], true),
        'page' => ($root = l1bBase('root')) > 0 ? l1bFixture('tl_page', 'regular (Layout der Wurzel)', ['--into='.$root], ['title' => "$marker-seite", 'alias' => "$marker-seite", 'type' => 'regular'], true) : 0,
        'group' => l1bFixture('tl_member_group', 'acli', [], ['name' => "$marker-gruppe"], true, false),
        'notification-registration' => [] !== sql("SHOW TABLES LIKE 'tl_nc_notification'") ? l1bFixture('tl_nc_notification', 'member_registration', [], ['title' => "$marker-registrierung", 'type' => 'member_registration'], true, false) : 0,
        'notification-password' => [] !== sql("SHOW TABLES LIKE 'tl_nc_notification'") ? l1bFixture('tl_nc_notification', 'member_password', [], ['title' => "$marker-passwort", 'type' => 'member_password'], true, false) : 0,
        'form' => l1bFixture('tl_form', 'acli', [], ['title' => "$marker-formular"], true, false),
        'article' => (int) sql("SELECT a.id FROM tl_article a JOIN tl_page p ON p.id = a.pid WHERE p.alias = 'content-elements' ORDER BY a.sorting LIMIT 1")[0][0],
        'theme' => (int) sql('SELECT MIN(id) FROM tl_theme')[0][0],
        'folder' => l1bFiles()['folder'],
        'upload' => l1bFiles()['upload'],
        'png' => l1bFiles()['png'],
        'mp4' => l1bFiles()['mp4'],
        'node' => ($folder = l1bFixture('tl_node', 'folder', [], ['name' => "$marker-ordner"], true)) > 0
            ? l1bFixture('tl_node', 'content', ['--into='.$folder], ['name' => "$marker-inhalt"], true) : 0,
        default => throw new LogicException("Grundlage $name"),
    };

    return $ids[$name];
}

/**
 * Testdateien aus agent:file:mkdir und agent:file:upload: Arbeitsordner files/acli-test/<marker>-l1b mit Unterordner up, einem
 * 1x1-PNG und (L2) einer Mini-MP4 (ftyp-Kopf, nur für die Endung mp4 in uploadTypes: player, RSCE-Hintergrund). UUIDs als Text.
 *
 * @return array{folder: string, upload: string, png: string, mp4: string, pngPath: string}
 */
function l1bFiles(): array
{
    global $marker;
    static $files = null;

    if (null !== $files) {
        return $files;
    }

    $root = "files/acli-test/$marker-l1b";
    $files = ['folder' => '', 'upload' => '', 'png' => '', 'mp4' => '', 'pngPath' => ''];
    registerPath($root);
    [$exit, $json] = console(['agent:file:mkdir', "$root/up", '--operator=it-admin']);

    if (0 !== $exit) {
        row('tl_files', 'acli-l1b', 'fixture', 'it-admin', ...status($exit, $json));

        return $files;
    }

    $files['upload'] = (string) ($json['uuid'] ?? '');
    $files['folder'] = (string) (uuidOf($root) ?? '');
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    [$exit, $json] = console(['agent:file:upload', $root, 'pic.png', '--operator=it-admin'], $png);
    $files['png'] = 0 === $exit ? (string) ($json['uuid'] ?? '') : '';
    0 === $exit || row('tl_files', 'acli-l1b', 'fixture', 'it-admin', ...status($exit, $json));
    $files['pngPath'] = $root.'/pic.png';
    [$exit, $json] = console(['agent:file:upload', $root, 'clip.mp4', '--operator=it-admin'], "\0\0\0\x18ftypmp42\0\0\0\0mp42isom");
    $files['mp4'] = 0 === $exit ? (string) ($json['uuid'] ?? '') : '';
    0 === $exit || row('tl_files', 'acli-l1b', 'fixture', 'it-admin', ...status($exit, $json));

    return $files;
}

/**
 * Läuft mindestens eines der Beispiele "tabelle:typ" in diesem Lauf?
 *
 * @param list<string> $types
 */
function l1bAny(string $table, array $types): bool
{
    return wantedMatrix('version') || [] !== array_filter($types, static fn (string $type): bool => wanted("$table:$type"));
}

/**
 * Alle Fixtures dieser Stufe; die Beispiele laufen danach durch lifecycle().
 */
function l1bFixtures(): void
{
    global $marker, $version, $frontBase, $samples;

    $theme = (int) l1bBase('theme');
    $universe = typeUniverse();
    $sampled = static fn (string $table, string $type): bool => [] !== array_filter($samples, static fn (array $sample): bool => $sample[0] === $table && $sample[1] === $type);

    // Seiten: Wurzel mit eigener Domain und Sprache, darunter alle Seitentypen; Fallback-Wurzel mit Favicon und robots.txt.
    $pages = ['root', 'rootfallback', 'regular (Layout der Wurzel)', 'regular (ohne Layout)', 'forward', 'redirect', 'logout', 'error_401', 'error_403', 'error_404', 'error_503', 'news_feed', 'calendar_feed'];

    if (l1bAny('tl_page', $pages)) {
        $root = (int) l1bBase('root');
        $jump = (int) l1bBase('page');

        // Fallback-Wurzel auf eigener Domain mit Favicon und robots.txt, darunter eine Seite ohne Layout in der Kette.
        $fallback = 0;
        $plain = 0;

        if (l1bAny('tl_page', ['rootfallback', 'regular (ohne Layout)', 'error_401', 'error_403', 'error_404', 'error_503'])) {
            $fallback = l1bFixture('tl_page', 'rootfallback', [], ['title' => "$marker-fallback", 'alias' => "$marker-fallback", 'type' => 'root', 'language' => 'de', 'dns' => 'acli-fb.invalid', 'fallback' => true, 'published' => true, 'robotsTxt' => "User-agent: *\nDisallow: /acli-test/\n", 'favicon' => l1bBase('png')], true);
            $plain = $fallback > 0 ? l1bFixture('tl_page', 'regular (ohne Layout)', ['--into='.$fallback], ['title' => "$marker-ohne-layout", 'alias' => "$marker-ohne-layout", 'type' => 'regular'], true) : 0;
            frontRow('rootfallback', 'frontend-nach-anlegen', 'nach Fallback-Wurzel acli-fb.invalid');
        }

        if ($root > 0) {
            frontRow('root', 'frontend-nach-anlegen', 'nach Root acli-root.invalid');
            l1bFixture('tl_page', 'forward', ['--into='.$root], ['title' => "$marker-weiterleitung", 'alias' => "$marker-weiterleitung", 'type' => 'forward', 'jumpTo' => $jump, 'redirect' => 'temporary']);
            l1bFixture('tl_page', 'redirect', ['--into='.$root], ['title' => "$marker-extern", 'alias' => "$marker-extern", 'type' => 'redirect', 'url' => 'https://example.invalid/acli', 'redirect' => 'permanent']);
            l1bFixture('tl_page', 'logout', ['--into='.$root], ['title' => "$marker-abmelden", 'alias' => "$marker-abmelden", 'type' => 'logout', 'jumpTo' => $jump]);

            // Contao erlaubt je Wurzel eine Fehlerseite je Typ (PageTypeAccessVoter): das Original liegt in der Fallback-Wurzel (ohne
            // Layout), die Kopie in der Wurzel mit Layout (dort kann ein Auto-Artikel entstehen), Geschwister zum Verschieben ist die Sprungseite.
            foreach (['error_401', 'error_403', 'error_404', 'error_503'] as $error) {
                $fallback > 0 && l1bFixture('tl_page', $error, ['--into='.$fallback], ['title' => "$marker-$error", 'type' => $error], false, true, ['position' => ['--into='.$root], 'sibling' => $jump]);
            }

            l1bFixture('tl_page', 'news_feed', ['--into='.$root], ['title' => "$marker-newsfeed", 'alias' => "$marker-newsfeed", 'type' => 'news_feed', 'newsArchives' => [(int) sql('SELECT MIN(id) FROM tl_news_archive')[0][0]], 'maxFeedItems' => 25, 'feedBase' => 'https://example.test/']);
            l1bFixture('tl_page', 'calendar_feed', ['--into='.$root], ['title' => "$marker-terminfeed", 'alias' => "$marker-terminfeed", 'type' => 'calendar_feed', 'eventCalendars' => [(int) (sql('SELECT MIN(id) FROM tl_calendar')[0][0] ?? 0)], 'maxFeedItems' => 25, 'feedRecurrenceLimit' => 10, 'feedBase' => 'https://example.test/']);
        }
    }

    // Inhaltselemente im Demo-Artikel.
    $article = (int) l1bBase('article');
    $contents = [
        'unfiltered_html' => static fn (): array => ['unfilteredHtml' => '<p>acli unfiltered</p>'],
        'login' => static fn (): array => [],
        'template' => static fn (): array => ['data' => [['key' => 'acli', 'value' => '1']]],
        'accordionStart' => static fn (): array => ['mooHeadline' => 'acli', 'mooStyle' => 'acli-style'],
        'accordionStop' => static fn (): array => [],
        'sliderStart' => static fn (): array => ['sliderDelay' => '3000', 'sliderSpeed' => '300', 'sliderStartSlide' => '0', 'sliderContinuous' => true],
        'sliderStop' => static fn (): array => [],
        'change_password' => static fn (): array => [],
        'close_account' => static fn (): array => [],
        'two_factor' => static fn (): array => [],
        'manage_passkeys' => static fn (): array => [],
        'image' => static fn (): array => ['singleSRC' => l1bBase('png')],
        'nodes' => static fn (): array => ['nodes' => [(int) l1bBase('node')]],
    ];

    foreach ($contents as $type => $values) {
        if (array_key_exists($type, $universe['tl_content']) && !$sampled('tl_content', $type) && l1bAny('tl_content', [$type])) {
            l1bFixture('tl_content', $type, ['--into='.$article], ['type' => $type, ...$values()]);
        }
    }

    // Module im Demo-Thema, Verweise nur auf eigene Gruppen, Seiten, Benachrichtigungen.
    $editable = ['firstname', 'lastname', 'email'];
    $modules = [
        'registration' => static fn (): array => ['editable' => $editable, 'reg_groups' => [(int) l1bBase('group')], 'reg_allowLogin' => true, 'reg_activate' => true, 'jumpTo' => (int) l1bBase('page'), 'reg_jumpTo' => (int) l1bBase('page'), 'reg_text' => 'Hallo ##domain##'],
        'closeAccount' => static fn (): array => ['reg_close' => 'close_delete', 'reg_deleteDir' => true, 'jumpTo' => (int) l1bBase('page')],
        'two_factor' => static fn (): array => [],
        'comments' => static fn (): array => ['com_order' => 'descending', 'perPage' => '10', 'com_moderate' => true, 'com_bbcode' => true, 'com_template' => 'com_default'],
        'form' => static fn (): array => ['form' => (int) l1bBase('form')],
        'template' => static fn (): array => ['data' => [['key' => 'acli', 'value' => '1']]],
        'unfiltered_html' => static fn (): array => ['unfilteredHtml' => '<p>acli unfiltered</p>'],
        'root_page_dependent_modules' => static fn (): array => [],
        'registrationNotificationCenter' => static fn (): array => ['editable' => $editable, 'reg_groups' => [(int) l1bBase('group')], 'jumpTo' => (int) l1bBase('page'), 'reg_jumpTo' => (int) l1bBase('page'), 'nc_notification' => (int) l1bBase('notification-registration')],
        'lostPasswordNotificationCenter' => static fn (): array => ['reg_skipName' => true, 'disableCaptcha' => true, 'jumpTo' => (int) l1bBase('page'), 'reg_jumpTo' => (int) l1bBase('page'), 'nc_lost_password_jumpTo' => (int) l1bBase('page'), 'nc_notification' => (int) l1bBase('notification-password')],
        'member_directory_account' => static fn (): array => ['dirMaxWidth' => '400'],
        'member_directory_access' => static fn (): array => ['dirGroups' => [(int) l1bBase('group')], 'jumpTo' => (int) l1bBase('page'), 'dirRegisterPage' => (int) l1bBase('page'), 'dirMaxWidth' => '400'],
        'member_directory_apply' => static fn (): array => ['editable' => $editable, 'dirGroups' => [(int) l1bBase('group')], 'dirPrivacyPage' => (int) l1bBase('page'), 'dirCaptcha' => true, 'dirMaxWidth' => '400'],
        'nodes' => static fn (): array => ['nodes' => [(int) l1bBase('node')], 'nodesWrapper' => true],
    ];

    foreach ($modules as $type => $values) {
        if (array_key_exists($type, $universe['tl_module']) && !$sampled('tl_module', $type) && l1bAny('tl_module', [$type])) {
            l1bFixture('tl_module', $type, ['--into='.$theme], ['name' => "$marker-$type", 'type' => $type, ...$values()]);
        }
    }

    // Formularfelder in einem eigenen, von nichts referenzierten Formular.
    $options = static fn (): array => [['value' => 'g1', 'label' => 'Gruppe', 'default' => false, 'group' => true], ['value' => 'a', 'label' => 'A', 'default' => true, 'group' => false], ['value' => 'b', 'label' => 'B', 'default' => false, 'group' => false]];
    $fields = [
        'html' => static fn (): array => ['html' => '<p>acli</p>'],
        'fieldsetStart' => static fn (): array => ['label' => 'acli Gruppe', 'class' => 'acli'],
        'fieldsetStop' => static fn (): array => [],
        'radio' => static fn (): array => ['name' => 'wahl', 'label' => 'Wahl', 'mandatory' => true, 'options' => $options()],
        'range' => static fn (): array => ['name' => 'bereich', 'label' => 'Bereich', 'minval' => '1', 'maxval' => '10', 'step' => '1', 'value' => '5'],
        'hidden' => static fn (): array => ['name' => 'verborgen', 'value' => 'acli'],
        'upload (storeFile)' => static fn (): array => ['type' => 'upload', 'name' => 'datei', 'label' => 'Datei', 'mandatory' => true, 'extensions' => 'jpg,png', 'maxlength' => '1000000', 'storeFile' => true, 'uploadFolder' => l1bBase('upload'), 'useHomeDir' => false, 'doNotOverwrite' => true],
        'checkbox (Optionsgruppe)' => static fn (): array => ['type' => 'checkbox', 'name' => 'auswahl', 'label' => 'Auswahl', 'options' => $options()],
        'password (Pflicht, Länge)' => static fn (): array => ['type' => 'password', 'name' => 'kennwort', 'label' => 'Kennwort', 'mandatory' => true, 'minlength' => '8', 'maxlength' => '40'],
    ];

    foreach ($fields as $type => $values) {
        if (l1bAny('tl_form_field', [$type]) && !$sampled('tl_form_field', $type)) {
            l1bFixture('tl_form_field', $type, ['--into='.l1bBase('form')], ['type' => strtok($type, ' '), ...$values()]);
        }
    }

    // Nodes (terminal42/contao-node): Wurzelordner und darunter ein Inhalts-Node.
    if (l1bAny('tl_node', ['folder', 'content'])) {
        l1bBase('node');
    }
}


/**
 * Liegt die Seite in den Seitenmounts des Backend-Benutzers (Mount selbst oder darunter, Benutzer und Gruppen)?
 */
function inPageMounts(string $username, int $page): bool
{
    $mounts = array_map('intval', userRights($username, 'pagemounts') ?? []);

    for ($current = $page; $current > 0;) {
        if (in_array($current, $mounts, true)) {
            return true;
        }

        $current = (int) (sql("SELECT pid FROM tl_page WHERE id = $current")[0][0] ?? 0);
    }

    return [] === $mounts && null === userRights($username, 'pagemounts');
}

/**
 * Eine Verweigerung oder Sperre mit unverändertem Zustand als Zeile (Exit, Code und Zustand geprüft, sonst fehler).
 *
 * @param list<string>|null $codes erlaubte Codes
 */
function l1bRefusal(string $table, string $type, string $operation, string $role, int $exit, array $json, int $want, array $codes, bool $same, string $note, string $status, bool $proven = false): void
{
    $ok = $exit === $want && in_array($json['code'] ?? null, $codes, true) && $same;
    row($table, $type, $operation, $role, $ok ? $status : 'fehler', $ok
        ? "Exit $want ".($json['code'] ?? '').': '.mb_substr((string) ($json['error'] ?? ''), 0, 120)." | $note; Zustand unverändert"
        : "erwartet Exit $want ".implode('/', $codes).($same ? '' : ', Zustand verändert').", erhalten Exit $exit ".($json['code'] ?? '?').': '.mb_substr((string) ($json['error'] ?? ''), 0, 120), $ok && $proven);
}

/**
 * Ganze Zeilen (alle Spalten) als Text, für den Vergleich vor und nach Löschen und Undo.
 *
 * @param list<array{string, int}> $rows
 *
 * @return array<string, array<string, string>>
 */
function l1bSnapshot(array $rows): array
{
    $snapshot = [];

    foreach ($rows as [$table, $id]) {
        $snapshot["$table#$id"] = fullRow($table, $id, array_column(sql("SHOW COLUMNS FROM $table"), 0));
    }

    return $snapshot;
}

/**
 * Kaskade: Eltern mit Kindern löschen (Probelauf, echtes Löschen, Zahlen der Kaskade gegen SQL), Undo stellt alle Zeilen
 * mit denselben IDs und Spaltenwerten wieder her.
 *
 * @param list<array{string, int}> $rows       Elternzeile zuerst, alle Kindzeilen danach
 * @param array<string, int>       $expected   erwartete Kaskade (Tabelle → Anzahl der Kinder)
 */
function l1bCascade(string $table, string $type, array $rows, array $expected): void
{
    [$parentTable, $parentId] = $rows[0];
    $before = l1bSnapshot($rows);
    $scope = scope();
    [$exit, $json] = console(['agent:record:delete', $parentTable, (string) $parentId, '--dry-run', '--operator=it-admin']);
    $ok = 0 === $exit && $expected == ($json['cascade'] ?? null) && scope() === $scope && [] === array_diff(array_map('serialize', $rows), array_map('serialize', present($rows)));
    row($table, $type, 'kaskade-probelauf', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Kaskade '.json_encode($expected).' wie in SQL gezählt, nichts gelöscht, CHECKSUM der Matrix-Tabellen gleich' : "Exit $exit, Kaskade ".json_encode($json['cascade'] ?? null).' erwartet '.json_encode($expected));

    [$exit, $json] = console(['agent:record:delete', $parentTable, (string) $parentId, '--operator=it-admin']);
    $gone = [] === present($rows);
    $ok = 0 === $exit && $gone && $expected == ($json['cascade'] ?? null);
    row($table, $type, 'kaskade-loeschen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Eltern und '.array_sum($expected).' Kindzeilen weg (SQL), Kaskade '.json_encode($expected) : "Exit $exit, Zeilen weg: ".($gone ? 'ja' : 'nein').', Kaskade '.json_encode($json['cascade'] ?? null));

    if (0 !== $exit || !isset($json['undo_id'])) {
        return;
    }

    [$exit, $undo] = console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
    $after = [] === present($rows) ? [] : l1bSnapshot($rows);
    $differs = array_keys(array_filter($before, static fn (array $row, string $key): bool => ($after[$key] ?? null) !== $row, ARRAY_FILTER_USE_BOTH));
    $ok = 0 === $exit && [] === $differs && count($after) === count($before);
    row($table, $type, 'kaskade-undo', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? count($before).' Zeilen mit denselben IDs, alle Spalten byte-gleich wie vor dem Löschen' : "Exit $exit, abweichend oder fehlend: ".implode(', ', $differs ?: array_diff(array_keys($before), array_keys($after))));
}

function l1bMatrix(): void
{
    global $marker, $samples;

    $article = (int) l1bBase('article');
    $root = (int) l1bBase('root');
    $sample = static fn (string $table, string $type): int => (int) (array_values(array_filter($samples, static fn (array $s): bool => $s[0] === $table && $s[1] === $type))[0][2] ?? 0);

    // Zweite Fehlerseite desselben Typs in einer Wurzel: Contao verweigert (PageTypeAccessVoter), auch dem Administrator.
    if (wantedMatrix('tl_page-fehlerseite') && ($error = $sample('tl_page', 'error_404')) > 0) {
        $before = scope();
        $max = sql('SELECT MAX(id) FROM tl_page')[0][0];
        [$exit, $json] = console(['agent:record:create', 'tl_page', '--after='.$error, '--operator=it-admin'], ['title' => "$marker-zweite-404", 'type' => 'error_404']);
        $parent = (int) sql("SELECT pid FROM tl_page WHERE id = $error")[0][0];
        $count = (int) sql("SELECT COUNT(*) FROM tl_page WHERE pid = $parent AND type = 'error_404'")[0][0];
        l1bRefusal('tl_page', 'error_404', 'zweite-pro-wurzel', 'it-admin', $exit, $json, 3, ['denied'], scope() === $before && sql('SELECT MAX(id) FROM tl_page')[0][0] === $max && 1 === $count,
            "Wurzel $parent hat schon eine Seite error_404 (SQL), PageTypeAccessVoter erlaubt nur eine je Wurzel; das Backend bietet das Anlegen ebenfalls nicht", 'grenze');
    }

    // Zweiter Fallback derselben Domain: Konflikt (tl_page::checkFallback), nichts angelegt.
    if (wantedMatrix('tl_page-rootkonflikt') && ($fallback = $sample('tl_page', 'rootfallback')) > 0) {
        $before = scope();
        $max = sql('SELECT MAX(id) FROM tl_page')[0][0];
        [$exit, $json] = console(['agent:record:create', 'tl_page', '--operator=it-admin'], ['title' => "$marker-zweiter-fallback", 'type' => 'root', 'language' => 'fr', 'dns' => 'acli-fb.invalid', 'fallback' => true]);
        $other = (int) sql("SELECT COUNT(*) FROM tl_page WHERE type = 'root' AND fallback = 1 AND dns = 'acli-fb.invalid'")[0][0];
        l1bRefusal('tl_page', 'rootfallback', 'fallback-konflikt', 'it-admin', $exit, $json, 2, ['validation'], scope() === $before && sql('SELECT MAX(id) FROM tl_page')[0][0] === $max && 1 === $other && array_key_exists('fallback', (array) ($json['fields'] ?? [])),
            'erwarteter Konflikt: acli-fb.invalid hat schon einen Fallback (SQL), Feld fallback beanstandet', 'ok');
        frontRow('rootfallback', 'frontend-nach-konflikt', 'nach dem Konflikt');
    }

    // Seite → Artikel → Inhalt.
    if (wantedMatrix('tl_page-kaskade') && $root > 0) {
        $page = l1bFixture('tl_page', 'regular (Kaskade)', ['--into='.$root], ['title' => "$marker-kaskade", 'alias' => "$marker-kaskade", 'type' => 'regular'], true, false);
        $first = (int) (sql("SELECT id FROM tl_article WHERE pid = $page ORDER BY id LIMIT 1")[0][0] ?? 0);

        if ($page > 0 && 0 === $first) {
            [, $created] = console(['agent:record:create', 'tl_article', '--into='.$page, '--operator=it-admin'], ['title' => "$marker-artikel-1"]);
            $first = (int) ($created['id'] ?? 0);
        }

        [, $second] = console(['agent:record:create', 'tl_article', '--into='.$page, '--operator=it-admin'], ['title' => "$marker-artikel-2"]);
        $rows = [['tl_page', $page], ['tl_article', $first], ['tl_article', (int) ($second['id'] ?? 0)]];

        foreach ([$first, (int) ($second['id'] ?? 0)] as $articleId) {
            [, $content] = console(['agent:record:create', 'tl_content', '--into='.$articleId, '--operator=it-admin'], ['type' => 'text', 'text' => '<p>acli kaskade</p>']);
            $rows[] = ['tl_content', (int) ($content['id'] ?? 0)];
        }

        in_array(0, array_column($rows, 1), true)
            ? row('tl_page', 'seite→artikel→inhalt', 'kaskade-loeschen', 'it-admin', 'fehler', 'Vorbereitung: Seite, Artikel oder Inhalt nicht angelegt')
            : l1bCascade('tl_page', 'seite→artikel→inhalt', $rows, ['tl_article' => 2, 'tl_content' => 2]);
    }

    // Formular → Felder.
    if (wantedMatrix('tl_form-kaskade')) {
        $form = l1bFixture('tl_form', 'acli (Kaskade)', [], ['title' => "$marker-kaskade-formular"], true, false);
        $rows = [['tl_form', $form]];

        foreach ([['type' => 'text', 'name' => 'feld_a'], ['type' => 'hidden', 'name' => 'feld_b', 'value' => 'x']] as $values) {
            [, $field] = console(['agent:record:create', 'tl_form_field', '--into='.$form, '--operator=it-admin'], $values);
            $rows[] = ['tl_form_field', (int) ($field['id'] ?? 0)];
        }

        $form > 0 && !in_array(0, array_column($rows, 1), true)
            ? l1bCascade('tl_form', 'formular→felder', $rows, ['tl_form_field' => 2])
            : row('tl_form', 'formular→felder', 'kaskade-loeschen', 'it-admin', 'fehler', 'Vorbereitung: Formular oder Felder nicht angelegt');
    }

    // Elternwechsel eines Inhalts: in einen anderen Artikel (erlaubt), in einen fehlenden (gesperrt), als Redakteur in eine Seite
    // außerhalb seiner Seitenmounts (verweigert).
    if (wantedMatrix('tl_content-elternwechsel') && $root > 0) {
        $page = (int) l1bBase('page');
        $target = (int) (sql("SELECT id FROM tl_article WHERE pid = $page ORDER BY id LIMIT 1")[0][0] ?? 0);

        if ($page > 0 && 0 === $target) {
            [, $created] = console(['agent:record:create', 'tl_article', '--into='.$page, '--operator=it-admin'], ['title' => "$marker-ziel"]);
            $target = (int) ($created['id'] ?? 0);
        }

        [, $content] = console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'text', 'text' => '<p>acli elternwechsel</p>']);
        $id = (int) ($content['id'] ?? 0);

        if ($id > 0 && $target > 0) {
            $columns = array_column(sql('SHOW COLUMNS FROM tl_content'), 0);
            $row0 = fullRow('tl_content', $id, $columns);
            $scope = scope();

            [$exit, $json] = console(['agent:record:move', 'tl_content', (string) $id, '--into=999999', '--operator=it-admin']);
            l1bRefusal('tl_content', 'text', 'elternwechsel-fehlender-artikel', 'it-admin', $exit, $json, 3, ['denied'], scope() === $scope && fullRow('tl_content', $id, $columns) === $row0 && '0' === sql('SELECT COUNT(*) FROM tl_article WHERE id = 999999')[0][0], 'Zielartikel 999999 gibt es nicht (SQL); ArticleContentVoter::hasAccessToRecord verneint ein fehlendes Elternteil, auch für den Administrator', 'grenze');

            [$exit, $json] = console(['agent:record:move', 'tl_content', (string) $id, '--into='.$target, '--operator=it-editor']);
            $outside = !inPageMounts('h.lewis', (int) sql("SELECT pid FROM tl_article WHERE id = $target")[0][0]);
            l1bRefusal('tl_content', 'text', 'elternwechsel', 'it-editor', $exit, $json, 3, ['denied'], scope() === $scope && fullRow('tl_content', $id, $columns) === $row0 && $outside,
                "Zielartikel $target liegt auf Seite ".sql("SELECT pid FROM tl_article WHERE id = $target")[0][0].' außerhalb der Seitenmounts von h.lewis (SQL, Seitenbaum)', 'verweigert', true);

            [$exit, $json] = console(['agent:record:move', 'tl_content', (string) $id, '--into='.$target, '--operator=it-admin']);
            $row1 = fullRow('tl_content', $id, $columns);
            $changed = array_keys(array_filter($row1, static fn (string $value, string $column): bool => $value !== $row0[$column], ARRAY_FILTER_USE_BOTH));
            $ok = 0 === $exit && (string) $target === $row1['pid'] && 'tl_article' === $row1['ptable'] && [] === array_diff($changed, ['pid', 'sorting', 'tstamp']);
            row('tl_content', 'text', 'elternwechsel', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "pid $article → $target (SQL), nur ".implode(', ', $changed).' geändert' : "Exit $exit, geändert: ".implode(', ', $changed).' '.($json['error'] ?? ''));
        } else {
            row('tl_content', 'text', 'elternwechsel', 'it-admin', 'fehler', 'Vorbereitung: Inhalt oder Zielartikel nicht angelegt');
        }
    }

    wantedMatrix('tl_node-nodepicker') && l1bNodePicker();
    wantedMatrix('tl_module-verweise') && l1bReferences();
    wantedMatrix('tl_form_field-upload') && l1bUpload();
}

/**
 * nodePicker (terminal42/contao-node): die ID eines echten Nodes landet in tl_content.nodes bzw. tl_module.nodes und kommt über
 * record:get unverändert zurück; eine nicht vorhandene ID wird geprüft (Zustand unverändert oder als Grenze belegt).
 */
function l1bNodePicker(): void
{
    global $marker;

    $node = (int) l1bBase('node');
    $theme = (int) l1bBase('theme');
    $article = (int) l1bBase('article');

    if ($node <= 0) {
        row('tl_node', 'content', 'nodepicker', 'it-admin', 'fehler', 'Vorbereitung: Node nicht angelegt');

        return;
    }

    foreach ([
        ['tl_content', ['--into='.$article], ['type' => 'nodes']],
        ['tl_module', ['--into='.$theme], ['name' => "$marker-nodepicker", 'type' => 'nodes']],
    ] as [$table, $position, $values]) {
        $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);
        [$exit, $json] = console(['agent:record:create', $table, ...$position, '--operator=it-admin'], [...$values, 'nodes' => [$node]]);
        $id = (int) ($json['id'] ?? 0);

        if (0 !== $exit || $id <= 0) {
            row($table, 'nodes', 'nodepicker', 'it-admin', ...status($exit, $json));

            continue;
        }

        $stored = (array) @unserialize((string) sql("SELECT nodes FROM $table WHERE id = $id")[0][0], ['allowed_classes' => false]);
        [, $get] = console(['agent:record:get', $table, (string) $id, '--palette', '--operator=it-admin']);
        $ok = [$node] === array_map('intval', $stored) && [$node] === array_map('intval', (array) ($get['record']['nodes'] ?? []));
        row($table, 'nodes', 'nodepicker', 'it-admin', $ok ? 'ok' : 'fehler', "Node-ID $node → gespeichert ".json_encode($stored).' (SQL), record:get liefert '.json_encode($get['record']['nodes'] ?? null));

        $row0 = fullRow($table, $id, $columns);
        $scope = scope();
        [$exit, $json] = console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['nodes' => [999999]]);
        $same = scope() === $scope && fullRow($table, $id, $columns) === $row0;

        if (0 === $exit) {
            $raw = sql("SELECT nodes FROM $table WHERE id = $id")[0][0];
            console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['nodes' => [$node]]);
            row($table, 'nodes', 'nodepicker-ungueltig', 'it-admin', 'grenze', "Exit 0: die ID 999999 (kein Node, SQL: ".sql('SELECT COUNT(*) FROM tl_node WHERE id = 999999')[0][0]." Zeilen) wird gespeichert ($raw); NodePickerWidget::validator (terminal42/contao-node, src/Widget/NodePickerWidget.php) prüft ohne rootNodes nur Pflicht und Format, nicht die Existenz; das Backend-Formular speichert sie genauso; danach auf $node zurückgesetzt");
        } else {
            l1bRefusal($table, 'nodes', 'nodepicker-ungueltig', 'it-admin', $exit, $json, 2, ['validation', 'invalid_input'], $same, 'nicht vorhandene Node-ID 999999 abgelehnt', 'gesperrt');
        }
    }
}

/**
 * Verweise der Registrierungs-, Konto- und Mitgliederverzeichnis-Module: gültige Ziele (eigene Gruppen, Seiten,
 * Benachrichtigungen) werden gespeichert, nicht vorhandene (999999) abgelehnt oder als Grenze belegt; Mitglieder-, Mail- und
 * Dateibestand bleiben bei allem unverändert.
 */
function l1bReferences(): void
{
    global $samples;

    $fields = [
        'registration' => ['reg_groups' => 'list', 'jumpTo' => 'page', 'reg_jumpTo' => 'page'],
        'closeAccount' => ['jumpTo' => 'page'],
        'registrationNotificationCenter' => ['nc_notification' => 'scalar', 'reg_groups' => 'list', 'jumpTo' => 'page', 'reg_jumpTo' => 'page'],
        'lostPasswordNotificationCenter' => ['nc_notification' => 'scalar', 'nc_lost_password_jumpTo' => 'page', 'jumpTo' => 'page'],
        'member_directory_access' => ['dirGroups' => 'list', 'dirRegisterPage' => 'page', 'jumpTo' => 'page'],
        'member_directory_apply' => ['dirGroups' => 'list', 'dirPrivacyPage' => 'page'],
    ];
    $table = 'tl_module';
    $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);
    $side = static fn (): array => [(int) sql('SELECT COUNT(*) FROM tl_member')[0][0], mails(), md5(serialize(sql('CHECKSUM TABLE tl_files'))), (int) sql('SELECT COUNT(*) FROM tl_member_group')[0][0], (int) sql('SELECT COUNT(*) FROM tl_message_queue')[0][0]];

    foreach ($fields as $type => $refs) {
        $id = (int) (array_values(array_filter($samples, static fn (array $s): bool => 'tl_module' === $s[0] && $s[1] === $type))[0][2] ?? 0);

        if ($id <= 0 || !wantedMatrix('tl_module-verweise')) {
            continue;
        }

        $sideBefore = $side();
        [, $get] = console(['agent:record:get', $table, (string) $id, '--palette', '--operator=it-admin']);
        $record = $get['record'] ?? [];
        $notes = [];
        $accepted = [];
        $bad = [];

        foreach ($refs as $field => $kind) {
            $valid = $record[$field] ?? null;

            // Gültiger Verweis: die Fixture trägt ihn (Rundlauf in lifecycle()); hier ein zweites gültiges Ziel und zurück.
            $other = match ($kind) {
                'list' => [1],
                'page' => 2,
                default => null,
            };
            $row0 = fullRow($table, $id, $columns);

            if (null !== $other && null !== $valid) {
                [$exit, $json] = console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], [$field => $other]);
                [, $now] = console(['agent:record:get', $table, (string) $id, '--palette', '--operator=it-admin']);
                0 === $exit && canon($now['record'][$field] ?? null) === canon($other) ? $notes[] = "$field gültig" : $bad[] = "$field gültig: Exit $exit ".($json['code'] ?? '');
                console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], [$field => $valid]);
            }

            $row0 = fullRow($table, $id, $columns);
            $scope = scope();
            [$exit, $json] = console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], [$field => 'list' === $kind ? [999999] : 999999]);

            if (0 === $exit) {
                $accepted[] = $field;
                console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], [$field => $valid]);
            } elseif (2 === $exit && scope() === $scope && fullRow($table, $id, $columns) === $row0) {
                $notes[] = "$field ungültig abgelehnt ({$json['code']})";
            } else {
                $bad[] = "$field ungültig: Exit $exit ".($json['code'] ?? '?').(scope() === $scope ? '' : ', Zustand verändert');
            }
        }

        $same = $side() === $sideBefore;
        $evidence = implode('; ', $notes).([] === $accepted ? '' : '; Contao speichert nicht vorhandene Seiten-ID ohne Prüfung (PageTree::validator prüft ohne rootNodes nur Format und Pflicht, das Backend-Formular speichert sie genauso): '.implode(', ', $accepted).' (danach zurückgesetzt)').([] === $bad ? '' : '; FEHLER: '.implode(', ', $bad)).'; Mitglieder, Gruppen, Mailpit, Warteschlange und tl_files vorher/nachher gleich'.($same ? '' : ' NICHT');
        row($table, $type, 'verweise', 'it-admin', [] !== $bad || !$same ? 'fehler' : ([] === $accepted ? 'ok' : 'grenze'), $evidence);
    }
}

/**
 * Upload-Feld mit Schaltern: Änderungen an Endungen und storeFile, ungültiger Uploadordner und leere Pflichtendung werden abgelehnt;
 * dabei entstehen weder Dateien noch Zeilen in tl_files.
 */
function l1bUpload(): void
{
    global $samples;

    $id = (int) (array_values(array_filter($samples, static fn (array $s): bool => 'tl_form_field' === $s[0] && 'upload (storeFile)' === $s[1]))[0][2] ?? 0);

    if ($id <= 0) {
        return;
    }

    $table = 'tl_form_field';
    $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);
    $listing = static fn (): string => disk('find files/acli-test -mindepth 1 | sort').'|'.sql('SELECT COUNT(*) FROM tl_files')[0][0].'|'.md5(serialize(sql('CHECKSUM TABLE tl_files')));
    $before = $listing();
    $notes = [];
    $bad = [];

    foreach ([['extensions', 'png'], ['doNotOverwrite', false], ['storeFile', false], ['storeFile', true], ['useHomeDir', false]] as [$field, $value]) {
        [$exit, $json] = console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], [$field => $value]);
        [, $get] = console(['agent:record:get', $table, (string) $id, '--palette', '--operator=it-admin']);
        0 === $exit && canon($get['record'][$field] ?? null) === canon($value) ? $notes[] = "$field=".json_encode($value) : $bad[] = "$field: Exit $exit ".($json['code'] ?? '?').' '.json_encode($get['record'][$field] ?? null);
    }

    $row0 = fullRow($table, $id, $columns);
    $scope = scope();

    foreach ([['uploadFolder', '00000000-0000-4000-8000-000000000000', 'toter Uploadordner'], ['extensions', '', 'Pflichtendung leer']] as [$field, $value, $label]) {
        [$exit, $json] = console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], [$field => $value]);
        2 === $exit && scope() === $scope && fullRow($table, $id, $columns) === $row0 ? $notes[] = "$label abgelehnt ({$json['code']})" : $bad[] = "$label: Exit $exit ".($json['code'] ?? '?');
    }

    $same = $listing() === $before;
    row($table, 'upload (storeFile)', 'schalter', 'it-admin', [] === $bad && $same ? 'ok' : 'fehler', implode('; ', $notes).([] === $bad ? '' : '; FEHLER: '.implode(', ', $bad)).'; Dateien unter files/acli-test, Zeilen in tl_files und Prüfsumme vorher/nachher '.($same ? 'gleich' : 'VERÄNDERT'));
}

/*
 * Fixtures für Typen, die die Instanz registriert und die bisher
 * fehlt waren: accordionSingle, player, Rocksolid Columns, TAO-Elemente und -Module (rsce_tao_*), faqlist, altcha (5.7) und der
 * Kalender-Feed (5.3). Alles über die Bridge angelegt, in einem eigenen Testartikel unter der Demo-Seite content-elements (damit der
 * Redakteur dieselben Rechte hat wie bei den Demo-Elementen), aufgeräumt von cleanup().
 */
const TAO_CONTENT = ['rsce_tao_button', 'rsce_tao_testimonial', 'rsce_tao_separator', 'rsce_tao_icon_text_blocks', 'rsce_tao_icon_boxes', 'rsce_tao_boxes', 'rsce_tao_projects', 'rsce_tao_team_boxes'];
const TAO_MODULE = ['rsce_tao_icon_links', 'rsce_tao_centered_wrapper_start', 'rsce_tao_centered_wrapper_stop', 'rsce_tao_nav_search', 'rsce_tao_logo', 'rsce_tao_fixed_note', 'rsce_tao_footer_copyright', 'rsce_tao_footer_top'];

/** @var array<string, int> "tabelle:typ" → ID des Fixtures (auch ohne Lebenszyklus in diesem Segment) */
$taoIds = [];

/**
 * Optionswerte eines select-Felds aus agent:describe (Liste, Zuordnung oder gruppiert), ohne den leeren Wert.
 *
 * @return list<string>
 */
function taoOptions(array $field): array
{
    $keys = [];

    foreach ((array) ($field['options'] ?? []) as $key => $value) {
        if (is_array($value)) {
            array_push($keys, ...array_map('strval', array_keys($value)));
        } else {
            $keys[] = array_is_list((array) $field['options']) ? (string) $value : (string) $key;
        }
    }

    return array_values(array_filter($keys, static fn (string $key): bool => '' !== $key));
}

/**
 * Gefüllte Nutzlast aus dem Schema von agent:describe (rsce_data.schema): jedes Feld, jede Liste mit mindestens zwei Einträgen
 * (soweit maxItems es zulässt) und allen Unterfeldern, Dateien aus agent:file:upload (UUID, im zweiten Eintrag als Pfad), Seiten
 * mit der Demo-Seite, Bildgrößen gesetzt. $entry wechselt Werte je Listeneintrag (Checkbox, Option, URL-Art, Datei-Art).
 *
 * @param array<string, array<string, mixed>> $schema
 *
 * @return array<string, mixed>
 */
function taoFill(array $schema, array $ctx, int $entry = 0): array
{
    $out = [];

    foreach ($schema as $key => $field) {
        $input = (string) ($field['input'] ?? '');
        $options = taoOptions($field);
        $out[$key] = match (true) {
            'list' === $input => array_map(static fn (int $i): array => taoFill((array) $field['fields'], $ctx, $i), range(0, min(2, (int) ($field['maxItems'] ?? 2)) - 1)),
            'checkbox' === $input => 0 === $entry % 2,
            'select' === $input => [] === $options ? '' : $options[$entry % count($options)],
            'imageSize' === $input => [100 + $entry, 80, 'crop'],
            'inputUnit' === $input => ['value' => (string) (2 + $entry), 'unit' => 'px'],
            'pageTree' === $input => $ctx['page'],
            'rocksolid_icon_picker' === $input => 0 === $entry % 2 ? 'e601' : 'e602',
            'fileTree' === $input && str_starts_with((string) ($field['json'] ?? ''), 'list') => [$ctx['png'], $ctx['mp4']],
            'fileTree' === $input => 0 === $entry % 2 ? $ctx['png'] : $ctx['pngPath'],
            'url' === $input => 0 === $entry % 2 ? "https://example.test/{$key}?a=1&b=2" : '{{link_url::'.$ctx['page'].'}}',
            'textarea' === $input => "Zeile eins {$key}\nZeile zwei Ö ".($entry + 1),
            'text' === $input && in_array($field['rgxp'] ?? '', ['digit', 'natural'], true) => (string) (7 + $entry),
            default => "Ä „{$key}“ & ".($entry + 1),
        };
    }

    return $out;
}

/**
 * Feldarten (input) eines Schemas samt Unterlisten.
 *
 * @return list<string>
 */
function taoKinds(array $schema): array
{
    $kinds = [];

    foreach ($schema as $field) {
        $kinds[] = (string) ($field['input'] ?? '');
        isset($field['fields']) && array_push($kinds, ...taoKinds((array) $field['fields']));
    }

    $kinds = array_values(array_unique($kinds));
    sort($kinds);

    return $kinds;
}

/**
 * Pfad des ersten Textfelds in einem Listeneintrag (sonst oberste Ebene, sonst Auswahl oder Checkbox), den die Teiländerung ändert.
 *
 * @return list<string|int>|null
 */
function taoMutable(array $schema, array $data): array|null
{
    foreach ($schema as $key => $field) {
        if ('list' === ($field['input'] ?? '') && is_array($data[$key] ?? null) && count($data[$key]) > 1) {
            $inner = taoMutable((array) $field['fields'], $data[$key][1]);

            if (null !== $inner) {
                return [$key, 1, ...$inner];
            }
        }
    }

    foreach (['text', 'textarea', 'select'] as $input) {
        foreach ($schema as $key => $field) {
            if ($input === ($field['input'] ?? '') && ('select' !== $input || count(taoOptions($field)) > 1)) {
                return [$key];
            }
        }
    }

    return null;
}

/**
 * Gesendete Nutzlast und record:get gleich? Checkbox als Bool, Dateien als UUID (auch Pfad im Payload), Insert-Tag-Flags der
 * Adressen ignoriert, Rest streng nach canon().
 *
 * @return list<string> Abweichungen
 */
function taoDiff(array $schema, array $sent, array $got, string $path = ''): array
{
    $bad = [];
    $uuidOf = static fn (mixed $value): string => match (true) {
        is_array($value) => (string) ($value['uuid'] ?? ''),
        is_string($value) && str_starts_with($value, 'files/') => (string) (uuidOf($value) ?? ''),
        default => (string) $value,
    };

    foreach ($schema as $key => $field) {
        $here = ltrim("$path.$key", '.');
        $a = $sent[$key] ?? null;
        $b = $got[$key] ?? null;
        $input = (string) ($field['input'] ?? '');

        if ('list' === $input) {
            if (!is_array($b) || count((array) $a) !== count($b)) {
                $bad[] = "$here Länge";

                continue;
            }

            foreach (array_values((array) $a) as $i => $entry) {
                $bad = [...$bad, ...taoDiff((array) $field['fields'], (array) $entry, (array) array_values($b)[$i], "$here[$i]")];
            }

            continue;
        }

        $same = match (true) {
            'checkbox' === $input => (bool) $a === (bool) $b,
            'fileTree' === $input => array_map($uuidOf, (array) (is_array($a) && !isset($a['uuid']) ? $a : [$a])) === array_map($uuidOf, (array) (is_array($b) && !isset($b['uuid']) ? $b : [$b])),
            'url' === $input => preg_replace('/\|(url)?attr(?=}})/', '', (string) $b) === $a,
            default => canon($a) === canon($b),
        };
        $same || $bad[] = $here;
    }

    return $bad;
}

/**
 * Schema von rsce_data aus agent:describe; null, wenn describe scheitert oder kein rsce_data-Feld liefert (ein leeres Schema [] ist ein
 * Element ohne Felder, z. B. Wrapper-Ende).
 *
 * @return array<string, array<string, mixed>>|null
 */
function taoSchema(string $table, string $type): array|null
{
    [$exit, $json] = console(['agent:describe', $table, '--type='.$type, '--operator=it-admin']);

    return 0 === $exit && is_array($json['fields']['rsce_data']['schema'] ?? null) ? $json['fields']['rsce_data']['schema'] : null;
}

/**
 * Datei-Werte vergleichbar machen: {uuid, path} → uuid, auch in Listen.
 */
function normFile(mixed $value): mixed
{
    return is_array($value) ? (isset($value['uuid']) ? (string) $value['uuid'] : array_map('normFile', $value)) : $value;
}

/**
 * Gespeicherter Wert gegen die gesendete Nutzlast: record:get des frisch angelegten Fixtures (vor jeder Kopie) liefert jedes gesendete
 * Feld gleich (Dateien als UUID); zusätzlich $sql: Rohspalte per SQL.
 *
 * @param array<string, mixed> $sent
 */
function l2Stored(string $table, string $type, int $id, array $sent, string $extra = ''): void
{
    if ($id <= 0) {
        return;
    }

    [$exit, $json] = console(['agent:record:get', $table, (string) $id, '--operator=it-admin']);
    $record = (array) ($json['record'] ?? []);
    $bad = array_keys(array_filter($sent, static fn (mixed $value, string $field): bool => 'type' !== $field && canon(normFile($value)) !== canon(normFile($record[$field] ?? null)), ARRAY_FILTER_USE_BOTH));
    row($table, $type, 'fixture-gespeichert', 'it-admin', 0 === $exit && [] === $bad && '' === $extra ? 'ok' : 'fehler', 0 === $exit && [] === $bad && '' === $extra
        ? count($sent).' gesendete Felder von record:get gleich zurück (Nichtstandardwerte, Dateien als UUID), vor jeder Kopie'
        : "Exit $exit, abweichend: ".implode(', ', $bad).('' === $extra ? '' : "; $extra"));
}

/**
 * Rocksolid Columns: Stop-Zeile, die der Callback des Bundles anlegt, über regulären record:update messen und Start-Kopien: erwartete
 * Anzahl der vom Bundle angelegten Stops aus der Regel von Columns::onsubmitCallback() (nächstes Spalten-Element hinter der Einfügestelle),
 * Anzahl, Typ und sorting = Kopie + 1 geprüft; Kopien danach gelöscht, Stops stehen in der Registry.
 */
function l2Stops(string $start, string $stop, int $startId, int $stopId, int $article): void
{
    $columns = array_column(sql('SHOW COLUMNS FROM tl_content'), 0);
    $admin = '--operator=it-admin';

    // Regulärer record:update am erzeugten Stop: nur invisible ändert sich, zurück gleich dem Ausgangszustand (ohne tstamp).
    $before = fullRow('tl_content', $stopId, $columns);
    [$exit, $json] = console(['agent:record:update', 'tl_content', (string) $stopId, $admin], ['invisible' => true]);
    $mid = fullRow('tl_content', $stopId, $columns);
    [$exit2] = console(['agent:record:update', 'tl_content', (string) $stopId, $admin], ['invisible' => false]);
    $after = fullRow('tl_content', $stopId, $columns);
    $changed = array_values(array_diff(array_keys(array_diff_assoc($mid, $before)), ['tstamp']));
    $back = array_diff(array_keys(array_diff_assoc($after, $before)), ['tstamp', 'invisible']);
    row('tl_content', $stop, 'update', 'it-admin', 0 === $exit && 0 === $exit2 && ['invisible'] === $changed && [] === $back ? 'ok' : 'fehler', 0 === $exit && 0 === $exit2 && ['invisible'] === $changed && [] === $back
        ? 'record:update an der vom Bundle angelegten Stop-Zeile: nur invisible geändert (SQL), zurückgesetzt'
        : "Exit $exit/$exit2, geändert: ".implode(', ', $changed).', Rest nach Rückweg: '.implode(', ', $back).' '.($json['error'] ?? ''));

    // Kopien des Starts: einmal direkt hinter dem Start, einmal hinter dem Stop.
    $next = static fn (int $sorting): string => (string) (sql("SELECT type FROM tl_content WHERE pid = $article AND ptable = 'tl_article' AND type IN ('rs_column_start', 'rs_column_stop', 'rs_columns_start', 'rs_columns_stop') AND sorting > $sorting ORDER BY sorting, id LIMIT 1")[0][0] ?? '');
    $expect = static fn (string $following): int => '' === $following || ('rs_columns_start' === $start && 'rs_column_stop' === $following) || ('rs_column_start' === $start && in_array($following, ['rs_column_start', 'rs_columns_stop'], true)) ? 1 : 0;

    [, $get] = console(['agent:record:get', 'tl_content', (string) $startId, '--palette', $admin]);

    foreach (['hinter dem Start' => $startId, 'hinter dem Stop' => $stopId] as $where => $after) {
        $sorting = (int) sql("SELECT sorting FROM tl_content WHERE id = $after")[0][0];
        $want = $expect($next($sorting));
        [$exit, $created] = console(['agent:record:create', 'tl_content', '--after='.$after, $admin], uniquePayload('tl_content', (array) ($get['record'] ?? [])));
        $rows = array_map(static fn (int $id): array => sql("SELECT id, type, sorting FROM tl_content WHERE id = $id")[0], (array) $GLOBALS['callbackRows']);
        $copy = (int) ($created['id'] ?? 0);
        $copySorting = $copy > 0 ? (int) sql("SELECT sorting FROM tl_content WHERE id = $copy")[0][0] : 0;
        $ok = 0 === $exit && $copy > 0 && count($rows) === $want && [] === array_filter($rows, static fn (array $r): bool => $r[1] !== $stop || (int) $r[2] !== $copySorting + 1);
        row('tl_content', $start, 'hinter dem Start' === $where ? 'stop-kopie-start' : 'stop-kopie-stop', 'it-admin', $ok ? 'ok' : 'fehler', $ok
            ? "Kopie $where: das Bundle legte $want Stop(s) an (erwartet nach Columns::onsubmitCallback(), SQL), Typ $stop, sorting = Kopie + 1; Kopie und Stops registriert"
            : "Kopie $where: Exit $exit, vom Bundle angelegt ".json_encode($rows).", erwartet $want");
        $copy > 0 && console(['agent:record:delete', 'tl_content', (string) $copy, $admin]);
    }
}

/**
 * Fixtures dieser Stufe; die Beispiele laufen danach durch lifecycle() (wenn das Segment sie umfasst).
 */
function l2Fixtures(): void
{
    global $marker, $version, $taoIds, $samples;

    $universe = typeUniverse();
    $want = static fn (string $table, string $type): bool => array_key_exists($type, $universe[$table] ?? []) && (wanted("$table:$type") || wantedMatrix('rsce-tao') && str_starts_with($type, 'rsce_tao_'));
    $any = [];

    foreach ([['tl_content', [...TAO_CONTENT, 'accordionSingle', 'player', 'vimeo', 'rs_columns_start', 'rs_columns_stop', 'rs_column_start', 'rs_column_stop']], ['tl_module', [...TAO_MODULE, 'faqlist', 'quicklink', 'quicknav', 'rssReader']], ['tl_form_field', ['altcha', 'mp_form_pageswitch', 'countryselect']]] as [$table, $types]) {
        foreach ($types as $type) {
            $want($table, $type) && $any[] = "$table:$type";
        }
    }

    // Formular-Erweiterungen (E2): conditionalformfields hängt seine Felder an fieldsetStart, kein eigener Typ.
    $conditional = wanted('tl_form_field:fieldsetStart') && array_key_exists('fieldsetStart', $universe['tl_form_field'] ?? []) && [] !== sql("SHOW COLUMNS FROM tl_form_field LIKE 'isConditionalFormField'");
    $conditional && $any[] = 'tl_form_field:fieldsetStart (Bedingung)';

    // Kalender-Feed (nur wo ein Backend-Modul die Tabelle bearbeitet) auch für version:restore.
    $feedModule = [] !== array_filter(inventory()['globals']['BE_MOD'] ?? [], static fn ($group): bool => is_array($group) && [] !== array_filter($group, static fn ($module): bool => is_array($module) && in_array('tl_calendar_feed', (array) ($module['tables'] ?? []), true)));
    $feed = $feedModule && (wanted('tl_calendar_feed:-') || wantedMatrix('version'));

    if ([] === $any && !$feed) {
        return;
    }

    $page = (int) (sql("SELECT id FROM tl_page WHERE alias = 'content-elements'")[0][0] ?? 0);
    $theme = (int) l1bBase('theme');
    $files = l1bFiles();
    $ctx = ['png' => $files['png'], 'pngPath' => $files['pngPath'], 'mp4' => $files['mp4'], 'page' => $page];

    if ($feed) {
        l1bFixture('tl_calendar_feed', '-', [], ['title' => "$marker-feed", 'alias' => "$marker-feed", 'language' => 'de', 'calendars' => [(int) sql('SELECT MIN(id) FROM tl_calendar')[0][0]], 'format' => 'rss', 'source' => 'source_teaser', 'maxItems' => 25, 'description' => 'acli'], true);
    }

    if ([] === $any) {
        return;
    }

    // Eigener Testartikel unter der Demo-Seite; je Rocksolid-Paar ein weiterer, damit der Callback des Bundles (nächstes Element im
    // Artikel) eindeutig ist.
    $makeArticle = static function (string $name) use ($marker, $page): int {
        [, $json] = console(['agent:record:create', 'tl_article', '--into='.$page, '--operator=it-admin'], ['title' => "$marker-l2-$name"]);

        return (int) ($json['id'] ?? 0);
    };
    $article = $makeArticle('inhalt');

    if ($article <= 0 || 0 === $page) {
        row('tl_content', '-', 'fixture', 'it-admin', 'fehler', 'Testartikel unter der Demo-Seite content-elements nicht angelegt');

        return;
    }

    $plain = [
        'accordionSingle' => ['title' => "$marker-akkordeon", 'mooHeadline' => 'acli Bereich', 'mooStyle' => 'acli-style', 'mooClasses' => ['acli-a', 'acli-b'], 'text' => '<p>acli Akkordeon Ä &amp; „Text“</p>', 'addImage' => true, 'singleSRC' => $ctx['png'], 'fullsize' => true, 'size' => [100, 80, 'crop'], 'floating' => 'left', 'overwriteMeta' => true, 'alt' => 'acli alt', 'imageTitle' => 'acli Titel', 'caption' => 'acli Legende', 'cssID' => ['acli-id', 'acli-klasse']],
        'vimeo' => ['title' => "$marker-vimeo", 'vimeo' => '76979871', 'vimeoOptions' => ['vimeo_autoplay', 'vimeo_loop'], 'playerAspect' => '16:9', 'playerCaption' => 'acli Untertitel', 'playerStart' => '5', 'playerColor' => 'ff0000', 'cssID' => ['acli-id', 'acli-klasse']],
        'player' => ['title' => "$marker-player", 'playerSRC' => [$ctx['mp4']], 'posterSRC' => $ctx['png'], 'playerOptions' => ['player_autoplay', 'player_loop'], 'playerSize' => ['640', '360'], 'playerPreload' => 'metadata', 'playerCaption' => 'acli Untertitel', 'playerStart' => '0:05', 'playerStop' => '0:30', 'cssID' => ['acli-id', 'acli-klasse']],
    ];

    foreach ($plain as $type => $values) {
        // Felder, die die Version nicht kennt (5.3: kein Interner Titel in tl_content), weglassen.
        if (!$want('tl_content', $type)) {
            continue;
        }

        $values = array_intersect_key($values, dcaOf('tl_content')['fields']);
        $id = l1bFixture('tl_content', $type, ['--into='.$article], ['type' => $type, ...$values], true);
        $extra = '';

        if ('player' === $type && $id > 0) {
            // Rohspalte: serialisierte Liste der Binär-UUIDs gleich der MP4-UUID.
            $stored = array_map(static fn ($uuid): string => strtolower(bin2hex((string) $uuid)), (array) @unserialize((string) hex2bin((string) (sql("SELECT HEX(playerSRC) FROM tl_content WHERE id = $id")[0][0] ?? '')), ['allowed_classes' => false]));
            [str_replace('-', '', $ctx['mp4'])] === $stored || $extra = 'playerSRC roh '.json_encode($stored);
        }

        l2Stored('tl_content', $type, $id, $values, $extra);

        // Datei vor dem Element löschen: ohne --force Konflikt (Verwendung), mit --force weg; das Element bleibt les- und löschbar.
        if ('player' === $type && $id > 0) {
            $root = dirname($files['pngPath']);
            [$exit, $up] = console(['agent:file:upload', $root, 'gone.mp4', '--operator=it-admin'], "\0\0\0\x18ftypmp42\0\0\0\0mp42isom");
            $gone = 0 === $exit ? (int) (console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'player', 'playerSRC' => [(string) $up['uuid']]])[1]['id'] ?? 0) : 0;

            if ($gone <= 0) {
                row('tl_content', 'player', 'datei-vor-element-loeschen', 'it-admin', 'fehler', 'Vorbereitung: Datei oder Element nicht angelegt');

                continue;
            }

            $path = "$root/gone.mp4";
            [$e1, $j1] = console(['agent:file:delete', $path, '--operator=it-admin']);
            $kept = onDisk($path);
            [$e2, $j2] = console(['agent:file:delete', $path, '--force', '--operator=it-admin']);
            $removed = !onDisk($path) && 0 === fileRows($path);
            [$e3, $j3] = console(['agent:record:get', 'tl_content', (string) $gone, '--operator=it-admin']);
            $rawKept = '' !== (string) (sql("SELECT HEX(playerSRC) FROM tl_content WHERE id = $gone")[0][0] ?? '');
            [$e4, $j4] = console(['agent:record:delete', 'tl_content', (string) $gone, '--operator=it-admin']);
            $deleted = [] === present([['tl_content', $gone]]);
            $ok = 4 === $e1 && $kept && 0 === $e2 && $removed && 0 === $e4 && $deleted;
            row('tl_content', 'player', 'datei-vor-element-loeschen', 'it-admin', $ok ? 'ok' : 'fehler', $ok
                ? "Datei ohne --force: Exit 4 {$j1['code']}, Datei bleibt; mit --force gelöscht (Platte und tl_files, SQL); Element danach record:get Exit $e3 (".($rawKept ? 'tote UUID bleibt in der Spalte' : 'Spalte leer').'), record:delete Exit 0, Zeile weg'
                : "delete ohne force Exit $e1, Datei bleibt ".($kept ? 'ja' : 'nein').", mit force Exit $e2, entfernt ".($removed ? 'ja' : 'nein').", get Exit $e3, delete Exit $e4, Zeile weg ".($deleted ? 'ja' : 'nein'));
        }
    }

    // Rocksolid Columns: nur Starts anlegen; die Stop-Zeile legt onsubmitCallback() des Bundles selbst an (console() registriert sie).
    foreach (['rs_columns_start' => ['rs_columns_large' => '3', 'rs_columns_medium' => '2', 'rs_columns_small' => '1', 'cssID' => ['acli-id', 'acli-klasse']], 'rs_column_start' => ['cssID' => ['acli-id', 'acli-klasse']]] as $start => $values) {
        $stop = substr($start, 0, -5).'stop';

        if (!$want('tl_content', $start) && !$want('tl_content', $stop)) {
            continue;
        }

        $own = $makeArticle($start);
        $GLOBALS['callbackRows'] = [];
        $startId = $own > 0 ? l1bFixture('tl_content', $start, ['--into='.$own], ['type' => $start, ...$values], true, $want('tl_content', $start)) : 0;
        $rows = array_map(static fn (int $id): array => sql("SELECT id, type, pid, ptable, sorting FROM tl_content WHERE id = $id")[0], (array) $GLOBALS['callbackRows']);
        [$startPid, $startSorting] = $startId > 0 ? sql("SELECT pid, sorting FROM tl_content WHERE id = $startId")[0] : [0, 0];
        $ok = $startId > 0 && 1 === count($rows) && [$stop, $own, 'tl_article', (int) $startSorting + 1] === [$rows[0][1], (int) $rows[0][2], $rows[0][3], (int) $rows[0][4]]
            && [$start, $stop] === array_column(sql("SELECT type FROM tl_content WHERE pid = $own AND ptable = 'tl_article' ORDER BY sorting, id"), 0);
        row('tl_content', $start, 'stop-vom-bundle', 'it-admin', $ok ? 'ok' : 'fehler', $ok
            ? "nur der Start angelegt; Columns::onsubmitCallback() des Bundles legte genau 1 Stop an (id {$rows[0][0]}, Typ $stop, gleicher Artikel, sorting ".$rows[0][4].' = Start '.$startSorting.' + 1, Reihenfolge Start, Stop per SQL); beide registriert und aufgeräumt'
            : "Start $startId, vom Bundle angelegte Zeilen: ".json_encode($rows).' (erwartet genau 1 Stop direkt nach dem Start)');

        // Der Stop als Beispiel: Messung über get/update/Kopie der vom Bundle angelegten Zeile.
        if ($ok && $want('tl_content', $stop) && !array_filter($samples, static fn (array $s): bool => 'tl_content' === $s[0] && $s[1] === $stop)) {
            $samples[] = ['tl_content', $stop, (int) $rows[0][0]];
        }

        $ok && l2Stops($start, $stop, $startId, (int) $rows[0][0], $own);
    }

    // TAO-Elemente und -Module mit gefüllter Nutzlast.
    foreach ([['tl_content', TAO_CONTENT], ['tl_module', TAO_MODULE]] as [$table, $types]) {
        foreach ($types as $type) {
            if (!$want($table, $type)) {
                continue;
            }

            $schema = taoSchema($table, $type);

            if (null === $schema) {
                row($table, $type, 'fixture', 'it-admin', 'fehler', 'agent:describe liefert kein rsce_data-Schema; Fixture nicht angelegt');

                continue;
            }

            $data = taoFill($schema, $ctx);
            $id = l1bFixture($table, $type, 'tl_content' === $table ? ['--into='.$article] : ['--into='.$theme], ['type' => $type, ...('tl_module' === $table ? ['name' => "$marker-$type"] : []), 'rsce_data' => [] === $data ? new stdClass() : $data], true, wanted("$table:$type"));
            $id > 0 && $taoIds["$table:$type"] = $id;
            $id > 0 || row($table, $type, 'fixture', 'it-admin', 'fehler', 'Fixture nicht angelegt (siehe Zeile fixture)');
        }
    }

    // faqlist, altcha.
    if ($want('tl_module', 'faqlist')) {
        $values = ['faq_categories' => [(int) sql('SELECT MIN(id) FROM tl_faq_category')[0][0]], 'faq_readerModule' => (int) (sql("SELECT MIN(id) FROM tl_module WHERE type = 'faqreader'")[0][0] ?? 0), 'cssID' => ['acli-id', 'acli-klasse']];
        l2Stored('tl_module', 'faqlist', l1bFixture('tl_module', 'faqlist', ['--into='.$theme], ['name' => "$marker-faqlist", 'type' => 'faqlist', ...$values], true), $values);
    }

    // Kernmodule ohne bisheriges Beispiel: quicklink, quicknav, rssReader. Der Feed zeigt auf eine Adresse, die nie antwortet
    // (.invalid): Speichern und Lesen dürfen kein Netz brauchen, das belegt die Zeile kein-netz an den http_requests der Antwort.
    if ($want('tl_module', 'quicklink')) {
        $values = ['pages' => [$page], 'customLabel' => 'acli Sprungmenü', 'showProtected' => true, 'cssID' => ['acli-id', 'acli-klasse']];
        l2Stored('tl_module', 'quicklink', l1bFixture('tl_module', 'quicklink', ['--into='.$theme], ['name' => "$marker-quicklink", 'type' => 'quicklink', ...$values], true), $values);
    }

    if ($want('tl_module', 'quicknav')) {
        $values = ['customLabel' => 'acli Navigation', 'showLevel' => '2', 'hardLimit' => true, 'showProtected' => true, 'showHidden' => true, 'rootPage' => $page, 'cssID' => ['acli-id', 'acli-klasse']];
        l2Stored('tl_module', 'quicknav', l1bFixture('tl_module', 'quicknav', ['--into='.$theme], ['name' => "$marker-quicknav", 'type' => 'quicknav', ...$values], true), $values);
    }

    if ($want('tl_module', 'rssReader')) {
        $values = ['rss_feed' => "https://acli-feed.invalid/a.xml\nhttps://acli-feed.invalid/b.xml", 'numberOfItems' => '5', 'perPage' => '3', 'skipFirst' => '1', 'rss_cache' => '300', 'rss_template' => 'rss_items_only', 'cssID' => ['acli-id', 'acli-klasse']];
        $id = l1bFixture('tl_module', 'rssReader', ['--into='.$theme], ['name' => "$marker-rssreader", 'type' => 'rssReader', ...$values], true);
        l2Stored('tl_module', 'rssReader', $id, $values);

        if ($id > 0) {
            [$exit, $json] = console(['agent:record:update', 'tl_module', (string) $id, '--operator=it-admin'], ['rss_feed' => "https://acli-feed.invalid/c.xml", 'perPage' => '4']);
            $requests = (array) ($json['http_requests'] ?? []);
            row('tl_module', 'rssReader', 'kein-netz', 'it-admin', 0 === $exit && [] === $requests ? 'ok' : 'fehler', 0 === $exit && [] === $requests
                ? 'record:update der Feed-Adresse (.invalid) ohne Netzabruf (http_requests leer)'
                : "Exit $exit, http_requests ".json_encode($requests));
        }
    }

    // mp_forms (Seitenwechsel), countryselect, conditionalformfields: gesendete Nichtstandardwerte, vor jeder Kopie gegen record:get.
    $form = ['--into='.l1bBase('form')];

    if ($want('tl_form_field', 'mp_form_pageswitch')) {
        $values = ['label' => 'Seitenwechsel', 'mp_forms_backButton' => 'Zurück', 'slabel' => 'Weiter', 'mp_forms_backFragment' => 'rueck', 'mp_forms_nextFragment' => 'vor', 'class' => 'acli', 'accesskey' => 'w'];
        l2Stored('tl_form_field', 'mp_form_pageswitch', l1bFixture('tl_form_field', 'mp_form_pageswitch', $form, ['type' => 'mp_form_pageswitch', ...$values], true), $values);
        $values = ['label' => 'Seitenwechsel Bild', 'slabel' => 'Weiter', 'imageSubmit' => true, 'singleSRC' => $ctx['png'], 'mp_forms_nextFragment' => 'bild'];
        l2Stored('tl_form_field', 'mp_form_pageswitch (Bildschaltfläche)', l1bFixture('tl_form_field', 'mp_form_pageswitch (Bildschaltfläche)', $form, ['type' => 'mp_form_pageswitch', ...$values], true), $values);
    }

    if ($want('tl_form_field', 'countryselect')) {
        $values = ['name' => 'land', 'label' => 'Land', 'mandatory' => true, 'multiple' => true, 'mSize' => '4', 'placeholder' => 'Bitte wählen', 'countryselect_important' => 'AT,DE', 'value' => 'AT', 'class' => 'acli'];
        l2Stored('tl_form_field', 'countryselect', l1bFixture('tl_form_field', 'countryselect', $form, ['type' => 'countryselect', ...$values], true), $values);

        // Mehrfachauswahl mit eval csv (countryselect_exclude): schreiben als Liste, lesen liefert die gespeicherte CSV-Zeichenkette;
        // der Rundlauf (get → create mit dem Gelesenen) verlangt dieselbe Form. Messung, kein Fix (Befund E2).
        $values = ['name' => 'ohne', 'countryselect_exclude' => ['FR', 'IT']];
        $id = l1bFixture('tl_form_field', 'countryselect (Ausschluss, csv)', $form, ['type' => 'countryselect', ...$values], true, false);

        if ($id > 0) {
            [$exit, $json] = console(['agent:record:get', 'tl_form_field', (string) $id, '--operator=it-admin']);
            $read = $json['record']['countryselect_exclude'] ?? null;
            [$exit2, $json2] = console(['agent:record:create', 'tl_form_field', ...$form, '--operator=it-admin'], ['type' => 'countryselect', 'name' => 'ohne2', 'countryselect_exclude' => $read]);
            $ok = 0 === $exit && 0 === $exit2 && canon($read) === canon($values['countryselect_exclude']);
            row('tl_form_field', 'countryselect (Ausschluss, csv)', 'rundlauf-csv', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Liste geschrieben, gleich gelesen, mit dem Gelesenen angelegt' : 'record:get liefert '.json_encode($read, JSON_UNESCAPED_UNICODE).' statt '.json_encode($values['countryselect_exclude']).'; record:create mit dem Gelesenen: Exit '.$exit2.' '.($json2['code'] ?? '').' '.json_encode($json2['fields'] ?? [], JSON_UNESCAPED_UNICODE));
        }
    }

    if ($conditional) {
        $values = ['label' => 'Nur für Österreich', 'class' => 'acli', 'isConditionalFormField' => true, 'conditionalFormFieldCondition' => "land=='AT'"];
        l2Stored('tl_form_field', 'fieldsetStart (Bedingung)', l1bFixture('tl_form_field', 'fieldsetStart (Bedingung)', $form, ['type' => 'fieldsetStart', ...$values], true), $values);
    }

    if ($want('tl_form_field', 'altcha')) {
        $values = ['name' => 'schutz', 'label' => 'Altcha', 'altchaAuto' => 'onfocus', 'altchaHideLogo' => true, 'altchaHideFooter' => true, 'altchaFloating' => true, 'class' => 'acli'];
        l2Stored('tl_form_field', 'altcha', l1bFixture('tl_form_field', 'altcha', ['--into='.l1bBase('form')], ['type' => 'altcha', ...$values], true), $values);
    }
}

/**
 * RSCE-Elemente und -Module der Referenzinstallation (rsce_tao_*): Nachweise unabhängig vom Befehl. (1) record:get liefert die gefüllte
 * Nutzlast zurück; (2) get --palette → create: rsce_data von Original und Kopie byte-gleich (HEX) und record:get der Kopie gleich
 * der gesendeten Nutzlast; (3) ein Unterwert (in einer Liste: Eintrag 2, erstes Textfeld) geändert: nur dieser Wert ändert sich
 * (JSON der Spalte vor/nach), neue Version, dropped leer. Backend-Orakel bleibt tests/Integration/RsceTest.php (testTaoRoundTrip).
 */
function taoMatrix(): void
{
    global $taoIds, $samples;

    $admin = '--operator=it-admin';

    foreach ($taoIds as $key => $id) {
        [$table, $type] = explode(':', $key);
        $out = static fn (string $operation, bool $ok, string $good, string $bad) => row($table, $type, $operation, 'it-admin', $ok ? 'ok' : 'fehler', $ok ? $good : $bad);
        $schema = taoSchema($table, $type);

        if (null === $schema) {
            row($table, $type, 'rsce-payload', 'it-admin', 'fehler', 'agent:describe liefert kein rsce_data-Schema');

            continue;
        }

        $hex = static fn (int $row): string => (string) (sql("SELECT HEX(rsce_data) FROM $table WHERE id = $row")[0][0] ?? '');
        $json = static fn (int $row): array => (array) json_decode((string) hex2bin($hex($row)), true);

        // (1) gelesen = gesendet: Original wurde aus taoFill() angelegt, der Rohwert der Spalte ist die Referenz.
        [$exit, $get] = console(['agent:record:get', $table, (string) $id, $admin]);
        $got = (array) ($get['record']['rsce_data'] ?? []);
        $sent = taoFill($schema, ['png' => l1bFiles()['png'], 'pngPath' => l1bFiles()['pngPath'], 'mp4' => l1bFiles()['mp4'], 'page' => (int) sql("SELECT id FROM tl_page WHERE alias = 'content-elements'")[0][0]]);
        $bad = taoDiff($schema, $sent, $got);
        $lists = array_map(static fn (string $name): string => $name.' '.count((array) $sent[$name]).(isset($schema[$name]['fields']) && [] !== array_filter((array) $schema[$name]['fields'], static fn (array $f): bool => 'list' === ($f['input'] ?? '')) ? ' ('.implode(', ', array_map(static fn (string $inner): string => "$inner ".implode('+', array_map(static fn ($entry): int => count((array) ($entry[$inner] ?? [])), (array) $sent[$name])), array_keys(array_filter((array) $schema[$name]['fields'], static fn (array $f): bool => 'list' === ($f['input'] ?? '')))) ).')' : ''), array_keys(array_filter($schema, static fn (array $f): bool => 'list' === ($f['input'] ?? ''))));
        $out('rsce-payload', 0 === $exit && [] === $bad, ([] === $schema ? 'Element ohne Felder (Wrapper-Ende), rsce_data leer gesendet und gelesen' : count($schema).' Felder gefüllt gesendet und von record:get gleich zurück'.([] === $lists ? '' : '; Listen: '.implode(', ', $lists)).'; Feldarten '.implode(', ', taoKinds($schema)).' (Dateien als UUID bzw. Pfad, Checkbox bool, Insert-Tag-Flag der Adresse normalisiert)'), 'Exit '.$exit.', abweichend: '.implode(', ', $bad));

        // (2) get --palette → create: Bytes gleich, Kopie gleich Payload.
        [$exit, $palette] = console(['agent:record:get', $table, (string) $id, '--palette', $admin]);
        [$exit, $created] = 0 === $exit ? console(['agent:record:create', $table, ...('tl_content' === $table ? ['--after='.$id] : ['--into='.sql("SELECT pid FROM tl_module WHERE id = $id")[0][0]]), $admin], uniquePayload($table, $palette['record'] ?? [])) : [$exit, $palette];

        if (0 !== $exit) {
            $out('rsce-bytes', false, '', 'Exit '.$exit.' '.json_encode($created, JSON_UNESCAPED_UNICODE));

            continue;
        }

        $copy = (int) $created['id'];
        [, $getCopy] = console(['agent:record:get', $table, (string) $copy, $admin]);
        $bad = taoDiff($schema, $sent, (array) ($getCopy['record']['rsce_data'] ?? []));
        $out('rsce-bytes', '' !== $hex($id) && $hex($id) === $hex($copy) && [] === $bad, 'rsce_data von Original und Kopie byte-gleich (HEX, '.strlen($hex($id)) / 2 .' Bytes, SQL); record:get der Kopie gleich der gesendeten Nutzlast', 'HEX gleich: '.($hex($id) === $hex($copy) ? 'ja' : 'nein').', record:get der Kopie abweichend: '.implode(', ', $bad));

        // (3) Teiländerung: ein Unterwert, übrige Werte unverändert.
        $path = taoMutable($schema, $json($copy));

        if (null === $path) {
            [] === $schema ? row($table, $type, 'rsce-teilupdate', 'it-admin', '-', 'Schema ohne Felder') : $out('rsce-teilupdate', false, '', 'kein änderbares Feld im Schema');
        } else {
            $before = $json($copy);
            $versions = static fn (): int => (int) sql("SELECT COUNT(*) FROM tl_version WHERE fromTable = '$table' AND pid = $copy")[0][0];
            $count = $versions();
            $expected = $before;
            $target = &$expected;

            foreach ($path as $step) {
                $target = &$target[$step];
            }

            $fieldSchema = $schema;

            foreach (array_filter($path, 'is_string') as $step) {
                $fieldSchema = $fieldSchema[$step]['fields'] ?? [$step => $fieldSchema[$step] ?? []];
            }

            $leaf = (array) ($fieldSchema[end($path)] ?? []);
            $target = match ($leaf['input'] ?? '') {
                'select' => (static fn (array $o): string => $o[(int) array_search((string) $target, $o, true) + 1] ?? $o[0])(taoOptions($leaf)),
                default => 'Geändert Ü & ö',
            };
            unset($target);
            $change = [$path[0] => $expected[$path[0]]];
            [$exit, $update] = console(['agent:record:update', $table, (string) $copy, $admin], ['rsce_data' => $change]);
            $after = $json($copy);
            $out('rsce-teilupdate', 0 === $exit && $after === $expected && $after !== $before && [] === ($update['dropped'] ?? null) && $versions() === $count + 1, 'Wert '.implode('.', $path).' geändert: JSON der Spalte gleich vorher bis auf diesen Wert (SQL), neue Version, dropped leer'.(is_array($before[$path[0]] ?? null) ? ', Liste ganz gesendet' : ''), 'Exit '.$exit.' '.($update['error'] ?? '').', Spalte wie erwartet: '.($after === $expected ? 'ja' : 'nein').', dropped '.json_encode($update['dropped'] ?? null));
        }

        [$exit] = console(['agent:record:delete', $table, (string) $copy, $admin]);
        0 === $exit || row($table, $type, 'aufraeumen', 'it-admin', 'fehler', "Kopie $copy bleibt stehen");
    }
}

$timezone = new DateTimeZone(trim(run(['ddev', 'exec', 'php', '-r', 'echo date_default_timezone_get();'])[1]));
$adminCreate = [];
$samples = [];
$frontBase = null;
$denyContext = null;

// Abbruchsicher: Reste früherer Läufe weg, am Ende (auch nach Ausnahme, exit, SIGINT/SIGTERM) räumt cleanup() alles Angelegte ab.
$filesStart = filesRows();
$sideStart = [mails(), array_values(array_diff_key(frontGet('/?acli=XID'), [2 => 1]))];
sweep();
register_shutdown_function(static function (): void {
    global $segmentLabel, $start, $version;

    $result = cleanup();
    row('-', $segmentLabel, 'aufraeumen-ende', 'it-admin', $result['status'], $result['evidence']);

    // Segmentende (nach allen Matrizen und dem Aufräumen): Startseite gleich und erreichbar; Mailpit-Zähler gleich (auch nach den Matrizen,
    // die Mails prüfen: Booking, Notification Center, Mitgliederverzeichnis; sie räumen ihre Nachrichten selbst).
    global $sideStart;
    $end = [mails(), array_values(array_diff_key(frontGet('/?acli=XID'), [2 => 1]))];
    $mailing = array_values(array_filter(['tl_event_registration', 'tl_nc_notification', 'tl_nc_gateway', 'member-directory'], static fn (string $name): bool => wantedMatrix($name)));
    $frontOk = $end[1] === $sideStart[1] && 200 === $end[1][0];
    $mailOk = $end[0] >= 0 && $end[0] === $sideStart[0];
    row('-', $segmentLabel, 'seiteneffekte-ende', 'it-admin', $frontOk && $mailOk ? 'ok' : 'fehler', 'Segmentende: Startseite '.($frontOk ? '(Status 200, Prüfsumme des Körpers) wie vor dem Lauf' : 'ABWEICHEND oder nicht erreichbar '.json_encode($sideStart[1]).' → '.json_encode($end[1])).'; Mailpit '.$sideStart[0].' → '.$end[0].([] === $mailing ? '' : ' (Matrizen mit gewollten Mails: '.implode(', ', $mailing).')'));
    fwrite(STDERR, sprintf("%s Segment %s: %.1f min\n", $version, $segmentLabel, (microtime(true) - $start) / 60));
});

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);

    foreach ([SIGINT, SIGTERM] as $signal) {
        pcntl_signal($signal, static function (): never {
            exit(130);
        });
    }
}

// Je Typ das erste vollständige Beispiel: Demo-Elemente ohne Bild (singleSRC NULL) würde auch das Backend nicht speichern.
foreach (sql("SELECT c.type, (SELECT c2.id FROM tl_content c2 WHERE c2.type = c.type AND c2.ptable = 'tl_article' ORDER BY c2.singleSRC IS NULL, c2.id LIMIT 1) FROM tl_content c WHERE c.ptable = 'tl_article' GROUP BY c.type ORDER BY c.type") as [$type, $id]) {
    $samples[] = ['tl_content', $type, (int) $id];
}

foreach (sql("SELECT type, MIN(id) FROM tl_content WHERE ptable IN ('tl_content', 'tl_news') GROUP BY ptable, type ORDER BY ptable, type") as [$type, $id]) {
    $samples[] = ['tl_content', $type.' ('.sql("SELECT ptable FROM tl_content WHERE id = $id")[0][0].')', (int) $id];
}

foreach (['tl_module', 'tl_form_field'] as $table) {
    foreach (sql("SELECT type, MIN(id) FROM $table GROUP BY type ORDER BY type") as [$type, $id]) {
        $samples[] = [$table, $type, (int) $id];
    }
}

foreach (['tl_article', 'tl_page', 'tl_news', 'tl_news_archive', 'tl_calendar_events', 'tl_calendar', 'tl_faq', 'tl_faq_category', 'tl_form', 'tl_layout', 'tl_theme', 'tl_member', 'tl_member_group', 'tl_image_size'] as $table) {
    $where = 'tl_page' === $table ? "WHERE type = 'regular' AND pid > 0" : '';
    $samples[] = [$table, '-', (int) sql("SELECT MIN(id) FROM $table $where")[0][0]];
}

// Booking (inspiredminds/contao-event-registration, terminal42/notification_center): Testdaten aus tests/live/booking-testdaten.sh.
$bookingEvent = (int) (sql("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'")[0][0] ?? 0);

if ($bookingEvent > 0) {
    $samples[] = ['tl_calendar_events', 'reg_* (Termin B)', $bookingEvent];
    $samples[] = ['tl_calendar', 'reg_* (Booking Test)', (int) sql("SELECT pid FROM tl_calendar_events WHERE id = $bookingEvent")[0][0]];
    $samples[] = ['tl_event_registration', '-', (int) sql("SELECT MIN(id) FROM tl_event_registration WHERE pid = $bookingEvent")[0][0]];

    // tl_nc_gateway ist seit N1 schreibgeschützt: eigene Zeilen in gatewayMatrix(), kein Lebenszyklus.
    foreach (['tl_nc_notification', 'tl_nc_message', 'tl_nc_language'] as $table) {
        $samples[] = [$table, '-', (int) sql("SELECT MIN(id) FROM $table")[0][0]];
    }
}

// Member Directory (mandrael/contao-member-directory): Testdaten aus tests/live/md-testdaten.sh, Standort von „Erika Beispiel“.
$mdLocation = [] === sql("SHOW TABLES LIKE 'tl_member_location'") ? 0 : (int) (sql("SELECT l.id FROM tl_member_location l JOIN tl_member m ON m.id = l.pid WHERE m.email = 'erika.beispiel@example.test'")[0][0] ?? 0);

if ($mdLocation > 0) {
    $samples[] = ['tl_member_location', '-', $mdLocation];
}

// Eigene Bundles (E1, contao-event-tags, contao-autolink, contao-maplibre): Testdaten aus tests/live/eigene-testdaten.sh.
// tl_content maplibre_map kommt über die Typen oben dazu (Karte A der Testdaten). tl_autolink ist ein Baum ohne rootPaste:
// Kopien entstehen nur unter einem Elternbegriff, deshalb je Typ ein Beispiel mit pid > 0; die Wurzel prüft eigeneMatrix().
$hasTable = static fn (string $table): bool => [] !== sql("SHOW TABLES LIKE '$table'");
$firstId = static fn (string $query): int => (int) (sql($query)[0][0] ?? 0);

foreach ([
    ['tl_maplibre_location', '-', "SELECT MIN(id) FROM tl_maplibre_location WHERE title LIKE 'Acli Standort%'"],
    ['tl_event_tags', '-', "SELECT MIN(id) FROM tl_event_tags WHERE title LIKE 'Acli Tag%'"],
    ['tl_calendar_events', 'event_tags', "SELECT id FROM tl_calendar_events WHERE alias = 'acli-termin-mit-tag'"],
    ['tl_module', 'eventlist (filter_event_tags)', "SELECT id FROM tl_module WHERE name = 'Acli Termine mit Tag'"],
] as [$table, $type, $query]) {
    // Ohne Bundle bzw. Testdaten liefert die Abfrage nichts (fehlende Tabelle oder Zeile): kein Beispiel.
    if (($id = $firstId($query)) > 0) {
        $samples[] = [$table, $type, $id];
    }
}

if ($hasTable('tl_autolink')) {
    foreach (sql('SELECT type, MIN(id) FROM tl_autolink WHERE pid > 0 GROUP BY type ORDER BY type') as [$type, $id]) {
        $samples[] = ['tl_autolink', $type, (int) $id];
    }
}

$sampleCalendar = 0;

// T0: Bildgrößen-Elemente (tl_image_size_item) und in 5.7 Twig-Layouts (tl_layout, type modern) hat die Demo nicht. Je eine
// Zeile über die Bridge angelegt, als Muster verwendet und am Ende wieder gelöscht (Registry, cleanup()). Vor dem ersten
// Fixture wird der Zustand festgehalten: nach dem Aufräumen müssen die Tabellen der Matrix (ohne tl_version/tl_undo, die jedes
// Speichern und Löschen vermehrt) wieder gleich sein.
$scopeStart = scopeParts(false);
$imageSize = (int) sql('SELECT MIN(id) FROM tl_image_size')[0][0];

try {
    foreach ([
        ['tl_image_size_item', '-', ['--into='.$imageSize], ['media' => '(min-width: 800px)', 'width' => 800, 'resizeMode' => 'proportional', 'densities' => '1x, 2x']],
        ...('5.7' === $version ? [['tl_layout', 'modern', ['--into=1'], ['name' => 'acli-modern', 'type' => 'modern', 'template' => 'page/layout']]] : []),
    ] as [$table, $type, $position, $values]) {
        // Auch für version:restore (eigene Matrix) nötig, selbst wenn das Beispiel nicht durch den Lebenszyklus läuft.
        if (!wanted($table.':'.$type) && !wantedMatrix('version')) {
            continue;
        }

        [$exit, $json] = console(['agent:record:create', $table, ...$position, '--operator=it-admin'], $values);

        if (0 !== $exit) {
            throw new RuntimeException("Fixture $table $type: ".json_encode($json));
        }

        $samples[] = [$table, $type, (int) $json['id']];
    }

    l1bFixtures();
    l2Fixtures();

    foreach ($samples as $sample) {
        [$table, $type, $id] = $sample;

        if (!wanted($table.':'.$type)) {
            continue;
        }

        fwrite(STDERR, "$version $table $type #$id\n");
        $sampleCalendar = match (true) {
            !str_starts_with($type, 'reg_') => 0,
            'tl_calendar' === $table => $id,
            default => (int) sql("SELECT pid FROM tl_calendar_events WHERE id = $id")[0][0],
        };
        lifecycle($table, $type, $id, 'it-admin', $sample[3] ?? []);

        // Redakteur: Inhalte und News sind sein Arbeitsbereich; Booking-Beispiele liegen in einem Kalender ohne seine Rechte.
        if (([] === ($sample[3] ?? []) && in_array($table, ['tl_content', 'tl_news', 'tl_calendar_events', 'tl_faq', 'tl_event_registration', 'tl_article', 'tl_module', 'tl_form', 'tl_form_field'], true)) || str_starts_with($type, 'reg_') || ('tl_page' === $table && '-' === $type)) {
            lifecycle($table, $type, $id, 'it-editor');
        }
    }

    if (wantedMatrix('version')) {
        versionMatrix();
    }

    l1bMatrix();
    wantedMatrix('rsce-tao') && taoMatrix();
} finally {
    // Fixtures und alle Kopien weg (auch nach Abbruch): Löschergebnis, Kinderreste und der Zustand der Tabellen werden geprüft.
    $cleaned = cleanup();
    row('-', $segmentLabel, 'aufraeumen', 'it-admin', $cleaned['status'], $cleaned['evidence']);
    if (null !== $frontBase && wanted('tl_page:root') && 0 === (int) sql("SELECT COUNT(*) FROM tl_page WHERE dns IN ('acli-root.invalid', 'acli-fb.invalid')")[0][0]) {
        frontRow('root', 'frontend-nach-aufraeumen', 'nach dem Aufräumen');
    }
    // L2: Mailpit-Zähler und Startseite (Contao-Cache umgangen: je Abruf eigene Abfragezeichenfolge) vor dem Lauf und nach dem Aufräumen gleich.
    global $sideStart;
    $sideEnd = [mails(), array_values(array_diff_key(frontGet('/?acli=XID'), [2 => 1]))];
    $sideOk = $sideEnd === $sideStart && $sideStart[0] >= 0 && 200 === $sideStart[1][0];
    row('-', $segmentLabel, 'seiteneffekte', 'it-admin', $sideOk ? 'ok' : 'fehler', $sideOk
        ? "nach den Fixtures und dem Aufräumen: Mailpit {$sideStart[0]} Nachrichten vorher/nachher gleich; Startseite (Status 200, Prüfsumme des Körpers) vorher/nachher gleich"
        : 'Mailpit '.$sideStart[0].' → '.$sideEnd[0].', Startseite '.json_encode($sideStart[1]).' → '.json_encode($sideEnd[1]).' (erwartet gleiche Werte und Status 200)');
    $partsEnd = scopeParts(false);
    $differs = array_keys(array_filter($partsEnd, static fn (string $sum, string $table): bool => ($scopeStart[$table] ?? null) !== $sum, ARRAY_FILTER_USE_BOTH));
    // Eine leere Abfrage prüft nichts: Tabellen müssen auf beiden Seiten stehen.
    $differs = array_values(array_unique([...$differs, ...array_diff(array_keys($scopeStart), array_keys($partsEnd))]));
    $empty = [] === $partsEnd || [] === $scopeStart;
    row('-', $segmentLabel, 'zustand', 'it-admin', [] === $differs && !$empty ? 'ok' : 'fehler', $empty ? 'CHECKSUM-Abfrage lieferte keine Tabellen (nichts verglichen)' : ([] === $differs ? 'CHECKSUM TABLE der '.count($partsEnd).' Matrix-Tabellen (ohne tl_version, tl_undo; tl_files Zeile für Zeile ohne tstamp, hash nur von files/acli-test ausgenommen) wie vor den Fixtures' : 'nach dem Aufräumen anders als vor den Fixtures: '.implode(', ', $differs).(in_array('tl_files', $differs, true) ? ' (Zeilen-IDs: '.implode(', ', array_slice(array_unique([...array_keys(array_diff_assoc($filesNow = filesRows(), $filesStart)), ...array_keys(array_diff_assoc($filesStart, $filesNow))]), 0, 8)).')' : '')));
}

// Bewusst gesperrt oder nicht über DC_Table: kein Schreibweg.
foreach (wantedMatrix('gesperrt') ? ['tl_user' => 'gesperrt', 'tl_user_group' => 'gesperrt', 'tl_files' => 'grenze', 'tl_settings' => 'grenze'] : [] as $table => $expected) {
    [$exit, $json] = console(['agent:record:get', $table, '1']);
    $match = ('gesperrt' === $expected && 3 === $exit) || ('grenze' === $expected && 2 === $exit);
    row($table, '-', 'get', 'it-admin', $match ? $expected : 'fehler', ($json['code'] ?? '').': '.($json['error'] ?? ''));
}

/*
 * Dateien (M8): agent:file:list/get/usages/mkdir/upload/meta/move/delete als Admin, Redakteur (Mount files/acli-test,
 * fop f1–f3, ohne f4) und Benutzer ohne Rechte. Arbeitsordner files/acli-test/<marker>; Nachweise unabhängig vom Befehl:
 * Platte (ddev exec), tl_files, tl_version, tl_log, tl_content und HTTP. Verweigerungen und Sperren brauchen den Beleg aus
 * der Datenbank (Rechte des Benutzers) bzw. unveränderten Zustand. Aufgeräumt wird über die Bridge (delete --recursive).
 */
const FILE_BASE = 'files/acli-test';
const FILE_USERS = ['it-admin' => 'agent', 'it-editor' => 'h.lewis', 'it-norights' => 'agent-norights'];

function disk(string $command): string
{
    return trim(run(['ddev', 'exec', $command])[1]);
}

function onDisk(string $path): bool
{
    return 'y' === disk("test -e $path && echo y || echo n");
}

function sha(string $path): string
{
    return (string) strtok(disk("sha256sum $path"), ' ');
}

/**
 * @return array{int, string} HTTP-Status und Inhalt einer öffentlichen Datei
 */
function httpGet(string $path): array
{
    global $dir;

    [, $out] = run(['curl', '-sk', '-w', "\n%{http_code}", 'https://'.basename($dir).'.ddev.site/'.$path]);
    $cut = (int) strrpos($out, "\n");

    return [(int) substr($out, $cut + 1), substr($out, 0, $cut)];
}

function uuidOf(string $path): string|null
{
    $hex = sql("SELECT LOWER(HEX(uuid)) FROM tl_files WHERE path = '$path'")[0][0] ?? null;

    return null === $hex ? null : (string) preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $hex);
}

function hexOf(string $path): string
{
    return (string) (sql("SELECT HEX(uuid) FROM tl_files WHERE path = '$path'")[0][0] ?? '');
}

function fileHash(string $path): string
{
    return (string) (sql("SELECT hash FROM tl_files WHERE path = '$path'")[0][0] ?? '');
}

function filesScope(): string
{
    return md5(serialize(sql('CHECKSUM TABLE tl_files, tl_version')));
}

function fileRows(string $path): int
{
    return (int) sql("SELECT COUNT(*) FROM tl_files WHERE path = '$path' OR path LIKE '$path/%'")[0][0];
}

function logged(string $role, string $path): bool
{
    return (int) sql("SELECT COUNT(*) FROM tl_log WHERE browser = 'contao-agent-bridge/$role' AND text LIKE '%$path%'")[0][0] > 0;
}

/**
 * Rechte eines Backend-Benutzers aus der Datenbank wie Contao sie bildet: Admin alles, inherit custom nur eigene Werte,
 * group nur die der Gruppen, extend beide.
 *
 * @return list<string>|null null = Administrator
 */
function userRights(string $username, string $column): array|null
{
    // Contao 5 kennt manche Rechte (alexf) nur an Gruppen: ohne Spalte in tl_user bleibt der eigene Wert leer.
    $ownColumn = [] === sql("SHOW COLUMNS FROM tl_user LIKE '$column'") ? "''" : "IFNULL(HEX(`$column`), '')";
    [$admin, $inherit, $groups, $own] = sql("SELECT admin, inherit, IFNULL(HEX(`groups`), ''), $ownColumn FROM tl_user WHERE username = '$username'")[0];

    if ('1' === $admin) {
        return null;
    }

    $unserialize = static fn (string $hex): array => preg_match('/^([0-9A-F]{2})+$/', $hex) ? array_map('strval', @unserialize((string) hex2bin($hex), ['allowed_classes' => false]) ?: []) : [];
    $ids = implode(',', array_map('intval', $unserialize($groups) ?: [0]));
    $fromGroups = [];

    foreach (sql("SELECT IFNULL(HEX(`$column`), '') FROM tl_user_group WHERE id IN ($ids)") as [$hex]) {
        $fromGroups = [...$fromGroups, ...$unserialize($hex)];
    }

    return match ($inherit) {
        'custom' => $unserialize($own),
        'group' => $fromGroups,
        default => [...$unserialize($own), ...$fromGroups],
    };
}

/**
 * Liegt der Pfad in einem Filemount des Benutzers (Mount-Pfade aus tl_files, Admin hat keine Beschränkung)?
 */
function inMount(string $username, string $path): bool
{
    $uuids = userRights($username, 'filemounts');

    foreach ($uuids ?? [] as $uuid) {
        $mount = (string) (sql("SELECT path FROM tl_files WHERE HEX(uuid) = '".strtoupper(bin2hex($uuid))."'")[0][0] ?? '');

        if ('' !== $mount && ($path === $mount || str_starts_with($path, $mount.'/'))) {
            return true;
        }
    }

    return null === $uuids;
}

/**
 * @param array<string, bool> $checks
 *
 * @return array{string, string}
 */
function checked(array $checks): array
{
    $bad = array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok));

    return [] === $bad ? ['ok', implode('; ', array_keys($checks))] : ['fehler', 'nicht erfüllt: '.implode(', ', $bad)];
}

/**
 * Erfolg: Nachweise prüfen (erst nach Exit 0 ausgewertet); sonst Status des Befehls.
 *
 * @param callable(): array<string, bool> $checks
 *
 * @return array{string, string}
 */
function fileOutcome(int $exit, array $json, callable $checks): array
{
    return 0 === $exit ? checked($checks()) : status($exit, $json);
}

/**
 * Bewusste Ablehnung: erwarteter Exit und Code, Nachweise (Zustand unverändert, bei Exit 3 der Rechtebeleg aus der
 * Datenbank) müssen stimmen. Status gesperrt bzw. bei Exit 3 verweigert.
 *
 * @param callable(): array<string, bool> $checks
 *
 * @return array{string, string}
 */
function fileRefused(int $exit, array $json, int $want, string $code, callable $checks): array
{
    if ($exit !== $want || ($json['code'] ?? null) !== $code) {
        return ['fehler', "erwartet Exit $want $code, erhalten Exit $exit ".($json['code'] ?? '?').': '.($json['error'] ?? '')];
    }

    [$status, $evidence] = checked($checks());

    return 'ok' === $status ? [3 === $want ? 'verweigert' : 'gesperrt', "Exit $want $code: ".($json['error'] ?? '').' | '.$evidence] : [$status, $evidence];
}

function fileRow(string $type, string $operation, string $role, array $result, bool $proven = false): void
{
    row('tl_files', $type, $operation, $role, $result[0], $result[1], $proven);
}

/**
 * Admin und Redakteur im eigenen Arbeitsordner: jede Operation mit Nachweis. Der Redakteur darf alles bis auf das
 * rekursive Löschen (f4).
 */
function filesFlow(string $role, string $r): void
{
    global $marker;

    $op = '--operator='.$role;
    $admin = 'it-admin' === $role;
    $user = FILE_USERS[$role];
    $language = (string) sql("SELECT r.language FROM tl_page r WHERE r.type = 'root' ORDER BY r.sorting LIMIT 1")[0][0];
    $other = 'en' === $language ? 'de' : 'en';
    $article = (string) sql("SELECT a.id FROM tl_article a JOIN tl_page p ON p.id = a.pid WHERE p.alias = 'content-elements' ORDER BY a.sorting LIMIT 1")[0][0];
    $file = "$r/matrix.md";
    $moved = "$r/a/m2.md";

    // mkdir
    [$exit, $json] = console(['agent:file:mkdir', "$r/a/b", $op]);
    fileRow('ordner verschachtelt', 'mkdir', $role, fileOutcome($exit, $json, static fn (): array => [
        'beide Ordner in tl_files (SQL)' => ["$r/a", "$r/a/b"] === array_column(sql("SELECT path FROM tl_files WHERE path LIKE '$r/%' AND type = 'folder' ORDER BY path"), 0),
        'UUID gleich SQL' => ($json['uuid'] ?? '') === uuidOf("$r/a/b"),
        'auf der Platte, kein __new__' => onDisk("$r/a/b") && '' === disk('find '.FILE_BASE." -name '__new__*'"),
        'Protokoll mit Operator' => logged($role, "$r/a/b"),
    ]));

    $before = filesScope();
    [$exit, $json] = console(['agent:file:mkdir', "$r/dry", '--dry-run', $op]);
    fileRow('dry-run', 'mkdir', $role, fileOutcome($exit, $json, static fn (): array => [
        'dry_run, nichts angelegt' => true === ($json['dry_run'] ?? null) && false === ($json['created'] ?? null),
        'nicht auf der Platte' => !onDisk("$r/dry"),
        'tl_files unverändert' => $before === filesScope(),
    ]));

    // upload: neu, vorhandenes Ziel, ersetzen, aktive Endung
    $content = str_repeat("Zeile $marker $role\n", 20);
    [$exit, $json] = console(['agent:file:upload', $r, 'matrix.md', $op], $content);
    fileRow('md', 'upload', $role, fileOutcome($exit, $json, static fn (): array => [
        'SHA-256 auf der Platte gleich Eingabe' => sha($file) === hash('sha256', $content),
        'Zeile in tl_files mit gleicher UUID (SQL)' => ($json['uuid'] ?? '') === uuidOf($file),
        'URL liefert den Inhalt (HTTP 200)' => [200, $content] === httpGet($file),
        'Protokoll mit Operator' => logged($role, $file),
    ]));
    $uuid = uuidOf($file);

    [$exit, $json] = console(['agent:file:upload', $r, 'matrix.md', $op], "anderer Inhalt\n");
    fileRow('vorhandenes Ziel ohne --overwrite', 'upload', $role, fileRefused($exit, $json, 4, 'conflict', static fn (): array => [
        'Platte unverändert (SHA-256)' => sha($file) === hash('sha256', $content),
        'UUID unverändert' => uuidOf($file) === $uuid,
    ]));

    $hash = fileHash($file);
    $new = "Ersetzt $marker $role\n";
    [$exit, $json] = console(['agent:file:upload', $r, 'matrix.md', '--overwrite', $op], $new);
    fileRow('--overwrite', 'upload', $role, fileOutcome($exit, $json, static fn (): array => [
        'gleiche UUID (SQL)' => uuidOf($file) === $uuid,
        'SHA-256 auf der Platte gleich neuer Eingabe' => sha($file) === hash('sha256', $new),
        'tl_files.hash geändert' => fileHash($file) !== $hash,
        'keine Sicherungsreste im Ordner' => '' === disk("find $r -mindepth 1 -maxdepth 1 -name '.*'"),
    ]));

    [$exit, $json] = console(['agent:file:upload', $r, 'x.html', $op], '<b>x</b>');
    fileRow('aktive Endung (html)', 'upload', $role, fileRefused($exit, $json, 2, 'invalid_input', static fn (): array => [
        'nicht auf der Platte' => !onDisk("$r/x.html"),
        'keine Zeile in tl_files' => null === uuidOf("$r/x.html"),
    ]));

    // get und list
    [$exit, $json] = console(['agent:file:get', $file, $op]);
    fileRow('datei', 'get', $role, fileOutcome($exit, $json, static fn (): array => [
        'UUID gleich SQL' => ($json['uuid'] ?? '') === uuidOf($file),
        'Hash gleich tl_files.hash (SQL)' => ($json['hash'] ?? '') === fileHash($file),
        'Größe gleich Platte (stat)' => (string) ($json['size'] ?? '') === disk("stat -c %s $file"),
        'öffentlich mit URL' => true === ($json['public'] ?? null) && "/$file" === ($json['url'] ?? ''),
    ]));
    [$exit, $json] = console(['agent:file:get', "$r/a", $op]);
    fileRow('ordner', 'get', $role, fileOutcome($exit, $json, static fn (): array => [
        'Typ Ordner, UUID gleich SQL' => 'folder' === ($json['type'] ?? '') && ($json['uuid'] ?? '') === uuidOf("$r/a"),
        'Ordner auf der Platte' => 'y' === disk("test -d $r/a && echo y || echo n"),
    ]));
    [$exit, $json] = console(['agent:file:get', (string) $uuid, $op]);
    fileRow('uuid', 'get', $role, fileOutcome($exit, $json, static fn (): array => ['Pfad aus der UUID gleich SQL' => $file === ($json['path'] ?? '')]));

    $names = static fn (array $json): array => array_column($json['entries'] ?? [], 'path');
    [$exit, $json] = console(['agent:file:list', $r, $op]);
    fileRow('ordner', 'list', $role, fileOutcome($exit, $json, static function () use ($json, $r, $names): array {
        $disk = array_map(static fn (string $name): string => "$r/$name", array_values(array_filter(explode("\n", disk("ls $r")))));
        $got = $names($json);
        sort($got);
        sort($disk);

        return ['Einträge gleich ls der Platte (Dotfiles ausgenommen)' => $got === $disk && count($got) === ($json['count'] ?? -1)];
    }));
    [$exit, $json] = console(['agent:file:list', $r, '--deep', $op]);
    fileRow('--deep', 'list', $role, fileOutcome($exit, $json, static function () use ($json, $r, $names): array {
        $disk = array_values(array_filter(explode("\n", disk("find $r -mindepth 1 ! -name '.*'"))));
        $got = $names($json);
        sort($got);
        sort($disk);

        return ['Einträge gleich find der Platte' => $got === $disk];
    }));
    [$exit, $json] = console(['agent:file:list', $r, '--deep', '--name=matrix', '--type=file', $op]);
    fileRow('--name --type', 'list', $role, fileOutcome($exit, $json, static fn (): array => ['genau die eine Datei' => [$file] === $names($json)]));

    // usages: direkt (download) und indirekt (downloads auf dem Ordner), Gegenprobe in tl_content
    $elements = [];

    foreach ([['download', 'singleSRC', $file], ['downloads', 'multiSRC', [$r]]] as [$type, $field, $value]) {
        [$exit, $created] = console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => $type, $field => $value]);
        $elements[$type] = 0 === $exit ? (int) $created['id'] : 0;
    }

    $hex = hexOf($file);
    $folderHex = hexOf($r);
    [$exit, $json] = console(['agent:file:usages', $file, $op]);
    fileRow('direkt und indirekt', 'usages', $role, fileOutcome($exit, $json, static function () use ($json, $hex, $folderHex, $elements): array {
        $viaOf = static fn (string $via): array => array_values(array_map('intval', array_column(array_filter($json['usages'] ?? [], static fn (array $u): bool => 'tl_content' === $u['table'] && $via === $u['via']), 'id')));
        $direct = array_map('intval', array_column(sql("SELECT id FROM tl_content WHERE singleSRC = UNHEX('$hex') ORDER BY id"), 0));
        $indirect = array_map('intval', array_column(sql("SELECT id FROM tl_content WHERE INSTR(multiSRC, UNHEX('$folderHex')) > 0 ORDER BY id"), 0));
        $d = $viaOf('direct');
        $i = $viaOf('indirect');
        sort($d);
        sort($i);

        return [
            'Elemente angelegt' => $elements['download'] > 0 && $elements['downloads'] > 0,
            'direkte Verweise gleich SQL (singleSRC)' => [] !== $direct && $d === $direct && in_array($elements['download'], $d, true),
            'indirekte Verweise gleich SQL (multiSRC des Ordners)' => [] !== $indirect && $i === $indirect && in_array($elements['downloads'], $i, true),
        ];
    }));

    // meta: Sprachen zusammenführen, Version, Probelauf, veralteter Fingerabdruck
    $id = (int) sql("SELECT id FROM tl_files WHERE path = '$file'")[0][0];
    $versions = static fn (): int => (int) sql("SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_files' AND pid = $id")[0][0];
    console(['agent:file:meta', $file, $op], ['meta' => [$other => ['alt' => "other $marker", 'title' => 'T']]]);
    $count = $versions();
    [, $get] = console(['agent:file:get', $file, $op]);
    [$exit, $json] = console(['agent:file:meta', $file, '--if-match='.($get['fingerprint'] ?? ''), $op], ['meta' => [$language => ['alt' => "alt $marker"]]]);
    fileRow('je Sprache zusammengeführt', 'meta', $role, fileOutcome($exit, $json, static function () use ($id, $language, $other, $count, $versions, $json, $marker): array {
        $meta = @unserialize((string) hex2bin((string) sql("SELECT HEX(meta) FROM tl_files WHERE id = $id")[0][0]), ['allowed_classes' => false]) ?: [];

        return [
            'neue Sprache gespeichert (SQL)' => "alt $marker" === ($meta[$language]['alt'] ?? null),
            'andere Sprache erhalten' => ['alt' => "other $marker", 'title' => 'T'] === ($meta[$other] ?? null),
            'genau eine neue Version, Nummer gleich Antwort' => $versions() === $count + 1 && ($json['version'] ?? 0) === (int) sql("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_files' AND pid = $id")[0][0],
        ];
    }));

    $stored = sql("SELECT HEX(meta) FROM tl_files WHERE id = $id")[0][0];
    [$exit, $json] = console(['agent:file:meta', $file, '--dry-run', $op], ['meta' => [$language => ['alt' => 'dry']]]);
    fileRow('dry-run', 'meta', $role, fileOutcome($exit, $json, static fn (): array => [
        'dry_run' => true === ($json['dry_run'] ?? null),
        'meta unverändert (SQL)' => $stored === sql("SELECT HEX(meta) FROM tl_files WHERE id = $id")[0][0],
    ]));
    [$exit, $json] = console(['agent:file:meta', $file, '--if-match='.($get['fingerprint'] ?? ''), $op], ['meta' => [$language => ['alt' => 'stale']]]);
    fileRow('--if-match veraltet', 'meta', $role, fileRefused($exit, $json, 4, 'conflict', static fn (): array => [
        'meta unverändert (SQL)' => $stored === sql("SELECT HEX(meta) FROM tl_files WHERE id = $id")[0][0],
    ]));

    // move: verschieben und umbenennen, UUID bleibt; Ziel unter .nosync abgelehnt
    [$exit, $json] = console(['agent:file:move', $file, $moved, $op]);
    fileRow('verschieben und umbenennen', 'move', $role, fileOutcome($exit, $json, static fn (): array => [
        'gleiche UUID am neuen Pfad (SQL)' => uuidOf($moved) === $uuid && null === uuidOf($file),
        'Datei am neuen Ort, nicht am alten (Platte)' => onDisk($moved) && !onDisk($file),
        'Inhalt unverändert (SHA-256)' => sha($moved) === hash('sha256', $new),
        'URL alt 404, neu 200' => 404 === httpGet($file)[0] && [200, $new] === httpGet($moved),
        'Protokoll mit Operator' => logged($role, $moved),
    ]));

    console(['agent:file:mkdir', "$r/ns", $op]);
    disk("touch $r/ns/.nosync");
    [$exit, $json] = console(['agent:file:move', $moved, "$r/ns/m2.md", $op]);
    fileRow('Ziel unter .nosync', 'move', $role, fileRefused($exit, $json, 2, 'invalid_input', static fn (): array => [
        'Datei noch am Quellpfad mit gleicher UUID' => onDisk($moved) && uuidOf($moved) === $uuid,
        'nichts im .nosync-Ordner' => !onDisk("$r/ns/m2.md") && null === uuidOf("$r/ns/m2.md"),
    ]));
    disk("rm $r/ns/.nosync");

    // delete: verwendet, --force, Ordner mit Inhalt, rekursiv, unverwendet
    [$exit, $json] = console(['agent:file:delete', $moved, $op]);
    fileRow('verwendet', 'delete', $role, fileRefused($exit, $json, 4, 'conflict', static fn (): array => [
        'Datei auf der Platte, Zeile in tl_files' => onDisk($moved) && uuidOf($moved) === $uuid,
        'Element verweist noch (SQL)' => 1 === (int) sql("SELECT COUNT(*) FROM tl_content WHERE singleSRC = UNHEX('$hex')")[0][0],
    ]));

    [$exit, $json] = console(['agent:file:delete', $moved, '--force', $op]);
    fileRow('--force', 'delete', $role, fileOutcome($exit, $json, static fn (): array => [
        'Zeile weg (SQL), Platte weg' => 0 === fileRows($moved) && !onDisk($moved),
        'URL 404' => 404 === httpGet($moved)[0],
        'Protokoll mit Operator' => logged($role, $moved),
    ]));

    foreach ($elements as $element) {
        0 < $element && console(['agent:record:delete', 'tl_content', (string) $element, '--operator=it-admin']);
    }

    console(['agent:file:upload', $r, 'del.md', $op], "weg\n");
    [$exit, $json] = console(['agent:file:delete', "$r/del.md", $op]);
    fileRow('unverwendet', 'delete', $role, fileOutcome($exit, $json, static fn (): array => [
        'Zeile und Datei weg' => 0 === fileRows("$r/del.md") && !onDisk("$r/del.md"),
        'URL 404' => 404 === httpGet("$r/del.md")[0],
    ]));

    [$exit, $json] = console(['agent:file:delete', "$r/a", $op]);
    fileRow('ordner mit Inhalt ohne --recursive', 'delete', $role, fileRefused($exit, $json, 2, 'invalid_input', static fn (): array => [
        'Ordner und Zeilen unverändert' => onDisk("$r/a/b") && 2 === fileRows("$r/a"),
    ]));

    [$exit, $json] = console(['agent:file:delete', "$r/a", '--recursive', $op]);

    if ($admin) {
        fileRow('ordner rekursiv', 'delete', $role, fileOutcome($exit, $json, static fn (): array => [
            'Zeilen und Ordner weg' => 0 === fileRows("$r/a") && !onDisk("$r/a"),
            'Protokoll mit Operator' => logged($role, "$r/a"),
        ]));
    } else {
        // Contao verlangt f4 für Ordner mit Inhalt; die Gruppen des Redakteurs haben nur f1–f3.
        fileRow('ordner rekursiv', 'delete', $role, fileRefused($exit, $json, 3, 'denied', static fn (): array => [
            'f4 fehlt laut Datenbank (fop der Gruppen)' => !in_array('f4', userRights($user, 'fop') ?? ['f4'], true),
            'Ordner und Zeilen unverändert' => onDisk("$r/a/b") && 2 === fileRows("$r/a"),
        ]), true);
    }
}

/**
 * Außerhalb des Mounts bzw. ohne Modulrecht: jede Operation verweigert, Zustand unverändert. Schreibende Befehle gegen
 * fremde Demo-Dateien nur als Probelauf.
 *
 * @param list<array{string, string, list<string>, string|null, bool}> $cases Typ, Operation, Argumente, stdin, Probelauf
 */
function filesDenied(string $role, array $cases, callable $proof, string $proofLabel, string $watched): void
{
    foreach ($cases as [$type, $operation, $args, $stdin, $dry]) {
        $before = filesScope();
        $disk = disk("find $watched -mindepth 1 | sort");
        [$exit, $json] = console(['agent:file:'.$operation, ...$args, ...($dry ? ['--dry-run'] : []), '--operator='.$role], $stdin);
        fileRow($type, $operation, $role, fileRefused($exit, $json, 3, 'denied', static fn (): array => [
            $proofLabel => $proof(),
            'tl_files und tl_version unverändert' => $before === filesScope(),
            'Platte unverändert' => $disk === disk("find $watched -mindepth 1 | sort"),
        ]), true);
    }
}

function filesMatrix(): void
{
    global $marker;

    $w = FILE_BASE.'/'.$marker;
    registerPath($w);
    $demo = (string) sql("SELECT path FROM tl_files WHERE type = 'file' AND path LIKE 'files/contaodemo/%' ORDER BY id LIMIT 1")[0][0];
    $outside = 'files/contaodemo';
    $new = $outside.'/'.$marker;
    $moveTarget = $outside.'/'.$marker.'.md';

    filesFlow('it-admin', "$w/admin");
    filesFlow('it-editor', "$w/editor");

    // Redakteur: Mount files/acli-test; außerhalb verweigert (Probelauf, damit ein Fehler nichts verändert).
    $user = FILE_USERS['it-editor'];
    filesDenied('it-editor', [
        ['außerhalb Mount', 'list', [$outside], null, false],
        ['außerhalb Mount', 'get', [$demo], null, false],
        ['außerhalb Mount', 'usages', [$demo], null, false],
        ['außerhalb Mount', 'mkdir', [$new], null, true],
        ['außerhalb Mount', 'upload', [$outside, $marker.'.md'], "x\n", true],
        ['außerhalb Mount', 'meta', [$demo], '{"meta":{"de":{"alt":"x"}}}', true],
        ['außerhalb Mount', 'move', [$demo, $moveTarget], null, true],
        ['außerhalb Mount', 'delete', [$demo], null, true],
    ], static fn (): bool => !inMount($user, $outside) && !inMount($user, $demo), 'Pfad liegt in keinem Filemount des Benutzers (Datenbank)', $outside);

    // Ohne Rechte: Modul files fehlt; Zielobjekte legt der Admin an.
    $fx = "$w/fx";
    [$exit] = console(['agent:file:mkdir', "$fx/d", '--operator=it-admin']);
    [$exitUp] = console(['agent:file:upload', $fx, 'f.md', '--operator=it-admin'], "fixture\n");

    if (0 !== $exit || 0 !== $exitUp) {
        fileRow('-', 'fixture', 'it-norights', ['fehler', "Zielobjekte nicht angelegt (mkdir Exit $exit, upload Exit $exitUp)"]);
    } else {
        $norights = FILE_USERS['it-norights'];
        filesDenied('it-norights', [
            ['-', 'list', [$fx], null, false],
            ['-', 'get', ["$fx/f.md"], null, false],
            ['-', 'usages', ["$fx/f.md"], null, false],
            ['-', 'mkdir', ["$fx/new"], null, false],
            ['-', 'upload', [$fx, 'n.md'], "x\n", false],
            ['-', 'meta', ["$fx/f.md"], '{"meta":{"de":{"alt":"x"}}}', false],
            ['-', 'move', ["$fx/f.md", "$fx/g.md"], null, false],
            ['-', 'delete', ["$fx/f.md"], null, false],
        ], static fn (): bool => !in_array('files', userRights($norights, 'modules') ?? ['files'], true), 'Modul files fehlt laut Datenbank (Benutzer und Gruppen, kein Admin)', $w);
    }

    // Aufräumen über die Bridge; Versionen gelöschter Dateien lässt Contao stehen (Ausgangsstand hat keine).
    [$exit] = console(['agent:file:delete', $w, '--recursive', '--force', '--operator=it-admin']);
    sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid NOT IN (SELECT id FROM tl_files)");

    if (0 !== $exit || onDisk($w) || fileRows($w) > 0) {
        fileRow('-', 'aufraeumen', 'it-admin', ['fehler', "Arbeitsordner $w bleibt stehen"]);
    }
}

if (wantedMatrix('tl_files')) {
    fwrite(STDERR, "$version tl_files Dateien\n");
    filesMatrix();
}

/*
 * Booking (B2): Anmeldungen (tl_event_registration) an Termin B der Testdaten, Kaskade beim Löschen des Termins und Rechte.
 * Nachweise unabhängig vom Befehl: SQL (Anmeldungen, tl_message_queue), CHECKSUM TABLE, Mailpit und die Rechte aus der
 * Datenbank bzw. dem DCA des Inventars. Jeder Fall stellt seinen Ausgangszustand selbst wieder her (SQL bzw. undo) und
 * entfernt nur die eigenen eingereihten Mails (id über dem Stand vor dem Fall); die Warteschlange wird nie konsumiert.
 */
function queueCount(): int
{
    return (int) sql('SELECT COUNT(*) FROM tl_message_queue')[0][0];
}

function registrationSum(): string
{
    return md5(serialize(sql('CHECKSUM TABLE tl_event_registration')));
}

/**
 * Jede Adresse in den eingereihten Mails über $queueId liegt unter @example.test (und es gibt mindestens eine).
 */
function onlyTestAddresses(int $queueId): bool
{
    $body = implode("\n", array_column(sql("SELECT body FROM tl_message_queue WHERE id > $queueId"), 0));
    preg_match_all('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', $body, $matches);

    return [] !== $matches[0] && [] === array_filter($matches[0], static fn (string $address): bool => !str_ends_with($address, '@example.test'));
}

/**
 * Beleg, dass der Benutzer die Aktion (create, update, delete) auf der Tabelle nicht ausführen darf, wie Contaos Voter prüfen:
 * kein Modul mit dieser Tabelle in seinen Rechten (TableAccessVoter), bei create/update die Tabelle ohne Feld ohne exclude und er
 * ohne Feldrecht (alexf), und ab Contao 5.7 der DcaPermissionVoter: config.permissions nennt die Aktion, sein Recht cud hat
 * „<tabelle>::<aktion>“ nicht. Null: keiner dieser Gründe trifft zu.
 */
function tableDenied(string $user, string $table, string $action): string|null
{
    $modules = [];

    foreach (inventory()['globals']['BE_MOD'] ?? [] as $group) {
        foreach ($group as $name => $config) {
            if (in_array($table, $config['tables'] ?? [], true)) {
                $modules[] = $name;
            }
        }
    }

    $reasons = [];

    if ([] === array_intersect($modules, userRights($user, 'modules') ?? $modules)) {
        $reasons[] = 'Modul '.implode('/', $modules).' fehlt in den Rechten (Datenbank)';
    }

    $open = array_filter(dcaOf($table)['fields'] ?? [], static fn ($config): bool => is_array($config) && false === ($config['exclude'] ?? true));
    $alexf = array_filter(userRights($user, 'alexf') ?? ["$table::x"], static fn (string $field): bool => str_starts_with($field, "$table::"));

    if ('delete' !== $action && [] === $open && [] === $alexf) {
        $reasons[] = "alle Felder ausgeschlossen (DCA), kein Feldrecht für $table (Datenbank)";
    }

    if (in_array($action, dcaOf($table)['config']['permissions'] ?? [], true) && [] !== sql("SHOW COLUMNS FROM tl_user_group LIKE 'cud'") && !in_array("$table::$action", userRights($user, 'cud') ?? ["$table::$action"], true)) {
        $reasons[] = "config.permissions nennt $action (DCA), Recht cud ohne $table::$action (Datenbank)";
    }

    return [] === $reasons ? null : implode('; ', $reasons);
}

/**
 * Rücknahme (agent:undo) des Löschens einer Anmeldung. Contao 5.3 stellt her; ab 5.7 verweigert der DcaPermissionVoter das Anlegen in
 * Tabellen mit config.closed, auch beim Wiederherstellen (UndoOperationListener blendet die Schaltfläche aus, assertUndoAllowed
 * der Bridge folgt dem): Exit 3, Zeile bleibt gelöscht. Beleg dafür: Voter-Datei in der Instanz und closed im DCA des Inventars.
 *
 * @param array<string, string> $before Spalten der Zeile vor dem Löschen
 */
function registrationUndo(string $operation, string $role, int|string $undoId, int $id, array $columns, array $before, string $success): void
{
    $T = 'tl_event_registration';
    [$exit, $json] = console(['agent:undo', (string) $undoId, '--operator='.$role]);
    $back = 1 === (int) sql("SELECT COUNT(*) FROM $T WHERE id = $id")[0][0];
    $voter = 'y' === disk('test -f vendor/contao/core-bundle/src/Security/Voter/DataContainer/DcaPermissionVoter.php && echo y || echo n');

    if (0 === $exit) {
        $same = $back && fullRow($T, $id, $columns) === $before;
        row($T, '-', $operation, $role, $same ? 'ok' : 'fehler', $same ? $success : 'Exit 0, Zeile nicht unverändert wiederhergestellt');
    } elseif (3 === $exit && !$back && $voter && true === (dcaOf($T)['config']['closed'] ?? false)) {
        row($T, '-', $operation, $role, 'verweigert', 'Exit 3; DcaPermissionVoter der Instanz (Contao ab 5.7) verweigert Anlegen bei config.closed=true (DCA), auch beim Wiederherstellen; Zeile bleibt gelöscht (SQL), das Löschen einer Anmeldung ist hier nicht rücknehmbar', true);
    } else {
        row($T, '-', $operation, $role, 'fehler', "Exit $exit ".json_encode($json));
    }
}

function bookingMatrix(): void
{
    $T = 'tl_event_registration';
    $event = (int) sql("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'")[0][0];
    $columns = array_column(sql("SHOW COLUMNS FROM $T"), 0);
    $ids = array_map('intval', array_column(sql("SELECT id FROM $T WHERE pid = $event AND waiting = 0 ORDER BY id"), 0));
    $waiting = (int) sql("SELECT id FROM $T WHERE pid = $event AND waiting = 1")[0][0];
    $fields = dcaOf($T)['fields'] ?? [];
    $mails = static fn (array $json): array => [$json['mails_triggered'] ?? -1, $json['mails_queued'] ?? -1, $json['mails_sent'] ?? -1];
    $admin = '--operator=it-admin';

    if (count($ids) < 2) {
        row($T, '-', 'testdaten', 'it-admin', 'fehler', 'Termin B braucht zwei belegte und eine wartende Anmeldung');

        return;
    }

    [$first, $second] = $ids;
    $snapshot = sql("SELECT id, confirmed, cancelled, waiting, tstamp FROM $T ORDER BY id");
    $queueId = (int) sql('SELECT COALESCE(MAX(id), 0) FROM tl_message_queue')[0][0];

    $restore = static function () use ($snapshot, $queueId): void {
        foreach ($snapshot as [$id, $confirmed, $cancelled, $waiting, $tstamp]) {
            sql("UPDATE tl_event_registration SET confirmed = $confirmed, cancelled = $cancelled, waiting = $waiting, tstamp = $tstamp WHERE id = $id");
        }

        sql("DELETE FROM tl_message_queue WHERE id > $queueId");
    };

    // Sicherung der Zeile, die gelöscht wird: ab Contao 5.7 lässt sich das Löschen einer Anmeldung nicht per undo zurücknehmen.
    sql('DROP TABLE IF EXISTS acli_backup_reg');
    sql("CREATE TABLE acli_backup_reg AS SELECT * FROM $T WHERE id = $second");
    $reinsert = static function () use ($T, $second): void {
        if (0 === (int) sql("SELECT COUNT(*) FROM $T WHERE id = $second")[0][0]) {
            sql("INSERT INTO $T SELECT * FROM acli_backup_reg");
        }
    };

    // Bestätigen: nur das Feld, keine Mail (das Backend schickt keine Bestätigungsmail).
    [$queue, $mailpit] = [queueCount(), mails()];
    [$exit, $json] = console(['agent:record:update', $T, (string) $first, $admin], ['confirmed' => true]);
    $ok = 0 === $exit && ['confirmed'] === ($json['changed'] ?? null) && '1' === sql("SELECT confirmed FROM $T WHERE id = $first")[0][0] && [0, 0, 0] === $mails($json) && queueCount() === $queue && mails() === $mailpit;
    row($T, 'confirmed', 'update', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "id $first: confirmed 0 → 1 (SQL), mails_triggered 0, tl_message_queue und Mailpit unverändert" : "Exit $exit ".json_encode($json));
    $restore();

    // Von Contao nicht gespeicherte Felder (disabled/readonly): not_in_palette, Tabelle unverändert.
    foreach (['waiting' => true, 'form_data' => '{"email":"x@example.test"}'] as $field => $value) {
        $before = registrationSum();
        [$exit, $json] = console(['agent:record:update', $T, (string) $first, $admin], [$field => $value]);
        $locked = ($fields[$field]['eval']['disabled'] ?? false) || ($fields[$field]['eval']['readonly'] ?? false);
        $ok = 2 === $exit && 'not_in_palette' === ($json['code'] ?? null) && [$field] === array_keys($json['fields'] ?? []) && $locked && registrationSum() === $before;
        row($T, $field, 'update', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 2 not_in_palette; DCA eval '.(($fields[$field]['eval']['disabled'] ?? false) ? 'disabled' : 'readonly').' (Inventar); CHECKSUM TABLE unverändert' : "Exit $exit ".json_encode($json));
    }

    // Spalte ohne Eingabefeld (Storno-Schlüssel uuid): als Filter gesperrt.
    [$exit, $json] = console(['agent:record:list', $T, '--where=uuid=x']);
    $ok = 3 === $exit && 'denied' === ($json['code'] ?? null) && !isset($fields['uuid']['inputType']);
    row($T, 'uuid', 'filter', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 3 denied; uuid hat im DCA kein Eingabefeld (Inventar)' : "Exit $exit ".json_encode($json));

    // Stornieren: zuerst Probelauf (vollständiges Speichern mit onsubmit, Mail gezählt und verworfen, nichts verändert) …
    [$before, $queue, $mailpit] = [registrationSum(), queueCount(), mails()];
    [$exit, $json] = console(['agent:record:update', $T, (string) $first, $admin, '--dry-run'], ['cancelled' => true]);
    $ok = 0 === $exit && true === ($json['dry_run'] ?? null) && [1, 1, 0] === $mails($json) && registrationSum() === $before && queueCount() === $queue && mails() === $mailpit;
    row($T, 'cancelled', 'stornieren-probelauf', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'mails_triggered 1 (Nachrück-Mail würde ausgelöst), CHECKSUM TABLE, tl_message_queue und Mailpit unverändert' : "Exit $exit ".json_encode($json));

    // … dann echt: Wartende rückt nach, genau eine Mail eingereiht (an @example.test), nicht versendet.
    [$exit, $json] = console(['agent:record:update', $T, (string) $first, $admin], ['cancelled' => true]);
    $ok = 0 === $exit && [1, 1, 0] === $mails($json) && ['1', '0'] === sql("SELECT cancelled, (SELECT waiting FROM $T WHERE id = $waiting) FROM $T WHERE id = $first")[0]
        && queueCount() === $queue + 1 && onlyTestAddresses($queueId) && mails() === $mailpit;
    row($T, 'cancelled', 'stornieren', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "id $first: cancelled 1, wartende id $waiting rückt nach (waiting 1 → 0), tl_message_queue +1 an @example.test, Mailpit unverändert (nicht konsumiert)" : "Exit $exit ".json_encode($json));
    $restore();

    // Löschen: keine Mail, Nachrücken erst später (booking:list zeigt pending_advancement), undo stellt die Zeile unverändert her.
    $columnsRow = fullRow($T, $second, $columns);
    [$exit, $json] = console(['agent:record:delete', $T, (string) $second, $admin]);
    $gone = 0 === (int) sql("SELECT COUNT(*) FROM $T WHERE id = $second")[0][0];
    [, $list] = console(['agent:booking:list', (string) $event]);
    [[$max, $booked]] = sql("SELECT reg_max, (SELECT COALESCE(SUM(amount), 0) FROM $T WHERE pid = $event AND cancelled != 1 AND waiting != 1) FROM tl_calendar_events WHERE id = $event");
    $pending = (int) $max - (int) $booked > 0 ? 1 : 0;
    $ok = 0 === $exit && $gone && [0, 0, 0] === $mails($json) && queueCount() === $queue && $pending === ($list['pending_advancement'] ?? -1);
    row($T, '-', 'loeschen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "Zeile weg (SQL), mails_triggered 0, tl_message_queue unverändert; reg_max $max, belegt $booked (SQL) → booking:list pending_advancement $pending" : "Exit $exit ".json_encode($json));

    if (0 === $exit) {
        registrationUndo('undo', 'it-admin', $json['undo_id'], $second, $columns, $columnsRow, "id $second mit allen Spalten (uuid, form_data) wiederhergestellt (SQL)");
    }

    $reinsert();
    $restore();

    // Kaskade: Löschen eines Termins löscht seine Anmeldungen mit (DC_Table ctable), ohne Probelauf und ohne Mail; undo bringt alles zurück.
    $eventColumns = array_column(sql('SHOW COLUMNS FROM tl_calendar_events'), 0);
    $eventRow = fullRow('tl_calendar_events', $event, $eventColumns);
    $rows = array_map(static fn (array $r): array => fullRow($T, (int) $r[0], $columns), sql("SELECT id FROM $T WHERE pid = $event ORDER BY id"));
    [$exit, $json] = console(['agent:record:delete', 'tl_calendar_events', (string) $event, $admin]);
    $gone = [0, 0] === array_map('intval', sql("SELECT (SELECT COUNT(*) FROM tl_calendar_events WHERE id = $event), (SELECT COUNT(*) FROM $T WHERE pid = $event)")[0]);
    $ok = 0 === $exit && $gone && count($rows) >= 3 && [0, 0, 0] === $mails($json) && queueCount() === $queue;
    row('tl_calendar_events', 'reg_* (Termin B)', 'loeschen-kaskade', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Termin und seine '.count($rows).' Anmeldungen weg (SQL), kein --dry-run vorhanden, mails_triggered 0, tl_message_queue unverändert' : "Exit $exit ".json_encode($json));

    if (0 === $exit) {
        [$exit, $undo] = console(['agent:undo', (string) $json['undo_id'], $admin]);
        $again = array_map(static fn (array $r): array => fullRow($T, (int) $r['id'], $columns), $rows);
        $same = 0 === $exit && fullRow('tl_calendar_events', $event, $eventColumns) === $eventRow && $again === $rows;
        row('tl_calendar_events', 'reg_* (Termin B)', 'undo-kaskade', 'it-admin', $same ? 'ok' : 'fehler', $same ? 'Termin und '.count($rows).' Anmeldungen mit allen Spalten wiederhergestellt (SQL)' : "Exit $exit ".json_encode($undo));
    }

    // Redakteur und Benutzer ohne Rechte: Ändern verweigert mit Beleg aus den Rechten, Zustand unverändert.
    foreach (['it-editor' => 'h.lewis', 'it-norights' => 'agent-norights'] as $role => $user) {
        foreach ([[$T, $first, ['confirmed' => true]]] as [$table, $id, $values]) {
            $before = md5(serialize(sql("CHECKSUM TABLE $table")));
            $proof = tableDenied($user, $table, 'update');
            [$exit, $json] = console(['agent:record:update', $table, (string) $id, '--operator='.$role], $values);
            $ok = 3 === $exit && null !== $proof && md5(serialize(sql("CHECKSUM TABLE $table"))) === $before;
            row($table, '-', 'update', $role, $ok ? 'verweigert' : 'fehler', $ok ? "Exit 3; $proof; Tabelle unverändert" : "Exit $exit ".json_encode($json).' Beleg: '.($proof ?? 'keiner'), $ok);
        }
    }

    // Termin B im Kalender ohne Rechte des Redakteurs: Ändern und Löschen verweigert (Kalender fehlt in calendars), Anmeldungen bleiben.
    foreach ([['update', ['agent:record:update', 'tl_calendar_events', (string) $event, '--operator=it-editor'], ['reg_max' => 5]], ['loeschen', ['agent:record:delete', 'tl_calendar_events', (string) $event, '--operator=it-editor'], null]] as [$operation, $args, $values]) {
        $before = md5(serialize(sql("CHECKSUM TABLE tl_calendar_events, $T")));
        [$exit, $json] = console($args, $values);
        $ok = 3 === $exit && deniedProven('tl_calendar_events', (string) ($json['error'] ?? '')) && md5(serialize(sql("CHECKSUM TABLE tl_calendar_events, $T"))) === $before;
        row('tl_calendar_events', 'reg_* (Termin B)', $operation, 'it-editor', $ok ? 'verweigert' : 'fehler', $ok ? 'Exit 3; Kalender '.sql("SELECT pid FROM tl_calendar_events WHERE id = $event")[0][0].' fehlt in calendars des Redakteurs (Datenbank); Termin und Anmeldungen unverändert (CHECKSUM TABLE)' : "Exit $exit ".json_encode($json), $ok);
    }

    // Löschen einer Anmeldung: Contao prüft nur das Modul (kein Kalender): der Redakteur darf, wer das Modul nicht hat, nicht.
    [$exit, $json] = console(['agent:record:delete', $T, (string) $first, '--operator=it-norights']);
    $proof = tableDenied('agent-norights', $T, 'delete');
    row($T, '-', 'loeschen', 'it-norights', 3 === $exit && null !== $proof && 1 === (int) sql("SELECT COUNT(*) FROM $T WHERE id = $first")[0][0] ? 'verweigert' : 'fehler', 3 === $exit && null !== $proof ? "Exit 3; $proof; Zeile vorhanden" : "Exit $exit ".json_encode($json), true);

    $calendar = (int) sql("SELECT pid FROM tl_calendar_events WHERE id = $event")[0][0];
    $foreign = !in_array((string) $calendar, userRights('h.lewis', 'calendars') ?? [(string) $calendar], true);
    $columnsRow = fullRow($T, $second, $columns);
    $proof = tableDenied('h.lewis', $T, 'delete');
    [$exit, $json] = console(['agent:record:delete', $T, (string) $second, '--operator=it-editor']);
    $gone = 0 === (int) sql("SELECT COUNT(*) FROM $T WHERE id = $second")[0][0];

    if (null !== $proof) {
        // Contao 5.7: Recht cud je Tabelle (DcaPermissionVoter), dem Redakteur fehlt „delete“.
        row($T, '-', 'loeschen', 'it-editor', 3 === $exit && !$gone ? 'verweigert' : 'fehler', 3 === $exit && !$gone ? "Exit 3; $proof; Zeile vorhanden (SQL)" : "Exit $exit ".json_encode($json), true);
    } else {
        $ok = 0 === $exit && $gone && $foreign;
        row($T, '-', 'loeschen', 'it-editor', $ok ? 'ok' : 'fehler', $ok
            ? "Contao prüft beim Löschen nur das Modul calendar (TableAccessVoter), nicht den Kalender: Kalender $calendar steht nicht in calendars des Redakteurs (Datenbank), Zeile weg (SQL)" : "Exit $exit ".json_encode($json));

        if (0 === $exit) {
            // Wiederherstellen verlangt das Recht, den Datensatz anzulegen (assertUndoAllowed): dem Redakteur fehlt es (Feldrecht), der Admin stellt her.
            [$exit, $undo] = console(['agent:undo', (string) $json['undo_id'], '--operator=it-editor']);
            $proof = tableDenied('h.lewis', $T, 'create');
            $still = 0 === (int) sql("SELECT COUNT(*) FROM $T WHERE id = $second")[0][0];
            row($T, '-', 'undo', 'it-editor', 3 === $exit && null !== $proof && $still ? 'verweigert' : 'fehler', 3 === $exit && null !== $proof && $still ? "Exit 3; $proof; Zeile bleibt gelöscht (SQL)" : "Exit $exit ".json_encode($undo), true);

            registrationUndo('undo-nach-redakteur', 'it-admin', $json['undo_id'], $second, $columns, $columnsRow, "id $second mit allen Spalten wiederhergestellt (SQL), Rücknahme des Löschens durch den Redakteur");
        }
    }

    $reinsert();
    sql('DROP TABLE acli_backup_reg');
    $restore();
}

if (wantedMatrix('tl_event_registration')) {
    fwrite(STDERR, "$version tl_event_registration Booking\n");
    bookingMatrix();
}

/*
 * Notification Center (N2): tl_nc_gateway ist seit N1 für Agenten schreibgeschützt (lesbar); agent:nc:show/nc:check mit Rechten;
 * Löschschutz verwendeter Benachrichtigungen (Exit 4, --force, undo). Nachweise unabhängig vom Befehl: SQL (Verwender, Ketten
 * Benachrichtigung → Nachricht → Sprache), CHECKSUM TABLE (scope()), AUTO_INCREMENT, Rechte aus der Datenbank, Mailpit und
 * tl_message_queue. Zustände, die Contao beim Speichern ablehnt, werden per SQL gesetzt und byteweise zurückgestellt.
 */
/**
 * Felder der RSCE-Konfiguration (describe, rsce_data.schema) decken alle Schlüssel der Daten ab, auch in Listen.
 *
 * @param array<mixed> $data
 * @param array<mixed> $schema
 */
function schemaCovers(array $data, array $schema): bool
{
    foreach ($data as $key => $value) {
        if (!isset($schema[$key])) {
            return false;
        }

        if (is_array($value)) {
            foreach ($value as $entry) {
                if (!is_array($entry) || !schemaCovers($entry, $schema[$key]['fields'] ?? [])) {
                    return false;
                }
            }
        }
    }

    return true;
}

/**
 * Abweichungen zwischen rsce_data, wie die Datenbank es speichert (Backend-Referenz), und der Ausgabe von record:get:
 * Checkbox '1' = true, serialisierte Werte als Arrays, Dateien als {uuid, path} (Pfad per SQL aus tl_files), Rest wörtlich.
 *
 * @param array<mixed> $ref
 * @param array<mixed> $got
 *
 * @return list<string>
 */
function rsceLeaves(array $ref, array $got, string $path): array
{
    $bad = [];
    $pathOf = static fn (mixed $uuid): mixed => is_string($uuid) ? (sql("SELECT path FROM tl_files WHERE uuid = UNHEX('".str_replace('-', '', $uuid)."')")[0][0] ?? null) : null;

    foreach ($ref as $key => $value) {
        $here = ltrim($path.'.'.$key, '.');
        $actual = $got[$key] ?? null;

        if (!array_key_exists($key, $got)) {
            $bad[] = "$here fehlt";
        } elseif (is_array($value)) {
            if (!is_array($actual) || count($actual) !== count($value)) {
                $bad[] = "$here Länge";

                continue;
            }

            foreach (array_values($value) as $i => $entry) {
                $bad = [...$bad, ...(is_array($entry) && is_array(array_values($actual)[$i]) ? rsceLeaves($entry, array_values($actual)[$i], $here.'['.$i.']') : ["$here[$i] kein Objekt"])];
            }
        } elseif (is_bool($actual)) {
            if (('1' === $value) !== $actual) {
                $bad[] = $here;
            }
        } elseif (is_string($value) && str_starts_with($value, 'a:')) {
            $list = is_array($actual) ? array_map(static fn ($item) => is_array($item) && isset($item['uuid']) ? $item['uuid'] : $item, array_values($actual)) : null;

            if (unserialize($value, ['allowed_classes' => false]) !== $list) {
                $bad[] = $here;
            }

            foreach (is_array($actual) ? $actual : [] as $item) {
                if (is_array($item) && isset($item['uuid']) && ($item['path'] ?? null) !== $pathOf($item['uuid'])) {
                    $bad[] = "$here Pfad";
                }
            }
        } elseif (is_array($actual) && isset($actual['uuid'])) {
            if ($actual['uuid'] !== $value || ($actual['path'] ?? null) !== $pathOf($value)) {
                $bad[] = $here;
            }
        } elseif ($actual !== $value) {
            $bad[] = $here;
        }
    }

    return $bad;
}

/**
 * RockSolid Custom Elements (R2): je Testtyp der Instanz describe, Lesen, get → create, ein Feld, Listen, dropped und
 * die weiter gesperrten Wege. Nachweis unabhängig vom Befehl: SQL (HEX(rsce_data)) gegen die im Backend gespeicherte
 * Referenz tests/live/rsce-templates/referenz-rsce_data.json bzw. gegen diese Referenz mit genau der einen Änderung
 * (json_encode wie RSCE, saveDataCallback). Änderungen laufen an einer Kopie, die am Ende gelöscht wird.
 */
function rsceMatrix(): void
{
    $reference = json_decode((string) file_get_contents(__DIR__.'/rsce-templates/referenz-rsce_data.json'), true);
    $admin = '--operator=it-admin';
    $hex = static fn (string $table, int $id): string => (string) (sql("SELECT HEX(rsce_data) FROM $table WHERE id = $id")[0][0] ?? '');
    $bytes = static fn (array|string $json): string => strtoupper(bin2hex(is_string($json) ? $json : json_encode($json)));
    $lists = ['rsce_acli_list' => 'eintraege', 'rsce_acli_nested' => 'karten', 'rsce_acli_depends' => 'zeilen', 'rsce_acli_modul' => 'links'];
    $scalars = ['rsce_acli_simple' => 'titel', 'rsce_acli_depends' => 'nur_b', 'rsce_acli_media' => 'beschriftung'];
    // Änderung, die ein Feld hinter nicht mehr erfülltem dependsOn verbirgt: Nutzlast, Pfade in dropped, erwarteter Stand.
    $dropping = [
        'rsce_acli_simple' => [['link' => ''], ['linktext'], static fn (array $ref): array => [...array_diff_key($ref, ['linktext' => 1]), 'link' => '']],
        'rsce_acli_depends' => [['modus' => 'a'], ['nur_b', 'zeilen[0].extra', 'zeilen[1].extra'], static fn (array $ref): array => [...array_diff_key($ref, ['nur_b' => 1]), 'modus' => 'a', 'zeilen' => array_map(static fn (array $entry): array => array_diff_key($entry, ['extra' => 1]), $ref['zeilen'])]],
    ];

    foreach ($reference as $type => $refJson) {
        $table = 'rsce_acli_modul' === $type ? 'tl_module' : 'tl_content';
        $orig = (int) (sql("SELECT id FROM $table WHERE type = '$type' ORDER BY id LIMIT 1")[0][0] ?? 0);
        $out = static fn (string $operation, string $status, string $evidence) => row($table, $type, $operation, 'it-admin', $status, $evidence);
        $verdict = static fn (bool $ok, string $good, string $bad): array => [$ok ? 'ok' : 'fehler', $ok ? $good : $bad];
        $ref = json_decode($refJson, true);
        $refBytes = $bytes($refJson);

        if (0 === $orig || json_encode($ref) !== $refJson || $hex($table, $orig) !== $refBytes) {
            $out('testdaten', 'fehler', 'Element fehlt oder rsce_data ist nicht die Backend-Referenz (Snapshot acli-c5x-rsce2?)');

            continue;
        }

        // describe: alle Schlüssel der Backend-Referenz stehen im Schema (auch in Listen), das Beispiel hat dieselben Schlüssel.
        [$exit, $json] = console(['agent:describe', $table, '--type='.$type, $admin]);
        $field = $json['fields']['rsce_data'] ?? [];
        $schema = $field['schema'] ?? [];
        $out('describe', ...$verdict(0 === $exit && [] !== $schema && schemaCovers($ref, $schema) && array_keys($schema) === array_keys($field['example'] ?? []), 'Schema mit '.count($schema).' Feld(ern); alle Schlüssel der Backend-Referenz darin, Beispiel mit denselben Schlüsseln', "Exit $exit ".json_encode($json['error'] ?? array_keys($schema))));

        // Lesen: Original-Bytes gleich Referenz, record:get gleich der Referenz bis auf die dokumentierten Dekodierungen.
        [$exit, $json] = console(['agent:record:get', $table, (string) $orig, $admin]);
        $got = $json['record']['rsce_data'] ?? null;
        $problems = is_array($got) ? rsceLeaves($ref, $got, '') : ['kein Objekt'];
        $out('rsce-lesen', ...$verdict(0 === $exit && [] === $problems, count($ref).' Schlüssel gleich der Backend-Referenz (Checkbox, serialisierte Werte, Dateien mit Pfad aus tl_files)', "Exit $exit: ".implode(', ', $problems)));

        // get → create: Bytes der Kopie gleich der Backend-Referenz.
        [$exit, $json] = console(['agent:record:get', $table, (string) $orig, '--palette', $admin]);
        $payload = uniquePayload($table, $json['record'] ?? []);
        [$exit, $json] = 0 === $exit ? console(['agent:record:create', $table, ...('tl_content' === $table ? ['--after='.$orig] : ['--into='.sql("SELECT pid FROM tl_module WHERE id = $orig")[0][0]]), $admin], $payload) : [$exit, $json];

        if (0 !== $exit) {
            $out('rsce-bytes', 'fehler', "Exit $exit ".json_encode($json));

            continue;
        }

        $copy = (int) $json['id'];
        $out('rsce-bytes', ...$verdict($hex($table, $copy) === $refBytes, 'get --palette → create: rsce_data der Kopie byte-gleich der Backend-Referenz (SQL)', 'Kopie weicht von der Backend-Referenz ab'));
        $update = static fn (array $data, bool $dry = false): array => console(['agent:record:update', $table, (string) $copy, ...($dry ? ['--dry-run'] : []), $admin], ['rsce_data' => $data]);
        $versions = static fn (): int => (int) sql("SELECT COUNT(*) FROM tl_version WHERE fromTable = '$table' AND pid = $copy")[0][0];

        // Ein Feld auf oberster Ebene: nur dieser Schlüssel ändert sich (Bytes gleich Referenz mit dieser Änderung), neue Version, Zurückschreiben stellt die Referenz her.
        if (isset($scalars[$type])) {
            $key = $scalars[$type];
            $before = $versions();
            [$exit] = $update([$key => 'Matrix Änderung Ä']);
            $changed = 0 === $exit && $hex($table, $copy) === $bytes([...$ref, $key => 'Matrix Änderung Ä']) && $versions() === $before + 1;
            [$exit] = $update([$key => $got[$key]]);
            $out('rsce-feld', ...$verdict($changed && 0 === $exit && $hex($table, $copy) === $refBytes, "Feld $key geändert: alle anderen Schlüssel byte-gleich (SQL), neue Version; Zurückschreiben ergibt die Referenz", "Feld $key: Änderung oder Zurückschreiben weicht ab"));
        } else {
            $out('rsce-feld', '-', 'kein Feld auf oberster Ebene; Listenfelder siehe rsce-liste');
        }

        if (isset($lists[$type])) {
            $key = $lists[$type];
            $list = $got[$key];
            $short = array_slice($list, 0, -1);
            [$exit] = $update([$key => $short]);
            $cut = 0 === $exit && $hex($table, $copy) === $bytes([...$ref, $key => array_slice($ref[$key], 0, -1)]);
            [$exit] = $update([$key => $list]);
            $out('rsce-liste', ...$verdict($cut && 0 === $exit && $hex($table, $copy) === $refBytes, 'Liste ganz ersetzt: letzten Eintrag entfernt (Bytes gleich Referenz ohne ihn), alle zurück (Bytes gleich Referenz)', 'Liste kürzen oder zurückschreiben weicht von der Referenz ab'));

            if ('rsce_acli_nested' === $type) {
                $inner = $list;
                $inner[0]['punkte'] = array_slice($inner[0]['punkte'], 0, -1);
                $expected = $ref;
                $expected[$key][0]['punkte'] = array_slice($expected[$key][0]['punkte'], 0, -1);
                [$exit] = $update([$key => $inner]);
                $cut = 0 === $exit && $hex($table, $copy) === $bytes($expected);
                [$exit] = $update([$key => $list]);
                $out('rsce-liste-verschachtelt', ...$verdict($cut && 0 === $exit && $hex($table, $copy) === $refBytes, 'Liste in Liste: letzten Punkt der ersten Karte entfernt (Bytes gleich Referenz ohne ihn), zurück gleich Referenz', 'verschachtelte Liste weicht von der Referenz ab'));
            }

            $max = $schema[$key]['maxItems'] ?? null;

            if (null === $max) {
                $out('rsce-maxitems', '-', 'Liste ohne maxItems');
            } else {
                $scope = scope();
                [$exit, $json] = $update([$key => array_pad($list, $max + 1, $list[0])]);
                $out('rsce-maxitems', ...$verdict(2 === $exit && 'invalid_input' === ($json['code'] ?? null) && scope() === $scope, "maxItems $max: ".($max + 1).' Einträge abgelehnt (Exit 2), Daten unverändert (CHECKSUM TABLE)', "Exit $exit ".json_encode($json)));
            }

            $scope = scope();
            $incomplete = $list;
            array_pop($incomplete[0]);
            [$exit, $json] = $update([$key => $incomplete]);
            $out('rsce-eintrag-unvollstaendig', ...$verdict(2 === $exit && 'invalid_input' === ($json['code'] ?? null) && scope() === $scope, 'Eintrag ohne eines seiner Felder abgelehnt (Exit 2), Daten unverändert (CHECKSUM TABLE)', "Exit $exit ".json_encode($json)));
        } else {
            foreach (['rsce-liste', 'rsce-maxitems', 'rsce-eintrag-unvollstaendig'] as $operation) {
                $out($operation, '-', 'keine Liste');
            }
        }

        if (isset($dropping[$type])) {
            [$change, $paths, $expect] = $dropping[$type];
            $scope = scope();
            [$exit, $json] = $update($change, true);
            $sorted = $json['dropped'] ?? [];
            sort($sorted);
            sort($paths);
            $out('rsce-dropped-probelauf', ...$verdict(0 === $exit && $sorted === $paths && scope() === $scope, '--dry-run nennt '.implode(', ', $paths).' unter dropped, Daten unverändert (CHECKSUM TABLE)', "Exit $exit ".json_encode($json['dropped'] ?? $json)));
            [$exit, $json] = $update($change);
            $sorted = $json['dropped'] ?? [];
            sort($sorted);
            $out('rsce-dropped', ...$verdict(0 === $exit && $sorted === $paths && $hex($table, $copy) === $bytes($expect($ref)), 'gespeichert ohne '.implode(', ', $paths).' (Bytes gleich Referenz ohne diese Schlüssel, SQL); dropped wie im Probelauf', "Exit $exit ".json_encode($json['dropped'] ?? $json)));
        } else {
            $out('rsce-dropped-probelauf', '-', 'kein dependsOn');
            $out('rsce-dropped', '-', 'kein dependsOn');
        }

        // Weiter gesperrt: rohes rsce_data als Text und Typwechsel.
        foreach (['update-rsce-data' => ['rsce_data' => '{}'], 'typwechsel' => ['type' => 'tl_content' === $table ? 'text' : 'html']] as $operation => $locked) {
            $scope = scope();
            [$exit, $json] = console(['agent:record:update', $table, (string) $copy, $admin], $locked);
            $ok = 2 === $exit && 'invalid_input' === ($json['code'] ?? null) && scope() === $scope;
            $out($operation, $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 2 invalid_input, Daten unverändert (CHECKSUM TABLE); '.($json['error'] ?? '') : "Exit $exit ".json_encode($json));
        }

        [$exit, $json] = console(['agent:record:delete', $table, (string) $copy, $admin]);

        if (0 !== $exit) {
            $out('aufraeumen', 'fehler', "Kopie $copy bleibt stehen: ".json_encode($json));
        }
    }
}

function autoIncrement(string $table): string
{
    return (string) (sql("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'")[0][0] ?? '');
}

function gatewayMatrix(): void
{
    $T = 'tl_nc_gateway';
    $id = (int) (sql("SELECT MIN(id) FROM $T")[0][0] ?? 0);

    if (0 === $id) {
        row($T, '-', 'testdaten', 'it-admin', 'fehler', 'kein Gateway in der Instanz');

        return;
    }

    $raw = fullRow($T, $id, ['title', 'type']);
    [$exit, $json] = console(['agent:record:get', $T, (string) $id, '--operator=it-admin']);
    $ok = 0 === $exit && ($json['record']['title'] ?? null) === $raw['title'] && ($json['record']['type'] ?? null) === $raw['type'];
    row($T, $raw['type'], 'lesen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'title und type gleich SQL; Lesen bleibt erlaubt' : "Exit $exit ".json_encode($json));

    $all = [
        'create' => [['agent:record:create', $T], ['title' => 'x', 'type' => 'mailer']],
        'update' => [['agent:record:update', $T, (string) $id], ['title' => 'x']],
        'update-dry-run' => [['agent:record:update', $T, (string) $id, '--dry-run'], ['title' => 'x']],
        'loeschen' => [['agent:record:delete', $T, (string) $id], null],
        'sichtbarkeit' => [['agent:record:visibility', $T, (string) $id, '--hide'], null],
        'verschieben' => [['agent:record:move', $T, (string) $id, '--before='.$id], null],
    ];

    foreach (['it-admin' => array_keys($all), 'it-editor' => ['update', 'loeschen'], 'it-norights' => ['update', 'loeschen']] as $role => $operations) {
        foreach ($operations as $operation) {
            [$args, $stdin] = $all[$operation];
            [$scope, $increment] = [scope(), autoIncrement($T)];
            [$exit, $json] = console([...$args, '--operator='.$role], $stdin);
            $ok = 3 === $exit && 'denied' === ($json['code'] ?? null) && str_contains((string) ($json['error'] ?? ''), 'read-only') && scope() === $scope && autoIncrement($T) === $increment;
            row($T, $raw['type'], $operation, $role, $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 3 denied (read-only, eigene Schreibsperre); CHECKSUM TABLE aller Matrix-Tabellen und AUTO_INCREMENT unverändert' : "Exit $exit ".json_encode($json));
        }
    }
}

/**
 * Benachrichtigung, Nachrichten und Sprachen mit allen Spalten.
 *
 * @return list<list<list<string>>>
 */
function ncChain(int $id): array
{
    return [
        sql("SELECT * FROM tl_nc_notification WHERE id = $id"),
        sql("SELECT * FROM tl_nc_message WHERE pid = $id ORDER BY id"),
        sql("SELECT l.* FROM tl_nc_language l JOIN tl_nc_message m ON l.pid = m.id WHERE m.pid = $id ORDER BY l.id"),
    ];
}

/**
 * Wert einer Spalte per SQL setzen, Probe laufen lassen, byteweise zurückstellen.
 */
function tampered(string $table, string $column, int $row, string $value, callable $probe): mixed
{
    $hex = (string) sql("SELECT HEX(CAST(`$column` AS CHAR)) FROM $table WHERE id = $row")[0][0];
    sql("UPDATE $table SET `$column` = $value WHERE id = $row");

    try {
        return $probe();
    } finally {
        sql("UPDATE $table SET `$column` = CONVERT(UNHEX('$hex') USING utf8mb4) WHERE id = $row");
    }
}

function ncMatrix(): void
{
    $N = 'tl_nc_notification';
    $find = static fn (string $suffix): int => (int) (sql("SELECT id FROM $N WHERE title = 'Booking Test $suffix'")[0][0] ?? 0);
    [$form, $advancement] = [$find('Formular'), $find('Nachrücken')];
    $eventB = (int) (sql("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'")[0][0] ?? 0);
    $formRecord = (int) (sql("SELECT id FROM tl_form WHERE nc_notification = $form")[0][0] ?? 0);

    if (0 === $form || 0 === $advancement || 0 === $eventB || 0 === $formRecord) {
        row($N, '-', 'testdaten', 'it-admin', 'fehler', 'Booking-Testdaten (Formular, Nachrück-Benachrichtigung, Termin B) fehlen');

        return;
    }

    $type = (string) sql("SELECT type FROM $N WHERE id = $form")[0][0];
    $advancementType = (string) sql("SELECT type FROM $N WHERE id = $advancement")[0][0];
    $message = (int) sql("SELECT id FROM tl_nc_message WHERE pid = $form ORDER BY id LIMIT 1")[0][0];
    $language = (int) sql("SELECT id FROM tl_nc_language WHERE pid = $message ORDER BY id LIMIT 1")[0][0];
    $messages = (int) sql("SELECT COUNT(*) FROM tl_nc_message WHERE pid = $form")[0][0];
    $languages = (int) sql("SELECT COUNT(*) FROM tl_nc_language l JOIN tl_nc_message m ON l.pid = m.id WHERE m.pid = $form")[0][0];
    $admin = '--operator=it-admin';
    $scopeStart = scope();
    [$queue, $mailpit] = [queueCount(), mails()];

    $usagesOf = static function (array $json): array {
        $usages = array_map(static fn (array $u): array => [$u['table'], (int) $u['id'], $u['field']], $json['usages'] ?? []);
        sort($usages);

        return $usages;
    };
    $referrers = static function (int $id): array {
        $rows = array_map(static fn (array $r): array => [$r[0], (int) $r[1], $r[2]], sql("SELECT 'tl_form', id, 'nc_notification' FROM tl_form WHERE nc_notification = $id
            UNION ALL SELECT 'tl_module', id, 'nc_notification' FROM tl_module WHERE nc_notification = $id
            UNION ALL SELECT 'tl_module', id, 'nc_activation_notification' FROM tl_module WHERE nc_activation_notification = $id
            UNION ALL SELECT 'tl_calendar_events', id, 'reg_waitingListAdvancementNotification' FROM tl_calendar_events WHERE reg_waitingListAdvancementNotification = $id"));
        sort($rows);

        return $rows;
    };
    $codes = static fn (array $json): array => array_column($json['findings'] ?? [], 'code');

    // nc:show (Admin): Verwender gleich SQL, Tokens, Kette.
    [$exit, $json] = console(['agent:nc:show', (string) $form, $admin]);
    $ok = 0 === $exit && [] !== $referrers($form) && $usagesOf($json) === $referrers($form) && in_array('form_email', $json['tokens']['email'] ?? [], true) && count($json['messages'] ?? []) === $messages;
    row($N, $type, 'nc-show', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "Verwender gleich SQL (tl_form $formRecord), Token form_email für Empfänger, $messages Nachricht(en)" : "Exit $exit ".json_encode($json));

    [$exit, $json] = console(['agent:nc:show', (string) $advancement, $admin]);
    $ok = 0 === $exit && [['tl_calendar_events', $eventB, 'reg_waitingListAdvancementNotification']] === $usagesOf($json) && $usagesOf($json) === $referrers($advancement);
    row($N, $advancementType, 'nc-show', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "Verwender gleich SQL (Termin B, tl_calendar_events $eventB)" : "Exit $exit ".json_encode($json));

    // nc:check (Admin): sauber, mit ausgeblendeter Nachricht und mit unbekanntem Token (Zustand per SQL, danach zurück).
    [$exit, $json] = console(['agent:nc:check', (string) $form, $admin]);
    row($N, $type, 'nc-check', 'it-admin', 0 === $exit && [] === ($json['findings'] ?? null) ? 'ok' : 'fehler', 0 === $exit && [] === ($json['findings'] ?? null) ? 'keine Befunde bei der unveränderten Testbenachrichtigung; Exit 0' : "Exit $exit ".json_encode($json));

    [$exit, $json] = console(['agent:nc:check', $admin]);
    row($N, '-', 'nc-check', 'it-admin', 0 === $exit && is_array($json['findings'] ?? null) ? 'ok' : 'fehler', 0 === $exit && is_array($json['findings'] ?? null) ? 'alle Benachrichtigungen, '.count($json['findings']).' Befund(e), Exit 0 auch mit Befunden' : "Exit $exit ".json_encode($json));

    [$hidden, $hiddenSql] = tampered('tl_nc_message', 'published', $message, '0', static function () use ($form, $admin, $message): array {
        [$exit, $json] = console(['agent:nc:check', (string) $form, $admin]);

        return [[$exit, array_column($json['findings'] ?? [], 'code')], sql("SELECT published FROM tl_nc_message WHERE id = $message")[0][0] ?? null];
    });
    $ok = [0, ['message_unpublished', 'no_active_message']] === $hidden && '0' === $hiddenSql;
    row($N, $type, 'nc-check-ausgeblendet', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Nachricht per SQL ausgeblendet (published 0): message_unpublished und no_active_message; danach zurückgestellt' : 'Exit '.$hidden[0].' '.json_encode($hidden[1]).' published='.json_encode($hiddenSql));

    [$unknown, $found] = tampered('tl_nc_language', 'email_text', $language, "'Danke ##form_emial## ##foo##.'", static function () use ($form, $admin): array {
        [$exit, $json] = console(['agent:nc:check', (string) $form, $admin]);

        return [$exit, array_map(static fn (array $f): array => [$f['code'], $f['token'] ?? ''], $json['findings'] ?? [])];
    });
    $ok = 0 === $unknown && [['unknown_token', 'form_emial'], ['unknown_token', 'foo']] === $found;
    row($N, $type, 'nc-check-token', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Tippfehler ##form_emial## und ##foo## im Text (per SQL gesetzt): unknown_token; danach zurückgestellt' : "Exit $unknown ".json_encode($found));

    // Ohne Modul nc_notifications: nc:show, nc:check und Löschen verweigert (Rechtebeleg aus der Datenbank), nichts verändert.
    foreach (['it-editor' => 'h.lewis', 'it-norights' => 'agent-norights'] as $role => $user) {
        $missing = !in_array('nc_notifications', userRights($user, 'modules') ?? ['nc_notifications'], true);

        foreach ([['nc-show', ['agent:nc:show', (string) $form]], ['nc-check', ['agent:nc:check']]] as [$operation, $args]) {
            $before = scope();
            [$exit, $json] = console([...$args, '--operator='.$role]);
            $ok = 3 === $exit && 'denied' === ($json['code'] ?? null) && $missing && str_contains((string) ($json['error'] ?? ''), 'nc_notifications') && scope() === $before;
            row($N, $type, $operation, $role, $ok ? 'verweigert' : 'fehler', $ok ? 'Exit 3; Modul nc_notifications fehlt in den Rechten (Datenbank, Benutzer und Gruppen); Daten unverändert' : "Exit $exit ".json_encode($json), $ok);
        }

        $before = [scope(), ncChain($form)];
        $proof = tableDenied($user, $N, 'delete');
        [$exit, $json] = console(['agent:record:delete', $N, (string) $form, '--operator='.$role]);
        $ok = 3 === $exit && null !== $proof && [scope(), ncChain($form)] === $before;
        row($N, $type, 'loeschen', $role, $ok ? 'verweigert' : 'fehler', $ok ? "Exit 3 vor dem Löschschutz (Rechte zuerst); $proof; Benachrichtigung samt Kette unverändert" : "Exit $exit ".json_encode($json).' Beleg: '.($proof ?? 'keiner'), $ok);
    }

    // Redakteur mit Modul (und in 5.7 dem Löschrecht): Details nur aus Tabellen, die er sehen darf; der Löschschutz zählt ungefiltert.
    $grants = ['modules' => 'nc_notifications'];

    if ([] !== sql("SHOW COLUMNS FROM tl_user LIKE 'cud'")) {
        $grants['cud'] = 'tl_nc_notification::delete';
    }

    $userSum = md5(serialize(sql('CHECKSUM TABLE tl_user')));
    $saved = [];

    foreach ($grants as $column => $value) {
        $saved[$column] = (string) (sql("SELECT HEX(`$column`) FROM tl_user WHERE username = 'h.lewis'")[0][0] ?? '');
        $list = preg_match('/^([0-9A-F]{2})+$/', $saved[$column]) ? (@unserialize((string) hex2bin($saved[$column]), ['allowed_classes' => false]) ?: []) : [];
        sql("UPDATE tl_user SET `$column` = UNHEX('".bin2hex(serialize([...$list, $value]))."') WHERE username = 'h.lewis'");
    }

    try {
        $modules = userRights('h.lewis', 'modules') ?? [];
        $formHidden = !in_array('form', $modules, true);
        $calendarShown = in_array('calendar', $modules, true);

        [$exit, $json] = console(['agent:nc:show', (string) $form, '--operator=it-editor']);
        $ok = 0 === $exit && $formHidden && [] === ($json['usages'] ?? null) && ['tl_form' => 1] === ($json['counts'] ?? null) && !in_array('form_email', $json['tokens']['email'] ?? [], true);
        row($N, $type, 'nc-show-modul', 'it-editor', $ok ? 'ok' : 'fehler', $ok ? 'Modul form fehlt in den Rechten (Datenbank): Formular nur als Anzahl (tl_form 1), keine Feldnamen des Formulars unter den Tokens' : "Exit $exit ".json_encode($json));

        [$exit, $json] = console(['agent:nc:show', (string) $advancement, '--operator=it-editor']);
        $ok = 0 === $exit && $calendarShown && [['tl_calendar_events', $eventB, 'reg_waitingListAdvancementNotification']] === $usagesOf($json);
        row($N, $advancementType, 'nc-show-modul', 'it-editor', $ok ? 'ok' : 'fehler', $ok ? "Modul calendar in den Rechten (Datenbank): Termin B (id $eventB) im Detail" : "Exit $exit ".json_encode($json));

        $before = [scope(), ncChain($form)];
        [$exit, $json] = console(['agent:record:delete', $N, (string) $form, '--operator=it-editor']);
        $ok = 4 === $exit && 'conflict' === ($json['code'] ?? null) && ['tl_form' => '1'] === ($json['fields'] ?? null) && [scope(), ncChain($form)] === $before;
        row($N, $type, 'loeschschutz', 'it-editor', $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 4 conflict, Verweis tl_form 1 (SQL), obwohl der Redakteur Formulare nicht sehen darf; Daten unverändert' : "Exit $exit ".json_encode($json));
    } finally {
        foreach ($saved as $column => $hex) {
            sql("UPDATE tl_user SET `$column` = UNHEX('$hex') WHERE username = 'h.lewis'");
        }
    }

    if (md5(serialize(sql('CHECKSUM TABLE tl_user'))) !== $userSum) {
        row('tl_user', '-', 'aufraeumen', 'it-editor', 'fehler', 'Rechte des Redakteurs nicht byteweise zurückgestellt');
    }

    // Löschschutz (Admin): Exit 4 ohne --force (auch im Probelauf), mit --force gelöscht, hängender Verweis, undo.
    $referrer = ['tl_form' => (string) count(array_filter($referrers($form), static fn (array $r): bool => 'tl_form' === $r[0]))];
    $chain = ncChain($form);
    $before = scope();

    foreach ([[], ['--dry-run']] as $extra) {
        [$exit, $json] = console(['agent:record:delete', $N, (string) $form, $admin, ...$extra]);
        $ok = 4 === $exit && 'conflict' === ($json['code'] ?? null) && $referrer === ($json['fields'] ?? null) && str_contains((string) ($json['error'] ?? ''), 'agent:nc:show '.$form) && scope() === $before && ncChain($form) === $chain;
        row($N, $type, [] === $extra ? 'loeschschutz' : 'loeschschutz-dry-run', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 4 conflict, Verwender gleich SQL (tl_form '.$referrer['tl_form'].'), Hinweis auf agent:nc:show; Daten unverändert (CHECKSUM TABLE)' : "Exit $exit ".json_encode($json));
    }

    [$exit, $json] = console(['agent:record:delete', $N, (string) $form, '--force', $admin]);
    $undoId = $json['undo_id'] ?? null;
    $ok = 0 === $exit && true === ($json['deleted'] ?? null) && ['tl_nc_message' => $messages, 'tl_nc_language' => $languages] === ($json['cascade'] ?? null)
        && '0' === sql("SELECT COUNT(*) FROM $N WHERE id = $form")[0][0] && (string) $form === sql("SELECT nc_notification FROM tl_form WHERE id = $formRecord")[0][0];
    row($N, $type, 'loeschen-force', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "gelöscht trotz Verwender; Kaskade $messages Nachricht(en), $languages Sprache(n) gleich SQL; tl_form $formRecord verweist noch (hängender Verweis)" : "Exit $exit ".json_encode($json));

    if (0 === $exit && null !== $undoId) {
        [$exitCheck, $check] = console(['agent:nc:check', $admin]);
        $dangling = array_filter($check['findings'] ?? [], static fn (array $f): bool => 'dangling_reference' === $f['code'] && 'tl_form' === ($f['table'] ?? null) && $formRecord === (int) ($f['id'] ?? 0) && $form === (int) ($f['notification'] ?? 0));
        row($N, $type, 'nc-check-haengend', 'it-admin', 0 === $exitCheck && 1 === count($dangling) ? 'ok' : 'fehler', 0 === $exitCheck && 1 === count($dangling) ? "dangling_reference tl_form $formRecord → Benachrichtigung $form" : "Exit $exitCheck ".json_encode($check));

        [$exit, $undo] = console(['agent:undo', (string) $undoId, $admin]);
        [, $check] = console(['agent:nc:check', $admin]);
        $ok = 0 === $exit && ncChain($form) === $chain && [] === array_filter($codes($check), static fn (string $code): bool => 'dangling_reference' === $code);
        row($N, $type, 'undo-force', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Benachrichtigung, Nachricht(en) und Sprache(n) mit allen Spalten wiederhergestellt (SQL), hängender Verweis verschwunden' : "Exit $exit ".json_encode($undo));
    }

    // Kein Pflegeschritt hat eine Mail ausgelöst; alles wie vor den NC-Zeilen.
    $same = mails() === $mailpit && queueCount() === $queue;
    row($N, '-', 'keine-mail', 'it-admin', $same ? 'ok' : 'fehler', $same ? "Mailpit $mailpit und tl_message_queue $queue unverändert nach allen Zeilen" : 'Mailpit oder tl_message_queue verändert');
    row($N, '-', 'zustand', 'it-admin', scope() === $scopeStart ? 'ok' : 'fehler', scope() === $scopeStart ? 'CHECKSUM TABLE aller Matrix-Tabellen wie vor den NC-Zeilen' : 'Matrix-Tabellen nach den NC-Zeilen verändert');
}

if (wantedMatrix('tl_nc_gateway')) {
    fwrite(STDERR, "$version tl_nc_gateway\n");
    gatewayMatrix();
}

if (wantedMatrix('tl_nc_notification')) {
    fwrite(STDERR, "$version tl_nc_notification Benachrichtigungen\n");
    ncMatrix();
}

if (wantedMatrix('rsce')) {
    fwrite(STDERR, "$version RockSolid Custom Elements\n");
    rsceMatrix();
}

/*
 * Member Directory (MD1): Schutzregeln mit Nachweis aus der Datenbank (CHECKSUM TABLE unverändert bei jeder Ablehnung,
 * Dateien unverändert beim Löschschutz). Nur Probeläufe und Ablehnungen; nichts bleibt geändert.
 */
function mdMatrix(): void
{
    global $dir;

    $id = static fn (string $email): string => (string) (sql("SELECT id FROM tl_member WHERE email = '$email'")[0][0] ?? '');
    [$erika, $max, $lena] = [$id('erika.beispiel@example.test'), $id('max.muster@example.test'), $id('lena.antrag@example.test')];

    if ('' === $erika || '' === $lena) {
        row('tl_member', 'member-directory', 'testdaten', 'it-admin', 'fehler', 'MD-Testdaten fehlen (tests/live/md-testdaten.sh)');

        return;
    }

    $watched = 'CHECKSUM TABLE tl_member, tl_member_location, tl_newsletter_recipients, tl_files, tl_undo, tl_version';
    $sum = static fn (): string => json_encode(sql($watched));
    $folder = $dir.'/files/member-directory/'.$erika;
    $files = static fn (): string => implode(',', array_map(static fn (string $f): string => basename($f).':'.hash_file('sha256', $f), glob($folder.'/*') ?: []));
    $location = (string) (sql("SELECT id FROM tl_member_location WHERE pid = $erika ORDER BY id LIMIT 1")[0][0] ?? '');

    $cases = [
        // [Typ, Operation, Befehl, Nutzlast, erwarteter Exit, erwarteter Code, Status, Nachweis]
        ['member-directory', 'veroeffentlichen-ohne-option', ['agent:record:update', 'tl_member', $max], ['dirPublish' => true], 2, 'invalid_input', 'gesperrt', 'Exit 2 needs --publish'],
        ['member-directory', 'veroeffentlichen-schreibweise', ['agent:record:update', 'tl_member', $max], '{"dirPublish":1.0}', 2, 'invalid_input', 'gesperrt', 'Exit 2 true or false (1.0, " 1", "&#49;" wären als 1 gespeichert)'],
        ['member-directory', 'login-ohne-option', ['agent:record:update', 'tl_member', $max], ['login' => true], 2, 'invalid_input', 'gesperrt', 'Exit 2 needs --publish'],
        ['member-directory', 'veroeffentlichen-mit-option', ['agent:record:update', 'tl_member', $max, '--dry-run', '--publish'], ['dirPublish' => true], 0, null, 'ok', 'Probelauf mit --publish, changed dirPublish'],
        ['member-directory', 'zuruecknehmen', ['agent:record:update', 'tl_member', $erika, '--dry-run'], ['dirPublish' => false], 0, null, 'ok', 'Probelauf ohne Option'],
        ['antrag', 'update', ['agent:record:update', 'tl_member', $lena, '--dry-run'], ['city' => 'Graz'], 3, 'denied', 'gesperrt', 'Exit 3, Sperre des Bundles unter do=member'],
        ['antrag', 'loeschen', ['agent:record:delete', 'tl_member', $lena, '--dry-run'], null, 3, 'denied', 'gesperrt', 'Exit 3'],
        ['antrag', 'standort-anlegen', ['agent:record:create', 'tl_member_location', '--into='.$lena, '--dry-run'], ['label' => 'x', 'city' => 'Graz', 'country' => 'AT', 'published' => false], 3, 'denied', 'gesperrt', 'Exit 3'],
        ['member-directory', 'loeschen-ohne-force', ['agent:record:delete', 'tl_member', $erika], null, 4, 'conflict', 'gesperrt', 'Exit 4 mit Dateien, Bytes, Abos; Dateien unverändert'],
        ['member-directory', 'loeschen-probelauf-force', ['agent:record:delete', 'tl_member', $erika, '--dry-run', '--force'], null, 0, null, 'ok', 'files_lost und newsletter_lost gemeldet, nichts gelöscht'],
        ['standort', 'anlegen-ohne-option', ['agent:record:create', 'tl_member_location', '--into='.$erika, '--dry-run'], ['label' => 'x', 'city' => 'Wels', 'country' => 'AT'], 2, 'invalid_input', 'gesperrt', 'Exit 2: published hat den Standard 1'],
        ['standort', 'verschieben-anderes-mitglied', ['agent:record:move', 'tl_member_location', $location, '--into='.$max], null, 2, 'invalid_input', 'gesperrt', 'Exit 2 needs --publish'],
    ];

    // E-Mail-Wechsel auf eine abonnierte Adresse: Abo der Testadresse vorübergehend anlegen.
    $channel = (string) (sql('SELECT MIN(id) FROM tl_newsletter_channel')[0][0] ?? '');
    $cases[] = ['newsletter', 'email-auf-abonnierte-adresse', ['agent:record:update', 'tl_member', $erika], ['email' => 'acli-md-andere@example.test'], 4, 'conflict', 'gesperrt', 'Exit 4 newsletter (deleted), Abos unverändert'];
    sql("INSERT INTO tl_newsletter_recipients (pid, tstamp, email, active) VALUES ($channel, UNIX_TIMESTAMP(), 'acli-md-andere@example.test', 1)");

    try {
        foreach ($cases as [$type, $operation, $args, $stdin, $wantExit, $wantCode, $status, $evidence]) {
            [$before, $filesBefore] = [$sum(), $files()];
            [$exit, $json] = console([...$args, '--operator=it-admin'], $stdin);
            $ok = $wantExit === $exit && (null === $wantCode || $wantCode === ($json['code'] ?? null)) && $sum() === $before && $files() === $filesBefore;

            if ('loeschen-probelauf-force' === $operation) {
                $ok = $ok && null !== ($json['files_lost'] ?? null) && 1 <= ($json['newsletter_lost'] ?? 0);
            }

            row(str_starts_with($args[0], 'agent:record:') ? $args[1] : 'tl_member', $type, $operation, 'it-admin', $ok ? $status : 'fehler', $ok ? $evidence.'; CHECKSUM TABLE und Dateien unverändert' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
        }
    } finally {
        sql("DELETE FROM tl_newsletter_recipients WHERE email = 'acli-md-andere@example.test'");
    }
}

/*
 * Templates lesen (T0): agent:template:list/get. Nur Admin-Operatoren; Redakteur und Benutzer ohne Rechte werden verweigert
 * (Beleg: tl_user.admin = 0). Prüfsummen gegen sha256sum im Container, Dateiliste gegen find.
 */
function templateMatrix(): void
{
    $T = 'templates';
    $admin = '--operator=it-admin';
    $verdict = static fn (bool $ok, string $good, string $bad): array => [$ok ? 'ok' : 'fehler', $ok ? $good : $bad];

    [$exit, $json] = console(['agent:template:list', $admin]);
    $listed = array_column($json['templates'] ?? [], 'path');
    $found = array_values(array_filter(explode("\n", disk('find templates -type f \\( -name "*.html5" -o -name "*.html.twig" \\) | LC_ALL=C sort'))));
    $sums = [];

    foreach (array_slice($json['templates'] ?? [], 0, 5) as $entry) {
        $sums[] = sha($entry['path']) === $entry['sha256'];
    }

    row($T, '-', 'list', 'it-admin', ...$verdict(0 === $exit && [] !== $listed && $listed === $found && [] === array_filter($sums, static fn (bool $ok): bool => !$ok) && false === ($json['writeSwitch']['enabled'] ?? null), count($listed).' Datei(en) gleich find, sha256 der ersten '.count($sums).' gleich sha256sum, Schalter aus', "Exit $exit, ".count($listed).' statt '.count($found)));

    $path = 'templates/mod_article.html.twig';
    [$exit, $json] = console(['agent:template:get', $path, '--with-core', $admin]);
    $core = $json['core']['path'] ?? '';
    $ok = 0 === $exit && sha($path) === ($json['sha256'] ?? '') && true === ($json['overridesCore'] ?? null) && '' !== $core && sha($core) === ($json['core']['sha256'] ?? '');
    row($T, '-', 'get', 'it-admin', ...$verdict($ok, "$path: sha256 gleich sha256sum, Kern-Vorlage $core mit gleichem sha256", "Exit $exit ".json_encode($json['error'] ?? $json['core'] ?? [])));

    foreach (['it-editor' => 'h.lewis', 'it-norights' => 'agent-norights'] as $role => $user) {
        $isAdmin = sql("SELECT admin FROM tl_user WHERE username = '$user'")[0][0] ?? '?';

        foreach (['list' => ['agent:template:list'], 'get' => ['agent:template:get', $path]] as $operation => $command) {
            [$exit, $json] = console([...$command, '--operator='.$role]);
            [$status, $evidence] = status($exit, $json);
            $proven = 'verweigert' === $status && '0' === $isAdmin && !isset($json['content']);
            row($T, '-', $operation, $role, $proven ? 'verweigert' : 'fehler', $proven ? "Exit 3; tl_user.admin = 0 ($user); kein Inhalt ausgegeben" : "Exit $exit $evidence", $proven);
        }
    }

    foreach (['templates/../composer.json' => 'pfad-aussen', 'files/x.html5' => 'pfad-files', 'templates/rsce_acli_simple_config.php' => 'endung'] as $input => $operation) {
        [$exit, $json] = console(['agent:template:get', $input, $admin]);
        $ok = 2 === $exit && 'invalid_input' === ($json['code'] ?? null) && !isset($json['content']);
        row($T, '-', 'get-'.$operation, 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? "$input: Exit 2 invalid_input, kein Inhalt ausgegeben" : "Exit $exit ".json_encode($json));
    }
}

/*
 * Eigene Bundles: Grenzen als Matrixzeilen. Jede Zeile belegt den
 * gemessenen Ist-Zustand unabhängig vom Befehl (SQL, CHECKSUM TABLE, HTTP mit Contao-Cache, Nominatim-Attrappe) und stellt
 * ihren Ausgangszustand selbst wieder her. E2 hat Regex-Sperre, Warnungen (emptied_fields, contao_messages), Invalidierung
 * der Karten und den leeren Schlüssel-Wert-Assistenten nachgezogen; die Zeilen belegen den neuen Stand.
 */
function eigeneMatrix(): void
{
    $admin = '--operator=it-admin';
    $id = static fn (string $query): string => (string) (sql($query)[0][0] ?? '');
    [$k1, $l1, $t1, $page] = [$id("SELECT id FROM tl_autolink WHERE pid = 0 AND tag = 'Acliwort'"), $id("SELECT id FROM tl_maplibre_location WHERE title = 'Acli Standort Eins'"), $id("SELECT id FROM tl_event_tags WHERE title = 'Acli Tag Eins'"), 'eigene-test-a.html'];

    if ('' === $k1 || '' === $l1 || '' === $t1) {
        row('tl_autolink', 'eigene-bundles', 'testdaten', 'it-admin', 'fehler', 'Testdaten fehlen (tests/live/eigene-testdaten.sh)');

        return;
    }

    $sum = static fn (): string => json_encode(sql('CHECKSUM TABLE tl_autolink, tl_maplibre_location, tl_event_tags, tl_content, tl_calendar_events, tl_module, tl_version, tl_undo'));
    $cache = static function (string $path): array {
        global $dir;
        [, $out] = run(['curl', '-sk', '-D', '-', 'https://'.basename($dir).'.ddev.site/'.$path]);
        [$head, $body] = explode("\r\n\r\n", $out, 2) + ['', ''];

        return [preg_match('/contao-cache: (\S+)/i', $head, $m) ? $m[1] : '-', $body];
    };

    // Wurzel: Baum (mode 5) ohne rootPaste; das Backend bietet dort kein Einfügen an (DC_Table: Einfügen-Knopf nur mit rootPaste).
    $sorting = dcaOf('tl_autolink')['list']['sorting'] ?? [];
    $max = $id('SELECT MAX(id) FROM tl_autolink');
    $before = $sum();
    [$exit, $json] = console(['agent:record:create', 'tl_autolink', $admin], ['tag' => 'acli-wurzel', 'type' => 'none']);
    // Ab autolink 0.5.4 rootPaste: Anlegen auf der Wurzel wie im Backend erlaubt; die Zeile wird wieder gelöscht.
    if ($sorting['rootPaste'] ?? false) {
        $new = (int) ($json['id'] ?? 0);
        $ok = 0 === $exit && 'acli-wurzel' === (sql("SELECT tag FROM tl_autolink WHERE id = $new")[0][0] ?? null);
        0 === $exit && console(['agent:record:delete', 'tl_autolink', (string) $new, $admin]);
        $ok = $ok && [] === sql("SELECT id FROM tl_autolink WHERE id = $new");
        row('tl_autolink', 'wurzel', 'create', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Exit 0 auf der Wurzel (rootPaste wie im Backend, autolink ab 0.5.4); Zeile danach gelöscht' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
    } else {
        $ok = 3 === $exit && 5 === (int) ($sorting['mode'] ?? 0) && $id('SELECT MAX(id) FROM tl_autolink') === $max && $sum() === $before;
        row('tl_autolink', 'wurzel', 'create', 'it-admin', $ok ? 'grenze' : 'fehler', $ok ? 'Exit 3, keine Zeile: mode 5 ohne rootPaste, auch das Backend legt auf der Wurzel nicht an (nur unter einem Begriff)' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    // Regex (E2): ungültiges Muster Exit 2 am Feld tag (im Frontend verlöre sonst jede Seite ihren Text, Messung E1), gültiges
    // nur mit --force (ReDoS nicht erkennbar); nichts geändert.
    $before = $sum();
    $stored = sql("SELECT regex, tag FROM tl_autolink WHERE id = $k1")[0] ?? ['', 'Acliwort'];

    try {
        [$exit, $json] = console(['agent:record:update', 'tl_autolink', $k1, $admin], ['regex' => true, 'tag' => 'Acli(wort']);
        [$exit2, $json2] = console(['agent:record:update', 'tl_autolink', $k1, $admin], ['regex' => true, 'tag' => 'Acli(wort)']);
    } finally {
        // Fällt die Sperre, stünde der Begriff sonst kaputt da und die folgenden Seitenzeilen liefen gegen leere Seiten.
        if ($stored !== (sql("SELECT regex, tag FROM tl_autolink WHERE id = $k1")[0] ?? null)) {
            sql(sprintf("UPDATE tl_autolink SET regex = '%s', tag = '%s' WHERE id = %d", addslashes($stored[0]), addslashes($stored[1]), $k1));
        }
    }

    // Bis autolink 0.5.3 meldet die Bridge das Muster, ab 0.5.4 das Bundle selbst (an tag und regex); Exit 2 bleibt.
    $rejected = ['tag' => 'invalid regular expression'] === ($json['fields'] ?? null) || ('validation' === ($json['code'] ?? null) && '' !== ($json['fields']['tag'] ?? ''));
    $ok = 2 === $exit && $rejected && 3 === $exit2 && ['tag' => 'needs --force'] === ($json2['fields'] ?? null) && $sum() === $before;
    row('tl_autolink', 'regex', 'update-ungueltig', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'tag „Acli(wort“, regex an: Exit 2 validation (kompiliert nicht); „Acli(wort)“ ohne --force Exit 3; CHECKSUM unverändert' : "Exit $exit/$exit2 ".json_encode([$json, $json2], JSON_UNESCAPED_UNICODE));

    // Icon-Auswahl: unbekannter Schlüssel wird vom Widget zu '' (Backend gleich); seit E2 als warnings.emptied_fields gemeldet.
    $before = $sum();
    [$exit, $json] = console(['agent:record:update', 'tl_maplibre_location', $l1, '--dry-run', $admin], ['icon' => 'acli-unbekannt']);
    $ok = 0 === $exit && '' === ($json['values']['icon'] ?? null) && ['emptied_fields' => ['icon']] === ($json['warnings'] ?? null) && $sum() === $before;
    row('tl_maplibre_location', '-', 'icon-unbekannt', 'it-admin', $ok ? 'grenze' : 'fehler', $ok ? 'Exit 0, values.icon „“, warnings.emptied_fields [icon]: maplibreIconPicker leert unbekannte Schlüssel ohne Fehler (Backend gleich)' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    // Leerer Schlüssel-Wert-Assistent (Karte ohne Kategoriefarben): get --palette liefert null, der Rundlauf speichert (E2).
    $map = $id("SELECT id FROM tl_content WHERE type = 'maplibre_map' AND maplibre_category_colors IS NULL ORDER BY id LIMIT 1");
    [, $got] = console(['agent:record:get', 'tl_content', $map, '--palette', $admin]);
    $before = $sum();
    [$exit, $json] = console(['agent:record:update', 'tl_content', $map, '--dry-run', $admin], $got['record'] ?? []);
    $ok = '' !== $map && \array_key_exists('maplibre_category_colors', $got['record'] ?? []) && null === $got['record']['maplibre_category_colors'] && 0 === $exit && $sum() === $before;
    row('tl_content', 'maplibre_map', 'rundlauf-leere-liste', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "Karte $map: maplibre_category_colors null aus get --palette, Probelauf Exit 0 (vorher Exit 1 TypeError)" : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    // Löschen verwendeter Datensätze: Verweise bleiben als Waisen (Backend gleich), kein Kaskadenhinweis.
    foreach ([
        ['tl_maplibre_location', $l1, "SELECT COUNT(*) FROM tl_content WHERE type = 'maplibre_map' AND maplibre_locations LIKE '%\"$l1\"%'", 'tl_content.maplibre_locations'],
        ['tl_event_tags', $t1, "SELECT (SELECT COUNT(*) FROM tl_calendar_events WHERE event_tags LIKE '%\"$t1\"%') + (SELECT COUNT(*) FROM tl_module WHERE filter_event_tags LIKE '%\"$t1\"%')", 'tl_calendar_events.event_tags, tl_module.filter_event_tags'],
    ] as [$table, $record, $usage, $fields]) {
        $users = (int) $id($usage);
        $before = $sum();
        [$exit, $json] = console(['agent:record:delete', $table, $record, '--dry-run', $admin]);
        $ok = 0 === $exit && $users > 0 && [] === (array) ($json['cascade'] ?? null) && $sum() === $before;
        row($table, '-', 'loeschen-verwendet', 'it-admin', $ok ? 'grenze' : 'fehler', $ok ? "Probelauf Exit 0, cascade leer, $users Verweis(e) in $fields bleiben als Waise (Backend gleich, undo stellt her)" : "Exit $exit, Verweise $users ".json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    // Seitencache: die Bundles setzen keine Cache-Tags. autolink bleibt Grenze (keine Verwendertabelle); nach Standortänderungen
    // invalidiert die Bridge seit E2 alle Kartenelemente.
    foreach ([
        ['tl_autolink', $k1, 'cssID', ['', 'acli-matrix'], 'acli-matrix'],
        ['tl_maplibre_location', $l1, 'title', 'Acli Standort Eins Matrix', 'Acli Standort Eins Matrix'],
    ] as [$table, $record, $field, $value, $marker]) {
        [$exit, $json] = console(['agent:record:get', $table, $record, $admin]);
        $original = $json['record'][$field] ?? null;
        $cache($page);
        [$warm] = $cache($page);
        [$exit, $json] = console(['agent:record:update', $table, $record, $admin], [$field => $value]);
        [$after, $body] = $cache($page);
        console(['agent:record:update', $table, $record, $admin], [$field => $original]);
        run(['ddev', 'exec', 'contao-console', 'fos:httpcache:clear']);
        [, $fresh] = $cache($page);
        $ok = 0 === $exit && 'fresh' === $warm && 'fresh' === $after && !str_contains($body, $marker) && !str_contains($fresh, $marker);
        $invalidated = 0 === $exit && 'fresh' === $warm && str_contains($body, $marker);
        row($table, '-', 'seitencache', 'it-admin', $invalidated ? 'ok' : ($ok ? 'grenze' : 'fehler'), $invalidated ? "Seite $page zeigt die Änderung sofort" : ($ok ? "vorher fresh, nach update weiter fresh ohne „{$marker}“: keine Invalidierung (Bundle ohne Cache-Tags); zurückgesetzt, HTTP-Cache geleert" : "Exit $exit, vorher $warm, nachher $after"));
    }

    // Geocoding-Fehler: Attrappe liefert [] → gespeichert ohne Koordinaten wie im Backend, Exit 0 mit warnings.contao_messages (E2).
    $log = static fn (): int => (int) trim(run(['ddev', 'exec', 'sh', '-c', 'wc -l < var/acli-nominatim.log'])[1]);
    $lines = $log();
    [$exit, $json] = console(['agent:record:create', 'tl_maplibre_location', $admin], ['title' => 'Acli Matrix Geocoding', 'street' => 'Matrixweg acli-leer', 'city' => 'Linz', 'country' => 'AT', 'published' => false]);
    $new = (string) ($json['id'] ?? '');
    $coords = '' === $new ? '?' : implode('/', sql("SELECT latitude, longitude FROM tl_maplibre_location WHERE id = $new")[0] ?? ['?']);
    $ok = 0 === $exit && ['nominatim.openstreetmap.org' => 1] === (array) ($json['http_requests'] ?? null) && $log() === $lines + 1 && '/' === $coords && ['Geocoding fehlgeschlagen. Bitte Koordinaten manuell eintragen.'] === ($json['warnings']['contao_messages'] ?? null);
    row('tl_maplibre_location', '-', 'geocoding-fehler', 'it-admin', $ok ? 'grenze' : 'fehler', $ok ? 'Exit 0, http_requests nominatim 1 (Attrappe, Zeile im Protokoll), keine Koordinaten wie im Backend, warnings.contao_messages „Geocoding fehlgeschlagen …“' : "Exit $exit, Koordinaten $coords ".json_encode($json, JSON_UNESCAPED_UNICODE));

    if ('' !== $new) {
        console(['agent:record:delete', 'tl_maplibre_location', $new, $admin]);
    }
}

if ([] !== sql("SHOW TABLES LIKE 'tl_autolink'") && [] !== sql("SHOW TABLES LIKE 'tl_maplibre_location'") && (wantedMatrix('eigene'))) {
    fwrite(STDERR, "$version eigene Bundles\n");
    eigeneMatrix();
}

if ([] !== sql("SHOW TABLES LIKE 'tl_member_location'") && (wantedMatrix('member-directory'))) {
    mdMatrix();
}

if (wantedMatrix('templates')) {
    fwrite(STDERR, "$version Templates lesen\n");
    templateMatrix();
}

/*
 * Lücken bei verbreiteten Erweiterungen: numero2/contao-opengraph3 (og_properties) und terminal42/contao-leads, nur im
 * dritten Instanzpaar (acli-c53c/acli-c57c) mit tests/live/prod-testdaten.sh. Nachweise an der DB-Spalte (HEX) und mit
 * CHECKSUM TABLE; was eine Zeile ändert, stellt sie selbst zurück.
 */
function prodMatrix(): void
{
    $admin = '--operator=it-admin';
    $id = static fn (string $query): int => (int) (sql($query)[0][0] ?? 0);
    $hex = static fn (string $table, int $record): string => (string) (sql("SELECT IFNULL(HEX(og_properties), 'NULL') FROM $table WHERE id = $record")[0][0] ?? '');
    $records = [
        ['tl_page', 'og_properties (regular)', $id("SELECT id FROM tl_page WHERE alias = 'og-test'")],
        ['tl_page', 'og_properties (root)', $id("SELECT id FROM tl_page WHERE dns = 'og-root.test'")],
        ['tl_page', 'og_properties (rootfallback)', $id("SELECT id FROM tl_page WHERE dns = 'og-fallback.test'")],
        ['tl_news', 'og_properties', $id("SELECT id FROM tl_news WHERE alias = 'og-test-nachricht'")],
        ['tl_calendar_events', 'og_properties', $id("SELECT id FROM tl_calendar_events WHERE alias = 'og-test-termin'")],
        ['tl_faq', 'og_properties', $id("SELECT id FROM tl_faq WHERE alias = 'og-test-frage'")],
    ];
    $form = $id("SELECT id FROM tl_form WHERE alias = 'leads-test'");
    $lead = $id("SELECT MAX(id) FROM tl_lead WHERE form_id = $form");

    if (in_array(0, array_column($records, 2), true) || 0 === $lead) {
        row('tl_lead', '-', 'testdaten', 'it-admin', 'fehler', 'Testdaten fehlen (tests/live/prod-testdaten.sh)');

        return;
    }

    $og = preg_match('/^versions\s*:\s*\*?\s*v?(\S+)/m', run(['ddev', 'composer', 'show', 'numero2/contao-opengraph3'])[1], $m) ? $m[1] : '?';

    foreach ($records as [$table, $type, $record]) {
        $before = $hex($table, $record);
        [$exit, $json] = console(['agent:record:get', $table, (string) $record]);
        $read = $json['record']['og_properties'] ?? null;
        $list = 0 === $exit && is_array($read) && [] !== $read && [] === array_filter($read, static fn ($row): bool => !is_array($row) || ['property', 'value'] !== array_keys($row));
        row($table, $type, 'lesen', 'it-admin', $list ? 'ok' : 'fehler', $list ? count($read)." Zeilen als {property, value} (opengraph3 $og)" : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

        [$exit, $json] = console(['agent:record:update', $table, (string) $record, $admin], ['og_properties' => $read]);
        $ok = 0 === $exit && [] === ($json['changed'] ?? null) && $hex($table, $record) === $before;
        row($table, $type, 'rundlauf', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'get → update: Spalte byte-gleich (HEX), changed leer' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

        [$exit, $json] = console(['agent:record:update', $table, (string) $record, $admin], ['og_properties' => [['property' => 'og_acli_unbekannt', 'value' => 'x']]]);
        $ok = 2 === $exit && 'invalid_input' === ($json['code'] ?? null) && $hex($table, $record) === $before;
        row($table, $type, 'falsche-form', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'unbekannte Property: Exit 2 invalid_input, Spalte unverändert' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

        // 4.3.10: eine Datums-Property im Blob lässt das Widget beim Anzeigen specialchars() rufen (in Contao 5 entfernt).
        [$title, $tstamp] = sql("SELECT og_title, tstamp FROM $table WHERE id = $record")[0] ?? ['', '0'];
        [$exit, $json] = console(['agent:record:update', $table, (string) $record, $admin], ['og_title' => $title.' M']);
        $broken = 1 === $exit && str_contains((string) ($json['error'] ?? ''), 'specialchars()') && $hex($table, $record) === $before;
        $ok = 0 === $exit && ['og_title'] === ($json['changed'] ?? null) && $hex($table, $record) === $before;
        sql(sprintf("UPDATE %s SET og_title = '%s', tstamp = %d WHERE id = %d", $table, addslashes($title), (int) $tstamp, $record));
        row($table, $type, 'teil-update', 'it-admin', $ok ? 'ok' : ($broken ? 'grenze' : 'fehler'), $ok ? 'nur og_title: og_properties byte-gleich' : ($broken ? "opengraph3 $og mit Datums-Property im Blob: Widget ruft specialchars() (in Contao 5 entfernt), Exit 1, nichts gespeichert; Backend-Formular HTTP 500" : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE)));
    }

    // og_type-Wechsel, der gespeicherte Zeilen außerhalb des neuen Typs ließe: Konflikt.
    [$table, $type, $record] = $records[0];
    $state = static fn (): array => [$hex($table, $record), sql("SELECT og_type FROM $table WHERE id = $record")[0][0] ?? ''];
    $before = $state();
    [$exit, $json] = console(['agent:record:update', $table, (string) $record, $admin], ['og_type' => 'article']);
    $ok = 4 === $exit && ['og_properties' => 'outside_og_type'] === ($json['fields'] ?? null) && $state() === $before;
    row($table, $type, 'typwechsel', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'og_type website → article ohne og_properties: Exit 4 outside_og_type, Zeile unverändert' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    // Leads: Tabellen nur lesbar, Einsendungen geschwärzt, Uploads als Verwendung, Lead-Einstellungen nur mit --force.
    $leadSum = static fn (): string => md5(serialize([sql('CHECKSUM TABLE tl_lead, tl_lead_data, tl_lead_export'), sql("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'tl\\_lead%'")]));

    [$exit, $json] = console(['agent:record:get', 'tl_lead', (string) $lead]);
    $ok = 0 === $exit && $form === ($json['record']['form_id'] ?? null) && !array_key_exists('post_data', $json['record'] ?? []);
    row('tl_lead', '-', 'lesen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'main_id, form_id, member_id lesbar; post_data verborgen' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    [$exit, $json] = console(['agent:record:list', 'tl_lead_data', '--where=pid='.$lead, '--fields=main_id,value,label']);
    $names = array_column(sql("SELECT id, name FROM tl_form_field WHERE pid = $form"), 1, 0);
    $by = [];

    foreach ($json['rows'] ?? [] as $entry) {
        $by[$names[$entry['main_id']] ?? '?'] = $entry['value'];
    }

    $ok = 0 === $exit && ['[redacted]', '[redacted]', 'Erika Test'] === [$by['passwort'] ?? null, $by['apiToken'] ?? null, $by['name'] ?? null];
    row('tl_lead_data', '-', 'schwaerzung', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Passwortfeld (Typ password) und apiToken: value und label [redacted]; übrige Felder lesbar, auch Freitext (Grenze)' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    $sum = $leadSum();
    [$exit, $json] = console(['agent:record:list', 'tl_lead_data', '--where=value=Erika Test']);
    $ok = 3 === $exit && $leadSum() === $sum;
    row('tl_lead_data', '-', 'filter-value', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'Filter auf value: Exit 3 (verriete geschwärzte Werte)' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    foreach (['tl_lead' => $lead, 'tl_lead_data' => $id("SELECT MIN(id) FROM tl_lead_data WHERE pid = $lead"), 'tl_lead_export' => 1] as $T => $record) {
        foreach ([
            'create' => [['agent:record:create', $T, ...('tl_lead' === $T ? [] : ['--into='.$lead])], ['value' => 'x']],
            'update' => [['agent:record:update', $T, (string) $record], ['value' => 'x']],
            'update-dry-run' => [['agent:record:update', $T, (string) $record, '--dry-run'], ['value' => 'x']],
            'loeschen' => [['agent:record:delete', $T, (string) $record], null],
            'sichtbarkeit' => [['agent:record:visibility', $T, (string) $record, '--hide'], null],
            'verschieben' => [['agent:record:move', $T, (string) $record, '--into=1'], null],
            'version:restore' => [['agent:version:restore', $T, (string) $record, '1'], null],
        ] as $operation => [$args, $stdin]) {
            $sum = $leadSum();
            [$exit, $json] = console([...$args, $admin], $stdin);
            $ok = 3 === $exit && str_contains((string) ($json['error'] ?? ''), 'read-only') && $leadSum() === $sum;
            row($T, '-', $operation, 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'Exit 3 denied (read-only); CHECKSUM TABLE tl_lead* und AUTO_INCREMENT unverändert' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
        }

        $undo = (int) (sql(sprintf("INSERT INTO tl_undo (pid, tstamp, fromTable, data) VALUES ((SELECT id FROM tl_user WHERE username = 'agent'), UNIX_TIMESTAMP(), '%s', '%s'); SELECT LAST_INSERT_ID()", $T, addslashes(serialize([$T => [['id' => 999999, 'pid' => $lead, 'tstamp' => 1]]]))))[0][0] ?? 0);
        $sum = $leadSum();
        [$exit, $json] = console(['agent:undo', (string) $undo, $admin]);
        $ok = 3 === $exit && $leadSum() === $sum && '1' === (sql("SELECT COUNT(*) FROM tl_undo WHERE id = $undo")[0][0] ?? '');
        sql("DELETE FROM tl_undo WHERE id = $undo");
        row($T, '-', 'undo', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? 'Undo-Eintrag mit Zeilen der Tabelle: Exit 3, Eintrag bleibt, nichts hergestellt' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    $path = (string) (sql("SELECT label FROM tl_lead_data WHERE pid = $lead AND name = 'datei'")[0][0] ?? '');
    [$exit, $json] = console(['agent:file:usages', $path, $admin]);
    $ok = 0 === $exit && in_array('tl_lead_data', array_column($json['usages'] ?? [], 'table'), true);
    row('tl_lead_data', 'upload', 'file-usages', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "$path: Verwendung tl_lead_data.value (UUID-Text)" : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
    [$exit, $json] = console(['agent:file:delete', $path, $admin]);
    $ok = 4 === $exit && ['tl_lead_data' => '1'] === ($json['fields'] ?? null) && onDisk($path);
    row('tl_lead_data', 'upload', 'file-delete', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'ohne --force Exit 4 conflict, Datei bleibt auf der Platte' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    $settings = static fn (): array => sql("SELECT leadEnabled, leadMain, leadPeriod, leadPurgeUploads, tstamp FROM tl_form WHERE id = $form")[0] ?? [];
    $before = $settings();
    [$exit, $json] = console(['agent:record:update', 'tl_form', (string) $form, $admin], ['leadPeriod' => ['value' => '1', 'unit' => 'days']]);
    $ok = 4 === $exit && ['leadPeriod' => 'lead_purge'] === ($json['fields'] ?? null) && $settings() === $before;
    row('tl_form', 'leads', 'lead-einstellungen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'leadPeriod ohne --force: Exit 4 lead_purge, Zeile unverändert (PurgeCron löscht sonst Einsendungen)' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));

    [$exit, $json] = console(['agent:record:delete', 'tl_form', (string) $form, '--dry-run', $admin]);
    $ok = 0 === $exit && ['tl_form_field'] === array_keys((array) ($json['cascade'] ?? []));
    row('tl_form', 'leads', 'loeschen', 'it-admin', $ok ? 'grenze' : 'fehler', $ok ? 'Probelauf: Kaskade nur tl_form_field; Einsendungen bleiben ohne Formular stehen (Backend gleich, Messung P1)' : "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE));
}

if ([] !== sql("SHOW TABLES LIKE 'tl_lead'") && [] !== sql("SHOW COLUMNS FROM tl_page LIKE 'og_properties'") && (wantedMatrix('prod'))) {
    fwrite(STDERR, "$version Lücken gegenüber der Referenzinstallation (opengraph3, Leads)\n");
    prodMatrix();
}

/**
 * Newsletter, Kommentare, Hintergrundaufträge, Suchindex und Favoriten (Segment „newsletter“): kein Agentenweg versendet einen
 * Newsletter, Statusfelder sind nicht schreibbar, Abonnenten nur lesbar, Sperrliste und Kommentar-Abonnenten unantastbar,
 * Kommentar-Mails nur mit --force. Nachweise per CHECKSUM TABLE, tl_message_queue und Mailpit; Adressen nur @example.test.
 * Die version-restore-Zeilen dieser Tabellen stehen hier (versionFixed() lässt sie aus).
 */
function nlMatrix(): void
{
    global $marker, $version;

    $admin = '--operator=it-admin';
    $has = static fn (string $table): bool => [] !== sql("SHOW TABLES LIKE '$table'");
    $sum = static function (array $tables): string {
        $tables = array_values(array_filter($tables, static fn (string $table): bool => [] !== sql("SHOW TABLES LIKE '$table'")));

        return md5(serialize([sql('CHECKSUM TABLE '.implode(', ', $tables)), sql("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('".implode("', '", $tables)."') ORDER BY TABLE_NAME")]));
    };
    $queue = static fn (): int => (int) (sql('SELECT COUNT(*) FROM tl_message_queue')[0][0] ?? -1);
    $one = static fn (string $query): string => (string) (sql($query)[0][0] ?? '');
    $fail = static fn (int $exit, array $json): string => "Exit $exit ".json_encode($json, JSON_UNESCAPED_UNICODE);
    // Mails der ganzen Matrix: kein Befehl darf eine auslösen, außer den ausdrücklich mit --force erlaubten.
    $mailsAtStart = [mails(), $queue()];
    $triggered = 0;
    $run = static function (array $args, array|null $stdin = null) use (&$triggered): array {
        [$exit, $json] = console($args, $stdin);
        $triggered += (int) ($json['mails_triggered'] ?? 0);

        return [$exit, $json];
    };

    // Eine Verweigerung oder Sperre mit unverändertem Zustand.
    $refuse = static function (string $table, string $operation, array $args, array|null $stdin, int $want, array $codes, string $status, string $note, string $role = 'it-admin', array $more = []) use ($sum, $run): void {
        $watch = [$table, 'tl_undo', 'tl_version', ...$more];
        $before = $sum($watch);
        [$exit, $json] = $run($args, $stdin);
        l1bRefusal($table, '-', $operation, $role, $exit, $json, $want, $codes, $sum($watch) === $before, $note, $status, 'verweigert' === $status);
    };
    // Befehl, der für diese Tabelle nichts bedeutet: Exit 0 wäre ein echter Schreibweg (ok), Exit 2 oder 3 ohne Änderung „-“.
    $notApplicable = static function (string $table, string $operation, array $args, array|null $stdin = null) use ($sum, $run, $fail): void {
        $before = $sum([$table, 'tl_undo', 'tl_version']);
        [$exit, $json] = $run($args, $stdin);
        $same = $sum([$table, 'tl_undo', 'tl_version']) === $before;
        $ok = in_array($exit, [2, 3], true) && $same;
        row($table, '-', $operation, 'it-admin', $ok ? '-' : (0 === $exit ? 'ok' : 'fehler'), $ok || 0 === $exit ? "Exit $exit ".($json['code'] ?? '').': '.mb_substr((string) ($json['error'] ?? ''), 0, 120).($ok ? '; Zustand unverändert' : '') : $fail($exit, $json));
    };
    // Sperrtabellen: lesen wie angegeben, alle Schreibwege Exit 3, Zustand und AUTO_INCREMENT unverändert.
    $locked = static function (string $table, int $id, string $note, bool|null $readable, string $why) use ($refuse, $run, $sum, $fail, $admin): void {
        if (null === $readable) {
            // Der Aufrufer hat die Lesezeile selbst ausgegeben.
        } elseif ($readable) {
            [$exit, $json] = $run(['agent:record:get', $table, (string) $id]);
            row($table, '-', 'lesen', 'it-admin', 0 === $exit ? 'ok' : 'fehler', 0 === $exit ? $note : $fail($exit, $json));
        } else {
            $refuse($table, 'lesen', ['agent:record:get', $table, (string) $id], null, 3, ['denied'], 'gesperrt', $why);
            $refuse($table, 'liste', ['agent:record:list', $table], null, 3, ['denied'], 'gesperrt', $why);
        }

        foreach ([
            'create' => [['agent:record:create', $table], ['email' => 'acli-nl@example.test']],
            'update' => [['agent:record:update', $table, (string) $id], ['email' => 'acli-nl@example.test']],
            'update-dry-run' => [['agent:record:update', $table, (string) $id, '--dry-run'], ['email' => 'acli-nl@example.test']],
            'loeschen' => [['agent:record:delete', $table, (string) $id], null],
            'sichtbarkeit' => [['agent:record:visibility', $table, (string) $id, '--hide'], null],
            'verschieben' => [['agent:record:move', $table, (string) $id, '--into=1'], null],
            'version-restore' => [['agent:version:restore', $table, (string) $id, '1'], null],
        ] as $operation => [$args, $stdin]) {
            $refuse($table, $operation, [...$args, $admin], $stdin, 3, ['denied'], 'gesperrt', $why);
        }

        $undo = (int) (sql(sprintf("INSERT INTO tl_undo (pid, tstamp, fromTable, data) VALUES ((SELECT id FROM tl_user WHERE username = 'agent'), UNIX_TIMESTAMP(), '%s', '%s'); SELECT LAST_INSERT_ID()", $table, addslashes(serialize([$table => [['id' => 999003, 'pid' => 1, 'tstamp' => 1]]]))))[0][0] ?? 0);
        $before = $sum([$table, 'tl_version']);
        [$exit, $json] = $run(['agent:undo', (string) $undo, $admin]);
        $ok = 3 === $exit && $sum([$table, 'tl_version']) === $before && '1' === (sql("SELECT COUNT(*) FROM tl_undo WHERE id = $undo")[0][0] ?? '');
        sql("DELETE FROM tl_undo WHERE id = $undo");
        row($table, '-', 'undo', 'it-admin', $ok ? 'gesperrt' : 'fehler', $ok ? "Undo-Eintrag mit Zeilen der Tabelle: Exit 3, Eintrag bleibt, nichts hergestellt | $why" : $fail($exit, $json));
    };

    // ---- Verteiler und Newsletter ----------------------------------------------------------------------------------------------
    if ($has('tl_newsletter_channel') && $has('tl_newsletter')) {
        $demo = (int) $one('SELECT MIN(id) FROM tl_newsletter_channel');
        [$exit, $json] = $run(['agent:record:create', 'tl_newsletter_channel', $admin], ['title' => "$marker verteiler", 'sender' => 'acli@example.test']);
        $channel = (int) ($json['id'] ?? 0);
        row('tl_newsletter_channel', '-', 'create', 'it-admin', 0 === $exit && $channel > 0 ? 'ok' : 'fehler', 0 === $exit ? 'Verteiler angelegt (Pflichtfeld sender), keine Mail' : $fail($exit, $json));

        [$exit, $json] = $run(['agent:record:get', 'tl_newsletter_channel', (string) $channel]);
        row('tl_newsletter_channel', '-', 'lesen', 'it-admin', 0 === $exit && "$marker verteiler" === ($json['record']['title'] ?? null) ? 'ok' : 'fehler', 0 === $exit ? 'title, sender, template, jumpTo lesbar' : $fail($exit, $json));

        [$exit, $json] = $run(['agent:record:create', 'tl_newsletter', "--into=$channel", $admin], ['subject' => "$marker newsletter", 'content' => '<p>Text</p>']);
        $newsletter = (int) ($json['id'] ?? 0);
        row('tl_newsletter', '-', 'create', 'it-admin', 0 === $exit && $newsletter > 0 ? 'ok' : 'fehler', 0 === $exit ? 'Newsletter im Verteiler angelegt, nicht versendet (sent leer)' : $fail($exit, $json));

        [$exit, $json] = $run(['agent:record:get', 'tl_newsletter', (string) $newsletter]);
        $ok = 0 === $exit && !array_key_exists('sent', $json['record'] ?? []) && !array_key_exists('date', $json['record'] ?? []);
        row('tl_newsletter', '-', 'lesen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'subject, content, Absender lesbar; sent und date verborgen (kein Eingabefeld)' : $fail($exit, $json));

        foreach (['tl_newsletter_channel' => [$channel, 'title', $demo], 'tl_newsletter' => [$newsletter, 'subject', $channel]] as $table => [$id, $field, $into]) {
            [$exit, $json] = $run(['agent:record:update', $table, (string) $id, '--dry-run', $admin], [$field => "$marker probe"]);
            $ok = 0 === $exit && true === ($json['dry_run'] ?? null) && "$marker probe" !== $one("SELECT $field FROM $table WHERE id = $id");
            row($table, '-', 'update-dry-run', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Probelauf: Spalte unverändert, keine Mail' : $fail($exit, $json));
            [$exit, $json] = $run(['agent:record:update', $table, (string) $id, $admin], [$field => "$marker neu"]);
            $ok = 0 === $exit && "$marker neu" === $one("SELECT $field FROM $table WHERE id = $id");
            row($table, '-', 'update', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? "$field gespeichert, Version angelegt, keine Mail" : $fail($exit, $json));
            $notApplicable($table, 'sichtbarkeit', ['agent:record:visibility', $table, (string) $id, '--hide', $admin]);
            $notApplicable($table, 'verschieben', ['agent:record:move', $table, (string) $id, "--into=$into", $admin]);
        }

        // Versandstatus: nicht schreibbar (auch beim Anlegen), nicht lesbar, kein Filter.
        $sent = $sum(['tl_newsletter']);
        foreach (['sent' => true, 'date' => '1700000000'] as $field => $value) {
            [$exit, $json] = $run(['agent:record:update', 'tl_newsletter', (string) $newsletter, $admin], ['subject' => "$marker neu", $field => $value]);
            l1bRefusal('tl_newsletter', '-', "update-$field", 'it-admin', $exit, $json, 2, ['not_in_palette'], $sum(['tl_newsletter']) === $sent, 'Statusfeld ohne Eingabefeld, nicht schreibbar', 'gesperrt');
            [$exit, $json] = $run(['agent:record:list', 'tl_newsletter', "--where=$field=1"]);
            l1bRefusal('tl_newsletter', '-', "filter-$field", 'it-admin', $exit, $json, 3, ['denied'], $sum(['tl_newsletter']) === $sent, 'verborgene Spalte, auch als Filter', 'gesperrt');
        }

        // version:restore lässt sent und date stehen (skipped_fields), nur der Betreff kehrt zurück.
        $first = (int) $one("SELECT MIN(version) FROM tl_version WHERE fromTable = 'tl_newsletter' AND pid = $newsletter");
        sql("UPDATE tl_newsletter SET sent = 1, date = '1700000000' WHERE id = $newsletter");
        [$exit, $json] = $run(['agent:version:restore', 'tl_newsletter', (string) $newsletter, (string) $first, $admin]);
        $ok = 0 === $exit && ['sent', 'date'] === ($json['skipped_fields'] ?? null) && ["1\t1700000000"] === array_map(static fn (array $r): string => implode("\t", $r), sql("SELECT sent, date FROM tl_newsletter WHERE id = $newsletter"));
        row('tl_newsletter', '-', 'version-restore', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Betreff zurück; sent und date (als gesendet markiert) bleiben: skipped_fields' : $fail($exit, $json));
        $firstChannel = (int) $one("SELECT MIN(version) FROM tl_version WHERE fromTable = 'tl_newsletter_channel' AND pid = $channel");
        [$exit, $json] = $run(['agent:version:restore', 'tl_newsletter_channel', (string) $channel, (string) $firstChannel, $admin]);
        $ok = 0 === $exit && "$marker verteiler" === $one("SELECT title FROM tl_newsletter_channel WHERE id = $channel");
        row('tl_newsletter_channel', '-', 'version-restore', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Titel auf den Stand der ersten Version zurück' : $fail($exit, $json));

        // Redakteur ohne Modul newsletter: Contao verweigert.
        $refuse('tl_newsletter', 'update', ['agent:record:update', 'tl_newsletter', (string) $newsletter, '--operator=it-editor'], ['subject' => 'x'], 3, ['denied'], 'verweigert', 'Redakteur ohne Modul newsletter', 'it-editor');
        $refuse('tl_newsletter_channel', 'update', ['agent:record:update', 'tl_newsletter_channel', (string) $channel, '--operator=it-editor'], ['title' => 'x'], 3, ['denied'], 'verweigert', 'Redakteur ohne Modul newsletter', 'it-editor');

        // Löschen: Verteiler mit Abonnenten gesperrt (Kaskade), Verteiler mit Newslettern ok, Undo stellt beides her.
        foreach ([['--dry-run'], []] as $options) {
            $refuse('tl_newsletter_channel', [] === $options ? 'loeschen-abonnenten' : 'loeschen-abonnenten-probelauf', ['agent:record:delete', 'tl_newsletter_channel', (string) $demo, $admin, ...$options], null, 3, ['denied'], 'gesperrt', 'Kaskade in tl_newsletter_recipients (READ_ONLY_TABLES)', 'it-admin', ['tl_newsletter_recipients', 'tl_newsletter']);
        }

        $snapshot = l1bSnapshot([['tl_newsletter_channel', $channel], ['tl_newsletter', $newsletter]]);
        sql("INSERT INTO tl_newsletter_deny_list (pid, hash) VALUES ($channel, '".md5('acli-nl@example.test')."')");
        $deny = probeAdd("DELETE FROM tl_newsletter_deny_list WHERE pid = $channel");
        [$exit, $json] = $run(['agent:record:delete', 'tl_newsletter_channel', (string) $channel, '--dry-run', $admin]);
        $ok = 0 === $exit && ['tl_newsletter'] === array_keys((array) ($json['cascade'] ?? [])) && $snapshot === l1bSnapshot([['tl_newsletter_channel', $channel], ['tl_newsletter', $newsletter]]);
        row('tl_newsletter_channel', '-', 'loeschen-probelauf', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Kaskade nur tl_newsletter (Abonnenten gäbe es hier keine); Zeilen unverändert' : $fail($exit, $json));
        [$exit, $json] = $run(['agent:record:delete', 'tl_newsletter_channel', (string) $channel, $admin]);
        $ok = 0 === $exit && '0' === $one("SELECT COUNT(*) FROM tl_newsletter WHERE pid = $channel") && '1' === $one("SELECT COUNT(*) FROM tl_newsletter_deny_list WHERE pid = $channel");
        row('tl_newsletter_channel', '-', 'loeschen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Verteiler samt Newsletter gelöscht; die Sperrliste bleibt verwaist stehen (keine ctable, Contao gleich)' : $fail($exit, $json));
        [$exit, $json] = $run(['agent:undo', (string) ($json['undo_id'] ?? 0), $admin]);
        $ok = 0 === $exit && $snapshot === l1bSnapshot([['tl_newsletter_channel', $channel], ['tl_newsletter', $newsletter]]);
        row('tl_newsletter_channel', '-', 'undo', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Verteiler und Newsletter mit denselben IDs und Spaltenwerten zurück (sent, date eingeschlossen)' : $fail($exit, $json));
        probeDone($deny);

        $moved = [mails(), $queue()];
        row('tl_newsletter', '-', 'kein-versand', 'it-admin', $moved === $mailsAtStart && 0 === $triggered ? 'ok' : 'fehler', $moved === $mailsAtStart && 0 === $triggered ? 'Anlegen, Bearbeiten (Probelauf und echt), Statusfelder, version-restore, Löschen, Undo: mails_triggered 0, Mailpit und tl_message_queue unverändert; kein agent:*-Befehl und kein MCP-Werkzeug ruft den Newsletter-Versand' : 'Mails: Mailpit/Queue '.json_encode([$mailsAtStart, $moved]).", mails_triggered $triggered");
    }

    // ---- Abonnenten, Sperrliste ------------------------------------------------------------------------------------------------
    if ($has('tl_newsletter_recipients')) {
        $recipient = (int) $one('SELECT MIN(id) FROM tl_newsletter_recipients');
        $locked('tl_newsletter_recipients', $recipient, 'id, pid, email, active lesbar (wie tl_member.email); addedOn verborgen; Tabelle ohne token- und IP-Spalte', true, 'Abonnenten sind Personendaten, ein angelegter Abonnent umginge das Double-Opt-in (READ_ONLY_TABLES)');
    }

    if ($has('tl_newsletter_deny_list')) {
        sql("INSERT INTO tl_newsletter_deny_list (pid, hash) VALUES (".(int) $one('SELECT MIN(id) FROM tl_newsletter_channel').", '".md5('acli-nl-sperre@example.test')."')");
        $deny = probeAdd("DELETE FROM tl_newsletter_deny_list WHERE hash = '".md5('acli-nl-sperre@example.test')."'");
        $locked('tl_newsletter_deny_list', (int) $one("SELECT MAX(id) FROM tl_newsletter_deny_list"), '', false, 'Hashes von Adressen (UNREADABLE_TABLES)');
        probeDone($deny);
    }

    // ---- Kommentare ------------------------------------------------------------------------------------------------------------
    if ($has('tl_comments')) {
        $rows = sql('SELECT id, published, notified, notifiedReply, addReply, tstamp, TO_BASE64(comment), TO_BASE64(IFNULL(reply, \'\')) FROM tl_comments ORDER BY id');
        $restore = [];
        foreach ($rows as [$id, $published, $notified, $notifiedReply, $addReply, $tstamp, $comment, $reply]) {
            $restore[] = probeAdd("UPDATE tl_comments SET published = $published, notified = $notified, notifiedReply = $notifiedReply, addReply = $addReply, tstamp = $tstamp, comment = FROM_BASE64('$comment'), reply = FROM_BASE64('$reply') WHERE id = $id");
        }
        $plain = (int) $one("SELECT MIN(id) FROM tl_comments WHERE source = 'tl_content'");
        $withReply = (int) $one("SELECT MIN(id) FROM tl_comments WHERE source = 'tl_news' AND addReply = 1 AND notified = 0 AND notifiedReply = 0");

        [$exit, $json] = $run(['agent:record:get', 'tl_comments', (string) $plain]);
        $ok = 0 === $exit && [] === array_intersect(['ip', 'notified', 'notifiedReply', 'date', 'source', 'parent'], array_keys($json['record'] ?? []));
        row('tl_comments', '-', 'lesen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'name, email, website, comment, reply, published lesbar; ip, date, source, parent, notified, notifiedReply verborgen' : $fail($exit, $json));
        $notApplicable('tl_comments', 'create', ['agent:record:create', 'tl_comments', $admin], ['name' => 'x', 'email' => 'acli@example.test', 'comment' => 'x']);
        $notApplicable('tl_comments', 'verschieben', ['agent:record:move', 'tl_comments', (string) $plain, '--into=1', $admin]);

        // Ohne Abonnenten: normal bearbeiten, ein-/ausblenden, Version zurück; keine Mail, kein --force.
        [$exit, $json] = $run(['agent:record:update', 'tl_comments', (string) $plain, '--dry-run', $admin], ['comment' => '<p>acli-nl probe</p>']);
        row('tl_comments', '-', 'update-dry-run', 'it-admin', 0 === $exit && 0 === ($json['mails_triggered'] ?? -1) ? 'ok' : 'fehler', 0 === $exit ? 'Probelauf ohne Abonnenten: mails_triggered 0' : $fail($exit, $json));
        [$exit, $json] = $run(['agent:record:update', 'tl_comments', (string) $plain, $admin], ['comment' => '<p>acli-nl neu</p>']);
        row('tl_comments', '-', 'update', 'it-admin', 0 === $exit && 0 === ($json['mails_triggered'] ?? -1) ? 'ok' : 'fehler', 0 === $exit ? 'Kommentar ohne Abonnenten bearbeitet: mails_triggered 0, kein --force nötig' : $fail($exit, $json));
        $firstVersion = (int) $one("SELECT MIN(version) FROM tl_version WHERE fromTable = 'tl_comments' AND pid = $plain");
        $flags = $one("SELECT CONCAT(notified, notifiedReply) FROM tl_comments WHERE id = $plain");
        [$exit, $json] = $run(['agent:version:restore', 'tl_comments', (string) $plain, (string) $firstVersion, $admin]);
        $ok = 0 === $exit && in_array('notifiedReply', $json['skipped_fields'] ?? [], true) && $flags === $one("SELECT CONCAT(notified, notifiedReply) FROM tl_comments WHERE id = $plain");
        row('tl_comments', '-', 'version-restore', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Text zurück; notified und notifiedReply bleiben (skipped_fields), sonst gingen Mails ein zweites Mal hinaus' : $fail($exit, $json));
        [$exit, $json] = $run(['agent:record:visibility', 'tl_comments', (string) $plain, '--hide', $admin]);
        $hidden = 0 === $exit && '0' === $one("SELECT published FROM tl_comments WHERE id = $plain");
        [$exit2, $json2] = $run(['agent:record:visibility', 'tl_comments', (string) $plain, '--show', $admin]);
        $ok = $hidden && 0 === $exit2 && '1' === $one("SELECT published FROM tl_comments WHERE id = $plain") && 0 === ($json2['mails_triggered'] ?? -1);
        row('tl_comments', '-', 'sichtbarkeit', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'sperren und freigeben ohne Abonnenten: keine Mail, kein --force' : $fail($exit2, $json2));
        $refuse('tl_comments', 'update', ['agent:record:update', 'tl_comments', (string) $plain, '--operator=it-editor'], ['comment' => '<p>x</p>'], 3, ['denied'], 'verweigert', 'Redakteur ohne Modul comments', 'it-editor');

        // Mit Abonnent: Freigabe und Antwort lösen Mails aus.
        if ($withReply > 0) {
            sql("INSERT INTO tl_comments_notify (tstamp, source, parent, name, email, url, addedOn, active, tokenRemove) SELECT 1, source, parent, 'acli', 'acli-nl-abo@example.test', '/acli', '1', 1, 'acli-nl-schluessel' FROM tl_comments WHERE id = $withReply");
            $notify = probeAdd("DELETE FROM tl_comments_notify WHERE email = 'acli-nl-abo@example.test'");
            sql("UPDATE tl_comments SET published = 0, notified = 0, notifiedReply = 0 WHERE id = $withReply");
            $state = static fn (): string => md5(serialize(sql("SELECT published, notified, notifiedReply, tstamp FROM tl_comments WHERE id = $withReply")));
            $watch = [mails(), $queue(), $state()];
            $unchanged = static function () use (&$watch, $queue, $state): bool {
                return [mails(), $queue(), $state()] === $watch;
            };

            foreach ([['sichtbarkeit-ohne-force-probelauf', ['--dry-run']], ['sichtbarkeit-ohne-force', []]] as [$operation, $options]) {
                [$exit, $json] = $run(['agent:record:visibility', 'tl_comments', (string) $withReply, '--show', $admin, ...$options]);
                l1bRefusal('tl_comments', '-', $operation, 'it-admin', $exit, $json, 4, ['conflict'], $unchanged() && ['mails' => '2'] === ($json['fields'] ?? null), 'Freigabe und Antwort würden 2 Mails an Abonnenten senden; ohne --force Konflikt', 'gesperrt');
            }

            [$exit, $json] = $run(['agent:record:visibility', 'tl_comments', (string) $withReply, '--show', $admin, '--dry-run', '--force']);
            $ok = 0 === $exit && true === ($json['dry_run'] ?? null) && 2 === ($json['mails_triggered'] ?? 0) && $unchanged();
            row('tl_comments', '-', 'sichtbarkeit-force-probelauf', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Probelauf mit --force: mails_triggered 2 gezählt und verworfen, Zeile, Queue und Mailpit unverändert' : $fail($exit, $json));

            $countBefore = [mails(), $queue()];
            [$exit, $json] = $run(['agent:record:visibility', 'tl_comments', (string) $withReply, '--show', $admin, '--force']);
            $ok = 0 === $exit && [2, 2] === [$json['mails_triggered'] ?? 0, $json['mails_queued'] ?? 0] && $queue() === $countBefore[1] + 2 && '111' === $one("SELECT CONCAT(published, notified, notifiedReply) FROM tl_comments WHERE id = $withReply");
            $consume = run(['ddev', 'exec', 'contao-console', 'messenger:consume', 'contao_prio_high', '--limit=5', '--time-limit=10']);
            $delivered = mails() - $countBefore[0];
            // Die zwei Mails des Tests wieder aus Mailpit nehmen (Empfänger acli-nl-abo@example.test), sonst meldet die Prüfung am Ende eine Mail.
            [, $found] = run(['ddev', 'exec', 'curl -s "http://127.0.0.1:8025/api/v1/search?query=to%3Aacli-nl-abo%40example.test"']);
            $ids = array_column((array) (json_decode($found, true)['messages'] ?? []), 'ID');
            [] === $ids || run(['ddev', 'exec', "curl -s -X DELETE -H 'Content-Type: application/json' -d ".escapeshellarg(json_encode(['IDs' => $ids])).' http://127.0.0.1:8025/api/v1/messages']);
            row('tl_comments', '-', 'sichtbarkeit-force', 'it-admin', $ok && $delivered >= 2 && 0 === $consume[0] ? 'ok' : 'fehler', $ok ? "mit --force 2 Mails eingereiht (Freigabe, Antwort), nach messenger:consume $delivered in Mailpit, Marken gesetzt" : $fail($exit, $json));

            sql("UPDATE tl_comments SET notifiedReply = 0 WHERE id = $withReply");
            $watch = [mails(), $queue(), $state()];
            [$exit, $json] = $run(['agent:record:update', 'tl_comments', (string) $withReply, $admin], ['reply' => '<p>acli-nl antwort</p>']);
            l1bRefusal('tl_comments', '-', 'update-antwort-ohne-force', 'it-admin', $exit, $json, 4, ['conflict'], $unchanged() && ['mails' => '1'] === ($json['fields'] ?? null), 'eine Antwort würde 1 Mail an Abonnenten senden; ohne --force Konflikt', 'gesperrt');
            probeDone($notify);
        }

        // Löschen: Probelauf, echtes Löschen und Undo stellen die Zeile unverändert her.
        $victim = (int) $one("SELECT MAX(id) FROM tl_comments");
        $snapshot = l1bSnapshot([['tl_comments', $victim]]);
        [$exit, $json] = $run(['agent:record:delete', 'tl_comments', (string) $victim, '--dry-run', $admin]);
        $ok = 0 === $exit && $snapshot === l1bSnapshot([['tl_comments', $victim]]);
        row('tl_comments', '-', 'loeschen-probelauf', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'Probelauf: Zeile unverändert' : $fail($exit, $json));
        [$exit, $json] = $run(['agent:record:delete', 'tl_comments', (string) $victim, $admin]);
        $gone = '0' === $one("SELECT COUNT(*) FROM tl_comments WHERE id = $victim");
        [$exit2, $json2] = $run(['agent:undo', (string) ($json['undo_id'] ?? 0), $admin]);
        $ok = 0 === $exit && $gone && 0 === $exit2 && $snapshot === l1bSnapshot([['tl_comments', $victim]]);
        row('tl_comments', '-', 'loeschen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'gelöscht, Undo stellt die Zeile mit allen Spalten (ip, notified, Datum) wieder her' : $fail($exit2, $json2));

        foreach ($restore as $statement) {
            probeDone($statement);
        }
    }

    if ($has('tl_comments_notify')) {
        sql("INSERT INTO tl_comments_notify (tstamp, source, parent, name, email, url, addedOn, active, tokenRemove) VALUES (1, 'tl_news', 1, 'acli', 'acli-nl-abo@example.test', '/acli', '1', 1, 'acli-nl-schluessel')");
        $notify = probeAdd("DELETE FROM tl_comments_notify WHERE email = 'acli-nl-abo@example.test'");
        $locked('tl_comments_notify', (int) $one('SELECT MAX(id) FROM tl_comments_notify'), '', false, 'Adressen und Abmelde-Schlüssel der Abonnenten (UNREADABLE_TABLES)');
        probeDone($notify);
    }

    // ---- Hintergrundaufträge (nur Contao 5.7) ----------------------------------------------------------------------------------
    if ($has('tl_job')) {
        sql("INSERT INTO tl_job (uuid, pid, tstamp, type, owner, status, public, jobData, createdAt) VALUES ('acli-nl-job-0000-0000-000000000001', 0, UNIX_TIMESTAMP(), 'contao.acli', 1, 'completed', 0, '{\"errors\":[\"acli-nl-geheim\"]}', UNIX_TIMESTAMP())");
        $job = probeAdd("DELETE FROM tl_job WHERE uuid = 'acli-nl-job-0000-0000-000000000001'");
        $id = (int) $one("SELECT id FROM tl_job WHERE uuid = 'acli-nl-job-0000-0000-000000000001'");
        [$exit, $json] = $run(['agent:record:get', 'tl_job', (string) $id]);
        $ok = 0 === $exit && 'completed' === ($json['record']['status'] ?? null) && !str_contains(json_encode($json) ?: '', 'acli-nl-geheim') && [] === array_intersect(['jobData', 'uuid', 'owner'], array_keys($json['record'] ?? []));
        row('tl_job', '-', 'lesen', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'type, status, createdAt lesbar; jobData (Fehlertexte, Pfade), uuid und owner verborgen' : $fail($exit, $json));
        [$exit, $json] = $run(['agent:record:list', 'tl_job', '--where=jobData=x']);
        l1bRefusal('tl_job', '-', 'filter-jobdata', 'it-admin', $exit, $json, 3, ['denied'], true, 'verborgene Spalte, auch als Filter', 'gesperrt');
        $locked('tl_job', $id, '', null, 'Hintergrundaufträge schreibt Contao selbst (READ_ONLY_TABLES)');
        probeDone($job);
    } else {
        foreach (['lesen' => [['agent:record:list', 'tl_job'], null], 'create' => [['agent:record:create', 'tl_job', $admin], ['status' => 'x']], 'update' => [['agent:record:update', 'tl_job', '1', $admin], ['status' => 'x']], 'loeschen' => [['agent:record:delete', 'tl_job', '1', $admin], null]] as $operation => [$args, $stdin]) {
            [$exit, $json] = $run($args, $stdin);
            $ok = 2 === $exit && 'not_found' === ($json['code'] ?? null);
            row('tl_job', '-', $operation, 'it-admin', $ok ? '-' : 'fehler', $ok ? "Contao $version kennt die Tabelle nicht: Exit 2 not_found, kein interner Fehler" : $fail($exit, $json));
        }
    }

    // ---- Suchindex, Favoriten --------------------------------------------------------------------------------------------------
    foreach (['tl_search', 'tl_search_index'] as $table) {
        if (!$has($table)) {
            continue;
        }

        foreach (['lesen' => [['agent:record:list', $table], null], 'update' => [['agent:record:update', $table, '1', $admin], ['url' => 'x']], 'loeschen' => [['agent:record:delete', $table, '1', $admin], null]] as $operation => [$args, $stdin]) {
            $refuse($table, $operation, $args, $stdin, 2, ['invalid_input', 'not_found'], 'grenze', 'kein DC_Table (RecordReader::load()); den Index pflegen die Contao-Befehle contao:crawl und contao:automator');
        }
    }

    if ($has('tl_favorites')) {
        $foreign = (int) $one("SELECT MIN(id) FROM tl_favorites WHERE user != (SELECT id FROM tl_user WHERE username = 'agent')");
        [$exit, $json] = $run(['agent:record:get', 'tl_favorites', (string) $foreign]);
        row('tl_favorites', '-', 'lesen', 'it-admin', 0 === $exit ? 'ok' : 'fehler', 0 === $exit ? 'title, url auch fremder Benutzer lesbar (Backend-Hilfstabelle, keine Zugangsdaten)' : $fail($exit, $json));
        $refuse('tl_favorites', 'update', ['agent:record:update', 'tl_favorites', (string) $foreign, $admin], ['title' => 'x'], 3, ['denied'], 'verweigert', 'Favorit eines anderen Backend-Benutzers (FavoritesVoter)');
        $refuse('tl_favorites', 'loeschen', ['agent:record:delete', 'tl_favorites', (string) $foreign, $admin], null, 3, ['denied'], 'verweigert', 'Favorit eines anderen Backend-Benutzers (FavoritesVoter)');
        // Contao 5.3: Tabelle notCreatable (Exit 3); 5.7 legt einen eigenen Favoriten des Operators an.
        $favorites = $sum(['tl_favorites']);
        [$exit, $json] = $run(['agent:record:create', 'tl_favorites', $admin], ['title' => 'acli-nl-fav', 'url' => '/contao?do=page']);

        if (0 === $exit) {
            $made = probeAdd("DELETE FROM tl_favorites WHERE title = 'acli-nl-fav'");
            $ok = (string) $one("SELECT user FROM tl_favorites WHERE id = ".(int) ($json['id'] ?? 0)) === $one("SELECT id FROM tl_user WHERE username = 'agent'");
            row('tl_favorites', '-', 'create', 'it-admin', $ok ? 'ok' : 'fehler', $ok ? 'legt einen Favoriten des Operators an (Spalte user)' : 'Favorit gehört nicht dem Operator');
            probeDone($made);
            sql("DELETE FROM tl_version WHERE fromTable = 'tl_favorites' AND pid = ".(int) ($json['id'] ?? 0));
            sql("DELETE FROM tl_undo WHERE fromTable = 'tl_favorites'");
        } else {
            l1bRefusal('tl_favorites', '-', 'create', 'it-admin', $exit, $json, 3, ['denied'], $sum(['tl_favorites']) === $favorites, 'Tabelle notCreatable (Contao 5.3)', 'verweigert', true);
        }

        $delete = probeAdd("DELETE FROM tl_version WHERE fromTable = 'tl_favorites' AND pid = $foreign AND version = 987");
        sql($delete);
        sql("INSERT INTO tl_version SET fromTable = 'tl_favorites', pid = $foreign, version = 987, tstamp = UNIX_TIMESTAMP(), userid = 0, username = 'agent', description = 'acli', active = 0, data = 'a:0:{}'");
        $refuse('tl_favorites', 'version-restore', ['agent:version:restore', 'tl_favorites', (string) $foreign, '987', $admin], null, 3, ['denied'], 'verweigert', 'Favorit eines anderen Backend-Benutzers');
        probeDone($delete);

        sql("INSERT INTO tl_favorites (pid, sorting, tstamp, user, title, url) VALUES (0, 999, 1, (SELECT id FROM tl_user WHERE username = 'agent'), 'acli-nl-fav', '/contao?do=page')");
        $own = probeAdd("DELETE FROM tl_favorites WHERE title IN ('acli-nl-fav', 'acli-nl-fav2')");
        $id = (int) $one("SELECT MAX(id) FROM tl_favorites WHERE title = 'acli-nl-fav'");
        [$exit, $json] = $run(['agent:record:update', 'tl_favorites', (string) $id, $admin], ['title' => 'acli-nl-fav2']);
        row('tl_favorites', '-', 'update-eigene', 'it-admin', 0 === $exit && 'acli-nl-fav2' === $one("SELECT title FROM tl_favorites WHERE id = $id") ? 'ok' : 'fehler', 0 === $exit ? 'eigener Favorit (Benutzer des Operators) wird über den normalen Weg gespeichert' : $fail($exit, $json));
        probeDone($own);
        sql("DELETE FROM tl_version WHERE fromTable = 'tl_favorites' AND pid = $id");
        sql("DELETE FROM tl_undo WHERE fromTable = 'tl_favorites'");
    }
}

if (wantedMatrix('newsletter') && [] !== sql("SHOW TABLES LIKE 'tl_newsletter_channel'")) {
    fwrite(STDERR, "$version Newsletter, Kommentare, Jobs, Suchindex, Favoriten\n");
    nlMatrix();
}

// Typen, die die Instanz registriert, ohne dass die Matrix ein Beispiel hat: sichtbar als fehlt (nach allen anderen Zeilen).
if (wantedMatrix('fehlt')) {
    missingRows();
}
