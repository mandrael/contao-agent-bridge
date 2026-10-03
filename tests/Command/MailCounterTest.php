<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Command;

use Mandrael\ContaoAgentBridgeBundle\Command\AbstractAgentCommand;
use Mandrael\ContaoAgentBridgeBundle\Service\MailCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Schreibbefehle melden mails_triggered, mails_queued und mails_sent; im Probelauf verwirft der Zähler jede Mail (eingereiht oder sofort).
 */
class MailCounterTest extends TestCase
{
    public function testDryRunRejectsEveryMailAndCountsIt(): void
    {
        [$json, $rejected] = $this->runCommand(['--dry-run' => true]);

        $this->assertSame([true, true], $rejected);
        $this->assertSame([2, 1, 1], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
    }

    public function testRealWriteCountsWithoutRejecting(): void
    {
        [$json, $rejected] = $this->runCommand([]);

        $this->assertSame([false, false], $rejected);
        $this->assertSame([2, 1, 1], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
    }

    public function testDryRunWithoutCounterFailsClosed(): void
    {
        $tester = new CommandTester($this->command(null));

        $this->assertSame(1, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString('mail counter is missing', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{array<string, mixed>, list<bool>}
     */
    private function runCommand(array $options): array
    {
        $counter = new MailCounter();
        $command = $this->command($counter);
        $command->setMailCounter($counter);
        $tester = new CommandTester($command);

        $this->assertSame(0, $tester->execute($options));

        return [json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR), $command->rejected];
    }

    private function command(MailCounter|null $counter): AbstractAgentCommand
    {
        return new class($counter) extends AbstractAgentCommand {
            /** @var list<bool> */
            public array $rejected = [];

            public function __construct(private readonly MailCounter|null $counter)
            {
                parent::__construct('agent:test');
            }

            protected function configure(): void
            {
                $this->addWriteOptions();
            }

            protected function handle(InputInterface $input): array
            {
                foreach ([true, false] as $queued) {
                    $event = new MessageEvent(new RawMessage('x'), new Envelope(new Address('a@example.test'), [new Address('b@example.test')]), 'null://', $queued);
                    ($this->counter ?? throw new \LogicException('no counter'))($event);
                    $this->rejected[] = $event->isRejected();
                }

                return [];
            }
        };
    }
}
