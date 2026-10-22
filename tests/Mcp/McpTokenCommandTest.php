<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\Command\McpTokenCommand;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class McpTokenCommandTest extends TestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement("CREATE TABLE tl_user (id INTEGER PRIMARY KEY, username TEXT, admin TEXT DEFAULT '', disable TEXT DEFAULT '', start TEXT DEFAULT '', stop TEXT DEFAULT '')");
        $db->executeStatement("CREATE TABLE tl_agent_bridge_token (id INTEGER PRIMARY KEY AUTOINCREMENT, operator TEXT, user_id INT DEFAULT 0, username TEXT DEFAULT '', token_hash TEXT UNIQUE, prefix TEXT, expires INT DEFAULT 0, revoked TEXT DEFAULT '', last_used INT DEFAULT 0, created INT DEFAULT 0)");
        $db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
        $db->insert('tl_user', ['username' => 'agent', 'admin' => '1']);
        $this->tester = new CommandTester(new McpTokenCommand(new TokenStore($db, ['claude' => 'agent']), new McpAudit($db)));
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private function invoke(array $input): array
    {
        $exit = $this->tester->execute($input);

        return [$exit, json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)];
    }

    public function testCreateListRevoke(): void
    {
        [$exit, $json] = $this->invoke(['action' => 'create', '--operator' => 'claude', '--expires' => gmdate('Y-m-d', time() + 86400 * 30)]);
        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression('/^abm_[A-Za-z0-9_-]{43}$/', $json['token']);

        [$exit, $list] = $this->invoke(['action' => 'list']);
        $this->assertSame(0, $exit);
        $this->assertSame('active', $list['keys'][0]['status']);
        $this->assertStringNotContainsString($json['token'], json_encode($list));

        [$exit] = $this->invoke(['action' => 'revoke', 'id' => (string) $json['id']]);
        $this->assertSame(0, $exit);
        $this->assertSame('revoked', $this->invoke(['action' => 'list'])[1]['keys'][0]['status']);
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('refused')]
    public function testRefusesBadInput(array $input, int $exit, string $code): void
    {
        [$actual, $json] = $this->invoke($input);

        $this->assertSame([$exit, $code], [$actual, $json['code']]);
    }

    public static function refused(): iterable
    {
        yield 'past' => [['action' => 'create', '--operator' => 'claude', '--expires' => '2001-01-01'], 2, 'invalid_input'];
        yield 'impossible date' => [['action' => 'create', '--operator' => 'claude', '--expires' => '2031-02-31'], 2, 'invalid_input'];
        yield 'garbage' => [['action' => 'create', '--operator' => 'claude', '--expires' => 'morgen'], 2, 'invalid_input'];
        yield 'beyond the column (year 9999)' => [['action' => 'create', '--operator' => 'claude', '--expires' => '9999-12-31'], 2, 'invalid_input'];
        yield 'beyond five years' => [['action' => 'create', '--operator' => 'claude', '--expires' => '2100-01-01'], 2, 'invalid_input'];
        yield 'unknown operator' => [['action' => 'create', '--operator' => 'nobody'], 3, 'denied'];
        yield 'no operator' => [['action' => 'create'], 2, 'invalid_input'];
        yield 'unknown action' => [['action' => 'frobnicate'], 2, 'invalid_input'];
        yield 'revoke unknown' => [['action' => 'revoke', 'id' => '99'], 2, 'not_found'];
        yield 'revoke without id' => [['action' => 'revoke'], 2, 'invalid_input'];
    }
}
