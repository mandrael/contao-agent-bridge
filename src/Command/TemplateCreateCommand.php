<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\TemplateWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;

#[AsCommand('agent:template:create', 'Creates a new template below templates/ from a core template (content on stdin, otherwise a copy); admin operators only, only while the switch in the system settings is open.')]
class TemplateCreateCommand extends AbstractAgentCommand
{
    public function __construct(private readonly TemplateWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'New template below templates/, e.g. templates/event_upcoming.html5 or templates/content_element/text/teaser.html.twig')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Core template name it derives from, e.g. event_upcoming or content_element/text')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        $path = $this->requireArgument($input, 'path');
        $from = $this->requireOption($input);
        $operator = $this->operator($input);
        // Inhalt roh über stdin wie bei template:put; ohne (leer oder Terminal) eine Kopie der Kern-Vorlage.
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;
        $content = stream_isatty($stream) ? '' : (string) stream_get_contents($stream, TemplateWriter::MAX_BYTES + 1);

        return $this->writer->create($path, $from, $content, (bool) $input->getOption('dry-run'), $operator);
    }

    private function requireOption(InputInterface $input): string
    {
        $from = (string) $input->getOption('from');

        if ('' === $from) {
            throw new AgentException('invalid_input', 'Option --from is required (core template name).');
        }

        return $from;
    }
}
