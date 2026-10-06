<?php

declare(strict_types=1);

/*
 * Fügt die Segment-Ausgaben der Matrix zusammen (Aufruf aus tests/live/run.sh): php merge.php <ausgabe.tsv> <segment.tsv>...
 * Reihenfolge der Dateien = Reihenfolge der Zeilen. Zeilenschlüssel: Tabelle, Typ, Operation, Version, Rolle; ein doppelter
 * Schlüssel bedeutet, dass sich Segmente überlappen (Exit 1). Eine fehlt-Zeile entfällt, wenn ein anderes Segment für denselben
 * Grundtyp eine Messzeile hat (jedes Segment kennt nur die eigenen Zeilen).
 */

[, $out, $files] = [$argv[0], $argv[1] ?? '', array_slice($argv, 2)];

if ('' === $out || [] === $files) {
    fwrite(STDERR, "Aufruf: php merge.php <ausgabe.tsv> <segment.tsv>...\n");
    exit(2);
}

const SCAFFOLD = ['-', 'version-restore', 'aufraeumen', 'aufraeumen-ende', 'zustand', 'vorlauf-sweep', 'fixture'];

$base = static fn (string $table, string $type): string => 'tl_page' === $table && '-' === $type ? 'regular' : (string) strtok($type, ' ');
$rows = [];
$seen = [];
$duplicates = [];
$have = [];

foreach ($files as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $c = explode("\t", $line);

        if (7 !== count($c)) {
            fwrite(STDERR, "$file: Zeile mit ".count($c)." statt 7 Spalten: ".mb_substr($line, 0, 120)."\n");
            exit(1);
        }

        $key = implode("\t", array_slice($c, 0, 5));
        isset($seen[$key]) && $duplicates[] = $key;
        $seen[$key] = true;
        $rows[] = $c;

        if ('fehlt' !== $c[5] && '-' !== $c[0] && !in_array($c[2], SCAFFOLD, true)) {
            $have[$c[3]][$c[0]][$base($c[0], $c[1])] = true;
        }
    }
}

if ([] !== $duplicates) {
    fwrite(STDERR, "Doppelte Zeilenschlüssel (Segmente überlappen):\n".implode("\n", array_slice($duplicates, 0, 20))."\n");
    exit(1);
}

$result = ["tabelle\ttyp\toperation\tversion\trolle\tstatus\tnachweis\n"];
$dropped = 0;

foreach ($rows as $c) {
    if ('fehlt' === $c[5] && '-' === $c[2] && isset($have[$c[3]][$c[0]][$base($c[0], $c[1])])) {
        ++$dropped;

        continue;
    }

    $result[] = implode("\t", $c)."\n";
}

file_put_contents($out, implode('', $result));
fwrite(STDERR, count($rows).' Zeilen gelesen, '.$dropped.' fehlt-Zeilen mit Messzeile in anderem Segment verworfen, '.(count($result) - 1)." geschrieben\n");
