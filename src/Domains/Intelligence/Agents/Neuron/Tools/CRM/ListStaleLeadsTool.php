<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Lists open leads (named open status) with little recent movement so the agent can propose who to
 * follow up on. "Movement" is proxied by leads.updated_at — the last time the lead record itself
 * changed (edit, disposition, stage move). The last follow-up touch and its count are surfaced per
 * lead so the agent can tell "no update in 12 days AND we never followed up" from "old update but
 * nudged yesterday". Company-wide by design — an internal-teammate capability, not for the
 * customer-facing prospect surface (see Agents/CLAUDE.md audience rule).
 */
#[AgentTool(name: 'List Stale Leads', category: 'crm', readOnly: true)]
class ListStaleLeadsTool extends Tool
{
    use HasKanvasContext;

    protected string $name = 'list_stale_leads';

    protected ?string $description = 'Lists open leads with little recent movement (no record update in the last N days) so you '
        . 'can summarize who needs a follow-up. Returns each lead\'s contact, owner, pipeline stage, days '
        . 'since last update, follow-up count and last follow-up date, and whether it was handed off to a '
        . 'human. Use this for "which leads are cold", "who should I follow up with", or "open leads with '
        . 'no movement". Filter by owner name/email to scope to one rep\'s pipeline. Leads idle longer than '
        . 'max_idle_days (default 90) are left out as abandoned; raise it only when asked for older leads.';

    private const int DEFAULT_MAX_IDLE_DAYS = 90;

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'idle_days',
                type: PropertyType::INTEGER,
                description: 'Only include leads with no update in at least this many days. Defaults to 7.',
                required: false,
            ),
            new ToolProperty(
                name: 'max_idle_days',
                type: PropertyType::INTEGER,
                description: 'Leave out leads with no update in more than this many days (long-abandoned leads). '
                    . 'Defaults to 90. Raise it when the user asks for older leads.',
                required: false,
            ),
            new ToolProperty(
                name: 'owner',
                type: PropertyType::STRING,
                description: 'Filter to a lead owner (sales rep) by partial name or email. Omit for all owners.',
                required: false,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max leads to return, stalest first. Defaults to 25, max 100.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?int $idle_days = null,
        ?string $owner = null,
        ?int $limit = null,
        ?int $tenant_company_id = null,
        ?int $max_idle_days = null,
    ): array {
        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        $idleDays = max(0, $idle_days ?? 7);
        $maxIdleDays = max($idleDays, $max_idle_days ?? self::DEFAULT_MAX_IDLE_DAYS);
        $limit = max(1, min(100, $limit ?? 25));
        $now = Carbon::now();
        $cutoff = $now->copy()->subDays($idleDays);
        $oldest = $now->copy()->subDays($maxIdleDays);

        $scope = $this->auditedReadScope();

        $leads = Lead::query()
            ->fromApp($this->app)
            ->fromCompany($scope)
            ->notDeleted()
            ->hasOpenLeadStatus($scope)
            ->whereBetween('updated_at', [$oldest, $cutoff])
            ->when($owner !== null && $owner !== '', function ($q) use ($owner): void {
                // owner is a Users relation on the `ecosystem` connection — resolve ids first
                // instead of whereHas(), which would try to join `users` on the `crm` connection.
                $ownerIds = Users::query()
                    ->where(
                        fn ($o) => $o->where('firstname', 'like', '%' . $owner . '%')
                            ->orWhere('lastname', 'like', '%' . $owner . '%')
                            ->orWhere('email', 'like', '%' . $owner . '%'),
                    )
                    ->pluck('id');

                $q->whereIn('leads_owner_id', $ownerIds);
            })
            ->with(['owner', 'people', 'stage'])
            ->orderBy('updated_at')
            ->limit($limit)
            ->get();

        return [
            'count' => $leads->count(),
            'idle_days_threshold' => $idleDays,
            'max_idle_days' => $maxIdleDays,
            'leads' => $leads->map(function (Lead $lead) use ($now): array {
                $lastFollowUp = $lead->getFollowUpLastAt();

                return [
                    'lead_id' => $lead->getId(),
                    'title' => $lead->title,
                    'contact' => $lead->people?->getName(),
                    'owner' => $lead->owner
                        ? trim($lead->owner->firstname . ' ' . $lead->owner->lastname)
                        : null,
                    'stage' => $lead->stage?->name,
                    'last_updated' => $lead->updated_at?->toDateString(),
                    'days_since_last_update' => $lead->updated_at
                        ? (int) $lead->updated_at->diffInDays($now)
                        : null,
                    'follow_up_count' => $lead->getFollowUpStateCount(),
                    'last_follow_up_at' => $lastFollowUp?->toIso8601String(),
                    'follow_up_exhausted' => $lead->isFollowUpExhausted(),
                    'is_handed_off' => (bool) ($lead->get(ConfigurationEnum::AGENT_HAND_OFF->value) ?? false),
                    ...$this->tenantLabel($lead),
                ];
            })->all(),
            ...$this->tenantScopeSummary(),
        ];
    }
}
