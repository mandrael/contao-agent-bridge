<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

/**
 * Dateisperren für die Unterprozesse: Schreibwerkzeuge laufen instanzweit nacheinander (Slot "write"), Lesewerkzeuge bis zu
 * zwei gleichzeitig (Slots "read-0", "read-1"). Der Aufrufer wartet höchstens $wait Sekunden; die Sperre fällt mit dem
 * Prozess weg, auch bei einem Absturz.
 */
class RunLock
{
    public const WRITE = ['write'];

    public const READ = ['read-0', 'read-1'];

    public function __construct(private readonly string $dir, private readonly float $wait = 30.0)
    {
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException('The lock directory could not be created.');
        }
    }

    /**
     * @param list<string> $slots
     *
     * @return resource|null null = nach der Wartezeit kein Slot frei
     */
    public function acquire(array $slots)
    {
        self::ensureDir($this->dir);

        $deadline = microtime(true) + $this->wait;

        do {
            foreach ($slots as $slot) {
                $handle = fopen($this->dir.'/'.$slot.'.lock', 'c');

                if (false === $handle) {
                    throw new \RuntimeException('The lock file could not be opened.');
                }

                if (flock($handle, \LOCK_EX | \LOCK_NB)) {
                    return $handle;
                }

                fclose($handle);
            }

            usleep(100000);
        } while (microtime(true) < $deadline);

        return null;
    }
}
