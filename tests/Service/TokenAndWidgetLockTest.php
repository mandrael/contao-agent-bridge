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
        (new \ReflectionProperty(RecordReader::class, 'passwordFormFields'))->setValue($reader, []);

        // Ohne UUID im Text fragt redactFormData() die Datenbank nicht.
        $this->assertSame('{"firstname":"Ada","bookingToken":"[redacted]","extra":{"cancelToken":"[redacted]"}}', $reader->redactFormData('{"firstname":"Ada","bookingToken":"geheim-1","extra":{"cancelToken":"geheim-2"}}'));
    }

    public function testFormDataRedactsPasswordFieldsAndSecretNames(): void
    {
        $reader = (new \ReflectionClass(RecordReader::class))->newInstanceWithoutConstructor();
        // Namen der Formularfelder vom Typ password, wie redactFormSecrets() sie aus tl_form_field liest.
        (new \ReflectionProperty(RecordReader::class, 'passwordFormFields'))->setValue($reader, ['kennung']);

        $this->assertSame(
            '{"firstname":"Ada","Kennung":"[redacted]","apiKey":"[redacted]","user_pin":"[redacted]","pin":"[redacted]","clientSecret":"[redacted]","Passwort":"[redacted]","spin":"x","pinboard":"y","empty":null}',
            $reader->redactFormData('{"firstname":"Ada","Kennung":"k-1","apiKey":"a-1","user_pin":"1234","pin":"5678","clientSecret":"s-1","Passwort":"p-1","spin":"x","pinboard":"y","empty":null}'),
        );
        // Auch verschachtelt (z. B. Gruppen oder Listen im Formular).
        $this->assertSame('{"nested":{"apiKey":"[redacted]","kennung":"[redacted]","ort":"Wien"},"liste":[{"pin":"[redacted]"}]}', $reader->redactFormData('{"nested":{"apiKey":"g","kennung":"p","ort":"Wien"},"liste":[{"pin":"1"}]}'));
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

        $contains = new \ReflectionMethod(CustomElementData::class, 'containsUnsupported');
        // list und url baut RSCE selbst um, group ist kein Wertfeld.
        $this->assertFalse($contains->invoke(null, ['titel' => ['inputType' => 'text'], 'link' => ['inputType' => 'url'], 'g' => ['inputType' => 'group'], 'liste' => ['inputType' => 'list', 'fields' => ['text' => ['inputType' => 'text']]]]));
        // Verschachtelt in einer Liste in einer Liste.
        $this->assertTrue($contains->invoke(null, ['liste' => ['inputType' => 'list', 'fields' => ['innen' => ['inputType' => 'list', 'fields' => ['termine' => ['inputType' => 'multiColumnWizard']]]]]]));
        // MCW-Erkennung allein (registrierte Klasse) und Widget ohne Klasse allein.
        $this->assertTrue($contains->invoke(null, ['termine' => ['inputType' => 'text', 'eval' => ['columnFields' => ['a' => []]]]]));
        $this->assertTrue($contains->invoke(null, ['upload' => ['inputType' => 'fineUploader']]));
    }

    public function testRsceListsWithStoredTokensOnlyUnchanged(): void
    {
        $check = new \ReflectionMethod(CustomElementData::class, 'withSecretsChecked');
        $config = ['inputType' => 'list', 'fields' => ['titel' => ['inputType' => 'text'], 'apiToken' => ['inputType' => 'text'], 'innen' => ['inputType' => 'list', 'fields' => ['text' => ['inputType' => 'text'], 'subToken' => ['inputType' => 'text']]]]];
        $stored = [['titel' => 'a', 'apiToken' => 's0', 'innen' => [['text' => 'x', 'subToken' => '']]], ['titel' => 'b', 'apiToken' => 's1', 'innen' => []]];

        // Ohne Token-Unterfelder gleich: unverändert, der gespeicherte Stand (mit Tokens) bleibt.
        $this->assertSame($stored, $check->invoke(null, 'liste', $config, [['titel' => 'a', 'innen' => [['text' => 'x']]], ['titel' => 'b', 'innen' => []]], $stored));

        // Ändern, vorne einfügen, tauschen: gesperrt, sobald ein gespeicherter Token nicht leer ist.
        foreach ([
            [['titel' => 'A', 'innen' => [['text' => 'x']]], ['titel' => 'b', 'innen' => []]],
            [['titel' => 'neu', 'innen' => []], ['titel' => 'a', 'innen' => [['text' => 'x']]], ['titel' => 'b', 'innen' => []]],
            [['titel' => 'b', 'innen' => []], ['titel' => 'a', 'innen' => [['text' => 'x']]]],
        ] as $value) {
            try {
                $check->invoke(null, 'liste', $config, $value, $stored);
                $this->fail('Expected denial');
            } catch (AgentException $e) {
                $this->assertSame(['denied', ['rsce_data.liste' => 'secret']], [$e->errorCode, $e->fields]);
            }
        }

        // Auch ein verschachtelter gespeicherter Token sperrt.
        $nested = [['titel' => 'a', 'apiToken' => '', 'innen' => [['text' => 'x', 'subToken' => 'i0']]]];

        try {
            $check->invoke(null, 'liste', $config, [['titel' => 'A', 'innen' => [['text' => 'x']]]], $nested);
            $this->fail('Expected denial (nested)');
        } catch (AgentException $e) {
            $this->assertSame(['rsce_data.liste' => 'secret'], $e->fields);
        }

        // Alle gespeicherten Tokens leer: erlaubt, Token-Unterfelder leer (null wird '' gepostet).
        $empty = [['titel' => 'a', 'apiToken' => '', 'innen' => [['text' => 'x', 'subToken' => null]]]];
        $this->assertSame(
            [['titel' => 'neu', 'innen' => [['text' => 'y', 'subToken' => null]], 'apiToken' => null], ['titel' => 'a', 'innen' => [], 'apiToken' => null]],
            $check->invoke(null, 'liste', $config, [['titel' => 'neu', 'innen' => [['text' => 'y']]], ['titel' => 'a', 'innen' => []]], $empty),
        );

        // Liste ohne Token-Unterfeld und Nicht-Liste: unverändert durchgereicht.
        $this->assertSame([['t' => 'z']], $check->invoke(null, 'l', ['inputType' => 'list', 'fields' => ['t' => ['inputType' => 'text']]], [['t' => 'z']], [['t' => 'a']]));
        $this->assertSame('x', $check->invoke(null, 'f', ['inputType' => 'text'], 'x', 'y'));
    }

    public function testRedactSecretJsonWithoutConfiguration(): void
    {
        $this->assertSame('{"titel":"t","apiToken":"[redacted]","liste":[{"rowTOKEN":"[redacted]"}]}', RecordReader::redactSecretJson('{"titel":"t","apiToken":"SECRET","liste":[{"rowTOKEN":"SECRET"}]}'));
        // Ohne Treffer byte-gleich (auch Formatierung und leere Objekte).
        $this->assertSame('{ "titel": {} }', RecordReader::redactSecretJson('{ "titel": {} }'));
        // Nicht dekodierbar: mit „token“ ganz geschwärzt, sonst roh.
        $this->assertSame('[redacted]', RecordReader::redactSecretJson('{"apiToken":"SECRET"'));
        $this->assertSame('kein json', RecordReader::redactSecretJson('kein json'));
        $this->assertNull(RecordReader::redactSecretJson(null));
    }

    public function testInventoryKeepsOnlyTheColumnTypeOfHiddenFields(): void
    {
        $type = new \ReflectionMethod(\Mandrael\ContaoAgentBridgeBundle\Command\InventoryCommand::class, 'sqlType');

        $this->assertSame('varchar(64)', $type->invoke(null, "varchar(64) NOT NULL default 'SECRET'"));
        $this->assertSame('int(10) unsigned', $type->invoke(null, 'int(10) unsigned NOT NULL default 4'));
        $this->assertSame(['type' => 'string', 'length' => 64, 'notnull' => true], $type->invoke(null, ['type' => 'string', 'length' => 64, 'default' => 'SECRET', 'notnull' => true, 'columnDefinition' => "varchar(64) default 'SECRET'"]));
        $this->assertNull($type->invoke(null, "'SECRET'"));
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
