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
#[AsCommand('agent:nc:check', 'Checks notifications without sending: unknown or unverified tokens, missing language, fallback, recipients or gateway, hidden messages, type mismatches and dangling references (read only, exit 0 with findings).')]
class NcCheckCommand extends AbstractAgentCommand
{
    public function __construct(private readonly NotificationInspector $inspector)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::OPTIONAL, 'Notification ID (tl_nc_notification); without it all notifications')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label; the backend user needs module nc_notifications');
    }

    protected function handle(InputInterface $input): array
    {
        $id = null === $input->getArgument('id') ? null : $this->recordId($input);

        return $this->inspector->check($id, $this->operator($input));
    }
}
