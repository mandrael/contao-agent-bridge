<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * N0: Legenden mit beliebigem Suffix, writable:false nur für Widgets ohne submitInput (dcaWizard) und
 * record:delete --dry-run mit Kaskade. Braucht Notification Center und die Booking-Testdaten (tests/live/booking-testdaten.sh).
 */
class DescribeDeleteTest extends IntegrationTestCase
{
    public function testLegendSuffixAndDcaWizardNotWritable(): void
    {
        [$exit, $json] = $this->console(['agent:describe', 'tl_nc_message', '--type=mailer', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['email_priority', 'email_template'], $json['legends']['expert_legend'], 'Legend {expert_legend:collapsed} is recognized');
        $this->assertFalse($json['fields']['languages']['writable']);
        $this->assertArrayNotHasKey('writable', $json['fields']['title']);

        [$exit, $json] = $this->console(['agent:describe', 'tl_nc_language', '--type=mailer', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['language', 'fallback'], $json['legends']['general_legend']);
    }

    public function testPaletteOmitsDcaWizardAndUpdateRefusesIt(): void
    {
        $message = (int) $this->sqlValue('SELECT id FROM tl_nc_message ORDER BY id LIMIT 1');
        [$exit, $json] = $this->console(['agent:record:get', 'tl_nc_message', (string) $message, '--palette', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertArrayNotHasKey('languages', $json['record']);
        $this->assertArrayHasKey('title', $json['record']);

        $before = $this->sql('CHECKSUM TABLE tl_nc_message, tl_nc_language');
        [$exit, $json] = $this->console(['agent:record:update', 'tl_nc_message', (string) $message, '--operator=it-admin', '--dry-run'], ['languages' => null]);
        $this->assertSame([2, 'not_in_palette'], [$exit, $json['code']], json_encode($json));
        $this->assertSame(['languages'], array_keys($json['fields']));
        $this->assertSame($before, $this->sql('CHECKSUM TABLE tl_nc_message, tl_nc_language'));
    }

    /**
     * Felder ohne sql bleiben schreibbar, wenn Contao sie speichert: tl_node.tags (save_callback), 5.7: virtuelle Felder (targetColumn).
     */
    public function testFieldsWithoutColumnStayWritable(): void
    {
        [$exit, $json] = $this->console(['agent:describe', 'tl_node', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $tags = 0;

        foreach ($json['palettes'] as $palette) {
            [$exit, $described] = $this->console(['agent:describe', 'tl_node', '--type='.$palette, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($described));

            if (isset($described['fields']['tags'])) {
                ++$tags;
                $this->assertArrayNotHasKey('writable', $described['fields']['tags'], "tl_node.tags in $palette");
            }
        }

        $this->assertGreaterThan(0, $tags, 'tl_node.tags is described');

        // Nur 5.7: virtuelles Feld mit targetColumn.
        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--type=gallery', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        if (str_starts_with((string) ($this->console(['agent:skill', '--format=json'])[1]['contao_version'] ?? ''), '5.7')) {
            $this->assertArrayHasKey('serverPagination', $json['fields'], 'serverPagination exists in 5.7');
        }

        $this->assertArrayNotHasKey('writable', $json['fields']['serverPagination'] ?? []);
    }

    public function testDeleteDryRunReportsTheCascadeAndChangesNothing(): void
    {
        $event = (int) $this->sqlValue("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'");

        if (0 === $event) {
            $this->markTestSkipped('Booking test data missing (tests/live/booking-testdaten.sh).');
        }

        $tables = 'tl_calendar_events, tl_event_registration, tl_content, tl_undo, tl_version, tl_log';
        $before = $this->sql("CHECKSUM TABLE $tables");
        $queue = $this->sqlValue('SELECT COUNT(*) FROM tl_message_queue');

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_calendar_events', (string) $event, '--operator=it-admin', '--dry-run']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertTrue($json['dry_run']);
        $this->assertFalse($json['deleted']);
        $this->assertNull($json['undo_id']);
        $this->assertSame(3, $json['cascade']['tl_event_registration']);
        $this->assertSame(0, $json['mails_triggered']);
        $this->assertSame($before, $this->sql("CHECKSUM TABLE $tables"));
        $this->assertSame($queue, $this->sqlValue('SELECT COUNT(*) FROM tl_message_queue'));

        // Rechte wie echtes Löschen: ein Redakteur ohne Kalenderrechte darf auch den Probelauf nicht.
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_calendar_events', (string) $event, '--operator=it-norights', '--dry-run']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        $this->assertSame($before, $this->sql("CHECKSUM TABLE $tables"));
    }

    public function testRealDeleteReportsTheSameCascade(): void
    {
        $news = (int) $this->sqlValue("SELECT pid FROM tl_content WHERE ptable = 'tl_news' GROUP BY pid ORDER BY COUNT(*) DESC, pid LIMIT 1");
        $children = (int) $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE ptable = 'tl_news' AND pid = $news");
        $this->assertGreaterThan(0, $children);
        $tables = 'tl_news, tl_content';
        $before = $this->sql("CHECKSUM TABLE $tables");

        [$exit, $dry] = $this->console(['agent:record:delete', 'tl_news', (string) $news, '--operator=it-admin', '--dry-run']);
        $this->assertSame(0, $exit, json_encode($dry));
        $this->assertSame(['tl_content' => $children], $dry['cascade']);
        $this->assertSame($before, $this->sql("CHECKSUM TABLE $tables"));

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_news', (string) $news, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));

        try {
            $this->assertFalse($json['dry_run']);
            $this->assertSame($dry['cascade'], $json['cascade']);
            $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE ptable = 'tl_news' AND pid = $news"));
        } finally {
            [$exit, $undo] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($undo));
        }

        $this->assertSame($before, $this->sql("CHECKSUM TABLE $tables"));
    }
}
