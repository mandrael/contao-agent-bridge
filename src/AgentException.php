<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle;

/**
 * Fachlicher Fehler mit stabilem Code für die JSON-Ausgabe.
 */
class AgentException extends \RuntimeException
{
    private const EXIT_CODES = [
        'invalid_input' => 2,
        'unknown_field' => 2,
        'not_in_palette' => 2,
        'validation' => 2,
        'not_found' => 2,
        'denied' => 3,
        'conflict' => 4,
        // Teilweise ausgeführt und nicht zurückzunehmen (z. B. Dateien gelöscht, Datenbank zurückgerollt): nicht wiederholen.
        'inconsistent' => 1,
    ];

    /**
     * @param array<string, string> $fields
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    public function exitCode(): int
    {
        return self::EXIT_CODES[$this->errorCode] ?? 1;
    }
}
