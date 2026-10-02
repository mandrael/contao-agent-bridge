<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:record:list', 'Lists records of a table with equality filters (read only).')]
class RecordListCommand extends AbstractAgentCommand
{
    public function __construct(private readonly RecordReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('table', InputArgument::OPTIONAL, 'Table, e.g. tl_content')
            ->addOption('where', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Filter column=value (repeatable, all must match)')
            ->addOption('fields', null, InputOption::VALUE_REQUIRED, 'Comma-separated columns (default: id, pid, ptable, sorting, type, title, ...)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of rows (1-1000)', '100');
    }

    protected function handle(InputInterface $input): array
    {
        $where = [];

        foreach ($input->getOption('where') as $filter) {
            if (!preg_match('/^(\w+)=(.*)$/s', (string) $filter, $match)) {
                throw new AgentException('invalid_input', 'Option --where must be column=value.');
            }

            $where[$match[1]] = $match[2];
        }

        $fields = $input->getOption('fields');

        if (null !== $fields && !preg_match('/^\w+(,\w+)*$/', (string) $fields)) {
            throw new AgentException('invalid_input', 'Option --fields must be a comma-separated list of columns.');
        }

        $limit = (string) $input->getOption('limit');

        if (!preg_match('/^[1-9][0-9]{0,3}$/', $limit) || (int) $limit > 1000) {
            throw new AgentException('invalid_input', 'Option --limit must be between 1 and 1000.');
        }

        return $this->reader->list($this->table($input), $where, null === $fields ? null : explode(',', (string) $fields), (int) $limit);
    }
}
