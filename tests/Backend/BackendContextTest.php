<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Contao\CoreBundle\Csrf\MemoryTokenStorage;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\BackendContext;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class BackendContextTest extends TestCase
{
    public function testUnknownOperatorIsDenied(): void
    {
        $this->expectExceptionObject(new AgentException('denied', 'Operator "nobody" is not allowed (agent_bridge.operators).'));

        $this->context('contao_backend')->enter('nobody', []);
    }

    public function testForeignFirewallContextFailsClosed(): void
    {
        try {
            $this->context('main')->enter('claude', ['do' => 'article']);
            $this->fail('The guard must reject a foreign firewall context.');
        } catch (AgentException $e) {
            $this->assertSame('denied', $e->errorCode);
            $this->assertSame(3, $e->exitCode());
        }
    }

    public function testBackendFirewallContextIsAccepted(): void
    {
        $request = $this->context('contao_backend')->enter('claude', ['do' => 'article', 'id' => 5]);

        $this->assertSame('backend', $request->attributes->get('_scope'));
        $this->assertSame('article', $request->query->get('do'));
        $this->assertSame('contao-agent-bridge/claude', $request->headers->get('User-Agent'));
        $this->assertSame('contao_backend', $request->getSession()->getBag('contao_backend')->getName());
    }

    private function context(string $firewallContext): BackendContext
    {
        $user = $this->createStub(BackendUser::class);
        $user->method('getRoles')->willReturn(['ROLE_USER']);

        $provider = $this->createStub(UserProviderInterface::class);
        $provider->method('loadUserByIdentifier')->willReturn($user);

        $storage = new TokenStorage();

        $security = $this->createStub(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('fw', 'checker', null, true, false, null, $firewallContext));
        $security->method('getUser')->willReturnCallback(static fn () => $storage->getToken()?->getUser());

        $scopeMatcher = $this->createStub(ScopeMatcher::class);
        $scopeMatcher->method('isBackendRequest')->willReturnCallback(static fn ($request) => 'backend' === $request->attributes->get('_scope'));

        return new BackendContext(
            new RequestStack(),
            $storage,
            $security,
            $this->createStub(ContaoFramework::class),
            $provider,
            $this->createStub(UserCheckerInterface::class),
            $scopeMatcher,
            $this->createStub(ContaoCsrfTokenManager::class),
            new MemoryTokenStorage(),
            ['claude' => 'agent'],
        );
    }
}
