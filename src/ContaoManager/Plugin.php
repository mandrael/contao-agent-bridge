<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\ContaoManager;

use Contao\CoreBundle\ContaoCoreBundle;
use Contao\ManagerPlugin\Bundle\BundlePluginInterface;
use Contao\ManagerPlugin\Bundle\Config\BundleConfig;
use Contao\ManagerPlugin\Bundle\Parser\ParserInterface;
use Contao\ManagerPlugin\Routing\RoutingPluginInterface;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpController;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthController;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthStore;
use Mandrael\ContaoAgentBridgeBundle\MandraelContaoAgentBridgeBundle;
use Symfony\Component\Config\Loader\LoaderResolverInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class Plugin implements BundlePluginInterface, RoutingPluginInterface
{
    public function getBundles(ParserInterface $parser): array
    {
        return [
            BundleConfig::create(MandraelContaoAgentBridgeBundle::class)
                ->setLoadAfter([ContaoCoreBundle::class]),
        ];
    }

    /**
     * MCP-Route nur mit agent_bridge.mcp.enabled (wirkt nach dem Neubau des Routing-Caches). Kein _scope: keine
     * Contao-Firewall (deren Request-Matcher prüfen nur _scope), _stateless und _token_check: false: keine Session, kein
     * CSRF-Cookie.
     */
    public function getRouteCollection(LoaderResolverInterface $resolver, KernelInterface $kernel): ?RouteCollection
    {
        $container = $kernel->getContainer();

        if (!$container->hasParameter('agent_bridge.mcp.enabled') || true !== $container->getParameter('agent_bridge.mcp.enabled')) {
            return null;
        }

        $collection = new RouteCollection();
        $collection->add('agent_bridge_mcp', new Route(
            '/_agent-bridge/mcp',
            ['_controller' => McpController::class, '_stateless' => true, '_token_check' => false],
            methods: ['POST', 'DELETE', 'GET'], // GET beantwortet der Controller mit 405 statt der 404 von Contaos Seitenrouter
        ));

        if (!$container->hasParameter('agent_bridge.mcp.oauth.enabled') || true !== $container->getParameter('agent_bridge.mcp.oauth.enabled')) {
            return $collection;
        }

        // Issuer = https://<host>[:port] ohne Pfad und grant_days 1..1826; sonst bricht der Bau des Routing-Caches (cache:clear) ab.
        // Bewusst hier und nicht als Compiler-Pass: Parameter aus der config.yaml der Installation sind in Extension::load()
        // nicht sichtbar. Der Fehler kommt damit beim cache:clear (auch beim Warmup), nicht beim Container-Bau.
        // Höchstens 200 Zeichen: resource (Issuer + Pfad) steht in einer varchar(255)-Spalte.
        if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#D', $issuer = (string) $container->getParameter('agent_bridge.mcp.oauth.issuer')) || \strlen($issuer) > 200) {
            throw new \InvalidArgumentException('agent_bridge.mcp.oauth.issuer must be https://<host>[:port] without path or trailing slash (at most 200 characters).');
        }

        $days = $container->getParameter('agent_bridge.mcp.oauth.grant_days');

        if (!\is_int($days) || $days < 1 || $days > OAuthStore::MAX_GRANT_DAYS) {
            throw new \InvalidArgumentException(\sprintf('agent_bridge.mcp.oauth.grant_days must be an integer between 1 and %d.', OAuthStore::MAX_GRANT_DAYS));
        }

        // Metadaten und Token-Endpunkt ohne Firewall und Sitzung; die Freigabe mit _scope backend (Contao-Login, 2FA, CSRF).
        $public = ['_stateless' => true, '_token_check' => false];
        $collection->add('agent_bridge_oauth_resource', new Route('/.well-known/oauth-protected-resource'.OAuthController::MCP_PATH, ['_controller' => OAuthController::class.'::protectedResource'] + $public, methods: ['GET']));
        $collection->add('agent_bridge_oauth_resource_root', new Route('/.well-known/oauth-protected-resource', ['_controller' => OAuthController::class.'::protectedResource'] + $public, methods: ['GET']));
        $collection->add('agent_bridge_oauth_server', new Route('/.well-known/oauth-authorization-server', ['_controller' => OAuthController::class.'::authorizationServer'] + $public, methods: ['GET']));
        $collection->add('agent_bridge_oauth_token', new Route('/_agent-bridge/oauth/token', ['_controller' => OAuthController::class.'::token'] + $public, methods: ['POST']));
        $collection->add('agent_bridge_oauth_authorize', new Route(
            $container->getParameter('contao.backend.route_prefix').'/agent-bridge/oauth/authorize',
            ['_controller' => OAuthController::class.'::authorize', '_scope' => 'backend'],
            methods: ['GET', 'POST'],
        ));

        return $collection;
    }
}
