<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * M8a: file:list, file:get, file:usages, Datei-Verweise in record:create/update und der UUID-Filter von record:list.
 * Voraussetzung (Testvorbereitung): öffentlicher Ordner files/acli-test mit Unterordner g und test.png, in DBAFS
 * übernommen, als Filemount der Gruppe „Editors“ (it-editor). Eigene Datensätze werden danach gelöscht.
 */
class FilesReadTest extends IntegrationTestCase
{
    private const IMAGE = 'files/acli-test/g/test.png';
    private const FOLDER = 'files/acli-test/g';

    /** @var list<int> */
    private array $created = [];

    /** @var list<string> SQL, der Fixtures dieses Tests zurücksetzt */
    private array $restore = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $id) {
            $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        }

        foreach (array_reverse($this->restore) as $query) {
            $this->sql($query);
        }

        parent::tearDown();
    }

    private function uuidOf(string $path): string
    {
        $hex = $this->sqlValue("SELECT LOWER(HEX(uuid)) FROM tl_files WHERE path = '$path'");
        $this->assertNotNull($hex, "$path must exist in tl_files (Testvorbereitung)");

        return preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $hex);
    }

    /**
     * SQL-Ausdruck für ein serialisiertes Filemount-Array mit einer UUID.
     */
    private function mountValue(string $uuid): string
    {
        return "CONCAT('a:1:{i:0;s:16:\"', UNHEX('".str_replace('-', '', $uuid)."'), '\";}')";
    }

    private function article(): string
    {
        return (string) $this->sqlValue("SELECT a.id FROM tl_article a JOIN tl_page p ON p.id = a.pid WHERE p.type = 'regular' ORDER BY a.id LIMIT 1");
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createElement(array $payload): int
    {
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], $payload);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = $json['id'];

        return $json['id'];
    }

    public function testListDeepFindsDemoImages(): void
    {
        [$exit, $json] = $this->console(['agent:file:list', 'files/contaodemo/media', '--deep', '--ext=jpg', '--type=file', '--limit=1000']);
        $this->assertSame(0, $exit, json_encode($json));
        $expected = array_column($this->sql("SELECT path FROM tl_files WHERE path LIKE 'files/contaodemo/media/%' AND extension = 'jpg' AND type = 'file' ORDER BY path"), 0);
        $this->assertNotEmpty($expected);
        $this->assertSame($expected, array_column($json['entries'], 'path'));
        $this->assertContains('files/contaodemo/media/demo-images/contao-on-blue.jpg', $expected);
        $this->assertSame($this->uuidOf('files/contaodemo/media/demo-images/contao-on-blue.jpg'), $json['entries'][array_search('files/contaodemo/media/demo-images/contao-on-blue.jpg', $expected, true)]['uuid']);

        // Ohne --deep nur die direkten Kinder; Name, Typ und Limit.
        [, $json] = $this->console(['agent:file:list', 'files/acli-test']);
        $this->assertSame(['files/acli-test/g'], array_column($json['entries'], 'path'));
        [, $json] = $this->console(['agent:file:list', 'files/acli-test', '--deep', '--name=TEST']);
        $this->assertSame([self::IMAGE], array_column($json['entries'], 'path'));
        [, $json] = $this->console(['agent:file:list', 'files/acli-test', '--deep', '--limit=1']);
        $this->assertSame([1, true], [$json['count'], $json['more']]);
        [, $json] = $this->console(['agent:file:list', 'files/acli-test/', '--deep', '--type=folder']);
        $this->assertSame([self::FOLDER], array_column($json['entries'], 'path'));

        [$exit, $json] = $this->console(['agent:file:list', 'files/acli-test/nicht-da']);
        $this->assertSame([2, 'not_found'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:list', self::IMAGE]);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:list', 'files/acli-test', '--ext=.jpg']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
    }

    public function testGetMatchesSql(): void
    {
        $uuid = $this->uuidOf(self::IMAGE);
        [$exit, $byPath] = $this->console(['agent:file:get', self::IMAGE]);
        $this->assertSame(0, $exit, json_encode($byPath));
        $this->assertSame($uuid, $byPath['uuid']);
        $this->assertSame(['file', 'png', 8, 8, 'image/png', true, '/'.self::IMAGE], [$byPath['type'], $byPath['ext'], $byPath['width'], $byPath['height'], $byPath['mime'], $byPath['public'], $byPath['url']]);
        $this->assertSame($this->sqlValue("SELECT hash FROM tl_files WHERE path = '".self::IMAGE."'"), $byPath['hash']);

        // UUID in beliebiger Schreibweise liefert dieselbe Datei.
        [$exit, $byUuid] = $this->console(['agent:file:get', strtoupper($uuid)]);
        $this->assertSame(0, $exit, json_encode($byUuid));
        $this->assertSame($byPath, $byUuid);

        // Metadaten je Sprache und Ordner.
        [, $json] = $this->console(['agent:file:get', 'files/contaodemo/media/documents/contao_fanpage_logo.pdf']);
        $this->assertSame('Contao fanpage logo', $json['meta']['en']['title']);
        [, $json] = $this->console(['agent:file:get', 'files/acli-test/g/']);
        $this->assertSame(['folder', null, null, true], [$json['type'], $json['size'], $json['width'], $json['public']]);

        [$exit, $json] = $this->console(['agent:file:get', 'files/acli-test/nicht-da.png']);
        $this->assertSame([2, 'not_found'], [$exit, $json['code']]);
        // Gültige Form, aber keine UUID von Contao (Version 4) und eine unbekannte Version-1-UUID.
        [$exit, $json] = $this->console(['agent:file:get', '11111111-1111-4111-8111-111111111111']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:get', '92fff714-beaf-11f1-9b93-419654fc02ff']);
        $this->assertSame([2, 'not_found'], [$exit, $json['code']]);
    }

    public function testUsagesMatchSqlProbeAndFindGalleryIndirectly(): void
    {
        // Gegenprobe per SQL für das Bild aus Element 160 (5.3: 160, 289, 378).
        $path = (string) $this->sqlValue("SELECT f.path FROM tl_content c JOIN tl_files f ON f.uuid = c.singleSRC WHERE c.id = 160");
        $hex = $this->sqlValue("SELECT HEX(uuid) FROM tl_files WHERE path = '$path'");
        $expected = $this->sql("SELECT 'singleSRC', id FROM tl_content WHERE singleSRC = UNHEX('$hex') UNION ALL SELECT 'posterSRC', id FROM tl_content WHERE posterSRC = UNHEX('$hex') UNION ALL SELECT 'multiSRC', id FROM tl_content WHERE LOCATE(UNHEX('$hex'), multiSRC) > 0 UNION ALL SELECT 'playerSRC', id FROM tl_content WHERE LOCATE(UNHEX('$hex'), playerSRC) > 0 ORDER BY 2, 1");
        $this->assertContains(['singleSRC', '160'], $expected);

        [$exit, $json] = $this->console(['agent:file:usages', $path]);
        $this->assertSame(0, $exit, json_encode($json));
        $direct = array_values(array_filter($json['usages'], static fn (array $u): bool => 'direct' === $u['via'] && 'tl_content' === $u['table']));
        $found = array_map(static fn (array $u): array => [$u['field'], (string) $u['id']], $direct);
        usort($found, static fn (array $a, array $b): int => [(int) $a[1], $a[0]] <=> [(int) $b[1], $b[0]]);
        $this->assertSame($expected, $found);

        // Galerie auf den Ordner g (Pfad statt UUID): das Bild darin wird indirekt verwendet, der Ordner direkt.
        $gallery = $this->createElement(['type' => 'gallery', 'multiSRC' => [self::FOLDER], 'size' => ['100', '100', 'crop']]);
        [, $record] = $this->console(['agent:record:get', 'tl_content', (string) $gallery]);
        $this->assertSame([$this->uuidOf(self::FOLDER)], $record['record']['multiSRC']);

        [, $json] = $this->console(['agent:file:usages', self::IMAGE]);
        $this->assertContains(['table' => 'tl_content', 'id' => $gallery, 'field' => 'multiSRC', 'via' => 'indirect', 'file' => self::FOLDER], $json['usages']);
        [, $json] = $this->console(['agent:file:usages', self::FOLDER]);
        $this->assertContains(['table' => 'tl_content', 'id' => $gallery, 'field' => 'multiSRC', 'via' => 'direct', 'file' => self::FOLDER], $json['usages']);
        // Auch UUID als Eingabe, und der Ordner mit dem Filemount der Gruppe (tl_user_group.filemounts).
        [, $byUuid] = $this->console(['agent:file:usages', $this->uuidOf(self::FOLDER)]);
        $this->assertSame($json, $byUuid);

        // Freitext getrennt als Hinweis (Insert-Tag mit Pfad), nicht als Verwendung.
        $text = $this->createElement(['type' => 'text', 'text' => '<p>{{image::'.self::IMAGE.'?width=40}}</p>']);
        [, $json] = $this->console(['agent:file:usages', self::IMAGE]);
        $this->assertContains(['table' => 'tl_content', 'id' => $text, 'field' => 'text', 'match' => 'path', 'file' => self::IMAGE], $json['hints']);
        $this->assertNotContains($text, array_column($json['usages'], 'id'));
    }

    public function testRecordFilesAcceptPathAndUuidAndRejectUnknown(): void
    {
        $uuid = $this->uuidOf(self::IMAGE);
        $id = $this->createElement(['type' => 'image', 'singleSRC' => self::IMAGE, 'size' => ['100', '100', 'crop']]);
        $this->assertSame(strtoupper(str_replace('-', '', $uuid)), $this->sqlValue("SELECT HEX(singleSRC) FROM tl_content WHERE id = $id"));

        // UUID-Filter: record:list --where=singleSRC=<uuid> trifft (bisher 0 Treffer).
        [$exit, $json] = $this->console(['agent:record:list', 'tl_content', '--where=singleSRC='.$uuid, '--limit=1000']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$id], array_column($json['rows'], 'id'));
        [, $json] = $this->console(['agent:record:list', 'tl_content', '--where=singleSRC='.strtoupper($uuid)]);
        $this->assertSame(1, $json['count']);

        // Update auf eine andere Datei per Pfad, zurück per UUID.
        $other = 'files/contaodemo/media/demo-images/contao-on-blue.jpg';
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['singleSRC' => $other]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($this->uuidOf($other), $json['values']['singleSRC']);
        $this->assertSame(strtoupper(str_replace('-', '', $this->uuidOf($other))), $this->sqlValue("SELECT HEX(singleSRC) FROM tl_content WHERE id = $id"));
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['singleSRC' => $uuid]);
        $this->assertSame(0, $exit, json_encode($json));

        // Ungültig oder unbekannt: Exit 2 mit Feldname, nichts gespeichert.
        $before = $this->sqlValue("SELECT HEX(singleSRC) FROM tl_content WHERE id = $id");

        foreach (['files/acli-test/nicht-da.png', 'kein-pfad.png', '92fff714-beaf-11f1-9b93-419654fc02ff', '11111111-1111-4111-8111-111111111111', 'files/../public/x.png', '/etc/passwd', ['files/acli-test/nicht-da.png']] as $value) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['singleSRC' => $value]);
            $this->assertSame([2, 'invalid_input', ['singleSRC']], [$exit, $json['code'] ?? null, array_keys($json['fields'] ?? [])], json_encode($value).' '.json_encode($json));
            $this->assertSame($before, $this->sqlValue("SELECT HEX(singleSRC) FROM tl_content WHERE id = $id"));
        }

        // Listenfeld: unbekannte Datei lehnt das ganze Feld ab, auch beim Anlegen (kein Datensatz entsteht).
        $count = $this->sqlValue('SELECT COUNT(*) FROM tl_content');
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], ['type' => 'gallery', 'multiSRC' => [self::IMAGE, 'files/acli-test/nicht-da.png'], 'size' => ['100', '100', 'crop']]);
        $this->assertSame([2, ['multiSRC']], [$exit, array_keys($json['fields'])], json_encode($json));
        $this->assertSame($count, $this->sqlValue('SELECT COUNT(*) FROM tl_content'));
    }

    public function testPathsOutsideFilesAreRejected(): void
    {
        foreach (['files/../public/x', 'filesX/a', 'files-x/a', 'public/x', '/etc/x', 'files//a', 'files/./a', 'Files/a'] as $path) {
            foreach (['agent:file:get', 'agent:file:list', 'agent:file:usages'] as $command) {
                [$exit, $json] = $this->console([$command, $path]);
                $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], "$command $path: ".json_encode($json));
            }
        }

        // Auch mit Operator, und der Mount-Pfad mit „..“ aus dem Mount heraus.
        [$exit, $json] = $this->console(['agent:file:get', 'files/acli-test/../contaodemo', '--operator=it-editor']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
    }

    public function testRights(): void
    {
        // Ohne Modul „files“.
        [$exit, $json] = $this->console(['agent:file:get', self::IMAGE, '--operator=it-norights']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:get', self::IMAGE, '--operator=unbekannt']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);

        // Redakteur: im Mount (samt Unterordnern) ja, außerhalb nein; auch nicht über die UUID oder files/ selbst.
        foreach ([['agent:file:get', self::IMAGE], ['agent:file:list', 'files/acli-test', '--deep'], ['agent:file:usages', self::IMAGE]] as $command) {
            [$exit, $json] = $this->console([...$command, '--operator=it-editor']);
            $this->assertSame(0, $exit, json_encode($json));
        }

        $outside = 'files/contaodemo/media/demo-images/contao-on-blue.jpg';

        foreach ([['agent:file:get', $outside], ['agent:file:get', $this->uuidOf($outside)], ['agent:file:list', 'files/contaodemo'], ['agent:file:list', 'files'], ['agent:file:usages', $outside]] as $command) {
            [$exit, $json] = $this->console([...$command, '--operator=it-editor']);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($command).' '.json_encode($json));
        }

        // Admin-Operator darf alles.
        [$exit] = $this->console(['agent:file:get', $outside, '--operator=it-admin']);
        $this->assertSame(0, $exit);

        // Verweise aus tl_user_group (Filemount) sieht der Redakteur nur als Anzahl, der Admin im Detail.
        $mine = ['table' => 'tl_user_group', 'id' => 1, 'field' => 'filemounts', 'via' => 'indirect', 'file' => 'files/acli-test'];
        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-editor']);
        $this->assertNotContains($mine, $json['usages']);
        $this->assertSame(1, $json['counts']['tl_user_group'] ?? null, json_encode($json));
        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-admin']);
        $this->assertContains($mine, $json['usages']);
        $this->assertArrayNotHasKey('tl_user_group', $json['counts']);

        // Verweise aus Tabellen mit Modulrecht (Artikel: tl_content) sieht er im Detail.
        $gallery = $this->createElement(['type' => 'gallery', 'multiSRC' => [self::FOLDER], 'size' => ['100', '100', 'crop']]);
        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-editor']);
        $this->assertContains(['table' => 'tl_content', 'id' => $gallery, 'field' => 'multiSRC', 'via' => 'indirect', 'file' => self::FOLDER], $json['usages']);
    }

    public function testUsagesOfFolderReportDescendantAndShieldUserAndForeignModules(): void
    {
        $image = $this->createElement(['type' => 'image', 'singleSRC' => self::IMAGE, 'size' => ['100', '100', 'crop']]);

        // Ordnerabfrage meldet die tatsächliche Verwendung eines Nachfahrens (direkt, mit dessen Pfad).
        foreach ([self::FOLDER, 'files/acli-test'] as $folder) {
            [, $json] = $this->console(['agent:file:usages', $folder]);
            $this->assertContains(['table' => 'tl_content', 'id' => $image, 'field' => 'singleSRC', 'via' => 'direct', 'file' => self::IMAGE], $json['usages'], $folder);
        }

        // Verweis aus tl_user (Filemount eines Benutzers; Modul „login“ steht jedem offen): Redakteur nur Anzahl.
        // Andere Testbenutzer (agent-f2, Mount files/acli-test) zählen schon vorher mit.
        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-editor']);
        $baseline = $json['counts']['tl_user'] ?? 0;
        $original = $this->sqlValue("SELECT IFNULL(HEX(filemounts), 'NULL') FROM tl_user WHERE username = 'agent-norights'");
        $this->restore[] = "UPDATE tl_user SET filemounts = ".('NULL' === $original ? 'NULL' : "UNHEX('$original')")." WHERE username = 'agent-norights'";
        $this->sql('UPDATE tl_user SET filemounts = '.$this->mountValue($this->uuidOf(self::FOLDER))." WHERE username = 'agent-norights'");
        $userId = (int) $this->sqlValue("SELECT id FROM tl_user WHERE username = 'agent-norights'");
        $mine = ['table' => 'tl_user', 'id' => $userId, 'field' => 'filemounts', 'via' => 'indirect', 'file' => self::FOLDER];

        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-admin']);
        $this->assertContains($mine, $json['usages']);
        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-editor']);
        $this->assertNotContains('tl_user', array_column($json['usages'], 'table'));
        $this->assertSame($baseline + 1, $json['counts']['tl_user'] ?? null, json_encode($json));

        // tl_content unter News: sichtbar mit Modul „news“, sonst nur gezählt (Gruppe über den Namen ermittelt).
        $archive = (string) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$archive, '--ptable=tl_news', '--operator=it-admin'], ['type' => 'image', 'singleSRC' => self::IMAGE, 'size' => ['100', '100', 'crop']]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = $news = $json['id'];
        $inNews = ['table' => 'tl_content', 'id' => $news, 'field' => 'singleSRC', 'via' => 'direct', 'file' => self::IMAGE];

        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-editor']);
        $this->assertContains($inNews, $json['usages']);
        $this->assertContains(['table' => 'tl_content', 'id' => $image, 'field' => 'singleSRC', 'via' => 'direct', 'file' => self::IMAGE], $json['usages']);

        // Module stehen in der Gruppe und (inherit=extend) im Benutzer h.lewis; beide ohne „news“, danach zurück.
        foreach (['tl_user_group' => "name = 'Editors'", 'tl_user' => "username = 'h.lewis'"] as $table => $where) {
            $this->restore[] = "UPDATE $table SET modules = UNHEX('".$this->sqlValue("SELECT HEX(modules) FROM $table WHERE $where")."') WHERE $where";
            $this->sql("UPDATE $table SET modules = '".serialize(['page', 'article', 'files'])."' WHERE $where");
        }

        [, $json] = $this->console(['agent:file:usages', self::IMAGE, '--operator=it-editor']);
        $this->assertNotContains($inNews, $json['usages']);
        $this->assertContains(['table' => 'tl_content', 'id' => $image, 'field' => 'singleSRC', 'via' => 'direct', 'file' => self::IMAGE], $json['usages'], 'Article elements stay visible');
        $this->assertSame(1, $json['counts']['tl_content'] ?? null, json_encode($json));
    }

    public function testListValuesMustBeTextAndMountsAreCaseSensitive(): void
    {
        foreach ([false, 42, ['a' => self::IMAGE], [[self::IMAGE]], true] as $value) {
            [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], ['type' => 'gallery', 'multiSRC' => $value, 'size' => ['100', '100', 'crop']]);
            $this->assertSame([2, 'invalid_input', ['multiSRC']], [$exit, $json['code'] ?? null, array_keys($json['fields'] ?? [])], json_encode($value).' '.json_encode($json));
        }

        // Der Mount files/acli-test gilt nur in dieser Schreibweise (der Voter selbst vergleicht ohne Beachtung).
        [$exit, $json] = $this->console(['agent:file:get', 'files/ACLI-TEST/g/test.png', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:list', 'files/ACLI-TEST', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    public function testStoredPathsAreCheckedAgainForUuidAndLists(): void
    {
        // Ein in DBAFS eingetragener Ordner, der inzwischen ein Symlink nach außen ist.
        $link = 'files/acli-test/linkx';
        $this->exec(['ddev', 'exec', 'ln -s /tmp '.$link], null, $exit);
        $this->assertSame(0, $exit);
        $this->restore[] = "DELETE FROM tl_files WHERE path = '$link'";
        $this->sql("INSERT INTO tl_files (pid, tstamp, uuid, type, path, extension, hash, name) VALUES ((SELECT f.uuid FROM tl_files f WHERE f.path = 'files/acli-test'), UNIX_TIMESTAMP(), UNHEX(REPLACE(UUID(), '-', '')), 'folder', '$link', '', '', 'linkx')");

        try {
            $uuid = $this->uuidOf($link);
            [$exit, $json] = $this->console(['agent:file:get', $link]);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
            [$exit, $json] = $this->console(['agent:file:get', $uuid]);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], 'UUID route needs the path check too');
            [$exit, $json] = $this->console(['agent:file:usages', $uuid]);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);

            // Auch der Schreibweg nimmt die UUID nicht an (Download-Element würde sonst das Link-Ziel ausliefern).
            [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], ['type' => 'downloads', 'multiSRC' => [$uuid]]);
            $this->assertSame([2, 'invalid_input', ['multiSRC']], [$exit, $json['code'] ?? null, array_keys($json['fields'] ?? [])], json_encode($json));

            // In der Liste erscheint der Eintrag, ohne dass das Dateisystem des Link-Ziels gelesen wird.
            [$exit, $json] = $this->console(['agent:file:list', 'files/acli-test']);
            $this->assertSame(0, $exit, json_encode($json));
            $entry = array_values(array_filter($json['entries'], static fn (array $e): bool => $e['path'] === $link))[0];
            $this->assertSame([null], [$entry['size']]);
        } finally {
            $this->exec(['ddev', 'exec', 'rm -f '.$link], null, $exit);
        }
    }
}
