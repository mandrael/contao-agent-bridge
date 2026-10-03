<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:file:mkdir', 'Creates a folder below files/ like the backend file manager, nested folders included.')]
class FileMkdirCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'New folder below files/, e.g. files/media/2026')
            ->addOption('public', null, InputOption::VALUE_NONE, 'Make the new (deepest) folder public; below a public folder it is public anyway')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->mkdir($this->requireArgument($input, 'path'), (bool) $input->getOption('public'), (bool) $input->getOption('dry-run'), $this->operator($input));
    }
}
