<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:file:move', 'Moves and/or renames a file or folder like the backend; the UUID stays.')]
class FileMoveCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('from', InputArgument::OPTIONAL, 'Path below files/ or UUID')
            ->addArgument('to', InputArgument::OPTIONAL, 'New path below files/ (folder and name)')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        $from = $this->requireArgument($input, 'from');

        return $this->writer->move($from, $this->requireArgument($input, 'to'), (bool) $input->getOption('dry-run'), $this->operator($input));
    }
}
