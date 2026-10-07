<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Mandrael\ContaoAgentBridgeBundle\Mcp\ConsoleRunner;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Temporäre Projektwurzel mit einem falschen vendor/bin/contao-console, das je nach letztem Positionsargument antwortet:
 * 1 ok (zeigt argv, stdin und Umgebungsnamen), 2/3 Fehler mit JSON, 4 Müll, 5 große Ausgabe, 6 schläft, 7 inconsistent,
 * 8 Exit 1 mit Details im JSON, 9 hält 1,5 s, 10 schreibt Beginn und Ende (je Prozess) nach stamps.txt und hält 0,6 s.
 * Modus 6 und 11 (schläft 30 s) schreiben vorher ihre PID nach child.pid.
 */
final class FakeProject
{
    public readonly string $dir;

    /**
     * Runner mit dem timeout des Rechners und einem flock aus Python (macOS hat keins): gleiche Aufrufform wie util-linux
     * (`flock -w <s> -E <n> <datei> <befehl>`, Sperre bleibt nach exec am Kind).
     */
    public static function runnerFor(string $dir, int $timeout = 120, int $maxOutput = ConsoleRunner::MAX_OUTPUT, int $lockWait = 30): ConsoleRunner
    {
        return new ConsoleRunner($dir, \PHP_BINARY, $timeout, $maxOutput, self::timeoutBinary(), $dir.'/bin/flock', $lockWait);
    }

    public static function timeoutBinary(): string
    {
        return (new ExecutableFinder())->find('timeout') ?? '/usr/bin/timeout';
    }

    public function runner(int $timeout = 120, int $maxOutput = ConsoleRunner::MAX_OUTPUT, int $lockWait = 30): ConsoleRunner
    {
        return self::runnerFor($this->dir, $timeout, $maxOutput, $lockWait);
    }

    public function __construct()
    {
        $this->dir = sys_get_temp_dir().'/acli-fake-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/vendor/bin', 0o777, true);
        mkdir($this->dir.'/bin', 0o777, true);
        file_put_contents($this->dir.'/bin/flock', <<<'PY'
            #!/usr/bin/env python3
            import fcntl, os, sys, time
            a = sys.argv[1:]
            wait, conflict = 0.0, 1
            while a and a[0].startswith('-'):
                o = a.pop(0)
                if o == '-w':
                    wait = float(a.pop(0))
                elif o == '-E':
                    conflict = int(a.pop(0))
            fd = os.open(a.pop(0), os.O_RDWR | os.O_CREAT, 0o644)
            end = time.time() + wait
            while True:
                try:
                    fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    break
                except OSError:
                    if time.time() >= end:
                        sys.exit(conflict)
                    time.sleep(0.05)
            os.set_inheritable(fd, True)
            os.execvp(a[0], a)
            PY);
        chmod($this->dir.'/bin/flock', 0o755);
        file_put_contents($this->dir.'/vendor/bin/contao-console', <<<'PHP'
            <?php
            $args = array_slice($_SERVER['argv'], 1);
            $positionals = array_slice($args, array_search('--', $args, true) + 1);
            $mode = end($positionals);
            $stdin = stream_get_contents(STDIN);
            $json = static fn (array $d): string => json_encode($d, JSON_UNESCAPED_SLASHES);
            switch ($mode) {
                case '2': echo $json(['status' => 'error', 'code' => 'not_found', 'error' => 'No such record.', 'fields' => new stdClass()]), "\n"; exit(2);
                case '3': echo $json(['status' => 'error', 'code' => 'denied', 'error' => 'Denied.', 'fields' => new stdClass()]), "\n"; exit(3);
                case '4': echo "not json\n"; exit(0);
                case '5': echo str_repeat('x', 5000); exit(0);
                case '6': file_put_contents(getcwd().'/child.pid', getmypid()); sleep(5); exit(0);
                case '7': echo $json(['status' => 'error', 'code' => 'inconsistent', 'error' => 'Files deleted: /secret/path', 'fields' => new stdClass()]), "\n"; exit(1);
                case '8': echo $json(['status' => 'error', 'code' => 'internal', 'error' => 'PDOException: SELECT secret_column FROM tl_x', 'fields' => new stdClass()]), "\n"; exit(1);
                case '9': usleep(1500000); break;
                case '11': file_put_contents(getcwd().'/child.pid', getmypid()); sleep(30); exit(0);
                case '10':
                    $stamp = static fn (string $kind) => file_put_contents(getcwd().'/stamps.txt', getmypid().' '.$kind.' '.microtime(true)."\n", FILE_APPEND | LOCK_EX);
                    $stamp('start'); usleep(600000); $stamp('end');
                    break;
            }
            echo $json(['status' => 'ok', 'argv' => $args, 'stdin' => $stdin, 'env' => array_keys(getenv()), 'cwd' => getcwd()]), "\n";
            PHP);
    }

    /**
     * @return list<array{pid: string, start: float, end: float}> Zeitfenster der Läufe von Modus 10
     */
    public function stamps(): array
    {
        $runs = [];

        foreach (file($this->dir.'/stamps.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$pid, $kind, $time] = explode(' ', $line);
            $runs[$pid][$kind] = (float) $time;
        }

        return array_values(array_map(static fn (array $run, string $pid): array => ['pid' => $pid] + $run, $runs, array_keys($runs)));
    }

    public function __destruct()
    {
        // Eigener Temp-Ordner: Dateien einzeln entfernen, dann die Ordner von unten nach oben.
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($this->dir);
    }
}
