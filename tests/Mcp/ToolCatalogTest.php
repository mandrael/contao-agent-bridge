<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ToolCatalogTest extends TestCase
{
    public function testThePositiveListHasNoRawStdinOrAdminTools(): void
    {
        $names = array_keys((new ToolCatalog())->tools());

        foreach (['mcp_token', 'file_upload', 'template_put', 'template_create', 'template_restore'] as $forbidden) {
            $this->assertNotContains($forbidden, $names);
        }

        foreach (['skill', 'describe', 'inventory', 'record_get', 'record_list', 'record_create', 'record_update', 'record_visibility', 'record_move', 'record_delete', 'undo', 'version_list', 'version_restore', 'file_list', 'file_get', 'file_meta', 'file_usages', 'file_mkdir', 'file_move', 'file_delete', 'event_search', 'page_anchors', 'log_list', 'template_list', 'template_get'] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    public function testEveryToolHasAClosedSchemaAndExistingCommand(): void
    {
        $catalog = new ToolCatalog();

        foreach (array_keys($catalog->tools()) as $name) {
            $schema = $catalog->schema($name, true, true);

            $this->assertSame('object', $schema['type'], $name);
            $this->assertFalse($schema['additionalProperties'], $name);
            $this->assertNotSame($name, $catalog->description($name), $name.' needs its AsCommand description');
            $this->assertArrayNotHasKey('operator', (array) $schema['properties'], $name);
            $this->assertArrayNotHasKey('env', (array) $schema['properties'], $name);

            foreach ($schema['required'] ?? [] as $required) {
                $this->assertArrayHasKey($required, (array) $schema['properties'], $name);
            }

            // Der Befehlsname entsteht aus dem Werkzeugnamen und muss zum Befehl der Klasse passen.
            $built = $catalog->build($name, $this->minimal($catalog, $name), true, true);
            $attribute = (new \ReflectionClass($catalog->tool($name)['class']))->getAttributes(\Symfony\Component\Console\Attribute\AsCommand::class)[0]->newInstance();
            $this->assertSame($attribute->name, $built['command'], $name);
        }
    }

    public function testFileListRequiresTheFolder(): void
    {
        $catalog = new ToolCatalog();

        $this->assertSame(['folder'], $catalog->schema('file_list', false, false)['required']);
        $this->assertSame(['files/images'], $catalog->build('file_list', ['folder' => 'files/images'], false, false)['positionals']);

        $this->expectException(\InvalidArgumentException::class);
        $catalog->build('file_list', [], false, false);
    }

    public function testForceAndPublishAreHiddenUnlessAllowed(): void
    {
        $catalog = new ToolCatalog();

        $this->assertArrayNotHasKey('force', (array) $catalog->schema('record_update', false, false)['properties']);
        $this->assertArrayNotHasKey('publish', (array) $catalog->schema('record_update', false, false)['properties']);
        $this->assertArrayHasKey('force', (array) $catalog->schema('record_update', true, false)['properties']);
        $this->assertArrayNotHasKey('publish', (array) $catalog->schema('record_update', true, false)['properties']);
        $this->assertArrayHasKey('publish', (array) $catalog->schema('record_update', false, true)['properties']);
    }

    public function testBuildsArgvPartsOnlyFromTheList(): void
    {
        $call = (new ToolCatalog())->build('record_update', ['table' => 'tl_content', 'id' => 5, 'values' => ['headline' => 'x'], 'dry_run' => true, 'if_match' => str_repeat('a', 40)], false, false);

        $this->assertSame('agent:record:update', $call['command']);
        $this->assertSame(['--dry-run', '--if-match='.str_repeat('a', 40)], $call['options']);
        $this->assertSame(['tl_content', '5'], $call['positionals']);
        $this->assertSame('{"headline":"x"}', $call['stdin']);
        $this->assertTrue($call['operator']);
    }

    public function testRepeatedOptionAndFixedOptions(): void
    {
        $catalog = new ToolCatalog();

        $this->assertSame(['--where=pid=3', '--where=type=text', '--limit=5'], $catalog->build('record_list', ['table' => 'tl_content', 'where' => ['pid=3', 'type=text'], 'limit' => 5], false, false)['options']);
        $this->assertSame(['--format=json', '--lang=en'], $catalog->build('skill', ['lang' => 'en'], false, false)['options']);
        $this->assertFalse($catalog->build('inventory', [], false, false)['operator']);
    }

    public function testEmptyObjectsInValuesStayObjects(): void
    {
        $raw = json_decode('{"table":"tl_content","values":{"og_properties":{},"list":[]}}');
        $call = (new ToolCatalog())->build('record_create', ['table' => 'tl_content', 'values' => ['og_properties' => [], 'list' => []]], false, false, $raw);

        $this->assertSame('{"og_properties":{},"list":[]}', $call['stdin']);
    }

    public function testTypeErrorsOnlyTheOriginalJsonCanShow(): void
    {
        $catalog = new ToolCatalog();

        foreach ([
            ['record_update', '{"table":"tl_content","id":1,"values":[]}'],
            ['record_update', '{"table":"tl_content","id":1,"values":{}}'],
            ['record_list', '{"table":"tl_content","where":{}}'],
        ] as [$tool, $json]) {
            $raw = json_decode($json);

            try {
                $catalog->build($tool, json_decode($json, true), false, false, $raw);
                $this->fail($json);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // {} als Liste von Filtern ist ein Typfehler, [] eine leere Liste
        $this->assertSame([], $catalog->build('record_list', ['table' => 'tl_content', 'where' => []], false, false, json_decode('{"table":"tl_content","where":[]}'))['options']);
    }

    public function testContaoColumnNamesMayHaveCapitals(): void
    {
        $call = (new ToolCatalog())->build('record_list', ['table' => 'tl_content', 'fields' => 'id,singleSRC,cssID', 'where' => ['singleSRC=123', 'customTpl=ce_x']], false, false);

        $this->assertSame(['--where=singleSRC=123', '--where=customTpl=ce_x', '--fields=id,singleSRC,cssID'], $call['options']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('rejected')]
    public function testRejectsEverythingOutsideTheList(string $tool, array $arguments, bool $allowForce = false): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolCatalog())->build($tool, $arguments, $allowForce, false);
    }

    public static function rejected(): iterable
    {
        $update = ['table' => 'tl_content', 'id' => 1, 'values' => []];

        yield 'table -edev' => ['record_get', ['table' => '-edev', 'id' => 1]];
        yield 'table with env option' => ['record_get', ['table' => 'tl_content --env=dev', 'id' => 1]];
        yield 'table uppercase' => ['record_get', ['table' => 'TL_CONTENT', 'id' => 1]];
        yield 'id as text' => ['record_get', ['table' => 'tl_content', 'id' => '1']];
        yield 'id zero' => ['record_get', ['table' => 'tl_content', 'id' => 0]];
        yield 'id negative' => ['record_get', ['table' => 'tl_content', 'id' => -1]];
        yield 'id float' => ['record_get', ['table' => 'tl_content', 'id' => 1.5]];
        yield 'operator from the client' => ['record_get', ['table' => 'tl_content', 'id' => 1, 'operator' => 'it-admin']];
        yield 'env from the client' => ['record_get', ['table' => 'tl_content', 'id' => 1, 'env' => 'dev']];
        yield 'unknown option' => ['record_get', ['table' => 'tl_content', 'id' => 1, 'no_debug' => true]];
        yield 'missing id' => ['record_get', ['table' => 'tl_content']];
        yield 'empty values' => ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => []]];
        yield 'missing values' => ['record_update', ['table' => 'tl_content', 'id' => 1]];
        yield 'values as list' => ['record_update', ['values' => ['a'], 'table' => 'tl_content', 'id' => 1]];
        yield 'boolean as text' => ['record_update', $update + ['dry_run' => 'true']];
        yield 'force not allowed' => ['record_update', $update + ['force' => true]];
        yield 'publish not allowed' => ['record_update', $update + ['publish' => true]];
        yield 'force not allowed even as false' => ['record_update', $update + ['force' => false]];
        yield 'fingerprint wrong' => ['record_update', $update + ['if_match' => '--env=dev']];
        yield 'path -e' => ['file_get', ['file' => '-edev']];
        yield 'path --env' => ['file_get', ['file' => '--env=dev']];
        yield 'path with leading blank' => ['file_get', ['file' => ' -edev']];
        yield 'path with newline at the end' => ['file_get', ['file' => "files/a\n"]];
        yield 'path with NUL' => ['file_get', ['file' => "files/a\0b"]];
        yield 'where with dash' => ['record_list', ['table' => 'tl_content', 'where' => ['-x=1']]];
        yield 'where column starting with a digit' => ['record_list', ['table' => 'tl_content', 'where' => ['1x=1']]];
        yield 'where as text' => ['record_list', ['table' => 'tl_content', 'where' => 'pid=1']];
        yield 'limit too large' => ['record_list', ['table' => 'tl_content', 'limit' => 1001]];
        yield 'enum' => ['skill', ['lang' => 'fr']];
        yield 'type with dash' => ['describe', ['type' => '-e']];
        yield 'unknown tool' => ['file_upload', ['file' => 'files/a']];
        yield 'token tool' => ['mcp_token', []];
        yield 'delete force without release' => ['file_delete', ['file' => 'files/a', 'force' => true]];
    }

    public function testForceIsPassedOnceReleased(): void
    {
        $call = (new ToolCatalog())->build('record_delete', ['table' => 'tl_content', 'id' => 3, 'force' => true], true, false);

        $this->assertSame(['--force'], $call['options']);
    }

    /**
     * @return array<string, mixed>
     */
    private function minimal(ToolCatalog $catalog, string $name): array
    {
        $arguments = [];

        foreach ($catalog->schema($name, true, true)['required'] ?? [] as $required) {
            $arguments[$required] = match ($required) {
                'table' => 'tl_content',
                'values' => ['a' => 'b'],
                'file', 'from', 'to', 'path', 'folder' => 'template_get' === $name ? 'templates/ce_text.html5' : 'files/a.txt',
                'page' => '1',
                'backup' => '20261004T120000-0123abcd',
                default => 1,
            };
        }

        return $arguments;
    }
}
