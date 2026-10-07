<?php

declare(strict_types=1);

// Eigener Prozess für Nebenläufigkeitstests (ToolDispatcherTest): php harness.php <projekt> <modus> [<werkzeug>]
//   lock    Werkzeug über ToolDispatcher (record_update schreibt unter flock im Kind, record_get liest), Modus 10 des FakeProject
//   nolock  derselbe Befehl direkt über ConsoleRunner ohne Sperre (Gegenprobe: das Messverfahren muss Überlappung zeigen)
//   orphan  Schreibaufruf mit Zeitlimit 4 s auf ein Kind, das 30 s schläft (Modus 11); der Test beendet diesen Prozess hart
use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\RunLock;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolCatalog;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolDispatcher;
use Mandrael\ContaoAgentBridgeBundle\Tests\Mcp\FakeProject;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\Tool;

require __DIR__.'/../../vendor/autoload.php';

[, $dir, $mode, $tool] = $argv + [3 => 'record_update'];
$lock = new RunLock($dir.'/var/agent-bridge', 60.0);

if ('orphan' === $mode) {
    FakeProject::runnerFor($dir, 4)->run('agent:x', [], ['11'], null, null, true);
    exit(0);
}

$runner = FakeProject::runnerFor($dir);
$write = 'record_update' === $tool;

if ('nolock' === $mode) {
    $runner->run($write ? 'agent:record:update' : 'agent:record:get', [], ['tl_content', '10'], 'claude', $write ? '{"a":"b"}' : null);
    exit(0);
}

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
$dispatcher = new ToolDispatcher(new ToolCatalog(), $runner, $lock, new McpAudit($db), 'claude', false, false);
$arguments = ['table' => 'tl_content', 'id' => 10] + ($write ? ['values' => ['a' => 'b']] : []);
$result = $dispatcher->handle(new ToolReference(new Tool($tool, null, ['type' => 'object'], null, null), static fn () => null), $arguments);
echo $result->isError ? "error\n" : "ok\n";
