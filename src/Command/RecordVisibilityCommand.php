<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:record:visibility', 'Shows or hides a record (invisible/published toggle field of the table).')]
class RecordVisibilityCommand extends AbstractAgentCommand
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
            ->addOption('show', null, InputOption::VALUE_NONE, 'Make the record visible')
            ->addOption('hide', null, InputOption::VALUE_NONE, 'Hide the record')
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it')
            ->addOption('force', null, InputOption::VALUE_NONE, 'tl_member: save even if Contao changes newsletter subscriptions by SQL (no undo) or the login name follows the e-mail; tables with virtual fields (Contao 5.7): save even if stored JSON keys without a field definition are dropped; tl_comments: save even if subscribers get a mail (publishing, reply)')
            ->addWriteOptions();
    }

    protected function handle(InputInterface $input): array
    {
        if ($input->getOption('show') === $input->getOption('hide')) {
            throw new AgentException('invalid_input', 'Exactly one of --show or --hide is required.');
        }

        return $this->writer->setVisibility(
            $this->table($input),
            $this->recordId($input),
            (bool) $input->getOption('show'),
            $this->operator($input),
            (bool) $input->getOption('dry-run'),
            $this->ifMatch($input),
            (bool) $input->getOption('publish'),
            (bool) $input->getOption('force'),
        );
    }
}
