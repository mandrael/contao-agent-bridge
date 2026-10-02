<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\EventSearch;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:event:search', 'Finds events by calendar, place and period, recurring events resolved (read only).')]
class EventSearchCommand extends AbstractAgentCommand
{
    public function __construct(private readonly EventSearch $search)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('calendar', null, InputOption::VALUE_REQUIRED, 'Calendar IDs, comma-separated (default: all)')
            ->addOption('place', null, InputOption::VALUE_REQUIRED, 'Text in location or address')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'First day YYYY-MM-DD (default: today)')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Last day YYYY-MM-DD (default: one year after --from)')
            ->addOption('published', null, InputOption::VALUE_NONE, 'Only events the website shows (published, within start/stop)')
            ->addOption('with-content', null, InputOption::VALUE_NONE, 'Include the content elements of each event')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of events (1-500)', '100');
    }

    protected function handle(InputInterface $input): array
    {
        $calendars = (string) $input->getOption('calendar');

        if ('' !== $calendars && !preg_match('/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9})*$/', $calendars)) {
            throw new AgentException('invalid_input', 'Option --calendar must be a comma-separated list of calendar IDs.');
        }

        $from = $this->date($input, 'from');
        $to = $this->date($input, 'to');

        $limit = (string) $input->getOption('limit');

        if (!preg_match('/^[1-9][0-9]{0,2}$/', $limit) || (int) $limit > 500) {
            throw new AgentException('invalid_input', 'Option --limit must be between 1 and 500.');
        }

        $place = trim((string) $input->getOption('place'));

        return $this->search->search(
            '' === $calendars ? [] : array_map('intval', explode(',', $calendars)),
            '' === $place ? null : $place,
            $from,
            $to,
            (bool) $input->getOption('published'),
            (bool) $input->getOption('with-content'),
            (int) $limit,
        );
    }

    /**
     * Nur das Format prüfen; in Zeitstempel rechnet der Dienst in Contaos Zeitzone.
     */
    private function date(InputInterface $input, string $name): string|null
    {
        $value = $input->getOption($name);

        if (null === $value) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new AgentException('invalid_input', \sprintf('Option --%s must be a date YYYY-MM-DD.', $name));
        }

        return (string) $value;
    }
}
