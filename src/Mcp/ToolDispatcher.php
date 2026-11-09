<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Führt einen Werkzeugaufruf aus: Eingabe über ToolCatalog prüfen, Sperre holen, Befehl als Unterprozess starten, Ergebnis
 * abbilden, protokollieren. Der Operator kommt aus dem Zugangsschlüssel, nie vom Client.
 *
 * Fehlerabbildung: Exit 0 = Ergebnis, Exit 2/3/4 = Werkzeugfehler mit dem JSON des Befehls (wie die CLI); Exit 1, andere
 * Codes, leere oder kaputte Ausgabe = generischer Fehler ohne Details (die stehen im tl_log); Zeitlimit und Ausgabegrenze =
 * "Status unbekannt", nie "nichts geschrieben".
 */
final class ToolDispatcher implements ReferenceHandlerInterface
{
    public function __construct(
        private readonly ToolCatalog $catalog,
        private readonly ConsoleRunner $runner,
        private readonly RunLock $lock,
        private readonly McpAudit $audit,
        private readonly string $operator,
        private readonly bool $allowForce,
        private readonly bool $allowPublish,
        private readonly ?\stdClass $rawArguments = null,
        // Zusatz der Protokollzeilen, bei OAuth " via=oauth grant=<Kennung>"
        private readonly string $via = '',
    ) {
    }

    public function handle(ElementReference $reference, array $arguments): CallToolResult
    {
        if (!$reference instanceof ToolReference) {
            throw new ToolCallException('Unsupported element.');
        }

        $name = $reference->tool->name;
        unset($arguments['_session'], $arguments['_request']);

        try {
            $call = $this->catalog->build($name, $arguments, $this->allowForce, $this->allowPublish, $this->rawArguments);
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage());
        }

        $write = $this->catalog->tool($name)['write'];

        // Schreibwerkzeuge: Sperre und Zeitlimit liegen im Kind (ConsoleRunner, flock/timeout). Lesewerkzeuge: höchstens zwei
        // gleichzeitig (PHP-Sperre im Elternprozess, ein Leser ohne Sperre schadet nach einem harten Abbruch nicht).
        $lock = null;

        if (!$write) {
            try {
                $lock = $this->lock->acquire(RunLock::READ);
            } catch (\Throwable $e) {
                return $this->internal($name, 'lock '.$e::class);
            }

            if (null === $lock) {
                return $this->busy($name, 'Too many reads are running; retry in a moment.');
            }
        }

        try {
            $result = $this->runner->run($call['command'], $call['options'], $call['positionals'], $call['operator'] ? $this->operator : null, $call['stdin'], $write);
        } catch (ProcessTimedOutException) {
            return $this->unknown($name);
        } catch (\Throwable $e) {
            return $this->internal($name, 'start '.$e::class);
        } finally {
            if (null !== $lock) {
                fclose($lock);
            }
        }

        if ($write && ConsoleRunner::BUSY_EXIT === $result['exit']) {
            return $this->busy($name, 'Another write is running on this installation; retry in a moment.');
        }

        $log = \sprintf('operator=%s%s tool=%s exit=%s duration=%dms', $this->operator, $this->via, $name, $result['exit'] ?? 'none', $result['ms']);

        // Vor dem Zeitlimit: nach dem Abbruch wegen der Ausgabegrenze meldet GNU timeout Exit 124 (Linux).
        if ($result['truncated']) {
            $this->audit->log($this->operator, $log.' output_limit');

            return CallToolResult::error([new TextContent('The output exceeded the limit of '.(ConsoleRunner::MAX_OUTPUT / 1048576).' MB and was discarded. Narrow the request. If this was a write, the status is unknown: check the current state with a read tool.')]);
        }

        if (\in_array($result['exit'], ConsoleRunner::TIMEOUT_EXITS, true)) {
            return $this->unknown($name);
        }

        $json = json_decode($result['stdout'], true);

        if (\in_array($result['exit'], [0, 2, 3, 4], true) && \is_array($json) && isset($json['status'])) {
            $this->audit->log($this->operator, $log);

            return $this->envelope(trim($result['stdout']), 0 !== $result['exit']);
        }

        // Exit 1 mit Code "inconsistent": teilweise ausgeführt und nicht zurückzunehmen; das darf der Client wissen.
        if (1 === $result['exit'] && \is_array($json) && 'inconsistent' === ($json['code'] ?? null)) {
            $this->audit->log($this->operator, $log.' inconsistent');

            return CallToolResult::error([new TextContent('The operation was partially executed and could not be rolled back. Do not repeat it. Check the current state with a read tool; the details are in the system log.')]);
        }

        // Ins Protokoll nur Exit, Fehlercode und Klassenname der Ausnahme, nie Meldungstext oder stderr: die enthalten
        // Pfade, SQL, Zugangsdaten oder Werte, und ein Redigieren erwischt nicht jede Form.
        $class = \is_array($json) && \is_string($json['error'] ?? null) && preg_match('/^([A-Za-z_][\w\\\\]{0,150})(?=:)/', $json['error'], $m) ? $m[1] : '-';
        $code = \is_array($json) && \is_string($json['code'] ?? null) && preg_match('/^[a-z_]{1,32}$/', $json['code']) ? $json['code'] : '-';

        return $this->internal($name, \sprintf('exit=%s code=%s class=%s', $result['exit'] ?? 'none', $code, $class));
    }

    private function busy(string $name, string $message): CallToolResult
    {
        $this->audit->log($this->operator, \sprintf('operator=%s%s tool=%s exit=busy', $this->operator, $this->via, $name));

        return $this->envelope(json_encode(['status' => 'error', 'code' => 'busy', 'error' => $message, 'fields' => (object) []], JSON_THROW_ON_ERROR), true);
    }

    private function unknown(string $name): CallToolResult
    {
        $this->audit->log($this->operator, \sprintf('operator=%s%s tool=%s exit=timeout', $this->operator, $this->via, $name));

        return CallToolResult::error([new TextContent('Timed out after '.$this->runner->timeout().' s. The status is unknown: the operation may or may not have been executed. Check the current state with a read tool (for example record_get) before repeating it.')]);
    }

    private function internal(string $name, string $detail): CallToolResult
    {
        $this->audit->log($this->operator, \sprintf('operator=%s%s tool=%s internal error: %s', $this->operator, $this->via, $name, substr($detail, 0, 400)));

        return CallToolResult::error([new TextContent('Internal error. The details are in the system log.')]);
    }

    /**
     * structuredContent als Objektbaum: leere Objekte ({}) bleiben Objekte und stimmen mit dem Text überein.
     */
    private function envelope(string $text, bool $isError): CallToolResult
    {
        return new CallToolResult([new TextContent($text)], $isError, json_decode($text, false));
    }
}
