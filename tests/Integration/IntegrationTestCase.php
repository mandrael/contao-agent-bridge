<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Läuft auf dem Host gegen eine DDEV-Instanz (ACLI_DDEV=<Instanzordner>). Ohne ACLI_DDEV wird übersprungen.
 * Nachweise kommen unabhängig vom Befehl aus der Datenbank und per HTTP aus dem Frontend.
 * Die Instanz braucht die Operatoren it-admin, it-editor und it-norights (siehe CLAUDE.md).
 */
abstract class IntegrationTestCase extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $dir = (string) getenv('ACLI_DDEV');

        if ('' === $dir || !is_dir($dir.'/.ddev')) {
            $this->markTestSkipped('ACLI_DDEV is not set to a DDEV project.');
        }

        $this->dir = $dir;
    }

    protected function instanceDir(): string
    {
        return $this->dir;
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|string|null $stdin JSON-Werte oder rohe Bytes (agent:file:upload)
     *
     * @return array{int, array<string, mixed>}
     */
    protected function console(array $args, array|string|null $stdin = null): array
    {
        $input = null === $stdin || \is_string($stdin) ? $stdin : json_encode($stdin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $output = $this->exec(['ddev', 'exec', 'contao-console', ...$args], $input, $exitCode);

        // Vertrag: stdout ist genau eine JSON-Zeile.
        $this->assertSame(1, substr_count($output, "\n"), 'Expected exactly one line of output: '.$output);

        return [$exitCode, json_decode($output, true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * @return list<list<string>>
     */
    protected function sql(string $query): array
    {
        $output = $this->exec(['ddev', 'mysql', '-N', '-B', '-e', $query], null, $exitCode);
        $this->assertSame(0, $exitCode, $output);

        // Leere Zeilen sind leere Werte, nur der abschließende Zeilenumbruch wird entfernt.
        return '' === $output ? [] : array_map(static fn (string $line) => explode("\t", $line), explode("\n", rtrim($output, "\n")));
    }

    protected function sqlValue(string $query): string|null
    {
        return $this->sql($query)[0][0] ?? null;
    }

    /**
     * @return array{string, string} Header und Body
     */
    protected function http(string $path): array
    {
        $url = 'https://'.basename($this->dir).'.ddev.site/'.ltrim($path, '/');
        $raw = $this->exec(['curl', '-sk', '-D', '-', $url], null, $exitCode);

        return explode("\r\n\r\n", $raw, 2) + ['', ''];
    }

    /**
     * Anfragen aus dem Web-Container direkt an Apache (`--resolve <host>:<port>:127.0.0.1`): der Peer ist dann 127.0.0.1 und
     * kein Router dazwischen. Über den DDEV-Router (Anfrage vom Host) ist der Peer die Adresse des Router-Containers und
     * Traefik setzt X-Forwarded-For selbst (belegt: bei vertrautem Peer 'REMOTE_ADDR' zählten zwei Anfragen mit verschiedenem
     * erfundenem X-Forwarded-For dieselbe IP). Nur so sind Peer und X-Forwarded-For unabhängig steuerbar.
     * Port 443 = TLS am Apache (HTTPS=on), Port 80 = Klartext (Apache setzt HTTPS=on nur bei X-Forwarded-Proto mit "https").
     *
     * @param list<string> $headers
     *
     * @return list<int> HTTP-Status je Anfrage
     */
    protected function requestsInside(string $scheme, string $path, array $headers, string|null $body, string|null $bearer = null, int $times = 1): array
    {
        $host = basename($this->dir).'.ddev.site';
        $args = ['curl', '-sk', '-o', '/dev/null', '-w', '%{http_code}\n', '--max-time', '60', '--resolve', $host.':'.('https' === $scheme ? 443 : 80).':127.0.0.1', '-H', 'Expect:'];

        foreach ($headers as $header) {
            array_push($args, '-H', $header);
        }

        if (null !== $body) {
            array_push($args, '-X', 'POST', '--data-raw', $body);
        }

        // Der Schlüssel geht nur über stdin (curl -K -); mehrfach nur ohne Schlüssel (stdin ist nach der ersten Anfrage leer).
        null === $bearer ?: array_push($args, '-K', '-');
        $command = implode(' ', array_map('escapeshellarg', [...$args, $scheme.'://'.$host.$path]));
        $output = $this->exec(['ddev', 'exec', 1 === $times ? $command : 'for i in $(seq '.$times.'); do '.$command.'; done'], null === $bearer ? null : 'header = "Authorization: Bearer '.$bearer."\"\n", $exit);
        $this->assertSame(0, $exit, 'curl in the web container');

        return array_map('intval', array_filter(explode("\n", $output)));
    }

    protected function warmCache(string $page): void
    {
        $this->http($page);
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http($page)[0], 'Page must come from the HTTP cache');
    }

    /**
     * @param list<string> $command
     */
    protected function exec(array $command, string|null $input, int|null &$exitCode): string
    {
        if ('ddev' === ($command[0] ?? null)) {
            require_once __DIR__.'/../live/ddev-name.php';
            $command[0] = acli_ddev($this->dir);
        }

        $process = new Process($command, $this->dir, null, $input, 180);
        $process->run();
        $exitCode = $process->getExitCode();

        return $process->getOutput();
    }
}
