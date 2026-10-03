<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\DependencyInjection;

use Mandrael\ContaoAgentBridgeBundle\Command\BookingListCommand;
use Mandrael\ContaoAgentBridgeBundle\Command\NcCheckCommand;
use Mandrael\ContaoAgentBridgeBundle\Command\NcShowCommand;
use Mandrael\ContaoAgentBridgeBundle\Service\NotificationInspector;
use Mandrael\ContaoAgentBridgeBundle\Service\NotificationUsages;
use Mandrael\ContaoAgentBridgeBundle\DependencyInjection\MandraelContaoAgentBridgeExtension;
use Mandrael\ContaoAgentBridgeBundle\Service\MailCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Ohne inspiredminds/contao-event-registration bzw. terminal42/notification_center darf keine Definition auf die
 * Erweiterung verweisen (Container bootet); der Löschschutz (NotificationUsages) kommt ohne sie aus.
 */
class MandraelContaoAgentBridgeExtensionTest extends TestCase
{
    public function testBookingCommandOnlyWithTheExtension(): void
    {
        foreach ([true, false] as $available) {
            $container = new ContainerBuilder();

            $extension = new class($available) extends MandraelContaoAgentBridgeExtension {
                public function __construct(private readonly bool $available)
                {
                }

                protected function hasBooking(): bool
                {
                    return $this->available;
                }

                protected function hasNotificationCenter(): bool
                {
                    return $this->available;
                }
            };

            $extension->load([], $container);

            // Ausgeschlossene Klassen kennt der Container nur als Merker (container.excluded), er baut sie nie.
            $services = array_filter($container->getDefinitions(), static fn ($definition): bool => !$definition->hasTag('container.excluded'));

            $this->assertSame($available, isset($services[BookingListCommand::class]));

            foreach ([NcShowCommand::class, NcCheckCommand::class, NotificationInspector::class] as $class) {
                $this->assertSame($available, isset($services[$class]), $class);
            }

            $this->assertTrue(isset($services[NotificationUsages::class]));
            $this->assertTrue(isset($services[MailCounter::class]));
        }
    }
}
