<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mcp\Actions;

use Kanvas\Connectors\Internal\Actions\EnsureOAuthReceiverAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * Find-or-create the receiver an agent's OAuth MCP connection runs through — one per (agent, server),
 * since the shared OAuthIntegrationController addresses a flow by receiver uuid. App and company come
 * from the agent, so a receiver can never pair an agent with another tenant.
 */
class CreateMcpOAuthReceiverAction
{
    public function __construct(
        private readonly Agent $agent,
        private readonly Tool $tool,
        private readonly Users $user,
        private readonly ?string $redirectUrl = null,
        private readonly ?string $serverUrl = null,
    ) {
    }

    public function execute(): ReceiverWebhook
    {
        return new EnsureOAuthReceiverAction(
            app: $this->agent->app,
            company: $this->agent->company,
            user: $this->user,
            provider: 'mcp',
            name: sprintf('MCP OAuth · %s · %s', $this->tool->name, $this->agent->name),
            description: sprintf('OAuth connection of the %s MCP server for %s.', $this->tool->name, $this->agent->name),
            identity: [
                'tool_id' => $this->tool->getId(),
                'agents_id' => $this->agent->getId(),
            ],
            // A reconnect without a redirect keeps the one the connection was made with.
            refresh: [
                ...($this->redirectUrl !== null ? ['redirect_url' => $this->redirectUrl] : []),
                'server_url' => $this->serverUrl,
            ],
        )->execute();
    }
}
