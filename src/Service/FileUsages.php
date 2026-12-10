<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Controller;
use Contao\DC_Table;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\BinaryType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Wo wird eine Datei verwendet? Contao hat dafür keine Anzeige. Verwendung = Verweis auf die UUID des Pfads, aller
 * Nachfahren (Ordner) und aller Vorfahren (Galerien und Downloads verweisen oft auf einen Ordner: „indirekt“).
 * Quellen: alle fileTree-Felder der DCA aller DC_Table-Tabellen, rsce_data (UUID-Text); Freitext getrennt als Hinweise.
 */
class FileUsages
{
    private const MAX_DESCENDANTS = 1000;

    // Treffer je Abfrage; mehr meldet die Antwort als truncated.
    private const LIMIT = 1000;

    // Das Protokoll nennt Pfade ständig und wäre nur Rauschen; Einsendungen zählen schon als Verwendung (LEAD_UPLOADS).
    private const NO_HINTS = ['tl_log', self::LEAD_UPLOADS];

    private const LEAD_UPLOADS = 'tl_lead_data';

    public function __construct(
        private readonly Connection $connection,
        private readonly FileReader $files,
        private readonly FilePath $paths,
        private readonly FileAccess $access,
        private readonly RecordReader $reader,
        #[Autowire(service: 'contao.resource_finder')]
        private readonly object $resourceFinder,
        /** @var array<string, list<string>> Tabelle => Felder (agent_bridge.hidden_file_fields): Dateiverweise ohne inputType */
        #[Autowire(param: 'agent_bridge.hidden_file_fields')]
        private readonly array $hiddenFileFields = [],
    ) {
    }

    /** @var array<string, array<string, Column>>|null */
    private array|null $tables = null;

    private int|null $limit = self::LIMIT;

    /**
     * @return array<string, mixed>
     */
    public function usages(string $ref, string|null $operator): array
    {
        $this->access->enter($operator);
        $row = $this->files->find($ref);
        $targets = $this->targets($row);
        $usages = [];
        $counts = [];
        $truncated = false;
        $visible = [];

        // Tabellen mit dynamischer Elterntabelle (tl_content): Detail je Zeile nach dem Modul der obersten Elterntabelle.
        $detail = function (string $table, int $id) use (&$visible): bool {
            if ($GLOBALS['TL_DCA'][$table]['config']['dynamicPtable'] ?? false) {
                return $this->rowVisible($table, $id);
            }

            return $visible[$table] ??= $this->access->canSeeTable($table);
        };

        $found = $this->collect($targets, $truncated, true);
        // Einsendungen, deren value geschwärzt wird (Token, Passwort, nicht mehr zuzuordnen): wie verborgene Felder.
        $secretLeads = $this->reader->secretLeadRows(array_values(array_map(static fn (array $usage): int => $usage['id'], array_filter($found, static fn (array $usage): bool => self::LEAD_UPLOADS === $usage['table']))));

        foreach ($found as $usage) {
            // Verborgene Felder (Token, doNotShow …) nie nennen, auch nicht als Anzahl: Datensatz, Feld und Datei verrieten
            // den Wert. references() (Löschschutz, Cache) zählt sie weiter. Freigeschaltete Dateifelder (hidden_file_fields)
            // setzt record:update wie ein Dateiauswahl-Feld; ihr Verweis ist kein Geheimnis, solange sie nur das fehlende
            // inputType verbirgt (nicht doNotShow, hideInput, Token-Name).
            $config = $GLOBALS['TL_DCA'][$usage['table']]['fields'][$usage['field']] ?? null;
            $shownFileField = \is_array($config) && \in_array($usage['field'], $this->hiddenFileFields[$usage['table']] ?? [], true) && !RecordReader::flaggedHidden($config) && !RecordReader::isSecretName($usage['field']);

            if (null !== $config && $this->reader->isHidden($usage['table'], $usage['field']) && !$shownFileField) {
                continue;
            }

            if (self::LEAD_UPLOADS === $usage['table'] && ($secretLeads[$usage['id']] ?? true)) {
                continue;
            }

            if ($detail($usage['table'], $usage['id'])) {
                $usages[] = $usage;
            } else {
                $counts[$usage['table']] = ($counts[$usage['table']] ?? 0) + 1;
            }
        }

        usort($usages, static fn (array $a, array $b): int => [$a['via'], $a['table'], $a['id'], $a['field']] <=> [$b['via'], $b['table'], $b['id'], $b['field']]);

        return [
            'path' => $row['path'],
            'uuid' => $targets[bin2hex($row['uuid'])]['uuid'],
            'type' => $row['type'],
            'usages' => $usages,
            // Tabellen und Zeilen, deren Modul der Backend-Benutzer nicht öffnen darf (Redakteure: tl_user und tl_user_group immer): nur die Anzahl.
            'counts' => (object) $counts,
            'hints' => $this->hints($row, $targets, $detail, $truncated),
            'truncated' => $truncated,
        ];
    }

    /**
     * Alle Verweise auf die Datei, ihre Nachfahren (direct) und Vorfahren (indirect), ohne Rechtefilter: für den
     * Löschschutz und die Cache-Invalidierung der Schreibbefehle. Freitext-Hinweise zählen nicht.
     *
     * @param array<string, mixed> $row Zeile aus tl_files
     *
     * @return list<array{table: string, id: int, field: string, via: string, file: string}>
     */
    public function references(array $row): array
    {
        // Ohne Trefferlimit: Löschschutz und Cache-Invalidierung brauchen jeden Verwender.
        $this->limit = null;
        $truncated = false;

        try {
            return $this->collect($this->targets($row), $truncated);
        } finally {
            $this->limit = self::LIMIT;
        }
    }

    /**
     * @param array<string, array{key: string, raw: string, uuid: string, path: string, via: string}> $targets
     *
     * @param bool $public für die Ausgabe: Verweise nur unter Token-Schlüsseln in rsce_data zählen nicht (der Löschschutz
     *                     ruft ohne auf und zählt sie)
     *
     * @return list<array{table: string, id: int, field: string, via: string, file: string}>
     */
    private function collect(array $targets, bool &$truncated, bool $public = false): array
    {
        $binary = array_column($targets, 'raw', 'key');
        $uuids = array_column($targets, 'uuid', 'key');
        $usages = [];

        foreach ($this->tables() as $table => $columns) {
            $found = [];

            $listed = $this->hiddenFileFields[$table] ?? [];

            // Eingetragene Felder auch ohne DCA-Eintrag: die Spalte kann nach dem Entfernen noch Verweise enthalten.
            foreach (($GLOBALS['TL_DCA'][$table]['fields'] ?? []) + array_fill_keys($listed, []) as $field => $config) {
                // Mit eigenem sql speichert Contao physisch, auch wenn targetColumn gesetzt ist (DcaExtractor).
                $virtual = ($config['sql'] ?? null) ? null : ($config['targetColumn'] ?? null);
                $column = $columns[$virtual ?? $field] ?? null;
                $fileTree = 'fileTree' === ($config['inputType'] ?? null);
                // record:update schreibt eingetragene Felder binär (HIDDEN_FILE_EVAL); nach einem Widgetwechsel bleiben solche
                // Altwerte stehen, deshalb immer auch binär suchen.
                $hiddenFile = \in_array($field, $listed, true);

                if (null === $column || (!$fileTree && !$hiddenFile)) {
                    continue;
                }

                $type = $column->getType();
                $textColumn = $type instanceof StringType || $type instanceof TextType;
                // Eingetragene Spalten können UUID-Text aus einer früheren Fassung als fileTree mit eval.binary=false halten.
                $text = ($fileTree && false === ($config['eval']['binary'] ?? null)) || $hiddenFile;

                if (null !== $virtual) {
                    // Virtuelles Feld (5.7): UUID-Text im JSON der Zielspalte, dem Feld zugeordnet.
                    // Mehrfachwerte stehen als serialisierter String im JSON (StringUtil::ensureStringUuids()).
                    $verify = static function (string $value, string $needle) use ($field): bool {
                        $data = (json_decode($value, true) ?: [])[$field] ?? [];
                        $values = \is_string($data) ? StringUtil::deserialize($data, true) : (array) $data;

                        return \in_array($needle, array_map(strtolower(...), array_filter($values, \is_string(...))), true);
                    };
                    array_push($found, ...$this->locate($table, $virtual, $uuids, false, $truncated, 50, (string) $field, $verify, true));

                    continue;
                }

                if ($text) {
                    // eval.binary=false (5.7): UUID als Text gespeichert. Ohne Gleichheitssuche: nach einem Wechsel von Mehrfach- auf
                    // Einfachauswahl kann die Spalte noch serialisierte Listen halten.
                    array_push($found, ...$this->locate($table, (string) $field, $uuids, false, $truncated, 50, fold: true));
                }

                // Contao 5.3 kennt eval.binary nicht und speichert binär; eine Textspalte nähme Binärwerte nicht an.
                if (!$text || $hiddenFile || !$textColumn) {
                    $single = $type instanceof BinaryType && 16 === $column->getLength();
                    array_push($found, ...$this->locate($table, (string) $field, $binary, $single, $truncated, $single ? 500 : 50));
                }
            }

            if (isset($columns['rsce_data'])) {
                $verify = $public ? static fn (string $value, string $needle): bool => str_contains(strtolower((string) RecordReader::redactSecretJson($value)), $needle) : null;
                array_push($found, ...$this->locate($table, 'rsce_data', $uuids, false, $truncated, 50, null, $verify, true));
            }

            // terminal42/contao-leads: Uploads einer Einsendung als UUID-Text in value (mehrere serialisiert); PurgeCron löscht
            // sie mit leadPurgeUploads selbst. Verwendung wie ein fileTree, auch für den Löschschutz.
            if (self::LEAD_UPLOADS === $table && isset($columns['value'])) {
                array_push($found, ...$this->locate($table, 'value', $uuids, false, $truncated, 50, fold: true));
            }

            foreach ($found as [$id, $key, $field]) {
                $usages[] = ['table' => $table, 'id' => $id, 'field' => $field, 'via' => $targets[$key]['via'], 'file' => $targets[$key]['path']];
            }
        }

        return $usages;
    }

    /**
     * Freitext-Hinweise (Pfad und UUID-Text von Datei und Nachfahren, nicht der Vorfahren), nur aus sichtbaren Zeilen.
     *
     * @param array<string, mixed>                                                                     $row
     * @param array<string, array{key: string, raw: string, uuid: string, path: string, via: string}> $targets
     * @param \Closure(string, int): bool                                                               $detail
     *
     * @return list<array<string, mixed>>
     */
    private function hints(array $row, array $targets, \Closure $detail, bool &$truncated): array
    {
        $text = ['p:'.$row['path'] => $row['path']];

        foreach ($targets as $target) {
            if ('direct' === $target['via']) {
                $text['u:'.$target['key']] = $target['uuid'];
            }
        }

        $hints = [];

        foreach ($this->tables() as $table => $columns) {
            $dynamic = (bool) ($GLOBALS['TL_DCA'][$table]['config']['dynamicPtable'] ?? false);

            if (\in_array($table, self::NO_HINTS, true) || (!$dynamic && !$this->access->canSeeTable($table))) {
                continue;
            }

            foreach ($GLOBALS['TL_DCA'][$table]['fields'] ?? [] as $field => $config) {
                $type = ($columns[$field] ?? null)?->getType();

                if (null !== ($config['targetColumn'] ?? null) || !\in_array($config['inputType'] ?? null, ['text', 'textarea'], true) || !($type instanceof StringType || $type instanceof TextType) || $this->reader->isHidden($table, (string) $field)) {
                    continue;
                }

                foreach ($this->locate($table, (string) $field, $text, false, $truncated, 50) as [$id, $key]) {
                    if ($detail($table, $id)) {
                        $hints[] = ['table' => $table, 'id' => $id, 'field' => $field, 'match' => 'p' === $key[0] ? 'path' : 'uuid', 'file' => 'p' === $key[0] ? $row['path'] : $targets[substr($key, 2)]['path']];
                    }
                }
            }
        }

        return $hints;
    }

    /**
     * Die Datei selbst und ihre Nachfahren (direkt) sowie ihre Vorfahren (indirekt), je mit Binär-UUID.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, array{key: string, raw: string, uuid: string, path: string, via: string}>
     */
    private function targets(array $row): array
    {
        $rows = [['via' => 'direct'] + $row];

        if ('folder' === $row['type']) {
            $children = $this->connection->fetchAllAssociative('SELECT uuid, path FROM tl_files WHERE path LIKE ? LIMIT '.(self::MAX_DESCENDANTS + 1), [addcslashes($row['path'], '%_\\').'/%']);

            if (\count($children) > self::MAX_DESCENDANTS) {
                throw new AgentException('invalid_input', \sprintf('Folder "%s" holds more than %d entries; ask for its subfolders separately.', $row['path'], self::MAX_DESCENDANTS));
            }

            array_push($rows, ...array_map(static fn (array $child): array => ['via' => 'direct'] + $child, $children));
        }

        // Vorfahren: jeder Elternpfad unterhalb von files/ (files/ selbst hat keinen Eintrag).
        for ($path = \dirname($row['path']); str_starts_with($path, $this->paths->uploadPath().'/'); $path = \dirname($path)) {
            $parent = $this->connection->fetchAssociative('SELECT uuid, path FROM tl_files WHERE path = ?', [$path]);

            if (false !== $parent) {
                $rows[] = ['via' => 'indirect'] + $parent;
            }
        }

        $targets = [];

        foreach ($rows as $target) {
            $key = bin2hex($target['uuid']);
            $targets[$key] = ['key' => $key, 'raw' => $target['uuid'], 'uuid' => $this->uuidText($key), 'path' => $target['path'], 'via' => $target['via']];
        }

        return $targets;
    }

    /**
     * Zeilen, in deren Spalte einer der Suchwerte vorkommt: einzelne Binär-UUIDs per Gleichheit, Listen und Text per LOCATE.
     *
     * @param array<string, string> $needles Schlüssel => Suchwert (Bytes)
     *
     * @param \Closure(string, string): bool|null $verify prüft den Treffer genauer (virtuelle Felder: JSON-Schlüssel)
     *
     * @return list<array{int, string, string}> Datensatz-ID, Schlüssel des Suchwerts, Feld
     */
    private function locate(string $table, string $column, array $needles, bool $equal, bool &$truncated, int $chunk, string|null $field = null, \Closure|null $verify = null, bool $fold = false): array
    {
        $quote = $this->connection->quoteIdentifier(...);
        // UUID-Text (Nadeln klein): Großschreibung aus Importen oder fremden Schreibern zählt mit.
        // CONVERT: LOWER() ändert Binärstrings (BLOB, BINARY) nicht.
        $subject = $fold ? 'LOWER(CONVERT('.$quote($column).' USING utf8mb4))' : $quote($column);
        $found = [];

        foreach (array_chunk($needles, $chunk, true) as $part) {
            $match = $equal
                ? $subject.' IN ('.implode(', ', array_fill(0, \count($part), 'UNHEX(?)')).')'
                : implode(' OR ', array_fill(0, \count($part), 'LOCATE(UNHEX(?), '.$subject.') > 0'));

            $rows = $this->connection->fetchAllAssociative('SELECT id, '.$quote($column).' AS value FROM '.$quote($table).' WHERE '.$match.(null === $this->limit ? '' : ' LIMIT '.$this->limit), array_map(bin2hex(...), array_values($part)));
            $truncated = $truncated || $this->limit === \count($rows);

            foreach ($rows as $row) {
                foreach ($part as $key => $needle) {
                    if ($verify ? $verify((string) $row['value'], $needle) : str_contains($fold ? strtolower((string) $row['value']) : (string) $row['value'], $needle)) {
                        $found[] = [(int) $row['id'], (string) $key, $field ?? $column];
                    }
                }
            }
        }

        return $found;
    }

    private function rowVisible(string $table, int $id): bool
    {
        $row = $this->connection->fetchAssociative('SELECT ptable, pid FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id]);
        // Ohne Elterntabelle gilt bei tl_content der Artikel (Standard), sonst keine Freigabe.
        $ptable = false === $row ? '' : (string) ($row['ptable'] ?: ('tl_content' === $table ? 'tl_article' : ''));

        return $this->access->canSeeTable($table, '' === $ptable ? '' : (string) $this->reader->rootPtable($table, $ptable, (int) $row['pid']));
    }

    /**
     * DC_Table-Tabellen mit Spalten, wie der Installer sie kennt: alle DCA-Dateien erster Ebene aller Bundles.
     * Auch für die Verwender von Benachrichtigungen (NotificationUsages).
     *
     * @return array<string, array<string, Column>> Tabelle => Spalten nach echtem Namen
     */
    public function tables(): array
    {
        if (null !== $this->tables) {
            return $this->tables;
        }

        $names = [];

        foreach ($this->resourceFinder->findIn('dca')->depth(0)->files()->name('*.php') as $file) {
            $names[] = $file->getBasename('.php');
        }

        $names = array_unique($names);
        sort($names);
        $schema = $this->connection->createSchemaManager();
        $tables = [];

        foreach ($names as $table) {
            Controller::loadDataContainer($table);

            // Auch Unterklassen von DC_Table (eigene Treiber von Erweiterungen).
            if (!is_a((string) ($GLOBALS['TL_DCA'][$table]['config']['dataContainer'] ?? ''), DC_Table::class, true) || !$schema->tablesExist([$table])) {
                continue;
            }

            foreach ($schema->listTableColumns($table) as $column) {
                $tables[$table][$column->getName()] = $column;
            }

            if (!isset($tables[$table]['id'])) {
                unset($tables[$table]);
            }
        }

        return $this->tables = $tables;
    }

    private function uuidText(string $hex): string
    {
        return strtolower(substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20));
    }
}
