<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\EventListener;

use Mandrael\ContaoAgentBridgeBundle\EventListener\ConsoleHintListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

class ConsoleHintListenerTest extends TestCase
{
    protected function setUp(): void
    {
        // Unter `composer gate` erbt PHPUnit die Composer-Variablen; der Listener schwiege dann in jedem Fall.
        $this->env = [getenv('COMPOSER_BINARY'), getenv('COMPOSER_DEV_MODE')];
        putenv('COMPOSER_BINARY');
        putenv('COMPOSER_DEV_MODE');
    }

    protected function tearDown(): void
    {
        foreach (['COMPOSER_BINARY', 'COMPOSER_DEV_MODE'] as $i => $name) {
            putenv(false === $this->env[$i] ? $name : $name.'='.$this->env[$i]);
        }
    }

    /**
     * @var array{string|false, string|false}
     */
    private array $env = [false, false];

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sqlProvider(): iterable
    {
        yield 'update' => ['UPDATE tl_content SET headline = 1 WHERE id = 3', true];
        yield 'lowercase' => ['update tl_content set text = 1', true];
        yield 'backticks' => ['DELETE FROM `tl_page` WHERE id = 1', true];
        yield 'insert' => ['INSERT INTO tl_news (headline) VALUES (1)', true];
        yield 'replace' => ['REPLACE INTO tl_member (id) VALUES (1)', true];
        yield 'truncate' => ['TRUNCATE TABLE tl_log', true];
        yield 'alter' => ['ALTER TABLE tl_content ADD x INT', true];
        yield 'drop' => ['DROP TABLE tl_content', true];
        yield 'leading block comment' => ["/* fix */ UPDATE tl_content SET a = 1", true];
        yield 'leading line comments' => ["-- fix\n# more\nUPDATE tl_content SET a = 1", true];
        yield 'second statement' => ['SELECT 1; UPDATE tl_content SET a = 1', true];
        yield 'select' => ['SELECT * FROM tl_content', false];
        yield 'select with update in comment' => ['/* UPDATE tl_content */ SELECT 1', false];
        yield 'commented out update' => ["-- UPDATE tl_content SET a = 1\nSELECT 1", false];
        yield 'update of a foreign table' => ['UPDATE users SET a = 1', false];
        yield 'show' => ['SHOW TABLES LIKE "tl_%"', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('sqlProvider')]
    public function testSqlDetection(string $sql, bool $expected): void
    {
        $this->assertSame($expected, ConsoleHintListener::isContaoWrite($sql));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int, bool}>
     */
    public static function decisionProvider(): iterable
    {
        yield 'cache:clear' => ['cache:clear', [], 0, true];
        yield 'cache:warmup' => ['cache:warmup', [], 0, true];
        yield 'fos:httpcache:clear' => ['fos:httpcache:clear', [], 0, true];
        yield 'contao:automator' => ['contao:automator', [], 0, true];
        yield 'about' => ['about', [], 0, true];
        yield 'failed command' => ['cache:clear', [], 1, false];
        yield 'other command' => ['list', [], 0, false];
        yield 'agent command' => ['agent:record:get', [], 0, false];
        yield 'write sql' => ['dbal:run-sql', ['sql' => 'update tl_content set a = 1 where 1 = 0'], 0, true];
        yield 'doctrine write sql' => ['doctrine:query:sql', ['sql' => 'DELETE FROM tl_log'], 0, true];
        yield 'select' => ['dbal:run-sql', ['sql' => 'select 1'], 0, false];
        yield 'write sql but failed' => ['dbal:run-sql', ['sql' => 'update tl_content set a = 1'], 1, false];
        yield 'default connection' => ['dbal:run-sql', ['sql' => 'update tl_content set a = 1', '--connection' => 'default'], 0, true];
        yield 'other connection' => ['dbal:run-sql', ['sql' => 'update tl_content set a = 1', '--connection' => 'other'], 0, false];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('decisionProvider')]
    public function testDecision(string $command, array $input, int $exitCode, bool $hint): void
    {
        $this->assertSame($hint ? 1 : 0, substr_count($this->terminate($command, $input, $exitCode), '[contao-agent-bridge]'));
    }

    public function testQuietDisabledAndComposerStaySilent(): void
    {
        $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_QUIET));
        $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, false));

        foreach (['COMPOSER_BINARY', 'COMPOSER_DEV_MODE'] as $variable) {
            putenv($variable.'=1');
            $this->assertSame('', $this->terminate('cache:clear', [], 0), $variable);
            putenv($variable);
        }
    }

    public function testNeedsConsoleOutput(): void
    {
        $event = new ConsoleTerminateEvent(new Command('cache:clear'), new ArrayInput([]), new BufferedOutput(), 0);
        (new ConsoleHintListener(true))($event);

        $this->addToAssertionCount(1);
    }

    public function testAutoModeShowsHintForSevenDaysAfterFirstRun(): void
    {
        $dir = sys_get_temp_dir().'/acli-hint-'.bin2hex(random_bytes(4));
        $marker = $dir.'/var/agent-bridge/console-hint-since';

        try {
            // Erster Lauf, auch unter Composer: Marke entsteht, der Hinweis bleibt dort still.
            putenv('COMPOSER_BINARY=1');
            $this->assertSame('', $this->terminate('about', [], 0, OutputInterface::VERBOSITY_NORMAL, 'auto', $dir));
            putenv('COMPOSER_BINARY');
            $this->assertFileExists($marker);

            $this->assertSame(1, substr_count($this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, 'auto', $dir), '[contao-agent-bridge]'));

            touch($marker, time() - ConsoleHintListener::AUTO_DAYS * 86400 + 3600);
            $this->assertSame(1, substr_count($this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, 'auto', $dir), '[contao-agent-bridge]'));

            touch($marker, time() - ConsoleHintListener::AUTO_DAYS * 86400 - 1);
            $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, 'auto', $dir));

            // true zeigt unabhängig von der Marke, false nie.
            $this->assertSame(1, substr_count($this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, true, $dir), '[contao-agent-bridge]'));
            $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, false, $dir));
        } finally {
            putenv('COMPOSER_BINARY');
            @unlink($marker);
            @rmdir(\dirname($marker));
            @rmdir($dir.'/var');
            @rmdir($dir);
        }
    }

    public function testAutoModeStaysSilentWithoutWritableMarker(): void
    {
        $dir = sys_get_temp_dir().'/acli-hint-'.bin2hex(random_bytes(4));
        file_put_contents($dir, 'kein Ordner');

        try {
            $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, 'auto', $dir));
            $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, 'auto', ''));
            $this->assertSame('', $this->terminate('cache:clear', [], 0, OutputInterface::VERBOSITY_NORMAL, 'yes', $dir));
        } finally {
            @unlink($dir);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function terminate(string $name, array $input, int $exitCode, int $verbosity = OutputInterface::VERBOSITY_NORMAL, bool|string $enabled = true, string $projectDir = ''): string
    {
        $command = new Command($name);

        if (str_contains($name, 'sql')) {
            $command->setDefinition(new InputDefinition([new InputArgument('sql'), new InputOption('connection', null, InputOption::VALUE_REQUIRED)]));
        }

        $stderr = new BufferedOutput($verbosity);
        $output = new class($stderr) extends BufferedOutput implements ConsoleOutputInterface {
            public function __construct(private OutputInterface $stderr)
            {
                parent::__construct();
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->stderr;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->stderr = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException('not needed');
            }
        };

        $arguments = new ArrayInput($input, $command->getDefinition());
        (new ConsoleHintListener($enabled, $projectDir))(new ConsoleTerminateEvent($command, $arguments, $output, $exitCode));

        $this->assertSame('', $output->fetch(), 'stdout must stay untouched');

        return $stderr->fetch();
    }
}
