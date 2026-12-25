<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence\Agents;

use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\ConversationReview\Actions\ResolveConversationReviewAction;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationProblemEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ConversationVerdictEnum;
use Kanvas\Intelligence\ConversationReview\Enums\ReviewStatusEnum;
use Kanvas\Intelligence\ConversationReview\Models\ConversationReview;
use Kanvas\Users\Models\Users;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reads what `review-conversations --save` kept, and keeps what a person says about it.
 */
class ConversationReviewsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:intelligence:conversation-reviews
                            {app_id : The app}
                            {--company_id= : Only this company}
                            {--agent_id= : Only this agent}
                            {--from= : Reviewed days from, Y-m-d}
                            {--to= : Reviewed days to, Y-m-d}
                            {--limit=50 : How many to list}
                            {--history= : Every review of this lead id, oldest first, the good ones too}
                            {--confirm= : Id of a review that is right}
                            {--dismiss= : Id of a review that is wrong. Needs --note}
                            {--note= : Why}
                            {--user_id= : Who confirms or dismisses}';

    protected $description = 'List saved conversation reviews with problems, lowest score first, and confirm or dismiss one';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        if ($this->option('confirm') || $this->option('dismiss')) {
            return $this->resolve($app);
        }

        foreach (['from', 'to'] as $day) {
            if ($this->option($day) && ! Carbon::hasFormat($this->option($day), 'Y-m-d')) {
                $this->error("--{$day} is a day like 2026-12-24.");

                return self::INVALID;
            }
        }

        if ($this->option('history')) {
            $reviews = $this->saved($app)->where('leads_id', (int) $this->option('history'))->orderBy('id')->get();
            $this->info('Reviews of lead ' . $this->option('history') . ': ' . $reviews->count());
            $reviews->each($this->printReview(...));

            return self::SUCCESS;
        }

        $this->printProblems($app);
        $this->printDismissed($app);

        return self::SUCCESS;
    }

    private function resolve(Apps $app): int
    {
        $status = $this->option('confirm') ? ReviewStatusEnum::CONFIRMED : ReviewStatusEnum::DISMISSED;
        $note = Str::trimToNull($this->option('note'));

        if ($this->option('confirm') && $this->option('dismiss')) {
            $this->error('Use --confirm or --dismiss, not both.');

            return self::INVALID;
        }

        if ($status === ReviewStatusEnum::DISMISSED && $note === null) {
            $this->error('--dismiss needs --note: the reason is what tells us which rule to fix.');

            return self::INVALID;
        }

        $review = $this->saved($app)->find((int) ($this->option('confirm') ?: $this->option('dismiss')));

        if ($review === null) {
            $this->error('No review with that id in this app.');

            return self::FAILURE;
        }

        new ResolveConversationReviewAction(
            review: $review,
            status: $status,
            note: $note,
            user: $this->option('user_id') ? Users::getById((int) $this->option('user_id')) : null,
        )->execute();
        $this->info("Review {$review->getId()} of lead {$review->leads_id} {$status->value}.");

        return self::SUCCESS;
    }

    /**
     * @return Builder<ConversationReview>
     */
    private function saved(Apps $app): Builder
    {
        return ConversationReview::query()
            ->fromApp($app)
            ->notDeleted()
            ->when(
                $this->option('company_id'),
                fn (Builder $query, string $id) => $query->where('companies_id', (int) $id)
            )
            ->when($this->option('agent_id'), fn (Builder $query, string $id) => $query->where('agent_id', (int) $id))
            ->when($this->option('from'), fn (Builder $query, string $day) => $query->where('period_to', '>=', $day))
            ->when($this->option('to'), fn (Builder $query, string $day) => $query->where('period_from', '<=', $day))
            ->with('lead');
    }

    private function printProblems(Apps $app): void
    {
        $reviews = $this->saved($app)
            ->where('verdict', '!=', ConversationVerdictEnum::GOOD->value)
            ->where('status', '!=', ReviewStatusEnum::DISMISSED->value)
            // A conversation reviewed again counts by its newest review, unless that one looked at fewer days.
            ->whereNotExists(
                fn (QueryBuilder $query) => $query
                    ->from('conversation_reviews as newer')
                    ->whereColumn('newer.apps_id', 'conversation_reviews.apps_id')
                    ->whereColumn('newer.leads_id', 'conversation_reviews.leads_id')
                    ->whereColumn('newer.last_message_id', 'conversation_reviews.last_message_id')
                    ->whereColumn('newer.period_from', '<=', 'conversation_reviews.period_from')
                    ->whereColumn('newer.id', '>', 'conversation_reviews.id')
                    ->where('newer.is_deleted', 0)
            )
            ->orderBy('score')
            ->orderByDesc('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $this->info('Saved conversations with problems: ' . $reviews->count());
        $reviews->each($this->printReview(...));
    }

    /**
     * The problems people keep dismissing are the rules to fix.
     */
    private function printDismissed(Apps $app): void
    {
        $rows = $this->saved($app)
            ->where('status', ReviewStatusEnum::DISMISSED->value)
            ->get()
            ->flatMap(
                fn (ConversationReview $review): array => array_unique(array_column($review->findings, 'problem'))
            )
            ->countBy()
            ->sortDesc()
            ->map(fn (int $count, string $problem): array => [
                $count,
                ConversationProblemEnum::tryFrom($problem)?->label() ?? $problem,
            ])
            ->values();

        if ($rows->isNotEmpty()) {
            $this->table(['Dismissed', 'Problem'], $rows->all());
        }
    }

    private function printReview(ConversationReview $review): void
    {
        $this->line(sprintf(
            '<options=bold>#%d  %d %s</>  lead %d  agent #%s  company %d%s  %s%s',
            $review->getId(),
            $review->score,
            strtoupper($review->verdict->value),
            $review->leads_id,
            $review->agent_id ?? '-',
            $review->companies_id,
            $review->message_id !== null ? '  message ' . $review->message_id : '',
            $review->created_at->format('Y-m-d H:i'),
            $review->model === null ? '  (rules only)' : '',
        ));

        foreach ($review->findings as $finding) {
            $this->printRaw('- ' . $finding['detail']);
        }

        if ($review->lesson !== null) {
            $this->printRaw('Lesson: ' . $review->lesson);
        }

        if ($review->status !== ReviewStatusEnum::PENDING) {
            $this->printRaw(implode(': ', array_filter([ucfirst($review->status->value), $review->note])));
        }

        if ($review->lead?->adminUrl() !== null) {
            $this->line('    ' . $review->lead->adminUrl());
        }
    }

    /**
     * A customer's text can hold what the console reads as a style tag.
     */
    private function printRaw(string $line): void
    {
        $this->output->writeln('    ' . $line, OutputInterface::OUTPUT_RAW);
    }
}
