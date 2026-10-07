<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Sperren für die Ratenbegrenzer mit fester Zahl von Sperrdateien. FlockStore legt je Ressource eine Datei an, und die
 * Ressource enthält die IP oder die Schlüssel-ID: ohne Bündelung wüchse var/agent-bridge mit jeder fremden Adresse. Die
 * Ressourcen teilen sich BUCKETS Dateien; zwei Anfragen mit zufällig gleichem Bündel warten kurz aufeinander.
 */
final class BucketedLockFactory extends LockFactory
{
    public const BUCKETS = 64;

    public function __construct(string $dir)
    {
        parent::__construct(new FlockStore($dir));
    }

    public function createLock(string $resource, ?float $ttl = 300.0, bool $autoRelease = true): SharedLockInterface
    {
        return parent::createLock('agent-bridge-limit-'.(crc32($resource) % self::BUCKETS), $ttl, $autoRelease);
    }
}
