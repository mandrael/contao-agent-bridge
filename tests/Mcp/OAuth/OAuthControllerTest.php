<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp\OAuth;

use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\ContaoManager\Plugin;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthController;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthId;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthStore;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouteCollection;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Token-Endpunkt, Metadaten und Routen ohne DDEV: leerer Kernel-Schlüssel, Eingabeprüfung vor league, Resource-Regeln,
 * Ratenbegrenzung, Schalter, Issuer und grant_days im Routing (Plugin). Der Ablauf mit Code und Tokens läuft in OAuthTest.
 */
class OAuthControllerTest extends TestCase
{
    private const ISSUER = 'https://cms.example';

    /** Jedes invalid_grant am Token-Endpunkt: derselbe Text, kein hint */
    private const INVALID_GRANT = [
        'error' => 'invalid_grant',
        'error_description' => 'The provided authorization grant (e.g., authorization code, resource owner credentials) or refresh token is invalid, expired, revoked, does not match the redirection URI used in the authorization request, or was issued to another client.',
    ];

    private Connection $db;

    private string $dir;

    private ArrayAdapter|null $cache = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/acli-oauth-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0o777, true);
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->dir);
    }

    // ---- Regel 1: leerer Kernel-Schlüssel ----

    public function testAnEmptyKernelSecretGivesFiveHundredWithoutDetails(): void
    {
        $response = $this->controller(secret: '')->token($this->tokenRequest(['grant_type' => 'authorization_code']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('{"error":"server_error"}', $response->getContent());
        $this->assertSame('contao-agent-bridge MCP: token failed: RuntimeException', $this->db->fetchOne('SELECT text FROM tl_log'));

        // Gegenprobe: mit Schlüssel erreicht die Anfrage league (unsupported_grant_type)
        $response = $this->controller()->token($this->tokenRequest(['grant_type' => 'password']));
        $this->assertSame([400, 'unsupported_grant_type'], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['error']]);
    }

    // ---- Regel 10 (Resource): fehlt, gleich, Großschreibung, Schrägstrich, fremd ----

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function resources(): iterable
    {
        yield 'fehlt' => [null, true];
        yield 'gleich' => ['https://cms.example/_agent-bridge/mcp', true];
        yield 'Host großgeschrieben' => ['HTTPS://CMS.Example/_agent-bridge/mcp', true];
        yield 'Schrägstrich am Ende' => ['https://cms.example/_agent-bridge/mcp/', true];
        yield 'fremder Host' => ['https://evil.example/_agent-bridge/mcp', false];
        yield 'fremder Pfad' => ['https://cms.example/other', false];
        yield 'Pfad großgeschrieben' => ['https://cms.example/_AGENT-bridge/mcp', false];
        yield 'mit Fragment' => ['https://cms.example/_agent-bridge/mcp#x', false];
        yield 'mit Query' => ['https://cms.example/_agent-bridge/mcp?x=1', false];
        yield 'leer' => ['', false];
        yield 'Liste' => [['https://cms.example/_agent-bridge/mcp'], false];
    }

    #[DataProvider('resources')]
    public function testResourceRulesAtTheTokenEndpoint(mixed $resource, bool $accepted): void
    {
        $fields = ['grant_type' => 'password'] + (null === $resource ? [] : ['resource' => $resource]);
        $json = json_decode((string) $this->controller()->token($this->tokenRequest($fields))->getContent(), true);

        // angenommen = die Anfrage kommt bis league (dessen Antwort auf grant_type=password), sonst invalid_target
        $this->assertSame($accepted ? 'unsupported_grant_type' : 'invalid_target', $json['error']);
    }

    // ---- Token-Endpunkt: nur form-urlencoded, Ratenbegrenzung, kein Cookie ----

    public function testOnlyFormUrlencodedIsAccepted(): void
    {
        foreach (['application/json', 'text/plain', 'multipart/form-data', ''] as $type) {
            $request = $this->tokenRequest(['grant_type' => 'password']);
            $request->headers->set('Content-Type', $type);

            $response = $this->controller()->token($request);
            $this->assertSame([400, 'invalid_request'], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['error']], $type);
        }

        $request = $this->tokenRequest(['grant_type' => 'password']);
        $request->headers->set('Content-Type', 'Application/X-WWW-Form-Urlencoded; charset=UTF-8');
        $this->assertSame('unsupported_grant_type', json_decode((string) $this->controller()->token($request)->getContent(), true)['error']);
    }

    public function testFailuresAtTheTokenEndpointAreLimitedPerIp(): void
    {
        $controller = $this->controller(failureLimit: 3);
        $statuses = [];

        foreach (range(1, 5) as $unused) {
            $response = $controller->token($this->tokenRequest(['grant_type' => 'password']));
            $statuses[] = $response->getStatusCode();
        }

        $this->assertSame([400, 400, 400, 429, 429], $statuses);
        $this->assertSame('{"error":"too_many_requests"}', $response->getContent());
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // Eine andere IP ist nicht betroffen
        $other = $this->tokenRequest(['grant_type' => 'password']);
        $other->server->set('REMOTE_ADDR', '203.0.113.9');
        $this->assertSame(400, $controller->token($other)->getStatusCode());
    }

    public function testTokenResponsesSetNoCookieAndAreNotCached(): void
    {
        foreach ([$this->tokenRequest(['grant_type' => 'password']), $this->tokenRequest(['grant_type' => 'password', 'resource' => 'https://evil.example/x'])] as $request) {
            $response = $this->controller()->token($request);

            $this->assertCount(0, $response->headers->getCookies());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    // ---- Code-Tausch mit dem echten league-Server (Regeln 4, 5, 7, 8, 15) ----

    public function testEveryScopeRequestEndsInExactlyTheMcpScope(): void
    {
        foreach (['mcp offline_access', 'offline_access', null, 'mcp'] as $scope) {
            [$store, $controller, $grant] = $this->flow();
            [$code, $verifier] = $this->issue($controller, $grant, scope: $scope);
            [$status, $json] = $this->exchange($controller, $code, $verifier);

            $this->assertSame(200, $status, (string) $scope);
            $this->assertTrue(str_starts_with($json['access_token'], 'abo_'));
            $this->assertSame('Bearer', $json['token_type']);
            $this->assertSame(3600, $json['expires_in']);
            $this->assertNotEmpty($json['refresh_token']);
            $this->assertSame(['mcp'], $store->authenticateAccess($json['access_token'], 'https://cms.example/_agent-bridge/mcp')['scopes'] ?? null, (string) $scope);
        }
    }

    public function testAnExchangeThatDoesNotMatchTheCodeIsInvalidGrantAndBurnsTheCode(): void
    {
        [$store, $controller] = $this->flow();
        $store->createGrant('https://claude.ai/oauth/b', 'Client', 'claude', 7, 'agent', 'https://cms.example/_agent-bridge/mcp');
        // Ein zweites Einlösen widerruft die Freigabe: jeder Fall braucht eine frische.
        $fresh = static fn (): string => $store->createGrant('https://claude.ai/oauth/a', 'Client', 'claude', 7, 'agent', 'https://cms.example/_agent-bridge/mcp');
        $cases = [
            'wrong verifier' => fn (string $v): array => ['code_verifier' => $this->verifier()],
            'missing verifier' => fn (string $v): array => ['code_verifier' => null],
            'malformed verifier' => fn (string $v): array => ['code_verifier' => 'short'],
            'other loopback port' => fn (string $v): array => ['redirect_uri' => 'http://localhost:4000/callback'],
            'code of another client' => fn (string $v): array => ['client_id' => 'https://claude.ai/oauth/b'],
        ];

        foreach ($cases as $name => $change) {
            $grant = $fresh();
            [$code, $verifier] = $this->issue($controller, $grant);
            [$status, $json] = $this->exchange($controller, $code, $verifier, $change($verifier));
            $this->assertSame([400, self::INVALID_GRANT], [$status, $json], $name.' (complete JSON: no hint, one text)');

            // verbraucht: auch mit richtigen Angaben kein Token mehr, und das Wiedereinlösen widerruft die Freigabe
            $this->assertNotNull($store->validGrant($grant), $name.' (grant lives until the replay)');
            $this->assertSame(self::INVALID_GRANT, $this->exchange($controller, $code, $verifier)[1], $name.' (reuse)');
            $this->assertNull($store->validGrant($grant), $name.' (replay revokes the grant)');
        }

        // Fehlt die redirect_uri ganz, ist es ein fehlender Parameter (RFC 6749 5.2: invalid_request)
        [$code, $verifier] = $this->issue($controller, $fresh());
        $this->assertSame('invalid_request', $this->exchange($controller, $code, $verifier, ['redirect_uri' => null])[1]['error']);

        [$code, $verifier] = $this->issue($controller, $fresh());
        [$status, $json] = $this->exchange($controller, $code, $verifier, ['client_id' => 'https://evil.example/oauth/a']);
        $this->assertSame([401, 'invalid_client'], [$status, $json['error']], 'host not allowed');
        $this->assertSame(200, $this->exchange($controller, $code, $verifier)[0], 'the code is untouched by a refused client');
    }

    public function testAClientWithoutAnyGrantCausesNoOutgoingRequest(): void
    {
        $this->flow(); // Freigabe für oauth/a
        $requests = 0;
        $http = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{}', ['http_code' => 404]);
        });
        $operators = ['claude' => 'agent'];
        $controller = $this->controller(store: new OAuthStore($this->db, new TokenStore($this->db, $operators), new McpAudit($this->db), $http, new ArrayAdapter(), $operators, ['claude.ai'], 90, ['claude.ai' => '160.79.104.10']));

        // oauth/A: nur die Kollation der Datenbank hält es für den bekannten Client oauth/a.
        foreach (['unknown', 'A'] as $path) {
            [$status, $json] = $this->exchange($controller, 'x', $this->verifier(), ['client_id' => 'https://claude.ai/oauth/'.$path]);
            $this->assertSame([401, 'invalid_client', 0], [$status, $json['error'], $requests], $path);
        }

        // Gegenprobe: ein Client mit Freigabe wird aufgelöst.
        $this->exchange($controller, 'x', $this->verifier(), ['client_id' => 'https://claude.ai/oauth/a']);
        $this->assertSame(1, $requests);
    }

    public function testACodeIsSingleUseAndNeedsAGrantThatStillQualifies(): void
    {
        [$store, $controller, $grant] = $this->flow();
        [$code, $verifier] = $this->issue($controller, $grant);

        $this->assertSame(200, $this->exchange($controller, $code, $verifier)[0]);
        $this->assertSame(self::INVALID_GRANT, $this->exchange($controller, $code, $verifier)[1]);

        // Administratorrecht zwischen Freigabe und Tausch entzogen
        [$code, $verifier] = $this->issue($controller, $grant);
        $this->db->update('tl_user', ['admin' => ''], ['username' => 'agent']);
        $before = (int) $this->db->fetchOne("SELECT COUNT(*) FROM tl_agent_bridge_oauth_token WHERE kind = 'access'");
        [$status, $json] = $this->exchange($controller, $code, $verifier);
        $this->assertSame([400, self::INVALID_GRANT], [$status, $json]);
        $this->assertSame($before, (int) $this->db->fetchOne("SELECT COUNT(*) FROM tl_agent_bridge_oauth_token WHERE kind = 'access'"), 'no token issued');
    }

    public function testRefreshRotatesAndAReplayRevokesTheGrant(): void
    {
        [$store, $controller, $grant] = $this->flow();
        [$code, $verifier] = $this->issue($controller, $grant);
        [, $first] = $this->exchange($controller, $code, $verifier);
        $resource = 'https://cms.example/_agent-bridge/mcp';

        [$status, $second] = $this->token($controller, ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => 'https://claude.ai/oauth/a', 'resource' => $resource, 'scope' => 'mcp offline_access']);
        $this->assertSame(200, $status);
        $this->assertNotSame($first['access_token'], $second['access_token']);
        $this->assertNull($store->authenticateAccess($first['access_token'], $resource), 'old access token');
        $this->assertNotNull($store->authenticateAccess($second['access_token'], $resource));

        [$status, $json] = $this->token($controller, ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => 'https://claude.ai/oauth/a']);
        $this->assertSame([400, self::INVALID_GRANT], [$status, $json], 'replay');
        $this->assertNull($store->authenticateAccess($second['access_token'], $resource), 'grant revoked by the replay');
        $this->assertSame(self::INVALID_GRANT, $this->token($controller, ['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => 'https://claude.ai/oauth/a'])[1]);
        $this->assertStringContainsString('revoked (refresh token reused)', (string) $this->db->fetchOne('SELECT text FROM tl_log'));
    }

    public function testAConsumedAndMeanwhileExpiredRefreshTokenStillRevokesTheGrant(): void
    {
        [$store, $controller, $grant] = $this->flow();
        $resource = 'https://cms.example/_agent-bridge/mcp';
        [$code, $verifier] = $this->issue($controller, $grant);
        [, $live] = $this->exchange($controller, $code, $verifier);
        $this->assertNotNull($store->authenticateAccess($live['access_token'], $resource));

        // Ein Refresh-Token, das schon verbraucht (revoked) und abgelaufen ist: league lehnt es vor der Replay-Prüfung ab.
        $expired = $this->craftRefreshToken('expired-refresh-id', $grant, time() - 60);
        $this->db->insert('tl_agent_bridge_oauth_token', ['kind' => 'refresh', 'token_hash' => hash('sha256', 'expired-refresh-id'), 'grant_id' => $grant, 'expires' => time() - 60, 'revoked' => '1']);

        [$status, $json] = $this->token($controller, ['grant_type' => 'refresh_token', 'refresh_token' => $expired, 'client_id' => 'https://claude.ai/oauth/a']);
        $this->assertSame([400, self::INVALID_GRANT], [$status, $json]);
        $this->assertNull($store->authenticateAccess($live['access_token'], $resource), 'the replay of the expired token revoked the grant');
        $this->assertStringContainsString('revoked (refresh token reused)', (string) $this->db->fetchOne('SELECT text FROM tl_log'));
    }

    public function testAnExpiredRefreshTokenThatWasNeverUsedIsRefusedWithoutRevokingTheGrant(): void
    {
        [$store, $controller, $grant] = $this->flow();
        [$code, $verifier] = $this->issue($controller, $grant);
        [, $live] = $this->exchange($controller, $code, $verifier);
        $expired = $this->craftRefreshToken('expired-unused-id', $grant, time() - 60);
        $this->db->insert('tl_agent_bridge_oauth_token', ['kind' => 'refresh', 'token_hash' => hash('sha256', 'expired-unused-id'), 'grant_id' => $grant, 'expires' => time() - 60]);

        // Zweimal: der erste Versuch darf das abgelaufene Token nicht verbrauchen, sonst hielte der zweite es für ein Replay
        foreach ([1, 2] as $attempt) {
            $this->assertSame([400, self::INVALID_GRANT], $this->token($controller, ['grant_type' => 'refresh_token', 'refresh_token' => $expired, 'client_id' => 'https://claude.ai/oauth/a']));
            $this->assertNotNull($store->authenticateAccess($live['access_token'], 'https://cms.example/_agent-bridge/mcp'), "attempt $attempt: an unused expired token is no replay");
        }
    }

    public function testAConsumedAndMeanwhileExpiredAuthorizationCodeRevokesTheGrant(): void
    {
        [$store, $controller, $grant] = $this->flow();
        $resource = 'https://cms.example/_agent-bridge/mcp';
        [$code, $verifier] = $this->issue($controller, $grant);
        [$status, $live] = $this->exchange($controller, $code, $verifier);
        $this->assertSame(200, $status);
        $this->assertNotNull($store->authenticateAccess($live['access_token'], $resource));

        // Replay desselben, inzwischen abgelaufenen Codes: league lehnt ihn vor der Replay-Prüfung ab.
        $this->assertSame([400, self::INVALID_GRANT], $this->exchange($controller, $this->expired($code), $verifier));
        $this->assertNull($store->authenticateAccess($live['access_token'], $resource), 'the replay of the expired code revoked the grant');
        $this->assertStringContainsString('revoked (authorization code reused)', (string) $this->db->fetchOne('SELECT text FROM tl_log'));
    }

    public function testAnExpiredAuthorizationCodeThatWasNeverUsedRevokesNothing(): void
    {
        [$store, $controller, $grant] = $this->flow();
        [$code, $verifier] = $this->issue($controller, $grant);
        [$other, $otherVerifier] = $this->issue($controller, $grant);
        [, $live] = $this->exchange($controller, $other, $otherVerifier);

        // Zweimal: der erste Versuch darf den abgelaufenen Code nicht verbrauchen.
        foreach ([1, 2] as $attempt) {
            $this->assertSame([400, self::INVALID_GRANT], $this->exchange($controller, $this->expired($code), $verifier));
            $this->assertNotNull($store->authenticateAccess($live['access_token'], 'https://cms.example/_agent-bridge/mcp'), "attempt $attempt: an unused expired code is no replay");
        }
    }

    public function testASuccessfulExchangeResetsTheFailureCounter(): void
    {
        [, $controller, $grant] = $this->flow(failureLimit: 3);

        $this->assertSame(400, $this->token($controller, ['grant_type' => 'password'])[0]);
        $this->assertSame(400, $this->token($controller, ['grant_type' => 'password'])[0]);
        [$code, $verifier] = $this->issue($controller, $grant);
        $this->assertSame(200, $this->exchange($controller, $code, $verifier)[0], 'the third request still passes and succeeds');

        // Ohne Rücksetzen wäre die IP jetzt (3 Anfragen im Fenster) gesperrt.
        $this->assertSame(400, $this->token($controller, ['grant_type' => 'password'])[0]);
        $this->assertSame(400, $this->token($controller, ['grant_type' => 'password'])[0]);
        $this->assertSame(400, $this->token($controller, ['grant_type' => 'password'])[0]);
        $this->assertSame(429, $this->token($controller, ['grant_type' => 'password'])[0], 'and the limit still applies afterwards');
    }

    public function testTheBodyOfTheTokenEndpointIsLimited(): void
    {
        $body = 'grant_type=password&pad='.str_repeat('x', 17000);
        $request = Request::create(self::ISSUER.'/_agent-bridge/oauth/token', 'POST', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '198.51.100.7'], content: $body);
        $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');

        $response = $this->controller()->token($request);
        $this->assertSame([413, '{"error":"invalid_request"}'], [$response->getStatusCode(), $response->getContent()]);

        // nur über die Content-Length-Kopfzeile
        $request = $this->tokenRequest(['grant_type' => 'password']);
        $request->headers->set('Content-Length', '17000');
        $this->assertSame(413, $this->controller()->token($request)->getStatusCode());
    }

    // ---- Schalter und Metadaten ----

    public function testSwitchesOffMeanNotFoundForEveryRoute(): void
    {
        foreach ([$this->controller(oauth: false), $this->controller(mcp: false)] as $controller) {
            foreach ([
                fn () => $controller->protectedResource(Request::create('https://cms.example/.well-known/oauth-protected-resource')),
                fn () => $controller->authorizationServer(Request::create('https://cms.example/.well-known/oauth-authorization-server')),
                fn () => $controller->token($this->tokenRequest(['grant_type' => 'password'])),
                fn () => $controller->authorize(Request::create('https://cms.example/contao/agent-bridge/oauth/authorize')),
            ] as $call) {
                try {
                    $call();
                    $this->fail('expected 404');
                } catch (NotFoundHttpException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testMetadataIsExact(): void
    {
        $controller = $this->controller();
        $https = Request::create('https://cms.example/.well-known/oauth-authorization-server');

        // Wie Token-Endpunkt und MCP: ohne HTTPS keine Metadaten.
        $this->assertSame(400, $controller->protectedResource(Request::create('http://cms.example/.well-known/oauth-protected-resource'))->getStatusCode());
        $this->assertSame(400, $controller->authorizationServer(Request::create('http://cms.example/.well-known/oauth-authorization-server'))->getStatusCode());

        $this->assertSame([
            'resource' => 'https://cms.example/_agent-bridge/mcp',
            'authorization_servers' => ['https://cms.example'],
            'scopes_supported' => ['mcp'],
            'bearer_methods_supported' => ['header'],
        ], json_decode((string) $controller->protectedResource($https)->getContent(), true));

        $server = json_decode((string) $controller->authorizationServer($https)->getContent(), true);
        $this->assertSame([
            'issuer' => 'https://cms.example',
            'authorization_endpoint' => 'https://cms.example/contao/agent-bridge/oauth/authorize',
            'token_endpoint' => 'https://cms.example/_agent-bridge/oauth/token',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'scopes_supported' => ['mcp', 'offline_access'],
            'authorization_response_iss_parameter_supported' => true,
        ], $server);
        $this->assertStringContainsString('no-store', (string) $controller->authorizationServer($https)->headers->get('Cache-Control'));
    }

    // ---- Regel 10 (Issuer) und grant_days: Routing im Plugin ----

    public function testRoutesExistOnlyWithBothSwitchesAndAreStatelessWhereRequired(): void
    {
        $this->assertNull($this->routes(['agent_bridge.mcp.enabled' => false]));
        $this->assertSame(['agent_bridge_mcp'], array_keys($this->routes(['agent_bridge.mcp.oauth.enabled' => false])->all()));

        $routes = $this->routes();
        $this->assertSame(['agent_bridge_mcp', 'agent_bridge_oauth_resource', 'agent_bridge_oauth_resource_root', 'agent_bridge_oauth_server', 'agent_bridge_oauth_token', 'agent_bridge_oauth_authorize'], array_keys($routes->all()));
        $this->assertSame('/.well-known/oauth-protected-resource/_agent-bridge/mcp', $routes->get('agent_bridge_oauth_resource')?->getPath());
        $this->assertSame('/_agent-bridge/oauth/token', $routes->get('agent_bridge_oauth_token')?->getPath());
        $this->assertSame('/contao/agent-bridge/oauth/authorize', $routes->get('agent_bridge_oauth_authorize')?->getPath());

        foreach (['agent_bridge_oauth_resource', 'agent_bridge_oauth_resource_root', 'agent_bridge_oauth_server', 'agent_bridge_oauth_token'] as $name) {
            $this->assertTrue($routes->get($name)?->getDefault('_stateless'), $name.' stateless (no Set-Cookie)');
            $this->assertFalse($routes->get($name)?->getDefault('_token_check'), $name);
            $this->assertNull($routes->get($name)?->getDefault('_scope'), $name.' without firewall');
        }

        $this->assertSame('backend', $routes->get('agent_bridge_oauth_authorize')?->getDefault('_scope'));
        $this->assertSame(['POST'], $routes->get('agent_bridge_oauth_token')?->getMethods());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badIssuers(): iterable
    {
        yield 'leer' => [''];
        yield 'http' => ['http://cms.example'];
        yield 'Schrägstrich am Ende' => ['https://cms.example/'];
        yield 'mit Pfad' => ['https://cms.example/cms'];
        yield 'mit Userinfo' => ['https://user@cms.example'];
        yield 'mit Query' => ['https://cms.example?x=1'];
        yield 'Großschreibung' => ['https://CMS.example'];
    }

    #[DataProvider('badIssuers')]
    public function testAnInvalidIssuerBreaksTheRoutingBuild(string $issuer): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('agent_bridge.mcp.oauth.issuer');

        $this->routes(['agent_bridge.mcp.oauth.issuer' => $issuer]);
    }

    public function testValidIssuersWithPort(): void
    {
        $this->assertNotNull($this->routes(['agent_bridge.mcp.oauth.issuer' => 'https://acli-c57.ddev.site:8443']));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badGrantDays(): iterable
    {
        yield 'null' => [0];
        yield 'negativ' => [-5];
        yield 'zu groß' => [1827];
        yield 'Text' => ['90'];
        yield 'Kommazahl' => [90.5];
    }

    #[DataProvider('badGrantDays')]
    public function testGrantDaysOutsideOneToTheMaximumBreakTheRoutingBuild(mixed $days): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('grant_days');

        $this->routes(['agent_bridge.mcp.oauth.grant_days' => $days]);
    }

    public function testGrantDaysAtTheBoundsAreAccepted(): void
    {
        foreach ([1, 90, 1826] as $days) {
            $this->assertNotNull($this->routes(['agent_bridge.mcp.oauth.grant_days' => $days]), (string) $days);
        }
    }

    // ---- Hilfen ----

    /**
     * @return array{OAuthStore, OAuthController, string} Store, Controller, Grant-Kennung (Benutzer agent mit Operator claude)
     */
    private function flow(int $failureLimit = 20): array
    {
        $this->db->executeStatement("CREATE TABLE IF NOT EXISTS tl_user (id INTEGER PRIMARY KEY, username TEXT, admin TEXT DEFAULT '', disable TEXT DEFAULT '', start TEXT DEFAULT '', stop TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE IF NOT EXISTS tl_agent_bridge_token (id INTEGER PRIMARY KEY AUTOINCREMENT, operator TEXT, token_hash TEXT UNIQUE, prefix TEXT, expires INT DEFAULT 0, revoked TEXT DEFAULT '', last_used INT DEFAULT 0, created INT DEFAULT 0)");
        $this->db->executeStatement("CREATE TABLE IF NOT EXISTS tl_agent_bridge_oauth (id INTEGER PRIMARY KEY AUTOINCREMENT, grant_id TEXT UNIQUE, client_id TEXT COLLATE NOCASE, client_name TEXT, operator TEXT, user_id INT, username TEXT, scopes TEXT, resource TEXT, created INT, expires INT, last_used INT DEFAULT 0, revoked TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE IF NOT EXISTS tl_agent_bridge_oauth_token (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, token_hash TEXT UNIQUE, grant_id TEXT, expires INT, revoked TEXT DEFAULT '')");
        $this->db->executeStatement('DELETE FROM tl_user');
        $this->db->insert('tl_user', ['id' => 7, 'username' => 'agent', 'admin' => '1']);

        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            $known = ['https://claude.ai/oauth/a', 'https://claude.ai/oauth/b'];

            return \in_array($url, $known, true)
                ? new MockResponse(json_encode(['client_id' => $url, 'client_name' => 'Client', 'redirect_uris' => ['http://localhost/callback']]))
                : new MockResponse('{}', ['http_code' => 404]);
        });
        $operators = ['claude' => 'agent'];
        $store = new OAuthStore($this->db, new TokenStore($this->db, $operators), new McpAudit($this->db), $http, $this->cache ??= new ArrayAdapter(), $operators, ['claude.ai'], 90, ['claude.ai' => '160.79.104.10']);
        $controller = $this->controller(failureLimit: $failureLimit, store: $store);
        $grant = $store->createGrant('https://claude.ai/oauth/a', 'Client', 'claude', 7, 'agent', 'https://cms.example/_agent-bridge/mcp');

        return [$store, $controller, $grant];
    }

    /**
     * Ein von league ausgestelltes Refresh-Token mit frei gewähltem Ablauf (gleicher Schlüssel wie OAuthController::server()).
     */
    private function craftRefreshToken(string $refreshId, string $grant, int $expires): string
    {
        return Crypto::encrypt((string) json_encode([
            'client_id' => 'https://claude.ai/oauth/a',
            'refresh_token_id' => $refreshId,
            'access_token_id' => 'unused-access-id',
            'scopes' => ['mcp'],
            'user_id' => $grant,
            'expire_time' => $expires,
        ]), $this->oauthKey());
    }

    private function oauthKey(): Key
    {
        return Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, hash_hkdf('sha256', 'unit-test-kernel-secret', 32, 'contao-agent-bridge oauth v1')));
    }

    /**
     * Derselbe Code, nur schon abgelaufen (die ID bleibt, damit die Zuordnung in der Datenbank passt).
     */
    private function expired(string $code): string
    {
        $payload = json_decode(Crypto::decrypt($code, $this->oauthKey()), true);
        $payload['expire_time'] = time() - 60;

        return Crypto::encrypt((string) json_encode($payload), $this->oauthKey());
    }

    private function verifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Stellt wie die Freigabeseite einen Code aus (league-Server des Controllers), ohne Backend-Sitzung.
     *
     * @return array{string, string} Code und Verifier
     */
    private function issue(OAuthController $controller, string $grant, string|null $scope = 'mcp offline_access'): array
    {
        $verifier = $this->verifier();
        $query = array_filter([
            'response_type' => 'code',
            'client_id' => 'https://claude.ai/oauth/a',
            'redirect_uri' => 'http://localhost:3118/callback',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'st',
            'scope' => $scope,
        ], static fn ($v): bool => null !== $v);
        $factory = new Psr17Factory();
        $server = $controller->server();
        $authRequest = $server->validateAuthorizationRequest((new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest(Request::create(self::ISSUER.'/contao/agent-bridge/oauth/authorize', 'GET', $query)));
        $authRequest->setUser(new OAuthId($grant));
        $authRequest->setAuthorizationApproved(true);
        parse_str((string) parse_url($server->completeAuthorizationRequest($authRequest, $factory->createResponse())->getHeaderLine('Location'), PHP_URL_QUERY), $params);

        return [(string) $params['code'], $verifier];
    }

    /**
     * @param array<string, string|null> $override
     *
     * @return array{int, array<string, mixed>}
     */
    private function exchange(OAuthController $controller, string $code, string $verifier, array $override = []): array
    {
        return $this->token($controller, $override + [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => 'http://localhost:3118/callback',
            'client_id' => 'https://claude.ai/oauth/a',
            'resource' => 'https://cms.example/_agent-bridge/mcp',
        ]);
    }

    /**
     * @param array<string, string|null> $fields
     *
     * @return array{int, array<string, mixed>}
     */
    private function token(OAuthController $controller, array $fields): array
    {
        $response = $controller->token($this->tokenRequest(array_filter($fields, static fn ($v): bool => null !== $v)));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /**
     * @param array<string, mixed> $override
     */
    private function routes(array $override = []): RouteCollection|null
    {
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn(new Container(new ParameterBag($override + [
            'agent_bridge.mcp.enabled' => true,
            'agent_bridge.mcp.oauth.enabled' => true,
            'agent_bridge.mcp.oauth.issuer' => self::ISSUER,
            'agent_bridge.mcp.oauth.grant_days' => 90,
            'contao.backend.route_prefix' => '/contao',
        ])));

        return (new Plugin())->getRouteCollection($this->createStub(\Symfony\Component\Config\Loader\LoaderResolverInterface::class), $kernel);
    }

    private function controller(string $secret = 'unit-test-kernel-secret', bool $mcp = true, bool $oauth = true, int $failureLimit = 20, OAuthStore|null $store = null): OAuthController
    {
        $operators = ['claude' => 'agent'];
        $audit = new McpAudit($this->db);
        $store ??= new OAuthStore($this->db, new TokenStore($this->db, $operators), $audit, new MockHttpClient(), new ArrayAdapter(), $operators, ['claude.ai'], 90, ['claude.ai' => '160.79.104.10']);

        return new OAuthController(
            $store,
            new TokenStore($this->db, $operators),
            $audit,
            $this->createStub(Security::class),
            new Environment(new ArrayLoader()),
            $this->createStub(ContaoCsrfTokenManager::class),
            'contao_csrf_token',
            $secret,
            $operators,
            $mcp,
            $oauth,
            self::ISSUER,
            '/contao',
            true,
            $this->cache ??= new ArrayAdapter(),
            $this->dir,
            $failureLimit,
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function tokenRequest(array $fields): Request
    {
        $request = Request::create(self::ISSUER.'/_agent-bridge/oauth/token', 'POST', $fields, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '198.51.100.7']);
        $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');

        return $request;
    }
}
