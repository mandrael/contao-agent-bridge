<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\Process\Process;

/**
 * OAuth am MCP-Endpunkt gegen die laufende Instanz (15 Regeln): Browser-Ablauf mit Cookie-Sitzung
 * (Login-Weiterleitung, Freigabeseite, CSRF), Token-Endpunkt, MCP-Aufrufe mit abo_-Token. Der Test schaltet OAuth selbst ein:
 * er ergänzt config/config.yaml der Instanz (Schalter, Issuer, fünf Test-Operatoren), leert den Cache und stellt am Ende die
 * Sicherung wieder her (tearDownAfterClass; eine Sicherung config.yaml.bak-oauthtest bleibt nur nach einem harten Abbruch
 * liegen und wird beim nächsten Lauf zuerst zurückgespielt). Testbenutzer oauth-* sind Kopien des Benutzers agent (gleiches
 * Passwort aus .acli-users, nie ausgegeben) und werden am Ende gelöscht. Der CIMD-Abruf von claude.ai braucht Netz im Container.
 * Schreibtests nie parallel zu anderen Läufen auf derselben Instanz.
 */
class OAuthTest extends IntegrationTestCase
{
    private const CID = 'https://claude.ai/oauth/claude-code-client-metadata';

    private const BASE = 'files/acli-test';

    /** Jedes invalid_grant am Token-Endpunkt: derselbe Text, kein hint */
    private const INVALID_GRANT = [
        'error' => 'invalid_grant',
        'error_description' => 'The provided authorization grant (e.g., authorization code, resource owner credentials) or refresh token is invalid, expired, revoked, does not match the redirection URI used in the authorization request, or was issued to another client.',
    ];

    /** Operator-Etikett => Testbenutzer (Sprache, Administrator) */
    private const USERS = [
        'it-oauth-a' => ['oauth-a', 'en', true],
        'it-oauth-b' => ['oauth-b', 'en', true],
        'it-oauth-c' => ['oauth-c', 'en', true],
        'it-oauth-ed' => ['oauth-ed', 'en', false],
        'it-oauth-de' => ['oauth-de', 'de', true],
        'it-oauth-2fa' => ['oauth-2fa', 'en', true],
    ];

    private static string|null $original = null;

    private static bool $on = false;

    /** framework.trusted_proxies, das configure() zusätzlich schreibt (null: keine Einstellung) */
    private static string|null $proxies = null;

    private static bool $prepared = false;

    private static string $password = '';

    private HttpClientInterface|null $client = null;

    /** @var list<int> */
    private array $keyIds = [];

    /** @var list<string> */
    private array $folders = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::$prepared) {
            $this->prepare();
            self::$prepared = true;
        }
    }

    protected function tearDown(): void
    {
        if (!self::$prepared) {
            return;
        }

        try {
            foreach (array_reverse($this->folders) as $folder) {
                [$key] = $this->newKey();
                $this->post($this->tool('file_delete', ['file' => $folder, 'recursive' => true]), $key);
                $like = addcslashes($folder, '%_\\').'/%';
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid IN (SELECT id FROM tl_files WHERE path = '$folder' OR path LIKE '$like')");
                $this->sql("DELETE FROM tl_files WHERE path = '$folder' OR path LIKE '$like'");
            }
        } finally {
            if ([] !== $this->keyIds) {
                $this->sql('DELETE FROM tl_agent_bridge_token WHERE id IN ('.implode(',', $this->keyIds).')');
            }
        }

        if ([] !== $this->folders) {
            $this->assertSame(['.public', 'g'], array_values(array_filter(explode("\n", $this->exec(['ddev', 'exec', 'ls -A '.self::BASE], null, $exit)))));
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (null === self::$original) {
            return;
        }

        $dir = (string) getenv('ACLI_DDEV');
        $file = $dir.'/config/config.yaml';
        $changed = self::$on || null !== self::$proxies || file_get_contents($file) !== self::$original;

        file_put_contents($file, self::$original);
        self::ddev($dir, ['mysql', '-e', "DELETE FROM tl_agent_bridge_oauth_token WHERE grant_id IN (SELECT grant_id FROM tl_agent_bridge_oauth WHERE operator LIKE 'it-oauth-%'); DELETE FROM tl_agent_bridge_oauth WHERE operator LIKE 'it-oauth-%'; DELETE FROM tl_user WHERE username LIKE 'oauth-%'"]);

        if ($changed) {
            self::ddev($dir, ['exec', 'contao-console cache:clear']);
        }

        @unlink($file.'.bak-oauthtest');
        self::$original = null;
        self::$on = false;
        self::$proxies = null;
        self::$prepared = false;
    }

    // ---- Schalter aus (Plan: neue Routen 404, Schlüssel unverändert) ----

    public function testSwitchOffMakesTheNewRoutesNotFoundAndTheKeysKeepWorking(): void
    {
        $this->configure(false);

        foreach (['/.well-known/oauth-protected-resource/_agent-bridge/mcp', '/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server'] as $path) {
            $this->assertSame(404, $this->request(new \ArrayObject(), 'GET', $path)[0], $path);
        }

        $this->assertSame(404, $this->request(new \ArrayObject(), 'POST', '/_agent-bridge/oauth/token', ['grant_type' => 'authorization_code'])[0]);

        $jar = new \ArrayObject();
        $this->loginPlain($jar, 'oauth-a');
        $this->assertSame(404, $this->request($jar, 'GET', '/contao/agent-bridge/oauth/authorize?'.http_build_query(['response_type' => 'code']))[0], 'authorization route');

        [$key] = $this->newKey();
        $this->assertSame(200, $this->post($this->modern('tools/list'), $key)[0]);
        [$status, $headers] = $this->post($this->modern('tools/list'), null);
        $this->assertSame([401, 'Bearer'], [$status, $headers['www-authenticate'][0] ?? null], 'OAuth off: plain Bearer challenge');
    }

    public function testMetadataAndTheChallengeWithOAuthOn(): void
    {
        $this->configure(true);
        $base = $this->base();

        foreach (['/.well-known/oauth-protected-resource/_agent-bridge/mcp', '/.well-known/oauth-protected-resource'] as $path) {
            [$status, $headers, $body] = $this->request(new \ArrayObject(['PHPSESSID' => 'abc']), 'GET', $path);
            $this->assertSame(200, $status, $path);
            $this->assertSame(['resource' => $base.'/_agent-bridge/mcp', 'authorization_servers' => [$base], 'scopes_supported' => ['mcp'], 'bearer_methods_supported' => ['header']], json_decode($body, true));
            $this->assertArrayNotHasKey('set-cookie', $headers);
            $this->assertStringContainsString('no-store', $headers['cache-control'][0] ?? '');
        }

        [$status, $headers, $body] = $this->request(new \ArrayObject(['PHPSESSID' => 'abc']), 'GET', '/.well-known/oauth-authorization-server');
        $this->assertSame(200, $status);
        $this->assertSame([
            'issuer' => $base,
            'authorization_endpoint' => $base.'/contao/agent-bridge/oauth/authorize',
            'token_endpoint' => $base.'/_agent-bridge/oauth/token',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'scopes_supported' => ['mcp', 'offline_access'],
            'authorization_response_iss_parameter_supported' => true,
        ], json_decode($body, true));
        $this->assertArrayNotHasKey('set-cookie', $headers);

        $challenge = 'Bearer resource_metadata="'.$base.'/.well-known/oauth-protected-resource/_agent-bridge/mcp", scope="mcp"';
        $this->assertSame([401, $challenge], $this->challenge(null));
        $this->assertSame([401, $challenge.', error="invalid_token"'], $this->challenge('abo_'.str_repeat('0', 80)));
        $this->assertSame([401, $challenge.', error="invalid_token"'], $this->challenge('abm_'.str_repeat('A', 43)));
    }

    // ---- Freigabeseite: Login-Weiterleitung, Sprache, CSRF, Ablehnen/Erlauben ----

    public function testLoginRedirectReturnsWithTheFullQueryAndTheApprovalPageIsHardened(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();
        [$query] = $this->authQuery();
        $start = '/contao/agent-bridge/oauth/authorize?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        [$status, $headers] = $this->request($jar, 'GET', $start);
        $login = $headers['location'][0] ?? '';
        $this->assertSame(302, $status);
        $this->assertSame('/contao/login', parse_url($login, PHP_URL_PATH), 'not signed in: redirect to the backend login');
        parse_str((string) parse_url($login, PHP_URL_QUERY), $loginQuery);
        $this->assertArrayHasKey('_hash', $loginQuery, 'signed redirect');
        parse_str((string) parse_url($loginQuery['redirect'], PHP_URL_QUERY), $carried);
        $this->assertEquals($query, $carried, 'the login carries the full query');

        [$status, $headers, $page] = $this->approvalPage($jar, 'oauth-a', $query);
        $this->assertSame(200, $status);
        $this->assertSame('DENY', $headers['x-frame-options'][0] ?? '');
        $this->assertStringContainsString("frame-ancestors 'none'", $headers['content-security-policy'][0] ?? '');
        $this->assertStringContainsString('no-store', $headers['cache-control'][0] ?? '');

        foreach (['<strong>claude.ai</strong>', '<strong>localhost</strong>', '<strong>oauth-a</strong>', 'Connect an AI client to this Contao installation?', 'Any program on this computer can pretend to be Claude Code.', 'Only allow this if you have just started the connection in Claude yourself.'] as $text) {
            $this->assertTrue(str_contains($page, $text), 'page shows: '.$text);
        }

        $this->assertTrue(str_contains($page, '<option value="it-oauth-a">'), 'operator choice');
        $this->assertSame(0, (int) $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth WHERE username = 'oauth-a'"), 'showing the page grants nothing');
    }

    public function testTheApprovalPageFollowsTheBackendLanguageOfTheUser(): void
    {
        $this->configure(true);
        [$query] = $this->authQuery();
        [, , $de] = $this->approvalPage(new \ArrayObject(), 'oauth-de', $query);

        foreach (['<html lang="de">', 'Einen KI-Client mit dieser Contao-Installation verbinden?', 'Angemeldet als', 'Jedes Programm auf diesem Computer kann sich als Claude Code ausgeben.', '>Erlauben<', '>Ablehnen<'] as $text) {
            $this->assertTrue(str_contains($de, $text), 'German page shows: '.$text);
        }

        $this->assertFalse(str_contains($de, 'Connect an AI client'));

        // Fehlerseiten ebenfalls: Client nicht erlaubt
        $jar = new \ArrayObject();
        [$bad] = $this->authQuery(override: ['client_id' => 'https://evil.example/oauth/x']);
        [$status, , $error] = $this->approvalPage($jar, 'oauth-de', $bad);
        $this->assertSame(400, $status);
        $this->assertTrue(str_contains($error, 'Der Client ist nicht erlaubt oder sein Metadaten-Dokument ließ sich nicht laden.'));

        [$status, , $error] = $this->approvalPage(new \ArrayObject(), 'oauth-a', $bad);
        $this->assertSame(400, $status);
        $this->assertTrue(str_contains($error, 'The client is not allowed or its metadata document could not be loaded.'));
    }

    public function testPrecheckErrorsAreShownAndNeverRedirect(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();

        foreach ([
            'plain' => ['code_challenge_method' => 'plain'],
            'no challenge' => ['code_challenge' => null],
            'foreign resource' => ['resource' => 'https://evil.example/mcp'],
            'IP literal client' => ['client_id' => 'https://127.0.0.1/x'],
            'foreign redirect path' => ['redirect_uri' => 'http://localhost:3118/evil'],
            'foreign https redirect' => ['redirect_uri' => 'https://evil.example/callback'],
            'client id longer than the column' => ['client_id' => 'https://claude.ai/oauth/'.str_repeat('a', 240)],
            'response_type token' => ['response_type' => 'token'],
        ] as $name => $override) {
            [$query] = $this->authQuery(override: $override);
            [$status, $headers, $page] = $this->approvalPage($jar, 'oauth-a', $query);

            $this->assertSame(400, $status, $name);
            $this->assertArrayNotHasKey('location', $headers, $name);
            $this->assertTrue(str_contains($page, 'id="oauth-error"'), $name);
        }

        // Scope-Varianten kommen bis zur Freigabeseite
        foreach (['offline_access', null, 'mcp'] as $scope) {
            [$query] = $this->authQuery(override: ['scope' => $scope]);
            $this->assertSame(200, $this->approvalPage($jar, 'oauth-a', $query)[0], (string) $scope);
        }
    }

    public function testCsrfProtectionRefusesPostsWithoutOrWithAWrongRequestToken(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();
        [$query] = $this->authQuery();
        [, , $page] = $this->approvalPage($jar, 'oauth-a', $query);
        [$token, $action] = $this->form($page);

        $this->assertSame(400, $this->request($jar, 'POST', $action, ['decision' => 'allow', 'operator' => 'it-oauth-a'])[0], 'no token');
        $this->assertSame(400, $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => 'x', 'decision' => 'allow', 'operator' => 'it-oauth-a'])[0], 'wrong token');

        [$status, , $body] = $this->request($jar, 'POST', $action, ['decision' => 'allow', 'operator' => 'it-oauth-a'], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(400, $status, 'Ajax without token');
        $this->assertTrue(str_contains($body, 'Invalid request token.'), 'Ajax: the own check answers');

        [$status, , $body] = $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => 'x', 'decision' => 'allow', 'operator' => 'it-oauth-a'], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(400, $status, 'Ajax with a wrong token');

        $this->assertSame(0, (int) $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth WHERE username = 'oauth-a'"), 'no grant');
        $this->assertNotSame('', $token);
    }

    public function testDenyAndAllowCarryStateAndIssAndWriteTheGrant(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();
        [$query, , $state] = $this->authQuery(4001);
        [, , $page] = $this->approvalPage($jar, 'oauth-a', $query);
        [$token, $action] = $this->form($page);

        [$status, $headers] = $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => $token, 'decision' => 'deny', 'operator' => 'it-oauth-a']);
        $location = $headers['location'][0] ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame(302, $status);
        $this->assertSame('localhost:4001', parse_url($location, PHP_URL_HOST).':'.parse_url($location, PHP_URL_PORT));
        $this->assertSame(['error' => 'access_denied', 'state' => $state, 'iss' => $this->base()], $params);
        $this->assertSame(0, (int) $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth WHERE username = 'oauth-a'"), 'deny writes no grant');

        $before = (int) $this->sqlValue("SELECT COALESCE(MAX(id), 0) FROM tl_log WHERE func = 'MCP'");
        [$code, $params] = $this->allow($jar, 'oauth-a', 'it-oauth-a', 4002, $state);
        $this->assertNotSame('', $code);
        $this->assertSame([$state, $this->base()], [$params['state'], $params['iss']]);

        $row = $this->sql("SELECT grant_id, client_id, operator, username, user_id, scopes, resource, revoked FROM tl_agent_bridge_oauth WHERE username = 'oauth-a'");
        $this->assertCount(1, $row);
        [$grantId, $client, $operator, $username, $userId, $scopes, $resource, $revoked] = $row[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $grantId);
        $this->assertSame([self::CID, 'it-oauth-a', 'oauth-a', 'mcp', $this->base().'/_agent-bridge/mcp', ''], [$client, $operator, $username, $scopes, $resource, $revoked]);
        $this->assertSame($this->sqlValue("SELECT id FROM tl_user WHERE username = 'oauth-a'"), $userId, 'bound to the user id');

        $log = (string) $this->sqlValue("SELECT text FROM tl_log WHERE func = 'MCP' AND id > $before ORDER BY id DESC LIMIT 1");
        $this->assertSame("contao-agent-bridge MCP: oauth grant $grantId for user oauth-a, operator it-oauth-a, client claude.ai", $log);
    }

    public function testNonAdminsAndImpersonationGetNoApprovalAndNoRedirect(): void
    {
        $this->configure(true);
        [$query] = $this->authQuery();

        [$status, $headers, $page] = $this->approvalPage(new \ArrayObject(), 'oauth-ed', $query);
        $this->assertSame(403, $status, 'not an administrator');
        $this->assertArrayNotHasKey('location', $headers);
        $this->assertTrue(str_contains($page, 'Only administrators may connect, and not while switched to another user.'));
        $this->assertFalse(str_contains($page, 'name="decision"'));

        // „Benutzer wechseln“: ein Administrator wird zu einem anderen Administrator
        $jar = new \ArrayObject();
        $url = '/contao/agent-bridge/oauth/authorize?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $this->assertSame(200, $this->approvalPage($jar, 'oauth-a', $query)[0], 'before the switch');

        [$status] = $this->request($jar, 'GET', '/contao?do=user&_switch_user=oauth-b');
        $this->assertContains($status, [302, 303], 'switch to another administrator');
        [$status, $headers, $page] = $this->request($jar, 'GET', $url);
        $this->assertSame(403, $status, 'impersonation: no approval');
        $this->assertArrayNotHasKey('location', $headers);
        $this->assertTrue(str_contains($page, 'Only administrators may connect, and not while switched to another user.'));
        $this->assertFalse(str_contains($page, 'name="decision"'));

        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth WHERE username IN ('oauth-ed', 'oauth-b')"), 'no grant');
    }

    // ---- Code, Token, MCP ----

    public function testCodeToTokenToToolsWithGrantInTheLogAndNoPlaintextInTheDatabase(): void
    {
        $this->configure(true);
        $before = (int) $this->sqlValue("SELECT COALESCE(MAX(id), 0) FROM tl_log WHERE func = 'MCP'");
        $session = $this->grantAndTokens('oauth-a', 'it-oauth-a');
        $grant = $session['grant'];
        $access = $session['access'];

        $this->assertSame([200, 'Bearer', 3600], [$session['status'], $session['json']['token_type'], $session['json']['expires_in']]);
        $this->assertMatchesRegularExpression('/^abo_[0-9a-f]{80}$/D', $access);
        $this->assertArrayNotHasKey('set-cookie', $session['headers'], 'token endpoint sets no cookie');
        $this->assertStringContainsString('no-store', $session['headers']['cache-control'][0] ?? '');

        // tools/list, ein Lese- und ein Schreibaufruf mit dem Access-Token
        $list = json_decode($this->post($this->modern('tools/list'), $access)[2], true)['result']['tools'];
        $this->assertContains('record_update', array_column($list, 'name'));

        $read = $this->callTool($access, 'describe', ['table' => 'tl_content', 'type' => 'text']);
        [, $cli] = $this->console(['agent:describe', 'tl_content', '--type=text', '--operator=it-oauth-a']);
        $this->assertFalse($read['isError']);
        $this->assertEquals($cli, $read['structuredContent']);

        $folder = $this->folders[] = self::BASE.'/acli-oauth-'.bin2hex(random_bytes(3));
        $write = $this->callTool($access, 'file_mkdir', ['path' => $folder]);
        $this->assertFalse($write['isError'], json_encode($write));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$folder'"), 'the write is in the database');
        $this->exec(['ddev', 'exec', 'test -d '.escapeshellarg($folder)], null, $exit);
        $this->assertSame(0, $exit, 'and on the disk');

        // tl_log: Operator, Grant-Kennung, nie das Token
        $lines = array_column($this->sql("SELECT text FROM tl_log WHERE func = 'MCP' AND id > $before AND text LIKE '%tool=%' ORDER BY id"), 0);
        $this->assertCount(2, $lines);
        $this->assertMatchesRegularExpression('/^contao-agent-bridge MCP: operator=it-oauth-a via=oauth grant='.$grant.' tool=describe exit=0 duration=\d+ms$/', $lines[0]);
        $this->assertMatchesRegularExpression('/^contao-agent-bridge MCP: operator=it-oauth-a via=oauth grant='.$grant.' tool=file_mkdir exit=0 duration=\d+ms$/', $lines[1]);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_log WHERE func = 'MCP' AND id > $before AND browser = 'contao-agent-bridge/it-oauth-a' AND text LIKE '%tool=file_mkdir%'"));

        // Datenbank: nur SHA-256 der Kennung, kein Klartext von Access-Token, Refresh-Token und Code
        $identifier = substr($access, 4);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth_token WHERE kind = 'access' AND token_hash = '".hash('sha256', $identifier)."'"));
        $dump = json_encode([
            $this->sql('SELECT * FROM tl_agent_bridge_oauth_token'),
            $this->sql('SELECT * FROM tl_agent_bridge_oauth'),
            $this->sql("SELECT text, browser, uri FROM tl_log WHERE func = 'MCP'"),
        ]);
        $this->assertFalse(str_contains((string) $dump, $identifier), 'no access token in the database');
        $this->assertFalse(str_contains((string) $dump, substr($session['json']['refresh_token'], 0, 60)), 'no refresh token in the database');
        $this->assertFalse(str_contains((string) $dump, substr($session['code'], 0, 60)), 'no code in the database');
    }

    public function testACodeWorksOnceAndParallelExchangesYieldExactlyOne(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();
        $client = $this->client();

        [$code, $verifier, $query] = $this->codeFor($jar, 'oauth-a', 'it-oauth-a');
        [$status, , $first] = $this->exchange($code, $verifier, $query);
        $this->assertSame(200, $status);
        $this->assertSame(200, $this->post($this->modern('tools/list'), $first['access_token'])[0], 'access token until the replay');
        [$status, , $json] = $this->exchange($code, $verifier, $query);
        $this->assertSame([400, self::INVALID_GRANT], [$status, $json], 'second use');
        $this->assertSame(401, $this->post($this->modern('tools/list'), $first['access_token'])[0], 'the replay revoked the grant');

        [$code, $verifier, $query] = $this->codeFor($jar, 'oauth-a', 'it-oauth-a');
        $responses = [];

        for ($i = 0; $i < 4; ++$i) {
            $responses[] = $client->request('POST', $this->base().'/_agent-bridge/oauth/token', ['body' => $this->exchangeFields($code, $verifier, $query)]);
        }

        $statuses = array_map(static fn ($r): int => $r->getStatusCode(), $responses);
        sort($statuses);
        $this->assertSame([200, 400, 400, 400], $statuses, 'four parallel exchanges, exactly one succeeds');

        // Die Verlierer haben den Code wiedereingelöst: auch das Token des Gewinners ist ungültig.
        foreach ($responses as $response) {
            if (200 === $response->getStatusCode()) {
                $this->assertSame(401, $this->post($this->modern('tools/list'), $response->toArray(false)['access_token'])[0], 'the replay revoked the grant of the winner too');
            }
        }
    }

    public function testRefreshRotatesAndAReplayRevokesTheGrant(): void
    {
        $this->configure(true);
        $first = $this->grantAndTokens('oauth-a', 'it-oauth-a');
        $grant = $first['grant'];
        $refresh = $first['json']['refresh_token'];
        $fields = ['grant_type' => 'refresh_token', 'client_id' => self::CID, 'resource' => $this->base().'/_agent-bridge/mcp'];

        [$status, , $second] = $this->tokenPost($fields + ['refresh_token' => $refresh, 'scope' => 'mcp offline_access']);
        $this->assertSame(200, $status, 'refresh with scope mcp offline_access');
        // assertTrue statt assertNotSame: eine Fehlermeldung enthielte die Tokens
        $this->assertTrue($first['access'] !== $second['access_token'] && $refresh !== $second['refresh_token'], 'both tokens rotate');
        $this->assertSame(401, $this->post($this->modern('tools/list'), $first['access'])[0], 'old access token');
        $this->assertSame(200, $this->post($this->modern('tools/list'), $second['access_token'])[0], 'new access token');

        [$status, , $json] = $this->tokenPost($fields + ['refresh_token' => $refresh]);
        $this->assertSame([400, self::INVALID_GRANT], [$status, $json], 'replay of the old refresh token');
        $this->assertSame(401, $this->post($this->modern('tools/list'), $second['access_token'])[0], 'the replay revoked the grant');
        $this->assertSame(self::INVALID_GRANT, $this->tokenPost($fields + ['refresh_token' => $second['refresh_token']])[2], 'new refresh token too');
        $this->assertSame('1', $this->sqlValue("SELECT revoked FROM tl_agent_bridge_oauth WHERE grant_id = '$grant'"));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_log WHERE func = 'MCP' AND text LIKE '%grant $grant revoked (refresh token reused)%'"));
    }

    public function testAnExchangeThatDoesNotMatchTheCodeIsInvalidGrant(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();
        $verifierShape = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        foreach ([
            'wrong verifier' => ['code_verifier' => $verifierShape],
            'missing verifier' => ['code_verifier' => null],
            'other loopback port' => ['redirect_uri' => 'http://localhost:4000/callback'],
        ] as $name => $override) {
            [$code, $verifier, $query] = $this->codeFor($jar, 'oauth-a', 'it-oauth-a');
            [$status, , $json] = $this->exchange($code, $verifier, $query, $override);
            $this->assertSame([400, self::INVALID_GRANT], [$status, $json], $name.' (complete JSON: no hint, one text)');
            $this->assertSame(self::INVALID_GRANT, $this->exchange($code, $verifier, $query)[2], $name.': the code is burnt');
        }

        // Fremder oder nicht erlaubter Client, fremde Resource, JSON: abgewiesen, der Code bleibt unberührt
        [$code, $verifier, $query] = $this->codeFor($jar, 'oauth-a', 'it-oauth-a');

        foreach ([
            'client id on another path (no document)' => [401, 'invalid_client', ['client_id' => 'https://claude.ai/oauth/gibt-es-nicht-'.bin2hex(random_bytes(3))]],
            'client id 127.0.0.1' => [401, 'invalid_client', ['client_id' => 'https://127.0.0.1/x']],
            'foreign resource' => [400, 'invalid_target', ['resource' => 'https://evil.example/_agent-bridge/mcp']],
        ] as $name => [$expectedStatus, $expectedError, $override]) {
            [$status, , $json] = $this->exchange($code, $verifier, $query, $override);
            $this->assertSame([$expectedStatus, $expectedError], [$status, $json['error']], $name);
        }

        [$status, , $json] = $this->tokenPost($this->exchangeFields($code, $verifier, $query), true);
        $this->assertSame([400, 'invalid_request'], [$status, $json['error']], 'JSON body');

        $this->assertSame(200, $this->exchange($code, $verifier, $query)[0], 'the code still works after the refused requests');
    }

    public function testAdminRoleRemovedBetweenApprovalAndExchangeGivesNoToken(): void
    {
        $this->configure(true);
        [$code, $verifier, $query] = $this->codeFor(new \ArrayObject(), 'oauth-b', 'it-oauth-b');
        $grant = (string) $this->sqlValue("SELECT grant_id FROM tl_agent_bridge_oauth WHERE username = 'oauth-b' ORDER BY id DESC LIMIT 1");

        $this->sql("UPDATE tl_user SET admin = 0 WHERE username = 'oauth-b'");

        try {
            [$status, , $json] = $this->exchange($code, $verifier, $query);
            $this->assertSame([400, self::INVALID_GRANT], [$status, $json]);
        } finally {
            $this->sql("UPDATE tl_user SET admin = 1 WHERE username = 'oauth-b'");
        }

        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth_token WHERE grant_id = '$grant' AND kind IN ('access', 'refresh')"), 'no token was issued');
        $this->assertSame('invalid_grant', $this->exchange($code, $verifier, $query)[2]['error'], 'the code is burnt even after the role is back');
    }

    public function testADeletedAndRecreatedUserOfTheSameNameIsAnotherUser(): void
    {
        $this->configure(true);
        $session = $this->grantAndTokens('oauth-c', 'it-oauth-c');
        $this->assertSame(200, $this->post($this->modern('tools/list'), $session['access'])[0]);

        $oldId = $this->sqlValue("SELECT id FROM tl_user WHERE username = 'oauth-c'");
        $this->sql("DELETE FROM tl_user WHERE username = 'oauth-c'");
        $this->assertSame(401, $this->post($this->modern('tools/list'), $session['access'])[0], 'user deleted');

        $this->createUsers(['it-oauth-c' => self::USERS['it-oauth-c']], 100);
        $this->assertNotSame($oldId, $this->sqlValue("SELECT id FROM tl_user WHERE username = 'oauth-c'"));
        $this->assertSame(401, $this->post($this->modern('tools/list'), $session['access'])[0], 'same name, new user id');
        $this->assertSame('invalid_grant', $this->tokenPost(['grant_type' => 'refresh_token', 'refresh_token' => $session['json']['refresh_token'], 'client_id' => self::CID])[2]['error'], 'refresh as well');
    }

    public function testAccessWithoutTheMcpScopeIs403(): void
    {
        $this->configure(true);
        $session = $this->grantAndTokens('oauth-a', 'it-oauth-a');

        $this->sql("UPDATE tl_agent_bridge_oauth SET scopes = 'offline_access' WHERE grant_id = '".$session['grant']."'");
        [$status, $headers, $body] = $this->post($this->modern('tools/list'), $session['access']);
        $this->assertSame([403, 'insufficient_scope'], [$status, json_decode($body, true)['error'] ?? null]);
        $this->assertStringContainsString('error="insufficient_scope"', $headers['www-authenticate'][0] ?? '');

        $this->sql("UPDATE tl_agent_bridge_oauth SET scopes = 'mcp' WHERE grant_id = '".$session['grant']."'");
        $this->assertSame(200, $this->post($this->modern('tools/list'), $session['access'])[0]);
    }

    public function testTheRevokeCommandEndsAccessAndRefreshAndTheKeyStaysValid(): void
    {
        $this->configure(true);
        $session = $this->grantAndTokens('oauth-a', 'it-oauth-a');
        $grant = $session['grant'];
        [$key] = $this->newKey();

        $this->assertSame(200, $this->post($this->modern('tools/list'), $session['access'])[0]);
        $this->assertSame(200, $this->post($this->modern('tools/list'), $key)[0], 'the bearer key is valid in parallel');

        [$exit, $json] = $this->console(['agent:mcp:oauth', 'list']);
        $mine = array_values(array_filter($json['grants'], static fn (array $g): bool => $g['grant_id'] === $grant))[0];
        $this->assertSame(0, $exit);
        $this->assertSame(['it-oauth-a', 'oauth-a', 'claude.ai', 'active'], [$mine['operator'], $mine['user'], $mine['client_host'], $mine['status']]);
        $this->assertNotNull($mine['last_used']);
        $this->assertFalse(str_contains(json_encode($json), substr($session['access'], 4)), 'the list shows no token');

        foreach ([[['agent:mcp:oauth', 'revoke'], 'invalid_input'], [['agent:mcp:oauth', 'revoke', '12'], 'invalid_input'], [['agent:mcp:oauth', 'revoke', str_repeat('a', 32)], 'not_found'], [['agent:mcp:oauth', 'frobnicate'], 'invalid_input']] as [$args, $code]) {
            [$exit, $json] = $this->console($args);
            $this->assertSame([2, $code], [$exit, $json['code'] ?? null], implode(' ', $args));
        }

        [$exit, $json] = $this->console(['agent:mcp:oauth', 'revoke', $grant]);
        $this->assertSame([0, $grant], [$exit, $json['revoked']]);
        $this->assertSame(401, $this->post($this->modern('tools/list'), $session['access'])[0], 'access token after revoke');
        $this->assertSame('invalid_grant', $this->tokenPost(['grant_type' => 'refresh_token', 'refresh_token' => $session['json']['refresh_token'], 'client_id' => self::CID])[2]['error'], 'refresh token after revoke');
        $this->assertSame(200, $this->post($this->modern('tools/list'), $key)[0], 'the bearer key stays valid');

        $mine = array_values(array_filter($this->console(['agent:mcp:oauth', 'list'])[1]['grants'], static fn (array $g): bool => $g['grant_id'] === $grant))[0];
        $this->assertSame('revoked', $mine['status']);

        // Der Befehl ist kein MCP-Werkzeug
        $names = array_column(json_decode($this->post($this->modern('tools/list'), $key)[2], true)['result']['tools'], 'name');
        $this->assertNotContains('mcp_oauth', $names);
    }

    public function testFailuresAtTheTokenEndpointAreLimitedPerIp(): void
    {
        $this->configure(true);
        $this->clearRateLimits();
        $this->ensureClient();

        try {
            $statuses = [];

            for ($i = 0; $i < 22; ++$i) {
                [$status, $headers] = $this->tokenPost(['grant_type' => 'authorization_code', 'code' => 'x', 'client_id' => self::CID]);
                $statuses[] = $status;
                $this->assertArrayNotHasKey('set-cookie', $headers);
            }

            $this->assertSame(400, $statuses[0]);
            $this->assertContains(429, $statuses, 'the IP is blocked after the failures');
            [$status, $headers, $json] = $this->tokenPost(['grant_type' => 'authorization_code', 'code' => 'x', 'client_id' => self::CID]);
            $this->assertSame([429, 'too_many_requests'], [$status, $json['error']]);
            $this->assertArrayHasKey('retry-after', $headers);
        } finally {
            $this->clearRateLimits();
        }

        // 400 statt 429: nach dem Leeren des Caches ist die Sperre weg (und das CIMD wird neu geladen)
        $this->ensureClient();
    }

    /**
     * Wie am MCP-Endpunkt (McpTest::testForwardedForCountsPerClientBehindATrustedProxy): Anfragen aus dem Web-Container, Peer
     * 127.0.0.1 (IntegrationTestCase::requestsInside). Steht 127.0.0.1 in framework.trusted_proxies, zählt der Token-Endpunkt je
     * X-Forwarded-For; bei fremder Adresse in der Liste zählt der Peer und ein erfundenes X-Forwarded-For hilft nicht.
     */
    #[DataProvider('proxyLists')]
    public function testFailuresAtTheTokenEndpointCountPerForwardedClientOnlyBehindATrustedProxy(string $proxies, bool $trusted): void
    {
        $this->configure(true, $proxies);
        $this->clearRateLimits();
        $this->ensureClient();

        try {
            $statuses = $this->tokenInside('203.0.113.10', 22);
            $this->assertSame([20, 2], [\count(array_keys($statuses, 400, true)), \count(array_keys($statuses, 429, true))], json_encode($statuses));
            $this->assertSame(429, $this->tokenInside('203.0.113.10')[0], 'the counted client is blocked');
            $this->assertSame($trusted ? 400 : 429, $this->tokenInside('203.0.113.20')[0], $trusted ? 'another forwarded client has its own counter' : 'a made-up X-Forwarded-For gives no fresh counter');
        } finally {
            $this->clearRateLimits();
        }

        $this->ensureClient();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function proxyLists(): iterable
    {
        yield 'peer trusted' => ['127.0.0.1', true];
        yield 'other address in the list' => ['10.255.255.254', false];
    }

    /**
     * @return list<int>
     */
    private function tokenInside(string $forwardedFor, int $times = 1): array
    {
        return $this->requestsInside('https', '/_agent-bridge/oauth/token', ['X-Forwarded-For: '.$forwardedFor], 'grant_type=authorization_code&code=x&client_id='.rawurlencode(self::CID), null, $times);
    }

    public function testStateComesBackUnchangedOnEveryPathAndLeagueErrorsCarryIss(): void
    {
        $this->configure(true);
        $jar = new \ArrayObject();
        $state = 'st-'.bin2hex(random_bytes(5)).' ~.-_x';

        // Randleerzeichen würde league trimmen: Fehlerseite statt einer Antwort mit verändertem state
        [$query] = $this->authQuery(4010, ['state' => '  '.$state.' ']);
        [$status, , $page] = $this->approvalPage($jar, 'oauth-a', $query);
        $this->assertSame(400, $status);
        $this->assertStringContainsString('state', $page);

        [$query] = $this->authQuery(4010, ['state' => $state]);
        [, , $page] = $this->approvalPage($jar, 'oauth-a', $query);
        [$token, $action] = $this->form($page);

        foreach (['deny', 'allow'] as $decision) {
            [$status, $headers] = $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => $token, 'decision' => $decision, 'operator' => 'it-oauth-a']);
            parse_str((string) parse_url($headers['location'][0] ?? '', PHP_URL_QUERY), $params);
            $this->assertSame(302, $status);
            $this->assertSame([$state, $this->base()], [$params['state'] ?? null, $params['iss'] ?? null], $decision);
        }

        // Fehler aus league (unbekannter Scope): Weiterleitung mit Fehler, state und iss
        [$query] = $this->authQuery(4011, ['state' => $state, 'scope' => 'bogus']);
        [$status, $headers] = $this->approvalPage($jar, 'oauth-a', $query);
        $location = $headers['location'][0] ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame(302, $status);
        $this->assertSame('localhost:4011', parse_url($location, PHP_URL_HOST).':'.parse_url($location, PHP_URL_PORT));
        $this->assertSame(['invalid_scope', $state, $this->base()], [$params['error'] ?? null, $params['state'] ?? null, $params['iss'] ?? null]);
    }

    public function testTheBodyOfTheTokenEndpointIsLimited(): void
    {
        $this->configure(true);
        [$status, , $json] = $this->tokenPost(['grant_type' => 'authorization_code', 'client_id' => self::CID, 'pad' => str_repeat('x', 20000)]);

        $this->assertSame([413, 'invalid_request'], [$status, $json['error'] ?? null]);
    }

    public function testTwoFactorUserReachesTheApprovalOnlyAfterTheSecondFactor(): void
    {
        $this->configure(true);
        $this->sql("UPDATE tl_user SET useTwoFactor = 1, secret = RANDOM_BYTES(20) WHERE username = 'oauth-2fa'");
        $jar = new \ArrayObject();
        [$query, $verifier, $state] = $this->authQuery();
        $url = '/contao/agent-bridge/oauth/authorize?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        [, $headers] = $this->request($jar, 'GET', $url);
        $loginUrl = $headers['location'][0] ?? '';
        [, , $page] = $this->request($jar, 'GET', $loginUrl);
        [$status] = $this->submitLogin($jar, $loginUrl, $page, 'oauth-2fa');
        $this->assertContains($status, [302, 303], 'password step');

        // Vor dem zweiten Faktor: GET wird zum Login umgeleitet, kein Freigabeformular
        [$status, $headers, $body] = $this->request($jar, 'GET', $url);
        $second = $headers['location'][0] ?? '';
        $this->assertSame([302, '/contao/login'], [$status, parse_url($second, PHP_URL_PATH)], 'GET before the second factor');
        $this->assertFalse(str_contains($body, 'name="decision"'));

        // ... und ein Freigabe-POST (mit dem Token der 2FA-Seite) erzeugt weder Grant noch Code
        [, , $twoFactor] = $this->request($jar, 'GET', $second);
        $this->assertSame(1, preg_match('/name="REQUEST_TOKEN" value="([^"]+)"/', $twoFactor, $token), 'two-factor form');
        $this->assertTrue(str_contains($twoFactor, 'name="verify"'), 'the form asks for the code');
        [$status, $headers] = $this->request($jar, 'POST', $url, ['REQUEST_TOKEN' => $token[1], 'decision' => 'allow', 'operator' => 'it-oauth-2fa']);
        $this->assertFalse(str_contains($headers['location'][0] ?? '', 'code='), 'POST before the second factor');
        $this->assertNotSame('localhost', parse_url($headers['location'][0] ?? '', PHP_URL_HOST));
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth WHERE username = 'oauth-2fa'"), 'no grant before the second factor');

        // Zweiter Faktor, danach Freigabe und Token
        $data = ['FORM_SUBMIT' => 'tl_login', 'REQUEST_TOKEN' => $token[1], 'verify' => $this->totp('oauth-2fa')];

        if (1 === preg_match('/name="_target_path" value="([^"]+)"/', $twoFactor, $target)) {
            $data['_target_path'] = $target[1];
        }

        [$status, $headers] = $this->request($jar, 'POST', $second, $data);
        $this->assertContains($status, [302, 303], 'second factor');
        parse_str((string) parse_url($headers['location'][0] ?? '', PHP_URL_QUERY), $returned);
        $this->assertEquals($query, $returned, 'back to the approval with the full query');

        [$status, , $page] = $this->request($jar, 'GET', $headers['location'][0]);
        $this->assertSame(200, $status, 'approval page after the second factor');
        [$formToken, $action] = $this->form($page);
        [$status, $headers] = $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => $formToken, 'decision' => 'allow', 'operator' => 'it-oauth-2fa']);
        $this->assertSame(302, $status);
        parse_str((string) parse_url($headers['location'][0] ?? '', PHP_URL_QUERY), $params);
        $this->assertSame([$state, $this->base()], [$params['state'] ?? null, $params['iss'] ?? null]);

        [$status, , $json] = $this->exchange((string) $params['code'], $verifier, $query);
        $this->assertSame(200, $status);
        $this->assertSame(200, $this->post($this->modern('tools/list'), (string) $json['access_token'])[0]);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_agent_bridge_oauth WHERE username = 'oauth-2fa'"));
    }

    // ---- Instanz: Konfiguration, Benutzer ----

    private function prepare(): void
    {
        $file = $this->instanceDir().'/config/config.yaml';
        $backup = $file.'.bak-oauthtest';
        $this->assertFileExists($file);

        // Rest eines abgebrochenen Laufs: zuerst zurückspielen
        if (is_file($backup)) {
            copy($backup, $file);
            self::$on = true;
        }

        self::$original = (string) file_get_contents($file);
        file_put_contents($backup, self::$original);
        $this->assertStringContainsString('agent_bridge.mcp.enabled: true', self::$original, 'The instance needs agent_bridge.mcp.enabled (see McpTest).');
        $this->assertStringNotContainsString('oauth', self::$original, 'The instance configuration must start without OAuth settings.');

        if (self::$on) {
            $this->clearCache();
            self::$on = false;
        }

        $this->createUsers(self::USERS);
        self::$password = $this->agentPassword();
    }

    private function configure(bool $on, string|null $proxies = null): void
    {
        if ($on === self::$on && $proxies === self::$proxies) {
            return;
        }

        $text = self::$original;

        if ($on) {
            $indent = '        ';
            $labels = '';

            foreach (self::USERS as $label => [$user]) {
                $labels .= $indent.$label.': '.$user."\n";
            }

            $text = (string) preg_replace('/^parameters:\n/m', "parameters:\n    agent_bridge.mcp.oauth.enabled: true\n    agent_bridge.mcp.oauth.issuer: '".$this->base()."'\n", (string) $text, 1, $count);
            $this->assertSame(1, $count);
            $text = (string) preg_replace('/^([ \t]+)it-f2: [^\n]*\n/m', "$0".$labels, $text, 1, $count);
            $this->assertSame(1, $count, 'The operator it-f2 must exist in config.yaml.');
        }

        if (null !== $proxies) {
            $this->assertStringNotContainsString('framework:', $text, 'The instance configuration must start without a framework section.');
            $text .= "\nframework:\n    trusted_proxies: '".$proxies."'\n";
        }

        file_put_contents($this->instanceDir().'/config/config.yaml', $text);
        self::$on = $on;
        self::$proxies = $proxies;
        $this->clearCache();

        if ($on) {
            $this->ensureClient();
        }
    }

    /**
     * Lädt das CIMD von claude.ai in den Cache der Instanz (1 h). Das Netz kann langsam sein, der Abruf hat 5 s Frist und ein
     * Fehlschlag wird nie gemerkt: darum wiederholen, bis der Token-Endpunkt den Client kennt (400 statt 401 invalid_client).
     * Der Endpunkt ruft nur für Clients mit einer Freigabe ab: eine widerrufene genügt (tearDownAfterClass() löscht sie).
     */
    private function ensureClient(): void
    {
        $this->sql("INSERT IGNORE INTO tl_agent_bridge_oauth (grant_id, client_id, operator, revoked) VALUES ('".md5('it-oauth-warm')."', '".self::CID."', 'it-oauth-warm', '1')");

        for ($i = 0; $i < 8; ++$i) {
            if (400 === $this->tokenPost(['grant_type' => 'authorization_code', 'code' => 'x', 'client_id' => self::CID])[0]) {
                return;
            }

            sleep(3);
        }

        $this->fail('The client metadata document of claude.ai could not be loaded from the instance (network?).');
    }

    private function clearCache(): void
    {
        $this->exec(['ddev', 'exec', 'contao-console cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    /**
     * @param list<string> $args
     */
    private static function ddev(string $dir, array $args): void
    {
        require_once __DIR__.'/../live/ddev-name.php';

        (new Process([acli_ddev($dir), ...$args], $dir, null, null, 600))->run();
    }

    /**
     * Testbenutzer als Kopie des Benutzers agent (Passwort, Rechte), mit eigenem Namen, Sprache und Administratorflag.
     *
     * @param array<string, array{string, string, bool}> $users
     */
    private function createUsers(array $users, int $idShift = 0): void
    {
        $sql = 'DROP TEMPORARY TABLE IF EXISTS acli_oauth_clone; CREATE TEMPORARY TABLE acli_oauth_clone SELECT * FROM tl_user WHERE username = \'agent\';';

        foreach ($users as [$name, $language, $admin]) {
            $sql .= "DELETE FROM tl_user WHERE username = '$name';";
            $sql .= \sprintf("UPDATE acli_oauth_clone SET id = (SELECT MAX(id) + 1 + %d FROM tl_user), username = '%s', name = 'OAuth Test', email = '%s@example.test', admin = %d, language = '%s', session = NULL;", $idShift, $name, $name, $admin ? 1 : 0, $language);
            $sql .= 'INSERT INTO tl_user SELECT * FROM acli_oauth_clone;';
        }

        $this->sql($sql);
        $this->assertSame((string) \count($users), $this->sqlValue("SELECT COUNT(*) FROM tl_user WHERE username IN ('".implode("','", array_column($users, 0))."')"));
    }

    /**
     * TOTP des Testbenutzers: im Container aus dem gespeicherten Geheimnis berechnet (wie Contao), das Geheimnis verlässt ihn nie.
     */
    private function totp(string $user): string
    {
        $file = $this->instanceDir().'/var/acli-totp.php';
        file_put_contents($file, "<?php\nrequire '/var/www/html/vendor/autoload.php';\n\$s = (new PDO('mysql:host=db;dbname=db', 'db', 'db'))->query(\"SELECT secret FROM tl_user WHERE username='$user'\")->fetchColumn();\necho OTPHP\\TOTP::create(ParagonIE\\ConstantTime\\Base32::encodeUpperUnpadded(\$s), clock: new Symfony\\Component\\Clock\\NativeClock())->now();\n");

        try {
            $output = $this->exec(['ddev', 'exec', 'php var/acli-totp.php'], null, $exit);
        } finally {
            unlink($file);
        }

        $this->assertSame(0, $exit, 'TOTP script');
        $code = substr(trim($output), -6);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        return $code;
    }

    private function agentPassword(): string
    {
        $file = $this->instanceDir().'/.acli-users';
        $this->assertFileExists($file, 'The login of the user agent is missing');

        foreach (explode("\n", (string) file_get_contents($file)) as $line) {
            if (str_starts_with($line, 'agent=')) {
                return substr($line, 6);
            }
        }

        $this->fail('The user agent is missing in .acli-users');
    }

    // ---- Browser-Ablauf ----

    private function base(): string
    {
        return 'https://'.basename($this->instanceDir()).'.ddev.site';
    }

    private function client(): HttpClientInterface
    {
        return $this->client ??= HttpClient::create(['verify_peer' => false, 'verify_host' => false, 'max_redirects' => 0, 'timeout' => 120]);
    }

    /**
     * @param array<string, string>|null $form
     * @param array<string, string>      $headers
     *
     * @return array{int, array<string, list<string>>, string} Status, Kopfzeilen (klein geschrieben), Körper
     */
    private function request(\ArrayObject $jar, string $method, string $url, array|null $form = null, array $headers = []): array
    {
        $url = str_starts_with($url, 'http') ? $url : $this->base().$url;
        $cookie = implode('; ', array_map(static fn (string $n, string $v): string => $n.'='.$v, array_keys($jar->getArrayCopy()), $jar->getArrayCopy()));
        // Wie ein Browser: Contao ab 5.3.54/5.7.17 verlangt beim Formular-POST eine Anfrage von derselben Seite.
        $options = ['headers' => $headers + ('' === $cookie ? [] : ['Cookie' => $cookie]) + ('POST' === $method ? ['Origin' => $this->base()] : [])];

        if (null !== $form) {
            $options['body'] = $form;
        }

        $response = $this->client()->request($method, $url, $options);
        $status = $response->getStatusCode();
        $received = $response->getHeaders(false);

        foreach ($received['set-cookie'] ?? [] as $set) {
            [$name, $value] = explode('=', explode(';', $set, 2)[0], 2) + [1 => ''];
            $jar[$name] = $value;
        }

        return [$status, $received, $response->getContent(false)];
    }

    /**
     * @param array<string, string|null> $override
     *
     * @return array{array<string, string>, string, string} Query, Verifier, State
     */
    private function authQuery(int $port = 3118, array $override = []): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $state = 'st-'.bin2hex(random_bytes(6));
        $query = array_filter($override + [
            'response_type' => 'code',
            'client_id' => self::CID,
            'redirect_uri' => 'http://localhost:'.$port.'/callback',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => $state,
            'scope' => 'mcp offline_access',
            'resource' => $this->base().'/_agent-bridge/mcp',
        ], static fn (?string $v): bool => null !== $v);

        return [$query, $verifier, $state];
    }

    /**
     * Meldet den Benutzer über /contao/login an (ohne Freigabe-Weiterleitung).
     */
    private function loginPlain(\ArrayObject $jar, string $user): void
    {
        [, , $page] = $this->request($jar, 'GET', '/contao/login');
        [$status] = $this->submitLogin($jar, '/contao/login', $page, $user);
        $this->assertContains($status, [302, 303], 'login of '.$user);
    }

    /**
     * @return array{int, array<string, list<string>>, string}
     */
    private function submitLogin(\ArrayObject $jar, string $url, string $page, string $user): array
    {
        $this->assertSame(1, preg_match('/name="REQUEST_TOKEN" value="([^"]+)"/', $page, $token), 'login form without request token');
        $data = ['FORM_SUBMIT' => 'tl_login', 'REQUEST_TOKEN' => $token[1], 'username' => $user, 'password' => self::$password];

        if (1 === preg_match('/name="_target_path" value="([^"]+)"/', $page, $target)) {
            $data['_target_path'] = $target[1];
        }

        return $this->request($jar, 'POST', $url, $data);
    }

    /**
     * Öffnet die Freigabe-URL; ohne Sitzung folgt sie der Login-Weiterleitung und kehrt mit der vollen Query zurück.
     *
     * @param array<string, string> $query
     *
     * @return array{int, array<string, list<string>>, string} Antwort der Freigabe-URL nach dem Login
     */
    private function approvalPage(\ArrayObject $jar, string $user, array $query): array
    {
        $url = '/contao/agent-bridge/oauth/authorize?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $result = $this->request($jar, 'GET', $url);

        if (302 === $result[0] && str_contains($result[1]['location'][0] ?? '', '/contao/login')) {
            $loginUrl = $result[1]['location'][0];
            [, , $page] = $this->request($jar, 'GET', $loginUrl);
            [$status, $headers] = $this->submitLogin($jar, $loginUrl, $page, $user);
            $this->assertContains($status, [302, 303], 'login of '.$user);
            $back = $headers['location'][0] ?? '';
            parse_str((string) parse_url($back, PHP_URL_QUERY), $returned);
            $this->assertEquals($query, $returned, 'the login returns with the full query');
            $result = $this->request($jar, 'GET', $back);
        }

        return $result;
    }

    /**
     * @return array{string, string} REQUEST_TOKEN und Formular-URL der Freigabeseite
     */
    private function form(string $page): array
    {
        $this->assertSame(1, preg_match('/name="REQUEST_TOKEN" value="([^"]+)"/', $page, $token), 'approval page without request token');
        $this->assertSame(1, preg_match('/<form method="post" action="([^"]+)"/', $page, $action), 'approval page without form');

        return [$token[1], html_entity_decode($action[1])];
    }

    /**
     * Erlaubt auf der Freigabeseite; liefert Code und die Parameter der Weiterleitung.
     *
     * @return array{string, array<string, string>}
     */
    private function allow(\ArrayObject $jar, string $user, string $operator, int $port, string|null $state = null): array
    {
        [$query, , $s] = $this->authQuery($port, null === $state ? [] : ['state' => $state]);
        [$status, , $page] = $this->approvalPage($jar, $user, $query);
        $this->assertSame(200, $status, 'approval page');
        [$token, $action] = $this->form($page);
        [$status, $headers] = $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => $token, 'decision' => 'allow', 'operator' => $operator]);
        $this->assertSame(302, $status);
        $location = $headers['location'][0] ?? '';
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame('localhost:'.$port, parse_url($location, PHP_URL_HOST).':'.parse_url($location, PHP_URL_PORT));

        return [(string) ($params['code'] ?? ''), $params + ['state' => $s]];
    }

    /**
     * Voller Ablauf bis zum Code: neue Freigabe mit frischem PKCE.
     *
     * @return array{string, string, array<string, string>} Code, Verifier, Query der Autorisierung
     */
    private function codeFor(\ArrayObject $jar, string $user, string $operator): array
    {
        [$query, $verifier, $state] = $this->authQuery();
        [$status, , $page] = $this->approvalPage($jar, $user, $query);
        $this->assertSame(200, $status, 'approval page');
        [$token, $action] = $this->form($page);
        [$status, $headers] = $this->request($jar, 'POST', $action, ['REQUEST_TOKEN' => $token, 'decision' => 'allow', 'operator' => $operator]);
        $this->assertSame(302, $status);
        parse_str((string) parse_url($headers['location'][0] ?? '', PHP_URL_QUERY), $params);
        $this->assertSame([$state, $this->base()], [$params['state'] ?? null, $params['iss'] ?? null]);
        $this->assertNotEmpty($params['code'] ?? '');

        return [(string) $params['code'], $verifier, $query];
    }

    /**
     * Freigabe und Tausch in einem: liefert Grant, Access-Token, Code und die Antwort des Token-Endpunkts.
     *
     * @return array{status: int, headers: array<string, list<string>>, json: array<string, mixed>, access: string, grant: string, code: string}
     */
    private function grantAndTokens(string $user, string $operator): array
    {
        [$code, $verifier, $query] = $this->codeFor(new \ArrayObject(), $user, $operator);
        [$status, $headers, $json] = $this->exchange($code, $verifier, $query);
        $this->assertSame(200, $status, json_encode(array_diff_key($json, ['access_token' => 1, 'refresh_token' => 1])));
        $grant = (string) $this->sqlValue("SELECT grant_id FROM tl_agent_bridge_oauth WHERE username = '$user' ORDER BY id DESC LIMIT 1");

        return ['status' => $status, 'headers' => $headers, 'json' => $json, 'access' => (string) $json['access_token'], 'grant' => $grant, 'code' => $code];
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, string>
     */
    private function exchangeFields(string $code, string $verifier, array $query): array
    {
        return [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $query['redirect_uri'],
            'client_id' => $query['client_id'],
            'resource' => $query['resource'],
        ];
    }

    /**
     * @param array<string, string>      $query
     * @param array<string, string|null> $override
     *
     * @return array{int, array<string, list<string>>, array<string, mixed>}
     */
    private function exchange(string $code, string $verifier, array $query, array $override = []): array
    {
        return $this->tokenPost(array_filter($override + $this->exchangeFields($code, $verifier, $query), static fn (?string $v): bool => null !== $v));
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array{int, array<string, list<string>>, array<string, mixed>}
     */
    private function tokenPost(array $fields, bool $asJson = false): array
    {
        $options = $asJson ? ['headers' => ['Content-Type' => 'application/json'], 'body' => json_encode($fields, JSON_THROW_ON_ERROR)] : ['body' => $fields];
        $response = $this->client()->request('POST', $this->base().'/_agent-bridge/oauth/token', $options + ['headers' => ['Cookie' => 'PHPSESSID=abc']]);

        return [$response->getStatusCode(), $response->getHeaders(false), json_decode($response->getContent(false), true) ?? []];
    }

    // ---- MCP ----

    /**
     * @return array{int, string|null} Status und WWW-Authenticate
     */
    private function challenge(string|null $token): array
    {
        [$status, $headers] = $this->post($this->modern('tools/list'), $token);

        return [$status, $headers['www-authenticate'][0] ?? null];
    }

    /**
     * @return array{string, int} Schlüssel und Zeilen-ID
     */
    private function newKey(): array
    {
        [$exit, $json] = $this->console(['agent:mcp:token', 'create', '--operator=it-admin', '--expires='.gmdate('Y-m-d', time() + 2 * 86400)]);
        $this->assertSame(0, $exit);
        $this->keyIds[] = $json['id'];

        return [$json['token'], $json['id']];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(string $token, string $name, array $arguments): array
    {
        [$status, , $body] = $this->post($this->tool($name, $arguments), $token);
        $this->assertSame(200, $status, $body);
        $json = json_decode($body, true);
        $this->assertArrayHasKey('result', $json, $body);

        return $json['result'];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{string, list<string>}
     */
    private function tool(string $name, array $arguments): array
    {
        return $this->modern('tools/call', ['name' => $name, 'arguments' => (object) $arguments], $name);
    }

    /**
     * Neue Epoche (2026-07-28): ohne Sitzung, Pflichtangaben in _meta und Kopfzeilen.
     *
     * @param array<string, mixed> $params
     *
     * @return array{string, list<string>}
     */
    private function modern(string $method, array $params = [], string|null $name = null): array
    {
        $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];

        return [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR),
            ['MCP-Protocol-Version: 2026-07-28', 'Mcp-Method: '.$method, ...(null === $name ? [] : ['Mcp-Name: '.$name])],
        ];
    }

    /**
     * @param array{string, list<string>} $request Körper und Kopfzeilen
     *
     * @return array{int, array<string, list<string>>, string}
     */
    private function post(array $request, string|null $token): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];

        foreach ($request[1] as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $headers[$name] = $value;
        }

        if (null !== $token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        $response = $this->client()->request('POST', $this->base().'/_agent-bridge/mcp', ['headers' => $headers, 'body' => $request[0]]);

        return [$response->getStatusCode(), $response->getHeaders(false), $response->getContent(false)];
    }

    private function clearRateLimits(): void
    {
        $this->exec(['ddev', 'exec', 'contao-console cache:pool:clear cache.app'], null, $code);
        $this->assertSame(0, $code);
    }
}
