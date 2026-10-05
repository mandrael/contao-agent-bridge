<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Core-rowWizard (Contao 5.7), Messung 05.10.2026 statt MultiColumnWizard (Entscheidung): Zielbild courseDates unter 5.7. Das
 * Kernfeld tl_content.data bekommt über tests/live/rw-dca-tl_content.php die Spalten von courseDates (Datum/Zeit als Text,
 * Pflichtspalte, Auswahl, Checkbox), nur während des Tests. Eigene Elemente (Überschrift mit Marker), Nachweis per SQL.
 *
 * Gegenprobe (von Hand): RecordWriter::rowWizardRows() durch `return $value ?? [];` ersetzen → unbekannte Spalte, Objekt und
 * Zeile ohne Spalten werden gespeichert bzw. enden mit Exit 1 (rot).
 */
class RowWizardTest extends IntegrationTestCase
{
    private string $marker;

    private bool $installed = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (null === $this->sqlValue("SHOW COLUMNS FROM tl_content LIKE 'jsonData'")) {
            $this->markTestSkipped('rowWizard erst ab Contao 5.7.');
        }

        $this->marker = 'acli-rw-'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        if (isset($this->marker)) {
            $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_content' AND pid IN (SELECT id FROM tl_content WHERE headline LIKE '%{$this->marker}%')");
            $this->sql("DELETE FROM tl_content WHERE headline LIKE '%{$this->marker}%'");
        }

        if ($this->installed) {
            unlink($this->dir().'/contao/dca/tl_content.php');
            rmdir($this->dir().'/contao/dca');
            rmdir($this->dir().'/contao');
            $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
            $this->assertSame(0, $exit, 'cache:clear after removing the test DCA');
        }

        parent::tearDown();
    }

    public function testRowsRoundTripAndStrictShape(): void
    {
        $this->install();
        $op = '--operator=it-admin';
        $article = $this->sqlValue("SELECT id FROM tl_article ORDER BY id LIMIT 1");
        $rows = [
            ['dateFrom' => '2026-11-10', 'dateTo' => '2026-11-12', 'timeStart' => '09:00', 'timeEnd' => '17:00', 'kind' => 'kurs', 'online' => true],
            ['dateFrom' => '2026-12-01', 'timeStart' => '10:30', 'kind' => 'pruefung'],
        ];

        // describe nennt Format, Pflicht und Optionen je Spalte.
        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--type=description_list', $op]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('dateFrom: string \"Y-m-d\" (required)', json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        $this->assertStringContainsString('kind: string one of kurs|pruefung', json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');

        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, $op], ['type' => 'description_list', 'headline' => ['value' => $this->marker, 'unit' => 'h2'], 'data' => $rows]);
        $this->assertSame(0, $exit, json_encode($json) ?: '');
        $id = (string) $json['id'];
        $hex = fn (): string => (string) $this->sqlValue("SELECT HEX(data) FROM tl_content WHERE id = $id");

        // Gespeichert wie im Backend: Text im Format der Systemeinstellungen, Checkbox '1', fehlende Spalten null.
        $stored = unserialize((string) $this->sqlValue("SELECT data FROM tl_content WHERE id = $id"));
        $this->assertSame('2026-11-10', $stored[0]['dateFrom']);
        $this->assertSame('1', $stored[0]['online']);
        $this->assertNull($stored[1]['dateTo']);

        // Rundlauf: record:get liefert die Liste, Zurückschreiben lässt die Spalte byte-gleich.
        [, $get] = $this->console(['agent:record:get', 'tl_content', $id, $op]);
        $this->assertSame('2026-12-01', $get['record']['data'][1]['dateFrom']);
        $before = $hex();
        $this->assertSame(0, $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $get['record']['data']])[0]);
        $this->assertSame($before, $hex());

        // Teilupdate eines anderen Felds lässt die Zeilen unverändert.
        $this->assertSame(0, $this->console(['agent:record:update', 'tl_content', $id, $op], ['headline' => ['value' => $this->marker.' neu', 'unit' => 'h2']])[0]);
        $this->assertSame($before, $hex());

        // Falsche Formen: Exit 2 vor Contao, Spalte unverändert (auch kein stilles Verwerfen unbekannter Spalten).
        $bad = [
            'unknown column' => [[['dateFrom' => '2026-11-10', 'foo' => 'x']], 'data[0].foo'],
            'object' => [['dateFrom' => '2026-11-10'], 'data'],
            'keyed rows' => [['a' => ['dateFrom' => '2026-11-10']], 'data'],
            'string' => ['x', 'data'],
            'row as string' => [['x'], 'data[0]'],
        ];

        foreach ($bad as $case => [$value, $path]) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $value]);
            $this->assertSame(2, $exit, $case.': '.json_encode($json));
            $this->assertSame('invalid_input', $json['code'], $case);
            $this->assertArrayHasKey($path, $json['fields'], $case);
            $this->assertSame($before, $hex(), $case);
        }

        // Validierung der Unter-Widgets: Exit 2, nichts gespeichert.
        foreach ([[['dateTo' => '2026-11-12']], [['dateFrom' => '2026-02-31']], [['dateFrom' => '2026-11-10', 'kind' => 'zzz']], [['dateFrom' => 1794268800]]] as $value) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $value]);
            $this->assertSame(2, $exit, json_encode($json) ?: '');
            $this->assertSame('validation', $json['code']);
            $this->assertSame($before, $hex());
        }

        // null (record:get einer leeren Spalte) und [] heißen keine Zeile.
        foreach ([null, []] as $value) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $value]);
            $this->assertSame(0, $exit, json_encode($json) ?: '');
            $this->assertSame([], unserialize((string) $this->sqlValue("SELECT data FROM tl_content WHERE id = $id")) ?: []);
        }
    }

    private function install(): void
    {
        $this->assertDirectoryDoesNotExist($this->dir().'/contao');
        mkdir($this->dir().'/contao/dca', 0755, true);
        $this->installed = true;
        copy(\dirname(__DIR__).'/live/rw-dca-tl_content.php', $this->dir().'/contao/dca/tl_content.php');
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    private function dir(): string
    {
        return (string) getenv('ACLI_DDEV');
    }
}
