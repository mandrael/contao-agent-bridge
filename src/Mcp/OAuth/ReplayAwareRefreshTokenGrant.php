<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use Psr\Http\Message\ServerRequestInterface;

/**
 * league prüft den Ablauf eines Refresh-Tokens vor isRefreshTokenRevoked(): ein verbrauchtes und inzwischen abgelaufenes Token
 * erreichte die Replay-Erkennung (Widerruf des Grants, OAuthStore::consume()) nie. Hier wird sie nachgeholt.
 */
final class ReplayAwareRefreshTokenGrant extends RefreshTokenGrant
{
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array
    {
        try {
            return parent::validateOldRefreshToken($request, $clientId);
        } catch (OAuthServerException $e) {
            if ('Token has expired' === $e->getHint()) {
                // Das Token war schon entschlüsselbar und gehört zum Client; jetzt nur noch verbrauchen beziehungsweise Replay melden.
                $data = json_decode($this->decrypt((string) $this->getRequestParameter('refresh_token', $request)), true);

                if (\is_array($data) && \is_string($data['refresh_token_id'] ?? null)) {
                    $this->refreshTokenRepository->isRefreshTokenRevoked($data['refresh_token_id']);
                }
            }

            throw $e;
        }
    }
}
