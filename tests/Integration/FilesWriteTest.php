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

    /** Aktive Inhalte, auch wenn uploadTypes sie erlaubt (swf steht in Contaos Standard); Rand-Leerzeichen, php* und Templates. */
    private const ACTIVE = ['x.swf', 'x.html', 'x.htm', 'x.js', 'x.exe', 'x.dmg', 'x.php', 'x.phtml', 'x.phar', 'x.php5', 'x.PHP', 'x.php.gif', 'x.php .gif', "x.php\u{00A0}.gif", 'x.phpt.gif', 'x.phpfoo.gif', 'x.html5', 'x.twig', 'x.html.twig', 'x.tpl', 'x.tpl.gif', 'x.HTML5'];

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
        // Contao benennt über "c.png__" um und überschreibt dort und am Ziel ungeprüft.
        $source = $this->w.'/c.png';
        $this->file($source);
        $uuid = $this->uuidOf($source);

        [$exit, $json] = $this->console(['agent:file:move', $source, $this->w.'/C.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($source));
        $this->assertSame('c.png', trim($this->shell('ls '.$this->w)));
    }

    public function testRenamingToActiveNameIsRefused(): void
    {
        // Wie beim Upload: jedes Namenssegment php*, html, js … ist gesperrt (manche Server führen x.php.jpg aus).
        $source = $this->w.'/r.jpg';
        $this->file($source);
        $this->console(['agent:file:mkdir', $this->w.'/dir', '--operator=it-admin']);
        $row = fn (string $path): array => $this->sql("SELECT id, path, hash, tstamp, lastModified FROM tl_files WHERE path = '$path'");
        $files = [$row($source), $row($this->w.'/dir')];
        $listing = $this->shell('ls -A '.$this->w);

        foreach ([[$source, 'x.php.jpg'], [$source, "x.php\u{00A0}.jpg"], [$source, 'x.html.jpg'], [$this->w.'/dir', 'd.php'], [$this->w.'/dir', 'd.js']] as [$from, $name]) {
            foreach ([['--dry-run'], []] as $options) {
                [$exit, $json] = $this->console(['agent:file:move', $from, $this->w.'/'.$name, ...$options, '--operator=it-admin']);
                $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], $name.' '.json_encode($json));
            }
        }

        $this->assertSame($files, [$row($source), $row($this->w.'/dir')]);
        $this->assertSame($listing, $this->shell('ls -A '.$this->w));

        // Gegenprobe: ein normaler Name geht weiter (Datei und Ordner).
        foreach ([[$source, 'ok.jpg'], [$this->w.'/dir', 'dir2']] as [$from, $name]) {
            [$exit, $json] = $this->console(['agent:file:move', $from, $this->w.'/'.$name, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertTrue($this->exists($this->w.'/'.$name));
        }
    }

    public function testFolderMoveKeepsEveryDescendantUuid(): void
    {
        // 5.7 erkennt Verschiebungen über Hash und Name; gleiche Dateien gleichen Namens werden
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
        // veraltete Zeile unter .nosync; Contao würde am Ziel eine neue UUID vergeben.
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
        // Galerie auf den Ordner verwendet das Bild indirekt; Filemounts (Behälter) nicht.
        $folder = $this->w.'/gal';
        $this->console(['agent:file:mkdir', $folder, '--operator=it-admin']);
        $this->file($folder.'/1.png');
        $this->elements[] = $this->gallery($folder);
        $this->warmCache(self::PAGE);

        [$exit, $json] = $this->console(['agent:file:delete', $folder.'/1.png', '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($folder.'/1.png'));

        // Indirekte Verwender werden invalidiert: meta am Bild, Galerie-Seite neu gerendert.
        [$exit, $json] = $this->console(['agent:file:meta', $folder.'/1.png', '--operator=it-admin'], ['meta' => [$this->rootLanguage() => ['alt' => 'g '.$this->marker]]]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $this->http(self::PAGE)[0]);

        [$exit, $json] = $this->console(['agent:file:delete', $folder.'/1.png', '--force', '--operator=it-admin']);
        $this->assertSame([0, true], [$exit, $json['deleted'] ?? null], json_encode($json));
        $this->assertFalse($this->exists($folder.'/1.png'));
    }

    public function testHiddenFolderContentNeedsRecursiveRight(): void
    {
        // Contaos f4-Prüfung (Finder) übersieht Punktdateien, rrdir() löscht sie.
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
        // 1000 verwaiste Verweise mit kleinerer ID, das sichtbare Element dahinter.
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
        // Ein anderer Schreiber hält die Zeile gesperrt und setzt title; file:meta setzt nur alt.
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
        // veralteter Typ "file" für einen öffentlichen Ordner; Contao würde ihn ohne protected schützen.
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
        // nach cut benennt Contao b/x.png über b/x.png__ in b/X.png um.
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
        // Inhalt geändert, Änderungszeit erhalten; 5.7 vergäbe am Ziel eine neue UUID.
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
        // Nachfahre unter .nosync mit Zeile; 5.7 löschte die Zeile beim Abgleich.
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
        // verwaiste Zeile am Ziel mit gleichem Hash und Namen verdrängte in 5.7 die Quell-UUID.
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

        // Verschieben mit Umbenennen; cut landet zuerst am Zwischenziel s2/sub mit der verwaisten Zeile.
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/s1/sub', $this->w.'/s2/sub2', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($this->w.'/s1/sub/x.png'));
    }

    public function testCaseOnlyFolderChangeAndNewMarkerAreRefused(): void
    {
        // Files::rename vergleicht volle Pfade; a/x.png → A/x.png ginge über a/x.png__.
        $this->console(['agent:file:mkdir', $this->w.'/a', '--operator=it-admin']);
        $this->console(['agent:file:mkdir', $this->w.'/b', '--operator=it-admin']);
        $this->file($this->w.'/a/x.png');
        $uuid = $this->uuidOf($this->w.'/a/x.png');
        [$exit, $json] = $this->console(['agent:file:move', $this->w.'/a/x.png', $this->w.'/A/x.png', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($this->w.'/a/x.png'));

        // __new__ im Pfad hält DC_Folder für eine Neuanlage (neue UUID).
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
        // veralteter Typ beim Umbenennen; ohne protected würde der öffentliche Ordner geschützt.
        $folder = 'files/'.$this->marker.'-t';
        array_push($this->cleanup, $folder, 'files/'.$this->marker.'-u');
        $this->console(['agent:file:mkdir', $folder, '--public', '--operator=it-admin']);
        $this->sql("UPDATE tl_files SET type = 'file' WHERE path = '$folder'");

        [$exit, $json] = $this->console(['agent:file:move', $folder, 'files/'.$this->marker.'-u', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($folder.'/.public'));
        $this->assertTrue($this->isLink('public/'.$folder));

        // veralteter Typ beim rekursiven Löschen; das verwendete Bild darin bliebe ungeschützt.
        $used = $this->w.'/st';
        $this->console(['agent:file:mkdir', $used, '--operator=it-admin']);
        $this->file($used.'/x.png');
        $this->elements[] = $this->imageElement($used.'/x.png');
        $this->sql("UPDATE tl_files SET type = 'file' WHERE path = '$used'");

        [$exit, $json] = $this->console(['agent:file:delete', $used, '--recursive', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertTrue($this->exists($used.'/x.png'));
    }

    /**
     * M8c: Upload, Überschreibschutz auf der Platte, Überschreiben mit gleicher UUID und Cache-Invalidierung, SVG.
     * GIF statt JPG/PNG: keine Bildkompression (Kontingent des API-Schlüssels), Inhalt bleibt Byte für Byte gleich.
     */
    public function testUploadCreatesProtectsAndReplaces(): void
    {
        $path = $this->w.'/up.gif';
        $bytes = self::image('gif', 40, 30);

        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'up.gif', '--operator=it-admin'], $bytes);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$path, true, false, \strlen($bytes), \strlen($bytes), false], [$json['path'], $json['uploaded'], $json['replaces'], $json['size_before'], $json['size_after'], $json['content_changed']]);
        $uuid = $this->uuidOf($path);
        $this->assertSame($uuid, $json['uuid']);
        $this->assertSame(hash('sha256', $bytes), $this->sha256($path));
        $this->assertSame($json['sha256'], $this->sha256($path));
        $this->assertSame(200, $this->httpStatus('/'.$path));
        $this->assertLogged('it-admin', 'uploaded "'.$path.'"');

        // Vorhandenes Ziel ohne --overwrite: auch nur auf der Platte (ohne tl_files-Zeile) und nach Contaos
        // Namensbereinigung (a:b.gif wird a-b.gif).
        $this->shell('cp '.escapeshellarg($path).' '.escapeshellarg($this->w.'/disk.gif').' && cp '.escapeshellarg($path).' '.escapeshellarg($this->w.'/a-b.gif'));
        $this->assertNull($this->uuidOf($this->w.'/disk.gif'));
        $other = self::image('gif', 20, 20);

        foreach (['up.gif', 'disk.gif', 'a:b.gif', ...($this->properFilenames() ? [] : ['UP.gif'])] as $name) {
            [$exit, $json] = $this->console(['agent:file:upload', $this->w, $name, '--operator=it-admin'], $other);
            $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], $name.' '.json_encode($json));
        }

        foreach (['up.gif', 'disk.gif', 'a-b.gif'] as $name) {
            $this->assertSame(hash('sha256', $bytes), $this->sha256($this->w.'/'.$name), $name.' must be unchanged');
        }

        // Auch mit --overwrite nie über einen Namen, der sich nur in der Schreibweise unterscheidet (mit proper-filenames
        // lehnt schon dessen Bereinigung ab: Großbuchstaben).
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'UP.gif', '--overwrite', '--operator=it-admin'], $other);
        $this->assertSame($this->properFilenames() ? [2, 'invalid_input'] : [4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame(hash('sha256', $bytes), $this->sha256($path));
        $this->assertStringNotContainsString('UP.gif', $this->shell('ls -A '.escapeshellarg($this->w)));
        $this->assertNull($this->uuidOf($this->w.'/UP.gif'));

        // Probelauf: prüft alles, schreibt nichts.
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'dry.gif', '--dry-run', '--operator=it-admin'], $other);
        $this->assertSame([0, true, false], [$exit, $json['dry_run'], $json['uploaded']], json_encode($json));
        $this->assertFalse($this->exists($this->w.'/dry.gif'));
        $this->assertNull($this->uuidOf($this->w.'/dry.gif'));

        // Überschreiben: gleiche UUID, neuer Inhalt, die Seite mit dem Bild wird neu gerendert.
        $this->elements[] = $this->imageElement($path);
        $this->warmCache(self::PAGE);
        $new = self::image('gif', 60, 50);
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'up.gif', '--overwrite', '--operator=it-admin'], $new);
        $this->assertSame([0, true, 60, 50], [$exit, $json['replaces'], $json['width'], $json['height']], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($path));
        $this->assertSame(hash('sha256', $new), $this->sha256($path));
        $this->assertSame(md5($new), $this->sqlValue("SELECT hash FROM tl_files WHERE path = '$path'"));
        [$headers, $body] = $this->http(self::PAGE);
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers);
        $this->assertMatchesRegularExpression('~<img[^>]+up\.gif[^>]+width="60"[^>]+height="50"~', $body);
        $this->assertLogged('it-admin', 'uploaded and replaced "'.$path.'"');
        $this->assertStringNotContainsString('.agent-', $this->shell('ls -A '.escapeshellarg($this->w)), 'No backup or partial file is left');

        // tl_files führt das Ziel als Ordner, auf der Platte ist es eine Datei; Contao 5.7
        // legte beim Abgleich eine neue UUID an. Vorab Exit 2, nichts geändert.
        $this->sql("UPDATE tl_files SET type = 'folder' WHERE path = '$path'");
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'up.gif', '--overwrite', '--operator=it-admin'], $bytes);
        $this->sql("UPDATE tl_files SET type = 'file' WHERE path = '$path'");
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($path));
        $this->assertSame(hash('sha256', $new), $this->sha256($path));

        // Ungültiges SVG über einem vorhandenen Ziel mit --overwrite: Fehler, alte Datei unverändert.
        $svg = $this->w.'/v.svg';
        $valid = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'v.svg', '--operator=it-admin'], $valid);
        $this->assertSame(0, $exit, json_encode($json));
        $stored = $this->sha256($svg);
        $row = "SELECT lastModified, hash FROM tl_files WHERE path = '".addslashes($svg)."'";
        // Neu angelegte Zeilen haben je nach Contao-Stand noch keine Änderungszeit: eine setzen, die nicht NULL ist.
        $this->sql("UPDATE tl_files SET lastModified = 1700000000 WHERE path = '".addslashes($svg)."'");
        $rowBefore = $this->sql($row);
        $this->assertSame('1700000000', $rowBefore[0][0] ?? null);
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'v.svg', '--overwrite', '--operator=it-admin'], 'this is not <svg');
        $this->assertSame([2, 'validation'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($stored, $this->sha256($svg));
        // Die Ablehnung lässt auch die gespeicherte Änderungszeit und den Hash unberührt (nicht NULL).
        $this->assertSame($rowBefore, $this->sql($row));

        // SVG mit Skript wird bereinigt.
        $script = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script><rect width="10" height="10" onload="alert(2)"/></svg>';
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 's.svg', '--operator=it-admin'], $script);
        $this->assertSame([0, true], [$exit, $json['content_changed']], json_encode($json));
        $content = $this->shell('cat '.escapeshellarg($this->w.'/s.svg'));
        $this->assertStringContainsString('<rect', $content);
        $this->assertStringNotContainsString('alert', $content);

        // Redakteur im Mount darf hochladen.
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'ed.gif', '--operator=it-editor'], $other);
        $this->assertSame(0, $exit, json_encode($json));

        // Unicode-Schreibweise und -Form (NFD) gelten als derselbe Name, auch mit --overwrite
        // nie über eine Datei anderer Schreibweise (css nimmt proper-filenames von der Bereinigung aus).
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'Ä.css', '--operator=it-admin'], 'a{}');
        $this->assertSame(0, $exit, json_encode($json));

        foreach (['ä.css', "a\u{0308}.css", "A\u{0308}.css"] as $name) {
            foreach ([[], ['--overwrite']] as $options) {
                [$exit, $json] = $this->console(['agent:file:upload', $this->w, $name, ...$options, '--operator=it-admin'], 'b{}');
                $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], $name.' '.json_encode($options).' '.json_encode($json));
            }
        }

        $this->assertSame(hash('sha256', 'a{}'), $this->sha256($this->w.'/Ä.css'));

        // eine neue Datei ändert die Ausgabe einer Galerie auf ihren Ordner.
        $this->elements[] = $this->gallery($this->w);
        $this->warmCache(self::PAGE);
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'new.gif', '--operator=it-admin'], self::image('gif', 30, 30));
        $this->assertSame(0, $exit, json_encode($json));
        [$headers, $body] = $this->http(self::PAGE);
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers, 'The gallery on the folder must be re-rendered');
        $this->assertStringContainsString('new.gif', $body);
    }
    /**
     * Anwendungsfall Preisliste: eine PDF, verlinkt in download- und downloads-Elementen, wird unter gleichem Namen durch
     * eine neue Fassung ersetzt. Gleiche UUID, Seite neu gerendert, Links und Größenangabe zeigen auf die neue Datei.
     */
    public function testReplacingLinkedPdfKeepsLinksAndShowsNewFile(): void
    {
        $path = $this->w.'/preisliste.pdf';
        $old = self::pdf(1024);
        $new = self::pdf(3072);

        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'preisliste.pdf', '--operator=it-admin'], $old);
        $this->assertSame([0, false], [$exit, $json['replaces'] ?? null], json_encode($json));
        $uuid = $this->uuidOf($path);

        foreach ([['download', 'singleSRC', $path], ['downloads', 'multiSRC', [$path]]] as [$type, $field, $value]) {
            [$exit, $created] = $this->console(['agent:record:create', 'tl_content', '--into='.$this->article(), '--operator=it-admin'], ['type' => $type, $field => $value]);
            $this->assertSame(0, $exit, json_encode($created));
            $this->elements[] = $created['id'];
            $this->assertSame($uuid, $this->uuidOf($path));
        }

        $this->warmCache(self::PAGE);
        $this->assertSame(2, preg_match_all('~href="[^"]*preisliste\.pdf[^"]*"~', $this->http(self::PAGE)[1]), 'Both elements link the PDF');

        // Ohne --overwrite: Konflikt, alte Datei bleibt.
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'preisliste.pdf', '--operator=it-admin'], $new);
        $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame(hash('sha256', $old), $this->sha256($path));
        $this->assertSame(md5($old), $this->sqlValue("SELECT hash FROM tl_files WHERE path = '$path'"));

        $this->warmCache(self::PAGE);
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'preisliste.pdf', '--overwrite', '--operator=it-admin'], $new);
        $this->assertSame([0, true, $uuid], [$exit, $json['replaces'], $json['uuid']], json_encode($json));
        $this->assertSame($uuid, $this->uuidOf($path));
        $this->assertSame(hash('sha256', $new), $this->sha256($path));
        $this->assertSame(md5($new), $this->sqlValue("SELECT hash FROM tl_files WHERE path = '$path'"));

        $this->assertSame([$uuid, $uuid], [
            $this->uuidFromHex($this->sqlValue("SELECT LOWER(HEX(singleSRC)) FROM tl_content WHERE id = {$this->elements[0]}")),
            $this->uuidFromHex($this->sqlValue("SELECT LOWER(HEX(SUBSTRING(multiSRC, 16, 16))) FROM tl_content WHERE id = {$this->elements[1]}")),
        ]);

        [$headers, $body] = $this->http(self::PAGE);
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers);
        preg_match_all('~href="([^"]*preisliste\.pdf[^"]*)"~', $body, $m);
        $this->assertCount(2, $m[1]);
        // Die Links tragen Elementkontext und Signatur (verschieden), der Dateipfad p= ist derselbe.
        $paths = array_map(static function (string $href): string {
            parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $q);

            return (string) $q['p'];
        }, $m[1]);
        $this->assertSame(['acli-test/'.$this->marker.'/preisliste.pdf'], array_values(array_unique($paths)));
        // Das Demo-Theme zeigt keine Dateigröße; belegt wird sie über Content-Length der ausgelieferten Datei.

        foreach ([...$m[1], 'https://'.basename($this->instanceDir()).'.ddev.site/'.$path] as $url) {
            $served = $this->exec(['curl', '-sk', html_entity_decode($url)], null, $code);
            $this->assertSame(hash('sha256', $new), hash('sha256', $served), $url);
            $this->assertSame(3072, \strlen($served), $url);
        }
        $this->assertLogged('it-admin', 'uploaded and replaced "'.$path.'"');
        $this->assertStringNotContainsString('.agent-', $this->shell('ls -A '.escapeshellarg($this->w)), 'No backup or partial file is left');
    }

    private function uuidFromHex(string $hex): string
    {
        return (string) preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $hex);
    }

    /** Kleine gültige PDF 1.4 mit genau $size Bytes (Füllung in einem Kommentar vor %%EOF). */
    private static function pdf(int $size): string
    {
        $head = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R/Size 4>>\n";
        $tail = "%%EOF\n";
        $pad = $size - \strlen($head) - \strlen($tail) - 2;

        return $head.'%'.str_repeat('x', $pad)."\n".$tail;
    }


    /**
     * Contao 5.7 übernähme bei gleicher Änderungssekunde den alten Hash. Schnell
     * hintereinander im Container überschrieben; tl_files.hash muss jedes Mal zur Platte passen (die Bridge prüft das
     * selbst und meldete sonst Exit 1).
     */
    public function testUploadReplacedTwiceInOneSecondKeepsHashCurrent(): void
    {
        $path = $this->w.'/h.css';
        $this->assertSame(0, $this->console(['agent:file:upload', $this->w, 'h.css', '--operator=it-admin'], 'x{}')[0]);
        $loop = 'for k in 1 2 3 4 5 6; do printf "k{$k}" | contao-console agent:file:upload '.escapeshellarg($this->w).' h.css --overwrite --operator=it-admin > /dev/null 2>&1 && e=0 || e=$?; echo "$k:$e:$(date +%s)"; done';
        $runs = array_filter(explode("\n", trim($this->shell($loop))));
        $this->assertCount(6, $runs);
        $seconds = [];

        foreach ($runs as $run) {
            [$k, $exit, $second] = explode(':', $run);
            $this->assertSame('0', $exit, 'Overwrite '.$k.' failed');
            $seconds[] = $second;
        }

        $this->assertSame('k{6}', $this->shell('cat '.escapeshellarg($path)));
        $this->assertSame(md5('k{6}'), $this->sqlValue("SELECT hash FROM tl_files WHERE path = '$path'"));

        // Unter Last dauert ein Upload über 1 s (gemessen 05.10.2026: 1,2 s statt 0,5 s); dann ist der Fall nicht provoziert.
        if (6 === \count(array_unique($seconds))) {
            $this->markTestSkipped('No two overwrites fell into the same second (machine under load); same-second case not exercised.');
        }
    }

    /**
     * zwei gleichzeitige Uploads desselben neuen Namens ohne --overwrite. Genau einer gewinnt, der
     * andere endet mit Konflikt, und die Datei enthält die Bytes des Gewinners (link() legt das Ziel exklusiv an).
     */
    public function testConcurrentUploadsOfOneNameNeverOverwrite(): void
    {
        $this->shell('head -c 1500000 /dev/urandom > /tmp/acli-race-a.txt && head -c 1500000 /dev/urandom > /tmp/acli-race-b.txt');

        try {
            foreach (['r1.txt', 'r2.txt', 'r3.txt'] as $name) {
                $run = fn (string $input): string => 'contao-console agent:file:upload '.escapeshellarg($this->w).' '.$name.' --operator=it-admin < /tmp/acli-race-'.$input.'.txt > /tmp/acli-race-'.$input.'.out 2>/dev/null && echo 0 > /tmp/acli-race-'.$input.'.exit || echo $? > /tmp/acli-race-'.$input.'.exit';
                $this->shell('('.$run('a').') & ('.$run('b').') & wait');
                $exits = ['a' => trim($this->shell('cat /tmp/acli-race-a.exit')), 'b' => trim($this->shell('cat /tmp/acli-race-b.exit'))];
                $winners = array_keys($exits, '0', true);
                $this->assertCount(1, $winners, $name.' '.json_encode($exits).' '.$this->shell('cat /tmp/acli-race-a.out /tmp/acli-race-b.out'));
                $this->assertSame(trim($this->shell('sha256sum /tmp/acli-race-'.$winners[0].'.txt | cut -d" " -f1')), $this->sha256($this->w.'/'.$name), $name.': the file holds the winner\'s bytes');
                $this->assertSame('4', $exits['a' === $winners[0] ? 'b' : 'a'], $name.' loser');
            }
        } finally {
            $this->shell('rm -f /tmp/acli-race-*');
        }
    }

    public function testUploadRejectsWithoutWriting(): void
    {
        $gif = self::image('gif', 10, 10);
        $nosync = $this->w.'/ns';
        $this->console(['agent:file:mkdir', $nosync, '--operator=it-admin']);
        $this->shell('touch '.escapeshellarg($nosync.'/.nosync'));

        $cases = [
            // Aktive Inhalte, auch wenn uploadTypes sie erlaubt (swf steht in Contaos Standard).
            ...array_map(fn (string $name): array => [$this->w, $name, $gif, 2], self::ACTIVE),
            [$this->w, 'x.bin', $gif, 2], // nicht in uploadTypes
            [$this->w, 'noext', $gif, 2],
            [$this->w, 'a/b.gif', $gif, 2],
            [$this->w, '..', $gif, 2],
            [$this->w, 'a..gif', $gif, 2],
            [$this->w, '.hidden.gif', $gif, 2],
            ['/etc', 'x.gif', $gif, 2],
            ['files/../public', 'x.gif', $gif, 2],
            ['files/'.$this->marker.'-missing', 'x.gif', $gif, 2],
            [$nosync, 'x.gif', $gif, 2],
            [$this->w, 'empty.gif', '', 2],
            [$this->w, 'big.txt', str_repeat('x', 2048001), 2], // über maxFileSize (Standard 2048000)
        ];

        foreach ($cases as [$folder, $name, $bytes, $code]) {
            [$exit, $json] = $this->console(['agent:file:upload', $folder, $name, '--operator=it-admin'], $bytes);
            $this->assertSame($code, $exit, $folder.' '.$name.' '.json_encode($json));
        }

        // Die aktiven Endungen scheitern an der Sperre, nicht an einer anderen Prüfung.
        foreach (self::ACTIVE as $name) {
            [, $json] = $this->console(['agent:file:upload', $this->w, $name, '--dry-run', '--operator=it-admin'], $gif);
            $this->assertStringContainsString('Active content', $json['error'] ?? '', $name);
        }

        // Rechte: ohne Modul, ohne f1 (it-f2), außerhalb des Mounts (auch im Probelauf).
        foreach ([[$this->w, 'it-norights', []], [$this->w, 'it-f2', []], ['files/contaodemo', 'it-editor', ['--dry-run']]] as [$folder, $operator, $options]) {
            [$exit, $json] = $this->console(['agent:file:upload', $folder, 'r.gif', ...$options, '--operator='.$operator], $gif);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], $operator.' '.json_encode($json));
        }

        $this->assertSame(['ns'], array_values(array_filter(explode("\n", $this->shell('ls -A '.escapeshellarg($this->w))))), 'Nothing was written');
        $this->assertSame(['.nosync'], array_values(array_filter(explode("\n", $this->shell('ls -A '.escapeshellarg($nosync))))));
        $this->assertFalse($this->exists('files/contaodemo/r.gif'));
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path LIKE '$this->w/%' AND path <> '$nosync'"));
    }

    /**
     * Ein Konfigurationsfenster (config/config_prod.yaml mit contao.localconfig, danach entfernt; localconfig.php bleibt
     * unberührt): imageWidth/imageHeight 100 und leerer Kompressionsschlüssel (überschreibt den gesetzten, ohne ihn zu
     * lesen).
     * - Große Bilder werden verkleinert, die Antwort meldet die neuen Maße.
     * - scheitert die Verkleinerung (beschädigtes GIF mit lesbarem Kopf), bleibt die vorhandene
     *   Datei bei --overwrite unverändert, und keine Teildatei bleibt liegen.
     * - ohne Schlüssel bleibt ein JPG unverändert, compressed = 0.
     */
    public function testUploadWithImageLimitAndWithoutApiKey(): void
    {
        $config = 'config/config_prod.yaml';
        $this->assertFalse($this->exists($config), $config.' must not exist in the test instance');
        $large = self::image('gif', 300, 200);
        $broken = 'GIF89a'.pack('vv', 300, 200)."\x00\x00\x00".str_repeat("\xff", 64);
        $this->assertSame([300, 200], \array_slice((array) getimagesizefromstring($broken), 0, 2), 'The header must be readable');
        $jpeg = self::image('jpeg', 80, 60);

        try {
            // contao.localconfig wird nicht zusammengeführt, sondern ersetzt: proper-filenames bleibt darum aktiv.
            $proper = $this->properFilenames() ? '        checkFilenames: true\n        filenameValidCharacters: 0-9a-z\n        filenameValidCharactersLocale: de\n        excludeFileExtensions: \'js,css,scss,less,map,html,htm,ttf,ttc,otf,eot,woff,woff2\'\n' : '';
            $this->shell('printf "imports:\n    - { resource: config.yaml }\ncontao:\n    localconfig:\n        imageWidth: 100\n        imageHeight: 100\n        tinypng_api_key: \x27\x27\n'.$proper.'" > '.$config.' && contao-console cache:clear --env=prod');
            [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'large.gif', '--operator=it-admin'], $large);
            $stored = $this->sha256($this->w.'/large.gif');
            [$brokenExit, $brokenJson] = $this->console(['agent:file:upload', $this->w, 'large.gif', '--overwrite', '--operator=it-admin'], $broken);
            [$jpegExit, $jpegJson] = $this->console(['agent:file:upload', $this->w, 'plain.jpg', '--operator=it-admin'], $jpeg);
        } finally {
            $this->shell('rm -f '.$config.' && contao-console cache:clear --env=prod');
        }

        $this->assertSame([0, true, 100, 67, \strlen($large)], [$exit, $json['resized'], $json['width'], $json['height'], $json['size_before']], json_encode($json));
        $this->assertSame('100x67', trim($this->shell('php -r \'[$w, $h] = getimagesize($argv[1]); echo "{$w}x{$h}";\' '.escapeshellarg($this->w.'/large.gif'))));
        $this->assertNotSame([], $json['warnings'], 'The resize message is reported as a warning');

        $this->assertNotSame(0, $brokenExit, json_encode($brokenJson));
        $this->assertSame($stored, $this->sha256($this->w.'/large.gif'), 'The existing file must be unchanged');
        $this->assertSame(['large.gif', 'plain.jpg'], array_values(array_filter(explode("\n", $this->shell('ls -A '.escapeshellarg($this->w))))), 'No partial file is left');

        $path = $this->w.'/plain.jpg';
        $this->assertSame([0, false, false], [$jpegExit, $jpegJson['compressed'] ?? null, $jpegJson['content_changed'] ?? null], json_encode($jpegJson));
        $this->assertSame(hash('sha256', $jpeg), $this->sha256($path));
        $this->assertContains($this->sqlValue("SELECT compressed FROM tl_files WHERE path = '$path'"), ['', '0'], 'Not compressed');
        $this->assertSame(200, $this->httpStatus('/'.$path));
        $this->assertLogged('it-admin', 'uploaded "'.$path.'"');
    }

    /**
     * Bildkompression (contao-tiny-compress-images, Hook postUpload): mit API-Schlüssel ist ein JPG danach kleiner und
     * tl_files.compressed = 1. Der Schlüssel wird nie gelesen, nur seine Länge geprüft.
     */
    public function testUploadCompressesJpegWithApiKey(): void
    {
        $length = (int) trim($this->shell('php -r \'@include "system/config/localconfig.php"; echo strlen((string) ($GLOBALS["TL_CONFIG"]["tinypng_api_key"] ?? ""));\''));

        if (0 === $length) {
            $this->markTestSkipped('No TinyPNG API key is set in the instance.');
        }

        $path = $this->w.'/photo.jpg';
        $bytes = self::image('jpeg', 400, 300);
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'photo.jpg', '--operator=it-admin'], $bytes);
        $this->assertSame([0, true, true], [$exit, $json['compressed'], $json['content_changed']], json_encode($json));
        $this->assertSame(\strlen($bytes), $json['size_before']);
        $this->assertLessThan($json['size_before'], $json['size_after']);
        $this->assertSame((string) $json['size_after'], trim($this->shell('stat -c %s '.escapeshellarg($path))));
        $this->assertSame($json['sha256'], $this->sha256($path));
        $this->assertSame(['1', strtok(trim($this->shell('md5sum '.escapeshellarg($path))), ' ')], $this->sql("SELECT compressed, hash FROM tl_files WHERE path = '$path'")[0]);
        $this->assertSame(200, $this->httpStatus('/'.$path));
        $this->assertLogged('it-admin', 'uploaded "'.$path.'"');
    }

    /**
     * numero2/contao-proper-filenames (in den Testinstanzen installiert) benennt im postUpload-Hook um und überschreibt dabei
     * ungeprüft eine vorhandene Datei. Die Bridge lehnt Namen ab, die die Erweiterung ändern würde, mit deren Vorschlag.
     */
    public function testUploadRefusesNamesProperFilenamesWouldChange(): void
    {
        if (!$this->properFilenames()) {
            $this->markTestSkipped('numero2/contao-proper-filenames is not active (checkFilenames).');
        }

        $gif = self::image('gif', 10, 10);

        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'Größe Übersicht.gif', '--operator=it-admin'], $gif);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], json_encode($json));
        $proper = $json['fields']['name'];
        $this->assertMatchesRegularExpression('/^[0-9a-z_-]+\.gif$/', $proper);
        $this->assertStringContainsString($proper, $json['error']);
        $this->assertSame([], array_values(array_filter(explode("\n", $this->shell('ls -A '.escapeshellarg($this->w))))), 'Nothing was written');
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path LIKE '$this->w/%'"));

        // Unter dem Vorschlag: angenommen, Pfad unverändert.
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, $proper, '--operator=it-admin'], $gif);
        $this->assertSame([0, $this->w.'/'.$proper], [$exit, $json['path'] ?? null], json_encode($json));
        $this->assertSame(hash('sha256', $gif), $this->sha256($this->w.'/'.$proper));
        $this->assertNotNull($this->uuidOf($this->w.'/'.$proper));

        // Erneut mit dem ursprünglichen Namen: ohne Ablehnung würde der Hook die vorhandene Datei überschreiben.
        [$exit] = $this->console(['agent:file:upload', $this->w, 'Größe Übersicht.gif', '--operator=it-admin'], self::image('gif', 20, 20));
        $this->assertSame(2, $exit);
        $this->assertSame(hash('sha256', $gif), $this->sha256($this->w.'/'.$proper));

        // Endungen, die die Erweiterung ausnimmt (excludeFileExtensions), behält sie und die Bridge auch.
        [$exit, $json] = $this->console(['agent:file:upload', $this->w, 'Mein Stil.css', '--operator=it-admin'], 'body{}');
        $this->assertSame([0, $this->w.'/Mein Stil.css'], [$exit, $json['path'] ?? null], json_encode($json));
    }

    private function properFilenames(): bool
    {
        return str_contains($this->shell('contao-console debug:config contao localconfig'), 'checkFilenames: true');
    }

    /**
     * Testbild mit Rauschen (komprimierbar), erzeugt mit GD auf dem Host.
     */
    private static function image(string $type, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand($width * 1000 + $height);

        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xFFFFFF));
            }
        }

        ob_start();
        'jpeg' === $type ? imagejpeg($image, null, 100) : imagegif($image);

        return (string) ob_get_clean();
    }

    private function sha256(string $path): string
    {
        return strtok(trim($this->shell('sha256sum '.escapeshellarg($path))), ' ');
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
