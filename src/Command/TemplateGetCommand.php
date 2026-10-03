<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\TemplateReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:template:get', 'Reads a template below templates/: content, SHA-256 and the core template it overrides; admin operators only (read only).')]
class TemplateGetCommand extends AbstractAgentCommand
{
    public function __construct(private readonly TemplateReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path below templates/, e.g. templates/ce_text.html5')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label of an admin')
            ->addOption('with-core', null, InputOption::VALUE_NONE, 'Include the content of the core template');
    }

    protected function handle(InputInterface $input): array
    {
        return $this->reader->get($this->requireArgument($input, 'path'), $this->operator($input), (bool) $input->getOption('with-core'));
    }
}
