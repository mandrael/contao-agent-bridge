<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Composer\InstalledVersions;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * MCP-Endpunkt: Anmeldung (Bearer-Schlüssel aus tl_agent_bridge_token), Grenzen, dann mcp/sdk. Jedes Werkzeug läuft als
 * agent:*-Befehl im Unterprozess (ToolDispatcher). Ohne Schalter agent_bridge.mcp.enabled ist die Route nicht registriert.
 */
final class McpController
{
    public const MAX_BODY = 1048576;

    /**
     * @param list<string> $allowedHosts   Host-Header; leer = keine Einschränkung
     * @param list<string> $allowedOrigins Origin-Header, die erlaubt sind; Anfragen ohne Origin (Claude Code, Codex) immer
     */
    public function __construct(
        private readonly ConsoleRunner $runner,
        private readonly TokenStore $tokens,
        private readonly McpAudit $audit,
        private readonly ToolCatalog $catalog,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $projectDir,
        private readonly bool $enabled,
        private readonly bool $requireHttps,
        private readonly array $allowedHosts,
        private readonly array $allowedOrigins,
        private readonly bool $allowForce,
        private readonly bool $allowPublish,
        private readonly int $failureLimit,
        private readonly int $callLimit,
        private readonly OAuth\OAuthStore|null $oauth = null,
        private readonly bool $oauthEnabled = false,
        private readonly string $issuer = '',
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->enabled) {
            throw new NotFoundHttpException();
        }

        // Jeder Fehler (Datenbank, Cache, SDK) wird zu einer generischen Antwort ohne Details, nie zur Fehlerseite der Installation.
        try {
            return $this->handle($request);
        } catch (\Throwable $e) {
            // Eine Fehlkonfiguration (fehlendes timeout/flock) steht im Klartext im Protokoll, sonst nur die Klasse.
            $this->audit->log('unknown', 'request failed: '.($e instanceof McpConfigException ? $e->getMessage() : $e::class));

            return $this->error(500, 'internal_error');
        }
    }

    private function handle(Request $request): Response
    {
        if ($this->requireHttps && !$request->isSecure()) {
            return $this->error(403, 'https_required');
        }

        if ($request->isMethod('GET')) {
            return $this->error(405, 'method_not_allowed', ['Allow' => 'POST, DELETE']);
        }

        $origin = $request->headers->get('Origin');

        if ((null !== $origin && !\in_array($origin, $this->allowedOrigins, true)) || ([] !== $this->allowedHosts && !\in_array($request->getHost(), $this->allowedHosts, true))) {
            return $this->error(403, 'forbidden_origin');
        }

        // Fehlversuche je IP: jede Anfrage zählt, ein gültiger Schlüssel setzt zurück.
        $ipLimiter = self::limiter($this->cache, $this->projectDir, 'agent_bridge_mcp_ip', $this->failureLimit, '15 minutes', (string) $request->getClientIp());

        if (!($limit = $ipLimiter->consume())->isAccepted()) {
            return $this->tooMany($limit);
        }

        // Schema "Bearer" ohne Beachtung der Groß-/Kleinschreibung (RFC 7235)
        $bearer = 1 === preg_match('/^Bearer +(\S+)$/Di', (string) $request->headers->get('Authorization', ''), $m) ? $m[1] : null;
        /** @var array{id: int|string, operator: string, scopes?: list<string>}|null $key */
        $key = match (true) {
            null === $bearer => null,
            $this->oauthEnabled && null !== $this->oauth && str_starts_with($bearer, OAuth\OAuthAccessToken::PREFIX) => $this->oauth->authenticateAccess($bearer, $this->issuer.OAuth\OAuthController::MCP_PATH),
            default => $this->tokens->authenticate($bearer),
        };

        if (null === $key) {
            return $this->error(401, 'unauthorized', ['WWW-Authenticate' => $this->challenge(null !== $bearer ? ', error="invalid_token"' : '')]);
        }

        // Gültiges OAuth-Token ohne Scope mcp (RFC 6750 3.1): kein Zugriff; der Fehlzähler der IP bleibt.
        if (isset($key['scopes']) && !\in_array(OAuth\OAuthStore::SCOPE, $key['scopes'], true)) {
            return $this->error(403, 'insufficient_scope', ['WWW-Authenticate' => $this->challenge(', error="insufficient_scope"')]);
        }

        $ipLimiter->reset();

        if (!($limit = self::limiter($this->cache, $this->projectDir, 'agent_bridge_mcp_key', $this->callLimit, '1 minute', (string) $key['id'])->consume())->isAccepted()) {
            return $this->tooMany($limit);
        }

        $this->runner->assertBinaries();

        // Körpergrenze für jede Methode, streamend: höchstens MAX_BODY + 1 Byte werden gelesen, auch ohne Content-Length.
        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY) {
            return $this->error(413, 'payload_too_large');
        }

        $body = (string) stream_get_contents($request->getContent(true), self::MAX_BODY + 1);

        if (\strlen($body) > self::MAX_BODY) {
            return $this->error(413, 'payload_too_large');
        }

        $raw = null;

        if ($request->isMethod('POST')) {
            $decoded = json_decode($body, false, 64);

            // Ein JSON-RPC-Aufruf je Anfrage: keine Stapel (sonst umgeht ein Stapel die Ratenbegrenzung).
            if (!$decoded instanceof \stdClass) {
                return new JsonResponse(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => \is_array($decoded) ? -32600 : -32700, 'message' => \is_array($decoded) ? 'Batches are not supported.' : 'Parse error.']], 400, ['Cache-Control' => 'no-store']);
            }

            $arguments = $decoded->params->arguments ?? null;

            // arguments muss ein Objekt sein (das SDK behandelt eine leere Liste wie {})
            if ('tools/call' === ($decoded->method ?? null) && isset($decoded->params) && \is_object($decoded->params) && property_exists($decoded->params, 'arguments') && !$arguments instanceof \stdClass) {
                $id = $decoded->id ?? null;

                return new JsonResponse(['jsonrpc' => '2.0', 'id' => \is_int($id) || \is_string($id) ? $id : null, 'error' => ['code' => -32602, 'message' => 'Parameter "arguments" must be an object.']], 200, ['Cache-Control' => 'no-store']);
            }

            $raw = 'tools/call' === ($decoded->method ?? null) && $arguments instanceof \stdClass ? $arguments : null;
        }

        $factory = new Psr17Factory();
        $psrRequest = (new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest($request)->withBody($factory->createStream($body));

        $dispatcher = new ToolDispatcher($this->catalog, $this->runner, new RunLock($this->projectDir.'/var/agent-bridge'), $this->audit, $key['operator'], $this->allowForce, $this->allowPublish, $raw, \is_string($key['id']) && str_starts_with($key['id'], 'oauth:') ? ' via=oauth grant='.substr($key['id'], 6) : '');

        $builder = Server::builder()
            ->setServerInfo('contao-agent-bridge', (string) (InstalledVersions::getPrettyVersion('mandrael/contao-agent-bridge') ?? 'dev'))
            ->setInstructions('Call the skill tool first: it explains how to read and change this Contao installation.')
            ->setSession(new RequestSessionStore())
            // Nur Werkzeuge; logging und completions bräuchten gemerkten Zustand über Anfragen hinweg.
            ->setCapabilities(new ServerCapabilities(tools: true, toolsListChanged: false, resources: false, resourcesSubscribe: false, resourcesListChanged: false, prompts: false, promptsListChanged: false, logging: false, completions: false))
            ->setReferenceHandler($dispatcher);

        foreach (array_keys($this->catalog->tools()) as $name) {
            $builder->addTool(
                static fn (): null => null,
                $name,
                description: $this->catalog->description($name),
                annotations: new ToolAnnotations(readOnlyHint: !$this->catalog->tool($name)['write']),
                inputSchema: $this->catalog->schema($name, $this->allowForce, $this->allowPublish),
            );
        }

        $transport = new StreamableHttpTransport($psrRequest, $factory, $factory, middleware: []);

        $response = (new HttpFoundationFactory())->createResponse($builder->build()->run($transport));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Auch vom Token-Endpunkt genutzt (OAuthController).
     */
    public static function limiter(CacheItemPoolInterface $cache, string $projectDir, string $id, int $limit, string $interval, string $key): LimiterInterface
    {
        // Mit Sperre: ohne sie lesen zwei gleichzeitige Anfragen denselben Zählerstand und beide gelten als erlaubt.
        RunLock::ensureDir($dir = $projectDir.'/var/agent-bridge');

        return (new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval], new CacheStorage($cache), new BucketedLockFactory($dir)))->create($key);
    }

    /**
     * Mit OAuth: Hinweis auf die Resource-Metadaten (RFC 9728), sonst startet Claude keine Anmeldung.
     */
    private function challenge(string $error): string
    {
        return $this->oauthEnabled ? \sprintf('Bearer resource_metadata="%s/.well-known/oauth-protected-resource%s", scope="%s"%s', $this->issuer, OAuth\OAuthController::MCP_PATH, OAuth\OAuthStore::SCOPE, $error) : 'Bearer';
    }

    private function tooMany(RateLimit $limit): Response
    {
        return $this->error(429, 'too_many_requests', ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function error(int $status, string $error, array $headers = []): Response
    {
        return new JsonResponse(['error' => $error], $status, $headers + ['Cache-Control' => 'no-store']);
    }
}
