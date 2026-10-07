<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * Undurchsichtiges Access-Token: "abo_" + league-Kennung (80 Hex-Zeichen, 320 Bit Zufall). Gespeichert wird nur SHA-256 der
 * Kennung (OAuthStore); kein JWT, der private Schlüssel von league bleibt ungenutzt.
 */
final class OAuthAccessToken implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    public const PREFIX = 'abo_';

    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
    }

    public function toString(): string
    {
        return self::PREFIX.$this->getIdentifier();
    }
}
