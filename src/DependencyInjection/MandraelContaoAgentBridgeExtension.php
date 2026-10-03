<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\DependencyInjection;

use InspiredMinds\ContaoEventRegistration\EventRegistration;
use Mandrael\ContaoAgentBridgeBundle\Command\BookingListCommand;
use Mandrael\ContaoAgentBridgeBundle\Command\NcCheckCommand;
use Mandrael\ContaoAgentBridgeBundle\Command\NcShowCommand;
use Mandrael\ContaoAgentBridgeBundle\Service\NotificationInspector;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;
use Terminal42\NotificationCenterBundle\NotificationCenter;

class MandraelContaoAgentBridgeExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        (new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config')))->load('services.yaml');

        // Fachbefehle für Erweiterungen nur, wenn die Erweiterung installiert ist; sonst bootet die Bridge ohne sie.
        if ($this->hasBooking()) {
            $container->register(BookingListCommand::class)->setAutowired(true)->setAutoconfigured(true);
        }

        if ($this->hasNotificationCenter()) {
            foreach ([NotificationInspector::class, NcShowCommand::class, NcCheckCommand::class] as $class) {
                $container->register($class)->setAutowired(true)->setAutoconfigured(true);
            }
        }
    }

    protected function hasNotificationCenter(): bool
    {
        return class_exists(NotificationCenter::class);
    }

    protected function hasBooking(): bool
    {
        return class_exists(EventRegistration::class);
    }
}
