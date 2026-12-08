<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A1 Auffindbarkeit: Hinweis auf stderr nach cache:clear, about und schreibendem SQL (ACLI_DDEV=<Instanzordner>).
 * stdout und stderr werden getrennt erfasst. Der Hinweis ist standardmäßig aus: die Klasse schaltet ihn in der config.yaml
 * der Instanz ein (vorher gesichert, am Ende byte-gleich zurück, jeweils zweimal neu gebaut: der alte Container nach
 * cache:clear kennt den neuen Wert noch nicht). SQL ändert nie Daten (`WHERE 1=0`).
 */
class ConsoleHintTest extends TestCase
{
    private const HINT = '[contao-agent-bridge]';

    private static string $dir = '';

    /** config.yaml der Instanz vor dem Eingriff; null = Instanz fehlt oder setzt den Schalter schon selbst. */
    private static string|null $original = null;

    public static function setUpBeforeClass(): void
    {
        $dir = (string) getenv('ACLI_DDEV');

        if ('' === $dir || !is_dir($dir.'/.ddev')) {
            return;
        }

        self::$dir = $dir;
        $file = self::configFile();
        // Feste Sicherung neben der Datei (Rechte 600): bricht ein Lauf hart ab, stellt der nächste sie zuerst wieder her.
        $backup = $file.'.acli-console-hint.bak';

        if (is_file($backup)) {
            if (!rename($backup, $file)) {
                throw new \RuntimeException('Could not restore config.yaml from an aborted run');
            }

            self::applyConfig(file_get_contents($file));
        }

        $original = file_get_contents($file);

        if (!\is_string($original) || !str_contains($original, "parameters:\n") || str_contains($original, 'agent_bridge.console_hint')) {
            return;
        }

        if (!copy($file, $backup) || !chmod($backup, 0600) || file_get_contents($backup) !== $original) {
            throw new \RuntimeException('Backup of config.yaml failed');
        }

        self::$original = $original;
        self::applyConfig(self::withHint($original));
    }

    public static function tearDownAfterClass(): void
    {
        if (null === self::$original) {
            return;
        }

        $file = self::configFile();
        $backup = $file.'.acli-console-hint.bak';

        if (file_get_contents($backup) === self::$original) {
            rename($backup, $file);
        }

        self::applyConfig(self::$original);

        if (file_get_contents($file) !== self::$original) {
            throw new \RuntimeException('config.yaml is not byte-identical to the original');
        }
    }

    protected function setUp(): void
    {
        if ('' === self::$dir) {
            $this->markTestSkipped('ACLI_DDEV is not set to a DDEV project.');
        }

        if (null === self::$original) {
            $this->markTestSkipped('config.yaml already sets agent_bridge.console_hint (or has no parameters section).');
        }
    }

    public function testHintAfterCacheClearOnStderrOnly(): void
    {
        [$code, $stdout, $stderr] = $this->console(['cache:clear']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('was successfully cleared', $stdout);
        $this->assertStringNotContainsString(self::HINT, $stdout);
        $this->assertSame(1, substr_count($stderr, self::HINT), $stderr);
        $this->assertStringContainsString('agent:skill', $stderr);
    }

    public function testQuietFailureAndComposerStaySilent(): void
    {
        [$code, , $stderr] = $this->console(['cache:clear', '-q']);
        $this->assertSame([0, ''], [$code, $stderr]);

        [$code, , $stderr] = $this->console(['dbal:run-sql', 'update tl_nonexistent_agent_hint set a = 1']);
        $this->assertNotSame(0, $code);
        $this->assertStringNotContainsString(self::HINT, $stderr);

        [$code, , $stderr] = $this->console(['about'], 'COMPOSER_BINARY=/usr/bin/composer');
        $this->assertSame([0, ''], [$code, $stderr]);
        $this->assertSame(1, substr_count($this->console(['about'])[2], self::HINT));
    }

    public function testSqlHintOnlyForWritesOnContaoTables(): void
    {
        foreach (['dbal:run-sql', 'doctrine:query:sql'] as $command) {
            [$code, , $stderr] = $this->console([$command, 'update tl_content set tstamp = tstamp where 1=0']);
            $this->assertSame(0, $code);
            $this->assertSame(1, substr_count($stderr, self::HINT), $command.': '.$stderr);
            $this->assertStringContainsString('bypasses versions', $stderr);

            [$code, , $stderr] = $this->console([$command, 'select 1']);
            $this->assertSame([0, ''], [$code, $stderr], $command);
        }

        [, , $stderr] = $this->console(['dbal:run-sql', "/* x */ -- y\nUPDATE `tl_content` SET tstamp = tstamp WHERE 1=0"]);
        $this->assertSame(1, substr_count($stderr, self::HINT));
    }

    public function testJsonOutputUnchanged(): void
    {
        foreach ([['list', '--format=json'], ['agent:skill', '--format=json'], ['agent:skill', '--snippet', '--format=json']] as $args) {
            [$code, $stdout, $stderr] = $this->console($args);
            $this->assertSame([0, ''], [$code, $stderr], implode(' ', $args));
            $this->assertIsArray(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR));
        }

        $skill = json_decode($this->console(['agent:skill', '--snippet', '--format=json'])[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertContains('it-admin', $skill['operators']);
        $this->assertStringContainsString('/var/www/html', $skill['project_dir']);
        $this->assertStringNotContainsString('h.lewis', json_encode($skill));

        [, $stdout, ] = $this->console(['agent:record:get', 'tl_page', '1', '--operator=it-admin']);
        $this->assertSame(1, substr_count($stdout, "\n"));
        $this->assertSame('ok', json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['status']);
        $this->assertSame('', $this->console(['agent:record:get', 'tl_page', '1', '--operator=it-admin'])[2]);

        $list = $this->console(['list'])[1];
        $this->assertMatchesRegularExpression('/agent:skill\s+START HERE: /', $list);
    }

    public function testNoHintWhenOff(): void
    {
        $stdoutOn = $this->console(['cache:clear'])[1];

        try {
            self::applyConfig(str_replace("parameters:\n", "parameters:\n    agent_bridge.console_hint: false\n", self::$original));
            [$code, $stdoutOff, $stderr] = $this->console(['cache:clear']);

            $this->assertSame([0, ''], [$code, $stderr]);
            $this->assertSame($stdoutOn, $stdoutOff, 'stdout must be the same with and without the hint');
            $this->assertSame('', $this->console(['about'])[2]);
            $this->assertSame('', $this->console(['dbal:run-sql', 'update tl_content set tstamp = tstamp where 1=0'])[2]);
        } finally {
            self::applyConfig(self::withHint(self::$original));
        }

        $this->assertSame(1, substr_count($this->console(['cache:clear'])[2], self::HINT));
    }

    /**
     * Ohne Einstellung gilt `auto`: Hinweis, solange die Marke unter var/agent-bridge/ jünger als sieben Tage ist.
     */
    public function testAutoByDefaultFollowsMarker(): void
    {
        $marker = self::$dir.'/var/agent-bridge/console-hint-since';
        $before = @filemtime($marker);
        // Im Container setzen: Ein am Host geändertes Datum sieht er über das eingebundene Verzeichnis erst verzögert.
        $age = static fn (int $seconds) => (new Process([acli_ddev(self::$dir), 'exec', 'touch -d @'.(time() - $seconds).' var/agent-bridge/console-hint-since'], self::$dir))->mustRun();

        try {
            self::applyConfig(self::$original);
            $this->assertFileExists($marker, 'the first console run creates the marker');

            $age(3600);
            $this->assertSame(1, substr_count($this->console(['about'])[2], self::HINT));

            $age(8 * 86400);
            $this->assertSame('', $this->console(['about'])[2]);
        } finally {
            false === $before ? @unlink($marker) : touch($marker, $before);
            self::applyConfig(self::withHint(self::$original));
        }
    }

    private static function configFile(): string
    {
        return self::$dir.'/config/config.yaml';
    }

    private static function withHint(string $config): string
    {
        return str_replace("parameters:\n", "parameters:\n    agent_bridge.console_hint: true\n", $config);
    }

    private static function applyConfig(string $config): void
    {
        file_put_contents(self::configFile(), $config);
        self::console(['cache:clear']);
        self::console(['cache:clear']);
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string, string} Exit-Code, stdout, stderr
     */
    private static function console(array $args, string $env = ''): array
    {
        // ddev exec fügt Argumente ohne Quoting zusammen (Backticks würden ausgeführt): ein Kommando als eine Zeichenkette.
        require_once __DIR__.'/../live/ddev-name.php';
        $command = [acli_ddev(self::$dir), 'exec', trim($env.' contao-console '.implode(' ', array_map('escapeshellarg', $args)))];
        $process = new Process($command, self::$dir, null, null, 300);
        $process->run();

        // PHP-Deprecations fremder Pakete (tiny-compress-images auf PHP 8.4) erscheinen beim Neubau des Containers auf stderr.
        $stderr = (string) preg_replace('/^(PHP )?Deprecated:.*\n?/m', '', $process->getErrorOutput());

        return [(int) $process->getExitCode(), $process->getOutput(), $stderr];
    }
}
