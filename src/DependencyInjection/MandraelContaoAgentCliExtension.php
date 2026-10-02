<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

// Klassische Extension + YamlFileLoader, damit die Registrierung auch unter Symfony 5.4 (Contao 4.13) läuft.
class MandraelContaoAgentCliExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        (new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config')))->load('services.yaml');
    }
}
