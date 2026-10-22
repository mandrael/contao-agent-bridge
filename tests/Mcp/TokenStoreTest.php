<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use PHPUnit\Framework\TestCase;

class TokenStoreTest extends TestCase
{
    private Connection $db;

    private TokenStore $store;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement("CREATE TABLE tl_user (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, admin TEXT DEFAULT '', disable TEXT DEFAULT '', start TEXT DEFAULT '', stop TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_token (id INTEGER PRIMARY KEY AUTOINCREMENT, operator TEXT, user_id INT DEFAULT 0, username TEXT DEFAULT '', token_hash TEXT UNIQUE, prefix TEXT, expires INT DEFAULT 0, revoked TEXT DEFAULT '', last_used INT DEFAULT 0, created INT DEFAULT 0)");
        $this->db->insert('tl_user', ['username' => 'agent', 'admin' => '1']);
        $this->db->insert('tl_user', ['username' => 'editor', 'admin' => '']);
        $this->store = new TokenStore($this->db, ['claude' => 'agent', 'ed' => 'editor', 'ghost' => 'nobody']);
    }

    public function testCreateStoresOnlyTheHashAndTheKeyAuthenticates(): void
    {
        $key = $this->store->create('claude', time() + 3600);

        $this->assertMatchesRegularExpression('/^abm_[A-Za-z0-9_-]{43}$/', $key['token']);
        $this->assertSame(substr($key['token'], 0, 12), $key['prefix']);
        $row = $this->db->fetchAssociative('SELECT * FROM tl_agent_bridge_token');
        $this->assertSame(hash('sha256', $key['token']), $row['token_hash']);
        $this->assertStringNotContainsString($key['token'], implode('|', $row));
        $this->assertSame(['id' => $key['id'], 'operator' => 'claude'], $this->store->authenticate($key['token']));
    }

    public function testWrongMalformedAndUnknownKeysFail(): void
    {
        $key = $this->store->create('claude', time() + 3600);

        $this->assertNull($this->store->authenticate(substr($key['token'], 0, -1).($key['token'][-1] === 'A' ? 'B' : 'A')));
        $this->assertNull($this->store->authenticate(''));
        $this->assertNull($this->store->authenticate('abm_x'));
        $this->assertNull($this->store->authenticate(strtoupper($key['token'])));
        $this->assertNull($this->store->authenticate($key['token']."\n"));
    }

    public function testExpiredRevokedAndUnusableUsersFail(): void
    {
        $key = $this->store->create('claude', time() + 3600);

        $this->db->update('tl_agent_bridge_token', ['expires' => time() - 1], ['id' => $key['id']]);
        $this->assertNull($this->store->authenticate($key['token']), 'expired');

        $this->db->update('tl_agent_bridge_token', ['expires' => time() + 3600], ['id' => $key['id']]);
        $this->assertNotNull($this->store->authenticate($key['token']));

        $this->db->update('tl_user', ['disable' => '1'], ['username' => 'agent']);
        $this->assertNull($this->store->authenticate($key['token']), 'user disabled');
        $this->db->update('tl_user', ['disable' => '', 'stop' => (string) (time() - 5)], ['username' => 'agent']);
        $this->assertNull($this->store->authenticate($key['token']), 'user past stop');
        $this->db->update('tl_user', ['stop' => '', 'admin' => ''], ['username' => 'agent']);
        $this->assertNull($this->store->authenticate($key['token']), 'user no longer admin');
        $this->db->update('tl_user', ['admin' => '1'], ['username' => 'agent']);
        $this->assertNotNull($this->store->authenticate($key['token']));

        $this->store->revoke($key['id']);
        $this->assertNull($this->store->authenticate($key['token']), 'revoked');
    }

    public function testKeyIsBoundToTheUserItWasIssuedFor(): void
    {
        $key = $this->store->create('claude', time() + 3600);
        $row = $this->db->fetchAssociative('SELECT user_id, username FROM tl_agent_bridge_token');
        $this->assertSame([(int) $this->db->fetchOne("SELECT id FROM tl_user WHERE username = 'agent'"), 'agent'], [(int) $row['user_id'], $row['username']]);
        $this->assertSame('agent', $this->store->list()[0]['user']);
        $this->assertNotNull($this->store->authenticate($key['token']), 'valid key');

        // Etikett auf einen anderen (ebenfalls administrativen) Benutzer umgehängt.
        $this->db->update('tl_user', ['admin' => '1'], ['username' => 'editor']);
        $rehung = new TokenStore($this->db, ['claude' => 'editor']);
        $this->assertNull($rehung->authenticate($key['token']), 'label re-pointed');

        // Benutzer gelöscht und gleichnamig neu angelegt: andere ID.
        $this->db->delete('tl_user', ['username' => 'agent']);
        $this->db->insert('tl_user', ['username' => 'agent', 'admin' => '1']);
        $this->assertNull($this->store->authenticate($key['token']), 'user recreated');
    }

    public function testRowWithoutBindingIsRejected(): void
    {
        $key = $this->store->create('claude', time() + 3600);
        $this->assertNotNull($this->store->authenticate($key['token']));

        $this->db->update('tl_agent_bridge_token', ['user_id' => 0, 'username' => ''], ['id' => $key['id']]);
        $this->assertNull($this->store->authenticate($key['token']), 'legacy row');
        $this->assertNull($this->store->list()[0]['user']);
    }

    public function testNoKeysForNonAdminsOrUnknownOperators(): void
    {
        foreach (['ed', 'ghost', 'nobody-at-all'] as $operator) {
            try {
                $this->store->create($operator, time() + 3600);
                $this->fail($operator);
            } catch (AgentException $e) {
                $this->assertSame(3, $e->exitCode(), $operator);
            }
        }

        $this->assertSame('0', (string) $this->db->fetchOne('SELECT COUNT(*) FROM tl_agent_bridge_token'));
    }

    public function testListShowsStatusWithoutSecrets(): void
    {
        $active = $this->store->create('claude', time() + 3600);
        $revoked = $this->store->create('claude', time() + 3600);
        $this->store->revoke($revoked['id']);
        $this->authenticated($active['token']);

        $list = $this->store->list();

        $this->assertSame(['active', 'revoked'], array_column($list, 'status'));
        $this->assertNotNull($list[0]['last_used']);
        $this->assertNull($list[1]['last_used']);
        $this->assertStringNotContainsString($active['token'], json_encode($list, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('token_hash', $list[0]);
    }

    public function testRevokeAndExpiryErrors(): void
    {
        try {
            $this->store->revoke(99);
            $this->fail();
        } catch (AgentException $e) {
            $this->assertSame('not_found', $e->errorCode);
        }

        $this->expectException(AgentException::class);
        $this->store->create('claude', time() - 1);
    }

    private function authenticated(string $token): void
    {
        $this->assertNotNull($this->store->authenticate($token));
    }
}
