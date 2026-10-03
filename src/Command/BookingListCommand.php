<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Contao\CalendarEventsModel;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use InspiredMinds\ContaoEventRegistration\EventRegistration;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Anmeldungen eines Termins (inspiredminds/contao-event-registration) mit den Zahlen der Erweiterung selbst.
 * Registriert nur, wenn die Erweiterung installiert ist (MandraelContaoAgentBridgeExtension).
 * uuid (Schlüssel der Bestätigungs- und Storno-Links) wird nie gelesen; Formulardaten nur mit --with-data.
 */
#[AsCommand('agent:booking:list', 'Registrations of an event with counts, free places and pending waiting-list advancement (read only).')]
class BookingListCommand extends AbstractAgentCommand
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
        private readonly EventRegistration $registration,
        private readonly RecordReader $reader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('event', InputArgument::OPTIONAL, 'Event ID (tl_calendar_events)')
            ->addOption('with-data', null, InputOption::VALUE_NONE, 'Include the submitted form data (personal data)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of registrations (1-1000)', '100');
    }

    protected function handle(InputInterface $input): array
    {
        $id = $this->recordId($input, 'event');
        $withData = (bool) $input->getOption('with-data');
        $limit = (string) $input->getOption('limit');

        if (!preg_match('/^[1-9][0-9]{0,3}$/', $limit) || (int) $limit > 1000) {
            throw new AgentException('invalid_input', 'Option --limit must be between 1 and 1000.');
        }

        $this->framework->initialize();
        $event = CalendarEventsModel::findById($id) ?? throw new AgentException('not_found', \sprintf('Event %d does not exist.', $id));

        // Mit changelanguage hängen die Anmeldungen am Haupttermin; Zahlen und Zeilen kommen von dort.
        $main = $this->registration->getMainEvent($event);
        // Spalten als Array: die Modell-Eigenschaften sind magisch (reg_* kommt aus der Erweiterung).
        $data = $main->row();
        $pid = (int) $data['id'];
        $count = $this->registration->getRegistrationCount($main);
        $booked = $this->registration->getRegistrationCount($main, true);
        $max = '' === (string) $data['reg_max'] ? null : (int) $data['reg_max'];

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, amount, confirmed, cancelled, waiting, created'.($withData ? ', form_data' : '').' FROM tl_event_registration WHERE pid = ? ORDER BY created, id LIMIT '.((int) $limit + 1),
            [$pid],
        );

        $pending = $this->pendingAdvancement($data, $booked);

        return [
            'event' => $id,
            'main_event' => $pid,
            'title' => (string) $data['title'],
            'reg_enable' => (bool) $event->row()['reg_enable'],
            'reg_max' => $max,
            'reg_requireConfirm' => (bool) $data['reg_requireConfirm'],
            'reg_enableWaitingList' => (bool) $data['reg_enableWaitingList'],
            'reg_regEnd' => $data['reg_regEnd'] ? (int) $data['reg_regEnd'] : null,
            'reg_cancelEnd' => $data['reg_cancelEnd'] ? (int) $data['reg_cancelEnd'] : null,
            // Nur mit gesetzter Benachrichtigung bekommt eine nachgerückte Anmeldung eine Mail.
            'reg_waitingListAdvancementNotification' => (bool) $data['reg_waitingListAdvancementNotification'],
            // Wie im Kopf der Backend-Liste: belegt = ohne Warteliste, wartend = Rest; mit reg_requireConfirm nur bestätigte.
            'count' => $count,
            'booked' => $booked,
            'waiting' => $count - $booked,
            'cancelled' => (int) $this->connection->fetchOne('SELECT COALESCE(SUM(amount), 0) FROM tl_event_registration WHERE pid = ? AND cancelled = 1', [$pid]),
            'free' => null === $max ? null : max(0, $max - $booked),
            'full' => $this->registration->isFull($main),
            'waiting_list_active' => $this->registration->isWaitingList($main),
            'can_register' => $this->registration->canRegister($event),
            'pending_advancement' => \count($pending),
            'pending_advancement_ids' => $pending,
            'more' => \count($rows) > (int) $limit,
            'registrations' => array_map(fn (array $row): array => $this->row($row, $withData), \array_slice($rows, 0, (int) $limit)),
        ];
    }

    /**
     * Anmeldungen, die der WaitingListChecker der Erweiterung beim jetzigen Stand nachrücken ließe (bei jedem Speichern
     * einer Anmeldung sofort, sonst beim stündlichen Cronjob für anstehende Termine), jede mit Nachrück-Mail, wenn
     * reg_waitingListAdvancementNotification gesetzt ist. Dieselbe Schleife wie WaitingListChecker::__invoke, nur lesend.
     * ponytail: bei gleichem created entscheidet hier die ID, im Checker die Datenbank (ohne festgelegte Reihenfolge).
     *
     * @param array<string, mixed> $main
     *
     * @return list<int>
     */
    private function pendingAdvancement(array $main, int $booked): array
    {
        if (!$main['reg_enableWaitingList']) {
            return [];
        }

        $candidates = $this->connection->fetchAllAssociative(
            'SELECT id, amount, confirmed FROM tl_event_registration WHERE pid = ? AND waiting = 1 AND cancelled != 1 ORDER BY created, id',
            [(int) $main['id']],
        );

        $pending = [];

        while (($diff = (int) $main['reg_max'] - $booked) > 0) {
            $next = null;

            foreach ($candidates as $key => $candidate) {
                if ((int) $candidate['amount'] <= $diff) {
                    $next = $key;
                    break;
                }
            }

            if (null === $next) {
                break;
            }

            $pending[] = (int) $candidates[$next]['id'];

            // Mit reg_requireConfirm zählt eine nachgerückte, unbestätigte Anmeldung nicht; der Checker rückt weiter nach.
            if (!$main['reg_requireConfirm'] || $candidates[$next]['confirmed']) {
                $booked += (int) $candidates[$next]['amount'];
            }

            unset($candidates[$next]);
        }

        return $pending;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function row(array $row, bool $withData): array
    {
        $result = [
            'id' => (int) $row['id'],
            'amount' => (int) $row['amount'],
            'confirmed' => (bool) $row['confirmed'],
            'cancelled' => (bool) $row['cancelled'],
            'waiting' => (bool) $row['waiting'],
            'created' => (int) $row['created'],
        ];

        if ($withData) {
            // Dieselbe Schwärzung wie record:get/list (Storno-Schlüssel), dann als Objekt.
            $formData = $this->reader->redactFormData((string) $row['form_data']);
            $data = json_decode($formData, true);
            $result['form_data'] = \is_array($data) ? $data : $formData;
        }

        return $result;
    }
}
