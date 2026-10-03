<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\CustomElementData;
use PHPUnit\Framework\TestCase;

/**
 * dependsOn-Nachbau (RSCE 2.5.1): je Bedingungsart und Pfadform.
 */
class CustomElementDataTest extends TestCase
{
    public function testDependingFieldName(): void
    {
        $this->assertSame('rsce_field_link', CustomElementData::dependingFieldName(['field' => 'link'], 'rsce_field_'));
        $this->assertSame('rsce_field_zeilen__0__text', CustomElementData::dependingFieldName(['field' => 'text'], 'rsce_field_zeilen__0__'));
        $this->assertSame('rsce_field_modus', CustomElementData::dependingFieldName(['field' => '../modus'], 'rsce_field_zeilen__0__'));
        $this->assertSame('rsce_field_a__1__x', CustomElementData::dependingFieldName(['field' => '../x'], 'rsce_field_a__1__b__2__'));
        $this->assertSame('type', CustomElementData::dependingFieldName(['field' => '/type'], 'rsce_field_a__1__'));
        $this->assertSame('', CustomElementData::dependingFieldName([], 'rsce_field_'));
    }

    public function testMultipleSelectUsesOptionOrderLikeTheBrowser(): void
    {
        $last = new \ReflectionMethod(CustomElementData::class, 'lastInOptionOrder');

        // Auswahl in Datenreihenfolge b, a; der Browser postet a, b – zuletzt b (Delta-Review R1, Codex).
        $this->assertSame('b', $last->invoke(null, ['b', 'a'], ['a' => 'A', 'b' => 'B'], 'rsce_field_modus'));
        $this->assertSame('b', $last->invoke(null, ['b', 'a'], ['a', 'b'], 'rsce_field_modus'));
        $this->assertSame('a', $last->invoke(null, ['a'], ['Gruppe' => ['a' => 'A'], 'c' => 'C'], 'rsce_field_modus'));

        $this->expectException(\Mandrael\ContaoAgentBridgeBundle\AgentException::class);
        $last->invoke(null, ['a'], null, 'rsce_field_modus');
    }

    public function testDependingValueMatches(): void
    {
        // true: gesetzt (auch '0'), false: leer, Wert: gleich, Liste: einer davon, Mehrfachwert: einer trifft.
        $this->assertTrue(CustomElementData::dependingValueMatches(true, '1'));
        $this->assertTrue(CustomElementData::dependingValueMatches(true, '0'));
        $this->assertFalse(CustomElementData::dependingValueMatches(true, ''));
        $this->assertTrue(CustomElementData::dependingValueMatches(false, ''));
        $this->assertFalse(CustomElementData::dependingValueMatches(false, '0'));
        $this->assertTrue(CustomElementData::dependingValueMatches('b', 'b'));
        $this->assertFalse(CustomElementData::dependingValueMatches('b', 'a'));
        $this->assertTrue(CustomElementData::dependingValueMatches(['a', 'b'], 'b'));
        $this->assertTrue(CustomElementData::dependingValueMatches('b', ['a', 'b']));
        $this->assertFalse(CustomElementData::dependingValueMatches('c', ['a', 'b']));
        // Leere Mehrfach-Checkbox: be_main.js prüft Arrays vor true (valueMatches), also verborgen wie hier.
        $this->assertFalse(CustomElementData::dependingValueMatches(true, []));
    }
}
