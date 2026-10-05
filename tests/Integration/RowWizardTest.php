<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Core-rowWizard (Contao 5.7), Messung 05.10.2026 statt MultiColumnWizard (Entscheidung): Zielbild courseDates unter 5.7. Das
 * Kernfeld tl_content.data bekommt über tests/live/rw-dca-tl_content.php die Spalten von courseDates (Datum/Zeit als Text,
 * Pflichtspalte, Auswahl, Checkbox), nur während des Tests. Eigene Elemente (Überschrift mit Marker), Nachweis per SQL.
 *
 * Gegenproben (von Hand, 05.10.2026): rowWizardRows() sofort zurückgeben → unbekannte Spalte gespeichert (rot); die
 * Vollständigkeitsprüfung abschalten → Teilzeile gespeichert, Rest still null (rot); simpleRows() aus unsupportedWidget()
 * nehmen → Dateispalte schreibbar, Exit 2 statt 3 (rot). Review dsh/Codex Runde 1 eingearbeitet.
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
        try {
            if (isset($this->marker)) {
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_content' AND pid IN (SELECT id FROM tl_content WHERE headline LIKE '%{$this->marker}%')");
                $this->sql("DELETE FROM tl_content WHERE headline LIKE '%{$this->marker}%'");
            }
        } finally {
            if ($this->installed) {
                is_file($this->dir().'/contao/dca/tl_content.php') && unlink($this->dir().'/contao/dca/tl_content.php');

                is_dir($this->dir().'/contao/dca') && rmdir($this->dir().'/contao/dca');
                is_dir($this->dir().'/contao') && rmdir($this->dir().'/contao');
                $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
            }
        }

        if ($this->installed) {
            $this->assertSame(0, $exit ?? null, 'cache:clear after removing the test DCA');
        }

        parent::tearDown();
    }

    public function testRowsRoundTripAndStrictShape(): void
    {
        $this->install();
        $op = '--operator=it-admin';
        $article = $this->sqlValue("SELECT id FROM tl_article ORDER BY id LIMIT 1");
        $rows = [
            ['dateFrom' => '2026-11-10', 'dateTo' => '2026-11-12', 'timeStart' => '09:00', 'timeEnd' => '17:00', 'kind' => 'kurs', 'online' => true, 'enable' => '1'],
            ['dateFrom' => '2026-12-01', 'dateTo' => null, 'timeStart' => '10:30', 'timeEnd' => null, 'kind' => 'pruefung', 'online' => null, 'enable' => null],
        ];
        $row = $rows[1];

        // describe nennt Format, Pflicht und Optionen je Spalte.
        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--type=description_list', $op]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('dateFrom: string \"Y-m-d\" (required)', json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        $text = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        $this->assertStringContainsString('kind: string one of kurs|pruefung', $text);
        $this->assertStringContainsString('online: \\"1\\" or null', $text);
        $this->assertStringContainsString('enable: \\"1\\" or null}, every column in every row, 1 to 3 rows', $text);

        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, $op], ['type' => 'description_list', 'headline' => ['value' => $this->marker, 'unit' => 'h2'], 'data' => $rows]);
        $this->assertSame(0, $exit, json_encode($json) ?: '');
        $id = (string) $json['id'];
        $hex = fn (): string => (string) $this->sqlValue("SELECT HEX(data) FROM tl_content WHERE id = $id");

        // Gespeichert wie im Backend: Text im Format der Systemeinstellungen, Checkbox '1', fehlende Spalten null.
        $stored = unserialize((string) $this->sqlValue("SELECT data FROM tl_content WHERE id = $id"));
        $this->assertSame('2026-11-10', $stored[0]['dateFrom']);
        $this->assertSame('1', $stored[0]['online']);
        $this->assertSame('1', $stored[0]['enable']);
        $this->assertNull($stored[1]['enable'], 'switched off like the backend (not posted), not ""');
        $this->assertNull($stored[1]['dateTo']);
        $this->assertNull($stored[1]['online'], 'unchecked like the backend (not posted), not ""');

        // Rundlauf: record:get liefert die Liste, Zurückschreiben lässt die Spalte byte-gleich.
        [, $get] = $this->console(['agent:record:get', 'tl_content', $id, $op]);
        $this->assertSame('2026-12-01', $get['record']['data'][1]['dateFrom']);
        $this->assertSame(['1', null, '1', null], [$get['record']['data'][0]['online'], $get['record']['data'][1]['online'], $get['record']['data'][0]['enable'], $get['record']['data'][1]['enable']], 'record:get matches describe ("1" or null)');
        $before = $hex();
        $this->assertSame(0, $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $get['record']['data']])[0]);
        $this->assertSame($before, $hex());

        // Teilupdate eines anderen Felds lässt die Zeilen unverändert.
        $this->assertSame(0, $this->console(['agent:record:update', 'tl_content', $id, $op], ['headline' => ['value' => $this->marker.' neu', 'unit' => 'h2']])[0]);
        $this->assertSame($before, $hex());

        // Falsche Formen: Exit 2 vor Contao, Spalte unverändert (auch kein stilles Verwerfen unbekannter Spalten).
        $bad = [
            'unknown column' => [[$row + ['foo' => 'x']], 'data[0].foo'],
            'partial row (would null the rest)' => [[['dateFrom' => '2026-11-10']], 'data[0]'],
            'row without enable' => [[array_diff_key($row, ['enable' => true])], 'data[0]'],
            'object' => [$row, 'data'],
            'keyed rows' => [['a' => $row], 'data'],
            'string' => ['x', 'data'],
            'row as string' => [['x'], 'data[0]'],
            'empty row' => [[[]], 'data[0]'],
            'nested cell' => [[['dateFrom' => ['x' => 1]] + $row], 'data[0].dateFrom'],
            'too many rows' => [[$row, $row, $row, $row], 'data'],
            'too few rows' => [[], 'data'],
            'too few rows (null)' => [null, 'data'],
            'enable garbage' => [[['enable' => 'x'] + $row], 'data[0].enable'],
        ];

        foreach ($bad as $case => [$value, $path]) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $value]);
            $this->assertSame(2, $exit, $case.': '.json_encode($json));
            $this->assertSame('invalid_input', $json['code'], $case);
            $this->assertArrayHasKey($path, $json['fields'], $case);
            $this->assertSame($before, $hex(), $case);
        }

        // {} statt Liste (readJson markiert es als stdClass).
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], '{"data":{}}');
        $this->assertSame(2, $exit, json_encode($json) ?: '');
        $this->assertSame('list of rows', $json['fields']['data'] ?? null, 'rejected as object, not only by min');
        $this->assertSame($before, $hex());

        // Validierung der Unter-Widgets: Exit 2, nichts gespeichert.
        foreach ([[['dateFrom' => null] + $row], [['dateFrom' => '2026-02-31'] + $row], [['kind' => 'Arten'] + $row], [['dateFrom' => 1794268800] + $row]] as $value) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $value]);
            $this->assertSame(2, $exit, json_encode($json) ?: '');
            $this->assertSame('validation', $json['code']);
            $this->assertSame($before, $hex());
        }

        // Unbekannte Form vor dem Anlegen abgelehnt: keine Zeile entsteht.
        $count = $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE headline LIKE '%{$this->marker}%'");
        [$exit] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, $op], ['type' => 'description_list', 'headline' => ['value' => $this->marker.' x', 'unit' => 'h2'], 'data' => [['foo' => 'x']]]);
        $this->assertSame(2, $exit);
        $this->assertSame($count, $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE headline LIKE '%{$this->marker}%'"));

        // Eine Dateispalte sperrt das ganze Feld (Pfad- und Mount-Prüfung liefe an ihr vorbei), Lesen bleibt.
        file_put_contents($this->dir().'/contao/dca/tl_content.php', "\n\$GLOBALS['TL_DCA']['tl_content']['fields']['data']['fields']['file'] = ['label' => ['Datei', ''], 'inputType' => 'fileTree', 'eval' => ['fieldType' => 'radio', 'filesOnly' => true]];\n", FILE_APPEND);
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit);
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', $id, $op], ['data' => $get['record']['data']]);
        $this->assertSame(3, $exit, json_encode($json) ?: '');
        $this->assertSame('unsupported_widget', $json['fields']['data'] ?? null);
        $this->assertSame($before, $hex());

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
