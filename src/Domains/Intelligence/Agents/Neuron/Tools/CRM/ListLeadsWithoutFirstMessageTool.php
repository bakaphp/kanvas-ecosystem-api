<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\Services\FirstMessageEligibilityService;
use Kanvas\Intelligence\Leads\Services\UnsentFirstMessageService;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Company-wide by design, so internal agents only: a prospect must never see other customers' leads
 * (see Agents/CLAUDE.md audience rule).
 */
#[AgentTool(name: 'List Leads Without First Message', category: 'crm', readOnly: true)]
class ListLeadsWithoutFirstMessageTool extends Tool
{
    use HasKanvasContext;
    use LinksRecordsToAdmin;

    private const int MAX_DAYS = 14;
    private const int MAX_ROWS = 100;

    protected string $name = 'list_leads_without_first_message';

    protected ?string $description = 'Lists the active internet leads that never got the AI\'s first message, with the '
        . 'reason for each and how many share it. Use it for "which leads didn\'t we write to?" or "why did this '
        . 'lead get no first message?". can_send says whether send_first_message would work on that lead now; when '
        . 'it is false, blocked_by says what stops it. A salesperson can still send only to their own leads.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'days',
                type: PropertyType::INTEGER,
                description: 'How many days back to look. Defaults to 2, max 14.',
                required: false,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max leads to list. Defaults to 25, max 100.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $days = null, ?int $limit = null): array
    {
        if ($this->isCustomerSurface()) {
            return ['status' => 'error', 'message' => 'The team\'s leads are internal and cannot be read here.'];
        }

        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('leads without a first message');
        }

        $report = new UnsentFirstMessageService($this->app)->report(
            max(1, min(self::MAX_DAYS, $days ?? 2)),
            $this->company
        );

        if ($report->aiOff !== []) {
            return [
                'status' => 'success',
                'leads' => [],
                'message' => 'AI is not active for this company, so no lead gets a first message.',
            ];
        }

        if ($report->unsent->isNotEmpty() && $report->rows()->isEmpty()) {
            return [
                'status' => 'success',
                'total_not_sent' => $report->unsent->count(),
                'leads' => [],
                'message' => 'This company has no agent or rule that sends first messages, so no lead gets one.',
            ];
        }

        $rows = $report->rows();
        $listed = $rows->take(max(1, min(self::MAX_ROWS, $limit ?? 25)));
        $eligibility = new FirstMessageEligibilityService($this->app);

        return [
            'status' => 'success',
            'days' => $report->days,
            'total_sent' => $report->totalSent(),
            'total_not_sent' => $rows->count(),
            'count' => $listed->count(),
            'by_reason' => array_map(
                static fn (array $reason): array => ['reason' => $reason['reason'], 'count' => $reason['count']],
                $report->byReason()
            ),
            'leads' => $listed->map(fn (UnsentFirstMessage $row): array => $this->present($row, $eligibility))->all(),
            ...($rows->isEmpty() ? ['message' => 'Every active internet lead got its first message.'] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(UnsentFirstMessage $row, FirstMessageEligibilityService $eligibility): array
    {
        $blocker = $eligibility->blocker($row->lead);
        $lead = $row->toArray();

        return [
            'lead_id' => $lead['lead_id'],
            'admin_url' => $this->adminUrlOf($row->lead),
            'contact' => $lead['name'],
            'source' => $lead['source'],
            'reached_kanvas_at' => $lead['in_kanvas'],
            'created_in_crm_at' => $lead['in_crm'],
            'owner' => $row->lead->owner?->fullName(),
            'salesperson_contact' => $lead['salesperson'],
            'follow_up' => $lead['follow_up'],
            'reason' => $lead['reason'],
            'can_send' => $blocker === null,
            ...($blocker !== null ? ['blocked_by' => $blocker->value] : []),
        ];
    }
}
