<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Tests\Integration;

/**
 * M1: record:update läuft über den Speicherweg des Backends (Contao-Demo, Seite "content-elements").
 */
class RecordUpdateTest extends IntegrationTestCase
{
    private const PAGE = 'content-elements.html';

    private int $id;

    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->id = (int) $this->sqlValue(
            "SELECT c.id FROM tl_content c JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
             JOIN tl_page p ON p.id = a.pid WHERE p.alias = 'content-elements' AND c.type = 'text'
             ORDER BY a.sorting, c.sorting LIMIT 1",
        );

        $this->assertGreaterThan(0, $this->id, 'Demo element not found');
        $this->marker = 'acli-'.bin2hex(random_bytes(4));
    }

    public function testUpdateRunsTheBackendLifecycle(): void
    {
        $this->warmCache();

        [$tstamp, $version, $logId] = $this->state();
        $headline = 'Content elements ✓ – '.$this->marker;

        [$exit, $json] = $this->console(
            ['contao:agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin'],
            ['headline' => ['value' => $headline, 'unit' => 'h1'], 'cssID' => ['', $this->marker]],
        );

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['headline', 'cssID'], $json['changed']);
        // Beim ersten Speichern legt Versions::initialize() zusätzlich die Ausgangsversion 1 an.
        $this->assertSame(max($version, 1) + 1, $json['version']);

        $row = $this->sql("SELECT tstamp, headline, cssID FROM tl_content WHERE id = $this->id")[0];
        $this->assertGreaterThan($tstamp, (int) $row[0]);
        $this->assertSame(['unit' => 'h1', 'value' => $headline], unserialize($row[1]));
        $this->assertSame(['', $this->marker], unserialize($row[2]));

        $newVersion = $this->sql("SELECT username, editUrl, active FROM tl_version WHERE fromTable = 'tl_content' AND pid = $this->id ORDER BY version DESC LIMIT 1")[0];
        $this->assertSame(['agent', "contao?do=article&table=tl_content&act=edit&id=$this->id", '1'], $newVersion);

        $log = $this->sql("SELECT source, username, browser, text FROM tl_log WHERE id > $logId ORDER BY id");
        $last = array_pop($log);
        $this->assertSame(['BE', 'agent', 'contao-agent-cli/it-admin'], \array_slice($last, 0, 3));
        $this->assertStringContainsString('updated tl_content.id='.$this->id, $last[3]);
        $this->assertStringContainsString('Version '.$json['version'].' of record', end($log)[3]);

        [$headers, $body] = $this->http(self::PAGE);
        $this->assertDoesNotMatchRegularExpression('/contao-cache: fresh/i', $headers, 'Cache tags must invalidate the page');
        $this->assertStringContainsString('class="'.$this->marker.' content-text"', $body);
    }

    public function testEditorKeepsInsertTagsVerbatim(): void
    {
        $text = '<p>'.$this->marker.' {{link_url::1}} &amp; „Zitat“ – ok</p>';

        [$exit, $json] = $this->console(['contao:agent:record:update', 'tl_content', (string) $this->id, '--operator=it-editor'], ['text' => $text]);

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($text, $this->sqlValue("SELECT text FROM tl_content WHERE id = $this->id"));
        $this->assertSame('h.lewis', $this->sqlValue("SELECT username FROM tl_version WHERE fromTable = 'tl_content' AND pid = $this->id ORDER BY version DESC LIMIT 1"));
    }

    public function testRejectedWritesLeaveRecordAndCacheUntouched(): void
    {
        $this->warmCache();
        $before = $this->state();
        $valid = ['cssID' => ['', $this->marker]];
        $cases = [
            ['it-norights', $valid, 3, 'denied'],
            ['nobody', $valid, 3, 'denied'],
            ['it-admin', ['singleSRC' => 'files/x.jpg'], 2, 'not_in_palette'],
            // Gültiges Feld plus Feld außerhalb der Palette: submit() darf gar nicht erst laufen.
            ['it-admin', $valid + ['singleSRC' => 'files/x.jpg'], 2, 'not_in_palette'],
            ['it-admin', $valid + ['start' => 'no date'], 2, 'validation'],
            ['it-admin', ['nosuchfield' => 1], 2, 'unknown_field'],
            ['it-admin', ['tstamp' => 1], 3, 'denied'],
            ['it-admin', ['pid' => 1], 3, 'denied'],
            ['it-admin', ['sorting' => 1], 3, 'denied'],
        ];

        foreach ($cases as [$operator, $values, $exitCode, $code]) {
            [$exit, $json] = $this->console(['contao:agent:record:update', 'tl_content', (string) $this->id, '--operator='.$operator], $values);

            $this->assertSame([$exitCode, $code], [$exit, $json['code']], $operator.' '.json_encode($values));

            if ('validation' === $code) {
                $this->assertArrayHasKey('start', $json['fields']);
            }
        }

        $this->assertSame($before, $this->state());
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0], 'Rejected writes must not invalidate the HTTP cache');
    }

    public function testInvalidArgumentsAndBlockedTables(): void
    {
        $cases = [
            [['tl_content', $this->id.'oops'], 2, 'invalid_input'],
            [['tl_content', '1e2'], 2, 'invalid_input'],
            [['tl_content'], 2, 'invalid_input'],
            [['tl_user', '1'], 3, 'denied'],
            [['tl_nosuchtable', '1'], 2, 'not_found'],
        ];

        foreach ($cases as [$args, $exitCode, $code]) {
            [$exit, $json] = $this->console(['contao:agent:record:update', ...$args, '--operator=it-admin'], ['cssID' => ['', $this->marker]]);

            $this->assertSame([$exitCode, $code], [$exit, $json['code']], implode(' ', $args));
        }

        // Unbekannter Operator erfährt nichts über die Existenz von Datensätzen.
        [$exit, $json] = $this->console(['contao:agent:record:update', 'tl_content', '999999999', '--operator=nobody'], ['cssID' => ['', 'x']]);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    public function testTimestampIsWrittenInTheConfiguredDateFormat(): void
    {
        $timestamp = (int) (floor(time() / 60) * 60) + 86400;

        [$exit, $json] = $this->console(['contao:agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin'], ['start' => $timestamp]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame((string) $timestamp, $this->sqlValue("SELECT start FROM tl_content WHERE id = $this->id"));

        [$exit, $json] = $this->console(['contao:agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin'], ['start' => null]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('', $this->sqlValue("SELECT start FROM tl_content WHERE id = $this->id"));
    }

    public function testDryRunLeavesNoTrace(): void
    {
        $this->warmCache();
        $before = $this->state();
        $cssId = $this->sqlValue("SELECT cssID FROM tl_content WHERE id = $this->id");

        [$exit, $json] = $this->console(['contao:agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin', '--dry-run'], ['cssID' => ['', $this->marker]]);

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertTrue($json['dry_run']);
        $this->assertSame(['cssID'], $json['changed']);
        $this->assertSame(['', $this->marker], $json['values']['cssID']);
        $this->assertNull($json['version']);
        $this->assertSame($before, $this->state());
        $this->assertSame($cssId, $this->sqlValue("SELECT cssID FROM tl_content WHERE id = $this->id"));
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0], 'A dry run must not invalidate the HTTP cache');
    }

    private function warmCache(): void
    {
        $this->http(self::PAGE);
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0], 'Page must come from the HTTP cache');
    }

    /**
     * @return array{int, int, int} tstamp, neueste Versionsnummer, höchste tl_log-ID
     */
    private function state(): array
    {
        return [
            (int) $this->sqlValue("SELECT tstamp FROM tl_content WHERE id = $this->id"),
            (int) $this->sqlValue("SELECT COALESCE(MAX(version), 0) FROM tl_version WHERE fromTable = 'tl_content' AND pid = $this->id"),
            (int) $this->sqlValue('SELECT COALESCE(MAX(id), 0) FROM tl_log'),
        ];
    }
}
