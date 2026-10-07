<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * Scope (mcp, offline_access) oder Benutzer im Sinn von league; als Benutzer steht hier die öffentliche Grant-Kennung.
 */
final class OAuthId implements ScopeEntityInterface, UserEntityInterface
{
    /**
     * @param non-empty-string $id
     */
    public function __construct(private readonly string $id)
    {
    }

    public function getIdentifier(): string
    {
        return $this->id;
    }

    public function jsonSerialize(): string
    {
        return $this->id;
    }
}
