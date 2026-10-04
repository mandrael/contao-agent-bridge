<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\CustomElementData;
use Mandrael\ContaoAgentBridgeBundle\Service\LogReader;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordWriter;
use PHPUnit\Framework\TestCase;

/**
 * Phase 5 (Token-Felder) und 6a (MultiColumnWizard-Sperre) ohne Instanz: Namensregel, Schwärzung, Widget-Erkennung,
 * Eingangsprüfung des Schreibwegs. Nachweise mit Contao: tests/Integration/TokenAndWidgetLockTest.php.
 */
class TokenAndWidgetLockTest extends TestCase
{
    private mixed $dca;

    private mixed $ffl;

    protected function setUp(): void
    {
        $this->dca = $GLOBALS['TL_DCA'] ?? null;
        $this->ffl = $GLOBALS['BE_FFL'] ?? null;
        $GLOBALS['BE_FFL'] = ['text' => \ArrayObject::class, 'checkbox' => \ArrayObject::class, 'locked' => '', 'gone' => 'Acli\\Missing\\Widget'];
        $GLOBALS['TL_DCA']['tl_acli'] = ['fields' => [
            'headline' => ['inputType' => 'text'],
            'acliSecretTOKEN' => ['inputType' => 'text', 'default' => 'marker'],
            'jsonData' => ['virtualTarget' => true],
            'virtToken' => ['inputType' => 'text', 'targetColumn' => 'jsonData'],
            'virtPlain' => ['inputType' => 'text', 'targetColumn' => 'jsonData'],
            'dates' => ['inputType' => 'multiColumnWizard', 'eval' => ['columnFields' => ['a' => ['inputType' => 'text']]]],
            'editor' => ['inputType' => 'multiColumnEditor'],
            'columns' => ['inputType' => 'text', 'eval' => ['columnFields' => []]],
            'username' => ['inputType' => 'locked'],
            'other' => ['inputType' => 'gone'],
            'noWidget' => ['inputType' => 'unknownWidget'],
            'tokenRemove' => ['sql' => 'varchar(32)'],
        ]];
    }

    protected function tearDown(): void
    {
        $GLOBALS['TL_DCA'] = $this->dca;
        $GLOBALS['BE_FFL'] = $this->ffl;
    }

    public function testSecretNameEndsInTokenIgnoringCase(): void
    {
        foreach (['token', 'bookingToken', 'acliSecretTOKEN', 'api_token', 'rsce_field_apiToken'] as $name) {
            $this->assertTrue(RecordReader::isSecretName($name), $name);
        }

        foreach (['tokenRemove', 'trustedTokenVersion', 'tokens', 'headline'] as $name) {
            $this->assertFalse(RecordReader::isSecretName($name), $name);
        }
    }

    public function testIsHiddenAppliesTheRuleBeforeVirtualFields(): void
    {
        $reader = (new \ReflectionClass(RecordReader::class))->newInstanceWithoutConstructor();

        $this->assertTrue($reader->isHidden('tl_acli', 'acliSecretTOKEN'));
        // Virtuelles Feld (5.7): die Regel greift vor dem Ausstieg über targetColumn.
        $this->assertTrue($reader->isHidden('tl_acli', 'virtToken'));
        $this->assertFalse($reader->isHidden('tl_acli', 'virtPlain'));
        $this->assertFalse($reader->isHidden('tl_acli', 'headline'));
        // Auch ohne DCA-Eintrag.
        $this->assertTrue($reader->isHidden('tl_unknown', 'someToken'));
    }

    public function testRedactSecretKeysAtAnyDepth(): void
    {
        $this->assertSame(
            ['name' => 'Kurs', 'bookingToken' => '[redacted]', 'nested' => ['apiTOKEN' => '[redacted]', 'x' => 1], 'list' => [['token' => '[redacted]']], 'emptyToken' => null],
            RecordReader::redactSecretKeys(['name' => 'Kurs', 'bookingToken' => 'abc', 'nested' => ['apiTOKEN' => ['a' => 'b'], 'x' => 1], 'list' => [['token' => 'c']], 'emptyToken' => null]),
        );
    }

    public function testFormDataRedactsTokenKeys(): void
    {
        $reader = (new \ReflectionClass(RecordReader::class))->newInstanceWithoutConstructor();

        // Ohne UUID im Text fragt redactFormData() die Datenbank nicht.
        $this->assertSame('{"firstname":"Ada","bookingToken":"[redacted]","extra":{"cancelToken":"[redacted]"}}', $reader->redactFormData('{"firstname":"Ada","bookingToken":"geheim-1","extra":{"cancelToken":"geheim-2"}}'));
    }

    public function testWidgetDetection(): void
    {
        $fields = $GLOBALS['TL_DCA']['tl_acli']['fields'];

        foreach (['dates', 'editor', 'columns'] as $field) {
            $this->assertTrue(RecordReader::isMultiColumn($fields[$field]), $field);
            $this->assertTrue(RecordReader::unsupportedWidget($fields[$field]), $field);
        }

        // Fail-closed: kein Widget, leere Klasse (UsernameFieldLockListener), fehlende Klasse.
        foreach (['username', 'other', 'noWidget'] as $field) {
            $this->assertFalse(RecordReader::isMultiColumn($fields[$field]), $field);
            $this->assertTrue(RecordReader::unsupportedWidget($fields[$field]), $field);
        }

        $this->assertFalse(RecordReader::unsupportedWidget($fields['headline']));
        // Ohne inputType: andere Regeln (verborgen), keine Widget-Sperre.
        $this->assertFalse(RecordReader::unsupportedWidget($fields['tokenRemove']));
    }

    public function testWriteGuardRefusesTokenAndUnsupportedFields(): void
    {
        $writer = (new \ReflectionClass(RecordWriter::class))->newInstanceWithoutConstructor();
        $guard = new \ReflectionMethod(RecordWriter::class, 'assertWritableFields');

        $guard->invoke($writer, 'tl_acli', ['headline' => 'x', 'virtPlain' => 'y']);

        try {
            $guard->invoke($writer, 'tl_acli', ['headline' => 'x', 'acliSecretTOKEN' => 'y', 'virtToken' => 'z', 'dates' => [], 'username' => 'u', 'unknownToken' => 1]);
            $this->fail('Expected denial');
        } catch (AgentException $e) {
            $this->assertSame([3, 'denied'], [$e->exitCode(), $e->errorCode]);
            $this->assertSame(['acliSecretTOKEN' => 'secret', 'virtToken' => 'secret', 'dates' => 'unsupported_widget', 'username' => 'unsupported_widget', 'unknownToken' => 'secret'], $e->fields);
            $this->assertStringNotContainsString('marker', $e->getMessage());
        }
    }

    public function testRsceSecretPathsAndMultiColumnConfig(): void
    {
        $this->assertSame([], CustomElementData::secretPaths(['titel' => 'a', 'liste' => [['text' => 'b']]]));
        $this->assertSame(['rsce_data.apiToken', 'rsce_data.liste[1].rowTOKEN'], CustomElementData::secretPaths(['apiToken' => 'x', 'liste' => [['text' => 'b'], ['rowTOKEN' => null]]]));

        $contains = new \ReflectionMethod(CustomElementData::class, 'containsMultiColumn');
        $this->assertFalse($contains->invoke(null, ['titel' => ['inputType' => 'text'], 'liste' => ['inputType' => 'list', 'fields' => ['text' => ['inputType' => 'text']]]]));
        // Verschachtelt in einer Liste in einer Liste.
        $this->assertTrue($contains->invoke(null, ['liste' => ['inputType' => 'list', 'fields' => ['innen' => ['inputType' => 'list', 'fields' => ['termine' => ['inputType' => 'multiColumnWizard']]]]]]));
        $this->assertTrue($contains->invoke(null, ['termine' => ['inputType' => 'text', 'eval' => ['columnFields' => ['a' => []]]]]));
    }

    public function testDuplicateEntryValueIsAlwaysRedacted(): void
    {
        $this->assertSame("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '[redacted]' for key 'tl_acli.acliSecretTOKEN'", LogReader::withoutDuplicateValue("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'geheim-wert' for key 'tl_acli.acliSecretTOKEN'"));
        // Wert mit Anführungszeichen und Zeilenumbruch, abgeschnittene Meldung ohne „for key“.
        $this->assertSame("Duplicate entry '[redacted]' for key 'idx'", LogReader::withoutDuplicateValue("Duplicate entry 'a'b\nc' for key 'idx'"));
        $this->assertSame("1062 Duplicate entry '[redacted]", LogReader::withoutDuplicateValue("1062 Duplicate entry 'geheim-wert-abgeschn"));
        $this->assertSame('Nothing to see', LogReader::withoutDuplicateValue('Nothing to see'));
        // log:list schwärzt es immer, auch HTML-kodiert.
        $this->assertSame("Duplicate entry '[redacted]' for key 'alias'", LogReader::clean('Duplicate entry &#39;geheim-wert&#39; for key &#39;alias&#39;'));
    }
}
