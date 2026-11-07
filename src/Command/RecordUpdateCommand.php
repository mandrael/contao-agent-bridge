<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:record:update', 'Updates a record through the backend save path (values as JSON object on stdin).')]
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
            ->addOption('publish', null, InputOption::VALUE_NONE, 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it')
            ->addOption('force', null, InputOption::VALUE_NONE, 'tl_member: save even if Contao changes newsletter subscriptions by SQL (no undo), an open e-mail change link exists or the login name follows the e-mail; tl_autolink: allow a regular expression; tables with virtual fields (Contao 5.7): save even if stored JSON keys without a field definition are dropped; tl_form: change the lead settings (terminal42/contao-leads deletes submissions); tl_comments: save even if subscribers get a mail (publishing, reply)')
            ->addWriteOptions();
    }

    protected function handle(InputInterface $input): array
    {
        return $this->writer->update(
            $this->table($input),
            $this->recordId($input),
            $this->readJson($input, true),
            $this->operator($input),
            (bool) $input->getOption('dry-run'),
            $this->ifMatch($input),
            (bool) $input->getOption('publish'),
            (bool) $input->getOption('force'),
        );
    }
}
