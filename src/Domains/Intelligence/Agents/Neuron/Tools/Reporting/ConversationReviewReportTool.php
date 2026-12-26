<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Reporting;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\LinksRecordsToAdmin;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesUpdatedWindow;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ReviewStatusEnum;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;
use Throwable;

/**
 * Catalog only: no agent class lists it, so an agent has it when somebody assigns it. It judges our own
 * agents and quotes customers, so only an internal agent may hold it.
 */
#[AgentTool(name: 'Conversation Review Report', category: 'reporting', readOnly: true)]
class ConversationReviewReportTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use LinksRecordsToAdmin;
    use ReportsToolOutcome;
    use ResolvesUpdatedWindow;

    private const int MAX_DAYS = 92;
    private const int MAX_ROWS = 100;

    protected string $name = 'conversation_review_report';

    protected ?string $description = 'Reports how the AI agents did in their customer conversations, from the saved '
        . 'reviews: average score (100 is best), the problems found and how many leads had each, the result per '
        . 'agent, and the leads to check, lowest score first, with what went wrong and what the agent should have '
        . 'done. Use it for "how are the agents doing this week?" or "which conversations went badly?". It only '
        . 'reads saved reviews; it does not review anything new.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'reviewed_since',
                type: PropertyType::STRING,
                description: 'First conversation day: "today", "yesterday", "this_week", "last_7_days" (default), '
                    . '"this_month", "last_30_days", or a YYYY-MM-DD date, in the company timezone.',
                required: false,
            ),
            new ToolProperty(
                name: 'reviewed_until',
                type: PropertyType::STRING,
                description: 'Last conversation day to include (YYYY-MM-DD). Omit for up to now.',
                required: false,
            ),
            new ToolProperty(
                name: 'agent_id',
                type: PropertyType::INTEGER,
                description: 'Only this agent. The ids are in by_agent. Omit for every agent.',
                required: false,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max leads to list. Defaults to 25, max 100. The totals always count them all.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?string $reviewed_since = null,
        ?string $reviewed_until = null,
        ?int $agent_id = null,
        ?int $limit = null,
        ?int $tenant_company_id = null,
    ): array {
        if ($this->isCustomerSurface()) {
            return $this->denied('Conversation reviews are internal and cannot be read here.', ['status' => 'error']);
        }

        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('conversation reviews');
        }

        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        $since = trim((string) $reviewed_since);
        $until = trim((string) $reviewed_until);
        $window = $this->resolveUpdatedWindow(
            $since === '' && $until === '' ? 'last_7_days' : $since,
            $until,
            'reviewed'
        );

        if ($window['error'] !== null) {
            return $this->invalidArgs($window['error'], ['status' => 'error']);
        }

        $to = $window['to']?->copy()->subSecond() ?? Carbon::now();

        if ($window['from'] === null || $window['from']->diffInDays($to) > self::MAX_DAYS) {
            return $this->invalidArgs(
                sprintf('Give a reviewed_since at most %d days before the last day.', self::MAX_DAYS),
                ['status' => 'error']
            );
        }

        try {
            return $this->build($window, $to, $agent_id, $limit);
        } catch (Throwable $e) {
            report($e);

            return $this->failed('The conversation reviews could not be loaded.', ['status' => 'error']);
        }
    }

    /**
     * @param array{from: Carbon, timezone: string, label: string, ...} $window
     *
     * @return array<string, mixed>
     */
    private function build(
        array $window,
        Carbon $to,
        ?int $agentId,
        ?int $limit,
    ): array {
        // A review keeps the company's own days, not a UTC time.
        $reviews = ConversationReview::query()
            ->fromApp($this->app)
            ->fromCompany($this->auditedReadScope())
            ->notDeleted()
            ->newestPerConversation()
            ->where('period_to', '>=', $window['from']->copy()->setTimezone($window['timezone'])->toDateString())
            ->where('period_from', '<=', $to->copy()->setTimezone($window['timezone'])->toDateString())
            ->when($agentId !== null && $agentId > 0, fn ($query) => $query->where('agent_id', $agentId))
            ->orderBy('score')
            ->orderByDesc('id')
            ->get();

        [$dismissed, $counted] = $reviews->partition(
            fn (ConversationReview $review): bool => $review->status === ReviewStatusEnum::DISMISSED
        );
        $toCheck = $this->withProblems($counted)->unique('leads_id');
        $listed = $toCheck->take(max(1, min(self::MAX_ROWS, $limit ?? 25)))->load(['lead.people', 'agent']);

        return [
            'status' => 'success',
            'window' => $window['label'],
            ...$this->totals($counted),
            'read_by_ai' => $counted->whereNotNull('model')->unique('leads_id')->count(),
            'dismissed_reviews' => $dismissed->count(),
            'by_problem' => $this->byProblem($counted),
            'by_agent' => $this->byAgent($counted),
            'count' => $listed->count(),
            'leads_to_check' => $listed
                ->map(fn (ConversationReview $review): array => $this->present($review))
                ->values()
                ->all(),
            ...($counted->isEmpty() ? [
                'message' => $reviews->isEmpty()
                    ? 'No saved reviews in this period. That does not mean the conversations went well: '
                        . 'nobody reviewed them. Do not retry with the same filters.'
                    : 'Every review in this period was dismissed by a person, so there is nothing to count.',
            ] : []),
            ...$this->tenantScopeSummary(),
        ];
    }

    /**
     * A lead reviewed on several days counts once, by its lowest score.
     *
     * @param Collection<int, ConversationReview> $reviews lowest score first
     *
     * @return array{leads_reviewed: int, leads_with_problems: int, average_score: float|null}
     */
    private function totals(Collection $reviews): array
    {
        $leads = $reviews->unique('leads_id');

        return [
            'leads_reviewed' => $leads->count(),
            'leads_with_problems' => $this->withProblems($reviews)->unique('leads_id')->count(),
            'average_score' => $leads->isEmpty() ? null : round((float) $leads->avg('score'), 1),
        ];
    }

    /**
     * @param Collection<int, ConversationReview> $reviews
     *
     * @return Collection<int, ConversationReview>
     */
    private function withProblems(Collection $reviews): Collection
    {
        return $reviews->filter(
            fn (ConversationReview $review): bool => $review->verdict !== ConversationVerdictEnum::GOOD
        );
    }

    /**
     * @param Collection<int, ConversationReview> $reviews
     *
     * @return list<array{problem: string, leads: int}>
     */
    private function byProblem(Collection $reviews): array
    {
        $leads = [];
        foreach ($reviews as $review) {
            foreach ($review->findings as $finding) {
                $leads[$finding['problem']][$review->leads_id] = true;
            }
        }

        return collect($leads)
            ->map(fn (array $ids, string $problem): array => [
                'problem' => $this->problemLabel($problem),
                'leads' => count($ids),
            ])
            ->sortByDesc('leads')
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, ConversationReview> $reviews
     *
     * @return list<array<string, mixed>>
     */
    private function byAgent(Collection $reviews): array
    {
        return $reviews
            ->whereNotNull('agent_id')
            ->groupBy('agent_id')
            ->map(fn (Collection $own, int $agentId): array => [
                'agent_id' => $agentId,
                'agent' => $own->first()->agent?->name,
                ...$this->totals($own),
                ...$this->tenantLabel($own->first()),
            ])
            ->sortBy('average_score')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ConversationReview $review): array
    {
        return [
            'lead_id' => $review->leads_id,
            'admin_url' => $review->lead === null ? null : $this->adminUrlOf($review->lead),
            'contact' => $review->lead?->people?->getName(),
            'agent' => $review->agent?->name,
            'score' => $review->score,
            'verdict' => $review->verdict->value,
            'conversation_days' => $review->period_from->toDateString() . ' to ' . $review->period_to->toDateString(),
            'confirmed_by_a_person' => $review->status === ReviewStatusEnum::CONFIRMED,
            'problems' => array_map(
                fn (array $finding): array => array_filter([
                    'problem' => $this->problemLabel($finding['problem']),
                    'detail' => $finding['detail'],
                    'cause' => $finding['cause'] ?? null,
                    'should_have' => $finding['should_have'] ?? null,
                ]),
                $review->findings
            ),
            ...($review->lesson !== null ? ['lesson' => $review->lesson] : []),
            ...$this->tenantLabel($review),
        ];
    }

    private function problemLabel(string $problem): string
    {
        return ConversationProblemEnum::tryFrom($problem)?->label() ?? $problem;
    }
}
