<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Sitzungsspeicher, der nur eine HTTP-Anfrage lebt (Spike). mcp/sdk verlangt in der Handshake-Epoche eine
 * Mcp-Session-Id (Protocol::resolveSession) und reicht die Antwort über die Ausgangswarteschlange der Sitzung an den
 * Transport weiter; über Anfragen hinweg braucht ein einfacher Werkzeugaufruf aber nichts. Jede gültige UUID gilt; die
 * Anmeldung prüft der Controller bei jeder Anfrage, die Sitzung trägt keine Rechte.
 *
 * ponytail: keine Server-zu-Client-Anfragen (Sampling, Elicitation) über mehrere HTTP-Anfragen; dafür bräuchte es einen
 * dauerhaften Speicher.
 */
final class RequestSessionStore implements SessionStoreInterface
{
    /** @var array<string, string> */
    private array $data = [];

    public function exists(Uuid $id): bool
    {
        return true;
    }

    public function read(Uuid $id): string|false
    {
        return $this->data[$id->toRfc4122()] ?? false;
    }

    public function write(Uuid $id, string $data): bool
    {
        $this->data[$id->toRfc4122()] = $data;

        return true;
    }

    public function destroy(Uuid $id): bool
    {
        unset($this->data[$id->toRfc4122()]);

        return true;
    }

    public function gc(): array
    {
        return [];
    }
}
