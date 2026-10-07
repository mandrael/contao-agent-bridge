<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * Öffentlicher Client aus einem geprüften Client ID Metadata Document (CIMD).
 */
final class OAuthClient implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    /**
     * @param non-empty-string $id
     * @param list<string>     $redirectUris
     */
    public function __construct(string $id, string $name, array $redirectUris)
    {
        $this->setIdentifier($id);
        $this->name = $name;
        $this->redirectUri = $redirectUris;
        $this->isConfidential = false;
    }

    public function supportsGrantType(string $grantType): bool
    {
        return \in_array($grantType, ['authorization_code', 'refresh_token'], true);
    }
}
