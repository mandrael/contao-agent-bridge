<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Redirect-Prüfung nach MCP/RFC 8252: Loopback (http, localhost/127.0.0.1/[::1]) mit beliebigem Port, sonst exakt und nur
 * HTTPS mit derselben Origin wie die client_id. league ignoriert den Port nur für IP-Literale, nicht für localhost.
 */
final class LoopbackAuthCodeGrant extends AuthCodeGrant
{
    /**
     * league prüft den Ablauf eines Codes vor isAuthCodeRevoked(): ein eingelöster, inzwischen abgelaufener Code erreichte die
     * Replay-Erkennung (Widerruf der Freigabe, OAuthStore::consume()) nie. Hier wird sie nachgeholt (wie ReplayAwareRefreshTokenGrant).
     */
    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, \DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        try {
            return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
        } catch (OAuthServerException $e) {
            if ('Authorization code has expired' === $e->getHint() && $this->authCodeRepository instanceof OAuthStore) {
                // Nur lesen, nicht verbrauchen: ein nie eingelöster abgelaufener Code widerruft nichts.
                $data = json_decode($this->decrypt((string) $this->getRequestParameter('code', $request)), true);

                if (\is_array($data) && \is_string($data['auth_code_id'] ?? null)) {
                    $this->authCodeRepository->revokeGrantIfCodeReused($data['auth_code_id']);
                }
            }

            throw $e;
        }
    }

    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        if (!self::allowed($redirectUri, (array) $client->getRedirectUri(), $client->getIdentifier())) {
            throw OAuthServerException::invalidClient($request);
        }
    }

    /**
     * @param array<string> $registered
     */
    public static function allowed(string $uri, array $registered, string $clientId): bool
    {
        $u = parse_url($uri);

        if (false === $u || isset($u['user']) || isset($u['pass']) || isset($u['fragment']) || !isset($u['scheme'], $u['host'])) {
            return false;
        }

        if ('http' === $u['scheme'] && \in_array($u['host'], ['localhost', '127.0.0.1', '[::1]'], true)) {
            $withoutPort = 'http://'.$u['host'].($u['path'] ?? '').(isset($u['query']) ? '?'.$u['query'] : '');

            return \in_array($withoutPort, $registered, true);
        }

        $c = parse_url($clientId);

        return 'https' === $u['scheme'] && \in_array($uri, $registered, true) && \is_array($c) && strtolower($c['host'] ?? '') === strtolower($u['host']) && ($c['port'] ?? 443) === ($u['port'] ?? 443);
    }
}
