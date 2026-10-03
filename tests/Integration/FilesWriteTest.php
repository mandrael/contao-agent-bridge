<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * M8b: file:mkdir, file:meta, file:move, file:delete über DC_Folder. Nachweise unabhängig: SQL, Platte (ddev exec),
 * HTTP mit Contao-Cache. Jeder Test arbeitet in einem eigenen Ordner unter files/acli-test (öffentlich, Mount der
 * Gruppe „Editors“) und räumt Ordner, Zeilen und Elemente selbst auf; files/acli-test bleibt bei .public und g/test.png.
 * Testbilder sind Kopien von g/test.png, per contao:filesync übernommen (kein Upload, keine Bildkompression).
 */
class FilesWriteTest extends IntegrationTestCase
{
    private const BASE = 'files/acli-test';
    private const SAMPLE = 'files/acli-test/g/test.png';
    private const PAGE = 'content-elements.html';

    private string $w;

    private string $marker;

    /** @var list<int> */
    private array $elements = [];

    /** @var list<string> Ordner, die tearDown von Platte und aus tl_files entfernt */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = 'acli-'.bin2hex(random_bytes(4));
        $this->w = self::BASE.'/'.$this->marker;
        $this->cleanup[] = $this->w;

        [$exit, $json] = $this->console(['agent:file:mkdir', $this->w, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->elements) as $id) {
            $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        }

        foreach ($this->cleanup as $path) {
            $this->shell('rm -rf '.escapeshellarg($path).' '.escapeshellarg('public/'.$path));
            $like = addcslashes($path, '%_\\').'/%';
            $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid IN (SELECT id FROM tl_files WHERE path = '$path' OR path LIKE '$like')");
            $this->sql("DELETE FROM tl_files WHERE path = '$path' OR path LIKE '$like'");
        }

        // Contao lässt Versionen gelöschter Dateien stehen (wie im Backend); die Ausgangsstände haben keine.
        $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid NOT IN (SELECT id FROM tl_files)");

        $this->assertSame(['.public', 'g'], array_values(array_filter(explode("\n", $this->shell('ls -A '.self::BASE))))); // Ausgangsstand
        parent::tearDown();
    }

    public function testMkdirCreatesNestedAndPublicFolders(): void
    {
        // Verschachtelt in einem Schritt; Unterordner eines öffentlichen Ordners sind öffentlich.
        $nested = $this->w.'/a/b';
        [$exit, $json] = $this->console(['agent:file:mkdir', $nested, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$nested, true, true], [$json['path'], $json['public'], $json['created']]);
        $this->assertSame([$this->w.'/a', $nested], array_column($this->sql("SELECT path FROM tl_files WHERE path LIKE '$this->w/%' AND type = 'folder' ORDER BY path"), 0));
        $this->assertSame($this->uuidOf($nested), $json['uuid']);
        $this->assertTrue($this->exists($nested));
        $this->assertSame('a', trim($this->shell('ls -A '.$this->w)), 'No __new__ left behind');
        // Öffentlich durch den Elternordner (nicht durch eine eigene .public): URL einer Datei darin liefert 200.
        $this->assertFalse($this->exists($nested.'/.public'));
        $this->file($nested.'/n.png');
        $this->assertSame(200, $this->httpStatus('/'.$nested.'/n.png'));

        // Neuer Ordner direkt unter files/: nur mit --public öffentlich (.public, Symlink, URL 200).
        $protected = 'files/'.$this->marker.'-p';
        $public = 'files/'.$this->marker.'-o';
        array_push($this->cleanup, $protected, $public);

        [$exit, $json] = $this->console(['agent:file:mkdir', $protected, '--operator=it-admin']);
        $this->assertSame([0, false], [$exit, $json['public']], json_encode($json));
        [$exit, $json] = $this->console(['agent:file:mkdir', $public, '--public', '--operator=it-admin']);
        $this->assertSame([0, true, '/'.$public], [$exit, $json['public'], $json['url']], json_encode($json));

        $this->assertTrue($this->exists($public.'/.public'));
        $this->assertFalse($this->exists($protected.'/.public'));
        $this->assertTrue($this->isLink('public/'.$public));
        $this->assertFalse($this->isLink('public/'.$protected));
        $this->file($public.'/x.png');
        $this->file($protected.'/x.png');
        $this->assertSame(200, $this->httpStatus('/'.$public.'/x.png'));
        $this->assertSame(404, $this->httpStatus('/'.$protected.'/x.png'));

        // Vorhandenes Ziel, ungültige Namen.
        [$exit, $json] = $this->console(['agent:file:mkdir', $nested, '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']]);

        foreach ([$this->w.'/.x', $this->w.'/x.', $this->w.'/a"b'] as $path) {
            [$exit, $json] = $this->console(['agent:file:mkdir', $path, '--operator=it-admin']);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], $path);
        }

        // Probelauf legt nichts an.
        [$exit, $json] = $this->console(['agent:file:mkdir', $this->w.'/dry', '--dry-run', '--operator=it-admin']);
        $this->assertSame([0, true, false], [$exit, $json['dry_run'], $json['created']], json_encode($json));
        $this->assertFalse($this->exists($this->w.'/dry'));

        // Redakteur: im Mount ja, außerhalb nein (auch im Probelauf).
        [$exit, $json] = $this->console(['agent:file:mkdir', $this->w.'/ed', '--operator=it-editor']);
        $this->assertSame(0, $exit, json_encode($json));
        [$exit, $json] = $this->console(['agent:file:mkdir', 'files/contaodemo/'.$this->marker, '--dry-run', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
    }

    public function testPathsOutsideFilesNeverReachTheDisk(): void
    {
        $before = $this->shell('ls -A public files');

        foreach (['public/'.$this->marker, 'files/../public/'.$this->marker, 'filesX/'.$this->marker, 'files-x/'.$this->marker, '/etc/'.$this->marker, 'files//'.$this->marker] as $path) {
            [$exit, $json] = $this->console(['agent:file:mkdir', $path, '--operator=it-admin']);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], $path);
            [$exit, $json] = $this->console(['agent:file:move', $this->w, $path, '--operator=it-admin']);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], $path);
        }

        $this->assertSame($before, $this->shell('ls -A public files'), 'Nothing (no __new__) appears outside files/');
        $this->assertSame('', trim($this->shell('find public files -maxdepth 1 -name __new__')));
    }

    public function testMkdirNeedsUploadRightInContao57(): void
    {
        [$exit, $json] = $this->console(['agent:file:mkdir', $this->w.'/f2', '--operator=it-f2']);

        // Ein fehlendes Etikett wäre auch Exit 3; das Kriterium darf daran nicht still vorbeilaufen.
        $this->assertStringNotContainsString('agent_bridge.operators', $json['error'] ?? '', 'Operator it-f2 (agent-f2: f2 ohne f1) must be mapped in config/config.yaml');

        // 5.7 create() verlangt f1 und f2 (closed), 5.3 nur f2.
        if (version_compare($this->contaoVersion(), '5.7', '>=')) {
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
            $this->assertFalse($this->exists($this->w.'/f2'));
            $this->assertFalse($this->exists($this->w.'/__new__'));
        } else {
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertTrue($this->exists($this->w.'/f2'));
        }
    }

    public function testMetaKeepsLanguagesCreatesVersionAndInvalidatesCache(): void
    {
        $image = $this->w.'/m.png';
        $id = $this->file($image);
        $language = $this->rootLanguage();
        $other = 'en' === $language ? 'de' : 'en';

        [$exit, $json] = $this->console(['agent:file:meta', $image, '--operator=it-admin'], ['meta' => [$other => ['alt' => 'other '.$this->marker, 'title' => 'T']]]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->elements[] = $element = $this->imageElement($image);
        $this->warmCache(self::PAGE);
        $versions = (int) $this->sqlValue("SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_files' AND pid = $id");

        // Probelauf: nichts gespeichert, Cache bleibt.
        [$exit, $json] = $this->console(['agent:file:meta', $image, '--dry-run', '--operator=it-admin'], ['meta' => [$language => ['alt' => 'dry']]]);
        $this->assertSame([0, true, 'dry'], [$exit, $json['dry_run'], $json['meta'][$language]['alt'] ?? null], json_encode($json));
        $this->assertStringNotContainsString('dry', (string) $this->sqlValue("SELECT meta FROM tl_files WHERE id = $id"));
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0]);

        [, $get] = $this->console(['agent:file:get', $image]);
        [$exit, $json] = $this->console(['agent:file:meta', $image, '--if-match='.$get['fingerprint'], '--operator=it-admin'], ['meta' => [$language => ['alt' => 'alt '.$this->marker]]]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['meta'], $json['changed']);

        // Andere Sprache unverändert, neue Version, Seite neu gerendert mit neuem alt.
        $meta = unserialize((string) $this->sqlValue("SELECT meta FROM tl_files WHERE id = $id"));
        $this->assertSame(['alt' => 'other '.$this->marker, 'title' => 'T'], $meta[$other]);
        $this->assertSame('alt '.$this->marker, $meta[$language]['alt']);
        $this->assertSame($versions + 1, (int) $this->sqlValue("SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_files' AND pid = $id"));
        $this->assertSame($json['version'], (int) $this->sqlValue("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_files' AND pid = $id"));
        [$headers, $body] = $this->http(self::PAGE);
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers, 'Element '.$element.' must be re-rendered');
        $this->assertStringContainsString('alt="alt '.$this->marker.'"', $body);
        $this->assertLogged('it-admin', 'updated metadata of "'.$image.'"');

        // Veralteter Fingerabdruck, ungültige Lizenz, unbekanntes Feld, Ordner: nichts gespeichert.
        $stored = $this->sqlValue("SELECT HEX(meta) FROM tl_files WHERE id = $id");

        foreach ([
            [['meta' => [$language => ['alt' => 'x']]], ['--if-match='.$get['fingerprint']], 4],
            [['meta' => [$language => ['license' => 'no-url']]], [], 2],
            [['meta' => [$language => ['alt' => 'x', 'foo' => 'y']]], [], 2],
            [['name' => 'x'], [], 2],
            [['meta' => ['de' => 'x']], [], 2],
        ] as [$payload, $options, $code]) {
            [$exit, $json] = $this->console(['agent:file:meta', $image, ...$options, '--operator=it-admin'], $payload);
            $this->assertSame($code, $exit, json_encode($payload).' '.json_encode($json));
        }

        [$exit] = $this->console(['agent:file:meta', $this->w, '--operator=it-admin'], ['meta' => [$language => ['alt' => 'x']]]);
        $this->assertSame(2, $exit);
        $this->assertSame($stored, $this->sqlValue("SELECT HEX(meta) FROM tl_files WHERE id = $id"));
        $this->assertTrue($this->exists(self::BASE.'/.public'), 'A folder stays public');

        // Sprache entfernen mit null; Redakteur darf im Mount.
        [$exit, $json] = $this->console(['agent:file:meta', $image, '--operator=it-editor'], ['meta' => [$other => null]]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$language], array_keys(unserialize((string) $this->sqlValue("SELECT meta FROM tl_files WHERE id = $id"))));
    }

    public function testMoveKeepsUuidUpdatesUrlsAndCache(): void
    {
        $source = $this->w.'/mv.png';
        $this->file($source);
        $uuid = $this->uuidOf($source);
        $this->elements[] = $this->imageElement($source);
        $this->warmCache(self::PAGE);
        $this->assertSame(200, $this->httpStatus('/'.$source));

        // Verschieben und Umbenennen in einem Befehl (cut, dann name).
        $target = $this->w.'/sub/mv2.png';
        $this->console(['agent:file:mkdir', $this->w.'/sub', '--operator=it-admin']);
        [$exit, $json] = $this->console(['agent:file:move', $source, $target, '--dry-run', '--operator=it-admin']);
        $this->assertSame([0, false], [$exit, $json['moved']], json_encode($json));
        $this->assertTrue($this->exists($source));

        [$exit, $json] = $this->console(['agent:file:move', $source, $target, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$target, $uuid], [$json['path'], $json['uuid']]);
        $this->assertSame($uuid, $this->uuidOf($target));
        $this->assertNull($this->sqlValue("SELECT id FROM tl_files WHERE path = '$source'"));
        $this->assertSame(404, $this->httpStatus('/'.$source));
        $this->assertSame(200, $this->httpStatus('/'.$target));

        [$headers, $body] = $this->http(self::PAGE);
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers);
        $this->assertStringContainsString('mv2', $body);
        $this->assertStringNotContainsString($source, $body);
        $this->assertLogged('it-admin', 'moved "'.$source.'" to "'.$target.'"');

        // Nur umbenennen (per UUID), Endung bleibt Pflicht.
        [$exit, $json] = $this->console(['agent:file:move', $uuid, $this->w.'/sub/mv3.png', '--operator=it-admin']);
        $this->assertSame([0, $uuid], [$exit, $json['uuid'] ?? null], json_encode($json));
        [$exit, $json] = $this->console(['agent:file:move', $uuid, $this->w.'/sub/mv3.jpg', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);

        // Ziel vorhanden, Ziel in sich selbst.
        $this->file($this->w.'/taken.png');
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/taken.png', $this->w.'/sub/mv3.png', '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/sub', $this->w.'/sub/inner', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);

        // In einen .nosync-Ordner: verweigert, UUID bleibt.
        $this->console(['agent:file:mkdir', $this->w.'/ns', '--operator=it-admin']);
        $this->shell('touch '.$this->w.'/ns/.nosync');
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/taken.png', $this->w.'/ns/taken.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));
        $this->assertNotNull($this->uuidOf($this->w.'/taken.png'));
        $this->assertTrue($this->exists($this->w.'/taken.png'));

        // Mount-Wurzel nie Quelle.
        [$exit, $json] = $this->console(['agent:file:move', self::BASE, 'files/'.$this->marker.'-root', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        $this->assertTrue($this->exists(self::BASE));
    }

    public function testRenamingPublicFolderKeepsItPublic(): void
    {
        $folder = 'files/'.$this->marker.'-o';
        $renamed = 'files/'.$this->marker.'-r';
        array_push($this->cleanup, $folder, $renamed);
        $this->console(['agent:file:mkdir', $folder, '--public', '--operator=it-admin']);
        $this->file($folder.'/x.png');
        $uuid = $this->uuidOf($folder);

        [$exit, $json] = $this->console(['agent:file:move', $folder, $renamed, '--operator=it-admin']);
        $this->assertSame([0, true, $uuid], [$exit, $json['public'] ?? null, $json['uuid'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($renamed.'/.public'));
        $this->assertTrue($this->isLink('public/'.$renamed));
        $this->assertFalse($this->isLink('public/'.$folder));
        $this->assertSame(200, $this->httpStatus('/'.$renamed.'/x.png'));
        $this->assertSame(404, $this->httpStatus('/'.$folder.'/x.png'));
        $this->assertNotNull($this->uuidOf($renamed.'/x.png'));
    }

    public function testDeleteRespectsUsagesRecursionAndRights(): void
    {
        $used = $this->w.'/d.png';
        $this->file($used);
        $this->elements[] = $this->imageElement($used);
        $this->warmCache(self::PAGE);

        // Verwendet: verweigert, mit --force endgültig weg (Zeile, Datei, URL) und Seite neu gerendert.
        [$exit, $json] = $this->console(['agent:file:delete', $used, '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        $this->assertTrue($this->exists($used));
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0]);

        [$exit, $json] = $this->console(['agent:file:delete', $used, '--force', '--operator=it-admin']);
        $this->assertSame([0, true, 1], [$exit, $json['deleted'], $json['usages']], json_encode($json));
        $this->assertNull($this->sqlValue("SELECT id FROM tl_files WHERE path = '$used'"));
        $this->assertFalse($this->exists($used));
        $this->assertSame(404, $this->httpStatus('/'.$used));
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $this->http(self::PAGE)[0]);
        $this->assertLogged('it-admin', 'deleted "'.$used.'" despite 1 usage(s) (--force)');

        // Galerie auf dem Testordner g: rekursives Löschen verweigert (Fixture bleibt).
        $this->elements[] = $this->gallery(self::BASE.'/g');
        [$exit, $json] = $this->console(['agent:file:delete', self::BASE.'/g', '--recursive', '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        $this->assertTrue($this->exists(self::SAMPLE));

        // Dasselbe mit einem eigenen Galerie-Ordner, dann --force: Ordner samt Inhalt und Zeilen weg.
        $folder = $this->w.'/gal';
        $this->console(['agent:file:mkdir', $folder, '--operator=it-admin']);
        $this->file($folder.'/1.png');
        $this->elements[] = $this->gallery($folder);
        [$exit, $json] = $this->console(['agent:file:delete', $folder, '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], 'Folder with content needs --recursive');
        [$exit, $json] = $this->console(['agent:file:delete', $folder, '--recursive', '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:delete', $folder, '--recursive', '--force', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path LIKE '$folder%'"));
        $this->assertFalse($this->exists($folder));

        // Redakteur: ohne f4 kein rekursives Löschen, im Mount einzeln schon; außerhalb nie (auch im Probelauf).
        $full = $this->w.'/full';
        $this->console(['agent:file:mkdir', $full, '--operator=it-admin']);
        $this->file($full.'/1.png');
        [$exit, $json] = $this->console(['agent:file:delete', $full, '--recursive', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        $this->assertTrue($this->exists($full.'/1.png'));
        [$exit, $json] = $this->console(['agent:file:delete', $full.'/1.png', '--dry-run', '--operator=it-editor']);
        $this->assertSame([0, true, false], [$exit, $json['dry_run'], $json['deleted']], json_encode($json));
        $this->assertTrue($this->exists($full.'/1.png'));
        [$exit, $json] = $this->console(['agent:file:delete', $full.'/1.png', '--operator=it-editor']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertFalse($this->exists($full.'/1.png'));
        [$exit, $json] = $this->console(['agent:file:delete', 'files/contaodemo/media/demo-images/contao-on-blue.jpg', '--dry-run', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        [$exit, $json] = $this->console(['agent:file:delete', self::BASE, '--recursive', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], 'Mount root');
        [$exit, $json] = $this->console(['agent:file:delete', $this->w, '--recursive', '--operator=it-norights']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    public function testCaseOnlyRenameIsRefused(): void
    {
        // Codex CRITICAL 1: Contao benennt über "c.png__" um und überschreibt dort und am Ziel ungeprüft.
        $source = $this->w.'/c.png';
        $this->file($source);
        $uuid = $this->uuidOf($source);

        [$exit, $json] = $this->console(['agent:file:move', $source, $this->w.'/C.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($source));
        $this->assertSame('c.png', trim($this->shell('ls '.$this->w)));
    }

    public function testFolderMoveKeepsEveryDescendantUuid(): void
    {
        // Codex CRITICAL 2: 5.7 erkennt Verschiebungen über Hash und Name; gleiche Dateien gleichen Namens werden
        // dort gelöscht und neu angelegt (neue UUID). Die Bridge lehnt das vorher ab; 5.3 verschiebt nach Pfad.
        $folder = $this->w.'/dup';
        $this->console(['agent:file:mkdir', $folder.'/a', '--operator=it-admin']);
        $this->console(['agent:file:mkdir', $folder.'/b', '--operator=it-admin']);
        $this->file($folder.'/a/x.png');
        $this->file($folder.'/b/x.png');
        $before = $this->subtree($folder);
        $this->assertCount(5, $before);

        [$exit, $json] = $this->console(['agent:file:move', $folder, $this->w.'/dup2', '--operator=it-admin']);

        if (version_compare($this->contaoVersion(), '5.7', '>=')) {
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertSame($before, $this->subtree($folder));
        } else {
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($before, $this->subtree($this->w.'/dup2'));
        }

        // Eindeutiger Inhalt: in beiden Versionen verschoben, jede UUID bleibt.
        $folder = $this->w.'/uniq';
        $this->console(['agent:file:mkdir', $folder.'/a', '--operator=it-admin']);
        $this->file($folder.'/a/x.png');
        $this->file($folder.'/y.png');
        $before = $this->subtree($folder);
        $this->console(['agent:file:mkdir', $this->w.'/sub', '--operator=it-admin']);
        [$exit, $json] = $this->console(['agent:file:move', $folder, $this->w.'/sub/uniq2', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($before, $this->subtree($this->w.'/sub/uniq2'));
    }

    public function testSourceInNosyncFolderIsRefused(): void
    {
        // dsh M1: veraltete Zeile unter .nosync; Contao würde am Ziel eine neue UUID vergeben.
        $folder = $this->w.'/ns';
        $this->console(['agent:file:mkdir', $folder, '--operator=it-admin']);
        $this->file($folder.'/x.png');
        $uuid = $this->uuidOf($folder.'/x.png');
        $this->shell('touch '.$folder.'/.nosync');

        foreach ([['--dry-run'], []] as $options) {
            [$exit, $json] = $this->console(['agent:file:move', $folder.'/x.png', $this->w.'/x.png', ...$options, '--operator=it-admin']);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        }

        [$exit, $json] = $this->console(['agent:file:delete', $folder.'/x.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($folder.'/x.png'));
        $this->assertTrue($this->exists($folder.'/x.png'));
        $this->assertNull($this->uuidOf($this->w.'/x.png'));
    }

    public function testImageInGalleryFolderIsProtected(): void
    {
        // Codex MAJOR 3 / Grok: Galerie auf den Ordner verwendet das Bild indirekt; Filemounts (Behälter) nicht.
        $folder = $this->w.'/gal';
        $this->console(['agent:file:mkdir', $folder, '--operator=it-admin']);
        $this->file($folder.'/1.png');
        $this->elements[] = $this->gallery($folder);
        $this->warmCache(self::PAGE);

        [$exit, $json] = $this->console(['agent:file:delete', $folder.'/1.png', '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($folder.'/1.png'));

        // Indirekte Verwender werden invalidiert (dsh m6): meta am Bild, Galerie-Seite neu gerendert.
        [$exit, $json] = $this->console(['agent:file:meta', $folder.'/1.png', '--operator=it-admin'], ['meta' => [$this->rootLanguage() => ['alt' => 'g '.$this->marker]]]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $this->http(self::PAGE)[0]);

        [$exit, $json] = $this->console(['agent:file:delete', $folder.'/1.png', '--force', '--operator=it-admin']);
        $this->assertSame([0, true], [$exit, $json['deleted'] ?? null], json_encode($json));
        $this->assertFalse($this->exists($folder.'/1.png'));
    }

    public function testHiddenFolderContentNeedsRecursiveRight(): void
    {
        // Codex MAJOR 4: Contaos f4-Prüfung (Finder) übersieht Punktdateien, rrdir() löscht sie.
        $folder = $this->w.'/hid';
        $this->console(['agent:file:mkdir', $folder, '--operator=it-admin']);
        $this->shell('echo x > '.$folder.'/.htaccess');

        [$exit, $json] = $this->console(['agent:file:delete', $folder, '--operator=it-editor']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        [$exit, $json] = $this->console(['agent:file:delete', $folder, '--recursive', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($folder.'/.htaccess'));
    }

    public function testCacheInvalidationIsNotCutOffAfterThousandUsages(): void
    {
        // Codex MAJOR 5: 1000 verwaiste Verweise mit kleinerer ID, das sichtbare Element dahinter.
        $image = $this->w.'/many.png';
        $this->file($image);
        $hex = str_replace('-', '', (string) $this->uuidOf($image));
        $this->sql("INSERT INTO tl_content (pid, ptable, tstamp, type, singleSRC, invisible, cssID) SELECT 0, 'tl_article', 0, 'image', UNHEX('$hex'), 1, '$this->marker' FROM seq_1_to_1000");

        try {
            $this->elements[] = $this->imageElement($image);
            $this->warmCache(self::PAGE);

            [$exit, $json] = $this->console(['agent:file:meta', $image, '--operator=it-admin'], ['meta' => [$this->rootLanguage() => ['alt' => 'm '.$this->marker]]]);
            $this->assertSame(0, $exit, json_encode($json));
            [$headers, $body] = $this->http(self::PAGE);
            $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers);
            $this->assertStringContainsString('alt="m '.$this->marker.'"', $body);
        } finally {
            $this->sql("DELETE FROM tl_content WHERE pid = 0 AND cssID = '$this->marker'");
        }
    }

    public function testMetaMergesUnderRowLock(): void
    {
        // Codex MAJOR 6: Ein anderer Schreiber hält die Zeile gesperrt und setzt title; file:meta setzt nur alt.
        $image = $this->w.'/lock.png';
        $id = $this->file($image);
        $language = $this->rootLanguage();
        $this->console(['agent:file:meta', $image, '--operator=it-admin'], ['meta' => [$language => ['title' => 'v1']]]);
        $v2 = serialize([$language => ['title' => 'v2']]);

        $holder = new \Symfony\Component\Process\Process(['ddev', 'mysql', '-e', "START TRANSACTION; SELECT id FROM tl_files WHERE id = $id FOR UPDATE; DO SLEEP(8); UPDATE tl_files SET meta = '$v2' WHERE id = $id; COMMIT;"], (string) getenv('ACLI_DDEV'), null, null, 60);
        $holder->start();
        usleep(1500000);

        [$exit, $json] = $this->console(['agent:file:meta', $image, '--operator=it-admin'], ['meta' => [$language => ['alt' => 'new']]]);
        $holder->wait();
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(0, $holder->getExitCode(), $holder->getErrorOutput());
        $stored = unserialize((string) $this->sqlValue("SELECT meta FROM tl_files WHERE id = $id"))[$language];
        ksort($stored);
        $this->assertSame(['alt' => 'new', 'title' => 'v2'], $stored);
    }

    public function testMetaNeverTouchesAFolderOnDisk(): void
    {
        // Codex MAJOR 7: veralteter Typ "file" für einen öffentlichen Ordner; Contao würde ihn ohne protected schützen.
        $folder = 'files/'.$this->marker.'-s';
        $this->cleanup[] = $folder;
        $this->console(['agent:file:mkdir', $folder, '--public', '--operator=it-admin']);
        $this->sql("UPDATE tl_files SET type = 'file' WHERE path = '$folder'");

        foreach ([['--dry-run'], []] as $options) {
            [$exit, $json] = $this->console(['agent:file:meta', $folder, ...$options, '--operator=it-admin'], ['meta' => ['en' => ['alt' => 'x']]]);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        }

        $this->assertTrue($this->exists($folder.'/.public'));
        $this->assertTrue($this->isLink('public/'.$folder));
    }

    public function testMoveWithCaseChangeIntoOtherFolderIsRefused(): void
    {
        // Runde 2, Codex CRITICAL / dsh MAJOR 1: nach cut benennt Contao b/x.png über b/x.png__ in b/X.png um.
        $this->console(['agent:file:mkdir', $this->w.'/a', '--operator=it-admin']);
        $this->console(['agent:file:mkdir', $this->w.'/b', '--operator=it-admin']);
        $this->file($this->w.'/a/x.png');
        $this->shell('echo fremd > '.$this->w.'/b/x.png__');

        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/a/x.png', $this->w.'/b/X.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame('fremd', trim($this->shell('cat '.$this->w.'/b/x.png__')));
        $this->assertTrue($this->exists($this->w.'/a/x.png'));

        // Ziel, das sich nur in der Schreibweise von einem vorhandenen Eintrag unterscheidet: Konflikt.
        $this->file($this->w.'/b/y.png');
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/a/x.png', $this->w.'/b/Y.png', '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
    }

    public function testFolderMoveRefusesContentChangedBehindContaosBack(): void
    {
        // Runde 2, Codex MAJOR 2: Inhalt geändert, Änderungszeit erhalten; 5.7 vergäbe am Ziel eine neue UUID.
        $folder = $this->w.'/stale';
        $this->console(['agent:file:mkdir', $folder, '--operator=it-admin']);
        $this->file($folder.'/x.png');
        $before = $this->subtree($folder);
        $this->shell('f='.$folder.'/x.png; m=$(stat -c %Y $f); printf changed > $f; touch -d @$m $f');

        [$exit, $json] = $this->console(['agent:file:move', $folder, $this->w.'/stale2', '--operator=it-admin']);

        if ($this->isContao57()) {
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertSame($before, $this->subtree($folder));
        } else {
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($before, $this->subtree($this->w.'/stale2'));
        }
    }

    public function testFolderMoveRefusesNosyncDescendants(): void
    {
        // Runde 2, Codex MAJOR 3: Nachfahre unter .nosync mit Zeile; 5.7 löschte die Zeile beim Abgleich.
        $folder = $this->w.'/src';
        $this->console(['agent:file:mkdir', $folder.'/ns', '--operator=it-admin']);
        $this->file($folder.'/ns/x.png');
        $uuid = $this->uuidOf($folder.'/ns/x.png');
        $this->shell('touch '.$folder.'/ns/.nosync');

        [$exit, $json] = $this->console(['agent:file:move', $folder, $this->w.'/dst', '--operator=it-admin']);

        if ($this->isContao57()) {
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertSame($uuid, $this->uuidOf($folder.'/ns/x.png'));
        } else {
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($uuid, $this->uuidOf($this->w.'/dst/ns/x.png'));
        }
    }

    public function testOrphanRowsAtTargetAreRefused(): void
    {
        // Runde 2, dsh MAJOR 3: verwaiste Zeile am Ziel mit gleichem Hash und Namen verdrängte in 5.7 die Quell-UUID.
        $this->console(['agent:file:mkdir', $this->w.'/s1/sub', '--operator=it-admin']);
        $this->console(['agent:file:mkdir', $this->w.'/s2', '--operator=it-admin']);
        $this->file($this->w.'/s1/sub/x.png');
        $uuid = $this->uuidOf($this->w.'/s1/sub/x.png');
        $orphan = $this->w.'/s2/sub/x.png';
        $this->sql("INSERT INTO tl_files (pid, tstamp, uuid, type, path, extension, hash, name) SELECT NULL, tstamp, UNHEX(REPLACE(UUID(), '-', '')), type, '$orphan', extension, hash, name FROM tl_files WHERE path = '$this->w/s1/sub/x.png'");

        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/s1/sub', $this->w.'/s2/sub', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($this->w.'/s1/sub/x.png'));
        $this->assertTrue($this->exists($this->w.'/s1/sub/x.png'));

        // Runde 3: Verschieben mit Umbenennen; cut landet zuerst am Zwischenziel s2/sub mit der verwaisten Zeile.
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/s1/sub', $this->w.'/s2/sub2', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($this->w.'/s1/sub/x.png'));
    }

    public function testCaseOnlyFolderChangeAndNewMarkerAreRefused(): void
    {
        // Runde 3, dsh CRITICAL: Files::rename vergleicht volle Pfade; a/x.png → A/x.png ginge über a/x.png__.
        $this->console(['agent:file:mkdir', $this->w.'/a', '--operator=it-admin']);
        $this->console(['agent:file:mkdir', $this->w.'/b', '--operator=it-admin']);
        $this->file($this->w.'/a/x.png');
        $uuid = $this->uuidOf($this->w.'/a/x.png');
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/a/x.png', $this->w.'/A/x.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($this->w.'/a/x.png'));

        // Runde 3, Codex MAJOR: __new__ im Pfad hält DC_Folder für eine Neuanlage (neue UUID).
        $marked = $this->w.'/logo__new__.png';
        $this->file($marked);
        foreach ([[$marked, $this->w.'/logo.png'], [$this->w.'/a/x.png', $this->w.'/b/y__NEW__.png']] as [$from, $to]) {
            [$exit, $json] = $this->console(['agent:file:move', $from, $to, '--operator=it-admin']);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], $from.' '.json_encode($json));
            $this->assertTrue($this->exists($from));
        }
        [$exit, $json] = $this->console(['agent:file:mkdir', $this->w.'/__NEW__', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertFalse($this->exists($this->w.'/__NEW__'));
    }

    public function testStaleTypeIsRefusedForMoveAndDelete(): void
    {
        // Runde 2, dsh MAJOR 2: veralteter Typ beim Umbenennen; ohne protected würde der öffentliche Ordner geschützt.
        $folder = 'files/'.$this->marker.'-t';
        array_push($this->cleanup, $folder, 'files/'.$this->marker.'-u');
        $this->console(['agent:file:mkdir', $folder, '--public', '--operator=it-admin']);
        $this->sql("UPDATE tl_files SET type = 'file' WHERE path = '$folder'");

        [$exit, $json] = $this->console(['agent:file:move', $folder, 'files/'.$this->marker.'-u', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($folder.'/.public'));
        $this->assertTrue($this->isLink('public/'.$folder));

        // Runde 2, Codex MAJOR 4: veralteter Typ beim rekursiven Löschen; das verwendete Bild darin bliebe ungeschützt.
        $used = $this->w.'/st';
        $this->console(['agent:file:mkdir', $used, '--operator=it-admin']);
        $this->file($used.'/x.png');
        $this->elements[] = $this->imageElement($used.'/x.png');
        $this->sql("UPDATE tl_files SET type = 'file' WHERE path = '$used'");

        [$exit, $json] = $this->console(['agent:file:delete', $used, '--recursive', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($used.'/x.png'));
    }

    private function isContao57(): bool
    {
        return version_compare($this->contaoVersion(), '5.7', '>=');
    }

    /**
     * @return array<string, string> relativer Pfad => UUID
     */
    private function subtree(string $root): array
    {
        $map = [];

        foreach ($this->sql("SELECT path, HEX(uuid) FROM tl_files WHERE path = '$root' OR path LIKE '$root/%' ORDER BY path") as [$path, $uuid]) {
            $map[substr($path, \strlen($root))] = $uuid;
        }

        return $map;
    }

    private function contaoVersion(): string
    {
        return trim($this->shell('php -r \'require "vendor/autoload.php"; echo Composer\InstalledVersions::getVersion("contao/core-bundle");\''));
    }

    private function rootLanguage(): string
    {
        return (string) $this->sqlValue("SELECT r.language FROM tl_page r WHERE r.type = 'root' ORDER BY r.sorting LIMIT 1");
    }

    private function article(): string
    {
        return (string) $this->sqlValue("SELECT a.id FROM tl_article a JOIN tl_page p ON p.id = a.pid WHERE p.alias = 'content-elements' ORDER BY a.sorting LIMIT 1");
    }

    private function imageElement(string $path): int
    {
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], ['type' => 'image', 'singleSRC' => $path, 'size' => ['', '', '']]);
        $this->assertSame(0, $exit, json_encode($json));

        return $json['id'];
    }

    private function gallery(string $folder): int
    {
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], ['type' => 'gallery', 'multiSRC' => [$folder], 'size' => ['', '', '']]);
        $this->assertSame(0, $exit, json_encode($json));

        return $json['id'];
    }

    /**
     * Kopie des Testbilds, über contao:filesync in DBAFS übernommen; liefert die ID in tl_files.
     */
    private function file(string $path): int
    {
        $this->shell('cp '.self::SAMPLE.' '.escapeshellarg($path).' && contao-console contao:filesync '.escapeshellarg(\dirname($path)));
        $id = $this->sqlValue("SELECT id FROM tl_files WHERE path = '$path'");
        $this->assertNotNull($id, "$path must be synchronized");

        return (int) $id;
    }

    private function uuidOf(string $path): string|null
    {
        $hex = $this->sqlValue("SELECT LOWER(HEX(uuid)) FROM tl_files WHERE path = '$path'");

        return null === $hex ? null : preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $hex);
    }

    private function exists(string $path): bool
    {
        return 'y' === trim($this->shell('test -e '.escapeshellarg($path).' && echo y || echo n'));
    }

    private function isLink(string $path): bool
    {
        return 'y' === trim($this->shell('test -L '.escapeshellarg($path).' && echo y || echo n'));
    }

    private function httpStatus(string $path): int
    {
        preg_match('~^HTTP/\S+ (\d{3})~', $this->http($path)[0], $m);

        return (int) ($m[1] ?? 0);
    }

    private function assertLogged(string $operator, string $text): void
    {
        $row = $this->sql("SELECT browser, text FROM tl_log WHERE text LIKE '%contao-agent-bridge%' ORDER BY id DESC LIMIT 1")[0] ?? [];
        $this->assertSame('contao-agent-bridge/'.$operator, $row[0] ?? null);
        $this->assertStringContainsString(htmlspecialchars($text), $row[1] ?? '');
    }

    private function shell(string $command): string
    {
        return $this->exec(['ddev', 'exec', $command], null, $exitCode);
    }
}
