<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Command;

use Mandrael\ContaoAgentBridgeBundle\Command\ContentListCommand;
use PHPUnit\Framework\TestCase;

class ContentListCommandTest extends TestCase
{
    public function testExcerpt(): void
    {
        $this->assertSame('', ContentListCommand::excerpt(null, 10));
        $this->assertSame('A & B – c', ContentListCommand::excerpt("<p>A &amp; B</p>\n\n<p>&ndash; c</p>", 50));
        $this->assertSame('Grüße…', ContentListCommand::excerpt('<b>Grüße</b> aus Wien', 5));
    }
}
