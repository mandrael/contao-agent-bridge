<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileUsages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:file:usages', 'Finds where a file or folder is used: direct and indirect references, free-text hints separately (read only).')]
class FileUsagesCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileUsages $usages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'Path below files/ or UUID')
            ->addOptionalOperator();
    }

    protected function handle(InputInterface $input): array
    {
        return $this->usages->usages($this->requireArgument($input, 'file'), $this->optionalOperator($input));
    }
}
