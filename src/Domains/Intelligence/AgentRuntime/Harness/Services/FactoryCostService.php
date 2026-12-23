<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCost;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryCostEstimate;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\FactoryStage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryJobSizeEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Services\ModelPricingCalculator;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * What an app's work on the factory Mac cost and should cost. Every run on the Mac is an `agent_task_sessions`
 * row on a "Factory run" plan of the app's project, whose task points at the stage's step (a ticket's design or
 * logic, a fix, a kickoff, a question the planner put to the Mac); its tokens are the runtime's own count.
 * Kanvas agents' turns are not runs, so they are never in these numbers.
 *
 * Spend is priced when it is asked for, each run at the rate of its day, so a run recorded before its model had
 * a rate is counted too. An estimate is read off the tickets of the same job size that already landed.
 */
class FactoryCostService
{
    /** Fewer landed tickets of a size than this, and its estimate says it is uncalibrated. */
    public const int CALIBRATED_AFTER = 5;

    /** Where a ticket plan keeps its job size and the estimate it started with. */
    public const string PLAN_INPUT_KEY = 'factory_cost';

    private const int SAMPLES = 10;

    /** @var array<int, ?int> the designer's agent id per project, read once per service */
    private array $designers = [];

    public function __construct(
        private readonly ModelPricingCalculator $calculator = new ModelPricingCalculator(),
    ) {
    }

    public function ofProject(Project $project): FactoryCost
    {
        return $this->sum($this->runsOf($project)->get());
    }

    /**
     * Each piece of the project's work with what its runs cost, newest first.
     *
     * @return list<array{stage: Plan, cost: FactoryCost}>
     */
    public function byStage(Project $project): array
    {
        return $this->runsOf($project)
            ->with(['task.parent.plan', 'task.plan'])
            ->get()
            ->groupBy(fn (AgentTaskSession $run): int => (int) $this->stageOf($run)?->getId())
            ->filter(fn (Collection $runs, int $stageId): bool => $stageId > 0)
            ->map(fn (Collection $runs): array => [
                'stage' => $this->stageOf($runs->first()),
                'cost' => $this->sum($runs),
            ])
            ->sortByDesc(fn (array $row): int => $row['stage']->getId())
            ->values()
            ->all();
    }

    /**
     * The stage a release closes, as its pull request shows it: every ticket since the app's last release with
     * its estimate and what it cost, the rest of the Mac's work on the app in that time, and the total.
     */
    public function releaseTable(Project $project): ?string
    {
        $lastRelease = (int) Plan::query()
            ->where('project_id', $project->getId())
            ->where('title', 'like', FactoryStage::RELEASE_TITLE . '%')
            ->max('id');
        $stages = array_filter(
            $this->byStage($project),
            fn (array $row): bool => $row['stage']->getId() > $lastRelease
        );

        if ($stages === []) {
            return null;
        }

        $tickets = array_filter(
            $stages,
            fn (array $row): bool => str_starts_with((string) $row['stage']->title, FactoryStage::TICKET_TITLE)
        );
        $rest = array_reduce(
            array_diff_key($stages, $tickets),
            fn (FactoryCost $total, array $row): FactoryCost => $total->plus($row['cost']),
            new FactoryCost()
        );
        $total = $rest;
        $lines = [];

        foreach (array_reverse($tickets) as $row) {
            $estimate = self::storedEstimate($row['stage']);
            $total = $total->plus($row['cost']);
            $lines[] = '- ' . $row['stage']->title . ': ' . $row['cost']->line() . ' (estimate '
                . ($estimate !== null ? FactoryCost::usdLabel(FactoryCostEstimate::storedTotalUsd($estimate)) : 'none')
                . ')';
        }

        if ($rest->runs > 0) {
            $lines[] = '- Other work on the Mac (kickoff, fixes, runs, questions): ' . $rest->line();
        }

        $lines[] = '- Total: ' . $total->line();

        return implode("\n", $lines);
    }

    /** The project's newest run that names its model: the model the factory works with now. */
    public function latestRunOf(Project $project): ?AgentTaskSession
    {
        return $this->runsOf($project)->whereNotNull('model')->orderByDesc('id')->first();
    }

    public function ofStage(Plan $stage): FactoryCost
    {
        return $this->sum($this->runsOfStage($stage));
    }

    public function ofRun(AgentTaskSession $run): FactoryCost
    {
        $tokens = $this->tokensOf($run);
        $usd = $this->calculator->costOfPastRun(
            $run->provider,
            $run->model,
            $tokens->inputTokens,
            $tokens->outputTokens,
            $tokens->cacheReadTokens,
            $tokens->cacheWriteTokens,
            $run->created_at ?? Carbon::now(),
        );

        return new FactoryCost(
            runs: 1,
            inputTokens: $tokens->inputTokens,
            outputTokens: $tokens->outputTokens,
            cacheReadTokens: $tokens->cacheReadTokens,
            cacheWriteTokens: $tokens->cacheWriteTokens,
            usd: $usd,
            unpricedRuns: $tokens->tokens() > 0 && $usd <= 0.0 ? 1 : 0,
        );
    }

    /** The ticket, fix or kickoff a run worked for: the plan of the step its task was handed. */
    public function stageOf(AgentTaskSession $run): ?Plan
    {
        return $run->task?->parent?->plan ?? $run->task?->plan;
    }

    /** Whether a run designed or built: the designer's step is the design, everything else the logic. */
    public function stepOf(AgentTaskSession $run): string
    {
        $step = $run->task?->parent ?? $run->task;
        $designer = $step?->plan?->project instanceof Project ? $this->designerIdOf($step->plan->project) : null;

        return $designer !== null && (int) $step?->agent_id === $designer
            ? FactoryCostEstimate::DESIGN
            : FactoryCostEstimate::BUILD;
    }

    /**
     * What a ticket of this size should cost, from the last landed tickets of the same size of this company.
     * With none of that size yet, the other sizes stand in and the estimate says so; with no landed ticket at
     * all there is nothing to base one on.
     */
    public function estimate(Project $project, FactoryJobSizeEnum $size, bool $hasScreens = true): ?FactoryCostEstimate
    {
        $landed = $this->landedTickets($project);
        $same = (clone $landed)->where('input->' . self::PLAN_INPUT_KEY . '->job_size', $size->value)
            ->limit(self::SAMPLES)
            ->get();
        $fromOtherSizes = $same->isEmpty();
        $samples = $fromOtherSizes ? $landed->limit(self::SAMPLES)->get() : $same;

        if ($samples->isEmpty()) {
            return null;
        }

        $parts = $samples->map(fn (Plan $ticket): array => $this->partsOf($ticket));
        $latest = $parts->pluck('latest')->filter()->sortByDesc('id')->first();
        $designs = $parts->pluck('design')->filter()->values();
        $design = $hasScreens && $designs->isNotEmpty()
            ? $this->priced($this->median($designs), $latest)
            : new FactoryCost();

        return new FactoryCostEstimate(
            size: $size,
            design: $design,
            build: $this->priced($this->median($parts->pluck('build')), $latest),
            buffer: $this->priced($this->median($parts->pluck('buffer')), $latest),
            samples: $samples->count(),
            calibrated: ! $fromOtherSizes && $samples->count() >= self::CALIBRATED_AFTER,
            fromOtherSizes: $fromOtherSizes,
            model: $latest?->model,
        );
    }

    /** The job size a ticket was started with, and the estimate it had then: what its actual is compared to. */
    public static function record(Plan $ticket, FactoryJobSizeEnum $size, ?FactoryCostEstimate $estimate): void
    {
        $input = is_array($ticket->input) ? $ticket->input : [];
        $input[self::PLAN_INPUT_KEY] = array_filter(
            ['job_size' => $size->value, 'estimate' => $estimate?->toArray()],
            fn (mixed $value): bool => $value !== null
        );
        $ticket->input = $input;
        $ticket->saveQuietly();
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function storedEstimate(Plan $stage): ?array
    {
        $estimate = is_array($stage->input) ? ($stage->input[self::PLAN_INPUT_KEY]['estimate'] ?? null) : null;

        return is_array($estimate) ? $estimate : null;
    }

    private function runsOf(Project $project): Builder
    {
        return AgentTaskSession::query()
            ->fromApp((int) $project->apps_id)
            ->fromCompany((int) $project->companies_id)
            ->whereIn('plan_id', Plan::query()->select('id')->where('project_id', $project->getId()));
    }

    /**
     * @return Collection<int, AgentTaskSession>
     */
    private function runsOfStage(Plan $stage): Collection
    {
        $steps = Task::query()->where('plan_id', $stage->getId())->pluck('id');

        if ($steps->isEmpty()) {
            return new Collection();
        }

        return AgentTaskSession::query()
            ->fromApp((int) $stage->apps_id)
            ->fromCompany((int) $stage->companies_id)
            ->where(fn (Builder $query) => $query
                ->whereIn('task_id', $steps)
                ->orWhereIn('task_id', Task::query()->select('id')->whereIn('parent_task_id', $steps)))
            ->with(['task.parent.plan.project', 'task.plan.project'])
            ->orderBy('id')
            ->get();
    }

    private function landedTickets(Project $project): Builder
    {
        $notDone = fn (Builder $tasks) => $tasks->whereNull('parent_task_id')
            ->where('status', '!=', TaskStatusEnum::DONE->value);

        return Plan::query()
            ->fromApp($project->app)
            ->fromCompany($project->company)
            ->notDeleted()
            ->where('title', 'like', FactoryStage::TICKET_TITLE . '%')
            ->whereNotNull('input->' . self::PLAN_INPUT_KEY . '->job_size')
            ->whereHas('tasks', fn (Builder $tasks) => $tasks->whereNull('parent_task_id'))
            ->whereDoesntHave('tasks', $notDone)
            ->orderByDesc('id');
    }

    /**
     * A landed ticket split the way its estimate is: each step's first run, and every run after it (a retry,
     * a send-back) as the buffer.
     *
     * @return array{design: ?FactoryCost, build: FactoryCost, buffer: FactoryCost, latest: ?AgentTaskSession}
     */
    private function partsOf(Plan $ticket): array
    {
        $parts = ['design' => null, 'build' => new FactoryCost(), 'buffer' => new FactoryCost(), 'latest' => null];

        $byStep = $this->runsOfStage($ticket)->groupBy(
            fn (AgentTaskSession $run): int => (int) ($run->task?->parent_task_id ?? $run->task_id)
        );

        foreach ($byStep as $runs) {
            $first = $runs->first();
            $step = $this->stepOf($first);
            $parts[$step] = ($parts[$step] ?? new FactoryCost())->plus($this->tokensOf($first));
            $parts['buffer'] = $parts['buffer']->plus($this->sumTokens($runs->slice(1)));
            $parts['latest'] = $runs->last();
        }

        return $parts;
    }

    /**
     * @param Collection<int, AgentTaskSession> $runs
     */
    private function sum(Collection $runs): FactoryCost
    {
        return $runs->reduce(
            fn (FactoryCost $total, AgentTaskSession $run): FactoryCost => $total->plus($this->ofRun($run)),
            new FactoryCost()
        );
    }

    /**
     * @param Collection<int, AgentTaskSession> $runs
     */
    private function sumTokens(Collection $runs): FactoryCost
    {
        return $runs->reduce(
            fn (FactoryCost $total, AgentTaskSession $run): FactoryCost => $total->plus($this->tokensOf($run)),
            new FactoryCost()
        );
    }

    private function tokensOf(AgentTaskSession $run): FactoryCost
    {
        return new FactoryCost(
            runs: 1,
            inputTokens: (int) $run->input_tokens,
            outputTokens: (int) $run->output_tokens,
            cacheReadTokens: (int) $run->cache_read_tokens,
            cacheWriteTokens: (int) $run->cache_write_tokens,
        );
    }

    /**
     * @param Collection<int, FactoryCost> $costs
     */
    private function median(Collection $costs): FactoryCost
    {
        $of = fn (string $field): int => (int) round((float) $costs->pluck($field)->median());

        return new FactoryCost(
            runs: 1,
            inputTokens: $of('inputTokens'),
            outputTokens: $of('outputTokens'),
            cacheReadTokens: $of('cacheReadTokens'),
            cacheWriteTokens: $of('cacheWriteTokens'),
        );
    }

    /** Tokens priced at the rate of the model the factory used last, as it is today. */
    private function priced(FactoryCost $tokens, ?AgentTaskSession $latest): FactoryCost
    {
        return new FactoryCost(
            runs: $tokens->runs,
            inputTokens: $tokens->inputTokens,
            outputTokens: $tokens->outputTokens,
            cacheReadTokens: $tokens->cacheReadTokens,
            cacheWriteTokens: $tokens->cacheWriteTokens,
            usd: $this->calculator->costFor(
                $latest?->provider,
                $latest?->model,
                $tokens->inputTokens,
                $tokens->outputTokens,
                $tokens->cacheReadTokens,
                $tokens->cacheWriteTokens,
            ),
        );
    }

    private function designerIdOf(Project $project): ?int
    {
        if (! array_key_exists($project->getId(), $this->designers)) {
            $this->designers[$project->getId()] = FactoryProjectSettingEnum::designerFor($project)?->getId();
        }

        return $this->designers[$project->getId()];
    }
}
