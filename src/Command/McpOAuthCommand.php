<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth\OAuthStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('agent:mcp:oauth', 'Manages the OAuth grants of the MCP endpoint (given in the backend by administrators): list, revoke (both need only console access, no administrator check). Revoking takes effect at once on access and refresh tokens. Never offered as an MCP tool.')]
class McpOAuthCommand extends AbstractAgentCommand
{
    public function __construct(private readonly OAuthStore $store)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::OPTIONAL, 'list or revoke')
            ->addArgument('grant_id', InputArgument::OPTIONAL, 'Grant ID from list (revoke)');
    }

    protected function handle(InputInterface $input): array
    {
        $action = (string) $input->getArgument('action');

        if ('list' === $action) {
            return ['grants' => $this->store->listGrants()];
        }

        if ('revoke' !== $action) {
            throw new AgentException('invalid_input', 'Argument "action" must be list or revoke.');
        }

        $id = $this->requireArgument($input, 'grant_id', '/^[0-9a-f]{32}$/D');

        if (!$this->store->grantExists($id)) {
            throw new AgentException('not_found', \sprintf('Grant %s does not exist.', $id));
        }

        $this->store->revokeGrant($id, 'cli');

        return ['revoked' => $id];
    }
}
