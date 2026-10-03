<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\TemplateReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:template:list', 'Lists .html5 and .html.twig templates below templates/ with SHA-256, size and whether they override a core template; admin operators only (read only).')]
class TemplateListCommand extends AbstractAgentCommand
{
    public function __construct(private readonly TemplateReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label of an admin');
    }

    protected function handle(InputInterface $input): array
    {
        return $this->reader->list($this->operator($input));
    }
}
