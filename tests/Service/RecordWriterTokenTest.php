<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use PHPUnit\Framework\TestCase;

class RecordWriterTokenTest extends TestCase
{
    /**
     * version:restore lehnt Änderungen an JSON-Spalten ab, die „token“ enthalten, auch als Unicode-Escape (der Lesefilter
     * dekodiert ihn und schwärzt den Wert).
     */
    public function testMentionsTokenAlsoAsUnicodeEscape(): void
    {
        $mentions = (new \ReflectionMethod(RecordWriter::class, 'mentionsToken'))->getClosure();

        $this->assertTrue($mentions('{"apiToken":"x"}'));
        $this->assertTrue($mentions('{"apiToken":"x"}'));
        $this->assertTrue($mentions('{"a":{"b":"tOKEN"}}'));
        $this->assertTrue($mentions('a:1:{s:8:"apiToken";s:1:"x";}'));
        $this->assertFalse($mentions('{"text":"Grüße"}'));
        $this->assertFalse($mentions(''));
    }
}
