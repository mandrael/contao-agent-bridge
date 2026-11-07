<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * B1: Booking (inspiredminds/contao-event-registration) an den B0-Testdaten (tests/live/booking-testdaten.sh): Termin A ohne
 * Limit, Termin B mit reg_max=2, Warteliste und Nachrück-Benachrichtigung, 2 belegte und 1 wartende Anmeldung.
 * Nachweise per SELECT, tl_message_queue, Mailpit, messenger:consume und contao:cron; nur Adressen @example.test.
 * Der Ausgangszustand der Anmeldungen und von Termin B wird nach jedem Test wiederhergestellt. Die Warteschlange
 * contao_prio_high muss vorher leer sein (der Test konsumiert sie); entfernt werden nur eigene Nachrichten (an Teilnehmer
 * von Termin B).
 */
class BookingTest extends IntegrationTestCase
{
    private const CRON = 'InspiredMinds\ContaoEventRegistration\Cron\WaitingListsCronJob';

    private int $eventA;

    private int $eventB;

    /** @var list<list<string>> */
    private array $registrations;

    /** @var list<string> */
    private array $eventState;

    private int $queueId;

    /** @var list<string> Adressen der Anmeldungen an Termin B (nur @example.test) */
    private array $addresses;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eventA = (int) $this->sqlValue("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-a'");
        $this->eventB = (int) $this->sqlValue("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'");

        if (0 === $this->eventB) {
            $this->markTestSkipped('Booking test data missing (tests/live/booking-testdaten.sh).');
        }

        $this->assertSame(['2', '1'], $this->sql("SELECT SUM(waiting = 0), SUM(waiting = 1) FROM tl_event_registration WHERE pid = $this->eventB AND cancelled = 0")[0], 'Event B must start with 2 booked and 1 waiting');

        $this->registrations = $this->sql('SELECT id, confirmed, cancelled, waiting, tstamp FROM tl_event_registration ORDER BY id');
        $this->eventState = $this->sql("SELECT reg_max, reg_requireConfirm, tstamp FROM tl_calendar_events WHERE id = $this->eventB")[0];
        $this->queueId = (int) $this->sqlValue('SELECT COALESCE(MAX(id), 0) FROM tl_message_queue');

        if (0 !== $this->queueCount()) {
            $this->markTestSkipped('Queue contao_prio_high is not empty; BookingTest consumes it and must not touch foreign messages.');
        }

        $this->addresses = array_map(static fn (array $row): string => (string) (json_decode($row[0], true)['email'] ?? ''), $this->sql("SELECT form_data FROM tl_event_registration WHERE pid = $this->eventB"));

        foreach ($this->addresses as $address) {
            $this->assertMatchesRegularExpression('/^[a-z]+@example\.test$/', $address);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->registrations)) {
            foreach ($this->registrations as [$id, $confirmed, $cancelled, $waiting, $tstamp]) {
                $this->sql("UPDATE tl_event_registration SET confirmed = $confirmed, cancelled = $cancelled, waiting = $waiting, tstamp = $tstamp WHERE id = $id");
            }

            [$max, $confirm, $tstamp] = $this->eventState;
            $this->sql("UPDATE tl_calendar_events SET reg_max = $max, reg_requireConfirm = $confirm, tstamp = $tstamp WHERE id = $this->eventB");
            // Eigene Mails, die ein Test eingereiht und nicht zugestellt hat, gehen nicht mehr hinaus; fremde bleiben.
            foreach ($this->addresses ?? [] as $address) {
                $this->sql("DELETE FROM tl_message_queue WHERE id > $this->queueId AND queue_name = 'prio_high' AND body LIKE '%$address%'");
            }
        }

        parent::tearDown();
    }

    public function testListMatchesTheDatabaseAlsoWithConfirmationRequired(): void
    {
        foreach ([$this->eventA, $this->eventB] as $event) {
            $this->assertCounts($event, false);
        }

        // Mit reg_requireConfirm zählen nur bestätigte Anmeldungen; eine davon bestätigen.
        $this->update('tl_calendar_events', $this->eventB, ['reg_requireConfirm' => true]);
        $first = (int) $this->sqlValue("SELECT MIN(id) FROM tl_event_registration WHERE pid = $this->eventB");
        $json = $this->update('tl_event_registration', $first, ['confirmed' => true]);

        // Das Speichern der Anmeldung lässt die Wartende nachrücken (unbestätigt zählt sie nicht): genau eine Mail.
        $this->assertSame([1, 1], [$json['mails_triggered'], $json['mails_queued']]);
        $this->assertCounts($this->eventB, true);
    }

    public function testFormDataOnlyWithDataOptionAndUuidNeverInOutput(): void
    {
        $uuids = array_column($this->sql("SELECT uuid FROM tl_event_registration WHERE pid = $this->eventB"), 0);
        $this->assertCount(3, array_filter($uuids));
        $id = (int) $this->sqlValue("SELECT MIN(id) FROM tl_event_registration WHERE pid = $this->eventB");

        [$exit, $plain] = $this->console(['agent:booking:list', (string) $this->eventB]);
        $this->assertSame(0, $exit, json_encode($plain));
        $this->assertSame(['id', 'amount', 'confirmed', 'cancelled', 'waiting', 'created'], array_keys($plain['registrations'][0]));

        [$exit, $data] = $this->console(['agent:booking:list', (string) $this->eventB, '--with-data', '--limit=2']);
        $this->assertSame(0, $exit, json_encode($data));
        $this->assertCount(2, $data['registrations']);
        $this->assertTrue($data['more']);
        $this->assertStringEndsWith('@example.test', $data['registrations'][0]['form_data']['email']);

        $outputs = [$plain, $data];
        $outputs[] = $this->console(['agent:record:get', 'tl_event_registration', (string) $id])[1];
        $outputs[] = $this->console(['agent:record:list', 'tl_event_registration', '--where=pid='.$this->eventB, '--fields=id,amount,confirmed,cancelled,waiting,form_data'])[1];
        $outputs[] = $this->update('tl_event_registration', $id, ['confirmed' => true]);

        foreach ($outputs as $output) {
            $text = json_encode($output, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('"uuid"', $text);

            foreach ($uuids as $uuid) {
                $this->assertStringNotContainsString($uuid, $text);
            }
        }
    }

    public function testConfirmingSendsNoMail(): void
    {
        $id = (int) $this->sqlValue("SELECT MIN(id) FROM tl_event_registration WHERE pid = $this->eventB");
        [$queue, $mails] = [$this->queueCount(), $this->mailpitCount()];

        $json = $this->update('tl_event_registration', $id, ['confirmed' => true]);

        $this->assertSame(['confirmed'], $json['changed']);
        $this->assertSame([0, 0, 0], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
        $this->assertSame('1', $this->sqlValue("SELECT confirmed FROM tl_event_registration WHERE id = $id"));
        $this->assertSame($queue, $this->queueCount());
        $this->consume();
        $this->assertSame($mails, $this->mailpitCount());
    }

    public function testCancellingAdvancesTheWaitingListDryRunFirst(): void
    {
        $booked = (int) $this->sqlValue("SELECT MIN(id) FROM tl_event_registration WHERE pid = $this->eventB AND waiting = 0");
        $waiting = (int) $this->sqlValue("SELECT id FROM tl_event_registration WHERE pid = $this->eventB AND waiting = 1");
        $rows = $this->sql("SELECT id, confirmed, cancelled, waiting, tstamp FROM tl_event_registration WHERE pid = $this->eventB ORDER BY id");
        [$queue, $mails] = [$this->queueCount(), $this->mailpitCount()];

        // Probelauf: vollständiges Speichern samt onsubmit (Nachrücken), Mail gezählt und verworfen, alles zurückgerollt.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_event_registration', (string) $booked, '--operator=it-admin', '--dry-run'], ['cancelled' => true]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertTrue($json['dry_run']);
        $this->assertSame([1, 1, 0], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
        $this->assertSame($rows, $this->sql("SELECT id, confirmed, cancelled, waiting, tstamp FROM tl_event_registration WHERE pid = $this->eventB ORDER BY id"));
        $this->assertSame($queue, $this->queueCount());

        $json = $this->update('tl_event_registration', $booked, ['cancelled' => true]);
        $this->assertSame([1, 1, 0], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
        $this->assertSame(['1', '0'], $this->sql("SELECT cancelled, (SELECT waiting FROM tl_event_registration WHERE id = $waiting) FROM tl_event_registration WHERE id = $booked")[0]);
        $this->assertSame($queue + 1, $this->queueCount());
        $this->assertOnlyTestAddresses();

        $this->consume();
        $this->assertSame($mails + 1, $this->mailpitCount());
        $this->assertSame($queue, $this->queueCount());
        $this->assertStringEndsWith('@example.test', $this->mailpitLatestRecipient());
    }

    public function testRaisingTheLimitShowsPendingAdvancementUntilTheCronJob(): void
    {
        $waiting = (int) $this->sqlValue("SELECT id FROM tl_event_registration WHERE pid = $this->eventB AND waiting = 1");
        $queue = $this->queueCount();

        $json = $this->update('tl_calendar_events', $this->eventB, ['reg_max' => '3']);
        $this->assertSame([0, 0, 0], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
        $this->assertSame($queue, $this->queueCount());

        [, $list] = $this->console(['agent:booking:list', (string) $this->eventB]);
        $this->assertSame([1, [$waiting], 1, true], [$list['pending_advancement'], $list['pending_advancement_ids'], $list['free'], $list['reg_waitingListAdvancementNotification']]);

        // ddev exec reicht die Argumente durch eine Shell: Backslashes doppelt.
        $output = $this->exec(['ddev', 'exec', 'contao-console', 'contao:cron', '--force', str_replace('\\', '\\\\', self::CRON)], null, $exit);
        $this->assertSame(0, $exit, $output);
        $this->assertSame('0', $this->sqlValue("SELECT waiting FROM tl_event_registration WHERE id = $waiting"));
        $this->assertSame($queue + 1, $this->queueCount());
        $this->assertOnlyTestAddresses();

        [, $list] = $this->console(['agent:booking:list', (string) $this->eventB]);
        $this->assertSame([0, 0], [$list['pending_advancement'], $list['free']]);
    }

    /**
     * Storno-Schlüssel in form_data (Formular mit reg_form und Feld event_registration) erscheinen in keiner Ausgabe:
     * Schlüssel event_registration_uuid(s) entfallen, jeder Wert mit der uuid einer Anmeldung wird geschwärzt.
     */
    public function testRegistrationKeysInFormDataAreRedacted(): void
    {
        [$id, $other] = array_map('intval', array_column($this->sql("SELECT id FROM tl_event_registration WHERE pid = $this->eventB ORDER BY id LIMIT 2"), 0));
        $uuids = array_column($this->sql('SELECT uuid FROM tl_event_registration'), 0);
        $uuid = (string) $this->sqlValue("SELECT uuid FROM tl_event_registration WHERE id = $other");
        $original = (string) $this->sqlValue("SELECT HEX(form_data) FROM tl_event_registration WHERE id = $id");
        $data = json_decode((string) hex2bin($original), true) + [
            'event_registration_uuid' => $uuid,
            'event_registration_uuids' => [$uuid],
            'notiz' => 'Link mit '.strtoupper($uuid),
            'gruppe' => ['ref' => $uuid],
            // kodierte Formen (JSON-Escape, URL-kodiert, ohne Bindestriche).
            'link' => 'cancel?t='.str_replace('-', '%2D', $uuid),
            'kompakt' => str_replace('-', '', $uuid),
            'escaped' => '@ESC@',
        ];
        $json = str_replace('"@ESC@"', '"'.str_replace('-', '\\u002d', $uuid).'"', json_encode($data, JSON_THROW_ON_ERROR));
        $this->sql("UPDATE tl_event_registration SET form_data = UNHEX('".bin2hex($json)."') WHERE id = $id");

        try {
            $outputs = [
                $this->console(['agent:record:get', 'tl_event_registration', (string) $id])[1],
                $this->console(['agent:record:list', 'tl_event_registration', '--where=pid='.$this->eventB, '--fields=id,form_data'])[1],
                $this->console(['agent:booking:list', (string) $this->eventB, '--with-data'])[1],
            ];

            foreach ($outputs as $output) {
                $this->assertSame('ok', $output['status'], json_encode($output));
                $text = json_encode($output, JSON_THROW_ON_ERROR);
                $this->assertStringNotContainsString('event_registration_uuid', $text);
                $this->assertStringContainsString($data['email'], $text, 'Other form data stays');
                $this->assertStringContainsString('[redacted]', $text);

                foreach ($uuids as $known) {
                    $this->assertStringNotContainsStringIgnoringCase($known, $text);
                    $this->assertStringNotContainsStringIgnoringCase(str_replace('-', '', $known), str_replace(['-', '%2D', '%2d'], '', json_encode(json_decode($text, true), JSON_UNESCAPED_SLASHES)));
                }
            }
        } finally {
            $this->sql("UPDATE tl_event_registration SET form_data = UNHEX('$original') WHERE id = $id");
        }
    }

    /**
     * Verschieben in die Wurzel eines Baums nur mit rootPaste, wie Anlegen (tl_page: Redakteure ohne rootPaste).
     */
    public function testMoveToRootNeedsRootPaste(): void
    {
        $root = (int) $this->sqlValue("SELECT id FROM tl_page WHERE pid = 0 AND type = 'root' ORDER BY sorting LIMIT 1");
        $page = (int) $this->sqlValue("SELECT id FROM tl_page WHERE pid = $root ORDER BY sorting DESC LIMIT 1");
        $before = $this->sql("SELECT pid, sorting, tstamp FROM tl_page WHERE id = $page");

        [$exit, $json] = $this->console(['agent:record:move', 'tl_page', (string) $page, '--after='.$root, '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        $this->assertStringContainsString('at the root', $json['error']);
        $this->assertSame($before, $this->sql("SELECT pid, sorting, tstamp FROM tl_page WHERE id = $page"));
    }

    public function testUndoOfADeletedEventRestoresRegistrationsOfTheClosedTable(): void
    {
        $before = $this->sql('SELECT id, pid, confirmed, cancelled, waiting, form_data FROM tl_event_registration ORDER BY id');

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_calendar_events', (string) $this->eventB, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));

        [$exit, $undo] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($undo));
        $this->assertSame($before, $this->sql('SELECT id, pid, confirmed, cancelled, waiting, form_data FROM tl_event_registration ORDER BY id'));
    }

    public function testRefusalsChangeNothing(): void
    {
        $id = (int) $this->sqlValue("SELECT MIN(id) FROM tl_event_registration WHERE pid = $this->eventB");
        $before = $this->sql('SELECT id, confirmed, cancelled, waiting, tstamp, form_data FROM tl_event_registration ORDER BY id');
        $queue = $this->queueCount();

        foreach ([['waiting' => true], ['form_data' => '{"email":"x@example.test"}']] as $values) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_event_registration', (string) $id, '--operator=it-admin'], $values);
            $this->assertSame([2, 'not_in_palette'], [$exit, $json['code']], json_encode($json));
            $this->assertSame(array_keys($values), array_keys($json['fields']));
        }

        $cases = [
            [['agent:record:create', 'tl_event_registration', '--into='.$this->eventB, '--operator=it-admin'], ['amount' => '1']],
            [['agent:record:update', 'tl_event_registration', (string) $id, '--operator=it-norights'], ['confirmed' => true]],
            [['agent:record:list', 'tl_event_registration', '--where=uuid=x'], null],
            [['agent:record:list', 'tl_event_registration', '--fields=id,uuid'], null],
        ];

        foreach ($cases as [$args, $values]) {
            [$exit, $json] = $this->console($args, $values);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], implode(' ', $args).' '.json_encode($json));
        }

        $this->assertSame($before, $this->sql('SELECT id, confirmed, cancelled, waiting, tstamp, form_data FROM tl_event_registration ORDER BY id'));
        $this->assertSame($queue, $this->queueCount());

        [$exit, $json] = $this->console(['agent:booking:list', '999999']);
        $this->assertSame([2, 'not_found'], [$exit, $json['code']]);
    }

    public function testDescribeMarksReadOnlyFields(): void
    {
        [$exit, $json] = $this->console(['agent:describe', 'tl_event_registration', '--type=default', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $fields = json_encode($json, JSON_THROW_ON_ERROR);
        $this->assertMatchesRegularExpression('/"form_data":\{[^}]*"readonly":true[^}]*"writable":false/', $fields);
        $this->assertDoesNotMatchRegularExpression('/"amount":\{[^}]*"readonly"/', $fields);
    }

    /**
     * B0-Befunde (terminal42/contao-node, Teil der Booking-Testdaten): Wurzel eines Baums ohne Position anlegen, wo das
     * Backend „Einfügen in die Wurzel“ anbietet; nodePicker nimmt eine JSON-Liste.
     */
    public function testTreeRootAndNodePickerList(): void
    {
        $last = (int) $this->sqlValue('SELECT MAX(sorting) FROM tl_node WHERE pid = 0');
        [$exit, $json] = $this->console(['agent:record:create', 'tl_node', '--operator=it-admin'], ['name' => 'acli-root-'.bin2hex(random_bytes(3)), 'type' => 'folder']);
        $this->assertSame(0, $exit, json_encode($json));

        try {
            [$pid, $sorting] = array_map('intval', $this->sql("SELECT pid, sorting FROM tl_node WHERE id = {$json['id']}")[0]);
            $this->assertSame(0, $pid);
            $this->assertGreaterThan($last, $sorting);
        } finally {
            $this->console(['agent:record:delete', 'tl_node', (string) $json['id'], '--operator=it-admin']);
        }

        // Ohne rootPaste (tl_page für Redakteure) keine Wurzel; Tabellen ohne Baum brauchen weiter eine Position.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_page', '--operator=it-editor', '--dry-run'], ['title' => 'x']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:record:create', 'tl_form_field', '--operator=it-admin', '--dry-run'], ['type' => 'text', 'name' => 'x']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);

        $module = (int) $this->sqlValue("SELECT id FROM tl_module WHERE type = 'event_registration_confirm' ORDER BY id LIMIT 1");
        $nodes = array_map('intval', array_column($this->sql('SELECT id FROM tl_node WHERE pid = 0 ORDER BY id LIMIT 2'), 0));
        [$exit, $json] = $this->console(['agent:record:update', 'tl_module', (string) $module, '--operator=it-admin', '--dry-run'], ['nodes' => $nodes]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($nodes, $json['values']['nodes']);
    }

    /**
     * Zahlen von booking:list gegen SUM(amount) mit den Bedingungen der Erweiterung (EventRegistration::getRegistrationCount).
     */
    private function assertCounts(int $event, bool $requireConfirm): void
    {
        [$exit, $json] = $this->console(['agent:booking:list', (string) $event]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($requireConfirm, $json['reg_requireConfirm']);

        $confirm = $requireConfirm ? ' AND confirmed = 1' : '';
        $count = (int) $this->sqlValue("SELECT COALESCE(SUM(amount), 0) FROM tl_event_registration WHERE pid = $event AND cancelled != 1$confirm");
        $waitingList = null !== $json['reg_max'] && $json['reg_enableWaitingList'];
        $booked = (int) $this->sqlValue("SELECT COALESCE(SUM(amount), 0) FROM tl_event_registration WHERE pid = $event AND cancelled != 1$confirm".($waitingList ? ' AND waiting != 1' : ''));

        $this->assertSame([$count, $booked, $count - $booked], [$json['count'], $json['booked'], $json['waiting']], "event $event");
        $this->assertSame(null === $json['reg_max'] ? null : max(0, $json['reg_max'] - $booked), $json['free']);
        $this->assertSame((int) $this->sqlValue("SELECT COUNT(*) FROM tl_event_registration WHERE pid = $event"), \count($json['registrations']));
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function update(string $table, int $id, array $values): array
    {
        [$exit, $json] = $this->console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], $values);
        $this->assertSame(0, $exit, json_encode($json));

        return $json;
    }

    private function queueCount(): int
    {
        return (int) $this->sqlValue("SELECT COUNT(*) FROM tl_message_queue WHERE queue_name = 'prio_high'");
    }

    /**
     * Jede Adresse in den eingereihten Mails (Absender und Empfänger) liegt unter @example.test.
     */
    private function assertOnlyTestAddresses(): void
    {
        $body = implode("\n", array_column($this->sql("SELECT REPLACE(REPLACE(body, '\\n', ' '), '\\t', ' ') FROM tl_message_queue WHERE id > $this->queueId"), 0));
        preg_match_all('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', $body, $matches);

        $this->assertNotSame([], $matches[0]);

        foreach (array_unique($matches[0]) as $address) {
            $this->assertStringEndsWith('@example.test', $address);
        }
    }

    private function consume(): void
    {
        $output = $this->exec(['ddev', 'exec', 'contao-console', 'messenger:consume', 'contao_prio_high', '--limit=5', '--time-limit=10'], null, $exit);
        $this->assertSame(0, $exit, $output);
    }

    private function mailpitCount(): int
    {
        return (int) $this->mailpit('')['messages_count'];
    }

    private function mailpitLatestRecipient(): string
    {
        return (string) ($this->mailpit('?limit=1')['messages'][0]['To'][0]['Address'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function mailpit(string $query): array
    {
        $output = $this->exec(['ddev', 'exec', 'curl', '-s', 'http://localhost:8025/api/v1/messages'.$query], null, $exit);
        $this->assertSame(0, $exit, $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
