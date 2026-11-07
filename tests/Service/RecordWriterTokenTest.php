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

        $escape = '\\'.'u0054';

        $this->assertTrue($mentions('{"apiToken":"x"}'));
        $this->assertStringNotContainsStringIgnoringCase('token', '{"api'.$escape.'oken":"x"}');
        $this->assertTrue($mentions('{"api'.$escape.'oken":"x"}'));
        // Zahlenüberlauf: json_encode scheitert an INF, die Prüfung darf trotzdem nicht durchlassen.
        $this->assertTrue($mentions('{"api'.$escape.'oken":"x","p":1e400}'));
        $this->assertTrue($mentions('{"a":{"b":"tOKEN"}}'));
        $this->assertTrue($mentions('a:1:{s:8:"apiToken";s:1:"x";}'));
        $this->assertFalse($mentions('{"text":"Grüße"}'));
        $this->assertFalse($mentions(''));
        $this->assertFalse($mentions('{"sections":[{"rows":[{"cards":[{"title":"alt"}]}]}]}'));
    }
}
