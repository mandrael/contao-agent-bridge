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

#[AsCommand('agent:template:put', 'Replaces an existing template below templates/ (raw content on stdin) with lint, backup and cache clearing; admin operators only, only while the switch in the system settings is open.')]
class TemplatePutCommand extends AbstractAgentCommand
{
    public function __construct(private readonly TemplateWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Existing template below templates/, e.g. templates/mod_article.html.twig')
            ->addOption('expect-sha256', null, InputOption::VALUE_REQUIRED, 'SHA-256 of the current file (from template:get); required unless --dry-run')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        $path = $this->requireArgument($input, 'path');
        $operator = $this->operator($input);
        // Wie file:upload: der Inhalt kommt roh über stdin (Template-Code ohne JSON-Escaping), nie als Host-Pfad.
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

        if (stream_isatty($stream)) {
            throw new AgentException('invalid_input', 'Expected the template content on stdin.');
        }

        $content = (string) stream_get_contents($stream, TemplateWriter::MAX_BYTES + 1);
        $expect = $input->getOption('expect-sha256');

        return $this->writer->put($path, $content, null === $expect ? null : (string) $expect, (bool) $input->getOption('dry-run'), $operator);
    }
}
