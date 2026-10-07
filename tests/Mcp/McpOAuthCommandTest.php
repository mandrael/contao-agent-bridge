<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\Command\McpOAuthCommand;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthStore;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolCatalog;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;

class McpOAuthCommandTest extends TestCase
{
    private CommandTester $tester;

    private OAuthStore $store;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement("CREATE TABLE tl_user (id INTEGER PRIMARY KEY, username TEXT, admin TEXT DEFAULT '', disable TEXT DEFAULT '', start TEXT DEFAULT '', stop TEXT DEFAULT '')");
        $db->executeStatement("CREATE TABLE tl_agent_bridge_oauth (id INTEGER PRIMARY KEY AUTOINCREMENT, grant_id TEXT UNIQUE, client_id TEXT, client_name TEXT, operator TEXT, user_id INT, username TEXT, scopes TEXT, resource TEXT, created INT, expires INT, last_used INT DEFAULT 0, revoked TEXT DEFAULT '')");
        $db->executeStatement("CREATE TABLE tl_agent_bridge_oauth_token (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, token_hash TEXT UNIQUE, grant_id TEXT, expires INT, revoked TEXT DEFAULT '')");
        $db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
        $db->insert('tl_user', ['id' => 3, 'username' => 'agent', 'admin' => '1']);
        $operators = ['claude' => 'agent'];
        $this->store = new OAuthStore($db, new TokenStore($db, $operators), new McpAudit($db), new MockHttpClient(), new ArrayAdapter(), $operators, ['claude.ai'], 90);
        $this->tester = new CommandTester(new McpOAuthCommand($this->store));
    }

    public function testListAndRevokeByThePublicGrantId(): void
    {
        $id = $this->store->createGrant('https://claude.ai/oauth/claude-code-client-metadata', 'Claude Code', 'claude', 3, 'agent', 'https://cms.example/_agent-bridge/mcp');

        [$exit, $json] = $this->invoke(['action' => 'list']);
        $this->assertSame([0, 'ok', $id, 'active'], [$exit, $json['status'], $json['grants'][0]['grant_id'], $json['grants'][0]['status']]);

        [$exit, $json] = $this->invoke(['action' => 'revoke', 'grant_id' => $id]);
        $this->assertSame([0, $id], [$exit, $json['revoked']]);
        $this->assertSame('revoked', $this->invoke(['action' => 'list'])[1]['grants'][0]['status']);
        $this->assertNull($this->store->validGrant($id));
    }

    public function testRefusesBadInput(): void
    {
        foreach ([
            [['action' => 'revoke'], 2, 'invalid_input'],
            [['action' => 'revoke', 'grant_id' => '1'], 2, 'invalid_input'],
            [['action' => 'revoke', 'grant_id' => strtoupper(str_repeat('a', 32))], 2, 'invalid_input'],
            [['action' => 'revoke', 'grant_id' => str_repeat('a', 32)], 2, 'not_found'],
            [['action' => 'create'], 2, 'invalid_input'],
            [[], 2, 'invalid_input'],
        ] as [$input, $exit, $code]) {
            [$got, $json] = $this->invoke($input);
            $this->assertSame([$exit, $code], [$got, $json['code']], json_encode($input));
        }
    }

    public function testTheCommandIsNeverAnMcpTool(): void
    {
        foreach (['mcp_oauth', 'agent_mcp_oauth'] as $name) {
            $this->assertNotContains($name, array_keys((new ToolCatalog())->tools()));
        }
    }

    /**
     * @param array<string, string> $input
     *
     * @return array{int, array<string, mixed>}
     */
    private function invoke(array $input): array
    {
        $exit = $this->tester->execute($input);

        return [$exit, json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
