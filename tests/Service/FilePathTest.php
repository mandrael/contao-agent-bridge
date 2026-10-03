<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\FilePath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FilePathTest extends TestCase
{
    private string $dir;
    private FilePath $path;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()).'/acli-path-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/files/a/b', 0777, true);
        mkdir($this->dir.'/outside');
        symlink($this->dir.'/outside', $this->dir.'/files/link');
        symlink($this->dir.'/files/a', $this->dir.'/files/a/b/inner-link');
        $this->path = new FilePath($this->dir, 'files');
    }

    protected function tearDown(): void
    {
        foreach (['files/link', 'files/a/b/inner-link'] as $link) {
            @unlink($this->dir.'/'.$link);
        }

        foreach (['files/a/b', 'files/a', 'files', 'outside'] as $folder) {
            @rmdir($this->dir.'/'.$folder);
        }

        @rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validPaths(): iterable
    {
        yield 'upload folder' => ['files', 'files'];
        yield 'trailing slash' => ['files/a/', 'files/a'];
        yield 'existing' => ['files/a/b', 'files/a/b'];
        yield 'not yet existing' => ['files/neu/ordner/bild.jpg', 'files/neu/ordner/bild.jpg'];
        yield 'dots in names' => ['files/a/..b/c.d.jpg', 'files/a/..b/c.d.jpg'];
    }

    #[DataProvider('validPaths')]
    public function testAccepts(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->path->check($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'backslash' => ['files\\a'];
        yield 'nul' => ["files/a\0b"];
        yield 'control character' => ["files/a\nb"];
        yield 'absolute' => ['/etc/passwd'];
        yield 'absolute inside' => ['/files/a'];
        yield 'dot segment' => ['files/./a'];
        yield 'parent segment' => ['files/../public/x'];
        yield 'parent inside' => ['files/a/../b'];
        yield 'trailing parent' => ['files/a/..'];
        yield 'empty segment' => ['files//a'];
        yield 'double trailing slash' => ['files/a//'];
        yield 'prefix without slash' => ['filesX/a'];
        yield 'prefix with dash' => ['files-x/a'];
        yield 'other folder' => ['public/x'];
        yield 'case differs' => ['Files/a'];
        yield 'symlink to outside' => ['files/link'];
        yield 'below symlink' => ['files/link/x'];
        yield 'symlink inside files' => ['files/a/b/inner-link'];
        yield 'invalid utf8' => ["files/\xff"];
    }

    #[DataProvider('invalidPaths')]
    public function testRejects(string $input): void
    {
        try {
            $this->path->check($input);
            $this->fail('Expected invalid_input for '.json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (AgentException $e) {
            $this->assertSame('invalid_input', $e->errorCode);
            $this->assertSame(2, $e->exitCode());
        }
    }

    public function testUploadFolderMayBeSymlink(): void
    {
        $dir = realpath(sys_get_temp_dir()).'/acli-path-link-'.bin2hex(random_bytes(4));
        mkdir($dir.'/real/x', 0777, true);
        symlink($dir.'/real', $dir.'/files');

        try {
            $this->assertSame('files/x', (new FilePath($dir, 'files'))->check('files/x'));
        } finally {
            unlink($dir.'/files');
            rmdir($dir.'/real/x');
            rmdir($dir.'/real');
            rmdir($dir);
        }
    }

    public function testOtherBaseKeepsTheSameChecks(): void
    {
        mkdir($this->dir.'/templates');
        symlink($this->dir.'/outside', $this->dir.'/templates/link');

        try {
            $templates = $this->path->forBase('templates');
            $this->assertSame('templates/a.html5', $templates->check('templates/a.html5'));

            foreach (['files/a', 'templates/../files/a', 'templates/link', 'templates/link/x.html5', 'templatesX/a'] as $input) {
                try {
                    $templates->check($input);
                    $this->fail($input);
                } catch (AgentException $e) {
                    $this->assertSame('invalid_input', $e->errorCode, $input);
                }
            }

            $this->assertSame('files/a', $this->path->check('files/a'));
        } finally {
            unlink($this->dir.'/templates/link');
            rmdir($this->dir.'/templates');
        }
    }
}
