<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Command\ContentListCommand;

/**
 * Veranstaltungen nach Kalender, Ort und Zeitraum. Auswahl wie CalendarEventsModel::findCurrentByPid(), wiederkehrende
 * Termine gezählt wie Events::getAllEvents() (calendar-bundle 5.3/5.7), in Contaos Zeitzone. Anders als das Frontend
 * steht ein mehrtägiger Termin als ein Paar Beginn/Ende, nicht einmal je Tag. Nur lesend.
 */
class EventSearch
{
    private const MAX_OCCURRENCES = 100;

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly RecordReader $reader,
    ) {
    }

    /**
     * @param list<int>   $calendars leer = alle Kalender
     * @param string|null $from      YYYY-MM-DD, Standard heute
     * @param string|null $to        YYYY-MM-DD, Standard ein Jahr nach $from
     *
     * @return array<string, mixed>
     */
    public function search(array $calendars, string|null $place, string|null $from, string|null $to, bool $publishedOnly, bool $withContent, int $limit): array
    {
        // Setzt Contaos Zeitzone (timeZone); erst danach Tage in Zeitstempel umrechnen.
        $this->framework->initialize();

        $first = new \DateTimeImmutable($from ?? 'today');
        $last = null === $to ? $first->modify('+1 year') : new \DateTimeImmutable($to);

        if ($last < $first || $last > $first->modify('+10 years')) {
            throw new AgentException('invalid_input', 'Option --to must be on or after --from and at most ten years later.');
        }

        $start = $first->setTime(0, 0)->getTimestamp();
        $end = $last->setTime(23, 59, 59)->getTimestamp();
        $period = ['from' => $first->format('Y-m-d'), 'to' => $last->format('Y-m-d'), 'timezone' => date_default_timezone_get()];

        if (!$this->connection->createSchemaManager()->tablesExist(['tl_calendar', 'tl_calendar_events'])) {
            throw new AgentException('not_found', 'This installation has no calendar tables (contao/calendar-bundle).');
        }

        // Eine Installation kann diese Kernfelder per DCA entfernen (Spalte fehlt dann) oder verbergen: null statt Fehler.
        Controller::loadDataContainer('tl_calendar_events');
        $columns = $this->connection->fetchFirstColumn('SHOW COLUMNS FROM tl_calendar_events');
        $shown = array_filter(['location', 'address', 'teaser'], fn (string $field): bool => \in_array($field, $columns, true) && !$this->reader->isHidden('tl_calendar_events', $field));
        $optional = implode(', ', array_map(static fn (string $field): string => (\in_array($field, $shown, true) ? 'e.' : 'NULL AS ').$field, ['location', 'address', 'teaser']));

        $sql = 'SELECT e.id, e.pid, c.title AS calendar, e.title, e.alias, '.$optional.', e.addTime, e.startTime, e.endTime,
                       e.recurring, e.repeatEach, e.recurrences, e.published, e.start, e.stop
                FROM tl_calendar_events e JOIN tl_calendar c ON c.id = e.pid
                WHERE ((e.startTime >= :s AND e.startTime <= :e) OR (e.endTime >= :s AND e.endTime <= :e) OR (e.startTime <= :s AND e.endTime >= :e)
                    OR (e.recurring = 1 AND (e.recurrences = 0 OR e.repeatEnd >= :s) AND e.startTime <= :e))';
        $params = ['s' => $start, 'e' => $end];
        $types = [];

        if ([] !== $calendars) {
            $sql .= ' AND e.pid IN (:calendars)';
            $params['calendars'] = $calendars;
            $types['calendars'] = ArrayParameterType::INTEGER;
        }

        if (null !== $place) {
            $places = array_intersect(['location', 'address'], $shown);

            if ([] === $places) {
                throw new AgentException('invalid_input', 'Option --place needs the field location or address, which this installation has removed or hidden in tl_calendar_events.');
            }

            $sql .= ' AND ('.implode(' OR ', array_map(static fn (string $field): string => "e.$field LIKE :place", $places)).')';
            $params['place'] = '%'.addcslashes($place, '%_\\').'%';
        }

        if ($publishedOnly) {
            // Wie im Frontend: veröffentlicht und im Anzeigezeitraum.
            $sql .= " AND e.published = 1 AND (e.start = '' OR e.start <= :now) AND (e.stop = '' OR e.stop > :now)";
            $params['now'] = time() - time() % 60; // Date::floorToMinute() wie CalendarEventsModel
        }

        $events = [];

        foreach ($this->connection->fetchAllAssociative($sql.' ORDER BY e.startTime, e.id', $params, $types) as $row) {
            [$occurrences, $truncated] = $this->occurrences($row, $start, $end);

            if ([] === $occurrences) {
                continue;
            }

            if (\count($events) === $limit) {
                return $period + ['count' => $limit, 'more' => true, 'events' => $events];
            }

            $repeat = @unserialize((string) $row['repeatEach'], ['allowed_classes' => false]);
            $events[] = [
                'id' => (int) $row['id'],
                'calendar' => ['id' => (int) $row['pid'], 'title' => $row['calendar']],
                'title' => $row['title'],
                'alias' => $row['alias'],
                'location' => $row['location'],
                'address' => $row['address'],
                'published' => (bool) $row['published'],
                'recurring' => $row['recurring'] && \is_array($repeat) ? ['unit' => $repeat['unit'] ?? null, 'value' => (int) ($repeat['value'] ?? 0), 'recurrences' => (int) $row['recurrences']] : null,
                'occurrences' => array_map(fn (array $o): array => ['start' => $this->format($o[0], (bool) $row['addTime']), 'end' => $this->format($o[1], (bool) $row['addTime'])], $occurrences),
                'more_occurrences' => $truncated,
                'teaser' => ContentListCommand::excerpt($row['teaser'], 200),
            ] + ($withContent ? ['elements' => $this->elements((int) $row['id'])] : []);
        }

        return $period + ['count' => \count($events), 'more' => false, 'events' => $events];
    }

    /**
     * Termine im Zeitraum, wie Events::getAllEvents(): ab dem ersten Termin um repeatEach weiter, bis das Ende erreicht
     * ist; recurrences > 0 begrenzt die Wiederholungen (insgesamt 1 + recurrences Termine).
     *
     * @return array{list<array{int, int}>, bool}
     */
    private function occurrences(array $row, int $start, int $end): array
    {
        $from = (int) $row['startTime'];
        $to = (int) $row['endTime'];
        $found = $to < $start || $from > $end ? [] : [[$from, $to]];
        $repeat = @unserialize((string) $row['repeatEach'], ['allowed_classes' => false]);

        if (!$row['recurring'] || !\is_array($repeat) || !isset($repeat['unit'], $repeat['value']) || $repeat['value'] < 1) {
            return [$found, false];
        }

        $step = '+ '.$repeat['value'].' '.$repeat['unit'];
        $count = 0;

        while ($to < $end) {
            // Offener Zeitraum: unbegrenzte Wiederholungen nur einmal zeigen (Events.php, #9730).
            if ([] !== $found && $end >= min(4294967295, PHP_INT_MAX) && 0 === (int) $row['recurrences']) {
                break;
            }

            if ((int) $row['recurrences'] > 0 && $count++ >= (int) $row['recurrences']) {
                break;
            }

            $from = strtotime($step, $from);
            $to = strtotime($step, $to);

            if (false === $from || false === $to) {
                break;
            }

            if ($to < $start || $from > $end) {
                continue;
            }

            if (\count($found) === self::MAX_OCCURRENCES) {
                return [$found, true];
            }

            $found[] = [$from, $to];
        }

        return [$found, false];
    }

    /**
     * Ganztägige Termine als Datum, sonst ISO 8601 mit Zeitzone.
     */
    private function format(int $timestamp, bool $withTime): string
    {
        return date($withTime ? 'c' : 'Y-m-d', $timestamp);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function elements(int $event): array
    {
        $rows = $this->connection->fetchAllAssociative("SELECT id, type, invisible, headline, text FROM tl_content WHERE ptable = 'tl_calendar_events' AND pid = ? ORDER BY sorting", [$event]);

        return array_map(static function (array $row): array {
            $headline = @unserialize((string) $row['headline'], ['allowed_classes' => false]);

            return [
                'id' => (int) $row['id'],
                'type' => $row['type'],
                'invisible' => (bool) $row['invisible'],
                'headline' => \is_array($headline) ? ($headline['value'] ?? '') : (string) $row['headline'],
                'excerpt' => ContentListCommand::excerpt($row['text'], 200),
            ];
        }, $rows);
    }
}
