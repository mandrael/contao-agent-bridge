<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * MCP über HTTPS (S2/S3): Anmeldung, Grenzen und Werkzeuge gegen die laufende Instanz mit curl. Die Instanz braucht
 * agent_bridge.mcp.enabled (nach cache:clear) und php_binary. Schlüssel entstehen über agent:mcp:token, gehen nur über
 * stdin an curl und stehen nie in einer Meldung. Nachweise unabhängig: SQL (tl_log, tl_files, tl_agent_bridge_token) und
 * Platte. Schreibtests nie parallel zu anderen Läufen auf derselben Instanz.
 */
class McpTest extends IntegrationTestCase
{
    private const BASE = 'files/acli-test';

    /** @var list<int> */
    private array $keyIds = [];

    /** @var list<string> */
    private array $folders = [];

    /** @var list<string> Körper-Dateien der curl-Aufrufe */
    private array $temp = [];

    private bool $ready = false;

    /**
     * Ohne ACLI_DDEV überspringt die Elternklasse. Mit ACLI_DDEV sind die Vorbedingungen hart: Route aus, Tabelle fehlt oder
     * Schlüssel nicht ausstellbar lässt jeden Test fehlschlagen, nie still überspringen.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreConfig();

        $this->assertSame('tl_agent_bridge_token', $this->sqlValue("SHOW TABLES LIKE 'tl_agent_bridge_token'"), 'Run contao:migrate: the key table is missing.');
        $this->ready = true;

        // Mit gültigem Schlüssel (setzt den Fehlzähler der IP zurück): 404 hieße Route aus (agent_bridge.mcp.enabled, cache:clear)
        [$status] = $this->post($this->modern('tools/list'), $this->newKey()['token']);
        $this->assertSame(200, $status, 'The MCP route must be on (agent_bridge.mcp.enabled, then cache:clear), answered '.$status);
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanUp();
        } finally {
            // Übersprungen (kein ACLI_DDEV): setUp kam nicht bis zur Instanz
            $this->ready && $this->restoreConfig();
        }
    }

    private function cleanUp(): void
    {
        array_map('unlink', array_filter($this->temp, 'is_file'));

        if (!$this->ready) {
            return;
        }

        try {
            foreach (array_reverse($this->folders) as $folder) {
                $this->callTool($this->key(), 'file_delete', ['file' => $folder, 'recursive' => true]);
                $like = addcslashes($folder, '%_\\').'/%';
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid IN (SELECT id FROM tl_files WHERE path = '$folder' OR path LIKE '$like')");
                $this->sql("DELETE FROM tl_files WHERE path = '$folder' OR path LIKE '$like'");
            }

            if ([] !== $this->folders) {
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_files' AND pid NOT IN (SELECT id FROM tl_files)");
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

    public function testAccessKeysAreRefusedWithoutKeyWithWrongKeyExpiredRevokedOrNonAdmin(): void
    {
        $this->assertSame(401, $this->post($this->modern('tools/list'), null)[0]);
        $this->assertSame(401, $this->post($this->modern('tools/list'), 'abm_'.str_repeat('A', 43))[0]);
        $this->assertSame(401, $this->post($this->modern('tools/list'), 'wrong')[0]);

        $key = $this->newKey();
        $this->assertSame(200, $this->post($this->modern('tools/list'), $key['token'])[0]);

        $this->sql('UPDATE tl_agent_bridge_token SET expires = UNIX_TIMESTAMP() - 5 WHERE id = '.$key['id']);
        $this->assertSame(401, $this->post($this->modern('tools/list'), $key['token'])[0], 'expired');

        $this->sql('UPDATE tl_agent_bridge_token SET expires = UNIX_TIMESTAMP() + 3600 WHERE id = '.$key['id']);
        $this->assertSame(200, $this->post($this->modern('tools/list'), $key['token'])[0]);
        [$exit] = $this->console(['agent:mcp:token', 'revoke', (string) $key['id']]);
        $this->assertSame(0, $exit);
        $this->assertSame(401, $this->post($this->modern('tools/list'), $key['token'])[0], 'revoked');

        // Zeilenweise angelegter Schlüssel, korrekt an den Benutzer gebunden (user_id, username): Admin (agent) geht, der Redakteur
        // (h.lewis, Operator it-editor; die CLI stellt ihm keinen aus) scheitert an der Administratorprüfung, nicht an der Bindung.
        foreach (['it-admin' => ['agent', 200], 'it-editor' => ['h.lewis', 401]] as $operator => [$username, $status]) {
            $token = 'abm_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $userId = (int) $this->sqlValue("SELECT id FROM tl_user WHERE username = '$username'");
            $this->assertGreaterThan(0, $userId, $username);
            $this->sql(\sprintf("INSERT INTO tl_agent_bridge_token (operator, user_id, username, token_hash, prefix, expires, created) VALUES ('%s', %d, '%s', '%s', '%s', UNIX_TIMESTAMP() + 3600, UNIX_TIMESTAMP())", $operator, $userId, $username, hash('sha256', $token), substr($token, 0, 12)));
            $this->keyIds[] = (int) $this->sqlValue('SELECT id FROM tl_agent_bridge_token ORDER BY id DESC LIMIT 1');
            $this->assertSame($status, $this->post($this->modern('tools/list'), $token)[0], $operator);
        }
    }

    public function testTokenCommand(): void
    {
        foreach (['it-editor', 'it-norights', 'unknown'] as $operator) {
            [$exit, $json] = $this->console(['agent:mcp:token', 'create', '--operator='.$operator]);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], $operator);
        }

        [$exit, $json] = $this->console(['agent:mcp:token', 'create', '--operator=it-admin', '--expires=2001-01-01']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null]);
        [$exit, $json] = $this->console(['agent:mcp:token', 'create', '--operator=it-admin', '--expires=2031-02-31']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null]);
        [$exit, $json] = $this->console(['agent:mcp:token', 'revoke', '999999']);
        $this->assertSame([2, 'not_found'], [$exit, $json['code'] ?? null]);
        [$exit, $json] = $this->console(['agent:mcp:token', 'frobnicate']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null]);

        $key = $this->newKey();
        $this->assertSame(hash('sha256', $key['token']), $this->sqlValue('SELECT token_hash FROM tl_agent_bridge_token WHERE id = '.$key['id']));
        $this->assertSame('0', $this->sqlValue(\sprintf("SELECT COUNT(*) FROM tl_agent_bridge_token WHERE token_hash = '%s'", $key['token'])));

        [$exit, $json] = $this->console(['agent:mcp:token', 'list']);
        $this->assertSame(0, $exit);
        $mine = array_values(array_filter($json['keys'], static fn (array $row): bool => $row['id'] === $key['id']))[0];
        $this->assertSame(['active', 'it-admin'], [$mine['status'], $mine['operator']]);
        $this->assertStringNotContainsString($key['token'], json_encode($json));
        $this->assertArrayNotHasKey('token_hash', $mine);

        // Die Tabelle selbst ist für record:* gesperrt, lesend und schreibend.
        foreach ([['agent:record:list', 'tl_agent_bridge_token'], ['agent:record:get', 'tl_agent_bridge_token', (string) $key['id']], ['agent:record:update', 'tl_agent_bridge_token', (string) $key['id']], ['agent:record:delete', 'tl_agent_bridge_token', (string) $key['id']]] as $command) {
            [$exit, $json] = $this->console(\in_array($command[0], ['agent:record:update', 'agent:record:delete'], true) ? [...$command, '--operator=it-admin'] : $command, 'agent:record:update' === $command[0] ? ['revoked' => ''] : null);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], implode(' ', $command));
        }
    }

    public function testBoundariesBeforeTheLogin(): void
    {
        $key = $this->newKey();
        $url = $this->url();

        $this->assertSame(405, $this->post(null, $key['token'], [], 'GET')[0]);
        $this->assertSame(403, $this->post($this->modern('tools/list'), $key['token'], ['Origin: https://evil.example'])[0]);
        [$status, $headers, $body] = $this->post($this->modern('tools/list'), $key['token'], [], 'POST', 'http://'.parse_url($url, PHP_URL_HOST).'/_agent-bridge/mcp');
        $this->assertSame([403, 'https_required'], [$status, json_decode($body, true)['error'] ?? null], 'plain HTTP');

        // Stapel: ein JSON-RPC-Aufruf je Anfrage
        $batch = json_encode([json_decode($this->modern('tools/list')[0], true), json_decode($this->modern('tools/list')[0], true)]);
        $this->assertSame(400, $this->post([$batch, $this->modern('tools/list')[1]], $key['token'])[0]);
        $this->assertSame(400, $this->post(['{broken', $this->modern('tools/list')[1]], $key['token'])[0]);

        // Körpergrenze 1 MB
        [$body, $extra] = $this->modern('tools/call', ['name' => 'describe', 'arguments' => ['pad' => str_repeat('x', 1100000)]], 'describe');
        $this->assertSame(413, $this->post([$body, $extra], $key['token'])[0]);

        // Auch für DELETE (ohne Content-Length streamend: Unit-Test, nginx setzt für FPM immer eine Länge)
        $this->assertSame(413, $this->post([str_repeat('x', 1100000), ['Mcp-Session-Id: 11111111-1111-4111-8111-111111111111']], $key['token'], [], 'DELETE')[0], 'DELETE with a large body');
    }

    public function testResponsesHaveNoCookiesAndAreNotCached(): void
    {
        $key = $this->newKey();

        foreach ([$this->post($this->modern('tools/list'), $key['token'], ['Cookie: PHPSESSID=abc']), $this->post($this->modern('tools/list'), null, ['Cookie: PHPSESSID=abc'])] as [, $headers]) {
            $this->assertArrayNotHasKey('set-cookie', $headers);
            $this->assertStringContainsString('no-store', $headers['cache-control'] ?? '');
        }
    }

    public function testToolListIsThePositiveListInBothProtocolEpochs(): void
    {
        $key = $this->newKey();

        $modern = json_decode($this->post($this->modern('tools/list'), $key['token'])[2], true)['result']['tools'];
        // ältere Epoche: Sitzungs-ID beliebig, Fähigkeiten ohne logging und completions
        $legacy = json_decode($this->post($this->legacy('tools/list'), $key['token'])[2], true)['result']['tools'];
        $this->assertSame($modern, $legacy);

        [, $headers, $body] = $this->post($this->legacy('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'it', 'version' => '1']]), $key['token']);
        $capabilities = json_decode($body, true)['result']['capabilities'];
        $this->assertArrayHasKey('tools', $capabilities);
        $this->assertArrayNotHasKey('logging', $capabilities);
        $this->assertArrayNotHasKey('completions', $capabilities);

        $names = array_column($modern, 'name');
        $this->assertContains('record_update', $names);
        $this->assertContains('describe', $names);

        foreach (['agent_mcp_token', 'mcp_token', 'file_upload', 'template_put', 'template_create', 'template_restore'] as $forbidden) {
            $this->assertNotContains($forbidden, $names);
        }

        foreach ($modern as $tool) {
            $this->assertFalse($tool['inputSchema']['additionalProperties'], $tool['name']);
            $this->assertEmpty(array_intersect(['operator', 'env', 'force', 'publish'], array_keys((array) $tool['inputSchema']['properties'])), $tool['name']);
            $this->assertArrayNotHasKey('agentBridgeSpike', $tool['_meta'] ?? []);
        }
    }

    public function testReadCallAnswersLikeTheCliAndIsLogged(): void
    {
        $key = $this->newKey();
        $before = (int) $this->sqlValue("SELECT COALESCE(MAX(id), 0) FROM tl_log WHERE func = 'MCP'");

        $result = $this->callTool($key['token'], 'describe', ['table' => 'tl_content', 'type' => 'text']);
        [, $cli] = $this->console(['agent:describe', 'tl_content', '--type=text', '--operator=it-admin']);

        $this->assertFalse($result['isError']);
        $this->assertSame('ok', $result['structuredContent']['status']);
        $this->assertEquals($cli, $result['structuredContent']);
        $this->assertEquals($cli, json_decode($result['content'][0]['text'], true));
        $this->assertArrayNotHasKey('agentBridgeSpike', $result['_meta'] ?? []);

        $log = $this->sql("SELECT text, browser, source FROM tl_log WHERE func = 'MCP' AND id > $before ORDER BY id");
        $this->assertCount(1, $log);
        $this->assertMatchesRegularExpression('/operator=it-admin tool=describe exit=0 duration=\d+ms/', $log[0][0]);
        $this->assertSame(['contao-agent-bridge/it-admin', 'BE'], [$log[0][1], $log[0][2]]);
        $this->assertStringNotContainsString('tl_content', $log[0][0], 'no values in the log');
    }

    public function testWriteCallChangesTheInstanceAndErrorsMapLikeTheCli(): void
    {
        $key = $this->newKey();
        $folder = self::BASE.'/acli-mcp-'.bin2hex(random_bytes(3));
        $this->folders[] = $folder;

        // Probelauf schreibt nichts
        $result = $this->callTool($key['token'], 'file_mkdir', ['path' => $folder, 'dry_run' => true]);
        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$folder'"));

        $result = $this->callTool($key['token'], 'file_mkdir', ['path' => $folder]);
        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$folder'"));
        $this->exec(['ddev', 'exec', 'test -d '.escapeshellarg($folder)], null, $exit);
        $this->assertSame(0, $exit);

        // Exit 2 (not_found), Exit 3 (denied), Exit 4 (conflict) mit dem JSON der CLI
        $result = $this->callTool($key['token'], 'record_get', ['table' => 'tl_gibtsnicht', 'id' => 1]);
        $this->assertTrue($result['isError']);
        $this->assertContains($result['structuredContent']['code'], ['not_found', 'invalid_input']);

        $result = $this->callTool($key['token'], 'record_get', ['table' => 'tl_user', 'id' => 1]);
        $this->assertTrue($result['isError']);
        $this->assertSame('denied', $result['structuredContent']['code']);

        $content = $this->sqlValue('SELECT id FROM tl_content ORDER BY id LIMIT 1');
        $result = $this->callTool($key['token'], 'record_update', ['table' => 'tl_content', 'id' => (int) $content, 'if_match' => str_repeat('0', 40), 'values' => ['headline' => 'x']]);
        $this->assertTrue($result['isError'], json_encode($result));
        $this->assertSame('conflict', $result['structuredContent']['code'], json_encode($result));
    }

    public function testInjectionAndForeignInputNeverStartAProcess(): void
    {
        $key = $this->newKey();
        $before = (int) $this->sqlValue("SELECT COALESCE(MAX(id), 0) FROM tl_log WHERE func = 'MCP'");

        foreach ([
            ['record_get', ['table' => '-edev', 'id' => 1]],
            ['record_get', ['table' => 'tl_content --env=dev', 'id' => 1]],
            ['record_get', ['table' => 'tl_content', 'id' => 1, 'operator' => 'it-admin']],
            ['record_get', ['table' => 'tl_content', 'id' => 1, 'env' => 'dev']],
            ['record_get', ['table' => 'tl_content', 'id' => '1']],
            ['file_get', ['file' => '-edev']],
            ['file_get', ['file' => '--env=dev']],
            ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => new \stdClass(), 'force' => true]],
            ['record_update', ['table' => 'tl_content', 'id' => 1, 'values' => new \stdClass(), 'publish' => true]],
            ['record_delete', ['table' => 'tl_content', 'id' => 1, 'force' => true]],
            ['file_delete', ['file' => 'files/x', 'force' => true]],
            ['file_upload', ['file' => 'files/x']],
            ['agent_mcp_token', ['action' => 'list']],
        ] as [$tool, $arguments]) {
            [, , $body] = $this->post($this->modern('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $tool), $key['token']);
            $json = json_decode($body, true);

            $this->assertTrue(isset($json['error']) || ($json['result']['isError'] ?? false), $tool.' '.json_encode($arguments).' -> '.$body);
        }

        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_log WHERE func = 'MCP' AND id > $before"), 'no process was started');
    }

    public function testTooManyFailuresPerIpAndSpoofedForwardedHeadersDoNotHelp(): void
    {
        $this->clearRateLimits();

        try {
            $statuses = [];

            for ($i = 0; $i < 22; ++$i) {
                $statuses[] = $this->post($this->modern('tools/list'), 'abm_'.str_repeat('B', 43))[0];
            }

            $this->assertSame(401, $statuses[0]);
            $this->assertContains(429, $statuses, 'the IP is blocked after the failures');
            [$status, $headers] = $this->post($this->modern('tools/list'), $this->newKey()['token']);
            $this->assertSame(429, $status, 'a blocked IP stays blocked, even with a valid key');
            $this->assertArrayHasKey('retry-after', $headers);

            // Ohne TRUSTED_PROXIES zählt die Adresse des Peers: ein erfundenes X-Forwarded-For hilft nicht
            $this->assertSame(429, $this->post($this->modern('tools/list'), $this->newKey()['token'], ['X-Forwarded-For: 203.0.113.77', 'X-Forwarded-Proto: https'])[0], 'spoofed X-Forwarded-For');
        } finally {
            $this->clearRateLimits();
        }

        $this->assertSame(200, $this->post($this->modern('tools/list'), $this->newKey()['token'])[0]);
    }

    /**
     * Echte TRUSTED_PROXIES-Prüfung (Symfony framework.trusted_proxies in config/config.yaml der Instanz; Contao liest dieselbe
     * Liste auch aus $_SERVER['TRUSTED_PROXIES'], ContaoKernel::fromRequest). Der Peer ist 127.0.0.1 (Anfrage aus dem Web-Container,
     * siehe IntegrationTestCase::requestsInside), das Vertrauen schaltet der Test über die Liste: mit 127.0.0.1 darin zählt das
     * X-Forwarded-For, ohne (andere Adresse oder gar keine Einstellung) zählt der Peer. Je Client eigener Zähler: 20 Fehlversuche,
     * dann 429, auch mit gültigem Schlüssel.
     */
    public function testForwardedForCountsPerClientBehindATrustedProxy(): void
    {
        $key = $this->newKey()['token'];
        $this->trustProxies('127.0.0.1');
        $this->clearRateLimits();

        $statuses = $this->forwarded(null, 'X-Forwarded-For: 203.0.113.10', 22);
        $this->assertSame([20, 2], [\count(array_keys($statuses, 401, true)), \count(array_keys($statuses, 429, true))], json_encode($statuses));
        $this->assertSame(429, $this->forwarded($key, 'X-Forwarded-For: 203.0.113.10')[0], 'the forwarded client is blocked, even with a valid key');
        $this->assertSame(200, $this->forwarded($key, 'X-Forwarded-For: 203.0.113.20')[0], 'another forwarded client has its own counter');
        $this->assertSame(200, $this->forwarded($key, null)[0], 'without X-Forwarded-For the peer counts, and the peer was never blocked');
    }

    /**
     * Gegenrichtung (b) und Gegenprobe: ein X-Forwarded-For von einem nicht vertrauten Peer zählt nicht. Bei 'other' steht eine
     * fremde Adresse in der Liste, bei 'none' fehlt die Einstellung ganz; beide Male zählt der Peer 127.0.0.1.
     */
    #[DataProvider('untrustedPeers')]
    public function testForwardedForFromAnUntrustedPeerIsIgnored(string|null $proxies): void
    {
        $key = $this->newKey()['token'];
        $this->trustProxies($proxies);
        $this->clearRateLimits();

        $statuses = $this->forwarded(null, 'X-Forwarded-For: 203.0.113.10', 22);
        $this->assertSame([20, 2], [\count(array_keys($statuses, 401, true)), \count(array_keys($statuses, 429, true))], json_encode($statuses));
        $this->assertSame(429, $this->forwarded($key, 'X-Forwarded-For: 203.0.113.20')[0], 'a made-up X-Forwarded-For gives no fresh counter');
        $this->assertSame(429, $this->forwarded($key, null)[0], 'the peer itself is blocked');
    }

    /**
     * (c) require_https: X-Forwarded-Proto gilt nur vom vertrauten Proxy. Port 443 ist TLS am Apache (HTTPS=on), Port 80 Klartext.
     * Wert "on" statt "https", weil der Apache von DDEV bei einem X-Forwarded-Proto mit "https" selbst HTTPS=on setzt, ohne jede
     * Vertrauensprüfung (SetEnvIf in apache-site.conf; belegt: Klartext mit X-Forwarded-Proto: https gibt 200, auch ohne
     * Einstellung); Symfony erkennt "on" ebenfalls, der Apache nicht: so entscheidet allein die Proxy-Liste.
     * Vertrauter Proxy: sein "on" macht Klartext zu HTTPS (200), sein "http" macht TLS zu Klartext (403). Nicht vertrauter Peer:
     * beide Header bleiben ohne Wirkung (Klartext 403, TLS 200).
     */
    #[DataProvider('proxySettings')]
    public function testForwardedProtoCountsOnlyFromATrustedProxy(string|null $proxies, int $plainWithOn, int $tlsWithHttp): void
    {
        $key = $this->newKey()['token'];
        $this->trustProxies($proxies);
        $this->clearRateLimits();

        $this->assertSame($plainWithOn, $this->forwarded($key, 'X-Forwarded-Proto: on', 1, 'http')[0], 'plain HTTP with X-Forwarded-Proto: on');
        $this->assertSame($tlsWithHttp, $this->forwarded($key, 'X-Forwarded-Proto: http')[0], 'TLS with X-Forwarded-Proto: http');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function untrustedPeers(): iterable
    {
        yield 'other address in the list' => ['10.255.255.254'];
        yield 'no setting' => [null];
    }

    /**
     * @return iterable<string, array{string|null, int, int}>
     */
    public static function proxySettings(): iterable
    {
        yield 'trusted' => ['127.0.0.1', 200, 403];
        yield 'other address in the list' => ['10.255.255.254', 403, 200];
        yield 'no setting' => [null, 403, 200];
    }

    /**
     * Anfrage(n) an den MCP-Endpunkt aus dem Web-Container; ohne $token Fehlversuche ohne Schlüssel (zählen wie falsche).
     *
     * @return list<int>
     */
    private function forwarded(string|null $token, string|null $header, int $times = 1, string $scheme = 'https'): array
    {
        [$body, $headers] = $this->modern('tools/list');

        return $this->requestsInside($scheme, '/_agent-bridge/mcp', [...$headers, 'Content-Type: application/json', 'Accept: application/json, text/event-stream', ...(null === $header ? [] : [$header])], $body, $token, $times);
    }

    /**
     * Ergänzt config/config.yaml der Instanz um framework.trusted_proxies und leert den Cache. Die Sicherung
     * config.yaml.bak-proxytest (Rechte 600) bleibt bis restoreConfig() liegen, auch ein harter Abbruch hinterlässt sie
     * und der nächste Lauf spielt sie zuerst zurück. null: keine Einstellung (Gegenprobe), nichts wird angefasst.
     */
    private function trustProxies(string|null $proxies): void
    {
        if (null === $proxies) {
            return;
        }

        $file = $this->instanceDir().'/config/config.yaml';
        $original = (string) file_get_contents($file);
        $this->assertStringNotContainsString('framework:', $original, 'The instance configuration must start without a framework section.');
        touch($file.'.bak-proxytest');
        chmod($file.'.bak-proxytest', 0o600);
        file_put_contents($file.'.bak-proxytest', $original);
        file_put_contents($file, $original."\nframework:\n    trusted_proxies: '".$proxies."'\n");
        $this->clearCache();
    }

    private function restoreConfig(): void
    {
        $file = $this->instanceDir().'/config/config.yaml';

        if (!is_file($file.'.bak-proxytest')) {
            return;
        }

        $this->assertTrue(copy($file.'.bak-proxytest', $file), 'restore config.yaml');
        unlink($file.'.bak-proxytest');
        $this->clearCache();
    }

    private function clearCache(): void
    {
        $this->exec(['ddev', 'exec', 'contao-console cache:clear'], null, $code);
        $this->assertSame(0, $code, 'cache:clear');
    }

    public function testParallelFailuresNeverExceedTheLimit(): void
    {
        $this->clearRateLimits();

        try {
            // 45 gleichzeitige Fehlversuche bei einem Limit von 20: ohne Sperre im Zähler kämen mehr als 20 durch
            $processes = array_map(fn (int $i): Process => $this->startPost($this->modern('tools/list'), 'abm_'.str_repeat('C', 43)), range(1, 45));
            $statuses = [];

            foreach ($processes as $process) {
                $process->wait();
                $statuses[] = $this->parse($process->getOutput())[0];
            }

            $counts = array_count_values($statuses);
            $this->assertSame(20, $counts[401] ?? 0, json_encode($counts));
            $this->assertSame(25, $counts[429] ?? 0, json_encode($counts));
        } finally {
            $this->clearRateLimits();
        }
    }

    public function testWritesWaitForEachOtherAndABlockedWriteAnswersBusy(): void
    {
        $key = $this->newKey();
        $folders = [self::BASE.'/acli-mcp-a'.bin2hex(random_bytes(3)), self::BASE.'/acli-mcp-b'.bin2hex(random_bytes(3))];
        array_push($this->folders, ...$folders);

        // Zwei gleichzeitige Schreibaufrufe: beide gelingen, kein Deadlock (Exit 4 conflict)
        $processes = array_map(fn (string $folder): Process => $this->startPost($this->tool('file_mkdir', ['path' => $folder]), $key['token']), $folders);

        foreach ($processes as $process) {
            $process->wait();
            $json = json_decode($this->parse($process->getOutput())[2], true);
            $this->assertFalse($json['result']['isError'], $process->getOutput());
        }

        foreach ($folders as $folder) {
            $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$folder'"));
        }

        // Sperre von außen 6 s halten: der Aufruf wartet darauf, läuft dann und gelingt (zeitliche Trennung)
        $waiting = $this->folders[] = self::BASE.'/acli-mcp-w'.bin2hex(random_bytes(3));
        $lock = $this->holdWriteLock(6);
        $start = microtime(true);
        $result = $this->callTool($key['token'], 'file_mkdir', ['path' => $waiting]);
        $waited = microtime(true) - $start;
        $lock->stop(1);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertGreaterThan(3.5, $waited, 'the write waited for the foreign lock');
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$waiting'"));

        // Sperre länger als die Wartezeit: nach 30 s busy, nichts geschrieben
        $held = $this->folders[] = self::BASE.'/acli-mcp-c'.bin2hex(random_bytes(3));
        $lock = $this->holdWriteLock(34);

        try {
            $start = microtime(true);
            $result = $this->callTool($key['token'], 'file_mkdir', ['path' => $held]);
            $waited = microtime(true) - $start;
        } finally {
            $lock->stop(1);
        }

        $this->assertTrue($result['isError'], json_encode($result));
        $this->assertSame('busy', $result['structuredContent']['code']);
        $this->assertGreaterThan(25, $waited);
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$held'"));
        $this->assertStringContainsString('exit=busy', (string) $this->sqlValue("SELECT text FROM tl_log WHERE func = 'MCP' ORDER BY id DESC LIMIT 1"));
    }

    public function testAnOrphanedChildKeepsTheWriteLockAndEndsAtItsTimeLimit(): void
    {
        $key = $this->newKey();
        $folder = $this->folders[] = self::BASE.'/acli-mcp-o'.bin2hex(random_bytes(3));

        // Wie ein hart beendeter Webprozess: flock und timeout mit dem Kind (sleep 29, Limit 4 s) laufen im Container weiter,
        // obwohl ihr Auftraggeber (der ddev-exec-Client) per SIGKILL endet.
        $web = new Process([$this->ddevBinary(), 'exec', 'flock -w 1 -E 75 /var/www/html/var/agent-bridge/write.lock timeout -k 5 4 sleep 29'], $this->instanceDir());
        $web->start();
        usleep(2500000);
        $web->stop(0, \SIGKILL);
        $killedAt = microtime(true);
        $this->exec(['ddev', 'exec', 'pgrep -f "[s]leep 29" > /dev/null'], null, $alive);
        $this->assertSame(0, $alive, 'the orphan runs on after its parent died');

        // Der Schreibaufruf wartet, solange das Kind lebt, und läuft danach
        $result = $this->callTool($key['token'], 'file_mkdir', ['path' => $folder]);
        $waited = microtime(true) - $killedAt;

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertGreaterThan(0.5, $waited, 'the write waited for the orphan');
        $this->assertLessThan(4 + 5 + 4, $waited, 'the orphan ended by limit + 5 s');
        $this->exec(['ddev', 'exec', 'pgrep -f "[s]leep 29" > /dev/null'], null, $alive);
        $this->assertSame(1, $alive, 'the orphan is gone');
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$folder'"));
    }

    /**
     * Hält die Schreibsperre der Instanz von außen (flock im Container) und wartet, bis sie steht.
     */
    private function holdWriteLock(int $seconds): Process
    {
        $lock = new Process([$this->ddevBinary(), 'exec', 'flock /var/www/html/var/agent-bridge/write.lock sleep '.$seconds], $this->instanceDir());
        $lock->start();
        usleep(2500000);
        $this->assertTrue($lock->isRunning(), 'the lock holder runs: '.$lock->getErrorOutput());

        return $lock;
    }

    /**
     * @return array{id: int, token: string}
     */
    private function newKey(): array
    {
        [$exit, $json] = $this->console(['agent:mcp:token', 'create', '--operator=it-admin', '--expires='.gmdate('Y-m-d', time() + 2 * 86400)]);
        $this->assertSame(0, $exit, (string) ($json['error'] ?? ''));
        $this->keyIds[] = $json['id'];

        return ['id' => $json['id'], 'token' => $json['token']];
    }

    private function key(): string
    {
        return $this->newKey()['token'];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> result der JSON-RPC-Antwort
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
    private function modern(string $method, array $params = [], ?string $name = null): array
    {
        $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];

        return [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR),
            ['MCP-Protocol-Version: 2026-07-28', 'Mcp-Method: '.$method, ...(null === $name ? [] : ['Mcp-Name: '.$name])],
        ];
    }

    /**
     * Ältere Epoche (2025-11-25): Mcp-Session-Id, hier eine beliebige UUID (der Server hält keine Sitzung).
     *
     * @param array<string, mixed> $params
     *
     * @return array{string, list<string>}
     */
    private function legacy(string $method, array $params = []): array
    {
        $uuid = \sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFF), random_int(0, 0xFFF), random_int(0, 0xFFF), random_int(0, 0xFFFFFFFFFFFF));

        return [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [] === $params ? new \stdClass() : $params], JSON_THROW_ON_ERROR),
            ['MCP-Protocol-Version: 2025-11-25', ...('initialize' === $method ? [] : ['Mcp-Session-Id: '.$uuid])],
        ];
    }

    private function url(): string
    {
        return 'https://'.basename($this->instanceDir()).'.ddev.site/_agent-bridge/mcp';
    }

    /**
     * @param array{string, list<string>}|null $request Körper und Kopfzeilen
     * @param list<string>                     $extra
     *
     * @return array{int, array<string, string>, string} Status, Kopfzeilen (klein geschrieben), Körper
     */
    private function post(array|null $request, ?string $token, array $extra = [], string $method = 'POST', ?string $url = null): array
    {
        return $this->parse($this->startPost($request, $token, $extra, $method, $url, true)->getOutput());
    }

    /**
     * @param array{string, list<string>}|null $request
     * @param list<string>                     $extra
     */
    private function startPost(array|null $request, ?string $token, array $extra = [], string $method = 'POST', ?string $url = null, bool $wait = false): Process
    {
        $file = tempnam(sys_get_temp_dir(), 'acli-mcp-');
        file_put_contents($file, $request[0] ?? '');
        chmod($file, 0o600);

        $command = ['curl', '-sk', '-i', '--max-time', '150', '-X', $method, $url ?? $this->url(), '-H', 'Expect:', '-H', 'Content-Type: application/json', '-H', 'Accept: application/json, text/event-stream'];

        foreach ([...($request[1] ?? []), ...$extra] as $header) {
            array_push($command, '-H', $header);
        }

        if ('GET' !== $method) {
            array_push($command, '--data-binary', '@'.$file);
        }

        // Der Schlüssel geht nur über stdin an curl (curl -K -), nie in die Argumente.
        $config = null === $token ? '' : 'header = "Authorization: Bearer '.$token."\"\n";
        array_push($command, '-K', '-');

        $this->temp[] = $file;
        $process = new Process($command, null, null, $config, 180);
        $process->start();

        if ($wait) {
            $process->wait();
        }

        return $process;
    }

    /**
     * @return array{int, array<string, string>, string}
     */
    private function parse(string $raw): array
    {
        while (str_starts_with($raw, 'HTTP/') && preg_match('/^HTTP\/\S+ 100/', $raw)) {
            $raw = explode("\r\n\r\n", $raw, 2)[1] ?? '';
        }

        [$head, $body] = explode("\r\n\r\n", $raw, 2) + ['', ''];
        $lines = explode("\r\n", $head);
        preg_match('/^HTTP\/\S+ (\d{3})/', $lines[0], $m);
        $headers = [];

        foreach (\array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)] = trim($value);
        }

        return [(int) ($m[1] ?? 0), $headers, $body];
    }

    private function clearRateLimits(): void
    {
        $this->exec(['ddev', 'exec', 'contao-console cache:pool:clear cache.app'], null, $code);
        $this->assertSame(0, $code);
    }

    private function ddevBinary(): string
    {
        require_once __DIR__.'/../live/ddev-name.php';

        return acli_ddev($this->instanceDir());
    }
}
