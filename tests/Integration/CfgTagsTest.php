<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * cfgTags (codefog/tags-bundle) an tl_node.tags (terminal42/contao-node): das Widget erwartet einen Komma-String,
 * die Zuordnung liegt in einer Relationstabelle (haste-ManyToMany), nicht in einer Spalte. Ein Array muss wie vom
 * Browser als "1,2,3" gepostet werden (vorher TypeError, Exit 1 internal). Nachweis per SQL. Braucht die Booking-Testdaten
 * (terminal42/contao-node).
 */
class CfgTagsTest extends IntegrationTestCase
{
    private int $node = 0;

    private string $marker = '';

    private string $relation = '';

    protected function setUp(): void
    {
        parent::setUp();

        if ('tl_node' !== $this->sqlValue("SHOW TABLES LIKE 'tl_node'")) {
            $this->markTestSkipped('terminal42/contao-node is not installed.');
        }

        $this->marker = 'acli-tag-'.bin2hex(random_bytes(4));
        $tables = array_column($this->sql("SHOW TABLES LIKE '%cfg_tag%'"), 0);
        $relations = array_values(array_diff($tables, ['tl_cfg_tag']));
        $this->assertCount(1, $relations, 'Relation table of tl_node.tags: '.implode(', ', $tables));
        $this->relation = $relations[0];

        [$exit, $json] = $this->console(['agent:record:create', 'tl_node', '--operator=it-admin'], ['name' => $this->marker, 'type' => 'content']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->node = (int) $json['id'];
    }

    protected function tearDown(): void
    {
        if ($this->node > 0) {
            [$exit, $json] = $this->console(['agent:record:delete', 'tl_node', (string) $this->node, '--operator=it-admin']);
            $this->sql("DELETE FROM `$this->relation` WHERE node_id = $this->node");
            $this->sql("DELETE FROM tl_undo WHERE fromTable = 'tl_node' AND data LIKE '%$this->marker%'");
            $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_node' AND pid = $this->node");
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame('0', (string) $this->sqlValue("SELECT COUNT(*) FROM tl_node WHERE id = $this->node"));
        }

        if ('' !== $this->marker) {
            $this->sql("DELETE FROM tl_cfg_tag WHERE name LIKE '$this->marker%'");
        }

        parent::tearDown();
    }

    /**
     * @return list<string> Namen der zugeordneten Tags, sortiert
     */
    private function assigned(): array
    {
        $names = array_column($this->sql("SELECT t.name FROM `$this->relation` r JOIN tl_cfg_tag t ON t.id = r.cfg_tag_id WHERE r.node_id = $this->node ORDER BY t.name"), 0);
        sort($names);

        return $names;
    }

    public function testTagsArrayStringAndEmptyList(): void
    {
        $this->assertSame([], $this->assigned());

        // Array mit neuem Tag-Namen: Contao legt den Tag an und ordnet ihn zu.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_node', (string) $this->node, '--operator=it-admin'], ['tags' => [$this->marker.'-a']]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$this->marker.'-a'], $this->assigned());
        $this->assertSame(['terminal42_node'], array_column($this->sql("SELECT source FROM tl_cfg_tag WHERE name = '{$this->marker}-a'"), 0));
        $first = (int) $this->sqlValue("SELECT id FROM tl_cfg_tag WHERE name = '{$this->marker}-a'");

        // Ohne tags im Payload bleibt die Zuordnung unverändert.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_node', (string) $this->node, '--operator=it-admin'], ['name' => $this->marker.'-b']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$this->marker.'-a'], $this->assigned(), 'An update without tags must not touch the relation');

        // Komma-String: vorhandene Tag-ID und neuer Name.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_node', (string) $this->node, '--operator=it-admin'], ['tags' => $first.','.$this->marker.'-c']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$this->marker.'-a', $this->marker.'-c'], $this->assigned());

        // Array mit vorhandener ID (Zahl) und Namen.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_node', (string) $this->node, '--operator=it-admin'], ['tags' => [$first, $this->marker.'-d']]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$this->marker.'-a', $this->marker.'-d'], $this->assigned());

        // Leere Liste entfernt alle Zuordnungen, die Tags selbst bleiben.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_node', (string) $this->node, '--operator=it-admin'], ['tags' => []]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([], $this->assigned());
        $this->assertSame('3', $this->sqlValue("SELECT COUNT(*) FROM tl_cfg_tag WHERE name LIKE '$this->marker%'"));
    }
}
