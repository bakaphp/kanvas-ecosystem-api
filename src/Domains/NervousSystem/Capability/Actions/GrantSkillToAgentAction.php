<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Models\AgentSkill;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Kanvas\Users\Models\Users;

/**
 * Invariants: the skill's `frameworks` include the agent's `agent_type.provider`; the skill is
 * app-wide or the agent's own company's; an agent holds at most AgentSkill::MAX_ACTIVE_PER_AGENT.
 */
class GrantSkillToAgentAction
{
    public function __construct(
        protected readonly Agent $agent,
        protected readonly Skill $skill,
        protected readonly ?int $grantedByUserId = null,
        protected readonly ?Carbon $expiresAt = null,
        protected readonly ?array $config = null,
    ) {
    }

    public function execute(): AgentSkill
    {
        $this->validateProviderCompatibility();
        $this->validateAvailability();

        $grant = DB::connection('intelligence')->transaction(function (): AgentSkill {
            // The cap is a count, and two grants counting at once would both see room; the agent row
            // serializes them. Agents live on this connection too.
            Agent::query()->whereKey($this->agent->getId())->lockForUpdate()->first();

            $existing = AgentSkill::query()
                ->where('agent_id', $this->agent->getId())
                ->where('skill_id', $this->skill->getId())
                ->where('is_deleted', 0)
                ->first();

            $this->validateRoomForAnotherSkill();

            $grant = $existing instanceof AgentSkill ? $existing : new AgentSkill();
            if (! $existing instanceof AgentSkill) {
                $grant->apps_id = $this->agent->apps_id;
                $grant->companies_id = $this->agent->companies_id;
                $grant->agent_id = $this->agent->getId();
                $grant->skill_id = $this->skill->getId();
            }
            $grant->is_active = true;
            $grant->granted_by_users_id = $this->grantedByUserId;
            $grant->granted_at = Carbon::now();
            $grant->expires_at = $this->expiresAt;
            $grant->config = $this->config;
            $grant->saveOrFail();

            $grant->emitLedgerEvent('skill.granted', payload: [
                'agent_id' => $grant->agent_id,
                'skill_id' => $grant->skill_id,
                'skill_name' => $this->skill->name,
                'expires_at' => $this->expiresAt?->toIso8601String(),
            ]);

            return $grant;
        });

        $this->enableDeclaredTools();

        return $grant;
    }

    private function validateProviderCompatibility(): void
    {
        $provider = $this->agent->type?->provider ?? null;

        if ($provider === null) {
            return;
        }

        /** @var array<int, string> $skillFrameworks */
        $skillFrameworks = $this->skill->frameworks;

        if (! in_array($provider, $skillFrameworks, true)) {
            throw new ValidationException(sprintf(
                'Skill "%s" does not support framework "%s". Supported: %s',
                $this->skill->name,
                $provider,
                implode(', ', $skillFrameworks),
            ));
        }
    }

    private function validateAvailability(): void
    {
        if (! $this->skill->isAvailableTo($this->agent)) {
            throw new ValidationException(sprintf(
                'Skill "%s" belongs to another company and cannot be granted to this agent.',
                $this->skill->name,
            ));
        }
    }

    private function validateRoomForAnotherSkill(): void
    {
        $held = AgentSkill::query()
            ->where('agent_id', $this->agent->getId())
            ->where('skill_id', '!=', $this->skill->getId())
            ->active()
            ->notExpired()
            ->count();

        if ($held >= AgentSkill::MAX_ACTIVE_PER_AGENT) {
            throw new ValidationException(sprintf(
                'This agent already holds %d skills, the most it can. Revoke one before granting "%s".',
                AgentSkill::MAX_ACTIVE_PER_AGENT,
                $this->skill->name,
            ));
        }
    }

    private function enableDeclaredTools(): void
    {
        $names = $this->skill->declaredTools();
        if ($names === []) {
            return;
        }

        $tools = Tool::query()
            ->fromAppOrGlobal($this->agent->app)
            ->active()
            ->whereIn('name', $names)
            ->orderByDesc('apps_id')
            ->get()
            ->unique('name')
            ->keyBy('name');

        $unavailable = array_values(array_diff($names, $tools->keys()->all()));
        foreach ($tools as $tool) {
            try {
                new SetAgentToolAction(
                    agent: $this->agent,
                    tool: $tool,
                    enabled: true,
                    actor: $this->grantedByUserId === null
                        ? null
                        : Users::query()->find($this->grantedByUserId),
                )->execute();
            } catch (ValidationException $exception) {
                $unavailable[] = $tool->name;
                Log::warning('A skill tool could not be enabled for its agent.', [
                    'agent_id' => $this->agent->getId(),
                    'skill_name' => $this->skill->name,
                    'tool_name' => $tool->name,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        if ($unavailable !== []) {
            Log::warning('A skill declares tools that are unavailable to its agent.', [
                'agent_id' => $this->agent->getId(),
                'skill_name' => $this->skill->name,
                'tool_names' => $unavailable,
            ]);
        }
    }
}
