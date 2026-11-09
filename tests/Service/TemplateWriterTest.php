<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use FOS\HttpCache\CacheInvalidator;
use FOS\HttpCache\ProxyClient\Invalidation\ClearCapable;
use FOS\HttpCache\ProxyClient\ProxyClient;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\TemplateWriter;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Gegenprobe zu (Cache-Fehler nach dem Austausch): Ein HTTP-Cache-Client, der beim Leeren wirft, ergibt
 * „failed“ statt „cleared“; replace() macht daraus Exit 1 inconsistent mit Sicherungskennung.
 */
class TemplateWriterTest extends TestCase
{
    public function testFailingHttpCacheIsReportedAndTwigCacheIsRemoved(): void
    {
        $twigCache = sys_get_temp_dir().'/agent-twig-'.bin2hex(random_bytes(4));
        mkdir($twigCache.'/ab', 0777, true);
        touch($twigCache.'/ab/compiled.php');

        $client = new class() implements ProxyClient, ClearCapable {
            public function clear(): static
            {
                throw new \RuntimeException('proxy down');
            }

            public function flush(): int
            {
                return 0;
            }
        };

        $writer = (new \ReflectionClass(TemplateWriter::class))->newInstanceWithoutConstructor();
        $twig = new Environment(new ArrayLoader(), ['cache' => $twigCache]);

        // Nur die beiden Abhängigkeiten von invalidate(); readonly lässt sich nur im Klassenkontext setzen.
        \Closure::bind(function () use ($twig, $client): void {
            $this->twig = $twig;
            $this->httpCache = new CacheInvalidator($client);
        }, $writer, TemplateWriter::class)();

        $caches = \Closure::bind(fn (): array => $this->invalidate('/nonexistent/x.html5', 'templates/x.html5'), $writer, TemplateWriter::class)();

        $this->assertSame('cleared', $caches['twig']);
        $this->assertDirectoryDoesNotExist($twigCache);
        $this->assertSame('failed: proxy down', $caches['http']);
    }

    public function testBackupFoldersMustBeOwnRealFolders(): void
    {
        $project = sys_get_temp_dir().'/agent-own-'.bin2hex(random_bytes(4));
        mkdir($project.'/elsewhere', 0700, true);
        mkdir($project.'/var/agent-bridge', 0700, true);
        $writer = (new \ReflectionClass(TemplateWriter::class))->newInstanceWithoutConstructor();
        \Closure::bind(function () use ($project): void {
            $this->projectDir = $project;
        }, $writer, TemplateWriter::class)();
        $check = \Closure::bind(fn (array $folders) => $this->assertOwnFolders($folders), $writer, TemplateWriter::class);

        try {
            // Echte eigene Ordner und fehlende gehen durch.
            $check(['var/agent-bridge', 'var/agent-bridge/template-backups']);

            symlink($project.'/elsewhere', $project.'/var/agent-bridge/template-backups');

            try {
                $check(['var/agent-bridge', 'var/agent-bridge/template-backups']);
                $this->fail('Expected the symlink to be refused');
            } catch (AgentException $e) {
                $this->assertSame([3, 'denied'], [$e->exitCode(), $e->errorCode]);
                $this->assertStringContainsString('template-backups', $e->getMessage());
            }
        } finally {
            @unlink($project.'/var/agent-bridge/template-backups');
            @rmdir($project.'/var/agent-bridge');
            @rmdir($project.'/var');
            @rmdir($project.'/elsewhere');
            @rmdir($project);
        }
    }

    /**
     * Gegenprobe: Zwischen Prüfung und Entfernen ersetzt jemand die Datei. Die fremde Fassung geht
     * nie verloren: zurück an ihren Platz (Exit 4) bzw., wenn dort schon wieder etwas liegt, in der Sicherung.
     */
    public function testRemoveIfUnchangedNeverLosesAForeignVersion(): void
    {
        $dir = sys_get_temp_dir().'/agent-remove-'.bin2hex(random_bytes(4));
        mkdir($dir.'/backup', 0777, true);
        $remove = new \ReflectionMethod(TemplateWriter::class, 'removeIfUnchanged');
        $ours = hash('sha256', 'ours');

        try {
            // Unverändert: entfernt, nichts bleibt liegen.
            file_put_contents($dir.'/t.html5', 'ours');
            $remove->invoke(null, $dir.'/t.html5', $ours, $dir.'/backup/removed', 'templates/t.html5', 'id');
            $this->assertFileDoesNotExist($dir.'/t.html5');
            $this->assertFileDoesNotExist($dir.'/backup/removed');

            // Fremde Fassung: Exit 4, die Datei liegt byte-gleich wieder da.
            file_put_contents($dir.'/t.html5', 'foreign');

            try {
                $remove->invoke(null, $dir.'/t.html5', $ours, $dir.'/backup/removed', 'templates/t.html5', 'id');
                $this->fail('Expected a conflict');
            } catch (AgentException $e) {
                $this->assertSame([4, 'conflict'], [$e->exitCode(), $e->errorCode]);
            }

            $this->assertSame('foreign', file_get_contents($dir.'/t.html5'));
            $this->assertFileDoesNotExist($dir.'/backup/removed');

            // Fremde Fassung, und bevor sie zurück kann, legt noch jemand eine Datei an: beide bleiben erhalten.
            file_put_contents($dir.'/t.html5', 'foreign');

            try {
                $remove->invoke(null, $dir.'/t.html5', $ours, $dir.'/backup/removed', 'templates/t.html5', 'id', static fn () => file_put_contents($dir.'/t.html5', 'newer'));
                $this->fail('Expected inconsistent');
            } catch (AgentException $e) {
                $this->assertSame([1, 'inconsistent'], [$e->exitCode(), $e->errorCode]);
            }

            $this->assertSame('newer', file_get_contents($dir.'/t.html5'));
            $this->assertSame('foreign', file_get_contents($dir.'/backup/removed'));

            // Verschobene Datei nicht prüfbar (hier: verschwunden): kein Wegräumen, inconsistent statt Ausnahme.
            unlink($dir.'/backup/removed');
            unlink($dir.'/t.html5');
            file_put_contents($dir.'/t.html5', 'ours');

            try {
                $remove->invoke(null, $dir.'/t.html5', $ours, $dir.'/backup/removed', 'templates/t.html5', 'id', static fn () => unlink($dir.'/backup/removed'));
                $this->fail('Expected inconsistent');
            } catch (AgentException $e) {
                $this->assertSame([1, 'inconsistent'], [$e->exitCode(), $e->errorCode]);
            }
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
        }
    }
}
