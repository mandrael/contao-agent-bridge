<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * R0: Schreibsperre für RockSolid Custom Elements. Braucht RSCE 2.5.1 und die im Backend gespeicherten Testelemente
 * (Snapshot acli-c5x-rsce, Vorlagen tests/live/rsce-templates/). rsce_data wird byte-genau per SQL verglichen.
 */
class RsceTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ('0' === $this->sqlValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tl_content' AND COLUMN_NAME = 'rsce_data'")) {
            $this->markTestSkipped('RockSolid Custom Elements is not installed (snapshot acli-c5x-rsce).');
        }
    }

    public function testOtherWritesKeepRsceDataByteIdentical(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_simple');
        $data = $this->data('tl_content', $id);
        $this->assertSame($this->reference('rsce_acli_simple'), $data, 'Snapshot must hold the backend reference');

        // Ausgangsversion merken (aktive Version, nicht „letzte − 1“: frühere Läufe hinterlassen Versionen).
        $initial = (int) $this->sqlValue("SELECT version FROM tl_version WHERE fromTable = 'tl_content' AND pid = $id AND active = 1");
        $this->assertGreaterThan(0, $initial);

        // Feld aus der Palette (standardFields: cssID).
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['cssID' => ['acli-simple', 'r0-test']]);
        $this->assertSame([0, ['cssID']], [$exit, $json['changed'] ?? null], json_encode($json));
        $this->assertSame($data, $this->data('tl_content', $id));
        $version = $json['version'];

        foreach ([['agent:record:update', ['invisible' => true]], ['agent:record:visibility', '--show']] as [$command, $arg]) {
            [$exit, $json] = \is_array($arg)
                ? $this->console([$command, 'tl_content', (string) $id, '--operator=it-admin'], $arg)
                : $this->console([$command, 'tl_content', (string) $id, $arg, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($data, $this->data('tl_content', $id), $command);
        }

        // Verschieben an das andere Ende des Artikels und zurück an die alte Stelle.
        $siblings = array_map('intval', array_column($this->sql("SELECT id FROM tl_content WHERE ptable = 'tl_article' AND pid = (SELECT pid FROM tl_content WHERE id = $id) ORDER BY sorting"), 0));
        $pos = array_search($id, $siblings, true);
        $away = $pos > 0 ? '--before='.$siblings[0] : '--after='.end($siblings);
        $back = $pos > 0 ? '--after='.$siblings[$pos - 1] : '--before='.$siblings[1];

        foreach ([$away, $back] as $position) {
            [$exit, $json] = $this->console(['agent:record:move', 'tl_content', (string) $id, $position, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
        }

        $this->assertSame($siblings, array_map('intval', array_column($this->sql("SELECT id FROM tl_content WHERE ptable = 'tl_article' AND pid = (SELECT pid FROM tl_content WHERE id = $id) ORDER BY sorting"), 0)));
        $this->assertSame($data, $this->data('tl_content', $id), 'move');

        // Rettungsweg: verlorenes rsce_data (wie früher nach update mit rsce_data) kommt über version:restore zurück.
        $this->sql("UPDATE tl_content SET rsce_data = '{}' WHERE id = $id");
        [$exit, $json] = $this->console(['agent:version:restore', 'tl_content', (string) $id, (string) $version, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($data, $this->data('tl_content', $id), 'version:restore');

        // Ausgangsstand (aktive Version vor dem cssID-Update) wiederherstellen.
        [$exit] = $this->console(['agent:version:restore', 'tl_content', (string) $id, (string) $initial, '--operator=it-admin']);
        $this->assertSame(0, $exit);
        $this->assertNotSame('r0-test', unserialize($this->sqlValue("SELECT cssID FROM tl_content WHERE id = $id"))[1] ?? null);
        $this->assertSame($data, $this->data('tl_content', $id));
    }

    public function testDeleteUndoAndModuleKeepRsceData(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_list');
        $data = $this->data('tl_content', $id);
        $this->assertSame($this->reference('rsce_acli_list'), $data);

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        [$exit, $json] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($data, $this->data('tl_content', $id), 'undo');

        $module = $this->element('tl_module', 'rsce_acli_modul');
        $data = $this->data('tl_module', $module);
        $this->assertSame($this->reference('rsce_acli_modul'), $data);
        $name = $this->sqlValue("SELECT name FROM tl_module WHERE id = $module");

        foreach (['ACLI R0 '.bin2hex(random_bytes(3)), $name] as $value) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_module', (string) $module, '--operator=it-admin'], ['name' => $value]);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($data, $this->data('tl_module', $module));
        }

        $this->assertSame($name, $this->sqlValue("SELECT name FROM tl_module WHERE id = $module"));
    }

    /**
     * Alle sechs Testtypen: Snapshot gleich der Backend-Referenz, Aus- und Einblenden lässt rsce_data byte-gleich.
     */
    public function testAllTypesMatchReferenceAndSurviveVisibility(): void
    {
        foreach (array_keys($this->references()) as $type) {
            $table = 'rsce_acli_modul' === $type ? 'tl_module' : 'tl_content';
            $id = $this->element($table, $type);
            $this->assertSame($this->reference($type), $this->data($table, $id), $type);

            if ('tl_content' !== $table) {
                continue; // tl_module hat kein Umschaltfeld; Modul-name prüft testDeleteUndoAndModuleKeepRsceData.
            }

            foreach (['--hide', '--show'] as $option) {
                [$exit, $json] = $this->console(['agent:record:visibility', $table, (string) $id, $option, '--operator=it-admin']);
                $this->assertSame([0, ['invisible']], [$exit, $json['changed'] ?? null], $type.' '.json_encode($json));
                $this->assertSame($this->reference($type), $this->data($table, $id), $type.' '.$option);
            }
        }
    }

    /**
     * rsce_data NULL (Element nie mit RSCE gespeichert): RSCEs onsubmit_callback schreibt bei jedem Speichern das leere
     * Gerüst, wie im Backend. Kein Verlust (es gab keine Daten); die Antwort nennt rsce_data unter changed.
     */
    public function testNullRsceDataGetsEmptySkeletonLikeTheBackend(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_list');
        $this->sql("UPDATE tl_content SET rsce_data = NULL WHERE id = $id");

        try {
            [$exit, $json] = $this->console(['agent:record:visibility', 'tl_content', (string) $id, '--hide', '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertContains('rsce_data', $json['changed']);
            $this->assertSame(strtoupper(bin2hex('{"eintraege":[]}')), $this->data('tl_content', $id));
        } finally {
            $this->sql("UPDATE tl_content SET rsce_data = UNHEX('".$this->reference('rsce_acli_list')."'), invisible = 0 WHERE id = $id");
        }
    }

    public function testRsceDataAndTypeChangesAreRefused(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_simple');
        $module = $this->element('tl_module', 'rsce_acli_modul');
        $text = (int) $this->sqlValue("SELECT id FROM tl_content WHERE type = 'text' AND ptable = 'tl_article' ORDER BY id LIMIT 1");
        $formField = (int) $this->sqlValue('SELECT id FROM tl_form_field ORDER BY id LIMIT 1');
        $article = (int) $this->sqlValue("SELECT pid FROM tl_content WHERE id = $id");
        $state = $this->state([$id, $text], $module, $formField);

        $cases = [
            [['agent:record:update', 'tl_content', (string) $id], ['rsce_data' => $this->data('tl_content', $id)]],
            [['agent:record:update', 'tl_content', (string) $id, '--dry-run'], ['rsce_data' => '{}']],
            [['agent:record:update', 'tl_content', (string) $id], ['rsce_field_titel' => 'x']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => 'rsce_acli_list']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => 'text', 'text' => '<p>x</p>']],
            [['agent:record:update', 'tl_content', (string) $text], ['type' => 'rsce_acli_simple']],
            [['agent:record:create', 'tl_content', '--into='.$article], ['type' => 'rsce_acli_simple']],
            [['agent:record:create', 'tl_content', '--into='.$article, '--dry-run'], ['type' => 'rsce_acli_simple']],
            [['agent:record:update', 'tl_module', (string) $module], ['rsce_data' => '{}']],
            [['agent:record:update', 'tl_module', (string) $module], ['type' => 'html']],
            [['agent:record:update', 'tl_form_field', (string) $formField], ['rsce_data' => '{}']],
            // Typ so, wie Contao ihn speichern würde: getrimmt, null als ''; nicht skalare Werte gar nicht.
            [['agent:record:update', 'tl_content', (string) $text], ['type' => ' rsce_acli_list']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => null]],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => '']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => ['rsce_acli_list']], 'single value'],
            [['agent:record:create', 'tl_content', '--into='.$article], ['type' => ' rsce_acli_simple ']],
            [['agent:record:create', 'tl_content', '--into='.$article, '--dry-run'], ['type' => "\trsce_acli_simple"]],
        ];

        foreach ($cases as $case) {
            [$args, $values, $message] = $case + [2 => null];
            [$exit, $json] = $this->console([...$args, '--operator=it-admin'], $values);
            $label = implode(' ', $args).' '.json_encode($values);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], $label.': '.json_encode($json));
            $this->assertStringContainsString($message ?? 'RockSolid Custom Elements', $json['error'] ?? '', $label);
        }

        $this->assertSame($state, $this->state([$id, $text], $module, $formField), 'Database must be unchanged');
    }

    private function element(string $table, string $type): int
    {
        $id = (int) $this->sqlValue("SELECT id FROM $table WHERE type = '$type' ORDER BY id LIMIT 1");
        $this->assertGreaterThan(0, $id, "$type not found (snapshot acli-c5x-rsce)");

        return $id;
    }

    /**
     * Backend-Referenz (tests/live/rsce-templates/referenz-rsce_data.json) als HEX wie data().
     */
    private function reference(string $type): string
    {
        $this->assertArrayHasKey($type, $this->references());

        return strtoupper(bin2hex($this->references()[$type]));
    }

    /**
     * @return array<string, string>
     */
    private function references(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../live/rsce-templates/referenz-rsce_data.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function data(string $table, int $id): string
    {
        return (string) $this->sqlValue("SELECT HEX(rsce_data) FROM $table WHERE id = $id");
    }

    /**
     * @param list<int> $content
     *
     * @return list<list<list<string>>>
     */
    private function state(array $content, int $module, int $formField): array
    {
        return [
            $this->sql('SELECT id, HEX(rsce_data), type, tstamp, cssID FROM tl_content WHERE id IN ('.implode(',', $content).') ORDER BY id'),
            $this->sql("SELECT HEX(rsce_data), type, tstamp, name FROM tl_module WHERE id = $module"),
            $this->sql("SELECT HEX(rsce_data), type, tstamp FROM tl_form_field WHERE id = $formField"),
            // AUTO_INCREMENT: abgelehntes create darf keine ID verbrauchen (Prüfung vor dem INSERT, auch im Probelauf).
            $this->sql("SELECT (SELECT MAX(id) FROM tl_content), (SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tl_content'), (SELECT COUNT(*) FROM tl_version), (SELECT COUNT(*) FROM tl_log)"),
        ];
    }
}
