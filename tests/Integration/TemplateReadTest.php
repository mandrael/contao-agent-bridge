<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * T0: template:list und template:get (nur lesend, nur Admin). Nachweis der Prüfsummen mit sha256sum im Container.
 * Fixtures liegen in templates/acli-t0 (kein Theme-Ordner, wirkt auf keiner Seite) und werden einzeln entfernt.
 */
class TemplateReadTest extends IntegrationTestCase
{
    private const DIR = 'templates/acli-t0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->shell(
            'mkdir -p '.self::DIR.'/backend && cd '.self::DIR
            .' && printf "<p>override</p>\n" > ce_text.html5 && printf "x" > be_acli_t0.html5 && printf "x" > backend/b.html5'
            .' && printf "x" > Upper.HTML5 && printf "x" > plain.twig && printf "x" > nope.txt'
            .' && ln -sfn /etc/passwd pw.html5 && ln -sfn ../../files linkdir',
        );
    }

    protected function tearDown(): void
    {
        $this->shell('cd '.self::DIR.' && rm -f ce_text.html5 be_acli_t0.html5 backend/b.html5 Upper.HTML5 plain.twig nope.txt pw.html5 linkdir && rmdir backend && cd .. && rmdir acli-t0');
        parent::tearDown();
    }

    private function shell(string $command): string
    {
        $out = $this->exec(['ddev', 'exec', 'bash', '-c', $command], null, $exit);
        $this->assertSame(0, $exit, $out);

        return $out;
    }

    private function sha(string $path): string
    {
        return explode(' ', trim($this->shell('sha256sum '.escapeshellarg($path))))[0];
    }

    public function testListMatchesFilesystemAndSha256sum(): void
    {
        [$exit, $json] = $this->console(['agent:template:list', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertFalse($json['writeSwitch']['enabled']);

        $expected = array_filter(explode("\n", $this->shell('find templates -type f \( -name "*.html5" -o -name "*.html.twig" \) | LC_ALL=C sort')));
        $paths = array_column($json['templates'], 'path');
        $this->assertSame(array_values($expected), $paths);
        $this->assertSame(\count($paths), $json['count']);
        // Weder Symlinks noch andere Endungen noch Groß-/Kleinschreibung.
        $this->assertNotContains(self::DIR.'/pw.html5', $paths);
        $this->assertNotContains(self::DIR.'/Upper.HTML5', $paths);
        $this->assertNotContains(self::DIR.'/plain.twig', $paths);

        $sums = [];

        foreach (explode("\n", trim($this->shell('sha256sum '.implode(' ', array_map('escapeshellarg', $paths))))) as $line) {
            [$hash, $file] = explode('  ', $line, 2);
            $sums[$file] = $hash;
        }

        foreach ($json['templates'] as $entry) {
            $this->assertSame($sums[$entry['path']], $entry['sha256'], $entry['path']);
            $this->assertSame((int) trim($this->shell('stat -c %s '.escapeshellarg($entry['path']))), $entry['size']);
        }

        $by = array_column($json['templates'], null, 'path');
        $this->assertTrue($by[self::DIR.'/ce_text.html5']['overridesCore']);
        $this->assertTrue($by['templates/mod_article.html.twig']['overridesCore']);
        $this->assertFalse($by['templates/content_element/text/slider.html.twig']['overridesCore']);
        $this->assertTrue($by[self::DIR.'/ce_text.html5']['writable']);
        $this->assertFalse($by[self::DIR.'/be_acli_t0.html5']['writable']);
        $this->assertFalse($by[self::DIR.'/backend/b.html5']['writable']);
    }

    public function testGetReturnsContentHashAndCoreOrigin(): void
    {
        [$exit, $json] = $this->console(['agent:template:get', self::DIR.'/ce_text.html5', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($this->sha(self::DIR.'/ce_text.html5'), $json['sha256']);
        $this->assertSame("<p>override</p>\n", $json['content']);
        $this->assertTrue($json['overridesCore']);
        $this->assertSame('vendor/contao/core-bundle/contao/templates/elements/ce_text.html5', $json['core']['path']);
        $this->assertArrayNotHasKey('content', $json['core']);

        [, $with] = $this->console(['agent:template:get', self::DIR.'/ce_text.html5', '--with-core', '--operator=it-admin']);
        $this->assertSame($this->sha($json['core']['path']), $with['core']['sha256']);
        $this->assertSame(trim($this->shell('cat '.$json['core']['path'])), trim($with['core']['content']));

        [, $twig] = $this->console(['agent:template:get', 'templates/content_element/text/slider.html.twig', '--operator=it-admin']);
        $this->assertSame('twig', $twig['type']);
        $this->assertNull($twig['core']);
        $this->assertSame($this->sha('templates/content_element/text/slider.html.twig'), $twig['sha256']);

        [, $backend] = $this->console(['agent:template:get', self::DIR.'/be_acli_t0.html5', '--operator=it-admin']);
        $this->assertFalse($backend['writable']);
    }

    public function testNonAdminsAndMissingOperatorAreRefused(): void
    {
        foreach (['it-editor', 'it-norights'] as $operator) {
            [$exit, $json] = $this->console(['agent:template:list', '--operator='.$operator]);
            $this->assertSame(3, $exit, json_encode($json));
            $this->assertSame('denied', $json['code']);

            [$exit] = $this->console(['agent:template:get', 'templates/mod_article.html.twig', '--operator='.$operator]);
            $this->assertSame(3, $exit);
        }

        [$exit] = $this->console(['agent:template:list', '--operator=unknown']);
        $this->assertSame(3, $exit);
        [$exit] = $this->console(['agent:template:list']);
        $this->assertSame(2, $exit);
        [$exit] = $this->console(['agent:template:get', 'templates/mod_article.html.twig']);
        $this->assertSame(2, $exit);
    }

    public function testBadPathsExitTwo(): void
    {
        foreach ([
            'templates/../files/x.html5', 'templates/acli-t0/../../composer.json', '/etc/passwd', 'files/acli-test/x.html5',
            'templates-x/a.html5', 'composer.json', self::DIR.'/pw.html5', self::DIR.'/linkdir/x.html5',
            self::DIR.'/Upper.HTML5', self::DIR.'/plain.twig', self::DIR.'/nope.txt', 'templates/rsce_acli_simple_config.php',
            'templates', self::DIR,
        ] as $path) {
            [$exit, $json] = $this->console(['agent:template:get', $path, '--operator=it-admin']);
            $this->assertSame(2, $exit, $path.' '.json_encode($json));
            $this->assertArrayNotHasKey('content', $json, $path);
        }

        [$exit, $json] = $this->console(['agent:template:get', 'templates/does-not-exist.html5', '--operator=it-admin']);
        $this->assertSame([2, 'not_found'], [$exit, $json['code']]);
    }
}
