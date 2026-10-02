<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\LogReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:log:list', 'Lists system log entries, newest first, with tokens and addresses redacted (read only).')]
class LogListCommand extends AbstractAgentCommand
{
    public function __construct(private readonly LogReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Only entries written through this bundle by this operator label')
            ->addOption('action', null, InputOption::VALUE_REQUIRED, 'Log action, e.g. GENERAL, ERROR, ACCESS, CRON')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'BE or FE')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'From this day YYYY-MM-DD')
            ->addOption('search', null, InputOption::VALUE_REQUIRED, 'Text contained in the log message')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of entries (1-1000)', '50');
    }

    protected function handle(InputInterface $input): array
    {
        $filters = [];

        foreach (['operator' => '/^[\w.-]{1,64}$/', 'action' => '/^[A-Z_]{1,32}$/', 'source' => '/^(BE|FE)$/'] as $name => $pattern) {
            $value = $input->getOption($name);

            if (null !== $value && !preg_match($pattern, (string) $value)) {
                throw new AgentException('invalid_input', \sprintf('Option --%s is invalid.', $name));
            }

            if (null !== $value) {
                $filters[$name] = (string) $value;
            }
        }

        if (null !== ($since = $input->getOption('since'))) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $since);

            if (false === $date || $date->format('Y-m-d') !== $since) {
                throw new AgentException('invalid_input', 'Option --since must be a date YYYY-MM-DD.');
            }

            // Als Datum weitergeben; den Zeitpunkt rechnet der Dienst in Contaos Zeitzone.
            $filters['since'] = (string) $since;
        }

        if ('' !== ($search = trim((string) $input->getOption('search')))) {
            $filters['search'] = $search;
        }

        $limit = (string) $input->getOption('limit');

        if (!preg_match('/^[1-9][0-9]{0,3}$/', $limit) || (int) $limit > 1000) {
            throw new AgentException('invalid_input', 'Option --limit must be between 1 and 1000.');
        }

        return $this->reader->list($filters, (int) $limit);
    }
}
