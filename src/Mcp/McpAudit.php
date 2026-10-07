<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Doctrine\DBAL\Connection;

/**
 * Protokollzeile in tl_log (Etikett, Werkzeug, Exit, Dauer; nie Werte). Die Browserkennung trägt wie bei den
 * Konsolenbefehlen das Operator-Etikett, damit agent:log:list --operator die Zeilen findet. Ein Protokollfehler bricht den
 * Aufruf nicht ab.
 */
class McpAudit
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function log(string $operator, string $text): void
    {
        try {
            $this->connection->insert('tl_log', [
                'tstamp' => time(),
                'source' => 'BE',
                'action' => 'GENERAL',
                'username' => '',
                'text' => htmlspecialchars('contao-agent-bridge MCP: '.$text, ENT_QUOTES),
                'func' => 'MCP',
                'browser' => 'contao-agent-bridge/'.$operator,
                'uri' => '/_agent-bridge/mcp',
                'page' => 0,
            ]);
        } catch (\Throwable) {
        }
    }
}
