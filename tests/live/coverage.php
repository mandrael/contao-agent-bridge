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
        0 => ['ok', ''],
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
 * @return array<string, string> ganze Zeile als Text (mysql -B), NULL als 'NULL'
 */
function fullRow(string $table, int $id, array $columns): array
{
    return array_combine($columns, sql("SELECT * FROM $table WHERE id = $id")[0]);
}

/**
 * Spalten, die sich inhaltlich geändert haben: ohne tstamp und ohne leer → leer in anderer Schreibweise.
 */
function realChanges(array $from, array $to): array
{
    $empty = ['', 'NULL', 'a:0:{}'];

    return array_keys(array_filter($to, static fn (string $value, string $field): bool => 'tstamp' !== $field && $value !== $from[$field] && !(in_array($value, $empty, true) && in_array($from[$field], $empty, true)), ARRAY_FILTER_USE_BOTH));
}

/**
 * Fehlgeschlagener Schritt: Status wie status(), aber fehler, wenn sich der Datensatz trotzdem verändert hat.
 */
function failed(int $exit, array $json, string $before, string $after): array
{
    return $before === $after ? status($exit, $json) : ['fehler', 'Datensatz trotz Exit '.$exit.' verändert'];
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
    $operator = '--operator='.$role;
    $columns = array_column(sql("SHOW COLUMNS FROM $table"), 0);

    [$exit, $json] = console(['contao:agent:record:get', $table, (string) $id, '--palette', $operator]);
    row($table, $type, 'get', $role, ...status($exit, $json));

    if (0 !== $exit) {
        return;
    }

    global $adminCreate, $version;

    $original = $json['record'];
    $dca = json_decode((string) @file_get_contents(__DIR__."/../../docs/inventar/$version/dca/$table.json"), true)['fields'] ?? [];

    // Verletzt schon das Original Pflichtfelder (Demo-Import ohne Validierung), würde auch das Backend die Kopie ablehnen.
    // Leer heißt: gelesen leer und in der Datenbank NULL, '' oder nur Nullbytes (sonst verdeckte ein Lesefehler den Befund).
    $incomplete = array_keys(array_filter($original, static fn ($value, $field): bool => ($dca[$field]['eval']['mandatory'] ?? false)
        && in_array($value, [null, '', []], true)
        && preg_match('/^0*$/', sql("SELECT HEX(COALESCE(`$field`, '')) FROM $table WHERE id = $id")[0][0] ?? 'x'), ARRAY_FILTER_USE_BOTH));

    if ([] !== $incomplete) {
        row($table, $type, 'create', $role, 'grenze', 'Beispiel unvollständig, Pflichtfeld im Original leer: '.implode(', ', $incomplete));
        $adminCreate["$table:$type"] ??= 'grenze';

        return;
    }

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
        default => ['--into='.sql("SELECT pid FROM $table WHERE id = $id")[0][0]],
    };

    if (in_array('ptable', $columns, true) && [] !== $position && str_starts_with($position[0], '--into')) {
        $position[] = '--ptable='.sql("SELECT ptable FROM $table WHERE id = $id")[0][0];
    }

    $mailsBefore = 'tl_member' === $table ? mails() : null;
    $maxBefore = sql("SELECT MAX(id) FROM $table")[0][0];
    [$exit, $json] = console(['contao:agent:record:create', $table, ...$position, $operator], $payload);
    [$status, $evidence] = status($exit, $json);

    if (0 !== $exit && sql("SELECT MAX(id) FROM $table")[0][0] !== $maxBefore) {
        [$status, $evidence] = ['fehler', 'Zeile trotz Fehler angelegt: '.$evidence];
    } elseif (2 === $exit && 'it-admin' !== $role && 'ok' === ($adminCreate["$table:$type"] ?? null)) {
        // Dieselbe Nutzlast speichert der Admin: der Unterschied sind die Rechte des Redakteurs (Optionen, Felder, Schalter).
        [$status, $evidence] = ['verweigert', 'Admin speichert dieselbe Nutzlast; '.$evidence];
    }

    if ('it-admin' === $role) {
        $adminCreate["$table:$type"] = $status;
    }

    row($table, $type, 'create', $role, $status, 0 === $exit ? 'id '.$json['id'].', Version '.$json['version'] : $evidence);

    if (0 !== $exit) {
        return;
    }

    $copy = (int) $json['id'];

    // Rundlauf: die Kopie liefert dieselbe Nutzlast (eindeutige Felder ausgenommen).
    [$exit, $json] = console(['contao:agent:record:get', $table, (string) $copy, '--palette', $operator]);
    $record = $json['record'] ?? [];
    $diff = [];
    $normalized = [];

    foreach ($payload as $field => $value) {
        $copied = $record[$field] ?? null;

        if (!array_key_exists($field, $record)) {
            $diff[] = $field.' (fehlt)';
        } elseif ($value == $copied || in_array($field, $regenerated, true)) {
            continue;
        } elseif ('date' === ($dca[$field]['eval']['rgxp'] ?? null) && is_int($value) && localMidnight($value) === $copied) {
            $normalized[] = $field.' (Datum in Contao-Zeitzone)';
        } elseif (is_string($value) && is_string($copied) && preg_replace('/\|(url)?attr(?=}})/', '', $copied) === $value) {
            $normalized[] = $field.' (Insert-Tag-Flag)';
        } else {
            $diff[] = $field;
        }
    }

    $note = count($payload).' Felder gleich'.([] === $normalized ? '' : ', von Contao normalisiert: '.implode(', ', $normalized));
    row($table, $type, 'rundlauf', $role, 0 === $exit && [] === $diff ? 'ok' : 'fehler', [] === $diff ? $note : 'abweichend: '.implode(', ', $diff));

    if ('tl_page' === $table) {
        $articles = (int) sql("SELECT COUNT(*) FROM tl_article WHERE pid = $copy")[0][0];
        row($table, $type, 'auto-artikel', $role, $articles > 0 ? 'ok' : 'fehler', "$articles Artikel");
    }

    if (null !== $mailsBefore) {
        $mails = mails();
        $ok = $mailsBefore >= 0 && $mails === $mailsBefore;
        row($table, $type, 'keine-mail', $role, $ok ? 'ok' : 'fehler', $mailsBefore < 0 ? 'Mailpit nicht erreichbar' : "Mailpit $mailsBefore → $mails");
    }

    // Sichtbarkeit: Ausblenden und Einblenden ändern zusammen genau ein Feld. Leer bleibt leer (z. B. a:0:{} → ''):
    // Contaos Bearbeitungs-Callbacks normalisieren so (Newsletter::updateAccount schreibt tl_member.newsletter neu).
    $before = state($table, $copy);
    $rowBefore = fullRow($table, $copy, $columns);
    [$exit, $json] = console(['contao:agent:record:visibility', $table, (string) $copy, '--hide', $operator]);
    $rowHidden = fullRow($table, $copy, $columns);

    if (2 === $exit && str_contains($json['error'] ?? '', 'toggle')) {
        row($table, $type, 'sichtbarkeit', $role, '-', 'kein Umschaltfeld');
    } elseif (0 !== $exit) {
        row($table, $type, 'sichtbarkeit', $role, ...failed($exit, $json, $before, state($table, $copy)));
    } else {
        [$exit2, $json2] = console(['contao:agent:record:visibility', $table, (string) $copy, '--show', $operator]);
        [$status, $evidence] = status($exit2, $json2);
        $rowAfter = fullRow($table, $copy, $columns);
        $toggled = array_values(array_unique([...realChanges($rowBefore, $rowHidden), ...realChanges($rowHidden, $rowAfter)]));
        $normalized = array_diff(array_unique([...$json['changed'] ?? [], ...$json2['changed'] ?? []]), $toggled);

        if ('ok' === $status) {
            [$status, $evidence] = [1 === count($toggled) ? 'ok' : 'fehler', 'geschaltet: '.implode(', ', $toggled).([] === $normalized ? '' : '; leer normalisiert: '.implode(', ', $normalized))];
        }

        row($table, $type, 'sichtbarkeit', $role, $status, $evidence);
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
