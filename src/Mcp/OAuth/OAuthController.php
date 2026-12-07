<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use Contao\BackendUser;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Exception\OAuthServerException;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpController;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Twig\Environment;

/**
 * Autorisierungsserver am MCP-Endpunkt: Metadaten (RFC 9728, RFC 8414), Freigabe im Contao-Backend, Token-Endpunkt.
 * Routen nur mit agent_bridge.mcp.enabled und agent_bridge.mcp.oauth.enabled (Plugin). Die Freigabe-POST trägt die
 * Autorisierungsparameter in der Query der Formular-URL (action) statt als versteckte Felder; geprüft wird beim POST alles erneut.
 */
final class OAuthController
{
    public const MCP_PATH = '/_agent-bridge/mcp';

    private const TOKEN_BODY_MAX = 16384;

    /** Hinweise von league (9.4) für invalid_request, die beim Code-Tausch invalid_grant sein müssen; Tests sichern den Wortlaut. */
    private const INVALID_GRANT_HINTS = [
        'Invalid redirect URI',
        'Authorization code was not issued to this client',
        'Check the `code_verifier` parameter',
        'Code Verifier must follow the specifications of RFC-7636.',
    ];

    /**
     * @param array<string, string> $operators
     */
    public function __construct(
        private readonly OAuthStore $store,
        private readonly TokenStore $tokens,
        private readonly McpAudit $audit,
        private readonly Security $security,
        private readonly Environment $twig,
        private readonly ContaoCsrfTokenManager $csrf,
        private readonly string $csrfTokenName,
        private readonly string $secret,
        private readonly array $operators,
        private readonly bool $mcpEnabled,
        private readonly bool $oauthEnabled,
        private readonly string $issuer,
        private readonly string $backendPrefix,
        private readonly bool $requireHttps,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $projectDir,
        private readonly int $failureLimit,
    ) {
    }

    /** Sprache der Freigabeseite: Backend-Sprache des Benutzers (de oder en), gesetzt in authorize(). */
    private string $lang = 'en';

    public function resource(): string
    {
        return $this->issuer.self::MCP_PATH;
    }

    public function protectedResource(Request $request): Response
    {
        $this->assertEnabled();

        if ($this->requireHttps && !$request->isSecure()) {
            return $this->json(400, 'invalid_request');
        }

        return new JsonResponse([
            'resource' => $this->resource(),
            'authorization_servers' => [$this->issuer],
            'scopes_supported' => [OAuthStore::SCOPE],
            'bearer_methods_supported' => ['header'],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function authorizationServer(Request $request): Response
    {
        $this->assertEnabled();

        if ($this->requireHttps && !$request->isSecure()) {
            return $this->json(400, 'invalid_request');
        }

        return new JsonResponse([
            'issuer' => $this->issuer,
            'authorization_endpoint' => $this->issuer.$this->backendPrefix.'/agent-bridge/oauth/authorize',
            'token_endpoint' => $this->issuer.'/_agent-bridge/oauth/token',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'scopes_supported' => [OAuthStore::SCOPE, 'offline_access'],
            'authorization_response_iss_parameter_supported' => true,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function authorize(Request $request): Response
    {
        $this->assertEnabled();
        $user = $this->security->getUser();
        $this->lang = str_starts_with(strtolower($user instanceof BackendUser ? (string) $user->language : $request->getLocale()), 'de') ? 'de' : 'en';

        try {
            if ($this->requireHttps && !$request->isSecure()) {
                return $this->page(400, 'https');
            }

            // Vor dem Abruf des Client-Dokuments: Fremde lösen keinen Abruf aus.
            if (!$user instanceof BackendUser || $this->security->isGranted('IS_IMPERSONATOR') || !$user->isAdmin) {
                return $this->page(403, 'forbidden');
            }

            $q = $request->query->all();
            $clientId = \is_string($q['client_id'] ?? null) ? $q['client_id'] : '';
            $uri = \is_string($q['redirect_uri'] ?? null) ? $q['redirect_uri'] : '';

            // Vor league: S256-Pflicht (league nähme plain), resource, CIMD, Redirect-URI. Fehler hier nie weiterleiten.
            $doc = $this->store->clientDocument($clientId);
            $problem = match (true) {
                'code' !== ($q['response_type'] ?? null) => 'response_type',
                !\is_string($q['code_challenge'] ?? null) || 'S256' !== ($q['code_challenge_method'] ?? null) => 'pkce',
                // league trimmt state; der Client erwartet ihn unverändert zurück, darum Randleerzeichen gar nicht annehmen
                \is_string($q['state'] ?? null) && $q['state'] !== trim($q['state']) => 'state',
                !$this->resourceMatches($q['resource'] ?? null) => 'resource',
                null === $doc => 'client',
                !LoopbackAuthCodeGrant::allowed($uri, $doc['redirect_uris'], $clientId) => 'redirect',
                default => null,
            };

            if (null !== $problem) {
                return $this->page(400, $problem);
            }

            // Etiketten über 64 Zeichen passen nicht in tl_agent_bridge_oauth.operator: nicht anbieten statt 500
            $operators = array_keys(array_filter($this->operators, fn (string $u, string $op): bool => $u === $user->username && \strlen($op) <= 64 && null === $this->tokens->adminProblem($op), ARRAY_FILTER_USE_BOTH));

            if ([] === $operators) {
                return $this->page(403, 'no_operator');
            }

            $server = $this->server();
            $authRequest = $server->validateAuthorizationRequest($this->psr($request));
            $state = \is_string($q['state'] ?? null) && '' !== $q['state'] ? $q['state'] : null;

            if ($request->isMethod('GET')) {
                return $this->page(200, null, [
                    'client_host' => parse_url($clientId, PHP_URL_HOST),
                    'client_name' => $doc['client_name'],
                    'redirect_host' => parse_url($uri, PHP_URL_HOST),
                    'loopback' => 'http' === parse_url($uri, PHP_URL_SCHEME),
                    'operators' => $operators,
                    'username' => $user->username,
                    'action' => $request->getRequestUri(),
                    'request_token' => $this->csrf->getDefaultTokenValue(),
                ]);
            }

            // Contao prüft REQUEST_TOKEN schon (RequestTokenListener), außer bei Ajax: darum hier noch einmal.
            if (!$this->csrf->isTokenValid(new CsrfToken($this->csrfTokenName, (string) $request->request->get('REQUEST_TOKEN')))) {
                return $this->page(400, 'csrf');
            }

            if ('allow' !== $request->request->get('decision')) {
                return $this->redirect($uri, ['error' => 'access_denied', 'state' => $state]);
            }

            $operator = (string) $request->request->get('operator');

            if (!\in_array($operator, $operators, true)) {
                return $this->page(400, 'operator');
            }

            $grantId = $this->store->createGrant($clientId, $doc['client_name'], $operator, (int) $user->id, (string) $user->username, $this->resource());
            $authRequest->setUser(new OAuthId($grantId));
            $authRequest->setAuthorizationApproved(true);
            $location = $server->completeAuthorizationRequest($authRequest, (new Psr17Factory())->createResponse())->getHeaderLine('Location');
            $this->audit->log($operator, \sprintf('oauth grant %s for user %s, operator %s, client %s', $grantId, $user->username, $operator, parse_url($clientId, PHP_URL_HOST)));

            return $this->redirect($location, []);
        } catch (OAuthServerException $e) {
            // league setzt eine Redirect-URI nur nach seiner eigenen Prüfung (nach unserer); dann mit Fehler, state und iss zurück.
            return null !== $e->getRedirectUri()
                ? $this->redirect($e->generateHttpResponse((new Psr17Factory())->createResponse())->getHeaderLine('Location'), [])
                : $this->page(400, 'league:'.$e->getErrorType());
        } catch (\Throwable $e) {
            $this->audit->log('oauth', 'authorize failed: '.$e::class);

            return $this->page(500, 'internal');
        }
    }

    public function token(Request $request): Response
    {
        $this->assertEnabled();
        $factory = new Psr17Factory();

        try {
            if ($this->requireHttps && !$request->isSecure()) {
                return $this->json(400, 'invalid_request');
            }

            // Fehlversuche je IP wie am MCP-Endpunkt: jede Anfrage zählt, ein erfolgreicher Tausch setzt zurück.
            $limiter = McpController::limiter($this->cache, $this->projectDir, 'agent_bridge_oauth_ip', $this->failureLimit, '15 minutes', (string) $request->getClientIp());

            if (!($limit = $limiter->consume())->isAccepted()) {
                return new JsonResponse(['error' => 'too_many_requests'], 429, ['Cache-Control' => 'no-store', 'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
            }

            // Codes und Refresh-Tokens sind unter 2 KB; mehr ist Missbrauch
            if ((int) $request->headers->get('Content-Length', '0') > self::TOKEN_BODY_MAX || \strlen((string) $request->getContent()) > self::TOKEN_BODY_MAX) {
                return $this->json(413, 'invalid_request');
            }

            if ('application/x-www-form-urlencoded' !== strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]))) {
                return $this->json(400, 'invalid_request');
            }

            if (!$this->resourceMatches($request->request->all()['resource'] ?? null)) {
                return $this->json(400, 'invalid_target');
            }

            // league löst zuerst den Client auf (Abruf der Client-Beschreibung nach außen); ohne je erteilte Freigabe kein Abruf.
            $clientId = $request->request->all()['client_id'] ?? $request->getUser();

            if (\is_string($clientId) && !$this->store->clientKnown($clientId)) {
                return $this->json(401, 'invalid_client');
            }

            // Der Scope ist immer genau mcp; ein mitgeschicktes offline_access würde league beim Refresh als neuen Scope ablehnen.
            if ('refresh_token' === $request->request->get('grant_type')) {
                $request->request->remove('scope');
            }

            $response = $this->server()->respondToAccessTokenRequest($this->psr($request), $factory->createResponse());

            if (200 === $response->getStatusCode()) {
                $limiter->reset();
            }
        } catch (OAuthServerException $e) {
            // RFC 6749 5.2: Ein Code, der zu einer anderen redirect_uri, einem anderen Client oder einem fehlenden/ungültigen
            // code_verifier nicht passt, ist invalid_grant; league meldet diese Fälle als invalid_request.
            if ('invalid_request' === $e->getErrorType() && \in_array($e->getHint(), self::INVALID_GRANT_HINTS, true)) {
                $e = OAuthServerException::invalidGrant();
            }

            // Einheitliche Antwort für jedes invalid_grant (Code, Verifier, Port, Client, Refresh): weder hint noch ein
            // unterscheidbarer error_description verraten, welche Prüfung scheiterte.
            if ('invalid_grant' === $e->getErrorType()) {
                $e = OAuthServerException::invalidGrant();
                $payload = $e->getPayload();
                unset($payload['hint']);
                $e->setPayload($payload);
            }

            $response = $e->generateHttpResponse($factory->createResponse());
        } catch (\Throwable $e) {
            $this->audit->log('oauth', 'token failed: '.$e::class);

            return $this->json(500, 'server_error');
        }

        $out = (new HttpFoundationFactory())->createResponse($response);
        $out->headers->set('Cache-Control', 'no-store');

        return $out;
    }

    /**
     * Fehlt → kanonisch; sonst nach Kleinschreibung von Schema und Host und ohne Schrägstrich am Ende gleich (RFC 8707).
     */
    private function resourceMatches(mixed $resource): bool
    {
        if (null === $resource) {
            return true;
        }

        if (!\is_string($resource) || str_contains($resource, '#')) {
            return false;
        }

        $normalized = (string) preg_replace_callback('#^[a-z][a-z0-9+.-]*://[^/?]*#i', static fn (array $m): string => strtolower($m[0]), $resource);

        return rtrim($normalized, '/') === $this->resource();
    }

    /**
     * Public für den Unit-Test, der einen Code ohne Backend-Sitzung ausstellt.
     */
    public function server(): AuthorizationServer
    {
        // Leerer Kernel-Schlüssel (5.3 fällt ohne APP_SECRET auf '' zurück) wäre öffentlich: ablehnen wie RowFingerprint.
        if ('' === $this->secret) {
            throw new \RuntimeException('kernel.secret (APP_SECRET) is empty.');
        }

        $key = Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, hash_hkdf('sha256', $this->secret, 32, 'contao-agent-bridge oauth v1')));

        // league verlangt einen privaten Schlüssel; undurchsichtige Tokens signieren nichts. Darum je Anfrage im Speicher.
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if (false === $ec || !openssl_pkey_export($ec, $pem)) {
            throw new \RuntimeException('Could not create an EC key.');
        }

        $server = new AuthorizationServer($this->store, $this->store, $this->store, new CryptKey($pem, null, false), $key);
        $server->setDefaultScope(OAuthStore::SCOPE);

        $code = new LoopbackAuthCodeGrant($this->store, $this->store, new \DateInterval('PT5M'));
        $code->setRefreshTokenTTL(new \DateInterval('P30D'));
        $server->enableGrantType($code, new \DateInterval('PT1H'));

        $refresh = new ReplayAwareRefreshTokenGrant($this->store);
        $refresh->setRefreshTokenTTL(new \DateInterval('P30D'));
        $server->enableGrantType($refresh, new \DateInterval('PT1H'));

        return $server;
    }

    private function psr(Request $request): ServerRequestInterface
    {
        $factory = new Psr17Factory();

        return (new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest($request);
    }

    /**
     * Weiterleitung an die geprüfte Redirect-URI, immer mit iss (RFC 9207).
     *
     * @param array<string, string|null> $params
     */
    private function redirect(string $uri, array $params): Response
    {
        $query = http_build_query($params + ['iss' => $this->issuer], '', '&', PHP_QUERY_RFC3986);

        return new RedirectResponse($uri.(str_contains($uri, '?') ? '&' : '?').$query, 302, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function page(int $status, string|null $error, array $context = []): Response
    {
        $html = $this->twig->render('@MandraelContaoAgentBridge/oauth_authorize.html.twig', $context + ['error' => $error, 'lang' => $this->lang]);

        return new Response($html, $status, [
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
        ]);
    }

    private function json(int $status, string $error): Response
    {
        return new JsonResponse(['error' => $error], $status, ['Cache-Control' => 'no-store']);
    }

    private function assertEnabled(): void
    {
        if (!$this->mcpEnabled || !$this->oauthEnabled) {
            throw new NotFoundHttpException();
        }
    }
}
