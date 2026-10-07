<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Mandrael\ContaoAgentBridgeBundle\Mcp\ConsoleRunner;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpConfigException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class ConsoleRunnerTest extends TestCase
{
    public function testEnvRemovesEveryInheritedVariable(): void
    {
        $env = ConsoleRunner::env(['DATABASE_URL' => 'x', 'APP_SECRET' => 'y', 'PATH' => '/bin', 'argv' => [], 0 => 'z']);

        $this->assertFalse($env['DATABASE_URL']);
        $this->assertFalse($env['APP_SECRET']);
        $this->assertFalse($env['argv']);
        $this->assertSame('prod', $env['APP_ENV']);
        $this->assertSame(['APP_ENV', 'HOME', 'LANG', 'PATH'], $this->kept($env));
    }

    /**
     * @param list<string> $options
     * @param list<string> $positionals
     */
    #[DataProvider('injections')]
    public function testRejectsValuesThatLookLikeOptions(array $options, array $positionals, string $operator): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ConsoleRunner('/nonexistent', '/nonexistent/php'))->run('agent:describe', $options, $positionals, $operator);
    }

    public static function injections(): iterable
    {
        yield 'positional -e' => [[], ['-edev'], 'claude'];
        yield 'positional --env' => [[], ['--env=dev'], 'claude'];
        yield 'option value -' => [['--type=-edev'], [], 'claude'];
        yield 'short option' => [['-edev'], [], 'claude'];
        yield 'empty value' => [['--type='], [], 'claude'];
        yield 'operator -' => [[], [], '--env=dev'];
    }

    public function testRunsTheCommandWithAFixedArgvAndACleanEnvironment(): void
    {
        putenv('MCP_TEST_SECRET=geheim');
        $project = new FakeProject();

        try {
            $result = $project->runner()->run('agent:record:update', ['--dry-run', '--if-match='.str_repeat('a', 40)], ['tl_content', '1'], 'claude', '{"headline":"x"}', true);
        } finally {
            putenv('MCP_TEST_SECRET');
        }

        $json = json_decode($result['stdout'], true);

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['agent:record:update', '--env=prod', '--no-interaction', '--dry-run', '--if-match='.str_repeat('a', 40), '--operator=claude', '--', 'tl_content', '1'], $json['argv']);
        $this->assertSame('{"headline":"x"}', $json['stdin']);
        $this->assertNotContains('MCP_TEST_SECRET', $json['env']);
        $this->assertSame(realpath($project->dir), realpath($json['cwd']));
    }

    public function testOmitsTheOperatorOptionForCommandsWithoutIt(): void
    {
        $project = new FakeProject();
        $json = json_decode($project->runner()->run('agent:inventory', [], ['1'], null)['stdout'], true);

        $this->assertNotContains('--operator=claude', $json['argv']);
        $this->assertSame(['agent:inventory', '--env=prod', '--no-interaction', '--', '1'], $json['argv']);
    }

    public function testTimeoutIsEnforcedInTheChildAndEndsIt(): void
    {
        $project = new FakeProject();
        $start = microtime(true);
        $result = $project->runner(1)->run('agent:x', [], ['6'], null);

        $this->assertContains($result['exit'], ConsoleRunner::TIMEOUT_EXITS);
        $this->assertLessThan(4.0, microtime(true) - $start);
        $this->assertFalse($this->alive((int) file_get_contents($project->dir.'/child.pid')), 'the child is gone');
    }

    public function testWriteWaitsForTheLockAndAnswersTheBusyExit(): void
    {
        $project = new FakeProject();
        $holder = $this->holdLock($project, 5);

        try {
            // Wartezeit kürzer als die Haltezeit: busy
            $this->assertSame(ConsoleRunner::BUSY_EXIT, $project->runner(30, ConsoleRunner::MAX_OUTPUT, 1)->run('agent:x', [], ['1'], null, null, true)['exit']);

            // Wartezeit länger: der Aufruf wartet und läuft danach
            $start = microtime(true);
            $result = $project->runner(30, ConsoleRunner::MAX_OUTPUT, 20)->run('agent:x', [], ['1'], null, null, true);
            $this->assertSame(0, $result['exit']);
            $this->assertGreaterThan(1.0, microtime(true) - $start, 'it waited for the holder');
            $this->assertFalse($holder->isRunning(), 'it ran only after the holder let go');
        } finally {
            $holder->stop(0);
        }

        // Lesen kennt die Sperre nicht: läuft, während der Halter noch hält
        $holder = $this->holdLock($project, 30);

        try {
            $this->assertSame(0, $project->runner(30, ConsoleRunner::MAX_OUTPUT, 1)->run('agent:x', [], ['1'], null)['exit']);
            $this->assertTrue($holder->isRunning(), 'the holder still held the lock');
        } finally {
            $holder->stop(0);
        }
    }

    /**
     * Hält die Schreibsperre für $seconds, und kehrt erst zurück, wenn der Halter sie nachweislich hat (Marker-Datei):
     * ein fester usleep reichte unter Last nicht, weil der Python-Start des Halters länger als die Pause dauern kann
     * und der Aufruf dann die freie Sperre bekam statt busy.
     */
    private function holdLock(FakeProject $project, int $seconds): Process
    {
        @mkdir($project->dir.'/var/agent-bridge', 0o700, true);
        $ready = $project->dir.'/lock-held-'.bin2hex(random_bytes(3));
        $holder = new Process([$project->dir.'/bin/flock', '-w', '60', $project->dir.'/var/agent-bridge/write.lock', 'sh', '-c', 'touch "$0"; exec sleep '.$seconds, $ready]);
        $holder->start();

        for ($end = microtime(true) + 30; !file_exists($ready); usleep(20000)) {
            if (microtime(true) > $end || !$holder->isRunning()) {
                $this->fail('the holder did not get the lock: '.$holder->getErrorOutput());
            }
        }

        return $holder;
    }

    public function testMissingTimeoutOrFlockIsAConfigurationError(): void
    {
        $project = new FakeProject();

        foreach ([['/nonexistent/timeout', $project->dir.'/bin/flock', 'agent_bridge.mcp.timeout_binary'], [FakeProject::timeoutBinary(), '/nonexistent/flock', 'agent_bridge.mcp.flock_binary']] as [$timeout, $flock, $parameter]) {
            try {
                (new ConsoleRunner($project->dir, \PHP_BINARY, 120, 1000, $timeout, $flock))->assertBinaries();
                $this->fail($parameter);
            } catch (McpConfigException $e) {
                $this->assertStringContainsString($parameter, $e->getMessage());
            }
        }

        $project->runner()->assertBinaries();
        $this->addToAssertionCount(1);
    }

    private function alive(int $pid): bool
    {
        usleep(200000);
        exec('kill -0 '.$pid.' 2>/dev/null', $output, $code);

        return 0 === $code;
    }

    public function testOutputOverTheLimitIsDiscarded(): void
    {
        $project = new FakeProject();
        $result = $project->runner(30, 1000)->run('agent:x', [], ['5'], null);

        $this->assertTrue($result['truncated']);
        $this->assertSame('', $result['stdout']);
    }

    /**
     * @param array<string, string|false> $env
     *
     * @return list<string>
     */
    private function kept(array $env): array
    {
        $kept = array_keys(array_filter($env, static fn ($v): bool => false !== $v));
        sort($kept);

        return $kept;
    }
}
