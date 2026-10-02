<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\AgentException;
use Mandrael\ContaoAgentCliBundle\Service\Describer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('contao:agent:describe', 'Describes allowed types and the fields of a palette with input format and options (read only).')]
class DescribeCommand extends AbstractAgentCommand
{
    public function __construct(private readonly Describer $describer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('table', InputArgument::OPTIONAL, 'Table, e.g. tl_content')
            ->addOption('types', null, InputOption::VALUE_NONE, 'List the content element, module and form field types the user may use')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Palette to describe (tl_content: the element type)')
            ->addOption('ptable', null, InputOption::VALUE_REQUIRED, 'Parent table (tl_content: default tl_article)')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label, mapped to a backend user by contao_agent_cli.operators');
    }

    protected function handle(InputInterface $input): array
    {
        if ($input->getOption('types')) {
            return $this->describer->types($this->operator($input));
        }

        $type = $input->getOption('type');

        if (null !== $type && !preg_match('/^\w+$/', (string) $type)) {
            throw new AgentException('invalid_input', 'Option --type must be a palette name.');
        }

        return $this->describer->table($this->table($input), null === $type ? null : (string) $type, $this->ptable($input), $this->operator($input));
    }
}
