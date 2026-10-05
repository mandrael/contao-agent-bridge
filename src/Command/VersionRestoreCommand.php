<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:version:restore', 'Restores a stored version of a record like the backend version menu.')]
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
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Restore even if columns added after the version would be reset to empty (reset_fields); tl_member: even with an open e-mail change link; tl_form: restore other lead settings')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->restoreVersion($this->table($input), $this->recordId($input), $this->recordId($input, 'version'), $this->operator($input), (bool) $input->getOption('publish'), (bool) $input->getOption('dry-run'), (bool) $input->getOption('force'));
    }
}
