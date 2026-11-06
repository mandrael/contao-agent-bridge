<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('agent:mcp:token', 'Manages the access keys of the MCP endpoint: create (prints the key once; needs an operator whose backend user is an administrator), list, revoke (list and revoke need only console access). Never offered as an MCP tool.')]
class McpTokenCommand extends AbstractAgentCommand
{
    private const DEFAULT_DAYS = 90;

    private const MAX_DAYS = 1826;

    public function __construct(private readonly TokenStore $store, private readonly McpAudit $audit)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::OPTIONAL, 'create, list or revoke')
            ->addArgument('id', InputArgument::OPTIONAL, 'Key ID from list (revoke)')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'create: operator label the key acts as')
            ->addOption('expires', null, InputOption::VALUE_REQUIRED, \sprintf('create: expiry in UTC, YYYY-MM-DD or YYYY-MM-DDTHH:MM (default: %d days from now)', self::DEFAULT_DAYS));
    }

    protected function handle(InputInterface $input): array
    {
        $action = (string) $input->getArgument('action');

        if ('list' === $action) {
            return ['keys' => $this->store->list()];
        }

        if ('revoke' === $action) {
            $id = $this->recordId($input);
            $this->store->revoke($id);
            $this->audit->log('cli', \sprintf('key %d revoked', $id));

            return ['revoked' => $id];
        }

        if ('create' !== $action) {
            throw new AgentException('invalid_input', 'Argument "action" must be create, list or revoke.');
        }

        $operator = $this->operator($input);
        $key = $this->store->create($operator, $this->expires((string) $input->getOption('expires')));
        $this->audit->log($operator, \sprintf('key %d created', $key['id']));

        return [
            'id' => $key['id'],
            'operator' => $key['operator'],
            'prefix' => $key['prefix'],
            'expires' => gmdate('Y-m-d\TH:i:s\Z', $key['expires']),
            'token' => $key['token'],
            'note' => 'The key is shown only once and is not stored. Send it as "Authorization: Bearer <key>". Revoke it with: agent:mcp:token revoke '.$key['id'],
        ];
    }

    private function expires(string $value): int
    {
        if ('' === $value) {
            return time() + self::DEFAULT_DAYS * 86400;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $value)) {
            throw new AgentException('invalid_input', 'Option --expires must be YYYY-MM-DD or YYYY-MM-DDTHH:MM (UTC).');
        }

        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            $date = null;
        }

        // 2026-02-31 würde sonst stillschweigend der 3. März.
        if (null === $date || $date->format(10 === \strlen($value) ? 'Y-m-d' : 'Y-m-d\TH:i') !== $value) {
            throw new AgentException('invalid_input', 'Option --expires is not a valid date.');
        }

        if ($date->getTimestamp() > time() + self::MAX_DAYS * 86400) {
            throw new AgentException('invalid_input', \sprintf('Option --expires must lie within the next %d days; rotate keys instead of issuing long-lived ones.', self::MAX_DAYS));
        }

        return $date->getTimestamp();
    }
}
