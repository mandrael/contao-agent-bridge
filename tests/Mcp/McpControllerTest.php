<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ConsoleRunner;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpController;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthAccessToken;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthClient;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthId;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthStore;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use Mandrael\ContaoAgentBridgeBundle\Mcp\ToolCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Der Controller mit dem echten SDK, einem falschen contao-console (FakeProject) und SQLite statt Contao-Datenbank: Anmeldung,
 * Grenzen, Protokollepochen, Schema-Prüfung des SDK und Abbildung der Werkzeugergebnisse ohne DDEV.
 */
class McpControllerTest extends TestCase
{
    private FakeProject $project;

    private Connection $db;

    private string $token;

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->project = new FakeProject();
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement("CREATE TABLE tl_user (id INTEGER PRIMARY KEY, username TEXT, admin TEXT DEFAULT '', disable TEXT DEFAULT '', start TEXT DEFAULT '', stop TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_token (id INTEGER PRIMARY KEY AUTOINCREMENT, operator TEXT, user_id INT DEFAULT 0, username TEXT DEFAULT '', token_hash TEXT UNIQUE, prefix TEXT, expires INT DEFAULT 0, revoked TEXT DEFAULT '', last_used INT DEFAULT 0, created INT DEFAULT 0)");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_oauth (id INTEGER PRIMARY KEY AUTOINCREMENT, grant_id TEXT UNIQUE, client_id TEXT, client_name TEXT, operator TEXT, user_id INT, username TEXT, scopes TEXT, resource TEXT, created INT, expires INT, last_used INT DEFAULT 0, revoked TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_oauth_token (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, token_hash TEXT UNIQUE, grant_id TEXT, expires INT, revoked TEXT DEFAULT '')");
        $this->db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
        $this->db->insert('tl_user', ['username' => 'agent', 'admin' => '1']);
        $this->token = (new TokenStore($this->db, ['claude' => 'agent']))->create('claude', time() + 3600)['token'];
    }

    public function testRouteOffIs404(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        ($this->controller(enabled: false))($this->request($this->modern('tools/list'), $this->token));
    }

    public function testBoundariesBeforeAnyProcess(): void
    {
        $controller = $this->controller();

        $this->assertSame(403, $controller($this->request($this->modern('tools/list'), $this->token, 'http://localhost/_agent-bridge/mcp'))->getStatusCode(), 'plain HTTP');
        $this->assertSame(405, $controller($this->request(null, $this->token, method: 'GET'))->getStatusCode());
        $this->assertSame(403, $controller($this->request($this->modern('tools/list'), $this->token, headers: ['Origin' => 'https://evil.example']))->getStatusCode());
        $this->assertSame(403, $this->controller(origins: ['https://ok.example'])($this->request($this->modern('tools/list'), $this->token, headers: ['Origin' => 'https://evil.example']))->getStatusCode());
        $this->assertSame(200, $this->controller(origins: ['https://ok.example'])($this->request($this->modern('tools/list'), $this->token, headers: ['Origin' => 'https://ok.example']))->getStatusCode());
        $this->assertSame(403, $this->controller(hosts: ['mcp.example'])($this->request($this->modern('tools/list'), $this->token))->getStatusCode(), 'host not listed');
        $this->assertSame(200, $this->controller(requireHttps: false)($this->request($this->modern('tools/list'), $this->token, 'http://localhost/_agent-bridge/mcp'))->getStatusCode());

        $this->assertSame(400, $controller($this->request([json_encode([json_decode($this->modern('tools/list')[0]), json_decode($this->modern('tools/list')[0])]), $this->modern('tools/list')[1]], $this->token))->getStatusCode(), 'batch');
        $this->assertSame(400, $controller($this->request(['{broken', $this->modern('tools/list')[1]], $this->token))->getStatusCode());
        $this->assertSame(413, $controller($this->request($this->modern('tools/call', ['name' => 'describe', 'arguments' => ['pad' => str_repeat('x', McpController::MAX_BODY)]], 'describe'), $this->token))->getStatusCode());
    }

    public function testLoginFailuresAreLimitedPerIpAndAValidKeyResets(): void
    {
        $controller = $this->controller(failureLimit: 3);
        $statuses = [];

        foreach (range(1, 5) as $unused) {
            $response = $controller($this->request($this->modern('tools/list'), 'abm_'.str_repeat('A', 43)));
            $statuses[] = $response->getStatusCode();
        }

        $this->assertSame([401, 401, 401, 429, 429], $statuses);
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertSame(429, $controller($this->request($this->modern('tools/list'), $this->token))->getStatusCode(), 'blocked, even with a valid key');

        $this->cache = new ArrayAdapter();
        $controller = $this->controller(failureLimit: 3);
        $controller($this->request($this->modern('tools/list'), 'wrong'));
        $controller($this->request($this->modern('tools/list'), 'wrong'));
        $this->assertSame(200, $controller($this->request($this->modern('tools/list'), $this->token))->getStatusCode());
        $controller($this->request($this->modern('tools/list'), 'wrong'));
        $controller($this->request($this->modern('tools/list'), 'wrong'));
        $this->assertSame(200, $controller($this->request($this->modern('tools/list'), $this->token))->getStatusCode(), 'the valid key reset the counter');
    }

    public function testCallsAreLimitedPerKey(): void
    {
        $controller = $this->controller(callLimit: 2);

        $this->assertSame([200, 200, 429], array_map(fn () => $controller($this->request($this->modern('tools/list'), $this->token))->getStatusCode(), [1, 2, 3]));
    }

    public function testAuthenticationIsCheckedOnEveryRequestIncludingForeignSessions(): void
    {
        $controller = $this->controller();

        $this->assertSame(401, $controller($this->request($this->modern('tools/list'), null))->getStatusCode());
        $this->assertSame(401, $controller($this->request($this->legacy('tools/list'), 'abm_'.str_repeat('Z', 43)))->getStatusCode(), 'any session id, wrong key');
        $this->assertSame(200, $controller($this->request($this->legacy('tools/list'), $this->token))->getStatusCode());

        $this->db->update('tl_user', ['admin' => ''], ['username' => 'agent']);
        $this->assertSame(401, $controller($this->request($this->modern('tools/list'), $this->token))->getStatusCode(), 'user downgraded');
    }

    public function testNoCookiesAndNoStore(): void
    {
        $response = $this->controller()($this->request($this->modern('tools/list'), $this->token, headers: ['Cookie' => 'PHPSESSID=abc']));

        $this->assertCount(0, $response->headers->getCookies());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->controller()($this->request(null, null))->headers->get('Cache-Control'));
    }

    public function testToolListInBothEpochsAndCapabilities(): void
    {
        $controller = $this->controller();
        $modern = json_decode((string) $controller($this->request($this->modern('tools/list'), $this->token))->getContent(), true)['result']['tools'];
        $legacy = json_decode((string) $controller($this->request($this->legacy('tools/list'), $this->token))->getContent(), true)['result']['tools'];

        $this->assertSame($modern, $legacy);
        $this->assertSame(array_keys((new ToolCatalog())->tools()), array_column($modern, 'name'));

        foreach ($modern as $tool) {
            $this->assertFalse($tool['inputSchema']['additionalProperties'], $tool['name']);
            $this->assertSame(!(new ToolCatalog())->tool($tool['name'])['write'], $tool['annotations']['readOnlyHint'], $tool['name']);
        }

        $init = json_decode((string) $controller($this->request($this->legacy('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]), $this->token))->getContent(), true);
        $this->assertSame(['tools'], array_keys($init['result']['capabilities']));
    }

    public function testToolCallRunsTheCommandWithTheOperatorOfTheKey(): void
    {
        $result = $this->call('record_update', ['table' => 'tl_content', 'id' => 1, 'values' => ['headline' => 'x', 'empty' => new \stdClass()], 'dry_run' => true]);

        $this->assertFalse($result['isError']);
        $this->assertSame(['agent:record:update', '--env=prod', '--no-interaction', '--dry-run', '--operator=claude', '--', 'tl_content', '1'], $result['structuredContent']['argv']);
        $this->assertSame('{"headline":"x","empty":{}}', $result['structuredContent']['stdin'], 'empty objects stay objects');
        $this->assertSame('1', (string) $this->db->fetchOne("SELECT COUNT(*) FROM tl_log WHERE text LIKE '%tool=record_update exit=0%'"));
    }

    public function testErrorsMapAndInputOutsideTheListIsRefusedBySchema(): void
    {
        $this->assertSame('not_found', $this->call('record_get', ['table' => 'tl_content', 'id' => 2])['structuredContent']['code']);
        $this->assertSame('Internal error. The details are in the system log.', $this->call('record_get', ['table' => 'tl_content', 'id' => 8])['content'][0]['text']);

        $before = $this->db->fetchOne('SELECT COUNT(*) FROM tl_log');

        foreach ([
            ['record_get', ['table' => '-edev', 'id' => 1]],
            ['record_get', ['table' => 'tl_content', 'id' => 1, 'operator' => 'it-admin']],
            ['record_get', ['table' => 'tl_content', 'id' => 1, 'env' => 'dev']],
            ['record_get', ['table' => 'tl_content', 'id' => '1']],
            ['record_get', ['table' => 'tl_content', 'id' => 1.5]],
            ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => []]],
            ['record_list', ['table' => 'tl_content', 'where' => new \stdClass()]],
            ['file_get', ['file' => '-edev']],
            ['file_get', ['file' => "files/a\n"]],
            ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => new \stdClass(), 'force' => true]],
            ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => new \stdClass(), 'publish' => true]],
            ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => [1, 2]]],
            ['file_upload', ['file' => 'files/x']],
            ['agent_mcp_token', ['action' => 'list']],
        ] as [$tool, $arguments]) {
            $response = $this->controller()($this->request($this->modern('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $tool), $this->token));
            $json = json_decode((string) $response->getContent(), true);

            $this->assertTrue(isset($json['error']) || ($json['result']['isError'] ?? false), $tool.' '.json_encode($arguments).' -> '.$response->getContent());
        }

        $this->assertSame($before, $this->db->fetchOne('SELECT COUNT(*) FROM tl_log'), 'no process was started');
    }

    public function testEmptyValuesAreRefusedLikeTheCliDoes(): void
    {
        $response = $this->controller()($this->request($this->modern('tools/call', ['name' => 'record_update', 'arguments' => (object) ['table' => 'tl_content', 'id' => 1, 'values' => new \stdClass()]], 'record_update'), $this->token));
        $json = json_decode((string) $response->getContent(), true);

        $this->assertTrue(isset($json['error']) || $json['result']['isError'], (string) $response->getContent());
        $this->assertSame('0', (string) $this->db->fetchOne('SELECT COUNT(*) FROM tl_log'));
    }

    public function testBearerSchemeIsCaseInsensitive(): void
    {
        foreach (['bearer', 'BEARER', 'Bearer'] as $scheme) {
            $request = $this->request($this->modern('tools/list'), null);
            $request->headers->set('Authorization', $scheme.' '.$this->token);

            $this->assertSame(200, $this->controller()($request)->getStatusCode(), $scheme);
        }

        $request = $this->request($this->modern('tools/list'), null);
        $request->headers->set('Authorization', 'Basic '.$this->token);
        $this->assertSame(401, $this->controller()($request)->getStatusCode());
    }

    public function testBodyLimitReadsAtMostOneByteOverTheLimitForEveryMethodWithoutContentLength(): void
    {
        foreach (['POST', 'DELETE'] as $method) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, str_repeat('x', 4 * McpController::MAX_BODY));
            rewind($stream);
            $request = new Request([], [], [], [], [], ['HTTPS' => 'on', 'REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'HTTP_CONTENT_TYPE' => 'application/json'], $stream);

            $this->assertSame(413, $this->controller()($request)->getStatusCode(), $method);
            $this->assertLessThanOrEqual(McpController::MAX_BODY + 1, ftell($stream), $method.': read only up to the limit');
        }
    }

    public function testFailuresOfTheKeyLookupAreGenericAndNotCached(): void
    {
        $this->db->executeStatement('DROP TABLE tl_agent_bridge_token');

        $response = $this->controller()($this->request($this->modern('tools/list'), $this->token));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('{"error":"internal_error"}', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testForwardedHeadersAreOnlyHonoredFromTrustedProxies(): void
    {
        try {
            // Nicht vertrauenswürdig: ein erfundenes X-Forwarded-Proto/-For ändert weder Protokoll noch Zähler
            $controller = $this->controller(failureLimit: 2);
            $spoofed = $this->request($this->modern('tools/list'), $this->token, 'http://localhost/_agent-bridge/mcp', headers: ['X-Forwarded-Proto' => 'https'], server: ['REMOTE_ADDR' => '203.0.113.5']);
            $this->assertSame(403, $controller($spoofed)->getStatusCode(), 'spoofed proto');

            $codes = [];

            foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3'] as $fake) {
                $codes[] = $controller($this->request($this->modern('tools/list'), 'wrong', headers: ['X-Forwarded-For' => $fake], server: ['REMOTE_ADDR' => '203.0.113.5']))->getStatusCode();
            }

            $this->assertSame([401, 401, 429], $codes, 'spoofed addresses do not escape the limit of the real peer');

            // Hinter einem vertrauenswürdigen Proxy zählt die Adresse des Clients, und X-Forwarded-Proto gilt
            Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
            $this->cache = new ArrayAdapter();
            $controller = $this->controller(failureLimit: 2);
            $viaProxy = fn (string $client, string $key): int => $controller($this->request($this->modern('tools/list'), $key, 'http://localhost/_agent-bridge/mcp', headers: ['X-Forwarded-For' => $client, 'X-Forwarded-Proto' => 'https'], server: ['REMOTE_ADDR' => '10.0.0.1']))->getStatusCode();

            $this->assertSame(200, $viaProxy('198.51.100.1', $this->token), 'proto https from the proxy');
            $this->assertSame([401, 401, 429], [$viaProxy('198.51.100.1', 'wrong'), $viaProxy('198.51.100.1', 'wrong'), $viaProxy('198.51.100.1', 'wrong')]);
            $this->assertSame(401, $viaProxy('198.51.100.2', 'wrong'), 'another client behind the same proxy has its own counter');

            // Dieselben Kopfzeilen von einem Peer, der nicht in der Liste steht: ignoriert
            $stranger = $this->request($this->modern('tools/list'), $this->token, 'http://localhost/_agent-bridge/mcp', headers: ['X-Forwarded-For' => '198.51.100.9', 'X-Forwarded-Proto' => 'https'], server: ['REMOTE_ADDR' => '203.0.113.5']);
            $this->assertSame(403, $controller($stranger)->getStatusCode());
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public function testWholeNumbersWrittenAsFloatsReachTheCommandAsIntegersInBothEpochs(): void
    {
        // 1.0 und 1e2 sind ganze Zahlen (gültig nach JSON Schema); der Befehl sieht "1" und "100", in beiden Epochen gleich.
        foreach (['modern', 'legacy'] as $epoch) {
            foreach ([[1.0, '1'], [1e2, '100']] as [$value, $expected]) {
                $result = $this->call('record_get', ['table' => 'tl_content', 'id' => $value], epoch: $epoch);

                $this->assertFalse($result['isError'], $epoch);
                $this->assertSame($expected, $result['structuredContent']['argv'][6], $epoch);
            }

            // keine ganze Zahl: abgelehnt, in beiden Epochen
            $response = $this->controller()($this->request($this->epochCall($epoch, 'record_get', ['table' => 'tl_content', 'id' => 1.5]), $this->token));
            $json = json_decode((string) $response->getContent(), true);
            $this->assertTrue(isset($json['error']) || ($json['result']['isError'] ?? false), $epoch.' 1.5');
        }
    }

    public function testArgumentsMustBeAnObjectInBothEpochs(): void
    {
        $before = $this->db->fetchOne('SELECT COUNT(*) FROM tl_log');

        foreach (['modern', 'legacy'] as $epoch) {
            foreach ([[], 'text', 5] as $arguments) {
                $params = ['name' => 'inventory', 'arguments' => $arguments];
                $request = 'modern' === $epoch ? $this->modern('tools/call', $params, 'inventory') : $this->legacy('tools/call', $params);
                $response = $this->controller()($this->request($request, $this->token));
                $json = json_decode((string) $response->getContent(), true);

                $this->assertSame(-32602, $json['error']['code'] ?? null, $epoch.' '.json_encode($arguments).' '.$response->getContent());
            }

            // ohne arguments und mit {} geht es weiter
            $this->assertFalse($this->call('inventory', [], epoch: $epoch)['isError'], $epoch);
        }

        $this->assertSame((int) $before + 2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_log'), 'only the two valid inventory calls ran');
    }

    public function testMissingTimeoutOrFlockGivesGenericFiveHundredAndAClearLogLine(): void
    {
        $runner = new ConsoleRunner($this->project->dir, \PHP_BINARY, 120, 1000, '/nonexistent/timeout', $this->project->dir.'/bin/flock');
        $response = $this->controller($runner)($this->request($this->modern('tools/list'), $this->token));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('{"error":"internal_error"}', $response->getContent());
        $log = (string) $this->db->fetchOne('SELECT text FROM tl_log');
        $this->assertStringContainsString('agent_bridge.mcp.timeout_binary', $log);
        $this->assertStringContainsString('/nonexistent/timeout', $log);
    }

    public function testOAuthAccessTokenRunsAsItsOperatorLogsTheGrantAndNeedsTheMcpScope(): void
    {
        $store = $this->oauthStore();
        $grant = $store->createGrant('https://claude.ai/oauth/claude-code-client-metadata', 'Claude Code', 'claude', 1, 'agent', 'https://cms.example/_agent-bridge/mcp');
        $bearer = $this->oauthAccess($store, $grant);
        $controller = $this->controller(oauth: $store);
        $request = fn (?string $t): Request => $this->request($this->modern('tools/call', ['name' => 'record_update', 'arguments' => (object) ['table' => 'tl_content', 'id' => 1, 'values' => ['headline' => 'x'], 'dry_run' => true]], 'record_update'), $t);

        $json = json_decode((string) $controller($request($bearer))->getContent(), true);
        $this->assertFalse($json['result']['isError']);
        $this->assertContains('--operator=claude', $json['result']['structuredContent']['argv']);
        $this->assertStringStartsWith("contao-agent-bridge MCP: operator=claude via=oauth grant=$grant tool=record_update exit=0", (string) $this->db->fetchOne("SELECT text FROM tl_log WHERE text LIKE '%tool=record_update%'"));
        $this->assertFalse(str_contains((string) $this->db->fetchOne('SELECT GROUP_CONCAT(text) FROM tl_log'), substr($bearer, 4)), 'no token in the log');

        // Der feste Schlüssel schreibt weiter ohne via
        $this->assertSame(200, $controller($request($this->token))->getStatusCode());
        $this->assertSame('1', (string) $this->db->fetchOne("SELECT COUNT(*) FROM tl_log WHERE text LIKE '%via=oauth%'"));

        // Ohne Scope mcp: 403 insufficient_scope, kein Werkzeug gestartet
        $this->db->update('tl_agent_bridge_oauth', ['scopes' => 'offline_access'], ['grant_id' => $grant]);
        $before = $this->db->fetchOne('SELECT COUNT(*) FROM tl_log');
        $response = $controller($request($bearer));
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('{"error":"insufficient_scope"}', $response->getContent());
        $this->assertStringContainsString('error="insufficient_scope"', (string) $response->headers->get('WWW-Authenticate'));
        $this->assertSame($before, $this->db->fetchOne('SELECT COUNT(*) FROM tl_log'));
    }

    public function testChallengeNamesTheResourceMetadataOnlyWithOAuth(): void
    {
        $store = $this->oauthStore();
        $bearer = $this->oauthAccess($store, $store->createGrant('https://claude.ai/oauth/claude-code-client-metadata', 'Claude Code', 'claude', 1, 'agent', 'https://cms.example/_agent-bridge/mcp'));
        $meta = 'Bearer resource_metadata="https://cms.example/.well-known/oauth-protected-resource/_agent-bridge/mcp", scope="mcp"';

        $with = $this->controller(oauth: $store);
        $this->assertSame($meta, $with($this->request($this->modern('tools/list'), null))->headers->get('WWW-Authenticate'));
        $this->assertSame($meta.', error="invalid_token"', $with($this->request($this->modern('tools/list'), 'abo_'.str_repeat('0', 80)))->headers->get('WWW-Authenticate'));
        $this->assertSame($meta.', error="invalid_token"', $with($this->request($this->modern('tools/list'), 'abm_'.str_repeat('A', 43)))->headers->get('WWW-Authenticate'));

        // OAuth aus: abo_ ist ein unbekannter Schlüssel, die Antwort verrät nichts von OAuth
        $off = $this->controller(oauth: $store, oauthEnabled: false);
        $this->assertSame('Bearer', $off($this->request($this->modern('tools/list'), $bearer))->headers->get('WWW-Authenticate'));
        $this->assertSame('Bearer', $off($this->request($this->modern('tools/list'), null))->headers->get('WWW-Authenticate'));
    }

    public function testForceIsPassedOnlyWhenReleased(): void
    {
        $result = $this->call('record_delete', ['table' => 'tl_content', 'id' => 1, 'force' => true], $this->controller(allowForce: true));

        $this->assertFalse($result['isError']);
        $this->assertContains('--force', $result['structuredContent']['argv']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{string, list<string>}
     */
    private function epochCall(string $epoch, string $tool, array $arguments): array
    {
        $params = ['name' => $tool, 'arguments' => (object) $arguments];

        return 'modern' === $epoch ? $this->modern('tools/call', $params, $tool) : $this->legacy('tools/call', $params);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments, ?McpController $controller = null, string $epoch = 'modern'): array
    {
        $response = ($controller ?? $this->controller())($this->request($this->epochCall($epoch, $tool, $arguments), $this->token));
        $json = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertArrayHasKey('result', $json, (string) $response->getContent());

        return $json['result'];
    }

    /**
     * @param list<string> $hosts
     * @param list<string> $origins
     */
    private function controller(?ConsoleRunner $runner = null, bool $enabled = true, bool $requireHttps = true, array $hosts = [], array $origins = [], bool $allowForce = false, int $failureLimit = 20, int $callLimit = 120, ?OAuthStore $oauth = null, bool $oauthEnabled = true): McpController
    {
        return new McpController(
            $runner ?? $this->project->runner(),
            new TokenStore($this->db, ['claude' => 'agent']),
            new McpAudit($this->db),
            new ToolCatalog(),
            $this->cache,
            $this->project->dir,
            $enabled,
            $requireHttps,
            $hosts,
            $origins,
            $allowForce,
            false,
            $failureLimit,
            $callLimit,
            $oauth,
            null !== $oauth && $oauthEnabled,
            'https://cms.example',
        );
    }

    private function oauthStore(): OAuthStore
    {
        $operators = ['claude' => 'agent'];
        $this->db->update('tl_user', ['id' => 1], ['username' => 'agent']);

        return new OAuthStore($this->db, new TokenStore($this->db, $operators), new McpAudit($this->db), new MockHttpClient(), $this->cache, $operators, ['claude.ai'], 90);
    }

    private function oauthAccess(OAuthStore $store, string $grant): string
    {
        $token = $store->getNewToken(new OAuthClient('https://claude.ai/oauth/claude-code-client-metadata', '', []), [new OAuthId('mcp')], $grant);
        $this->assertInstanceOf(OAuthAccessToken::class, $token);
        $token->setIdentifier(bin2hex(random_bytes(40)));
        $token->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));
        $store->persistNewAccessToken($token);

        return $token->toString();
    }

    /**
     * @param array{string, list<string>}|null $body
     * @param array<string, string>            $headers
     * @param array<string, string>            $server
     */
    private function request(?array $body, ?string $token, string $url = 'https://localhost/_agent-bridge/mcp', string $method = 'POST', array $headers = [], array $server = []): Request
    {
        $request = Request::create($url, $method, server: $server, content: $body[0] ?? '');
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('Accept', 'application/json, text/event-stream');

        foreach ([...($body[1] ?? [])] as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $request->headers->set($name, $value);
        }

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        if (null !== $token) {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{string, list<string>}
     */
    private function modern(string $method, array $params = [], ?string $name = null): array
    {
        $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];

        return [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ['MCP-Protocol-Version: 2026-07-28', 'Mcp-Method: '.$method, ...(null === $name ? [] : ['Mcp-Name: '.$name])],
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{string, list<string>}
     */
    private function legacy(string $method, array $params = []): array
    {
        return [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [] === $params ? new \stdClass() : $params], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ['MCP-Protocol-Version: 2025-11-25', ...('initialize' === $method ? [] : ['Mcp-Session-Id: '.bin2hex(random_bytes(4)).'-0000-4000-8000-000000000001'])],
        ];
    }
}
