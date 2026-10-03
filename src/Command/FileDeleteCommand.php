<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:file:delete', 'Deletes a file or folder permanently like the backend; refused while it is in use.')]
class FileDeleteCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'Path below files/ or UUID')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Delete even if the file, its content or a folder containing it is in use')
            ->addOption('recursive', null, InputOption::VALUE_NONE, 'Delete a folder with its content')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        $file = $this->requireArgument($input, 'file');

        return $this->writer->delete($file, (bool) $input->getOption('force'), (bool) $input->getOption('recursive'), (bool) $input->getOption('dry-run'), $this->operator($input));
    }
}
