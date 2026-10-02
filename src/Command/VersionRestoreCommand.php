<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('contao:agent:version:restore', 'Restores a stored version of a record like the backend version menu.')]
class VersionRestoreCommand extends AbstractAgentCommand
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
            ->addArgument('version', InputArgument::OPTIONAL, 'Version number from version:list')
            ->addWriteOptions(dryRun: false, ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->restoreVersion($this->table($input), $this->recordId($input), $this->recordId($input, 'version'), $this->operator($input));
    }
}
