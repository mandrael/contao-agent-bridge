<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Redirect-Prüfung nach MCP/RFC 8252: Loopback (http, localhost/127.0.0.1/[::1]) mit beliebigem Port, sonst exakt und nur
 * HTTPS mit derselben Origin wie die client_id. league ignoriert den Port nur für IP-Literale, nicht für localhost.
 */
final class LoopbackAuthCodeGrant extends AuthCodeGrant
{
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
