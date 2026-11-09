<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\CustomElementData;
use Mandrael\ContaoAgentBridgeBundle\Service\Describer;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use PHPUnit\Framework\TestCase;

/**
 * Geheime RSCE-Unterfelder auch ohne „token“ im Namen: inputType password, eval.hideInput, eval.doNotShow.
 */
class CustomElementDataSecretTest extends TestCase
{
    private const SUB = [
        'titel' => ['inputType' => 'text'],
        'pw' => ['inputType' => 'password'],
        'geheim' => ['inputType' => 'text', 'eval' => ['hideInput' => true]],
        'intern' => ['inputType' => 'text', 'eval' => ['doNotShow' => true]],
    ];

    private function fields(): array
    {
        return [
            'kopf' => ['inputType' => 'text'],
            'topPw' => ['inputType' => 'password'],
            'liste' => ['inputType' => 'list', 'fields' => self::SUB + ['innen' => ['inputType' => 'list', 'fields' => ['x' => ['inputType' => 'text'], 'pw2' => ['inputType' => 'password']]]]],
        ];
    }

    public function testReadingRedactsFlaggedSubfieldsInListsAndKeepsPlainText(): void
    {
        $data = ['kopf' => 'sichtbar', 'topPw' => 'T', 'liste' => [['titel' => 'a', 'pw' => 'P', 'geheim' => 'G', 'intern' => 'I', 'innen' => [['x' => 'plain', 'pw2' => 'Q']]], ['titel' => 'b', 'pw' => null, 'geheim' => '', 'intern' => null, 'innen' => []]]];
        $readable = new \ReflectionMethod(CustomElementData::class, 'readable');
        $out = json_decode((string) json_encode($readable->invoke(new CustomElementData($this->createStub(Connection::class)), $this->fields(), $data)), true);

        $this->assertSame('sichtbar', $out['kopf']);
        $this->assertSame('[redacted]', $out['topPw']);
        $this->assertSame(['titel' => 'a', 'pw' => '[redacted]', 'geheim' => '[redacted]', 'intern' => '[redacted]', 'innen' => [['x' => 'plain', 'pw2' => '[redacted]']]], $out['liste'][0]);
        // null bleibt null; leeres Hidden-Feld ist ein Wert und wird geschwärzt (wie bei Token-Namen).
        $this->assertSame(['titel' => 'b', 'pw' => null, 'geheim' => '[redacted]', 'intern' => null, 'innen' => []], $out['liste'][1]);
        $this->assertStringNotContainsString('"P"', (string) json_encode($out));
    }

    public function testSecretPathsFollowTheConfiguration(): void
    {
        $fields = $this->fields();

        $this->assertSame([], CustomElementData::secretPaths(['kopf' => 'a', 'liste' => [['titel' => 'b', 'innen' => [['x' => 'c']]]]], 'rsce_data', $fields));
        $this->assertSame(
            ['rsce_data.topPw', 'rsce_data.liste[0].pw', 'rsce_data.liste[1].geheim', 'rsce_data.liste[1].innen[0].pw2'],
            CustomElementData::secretPaths(['topPw' => 'x', 'liste' => [['titel' => 'b', 'pw' => '[redacted]'], ['geheim' => 'g', 'innen' => [['pw2' => 'x']]]]], 'rsce_data', $fields),
        );
        // Ohne Konfiguration nur die Namensregel (bisheriges Verhalten).
        $this->assertSame([], CustomElementData::secretPaths(['pw' => 'x']));
    }

    public function testListWithStoredFlaggedSubfieldIsLockedAndUnchangedKeepsStored(): void
    {
        $check = new \ReflectionMethod(CustomElementData::class, 'withSecretsChecked');
        $config = $this->fields()['liste'];
        $stored = [['titel' => 'a', 'pw' => 'HASH', 'geheim' => '', 'intern' => '', 'innen' => []]];

        // Ohne die Geheimfelder gleich: gespeicherter Stand bleibt.
        $this->assertSame($stored, $check->invoke(null, 'liste', $config, [['titel' => 'a', 'innen' => []]], $stored));

        // Geändert, gespeichertes Geheimnis vorhanden: gesperrt.
        try {
            $check->invoke(null, 'liste', $config, [['titel' => 'neu', 'innen' => []]], $stored);
            $this->fail('Expected denial');
        } catch (AgentException $e) {
            $this->assertSame(['denied', ['rsce_data.liste' => 'secret']], [$e->errorCode, $e->fields]);
        }

        // Nichts gespeichert: erlaubt, Geheimfelder leer (null), kein stiller Verlust der Einträge.
        $this->assertSame(
            [['titel' => 'neu', 'innen' => [], 'pw' => null, 'geheim' => null, 'intern' => null]],
            $check->invoke(null, 'liste', $config, [['titel' => 'neu', 'innen' => []]], [['titel' => 'a', 'pw' => '', 'geheim' => null, 'intern' => '', 'innen' => []]]),
        );

        // Gegenprobe: Liste ohne Geheimfelder bleibt frei änderbar.
        $plain = ['inputType' => 'list', 'fields' => ['titel' => ['inputType' => 'text']]];
        $this->assertSame([['titel' => 'z']], $check->invoke(null, 'liste', $plain, [['titel' => 'z']], [['titel' => 'a']]));
    }

    public function testRedactFormDataHidesPasswordHashesRecursively(): void
    {
        $reader = (new \ReflectionClass(RecordReader::class))->newInstanceWithoutConstructor();
        // Keine Formularfelder vom Typ password (sonst fragte redactFormData() tl_form_field ab).
        (new \ReflectionProperty(RecordReader::class, 'passwordFormFields'))->setValue($reader, []);
        $bcrypt = password_hash('geheim', PASSWORD_BCRYPT);
        $argon = password_hash('geheim', PASSWORD_ARGON2ID);
        $out = $reader->redactFormData((string) json_encode(['firstname' => 'Ada', 'pw' => $bcrypt, 'tief' => ['liste' => [['x' => $argon, 'y' => 'Text mit $2y$ drin']]], 'note' => 'normaler Text']));

        $this->assertSame('{"firstname":"Ada","pw":"[redacted]","tief":{"liste":[{"x":"[redacted]","y":"Text mit $2y$ drin"}]},"note":"normaler Text"}', $out);
    }

    public function testDescribeSchemaDropsDefaultsOfFlaggedFieldsAlsoInsideListDefaults(): void
    {
        $describer = (new \ReflectionClass(Describer::class))->newInstanceWithoutConstructor();
        $schema = new \ReflectionMethod(Describer::class, 'rsceSchema');
        $fields = [
            'pw' => ['inputType' => 'password', 'default' => 'P1'],
            'geheim' => ['inputType' => 'text', 'eval' => ['hideInput' => true], 'default' => 'G1'],
            'intern' => ['inputType' => 'text', 'eval' => ['doNotShow' => true], 'default' => 'I1'],
            'offen' => ['inputType' => 'text', 'default' => 'sichtbar'],
            'liste' => ['inputType' => 'list', 'fields' => self::SUB, 'default' => [['titel' => 'a', 'pw' => 'P2', 'geheim' => 'G2', 'intern' => 'I2']]],
        ];
        $out = json_decode((string) json_encode($schema->invoke($describer, $fields)), true);

        foreach (['pw', 'geheim', 'intern'] as $name) {
            $this->assertArrayNotHasKey('default', $out[$name], $name);
            $this->assertSame('secret', $out[$name]['reason']);
        }

        // Gegenprobe: offenes Feld und offene Teile der Listen-Vorgabe bleiben sichtbar.
        $this->assertSame('sichtbar', $out['offen']['default']);
        $this->assertSame([['titel' => 'a', 'pw' => '[redacted]', 'geheim' => '[redacted]', 'intern' => '[redacted]']], $out['liste']['default']);
        $this->assertStringNotContainsString('P1', (string) json_encode($out));
        $this->assertStringNotContainsString('P2', (string) json_encode($out));
        $this->assertStringNotContainsString('G2', (string) json_encode($out));
    }

    public function testDescribeSchemaHidesEverythingBelowASecretList(): void
    {
        $describer = (new \ReflectionClass(Describer::class))->newInstanceWithoutConstructor();
        $schema = new \ReflectionMethod(Describer::class, 'rsceSchema');
        $sub = ['wert' => ['inputType' => 'text', 'default' => 'KLARTEXT', 'options' => ['a' => 'OPTWERT']], 'innen' => ['inputType' => 'list', 'fields' => ['tief' => ['inputType' => 'text', 'default' => 'TIEFKLAR']]]];
        $fields = [
            'apiToken' => ['inputType' => 'list', 'fields' => $sub],
            'verborgen' => ['inputType' => 'list', 'eval' => ['hideInput' => true], 'fields' => $sub],
            'intern' => ['inputType' => 'list', 'eval' => ['doNotShow' => true], 'fields' => $sub],
            'offen' => ['inputType' => 'list', 'fields' => $sub],
        ];
        $out = json_decode((string) json_encode($schema->invoke($describer, $fields)), true);

        foreach (['apiToken', 'verborgen', 'intern'] as $name) {
            foreach ([$out[$name]['fields']['wert'], $out[$name]['fields']['innen'], $out[$name]['fields']['innen']['fields']['tief']] as $node) {
                $this->assertArrayNotHasKey('default', $node, $name);
                $this->assertArrayNotHasKey('options', $node, $name);
                $this->assertFalse($node['writable'], $name);
                $this->assertSame('secret', $node['reason'], $name);
            }
        }

        $json = (string) json_encode(array_intersect_key($out, array_flip(['apiToken', 'verborgen', 'intern'])));
        $this->assertStringNotContainsString('KLARTEXT', $json);
        $this->assertStringNotContainsString('TIEFKLAR', $json);
        $this->assertStringNotContainsString('OPTWERT', $json);

        // Gegenprobe: öffentliche Liste zeigt Standardwert und Optionen weiter.
        $this->assertSame('KLARTEXT', $out['offen']['fields']['wert']['default']);
        $this->assertSame('TIEFKLAR', $out['offen']['fields']['innen']['fields']['tief']['default']);
        $this->assertArrayHasKey('options', $out['offen']['fields']['wert']);
        $this->assertNotSame('secret', $out['offen']['fields']['wert']['reason'] ?? null);
    }
}
