<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\MessageEvent;

/**
 * Zählt die Mails, die ein Schreibbefehl auslöst (z. B. Notification Center beim Nachrücken von der Warteliste):
 * eingereiht (Messenger) oder sofort an den Transport übergeben. Nur Anzahlen, nie Adressen oder Inhalte.
 * Andere Versandwege (eigener Transport ohne Dispatcher, eigene Gateways) sieht er nicht.
 * Im Probelauf verwirft er jede Mail, bevor sie eingereiht oder versendet wird; gezählt wird sie trotzdem.
 */
#[AsEventListener(priority: 1024)]
class MailCounter
{
    private int $queued = 0;

    private int $sent = 0;

    private bool $blocked = false;

    public function __invoke(MessageEvent $event): void
    {
        if ($this->blocked) {
            $event->reject();
        }

        $event->isQueued() ? ++$this->queued : ++$this->sent;
    }

    public function block(): void
    {
        $this->blocked = true;
    }

    /**
     * Ausgelöste Versuche, gezählt vor Routing und Versand: queued = an den Messenger übergeben, sent = direkt an den
     * Transport übergeben (ob der Versand gelingt, sieht der Zähler nicht); triggered = Summe. Mit Routing auf sync
     * zählt eine Mail in beiden. Nur Mails über den Symfony Mailer mit Event-Dispatcher werden erfasst.
     *
     * @return array{mails_triggered: int, mails_queued: int, mails_sent: int}
     */
    public function counts(): array
    {
        return ['mails_triggered' => $this->queued + $this->sent, 'mails_queued' => $this->queued, 'mails_sent' => $this->sent];
    }
}
