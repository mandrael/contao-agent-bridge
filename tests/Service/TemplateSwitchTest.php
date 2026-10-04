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

    public function testReadFreshSeesTheCurrentFileAndKeepsTheLoadedConfig(): void
    {
        $file = sys_get_temp_dir().'/lc-'.bin2hex(random_bytes(6)).'.php';
        $saved = $GLOBALS['TL_CONFIG'] ?? null;
        $GLOBALS['TL_CONFIG'] = ['loaded' => 'x', TemplateSwitch::KEY => '1'];

        try {
            file_put_contents($file, "<?php\n\$GLOBALS['TL_CONFIG']['other'] = 'y';\n\$GLOBALS['TL_CONFIG']['".TemplateSwitch::KEY."'] = 1800000000;\n");
            $this->assertSame(1800000000, TemplateSwitch::readFresh($file));

            // Widerruf: dieselbe Datei geleert, der nächste Aufruf sieht es (kein Zwischenspeicher).
            file_put_contents($file, "<?php\n\$GLOBALS['TL_CONFIG']['".TemplateSwitch::KEY."'] = '';\n");
            $this->assertSame('', TemplateSwitch::readFresh($file));
            $this->assertNull(TemplateSwitch::readFresh($file.'.missing'));

            // Contaos geladene Konfiguration bleibt unberührt.
            $this->assertSame(['loaded' => 'x', TemplateSwitch::KEY => '1'], $GLOBALS['TL_CONFIG']);
        } finally {
            if (null === $saved) {
                unset($GLOBALS['TL_CONFIG']);
            } else {
                $GLOBALS['TL_CONFIG'] = $saved;
            }
            @unlink($file);
        }
    }
}
