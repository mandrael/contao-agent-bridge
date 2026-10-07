<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ConsoleRunner;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\RunLock;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolCatalog;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolDispatcher;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Symfony\Component\Process\Process;
use PHPUnit\Framework\TestCase;

class ToolDispatcherTest extends TestCase
{
    private FakeProject $project;

    private Connection $db;

    protected function setUp(): void
    {
        $this->project = new FakeProject();
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
    }

    public function testExit0IsAResultWithTheJsonOfTheCommand(): void
    {
        $result = $this->call('record_get', ['table' => 'tl_content', 'id' => 1]);

        $this->assertFalse($result->isError);
        $this->assertSame('ok', $result->structuredContent->status);
        $this->assertEquals(json_decode($result->content[0]->text), $result->structuredContent);
        // --operator kommt vom Schlüssel, steht vor "--" und gehört dem Server
        $this->assertSame(['agent:record:get', '--env=prod', '--no-interaction', '--operator=claude', '--', 'tl_content', '1'], $result->structuredContent->argv);
    }

    public function testExit2And3AreToolErrorsWithTheJsonOfTheCommand(): void
    {
        foreach ([2 => 'not_found', 3 => 'denied'] as $mode => $code) {
            $result = $this->call('record_get', ['table' => 'tl_content', 'id' => $mode]);

            $this->assertTrue($result->isError);
            $this->assertSame($code, $result->structuredContent->code);
            // leeres Objekt "fields" bleibt ein Objekt, im Text wie in structuredContent
            $this->assertEquals(new \stdClass(), $result->structuredContent->fields);
            $this->assertStringContainsString('"fields":{}', $result->content[0]->text);
        }
    }

    public function testExit1AndGarbageAreGenericAndTheDetailsGoToTheLog(): void
    {
        foreach ([8, 4] as $mode) {
            $result = $this->call('record_get', ['table' => 'tl_content', 'id' => $mode]);

            $this->assertTrue($result->isError);
            $this->assertSame('Internal error. The details are in the system log.', $result->content[0]->text);
            $this->assertNull($result->structuredContent);
        }

        // Ins Protokoll nur Exit, Code und Klasse, nie der Meldungstext (Pfade, SQL, Zugangsdaten)
        $log = implode("\n", $this->db->fetchFirstColumn('SELECT text FROM tl_log'));
        $this->assertStringContainsString('exit=1 code=internal class=PDOException', $log);
        $this->assertStringNotContainsString('secret_column', $log);
        $this->assertStringNotContainsString('SELECT', $log);
        $this->assertSame('contao-agent-bridge/claude', $this->db->fetchOne('SELECT browser FROM tl_log LIMIT 1'));
    }

    public function testInconsistentKeepsTheWarningButNotTheDetails(): void
    {
        $result = $this->call('record_get', ['table' => 'tl_content', 'id' => 7]);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('Do not repeat it', $result->content[0]->text);
        $this->assertStringNotContainsString('/secret/path', $result->content[0]->text);
    }

    public function testTimeoutIsStatusUnknown(): void
    {
        $result = $this->call('record_get', ['table' => 'tl_content', 'id' => 6], $this->project->runner(1));

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('Timed out after 1 s', $result->content[0]->text, 'the real limit, not a constant');
        $this->assertStringContainsString('status is unknown', $result->content[0]->text);

        // Prozess ist beendet, Sperre frei: der nächste Schreibaufruf läuft sofort (nicht busy)
        $pid = (int) file_get_contents($this->project->dir.'/child.pid');
        usleep(200000);
        exec('kill -0 '.$pid.' 2>/dev/null', $output, $alive);
        $this->assertNotSame(0, $alive, 'the child was killed');
        $again = $this->call('record_update', ['table' => 'tl_content', 'id' => 1, 'values' => ['a' => 'b']], $this->project->runner(120, ConsoleRunner::MAX_OUTPUT, 1));
        $this->assertFalse($again->isError);

        // Auch ein Schreibaufruf, der ins Zeitlimit läuft, meldet "Status unbekannt" und gibt die Sperre frei
        $write = $this->call('record_update', ['table' => 'tl_content', 'id' => 6, 'values' => ['a' => 'b']], $this->project->runner(1, ConsoleRunner::MAX_OUTPUT, 1));
        $this->assertStringContainsString('status is unknown', $write->content[0]->text);
        $this->assertFalse($this->call('record_update', ['table' => 'tl_content', 'id' => 1, 'values' => ['a' => 'b']], $this->project->runner(120, ConsoleRunner::MAX_OUTPUT, 1))->isError, 'lock free after the timeout');
        $this->assertStringContainsString('exit=timeout', (string) $this->db->fetchOne('SELECT text FROM tl_log'));
    }

    public function testOutputLimitIsStatusUnknown(): void
    {
        $result = $this->call('record_get', ['table' => 'tl_content', 'id' => 5], $this->project->runner(30, 1000));

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('exceeded the limit', $result->content[0]->text);
    }

    public function testClientInputOutsideTheListNeverStartsAProcess(): void
    {
        $this->expectException(ToolCallException::class);

        $this->call('record_get', ['table' => 'tl_content', 'id' => 1, 'operator' => 'it-admin']);
    }

    public function testWritesAnswerBusyWhileAnotherWriteHoldsTheLock(): void
    {
        mkdir($this->project->dir.'/var/agent-bridge', 0o700, true);
        $holder = new Process([$this->project->dir.'/bin/flock', '-w', '1', $this->project->dir.'/var/agent-bridge/write.lock', 'sleep', '4']);
        $holder->start();
        usleep(500000);

        $result = $this->call('record_update', ['table' => 'tl_content', 'id' => 1, 'values' => ['a' => 'b']], $this->project->runner(120, ConsoleRunner::MAX_OUTPUT, 1));

        $this->assertTrue($result->isError);
        $this->assertSame('busy', $result->structuredContent->code);
        $this->assertEquals(new \stdClass(), $result->structuredContent->fields);
        $this->assertStringContainsString('exit=busy', (string) $this->db->fetchOne('SELECT text FROM tl_log'));
        $holder->stop(0, \SIGKILL);

        // Frei: derselbe Aufruf läuft; stdin trägt die Werte, --operator steht im Befehl
        $result = $this->call('record_update', ['table' => 'tl_content', 'id' => 1, 'values' => ['headline' => 'x']]);
        $this->assertFalse($result->isError);
        $this->assertSame('{"headline":"x"}', $result->structuredContent->stdin);
    }

    public function testReadsAreLimitedToTwoAtATimeAndIndependentOfWrites(): void
    {
        $lock = new RunLock($this->project->dir.'/var/agent-bridge', 0.2);
        $one = $lock->acquire(RunLock::READ);
        $two = $lock->acquire(RunLock::READ);
        $this->assertNotNull($one);
        $this->assertNotNull($two);
        $this->assertNull($lock->acquire(RunLock::READ));
        $this->assertNotNull($write = $lock->acquire(RunLock::WRITE));

        foreach ([$one, $two, $write] as $handle) {
            fclose($handle);
        }

        $this->assertNotNull($again = $lock->acquire(RunLock::READ));
        fclose($again);
    }

    public function testTwoWritesNeverRunAtTheSameTimeButTwoReadsDo(): void
    {
        $write = $this->parallel('record_update', 'lock');
        $this->assertCount(2, $write);
        $this->assertGreaterThanOrEqual(min(array_column($write, 'end')) - 0.001, max(array_column($write, 'start')), 'the second write started only after the first one ended');

        unlink($this->project->dir.'/stamps.txt');
        $read = $this->parallel('record_get', 'lock');
        $this->assertLessThan(min(array_column($read, 'end')), max(array_column($read, 'start')), 'two reads overlap');
    }

    public function testWithoutTheLockTheMeasurementShowsOverlap(): void
    {
        $runs = $this->parallel('record_update', 'nolock');

        $this->assertCount(2, $runs);
        $this->assertLessThan(min(array_column($runs, 'end')), max(array_column($runs, 'start')), 'counter-proof: without the lock the writes overlap, so the test above can fail');
    }

    public function testOrphanedChildKeepsTheLockAndEndsAfterTheTimeLimit(): void
    {
        // Das Kind schläft 30 s, das Limit ist 4 s. Der Webprozess stirbt hart (SIGKILL): das Kind darf weiterleben, aber
        // nur bis Limit + 5 s, und die Schreibsperre bleibt an ihm, bis es endet.
        $web = new Process([\PHP_BINARY, __DIR__.'/harness.php', $this->project->dir, 'orphan']);
        $web->start();

        for ($i = 0; $i < 50 && !is_file($this->project->dir.'/child.pid'); ++$i) {
            usleep(100000);
        }

        $pid = (int) file_get_contents($this->project->dir.'/child.pid');
        $this->assertGreaterThan(0, $pid);
        $web->stop(0, \SIGKILL);
        $killedAt = microtime(true);
        $this->assertTrue($this->alive($pid), 'the orphan is still running right after the web process died');

        // Zweiter Schreibaufruf: wartet, solange das Kind lebt, und läuft danach
        $result = $this->project->runner(120, ConsoleRunner::MAX_OUTPUT, 20)->run('agent:x', [], ['10'], null, null, true);
        $waited = microtime(true) - $killedAt;

        $this->assertSame(0, $result['exit']);
        $this->assertFalse($this->alive($pid), 'the orphan is gone');
        $this->assertGreaterThan(1.0, $waited, 'the second write waited for the orphan');
        $this->assertLessThan(4 + 5 + 3, $waited, 'the orphan ended by limit + 5 s');
        $runs = $this->project->stamps();
        $this->assertCount(1, $runs);
        $this->assertGreaterThan($killedAt + 1.0, $runs[0]['start'], 'the second write started only after the orphan ended');
    }

    private function alive(int $pid): bool
    {
        exec('kill -0 '.$pid.' 2>/dev/null', $output, $code);

        return 0 === $code;
    }

    /**
     * @return list<array{pid: string, start: float, end: float}>
     */
    private function parallel(string $tool, string $mode): array
    {
        $processes = [];

        foreach ([1, 2] as $unused) {
            $processes[] = $process = new Process([\PHP_BINARY, __DIR__.'/harness.php', $this->project->dir, $mode, $tool]);
            $process->start();
        }

        foreach ($processes as $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        }

        return $this->project->stamps();
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(string $tool, array $arguments, ?ConsoleRunner $runner = null, ?RunLock $lock = null): CallToolResult
    {
        $dispatcher = new ToolDispatcher(
            new ToolCatalog(),
            $runner ?? $this->project->runner(),
            $lock ?? new RunLock($this->project->dir.'/var/agent-bridge'),
            new McpAudit($this->db),
            'claude',
            false,
            false,
        );

        return $dispatcher->handle(new ToolReference(new Tool($tool, null, ['type' => 'object'], null, null), static fn () => null), $arguments);
    }
}
