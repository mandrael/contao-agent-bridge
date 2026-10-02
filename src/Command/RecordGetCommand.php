<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\Describer;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:record:get', 'Reads a record in the format record:create and record:update accept, with fingerprint (read only).')]
class RecordGetCommand extends AbstractAgentCommand
{
    public function __construct(
        private readonly RecordReader $reader,
        private readonly Describer $describer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('table', InputArgument::OPTIONAL, 'Table, e.g. tl_content')
            ->addArgument('id', InputArgument::OPTIONAL, 'Record ID')
            ->addOption('palette', null, InputOption::VALUE_NONE, 'Only the fields of the active palette the user may edit (payload for record:create/update)')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label (required with --palette)');
    }

    protected function handle(InputInterface $input): array
    {
        if ($input->getOption('palette')) {
            return $this->describer->recordPalette($this->table($input), $this->recordId($input), $this->operator($input));
        }

        return $this->reader->get($this->table($input), $this->recordId($input));
    }
}
