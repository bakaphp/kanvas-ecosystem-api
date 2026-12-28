<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Agents;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\ConversationReview\Actions\ReviewConversationAction;
use Kanvas\Intelligence\ConversationReview\Actions\SaveConversationReviewAction;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationReview;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Repositories\ConversationReviewRepository;
use Kanvas\Intelligence\ConversationReview\Services\AgentPromptService;
use Kanvas\Intelligence\ConversationReview\Services\ConversationRulesService;
use Kanvas\Intelligence\ConversationReview\Services\LeadConversationReader;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * It sends nothing and changes no lead or agent. Only --save writes, and only to `conversation_reviews`.
 */
class ReviewConversationsCommand extends Command
{
    use KanvasJobsTrait;

    private const int WORST_SHOWN = 20;

    private int $skipped = 0;

    protected $signature = 'kanvas:intelligence:review-conversations
                            {app_id : The app}
                            {--company_id= : Only this company}
                            {--agent_id= : Only conversations this agent wrote in}
                            {--lead_ids= : Only these leads, separated by commas}
                            {--from= : First day, Y-m-d in the company time zone. Default: yesterday}
                            {--to= : Last day, included. Default: today}
                            {--ai : Also have the AI read the conversations where the customer wrote or the agent sent its first message. Costs one call each}
                            {--model= : Model for the AI read, instead of the app\'s own}
                            {--save : Keep the results, for kanvas:intelligence:conversation-reviews}
                            {--again : Also review what has a saved review and no new message. With --save, as a new row}';

    protected $description = 'Flag the lead conversations where an agent may have done something wrong';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $this->skipped = 0;
        $from = $this->option('from') ?: 'yesterday';
        $to = $this->option('to') ?: 'today';

        if (! $this->isDay($this->option('from'))
            || ! $this->isDay($this->option('to'))
            || Carbon::parse($from)->gt(Carbon::parse($to))
        ) {
            $this->error('--from and --to are days like 2026-12-24, and --from is not after --to.');

            return self::INVALID;
        }

        $this->line(sprintf('Looking for conversations from %s to %s...', $from, $to));

        $reviews = $this->reviews(
            app: $app,
            company: $this->option('company_id') ? Companies::getById((int) $this->option('company_id')) : null,
            from: $from,
            to: $to,
        );

        $this->printSummary($reviews, $from, $to);
        $this->printProblems($reviews);
        $this->printWorst($reviews);

        return self::SUCCESS;
    }

    private function isDay(?string $day): bool
    {
        return $day === null || Carbon::hasFormat($day, 'Y-m-d');
    }

    /**
     * @return Collection<int, ConversationReview>
     */
    private function reviews(
        Apps $app,
        ?Companies $company,
        string $from,
        string $to,
    ): Collection {
        $agentId = (int) $this->option('agent_id');
        $leadIds = array_map(intval(...), Str::commaList((string) $this->option('lead_ids')));
        $reviews = new Collection();

        foreach (new LeadConversationReader($app)->read($from, $to, $company, $leadIds) as $conversation) {
            if ($agentId > 0 && ! in_array($agentId, $conversation->agentIds(), true)) {
                continue;
            }

            $before = ConversationReviewRepository::latestFor($conversation);
            $needsAi = $this->option('ai') && $conversation->isWorthReading();

            $alreadyReviewed = $before !== null
                && ($before->model !== null || ! $needsAi)
                && $before->hasEvery(new ConversationRulesService()->findings($conversation));

            if ($alreadyReviewed && ! $this->option('again')) {
                $this->skipped++;

                continue;
            }

            $review = new ReviewConversationAction(
                conversation: $conversation,
                withAi: (bool) $this->option('ai'),
                model: Str::trimToNull($this->option('model')),
            )->execute();

            // As each one finishes: with the AI, a day of a busy dealer takes minutes.
            $this->printReview($review, $before?->score);

            if ($this->option('save')) {
                new SaveConversationReviewAction($review)->execute();
            }

            $reviews->push($review);
        }

        return $reviews;
    }

    /**
     * @param Collection<int, ConversationReview> $reviews
     */
    private function printSummary(Collection $reviews, string $from, string $to): void
    {
        $this->newLine();
        $this->info(sprintf('Conversations from %s to %s: %d', $from, $to, $reviews->count()));

        if ($this->skipped > 0) {
            $this->line("Already reviewed, skipped: {$this->skipped}. Use --again to review them again.");
        }

        $worthReading = $reviews
            ->filter(fn (ConversationReview $review): bool => $review->conversation->isWorthReading())
            ->count();
        $this->line($this->option('ai')
            ? 'Read by the AI: ' . $reviews->whereNotNull('aiVerdict')->count() . ' of ' . $worthReading
            : 'Rules only. With --ai it would make ' . $worthReading . ' AI calls.');

        $this->table(
            ['Agent', 'Conversations', 'Score', 'Good', 'Check', 'Bad'],
            $reviews
                ->groupBy(
                    fn (ConversationReview $review): string => $this->agentLabel($review->conversation->agentId())
                )
                ->map(fn (Collection $group, string $agent): array => [
                    $agent,
                    $group->count(),
                    (int) round($group->avg(fn (ConversationReview $review): int => $review->score())),
                    ...array_map(
                        fn (ConversationVerdictEnum $verdict): int => $group
                            ->filter(fn (ConversationReview $review): bool => $review->verdict() === $verdict)
                            ->count(),
                        ConversationVerdictEnum::cases()
                    ),
                ])
                ->sortByDesc(fn (array $row): int => $row[1])
                ->values()
                ->all()
        );
    }

    /**
     * @param Collection<int, ConversationReview> $reviews
     */
    private function printProblems(Collection $reviews): void
    {
        $rows = $reviews
            ->flatMap(fn (ConversationReview $review): array => array_map(
                fn (ConversationFinding $finding): array => [
                    'agent' => $this->agentLabel($review->conversation->agentId()),
                    'problem' => $finding->problem,
                    'lead' => $review->conversation->lead->getId(),
                ],
                $review->findings
            ))
            ->groupBy(fn (array $row): string => $row['agent'] . '|' . $row['problem']->value)
            ->map(fn (Collection $group): array => [
                $group->pluck('lead')->unique()->count(),
                $group->first()['agent'],
                $group->first()['problem']->label(),
            ])
            ->sortByDesc(fn (array $row): int => $row[0])
            ->values()
            ->all();

        if ($rows !== []) {
            $this->table(['Leads', 'Agent', 'Problem'], $rows);
        }
    }

    /**
     * @param Collection<int, ConversationReview> $reviews
     */
    private function printWorst(Collection $reviews): void
    {
        $rows = $reviews
            ->reject(fn (ConversationReview $review): bool => $review->isClean())
            ->sortBy(fn (ConversationReview $review): int => $review->score())
            ->take(self::WORST_SHOWN)
            ->map(fn (ConversationReview $review): array => [
                $review->score(),
                $review->verdict()->value,
                $review->conversation->lead->getId(),
                $this->agentLabel($review->conversation->agentId()),
                $review->worstFinding()?->problem->label(),
                $review->worstMessageId(),
            ])
            ->values()
            ->all();

        if ($rows !== []) {
            $this->line('Worst first:');
            $this->table(['Score', 'Result', 'Lead', 'Agent', 'Main problem', 'Message'], $rows);
        }
    }

    private function printReview(ConversationReview $review, ?int $scoreBefore): void
    {
        $lead = $review->conversation->lead;

        $this->line(sprintf(
            '<options=bold>%s %d</>  lead %d  %s  company %d%s%s',
            strtoupper($review->verdict()->value),
            $review->score(),
            $lead->getId(),
            $this->agentLabel($review->conversation->agentId()),
            $lead->companies_id,
            $review->model === null ? '  (rules only)' : '',
            $scoreBefore !== null ? '  before: ' . $scoreBefore : '',
        ));

        if ($review->isClean()) {
            return;
        }

        if ($lead->adminUrl() !== null) {
            $this->line('  ' . $lead->adminUrl());
        }

        foreach ($review->findings as $finding) {
            $this->printFinding($finding);
        }

        $changedAt = $this->promptChangedAt($review->conversation);

        if ($changedAt !== null) {
            $this->line('  The agent\'s prompt changed after this, on ' . $changedAt . ': it may be fixed already.');
        }

        if ($review->readError !== null) {
            $this->warn('  The AI could not read it: ' . Str::limit($review->readError, 200));
        }

        $this->newLine();
    }

    private function promptChangedAt(LeadConversation $conversation): ?string
    {
        $agent = $conversation->agent();

        return $agent === null
            ? null
            : AgentPromptService::changedAfter($agent, $conversation->lastWroteAt($agent->getId()))
                ?->setTimezone($conversation->lead->company->getTimezoneOrUtc())
                ->format('Y-m-d H:i');
    }

    private function printFinding(ConversationFinding $finding): void
    {
        $label = $finding->problem === ConversationProblemEnum::OTHER ? '' : $finding->problem->label() . '. ';

        // Raw: a customer's text can hold what the console reads as a style tag.
        $this->output->writeln('  - [' . ($finding->isFromRule() ? 'rule' : 'AI') . '] ' . $label);
        $this->output->writeln('    ' . $finding->detail, OutputInterface::OUTPUT_RAW);

        if ($finding->shouldHave !== null) {
            $this->output->writeln('    Should have: ' . $finding->shouldHave, OutputInterface::OUTPUT_RAW);
        }

        $this->output->writeln(sprintf(
            '    %sMessages: %s',
            $finding->cause !== null ? 'Cause: ' . $finding->cause->value . '. ' : '',
            implode(', ', $finding->messageIds)
        ));
    }

    private function agentLabel(?int $agentId): string
    {
        return $agentId === null ? 'no agent' : 'agent #' . $agentId;
    }
}
