<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\DependencyInjection;

use Mandrael\ContaoAgentBridgeBundle\Command\BookingListCommand;
use Mandrael\ContaoAgentBridgeBundle\DependencyInjection\MandraelContaoAgentBridgeExtension;
use Mandrael\ContaoAgentBridgeBundle\Service\MailCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Ohne inspiredminds/contao-event-registration darf keine Definition auf die Erweiterung verweisen (Container bootet).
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
            };

            $extension->load([], $container);

            // Ausgeschlossene Klassen kennt der Container nur als Merker (container.excluded), er baut sie nie.
            $services = array_filter($container->getDefinitions(), static fn ($definition): bool => !$definition->hasTag('container.excluded'));

            $this->assertSame($available, isset($services[BookingListCommand::class]));
            $this->assertTrue(isset($services[MailCounter::class]));
        }
    }
}
