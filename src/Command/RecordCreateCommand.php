<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:record:create', 'Creates a record at a position and saves it through the backend save path (values as JSON object on stdin).')]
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
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it')
            ->addOption('force', null, InputOption::VALUE_NONE, 'tl_member: save even if Contao creates newsletter subscriptions by SQL (field newsletter, no undo); tl_autolink: allow a regular expression; tables with virtual fields (Contao 5.7): save even if stored JSON keys without a field definition are dropped; tl_form: create with an active lead retention period (terminal42/contao-leads deletes submissions)')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->create(
            $this->table($input),
            $this->readJson($input, true),
            $this->position($input),
            $this->ptable($input),
            $this->operator($input),
            (bool) $input->getOption('dry-run'),
            (bool) $input->getOption('publish'),
            (bool) $input->getOption('force'),
        );
    }
}
