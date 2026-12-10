<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * agent_bridge.hidden_file_fields: Datei-Feld ohne Eingabefeld (tl_news.acliHiddenPhoto, Test-DCA tests/live/hf-dca-tl_news.php,
 * Spalte per ALTER TABLE) nur mit Eintrag in der Konfiguration der Instanz; Datei im DBAFS, Filemounts, Probelauf und Version wie
 * bei einem Dateiauswahl-Feld. Konfiguration, DCA und Spalte werden danach zurückgenommen (cache:clear mit Exit-Prüfung).
 *
 * Gegenprobe (von Hand): exposeHiddenFileFields() leer lassen → alle Schreibfälle not_in_palette; fileTreeValue() in toPost()
 * für das Feld überspringen → Filemount-Fall gespeichert statt Exit 3.
 */
class HiddenFileFieldTest extends IntegrationTestCase
{
    private const INSIDE = 'files/acli-test/g/test.png';

    private const OUTSIDE = 'files/contaodemo/media/content-images/DSC_5276.jpg';

    private string $marker;

    private string|null $config = null;

    private bool $installed = false;

    private bool $addedJson = false;

    /** @var list<string> SQL, das tearDown zuerst ausführt (Rechte des Testbenutzers zurück) */
    private array $restore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = 'acli-hf-'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        // Ohne ACLI_DDEV übersprungen: nichts angelegt, nichts aufzuräumen.
        if (!isset($this->marker)) {
            parent::tearDown();

            return;
        }

        $errors = [];
        $step = static function (\Closure $work) use (&$errors): void {
            try {
                $work();
            } catch (\Throwable $e) {
                $errors[] = $e;
            }
        };

        foreach ($this->restore as $query) {
            $step(fn () => $this->sql($query));
        }

        $step(function (): void {
            $ids = array_merge(...$this->sql("SELECT id FROM tl_news WHERE headline LIKE '{$this->marker}%'") ?: [[]]);

            if ([] !== $ids) {
                $list = implode(',', $ids);
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_news' AND pid IN ($list)");
                $this->sql("DELETE FROM tl_news WHERE id IN ($list)");
            }
        });

        if (null !== $this->config) {
            $step(fn () => file_put_contents($this->instanceDir().'/config/config.yaml', $this->config));
        }

        if ($this->installed) {
            $step(fn () => $this->sql('ALTER TABLE tl_news DROP COLUMN IF EXISTS acliHiddenPhoto, DROP COLUMN IF EXISTS acliTextPhoto, DROP COLUMN IF EXISTS acliWidgetPhoto, DROP COLUMN IF EXISTS acliGonePhoto, DROP COLUMN IF EXISTS acliSqlTree, DROP COLUMN IF EXISTS acliBlobTree'.($this->addedJson ? ', DROP COLUMN IF EXISTS jsonData' : '')));
            $step(fn () => unlink($this->instanceDir().'/contao/dca/tl_news.php'));
            $step(fn () => rmdir($this->instanceDir().'/contao/dca'));
            $step(fn () => rmdir($this->instanceDir().'/contao'));
        }

        if (null !== $this->config || $this->installed) {
            $step(function (): void {
                $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
                $this->assertSame(0, $exit, 'cache:clear after removing the test DCA and configuration');
            });
        }

        parent::tearDown();

        if ([] !== $errors) {
            throw $errors[0];
        }
    }

    public function testHiddenFileFieldOnlyWithConfigurationAndLikeAFilePicker(): void
    {
        $this->install();
        $archive = (int) $this->sqlValue('SELECT id FROM tl_news_archive ORDER BY id LIMIT 1');
        $id = (string) $this->ok(['agent:record:create', 'tl_news', '--into='.$archive, '--operator=it-editor'], ['headline' => $this->marker])['id'];
        $versions = fn (): int => (int) $this->sqlValue("SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id");

        // Ohne Eintrag in der Konfiguration bleibt das Feld gesperrt.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_news', $id, '--operator=it-editor'], ['acliHiddenPhoto' => self::INSIDE]);
        $this->assertSame('not_in_palette', $json['code'] ?? null, json_encode($json));
        $this->assertNotSame(0, $exit);

        $this->configure();

        // Probelauf: Exit 0, nichts gespeichert, keine Version.
        $before = $versions();
        $json = $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-editor', '--dry-run'], ['acliHiddenPhoto' => self::INSIDE]);
        $this->assertContains('acliHiddenPhoto', $json['changed'] ?? [], json_encode($json));
        $this->assertNull($this->photo($id));
        $this->assertSame($before, $versions());

        // Datei außerhalb der Filemounts des Redakteurs: Exit 3, auch im Probelauf.
        foreach ([[], ['--dry-run']] as $flags) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_news', $id, '--operator=it-editor', ...$flags], ['acliHiddenPhoto' => self::OUTSIDE]);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertStringContainsString('filemount', $json['error']);
        }

        // Unbekannte Datei und unbekannte UUID.
        foreach (['files/acli-test/g/gibt-es-nicht.png', '9b3c1e2a-0000-4000-8000-000000000000'] as $unknown) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_news', $id, '--operator=it-editor'], ['acliHiddenPhoto' => $unknown]);
            $this->assertSame('invalid_input', $json['code'] ?? null, json_encode($json));
            $this->assertNotSame(0, $exit);
        }

        $this->assertNull($this->photo($id), 'Refused writes must not change the record');

        // Gespeichert als binäre UUID der Datei, mit Version, zusammen mit einem Feld der Palette.
        $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-editor'], ['acliHiddenPhoto' => self::INSIDE, 'headline' => $this->marker.' 2']);
        $this->assertSame($this->sqlValue("SELECT HEX(uuid) FROM tl_files WHERE path = '".self::INSIDE."'"), $this->photo($id));
        $this->assertSame($this->marker.' 2', $this->sqlValue("SELECT headline FROM tl_news WHERE id = $id"));
        $this->assertSame($before + 1, $versions());

        // Löschschutz und file:usages kennen den Verweis (sonst löschte file:delete die Datei ohne --force).
        [, $json] = $this->console(['agent:file:usages', self::INSIDE]);
        $this->assertContains(['table' => 'tl_news', 'id' => (int) $id, 'field' => 'acliHiddenPhoto', 'via' => 'direct', 'file' => self::INSIDE], $json['usages'] ?? [], json_encode($json));

        // Auch per UUID; leer setzt das Feld zurück.
        $uuid = (string) $this->sqlValue("SELECT LOWER(INSERT(INSERT(INSERT(INSERT(HEX(uuid), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-')) FROM tl_files WHERE path = '".self::INSIDE."'");
        $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-editor'], ['acliHiddenPhoto' => '']);
        $this->assertContains($this->photo($id), [null, ''], 'An empty value clears the field');

        // Veralteter Eintrag: das Feld ist inzwischen ein normales Dateiauswahl-Feld mit UUID-Text; der Verweis zählt weiter.
        $free = $this->references(self::INSIDE);
        $this->sql("UPDATE tl_news SET acliTextPhoto = '$uuid' WHERE id = $id");
        $this->assertSame($free + 1, $this->references(self::INSIDE), 'A stale entry must not switch off the delete protection');
        $this->sql("UPDATE tl_news SET acliTextPhoto = NULL WHERE id = $id");

        // Widgetwechsel (eingetragenes Binärfeld ist jetzt ein Textfeld) und aus der DCA entferntes Feld: binäre Altwerte zählen weiter.
        foreach (['acliWidgetPhoto', 'acliGonePhoto'] as $column) {
            $this->sql("UPDATE tl_news SET $column = UNHEX('".str_replace('-', '', $uuid)."') WHERE id = $id");
            $this->assertSame($free + 1, $this->references(self::INSIDE), $column.': a stale entry must not switch off the delete protection');
            $this->sql("UPDATE tl_news SET $column = NULL WHERE id = $id");
        }

        // UUID-Text in Großschreibung (Import) und Feld mit sql trotz targetColumn zählen ebenso.
        $this->sql("UPDATE tl_news SET acliTextPhoto = UPPER('$uuid') WHERE id = $id");
        $this->assertSame($free + 1, $this->references(self::INSIDE), 'Upper-case UUID text');
        $this->sql("UPDATE tl_news SET acliTextPhoto = NULL, acliSqlTree = UNHEX('".str_replace('-', '', $uuid)."') WHERE id = $id");
        $this->assertSame($free + 1, $this->references(self::INSIDE), 'fileTree with sql and targetColumn');
        $this->sql("UPDATE tl_news SET acliSqlTree = NULL WHERE id = $id");

        // eval.binary=false mit blob-Spalte: Contao 5.3 speichert trotzdem binär (serialisierte Liste).
        $this->sql("UPDATE tl_news SET acliBlobTree = UNHEX('".bin2hex(serialize([hex2bin(str_replace('-', '', $uuid))]))."') WHERE id = $id");
        $this->assertSame($free + 1, $this->references(self::INSIDE), 'Binary list in a field with eval.binary=false');
        $this->sql("UPDATE tl_news SET acliBlobTree = NULL WHERE id = $id");

        // UUID-Text in Großschreibung in einer BLOB-Spalte (LOWER() allein ändert Binärstrings nicht).
        $this->sql("UPDATE tl_news SET acliBlobTree = '".serialize([strtoupper($uuid)])."' WHERE id = $id");
        $this->assertSame($free + 1, $this->references(self::INSIDE), 'Upper-case UUID text in a BLOB column');
        $this->sql("UPDATE tl_news SET acliBlobTree = NULL WHERE id = $id");

        // Contao 5.7: virtuelles Mehrfach-Dateifeld, Liste serialisiert im JSON (wie StringUtil::ensureStringUuids()).
        if ($this->contao57()) {
            $before = $this->sqlValue("SELECT IFNULL(HEX(jsonData), 'NULL') FROM tl_news WHERE id = $id");
            $value = json_encode(['acliVirtualGallery' => serialize(['00000000-0000-4000-8000-000000000000', strtoupper($uuid)])]);
            $this->sql("UPDATE tl_news SET jsonData = CONVERT(UNHEX('".bin2hex($value)."') USING utf8mb4) WHERE id = $id");
            $this->assertSame($free + 1, $this->references(self::INSIDE), 'Virtual multiple file field');
            $this->sql('UPDATE tl_news SET jsonData = '.('NULL' === $before ? 'NULL' : "CONVERT(UNHEX('$before') USING utf8mb4)")." WHERE id = $id");
        }
        $cleared = $versions();
        $clearedVersion = (string) $this->sqlValue("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id");
        $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-editor'], ['acliHiddenPhoto' => $uuid]);
        $this->assertSame(strtoupper(str_replace('-', '', $uuid)), $this->photo($id));
        $this->assertSame($cleared + 1, $versions(), 'A change of the photo alone creates a version');

        // version:restore prüft die Filemounts auch für dieses Feld: Admin setzt eine Datei außerhalb, der Redakteur
        // darf die Version danach nicht wiederherstellen (sie brächte die Datei außerhalb seines Mounts zurück).
        $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-admin'], ['acliHiddenPhoto' => self::OUTSIDE]);
        $outsideVersion = (string) $this->sqlValue("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id");
        $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-admin'], ['acliHiddenPhoto' => self::INSIDE]);
        [$exit, $json] = $this->console(['agent:version:restore', 'tl_news', $id, $outsideVersion, '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertStringContainsString('filemount', $json['error']);
        $this->assertSame($this->sqlValue("SELECT HEX(uuid) FROM tl_files WHERE path = '".self::INSIDE."'"), $this->photo($id));

        // Eine Version ohne Datei außerhalb darf der Redakteur wiederherstellen (hier: Foto leer).
        $this->ok(['agent:version:restore', 'tl_news', $id, $clearedVersion, '--operator=it-editor']);
        $this->assertContains($this->photo($id), [null, ''], 'Restoring the version with the cleared photo');

        // Andere Befehle bleiben unberührt: Anlegen mit dem Feld bleibt gesperrt.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_news', '--into='.$archive, '--operator=it-editor', '--dry-run'], ['headline' => $this->marker.' 3', 'acliHiddenPhoto' => self::INSIDE]);
        $this->assertSame('not_in_palette', $json['code'] ?? null, json_encode($json));
        $this->assertNotSame(0, $exit);
    }

    /**
     * Contaos TableAccessVoter verweigert das Bearbeiten, wenn kein Feld der Tabelle exclude: false hat und der Benutzer kein
     * Feldrecht der Tabelle besitzt. Die Freischaltung darf dieses Tor nicht öffnen (sonst setzte ein Benutzer ohne jedes
     * Feldrecht das Foto). Testbenutzer: it-norights (agent-norights) mit Modul News, Archiv und Filemount, ohne Feldrechte.
     */
    public function testHiddenFileFieldDoesNotOpenTheTableGate(): void
    {
        $this->install();
        $archive = (int) $this->sqlValue('SELECT id FROM tl_news_archive ORDER BY id LIMIT 1');
        $id = (string) $this->ok(['agent:record:create', 'tl_news', '--into='.$archive, '--operator=it-admin'], ['headline' => $this->marker])['id'];
        $this->configure();

        // Feldrechte (alexf) gibt es nur in Gruppen: ohne Gruppe hat der Benutzer keines.
        $columns = ['inherit', 'modules', 'news', 'filemounts', 'groups'];
        $saved = $this->sql("SELECT ".implode(', ', array_map(static fn (string $c): string => "IFNULL(HEX($c), 'NULL')", $columns))." FROM tl_user WHERE username = 'agent-norights'")[0];
        $this->restore[] = 'UPDATE tl_user SET '.implode(', ', array_map(static fn (string $c, string $v): string => "$c = ".('NULL' === $v ? 'NULL' : "UNHEX('$v')"), $columns, $saved))." WHERE username = 'agent-norights'";
        $mount = hex2bin((string) $this->sqlValue("SELECT HEX(uuid) FROM tl_files WHERE path = 'files/acli-test'"));
        $hex = static fn (mixed $value): string => "UNHEX('".bin2hex(serialize($value))."')";
        $this->sql("UPDATE tl_user SET inherit = UNHEX('".bin2hex('custom')."'), groups = NULL, modules = ".$hex(['news']).', news = '.$hex([(string) $archive]).', filemounts = '.$hex([$mount])." WHERE username = 'agent-norights'");

        // Gegenprobe: ein normales Feld verweigert Contao diesem Benutzer (das Tor ist zu).
        [$exit, $json] = $this->console(['agent:record:update', 'tl_news', $id, '--operator=it-norights'], ['headline' => $this->marker.' x']);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));

        [$exit, $json] = $this->console(['agent:record:update', 'tl_news', $id, '--operator=it-norights'], ['acliHiddenPhoto' => self::INSIDE]);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertNull($this->photo($id));

        // Der Redakteur mit Feldrechten auf tl_news darf weiter.
        $this->ok(['agent:record:update', 'tl_news', $id, '--operator=it-editor'], ['acliHiddenPhoto' => self::INSIDE]);
    }

    private function install(): void
    {
        $this->assertNull($this->sqlValue("SHOW COLUMNS FROM tl_news WHERE Field IN ('acliHiddenPhoto', 'acliTextPhoto', 'acliWidgetPhoto', 'acliGonePhoto', 'acliSqlTree', 'acliBlobTree')"), 'The test columns must not exist in tl_news before the test');
        $this->assertDirectoryDoesNotExist($this->instanceDir().'/contao');
        // Erst nach dem Anlegen: tearDown entfernt die Spalten, darf aber keine fremden treffen.
        $this->sql('ALTER TABLE tl_news ADD acliHiddenPhoto binary(16) NULL, ADD acliTextPhoto varchar(36) NULL, ADD acliWidgetPhoto binary(16) NULL, ADD acliGonePhoto binary(16) NULL, ADD acliSqlTree binary(16) NULL, ADD acliBlobTree blob NULL');
        $this->installed = true;

        // Contao 5.7 (erkennbar an tl_content.jsonData): Zielspalte für das virtuelle Testfeld, falls tl_news sie nicht hat.
        if ($this->contao57() && null === $this->sqlValue("SHOW COLUMNS FROM tl_news LIKE 'jsonData'")) {
            $this->sql('ALTER TABLE tl_news ADD jsonData JSON NULL');
            $this->addedJson = true;
        }
        mkdir($this->instanceDir().'/contao/dca', 0755, true);
        copy(\dirname(__DIR__).'/live/hf-dca-tl_news.php', $this->instanceDir().'/contao/dca/tl_news.php');
        $this->clearCache();
    }

    private function configure(): void
    {
        $file = $this->instanceDir().'/config/config.yaml';
        $original = (string) file_get_contents($file);
        $this->assertStringNotContainsString('hidden_file_fields', $original, 'The instance configuration must start without hidden_file_fields.');
        $text = (string) preg_replace('/^parameters:\n/m', "parameters:\n    agent_bridge.hidden_file_fields: { tl_news: [acliHiddenPhoto, acliTextPhoto, acliWidgetPhoto, acliGonePhoto] }\n", $original, 1, $count);
        $this->assertSame(1, $count, 'config/config.yaml needs a parameters section');
        $this->config = $original;
        file_put_contents($file, $text);
        $this->clearCache();
    }

    private function contao57(): bool
    {
        return null !== $this->sqlValue("SHOW COLUMNS FROM tl_content LIKE 'jsonData'");
    }

    private function clearCache(): void
    {
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    /**
     * Zahl der Verweise, die file:delete im Probelauf meldet (0 = frei).
     */
    private function references(string $file): int
    {
        [$exit, $json] = $this->console(['agent:file:delete', $file, '--dry-run', '--operator=it-admin']);

        if (0 === $exit) {
            return 0;
        }

        $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame(1, preg_match('/used by (\d+) reference/', $json['error'], $match), $json['error']);

        return (int) $match[1];
    }

    private function photo(string $id): string|null
    {
        $value = $this->sqlValue("SELECT HEX(acliHiddenPhoto) FROM tl_news WHERE id = $id");

        return 'NULL' === $value ? null : $value;
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, json_encode($json));

        return $json;
    }
}
