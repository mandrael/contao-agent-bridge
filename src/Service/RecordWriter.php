<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Service;

use Contao\Config;
use Contao\Controller;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Date;
use Contao\DC_Table;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Mandrael\ContaoAgentCliBundle\AgentException;
use Mandrael\ContaoAgentCliBundle\Backend\BackendContext;
use Mandrael\ContaoAgentCliBundle\Backend\DcAgent;
use Mandrael\ContaoAgentCliBundle\Backend\DryRunStop;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Schreibt Datensätze über den Speicherweg des Backends (DC_Table): Widgets, save_callback, onsubmit_callback,
 * Versionen, Protokoll und Cache-Tags laufen wie bei einer Bearbeitung im Backend.
 */
class RecordWriter
{
    private const BLOCKED_TABLES = ['tl_user', 'tl_user_group'];

    // Struktur ändert sich nur über create/move, nie über update.
    private const BLOCKED_FIELDS = ['id', 'pid', 'ptable', 'sorting', 'tstamp'];

    // Widgets, die ihren Wert als serialisiertes Array speichern.
    private const ARRAY_WIDGETS = ['inputUnit', 'imageSize', 'trbl', 'timePeriod', 'keyValueWizard', 'listWizard', 'optionWizard', 'tableWizard', 'moduleWizard', 'sectionWizard', 'metaWizard', 'checkboxWizard'];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly BackendContext $backend,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    public function update(string $table, int $id, array $values, string $operator, bool $dryRun = false): array
    {
        // Erst der Operator, dann jeder Datenbankzugriff: ein unbekannter Operator erfährt nichts über Tabellen und IDs.
        $this->backend->assertOperator($operator);

        if ([] === $values) {
            throw new AgentException('invalid_input', 'No values given.');
        }

        $before = $this->fetchRow($table, $id);

        // BE_MOD ist erst nach der Initialisierung bekannt; die DCA wird dagegen erst mit dem Backend-Request geladen.
        $this->framework->initialize();

        $request = $this->backend->enter($operator, [
            'do' => $this->moduleFor($table, $before['ptable'] ?? null),
            'table' => $table,
            'act' => 'edit',
            'id' => $id,
        ]);

        Controller::loadDataContainer($table);
        System::loadLanguageFile('default');

        if (DC_Table::class !== ($GLOBALS['TL_DCA'][$table]['config']['dataContainer'] ?? null)) {
            throw new AgentException('invalid_input', \sprintf('Table "%s" is not edited with DC_Table.', $table));
        }

        $request->request->replace(['FORM_SUBMIT' => $table] + $this->toPost($table, $values));

        try {
            $result = $this->connection->transactional(function () use ($table, $id, $values, $dryRun, $operator, $before): array {
                // Im Konstruktor laufen onload_callbacks; auch sie gehören in die Transaktion und unter die Rechteprüfung.
                $dc = new DcAgent($table);
                $dc->requestedFields = array_keys($values);
                $dc->dryRun = $dryRun;

                try {
                    $dc->edit($id);
                } catch (DryRunStop) {
                    // Probelauf: Widgets und save_callback sind gelaufen, submit() hat vor dem UPDATE angehalten.
                    // Zurückrollen, weil Versions::initialize() schon eine Ausgangsversion angelegt haben kann.
                    $changed = array_values(array_diff(array_keys($dc->pendingValues), ['tstamp']));

                    throw new DryRunRollback($this->result($table, $id, $changed, $dc->pendingValues + $before, $before, true));
                } catch (RedirectResponseException $e) {
                    // Das Backend leitet nach erfolgreichem Speichern weiter. Eine Weiterleitung vor dem Abschluss
                    // von submit() (z. B. aus einem save_callback) ist kein Erfolg.
                    if (!$dc->submitted) {
                        throw new AgentException('callback_response', 'A callback redirected before the record was saved: '.$e->getMessage());
                    }

                    $after = $this->fetchRow($table, $id);
                    $changed = array_values(array_diff(array_keys(array_filter($after, static fn ($value, $field) => $value !== ($before[$field] ?? null), ARRAY_FILTER_USE_BOTH)), ['tstamp']));

                    if ([] !== $changed) {
                        $this->logger->info(\sprintf('contao-agent-cli: operator "%s" updated %s.id=%d (%s)', $operator, $table, $id, implode(', ', $changed)));
                    }

                    return $this->result($table, $id, $changed, $after, $before, false);
                }

                throw new AgentException('validation', 'The record was not saved.', $dc->fieldErrors ?: ['_record' => $this->messages()]);
            });
        } catch (DryRunRollback $e) {
            $result = $e->result;
        } catch (AccessDeniedException $e) {
            throw new AgentException('denied', $e->getMessage());
        } catch (RetryableException $e) {
            // Gleichzeitige Schreibvorgänge können sich in tl_version/tl_log sperren; der Rollback ist vollständig.
            throw new AgentException('conflict', 'Concurrent write was rolled back, retry the command: '.$e->getMessage());
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(string $table, int $id): array
    {
        if (\in_array($table, self::BLOCKED_TABLES, true)) {
            throw new AgentException('denied', \sprintf('Table "%s" cannot be written by agents.', $table));
        }

        if (!preg_match('/^tl_[a-z0-9_]+$/', $table) || !$this->connection->createSchemaManager()->tablesExist([$table])) {
            throw new AgentException('not_found', \sprintf('Table "%s" does not exist.', $table));
        }

        $row = $this->connection->fetchAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id]);

        if (false === $row) {
            throw new AgentException('not_found', \sprintf('Record %s.id=%d does not exist.', $table, $id));
        }

        return $row;
    }

    /**
     * Backend-Modul (do) zur Tabelle; bei Inhaltselementen entscheidet die Elterntabelle (article, news, calendar …).
     */
    private function moduleFor(string $table, string|null $ptable): string
    {
        foreach ($GLOBALS['BE_MOD'] ?? [] as $modules) {
            foreach ($modules as $name => $module) {
                $tables = $module['tables'] ?? [];

                if (\in_array($table, $tables, true) && (!$ptable || \in_array($ptable, $tables, true))) {
                    return (string) $name;
                }
            }
        }

        throw new AgentException('invalid_input', \sprintf('No backend module edits table "%s"%s.', $table, $ptable ? ' with parent table "'.$ptable.'"' : ''));
    }

    /**
     * JSON-Werte in das Format, das die Backend-Widgets per POST erwarten.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function toPost(string $table, array $values): array
    {
        $post = [];

        foreach ($values as $field => $value) {
            $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;

            if (null === $config) {
                throw new AgentException('unknown_field', \sprintf('Field "%s.%s" does not exist.', $table, $field), [$field => 'unknown']);
            }

            if (\in_array($field, self::BLOCKED_FIELDS, true) || 'password' === ($config['inputType'] ?? null)) {
                throw new AgentException('denied', \sprintf('Field "%s.%s" cannot be written by update.', $table, $field), [$field => 'blocked']);
            }

            $rgxp = $config['eval']['rgxp'] ?? null;

            // Datumsfelder: Zeitstempel in das konfigurierte Eingabeformat umwandeln, Zeichenketten unverändert lassen.
            if (\is_int($value) && \in_array($rgxp, ['date', 'time', 'datim'], true)) {
                $value = Date::parse(Config::get($rgxp.'Format'), $value);
            }

            $post[$field] = self::scalarToPost($value);
        }

        return $post;
    }

    private static function scalarToPost(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::scalarToPost(...), $value),
            \is_bool($value) => $value ? '1' : '',
            null === $value => '',
            default => (string) $value,
        };
    }

    /**
     * @param list<string>        $changed
     * @param array<string, mixed> $row
     * @param array<string, mixed> $before
     *
     * @return array<string, mixed>
     */
    private function result(string $table, int $id, array $changed, array $row, array $before, bool $dryRun): array
    {
        $values = [];

        foreach ($changed as $field) {
            $values[$field] = $this->decodeField($table, $field, $row[$field] ?? null);
        }

        return [
            'table' => $table,
            'id' => $id,
            'changed' => $changed,
            // Beim Probelauf entsteht keine Version; der Fingerabdruck beschreibt dann den unveränderten Stand.
            'version' => $dryRun ? null : $this->latestVersion($table, $id),
            'fingerprint' => sha1(serialize($dryRun ? $before : $row)),
            'values' => (object) $values,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * Gespeicherten Wert für JSON lesbar machen: binäre UUIDs als Text, serialisierte Arrays nur bei Feldern,
     * die laut DCA Arrays speichern (ein Textfeld mit serialisiertem Inhalt bleibt Text).
     */
    private function decodeField(string $table, string $field, mixed $value): mixed
    {
        if (!\is_string($value)) {
            return $value;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return 16 === \strlen($value) ? StringUtil::binToUuid($value) : base64_encode($value);
        }

        $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [];
        $storesArray = ($config['eval']['multiple'] ?? false) || \in_array($config['inputType'] ?? null, self::ARRAY_WIDGETS, true);

        if ($storesArray && str_starts_with($value, 'a:')) {
            $array = @unserialize($value, ['allowed_classes' => false]);

            if (\is_array($array)) {
                return array_map(static fn ($item) => \is_string($item) && !mb_check_encoding($item, 'UTF-8') && 16 === \strlen($item) ? StringUtil::binToUuid($item) : $item, $array);
            }
        }

        return $value;
    }

    private function latestVersion(string $table, int $id): int|null
    {
        $version = $this->connection->fetchOne('SELECT MAX(version) FROM tl_version WHERE fromTable = ? AND pid = ?', [$table, $id]);

        return null === $version || false === $version ? null : (int) $version;
    }

    private function messages(): string
    {
        $messages = \Contao\Message::generateUnwrapped(null, true);

        return trim(html_entity_decode(strip_tags($messages), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: 'unknown reason';
    }
}

/**
 * @internal Trägt das Ergebnis des Probelaufs aus der Transaktion, die dabei zurückgerollt wird.
 */
final class DryRunRollback extends \RuntimeException
{
    /**
     * @param array<string, mixed> $result
     */
    public function __construct(public readonly array $result)
    {
        parent::__construct('dry run');
    }
}
