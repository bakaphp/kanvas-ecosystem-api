<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\MatchesNameTerms;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesUpdatedWindow;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Company-wide by design, so internal agents only: a prospect must never see other customers' leads
 * (see Agents/CLAUDE.md audience rule).
 */
#[AgentTool(name: 'List Handoffs', category: 'crm', readOnly: true)]
class ListHandoffsTool extends Tool
{
    use HasKanvasContext;
    use LinksRecordsToAdmin;
    use MatchesNameTerms;
    use ResolvesUpdatedWindow;

    protected string $name = 'list_handoffs';

    protected ?string $description = 'Lists the leads the AI handed off to the team in a period, newest first: when, '
        . 'why, a summary and who got it. Use it for "have we had any handoffs today?" or "what was handed off to <rep> this week?". '
        . 'Your ledger and knowledge base do not hold handoffs. total_matching is the full count. is_repeat '
        . 'means the lead was already handed off before and the team was notified again.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'handed_off_since',
                type: PropertyType::STRING,
                description: '"today" (default), "yesterday", "this_week", "last_7_days", "this_month", '
                    . '"last_30_days", or a YYYY-MM-DD date, in the company timezone.',
                required: false,
            ),
            new ToolProperty(
                name: 'handed_off_until',
                type: PropertyType::STRING,
                description: 'Last day to include (YYYY-MM-DD). Omit for up to now.',
                required: false,
            ),
            new ToolProperty(
                name: 'rep',
                type: PropertyType::STRING,
                description: 'Only handoffs that went to this person (name or email). Omit for the whole team.',
                required: false,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max leads to list. Defaults to 25, max 100.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?string $handed_off_since = null,
        ?string $handed_off_until = null,
        ?string $rep = null,
        ?int $limit = null,
        ?int $tenant_company_id = null,
    ): array {
        if ($this->isCustomerSurface()) {
            return ['status' => 'error', 'message' => 'Handoffs are internal to the team and cannot be read here.'];
        }

        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        $since = trim((string) $handed_off_since);
        $until = trim((string) $handed_off_until);
        $window = $this->resolveUpdatedWindow(
            $since === '' && $until === '' ? 'today' : $since,
            $until,
            'handed_off'
        );

        if ($window['error'] !== null) {
            return ['status' => 'error', 'message' => $window['error']];
        }

        $handoffs = $this->latestPerLead($window['from'], $window['to'], trim((string) $rep));
        $byType = (clone $handoffs)
            ->toBase()
            ->groupBy('handoff_type')
            ->selectRaw('handoff_type, COUNT(*) as total')
            ->pluck('total', 'handoff_type');

        $rows = $handoffs
            ->with(['lead.people', 'lead.owner', 'assignee'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit ?? 25)))
            ->get();

        return [
            'status' => 'success',
            'window' => $window['label'],
            'count' => $rows->count(),
            'total_matching' => (int) $byType->sum(),
            'by_type' => $byType->map(static fn (mixed $total): int => (int) $total)->all(),
            'handoffs' => $rows->map(
                fn (LeadHandOffNotification $handoff): array => $this->present($handoff, $window['timezone'])
            )->all(),
            ...($rows->isEmpty() ? ['message' => 'No handoffs found. Do not retry with the same filters.'] : []),
            ...$this->tenantScopeSummary(),
        ];
    }

    /**
     * Every notification writes a row, resends included, so a lead is counted once, by its newest
     * row in the window.
     *
     * @return Builder<LeadHandOffNotification>
     */
    private function latestPerLead(?Carbon $from, ?Carbon $to, string $rep): Builder
    {
        $inWindow = LeadHandOffNotification::query()
            ->fromApp($this->app)
            ->fromCompany($this->auditedReadScope())
            ->whereHas('lead', fn (Builder $lead): Builder => $lead->notDeleted())
            ->when($from !== null, fn (Builder $q): Builder => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q): Builder => $q->where('created_at', '<', $to))
            ->when($rep !== '', fn (Builder $q): Builder => $this->wentTo($q, $rep))
            ->groupBy('leads_id')
            ->selectRaw('MAX(id)');

        return LeadHandOffNotification::query()->whereIn('id', $inWindow);
    }

    /**
     * Rows from before the assignee was recorded have none, so the lead's owner stands in for it.
     */
    private function wentTo(Builder $query, string $rep): Builder
    {
        // Users live on another connection, so their ids are resolved first.
        $userIds = $this->scopeToNameMatch(Users::query(), ['firstname', 'lastname', 'email'], $rep)->pluck('id');

        return $query->where(
            fn (Builder $q): Builder => $q
                ->whereIn('assigned_users_id', $userIds)
                ->orWhere(
                    fn (Builder $unassigned): Builder => $unassigned
                        ->whereNull('assigned_users_id')
                        ->whereHas('lead', fn (Builder $lead): Builder => $lead->whereIn('leads_owner_id', $userIds))
                )
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(LeadHandOffNotification $handoff, string $timezone): array
    {
        $lead = $handoff->lead;

        return [
            'lead_id' => $lead->getId(),
            'admin_url' => $this->adminUrlOf($lead),
            'contact' => $lead->people?->getName(),
            'handed_off_at' => $handoff->created_at->copy()->setTimezone($timezone)->toIso8601String(),
            'is_repeat' => $handoff->sequence > 1,
            'handoff_type' => $handoff->handoff_type,
            'reason' => $handoff->reason,
            'summary' => $handoff->summary,
            'assigned_to' => $handoff->assignee?->fullName(),
            'current_owner' => $lead->owner?->fullName(),
            ...$this->tenantLabel($lead),
        ];
    }
}
