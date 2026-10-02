<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('contao:agent:record:update', 'Updates a record through the backend save path (values as JSON object on stdin).')]
class RecordUpdateCommand extends AbstractAgentCommand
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
            ->addWriteOptions();
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->update(
            $this->requireArgument($input, 'table', '/^tl_[a-z0-9_]+$/'),
            (int) $this->requireArgument($input, 'id', '/^[1-9][0-9]{0,9}$/'),
            $this->readJson($input),
            $this->operator($input),
            (bool) $input->getOption('dry-run'),
        );
    }
}
