<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Beide READMEs nennen genau die Befehle, die das Bundle registriert (wie `contao-console list contao:agent`:
 * jede Klasse in src/Command mit #[AsCommand] wird über autoconfigure registriert).
 */
class ReadmeCommandsTest extends TestCase
{
    public function testReadmesListEveryCommand(): void
    {
        $commands = [];

        foreach (glob(__DIR__.'/../src/Command/*Command.php') as $file) {
            $class = 'Mandrael\\ContaoAgentCliBundle\\Command\\'.basename($file, '.php');

            foreach ((new \ReflectionClass($class))->getAttributes(AsCommand::class) as $attribute) {
                $commands[] = $attribute->newInstance()->name;
            }
        }

        sort($commands);
        $this->assertContains('contao:agent:record:update', $commands);

        foreach (['README.md', 'README.en.md'] as $readme) {
            preg_match_all('/contao:agent:[a-z:-]*[a-z]/', (string) file_get_contents(__DIR__.'/../'.$readme), $matches);
            $named = array_values(array_unique($matches[0]));
            sort($named);

            $this->assertSame($commands, $named, $readme);
        }
    }
}
