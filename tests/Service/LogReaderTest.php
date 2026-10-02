<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Tests\Service;

use Mandrael\ContaoAgentCliBundle\Service\LogReader;
use PHPUnit\Framework\TestCase;

class LogReaderTest extends TestCase
{
    public function testRedact(): void
    {
        $this->assertSame('/contao?do=article&table=tl_content&act=edit&id=5&rt=***', LogReader::redact('/contao?do=article&table=tl_content&act=edit&id=5&rt=a1B2-c3_d4'));
        $this->assertSame('https://x.test/_contao/preview/3?_hash=***&token=***#top', LogReader::redact('https://x.test/_contao/preview/3?_hash=abc%3D&token=xyz#top'));
        $this->assertSame('ftp://***@host/a', LogReader::redact('ftp://user:geheim@host/a'));
        $this->assertSame('Member [E-Mail] from [IP] and [IP] registered', LogReader::redact('Member a.b+c@example.org from 192.168.0.12 and 2001:db8::1 registered'));
        $this->assertSame('[IP] at 10:30:00 in Contao\DC_Table::create', LogReader::redact('fe80:0:0:0:200:f8ff:fe21:67cf at 10:30:00 in Contao\DC_Table::create'));
        $this->assertSame('operator "it-admin" updated tl_content.id=5 (headline)', LogReader::redact('operator "it-admin" updated tl_content.id=5 (headline)'));
    }

    /**
     * Wie log:list: erst HTML- und URL-dekodieren, dann schwärzen. Kodierte Namen und Weiterleitungsziele dürfen nichts
     * durchlassen.
     */
    public function testDecodeThenRedact(): void
    {
        $clean = static fn (string $raw): string => LogReader::redact(LogReader::decode($raw));

        $this->assertSame('/x?token=***&id=1', $clean('/x?%74oken=abc&id=1'));
        $this->assertSame('/login?redirect=/reset?token=***&x=1', $clean('/login?redirect=%252Freset%253Ftoken%253Dgeheim%2526x%253D1'));
        $this->assertSame('/a?api_key=***&client_secret=***&PHPSESSID=***&page=2', $clean('/a?api_key=k1&amp;client_secret=s2&amp;PHPSESSID=p3&amp;page=2'));
        $this->assertSame('https://***@host/x', $clean('https://user@host/x'));
        $this->assertSame('Login von [IP] und [[IP]]:8080', $clean('Login von ::1 und [::1]:8080'));
        $this->assertSame('{"token":"***","name":"Kurs"} und \'secret\' => \'***\'', $clean('{&quot;token&quot;:&quot;abc&quot;,&quot;name&quot;:&quot;Kurs&quot;} und \'secret\' => \'xyz\''));
        $this->assertSame('Mitglied [E-Mail] angelegt', $clean('Mitglied a.b%40example.org angelegt'));
        $this->assertSame('Datei "key.txt" hochgeladen, 100 % fertig', $clean('Datei &quot;key.txt&quot; hochgeladen, 100 % fertig'));
    }
}
