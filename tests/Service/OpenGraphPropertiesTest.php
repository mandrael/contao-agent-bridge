<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\OpenGraphProperties;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use PHPUnit\Framework\TestCase;

/**
 * og_properties (numero2/contao-opengraph3) ohne Instanz: Lesen als Liste, unbekannte Formen bleiben Text, und jede Widget-
 * Klasse außer den beiden gemessenen sperrt das Feld (fail-closed). Nachweise mit Contao: tests/Integration/ProdLueckenTest.php.
 */
class OpenGraphPropertiesTest extends TestCase
{
    private mixed $ffl;

    protected function setUp(): void
    {
        $this->ffl = $GLOBALS['BE_FFL'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_FFL'] = $this->ffl;
    }

    public function testStoredRowsAreReadAsList(): void
    {
        $stored = serialize([['og_locale', 'de_AT'], ['og_book_release_date', 1791203400], ['', '']]);

        $this->assertSame([
            ['property' => 'og_locale', 'value' => 'de_AT'],
            ['property' => 'og_book_release_date', 'value' => 1791203400],
            ['property' => '', 'value' => ''],
        ], RecordReader::decodeValue(['inputType' => OpenGraphProperties::INPUT], $stored));
    }

    public function testUnknownShapesStayText(): void
    {
        foreach ([
            serialize(['a' => ['og_locale', 'x']]),
            serialize([['og_locale']]),
            serialize([['og_locale', 'x', 'y']]),
            serialize([[1 => 'x', 0 => 'og_locale']]),
            serialize([['og_locale', ['x']]]),
            'kein Array',
        ] as $stored) {
            $this->assertSame($stored, OpenGraphProperties::decode($stored), $stored);
        }

        $this->assertNull(OpenGraphProperties::decode(null));
    }

    public function testOnlyTheMeasuredWidgetClassesAreWritable(): void
    {
        $config = ['inputType' => OpenGraphProperties::INPUT];

        // Vorhandene Klasse, aber nicht gemessen (z. B. eine künftige Version): gesperrt wie ein MultiColumnWizard.
        $GLOBALS['BE_FFL'] = [OpenGraphProperties::INPUT => \ArrayObject::class];
        $this->assertTrue(RecordReader::unsupportedWidget($config));

        // Gemessene Klasse ohne installiertes Paket: gesperrt (class_exists).
        $GLOBALS['BE_FFL'] = [OpenGraphProperties::INPUT => 'numero2\\OpenGraph3\\OpenGraphProperties'];
        $this->assertTrue(RecordReader::unsupportedWidget($config));
        $this->assertFalse(OpenGraphProperties::supported(\ArrayObject::class));

        // Registrierung mit führendem Backslash: dieselbe Version (post() setzt _rows nur für 5.x).
        $this->assertSame(5, OpenGraphProperties::version('\\numero2\\Opengraph3Bundle\\Widget\\OpenGraphPropertiesWidget'));
        $this->assertSame(5, OpenGraphProperties::version('numero2\\Opengraph3Bundle\\Widget\\OpenGraphPropertiesWidget'));
        $this->assertSame(4, OpenGraphProperties::version('\\numero2\\OpenGraph3\\OpenGraphProperties'));
        $this->assertNull(OpenGraphProperties::version(\ArrayObject::class));
        $this->assertNull(OpenGraphProperties::version(null));

        // Andere Felder mit vorhandener Klasse bleiben schreibbar.
        $GLOBALS['BE_FFL'] = ['text' => \ArrayObject::class];
        $this->assertFalse(RecordReader::unsupportedWidget(['inputType' => 'text']));
    }
}
