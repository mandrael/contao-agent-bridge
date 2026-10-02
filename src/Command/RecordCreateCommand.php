<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('contao:agent:record:create', 'Creates a record at a position and saves it through the backend save path (values as JSON object on stdin).')]
class RecordCreateCommand extends AbstractAgentCommand
{
    public function __construct(private readonly RecordWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('table', InputArgument::OPTIONAL, 'Table, e.g. tl_content')
            ->addPositionOptions()
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->create(
            $this->table($input),
            $this->readJson($input),
            $this->position($input),
            $this->ptable($input),
            $this->operator($input),
            (bool) $input->getOption('dry-run'),
        );
    }
}
