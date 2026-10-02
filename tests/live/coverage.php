<?php

declare(strict_types=1);

/*
 * Abdeckungsmatrix (M6): je Tabelle und Typ der Contao-Demo ein Beispiel durch den ganzen Lebenszyklus:
 * record:get --palette → record:create mit derselben Nutzlast → Rundlauf → ein-/ausblenden → verschieben → löschen → undo.
 * Die Kopie wird am Ende wieder gelöscht. Nur gegen DDEV-Testinstanzen, seriell (gleichzeitige Schreibvorgänge deadlocken).
 *
 * Aufruf: php tests/live/coverage.php <DDEV-Verzeichnis> <5.3|5.7> > zeilen.tsv
 * Spalten: Tabelle, Typ, Operation, Version, Rolle, Status (ok|grenze|verweigert|gesperrt|-|fehler), Nachweis
 */

require __DIR__.'/../../vendor/autoload.php';

use Symfony\Component\Process\Process;

[, $dir, $version] = $argv + [null, null, null];

if (!is_dir($dir.'/.ddev') || !in_array($version, ['5.3', '5.7'], true)) {
    fwrite(STDERR, "Aufruf: php tests/live/coverage.php <DDEV-Verzeichnis> <5.3|5.7>\n");
    exit(2);
}

$marker = 'acli-'.bin2hex(random_bytes(3));

function run(array $command, string|null $input = null): array
{
    global $dir;

    $process = new Process($command, $dir, null, $input, 300);
    $process->run();

    return [$process->getExitCode(), $process->getOutput()];
}

/**
 * @return array{int, array<string, mixed>}
 */
function console(array $args, array|null $stdin = null): array
{
    [$exit, $out] = run(['ddev', 'exec', 'contao-console', ...$args], null === $stdin ? null : json_encode($stdin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    return [$exit, json_decode($out, true) ?? ['status' => 'error', 'code' => 'no_json', 'error' => trim(substr($out, 0, 200))]];
}

function sql(string $query): array
{
    [, $out] = run(['ddev', 'mysql', '-N', '-B', '-e', $query]);

    return '' === $out ? [] : array_map(static fn (string $line) => explode("\t", $line), explode("\n", rtrim($out, "\n")));
}

function mails(): int
{
    [, $out] = run(['ddev', 'exec', 'curl -s "http://127.0.0.1:8025/api/v1/messages?limit=1"']);

    return (int) (json_decode($out, true)['total'] ?? -1);
}

function row(string $table, string $type, string $operation, string $role, string $status, string $evidence = ''): void
{
    global $version;

    echo implode("\t", [$table, $type, $operation, $version, $role, $status, str_replace(["\t", "\n"], ' ', mb_substr($evidence, 0, 300))]), "\n";
}

/**
 * Ergebnis eines Befehls als Matrixzelle: Exit 0 ok, 3 verweigert, sonst fehler mit Code und Meldung.
 */
function status(int $exit, array $json): array
{
    return match ($exit) {
        0 => 'ok' === ($json['status'] ?? null) ? ['ok', ''] : ['fehler', 'Exit 0 ohne status=ok'],
        3 => ['verweigert', $json['error'] ?? ''],
        default => ['fehler', ($json['code'] ?? '?').': '.($json['error'] ?? '').(empty($json['fields']) ? '' : ' '.json_encode($json['fields'], JSON_UNESCAPED_UNICODE))],
    };
}

/**
 * Zustand eines Datensatzes (ganze Zeile und Zahl der Versionen) als Prüfsumme: bei Exit 2/3/4 darf er sich nicht ändern.
 */
function state(string $table, int $id): string
{
    return md5(serialize([sql("SELECT * FROM $table WHERE id = $id"), sql("SELECT COUNT(*) FROM tl_version WHERE fromTable = '$table' AND pid = $id")]));
}

/**
 * Prüfsumme über alles, was ein fehlgeschlagener Schritt nicht ändern darf: der Datensatz samt Versionen, seine
 * Geschwister (gleiche pid), die höchste ID sowie Versionen der Tabelle und Undo-Daten insgesamt.
 */
function scope(string $table, int $id, array $columns): string
{
    $siblings = in_array('pid', $columns, true) ? sql("SELECT * FROM $table WHERE pid = (SELECT pid FROM (SELECT pid FROM $table WHERE id = $id) x) ORDER BY id") : [];

    return md5(serialize([state($table, $id), $siblings, sql("SELECT MAX(id) FROM $table"), sql("SELECT COUNT(*) FROM tl_version WHERE fromTable = '$table'"), sql('SELECT COUNT(*) FROM tl_undo')]));
}

/**
 * @return array<string, string> ganze Zeile als Text (mysql -B), NULL als 'NULL'
 */
function fullRow(string $table, int $id, array $columns): array
{
    return array_combine($columns, sql("SELECT * FROM $table WHERE id = $id")[0]);
}

const EMPTY_VALUES = ['', 'NULL', 'a:0:{}'];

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
 * Fehlgeschlagener Schritt: Status wie status(), aber fehler, wenn sich der Datensatz trotzdem verändert hat.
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
 * '' (leere Texte in NULL-Spalten speichert Contao als NULL), Schlüssel und Reihenfolge bleiben. '001' und '1' bleiben
 * verschieden.
 */
function canon(mixed $value): mixed
{
    return match (true) {
        is_array($value) => array_map('canon', $value),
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
    if ($a === $b || (in_array($a, ['', 'NULL'], true) && in_array($b, ['', 'NULL'], true))) {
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
    $raw = $row[$target] ?? 'NULL';

    if (in_array($raw, ['', 'NULL'], true)) {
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
 * Rohwert eines Felds leer im Sinn der Pflichtprüfung: leer, NULL, a:0:{}, '0'; Bildgröße ohne Breite und Höhe
 * (ImageSize.php:87); virtuelle Felder über ihre JSON-Spalte.
 */
function blankField(array $row, string $field, array $config): bool
{
    if (isset($config['targetColumn'])) {
        return in_array(virtualValue($row, $config['targetColumn'], $field), [null, '', false, []], true);
    }

    $raw = $row[$field] ?? 'NULL';
    $value = str_starts_with($raw, 'a:') ? @unserialize($raw, ['allowed_classes' => false]) : null;

    return in_array($raw, [...EMPTY_VALUES, '0'], true)
        || ('imageSize' === ($config['inputType'] ?? null) && is_array($value) && '' === (string) ($value[0] ?? '') && '' === (string) ($value[1] ?? ''));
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
    static $allowed = null;

    if (null === $allowed) {
        // Contao 5 speichert Feldrechte nur an Gruppen (tl_user.inherit=extend erweitert um Module, nicht um alexf).
        $allowed = [];
        $groups = sql("SELECT `groups` FROM tl_user WHERE username = 'h.lewis'")[0][0] ?? '';
        $ids = implode(',', array_map('intval', @unserialize($groups, ['allowed_classes' => false]) ?: [0]));

        foreach (sql("SELECT alexf FROM tl_user_group WHERE id IN ($ids)") as [$alexf]) {
            $allowed = [...$allowed, ...(@unserialize($alexf, ['allowed_classes' => false]) ?: [])];
        }
    }

    return $allowed;
}

/**
 * Eindeutige Felder (laut DCA) für die Kopie ändern: Alias leer (Contao erzeugt ihn), E-Mail und Pflichtwerte mit Marker.
 */
function uniquePayload(string $table, array $payload): array
{
    global $version, $marker;

    $dca = json_decode((string) @file_get_contents(__DIR__."/../../docs/inventar/$version/dca/$table.json"), true)['fields'] ?? [];

    foreach ($payload as $field => $value) {
        $eval = $dca[$field]['eval'] ?? [];

        if (!is_string($value) || '' === $value || (!($eval['unique'] ?? false) && 'alias' !== $field)) {
            continue;
        }

        $payload[$field] = match (true) {
            'email' === ($eval['rgxp'] ?? null) => $marker.'@example.invalid',
            'alias' === $field || !($eval['mandatory'] ?? false) => '',
            default => mb_substr($marker.'-'.$value, 0, (int) ($eval['maxlength'] ?? 255)),
        };
    }

    return $payload;
}

/**
 * Ein Beispiel durch den Lebenszyklus. Ohne Rechte endet die Kette beim ersten verweigerten Schritt.
 */
function lifecycle(string $table, string $type, int $id, string $role): void
{
    global $adminCreate, $version;

    $operator = '--operator='.$role;
    $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);
    $dcaTable = json_decode((string) @file_get_contents(__DIR__."/../../docs/inventar/$version/dca/$table.json"), true) ?? [];
    $dca = $dcaTable['fields'] ?? [];
    $key = "$table:$type";
    $rawOriginal = fullRow($table, $id, $columns);

    // Leseschutz gegen eine eigene Regel geprüft: record:get gibt genau die lesbaren Felder aus, nicht mehr, nicht weniger.
    if ('it-admin' === $role) {
        [$exit, $json] = console(['contao:agent:record:get', $table, (string) $id]);
        $got = array_keys($json['record'] ?? []);
        $expected = readableFields($dca, $columns);
        $missing = array_diff($expected, $got);
        $extra = array_diff($got, $expected);
        $evidence = trim(([] === $missing ? '' : 'fehlt: '.implode(', ', $missing)).' '.([] === $extra ? '' : 'zu viel: '.implode(', ', $extra)));
        row($table, $type, 'lesen', $role, 0 !== $exit ? status($exit, $json)[0] : ('' === $evidence ? 'ok' : 'fehler'), 0 !== $exit ? status($exit, $json)[1] : ('' === $evidence ? count($got).' Felder' : $evidence));
    }

    [$exit, $json] = console(['contao:agent:record:get', $table, (string) $id, '--palette', $operator]);
    row($table, $type, 'get', $role, ...status($exit, $json));

    if (0 !== $exit) {
        return;
    }

    $original = $json['record'];
    $payload = uniquePayload($table, $original);

    // Mitglieder mit Login brauchen ein Passwort; Passwortfelder sind für Agenten gesperrt. Kopie ohne Login.
    if ('tl_member' === $table && ($payload['login'] ?? false)) {
        row($table, $type, 'create-mit-login', $role, 'grenze', 'Passwort ist Pflicht und für Agenten gesperrt');
        $payload['login'] = false;
        unset($payload['username']);
    }

    $regenerated = array_keys(array_diff_assoc(array_map('serialize', $original), array_map('serialize', $payload)));
    $position = match (true) {
        !in_array('pid', $columns, true) => [],
        in_array('sorting', $columns, true) => ['--after='.$id],
        default => ['--into='.$rawOriginal['pid']],
    };

    if (in_array('ptable', $columns, true) && [] !== $position && str_starts_with($position[0], '--into')) {
        $position[] = '--ptable='.$rawOriginal['ptable'];
    }

    $mailsBefore = 'tl_member' === $table ? mails() : null;
    $maxBefore = sql("SELECT MAX(id) FROM $table")[0][0];
    $scopeBefore = scope($table, $id, $columns);
    [$exit, $json] = console(['contao:agent:record:create', $table, ...$position, $operator], $payload);
    [$status, $evidence] = status($exit, $json);
    $errors = $json['fields'] ?? [];

    $scopeAfter = 0 === $exit ? $scopeBefore : scope($table, $id, $columns);

    // Ungültiges Demo-Beispiel: Contao lehnt schon das Original mit seinen eigenen Werten ab (der Demo-Import umging die
    // Validierung). Belegt nur, wenn (1) der Probelauf am Original als Admin mit validation scheitert, (2) mit genau
    // denselben Feldern und Meldungen wie die Kopie, (3) jedes dieser Felder in der Datenbank leer ist (Pflichtfeld
    // ohne Wert, unabhängig vom Schreibweg des Bundles) und (4) der Probelauf nichts verändert hat.
    $incomplete = false;
    $probeChanged = false;

    if (2 === $exit && 'validation' === ($json['code'] ?? null) && [] !== $errors && $scopeAfter === $scopeBefore) {
        if ('it-admin' === $role) {
            [$probeExit, $probe] = console(['contao:agent:record:update', $table, (string) $id, '--dry-run', '--operator=it-admin'], $original);
            $probeChanged = scope($table, $id, $columns) !== $scopeBefore;
            $probeFields = $probe['fields'] ?? [];
            $sorted = $errors;
            ksort($probeFields);
            ksort($sorted);
            $incomplete = !$probeChanged && 2 === $probeExit && 'validation' === ($probe['code'] ?? null) && $probeFields === $sorted
                && [] === array_filter(array_keys($errors), static fn (string $field): bool => !blankField($rawOriginal, $field, $dca[$field] ?? []));
        } else {
            $incomplete = 'grenze' === ($adminCreate[$key]['status'] ?? null) && [] === array_diff(array_keys($errors), $adminCreate[$key]['errors']);
        }
    }

    if (0 !== $exit && sql("SELECT MAX(id) FROM $table")[0][0] !== $maxBefore) {
        [$status, $evidence] = ['fehler', 'Zeile trotz Fehler angelegt: '.$evidence];
    } elseif ($scopeAfter !== $scopeBefore) {
        [$status, $evidence] = ['fehler', 'Daten trotz Exit '.$exit.' verändert: '.$evidence];
    } elseif ($probeChanged) {
        [$status, $evidence] = ['fehler', 'Probelauf am Original hat Daten verändert'];
    } elseif ($incomplete) {
        [$status, $evidence] = ['grenze', 'Beispiel ungültig, Contao lehnt schon das Original ab (Pflichtfeld leer): '.implode(', ', array_keys($errors))];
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
        $explained = ('validation' === $code && [] !== $errors && [] === array_filter($errors, static fn ($message): bool => !preg_match('/Invalid option value/i', (string) $message)))
            || ('not_in_palette' === $code && [] !== $missing);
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
    [$exit, $json] = console(['contao:agent:record:get', $table, (string) $copy, '--palette', $operator]);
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

    $note = count($payload).' Felder gleich'.([] === $normalized ? '' : ', von Contao normalisiert: '.implode(', ', $normalized));
    row($table, $type, 'rundlauf', $role, 0 === $exit && [] === $diff ? 'ok' : 'fehler', [] === $diff ? $note : 'abweichend: '.implode(', ', array_unique($diff)));

    if ('tl_page' === $table) {
        $articles = (int) sql("SELECT COUNT(*) FROM tl_article WHERE pid = $copy")[0][0];
        row($table, $type, 'auto-artikel', $role, $articles > 0 ? 'ok' : 'fehler', "$articles Artikel");
    }

    if (null !== $mailsBefore) {
        $mails = mails();
        $ok = $mailsBefore >= 0 && $mails === $mailsBefore;
        row($table, $type, 'keine-mail', $role, $ok ? 'ok' : 'fehler', $mailsBefore < 0 ? 'Mailpit nicht erreichbar' : "Mailpit $mailsBefore → $mails");
    }

    // Sichtbarkeit: Ausblenden und Einblenden ändern zusammen genau das Umschaltfeld, mit den richtigen Werten
    // (toggle: an = sichtbar, reverseToggle: an = verborgen). Leer → leer bei Mehrfachfeldern zählt nicht (realChanges).
    $toggles = array_keys(array_filter($dca, static fn ($config): bool => ($config['toggle'] ?? false) || ($config['reverseToggle'] ?? false)));
    $before = state($table, $copy);
    $rowBefore = fullRow($table, $copy, $columns);
    [$exit, $json] = console(['contao:agent:record:visibility', $table, (string) $copy, '--hide', $operator]);
    $hiddenState = state($table, $copy);
    $rowHidden = fullRow($table, $copy, $columns);

    if (2 === $exit && str_contains($json['error'] ?? '', 'toggle') && [] === $toggles && $before === $hiddenState) {
        row($table, $type, 'sichtbarkeit', $role, '-', 'kein Umschaltfeld');
    } elseif (0 !== $exit) {
        row($table, $type, 'sichtbarkeit', $role, ...failed($exit, $json, $before, $hiddenState));
    } else {
        [$exit2, $json2] = console(['contao:agent:record:visibility', $table, (string) $copy, '--show', $operator]);
        $rowAfter = fullRow($table, $copy, $columns);

        if (0 !== $exit2) {
            row($table, $type, 'sichtbarkeit', $role, ...failed($exit2, $json2, $hiddenState, state($table, $copy)));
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

    if (in_array('sorting', $columns, true)) {
        $before = state($table, $copy);
        [$exit, $json] = console(['contao:agent:record:move', $table, (string) $copy, '--before='.$id, $operator]);
        [$status, $evidence] = failed($exit, $json, $before, 0 === $exit ? $before : state($table, $copy));

        if ('ok' === $status) {
            [[$sortCopy, $sortSample]] = sql("SELECT (SELECT sorting FROM $table WHERE id = $copy), (SELECT sorting FROM $table WHERE id = $id)");
            [$status, $evidence] = (int) $sortCopy < (int) $sortSample ? ['ok', "sorting $sortCopy vor $sortSample"] : ['fehler', "sorting $sortCopy nicht vor $sortSample"];
        }

        row($table, $type, 'verschieben', $role, $status, $evidence);
    } else {
        row($table, $type, 'verschieben', $role, '-', in_array('pid', $columns, true) ? 'nicht manuell sortiert' : 'keine Elterntabelle');
    }

    $before = state($table, $copy);
    [$exit, $json] = console(['contao:agent:record:delete', $table, (string) $copy, $operator]);
    [$status, $evidence] = failed($exit, $json, $before, 0 === $exit ? $before : state($table, $copy));
    $gone = 0 === (int) sql("SELECT COUNT(*) FROM $table WHERE id = $copy")[0][0];

    if ('ok' === $status && !$gone) {
        [$status, $evidence] = ['fehler', 'Exit 0, Zeile noch vorhanden'];
    }

    row($table, $type, 'loeschen', $role, $status, $evidence);

    if ('ok' === $status) {
        [$exit, $json] = console(['contao:agent:undo', (string) $json['undo_id'], $operator]);
        [$status, $evidence] = status($exit, $json);
        $restored = 1 === (int) sql("SELECT COUNT(*) FROM $table WHERE id = $copy")[0][0];

        if ('ok' === $status) {
            [$status, $evidence] = $restored ? ['ok', 'Original-ID '.$copy] : ['fehler', 'Exit 0, Zeile nicht wiederhergestellt'];
        } elseif ($restored) {
            [$status, $evidence] = ['fehler', 'Zeile trotz Exit '.$exit.' wiederhergestellt'];
        }

        row($table, $type, 'undo', $role, $status, $evidence);
    }

    // Aufräumen; scheitert es, bleibt die Kopie stehen und wird gemeldet.
    if (1 === (int) sql("SELECT COUNT(*) FROM $table WHERE id = $copy")[0][0]) {
        [$exit] = console(['contao:agent:record:delete', $table, (string) $copy, '--operator=it-admin']);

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

$timezone = new DateTimeZone(trim(run(['ddev', 'exec', 'php', '-r', 'echo date_default_timezone_get();'])[1]));
$adminCreate = [];
$samples = [];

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

foreach (['tl_article', 'tl_page', 'tl_news', 'tl_news_archive', 'tl_calendar_events', 'tl_calendar', 'tl_faq', 'tl_faq_category', 'tl_form', 'tl_layout', 'tl_theme', 'tl_member'] as $table) {
    $where = 'tl_page' === $table ? "WHERE type = 'regular' AND pid > 0" : '';
    $samples[] = [$table, '-', (int) sql("SELECT MIN(id) FROM $table $where")[0][0]];
}

$only = getenv('ACLI_ONLY') ?: null;

foreach ($samples as [$table, $type, $id]) {
    if (null !== $only && !str_starts_with($table.':'.$type, $only)) {
        continue;
    }

    fwrite(STDERR, "$version $table $type #$id\n");
    lifecycle($table, $type, $id, 'it-admin');

    // Redakteur: Inhalte und News sind sein Arbeitsbereich.
    if (in_array($table, ['tl_content', 'tl_news', 'tl_calendar_events', 'tl_faq'], true)) {
        lifecycle($table, $type, $id, 'it-editor');
    }
}

// Bewusst gesperrt oder nicht über DC_Table: kein Schreibweg.
foreach (['tl_user' => 'gesperrt', 'tl_user_group' => 'gesperrt', 'tl_files' => 'grenze', 'tl_settings' => 'grenze'] as $table => $expected) {
    [$exit, $json] = console(['contao:agent:record:get', $table, '1']);
    $match = ('gesperrt' === $expected && 3 === $exit) || ('grenze' === $expected && 2 === $exit);
    row($table, '-', 'get', 'it-admin', $match ? $expected : 'fehler', ($json['code'] ?? '').': '.($json['error'] ?? ''));
}
