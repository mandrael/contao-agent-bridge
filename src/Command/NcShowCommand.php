<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\Service\NotificationInspector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Registriert nur mit terminal42/notification_center (MandraelContaoAgentBridgeExtension).
 */
#[AsCommand('agent:nc:show', 'Notification with messages, gateway, languages, users (forms, modules, events) and available tokens (read only).')]
class NcShowCommand extends AbstractAgentCommand
{
    public function __construct(private readonly NotificationInspector $inspector)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::OPTIONAL, 'Notification ID (tl_nc_notification)')
            ->addOption('with-text', null, InputOption::VALUE_NONE, 'Include all language fields (texts, sender, CC, BCC, attachments)')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label; the backend user needs module nc_notifications');
    }

    protected function handle(InputInterface $input): array
    {
        $id = $this->recordId($input);

        return $this->inspector->show($id, $this->operator($input), (bool) $input->getOption('with-text'));
    }
}
