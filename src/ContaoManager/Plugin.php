<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\ContaoManager;

use Contao\CoreBundle\ContaoCoreBundle;
use Contao\ManagerPlugin\Bundle\BundlePluginInterface;
use Contao\ManagerPlugin\Bundle\Config\BundleConfig;
use Contao\ManagerPlugin\Bundle\Parser\ParserInterface;
use Contao\ManagerPlugin\Routing\RoutingPluginInterface;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpController;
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

        return $collection;
    }
}
