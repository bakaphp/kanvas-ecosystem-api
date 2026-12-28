<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ConversationAgentEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use RuntimeException;

/**
 * Which of a company's agents its channels are opened under: the one its settings point at, else
 * the one of the right type, since a name setting stops matching the day the agent is renamed.
 */
class CompanySalesAgentLocatorService
{
    /** They share the sales agent's type, and not all of them are filed under a parent. */
    private const array HELPER_NAMES = ['engager', 'first message', 'follow-up', 'follow up'];

    public function __construct(
        protected readonly Apps $app,
        protected readonly Companies $company,
    ) {
    }

    public function chosenAgent(): ?Agent
    {
        $configuredName = $this->company->get(ConversationAgentEnum::NAME_SETTING->value);

        return ($configuredName !== null ? $this->named((string) $configuredName) : null)
            ?? $this->configured(ConversationAgentEnum::SETTING->value);
    }

    /**
     * The agent that writes to the customer. An agent found by name is never replaced: many companies
     * still have theirs on an older type, next to first message and follow-up helpers of this one.
     */
    public function conversationAgent(): ?Agent
    {
        $agent = $this->chosenAgent() ?? $this->named(ConversationAgentEnum::DEFAULT_NAME->value);

        if ($agent !== null) {
            return $agent;
        }

        $agent = $this->ofType(SalesAgent::class)
            ->reject(fn (Agent $agent): bool => Str::contains($agent->name, self::HELPER_NAMES, ignoreCase: true))
            ->first();

        if ($agent !== null) {
            $this->reportDaily(
                'has no sales agent under its settings, so agent ' . $agent->getId() . ' is used for its type',
                SalesAgent::class
            );

            return $agent;
        }

        // Every person saved in every app gets here: one that never set up a sales agent is not a fault.
        if ($this->company->get(ConversationAgentEnum::NAME_SETTING->value) !== null
            || $this->company->get(ConversationAgentEnum::SETTING->value) !== null) {
            $this->reportDaily('has no sales agent, so its SMS and email channels are not opened', SalesAgent::class);
        }

        return null;
    }

    /**
     * The agent that answers the team on AI Assist, never the customer. A requested id can come from a
     * client, so it counts only when it is one of the company's own active agents.
     */
    public function aiAssistAgent(int $requestedAgentId = 0): ?Agent
    {
        $agent = $this->active($requestedAgentId) ?? $this->configured(ConfigurationEnum::AI_ASSIST_AGENT_ID->value);

        if ($agent !== null) {
            return $agent;
        }

        $candidates = $this->ofType(SalesManagerAgent::class);

        if ($candidates->count() > 1) {
            $this->reportDaily(
                'has ' . $candidates->count() . ' agents of one type and no setting picks one, so the oldest is used',
                SalesManagerAgent::class
            );
        }

        return $candidates->first();
    }

    /**
     * Inactive ones too: a company whose agent is switched off keeps its conversations under it.
     */
    protected function named(string $name): ?Agent
    {
        return Agent::query()->namedIn($this->app, $this->company, $name)->first();
    }

    protected function configured(string $setting): ?Agent
    {
        return $this->active((int) $this->company->get($setting));
    }

    protected function active(int $agentId): ?Agent
    {
        return $agentId > 0 ? $this->serving()->whereKey($agentId)->first() : null;
    }

    /**
     * Oldest first, without sub-agents: they share the type of the agent they work for.
     *
     * @param class-string $handler
     *
     * @return Collection<int, Agent>
     */
    protected function ofType(string $handler): Collection
    {
        return $this->serving()
            ->ofHandler($handler)
            ->whereNull('parent_id')
            ->where('is_sub_agent', 0)
            ->get();
    }

    protected function serving(): Builder
    {
        return Agent::query()->servingCompany($this->app, $this->company)->orderBy('id');
    }

    /**
     * @param class-string $handler
     */
    protected function reportDaily(string $problem, string $handler): void
    {
        $type = class_basename($handler);
        $key = 'sales-agent-locator:' . $this->app->getId() . ':' . $this->company->getId() . ':' . $type;

        if (Cache::add($key, true, now()->addDay())) {
            report(new RuntimeException(
                'Company ' . $this->company->getId() . ' (app ' . $this->app->getId() . ') ' . $problem
                . ' [' . $type . ']'
            ));
        }
    }
}
