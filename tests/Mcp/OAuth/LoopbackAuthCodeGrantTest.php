<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp\OAuth;

use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\LoopbackAuthCodeGrant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoopbackAuthCodeGrantTest extends TestCase
{
    private const CID = 'https://claude.ai/oauth/claude-code-client-metadata';

    private const REGISTERED = ['http://localhost/callback', 'http://127.0.0.1/callback', 'https://claude.ai/api/mcp/auth_callback'];

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function uris(): iterable
    {
        yield 'localhost mit Port' => ['http://localhost:51603/callback', true];
        yield '127.0.0.1 mit Port' => ['http://127.0.0.1:5555/callback', true];
        yield 'localhost ohne Port' => ['http://localhost/callback', true];
        yield 'fremder Pfad' => ['http://localhost:3118/evil', false];
        yield 'https gleiche Origin, registriert' => ['https://claude.ai/api/mcp/auth_callback', true];
        yield 'https fremde Origin' => ['https://evil.example/api/mcp/auth_callback', false];
        yield 'http außerhalb Loopback' => ['http://claude.ai/api/mcp/auth_callback', false];
        yield 'Userinfo' => ['http://user@localhost:1/callback', false];
        yield 'Fragment' => ['http://localhost:1/callback#x', false];
        yield 'anderer Loopback-Host nicht registriert' => ['http://[::1]:1/callback', false];
    }

    #[DataProvider('uris')]
    public function testRedirectRules(string $uri, bool $allowed): void
    {
        self::assertSame($allowed, LoopbackAuthCodeGrant::allowed($uri, self::REGISTERED, self::CID));
    }
}
