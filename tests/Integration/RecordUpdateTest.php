<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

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
        $this->warmCache(self::PAGE);

        [$tstamp, $version, $logId] = $this->state();
        $headline = 'Content elements ✓ – '.$this->marker;

        [$exit, $json] = $this->console(
            ['agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin'],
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
        $this->assertSame(['BE', 'agent', 'contao-agent-bridge/it-admin'], \array_slice($last, 0, 3));
        $this->assertStringContainsString('updated tl_content.id='.$this->id, $last[3]);
        $this->assertStringContainsString('Version '.$json['version'].' of record', end($log)[3]);

        [$headers, $body] = $this->http(self::PAGE);
        $this->assertDoesNotMatchRegularExpression('/contao-cache: fresh/i', $headers, 'Cache tags must invalidate the page');
        $this->assertStringContainsString('class="'.$this->marker.' content-text"', $body);
    }

    public function testEditorKeepsInsertTagsVerbatim(): void
    {
        $text = '<p>'.$this->marker.' {{link_url::1}} &amp; „Zitat“ – ok</p>';

        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $this->id, '--operator=it-editor'], ['text' => $text]);

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($text, $this->sqlValue("SELECT text FROM tl_content WHERE id = $this->id"));
        $this->assertSame('h.lewis', $this->sqlValue("SELECT username FROM tl_version WHERE fromTable = 'tl_content' AND pid = $this->id ORDER BY version DESC LIMIT 1"));
    }

    public function testRejectedWritesLeaveRecordAndCacheUntouched(): void
    {
        $this->warmCache(self::PAGE);
        $before = $this->state();
        $valid = ['cssID' => ['', $this->marker]];
        // Eine vorhandene Datei: unbekannte Dateien lehnt die Bridge schon vorher mit invalid_input ab (FilesReadTest).
        $file = 'files/contaodemo/media/demo-images/contao-on-blue.jpg';
        $cases = [
            ['it-norights', $valid, 3, 'denied'],
            ['nobody', $valid, 3, 'denied'],
            ['it-admin', ['singleSRC' => $file], 2, 'not_in_palette'],
            // Gültiges Feld plus Feld außerhalb der Palette: submit() darf gar nicht erst laufen.
            ['it-admin', $valid + ['singleSRC' => $file], 2, 'not_in_palette'],
            ['it-admin', $valid + ['start' => 'no date'], 2, 'validation'],
            ['it-admin', ['nosuchfield' => 1], 2, 'unknown_field'],
            ['it-admin', ['tstamp' => 1], 3, 'denied'],
            ['it-admin', ['pid' => 1], 3, 'denied'],
            ['it-admin', ['sorting' => 1], 3, 'denied'],
        ];

        foreach ($cases as [$operator, $values, $exitCode, $code]) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $this->id, '--operator='.$operator], $values);

            $this->assertSame([$exitCode, $code], [$exit, $json['code']], $operator.' '.json_encode($values));

            if ('validation' === $code) {
                $this->assertArrayHasKey('start', $json['fields']);
            }
        }

        $this->assertSame($before, $this->state());
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0], 'Rejected writes must not invalidate the HTTP cache');
    }

    public function testListForSingleValueFieldIsRefused(): void
    {
        // Widget::validator() prüft bei einem Array nur die Einträge (auch [] umgeht das Pflichtfeld), DC_Table serialisiert es.
        $page = (int) $this->sqlValue("SELECT id FROM tl_page WHERE alias = 'content-elements'");
        $this->assertGreaterThan(0, $page);
        $row = fn (): array => $this->sql("SELECT * FROM tl_page WHERE id = $page");
        $before = $row();
        $title = (string) $this->sqlValue("SELECT title FROM tl_page WHERE id = $page");
        $get = fn (): string => $this->console(['agent:record:get', 'tl_page', (string) $page])[1]['fingerprint'];
        $fingerprint = $get();

        // text, textarea, select, checkbox ohne eval.multiple
        foreach ([['title' => []], ['title' => ['a']], ['description' => ['a']], ['robots' => ['index,follow']], ['protected' => ['1']], ['hide' => []]] as $values) {
            foreach ([['--dry-run'], []] as $options) {
                [$exit, $json] = $this->console(['agent:record:update', 'tl_page', (string) $page, ...$options, '--operator=it-admin'], $values);
                $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($values).' '.json_encode($json));
                $this->assertSame(['invalid'], array_values($json['fields']), json_encode($json));
            }
        }

        $this->assertSame($before, $row());
        $this->assertSame($fingerprint, $get());

        // Gegenprobe: gültiger Titel, Probelauf und echt.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_page', (string) $page, '--dry-run', '--operator=it-admin'], ['title' => $title.' '.$this->marker]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($before, $row());
        [$exit, $json] = $this->console(['agent:record:update', 'tl_page', (string) $page, '--operator=it-admin'], ['title' => $title.' '.$this->marker]);

        try {
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($title.' '.$this->marker, $this->sqlValue("SELECT title FROM tl_page WHERE id = $page"));
        } finally {
            $this->console(['agent:record:update', 'tl_page', (string) $page, '--operator=it-admin'], ['title' => $title]);
        }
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
            [$exit, $json] = $this->console(['agent:record:update', ...$args, '--operator=it-admin'], ['cssID' => ['', $this->marker]]);

            $this->assertSame([$exitCode, $code], [$exit, $json['code']], implode(' ', $args));
        }

        // Unbekannter Operator erfährt nichts über die Existenz von Datensätzen.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', '999999999', '--operator=nobody'], ['cssID' => ['', 'x']]);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    public function testVersionListHonoursTheTableBlocks(): void
    {
        // Wie record:get: Benutzertabellen und Kopien-Tabellen bleiben gesperrt, unbekannte Tabellen sind nicht vorhanden.
        foreach ([['tl_user', '1', 3, 'denied'], ['tl_user_group', '1', 3, 'denied'], ['tl_version', '1', 3, 'denied'], ['tl_undo', '1', 3, 'denied'], ['tl_nosuchtable', '1', 2, 'not_found']] as [$table, $id, $exitCode, $code]) {
            [$exit, $json] = $this->console(['agent:version:list', $table, $id]);
            $this->assertSame([$exitCode, $code], [$exit, $json['code'] ?? null], $table.' '.json_encode($json));
        }

        // Gegenprobe: ein erlaubter Datensatz wird weiter aufgelistet.
        [$exit, $json] = $this->console(['agent:version:list', 'tl_content', (string) $this->id]);
        $this->assertSame([0, $this->id], [$exit, $json['id'] ?? null], json_encode($json));
        $this->assertIsArray($json['versions']);
    }

    public function testTimestampIsWrittenInTheConfiguredDateFormat(): void
    {
        $timestamp = (int) (floor(time() / 60) * 60) + 86400;

        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin'], ['start' => $timestamp]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame((string) $timestamp, $this->sqlValue("SELECT start FROM tl_content WHERE id = $this->id"));

        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin'], ['start' => null]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('', $this->sqlValue("SELECT start FROM tl_content WHERE id = $this->id"));
    }

    public function testDryRunLeavesNoTrace(): void
    {
        $this->warmCache(self::PAGE);
        $before = $this->state();
        $cssId = $this->sqlValue("SELECT cssID FROM tl_content WHERE id = $this->id");

        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $this->id, '--operator=it-admin', '--dry-run'], ['cssID' => ['', $this->marker]]);

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertTrue($json['dry_run']);
        $this->assertSame(['cssID'], $json['changed']);
        $this->assertSame(['', $this->marker], $json['values']['cssID']);
        $this->assertNull($json['version']);
        $this->assertSame($before, $this->state());
        $this->assertSame($cssId, $this->sqlValue("SELECT cssID FROM tl_content WHERE id = $this->id"));
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0], 'A dry run must not invalidate the HTTP cache');
    }

    /**
     * Rundlauf record:get → record:update ohne Änderung ist byte-gleich, auch mit " ' < & # ( ) = in Textfeldern: Contao
     * speichert sie als Entitäten (&#34; …), und erneutes Posten darf sie nicht noch einmal kodieren (&&#35;34;).
     */
    public function testGetUpdateRoundTripKeepsEntities(): void
    {
        $text = 'R "d" \'s\' <b> & #1 (x)=y '.$this->marker;
        $page = (int) $this->sqlValue("SELECT id FROM tl_page WHERE type = 'regular' ORDER BY id LIMIT 1");
        $news = (int) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');
        $cases = [
            ['tl_content', $this->id, ['headline' => ['unit' => 'h2', 'value' => $text], 'cssID' => ['id-'.$this->marker, 'k & "q" <x>']]],
            ['tl_page', $page, ['title' => $text]],
            ['tl_news', $news, ['headline' => $text]],
        ];

        foreach ($cases as [$table, $id, $values]) {
            $columns = implode(', ', array_map(static fn (string $field): string => "HEX($field)", array_keys($values)));
            $original = $this->sql("SELECT $columns FROM $table WHERE id = $id")[0];

            try {
                [$exit, $json] = $this->console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], $values);
                $this->assertSame(0, $exit, json_encode($json));
                $stored = $this->sql("SELECT $columns FROM $table WHERE id = $id")[0];
                $this->assertStringContainsString(strtoupper(bin2hex('&#34;')), implode('', $stored), $table.': Contao stores entities');

                [, $json] = $this->console(['agent:record:get', $table, (string) $id]);
                $payload = array_intersect_key($json['record'], $values);
                [$exit, $json] = $this->console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], $payload);
                $this->assertSame([0, []], [$exit, $json['changed'] ?? null], $table.' '.json_encode($json));
                $this->assertSame($stored, $this->sql("SELECT $columns FROM $table WHERE id = $id")[0], $table.': round trip must be byte-identical');
            } finally {
                $set = implode(', ', array_map(static fn (string $field, string $hex): string => "$field = ".('' === $hex ? "''" : "UNHEX('$hex')"), array_keys($values), $original));
                $this->sql("UPDATE $table SET $set WHERE id = $id");
            }
        }
    }

    /**
     * Orakel Backend: gespeicherte Werte mit wörtlichen Entitäten (&amp; &copy; &nbsp; &lt;b&gt; &#34;) und rohen Zeichen;
     * Speichern im echten Backend ohne Änderung (be.py, Formular wie der Browser) und record:get → update ergeben dieselben
     * Bytes, ein zweiter Rundlauf ändert nichts. Braucht den Backend-Testbenutzer (.acli-rsce-user), sonst übersprungen.
     */
    public function testNullRoundTripMatchesTheBackend(): void
    {
        $dir = (string) getenv('ACLI_DDEV');

        if (!is_file($dir.'/.acli-rsce-user')) {
            $this->markTestSkipped('No backend test user (.acli-rsce-user) in this instance.');
        }

        $text = 'A &amp; B &copy; C&nbsp;D &lt;b&gt; &#34;q&#34; &#39;s&#39; roh & "x" \'y\' <z> #1 (p)=v '.$this->marker;
        $page = (int) $this->sqlValue("SELECT id FROM tl_page WHERE type = 'regular' ORDER BY id LIMIT 1");
        $news = (int) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');
        $cases = [
            ['tl_content', $this->id, 'do=article&table=tl_content', ['headline' => serialize(['unit' => 'h2', 'value' => $text]), 'cssID' => serialize([$text, 'c']), 'text' => '<p>'.$text.'</p>']],
            ['tl_page', $page, 'do=page', ['title' => $text]],
            ['tl_news', $news, 'do=news&table=tl_news', ['headline' => $text]],
        ];

        foreach ($cases as [$table, $id, $query, $values]) {
            $columns = implode(', ', array_map(static fn (string $field): string => "HEX($field)", array_keys($values)));
            $original = $this->sql("SELECT $columns FROM $table WHERE id = $id")[0];
            $seed = fn () => $this->sql("UPDATE $table SET ".implode(', ', array_map(static fn (string $field, string $value): string => "$field = UNHEX('".bin2hex($value)."')", array_keys($values), $values))." WHERE id = $id");

            try {
                $seed();
                $out = $this->exec(['python3', __DIR__.'/../live/rsce-backend/be.py', $dir, 'edit'], json_encode(['path' => "/contao?$query&act=edit&id=$id", 'values' => (object) []], JSON_THROW_ON_ERROR), $exit);
                $this->assertSame(0, $exit, $table.' be.py: '.$out);
                $backend = $this->sql("SELECT $columns FROM $table WHERE id = $id")[0];

                $seed();

                for ($round = 1; $round <= 2; ++$round) {
                    [, $json] = $this->console(['agent:record:get', $table, (string) $id]);
                    [$exit, $json] = $this->console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], array_intersect_key($json['record'], $values));
                    $this->assertSame(0, $exit, $table.' '.json_encode($json));
                    $this->assertSame($backend, $this->sql("SELECT $columns FROM $table WHERE id = $id")[0], "$table round $round: bytes must match the backend");
                }
            } finally {
                $set = implode(', ', array_map(static fn (string $field, string $hex): string => "$field = ".('' === $hex ? "''" : "UNHEX('$hex')"), array_keys($values), $original));
                $this->sql("UPDATE $table SET $set WHERE id = $id");
            }
        }
    }

    /**
     * Felder mit useRawRequestData (tl_content.html) liest Contao ungefiltert: die Bridge löst dort nichts auf, aus
     * &lt;script&gt; wird kein Markup (numerische Entitäten löst Contao bei diesem Feld selbst auf, das bleibt außen vor).
     */
    public function testRawRequestFieldsAreNotDecoded(): void
    {
        $id = (int) $this->sqlValue("SELECT id FROM tl_content WHERE type = 'html' AND ptable = 'tl_article' ORDER BY id LIMIT 1");
        $this->assertGreaterThan(0, $id);
        $original = (string) $this->sqlValue("SELECT HEX(html) FROM tl_content WHERE id = $id");
        $html = '<p>&lt;script&gt;x&lt;/script&gt; &amp; &copy;</p>';

        try {
            $this->sql("UPDATE tl_content SET html = UNHEX('".bin2hex($html)."') WHERE id = $id");
            [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $id]);
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['html' => $json['record']['html']]);
            $this->assertSame([0, []], [$exit, $json['changed'] ?? null], json_encode($json));
            $this->assertSame($html, hex2bin((string) $this->sqlValue("SELECT HEX(html) FROM tl_content WHERE id = $id")));
        } finally {
            $this->sql("UPDATE tl_content SET html = ".('' === $original ? "''" : "UNHEX('$original')")." WHERE id = $id");
        }
    }

    public function testListForRadioTableFieldIsRefused(): void
    {
        // tl_layout.rows und cols sind skalare radioTable-Felder: RadioTable::validate() ließ [] durch, DC_Table serialisierte es.
        // Contao 5.7: rows/cols stehen nur in der Palette des klassischen Layouttyps (default), nicht in modern.
        $modern = null !== $this->sqlValue("SHOW COLUMNS FROM tl_layout LIKE 'type'") ? ['type' => 'default', 'template' => 'fe_page'] : [];
        [$exit, $json] = $this->console(['agent:record:create', 'tl_layout', '--into=1', '--operator=it-admin'], ['name' => $this->marker, 'rows' => '2rwh'] + $modern);
        $this->assertSame(0, $exit, json_encode($json));
        $id = (int) $json['id'];

        try {
            $row = fn (): array => $this->sql("SELECT * FROM tl_layout WHERE id = $id");
            $before = $row();

            foreach ([['rows' => []], ['cols' => []], ['rows' => ['1rw']]] as $values) {
                foreach ([['--dry-run'], []] as $options) {
                    [$exit, $json] = $this->console(['agent:record:update', 'tl_layout', (string) $id, ...$options, '--operator=it-admin'], $values);
                    $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($values).' '.json_encode($json));
                    $this->assertSame(['invalid'], array_values($json['fields']), json_encode($json));
                }
            }

            $this->assertSame($before, $row());

            // Gegenprobe: gültiger Einzelwert, Probelauf ändert nichts, echt schreibt.
            [$exit, $json] = $this->console(['agent:record:update', 'tl_layout', (string) $id, '--dry-run', '--operator=it-admin'], ['rows' => '1rw']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($before, $row());
            [$exit, $json] = $this->console(['agent:record:update', 'tl_layout', (string) $id, '--operator=it-admin'], ['rows' => '1rw']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame('1rw', $this->sqlValue("SELECT `rows` FROM tl_layout WHERE id = $id"));
        } finally {
            $this->console(['agent:record:delete', 'tl_layout', (string) $id, '--operator=it-admin']);
        }
    }

    public function testEmptyImageSizeFromRecordGetCanBeWrittenBack(): void
    {
        // record:get liefert für eine leere Bildgröße '' (DB-Standard); das Zurückschreiben stürzte im Widget ab.
        // 5.7: Twig-Layout (die Standardpalette verlangt dort ein Seiten-Template aus einer Liste).
        $modern = null !== $this->sqlValue("SHOW COLUMNS FROM tl_layout LIKE 'type'") ? ['type' => 'modern', 'template' => 'page/layout'] : [];
        [$exit, $json] = $this->console(['agent:record:create', 'tl_layout', '--into=1', '--operator=it-admin'], ['name' => $this->marker, 'lightboxSize' => ''] + $modern);
        $this->assertSame(0, $exit, json_encode($json));

        try {
            [$exit, $got] = $this->console(['agent:record:get', 'tl_layout', (string) $json['id'], '--operator=it-admin']);
            $this->assertSame(0, $exit);
            [$exit, $update] = $this->console(['agent:record:update', 'tl_layout', (string) $json['id'], '--operator=it-admin'], ['lightboxSize' => $got['record']['lightboxSize']]);
            $this->assertSame(0, $exit, json_encode($update));
        } finally {
            $this->console(['agent:record:delete', 'tl_layout', (string) $json['id'], '--operator=it-admin']);
        }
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
