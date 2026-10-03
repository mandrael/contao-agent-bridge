<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\DependencyInjection;

use InspiredMinds\ContaoEventRegistration\EventRegistration;
use Mandrael\ContaoAgentBridgeBundle\Command\BookingListCommand;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

class MandraelContaoAgentBridgeExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        (new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config')))->load('services.yaml');

        // Fachbefehle für Erweiterungen nur, wenn die Erweiterung installiert ist; sonst bootet die Bridge ohne sie.
        if ($this->hasBooking()) {
            $container->register(BookingListCommand::class)->setAutowired(true)->setAutoconfigured(true);
        }
    }

    protected function hasBooking(): bool
    {
        return class_exists(EventRegistration::class);
    }
}
