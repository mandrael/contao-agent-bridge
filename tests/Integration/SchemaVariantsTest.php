<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Installationen mit abweichendem Schema: entferntes Kernfeld (event:search) und Tabelle ohne Transaktionen (Schreibbefehle).
 * Gegenprobe: ohne TransactionalTables::assert() in delete() löscht der Probelauf die MyISAM-Kindzeile wirklich.
 */
class SchemaVariantsTest extends IntegrationTestCase
{
    /** @var list<\Closure(): mixed> Rückweg, zuletzt Angelegtes zuerst */
    private array $restore = [];

    protected function tearDown(): void
    {
        $error = null;

        foreach (array_reverse($this->restore) as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }

        parent::tearDown();

        if (null !== $error) {
            throw $error;
        }
    }

    public function testEventSearchWithoutTheAddressColumn(): void
    {
        $dir = $this->instanceDir().'/contao';
        $this->assertDirectoryDoesNotExist($dir);
        $this->restore[] = fn () => $this->clearCache();
        $this->restore[] = static fn () => rmdir($dir);
        $this->restore[] = static fn () => rmdir($dir.'/dca');
        mkdir($dir.'/dca', 0755, true);
        $this->restore[] = static fn () => unlink($dir.'/dca/tl_calendar_events.php');
        copy(\dirname(__DIR__).'/live/es-dca-tl_calendar_events.php', $dir.'/dca/tl_calendar_events.php');
        $this->sql('ALTER TABLE tl_calendar_events RENAME COLUMN address TO acliAddress');
        $this->restore[] = fn () => $this->sql('ALTER TABLE tl_calendar_events RENAME COLUMN acliAddress TO address');
        $this->clearCache();

        [$id, $location, $day] = $this->sql("SELECT id, location, DATE(FROM_UNIXTIME(startTime)) FROM tl_calendar_events WHERE location <> '' ORDER BY id LIMIT 1")[0];
        $from = (new \DateTimeImmutable($day))->modify('-2 days')->format('Y-m-d');

        foreach ([[], ['--place='.$location]] as $options) {
            [$exit, $json] = $this->console(['agent:event:search', '--from='.$from, '--limit=200', ...$options]);
            $this->assertSame(0, $exit, json_encode($json));
            $event = array_values(array_filter($json['events'], static fn (array $e): bool => $e['id'] === (int) $id))[0] ?? null;
            $this->assertSame([$location, null], [$event['location'] ?? null, $event['address'] ?? null], json_encode($json));
            $this->assertArrayHasKey('address', $event);
        }

        // Ohne beide Ortsfelder lehnt --place ab, die Suche ohne Ort liefert location als null.
        $this->sql('ALTER TABLE tl_calendar_events RENAME COLUMN location TO acliLocation');
        $this->restore[] = fn () => $this->sql('ALTER TABLE tl_calendar_events RENAME COLUMN acliLocation TO location');
        [$exit, $json] = $this->console(['agent:event:search', '--from='.$from, '--place='.$location]);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertStringContainsString('removed or hidden', $json['error']);
        $json = $this->console(['agent:event:search', '--from='.$from, '--limit=200'])[1];
        $this->assertSame(['location' => null, 'address' => null], array_intersect_key($json['events'][0] ?? [], ['location' => 0, 'address' => 0]), json_encode($json));
    }

    public function testTablesWithoutTransactionsAreRefusedBeforeWriting(): void
    {
        $marker = 'acli-tx-'.bin2hex(random_bytes(3));
        [$exit, $json] = $this->console(['agent:record:create', 'tl_faq_category', '--operator=it-admin'], ['title' => $marker, 'headline' => $marker, 'jumpTo' => (int) $this->sqlValue("SELECT id FROM tl_page WHERE type = 'regular' ORDER BY id LIMIT 1")]);
        $this->assertSame(0, $exit, json_encode($json));
        $category = (string) $json['id'];
        $this->restore[] = fn () => $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_faq_category' AND pid = $category");
        $this->restore[] = fn () => $this->sql("DELETE FROM tl_faq_category WHERE id = $category");
        $this->sql("INSERT INTO tl_faq (pid, tstamp, question) VALUES ($category, 1, '$marker')");
        $faq = (string) $this->sqlValue("SELECT id FROM tl_faq WHERE question = '$marker'");
        $this->restore[] = fn () => $this->sql("DELETE FROM tl_faq WHERE pid = $category");
        $this->restore[] = fn () => $this->sql('ALTER TABLE tl_faq ENGINE=InnoDB');
        $this->sql('ALTER TABLE tl_faq ENGINE=MyISAM');
        $undo = $this->sqlValue('SELECT COUNT(*) FROM tl_undo');

        // Zieltabelle und Kindtabelle der Löschkaskade, mit und ohne Probelauf.
        foreach ([['tl_faq', $faq], ['tl_faq_category', $category]] as [$table, $id]) {
            foreach ([['--dry-run'], []] as $flags) {
                [$exit, $json] = $this->console(['agent:record:delete', $table, $id, '--operator=it-admin', ...$flags]);
                $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
                $this->assertStringContainsString('"tl_faq" does not support transactions', $json['error']);
                $this->assertSame(['1', '1', $undo], [$this->sqlValue("SELECT COUNT(*) FROM tl_faq WHERE id = $faq"), $this->sqlValue("SELECT COUNT(*) FROM tl_faq_category WHERE id = $category"), $this->sqlValue('SELECT COUNT(*) FROM tl_undo')]);
            }
        }

        // Nur betroffene Tabellen sperren: die Kategorie selbst bleibt bearbeitbar.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_faq_category', $category, '--operator=it-admin', '--dry-run'], ['title' => $marker.' 2']);
        $this->assertSame(0, $exit, json_encode($json));
    }

    private function clearCache(): void
    {
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }
}
