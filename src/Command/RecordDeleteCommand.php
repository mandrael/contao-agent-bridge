<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:record:delete', 'Deletes a record with its children like the backend; returns the undo ID and the cascade (rows deleted with it); --dry-run reports the cascade and rolls back.')]
class RecordDeleteCommand extends AbstractAgentCommand
{
    public function __construct(private readonly RecordWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('table', InputArgument::OPTIONAL, 'Table, e.g. tl_content')
            ->addArgument('id', InputArgument::OPTIONAL, 'Record ID')
            ->addWriteOptions();
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->delete($this->table($input), $this->recordId($input), $this->operator($input), $this->ifMatch($input), (bool) $input->getOption('dry-run'));
    }
}
