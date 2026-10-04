<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\TemplateWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:template:restore', 'Restores a template byte for byte from a backup ID of template:put, only if the file is still as the bridge wrote it; admin operators only, only while the switch is open.')]
class TemplateRestoreCommand extends AbstractAgentCommand
{
    public function __construct(private readonly TemplateWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('backup', InputArgument::OPTIONAL, 'Backup ID from template:put, e.g. 20261004T120000-0123abcd')
            ->addWriteOptions(dryRun: false, ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->restore($this->requireArgument($input, 'backup'), $this->operator($input));
    }
}
