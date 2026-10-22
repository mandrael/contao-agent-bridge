<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:version:list', 'Lists the stored versions of a record (read only).')]
class VersionListCommand extends AbstractAgentCommand
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RecordReader $reader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('table', InputArgument::OPTIONAL, 'Table, e.g. tl_content')
            ->addArgument('id', InputArgument::OPTIONAL, 'Record ID');
    }

    protected function handle(InputInterface $input): array
    {
        $table = $this->table($input);
        $id = $this->recordId($input);

        // Wie record:get: Versionen (Beschreibung, Benutzername) sind Kopien; gesperrte Tabellen bleiben gesperrt.
        $this->reader->assertTable($table);

        if (\in_array($table, RecordReader::UNREADABLE_TABLES, true)) {
            throw new AgentException('denied', \sprintf('Table "%s" holds copies of other records or tokens and is not readable by agents.', $table));
        }

        $versions = $this->connection->fetchAllAssociative(
            'SELECT version, tstamp, username, active, description FROM tl_version WHERE fromTable = ? AND pid = ? ORDER BY version',
            [$table, $id],
        );

        return [
            'table' => $table,
            'id' => $id,
            'versions' => array_map(static fn (array $row): array => [
                'version' => (int) $row['version'],
                'tstamp' => (int) $row['tstamp'],
                'username' => $row['username'],
                'active' => (bool) $row['active'],
                'description' => $row['description'],
            ], $versions),
        ];
    }
}
