<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('contao:agent:undo', 'Restores deleted records from an undo entry with their original IDs.')]
class UndoCommand extends AbstractAgentCommand
{
    public function __construct(private readonly RecordWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('undo-id', InputArgument::OPTIONAL, 'Undo ID from record:delete')
            ->addWriteOptions(dryRun: false, ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->undo($this->recordId($input, 'undo-id'), $this->operator($input));
    }
}
