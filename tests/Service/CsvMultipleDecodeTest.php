<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use PHPUnit\Framework\TestCase;

/**
 * Mehrfachauswahl mit eval.csv (countryselect_exclude, tl_node.languages): record:get liefert die Liste, die record:create
 * annimmt. Gegenprobe (von Hand, 07.10.2026): Zweig entfernt → "FR,IT" (rot); in der Matrix scheiterte der Rundlauf mit Exit 2.
 */
class CsvMultipleDecodeTest extends TestCase
{
    public function testCsvMultipleBecomesAList(): void
    {
        $config = ['inputType' => 'select', 'eval' => ['multiple' => true, 'csv' => ',']];

        $this->assertSame(['FR', 'IT'], RecordReader::decodeValue($config, 'FR,IT'));
        $this->assertSame(['FR'], RecordReader::decodeValue($config, 'FR'));
        $this->assertSame('', RecordReader::decodeValue($config, ''), 'empty stays as stored');
    }

    public function testWidgetsReadingACommaTextStayText(): void
    {
        $this->assertSame('1,2', RecordReader::decodeValue(['inputType' => 'cfgTags', 'eval' => ['multiple' => true, 'csv' => ',']], '1,2'));
        $this->assertSame('a,b', RecordReader::decodeValue(['inputType' => 'select', 'eval' => ['csv' => ',']], 'a,b'), 'not multiple');
    }
}
