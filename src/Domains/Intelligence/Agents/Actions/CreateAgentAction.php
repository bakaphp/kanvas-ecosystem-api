<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Illuminate\Support\Str;
use Kanvas\Connectors\Mailgun\Jobs\ProvisionAgentMailboxJob;
use Kanvas\Connectors\Mailgun\Services\AgentMailboxService;
use Kanvas\Intelligence\Agents\DataTransferObject\Agent;
use Kanvas\Intelligence\Agents\Models\Agent as AgentModel;
use Kanvas\NervousSystem\Capability\Actions\CreateToolAction;
use Kanvas\NervousSystem\Capability\DataTransferObject\Tool as ToolData;
use Kanvas\NervousSystem\Capability\Enums\ToolTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Tool;

class CreateAgentAction
{
    public function __construct(
        public Agent $agent
    ) {
    }

    public function execute(): AgentModel
    {
        $agent = AgentModel::updateOrCreate([
            'apps_id' => $this->agent->app->id,
            'companies_id' => $this->agent->company->id,
            'user_id' => $this->agent->user->id,
            'created_by_users_id' => $this->agent->createdBy?->id ?? $this->agent->user->id,
            'agent_type_id' => $this->agent->agentType->id,
            'agent_model_id' => $this->agent->agentModel?->id ?? null,
            'agent_llm_config_id' => $this->agent->agentLlmConfig?->getId(),
            'name' => $this->agent->name,
            'public_name' => $this->agent->publicName,
            'role' => $this->agent->role,
            'is_active' => $this->agent->is_active,
            'description' => $this->agent->description,
            'config' => $this->agent->config,
            'company_task_list_id' => $this->agent->task?->id ?? null,
            'soul' => $this->agent->soul,
            'instructions' => $this->agent->instructions,
            'output_format' => $this->agent->outputFormat,
            'identity' => $this->agent->identity,
            'user_context' => $this->agent->userContext,
            'tools_config' => $this->agent->toolsConfig,
            'voice_config' => $this->agent->voiceConfig,
            'sms_config' => $this->agent->smsConfig,
            'whatsapp_config' => $this->agent->whatsappConfig,
            'reach_out_config' => $this->agent->reachOutConfig,
            'parent_id' => $this->agent->parentAgent?->getId(),
            'is_sub_agent' => $this->agent->isSubAgent,
            'deployment_status' => 'pending',
        ]);

        if ($this->agent->communicationChannel) {
            $agent->communicationChannels()->sync($this->agent->communicationChannel);
        }

        if ($this->agent->isSubAgent) {
            $this->ensureSubAgentTool($agent);
        }

        if ($this->agent->tools !== null && $this->agent->tools !== []) {
            $agent->selectedTools()->sync(
                array_map(fn (Tool $tool): int => $tool->getId(), $this->agent->tools)
            );
        } elseif ($agent->selectedTools()->doesntExist()) {
            $agent->selectedTools()->sync(
                $this->agent->agentType->tools()->pluck('id')->all()
            );
        }

        // An internal teammate is born with its own email address, the way a new hire is. Gated
        // inside the service: customer-facing personas and sub-agents get none, and a company
        // without a Mailgun domain is skipped rather than failed.
        if ($agent->wasRecentlyCreated && new AgentMailboxService()->shouldAutoProvision($agent)) {
            ProvisionAgentMailboxJob::dispatch($agent);
        }

        return $agent;
    }

    private function ensureSubAgentTool(AgentModel $agent): void
    {
        $exists = Tool::query()
            ->where('agents_id', $agent->getId())
            ->exists();

        if ($exists) {
            return;
        }

        $framework = $this->agent->agentType->provider ?? 'laravel';

        $tool = new CreateToolAction(new ToolData(
            app: $this->agent->app,
            name: Str::slug($agent->name),
            description: $agent->summary(),
            frameworks: [$framework],
            toolType: ToolTypeEnum::SUB_AGENT,
        ))->execute();

        $tool->update(['agents_id' => $agent->getId()]);
    }
}
