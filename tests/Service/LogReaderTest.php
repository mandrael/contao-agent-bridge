<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\LogReader;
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
        $clean = LogReader::clean(...);

        $this->assertSame('/x?token=***&id=1', $clean('/x?%74oken=abc&id=1'));
        $this->assertSame('/login?redirect=/reset?token=***&x=1', $clean('/login?redirect=%252Freset%253Ftoken%253Dgeheim%2526x%253D1'));
        $this->assertSame('/a?api_key=***&client_secret=***&PHPSESSID=***&page=2', $clean('/a?api_key=k1&amp;client_secret=s2&amp;PHPSESSID=p3&amp;page=2'));
        $this->assertSame('https://***@host/x', $clean('https://user@host/x'));
        $this->assertSame('Login von [IP] und [[IP]]:8080', $clean('Login von ::1 und [::1]:8080'));
        $this->assertSame('{"token":"***","name":"Kurs"} und \'secret\' => \'***\'', $clean('{&quot;token&quot;:&quot;abc&quot;,&quot;name&quot;:&quot;Kurs&quot;} und \'secret\' => \'xyz\''));
        $this->assertSame('Mitglied [E-Mail] angelegt', $clean('Mitglied a.b%40example.org angelegt'));
        $this->assertSame('Datei "key.txt" hochgeladen, 100 % fertig', $clean('Datei &quot;key.txt&quot; hochgeladen, 100 % fertig'));

        // Kodierte Sonderzeichen in URL-Zugangsdaten verschieben nach dem Dekodieren die Grenzen (/ und @).
        $this->assertSame('https://***@host/x', $clean('https://user:p%2Fss@host/x'));
        $this->assertSame('https://***@host/x', $clean('https://user%40corp:pw@host/x'));
        $this->assertSame('ftp://***@ftp.example.com/pub', $clean('ftp://admin:s3cr3t%2Fx@ftp.example.com/pub'));

        // Sitzungs- und CSRF-Parameter, auch ohne ?/& davor.
        $this->assertSame('?sid=***&SID=***&connect.sid=***&xsrf=***', $clean('?sid=A1&SID=B2&connect.sid=C3&xsrf=D4'));
        $this->assertSame('token=***&user=x, start=5', $clean('token=abc123&user=x, start=5'));

        // Kopfzeilen und Bearer-Tokens.
        $this->assertSame('Cookie: ***', $clean('Cookie: PHPSESSID=abc123; path=/'));
        $this->assertSame("Authorization: ***\nnächste Zeile", $clean("Authorization: Bearer abc.def\nnächste Zeile"));
        $this->assertSame('mit Bearer *** gesendet', $clean('mit Bearer abc.def-ghi gesendet'));

        // Kodierte Trennzeichen im Wert, Werte ohne Anführungszeichen, maskierte Anführungszeichen, PHP-Arrays.
        $this->assertSame('/x?password=***', $clean('/x?password=%22synthetic-secret%22'));
        $this->assertSame('/x?token=***', $clean('/x?token=first%26second%23third'));
        $this->assertSame('password=*** und mehr', $clean('password=synthetic-secret und mehr'));
        $this->assertSame('{"token":***,"name":"Kurs"}', $clean('{"token":123456,"name":"Kurs"}'));
        $this->assertSame('{"password":"***"}', $clean('{"password":"first\\"second"}'));
        $this->assertSame("array('key' => '***', token => '***')", $clean("array('key' => 'k1', token => 't2')"));

        // Listen und Objekte als Wert, „name: wert“ ohne Anführungszeichen, Token in Meldungstext, Adressen ohne TLD.
        $this->assertSame('{"passwords":[***],"token":{***}}', $clean('{"passwords":["abc"],"token":{"a":"b"}}'));
        $this->assertSame('token: *** und Session: abgelaufen', $clean('token: abc und Session: abgelaufen'));
        $this->assertSame('Token "***" already used', $clean('Token "abcd1234" already used'));
        $this->assertSame('Login [E-Mail] fehlgeschlagen', $clean('Login admin@localhost fehlgeschlagen'));
        $this->assertSame('User account ID 5 ([E-Mail]) has been activated', $clean('User account ID 5 (info@münchen.de) has been activated'));
        $this->assertSame('A new password has been requested for user ID 7 ([E-Mail])', $clean('A new password has been requested for user ID 7 (müller@example.org)'));
        $this->assertSame('User "editor" has logged in', $clean('User &quot;editor&quot; has logged in'));
    }

    /**
     * Die Suche entscheidet auf dem geschwärzten Text: ein geschwärzter Wert lässt sich nicht über Treffer erraten.
     */
    public function testSearchMatchesTheRedactedText(): void
    {
        $raw = 'Reset for &quot;Anna&quot; failed: /x?token=Geheim123&amp;id=5';

        $this->assertTrue(LogReader::matchesSearch($raw, 'RESET for'));
        $this->assertTrue(LogReader::matchesSearch($raw, 'token=***'));
        $this->assertTrue(LogReader::matchesSearch($raw, '"Anna"'));
        $this->assertFalse(LogReader::matchesSearch($raw, 'Geheim123'));
        $this->assertFalse(LogReader::matchesSearch($raw, 'Geheim'));
        $this->assertFalse(LogReader::matchesSearch('Mail an a.b@example.org', 'example.org'));
    }
}
