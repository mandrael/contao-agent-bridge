<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;

#[AsCommand('agent:file:upload', 'Uploads a file (raw bytes on stdin) into a folder below files/ like the backend file manager.')]
class FileUploadCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('folder', InputArgument::OPTIONAL, 'Existing target folder below files/, e.g. files/media')
            ->addArgument('name', InputArgument::OPTIONAL, 'File name (no path), e.g. photo.jpg')
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace the content of an existing file (the UUID stays, the old content is gone)')
            ->addWriteOptions(ifMatch: false);
    }

    protected function handle(InputInterface $input): array
    {
        $folder = $this->requireArgument($input, 'folder');
        $name = $this->requireArgument($input, 'name');
        // Einzige Ausnahme von „Werte nur als JSON“: der Dateiinhalt kommt roh über stdin, nie als Host-Pfad.
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

        return $this->writer->upload($folder, $name, $stream, (bool) $input->getOption('overwrite'), (bool) $input->getOption('dry-run'), $this->operator($input));
    }
}
