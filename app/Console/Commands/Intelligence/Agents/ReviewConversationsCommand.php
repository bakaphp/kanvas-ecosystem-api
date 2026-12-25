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
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\ConversationReview\Actions\ReviewConversationAction;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationFinding;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\ConversationReview;
use Kanvas\Intelligence\ConversationReview\DataTransferObject\LeadConversation;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Services\AgentPromptService;
use Kanvas\Intelligence\ConversationReview\Services\LeadConversationReader;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints only: it sends nothing, saves nothing and changes no lead or agent.
 */
class ReviewConversationsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:intelligence:review-conversations
                            {app_id : The app}
                            {--company_id= : Only this company}
                            {--agent_id= : Only conversations this agent wrote in}
                            {--lead_ids= : Only these leads, separated by commas}
                            {--from= : First day, Y-m-d in the company time zone. Default: yesterday}
                            {--to= : Last day, included. Default: today}
                            {--ai : Also have the AI read the conversations where the customer wrote. Costs one call each}
                            {--model= : Model for the AI read, instead of the app\'s own}';

    protected $description = 'Flag the lead conversations where an agent may have done something wrong';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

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

            $review = new ReviewConversationAction(
                conversation: $conversation,
                withAi: (bool) $this->option('ai'),
                model: Str::trimToNull($this->option('model')),
            )->execute();

            // As each one finishes: with the AI, a day of a busy dealer takes minutes.
            $this->printReview($review);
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

        $worthReading = $reviews
            ->filter(fn (ConversationReview $review): bool => $review->conversation->isWorthReading())
            ->count();
        $this->line($this->option('ai')
            ? 'Read by the AI: ' . $reviews->whereNotNull('aiVerdict')->count() . ' of ' . $worthReading
            : 'Rules only. With --ai it would make ' . $worthReading . ' AI calls.');

        $this->table(
            ['Agent', 'Conversations', 'Good', 'Check', 'Bad'],
            $reviews
                ->groupBy(fn (ConversationReview $review): string => $this->agentLabel($review))
                ->map(fn (Collection $group, string $agent): array => [
                    $agent,
                    $group->count(),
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
                    'agent' => $this->agentLabel($review),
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

    private function printReview(ConversationReview $review): void
    {
        $lead = $review->conversation->lead;

        $this->line(sprintf(
            '<options=bold>%s</>  lead %d  %s  company %d',
            strtoupper($review->verdict()->value),
            $lead->getId(),
            $this->agentLabel($review),
            $lead->companies_id,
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
        $agentId = $conversation->agentId();
        $agent = $agentId === null ? null : Agent::query()
            ->fromApp($conversation->lead->app)
            ->fromCompany($conversation->lead->company)
            ->find($agentId);

        return $agent instanceof Agent
            ? AgentPromptService::changedAfter($agent, $conversation->lastWroteAt($agentId))
                ?->setTimezone($conversation->lead->company->getTimezoneOrUtc())
                ->format('Y-m-d H:i')
            : null;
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

    private function agentLabel(ConversationReview $review): string
    {
        $agentId = $review->conversation->agentId();

        return $agentId === null ? 'no agent' : 'agent #' . $agentId;
    }
}
