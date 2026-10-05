<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:undo', 'Restores deleted records from an undo entry with their original IDs.')]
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
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Restore even if the undo entry holds columns that no longer exist (their values are lost for good), or restores a form with an active lead retention period')
            ->addWriteOptions(dryRun: false, ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->undo($this->recordId($input, 'undo-id'), $this->operator($input), (bool) $input->getOption('publish'), (bool) $input->getOption('force'));
    }
}
