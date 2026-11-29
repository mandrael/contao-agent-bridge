<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecordWriterHiddenFileFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['TL_DCA']['tl_x'] = [
            'palettes' => ['__selector__' => ['type'], 'default' => '{a_legend},label;{b_legend},published', 'other' => 'label'],
            'fields' => [
                'label' => ['inputType' => 'text', 'sql' => "varchar(255) NOT NULL default ''"],
                'photo' => ['eval' => ['versionize' => false], 'sql' => 'binary(16) NULL'],
                'locked' => ['exclude' => true, 'sql' => 'binary(16) NULL'],
                'shown' => ['inputType' => 'fileTree', 'sql' => 'binary(16) NULL'],
                'blob' => ['sql' => 'blob NULL'],
                'type' => ['sql' => 'binary(16) NULL'],
                'rendered' => ['input_field_callback' => 'strtoupper', 'sql' => 'binary(16) NULL'],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_DCA']['tl_x']);
    }

    public function testUuidColumn(): void
    {
        $this->assertTrue(RecordWriter::isUuidColumn('binary(16) NULL'));
        $this->assertTrue(RecordWriter::isUuidColumn('BINARY(16)'));
        $this->assertTrue(RecordWriter::isUuidColumn(['type' => 'binary', 'length' => 16, 'fixed' => true, 'notnull' => false]));
        $this->assertFalse(RecordWriter::isUuidColumn('binary(160) NULL'));
        $this->assertFalse(RecordWriter::isUuidColumn('blob NULL'));
        $this->assertFalse(RecordWriter::isUuidColumn(['type' => 'binary', 'length' => 16]));
        $this->assertFalse(RecordWriter::isUuidColumn(null));
    }

    public function testExposesOnlyConfiguredAndRequestedField(): void
    {
        $expose = $this->expose(['tl_x' => ['photo']]);

        $expose('tl_x', ['label' => 'x']);
        $this->assertArrayNotHasKey('inputType', $GLOBALS['TL_DCA']['tl_x']['fields']['photo']);

        $expose('tl_x', ['photo' => 'files/a.jpg']);
        // Nach den onload_callbacks noch einmal: nichts doppelt.
        $expose('tl_x', ['photo' => 'files/a.jpg']);

        $config = $GLOBALS['TL_DCA']['tl_x']['fields']['photo'];
        $this->assertSame('fileTree', $config['inputType']);
        // Ohne exclude in der DCA bleibt das Feld für Redakteure schreibbar wie vor dem Einhängen.
        $this->assertFalse($config['exclude']);
        $this->assertSame(['fieldType' => 'radio', 'filesOnly' => true, 'multiple' => false, 'binary' => true, 'versionize' => false], $config['eval']);
        $this->assertSame('{a_legend},label;{b_legend},published,photo', $GLOBALS['TL_DCA']['tl_x']['palettes']['default']);
        $this->assertSame('label,photo', $GLOBALS['TL_DCA']['tl_x']['palettes']['other']);
        $this->assertSame(['type'], $GLOBALS['TL_DCA']['tl_x']['palettes']['__selector__']);
    }

    public function testSecondCallToleratesReorderedEvalAndRestoresARemovedExclude(): void
    {
        $expose = $this->expose(['tl_x' => ['photo']]);
        $expose('tl_x', ['photo' => 'files/a.jpg']);
        // Wie ein onload_callback, der eval neu zusammensetzt und exclude entfernt.
        $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['eval'] = array_reverse($GLOBALS['TL_DCA']['tl_x']['fields']['photo']['eval'], true);
        unset($GLOBALS['TL_DCA']['tl_x']['fields']['photo']['exclude']);
        $expose('tl_x', ['photo' => 'files/a.jpg']);

        $this->assertFalse($GLOBALS['TL_DCA']['tl_x']['fields']['photo']['exclude']);
    }

    public function testKeepsExcludeFromTheDca(): void
    {
        $this->expose(['tl_x' => ['locked']])('tl_x', ['locked' => 'files/a.jpg']);

        $this->assertTrue($GLOBALS['TL_DCA']['tl_x']['fields']['locked']['exclude']);
    }

    /**
     * Wie ein onload_callback zwischen den beiden Aufrufen.
     */
    #[DataProvider('callbackChanges')]
    public function testCallbackChangesAfterExposingAreRefused(\Closure $change): void
    {
        $expose = $this->expose(['tl_x' => ['photo']]);
        $expose('tl_x', ['photo' => 'files/a.jpg']);
        $change();

        $this->expectException(AgentException::class);
        $expose('tl_x', ['photo' => 'files/a.jpg']);
    }

    /**
     * @return iterable<array{\Closure}>
     */
    public static function callbackChanges(): iterable
    {
        yield 'Widget' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['inputType'] = 'text'; }];
        yield 'Mehrfachauswahl' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['eval']['multiple'] = true; }];
        yield 'Ordner' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['eval']['filesOnly'] = false; }];
        yield 'UUID-Text' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['eval']['binary'] = false; }];
        yield 'Selektor' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['palettes']['__selector__'][] = 'photo'; }];
        yield 'input_field_callback' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['input_field_callback'] = 'strtoupper'; }];
        yield 'Spalte' => [static function (): void { $GLOBALS['TL_DCA']['tl_x']['fields']['photo']['sql'] = 'blob NULL'; }];
    }

    /**
     * Ein onload_callback baut den Feldeintrag neu auf (Marker und festgehaltenes exclude weg): nicht als erstes Einhängen werten.
     */
    public function testRebuiltFieldAfterExposingIsRefused(): void
    {
        $expose = $this->expose(['tl_x' => ['locked']]);
        $exposed = [];
        $expose('tl_x', ['locked' => 'files/a.jpg'], $exposed);
        $GLOBALS['TL_DCA']['tl_x']['fields']['locked'] = ['sql' => 'binary(16) NULL'];

        $this->expectException(AgentException::class);
        $expose('tl_x', ['locked' => 'files/a.jpg'], $exposed);
    }

    public function testUnconfiguredFieldStaysHidden(): void
    {
        $this->expose([])('tl_x', ['photo' => 'files/a.jpg']);

        $this->assertArrayNotHasKey('inputType', $GLOBALS['TL_DCA']['tl_x']['fields']['photo']);
        $this->assertStringNotContainsString('photo', $GLOBALS['TL_DCA']['tl_x']['palettes']['default']);
    }

    #[DataProvider('wrongFields')]
    public function testRejectsFieldsThatAreNotHiddenUuidColumns(string $field): void
    {
        $this->expectException(AgentException::class);
        $this->expose(['tl_x' => [$field]])('tl_x', [$field => 'files/a.jpg']);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function wrongFields(): iterable
    {
        yield 'Eingabefeld vorhanden' => ['shown'];
        yield 'keine UUID-Spalte' => ['blob'];
        yield 'nicht in der DCA' => ['missing'];
        yield 'Selektor' => ['type'];
        yield 'input_field_callback' => ['rendered'];
    }

    /**
     * @param array<string, list<string>> $hidden
     */
    private function expose(array $hidden): \Closure
    {
        $writer = (new \ReflectionClass(RecordWriter::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RecordWriter::class, 'hiddenFileFields'))->setValue($writer, $hidden);

        return (new \ReflectionMethod(RecordWriter::class, 'exposeHiddenFileFields'))->getClosure($writer);
    }
}
