<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\Service\PageAnchors;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('contao:agent:page:anchors', 'Lists the anchors (HTML IDs) of a page for deep links (read only).')]
class PageAnchorsCommand extends AbstractAgentCommand
{
    public function __construct(private readonly PageAnchors $anchors)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('page', InputArgument::OPTIONAL, 'Page ID or alias');
    }

    protected function handle(InputInterface $input): array
    {
        return $this->anchors->anchors($this->requireArgument($input, 'page', '/^[\w.\/-]{1,255}$/'));
    }
}
