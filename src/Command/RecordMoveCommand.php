<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:record:move', 'Moves a record to another position like cut and paste in the backend.')]
class RecordMoveCommand extends AbstractAgentCommand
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
            ->addPositionOptions()
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it')
            ->addWriteOptions(dryRun: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->move(
            $this->table($input),
            $this->recordId($input),
            $this->position($input),
            $this->ptable($input),
            $this->operator($input),
            $this->ifMatch($input),
            (bool) $input->getOption('publish'),
        );
    }
}
