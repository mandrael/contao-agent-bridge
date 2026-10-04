<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

/**
 * Fingerabdruck einer Rohzeile für --if-match. Er deckt auch verborgene Spalten ab (Passwort-Hash, Tokens, 2FA), damit
 * jede Änderung auffällt. Als HMAC mit dem Kernel-Schlüssel ist er ohne diesen nicht nachrechenbar: ein nackter Hash
 * wäre bei kurzen Werten ein Orakel für den verborgenen Inhalt. Der Schlüssel wird nie ausgegeben oder geloggt.
 */
class RowFingerprint
{
    public function __construct(private readonly string $key)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function of(array $row): string
    {
        return hash_hmac('sha1', serialize($row), $this->key);
    }
}
