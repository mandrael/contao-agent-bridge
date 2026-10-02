<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\FileReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:file:list', 'Lists the contents of a folder below files/, optionally with all subfolders (read only).')]
class FileListCommand extends AbstractAgentCommand
{
    public function __construct(private readonly FileReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('folder', InputArgument::OPTIONAL, 'Folder, e.g. files/images')
            ->addOption('deep', null, InputOption::VALUE_NONE, 'Include all subfolders')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Only names containing this text')
            ->addOption('ext', null, InputOption::VALUE_REQUIRED, 'Only this extension, e.g. jpg')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'file or folder')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of entries (1-1000)', '100')
            ->addOptionalOperator();
    }

    protected function handle(InputInterface $input): array
    {
        $ext = $input->getOption('ext');
        $type = $input->getOption('type');
        $name = $input->getOption('name');
        $limit = (string) $input->getOption('limit');

        if (null !== $ext && !preg_match('/^[a-z0-9]{1,16}$/i', (string) $ext)) {
            throw new AgentException('invalid_input', 'Option --ext must be an extension without dot.');
        }

        if (null !== $type && !\in_array($type, ['file', 'folder'], true)) {
            throw new AgentException('invalid_input', 'Option --type must be file or folder.');
        }

        if (null !== $name && '' === $name) {
            throw new AgentException('invalid_input', 'Option --name must not be empty.');
        }

        if (!preg_match('/^[1-9][0-9]{0,3}$/', $limit) || (int) $limit > 1000) {
            throw new AgentException('invalid_input', 'Option --limit must be between 1 and 1000.');
        }

        return $this->reader->list(
            $this->requireArgument($input, 'folder'),
            (bool) $input->getOption('deep'),
            null === $name ? null : (string) $name,
            null === $ext ? null : strtolower((string) $ext),
            null === $type ? null : (string) $type,
            (int) $limit,
            $this->optionalOperator($input),
        );
    }
}
