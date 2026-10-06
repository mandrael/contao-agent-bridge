<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Löschen mit Kaskade in eine gesperrte Tabelle (Review Codex 06.10.2026): Eine Erweiterung könnte eine gesperrte Tabelle
 * als ctable einer erlaubten führen; DC_Table::deleteChildren() nähme deren Zeilen ungeprüft mit. Nachgestellt mit einer
 * Test-DCA (tl_faq_category bekommt tl_opt_in_related als Kind), nur während des Tests.
 * Gegenproben (von Hand, 06.10.2026): Sperre in RecordWriter::deleteInBackend() entfernt → Exit 0, Kindzeile gelöscht (rot);
 * Sperre erst nach delete() → ondelete_callback lief (rot).
 */
class CascadeLockTest extends IntegrationTestCase
{
    private bool $installed = false;

    private string|null $category = null;

    /** @var list<string> */
    private array $pages = [];

    protected function tearDown(): void
    {
        try {
            foreach ($this->pages as $page) {
                $this->sql("DELETE FROM tl_opt_in_related WHERE pid = $page AND relTable = 'acli-cascade'");
                $this->sql("DELETE FROM tl_version WHERE (fromTable = 'tl_page' AND pid = $page) OR (fromTable = 'tl_article' AND pid IN (SELECT id FROM tl_article WHERE pid = $page))");
                $this->sql("DELETE FROM tl_article WHERE pid = $page");
                $this->sql("DELETE FROM tl_page WHERE id = $page");
            }

            if (null !== $this->category) {
                $this->sql("DELETE FROM tl_opt_in_related WHERE pid = $this->category AND relTable = 'acli-cascade'");
                $this->sql("DELETE FROM tl_faq_category WHERE id = $this->category");
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_faq_category' AND pid = $this->category");
            }
        } finally {
            if ($this->installed) {
                is_file($this->dir().'/contao/dca/tl_faq_category.php') && unlink($this->dir().'/contao/dca/tl_faq_category.php');
                is_file($this->dir().'/contao/dca/tl_page.php') && unlink($this->dir().'/contao/dca/tl_page.php');
                is_dir($this->dir().'/contao/dca') && rmdir($this->dir().'/contao/dca');
                is_dir($this->dir().'/contao') && rmdir($this->dir().'/contao');
                $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
            }
        }

        if ($this->installed) {
            $this->assertSame(0, $exit ?? null, 'cache:clear after removing the test DCA');
        }

        parent::tearDown();
    }

    public function testCascadeIntoLockedTableIsDenied(): void
    {
        $this->assertDirectoryDoesNotExist($this->dir().'/contao');
        mkdir($this->dir().'/contao/dca', 0755, true);
        $this->installed = true;
        file_put_contents($this->dir().'/contao/dca/tl_faq_category.php', "<?php\n\$GLOBALS['TL_DCA']['tl_faq_category']['config']['ctable'][] = 'tl_opt_in_related';\n\$GLOBALS['TL_DCA']['tl_faq_category']['config']['ondelete_callback'][] = static function (): void { touch('/tmp/acli-cascade-callback'); };\n");
        $this->exec(['ddev', 'exec', 'rm', '-f', '/tmp/acli-cascade-callback'], null, $exit);
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');

        [$exit, $json] = $this->console(['agent:record:create', 'tl_faq_category', '--operator=it-admin'], ['title' => 'acli-cascade', 'headline' => 'acli-cascade', 'jumpTo' => (int) $this->sqlValue("SELECT id FROM tl_page WHERE type = 'regular' ORDER BY id LIMIT 1")]);
        $this->assertSame(0, $exit, json_encode($json) ?: '');
        $this->category = (string) $json['id'];
        $this->sql("INSERT INTO tl_opt_in_related (pid, relTable, relId) VALUES ($this->category, 'acli-cascade', 1)");

        foreach ([[], ['--dry-run']] as $options) {
            [$exit, $json] = $this->console(['agent:record:delete', 'tl_faq_category', $this->category, '--operator=it-admin', ...$options]);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json) ?: '');
            $this->assertStringContainsString('tl_opt_in_related', $json['error']);
            $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_faq_category WHERE id = $this->category"));
            $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_opt_in_related WHERE pid = $this->category AND relTable = 'acli-cascade'"));
        }

        // Abgelehnt vor jedem Schreiben: kein ondelete_callback lief, kein Undo-Eintrag entstand.
        $this->exec(['ddev', 'exec', 'test', '-e', '/tmp/acli-cascade-callback'], null, $exit);
        $this->assertSame(1, $exit, 'ondelete_callback must not run');
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_undo WHERE fromTable = 'tl_faq_category' AND data LIKE '%acli-cascade%'"));
    }

    /**
     * Baumtabelle ohne ptable (tl_page): delete() nimmt alle Nachfahren mit und deren ctable-Kinder; die gesperrte Zeile
     * hängt an der Unterseite, nicht an der gelöschten Seite (Review dsh Runde 2).
     */
    public function testCascadeBelowTreeDescendantIsDenied(): void
    {
        $this->install('tl_page', "\$GLOBALS['TL_DCA']['tl_page']['config']['ctable'][] = 'tl_opt_in_related';\n");
        $demo = $this->sqlValue("SELECT id FROM tl_page WHERE type = 'regular' AND pid > 0 ORDER BY id LIMIT 1");
        [, $json] = $this->console(['agent:record:get', 'tl_page', (string) $demo, '--palette', '--operator=it-admin']);
        $record = $json['record'];

        [$exit, $json] = $this->console(['agent:record:create', 'tl_page', '--after='.$demo, '--operator=it-admin'], ['alias' => '', 'title' => 'acli-cascade', 'published' => false] + $record);
        $this->assertSame(0, $exit, json_encode($json) ?: '');
        $this->pages[] = $parent = (string) $json['id'];
        [$exit, $json] = $this->console(['agent:record:create', 'tl_page', '--into='.$parent, '--operator=it-admin'], ['alias' => '', 'title' => 'acli-cascade-kind', 'published' => false] + $record);
        $this->assertSame(0, $exit, json_encode($json) ?: '');
        $this->pages[] = $child = (string) $json['id'];
        $this->sql("INSERT INTO tl_opt_in_related (pid, relTable, relId) VALUES ($child, 'acli-cascade', 1)");

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_page', $parent, '--operator=it-admin']);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json) ?: '');
        $this->assertStringContainsString('tl_opt_in_related', $json['error']);
        $this->assertSame('2', $this->sqlValue("SELECT COUNT(*) FROM tl_page WHERE id IN ($parent, $child)"));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_opt_in_related WHERE pid = $child AND relTable = 'acli-cascade'"));
    }

    private function install(string $table, string $code): void
    {
        $this->assertDirectoryDoesNotExist($this->dir().'/contao');
        mkdir($this->dir().'/contao/dca', 0755, true);
        $this->installed = true;
        file_put_contents($this->dir().'/contao/dca/'.$table.'.php', "<?php\n".$code);
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    private function dir(): string
    {
        return (string) getenv('ACLI_DDEV');
    }
}
