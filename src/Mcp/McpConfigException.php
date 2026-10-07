<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

/**
 * Fehlkonfiguration des Servers (fehlende Programme): die Meldung gehört ins Protokoll, nie in die Antwort.
 */
final class McpConfigException extends \RuntimeException
{
}
