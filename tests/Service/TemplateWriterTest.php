<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use FOS\HttpCache\CacheInvalidator;
use FOS\HttpCache\ProxyClient\Invalidation\ClearCapable;
use FOS\HttpCache\ProxyClient\ProxyClient;
use Mandrael\ContaoAgentBridgeBundle\Service\TemplateWriter;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Gegenprobe zu Review T2 (Cache-Fehler nach dem Austausch): Ein HTTP-Cache-Client, der beim Leeren wirft, ergibt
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
}
