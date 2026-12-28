<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Services;

use Baka\Enums\StateEnums;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Leads\Contracts\StopsResponseClock;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Activities\AgentReachOutActivity;
use Kanvas\Intelligence\Agents\Activities\ReachOutToNewLeadActivity;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Leads\DataTransferObject\FirstMessageSetup;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Workflows\LeadAgentFirstMessageOutreachActivity;
use Kanvas\Workflow\Rules\Models\Rule;
use Kanvas\Workflow\Rules\Models\RuleAction;

/**
 * How a company sends first messages: the agent with reach-out switched on, or a rule of its own that
 * names the agent.
 */
final class FirstMessageSetupService
{
    /** @var array<int, Collection<int, Rule>> */
    private array $rules = [];

    /** @var array<int, Agent|false> */
    private array $newLeadAgents = [];

    public function __construct(
        private readonly Apps $app
    ) {
    }

    public function isConfigured(Companies $company): bool
    {
        return $this->newLeadAgent($company) !== null
            || $this->rulesRunning($company, AgentReachOutActivity::class)->isNotEmpty()
            || $this->rulesRunning($company, LeadAgentFirstMessageOutreachActivity::class)->isNotEmpty();
    }

    /**
     * @return FirstMessageSetup|UnsentFirstMessageReasonEnum the reason when no agent can be picked
     */
    public function forLead(Lead $lead): FirstMessageSetup|UnsentFirstMessageReasonEnum
    {
        $company = $lead->company;
        $agent = $this->newLeadAgent($company);

        if ($agent !== null) {
            return new FirstMessageSetup($agent, ['lead_source_allowlist' => $agent->reachOutLeadSources()]);
        }

        $rules = $this->rulesRunning($company, AgentReachOutActivity::class)
            ->filter(fn (Rule $rule): bool => $this->agentIdOf($rule) > 0);

        if ($rules->isEmpty()) {
            return $this->rulesRunning($company, LeadAgentFirstMessageOutreachActivity::class)->isEmpty()
                ? UnsentFirstMessageReasonEnum::NO_SETUP
                : UnsentFirstMessageReasonEnum::OLD_SETUP;
        }

        $matching = $rules->filter(
            fn (Rule $rule): bool => $rule->matches($lead, ['app' => $this->app, 'company' => $company])
        );
        $rules = $matching->isNotEmpty() ? $matching : $rules;

        if ($rules->map(fn (Rule $rule): int => $this->agentIdOf($rule))->unique()->count() > 1) {
            return UnsentFirstMessageReasonEnum::SEVERAL_AGENTS;
        }

        $rule = $rules->first();
        $agent = Agent::query()
            ->servingCompany($this->app, $company)
            ->whereKey($this->agentIdOf($rule))
            ->first();

        return $agent === null
            ? UnsentFirstMessageReasonEnum::NO_SETUP
            : new FirstMessageSetup($agent, Arr::only($rule->params, ['lead_source_allowlist', 'from']));
    }

    /**
     * @return list<int> the workflow actions whose history says how a first message went
     */
    public function actionIds(Companies $company): array
    {
        return $this->rulesOf($company)
            ->flatMap(fn (Rule $rule): Collection => $rule->workflowActivities)
            ->filter(
                fn (RuleAction $step): bool => $this->runs($step, AgentReachOutActivity::class)
                    || $this->runs($step, ReachOutToNewLeadActivity::class)
                    || $this->runs($step, LeadAgentFirstMessageOutreachActivity::class)
            )
            ->map(fn (RuleAction $step): int => (int) $step->activity->actions_id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, class-string<StopsResponseClock>> the activity of each CRM the dealer answers to, by
     *                                                       workflow action id
     */
    public function responseClocks(Companies $company): array
    {
        return $this->rulesOf($company)
            ->flatMap(fn (Rule $rule): Collection => $rule->workflowActivities)
            ->filter(fn (RuleAction $step): bool => $this->runs($step, StopsResponseClock::class))
            ->mapWithKeys(fn (RuleAction $step): array => [
                (int) $step->activity->actions_id => $step->activity->action->model_name,
            ])
            ->all();
    }

    private function newLeadAgent(Companies $company): ?Agent
    {
        $agent = $this->newLeadAgents[$company->getId()] ??= Agent::forNewLeads($this->app, $company) ?? false;

        return $agent ?: null;
    }

    private function agentIdOf(Rule $rule): int
    {
        return (int) ($rule->params['agent_id'] ?? 0);
    }

    /**
     * @param class-string $activity
     * @return Collection<int, Rule>
     */
    private function rulesRunning(Companies $company, string $activity): Collection
    {
        return $this->rulesOf($company)->filter(
            fn (Rule $rule): bool => $rule->workflowActivities->contains(
                fn (RuleAction $step): bool => $this->runs($step, $activity)
            )
        );
    }

    /**
     * @param class-string $activity a class or what it implements
     */
    private function runs(RuleAction $step, string $activity): bool
    {
        return is_a((string) $step->activity?->action?->model_name, $activity, true);
    }

    /**
     * @return Collection<int, Rule>
     */
    private function rulesOf(Companies $company): Collection
    {
        return $this->rules[$company->getId()] ??= Rule::query()
            ->where('apps_id', $this->app->getId())
            ->whereIn('companies_id', [$company->getId(), AppEnums::GLOBAL_COMPANY_ID->getValue()])
            ->where('is_deleted', StateEnums::NO->getValue())
            ->with('workflowActivities.activity.action')
            ->orderBy('weight')
            ->orderBy('id')
            ->get();
    }
}
