<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\FileReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:file:get', 'Reads a file or folder by path or UUID: UUID, size, dimensions, metadata per language, public URL (read only).')]
class FileGetCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::OPTIONAL, 'Path below files/ or UUID')
            ->addOptionalOperator();
    }

    protected function handle(InputInterface $input): array
    {
        return $this->reader->get($this->requireArgument($input, 'file'), $this->optionalOperator($input));
    }
}
