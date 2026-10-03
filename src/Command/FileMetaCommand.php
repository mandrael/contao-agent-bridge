<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:file:meta', 'Sets file metadata per language and the important part (JSON object on stdin); other languages are kept.')]
class FileMetaCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileWriter $writer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'Path below files/ or UUID')
            ->addWriteOptions();
    }

    protected function handle(InputInterface $input): array
    {
        $file = $this->requireArgument($input, 'file');

        return $this->writer->meta($file, $this->readJson($input), (bool) $input->getOption('dry-run'), $this->ifMatch($input), $this->operator($input));
    }
}
