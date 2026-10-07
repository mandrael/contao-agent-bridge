<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Symfony\Component\Process\Process;

/**
 * Startet einen agent:*-Befehl als eigenen CLI-Prozess. argv baut nur der Server: Optionen als --name=wert, --env=prod fest,
 * --operator als letzte Option vor --, Positionsargumente nach --. Umgebung ausdrücklich bereinigt, Zeit und Ausgabe begrenzt.
 *
 * Zeitlimit und Schreibsperre liegen im Kind, nicht im PHP-Elternprozess: argv beginnt mit
 * `flock -w <Wartezeit> -E 75 <Sperrdatei> timeout -k 5 <Limit> <php> …` (Schreibwerkzeuge) bzw. `timeout -k 5 <Limit> <php> …`.
 * flock führt timeout per exec aus und hält die Sperre damit am Kind; stirbt der Webprozess hart (SIGKILL), lebt das Kind
 * höchstens bis zum Limit + 5 s weiter und die Sperre bleibt bis dahin gehalten. Exit 75 = Sperre nicht frei (busy),
 * Exit 124/137 = Zeitlimit (Status unbekannt).
 */
class ConsoleRunner
{
    public const TIMEOUT = 120;

    public const MAX_OUTPUT = 8 * 1024 * 1024;

    public const BUSY_EXIT = 75;

    public const LOCK_WAIT = 30;

    /** Exit von timeout (124) und nach -k von SIGKILL (137) */
    public const TIMEOUT_EXITS = [124, 137];

    public function __construct(
        private readonly string $projectDir,
        private readonly ?string $phpBinary = null,
        private readonly int $timeout = self::TIMEOUT,
        private readonly int $maxOutput = self::MAX_OUTPUT,
        private readonly string $timeoutBinary = '/usr/bin/timeout',
        private readonly string $flockBinary = '/usr/bin/flock',
        private readonly int $lockWait = self::LOCK_WAIT,
    ) {
    }

    /**
     * Prüft, dass timeout und flock da sind; fehlen sie, bricht der Endpunkt mit klarer Meldung im Log ab.
     *
     * @throws McpConfigException
     */
    public function assertBinaries(): void
    {
        foreach (['agent_bridge.mcp.timeout_binary' => $this->timeoutBinary, 'agent_bridge.mcp.flock_binary' => $this->flockBinary] as $parameter => $path) {
            if (!is_file($path) || !is_executable($path)) {
                throw new McpConfigException(\sprintf('MCP needs "%s", which is missing or not executable: set %s to the absolute path.', $path, $parameter));
            }
        }
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    public function binary(): string
    {
        if (null !== $this->phpBinary && '' !== $this->phpBinary) {
            return $this->phpBinary;
        }

        // Aus PHP-FPM ist PHP_BINARY php-fpm, der Finder rät nur.
        if ('cli' !== \PHP_SAPI) {
            throw new \RuntimeException('Set agent_bridge.mcp.php_binary to the absolute path of the PHP CLI.');
        }

        return \PHP_BINARY;
    }

    /**
     * @param list<string> $options     fertige --name[=wert]-Angaben aus der Positivliste des Werkzeugs
     * @param list<string> $positionals Werte, schon gegen ihr Muster geprüft
     * @param string|null  $operator    null: der Befehl hat keine --operator-Option
     * @param bool         $write       Schreibwerkzeug: läuft unter der Schreibsperre der Instanz (var/agent-bridge/write.lock)
     *
     * @return array{exit: int|null, stdout: string, stderr: string, ms: float, truncated: bool}
     *
     * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException
     */
    public function run(string $command, array $options, array $positionals, ?string $operator, ?string $stdin = null, bool $write = false): array
    {
        // Contao liest -e/--env auch hinter -- (ContaoKernel); kein Wert darf mit - beginnen.
        foreach ($options as $option) {
            if (!preg_match('/^--[a-z][a-z-]*(=[^-].*)?$/sD', $option)) {
                throw new \InvalidArgumentException('Invalid option.');
            }
        }

        foreach ([...$positionals, ...(null === $operator ? [] : [$operator])] as $value) {
            if ('' === $value || str_starts_with($value, '-')) {
                throw new \InvalidArgumentException('Value must not be empty or start with "-".');
            }
        }

        if ($write) {
            RunLock::ensureDir($dir = $this->projectDir.'/var/agent-bridge');
        }

        $argv = [
            ...($write ? [$this->flockBinary, '-w', (string) $this->lockWait, '-E', (string) self::BUSY_EXIT, $dir.'/write.lock'] : []),
            $this->timeoutBinary, '-k', '5', (string) $this->timeout,
            $this->binary(), $this->projectDir.'/vendor/bin/contao-console', $command,
            '--env=prod', '--no-interaction', ...$options, ...(null === $operator ? [] : ['--operator='.$operator]), '--', ...$positionals,
        ];

        // Auffangnetz im Elternprozess: Wartezeit auf die Sperre + Limit + Kulanz; normalerweise greift timeout im Kind zuerst.
        $process = new Process($argv, $this->projectDir, self::env(), $stdin, $this->timeout + ($write ? $this->lockWait : 0) + 15);
        $start = hrtime(true);
        $size = 0;
        $truncated = false;

        $process->start();
        $process->wait(function (string $type, string $buffer) use ($process, &$size, &$truncated): void {
            $size += \strlen($buffer);

            if ($size > $this->maxOutput && !$truncated) {
                $truncated = true;
                // SIGTERM: timeout reicht es an das Kind weiter (SIGKILL träfe nur timeout und ließe das Kind laufen)
                $process->stop(5, \SIGTERM);
            }
        });

        return [
            'exit' => $process->getExitCode(),
            'stdout' => $truncated ? '' : $process->getOutput(),
            'stderr' => $truncated ? '' : $process->getErrorOutput(),
            'ms' => (hrtime(true) - $start) / 1e6,
            'truncated' => $truncated,
        ];
    }

    /**
     * Jede geerbte Variable (getenv, $_ENV mit .env-Werten, $_SERVER) auf false = im Kind entfernt; nur die nötigen neu.
     *
     * @param array<array-key, mixed>|null $inherited
     *
     * @return array<string, string|false>
     */
    public static function env(?array $inherited = null): array
    {
        $inherited ??= getenv() + $_ENV + $_SERVER;
        $env = [];

        foreach (array_keys($inherited) as $name) {
            if (\is_string($name)) {
                $env[$name] = false;
            }
        }

        $path = getenv('PATH');

        return array_replace($env, [
            'PATH' => \is_string($path) && '' !== $path ? $path : '/usr/local/bin:/usr/bin:/bin',
            'HOME' => sys_get_temp_dir(),
            'APP_ENV' => 'prod',
            'LANG' => 'C.UTF-8',
        ]);
    }
}
