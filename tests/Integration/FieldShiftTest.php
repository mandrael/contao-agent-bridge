<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Feldverschiebung: Kopie-Hinweise bei record:get --palette,
 * undo und version:restore vor Verlust, virtuelle Felder ohne Definition (5.7). Eigene Testnachrichten (Präfix acli-fs),
 * Testspalten acli_* per ALTER TABLE und eine Test-DCA (tests/live/fs-dca-tl_news.php) nur während des Tests; Nachweise per SQL.
 */
class FieldShiftTest extends IntegrationTestCase
{
    private string $marker;

    /** @var list<string> Tabellen, deren Test-DCA unter contao/dca/ liegt */
    private array $dca = [];

    /** @var array<string, array{string, string}> vom Test angelegte Spalten, die noch existieren */
    private array $columns = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = 'acli-fs-'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        $ids = array_merge(...$this->sql("SELECT id FROM tl_news WHERE headline LIKE '{$this->marker}%'") ?: [[]]);

        if ([] !== $ids) {
            $list = implode(',', $ids);
            $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_content' AND pid IN (SELECT id FROM tl_content WHERE ptable = 'tl_news' AND pid IN ($list))");
            $this->sql("DELETE FROM tl_content WHERE ptable = 'tl_news' AND pid IN ($list)");
            $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_news' AND pid IN ($list)");
            $this->sql("DELETE FROM tl_news WHERE id IN ($list)");
        }

        // Auch nach einem Abbruch mitten im Test (gelöschter Datensatz, Versionen der Kinder).
        $this->sql("DELETE FROM tl_undo WHERE data LIKE '%{$this->marker}%'");
        $this->sql("DELETE FROM tl_version WHERE data LIKE '%{$this->marker}%'");

        // Nur Spalten, die dieser Test selbst angelegt hat.
        foreach ($this->columns as [$table, $column]) {
            $this->sql("ALTER TABLE $table DROP COLUMN $column");
        }

        if ([] !== $this->dca) {
            foreach ($this->dca as $table) {
                unlink($this->dir().'/contao/dca/'.$table.'.php');
            }

            rmdir($this->dir().'/contao/dca');
            rmdir($this->dir().'/contao');
            $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        }

        parent::tearDown();
    }

    public function testPaletteCopyNamesStoredFieldsOutsideThePayload(): void
    {
        $this->installDca();
        $id = $this->news();
        // teaser liegt jetzt in der Subpalette addEnclosure (aus); caption in overwriteMeta (aus) unter addImage (an):
        // Subpalette zweiter Ebene. imageUrl ist leer, aber nicht NULL: auch das übernimmt eine Kopie nicht.
        $this->sql("UPDATE tl_news SET teaser = '<p>acli teaser</p>', addEnclosure = 0, addImage = 1, overwriteMeta = 0, caption = 'acli caption', imageUrl = '', canonicalLink = 'https://acli.example/x' WHERE id = $id");

        $json = $this->ok(['agent:record:get', 'tl_news', (string) $id, '--palette', '--operator=it-admin']);

        // Auch die gefüllte Spalte ohne DCA (canonicalLink entfernt): die Kopie übernimmt sie nicht.
        foreach (['teaser', 'caption', 'canonicalLink'] as $field) {
            $this->assertContains($field, $json['not_in_payload'], $field);
            $this->assertArrayNotHasKey($field, $json['record'], $field);
        }

        // Leere Texte getrennt, nichts unterdrückt.
        $this->assertContains('imageUrl', $json['not_in_payload_empty']);
        $this->assertNotContains('imageUrl', $json['not_in_payload']);
        $this->assertSame(\count($json['not_in_payload']) + \count($json['not_in_payload_empty']), $json['not_in_payload_count']);

        // Struktur und Felder der Nutzlast: nicht genannt.
        foreach (['id', 'pid', 'tstamp', 'headline', 'addImage', 'singleSRC'] as $field) {
            $this->assertNotContains($field, [...$json['not_in_payload'], ...$json['not_in_payload_empty']], $field);
        }

        // Nur Namen, keine Werte.
        $this->assertStringNotContainsString('acli teaser', json_encode($json['not_in_payload'], JSON_THROW_ON_ERROR));

        // doNotCopy (Duplizieren im Backend setzt sie zurück): published und alias stehen in der Nutzlast.
        $this->assertContains('published', $json['do_not_copy']);
        $this->assertContains('alias', $json['do_not_copy']);
        $this->assertNotContains('headline', $json['do_not_copy']);
    }

    public function testRestoreReportsDroppedColumnsAndRefusesResetsWithoutForce(): void
    {
        $this->installDca();
        $id = $this->news();
        $other = $this->news('-b');

        // Version 2 enthält acli_ghost (danach gedroppt) und canonicalLink (Spalte bleibt, Feld nicht mehr in der DCA).
        $this->addColumn('tl_news', 'acli_ghost', "varchar(32) NOT NULL DEFAULT ''");
        $this->sql("UPDATE tl_news SET acli_ghost = 'geist-wert', canonicalLink = 'https://acli.example/alt' WHERE id = $id");
        $this->assertSame(2, $this->ok(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin'], ['headline' => $this->marker.' v2', 'alias' => $this->marker])['version']);
        $alias = (string) $this->sqlValue("SELECT alias FROM tl_news WHERE id = $id");

        // Danach: Spalte gedroppt, neue Spalten per „Migration“ gefüllt, Alias von Version 2 an eine andere Nachricht vergeben.
        // acli_num (SQL-Standard 4) steht auf 0 = leerer Typwert, den Contao schreibt: kein Verlust. Spalten ohne
        // Felddefinition (acli_mig, canonicalLink) lässt version:restore stehen. acli_nover ist nicht
        // versioniert und bleibt. acli_late wird erst im onload_callback versioniert: Contao setzt ihn zurück.
        $this->dropColumn('tl_news', 'acli_ghost');
        $this->addColumn('tl_news', 'acli_mig', "varchar(8) NOT NULL DEFAULT ''");
        $this->addColumn('tl_news', 'acli_num', 'int(10) unsigned NOT NULL DEFAULT 4');
        $this->addColumn('tl_news', 'acli_nover', "varchar(8) NOT NULL DEFAULT ''");
        $this->addColumn('tl_news', 'acli_late', "varchar(8) NOT NULL DEFAULT ''");
        $this->sql("UPDATE tl_news SET acli_mig = 'on', acli_num = 0, acli_nover = 'x', acli_late = 'y', canonicalLink = 'https://acli.example/neu', alias = '{$alias}-neu' WHERE id = $id");
        $this->sql("UPDATE tl_news SET alias = '$alias' WHERE id = $other");
        $state = $this->state($id);

        foreach ([[], ['--dry-run']] as $flags) {
            $json = $this->refused(['agent:version:restore', 'tl_news', (string) $id, '2', '--operator=it-admin', ...$flags], 'conflict');
            // alias: unique, der Wert von Version 2 gehört jetzt einer anderen Nachricht; Contao leerte den heutigen Wert.
            $this->assertSame(['alias' => 'reset', 'acli_late' => 'reset', 'acli_ghost' => 'dropped'], $json['fields'], implode(' ', $flags));
            $this->assertStringContainsString('--force (here: accept the reset)', $json['error']);
            $this->assertSame($state, $this->state($id), 'Nothing written '.implode(' ', $flags));
        }

        $dry = $this->ok(['agent:version:restore', 'tl_news', (string) $id, '2', '--dry-run', '--force', '--operator=it-admin']);
        $this->assertSame([['acli_ghost'], ['alias', 'acli_late'], true], [$dry['dropped_fields'], $dry['reset_fields'], $dry['dry_run']]);
        $this->assertSame([], array_diff(['canonicalLink', 'acli_mig', 'acli_nover'], $dry['skipped_fields']), json_encode($dry['skipped_fields']));
        $this->assertNotContains('canonicalLink', $dry['dropped_fields']);
        $this->assertSame($state, $this->state($id), 'Dry run writes nothing');

        $json = $this->ok(['agent:version:restore', 'tl_news', (string) $id, '2', '--force', '--operator=it-admin']);
        $this->assertSame([['acli_ghost'], ['alias', 'acli_late'], false], [$json['dropped_fields'], $json['reset_fields'], $json['dry_run']]);
        $this->assertSame(['on', '0', 'x', '', 'https://acli.example/neu', '', $this->marker.' v2'], $this->sql("SELECT acli_mig, acli_num, acli_nover, acli_late, canonicalLink, alias, headline FROM tl_news WHERE id = $id")[0]);
        // Der verworfene Wert bleibt in der Quellversion.
        $this->assertStringContainsString('geist-wert', (string) $this->sqlValue("SELECT data FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id AND version = 2"));

        // Nichts mehr zurückzusetzen: ohne --force.
        $json = $this->ok(['agent:version:restore', 'tl_news', (string) $id, '2', '--operator=it-admin']);
        $this->assertSame([], $json['reset_fields']);
        $this->assertSame([], array_diff(['alias', 'acli_nover', 'acli_mig'], $json['skipped_fields']));
    }

    public function testUndoRefusesColumnsThatNoLongerExistAndKeepsTheEntry(): void
    {
        $id = $this->news();
        $child = $this->ok(['agent:record:create', 'tl_content', '--into='.$id, '--ptable=tl_news', '--operator=it-admin'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>'])['id'];

        $this->addColumn('tl_news', 'acli_gone', "varchar(32) NOT NULL DEFAULT ''");
        $this->addColumn('tl_content', 'acli_gone', "varchar(32) NOT NULL DEFAULT ''");
        $this->sql("UPDATE tl_news SET acli_gone = 'eltern-wert' WHERE id = $id");
        $this->sql("UPDATE tl_content SET acli_gone = 'kind-wert' WHERE id = $child");

        $rows = $this->sql("SELECT n.headline, n.alias, n.tstamp, c.pid, c.ptable, c.type, c.text, c.sorting, c.tstamp FROM tl_news n JOIN tl_content c ON c.id = $child WHERE n.id = $id");
        $undo = (string) $this->ok(['agent:record:delete', 'tl_news', (string) $id, '--operator=it-admin'])['undo_id'];
        $this->dropColumn('tl_news', 'acli_gone');
        $this->dropColumn('tl_content', 'acli_gone');
        $entry = $this->sqlValue("SELECT MD5(data) FROM tl_undo WHERE id = $undo");

        $json = $this->refused(['agent:undo', $undo, '--operator=it-admin'], 'conflict');
        $this->assertSame(['tl_news.acli_gone' => 'dropped', 'tl_content.acli_gone' => 'dropped'], $json['fields']);
        $this->assertStringContainsString('--force (here: accept losing these values)', $json['error']);
        // Der Undo-Eintrag bleibt unverändert, nichts ist hergestellt.
        $this->assertSame($entry, $this->sqlValue("SELECT MD5(data) FROM tl_undo WHERE id = $undo"));
        $this->assertSame(['0', '0'], $this->sql("SELECT (SELECT COUNT(*) FROM tl_news WHERE id = $id), (SELECT COUNT(*) FROM tl_content WHERE id = $child)")[0]);

        $json = $this->ok(['agent:undo', $undo, '--force', '--operator=it-admin']);
        $this->assertSame(['tl_news.acli_gone', 'tl_content.acli_gone'], $json['dropped_fields']);
        $this->assertSame(['1', '1', '0'], $this->sql("SELECT (SELECT COUNT(*) FROM tl_news WHERE id = $id), (SELECT COUNT(*) FROM tl_content WHERE id = $child), (SELECT COUNT(*) FROM tl_undo WHERE id = $undo)")[0]);
        // Rohwerte wie vor dem Löschen, auch ptable und pid des Kindes.
        $this->assertSame($rows, $this->sql("SELECT n.headline, n.alias, n.tstamp, c.pid, c.ptable, c.type, c.text, c.sorting, c.tstamp FROM tl_news n JOIN tl_content c ON c.id = $child WHERE n.id = $id"));
    }

    public function testUndoRefusesMissingTablesEvenWithForce(): void
    {
        $id = $this->news();
        $this->ok(['agent:record:create', 'tl_content', '--into='.$id, '--ptable=tl_news', '--operator=it-admin'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>']);
        $undo = (string) $this->ok(['agent:record:delete', 'tl_news', (string) $id, '--operator=it-admin'])['undo_id'];
        // Erweiterung samt Kindtabelle deinstalliert: Schlüssel gleicher Länge auf eine Tabelle umbenennen, die es nicht gibt.
        $this->sql("UPDATE tl_undo SET data = REPLACE(data, 's:10:\"tl_content\"', 's:10:\"tl_acli_xx\"') WHERE id = $undo");
        $entry = $this->sqlValue("SELECT MD5(data) FROM tl_undo WHERE id = $undo");

        foreach ([[], ['--force']] as $force) {
            $json = $this->refused(array_merge(['agent:undo', $undo, '--operator=it-admin'], $force), 'conflict');
            $this->assertSame(['tl_acli_xx' => 'missing_table'], $json['fields']);
            $this->assertSame($entry, $this->sqlValue("SELECT MD5(data) FROM tl_undo WHERE id = $undo"));
        }
    }

    public function testForceIsRefusedWhereItProtectsNothing(): void
    {
        $id = (string) $this->news();

        $json = $this->refused(['agent:record:update', 'tl_news', $id, '--force', '--operator=it-admin'], 'invalid_input', ['headline' => $this->marker]);
        $this->assertStringContainsString('newsletter subscriptions', $json['error']);
        $this->assertStringContainsString('virtual fields', $json['error']);
    }

    public function testStoredKeysOfRemovedVirtualFieldsBlockWrites(): void
    {
        if (null === $this->sqlValue("SHOW COLUMNS FROM tl_content LIKE 'jsonData'")) {
            $this->markTestSkipped('Virtuelle Felder erst ab Contao 5.7.');
        }

        $this->installDca('tl_content');
        $id = $this->news();
        $child = (string) $this->ok(['agent:record:create', 'tl_content', '--into='.$id, '--ptable=tl_news', '--operator=it-admin'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>'])['id'];
        // serverPagination ist ein virtuelles Feld von tl_content, acli_removed das einer entfernten Erweiterung, acli_vsql
        // hat targetColumn und sql (Test-DCA) und ist für Contao deshalb kein virtuelles Feld.
        $this->sql("UPDATE tl_content SET jsonData = '{\"serverPagination\":true,\"acli_removed\":\"wert\",\"acli_vsql\":\"w\"}' WHERE id = $child");
        $state = $this->sql("SELECT jsonData, text, invisible, tstamp FROM tl_content WHERE id = $child");

        foreach ([['agent:record:update'], ['agent:record:update', '--dry-run'], ['agent:record:visibility', '--hide']] as $call) {
            $json = $this->refused([$call[0], 'tl_content', $child, '--operator=it-admin', ...\array_slice($call, 1)], 'conflict', 'agent:record:update' === $call[0] ? ['text' => '<p>neu</p>'] : null);
            $this->assertSame(['acli_removed' => 'dropped', 'acli_vsql' => 'dropped'], $json['fields']);
            $this->assertSame($state, $this->sql("SELECT jsonData, text, invisible, tstamp FROM tl_content WHERE id = $child"), implode(' ', $call));
        }

        $dry = $this->ok(['agent:record:update', 'tl_content', $child, '--dry-run', '--force', '--operator=it-admin'], ['text' => '<p>neu</p>']);
        $this->assertSame(['acli_removed', 'acli_vsql'], $dry['dropped_fields']);
        $this->assertSame($state, $this->sql("SELECT jsonData, text, invisible, tstamp FROM tl_content WHERE id = $child"));

        $json = $this->ok(['agent:record:update', 'tl_content', $child, '--force', '--operator=it-admin'], ['text' => '<p>neu</p>']);
        $this->assertSame(['acli_removed', 'acli_vsql'], $json['dropped_fields']);
        // Contao hat den Schlüssel tatsächlich verworfen (darum die Sperre); das bekannte Feld bleibt.
        $stored = json_decode((string) $this->sqlValue("SELECT jsonData FROM tl_content WHERE id = $child"), true);
        $this->assertSame(['serverPagination' => true], $stored);
    }

    private function installDca(string $table = 'tl_news'): void
    {
        $file = $this->dir().'/contao/dca/'.$table.'.php';
        $this->assertDirectoryDoesNotExist($this->dir().'/contao');
        mkdir(\dirname($file), 0755, true);
        $this->dca[] = $table;
        copy(\dirname(__DIR__).'/live/fs-dca-'.$table.'.php', $file);
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    private function addColumn(string $table, string $column, string $definition): void
    {
        $this->assertNull($this->sqlValue("SHOW COLUMNS FROM $table LIKE '$column'"), "$table.$column must not exist before the test");
        $this->sql("ALTER TABLE $table ADD $column $definition");
        $this->columns["$table.$column"] = [$table, $column];
    }

    private function dropColumn(string $table, string $column): void
    {
        $this->assertArrayHasKey("$table.$column", $this->columns, 'Only drop columns this test added');
        $this->sql("ALTER TABLE $table DROP COLUMN $column");
        unset($this->columns["$table.$column"]);
    }

    private function news(string $suffix = ''): int
    {
        $archive = (string) $this->sqlValue('SELECT id FROM tl_news_archive ORDER BY id LIMIT 1');

        return $this->ok(['agent:record:create', 'tl_news', '--into='.$archive, '--operator=it-admin'], ['headline' => $this->marker.$suffix])['id'];
    }

    /**
     * @return list<list<string>>
     */
    private function state(int $id): array
    {
        return $this->sql("SELECT (SELECT MD5(CONCAT_WS('|', headline, alias, canonicalLink, acli_mig, acli_num, acli_nover, acli_late, tstamp)) FROM tl_news WHERE id = $id), (SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id), (SELECT GROUP_CONCAT(active ORDER BY version) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id)");
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|null $stdin
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, json_encode($json, JSON_THROW_ON_ERROR));

        return $json;
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|null $stdin
     *
     * @return array<string, mixed>
     */
    private function refused(array $args, string $code, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(['conflict' => 4, 'invalid_input' => 2][$code], $exit, json_encode($json, JSON_THROW_ON_ERROR));
        $this->assertSame($code, $json['code']);

        return $json;
    }

    private function dir(): string
    {
        return (string) getenv('ACLI_DDEV');
    }
}
