<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\TemplateSwitch;
use PHPUnit\Framework\TestCase;

class TemplateSwitchTest extends TestCase
{
    public function testEvaluate(): void
    {
        $now = 1_800_000_000;
        $day = 86400;
        $eval = static fn (mixed $value, bool $config = false): array => TemplateSwitch::evaluate($value, $config, $now);

        $this->assertSame(['enabled' => false, 'until' => null, 'source' => null], $eval(null));
        $this->assertSame(['enabled' => false, 'until' => null, 'source' => null], $eval(''));
        $this->assertSame(['enabled' => true, 'until' => date('c', $now + $day), 'source' => 'settings'], $eval($now + $day));
        $this->assertTrue($eval((string) ($now + 7 * $day))['enabled']);
        $this->assertSame('more than 7 days ahead', $eval($now + 7 * $day + 1)['note']);
        $this->assertFalse($eval($now + 7 * $day + 1)['enabled']);
        $this->assertSame('expired', $eval($now)['note']);
        $this->assertFalse($eval($now - 1)['enabled']);
        $this->assertSame(['enabled' => false, 'until' => null, 'source' => 'settings', 'note' => 'invalid value'], $eval('morgen'));
        $this->assertFalse($eval(true)['enabled']);

        // Aus contao.localconfig (config.yaml) immer aus, auch mit gültigem Zeitpunkt.
        $config = $eval($now + $day, true);
        $this->assertSame([false, 'config', date('c', $now + $day)], [$config['enabled'], $config['source'], $config['until']]);
    }
}
