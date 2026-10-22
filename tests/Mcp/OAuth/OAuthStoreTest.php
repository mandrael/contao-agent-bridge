<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp\OAuth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthAccessToken;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthClient;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthId;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthStore;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Plan-Regeln 2 bis 8, 13 und 14 gegen SQLite statt Contao-Datenbank und einen MockHttpClient statt Netz: CIMD-Prüfung,
 * Cache, Scopes, Access-Token-Form, atomarer Verbrauch, Replay, Grant-Prüfung bei jeder Verwendung.
 */
class OAuthStoreTest extends TestCase
{
    private const CID = 'https://claude.ai/oauth/claude-code-client-metadata';

    private const RESOURCE = 'https://cms.example/_agent-bridge/mcp';

    /** Feste öffentliche Auflösung: die Tests brauchen kein DNS, die IP wird weiter auf private Ziele geprüft. */
    private const DNS = ['claude.ai' => '160.79.104.10'];

    private Connection $db;

    private ArrayAdapter $cache;

    /** @var list<string> abgerufene URLs des MockHttpClient */
    private array $requests = [];

    /** @var array<string, mixed> Optionen des letzten Abrufs */
    private array $options = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->requests = [];
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement("CREATE TABLE tl_user (id INTEGER PRIMARY KEY, username TEXT, admin TEXT DEFAULT '', disable TEXT DEFAULT '', start TEXT DEFAULT '', stop TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_token (id INTEGER PRIMARY KEY AUTOINCREMENT, operator TEXT, user_id INT DEFAULT 0, username TEXT DEFAULT '', token_hash TEXT UNIQUE, prefix TEXT, expires INT DEFAULT 0, revoked TEXT DEFAULT '', last_used INT DEFAULT 0, created INT DEFAULT 0)");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_oauth (id INTEGER PRIMARY KEY AUTOINCREMENT, grant_id TEXT UNIQUE, client_id TEXT, client_name TEXT, operator TEXT, user_id INT, username TEXT, scopes TEXT, resource TEXT, created INT, expires INT, last_used INT DEFAULT 0, revoked TEXT DEFAULT '')");
        $this->db->executeStatement("CREATE TABLE tl_agent_bridge_oauth_token (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, token_hash TEXT UNIQUE, grant_id TEXT, expires INT, revoked TEXT DEFAULT '')");
        $this->db->executeStatement('CREATE TABLE tl_log (id INTEGER PRIMARY KEY, tstamp INT, source TEXT, action TEXT, username TEXT, text TEXT, func TEXT, browser TEXT, uri TEXT, page INT)');
        $this->db->insert('tl_user', ['id' => 7, 'username' => 'agent', 'admin' => '1']);
    }

    // ---- Regel 2: CIMD-Prüfung zentral (auch am Token-Endpunkt über getClientEntity) ----

    public function testAllowedHostLoadsTheDocumentWithTimeoutAndWithoutRedirects(): void
    {
        $store = $this->store($this->http([$this->document()]));
        $client = $store->getClientEntity(self::CID);

        $this->assertInstanceOf(OAuthClient::class, $client);
        $this->assertSame(self::CID, $client->getIdentifier());
        $this->assertSame(['http://localhost/callback', 'http://127.0.0.1/callback'], $client->getRedirectUri());
        $this->assertSame('Claude Code', $client->getName());
        $this->assertSame(5.0, (float) $this->options['timeout']);
        $this->assertSame(0, $this->options['max_redirects']);
        $this->assertSame([self::CID], $this->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'Host nicht erlaubt' => ['https://evil.example/oauth/x'];
        yield 'Suffix des erlaubten Hosts' => ['https://claude.ai.evil.example/oauth/x'];
        yield 'Unterdomäne' => ['https://evil.claude.ai/oauth/x'];
        yield 'URL länger als die Spalte (255)' => ['https://claude.ai/oauth/'.str_repeat('a', 240)];
        yield 'http' => ['http://claude.ai/oauth/x'];
        yield 'anderer Port' => ['https://claude.ai:8443/oauth/x'];
        yield 'Userinfo' => ['https://user@claude.ai/oauth/x'];
        yield 'Userinfo mit Passwort' => ['https://user:pw@claude.ai/oauth/x'];
        yield 'IP-Literal' => ['https://127.0.0.1/x'];
        yield 'IPv6-Literal' => ['https://[::1]/x'];
        yield 'ohne Pfad' => ['https://claude.ai'];
        yield 'nur Schrägstrich' => ['https://claude.ai/'];
        yield 'Fragment' => ['https://claude.ai/oauth/x#y'];
        yield 'leer' => [''];
        yield 'kein URL' => ['claude-code'];
    }

    #[DataProvider('refusedUrls')]
    public function testRefusedUrlsNeverCauseARequest(string $url): void
    {
        $store = $this->store($this->http([$this->document()]));

        $this->assertNull($store->clientDocument($url));
        $this->assertNull($store->getClientEntity($url));
        $this->assertSame([], $this->requests, 'no fetch');
    }

    public function testDocumentWithAnotherClientIdIsRefused(): void
    {
        $this->assertNull($this->store($this->http([$this->document(['client_id' => 'https://claude.ai/oauth/other'])]))->clientDocument(self::CID));
    }

    public function testTheRequestIsBoundedInTimeAndAsksForNoCompression(): void
    {
        $this->store($this->http([$this->document()]))->clientDocument(self::CID);

        $this->assertSame(5.0, (float) $this->options['timeout'], 'idle timeout');
        $this->assertSame(5.0, (float) $this->options['max_duration'], 'total duration (trickle responses)');
        $this->assertStringContainsString('accept-encoding: identity', strtolower(implode("\n", $this->options['headers'])));
    }

    public function testAnExpandedBodyOverTheLimitIsRefusedEvenWhenTheTransportCountsLess(): void
    {
        // Wie bei gzip: die Transportbytes (on_progress) bleiben klein, getContent() liefert den entpackten Körper.
        $inner = $this->http([$this->document(['pad' => str_repeat('x', 70000)])]);
        $blind = new class($inner) implements HttpClientInterface {
            public function __construct(private readonly HttpClientInterface $inner)
            {
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                unset($options['on_progress']);

                return $this->inner->request($method, $url, $options);
            }

            public function stream(ResponseInterface|iterable $responses, float|null $timeout = null): ResponseStreamInterface
            {
                return $this->inner->stream($responses, $timeout);
            }

            public function withOptions(array $options): static
            {
                return new static($this->inner->withOptions($options));
            }
        };

        $this->assertNull($this->store($blind)->clientDocument(self::CID));
        $this->assertCount(1, $this->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateAddresses(): iterable
    {
        yield 'Loopback' => ['127.0.0.1'];
        yield '10/8' => ['10.1.2.3'];
        yield '172.16/12' => ['172.16.0.1'];
        yield '192.168/16' => ['192.168.0.5'];
        yield 'Link-Local (Metadaten)' => ['169.254.169.254'];
        yield 'IPv6 Loopback' => ['::1'];
    }

    #[DataProvider('privateAddresses')]
    public function testAnAllowedHostThatResolvesToAPrivateAddressIsNeverFetched(string $ip): void
    {
        $store = $this->store($this->http([$this->document()]), resolve: ['claude.ai' => $ip]);

        $this->assertNull($store->clientDocument(self::CID));
        $this->assertSame([], $this->requests, 'no request reached the transport');

        // Gegenprobe: dieselbe URL mit öffentlicher Auflösung wird abgerufen
        $this->assertNotNull($this->store($this->http([$this->document()]))->clientDocument(self::CID));
        $this->assertCount(1, $this->requests);
    }

    public function testSchemeAndHostAreComparedInLowerCase(): void
    {
        $url = 'HTTPS://CLAUDE.ai/oauth/claude-code-client-metadata';
        $store = $this->store($this->http([$this->document(['client_id' => $url])]));

        $this->assertNotNull($store->clientDocument($url));
        $this->assertCount(1, $this->requests);
        $this->assertNull($this->store($this->http([$this->document(['client_id' => $url])]), ['other.example'])->clientDocument($url), 'host still has to be listed');
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function brokenResponses(): iterable
    {
        yield 'kein JSON' => [new MockResponse('<html>no</html>')];
        yield 'JSON-Zahl' => [new MockResponse('42')];
        yield 'ohne redirect_uris' => [new MockResponse(json_encode(['client_id' => self::CID]))];
        yield 'redirect_uris kein Array' => [new MockResponse(json_encode(['client_id' => self::CID, 'redirect_uris' => 'http://localhost/callback']))];
        yield 'redirect_uris leer' => [new MockResponse(json_encode(['client_id' => self::CID, 'redirect_uris' => []]))];
        yield 'redirect_uris mit Zahl' => [new MockResponse(json_encode(['client_id' => self::CID, 'redirect_uris' => ['http://localhost/callback', 5]]))];
        yield 'über 64 KB' => [new MockResponse(json_encode(['client_id' => self::CID, 'redirect_uris' => ['http://localhost/callback'], 'pad' => str_repeat('x', 70000)]))];
        yield 'Weiterleitung' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://claude.ai/oauth/elsewhere']])];
        yield 'Status 404' => [new MockResponse('{}', ['http_code' => 404])];
        yield 'Status 500' => [new MockResponse('{}', ['http_code' => 500])];
        yield 'Zeitüberschreitung' => [new MockResponse('', ['error' => 'Idle timeout reached'])];
    }

    #[DataProvider('brokenResponses')]
    public function testBrokenOrHostileDocumentsAreRefusedAndNeverCached(MockResponse $response): void
    {
        $store = $this->store($this->http([$response, $this->document()]));

        $this->assertNull($store->clientDocument(self::CID));
        $this->assertCount(1, $this->requests, 'a redirect is not followed');

        // Ein Fehlschlag wird nie gemerkt: der nächste Aufruf fragt wieder und bekommt das gültige Dokument.
        $this->assertNotNull($store->clientDocument(self::CID));
        $this->assertCount(2, $this->requests);
    }

    public function testOnlyValidDocumentsAreCachedForAtMostOneHour(): void
    {
        $store = $this->store($this->http([$this->document()]));

        $this->assertNotNull($store->clientDocument(self::CID));
        $this->assertNotNull($store->clientDocument(self::CID));
        $this->assertCount(1, $this->requests, 'second call from the cache');

        $item = $this->cache->getItem('agent_bridge_cimd_'.hash('sha256', self::CID));
        $this->assertTrue($item->isHit());
        $remaining = $item->getMetadata()[ItemInterface::METADATA_EXPIRY] - microtime(true);
        $this->assertGreaterThan(3500, $remaining);
        $this->assertLessThanOrEqual(3600, $remaining);
    }

    // ---- Regel 4: Scopes ----

    public function testScopesAreMcpAndOfflineAccessAndTheResultIsAlwaysMcp(): void
    {
        $store = $this->store($this->http([$this->document()]));

        $this->assertSame('mcp', $store->getScopeEntityByIdentifier('mcp')?->getIdentifier());
        $this->assertSame('offline_access', $store->getScopeEntityByIdentifier('offline_access')?->getIdentifier());
        $this->assertNull($store->getScopeEntityByIdentifier('admin'));
        $this->assertNull($store->getScopeEntityByIdentifier(''));

        $client = new OAuthClient(self::CID, '', []);

        foreach ([['mcp', 'offline_access'], ['offline_access'], [], ['mcp']] as $requested) {
            $scopes = $store->finalizeScopes(array_map(static fn (string $s): OAuthId => new OAuthId($s), $requested), 'authorization_code', $client, 'grant');
            $this->assertSame(['mcp'], array_map(static fn ($s): string => $s->getIdentifier(), $scopes), json_encode($requested));
        }
    }

    // ---- Regel 3: Access-Token = abo_ + Kennung, nur SHA-256 gespeichert, altes Access nach Widerruf ungültig ----

    public function testAccessTokenIsAboPlusIdentifierAndTheDatabaseHoldsNoPlaintext(): void
    {
        $store = $this->store($this->http([]));
        $grant = $this->grant($store);
        [$bearer, $identifier] = $this->access($store, $grant);

        $this->assertMatchesRegularExpression('/^abo_[0-9a-f]{80}$/D', $bearer);
        $this->assertSame(OAuthAccessToken::PREFIX.$identifier, $bearer);
        $this->assertSame(hash('sha256', $identifier), $this->db->fetchOne('SELECT token_hash FROM tl_agent_bridge_oauth_token'));

        $dump = json_encode($this->db->fetchAllAssociative('SELECT * FROM tl_agent_bridge_oauth_token')).json_encode($this->db->fetchAllAssociative('SELECT * FROM tl_agent_bridge_oauth')).json_encode($this->db->fetchAllAssociative('SELECT * FROM tl_log'));
        $this->assertFalse(str_contains((string) $dump, $identifier), 'no plaintext token in the database');

        $this->assertSame(['id' => 'oauth:'.$grant, 'operator' => 'claude', 'scopes' => ['mcp']], $store->authenticateAccess($bearer, self::RESOURCE));

        // revokeAccessToken(<Kennung>) trifft die richtige Zeile (so macht league es beim Refresh): altes Access → null
        $store->revokeAccessToken($identifier);
        $this->assertNull($store->authenticateAccess($bearer, self::RESOURCE), 'old access token after refresh');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badBearers(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Präfix' => ['abo_'];
        yield 'zu kurz' => ['abo_'.'ab'];
        yield 'Großbuchstaben' => ['abo_'.'AB'];
        yield 'falsches Präfix' => ['abm_'];
        yield 'mit Zeilenumbruch' => ["\n"];
    }

    #[DataProvider('badBearers')]
    public function testMalformedAndUnknownAccessTokensFail(string $suffix): void
    {
        $store = $this->store($this->http([]));
        $this->grant($store);
        [$bearer] = $this->access($store, $this->db->fetchOne('SELECT grant_id FROM tl_agent_bridge_oauth'));

        $this->assertNull($store->authenticateAccess($suffix, self::RESOURCE));
        $this->assertNull($store->authenticateAccess(substr($bearer, 0, -1).('0' === $bearer[-1] ? '1' : '0'), self::RESOURCE), 'one digit off');
        $this->assertNull($store->authenticateAccess(strtoupper($bearer), self::RESOURCE));
        $this->assertNull($store->authenticateAccess($bearer."\n", self::RESOURCE));
        $this->assertNull($store->authenticateAccess($bearer, 'https://cms.example/other'), 'resource must match (audience)');
    }

    // ---- Regeln 5 bis 8 und 14: Grant bei jeder Verwendung prüfen, Einmalverwendung ----

    public function testAuthorizationCodeIsConsumedExactlyOnce(): void
    {
        $store = $this->store($this->http([]));
        $this->code($store, 'c1', $this->grant($store));

        $this->assertFalse($store->isAuthCodeRevoked('c1'), 'first use is fresh');
        $this->assertTrue($store->isAuthCodeRevoked('c1'), 'second use is refused');
        $this->assertTrue($store->isAuthCodeRevoked('unknown'));
    }

    public function testAReusedAuthorizationCodeRevokesTheWholeGrantAndIsLogged(): void
    {
        $store = $this->store($this->http([]));
        $grant = $this->grant($store);
        [$bearer] = $this->access($store, $grant);
        $this->code($store, 'c1', $grant);

        $this->assertFalse($store->isAuthCodeRevoked('c1'), 'first use is fresh');
        $this->assertNotNull($store->authenticateAccess($bearer, self::RESOURCE), 'the grant lives until a replay');

        $this->assertTrue($store->isAuthCodeRevoked('c1'), 'replay refused');
        $this->assertNull($store->validGrant($grant), 'the grant is revoked');
        $this->assertNull($store->authenticateAccess($bearer, self::RESOURCE), 'the access token of the grant is dead');
        $this->assertStringContainsString('revoked (authorization code reused)', (string) $this->db->fetchOne('SELECT text FROM tl_log'));

        // Gegenprobe: ein unbekannter Code widerruft keine fremde Freigabe.
        $other = $this->grant($store);
        $this->assertTrue($store->isAuthCodeRevoked('unknown'));
        $this->assertNotNull($store->validGrant($other));
    }

    public function testConsumeIsOneAtomicUpdateOnTheRowStillUnused(): void
    {
        $store = $this->store($this->http([]));
        $this->code($store, 'c1', $this->grant($store));
        $this->db->executeStatement("UPDATE tl_agent_bridge_oauth_token SET revoked = '1' WHERE kind = 'code'");

        // Ein Wettlauf-Verlierer sieht die Zeile schon verbraucht: kein zweiter Erfolg
        $this->assertTrue($store->isAuthCodeRevoked('c1'));
    }

    public function testAnAdminWhoLostTheRoleBetweenApprovalAndExchangeGetsNoToken(): void
    {
        $store = $this->store($this->http([]));
        $this->code($store, 'c1', $this->grant($store));
        $this->db->update('tl_user', ['admin' => ''], ['username' => 'agent']);

        $this->assertTrue($store->isAuthCodeRevoked('c1'), 'code refused although unused');
    }

    public function testADeletedAndRecreatedUserOfTheSameNameIsAnotherUser(): void
    {
        $store = $this->store($this->http([]));
        $grant = $this->grant($store);
        [$bearer] = $this->access($store, $grant);
        $this->assertNotNull($store->authenticateAccess($bearer, self::RESOURCE));

        $this->db->delete('tl_user', ['username' => 'agent']);
        $this->db->insert('tl_user', ['id' => 8, 'username' => 'agent', 'admin' => '1']);

        $this->assertNull($store->authenticateAccess($bearer, self::RESOURCE), 'same name, other user id');
        $this->assertNull($store->validGrant($grant));
    }

    public function testGrantIsCheckedAgainstClientHostOperatorUserExpiryAndRevocation(): void
    {
        $store = $this->store($this->http([]));
        $grant = $this->grant($store);
        [$bearer] = $this->access($store, $grant);
        $this->assertNotNull($store->validGrant($grant));

        // Regel 14: Client-Host weiter in client_hosts
        $other = $this->store($this->http([]), ['other.example']);
        $this->assertNull($other->validGrant($grant), 'client host no longer allowed');
        $this->assertNull($other->authenticateAccess($bearer, self::RESOURCE));

        // Etikett auf einen anderen Benutzer umgehängt oder entfernt
        $this->assertNull($this->store($this->http([]), ['claude.ai'], ['claude' => 'editor'])->validGrant($grant), 'label points to another user');
        $this->assertNull($this->store($this->http([]), ['claude.ai'], [])->validGrant($grant), 'label removed');

        // Benutzer deaktiviert
        $this->db->update('tl_user', ['disable' => '1'], ['username' => 'agent']);
        $this->assertNull($store->validGrant($grant), 'user disabled');
        $this->db->update('tl_user', ['disable' => ''], ['username' => 'agent']);
        $this->assertNotNull($store->validGrant($grant));

        // abgelaufen, widerrufen
        $this->db->update('tl_agent_bridge_oauth', ['expires' => time() - 1], ['grant_id' => $grant]);
        $this->assertNull($store->validGrant($grant), 'expired');
        $this->db->update('tl_agent_bridge_oauth', ['expires' => time() + 3600], ['grant_id' => $grant]);
        $store->revokeGrant($grant, 'test');
        $this->assertNull($store->validGrant($grant), 'revoked');
        $this->assertNull($store->authenticateAccess($bearer, self::RESOURCE));
        $this->assertNull($store->validGrant(str_repeat('0', 32)), 'unknown');
    }

    public function testAReusedRefreshTokenRevokesTheWholeGrantAndIsLogged(): void
    {
        $store = $this->store($this->http([]));
        $grant = $this->grant($store);
        [$bearer, $identifier] = $this->access($store, $grant);
        $refresh = $store->getNewRefreshToken();
        $refresh->setIdentifier('r1');
        $refresh->setExpiryDateTime(new \DateTimeImmutable('+30 days'));
        $refresh->setAccessToken($this->accessEntity($store, $grant, $identifier));
        $store->persistNewRefreshToken($refresh);
        $this->code($store, 'c1', $grant);

        $this->assertFalse($store->isRefreshTokenRevoked('r1'), 'first use is fresh');
        $this->assertNotNull($store->authenticateAccess($bearer, self::RESOURCE), 'the grant lives until a replay');

        $this->assertTrue($store->isRefreshTokenRevoked('r1'), 'replay refused');
        $this->assertNull($store->validGrant($grant), 'the grant is revoked');
        $this->assertNull($store->authenticateAccess($bearer, self::RESOURCE));
        $this->assertSame('0', (string) $this->db->fetchOne("SELECT COUNT(*) FROM tl_agent_bridge_oauth_token WHERE revoked = ''"), 'all tokens of the grant are revoked');
        $this->assertStringContainsString('revoked (refresh token reused)', (string) $this->db->fetchOne('SELECT text FROM tl_log'));
        $this->assertStringNotContainsString($identifier, (string) $this->db->fetchOne('SELECT text FROM tl_log'));
    }

    public function testAnUnknownAccessTokenCountsAsRevoked(): void
    {
        $store = $this->store($this->http([]));
        [, $identifier] = $this->access($store, $this->grant($store));

        $this->assertFalse($store->isAccessTokenRevoked($identifier));
        $this->assertTrue($store->isAccessTokenRevoked(bin2hex(random_bytes(40))), 'fail closed for an unknown token');
        $store->revokeAccessToken($identifier);
        $this->assertTrue($store->isAccessTokenRevoked($identifier));
    }

    public function testCleanupKeepsRefreshAndCodeRowsOfLiveGrantsSoThatAReplayStaysDetectable(): void
    {
        $store = $this->store($this->http([]));
        $live = $this->grant($store);
        $dead = $this->grant($store);
        $store->revokeGrant($dead, 'test');
        $old = time() - 3 * 86400;

        foreach ([['access', 'a1', $live], ['code', 'c1', $live], ['refresh', 'r1', $live], ['refresh', 'r2', $dead], ['refresh', 'r3', str_repeat('0', 32)]] as [$kind, $id, $grant]) {
            $this->db->insert('tl_agent_bridge_oauth_token', ['kind' => $kind, 'token_hash' => hash('sha256', $id), 'grant_id' => $grant, 'expires' => $old, 'revoked' => '1']);
        }

        $this->access($store, $live);

        $left = array_values(array_filter(['a1', 'c1', 'r1', 'r2', 'r3'], fn (string $id): bool => '1' === (string) $this->db->fetchOne('SELECT COUNT(*) FROM tl_agent_bridge_oauth_token WHERE token_hash = ?', [hash('sha256', $id)])));
        $this->assertSame(['c1', 'r1'], $left, 'only the code and refresh rows of the live grant are left');
    }

    // ---- grant_days, Liste, Widerruf ----

    public function testGrantDaysMustLieBetweenOneAndTheMaximum(): void
    {
        foreach ([0, -1, 1827] as $days) {
            try {
                $this->store($this->http([]), ['claude.ai'], ['claude' => 'agent'], $days)->createGrant(self::CID, 'x', 'claude', 7, 'agent', self::RESOURCE);
                $this->fail('grant_days '.$days.' must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('between 1 and 1826', $e->getMessage());
            }
        }

        $this->assertSame('0', (string) $this->db->fetchOne('SELECT COUNT(*) FROM tl_agent_bridge_oauth'));

        foreach ([1, 1826] as $days) {
            $id = $this->store($this->http([]), ['claude.ai'], ['claude' => 'agent'], $days)->createGrant(self::CID, 'x', 'claude', 7, 'agent', self::RESOURCE);
            $this->assertEqualsWithDelta(time() + $days * 86400, (int) $this->db->fetchOne('SELECT expires FROM tl_agent_bridge_oauth WHERE grant_id = ?', [$id]), 5);
        }
    }

    public function testListAndRevoke(): void
    {
        $store = $this->store($this->http([]));
        $grant = $this->grant($store);

        $this->assertTrue($store->grantExists($grant));
        $this->assertFalse($store->grantExists(str_repeat('f', 32)));

        $row = $store->listGrants()[0];
        $this->assertSame(['grant_id', 'client_host', 'client_name', 'operator', 'user', 'status', 'expires', 'last_used', 'created'], array_keys($row));
        $this->assertSame([$grant, 'claude.ai', 'claude', 'agent', 'active', null], [$row['grant_id'], $row['client_host'], $row['operator'], $row['user'], $row['status'], $row['last_used']]);

        $store->revokeGrant($grant, 'cli');
        $this->assertSame('revoked', $store->listGrants()[0]['status']);
        $this->assertStringContainsString('revoked (cli)', (string) $this->db->fetchOne('SELECT text FROM tl_log'));

        $this->db->update('tl_agent_bridge_oauth', ['revoked' => '', 'expires' => time() - 5], ['grant_id' => $grant]);
        $this->assertSame('expired', $store->listGrants()[0]['status']);
    }

    // ---- Hilfen ----

    /**
     * @param list<MockResponse> $responses
     */
    private function http(array $responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = $url;
            $this->options = $options;

            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        });
    }

    /**
     * @param array<string, mixed> $override
     */
    private function document(array $override = []): MockResponse
    {
        return new MockResponse(json_encode($override + [
            'client_id' => self::CID,
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
        ]), ['response_headers' => ['Content-Type: application/json']]);
    }

    /**
     * @param list<string>          $hosts
     * @param array<string, string> $operators
     */
    private function store(HttpClientInterface $http, array $hosts = ['claude.ai'], array $operators = ['claude' => 'agent'], int $days = 90, array $resolve = self::DNS): OAuthStore
    {
        $this->db->executeStatement('DELETE FROM tl_user WHERE username = ?', ['editor']);
        $this->db->insert('tl_user', ['id' => 9, 'username' => 'editor', 'admin' => '1']);

        return new OAuthStore($this->db, new TokenStore($this->db, $operators), new McpAudit($this->db), $http, $this->cache, $operators, $hosts, $days, $resolve);
    }

    private function grant(OAuthStore $store): string
    {
        return $store->createGrant(self::CID, 'claude', 'claude', 7, 'agent', self::RESOURCE);
    }

    /**
     * @return array{string, string} Bearer und league-Kennung
     */
    private function access(OAuthStore $store, string $grant): array
    {
        $identifier = bin2hex(random_bytes(40));
        $token = $this->accessEntity($store, $grant, $identifier);
        $token->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));
        $store->persistNewAccessToken($token);

        return [$token->toString(), $identifier];
    }

    private function accessEntity(OAuthStore $store, string $grant, string $identifier): OAuthAccessToken
    {
        $token = $store->getNewToken(new OAuthClient(self::CID, '', []), [new OAuthId('mcp')], $grant);
        $this->assertInstanceOf(OAuthAccessToken::class, $token);
        $token->setIdentifier($identifier);
        $token->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));

        return $token;
    }

    private function code(OAuthStore $store, string $id, string $grant): void
    {
        $code = $store->getNewAuthCode();
        $code->setIdentifier($id);
        $code->setExpiryDateTime(new \DateTimeImmutable('+5 minutes'));
        $code->setUserIdentifier($grant);
        $store->persistNewAuthCode($code);
    }
}
