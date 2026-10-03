<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Command;

use Mandrael\ContaoAgentBridgeBundle\Command\SkillCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class SkillCommandTest extends TestCase
{
    public function testPrintsGermanGuideWithVersionHeader(): void
    {
        $tester = new CommandTester(new SkillCommand());

        $this->assertSame(0, $tester->execute([]));
        $lines = explode("\n", $tester->getDisplay());
        $this->assertMatchesRegularExpression('/^contao-agent-bridge \S+ \| Contao \S+ \| de$/', $lines[0]);
        $this->assertSame('', $lines[1]);
        $this->assertSame(rtrim((string) file_get_contents(__DIR__.'/../../SKILL.md')), rtrim(implode("\n", \array_slice($lines, 2))));
    }

    public function testEnglishAndJsonEnvelope(): void
    {
        $tester = new CommandTester(new SkillCommand());

        $this->assertSame(0, $tester->execute(['--lang' => 'en', '--format' => 'json']));
        $json = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['ok', 'en'], [$json['status'], $json['lang']]);
        $this->assertSame(file_get_contents(__DIR__.'/../../SKILL.en.md'), $json['skill']);
        $this->assertNotSame('', $json['bundle_version']);
        $this->assertNotSame('', $json['contao_version']);
    }

    public function testRejectsUnknownOptions(): void
    {
        $tester = new CommandTester(new SkillCommand());

        foreach ([['--lang' => '../etc/passwd'], ['--format' => 'xml']] as $options) {
            $this->assertSame(2, $tester->execute($options));
            $this->assertSame('invalid_input', json_decode($tester->getDisplay(), true)['code']);
        }
    }
}
